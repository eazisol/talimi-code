# CM-B10-01 — Student Full Functional Flow
*Talimi platform · Client-facing reference · English · Meeting 2026-11-25*

---

## Overview

A student follows a linear journey from sign-up through daily study. Each step below maps to a built, testable feature unless marked otherwise.

---

## Step-by-step flow

### 1. Register & verify identity
1. Student opens Talimi and clicks **Sign up**.
2. Enters name, email, password, selects college and major (onboarding wizard).
3. Optionally signs up with **Google** (single-click, same profile fields pre-filled).
4. Dashboard opens immediately after registration.
5. For the **verified-student discount**: uploads a proof of enrolment (PDF/image, up to 10 MB) → Admin reviews → status becomes *Verified*.

> **Dependency:** Exact onboarding field list awaiting client confirmation (CM-B6-08). Current fields: college, major, year of study.

---

### 2. Upload or record a lecture
1. From the sidebar, opens **Record** (tab: **Record**) or **Recordings** (tab: **Upload**).
2. Browser-records audio/video **or** drops a file (audio / video up to the size limit).
3. Large video files are converted to MP3 in the browser (no server round-trip for privacy).
4. Upload progress is shown; navigating away or logging out shows a warning.
5. Lecture appears in the **Recordings** list as *Processing* → switches to *Ready* when the AI finishes.

---

### 3. Read the AI summary
1. Clicks the lecture → opens the **Summary** page.
2. Sees a full AI-generated summary (HTML/Markdown, RTL-aware for Arabic/Hebrew).
3. Can **edit** the summary (rich text: headings, bold, italic, lists).
4. Can **highlight** passages in multiple colours and move them into folders.
5. Can **Ask AI** questions about any selected passage directly from the summary.
6. Can **download as PDF** (formatting preserved where DomPDF supports it).
7. Can **share** a public read-only link with anyone.

---

### 4. Use study tools
From the summary, or via **Study Tools** in the sidebar:

| Tool | What it does |
|---|---|
| **Flashcards** | Auto-generated deck from the summary; spaced-repetition review (SRS) |
| **Quiz** | AI-generated multiple-choice & open questions from the summary |
| **Glossary** | Manual + AI-generated term definitions linked to the lecture |

---

### 5. Organise content
- Creates **Courses** (e.g. *Biology 101*) and assigns summaries/books to them.
- Creates **Folders** to group highlight snippets by topic.
- Uploads **Reference books** (PDF/EPUB) linked to course.

---

### 6. Plan study
From **Planner**:
- Adds **Assignments** (title, due date, course link).
- Sets **Goals** (e.g. *Read 10 summaries this semester*) and tracks progress.
- Creates **Reminders** (title, type: exam/homework/personal, remind-at datetime).
- Reminder arrives as an **in-app notification** at the scheduled time.
- Can **snooze** (1 hour or tomorrow same time) or **dismiss** each reminder.

---

### 7. Book a session with a mentor
1. Opens **Providers** (mentor marketplace) and applies filters (subject, language, available only).
2. Opens a mentor's public profile → reads reviews, checks availability.
3. Picks a timeslot and submits a **booking request** (no payment taken at this stage).
4. Mentor accepts/declines → student receives an in-app notification.
5. Session joins via the meeting link the mentor shares in the **Messages** chat.

> **Note:** Payment processing is configured by an admin post-integration. No real charges are taken in the current environment.

---

### 8. Chat with the mentor
- Real-time messages via the **Messages** tab (long-poll fallback when WebSocket is unavailable).
- 20 messages/minute rate limit; 5,000 character limit per message.
- Mentor shares a Zoom/Meet link here for the session.

---

### 9. Leave a review
After the session is marked complete, the student is prompted to rate and review the mentor (1–5 stars + text).

---

### 10. Manage account
- **Profile page**: edit name, photo, bio, college, major, year.
- **Settings**: change password, notification preferences, weekly study goal.
- **Subscription**: view current plan, usage (uploads this month), link to plans page.
- **Export my data**: downloads a JSON file of all profile and study data.
- **Delete account**: suspends account (permanent delete policy pending client confirmation).
- **Google Calendar**: connect for two-way sync of sessions and planner events.
- **Google Drive**: connect to browse lecture files (import feature pending admin flag).

---

### 11. Use in multiple languages / on mobile
- Language switcher (top bar globe) selects English, Arabic, or Hebrew.
- Arabic and Hebrew switch the entire UI to right-to-left layout automatically.
- Summary text language is set per lecture (not auto-translated — user's own content is preserved).
- Native Android app (Capacitor) available; iOS pending device testing.

---

## Status summary

| Area | Status |
|---|---|
| Auth & registration | ✅ Local complete; partial live verification |
| Upload & recording | ✅ Local complete; 45s WAV → AI summary live-verified 24 Nov |
| Summary reading & editing | ✅ Local complete; Ask AI live-verified |
| Flashcards / Quiz / Glossary | ✅ Local complete; API live-verified |
| Courses, folders, books | ✅ Local complete; API live-verified |
| Planner (assignments, goals, reminders) | ✅ Local complete; reminder scheduler awaiting server config |
| Mentor marketplace & booking | ✅ Local complete; full booking live test pending payment integration |
| Chat (messages) | ✅ Local complete; real-time (Reverb) pending server config |
| Calendar sync (Google) | ⏳ Code ready; requires Google test account |
| Notifications | ✅ Local complete; partial live |
| Profile / settings | ✅ Local complete; partial live |
| RTL / multilingual | ✅ Local complete; native speaker review pending |
| WhatsApp Summaries | ⚠ Sample page only — backend Pending (client decision on scope) |

---

*Last updated: 2026-11-26. See `CLIENT_MEETING_2026-11-25.md` for full acceptance criteria and test evidence per requirement.*
