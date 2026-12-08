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
    "accept_terms": true, "name": "Pritam Bag", "fields": {}}
   ```
   - `device_id`: the same id signing in again replaces this device's old token (one token per device).
   - New account: `accept_terms` is needed when Terms are required; `name` is optional. Without it the name is guessed from the email or phone and **not** treated as the person's own (forms leave *Name* empty).

   `response_schema.data`:

   ```json
   {"token": "12|abc…", "token_type": "Bearer", "created": true,
    "user": {"uid": "…", "name": "Pritam", "own_name": null, "email": "…", "email_verified": true,
             "phone": null, "phone_verified": false, "name_confirmed": false, "terms_accepted": true}}
   ```
   `201` when the account was just made, `200` when signing in. A wrong or expired code: `422` with `response_schema.errors.code`.

## Sign in with Google

`POST google` with the ID token from Google sign-in in the app (`@react-native-google-signin/google-signin`, configured with the **web client id** of the Google provider in the user-management settings, so the token's audience is that client):

```json
{"id_token": "eyJ…", "device_name": "Pixel 7", "device_id": "…", "accept_terms": true}
```

The account with that Google email, made on first sign-in (`accept_terms` needed then). `404` when Google sign-in is switched off; `422` when the token can't be checked.

## With the token

| Call | Does |
| --- | --- |
| `GET me` | `response_schema.data.user`: the signed-in person (as above) |
| `PATCH me` with `{"name": "…"}` | Saves their own name (e.g. a "What should we call you?" step after the first sign-in, when `name_confirmed` is false); marked as theirs like Settings, so forms prefill it |
| `POST logout` | Signs this device out (its token is removed) |
| `GET devices` | `response_schema.data.devices`: `id`, `name`, `last_used_at`, `signed_in_at`, `this_device` |
| `DELETE devices/{id}` | Signs that device out (e.g. a lost phone) |
| `DELETE me` with `{"confirm": true}` | Deletes the account (app stores require it in the app); refused for the last super admin |

No token or a removed one: `401`.

## Store review

App stores sign in to check the app. In the user-management settings set `app_review_identifier` (an email or a number) and `app_review_code`: that identifier then signs in with that code, and no real code is sent. Both empty (the default) = off; switch it off once the app is approved.

## Limits

20 sign-in calls a minute per IP (people on a mobile network often share one IP); each address also has its own code cooldown and attempt limit (OTP settings).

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
