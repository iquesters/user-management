<?php

namespace Iquesters\UserManagement\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Iquesters\Foundation\Enums\Module;
use Iquesters\Foundation\Support\ConfProvider;
use Iquesters\Foundation\Support\Phone;
use Iquesters\UserManagement\Support\AccountMerge;

/**
 * Settings → Sign-in details on the website (Support\AccountMerge), three form schemas:
 *   1. "account-contact"        the new email or mobile → a code to it
 *   2. "account-contact-verify" the code → saved, or another account's: step 3
 *   3. "account-merge"          the box ticked → that account is merged into this one
 * What is being changed waits in the session between the steps.
 */
class AccountContactController extends Controller
{
    private const PENDING = 'account_contact';

    private const OFFER = 'account_merge';

    /**
     * The person's own email and mobile and whether each is verified, for a form's email or
     * mobile box with Verify (the user-interface form engine, "verify": "self"): theirs and
     * verified shows a tick; anything else offers Verify.
     */
    public function status(Request $request): JsonResponse
    {
        $user = $request->user();
        [$code, $number] = Phone::split($user->phone);

        return response()->json([
            'email' => $user->email,
            'email_verified' => ! empty($user->email) && ! empty($user->email_verified_at),
            'phone_code' => $user->phone ? $code : null,
            'phone' => $user->phone ? $number : null,
            'phone_verified' => ! empty($user->phone) && ! empty($user->phone_verified_at),
            // A mobile's code goes by WhatsApp: off on this site, a mobile has no Verify.
            'phone_codes' => (bool) (ConfProvider::from(Module::USER_MGMT)->whatsapp_login->enabled ?? false),
        ]);
    }

    /**
     * Step 1 (the form sits in Settings → Sign-in details; a form's own email or mobile box with
     * Verify sends "inline": the code is typed in the box, no page of its own).
     */
    public function sendCode(Request $request): JsonResponse
    {
        $request->validate(
            ['identifier' => ['required', 'string', 'max:255'], 'country_dial_code' => ['nullable', 'string', 'max:6']],
            ['identifier.required' => 'Enter an email address or a mobile number.']
        );
        $resolved = AccountMerge::resolve($request->string('identifier')->toString(), $request->input('country_dial_code'));
        if ($refusal = AccountMerge::cannotChange($request->user(), $resolved)) {
            throw ValidationException::withMessages(['identifier' => $refusal]);
        }
        // Replacing one the account has: the code goes first to a sign-in detail it keeps.
        $sent = AccountMerge::start($request->user(), $resolved, $request->ip(), $request->userAgent());
        if (! $sent['success']) {
            throw ValidationException::withMessages(['identifier' => (string) $sent['message']]);
        }
        $request->session()->put(self::PENDING, [
            'identifier' => $resolved['normalized_identifier'],
            'type' => $resolved['identifier_type'],
            'masked' => $sent['sent_to']['masked_identifier'],
            'channel' => $sent['sent_to']['delivery_channel'],
            'recheck' => $sent['recheck'],
        ]);
        $request->session()->forget(self::OFFER);

        if ($request->boolean('inline')) {
            return response()->json([
                'success' => true,
                // Where the code really went: to check it's them, first to a detail they have.
                'message' => match (true) {
                    $sent['recheck'] => 'First, to check it\'s you, we sent a code to a sign-in detail you have.',
                    $resolved['delivery_channel'] === 'email' => 'We emailed you a code.',
                    default => 'We sent you a code on WhatsApp.',
                },
                'masked_identifier' => $sent['sent_to']['masked_identifier'],
                'delivery_channel' => $sent['sent_to']['delivery_channel'],
                'confirm_current' => $sent['recheck'],
                'cooldown_seconds' => (int) ($sent['cooldown_seconds'] ?? 0),
            ]);
        }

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
        $result = AccountMerge::verify($user, $resolved, $request->string('code')->toString(), $request->ip(), [
            'session_id' => $request->session()->getId(),
        ]);

        if ($result['status'] === 'refused') {
            throw ValidationException::withMessages(['code' => $result['message']]);
        }
        // It's them: the page asks next for the code sent to the new email or mobile.
        if ($result['status'] === 'code_sent') {
            $request->session()->put(self::PENDING, [
                'masked' => $result['masked_identifier'],
                'channel' => $result['delivery_channel'],
                'recheck' => false,
            ] + $pending);
            if ($request->boolean('inline')) {
                return response()->json([
                    'success' => true, 'status' => 'code_sent', 'message' => $result['message'],
                    'masked_identifier' => $result['masked_identifier'],
                    'delivery_channel' => $result['delivery_channel'],
                    'cooldown_seconds' => $result['cooldown_seconds'],
                ]);
            }
            session()->flash('success', $result['message']);

            return response()->json(['success' => true, 'status' => 'code_sent', 'message' => $result['message'], 'redirect_url' => route('settings.contact.verify')]);
        }
        if ($result['status'] === 'saved') {
            $request->session()->forget(self::PENDING);
            // In a form's box: the tick shows there, the page stays.
            if ($request->boolean('inline')) {
                return response()->json(['success' => true, 'status' => 'saved', 'message' => $result['message']]);
            }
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

        return response()->json(['success' => true, 'status' => 'other_account', 'message' => $result['message'], 'redirect_url' => route('settings.contact.merge')]);
    }

    /** Step 3's page: "Merge your accounts?" (or why they can't be). */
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
        $request->validate(['accept_terms' => ['accepted']], ['accept_terms.accepted' => 'Please tick the box to merge the accounts.']);
        $offer = $request->session()->get(self::OFFER);
        try {
            $notes = AccountMerge::merge($request->user(), (string) ($offer['token'] ?? ''));
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['accept_terms' => $e->getMessage()]);
        }
        $request->session()->forget([self::PENDING, self::OFFER]);
        $message = trim('Your accounts were merged. Your registrations, payments and memberships are now in one place. '.implode(' ', $notes));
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
