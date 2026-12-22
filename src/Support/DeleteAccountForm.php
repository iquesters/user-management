<?php

namespace Iquesters\UserManagement\Support;

use Iquesters\UserInterface\Support\LiveForms;

/**
 * The form "user-delete-account" (Settings → Your data & account): one box to tick, then a
 * countdown (AccountDeletion). Built when it is opened, so the box always says the days the
 * setting account_deletion_days has now.
 */
final class DeleteAccountForm
{
    public static function register(): void
    {
        // "account-email": @deprecated since 2.8, the same form; kept for pages that name it.
        LiveForms::register('user-delete-', fn (string $which): ?array => in_array($which, ['account', 'account-email'], true) ? self::schema() : null);
    }

    public static function schema(): array
    {
        return [
            // Sent as POST + _method=DELETE: the JSON client sends no body with DELETE.
            'endpoint' => '/profile',
            'method' => 'POST',
            'allowCancel' => false,
            'modes' => ['edit' => ['allowCancel' => false]],
            'defaultFieldSize' => 12,
            'submitButtonLabel' => 'Delete account',
            'actions' => [[
                'type' => 'submit',
                'route' => '#',
                'text' => 'Delete account',
                'element' => ['type' => 'button', 'color' => 'danger', 'variant' => 'outline', 'size' => 'sm'],
                'align' => 'end',
                'row' => 0,
            ]],
            'fields' => [
                ['id' => '_method', 'type' => 'hidden', 'default' => 'DELETE'],
                // The name stays: the website and the apps send accept_terms too.
                ['id' => 'accept_terms', 'type' => 'checkbox', 'required' => true, 'label' => 'I understand my account will be deleted after '.AccountDeletion::days().' days.'],
            ],
        ];
    }
}
