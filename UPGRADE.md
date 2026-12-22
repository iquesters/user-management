# Upgrading iquesters/user-management

## Unreleased (the shared sign-in API)

- Run `php artisan user-management:seed`: the sign-in and account forms (such as
  `account-data-code`), the History tab and the users' definitions come from it.
- **Update user-interface together with this version.** The admin pages have no API token any more:
  their scripts use the session. After updating, publish the assets
  (`php artisan vendor:publish --tag=laravel-assets --force`) and run
  `php artisan user-management:prune-tokens` once: it ends the old full-rights tokens at once
  instead of at the next daily run. Nobody is signed out.
- A page left open longer than the session (`SESSION_LIFETIME`) asks to reload and sign in again;
  before, the token kept its tables and forms working.
- Your own code that called the API with `LoginHelper::get_sanctum_token()` or the page's
  `sanctum-token` meta: send the session cookie and `X-CSRF-TOKEN` instead.
- **The website signs in through `/api/user-management/v1/auth/*`.** A request counts as the
  website only when its host is in Sanctum's stateful list (`sanctum.stateful`; by default
  `APP_URL`'s host and localhost). A site opened at another address (e.g. `www.` while `APP_URL`
  has none, or a second domain) must add it: `SANCTUM_STATEFUL_DOMAINS=example.com,www.example.com`.
  Otherwise the code step says "Signing in from this address is not set up" and logs the host.
  (With the user-interface of this release such an address counts by itself.)
- With reCAPTCHA on, the website's first sign-in step must pass it again (as before this
  change), and a code is sent only for the email or mobile that step checked.

## 2.6 → 2.7

- **The auth pages render form schemas by default** (`auth_form_type` default `schema`, was
  `classic`). Run `php artisan user-management:seed` so every schema exists (new:
  `password-confirm-form`, `verification-send-form`, `logout-form`, `unified-register-details`).
  A site that set `auth_form_type` keeps its value; to keep the hand-written forms for now, set it
  to `classic`. `classic` and `both` are **deprecated** and removed in 3.0.
- The older unified sign-in step routes (`POST auth/identify`, `auth/otp/*`,
  `auth/register/complete`) are deprecated and removed in 3.0; they still work. See CHANGELOG.

## 1.x → 2.0

Upgrade together with foundation, user-interface and organisation; follow foundation's
`UPGRADE.md` first (requirements, migrations, admin roles).

### Breaking changes
- **Settings moved to the database.** `config/user-management.php` and its `.env` keys
  (`USER_MANAGEMENT_*`, `USERMANAGEMENT_*`, `ORGANISATION_NEEDED`) are no longer read. Set the values
  in the DB-backed conf (config screen, or `master_data_metas`); see `docs/developer/configuration.md`.
  Then remove your published `config/user-management.php`.
- **User model.** `App\Models\User` needs the `HasUserManagement` trait and fillable `uid`, `phone`,
  `status`. This is applied automatically on `composer update` (`package:discover`); check the
  output, or add it by hand (see README).
- **First-run setup gate.** Login and registration redirect to `/setup` until setup has been
  submitted. Existing installs that already have users count as set up.
- `google/apiclient` is no longer used (Google ID tokens are verified directly).
- `routes/api.php` is removed (it was empty; the auth endpoints live in `routes/auth.php`).
- Registration JSON no longer echoes the submitted data (it contained the password) or raw
  exception messages.

### New settings (defaults keep 1.x behaviour)
- `auth_form_type`: `classic` (default), `schema` or `both` for the auth pages.
