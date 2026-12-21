<?php

namespace Iquesters\UserManagement\Support;

use Illuminate\Database\Eloquent\Model;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\UserManagement\Helpers\RegistrationHelper;
use Iquesters\UserManagement\Models\UserMeta;
use Iquesters\UserManagement\Services\GoogleIdTokenVerifier;

/**
 * Signing in with Google, the same for the website and the app: the account with
 * that Google email, made on first sign-in (its name from Google, so the person's
 * own), with the Google id and picture kept.
 */
final class GoogleAccounts
{
    /** The Google provider's settings, or null when Google sign-in is off. */
    public static function provider(): ?object
    {
        $socialLogin = ConfProvider::from(Module::USER_MGMT)->social_login ?? null;
        if (! $socialLogin || ! $socialLogin->enabled) {
            return null;
        }
        $providers = $socialLogin->o_auth_providers ?? [];
        if (isset($providers['google'])) {
            return $providers['google'];
        }
        foreach ($providers as $provider) {
            if (($provider->identifier ?? null) === 'google') {
                return $provider;
            }
        }

        return null;
    }

    /**
     * A Google ID token (from Google One Tap on the website, or Google sign-in in the
     * app) as the person it names: [name, email, id, avatar], or null when the token
     * isn't valid for our Google client.
     */
    public static function fromIdToken(?string $idToken): ?object
    {
        $provider = self::provider();
        if (! $provider || ! ($provider->enabled ?? false)) {
            return null;
        }
        $payload = app(GoogleIdTokenVerifier::class)->verify($idToken, (string) ($provider->client_id ?? ''));
        if (! $payload || empty($payload['email'])) {
            return null;
        }

        return (object) [
            'name' => $payload['name'] ?? $payload['email'],
            'email' => $payload['email'],
            'id' => $payload['sub'],
            'avatar' => $payload['picture'] ?? null,
            // verify() refuses a token whose email Google hasn't confirmed.
            'email_verified' => true,
        ];
    }

    /** The account for this Google person: found by email, or made now. */
    public static function sync(object $googleUser): Model
    {
        $user = UserModel::query()->firstOrNew(['email' => $googleUser->email]);

        if (! $user->exists) {
            return RegistrationHelper::register_user(
                name: $googleUser->name,
                identifierType: 'email',
                identifierValue: $googleUser->email,
                password: null,
                email_verified: true,
                // Accounts without a profile picture have no avatar; meta_value is NOT NULL.
                meta: array_filter([
                    'google_id' => $googleUser->id,
                    'logo' => $googleUser->avatar,
                ], fn ($value) => $value !== null && $value !== '')
            );
        }

        if (empty($user->name)) {
            $user->update(['name' => $googleUser->name]);
        }
        // An account made otherwise (e.g. email and password) whose email Google confirms:
        // the email is theirs, so it counts as verified. Whoever made it may be someone else:
        // the password they chose stops working (EmailProof).
        if (self::emailConfirmed($googleUser)) {
            EmailProof::proved($user);
        }
        UserMeta::updateOrCreate(
            ['ref_parent' => $user->id, 'meta_key' => 'google_id'],
            ['meta_value' => $googleUser->id, 'status' => 'active']
        );
        if (! empty($googleUser->avatar)) {
            UserMeta::updateOrCreate(
                ['ref_parent' => $user->id, 'meta_key' => 'logo'],
                ['meta_value' => $googleUser->avatar, 'status' => 'active']
            );
        }

        return $user;
    }

    /**
     * Whether Google confirmed the email: email_verified on an ID token's person
     * (fromIdToken), or in the profile Google sent to the website's callback (Socialite).
     */
    private static function emailConfirmed(object $googleUser): bool
    {
        $value = $googleUser->email_verified
            ?? (is_array($googleUser->user ?? null) ? ($googleUser->user['email_verified'] ?? $googleUser->user['verified_email'] ?? null) : null);

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }
}
