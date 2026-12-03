<?php

namespace Iquesters\UserManagement\Support;

use Iquesters\Foundation\Support\PersonPhone;
use Iquesters\UserManagement\Models\UserMeta;

/**
 * Whether an account's mobile number is one the person saved themselves (in
 * Settings), stored as the user meta phone_confirmed. Foundation's PersonPhone
 * asks here, so forms (event, membership, donate) prefill the number when it
 * is verified (signed in with it by code) or saved by them; a number an admin
 * typed is not prefilled.
 */
final class PhoneConfirmation
{
    public const META = 'phone_confirmed';

    public static function register(): void
    {
        if (class_exists(PersonPhone::class)) {
            PersonPhone::confirmedUsing(fn (object $user) => self::isConfirmed($user));
        }
    }

    public static function isConfirmed(object $user): bool
    {
        $id = method_exists($user, 'getAuthIdentifier') ? $user->getAuthIdentifier() : ($user->id ?? null);

        return $id !== null && UserMeta::query()->where('ref_parent', $id)->where('meta_key', self::META)->where('meta_value', '1')->exists();
    }

    /** The person saved this number themselves (Settings). */
    public static function confirm(object $user): void
    {
        $id = method_exists($user, 'getAuthIdentifier') ? $user->getAuthIdentifier() : ($user->id ?? null);
        if ($id !== null) {
            UserMeta::query()->updateOrCreate(['ref_parent' => $id, 'meta_key' => self::META], ['meta_value' => '1', 'status' => 'active']);
        }
    }

    /** No number any more: nothing of theirs to prefill. */
    public static function forget(object $user): void
    {
        $id = method_exists($user, 'getAuthIdentifier') ? $user->getAuthIdentifier() : ($user->id ?? null);
        if ($id !== null) {
            UserMeta::query()->where('ref_parent', $id)->where('meta_key', self::META)->update(['meta_value' => '0']);
        }
    }
}
