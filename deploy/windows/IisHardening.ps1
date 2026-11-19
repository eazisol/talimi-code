<#
.SYNOPSIS
  Library (dot-sourced; defines functions only) for the Talimi-only IIS hardening: exact snapshots of the Talimi pool and of the Talimi SITE's own
  applicationHost.config location, bounded pool start and HTTP health retries, verified rollback, per-run records and read-only diagnostics.

.DESCRIPTION
  Why this exists (VPS failure of Harden-TalimiPool.ps1 -Apply, Windows Server 2025):
   * The old rollback re-used the saved state of a PREVIOUS, completed run and therefore "restored" the anonymous identity to IUSR.
   * The old rollback only set two values: it never started a stopped pool and never checked health, so a site that WAS stopped stayed down.
   * The old code read the EFFECTIVE (merged) anonymous identity, so "inherited IUSR" and "explicit site override" were indistinguishable and the
     original could never be restored as "no override".
  Rules implemented here:
   * One immutable run record per run (runs\run-<id>.json) holding the snapshot taken at the start of THAT run. Old runs and the legacy
     pool-hardening-state.json are never reused to decide what to restore.
   * The snapshot reads the pool element and the <location path="<site>"> anonymousAuthentication element straight from applicationHost.config
     (read-only), so "no override", "override with userName empty" and "override with userName IUSR" are distinguished and restored exactly:
     no override -> `appcmd clear config ... /commit:apphost`; override -> its attributes are set back one by one.
   * After a rollback the live configuration is compared with the snapshot attribute by attribute; the pool is started (only the Talimi pool) with
     bounded attempts; every health endpoint is verified with bounded retries; if the site is still unhealthy the outcome is CRITICAL with diagnostics.
  Only the pool and the site named Talimi-Staging can be touched; every appcmd write names them explicitly. Nothing here touches CPA, IIS bindings,
  other pools or sites, services or the database. All waiting goes through Wait-Seconds and all external calls through small adapter functions so
  Test-IisHardening.ps1 can drive the whole flow against a simulator.
#>

$script:AppHostConfigPath = Join-Path $env:windir 'System32\inetsrv\config\applicationHost.config'
$script:AppCmdPath = Join-Path $env:windir 'System32\inetsrv\appcmd.exe'
$script:AnonSection = 'system.webServer/security/authentication/anonymousAuthentication'

# ---------------- adapters (overridden by the tests) ----------------
# NOTE: 'Ac' is a built-in alias of Add-Content and aliases win over functions, so the helper must have a unique name.
function Invoke-TalimiAppCmd([string[]]$CmdArgs) {
  if (-not (Test-Path $script:AppCmdPath)) { throw 'appcmd.exe not found. Run this on the IIS server.' }
  $o = & $script:AppCmdPath @CmdArgs 2>&1 | Out-String
  if ($LASTEXITCODE -ne 0) { throw "appcmd $($CmdArgs -join ' ') failed: $o" }
  $o.Trim()
}
function Wait-Seconds([double]$Seconds) { if ($Seconds -gt 0) { Start-Sleep -Milliseconds ([int]($Seconds * 1000)) } }
function Get-AppHostXml { $x = New-Object Xml.XmlDocument; $x.Load($script:AppHostConfigPath); $x }
# Returns the status code even for 4xx/5xx (Invoke-WebRequest throws for them) and never throws.
function Invoke-HealthRequest([string]$Url, [int]$TimeoutSec = 20) {
  try { $r = Invoke-WebRequest -Uri $Url -UseBasicParsing -TimeoutSec $TimeoutSec -ErrorAction Stop; [pscustomobject]@{ Status = [int]$r.StatusCode; Content = $(if ($r.Content -is [byte[]]) { [Text.Encoding]::UTF8.GetString($r.Content) } else { [string]$r.Content }); Error = '' } }
  catch { $code = 0; if ($_.Exception.Response) { try { $code = [int]$_.Exception.Response.StatusCode } catch { } }; [pscustomobject]@{ Status = $code; Content = ''; Error = ($_.Exception.Message -replace '\s+', ' ') } }
}
function Get-PhpCgiOwners([string]$Root) {
  @(Get-CimInstance Win32_Process -Filter "Name='php-cgi.exe'" -ErrorAction SilentlyContinue | Where-Object { $_.ExecutablePath -like "$Root\*" } | ForEach-Object { $o = Invoke-CimMethod -InputObject $_ -MethodName GetOwner; "$($o.Domain)\$($o.User)" })
}

function Assert-TalimiScope([string]$Pool, [string]$Site) { if ($Pool -ne 'Talimi-Staging' -or $Site -ne 'Talimi-Staging') { throw "Refusing: only the pool and site 'Talimi-Staging' may be inspected or changed (got pool '$Pool', site '$Site')." } }
function ConvertTo-Hash($o) {
  if ($null -eq $o) { return @{} }
  if ($o -is [hashtable]) { return $o }
  $h = @{}; if ($o -is [System.Collections.IDictionary]) { foreach ($k in $o.Keys) { $h[$k] = $o[$k] } } else { foreach ($p in $o.PSObject.Properties) { $h[$p.Name] = $p.Value } }; $h
}

# ---------------- pool state ----------------
function Get-PoolState([string]$Pool) { Assert-TalimiScope $Pool 'Talimi-Staging'; try { Invoke-TalimiAppCmd @('list', 'apppool', $Pool, '/text:state') } catch { 'Unknown' } }

# Bounded start: waits up to StartTimeoutSec for 'Started'; if the pool is Stopped/Unknown, starts ONLY the Talimi pool (at most StartAttempts times).
function Ensure-PoolStarted([string]$Pool, [int]$StartTimeoutSec = 60, [int]$StartAttempts = 2, [double]$PollSec = 3) {
  Assert-TalimiScope $Pool 'Talimi-Staging'
  $starts = 0; $state = 'Unknown'
  for ($attempt = 0; $attempt -le $StartAttempts; $attempt++) {
    $polls = [Math]::Max(1, [int][Math]::Ceiling($StartTimeoutSec / [Math]::Max(0.5, $PollSec)))
    for ($k = 0; $k -lt $polls; $k++) {
      $state = Get-PoolState $Pool
      if ($state -eq 'Started') { return [pscustomobject]@{ Started = $true; State = $state; ExplicitStarts = $starts } }
      if ($state -in 'Stopped', 'Unknown') { break }                         # not going to start by itself: act now
      Wait-Seconds $PollSec                                                   # Starting / Stopping: give WAS time (bounded)
    }
    if ($attempt -lt $StartAttempts) { try { [void](Invoke-TalimiAppCmd @('start', 'apppool', $Pool)); $starts++ } catch { } ; Wait-Seconds $PollSec }
  }
  [pscustomobject]@{ Started = ((Get-PoolState $Pool) -eq 'Started'); State = (Get-PoolState $Pool); ExplicitStarts = $starts }
}

# ---------------- exact snapshots from applicationHost.config ----------------
function Get-IisSnapshot([string]$Pool, [string]$Site) {
  Assert-TalimiScope $Pool $Site
  $xml = Get-AppHostXml
  $poolNode = $xml.SelectSingleNode("/configuration/system.applicationHost/applicationPools/add[@name='$Pool']")
  if (-not $poolNode) { throw "Application pool '$Pool' was not found in applicationHost.config" }
  $poolAttrs = [ordered]@{}; foreach ($a in $poolNode.Attributes) { $poolAttrs[$a.Name] = $a.Value }
  $pm = [ordered]@{}; $pmNode = $poolNode.SelectSingleNode('processModel'); if ($pmNode) { foreach ($a in $pmNode.Attributes) { $pm[$a.Name] = $a.Value } }
  $children = [ordered]@{}; foreach ($c in $poolNode.ChildNodes) { if ($c.NodeType -eq 'Element' -and $c.Name -ne 'processModel') { $children[$c.Name] = $c.OuterXml } }
  $anonNode = $xml.SelectSingleNode("/configuration/location[@path='$Site']/system.webServer/security/authentication/anonymousAuthentication")
  $anonAttrs = [ordered]@{}; if ($anonNode) { foreach ($a in $anonNode.Attributes) { $anonAttrs[$a.Name] = $a.Value } }
  $eff = ''
  try { $x = Invoke-TalimiAppCmd @('list', 'config', $Site, "-section:$script:AnonSection"); if ($x -match 'userName="([^"]*)"') { $eff = $Matches[1] } } catch { $eff = '?' }
  [pscustomobject]@{
    schema = 1; takenAt = (Get-Date -Format s); pool = $Pool; site = $Site; poolState = (Get-PoolState $Pool)
    poolAttributes = $poolAttrs; processModel = $pm; manualGroupMembership = $(if ($pm.Contains('manualGroupMembership')) { [string]$pm['manualGroupMembership'] } else { 'false' })
    poolChildren = $children; anonOverride = [bool]$anonNode; anonAttributes = $anonAttrs; effectiveAnonUser = $eff
  }
}
# Differences between two snapshots (pool state and time are deliberately not part of the comparison). Empty = identical configuration.
function Compare-IisSnapshot($A, $B) {
  $d = New-Object System.Collections.Generic.List[string]
  $cmp = { param($name, $x, $y) $hx = ConvertTo-Hash $x; $hy = ConvertTo-Hash $y; foreach ($k in (@($hx.Keys) + @($hy.Keys) | Select-Object -Unique)) { $vx = if ($hx.ContainsKey($k)) { [string]$hx[$k] } else { '<absent>' }; $vy = if ($hy.ContainsKey($k)) { [string]$hy[$k] } else { '<absent>' }; if ($vx -ne $vy) { $d.Add("$name.$k : '$vx' vs '$vy'") } } }
  & $cmp 'poolAttributes' $A.poolAttributes $B.poolAttributes
  & $cmp 'processModel' $A.processModel $B.processModel
  & $cmp 'poolChildren' $A.poolChildren $B.poolChildren
  if ([bool]$A.anonOverride -ne [bool]$B.anonOverride) { $d.Add("site anonymousAuthentication override : present=$([bool]$A.anonOverride) vs present=$([bool]$B.anonOverride)") }
  & $cmp 'site.anonymousAuthentication' $A.anonAttributes $B.anonAttributes
  @($d)
}
# Restores ONLY what differs from the snapshot, using the exact config location: pool attribute, or the site's own apphost override.
function Restore-IisSnapshot($Snap, [string]$Pool, [string]$Site) {
  Assert-TalimiScope $Pool $Site
  $live = Get-IisSnapshot $Pool $Site; $actions = New-Object System.Collections.Generic.List[string]
  if ([string]$live.manualGroupMembership -ne [string]$Snap.manualGroupMembership) {
    [void](Invoke-TalimiAppCmd @('set', 'apppool', $Pool, "/processModel.manualGroupMembership:$($Snap.manualGroupMembership)")); $actions.Add("pool manualGroupMembership -> $($Snap.manualGroupMembership)")
  }
  $want = ConvertTo-Hash $Snap.anonAttributes; $have = ConvertTo-Hash $live.anonAttributes
  if (-not [bool]$Snap.anonOverride) {
    if ([bool]$live.anonOverride) { [void](Invoke-TalimiAppCmd @('clear', 'config', $Site, "-section:$script:AnonSection", '/commit:apphost')); $actions.Add('site anonymousAuthentication override removed (there was none originally)') }
  } else {
    foreach ($k in $want.Keys) {
      if (-not $have.ContainsKey($k) -or [string]$have[$k] -ne [string]$want[$k]) { [void](Invoke-TalimiAppCmd @('set', 'config', $Site, "-section:$script:AnonSection", "/$($k):$($want[$k])", '/commit:apphost')); $actions.Add("site anonymousAuthentication $k -> '$($want[$k])'") }
    }
  }
  @($actions)
}

# ---------------- health ----------------
function Format-HealthResults($Results) { (@($Results.GetEnumerator() | ForEach-Object { "{0}={1}{2}" -f $_.Key, $_.Value.Status, $(if ($_.Value.Note) { " ($($_.Value.Note))" } else { '' }) })) -join ', ' }
# Bounded HTTP checks (/up, /api/v1/plans, the safe static asset with exact content). Stops early if the pool is seen Stopped (a crash loop will not heal by waiting).
function Test-TalimiHealth([string]$ApiUrl, $Asset, [string]$Pool, [int]$Retries = 8, [double]$DelaySec = 8) {
  $last = [ordered]@{}; $stopped = $false
  $attempts = 0
  for ($i = 1; $i -le $Retries; $i++) {
    $attempts = $i; $res = [ordered]@{}
    $u = Invoke-HealthRequest "$ApiUrl/up"; $res['/up'] = [pscustomobject]@{ Ok = ($u.Status -eq 200); Status = $u.Status; Note = $u.Error }
    $p = Invoke-HealthRequest "$ApiUrl/api/v1/plans" 30; $res['/api/v1/plans'] = [pscustomobject]@{ Ok = ($p.Status -eq 200); Status = $p.Status; Note = $p.Error }
    if ($Asset) {
      $s = Invoke-HealthRequest "$ApiUrl/$($Asset.Name)"; $ok = ($s.Status -eq 200); $note = ''
      if ($ok -and $Asset.Dedicated -and $s.Content.Trim() -ne $Asset.ExpectedContent) { $ok = $false; $note = 'unexpected content' }
      $res["/$($Asset.Name)"] = [pscustomobject]@{ Ok = $ok; Status = $s.Status; Note = $(if ($note) { $note } else { $s.Error }) }
    }
    $last = $res
    if (@($res.Values | Where-Object { -not $_.Ok }).Count -eq 0) { return [pscustomobject]@{ Ok = $true; Attempts = $i; Results = $last; PoolStopped = $false } }
    if ((Get-PoolState $Pool) -eq 'Stopped') { $stopped = $true; break }
    if ($i -lt $Retries) { Wait-Seconds $DelaySec }
  }
  [pscustomobject]@{ Ok = $false; Attempts = $attempts; Results = $last; PoolStopped = $stopped }
}
function Test-PhpIdentity([string]$Root, [string]$Pool) {
  $owners = @(Get-PhpCgiOwners $Root); $bad = @($owners | Where-Object { $_ -notlike "IIS APPPOOL\$Pool" })
  [pscustomobject]@{ Ok = ($bad.Count -eq 0); Owners = $owners; Detail = $(if ($bad.Count) { "php-cgi.exe runs as $($bad -join ', '), not the pool identity" } elseif (-not $owners.Count) { 'no php-cgi.exe visible to confirm its owner (check manually)' } else { 'php-cgi.exe runs as the pool identity' }) }
}

# ---------------- diagnostics (read-only) ----------------
function Get-IisDiagnostics([string]$Pool, [int]$SinceMinutes = 120) {
  $sb = New-Object System.Text.StringBuilder
  $add = { param($t) [void]$sb.AppendLine($t) }
  & $add "== IIS diagnostics for pool '$Pool' (read-only) at $(Get-Date -Format s), last $SinceMinutes minutes =="
  try { & $add ("pool state: " + (Get-PoolState $Pool)) } catch { & $add "pool state: unreadable ($($_.Exception.Message))" }
  foreach ($a in 'failure.rapidFailProtection', 'failure.rapidFailProtectionInterval', 'failure.rapidFailProtectionMaxCrashes', 'processModel.manualGroupMembership', 'processModel.identityType', 'processModel.loadUserProfile') {
    try { & $add ("  {0} = {1}" -f $a, (Invoke-TalimiAppCmd @('list', 'apppool', $Pool, "/text:$a"))) } catch { & $add "  $a = (unreadable)" }
  }
  try { & $add "worker processes:"; & $add ((Invoke-TalimiAppCmd @('list', 'wp')) -split "`r?`n" | Where-Object { $_ -match [regex]::Escape($Pool) } | ForEach-Object { "  $_" } | Out-String) } catch { & $add "  (unreadable)" }
  $since = (Get-Date).AddMinutes(-$SinceMinutes)
  foreach ($log in 'System', 'Application') {
    try {
      $ev = @(Get-WinEvent -FilterHashtable @{ LogName = $log; StartTime = $since } -MaxEvents 600 -ErrorAction Stop | Where-Object { $_.ProviderName -match 'WAS|W3SVC|IIS|FastCGI|Application Error|\.NET Runtime|HTTP' -or $_.Message -match [regex]::Escape($Pool) -or $_.Message -match 'w3wp|php-cgi' } | Select-Object -First 40)
      & $add "$log log: $($ev.Count) relevant event(s)"
      foreach ($e in $ev) { & $add ("  {0} id={1} {2} :: {3}" -f $e.TimeCreated.ToString('s'), $e.Id, $e.ProviderName, (($e.Message -replace '\s+', ' ').Substring(0, [Math]::Min(320, ($e.Message -replace '\s+', ' ').Length)))) }
    } catch { & $add "$log log: none found or unreadable ($($_.Exception.Message -replace '\s+', ' '))" }
  }
  try {
    $he = Join-Path $env:windir 'System32\LogFiles\HTTPERR'; $f = Get-ChildItem $he -Filter 'httperr*.log' -ErrorAction Stop | Sort-Object LastWriteTime -Descending | Select-Object -First 1
    & $add "HTTPERR ($($f.Name)), last lines mentioning the pool or 503:"
    Get-Content $f.FullName -Tail 400 | Where-Object { $_ -match [regex]::Escape($Pool) -or $_ -match ' 503 ' } | Select-Object -Last 15 | ForEach-Object { & $add "  $_" }
  } catch { & $add 'HTTPERR: unreadable' }
  try {
    $cp = Get-PoolConfigPaths $Pool; & $add "generated pool configuration (WAS): $($cp.Dir)"
    foreach ($x in $cp.Dir, $cp.File) { if (Test-Path -LiteralPath $x) { & $add "  ACL $x"; foreach ($ace in (Get-Acl -LiteralPath $x).Access) { & $add ("    {0} {1} {2} inherited={3}" -f $ace.IdentityReference, $ace.AccessControlType, $ace.FileSystemRights, $ace.IsInherited) } } else { & $add "  (missing) $x" } }
  } catch { & $add "  generated pool configuration ACL: unreadable ($($_.Exception.Message -replace 's+', ' '))" }
  $sb.ToString()
}

# ---------------- run records ----------------
function Save-IisRun([string]$StateDir, $Run) { $d = Join-Path $StateDir 'runs'; New-Item -ItemType Directory -Force -Path $d | Out-Null; $Run.updatedAt = (Get-Date -Format s); $Run | ConvertTo-Json -Depth 8 | Set-Content -LiteralPath (Join-Path $d "run-$($Run.id).json") -Encoding ascii }
function Get-IisRuns([string]$StateDir) { $d = Join-Path $StateDir 'runs'; if (-not (Test-Path -LiteralPath $d)) { return @() }; @(Get-ChildItem -LiteralPath $d -Filter 'run-*.json' | Where-Object { $_.Name -notlike '*diagnostics*' } | Sort-Object Name | ForEach-Object { Get-Content -LiteralPath $_.FullName -Raw | ConvertFrom-Json }) }
function Select-RollbackRun([string]$StateDir, [string]$RunId = '') {
  $runs = @(Get-IisRuns $StateDir)
  if ($RunId) { $r = $runs | Where-Object { $_.id -eq $RunId } | Select-Object -First 1; if (-not $r) { throw "No run record '$RunId' in $StateDir\runs" }; return $r }
  $r = $runs | Where-Object { $_.status -in 'applied', 'validated', 'failed', 'rollback-failed' } | Select-Object -Last 1
  if (-not $r) { throw "No run record to roll back in $StateDir\runs. The legacy pool-hardening-state.json (if present) mixes runs and is NOT used. Manual restore: see docs/release/SECURITY-GATE.md 'IIS recovery'." }
  $r
}

# ---------------- rollback with verification ----------------
function Invoke-IisRollback($Snap, [string]$Pool, [string]$Site, [string]$ApiUrl, $Asset, [string]$Root, [int]$StartTimeoutSec = 60, [int]$StartAttempts = 2, [int]$HealthRetries = 8, [double]$HealthDelaySec = 8, [double]$PollSec = 3) {
  $actions = @(Restore-IisSnapshot $Snap $Pool $Site)
  $after = Get-IisSnapshot $Pool $Site; $diff = @(Compare-IisSnapshot $Snap $after)
  $st = Ensure-PoolStarted $Pool $StartTimeoutSec $StartAttempts $PollSec
  $h = Test-TalimiHealth $ApiUrl $Asset $Pool $HealthRetries $HealthDelaySec
  [pscustomobject]@{ Ok = ($diff.Count -eq 0 -and $st.Started -and $h.Ok); Actions = $actions; ConfigDifferences = $diff; PoolStarted = $st.Started; PoolState = $st.State; ExplicitStarts = $st.ExplicitStarts; Health = $h }
}

# ---------------- the hardening run ----------------
# Outcomes: success | refused (nothing changed) | rolled-back (change failed, configuration restored and site healthy) |
#           failed-no-rollback | critical (rollback could not return a healthy site; see diagnostics)
function Invoke-PoolHardening {
  param([string]$Pool, [string]$Site, [ValidateSet('AnonymousOnly', 'Full')][string]$Mode, [string]$ApiUrl, [string]$StateDir, $Asset, [string]$Root,
        [switch]$NoAutoRollback, [int]$StartTimeoutSec = 60, [int]$StartAttempts = 2, [int]$HealthRetries = 8, [double]$HealthDelaySec = 8, [int]$BaselineRetries = 3, [double]$PollSec = 3)
  Assert-TalimiScope $Pool $Site
  $id = (Get-Date -Format 'yyyyMMdd-HHmmss') + '-' + [guid]::NewGuid().ToString('N').Substring(0, 6)
  $before = Get-IisSnapshot $Pool $Site
  $res = { param($outcome, $err, $extra) [pscustomobject]@{ Outcome = $outcome; RunId = $id; Error = $err; Details = $extra } }
  # 1. nothing is changed unless the site is healthy RIGHT NOW (otherwise a failure could not be told apart from a pre-existing one)
  if ($before.poolState -ne 'Started') { return (& $res 'refused' "Pool '$Pool' is $($before.poolState), not Started. Nothing was changed. Start it and verify the site first." $null) }
  $h0 = Test-TalimiHealth $ApiUrl $Asset $Pool $BaselineRetries 5
  if (-not $h0.Ok) { return (& $res 'refused' ("The site is not healthy before the change ($(Format-HealthResults $h0.Results)). Nothing was changed.") $null) }
  # 2. an immutable record of THIS run, holding THIS run's snapshot
  $run = [ordered]@{ id = $id; mode = $Mode; startedAt = (Get-Date -Format s); updatedAt = ''; status = 'prepared'; pool = $Pool; site = $Site; error = ''; before = $before; after = $null; rollback = $null; diagnosticsFile = '' }
  Save-IisRun $StateDir $run
  try {
    # 3. the change (only the Talimi pool / the Talimi site)
    if ($before.effectiveAnonUser -eq 'IUSR') { [void](Invoke-TalimiAppCmd @('set', 'config', $Site, "-section:$script:AnonSection", '/userName:', '/commit:apphost')) }
    elseif ($before.effectiveAnonUser -ne '') { throw "The anonymous identity is '$($before.effectiveAnonUser)' (not IUSR, not the pool identity); refusing to change it." }
    if ($Mode -eq 'Full' -and $before.manualGroupMembership -ne 'true') { [void](Invoke-TalimiAppCmd @('set', 'apppool', $Pool, '/processModel.manualGroupMembership:true')) }
    $run.status = 'applied'; Save-IisRun $StateDir $run
    Write-Host 'Applied. IIS recycles the Talimi pool; waiting for it (bounded) and validating...' -ForegroundColor Yellow
    # 4. bounded pool start, then bounded health
    Wait-Seconds ([Math]::Min(5, $PollSec * 2))
    $st = Ensure-PoolStarted $Pool $StartTimeoutSec $StartAttempts $PollSec
    if (-not $st.Started) { throw "The Talimi pool did not reach the Started state (state: $($st.State), explicit starts: $($st.ExplicitStarts))." }
    $h = Test-TalimiHealth $ApiUrl $Asset $Pool $HealthRetries $HealthDelaySec
    if (-not $h.Ok) { throw "Health check failed after the change ($(Format-HealthResults $h.Results)$(if ($h.PoolStopped) { '; the pool stopped during validation' }))." }
    $php = Test-PhpIdentity $Root $Pool
    if (-not $php.Ok) { throw $php.Detail }
    $run.after = Get-IisSnapshot $Pool $Site; $run.status = 'validated'; Save-IisRun $StateDir $run
    return (& $res 'success' '' $php)
  } catch {
    $err = $_.Exception.Message
    Write-Host "Hardening step failed: $err" -ForegroundColor Red
    $diag = ''; try { $diag = Get-IisDiagnostics $Pool 60 } catch { $diag = "diagnostics failed: $($_.Exception.Message)" }
    $dfile = Join-Path (Join-Path $StateDir 'runs') "run-$id-diagnostics.txt"; try { Set-Content -LiteralPath $dfile -Value $diag -Encoding ascii; $run.diagnosticsFile = $dfile } catch { }
    $run.status = 'failed'; $run.error = ($err -replace '\s+', ' '); Save-IisRun $StateDir $run
    if ($NoAutoRollback) { return (& $res 'failed-no-rollback' $err $dfile) }
    Write-Host "Rolling back to the snapshot taken at the start of THIS run ($id)..." -ForegroundColor Yellow
    $rb = $null
    try { $rb = Invoke-IisRollback $before $Pool $Site $ApiUrl $Asset $Root $StartTimeoutSec $StartAttempts $HealthRetries $HealthDelaySec $PollSec } catch { $rb = [pscustomobject]@{ Ok = $false; Actions = @(); ConfigDifferences = @("rollback threw: $($_.Exception.Message)"); PoolStarted = $false; PoolState = (Get-PoolState $Pool); ExplicitStarts = 0; Health = $null } }
    $run.rollback = $rb
    if ($rb.Ok) { $run.status = 'rolled-back'; Save-IisRun $StateDir $run; return (& $res 'rolled-back' $err $rb) }
    $run.status = 'rollback-failed'
    $diag2 = ''; try { $diag2 = Get-IisDiagnostics $Pool 60 } catch { }
    try { Add-Content -LiteralPath $dfile -Value "`r`n== AFTER ROLLBACK ATTEMPT ==`r`n$diag2" -Encoding ascii } catch { }
    Save-IisRun $StateDir $run
    $msg = "CRITICAL: the change failed ($err) AND the rollback did not return a healthy site. Pool state: $($rb.PoolState). Remaining config differences: $(if ($rb.ConfigDifferences.Count) { $rb.ConfigDifferences -join '; ' } else { 'none' }). Health: $(if ($rb.Health) { Format-HealthResults $rb.Health.Results } else { 'not checked' }). Diagnostics: $dfile. Recovery: appcmd start apppool `"$Pool`"; then re-run Harden-TalimiPool.ps1 -Rollback -AcceptPoolRecycle -RunId $id."
    return (& $res 'critical' $msg $rb)
  }
}

# ---------------- access that dropping IIS_IUSRS would remove (read-only, differential) ----------------
function Get-PhpIniPaths([string]$IniFile) {
  $keys = 'upload_tmp_dir', 'sys_temp_dir', 'session.save_path', 'error_log', 'extension_dir', 'curl.cainfo', 'openssl.cafile'
  $out = New-Object System.Collections.Generic.List[object]
  if (-not (Test-Path -LiteralPath $IniFile)) { return @() }
  $dir = Split-Path $IniFile -Parent
  foreach ($line in (Get-Content -LiteralPath $IniFile)) {
    $m = [regex]::Match($line, '^\s*([A-Za-z_.]+)\s*=\s*(.*?)\s*$')
    if (-not $m.Success) { continue }
    $key = $m.Groups[1].Value; if ($keys -notcontains $key) { continue }
    $v = $m.Groups[2].Value
    if ($v.StartsWith('"')) { $e = $v.IndexOf('"', 1); $v = $(if ($e -gt 0) { $v.Substring(1, $e - 1) } else { $v.Trim('"') }) } else { $c = $v.IndexOf(';'); if ($c -ge 0) { $v = $v.Substring(0, $c) }; $v = $v.Trim() }
    if ($key -eq 'session.save_path') { $lv = [regex]::Match($v, '^\d+;(.+)$'); if ($lv.Success) { $v = $lv.Groups[1].Value } }
    if (-not $v) { continue }
    $path = $(if ([IO.Path]::IsPathRooted($v)) { $v } else { Join-Path $dir $v })
    $out.Add([pscustomobject]@{ Key = $key; Path = $path })
  }
  $out.ToArray()
}
# For each path: rights held by the token TODAY (with IIS_IUSRS) that the token AFTER the change would lose.
function Get-AccessLoss([string[]]$Paths, [string[]]$TokenToday, [string[]]$TokenAfter) {
  $R = [long](0x1 -bor 0x8 -bor 0x80); $W = [long](0x2 -bor 0x4 -bor 0x10 -bor 0x40 -bor 0x100 -bor 0x10000)
  foreach ($p in ($Paths | Select-Object -Unique)) {
    if (-not $p -or -not (Test-Path -LiteralPath $p)) { continue }
    try {
      $aces = @((Get-Acl -LiteralPath $p).Access)
      $calc = { param($tok) $a = [long]0; $dn = [long]0; foreach ($ace in $aces) { $s = $null; try { $s = $ace.IdentityReference.Translate([Security.Principal.SecurityIdentifier]).Value } catch { }; if ($s -and $tok -contains $s) { $b = [long][uint32]([int]$ace.FileSystemRights -band 0xFFFFFFFF); if ($ace.AccessControlType -eq 'Allow') { $a = $a -bor $b } else { $dn = $dn -bor $b } } }; $a -band (-bnot $dn) }
      $t = & $calc $TokenToday; $n = & $calc $TokenAfter
      $lost = @(); if (($t -band $R) -ne 0 -and ($n -band $R) -eq 0) { $lost += 'READ' }; if (($t -band $W) -ne 0 -and ($n -band $W) -eq 0) { $lost += 'WRITE' }
      if ($lost.Count) { [pscustomobject]@{ Path = $p; Lost = ($lost -join '+') } }
    } catch { }
  }
}

# ---------------- the pool's generated IIS configuration (WAS) and the temp-directory dependency ----------------
# Confirmed on the VPS: with manualGroupMembership=true the worker (no IIS_IUSRS) could not read C:\inetpub\temp\appPools\Talimi-Staging\Talimi-Staging.config
# (event 2307 -> WAS 5203 -> Rapid-Fail 5002 -> HTTP 503). The file carried "IIS APPPOOL\Talimi-Staging = Read", but the pool's OWN directory only granted IIS_IUSRS
# (inherited), so the worker could not list/open the directory (config change notification + file open). The minimum fix is ONE explicit read ACE for the
# Talimi pool SID on ONE directory: C:\inetpub\temp\appPools\Talimi-Staging. The shared parents (C:\inetpub, ...\temp, ...\appPools) are never changed.
$script:PoolConfigBase = 'C:\inetpub\temp\appPools'
function Get-PoolConfigPaths([string]$Pool, [string]$BaseDir = $script:PoolConfigBase) {
  Assert-TalimiScope $Pool 'Talimi-Staging'
  $dir = Join-Path $BaseDir $Pool
  [pscustomobject]@{ Dir = $dir; File = (Join-Path $dir "$Pool.config") }
}
function Get-TokenBits($Aces, [string[]]$TokenSids) {
  $a = [long]0; $d = [long]0
  foreach ($ace in $Aces) {
    $s = $null; try { $s = $ace.IdentityReference.Translate([Security.Principal.SecurityIdentifier]).Value } catch { }
    if ($s -and $TokenSids -contains $s) { $b = [long][uint32]([int]$ace.FileSystemRights -band 0xFFFFFFFF); if ($ace.AccessControlType -eq 'Allow') { $a = $a -bor $b } else { $d = $d -bor $b } }
  }
  $a -band (-bnot $d)
}
# pure decision: what the pool token is missing on the config directory / file (list + read attributes + read EA = 0x1 + 0x80 + 0x8)
function Get-ConfigAccessGaps([bool]$DirExists, $DirAces, [bool]$FileExists, $FileAces, [string[]]$TokenSids, [string]$DirPath, [string]$FilePath) {
  $need = [long](0x1 -bor 0x8 -bor 0x80); $gaps = New-Object System.Collections.Generic.List[string]
  if (-not $DirExists) { $gaps.Add("$DirPath does not exist: start the pool once as it is today so WAS creates it, then re-run (access cannot be proven for a missing directory)"); return $gaps.ToArray() }
  if (((Get-TokenBits $DirAces $TokenSids) -band $need) -ne $need) { $gaps.Add("the pool token cannot list/read the directory $DirPath (IIS_IUSRS is the only grantee; WAS 2307 -> 5203 -> 5002 -> HTTP 503)") }
  if ($FileExists -and ((Get-TokenBits $FileAces $TokenSids) -band $need) -ne $need) { $gaps.Add("the pool token cannot read $FilePath") }
  $gaps.ToArray()
}
function Test-PoolConfigAccess([string]$Pool, [string[]]$TokenSids, [string]$BaseDir = $script:PoolConfigBase) {
  $p = Get-PoolConfigPaths $Pool $BaseDir
  $dirEx = Test-Path -LiteralPath $p.Dir -PathType Container; $fileEx = Test-Path -LiteralPath $p.File -PathType Leaf
  $dAces = @(); $fAces = @()
  if ($dirEx) { try { $dAces = @((Get-Acl -LiteralPath $p.Dir).Access) } catch { return [pscustomobject]@{ Ok = $false; Gaps = @("cannot read the ACL of $($p.Dir): $($_.Exception.Message)"); Dir = $p.Dir; File = $p.File } } }
  if ($fileEx) { try { $fAces = @((Get-Acl -LiteralPath $p.File).Access) } catch { $fileEx = $false } }
  $gaps = @(Get-ConfigAccessGaps $dirEx $dAces $fileEx $fAces $TokenSids $p.Dir $p.File)
  [pscustomobject]@{ Ok = ($gaps.Count -eq 0); Gaps = $gaps; Dir = $p.Dir; File = $p.File }
}
# The ONE permitted ACL change: an explicit, inheritable READ ACE for the Talimi pool SID on its own generated-config directory. No /T, no other path, no other SID.
# -BackupDir receives an icacls /save of the directory's ACL first. -WhatIfOnly returns the commands without running anything.
function Grant-PoolConfigAccess([string]$Pool, [string]$PoolSid, [string]$BackupDir, [string]$BaseDir = $script:PoolConfigBase, [switch]$WhatIfOnly, [string]$SidPattern = '^S-1-5-82(-\d+){4,5}$') {
  $p = Get-PoolConfigPaths $Pool $BaseDir
  if ($PoolSid -notmatch $SidPattern) { throw "Refusing: '$PoolSid' is not an application-pool SID (S-1-5-82-...)." }
  if (-not (Test-Path -LiteralPath $p.Dir -PathType Container)) { throw "Refusing: $($p.Dir) does not exist." }
  if ((Get-Item -LiteralPath $p.Dir -Force).Attributes -band [IO.FileAttributes]::ReparsePoint) { throw "Refusing: $($p.Dir) is a link." }
  if ((Split-Path $p.Dir -Leaf) -ne $Pool) { throw 'Refusing: the directory is not the Talimi pool directory.' }
  $save = Join-Path $BackupDir ("poolconfig-acl-{0}.txt" -f (Get-Date -Format 'yyyyMMdd-HHmmss'))
  $cmds = @("icacls `"$($p.Dir)`" /save `"$save`"", "icacls `"$($p.Dir)`" /grant `"*${PoolSid}:(OI)(CI)(R)`"", "undo: icacls `"$($p.Dir)`" /remove:g *$PoolSid")
  if ($WhatIfOnly) { return $cmds }
  New-Item -ItemType Directory -Force -Path $BackupDir | Out-Null
  $o = & icacls.exe $p.Dir /save $save 2>&1 | Out-String; if ($LASTEXITCODE -ne 0) { throw "icacls /save failed: $o" }
  $o = & icacls.exe $p.Dir /grant "*${PoolSid}:(OI)(CI)(R)" 2>&1 | Out-String; if ($LASTEXITCODE -ne 0) { throw "icacls /grant failed: $o" }
  $cmds
}
# PHP falls back to C:\Windows\Temp when upload_tmp_dir / sys_temp_dir are unset. C:\Windows\Temp is a SHARED directory: it is never granted to the pool.
# Problem = a temp key left unset (or pointing into the Windows temp folder) while the pool token cannot write there.
function Get-TempDependencyProblems($IniPaths, [bool]$PoolCanWriteWinTemp, [string]$WinTemp = (Join-Path $env:windir 'Temp')) {
  $problems = New-Object System.Collections.Generic.List[string]
  if ($PoolCanWriteWinTemp) { return @() }
  $set = @{}; foreach ($i in @($IniPaths)) { $set[$i.Key] = $i.Path }
  foreach ($k in 'upload_tmp_dir', 'sys_temp_dir') { if (-not $set.ContainsKey($k)) { $problems.Add("php.ini does not set ${k}: PHP would use $WinTemp, which the pool cannot write without IIS_IUSRS. Set it to a Talimi folder (e.g. C:\Talimi-Staging\source\backend\storage\app\tmp); do NOT grant $WinTemp") } }
  foreach ($k in $set.Keys) { if ($k -in 'upload_tmp_dir', 'sys_temp_dir', 'session.save_path', 'error_log') { $v = [string]$set[$k]; if ($v.TrimEnd('\') -ieq $WinTemp.TrimEnd('\') -or $v -like ($WinTemp.TrimEnd('\') + '\*')) { $problems.Add("php.ini $k points into $WinTemp, which the pool cannot write without IIS_IUSRS") } } }
  $problems.ToArray()
}
