<?php

namespace Iquesters\UserManagement\Support;

use Iquesters\Foundation\Support\PersonName;
use Iquesters\UserManagement\Models\UserMeta;

/**
 * Whether an account's name came from the person (given at sign-up, from
 * Google, or saved in Settings) rather than guessed from their email or phone.
 * Stored as the user meta name_confirmed. Foundation's PersonName asks here
 * first, so a confirmed name is prefilled even when it looks like the guess
 * (e.g. "Pritam" for pritam@…).
 */
class NameConfirmation
{
    public const META = 'name_confirmed';

    public static function register(): void
    {
        if (class_exists(PersonName::class) && method_exists(PersonName::class, 'confirmedUsing')) {
            PersonName::confirmedUsing(fn (object $user) => self::isConfirmed($user));
        }
    }

    public static function isConfirmed(object $user): bool
    {
        $id = method_exists($user, 'getAuthIdentifier') ? $user->getAuthIdentifier() : ($user->id ?? null);

        return $id !== null && UserMeta::query()->where('ref_parent', $id)->where('meta_key', self::META)->where('meta_value', '1')->exists();
    }

    /** The person set their name themselves (e.g. in Settings). */
    public static function confirm(object $user): void
    {
        $id = method_exists($user, 'getAuthIdentifier') ? $user->getAuthIdentifier() : ($user->id ?? null);
        if ($id === null) {
            return;
        }
        UserMeta::query()->updateOrCreate(['ref_parent' => $id, 'meta_key' => self::META], ['meta_value' => '1', 'status' => 'active']);
    }
}
