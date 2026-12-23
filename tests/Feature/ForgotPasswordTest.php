<?php

namespace Iquesters\UserManagement\Tests\Feature;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Iquesters\UserManagement\Database\Seeders\UserManagementSeeder;
use Iquesters\UserManagement\Tests\TestCase;

class ForgotPasswordTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->postJson('/setup', ['app_name' => 'Gate', 'logo' => UploadedFile::fake()->image('logo.png')]);
        Notification::fake();
    }

    public function test_after_asking_for_the_link_a_page_says_to_check_the_email(): void
    {
        $user = $this->makeUser('user');

        $this->postJson('/forgot-password', ['email' => $user->email])->assertOk()
            ->assertJson(['success' => true, 'redirect_url' => route('password.sent')]);
        Notification::assertSentTo($user, ResetPassword::class);
        $this->get('/forgot-password/sent')->assertOk()->assertSee('Check your email')->assertSee($user->email)->assertSee('Back to sign in');
        // Opened by itself: no address, still a page.
        $this->get('/forgot-password/sent')->assertOk()->assertDontSee($user->email);
    }

    public function test_an_address_without_an_account_gets_an_error_on_the_form(): void
    {
        $this->postJson('/forgot-password', ['email' => 'nobody@example.test'])->assertStatus(422)
            ->assertJson(['success' => false, 'redirect_url' => null])->assertJsonValidationErrors('email');
        $this->from('/forgot-password')->post('/forgot-password', ['email' => 'nobody@example.test'])->assertRedirect('/forgot-password')->assertSessionHasErrors('email');
        Notification::assertNothingSent();
        // Not an address at all: said on the form.
        $this->postJson('/forgot-password', ['email' => 'nobody'])->assertStatus(422)->assertJsonValidationErrors('email');
    }

    public function test_the_email_on_the_reset_form_is_read_only(): void
    {
        $this->seed(UserManagementSeeder::class);
        $fields = collect(json_decode((string) DB::table('form_schemas')->where('slug', 'password_reset-form')->value('schema'), true)['fields'])->keyBy('id');
        $this->assertTrue($fields['email']['readonly']);
        $this->assertTrue($fields['password']['autofocus']);
    }
}
