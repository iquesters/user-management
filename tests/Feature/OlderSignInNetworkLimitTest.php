<?php

namespace Iquesters\UserManagement\Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\UserManagement\Models\OtpAttempt;
use Iquesters\UserManagement\Tests\TestCase;

/** The older website sign-in steps have the sign-in API's limit per network (app_sign_in_per_ip_hourly). */
class OlderSignInNetworkLimitTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \Spatie\Permission\Models\Role::findOrCreate('user', 'web');
        $this->postJson('/setup', ['app_name' => 'Gate', 'logo' => UploadedFile::fake()->image('logo.png')])->assertOk();
        $this->conf(['signin_flow' => 'unified', 'app_sign_in_per_ip_hourly' => 3]);
    }

    private function conf(array $values): void
    {
        ConfProvider::from(Module::USER_MGMT)->update($values);
        ConfProvider::forget();
    }

    private function identify(string $email, array $more = [])
    {
        return $this->postJson('/auth/identify', ['identifier' => $email, 'accept_terms' => true] + $more);
    }

    private function send(string $email, string $flow, string $step = 'send')
    {
        return $this->postJson("/auth/otp/{$step}", ['flow_token' => $flow, 'identifier_type' => 'email', 'identifier' => $email, 'delivery_channel' => 'email']);
    }

    public function test_one_network_can_try_only_so_many_different_people_in_an_hour(): void
    {
        $known = $this->makeUser('user', ['email' => 'known@example.test'])->email;
        $flow = $this->identify('a@example.test')->assertOk()->json('flow_token');
        $this->send('a@example.test', $flow)->assertOk();
        $this->identify('b@example.test')->assertOk();

        // The same words for someone with an account and someone without.
        $words = 'Too many sign-in attempts from this network. Please try again in 60 minutes.';
        foreach ([$known, 'nobody@example.test'] as $email) {
            $this->identify($email)->assertStatus(429)->assertExactJson(['success' => false, 'message' => $words]);
        }
        $this->send('a@example.test', $flow)->assertStatus(429);
        $this->send('a@example.test', $flow, 'resend')->assertStatus(429);
        $this->assertSame(1, OtpAttempt::query()->count());

        // Another network, the sign-in API's own counter, and an hour later.
        $this->withServerVariables(['REMOTE_ADDR' => '10.9.9.9']);
        $this->identify('c@example.test')->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
        $this->postJson('/api/user-management/v1/auth/identify', ['identifier' => 'c@example.test'])->assertOk();
        $this->travel(61)->minutes();
        $this->identify($known)->assertOk();
    }

    public function test_no_limit_with_0_or_when_recaptcha_checks_the_first_step(): void
    {
        $this->conf(['app_sign_in_per_ip_hourly' => 0]);
        foreach (range(1, 5) as $i) {
            $this->identify("a{$i}@example.test")->assertOk();
        }

        $this->conf(['app_sign_in_per_ip_hourly' => 1, 'recaptcha' => ['enabled' => true, 'site_key' => 'site', 'secret_key' => 'secret']]);
        Http::fake(['www.google.com/recaptcha/*' => Http::response(['success' => true, 'score' => 0.9, 'action' => 'unified_identify'])]);
        foreach (range(1, 3) as $i) {
            $this->identify("b{$i}@example.test", ['recaptcha_token' => 'good'])->assertOk();
        }
    }

    public function test_a_mobile_never_tells_whose_email_it_is(): void
    {
        $user = $this->makeUser('user', ['email' => 'known@example.test', 'phone' => '+919800000001']);
        $answer = $this->postJson('/auth/identify', ['identifier' => '9800000001', 'country_dial_code' => '+91', 'accept_terms' => true])->assertOk()
            ->assertJson(['status' => 'existing', 'available_login_methods' => ['otp'], 'password_login_email' => null]);
        $this->assertStringNotContainsString('known@', $answer->getContent());
        // Their own email typed: the password as before.
        $this->identify($user->email)->assertOk()->assertJson(['available_login_methods' => ['otp', 'password'], 'password_login_email' => $user->email]);
    }
}
