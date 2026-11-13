# Talimi frontend: Vercel deployment readiness report

| | |
|---|---|
| Audit date | 2026-11-13 |
| Mode | Read-only. Only this file was created. No code changed, nothing installed, built, committed, pushed or deployed. |
| Repo | `c:\Eazisols\Talimi Ai Learning` (GitHub `aqkhan070/talimi-code`, branch `main`) |
| Commit under review | `bb8f8bd` (local `HEAD` and local `origin/main` are identical) |
| Not available to this audit | The Vercel dashboard, build logs and the live URL. Anything that depends on them is marked **NOT VERIFIED**. |
| `git fetch` | Failed with HTTP 403 (no write access), so "origin/main = bb8f8bd" comes from the local tracking ref, not a fresh fetch. |

Status labels: **CONFIRMED** (shown by a file in the repo), **INFERRED** (fits the repo evidence but needs the Vercel log or dashboard to confirm), **NOT VERIFIED** (could not be checked).

---

## 0. Executive summary

**Verdict: NOT READY for Vercel. The current 404 is explained by repository evidence, and it is a configuration problem, not a code bug.**

1. **CONFIRMED: the repo has no Vercel configuration at all.** There is no `vercel.json`, no `.vercel/`, no `engines` or `.nvmrc`, and no Vercel preset in `vite.config.ts`. The project is a Lovable export built for **Cloudflare Workers**: `vite.config.ts` comment says "nitro (build-only using cloudflare as a default target)", and the last local build (`.output/nitro.json`) has `"preset": "cloudflare-module"` with a `wrangler.json` named `aqkhan070-talimi-code`.
2. **CONFIRMED: two package managers are committed with different resolutions.** `package-lock.json` and `bun.lock` both exist. They pin different versions: vite 8.3.0 vs 8.0.16, react 19.3.0 vs 19.2.5, `@tanstack/react-start` 1.168.57 vs 1.168.26. Vercel chooses the install tool from the lockfile, so the deployed dependency set is not deterministic.
3. **INFERRED (most likely cause of "No framework detected" + 404):** Vercel did not recognise a framework, so the project ran as "Other". `public/` exists (`favicon.png`, `robots.txt` only). Under "Other", Vercel defaults the output directory to `public` when that folder exists. The result is a "Ready" deployment that serves only those two files and has no `index.html` and no SSR function. That matches "Ready + 404 NOT_FOUND + fast build" exactly. This needs the build log to confirm (see section 7).
4. **CONFIRMED: Batch 5 is not in `bb8f8bd`.** The main working tree has 131 uncommitted entries (76 modified, 55 untracked), and a separate merge worktree (`C:/Eazisols/talimi-wt5/m`) has 346. What Vercel built is the pre-Batch-5 code, and Batch 5 final QA is not recorded as done anywhere in the repo.
5. **Even a "successful" Vercel build will fail in use unless env vars are set at build time.** `VITE_*` values are inlined by Vite. If `VITE_API_BASE_URL` is missing, `src/lib/api.ts:34-48` silently falls back to same-origin `/api/v1`, which does not exist on Vercel. Every API call would 404.

**No deployment should happen until:** Batch 5 is merged and committed, final QA signs off, and you explicitly approve (as you stated).

---

## 1. Repository structure

```
Talimi Ai Learning/
├─ package.json, vite.config.ts, tsconfig.json, components.json   frontend (repo root)
├─ package-lock.json  +  bun.lock  +  bunfig.toml                  two lockfiles
├─ src/                          249 tracked files: routes/, components/, lib/, integrations/supabase/, hooks/, assets/
│   ├─ router.tsx, start.ts, server.ts, routeTree.gen.ts, styles.css
├─ public/                       favicon.png, robots.txt (the only static assets)
├─ backend/                      Laravel 13 / PHP 8.3 (380 tracked files, own composer.json, own vite.config.js)
├─ mobile/                       Capacitor 8 wrapper (81 files, own package.json)
├─ e2e/                          Playwright specs (55 tracked) + smoke/staging-smoke.mjs (untracked)
├─ audit/                        audit and remediation reports (29 tracked); audit/remediation/staging/ untracked
├─ supabase/config.toml          Lovable leftover
├─ .lovable/                     Lovable project metadata (template tanstack_start_ts_current)
├─ docs/, DEVELOPMENT.md, README.md, AGENTS.md
└─ untracked/ignored local junk: .output/ (Cloudflare build), .wrangler/, .tanstack/, .env, .env.local, node_modules/, *.zip
```

Separation: the frontend lives at the repo root, the backend in `backend/`, the mobile shell in `mobile/`. This is **not** a monorepo with workspaces. The frontend `package.json` is at the root, so the Vercel **Root Directory is `./` (the repo root)**, not a subfolder.

Entry points and routing (all CONFIRMED):
- Server entry: `src/server.ts`, wired by `vite.config.ts` via `tanstackStart: { server: { entry: "server" } }`. It lazy-loads `@tanstack/react-start/server-entry` and wraps it with an SSR error page (`src/lib/error-page.ts`).
- Request middleware: `src/start.ts` (`createStart`, error middleware).
- Router: `src/router.tsx` (`getRouter`, creates a `QueryClient`). Route tree: `src/routeTree.gen.ts` (generated; currently modified, uncommitted).
- Routes: file-based in `src/routes/` (about 75 files). They include public pages, `admin.*`, `mentor.*`, `share.$token`, `auth.callback`, `sitemap[.]xml.ts` (a server route) and three Lovable-generated routes (below).
- Static assets: `public/` only. The client bundle goes to `.output/public/assets` (51 files in the last local build).

Lovable-generated routes still in the tree, none needed for Talimi:
- `src/routes/mcp.ts` and `src/routes/[.mcp]/…`: a Lovable MCP server at `/mcp`, with OAuth issuer `https://${VITE_SUPABASE_PROJECT_ID ?? "project-ref-unset"}.supabase.co/auth/v1` (`src/lib/mcp/index.ts`). On Vercel without that variable it points to a non-existent issuer. It is dead surface area that gets deployed.
- `src/routes/[.]lovable.oauth.consent.tsx`: a Supabase consent page (`ssr: false`).
- `src/routes/[.well-known]/oauth-protected-resource.ts`.

---

## 2. Stack and exact versions

Versions come from `package.json` (ranges) and `package-lock.json` / installed `node_modules` (resolved).

| Item | Declared | Resolved (npm lock = installed) | `bun.lock` resolves to |
|---|---|---|---|
| React / React DOM | `^19.2.0` | 19.3.0 | 19.2.5 |
| `@tanstack/react-start` | `^1.168.26` | 1.168.57 | 1.168.26 |
| `@tanstack/react-router` | `^1.170.16` | 1.170.38 | 1.170.16 |
| Vite | `^8.0.16` | 8.3.0 | 8.0.16 |
| Nitro (devDependency) | `3.0.260603-beta` (exact) | 3.0.260603-beta | 3.0.260603-beta |
| `@lovable.dev/vite-tanstack-config` | `2.13.1` (exact) | 2.13.1 | 2.13.1 |
| TypeScript | `^5.8.3` | 5.9.3 | not checked |
| Tailwind | `^4.2.1` (+ `@tailwindcss/vite`) | n/a | n/a |
| Other key libraries | `@tanstack/react-query ^5.101.1`, `laravel-echo ^2.4.0`, `pusher-js ^8.6.0`, `@ffmpeg/ffmpeg 0.12.15`, `@supabase/supabase-js ^2.112.3` (leftover), `zod ^3.24.2`, `recharts ^2.15.4` | | |

Runtime and tooling on the audit machine: Node v22.22.3, npm 11.18.0, bun 1.4.2. The repo declares **no** Node version: there is no `engines` in `package.json`, no `.nvmrc` and no `.node-version`. Vite 8 requires `^20.19.0 || >=22.12.0` (`node_modules/vite/package.json`), so the Vercel Node setting must be 22.x or newer. `DEVELOPMENT.md` says "Node.js 22+".

Package manager: ambiguous (see 3.2). `package.json` has `"name": "tanstack_start_ts"` and `"type": "module"`.

---

## 3. SSR architecture, scripts, build pipeline

### 3.1 Scripts (`package.json`)

| Script | Command | Note |
|---|---|---|
| `dev` | `vite dev` | Port 8080 per `DEVELOPMENT.md` |
| `build` | `vite build` | Target is chosen by Nitro (3.3) |
| `build:node` | `NITRO_PRESET=node-server vite build` | POSIX env syntax; does not work in Windows `cmd`/PowerShell |
| `start` | `node .output/server/index.mjs` | Only valid for a node-server build |
| `build:dev`, `preview`, `lint`, `format` | | `preview` is not used for Vercel |

### 3.2 Lockfiles and install (CONFIRMED conflict)

- `package-lock.json` (npm, lockfileVersion 3, 331 KB) and `bun.lock` (bun, 190 KB) are both tracked.
- `bunfig.toml` sets `minimumReleaseAge = 86400`. This only matters when bun installs, and it excludes the four `@lovable.dev/*` packages.
- The installed `node_modules` matches **package-lock.json**, so local development used npm.
- Two lockfiles mean the install tool, and therefore the versions, depend on Vercel's detection order. The two sets already differ (table above). **Pick one and delete the other.** npm is the safer choice because it is what you actually run locally.

### 3.3 How the build target is chosen (key finding)

`vite.config.ts` calls `defineConfig` from `@lovable.dev/vite-tanstack-config`, which already bundles `tanstackStart`, `viteReact`, `tailwindcss`, `tsConfigPaths` and `nitro`. In `node_modules/@lovable.dev/vite-tanstack-config/dist/index.js`:

- Nitro is added **only for `vite build`** (`command === "build"`, line 641).
- Options are `{ defaultPreset: "cloudflare-module", ...userNitroOpts }` (lines 654-657). `defaultPreset` is a **fallback** used only when no preset is detected.
- Only inside a Lovable sandbox (`isSandbox`) does the config delete `NITRO_PRESET` / `SERVER_PRESET` and force `cloudflare-module` (lines 658-683). Outside the sandbox, `NITRO_PRESET` **is honoured**.
- Nitro 3.0.260603-beta contains a `vercel` preset (`node_modules/nitro/dist/_presets.mjs`, `name: "vercel"`). Its output dir is `{{ rootDir }}/.vercel/output` (Build Output API), with a Node runtime (`presets/vercel/runtime/vercel.node.mjs`).
- I could not confirm from source which exact mechanism auto-selects `vercel` when `VERCEL=1` is set. **Auto-detection on Vercel is NOT VERIFIED.** The build log will show it (look for `Nitro preset: vercel`). Do not rely on it: set the preset explicitly (section 5).
- Last local build: `.output/nitro.json` → `"preset": "cloudflare-module"`, `"deploy": "npx wrangler deploy"`. `.output/server/wrangler.json` has `name: aqkhan070-talimi-code`, `compatibility_flags: ["nodejs_compat"]` and `assets.directory: "..\\public"`. `.output/public/_headers` is Cloudflare-format and is **ignored by Vercel**.

### 3.4 SSR architecture

- TanStack Start with Nitro as the server layer. The output is **server-rendered, not a static SPA**. The Cloudflare output contains `server/index.mjs` plus SSR chunks (`_ssr/`, `_chunks/`, a TanStack Start manifest). Nothing generates a static `index.html`.
- SSR safety: `src/lib/api.ts:53-61` guards `localStorage` with `typeof window === "undefined"`. `src/lib/realtime.ts:44` returns `null` on the server. The SSR error wrapper (`src/server.ts`) turns h3-swallowed 500s into an HTML error page.
- Server-side env reads exist only in Supabase leftovers: `process.env.SUPABASE_URL`, `SUPABASE_PUBLISHABLE_KEY`, `SUPABASE_SERVICE_ROLE_KEY` (`src/integrations/supabase/*`). Talimi's own data path is browser → Laravel API. The SSR server needs no secrets for the Talimi product.
- One server route is Talimi's own: `src/routes/sitemap[.]xml.ts`. It has `const BASE_URL = ""`, so every `<loc>` is relative (`/pricing`). That is not valid sitemap output. Fix before launch: set `BASE_URL` to `https://staging.talimi.co` or read it from the request origin.

### 3.5 Vercel compatibility verdict

| Aspect | Result |
|---|---|
| Nitro Vercel preset exists in the pinned version | PASS (`_presets.mjs`) |
| Preset selected explicitly in the repo | **FAIL** (none; default is Cloudflare) |
| Pinned Node version | **FAIL** (not pinned) |
| Single lockfile | **FAIL** (two) |
| `vercel.json` | Not strictly required with the Build Output API; optional, for headers and region |
| Cloudflare-only artefacts | `.output/`, `.wrangler/` are gitignored, so they do not ship. `_headers` equivalent is missing for Vercel. |
| Real `vite build` on Vercel with `NITRO_PRESET=vercel` | **NOT VERIFIED** (not run in this audit, by instruction) |

---

## 4. Exact Vercel settings

These are the settings to apply when you decide to deploy. Do not apply them to the existing production or CPA projects.

| Setting | Value |
|---|---|
| Project | A **new, separate** Vercel project (e.g. `talimi-staging`). Do not reuse the production or CPA project. |
| Git repo / branch | `aqkhan070/talimi-code`. For staging use a dedicated branch (e.g. `staging`) as that project's Production Branch, so nothing auto-deploys from `main`. |
| Root Directory | `./` (repo root). The frontend is not in a subfolder. |
| Framework Preset | **Other** (do not assume a TanStack Start preset exists in your account). The build output is the Build Output API, which Vercel uses regardless of preset. |
| Install Command | `npm ci` (after the extra lockfile is removed) |
| Build Command | `npm run build` (this is `vite build`) |
| Output Directory | **Leave empty / no override.** If it is set to `public` or `dist` the SSR output is ignored, which is the current failure shape. |
| Development Command | leave empty |
| Node.js Version | 22.x (add `"engines": {"node": ">=22.12.0"}` to `package.json` as well) |
| Environment variable | `NITRO_PRESET=vercel` for Preview and Production scopes of the staging project (or hard-code the preset, section 5) |
| Env vars (build-time, see section 6) | `VITE_API_BASE_URL`, `VITE_REVERB_*` |
| Domain | `staging.talimi.co` attached to the staging project only. HTTPS is automatic. |
| Deployment Protection | Keep Vercel Authentication on for the `*.vercel.app` URLs if you want staging to stay private. It does not apply to the custom domain unless you choose "All deployments". |

---

## 5. Required fixes (paths and suggested diffs; none applied)

### Fix 1: choose the Nitro preset explicitly

Preferred: no code change, set the Vercel env var `NITRO_PRESET=vercel`. This works because the Lovable wrapper only strips that variable inside its own sandbox (`dist/index.js:658-662`).

Alternative: change `vite.config.ts` so the target depends on the environment. Keeping Cloudflare as the fallback preserves the Lovable workflow:

```diff
 export default defineConfig({
+  nitro: process.env.VERCEL ? { preset: "vercel" } : undefined,
   tanstackStart: {
```

Caution: any object passed as `nitro` counts as "explicit nitro" in the wrapper (`explicitNitro`, line 640) and makes a missing `nitro` package a hard error. `nitro` is installed, so this is fine. After the change, check that a local Cloudflare build still works if you still use Lovable.

### Fix 2: single lockfile

Delete `bun.lock` and `bunfig.toml` (or delete `package-lock.json` and use bun everywhere). Recommended: keep `package-lock.json`. Do this in a normal commit. It is not history rewriting, so it is safe for the Lovable sync.

### Fix 3: pin Node

`package.json`:
```diff
   "private": true,
+  "engines": { "node": ">=22.12.0" },
```
and set Node 22.x in the dashboard.

### Fix 4: fix the sitemap base URL

`src/routes/sitemap[.]xml.ts`: replace `const BASE_URL = "";` with the real origin (from an env var, or from `new URL(request.url).origin`).

### Fix 5: security and cache headers for Vercel

The Cloudflare `_headers` file is ignored on Vercel. Add either `vercel.json` `headers` (immutable cache for `/assets/*`, `X-Content-Type-Options: nosniff`, `Referrer-Policy`, `X-Frame-Options`) or Nitro `routeRules`. A CSP needs care because `@ffmpeg/ffmpeg` loads its core from `cdn.jsdelivr.net` and fonts come from `fonts.googleapis.com` / `fonts.gstatic.com`.

### Fix 6: remove dead Lovable surface (decision for you)

`src/routes/mcp.ts`, `src/routes/[.mcp]/*`, `src/routes/[.well-known]/oauth-protected-resource.ts`, `src/routes/[.]lovable.oauth.consent.tsx` and `src/lib/mcp/*` are deployed with the app but unused. They are generated files ("delete this banner line to take ownership"). Treat removal as a separate, reviewed change. Do not delete them as part of deployment prep without approval.

### Fix 7: backend settings for the staging frontend (not a repo change here)

- `backend/config/cors.php`: the default allow-list contains production hosts, `*.lovable.app`, `*.lovableproject.com` and the pattern `^https://.*\.talimi\.co$`. `staging.talimi.co` already matches the pattern. For staging isolation set `CORS_ALLOWED_ORIGINS=https://staging.talimi.co` explicitly and, if possible, `CORS_ALLOWED_ORIGIN_PATTERNS` to a narrow pattern, so a `*.lovable.app` or production origin cannot call the staging API.
- Vercel preview URLs (`*.vercel.app`) are **not** in the allow-list, so previews will fail CORS. That is acceptable for staging; do not add a wildcard.
- Set `FRONTEND_URL=https://staging.talimi.co` (reset-password links and OAuth redirects use it) and `REVERB_ALLOWED_ORIGINS=staging.talimi.co`. The code default is `*` (`environment-checklist.md`).

### Fix 8: mobile (out of scope for this deployment)

`mobile/capacitor.config.ts` is hard-coded to `https://beta.talimi.co/login?talimi_app=1`. A staging web build does not change the mobile app. A proposed diff already exists in `audit/remediation/staging/deployment-instructions.md` section 9.

---

## 6. Frontend environment variables (names and purpose only; no values)

All client variables are `VITE_*` and are **baked into the bundle at build time**. Changing them in Vercel requires a redeploy, and they are public by design. Never put a secret in a `VITE_*` variable.

| Variable | Used in | Purpose | Staging value |
|---|---|---|---|
| `VITE_API_BASE_URL` | `src/lib/api.ts:34` | Laravel API base **including** `/api/v1`. If unset, falls back to `/api/v1` (same origin) with a console warning. | `https://api-staging.talimi.co/api/v1` |
| `VITE_REVERB_APP_KEY` | `src/lib/realtime.ts:49` | Reverb app key. If empty or the user has no token, realtime is disabled (`getRealtimeConnection` returns `null`). | The staging Reverb key (public by design; must match backend `REVERB_APP_KEY`) |
| `VITE_REVERB_HOST` | `realtime.ts:70` | WebSocket host. Empty in production falls back to the API hostname. | The staging websocket host |
| `VITE_REVERB_PORT` | `realtime.ts:73` | Default 443 when TLS | `443` |
| `VITE_REVERB_SCHEME` | `realtime.ts:63` | `https` in production by default | `https` |
| `ENABLE_LOVABLE_MCP` | `vite.config.ts` | Dev/build opt-in for the Lovable MCP plugin | **Do not set.** It breaks Windows builds and is not needed. |
| `NITRO_PRESET` | Nitro | Build target | `vercel` (see Fix 1) |
| `VITE_SUPABASE_URL`, `VITE_SUPABASE_PUBLISHABLE_KEY`, `VITE_SUPABASE_PROJECT_ID`, `SUPABASE_*` | `src/integrations/supabase/*`, `src/lib/mcp/index.ts` | Lovable leftovers; present in the local `.env` | **Do not set on Vercel.** `.env.example` says they are not used by the product API. |

Notes:
- `.env`, `.env.local` are gitignored (`.gitignore`: `.env`, `.env.*`, `*.local`), so their values will not reach Vercel. Every variable must be entered in the dashboard.
- The local `.env` also contains Reverb and Supabase entries. Be careful that nothing from a local file is copy-pasted into Vercel with local or production values. `.env.local` is documented as local-only.
- Authentication: Laravel Sanctum **bearer token** stored in `localStorage` key `talimi.auth.token` (`src/lib/api.ts:50-62`), sent as `Authorization: Bearer`. No cookies, so there is no CSRF or cookie-domain issue between `staging.talimi.co` and `api-staging.talimi.co`. Risk already recorded as AUD-P2-010 (XSS-exposed token); an owner decision, not a deployment blocker.
- CORS applies because the API is a different origin from the frontend. See Fix 7.
- Google OAuth: the frontend opens `${API_BASE_URL}/auth/google/redirect?follow=1` (`src/lib/google-api.ts`). The popup returns to `/auth/callback` and posts a message to `window.opener` with a strict `window.location.origin` check. Backend `GOOGLE_REDIRECT_URI` must be `https://api-staging.talimi.co/api/v1/auth/google/callback` and registered in a **staging** Google Cloud client. `FRONTEND_URL` must be the staging frontend.
- Realtime: Laravel Echo + `pusher-js`, `wss` only when `VITE_REVERB_SCHEME=https`, auth endpoint `${API_BASE_URL}/broadcasting/auth`. **Windows Server IIS caveat:** the deployment docs (`audit/remediation/staging/deployment-instructions.md`) are written for Forge/nginx/Supervisor. IIS needs the WebSocket Protocol feature plus ARR/URL Rewrite to proxy `wss://` to the Reverb process, and a Windows service (e.g. NSSM) or Task Scheduler for `queue:work`, `schedule:run` and `reverb:start`. None of this is documented or verified. **NOT VERIFIED.**
- Other third parties in the frontend: Google Fonts (`fonts.googleapis.com`, `fonts.gstatic.com`), `cdn.jsdelivr.net` (ffmpeg core), a `storage.googleapis.com` social image URL (Lovable upload). No payment, analytics or Sentry SDK in the frontend.

---

## 7. Git, working tree, Batch 5 status

| Item | Finding |
|---|---|
| Branch | `main`; `HEAD == origin/main == bb8f8bd` (local refs) |
| Recent commits | `bb8f8bd` (audit summary, 2026-11-06), `be012db` "Audit Complete", `40d7cba` "initail client code" |
| Uncommitted, main worktree | 131 entries: 76 modified (33 under `src/`, many under `backend/`, plus e2e and audit docs) and 55 untracked (e2e `b5-*` specs, `e2e/smoke/`, `audit/remediation/staging/`, new backend files and tests). This is Batch 5 work in progress. |
| Worktrees | `C:/Eazisols/talimi-wt5/{a,b,c,d,e,f,g,h}` (detached at `bb8f8bd`, 6 to 25 pending changes each) and `…/m` (346 changes, apparently the merge worktree). All are on the **same commit** as `main`, so no Batch 5 work is committed anywhere. |
| Stashes | none |
| Batch 5 merge/QA | **NOT COMPLETE / NOT VERIFIED.** `release-notes-draft.md` says items from agents A to E and G "are NOT described here until their reports are merged". `external-blockers.md` lists unresolved items. No final QA report exists. The last committed test claim is "backend 619/619 PASS" (commit `bb8f8bd`), which predates Batch 5. |
| Lovable | `AGENTS.md`: the repo syncs with Lovable. **Do not force-push or rewrite pushed history.** Every commit pushed to the connected branch appears in Lovable, so only push a working state. |

Release blockers (from the repo's own staging docs plus this audit):
1. Batch 5 not merged or committed; no final QA. (`talimi-wt5/*`, working tree.)
2. Staging MySQL 8 not provisioned; all MySQL behaviour (slot_lock migration, FK change) is UNVERIFIED (`external-blockers.md` #2). Five migrations are pending on a database at `bb8f8bd`.
3. DNS and TLS for `staging.talimi.co`, `api-staging.talimi.co` and the Reverb host (#4).
4. Reverb credentials (#8); Google staging OAuth client (#6); Gemini key (#7); mail transport (#5) are required for the related features.
5. The committed CRM API key from earlier history must be rotated (#1, AUD-P1-002).
6. The IIS deployment path is undocumented (docs assume Forge/nginx).
7. Frontend hosting config is missing (this report; #10).

Important constraint for Vercel: because Vercel builds from Git, **the uncommitted Batch 5 frontend changes will not be deployed** until committed and pushed. The first staging deploy of `bb8f8bd` would not match the backend you will deploy (Batch 5 backend adds API changes, e.g. `/public/shared/{token}`, `GET /mentors/{slug}/reviews`, list limits). Deploy frontend and backend from the same approved commit.

---

## 8. Diagnosis of the current Vercel deployment

Observed (as reported by you; I could not access Vercel): `aqkhan070/talimi-code`, `main`, `bb8f8bd`; status Ready; site returns `404: NOT_FOUND`; build says "No framework detected" and finishes very fast.

Evidence-based assessment:

| # | Cause | Status | Evidence |
|---|---|---|---|
| D1 | The repo contains **no Vercel-specific configuration** and no explicit Nitro preset; the only configured target is Cloudflare. | **CONFIRMED** | `git ls-files` has no `vercel.json` or `.vercel`; `vite.config.ts` header comment; `.output/nitro.json` |
| D2 | Vercel's project is on the "Other" preset (hence "No framework detected"), so no TanStack Start/Nitro handling was applied. | **INFERRED** from the log message you quoted | The project's dashboard preset is **NOT VERIFIED** |
| D3 | With "Other", Vercel serves a static folder. The only candidate is `public/` (`favicon.png`, `robots.txt`), which has no `index.html` → `NOT_FOUND` at `/`. | **INFERRED** (strongly consistent with Ready + 404) | `public/` listing; no static `index.html` is produced by this app |
| D4 | The build was "unusually fast", meaning `vite build` very likely did not run, or ran but did not emit `.vercel/output`. A real build here compiles about 50 client chunks plus the SSR bundle and takes noticeably longer than a no-op. Likely reasons: a Build Command override or empty command, or an Output Directory override. | **INFERRED** | Cannot confirm without the log or dashboard overrides |
| D5 | Nitro would only emit `.vercel/output` if it saw `VERCEL=1` and was allowed to auto-detect, or if `NITRO_PRESET=vercel` is set. Nothing in the repo sets it. If Vercel installed with bun (because `bun.lock` exists) the dependency set also differs from the one tested locally. | **NOT VERIFIED** | Section 3.3 |
| D6 | Even if D1-D5 were fixed, a build without `VITE_API_BASE_URL` yields an app that calls `/api/v1` on the Vercel origin and fails. | **CONFIRMED by code** | `src/lib/api.ts:34-48` |
| D7 | The deployed commit predates Batch 5. | **CONFIRMED** | Section 7 |

What to check in the Vercel build log to turn the inferences into facts (read-only, no redeploy needed):
1. The first lines: "Installing dependencies…" and which tool (`npm`, `bun`, `pnpm`).
2. Whether `vite build` ran at all, and whether it printed a Nitro preset line.
3. Whether it finished with "Build Completed in /vercel/output" (Build Output API found) or with `public` as the output directory.
4. Project Settings → Build & Development: Framework Preset, Build Command, Output Directory and Root Directory overrides (any override toggle switched on is a suspect).
5. Project Settings → General: Node.js Version.

I cannot name a single "root cause" with certainty without those logs. D1 is certain, and D2-D4 together are the most probable chain.

---

## 9. Testing plan (run on staging only, after approval)

Pre-checks (before any deploy, no network side effects)
1. `npm ci` on a clean checkout of the approved commit, on Node 22 (confirms the single lockfile is consistent).
2. Local Vercel-style build: `NITRO_PRESET=vercel npm run build` (PowerShell: `$env:NITRO_PRESET="vercel"; npm run build`). Expect a `.vercel/output` folder containing `config.json`, `static/` and `functions/`. If not, stop.
3. `npm run lint` and a TypeScript check against the approved commit.

On the Vercel preview/staging URL
4. **SSR:** `curl -s https://staging.talimi.co/ | head` must return server-rendered HTML with real content and `<title>`, not an empty `<div id="root">`. Check `view-source:` and disable JavaScript once.
5. **Routing and refresh:** open then hard-refresh `/pricing`, `/mentors`, `/blog`, `/share/<token>`, `/login`, a dynamic route like `/mentors/<id>`, and an unknown path (must show the app's 404 page, not Vercel's `NOT_FOUND`). Authenticated routes (`/dashboard`, `/calendar`, `/admin`) must render after refresh once logged in.
6. **Static assets:** `/favicon.png`, `/robots.txt`, `/sitemap.xml` (must show absolute URLs after Fix 4), and a hashed `/assets/*.js` with immutable cache headers.
7. **Frontend to backend:** in DevTools → Network confirm API calls go to `https://api-staging.talimi.co/api/v1/...` (not `/api/v1` on the Vercel origin and not `api.talimi.co`). Run `grep -R "api.talimi.co" .vercel/output/static` (or the smoke script, which checks this).
8. **CORS:** preflight from `https://staging.talimi.co` to the API returns the matching `Access-Control-Allow-Origin`; from another origin it is rejected.
9. **Auth:** register, log in, refresh (token persists), log out, forgot/reset password (needs a real mail transport; with `MAIL_MAILER=log` the link only appears in the backend log), Google sign-in popup round trip (needs the staging Google client).
10. **HTTPS:** valid certificate on both hosts, HSTS present on the API, no mixed content, and `wss://` connects for Reverb (check the Network → WS tab).
11. **Realtime and uploads:** a message arrives live; a lecture upload completes (limits are set on IIS/PHP, not Vercel).
12. **Automated:** `SMOKE_BASE_URL=https://staging.talimi.co SMOKE_API_URL=https://api-staging.talimi.co/api/v1 SMOKE_EXPECT_PRODUCTION=1 node e2e/smoke/staging-smoke.mjs` (read-only GET/OPTIONS; the script lives in the untracked `e2e/smoke/`, so commit it first). Then the Playwright specs in `e2e/` pointed at staging, only against a throwaway database.
13. **Staging isolation:** the API must use the isolated staging MySQL, not production; the staging frontend must not contain production URLs, keys or Reverb credentials; the staging Google OAuth client and mail provider must be separate; `robots.txt` on staging should disallow crawlers (the current `public/robots.txt` says `Allow: /`).
14. **Rollback:** Vercel instant rollback to the previous deployment, and the backend plan in `audit/remediation/staging/rollback-plan.md`.

---

## 10. Readiness checklist

| # | Item | Status |
|---|---|---|
| 1 | Frontend is React 19 + TanStack Start SSR (not a static SPA) | **PASS** |
| 2 | Nitro with a Vercel preset available in the pinned version | **PASS** |
| 3 | Explicit Vercel preset in the repo or env | **FAIL** (none) |
| 4 | `vercel.json` / Vercel config in repo | **FAIL** (none; optional but headers missing) |
| 5 | Single lockfile / package manager | **FAIL** (npm + bun, divergent) |
| 6 | Node version pinned (>=22.12 for Vite 8) | **FAIL** (not pinned) |
| 7 | Current Vercel project settings (preset, overrides, root, Node) | **NOT VERIFIED** (no dashboard access) |
| 8 | Vercel build log shows `vite build` + Nitro output | **NOT VERIFIED** (no logs) |
| 9 | `vite build` with the Vercel preset produces `.vercel/output` | **NOT VERIFIED** (not run, by instruction) |
| 10 | Required env vars documented | **PASS** (section 6) |
| 11 | Env vars set in Vercel for staging | **NOT VERIFIED** |
| 12 | API URL fails safe if env missing | **FAIL** (silent same-origin fallback, `src/lib/api.ts`) |
| 13 | Sitemap emits valid absolute URLs | **FAIL** (`BASE_URL = ""`) |
| 14 | Frontend security and cache headers for Vercel | **FAIL** (Cloudflare `_headers` only; ignored on Vercel) |
| 15 | CORS allows only the staging origin | **FAIL until configured** (defaults include production, `*.lovable.app`, `*.talimi.co`) |
| 16 | Auth model compatible with cross-origin staging | **PASS** (bearer token, no cookies) |
| 17 | Reverb/WebSocket path on IIS | **NOT VERIFIED** (undocumented; docs assume nginx/Forge) |
| 18 | Google OAuth staging client and redirects | **BLOCKED** (external, Google Cloud setup) |
| 19 | Staging MySQL, DNS/TLS, mail transport, Gemini/Reverb credentials | **BLOCKED** (`external-blockers.md`) |
| 20 | Batch 5 merged, committed, final QA done | **BLOCKED** (131 + 346 uncommitted entries; no QA sign-off) |
| 21 | Deployed commit matches the backend commit | **FAIL** (`bb8f8bd` is pre-Batch-5) |
| 22 | Existing production and CPA Vercel projects untouched | **PASS** (nothing changed by this audit; use a new project) |
| 23 | Explicit approval to deploy | **NOT GIVEN** (per your instructions) |

**Overall: FAIL / BLOCKED. Not deployable today.**

---

## 11. Prioritised action plan

**P0: before anything else (no deployment)**
1. Finish Batch 5: merge `talimi-wt5/*` into the approved branch, run backend tests and the Playwright suite, commit, and record the final QA result. Do not rewrite history (Lovable sync).
2. Decide the package manager; remove the other lockfile (`bun.lock` + `bunfig.toml` recommended for removal).
3. Add `engines.node`, and fix the sitemap `BASE_URL`.
4. Decide the explicit Nitro preset approach (`NITRO_PRESET=vercel` env var recommended, no code change).

**P1: staging prerequisites (owner/ops)**
5. Provision staging MySQL 8, DNS/TLS, the IIS site, queue/scheduler/Reverb services on Windows, and set `CORS_ALLOWED_ORIGINS`, `FRONTEND_URL`, `REVERB_ALLOWED_ORIGINS` for `staging.talimi.co`.
6. Staging Google OAuth client, Gemini key, mail transport, Reverb credentials. Rotate the burnt CRM key.
7. Open the current Vercel deployment's build log and project settings and record the answers to the five checks in section 8 (this confirms or corrects D2-D5).

**P2: Vercel setup (after approval)**
8. Create a **new** Vercel project (not production, not CPA) with the settings in section 4 and the env vars in section 6, attached to a `staging` branch.
9. Run the local `NITRO_PRESET=vercel npm run build` check (testing step 2) before pushing.
10. Add Vercel headers (Fix 5) and set `staging` `robots.txt` to disallow.

**P3: verification and cut-over**
11. Deploy the approved commit, run the section 9 tests and the smoke script, and fix findings.
12. Only then consider the real production decision. This report does not authorise it.

**Cleanup of the failing deployment:** leave it alone for now. It is serving a 404 from a pre-Batch-5 commit and risks nothing, but do not point `staging.talimi.co` at it.

---

## Appendix: files inspected

`package.json`, `package-lock.json`, `bun.lock`, `bunfig.toml`, `vite.config.ts`, `tsconfig.json`, `.gitignore`, `.env.example`, `.env` / `.env.local` (variable names only), `components.json`, `AGENTS.md`, `DEVELOPMENT.md`, `src/server.ts`, `src/start.ts`, `src/router.tsx`, `src/lib/api.ts`, `src/lib/realtime.ts`, `src/lib/google-api.ts`, `src/routes/auth.callback.tsx`, `src/routes/mcp.ts`, `src/routes/sitemap[.]xml.ts`, `src/lib/mcp/index.ts`, `src/integrations/supabase/*`, `public/`, `.output/nitro.json`, `.output/server/wrangler.json`, `.output/public/_headers`, `node_modules/@lovable.dev/vite-tanstack-config/dist/index.js`, `node_modules/nitro/dist/_presets.mjs`, `backend/config/cors.php`, `mobile/capacitor.config.ts`, `e2e/smoke/staging-smoke.mjs`, `audit/remediation/staging/{deployment-instructions,environment-checklist,external-blockers,finding-review,release-notes-draft}.md`, `git status/log/worktree/branch/remote`.
