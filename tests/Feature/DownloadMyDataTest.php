<?php

namespace Iquesters\UserManagement\Tests\Feature;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Models\Activity;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\UserManagement\Contracts\WhatsAppOtpSender;
use Iquesters\UserManagement\Database\Seeders\UserManagementSeeder;
use Iquesters\UserManagement\Models\OtpAttempt;
use Iquesters\UserManagement\Support\DataDownload;
use Iquesters\UserManagement\Support\SetupState;
use Iquesters\UserManagement\Tests\Fixtures\User;
use Iquesters\UserManagement\Tests\TestCase;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

/** Settings → Your data & account → Download my data: a code first, then the signed-in person's own data only. */
class DownloadMyDataTest extends TestCase
{
    private const AUTH = '/api/user-management/v1/auth';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('mail.default', 'array');
        $app['config']->set('mail.from', ['address' => 'noreply@example.test', 'name' => 'Mailer']);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(UserManagementSeeder::class);
        SetupState::markConfigured();
        app(Dispatcher::class)->withoutDispatchingAfterResponses();
    }

    private function asha(array $attributes = []): User
    {
        return $this->makeUser('user', $attributes + ['name' => 'Asha Roy', 'email' => 'asha@example.test']);
    }

    /** The app of this person. */
    private function api(User $user, string $path, array $body = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('app:x#Phone', ['app'])->plainTextToken)->postJson(self::AUTH.$path, $body);
    }

    /** The code in the last email. */
    private function emailedCode(): string
    {
        $messages = iterator_to_array(app('mailer')->getSymfonyTransport()->messages());

        return strtok((string) end($messages)->getOriginalMessage()->getSubject(), ' ');
    }

    private function codeFor(User $user): string
    {
        $this->api($user, '/me/data/code')->assertOk();

        return $this->emailedCode();
    }

    private function downloads(): int
    {
        return Activity::query()->where('action', 'user-management.data_downloaded')->count();
    }

    private function assertRefused(TestResponse $answer): void
    {
        $answer->assertStatus(422)->assertJsonValidationErrors('code', 'response_schema.errors')->assertJsonPath('response_schema.data', null);
    }

    public function test_the_right_code_gives_only_their_own_data_whatever_the_request_says(): void
    {
        $me = $this->asha();
        $other = $this->makeUser('user', ['name' => 'Bina Das', 'email' => 'bina@example.test']);
        $me->setMeta('timezone', 'Asia/Kolkata');
        $theirs = ['id' => $other->id, 'uid' => $other->uid, 'user_id' => $other->id, 'email' => $other->email, 'identifier' => $other->email];

        $this->api($me, '/me/data/code', $theirs)->assertOk()
            ->assertJsonPath('response_schema.data.delivery_channel', 'email')
            ->assertJsonMissing(['masked_identifier' => null]);
        $email = app('mailer')->getSymfonyTransport()->messages()[0]->getOriginalMessage();
        $this->assertCount(1, app('mailer')->getSymfonyTransport()->messages());
        $this->assertSame('asha@example.test', $email->getTo()[0]->getAddress(), 'their own address, not the one in the request');
        $this->assertStringContainsString('is your code to download your', $email->getSubject());
        $this->assertStringContainsString("Didn't ask for this?", $email->getHtmlBody());

        $answer = $this->api($me, '/me/data', $theirs + ['code' => $this->emailedCode()])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('response_schema.data.file_name', 'my-data-'.now()->format('Y-m-d').'.json')
            ->assertJsonPath('response_schema.data.file.person', $me->uid);

        $this->assertStringContainsString('no-store', (string) $answer->headers->get('Cache-Control'));
        $data = $answer->json('response_schema.data.file.data');
        $this->assertCount(1, $data['Users']);
        $this->assertSame(['Asha Roy', 'asha@example.test', 'Asia/Kolkata'], [$data['Users'][0]['Name'], $data['Users'][0]['Email'], $data['Users'][0]['Timezone']]);
        $this->assertCount(1, $data['User terms agreements']);
        foreach ([$other->name, $other->email, $other->uid, $me->password] as $not) {
            $this->assertStringNotContainsString((string) $not, $answer->getContent());
        }
    }

    public function test_no_code_a_wrong_one_and_a_used_one_give_nothing(): void
    {
        $me = $this->asha();

        $this->assertRefused($this->api($me, '/me/data'));
        $this->assertRefused($this->api($me, '/me/data', ['code' => '000000'])); // none was sent
        $code = $this->codeFor($me);
        $this->assertRefused($this->api($me, '/me/data', ['code' => '000000']));
        $this->assertSame(0, $this->downloads());

        $this->api($me, '/me/data', ['code' => $code])->assertOk();
        $this->assertRefused($this->api($me, '/me/data', ['code' => $code]));
        $this->assertSame(1, $this->downloads());
    }

    public function test_an_expired_code_gives_nothing(): void
    {
        $me = $this->asha();
        $code = $this->codeFor($me);
        $this->travel(2)->hours();

        $this->assertRefused($this->api($me, '/me/data', ['code' => $code]));
    }

    public function test_another_persons_code_does_not_work(): void
    {
        $me = $this->asha();
        $other = $this->makeUser('user', ['name' => 'Bina Das', 'email' => 'bina@example.test']);
        $theirs = $this->codeFor($other);
        $this->codeFor($me);
        // Never the same by chance.
        OtpAttempt::query()->where('identifier_value', 'asha@example.test')->update(['code_hash' => Hash::make('111111')]);

        $this->assertRefused($this->api($me, '/me/data', ['code' => $theirs === '111111' ? '222222' : $theirs]));

        // Nor one made for someone else at the address they have now.
        $me->forceFill(['email' => null])->save();
        $other->forceFill(['email' => 'asha@example.test'])->save();
        $this->assertRefused($this->api($other, '/me/data', ['code' => '111111']));
        $this->assertSame(0, $this->downloads());
    }

    public function test_a_code_for_signing_in_does_not_download_and_the_other_way_round(): void
    {
        $me = $this->asha();
        $this->postJson(self::AUTH.'/code/request', ['identifier' => 'asha@example.test'])->assertOk();
        $signIn = $this->emailedCode();
        $this->assertRefused($this->api($me, '/me/data', ['code' => $signIn]));

        // Asked for at once: a code of its own is sent (the sign-in one's cooldown doesn't hold it up).
        $download = $this->codeFor($me);
        $this->assertCount(2, app('mailer')->getSymfonyTransport()->messages());
        if ($download !== $signIn) {
            $this->assertRefused($this->api($me, '/me/data', ['code' => $signIn]));
            $this->app['auth']->forgetGuards();
            $this->withoutToken()->postJson(self::AUTH.'/code/verify', ['identifier' => 'asha@example.test', 'code' => $download, 'device_name' => 'Phone', 'accept_terms' => true])->assertStatus(422);
        }
        // Both still work for what they are for.
        $this->withoutToken()->postJson(self::AUTH.'/code/verify', ['identifier' => 'asha@example.test', 'code' => $signIn, 'device_name' => 'Phone', 'accept_terms' => true])->assertOk();
        $this->api($me, '/me/data', ['code' => $download])->assertOk();
    }

    public function test_a_code_to_confirm_a_new_email_or_mobile_does_not_download(): void
    {
        $me = $this->asha();
        $this->api($me, '/me/contact/code', ['identifier' => 'new@example.test'])->assertOk()->assertJsonPath('response_schema.data.confirm_current', true);

        $this->assertRefused($this->api($me, '/me/data', ['code' => $this->emailedCode()]));
    }

    public function test_without_a_confirmed_email_it_goes_to_the_confirmed_mobile_and_with_neither_it_says_so(): void
    {
        $sender = new class implements WhatsAppOtpSender
        {
            public array $sent = [];

            public function sendOtp(string $phone, string $otp, array $context = []): array
            {
                $this->sent[] = [$phone, $otp];

                return ['provider_message_id' => 'x', 'delivery_status' => 'sent'];
            }
        };
        $this->app->instance(WhatsAppOtpSender::class, $sender);
        $conf = ConfProvider::from(Module::USER_MGMT);
        $conf->whatsapp_login->enabled = true;

        $me = $this->asha(['email_verified_at' => null, 'phone' => '+919800000001', 'phone_verified_at' => now()]);
        $this->api($me, '/me/data/code')->assertOk()->assertJsonPath('response_schema.data.delivery_channel', 'whatsapp');
        $this->assertSame('919800000001', ltrim($sender->sent[0][0], '+'));
        $this->api($me, '/me/data', ['code' => $sender->sent[0][1]])->assertOk();

        $nobody = $this->makeUser('user', ['email_verified_at' => null]);
        $this->api($nobody, '/me/data/code')->assertStatus(422)->assertJsonPath('message', DataDownload::NO_CONTACT);
        $this->assertRefused($this->api($nobody, '/me/data', ['code' => '123456']));
        $this->assertCount(0, app('mailer')->getSymfonyTransport()->messages());
    }

    public function test_a_visitor_gets_nothing(): void
    {
        $this->postJson(self::AUTH.'/me/data/code')->assertUnauthorized();
        $this->postJson(self::AUTH.'/me/data', ['code' => '123456'])->assertUnauthorized();
        $this->assertSame([0, 0], [$this->downloads(), OtpAttempt::query()->count()]);
    }

    public function test_the_activity_log_says_it_was_downloaded_and_no_log_has_the_code(): void
    {
        $lines = '';
        Event::listen(MessageLogged::class, function ($line) use (&$lines) {
            $lines .= $line->message.json_encode($line->context)."\n";
        });
        $me = $this->asha();
        $code = $this->codeFor($me);
        $this->api($me, '/me/data', ['code' => $code])->assertOk();

        $this->assertNotSame('', $lines);
        $this->assertDoesNotMatchRegularExpression('/(?<!\d)'.$code.'(?!\d)/', $lines);
        $this->assertStringNotContainsString('asha@example.test', $lines);
        $this->assertDatabaseHas('activities', [
            'action' => 'user-management.data_downloaded', 'user_id' => $me->id, 'created_by' => $me->id,
            'record_type' => 'users', 'record_uid' => $me->uid, 'source' => 'app',
        ]);
        $entry = Activity::query()->where('action', 'user-management.data_downloaded')->sole();
        $this->assertSame([], DB::table('activity_metas')->where('ref_parent', $entry->id)->whereNotIn('meta_key', ['ip', 'device'])->pluck('meta_key')->all());
    }

    public function test_three_files_an_hour_and_a_wrong_code_does_not_count(): void
    {
        $me = $this->asha();
        foreach (range(1, 3) as $ignored) {
            $code = $this->codeFor($me);
            $this->assertRefused($this->api($me, '/me/data', ['code' => '000000']));
            $this->api($me, '/me/data', ['code' => $code])->assertOk();
        }
        // The fourth: no code is even sent.
        $this->api($me, '/me/data/code')->assertStatus(429)->assertJsonPath('message', DataDownload::LIMITED);
        $this->api($me, '/me/data', ['code' => '123456'])->assertStatus(429);
        // Another person's own counter.
        $this->codeFor($this->makeUser('user', ['email' => 'bina@example.test']));

        $this->travel(61)->minutes();
        $this->api($me, '/me/data', ['code' => $this->codeFor($me)])->assertOk();
    }

    public function test_settings_has_both_parts_under_one_name_and_the_page_uses_its_session(): void
    {
        // Signed in by the session itself, not actingAs(): the API has to read it.
        $this->withSession([Auth::guard('web')->getName() => $this->asha()->getKey()]);

        // The older address of Delete account.
        $this->get('/settings?tab=delete')->assertOk()
            ->assertSeeInOrder(['id="settings-delete-tab"', 'Your data &amp; account', 'id="download-data"', 'id="account-data-code"', 'id="delete-account"', 'id="user-delete-account"'], false)
            ->assertSee('data-code-url="'.route('api.user-management.v1.auth.me.data.code').'"', false);
        $this->assertDatabaseHas('form_schemas', ['slug' => 'account-data-code']);

        // As the page's own script asks: from this site, with the session, no token.
        foreach (['data', 'data.code'] as $name) {
            $this->assertContains(EnsureFrontendRequestsAreStateful::class, Route::getRoutes()->getByName("api.user-management.v1.auth.me.{$name}")->gatherMiddleware());
        }
        $page = ['Referer' => config('app.url').'/settings'];
        $this->postJson(self::AUTH.'/me/data/code', [], $page)->assertOk();
        $this->postJson(self::AUTH.'/me/data', ['code' => $this->emailedCode()], $page)->assertOk()
            ->assertJsonPath('response_schema.data.file.data.Users.0.Name', 'Asha Roy');
    }
}
