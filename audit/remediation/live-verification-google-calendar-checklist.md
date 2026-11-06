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
