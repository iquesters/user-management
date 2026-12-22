<?php

namespace Iquesters\UserManagement\Helpers;

use Illuminate\Support\Facades\Request;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\UserManagement\Models\UserMeta;
use Iquesters\Foundation\Support\Uid;

abstract class BaseAuthHelper
{
    use Loggable;

    /**
     * Generate a unique ULID for user
     */
    protected static function generate_uid(): string
    {
        return Uid::make();
    }

    /**
     * Save user meta data
     */
    protected static function save_user_meta(int $userId, string $metaKey, ?string $metaValue): void
    {
        if (empty($metaValue)) {
            return;
        }

        UserMeta::updateOrCreate(
            [
                'ref_parent' => $userId,
                'meta_key' => $metaKey,
            ],
            [
                'meta_value' => $metaValue,
                'status' => 'active',
            ]
        );
    }

    /**
     * Get client IP address
     */
    protected static function get_client_ip(): string
    {
        return Request::ip() ?? '0.0.0.0';
    }

    /**
     * Get user agent string
     */
    protected static function get_user_agent(): string
    {
        return Request::header('User-Agent') ?? 'Unknown';
    }

    /**
     * Get country from IP using free API
     */
    protected static function get_country(): string
    {
        try {
            $ip = self::get_client_ip();

            // Skip localhost
            if ($ip === '127.0.0.1' || $ip === '::1' || $ip === '0.0.0.0') {
                return 'LOCAL';
            }

            // Try to get country from ip-api.com (free, no API key needed)
            $timeout = stream_context_create([
                'http' => ['timeout' => 3],
            ]);

            $response = @file_get_contents("http://ip-api.com/json/{$ip}", false, $timeout);

            if ($response) {
                $data = json_decode($response, true);
                if ($data && isset($data['countryCode'])) {
                    return $data['countryCode'];
                }
            }

            return 'UNKNOWN';
        } catch (\Exception $e) {
            static::logWarning('Could not determine country: '.$e->getMessage());

            return 'UNKNOWN';
        }
    }

    public static function getDetectedCountryCode(): string
    {
        return self::get_country();
    }

    /**
     * Get locale/language
     */
    protected static function get_locale(): string
    {
        return config('app.locale') ?? app()->getLocale() ?? 'en';
    }

    /**
     * Get timezone
     */
    protected static function get_timezone(): string
    {
        return config('app.timezone') ?? 'UTC';
    }
}
