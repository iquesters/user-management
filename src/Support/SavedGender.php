<?php

namespace Iquesters\UserManagement\Support;

use Iquesters\Foundation\Support\PersonGender;
use Iquesters\UserManagement\Models\UserMeta;

/**
 * The gender a person keeps in their profile (user meta "gender"): from Settings, or from a
 * form's "Save my gender to my profile" tick box. Foundation's PersonGender asks here, so forms
 * (event, membership, donate) fill it in. Theirs to change or remove in Settings; wiped with
 * the account.
 */
final class SavedGender
{
    public const META = 'gender';

    /** Settings: nothing kept (a value of its own, so that emptying it is sent too). */
    public const NONE = 'none';

    public static function register(): void
    {
        PersonGender::storedUsing(fn (object $user) => self::of($user), fn (object $user, string $gender) => self::save($user, $gender));
    }

    /** @return array<string, string> Settings' choices */
    public static function choices(): array
    {
        return [self::NONE => 'Not saved'] + PersonGender::OPTIONS;
    }

    public static function of(object $user): ?string
    {
        $id = self::id($user);

        return $id === null ? null : UserMeta::query()->where('ref_parent', $id)->where('meta_key', self::META)->value('meta_value');
    }

    /** Keep it; empty or "none" removes it. */
    public static function save(object $user, ?string $gender): void
    {
        $id = self::id($user);
        if ($id === null) {
            return;
        }
        if (! isset(PersonGender::OPTIONS[$gender ?? ''])) {
            UserMeta::query()->where('ref_parent', $id)->where('meta_key', self::META)->delete();

            return;
        }
        UserMeta::query()->updateOrCreate(['ref_parent' => $id, 'meta_key' => self::META], ['meta_value' => $gender, 'status' => 'active']);
    }

    private static function id(object $user): int|string|null
    {
        return method_exists($user, 'getAuthIdentifier') ? $user->getAuthIdentifier() : ($user->id ?? null);
    }
}
