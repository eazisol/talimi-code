# Client testing accounts on staging (runbook, no secrets)

Written for: the owner/ops person who will run this on the Windows staging VPS and hand the logins to the client.

Status on 2026-11-16: **the command and the verification script are ready and tested locally. The accounts do NOT exist on staging yet**, because nobody has run the command on the VPS. Nothing here has been verified on the real staging server.

| Account | Role | What it gets |
|---|---|---|
| `student@talimi.co` | student | verified e-mail, active, country Israel, language English, free plan |
| `mentor@talimi.co` | provider | provider plan on, profile **approved and listed**, Sunday-Thursday 09:00-17:00 (60 min slots, Asia/Jerusalem), chat $5 and Zoom $10 placeholder prices |
| `admin@talimi.co` | admin | role `admin` (the app has no finer admin permissions: the admin middleware checks the role) |

## 1. What the command does (`php artisan talimi:create-test-accounts`)
- Refuses to run unless `--staging-host` equals the host of `APP_URL` and that host is local or contains `staging`. The production hosts (`talimi.co`, `www.`, `api.`, `beta.`, `app.`) are always refused.
- Looks at all three e-mails first and prints a plan. An existing account is **never changed** (no password reset, no role change, no profile change).
  - `CONFLICT`: the e-mail belongs to a user with a different role. **Nothing at all is created** while any conflict exists (exit code 1), with or without `--skip-existing`.
  - `EXISTS`: the e-mail already is a user with the right role (for example the seeded `admin@talimi.co`). The report gives its id, status and creation date and says that no password will be issued. If other accounts are still missing, **nothing is created** (exit code 2) unless you pass `--skip-existing`, which creates only the missing ones and still leaves the existing ones to the owner (exit code 2).
  - All three already exist: "nothing to do" (exit code 0).
- Generates a separate random 20-character password per new account (lower, upper, digit, symbol). Passwords are printed **once** to the console, stored only as hashes, never written to a file or the log. Passwords are not in the repository and are not in this document.
- `--dry-run` prints the same plan plus exactly what a real run would do (create, refuse, or nothing to do) and the same exit code, creates nothing and prints no password. Run it first: it shows every existing-account conflict before any account is created.
- `--only=student,mentor,admin` limits the roles. Exit codes: 0 done or nothing to do, 1 refused or role conflict, 2 existing accounts need an owner decision.

## 2. Before you run it
1. The command is new code. It must be on the VPS first (normal deploy of the `staging` branch, or copy `backend/app/Console/Commands/CreateTestAccounts.php`). It is currently uncommitted in the working tree, so committing and deploying needs the owner's approval. The command uses only the old tables (`users`, `mentor_profiles`, `mentor_availability`), so no migration is needed for it.
2. Check that `APP_URL` in the staging `.env` is the staging API host (prints only that line):
   `Select-String -Path C:\Talimi-Staging\source\backend\.env -Pattern '^APP_URL='`
3. **Known conflict to expect:** `database/seeders/AdminSeeder.php` creates `admin@talimi.co` by default (`ADMIN_SEED_EMAIL`). If the staging admin was seeded, the dry run reports `EXISTS: admin@talimi.co is already registered with role admin (id ..., status ..., created ...)` and says that no password will be issued. The command will not create, overwrite or reset that account. The owner then decides: use that admin's existing password (the `ADMIN_SEED_PASSWORD` the server was set up with), or choose another admin address (that needs a small change to the command and is not done automatically). Until then run with `--skip-existing` to create only the student and provider. **The real staging dry run (2026-11-16) found that `admin@talimi.co` belongs to an existing Mentor with id 4**: see section 8 for the approved-by-the-owner way to free that address without deleting anything.
4. Notification e-mails: these addresses are on the real `talimi.co` domain. If staging has working mail or CRM e-mail, booking and message notifications for these accounts will be delivered to those mailboxes. Confirm that is acceptable.

## 3. Commands to run on the Windows VPS (interactive console, as the deploy user)
```powershell
cd C:\Talimi-Staging\source\backend

# 1) preview: lists every existing account / conflict, creates nothing, prints no password
& C:\Talimi-Staging\php83\php.exe artisan talimi:create-test-accounts --staging-host=api-staging.talimi.co --dry-run

# 2a) all three are missing: create them (passwords appear once on screen)
& C:\Talimi-Staging\php83\php.exe artisan talimi:create-test-accounts --staging-host=api-staging.talimi.co

# 2b) some already exist (for example the seeded admin): create only the missing ones
& C:\Talimi-Staging\php83\php.exe artisan talimi:create-test-accounts --staging-host=api-staging.talimi.co --skip-existing

# 3) after copying the passwords into the password manager
Clear-Host
```
Run it in an interactive window only (not as a scheduled task, not with output redirected to a file, and with PowerShell transcription off), so the passwords never reach a log. The command does not change server permissions, services or CI/CD.

## 4. Delivering the passwords privately
- Copy each password straight into a password manager item (for example a shared vault item in Bitwarden or 1Password) and share that item with the client. Alternatively use a view-once, expiring secret link, one link per password.
- Send the usernames and the link or vault invitation through different channels than the passwords. Never e-mail or chat the passwords in plain text, never put them in a ticket, the repository, or this progress file.
- They are temporary: ask the client to change them after the first login (Profile, change password), and suspend or remove the three accounts when testing ends (admin Users page, or the owner removes the rows).

## 5. Verify on real staging (after the command has run)
The script logs in, reads, and logs out (deleting its tokens). It creates no data. Passwords come from the environment only and are not printed.
```powershell
cd <repo root>
function Get-Plain($label) { $s = Read-Host $label -AsSecureString; [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($s)) }
$env:VERIFY_API_URL = 'https://api-staging.talimi.co/api/v1'
$env:VERIFY_WEB_URL = 'https://staging.talimi.co'
$env:TEST_STUDENT_PASSWORD = Get-Plain 'student password'
$env:TEST_MENTOR_PASSWORD  = Get-Plain 'mentor password'
$env:TEST_ADMIN_PASSWORD   = Get-Plain 'admin password'
# if the admin already existed and its password is not one of the new ones: $env:VERIFY_ROLES = 'student,mentor'
node e2e\smoke\verify-test-accounts.mjs
Remove-Item Env:TEST_STUDENT_PASSWORD, Env:TEST_MENTOR_PASSWORD, Env:TEST_ADMIN_PASSWORD
```
It checks: each login and role; student dashboard data; provider profile approved and listed, earnings and sessions, listed publicly; admin stats, users and provider queue; that students and providers are refused the admin API and students are refused the provider API; and that the web app shell answers. The role-based redirect to `/dashboard`, `/mentor` or `/admin` happens in the browser and is covered by the local unit test of `postLoginRoute`; checking it on the real site needs a browser login with the real passwords.

## 6. What was verified (2026-11-16)
| Check | Result | Evidence |
|---|---|---|
| Command rules: refuses without confirmation, on a mismatched, production or non-staging host; dry run lists every existing account and conflict before anything is created (exit 2 for an existing admin, exit 1 for a role conflict); nothing is created on a conflict or when some accounts exist unless `--skip-existing`; an existing admin keeps its hash, name and role; creates 3 roles with distinct strong hashed passwords; provider approved, listed, plan active, 5 availability rules; logins; role permissions (admin 200, others 403); idempotent re-run; `--only` | PASS | `php artisan test --filter CreateTestAccountsTest` 8/8 (109 assertions, in-memory DB) |
| Full flow on a scratch copy of the local database with a local API: create, then log in as each account and run the verification script | PASS 20/20 checks | Local API on 127.0.0.1 with a disposable copy of the DB; the copy already contained a seeded `admin@talimi.co`, which the command correctly left untouched; the admin was then created in the scratch copy to verify its checks. Passwords were never displayed, and the scratch files and server were removed |
| Original local database | unchanged | hash `73921c45a05bb25a` before and after |
| **Real staging: accounts created** | **NOT DONE** | needs the VPS run in section 3 |
| **Real staging: login, dashboards, permissions** | **NOT VERIFIED** | needs the accounts and the passwords (section 5) |

## 7. What the client can test, and what cannot be tested yet
"Ready" means complete in the tracker and verified in the repository's tests on a local or disposable setup. It has **not** been verified on the real staging site with these accounts.

**Ready to test (no external service needed):**
- Student: sign up and log in, onboarding, profile, dashboard, courses, books upload and signed download, flashcards and spaced repetition, glossary (manual), study streak and weekly goal, forum, calendar page (manual events), provider directory and profiles, booking a session, reviews, internal chat, issue reporting, search, EN/AR/HE and RTL, share links.
- Provider: dashboard with real figures, availability, prices, accepting or declining requests, completing sessions, reviews, students, chat and sharing a meeting link in chat (G1), earnings This month and Pending.
- Admin: users (suspend/activate), student verification queue, provider approval queue, reviews and feedback screens, issue-report triage, forum moderation, blog, colleges and majors, processing queue view.

**Needs a live service that may not be configured on staging (ask before testing):**
- AI summaries, Ask AI, question generation, glossary AI, assistant free-text answers, audio/video processing: need a Gemini or OpenAI key, a running queue worker and a spend approval.
- Google sign-in, Google Calendar sync and Google Drive: need the Google Cloud staging project.
- Password-reset e-mail and notification e-mails: need a real mail transport and the rotated CRM key.
- Live realtime chat via Reverb (the app falls back to polling).
- Video-to-MP3 in the browser needs internet access to load its converter.

**Not built, excluded or waiting for client decisions (do not expect these to work):**
- Payments, checkout, paid plans, paid consultation offers, commission and ILS: excluded or not approved. The pricing page still lists prices and checkout returns an error.
- Earnings balance and lifetime are hidden; Withdraw and Export are disabled.
- Two-way ratings (provider rating students), private anonymous feedback to admins, the AI personal assistant (deadlines, reminders, wellbeing, provider recommendations), WhatsApp summaries (the page shows static sample data), Drive import, account deletion (it only suspends), tables in summaries.
- The provider onboarding wizard no longer asks for a transcript, CV or phone OTP (owner decision); the certificate is required.

## 8. `admin@talimi.co` belongs to existing Mentor ID 4: freeing the address (owner approval required)

Situation reported by the real staging dry run: `student@talimi.co` and `mentor@talimi.co` are free; `admin@talimi.co` is the e-mail of an existing Mentor, id 4. The client needs three completely new accounts, so that address must move to the old account without deleting it or anything related to it.

### 8.1 The command: `php artisan talimi:release-account-email`
- Staging only (same host guard as the account command).
- **Reports by default.** It changes nothing unless `--apply` is given, and `--apply` also needs `--confirm-disposable` and the owner's exact approval phrase, which the report prints for that account and host.
- The account must match `--user-id`, `--expect-email` and `--expect-role` exactly. Accounts with role `admin` are never moved.
- It refuses automatically when the account shows real use: any order, any completed session, any review. Code cannot prove that an account is a throw-away test account, so it also prints the account details and counts of related data (sessions, chats, posts, files, tokens ...) for the owner to judge. **Nothing is moved until the owner has read that report and typed the approval phrase.**
- It changes only `users.email`, to `archived-user-<id>-<hex of the original address>@archive.invalid` (the `.invalid` domain can never receive mail). The account is not deleted, suspended, renamed or re-roled; its password, profile, availability, sessions, chats and every other record are untouched. Because the original address is encoded in the new one, the rollback needs only the account id.
- **The inspection is schema-checked and never skips a check.** Before it counts anything it verifies that every table and column it reads exists in the real database; if one is missing, or a count query fails, it stops with `REFUSED: the safety inspection cannot be done because this database does not have: ...`, offers no plan, changes nothing and says not to treat the account as disposable. Reviews are counted through the account's own student-side reviews, its provider profile and, indirectly, its sessions (`session_reviews` has no `mentor_id` column).
- Side effects to know: e-mails for that old account (notifications) go to the unreachable archive address; existing login tokens of that account keep working; the account can no longer log in with the old address (it logs in with the archive address and its old password).

### 8.2 Exact VPS commands (interactive console, deploy user; nothing here is run automatically)
```powershell
cd C:\Talimi-Staging\source\backend
$php = 'C:\Talimi-Staging\php83\php.exe'

# 1) Inspect Mentor ID 4: read only. Read the account details and the counts of related data.
& $php artisan talimi:release-account-email --staging-host=api-staging.talimi.co --user-id=4 --expect-email=admin@talimi.co --expect-role=mentor
#    It prints the plan, the approval phrase, the exact --apply command and the exact rollback command.
#    Exit code 1 means REFUSED (real-use evidence, wrong account, ...): stop and tell the engineer.

# 2) Only after the owner has approved: free the address (copy the --apply line printed in step 1).
& $php artisan talimi:release-account-email --staging-host=api-staging.talimi.co --user-id=4 --expect-email=admin@talimi.co --expect-role=mentor --confirm-disposable --apply --approval="I APPROVE RELEASING admin@talimi.co FROM USER 4 ON api-staging.talimi.co"

# 3) Check the three addresses are free, then create all three new accounts (passwords appear once)
& $php artisan talimi:create-test-accounts --staging-host=api-staging.talimi.co --dry-run
& $php artisan talimi:create-test-accounts --staging-host=api-staging.talimi.co
Clear-Host
```
Then copy the passwords into a password manager (section 4) and run the verification script (section 5) from a machine that can reach staging.

### 8.3 Rollback
The old account's address can come back only if the new account is not holding it, because an e-mail is unique. The restore command therefore refuses while another account has the address and never touches that account by itself.
```powershell
# a) Report only: shows who holds admin@talimi.co now
& $php artisan talimi:release-account-email --staging-host=api-staging.talimi.co --user-id=4 --restore --restore-email=admin@talimi.co

# b) If the NEW admin holds it: the owner decides what to do with the new account. One reversible way is to give it a different address
#    (check first that the id is the NEW admin's, not 4):
& $php artisan tinker --execute="echo App\Models\User::where('email','admin@talimi.co')->first(['id','role'])"
& $php artisan tinker --execute="App\Models\User::where('email','admin@talimi.co')->where('id','!=',4)->update(['email'=>'new-admin-archived@archive.invalid']);"

# c) Restore Mentor ID 4's original address (exact approval phrase is printed by step a)
& $php artisan talimi:release-account-email --staging-host=api-staging.talimi.co --user-id=4 --restore --restore-email=admin@talimi.co --apply --approval="I APPROVE RESTORING admin@talimi.co TO USER 4 ON api-staging.talimi.co"
```
Restoring never deletes the new accounts; whether to keep, suspend or remove them is a separate owner decision.

### 8.4 Verification status (2026-11-16)
| Check | Result | Evidence |
|---|---|---|
| Release and restore rules: staging-only; report by default; exact account match; admin never moved; refuses on completed session or order; apply needs the confirmation flag and the exact phrase; only the e-mail changes, all other fields, profile, availability, chats and the password stay; all three new accounts can be created afterwards; restore refused while the address is taken, works once free, only for a matching archive address | PASS | `php artisan test --filter "ReleaseAccountEmailTest|CreateTestAccountsTest"` 17/17 (182 assertions, in-memory DB) |
| Report format on a scratch copy of the local database (an admin row set to a mentor role to mimic staging) | PASS, nothing changed | original DB hash unchanged (`73921c45a05bb25a`) |
| Real VPS inspection of Mentor ID 4 with commit `b20a7b6` | **FAILED** (owner's run): `SQLSTATE[42S22]: Unknown column 'mentor_id' in 'session_reviews'` | cause: the review count used a column that does not exist (reviews have `mentor_session_id`, `mentor_profile_id`, `student_id`). SQLite, used by the tests, silently treated the unknown quoted column as text, so the tests did not catch it while MySQL raised the error. Fixed in the next commit (see below); nothing was changed on the VPS by that failed read |
| Fix: reviews counted via student side, provider profile and sessions; every table and column checked against the real schema first; every query column re-checked; a mismatch or failed query stops the command | PASS | `php artisan test --filter "ReleaseAccountEmailTest\|CreateTestAccountsTest"` 21/21 (278 assertions): the migrated schema contains every required column; reviews found through all three paths; a missing table stops the command with no plan and no change, even with `--apply` and the approval; report runs against the real migrated schema. Limit: run on SQLite only (no MySQL here); the schema is verified with `Schema::hasColumn`, which is database-independent, so the VPS re-run is the MySQL confirmation |
| **Inspection of the real Mentor ID 4 (re-run after the fix)** | **NOT DONE** | needs the fixed commit on the VPS and the owner's run of step 1 |
| **Real staging: release, creation of the three accounts, login, permissions and dashboards** | **NOT DONE** | needs the owner's approval and the VPS run; then the verification script |
