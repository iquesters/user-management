<?php

namespace Iquesters\UserManagement\Tests\Feature;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\AccountLifecycle;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\UserManagement\Contracts\WhatsAppOtpSender;
use Iquesters\UserManagement\Database\Seeders\UserManagementSeeder;
use Iquesters\UserManagement\Models\OtpAttempt;
use Iquesters\UserManagement\Models\UserMeta;
use Iquesters\UserManagement\Support\AccountMerge;
use Iquesters\UserManagement\Support\SetupState;
use Iquesters\UserManagement\Tests\Fixtures\User;
use Iquesters\UserManagement\Tests\TestCase;
use Spatie\Permission\Models\Role;

/**
 * Adding or changing the email or mobile, and merging two accounts, like Wiimo: a code
 * first; another account's only said after it; merging moves everything into this account.
 */
class AccountMergeTest extends TestCase
{
    private const API = '/api/user-management/v1/auth';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('mail.default', 'array');
        $app['config']->set('mail.from', ['address' => 'noreply@example.test', 'name' => 'Mailer']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        SetupState::markConfigured();
        Role::findOrCreate('user', 'web');
        app(Dispatcher::class)->withoutDispatchingAfterResponses();
    }

    protected function tearDown(): void
    {
        AccountLifecycle::mover('test-records', fn () => []);
        parent::tearDown();
    }

    /** The code just sent to this address, set to a known one (codes are stored hashed). */
    private function knownCode(string $email, string $code = '482913'): string
    {
        OtpAttempt::query()->where('identifier_value', $email)->where('status', 'active')->update(['code_hash' => Hash::make($code)]);

        return $code;
    }

    private function sentSubjects(): array
    {
        return array_map(fn ($m) => $m->getOriginalMessage()->getSubject(), iterator_to_array(app('mailer')->getSymfonyTransport()->messages()));
    }

    /** Signed up with a mobile number only (no email yet). */
    private function mobileOnly(string $phone = '+919800000001'): User
    {
        return $this->makeUser('user', ['name' => 'Asha Roy', 'email' => null, 'email_verified_at' => null, 'phone' => $phone, 'phone_verified_at' => now()]);
    }

    public function test_a_free_email_is_added_once_its_code_is_typed(): void
    {
        $user = $this->mobileOnly();
        $token = $user->createToken('app:x#Phone', ['app'])->plainTextToken;

        $this->withToken($token)->postJson(self::API.'/me/contact/code', ['identifier' => 'Asha@Example.test'])->assertOk()
            ->assertJsonPath('response_schema.data.identifier_type', 'email')
            ->assertJsonPath('response_schema.data.delivery_channel', 'email');
        $this->assertNull($user->fresh()->email, 'nothing changes before the code');
        // Worded as confirming the email, not as signing in.
        $subjects = $this->sentSubjects();
        $this->assertStringContainsString('code to confirm your email', (string) end($subjects));

        $this->withToken($token)->postJson(self::API.'/me/contact/verify', ['identifier' => 'asha@example.test', 'code' => '000000'])
            ->assertStatus(422)->assertJsonValidationErrors('code', 'response_schema.errors');
        $this->withToken($token)->postJson(self::API.'/me/contact/verify', ['identifier' => 'asha@example.test', 'code' => $this->knownCode('asha@example.test')])->assertOk()
            ->assertJsonPath('response_schema.data.status', 'saved')
            ->assertJsonPath('response_schema.data.can_merge', false)
            ->assertJsonPath('response_schema.data.user.email', 'asha@example.test');
        $this->assertNotNull($user->fresh()->email_verified_at);

        // Its own again: refused before any code is sent.
        $this->withToken($token)->postJson(self::API.'/me/contact/code', ['identifier' => 'asha@example.test'])
            ->assertStatus(422)->assertJsonValidationErrors('identifier', 'response_schema.errors');
    }

    public function test_an_email_google_signs_in_by_is_said_to_be_googles_and_cant_be_changed(): void
    {
        $google = $this->makeUser('user', ['name' => 'Mitra Sen', 'email' => 'mitra@example.test', 'email_verified_at' => now()]);
        $google->setMeta('google_id', 'g-77');
        $token = $google->createToken('app:x#Phone', ['app'])->plainTextToken;

        $this->withToken($token)->getJson(self::API.'/me')->assertOk()->assertJsonPath('response_schema.data.user.email_from_google', true);
        $this->withToken($token)->postJson(self::API.'/me/contact/code', ['identifier' => 'other@example.test'])
            ->assertStatus(422)->assertJsonValidationErrors('identifier', 'response_schema.errors');

        // Not Google's: it can be changed. (Forgotten after making the person: that asks who is signed in.)
        $own = $this->makeUser('user', ['name' => 'Asha Roy', 'email' => 'asha@example.test', 'email_verified_at' => now()]);
        $token = $own->createToken('app:x#Phone', ['app'])->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson(self::API.'/me')->assertOk()
            ->assertJsonPath('response_schema.data.user.email_from_google', false);
    }

    public function test_another_accounts_email_is_combined_into_this_one_after_the_code_and_the_box(): void
    {
        $keep = $this->mobileOnly();
        $other = $this->makeUser('organiser', ['name' => 'Asha R', 'email' => 'old@example.test']);
        $other->setMeta('google_id', 'g-123');
        $otherToken = $other->createToken('app:y#Tablet', ['app'])->plainTextToken;
        $token = $keep->createToken('app:x#Phone', ['app'])->plainTextToken;
        $moved = [];
        AccountLifecycle::mover('test-records', function (int $from, int $to) use (&$moved) {
            $moved[] = [$from, $to];

            return ['Both accounts were registered for Alumni Meet: both registrations are kept.'];
        });

        // A code goes to any address: whether it has an account is only said after the code.
        $this->withToken($token)->postJson(self::API.'/me/contact/code', ['identifier' => 'old@example.test'])->assertOk();
        $verified = $this->withToken($token)->postJson(self::API.'/me/contact/verify', ['identifier' => 'old@example.test', 'code' => $this->knownCode('old@example.test')])->assertOk()
            ->assertJsonPath('response_schema.data.status', 'other_account')
            ->assertJsonPath('response_schema.data.can_merge', true)
            ->assertJsonPath('response_schema.data.refusals', []);
        $this->assertNotSame('old@example.test', $verified->json('response_schema.data.other.email'), 'shown masked');
        $mergeToken = $verified->json('response_schema.data.merge_token');
        $this->assertNull($keep->fresh()->email, 'nothing changes before they agree');

        $this->withToken($token)->postJson(self::API.'/me/merge', ['merge_token' => $mergeToken])
            ->assertStatus(422)->assertJsonValidationErrors('accept_terms', 'response_schema.errors');
        $this->withToken($token)->postJson(self::API.'/me/merge', ['merge_token' => 'not-it', 'accept_terms' => true])
            ->assertStatus(422)->assertJsonValidationErrors('merge_token', 'response_schema.errors');

        $this->withToken($token)->postJson(self::API.'/me/merge', ['merge_token' => $mergeToken, 'accept_terms' => true])->assertOk()
            ->assertJsonPath('response_schema.data.notes.0', 'Both accounts were registered for Alumni Meet: both registrations are kept.')
            ->assertJsonPath('response_schema.data.user.email', 'old@example.test');

        // This account: both sign-in details, the other's role and Google link, its things.
        $keep = $keep->fresh();
        $this->assertSame('old@example.test', $keep->email);
        $this->assertSame('+919800000001', $keep->phone);
        $this->assertTrue($keep->hasRole('organiser'));
        $this->assertSame('g-123', UserMeta::query()->where('ref_parent', $keep->id)->where('meta_key', 'google_id')->value('meta_value'));
        $this->assertSame([[(int) $other->id, (int) $keep->id]], $moved);

        // The other: stopped, signed out, nothing to sign in with.
        $other = $other->fresh();
        $this->assertSame(AccountMerge::STATUS_MERGED, $other->status);
        $this->assertNull($other->email);
        $this->assertSame(0, $other->tokens()->count());
        $this->assertSame((string) $keep->uid, $other->getMeta('merged_into'));
        $this->app['auth']->forgetGuards();
        $this->withToken($otherToken)->getJson(self::API.'/me')->assertUnauthorized();
        $this->assertNotEmpty(array_filter($this->sentSubjects(), fn ($s) => str_ends_with($s, 'accounts were merged')));
        // Everyone is told, each address once: the other account's email (now this one's) too.
        $toOld = array_filter(iterator_to_array(app('mailer')->getSymfonyTransport()->messages()),
            fn ($m) => $m->getOriginalMessage()->getTo()[0]->getAddress() === 'old@example.test' && str_contains($m->getOriginalMessage()->getSubject(), 'merged'));
        $this->assertCount(1, $toOld);

        // The offer is used up.
        $this->withToken($token)->postJson(self::API.'/me/merge', ['merge_token' => $mergeToken, 'accept_terms' => true])
            ->assertStatus(422)->assertJsonValidationErrors('merge_token', 'response_schema.errors');
    }

    public function test_a_code_stopped_by_a_send_limit_is_said_not_pretended(): void
    {
        $user = $this->mobileOnly();
        $token = $user->createToken('app:x#Phone', ['app'])->plainTextToken;
        // 5 codes an hour from one network (whatsapp_login.max_send_per_hour): the 6th isn't sent.
        foreach (range(1, 5) as $i) {
            $this->withToken($token)->postJson(self::API.'/me/contact/code', ['identifier' => "free{$i}@example.test"])->assertOk();
        }
        $this->withToken($token)->postJson(self::API.'/me/contact/code', ['identifier' => 'free6@example.test'])
            ->assertStatus(422)->assertJsonPath('response_schema.errors.identifier.0', AccountMerge::LIMITED);
        $this->assertSame(0, OtpAttempt::query()->where('identifier_value', 'free6@example.test')->count());
    }

    public function test_combining_tells_both_emails_when_this_accounts_email_is_replaced(): void
    {
        $keep = $this->makeUser('user', ['email' => 'asha@example.test', 'email_verified_at' => now(), 'phone' => null, 'phone_verified_at' => null]);
        $this->makeUser('user', ['email' => 'asha.work@example.test', 'phone' => null]);
        $token = $keep->createToken('app:x#Phone', ['app'])->plainTextToken;

        $this->withToken($token)->postJson(self::API.'/me/contact/code', ['identifier' => 'asha.work@example.test'])->assertOk();
        $this->withToken($token)->postJson(self::API.'/me/contact/verify', ['identifier' => 'asha.work@example.test', 'code' => $this->knownCode('asha@example.test'), 'two_step' => true])
            ->assertJsonPath('response_schema.data.status', 'code_sent');
        $mergeToken = $this->withToken($token)->postJson(self::API.'/me/contact/verify', ['identifier' => 'asha.work@example.test', 'code' => $this->knownCode('asha.work@example.test')])
            ->assertJsonPath('response_schema.data.can_merge', true)->json('response_schema.data.merge_token');
        $this->withToken($token)->postJson(self::API.'/me/merge', ['merge_token' => $mergeToken, 'accept_terms' => true])->assertOk();

        $this->assertSame('asha.work@example.test', $keep->fresh()->email);
        $told = array_map(fn ($m) => $m->getOriginalMessage()->getTo()[0]->getAddress(), array_filter(iterator_to_array(app('mailer')->getSymfonyTransport()->messages()),
            fn ($m) => str_ends_with($m->getOriginalMessage()->getSubject(), 'accounts were merged')));
        sort($told);
        $this->assertSame(['asha.work@example.test', 'asha@example.test'], array_values($told));
    }

    public function test_combining_is_refused_when_something_would_be_lost(): void
    {
        $keep = $this->makeUser('user', ['email' => 'keep@example.test', 'phone' => '+919800000001']);
        $token = $keep->createToken('app:x#Phone', ['app'])->plainTextToken;

        // Two different mobile numbers: one would be lost.
        $this->makeUser('user', ['email' => 'two@example.test', 'phone' => '+919800000002']);
        // Its email would be replaced: first the code to the email it has.
        $this->withToken($token)->postJson(self::API.'/me/contact/code', ['identifier' => 'two@example.test'])->assertOk()
            ->assertJsonPath('response_schema.data.confirm_current', true);
        $this->withToken($token)->postJson(self::API.'/me/contact/verify', ['identifier' => 'two@example.test', 'code' => $this->knownCode('keep@example.test'), 'two_step' => true])
            ->assertJsonPath('response_schema.data.status', 'code_sent');
        $this->withToken($token)->postJson(self::API.'/me/contact/verify', ['identifier' => 'two@example.test', 'code' => $this->knownCode('two@example.test')])->assertOk()
            ->assertJsonPath('response_schema.data.status', 'other_account')
            ->assertJsonPath('response_schema.data.can_merge', false)
            ->assertJsonPath('response_schema.data.merge_token', null)
            ->assertJsonPath('response_schema.data.refusals.0', 'The two accounts have different mobile numbers, so they can\'t be merged here.');

        // A super admin's account.
        $admin = $this->makeUser('super-admin', ['email' => 'admin@example.test']);
        $this->assertContains('Accounts of super admins can\'t be merged here. Please contact support.', AccountMerge::refusals($keep, $admin, 'email'));

        // Different Google accounts.
        $keep->setMeta('google_id', 'g-1');
        $google = $this->makeUser('user', ['email' => 'g2@example.test']);
        $google->setMeta('google_id', 'g-2');
        $this->assertContains('The two accounts are linked to different Google accounts, so they can\'t be merged here.', AccountMerge::refusals($keep, $google, 'phone'));
        // A Google account's email is never replaced by merging.
        $plain = $this->makeUser('user', ['email' => 'plain@example.test', 'phone' => null]);
        $this->assertContains('Your email comes from your Google account, so it can\'t be changed here.', AccountMerge::refusals($keep, $plain, 'email'));

        // A Google account's email changes in Google: refused before a code is sent.
        $this->withToken($token)->postJson(self::API.'/me/contact/code', ['identifier' => 'new@example.test'])
            ->assertStatus(422)
            ->assertJsonPath('response_schema.errors.identifier.0', 'Your email comes from your Google account, so it can\'t be changed here.');

        $this->assertSame('keep@example.test', $keep->fresh()->email);
    }

    public function test_a_mobile_typed_without_its_country_code_is_taken_as_indian(): void
    {
        // The website's form has no country box: "98000 00001" must not become a number abroad.
        $this->assertSame('+919800000001', AccountMerge::resolve('98000 00001')['normalized_identifier']);
        $this->assertSame('+447700900123', AccountMerge::resolve('+44 7700 900123')['normalized_identifier']);
        $this->assertSame('+447700900123', AccountMerge::resolve('7700 900123', '+44')['normalized_identifier']);
        $this->assertSame('asha@example.test', AccountMerge::resolve('Asha@Example.test')['normalized_identifier']);
    }

    public function test_settings_on_the_website_adds_or_combines_with_form_schemas(): void
    {
        $this->seed(UserManagementSeeder::class);
        $keep = $this->mobileOnly();
        $this->makeUser('user', ['email' => 'old@example.test']);
        $this->actingAs($keep);

        $this->get('/settings?tab=contact')->assertOk()
            ->assertSee('Sign-in details')
            ->assertSee('+919800000001')
            ->assertSee('id="account-contact"', false);

        // Not started: the steps go back to Settings.
        $this->get('/settings/contact/verify')->assertRedirect(route('settings', ['tab' => 'contact']));

        $this->postJson('/settings/contact/code', ['identifier' => 'old@example.test'])->assertOk()
            ->assertJsonPath('redirect_url', route('settings.contact.verify'));
        $this->get('/settings/contact/verify')->assertOk()
            ->assertSee('Enter the code we sent to')
            ->assertSee('id="account-contact-verify"', false);

        $this->postJson('/settings/contact/verify', ['code' => '000000'])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->postJson('/settings/contact/verify', ['code' => $this->knownCode('old@example.test')])->assertOk()
            ->assertJsonPath('redirect_url', route('settings.contact.merge'));
        $this->get('/settings/contact/merge')->assertOk()
            ->assertSee('Merge your accounts?')
            ->assertSee('id="account-merge"', false)
            ->assertSee('No, keep them separate');

        $this->postJson('/settings/contact/merge', [])->assertStatus(422)->assertJsonValidationErrors('accept_terms');
        $this->postJson('/settings/contact/merge', ['accept_terms' => '1'])->assertOk()
            ->assertJsonPath('redirect_url', route('settings', ['tab' => 'contact']));

        $this->assertSame('old@example.test', $keep->fresh()->email);
        $this->get('/settings/contact/merge')->assertRedirect(route('settings', ['tab' => 'contact']));
    }

    public function test_changing_the_email_checks_its_them_first_then_signs_out_other_devices_and_tells_the_old_email(): void
    {
        $user = $this->makeUser('user', ['name' => 'Asha Roy', 'email' => 'asha@example.test', 'email_verified_at' => now(), 'phone' => null, 'phone_verified_at' => null]);
        $token = $user->createToken('app:x#Phone', ['app'])->plainTextToken;
        $user->createToken('app:y#Tablet', ['app']);
        $verify = fn (string $code, bool $twoStep = true) => $this->withToken($token)->postJson(self::API.'/me/contact/verify', ['identifier' => 'new@example.test', 'code' => $code, 'two_step' => $twoStep]);

        // Without step 1 there's nothing to check against.
        $verify('482913')->assertStatus(422)->assertJsonValidationErrors('code', 'response_schema.errors');

        // The first code goes to the email the account has; nothing to the new one yet.
        $this->withToken($token)->postJson(self::API.'/me/contact/code', ['identifier' => 'new@example.test'])->assertOk()
            ->assertJsonPath('response_schema.data.confirm_current', true)
            ->assertJsonPath('response_schema.data.delivery_channel', 'email');
        $this->assertSame(0, OtpAttempt::query()->where('identifier_value', 'new@example.test')->count());

        $verify('000000')->assertStatus(422);
        $verify($this->knownCode('asha@example.test'))->assertOk()
            ->assertJsonPath('response_schema.data.status', 'code_sent');
        $this->assertSame('asha@example.test', $user->fresh()->email, 'not changed before the new code');

        $verify($this->knownCode('new@example.test'))->assertOk()->assertJsonPath('response_schema.data.status', 'saved');
        $this->assertSame('new@example.test', $user->fresh()->email);
        $this->assertSame(['app:x#Phone'], $user->tokens()->pluck('name')->all(), 'only this device stays signed in');
        $this->assertNotEmpty(array_filter($this->sentSubjects(), fn ($s) => str_contains($s, 'sign-in details were changed')));
    }

    /** Codes to mobiles on, sent nowhere. */
    private function whatsAppCodes(): void
    {
        ConfProvider::from(Module::USER_MGMT)->update(['whatsapp_login' => ['enabled' => true]]);
        app()->instance(WhatsAppOtpSender::class, new class implements WhatsAppOtpSender
        {
            public function sendOtp(string $recipient, string $otp, array $context = []): array
            {
                return ['delivery_status' => 'sent'];
            }
        });
    }

    public function test_adding_a_mobile_checks_its_them_first_and_tells_the_email(): void
    {
        $this->whatsAppCodes();
        $user = $this->makeUser('user', ['name' => 'Asha Roy', 'email' => 'asha@example.test', 'email_verified_at' => now(), 'phone' => null, 'phone_verified_at' => null]);
        $token = $user->createToken('app:x#Phone', ['app'])->plainTextToken;
        $verify = fn (string $code) => $this->withToken($token)->postJson(self::API.'/me/contact/verify', ['identifier' => '+919800000009', 'code' => $code, 'two_step' => true]);

        // A code to the email first: with only a stolen token there is no way on.
        $this->withToken($token)->postJson(self::API.'/me/contact/code', ['identifier' => '+919800000009'])->assertOk()
            ->assertJsonPath('response_schema.data.confirm_current', true)
            ->assertJsonPath('response_schema.data.delivery_channel', 'email');
        $this->assertSame(0, OtpAttempt::query()->where('identifier_value', '+919800000009')->count());
        // Nor by saving it in Settings: it would sign in.
        $this->withToken($token)->patchJson(self::API.'/me', ['name' => 'Asha Roy', 'phone_code' => '+91', 'phone' => '9800000009'])
            ->assertStatus(422)->assertJsonValidationErrors('phone', 'response_schema.errors');
        $this->assertNull($user->fresh()->phone);

        $verify($this->knownCode('asha@example.test'))->assertOk()->assertJsonPath('response_schema.data.status', 'code_sent');
        $verify($this->knownCode('+919800000009'))->assertOk()->assertJsonPath('response_schema.data.status', 'saved');
        $this->assertSame('+919800000009', $user->fresh()->phone);
        $changed = fn () => count(array_filter($this->sentSubjects(), fn ($s) => str_contains($s, 'sign-in details were changed')));
        $this->assertSame(1, $changed(), 'the email is told');

        // Removed: told too. Not when no verified email is left to sign in with.
        $this->withToken($token)->patchJson(self::API.'/me', ['name' => 'Asha Roy', 'phone_code' => '+91', 'phone' => ''])->assertOk();
        $this->assertNull($user->fresh()->phone);
        $this->assertSame(2, $changed());
        $user->fresh()->forceFill(['phone' => '+919800000009', 'phone_verified_at' => now(), 'email_verified_at' => null])->save();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->patchJson(self::API.'/me', ['name' => 'Asha Roy', 'phone_code' => '+91', 'phone' => ''])->assertStatus(422);
        $this->assertSame('+919800000009', $user->fresh()->phone);
    }

    public function test_a_forms_own_verify_names_the_address_each_code_went_to(): void
    {
        $user = $this->makeUser('user', ['name' => 'Asha Roy', 'email' => 'asha@example.test', 'email_verified_at' => now(), 'phone' => null, 'phone_verified_at' => null]);
        $masked = fn (string $email) => AccountMerge::resolve($email)['masked_identifier'];
        $this->actingAs($user);

        $this->postJson('/settings/contact/code', ['identifier' => 'new@example.test', 'inline' => true])->assertOk()
            ->assertJsonPath('confirm_current', true)
            ->assertJsonPath('masked_identifier', $masked('asha@example.test'));
        $this->postJson('/settings/contact/verify', ['code' => $this->knownCode('asha@example.test'), 'inline' => true])->assertOk()
            ->assertJsonPath('status', 'code_sent')
            ->assertJsonPath('masked_identifier', $masked('new@example.test'))
            ->assertJsonMissingPath('redirect_url');
        $this->postJson('/settings/contact/verify', ['code' => $this->knownCode('new@example.test'), 'inline' => true])->assertOk()
            ->assertJsonPath('status', 'saved');
        $this->assertSame('new@example.test', $user->fresh()->email);
    }

    public function test_a_change_on_the_website_keeps_only_its_own_session(): void
    {
        config(['session.driver' => 'database']);
        $user = $this->makeUser('user', ['name' => 'Asha Roy', 'email' => 'asha@example.test']);
        $user->createToken('web-app'); // the admin pages' token of older versions: they use the session now
        $user->createToken('app:y#Tablet', ['app']);
        foreach (['this-session', 'another-browser'] as $id) {
            DB::table('sessions')->insert(['id' => $id, 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);
        }

        AccountMerge::signOutOthers($user, null, 'this-session');

        $this->assertSame([], $user->tokens()->pluck('name')->all());
        $this->assertSame(['this-session'], DB::table('sessions')->where('user_id', $user->id)->pluck('id')->all());
    }

    public function test_an_older_app_gets_the_second_step_under_the_code_box(): void
    {
        $user = $this->makeUser('user', ['name' => 'Asha Roy', 'email' => 'asha@example.test', 'email_verified_at' => now(), 'phone' => null, 'phone_verified_at' => null]);
        $token = $user->createToken('app:x#Phone', ['app'])->plainTextToken;
        $this->withToken($token)->postJson(self::API.'/me/contact/code', ['identifier' => 'new@example.test'])->assertOk();
        $this->withToken($token)->postJson(self::API.'/me/contact/verify', ['identifier' => 'new@example.test', 'code' => $this->knownCode('asha@example.test')])
            ->assertStatus(422)->assertJsonPath('message', 'Thanks, that\'s you. Now enter the code we sent to '.AccountMerge::resolve('new@example.test')['masked_identifier'].'.');
        $this->withToken($token)->postJson(self::API.'/me/contact/verify', ['identifier' => 'new@example.test', 'code' => $this->knownCode('new@example.test')])->assertOk()
            ->assertJsonPath('response_schema.data.status', 'saved');
    }

    public function test_settings_cant_change_a_verified_mobile(): void
    {
        $user = $this->mobileOnly();
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        \Iquesters\UserManagement\Support\AccountPhone::save($user, '+91', '9800000002');
    }

    public function test_a_code_verifies_this_accounts_own_unverified_email_or_mobile(): void
    {
        // A mobile saved in Settings is the account's but not verified: a code may verify it.
        $user = $this->makeUser('user', ['name' => 'Asha Roy', 'email' => 'asha@example.test', 'email_verified_at' => null, 'phone' => '+919800000001', 'phone_verified_at' => null]);
        $this->assertNull(AccountMerge::cannotChange($user, AccountMerge::resolve('98000 00001')));
        $verified = $user->replicate()->forceFill(['phone_verified_at' => now()]);
        $this->assertNotNull(AccountMerge::cannotChange($verified, AccountMerge::resolve('98000 00001')), 'verified already: nothing to do');

        // A form's own box with Verify on the website ("inline"): what's theirs and verified, then
        // the code typed there, the page staying.
        $this->actingAs($user);
        $this->getJson('/settings/contact/status')->assertOk()
            ->assertJsonPath('email', 'asha@example.test')
            ->assertJsonPath('email_verified', false)
            ->assertJsonPath('phone_code', '+91')
            ->assertJsonPath('phone_verified', false)
            ->assertJsonPath('phone_codes', false); // WhatsApp sign-in off: no Verify for a mobile
        $this->postJson('/settings/contact/code', ['identifier' => 'asha@example.test', 'inline' => true])->assertOk()
            ->assertJsonPath('delivery_channel', 'email')
            ->assertJsonMissingPath('redirect_url');
        $this->postJson('/settings/contact/verify', ['code' => '000000', 'inline' => true])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->postJson('/settings/contact/verify', ['code' => $this->knownCode('asha@example.test'), 'inline' => true])->assertOk()
            ->assertJsonPath('status', 'saved')
            ->assertJsonPath('message', 'Email address verified.')
            ->assertJsonMissingPath('redirect_url');
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertFalse(session()->has('success'), 'no message left waiting for the next page');
        $this->getJson('/settings/contact/status')->assertJsonPath('email_verified', true);

        // The app's endpoints: the same (the mobile's code goes by WhatsApp, so the email is used here).
        $user->forceFill(['email_verified_at' => null])->save();
        $token = $user->createToken('app:x#Phone', ['app'])->plainTextToken;
        $this->withToken($token)->postJson(self::API.'/me/contact/code', ['identifier' => 'asha@example.test'])->assertOk();
        $this->withToken($token)->postJson(self::API.'/me/contact/verify', ['identifier' => 'asha@example.test', 'code' => $this->knownCode('asha@example.test')])->assertOk()
            ->assertJsonPath('response_schema.data.status', 'saved')
            ->assertJsonPath('response_schema.data.user.email_verified', true);
    }
}
