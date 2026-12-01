# Frontend build blocker: Windows Application Control and lightningcss (2026-11-30)

Status: **open, waiting for an administrator decision.** No control was disabled or bypassed. Read-only diagnostics only.

## What is blocking

| Item | Value |
|---|---|
| Blocked file | `frontend\node_modules\lightningcss-win32-x64-msvc\lightningcss.win32-x64-msvc.node` |
| Package | `lightningcss-win32-x64-msvc` 1.33.0 (transitive dependency of the Tailwind/Vite toolchain) |
| Loader | `node.exe` from `C:\Users\Ahmad\AppData\Local\nvm\v22.22.3\` |
| Windows event | Microsoft-Windows-CodeIntegrity/Operational, Id 3077 (enforced) and 3033: "did not meet the Enterprise signing level requirements or violated code integrity policy" |
| Policy ID | `{0283ac0f-fff1-49ae-ada1-8a933130cad6}` |
| File signature | Not signed (Authenticode `NotSigned`), size 9,484,800 bytes |
| SHA-256 (installed copy) | `D043DF0F0675E7FFFED4CF8B8C33E28639EC9F21D445C21E7FE4985E4A9B5A91` |
| Expected integrity (package-lock) | `sha512-OlEICDx/Xl0FqSp4bry8zFnCvGpig3Gl4gCquvYwHuqJKEC1+n9NgDniFvqHGmMv1ZkqDJrDqKKSykTDX+ehuA==` (registry.npmjs.org tarball) |

Effect: `vite dev`, `vite build`, Tailwind CSS processing and therefore all Playwright suites (they start Vite) cannot run on this machine. Backend (PHP) work is unaffected.

## Authorized resolution options (owner / administrator)

**Option A: allow-list the verified file (preferred if the machine's administrator agrees).**
1. Administrator re-verifies the package: `npm ci` on a clean machine, then compare the tarball integrity with the `package-lock.json` value above and compute the SHA-256 of the extracted `.node` file; it must match the hash in the table.
2. Administrator adds a **supplemental WDAC policy** (or a file-hash rule in the existing policy `{0283ac0f-...}`, as the organisation's process requires) for that exact hash. A hash rule is scoped to this one binary; it does not weaken the policy for anything else. A hash rule must be refreshed whenever lightningcss is upgraded.
3. Re-run `node -e "require('lightningcss')"` from `frontend/` to confirm, then the regression below.

**Option B: approved isolated build/test machine or CI runner** (Linux or Windows without this policy): `npm ci`, `npm run build`, run the Playwright suite there and return the reports. No change to this machine.

I will not: disable the policy, switch the policy to audit mode, copy the binary to an exempt folder, run Node from a different path to evade the rule, or replace the dependency with an unsigned/rebuilt binary.

## After approval (exact run list)

`cd frontend && npx tsc --noEmit -p . && npx eslint src && npm run build`; `node e2e/run-all.mjs` (disposable DB); `node e2e/live/s05-realtime.mjs` after deployment; MySQL: `deploy/scripts/mysql-verify.sh` (Docker, 4 new migrations).

## Independent work continues meanwhile

Backend development and PHPUnit, TypeScript and ESLint checks do not need the blocked binary and keep running.
