<#
.SYNOPSIS
  Talimi-ONLY IIS hardening: (1) stop IIS adding BUILTIN\IIS_IUSRS to the Talimi-Staging worker token
  (processModel.manualGroupMembership = true) and (2) make anonymous requests of the Talimi SITE run as the Talimi pool
  identity instead of IUSR (IUSR is itself a member of IIS_IUSRS).
  DEFAULT IS A DRY RUN: read-only preflight + the exact commands. Nothing changes unless -Apply -AcceptPoolRecycle.

.DESCRIPTION
  Scope: the only IIS objects ever touched are the pool 'Talimi-Staging' and the anonymousAuthentication identity of the
  SITE 'Talimi-Staging'. -Pool and -Site accept only that value. No file ACL is changed by this script. No CPA object is
  read for change. The preflight refuses if any other application uses the Talimi pool.

  FAIL-CLOSED PREFLIGHT (exit code 3, also in dry run; -Apply refuses): the Talimi pool identity must NOT be able to modify
  application code or Talimi tooling. Modelled for two tokens (today's worker token incl. IIS_IUSRS, and the token after the
  change), over: C:\Talimi-Staging, php83 (php.ini, php-cgi.exe, ext), source\backend and its code directories (app, bootstrap,
  config, database, routes, resources, public, vendor), artisan, composer files, .env and web.config. Also fails if the pool
  identity, IUSR, Users or Everyone OWN those objects (an owner can rewrite the ACL). Only storage and bootstrap\cache
  may be writable. Required read/write rights must be present.

  Apply (IisHardening.ps1): refuses unless the site is healthy now -> writes an immutable run record with an EXACT snapshot of the pool and of the
  SITE's own applicationHost.config anonymousAuthentication location -> sets manualGroupMembership=true and (if the effective anonymous identity is
  IUSR) the site's anonymous identity to the pool identity -> bounded wait/start of ONLY the Talimi pool -> bounded HTTP health (/up, /api/v1/plans,
  static asset with exact content) + php-cgi.exe owner. On any failure: exact restore from THIS run's snapshot (no override -> `appcmd clear config`),
  start the Talimi pool if needed, verify config identity and all health endpoints. If that does not give a healthy site: CRITICAL, exit code 2,
  diagnostics file + exact recovery commands.
  Exit codes: 0 ok | 1 refused or failed-but-restored-and-healthy | 2 CRITICAL (site not healthy) | 3 preflight failed (fail closed).
  Rollback restores the snapshot of one run (-RunId, default: newest applied/failed run). The legacy pool-hardening-state.json is never used.

.EXAMPLE
  .\Harden-TalimiPool.ps1                                  # preflight + dry run, changes nothing
  .\Harden-TalimiPool.ps1 -SelfTest                        # offline test of the permission model, needs no IIS
  .\Harden-TalimiPool.ps1 -AnonymousOnly -Apply -AcceptPoolRecycle   # STEP 1 (before Setup-Server.ps1 -Apply): only IUSR -> pool identity, validated, with rollback
  .\Harden-TalimiPool.ps1 -Apply -AcceptPoolRecycle        # administrator, after review and approval
  .\Harden-TalimiPool.ps1 -Rollback -AcceptPoolRecycle [-RunId <id>]
  # manual recovery (see docs/release/SECURITY-GATE.md 'IIS recovery'): use the snapshot in $Admin\iis-backup\runs\run-<id>.json, NEVER blindly set IUSR:
  appcmd set apppool "Talimi-Staging" /processModel.manualGroupMembership:false
  appcmd start apppool "Talimi-Staging"
#>
[CmdletBinding()]
param(
  [switch]$Apply,
  [switch]$Rollback,
  [switch]$AcceptPoolRecycle,
  [switch]$NoAutoRollback,
  [switch]$SelfTest,
  [switch]$AnonymousOnly,
  [string]$RunId = '',
  [ValidateSet('Talimi-Staging')][string]$Pool = 'Talimi-Staging',
  [ValidateSet('Talimi-Staging')][string]$Site = 'Talimi-Staging',
  [string]$Root = 'C:\Talimi-Staging',
  [string]$Admin = 'C:\Talimi-Admin',
  [string]$ApiUrl = 'https://api-staging.talimi.co'
)
$ErrorActionPreference = 'Stop'
if ($Root -ne 'C:\Talimi-Staging' -or $Admin -ne 'C:\Talimi-Admin') { throw 'Roots are fixed to C:\Talimi-Staging and C:\Talimi-Admin.' }
$B = "$Root\source\backend"
. "$PSScriptRoot\AclTools.ps1"      # Get-TreeObjects (lists a link, never enters it), Test-IsLink, Test-TreeLinks
. "$PSScriptRoot\IisHardening.ps1"   # exact snapshots, bounded start/health, verified rollback, run records, diagnostics
. "$PSScriptRoot\PhpTemp.ps1"        # Talimi-only PHP temp folder: is C:\Windows\Temp still needed? (Test-WindowsTempNotNeeded, php-cgi -i check)
# The only reparse point allowed in the tree (Laravel storage:link). Its object must never be ACL-checked as code: reading a link path returns the TARGET's ACL (uploads, which the pool may write).
$AllowedLinks = @{ "$B\public\storage" = "$B\storage\app\public" }
function Get-CodeTargets([string]$Tree) { foreach ($p in (Get-TreeObjects $Tree)) { if (Test-IsLink $p) { continue }; if ((Get-Item -LiteralPath $p -Force).PSIsContainer) { $p } } }
$stateDir = "$Admin\iis-backup"

# ======================= permission model (no external calls) =======================
$SID_EVERYONE = 'S-1-1-0'; $SID_USERS = 'S-1-5-32-545'; $SID_AUTH = 'S-1-5-11'; $SID_IISUSRS = 'S-1-5-32-568'; $SID_IUSR = 'S-1-5-17'
$WRITE = [long](0x2 -bor 0x4 -bor 0x10 -bor 0x40 -bor 0x100 -bor 0x10000 -bor 0x40000 -bor 0x80000)   # write/append/EA/attr/delete-child/delete/WRITE_DAC/WRITE_OWNER
$READ  = [long](0x1 -bor 0x8 -bor 0x80)
function Get-AceBits($ace) {
  $r = [long][uint32]([int]$ace.FileSystemRights -band 0xFFFFFFFF)
  if ($r -band 0x10000000) { $r = $r -bor $WRITE -bor $READ }
  if ($r -band 0x40000000) { $r = $r -bor $WRITE }
  if ($r -band 0x80000000) { $r = $r -bor $READ }
  $r
}
function ConvertTo-SidValue($identity) { try { $identity.Translate([Security.Principal.SecurityIdentifier]).Value } catch { $null } }
# Effective rights of a token (list of SIDs) over a list of ACEs. Deny entries are subtracted (ordering ignored = conservative).
function Get-EffectiveBits($aces, [string[]]$tokenSids) {
  $a = [long]0; $d = [long]0
  foreach ($ace in $aces) {
    $s = ConvertTo-SidValue $ace.IdentityReference
    if ($s -and $tokenSids -contains $s) { if ($ace.AccessControlType -eq 'Allow') { $a = $a -bor (Get-AceBits $ace) } else { $d = $d -bor (Get-AceBits $ace) } }
  }
  $a -band (-bnot $d)
}
# Which ACEs grant WRITE to the token (for the report)
function Get-WriteGrantors($aces, [string[]]$tokenSids) {
  foreach ($ace in $aces) {
    $s = ConvertTo-SidValue $ace.IdentityReference
    if ($s -and $tokenSids -contains $s -and $ace.AccessControlType -eq 'Allow' -and ((Get-AceBits $ace) -band $WRITE)) { "{0}({1})" -f $ace.IdentityReference.Value, $ace.FileSystemRights }
  }
}
# Core fail-closed decision for ONE object: returns problems (strings); empty = pool token cannot modify it.
function Test-CodeObject([string]$label, $aces, [string]$ownerSid, [string[]]$tokenSids) {
  $out = @()
  if (((Get-EffectiveBits $aces $tokenSids) -band $WRITE) -ne 0) { $out += ("WRITE on {0} via {1}" -f $label, ((Get-WriteGrantors $aces $tokenSids) -join ', ')) }
  if ($ownerSid -and $tokenSids -contains $ownerSid) { $out += ("OWNER of {0} is in the pool token ({1}): an owner can rewrite the ACL" -f $label, $ownerSid) }
  $out
}
# ---- safe static asset for the HTTP health check ----
# Only a plain, visible, allow-listed asset may be requested: never .htaccess, dot-files, configuration, scripts, keys or env files.
# (A previous run picked public\.htaccess; IIS correctly answers 404 for it, which triggered a needless rollback.)
$STATIC_HEALTH_NAME = 'talimi-health.txt'; $STATIC_HEALTH_CONTENT = 'talimi-static-health-ok'
function Test-SafeStaticName([string]$name) {
  if ($name -notmatch '^[A-Za-z0-9][A-Za-z0-9._-]{0,63}\.(txt|ico|png|jpg|jpeg|gif|svg|webp|css|js|woff2?)$') { return $false }       # no leading dot, no spaces/odd characters
  if ($name -match '(?i)(htaccess|htpasswd|\.env|config|secret|password|credential|\.key|\.pem|\.sql|\.bak|\.log|\.php|\.ini)') { return $false }
  $true
}
# Returns the asset to request: the dedicated health file first (exact content check), then favicon.ico / robots.txt, then any other safe file.
function Get-SafeStaticAsset([string]$PublicDir) {
  if (-not (Test-Path -LiteralPath $PublicDir)) { return $null }
  $files = @(Get-ChildItem -LiteralPath $PublicDir -File -Force -ErrorAction SilentlyContinue | Where-Object { -not ($_.Attributes -band [IO.FileAttributes]::Hidden) -and -not ($_.Attributes -band [IO.FileAttributes]::System) -and (Test-SafeStaticName $_.Name) })
  $h = $files | Where-Object { $_.Name -eq $STATIC_HEALTH_NAME } | Select-Object -First 1
  if ($h) { return [pscustomobject]@{ Name = $h.Name; ExpectedContent = $STATIC_HEALTH_CONTENT; Dedicated = $true } }
  foreach ($pref in 'favicon.ico', 'robots.txt') { $f = $files | Where-Object { $_.Name -eq $pref -and $_.Length -gt 0 } | Select-Object -First 1; if ($f) { return [pscustomobject]@{ Name = $f.Name; ExpectedContent = $null; Dedicated = $false } } }
  $f = $files | Where-Object { $_.Length -gt 0 } | Sort-Object Name | Select-Object -First 1
  if ($f) { return [pscustomobject]@{ Name = $f.Name; ExpectedContent = $null; Dedicated = $false } }
  $null
}
function Get-LiveAces([string]$p) { $acl = Get-Acl -LiteralPath $p; [pscustomobject]@{ Aces = @($acl.Access); Owner = (ConvertTo-SidValue (New-Object Security.Principal.NTAccount($acl.Owner))) } }

# ======================= self test (offline, synthetic ACLs, no ACL is touched) =======================
if ($SelfTest) {
  function New-Ace([string]$sid, [string]$rights, [string]$type = 'Allow') {
    New-Object Security.AccessControl.FileSystemAccessRule((New-Object Security.Principal.SecurityIdentifier($sid)), [Security.AccessControl.FileSystemRights]$rights, 'ContainerInherit,ObjectInherit', 'None', [Security.AccessControl.AccessControlType]$type)
  }
  $poolSidT = 'S-1-5-82-1111111111-2222222222-3333333333-1444444444-1555555555'
  $tokenCurrent = @($SID_EVERYONE, $SID_USERS, $SID_AUTH, $poolSidT, $SID_IISUSRS)
  $tokenAfter   = @($SID_EVERYONE, $SID_USERS, $SID_AUTH, $poolSidT)
  $fail = 0
  function Throws2([scriptblock]$b) { try { & $b | Out-Null; $false } catch { $true } }
  function Expect([string]$name, [bool]$cond) { if ($cond) { Write-Host "PASS  $name" -ForegroundColor Green } else { Write-Host "FAIL  $name" -ForegroundColor Red; $script:fail++ } }
  $rx = New-Ace $poolSidT 'ReadAndExecute'
  Expect 'pool ReadAndExecute only -> cannot modify code' (@(Test-CodeObject 'app' @($rx) $null $tokenAfter).Count -eq 0)
  Expect 'pool Modify -> flagged' (@(Test-CodeObject 'app' @($rx, (New-Ace $poolSidT 'Modify')) $null $tokenAfter).Count -eq 1)
  Expect 'Users CreateDirectories (the original inherited right) -> flagged' (@(Test-CodeObject 'app' @($rx, (New-Ace $SID_USERS 'CreateDirectories')) $null $tokenAfter).Count -eq 1)
  Expect 'Authenticated Users Modify -> flagged' (@(Test-CodeObject 'app' @((New-Ace $SID_AUTH 'Modify')) $null $tokenAfter).Count -eq 1)
  Expect 'Everyone Write -> flagged' (@(Test-CodeObject 'app' @((New-Ace $SID_EVERYONE 'Write')) $null $tokenAfter).Count -eq 1)
  Expect 'IIS_IUSRS Modify: flagged today, gone after manualGroupMembership' ((@(Test-CodeObject 'app' @($rx, (New-Ace $SID_IISUSRS 'Modify')) $null $tokenCurrent).Count -eq 1) -and (@(Test-CodeObject 'app' @($rx, (New-Ace $SID_IISUSRS 'Modify')) $null $tokenAfter).Count -eq 0))
  Expect 'Deny Modify cancels an Allow Modify (but a Deny of Write alone would leave Delete)' (@(Test-CodeObject 'app' @((New-Ace $poolSidT 'Modify'), (New-Ace $poolSidT 'Modify' 'Deny')) $null $tokenAfter).Count -eq 0)
  Expect 'WRITE_DAC alone (ChangePermissions) -> flagged' (@(Test-CodeObject 'app' @($rx, (New-Ace $poolSidT 'ChangePermissions')) $null $tokenAfter).Count -eq 1)
  Expect 'pool as OWNER -> flagged' (@(Test-CodeObject 'app' @($rx) $poolSidT $tokenAfter).Count -eq 1)
  Expect 'Users as OWNER -> flagged' (@(Test-CodeObject 'app' @($rx) $SID_USERS $tokenAfter).Count -eq 1)
  Expect 'Administrators owner + SYSTEM Full -> clean' (@(Test-CodeObject 'app' @($rx, (New-Ace 'S-1-5-18' 'FullControl')) 'S-1-5-32-544' $tokenAfter).Count -eq 0)
  $st = @($rx, (New-Ace $poolSidT 'Modify'))
  Expect 'storage Modify gives the pool read+write (needed)' ((((Get-EffectiveBits $st $tokenAfter) -band $WRITE) -ne 0) -and (((Get-EffectiveBits $st $tokenAfter) -band $READ) -ne 0))
  # the storage link must never be treated as code (its ACL would be the uploads folder's)
  $lt = Join-Path ([IO.Path]::GetTempPath()) ('talimi-acltest-hl-' + [guid]::NewGuid().ToString('N').Substring(0, 8)); New-Item -ItemType Directory "$lt\public", "$lt\storage\app\public\u1" | Out-Null
  try {
    cmd /c "mklink /J `"$lt\public\storage`" `"$lt\storage\app\public`"" | Out-Null
    $ct = @(Get-CodeTargets "$lt\public")
    Expect 'code walker returns public but NOT the storage link nor anything behind it' (($ct -contains "$lt\public") -and -not ($ct | Where-Object { $_ -like '*\public\storage*' -or $_ -like '*\u1' }))
    Expect 'link policy accepts exactly the Laravel storage link' ((@(Test-TreeLinks $lt @{ "$lt\public\storage" = "$lt\storage\app\public" })).Count -eq 1)
    Expect 'link policy rejects the same link when it is not on the allow-list' ((Throws2 { Test-TreeLinks $lt @{} }))
  } finally { if (Test-Path "$lt\public\storage") { cmd /c "rmdir `"$lt\public\storage`"" | Out-Null }; icacls.exe $lt /reset /T /C 2>&1 | Out-Null; [IO.Directory]::Delete($lt, $true) }
  # static health asset selection (synthetic folder under %TEMP%, deleted afterwards)
  $sd = Join-Path ([IO.Path]::GetTempPath()) ('talimi-static-' + [guid]::NewGuid().ToString('N')); New-Item -ItemType Directory $sd | Out-Null
  try {
    foreach ($n in '.htaccess', '.env', 'web.config', 'index.php', 'composer.json', 'secret.txt', 'id_rsa.pem', 'app.log', 'x y.txt') { Set-Content -LiteralPath "$sd\$n" 'x' }
    [IO.File]::WriteAllBytes("$sd\robots.txt", [byte[]]@()); $h1 = Get-SafeStaticAsset $sd      # empty robots.txt is not a usable asset
    Expect 'only sensitive/hidden/config/script files present -> NO asset selected (never .htaccess)' ($null -eq $h1)
    Expect 'name filter rejects .htaccess, dot-files, web.config, .env, php, keys, logs' (-not (Test-SafeStaticName '.htaccess') -and -not (Test-SafeStaticName 'web.config') -and -not (Test-SafeStaticName '.env') -and -not (Test-SafeStaticName 'index.php') -and -not (Test-SafeStaticName 'id_rsa.pem') -and -not (Test-SafeStaticName 'app.log') -and -not (Test-SafeStaticName '.hidden.txt'))
    Set-Content -LiteralPath "$sd\favicon.ico" 'ico'; $h2 = Get-SafeStaticAsset $sd
    Expect 'favicon.ico is selected over unsafe files' ($h2.Name -eq 'favicon.ico' -and -not $h2.Dedicated)
    Set-Content -LiteralPath "$sd\robots.txt" 'User-agent: *'; Set-Content -LiteralPath "$sd\talimi-health.txt" $STATIC_HEALTH_CONTENT; $h3 = Get-SafeStaticAsset $sd
    Expect 'dedicated talimi-health.txt wins and carries an exact expected content' ($h3.Name -eq 'talimi-health.txt' -and $h3.Dedicated -and $h3.ExpectedContent -eq 'talimi-static-health-ok')
    $hid = Get-Item -LiteralPath "$sd\talimi-health.txt"; $hid.Attributes = $hid.Attributes -bor [IO.FileAttributes]::Hidden; [IO.File]::Delete("$sd\favicon.ico")
    Expect 'a Hidden-attribute file is never selected' ((Get-SafeStaticAsset $sd).Name -eq 'robots.txt')
  } finally { Get-ChildItem -LiteralPath $sd -Force | ForEach-Object { $_.Attributes = 'Normal' }; [IO.Directory]::Delete($sd, $true) }
  Write-Host ("`nSelf test: {0}" -f $(if ($fail) { "$fail FAILED" } else { 'all passed' }))
  exit $(if ($fail) { 1 } else { 0 })
}

# ======================= IIS helpers (library: IisHardening.ps1) =======================
# Snapshot, exact restore, bounded start, bounded health, run records and diagnostics live in IisHardening.ps1 (tested offline by Test-IisHardening.ps1).
$appcmd = $script:AppCmdPath
if (-not (Test-Path $appcmd)) { throw 'appcmd.exe not found. Run this on the IIS server (use -SelfTest to test the model offline).' }
function Get-PoolSetting([string]$attr) { try { Invoke-TalimiAppCmd @('list', 'apppool', $Pool, "/text:$attr") } catch { $null } }
function Assert-Administrator { if (-not ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole('Administrators')) { throw 'Run as Administrator.' } }
function Exit-Outcome($r) {
  # exit codes: 0 success | 1 refused / failed but the site is back and healthy | 2 CRITICAL: the site is not healthy, manual recovery needed
  switch ($r.Outcome) {
    'success'     { Write-Host "Validation OK (run $($r.RunId)). Now run Audit-Isolation.ps1 and deploy\scripts\post-deploy-verify.mjs." -ForegroundColor Green; exit 0 }
    'rolled-back' { Write-Host "The change failed and was ROLLED BACK; configuration restored exactly and the site is healthy again (run $($r.RunId)). Reason: $($r.Error)" -ForegroundColor Yellow; Write-Host "Diagnostics: $($stateDir)\runs\run-$($r.RunId)-diagnostics.txt" -ForegroundColor Yellow; exit 1 }
    'refused'     { Write-Host "REFUSED, nothing was changed: $($r.Error)" -ForegroundColor Yellow; exit 1 }
    'failed-no-rollback' { Write-Host "The change FAILED and -NoAutoRollback was set (run $($r.RunId)): $($r.Error)  Roll back with: .\Harden-TalimiPool.ps1 -Rollback -AcceptPoolRecycle -RunId $($r.RunId)" -ForegroundColor Red; exit 1 }
    default       { Write-Host $r.Error -ForegroundColor Red; exit 2 }
  }
}

Write-Host ($(if ($Rollback) { '*** ROLLBACK ***' } elseif ($Apply) { '*** APPLYING ***' } else { '*** DRY RUN / PREFLIGHT: read-only, nothing is changed ***' })) -ForegroundColor Yellow
if ($Rollback) {
  Assert-Administrator
  if (-not $AcceptPoolRecycle) { throw 'Rollback recycles the Talimi pool. Re-run with -AcceptPoolRecycle.' }
  # restores the snapshot of ONE specific run (the newest unfinished/failed/validated one, or -RunId). The legacy pool-hardening-state.json is never used.
  $rr = Select-RollbackRun $stateDir $RunId
  Write-Host "Rolling back run $($rr.id) (status $($rr.status), started $($rr.startedAt))." -ForegroundColor Yellow
  $rbAsset = Get-SafeStaticAsset "$B\public"
  $rb = Invoke-IisRollback $rr.before $Pool $Site $ApiUrl $rbAsset $Root
  $rb.Actions | ForEach-Object { Write-Host "  restored: $_" }
  Write-Host ("  pool state: {0} (explicit starts: {1}); remaining config differences: {2}; health: {3}" -f $rb.PoolState, $rb.ExplicitStarts, $(if ($rb.ConfigDifferences.Count) { $rb.ConfigDifferences -join '; ' } else { 'none' }), $(if ($rb.Health) { Format-HealthResults $rb.Health.Results } else { 'not checked' }))
  if ($rb.Ok) { $rr.status = 'rolled-back'; $rr.rollback = $rb; Save-IisRun $stateDir $rr; Write-Host 'Rollback verified: configuration identical to the snapshot, pool Started, all health endpoints OK.' -ForegroundColor Green; exit 0 }
  $dg = ''; try { $dg = Get-IisDiagnostics $Pool 60 } catch { $dg = "diagnostics failed: $($_.Exception.Message)" }
  $df = Join-Path (Join-Path $stateDir 'runs') "run-$($rr.id)-rollback-diagnostics.txt"; try { Set-Content -LiteralPath $df -Value $dg -Encoding ascii } catch { }
  Write-Host "CRITICAL: rollback did not return a healthy site. Diagnostics: $df. Recovery: appcmd start apppool `"$Pool`"; then check /up, /api/v1/plans and the static asset." -ForegroundColor Red
  exit 2
}

# ======================= PREFLIGHT (read-only) =======================
$failures = New-Object System.Collections.Generic.List[string]
Write-Host "`n== 1. Pool identity ==" -ForegroundColor Cyan
$idType = Get-PoolSetting 'processModel.identityType'; $mgm = Get-PoolSetting 'processModel.manualGroupMembership'
Write-Host "Pool '$Pool': identityType=$idType manualGroupMembership=$mgm"
if ($idType -ne 'ApplicationPoolIdentity') { throw 'Refusing: identityType is not ApplicationPoolIdentity.' }

Write-Host "`n== 2. Nothing else may use this pool ==" -ForegroundColor Cyan
$apps = @((Invoke-TalimiAppCmd @('list', 'app', "/apppool.name:$Pool", '/text:app.name')) -split "`r?`n" | Where-Object { $_ })
$apps | ForEach-Object { Write-Host "  app: $_" }
$foreign = @($apps | Where-Object { $_ -notlike "$Site/*" -and $_ -ne $Site })
if ($foreign.Count) { throw "Refusing: other applications use pool '$Pool': $($foreign -join ', ')" }

Write-Host "`n== 3. Identity that runs PHP and handles anonymous requests ==" -ForegroundColor Cyan
$snap0 = Get-IisSnapshot $Pool $Site; $anonUser = $snap0.effectiveAnonUser
Write-Host ("  Site-level override in applicationHost.config: {0}; pool state: {1}" -f $(if ($snap0.anonOverride) { 'present' } else { 'none (inherited)' }), $snap0.poolState)
if ($anonUser -eq '?') { $failures.Add('Cannot read the effective anonymous identity of the site.') }
Write-Host "  Site anonymous identity: '$anonUser'  (empty = the pool identity)"
$anonNeedsChange = $false
if ($anonUser -eq 'IUSR') { $anonNeedsChange = $true; Write-Host '  -> IUSR is a member of IIS_IUSRS. Apply will set the site anonymous identity to the pool identity (userName empty).' -ForegroundColor Yellow }
elseif ($anonUser -ne '') { $failures.Add("Anonymous identity is the custom account '$anonUser'; its password cannot be restored by this script. Refusing to change it.") }
$procs = @(Get-CimInstance Win32_Process -Filter "Name='php-cgi.exe' or Name='php.exe'" -ErrorAction SilentlyContinue | Where-Object { $_.ExecutablePath -like "$Root\*" })
foreach ($p in $procs) { $o = Invoke-CimMethod -InputObject $p -MethodName GetOwner; Write-Host ("  pid {0} {1} owner={2}\{3}" -f $p.ProcessId, $p.ExecutablePath, $o.Domain, $o.User) }
if (-not $procs.Count) { Write-Host '  No Talimi php-cgi.exe is running now (send one request to the API, then re-run, to see its owner).' -ForegroundColor Yellow }

Write-Host "`n== 4. FAIL-CLOSED: the pool must not be able to modify code or tooling ==" -ForegroundColor Cyan
if (Test-Path -LiteralPath $B) { try { $lk = @(Test-TreeLinks $B $AllowedLinks); Write-Host ("  reparse points in the backend: {0} (only the exact Laravel storage link is allowed)" -f $lk.Count) -ForegroundColor Green } catch { $failures.Add("Link policy: $($_.Exception.Message)") } }
$poolSid = try { (New-Object Security.Principal.NTAccount("IIS APPPOOL\$Pool")).Translate([Security.Principal.SecurityIdentifier]).Value } catch { $null }
if (-not $poolSid) { $failures.Add("Cannot resolve IIS APPPOOL\$Pool to a SID; the model cannot be evaluated.") ; $poolSid = 'S-1-0-0' }
$tokenCurrent = @($SID_EVERYONE, $SID_USERS, $SID_AUTH, $poolSid); if ($mgm -ne 'true') { $tokenCurrent += $SID_IISUSRS }
$tokenAfter   = @($SID_EVERYONE, $SID_USERS, $SID_AUTH, $poolSid)
$codeObjects = @($Root, "$Root\tools", "$Root\git", "$Root\php83", "$Root\php83\php.ini", "$Root\php83\php-cgi.exe", "$Root\source", $B, "$B\artisan", "$B\composer.json", "$B\composer.lock", "$B\.env", "$B\public\index.php", "$B\public\web.config", "$B\bootstrap\app.php")
$codeTrees = @("$B\app", "$B\config", "$B\database", "$B\routes", "$B\resources", "$B\public", "$B\bootstrap", "$Root\php83\ext")   # directories scanned recursively (bootstrap\cache excluded)
$codeObjects += @("$B\vendor")                                                                                                      # vendor: top level (children inherit)
$seen = @{}
$pairs = if ($AnonymousOnly) { Write-Host '  -AnonymousOnly: code-write gate skipped on purpose (this mode changes ONLY the site anonymous identity; run it BEFORE Setup-Server.ps1, which then fixes the ACLs). Required access is checked with today''s token.' -ForegroundColor Yellow; @() } else { @(@('today (token incl. IIS_IUSRS)', $tokenCurrent), @('after change', $tokenAfter)) }
foreach ($pair in $pairs) {
  $name = $pair[0]; $tok = $pair[1]; $probs = New-Object System.Collections.Generic.List[string]; $n = 0
  $targets = New-Object System.Collections.Generic.List[string]
  foreach ($p in $codeObjects) { if ((Test-Path -LiteralPath $p) -and -not (Test-IsLink $p)) { $targets.Add($p) } else { if (-not $seen.ContainsKey($p)) { Write-Host "  (missing, skipped) $p" -ForegroundColor DarkYellow; $seen[$p] = 1 } } }
  foreach ($t in $codeTrees) { if (Test-Path -LiteralPath $t) { foreach ($d in (Get-CodeTargets $t)) { if ($d -notlike "$B\bootstrap\cache*") { $targets.Add($d) } } } }
  foreach ($p in ($targets | Select-Object -Unique)) {
    if ($p -like "$B\bootstrap\cache*") { continue }
    $n++; $live = Get-LiveAces $p
    foreach ($x in (Test-CodeObject $p $live.Aces $live.Owner $tok)) { $probs.Add($x) }
  }
  if ($probs.Count) {
    Write-Host ("  {0}: {1} problem(s) in {2} objects checked" -f $name, $probs.Count, $n) -ForegroundColor Red
    $probs | Select-Object -First 12 | ForEach-Object { Write-Host "    $_" -ForegroundColor Red }
    if ($probs.Count -gt 12) { Write-Host "    ... and $($probs.Count - 12) more" -ForegroundColor Red }
    $failures.Add("Pool identity can modify code/tooling ($name): $($probs.Count) object(s).")
  } else { Write-Host ("  {0}: OK ({1} objects checked; pool cannot modify code)" -f $name, $n) -ForegroundColor Green }
}

Write-Host "`n== 5. Required Talimi permissions (token after the change) ==" -ForegroundColor Cyan
$need = @(
  @{ P = $Root; R = 'R'; Why = 'traverse Talimi tree' }, @{ P = "$Root\php83\php-cgi.exe"; R = 'R'; Why = 'start PHP (FastCGI)' },
  @{ P = "$Root\php83\php.ini"; R = 'R'; Why = 'PHP configuration' }, @{ P = "$Root\php83\ext"; R = 'R'; Why = 'PHP extensions' },
  @{ P = "$B\public"; R = 'R'; Why = 'front controller + static files' }, @{ P = "$B\public\web.config"; R = 'R'; Why = 'IIS URL Rewrite / FastCGI mapping' },
  @{ P = "$B\vendor"; R = 'R'; Why = 'Composer dependencies' }, @{ P = "$B\.env"; R = 'R'; Why = 'application secrets' },
  @{ P = "$B\storage"; R = 'W'; Why = 'logs, cache, sessions, uploads' }, @{ P = "$B\bootstrap\cache"; R = 'W'; Why = 'framework cache' })
foreach ($n in $need) {
  if (-not (Test-Path -LiteralPath $n.P)) { Write-Host ("  MISSING  {0}" -f $n.P) -ForegroundColor Yellow; if ($n.R -eq 'W') { $failures.Add("Required writable directory missing: $($n.P)") }; continue }
  $bits = Get-EffectiveBits (Get-LiveAces $n.P).Aces $(if ($AnonymousOnly) { $tokenCurrent } else { $tokenAfter })
  $ok = if ($n.R -eq 'W') { ($bits -band $WRITE) -ne 0 -and ($bits -band $READ) -ne 0 } else { ($bits -band $READ) -ne 0 }
  if (-not $ok) { $failures.Add("Pool lacks required $($n.R) on $($n.P)") }
  Write-Host ("  {0,-8} {1,-52} {2}" -f $(if ($ok) { 'OK' } else { 'MISSING' }), $n.P, $n.Why) -ForegroundColor $(if ($ok) { 'Green' } else { 'Red' })
}

Write-Host "`n== 5b. Static asset for the post-change HTTP check ==" -ForegroundColor Cyan
$asset = Get-SafeStaticAsset "$B\public"
if ($asset) { Write-Host ("  will request /{0} and expect HTTP 200{1}" -f $asset.Name, $(if ($asset.Dedicated) { " with the exact content '$($asset.ExpectedContent)'" } else { ' (no dedicated health file yet; deploy one so the check verifies content)' })) -ForegroundColor Green }
else { $failures.Add("No safe static asset in $B\public. Create the harmless health file: Set-Content -Path '$B\public\$STATIC_HEALTH_NAME' -Value '$STATIC_HEALTH_CONTENT' -Encoding ascii (or deploy the release that contains it). .htaccess, dot-files and config files are never used.") ; Write-Host '  none found (fail closed)' -ForegroundColor Red }

Write-Host "`n== 5c. Access that dropping IIS_IUSRS would remove (read-only, differential: token today vs token after) ==" -ForegroundColor Cyan
if ($AnonymousOnly) { Write-Host '  -AnonymousOnly: IIS_IUSRS stays in the worker token, nothing is lost.' -ForegroundColor Green }
else {
  # A pool whose worker token loses a right it needs (PHP temp/session/log/extension directories, the PHP binaries) can crash in a loop -> WAS Rapid-Fail Protection stops the pool -> HTTP 503.
  $lossPaths = New-Object System.Collections.Generic.List[string]
  foreach ($p in @($Root, "$Root\php83", "$Root\php83\php-cgi.exe", "$Root\php83\php.ini", "$Root\php83\ext", "$B\public", "$B\public\web.config", "$B\vendor", "$B\.env", "$B\storage", "$B\bootstrap\cache", "$B\storage\logs", "$B\storage\framework")) { $lossPaths.Add($p) }
  $iniKeys = @(Get-PhpIniPaths "$Root\php83\php.ini")
  foreach ($k in $iniKeys) { Write-Host ("  php.ini {0} = {1}" -f $k.Key, $k.Path); $lossPaths.Add($k.Path) }
  # C:\Windows\Temp stays a REQUIRED path unless PHP is provably configured to use a Talimi-only temp folder (Set-TalimiPhpTemp.ps1; see 5d). The path is never granted.
  $winTempPath = Join-Path $env:windir 'Temp'
  $phpIniPathsAll = @(Get-PhpIniPaths "$Root\php83\php.ini")
  $dirInfo = @{}
  foreach ($k in $phpIniPathsAll) { if ($k.Key -in 'upload_tmp_dir', 'sys_temp_dir') { $dd = ([string]$k.Path).TrimEnd('\'); if (-not $dirInfo.ContainsKey($dd)) { $ex = Test-Path -LiteralPath $dd -PathType Container; $dirInfo[$dd] = @{ Exists = $ex; Aces = $(if ($ex) { @((Get-Acl -LiteralPath $dd).Access) } else { @() }) } } } }
  $wtState = Test-WindowsTempNotNeeded $phpIniPathsAll $Root $winTempPath $dirInfo $tokenAfter
  $tempDirs = @("$Root\tmp", "$Root\temp"); if (-not $wtState.Ok) { $tempDirs = @("$env:windir\Temp", "$env:windir\TEMP") + $tempDirs }
  foreach ($d in $tempDirs) { if (Test-Path -LiteralPath $d) { $lossPaths.Add($d) } }
  $loss = @(Get-AccessLoss $lossPaths.ToArray() $tokenCurrent $tokenAfter)
  if ($loss.Count) {
    $loss | ForEach-Object { Write-Host ("    would LOSE {0,-10} {1}" -f $_.Lost, $_.Path) -ForegroundColor Red }
    $failures.Add("Dropping IIS_IUSRS from the worker token would remove access the Talimi pool needs on $($loss.Count) path(s) (see list above). Grant the pool identity (IIS APPPOOL\$Pool) the needed rights explicitly (Setup-Server.ps1), re-run the dry run, then apply. Use -AnonymousOnly meanwhile.")
  } else { Write-Host '  No access would be lost on the checked paths.' -ForegroundColor Green }
}

Write-Host "`n== 5d. C:\Windows\Temp dependency (shared folder: reported, never granted) ==" -ForegroundColor Cyan
if ($AnonymousOnly) { Write-Host '  -AnonymousOnly: IIS_IUSRS stays in the worker token, nothing changes for temp folders.' -ForegroundColor Green }
else {
  $winTemp = Join-Path $env:windir 'Temp'
  $wtBits = if (Test-Path -LiteralPath $winTemp) { Get-EffectiveBits (Get-LiveAces $winTemp).Aces $tokenAfter } else { [long]0 }
  $tdp = @(Get-TempDependencyProblems @(Get-PhpIniPaths "$Root\php83\php.ini") (($wtBits -band $WRITE) -ne 0) $winTemp)
  if ($tdp.Count) { $tdp | ForEach-Object { Write-Host "  - $_" -ForegroundColor Red; $failures.Add("Temp dependency: $_") } }
  elseif (-not $wtState.Ok) {
    # not provably independent of the shared folder: fail closed (the Talimi-only folder must exist, be writable by the pool after the change, and be what php.ini names)
    $wtState.Reasons | ForEach-Object { Write-Host "  - $_" -ForegroundColor Red; $failures.Add("Temp dependency: $_ Run .\Set-TalimiPhpTemp.ps1 (dry run, then -Apply -AcceptPoolRecycle); do NOT grant $winTemp.") }
  }
  else {
    Write-Host "  OK: php.ini points upload_tmp_dir and sys_temp_dir at a Talimi-only folder the pool can write; $winTemp is not needed and is not touched." -ForegroundColor Green
    # the Talimi-only folder must really be Talimi-only, and php-cgi.exe must really load THIS php.ini with those values
    if (Test-Path -LiteralPath "$Root\tmp") { foreach ($x in (Test-TalimiTempDir $Root $poolSid).Problems) { Write-Host "  - $x" -ForegroundColor Red; $failures.Add("Temp folder: $x") } }
    try { foreach ($x in (Get-PhpEffectiveProblems (ConvertFrom-PhpInfoText (Get-PhpCgiInfoText "$Root\php83\php-cgi.exe")) "$Root\php83\php.ini" "$Root\tmp")) { Write-Host "  - $x" -ForegroundColor Red; $failures.Add("Temp dependency: $x") } }
    catch { Write-Host "  - cannot run php-cgi.exe -i: $($_.Exception.Message)" -ForegroundColor Red; $failures.Add("Temp dependency: cannot run php-cgi.exe -i to confirm the effective temp settings (fail closed): $($_.Exception.Message)") }
  }
}

Write-Host "`n== 5e. The pool's generated IIS configuration must stay readable without IIS_IUSRS ==" -ForegroundColor Cyan
if ($AnonymousOnly) { Write-Host '  -AnonymousOnly: IIS_IUSRS stays in the worker token, nothing changes.' -ForegroundColor Green }
else {
  $cfgAccess = Test-PoolConfigAccess $Pool $tokenAfter
  Write-Host "  directory: $($cfgAccess.Dir)"
  if ($cfgAccess.Ok) { Write-Host '  OK: the pool token can list/read the directory and the generated .config.' -ForegroundColor Green }
  else {
    $cfgAccess.Gaps | ForEach-Object { Write-Host "  - $_" -ForegroundColor Red }
    $failures.Add("The pool could not read its generated IIS configuration without IIS_IUSRS (WAS 2307 -> 5203 -> 5002 -> HTTP 503). Run .\Fix-PoolConfigAccess.ps1 (dry run first): one READ ACE for the Talimi pool on its own directory only. No shared IIS folder and not the Windows temp folder is changed.")
  }
}

Write-Host "`n== 6. Commands that -Apply would run (Talimi only) ==" -ForegroundColor Cyan
Write-Host "  (read-only) snapshot of the pool and of the site's own applicationHost.config location -> $stateDir\runs\run-<id>.json"
if ($anonNeedsChange) { Write-Host "  appcmd set config `"$Site`" -section:$anonSection /userName:`"`" /commit:apphost" }
if (-not $AnonymousOnly) { Write-Host "  appcmd set apppool `"$Pool`" /processModel.manualGroupMembership:true" }
Write-Host "  start: bounded wait, then 'appcmd start apppool `"$Pool`"' (Talimi pool only, at most 2 explicit starts)"
Write-Host "  validate (bounded retries): GET $ApiUrl/up, /api/v1/plans, a safe static asset (never .htaccess); php-cgi.exe owner must be IIS APPPOOL\$Pool"
Write-Host "  on failure: exact restore from THIS run's snapshot, start the Talimi pool, verify config + health; exit 2 + diagnostics if still unhealthy"
Write-Host "  rollback: .\Harden-TalimiPool.ps1 -Rollback -AcceptPoolRecycle [-RunId <id>]"
if ($mgm -eq 'true' -and -not $anonNeedsChange) { Write-Host "`nAlready hardened (manualGroupMembership=true, anonymous identity is the pool)." -ForegroundColor Green }

if ($failures.Count) {
  Write-Host "`nPREFLIGHT FAILED (fail closed). Nothing was changed." -ForegroundColor Red
  $failures | ForEach-Object { Write-Host "  - $_" -ForegroundColor Red }
  Write-Host 'Fix: run Setup-Server.ps1 (dry run, review, then -Apply once approved). It removes Users, Authenticated Users, Everyone, IIS_IUSRS and IUSR from the Talimi tree and grants the pool Read/Execute only (Modify on storage and bootstrap\cache). Then re-run this script.' -ForegroundColor Yellow
  exit 3
}
if (-not $Apply) { Write-Host "`nPreflight passed. Dry run finished. Changes: none." -ForegroundColor Green; exit 0 }

# ======================= APPLY =======================
Assert-Administrator
if (-not $AcceptPoolRecycle) { throw 'This recycles the Talimi-Staging pool (brief restart of Talimi only). Re-run with -AcceptPoolRecycle.' }
if ($AnonymousOnly -and -not $anonNeedsChange) { Write-Host 'Nothing to do: the site anonymous identity is already the pool identity.' -ForegroundColor Green; exit 0 }
if (-not $AnonymousOnly -and $mgm -eq 'true' -and -not $anonNeedsChange) { exit 0 }
# One immutable run record (snapshot taken at the start of THIS run), bounded pool start and bounded HTTP health, verified rollback, critical outcome with diagnostics.
# The site must be healthy BEFORE the change, otherwise the run is refused and nothing is touched.
$mode = $(if ($AnonymousOnly) { 'AnonymousOnly' } else { 'Full' })
$result = Invoke-PoolHardening -Pool $Pool -Site $Site -Mode $mode -ApiUrl $ApiUrl -StateDir $stateDir -Asset $asset -Root $Root -NoAutoRollback:$NoAutoRollback
Exit-Outcome $result
