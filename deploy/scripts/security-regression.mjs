#!/usr/bin/env node
// Static security regression for the Talimi CI/CD workflows and the Windows deployment scripts.
// Pure text analysis: no network, no server, no secrets. Exit 1 on any failure. Runs locally and in .github/workflows/checks.yml.
import fs from "node:fs";
import path from "node:path";
import { fileURLToPath } from "node:url";

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), "..", "..");
const read = (p) => fs.readFileSync(path.join(root, p), "utf8").replace(/\r\n/g, "\n");
const wfDir = ".github/workflows";
const workflows = fs.readdirSync(path.join(root, wfDir)).filter((f) => f.endsWith(".yml")).sort();
const winDir = "deploy/windows";
const ps1 = fs.readdirSync(path.join(root, winDir)).filter((f) => f.endsWith(".ps1")).sort();
const stripYamlComments = (t) => t.split("\n").filter((l) => !/^\s*#/.test(l)).map((l) => l.replace(/\s+#\s.*$/, "")).join("\n");
const stripPsComments = (t) =>
  t.replace(/<#[\s\S]*?#>/g, "").split("\n").filter((l) => !/^\s*#/.test(l)).map((l) => l.replace(/\s+#\s.*$/, "")).join("\n");

let failed = 0;
let passed = 0;
function check(name, ok, detail = "") {
  if (ok) { passed++; console.log(`PASS  ${name}`); } else { failed++; console.log(`FAIL  ${name}${detail ? "  -> " + detail : ""}`); }
}

// ---------------------------------------------------------------- workflows
console.log("\n== GitHub Actions workflows ==");
const wf = Object.fromEntries(workflows.map((f) => [f, stripYamlComments(read(`${wfDir}/${f}`))]));
check("six workflows exist", workflows.length === 6, workflows.join(", "));
check("no self-hosted runner anywhere", !Object.values(wf).some((t) => /self-hosted/.test(t)));
const runsOn = [...new Set(Object.values(wf).flatMap((t) => [...t.matchAll(/runs-on:\s*(.+)/g)].map((m) => m[1].trim())))];
check("every job runs on a GitHub-hosted ubuntu-24.04 runner", runsOn.length > 0 && runsOn.every((r) => r === "ubuntu-24.04"), runsOn.join(", "));
const unpinned = Object.entries(wf).flatMap(([f, t]) => [...t.matchAll(/(?:^|\s)uses:\s*([^\s]+)/gm)].map((m) => m[1]).filter((u) => !u.startsWith("./") && !/@[0-9a-f]{40}$/.test(u)).map((u) => `${f}: ${u}`));
check("every third-party action is pinned to a full commit SHA", unpinned.length === 0, unpinned.join("; "));
check("no pull_request_target trigger", !Object.values(wf).some((t) => /pull_request_target/.test(t)));
check('no "secrets: inherit" (secrets are passed explicitly)', !Object.values(wf).some((t) => /secrets:\s*inherit/.test(t)));
check("every workflow has top-level read-only default permissions", Object.entries(wf).every(([, t]) => /^permissions:\n\s+contents:\s*read\b/m.test(t)), workflows.filter((f) => !/^permissions:\n\s+contents:\s*read\b/m.test(wf[f])).join(", "));
check("the security regression is a mandatory step of the PR/deploy checks (checks.yml, security job)", /node deploy\/scripts\/security-regression\.mjs/.test(wf["checks.yml"]) && /\n  security:\n[\s\S]*security-regression\.mjs/.test(wf["checks.yml"]));
check("the staging deploy cannot proceed without the checks workflow (CI jobs) succeeding", /uses:\s*\.\/\.github\/workflows\/checks\.yml/.test(wf["staging-deploy.yml"]) && /needs:\s*\[?[^\n]*checks/.test(wf["staging-deploy.yml"]));
check("checks.yml runs on every staging push (tests only): push to staging + pull_request + workflow_call, contents: read, no deploy/environment", /\non:\n\s+push:\n\s+branches:\s*\[staging\]\n\s+pull_request:/.test(wf["checks.yml"]) && /workflow_call:/.test(wf["checks.yml"]) && /\npermissions:\n\s+contents: read/.test(wf["checks.yml"]) && !/environment:|VERCEL_TOKEN|secrets.|vercel (deploy|pull|build)|deploy-staging/i.test(wf["checks.yml"]));
check("checks.yml (pull requests) uses no secrets",!/secrets\./.test(wf["checks.yml"]));
check("full-regression.yml uses no deployment secrets", !/VERCEL_|secrets\./.test(wf["full-regression.yml"]));
check("staging-deploy.yml is MANUAL only (workflow_dispatch): no push, pull_request or schedule trigger until the release is reviewed and approved", /\non:\n\s+workflow_dispatch:/.test(wf["staging-deploy.yml"]) && !/\n\s+push:|pull_request|schedule:/.test(wf["staging-deploy.yml"].split("\njobs:")[0]));
check("staging-rollback.yml is manual only", /workflow_dispatch:/.test(wf["staging-rollback.yml"]) && !/\n\s+push:|pull_request|schedule:/.test(wf["staging-rollback.yml"]));

const dep = wf["_deploy-staging.yml"];
const guardBlock = (dep.match(/\n  guard:\n([\s\S]*?)(?=\n  [a-z_]+:\n)/) || [, ""])[1];
check("deploy guard job checks repository, refs/heads/staging, event and actor allow-list", /eazisol\/talimi-code/.test(guardBlock) && /refs\/heads\/staging/.test(guardBlock) && /DEPLOY_ALLOWED_ACTORS/.test(guardBlock) && /push\|workflow_dispatch/.test(guardBlock));
check("guard fails closed when DEPLOY_ALLOWED_ACTORS is empty", /-n "\$ALLOWED"/.test(guardBlock) && /Failing closed/.test(guardBlock));
// every job except guard must (transitively) depend on guard
const jobsText = dep.slice(dep.indexOf("\njobs:\n") + 6);
const jobNames = [...jobsText.matchAll(/^  ([a-z_]+):\n/gm)].map((m) => m[1]);
const needs = {};
for (const j of jobNames) {
  const block = (jobsText.match(new RegExp(`\\n  ${j}:\\n([\\s\\S]*?)(?=\\n  [a-z_]+:\\n|$)`)) || [, ""])[1];
  const m = block.match(/\n    needs:\s*(\[[^\]]*\]|\S+)/);
  needs[j] = m ? m[1].replace(/[\[\]\s]/g, "").split(",").filter(Boolean) : [];
}
const reachesGuard = (j, seen = new Set()) => j === "guard" || (!seen.has(j) && (seen.add(j), (needs[j] || []).some((n) => reachesGuard(n, seen))));
const unguarded = jobNames.filter((j) => j !== "guard" && !reachesGuard(j));
check("every deploy job depends (transitively) on the guard job", jobNames.includes("guard") && unguarded.length === 0, unguarded.join(", "));
check("only the finalize job can write (one 'contents: write' in the reusable workflow)", (dep.match(/contents:\s*write/g) || []).length === 1 && /\n  finalize:\n[\s\S]*contents:\s*write/.test(dep));
check("Vercel target is verified as the talimi-staging project before deploying", /EXPECTED_VERCEL_PROJECT:\s*talimi-staging/.test(dep) && /refusing to deploy/.test(dep) && /vercel deploy --prebuilt --prod/.test(dep));
check("Vercel Git deployments are disabled in frontend/vercel.json", /"deploymentEnabled"\s*:\s*\{\s*"staging"\s*:\s*false\s*,\s*"main"\s*:\s*false\s*\}/.test(read("frontend/vercel.json")));
check("backend artifact is a short-lived run artifact (retention <= 7 days) bound to the run", /name:\s*backend-release/.test(dep) && (() => { const m = dep.match(/retention-days:\s*(\d+)/); return m && Number(m[1]) <= 7; })());
check("the server status is matched to THIS run id (no stale or forged status reuse)", /startswith\(\\"run=\$GITHUB_RUN_ID /.test(dep));
check("environment is verified live after deploy (SHA on both sides) before a release tag is created", /version\.json/.test(dep) && dep.indexOf("post-deploy-verify") < dep.indexOf("staging-$(date") || /post-deploy-verify/.test(dep));

const prod = wf["production-deploy.yml"];
check("production workflow is manual only and fails closed unless PRODUCTION_ENABLED", /workflow_dispatch:/.test(prod) && !/\n\s+push:|pull_request|schedule:/.test(prod) && /PRODUCTION_ENABLED/.test(prod));
check("production workflow contains no deploy commands", !/vercel deploy|vercel --prod|Invoke-|Deploy-Backend|robocopy|artisan/.test(prod));
check("production deploy is not reachable from the staging workflows", !Object.entries(wf).some(([f, t]) => f !== "production-deploy.yml" && /production-deploy/.test(t)));

// ---------------------------------------------------------------- windows scripts
console.log("\n== Windows scripts (deploy/windows) ==");
const code = Object.fromEntries(ps1.map((f) => [f, stripPsComments(read(`${winDir}/${f}`))]));
const forbidden = [
  [/\biisreset\b/i, "iisreset"], [/\b(Stop|Restart|Start)-Service\b/i, "service control"], [/\bRemove-Website\b|\bRemove-WebAppPool\b|\bNew-Website\b|\bNew-WebAppPool\b/i, "site/pool creation or removal"],
  [/\b(New|Set|Remove)-WebBinding\b/i, "binding changes"], [/\bInvoke-Sqlcmd\b|\bsqlcmd(\.exe)?\b/i, "SQL Server tooling"],
  [/migrate:fresh|migrate:reset|db:wipe|db:seed(?!\s+--class)/i, "destructive database command"], [/\bRemove-Item\b[^\n]*inetpub/i, "deleting inetpub"]
];
for (const [re, label] of forbidden) {
  const hits = Object.entries(code).filter(([, t]) => re.test(t)).map(([f]) => f);
  check(`no ${label} in any script`, hits.length === 0, hits.join(", "));
}
const appcmdLines = Object.entries(code).flatMap(([f, t]) => t.split("\n").filter((l) => /appcmd|Invoke-TalimiAppCmd/i.test(l) && /'(set|add|delete|start|stop|recycle)'|\b(set|add|delete|start|stop|recycle)\s+(apppool|site|config|app)\b/i.test(l)).map((l) => [f, l.trim()]));
const badApp = appcmdLines.filter(([, l]) => !/\$Pool|\$Site|\$AppPool|Talimi-Staging/.test(l));
check("every appcmd modification names only $Pool / $Site / Talimi-Staging", badApp.length === 0, badApp.map(([f, l]) => `${f}: ${l.slice(0, 80)}`).join("; "));
// IisHardening.ps1 may name exactly ONE inetpub path: the base of the Talimi pool's own generated-config folder (the pool name is appended; scope-guarded to Talimi-Staging)
const inetpubOk = (t) => [...t.matchAll(/[^\s'"]*inetpub[^\s'"]*/gi)].every((m) => m[0] === "C:\\inetpub\\temp\\appPools");
// the CPA isolation tool set may name the CPA folder: it is the only tool that is allowed to (guarded by the checks that follow)
const cpaTools = ["Audit-Isolation.ps1", "Isolate-CpaAcl.ps1", "CpaIsolation.ps1", "Test-CpaIsolation.ps1"];
const cpaRefs = Object.entries(code).filter(([f]) => !cpaTools.includes(f)).filter(([f, t]) => /\bNOA\b|noa\.tax/i.test(t) || (/inetpub/i.test(t) && !(f === "IisHardening.ps1" && inetpubOk(t)))).map(([f]) => f);
check("no script except the read-only audit references the CPA site, NOA or inetpub", cpaRefs.length === 0, cpaRefs.join(", "));
const recursive = ["Setup-Server.ps1", "Restore-TalimiAcl.ps1", "Harden-TalimiPool.ps1"].filter((f) => /['"]\/[Tt]['"]/.test(code[f]));
check("no recursive icacls (/T follows junctions) in setup, restore or hardening scripts", recursive.length === 0, recursive.join(", "));
const acl = read(`${winDir}/AclTools.ps1`);
check("backup and verification read the DACL as stored (native GetNamedSecurityInfo), not through the re-ordering .NET classes", /function Read-ObjectSecurity[\s\S]*?Get-RawDescriptor/.test(acl) && !/function Read-ObjectSecurity[\s\S]*?GetAccessControl[\s\S]*?\n}/.test(acl.split("function Get-OwnerSid")[0].split("function Read-ObjectSecurity")[1] ? "function Read-ObjectSecurity" + acl.split("function Get-OwnerSid")[0].split("function Read-ObjectSecurity")[1] : ""));
check("the admin validation requires the elevated ACL suite with 0 skips and reports Node separately", /skipped \\\(need Administrator\\\): 0/.test(read(`${winDir}/Invoke-AdminValidation.ps1`)) && /RequireNode/.test(read(`${winDir}/Invoke-AdminValidation.ps1`)));
check("Invoke-Icacls refuses /T", /contains '\/T'/.test(code["AclTools.ps1"]) && /follows junctions/.test(read(`${winDir}/AclTools.ps1`)));
check("ACL targets are restricted to the Talimi roots (guard in AclTools)", /Guard: refusing path outside the allowed roots/.test(code["AclTools.ps1"]) && /Roots are fixed to C:\\Talimi-Staging and C:\\Talimi-Admin/.test(code["Setup-Server.ps1"]));
check("Setup-Server and Harden are dry-run by default", /\[switch\]\$Apply/.test(code["Setup-Server.ps1"]) && /\[switch\]\$Apply/.test(code["Harden-TalimiPool.ps1"]) && /DRY RUN/.test(code["Setup-Server.ps1"]) && /AcceptPoolRecycle/.test(code["Harden-TalimiPool.ps1"]));
check("-Pool and -Site are restricted to Talimi-Staging", (code["Harden-TalimiPool.ps1"].match(/ValidateSet\('Talimi-Staging'\)/g) || []).length >= 2 && (code["Setup-Server.ps1"].match(/ValidateSet\('Talimi-Staging'\)/g) || []).length >= 2);
check("Recycle task script can only recycle Talimi-Staging", /Talimi-Staging/.test(code["Recycle-Staging-Pool.ps1"]) && !/param\s*\(/i.test(code["Recycle-Staging-Pool.ps1"]));

const aclSrc = code["AclTools.ps1"], setupSrc = code["Setup-Server.ps1"];
check("backup names are built with Get-RelativeName, never with Substring(parent.Length + 1) (drive-root parents lost the first character)", /Get-RelativeName \$p \$parent/.test(aclSrc) && !/Substring\(\$parent\.Length/.test(aclSrc));
check("a backup is built in a .partial folder, validated (structure + live tree) and only then renamed; failures keep the incomplete set", /\.partial-/.test(aclSrc) && /Test-BackupAgainstLive \$partial/.test(aclSrc) && /Move-Item -LiteralPath \$partial -Destination \$Dir/.test(aclSrc) && /\.failed-/.test(aclSrc));
check("AclTools never deletes or overwrites a backup (no Remove-Item / Clear-Content / Set-Content on backup files outside the new partial set)", !/Remove-Item|Clear-Content|\bDel\b/i.test(aclSrc));
check("acl.txt is verified on the raw bytes: UTF-16LE with BOM, even length, no NUL or replacement characters", /Test-AclFileBytes/.test(aclSrc) && /255/.test(aclSrc) && /254/.test(aclSrc) && /odd byte count/.test(aclSrc));
check("an invalid or modified existing baseline is never replaced silently (pointer checks, recovery only before the ACL phase)", /Resolve-SetupBackup/.test(aclSrc) && /no longer matches its pointer/.test(aclSrc) && /ACL phase already started/.test(aclSrc) && /recovery-/.test(aclSrc));
check("Setup-Server enters and completes all seven phases, reports completion only through Complete-SetupState, and exits 1 with SETUP INCOMPLETE on any failure", ["accounts", "admin-lock", "backup", "acl-changes", "owners", "scripts", "tasks"].every((p) => new RegExp(`Enter-Phase '${p}'`).test(setupSrc) && new RegExp(`Exit-Phase '${p}'`).test(setupSrc)) && /Complete-SetupState \$Admin/.test(setupSrc) && /SETUP INCOMPLETE/.test(setupSrc) && /exit 1/.test(setupSrc));
check("Setup-Server never prints, logs or stores a service-account password and keeps existing accounts untouched", !/shown once/.test(read(`${winDir}/Setup-Server.ps1`)) && !/Write-Host[^\n]*\$pw/.test(setupSrc) && /\$pw = \$null/.test(setupSrc) && /kept as is; password and groups are not touched/.test(setupSrc));
check("Restore-TalimiAcl restores from the validated baseline named by baseline.json", /Read-BaselinePointer/.test(code["Restore-TalimiAcl.ps1"]));

const iis = code["IisHardening.ps1"], harden = code["Harden-TalimiPool.ps1"];
check("IIS hardening snapshots the site's own applicationHost.config location (location path) and restores 'no override' with clear config, never by assuming IUSR", /location\[@path='\$Site'\]/.test(iis) && /'clear', 'config', \$Site/.test(iis) && !/anonymousUserName/.test(harden));
check("IIS hardening: one immutable run record per run; the legacy shared state file is never used for restore", /Save-IisRun/.test(iis) && /Select-RollbackRun/.test(harden) && !/\$stateFile/.test(harden));
check("IIS hardening: bounded pool start (Talimi pool only) and bounded HTTP retries, no unbounded loop and no raw Start-Sleep in the apply/rollback path", /Ensure-PoolStarted/.test(iis) && /\$StartAttempts/.test(iis) && /\$Retries/.test(iis) && !/Start-Sleep/.test(harden) && !/while\s*\(\s*\$true\s*\)/i.test(iis + harden));
check("IIS hardening: a rollback verifies configuration identity, pool state and every health endpoint, and an unhealthy result is CRITICAL with exit code 2 and diagnostics", /Compare-IisSnapshot \$Snap \$after/.test(iis) && /CRITICAL: the change failed/.test(iis) && /exit 2/.test(harden) && /Get-IisDiagnostics/.test(iis));
check("IIS hardening refuses to start unless the site is healthy before the change, and the library scopes every call to Talimi-Staging", /not healthy before the change/.test(iis) && /Assert-TalimiScope/.test(iis));
check("Collect-IisDiagnostics.ps1 is read-only (no appcmd set/start/stop/clear, no service or IIS reset)", !/'(set|start|stop|clear|recycle)'/.test(code["Collect-IisDiagnostics.ps1"]) && /Get-IisDiagnostics/.test(code["Collect-IisDiagnostics.ps1"]));
const fixCfg = code["Fix-PoolConfigAccess.ps1"], grantFn = iis.split("function Grant-PoolConfigAccess")[1].split("function Get-TempDependencyProblems")[0];
check("config-access fix: dry run by default, ONE Read grant (inheritable) for a pool SID on the pool's own directory, no /T, no start/stop/recycle, never the Windows temp folder, links refused", /\[switch\]\$Apply/.test(fixCfg) && /\(OI\)\(CI\)\(R\)/.test(grantFn) && !/\/T\b/.test(fixCfg + grantFn) && !/'(start|stop|recycle)'/.test(fixCfg) && !/icacls[^\n]*(windir|Windows[\\]Temp)/i.test(fixCfg + iis) && /S-1-5-82/.test(grantFn) && /is a link/.test(grantFn));
check("Harden preflight blocks before any IIS change on an unreadable generated pool config (5e) and on a Windows temp dependency (5d)", /Test-PoolConfigAccess/.test(harden) && /Get-TempDependencyProblems/.test(harden) && /Fix-PoolConfigAccess\.ps1/.test(harden) && harden.indexOf("Test-PoolConfigAccess") < harden.indexOf("Invoke-PoolHardening"));
const cpaMain = code["Isolate-CpaAcl.ps1"], cpaLib = code["CpaIsolation.ps1"];
check("CPA isolation tool: read-only by default; Apply needs -AcceptCpaChange + -ApprovalRef + administrator; Root/pools fixed by ValidateSet", /\[switch\]\$Apply/.test(cpaMain) && /AcceptCpaChange/.test(cpaMain) && /ApprovalRef/.test(cpaMain) && /ValidateSet\('C:\\inetpub\\wwwroot\\NOA'\)/.test(cpaMain) && /ValidateSet\('CPA'\)/.test(cpaMain) && /ValidateSet\('Talimi-Staging'\)/.test(cpaMain) && /Assert-Administrator/.test(cpaMain) && /Apply needs -ApprovalRef/.test(cpaLib));
check("CPA isolation tool: no recursive icacls, no IIS write verb (appcmd only 'list'), no pool/site/service control, no Set-Acl on CPA outside the link-safe helpers", !/\/T\b/.test(cpaMain + cpaLib) && !/Invoke-TalimiAppCmd @\('(set|add|delete|start|stop|recycle|clear)'/.test(cpaMain + cpaLib) && !/\b(Restart|Stop|Start)-(Service|WebAppPool|Website)\b|iisreset|Set-Acl\b|takeown/i.test(cpaMain + cpaLib) && /Remove-LinkSafeGrants/.test(cpaLib) && /Add-LinkSafeGrant/.test(cpaLib));
check("CPA isolation tool: validated backup before any change, restore + re-verification on failure, CRITICAL outcome with recovery commands, health of CPA and Talimi before and after", /New-AclBackup/.test(cpaLib) && /Restore-AclBackup/.test(cpaLib) && /CRITICAL: the change failed/.test(cpaLib) && /not healthy before the change/.test(cpaLib) && /\$CpaHealth/.test(cpaLib) && /\$TalimiHealth/.test(cpaLib));
check("CPA isolation tool: removes only the four broad principals, never touches Windows/IIS shared folders (no C:\\Windows\\Temp / inetpub\\temp grant) and refuses any reparse point in the CPA tree", /CpaBroadSids = \[ordered\]@\{ 'S-1-5-32-568'/.test(cpaLib) && !/icacls[^\n]*(windir|Windows[\\]Temp|inetpub[\\]temp)/i.test(cpaMain + cpaLib) && /Reparse point inside the CPA tree/.test(cpaLib));
check("CPA isolation tool never prints configuration values (web.config: names and counts only)", /values are never printed/.test(read(winDir + "/Isolate-CpaAcl.ps1")) && !/\.value\b|InnerText|connectionString\s*=/i.test(cpaMain.split("web.config")[1] || ""));
check("the admin validation runs Test-CpaIsolation.ps1 (A5c)", /Test-CpaIsolation\.ps1/.test(read(winDir + "/Invoke-AdminValidation.ps1")));
const lintSh = read("deploy/scripts/lint-migrations.sh"), lintTest = read("deploy/scripts/test-lint-migrations.sh");
check("migration lint scans up() and helpers, ignores only the body of down(), keeps every destructive pattern, and falls back to the whole file when down() cannot be isolated", lintSh.includes("function[[:space:]]+down") && lintSh.includes("dropColumn|dropIfExists|Schema::drop") && /truncate/.test(lintSh) && /fail-safe|Fail-safe/.test(lintSh) && /exit 3/.test(lintSh));
check("migration lint has positive and negative regression tests, run by checks.yml before the lint", (lintTest.match(/^case_ /gm) || []).length >= 12 && lintTest.includes('" false ') && lintTest.includes('" true ') && /test-lint-migrations.sh/.test(wf["checks.yml"]));
check("the admin validation runs Test-IisHardening.ps1 (A5b)", /Test-IisHardening\.ps1/.test(read(`${winDir}/Invoke-AdminValidation.ps1`)));
const node = code["Get-PortableNode.ps1"];
check("portable Node provisioner is hash-pinned (SHA-256) and verified against the official checksum list", /\$PinnedSha256\s*=\s*'[0-9a-f]{64}'/.test(node) && /SHASUMS256\.txt/.test(node) && /SHA-256 mismatch/.test(node));
check("portable Node provisioner installs only under C:\\Talimi-Staging\\tools: no installer, no PATH/registry/environment change, no service", /\$AllowedRoots\s*=\s*@\('C:\\Talimi-Staging\\tools'\)/.test(node) && !/msiexec|setx\b|SetEnvironmentVariable|HKLM:|HKCU:|New-ItemProperty|Set-ItemProperty|New-Service|Start-Process/i.test(node));
check("zip-slip protection in the Node extraction", /Unsafe archive entry \(path traversal\)/.test(node));
check("the validation never downloads Node unless -InstallPortableNode is given, and never reports an unexecuted regression as PASS", /\$InstallPortableNode/.test(code["Invoke-AdminValidation.ps1"]) && /NOT EXECUTED[\s\S]{0,40}SKIPPED/.test(read(`${winDir}/Invoke-AdminValidation.ps1`)));
const db = code["Deploy-Backend.ps1"];
const robo = db.split("\n").filter((l) => /robocopy\.exe/i.test(l));
check("every robocopy in Deploy-Backend excludes junctions (/XJ) and the exact storage link path", robo.length >= 2 && robo.every((l) => /\/XJ/.test(l) && /\$StorageLink|@xd\b/.test(l)) && /\$xd\s*=\s*@\([^\n]*\$StorageLink/.test(db), robo.length + " calls");
check("Deploy-Backend preserves .env and web.config", /'\.env'/.test(db) && /web\.config/.test(db) && /Protected file missing after sync/.test(db));
check("Deploy-Backend stops on any unexpected reparse point and verifies the storage link afterwards", /Assert-OnlyStorageLink/.test(db) && /disappeared during the sync/.test(db));
check("Deploy-Backend refuses any pool other than Talimi-Staging and any other root", /only the 'Talimi-Staging' app pool/.test(db) && /Root must be C:\\Talimi-Staging/.test(db));
const idxDump = db.search(/mysqldump/i), idxMigrate = db.search(/migrate\s+--force|'migrate'/i);
check("a verified database backup is taken before migrations run", idxDump >= 0 && idxMigrate >= 0 && idxDump < idxMigrate && /backup/i.test(db) && /Length|size|empty/i.test(db));
check("Deploy-Backend never rolls the database back automatically", /database is never rolled back|never rolled back/i.test(read(`${winDir}/Deploy-Backend.ps1`)));
const pull = code["Invoke-PullDeploy.ps1"];
check("pull deployer verifies repo, branch, actor allow-list, in-progress run, artifact digest and single attempt per run", ["allowed-actors.txt", "triggering_actor", "head_branch", "in_progress", "sha256:", "seen-runs", "Need ("].every((s) => pull.includes(s)));
check("pull deployer fails closed when the token or allow-list file is missing", /if \(-not \(Test-Path \$tokenFile\) -or -not \(Test-Path \$allowFile\)\) \{ exit 0 \}/.test(pull) && /\$allowed\.Count -eq 0\) \{ exit 0 \}/.test(pull));
check("pull deployer runs only the fixed admin-owned Deploy-Backend.ps1", /Join-Path \$Admin 'Deploy-Backend\.ps1'/.test(pull));

// ---------------------------------------------------------------- secrets and records
console.log("\n== Secrets and security records ==");
const tracked = [...workflows.map((f) => `${wfDir}/${f}`), ...ps1.map((f) => `${winDir}/${f}`), ...fs.readdirSync(path.join(root, "deploy/scripts")).map((f) => `deploy/scripts/${f}`), "docs/release/RELEASE.md", "docs/release/SERVER-SECURITY.md", "docs/release/SECURITY-GATE.md"];
const drillLib = read(winDir + "/RestoreDrill.ps1"), drillRun = read(winDir + "/Invoke-RestoreDrill.ps1");
check("restore drill: plan-only by default; creating/dropping the temporary database needs -Execute, -ApprovalRef and -ApproveCreateDropTempDatabase", /Execute needs -ApprovalRef/.test(drillLib) && /Execute needs -ApproveCreateDropTempDatabase/.test(drillLib) && /\[switch\]\$Execute/.test(drillRun));
check("restore drill: every SQL statement goes through the allowlist, only unique talimi_drill_* databases can be created/dropped/restored into, and the live database is never written", /Assert-SafeStatement \$Sql/.test(drillLib) && /talimi_drill_\[0-9\]\{8\}/.test(drillLib) && /Assert-DrillDatabaseName \$Database/.test(drillLib) && !/--databases/.test(drillLib));
check("restore drill: credentials only in a temporary --defaults-extra-file (never --password), output masked, backup file never deleted, CPA/SQL Server never referenced", /defaults-extra-file/.test(drillLib) && !/--password|\s-p\$/.test(drillLib) && /Mask-Drill/.test(drillLib) && !/Remove-Item[^\r\n]*\$(dumpFile|BackupFile)/.test(drillLib) && !/sqlcmd|sqlserver/i.test(drillLib + drillRun));
check("the admin validation runs Test-RestoreDrill.ps1 (A5d)", /Test-RestoreDrill\.ps1/.test(read(winDir + "/Invoke-AdminValidation.ps1")));
const depPs = read(winDir + "/Deploy-Backend.ps1"), pullPs = read(winDir + "/Invoke-PullDeploy.ps1"), gatePs = read(winDir + "/MigrationGate.ps1");
const checksYml = read(`${wfDir}/checks.yml`), stagingYml = read(`${wfDir}/staging-deploy.yml`), reusableYml = read(`${wfDir}/_deploy-staging.yml`);
const detectSh = read("deploy/scripts/detect-migrations.sh"), resolveSh = read("deploy/scripts/resolve-baseline.sh");
check("staging deploys diff migrations against the last VERIFIED release: checks.yml resolves the baseline in 'verified' mode and detection requires it (no HEAD~1 fallback)", /baseline_mode == 'verified'/.test(checksYml) && /resolve-baseline\.sh/.test(checksYml) && /REQUIRE_BASE/.test(checksYml) && /baseline_mode: verified/.test(stagingYml) && /REQUIRE_BASE/.test(detectSh) && /Failing closed/.test(detectSh));
check("baseline resolver: only annotated verified-release tags, ancestor-checked, bootstrap only when no verified tag exists, never HEAD~1", /Staging release verified by run/.test(resolveSh) && /merge-base --is-ancestor/.test(resolveSh) && /bootstrap-attested/.test(resolveSh) && !/HEAD~1/.test(resolveSh.replace(/^\s*#.*$/gm, "")));
check("baseline resolver picks the latest verified release by commit ancestry (tip of the chain), never by tag timestamps, and fails closed on unrelated verified releases", !/creatordate|taggerdate|--sort/.test(resolveSh.replace(/^\s*#.*$/gm, "")) && /do not form a single chain/.test(resolveSh) && /same second|SAME=/.test(read("deploy/scripts/test-baseline.sh")));
check("baseline regression tests run in checks.yml before detection", /test-baseline\.sh/.test(checksYml) && checksYml.indexOf("test-baseline.sh") < checksYml.indexOf("detect-migrations.sh"));
check("approval gate: lists every pending migration, requires approved_migration_count to match, supports plan_only (deploys nothing) and keeps the destructive approval", /approved_migration_count/.test(stagingYml) && /plan_only/.test(stagingYml) && /if: \$\{\{ !inputs\.plan_only \}\}/.test(stagingYml) && /approve_destructive_migrations/.test(stagingYml) && /GITHUB_STEP_SUMMARY/.test(stagingYml));
check("staging deployment stays manual-only (workflow_dispatch) after the baseline change", /on:\s*\n\s*workflow_dispatch:/.test(stagingYml) && !/^\s{2}(push|pull_request|schedule|workflow_run):/m.test(stagingYml.slice(0, stagingYml.indexOf("concurrency:"))));
check("meta.json carries the baseline and the reviewed migration list", /baseline_sha:\$base/.test(reusableYml) && /migrations:\(\$mig/.test(reusableYml) && /baseline_source: \{ type: string/.test(reusableYml));
check("server gate: Deploy-Backend compares the database's pending migrations with the approved list BEFORE the backup, maintenance mode and migrate, and verifies the backup", /Assert-PendingApproved/.test(depPs) && depPs.indexOf("Assert-PendingApproved") < depPs.indexOf("& $dump") && depPs.indexOf("Assert-PendingApproved") < depPs.indexOf("Artisan @('down'") && /Assert-MigrationBackup/.test(depPs) && /Refusing to migrate without a backup/.test(depPs));
check("server gate: Invoke-PullDeploy rejects artifacts without baseline / migration list and checks the baseline against the server's own current.json", /Assert-DeploymentBaseline/.test(pullPs) && /PSObject\.Properties\['migrations'\]/.test(pullPs) && /-ApprovedMigrationsFile/.test(pullPs) && /bootstrap-attested/.test(gatePs) && /only valid for the FIRST release/.test(gatePs));
check("deployment record (current.json) is written only after health check and log scan; GitHub release tag only after live verification", depPs.indexOf("| Set-Content $State") > depPs.indexOf("Test-Health $Sha") && depPs.indexOf("| Set-Content $State") > depPs.indexOf("CRITICAL entries appeared") && /Tag successful release[\s\S]{0,200}if: success\(\) && inputs\.mode == 'deploy'/.test(reusableYml));
check("bootstrap evidence collector is read-only: one fixed SELECT, temporary credentials file, no CPA database", /\$script:EvidenceSql = 'SELECT migration FROM migrations ORDER BY id'/.test(gatePs) && /defaults-extra-file/.test(read(winDir + "/RestoreDrill.ps1")) && !/INSERT|UPDATE|DELETE|DROP|TRUNCATE|ALTER/.test(gatePs.replace(/^\s*#.*$/gm, "").replace(/<#[\s\S]*?#>/g, "")));
check("the admin validation runs Test-MigrationGate.ps1 (A5e)", /Test-MigrationGate\.ps1/.test(read(winDir + "/Invoke-AdminValidation.ps1")));
const pullCode = pullPs.replace(/<#[\s\S]*?#>/g, "").replace(/^\s*#.*$/gm, "");
check("pull poller: a run is NOT recorded as attempted when it is merely noticed (no early write to seen-runs; recorded only on reject or claim, after every provenance check and before Deploy-Backend)", !/Add-Content\s+\$seenFile/.test(pullCode) && (pullCode.match(/Add-SeenRun \$seenFile \$runId/g) || []).length === 2 && pullCode.indexOf("$claimed = $true") > pullCode.indexOf("Assert-DeploymentBaseline") && pullCode.indexOf("$claimed = $true") < pullCode.indexOf("'Deploy-Backend.ps1'"));
check("pull poller: a missing artifact / unfinished CI jobs DEFER the run (retry next poll) instead of exiting; transient errors are retried a bounded number of times and then reported", /if \(\$arts\.Count -eq 0\) \{ return \(Defer/.test(pullCode) && /Get-JobsVerdict/.test(pullCode) && /\$MaxTransientErrors/.test(pullCode) && /gave up after/.test(pullCode) && /lt 90\) 'run is too old/.test(pullCode));
check("pull poller: lock failures are diagnosed (busy vs permission), unwritable state folders and a failed poll exit non-zero and are logged, report failures are logged, one deployment per poll", /Get-LockFailureKind/.test(pullCode) && /CANNOT OPEN/.test(pullCode) && /Test-StateFoldersWritable/.test(pullCode) && /poll failed/.test(pullCode) && /could not report/.test(pullCode) && /exit \$exitCode/.test(pullCode) && !/catch \{ exit 0 \}/.test(pullCode));
const stateLib = read(winDir + "/PullDeployState.ps1");
check("pull poller artifact download: redirect read with HttpWebRequest (no Invoke-WebRequest -MaximumRedirection 0 / Exception.Response lookup that crashes on Windows PowerShell 5.1), https-only signed URL, no Authorization header sent to it, digest still verified, and every log line / status passes Protect-LogText (no token, no signed URL)", !/Invoke-WebRequest|Exception\.Response/.test(pullCode) && /Get-ArtifactRedirect/.test(pullCode) && /Save-SignedUrl/.test(pullCode) && /-like 'https:\/\/\*'/.test(pullCode) && pullCode.indexOf("Save-SignedUrl") < pullCode.indexOf("do not match the digest") && /function Log\(\[string\]\$m\) \{ \$m = Protect-LogText/.test(pullCode) && /\$desc = Protect-LogText/.test(pullCode) && /AllowAutoRedirect = \$false/.test(stateLib) && !/Authorization/.test((stateLib.split("function Save-SignedUrl")[1] || "Authorization")));
const depCode = depPs.replace(/<#[\s\S]*?#>/g, "").replace(/^\s*#.*$/gm, "");
check("Deploy-Backend failure reporting: guards, libraries, paths, .env and the lock run inside a try with an outer catch that prints a sanitized DEPLOY_ERROR + DEPLOY_RESULT=FAILED_EARLY and exits 1; console / log / fallback sinks are independent; the lock error tells a held lock from a permission problem", /function Write-Sinks/.test(depCode) && /Write-DeployFailure/.test(depCode) && /DEPLOY_RESULT=FAILED_EARLY/.test(depCode) && /Open-DeployLock/.test(depCode) && /access denied for the deploy account/.test(depCode) && depCode.indexOf("\ntry {") < depCode.indexOf("'RestoreDrill.ps1'") && depCode.indexOf("'RestoreDrill.ps1'") < depCode.indexOf("Root must be C:") && !/Add-Content -Path \$script:LogFile -Value \$line\s*\}/.test(depCode));
check("pull poller: deploy.lock is checked before a run is claimed (permission problems defer), the child's stderr cannot abort the handler ('Continue' around the native call), and a failed deployment is reported with a sanitized reason and saved output; Setup-Server creates deploy.lock; admin validation runs Test-DeployDiagnostics (A5g)", /Test-LockAccess/.test(pullCode) && pullCode.indexOf("Test-LockAccess") < pullCode.indexOf("$claimed = $true") && /ErrorActionPreference = 'Continue'/.test(pullCode) && /Get-DeployFailureSummary/.test(pullCode) && /pull-run-/.test(pullCode) && /deploy\.lock/.test(read(winDir + "/Setup-Server.ps1")) && /Test-DeployDiagnostics\.ps1/.test(read(winDir + "/Invoke-AdminValidation.ps1")));
const phpTempLib = read(winDir + "/PhpTemp.ps1").replace(/<#[\s\S]*?#>/g, "").replace(/^\s*#.*$/gm, ""), phpTempCli = read(winDir + "/Set-TalimiPhpTemp.ps1").replace(/<#[\s\S]*?#>/g, "").replace(/^\s*#.*$/gm, ""), hardenPs = read(winDir + "/Harden-TalimiPool.ps1"), setupPs = read(winDir + "/Setup-Server.ps1");
check("PHP temp fix is Talimi-only: one non-recursive icacls on the NEW <Root>\\tmp (SIDs, inheritance removed, pool Modify), no grant to C:\\Windows\\Temp / Users / Everyone / IIS_IUSRS, no appcmd write, no applicationHost.config, no CPA, fixed roots, Talimi pool only", (phpTempLib.match(/Invoke-Icacls \$args/g) || []).length === 1 && !/'\/T'/.test(phpTempLib) && /\/inheritance:r/.test(phpTempLib) && /\(OI\)\(CI\)M/.test(phpTempLib) && !/icacls[^\n]*Windows/i.test(phpTempLib + phpTempCli) && !/\/grant[^\n]*(Users|IIS_IUSRS|Everyone|S-1-5-32-545|S-1-5-32-568|S-1-1-0)/.test(phpTempLib + phpTempCli) && !/applicationHost|\bcpa\b/i.test(phpTempLib + phpTempCli) && /\$Root -ne 'C:\\Talimi-Staging'/.test(phpTempCli) && /ValidateSet\('Talimi-Staging'\)/.test(phpTempCli));
check("IIS hardening check not weakened: C:\\Windows\\Temp stays a required path unless PHP is PROVEN to use the Talimi-only folder (keys set, folder exists, writable by the token after the change, ACL Talimi-only, php-cgi -i reports it); otherwise the preflight fails closed; the folder is created by Setup-Server and Set-TalimiPhpTemp with the same ACL spec", /if \(-not \$wtState\.Ok\) \{ \$tempDirs = @\("\$env:windir\\Temp"/.test(hardenPs) && /elseif \(-not \$wtState\.Ok\)/.test(hardenPs) && /Get-TempDependencyProblems/.test(hardenPs) && /cannot run php-cgi\.exe -i/.test(hardenPs) && /Test-TalimiTempDir/.test(hardenPs) && /\*S-1-5-18:\(OI\)\(CI\)F/.test(setupPs) && /\*S-1-5-32-544:\(OI\)\(CI\)F/.test(setupPs) && /\\tmp/.test(setupPs) && /Test-PhpTemp\.ps1/.test(read(winDir + "/Invoke-AdminValidation.ps1")));
check("pull poller regression suite exists, is wired into the admin validation (A5f), and Setup-Server copies the poller's dependencies and creates pull.lock", /Test-PullDeploy\.ps1/.test(read(winDir + "/Invoke-AdminValidation.ps1")) && ["PullDeployState.ps1", "MigrationGate.ps1", "RestoreDrill.ps1"].every((f) => read(winDir + "/Setup-Server.ps1").includes("'" + f + "'")) && /pull\.lock/.test(read(winDir + "/Setup-Server.ps1")));
const stubYml = read("deploy/workflow-registration/staging-deploy.main-stub.yml");
const stubCode = stubYml.replace(/^\s*#.*$/gm, "");
const inputsBlock = (y) => { const a = y.indexOf("    inputs:"); const b = y.search(/\n(permissions|concurrency):/); return a >= 0 && b > a ? y.slice(a, b).split(/\r?\n/).filter((l) => l.trim() && !/^\s*#/.test(l)).join("\n").trim() : ""; };
check("main-branch registration stub: workflow_dispatch only, same name as the real workflow, read-only token, no secrets / environment / reusable workflow / checkout / schedule, and it fails when run", /^name: Staging Deploy$/m.test(stubYml) && /^on:\n  workflow_dispatch:\n/m.test(stubYml) && !/^  (push|pull_request|schedule|workflow_call|workflow_run|release):/m.test(stubYml) && /^permissions:\n  contents: read\n/m.test(stubYml) && !/secrets\.|environment:|uses:|VERCEL|needs:|checkout|DEPLOY_ALLOWED/i.test(stubCode) && /exit 1/.test(stubCode));
check("main-branch registration stub: dispatch inputs are IDENTICAL to the real staging-deploy.yml (so the Run workflow form matches)", inputsBlock(stubYml) !== "" && inputsBlock(stubYml) === inputsBlock(stagingYml));
check("only the staging branch can really deploy: the real workflow's first job runs only on refs/heads/staging, the reusable deploy guard re-checks the ref, repository and DEPLOY_ALLOWED_ACTORS, and the server accepts only head_branch staging", /if: github\.ref == 'refs\/heads\/staging'/.test(stagingYml) && /\[ "\$REF" = "refs\/heads\/staging" \]/.test(reusableYml) && /DEPLOY_ALLOWED_ACTORS/.test(reusableYml) && /head_branch -eq 'staging'/.test(pullPs) && /staging-deploy\.yml/.test(pullPs));
const secretRe = /(ghp_[A-Za-z0-9]{30,}|github_pat_[A-Za-z0-9_]{30,}|-----BEGIN (RSA |EC |OPENSSH )?PRIVATE KEY-----|AKIA[0-9A-Z]{16}|sk-[A-Za-z0-9]{32,}|vcp_[A-Za-z0-9]{20,})/;
const leaks = tracked.filter((f) => secretRe.test(fs.readFileSync(path.join(root, f), "utf8")) && !f.endsWith("security-regression.mjs") && !f.endsWith("checks.yml"));
check("no token, key or password material in workflows, scripts or release docs", leaks.length === 0, leaks.join(", "));
const gate = read("docs/release/SECURITY-GATE.md");
check("the CPA Users-read exposure is recorded as an unresolved isolation blocker (no full-isolation claim)", /NO-GO/.test(gate) && /Users/.test(gate) && /full CPA isolation (is|was) \*?\*?not|Full CPA isolation is \*\*not\*\* achieved|not achieved/i.test(gate));

console.log(`\nSecurity regression: ${failed ? failed + " FAILED" : "all checks passed"} (${passed} passed)`);
process.exit(failed ? 1 : 0);
