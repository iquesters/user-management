<?php

namespace Iquesters\UserManagement\Tests\Feature;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Hash;
use Iquesters\Foundation\Support\Accounts;
use Iquesters\Foundation\Support\PersonName;
use Iquesters\Foundation\Support\Uid;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\UserManagement\Models\OtpAttempt;
use Iquesters\UserManagement\Models\UserMeta;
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

    public function test_a_mobile_number_works_too_and_is_read_as_on_the_sign_in_page(): void
    {
        $user = Accounts::invite('98000 00001', 'Ravi')->fresh();

        $this->assertSame('+919800000001', $user->phone);
        $this->assertNull($user->phone_verified_at);
        $this->assertNull($user->email);
        $this->assertTrue($user->is(Accounts::invite('+91 98000 00001', 'Someone')));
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

        $this->postJson("{$api}/code/request", ['identifier' => 'ravi@example.test'])->assertOk();
        OtpAttempt::query()->where('identifier_value', 'ravi@example.test')->where('status', 'active')->update(['code_hash' => Hash::make('482913')]);
        $this->postJson("{$api}/code/verify", ['identifier' => 'ravi@example.test', 'code' => '482913', 'device_name' => 'Phone', 'accept_terms' => true])
            ->assertOk()
            ->assertJsonPath('response_schema.data.user.email', 'ravi@example.test');

        $ravi = $ravi->fresh();
        $this->assertTrue(Accounts::isVerified($ravi));
        $this->assertTrue(Terms::hasAccepted($ravi));
        $this->assertFalse(NameConfirmation::isConfirmed($ravi));
        $this->assertSame(2, UserModel::query()->count());
    }

    public function test_an_address_is_shown_partly_hidden(): void
    {
        $this->assertSame('ra**@example.test', Accounts::maskedAddress(Accounts::invite('ravi@example.test', 'Ravi')));
        $this->assertSame('+********0001', Accounts::maskedAddress(Accounts::invite('9800000001', 'Ravi')));
    }
}
