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

  Apply: records current values -> sets manualGroupMembership=true and (if the site's anonymous identity is IUSR) the
  anonymous identity to the pool identity (userName empty) -> IIS recycles the Talimi pool -> validation: /up, /api/v1/plans,
  a static file, and php-cgi.exe must run as the pool identity (not IUSR). Any failure reverts automatically.
  Rollback restores the recorded values (also available manually, see examples).

.EXAMPLE
  .\Harden-TalimiPool.ps1                                  # preflight + dry run, changes nothing
  .\Harden-TalimiPool.ps1 -SelfTest                        # offline test of the permission model, needs no IIS
  .\Harden-TalimiPool.ps1 -AnonymousOnly -Apply -AcceptPoolRecycle   # STEP 1 (before Setup-Server.ps1 -Apply): only IUSR -> pool identity, validated, with rollback
  .\Harden-TalimiPool.ps1 -Apply -AcceptPoolRecycle        # administrator, after review and approval
  .\Harden-TalimiPool.ps1 -Rollback -AcceptPoolRecycle
  # manual rollback:
  appcmd set apppool "Talimi-Staging" /processModel.manualGroupMembership:false
  appcmd set config "Talimi-Staging" -section:system.webServer/security/authentication/anonymousAuthentication /userName:IUSR /commit:apphost
#>
[CmdletBinding()]
param(
  [switch]$Apply,
  [switch]$Rollback,
  [switch]$AcceptPoolRecycle,
  [switch]$NoAutoRollback,
  [switch]$SelfTest,
  [switch]$AnonymousOnly,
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
# The only reparse point allowed in the tree (Laravel storage:link). Its object must never be ACL-checked as code: reading a link path returns the TARGET's ACL (uploads, which the pool may write).
$AllowedLinks = @{ "$B\public\storage" = "$B\storage\app\public" }
function Get-CodeTargets([string]$Tree) { foreach ($p in (Get-TreeObjects $Tree)) { if (Test-IsLink $p) { continue }; if ((Get-Item -LiteralPath $p -Force).PSIsContainer) { $p } } }
$stateDir = "$Admin\iis-backup"; $stateFile = "$stateDir\pool-hardening-state.json"
$anonSection = 'system.webServer/security/authentication/anonymousAuthentication'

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

# ======================= IIS helpers =======================
$appcmd = Join-Path $env:windir 'system32\inetsrv\appcmd.exe'
if (-not (Test-Path $appcmd)) { throw 'appcmd.exe not found. Run this on the IIS server (use -SelfTest to test the model offline).' }
# NOTE: 'Ac' is a built-in alias of Add-Content and aliases win over functions, so the helper must have a unique name.
function Invoke-TalimiAppCmd([string[]]$CmdArgs) {
  $o = & $appcmd @CmdArgs 2>&1 | Out-String
  if ($LASTEXITCODE -ne 0) { throw "appcmd $($CmdArgs -join ' ') failed: $o" }
  $o.Trim()
}
function Get-PoolSetting([string]$attr) { try { Invoke-TalimiAppCmd @('list', 'apppool', $Pool, "/text:$attr") } catch { $null } }
function Assert-Administrator { if (-not ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole('Administrators')) { throw 'Run as Administrator.' } }
function Get-AnonymousUser { $x = Invoke-TalimiAppCmd @('list', 'config', $Site, "-section:$anonSection"); if ($x -match 'userName="([^"]*)"') { $Matches[1] } else { '' } }
function Set-AnonymousUser([string]$u) { Invoke-TalimiAppCmd @('set', 'config', $Site, "-section:$anonSection", "/userName:$u", '/commit:apphost') | Out-Null }
function Restore-FromState {
  if (-not (Test-Path $stateFile)) { throw "No state file at $stateFile. Manual rollback: see the .EXAMPLE section of this script." }
  $st = Get-Content $stateFile -Raw | ConvertFrom-Json
  Invoke-TalimiAppCmd @('set', 'apppool', $Pool, "/processModel.manualGroupMembership:$($st.manualGroupMembership)") | Out-Null
  Write-Host "manualGroupMembership restored to $($st.manualGroupMembership)"
  if ($st.anonymousChanged) { Set-AnonymousUser $st.anonymousUserName; Write-Host "Site '$Site' anonymous identity restored to '$($st.anonymousUserName)'" }
}

Write-Host ($(if ($Rollback) { '*** ROLLBACK ***' } elseif ($Apply) { '*** APPLYING ***' } else { '*** DRY RUN / PREFLIGHT: read-only, nothing is changed ***' })) -ForegroundColor Yellow
if ($Rollback) {
  Assert-Administrator
  if (-not $AcceptPoolRecycle) { throw 'Rollback recycles the Talimi pool. Re-run with -AcceptPoolRecycle.' }
  Restore-FromState; exit 0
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
$anonUser = Get-AnonymousUser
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

Write-Host "`n== 6. Commands that -Apply would run (Talimi only) ==" -ForegroundColor Cyan
Write-Host "  appcmd list apppool `"$Pool`" /config /xml        (export to $stateDir\apppool-before.xml)"
if ($anonNeedsChange) { Write-Host "  appcmd set config `"$Site`" -section:$anonSection /userName:`"`" /commit:apphost" }
if (-not $AnonymousOnly) { Write-Host "  appcmd set apppool `"$Pool`" /processModel.manualGroupMembership:true" }
Write-Host "  validate: GET $ApiUrl/up, /api/v1/plans, a safe static asset (never .htaccess); php-cgi.exe owner must be IIS APPPOOL\$Pool; automatic revert on any failure"
Write-Host "  rollback: .\Harden-TalimiPool.ps1 -Rollback -AcceptPoolRecycle"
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
New-Item -ItemType Directory -Force -Path $stateDir | Out-Null
Invoke-TalimiAppCmd @('list', 'apppool', $Pool, '/config', '/xml') | Set-Content "$stateDir\apppool-before.xml" -Encoding utf8
Invoke-TalimiAppCmd @('list', 'config', $Site, "-section:$anonSection") | Set-Content "$stateDir\anonymous-before.txt" -Encoding utf8
$state = [ordered]@{ at = (Get-Date -Format s); pool = $Pool; manualGroupMembership = $mgm; anonymousChanged = $anonNeedsChange; anonymousUserName = $anonUser }
if (Test-Path $stateFile) {
  $old = Get-Content $stateFile -Raw | ConvertFrom-Json
  if ($old.anonymousChanged -and -not $anonNeedsChange) { $state = [ordered]@{ at = $old.at; pool = $Pool; manualGroupMembership = $old.manualGroupMembership; anonymousChanged = $true; anonymousUserName = $old.anonymousUserName } }   # keep the ORIGINAL values of an interrupted earlier run
  else { Copy-Item $stateFile "$stateDir\pool-hardening-state.$(Get-Date -Format yyyyMMdd-HHmmss).json" }
}
$state | ConvertTo-Json | Set-Content $stateFile -Encoding ascii

try {
  if ($anonNeedsChange) { Set-AnonymousUser '' }
  if (-not $AnonymousOnly) { Invoke-TalimiAppCmd @('set', 'apppool', $Pool, '/processModel.manualGroupMembership:true') | Out-Null }
  Write-Host 'Applied. IIS recycles the Talimi pool; validating...' -ForegroundColor Yellow
  Start-Sleep -Seconds 15
  $ok = $false
  foreach ($i in 1..6) {
    try {
      $r1 = Invoke-WebRequest "$ApiUrl/up" -UseBasicParsing -TimeoutSec 20
      $r2 = Invoke-WebRequest "$ApiUrl/api/v1/plans" -UseBasicParsing -TimeoutSec 30
      if ($r1.StatusCode -eq 200 -and $r2.StatusCode -eq 200) { $ok = $true; break }
    } catch { Start-Sleep -Seconds 10 }
  }
  if (-not $ok) { throw 'Health check failed after the change (/up or /api/v1/plans).' }
  # static files must still be served now that anonymous requests run as the pool identity (not IUSR).
  # Only a safe, visible, allow-listed asset is requested (never .htaccess / dot-files / config); the dedicated health file must return its exact content.
  $asset = Get-SafeStaticAsset "$B\public"
  if (-not $asset) { throw 'No safe static asset in public (see preflight).' }
  $r3 = Invoke-WebRequest "$ApiUrl/$($asset.Name)" -UseBasicParsing -TimeoutSec 20
  if ($r3.StatusCode -ne 200) { throw "Static asset $($asset.Name) returned HTTP $($r3.StatusCode), expected 200." }
  if ($asset.Dedicated) {
    $body = if ($r3.Content -is [byte[]]) { [Text.Encoding]::UTF8.GetString($r3.Content) } else { [string]$r3.Content }
    if ($body.Trim() -ne $asset.ExpectedContent) { throw "Static asset $($asset.Name) returned unexpected content." }
  }
  Write-Host "  static asset OK: $($asset.Name) (HTTP 200$(if ($asset.Dedicated) { ', exact content' }))"
  $after = @(Get-CimInstance Win32_Process -Filter "Name='php-cgi.exe'" | Where-Object { $_.ExecutablePath -like "$Root\*" })
  foreach ($p in $after) { $o = Invoke-CimMethod -InputObject $p -MethodName GetOwner; if ("$($o.Domain)\$($o.User)" -notlike "IIS APPPOOL\$Pool") { throw "php-cgi.exe still runs as $($o.Domain)\$($o.User), not the pool identity." } }
  if (-not $after.Count) { Write-Host 'Warning: no php-cgi.exe visible to confirm its owner; check manually.' -ForegroundColor Yellow }
  Write-Host 'Validation OK. Now run Audit-Isolation.ps1 and deploy\scripts\post-deploy-verify.mjs.' -ForegroundColor Green
} catch {
  Write-Host "FAILED: $($_.Exception.Message)" -ForegroundColor Red
  if (-not $NoAutoRollback) { Write-Host 'Reverting to the recorded values...' -ForegroundColor Yellow; Restore-FromState } else { Write-Host 'Auto-rollback disabled: run -Rollback -AcceptPoolRecycle.' -ForegroundColor Yellow }
  exit 1
}
