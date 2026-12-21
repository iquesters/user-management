<?php

namespace Iquesters\UserManagement\Http\Controllers\Auth;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

class EmailVerificationNotificationController extends Controller
{
    /**
     * Send a new email verification notification.
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        if ($request->user()->hasVerifiedEmail()) {
            $redirect = redirect()->intended(route('dashboard', absolute: false));

            return $request->expectsJson()
                ? response()->json(['success' => true, 'message' => 'Your email is already verified.', 'redirect_url' => $redirect->getTargetUrl()])
                : $redirect;
        }

        $request->user()->sendEmailVerificationNotification();

        // The resend form schema submits with fetch(); it shows the message and stays on the page.
        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'message' => 'A new verification link has been sent to your email address.']);
        }

        return back()->with('status', 'verification-link-sent');
    }
}
