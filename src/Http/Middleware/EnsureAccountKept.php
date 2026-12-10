<?php

namespace Iquesters\UserManagement\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Iquesters\UserManagement\Support\AccountDeletion;
use Symfony\Component\HttpFoundation\Response;

/**
 * An account waiting to be deleted sees only "Keep my account" (like Wiimo): every page
 * sends it there until the person keeps the account or signs out. That page, signing out
 * and the legal pages stay open. A request from a page (JSON) is refused with where to go.
 */
class EnsureAccountKept
{
    private const OPEN_ROUTES = ['account.keep', 'account.keep.store', 'account.delete.info', 'logout', 'ui.terms', 'ui.privacy', 'ui.help'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user
            || ! AccountDeletion::isPending($user)
            || in_array($request->route()?->getName(), self::OPEN_ROUTES, true)) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => false,
                'message' => 'Your account is scheduled for deletion.',
                'redirect_url' => route('account.keep'),
            ], 423);
        }

        return redirect()->route('account.keep');
    }
}
