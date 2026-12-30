<?php

namespace Iquesters\UserManagement\Tests\Feature;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Hash;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\Accounts;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\PersonName;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\UserManagement\Models\OtpAttempt;
use Iquesters\UserManagement\Models\UserMeta;
use Iquesters\UserManagement\Services\GoogleIdTokenVerifier;
use Iquesters\UserManagement\Support\NameConfirmation;
use Iquesters\UserManagement\Support\Terms;
use Iquesters\UserManagement\Tests\TestCase;
use Spatie\Permission\Models\Role;

/** Someone is named by email or mobile (an event's crew): their account is found, or one is made that is not verified. */
class InvitedAccountTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Role::findOrCreate('user', 'web');
        app(Dispatcher::class)->withoutDispatchingAfterResponses();
        // Never the first account: that one becomes the super-admin.
        $this->person('admin@example.test');
    }

    private function person(string $email, array $more = [])
    {
        return UserModel::query()->forceCreate($more + ['uid' => Uid::make(), 'name' => 'Asha Rao', 'email' => $email, 'password' => Hash::make('secret'), 'status' => 'active', 'email_verified_at' => now()]);
    }

    public function test_someone_new_gets_an_account_that_is_not_verified(): void
    {
        $this->assertTrue(Accounts::available());
        $user = Accounts::invite(' Ravi@Example.test ', 'Ravi Kumar')->fresh();

        $this->assertSame(['ravi@example.test', 'Ravi Kumar', 'active'], [$user->email, $user->name, $user->status]);
        $this->assertNull($user->email_verified_at);
        $this->assertFalse(Accounts::isVerified($user));
        $this->assertSame(['user'], $user->getRoleNames()->all());
        $this->assertFalse(Terms::hasAccepted($user));
        // The name was typed by someone else: forms suggest it, but it isn't confirmed by them.
        $this->assertFalse(NameConfirmation::isConfirmed($user));
        $this->assertSame('Ravi Kumar', PersonName::real($user));
        // Nothing of the request: it is the other person's.
        $metas = UserMeta::query()->where('ref_parent', $user->id)->pluck('meta_key')->all();
        $this->assertContains('registered_at', $metas);
        $this->assertSame([], array_values(array_filter($metas, fn (string $key) => str_starts_with($key, 'registration_'))));
    }

    /** Codes by WhatsApp: off unless a super admin switches them on. */
    private function codesByWhatsapp(): void
    {
        ConfProvider::from(Module::USER_MGMT)->update(['whatsapp_login' => ['enabled' => true]]);
        ConfProvider::forget();
    }

    public function test_a_new_mobile_number_is_refused_where_no_code_can_reach_it(): void
    {
        try {
            Accounts::invite('98000 00001', 'Ravi');
            $this->fail('An account nobody can sign in to was made');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('email address', $e->getMessage());
        }
        $this->assertSame(1, UserModel::query()->count());

        // Someone whose account has the number, verified, is found by it all the same.
        $asha = $this->person('asha@example.test', ['phone' => '+919800000001', 'phone_verified_at' => now()]);
        $this->assertTrue($asha->is(Accounts::invite('98000 00001', 'Asha')));
    }

    private function refused(string $address, string $says): void
    {
        $people = UserModel::query()->count();
        try {
            Accounts::invite($address, 'Ravi');
            $this->fail("{$address} was accepted");
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString($says, $e->getMessage());
        }
        $this->assertSame($people, UserModel::query()->count());
    }

    /** It may be someone else's: refused, and whoever uses the account keeps everything. */
    public function test_an_email_nobody_proved_is_refused_and_its_account_stays_as_it_is(): void
    {
        $ravi = $this->person('ravi@example.test', ['email_verified_at' => null, 'phone' => '+919800000009']);
        $ravi->createToken('Their phone');
        $this->refused('ravi@example.test', 'sign in once with a code');
        // Also by themselves.
        $this->actingAs($ravi);
        $this->refused('ravi@example.test', 'sign in once with a code');
        $ravi = $ravi->fresh();
        $this->assertTrue(Hash::check('secret', $ravi->password));
        $this->assertSame(['+919800000009', 1], [$ravi->phone, $ravi->tokens()->count()]);

        // After a code to it they are found.
        $ravi->markEmailAsVerified();
        $this->assertTrue($ravi->is(Accounts::invite('ravi@example.test', 'Ravi')));

        // Signed in to with a verified mobile: the email may be someone else's.
        $this->person('mina@example.test', ['email_verified_at' => null, 'phone' => '+919800000008', 'phone_verified_at' => now()]);
        $this->refused('mina@example.test', 'WhatsApp number instead');

        // Made for an invitation: used again for the next one, until someone has been in without proving it.
        $tom = Accounts::invite('tom@example.test', 'Tom');
        $this->assertTrue($tom->is(Accounts::invite('tom@example.test', 'Tom')));
        UserMeta::query()->create(['ref_parent' => $tom->getKey(), 'meta_key' => 'last_login_at', 'meta_value' => now()->toDateTimeString(), 'status' => 'active']);
        $this->refused('tom@example.test', 'sign in once with a code');
    }

    public function test_a_mobile_nobody_proved_is_no_way_to_someone(): void
    {
        // Saved in Settings without a code: it may be anyone's.
        $asha = $this->person('asha@example.test', ['phone' => '+919800000001']);
        $this->refused('98000 00001', 'email address instead');
        $this->codesByWhatsapp();
        $this->refused('98000 00001', 'email address instead');
        $this->assertSame('+919800000001', $asha->fresh()->phone);

        // Made for an invitation by that mobile: used again for the next one.
        $ravi = Accounts::invite('98000 00002', 'Ravi');
        $this->assertTrue($ravi->is(Accounts::invite('+91 98000 00002', 'Ravi')));

        // An account with only a mobile and a password: whose it is, nobody knows.
        $this->person('x@example.test', ['email' => null, 'email_verified_at' => null, 'phone' => '+919800000003']);
        $this->refused('98000 00003', 'Nobody has confirmed this number');
    }

    public function test_a_mobile_number_works_too_and_is_read_as_on_the_sign_in_page(): void
    {
        $this->codesByWhatsapp();
        $user = Accounts::invite('98000 00001', 'Ravi')->fresh();

        $this->assertSame('+919800000001', $user->phone);
        $this->assertNull($user->phone_verified_at);
        $this->assertNull($user->email);
        // Every way to type it is that one person.
        foreach (['+91 98000 00001', '098000 00001', '91 98000 00001', '98000-00001'] as $typed) {
            $this->assertTrue($user->is(Accounts::invite($typed, 'Someone')), $typed);
        }
        // Another country's, with its code; and what is no mobile number.
        $this->assertSame('+447400123456', Accounts::invite('+44 7400 123456', 'Tom')->phone);
        foreach (['123456', '0109800000001', '+91 12345 67890', '+999 98000 00001'] as $typed) {
            $this->refused($typed, 'WhatsApp number with its country code');
        }
    }

    public function test_an_account_that_is_there_is_used_as_it_is(): void
    {
        $asha = $this->person('asha@example.test');
        $before = $asha->fresh()->toArray();

        $this->assertTrue($asha->is(Accounts::invite('ASHA@example.test', 'Another name')));
        $this->assertSame($before, $asha->fresh()->toArray());
        $this->assertSame(2, UserModel::query()->count());
    }

    public function test_a_wrong_address_or_an_account_that_may_not_sign_in_is_refused(): void
    {
        $this->person('off@example.test', ['status' => 'inactive']);
        $this->person('leaving@example.test', ['deletion_requested_at' => now()]);

        foreach (['', 'ravi', 'ravi@', '12345', 'off@example.test', 'leaving@example.test'] as $address) {
            try {
                Accounts::invite($address, 'Ravi');
                $this->fail("{$address} was accepted");
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertSame(3, UserModel::query()->count());
    }

    public function test_the_first_code_verifies_the_account_and_records_the_terms(): void
    {
        $ravi = Accounts::invite('ravi@example.test', 'Ravi Kumar');
        $api = '/api/user-management/v1/auth';

        // An app shows what this says: the Terms, as for someone new.
        $this->postJson("{$api}/code/request", ['identifier' => 'ravi@example.test'])->assertOk()
            ->assertJsonPath('response_schema.data.status', 'existing')
            ->assertJsonPath('response_schema.data.terms_required', true)
            ->assertJsonPath('response_schema.data.terms_links', Terms::links());
        OtpAttempt::query()->where('identifier_value', 'ravi@example.test')->where('status', 'active')->update(['code_hash' => Hash::make('482913')]);
        // Without the agreement they don't get in, and the code still works afterwards.
        $this->postJson("{$api}/code/verify", ['identifier' => 'ravi@example.test', 'code' => '482913', 'device_name' => 'Phone'])
            ->assertStatus(422)->assertJsonValidationErrors('accept_terms', 'response_schema.errors');
        $this->assertFalse(Accounts::isVerified($ravi->fresh()));
        $this->postJson("{$api}/code/verify", ['identifier' => 'ravi@example.test', 'code' => '482913', 'device_name' => 'Phone', 'accept_terms' => true])
            ->assertOk()
            ->assertJsonPath('response_schema.data.user.email', 'ravi@example.test');

        $ravi = $ravi->fresh();
        $this->assertTrue(Accounts::isVerified($ravi));
        $this->assertTrue(Terms::hasAccepted($ravi));
        $this->assertFalse(NameConfirmation::isConfirmed($ravi));
        $this->assertSame(2, UserModel::query()->count());

        // From then on it is an account like any other: not asked again.
        $this->postJson("{$api}/code/request", ['identifier' => 'ravi@example.test'])->assertOk()->assertJsonPath('response_schema.data.terms_required', false);
    }

    public function test_the_first_google_sign_in_asks_for_the_terms_too(): void
    {
        ConfProvider::from(Module::USER_MGMT)->update(['social_login' => ['enabled' => true, 'o_auth_providers' => ['google' => ['enabled' => true, 'client_id' => 'shoz']]]]);
        ConfProvider::forget();
        $this->mock(GoogleIdTokenVerifier::class)->shouldReceive('verify')->andReturn(['email' => 'ravi@example.test', 'name' => 'Ravi K', 'sub' => 'g-1']);
        $ravi = Accounts::invite('ravi@example.test', 'Ravi Kumar');
        $google = fn (array $more = []) => $this->postJson('/api/user-management/v1/auth/google', $more + ['id_token' => 'x', 'device_name' => 'Phone']);

        $google()->assertStatus(422)->assertJsonValidationErrors('accept_terms', 'response_schema.errors');
        $this->assertFalse(Accounts::isVerified($ravi->fresh()));
        $google(['accept_terms' => true])->assertOk()->assertJsonPath('response_schema.data.created', false);
        $this->assertTrue(Accounts::isVerified($ravi->fresh()));
        $this->assertTrue(Terms::hasAccepted($ravi));
        $google()->assertOk();
    }

    public function test_an_address_is_shown_partly_hidden(): void
    {
        $this->codesByWhatsapp();
        $this->assertSame('ra**@example.test', Accounts::maskedAddress(Accounts::invite('ravi@example.test', 'Ravi')));
        $this->assertSame('+********0001', Accounts::maskedAddress(Accounts::invite('9800000001', 'Ravi')));
        // Named by their mobile: the module gives only that, so their email isn't shown.
        $asha = $this->person('asha@example.test', ['phone' => '+919800000002']);
        $this->assertSame('+********0002', Accounts::maskedAddress((object) ['phone' => $asha->phone]));
    }
}
