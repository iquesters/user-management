<?php

namespace Iquesters\UserManagement\Services\SignIn;

use Illuminate\Database\Eloquent\Model;

/**
 * What a sign-in step came to: signed in (a user, maybe just created), or refused
 * (a message, and the field it belongs to, or several field errors).
 *
 * How the person stays signed in (a browser session or an app token) is up to the
 * caller; the outcome is the same for both.
 */
final class SignInOutcome
{
    /** @param array<string, array<int, string>> $errors */
    private function __construct(
        public readonly bool $ok,
        public readonly ?Model $user = null,
        public readonly bool $created = false,
        public readonly string $message = '',
        public readonly array $errors = [],
    ) {}

    public static function signedIn(Model $user, bool $created = false): self
    {
        return new self(true, $user, $created, $created ? 'Account created and signed in.' : 'Signed in.');
    }

    public static function refused(string $message, string $field): self
    {
        return new self(false, message: $message, errors: [$field => [$message]]);
    }

    /** @param array<string, array<int, string>> $errors */
    public static function invalid(array $errors, string $message): self
    {
        return new self(false, message: $message, errors: $errors);
    }
}
