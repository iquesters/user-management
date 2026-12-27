<?php

/*
|--------------------------------------------------------------------------
| User management API v1  →  /api/user-management/v1/...
|--------------------------------------------------------------------------
| Loaded by foundation's ModuleApi (declared in composer.json extra.platform.api),
| which adds the /api/user-management/v1 prefix, the api middleware, the rate limit
| and the "api.user-management.v1." name prefix.
|
| Sign-in for apps (Http\Controllers\Api\AppAuthController): a Sanctum token per device.
*/

use Illuminate\Support\Facades\Route;
use Iquesters\UserManagement\Http\Controllers\Api\AppAuthController;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

Route::prefix('auth')->name('auth.')->group(function () {
    // How one can sign in (Google on or off, its client ID): the sign-in screens ask first.
    Route::get('options', [AppAuthController::class, 'options'])->middleware('throttle:60,1,auth-options')->name('options');

    // Signing in: a code (email or WhatsApp), or Google. Per IP (setting sign_in_requests_per_minute),
    // kept loose: people on a mobile network often share one IP, and a website's visitors do. Codes have their own cooldown per address (OtpService).
    // EnsureFrontendRequestsAreStateful: a request from this website's own pages (its
    // domain, in Sanctum's stateful list: APP_URL's by default) gets a session and the CSRF
    // check, and signs in with a session; apps (no such origin) get a token.
    // Each limit is named, so it is counted on its own (a plain throttle:N,M shares one counter per IP).
    Route::middleware(['throttle:auth-sign-in', EnsureFrontendRequestsAreStateful::class])->group(function () {
        Route::post('identify', [AppAuthController::class, 'identify'])->name('identify');
        Route::post('code/request', [AppAuthController::class, 'requestCode'])->name('code.request');
        Route::post('code/verify', [AppAuthController::class, 'verifyCode'])->name('code.verify');
        Route::post('google', [AppAuthController::class, 'google'])->name('google');
    });

    // Signed in (Authorization: Bearer <token>).
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('me', [AppAuthController::class, 'me'])->name('me');
        Route::patch('me', [AppAuthController::class, 'updateMe'])->name('me.update');
        Route::get('settings', [AppAuthController::class, 'settings'])->name('settings');
        // Download my data: a code to their own confirmed email or mobile, then the file
        // (Support\DataDownload, which also counts the files: 3 an hour).
        Route::post('me/data/code', [AppAuthController::class, 'dataCode'])->middleware('throttle:10,1,user-data-code')->name('me.data.code');
        Route::post('me/data', [AppAuthController::class, 'data'])->middleware('throttle:10,1,user-data-download')->name('me.data');
        // Deleting the account (Support\AccountDeletion): what is in the way, ask, keep it.
        Route::get('me/deletion', [AppAuthController::class, 'deletion'])->name('me.deletion');
        Route::delete('me', [AppAuthController::class, 'destroy'])->name('me.destroy');
        Route::post('me/cancel-deletion', [AppAuthController::class, 'cancelDeletion'])->name('me.cancel-deletion');
        // Add or change my email or mobile (a code proves it); another account's: combine (Support\AccountMerge).
        Route::middleware('throttle:10,1,auth-contact')->group(function () {
            Route::post('me/contact/code', [AppAuthController::class, 'contactCode'])->name('me.contact.code');
            Route::post('me/contact/verify', [AppAuthController::class, 'contactVerify'])->name('me.contact.verify');
        });
        Route::post('me/merge', [AppAuthController::class, 'merge'])->name('me.merge');
        Route::post('logout', [AppAuthController::class, 'logout'])->name('logout');
        Route::get('devices', [AppAuthController::class, 'devices'])->name('devices');
        Route::delete('devices/{id}', [AppAuthController::class, 'forgetDevice'])->whereNumber('id')->name('devices.forget');
    });
});
