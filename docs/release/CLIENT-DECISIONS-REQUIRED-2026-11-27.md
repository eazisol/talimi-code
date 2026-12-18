# Client decisions and inputs still required (2026-11-27)

Nothing below was assumed. Each item names the feature, the exact question, the safe options already implemented (or
ready to switch on) and what stays unchanged until the client answers. No flag was enabled.

| # | Feature | Exact question | Options (implemented unless noted) | Default until answered |
|---|---|---|---|---|
| 1 | #5 Delete account | What must "delete my account" do: lock the account, or erase personal data and uploads? | `suspend` (lock + revoke tokens) or `anonymize` (also erase PII and uploaded files; shared records stay, no longer identifying). Set `ACCOUNT_DELETION_MODE`. | `suspend` |
| 2 | #10 Beautify | Is a server/AI "Beautify" expected, or is the client-side clean-up enough? | Client-side only (done). Server/AI Beautify is NOT built: it would be a new AI cost per click. | client-side |
| 3 | #11 Tables | Should old summaries be regenerated to get tables? | Regenerate on demand per summary (existing retry/regenerate), or leave old summaries as they are. | leave as is |
| 4 | #15 Monthly cap | Enable the free-plan 120-minute monthly allowance? | Flag `LECTURE_MONTHLY_MINUTES_ENABLED` (built, tested, OFF), allowance `LECTURE_MONTHLY_MINUTES_FREE`. | OFF |
| 5 | #34 Messaging | Who may start a chat (any student with any provider, or only after a booking)? | Flag `MESSAGING_RESTRICT_NEW_CONVERSATIONS` (built, tested). | unrestricted |
| 6 | #51 Branding | Please supply the official logo, favicon/icon set and og:image. | Fallback assets are in place; replacing files is a drop-in. | fallback |
| 7 | #62 Drive import | Enable "import from Drive into a lecture"? | Flag `DRIVE_IMPORT_ENABLED` (built, tested with a mocked Drive, OFF). | OFF |
| 8 | #63 WhatsApp | (a) Is automatic matching of students by phone wanted? (b) Provide the Green API instance, an authorised test group and set the webhook token. | (a) Today access is admin-granted membership only (no inference). Phone matching is NOT built; it would expose a group to anyone holding a number. | membership only; WhatsApp OFF |
| 9 | CM-B6-08/09 | Field lists for student and provider onboarding | Current fields kept. | current fields |
| 10 | #9 PDF | Production frontend domain for PDF footer/share links (`talimi.co` or `www.talimi.co`)? | `FRONTEND_URL` already drives it. | env value |
| 11 | #68 / CM-B7-04 | Approve enabling the Scheduler? | Scheduler stays disabled; reminders are delivered lazily. | disabled |
| 12 | #52 | Name a native Arabic and Hebrew reviewer. | Machine/MSA wording is in place. | unreviewed |
| 13 | Meeting notes | "Contact Sync" and "Proposal Missing": what do they mean? | Recorded as Clarification Pending, not built. | not built |
| 14 | #4/#60/#61/#39/#41 | Google OAuth client + consent test user and a test Google account for live checks. | App side complete and tested against stubs. | blocked |
| 15 | #65 | Mailbox + SPF/DKIM for live mail checks; rotate the CRM key. | WebXceed and SMTP providers ready in Admin > Integrations. | blocked |
| 16 | #66 | Owner approval for the production deploy, DNS/TLS, CPA isolation and the security gate. | Checklist ready, nothing executed. | blocked |

## Update 2026-11-27 (later): client-approved decisions now implemented locally

The table above is the historical baseline and is kept unchanged. The client has since decided the following; each is built and
tested locally but **not deployed and not live verified**.

| # | Decision | Implemented as | Still open |
|---|---|---|---|
| 1 | #5 deactivation only | Account is deactivated (no anonymisation, no erasure); password + confirmation; sessions/tokens revoked; protected access blocked; provider hidden from listings; data export kept; reactivation by an admin only | Self-service reactivation policy |
| 2 | #10 standard beautify | Client-side only, no AI call, misleading AI wording removed | - |
| 4 | #15 free plan | 3 lectures per week + 120 min per lecture, weekly renewal, atomic backend reservation, retries do not consume allowance, shown on Dashboard/Subscription. Week boundary PROPOSED: Sunday 00:00 in the quota timezone (default Asia/Jerusalem, same as the calendar page); change with `LECTURE_WEEK_STARTS_ON` / `LECTURE_QUOTA_TIMEZONE` | Failed-upload policy, carry-over, PDF/text quota, final week boundary |
| 5 | #34 messaging | Students may message any active, approved, public provider; no cross-role messaging; provider-initiated messaging not broadened | - |
| 5b | Booking and payment offers | Provider-only cards in chat (see MESSAGING-OFFERS-TRACKER-2026-11-27.csv). Payment offers never charge or mark Paid | Payment gateway, currency, commission, tax, refund rules |
| 7 | #62 Drive import | Enabled by default (`DRIVE_IMPORT_ENABLED`), uses the existing pipeline | Real consent by the account holder of talimi.info@gmail.com |
| 8 | #63 phone matching | Verified phone ownership, approved groups only, conflicts to manual review, admin override/revocation, audit | Green API credentials, webhook token, authorised test group |
| 10 | #9 domain | Production https://www.talimi.co, staging https://staging.talimi.co, both through `FRONTEND_URL` (nothing hard-coded) | - |
| 6 | #51 branding | Built from the supplied PNGs (logo, icon, favicons, app icon, PDF) | Dark-background logo variant, high-resolution icon art, final landing page |
| 15 | #65 e-mail | Runbook only: docs/release/EMAIL-VERIFICATION-RUNBOOK.md | Mailbox access, SPF/DKIM/DMARC, live send |

Unchanged pending client inputs: onboarding field lists (CM-B6-08/09), updated dashboard requirements, final landing page,
native AR/HE review, Green API credentials and test group, payment gateway and rules.
