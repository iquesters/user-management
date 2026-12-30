# Changelog

All notable changes to this package are documented here.
Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versions follow [SemVer](https://semver.org/).

## [Unreleased]

### Changed (30 Dec): pictures in a list
- **A list that loads its people with their `metas` reads their pictures without a query for each one** (`profilePictureFile()`).

### Added (29 Dec): an account for someone another person names
- **`Support\InvitedAccounts`** (foundation `Accounts`): a module names someone by email or mobile, e.g. an event's crew. An account that is there is used as it is. Otherwise one is made, **not verified**: the person's first sign-in verifies it, and asks for the Terms as of someone new (`terms_required` in the sign-in API, with a code and with Google). A mobile number without an account is refused while WhatsApp sign-in is off: nobody could sign in to it. **An address nobody has proved is no way to an account**: a mobile saved without a code is refused, with a message to use the email; an email someone registered but never verified is refused, with a message to sign in once with a code. The account itself isn't changed. Mobiles are checked fully, in every way people type them. The name typed isn't taken as confirmed by them, and the IP address and device of whoever added them aren't saved with it.

### Changed (27 Dec): more people signing in at once
- **One address may make 1000 sign-in calls a minute** (it was 20), a setting: `sign_in_requests_per_minute` in *Modules > Settings*. A website asks for all its visitors from one address, so with 20 only about ten people a minute could sign in there. The hourly limits, each address's cooldown and the tries per code stay as they were.

### Changed (23 Dec): forgot password
- **After asking for the link, a *Check your email* page opens** (`/forgot-password/sent`), with *Back to sign in* and *Send it again*. An address without an account shows an error on the form, as before.
- **On *Reset password*, the email can't be changed**: it comes from the link. Run the module's seeder after the update.

### Fixed (22 Dec): the API with a website session
- **`GET auth/devices` and `POST auth/logout` work with a session** as well as with an app's token: they answered with an error. Signing out there ends this browser's session only.

### Fixed (22 Dec): updating the database
- **The conversion of sign-in codes and accepted terms can run again after it stopped halfway** (`php artisan migrate`), and so can undoing it: nothing is lost and nothing is there twice.

### Added (22 Dec): old sign-in codes are deleted
- **`user-management:prune-codes`** (daily at 03:45): the records of sign-in codes, with their email or mobile, IP address and device, go after `sign_in_code_keep_days` days (*Modules > Settings*, 180 by default, 0: never).

### Added (22 Dec): a new version cuts nothing off
- Combining two accounts and deleting accounts are finished first.

### Added (22 Dec): History tab
- **Records open with a History tab** for super-admins and the organisation's admins. After the update, run the module's seeder once: it adds the tab to the tables.

### Changed (22 Dec): 0 = the system (team rule)
- **`created_by` / `updated_by` are a user's id, `0` for the system (a seeder, a job, a visitor not signed in), and empty only when our code forgot to say who**, so a mistake can be found (foundation `Support\Author`). Migration `2026_12_22_000009_user_management_authors_zero_is_system`: the columns are nullable with no default and no foreign key to users, and the rows that were empty, which meant the system, become 0.

### Security (22 Dec)
- **The older sign-in step no longer tells whose email a mobile belongs to** (`auth/identify`): the password is offered only for an email typed by the person, as in the sign-in API; with a mobile they sign in with the code.
- **No full-rights token for the admin pages any more** (`LoginHelper`): signing in on the website made a token called `web-app` with every right, which user-interface printed in every page. The pages use the session now. A person's old token and its stored copy (`sanctum_plain_token`, `sanctum_token_created_at`) end at their next website sign-in or sign-out, and `user-management:prune-tokens` ends everyone's (also with `token_idle_days` 0). App and website tokens stay. `LoginHelper::get_sanctum_token()` is deprecated and answers null, for an older user-interface.
- **Signing out on the website ends that browser only** (`LoginHelper::process_logout()`): it ended every app and website token too, and "remember me" in other browsers. A new password, deleting the account and merging still sign out everywhere.
- **The older sign-in steps have the sign-in API's limit per network** (`auth/identify`, `auth/otp/send`, `auth/otp/resend`; setting `app_sign_in_per_ip_hourly`, 60 an hour, a counter of its own): one visitor could try any number of different emails or mobiles. Not with reCAPTCHA on, as in the API. The code is shared: `Support\HourlyLimit`. The two verify-email limits (6 a minute) have names, so each counts on its own.
- **Security events in the activity log** and one info line in the Laravel log (`Support\SecurityActivity`): password set, changed, reset, or stopped because the email was proved; email or mobile changed; account status changed; accounts merged; deletion asked for, stopped, done; role given or taken; role or permission made, changed, deleted. Only ids, uids, field names and the status. Needs the foundation with `Activity\ActivityLog`.

### Changed (22 Dec): the box when deleting an account
- **It says *I understand my account will be deleted after 30 days.*** (the setting `account_deletion_days`), instead of agreeing to the Terms again; *Keep my account* still asks for the Terms. The form is built when it is opened (`Support\DeleteAccountForm`); the seeder removes its saved copies. The request is the same (`accept_terms`).

### Added (22 Dec): Your data & account
- **Settings → *Your data & account*** replaces *Delete account*, with two parts: *Download my data* and *Delete account*. `?tab=delete` still opens it.
- **People can download their own data** (`Support\DataDownload`; `POST auth/me/data/code`, then `POST auth/me/data` with the code, for this page, the website and the app): one JSON file, the same as `person:export` makes. Only ever the signed-in person's. The code goes to their own confirmed email, else their mobile (never an address from the request); with neither, they are asked to confirm one first. 3 files an hour; a wrong code doesn't count. The activity log says *Downloaded their data*, not what was in it. Test: `DownloadMyDataTest`.
- **Codes that work for one thing only** (`OtpService::forDataDownload()`, a meta `bound_to` of the code): the code for the download can't sign in, and a sign-in code can't download. It has its own email, *Download my data code* (`auth.data_code`, editable in Notifications).
- **The account itself is in a person's data** (`UserManagementSeeder`: the `users` definition says whose record it is). Before, the export had everything but the name, email, mobile and settings.
- After the update run `php artisan user-management:seed` (the new form `account-data-code`, and the line above).

### Fixed (22 Dec): a sign-in code that couldn't be sent
- **A failed sign-in email is written in the log again** (`SignInCodeEmail::send()`): the line had a wrong class name, so the failure itself failed.

### Added (22 Dec)
- **`GET auth/options` says how many days a deleted account waits** (`deletion_days`, from the setting `account_deletion_days`), so a website's policy pages follow the setting.
- **Every agreement to the Terms is kept, not only the last** (migration `2026_12_22_000002_create_user_terms_agreements_table`, `Models\TermsAgreement`): `Terms::record()` adds a row (version, when) each time; the metas `terms_version` / `terms_accepted_at` still say the latest. Existing agreements are copied from the metas. Registered as an entity (part of the person's data, nobody edits one). Test: `TermsAcceptanceTest`.
- **Sign-in tokens not used for 90 days end** (`user-management:prune-tokens`, daily at 03:40 through the scheduler): the app's and the website's API tokens; one never used counts from when it was made. Setting `token_idle_days` (Modules > Settings; 0: never). Signing in again makes a new one. Test: `IdleTokensTest`.

### Changed (22 Dec): fixed metas become columns (team rule)
- **How a sign-in code went out is kept in columns** (migration `2026_12_22_000001_otp_attempt_metas_to_columns`): `request_ip`, `user_agent`, `delivery_status`, `delivery_status_updated_at` and `provider_message_id` move from `otp_attempt_metas` to `otp_attempts` (every code has them). `otp_attempt_metas` stays for anything added later. Existing codes are converted; `down()` puts them back as metas.
- **The user's definition lists every key in `user_metas`** (`UserManagementSeeder`): 35 instead of 16, with the time preferences, saved gender, theme, profile picture, confirmations, terms, admin-pages token and account changes, each with its type (a wrong type is noted in the log). Run `user-management:seed` to update it.

### Added (21 Dec)
- **`email_from_google`** in the signed-in person's data (`auth/me` and every sign-in answer; `AccountMerge::emailFromGoogle()`): the email is the one Google signs them in by. It can't be changed here (refused already), so apps show no *Change* for it.
- **Gender in Settings, optional** (`Support\SavedGender`, user meta `gender`): kept here or from a form's *Save my gender to my profile* tick box, filled in on forms, and theirs to change or remove. Wiped with the account. Needs foundation 2.7.

### Changed (21 Dec)
- **Plainer help under Email and Mobile in Settings** (form schema `user-profile`): where to change the email, and what verifying the mobile is for. After updating, run `php artisan user-management:seed`.

### Fixed (review, 21 Dec)
- **Needs user-interface 2.11** (`composer.json`): this module writes the new 36-character uids into its form schemas, and an older one's columns hold 26.
- **"Check it's you" can't be passed with a mobile just added** (`AccountMerge::recheckVia()`): adding an email or mobile, or verifying one saved earlier, first sends a code to a verified sign-in detail the account has, as replacing one does (`confirm_current`, `code_sent`). Before, someone holding only a session or an app token could add their own mobile, sign in with it, and use it to approve changing the email.
- **A mobile saved in Settings** (`AccountPhone`): where codes go to mobiles, a new number on an account with a verified email is added in Sign-in details (it would sign in); a verified mobile is removed only when a verified email is left.
- **An added or removed mobile is told** to the account's email (*Your sign-in details were changed*); being signed out on other devices is part of `{{change}}` now, as only a replaced detail does that.
- **Proving an account's email stops what someone else may have set before** (`Support\EmailProof`, Google and sign-in codes): `/register` takes any email with a password, and the real owner's first Google or code sign-in only marked it verified. The first time the email is proved, the password set before no longer works (Settings offers *Set a password*), other sessions and app tokens end, and a mobile saved without a code is removed (one an admin typed stays).
- **Someone else can't use up your sign-in codes** (`OtpService`): `max_send_per_hour` was still counted per address from anywhere, so 5 requests from another network stopped a person's codes for an hour while the screen said one was sent. It is per address and network now, with 3 times as many from anywhere (`ADDRESS_ANYWHERE_TIMES`). Only a code that really went out (`sent`) counts, not a repeat within the cooldown.
- **A form's own *Verify* names the address the code went to** (`settings.contact.code` and `.verify.store` with `inline`): when the first code goes to a sign-in detail the account has, the answer gives that one (`masked_identifier`, `delivery_channel`) and `confirm_current`; after it, `status: code_sent` with where the second one went.
- **Google One Tap marks the email verified**, as the other Google sign-ins do.
- **The website keeps its own API token when a sign-in detail is changed there** (`AccountMerge::signOutOthers()`): the stored token is encrypted, so it wasn't recognised and was deleted with the other devices'.

### Changed (21 Dec)
- **"Merge" instead of "Combine"** in every message, button and email about two accounts of one person (offer, refusals, Sign-in details, the two emails: *Your … accounts were merged*, *… merged into another account*). Emails already saved in Notifications keep their wording until edited there.

### Fixed (21 Dec)
- **A code stopped by a send limit is said, not pretended** (adding an email/mobile or merging, signed in): when too many codes were asked for from one network in an hour, the screen said "Enter the code we sent" and none came; now `AccountMerge::sendCode()` refuses with `AccountMerge::LIMITED` (*We couldn't send a code just now…*). `OtpService::dispatchOtp()` marks a send a limit stopped (`limited`); signing in still answers the same either way, so it can't tell who has an account.
- **A code to confirm an email in a form or Sign-in details no longer says "sign in"**: it has its own email, *Email confirmation code* (`SignInCodeEmail::VERIFY_TYPE`, `auth.verify_code`, editable in Notifications); `OtpService::forVerifying()` marks the code's purpose.
- **Combining accounts tells everyone** (`AccountMerge::merge()` → `tellCombined()`): the account kept, its old email when it was replaced, and the other account's old email (*Your account was combined into another account*, `AccountEmails::MERGED_AWAY`, when that address isn't kept), each address once.
- **A Google account's email is never replaced by combining** (already refused; now locked in by tests).
- **"This mobile number is linked to another account"** now says what to do: add it in Sign-in details, where a code lets you combine the two accounts.

### Fixed (review of #32, 19 Dec)
- **Someone else can't use up your sign-in codes**: only codes really sent count, and `codes_per_address_hourly` is now per network, with 3 times as many from anywhere.
- **The network and WhatsApp limits also apply to the website's pages when reCAPTCHA is off**: a script could pose as the website to skip them.
- **Changing the email or mobile you sign in with checks it's you first** (`Support\AccountMerge::start()`, `recheckVia()`): replacing one the account has (not adding one) first sends a code to a sign-in detail it keeps: the other kind when verified (the one replaced is often the one lost), else the one being replaced. After that code, one goes to the new address (`me/contact/verify`: `status: code_sent` for clients that send `two_step: true`; older apps get it as the message under the code box). Then the other sessions and app tokens are signed out (the device making the change stays signed in), and the old email (or the account's email, when the mobile changed) gets *Your sign-in details were changed* (`AccountEmails::SIGN_IN_CHANGED`, editable in Notifications). Before, someone holding only a session or an app token could move the account onto their own address.
- **Settings can't overwrite a verified mobile** (`Support\AccountPhone`): it is a sign-in, so it changes through Sign-in details with the check above.

### Fixed (19 Dec)
- **Old links (ULIDs) are converted only while this module's uid migration has run**: not before `migrate`, and not after a rollback, when a redirect to the new uid found nothing (foundation `Uid::acceptLegacyFor()` with the migration's name).

### Added (19 Dec): Verify on a form's own email and mobile
- **A code verifies the account's own unverified email or mobile.** `AccountMerge::cannotChange` refuses a value that is already the account's only when it is verified too (*That is already this account's, and verified.*); otherwise the code marks it verified (*Email address verified.* / *Mobile number verified.*). Used by the forms' phone box (`verify: "self"`), and by Sign-in details.
- **`GET settings/contact/status`** (web, `settings.contact.status`): the signed-in person's email and mobile, whether each is verified, and `phone_codes`. `settings.contact.code` and `settings.contact.verify.store` take `inline` (a JSON answer, no redirect or flash) and `country_dial_code`.
- **`phone_codes` in `GET /api/user-management/v1/auth/options`**: whether a code can go to a mobile (WhatsApp sign-in on). Off: the forms' mobile box offers no *Verify*.
- **The profile form (`user-profile`)**: the email has `verify: "self"`; the mobile has `codeField: "phone_code"` and `verify: "self"`. Run the user-management seeder for it to reach a site's database.

### Changed (19 Dec)
- The Sign-in details code and verify routes count their own rate limits (`throttle:10,1,settings-contact-code`, `…,settings-contact-verify`).

### Added (17 Dec)
- **The sign-in page has a way back**: *Back to {site}* over the card.

### Fixed (17 Dec)
- **`/setup` closes once setup is saved**, not only once a super-admin exists: until the first account is made, anyone could open it again and change the app's name and logo. The super-admin changes them later in Module Settings.
- **Signing in with Google verifies the email of an account made otherwise.** An account made with email and password (`/register`, where `/setup` leads) stayed *Not verified* even after its owner signed in with Google; now Google's confirmation of the email (`email_verified`, on the website's callback and in the ID tokens of the app and the public website) marks it verified. An email Google doesn't confirm stays as it is.
- **`/setup` works where the app can't write to `public/img`** (e.g. a Docker image whose `public/` belongs to root: *Setup failed*). The logo and favicon then go to the public disk (`storage/app/public/branding`, served as `storage/branding/…` through `public/storage`); where `public/img` can be written, as before.


### Fixed (review of #32, 16 Dec)
- **The sign-in page works after an update that wasn't seeded.** Its forms (who you are, the code) are written by `user-management:seed`; a site updated without it still had the older ones, which send to the old `/auth/otp/*` routes the page no longer drives, so nobody could sign in with a code. The page now writes them again when they are the older ones (`AuthFormSchema::syncSignIn()`, once; then they are up to date). Still run `user-management:seed` after an update.
- **Sign-in codes can't be sent without limit by a script.** The website's pages pass reCAPTCHA; anything else (the apps, and scripts posing as them) didn't, so codes could be sent to any number. New hourly limits (settings): `codes_per_address_hourly` (5 codes an hour to one email or mobile, from anywhere), `app_sign_in_per_ip_hourly` (60 identify and code requests an hour per network for requests not from the website) and `app_whatsapp_codes_hourly` (300 WhatsApp codes an hour for them all). Over one: `429` with when to try again. 0 turns a limit off.
- **Each sign-in route limit is counted on its own** (`throttle:60,1,auth-options`, `throttle:20,1,auth-sign-in`, `throttle:10,1,auth-contact`): a plain `throttle:N,M` shares one counter per IP with every other plain-throttled route.

### Added

- **A default country code for mobile numbers** (setting `default_dial_code`, e.g. `+91`): a mobile typed without `+` and sent without `country_dial_code` is read as a number of that country, as dialled there (`SignInService::resolve()`, checked with foundation's `Phone`): `98000 00001`, `098000 00001` and `91 98000 00001` are all `+919800000001`, so the person reaches their account and a new one isn't made under a bare number. A number typed with `+`, or sent with a country code, keeps its own. The website and the apps (`identify`, `code/request`, `code/verify`), the store review number, and Settings → Sign-in details (`AccountMerge`, which used `+91` and still does when the setting is empty) all read it. Empty (the default): numbers stay as typed, as before.

- **The person's picture for the apps**: every sign-in and `me` answer `user.picture`, the picture they uploaded or, else, the one Google shared (`null`: none; the apps show the initial). An uploaded picture is a signed link to the new `GET /profile-picture/{filename}/shared` (route `profile.picture.shared`, `signed` middleware), as the apps and the attendee website have no session here; the old `profile.picture` route stays for signed-in pages. `User::pictureUrl()` (trait `HasUserManagement`).

- **Deleting an account waits, like Wiimo** (`Support\AccountDeletion`). Settings → Delete account (form schema `user-delete-account`: the Terms box, no password or email to type) and `DELETE auth/me` in the app start a countdown: signed out of every device and browser at once, deleted for good after `account_deletion_days` (new setting, 30 by default). Asking again keeps the first date. Refused while something is unsettled: the only super admin, and what the modules say (an upcoming paid registration, a payment being checked, the only admin of an organisation…); Settings lists them instead of the form, and the app asks `GET auth/me/deletion` first.
- **Keep my account.** Signing in while it waits does not stop it: the website shows only `/account/keep` (middleware `EnsureAccountKept`: "Your account is scheduled for deletion", the date, form schema `account-keep` with the Terms box, Sign out) and the apps get `user.deletion_pending` + `user.delete_after` in every sign-in and `me`, and `POST auth/me/cancel-deletion` (`accept_terms` required). An app that doesn't send `deletion_gate` on sign-in (older versions) stops the deletion by signing in, so nothing is deleted behind its back (`deletion_cancelled`).
- **When the wait is over** the daily `user-management:delete-accounts` (Laravel's scheduler, 03:30; `--dry-run` lists) wipes the account: the modules blank their rows (foundation `AccountLifecycle`), the user row stays as "Deleted user" (status `deleted`) so nothing points to a missing user; email, mobile, password, devices, roles, settings, Google link and picture are removed. Payments, orders and registrations stay. One still blocked waits for the next run.
- Emails (`Support\AccountEmails`, Wiimo's wording; editable app messages with iquesters/notifications, else built in): scheduled for deletion, still scheduled (someone signed in), cancelled (welcome back), deleted, accounts combined.
- A public page `/delete-account` saying how to delete an account (the app stores ask for one); signing in from it leads to Settings → Delete account.
- **Change the email or mobile, and combine two accounts, like Wiimo** (`Support\AccountMerge`). Settings → Sign-in details (form schemas `account-contact`, `account-contact-verify`, `account-merge`; `AccountContactController`) and the app (`POST auth/me/contact/code`, `me/contact/verify`, `me/merge`): a code to the new email or mobile first; free: it is saved, verified. Another account's (said only after the code): combining is offered, unless it would lose something (a super admin, one waiting to be deleted, different Google accounts, different mobiles or emails, a Google account's email). Combining keeps this account and moves the other one's registrations, orders, payments, memberships, roles and Google link into it (each module's mover, foundation `AccountLifecycle`); the other account stops (status `merged`, signed out everywhere). An email confirms it. The profile form's email field now points to Sign-in details.
- Migration `2026_12_09_000003_add_deletion_requested_at_to_users_table` (adds a column only).
- **`GET auth/options`**: how people can sign in here, for the apps' and the public website's sign-in screens: `google.enabled` and `google.client_id` (the Web client ID from the Google provider in the sign-in settings; public, Google shows it on every page that uses it). The apps and the website read it instead of keeping their own copy, so turning Google on or changing the client is a settings change only. Throttled to 60 a minute.

- **Settings from the apps**: `GET auth/settings` gives the website's Settings form (form schema `user-profile`: name, email, mobile, date and time) and its values; `PATCH auth/me` also takes `phone_code`/`phone` (the same rules as Settings: one account per number, theirs now, empty removes it when there is an email) and `timezone`, `date_format`, `clock` (empty: the device's own). `me` and every sign-in answer the person's choices as `user.time`. The website's Settings and the API share `Support\AccountPhone`.

- **Sign-in API for apps** (`/api/user-management/v1/auth/…`, `Http\Controllers\Api\AppAuthController`): the same accounts, codes and rules as the website's sign-in, without a browser session. `code/request` and `code/verify` (email or WhatsApp code; the account is made on first sign-in, with the Terms agreement and any sign-up fields), `google` (the ID token from Google sign-in in the app), then with the token: `me`, `PATCH me` (save their own name, e.g. a name step after the first sign-in), `logout`, `devices` (list, sign one out), `DELETE me` (delete my account, which app stores require). A **Sanctum token per device**: signing in again on the same `device_id` replaces its old token. Rate limit 20 a minute per IP (codes keep their own cooldown per address). See docs/developer/app-sign-in-api.md.
- **The website signs in through the same API as the apps.** The sign-in page (`auth/unified`) now calls `/api/user-management/v1/auth/identify`, `code/request` and `code/verify` (its form schemas `unified-identify-email`, `unified-identify-phone` and `unified-verify-otp` point there). From the site's own pages these routes sign in with a **session** and answer `redirect_url`; apps still get a token. That is Sanctum's stateful middleware on the sign-in routes: a request whose Referer/Origin is the app's own domain (Sanctum's stateful list: `APP_URL`'s host by default) gets a session and the CSRF check. `device_name` is needed only by apps. **Run `php artisan user-management:seed`** to update the sign-in form schemas.
- `POST auth/identify` {identifier}: new or existing account, how they can sign in, what a new account is asked; sends nothing (the website's first step). `code/request` takes `resend: true`.
- A new account with extra sign-up fields on the website: the code step is refused with `fields.*` errors before the code is used, the page shows the fields, and the same code is sent again with them (no separate "complete registration" call).
- **Store review login**: settings `app_review_identifier` + `app_review_code` let the app store's reviewer sign in without a real code; empty (the default) = off.
- `composer.json` declares the module's API (`extra.platform.api`), loaded by foundation's ModuleApi.

### Changed
- **People's uids are UUIDv7.** New rows get a UUIDv7 (`Uid::make()`, needs foundation with `Support\Uid`). The migration `2026_12_09_000002_…_uids_to_uuid7` converts the rows there are: each old ULID becomes its UUIDv7 by a fixed rule (the same 128 bits with the version and variant set, so the time order is kept) and is kept in a new `legacy_uid` column; `uid` becomes 36 characters wide. Nothing is deleted and it can run again. Old links and API calls with ULIDs keep working: the routes take both (`Uid::PATTERN`) and foundation's `ConvertLegacyUids` sends a page to its new address (301) or converts the call in place.

- **One sign-in code for the website and the apps** (`Services\SignIn\SignInService`): sending a code, checking it, making a new account (the Terms agreement, the sign-up fields, "already has an account", only a typed name kept as theirs, the mobile marked verified), Google, and the store review login. `Api\AppAuthController` (apps, a token) and `Auth\UnifiedAuthController` (the website, a session) only add how the person stays signed in, so the two can no longer drift apart. The password option after the first step is offered only to an account that has a password and was typed in by its email (a mobile number never reveals the account's email, and accounts made by code have no password to type). Behaviour otherwise unchanged, except one wording: an email or mobile that already has an account now reads "This email or mobile number already has an account. Please sign in instead." (was "This identifier is already linked to an account.").
- **Every auth form is a form schema; the auth pages render form schemas by default** (`auth_form_type` default `schema`, was `classic`). New schemas: `password-confirm-form` (Confirm password), `verification-send-form` and `logout-form` (Verify email; Sign out also on Accept terms), and `unified-register-details` (the unified sign-in's "Almost done" step, which was a form built in JavaScript; now built from the `registration_fields` settings by `AuthFormSchema::syncRegistrationDetails()`, on seeding and when the sign-in page opens). `ConfirmablePasswordController::store`, `EmailVerificationNotificationController::store` and logout answer JSON (`redirect_url`) to those forms. `code/verify` also reads the sign-up fields as `meta` (how that form sends them) and then names refused ones `meta.x`, so each shows under its field. A site that set `auth_form_type` keeps its value. **Run `php artisan user-management:seed`.**
- Google sign-in's find-or-create rules moved to `Support\GoogleAccounts`, shared by the website (One Tap, redirect) and the app; behaviour unchanged.

### Fixed (review of #30, issue #31)

- **reCAPTCHA on the website's sign-in again.** With `recaptcha.enabled`, the website's `auth/identify` must pass reCAPTCHA (action `unified_identify`, as the older identify step did), and the website's `code/request` sends a code only for the email or mobile that step checked (kept in the session). Apps have no reCAPTCHA: per-IP limits and each address's code cooldown, as before.
- **The daily deletion carries on past a failure.** One account whose erase fails is logged and listed, the others are still deleted, and the command fails at the end (tried again next run). Each account is read again under a lock just before it is wiped, so one whose owner chose *Keep my account* meanwhile is left alone. `AccountDeletion::erase()` returns whether it wiped (`$onlyIfDue`).
- **A mobile typed without its country code** when changing it (Settings → Sign-in details, which has no country box) is taken as +91, as when saving a phone, not as a number abroad (`AccountMerge::DEFAULT_DIAL_CODE`).
- **The store review code closes after 5 wrong tries in an hour**, from all IPs together, even to the right code (`SignInService::REVIEW_CODE_TRIES`).
- A website page on a host outside Sanctum's stateful list is told "Signing in from this address is not set up…" instead of being asked for an app's `device_name`; the host is logged. See UPGRADE.md.

### Deprecated

- **The hand-written auth forms**: `auth_form_type` `classic` and `both`, and the Blade `<form>`s on the login, register, setup, forgot/reset password, confirm password and verify email pages (marked `@deprecated` in the views). They still render for a site that sets `classic`/`both`. To be removed in 3.0.
- **The website's older sign-in step routes**: `POST auth/identify`, `auth/otp/send`, `auth/otp/resend`, `auth/otp/verify`, `auth/register/complete` (`UnifiedAuthController::identify`, `sendOtp`, `resendOtp`, `verifyOtp`, `completeRegistration`). They keep working unchanged for sites on the older sign-in page (the alumni app on 2.6 signs in by email code through them), now on the shared sign-in code. This package's own sign-in page no longer uses them (it calls `/api/user-management/v1/auth/*`); a site that published and changed the sign-in view keeps working until 3.0. To be removed in 3.0. The sign-in page itself (`GET auth/unified`, `auth/unified/country`) is not deprecated.

## [2.6.0] – 2026-12-03

### Added

- **Settings → Mobile: country code and number, editable** (was one read-only _Phone_). Stored as a sign-in by code stores it (`+919800000001`), so the number signs in too; one account per number ("linked to another account"); removing it needs an email to sign in with. Saving it marks it as theirs (user meta `phone_confirmed`, `PhoneConfirmation`); a new number is verified once they sign in with it by code. Foundation's `PersonPhone` asks here, so forms (event, membership, donate) prefill the mobile only when it is verified or saved by the person, never one an admin typed. Needs foundation 2.5. Run `php artisan user-management:seed` to update the Settings form.

### Fixed

- **Sign-in by code without a name no longer prefills the guessed name.** The code sign-up guessed the name itself (`pritam@…` → _Pritam_) and passed it on as if typed, so 2.5.0 marked it as the person's own and forms (event, membership, donate) prefilled it. Now only a typed name is passed on; the guess stays unconfirmed. For accounts made by code since 2.5.0, run once: `php artisan user-management:unconfirm-guessed-names --dry-run`, then without `--dry-run` (takes the mark off where the name is still exactly the guess; nothing deleted).

## [2.5.0] – 2026-12-01

### Added

- **Whether a name is the person's own** (user meta `name_confirmed`, `NameConfirmation`): set when a name is given at sign-up (typed, or from Google) and when they save their name in Settings; not when the name is only guessed from their email or phone (`pritam@…` → _Pritam_). Foundation's `PersonName` asks here, so forms (event, membership, donate) prefill _Name_ only with a name that is theirs, even one that looks like the guess. Needs foundation 2.4.

## [2.4.0] – 2026-12-01

### Added (date and time choices)

- **Settings → Date and time**: each person chooses their **time zone**, **date format** (3 Jan 2027, Jan 3, 2027, 03/01/2027, 01/03/2027, 2027-01-03) and **clock** (12- or 24-hour); each defaults to _Automatic (this device)_. Saved as user metas (`display_timezone`, `display_date_format`, `display_clock`); foundation `LocalTime` uses them first (`TimePreferences`). Run `php artisan user-management:seed` to add the fields to the Settings form.
- **The device's time zone, date format and clock are noted at every sign-in** (user metas `detected_timezone`, `detected_date_format`, `detected_clock`), apart from the person's own choice, so _Automatic_ stays automatic. Used where there is no device to ask: emails to them, a new device's first page.

### Changed

- **Dates and times shown the way each viewer wants** (their time zone, date format and clock; foundation `LocalTime`): The profile's member since and last sign-in, the header's last login (was fixed to India time). Needs foundation 2.3. Stored times stay UTC; dates on their own (no time of day) are shown in the person's date format.

## [2.3.0] – 2026-11-27

### Fixed (unified sign-in)

- **A proper sign-in code email**: the code in the subject (_482913 is your TTV Alumni code_, seen in the phone's notification), the app's logo and name, how long it is valid (`otp_ttl_minutes`). With iquesters/notifications it is the app message _Sign-in code_ (wording editable by super-admins in Notifications → Templates; always sent; the code never stored in Sent messages); without it, a built-in email. It was a one-line plain-text email.
- **The Terms and Privacy agreement is on the first step** of unified sign-in, under the email or phone (a required checkbox with the links). It is recorded when the account is made, or when a returning person signs in with a code (e.g. after a new `terms_version`), so nobody meets the separate accept page afterwards. Re-seed (`user-management:seed`) to add it to the forms.
- **Back to the page that asked for sign-in** (e.g. an event's registration form from its public link) after a unified sign-in or sign-up by code; it always went to the dashboard.
- **The sign-in page stayed on the next step**: after the email, the code or password step showed and the page reloaded back to the email box. The page now tells the form it shows the result itself.
- **The verification code is exactly the code sent**: only digits, exactly its length (setting `otp_length`, 6 by default), checked in the form (letters and extra characters can't be typed; spaces in a pasted code are dropped) and on the server (_Enter the 6-digit code we sent you_). Re-seed (`user-management:seed`) to update the form.

## [2.2.0] – 2026-11-27

_Also covers 2.0.3 and 2.1.0, which were tagged without their own heading._

### Fixed (back to where they were going)

- **Signing up returns to the page that needed it** (e.g. an event's registration form opened from its public page), like signing in already did; without one, the dashboard. **Google sign-in** does the same. Test: `RedirectAfterSignUpTest`.

### Added (terms and privacy)

- **People agree to the Terms and the Privacy policy:** a required checkbox on sign-up (classic and schema forms, with links), and an **accept page** (`/accept-terms`, form schema `accept-terms`) that every signed-in person who hasn't agreed to the current version sees once (Google or OTP sign-up, accounts made by an organisation admin). `EnsureTermsAccepted` is added to the `web` group; it only redirects page loads.
- Settings: `terms_required` (default on), `terms_version` (default `2026-11-25`). Changing the version asks everyone again. The agreement is kept as user metas `terms_version` and `terms_accepted_at`. The pages are user-interface's (`terms_url` / `privacy_url`, else its own pages).
- **Setup asks for an optional browser tab icon** (favicon); without one the logo is used.

### Fixed

- The auth layouts' tab title was "Auth": it is the app's name, with its icon.

### Added

- **Users table components moved:** the table's list rows use `row_component` (`user.summary`), and the record's `user.details` component is the `user-details` form's view mode component (`modes.view.component`). The seeder moves existing installs' old keys and keeps components an admin chose.
- **Users table uses record components:** `user.summary` in the list (avatar, name, email) and `user.details` in the right panel (profile details plus the user's **roles as badges**).
  - **Where:** `resources/views/records/user/`, registered by key in `UserManagementServiceProvider` (user-interface `docs/record-components.md`).
  - **Roles:** come from the `user-account` business entity record (`labels.roles`), so nothing about roles is hardcoded in the table.
  - **Picture:** the uploaded profile picture, else the sign-in provider's picture (e.g. Google), else the first letter of the name, as on My Profile.
  - **Edit:** the panel's Edit button opens `user-details`, with roles.
  - **Existing installs:** the seeder adds the keys, upgrades the older `userinterface::components.lab-user-*` values to the keys, and keeps a component an admin chose.
- **Roles in the Users form:** Create user and Edit user (`user-details`) now have a **Roles** checkbox list, saved together with the user.
  - **How:** it goes through foundation's `user-account` business entity (`database/business-entities/user-account.json`): users plus roles via Spatie's `model_has_roles`, API only. No new tables, and no separate list page.
  - **Seeding:** `UserManagementSeeder` syncs it. Without foundation's business entities (older foundation), the form keeps the generic entity API and has no roles.
  - **Field keys:** the form's fields become `user__name`, `user__email`, `user__phone` and `user__password`.
  - **Access:** roles are admins only, like the rest of the Users screen.
- **Create user / Create role** buttons on the Users and Roles tables (create mode of `user-details` / `role-details`; roles via `POST /admin/roles/details`). The seeder adds the button to existing table schemas without changing anything else in them. New users get no role here (assign one from the role screens).
- **My Profile / Settings** use form schemas (`user-profile` in view mode on My Profile and edit mode on Settings; `user-password-update` / `user-password-set`; `user-delete-account` / `user-delete-account-email`), seeded by `UserManagementSeeder`.
- **Users / Roles / Permissions** detail forms (`user-details`, `role-details`, `permission-details`) for the admin tables: users edit name, email, phone and status; roles edit name and permissions (`/admin/roles/{id}/details`, `/admin/permission-options`); permissions are view-only. Admin roles cannot be renamed.
- Account deletion (`DELETE /profile`); the last super-admin cannot delete their account.
- My Profile is entirely the `user-profile` schema in view mode (picture, status, email verification, roles, member since, previous sign-in, Edit link). The picture's Change / Remove open the `user-profile-picture` / `user-profile-picture-remove` schemas in a modal; the user picks the square area in the browser (crop field), and `POST /profile/picture` keeps it square (centred) and at most 512px.
- The `user-details` form lets admins set a new password (edit mode only; blank keeps the current one; hashed by the entity API).
- `HasUserManagement`: `avatarUrl()`, `profilePictureFile()`, `hasUsablePassword()`.
- Profile pictures are served by `/profile-picture/{file}` (no `storage:link` needed).

### Changed

- **Dashboard cards from other modules:** the dashboard shows every service tagged `dashboard-cards` (`render(?Authenticatable $user): ?string`, null shows nothing), e.g. community's "Apply for membership" card. user-management doesn't depend on those modules.
- **Merged Track B** (user-management#20): password changes lock the user row and revoke old sessions and tokens; creating an organisation from the dashboard is super-admin only.
- **Dashboard without an organisation:** only super-admins see the "Create organisation" form; others are told to ask their administrator (the form gave them a 403).
- Saving a user from Admin → Users works again after Track B: foundation now writes `users` through the user model for business entities, so the password rules above run there too.
- `user-details`: **status is shown, not edited.** The entity API manages status, so a change made in this form was never saved.
- The user-management module is assigned to the admin roles only (super-admin, admin).
- Users who signed up with Google or an OTP (random password, meta `password_generated`) are offered "Set a password" and confirm account deletion with their email.
- Page styles and scripts live in `public/css/profile.css` and `public/js/profile-settings.js`.

### Fixed

- Settings: leftover forms with hard-coded schema IDs ("Form schema not found"), a missing `initPasswordValidation` script, and a delete form that posted nowhere.
- Removing a profile picture could fail (empty value) and redirected through a JavaScript timer.

### Removed

- Unused `ProfileController::updatePicture()` and helpers (no route; referenced a class that does not exist).

## [2.0.2] – 2026-11-17

### Security

- **Open redirect after login:** `redirect_url` from the query string, the One Tap form and the session was used without checks, so a crafted link could send a freshly signed-in user to another site. `Support\SafeRedirect` now allows only same-site paths and URLs; it is applied in Google login (redirect, popup, One Tap) and `ContextController::set_redirect_url()`.

### Fixed

- Google sign-up failed (500) for accounts without a profile picture: an empty avatar was saved as a NULL `logo` meta.

## [2.0.1] – 2026-11-17

### Fixed

- `make_email_nullable_on_users_table` used MySQL-only `ALTER TABLE … MODIFY`; it now uses the schema builder, so fresh installs migrate on SQLite (the Laravel default) and PostgreSQL.
- `users.uid` is filled with a ULID for users created outside the package (Laravel's stock seeder/factory, tinker, other packages), including seeders that run without model events.

## [2.0.0] – 2026-11-17

### Settings engine

- Validation rules for auth settings (`auth_form_type`, `signin_flow`, `signin_identifier`) and WhatsApp OTP limits; `organisation_needed` is a boolean.
- Setup saves name/logo/description through the validated settings; the setup check reads the stored app name (no more seeded-default workaround).

### Housekeeping

- Removed commented-out code (incl. a dead `download()` method) and emoji from log messages; added Pint/Larastan, test CI, `.gitattributes`, `SECURITY.md`, `CONTRIBUTING.md`, `UPGRADE.md` and composer metadata.

### Breaking

- Requires PHP 8.3, Laravel 12/13 and spatie/laravel-permission 8; google/apiclient replaced.
- `config/user-management.php` and its `.env` keys removed; all settings come from the DB conf (`UserManagementConf`).
  See [docs/developer/configuration.md](docs/developer/configuration.md).
- No longer hard-codes `App\Models\User` or the app base controller.
- Depends on iquesters/user-interface.

### Added

- `auth_form_type` setting (`classic` default, `schema`, `both`) for the login, register, forgot/reset password and setup pages.
  Schema forms support reCAPTCHA and show social login.
- First-run setup gate: login and registration are blocked until setup is submitted; `/setup` locks afterwards.
- Schema-driven setup form.
- Unified sign-in flow and WhatsApp OTP (experimental).
- Testbench test suite.

### Changed

- Assets served statically when published.
- Logging uses foundation's `Loggable`.

### Changed

- `Support\Assets` extends foundation's `ModuleAssets` (shared asset route/URL logic).
- `UserManagementServiceProvider` (440 → ~90 lines) extends foundation's `BaseServiceProvider`, configured by
  `Package\UserManagementPackageInfo`. Asset route/URLs moved to `Support\Assets`, install steps to `Install\InstallSteps`.
  `getLogoUrl()` / `getCssUrl()` / `getJsUrl()` are kept on the provider.
- On `composer install/update` the app's `User` model gets `HasUserManagement` and fillable `uid`, `phone`, `status`
  automatically (previously a manual step; registration failed without it).
- Registration errors show a clear message (cause appended only with `APP_DEBUG`); form errors appear as toasts.

### Removed

- Unused `api_conf` setting (module APIs are declared in composer.json now; this module has no JSON API).
- Empty `routes/api.php`, the fallback Spatie publish path that never ran, a duplicate user-interface conf
  registration, and the logging-only `EmailOtpSender` singleton binding.

### Security

- Registration no longer returns the raw exception (SQL incl. password hash) or the submitted password in its JSON.

### Docs

- README install steps now cover the required `App\Models\User` changes (`uid` fillable, `HasUserManagement`).

### Fixed

- Fresh installs skipped first-run setup: `user-interface:seed` stores the default `APP_NAME` ("Iquesters"), which
  `SetupState` took as "setup submitted". The seeded default no longer counts.
- Setup cleared the wrong conf cache key, so the saved app name/logo/description stayed cached; it now calls `clearCache()` on the user-interface conf.
- Roles pages extended a layout read from a config key that never existed; they now use the DB layout.
- confirm-password and verify-email pages failed to render.
- Sanctum auto-setup ran on every boot.
- Database: `user_metas` LONGTEXT and unique keys, timestamped migrations.

### Removed

- Dead Google → Socialite config mapping (read keys that were never set).

### Security

- Admin role required on `/admin` routes; SRI on CDN assets.
- Stored web API token is encrypted.
- Path traversal in `/vendor/usermanagement/{path}`.
