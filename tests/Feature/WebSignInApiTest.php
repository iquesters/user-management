<?php

namespace Iquesters\UserManagement\Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\UserManagement\Models\OtpAttempt;
use Iquesters\UserManagement\Support\Terms;
use Iquesters\UserManagement\Tests\TestCase;

/**
 * The website signs in through the SAME routes as the apps (/api/user-management/v1/auth/*,
 * one SignInService). A request from the site's own pages (Sanctum's stateful middleware:
 * Referer/Origin on the app's domain) gets a session and a redirect_url instead of a token.
 */
class WebSignInApiTest extends TestCase
{
    private const API = '/api/user-management/v1/auth';

    protected function setUp(): void
    {
        parent::setUp();
        \Spatie\Permission\Models\Role::findOrCreate('user', 'web');
        app(\Illuminate\Contracts\Bus\Dispatcher::class)->withoutDispatchingAfterResponses();
    }

    /** As the website's own sign-in page does: from this site. */
    private function fromSite(): self
    {
        return $this->withHeaders(['Referer' => config('app.url').'/auth/unified', 'Origin' => config('app.url')]);
    }

    private function knownCode(string $email, string $code = '482913'): string
    {
        OtpAttempt::query()->where('identifier_value', $email)->where('status', 'active')->update(['code_hash' => Hash::make($code)]);

        return $code;
    }

    public function test_the_websites_pages_get_the_network_limit_while_recaptcha_is_off(): void
    {
        ConfProvider::from(Module::USER_MGMT)->update(['app_sign_in_per_ip_hourly' => 2]);
        ConfProvider::forget();
        $this->fromSite()->postJson(self::API.'/identify', ['identifier' => 'a@example.test'])->assertOk();
        $this->fromSite()->postJson(self::API.'/identify', ['identifier' => 'b@example.test'])->assertOk();
        // Without reCAPTCHA a script could send the website's Origin: the limit applies.
        $this->fromSite()->postJson(self::API.'/identify', ['identifier' => 'c@example.test'])->assertStatus(429);
    }

    public function test_identify_says_new_or_existing_without_sending_a_code(): void
    {
        $this->fromSite()->postJson(self::API.'/identify', ['identifier' => 'Nila@Example.test'])
            ->assertOk()
            ->assertJsonPath('response_schema.data.status', 'new')
            ->assertJsonPath('response_schema.data.normalized_identifier', 'nila@example.test')
            ->assertJsonPath('response_schema.data.available_login_methods', ['otp'])
            ->assertJsonPath('response_schema.data.password_login_email', null);

        $this->assertSame(0, OtpAttempt::query()->count(), 'identify must not send a code');
    }

    public function test_the_website_signs_up_with_a_code_and_gets_a_session_not_a_token(): void
    {
        $this->fromSite()->postJson(self::API.'/code/request', ['identifier' => 'nila@example.test'])
            ->assertOk()->assertJsonPath('response_schema.data.status', 'new');

        $response = $this->fromSite()->postJson(self::API.'/code/verify', [
            'identifier' => 'nila@example.test',
            'code' => $this->knownCode('nila@example.test'),
            'accept_terms' => true,
            // no device_name: the website needs none
        ])->assertCreated()
            ->assertJsonPath('response_schema.data.created', true)
            ->assertJsonPath('response_schema.data.user.email', 'nila@example.test');

        $this->assertNotEmpty($response->json('response_schema.data.redirect_url'));
        $this->assertNull($response->json('response_schema.data.token'), 'the website gets a session, not a token');
        $user = UserModel::query()->where('email', 'nila@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertTrue(Terms::hasAccepted($user));
    }

    public function test_an_existing_account_signs_in_on_the_website_and_a_wrong_code_is_refused(): void
    {
        // Made by the app first: the same accounts for both.
        $this->postJson(self::API.'/code/request', ['identifier' => 'arka@example.test'])->assertOk();
        $this->postJson(self::API.'/code/verify', ['identifier' => 'arka@example.test', 'code' => $this->knownCode('arka@example.test'), 'device_name' => 'Phone', 'accept_terms' => true])->assertCreated();

        $this->fromSite()->postJson(self::API.'/identify', ['identifier' => 'arka@example.test'])
            ->assertOk()->assertJsonPath('response_schema.data.status', 'existing');

        $this->fromSite()->postJson(self::API.'/code/request', ['identifier' => 'arka@example.test'])->assertOk();
        $this->fromSite()->postJson(self::API.'/code/verify', ['identifier' => 'arka@example.test', 'code' => '000000'])
            ->assertStatus(422)->assertJsonValidationErrors('code', 'response_schema.errors');
        $this->assertGuest();

        $this->fromSite()->postJson(self::API.'/code/verify', ['identifier' => 'arka@example.test', 'code' => $this->knownCode('arka@example.test')])
            ->assertOk()->assertJsonPath('response_schema.data.created', false);
        $this->assertAuthenticatedAs(UserModel::query()->where('email', 'arka@example.test')->firstOrFail());
    }

    /** reCAPTCHA on: Google's answer is faked (a good token scores 0.9, any other is refused). */
    private function recaptchaOn(): void
    {
        ConfProvider::from(Module::USER_MGMT)->update(['recaptcha' => ['enabled' => true, 'site_key' => 'site', 'secret_key' => 'secret']]);
        Http::fake(['www.google.com/recaptcha/*' => function ($request) {
            return $request['response'] === 'good-token'
                ? Http::response(['success' => true, 'score' => 0.9, 'action' => 'unified_identify'])
                : Http::response(['success' => false, 'error-codes' => ['invalid-input-response']]);
        }]);
    }

    public function test_with_recaptcha_on_the_website_must_pass_it_before_identify_and_sending_a_code(): void
    {
        $this->recaptchaOn();

        // No token, or a bad one: refused, and nothing is told about the address.
        $this->fromSite()->postJson(self::API.'/identify', ['identifier' => 'nila@example.test'])
            ->assertStatus(422)->assertJsonPath('response_schema.data', null);
        $this->fromSite()->postJson(self::API.'/identify', ['identifier' => 'nila@example.test', 'recaptcha_token' => 'bot'])
            ->assertStatus(422);

        // A code without a checked identify first: refused, nothing sent.
        $this->fromSite()->postJson(self::API.'/code/request', ['identifier' => 'nila@example.test'])->assertStatus(422);
        $this->assertSame(0, OtpAttempt::query()->count());

        // Passed: identify answers, then a code for that address only.
        $this->fromSite()->postJson(self::API.'/identify', ['identifier' => 'Nila@Example.test', 'recaptcha_token' => 'good-token'])
            ->assertOk()->assertJsonPath('response_schema.data.status', 'new');
        $this->fromSite()->postJson(self::API.'/code/request', ['identifier' => 'other@example.test'])->assertStatus(422);
        $this->fromSite()->postJson(self::API.'/code/request', ['identifier' => 'nila@example.test'])->assertOk();
        $this->assertSame(1, OtpAttempt::query()->where('identifier_value', 'nila@example.test')->count());
    }

    public function test_with_recaptcha_on_apps_sign_in_as_before(): void
    {
        $this->recaptchaOn();

        $this->postJson(self::API.'/identify', ['identifier' => 'arka@example.test'])->assertOk();
        $this->postJson(self::API.'/code/request', ['identifier' => 'arka@example.test'])->assertOk();
    }

    public function test_a_page_on_a_host_outside_sanctums_list_is_told_what_is_wrong(): void
    {
        $this->withHeaders(['Origin' => 'https://www.not-this-site.test', 'Referer' => 'https://www.not-this-site.test/auth/unified'])
            ->postJson(self::API.'/code/verify', ['identifier' => 'nila@example.test', 'code' => '123456'])
            ->assertStatus(422)
            ->assertJsonPath('response_schema.errors.identifier.0', 'Signing in from this address is not set up. Please open the site at its main address and try again.');
    }

    public function test_an_app_still_needs_a_device_name(): void
    {
        $this->postJson(self::API.'/code/request', ['identifier' => 'mou@example.test'])->assertOk();
        $this->postJson(self::API.'/code/verify', ['identifier' => 'mou@example.test', 'code' => $this->knownCode('mou@example.test'), 'accept_terms' => true])
            ->assertStatus(422);
        $this->assertGuest();
    }

    public function test_the_deprecated_website_routes_still_sign_in(): void
    {
        // The older sign-in page (e.g. the alumni app on 2.6) keeps working, on the same code.
        $this->postJson('/setup', ['app_name' => 'Gate', 'logo' => UploadedFile::fake()->image('logo.png')])->assertOk();
        auth()->logout();
        ConfProvider::from(Module::USER_MGMT)->update(['signin_flow' => 'unified']);
        ConfProvider::forget();
        $identify = $this->postJson('/auth/identify', ['identifier' => 'ria@example.test', 'accept_terms' => true])->assertOk();
        $state = [
            'flow_token' => $identify->json('flow_token'),
            'identifier_type' => 'email',
            'identifier' => 'ria@example.test',
            'delivery_channel' => 'email',
        ];
        $this->postJson('/auth/otp/send', $state)->assertOk();

        $this->postJson('/auth/otp/verify', $state + ['otp' => $this->knownCode('ria@example.test')])
            ->assertOk()->assertJsonPath('success', true);
        $this->assertAuthenticatedAs(UserModel::query()->where('email', 'ria@example.test')->firstOrFail());
    }
}
