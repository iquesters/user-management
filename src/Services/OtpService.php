<?php

namespace Iquesters\UserManagement\Services;

use Iquesters\Foundation\Support\Author;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\UserManagement\Contracts\OtpSender;
use Iquesters\UserManagement\Contracts\WhatsAppOtpSender;
use Iquesters\UserManagement\Models\OtpAttempt;
use Iquesters\UserManagement\Support\EmailProof;

class OtpService
{
    use Loggable;

    /**
     * The codes one address may get from anywhere: this many times its limit per network, so
     * someone else asking for a person's codes can't use up all of them.
     */
    public const ADDRESS_ANYWHERE_TIMES = 3;

    public function __construct(
        protected IdentifierResolverService $identifierResolverService,
        protected PhoneNumberService $phoneNumberService
    ) {}

    /**
     * @return array{success:bool,message:string,cooldown_seconds:int}
     */
    public function sendLoginOtp(
        string $identifierType,
        string $identifierValue,
        string $deliveryChannel,
        ?string $requestIp = null,
        ?string $userAgent = null
    ): array {
        $config = $this->otpConfig();
        $normalizedIdentifier = $this->normalizeIdentifier($identifierType, $identifierValue);
        $maskedIdentifier = $this->identifierResolverService->maskIdentifier($identifierType, $normalizedIdentifier);
        $cooldownSeconds = (int) ($config->resend_cooldown_seconds ?? 60);
        $genericResponse = [
            'success' => true,
            'message' => $deliveryChannel === 'email'
                ? 'If this email address is registered, a verification code has been sent.'
                : 'If this WhatsApp number is registered, a verification code has been sent.',
            'cooldown_seconds' => $cooldownSeconds,
        ];

        static::logDebug('Processing OTP send request for login.', [
            'auth_method' => $deliveryChannel.'_otp',
            'operation' => 'send_otp',
            'identifier_type' => $identifierType,
            'delivery_channel' => $deliveryChannel,
            'masked_identifier' => $maskedIdentifier,
            'request_ip' => $requestIp,
        ]);

        if (! $this->isChannelEnabled($deliveryChannel)) {
            static::logWarning('OTP send attempted while delivery channel is disabled.', [
                'auth_method' => $deliveryChannel.'_otp',
                'operation' => 'send_otp',
                'identifier_type' => $identifierType,
                'delivery_channel' => $deliveryChannel,
                'masked_identifier' => $maskedIdentifier,
            ]);

            return [
                'success' => false,
                'message' => ucfirst($deliveryChannel).' login is currently unavailable.',
                'cooldown_seconds' => $cooldownSeconds,
            ];
        }

        if ($normalizedIdentifier === '') {
            static::logWarning('OTP send request rejected because identifier normalization failed.', [
                'auth_method' => $deliveryChannel.'_otp',
                'operation' => 'send_otp',
                'identifier_type' => $identifierType,
                'delivery_channel' => $deliveryChannel,
                'request_ip' => $requestIp,
            ]);

            return $genericResponse;
        }

        $user = $this->identifierResolverService->findUserByIdentifier($identifierType, $normalizedIdentifier);

        static::logDebug('Resolved login OTP user lookup.', [
            'auth_method' => $deliveryChannel.'_otp',
            'operation' => 'send_otp',
            'identifier_type' => $identifierType,
            'delivery_channel' => $deliveryChannel,
            'masked_identifier' => $maskedIdentifier,
            'user_found' => $user !== null,
            'user_id' => $user?->id,
        ]);

        if (! $user) {
            return $genericResponse;
        }

        return $this->dispatchOtp(
            identifierType: $identifierType,
            identifierValue: $normalizedIdentifier,
            deliveryChannel: $deliveryChannel,
            requestIp: $requestIp,
            userAgent: $userAgent,
            authOperation: 'send_otp',
            successMessage: $genericResponse['message'],
            failureMessage: 'Unable to send the verification code right now.',
            genericResponse: $genericResponse,
            user: $user
        );
    }

    /**
     * @return array{success:bool,message:string,cooldown_seconds:int}
     */
    public function resendLoginOtp(
        string $identifierType,
        string $identifierValue,
        string $deliveryChannel,
        ?string $requestIp = null,
        ?string $userAgent = null
    ): array {
        static::logDebug('Processing OTP resend request for login.', [
            'auth_method' => $deliveryChannel.'_otp',
            'operation' => 'resend_otp',
            'identifier_type' => $identifierType,
            'delivery_channel' => $deliveryChannel,
            'masked_identifier' => $this->identifierResolverService->maskIdentifier($identifierType, $identifierValue),
            'request_ip' => $requestIp,
        ]);

        return $this->sendLoginOtp($identifierType, $identifierValue, $deliveryChannel, $requestIp, $userAgent);
    }

    /**
     * @return array{success:bool,message:string,cooldown_seconds:int}
     */
    public function sendRegistrationOtp(
        string $identifierType,
        string $identifierValue,
        string $deliveryChannel,
        ?string $requestIp = null,
        ?string $userAgent = null
    ): array {
        $config = $this->otpConfig();
        $cooldownSeconds = (int) ($config->resend_cooldown_seconds ?? 60);
        $normalizedIdentifier = $this->normalizeIdentifier($identifierType, $identifierValue);
        $maskedIdentifier = $this->identifierResolverService->maskIdentifier($identifierType, $normalizedIdentifier);
        $genericResponse = [
            'success' => true,
            'message' => $deliveryChannel === 'email'
                ? 'If verification can continue for this email address, a verification code has been sent.'
                : 'If verification can continue for this WhatsApp number, a verification code has been sent.',
            'cooldown_seconds' => $cooldownSeconds,
        ];

        static::logDebug('Processing OTP send request for registration.', [
            'auth_method' => $deliveryChannel.'_otp',
            'operation' => 'send_register_otp',
            'identifier_type' => $identifierType,
            'delivery_channel' => $deliveryChannel,
            'masked_identifier' => $maskedIdentifier,
            'request_ip' => $requestIp,
        ]);

        if (! $this->isChannelEnabled($deliveryChannel)) {
            return [
                'success' => false,
                'message' => ucfirst($deliveryChannel).' registration is currently unavailable.',
                'cooldown_seconds' => $cooldownSeconds,
            ];
        }

        if ($normalizedIdentifier === '') {
            return $genericResponse;
        }

        return $this->dispatchOtp(
            identifierType: $identifierType,
            identifierValue: $normalizedIdentifier,
            deliveryChannel: $deliveryChannel,
            requestIp: $requestIp,
            userAgent: $userAgent,
            authOperation: 'send_register_otp',
            successMessage: $genericResponse['message'],
            failureMessage: 'Unable to send the verification code right now.',
            genericResponse: $genericResponse,
            user: $this->identifierResolverService->findUserByIdentifier($identifierType, $normalizedIdentifier)
        );
    }

    /**
     * @return array{success:bool,message:string,user:?Model}
     */
    public function verifyLoginOtp(
        string $identifierType,
        string $identifierValue,
        string $deliveryChannel,
        string $otp,
        ?string $requestIp = null
    ): array {
        $challengeResult = $this->verifyOtpChallenge($identifierType, $identifierValue, $deliveryChannel, $otp, $requestIp);

        if (! $challengeResult['success']) {
            return [
                'success' => false,
                'message' => $challengeResult['message'],
                'user' => null,
            ];
        }

        $user = $this->identifierResolverService->findUserByIdentifier($identifierType, $challengeResult['normalized_identifier']);

        if (! $user) {
            static::logError('OTP verification succeeded but no matching user was found for login.', [
                'auth_method' => $deliveryChannel.'_otp',
                'operation' => 'verify_otp',
                'identifier_type' => $identifierType,
                'delivery_channel' => $deliveryChannel,
                'masked_identifier' => $challengeResult['masked_identifier'],
                'otp_attempt_id' => $challengeResult['otp_attempt']?->id,
            ]);

            $this->hitVerificationLimiter($deliveryChannel, $requestIp);

            return [
                'success' => false,
                'message' => 'Unable to complete login for this identifier.',
                'user' => null,
            ];
        }

        if ($identifierType === 'phone' && empty($user->phone_verified_at)) {
            $user->forceFill([
                'phone_verified_at' => Carbon::now(),
            ])->save();
        }

        if ($identifierType === 'email') {
            EmailProof::proved($user);
        }

        static::logInfo('OTP verification succeeded for login.', [
            'auth_method' => $deliveryChannel.'_otp',
            'operation' => 'verify_otp',
            'identifier_type' => $identifierType,
            'delivery_channel' => $deliveryChannel,
            'masked_identifier' => $challengeResult['masked_identifier'],
            'otp_attempt_id' => $challengeResult['otp_attempt']?->id,
            'user_id' => $user->id,
        ]);

        return [
            'success' => true,
            'message' => 'Verification successful.',
            'user' => $user,
        ];
    }

    /**
     * @return array{success:bool,message:string,otp_attempt:?OtpAttempt,normalized_identifier:?string,masked_identifier:?string}
     */
    public function verifyOtpChallenge(
        string $identifierType,
        string $identifierValue,
        string $deliveryChannel,
        string $otp,
        ?string $requestIp = null
    ): array {
        $config = $this->otpConfig();
        $normalizedIdentifier = $this->normalizeIdentifier($identifierType, $identifierValue);
        $maskedIdentifier = $this->identifierResolverService->maskIdentifier($identifierType, $normalizedIdentifier);

        static::logDebug('Processing OTP verification request.', [
            'auth_method' => $deliveryChannel.'_otp',
            'operation' => 'verify_otp',
            'identifier_type' => $identifierType,
            'delivery_channel' => $deliveryChannel,
            'masked_identifier' => $maskedIdentifier,
            'request_ip' => $requestIp,
        ]);

        if (! $this->isChannelEnabled($deliveryChannel)) {
            return [
                'success' => false,
                'message' => ucfirst($deliveryChannel).' login is currently unavailable.',
                'otp_attempt' => null,
                'normalized_identifier' => null,
                'masked_identifier' => $maskedIdentifier,
            ];
        }

        if ($normalizedIdentifier === '') {
            return [
                'success' => false,
                'message' => 'The verification code is invalid or expired.',
                'otp_attempt' => null,
                'normalized_identifier' => null,
                'masked_identifier' => $maskedIdentifier,
            ];
        }

        if ($requestIp && RateLimiter::tooManyAttempts($this->verificationLimiterKey($deliveryChannel, $requestIp), (int) $config->max_verify_failures_per_window)) {
            static::logWarning('OTP verification blocked by IP rate limit.', [
                'auth_method' => $deliveryChannel.'_otp',
                'operation' => 'verify_otp',
                'identifier_type' => $identifierType,
                'delivery_channel' => $deliveryChannel,
                'masked_identifier' => $maskedIdentifier,
                'request_ip' => $requestIp,
            ]);

            return [
                'success' => false,
                'message' => 'Too many verification attempts. Please wait and try again.',
                'otp_attempt' => null,
                'normalized_identifier' => $normalizedIdentifier,
                'masked_identifier' => $maskedIdentifier,
            ];
        }

        return DB::transaction(function () use ($identifierType, $normalizedIdentifier, $deliveryChannel, $otp, $requestIp, $maskedIdentifier) {
            $otpAttempt = $this->ofPurpose(OtpAttempt::query())
                ->where('identifier_type', $identifierType)
                ->where('identifier_value', $normalizedIdentifier)
                ->where('delivery_channel', $deliveryChannel)
                ->where('status', 'active')
                ->lockForUpdate()
                ->latest('id')
                ->first();

            if (! $otpAttempt) {
                static::logWarning('OTP verification failed because no active attempt was found.', [
                    'auth_method' => $deliveryChannel.'_otp',
                    'operation' => 'verify_otp',
                    'identifier_type' => $identifierType,
                    'delivery_channel' => $deliveryChannel,
                    'masked_identifier' => $maskedIdentifier,
                ]);

                $this->hitVerificationLimiter($deliveryChannel, $requestIp);

                return [
                    'success' => false,
                    'message' => 'The verification code is invalid or expired.',
                    'otp_attempt' => null,
                    'normalized_identifier' => $normalizedIdentifier,
                    'masked_identifier' => $maskedIdentifier,
                ];
            }

            if ($otpAttempt->expires_at && $otpAttempt->expires_at->isPast()) {
                $otpAttempt->forceFill(['status' => 'expired'])->save();

                static::logInfo('OTP verification rejected because the code expired.', [
                    'auth_method' => $deliveryChannel.'_otp',
                    'operation' => 'verify_otp',
                    'identifier_type' => $identifierType,
                    'delivery_channel' => $deliveryChannel,
                    'masked_identifier' => $maskedIdentifier,
                    'otp_attempt_id' => $otpAttempt->id,
                ]);

                $this->hitVerificationLimiter($deliveryChannel, $requestIp);

                return [
                    'success' => false,
                    'message' => 'The verification code is invalid or expired.',
                    'otp_attempt' => null,
                    'normalized_identifier' => $normalizedIdentifier,
                    'masked_identifier' => $maskedIdentifier,
                ];
            }

            if ($otpAttempt->consumed_at !== null) {
                static::logWarning('OTP verification rejected because the code was already consumed.', [
                    'auth_method' => $deliveryChannel.'_otp',
                    'operation' => 'verify_otp',
                    'identifier_type' => $identifierType,
                    'delivery_channel' => $deliveryChannel,
                    'masked_identifier' => $maskedIdentifier,
                    'otp_attempt_id' => $otpAttempt->id,
                ]);

                $this->hitVerificationLimiter($deliveryChannel, $requestIp);

                return [
                    'success' => false,
                    'message' => 'The verification code is invalid or expired.',
                    'otp_attempt' => null,
                    'normalized_identifier' => $normalizedIdentifier,
                    'masked_identifier' => $maskedIdentifier,
                ];
            }

            if ($otpAttempt->attempt_count >= $otpAttempt->max_attempts) {
                $otpAttempt->forceFill(['status' => 'locked'])->save();

                static::logWarning('OTP verification rejected because max attempts were exceeded.', [
                    'auth_method' => $deliveryChannel.'_otp',
                    'operation' => 'verify_otp',
                    'identifier_type' => $identifierType,
                    'delivery_channel' => $deliveryChannel,
                    'masked_identifier' => $maskedIdentifier,
                    'otp_attempt_id' => $otpAttempt->id,
                ]);

                $this->hitVerificationLimiter($deliveryChannel, $requestIp);

                return [
                    'success' => false,
                    'message' => 'The verification code is invalid or expired.',
                    'otp_attempt' => null,
                    'normalized_identifier' => $normalizedIdentifier,
                    'masked_identifier' => $maskedIdentifier,
                ];
            }

            if (! Hash::check($otp, $otpAttempt->code_hash)) {
                $attemptCount = $otpAttempt->attempt_count + 1;
                $otpAttempt->forceFill(['attempt_count' => $attemptCount])->save();
                $this->hitVerificationLimiter($deliveryChannel, $requestIp);

                static::logInfo('OTP verification rejected because the provided code did not match.', [
                    'auth_method' => $deliveryChannel.'_otp',
                    'operation' => 'verify_otp',
                    'identifier_type' => $identifierType,
                    'delivery_channel' => $deliveryChannel,
                    'masked_identifier' => $maskedIdentifier,
                    'otp_attempt_id' => $otpAttempt->id,
                    'attempt_count' => $attemptCount,
                ]);

                return [
                    'success' => false,
                    'message' => 'The verification code is invalid or expired.',
                    'otp_attempt' => null,
                    'normalized_identifier' => $normalizedIdentifier,
                    'masked_identifier' => $maskedIdentifier,
                ];
            }

            $otpAttempt->forceFill([
                'attempt_count' => $otpAttempt->attempt_count + 1,
                'status' => 'consumed',
                'consumed_at' => now(),
            ])->save();

            static::logInfo('OTP verification challenge succeeded.', [
                'auth_method' => $deliveryChannel.'_otp',
                'operation' => 'verify_otp',
                'identifier_type' => $identifierType,
                'delivery_channel' => $deliveryChannel,
                'masked_identifier' => $maskedIdentifier,
                'otp_attempt_id' => $otpAttempt->id,
            ]);

            return [
                'success' => true,
                'message' => 'Verification successful.',
                'otp_attempt' => $otpAttempt,
                'normalized_identifier' => $normalizedIdentifier,
                'masked_identifier' => $maskedIdentifier,
            ];
        });
    }

    public function findUserByPhone(string $phone): ?Model
    {
        return $this->identifierResolverService->findUserByIdentifier('phone', $phone);
    }

    protected function normalizeIdentifier(string $identifierType, string $identifierValue): string
    {
        return $identifierType === 'email'
            ? $this->identifierResolverService->normalizeEmail($identifierValue)
            : $this->identifierResolverService->normalizePhone($identifierValue);
    }

    /**
     * @param  array{success:bool,message:string,cooldown_seconds:int}  $genericResponse
     * @return array{success:bool,message:string,cooldown_seconds:int,limited?:bool,sent?:bool}
     *   sent: a code really went out now (not within the cooldown of the last one, not limited).
     *   limited: a send limit stopped it (nothing was sent). Sign-in still answers as if sent, so
     *   it can't tell who has an account; a signed-in person's own check says so (AccountMerge).
     */
    protected function dispatchOtp(
        string $identifierType,
        string $identifierValue,
        string $deliveryChannel,
        ?string $requestIp,
        ?string $userAgent,
        string $authOperation,
        string $successMessage,
        string $failureMessage,
        array $genericResponse,
        ?Model $user = null
    ): array {
        $config = $this->otpConfig();
        $maskedIdentifier = $this->identifierResolverService->maskIdentifier($identifierType, $identifierValue);
        $cooldownSeconds = (int) ($config->resend_cooldown_seconds ?? 60);

        if ($this->isPerIdentifierRateLimited($deliveryChannel, $identifierType, $identifierValue, (int) $config->max_send_per_hour, $requestIp)) {
            static::logWarning('OTP send blocked by per-identifier rate limit.', [
                'auth_method' => $deliveryChannel.'_otp',
                'operation' => $authOperation,
                'identifier_type' => $identifierType,
                'delivery_channel' => $deliveryChannel,
                'masked_identifier' => $maskedIdentifier,
                'user_id' => $user?->id,
            ]);

            return $genericResponse + ['limited' => true];
        }

        if ($requestIp && $this->isPerIpRateLimited($deliveryChannel, $requestIp, (int) $config->max_send_per_hour)) {
            static::logWarning('OTP send blocked by per-IP rate limit.', [
                'auth_method' => $deliveryChannel.'_otp',
                'operation' => $authOperation,
                'identifier_type' => $identifierType,
                'delivery_channel' => $deliveryChannel,
                'masked_identifier' => $maskedIdentifier,
                'user_id' => $user?->id,
                'request_ip' => $requestIp,
            ]);

            return $genericResponse + ['limited' => true];
        }

        if ($this->isGlobalRateLimited($deliveryChannel, (int) $config->max_global_sends_per_hour)) {
            static::logWarning('OTP send blocked by global send cap.', [
                'auth_method' => $deliveryChannel.'_otp',
                'operation' => $authOperation,
                'identifier_type' => $identifierType,
                'delivery_channel' => $deliveryChannel,
                'masked_identifier' => $maskedIdentifier,
                'user_id' => $user?->id,
            ]);

            return $genericResponse + ['limited' => true];
        }

        $latestActiveAttempt = $this->ofPurpose(OtpAttempt::query())
            ->where('identifier_type', $identifierType)
            ->where('identifier_value', $identifierValue)
            ->where('delivery_channel', $deliveryChannel)
            ->where('status', 'active')
            ->latest('id')
            ->first();

        if ($latestActiveAttempt && $latestActiveAttempt->last_sent_at?->gt(now()->subSeconds($cooldownSeconds))) {
            static::logInfo('OTP send suppressed by resend cooldown.', [
                'auth_method' => $deliveryChannel.'_otp',
                'operation' => $authOperation,
                'identifier_type' => $identifierType,
                'delivery_channel' => $deliveryChannel,
                'masked_identifier' => $maskedIdentifier,
                'user_id' => $user?->id,
                'otp_attempt_id' => $latestActiveAttempt->id,
            ]);

            return [
                'success' => true,
                'message' => $successMessage,
                'cooldown_seconds' => $cooldownSeconds,
            ];
        }

        $this->ofPurpose(OtpAttempt::query())
            ->where('identifier_type', $identifierType)
            ->where('identifier_value', $identifierValue)
            ->where('delivery_channel', $deliveryChannel)
            ->where('status', 'active')
            ->update([
                'status' => 'superseded',
            ]);

        $otp = $this->generateOtp((int) $config->otp_length);
        $now = now();
        $otpAttempt = OtpAttempt::create([
            'created_by' => Author::current(),
            'updated_by' => Author::current(),
            'identifier_type' => $identifierType,
            'identifier_value' => $identifierValue,
            'delivery_channel' => $deliveryChannel,
            'code_hash' => Hash::make($otp),
            'expires_at' => $now->copy()->addMinutes((int) $config->otp_ttl_minutes),
            'attempt_count' => 0,
            'max_attempts' => (int) $config->max_attempts,
            'last_sent_at' => $now,
            'request_ip' => $requestIp !== null && $requestIp !== '' ? substr((string) $requestIp, 0, 45) : null,
            'user_agent' => $userAgent !== null && $userAgent !== '' ? substr((string) $userAgent, 0, 1000) : null,
            'delivery_status' => 'queued',
            'delivery_status_updated_at' => $now,
            'status' => 'active',
        ]);
        // Before it is sent: from the first moment it works only for what it was asked for.
        if ($this->boundTo !== null) {
            $otpAttempt->setMeta(self::BOUND_TO, $this->boundTo);
        }

        static::logDebug('Created OTP attempt.', [
            'auth_method' => $deliveryChannel.'_otp',
            'operation' => $authOperation,
            'identifier_type' => $identifierType,
            'delivery_channel' => $deliveryChannel,
            'masked_identifier' => $maskedIdentifier,
            'user_id' => $user?->id,
            'otp_attempt_id' => $otpAttempt->id,
        ]);

        try {
            $deliveryResult = $this->resolveSender($deliveryChannel)->sendOtp($identifierValue, $otp, [
                'otp_attempt_id' => $otpAttempt->id,
                'user_id' => $user?->id,
                'delivery_channel' => $deliveryChannel,
                'identifier_type' => $identifierType,
                'template_name' => $this->otpConfig()->verify_template_name ?? 'login_verification',
                'purpose' => $this->purpose,
            ]);

            $otpAttempt->forceFill([
                'provider_message_id' => ($deliveryResult['provider_message_id'] ?? '') !== '' ? substr((string) $deliveryResult['provider_message_id'], 0, 191) : null,
                'delivery_status' => (string) ($deliveryResult['delivery_status'] ?? 'sent'),
                'delivery_status_updated_at' => now(),
            ])->save();

            $this->hitSendRateLimiters($deliveryChannel, $identifierType, $identifierValue, $requestIp);

            static::logInfo('OTP delivery dispatched successfully.', [
                'auth_method' => $deliveryChannel.'_otp',
                'operation' => $authOperation,
                'identifier_type' => $identifierType,
                'delivery_channel' => $deliveryChannel,
                'masked_identifier' => $maskedIdentifier,
                'user_id' => $user?->id,
                'otp_attempt_id' => $otpAttempt->id,
                'provider_message_id' => $otpAttempt->provider_message_id,
                'delivery_status' => $otpAttempt->delivery_status,
            ]);
        } catch (\Throwable $throwable) {
            $otpAttempt->forceFill(['status' => 'failed', 'delivery_status' => 'failed', 'delivery_status_updated_at' => now()])->save();

            static::logError('OTP delivery failed.', [
                'auth_method' => $deliveryChannel.'_otp',
                'operation' => $authOperation,
                'identifier_type' => $identifierType,
                'delivery_channel' => $deliveryChannel,
                'masked_identifier' => $maskedIdentifier,
                'user_id' => $user?->id,
                'otp_attempt_id' => $otpAttempt->id,
                'error' => $throwable->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => $failureMessage,
                'cooldown_seconds' => $cooldownSeconds,
            ];
        }

        return [
            'success' => true,
            'message' => $successMessage,
            'cooldown_seconds' => $cooldownSeconds,
            'sent' => true,
        ];
    }

    protected function resolveSender(string $deliveryChannel): OtpSender
    {
        return match ($deliveryChannel) {
            'whatsapp' => app(WhatsAppOtpSender::class),
            'email' => app(EmailOtpSender::class),
            default => throw new \InvalidArgumentException('Unsupported OTP delivery channel: '.$deliveryChannel),
        };
    }

    protected function otpConfig()
    {
        return ConfProvider::from(Module::USER_MGMT)->whatsapp_login;
    }

    /** Meta of a code that works only for one purpose of one person ("data_download:12"). */
    private const BOUND_TO = 'bound_to';

    /** What the codes this service sends are for: 'sign_in', 'verify' (an email added to an account) or 'data_download'. */
    private string $purpose = 'sign_in';

    /** The same service, its codes worded as confirming an email added to an account. */
    public function forVerifying(): static
    {
        $copy = clone $this;
        $copy->purpose = 'verify';

        return $copy;
    }

    /** Null: a code to sign in or to confirm an address; else the only thing it works for (BOUND_TO). */
    private ?string $boundTo = null;

    /**
     * The same service for the code that lets this person download their data: it works for
     * nothing else and nobody else, and no other code works for it.
     */
    public function forDataDownload(Model $user): static
    {
        $copy = clone $this;
        $copy->purpose = 'data_download';
        $copy->boundTo = 'data_download:'.$user->getKey();

        return $copy;
    }

    /** Only the codes made for what this service is for now. */
    private function ofPurpose(Builder $attempts): Builder
    {
        return $this->boundTo === null
            ? $attempts->whereDoesntHave('metas', fn ($meta) => $meta->where('meta_key', self::BOUND_TO))
            : $attempts->whereHas('metas', fn ($meta) => $meta->where('meta_key', self::BOUND_TO)->where('meta_value', $this->boundTo));
    }

    /** Whether codes can be sent this way just now (email always; WhatsApp when switched on). */
    public function canSendBy(string $deliveryChannel): bool
    {
        return $this->isChannelEnabled($deliveryChannel);
    }

    protected function isChannelEnabled(string $deliveryChannel): bool
    {
        if ($deliveryChannel === 'email') {
            return true;
        }

        return (bool) ($this->otpConfig()->enabled ?? false);
    }

    protected function generateOtp(int $length): string
    {
        $maxDigits = max($length, 4);
        $min = 10 ** ($maxDigits - 1);
        $max = (10 ** $maxDigits) - 1;

        return (string) random_int($min, $max);
    }

    /** So many codes for one address from one network; from anywhere, ADDRESS_ANYWHERE_TIMES as many. */
    protected function isPerIdentifierRateLimited(string $deliveryChannel, string $identifierType, string $identifierValue, int $maxAttempts, ?string $requestIp = null): bool
    {
        $anywhere = $this->perIdentifierLimiterKey($deliveryChannel, $identifierType, $identifierValue);

        return RateLimiter::tooManyAttempts($anywhere, $maxAttempts * self::ADDRESS_ANYWHERE_TIMES)
            || RateLimiter::tooManyAttempts($anywhere.':from:'.$requestIp, $maxAttempts);
    }

    protected function isPerIpRateLimited(string $deliveryChannel, string $requestIp, int $maxAttempts): bool
    {
        return RateLimiter::tooManyAttempts($this->perIpLimiterKey($deliveryChannel, $requestIp), $maxAttempts);
    }

    protected function isGlobalRateLimited(string $deliveryChannel, int $maxAttempts): bool
    {
        return RateLimiter::tooManyAttempts($this->globalLimiterKey($deliveryChannel), $maxAttempts);
    }

    protected function hitSendRateLimiters(string $deliveryChannel, string $identifierType, string $identifierValue, ?string $requestIp): void
    {
        $decaySeconds = 3600;
        $address = $this->perIdentifierLimiterKey($deliveryChannel, $identifierType, $identifierValue);
        RateLimiter::hit($address, $decaySeconds);
        RateLimiter::hit($address.':from:'.$requestIp, $decaySeconds);
        RateLimiter::hit($this->globalLimiterKey($deliveryChannel), $decaySeconds);

        if ($requestIp) {
            RateLimiter::hit($this->perIpLimiterKey($deliveryChannel, $requestIp), $decaySeconds);
        }
    }

    protected function hitVerificationLimiter(string $deliveryChannel, ?string $requestIp): void
    {
        if ($requestIp) {
            RateLimiter::hit($this->verificationLimiterKey($deliveryChannel, $requestIp), 3600);
        }
    }

    protected function perIdentifierLimiterKey(string $deliveryChannel, string $identifierType, string $identifierValue): string
    {
        $identifierKey = $identifierType === 'phone'
            ? ltrim($this->phoneNumberService->normalize($identifierValue), '+')
            : strtolower(trim($identifierValue));

        return 'user-management:'.$deliveryChannel.'-otp:send:'.$identifierType.':'.$identifierKey;
    }

    protected function perIpLimiterKey(string $deliveryChannel, string $requestIp): string
    {
        return 'user-management:'.$deliveryChannel.'-otp:send:ip:'.$requestIp;
    }

    protected function globalLimiterKey(string $deliveryChannel): string
    {
        return 'user-management:'.$deliveryChannel.'-otp:send:global';
    }

    protected function verificationLimiterKey(string $deliveryChannel, string $requestIp): string
    {
        return 'user-management:'.$deliveryChannel.'-otp:verify:ip:'.$requestIp;
    }
}
