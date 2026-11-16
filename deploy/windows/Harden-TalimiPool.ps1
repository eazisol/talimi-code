<#
.SYNOPSIS
  Talimi-ONLY IIS hardening: stop IIS from adding BUILTIN\IIS_IUSRS to the Talimi-Staging worker-process token
  (processModel.manualGroupMembership = true), after proving Talimi keeps every permission it needs.
  DEFAULT IS A DRY RUN: read-only preflight + the exact commands. Nothing changes unless -Apply is passed.

.DESCRIPTION
  Scope guard: the only IIS objects touched are the application pool 'Talimi-Staging' and (optional switch) the anonymous
  authentication identity of the SITE 'Talimi-Staging'. No CPA site, pool, binding, certificate, file ACL or database is read
  for change, and no file ACL is changed by this script at all. All appcmd calls name Talimi-Staging explicitly.
  The preflight REFUSES to continue if any other site/application uses the Talimi-Staging pool.

  What changes (only with -Apply -AcceptPoolRecycle):
    1. appcmd set apppool "Talimi-Staging" /processModel.manualGroupMembership:true
       Effect: the pool's worker token no longer contains BUILTIN\IIS_IUSRS automatically. Anything granted to IIS_IUSRS
       (for CPA: Full control on its folder) stops applying to the Talimi pool identity. The pool still holds Users /
       Everyone / Authenticated Users, so the Users-read exposure of CPA files REMAINS.
       IIS recycles the Talimi-Staging pool automatically when pool settings change (brief restart of Talimi only).
    2. (-AnonymousUsesPool) set the Talimi SITE's anonymous authentication identity to the pool identity instead of IUSR.
       Needed only if the preflight shows php-cgi.exe running as IUSR: IUSR is a member of IIS_IUSRS, so otherwise PHP
       would keep IIS_IUSRS rights no matter how the pool is configured.
  Before changing anything the script records the current values in C:\Talimi-Admin\iis-backup\pool-hardening-state.json and
  exports the Talimi pool/site config. After the change it recycles nothing itself, checks /up and /api/v1/plans, and
  (unless -NoAutoRollback) reverts automatically if they fail.

  -Rollback restores the recorded values (manualGroupMembership and, if changed, the anonymous identity). It recycles the Talimi pool.

.EXAMPLE
  .\Harden-TalimiPool.ps1                                   # dry run + preflight, changes nothing
  .\Harden-TalimiPool.ps1 -Apply -AcceptPoolRecycle         # admin, after review
  .\Harden-TalimiPool.ps1 -Rollback -AcceptPoolRecycle      # undo
#>
[CmdletBinding()]
param(
  [switch]$Apply,
  [switch]$Rollback,
  [switch]$AcceptPoolRecycle,
  [switch]$AnonymousUsesPool,
  [switch]$NoAutoRollback,
  [ValidateSet('Talimi-Staging')][string]$Pool = 'Talimi-Staging',
  [string]$Site = 'Talimi-Staging',
  [string]$Root = 'C:\Talimi-Staging',
  [string]$Admin = 'C:\Talimi-Admin',
  [string]$ApiUrl = 'https://api-staging.talimi.co'
)
$ErrorActionPreference = 'Stop'
if ($Root -ne 'C:\Talimi-Staging' -or $Admin -ne 'C:\Talimi-Admin') { throw 'Roots are fixed to C:\Talimi-Staging and C:\Talimi-Admin.' }
$appcmd = Join-Path $env:windir 'system32\inetsrv\appcmd.exe'
if (-not (Test-Path $appcmd)) { throw 'appcmd.exe not found. Run this on the IIS server.' }
$B = "$Root\source\backend"
$stateDir = "$Admin\iis-backup"; $stateFile = "$stateDir\pool-hardening-state.json"
function Ac([string[]]$a) { $o = & $appcmd @a 2>&1 | Out-String; if ($LASTEXITCODE -ne 0) { throw "appcmd $($a -join ' ') failed: $o" }; $o.Trim() }
function Setting([string]$attr) { try { Ac @('list', 'apppool', $Pool, "/text:$attr") } catch { $null } }
function Admin-Check { if (-not ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole('Administrators')) { throw 'Run as Administrator.' } }

# ---------------- model of what the pool can do (no IIS_IUSRS) ----------------
$WRITE = [long](0x2 -bor 0x4 -bor 0x10 -bor 0x40 -bor 0x100 -bor 0x10000 -bor 0x40000 -bor 0x80000); $READ = [long](0x1 -bor 0x8 -bor 0x80)
function Bits($ace) { $r = [long][uint32]([int]$ace.FileSystemRights -band 0xFFFFFFFF); if ($r -band 0x10000000) { $r = $r -bor $WRITE -bor $READ }; if ($r -band 0x40000000) { $r = $r -bor $WRITE }; if ($r -band 0x80000000) { $r = $r -bor $READ }; $r }
function Eff([string]$p, [string[]]$sids) {
  $a = [long]0; $d = [long]0
  foreach ($ace in (Get-Acl -LiteralPath $p).Access) {
    $s = $null; try { $s = $ace.IdentityReference.Translate([Security.Principal.SecurityIdentifier]).Value } catch { }
    if ($s -and $sids -contains $s) { if ($ace.AccessControlType -eq 'Allow') { $a = $a -bor (Bits $ace) } else { $d = $d -bor (Bits $ace) } }
  }
  $a -band (-bnot $d)
}

Write-Host ($(if ($Rollback) { '*** ROLLBACK ***' } elseif ($Apply) { '*** APPLYING ***' } else { '*** DRY RUN / PREFLIGHT: read-only, nothing is changed ***' })) -ForegroundColor Yellow

# ---------------- ROLLBACK ----------------
if ($Rollback) {
  Admin-Check
  if (-not $AcceptPoolRecycle) { throw 'Rollback recycles the Talimi pool. Re-run with -AcceptPoolRecycle.' }
  if (-not (Test-Path $stateFile)) { throw "No state file at $stateFile; nothing to restore. Manual: appcmd set apppool `"$Pool`" /processModel.manualGroupMembership:false" }
  $st = Get-Content $stateFile -Raw | ConvertFrom-Json
  Ac @('set', 'apppool', $Pool, "/processModel.manualGroupMembership:$($st.manualGroupMembership)") | Out-Null
  Write-Host "manualGroupMembership restored to $($st.manualGroupMembership)"
  if ($st.anonymousChanged) {
    Ac @('set', 'config', $Site, '-section:system.webServer/security/authentication/anonymousAuthentication', "/userName:$($st.anonymousUserName)", '/commit:apphost') | Out-Null
    Write-Host "Site '$Site' anonymous identity restored to '$($st.anonymousUserName)'"
  }
  exit 0
}

# ---------------- PREFLIGHT (read-only) ----------------
Write-Host "`n== 1. Pool identity ==" -ForegroundColor Cyan
$idType = Setting 'processModel.identityType'; $mgm = Setting 'processModel.manualGroupMembership'
Write-Host "Pool '$Pool': identityType=$idType manualGroupMembership=$mgm"
if ($idType -ne 'ApplicationPoolIdentity') { throw 'Refusing: identityType is not ApplicationPoolIdentity.' }
if ($mgm -eq 'true') { Write-Host 'Already true. Nothing to do.' -ForegroundColor Green; exit 0 }

Write-Host "`n== 2. Nothing else may use this pool ==" -ForegroundColor Cyan
$apps = @(Ac @('list', 'app', "/apppool.name:$Pool", '/text:app.name') -split "`r?`n" | Where-Object { $_ })
$apps | ForEach-Object { Write-Host "  app: $_" }
$foreign = @($apps | Where-Object { $_ -notlike "$Site/*" -and $_ -ne $Site })
if ($foreign.Count) { throw "Refusing: other applications use pool '$Pool': $($foreign -join ', ')" }

Write-Host "`n== 3. Which identity runs PHP? (decides whether the pool setting is enough) ==" -ForegroundColor Cyan
$procs = @(Get-CimInstance Win32_Process -Filter "Name='php-cgi.exe' or Name='php.exe'" -ErrorAction SilentlyContinue | Where-Object { $_.ExecutablePath -like "$Root\*" })
$phpUsers = @()
foreach ($p in $procs) { $o = Invoke-CimMethod -InputObject $p -MethodName GetOwner; $u = "$($o.Domain)\$($o.User)"; $phpUsers += $u; Write-Host ("  pid {0} {1} owner={2}" -f $p.ProcessId, $p.ExecutablePath, $u) }
if (-not $procs.Count) { Write-Host '  No Talimi php-cgi.exe is running now. Send one request to the API (GET /up), then re-run the preflight.' -ForegroundColor Yellow }
$anon = Ac @('list', 'config', $Site, '-section:system.webServer/security/authentication/anonymousAuthentication')
$anonUser = if ($anon -match 'userName="([^"]*)"') { $Matches[1] } else { '' }
Write-Host "  Site anonymous authentication identity: '$anonUser'  (empty = the pool identity; IUSR = built-in account that IS a member of IIS_IUSRS)"
$fcgi = Ac @('list', 'config', '-section:system.webServer/fastCgi')
Write-Host '  fastCgi entries (read-only):'; ($fcgi -split "`r?`n" | Where-Object { $_ -match 'fullPath|impersonate' } | ForEach-Object { '    ' + $_.Trim() })
$needAnon = ($anonUser -ne '') -or ($phpUsers | Where-Object { $_ -match 'IUSR' })
if ($needAnon -and -not $AnonymousUsesPool) {
  Write-Host "  !! PHP can run as IUSR (member of IIS_IUSRS). manualGroupMembership alone will NOT remove IIS_IUSRS rights from PHP. Add -AnonymousUsesPool (Talimi site only)." -ForegroundColor Red
}

Write-Host "`n== 4. Required Talimi permissions without IIS_IUSRS (model) ==" -ForegroundColor Cyan
$poolSid = try { (New-Object Security.Principal.NTAccount("IIS APPPOOL\$Pool")).Translate([Security.Principal.SecurityIdentifier]).Value } catch { $null }
$tok = @('S-1-1-0', 'S-1-5-32-545', 'S-1-5-11'); if ($poolSid) { $tok += $poolSid } else { Write-Host '  pool SID not resolvable: run on the server' -ForegroundColor Yellow }
$need = @(
  @{ P = $Root;                       R = 'R'; Why = 'traverse Talimi tree' },
  @{ P = "$Root\php83\php-cgi.exe";   R = 'R'; Why = 'start PHP (FastCGI)' },
  @{ P = "$Root\php83\php.ini";       R = 'R'; Why = 'PHP configuration' },
  @{ P = "$Root\php83\ext";           R = 'R'; Why = 'PHP extensions' },
  @{ P = "$B\public";                 R = 'R'; Why = 'front controller + static files' },
  @{ P = "$B\public\web.config";      R = 'R'; Why = 'IIS URL Rewrite / FastCGI mapping' },
  @{ P = "$B\vendor";                 R = 'R'; Why = 'Composer dependencies' },
  @{ P = "$B\.env";                   R = 'R'; Why = 'application secrets' },
  @{ P = "$B\storage";                R = 'W'; Why = 'logs, cache, sessions, uploads' },
  @{ P = "$B\bootstrap\cache";        R = 'W'; Why = 'framework cache' }
)
$bad = 0
foreach ($n in $need) {
  if (-not (Test-Path $n.P)) { Write-Host ("  MISSING  {0}" -f $n.P) -ForegroundColor Yellow; continue }
  $bits = Eff $n.P $tok
  $ok = if ($n.R -eq 'W') { ($bits -band $WRITE) -ne 0 -and ($bits -band $READ) -ne 0 } else { ($bits -band $READ) -ne 0 }
  if (-not $ok) { $bad++ }
  Write-Host ("  {0,-8} {1,-48} {2}" -f $(if ($ok) { 'OK' } else { 'MISSING' }), $n.P, $n.Why) -ForegroundColor $(if ($ok) { 'Green' } else { 'Red' })
}
$codeW = if (Test-Path "$B\app") { (Eff "$B\app" $tok) -band $WRITE } else { 0 }
Write-Host ("  {0,-8} {1,-48} pool must NOT be able to change code" -f $(if ($codeW) { 'WRITE!' } else { 'OK' }), "$B\app") -ForegroundColor $(if ($codeW) { 'Red' } else { 'Green' })
if ($bad) { Write-Host "`n$bad required permission(s) missing for the pool identity without IIS_IUSRS. Fix with Setup-Server.ps1 (Talimi tree only) BEFORE applying." -ForegroundColor Red }

Write-Host "`n== 5. Commands that -Apply would run (Talimi only) ==" -ForegroundColor Cyan
Write-Host "  appcmd list apppool `"$Pool`" /config /xml        > $stateDir\apppool-before.xml        (export)"
Write-Host "  appcmd set apppool `"$Pool`" /processModel.manualGroupMembership:true"
if ($AnonymousUsesPool -or $needAnon) { Write-Host "  appcmd set config `"$Site`" -section:system.webServer/security/authentication/anonymousAuthentication /userName:`"`" /commit:apphost   (only with -AnonymousUsesPool)" }
Write-Host "  health: GET $ApiUrl/up and /api/v1/plans; automatic revert on failure"
Write-Host "  rollback: .\Harden-TalimiPool.ps1 -Rollback -AcceptPoolRecycle   (or: appcmd set apppool `"$Pool`" /processModel.manualGroupMembership:false)"

if (-not $Apply) { Write-Host "`nDry run finished. Changes: none." -ForegroundColor Green; exit 0 }

# ---------------- APPLY ----------------
Admin-Check
if (-not $AcceptPoolRecycle) { throw 'This recycles the Talimi-Staging pool (brief restart of Talimi only). Re-run with -AcceptPoolRecycle.' }
if ($bad) { throw 'Required permissions missing (see preflight). Not applying.' }
if ($needAnon -and -not $AnonymousUsesPool) { throw 'PHP may run as IUSR, which keeps IIS_IUSRS rights. Re-run with -AnonymousUsesPool, or accept this explicitly by fixing the cause first.' }
New-Item -ItemType Directory -Force -Path $stateDir | Out-Null
Ac @('list', 'apppool', $Pool, '/config', '/xml') | Set-Content "$stateDir\apppool-before.xml" -Encoding utf8
Ac @('list', 'config', $Site, '-section:system.webServer/security/authentication/anonymousAuthentication') | Set-Content "$stateDir\anonymous-before.txt" -Encoding utf8
$state = [ordered]@{ at = (Get-Date -Format s); pool = $Pool; manualGroupMembership = $mgm; anonymousChanged = [bool]($AnonymousUsesPool -and $anonUser -ne ''); anonymousUserName = $anonUser }
$state | ConvertTo-Json | Set-Content $stateFile -Encoding ascii

function Revert { & $PSCommandPath -Rollback -AcceptPoolRecycle }
try {
  if ($AnonymousUsesPool -and $anonUser -ne '') { Ac @('set', 'config', $Site, '-section:system.webServer/security/authentication/anonymousAuthentication', '/userName:', '/commit:apphost') | Out-Null }
  Ac @('set', 'apppool', $Pool, '/processModel.manualGroupMembership:true') | Out-Null
  Write-Host 'Applied. IIS recycles the Talimi pool; waiting for it to come back...' -ForegroundColor Yellow
  Start-Sleep -Seconds 15
  $okUp = $false
  foreach ($i in 1..6) {
    try {
      $r1 = Invoke-WebRequest "$ApiUrl/up" -UseBasicParsing -TimeoutSec 20
      $r2 = Invoke-WebRequest "$ApiUrl/api/v1/plans" -UseBasicParsing -TimeoutSec 30
      if ($r1.StatusCode -eq 200 -and $r2.StatusCode -eq 200) { $okUp = $true; break }
    } catch { Start-Sleep -Seconds 10 }
  }
  if (-not $okUp) { throw 'Health check failed after the change.' }
  Write-Host 'Health OK (/up and /api/v1/plans). Now run Audit-Isolation.ps1 and the post-deploy verify.' -ForegroundColor Green
} catch {
  Write-Host "FAILED: $($_.Exception.Message)" -ForegroundColor Red
  if (-not $NoAutoRollback) { Write-Host 'Reverting to the recorded values...' -ForegroundColor Yellow; Revert } else { Write-Host 'Auto-rollback disabled: run -Rollback -AcceptPoolRecycle.' }
  exit 1
}
