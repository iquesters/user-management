<?php

namespace Iquesters\UserManagement\Services;

use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\UserManagement\Contracts\OtpSender;
use Iquesters\UserManagement\Support\SignInCodeEmail;

class EmailOtpSender implements OtpSender
{
    use Loggable;

    /**
     * @return array<string, mixed>
     */
    public function sendOtp(string $identifier, string $otp, array $context = []): array
    {
        $resolver = app(IdentifierResolverService::class);

        static::logDebug('Dispatching email OTP message.', [
            'auth_method' => 'email_otp',
            'operation' => 'send_otp',
            'masked_identifier' => $resolver->maskIdentifier('email', $identifier),
            'otp_attempt_id' => $context['otp_attempt_id'] ?? null,
            'user_id' => $context['user_id'] ?? null,
        ]);

        try {
            // The app's "Sign-in code" email (notifications template when installed, else built in).
            // A code confirming an email, or for downloading one's data, says so (OtpService::forVerifying(), forDataDownload()).
            SignInCodeEmail::send($identifier, $otp, isset($context['user_id']) ? (int) $context['user_id'] : null, (string) ($context['purpose'] ?? 'sign_in'));
        } catch (\Throwable $throwable) {
            static::logError('Email OTP delivery failed.', [
                'auth_method' => 'email_otp',
                'operation' => 'send_otp',
                'masked_identifier' => $resolver->maskIdentifier('email', $identifier),
                'otp_attempt_id' => $context['otp_attempt_id'] ?? null,
                'user_id' => $context['user_id'] ?? null,
                'error' => $throwable->getMessage(),
            ]);

            throw $throwable;
        }

        static::logDebug('Email OTP delivery dispatched successfully.', [
            'auth_method' => 'email_otp',
            'operation' => 'send_otp',
            'masked_identifier' => $resolver->maskIdentifier('email', $identifier),
            'otp_attempt_id' => $context['otp_attempt_id'] ?? null,
            'user_id' => $context['user_id'] ?? null,
        ]);

        return [
            'provider_message_id' => null,
            'delivery_status' => 'sent',
        ];
    }
}
