<?php

namespace Iquesters\UserManagement\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\UserManagement\Models\UserMeta;

/**
 * A person's own choice of how dates and times are shown to them (Settings →
 * Date and time): time zone, date format, clock. Stored as user metas; empty
 * means "automatic" (their device's). Display only: see foundation LocalTime,
 * which asks this first.
 */
class TimePreferences
{
    public const TIMEZONE = 'display_timezone';

    public const DATE_FORMAT = 'display_date_format';

    public const CLOCK = 'display_clock';

    /**
     * What their device had at their last sign-in (kept apart from their own
     * choice, so "Automatic" stays automatic): used where there is no device to
     * ask, e.g. emails, a new device's first page. Updated at every sign-in.
     */
    public const DETECTED = [
        'timezone' => 'detected_timezone',
        'date_format' => 'detected_date_format',
        'clock' => 'detected_clock',
    ];

    /** Tell foundation's LocalTime where the signed-in person's preferences are; note the device at each sign-in. */
    public static function register(): void
    {
        if (! class_exists(LocalTime::class) || ! method_exists(LocalTime::class, 'preferencesUsing')) {
            return;
        }
        LocalTime::preferencesUsing(fn () => auth()->check() ? self::forUser(auth()->user()) : []);
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Login::class, fn ($event) => self::detect($event->user));
    }

    /** @return array{timezone: ?string, date_format: ?string, clock: ?string, detected_timezone: ?string, detected_date_format: ?string, detected_clock: ?string} */
    public static function forUser(Authenticatable $user): array
    {
        $metas = UserMeta::query()
            ->where('ref_parent', $user->getAuthIdentifier())
            ->whereIn('meta_key', [self::TIMEZONE, self::DATE_FORMAT, self::CLOCK, ...array_values(self::DETECTED)])
            ->pluck('meta_value', 'meta_key');

        return [
            'timezone' => $metas[self::TIMEZONE] ?? null,
            'date_format' => $metas[self::DATE_FORMAT] ?? null,
            'clock' => $metas[self::CLOCK] ?? null,
            'detected_timezone' => $metas[self::DETECTED['timezone']] ?? null,
            'detected_date_format' => $metas[self::DETECTED['date_format']] ?? null,
            'detected_clock' => $metas[self::DETECTED['clock']] ?? null,
        ];
    }

    /** At sign-in: save what the device says now (its time zone, date format, clock), when it says anything. */
    public static function detect(Authenticatable $user): void
    {
        try {
            $zone = collect(LocalTime::device('timezone'))->first(fn ($z) => LocalTime::isZone($z));
            $format = LocalTime::device('date_format')[0] ?? null;
            $clock = LocalTime::device('clock')[0] ?? null;
            $values = array_filter([
                'timezone' => $zone,
                'date_format' => is_string($format) && isset(LocalTime::DATE_FORMATS[$format]) ? $format : null,
                'clock' => in_array((string) $clock, ['12', '24'], true) ? (string) $clock : null,
            ]);
            foreach ($values as $field => $value) {
                UserMeta::query()->updateOrCreate(
                    ['ref_parent' => $user->getAuthIdentifier(), 'meta_key' => self::DETECTED[$field]],
                    ['meta_value' => $value, 'status' => 'active']
                );
            }
        } catch (\Throwable $e) {
            report($e); // never in the way of signing in
        }
    }

    /** Save the choices from the Settings form (empty: back to automatic). */
    public static function save(Authenticatable $user, array $values): void
    {
        foreach (['timezone' => self::TIMEZONE, 'date_format' => self::DATE_FORMAT, 'clock' => self::CLOCK] as $field => $key) {
            if (! array_key_exists($field, $values)) {
                continue;
            }
            $value = trim((string) ($values[$field] ?? ''));
            if ($value === '') {
                UserMeta::query()->where('ref_parent', $user->getAuthIdentifier())->where('meta_key', $key)->delete();
            } else {
                UserMeta::query()->updateOrCreate(
                    ['ref_parent' => $user->getAuthIdentifier(), 'meta_key' => $key],
                    ['meta_value' => $value, 'status' => 'active']
                );
            }
        }
    }
}
