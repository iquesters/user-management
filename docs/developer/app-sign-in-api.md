# Sign-in API for apps

Base: `/api/user-management/v1/auth` (declared in `composer.json` → `extra.platform.api`, loaded by foundation's ModuleApi). JSON in, JSON out. Controller: `src/Http/Controllers/Api/AppAuthController.php`.

Every answer comes in foundation's standard envelope, like every module API: the data under `response_schema.data`, a refused field's messages under `response_schema.errors`, and `success`, `status` (the HTTP code) and `message` on top:

```json
{"success": true, "status": 200, "message": "Signed in.",
 "response_schema": {"data": {...}, "errors": null, "meta": null, "links": null}, "ui_context": {...}}
```

The examples below show only `response_schema.data` (or `response_schema.errors`).

The same accounts, codes and rules as the website's sign-in, without a browser session. A successful sign-in returns a **Sanctum token for that device**; the app keeps it in secure storage (Expo: `expo-secure-store`) and sends it on every call as `Authorization: Bearer <token>`.

## Sign in with a code (email or WhatsApp)

1. `POST code/request`

   ```json
   {"identifier": "pritam@example.com"}
   ```
   `identifier` is an email address or a mobile number (`+919800000001`, or a number with `country_dial_code`). A code goes by email, or by WhatsApp for a number.

   A number typed without `+` and sent without `country_dial_code` is read with the setting `default_dial_code` (e.g. `+91`), as dialled in that country: `98000 00001`, `098000 00001` and `91 98000 00001` are all `+919800000001`. With the setting empty (the default) it stays as typed. A number with `+`, or with `country_dial_code`, keeps its own code.

   `response_schema.data`:

   ```json
   {"status": "new", "identifier_type": "email", "delivery_channel": "email",
    "masked_identifier": "pr****@example.com", "cooldown_seconds": 60,
    "terms_required": true, "terms_links": [...], "registration_fields": []}
   ```
   `status`: `existing` (signing in) or `new` (the account is made in step 2). For a new account, show the Terms agreement and any `registration_fields` **before** step 2.

2. `POST code/verify`

   ```json
   {"identifier": "pritam@example.com", "code": "482913",
    "device_name": "Pixel 7", "device_id": "<a stable id of this install>",
    "accept_terms": true, "name": "Pritam Bag", "fields": {}, "deletion_gate": true}
   ```
   - `device_id`: the same id signing in again replaces this device's old token (one token per device).
   - `deletion_gate`: send `true` when the app shows the "Keep my account" screen (see [Deleting the account](#deleting-the-account)). Without it, signing in to an account waiting to be deleted stops the deletion.
   - `accept_terms` is needed whenever `terms_required` was `true` in step 1: for a new account, and at the first sign-in to one another person asked for (`status` is `existing` then). New account: `name` is optional. Without it the name is guessed from the email or phone and **not** treated as the person's own (forms leave *Name* empty).

   `response_schema.data`:

   ```json
   {"token": "12|abc…", "token_type": "Bearer", "created": true, "deletion_cancelled": false,
    "user": {"uid": "…", "name": "Pritam", "own_name": null, "email": "…", "email_verified": true,
             "phone": null, "phone_verified": false, "picture": null, "name_confirmed": false, "terms_accepted": true,
             "deletion_pending": false, "delete_after": null}}
   ```
   `picture`: the person's picture, the one they uploaded (a signed link, `profile.picture.shared`, that works without a session) else the one Google shared; `null` when there is none (show the initial).
   `201` when the account was just made, `200` when signing in. A wrong or expired code: `422` with `response_schema.errors.code`.

## Sign in with Google

`POST google` with the ID token from Google sign-in in the app (`@react-native-google-signin/google-signin`, configured with the **web client id** of the Google provider in the user-management settings, so the token's audience is that client):

```json
{"id_token": "eyJ…", "device_name": "Pixel 7", "device_id": "…", "accept_terms": true}
```

The account with that Google email, made on first sign-in (`accept_terms` needed then, and at the first sign-in to an account another person asked for). `404` when Google sign-in is switched off; `422` when the token can't be checked.

`GET options` (no token) says how one can sign in here: `{google: {enabled, client_id}, phone_codes}`. `phone_codes` is whether a code can go to a mobile (WhatsApp sign-in on); the apps hide *Verify* on a form's mobile while it is `false`.

## With the token

| Call | Does |
| --- | --- |
| `GET me` | `response_schema.data.user`: the signed-in person (as above) |
| `PATCH me` with `{"name": "…"}` | Saves their own name (e.g. a "What should we call you?" step after the first sign-in, when `name_confirmed` is false); marked as theirs like Settings, so forms prefill it |
| `POST logout` | Signs this device out (its token is removed) |
| `GET devices` | `response_schema.data.devices`: `id`, `name`, `last_used_at`, `signed_in_at`, `this_device` |
| `DELETE devices/{id}` | Signs that device out (e.g. a lost phone) |
| `POST me/data/code` (no body) | Download my data, step 1: a code to the person's own confirmed email, else mobile: `delivery_channel`, `masked_identifier`, `cooldown_seconds`. No confirmed one: `422` on `contact` |
| `POST me/data` with `{"code": "…"}` | Step 2: `file` (everything the modules keep about them, as `php artisan person:export` makes) and `file_name` to save it under. Only that code works, once; a wrong one: `422` on `code`. 3 files an hour (`429`; wrong codes don't count). The activity log says it was downloaded, not what was in it |
| `GET me/deletion` | Before "Delete your account?": `days`, `can_delete`, `blockers` (what to settle first) |
| `DELETE me` with `{"accept_terms": true}` | Starts the countdown to delete the account (app stores require it in the app); see below |
| `POST me/cancel-deletion` with `{"accept_terms": true}` | "Keep my account" |
| `POST me/contact/code` with `{"identifier": "…"}` | Add or change the email or mobile: a code to it; see [Email, mobile and combining accounts](#email-mobile-and-combining-accounts) |
| `POST me/contact/verify` with `{"identifier": "…", "code": "…"}` | Saved, or another account's: a combine offer |
| `POST me/merge` with `{"merge_token": "…", "accept_terms": true}` | Combine that account into this one |

No token or a removed one: `401`.

## Deleting the account

Like Wiimo: a countdown that can be stopped (`Support\AccountDeletion`).

1. Before the confirm sheet, `GET me/deletion` → `{days, can_delete, blockers, deletion_pending, delete_after}`. `blockers` are sentences for the person ("Your paid registration for "Reunion Dinner" on 3 Jan 2027. Cancel it first, or wait until the event is over."): the only super admin, the only admin of an organisation, an upcoming paid registration, a payment being checked. Show them instead of the confirm button.
2. The sheet (Wiimo's wording): "Delete your account?", "This starts a {days}-day countdown, and you can cancel any time before it ends.", the three points (logged out of every device right away; after {days} days deleted for good; sign in again before then and choose Keep my account to stop it), the tick box *I understand my account will be deleted after {days} days.* (sent as `accept_terms`), **Delete account**.
3. `DELETE me` with `{"accept_terms": true}` (older apps send `confirm`) → `{delete_after, days}`, message "Deletion scheduled. Sign in within 30 days and choose Keep my account to cancel." Every token of the person is removed, this one too: sign out locally and show the message. Something unsettled: `422` with `response_schema.errors.account` (the blockers). Asking again keeps the first date. An email gives the date.
4. Signing in while it waits (with `deletion_gate: true`): the sign-in answer and `GET me` say `user.deletion_pending: true` and `user.delete_after` (ISO 8601). Show only the gate, also after the app restarts: warning icon, "Your account is scheduled for deletion", "Your account will be deleted for good on {date}. Do you want to keep it?", the Terms tick box, **Keep my account** (off until ticked), **Log out**, "If you log out, the deletion goes ahead on the date above." An email tells the person someone signed in.
5. **Keep my account**: `POST me/cancel-deletion` with `{"accept_terms": true}` (`422` without it; fine when nothing is waiting) → `{cancelled, user}`; toast "Welcome back. Your account deletion has been cancelled." An email says so.

When the wait is over (`account_deletion_days`, 30 by default) the daily `user-management:delete-accounts` wipes the account: name "Deleted user", no email, mobile, password, devices, roles or settings; each module blanks its own rows (foundation `AccountLifecycle`) and keeps them (payments, orders, registrations). The website has the same flow: Settings → Your data & account → Delete account, and `/account/keep` instead of every page while it waits; `/delete-account` is a public page saying how (for the app stores).

## Email, mobile and combining accounts

**A form's own email or mobile** (the form-engine key `verify: "self"`) uses the same two calls: a code to the value in the box, then `me/contact/verify`. When the value is already the account's but not verified, the code verifies it (*Email address verified.*); only an already verified one is refused (*That is already this account's, and verified.*). The website does the same through `settings/contact/code` and `settings/contact/verify` with `inline: true` (a JSON answer, no redirect), and `GET settings/contact/status` says what's theirs and verified.

Like Wiimo (`Support\AccountMerge`): an email or mobile is added or changed only with a code, and a person who ended up with two accounts (one by email, one by mobile) can combine them. The website has the same steps in Settings → Sign-in details.

1. `POST me/contact/code` with `{"identifier": "new@example.com"}` (or a mobile, with `country_dial_code` if it has no `+`) → `{identifier_type, delivery_channel, masked_identifier, cooldown_seconds}`. Refused (`422`, `errors.identifier`) when it is not an email or a mobile, is already this account's, or is a new email for an account that signs in with Google ("Your email comes from your Google account, so it can't be changed here."). A code goes to any address: whether it has an account is not said yet, so this can't be used to look people up.
   **Replacing one the account has** (it has an email and a new email is typed; the same for a mobile): the first code goes to a sign-in detail the account keeps instead (its mobile when verified, else its current email; for a new mobile: its email when verified, else the current mobile). The answer then has `confirm_current: true`, and `delivery_channel` and `masked_identifier` are where that code went. Adding an email or mobile the account doesn't have needs no check.
2. `POST me/contact/verify` with `{"identifier": "…", "code": "…", "two_step": true}` → `status`:
   - `code_sent` (only after `confirm_current`): the code proved it's them; a code has now gone to the new address (`delivery_channel`, `masked_identifier`, `cooldown_seconds`). Call this again with that code. Without `two_step` (apps before 0.6.4) this comes as a `422` on `code` whose message says where the new code went.
   - `saved`: it was free and is now this account's (verified), in place of the old one. `user` is the updated person.
   - `other_account`: it belongs to another account (said only now that the code proved it is theirs). `other` is that account, masked (`email`, `phone`, `since`). `can_merge` and `merge_token` (15 minutes) when they can be combined; otherwise `refusals` (sentences): a super admin's account, one waiting to be deleted, different Google accounts, two different mobile numbers (when an email was proved) or emails (when a mobile was proved), a Google account's email.
   A wrong code: `422`, `errors.code`.
3. The sheet (Wiimo's wording): "Combine your accounts?", the other account, "Registrations, payments, memberships and roles from both accounts end up in this one. The other account is removed. This cannot be undone.", the tick box ("I understand my two accounts will be combined for good, and I agree to the Terms and conditions and the Privacy policy"), **Combine accounts**, "No, keep them separate".
4. `POST me/merge` with `{"merge_token": "…", "accept_terms": true}` → `{notes, user}`. This account is kept; the other one's registrations, orders, payments, memberships, roles and Google link move here (each module's mover, foundation `AccountLifecycle`), with its email or mobile when this one has none. The other account stops (status `merged`, signed out everywhere, nothing to sign in with). `notes` are for the person, e.g. both accounts were registered for one event (both registrations are kept and the organiser sees a note on each). An email confirms it. An expired or used token: `422`, `errors.merge_token`.

## Store review

App stores sign in to check the app. In the user-management settings set `app_review_identifier` (an email or a number) and `app_review_code`: that identifier then signs in with that code, and no real code is sent. Both empty (the default) = off; switch it off once the app is approved. A review number is read as a typed one is (`default_dial_code` too), so `98000 00009` in the setting matches `+91 98000 00009` typed in the app.

## Limits

1000 sign-in calls a minute per IP (setting `sign_in_requests_per_minute`; people on a mobile network often share one IP, and a website that asks for all its visitors has only one); each address also has its own code cooldown and attempt limit (OTP settings). Hourly limits (settings, [configuration.md](configuration.md)): an email or mobile is sent 5 codes an hour from anywhere; requests that aren't the website's own pages (which pass reCAPTCHA) are allowed 60 identify and code requests an hour per network, and 300 WhatsApp codes an hour in all. Over a limit: `429` with the message (e.g. "Too many codes for this email or mobile. Please try again in 42 minutes.").

## One sign-in code for the website and the apps

Every sign-in rule lives in `Services\SignIn\SignInService`: sending a code, checking it,
making a new account (Terms agreement, sign-up fields, "already has an account", only a
typed name kept as the person's own, the mobile marked verified), Google, and the store
review login. It answers with a `SignInOutcome` (signed in, maybe created; or refused,
with field errors).

The controllers only add how the person stays signed in:

| Caller | Routes | Stays signed in with |
|---|---|---|
| apps → `Api\AppAuthController` | `/api/user-management/v1/auth/*` | a Sanctum token per device |
| the website's sign-in page → `Api\AppAuthController` | the same routes | a session (+ `redirect_url`) |
| older sign-in pages → `Auth\UnifiedAuthController` (**deprecated**) | `POST auth/identify`, `auth/otp/send`, `auth/otp/resend`, `auth/otp/verify`, `auth/register/complete` | a session |

**How a route knows it is the website:** the public sign-in routes carry Sanctum's
`EnsureFrontendRequestsAreStateful`. A request whose `Referer`/`Origin` is the app's own
domain (Sanctum's stateful list, `APP_URL`'s host by default) gets a session and the CSRF
check, and signs in with a session; anything else (an app) gets a token and must send
`device_name`.

**The website's steps:**

1. `POST auth/identify {identifier}` → `status` (new/existing), `normalized_identifier`,
   `registration_fields`, `terms_required`, `available_login_methods` (password only for an
   account that has one, typed in by its email). Sends nothing.
2. `POST auth/code/request {identifier, resend?}` → the code.
3. `POST auth/code/verify {identifier, code, accept_terms, fields?}` → signed in,
   `redirect_url`. A new account with required sign-up fields is refused with `fields.*`
   errors before the code is checked, so the page shows the fields and sends the same
   code again with them.

Add a new rule to the service, never to a controller. The deprecated web routes stay
for sites on the older sign-in page (the alumni app on 2.6) and go in 3.0.

## Settings

- `GET /settings` (token): `{form: {fields, submit_label}, values}`, the website's Settings form (form schema `user-profile`) with only what an app shows: name, email (read-only), country code and mobile, time zone, date format, clock.
- `PATCH /me` (token): `name` (required), and optionally `phone_code` + `phone` (as Settings: one account per number; a new number isn't verified until they sign in with it by code; empty removes it, but not when it is the only way to sign in), `timezone`, `date_format` (`dmy`, `mdy`, `dmy_num`, `mdy_num`, `ymd`), `clock` (`12`, `24`); empty: the device's own. Answers `{user}`.
- `user.time` (in `me` and every sign-in): `{timezone, date_format, clock}`, null each for the device's own, so the app shows dates as on the website.
