# Frontend post-remediation re-audit

**Date:** 25 September 2026  
**Mode:** Evidence-only re-audit (no product/backend fixes; historical audit files not modified)  
**Baseline inputs:** `audit/remediation/frontend-remediation-report.md`, `audit/remediation/local-run-verification.md`, original `audit/03-feature-verification-matrix.md`, `audit/06-bugs-risks-deployment.md`  
**Workstation:** Windows 10, local stack already verified and still running

---

## A. Executive result

**Overall result: PASS for local frontend operability; PARTIAL for full product completeness.**

Frontend remediation and local runtime verification removed the original Windows / TypeScript / lint / production-API fallback blockers. The SPA boots on `http://localhost:8080`, talks to Laravel at `http://127.0.0.1:8000/api/v1`, and main authenticated student routes render without fatal frontend exceptions.

This does **not** mean all product features are complete. Live Google OAuth/Calendar/Drive, live Gemini/OpenAI, CRM email, Capacitor native, and several backend defects remain unchanged. Several matrix rows that were limited by “UI not booted” can now be upgraded; many others stay PARTIAL for non-UI reasons.

| Dimension | Verdict |
|---|---|
| Complete local web stack runs | **PASS** |
| Original FE boot/build findings (017/021/027/P3-001) | **RESOLVED** |
| All original frontend-adjacent findings closed | **No** |
| All UI-dependent matrix rows now VERIFIED COMPLETE | **No** |
| Client delivery document can be updated safely | **Yes** (stale FE/local claims only) |

---

## B. Local stack verification

Re-checked during this re-audit (commands from repo root unless noted):

| Check | Result | Evidence |
|---|---|---|
| Frontend `http://localhost:8080` | **PASS** | HTTP 200; authenticated UI rendered |
| Laravel `http://127.0.0.1:8000` | **PASS** | `GET /up` → 200; `GET /api/v1/auth/me` → 200 as `demo@talimi.app` |
| SQLite migrated/seeded | **PASS** | Prior local-run verification; seeded demo data visible in UI |
| Queue worker | **PASS** | Prior local-run verification (unchanged baseline) |
| Reverb `127.0.0.1:8081` | **PASS** | TCP connect true on 8081 |
| Login / dashboard / logout | **PASS** | Browser login as `demo@talimi.app`; dashboard cards with seeded values |
| `npx tsc --noEmit` | **PASS** | 0 errors |
| `npm run lint` | **PASS** | 0 errors, **11** `react-refresh/only-export-components` warnings |
| `npm run build` / `npm run dev` | **PASS** | Confirmed in remediation + local-run reports; Windows runtime this session |

**Distinction (required):**

- **Complete local web stack runs successfully** — **true** after remediation.
- **All product functionality is complete** — **false**. Backend failures (password reset, provider seed/gating, monthly minute rule, etc.), live integrations, and remaining FE polish items still apply.

Client requirement #1 (local development environment) evidence is now **PASS** for the web stack.

---

## C. Resolved frontend findings

| Audit ID | Expected | Current | Evidence |
|---|---|---|---|
| **AUD-P2-017** | RESOLVED | **RESOLVED** | `src/routes/__root.tsx` uses `ErrorComponentProps`; `npx tsc --noEmit` PASS |
| **AUD-P2-021** | RESOLVED | **RESOLVED** | `vite.config.ts` disables Lovable MCP unless `ENABLE_LOVABLE_MCP=true`; `npm run dev` / `npm run build` PASS on Windows |
| **AUD-P2-027** | RESOLVED if local fallback safe | **RESOLVED** | `src/lib/api.ts` `resolveApiBaseUrl()` — no `https://api.talimi.co/api/v1` fallback; DEV default `http://127.0.0.1:8000/api/v1`; prod unset → same-origin `/api/v1`. Runtime: `API_BASE_URL === "http://127.0.0.1:8000/api/v1"` |
| **AUD-P3-001** | RESOLVED | **RESOLVED** | `npm run lint` → 0 errors; remaining **11** warnings documented separately (not Prettier mass-fail) |
| **Supabase product-auth path** | Removed from normal path | **RESOLVED for product path** | `src/start.ts` no longer attaches `attachSupabaseAuth`; Sanctum bearer auth only |
| **Reverb frontend config** | Env-driven; no crash if optional settings absent | **RESOLVED for crash/config** | `src/lib/realtime.ts`: missing `VITE_REVERB_APP_KEY` → `getRealtimeConnection()` returns `null`; DEV defaults host/port `127.0.0.1:8081` |

**Not fully closed as “tooling gone”:**

- Optional Supabase/MCP files under `src/integrations/supabase`, `src/lib/mcp`, MCP routes remain intentionally for Lovable editor opt-in → **AUD-P2-018 PARTIALLY RESOLVED**.

---

## D. Still-open frontend findings

| Audit ID | Priority | Status | Why still open |
|---|---|---|---|
| **AUD-P2-005** | P2 | **STILL OPEN** | `AppShell` still `LanguageSwitcher className="hidden sm:inline-flex"`. Confirmed at ~mobile width: shell language control not available |
| **AUD-P2-008** | P2 | **STILL OPEN** | Capacitor still targets `https://beta.talimi.co` — out of local web scope |
| **AUD-P2-010** | P2 | **STILL OPEN** | Sanctum token still in `localStorage` (SPA tradeoff) |
| **AUD-P2-014** | P2 | **STILL OPEN** | `video-to-audio.ts` still loads ffmpeg core from jsDelivr CDN |
| **AUD-P2-016** | P2 | **STILL OPEN** | Mentor badge / some strings still English-hardcoded; locale switch ≠ full translation completeness |
| **AUD-P2-018** | P2 | **PARTIALLY RESOLVED** | Product auth path clean; leftover MCP/Supabase modules remain |
| **AUD-P2-019** | P2 | **NOT RE-TESTED** / likely open | Duplicate admin “Processing” nav (not focus of this pass) |
| **AUD-P2-029** | P2 | **STILL OPEN** | Summary `innerHTML` sink + Purifier allowlist — XSS not demonstrated; hardening remains |
| **AUD-P3-002** | P3 | **PARTIALLY RESOLVED** | Some hook-deps cleaned in remediation; remaining disables not fully re-audited |
| **AUD-P3-006** | P3 | **STILL OPEN** | Unused `calendar-data.ts` still present (calendar uses API) |
| Backend-coupled “FE symptoms” | P1/P2 | **STILL OPEN** | Password reset 500, provider marketplace empty seed, Ask-AI cost policy, etc. — **not** frontend remediations |

---

## E. Browser route smoke matrix

Authenticated as seeded student `demo@talimi.app` unless noted. Settings/Assistant/Glossary are not standalone `/settings` `/assistant` `/glossary` routes (404 on those paths); product surfaces are `/profile/settings`, floating Assistant panel, and Study → Glossary tab.

| Route | HTTP/UI result | Console errors | API errors | Verdict |
|---|---|---|---|---|
| `/dashboard` | Renders; streak/goal/summaries/courses/cards | None observed fatal | Local `/auth/me` + dashboard OK | **PASS** |
| `/summaries` | Renders (seeded + audit course presence from prior create) | None observed fatal | Local API | **PASS** |
| `/courses` | Renders (incl. Audit Reverify Course) | None observed fatal | Local API | **PASS** |
| `/books` | Renders; shows **Audit Reverify Book** | None observed fatal | Local API | **PASS** |
| `/study` (Flashcards / Glossary tabs) | Renders; 2 decks | None observed fatal | Local API | **PASS** |
| `/community` | Renders; “No discussions found” | None observed fatal | Local API | **PASS** |
| `/mentors` | Renders; **0 providers** (seed/gating) | None observed fatal | Empty list expected | **PASS UI** (known backend/seed) |
| `/sessions` | Renders; empty sessions | None observed fatal | Local API | **PASS** |
| `/calendar` | Renders; week range + Jerusalem copy; grid gated until Google sync | None observed fatal | Disconnected | **PASS page** |
| `/profile/settings` | Renders password/notifications | None observed fatal | Local API | **PASS** |
| Assistant panel | Opens Guide/Chat/Report tabs from shell | None observed fatal | Live chat **not** called | **PASS UI** |
| `/admin` (student) | “You don't have access to this area” | None observed fatal | Admin APIs remain 403 | **PASS restriction** |
| `/app-icons` | Logo & icon gallery renders | n/a | n/a | **PASS** |
| `/record` | Upload/Record UI; video→audio copy present | None observed fatal | No AI upload run | **PASS UI** |
| `/signup` | Wizard student path steps 1–3 exercised | n/a | No Google | **PASS partial flow** |

---

## F. UI feature re-verification

| Row | Feature | Previous | Re-test result | Notes |
|---|---|---|---|---|
| 2 | Onboarding flow | PARTIAL | Student wizard UI + validation path reachable; mentor full path / completed onboarding API not finished in-browser | Stay **PARTIAL** |
| 9 | Summary HTML / RTL / per-block | PARTIAL | Seeded summary page renders HTML; no runtime exception; AR/HE sample content not available | Stay **PARTIAL** (RTL acceptance still limited) |
| 10 | Beautify / clean markdown | PARTIAL | Beautify control present and invoked safely (client cleanup; Discard exercised) | Live AI N/A |
| 11 | Mobile-friendly summary layout | NOT TESTABLE | ~390px viewport: content readable; no fatal overflow; Capacitor **not** tested | Upgrade to **PARTIAL** |
| 14 | New course in Summaries filter | PARTIAL | Created course (“Audit Reverify Course”) appears in app/filter data without browser restart; student data refresh used | Upgrade to **VERIFIED COMPLETE** |
| 16 | Video → MP3 conversion | PARTIAL | Record upload UI documents on-device conversion; module still CDN-dependent; full convert not isolated | Stay **PARTIAL** |
| 17 | Logout / tab-close during upload | PARTIAL | `upload-manager` `beforeunload` + `AppShell` sign-out confirm wiring present; harmless active-transfer warn not fully triggered | Stay **PARTIAL** |
| 20 | Book drag-and-drop | PARTIAL | `books.tsx` drop zone handlers present; Upload book UI reachable; full binary drop not automatable here | Stay **PARTIAL** |
| 22 | New book in My Books immediately | PARTIAL | After create, **Audit Reverify Book** visible on `/books` without full page rebuild | Upgrade to **VERIFIED COMPLETE** |
| 29 | Mentor badge UI | PARTIAL | Forum empty — no mentor-authored thread to render badge | Stay **PARTIAL** |
| 38 | Calendar week layout | PARTIAL | Page + week navigator + date window render; `SessionCalendar` grid hidden while Google not synced (`needsSync`) | Stay **PARTIAL** |
| 40 | Timezone display | PARTIAL | UI: “All times are shown in Jerusalem time.” No live DST proof | Stay **PARTIAL** |
| 47 | Mobile nav / safe areas | NOT TESTABLE | Responsive: bottom Primary nav + header + menu usable; Capacitor safe-area native **not** tested | Upgrade to **PARTIAL** |
| 51 | Branding | NOT TESTABLE | Logo in chrome; `favicon.png` linked; `/app-icons` gallery | Upgrade to **VERIFIED COMPLETE** |
| 52 | EN / AR / HE | PARTIAL | Locale switch + `dir` changes observed earlier; completeness not proven | Stay **PARTIAL** |
| 53 | Language selector | PARTIAL | Desktop works; **still hidden** on small screens | Stay **PARTIAL** (`AUD-P2-005`) |
| 55 | Dashboard layout/cards | PARTIAL | Cards + seeded streak/goal/summaries/courses/uploads render; no FE exception | Upgrade to **VERIFIED COMPLETE** |

---

## G. Network / production-call safety

| Check | Result |
|---|---|
| Resolved API base | `http://127.0.0.1:8000/api/v1` |
| Ordinary navigation → `api.talimi.co` | **Not observed** |
| Ordinary navigation → `beta.talimi.co` | **Not observed** (Capacitor config still references beta; web local path does not) |
| Production Reverb host | **Not observed**; FE defaults local in DEV; connection null without key |
| Production payment endpoint | **Not observed** during ordinary navigation |
| Production AI providers | **Not called** during ordinary navigation / assistant Guide open |

**Exception / residual risk:** Capacitor mobile config still hard-codes beta (AUD-P2-008). Enabling `ENABLE_LOVABLE_MCP=true` is optional tooling and was not used for this local baseline.

---

## H. Console / runtime findings

### Product defect (frontend or FE-visible)

| Item | Classification |
|---|---|
| Language switcher hidden below `sm` | Product polish defect (`AUD-P2-005`) — confirmed |
| Mentor badge English-only when present | Product i18n (`AUD-P2-016`) — not visually confirmed (no threads) |
| Calendar week grid unavailable until Google sync | Product gate (by design); blocks visual week-grid sign-off without Google |

### Expected missing external integration

| Item | Classification |
|---|---|
| Mentors marketplace empty | Seed/`provider_plan_active` (`AUD-P2-028`) |
| Calendar “Not connected” / needs sync | Google credentials absent |
| Assistant Chat live answers | Gemini/OpenAI not exercised |
| Video conversion first-use CDN fetch | Expected if conversion run (`AUD-P2-014`) |

### Harmless development warning

| Item | Classification |
|---|---|
| 11× `react-refresh/only-export-components` | Lint warnings only; exit 0 |
| Optional Reverb unused when key/token incomplete | Graceful no-op by design |

No uncaught React/hydration crash was observed on the smoked authenticated routes in this pass.

---

## I. Recommended feature-status changes

Only rows with material new runtime/browser evidence:

| Feature row | Feature | Previous status | New recommended status | Reason |
|---|---|---|---|---|
| 10 | Beautify / clean markdown | PARTIAL | **VERIFIED COMPLETE** | Client beautify UI proven; no live AI required for this claim |
| 11 | Mobile-friendly summary layout | NOT TESTABLE | **PARTIAL** | Responsive browser evidence; Capacitor still untested |
| 14 | New course/folder in Summaries filter | PARTIAL | **VERIFIED COMPLETE** | Create → appears via client refresh without restart |
| 22 | New book appears in My Books | PARTIAL | **VERIFIED COMPLETE** | Created book visible on `/books` without reload cycle |
| 47 | Mobile navigation / safe areas | NOT TESTABLE | **PARTIAL** | Web responsive nav verified; native safe-area not claimed |
| 51 | Branding (logo, favicon, icons) | NOT TESTABLE | **VERIFIED COMPLETE** | Visual + `/app-icons` + favicon link |
| 55 | Dashboard layout & cards | PARTIAL | **VERIFIED COMPLETE** | Layout and seeded card values confirmed |

**Explicit non-upgrades (still PARTIAL / prior status):** rows 2, 9, 16, 17, 20, 29, 38, 40, 52, 53 — and all live Google / live AI / CRM rows unchanged.

---

## J. Recommended finding-status changes

| Audit ID | Original priority | Original finding | Current status | Evidence |
|---|---|---|---|---|
| AUD-P2-005 | P2 | Language switcher hidden on small screens | **STILL OPEN** | `AppShell` `hidden sm:inline-flex`; mobile re-check |
| AUD-P2-008 | P2 | Capacitor always loads beta | **STILL OPEN** | `mobile/capacitor.config.ts` |
| AUD-P2-010 | P2 | Token in localStorage | **STILL OPEN** | `src/lib/api.ts` |
| AUD-P2-014 | P2 | ffmpeg.wasm from jsDelivr | **STILL OPEN** | `src/lib/video-to-audio.ts` |
| AUD-P2-016 | P2 | Mentor badge / English leftovers | **STILL OPEN** | Source + incomplete i18n proof |
| AUD-P2-017 | P2 | ErrorComponent typing / tsc fail | **RESOLVED** | `tsc --noEmit` PASS |
| AUD-P2-018 | P2 | Supabase leftovers | **PARTIALLY RESOLVED** | Product middleware removed; files remain |
| AUD-P2-019 | P2 | Duplicate admin Processing nav | **NOT RE-TESTED** | Out of focus |
| AUD-P2-021 | P2 | Lovable MCP Windows path build fail | **RESOLVED** | MCP opt-in; Windows `dev`/`build` PASS |
| AUD-P2-027 | P2 | Frontend default production API | **RESOLVED** | Safe `resolveApiBaseUrl`; runtime local base |
| AUD-P2-029 | P2 | innerHTML + Purifier allowlist | **STILL OPEN** | Hardening; XSS not demonstrated |
| AUD-P3-001 | P3 | ~3316 Prettier/lint errors | **RESOLVED** | lint 0 errors / 11 warnings |
| AUD-P3-002 | P3 | exhaustive-deps disables | **PARTIALLY RESOLVED** | Some fixed; not fully re-scanned |
| AUD-P3-006 | P3 | Dead `calendar-data.ts` | **STILL OPEN** | Still unused by calendar page |
| AUD-P2-004 | P2 | Reverb allowed_origins `*` | **STILL OPEN** | Backend config; FE no longer crashes without key |
| Other P2/P3 backend-primary IDs | — | — | **NOT RE-TESTED** / unchanged | Intentionally out of FE remediation scope |

Historical findings are **not** deleted; this table is the post-remediation overlay only.

---

## K. Updated totals

### Original (authoritative audit matrix)

| Status | Count |
|---|---|
| Verified Complete | 13 |
| Partial | 43 |
| Missing | 2 |
| Nonfunctional | 1 |
| Not Testable | 9 |
| Excluded | 2 |
| **Total** | **70** |

### Recommended post-remediation totals (evidence-supported only)

| Status | Count | Delta |
|---|---|---|
| Verified Complete | **18** | +5 (rows 10, 14, 22, 51, 55) |
| Partial | **41** | −4 from VC upgrades; +2 from NT→Partial (11, 47) |
| Missing | **2** | — |
| Nonfunctional | **1** | — |
| Not Testable | **6** | −3 (11, 47, 51) |
| Excluded | **2** | — |
| **Total** | **70** | — |

These totals are **recommendations** for the next client-document refresh. Historical `audit/03-feature-verification-matrix.*` was **not** edited.

---

## L. Delivery document updates required

The following statements in the final client package (especially `audit/08-final-audit-report.md` and executive summaries that mirror it) are now **stale** and should be revised when the client delivery document is updated:

1. **Windows frontend blocker** — claim that `npm run dev` / `build` fail due to Lovable MCP `C:/` vs `C:\` is stale; default path is fixed (opt-in MCP only).
2. **Local Development result** — “frontend did not run or build on Windows” / incomplete local stack is stale; web stack is **PASS**.
3. **TypeScript** — “one compile error / ErrorComponent” is stale; `tsc` PASS.
4. **Lint** — “3336 problems / ~3316 Prettier” is stale; 0 errors, 11 documented warnings.
5. **Frontend build** — Windows build failure narrative is stale.
6. **Production API fallback** — hard-coded `https://api.talimi.co/api/v1` fallback claim is stale for current `src/lib/api.ts`.
7. **Lovable MCP** — “blocks local UI on this OS” as a current blocker is stale; remains optional tooling risk only if re-enabled.
8. **Browser sign-off / “UI not tested” / “UI down” / “UI not booted”** — blanket claims are stale for main student routes and the re-tested rows above; keep for Capacitor native and live external integrations.
9. **Source-code modification statement** — original audit said application source was not modified. That remains true **for the original audit**. Frontend remediation **did** modify application frontend source afterward; delivery language must distinguish:
   - Original audit artefacts (historical), vs
   - Post-audit remediation + this re-audit evidence layer.
10. **Reverb “browser subscribe not tested” as a crash risk** — FE no longer requires Reverb to boot; subscribe still may be unproven end-to-end, but absence of key does not crash startup.
11. **Supabase as product confusion** — soften to: removed from Start middleware/product auth path; leftover optional files remain (`AUD-P2-018` partial).

Do **not** claim that backend P1/P2 items, live AI, Google sync, or full EN/AR/HE completeness are resolved.

---

## Appendix — Command / config evidence (this pass)

```
npx tsc --noEmit          → PASS
npm run lint              → PASS (0 errors, 11 warnings)
GET http://127.0.0.1:8000/up → 200
GET http://localhost:8080/   → 200
TCP 127.0.0.1:8081         → open
Runtime API_BASE_URL       → http://127.0.0.1:8000/api/v1
```

Key files:

- `src/lib/api.ts` — safe URL resolution  
- `src/lib/realtime.ts` — env-driven Reverb / null if no key  
- `src/start.ts` — no Supabase auth middleware  
- `vite.config.ts` — Lovable MCP opt-in  
- `src/components/app/AppShell.tsx` — language switcher still `hidden sm:inline-flex`

---

*End of post-remediation frontend re-audit. Historical audit files under `audit/` (except this remediation folder report) were not modified.*
