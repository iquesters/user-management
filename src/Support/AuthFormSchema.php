<?php

namespace Iquesters\UserManagement\Support;

use Iquesters\Foundation\Support\Author;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rules\Password;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\UserInterface\Support\DynamicFormSchema;
use Iquesters\Foundation\Support\Uid;

/**
 * Bridges this package's auth forms to iquesters/user-interface's FormSchema
 * engine (form_schemas table + DynamicFormSchema::toRules()) when that
 * package is installed, so one seeded schema drives both the schema-rendered
 * form column and server-side validation. Falls back to null when
 * user-interface isn't installed or the schema hasn't been seeded, so every
 * caller can keep its original hardcoded rules as a fallback.
 */
class AuthFormSchema
{
    public const CLASSIC = 'classic';

    public const SCHEMA = 'schema';

    public const BOTH = 'both';

    /**
     * Which form the auth pages render, from the auth_form_type conf: 'schema' (the
     * default) renders every auth form from its form schema.
     *
     * @deprecated since 2.7: 'classic' and 'both' (the hand-written Blade forms). They
     * still render for a site that set them, and are removed in 3.0. Only without
     * user-interface installed (no form engine) does it fall back to classic.
     */
    public static function formType(): string
    {
        $type = ConfProvider::from(Module::USER_MGMT)
            ->auth_form_type ?? self::SCHEMA;

        if (! in_array($type, [self::CLASSIC, self::SCHEMA, self::BOTH], true)) {
            $type = self::SCHEMA;
        }

        if ($type !== self::CLASSIC && ! view()->exists('userinterface::components.form')) {
            return self::CLASSIC;
        }

        return $type;
    }

    public static function showsClassic(): bool
    {
        return self::formType() !== self::SCHEMA;
    }

    public static function showsSchema(): bool
    {
        return self::formType() !== self::CLASSIC;
    }

    public const REGISTRATION_DETAILS = 'unified-register-details';

    /** Where the sign-in page's forms send (the sign-in API, as the apps). */
    public const SIGN_IN_IDENTIFY = '/api/user-management/v1/auth/identify';

    public const SIGN_IN_VERIFY = '/api/user-management/v1/auth/code/verify';

    /**
     * The sign-in page's own forms (who you are, the code) are written by user-management:seed.
     * A site updated without it still has the older forms, which send to the deprecated
     * /auth/otp/* routes the page no longer drives: nobody could sign in with a code. So the
     * page writes them again when they are the older ones (once; then they are up to date).
     */
    public static function syncSignIn(): void
    {
        if (! Schema::hasTable('form_schemas')) {
            return;
        }
        $current = (self::schema('unified-identify-email')['endpoint'] ?? null) === self::SIGN_IN_IDENTIFY
            && (self::schema('unified-identify-phone')['endpoint'] ?? null) === self::SIGN_IN_IDENTIFY
            && (self::schema('unified-verify-otp')['endpoint'] ?? null) === self::SIGN_IN_VERIFY;
        if (! $current) {
            app(\Iquesters\UserManagement\Database\Seeders\UserManagementSeeder::class)->syncSignInForms();
        }
    }

    /**
     * Keep the sign-up details form schema (the unified sign-in page's "Almost done" step)
     * in step with the sign-up field settings (registration_fields), which a site changes
     * at any time. Its fields are those settings; they are marked meta, so the form sends
     * them under `meta`, which the sign-in API reads as the sign-up fields. The row is
     * written only when it differs. Called by the seeder and by the sign-in page.
     */
    public static function syncRegistrationDetails(): void
    {
        if (! Schema::hasTable('form_schemas')) {
            return;
        }

        $fields = [
            // Filled by the page: who, the agreement from the first step, and the code typed.
            ['id' => 'identifier', 'type' => 'hidden', 'required' => true],
            ['id' => 'accept_terms', 'type' => 'hidden', 'required' => false],
            ['id' => 'code', 'type' => 'hidden', 'required' => true],
        ];

        $types = ['date' => 'date', 'email' => 'email', 'number' => 'number'];
        foreach (app(\Iquesters\UserManagement\Services\RegistrationFieldService::class)->presentableFields() as $field) {
            $fields[] = array_filter([
                'id' => (string) $field['identifier'],
                'label' => $field['label'],
                'type' => $types[strtolower((string) $field['field_type'])] ?? 'text',
                'required' => $field['required'],
                'meta' => true,
                'default' => $field['default_value'] ?: null,
            ], fn ($value) => $value !== null);
        }

        $schema = json_encode([
            'endpoint' => self::SIGN_IN_VERIFY,
            'method' => 'POST',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false]],
            'defaultFieldSize' => 12,
            'submitButtonLabel' => 'Create my account',
            'disableSnackbar' => true,
            'fields' => $fields,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $existing = DB::table('form_schemas')->where('slug', self::REGISTRATION_DETAILS)->first();
        if ($existing && $existing->schema === $schema && $existing->status === 'active') {
            return;
        }

        DB::table('form_schemas')->updateOrInsert(
            ['slug' => self::REGISTRATION_DETAILS],
            [
                'uid' => $existing->uid ?? Uid::make(),
                'name' => 'Unified Sign-in — Sign-up details',
                'description' => 'A new account\'s sign-up fields (from the registration_fields settings), sent with the code',
                'schema' => $schema,
                'extra_info' => $existing->extra_info ?? null,
                'status' => 'active',
                'created_by' => $existing->created_by ?? Author::SYSTEM,
                'updated_by' => Author::SYSTEM,
                'created_at' => $existing->created_at ?? now(),
                'updated_at' => now(),
            ]
        );
    }

    /**
     * Fetch a seeded FormSchema's raw schema array by slug.
     */
    public static function schema(string $slug): ?array
    {
        if (! Schema::hasTable('form_schemas')) {
            return null;
        }

        $raw = DB::table('form_schemas')
            ->where('slug', $slug)
            ->where('status', 'active')
            ->value('schema');

        if (! $raw) {
            return null;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Build a Laravel Password rule from a field's own declarative flags,
     * rather than a single hardcoded policy shared by every password field.
     * Every flag is independently optional, so one form can require more
     * than another (e.g. login's password has none of these — it only needs
     * to match, not satisfy a policy):
     *   - 'minLength' => 10                 minimum length (defaults to 8,
     *                                        same field key client-side
     *                                        validation already uses)
     *   - 'password_mixed_case' => true     require upper AND lower case
     *                                        (Laravel's Password rule only
     *                                        supports requiring both together,
     *                                        not one independently of the other)
     *   - 'password_numbers' => true        require at least one digit
     *   - 'password_symbols' => true        require at least one symbol
     */
    protected static function buildPasswordRule(array $field): Password
    {
        $rule = Password::min($field['minLength'] ?? 8);

        if (! empty($field['password_mixed_case'])) {
            $rule->mixedCase();
        }

        if (! empty($field['password_numbers'])) {
            $rule->numbers();
        }

        if (! empty($field['password_symbols'])) {
            $rule->symbols();
        }

        return $rule;
    }

    /**
     * Build Laravel validation rules from a seeded FormSchema by slug.
     *
     * Supports field flags DynamicFormSchema::toRules() doesn't know about,
     * kept local here rather than in the shared engine:
     *   - 'confirmed' => true            adds the 'confirmed' rule
     *   - 'unique_table' => 'users'      adds 'unique:users,<unique_column|id>'
     *     'unique_column' => 'email'
     *   - 'unique_except_id' => true     appends ',{id}' to the unique rule,
     *     reading the ignored id from $context['id'] (for update forms)
     *   - 'password_policy' => true      builds a Password rule from this
     *     field's own minLength/password_mixed_case/password_numbers/
     *     password_symbols flags (see buildPasswordRule()) — a schema omits
     *     this for a field where complexity rules don't apply.
     *
     * @param  array<string, mixed>  $context  values available to unique_except_id
     */
    public static function rules(string $slug, array $context = []): ?array
    {
        if (! class_exists(DynamicFormSchema::class)) {
            return null;
        }

        $schema = static::schema($slug);

        if ($schema === null) {
            return null;
        }

        $rules = DynamicFormSchema::toRules($schema);

        foreach ($schema['fields'] ?? [] as $field) {
            $fieldId = $field['id'] ?? null;

            if (! $fieldId || ! isset($rules[$fieldId])) {
                continue;
            }

            if (! empty($field['confirmed'])) {
                $rules[$fieldId][] = 'confirmed';
            }

            if (! empty($field['unique_table'])) {
                $column = $field['unique_column'] ?? $fieldId;
                $uniqueRule = "unique:{$field['unique_table']},{$column}";

                if (! empty($field['unique_except_id']) && ! empty($context['id'])) {
                    $uniqueRule .= ','.$context['id'];
                }

                $rules[$fieldId][] = $uniqueRule;
            }

            if (! empty($field['password_policy'])) {
                $rules[$fieldId][] = static::buildPasswordRule($field);
            }
        }

        return $rules;
    }

    /**
     * Build Laravel validation messages from a seeded FormSchema by slug.
     */
    public static function messages(string $slug): array
    {
        if (! class_exists(DynamicFormSchema::class)) {
            return [];
        }

        $schema = static::schema($slug);

        return $schema === null
            ? []
            : DynamicFormSchema::toMessages($schema);
    }
}
