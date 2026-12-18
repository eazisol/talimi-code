# Talimi — Specific Questions and Technical Points for the Client

**Date:** 30 November 2026
**Context:** Reply to your message describing the marketplace, commissions, internal chat and the proactive AI assistant. We reviewed it against the current platform (staging release `e3a071c`). Payments stay disabled and nothing below changes the approved weekly quota or the deactivation-only policy until you decide.

## A. What already exists today (code-verified, not all live-verified)

| Your concept | Current state |
|---|---|
| Providers publish slots, students book | Exists (slots, booking, double-booking protection). Live-tested on student side; provider side awaits an admin/provider test login. |
| Provider sets price in advance | Exists per provider/session. |
| Meeting links in chat | Chat exists; a dedicated "meeting link" message type to be confirmed. |
| Paid offers in chat | Booking offers and payment requests exist inside the conversation. They never charge anything while payments are off. |
| Provider can contact students | Allowed under the 27 Nov decision (provider-initiated messaging). |
| Commission | Currently one fixed **15 %** platform fee in the earnings view. |
| AI assistant | Exists with consent flags for personal context and well-being suggestions, planner, reminders, exams, goals. It refuses to diagnose. |

## B. What is NOT yet built (needs your confirmation before we start)

1. Two-way ratings and written reviews (provider rates student, student rates provider).
2. Private anonymous feedback to administrators, and complaint-based moderation (review, suspend, remove).
3. Configurable commission (percentage **or** fixed fee per transaction, admin-selectable).
4. Same-account Student/Provider mode switch.
5. Proactive assistant: workload analysis, break/stress suggestions, and recommending real marketplace providers with direct booking.
6. Voice secretary, dynamic permissions by role/state/staff type, Moodle and university e-mail.

## C. Questions

### Marketplace and ratings
1. Can a rating be given only after a session marked completed by both sides, or after payment?
2. Is the student's rating of the provider public? Is the provider's rating of the student visible to other providers, or only to administrators?
3. Review window (e.g. 14 days after the session) and may a review be edited or answered?
4. Anonymous feedback: anonymous to the other user only, or also to administrators? (Administrators normally need an internal reference to act.)
5. Suspension rules: how many complaints, what period, and must an administrator always decide manually?

### Commission and payments
6. Percentage or fixed fee first? Is the rate global, per category, or per provider? Is it added on top of the provider's price or deducted from it?
7. Who pays the card-processing fee: the student, the provider, or the platform?
8. Which payment provider and currency (ILS only?). Until you approve it we keep payments disabled; nothing is charged.
9. For a paid chat offer: one-time amount, per-message package, or time-based (e.g. 30 minutes)? Refund rules?
10. What counts as "free advice" before an offer: a message count, a time limit, or the provider's own choice?

### Chat
11. Should phone numbers, e-mails or links be blocked or masked to prevent off-platform payment, or only meeting links from a whitelist (Zoom, Meet, Teams)?
12. Can providers start a chat with any student, or only students who booked/asked them (privacy)?

### AI assistant
13. Which data may the assistant read: courses, exams, deadlines, study hours only, or also calendar and Drive? We will require per-category consent.
14. Stress/well-being suggestions: confirm they are general tips only, **no diagnosis**, and a recommendation of a psychologist only after the student agrees.
15. Recommendation inputs: ratings, languages, expertise, availability, gender preference. Is **gender** an allowed filter, and must providers declare it voluntarily?
16. Which provider categories may the assistant recommend (psychologists, tutors, others)? Do psychologists need verified credentials first?
17. May the assistant share anything with a provider (e.g. "exam anxiety")? Our default: **nothing** is shared unless the student writes it in the booking.
18. Notification channels and quiet hours for proactive reminders (in-app, e-mail, WhatsApp)? The scheduler must be enabled for this; approval is pending.
19. Voice secretary: languages (Hebrew, Arabic, English), and which external speech service is acceptable? It becomes an integration in Admin > Integrations.

### Accounts and permissions
20. Mode switch: one account can be both student and provider. May a provider book another provider as a student? Separate profile and ratings per mode?
21. Staff types and dynamic permissions: please confirm the list of staff types and which permissions each gets by default.
22. Student states (Free/Trial/Paid/Verified/Outstanding) and perks conflict with the earlier exclusion of student levels (#70). Do you want them now?

### Legal and privacy
23. The Terms/Privacy v1.1 text stays a **draft**; we will not publish it as approved. Who approves it and by when?
24. Retention periods and data-deletion rules conflict with the approved deactivation-only policy. Which wins for legal erasure requests?

## D. Proposed order (if you agree)
1. Two-way ratings + anonymous feedback + moderation queue.
2. Configurable commission model (calculation only, payments still off).
3. Assistant: provider recommendations from real data with consent, then proactive workload/break suggestions.
4. Mode switch and dynamic permissions.

We will not invent providers, prices or availability anywhere; the assistant will use only real marketplace data.
