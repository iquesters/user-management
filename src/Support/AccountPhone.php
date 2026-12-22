<?php

namespace Iquesters\UserManagement\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\ValidationException;
use Iquesters\Foundation\Support\Phone;
use Iquesters\UserManagement\Services\IdentifierResolverService;
use Iquesters\UserManagement\Services\OtpService;

/**
 * The mobile a person saves in Settings (website and app). Stored as a sign-in by code stores
 * it ("+919800000001"), so the number signs in too; one account per number. Saved here:
 * theirs (forms prefill it). A new number is not verified until they sign in with it by code.
 * Where codes go to mobiles, a new number on an account with a verified email is added in
 * Sign-in details instead (AccountMerge), which first checks it's them: it would sign in.
 * Removing it needs an email to sign in with (a verified one for a verified mobile), and is told.
 */
class AccountPhone
{
    /** @throws ValidationException under "phone" */
    public static function save(Authenticatable $user, ?string $code, ?string $number): void
    {
        $number = trim((string) $number);
        if ($number === '') {
            $old = trim((string) $user->phone);
            $signsIn = $old !== '' && ! empty($user->phone_verified_at);
            if (trim((string) $user->email) === '' || ($signsIn && empty($user->email_verified_at))) {
                throw ValidationException::withMessages(['phone' => 'Keep a mobile number: it is how you sign in.']);
            }
            if ($user->phone !== null) {
                $user->forceFill(['phone' => null, 'phone_verified_at' => null])->save();
            }
            if ($signsIn) {
                AccountMerge::tellChanged($user, 'phone', $old, '');
            }
            PhoneConfirmation::forget($user);

            return;
        }

        $phone = app(IdentifierResolverService::class)->normalizePhone((string) Phone::format($code ?: Phone::defaultCode(), $number));
        $taken = $user::query()->where('phone', $phone)->whereKeyNot($user->getKey())->exists();
        if ($taken) {
            throw ValidationException::withMessages(['phone' => 'This mobile number is linked to another account. If it\'s yours too, add it in Sign-in details: we send it a code, then you can merge the two accounts.']);
        }
        if ($phone !== $user->phone && ! empty($user->phone_verified_at) && trim((string) $user->phone) !== '') {
            // A verified number signs in: changing it checks it's them first (Sign-in details).
            throw ValidationException::withMessages(['phone' => 'To change your verified mobile number, use Sign-in details: we first send a code to check it\'s you.']);
        }
        if ($phone !== $user->phone && trim((string) $user->email) !== '' && ! empty($user->email_verified_at)
            && app(OtpService::class)->canSendBy('whatsapp')) {
            // It would sign in by code: adding it checks it's them first (Sign-in details).
            throw ValidationException::withMessages(['phone' => 'To add a mobile number, use Sign-in details: we first send a code to check it\'s you.']);
        }
        if ($phone !== $user->phone) {
            // A new number: theirs, but not verified until they sign in with it by code.
            $user->forceFill(['phone' => $phone, 'phone_verified_at' => null])->save();
        }
        PhoneConfirmation::confirm($user);
    }
}
