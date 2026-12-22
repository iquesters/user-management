<?php

namespace Iquesters\UserManagement\Http\Controllers\Auth;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\UserManagement\Helpers\BaseAuthHelper;
use Iquesters\UserManagement\Helpers\LoginHelper;
use Iquesters\UserManagement\Helpers\RegistrationHelper;
use Iquesters\UserManagement\Http\Requests\Auth\CompleteIdentifierRegistrationRequest;
use Iquesters\UserManagement\Http\Requests\Auth\IdentifyAuthIdentifierRequest;
use Iquesters\UserManagement\Http\Requests\Auth\SendIdentifierOtpRequest;
use Iquesters\UserManagement\Http\Requests\Auth\VerifyIdentifierOtpRequest;
use Iquesters\UserManagement\Services\AuthFlowStateService;
use Iquesters\UserManagement\Services\IdentifierResolverService;
use Iquesters\UserManagement\Services\OtpService;
use Iquesters\UserManagement\Services\RegistrationFieldService;
use Iquesters\UserManagement\Services\SignIn\SignInOutcome;
use Iquesters\UserManagement\Services\SignIn\SignInService;
use Iquesters\UserManagement\Support\AuthFormSchema;
use Iquesters\UserManagement\Support\HourlyLimit;

/**
 * The website's sign-in page (show, country) and its older step routes.
 *
 * @deprecated since 2.7 for identify / sendOtp / resendOtp / verifyOtp /
 * completeRegistration (POST auth/identify, auth/otp/send|resend|verify,
 * auth/register/complete). New sign-in goes through /api/user-management/v1/auth/*
 * (Api\AppAuthController). These routes stay for sites still on the older sign-in
 * page (e.g. the alumni app) and will be removed in 3.0. They hold NO sign-in rules
 * of their own: every decision is Services\SignIn\SignInService's, the same code the
 * apps use; only the session at the end is theirs.
 */
class UnifiedAuthController extends Controller
{
    use Loggable;

    protected const FLOW_SCOPE = 'unified_auth';

    public function __construct(
        protected AuthFlowStateService $authFlowStateService,
        protected IdentifierResolverService $identifierResolverService,
        protected OtpService $otpService,
        protected RegistrationFieldService $registrationFieldService,
        protected SignInService $signIn
    ) {}

    public function show(): View|RedirectResponse
    {
        if (! $this->isUnifiedFlowEnabled()) {
            return redirect()->route('login');
        }

        // The sign-in forms, when the site wasn't seeded after an update (their older kind can't
        // be used by this page); the "Almost done" step's form follows the sign-up field
        // settings, which can change any time.
        AuthFormSchema::syncSignIn();
        AuthFormSchema::syncRegistrationDetails();

        return view('usermanagement::auth.unified-login', [
            'countryDialCodes' => $this->identifierResolverService->getCountryDialCodes(),
        ]);
    }

    public function country(): JsonResponse
    {
        if (! $this->isUnifiedFlowEnabled()) {
            return response()->json([
                'success' => false,
                'message' => 'Unified sign-in is not enabled.',
            ], 404);
        }

        $countryCode = BaseAuthHelper::getDetectedCountryCode();
        $dialCode = $this->identifierResolverService->getDialCodeForCountry($countryCode);

        static::logDebug('Resolved default country metadata for unified auth.', [
            'auth_method' => 'unified_auth',
            'operation' => 'detect_country',
            'country_code' => $countryCode,
            'dial_code' => $dialCode,
        ]);

        return response()->json([
            'success' => true,
            'country_code' => $countryCode,
            'dial_code' => $dialCode,
        ]);
    }

    public function identify(IdentifyAuthIdentifierRequest $request): JsonResponse
    {
        if (! $this->isUnifiedFlowEnabled()) {
            return response()->json([
                'success' => false,
                'message' => 'Unified sign-in is not enabled.',
            ], 404);
        }

        if ($refused = $this->networkLimit($request)) {
            return $refused;
        }

        $resolved = $this->signIn->resolve(
            $request->string('identifier')->toString(),
            $request->input('country_dial_code')
        );

        $user = $resolved['user'];
        $availableLoginMethods = ['otp'];

        // Only when they typed the email themselves: a mobile's answer never says whose email it is.
        $passwordEmail = $user && $resolved['identifier_type'] === 'email' && ! empty($user->password) ? $user->email : null;
        if ($passwordEmail) {
            $availableLoginMethods[] = 'password';
        }

        $sessionState = [
            'identifier_type' => $resolved['identifier_type'],
            'identifier' => $resolved['normalized_identifier'],
            'masked_identifier' => $resolved['masked_identifier'],
            'delivery_channel' => $resolved['delivery_channel'],
            'status' => $user ? 'existing' : 'new',
            'user_id' => $user?->id,
            'password_login_email' => $passwordEmail,
            // Agreed to the Terms / Privacy policy on this step: recorded once they're signed in or created.
            'accepted_terms' => $request->boolean('accept_terms'),
            'identified_at' => now()->toDateTimeString(),
        ];

        $flowToken = $this->authFlowStateService->createFlow($request, self::FLOW_SCOPE, $sessionState);

        static::logDebug('Stored unified auth identification state.', [
            'auth_method' => 'unified_auth',
            'operation' => 'identify',
            'identifier_type' => $sessionState['identifier_type'],
            'delivery_channel' => $sessionState['delivery_channel'],
            'masked_identifier' => $sessionState['masked_identifier'],
            'status' => $sessionState['status'],
            'user_id' => $sessionState['user_id'],
            'flow_token' => substr($flowToken, 0, 12).'...',
        ]);

        return response()->json([
            'success' => true,
            'status' => $sessionState['status'],
            'flow_token' => $flowToken,
            'identifier_type' => $sessionState['identifier_type'],
            'normalized_identifier' => $sessionState['identifier'],
            'delivery_channel' => $sessionState['delivery_channel'],
            'masked_identifier' => $sessionState['masked_identifier'],
            'available_login_methods' => array_values(array_unique($availableLoginMethods)),
            'password_login_email' => $sessionState['password_login_email'],
        ]);
    }

    public function sendOtp(SendIdentifierOtpRequest $request): JsonResponse
    {
        if (! $this->isUnifiedFlowEnabled()) {
            return response()->json([
                'success' => false,
                'message' => 'Unified sign-in is not enabled.',
            ], 404);
        }

        $state = $this->validatedState(
            $request,
            $request->input('flow_token'),
            $request->input('identifier_type'),
            $request->input('identifier'),
            $request->input('delivery_channel')
        );

        if ($state instanceof JsonResponse) {
            return $state;
        }
        if ($refused = $this->networkLimit($request)) {
            return $refused;
        }

        $response = $this->signIn->sendCode(
            $state['identifier_type'], $state['identifier'], $state['delivery_channel'],
            $state['status'] === 'existing', $request->ip(), $request->userAgent()
        );

        return response()->json($response, $response['success'] ? 200 : 422);
    }

    public function resendOtp(SendIdentifierOtpRequest $request): JsonResponse
    {
        if (! $this->isUnifiedFlowEnabled()) {
            return response()->json([
                'success' => false,
                'message' => 'Unified sign-in is not enabled.',
            ], 404);
        }

        $state = $this->validatedState(
            $request,
            $request->input('flow_token'),
            $request->input('identifier_type'),
            $request->input('identifier'),
            $request->input('delivery_channel')
        );

        if ($state instanceof JsonResponse) {
            return $state;
        }
        if ($refused = $this->networkLimit($request)) {
            return $refused;
        }

        $response = $this->signIn->sendCode(
            $state['identifier_type'], $state['identifier'], $state['delivery_channel'],
            $state['status'] === 'existing', $request->ip(), $request->userAgent(), resend: true
        );

        return response()->json($response, $response['success'] ? 200 : 422);
    }

    public function verifyOtp(VerifyIdentifierOtpRequest $request): JsonResponse
    {
        if (! $this->isUnifiedFlowEnabled()) {
            return response()->json([
                'success' => false,
                'message' => 'Unified sign-in is not enabled.',
            ], 404);
        }

        $state = $this->validatedState(
            $request,
            $request->input('flow_token'),
            $request->input('identifier_type'),
            $request->input('identifier'),
            $request->input('delivery_channel')
        );

        if ($state instanceof JsonResponse) {
            return $state;
        }

        $code = $request->string('otp')->toString();

        if ($state['status'] === 'existing') {
            $outcome = $this->signIn->signInWithCode(
                $state['identifier_type'], $state['identifier'], $state['delivery_channel'],
                $code, $request->ip(), ! empty($state['accepted_terms'])
            );
            if (! $outcome->ok) {
                return $this->refusal($outcome);
            }

            return $this->startSession($request, $outcome, $state, 'verify_otp');
        }

        if ($refusal = $this->signIn->checkSignUpCode($state['identifier_type'], $state['identifier'], $state['delivery_channel'], $code, $request->ip())) {
            return $this->refusal($refusal);
        }

        $fields = $this->signIn->signUpFields();
        $state['verified_at'] = now()->toDateTimeString();
        $state['otp_verified'] = true;
        $this->authFlowStateService->putFlowState(
            $request,
            self::FLOW_SCOPE,
            $request->string('flow_token')->toString(),
            $state
        );

        static::logDebug('Unified auth registration identifier verified.', [
            'auth_method' => 'unified_auth',
            'operation' => 'verify_otp',
            'identifier_type' => $state['identifier_type'],
            'delivery_channel' => $state['delivery_channel'],
            'masked_identifier' => $state['masked_identifier'],
            'requires_additional_fields' => ! empty($fields),
        ]);

        // Nothing more to ask: the account is made now (they agreed to the Terms on the first step).
        if (empty($fields)) {
            return $this->completeRegistrationFromState($request, $state, []);
        }

        return response()->json([
            'success' => true,
            'message' => 'Verification successful. Please complete the remaining fields.',
            'flow_token' => $request->string('flow_token')->toString(),
            'requires_registration_fields' => true,
            'fields' => $fields,
        ]);
    }

    public function completeRegistration(CompleteIdentifierRegistrationRequest $request): JsonResponse
    {
        if (! $this->isUnifiedFlowEnabled()) {
            return response()->json([
                'success' => false,
                'message' => 'Unified sign-in is not enabled.',
            ], 404);
        }

        $state = $this->authFlowStateService->getFlowState(
            $request,
            self::FLOW_SCOPE,
            $request->string('flow_token')->toString()
        ) ?? [];

        if (($state['status'] ?? null) !== 'new' || ! ($state['otp_verified'] ?? false)) {
            return response()->json([
                'success' => false,
                'message' => 'Please verify your identifier first.',
            ], 422);
        }

        // The Terms / Privacy agreement was given on the first step (kept in the flow).
        $accepted = ! empty($state['accepted_terms']) || $request->boolean('accept_terms');
        if ($refusal = $this->signIn->checkSignUpDetails($request->all(), $accepted)) {
            return $this->refusal($refusal);
        }

        return $this->completeRegistrationFromState($request, $state, $request->input('fields', []));
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $submittedFields
     */
    protected function completeRegistrationFromState(Request $request, array $state, array $submittedFields): JsonResponse
    {
        $outcome = $this->signIn->createAccount(
            $state['identifier_type'],
            $state['identifier'],
            null,
            $submittedFields,
            ! empty($state['accepted_terms']) || $request->boolean('accept_terms')
        );
        if (! $outcome->ok) {
            return $this->refusal($outcome);
        }

        return $this->startSession($request, $outcome, $state, 'complete_registration');
    }

    /** The website's way of staying signed in: a session (apps get a token instead). */
    protected function startSession(Request $request, SignInOutcome $outcome, array $state, string $operation): JsonResponse
    {
        $user = $outcome->user;

        if (! LoginHelper::process_login($user)) {
            static::logError('Unified auth sign-in could not start a session.', [
                'auth_method' => 'unified_auth',
                'operation' => $operation,
                'masked_identifier' => $state['masked_identifier'] ?? null,
                'user_id' => $user->getKey(),
            ]);

            return response()->json([
                'success' => false,
                'message' => $outcome->created
                    ? 'Account created, but login could not be completed.'
                    : 'Unable to complete login right now. Please try again.',
            ], 500);
        }

        $request->session()->regenerate();
        $this->authFlowStateService->forgetFlowState($request, self::FLOW_SCOPE, $request->string('flow_token')->toString());

        static::logInfo('Unified auth sign-in completed.', [
            'auth_method' => 'unified_auth',
            'operation' => $operation,
            'masked_identifier' => $state['masked_identifier'] ?? null,
            'user_id' => $user->getKey(),
            'created' => $outcome->created,
        ]);

        return response()->json([
            'success' => true,
            'message' => $outcome->created ? 'Account created successfully.' : 'Logged in successfully.',
            'redirect_url' => $this->afterSignIn($request),
        ]);
    }

    /** A refusal in this controller's old answer shape: {success: false, message, errors}. */
    protected function refusal(SignInOutcome $outcome): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $outcome->message,
            'errors' => $outcome->errors,
        ], 422);
    }

    /**
     * Where to go after signing in or up: the page that asked for it (e.g. an
     * event's registration form opened from its public link), else the default.
     */
    protected function afterSignIn(Request $request): string
    {
        return (string) $request->session()->pull('url.intended', route(ConfProvider::from(Module::USER_MGMT)->default_auth_route ?? 'dashboard'));
    }

    /**
     * The sign-in API's limit on identify and code requests from one network, with a counter of
     * its own. Not with reCAPTCHA on: the first step (identify) passed it.
     */
    protected function networkLimit(Request $request): ?JsonResponse
    {
        if (ConfProvider::from(Module::USER_MGMT)->recaptcha->enabled ?? false) {
            return null;
        }
        $refusal = HourlyLimit::networkRefusal($request, 'auth-older-ip');

        return $refusal ? response()->json(['success' => false, 'message' => $refusal], 429) : null;
    }

    protected function isUnifiedFlowEnabled(): bool
    {
        return (ConfProvider::from(Module::USER_MGMT)->signin_flow ?? 'classic') === 'unified';
    }

    protected function validatedState(
        Request $request,
        ?string $flowToken,
        ?string $identifierType,
        ?string $identifier,
        ?string $deliveryChannel
    ): array|JsonResponse {
        $state = $flowToken
            ? ($this->authFlowStateService->getFlowState($request, self::FLOW_SCOPE, $flowToken) ?? [])
            : [];

        if (($state['identifier_type'] ?? null) !== $identifierType
            || ($state['identifier'] ?? null) !== $identifier
            || ($state['delivery_channel'] ?? null) !== $deliveryChannel) {
            return response()->json([
                'success' => false,
                'message' => 'Please start again from the identifier step.',
            ], 422);
        }

        return $state;
    }
}
