# Talimi — Provider feedback requirements

Baseline: 17 Dec 2026 | Source: mentor feedback (1).pdf (11 pages, reviewed 14 Dec) | 63 original IDs.

Each section preserves the client text, adds engineering acceptance, and records only reported status. Text is extracted from the PDF; use original page visuals for mixed-script strings, diagrams and tables. Suggested proposals remain suggestions. No item is live-verified by this file.

Status keys: `OPEN`, `REPORTED_LOCAL_CHANGE_UNVERIFIED`, `BLOCKED_DECISION` (only dependent part), `BLOCKED_EXTERNAL` (live portion only). Update status and evidence after each batch.

## Official terminology (source section 0)

| Concept | English | Hebrew | Arabic |
|---|---|---|---|
| Brand | Talimi | תלימי | تعليمي |
| Provider | Provider | ספק שירות | مقدّم الخدمة |
| Session | Session | מפגש | جلسة |
| Chat service | Chat question | שאלה בצ׳אט | سؤال عبر المحادثة |
| Video service | Video session · 30 min | מפגש וידאו · 30 דק׳ | جلسة فيديو · 30 دقيقة |

Use across UI, email, notifications and assistant. Deeper earnings logic is explicitly deferred; immediate E items remain in scope.

## PROVIDER-G-1 — Tabs display left-to-right in Hebrew and Arabic

**Status:** `REPORTED_LOCAL_CHANGE_UNVERIFIED`. DirectionProvider reported added.  

**Source:** PDF page region 1–2; Audit #1.

### Client requirement (source extract)

```text
Where: Sessions, Community, Reviews, Notifications.
 Now: The Radix Tabs root renders with dir="ltr" while the page is rtl , so the first tab
 sits on the left and everything inside the tabs is mirrored.
 Required: Wrap the app in Radix DirectionProvider with the direction of the active
 language (or pass dir to every Tabs, Select and DropdownMenu). In Hebrew and Arabic
 the first tab is on the right.
```

### Engineering acceptance (additional verification)

- [ ] Verify all named tabs and Radix controls across locales and breakpoints.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-G-2 — Switch knob sits outside the switch in RTL

**Status:** `REPORTED_LOCAL_CHANGE_UNVERIFIED`. Switch RTL fix reported.  

**Source:** PDF page region 2–2; Audit #2.

### Client requirement (source extract)

```text
Where: Settings (services, "Show my profile to students", email notifications) and every
switch.
Now: In Hebrew/Arabic the checked knob is drawn past the track (e.g. track 168–204 px,
knob 202–218 px).
Required: Mirror the knob movement in RTL (e.g. rtl:data-[state=checked]:-translate-
x-4 ). The knob always stays inside the track.
```

### Engineering acceptance (additional verification)

- [ ] Test checked and unchecked geometry in RTL/LTR across settings.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-G-3 — Language menu is left-aligned in Hebrew and Arabic

**Status:** `REPORTED_LOCAL_CHANGE_UNVERIFIED`. Shared direction fix may cover menu; verify independently.  

**Source:** PDF page region 2–2; Audit #3.

### Client requirement (source extract)

```text
Required: Items align right and the check mark sits on the correct side (G-1's provider
should fix it).
```

### Engineering acceptance (additional verification)

- [ ] Verify menu text/checkmark, keyboard navigation and locale persistence.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-G-4 — User-written text needs its own direction

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 2–2; Audit #4.

### Client requirement (source extract)

```text
Now: Punctuation jumps to the wrong side (a Hebrew post title shows as "?‫טיפים להכנה‬..."
in the English UI; "QA review..." shows with the period first in Hebrew). English message
previews in Hebrew/Arabic are cut from the beginning ("...:00 is confirmed").
Required: dir="auto" on every element that shows user content: post titles and bodies,
comments, review text, bio, session titles, message bubbles and previews, names.
```

### Engineering acceptance (additional verification)

- [ ] Test EN text in RTL and HE/AR text in EN across posts, names, reviews and message previews.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-G-5 — Use the agreed terms and brand name

**Status:** `REPORTED_LOCAL_CHANGE_UNVERIFIED`. Brand and service terminology partly fixed; full sweep pending.  

**Source:** PDF page region 2–2; Audit #5, #6.

### Client requirement (source extract)

```text
Required: Apply section 0 across all screens, notifications, emails and the assistant.
Known places with the wrong brand: Settings → gender section (‫ תעודי‬in Hebrew), student
pages (‫ ِتّلمي‬in Arabic). Known places with the wrong term: assistant ("Hi, mentor"),
Settings ("‫"תוכנית הספק‬, "‫)"خطة المقّدم‬, Notifications ("‫)"ملفك كمزّود‬.
```

### Engineering acceptance (additional verification)

- [ ] Sweep app, notification, email and assistant strings using official term table.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-G-6 — One date format per language

**Status:** `REPORTED_LOCAL_CHANGE_UNVERIFIED`. Date formatting reported fixed; full consistency pending.  

**Source:** PDF page region 2–2; Audit #9.

### Client requirement (source extract)

```text
Now: "Dec 7, 2026" on most pages, "2026-12-20" in Earnings, "13/11/2026" in the
Arabic Community feed.
Required: Format all dates with Intl.DateTimeFormat in the UI language, the same style
everywhere.
```

### Engineering acceptance (additional verification)

- [ ] Compare same date on all pages, respect timezone and DST.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-G-7 — Header search text doesn't fit providers

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 2–2; Audit #11.

### Client requirement (source extract)

```text
Now: Placeholder "Search summaries, courses, books…", but a provider's results are
sessions, community posts and providers.
Required: For providers use: EN "Search sessions, students, community…", HE "‫חיפוש‬
…‫ קהילה‬,‫ סטודנטים‬,‫"מפגשים‬, AR "…‫"ابحث في الجلسات والطالب والمجتمع‬.
```

### Engineering acceptance (additional verification)

- [ ] Provider-specific placeholder and authorized search results; no global student directory.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-G-8 — Count words must follow plural rules

**Status:** `REPORTED_LOCAL_CHANGE_UNVERIFIED`. Plural fixes reported; full sweep pending.  

**Source:** PDF page region 2–3; Audit #12, #24, #32.

### Client requirement (source extract)

```text
Required: Use the i18n library's plural forms (ICU / i18next) for every count, in all three
languages. Arabic needs the forms for 0, 1, 2, 3–10 and 11+. Known cases are listed
under the pages below.
```

### Engineering acceptance (additional verification)

- [ ] Verify counts 0,1,2,3,10,11,12 in each locale.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-A-1 — Show-password button on login

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 3–3; New #1.

### Client requirement (source extract)

```text
Required: An eye button in the password field that shows/hides the password, on login
 and sign-up.
```

### Engineering acceptance (additional verification)

- [ ] Login and signup eye toggles, accessible name, password not logged.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-A-2 — Switch between provider and student account

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 3–3; New #22.

### Client requirement (source extract)

```text
Required: If a provider has also created a student account with the same email and
 password, they can switch between the two with one button (e.g. in the profile menu),
 without logging out. Each account keeps its own data.
```

### Engineering acceptance (additional verification)

- [ ] Verify ownership of both roles, switch without logout, separate data, tokens, sessions, MFA/OAuth/reset and cross-role denial; no arbitrary role switch.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-D-1 — Grammar of the welcome line and counters

**Status:** `REPORTED_LOCAL_CHANGE_UNVERIFIED`. Plural fixes reported; exact dashboard cases not independently verified.  

**Source:** PDF page region 3–3; Audit #12.

### Client requirement (source extract)

```text
EN "0 chat awaiting a reply" → "0 chats awaiting a reply".
   HE "‫ צ'אט שממתין לתשובה‬0" → "‫ צ׳אטים שממתינים לתשובה‬0".
   AR "‫ لديهم جلسة قادمة‬1" → "‫"طالب واحد لديه جلسة قادمة‬.
   AR "‫ محادثة‬0‫ "و‬doesn't match "‫ جلسات‬0" → use plural forms (G-8).
```

### Engineering acceptance (additional verification)

- [ ] Test listed zero/one/many counter strings.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-D-2 — Rating banner: it rates the student

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 3–3; Audit #14.

### Client requirement (source extract)

```text
Now: "How was your meeting? Rate the meeting…" with a "Rate your student" button.
  EN     How was your session? Rate your student to help others and improve the platform.

  HE                            .‫איך היה המפגש? דרגו את הסטודנט כדי לעזור לאחרים ולשפר את הפלטפורמה‬

  AR                                         .‫كيف كانت جلستك؟ قّيم طالبك لمساعدة اآلخرين وتحسين المنصة‬
```

### Engineering acceptance (additional verification)

- [ ] Banner and action clearly rate student in all locales; eligibility unchanged.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-D-3 — Translation fixes

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 3–3; Audit #15.

### Client requirement (source extract)

```text
Text                        Hebrew                                 Arabic

  Live 1-on-1 · per 30 min       ‫ דקות‬30 ‫מפגש אישי בשידור חי · לכל‬     ‫ دقيقة‬30 ‫جلسة فردية مباشرة · لكل‬

  Open inbox                                  ‫פתיחת תיבת ההודעות‬                     ‫فتح صندوق الرسائل‬
```

### Engineering acceptance (additional verification)

- [ ] Check two specified phrases in HE/AR and EN.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-D-4 — "Unread messages" card doesn't update by itself

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 3–4; New #21.

### Client requirement (source extract)

```text
Required: The card at the bottom right updates live when a message arrives or is read,
 like the notifications bell.
```

### Engineering acceptance (additional verification)

- [ ] Two-user send/read updates dashboard count without reload; reconnect reconciliation.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-D-5 — Who counts as an "Active student"

**Status:** `REPORTED_LOCAL_CHANGE_UNVERIFIED`. Active-student definition reported corrected.  

**Source:** PDF page region 4–4; Audit #44.

### Client requirement (source extract)

```text
Now: "8 Active students" includes students whose sessions were all cancelled or
 declined.
 Required: Count only students with at least one approved (confirmed) session, video or
 chat. Cancelled, declined and pending-only bookings don't count.
```

### Engineering acceptance (additional verification)

- [ ] Fixtures for confirmed, completed, pending, cancelled, declined, chat/video; count distinct eligible students only.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-S-1 — Action buttons squeeze the student's name

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 4–4; Audit #16.

### Client requirement (source extract)

```text
Now: When a row has its buttons on the same line (Join, Share link in chat, Mark
 complete, Cancel session), the name and title shrink to "Q…". In Arabic the Nov 26 row
 also shows "st Student…".
 Required: Put the buttons on a second line, as other rows already do. Name and title
 stay readable.
```

### Engineering acceptance (additional verification)

- [ ] Full name/title plus action row at all widths, including RTL.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-S-2 — Hebrew wording

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 4–4; Audit #18.

### Client requirement (source extract)

```text
Status "‫( "קרוב‬upcoming) → "‫"מתוכנן‬.
   Use one spelling of chat: "‫( "צ׳אט‬today both "‫ "צ'אט‬and "‫ "צ׳אט‬appear).
```

### Engineering acceptance (additional verification)

- [ ] Correct Hebrew labels consistently on lists and details.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-S-3 — "Private feedback" goes to Talimi admins only

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 4–4; Audit #19.

### Client requirement (source extract)

```text
Now: The label doesn't say who reads it; in Arabic it reads "‫( "مالحظات خاصة‬private
 notes).
 Required: This feedback is seen only by the system admin. Suggested label and hint:

  EN     Private feedback to Talimi — only Talimi admins can see this.

  HE                                               .‫משוב פרטי לצוות תלימי — רק צוות תלימי רואה את זה‬

  AR                                              .‫مالحظات خاصة لفريق تعليمي — ال يراها إال فريق تعليمي‬
```

### Engineering acceptance (additional verification)

- [ ] Private feedback visible only to authorized admin; negative API tests for student/provider.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-S-4 — Paid chat sessions listed here, with filters and sorting

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 4–4; New #19.

### Client requirement (source extract)

```text
Required: Paid message (chat) sessions are saved and appear in Sessions next to video
 sessions. Add filters (type: chat/video, status, student, date range) and sorting (date,
 price, status).
```

### Engineering acceptance (additional verification)

- [ ] Both paid chat/video history, filters and sorting, scope to provider; price/status correct.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-S-5 — Rate the student in a pop-up after a session

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 4–5; New #20.

### Client requirement (source extract)

```text
Required: When a session is marked complete, a pop-up window opens for the provider
 to rate the student and leave feedback. It can be dismissed and done later from the
 session row.
```

### Engineering acceptance (additional verification)

- [ ] Complete once; popup, dismiss and later rate, duplicate rating rejected.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-ST-1 — Move "My Students" into Community

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 5–5; New #18.

### Client requirement (source extract)

```text
Required: For providers, Community has the tabs Forum · Providers · My Students.
 Remove "My Students" from the sidebar.
```

### Engineering acceptance (additional verification)

- [ ] Community has three provider tabs; sidebar removed; authorized My Students remains relationship-scoped.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-ST-2 — "Last" shows future dates

**Status:** `REPORTED_LOCAL_CHANGE_UNVERIFIED`. Last/next dates reported corrected.  

**Source:** PDF page region 5–5; Audit #20.

### Client requirement (source extract)

```text
Now: "Last: Dec 15, 2026" / "Dec 16, 2026" (future sessions that were cancelled) on 14
 Dec.
 Required: "Last" is the most recent session that already took place; "Next" is the next
 confirmed one.
```

### Engineering acceptance (additional verification)

- [ ] Last excludes future/cancelled; Next only future confirmed; timezone boundary.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-ST-3 — Let students and providers choose to show their email

**Status:** `REPORTED_LOCAL_CHANGE_UNVERIFIED`. show_email migration and opt-in UI reported; verify every API serializer and both roles.  

**Source:** PDF page region 5–5; Audit #21.

### Client requirement (source extract)

```text
Now: Every student card shows the student's email to the provider.
 Required: A "Show my email" setting in both the student's and the provider's settings.
 The email appears only when its owner turned it on. Suggested: off by default.
```

### Engineering acceptance (additional verification)

- [ ] Default hidden, both roles can opt in/out; every API/card respects flag; privileged operational access governed separately.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-M-1 — Untranslated labels

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 5–5; Audit #22.

### Client requirement (source extract)

```text
Text now         Where                             English          Hebrew         Arabic

  Payment          Conversation list preview         Payment                ‫בקשת‬     ‫طلب دفع‬
  request                                            request                ‫תשלום‬

  student          Under the name in the chat        Student             ‫ית‬/‫סטודנט‬      ‫طالب‬
                   header
```

### Engineering acceptance (additional verification)

- [ ] Both labels translated in previews and header; user content remains unmodified.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-M-2 — Unread-message count in the sidebar

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 5–5; New #14.

### Client requirement (source extract)

```text
Required: A badge with the number of unread messages on the Messages item (sidebar
 and mobile bottom bar), updating live like the notifications count.
```

### Engineering acceptance (additional verification)

- [ ] Sidebar and mobile unread counts update on send/read/reconnect.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-M-3 — Booking: choosing the time after an offer is approved

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 5–6; New #16.

### Client requirement (source extract)

```text
After the student approves the provider's offer, the student sees the provider's free
   slots and picks a time.
   The provider can instead set a specific time for the student.
   For chat (message) sessions there is also a "Start now" option, not only a scheduled
   slot.
```

### Engineering acceptance (additional verification)

- [ ] Accepted offer → choose slot or provider assigns; chat Start now; payment/availability guards and concurrent booking.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-M-4 — Paid chat runs in its own conversation

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 6–6; New #17.

### Client requirement (source extract)

```text
Required: When a paid chat offer is accepted, a separate chat thread opens for it, linked
 to the offer. It closes when the provider or the student ends it, or when the offer's limit is
 reached. The closed thread stays readable and appears in Sessions (S-4).
```

### Engineering acceptance (additional verification)

- [ ] Separate paid conversation per offer, idempotent creation, end by either party or approved limit, read-only after closure, session record and authorization.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-C-1 — "3rd Year" is not translated

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 6–6; Audit #23.

### Client requirement (source extract)

```text
Required: Use the existing year-of-study translation (e.g. HE "‫"שנה ג׳‬, AR "3 ‫)"السنة‬.
```

### Engineering acceptance (additional verification)

- [ ] Localized academic year in community.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-C-2 — Arabic count of discussions

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 6–6; Audit #24.

### Client requirement (source extract)

```text
"‫ نقاًش ا‬3 ‫ من أصل‬3 ‫ نقاشات" → "عرض‬3 ‫ من أصل‬3 ‫( "عرض‬plural forms, G-8).
```

### Engineering acceptance (additional verification)

- [ ] Correct Arabic discussion counts at 0/1/2/3/11.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-C-3 — Saved posts don't appear anywhere

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 6–6; New #13.

### Client requirement (source extract)

```text
Now: The save button on a post doesn't work for providers, and there's no place to see
 saved posts.
 Required: Saving works, and a "Saved" filter in the Forum lists the user's saved posts
 (newest saved first), where they can also be unsaved.
```

### Engineering acceptance (additional verification)

- [ ] Save/unsave and newest-saved order across both roles; persistence.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-C-4 — Reported posts and comments must reach the admin

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 6–6; New #15.

### Client requirement (source extract)

```text
Required: A "Reports" page in the admin panel listing every reported post and comment
 with the reporter, reason, date and a link, and actions: dismiss, hide/delete, warn the
 author.
```

### Engineering acceptance (additional verification)

- [ ] Report post/comment → admin queue; authorize dismiss/hide/delete/warn, audit and user notification; protect anonymous identity.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-N-1 — Google notification is only in English

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 6–6; Audit #25.

### Client requirement (source extract)

```text
Now: "Google account disconnected — Talimi lost access…" shows in English in Hebrew
 and Arabic.
 Required: Build notification titles and texts from translation keys when displayed, in the
 user's language.
```

### Engineering acceptance (additional verification)

- [ ] Existing and new Google notification display in active language; correct role link.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-N-2 — Remove the "Live" button

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 6–7; New #12.

### Client requirement (source extract)

```text
Required: Remove the "Live" indicator from the Notifications page; it isn't clear to users.
```

### Engineering acceptance (additional verification)

- [ ] No Live indicator; notification updates still function.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-N-3 — Push notifications don't arrive

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 7–7; New #8.

### Client requirement (source extract)

```text
Now: With "Push notifications" turned on in Settings, no notifications are received.
 Required: Fix delivery (permission request, service worker, subscription saved on the
 server). Add a one-line explanation under the setting: alerts on your device even when
 Talimi is closed.
```

### Engineering acceptance (additional verification)

- [ ] Permission granted/denied, service worker lifecycle, subscription persistence, opt-out, device delivery with app closed; real browser evidence.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-R-1 — No second report after the admin re-publishes a review

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 7–7; New #11.

### Client requirement (source extract)

```text
Required: When the provider reports (flags) a review and the admin re-publishes it, the
 provider can't report that same review again. The Report button is replaced by a note
 such as "Reviewed by Talimi".

10. Earnings

 Earnings will be discussed in full detail later (deeper logic). The items below are the
 immediate fixes. · New #10
```

### Engineering acceptance (additional verification)

- [ ] Report once, admin republish, UI and API block another report; note shown.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-E-1 — Monthly earnings chart is empty

**Status:** `REPORTED_LOCAL_CHANGE_UNVERIFIED`. Chart bars reported fixed.  

**Source:** PDF page region 7–7; Audit #28.

### Client requirement (source extract)

```text
Now: No bars, although there are amounts in November and December.
 Required: The chart shows the month totals, with a value axis.
```

### Engineering acceptance (additional verification)

- [ ] Chart month totals equal authoritative source; value axis and zero month display.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-E-2 — Ledger contradicts the totals

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 7–7; Audit #29.

### Client requirement (source extract)

```text
Now: "My earnings ledger: No ledger entries yet" while the cards show $19.00 and
 $9.50.
 Required: The ledger lists the entries behind the totals, or the totals come from the
 ledger.
```

### Engineering acceptance (additional verification)

- [ ] Reconcile ledger and totals from same authoritative events; no fabricated entries; currency and mode isolation.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-E-3 — Service column not translated

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 7–7; Audit #30.

### Client requirement (source extract)

```text
"Zoom call · Session" shows in English in Hebrew and Arabic → use the agreed video-
 session name (section 0).
```

### Engineering acceptance (additional verification)

- [ ] Video service column uses official labels across locales.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-E-4 — Hebrew wording

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 7–8; Audit #31.

### Client requirement (source extract)

```text
"‫"תשלומים אמיתיים מושבתים כרגע" → "תשלומים אמיתיים כבויים‬.
```

### Engineering acceptance (additional verification)

- [ ] Check exact Hebrew wording; disabled state remains truthful.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-P-1 — Review count grammar

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 8–8; Audit #32.

### Client requirement (source extract)

```text
Count         English                   Hebrew                         Arabic

  0             No reviews yet                       ‫אין עדיין ביקורות‬            ‫ال توجد تقييمات بعد‬

  1             1 review                                 ‫ביקורת אחת‬                       ‫تقييم واحد‬

  2             2 reviews                                  ‫ ביקורות‬2                         ‫تقييمان‬

  3–10          5 reviews                                  ‫ ביקורות‬5                       ‫ تقييمات‬5

  11+           12 reviews                                ‫ ביקורות‬12                       ‫ تقييًما‬12

 Today the profile shows "1 reviews", "‫ ביקורות‬1", "‫ تقييًما‬1" (the dashboard is already
 correct).
```

### Engineering acceptance (additional verification)

- [ ] Review count grammar matches table for each count.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-P-2 — "View in marketplace" doesn't work for the provider

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 8–8; Audit #33.

### Client requirement (source extract)

```text
Now: It links to /mentors , which sends the provider back to the dashboard.
 Required: Open the provider's own card as students see it in the providers list. Label:
 EN "View in providers list", HE "‫"צפייה ברשימת ספקי השירות‬, AR "‫"عرض في قائمة مقّدمي الخدمة‬.
```

### Engineering acceptance (additional verification)

- [ ] Provider preview opens own marketplace card with student-visible data; no unauthorized role route.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-P-3 — Profile photo and cover photo

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 8–8; New #3.

### Client requirement (source extract)

```text
Required: Upload, crop, replace and remove a profile photo and a cover photo. Both
 show on the public profile and the provider card.
```

### Engineering acceptance (additional verification)

- [ ] Upload/crop/replace/remove both images, validate size/type, privacy, and display on public card/profile.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-SE-1 — Time zone shown as "Asia/Jerusalem"

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 8–8; Audit #37.

### Client requirement (source extract)

```text
Required: Show a readable name: EN "Jerusalem (GMT+2)", HE ")GMT+2( ‫"ירושלים‬, AR
 ")GMT+2( ‫"القدس‬. Keep the IANA value underneath.
```

### Engineering acceptance (additional verification)

- [ ] Localized timezone name; actual offset reflects selected date/DST, preserve IANA ID.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-SE-2 — "Can't find your subject?" requests don't reach the admin

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 8–8; New #2.

### Client requirement (source extract)

```text
Now: The request is saved as "Pending" on the provider's side, but the admin doesn't
 receive it.
 Required: The request appears in the admin panel (with a notification) for
 approve/decline, and the provider is notified of the result.
```

### Engineering acceptance (additional verification)

- [ ] Request appears to Admin, approve/decline sends notification and updates provider status.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-SE-3 — Days off: a range or several days at once

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 8–9; New #9.

### Client requirement (source extract)

```text
Required: Block a date range (from–to) or pick several dates in one go, not only one day
 at a time.
```

### Engineering acceptance (additional verification)

- [ ] Save date range and multiple days, persist and block booking correctly.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-SE-4 — Several certificate files

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 9–9; New #6.

### Client requirement (source extract)

```text
Required: Upload more than one file (PDF, JPG, PNG), list them, and remove or replace
 each one.
```

### Engineering acceptance (additional verification)

- [ ] Upload multiple allowed files; per-file validate/list/remove/replace; owner only.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-SE-5 — The provider can open their own uploaded files

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 9–9; New #5.

### Client requirement (source extract)

```text
Required: Each uploaded certificate can be opened/downloaded by the provider who
 uploaded it.
```

### Engineering acceptance (additional verification)

- [ ] Own certificate view/download works; other provider cannot access.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-SE-6 — Admin keeps every uploaded file

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 9–9; New #4.

### Client requirement (source extract)

```text
Required: In the admin panel, the provider's profile shows all certificates and files they
 ever uploaded, with upload date and status.
```

### Engineering acceptance (additional verification)

- [ ] Authorized admin sees complete historical file/version/date/status; private access and retention controls.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-SE-7 — Approval per field of work

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 9–9; New #7.

### Client requirement (source extract)

```text
When uploading a certificate, the provider links it to a field of work (subject).
   An approved provider can add new fields by uploading new certificates. Only the new
   field needs approval; already approved fields stay approved.
   In the admin panel, approval is per field (approved / needs changes / declined for each
   field), not only one overall "approved / not approved".
   Students see the provider only under the fields that are approved.
```

### Engineering acceptance (additional verification)

- [ ] Per-field certificate approval; approved old fields unaffected by new pending/declined field; marketplace only approved fields.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-AS-1 — Greet the user by name

**Status:** `REPORTED_LOCAL_CHANGE_UNVERIFIED`. Greeting by name reported fixed.  

**Source:** PDF page region 9–9; Audit #39.

### Client requirement (source extract)

```text
Now: "Hi, mentor" / "‫ מנטור‬,‫"היי‬.
 Required: "Hi, Client Test Provider" (first name if available), in all languages.
```

### Engineering acceptance (additional verification)

- [ ] Actual name in greeting for all locales, safe fallback and escaped user content.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-AS-2 — Report form in Hebrew and Arabic

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 9–9; Audit #40.

### Client requirement (source extract)

```text
Now: The file input shows the browser's English "Choose File / No file chosen"; the page
 path shows reversed ("mentor/settings/").
 Required: A styled, translated file button; the path field has dir="ltr" .
```

### Engineering acceptance (additional verification)

- [ ] Translated file control and LTR path; upload remains functional.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-X-1 — A past session still shows as upcoming

**Status:** `REPORTED_LOCAL_CHANGE_UNVERIFIED`. Awaiting completion and hidden Join reported across three pages; verify API/clock boundary.  

**Source:** PDF page region 9–10; Audit #41.

### Client requirement (source extract)

```text
Now: The Dec 7 session is over, but it is "Confirmed" with a Join button on the
 Dashboard, "upcoming" in Sessions and "Scheduled" in Earnings.
 Required: After the end time, the status changes automatically (e.g. "Awaiting
 completion") on all three pages, and Join disappears.
```

### Engineering acceptance (additional verification)

- [ ] Freeze clock before/after end; status consistent across three pages, Join refused server-side after end as applicable.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-X-2 — "This month" earnings include sessions that haven't happened

**Status:** `REPORTED_LOCAL_CHANGE_UNVERIFIED`. Completed-only MTD reported fixed; verify ledger/timezone.  

**Source:** PDF page region 10–10; Audit #42.

### Client requirement (source extract)

```text
Now: Dashboard "Earnings (MTD) $19.00" and Earnings "This month $19.00" include the
 Dec 20 session (future) and the Dec 7 session (not completed).
 Required: Month-to-date counts completed sessions only; future ones belong in
 "Expected".
```

### Engineering acceptance (additional verification)

- [ ] Completed-only MTD and future Expected, date boundary, refunds and TEST/LIVE isolated; compare with ledger.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-X-3 — Gross on one page, net on another

**Status:** `REPORTED_LOCAL_CHANGE_UNVERIFIED`. Net figures reported fixed; verify labels and ledger.  

**Source:** PDF page region 10–10; Audit #43.

### Client requirement (source extract)

```text
Now: My Students shows "Earned $10" for Client Test Student; Earnings shows the same
 session as $9.50 net.
 Required: Use the same amount on both pages and say which it is (net after fee).
```

### Engineering acceptance (additional verification)

- [ ] Net after snapshotted fees is identical across My Students and Earnings; label and currency correct.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-X-4 — Notification points to a page providers don't have

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 10–10; Audit #45.

### Client requirement (source extract)

```text
Now: "Reconnect from your calendar or Drive page" — providers have no Drive page;
 the calendar connection is in Sessions.
 Required: For providers, link straight to Sessions → Connect Google Calendar.
```

### Engineering acceptance (additional verification)

- [ ] Provider notification opens Sessions calendar connection; student route stays appropriate.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-X-5 — The same service has a different name on every page

**Status:** `REPORTED_LOCAL_CHANGE_UNVERIFIED`. Terms partly reported unified; full cross-channel sweep pending.  

**Source:** PDF page region 10–10; Audit #46.

### Client requirement (source extract)

```text
Page                  Chat                                 Video

  Dashboard             Chat                                 Zoom call

  Public profile        Chat question                        Zoom call / 30 min

  Settings              Short written questions              Live 1-on-1 video

  Sessions              —                                    Mentoring session

  Earnings              —                                    Zoom call · Session

 Required: Use the two names from section 0 on every page, notification and email. The
 short description under each name (e.g. "Short written questions") may stay as a
 description, but not as the name.
```

### Engineering acceptance (additional verification)

- [ ] Official service names everywhere, descriptions separate.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-X-6 — Availability missing from the public profile

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 10–10; Audit #47.

### Client requirement (source extract)

```text
Now: The profile says "This is how students see your profile", but it doesn't show the
 weekly availability set in Settings and shown on the Dashboard.
 Required: Show the available days and hours (and blocked days) on the public profile,
 from the same data as Settings.
```

### Engineering acceptance (additional verification)

- [ ] Same weekly hours/time off/timezone as Settings, reflects updates and booking rules.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-MB-1 — Names cut to 3–4 letters in session cards

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 10–11; Audit #48.

### Client requirement (source extract)

```text
On phones (390 px) names and titles show as "Clien…", "…ent" in all languages. Put the
 name on its own line in the card.
```

### Engineering acceptance (additional verification)

- [ ] 390px full name/title readable in each locale.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-MB-2 — Floating assistant button covers content

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 11–11; Audit #49.

### Client requirement (source extract)

```text
It covers the stats cards and text. Keep it above the bottom bar in a spot with no content,
or hide it while scrolling.
```

### Engineering acceptance (additional verification)

- [ ] Assistant never covers stats, text or bottom bar; still reachable.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-MB-3 — Bottom bar

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 11–11; Audit #50.

### Client requirement (source extract)

```text
"Home" is highlighted on pages that aren't in the bar (Settings, Students); nothing
  should be highlighted there.
  In Arabic "‫ "الملف الشخصي‬is cut at the screen edge.
```

### Engineering acceptance (additional verification)

- [ ] No false Home active state, Arabic label fits.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-MB-4 — "View public profile" becomes a lone eye icon

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 11–11; Audit #51.

### Client requirement (source extract)

```text
On phones it shows as an icon without text in its own row. Show a labelled button or
move it into the menu.
```

### Engineering acceptance (additional verification)

- [ ] Labelled accessible profile action fits mobile.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-MB-5 — Tablet header is too crowded

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 11–11; Audit #52.

### Client requirement (source extract)

```text
At 768 px the page title ("...‫ )"لوحة مقّدم ال‬and the search placeholder are cut.
```

### Engineering acceptance (additional verification)

- [ ] 768px title and search usable without clipping.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.

## PROVIDER-MB-6 — Mobile menu close button read as "Close" in English

**Status:** `OPEN`. No completion evidence in latest report.  

**Source:** PDF page region 11–11; Audit #53.

### Client requirement (source extract)

```text
Translate its aria-label in Hebrew and Arabic.
```

### Engineering acceptance (additional verification)

- [ ] Screen reader accessible close label translated in HE/AR.

- [ ] Inspect existing UI/API/data and relevant authorization; implement root cause; verify client criteria and affected regressions.

- [ ] Record file/test/evidence references, migration if applicable, local QA and actual staging verdict separately.

**Evidence / remaining blocker:** Not recorded in this pack; update from execution.
