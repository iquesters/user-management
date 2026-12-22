<?php

namespace Iquesters\UserManagement\Http\Controllers\Auth;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\UserManagement\Helpers\LoginHelper;
use Iquesters\UserManagement\Http\Requests\Auth\LoginRequest;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): View|RedirectResponse
    {
        if ((ConfProvider::from(Module::USER_MGMT)->signin_flow ?? 'classic') === 'unified') {
            return redirect()->route('auth.unified');
        }

        return view('usermanagement::auth.login');
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse|JsonResponse
    {
        $request->authenticate();

        // Use login helper
        LoginHelper::process_login(Auth::user());

        $request->session()->regenerate();

        $redirect = redirect()->intended(route('dashboard', absolute: false));

        // Schema-rendered forms submit via fetch() expecting JSON, not a
        // redirect response (which fetch would follow silently without
        // navigating the browser). Classic form POSTs are unaffected.
        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Logged in successfully.',
                'redirect_url' => $redirect->getTargetUrl(),
            ]);
        }

        return $redirect;
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse|JsonResponse
    {
        // This browser only: the apps and other browsers stay signed in.
        if (Auth::check()) {
            LoginHelper::process_logout(Auth::user());
        }

        // Not logout(): it would also end "remember me" in the person's other browsers.
        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // The sign-out form schema submits with fetch() and follows redirect_url.
        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'message' => 'Signed out.', 'redirect_url' => url('/')]);
        }

        return redirect('/');
    }
}
