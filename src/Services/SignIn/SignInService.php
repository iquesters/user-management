<?php

namespace Iquesters\UserManagement\Services\SignIn;

use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\Phone;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\UserManagement\Helpers\RegistrationHelper;
use Iquesters\UserManagement\Services\IdentifierResolverService;
use Iquesters\UserManagement\Services\OtpService;
use Iquesters\UserManagement\Services\RegistrationFieldService;
use Iquesters\UserManagement\Support\GoogleAccounts;
use Iquesters\UserManagement\Support\Terms;

/**
 * Sign-in and sign-up, for the website and the apps alike: the ONE place that decides
 * who gets in. Email or mobile with a code, Google, and the app-review sign-in.
 *
 * Callers only add how the person stays signed in:
 *   - apps: Api\AppAuthController → a Sanctum token per device
 *   - the website: Auth\UnifiedAuthController (deprecated routes) → a session
 * Put every sign-in rule here, never in a controller, so the website and the apps
 * cannot drift apart.
 *
 * "resolved" below is IdentifierResolverService::resolve()'s answer: identifier_type,
 * normalized_identifier, masked_identifier, delivery_channel and user (or null).
 */
class SignInService
{
    use Loggable;

    public function __construct(
        private IdentifierResolverService $identifiers,
        private OtpService $otp,
        private RegistrationFieldService $registrationFields,
    ) {}

    /**
     * What was typed: an email or a mobile number, normalised, and its account (if any).
     *
     * A mobile typed without "+" and sent without a country code is read as a number of
     * the setting default_dial_code (e.g. "+91"), as dialled in that country: "98000 00001",
     * "098000 00001" and "91 98000 00001" are all +919800000001. With the setting empty
     * (the default) such a number stays as typed, as before.
     */
    public function resolve(string $identifier, ?string $countryDialCode = null): array
    {
        $identifier = trim($identifier);
        if (trim((string) $countryDialCode) === '' && ! str_starts_with($identifier, '+')
            && ! filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
            $default = self::defaultDialCode();
            if ($default !== '') {
                // A valid mobile of that country: in full ("+91 98000 00001"). Otherwise the
                // code goes in front of what was typed (and it is checked as it is).
                $full = Phone::format($default, $identifier);
                [$identifier, $countryDialCode] = $full !== null ? [$full, null] : [$identifier, $default];
            }
        }

        return $this->identifiers->resolve($identifier, $countryDialCode);
    }

    /** The setting default_dial_code ("+91"), or '' when it is not set. */
    public static function defaultDialCode(): string
    {
        $code = preg_replace('/\D/', '', (string) ConfProvider::from(Module::USER_MGMT)->default_dial_code);

        return $code === '' ? '' : '+'.$code;
    }

    /** A real email address or mobile number (not just any text). */
    public function isValidIdentifier(array $resolved): bool
    {
        $identifier = (string) ($resolved['normalized_identifier'] ?? '');

        return ($resolved['identifier_type'] ?? null) === 'email'
            ? filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false
            : (bool) preg_match('/^\+?\d{8,15}$/', $identifier);
    }

    /**
     * Send a code: a sign-in code for an account, a sign-up code otherwise.
     *
     * @return array{success: bool, message: string, cooldown_seconds?: int}
     */
    public function sendCode(string $type, string $identifier, string $channel, bool $existing, ?string $ip, ?string $userAgent, bool $resend = false): array
    {
        if ($existing) {
            return $resend
                ? $this->otp->resendLoginOtp($type, $identifier, $channel, $ip, $userAgent)
                : $this->otp->sendLoginOtp($type, $identifier, $channel, $ip, $userAgent);
        }

        return $this->otp->sendRegistrationOtp($type, $identifier, $channel, $ip, $userAgent);
    }

    /**
     * Whether the Terms are asked before this person gets in: someone new, and someone with an
     * account another person asked for (Support\InvitedAccounts) who never signed in to it.
     */
    public function asksTerms(?Model $user): bool
    {
        return Terms::required()
            && (! $user || (empty($user->email_verified_at) && empty($user->phone_verified_at) && ! Terms::hasAccepted($user)));
    }

    /** An account's sign-in code. Records the Terms agreement given on the first step. */
    public function signInWithCode(string $type, string $identifier, string $channel, string $code, ?string $ip, bool $acceptedTerms): SignInOutcome
    {
        // Before the code, so that a used one isn't wasted.
        $user = $this->identifiers->findUserByIdentifier($type, $identifier);
        if ($user && ! $acceptedTerms && $this->asksTerms($user)) {
            return self::termsRefusal();
        }
        $checked = $this->otp->verifyLoginOtp($type, $identifier, $channel, $code, $ip);
        if (! $checked['success'] || empty($checked['user'])) {
            return SignInOutcome::refused($checked['message'] ?? 'That code is not right.', 'code');
        }
        $this->recordTermsIfAgreed($checked['user'], $acceptedTerms);

        return SignInOutcome::signedIn($checked['user']);
    }

    /**
     * A new account's sign-up code, checked but no account made yet (the website asks
     * its extra fields after this; apps send them with the code and use signUpWithCode).
     */
    public function checkSignUpCode(string $type, string $identifier, string $channel, string $code, ?string $ip): ?SignInOutcome
    {
        $checked = $this->otp->verifyOtpChallenge($type, $identifier, $channel, $code, $ip);
        if (! $checked['success']) {
            return SignInOutcome::refused($checked['message'] ?? 'That code is not right.', 'code');
        }

        return $this->alreadyTaken($type, $identifier);
    }

    /**
     * A new account in one go: the agreement and the sign-up fields are checked BEFORE
     * the code, so a used code isn't wasted on a form error.
     *
     * @param  array<string, mixed>  $fields
     */
    public function signUpWithCode(string $type, string $identifier, string $channel, string $code, ?string $ip, ?string $name, array $fields, bool $acceptedTerms, bool $skipCode = false): SignInOutcome
    {
        if ($refusal = $this->checkSignUpDetails(['fields' => $fields], $acceptedTerms)) {
            return $refusal;
        }
        if (! $skipCode && ($refusal = $this->checkSignUpCode($type, $identifier, $channel, $code, $ip))) {
            return $refusal;
        }

        return $this->createAccount($type, $identifier, $name, $fields, $acceptedTerms);
    }

    /**
     * The Terms agreement (when the Terms are on) and the extra sign-up fields.
     *
     * @param  array<string, mixed>  $input  the request: the fields under "fields"
     */
    public function checkSignUpDetails(array $input, bool $acceptedTerms): ?SignInOutcome
    {
        if (Terms::required() && ! $acceptedTerms) {
            return self::termsRefusal();
        }
        $validator = Validator::make($input, $this->registrationFields->validationRules());
        if ($validator->fails()) {
            return SignInOutcome::invalid($validator->errors()->toArray(), 'Please complete the required fields.');
        }

        return null;
    }

    /** The extra fields a new account is asked (empty: none). */
    public function signUpFields(): array
    {
        return $this->registrationFields->presentableFields();
    }

    /**
     * Make the account for a checked email or mobile number.
     *
     * @param  array<string, mixed>  $fields
     */
    public function createAccount(string $type, string $identifier, ?string $name, array $fields, bool $acceptedTerms): SignInOutcome
    {
        if ($refusal = $this->alreadyTaken($type, $identifier)) {
            return $refusal;
        }

        $meta = $this->registrationFields->metaPayload($fields);
        // Only a name the person typed. Without one, register_user guesses it from the email
        // or phone and does NOT mark it as theirs (name_confirmed), so forms leave "Name" for
        // them to type; passing the guess here would make it look typed.
        $name = trim((string) ($name ?? $fields['name'] ?? $meta['name'] ?? ''));

        $user = RegistrationHelper::register_user(
            name: $name !== '' ? $name : null,
            identifierType: $type,
            identifierValue: $identifier,
            password: null,
            email_verified: $type === 'email',
            meta: $meta
        );
        if ($type === 'phone' && empty($user->phone_verified_at)) {
            $user->forceFill(['phone_verified_at' => now()])->save();
        }
        $this->recordTermsIfAgreed($user, $acceptedTerms);

        return SignInOutcome::signedIn($user, created: true);
    }

    /** Google: an ID token from Google sign-in (the app, or Google's button on the website). */
    public function signInWithGoogle(string $idToken, bool $acceptedTerms): SignInOutcome
    {
        $googleUser = GoogleAccounts::fromIdToken($idToken);
        if (! $googleUser) {
            return SignInOutcome::refused('Google sign-in could not be checked. Please try again.', 'id_token');
        }

        $existing = UserModel::query()->where('email', $googleUser->email)->first();
        $isNew = ! $existing;
        if (! $acceptedTerms && $this->asksTerms($existing)) {
            return self::termsRefusal();
        }
        $user = GoogleAccounts::sync($googleUser);
        $this->recordTermsIfAgreed($user, $acceptedTerms);

        return SignInOutcome::signedIn($user, created: $isNew);
    }

    public function googleAvailable(): bool
    {
        return GoogleAccounts::provider() !== null;
    }

    /**
     * App store review: the settings app_review_identifier + app_review_code sign in without
     * a real code (off while either is empty).
     */
    public function isReviewLogin(string $normalizedIdentifier): bool
    {
        $conf = ConfProvider::from(Module::USER_MGMT);
        $reviewIdentifier = trim((string) $conf->app_review_identifier);
        $reviewCode = trim((string) $conf->app_review_code);
        if ($reviewIdentifier === '' || $reviewCode === '') {
            return false;
        }
        // Read as a typed identifier is (default_dial_code too), so both match.
        $reviewNormalized = (string) ($this->resolve($reviewIdentifier)['normalized_identifier'] ?? '');

        return $reviewNormalized !== '' && hash_equals($reviewNormalized, $normalizedIdentifier);
    }

    public function isReviewCode(string $code): bool
    {
        return hash_equals((string) ConfProvider::from(Module::USER_MGMT)->app_review_code, $code);
    }

    /**
     * The review code has no real code's limits (OtpService), so wrong guesses are counted
     * for the review sign-in itself, from every IP together: after REVIEW_CODE_TRIES in an
     * hour it is closed, even to the right code, until the hour is over.
     */
    public const REVIEW_CODE_TRIES = 5;

    private const REVIEW_CODE_KEY = 'auth:review-code-misses';

    public function reviewCodeLocked(): bool
    {
        return RateLimiter::tooManyAttempts(self::REVIEW_CODE_KEY, self::REVIEW_CODE_TRIES);
    }

    public function recordReviewCodeMiss(): void
    {
        RateLimiter::hit(self::REVIEW_CODE_KEY, 3600);
        if ($this->reviewCodeLocked()) {
            static::logWarning('The store review sign-in is closed for an hour: too many wrong codes');
        }
    }

    /** Agreed to the Terms on the first step: recorded (once) now that they're in. */
    public function recordTermsIfAgreed(Model $user, bool $acceptedTerms): void
    {
        if ($acceptedTerms && Terms::required() && ! Terms::hasAccepted($user)) {
            Terms::record($user);
        }
    }

    private static function termsRefusal(): SignInOutcome
    {
        return SignInOutcome::refused('Please agree to the Terms and conditions and the Privacy policy.', 'accept_terms');
    }

    private function alreadyTaken(string $type, string $identifier): ?SignInOutcome
    {
        return $this->identifiers->findUserByIdentifier($type, $identifier)
            ? SignInOutcome::refused('This email or mobile number already has an account. Please sign in instead.', 'identifier')
            : null;
    }
}
