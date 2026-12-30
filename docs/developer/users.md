# Users Module Documentation for Developers

## 1. Objective
Define the technical contract for user lifecycle management, authentication entry points, and secure user administration.

## 2. Module Responsibilities
- User CRUD operations
- Authentication entry workflow (login/logout integration)
- User listing with pagination and filtering/search
- Validation and uniqueness enforcement (email)
- Role/permission-aware access control

## 3. Domain Contract
Minimum user entity attributes:
- `id`
- `name`
- `email` (unique)
- `password_hash`
- `status` (active/inactive or equivalent)
- `role_id` (or role mapping)
- Audit fields (`created_at`, `updated_at`, optional `created_by`/`updated_by`)

Constraints:
- Email must be normalized and unique
- Plain-text passwords must never be persisted
- Mutating operations require authorization checks

## 4. Functional Requirements

### 4.1 Create User
- Validate required payload fields and formats
- Enforce unique email at application and database levels
- Hash password using a strong adaptive algorithm
- Return sanitized user object (exclude password hash)

#### The account's name, and when forms prefill it
- **Name given** at sign-up (typed in a form, or from Google): saved as is and marked as the person's own (user meta `name_confirmed` = 1).
- **No name** (sign-in by code with only an email or phone): `RegistrationHelper::default_name_for_identifier()` guesses one (`pritam@…` → *Pritam*, `pritam.bag@…` → *Pritam.bag*, a phone → *User 0001*); it is **not** marked as theirs. Callers pass `null` as the name, never the guess (passing the guess would mark it as typed).
- **Saved in Settings**: marked as theirs from then on, even when it equals the guess.
- Forms (event registration, membership, donate) prefill *Name* with foundation `PersonName::real($user)`: the name when it is marked as theirs; otherwise the name unless it is empty, contains `@`, is *New User* / *User 1234*, is only digits, equals the email, or equals the guess from the email or phone (then *Name* starts empty).

#### An account someone else asks for
A module names a person by email or mobile number (an organiser adds crew to an event) with foundation's `Accounts::invite($contact, $name)`; `InvitedAccounts` answers it here:

- **An account with that address, verified** (`email_verified_at` for an email, `phone_verified_at` for a mobile), is used as it is, with its own name. One that is switched off or waiting to be deleted is refused.
- **An account whose address was never verified** may be someone else's: `/register` takes any email with a password, and Settings saves any mobile. When the account can be signed in to with another address (a verified mobile, or for a mobile any email), it is refused, and the message asks for that other address. Else it is used only when it was made for an earlier invitation and nobody has signed in to it. Any other is refused, and the message asks that the person signs in once with a code, which verifies the address. Nothing of the account is changed.
- **A mobile** is read with foundation's `Phone`: `98000 00001`, `098000 00001` and `91 98000 00001` are one number, of the setting `default_dial_code` (else +91). What is no mobile number is refused.
- **None:** one is made with no password, **not verified** (`email_verified_at` / `phone_verified_at` empty) and no accepted Terms. The person's first sign-in with a code to that address, or with Google, verifies it. Until then the sign-in API answers `terms_required: true` for the account, as for someone new, and refuses to sign them in without `accept_terms`. The sign-up fields aren't asked of them, as of anyone who has an account. The name typed for them is not marked as their own.
- **A mobile number without an account, while WhatsApp sign-in is off,** is refused: no code could reach it, so nobody could ever sign in to the account.
- **In a list,** `Accounts::maskedAddress($user)` shows the email first. For someone named by their mobile, give it only the mobile, `(object) ['phone' => $user->phone]`, so that their email isn't shown to whoever typed the number.
- Nobody is told here: the module sends its own message. In the activity log: *Made an account for someone they named* (`user-management.account_invited`), with who asked, without the address.

#### The account's mobile, and when forms prefill it
- Stored in `users.phone` as `+919800000001` (how a sign-in by code stores it), so it is also a sign-in identifier; one account per number.
- **Verified** (`phone_verified_at`): set when they sign in with it by code.
- **Saved in Settings** (Country code + Mobile): marked as theirs (user meta `phone_confirmed`); a changed number loses `phone_verified_at` until they sign in with it by code. Removing it needs an email to sign in with.
- **Typed by an admin**: neither; not prefilled.
- Forms prefill country code and mobile with foundation `PersonPhone::real($user)` (`[code, number]`, or null): only a verified number or one they saved.

### 4.2 Login
- Verify identity by email + password
- Reject invalid credentials with safe generic errors
- Establish authenticated session/token per platform standard

### 4.3 List Users
- Support pagination (`page`, `limit`) with deterministic ordering
- Support text search (name/email)
- Enforce tenant/org scoping where applicable

### 4.4 Get User Detail
- Fetch by identifier with scope validation
- Return normalized response shape

### 4.5 Update User
- Validate allowed updatable fields
- Re-check uniqueness when email changes
- Re-hash password only on explicit password update

### 4.6 Delete User
- Restrict to authorized roles
- Prefer soft delete or status deactivation if audit retention is required
- Prevent deletion rules violations (for example last super admin)

### 4.7 Logout
- Ends that browser's session only: apps and other browsers stay signed in
- A new password, asking to delete the account and merging end every session and token
  (`AccountDeletion::signOutEverywhere()`); an app user signs out one device in its Devices list
- Ensure protected routes require re-authentication

## 5. Authorization and Security
- Enforce server-side policy checks on all endpoints
- Apply deny-by-default for unmapped actions
- Protect against enumeration (consistent auth error responses)
- Rate-limit login attempts and log failed authentications
- Validate and sanitize all external inputs

## 6. Data Access and Performance
- Add indexes for `email`, search columns, and tenant scope columns
- Use pagination defaults and max limits to prevent heavy queries
- Avoid N+1 queries when returning role/status metadata

## 7. Audit and Observability
`Support\SecurityActivity` writes these to the activity log (foundation `Activity\ActivityLog`,
actions `user-management.*`) and one info line in the Laravel log, with ids, uids, field names and
an account's status only:

- password set, changed, reset, or stopped because the email was proved
- email or mobile changed; account status changed (any save through the user model)
- accounts merged; account deletion asked for, stopped, done
- role given to or taken from a person (Users screen, older user pages, the first super-admin)
- role or permission made, changed, deleted

Not recorded: the default role at sign-up, and roles other modules give through Spatie.

Capture events for:
- User create/update/delete
- Login success/failure
- Role assignment changes

Minimum fields:
- Actor ID
- Target user ID
- Action
- Timestamp
- Tenant/scope
- Outcome (success/failure)

## 8. Test Strategy
- Unit tests for validators, mappers, and password utilities
- Integration tests for CRUD and auth flows
- Authorization tests for allow/deny behavior by role
- Negative tests for duplicate email and cross-tenant access
- Regression tests for privilege escalation and session invalidation

## 9. Change Management
Any update to the Users module should include:
- Security review
- Migration/rollback plan (if schema changes)
- Updated automated tests
- Release notes for behavior changes
