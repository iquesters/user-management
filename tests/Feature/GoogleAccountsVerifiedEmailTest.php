<?php

namespace Iquesters\UserManagement\Tests\Feature;

use Illuminate\Support\Facades\Hash;
use Iquesters\UserManagement\Models\OtpAttempt;
use Iquesters\UserManagement\Services\OtpService;
use Iquesters\UserManagement\Support\GoogleAccounts;
use Iquesters\UserManagement\Support\PhoneConfirmation;
use Iquesters\UserManagement\Tests\Fixtures\User;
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

    /** Someone made the account with this email, a password, their own mobile, and is signed in. */
    private function madeBySomeoneElse(string $email): User
    {
        $user = $this->makeUser(null, ['email' => $email, 'email_verified_at' => null, 'password' => Hash::make('theirs-1234'), 'phone' => '+919800000001', 'phone_verified_at' => null]);
        PhoneConfirmation::confirm($user);
        $user->createToken('app:x#Phone', ['app']);

        return $user;
    }

    private function assertOnlyTheOwnerGetsIn(User $user): void
    {
        $user = $user->fresh();
        $this->assertNotNull($user->email_verified_at);
        $this->assertFalse(Hash::check('theirs-1234', $user->password));
        $this->assertFalse($user->hasUsablePassword());
        $this->assertSame([0, null], [$user->tokens()->count(), $user->phone]);
    }

    public function test_proving_the_email_stops_a_password_someone_else_set(): void
    {
        $user = $this->madeBySomeoneElse('mine@example.test');
        GoogleAccounts::sync((object) ['name' => 'Owner', 'email' => 'mine@example.test', 'id' => 'g-5', 'avatar' => null, 'email_verified' => true]);
        $this->assertOnlyTheOwnerGetsIn($user);

        // By a sign-in code too.
        $user = $this->madeBySomeoneElse('mine2@example.test');
        OtpAttempt::query()->create(['identifier_type' => 'email', 'identifier_value' => 'mine2@example.test', 'delivery_channel' => 'email', 'code_hash' => Hash::make('482913'),
            'expires_at' => now()->addMinutes(5), 'attempt_count' => 0, 'max_attempts' => 5, 'last_sent_at' => now(), 'status' => 'active']);
        $this->assertTrue(app(OtpService::class)->verifyLoginOtp('email', 'mine2@example.test', 'email', '482913')['success']);
        $this->assertOnlyTheOwnerGetsIn($user);
    }

    public function test_a_password_and_mobile_stay_once_the_email_was_verified(): void
    {
        $user = $this->makeUser(null, ['email' => 'mine3@example.test', 'password' => Hash::make('mine-1234'), 'phone' => '+919800000003', 'phone_verified_at' => null]);
        PhoneConfirmation::confirm($user);
        GoogleAccounts::sync((object) ['name' => 'Owner', 'email' => 'mine3@example.test', 'id' => 'g-6', 'avatar' => null, 'email_verified' => true]);
        $this->assertTrue(Hash::check('mine-1234', $user->fresh()->password));
        $this->assertSame('+919800000003', $user->fresh()->phone);

        // Not verified, but the mobile typed by an admin (not saved by whoever held the account): it stays.
        $member = $this->makeUser(null, ['email' => 'member@example.test', 'email_verified_at' => null, 'phone' => '+919800000004', 'phone_verified_at' => null]);
        GoogleAccounts::sync((object) ['name' => 'Member', 'email' => 'member@example.test', 'id' => 'g-7', 'avatar' => null, 'email_verified' => true]);
        $this->assertSame('+919800000004', $member->fresh()->phone);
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
