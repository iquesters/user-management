<?php

namespace Iquesters\UserManagement\Tests\Feature;

use Iquesters\UserManagement\Support\GoogleAccounts;
use Iquesters\UserManagement\Tests\TestCase;

/**
 * An account made otherwise (e.g. email and password on /register) is "Not verified";
 * signing in with Google, which confirms the email, makes it verified.
 */
class GoogleAccountsVerifiedEmailTest extends TestCase
{
    private function unverified(string $email)
    {
        return $this->makeUser(null, ['email' => $email, 'email_verified_at' => null]);
    }

    public function test_google_sign_in_from_an_id_token_verifies_an_existing_accounts_email(): void
    {
        $user = $this->unverified('owner@example.test');

        // As fromIdToken() returns it (the token's email confirmed by Google).
        GoogleAccounts::sync((object) ['name' => 'Owner', 'email' => 'owner@example.test', 'id' => 'g-1', 'avatar' => null, 'email_verified' => true]);

        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_google_sign_in_on_the_website_callback_verifies_it_too(): void
    {
        $user = $this->unverified('owner2@example.test');

        // As Socialite gives it: Google's profile under ->user.
        $googleUser = (object) ['name' => 'Owner', 'email' => 'owner2@example.test', 'id' => 'g-2', 'avatar' => null,
            'user' => ['sub' => 'g-2', 'email' => 'owner2@example.test', 'email_verified' => true]];
        GoogleAccounts::sync($googleUser);

        $this->assertNotNull($user->fresh()->email_verified_at);
    }

    public function test_an_email_google_does_not_confirm_stays_unverified(): void
    {
        $user = $this->unverified('owner3@example.test');

        GoogleAccounts::sync((object) ['name' => 'Owner', 'email' => 'owner3@example.test', 'id' => 'g-3', 'avatar' => null,
            'user' => ['sub' => 'g-3', 'email' => 'owner3@example.test', 'email_verified' => false]]);

        $this->assertNull($user->fresh()->email_verified_at);
    }

    public function test_a_verified_date_already_there_is_kept(): void
    {
        $user = $this->makeUser(null, ['email' => 'owner4@example.test', 'email_verified_at' => '2026-01-02 03:04:05']);

        GoogleAccounts::sync((object) ['name' => 'Owner', 'email' => 'owner4@example.test', 'id' => 'g-4', 'avatar' => null, 'email_verified' => true]);

        $this->assertSame('2026-01-02 03:04:05', \Illuminate\Support\Carbon::parse($user->fresh()->email_verified_at)->format('Y-m-d H:i:s'));
    }
}
