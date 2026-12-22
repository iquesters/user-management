<?php

namespace Iquesters\UserManagement\Services;

use Illuminate\Support\Facades\Http;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\System\Traits\Loggable;

class RecaptchaService
{
    use Loggable;

    protected $secretKey;

    protected $siteKey;

    public function __construct()
    {
        $recaptcha = ConfProvider::from(Module::USER_MGMT)->recaptcha;

        $this->secretKey = $recaptcha ? $recaptcha->secret_key : null;
        $this->siteKey = $recaptcha ? $recaptcha->site_key : null;

        // Debug logging
        static::logDebug('RecaptchaService initialized', [
            'has_secret_key' => ! empty($this->secretKey),
            'has_site_key' => ! empty($this->siteKey),
            'recaptcha_config' => $recaptcha,
        ]);
    }

    public function verify($token, $action = null, $minScore = 0.5)
    {
        static::logDebug('reCAPTCHA verification attempt', [
            'action' => $action,
            'min_score' => $minScore,
            'ip' => request()->ip(),
            'has_secret_key' => ! empty($this->secretKey),
        ]);

        // Check if reCAPTCHA is configured
        if (empty($this->secretKey)) {
            static::logWarning('reCAPTCHA secret key not configured');

            return [
                'success' => false,
                'error' => 'reCAPTCHA not configured properly',
            ];
        }

        $response = Http::asForm()->post('https://www.google.com/recaptcha/api/siteverify', [
            'secret' => $this->secretKey,
            'response' => $token,
            'remoteip' => request()->ip(),
        ]);

        $result = $response->json();

        static::logDebug('reCAPTCHA API response', $result);

        if (! $result['success']) {
            static::logWarning('reCAPTCHA verification failed', $result);

            return [
                'success' => false,
                'error' => 'reCAPTCHA verification failed',
                'details' => $result['error-codes'] ?? [],
            ];
        }

        // Check action if provided
        if ($action && isset($result['action']) && $result['action'] !== $action) {
            return [
                'success' => false,
                'error' => 'Action mismatch',
                'expected' => $action,
                'actual' => $result['action'],
            ];
        }

        // Check score
        $score = $result['score'] ?? 0;
        if ($score < $minScore) {
            return [
                'success' => false,
                'error' => 'Score too low',
                'score' => $score,
                'threshold' => $minScore,
            ];
        }

        return [
            'success' => true,
            'score' => $score,
            'action' => $result['action'] ?? null,
        ];
    }

    public function getSiteKey()
    {
        return $this->siteKey;
    }

    /**
     * Check if reCAPTCHA is enabled and properly configured
     */
    public function isEnabled(): bool
    {
        $recaptcha = ConfProvider::from(Module::USER_MGMT)->recaptcha;

        $enabled = $recaptcha ? $recaptcha->enabled : false;
        $hasSecretKey = ! empty($this->secretKey);
        $hasSiteKey = ! empty($this->siteKey);

        static::logDebug('reCAPTCHA enabled check', [
            'enabled' => $enabled,
            'has_secret_key' => $hasSecretKey,
            'has_site_key' => $hasSiteKey,
            'is_enabled' => $enabled && $hasSecretKey && $hasSiteKey,
        ]);

        return $enabled && $hasSecretKey && $hasSiteKey;
    }
}
