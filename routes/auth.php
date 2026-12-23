<?php

use Illuminate\Support\Facades\Route;
use Iquesters\UserManagement\Http\Controllers\AccountContactController;
use Iquesters\UserManagement\Http\Controllers\Auth\AccountDeletionController;
use Iquesters\UserManagement\Http\Controllers\Auth\AuthenticatedSessionController;
use Iquesters\UserManagement\Http\Controllers\Auth\ConfirmablePasswordController;
use Iquesters\UserManagement\Http\Controllers\Auth\EmailVerificationNotificationController;
use Iquesters\UserManagement\Http\Controllers\Auth\EmailVerificationPromptController;
use Iquesters\UserManagement\Http\Controllers\Auth\GoogleController;
use Iquesters\UserManagement\Http\Controllers\Auth\NewPasswordController;
use Iquesters\UserManagement\Http\Controllers\Auth\PasswordController;
use Iquesters\UserManagement\Http\Controllers\Auth\PasswordResetLinkController;
use Iquesters\UserManagement\Http\Controllers\Auth\RegisteredUserController;
use Iquesters\UserManagement\Http\Controllers\Auth\SetupController;
use Iquesters\UserManagement\Http\Controllers\Auth\TermsController;
use Iquesters\UserManagement\Http\Controllers\Auth\UnifiedAuthController;
use Iquesters\UserManagement\Http\Controllers\Auth\VerifyEmailController;
use Iquesters\UserManagement\Http\Controllers\DashboardController;
use Iquesters\UserManagement\Http\Controllers\MediaController;
use Iquesters\UserManagement\Http\Controllers\ProfileController;
use Iquesters\UserManagement\Http\Middleware\RequireSetup;

Route::middleware('web')->group(function () {

    // How to delete an account (public: the app stores ask for it). Signed in: to Settings.
    Route::get('delete-account', [AccountDeletionController::class, 'info'])->name('account.delete.info');

    // A profile picture for the apps and the attendee website (no session there): only through
    // the signed link the sign-in API gives (User::pictureUrl), so names can't be tried.
    Route::get('/profile-picture/{filename}/shared', [MediaController::class, 'picture'])
        ->where('filename', '[A-Za-z0-9._-]+')->middleware('signed')->name('profile.picture.shared');

    Route::middleware('guest')->group(function () {

        Route::get('/setup', [SetupController::class, 'show'])->name('ui.setup');
        Route::post('/setup', [SetupController::class, 'store'])->name('ui.setup.store');
    });

    // Everything below is unreachable until the first-run setup is submitted.
    Route::middleware(['guest', RequireSetup::class])->group(function () {

        // Register & Login
        Route::get('register', [RegisteredUserController::class, 'create'])->name('register');
        Route::post('register', [RegisteredUserController::class, 'store']);

        Route::get('login', [AuthenticatedSessionController::class, 'create'])->name('login');
        Route::post('login', [AuthenticatedSessionController::class, 'store']);
        Route::get('auth/unified', [UnifiedAuthController::class, 'show'])->name('auth.unified');
        Route::get('auth/unified/country', [UnifiedAuthController::class, 'country'])->name('auth.unified.country');
        // @deprecated since 2.7, removed in 3.0: the older sign-in page's steps (still used by
        // sites on it, e.g. the alumni app). New sign-in: /api/user-management/v1/auth/*.
        // Both run the same Services\SignIn\SignInService.
        Route::post('auth/identify', [UnifiedAuthController::class, 'identify'])->name('auth.unified.identify');
        Route::post('auth/otp/send', [UnifiedAuthController::class, 'sendOtp'])->name('auth.unified.otp.send');
        Route::post('auth/otp/verify', [UnifiedAuthController::class, 'verifyOtp'])->name('auth.unified.otp.verify');
        Route::post('auth/otp/resend', [UnifiedAuthController::class, 'resendOtp'])->name('auth.unified.otp.resend');
        Route::post('auth/register/complete', [UnifiedAuthController::class, 'completeRegistration'])->name('auth.unified.register.complete');

        // Forgot/Reset Password
        Route::get('forgot-password', [PasswordResetLinkController::class, 'create'])->name('password.request');
        Route::post('forgot-password', [PasswordResetLinkController::class, 'store'])->name('password.email');
        Route::get('forgot-password/sent', [PasswordResetLinkController::class, 'sent'])->name('password.sent');
        Route::get('reset-password/{token}', [NewPasswordController::class, 'create'])->name('password.reset');
        Route::post('reset-password', [NewPasswordController::class, 'store'])->name('password.store');

        // 🔹 Google Login Routes
        Route::get('auth/google/redirect', [GoogleController::class, 'google_redirect'])->name('google.redirect');
        Route::get('auth/google/callback', [GoogleController::class, 'google_callback'])->name('google.callback');
        Route::post('auth/google/onetap', [GoogleController::class, 'google_onetap_callback'])->name('google.onetap');
    });

    Route::middleware('auth')->group(function () {
        // Agree to the Terms and Privacy policy (EnsureTermsAccepted sends people here).
        Route::get('accept-terms', [TermsController::class, 'show'])->name('terms.accept');
        Route::post('accept-terms', [TermsController::class, 'store'])->name('terms.accept.store');

        // An account waiting to be deleted: "Keep my account" or sign out (EnsureAccountKept sends people here).
        Route::get('account/keep', [AccountDeletionController::class, 'keep'])->name('account.keep');
        Route::post('account/keep', [AccountDeletionController::class, 'store'])->name('account.keep.store');

        // Email Verification
        Route::get('verify-email', EmailVerificationPromptController::class)->name('verification.notice');
        Route::get('verify-email/{id}/{hash}', VerifyEmailController::class)
            ->middleware(['signed', 'throttle:6,1,verify-email'])
            ->name('verification.verify');
        Route::post('email/verification-notification', [EmailVerificationNotificationController::class, 'store'])
            ->middleware('throttle:6,1,verify-email-send')
            ->name('verification.send');

        // Password & Logout
        Route::get('confirm-password', [ConfirmablePasswordController::class, 'show'])->name('password.confirm');
        Route::post('confirm-password', [ConfirmablePasswordController::class, 'store']);
        Route::put('password', [PasswordController::class, 'update'])->name('password.update');
        Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');

        // Dashboard
        Route::prefix('dashboard')->group(function () {
            Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
            Route::post('/create-organisation', [DashboardController::class, 'createOrganisation'])
                ->middleware('ensure.admin')->name('dashboard.create-organisation');
        });
        Route::get('/profile-image', [DashboardController::class, 'profileImage'])->name('profile-image');

        // User Profile Update
        Route::patch('/profile/update', [ProfileController::class, 'update'])->name('profile.update');
        Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
        Route::post('/profile/picture', [ProfileController::class, 'updatePicture'])->name('profile.picture.update');

        Route::get('/settings', [ProfileController::class, 'settings'])->name('settings');

        // Settings → Sign-in details: add or change the email or mobile (a code proves it); combine accounts.
        Route::prefix('settings/contact')->name('settings.contact.')->group(function () {
            Route::post('code', [AccountContactController::class, 'sendCode'])->middleware('throttle:10,1,settings-contact-code')->name('code');
            // A form's own email or mobile box with Verify: theirs, and is it verified?
            Route::get('status', [AccountContactController::class, 'status'])->name('status');
            Route::get('verify', [AccountContactController::class, 'showVerify'])->name('verify');
            Route::post('verify', [AccountContactController::class, 'verify'])->middleware('throttle:10,1,settings-contact-verify')->name('verify.store');
            Route::get('merge', [AccountContactController::class, 'showMerge'])->name('merge');
            Route::post('merge', [AccountContactController::class, 'merge'])->name('merge.store');
            Route::get('cancel', [AccountContactController::class, 'cancel'])->name('cancel');
        });
        Route::get('/myprofile', [ProfileController::class, 'myprofile'])->name('myprofile');
        Route::post('/remove-profile-picture', [MediaController::class, 'removeProfilePicture'])->name('profile.picture.remove');
        Route::get('/profile-picture/{filename}', [MediaController::class, 'picture'])
            ->where('filename', '[A-Za-z0-9._-]+')->name('profile.picture');

        Route::get('/media/library', [MediaController::class, 'library'])->name('media.library');
        // Media Related
        Route::get('/media/download', [MediaController::class, 'download'])->name('media.download');
        Route::post('/media/upload', [MediaController::class, 'upload'])->name('media.upload');
    });
});
