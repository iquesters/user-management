<?php

namespace Iquesters\UserManagement\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\UserManagement\Database\Seeders\UserManagementSeeder;
use Iquesters\UserManagement\Models\OtpAttempt;
use Iquesters\UserManagement\Services\RegistrationFieldService;
use Iquesters\UserManagement\Support\AuthFormSchema;
use Iquesters\UserManagement\Tests\TestCase;
use Iquesters\Foundation\Support\Uid;

/**
 * Every auth form is a form schema (2.7): the schemas exist, the pages render them by
 * default, and the endpoints answer the engine's fetch() with JSON + redirect_url.
 */
class AuthFormSchemasTest extends TestCase
{
    private const API = '/api/user-management/v1/auth';

    protected function setUp(): void
    {
        parent::setUp();
        \Spatie\Permission\Models\Role::findOrCreate('user', 'web');
        app(\Illuminate\Contracts\Bus\Dispatcher::class)->withoutDispatchingAfterResponses();
    }

    /** A site that asks a new account for a required "Batch" (sign-up field settings). */
    private function withBatchField(): void
    {
        app()->instance(RegistrationFieldService::class, new class extends RegistrationFieldService
        {
            public function validationRules(): array
            {
                return ['fields.batch' => ['required', 'string', 'max:255']];
            }

            public function metaPayload(array $submittedFields): array
            {
                return isset($submittedFields['batch']) ? ['batch' => (string) $submittedFields['batch']] : [];
            }

            public function presentableFields(): array
            {
                return [['identifier' => 'batch', 'label' => 'Batch', 'required' => true, 'field_type' => 'text', 'default_value' => null]];
            }
        });
    }

    private function fromSite(): self
    {
        return $this->withHeaders(['Referer' => config('app.url').'/auth/unified', 'Origin' => config('app.url')]);
    }

    public function test_the_pages_render_form_schemas_by_default(): void
    {
        $this->assertSame(AuthFormSchema::SCHEMA, AuthFormSchema::formType());
        $this->assertFalse(AuthFormSchema::showsClassic());
    }

    public function test_the_seeder_adds_a_schema_for_every_auth_form(): void
    {
        $this->seed(UserManagementSeeder::class);

        foreach ([
            'login-with-password', 'register', 'setup-form', 'password_reset_link-form', 'password_reset-form',
            'password-confirm-form', 'verification-send-form', 'logout-form', 'accept-terms',
            'unified-identify-email', 'unified-verify-otp', 'unified-login-with-password', 'unified-register-details',
        ] as $slug) {
            $this->assertNotNull(AuthFormSchema::schema($slug), "form schema {$slug}");
        }
    }

    public function test_older_sign_in_forms_are_written_again_when_the_site_was_not_seeded(): void
    {
        // A site updated without user-management:seed: its code form still sends to the older routes.
        DB::table('form_schemas')->updateOrInsert(['slug' => 'unified-verify-otp'], [
            'uid' => \Iquesters\Foundation\Support\Uid::make(), 'name' => 'Old', 'description' => 'Old',
            'schema' => json_encode(['endpoint' => '/auth/otp/verify', 'method' => 'POST', 'fields' => [['id' => 'flow_token', 'type' => 'hidden']]]),
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);

        AuthFormSchema::syncSignIn();

        $this->assertSame(AuthFormSchema::SIGN_IN_VERIFY, AuthFormSchema::schema('unified-verify-otp')['endpoint']);
        $this->assertSame(AuthFormSchema::SIGN_IN_IDENTIFY, AuthFormSchema::schema('unified-identify-email')['endpoint']);
        $this->assertSame(AuthFormSchema::SIGN_IN_IDENTIFY, AuthFormSchema::schema('unified-identify-phone')['endpoint']);
        $this->assertContains('code', array_column(AuthFormSchema::schema('unified-verify-otp')['fields'], 'id'));

        // Up to date: not written again.
        $updatedAt = DB::table('form_schemas')->where('slug', 'unified-verify-otp')->value('updated_at');
        $this->travel(5)->minutes();
        AuthFormSchema::syncSignIn();
        $this->assertSame($updatedAt, DB::table('form_schemas')->where('slug', 'unified-verify-otp')->value('updated_at'));
    }

    public function test_the_sign_up_details_schema_follows_the_sign_up_field_settings(): void
    {
        $this->withBatchField();
        AuthFormSchema::syncRegistrationDetails();

        $schema = AuthFormSchema::schema(AuthFormSchema::REGISTRATION_DETAILS);
        $this->assertSame('/api/user-management/v1/auth/code/verify', $schema['endpoint']);
        $fields = collect($schema['fields'])->keyBy('id');
        $this->assertSame(['identifier', 'accept_terms', 'code', 'batch'], $fields->keys()->all());
        $this->assertSame('hidden', $fields['code']['type']);
        $this->assertTrue($fields['batch']['meta']);
        $this->assertTrue($fields['batch']['required']);

        // Unchanged settings: the row isn't written again.
        $updatedAt = DB::table('form_schemas')->where('slug', AuthFormSchema::REGISTRATION_DETAILS)->value('updated_at');
        $this->travel(5)->minutes();
        AuthFormSchema::syncRegistrationDetails();
        $this->assertSame($updatedAt, DB::table('form_schemas')->where('slug', AuthFormSchema::REGISTRATION_DETAILS)->value('updated_at'));
    }

    public function test_sign_up_fields_sent_as_meta_by_the_details_form_make_the_account(): void
    {
        $this->withBatchField();
        $this->fromSite()->postJson(self::API.'/code/request', ['identifier' => 'tora@example.test'])->assertOk();
        OtpAttempt::query()->where('identifier_value', 'tora@example.test')->update(['code_hash' => Hash::make('482913')]);

        // The code step without the field: refused before the code is used, named as the form sent it.
        $this->fromSite()->postJson(self::API.'/code/verify', ['identifier' => 'tora@example.test', 'code' => '482913', 'accept_terms' => '1', 'meta' => []])
            ->assertStatus(422)->assertJsonValidationErrors('meta.batch', 'response_schema.errors');
        $this->assertGuest();

        // The details form: the same code, the field under meta.
        $this->fromSite()->postJson(self::API.'/code/verify', ['identifier' => 'tora@example.test', 'code' => '482913', 'accept_terms' => '1', 'meta' => ['batch' => '2012']])
            ->assertCreated()->assertJsonPath('response_schema.data.created', true);
        $user = UserModel::query()->where('email', 'tora@example.test')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('2012', $user->getMeta('batch'));
    }

    public function test_confirm_password_resend_verification_and_sign_out_answer_the_form_with_json(): void
    {
        $user = UserModel::query()->create([
            'uid' => Uid::make(), 'name' => 'Ira', 'email' => 'ira@example.test',
            'password' => Hash::make('secret-pass-1'), 'status' => 'active',
        ]);
        $this->actingAs($user);

        $this->postJson('/confirm-password', ['password' => 'wrong'])->assertStatus(422)->assertJsonValidationErrors('password');
        $this->postJson('/confirm-password', ['password' => 'secret-pass-1'])
            ->assertOk()->assertJsonPath('success', true)->assertJsonStructure(['redirect_url']);

        // (The test User fixture can't send mail, so the already-verified answer is checked.)
        $user->forceFill(['email_verified_at' => now()])->save();
        $this->postJson('/email/verification-notification')
            ->assertOk()->assertJsonPath('success', true)->assertJsonStructure(['redirect_url']);

        $this->postJson('/logout')->assertOk()->assertJsonPath('redirect_url', url('/'));
        $this->assertGuest();
    }
}
