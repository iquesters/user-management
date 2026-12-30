<?php

namespace Iquesters\UserManagement\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\UserManagement\Models\UserMeta;

/**
 * An account's email is proved to be this person's (Google confirms it, or a sign-in code sent
 * to it). The first time, whoever made the account before may have been someone else (/register
 * takes any email with a password): what they could still get in with stops working.
 */
final class EmailProof
{
    use Loggable;

    /** Marks the email verified. Call it before the person is signed in: it signs everyone out. */
    public static function proved(Model $user): void
    {
        if (! empty($user->email_verified_at)) {
            return;
        }
        self::stopOthers($user);
        $user->markEmailAsVerified();
        static::logInfo('Email proved for the first time: the password set before and other sign-ins stopped', ['user_id' => $user->getKey()]);
    }

    /**
     * What whoever made the account could still get in with stops working; only a code (or Google)
     * gets in now. $proves: the address the person will prove, "email" or "phone"; it stays.
     */
    public static function stopOthers(Model $user, string $proves = 'email'): void
    {
        // Their password (a new one can be set in Settings: password_generated), and a mobile
        // they saved without a code, which would sign in. One an admin typed stays.
        $values = ['password' => Hash::make(Str::random(40))];
        if ($proves === 'email' && self::hasOwnMobile($user)) {
            $values['phone'] = null;
            PhoneConfirmation::forget($user);
        }
        SecurityActivity::quietly(fn () => $user->forceFill($values)->save());
        UserMeta::query()->updateOrCreate(['ref_parent' => $user->getKey(), 'meta_key' => 'password_generated'], ['meta_value' => '1', 'status' => 'active']);
        // Their sessions and app tokens.
        AccountDeletion::signOutEverywhere($user);
        ActivityLog::record('user-management.password_stopped', $user, ['changed' => array_keys($values)]);
    }

    /** Whether nobody has anything to get in with but a code: no password of their own, no such mobile. */
    public static function onlyByCode(Model $user): bool
    {
        return $user->getMeta('password_generated') === '1' && ! self::hasOwnMobile($user);
    }

    /** A mobile the person saved themselves, without a code. */
    private static function hasOwnMobile(Model $user): bool
    {
        return trim((string) $user->phone) !== '' && empty($user->phone_verified_at) && PhoneConfirmation::isConfirmed($user);
    }
}
