<?php

namespace Iquesters\UserManagement\Tests\Feature;

use Illuminate\Support\Facades\Hash;
use Iquesters\Foundation\Support\AccountLifecycle;
use Iquesters\UserManagement\Database\Seeders\UserManagementSeeder;
use Iquesters\UserManagement\Models\OtpAttempt;
use Iquesters\UserManagement\Models\UserMeta;
use Iquesters\UserManagement\Support\AccountDeletion;
use Iquesters\UserManagement\Support\SetupState;
use Iquesters\UserManagement\Tests\Fixtures\User;
use Iquesters\UserManagement\Tests\TestCase;

/**
 * Deleting an account like Wiimo: a countdown (30 days), "Keep my account" on the website
 * and in the apps, the wipe as "Deleted user" when it is over, and the emails.
 */
class AccountDeletionTest extends TestCase
{
    private const API = '/api/user-management/v1/auth';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('mail.default', 'array');
        $app['config']->set('mail.from', ['address' => 'noreply@example.test', 'name' => 'Mailer']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        SetupState::markConfigured();
        \Spatie\Permission\Models\Role::findOrCreate('user', 'web');
        // Emails go "after the page answers": in a test, at once.
        app(\Illuminate\Contracts\Bus\Dispatcher::class)->withoutDispatchingAfterResponses();
    }

    /** @return array<int, string> subjects of the emails sent so far */
    private function sentSubjects(): array
    {
        return array_map(fn ($m) => $m->getOriginalMessage()->getSubject(), iterator_to_array(app('mailer')->getSymfonyTransport()->messages()));
    }

    private function assertSent(string $subjectEnd): void
    {
        $this->assertNotEmpty(array_filter($this->sentSubjects(), fn ($s) => str_ends_with($s, $subjectEnd)), "No email ending \"{$subjectEnd}\" in: ".implode(' | ', $this->sentSubjects()));
    }

    private function codeFor(string $email, string $code = '482913'): string
    {
        $this->postJson(self::API.'/code/request', ['identifier' => $email])->assertOk();
        OtpAttempt::query()->where('identifier_value', $email)->where('status', 'active')->update(['code_hash' => Hash::make($code)]);

        return $code;
    }

    private function pending(): User
    {
        $user = $this->makeUser('user', ['name' => 'Asha Roy', 'email' => 'asha@example.test']);
        AccountDeletion::request($user);

        return $user->fresh();
    }

    public function test_asking_starts_the_countdown_signs_out_everywhere_and_emails_the_date(): void
    {
        $user = $this->makeUser('user', ['email' => 'leaving@example.test']);
        $token = $user->createToken('app:x#Phone', ['app'])->plainTextToken;

        $deleteAfter = AccountDeletion::request($user);

        $this->assertTrue(AccountDeletion::isPending($user->fresh()));
        $this->assertSame(now()->addDays(30)->toDateString(), $deleteAfter->toDateString());
        $this->assertSame(0, $user->tokens()->count());
        $this->withToken($token)->getJson(self::API.'/me')->assertUnauthorized();
        $this->assertSent('account is scheduled for deletion');

        // Asking again keeps the first date and sends no second email.
        $this->travel(3)->days();
        $this->assertSame($deleteAfter->toDateString(), AccountDeletion::request($user->fresh())->toDateString());
        $this->assertCount(1, $this->sentSubjects());
    }

    public function test_the_website_shows_only_keep_my_account_until_they_choose(): void
    {
        $this->seed(UserManagementSeeder::class);
        $user = $this->pending();
        $this->actingAs($user);

        $this->get('/settings')->assertRedirect(route('account.keep'));
        $this->getJson('/settings')->assertStatus(423)->assertJsonPath('redirect_url', route('account.keep'));
        $this->get('/account/keep')->assertOk()
            ->assertSee('Your account is scheduled for deletion')
            ->assertSee('id="account-keep"', false)
            ->assertSee('id="logout-form"', false);

        // Only with the Terms box ticked.
        $this->postJson('/account/keep', [])->assertStatus(422)->assertJsonValidationErrors('accept_terms');
        $this->postJson('/account/keep', ['accept_terms' => '1'])->assertOk()
            ->assertJsonPath('cancelled', true)
            ->assertJsonPath('message', 'Welcome back. Your account deletion has been cancelled.');

        $this->assertFalse(AccountDeletion::isPending($user->fresh()));
        $this->get('/settings')->assertOk();
        $this->assertSent('account deletion is cancelled');
    }

    public function test_an_app_with_the_gate_keeps_the_wait_and_an_older_app_cancels_it(): void
    {
        $user = $this->pending();

        // The app shows "Keep my account": signing in doesn't stop it, they are told by email.
        $this->postJson(self::API.'/code/verify', ['identifier' => 'asha@example.test', 'code' => $this->codeFor('asha@example.test'), 'device_name' => 'Pixel', 'deletion_gate' => true])
            ->assertOk()
            ->assertJsonPath('response_schema.data.deletion_cancelled', false)
            ->assertJsonPath('response_schema.data.user.deletion_pending', true)
            ->assertJsonPath('response_schema.data.user.delete_after', fn ($at) => str_starts_with($at, now()->addDays(30)->toDateString()));
        $this->assertTrue(AccountDeletion::isPending($user->fresh()));
        $this->assertSent('account is still scheduled for deletion');

        // An app without that screen: signing in stops it, so nothing is deleted behind its back.
        $this->app['auth']->forgetGuards();
        $this->postJson(self::API.'/code/verify', ['identifier' => 'asha@example.test', 'code' => $this->codeFor('asha@example.test'), 'device_name' => 'Old phone'])
            ->assertOk()
            ->assertJsonPath('response_schema.data.deletion_cancelled', true)
            ->assertJsonPath('response_schema.data.user.deletion_pending', false)
            ->assertJsonPath('response_schema.data.user.delete_after', null);
        $this->assertFalse(AccountDeletion::isPending($user->fresh()));
    }

    public function test_keep_my_account_in_the_app_needs_the_terms_box(): void
    {
        $user = $this->pending();
        $token = $user->createToken('app:x#Phone', ['app'])->plainTextToken;

        $this->withToken($token)->postJson(self::API.'/me/cancel-deletion', [])->assertStatus(422)
            ->assertJsonValidationErrors('accept_terms', 'response_schema.errors');
        $this->withToken($token)->postJson(self::API.'/me/cancel-deletion', ['accept_terms' => true])->assertOk()
            ->assertJsonPath('response_schema.data.cancelled', true)
            ->assertJsonPath('response_schema.data.user.deletion_pending', false);
        // Nothing waiting: fine too.
        $this->withToken($token)->postJson(self::API.'/me/cancel-deletion', ['accept_terms' => true])->assertOk()
            ->assertJsonPath('response_schema.data.cancelled', false);
    }

    public function test_something_unsettled_holds_the_deletion_up(): void
    {
        $user = $this->makeUser('user');
        $token = $user->createToken('app:x#Phone', ['app'])->plainTextToken;
        AccountLifecycle::blocker('test-shop', fn (int $id) => $id === (int) $user->id ? ['Your payment for order T-1 is being checked.'] : []);

        try {
            $this->withToken($token)->getJson(self::API.'/me/deletion')->assertOk()
                ->assertJsonPath('response_schema.data.can_delete', false)
                ->assertJsonPath('response_schema.data.days', 30)
                ->assertJsonPath('response_schema.data.blockers.0', 'Your payment for order T-1 is being checked.');
            $this->withToken($token)->deleteJson(self::API.'/me', ['accept_terms' => true])->assertStatus(422)
                ->assertJsonValidationErrors('account', 'response_schema.errors');
            $this->assertNull($user->fresh()->deletion_requested_at);

            // Settings shows what to settle instead of the form.
            $this->actingAs($user);
            $this->get('/settings?tab=delete')->assertOk()
                ->assertSee('Finish or cancel these first:')
                ->assertSee('Your payment for order T-1 is being checked.')
                ->assertDontSee('id="user-delete-account"', false);
        } finally {
            AccountLifecycle::blocker('test-shop', fn () => []);
        }
    }

    public function test_when_the_wait_is_over_the_account_becomes_deleted_user_and_the_rest_stays(): void
    {
        $erased = [];
        AccountLifecycle::eraser('test-records', function (int $id) use (&$erased) {
            $erased[] = $id;
        });
        $user = $this->pending();
        $user->setMeta('google_id', '1234567890');
        $user->createToken('app:x#Phone', ['app']);
        $keeps = $this->makeUser('user', ['email' => 'stays@example.test']);

        // Not yet.
        $this->travel(29)->days();
        $this->artisan('user-management:delete-accounts')->assertSuccessful();
        $this->assertSame('asha@example.test', $user->fresh()->email);

        $this->travel(2)->days();
        $this->artisan('user-management:delete-accounts', ['--dry-run' => true])->expectsOutputToContain('Would delete 1 account')->assertSuccessful();
        $this->assertSame('asha@example.test', $user->fresh()->email);
        $this->artisan('user-management:delete-accounts')->expectsOutputToContain('Deleted 1 account')->assertSuccessful();

        $gone = $user->fresh();
        $this->assertNotNull($gone, 'the row stays, so nothing points to a missing user');
        $this->assertSame('Deleted user', $gone->name);
        $this->assertNull($gone->email);
        $this->assertSame(AccountDeletion::STATUS_DELETED, $gone->status);
        $this->assertFalse(AccountDeletion::isPending($gone));
        $this->assertSame(0, $gone->tokens()->count());
        $this->assertSame(0, $gone->roles()->count());
        $this->assertSame(['account_deleted_at'], UserMeta::query()->where('ref_parent', $gone->id)->pluck('meta_key')->all());
        $this->assertSame([(int) $gone->id], $erased);
        $this->assertSent('account has been deleted');

        // Others are untouched; the address is free for a new account.
        $this->assertSame('stays@example.test', $keeps->fresh()->email);
        $this->postJson(self::API.'/code/request', ['identifier' => 'asha@example.test'])->assertOk()->assertJsonPath('response_schema.data.status', 'new');

        AccountLifecycle::eraser('test-records', fn () => null);
    }

    public function test_one_account_that_fails_does_not_stop_the_others_and_a_kept_account_is_left_alone(): void
    {
        $first = $this->pending();
        $second = $this->makeUser('user', ['name' => 'Bina Das', 'email' => 'bina@example.test']);
        AccountDeletion::request($second);
        AccountLifecycle::eraser('test-records', function (int $id) use ($first) {
            if ($id === (int) $first->id) {
                throw new \RuntimeException('a module could not erase');
            }
        });

        try {
            $this->travel(31)->days();
            // The first fails (lower id, tried first): the second is still deleted, and it shows.
            $this->artisan('user-management:delete-accounts')
                ->expectsOutputToContain("User {$first->id} could not be deleted: a module could not erase")
                ->expectsOutputToContain('Deleted 1 account')
                ->assertFailed();
            $this->assertSame('asha@example.test', $first->fresh()->email, 'rolled back, tried again next run');
            $this->assertSame(AccountDeletion::STATUS_DELETED, $second->fresh()->status);

            // Kept meanwhile (the job had already read the list): left alone.
            $stale = $first->fresh();
            AccountLifecycle::eraser('test-records', fn () => null);
            AccountDeletion::cancel($stale);
            $this->assertFalse(AccountDeletion::erase($stale, true));
            $this->assertSame('asha@example.test', $first->fresh()->email);
        } finally {
            AccountLifecycle::eraser('test-records', fn () => null);
        }
    }

    public function test_the_public_page_says_how_and_leads_signed_in_people_to_settings(): void
    {
        $this->get('/delete-account')->assertOk()->assertSee('Delete your account')->assertSee('After 30 days');

        $this->actingAs($this->makeUser('user'));
        $this->get('/delete-account')->assertRedirect(route('settings', ['tab' => 'delete']));
    }
}
