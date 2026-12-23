<?php

namespace Iquesters\UserManagement\Http\Controllers\Auth;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\UserManagement\Rules\RecaptchaRule;
use Iquesters\UserManagement\Support\AuthFormSchema;

class PasswordResetLinkController extends Controller
{
    private const SENT_TO = 'password_reset_sent_to';

    /**
     * Display the password reset link request view.
     */
    public function create(): View
    {
        return view('usermanagement::auth.forget-password');
    }

    /** "Check your email": where the form goes once the link is sent. */
    public function sent(Request $request): View
    {
        return view('usermanagement::auth.reset-link-sent', ['email' => $request->session()->get(self::SENT_TO)]);
    }

    /**
     * Handle an incoming password reset link request.
     *
     * @throws ValidationException
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $rules = AuthFormSchema::rules('password_reset_link-form') ?? [
            'email' => ['required', 'email'],
        ];
        $recaptcha = ConfProvider::from(Module::USER_MGMT)->recaptcha;
        $recaptchaEnabled = $recaptcha ? $recaptcha->enabled : false;

        if ($recaptchaEnabled) {
            $rules['recaptcha_token'] = ['required', new RecaptchaRule('password_reset_link', 0.5)];
        }

        $request->validate($rules);

        // Attempt to send the password reset link
        $status = Password::sendResetLink(
            $request->only('email')
        );

        // An address without an account: an error on the form.
        $sent = $status == Password::RESET_LINK_SENT;
        if ($sent) {
            $request->session()->flash(self::SENT_TO, (string) $request->input('email'));
        }

        // Schema-rendered forms submit via fetch() expecting JSON, not a
        // redirect (which fetch would follow silently without navigating or
        // surfacing the message). Classic form POSTs are unaffected.
        if ($request->expectsJson()) {
            return response()->json([
                'success' => $sent,
                'message' => $sent ? __('Check your email.') : __($status),
                'redirect_url' => $sent ? route('password.sent') : null,
                'errors' => $sent ? null : ['email' => [__($status)]],
            ], $sent ? 200 : 422);
        }

        return $sent
            ? redirect()->route('password.sent')
            : back()->withInput($request->only('email'))
                ->withErrors(['email' => __($status)]);
    }
}
