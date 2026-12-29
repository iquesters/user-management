<?php

namespace Iquesters\UserManagement;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\System\Providers\BaseServiceProvider;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\UserInterface\Config\UserInterfaceConf;
use Iquesters\UserManagement\Contracts\WhatsAppOtpSender;
use Iquesters\UserManagement\Install\InstallSteps;
use Iquesters\UserManagement\Services\MetaWhatsAppOtpSender;
use Iquesters\UserManagement\Support\Assets;

/**
 * Migrations, views (usermanagement::), routes/web.php, the
 * user-management:seed command, middleware aliases and the conf are loaded by
 * BaseServiceProvider via Package\UserManagementPackageInfo. This class only
 * adds what is specific to the module.
 */
class UserManagementServiceProvider extends BaseServiceProvider
{
    use Loggable;

    public function register(): void
    {
        parent::register();

        // Meta is the only supported WhatsApp OTP delivery provider. Fail loudly on
        // anything else (blank/misconfigured included) instead of silently faking sends.
        $this->app->bind(WhatsAppOtpSender::class, function ($app) {
            $provider = strtolower(trim((string) (ConfProvider::from(Module::USER_MGMT)->whatsapp_login->delivery_provider ?? '')));

            if ($provider !== 'meta') {
                throw new \RuntimeException("Unsupported WhatsApp delivery_provider: '{$provider}'. Only 'meta' is supported.");
            }

            return $app->make(MetaWhatsAppOtpSender::class);
        });
    }

    public function boot(): void
    {
        parent::boot();

        // Uids are UUIDv7 now (foundation Support\Uid): old links with their ULIDs still work.
        \Iquesters\Foundation\Support\Uid::acceptLegacyFor('Iquesters\\UserManagement\\Http\\Controllers', '2026_12_09_000002_users_uids_to_uuid7');

        // How many sign-in calls one address may make in a minute: a setting.
        RateLimiter::for('auth-sign-in', fn (Request $request) => Limit::perMinute((int) ConfProvider::from(Module::USER_MGMT)->sign_in_requests_per_minute)->by((string) $request->ip()));

        // The sign-in code email, as an editable app message when notifications is installed.
        \Iquesters\UserManagement\Support\SignInCodeEmail::register();

        // Delete account: a form built when it is opened.
        \Iquesters\UserManagement\Support\DeleteAccountForm::register();

        // How dates and times are shown to each person (Settings → Date and time): foundation LocalTime asks here first.
        \Iquesters\UserManagement\Support\TimePreferences::register();

        // Whether an account's name is the person's own (forms prefill it; foundation PersonName asks here).
        \Iquesters\UserManagement\Support\NameConfirmation::register();
        // Whether an account's mobile is one they saved in Settings (foundation PersonPhone asks here).
        \Iquesters\UserManagement\Support\PhoneConfirmation::register();
        // The gender they keep in their profile (foundation PersonGender asks here).
        \Iquesters\UserManagement\Support\SavedGender::register();
        // The account of someone another person names, e.g. an event's crew (foundation Accounts asks here).
        \Iquesters\UserManagement\Support\InvitedAccounts::register();

        // Passwords, roles, statuses, merged and deleted accounts in the activity log.
        \Iquesters\UserManagement\Support\SecurityActivity::register();

        // Once after updating to 2.5.1: code sign-ups wrongly marked as having confirmed the guessed name.
        if ($this->app->runningInConsole()) {
            $this->commands([
                \Iquesters\UserManagement\Console\UnconfirmGuessedNames::class,
                \Iquesters\UserManagement\Console\DeleteAccounts::class,
                \Iquesters\UserManagement\Console\PruneIdleTokens::class,
                \Iquesters\UserManagement\Console\PruneSignInCodes::class,
            ]);
        }

        // Deleting an account: its emails, and the daily run that deletes those whose wait is over.
        \Iquesters\UserManagement\Support\AccountEmails::register();
        $this->callAfterResolving(\Illuminate\Console\Scheduling\Schedule::class, function ($schedule) {
            $schedule->command('user-management:delete-accounts')->dailyAt('03:30')->withoutOverlapping()->onOneServer();
            // Sign-in tokens not used for token_idle_days days end.
            $schedule->command('user-management:prune-tokens')->dailyAt('03:40')->withoutOverlapping()->onOneServer();
            // Records of sign-in codes older than sign_in_code_keep_days days go.
            $schedule->command('user-management:prune-codes')->dailyAt('03:45')->withoutOverlapping()->onOneServer();
        });

        Assets::registerRoutes();

        // Layout the auth views extend: user-interface's when installed, else ours.
        $this->app->instance('auth.layout', $this->resolveAuthLayout());

        $this->registerRecordComponents();

        // Signed-in people agree to the current Terms / Privacy policy once (Terms::required()).
        $this->app['router']->pushMiddlewareToGroup('web', \Iquesters\UserManagement\Http\Middleware\EnsureTermsAccepted::class);
        // An account waiting to be deleted sees only "Keep my account" (Support\AccountDeletion).
        $this->app['router']->pushMiddlewareToGroup('web', \Iquesters\UserManagement\Http\Middleware\EnsureAccountKept::class);

        $this->publishes([
            __DIR__.'/../resources/views/layouts/package.blade.php' => resource_path('views/vendor/usermanagement/layouts/package.blade.php'),
        ], 'user-management-config');

        // 'laravel-assets' is re-published by the app after every `composer update`.
        $this->publishes([
            __DIR__.'/../public' => public_path('vendor/usermanagement'),
        ], ['laravel-assets', 'user-management-assets']);

        // composer install/update: publish Spatie/Sanctum files, patch the user model.
        $this->onPackageDiscover(fn () => InstallSteps::run());
    }

    /**
     * The Users table's record components (resources/views/records/user/):
     * "user.summary" (list rows) and "user.details" (right panel). Only with
     * iquesters/user-interface, which renders them.
     */
    private function registerRecordComponents(): void
    {
        $registry = 'Iquesters\\UserInterface\\Support\\RecordComponents';

        if (! class_exists($registry)) {
            return;
        }

        $components = $this->app->make($registry);
        $components->register('user.summary', 'usermanagement::records.user.summary', 'summary', 'User (avatar, name, email)');
        $components->register('user.details', 'usermanagement::records.user.details', 'details', 'User details with roles');
    }

    private function resolveAuthLayout(): string
    {
        if (class_exists(UserInterfaceConf::class)) {
            try {
                return ConfProvider::from(Module::USER_INFE)->auth_layout;
            } catch (\Throwable $e) {
                static::logWarning('Falling back to the user-management auth layout: '.$e->getMessage());
            }
        }

        return ConfProvider::from(Module::USER_MGMT)->auth_layout;
    }

    /* Asset URLs, kept here because views call them on the provider. */

    public static function getLogoUrl(): string
    {
        return Assets::logoUrl();
    }

    public static function getCssUrl(string $file = 'css/app.css'): string
    {
        return Assets::url($file);
    }

    public static function getJsUrl(string $file = 'js/app.js'): string
    {
        return Assets::url($file);
    }
}
