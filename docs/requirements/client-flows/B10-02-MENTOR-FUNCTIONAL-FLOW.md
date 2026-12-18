# CM-B10-02 — Mentor / Provider Full Functional Flow
*Talimi platform · Client-facing reference · English · Meeting 2026-11-25*

---

## Overview

A mentor (also called "service provider") registers as a student first, then activates provider mode and undergoes admin verification before appearing in the marketplace.

---

## Step-by-step flow

### 1. Register & activate provider mode
1. Registers normally (same as student).
2. On the Profile page, sees the **Provider mode** card when eligible.
3. Toggles **Provider mode on** → dashboard flips to the mentor shell.
4. Can switch back to student mode from the top bar at any time.

---

### 2. Undergo admin verification
1. Uploads a certificate or credential (admin-defined).
2. Admin reviews in the **Verification queue**.
3. Receives an in-app notification: *"You are verified"* or *"Verification needs changes"*.
4. Once approved, the **provider plan activates** and the public profile becomes searchable.

---

### 3. Set up the public profile
From **Public profile** in the mentor sidebar:
- Full name, avatar, bio, field of expertise.
- **Services & pricing**: set a price for Chat (per question) and Zoom call (per 30 min).
- Languages spoken (used in student filters).

---

### 4. Set availability
From **Calendar** or the dashboard **Weekly availability** widget:
- Toggles days of the week when sessions are accepted.
- Specific time slots within those days.
- Google Calendar connected → busy times in Google are automatically blocked for students.

---

### 5. Receive and manage booking requests
1. Student sends a request → mentor sees it in the **Incoming requests** widget and in **Sessions**.
2. Clicks **Accept** or **Decline**. Student notified either way.
3. For confirmed sessions: shares a Zoom/Meet link via **Messages** chat.
4. Can view upcoming confirmed sessions in **Full schedule** and join from there.

---

### 6. Run the session and mark complete
1. Runs the session on the agreed external platform (Zoom, Meet, etc.).
2. Returns to Talimi and marks the session **Complete** (only after the session start time).
3. Student is prompted to leave a review; review appears on the public profile.

---

### 7. Message students
- Opens **Messages** to see all conversations.
- Can send/receive real-time chat (Reverb WebSocket; long-poll fallback).
- Unread count shown on the sidebar and dashboard widget.

---

### 8. Track earnings & reviews
- **Earnings dashboard**: sessions this month, monthly goal progress, total completed.
- **Reviews**: star rating average and individual student reviews.
- Payouts: configured by admin after payment integration (no real charges currently).

---

### 9. Use the community
- Posts discussions on the **Community** forum with a **Mentor badge** (visible to students).
- Replies to threads; students can see the mentor's expertise.

---

### 10. Manage account
- Same profile/settings flow as a student (password, notifications, Google accounts).
- Monthly goal widget on the dashboard (target session count).

---

## Status summary

| Area | Status |
|---|---|
| Provider mode activation | ✅ Local complete |
| Admin verification flow | ✅ Local complete; partial live |
| Public profile & pricing | ✅ Local complete; partial live |
| Availability / calendar | ✅ Local complete; Google sync pending credentials |
| Booking accept/decline | ✅ Local complete; full end-to-end live test pending |
| Session complete & review | ✅ Local complete |
| Messages (chat) | ✅ Local complete; Reverb pending server config |
| Earnings dashboard | ✅ Local complete; partial live |
| Community (mentor badge) | ✅ Local complete; API live-verified |
| Mentor profile/settings | ✅ Local complete; partial live |

---

*Last updated: 2026-11-26.*
