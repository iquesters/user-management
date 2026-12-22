<?php

namespace Iquesters\UserManagement\Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\ConfSecret;
use Iquesters\UserManagement\Helpers\LoginHelper;
use Iquesters\UserManagement\Models\UserMeta;
use Iquesters\UserManagement\Tests\Fixtures\User;
use Iquesters\UserManagement\Tests\TestCase;

/**
 * The admin pages call the API with their session: no token is made, stored or printed for
 * them. The full-rights one of older versions ("web-app") ends; app tokens stay.
 */
class SanctumTokenStorageTest extends TestCase
{
    /** As an older version left it: the token, its stored copy, and an app's own token. */
    private function withOldToken(): array
    {
        $user = $this->makeUser('super-admin');
        $plain = $user->createToken('web-app', ['*'])->plainTextToken;
        foreach (['sanctum_plain_token' => ConfSecret::encrypt($plain), 'sanctum_token_created_at' => now()->toDateTimeString()] as $key => $value) {
            UserMeta::create(['ref_parent' => $user->id, 'meta_key' => $key, 'meta_value' => $value, 'status' => 'active']);
        }
        $user->createToken('app:x#Phone', ['app']);

        return [$user, $plain];
    }

    private function assertOnlyTheAppsTokenIsLeft(User $user): void
    {
        $this->assertSame(['app:x#Phone'], $user->tokens()->pluck('name')->all());
        $this->assertSame(0, UserMeta::where('ref_parent', $user->id)->whereIn('meta_key', LoginHelper::WEB_TOKEN_METAS)->count());
    }

    public function test_a_page_has_no_token_in_it(): void
    {
        [$user, $plain] = $this->withOldToken();

        $html = $this->actingAs($user)->get('/settings')->assertOk()->getContent();

        $this->assertStringContainsString('name="csrf-token"', $html);
        $this->assertStringNotContainsString('sanctum-token', $html);
        $this->assertStringNotContainsString($plain, $html);
        // An older user-interface still asks for it in every page: nothing to print.
        $this->assertNull(LoginHelper::get_sanctum_token($user));
    }

    public function test_signing_in_makes_no_token_and_ends_the_old_one(): void
    {
        [$user] = $this->withOldToken();

        $this->assertTrue(LoginHelper::process_login($user));

        $this->assertOnlyTheAppsTokenIsLeft($user);
    }

    public function test_the_daily_run_ends_the_old_tokens_of_people_who_dont_sign_in_again(): void
    {
        [$user] = $this->withOldToken();
        ConfProvider::from(Module::USER_MGMT)->update(['token_idle_days' => 0]); // tokens are kept, but not these
        ConfProvider::forget();

        $this->artisan('user-management:prune-tokens', ['--dry-run' => true])->expectsOutputToContain('Would end 1 admin page token(s)')->assertSuccessful();
        $this->assertSame(2, $user->tokens()->count());

        $this->artisan('user-management:prune-tokens')->expectsOutputToContain('Ended 1 admin page token(s)')->assertSuccessful();
        $this->assertOnlyTheAppsTokenIsLeft($user);
    }

    public function test_the_session_alone_works_for_the_api_and_a_write_needs_the_csrf_token(): void
    {
        config(['session.driver' => 'file']);
        $user = $this->makeUser('super-admin', ['email' => 'asha@example.test', 'password' => bcrypt('Secret#123')]);
        $this->postJson('/setup', ['app_name' => 'Gate', 'logo' => UploadedFile::fake()->image('logo.png')]);
        $signedIn = $this->postJson('/login', ['email' => 'asha@example.test', 'password' => 'Secret#123'])->assertOk();
        $cookie = $signedIn->getCookie(config('session.cookie'))->getValue();
        $csrf = session()->token();
        $me = '/api/user-management/v1/auth/me';

        $this->assertSame(0, $user->tokens()->count());
        $this->call_api('GET', $me, $cookie)->assertOk()->assertJsonPath('response_schema.data.user.email', 'asha@example.test');
        $this->call_api('GET', $me, $cookie, ['Referer' => 'https://evil.example/'])->assertUnauthorized();

        $this->call_api('PATCH', $me, $cookie, [], ['name' => 'Nobody'])->assertStatus(419);
        $this->assertNotSame('Nobody', $user->fresh()->name);
        $this->call_api('PATCH', $me, $cookie, ['X-CSRF-TOKEN' => $csrf], ['name' => 'Asha Roy'])->assertOk();
        $this->assertSame('Asha Roy', $user->fresh()->name);

        // The app's devices are listed for a session too, none of them "this one"; signing out ends the session only.
        $user->createToken('app:x#Phone', ['app']);
        $devices = $this->call_api('GET', '/api/user-management/v1/auth/devices', $cookie)->assertOk()->json('response_schema.data.devices');
        $this->assertSame([['Phone', false]], array_map(fn ($d) => [$d['name'], $d['this_device']], $devices));
        $this->call_api('POST', '/api/user-management/v1/auth/logout', $cookie, ['X-CSRF-TOKEN' => $csrf])->assertOk();
        $this->call_api('GET', $me, $cookie)->assertUnauthorized();
        $this->assertSame(1, $user->tokens()->count());
    }

    /** A new request with only the session cookie, as a page's script sends it, with the CSRF check on. */
    private function call_api(string $method, string $url, string $cookie, array $headers = [], array $data = [])
    {
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        Auth::forgetGuards();
        Auth::shouldUse('web');
        $this->defaultCookies = [];
        $this->flushHeaders();
        $env = $this->app['env'];
        $this->app['env'] = 'production'; // Laravel skips the CSRF check in tests
        try {
            return $this->withCredentials()->withCookie(config('session.cookie'), $cookie)
                ->withHeaders($headers + ['Referer' => 'http://localhost/settings'])
                ->json($method, $url, $data);
        } finally {
            $this->app['env'] = $env;
        }
    }
}
