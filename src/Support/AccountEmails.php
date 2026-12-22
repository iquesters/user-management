<?php

namespace Iquesters\UserManagement\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Iquesters\Foundation\System\Traits\Loggable;

/**
 * The emails about deleting an account (Support\AccountDeletion) and merging two
 * (Support\AccountMerge), worded like Wiimo's:
 *   - scheduled:       "Your account is scheduled for deletion" (when it is asked for)
 *   - still scheduled: someone signed in while it waits; signing in does not keep it
 *   - cancelled:       "Welcome back" (Keep my account)
 *   - deleted:         the last email, when the wait is over
 *   - merged:          two accounts were merged into this one
 * With iquesters/notifications installed they are app messages (wording editable by
 * super-admins in Notifications → Templates, always sent); without it, the same wording
 * in a built-in email. Sent after the page has answered, never holding it up.
 */
class AccountEmails
{
    use Loggable;

    public const SCHEDULED = 'account.deletion_scheduled';

    public const STILL_SCHEDULED = 'account.deletion_still_scheduled';

    public const CANCELLED = 'account.deletion_cancelled';

    public const DELETED = 'account.deleted';

    /** Two accounts were merged into this one (Support\AccountMerge). */
    public const MERGED = 'account.merged';

    /** To the other account's email: it was merged into another account (Support\AccountMerge). */
    public const MERGED_AWAY = 'account.merged_away';

    /** The email or mobile they sign in with was changed (Support\AccountMerge). */
    public const SIGN_IN_CHANGED = 'account.sign_in_changed';

    private const TYPES = 'Iquesters\Notifications\Support\NotificationTypes';

    private const SENDER = 'Iquesters\Notifications\Notifications';

    /** The wording of each email (Markdown, {{placeholders}}). */
    public static function definitions(): array
    {
        $vars = [
            'name' => 'Their name',
            'app' => 'The app\'s name',
            'date' => 'The day the account is deleted',
            'account' => 'Which account (its email or masked mobile)',
            'sign_in_url' => 'The sign-in page',
            'app_url' => 'The app\'s home page',
        ];
        $sample = ['name' => 'Asha', 'app' => 'TTV Alumni', 'date' => '8 January 2027', 'account' => 'asha@example.com', 'sign_in_url' => 'https://example.com/login', 'app_url' => 'https://example.com'];

        return [
            self::SCHEDULED => [
                'label' => 'Account deletion scheduled',
                'description' => 'Sent when someone asks to delete their account: when it will be deleted, and how to keep it.',
                'subject' => 'Your {{app}} account is scheduled for deletion',
                'body' => "Hi {{name}},\n\nWe received a request to delete your **{{app}}** account ({{account}}).\n\nYour account will be deleted on **{{date}}**. Until then you can change your mind: sign in again and choose **Keep my account**.\n\nIf you did not ask for this, sign in now to keep it.\n\n[Sign in to keep my account]({{sign_in_url}})\n\nThe {{app}} team",
                'variables' => $vars,
                'sample' => $sample,
            ],
            self::STILL_SCHEDULED => [
                'label' => 'Signed in to an account waiting to be deleted',
                'description' => 'Sent when someone signs in to an account that is waiting to be deleted: signing in alone does not keep it.',
                'subject' => 'Your {{app}} account is still scheduled for deletion',
                'body' => "Hi {{name}},\n\nSomeone just signed in to your **{{app}}** account ({{account}}), which is scheduled for deletion on **{{date}}**.\n\nTo keep your account, open {{app}} and choose **Keep my account**. If you do nothing, it is still deleted on that date.\n\nIf this was not you, you do not need to do anything.\n\n[Open {{app}}]({{sign_in_url}})\n\nThe {{app}} team",
                'variables' => $vars,
                'sample' => $sample,
            ],
            self::CANCELLED => [
                'label' => 'Account deletion cancelled',
                'description' => 'Sent when someone chooses Keep my account.',
                'subject' => 'Welcome back: your {{app}} account deletion is cancelled',
                'body' => "Hi {{name}},\n\nWelcome back. Your account deletion has been cancelled and your account stays as it was.\n\n[Open {{app}}]({{app_url}})\n\nThe {{app}} team",
                'variables' => $vars,
                'sample' => $sample,
            ],
            self::DELETED => [
                'label' => 'Account deleted',
                'description' => 'The last email, when the wait is over and the account is deleted.',
                'subject' => 'Your {{app}} account has been deleted',
                'body' => "Hi {{name}},\n\nYour **{{app}}** account ({{account}}) has been deleted.\n\nThis is the last email we will send you. You are always welcome to create a new account.\n\nThe {{app}} team",
                'variables' => $vars,
                'sample' => $sample,
            ],
            self::MERGED => [
                'label' => 'Accounts merged',
                'description' => 'Sent when someone merges another account of theirs into this one.',
                'subject' => 'Your {{app}} accounts were merged',
                'body' => "Hi {{name}},\n\nTwo **{{app}}** accounts were merged into one ({{account}}): your registrations, payments and memberships are now together in a single account.\n\nIf this was not you, reply to this email right away.\n\n[Open {{app}}]({{app_url}})\n\nThe {{app}} team",
                'variables' => $vars,
                'sample' => $sample,
            ],
            self::MERGED_AWAY => [
                'label' => 'Account merged into another',
                'description' => 'Sent to the email of the account that went away when two accounts were merged: it no longer signs in.',
                'subject' => 'Your {{app}} account was merged into another account',
                'body' => "Hi {{name}},\n\nYour **{{app}}** account ({{account}}) was merged into another account ({{into}}): its registrations, payments and memberships are there now, and this email no longer signs in to {{app}}.\n\nIf this was not you, reply to this email right away so we can secure your account.\n\nThe {{app}} team",
                'variables' => $vars + ['into' => 'The account it went into (masked)'],
                'sample' => $sample + ['into' => 'as***@example.org'],
            ],
            self::SIGN_IN_CHANGED => [
                'label' => 'Sign-in details changed',
                'description' => 'Sent when the email or mobile someone signs in with is changed, added or removed: to the old email, or to their email when it is the mobile.',
                'subject' => 'Your {{app}} sign-in details were changed',
                'body' => "Hi {{name}},\n\n{{change}}\n\nIf this was you, there is nothing more to do.\n\nIf this was not you, reply to this email right away so we can secure your account.\n\nThe {{app}} team",
                'variables' => $vars + ['change' => 'What changed (from, to; added; removed)'],
                'sample' => $sample + ['change' => 'The email address you sign in with was changed from asha@example.com to as***@example.org. We signed you out on your other devices.'],
            ],
        ];
    }

    public static function viaNotifications(): bool
    {
        return class_exists(self::TYPES) && class_exists(self::SENDER) && app()->bound(self::TYPES);
    }

    /** Declare the emails to the notifications module (the service provider's boot). */
    public static function register(): void
    {
        if (! self::viaNotifications()) {
            return;
        }
        foreach (self::definitions() as $type => $definition) {
            app(self::TYPES)->register($type, [
                'label' => $definition['label'],
                'description' => $definition['description'],
                'module' => 'user-management',
                // The app's message, not an organisation's; always sent (it is about their account).
                'platform' => true,
                'required' => true,
                'variables' => $definition['variables'],
                'sample' => $definition['sample'],
                'defaults' => ['email' => ['subject' => $definition['subject'], 'body' => $definition['body']]],
            ]);
        }
    }

    /**
     * Send one of them to the person (nothing when they have no email address).
     * $deleteOn: the day the account is deleted (scheduled, still scheduled).
     */
    public static function send(string $type, Model $user, ?\DateTimeInterface $deleteOn = null): void
    {
        // The account deleted email: the person is gone, so it is not linked to them in Sent messages.
        self::deliver($type, (string) ($user->email ?? ''), self::valuesFor($user, $deleteOn), $type === self::DELETED ? null : (int) $user->getKey());
    }

    /**
     * The values the emails fill in, taken now (before an account is wiped, for its last email).
     *
     * @return array<string, string>
     */
    public static function valuesFor(Model $user, ?\DateTimeInterface $deleteOn = null): array
    {
        return [
            'name' => self::firstName($user),
            'app' => self::appName(),
            // In their own time zone and date format (Settings, else their device at sign-in).
            'date' => $deleteOn ? \Iquesters\Foundation\Support\LocalTime::as(
                TimePreferences::forUser($user),
                fn () => \Iquesters\Foundation\Support\LocalTime::show($deleteOn, 'date')
            ) : '',
            'account' => self::which($user),
            'sign_in_url' => route('login'),
            'app_url' => url('/'),
        ];
    }

    /** Send one of them to an address (nothing when there is none). */
    public static function deliver(string $type, string $email, array $values, ?int $userId): void
    {
        $email = trim($email);
        if ($email === '' || ! isset(self::definitions()[$type])) {
            return;
        }

        if (self::viaNotifications()) {
            (self::SENDER)::send($type, null, ['email' => $email, 'name' => $values['name'], 'user_id' => $userId], $values);

            return;
        }

        dispatch(function () use ($type, $email, $values) {
            try {
                self::sendBuiltIn($type, $email, $values);
            } catch (\Throwable $e) {
                static::logError("Account email {$type} not sent: ".$e->getMessage());
            }
        })->afterResponse();
    }

    /** Without the notifications module: the same wording in the built-in email. */
    public static function sendBuiltIn(string $type, string $email, array $values): void
    {
        $definition = self::definitions()[$type];
        $fill = fn (string $text, bool $escape) => preg_replace_callback('/\{\{\s*([a-z_]+)\s*\}\}/', fn ($m) => $escape ? e((string) ($values[$m[1]] ?? '')) : (string) ($values[$m[1]] ?? ''), $text);
        $subject = $fill($definition['subject'], false);
        $html = Str::markdown($fill($definition['body'], true), ['html_input' => 'strip', 'allow_unsafe_links' => false]);

        Mail::html(view('usermanagement::emails.notice', [
            'subject' => $subject,
            'bodyHtml' => $html,
            'app' => $values['app'],
            'logoUrl' => self::appLogoUrl(),
        ])->render(), function ($message) use ($email, $subject, $values) {
            $message->to($email)->subject($subject)->from(config('mail.from.address'), $values['app']);
        });
    }

    /** Which account: its email, else its mobile with only the last digits shown. */
    private static function which(Model $user): string
    {
        $email = trim((string) ($user->email ?? ''));
        if ($email !== '') {
            return $email;
        }
        $phone = preg_replace('/\D+/', '', (string) ($user->phone ?? ''));

        return $phone !== '' ? 'mobile ending '.substr($phone, -4) : 'your account';
    }

    private static function firstName(Model $user): string
    {
        $name = trim((string) (\Iquesters\Foundation\Support\PersonName::real($user) ?? ''));

        return $name !== '' ? Str::before($name, ' ') : 'there';
    }

    private static function appName(): string
    {
        $assets = 'Iquesters\UserInterface\Support\Assets';
        try {
            $name = class_exists($assets) ? trim((string) $assets::appName()) : '';
        } catch (\Throwable) {
            $name = '';
        }

        return $name !== '' ? $name : (string) config('app.name');
    }

    private static function appLogoUrl(): ?string
    {
        $assets = 'Iquesters\UserInterface\Support\Assets';
        try {
            $url = class_exists($assets) ? trim((string) $assets::logoUrl()) : '';
        } catch (\Throwable) {
            $url = '';
        }
        if ($url === '') {
            return null;
        }
        $url = preg_match('#^(https?:)?//#i', $url) || str_starts_with($url, 'data:') ? $url : url($url);

        return preg_match('#^https?://(localhost|127\.0\.0\.1|\[::1\])([:/]|$)#i', $url) ? null : $url;
    }
}
