# Consolidated staging release plan (2026-11-13)

Scope: staging only. Nothing here touches Production, CPA or the database schema. Status is as of the live staging QA on 2026-11-13.

## A. Confirmed defects

| # | Sev | Area | Defect | Root cause | Status |
|---|---|---|---|---|---|
| 1 | P0 | Backend/data | Registration "session could not be verified" | Plans not seeded, so `/auth/me` returned 500 (`$plan->id` on null) | Fixed in `7edcc36`; plans (3), colleges (10), majors (15) seeded on staging |
| 2 | P1 | Deployment | Staging frontend is stale; logo and fixes not live | **Vercel blocks every deployment authored by GitHub user `AhmadAkramDev`**: "Git author AhmadAkramDev must have access to the project on Vercel to create deployments." Blocked: `42ad885`, `7edcc36`, `e5c0120`, `d0eb837`, and `main`. Last successful deploy: `03b347f` (author `aqkhan070`) | **Open: needs Vercel team action** |
| 3 | P1 | Frontend assets | Logo and hero images 404 | 18 `/__l5e/assets-v1/...` pointers only resolve on the original design host; no binaries in repo | Logo fallback in `7edcc36`; hero/app-icon images still need files |
| 4 | P2 | Backend | `/courses/abc`, `/folders/undefined` return 500 | `int $id` type-hint TypeError | Fixed: `898c336` (pushed as `e5c0120`, same tree) |
| 5 | P2 | Backend | `GET /study/due` returned 500 once under parallel load | Not reproduced (6/6 OK afterwards) | **Open: check staging `laravel.log`** |
| 6 | P2 | Performance | Every API call preceded by an OPTIONS preflight; calls ~1.1 s | `Access-Control-Max-Age: 0` (and slow IIS/PHP responses) | CORS fix prepared locally (uncommitted); latency is infra |
| 7 | P3 | Frontend | No X-Frame-Options, nosniff, Referrer-Policy, Permissions-Policy | Not configured | Fix prepared locally (uncommitted) |
| 8 | P3 | Infra | `X-Powered-By: PHP/8.3.36` and `ASP.NET`, `Server: Microsoft-IIS/10.0` disclosed | IIS/PHP defaults | **Open: server config** |
| 9 | P3 | Privacy | `/students` lists all active students' names with no opt-out | Intentional peer directory | Product decision |

## B. Release steps (all need approval)

1. **Vercel access (unblocks everything).** In team `eazisols-projects`, project `talimi-staging`, add GitHub user `AhmadAkramDev` as a member, **or** have `aqkhan070` author the commits (merge a PR through the GitHub web UI, or `vercel deploy` from a logged-in team member). Then redeploy `staging`.
2. Verify live: bundle hash is no longer `index-CDFkXJd-.js`; logo shows the favicon fallback; `/courses/abc` returns 404.
3. Commit and push the prepared header/CORS changes (see section C), redeploy backend and frontend.
4. Server config (IIS/PHP): `expose_php=Off`; remove `X-Powered-By` and `ASP.NET` headers in IIS. Check `laravel.log` for the `/study/due` 500.
5. Supply the real brand images (section D).
6. Provide credentials for the blocked QA areas (admin, approved mentor, AI key, Google, SMTP, Reverb, queue access).

## C. Prepared locally, uncommitted

- `backend/config/cors.php`: `max_age` from `CORS_MAX_AGE`, default 600. Test: `CorsPreflightCacheTest`.
- `frontend/src/server.ts`: security headers on every SSR response (verified on a local Vercel-preset build for HTML and 404 pages).
- `frontend/vercel.json`: same headers for static files. Whether Vercel applies `vercel.json` headers to this Build Output API deploy is **unverified until a deploy**; `server.ts` is the verified layer.

## D. Images still needed

Real Talimi files for: `talimi-new.png` (logo), `home-hero.png`, `home-summary.png`, and for `/app-icons`: `talimi-logo-full.png`, `talimi-icon-silver.png`, `talimi-icon-white-flat.png`. The other 12 pointers are unreferenced and can be deleted. No repo image is brand-correct: `hero-app-preview.jpg` is a "LectoAI" mock-up, and the iOS icon is Capacitor's default.
