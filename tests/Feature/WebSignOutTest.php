<?php

namespace Iquesters\UserManagement\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Iquesters\UserManagement\Support\AccountDeletion;
use Iquesters\UserManagement\Tests\TestCase;

/** Signing out on the website ends that browser's session only; signing out everywhere still ends all. */
class WebSignOutTest extends TestCase
{
    public function test_signing_out_on_the_website_leaves_the_app_and_other_browsers_signed_in(): void
    {
        $user = $this->makeUser('user');
        $user->forceFill(['remember_token' => 'other-browsers'])->save();
        $phone = $user->createToken('app:x#Phone', ['app'])->plainTextToken;
        $user->createToken('web-app'); // of an older version
        DB::table('sessions')->insert(['id' => 'another-browser', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);

        $this->actingAs($user)->postJson('/logout')->assertOk()->assertJsonPath('success', true);

        $this->assertGuest('web');
        $this->assertSame(['app:x#Phone'], $user->tokens()->pluck('name')->all());
        $this->assertSame('other-browsers', $user->fresh()->remember_token);
        $this->assertDatabaseHas('sessions', ['id' => 'another-browser']);
        $this->app['auth']->forgetGuards();
        $this->withToken($phone)->getJson('/api/user-management/v1/auth/me')->assertOk()
            ->assertJsonPath('response_schema.data.user.email', $user->email);
    }

    public function test_a_new_password_and_signing_out_everywhere_still_end_the_app_too(): void
    {
        $user = $this->makeUser('user');
        $user->createToken('app:x#Phone', ['app']);
        $user->update(['password' => Hash::make('New#Secret1')]);
        $this->assertSame(0, $user->tokens()->count());

        $user->createToken('app:x#Phone', ['app']);
        AccountDeletion::signOutEverywhere($user);
        $this->assertSame(0, $user->tokens()->count());
    }
}
