<?php

namespace Iquesters\UserManagement\Helpers;

use Carbon\Carbon;
use Illuminate\Contracts\Auth\Authenticatable as User;
use Illuminate\Support\Facades\Auth;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\UserManagement\Models\UserMeta;

class LoginHelper extends BaseAuthHelper
{
    use Loggable;

    /** The admin pages' own token in older versions: its name, and the user metas about it. */
    public const WEB_TOKEN = 'web-app';

    public const WEB_TOKEN_METAS = ['sanctum_plain_token', 'sanctum_token_created_at'];

    /**
     * Handle user login and update login timestamps with device info
     */
    public static function process_login(User $user): bool
    {
        static::logDebug('Processing login for user '.$user->getKey());

        try {
            // Login the user
            Auth::login($user);

            // The admin pages call the API with their session. The full-rights token older
            // versions kept for them ends here.
            self::end_web_token($user);

            // Update login timestamps and device info
            self::update_login_info($user);

            // Waiting to be deleted: signing in on the website doesn't keep it (every page shows
            // "Keep my account", EnsureAccountKept); they are emailed that someone signed in.
            \Iquesters\UserManagement\Support\AccountDeletion::onSignIn($user, gate: true);

            static::logDebug('User logged in successfully: '.$user->getKey());

            return true;
        } catch (\Exception $e) {
            static::logError('Login process failed: '.$e->getMessage());

            return false;
        }
    }

    /**
     * A sign-in from the app (sign-in API): the login times and device noted as for the
     * website, without a browser session (the app holds its own token).
     */
    public static function record_app_login(User $user): void
    {
        try {
            self::update_login_info($user);
        } catch (\Throwable $e) {
            static::logError('Recording the app login failed: '.$e->getMessage());
        }
    }

    /**
     * The token the admin pages had for their API calls: there is none any more, they use the
     * session. Still here because an older user-interface asks for it in every page.
     *
     * @deprecated removed in 3.0
     */
    public static function get_sanctum_token(User $user): ?string
    {
        return null;
    }

    /** End the admin pages' token of older versions, and its stored copy. App tokens stay. */
    private static function end_web_token(User $user): void
    {
        if (method_exists($user, 'tokens')) {
            $user->tokens()->where('name', self::WEB_TOKEN)->delete();
        }
        UserMeta::query()->where('ref_parent', $user->getKey())->whereIn('meta_key', self::WEB_TOKEN_METAS)->delete();
    }

    /**
     * Update login info: timestamps, IP, country, timezone, session token, etc
     */
    private static function update_login_info(User $user): void
    {
        // Get the current login time before updating
        $currentLogin = UserMeta::where('ref_parent', $user->id)
            ->where('meta_key', 'current_login_at')
            ->first();

        // If there was a current login, move it to last login
        if ($currentLogin) {
            UserMeta::updateOrCreate(
                [
                    'ref_parent' => $user->id,
                    'meta_key' => 'last_login_at',
                ],
                [
                    'meta_value' => $currentLogin->meta_value,
                    'status' => 'active',
                ]
            );
        }

        // Update the current login time
        UserMeta::updateOrCreate(
            [
                'ref_parent' => $user->id,
                'meta_key' => 'current_login_at',
            ],
            [
                'meta_value' => Carbon::now()->toDateTimeString(),
                'status' => 'active',
            ]
        );

        // Save IP Address
        self::save_user_meta($user->id, 'login_ip_address', self::get_client_ip());

        // Save User Agent (raw browser/device string)
        self::save_user_meta($user->id, 'login_user_agent', self::get_user_agent());

        // Save Session Token
        self::save_user_meta($user->id, 'session_token', session()->getId());

        // Save Country/Locale/Timezone
        self::save_user_meta($user->id, 'login_country', self::get_country());
        self::save_user_meta($user->id, 'login_locale', self::get_locale());
        self::save_user_meta($user->id, 'login_timezone', self::get_timezone());

        static::logDebug('Login info updated for user '.$user->getKey());
    }

    /**
     * Signing out on the website: this browser only. The apps and other browsers stay signed in
     * (everywhere: Support\AccountDeletion::signOutEverywhere()). The caller ends the session.
     */
    public static function process_logout(User $user): bool
    {
        try {
            self::end_web_token($user);

            static::logDebug('Signed out on the website: user '.$user->getKey());

            return true;
        } catch (\Exception $e) {
            static::logError('Logout process failed: '.$e->getMessage());

            return false;
        }
    }
}
