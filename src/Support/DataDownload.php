<?php

namespace Iquesters\UserManagement\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\RateLimiter;
use Iquesters\Foundation\Support\PersonalData;
use Iquesters\UserManagement\Services\OtpService;

/**
 * Download my data (Settings on the website, the apps and this site), in two steps:
 *
 *   sendCode()  a code to the person's own confirmed email, else their confirmed mobile. The
 *               request never says where to.
 *   file()      the code is right: everything the modules keep about them (foundation
 *               PersonalData, the same as `php artisan person:export` makes).
 *
 * The code works only for this and only for them (OtpService::forDataDownload()). Only a file
 * really given counts towards the few an hour, not a wrong code.
 */
final class DataDownload
{
    public const PER_HOUR = 3;

    public const LIMITED = 'You downloaded your data a few times already. Please try again in an hour.';

    public const NO_CONTACT = 'We need a confirmed email or mobile number to send you a code. Please confirm one in Sign-in details first.';

    /**
     * Where their code goes; null: no confirmed email or mobile a code can be sent to.
     *
     * @return array{identifier_type: string, normalized_identifier: string, masked_identifier: string, delivery_channel: string}|null
     */
    public static function via(Model $user): ?array
    {
        foreach (['email' => 'email_verified_at', 'phone' => 'phone_verified_at'] as $kind => $verified) {
            $value = trim((string) $user->{$kind});
            if ($value === '' || empty($user->{$verified})) {
                continue;
            }
            $via = AccountMerge::resolve($value);
            if (app(OtpService::class)->canSendBy($via['delivery_channel'])) {
                return $via;
            }
        }

        return null;
    }

    /** How many seconds until they may download again; 0: now. */
    public static function wait(Model $user): int
    {
        $key = self::key($user);

        return RateLimiter::tooManyAttempts($key, self::PER_HOUR) ? max(1, RateLimiter::availableIn($key)) : 0;
    }

    /** @return array{success: bool, message: string, cooldown_seconds?: int, limited?: bool} */
    public static function sendCode(Model $user, array $via, ?string $ip, ?string $userAgent): array
    {
        $sent = app(OtpService::class)->forDataDownload($user)->sendRegistrationOtp(
            $via['identifier_type'], $via['normalized_identifier'], $via['delivery_channel'], $ip, $userAgent
        );

        return empty($sent['limited']) ? $sent : ['success' => false, 'message' => AccountMerge::LIMITED];
    }

    /** Is this the code sent to them for this? It works once. Null: yes; else what to tell them. */
    public static function refusal(Model $user, array $via, string $code, ?string $ip): ?string
    {
        $checked = app(OtpService::class)->forDataDownload($user)->verifyOtpChallenge(
            $via['identifier_type'], $via['normalized_identifier'], $via['delivery_channel'], $code, $ip
        );

        return $checked['success'] ? null : ($checked['message'] ?? 'That code is not right.');
    }

    /** @return array{made_at: string, person: mixed, data: array} their data, counted and in the activity log */
    public static function file(Model $user): array
    {
        $file = [
            'made_at' => now()->toIso8601String(),
            'person' => $user->uid ?? $user->getKey(),
            'data' => app(PersonalData::class)->of((int) $user->getKey()),
        ];
        RateLimiter::hit(self::key($user), 3600);
        SecurityActivity::record('data_downloaded', $user);

        return $file;
    }

    private static function key(Model $user): string
    {
        return 'user-data-download:'.$user->getKey();
    }
}
