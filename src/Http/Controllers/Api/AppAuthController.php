<?php

namespace Iquesters\UserManagement\Http\Controllers\Api;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Foundation\System\Http\ApiResponse;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\UserManagement\Helpers\LoginHelper;
use Iquesters\UserManagement\Services\SignIn\SignInOutcome;
use Iquesters\UserManagement\Services\SignIn\SignInService;
use Iquesters\UserManagement\Support\GoogleAccounts;
use Iquesters\UserManagement\Support\NameConfirmation;
use Iquesters\UserManagement\Support\Terms;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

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
 *   2. POST auth/code/verify  {identifier, code, accept_terms?, name?, fields?, device_name (apps)}
 *                                                                 → apps {token, user} · website {redirect_url, user}
 *      or  POST auth/google   {id_token, device_name (apps), …}  → the same
 *   then GET/PATCH auth/me · POST auth/logout · GET/DELETE auth/devices · DELETE auth/me
 *
 * Answers in foundation's standard envelope (ApiResponse): the data under
 * response_schema.data, a refusal's fields under response_schema.errors.
 *
 * One token per device: signing in again on the same device_id replaces its old token.
 * App store review: settings app_review_identifier + app_review_code sign in without a
 * real code (off when empty).
 */
class AppAuthController extends Controller
{
    use Loggable;

    public function __construct(private SignInService $signIn) {}

    /**
     * How people can sign in here, for the sign-in screens of the apps and the public website:
     * whether Google is on and its web client ID (public: Google shows it in every page that
     * uses it). The apps read it instead of keeping their own copy, so turning Google on or
     * changing the client is a settings change only.
     */
    public function options(): JsonResponse
    {
        $provider = GoogleAccounts::provider();
        $clientId = $provider && ($provider->enabled ?? false) ? trim((string) ($provider->client_id ?? '')) : '';

        return ApiResponse::success([
            'google' => ['enabled' => $clientId !== '', 'client_id' => $clientId !== '' ? $clientId : null],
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
        $resolved = $this->resolve($request);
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
        $status = $resolved['user'] ? 'existing' : 'new';
        $base = $this->describe($resolved);

        if ($this->signIn->isReviewLogin($resolved['normalized_identifier'])) {
            return ApiResponse::success($base + ['cooldown_seconds' => 0], 'Enter the review code.');
        }

        $sent = $this->signIn->sendCode(
            $resolved['identifier_type'], $resolved['normalized_identifier'], $resolved['delivery_channel'],
            $status === 'existing', $request->ip(), $request->userAgent(), $request->boolean('resend')
        );

        return $sent['success']
            ? ApiResponse::success($base + ['cooldown_seconds' => (int) ($sent['cooldown_seconds'] ?? 0)], (string) $sent['message'])
            : ApiResponse::validationError(['identifier' => [(string) $sent['message']]], (string) $sent['message']);
    }

    /** Step 2: check the code; the account is made on first sign-in. Returns the device's token. */
    public function verifyCode(Request $request): JsonResponse
    {
        $request->validate([
            'identifier' => ['required', 'string', 'max:255'],
            'country_dial_code' => ['nullable', 'string', 'max:6'],
            'code' => ['required', 'string', 'max:12'],
            'device_name' => [Rule::requiredIf(! $this->fromWebsite($request)), 'nullable', 'string', 'max:100'],
            'device_id' => ['nullable', 'string', 'max:100'],
            'name' => ['nullable', 'string', 'max:255'],
            'accept_terms' => ['nullable', 'boolean'],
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

        if ($review && ! $this->signIn->isReviewCode($code)) {
            return $this->refused('That code is not right.', 'code');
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
     * an app shows (name, mobile, date and time), with their values.
     */
    public function settings(Request $request): JsonResponse
    {
        $user = $request->user();
        $schema = json_decode((string) \Illuminate\Support\Facades\DB::table('form_schemas')->where('slug', 'user-profile')->value('schema'), true) ?: [];
        $keep = ['name', 'email', 'phone_code', 'phone', 'section_time', 'timezone', 'date_format', 'clock'];
        $fields = array_values(array_filter($schema['fields'] ?? [], fn ($f) => in_array($f['id'] ?? null, $keep, true)));
        [$code, $number] = \Iquesters\Foundation\Support\Phone::split($user->phone);

        return ApiResponse::success([
            'form' => ['fields' => $fields, 'submit_label' => 'Save'],
            'values' => [
                'name' => $user->name,
                'email' => $user->email,
                'phone_code' => $code,
                'phone' => $number,
                'timezone' => $user->getMeta(\Iquesters\UserManagement\Support\TimePreferences::TIMEZONE) ?? '',
                'date_format' => $user->getMeta(\Iquesters\UserManagement\Support\TimePreferences::DATE_FORMAT) ?? '',
                'clock' => $user->getMeta(\Iquesters\UserManagement\Support\TimePreferences::CLOCK) ?? '',
            ],
        ], 'Settings.');
    }

    /**
     * Save the person's own name (e.g. the "What should we call you?" step after a first
     * sign-in with a code), and from Settings their mobile and how dates and times are shown.
     * Like the website's Settings: the name and mobile are theirs now, so forms prefill them.
     */
    public function updateMe(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:255'],
            'timezone' => ['nullable', 'string', 'timezone:all'],
            'date_format' => ['nullable', Rule::in(array_keys(\Iquesters\Foundation\Support\LocalTime::DATE_FORMATS))],
            'clock' => ['nullable', Rule::in(['12', '24'])],
            'phone_code' => ['nullable', Rule::in(\Iquesters\Foundation\Support\Phone::codes())],
            'phone' => ['nullable', 'string', 'max:25', new \Iquesters\Foundation\Rules\MobileNumber('phone_code')],
        ], ['name.required' => 'Please enter your name.']);
        if ($validator->fails()) {
            return ApiResponse::validationError($validator->errors()->toArray(), $validator->errors()->first());
        }
        $validated = $validator->validated();

        $user = $request->user();
        if ($request->has('phone')) {
            try {
                \Iquesters\UserManagement\Support\AccountPhone::save($user, $validated['phone_code'] ?? null, $validated['phone'] ?? null);
            } catch (\Illuminate\Validation\ValidationException $e) {
                return ApiResponse::validationError($e->errors(), collect($e->errors())->flatten()->first());
            }
        }
        $user->update(['name' => trim((string) $validated['name'])]);
        NameConfirmation::confirm($user);
        // Only when sent (the name step sends the name alone).
        if ($request->hasAny(['timezone', 'date_format', 'clock'])) {
            \Iquesters\UserManagement\Support\TimePreferences::save($user, $validated);
        }

        return ApiResponse::success(['user' => $this->userData($user->fresh())], $request->has('phone') ? 'Settings saved.' : 'Name saved.');
    }

    /** Sign out of this device (its token is removed). */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return ApiResponse::success(null, 'Signed out.');
    }

    /** The devices signed in with the app. */
    public function devices(Request $request): JsonResponse
    {
        $current = $request->user()->currentAccessToken()?->id;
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

    /** Delete my account (app stores require it in the app). */
    public function destroy(Request $request): JsonResponse
    {
        $request->validate(['confirm' => ['accepted']], ['confirm.accepted' => 'Confirm that you want to delete your account.']);
        $user = $request->user();

        if (method_exists($user, 'hasRole') && $user->hasRole('super-admin') && UserModel::query()->role('super-admin')->count() <= 1) {
            return ApiResponse::error('You are the only super admin. Make another user super admin before deleting your account.', 422);
        }

        static::logInfo('User deleted their account from the app', ['user_id' => $user->id]);
        $user->tokens()->delete();
        $user->delete();

        return ApiResponse::success(null, 'Your account has been deleted.');
    }

    // ---- helpers -------------------------------------------------------------

    /** @return array{user: ?Model, identifier_type: string, normalized_identifier: string, masked_identifier: string, delivery_channel: string} */
    private function resolve(Request $request): array
    {
        $resolved = $this->signIn->resolve($request->string('identifier')->toString(), $request->input('country_dial_code'));
        if (! $this->signIn->isValidIdentifier($resolved)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['identifier' => 'Enter an email address or a mobile number.']);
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

        return [
            'status' => $new ? 'new' : 'existing',
            'identifier_type' => $resolved['identifier_type'],
            'delivery_channel' => $resolved['delivery_channel'],
            'masked_identifier' => $resolved['masked_identifier'],
            'terms_required' => $new && Terms::required(),
            'terms_links' => $new && Terms::required() ? Terms::links() : [],
            'registration_fields' => $new ? $this->signIn->signUpFields() : [],
        ];
    }

    /**
     * A page of this website (Sanctum's stateful middleware started a session for it,
     * with the CSRF check): it signs in with a session, not a token.
     */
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

        return ApiResponse::success([
            'created' => $outcome->created,
            'redirect_url' => (string) $request->session()->pull('url.intended', $default),
            'user' => $this->userData($outcome->user->fresh()),
        ], $outcome->created ? 'Account created and signed in.' : 'Signed in.', $outcome->created ? 201 : 200);
    }

    /** The device's token: one per device (the same device_id signing in again replaces its old one). */
    private function signedIn(Request $request, Model $user, string $method, bool $created = false): JsonResponse
    {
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
            'user' => $this->userData($user->fresh()),
        ], $created ? 'Account created and signed in.' : 'Signed in.', $created ? 201 : 200);
    }

    private function userData(Model $user): array
    {
        return [
            'uid' => $user->uid ?? null,
            'name' => $user->name,
            // The name forms should prefill (null when only guessed from the email or phone).
            'own_name' => \Iquesters\Foundation\Support\PersonName::real($user),
            'email' => $user->email,
            'email_verified' => ! empty($user->email_verified_at),
            'phone' => $user->phone,
            'phone_verified' => ! empty($user->phone_verified_at),
            'name_confirmed' => NameConfirmation::isConfirmed($user),
            'terms_accepted' => ! Terms::required() || Terms::hasAccepted($user),
            // How they chose to see dates and times (Settings); null: the device's own.
            'time' => [
                'timezone' => $user->getMeta(\Iquesters\UserManagement\Support\TimePreferences::TIMEZONE) ?: null,
                'date_format' => $user->getMeta(\Iquesters\UserManagement\Support\TimePreferences::DATE_FORMAT) ?: null,
                'clock' => $user->getMeta(\Iquesters\UserManagement\Support\TimePreferences::CLOCK) ?: null,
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
