<?php

namespace Iquesters\UserManagement\Support;

use Illuminate\Database\Eloquent\Model;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Support\Accounts;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\UserManagement\Helpers\RegistrationHelper;
use Iquesters\UserManagement\Services\IdentifierResolverService;
use Iquesters\UserManagement\Services\OtpService;
use Iquesters\UserManagement\Services\PhoneNumberService;
use Iquesters\UserManagement\Services\SignIn\SignInService;

/**
 * The account of someone another person names by email or mobile number, for modules (foundation
 * Accounts), e.g. an organiser adding crew to an event. One that is there is used as it is.
 * Otherwise a new one is made, not verified: nobody can sign in to it but the person, with a code
 * to that address (or Google), and that first sign-in verifies it and asks for the Terms.
 */
final class InvitedAccounts
{
    use Loggable;

    public static function register(): void
    {
        if (class_exists(Accounts::class)) {
            Accounts::using(
                fn (string $identifier, string $name) => self::findOrCreate($identifier, $name),
                fn (object $user) => self::masked($user),
            );
        }
    }

    /** @throws \InvalidArgumentException in words for the person who typed the address */
    public static function findOrCreate(string $identifier, string $name): Model
    {
        // Read as on the sign-in page: a mobile without its country code gets the default one.
        $resolved = AccountMerge::resolve($identifier);
        if (! app(SignInService::class)->isValidIdentifier($resolved)) {
            throw new \InvalidArgumentException('Please enter an email address, or a WhatsApp number with its country code.');
        }
        if ($resolved['user']) {
            if (AccountDeletion::isPending($resolved['user'])) {
                throw new \InvalidArgumentException('This account is waiting to be deleted, so it can\'t be added.');
            }

            return $resolved['user'];
        }
        // One that may not sign in (switched off by an admin) still has the address.
        $taken = $resolved['identifier_type'] === 'email'
            ? UserModel::query()->where('email', $resolved['normalized_identifier'])
            : UserModel::query()->whereIn('phone', app(PhoneNumberService::class)->buildLookupCandidates($resolved['normalized_identifier']));
        if ($taken->exists()) {
            throw new \InvalidArgumentException('This account is not active, so it can\'t be added.');
        }
        // No codes to mobiles here: they could never sign in, and the number would be taken.
        if ($resolved['identifier_type'] === 'phone' && ! app(OtpService::class)->canSendBy('whatsapp')) {
            throw new \InvalidArgumentException('Nobody has an account with this number yet. Please enter an email address instead.');
        }

        $user = RegistrationHelper::register_user(
            name: trim($name) !== '' ? trim($name) : null,
            identifierType: $resolved['identifier_type'],
            identifierValue: $resolved['normalized_identifier'],
            invited: true,
        );
        ActivityLog::record('user-management.account_invited', $user, ['by' => $resolved['identifier_type']]);
        self::logInfo('Account made for someone another person named; not verified', ['user_id' => $user->getKey(), 'by' => auth()->id()]);

        return $user;
    }

    /**
     * The address they sign in with, partly hidden, as the sign-in page shows it: their email, else
     * their mobile. For someone named by their mobile the module gives only that, (object) ['phone' => …]:
     * their email isn't for whoever typed the mobile.
     */
    public static function masked(object $user): string
    {
        $email = trim((string) ($user->email ?? ''));
        $value = $email !== '' ? $email : trim((string) ($user->phone ?? ''));

        return $value === '' ? '' : app(IdentifierResolverService::class)->maskIdentifier($email !== '' ? 'email' : 'phone', $value);
    }
}
