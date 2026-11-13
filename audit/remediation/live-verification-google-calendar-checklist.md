# Google Calendar and OAuth: live staging checklist (UNVERIFIED)

**Status:** nothing in this file has been run. Everything in batch 4 for Google (rows 4, 39, 41, 60, 61) was verified only against `Http::fake()` and a local stub server. Run this once with an authorized staging Google project and a test account. Do not use production customer accounts.

## Setup
1. Create a **Web** OAuth client in a staging Google Cloud project.
2. Enable the **Google Calendar API**.
3. Scopes: `openid`, `email`, `profile`, and `https://www.googleapis.com/auth/calendar.events`.
4. Use a consent screen in **test mode** and add one test account.
5. Authorised redirect URI: `<STAGING_API>/api/v1/auth/google/callback`.
6. Set on the staging backend: `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI`, `FRONTEND_URL`. **Leave all `GOOGLE_API_BASE` / `GOOGLE_OAUTH_*_URL` overrides unset** so the real Google URLs are used.
7. Make sure the queue worker and scheduler run (the scheduler runs `calendar:sync` every 15 minutes).

## Steps and expected results
| # | Do | Expect |
|---|---|---|
| 1 | In `/calendar`, press **Connect Google Calendar** and approve consent | "Connected" and "Google account: <the Gmail address>" (**not** the Talimi login email) |
| 2 | Create a local event, press **Sync now** | Exactly one event on Google, in the Jerusalem time zone |
| 3 | Edit the title on Google, sync | The Talimi event follows |
| 4 | Delete the event on Google, sync | It disappears in Talimi |
| 5 | Add a Google event, sync | It shows as busy time on the grid |
| 6 | Press Sync twice without changes | No duplicate events |
| 7 | Reconnect and **untick** the calendar permission | An error is shown and the account stays disconnected |
| 8 | Reconnect and **deny** consent | A friendly error; nothing stored |
| 9 | Revoke Talimi at myaccount.google.com/permissions, then press Sync | "Not connected" plus exactly one in-app notification |
| 10 | Use **Disconnect** in profile settings | The grant disappears from the Google permissions page; local tokens are deleted |
| 11 | DST: create events around 2026-10-25 (the repeated 01:30 hour) and a multi-day event | Correct times and days on both sides |
| 12 | Book a mentor session as a student | The event appears on the student's and the mentor's calendars and syncs |

## Known design notes
- Sync lists a -1/+1 month window on every run and never uses sync tokens.
- Token refresh is lazy (on the first 401 or expired token); there is no separate refresh job.
- The disconnect notification text is server English only.
- A tiny residual risk of a duplicate event remains if the process dies between "create on Google" and "save the id".

For Gemini/OpenAI see `ai-provider-contract-batch4.md` section 6.

---

# Batch 5 additions: Google Drive and Sign in with Google (UNVERIFIED, MOCKED-PROVIDER ONLY so far)

Everything below was exercised only with `Http::fake()` PHPUnit tests and the local stub `e2e/support/stubs/google-stub-b5.mjs`. **Real Google = NEEDS LIVE TEST.** Extra setup: enable the **Google Drive API**; add scope `https://www.googleapis.com/auth/drive.readonly` (a sensitive/restricted scope: a production consent screen needs Google verification; test mode with a test account is enough for staging).

## Google Drive
| # | Do | Expect |
|---|---|---|
| D1 | `/drive`, press **Connect Google Drive**, approve | Connected badge and the Google account address (not the Talimi login) |
| D2 | Account with more than 50 files | First 50 listed (folders first), **Load more files** adds the rest, no duplicates |
| D3 | Search for part of a file name, including one with an apostrophe or a backslash | Only matching files; no error |
| D4 | Open a file with the external-link icon | Opens in Google Drive in a new tab |
| D5 | Connect, then **untick** the Drive permission on the consent screen | Error shown, stays disconnected |
| D6 | Connect, then **deny** | Friendly error, nothing stored |
| D7 | Revoke Talimi at myaccount.google.com/permissions, reload `/drive` | Message to reconnect, status "Not connected", one in-app notification |
| D8 | With Calendar also connected, press Disconnect on `/drive` | Calendar stays connected and keeps syncing; Google permissions page still lists Talimi |
| D9 | Disconnect Drive when it is the only feature | Talimi disappears from the Google permissions page; tokens deleted |
| D10 | Import a Drive file into a lecture | **Not implemented** (needs a client decision: allowed types, size limit, quota); skip |

## Sign in with Google
| # | Do | Expect |
|---|---|---|
| S1 | `/login`, **Log in with Google** with an address that has no Talimi account | Sent to `/signup` with name and email pre-filled; after finishing, signed in |
| S2 | Same button with an address that already has a Talimi account (verified e-mail) | Signed in directly, same account (no duplicate) |
| S3 | Existing account created with a password but never e-mail-verified, then Google sign-in with that address | Signed in; the old password no longer works (reset it via "forgot password") |
| S4 | Press Cancel on Google's consent screen | Friendly error on `/login`, no account created |
| S5 | Account already linked to Google account A, sign in with Google account B that has the same e-mail | Refused |
| S6 | Browser history / address bar after sign-in | No bearer token anywhere. A one-time `code=` appears briefly and is removed from the URL by `/login` |
| S7 | Suspended user | "Account suspended." |
| S8 | Mobile app (Capacitor) sign-in | Returns to `co.talimi.mobile://auth/callback` and signs in |

## Mentor booking to calendar (live)
| # | Do | Expect |
|---|---|---|
| C1 | Student books, mentor accepts, both calendars connected | One event in each Google calendar, worded per viewer |
| C2 | Cancel (either side) or mentor declines | The event disappears from both calendars |
| C3 | Stop Google reachability briefly during a booking | Booking still succeeds; the event appears after the next `calendar:sync` (15 min) or queue retry |
