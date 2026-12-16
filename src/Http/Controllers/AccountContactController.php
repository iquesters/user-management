<?php

namespace Iquesters\UserManagement\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Iquesters\UserManagement\Support\AccountMerge;

/**
 * Settings → Sign-in details on the website (Support\AccountMerge), three form schemas:
 *   1. "account-contact"        the new email or mobile → a code to it
 *   2. "account-contact-verify" the code → saved, or another account's: step 3
 *   3. "account-merge"          the box ticked → that account is combined into this one
 * What is being changed waits in the session between the steps.
 */
class AccountContactController extends Controller
{
    private const PENDING = 'account_contact';

    private const OFFER = 'account_merge';

    /** Step 1 (the form sits in Settings → Sign-in details). */
    public function sendCode(Request $request): JsonResponse
    {
        $request->validate(['identifier' => ['required', 'string', 'max:255']], ['identifier.required' => 'Enter an email address or a mobile number.']);
        $resolved = AccountMerge::resolve($request->string('identifier')->toString());
        if ($refusal = AccountMerge::cannotChange($request->user(), $resolved)) {
            throw ValidationException::withMessages(['identifier' => $refusal]);
        }
        $sent = AccountMerge::sendCode($resolved, $request->ip(), $request->userAgent());
        if (! $sent['success']) {
            throw ValidationException::withMessages(['identifier' => (string) $sent['message']]);
        }
        $request->session()->put(self::PENDING, [
            'identifier' => $resolved['normalized_identifier'],
            'type' => $resolved['identifier_type'],
            'masked' => $resolved['masked_identifier'],
            'channel' => $resolved['delivery_channel'],
        ]);
        $request->session()->forget(self::OFFER);

        return response()->json(['success' => true, 'message' => 'Code sent.', 'redirect_url' => route('settings.contact.verify')]);
    }

    /** Step 2's page: "Enter the code we sent to …". */
    public function showVerify(Request $request): View|RedirectResponse
    {
        $pending = $request->session()->get(self::PENDING);
        if (! $pending) {
            return redirect()->route('settings', ['tab' => 'contact']);
        }

        return view('usermanagement::profile.contact-verify', ['pending' => $pending]);
    }

    public function verify(Request $request): JsonResponse
    {
        $request->validate(['code' => ['required', 'string', 'max:12']], ['code.required' => 'Enter the code.']);
        $pending = $request->session()->get(self::PENDING);
        if (! $pending) {
            return response()->json(['success' => false, 'message' => 'Please start again.', 'redirect_url' => route('settings', ['tab' => 'contact'])], 422);
        }
        $user = $request->user();
        $resolved = AccountMerge::resolve((string) $pending['identifier']);
        $result = AccountMerge::verify($user, $resolved, $request->string('code')->toString(), $request->ip());

        if ($result['status'] === 'refused') {
            throw ValidationException::withMessages(['code' => $result['message']]);
        }
        if ($result['status'] === 'saved') {
            $request->session()->forget(self::PENDING);
            session()->flash('success', $result['message']);

            return response()->json(['success' => true, 'message' => $result['message'], 'redirect_url' => route('settings', ['tab' => 'contact'])]);
        }

        $request->session()->put(self::OFFER, [
            'token' => $result['merge_token'],
            'message' => $result['message'],
            'other' => $result['other'],
            'refusals' => $result['refusals'],
            'masked' => $pending['masked'],
        ]);

        return response()->json(['success' => true, 'message' => $result['message'], 'redirect_url' => route('settings.contact.merge')]);
    }

    /** Step 3's page: "Combine your accounts?" (or why they can't be). */
    public function showMerge(Request $request): View|RedirectResponse
    {
        $offer = $request->session()->get(self::OFFER);
        if (! $offer) {
            return redirect()->route('settings', ['tab' => 'contact']);
        }

        return view('usermanagement::profile.contact-merge', ['offer' => $offer]);
    }

    public function merge(Request $request): JsonResponse
    {
        $request->validate(['accept_terms' => ['accepted']], ['accept_terms.accepted' => 'Please tick the box to combine the accounts.']);
        $offer = $request->session()->get(self::OFFER);
        try {
            $notes = AccountMerge::merge($request->user(), (string) ($offer['token'] ?? ''));
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['accept_terms' => $e->getMessage()]);
        }
        $request->session()->forget([self::PENDING, self::OFFER]);
        $message = trim('Your accounts were combined. Your registrations, payments and memberships are now in one place. '.implode(' ', $notes));
        session()->flash('success', $message);

        return response()->json(['success' => true, 'message' => $message, 'redirect_url' => route('settings', ['tab' => 'contact'])]);
    }

    /** "No, keep them separate" / "Use a different one": back to Settings, nothing changed. */
    public function cancel(Request $request): RedirectResponse
    {
        $request->session()->forget([self::PENDING, self::OFFER]);

        return redirect()->route('settings', ['tab' => 'contact']);
    }
}
