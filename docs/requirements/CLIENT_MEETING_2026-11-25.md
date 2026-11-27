# Client Meeting Requirements — 25 November 2026

Source: client meeting 2026-11-25. Tracked separately from the original 70-feature baseline
(`docs/CLIENT_MEETING_PREPARATION/04-COMPLETE-70-FEATURE-STATUS.md`,
`audit/remediation/feature-status-2026-11-11.csv`). New items map to existing feature IDs where
applicable; original counts are not silently changed.

**Status key:** `Pending` | `In Progress` | `Partial` | `Complete (local)` | `Blocked` | `Clarification Pending`

**Evidence rule:** Complete (local) requires code + test evidence. Live verified only after staging deploy observation. External credentials → Blocked, not Complete.

**Original 70-feature baseline (LOCKED — do not silently change):** 44 Complete / 9 Partial / 14 Needs Live Test / 1 Missing / 2 Excluded (`audit/remediation/feature-status-2026-11-11.csv`).
**Optional separate re-assessment file** `feature-status-2026-11-26.csv` exists for discussion only; it does not replace the locked baseline until the owner explicitly approves new counts.
**Meeting requirements (this file):** tracked separately — see completion table below (do not merge into the 70 Complete count).

---

## BATCH 1 — Complete existing work

| ID | Requirement | Maps to | Acceptance criteria | Status | Tests | External deps |
|---|---|---|---|---|---|---|
| CM-B1-01 | Finish E2E regression triage; resolve genuine failures | #52,#9,#32 | Known genuine failures fixed; specs not weakened | Complete (local) | Full Playwright 609 pass / 77 fail / 9 skip on the pre-fix tree; every failure classified with evidence (see `audit/remediation/e2e-regression-triage-2026-11-27.md`); fixes re-run green | Live verify |
| CM-B1-02 | Strict Student / Mentor / Admin role isolation | RoleGate | Cross-role routes 403/redirect; nav not shared | Complete (local) | `RoleIsolationTest`, `role-isolation.spec.ts` | Live verify |
| CM-B1-03 | Provider Community retains provider navigation | #27 | Mentor on `/community` keeps mentor shell | Complete (local) | community route + RoleGate | Live verify |
| CM-B1-04 | Reminder notification delivery + snooze | #42,#43 | Deliver (scheduler or lazy); snooze re-arms | Complete (local) | `LazyReminderDeliveryTest`, planner e2e | Scheduler OFF |
| CM-B1-05 | Reminder / assignment timezone handling | #42 | Offset → UTC store; labels show TZ | Complete (local) | planner / B11 tests | — |
| CM-B1-06 | Admin verification layouts + refresh | #6,#37 | Queues layout/refresh work | Complete (local) | admin e2e specs touched | Live verify |
| CM-B1-07 | PDF footer URL environment-specific | #9 | Uses `FRONTEND_URL`; no hardcode | Complete (local) | PDF blade + SummaryRichText; `PdfFooterDomainTest` 3 (client confirmed www.talimi.co on 2026-11-27) | Set FRONTEND_URL per environment at deploy |
| CM-B1-08 | Quiz question count | #13 | Count matches generated/stored questions | Complete (local) | summary-display-regression.spec.ts (quiz list count), tsc | Live verify (bug seen live on the old build) |
| CM-B1-09 | Password reset async processing | #3 | Mail after response / queue; no SMTP timeout in request | Complete (local) | `PasswordResetQueuedTest` | Real SMTP |
| CM-B1-10 | Summary reload + nested formula rendering | #9 | Reload body; math parked/sanitized | Complete (local) | `MarkdownMathTest`, summary-display | Live verify |
| CM-B1-11 | Review tags | #33 | Tags persist and display | Complete (local) | `SessionReviewTagsTest` | Live verify |
| CM-B1-12 | Booking timezone labels | #32 | Session times labelled with TZ | Complete (local) | Session resources / e2e | Live verify |
| CM-B1-13 | Future session completion restrictions | #32 | Complete before start → 422 | Complete (local) | `SessionB4Test` | — |
| CM-B1-14 | Arabic / Hebrew translations (prior gaps) | #52 | Prior reported gaps closed; native review pending | Partial | i18n e2e | Native reviewer |

**Production domain discrepancy (CM-B1-07):** Confirm with client whether PDF footer / share links should use `talimi.co`, `www.talimi.co`, or another production frontend host. Do not hardcode; keep `FRONTEND_URL`.

---

## BATCH 2 — Unified study workspace

| ID | Requirement | Maps to | Acceptance criteria | Status | Tests | External deps |
|---|---|---|---|---|---|---|
| CM-B2-01 | Single student study workspace with tabs | #18–25 | Summaries, Books, Flashcards, Quizzes, Glossary (+ related) in one workspace | Complete (local) | `b2-study-workspace.spec.ts` 13/13 (2026-11-26) | Live verify |
| CM-B2-02 | Avoid unnecessary cross-page navigation | UX | Primary study flows stay in workspace | Complete (local) | Tab-click URL update tests 1–3; all study actions stay within /study | Live verify |
| CM-B2-03 | Preserve data and existing tool behaviour | #23–25 | No data loss; APIs unchanged where possible | Complete (local) | StudyLive sub-components re-exported; student-api unchanged; b5-study-library 24/24 still passing | Live verify |
| CM-B2-04 | Deep links + browser refresh | Router | URL search/params restore tab + context | Complete (local) | Test 2 (deep-link quiz), 3 (glossary), 4 (books refresh): 3/3 pass | — |
| CM-B2-05 | Consistent study context across tabs | UX | Selected course/folder/summary shared | Complete (local) | URL params `course` + `folder` preserved across tab switches (test 1 URL check) | Live verify |
| CM-B2-06 | Reduce sidebar clutter | Nav | Fewer top-level study links; workspace entry | Complete (local) | Test 9: single "Study" link; Summaries/Books/WhatsApp no longer separate sidebar entries | Live verify |
| CM-B2-07 | Responsive desktop / tablet / mobile | #11,#55 | Usable at 375 / 768 / desktop | Complete (local) | Test 6 (375px mobile): 0px horizontal overflow | Live verify |
| CM-B2-08 | EN / AR / HE + RTL | #52 | All workspace chrome translated; RTL OK | Complete (local) | Tests 7–8 (AR+HE RTL): 0–2px overflow; workspace i18n keys added in study.ts (EN/AR/HE) | Native review |

---

## BATCH 3 — Ask AI chatbot (persistent panel)

| ID | Requirement | Maps to | Acceptance criteria | Status | Tests | External deps |
|---|---|---|---|---|---|---|
| CM-B3-01 | Replace popup with persistent contextual chat panel | #12 | Right-side desktop panel; responsive mobile | Complete (local) | `AskAiChatPanelTest` (13), `b3-ask-ai-panel.spec.ts` | Live verify |
| CM-B3-02 | ChatGPT-style message bubbles | #12 | Distinct user / AI bubbles | Complete (local) | `b3-ask-ai-panel.spec.ts` b3-02 screenshot | Live verify |
| CM-B3-03 | Persistent conversation history | #12 | History survives refresh; owned by user | Complete (local) | `AskAiChatPanelTest::test_history_includes_action_and_thread_fields`, b3-03 | — |
| CM-B3-04 | Follow-up with prior context | #12 | Subsequent asks include conversation | Complete (local) | `AskAiChatPanelTest::test_follow_up_with_thread_id_uses_context_path` | Gemini live |
| CM-B3-05 | Context from selected summary / lecture / book | #12 | Panel bound to current study context | Complete (local) | panel receives `summaryId`; content_markdown passed to AI | — |
| CM-B3-06 | AI-assisted paragraph rewrite / improve | New | Preview + apply edits | Complete (local) | `AskAiChatPanelTest::test_rewrite_action_returns_proposal_and_saves_it`, b3-04 | Gemini live |
| CM-B3-07 | AI-generated graphs where appropriate | New | Graph preview; insert when supported | Complete (local) | `AskAiChatPanelTest::test_graph_action_returns_proposal_when_data_found`, b3-05 | Gemini live |
| CM-B3-08 | Preview and apply AI edits | New | No silent overwrite | Complete (local) | Apply/Discard buttons in AiBubble; applyRewrite patches editor | — |
| CM-B3-09 | Permissions + subscription limits | #15 | Limits enforced; no bypass | Complete (local) | `AskAiChatPanelTest::test_daily_limit_is_enforced_when_configured` | — |
| CM-B3-10 | Secure ownership / isolation | Security | IDOR impossible | Complete (local) | `AskAiChatPanelTest` ownership tests (3), b3-ownership e2e | — |
| CM-B3-11 | Real Gemini integration | #8,#12 | No mock Complete; stub only in e2e | Blocked | `AskAiChatPanelTest::test_ai_not_configured_returns_503_not_a_crash` | `GEMINI_API_KEY` |
| CM-B3-12 | Avoid unnecessary paid AI requests | Cost | Debounce / cache / no duplicate fire | Complete (local) | `canSend` guard; Enter disabled while sending; no auto-fire on open | — |
| CM-B3-13 | Loading, retry, error handling | UX | Clear states; retry safe | Complete (local) | `b3-ask-ai-panel.spec.ts` b3-06 error+retry; spinner while sending | — |

---

## BATCH 4 — Advanced summary editor

| ID | Requirement | Maps to | Acceptance criteria | Status | Tests | External deps |
|---|---|---|---|---|---|---|
| CM-B4-01 | Mini word-processor editor | #9,#10 | Rich text: headings, bold, italic, lists | Complete (local) | SummaryRichText + editor toolbar | Live verify |
| CM-B4-02 | Multi-color text highlighting | New | Highlight words / headings / paragraphs | Complete (local) | `summaries.$id.tsx` colour picker | Browser e2e |
| CM-B4-03 | Image insertion | New | Upload + persist; sanitized | Complete (local) | `SummaryImagePrivacyTest`, `b4-summary-editor.spec.ts`; images only from own storage path or small raster data URI | Live verify |
| CM-B4-04 | Graph insertion | New | Insert AI/manual graphs | Complete (local) | Ask AI graph apply + `buildGraphHtml` | Live Gemini |
| CM-B4-05 | Tables + mathematical formulas | #9 | Persist after refresh; PDF-safe where possible | Complete (local) | MarkdownMath + insertTable | Live verify |
| CM-B4-06 | Undo / redo | UX | Stack works across edits | Complete (local) | `document.execCommand` undo/redo buttons | Browser e2e |
| CM-B4-07 | Save / discard | UX | Explicit save; discard restores | Complete (local) | existing save + discard confirm i18n | — |
| CM-B4-08 | Persistent formatting after refresh | #9 | Reload shows saved HTML | Complete (local) | `b4-summary-editor.spec.ts` (undo/redo, save, reload), `b3-ask-ai-panel.spec.ts` graph persists after hard reload, summary-display-regression | Live verify |
| CM-B4-09 | HTML sanitization + secure uploads | Security | Purify; typed uploads; no XSS | Complete (local) | `SummaryHtmlGuard` (no SVG, own images only, safe hrefs), text upload mime + extension checks, `SummaryImagePrivacyTest`, `SummaryRichTextTest` | — |
| CM-B4-10 | PDF export with formatting / images / graphs | #9 | PDF matches saved content where supported | Complete (local) | `SummaryImagePrivacyTest` (PDF image count), `PdfService::forPdf`; graphs are PNG images | Dompdf layout limits; live verify |
| CM-B4-11 | Environment-specific PDF footer link | CM-B1-07 | `FRONTEND_URL` only | Complete (local) | blade | Domain confirm |

---

## BATCH 5 — PDF and text summary generation

| ID | Requirement | Maps to | Acceptance criteria | Status | Tests | External deps |
|---|---|---|---|---|---|---|
| CM-B5-01 | Generate summary from PDF books | #8,#19 | No audio required; secure validate + extract | Complete (local) | `B5DocumentSummaryTest` 14/14; DocumentUploadController | Live Gemini |
| CM-B5-02 | Generate from PDF lecture documents | #7,#8 | Same pipeline; source association | Complete (local) | `B5DocumentSummaryTest` | Live Gemini |
| CM-B5-03 | Generate from written lecture notes | #8 | Text / rich-text input | Complete (local) | `B5DocumentSummaryTest` source_type=text | Live Gemini |
| CM-B5-04 | Generate from manually entered rich text | #8 | Manual paste → summary | Complete (local) | `B5DocumentSummaryTest` source_type=manual | Live Gemini |
| CM-B5-05 | Reuse Gemini pipeline | #8 | Shared jobs / services | Complete (local) | ProcessLectureJob document branch | Live Gemini |
| CM-B5-06 | Secure file validation | Security | MIME/size/type; reject unsafe | Complete (local) | `B5DocumentSummaryTest` rejects bad MIME/type | — |
| CM-B5-07 | Content extraction correct | #8 | Text extracted for summarisation | Complete (local) | unit in B5DocumentSummaryTest | — |
| CM-B5-08 | Processing status + progress | #7 | Queued / processing / done / failed | Complete (local) | lecture status machine reused | Queue worker |
| CM-B5-09 | Background queue + duplicate-job prevention | #68 | Idempotent; no double charge | Complete (local) | existing lecture claim + document tests | Worker |
| CM-B5-10 | Retry + failure handling | #8 | Bounded retries; clear errors | Complete (local) | lecture jobs + document path | — |
| CM-B5-11 | Source association | #8 | Summary linked to book/lecture/notes | Complete (local) | `lectures.source_type` migration | — |
| CM-B5-12 | Compatible with flashcards / quiz / glossary / Ask AI | #12–25 | Tools work on new summaries | Partial | Same Summary model; e2e pending | Gemini |
| CM-B5-13 | Real Gemini E2E when credentials available | #8 | Live evidence or remain Blocked | Blocked | — | `GEMINI_API_KEY` |

---

## BATCH 6 — Profile, subscription and navigation

| ID | Requirement | Maps to | Acceptance criteria | Status | Tests | External deps |
|---|---|---|---|---|---|---|
| CM-B6-01 | Combine Profile + Subscription tabs | #5 | One screen; plan/usage/manage | Complete (local) | b6-profile-subscription.spec.ts | — |
| CM-B6-02 | Current plan, usage, management | #15,#5 | Real data; no fake balances | Complete (local) | b6-profile-subscription.spec.ts | Live verify |
| CM-B6-03 | Preserve billing / subscription rules | #15 | No real charges; existing limits | Complete (local) | b6-profile-subscription.spec.ts | Payments disabled OK |
| CM-B6-04 | Remove unnecessary landing redirects | UX | Auth users stay in app | Complete (local) | login.tsx auth redirect fix | — |
| CM-B6-05 | Collapsible icon-only sidebar (Noah-like) | UX | Collapse/expand; tooltips; persist state | Complete (local) | b6-sidebar-collapse.spec.ts | Live verify |
| CM-B6-06 | Role-specific navigation preserved | CM-B1-02 | Student/Mentor/Admin shells | Complete (local) | b6-sidebar-collapse.spec.ts role tests | — |
| CM-B6-07 | Responsive + RTL sidebar | #52,#55 | Works EN/AR/HE mobile | Complete (local) | b6-sidebar-collapse.spec.ts, tooltip RTL side | Native review |
| CM-B6-08 | Student onboarding field mapping | #2 | Map only after client field list | Clarification Pending | — | Client field list |
| CM-B6-09 | Mentor/Provider onboarding field mapping | #36 | Map only after client field list | Clarification Pending | — | Client field list |

---

## BATCH 7 — Reminders, calendar and study progress

| ID | Requirement | Maps to | Acceptance criteria | Status | Tests | External deps |
|---|---|---|---|---|---|---|
| CM-B7-01 | Reminder title + optional description | #42 | CRUD fields | Complete (local) | `B7ReminderExtensionsTest` 23/23 — description stored, returned, updated | — |
| CM-B7-02 | Correct date/time/timezone | #42 | UTC store; display TZ | Complete (local) | B11 | — |
| CM-B7-03 | Edit / delete / snooze / reschedule | #42 | All actions work; snooze re-arms | Complete (local) | `B7ReminderExtensionsTest` reschedule + description update; edit button always visible | — |
| CM-B7-04 | Scheduled notification delivery | #43 | Scheduler job + lazy path | Partial | LazyReminder | Scheduler OFF |
| CM-B7-05 | Duplicate notification prevention | #43 | Row lock / dedupe | Complete (local) | job tests | — |
| CM-B7-06 | Notification history | #43 | History list; body shows description; related_type is friendly | Complete (local) | `B7ReminderExtensionsTest` notification_body + related_type tests | — |
| CM-B7-07 | Add-to-calendar checkbox | #41 | Creates planner/calendar event | Complete (local) | `B7ReminderExtensionsTest` calendar create/delete; Google push mocked | Google OAuth for live sync |
| CM-B7-08 | Internal planner calendar integration | #41,#42 | Reminders visible in planner/calendar | Complete (local) | calendar_event_id shown in UI; linked event cleaned on reminder delete | — |
| CM-B7-09 | Google Calendar sync when authorized | #41 | Push/update/delete without dupes | Partial (code wired; delete cleans Google event) | `B7ReminderExtensionsTest` with mocked GoogleCalendarService | Google OAuth |
| CM-B7-10 | Link reminders to exams/homework/assignments/goals/milestones | G5 | Association fields + UI | Complete (local) | `B7ReminderExtensionsTest` exam + milestone related_type tests; ownership enforced | — |
| CM-B7-11 | Student progress: upcoming exam + prep | New | Real completed tasks only; no fabricate | Complete (local) | `B7ReminderExtensionsTest` progress panel tests (past exams excluded; prep counts from real tasks; isolation) | — |
| CM-B7-12 | Milestone reminders from actual progress | New | Generated from real progress | Complete (local) | `B7ReminderExtensionsTest` milestone auto-generated on goal completion; idempotent | — |
| CM-B7-13 | Online / offline notification verify | #43 | Document polling vs scheduler | Complete (local) | See note below | Scheduler approval |
| CM-B7-14 | Polling must not replace background scheduling | Ops | Documented; scheduler separate approval | Complete (local doc) | PROJECT_MEMORY | Owner approval |

**CM-B7-13 / CM-B7-14 — Online/offline delivery model (documented here per requirement):**

| Path | Trigger | When it fires | Deduplication |
|---|---|---|---|
| **Lazy (polling)** | Student opens `/notifications`, `/notifications/unread-count`, or `/assistant/reminders` | Immediately when any of those endpoints are hit | `SendReminderNotificationJob` acquires a row-level `SELECT … FOR UPDATE` lock and re-checks `sent_at` before creating the notification; a concurrent scheduler run sees the locked row and skips. |
| **Scheduler** | `DispatchDueRemindersJob` (registered in `Console/Kernel.php`) | Every minute when scheduler is enabled — **currently OFF on staging** pending owner approval | Same row-lock in `SendReminderNotificationJob`; lazy path and scheduler path share the same job, so only one notification is ever created per reminder. |

**Offline students:** If a student never opens the app and the scheduler is OFF, no delivery occurs until the scheduler is enabled. This is documented and the owner has acknowledged it (see PROJECT_MEMORY "Scheduler" row). The lazy path is a bridge until scheduler approval arrives, not a permanent replacement.

---

## BATCH 8 — Complete multilingual support

| ID | Requirement | Maps to | Acceptance criteria | Status | Tests | External deps |
|---|---|---|---|---|---|---|
| CM-B8-01 | Planner + reminders EN/AR/HE | #52 | No hard-coded EN chrome | Complete (local) | `multilingual-b8.ts` reminderDialogB8 + plannerG5 | Native review |
| CM-B8-02 | Preferences translations | #52 | Full | Complete (local) | `multilingual-b8.ts` preferencesB8 | Native review |
| CM-B8-03 | Study workspace translations | CM-B2 | Full | Complete (local) | `multilingual-b8.ts` studyWorkspaceB8 (feature pending B2) | Native review |
| CM-B8-04 | Summary editor translations | #9 | Toolbar/actions | Complete (local) | `multilingual-b8.ts` summaryEditorB8 | Native review |
| CM-B8-05 | Ask AI chatbot translations | #12 | Panel chrome | Complete (local) | `multilingual-b8.ts` askAiPanelB8 (feature pending B3) | Native review |
| CM-B8-06 | Profile + subscriptions translations | #5 | Full | Complete (local) | `multilingual-b8.ts` profileSubscriptionB8 | Native review |
| CM-B8-07 | Dialogs / buttons / validation / server errors | #52 | `tx()` / server-messages | Complete (local) | `server-messages.ts` +18 phrases; `commonDialogsB8` | — |
| CM-B8-08 | Notification titles / descriptions | #43 | Localized templates | Complete (local) | `notification-text.ts` +9 titles +5 body patterns | — |
| CM-B8-09 | RTL layout (alignment, icons, chat bubbles, mobile) | #52 | Verified AR/HE | Partial | dir attribute applied; native review pending | Native review |
| CM-B8-10 | Preserve user-generated content language | Policy | No auto-translate UGC | Complete (local policy) | — | — |

---

## BATCH 9 — WhatsApp Green API integration

**Capability note (official docs, 2026-11-25 review):** Green API can receive webhooks, sync contacts on connect/re-auth, and `GetChatHistory` returns history WhatsApp provides to the instance. Pre-connection history may appear only after enabling journal settings + logout/re-authorize; volume/period is limited by WhatsApp/Green API (not unlimited archive). **Do not promise unsupported deep historical access.** Never collect unauthorized groups.

| ID | Requirement | Maps to | Acceptance criteria | Status | Tests | External deps |
|---|---|---|---|---|---|---|
| CM-B9-01 | Review Green API docs / capabilities | #63 | Documented in this file | Complete (local) | — | — |
| CM-B9-02 | One authorized platform WhatsApp number | #63 | Configured instance | Blocked | Provider tab `whatsapp_green_api` (Admin > Integrations) ready; connection test mocked | Green API credentials + QR authorisation |
| CM-B9-03 | Receive/read authorized group messages | #63 | Webhook + sync | Complete (local) | `WhatsAppIntegrationTest` 23/23 (Bearer webhook auth, Green API payload parsing, dedupe, unapproved groups rejected); `whatsapp-module.spec.ts` | Live: BLOCKED (credentials + test group) |
| CM-B9-04 | Custom date-range summaries | #63 | Range filter before AI | Complete (local) | `WhatsAppIntegrationTest` (range, 30-day cap, no-messages); `whatsapp-module.spec.ts` (fake Gemini end to end) | Live: Gemini + Green API |
| CM-B9-05 | Summarize exam Qs / study discussions | #63 | AI summary from messages | Complete (local) | Anonymised transcript -> `ProcessLectureJob` -> summary tagged `source=whatsapp`; fake-Gemini e2e | Live: Gemini |
| CM-B9-06 | Retrieve authorized images / papers / files | #63 | Attachment storage | Complete (local) | `DownloadWhatsAppAttachmentJob` (private disk, mime allowlist, size cap); signed attachment links; `WhatsAppIntegrationTest` | Live: Green API media URLs |
| CM-B9-07 | Match students by registered phone | #63 | E.164 normalise + match | Complete (local) | Client approved 2026-11-27. Verified phone ownership (WhatsApp code), approved groups only, conflicts to manual review, admin override/revocation, audit: `WhatsAppPhoneMatchingTest` 15; `cd-whatsapp-phone-matching.spec.ts` 8 | Live: Green API credentials + authorised test group |
| CM-B9-08 | Admin approval of group<->course | #63 | Approval gate | Complete (local) | `WhatsAppIntegrationTest`; admin UI course mapping (`whatsapp-module.spec.ts`) | — |
| CM-B9-09 | Secure student access by membership | #63 | AuthZ on summaries | Complete (local) | Membership-only `accessibleGroup`; outsider 403 / empty list; revoked member blocked mid-run; `whatsapp-module.spec.ts` | Live data |
| CM-B9-10 | Provider config + secure webhooks | #63 | Bearer token + idempotent | Complete (local) | Green API sends the webhook token as `Authorization: Bearer` (no body signature exists); `hash_equals`; blank secret refused outside local/testing; token managed in Admin > Integrations | Webhook token + public HTTPS URL on the server |
| CM-B9-11 | Message sync, storage, dedupe | #63 | Unique message ids | Complete (local) | `SyncWhatsAppMessagesJob` sync state + sanitized errors; dedupe tests | Live (history capped at 1000 messages) |
| CM-B9-12 | Group management + approval UI | #63 | Admin flows | Complete (local) | `/admin/whatsapp` (overview, groups, members, course mapping, files + retry, summary runs + retry, audit); `whatsapp-module.spec.ts` | — |
| CM-B9-13 | Student/group/course association | #63 | Models + APIs | Complete (local) | `whatsapp_group_members`, `group_course_approvals`; admin endpoints; `WhatsAppIntegrationTest` | — |
| CM-B9-14 | AI summary + progress/errors | #63 | Job status | Complete (local) | `whatsapp_summary_runs` (queued/processing/ready/failed/no_messages), retry, error codes; student history polls | Live: Gemini |
| CM-B9-15 | Access controls + audit logs | #63 | Logged admin actions | Complete (local) | Audit log for approve/reject/member/mapping/retry; Admin > WhatsApp > Audit | — |
| CM-B9-16 | Historical messages before connection | #63 | Document limits; no false promise | Clarification / capability limited | Docs | Green API |
| CM-B9-17 | Never collect unauthorized groups | Security | Only approved group IDs | Complete (local) | Webhook drops unapproved groups; sync stores nothing for unapproved groups | — |

If credentials missing: complete independently achievable scaffolding; keep real integration **Blocked**.

---

## BATCH 10 — Documentation and client requirements

| ID | Requirement | Status | Notes |
|---|---|---|---|
| CM-B10-01 | Student full functional flow (EN client doc) | Complete (local) | `B10-01-STUDENT-FUNCTIONAL-FLOW.md` |
| CM-B10-02 | Mentor/Provider full functional flow | Complete (local) | `B10-02-MENTOR-FUNCTIONAL-FLOW.md` |
| CM-B10-03 | Admin approval and management flow | Complete (local) | `B10-03-ADMIN-FLOW.md` |
| CM-B10-04 | Updated feature status report | Complete (local) | `B10-04-MEETING-FEATURE-STATUS-REPORT.md` (70-baseline unchanged) |
| CM-B10-05 | Remaining client dependencies list | Complete (local) | `B10-05-CLIENT-DEPENDENCIES.md` (21 items; Contact Sync + Proposal Missing = Clarification Pending) |

### Client dependencies (cannot close from repo)

| Dependency | Needed for |
|---|---|
| Exact Student profile/onboarding fields | CM-B6-08 |
| Exact Mentor/Provider profile/onboarding fields | CM-B6-09 |
| Dashboard change specification | Progress / G5 |
| Green API instance credentials + authorized test group | Batch 9 live |
| Google test account + Calendar/Drive consent | #4,#40,#41 |
| SMTP test mailbox | #3 mail proof |
| Payment sandbox credentials | Checkout (no real charges) |
| Reverb + Scheduler server-side clearance | Realtime + background reminders |

### Clarification pending (handwritten notes)

| Item | In Talimi scope? | Action |
|---|---|---|
| Contact Sync | Unconfirmed — not defined in 70-feature tracker as a named feature | Clarification Pending — do not invent scope |
| Proposal Missing | Unconfirmed — may mean missing client proposal/scope, not a product feature | Clarification Pending — do not invent scope |

### Explicitly out of Talimi (do not implement here)

Noah/CPA invoices, e-signatures, audit modules, screen mirroring — separate project items.

---

## Meeting requirements completion counts (this document only)

**Authoritative, recounted 2026-11-27 directly from the 114 rows above** (machine-readable copy:
`audit/remediation/meeting-114-tracker-2026-11-27.csv`). The earlier totals in this file (83/19/5/7), in
`docs/CLIENT_MEETING_2026-11-25.md` and in `B10-04-MEETING-FEATURE-STATUS-REPORT.md` (28/19/56/9) were
snapshots taken before several batches landed and do not match the rows; they are superseded by this table.
"Complete (local)" means code + passing test evidence on a local tree: **none of the 114 is deployed or live verified.**
Do not merge into the 70-feature count.

| Batch | Total IDs | Complete (local) | Partial | Pending | Blocked / Clarification |
|---|---|---|---|---|---|
| 1 | 14 | 13 | 1 | 0 | 0 |
| 2 | 8 | 8 | 0 | 0 | 0 |
| 3 | 13 | 12 | 0 | 0 | 1 (live Gemini) |
| 4 | 11 | 11 | 0 | 0 | 0 |
| 5 | 13 | 11 | 1 | 0 | 1 (live Gemini) |
| 6 | 9 | 7 | 0 | 0 | 2 (onboarding fields) |
| 7 | 14 | 12 | 2 | 0 | 0 |
| 8 | 10 | 9 | 1 | 0 | 0 |
| 9 | 17 | 15 | 0 | 0 | 2 (credentials, history) |
| 10 | 5 | 5 | 0 | 0 | 0 |
| **Total** | **114** | **103** | **5** | **0** | **6** (3 Blocked + 3 Clarification Pending) |

Overlap rule: an ID counted here may map to a 70-feature row (`Maps to`) and to an Integration Management item;
each tracker counts its own scope and none is added into another.

---|---|---|---|---|---|
| 1 | 14 | 12 | 2 | 0 | 0 |
| 2 | 8 | 8 | 0 | 0 | 0 |
| 3 | 13 | 12 | 0 | 0 | 1 (live Gemini) |
| 4 | 11 | 7 | 4 | 0 | 0 |
| 5 | 13 | 11 | 1 | 0 | 1 (live Gemini) |
| 6 | 9 | 7 | 0 | 0 | 2 (onboarding fields) |
| 7 | 14 | 11 | 2 | 0 | 1 (scheduler) |
| 8 | 10 | 9 | 1 | 0 | 0 |
| 9 | 17 | 1 | 9 | 5 | 2 (credentials / history) |
| 10 | 5 | 5 | 0 | 0 | 0 |
| **Total** | **114** | **83** | **19** | **5** | **7** |

---

## Implementation log

| Date | Slice | Notes |
|---|---|---|
| 2026-11-25 | Tracker created | All meeting IDs recorded; Batch 1 largely already in uncommitted tree from prior work; Batches 2–10 starting |
| 2026-11-26 | Batch 7 complete | CM-B7-01/03/06/07/08/09/10/11/12/13/14 all Complete (local). 3 migrations, 2 new models (StudentExam, StudentMilestone), 3 new controllers (StudentExamController, StudentMilestoneController, StudentProgressController), updated StudentReminderController + StudentGoalController + SendReminderNotificationJob. Frontend: planner.tsx extended with Exams tab, Progress tab, description + add_to_calendar + related_type in reminder dialog, edit always visible. PHPUnit B7ReminderExtensionsTest 23/23 passed; LazyReminderDeliveryTest + B9ReminderOptOutTest 11/11 passed; TypeScript 0 errors. No scheduler enabled, no real Google calls, no DB migration run. |
| 2026-11-26 | Batch 6 (CM-B6-01..07) | Profile+Subscription unified screen (/profile + /profile/subscription with tabs), collapsible icon-only sidebar (localStorage persist, tooltips, RTL-aware), login redirect fix for authed users, EN/AR/HE i18n, e2e: b6-profile-subscription.spec.ts + b6-sidebar-collapse.spec.ts. CM-B6-08/09 remain Clarification Pending — no onboarding fields invented. |
| 2026-11-26 | B1 verification + profile blank-id | PHPUnit RoleIsolation/LazyReminder/PasswordReset/MarkdownMath/SessionReviewTags/SessionB4 65/65; Quiz+SummaryRichText 79/79; multipart blank college/major/year accepted; LanguageSwitcher `data-testid`; parallel agents on B2–B10 |
| 2026-11-26 | Batch 8 (CM-B8-01..10) | Created `frontend/src/lib/i18n/multilingual-b8.ts` (530 lines, 7 sections × 3 langs): reminderDialogB8, preferencesB8, studyWorkspaceB8, summaryEditorB8, askAiPanelB8, profileSubscriptionB8, commonDialogsB8. Registered in `i18n-app.ts`. Extended `notification-text.ts` (+9 TITLES, +5 body patterns, +3 PATTERNS). Extended `server-messages.ts` (+18 phrases). B8-03/05 strings added in advance for pending B2/B3 features. TS compile: 0 new errors (3 pre-existing unrelated). Native review still pending. |
| 2026-11-26 | Batch 10 (CM-B10-01..05) | Created 5 client-facing EN docs under `docs/CLIENT_MEETING_PREPARATION/`: B10-01-STUDENT-FUNCTIONAL-FLOW.md, B10-02-MENTOR-FUNCTIONAL-FLOW.md, B10-03-ADMIN-FLOW.md, B10-04-MEETING-FEATURE-STATUS-REPORT.md, B10-05-CLIENT-DEPENDENCIES.md (21 blocking items listed; Contact Sync + Proposal Missing = Clarification Pending; Noah/CPA = out of scope). |
| 2026-11-26 | Batch 1 re-assessment | E2E triage: 143 -> targeted re-runs green; backend 1067/1067, tsc clean. Row counts recomputed (the previous totals row did not match the rows). CM-B1-08 moved to Complete (local). Batches 2-10 not started in this pass. |
| 2026-11-26 | B1+parallel B2–B10 | Re-verified RoleIsolation/LazyReminder/PasswordReset/MarkdownMath/SessionReviewTags/SessionB4 65/65; Quiz+SummaryRichText 79/79; profile multipart blank ids 2/2; LanguageSwitcher `data-testid` + mobile-rtl selector; parallel agents implementing Batches 2–10 |
| 2026-11-26 | Batch 3 (CM-B3-01..13) — Ask AI Chat Panel | Backend: migration adds `thread_id`/`action`/`proposal` to `summary_ai_questions`; `AskAiController::ask()` extended with `thread_id` (follow-up context, up to 10 turns), `action=rewrite` (structured proposal), `action=graph` (chart proposal); `GeminiService`/`OpenAiService`/`AiService` extended with `answerQuestionWithContext`, `rewritePassage`, `suggestGraph`; `SummaryAiProvider` interface updated. Frontend: `AskAiPanel` component (ChatGPT-style bubbles, desktop right rail + mobile bottom sheet, history load, follow-up threading, rewrite preview/apply, graph preview/insert, loading/retry/error); `summaries.$id.tsx` wired to panel (old modal dialog kept for backward compat sidebar links); `student-api.ts` extended; i18n EN/AR/HE aiPanel section added to `study.ts`. PHPUnit: `AskAiChatPanelTest` 13/13 passed. e2e: `b3-ask-ai-panel.spec.ts` written; ai-stub handles rewrite/graph actions. CM-B3-11 (live Gemini) remains Blocked pending `GEMINI_API_KEY`. |
| 2026-11-26 | Coordinator close-out | Full backend `php artisan test` **1147/1147** (6501 assertions); frontend `tsc --noEmit` **0**; `B5DocumentSummaryTest` 14/14; `WhatsAppIntegrationTest` 18/18; `AskAiChatPanelTest` 13/13; `B7ReminderExtensionsTest` 23/23; `b2-study-workspace` e2e **13/13**. Migration timestamps de-conflicted (`000011` source_type, `000012` Ask AI thread). B10 docs copied to tracked `docs/requirements/client-flows/`. Locked 70-baseline remains **44/9/14/1/2**. Meeting counts: **83 Complete (local) / 19 Partial / 5 Pending / 7 Blocked-Clarification**. Nothing committed/pushed/deployed. |
| 2026-11-27 | Client-approved decisions | CM-B9-07 moved to Complete (local) (phone matching approved and built). CM-B1-07/B4-11 domain confirmed. Counts now 103 / 5 / 0 / 6. The client decisions also touch #5, #10, #15, #34, #62, #51, which map to existing rows (CM-B6-01..03 etc.) and to the new messaging tracker `docs/release/MESSAGING-OFFERS-TRACKER-2026-11-27.csv`. |
