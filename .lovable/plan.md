# Student Home Dashboard Upgrade

## Goal

Turn the student home into a warm, youthful bento dashboard that makes the next activity, grant installments, deadlines, recent forms, and announcements immediately visible and easy to act on.

## Frontend

- Recompose the student dashboard around the selected **Modern Arabic Dashboard** structure while preserving Talimi’s header, sidebar, authentication, and mobile navigation.
- Keep the selected warm palette (coral, pink, amber, soft cream) and use **Urbanist** headings with **Epilogue** body text across the dashboard.
- Add an accessible shortcut strip with stronger icons, keyboard focus, touch feedback, and clear destinations.
- Add these responsive dashboard areas:
  - upcoming activities in a compact calendar-style list;
  - grant installment tracker showing received/total installments, status, next deadline, and an urgent reminder;
  - recent student forms with status labels;
  - recent all-student announcements;
  - compact weekly study progress and recent summaries.
- Use skeleton, empty, error, and unavailable states so missing grant or form data never produces invented content.
- Add complete English, Arabic, and Hebrew text, including correct RTL behavior.

## Backend

- Extend the authenticated student dashboard response with owner-scoped dashboard sections for activities, grant installments, recent forms, and announcements.
- Add persisted grant/installment records that support different grant schedules, received/pending states, due dates, amounts, and deadline reminders.
- Add student form/submission records with form title, status, submitted date, and destination link.
- Reuse the current notification system for announcements, adding an audience marker for announcements sent to all students where necessary.
- Merge booked sessions and student calendar events into the upcoming-activities response using Asia/Jerusalem timestamps.
- Keep responses under `/api/v1`, validate access server-side, and return empty arrays or `null` when a student has no applicable records.

## Verification

- Add focused backend tests for student-only visibility, installment counts/deadlines, recent form ordering, announcement audience, and activity timezone handling.
- Verify desktop and mobile layouts, Arabic/English/Hebrew direction, keyboard focus, text wrapping, and interactions.
- Confirm the existing dashboard data and links remain functional.

## Technical details

- Extend the existing dashboard DTO/API helper rather than introducing parallel client fetch patterns.
- Use semantic design tokens in the global stylesheet; no hardcoded colors in page components.
- Preserve current Laravel authentication and existing notification/calendar models where reusable.
