<?php

namespace Iquesters\UserManagement\Helpers;

use Carbon\Carbon;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\UserManagement\Models\UserMeta;
use Iquesters\UserManagement\Services\IdentifierResolverService;
use Iquesters\UserManagement\Services\PhoneNumberService;
use Spatie\Permission\Models\Role;

class RegistrationHelper extends BaseAuthHelper
{
    use Loggable;

    /**
     * Handle user registration from traditional form or OAuth
     *
     * @param  string  $email
     * @param  string  $password  (optional - for traditional registration)
     * @param  array  $meta  (optional - for OAuth data like google_id, avatar, etc)
     * @param  bool  $invited  made for someone else (Support\InvitedAccounts): the name isn't confirmed by them, and the request's IP address and device aren't theirs
     * @return User
     */
    public static function register_user(
        ?string $name,
        // string $email,
        string $identifierType,
        string $identifierValue,
        ?string $password = null,
        bool $email_verified = false,
        array $meta = [],
        array $extraAttributes = [],
        bool $invited = false
    ): Model {
        $resolvedIdentifier = self::normalizeIdentifier($identifierType, $identifierValue);
        $resolvedName = trim((string) $name);
        // A name the person gave (typed, or from Google) is theirs; one guessed from the email or phone is not
        // (forms then leave "Name" for them to type: foundation PersonName).
        if ($resolvedName !== '' && ! $invited && ! str_contains($resolvedName, '@')) {
            $meta[\Iquesters\UserManagement\Support\NameConfirmation::META] = '1';
        }
        $resolvedName = $resolvedName !== '' ? $resolvedName : self::default_name_for_identifier($resolvedIdentifier);

        static::logDebug('Registering new user using primary identifier.', [
            'auth_method' => 'registration',
            'operation' => 'register_user',
            'identifier_type' => $identifierType,
            'masked_identifier' => app(IdentifierResolverService::class)->maskIdentifier($identifierType, $resolvedIdentifier),
        ]);

        $existingUser = app(IdentifierResolverService::class)->findUserByIdentifier($identifierType, $resolvedIdentifier);

        // Check if user already exists
        // $existingUser = UserModel::query()->where('email', $email)->first();
        if ($existingUser) {
            if (empty($existingUser->uid)) {
                $existingUser->update(['uid' => self::generate_uid()]);
            }

            return $existingUser;
        }

        // ✅ Determine role BEFORE user creation
        $existingUserCount = UserModel::query()->count();
        $roleToAssign = null;

        // ✅ Ensure super-admin role exists
        $superAdminRole = Role::firstOrCreate(
            ['name' => 'super-admin'],
            ['guard_name' => 'web']
        );

        if ($existingUserCount === 0) {
            // This is the first-ever user
            $roleToAssign = $superAdminRole;
            static::logDebug("Preparing to assign 'super-admin' role to the first registered user");
        } else {
            // Use configured default role
            $defaultRole = ConfProvider::from(Module::USER_MGMT)->default_user_role;

            if (! $defaultRole) {
                throw new \RuntimeException('Default user role is not configured.');
            }

            $roleToAssign = Role::where('name', $defaultRole)->first();

            if (! $roleToAssign) {
                $message = "Default user role '{$defaultRole}' not found in database. Please seed or create it.";
                static::logError($message);
                throw new \RuntimeException($message);
            }
        }

        // ✅ Only now, create the user (safe to persist)

        // ----------------------------
        // CREATE USER
        // ----------------------------
        $userData = [
            'uid' => self::generate_uid(),
            'name' => $resolvedName,
            'status' => 'active',
            'password' => $password ? Hash::make($password) : bcrypt(Str::random(16)),
        ];

        // dynamic assignment (email/phone/pan/voter)
        $userData[$identifierType] = $resolvedIdentifier;
        $userData = array_merge($userData, $extraAttributes);

        $user = UserModel::query()->create($userData);

        // Google / OTP sign-up: the random password above is unknown to the user.
        // Settings then offers "Set a password" instead of asking for it.
        if (! $password) {
            self::save_user_meta($user->id, 'password_generated', '1');
        }

        if ($email_verified) {
            $user->markEmailAsVerified();
        }

        // ✅ Assign validated role
        $user->assignRole($roleToAssign);

        // 🆕 If super admin, assign all modules automatically
        if ($roleToAssign->name === 'super-admin') {
            // Everyone else gets the default role: nothing to note.
            \Iquesters\UserManagement\Support\SecurityActivity::rolesChanged($user, []);
            try {
                $modules = \Iquesters\Foundation\Models\Module::active()->get();

                foreach ($modules as $module) {
                    $assignedRoles = $module->getAssignedRoleIds() ?? [];

                    if (! in_array($roleToAssign->id, $assignedRoles)) {
                        $assignedRoles[] = $roleToAssign->id;
                        $module->assignRoles($assignedRoles);
                    }
                }

                static::logInfo("All modules assigned to 'super-admin' automatically after first user registration.", [
                    'user_id' => $user->id,
                    'total_modules' => $modules->count(),
                ]);

            } catch (\Throwable $e) {
                static::logError('Failed to auto-assign modules to super-admin', [
                    'error' => $e->getMessage(),
                    'line' => $e->getLine(),
                ]);
            }
        }

        // Save registration info and meta
        self::save_registration_info($user->id, ! $invited);

        foreach ($meta as $key => $value) {
            UserMeta::create([
                'ref_parent' => $user->id,
                'meta_key' => $key,
                'meta_value' => $value,
                'status' => 'active',
            ]);
        }

        // Fire Registered event
        event(new Registered($user));

        static::logInfo('User created successfully.', [
            'auth_method' => 'registration',
            'operation' => 'register_user',
            'user_id' => $user->id,
            'identifier_type' => $identifierType,
            'role' => $roleToAssign->name,
        ]);

        return $user;
    }

    public static function default_name_for_identifier(string $identifierValue): string
    {
        $trimmedIdentifier = trim($identifierValue);

        if ($trimmedIdentifier === '') {
            return 'New User';
        }

        if (str_contains($trimmedIdentifier, '@')) {
            return Str::headline(strtok($trimmedIdentifier, '@') ?: 'New User');
        }

        $digitsOnly = ltrim(app(PhoneNumberService::class)->normalize($trimmedIdentifier), '+');

        return 'User '.substr($digitsOnly, -4);
    }

    /**
     * Save registration device and browser information
     */
    protected static function save_registration_info(int $userId, bool $ownRequest = true): void
    {
        // Save registration timestamp
        UserMeta::create([
            'ref_parent' => $userId,
            'meta_key' => 'registered_at',
            'meta_value' => Carbon::now()->toDateTimeString(),
            'status' => 'active',
        ]);
        // Made by someone else: the request below is theirs, not this person's.
        if (! $ownRequest) {
            return;
        }

        // Save registration IP Address
        self::save_user_meta($userId, 'registration_ip_address', self::get_client_ip());

        // Save User Agent (raw browser/device string)
        self::save_user_meta($userId, 'registration_user_agent', self::get_user_agent());

        // Save Country/Locale/Timezone
        self::save_user_meta($userId, 'registration_country', self::get_country());
        self::save_user_meta($userId, 'registration_locale', self::get_locale());
        self::save_user_meta($userId, 'registration_timezone', self::get_timezone());
    }

    protected static function normalizeIdentifier(string $identifierType, string $identifierValue): string
    {
        return match ($identifierType) {
            'email' => app(IdentifierResolverService::class)->normalizeEmail($identifierValue),
            'phone' => app(IdentifierResolverService::class)->normalizePhone($identifierValue),
            default => $identifierValue,
        };
    }
}
