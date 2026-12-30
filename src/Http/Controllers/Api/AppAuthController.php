<?php

namespace Iquesters\UserManagement\Http\Controllers\Api;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Rules\MobileNumber;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\LocalTime;
use Iquesters\Foundation\Support\PersonName;
use Iquesters\Foundation\Support\Phone;
use Iquesters\Foundation\System\Http\ApiResponse;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\UserManagement\Helpers\LoginHelper;
use Iquesters\UserManagement\Rules\RecaptchaRule;
use Iquesters\UserManagement\Services\OtpService;
use Iquesters\UserManagement\Services\SignIn\SignInOutcome;
use Iquesters\UserManagement\Services\SignIn\SignInService;
use Iquesters\UserManagement\Support\AccountDeletion;
use Iquesters\UserManagement\Support\AccountMerge;
use Iquesters\UserManagement\Support\AccountPhone;
use Iquesters\UserManagement\Support\DataDownload;
use Iquesters\UserManagement\Support\GoogleAccounts;
use Iquesters\UserManagement\Support\HourlyLimit;
use Iquesters\UserManagement\Support\NameConfirmation;
use Iquesters\UserManagement\Support\SavedGender;
use Iquesters\UserManagement\Support\Terms;
use Iquesters\UserManagement\Support\TimePreferences;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Sign-in for the website AND the apps: /api/user-management/v1/auth/… (routes/api.v1.php).
 *
 * Every sign-in rule lives in Services\SignIn\SignInService; this controller only checks
 * the input and hands out the way of staying signed in:
 *   - the website's own pages (a browser request from this site: Sanctum's stateful
 *     middleware gave it a session) → a session, and redirect_url (where to go next);
 *   - apps → a Sanctum token for that device, kept (e.g. in expo-secure-store) and sent
 *     as "Authorization: Bearer …".
 *
 *   0. POST auth/identify     {identifier}                       → new or existing, how they can sign in (no code sent)
 *   1. POST auth/code/request {identifier, resend?}               → a code by email or WhatsApp
 *   2. POST auth/code/verify  {identifier, code, accept_terms?, name?, fields?, device_name (apps), deletion_gate?}
 *                                                                 → apps {token, user} · website {redirect_url, user}
 *      or  POST auth/google   {id_token, device_name (apps), …}  → the same
 *   then GET/PATCH auth/me · POST auth/logout · GET/DELETE auth/devices
 *   Download my data: POST auth/me/data/code · POST auth/me/data {code} (Settings on the website, the apps and this site)
 *   deleting the account: GET auth/me/deletion · DELETE auth/me {accept_terms} · POST auth/me/cancel-deletion {accept_terms}
 *     (user.deletion_pending + user.delete_after: the app shows only "Keep my account" until they choose)
 *
 * Answers in foundation's standard envelope (ApiResponse): the data under
 * response_schema.data, a refusal's fields under response_schema.errors.
 *
 * One token per device: signing in again on the same device_id replaces its old token.
 * App store review: settings app_review_identifier + app_review_code sign in without a
 * real code (off when empty).
 *
 * reCAPTCHA (setting recaptcha.enabled): the website's identify step sends a token (action
 * unified_identify) and must pass it; the website may then ask for a code only for the
 * email or mobile that step checked (kept in the session). Apps have no reCAPTCHA: their
 * identify and code requests have hourly limits per network and, for WhatsApp codes (paid
 * per message), all together; every email or mobile is sent so many codes an hour from
 * anywhere (settings codes_per_address_hourly, app_sign_in_per_ip_hourly,
 * app_whatsapp_codes_hourly), besides the per-minute limits and each address's cooldown.
 */
class AppAuthController extends Controller
{
    use Loggable;

    /** Session key: the email or mobile the website's identify step checked. */
    private const IDENTIFIED = 'auth_identified';

    /** @var array<int, string> the limits the code being sent counts towards (codeLimits(), countCode()) */
    private array $codeKeys = [];

    public function __construct(private SignInService $signIn) {}

    /**
     * How people can sign in here, for the sign-in screens of the apps and the public website:
     * whether Google is on and its web client ID (public: Google shows it in every page that
     * uses it). The apps read it instead of keeping their own copy, so turning Google on or
     * changing the client is a settings change only. phone_codes: whether a code can go to a
     * mobile (WhatsApp sign-in on): off, a form's mobile box offers no Verify. deletion_days:
     * how long a deleted account waits (account_deletion_days), for the pages that say so.
     */
    public function options(): JsonResponse
    {
        $provider = GoogleAccounts::provider();
        $clientId = $provider && ($provider->enabled ?? false) ? trim((string) ($provider->client_id ?? '')) : '';

        return ApiResponse::success([
            'google' => ['enabled' => $clientId !== '', 'client_id' => $clientId !== '' ? $clientId : null],
            'phone_codes' => (bool) (ConfProvider::from(Module::USER_MGMT)->whatsapp_login->enabled ?? false),
            'deletion_days' => AccountDeletion::days(),
        ]);
    }

    /**
     * Step 0 (the website's first step): who is this, without sending anything yet: a new or
     * an existing account, what a new account is asked, and whether a password works too
     * (only for an account typed in by its email: a mobile number never reveals the email).
     */
    public function identify(Request $request): JsonResponse
    {
        $request->validate(['identifier' => ['required', 'string', 'max:255'], 'country_dial_code' => ['nullable', 'string', 'max:6']]);
        $website = $this->fromWebsite($request);
        if ($website && $this->recaptchaOn()) {
            $request->validate(
                ['recaptcha_token' => ['required', 'string', new RecaptchaRule('unified_identify', 0.5)]],
                ['recaptcha_token.required' => 'Security verification failed. Please reload the page and try again.']
            );
        }
        // The network limit, unless reCAPTCHA checked the request (the website, with it on).
        if (! ($website && $this->recaptchaOn()) && ($refused = $this->appNetworkLimit($request))) {
            return $refused;
        }
        $resolved = $this->resolve($request);
        if ($website) {
            $request->session()->put(self::IDENTIFIED, $resolved['normalized_identifier']);
        }
        $user = $resolved['user'];
        $passwordEmail = $user && $resolved['identifier_type'] === 'email' && ! empty($user->password) ? $user->email : null;

        return ApiResponse::success($this->describe($resolved) + [
            'normalized_identifier' => $resolved['normalized_identifier'],
            'available_login_methods' => $passwordEmail ? ['otp', 'password'] : ['otp'],
            'password_login_email' => $passwordEmail,
        ]);
    }

    /** Step 1: send a code. Says whether it is a new account, and what a new account is asked. */
    public function requestCode(Request $request): JsonResponse
    {
        $request->validate([
            'identifier' => ['required', 'string', 'max:255'],
            'country_dial_code' => ['nullable', 'string', 'max:6'],
            'resend' => ['nullable', 'boolean'],
        ]);
        $resolved = $this->resolve($request);
        // The website: only for the email or mobile its identify step checked (reCAPTCHA).
        if ($this->fromWebsite($request) && $this->recaptchaOn()
            && $request->session()->get(self::IDENTIFIED) !== $resolved['normalized_identifier']) {
            $message = 'Please start again with your email or mobile number.';

            return ApiResponse::validationError(['identifier' => [$message]], $message);
        }
        $status = $resolved['user'] ? 'existing' : 'new';
        $base = $this->describe($resolved);

        if ($this->signIn->isReviewLogin($resolved['normalized_identifier'])) {
            return ApiResponse::success($base + ['cooldown_seconds' => 0], 'Enter the review code.');
        }
        if ($refused = $this->codeLimits($request, $resolved)) {
            return $refused;
        }

        $sent = $this->signIn->sendCode(
            $resolved['identifier_type'], $resolved['normalized_identifier'], $resolved['delivery_channel'],
            $status === 'existing', $request->ip(), $request->userAgent(), $request->boolean('resend')
        );
        // Not one held back (the last code's cooldown, a send limit).
        if (! empty($sent['sent'])) {
            $this->countCode();
        }

        return $sent['success']
            ? ApiResponse::success($base + ['cooldown_seconds' => (int) ($sent['cooldown_seconds'] ?? 0)], (string) $sent['message'])
            : ApiResponse::validationError(['identifier' => [(string) $sent['message']]], (string) $sent['message']);
    }

    /** Step 2: check the code; the account is made on first sign-in. Returns the device's token. */
    public function verifyCode(Request $request): JsonResponse
    {
        $this->refuseBrowserOutsideStatefulList($request);
        $request->validate([
            'identifier' => ['required', 'string', 'max:255'],
            'country_dial_code' => ['nullable', 'string', 'max:6'],
            'code' => ['required', 'string', 'max:12'],
            'device_name' => [Rule::requiredIf(! $this->fromWebsite($request)), 'nullable', 'string', 'max:100'],
            'device_id' => ['nullable', 'string', 'max:100'],
            'name' => ['nullable', 'string', 'max:255'],
            'accept_terms' => ['nullable', 'boolean'],
            'deletion_gate' => ['nullable', 'boolean'],
            'fields' => ['nullable', 'array'],
            'meta' => ['nullable', 'array'],
        ]);
        $resolved = $this->resolve($request);
        $type = $resolved['identifier_type'];
        $identifier = $resolved['normalized_identifier'];
        $channel = $resolved['delivery_channel'];
        $code = $request->string('code')->toString();
        $accepted = $request->boolean('accept_terms');
        $review = $this->signIn->isReviewLogin($identifier);

        if ($review) {
            if ($this->signIn->reviewCodeLocked()) {
                return $this->refused('Too many wrong codes. Try again in an hour.', 'code');
            }
            if (! $this->signIn->isReviewCode($code)) {
                $this->signIn->recordReviewCodeMiss();

                return $this->refused('That code is not right.', 'code');
            }
        }

        if ($resolved['user']) {
            if ($review) {
                $this->signIn->recordTermsIfAgreed($resolved['user'], $accepted);
                $outcome = SignInOutcome::signedIn($resolved['user']);
            } else {
                $outcome = $this->signIn->signInWithCode($type, $identifier, $channel, $code, $request->ip(), $accepted);
            }
        } else {
            $outcome = $this->signIn->signUpWithCode(
                $type, $identifier, $channel, $code, $request->ip(),
                $request->input('name'), $this->signUpFieldValues($request), $accepted, skipCode: $review
            );
        }

        return $this->answer($request, $outcome, 'code');
    }

    /** Google: the ID token from Google sign-in in the app. The account is made on first sign-in. */
    public function google(Request $request): JsonResponse
    {
        $request->validate([
            'id_token' => ['required', 'string', 'max:4096'],
            'device_name' => [Rule::requiredIf(! $this->fromWebsite($request)), 'nullable', 'string', 'max:100'],
            'device_id' => ['nullable', 'string', 'max:100'],
            'accept_terms' => ['nullable', 'boolean'],
            'deletion_gate' => ['nullable', 'boolean'],
        ]);
        if (! $this->signIn->googleAvailable()) {
            return ApiResponse::error('Google sign-in is not available.', 404);
        }

        return $this->answer(
            $request,
            $this->signIn->signInWithGoogle($request->string('id_token')->toString(), $request->boolean('accept_terms')),
            'google'
        );
    }

    /** The signed-in person. */
    public function me(Request $request): JsonResponse
    {
        return ApiResponse::success(['user' => $this->userData($request->user())]);
    }

    /**
     * Settings in the app: the website's Settings form (form schema "user-profile"), the parts
     * an app shows (name, mobile, gender, date and time), with their values.
     */
    public function settings(Request $request): JsonResponse
    {
        $user = $request->user();
        $schema = json_decode((string) DB::table('form_schemas')->where('slug', 'user-profile')->value('schema'), true) ?: [];
        $keep = ['name', 'email', 'phone_code', 'phone', 'gender', 'section_time', 'timezone', 'date_format', 'clock'];
        $fields = array_values(array_filter($schema['fields'] ?? [], fn ($f) => in_array($f['id'] ?? null, $keep, true)));
        [$code, $number] = Phone::split($user->phone);

        return ApiResponse::success([
            'form' => ['fields' => $fields, 'submit_label' => 'Save'],
            'values' => [
                'name' => $user->name,
                'email' => $user->email,
                'phone_code' => $code,
                'phone' => $number,
                'gender' => SavedGender::of($user) ?? SavedGender::NONE,
                'timezone' => $user->getMeta(TimePreferences::TIMEZONE) ?? '',
                'date_format' => $user->getMeta(TimePreferences::DATE_FORMAT) ?? '',
                'clock' => $user->getMeta(TimePreferences::CLOCK) ?? '',
            ],
        ], 'Settings.');
    }

    /**
     * Save the person's own name (e.g. the "What should we call you?" step after a first
     * sign-in with a code), and from Settings their mobile, gender and how dates and times are shown.
     * Like the website's Settings: the name and mobile are theirs now, so forms prefill them.
     */
    public function updateMe(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:255'],
            'timezone' => ['nullable', 'string', 'timezone:all'],
            'date_format' => ['nullable', Rule::in(array_keys(LocalTime::DATE_FORMATS))],
            'clock' => ['nullable', Rule::in(['12', '24'])],
            'phone_code' => ['nullable', Rule::in(Phone::codes())],
            'phone' => ['nullable', 'string', 'max:25', new MobileNumber('phone_code')],
            'gender' => ['nullable', Rule::in(array_keys(SavedGender::choices()))],
        ], ['name.required' => 'Please enter your name.']);
        if ($validator->fails()) {
            return ApiResponse::validationError($validator->errors()->toArray(), $validator->errors()->first());
        }
        $validated = $validator->validated();

        $user = $request->user();
        if ($request->has('phone')) {
            try {
                AccountPhone::save($user, $validated['phone_code'] ?? null, $validated['phone'] ?? null);
            } catch (ValidationException $e) {
                return ApiResponse::validationError($e->errors(), collect($e->errors())->flatten()->first());
            }
        }
        $user->update(['name' => trim((string) $validated['name'])]);
        NameConfirmation::confirm($user);
        if ($request->has('gender')) {
            SavedGender::save($user, $validated['gender'] ?? null);
        }
        // Only when sent (the name step sends the name alone).
        if ($request->hasAny(['timezone', 'date_format', 'clock'])) {
            TimePreferences::save($user, $validated);
        }

        return ApiResponse::success(['user' => $this->userData($user->fresh())], $request->has('phone') ? 'Settings saved.' : 'Name saved.');
    }

    /** Sign out of this device: an app's token is removed, a website's session ends (this browser only). */
    public function logout(Request $request): JsonResponse
    {
        if ($token = $this->ownToken($request)) {
            $token->delete();
        } elseif ($request->hasSession()) {
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return ApiResponse::success(null, 'Signed out.');
    }

    /** The app's token of this request; none with a session (Sanctum's TransientToken has no id). */
    private function ownToken(Request $request): ?PersonalAccessToken
    {
        $token = $request->user()->currentAccessToken();

        return $token instanceof PersonalAccessToken ? $token : null;
    }

    /** The devices signed in with the app. */
    public function devices(Request $request): JsonResponse
    {
        $current = $this->ownToken($request)?->getKey();
        $devices = $request->user()->tokens()
            ->where('name', 'like', 'app:%')
            ->orderByDesc('last_used_at')
            ->get()
            ->map(fn ($token) => [
                'id' => $token->id,
                'name' => self::deviceName($token->name),
                'last_used_at' => $token->last_used_at?->toIso8601String(),
                'signed_in_at' => $token->created_at?->toIso8601String(),
                'this_device' => $token->id === $current,
            ])->values();

        return ApiResponse::success(['devices' => $devices]);
    }

    /** Sign a device out (e.g. a lost phone). */
    public function forgetDevice(Request $request, int $id): JsonResponse
    {
        $deleted = $request->user()->tokens()->where('name', 'like', 'app:%')->whereKey($id)->delete();

        return $deleted
            ? ApiResponse::success(null, 'That device is signed out.')
            : ApiResponse::error('Device not found.', 404);
    }

    /**
     * Download my data, step 1: a code to the person's own confirmed email or mobile
     * (Support\DataDownload). Nothing in the request says whose data or where to send it.
     */
    public function dataCode(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($wait = DataDownload::wait($user)) {
            return ApiResponse::tooManyRequests(DataDownload::LIMITED, $wait);
        }
        $via = DataDownload::via($user);
        if (! $via) {
            return $this->refused(DataDownload::NO_CONTACT, 'contact');
        }
        $sent = DataDownload::sendCode($user, $via, $request->ip(), $request->userAgent());
        if (! $sent['success']) {
            return $this->refused((string) $sent['message'], 'contact');
        }

        return ApiResponse::success([
            'identifier_type' => $via['identifier_type'],
            'delivery_channel' => $via['delivery_channel'],
            'masked_identifier' => $via['masked_identifier'],
            'cooldown_seconds' => (int) ($sent['cooldown_seconds'] ?? 0),
        ], $via['delivery_channel'] === 'email' ? 'We emailed you a code.' : 'We sent you a code on WhatsApp.');
    }

    /**
     * Step 2: the code, and their data: `file` is what to save, under the name `file_name`. The
     * activity log says that it was downloaded, never what was in it.
     */
    public function data(Request $request): JsonResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:12']], ['code.required' => 'Enter the code.']);
        $user = $request->user();
        // Before the code is used up.
        if ($wait = DataDownload::wait($user)) {
            return ApiResponse::tooManyRequests(DataDownload::LIMITED, $wait);
        }
        $via = DataDownload::via($user);
        if (! $via) {
            return $this->refused(DataDownload::NO_CONTACT, 'code');
        }
        if ($refusal = DataDownload::refusal($user, $via, $request->string('code')->toString(), $request->ip())) {
            return $this->refused($refusal, 'code');
        }

        return ApiResponse::success(
            ['file_name' => 'my-data-'.now()->format('Y-m-d').'.json', 'file' => DataDownload::file($user)],
            'Your data is downloaded. The file is private, so keep it safe.'
        )->header('Cache-Control', 'no-store, private');
    }

    /**
     * Before showing "Delete your account?": how long it waits, and what has to be settled
     * first (a paid registration coming up, a payment being checked…; empty: it can go ahead).
     */
    public function deletion(Request $request): JsonResponse
    {
        $user = $request->user();
        $blockers = AccountDeletion::blockers($user);

        return ApiResponse::success([
            'days' => AccountDeletion::days(),
            'can_delete' => $blockers === [],
            'blockers' => $blockers,
            'deletion_pending' => AccountDeletion::isPending($user),
            'delete_after' => AccountDeletion::deleteAfter($user)?->toIso8601String(),
        ]);
    }

    /**
     * Delete my account (app stores require it in the app), like Wiimo: the box ticked
     * (accept_terms; older apps send confirm), then a countdown: signed out of every device
     * now, deleted for good after `days`; signing in and choosing Keep my account stops it.
     * Asking again keeps the first date.
     */
    public function destroy(Request $request): JsonResponse
    {
        if (! $request->boolean('accept_terms') && ! $request->boolean('confirm')) {
            return $this->refused('Please tick the box to confirm.', 'accept_terms');
        }
        $user = $request->user();

        if ($blockers = AccountDeletion::blockers($user)) {
            return ApiResponse::validationError(['account' => $blockers], 'Your account can\'t be deleted yet. Finish or cancel these first.');
        }

        $deleteAfter = AccountDeletion::request($user);
        static::logInfo('User asked to delete their account from the app', ['user_id' => $user->id]);
        $days = AccountDeletion::days();

        return ApiResponse::success(
            ['delete_after' => $deleteAfter->toIso8601String(), 'days' => $days],
            "Deletion scheduled. Sign in within {$days} days and choose Keep my account to cancel."
        );
    }

    /**
     * Add or change my email or mobile, step 1: a code to it (Support\AccountMerge). Whether it
     * belongs to another account is said only after the code (so no one can look people up).
     */
    public function contactCode(Request $request): JsonResponse
    {
        $request->validate(['identifier' => ['required', 'string', 'max:255'], 'country_dial_code' => ['nullable', 'string', 'max:6']]);
        $resolved = AccountMerge::resolve($request->string('identifier')->toString(), $request->input('country_dial_code'));
        if ($refusal = AccountMerge::cannotChange($request->user(), $resolved)) {
            return $this->refused($refusal, 'identifier');
        }
        // Replacing one the account has: the code goes first to a sign-in detail it keeps (confirm_current).
        $sent = AccountMerge::start($request->user(), $resolved, $request->ip(), $request->userAgent());
        if (! $sent['success']) {
            return $this->refused((string) $sent['message'], 'identifier');
        }

        return ApiResponse::success([
            'identifier_type' => $resolved['identifier_type'],
            'delivery_channel' => $sent['sent_to']['delivery_channel'],
            'masked_identifier' => $sent['sent_to']['masked_identifier'],
            'confirm_current' => $sent['recheck'],
            'cooldown_seconds' => (int) ($sent['cooldown_seconds'] ?? 0),
        ], $sent['recheck'] ? $sent['message'] : ($resolved['delivery_channel'] === 'email' ? 'We emailed you a code.' : 'We sent you a code on WhatsApp.'));
    }

    /**
     * Step 2: the code. status "saved" (it was free: now this account's), or "other_account":
     * another account has it; merge_token to merge them (null, with refusals, when they can't be).
     */
    public function contactVerify(Request $request): JsonResponse
    {
        $request->validate([
            'identifier' => ['required', 'string', 'max:255'],
            'country_dial_code' => ['nullable', 'string', 'max:6'],
            'code' => ['required', 'string', 'max:12'],
        ]);
        $user = $request->user();
        $resolved = AccountMerge::resolve($request->string('identifier')->toString(), $request->input('country_dial_code'));
        if ($refusal = AccountMerge::cannotChange($user, $resolved)) {
            return $this->refused($refusal, 'identifier');
        }
        $result = AccountMerge::verify($user, $resolved, $request->string('code')->toString(), $request->ip(), [
            'token_id' => $this->ownToken($request)?->getKey(),
            'session_id' => $request->hasSession() ? $request->session()->getId() : null,
        ]);
        if ($result['status'] === 'refused') {
            return $this->refused($result['message'], 'code');
        }
        // The check that it's them passed; now the code sent to the new one. Apps before 0.6.4
        // (no two_step) show it under the code box, where the new code is typed next.
        if ($result['status'] === 'code_sent') {
            if (! $request->boolean('two_step')) {
                return $this->refused($result['message'], 'code');
            }

            return ApiResponse::success([
                'status' => 'code_sent',
                'delivery_channel' => $result['delivery_channel'],
                'masked_identifier' => $result['masked_identifier'],
                'cooldown_seconds' => $result['cooldown_seconds'],
            ], $result['message']);
        }

        return ApiResponse::success([
            'status' => $result['status'],
            'other' => $result['other'] ?? null,
            'merge_token' => $result['merge_token'] ?? null,
            'can_merge' => ! empty($result['merge_token']),
            'refusals' => $result['refusals'] ?? [],
            'user' => $this->userData($user->fresh()),
        ], $result['message']);
    }

    /** Step 3: merge the other account into this one (the box ticked: accept_terms). */
    public function merge(Request $request): JsonResponse
    {
        $request->validate(['merge_token' => ['required', 'string', 'max:100']]);
        if (! $request->boolean('accept_terms')) {
            return $this->refused('Please tick the box to merge the accounts.', 'accept_terms');
        }
        $user = $request->user();
        try {
            $notes = AccountMerge::merge($user, $request->string('merge_token')->toString());
        } catch (\RuntimeException $e) {
            return $this->refused($e->getMessage(), 'merge_token');
        }

        return ApiResponse::success(
            ['notes' => $notes, 'user' => $this->userData($user->fresh())],
            'Your accounts were merged. Your registrations, payments and memberships are now in one place.'
        );
    }

    /** "Keep my account": only with the Terms box ticked (accept_terms). Nothing waiting: fine too. */
    public function cancelDeletion(Request $request): JsonResponse
    {
        if (! $request->boolean('accept_terms')) {
            return $this->refused('Please accept the Terms and conditions and the Privacy policy to keep your account.', 'accept_terms');
        }
        $user = $request->user();
        if (Terms::required() && ! Terms::hasAccepted($user)) {
            Terms::record($user);
        }
        $cancelled = AccountDeletion::cancel($user);

        return ApiResponse::success(
            ['cancelled' => $cancelled, 'user' => $this->userData($user->fresh())],
            'Welcome back. Your account deletion has been cancelled.'
        );
    }

    // ---- helpers -------------------------------------------------------------

    /** @return array{user: ?Model, identifier_type: string, normalized_identifier: string, masked_identifier: string, delivery_channel: string} */
    private function resolve(Request $request): array
    {
        $resolved = $this->signIn->resolve($request->string('identifier')->toString(), $request->input('country_dial_code'));
        if (! $this->signIn->isValidIdentifier($resolved)) {
            throw ValidationException::withMessages(['identifier' => 'Enter an email address or a mobile number.']);
        }

        return $resolved;
    }

    private function answer(Request $request, SignInOutcome $outcome, string $method): JsonResponse
    {
        if (! $outcome->ok) {
            return ApiResponse::validationError($this->errorsAsSent($request, $outcome->errors), $outcome->message);
        }

        return $this->fromWebsite($request)
            ? $this->startSession($request, $outcome, $method)
            : $this->signedIn($request, $outcome->user, $method, $outcome->created);
    }

    /**
     * The sign-up fields' answers. Apps send them as `fields`; the website's sign-up details
     * form schema sends them as `meta` (its fields are marked meta), so both are read.
     *
     * @return array<string, mixed>
     */
    private function signUpFieldValues(Request $request): array
    {
        return array_merge((array) $request->input('meta', []), (array) $request->input('fields', []));
    }

    /**
     * Refused sign-up fields come back as fields.x; a form that sent them as meta gets
     * meta.x, so each message shows under its own field.
     *
     * @param  array<string, mixed>|null  $errors
     * @return array<string, mixed>|null
     */
    private function errorsAsSent(Request $request, ?array $errors): ?array
    {
        if (! $errors || ! is_array($request->input('meta')) || $request->has('fields')) {
            return $errors;
        }

        $renamed = [];
        foreach ($errors as $key => $messages) {
            $renamed[str_starts_with((string) $key, 'fields.') ? 'meta.'.substr((string) $key, 7) : $key] = $messages;
        }

        return $renamed;
    }

    /** New or existing, and what a new account is asked (the agreement, extra fields). */
    private function describe(array $resolved): array
    {
        $new = ! $resolved['user'];
        $terms = $this->signIn->asksTerms($resolved['user']);

        return [
            'status' => $new ? 'new' : 'existing',
            'identifier_type' => $resolved['identifier_type'],
            'delivery_channel' => $resolved['delivery_channel'],
            'masked_identifier' => $resolved['masked_identifier'],
            'terms_required' => $terms,
            'terms_links' => $terms ? Terms::links() : [],
            'registration_fields' => $new ? $this->signIn->signUpFields() : [],
        ];
    }

    /**
     * A page of this website (Sanctum's stateful middleware started a session for it,
     * with the CSRF check): it signs in with a session, not a token.
     */
    /**
     * A browser page (Origin or Referer sent) that Sanctum doesn't count as this website (its
     * host isn't in sanctum.stateful, e.g. www. while APP_URL has none) would be asked for an
     * app's device_name: say what is wrong instead, and log it for the site's admin.
     */
    private function refuseBrowserOutsideStatefulList(Request $request): void
    {
        if ($this->fromWebsite($request) || $request->filled('device_name')
            || (! $request->headers->has('origin') && ! $request->headers->has('referer'))) {
            return;
        }
        static::logWarning('Website sign-in from a host outside Sanctum\'s stateful list: add it to SANCTUM_STATEFUL_DOMAINS', [
            'origin' => $request->headers->get('origin'), 'referer' => $request->headers->get('referer'),
        ]);
        $message = 'Signing in from this address is not set up. Please open the site at its main address and try again.';

        abort(ApiResponse::validationError(['identifier' => [$message]], $message));
    }

    /** Apps (no reCAPTCHA): so many identify and code requests an hour from one network. */
    private function appNetworkLimit(Request $request): ?JsonResponse
    {
        $refusal = HourlyLimit::networkRefusal($request, 'auth-app-ip');

        return $refusal ? ApiResponse::error($refusal, 429) : null;
    }

    /**
     * Before a code is sent: the network limit (counted on every try), then the limits a code
     * counts towards once it is sent (countCode()): per email or mobile from this network and,
     * looser, from anywhere (so someone else's tries can't use up all of a person's codes), and
     * the WhatsApp limit. Only a request reCAPTCHA checked (the website, with it on) skips the
     * network and WhatsApp limits.
     */
    private function codeLimits(Request $request, array $resolved): ?JsonResponse
    {
        $unchecked = ! ($this->fromWebsite($request) && $this->recaptchaOn());
        if ($unchecked && ($refused = $this->appNetworkLimit($request))) {
            return $refused;
        }
        $address = sha1(mb_strtolower($resolved['normalized_identifier']));
        $tooMany = 'Too many codes for this email or mobile. Please try again in :minutes.';
        $this->codeKeys = [];
        $refused = $this->hourly("auth-code-address:{$address}:".sha1((string) $request->ip()), 'codes_per_address_hourly', $tooMany, count: false)
            ?? $this->hourly("auth-code-address:{$address}", 'codes_per_address_hourly', $tooMany, OtpService::ADDRESS_ANYWHERE_TIMES, count: false);
        if ($refused || ! $unchecked || $resolved['delivery_channel'] !== 'whatsapp') {
            return $refused;
        }

        return $this->hourly('auth-app-whatsapp', 'app_whatsapp_codes_hourly',
            'Codes by WhatsApp are busy just now. Please use your email, or try again in :minutes.', count: false);
    }

    /** A code was sent: it counts towards the limits codeLimits() checked. */
    private function countCode(): void
    {
        foreach ($this->codeKeys as $key) {
            RateLimiter::hit($key, 3600);
        }
        $this->codeKeys = [];
    }

    /**
     * An hourly limit per key: the setting (times $times; 0: no limit); over it, the refusal (429).
     * Counted now, or ($count false) once a code is sent (countCode()).
     */
    private function hourly(string $key, string $setting, string $message, int $times = 1, bool $count = true): ?JsonResponse
    {
        if ($refusal = HourlyLimit::refusal($key, $setting, $message, $times, $count)) {
            return ApiResponse::error($refusal, 429);
        }
        if (! $count && HourlyLimit::max($setting, $times) > 0) {
            $this->codeKeys[] = $key;
        }

        return null;
    }

    private function recaptchaOn(): bool
    {
        return (bool) (ConfProvider::from(Module::USER_MGMT)->recaptcha->enabled ?? false);
    }

    private function fromWebsite(Request $request): bool
    {
        return $request->hasSession() && EnsureFrontendRequestsAreStateful::fromFrontend($request);
    }

    /** The website's way of staying signed in: a session, then where to go next. */
    private function startSession(Request $request, SignInOutcome $outcome, string $method): JsonResponse
    {
        if (! LoginHelper::process_login($outcome->user)) {
            return ApiResponse::error('Unable to complete sign-in right now. Please try again.', 500);
        }
        $request->session()->regenerate();
        static::logInfo('Signed in on the website', ['user_id' => $outcome->user->getKey(), 'method' => $method, 'created' => $outcome->created]);

        $default = route(ConfProvider::from(Module::USER_MGMT)->default_auth_route ?? 'dashboard');
        // Waiting to be deleted: "Keep my account" first (LoginHelper kept the wait going).
        $next = AccountDeletion::isPending($outcome->user->fresh())
            ? route('account.keep')
            : (string) $request->session()->pull('url.intended', $default);

        return ApiResponse::success([
            'created' => $outcome->created,
            'redirect_url' => $next,
            'user' => $this->userData($outcome->user->fresh()),
        ], $outcome->created ? 'Account created and signed in.' : 'Signed in.', $outcome->created ? 201 : 200);
    }

    /**
     * The device's token: one per device (the same device_id signing in again replaces its old one).
     *
     * An account waiting to be deleted: an app that shows "Keep my account" sends deletion_gate
     * and the wait goes on (user.deletion_pending, then POST auth/me/cancel-deletion); an older
     * app that doesn't, signing in stops the deletion (deletion_cancelled), so nothing is deleted
     * behind its back.
     */
    private function signedIn(Request $request, Model $user, string $method, bool $created = false): JsonResponse
    {
        $deletion = AccountDeletion::onSignIn($user, $request->boolean('deletion_gate'));
        $deviceId = trim((string) $request->input('device_id', ''));
        $deviceName = trim(preg_replace('/[\r\n#]+/', ' ', $request->string('device_name')->toString())) ?: 'App';
        if ($deviceId !== '') {
            $user->tokens()->where('name', 'like', 'app:'.hash('sha256', $deviceId).'#%')->delete();
        }
        $tokenName = 'app:'.($deviceId !== '' ? hash('sha256', $deviceId) : 'device').'#'.mb_substr($deviceName, 0, 100);
        $token = $user->createToken($tokenName, ['app'])->plainTextToken;
        LoginHelper::record_app_login($user);

        static::logInfo('Signed in from the app', ['user_id' => $user->getKey(), 'method' => $method, 'created' => $created]);

        return ApiResponse::success([
            'token' => $token,
            'token_type' => 'Bearer',
            'created' => $created,
            'deletion_cancelled' => $deletion['cancelled'],
            'user' => $this->userData($user->fresh()),
        ], $created ? 'Account created and signed in.' : 'Signed in.', $created ? 201 : 200);
    }

    private function userData(Model $user): array
    {
        return [
            'uid' => $user->uid ?? null,
            'name' => $user->name,
            // The name forms should prefill (null when only guessed from the email or phone).
            'own_name' => PersonName::real($user),
            'email' => $user->email,
            'email_verified' => ! empty($user->email_verified_at),
            // It can't be changed (Google signs them in by it): no Change button.
            'email_from_google' => AccountMerge::emailFromGoogle($user),
            'phone' => $user->phone,
            'phone_verified' => ! empty($user->phone_verified_at),
            // Their picture (uploaded, else the one Google shares); null: the initial is shown.
            'picture' => method_exists($user, 'pictureUrl') ? $user->pictureUrl() : null,
            'name_confirmed' => NameConfirmation::isConfirmed($user),
            'terms_accepted' => ! Terms::required() || Terms::hasAccepted($user),
            // Waiting to be deleted: the app shows only "Keep my account" until they choose.
            'deletion_pending' => AccountDeletion::isPending($user),
            'delete_after' => AccountDeletion::deleteAfter($user)?->toIso8601String(),
            // How they chose to see dates and times (Settings); null: the device's own.
            'time' => [
                'timezone' => $user->getMeta(TimePreferences::TIMEZONE) ?: null,
                'date_format' => $user->getMeta(TimePreferences::DATE_FORMAT) ?: null,
                'clock' => $user->getMeta(TimePreferences::CLOCK) ?: null,
            ],
        ];
    }

    private static function deviceName(string $tokenName): string
    {
        $at = strpos($tokenName, '#');

        return $at === false ? $tokenName : substr($tokenName, $at + 1);
    }

    private function refused(string $message, string $field): JsonResponse
    {
        return ApiResponse::validationError([$field => [$message]], $message);
    }
}
