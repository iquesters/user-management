<?php

namespace Iquesters\UserManagement\Support;

use Illuminate\Database\Eloquent\Model;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Support\Accounts;
use Iquesters\Foundation\Support\Phone;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\UserManagement\Helpers\RegistrationHelper;
use Iquesters\UserManagement\Services\IdentifierResolverService;
use Iquesters\UserManagement\Services\OtpService;
use Iquesters\UserManagement\Services\PhoneNumberService;
use Iquesters\UserManagement\Services\SignIn\SignInService;

/**
 * The account of someone another person names by email or mobile number, for modules (foundation
 * Accounts), e.g. an organiser adding crew to an event. One that is there is used, if the address
 * is proved to be its owner's (theirs()).
 * Otherwise a new one is made, not verified: nobody can sign in to it but the person, with a code
 * to that address (or Google), and that first sign-in verifies it and asks for the Terms.
 */
final class InvitedAccounts
{
    use Loggable;

    private const NUMBER_NOT_PROVED = 'Nobody has confirmed this number yet. Please enter their email address instead.';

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
        $address = str_contains($identifier, '@') ? $identifier : self::mobile($identifier);
        $resolved = $address !== null ? AccountMerge::resolve($address) : null;
        if (! $resolved || ! app(SignInService::class)->isValidIdentifier($resolved)) {
            throw new \InvalidArgumentException('Please enter an email address, or a WhatsApp number with its country code.');
        }
        if ($resolved['user']) {
            if (AccountDeletion::isPending($resolved['user'])) {
                throw new \InvalidArgumentException('This account is waiting to be deleted, so it can\'t be added.');
            }

            return self::theirs($resolved['user'], $resolved['identifier_type']);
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
            throw new \InvalidArgumentException(self::NUMBER_NOT_PROVED);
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
     * A mobile as people type it ("98000 00001", "098000 00001", "91 98000 00001" or with "+"), with
     * its country code; null: not a mobile number. Checked fully: the account is made at once, not
     * after a code has arrived there.
     */
    private static function mobile(string $typed): ?string
    {
        $typed = trim($typed);

        return Phone::format(str_starts_with($typed, '+') ? Phone::split($typed)[0] : (SignInService::defaultDialCode() ?: AccountMerge::DEFAULT_DIAL_CODE), $typed);
    }

    /**
     * The account, for whoever can prove the address typed. Anyone can register with someone else's
     * email, or save someone else's number, and would get what the module gives this person.
     */
    private static function theirs(Model $user, string $type): Model
    {
        if (! empty($user->{$type.'_verified_at'})) {
            return $user;
        }
        // Whoever uses the account signs in with its other address: it may be theirs, not this person's.
        if ($type === 'phone' && (trim((string) $user->email) !== '' || ! app(OtpService::class)->canSendBy('whatsapp'))) {
            throw new \InvalidArgumentException(self::NUMBER_NOT_PROVED);
        }
        if ($type === 'email' && ! empty($user->phone_verified_at)) {
            throw new \InvalidArgumentException('Nobody has confirmed this email address yet. Please enter their WhatsApp number instead.');
        }
        // Made for an earlier invitation, and nobody has been in: only a code to this address gets in.
        if ($user->getMeta('password_generated') === '1' && ! $user->getMeta('last_login_at')) {
            return $user;
        }

        // Whoever uses it may be its owner or not: nothing of theirs is changed, a code will tell.
        throw new \InvalidArgumentException($type === 'phone' ? self::NUMBER_NOT_PROVED : 'Nobody has confirmed this email address yet. Ask them to sign in once with a code sent to it, then add them again.');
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
