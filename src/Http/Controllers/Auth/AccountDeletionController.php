<?php

namespace Iquesters\UserManagement\Http\Controllers\Auth;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\UserManagement\Support\AccountDeletion;
use Iquesters\UserManagement\Support\Terms;

/**
 * The website's side of deleting an account (Support\AccountDeletion):
 *   - /account/keep: what a signed-in account waiting to be deleted sees instead of every
 *     page (EnsureAccountKept): "Keep my account" (form schema "account-keep": the Terms
 *     tick box) or sign out;
 *   - /delete-account: a public page saying how to delete an account (app stores ask for
 *     one), with the way in for someone signed in.
 * Asking for the deletion is Settings → Your data & account (ProfileController::destroy).
 */
class AccountDeletionController extends Controller
{
    use Loggable;

    public const KEEP_FORM = 'account-keep';

    public function keep(Request $request): View|RedirectResponse
    {
        $user = $request->user();
        if (! AccountDeletion::isPending($user)) {
            return redirect()->route('dashboard');
        }

        return view('usermanagement::auth.keep-account', [
            'formId' => self::KEEP_FORM,
            'deleteAfter' => AccountDeletion::deleteAfter($user),
        ]);
    }

    /** "Keep my account": only with the Terms box ticked. Nothing waiting: fine too. */
    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $request->validate(['accept_terms' => ['accepted']], ['accept_terms.accepted' => 'Please tick the box to keep your account.']);
        $user = $request->user();

        if (Terms::required() && ! Terms::hasAccepted($user)) {
            Terms::record($user);
        }
        $cancelled = AccountDeletion::cancel($user);
        $message = 'Welcome back. Your account deletion has been cancelled.';
        $url = route('dashboard');

        if ($request->expectsJson()) {
            if ($cancelled) {
                session()->flash('success', $message);
            }

            return response()->json(['success' => true, 'message' => $message, 'cancelled' => $cancelled, 'redirect_url' => $url]);
        }

        return redirect()->to($url)->with('success', $message);
    }

    /** How to delete an account (public; for the app stores). Signed in: straight to it. */
    public function info(Request $request): View|RedirectResponse
    {
        if ($request->user() && ! AccountDeletion::isPending($request->user())) {
            return redirect()->route('settings', ['tab' => 'delete']);
        }
        // Signing in from here leads on to Settings → Your data & account.
        if (! $request->user()) {
            $request->session()->put('url.intended', route('settings', ['tab' => 'delete']));
        }

        return view('usermanagement::auth.delete-account-info', [
            'days' => AccountDeletion::days(),
            'signInUrl' => route('login'),
        ]);
    }
}
