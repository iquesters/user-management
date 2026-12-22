# Users Module Documentation for User

## 1. Purpose
The Users module is used to create, manage, and secure user accounts across the platform. It ensures the right people have the right access and that user data stays accurate.

## 2. Audience
This document is for:
- End users
- Organisation administrators
- Support and operations teams

## 3. What You Can Do in the Users Module
- Create new user accounts
- View and search users
- Open user details
- Edit user information
- Remove users who no longer need access
- Log users in and out securely

## 4. Core Workflows

### 4.1 Create a User
- Enter required details: name, email, and password
- System validates required fields and email format
- System checks email uniqueness
- Account is created and becomes available for login

### 4.2 Log In
- User enters registered email and password
- System verifies credentials
- On success, user is redirected to the dashboard
- On failure, an error message is shown

### 4.3 View, Search, and Navigate Users
- Users are listed in a table view
- Pagination is used for large datasets
- Search supports quick lookup by name or email

### 4.4 View User Details
- Open a user record to view profile and account information
- Typical fields include name, email, status, and assigned role

### 4.5 Edit a User
- Update user fields (for example name/email)
- System re-validates input before saving
- Duplicate email values are blocked

### 4.6 Delete a User
- Select the user and confirm deletion
- User account access is revoked
- Only authorized admins should perform this action

### 4.7 Log Out
- Session is terminated
- User is redirected to login
- Protected pages are inaccessible until next login

### 4.8 Download My Data
- **Settings → Your data & account → Download my data** (in the app: Profile → Your data & account)
- A code is sent to your own confirmed email, or your mobile when you have no confirmed email. Type it to get one file with the details kept about you; passwords and codes are left out
- No confirmed email or mobile yet: confirm one in Sign-in details first
- The file is private: keep it safe. You can download it 3 times an hour

### 4.9 Delete My Own Account
- **Settings → Your data & account → Delete account** (in the app: Profile → Your data & account): tick the box and confirm
- This starts a 30-day countdown (setting `account_deletion_days`): you are signed out of every device right away
- Sign in again before the date and choose **Keep my account** to stop it; until you choose, that is the only page you see
- After the countdown the account is deleted for good: your name, email, mobile, picture and sign-in details are removed; payments, orders and past registrations stay as "Deleted user"
- Not possible while something is unsettled (a paid registration coming up, a payment being checked, the only admin of an organisation, the only super admin): Settings lists what to finish or cancel first
- Emails tell you when it is scheduled, when someone signs in while it waits, when it is cancelled and when it is done
- `/delete-account` explains this to anyone (the app stores ask for such a page)

### 4.10 Change My Email or Mobile, Combine Two Accounts
- **Settings → Sign-in details** (in the app: Profile → Sign-in details) shows the email and mobile you sign in with
- Type a new email or mobile: a code is sent to it; nothing changes until you type the code
- If it belongs to another account, that is said only after the code. If both accounts are yours you can **combine** them: tick the box and choose **Combine accounts**. Registrations, payments, memberships and roles move into the account you are signed in to, and the other account is removed. It cannot be undone
- Not possible for super admins, an account waiting to be deleted, two different Google accounts, or two accounts with different mobile numbers (or emails); the page says why
- An email from Google sign-in can't be changed here (change it in Google)
- If both accounts were registered for the same event, both registrations are kept and the organiser sees a note on each

## 5. Security Principles
- Passwords are stored securely
- All input fields are validated
- Access is granted only after successful authentication
- Unauthorized access is blocked by role/permission checks

## 6. Common Scenarios
- **Cannot create user:** Check required permissions and email format
- **User cannot log in:** Verify account status and password correctness
- **Search not finding user:** Confirm spelling and whether the user exists
- **Unable to edit/delete user:** Verify assigned role and permissions

## 7. Outcome
The Users module provides secure onboarding, controlled access, and efficient day-to-day user administration at scale.
