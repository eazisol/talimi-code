# CM-B10-05 — Remaining Client Dependencies
*Talimi platform · Client-facing reference · English · Meeting 2026-11-25*

---

## Purpose

This document lists everything that **cannot be completed from the repository alone** and requires the client to provide information, credentials, or a decision before work can proceed or be fully verified.

---

## 1. Information / decisions needed

| # | Item | Needed for | Priority |
|---|---|---|---|
| D-01 | Exact student onboarding field list | CM-B6-08 — Map fields correctly in registration | High |
| D-02 | Exact mentor/provider onboarding field list | CM-B6-09 | High |
| D-03 | Production frontend domain (talimi.co? www.talimi.co?) | CM-B1-07 — PDF footer / share link | Medium |
| D-04 | "Delete account" behaviour: immediate permanent delete vs soft-suspend + scheduled purge | Profile settings | Medium |
| D-05 | Monthly upload cap (120 min flag is currently OFF) | Subscription enforcement | Medium |
| D-06 | Dashboard / G5 progress spec: exactly what KPIs should appear | CM-B7-11, B7-12 | Medium |
| D-07 | Collapsible sidebar design spec (Noah-like) — exact collapse behaviour required | CM-B6-05 | Low |

---

## 2. External credentials needed

| # | Credential | Needed for | Blocks |
|---|---|---|---|
| C-01 | **Green API** instance + authorized test group | Batch 9 (WhatsApp integration) | CM-B9-02 onwards |
| C-02 | **Google test account** (Calendar + Drive consent) | CM-B7-09, #4, #40, #41 | Calendar sync live verification |
| C-03 | **SMTP test mailbox** (real send) | CM-B1-09 — password reset email | Mail live test |
| C-04 | **Payment sandbox credentials** | CM-B6-02/03 — real checkout test | Checkout live test |
| C-05 | **GEMINI_API_KEY** (for non-staging environments) | Batches 3, 5, 9 AI features | AI features beyond current staging key |

---

## 3. Server / infrastructure approvals needed

| # | Item | Needed for | Owner |
|---|---|---|---|
| I-01 | **Reverb (WebSocket) server config** | Real-time chat CM-B3, messages | Infrastructure owner |
| I-02 | **Background scheduler clearance** | Reminder delivery CM-B7-04, B1-04 | Infrastructure owner |
| I-03 | **Production deploy approval** | Any live verification beyond current staging | Infrastructure owner |

---

## 4. Client review / sign-off

| # | Item | Required from | Notes |
|---|---|---|---|
| R-01 | **Native Arabic speaker review** of all AR translations | Client-side reviewer | All `multilingual-b8.ts`, `assistant-g5.ts`, `account.ts`, `study.ts` AR sections marked "NATIVE REVIEW PENDING" |
| R-02 | **Native Hebrew speaker review** of all HE translations | Client-side reviewer | Same files |
| R-03 | **Terms of Service / Privacy Policy** legal wording | Client legal team | Current placeholder text requires sign-off |
| R-04 | **Contact form backend** | Client: email/CRM target | Current public contact form has no backend |

---

## 5. Clarification Pending items (do not implement until confirmed)

| Item | Current understanding | Action required |
|---|---|---|
| **Contact Sync** | Not defined in the 70-feature tracker as a named feature | Client to confirm: is this a Talimi feature, a Green API feature, or something else? Do not add scope until clarified. |
| **Proposal Missing** | May mean a missing client proposal/scope document rather than a product feature gap | Client to clarify: is a formal scope proposal expected from the team, or is this referring to a missing feature specification? |

---

## 6. Out of scope (confirmed — do not implement in Talimi)

The following items belong to a **separate project** and must not be built here:

- Noah/CPA invoices
- E-signatures
- Audit modules
- Screen mirroring

---

## Summary count

| Category | Count |
|---|---|
| Decisions / information needed | 7 |
| External credentials | 5 |
| Infrastructure approvals | 3 |
| Client review / sign-off | 4 |
| Clarification Pending | 2 |
| **Total blocking items** | **21** |

---

*Last updated: 2026-11-26. Update this document as dependencies are resolved.*
