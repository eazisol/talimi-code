# Deployment guide: Integration Management

**Nothing here has been done.** Not committed, not deployed, not migrated anywhere, not live-verified. Do not
touch CPA, production or server configuration without approval, and do not enable the Scheduler.

## Required server actions (staging, after approval)

1. **Back up the database**, then deploy the code and run `php artisan migrate --force`
   (additive: `2026_11_27_000001_create_integration_management_tables`, `2026_11_27_000002_add_permissions_to_users_table`).
2. **Generate the encryption key on the server** (`php artisan integrations:keys generate`) and add to the server
   environment (same place as `APP_KEY`; never git, never the database):
   `INTEGRATIONS_ENCRYPTION_KEYS`, `INTEGRATIONS_ENCRYPTION_CURRENT`. Optionally set `INTEGRATIONS_ENVIRONMENT=staging`
   (defaults to `APP_ENV`) and `INTEGRATIONS_SMTP_ALLOWED_HOSTS` if SMTP will be changed from the page.
   Clear/rebuild the config cache if the server caches it (`php artisan config:cache`).
3. **Dry-run the import**: `php artisan integrations:import-env` (names and counts only). Review it, then
   `php artisan integrations:import-env --apply`. This snapshots what already works (Gemini, Google, WebXceed, ...)
   into encrypted version 1 and changes nothing else. `.env` is not modified.
4. Check `php artisan integrations:keys status`, then open **Admin > Integrations**: statuses should be
   "configured, not tested". Run each tab's **Test active configuration**.
5. Grant other admins what they need (owner = `ADMIN_SEED_EMAIL`):
   `php artisan integrations:grant-permission <email> integrations.view integrations.test`.
6. Queue workers: nothing to restart for runtime fields (workers refresh before each job). Restart workers only if
   you changed PHP code. Reverb credential changes additionally need the Reverb server restart and a web rebuild.
7. Optional: schedule `integrations:prune` weekly and `integrations:health` hourly **only after** the owner approves
   enabling the Scheduler (it stays disabled until then).

## Rollback of the module itself

Disable use of a database-managed integration by restoring its previous version on the page, or remove the rows
for one integration (`integration_configs`/`integration_versions` where `integration_key = ...`) and the server
environment applies again unchanged. `php artisan migrate:rollback --step=2` removes the tables and the
`users.admin_permissions` column (data in them is lost; `.env` was never altered).

## Environment-specific notes

* Local/e2e: the harness generates a random encryption key per run.
* Staging/production keys must differ. A database dump restored to another environment will not activate the
  source environment's credentials (rows are environment-scoped) and cannot be decrypted without its key.
* The staging security gate and CPA isolation are unchanged by this module.

## Live verification checklist (not yet done)

- [ ] migrations applied; encryption key present; import dry-run reviewed and applied
- [ ] Gemini test passes; summary still works after import (no behaviour change)
- [ ] Google OAuth test passes; Calendar/Drive tabs report linked accounts; sign-in still works
- [ ] WebXceed test email received by the requesting admin; password reset still sends
- [ ] SMTP (if used) test + test email; host on the approved list
- [ ] Reverb: after the server/web rebuild changes, the signed publish test passes and chat broadcasts
- [ ] Green API instance authorized and webhook delivers a message
- [ ] Rotate one non-critical credential end to end (pending -> test -> activate -> rollback)
- [ ] Audit log shows each action; no secret appears in any response, log or database export
