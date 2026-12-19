# Bookly account and session guide

Use this guide for access reviews, departures, device loss and credential changes. It describes the Phase 3 defaults. Check the deployed settings separately. The procedures below are for authorized account owners and administrators. Never collect passwords, authenticator codes, QR images or session values in tickets.

## Customer sessions

1. Registration or sign-in issues a Sanctum bearer token. Registration can leave verification pending. A signed-in customer must still satisfy the verification checks for shopping. Bookly records device information and can send a new-device notice.
2. The default lifetime is seven days from issue (`SANCTUM_EXPIRATION=10080`, in minutes). Activity does not extend it. There is no refresh endpoint. After expiry the customer signs in again.
3. Under **Where you're signed in**, check device and last use. Sign out one other device or all others. Use normal logout for the current device. The shared demo account has restricted session management.
4. For a lost device, revoke that session from a trusted device. For suspected credential exposure, secure the recovery mailbox and reset the password. A reset revokes all sessions. Check the session list again after signing in.

## Staff and administrator sessions

A member uses the appropriate portal and a password. A new member must enroll an authenticator and confirm a code before using protected staff features. Enrolled members complete a single-use challenge within five minutes. The API checks staff status again at challenge completion. Five wrong codes trigger a 15-minute account limit.

Staff sessions last **up to eight hours** and administrator sessions **up to four hours** from issue. The global Sanctum lifetime can impose an earlier limit. Check login history and sessions under the staff account. Revoke a specific session, all others or all sessions. Logout revokes the current session. A password reset removes all tokens while preserving enrolled two-factor authentication.

### Inactivity and browser storage review

The API checks both the absolute deadline and **30 minutes of inactivity**. It measures idle time from sign-in or the last accepted activity request. Dashboard polling and customer shopping do not count. The browser warns about two minutes before idle expiry. Save unfinished edits promptly and lock your workstation when leaving it.

The frontend keeps separate customer and staff records in localStorage. Same-origin tabs share changes and reloading preserves login. The client checks expiry when reading a token. An authentication failure clears the matching current session. A delayed response for a previous login should leave the replacement session intact. Browser storage is readable by scripts on that origin, so use a dedicated staff browser profile and avoid shared logins.

The storefront sends an empty POST to `/staff/auth/activity` for keyboard, pointer, touch or wheel input in a visible workspace, throttled to one request per 30 seconds per tab. It shares the acknowledged time across tabs. Offline input does not extend the deadline. Returning after expiry requires a fresh sign-in. No typed text or pointer coordinates are sent.

For a future browser change, compare today's bearer flow with HttpOnly, Secure cookies. Cookies limit direct script access but require a plan for cross-site hosting, CSRF protection, credentialed requests, logout and concurrent customer/staff sessions. Test both deployed origins and non-browser clients before migration. Keep the existing bearer transport until those deployment and client requirements have been validated.

## Sensitive actions

| Action | Required confirmation and effect |
| --- | --- |
| Change customer password | Supply the current password and confirm the new one. A first password requires a sign-in less than ten minutes old. Other sessions end. |
| Change email | Prove identity with the password or a recent passwordless sign-in. Confirm the code sent to the new mailbox. Other sessions end and the previously verified mailbox receives notice. |
| Connect a social account | Confirm identity and complete provider verification. Keep a working sign-in method before disconnecting a provider. |
| Close own account | Type DELETE and complete the identity check for that sign-in method. Treat closure separately from a temporary suspension. |
| Administrator closes a customer account | Confirm the exact customer email or phone, administrator password and current authenticator code. Check the customer identity before proceeding. |
| Change staff access | Another authorized administrator should verify the approved role and permission list. Saving a changed role or permission set revokes existing tokens. Review the audit entry. |

The last row includes an operator check. It does not imply a new authentication prompt. Financial approval rules belong to Phase 4.

## Staff permissions

Use the smallest set needed for the job. A null custom list gives a standard member all eight defaults. An explicit empty list grants none of those eight. An administrator receives all defaults plus the four administrator permissions. Role checks on individual routes still apply.

| Scope | Standard permissions available | Intended use |
| --- | --- | --- |
| Catalogue | `catalog:view`, `catalog:manage` | Browse records, maintain catalogue |
| Orders | `orders:view`, `orders:manage` | Inspect orders, process permitted changes |
| Customers | `customers:view`, `customers:manage` | Read customer records, provide permitted account support |
| Reviews | `reviews:manage` | Moderate reviews |
| Support | `support:manage` | Manage support conversations |
| Administrator additions | `reports:view`, `members:manage`, `settings:manage`, `newsletter:manage` | Reporting, staff administration, settings and newsletters |

Use [the API reference](API.md) and the route checks for individual actions. For example, customer deactivation requires an administrator even when a member manages customers. Check each member's role, custom list and continuing need when duties change. Have the member sign in again after changes.

## Recovery and deactivation

- **Forgotten staff password.** Use the registered mailbox and normal password reset. Confirm the member can complete the authenticator challenge afterward. A password reset alone does not replace a lost authenticator.
- **Lost authenticator.** A different administrator verifies identity through an established independent channel. If the device may be compromised, deactivate the account first and secure its mailbox and password. Use the member's two-factor reset action, which revokes sessions. Restore access only after identity and credentials are secure. Supervise fresh enrollment and verify a new login. Record the approving administrator, time and outcome.
- **Administrator lockout.** Maintain a second authorized administrator with independent credentials. Self-reset of two-factor authentication is blocked. Do not assume printable recovery codes are available. If no administrator can sign in, escalate to the verified service owner for an approved recovery plan. Do not disable enforcement or edit authentication records manually.
- **Departure or suspension.** Deactivate the member, verify the audit entry, remove external service access and rotate shared credentials they could use. Role changes alone are insufficient for offboarding. The system prevents self-deactivation and protects the last active administrator.
- **Customer suspension.** An administrator deactivates the account and existing tokens are revoked. Password and social login are blocked. Staff deactivation also blocks completion of a pending authenticator challenge. Reactivation requires fresh sign-in. Revocation applies to subsequent requests and cannot reverse completed actions.

## Credential rotation procedure

1. Assign an owner and record the reason, affected systems and time. Rotate on suspected exposure, staff departures affecting shared access, or provider expiry. Review ownership during regular access reviews.
2. For personal credentials use the account procedures above, choose a unique password and review remaining sessions. For a lost authenticator use the supervised reset procedure.
3. For service credentials inventory all consumers, including workers and scheduled jobs. Create a replacement in the provider console, store it in the environment's secret manager and update consumers. Keep test and production credentials separate. If compromise is suspected, revoke the exposed credential immediately and coordinate any outage.
4. Restart or redeploy affected processes. Verify the expected operation with a non-destructive check and inspect delivery or error status. Where overlap is allowed, retire the old credential after verification. If verification fails, pause affected jobs and issue a replacement rather than restoring a compromised value.
5. Record completion, provider revocation status and remaining actions without secret values. Treat Laravel APP_KEY and backup encryption keys as separate migration projects. Test decryption and restore first because existing encrypted data, including staff authenticator secrets, must remain recoverable.

## Verification references

- Backend: `IssuesTokens`, `ConfirmsIdentity`, `StaffUser`, `StaffManagementService`, `routes/api.php`, `config/auth.php` and `config/sanctum.php`.
- Frontend: `src/api/session.ts` and `src/api/client.ts`.
- Use a dedicated test database. From the backend run both commands below. From the frontend run the npm command.

```sh
php artisan test tests/Feature/Auth tests/Feature/Admin/StaffManagementTest.php tests/Feature/Staff/StaffPermissionsAndSessionsTest.php
php artisan test tests/Feature/Admin/CustomerManagementTest.php tests/Feature/Telegram/ShopConnectTest.php
npm test -- --maxWorkers=2 auth session permission security
```
