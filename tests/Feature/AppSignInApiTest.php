<?php

namespace Iquesters\UserManagement\Tests\Feature;

use Illuminate\Support\Facades\Hash;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\UserManagement\Models\OtpAttempt;
use Iquesters\UserManagement\Support\NameConfirmation;
use Iquesters\UserManagement\Support\Terms;
use Iquesters\UserManagement\Services\SignIn\SignInService;
use Iquesters\UserManagement\Tests\TestCase;

/** Sign-in for apps: /api/user-management/v1/auth/… returns a token per device. */
class AppSignInApiTest extends TestCase
{
    private const API = '/api/user-management/v1/auth';

    // Answers come in foundation's envelope: data under response_schema.data, refused fields under response_schema.errors.

    protected function setUp(): void
    {
        parent::setUp();
        \Spatie\Permission\Models\Role::findOrCreate('user', 'web'); // new accounts get the default role
        app(\Illuminate\Contracts\Bus\Dispatcher::class)->withoutDispatchingAfterResponses();
    }

    /** The code just sent, set to a known one (codes are stored hashed). */
    private function knownCode(string $email, string $code = '482913'): string
    {
        OtpAttempt::query()->where('identifier_value', $email)->where('status', 'active')->update(['code_hash' => Hash::make($code)]);

        return $code;
    }

    public function test_a_new_person_signs_up_with_an_email_code_and_gets_a_token(): void
    {
        $this->postJson(self::API.'/code/request', ['identifier' => 'Pritam@Example.test'])
            ->assertOk()
            ->assertJsonPath('response_schema.data.status', 'new')
            ->assertJsonPath('response_schema.data.delivery_channel', 'email')
            ->assertJsonPath('response_schema.data.terms_required', true);
        // How the code went out: columns of the attempt, not metas.
        $attempt = OtpAttempt::query()->where('identifier_value', 'pritam@example.test')->sole();
        $this->assertSame(['127.0.0.1', 'sent', 'Symfony'], [$attempt->request_ip, $attempt->delivery_status, $attempt->user_agent]);
        $this->assertNotNull($attempt->delivery_status_updated_at);
        $this->assertSame(0, $attempt->metas()->count());
        $code = $this->knownCode('pritam@example.test');

        // The agreement is needed for a new account.
        $this->postJson(self::API.'/code/verify', ['identifier' => 'pritam@example.test', 'code' => $code, 'device_name' => 'Pixel 7'])
            ->assertStatus(422)->assertJsonValidationErrors('accept_terms', 'response_schema.errors');

        $response = $this->postJson(self::API.'/code/verify', [
            'identifier' => 'pritam@example.test', 'code' => $code, 'device_name' => 'Pixel 7', 'device_id' => 'device-1', 'accept_terms' => true,
        ])->assertCreated()->assertJsonPath('response_schema.data.created', true)->assertJsonPath('response_schema.data.user.email', 'pritam@example.test');

        // No name typed: guessed ("Pritam"), not theirs, so forms leave Name empty.
        $user = UserModel::query()->where('email', 'pritam@example.test')->firstOrFail();
        $this->assertSame('Pritam', $user->name);
        $this->assertFalse(NameConfirmation::isConfirmed($user));
        $response->assertJsonPath('response_schema.data.user.own_name', null);
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue(Terms::hasAccepted($user));

        // The token works for the signed-in calls.
        $token = $response->json('response_schema.data.token');
        $this->withToken($token)->getJson(self::API.'/me')->assertOk()->assertJsonPath('response_schema.data.user.email', 'pritam@example.test');
    }

    public function test_an_existing_person_signs_in_and_a_wrong_code_is_refused(): void
    {
        $this->postJson(self::API.'/code/request', ['identifier' => 'sourav@example.test'])->assertOk();
        $this->postJson(self::API.'/code/verify', ['identifier' => 'sourav@example.test', 'code' => $this->knownCode('sourav@example.test'), 'device_name' => 'Phone', 'name' => 'Sourav Das', 'accept_terms' => true])->assertCreated();
        $this->assertTrue(NameConfirmation::isConfirmed(UserModel::query()->where('email', 'sourav@example.test')->firstOrFail())); // typed: theirs

        $this->postJson(self::API.'/code/request', ['identifier' => 'sourav@example.test'])->assertOk()->assertJsonPath('response_schema.data.status', 'existing');
        $this->postJson(self::API.'/code/verify', ['identifier' => 'sourav@example.test', 'code' => '000000', 'device_name' => 'Phone'])
            ->assertStatus(422)->assertJsonValidationErrors('code', 'response_schema.errors');
        $this->postJson(self::API.'/code/verify', ['identifier' => 'sourav@example.test', 'code' => $this->knownCode('sourav@example.test'), 'device_name' => 'Phone'])
            ->assertOk()->assertJsonPath('response_schema.data.created', false)->assertJsonPath('response_schema.data.user.own_name', 'Sourav Das');
    }

    public function test_not_an_email_or_a_mobile_number_is_refused(): void
    {
        $this->postJson(self::API.'/code/request', ['identifier' => 'not an address'])->assertStatus(422)->assertJsonValidationErrors('identifier', 'response_schema.errors');
        $this->postJson(self::API.'/code/request', [])->assertStatus(422)->assertJsonValidationErrors('identifier', 'response_schema.errors');
    }

    public function test_one_token_per_device_devices_listed_and_signed_out(): void
    {
        $signIn = function (string $deviceId, string $name) {
            $this->postJson(self::API.'/code/request', ['identifier' => 'devices@example.test']);

            return $this->postJson(self::API.'/code/verify', ['identifier' => 'devices@example.test', 'code' => $this->knownCode('devices@example.test'), 'device_name' => $name, 'device_id' => $deviceId, 'accept_terms' => true])->json('response_schema.data.token');
        };
        $phone = $signIn('phone-1', 'Pixel 7');
        $signIn('phone-1', 'Pixel 7');            // the same phone again: replaces its token
        $tablet = $signIn('tablet-1', 'Tab S9');
        $user = UserModel::query()->where('email', 'devices@example.test')->firstOrFail();
        $this->assertSame(2, $user->tokens()->count());

        $this->app['auth']->forgetGuards();
        $devices = $this->withToken($tablet)->getJson(self::API.'/devices')->assertOk()->json('response_schema.data.devices');
        $this->assertEqualsCanonicalizing(['Pixel 7', 'Tab S9'], array_column($devices, 'name'));
        $this->assertSame('Tab S9', collect($devices)->firstWhere('this_device', true)['name']);

        // Sign the phone out from the tablet; then sign the tablet out.
        $phoneId = collect($devices)->firstWhere('name', 'Pixel 7')['id'];
        $this->withToken($tablet)->deleteJson(self::API.'/devices/'.$phoneId)->assertOk();
        $this->withToken($tablet)->postJson(self::API.'/logout')->assertOk();
        $this->assertSame(0, $user->tokens()->count());
        $this->app['auth']->forgetGuards();
        $this->withToken($phone)->getJson(self::API.'/me')->assertUnauthorized();
    }

    public function test_the_store_reviewer_signs_in_without_a_real_code_only_while_switched_on(): void
    {
        $this->postJson(self::API.'/code/verify', ['identifier' => 'review@example.test', 'code' => '246810', 'device_name' => 'Reviewer'])
            ->assertStatus(422); // off: no code was sent, so no code is right

        ConfProvider::from(Module::USER_MGMT)->update(['app_review_identifier' => 'review@example.test', 'app_review_code' => '246810']);
        ConfProvider::forget();
        $this->postJson(self::API.'/code/request', ['identifier' => 'review@example.test'])->assertOk()->assertJsonPath('response_schema.data.cooldown_seconds', 0);
        $this->assertSame(0, OtpAttempt::query()->where('identifier_value', 'review@example.test')->count()); // nothing sent
        $this->postJson(self::API.'/code/verify', ['identifier' => 'review@example.test', 'code' => '111111', 'device_name' => 'Reviewer', 'accept_terms' => true])
            ->assertStatus(422)->assertJsonValidationErrors('code', 'response_schema.errors');
        $this->postJson(self::API.'/code/verify', ['identifier' => 'review@example.test', 'code' => '246810', 'device_name' => 'Reviewer', 'accept_terms' => true])
            ->assertCreated();
    }

    public function test_someone_elses_requests_leave_a_person_their_codes(): void
    {
        $sent = fn () => OtpAttempt::query()->where('identifier_value', 'asha@example.test')->count();
        $ask = fn (string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson(self::API.'/code/request', ['identifier' => 'asha@example.test', 'resend' => true]);

        // With the default settings: another network asks for 5, more than a cooldown apart.
        $ask('10.0.0.66')->assertOk();
        $ask('10.0.0.66')->assertOk(); // within the cooldown: nothing sent, nothing counted
        foreach (range(2, 5) as $i) {
            $this->travel(2)->minutes();
            $ask('10.0.0.66')->assertOk();
        }
        $this->travel(2)->minutes();
        $this->assertSame(5, $sent());
        $ask('10.0.0.66')->assertStatus(429);

        // The person, from their own network: a real code.
        $ask('10.0.0.1')->assertOk();
        $this->assertSame(6, $sent());
    }

    public function test_codes_have_hourly_limits_per_address_and_for_app_requests_per_network(): void
    {
        ConfProvider::from(Module::USER_MGMT)->update(['codes_per_address_hourly' => 2, 'app_sign_in_per_ip_hourly' => 3]);
        ConfProvider::forget();
        $ask = fn (string $email) => $this->postJson(self::API.'/code/request', ['identifier' => $email, 'resend' => true]);

        // One email: 2 codes an hour, from anywhere; the third is refused, and says when to try again.
        $ask('asha@example.test')->assertOk();
        $this->travel(2)->minutes(); // past the first code's cooldown: a second one is sent
        $ask('asha@example.test')->assertOk();
        $ask('asha@example.test')->assertStatus(429)->assertJsonPath('message', 'Too many codes for this email or mobile. Please try again in 58 minutes.');

        // The apps' requests from one network: 3 an hour (identify and codes together; the three above).
        $this->postJson(self::API.'/identify', ['identifier' => 'ben@example.test'])->assertStatus(429)
            ->assertJsonPath('message', 'Too many sign-in attempts from this network. Please try again in 58 minutes.');
        // Someone else's tries don't use up all of a person's codes: from another network, 2 more
        // (up to 3 times the limit from anywhere).
        $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9'])->postJson(self::API.'/code/request', ['identifier' => 'asha@example.test', 'resend' => true])->assertOk();

        // An hour later: again.
        $this->travel(61)->minutes();
        $ask('asha@example.test')->assertOk();

        // 0: no limit.
        ConfProvider::from(Module::USER_MGMT)->update(['codes_per_address_hourly' => 0, 'app_sign_in_per_ip_hourly' => 0]);
        ConfProvider::forget();
        foreach (range(1, 6) as $i) {
            $this->travel(2)->minutes(); // past each code's cooldown
            $ask('mira@example.test')->assertOk();
        }
    }

    public function test_how_many_sign_in_calls_one_address_may_make_in_a_minute_is_a_setting(): void
    {
        $ask = fn () => $this->postJson(self::API.'/identify', ['identifier' => 'asha@example.test'])->assertOk();
        $ask()->assertHeader('X-RateLimit-Limit', '1000');
        ConfProvider::from(Module::USER_MGMT)->update(['sign_in_requests_per_minute' => 40]);
        ConfProvider::forget();
        $ask()->assertHeader('X-RateLimit-Limit', '40');
    }

    public function test_a_mobile_typed_without_its_country_code_is_read_with_the_default_code(): void
    {
        UserModel::query()->create(['name' => 'Asha Rao', 'email' => 'asha@example.test', 'phone' => '+919800000001', 'password' => 'x', 'status' => 'active']);
        $identify = fn (array $data) => $this->postJson(self::API.'/identify', $data)->assertOk();

        // Off (the default): kept as typed, so it is no one's number.
        $identify(['identifier' => '9800000001'])->assertJsonPath('response_schema.data.status', 'new');

        ConfProvider::from(Module::USER_MGMT)->update(['default_dial_code' => '+91']);
        ConfProvider::forget();
        foreach (['9800000001', '98000 00001', '09800000001', '919800000001'] as $typed) {
            $identify(['identifier' => $typed])
                ->assertJsonPath('response_schema.data.status', 'existing')
                ->assertJsonPath('response_schema.data.normalized_identifier', '+919800000001');
        }
        // A number's own code wins: typed with "+", or sent from a country box.
        $identify(['identifier' => '+44 7700 900123'])->assertJsonPath('response_schema.data.normalized_identifier', '+447700900123');
        $identify(['identifier' => '7700900123', 'country_dial_code' => '+44'])->assertJsonPath('response_schema.data.normalized_identifier', '+447700900123');
        // An email is untouched.
        $identify(['identifier' => 'Asha@Example.test'])->assertJsonPath('response_schema.data.status', 'existing');
    }

    public function test_the_review_mobile_matches_however_it_is_typed_with_the_default_code(): void
    {
        ConfProvider::from(Module::USER_MGMT)->update(['default_dial_code' => '+91', 'app_review_identifier' => '98000 00009', 'app_review_code' => '246810']);
        ConfProvider::forget();

        $this->postJson(self::API.'/code/request', ['identifier' => '+919800000009'])->assertOk()->assertJsonPath('response_schema.data.cooldown_seconds', 0);
        $this->assertSame(0, OtpAttempt::query()->count()); // the review sign-in: nothing sent
        $this->postJson(self::API.'/code/verify', ['identifier' => '09800000009', 'code' => '246810', 'device_name' => 'Reviewer', 'accept_terms' => true])
            ->assertCreated();
        $this->assertTrue(UserModel::query()->where('phone', '+919800000009')->exists());
    }

    public function test_the_review_code_closes_after_a_few_wrong_tries_from_any_ip(): void
    {
        ConfProvider::from(Module::USER_MGMT)->update(['app_review_identifier' => 'review@example.test', 'app_review_code' => '246810']);
        ConfProvider::forget();
        $try = fn (string $code, string $ip) => $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson(self::API.'/code/verify', ['identifier' => 'review@example.test', 'code' => $code, 'device_name' => 'Reviewer', 'accept_terms' => true]);

        foreach (range(1, SignInService::REVIEW_CODE_TRIES) as $i) {
            $try('11111'.$i, '10.0.0.'.$i)->assertStatus(422);
        }
        // Closed, even to the right code, from a new IP.
        $try('246810', '10.0.1.1')->assertStatus(422)
            ->assertJsonPath('response_schema.errors.code.0', 'Too many wrong codes. Try again in an hour.');

        $this->travel(61)->minutes();
        $try('246810', '10.0.1.1')->assertCreated();
    }

    public function test_deleting_my_account_needs_a_confirmation_and_never_removes_the_only_super_admin(): void
    {
        $signUp = function (string $email) {
            $this->postJson(self::API.'/code/request', ['identifier' => $email]);

            return $this->postJson(self::API.'/code/verify', ['identifier' => $email, 'code' => $this->knownCode($email), 'device_name' => 'Phone', 'accept_terms' => true])->json('response_schema.data.token');
        };
        // The first account on a new platform becomes its super admin.
        $admin = $signUp('owner@example.test');
        $this->app['auth']->forgetGuards();
        $leaving = $signUp('leaving@example.test');

        $this->withToken($leaving)->deleteJson(self::API.'/me')->assertStatus(422)->assertJsonValidationErrors('accept_terms', 'response_schema.errors');
        // Older apps send confirm; it starts the countdown (not deleted now).
        $this->withToken($leaving)->deleteJson(self::API.'/me', ['confirm' => true])->assertOk()
            ->assertJsonPath('response_schema.data.days', 30);
        $this->assertNotNull(UserModel::query()->where('email', 'leaving@example.test')->value('deletion_requested_at'));

        // The platform's only super admin can't delete themselves (someone must stay in charge).
        $this->app['auth']->forgetGuards();
        $this->withToken($admin)->deleteJson(self::API.'/me', ['confirm' => true])->assertStatus(422);
        $this->assertTrue(UserModel::query()->where('email', 'owner@example.test')->exists());
    }

    public function test_a_new_person_adds_their_name_after_signing_in(): void
    {
        $email = 'noname@example.test';
        $this->postJson(self::API.'/code/request', ['identifier' => $email]);
        $token = $this->postJson(self::API.'/code/verify', ['identifier' => $email, 'code' => $this->knownCode($email), 'device_name' => 'Phone', 'accept_terms' => true])
            ->assertCreated()
            ->assertJsonPath('response_schema.data.user.name_confirmed', false)
            ->json('response_schema.data.token');

        $this->withToken($token)->patchJson(self::API.'/me', ['name' => ' '])->assertStatus(422)->assertJsonValidationErrors('name', 'response_schema.errors');
        $this->withToken($token)->patchJson(self::API.'/me', ['name' => 'Asha Roy'])
            ->assertOk()
            ->assertJsonPath('response_schema.data.user.name', 'Asha Roy')
            ->assertJsonPath('response_schema.data.user.own_name', 'Asha Roy')
            ->assertJsonPath('response_schema.data.user.name_confirmed', true);
    }

    public function test_settings_in_the_app_save_the_mobile_and_how_times_are_shown(): void
    {
        $this->seed(\Iquesters\UserManagement\Database\Seeders\UserManagementSeeder::class);
        $email = 'settings@example.test';
        $this->postJson(self::API.'/code/request', ['identifier' => $email]);
        $token = $this->postJson(self::API.'/code/verify', ['identifier' => $email, 'code' => $this->knownCode($email), 'device_name' => 'Phone', 'accept_terms' => true])
            ->assertCreated()->json('response_schema.data.token');

        // The website's Settings form, the parts an app shows.
        $ids = array_column($this->withToken($token)->getJson(self::API.'/settings')->assertOk()
            ->assertJsonPath('response_schema.data.values.email', $email)
            ->json('response_schema.data.form.fields'), 'id');
        $this->assertSame(['name', 'email', 'phone_code', 'phone', 'gender', 'section_time', 'timezone', 'date_format', 'clock'], $ids);

        $this->withToken($token)->patchJson(self::API.'/me', ['name' => 'Asha Roy', 'phone_code' => '+91', 'phone' => '12'])
            ->assertStatus(422)->assertJsonValidationErrors('phone', 'response_schema.errors');
        $this->withToken($token)->patchJson(self::API.'/me', ['name' => 'Asha Roy', 'phone_code' => '+91', 'phone' => '98000 00001', 'timezone' => 'Asia/Kolkata', 'clock' => '24', 'date_format' => ''])
            ->assertOk()->assertJsonPath('response_schema.data.user.phone', '+919800000001')
            ->assertJsonPath('response_schema.data.user.time', ['timezone' => 'Asia/Kolkata', 'date_format' => null, 'clock' => '24']);
        $this->withToken($token)->getJson(self::API.'/settings')
            ->assertJsonPath('response_schema.data.values.phone', '98000 00001')
            ->assertJsonPath('response_schema.data.values.timezone', 'Asia/Kolkata')
            ->assertJsonPath('response_schema.data.values.clock', '24');

        // Gender: none until they save one; the name step alone leaves it; "Not saved" removes it.
        $gender = fn () => $this->withToken($token)->getJson(self::API.'/settings')->json('response_schema.data.values.gender');
        $this->assertSame('none', $gender());
        $this->withToken($token)->patchJson(self::API.'/me', ['name' => 'Asha Roy', 'gender' => 'female'])->assertOk();
        $this->withToken($token)->patchJson(self::API.'/me', ['name' => 'Asha Roy'])->assertOk();
        $this->assertSame('female', $gender());
        $this->withToken($token)->patchJson(self::API.'/me', ['name' => 'Asha Roy', 'gender' => 'x'])
            ->assertStatus(422)->assertJsonValidationErrors('gender', 'response_schema.errors');
        $this->withToken($token)->patchJson(self::API.'/me', ['name' => 'Asha Roy', 'gender' => 'none'])->assertOk();
        $this->assertSame('none', $gender());

        // Someone else's number is refused.
        \Iquesters\Foundation\Support\UserModel::query()->create(['name' => 'Other', 'email' => 'other@example.test', 'phone' => '+919800000002', 'password' => 'x']);
        $this->withToken($token)->patchJson(self::API.'/me', ['name' => 'Asha Roy', 'phone_code' => '+91', 'phone' => '9800000002'])
            ->assertStatus(422)->assertJsonPath('response_schema.errors.phone.0', 'This mobile number is linked to another account. If it\'s yours too, add it in Sign-in details: we send it a code, then you can merge the two accounts.');
    }

    public function test_signed_in_calls_need_a_token(): void
    {
        $this->getJson(self::API.'/me')->assertUnauthorized();
        $this->patchJson(self::API.'/me', ['name' => 'X'])->assertUnauthorized();
        $this->postJson(self::API.'/logout')->assertUnauthorized();
    }

    public function test_google_sign_in_is_refused_while_google_is_switched_off(): void
    {
        $this->postJson(self::API.'/google', ['id_token' => 'x', 'device_name' => 'Phone'])->assertStatus(404);
    }

    public function test_the_sign_in_options_say_how_long_a_deleted_account_waits(): void
    {
        $this->getJson(self::API.'/options')->assertOk()->assertJsonPath('response_schema.data.deletion_days', 30);

        \Iquesters\Foundation\Support\ConfProvider::from(\Iquesters\Foundation\Enums\Module::USER_MGMT)->update(['account_deletion_days' => 45]);
        $this->getJson(self::API.'/options')->assertJsonPath('response_schema.data.deletion_days', 45);
    }

    public function test_the_sign_in_options_say_google_is_off_and_give_no_client_id(): void
    {
        // Anyone may ask (the sign-in screens ask before anyone is signed in).
        $this->getJson(self::API.'/options')
            ->assertOk()
            ->assertJsonPath('response_schema.data.google.enabled', false)
            ->assertJsonPath('response_schema.data.google.client_id', null)
            // No WhatsApp sign-in: no code to a mobile (a form's mobile box offers no Verify).
            ->assertJsonPath('response_schema.data.phone_codes', false);
    }
}
