# CM-B10-03 — Admin Approval and Management Flow
*Talimi platform · Client-facing reference · English · Meeting 2026-11-25*

---

## Overview

Admins access the platform via the same login, then see a separate **Admin dashboard** with management tools. Admin accounts are created by invitation only.

---

## Admin areas

### 1. Dashboard (Overview)
- Summary cards: total users, active mentors, revenue (month), sessions, pending items.
- User growth chart (last 6 months).
- Quick access to mentor verification queue and system health.

---

### 2. User management (People → Users)
- Full paginated list of all registered users.
- Filter by role (student / mentor / admin), plan, status.
- **Impersonate** any user for support (read-only context; no destructive actions while impersonating).
- **Suspend** or **reinstate** an account.
- View subscription plan, verification status, join date.

---

### 3. Mentor verification queue (People → Mentor verification)
Step-by-step for each pending mentor:
1. Opens the **Mentor verification** page (badge shows pending count).
2. Reviews the uploaded certificate/credential document.
3. Clicks **Approve** → mentor receives *"You are verified"* notification; profile becomes searchable.
4. Clicks **Request changes** (with reason) → mentor receives *"Verification needs changes"* notification.
5. Can **Reject** with reason; mentor receives *"Verification needs changes"* notification.

> All actions are logged (audit trail stored server-side).

---

### 4. Admin management (People → Admins)
- Lists all admin accounts.
- **Invite admin**: sends an email invitation link.
- Can revoke admin access.

---

### 5. Content moderation (Content → Community reports)
- Lists flagged discussions and replies from students/mentors.
- For each report: view the flagged content → **Approve** (keep) or **Remove**.
- Removal generates a user notification (*"Your discussion/reply was removed"*).
- Repeat offenders: can suspend the account from here.
- **Hide** action: hides content from public view without permanent deletion.

---

### 6. Summary management (Content → Summaries)
- Lists all AI summaries across the platform.
- Can view, search, and delete summaries (e.g. for content policy violations).
- Filtering by course, user, date.

---

### 7. Feedback inbox (Content → Feedbacks)
- Collects "Report a problem" submissions from the in-app assistant.
- Lists feedback with screenshots where attached.
- Mark as reviewed; no reply mechanism in-app (team follows up externally).

---

### 8. Orders & billing (Business → Orders)
- Lists checkout orders/plan activations.
- Confirms/reverses phase-one checkout records.
- **Note:** Real payment gateway integration is configured separately. No real charges in the current environment.

---

### 9. Platform overview (Business → Overview)
- Aggregated KPIs: session volume, earnings (MTD), platform health indicators.
- System health widget: operational / degraded status.
- Storage usage: recordings and summaries.

---

### 10. College & major catalogues
- **Colleges**: CRUD list of institutions (used in student onboarding dropdown).
- **Majors**: CRUD list of academic majors (used in student onboarding dropdown).
- Changes take effect immediately in registration flow.

---

### 11. Blog
- Simple CMS for the marketing blog.
- Create, edit, publish, unpublish posts.
- Posts appear on the public `/blog` page.

---

## Key admin-only controls summary

| Control | Location | Effect |
|---|---|---|
| Approve / reject mentor | People → Verification | Mentor becomes public / notified |
| Invite admin | People → Admins | Email invite sent |
| Suspend user | People → Users | User loses access immediately |
| Remove community content | Content → Reports | Removes post, notifies user |
| Export any user's data | Via impersonation + user settings | JSON download |
| Manage college/major lists | Colleges / Majors | Affects onboarding forms |
| Toggle feature flags | Server `.env` (admin configures per deployment) | Enables/disables specific features |

---

## Pending admin items (require client decision or external config)

| Item | Blocker |
|---|---|
| Enable Reverb (real-time chat) | Server-side clearance from infrastructure owner |
| Enable background scheduler (reminder delivery) | Same — owner approval |
| Enable Drive import feature flag | Client decision |
| Enable wellbeing tips feature flag | Privacy sign-off + client decision |
| Payment gateway | Sandbox credentials from client |
| Google test account for Calendar/Drive | Client provides |

---

*Last updated: 2026-11-26.*
