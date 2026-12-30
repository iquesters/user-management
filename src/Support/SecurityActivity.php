<?php

namespace Iquesters\UserManagement\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\Event;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Events\BusinessEntityRecordSaved;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * What happens to accounts and access, in the activity log (foundation Activity\ActivityLog)
 * and as one info line in the Laravel log.
 *
 *   accountChanged()  every save of a user through its model (Traits\HasUserManagement): the
 *                     password, email, mobile or status changed, whoever's code changed it.
 *   rolesChanged()    a person's roles, called where they are changed.
 *   record()          anything else (roles, permissions, merging, deleting an account).
 *
 * Only ids, uids, field names and an account's status are written: never a password, a code,
 * a token, a name, an email or a mobile.
 */
final class SecurityActivity
{
    use Loggable;

    /** The business entity the Users screen saves through (database/business-entities). */
    private const USER_ACCOUNT = 'user-account';

    /** Greater than 0: accountChanged() records nothing (what is going on records its own entry). */
    private static int $quiet = 0;

    /** What a changed password is recorded as meanwhile (resetting()). */
    private static ?string $passwordAction = null;

    /** @var array{uid: string, roles: array<int, int>, status: ?string}|null a person before the Users screen saves them */
    private static ?array $before = null;

    public static function register(): void
    {
        ActivityLog::actions('user-management', [
            'password_set' => 'Set a first password',
            'password_changed' => 'Changed a password',
            'password_reset' => 'Reset a forgotten password',
            'password_stopped' => 'Stopped the password set before the email or mobile was proved',
            'email_changed' => 'Changed the email of an account',
            'mobile_changed' => 'Changed the mobile of an account',
            'account_invited' => 'Made an account for someone they named',
            'account_status_changed' => 'Changed the status of an account',
            'accounts_merged' => 'Merged two accounts',
            'data_downloaded' => 'Downloaded their data',
            'account_deletion_asked' => 'Asked to delete their account',
            'account_deletion_stopped' => 'Kept their account: the deletion was stopped',
            'account_deleted' => 'Deleted an account for good',
            'role_given' => 'Gave a person a role',
            'role_taken' => 'Took a role from a person',
            'role_created' => 'Made a role',
            'role_changed' => 'Changed a role',
            'role_deleted' => 'Deleted a role',
            'permission_created' => 'Made a permission',
            'permission_changed' => 'Changed a permission',
            'permission_deleted' => 'Deleted a permission',
        ]);

        // The Users screen saves a person and their roles through foundation's business entity
        // API, which writes the roles (and a deleted account's status) without the user model.
        Event::listen(RouteMatched::class, [self::class, 'beforeUserSaved']);
        Event::listen(BusinessEntityRecordSaved::class, [self::class, 'userSaved']);
    }

    /** @param int|null $userId who; left out: the signed-in person */
    public static function record(string $action, Model $record, array $details = [], ?int $userId = null): void
    {
        ActivityLog::record("user-management.{$action}", $record, $details, null, $userId);
        static::logInfo(ActivityLog::text("user-management.{$action}"), [
            'record' => $record->getTable().'#'.$record->getKey(), 'by' => $userId ?? auth()->id(),
        ] + $details);
    }

    /** What $work changes on accounts isn't recorded one by one (it records one entry itself). */
    public static function quietly(callable $work): mixed
    {
        self::$quiet++;
        try {
            return $work();
        } finally {
            self::$quiet--;
        }
    }

    /** A password changed in $work is a forgotten one, reset. */
    public static function resetting(callable $work): mixed
    {
        self::$passwordAction = 'password_reset';
        try {
            return $work();
        } finally {
            self::$passwordAction = null;
        }
    }

    /** A user was saved: its password, email, mobile or status changed? */
    public static function accountChanged(Model $user): void
    {
        if (self::$quiet > 0) {
            return;
        }
        if ($user->wasChanged('password')) {
            // Signed up with Google or a code: it is their first one (hasUsablePassword()).
            $first = $user->getMeta('password_generated') === '1';
            // Nobody is signed in when a forgotten one is reset: it is the account's own person.
            self::record(self::$passwordAction ?? ($first ? 'password_set' : 'password_changed'), $user,
                userId: self::$passwordAction ? (int) $user->getKey() : null);
        }
        foreach (['email' => 'email_changed', 'phone' => 'mobile_changed'] as $column => $action) {
            if ($user->wasChanged($column)) {
                self::record($action, $user, ['done' => match (true) {
                    blank($user->getRawOriginal($column)) => 'added',
                    blank($user->getAttribute($column)) => 'removed',
                    default => 'replaced',
                }]);
            }
        }
        if ($user->wasChanged('status')) {
            self::statusChanged($user, $user->getRawOriginal('status'), $user->getAttribute('status'));
        }
    }

    /** @return array<int, int> the ids of a person's roles now */
    public static function roleIds(Model $user): array
    {
        return method_exists($user, 'roles')
            ? $user->roles()->get()->modelKeys()
            : [];
    }

    /** A person's roles were $before (roleIds()): the ones given and taken since. */
    public static function rolesChanged(Model $user, array $before): void
    {
        $now = self::roleIds($user);
        foreach (['role_given' => array_diff($now, $before), 'role_taken' => array_diff($before, $now)] as $action => $ids) {
            if ($ids !== []) {
                self::record($action, $user, ['role_ids' => array_values($ids)]);
            }
        }
    }

    /** A role was saved; its permissions were $permissionsBefore (ids). Nothing changed: no entry. */
    public static function roleChanged(Model $role, array $permissionsBefore): void
    {
        $now = $role->permissions()->get()->modelKeys();
        $details = array_filter([
            'changed' => $role->wasChanged('name') ? ['name'] : [],
            'permission_ids_added' => array_values(array_diff($now, $permissionsBefore)),
            'permission_ids_removed' => array_values(array_diff($permissionsBefore, $now)),
        ]);
        if ($details !== []) {
            self::record('role_changed', $role, $details);
        }
    }

    /** The Users screen is about to save or delete a person: what they have now. */
    public static function beforeUserSaved(RouteMatched $event): void
    {
        self::$before = null;
        $route = $event->route;
        if (! str_ends_with((string) $route->getName(), '.business-entity.update') && ! str_ends_with((string) $route->getName(), '.business-entity.delete')) {
            return;
        }
        if ($route->parameter('slug') !== self::USER_ACCOUNT) {
            return;
        }
        $user = UserModel::query()->where('uid', (string) $route->parameter('uid'))->first();
        if ($user) {
            self::$before = ['uid' => (string) $user->uid, 'roles' => self::roleIds($user), 'status' => $user->getAttribute('status')];
        }
    }

    /** The Users screen saved or deleted a person (its columns: accountChanged()). */
    public static function userSaved(BusinessEntityRecordSaved $event): void
    {
        // Rows of another business entity have uids of their own, so none is this person's.
        $uid = (string) ($event->record->uid ?? '');
        $created = $event->action === BusinessEntityRecordSaved::CREATED;
        if ($uid === '' || (! $created && $uid !== (self::$before['uid'] ?? null))) {
            return;
        }
        if ($created && $event->definition->root()['table'] !== (new (UserModel::name()))->getTable()) {
            return;
        }
        $user = UserModel::query()->where('uid', $uid)->first();
        if (! $user) {
            return;
        }
        self::rolesChanged($user, $created ? [] : self::$before['roles']);
        if ($event->action === BusinessEntityRecordSaved::DELETED) {
            self::statusChanged($user, self::$before['status'], $user->getAttribute('status'));
        }
        self::$before = null;
    }

    private static function statusChanged(Model $user, ?string $old, ?string $new): void
    {
        if ($old !== $new) {
            self::record('account_status_changed', $user, ['old.status' => $old, 'new.status' => $new]);
        }
    }
}
