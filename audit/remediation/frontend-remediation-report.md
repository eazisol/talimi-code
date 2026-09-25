# Frontend remediation report

**Date:** 25 September 2026  
**Mode:** Remediation (frontend only)  
**Backend APIs:** Not modified  

---

## 1. Changes made

| File | Change | Reason |
|---|---|---|
| `vite.config.ts` | Lovable `mcpPlugin()` disabled by default; opt-in via `ENABLE_LOVABLE_MCP=true` | Windows `C:/` vs `C:\` path failure blocked `dev`/`build` |
| `src/routes/__root.tsx` | `ErrorComponent` typed as `ErrorComponentProps` (`error: unknown`) | Fix `tsc` TS2322 |
| `src/lib/api.ts` | Removed hard-coded `https://api.talimi.co/api/v1` fallback; resolve from env / local / same-origin; safer 403/5xx messages | Prevent local traffic hitting production |
| `src/lib/realtime.ts` | Dev-friendly Reverb defaults (`http`, `127.0.0.1`, port 8081) when env incomplete | Local realtime without production hosts |
| `src/start.ts` | Removed `attachSupabaseAuth` middleware | Supabase leftover; Sanctum is the product auth |
| `.env.example` | Documented local/production API + Reverb + MCP flag | Clear environment model |
| `.env.local` | Points at `127.0.0.1:8000` and Reverb `8081` | Local-only overrides (gitignored) |
| `.prettierignore` | Exclude `backend`, `audit`, mobile native, generated trees | Safe bulk format |
| `eslint.config.js` | Broader ignores for non-app trees / generated route tree | Lint only product frontend |
| `src/integrations/supabase/previewAuthStorage.ts` | `prefer-const` fix for timer | Real lint error |
| `src/routes/admin.*.tsx`, `record.tsx` | Stable `useMemo`/`useCallback` deps | Actionable `react-hooks` warnings |
| Many `src/**` files | `npm run format` (Prettier) | Clear ~3300 formatting findings |
| `docs/backend-phase-1.md` | Correct API URL default wording | Docs matched old unsafe fallback |

---

## 2. Lovable MCP resolution

**Cause:** `@lovable.dev/mcp-js` Vite plugin asserts that `routesDir` resolves under a drive path using one separator style (`C:/...`) while Node on Windows returns another (`C:\...`).

**Fix (Option A):** Do not load `mcpPlugin()` unless:

```bash
ENABLE_LOVABLE_MCP=true npm run dev
# or
ENABLE_LOVABLE_MCP=true npm run build
```

Default `npm run dev` / `npm run build` no longer require Lovable MCP. The package and auto-generated MCP routes remain in the tree for optional editor use; they are not required for Talimi product runtime.

Verified on Windows: both `npm run dev` and `npm run build` succeed without the flag.

---

## 3. TypeScript fixes

| File | Issue | Resolution |
|---|---|---|
| `src/routes/__root.tsx` | `errorComponent` required `ErrorComponentProps` (`error: unknown`); local props used `Error` | Import `ErrorComponentProps` and type the component accordingly. `reportLovableError` already accepts `unknown`. |

`npx tsc --noEmit` → **PASS** (0 errors).

---

## 4. Environment / API configuration

| Mode | Behavior |
|---|---|
| **Local (dev)** | Prefer `VITE_API_BASE_URL` from `.env.local` / `.env`. If unset, default `http://127.0.0.1:8000/api/v1`. |
| **Production build** | Prefer `VITE_API_BASE_URL` baked at build time. If unset, same-origin `/api/v1` (with console warning). **Never** default to `api.talimi.co`. |
| **Reverb** | `VITE_REVERB_*` driven. Dev defaults: scheme `http`, host `127.0.0.1`, port `8081`. Missing key → Echo not created (graceful no-op). |

Verified at runtime: `API_BASE_URL === "http://127.0.0.1:8000/api/v1"` with local `.env.local`.

---

## 5. Lint results

| | Count |
|---|---|
| **Before** | ~3336 problems (almost all Prettier) |
| **After** | **11 warnings, 0 errors** (`npm run lint` exit 0) |

**Formatter cleanup:** `npm run format` across frontend sources (Prettier).

**Real code fixes:** `prefer-const` in preview auth storage; `react-hooks/exhaustive-deps` on admin filter memos and record upload `convertVideo`.

**Remaining intentional warnings (11):** `react-refresh/only-export-components` on UI kit / providers (`button`, `badge`, `form`, `sidebar`, `auth`, `i18n`, `AppShell`, etc.). These co-export helpers/variants with components (shadcn pattern). Not treated as defects.

---

## 6. Runtime verification

Local Laravel (`127.0.0.1:8000`) + Vite (`localhost:8080`). Seeded student `demo@talimi.app`.

| Route / feature | Result | Notes |
|---|---|---|
| Login page | PASS | Renders |
| Login (Sanctum) | PASS | Token stored; redirected to dashboard |
| Dashboard | PASS | Seeded streak/goal/summaries/courses |
| Summaries | PASS | 2 seeded summaries |
| Courses | PASS | Course list |
| Books | PASS | Empty list UI |
| Study tools | PASS | Loads |
| Community | PASS | Loads |
| Mentors | PASS | Loads (empty marketplace expected without provider plan seed) |
| Calendar | PASS | Loads |
| Profile | PASS | Loads |
| Admin (as student) | PASS | “You don't have access to this area” |
| API base | PASS | `http://127.0.0.1:8000/api/v1` — no production host |

---

## 7. Final command results

| Command | Result |
|---|---|
| `npm run dev` | **PASS** |
| `npx tsc --noEmit` | **PASS** |
| `npm run lint` | **PASS** (0 errors, 11 documented warnings) |
| `npm run build` | **PASS** |

---

## 8. Remaining frontend issues

1. **Capacitor** still hard-codes `https://beta.talimi.co` in `mobile/capacitor.config.ts` — intentional store WebView target; separate mobile flavor work if local native testing is required.  
2. **Supabase / Lovable MCP route files** remain under `src/integrations/supabase`, `src/lib/mcp`, and auto-generated `src/routes/mcp*` / `[.]lovable.oauth.consent` for optional editor tooling. Product path no longer attaches Supabase auth. Package `@supabase/supabase-js` kept because those leftover routes still import it.  
3. **TanStack router console warnings** about exporting `MySessions` from `sessions.tsx` (bundle code-split advisory only).  
4. **Language switcher** still `hidden` on small screens (product/UI polish from audit; not a boot blocker).  
5. **WhatsApp page** remains design-only (product gap; not a setup defect).

---

## 9. Backend blockers discovered

These affect UX but were **not** fixed in this frontend task:

| Topic | Frontend expectation | Backend actual | Recommendation |
|---|---|---|---|
| Password reset | Forgot-password sends a usable link | `POST /auth/forgot-password` → 500 `Route [password.reset] not defined` | Backend: frontend URL notification |
| Unauthenticated non-JSON | Consistent 401 JSON | Missing Accept can 500 (`login` route) | Backend: JSON 401 for `/api/*` |
| Free-plan minutes | Monthly 120-minute cap (per sheet) | Per-lecture max + upload count | Backend / product policy |
| Provider marketplace empty after seed | Listed mentors visible | Requires `provider_plan_active` | Seed or admin entitlement |
| Payment webhook / fake payments | N/A (out of product scope) | Security findings remain | Separate backend remediation |

---

## 10. Files modified

### Functional / config (intentional remediation)

- `vite.config.ts`
- `src/routes/__root.tsx`
- `src/lib/api.ts`
- `src/lib/realtime.ts`
- `src/start.ts`
- `.env.example`
- `.env.local` (local only; gitignored)
- `.prettierignore`
- `eslint.config.js`
- `src/integrations/supabase/previewAuthStorage.ts`
- `src/routes/admin.blog.tsx`
- `src/routes/admin.feedbacks.tsx`
- `src/routes/admin.orders.tsx`
- `src/routes/admin.reviews.tsx`
- `src/routes/admin.summaries.index.tsx`
- `src/routes/record.tsx`
- `docs/backend-phase-1.md`
- `audit/remediation/frontend-remediation-report.md` (this file)

### Bulk Prettier formatting

Most of `src/**` (components, routes, lib, styles) plus some `.lovable` plan markdown touched by `npm run format`. Formatting-only; no product logic change intended.

### Not modified

- Backend application code under `backend/`
- Original audit evidence documents (except this new remediation report)
- Capacitor production URL (documented as remaining)

---

## Removed / disabled integration artifacts

| Artifact | Action |
|---|---|
| Lovable MCP Vite plugin (default) | Disabled; opt-in via `ENABLE_LOVABLE_MCP` |
| `attachSupabaseAuth` in `src/start.ts` | Removed from Start middleware |
| Production API URL hard-coded fallback | Removed from `api.ts` |

Supabase client modules and MCP route stubs were **not deleted** (optional Lovable editor paths still reference them). They are not on the Sanctum product auth path.
