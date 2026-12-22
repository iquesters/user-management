<?php

namespace Iquesters\UserManagement\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\AccountLifecycle;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\UserManagement\Models\UserMeta;

/**
 * Deleting an account, like Wiimo: it waits (setting account_deletion_days, 30 by default)
 * and can be stopped until then.
 *
 *   request()  the person asks (website Settings, or DELETE auth/me in the app): refused
 *              while something is unsettled (blockers()); else signed out everywhere, an
 *              email with the date. Asking again keeps the first date.
 *   onSignIn() signing in while it waits does NOT stop it: the website and the apps show
 *              "Keep my account" instead of everything else (an email says someone signed
 *              in). An older app that doesn't show that screen: signing in stops it.
 *   cancel()   "Keep my account" (after ticking the Terms box): stopped, a welcome back email.
 *   erase()    when the wait is over (the daily user-management:delete-accounts): the
 *              person's details are blanked in every module (AccountLifecycle erasers) and
 *              the account becomes "Deleted user", kept so nothing points to a missing
 *              user; payments, orders and registrations stay. Sign-in details, devices,
 *              roles and the picture are removed.
 */
class AccountDeletion
{
    use Loggable;

    /** users.status of a wiped account. */
    public const STATUS_DELETED = 'deleted';

    public const DELETED_NAME = 'Deleted user';

    /** How many days an account waits before it is wiped. */
    public static function days(): int
    {
        try {
            $days = (int) ConfProvider::from(Module::USER_MGMT)->account_deletion_days;
        } catch (\Throwable) {
            $days = 0;
        }

        return $days > 0 ? $days : 30;
    }

    /** Waiting to be deleted (asked for, not wiped yet). */
    public static function isPending(?Model $user): bool
    {
        return $user !== null
            && ! empty($user->deletion_requested_at)
            && ($user->status ?? null) !== self::STATUS_DELETED;
    }

    /** The day it will be deleted (null: not waiting). */
    public static function deleteAfter(Model $user): ?Carbon
    {
        return self::isPending($user)
            ? Carbon::parse($user->deletion_requested_at)->addDays(self::days())
            : null;
    }

    /**
     * Why it can't be deleted now, in words for the person: the only super admin, and what
     * each module says (an upcoming paid registration, a payment being checked, the only
     * admin of an organisation…). Empty: it can be.
     *
     * @return array<int, string>
     */
    public static function blockers(Model $user): array
    {
        $messages = [];
        if (method_exists($user, 'hasRole') && $user->hasRole('super-admin')
            && UserModel::query()->role('super-admin')->count() <= 1) {
            $messages[] = 'You are the only super admin. Make someone else a super admin first.';
        }

        return array_merge($messages, AccountLifecycle::blockersFor((int) $user->getKey()));
    }

    /**
     * Start the wait: signed out of every device and browser now, an email with the date.
     * Asking again keeps the first date. Check blockers() first.
     */
    public static function request(Model $user): Carbon
    {
        $first = ! self::isPending($user);
        if ($first) {
            $user->forceFill(['deletion_requested_at' => now()])->save();
        }
        self::signOutEverywhere($user);
        $deleteAfter = self::deleteAfter($user);
        if ($first) {
            AccountEmails::send(AccountEmails::SCHEDULED, $user, $deleteAfter);
            ActivityLog::record('user-management.account_deletion_asked', $user, userId: (int) $user->getKey());
        }
        static::logInfo('Account deletion requested', ['user_id' => $user->getKey(), 'delete_after' => $deleteAfter->toIso8601String()]);

        return $deleteAfter;
    }

    /** "Keep my account": stopped. False when nothing was waiting. */
    public static function cancel(Model $user): bool
    {
        if (! self::isPending($user)) {
            return false;
        }
        $user->forceFill(['deletion_requested_at' => null])->save();
        AccountEmails::send(AccountEmails::CANCELLED, $user);
        ActivityLog::record('user-management.account_deletion_stopped', $user, userId: (int) $user->getKey());
        static::logInfo('Account deletion cancelled', ['user_id' => $user->getKey()]);

        return true;
    }

    /**
     * Someone signed in to an account. $gate: the website, or an app that shows the
     * "Keep my account" screen (it sends deletion_gate): the wait goes on and they are
     * emailed. Without it (an older app) signing in stops the deletion, so nothing is
     * deleted behind its back.
     *
     * @return array{pending: bool, cancelled: bool}
     */
    public static function onSignIn(Model $user, bool $gate): array
    {
        if (! self::isPending($user)) {
            return ['pending' => false, 'cancelled' => false];
        }
        if ($gate) {
            AccountEmails::send(AccountEmails::STILL_SCHEDULED, $user, self::deleteAfter($user));

            return ['pending' => true, 'cancelled' => false];
        }

        return ['pending' => false, 'cancelled' => self::cancel($user)];
    }

    /** Every app token and every browser session of the person ends now. */
    public static function signOutEverywhere(Model $user): void
    {
        if (method_exists($user, 'tokens')) {
            $user->tokens()->delete();
        }
        if (config('session.driver') === 'database') {
            $table = (string) (config('session.table') ?: 'sessions');
            if (Schema::hasTable($table)) {
                DB::table($table)->where('user_id', $user->getKey())->delete();
            }
        }
        // "Remember me" cookies stop working.
        $user->forceFill(['remember_token' => Str::random(60)])->save();
        // The stored copy of the admin pages' token of older versions (LoginHelper) goes with the tokens.
        UserMeta::query()->where('ref_parent', $user->getKey())->where('meta_key', 'sanctum_plain_token')->delete();
    }

    /**
     * The accounts whose wait is over.
     *
     * @return \Illuminate\Database\Eloquent\Builder<Model>
     */
    public static function due()
    {
        return UserModel::query()
            ->whereNotNull('deletion_requested_at')
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', self::STATUS_DELETED))
            ->where('deletion_requested_at', '<=', now()->subDays(self::days()));
    }

    /**
     * Wipe every account whose wait is over. One still blocked (e.g. a payment being
     * checked) waits for the next run. Each account on its own: one that fails is logged
     * and listed under failed, and the others are still deleted. One whose owner chose
     * Keep my account meanwhile is left alone (checked again, locked, just before wiping).
     *
     * @return array{deleted: array<int, int>, waiting: array<int, array<int, string>>, failed: array<int, string>}
     */
    public static function deleteDue(bool $dryRun = false): array
    {
        $result = ['deleted' => [], 'waiting' => [], 'failed' => []];
        foreach (self::due()->orderBy('id')->get() as $user) {
            $id = (int) $user->getKey();
            try {
                if ($blockers = self::blockers($user)) {
                    $result['waiting'][$id] = $blockers;
                    static::logWarning('Account deletion waits: something is unsettled', ['user_id' => $id, 'blockers' => $blockers]);

                    continue;
                }
                if ($dryRun || self::erase($user, true)) {
                    $result['deleted'][] = $id;
                }
            } catch (\Throwable $e) {
                $result['failed'][$id] = $e->getMessage();
                static::logError('Account deletion failed; the others carry on', ['user_id' => $id, 'error' => $e->getMessage()]);
            }
        }

        return $result;
    }

    /**
     * Wipe the person now (the wait is over): see the class comment. With $onlyIfDue, the
     * account is read again under a lock first and left alone (false) unless it is still
     * waiting to be deleted and its wait is over.
     */
    public static function erase(Model $user, bool $onlyIfDue = false): bool
    {
        $email = (string) ($user->email ?? '');
        $lastEmail = AccountEmails::valuesFor($user);
        $picture = UserMeta::query()->where('ref_parent', $user->getKey())->where('meta_key', 'profile_picture')->value('meta_value');

        $erased = SecurityActivity::quietly(fn () => DB::transaction(function () use ($user, $onlyIfDue) {
            $id = (int) $user->getKey();
            if ($onlyIfDue && ! self::due()->whereKey($id)->lockForUpdate()->exists()) {
                return false;
            }
            $identifiers = array_values(array_filter([$user->email ?? null, $user->phone ?? null]));

            AccountLifecycle::erase($id);

            self::signOutEverywhere($user);
            if (method_exists($user, 'syncRoles')) {
                $user->syncRoles([]);
            }
            if (method_exists($user, 'syncPermissions')) {
                $user->syncPermissions([]);
            }
            UserMeta::query()->where('ref_parent', $id)->delete();
            if ($identifiers && Schema::hasTable('otp_attempts')) {
                DB::table('otp_attempts')->whereIn('identifier_value', $identifiers)->delete();
            }

            $columns = [
                'name' => self::DELETED_NAME,
                'email' => null,
                'email_verified_at' => null,
                'password' => Hash::make(Str::random(40)),
                'remember_token' => null,
                'status' => self::STATUS_DELETED,
            ];
            foreach (['phone' => null, 'phone_verified_at' => null] as $column => $value) {
                if (Schema::hasColumn($user->getTable(), $column)) {
                    $columns[$column] = $value;
                }
            }
            $user->forceFill($columns)->save();
            UserMeta::create(['ref_parent' => $id, 'meta_key' => 'account_deleted_at', 'meta_value' => now()->toIso8601String(), 'status' => 'active']);

            return true;
        }));
        if (! $erased) {
            static::logInfo('Account deletion skipped: no longer waiting to be deleted', ['user_id' => $user->getKey()]);

            return false;
        }

        if ($picture) {
            try {
                Storage::disk('public')->delete('media/'.$picture);
            } catch (\Throwable $e) {
                static::logWarning('The deleted account\'s picture was not removed: '.$e->getMessage());
            }
        }
        AccountEmails::deliver(AccountEmails::DELETED, $email, $lastEmail, null);
        ActivityLog::record('user-management.account_deleted', $user);
        static::logInfo('Account deleted', ['user_id' => $user->getKey()]);

        return true;
    }
}
