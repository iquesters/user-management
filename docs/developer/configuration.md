# Configuration (Developer)

## Source

All runtime settings come from the database, read through:

```php
ConfProvider::from(Module::USER_MGMT)->signin_flow;
```

- Defaults are defined in `src/Config/UserManagementConf.php` (`prepareDefault()`).
- `php artisan user-management:seed` writes those defaults into `master_data` / `master_data_metas`.
  It overwrites existing values with the defaults, so on a live install add a new key as a single row instead.
- A key missing from the DB falls back to its default (a warning is logged).

There is no `config/user-management.php` and no `.env` keys; the DB is the only source.

## Keys

| Key | DB meta key | Default | Purpose |
|---|---|---|---|
| `auth_layout` | `AUTH_LAYOUT` | `usermanagement::layouts.package` | Layout for auth pages (user-interface's layout wins when installed) |
| `app_layout` | `APP_LAYOUT` | `usermanagement::layouts.app` | Layout for app pages |
| `logo` | `LOGO` | `img/logo.png` | Logo on auth pages (URL, path or package asset) |
| `default_user_role` | `DEFAULT_USER_ROLE` | `user` | Role given to new users |
| `default_auth_route` | `DEFAULT_AUTH_ROUTE` | `dashboard` | Redirect after login |
| `organisation_needed` | `ORGANISATION_NEEDED` | `false` | Require an organisation for users |
| `signin_identifier` | `SIGNIN_IDENTIFIER` | `email` | Identifier used to sign in |
| `signin_flow` | `SIGNIN_FLOW` | `classic` | `classic` or `unified` sign-in |
| `auth_form_type` | `AUTH_FORM_TYPE` | `schema` | Which form auth pages render (see below) |
| `recaptcha.*` | `$RECAPTCHA~…` | disabled | reCAPTCHA v3: `enabled`, `site_key`, `secret_key` |
| `social_login.*` | `$SOCIAL_LOGIN~…` | disabled | See [social-login-configuration.md](social-login-configuration.md) |
| `whatsapp_login.*` | `$WHATSAPP_LOGIN~…` | disabled | WhatsApp OTP login |
| `registration_fields.*` | `$REGISTRATION_FIELDS~…` | none | Extra fields collected at registration |
| `default_dial_code` | `DEFAULT_DIAL_CODE` | empty | Sign-in: a mobile typed without `+` (and sent without a country code) is read as a number of this code, e.g. `+91`; empty = kept as typed ([app-sign-in-api.md](app-sign-in-api.md#sign-in-with-a-code-email-or-whatsapp)) |
| `account_deletion_days` | `ACCOUNT_DELETION_DAYS` | `30` | Deleting an account waits this many days (1–365) before it is wiped; signing in and choosing Keep my account stops it ([app-sign-in-api.md](app-sign-in-api.md#deleting-the-account)) |
| `codes_per_address_hourly` | `CODES_PER_ADDRESS_HOURLY` | `5` | Sign-in codes one email or mobile is sent in an hour from one network; from anywhere, 3 times as many. Only codes really sent count (0: no limit) |
| `app_sign_in_per_ip_hourly` | `APP_SIGN_IN_PER_IP_HOURLY` | `60` | Identify and code requests in an hour from one network, for requests reCAPTCHA didn't check: the apps, and the website's pages while reCAPTCHA is off (0: no limit). The older sign-in steps (`auth/identify`, `auth/otp/send`, `auth/otp/resend`) have the same number, counted on their own |
| `app_whatsapp_codes_hourly` | `APP_WHATSAPP_CODES_HOURLY` | `300` | WhatsApp codes (paid per message) in an hour for all those requests together (0: no limit) |
| `sign_in_requests_per_minute` | `SIGN_IN_REQUESTS_PER_MINUTE` | `1000` | Sign-in calls (identify, ask for a code, enter it, Google) one address may make in a minute; more get `429`. A website that asks for all its visitors comes from one address, so keep it well above the people signing in there in a busy minute |

## Auth form type

`auth_form_type` controls the login, register, forgot password, reset password, setup,
confirm password and verify email pages:

| Value | Renders |
|---|---|
| `schema` (default since 2.7) | The form-schema form only (needs iquesters/user-interface and seeded schemas) |
| `classic` (**deprecated**, removed in 3.0) | The hand-written Blade form only |
| `both` (**deprecated**, removed in 3.0) | Both side by side (for comparing while building schemas) |

Unknown values become `schema`; without user-interface installed (no form engine) the pages fall
back to `classic`.

Every auth form is a form schema, seeded by `php artisan user-management:seed`:

| Page | Form schema(s) |
|---|---|
| Login | `login-with-password` |
| Register | `register` |
| Setup | `setup-form` |
| Forgot / reset password | `password_reset_link-form`, `password_reset-form` |
| Confirm password | `password-confirm-form` |
| Verify email | `verification-send-form`, `logout-form` |
| Accept terms | `accept-terms`, `logout-form` |
| Delete account (Settings) | `user-delete-account` (`user-delete-account-email`: the same, deprecated) |
| Download my data: the code (Settings → Your data & account) | `account-data-code` |
| Keep my account | `account-keep`, `logout-form` |
| Settings → Sign-in details (add or change email or mobile, combine accounts) | `account-contact`, `account-contact-verify`, `account-merge` |
| Unified sign-in | `unified-identify-email`, `unified-identify-phone`, `unified-verify-otp`, `unified-login-with-password`, `unified-register-details` |

`unified-register-details` (a new account's sign-up fields) is built from the `registration_fields`
settings by `AuthFormSchema::syncRegistrationDetails()`, on seeding and whenever the sign-in page
opens, so it follows the settings. Its fields are marked `meta`: the form sends them as `meta`, which
the sign-in API reads as the sign-up fields.
Resolved by `Support\AuthFormSchema::formType()` / `showsClassic()` / `showsSchema()`.

Both forms support:

- **reCAPTCHA** – the classic form uses `recaptcha.js`; the schema form gets a `recaptchaAction` and
  `form.js` fetches a v3 token before submitting. Actions match the server rules:
  `login`, `register`, `password_reset_link`, `password_reset`.
- **Social login** – rendered under whichever form is shown (once, in the classic column, when `both`).

Pages showing a single form use a narrow auth card (`@section('auth-card-class', 'col-md-7 col-lg-4')`);
`both` keeps the wide card.
