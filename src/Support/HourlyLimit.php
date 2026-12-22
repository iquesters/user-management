<?php

namespace Iquesters\UserManagement\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * The hourly limits of signing in, whose numbers are settings (0: no limit). Used by the
 * sign-in API (Api\AppAuthController) and by the older website routes
 * (Auth\UnifiedAuthController), so both have the same numbers and words.
 */
final class HourlyLimit
{
    use Loggable;

    /** How many an hour the setting allows (0: no limit). */
    public static function max(string $setting, int $times = 1): int
    {
        return max(0, (int) (ConfProvider::from(Module::USER_MGMT)->{$setting} ?? 0) * $times);
    }

    /**
     * Over the limit: what to tell the person (":minutes" filled in). Within it: null, and
     * counted now unless $count is false.
     */
    public static function refusal(string $key, string $setting, string $message, int $times = 1, bool $count = true): ?string
    {
        $max = self::max($setting, $times);
        if ($max === 0) {
            return null;
        }
        if (RateLimiter::tooManyAttempts($key, $max)) {
            $minutes = max(1, (int) ceil(RateLimiter::availableIn($key) / 60));
            static::logInfo('Sign-in limit reached', ['limit' => $setting, 'ip' => request()->ip()]);

            return str_replace(':minutes', $minutes === 1 ? '1 minute' : "{$minutes} minutes", $message);
        }
        if ($count) {
            RateLimiter::hit($key, 3600);
        }

        return null;
    }

    /**
     * How many identify and code requests one network may make in an hour, whoever they are for
     * (setting app_sign_in_per_ip_hourly). $name: whose counter ("auth-app-ip"). The words are
     * the same whether or not the email or mobile has an account.
     */
    public static function networkRefusal(Request $request, string $name): ?string
    {
        return self::refusal($name.':'.$request->ip(), 'app_sign_in_per_ip_hourly',
            'Too many sign-in attempts from this network. Please try again in :minutes.');
    }
}
