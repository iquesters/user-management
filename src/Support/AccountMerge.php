<?php

namespace Iquesters\UserManagement\Support;

use Iquesters\Foundation\Support\Deploying;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Iquesters\Foundation\Activity\ActivityLog;
use Iquesters\Foundation\Support\AccountLifecycle;
use Iquesters\Foundation\Support\UserModel;
use Iquesters\Foundation\System\Traits\Loggable;
use Iquesters\UserManagement\Helpers\LoginHelper;
use Iquesters\UserManagement\Models\UserMeta;
use Iquesters\UserManagement\Services\IdentifierResolverService;
use Iquesters\UserManagement\Services\OtpService;
use Iquesters\UserManagement\Services\SignIn\SignInService;

/**
 * Adding or changing an account's email or mobile, and merging two accounts, like Wiimo
 * (website Settings → Sign-in details, and the apps):
 *
 *   sendCode()  a code to the new email (or the mobile on WhatsApp). Nothing is saved yet.
 *   verify()    the code proves it is theirs. Free: it becomes this account's (added, or in
 *               place of the old one). Another account's: only now is that said (so this
 *               can't be used to look people up), and merging is offered (offer()) unless
 *               it would be refused (refusals()).
 *   merge()     the person ticked the box: the other account's registrations, orders,
 *               payments, memberships, roles… move here (each module's mover, foundation
 *               AccountLifecycle), with its Google link and the email or mobile this one
 *               lacks; the other account stops (status "merged", signed out everywhere).
 *               This account is the one kept.
 */
class AccountMerge
{
    use Loggable;

    /**
     * A mobile typed without its country code, when the setting default_dial_code is
     * empty: taken as Indian (as AccountPhone). With the setting, the setting's code.
     */
    public const DEFAULT_DIAL_CODE = '+91';

    public const STATUS_MERGED = 'merged';

    /** How long a merge offer stays open after the code (minutes). */
    private const OFFER_MINUTES = 15;

    /** How long a check that it's them (a code to a sign-in detail the account has) lasts. */
    public const RECHECK_MINUTES = 10;

    /** A send limit stopped the code (sendCode()). */
    public const LIMITED = 'We couldn\'t send a code just now: too many codes were asked for in the last hour. Please try again later.';

    /**
     * What is typed: an email or a mobile number, normalised, and whose it is.
     *
     * @return array{identifier_type: string, normalized_identifier: string, masked_identifier: string, delivery_channel: string, user: ?Model}
     */
    public static function resolve(string $identifier, ?string $countryDialCode = null): array
    {
        // A mobile typed without its country code (the website's form has no country box):
        // the setting default_dial_code (SignInService::resolve() reads it so), else +91 as
        // AccountPhone::save() takes it, so "98000 00001" is +91 98000 00001 and not a
        // number abroad. A number typed with "+" keeps its own; an email ignores it.
        if (trim((string) $countryDialCode) === '' && SignInService::defaultDialCode() === '') {
            $countryDialCode = self::DEFAULT_DIAL_CODE;
        }

        return app(SignInService::class)->resolve($identifier, $countryDialCode);
    }

    /**
     * Why this email or mobile can't be added or changed here (null: it can). Checked before a
     * code is sent.
     */
    public static function cannotChange(Model $user, array $resolved): ?string
    {
        $type = $resolved['identifier_type'];
        $value = $resolved['normalized_identifier'];
        if (! app(SignInService::class)->isValidIdentifier($resolved)) {
            return 'Enter an email address or a mobile number.';
        }
        if ($type === 'email' ? strcasecmp((string) $user->email, $value) === 0 : (string) $user->phone === $value) {
            // Theirs but not verified yet (e.g. a mobile saved in Settings): the code verifies it.
            $verified = $type === 'email' ? ! empty($user->email_verified_at) : ! empty($user->phone_verified_at);

            return $verified ? 'That is already this account\'s, and verified.' : null;
        }
        // Google signs in by the email: a Google account's email changes in Google, not here.
        if ($type === 'email' && self::emailFromGoogle($user)) {
            return 'Your email comes from your Google account, so it can\'t be changed here.';
        }

        return null;
    }

    /**
     * Adding or replacing a sign-in detail first asks for a code to one the account has: so
     * someone holding only a session or an app token can't sign in with, or move the account
     * onto, their own address. The other kind when verified (the one being replaced is often the
     * one lost); replacing, else the one being replaced. Null: no check (nothing verified yet to
     * send it to, or no way to send a code).
     *
     * @return array{identifier_type: string, normalized_identifier: string, delivery_channel: string, masked_identifier: string}|null
     */
    public static function recheckVia(Model $user, array $resolved): ?array
    {
        $type = $resolved['identifier_type'];
        $current = trim((string) ($type === 'email' ? $user->email : $user->phone));
        $replacing = $current !== '' && ! self::isSame($type, $current, $resolved['normalized_identifier']);
        $other = $type === 'email' ? 'phone' : 'email';
        $kinds = array_unique(array_merge(self::verified($user, $other) ? [$other] : [], $replacing ? [$type, $other] : []));
        $otp = app(OtpService::class);
        foreach ($kinds as $kind) {
            $value = trim((string) ($kind === 'email' ? $user->email : $user->phone));
            if ($value === '') {
                continue;
            }
            $via = self::resolve($value);
            if ($otp->canSendBy($via['delivery_channel'])) {
                return $via;
            }
        }

        return null;
    }

    /**
     * Step 1: the code. With a sign-in detail to check with: first to the one recheckVia() picks
     * (after that code, verify() sends one to the new address: status code_sent); else to the new one.
     *
     * @return array{success: bool, message: string, cooldown_seconds?: int, sent_to: array, recheck: bool}
     */
    public static function start(Model $user, array $resolved, ?string $ip, ?string $userAgent): array
    {
        $key = self::recheckKey($user, $resolved);
        $via = Cache::get($key) === 'done' ? null : self::recheckVia($user, $resolved);
        if (! $via) {
            return self::sendCode($resolved, $ip, $userAgent) + ['sent_to' => $resolved, 'recheck' => false];
        }
        $sent = self::sendCode($via, $ip, $userAgent);
        if ($sent['success']) {
            Cache::put($key, $via, now()->addMinutes(self::RECHECK_MINUTES));
            $sent['message'] = 'First, to check it\'s you: enter the code we sent to '.self::where($via).'.';
        }

        return $sent + ['sent_to' => $via, 'recheck' => true];
    }

    /**
     * Send the code (a sign-up code: to any address, whether it has an account or not).
     *
     * @return array{success: bool, message: string, cooldown_seconds?: int}
     */
    public static function sendCode(array $resolved, ?string $ip, ?string $userAgent): array
    {
        // Worded as confirming an email for their account, not as signing in.
        $sent = app(OtpService::class)->forVerifying()->sendRegistrationOtp(
            $resolved['identifier_type'], $resolved['normalized_identifier'], $resolved['delivery_channel'], $ip, $userAgent
        );
        // A send limit stopped it: they are signed in, so say so (not "we sent a code" with none coming).
        if (! empty($sent['limited'])) {
            return ['success' => false, 'message' => self::LIMITED, 'cooldown_seconds' => (int) ($sent['cooldown_seconds'] ?? 0)];
        }

        return $sent;
    }

    /**
     * Check the code. Then: saved (it was free), or another account's: a merge offer
     * (or why merging isn't possible).
     *
     * @return array{status: 'refused'|'saved'|'other_account', message: string, other?: array, merge_token?: ?string, refusals?: array<int, string>}
     */
    public static function verify(Model $user, array $resolved, string $code, ?string $ip, array $keep = []): array
    {
        $type = $resolved['identifier_type'];
        $value = $resolved['normalized_identifier'];
        // The code sent to a sign-in detail it has comes first (recheckVia()).
        $key = self::recheckKey($user, $resolved);
        $state = Cache::get($key);
        if (is_array($state)) {
            $checked = app(OtpService::class)->verifyOtpChallenge($state['identifier_type'], $state['normalized_identifier'], $state['delivery_channel'], $code, $ip);
            if (! $checked['success']) {
                return ['status' => 'refused', 'message' => $checked['message'] ?? 'That code is not right.'];
            }
            Cache::put($key, 'done', now()->addMinutes(self::RECHECK_MINUTES));
            $sent = self::sendCode($resolved, $ip, null);
            if (! $sent['success']) {
                return ['status' => 'refused', 'message' => (string) $sent['message']];
            }

            return [
                'status' => 'code_sent',
                'message' => 'Thanks, that\'s you. Now enter the code we sent to '.self::where($resolved).'.',
                'masked_identifier' => $resolved['masked_identifier'],
                'delivery_channel' => $resolved['delivery_channel'],
                'cooldown_seconds' => (int) ($sent['cooldown_seconds'] ?? 0),
            ];
        }
        if ($state !== 'done' && self::recheckVia($user, $resolved)) {
            return ['status' => 'refused', 'message' => 'Please start again and ask for a new code.'];
        }
        $old = trim((string) ($type === 'email' ? $user->email : $user->phone));

        $checked = app(OtpService::class)->verifyOtpChallenge($type, $value, $resolved['delivery_channel'], $code, $ip);
        if (! $checked['success']) {
            return ['status' => 'refused', 'message' => $checked['message'] ?? 'That code is not right.'];
        }

        $other = app(IdentifierResolverService::class)->findUserByIdentifier($type, $value);
        if (! $other || $other->is($user)) {
            $already = $other !== null;
            self::setIdentifier($user, $type, $value);
            Cache::forget($key);
            if ($already) { // Changed: SecurityActivity says so.
                static::logInfo('Sign-in detail verified', ['user_id' => $user->getKey(), 'type' => $type]);
            }
            // Replaced: the other devices are signed out, and the person is told (at the old email).
            if (! $already && $old !== '' && ! self::isSame($type, $old, $value)) {
                self::signOutOthers($user, $keep['token_id'] ?? null, $keep['session_id'] ?? null);
                self::tellChanged($user, $type, $old, $value);
            } elseif ($old === '') {
                self::tellChanged($user, $type, '', $value);
            }

            return ['status' => 'saved', 'message' => ($type === 'email' ? 'Email address' : 'Mobile number').($already ? ' verified.' : ' saved.')];
        }

        $what = $type === 'email' ? 'email address' : 'mobile number';
        $refusals = self::refusals($user, $other, $type);

        return [
            'status' => 'other_account',
            'message' => $refusals
                ? "This {$what} belongs to another account. ".$refusals[0]
                : "This {$what} belongs to another account. If that account is yours, you can merge the two: its registrations, payments and memberships move into this account and the other account is removed. This cannot be undone.",
            'other' => self::describe($other),
            'merge_token' => $refusals ? null : self::offer($user, $other, $type, $value),
            'refusals' => $refusals,
        ];
    }

    /**
     * Why these two accounts can't be merged here (empty: they can). Checked before
     * offering, and again when merging.
     *
     * @return array<int, string>
     */
    public static function refusals(Model $keep, Model $other, string $provedType): array
    {
        $refusals = [];
        if ($keep->is($other)) {
            return ['That is this account.'];
        }
        if (in_array($other->status ?? null, [AccountDeletion::STATUS_DELETED, self::STATUS_MERGED], true)) {
            $refusals[] = 'That account no longer exists.';
        }
        foreach ([$keep, $other] as $account) {
            if (method_exists($account, 'hasRole') && $account->hasRole('super-admin')) {
                $refusals[] = 'Accounts of super admins can\'t be merged here. Please contact support.';
                break;
            }
        }
        if (AccountDeletion::isPending($keep) || AccountDeletion::isPending($other)) {
            $refusals[] = 'One of the accounts is waiting to be deleted.';
        }
        $keepGoogle = self::googleId($keep);
        $otherGoogle = self::googleId($other);
        if ($keepGoogle && $otherGoogle && $keepGoogle !== $otherGoogle) {
            $refusals[] = 'The two accounts are linked to different Google accounts, so they can\'t be merged here.';
        }
        // Only one email and one mobile stay: the one proved, and the other kind must not clash.
        if ($provedType === 'email' && $keep->phone && $other->phone && $keep->phone !== $other->phone) {
            $refusals[] = 'The two accounts have different mobile numbers, so they can\'t be merged here.';
        }
        if ($provedType === 'phone' && $keep->email && $other->email && strcasecmp($keep->email, $other->email) !== 0) {
            $refusals[] = 'The two accounts have different email addresses, so they can\'t be merged here.';
        }
        // A Google account is found by its email: merging must not lose it.
        if ($provedType === 'email' && $keepGoogle && ! $otherGoogle && $keep->email) {
            $refusals[] = 'Your email comes from your Google account, so it can\'t be changed here.';
        }

        return array_values(array_unique($refusals));
    }

    /** A merge offer for these two, for the next step (merge_token). */
    public static function offer(Model $keep, Model $other, string $type, string $value): string
    {
        $token = Str::random(40);
        Cache::put(self::cacheKey($token), [
            'keep' => (int) $keep->getKey(),
            'other' => (int) $other->getKey(),
            'type' => $type,
            'value' => $value,
        ], now()->addMinutes(self::OFFER_MINUTES));

        return $token;
    }

    /**
     * The offer behind a merge_token, for this person only (null: none, expired or not theirs).
     *
     * @return array{other: Model, type: string, value: string}|null
     */
    public static function offered(Model $keep, string $token): ?array
    {
        $offer = $token !== '' ? Cache::get(self::cacheKey($token)) : null;
        if (! is_array($offer) || (int) ($offer['keep'] ?? 0) !== (int) $keep->getKey()) {
            return null;
        }
        $other = UserModel::query()->find($offer['other']);

        return $other ? ['other' => $other, 'type' => (string) $offer['type'], 'value' => (string) $offer['value']] : null;
    }

    /**
     * Merge: the other account's things move into $keep (see the class comment).
     *
     * @return array<int, string> notes for the person (e.g. both accounts were in one event)
     *
     * @throws \RuntimeException with the refusal when it can't be done
     */
    public static function merge(Model $keep, string $token): array
    {
        $offer = self::offered($keep, $token);
        if (! $offer) {
            throw new \RuntimeException('This has expired. Please confirm the email or mobile number again.');
        }
        $other = $offer['other'];
        if ($refusals = self::refusals($keep, $other, $offer['type'])) {
            throw new \RuntimeException($refusals[0]);
        }

        // Who to tell afterwards, taken before the other account is cleared.
        $keepOldEmail = trim((string) $keep->email);
        $otherOldEmail = trim((string) $other->email);
        $otherValues = AccountEmails::valuesFor($other);

        // The two accounts' changes are one entry in the activity log.
        $rolesBefore = SecurityActivity::roleIds($keep);
        $notes = SecurityActivity::quietly(fn () => Deploying::work('accounts being merged', fn () => DB::transaction(function () use ($keep, $other, $offer) {
            $notes = AccountLifecycle::move((int) $other->getKey(), (int) $keep->getKey());

            // The platform's roles: both accounts' (the stronger kept).
            if (method_exists($other, 'getRoleNames') && method_exists($keep, 'assignRole')) {
                foreach ($other->getRoleNames() as $role) {
                    if (! $keep->hasRole($role)) {
                        $keep->assignRole($role);
                    }
                }
            }

            $otherEmail = $other->email;
            $otherEmailVerified = $other->email_verified_at;
            $otherPhone = $other->phone;
            $otherPhoneVerified = $other->phone_verified_at;
            $otherGoogle = self::googleId($other);

            // The other account stops: signed out, its sign-in details free for this one.
            AccountDeletion::signOutEverywhere($other);
            $other->forceFill([
                'email' => null, 'email_verified_at' => null, 'phone' => null, 'phone_verified_at' => null,
                'password' => Hash::make(Str::random(40)), 'remember_token' => null, 'status' => self::STATUS_MERGED,
            ])->save();
            UserMeta::query()->where('ref_parent', $other->getKey())->where('meta_key', 'google_id')->delete();
            UserMeta::query()->updateOrCreate(['ref_parent' => $other->getKey(), 'meta_key' => 'merged_into'], ['meta_value' => (string) ($keep->uid ?? $keep->getKey()), 'status' => 'active']);

            // The one proved is this account's now; the other kind comes over when this one has none.
            self::setIdentifier($keep, $offer['type'], $offer['value']);
            if ($offer['type'] === 'email' && ! $keep->phone && $otherPhone) {
                $keep->forceFill(['phone' => $otherPhone, 'phone_verified_at' => $otherPhoneVerified])->save();
            }
            if ($offer['type'] === 'phone' && ! $keep->email && $otherEmail) {
                $keep->forceFill(['email' => $otherEmail, 'email_verified_at' => $otherEmailVerified])->save();
            }
            if ($otherGoogle && ! self::googleId($keep)) {
                UserMeta::query()->updateOrCreate(['ref_parent' => $keep->getKey(), 'meta_key' => 'google_id'], ['meta_value' => $otherGoogle, 'status' => 'active']);
            }

            return $notes;
        })));

        Cache::forget(self::cacheKey($token));
        ActivityLog::record('user-management.accounts_merged', $keep, [
            'other_account' => (string) ($other->uid ?? $other->getKey()),
            'role_ids_added' => array_values(array_diff(SecurityActivity::roleIds($keep), $rolesBefore)) ?: null,
        ]);
        self::tellCombined($keep->fresh(), $other, $keepOldEmail, $otherOldEmail, $otherValues);
        static::logInfo('Accounts merged', ['kept' => $keep->getKey(), 'other' => $other->getKey(), 'notes' => count($notes)]);

        return $notes;
    }

    /** What the person is shown about the other account (masked: they proved only one detail). */
    public static function describe(Model $other): array
    {
        $resolver = app(IdentifierResolverService::class);

        return [
            'email' => $other->email ? $resolver->maskIdentifier('email', (string) $other->email) : null,
            'phone' => $other->phone ? $resolver->maskIdentifier('phone', (string) $other->phone) : null,
            'since' => $other->created_at?->toIso8601String(),
        ];
    }

    /** Their other sessions and app tokens end; the one making the change stays signed in. */
    public static function signOutOthers(Model $user, ?int $keepTokenId, ?string $keepSessionId): void
    {
        $keepTokens = array_filter([$keepTokenId]);
        // The admin pages' token of older versions goes too: the session kept doesn't need it.
        UserMeta::query()->where('ref_parent', $user->getKey())->whereIn('meta_key', LoginHelper::WEB_TOKEN_METAS)->delete();
        if (method_exists($user, 'tokens')) {
            $user->tokens()->when($keepTokens, fn ($q) => $q->whereNotIn('id', $keepTokens))->delete();
        }
        if (config('session.driver') === 'database') {
            $table = (string) (config('session.table') ?: 'sessions');
            if (\Illuminate\Support\Facades\Schema::hasTable($table)) {
                DB::table($table)->where('user_id', $user->getKey())->when($keepSessionId, fn ($q) => $q->where('id', '!=', $keepSessionId))->delete();
            }
        }
        // "Remember me" on other browsers stops working.
        $user->forceFill(['remember_token' => Str::random(60)])->save();
    }

    /**
     * Everyone is told: the account kept (its email now), its old email when merging replaced
     * it, and the other account's email, which no longer signs in. Each address once.
     */
    private static function tellCombined(Model $keep, Model $other, string $keepOldEmail, string $otherOldEmail, array $otherValues): void
    {
        AccountEmails::send(AccountEmails::MERGED, $keep);
        $told = [mb_strtolower(trim((string) $keep->email))];
        if ($keepOldEmail !== '' && ! in_array(mb_strtolower($keepOldEmail), $told, true)) {
            AccountEmails::deliver(AccountEmails::MERGED, $keepOldEmail, AccountEmails::valuesFor($keep), (int) $keep->getKey());
            $told[] = mb_strtolower($keepOldEmail);
        }
        if ($otherOldEmail !== '' && ! in_array(mb_strtolower($otherOldEmail), $told, true)) {
            $resolver = app(IdentifierResolverService::class);
            $into = trim((string) $keep->email) !== ''
                ? $resolver->maskIdentifier('email', (string) $keep->email)
                : $resolver->maskIdentifier('phone', (string) $keep->phone);
            AccountEmails::deliver(AccountEmails::MERGED_AWAY, $otherOldEmail, $otherValues + ['into' => $into], (int) $other->getKey());
        }
    }

    /**
     * The notice of a sign-in detail changed, added ($old empty) or removed ($new empty): to the
     * old email when the email changed, else to the account's email (an email added: nobody else
     * to tell).
     */
    public static function tellChanged(Model $user, string $type, string $old, string $new): void
    {
        $resolver = app(IdentifierResolverService::class);
        $what = $type === 'email' ? 'email address' : 'mobile number';
        $oldShown = $type === 'email' || $old === '' ? $old : $resolver->maskIdentifier('phone', $old);
        $newShown = $new === '' ? '' : $resolver->maskIdentifier($type, $new);
        $change = match (true) {
            $old === '' => "The {$what} {$newShown} was added to your account: it can sign in now.",
            $new === '' => "The {$what} {$oldShown} was removed from your account: it no longer signs in.",
            default => "The {$what} you sign in with was changed from {$oldShown} to {$newShown}. We signed you out on your other devices.",
        };
        AccountEmails::deliver(
            AccountEmails::SIGN_IN_CHANGED,
            $type === 'email' ? $old : (string) $user->email,
            AccountEmails::valuesFor($user) + ['change' => $change],
            (int) $user->getKey()
        );
    }

    private static function recheckKey(Model $user, array $resolved): string
    {
        return 'account-recheck:'.$user->getKey().':'.sha1(mb_strtolower($resolved['identifier_type'].':'.$resolved['normalized_identifier']));
    }

    private static function verified(Model $user, string $kind): bool
    {
        return $kind === 'email'
            ? trim((string) $user->email) !== '' && ! empty($user->email_verified_at)
            : trim((string) $user->phone) !== '' && ! empty($user->phone_verified_at);
    }

    private static function isSame(string $type, string $a, string $b): bool
    {
        return $type === 'email' ? strcasecmp($a, $b) === 0 : $a === $b;
    }

    /** "a***@x.com", or "+91 ••••0123 on WhatsApp". */
    private static function where(array $resolved): string
    {
        return $resolved['masked_identifier'].($resolved['delivery_channel'] === 'whatsapp' ? ' on WhatsApp' : '');
    }

    /** Add or change the account's email or mobile, proved by a code (so verified). */
    private static function setIdentifier(Model $user, string $type, string $value): void
    {
        if ($type === 'email') {
            $user->forceFill(['email' => $value, 'email_verified_at' => now()])->save();

            return;
        }
        $user->forceFill(['phone' => $value, 'phone_verified_at' => now()])->save();
        PhoneConfirmation::confirm($user);
    }

    /** Their email is the one Google signs them in by: it changes in Google, not here. */
    public static function emailFromGoogle(Model $user): bool
    {
        return ! empty($user->email) && self::googleId($user) !== null;
    }

    private static function googleId(Model $user): ?string
    {
        $id = UserMeta::query()->where('ref_parent', $user->getKey())->where('meta_key', 'google_id')->value('meta_value');

        return $id !== null && $id !== '' ? (string) $id : null;
    }

    private static function cacheKey(string $token): string
    {
        return 'account-merge:'.hash('sha256', $token);
    }
}
