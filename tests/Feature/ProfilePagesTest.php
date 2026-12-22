<?php

namespace Iquesters\UserManagement\Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Iquesters\Foundation\Support\PersonGender;
use Iquesters\UserManagement\Database\Seeders\UserManagementSeeder;
use Iquesters\UserManagement\Models\UserMeta;
use Iquesters\UserManagement\Support\SetupState;
use Iquesters\UserManagement\Tests\Fixtures\User;
use Iquesters\UserManagement\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class ProfilePagesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        SetupState::markConfigured();
    }

    private function userWithPassword(string $role = 'user'): User
    {
        return $this->makeUser($role, ['password' => Hash::make('Secret-Passw0rd!')]);
    }

    public function test_profile_and_settings_pages_render_the_profile_schema(): void
    {
        $this->seed(UserManagementSeeder::class);
        $this->actingAs($this->userWithPassword());

        $this->get('/myprofile')->assertOk()
            ->assertSee('id="user-profile"', false)
            ->assertSee('data-form-mode="view"', false);

        $this->get('/settings')->assertOk()
            ->assertSee('id="user-profile"', false)
            ->assertSee('data-form-mode="edit"', false)
            ->assertSee('id="user-password-update"', false)
            ->assertSee('id="user-delete-account"', false);
    }

    public function test_users_without_a_password_get_the_set_password_form_and_the_same_delete_form(): void
    {
        $user = $this->makeUser('user');
        $user->setMeta('password_generated', '1');
        $this->actingAs($user);

        // Deleting needs only the tick box now (a countdown that can be stopped), password or not.
        $this->get('/settings')->assertOk()
            ->assertSee('id="user-password-set"', false)
            ->assertSee('id="user-delete-account"', false)
            ->assertSee('This starts a 30-day countdown', false);
    }

    public function test_seeded_schemas_load_theme_options_from_master_data(): void
    {
        $this->seed(UserManagementSeeder::class);
        $this->actingAs($this->userWithPassword());

        $parent = DB::table('master_data')->insertGetId(['key' => 'theme', 'value' => 'Theme', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        foreach (['darkly' => 'Darkly', 'current_theme' => 'default'] as $key => $value) {
            DB::table('master_data')->insert(['key' => $key, 'value' => $value, 'parent_id' => $parent, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        }

        $theme = collect($this->getJson('/api/noauth/form/user-profile')->assertOk()->json('response_schema.data.fields'))
            ->firstWhere('id', 'theme');

        $this->assertSame([['value' => '', 'label' => 'Application default'], ['value' => 'darkly', 'label' => 'Darkly']], $theme['options']);
    }

    public function test_profile_update_answers_the_schema_form_with_json(): void
    {
        $user = $this->userWithPassword();
        $this->actingAs($user);

        $this->patchJson('/profile/update', ['name' => 'New Name', 'theme' => ''])
            ->assertOk()
            ->assertJson(['success' => true, 'redirect_url' => '/settings']);

        $this->assertSame('New Name', $user->fresh()->name);
        $this->patchJson('/profile/update', ['name' => ''])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->patchJson('/profile/update', ['name' => 'X', 'theme' => 'not-a-theme'])->assertStatus(422)->assertJsonValidationErrors('theme');
    }

    public function test_a_name_the_person_gave_is_theirs_and_a_guessed_one_is_not(): void
    {
        $real = fn ($user) => \Iquesters\Foundation\Support\PersonName::real($user->fresh());
        \Spatie\Permission\Models\Role::findOrCreate('user', 'web'); // new accounts get the default role

        // Signed up with a code and no name: guessed from the email ("pritam@…" → "Pritam"), not prefilled.
        $guessed = \Iquesters\UserManagement\Helpers\RegistrationHelper::register_user(null, 'email', 'pritam@iquesters.test');
        $this->assertSame('Pritam', $guessed->name);
        $this->assertNull($real($guessed));

        // They save their name in Settings, even the same "Pritam": now it's theirs.
        $this->actingAs($guessed)->patchJson('/profile/update', ['name' => 'Pritam'])->assertOk();
        $this->assertSame('Pritam', $real($guessed));

        // A name given at sign-up (typed, or from Google): theirs from the start.
        $given = \Iquesters\UserManagement\Helpers\RegistrationHelper::register_user('Sourav Das', 'email', 'sourav@iquesters.test');
        $this->assertSame('Sourav Das', $real($given));
    }

    public function test_the_gender_saved_in_settings_or_from_a_form_is_filled_in_on_forms(): void
    {
        $user = $this->makeUser('user', ['name' => 'Asha Roy']);
        \Iquesters\UserManagement\Support\Terms::record($user);
        $offered = ['male', 'female', 'other'];
        $this->assertSame(['ask_gender' => true], PersonGender::values($user, $offered));

        // From a form, the box ticked; then changed and removed in Settings.
        PersonGender::saveFrom($user, ['gender' => 'male', 'save_gender' => true]);
        $this->assertSame(['gender' => 'male'], PersonGender::values($user, $offered));
        $this->assertSame([], array_intersect_key(PersonGender::values($this->makeUser('user'), $offered), ['gender' => 1]), 'theirs only');
        $this->actingAs($user)->patchJson('/profile/update', ['name' => 'Asha Roy', 'gender' => 'female'])->assertOk();
        $this->assertSame('female', PersonGender::real($user));
        $this->patchJson('/profile/update', ['name' => 'Asha Roy'])->assertOk();
        $this->assertSame('female', PersonGender::real($user), 'left alone when not sent');
        $this->patchJson('/profile/update', ['name' => 'Asha Roy', 'gender' => 'x'])->assertStatus(422)->assertJsonValidationErrors('gender');
        $this->patchJson('/profile/update', ['name' => 'Asha Roy', 'gender' => 'none'])->assertOk();
        $this->assertNull(PersonGender::real($user));
        $this->assertDatabaseMissing('user_metas', ['ref_parent' => $user->id, 'meta_key' => 'gender']);
    }

    public function test_the_mobile_saved_in_settings_is_theirs_and_prefilled(): void
    {
        \Spatie\Permission\Models\Role::findOrCreate('user', 'web');
        $real = fn ($user) => \Iquesters\Foundation\Support\PersonPhone::real($user->fresh());
        $user = \Iquesters\UserManagement\Helpers\RegistrationHelper::register_user('Pritam Bag', 'email', 'pritam@iquesters.test');
        // Agreed to the Terms, as at sign-up (otherwise every page goes to /accept-terms first).
        \Iquesters\UserManagement\Support\Terms::record($user);
        $this->assertNull($real($user)); // no number yet

        // Saved in Settings as country code + mobile: stored as a code sign-in stores it, theirs, not yet verified.
        $this->actingAs($user)->patchJson('/profile/update', ['name' => 'Pritam Bag', 'phone_code' => '+91', 'phone' => '98000 00001'])->assertOk();
        $this->assertSame('+919800000001', $user->fresh()->phone);
        $this->assertNull($user->fresh()->phone_verified_at);
        $this->assertSame(['+91', '98000 00001'], $real($user));

        // Settings shows it as the two fields again.
        $this->get('/settings')->assertOk();

        // Not a mobile of that country, or another account's number: refused.
        $this->patchJson('/profile/update', ['name' => 'Pritam Bag', 'phone_code' => '+91', 'phone' => '12345'])->assertStatus(422)->assertJsonValidationErrors('phone');
        $other = \Iquesters\UserManagement\Helpers\RegistrationHelper::register_user('Sourav Das', 'email', 'sourav@iquesters.test');
        $other->forceFill(['phone' => '+919800000002'])->save();
        $this->patchJson('/profile/update', ['name' => 'Pritam Bag', 'phone_code' => '+91', 'phone' => '98000 00002'])->assertStatus(422)->assertJsonValidationErrors('phone');

        // Removed (they still sign in with their email): nothing to prefill.
        $this->patchJson('/profile/update', ['name' => 'Pritam Bag', 'phone_code' => '+91', 'phone' => ''])->assertOk();
        $this->assertNull($user->fresh()->phone);
        $this->assertNull($real($user));

        // A number an admin typed, never saved by the person nor verified: not prefilled.
        $this->assertNull($real($other));
    }

    public function test_the_device_is_noted_at_each_sign_in_for_emails(): void
    {
        $user = $this->userWithPassword();
        \Illuminate\Support\Facades\Route::middleware('web')->get('/__signin', fn () => event(new \Illuminate\Auth\Events\Login('web', $user, false)) ? 'ok' : 'ok');
        $prefs = fn () => \Iquesters\UserManagement\Support\TimePreferences::forUser($user);

        // Signing in on an Indian laptop: noted apart from their own choice (Settings still "Automatic").
        $this->withUnencryptedCookie('iq_tz', 'Asia/Kolkata')->withUnencryptedCookie('iq_fmt', 'dmy-12')->get('/__signin')->assertOk();
        $this->assertSame([null, 'Asia/Kolkata', 'dmy', '12'], [$prefs()['timezone'], $prefs()['detected_timezone'], $prefs()['detected_date_format'], $prefs()['detected_clock']]);

        // An email to them (no device to ask): their sign-in device, not the sender's.
        $email = fn () => \Iquesters\Foundation\Support\LocalTime::as($prefs(), fn () => \Iquesters\Foundation\Support\LocalTime::show(\Illuminate\Support\Carbon::parse('2027-01-03 12:30:00', 'UTC')));
        $this->assertSame('3 Jan 2027, 6:00 PM', $email());

        // The next sign-in, from a US phone: updated.
        $this->withUnencryptedCookie('iq_tz', 'America/New_York')->withUnencryptedCookie('iq_fmt', 'mdy-12')->get('/__signin')->assertOk();
        $this->assertSame('Jan 3, 2027, 7:30 AM', $email());
    }

    public function test_each_person_chooses_how_dates_and_times_are_shown(): void
    {
        $user = $this->userWithPassword();
        $this->actingAs($user);
        \Illuminate\Support\Facades\Route::middleware(['web', 'auth'])->get('/__when', fn () => \Iquesters\Foundation\Support\LocalTime::show(\Illuminate\Support\Carbon::parse('2027-01-03 12:30:00', 'UTC')));

        // Not a real choice: refused.
        $this->patchJson('/profile/update', ['name' => 'A', 'timezone' => 'Mars/Base', 'date_format' => 'xyz', 'clock' => '13'])
            ->assertStatus(422)->assertJsonValidationErrors(['timezone', 'date_format', 'clock']);

        // Their choice wins over the device's (an Indian phone, 12-hour).
        $this->patchJson('/profile/update', ['name' => 'A', 'timezone' => 'Europe/London', 'date_format' => 'mdy', 'clock' => '24'])->assertOk();
        $this->withUnencryptedCookie('iq_tz', 'Asia/Kolkata')->withUnencryptedCookie('iq_fmt', 'dmy-12')
            ->get('/__when')->assertSee('Jan 3, 2027, 12:30');

        // Back to automatic: the device's again.
        $this->patchJson('/profile/update', ['name' => 'A', 'timezone' => '', 'date_format' => '', 'clock' => ''])->assertOk();
        $this->withUnencryptedCookie('iq_tz', 'Asia/Kolkata')->withUnencryptedCookie('iq_fmt', 'dmy-12')
            ->get('/__when')->assertSee('3 Jan 2027, 6:00 PM');
    }

    public function test_password_update_and_first_password(): void
    {
        $user = $this->userWithPassword();
        $this->actingAs($user);

        $this->putJson('/password', ['current_password' => 'wrong', 'password' => 'N3w-Passw0rd!', 'password_confirmation' => 'N3w-Passw0rd!'])
            ->assertStatus(422)->assertJsonValidationErrors('current_password');

        $this->putJson('/password', ['current_password' => 'Secret-Passw0rd!', 'password' => 'N3w-Passw0rd!', 'password_confirmation' => 'N3w-Passw0rd!'])
            ->assertOk()->assertJson(['success' => true]);
        $this->assertTrue(Hash::check('N3w-Passw0rd!', $user->fresh()->password));

        // Signed up without a password: no current password needed.
        $google = $this->makeUser('user');
        $google->setMeta('password_generated', '1');
        $this->actingAs($google);
        $this->putJson('/password', ['password' => 'N3w-Passw0rd!', 'password_confirmation' => 'N3w-Passw0rd!'])->assertOk();
        $this->assertTrue(Hash::check('N3w-Passw0rd!', $google->fresh()->password));
        $this->assertTrue($google->fresh()->hasUsablePassword());
    }

    public function test_delete_account_needs_the_tick_box_starts_the_countdown_and_keeps_the_last_super_admin(): void
    {
        $admin = $this->userWithPassword('super-admin');
        $this->actingAs($admin);

        // Sent by the schema form as POST + _method=DELETE.
        $this->postJson('/profile', ['_method' => 'DELETE'])->assertStatus(422)->assertJsonValidationErrors('accept_terms');
        $this->postJson('/profile', ['_method' => 'DELETE', 'accept_terms' => '1'])
            ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'only super admin'));
        $this->assertNull($admin->fresh()->deletion_requested_at);

        // Not deleted now: it waits, and they are signed out.
        $user = $this->userWithPassword();
        $this->actingAs($user);
        $this->postJson('/profile', ['_method' => 'DELETE', 'accept_terms' => '1'])
            ->assertOk()->assertJson(['success' => true, 'redirect_url' => '/'])
            ->assertJsonPath('message', fn ($m) => str_starts_with($m, 'Deletion scheduled.'));
        $this->assertNotNull($user->fresh());
        $this->assertNotNull($user->fresh()->deletion_requested_at);
        $this->assertGuest();
    }

    public function test_the_delete_box_says_what_happens_with_the_days_set_now(): void
    {
        \Iquesters\Foundation\Support\ConfProvider::from(\Iquesters\Foundation\Enums\Module::USER_MGMT)->update(['account_deletion_days' => 45]);

        $form = \Iquesters\UserInterface\Support\LiveForms::find('user-delete-account');
        $box = collect($form->fields)->firstWhere('id', 'accept_terms');
        $this->assertSame('I understand my account will be deleted after 45 days.', $box->label);
        $this->assertTrue($box->required);
        $this->assertFalse(\Illuminate\Support\Facades\DB::table('form_schemas')->where('slug', 'like', 'user-delete-account%')->exists());
        $this->assertNull(\Iquesters\UserInterface\Support\LiveForms::find('user-delete-other'));
    }

    public function test_profile_picture_upload_serve_and_remove(): void
    {
        Storage::fake('public');
        $user = $this->userWithPassword();
        $this->actingAs($user);

        $this->post('/media/upload', ['media' => [UploadedFile::fake()->image('me.png', 64, 64)]])->assertRedirect();

        $file = $user->profilePictureFile();
        $this->assertNotNull($file);
        $this->assertSame(route('profile.picture', ['filename' => $file]), $user->avatarUrl());
        $this->get(route('profile.picture', ['filename' => $file]))->assertOk();

        $this->post('/remove-profile-picture')->assertRedirect(route('myprofile'));
        $this->assertNull($user->profilePictureFile());
        $this->assertStringStartsWith('https://placehold.co/', $user->avatarUrl());
        $this->assertSame(1, UserMeta::where('ref_parent', $user->id)->where('meta_key', 'profile_picture')->count());
    }

    public function test_picture_schema_form_upload_is_cropped_square_and_answers_json(): void
    {
        Storage::fake('public');
        $user = $this->userWithPassword();
        $this->actingAs($user);

        $this->post('/profile/picture', ['picture' => UploadedFile::fake()->image('wide.jpg', 600, 400)], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJson(['success' => true, 'redirect_url' => '/myprofile']);

        $file = $user->profilePictureFile();
        [$width, $height] = getimagesizefromstring(Storage::disk('public')->get('media/'.$file));
        $this->assertSame([400, 400], [$width, $height]);

        $this->post('/profile/picture', ['picture' => UploadedFile::fake()->create('notes.txt', 1, 'text/plain')], ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonValidationErrors('picture');

        $this->postJson('/remove-profile-picture')->assertOk()->assertJson(['success' => true]);
        $this->assertNull($user->profilePictureFile());
    }

    public function test_my_profile_passes_view_only_values_to_the_schema(): void
    {
        $this->seed(UserManagementSeeder::class);
        $this->actingAs($this->userWithPassword('super-admin'));

        $html = $this->get('/myprofile')->assertOk()->getContent();

        $this->assertStringContainsString('&quot;roles&quot;:[&quot;Super Admin&quot;]', $html);
        $this->assertStringContainsString('&quot;member_since&quot;', $html);

        $schema = json_decode(DB::table('form_schemas')->where('slug', 'user-profile')->value('schema'), true);
        $this->assertSame('/settings', $schema['modes']['view']['editUrl']);
        $this->assertSame(['view'], collect($schema['fields'])->firstWhere('id', 'picture')['showIn']);
    }

    public static function badPictureNames(): array
    {
        return [['..%2F..%2F.env'], ['missing.png'], ['a%5Cb.png']];
    }

    #[DataProvider('badPictureNames')]
    public function test_picture_route_only_serves_existing_media_files(string $name): void
    {
        Storage::fake('public');
        $this->actingAs($this->userWithPassword());

        $this->get('/profile-picture/'.$name)->assertNotFound();
    }

    public function test_picture_route_requires_sign_in(): void
    {
        $this->get('/profile-picture/x.png')->assertRedirect(route('login'));
    }
}
