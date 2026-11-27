# Configuration, rotation and rollback

## States of a version

`pending` -> (tested) -> `active` -> `superseded` (restorable while its credentials are retained) -> secrets erased
by retention; or `revoked` (credentials erased on purpose); `failed` is a version whose test failed (kept for history).

## Normal change

1. Open the integration tab, change fields or type a new credential, **Save as pending** (re-enter the password
   if asked). Only changed fields are sent. The active configuration is untouched and keeps working.
2. **Test pending configuration**: runs the provider test with the candidate's own credentials. The result is
   stored against that exact version; editing creates a *new* version, so an old success can never activate a
   changed configuration.
3. **Activate**: blocked unless the test passed. If the provider offers no safe check (status `not_tested`,
   `unsupported`, `external_setup_required`) an explicit "activate without a successful test" approval is
   possible; a *failed* test has no override. Activation is one transaction with optimistic concurrency
   (`lock_version`): two admins cannot silently overwrite each other (HTTP 409).
4. The revision counter is bumped; web requests and queue workers pick the new values up on their next request /
   job / loop. In-flight jobs finish with the values they already hold; the next job uses the new ones.
5. Health: connected if the version tested OK; otherwise "configured, not tested". Required actions are listed.

## Rollback and revocation

* **Restore this version** re-activates a previously active, non-revoked version whose credentials are still
  retained (re-authentication required, audited). Previous values are never shown.
* **Erase credentials** (revoke) permanently removes a non-active version's secrets.

## Provider specifics

* **Google OAuth**: replacing the client id/secret may invalidate existing user links; the page warns that users
  may have to reconnect. User tokens are never read, shown or deleted by this page. Calendar and Drive hold only
  their own settings and report on the shared client.
* **Reverb**: app id/key/secret must also be changed on the **Reverb server** (restart it) and the key in the
  **web build** (`VITE_REVERB_APP_KEY`, rebuild). After activation the status is `restart_required` until a signed
  publish succeeds against the server, i.e. publisher and server agree. Talimi never restarts anything.
* **SMTP**: the host must be on the approved list (the server's current `MAIL_HOST` or
  `INTEGRATIONS_SMTP_ALLOWED_HOSTS`); a test email goes only to the requesting admin; disabling forces the
  `array` mailer (nothing sent, nothing logged).
* **Green API**: the webhook secret must also be registered in the Green API console (shown as an external action).
* **AWS**: access check only; do not expect files to move to S3.
* **Payments**: disabled, no fields.

## Switching the AI provider

AI provider settings > Active provider (and optional per-feature mapping). The readiness test refuses a provider
that is not configured and any assignment to a provider that does not implement the feature; document
processing stays Gemini. Nothing is switched silently and no billed call is made by the test.

## Operational commands

```
php artisan integrations:import-env [--provider=x] [--apply] [--force]   dry run by default
php artisan integrations:keys generate|status|rotate
php artisan integrations:grant-permission <email> <permission...> [--revoke]
php artisan integrations:prune
php artisan integrations:health [provider]      manual/scheduled non-billing tests (not scheduled by default)
```
