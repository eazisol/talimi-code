# Remediation roadmap

**Status:** Recommended work only. No implementation was started.  
**Order:** Security and recovery first; then configuration; then functional gaps; then acceptance tests.

| Order | Audit ID | Priority | Work item | Reason | Dependencies | Effort |
|---|---|---|---|---|---|---|
| 1 | AUD-P1-001 | P1 | Repair password-reset email URL (frontend reset page + token) | Account recovery is completely broken (HTTP 500) | Email transport decision (order 3) | Medium |
| 2 | AUD-P1-002 | P1 | Rotate WebXceed key; remove committed defaults | Potential committed credential — rotation required | Provider access to rotate | Small |
| 3 | AUD-P2-030 | P2 | Send all mail through one stack | Reset currently uses Laravel Mail while notifications use CRM HTTP | Orders 1–2 | Medium |
| 4 | AUD-P1-003 | P1 | Disable or HMAC-sign `POST /api/v1/public/webhooks/payments` | Public unsigned route can confirm fake-mode orders | Product decision: keep payments out of scope | Small |
| 5 | AUD-P1-006 | P1 | Default `PAYMENTS_FAKE` false in production; refuse checkout without a provider | Default true would grant plans without a PSP | Order 4 | Small |
| 6 | AUD-P1-004 | P1 | Scope book `course_id` to the authenticated user’s courses | Cross-user course attach | None | Small |
| 7 | AUD-P2-023 | P2 | Return JSON 401 for unauthenticated `/api/*` (no named `login` route) | Non-JSON Accept currently 500s | None | Small |
| 8 | AUD-P1-005 | P1 | Set production queue worker `--timeout=1800` (or higher) | Lecture job timeout is 1800 seconds | Forge/ops access | Small |
| 9 | AUD-P2-031 | P2 | Confirm `APP_DEBUG=false` in production | Exception paths leak file names when debug is on | Deploy checklist | Small |
| 10 | AUD-P2-025 | P2 | Add `role:admin` middleware to `/admin/*` | Current methods are protected by convention only | None | Small |
| 11 | AUD-P2-027 | P2 | Require `VITE_API_BASE_URL`; do not default to production | Local builds can hit `api.talimi.co` | Frontend rebuild | Small |
| 12 | AUD-P2-001 | P2 | Isolate PHPUnit (`TALIMI_EMAIL_ENABLED`, fake key) | 21 failures are environment leakage | Order 2 | Small |
| 13 | AUD-P2-032 | P2 | Implement monthly minute ledger **or** rewrite the free-plan requirement | Sheet asks for 120-minute *monthly* cap; code is per-lecture max + 3 uploads/month | Client decision on plan policy | Medium |
| 14 | AUD-P2-015 | P2 | Reject or probe unknown duration on the free plan | Null duration bypasses the per-lecture max | Order 13 | Small |
| 15 | AUD-P2-028 | P2 | Fix demo mentor seed (`provider_plan_active`) or document the admin step | Gating is correct; marketplace looks empty after seed | None | Small |
| 16 | AUD-P2-024 | P2 | Implement real account deletion or rename to deactivate | Claimed delete only suspends | Privacy decision | Medium |
| 17 | AUD-P2-026 | P2 | Require owned source for Ask AI if policy demands it; add spend budget | Cost control, not IDOR | AI provider config | Medium |
| 18 | AUD-P2-002 / AUD-P2-029 | P2 | Align Purifier allowlist, SPEC, and tests; keep purify-on-set | Spec mismatch; XSS not demonstrated | None | Small |
| 19 | AUD-P2-006 / AUD-P2-007 | P2 | Hide WhatsApp and fake community-group reports from navigation | Design-only surfaces | Client scope for WhatsApp | Small |
| 20 | AUD-P2-005 / AUD-P2-016 | P2 | Language switcher on mobile; translate leftover English | i18n completeness | None | Small |
| 21 | AUD-P2-003 / AUD-P2-013 | P2 | Paginate large lists; align proxy timeouts with synchronous AI | Scale and reliability | Traffic estimates | Medium |
| 22 | AUD-P2-004 / AUD-P2-008 | P2 | Restrict Reverb origins; Capacitor flavor for local vs beta vs prod | Deployment hygiene | Mobile release plan | Medium |
| 23 | AUD-P2-009 / AUD-P2-021 | P2 | Rewrite setup docs; fix or skip Lovable MCP on Windows | Environment portability | None | Medium |
| 24 | AUD-P3-003 / AUD-P3-004 | P3 | Update stale PHPUnit contracts (`content_html`, flashcard PUT) | Suite honesty | Order 12 | Small |
| 25 | — | — | Staging: one lecture through Gemini, one Google OAuth/Calendar/Drive pass, one CRM email | Live integrations not signed off | Orders 1–9, credentials | Medium |
| 26 | — | — | Browser acceptance on POSIX (or after MCP fix): upload warning, book drop, summaries filter, RTL summary | UI not executed on Windows | Frontend build | Large |

## Suggested waves

1. **Release blockers (1–9):** recovery, secrets, webhook, IDOR, worker, API 401.  
2. **Stabilization (10–15):** admin middleware, test isolation, plan-policy, seed.  
3. **Functional completion (16–20):** delete semantics, Ask AI policy, i18n, hide stubs.  
4. **Hardening (21–24):** pagination, Reverb, docs, stale tests.  
5. **Final validation (25–26):** live providers and UI.
