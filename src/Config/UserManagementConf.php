<?php

namespace Iquesters\UserManagement\Config;

use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\BaseConf;

class UserManagementConf extends BaseConf
{
    // Inherited property of BaseConf, must initialize
    protected ?string $identifier = Module::USER_MGMT;

    // properties of this class
    protected string $auth_layout;

    protected string $app_layout;

    protected string $logo;

    protected string $default_user_role;

    protected string $default_auth_route;

    protected bool $organisation_needed;

    protected string $signin_identifier;

    protected string $signin_flow;

    // Which form the auth pages render: schema (default) | classic | both.
    // @deprecated since 2.7: 'classic' and 'both' (the hand-written Blade forms); removed in 3.0.
    protected string $auth_form_type;

    /** People must agree to the Terms and the Privacy policy (sign-up, and again when terms_version changes). */
    protected bool $terms_required;

    /** Version of the platform's Terms / Privacy policy (e.g. its date). Changing it asks everyone to agree again. */
    protected string $terms_version;

    /**
     * App store review: an account the store's reviewer signs in with, without a real
     * code being sent (app sign-in API). Identifier = an email or phone; code = what
     * the reviewer types. Both empty (the default): off. Turn it off once approved.
     */
    protected string $app_review_identifier;

    protected string $app_review_code;

    /**
     * Sign-in: a mobile number typed without "+" (and sent without a country code) is
     * read as a number of this country code, e.g. "+91". Empty (the default): kept as
     * typed, as before. A number typed with "+" always keeps its own code.
     */
    protected string $default_dial_code;

    /**
     * Deleting an account: how many days it waits before it is wiped. Signing in during the
     * wait and choosing "Keep my account" cancels it (Support\AccountDeletion).
     */
    protected int $account_deletion_days;

    /** Sign-in tokens (the app's, the website's API token) end after this many days without use (0: never). */
    protected int $token_idle_days;

    /** The records of sign-in codes (email or mobile, IP address, device) are deleted after this many days (0: never). */
    protected int $sign_in_code_keep_days;

    /**
     * Sign-in codes, per hour (0: no limit). The website's pages pass reCAPTCHA (when it is
     * on); requests from anywhere else (the apps, and scripts posing as them) don't, so they
     * have limits of their own:
     * - codes_per_address_hourly: codes one email or mobile is sent (from anywhere);
     * - app_sign_in_per_ip_hourly: identify and code requests from one network;
     * - app_whatsapp_codes_hourly: WhatsApp codes (paid per message) for all of them together.
     */
    protected int $codes_per_address_hourly;

    protected int $app_sign_in_per_ip_hourly;

    protected int $app_whatsapp_codes_hourly;

    /**
     * Sign-in calls (identify, ask for a code, enter it, Google) one address may make in a
     * minute. A website that asks for all its visitors comes from one address.
     */
    protected int $sign_in_requests_per_minute;

        protected RecaptchaConf $recaptcha;

    protected SocialLoginConf $social_login;

    protected WhatsAppLoginConf $whatsapp_login;

    protected RegistrationFieldsConf $registration_fields;

    protected function prepareDefault(BaseConf $default_values)
    {
        $default_values->auth_layout = 'usermanagement::layouts.package';
        $default_values->app_layout = 'usermanagement::layouts.app';
        $default_values->logo = 'img/logo.png';
        $default_values->default_user_role = 'user';
        $default_values->default_auth_route = 'dashboard';
        $default_values->organisation_needed = false;
        $default_values->signin_identifier = 'email';
        $default_values->signin_flow = 'classic';
        // Form schemas. The hand-written forms ('classic', 'both') are deprecated, removed in 3.0.
        $default_values->auth_form_type = 'schema';

        $default_values->terms_required = true;
        $default_values->terms_version = '2026-11-25';

        $default_values->app_review_identifier = '';
        $default_values->app_review_code = '';

        $default_values->default_dial_code = '';

        $default_values->account_deletion_days = 30;
        $default_values->token_idle_days = 90;
        $default_values->sign_in_code_keep_days = 180;

        $default_values->codes_per_address_hourly = 5;
        $default_values->app_sign_in_per_ip_hourly = 60;
        $default_values->app_whatsapp_codes_hourly = 300;
        $default_values->sign_in_requests_per_minute = 1000;

        $default_values->recaptcha = new RecaptchaConf;
        $default_values->recaptcha->prepareDefault($default_values->recaptcha);

        $default_values->social_login = new SocialLoginConf;
        $default_values->social_login->prepareDefault($default_values->social_login);

        $default_values->whatsapp_login = new WhatsAppLoginConf;
        $default_values->whatsapp_login->prepareDefault($default_values->whatsapp_login);

        $default_values->registration_fields = new RegistrationFieldsConf;
        $default_values->registration_fields->prepareDefault($default_values->registration_fields);
    }

    protected function rules(): array
    {
        return [
            'auth_layout' => 'required|string',
            'app_layout' => 'required|string',
            'default_user_role' => 'required|string',
            'default_auth_route' => 'required|string',
            'signin_identifier' => 'in:email,phone',
            'signin_flow' => 'in:classic,unified',
            'auth_form_type' => 'in:classic,schema,both',
            'terms_required' => 'boolean',
            'terms_version' => 'string|max:32',
            'app_review_identifier' => 'nullable|string|max:255',
            'app_review_code' => 'nullable|string|max:32',
            'default_dial_code' => 'nullable|string|regex:/^\+?\d{1,4}$/',
            'account_deletion_days' => 'integer|min:1|max:365',
            'token_idle_days' => 'integer|min:0|max:3650',
            'sign_in_code_keep_days' => 'integer|min:0|max:3650',
            'codes_per_address_hourly' => 'integer|min:0|max:1000',
            'app_sign_in_per_ip_hourly' => 'integer|min:0|max:100000',
            'app_whatsapp_codes_hourly' => 'integer|min:0|max:1000000',
            'sign_in_requests_per_minute' => 'integer|min:20|max:100000',
        ];
    }
}
