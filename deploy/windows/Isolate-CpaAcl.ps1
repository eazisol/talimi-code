<#
.SYNOPSIS
  Permanent, least-privilege isolation of the CPA site folder from Talimi on the SHARED VPS (both applications stay on this server).
  DEFAULT IS READ-ONLY: inventory + simulated plan + exact commands. Nothing changes unless -Apply -AcceptCpaChange -ApprovalRef <CPA owner approval>.

.DESCRIPTION
  What it changes (only with -Apply): the ACL of C:\inetpub\wwwroot\NOA and its children, nothing else:
    + CPA pool identity: Read/Execute on the tree, Modify only on -WritableDirs (confirmed by the CPA owner)
    - BUILTIN\IIS_IUSRS, BUILTIN\Users, Authenticated Users, Everyone: explicit entries removed (SYSTEM, Administrators and every other principal stay)
  What it never does: change IIS (pools, sites, bindings, membership), touch C:\Windows\Temp / C:\inetpub\temp / ASP.NET temporary files / any shared folder, use
  recursive icacls (a reparse point in the tree stops the run), restart anything, touch the database, or change Talimi.
  Sequence of -Apply: both applications healthy -> validated ACL backup (structure, hashes, live cross-check) -> add CPA-specific grants -> CPA health ->
  remove broad grants -> independent verification (no Talimi identity reads or writes any object; CPA reads everything; approved dirs writable; shared objects unchanged)
  -> CPA + Talimi health. ANY failure restores the backup, re-verifies and re-checks health; if that does not give healthy applications: CRITICAL, exit 2.
  Exit codes: 0 ok | 1 blocked or failed-but-restored-and-healthy | 2 CRITICAL | 3 not run (precondition).
  Requires a CPA-owner-approved change window for -Apply. -Rollback restores a backup set (also an owner-run alternative: icacls C:\inetpub\wwwroot /restore <set>\acl.txt).

.EXAMPLE
  .\Isolate-CpaAcl.ps1 -CpaUrls https://cpa.example/ -Report C:\Talimi-Admin\cpa-isolation\preflight.txt     # read-only
  .\Isolate-CpaAcl.ps1 -WritableDirs App_Data,uploads,logs -CpaUrls https://cpa.example/                      # read-only plan with the owner's list
  .\Isolate-CpaAcl.ps1 -Verify -WritableDirs App_Data,uploads,logs -CpaUrls https://cpa.example/              # read-only check of the current state
  .\Isolate-CpaAcl.ps1 -Apply -AcceptCpaChange -ApprovalRef CPA-OWNER-2026-11-xx -WritableDirs App_Data,uploads,logs -CpaUrls https://cpa.example/
  .\Isolate-CpaAcl.ps1 -Rollback -AcceptCpaChange -BackupDir C:\Talimi-Admin\cpa-isolation\cpa-acl-<id>
#>
[CmdletBinding()]
param(
  [switch]$Apply,
  [switch]$Verify,
  [switch]$Rollback,
  [switch]$AcceptCpaChange,
  [string]$ApprovalRef = '',
  [string]$BackupDir = '',
  [string[]]$WritableDirs = @(),
  [string[]]$IgnoreDirs = @(),
  [string[]]$CpaUrls = @(),
  [ValidateRange(7, 3650)][int]$RuntimeDays = 60,
  [ValidateSet('C:\inetpub\wwwroot\NOA')][string]$Root = 'C:\inetpub\wwwroot\NOA',
  [ValidateSet('CPA')][string]$CpaPool = 'CPA',
  [ValidateSet('Talimi-Staging')][string]$TalimiPool = 'Talimi-Staging',
  [string]$TalimiUrl = 'https://api-staging.talimi.co',
  [string]$BackupRoot = 'C:\Talimi-Admin\cpa-isolation',
  [string]$Report = ''
)
$ErrorActionPreference = 'Stop'
. "$PSScriptRoot\AclTools.ps1"
. "$PSScriptRoot\IisHardening.ps1"        # appcmd adapter (list verbs only here), Invoke-HealthRequest, Test-TalimiHealth
. "$PSScriptRoot\CpaIsolation.ps1"
if ($BackupRoot.TrimEnd('\') -like ($Root.TrimEnd('\') + '*')) { throw 'The backup root must not be inside the CPA tree.' }
$lines = New-Object System.Collections.Generic.List[string]
function Say([string]$t, [string]$color = '') { $lines.Add($t); if ($color) { Write-Host $t -ForegroundColor $color } else { Write-Host $t } }
function Resolve-Dir([string]$d) { if ([IO.Path]::IsPathRooted($d)) { [IO.Path]::GetFullPath($d).TrimEnd('\') } else { [IO.Path]::GetFullPath((Join-Path $Root $d)).TrimEnd('\') } }
function Get-PoolValue([string]$pool, [string]$attr) { try { Invoke-TalimiAppCmd @('list', 'apppool', $pool, "/text:$attr") } catch { '' } }
function Resolve-Sid([string]$account) { try { (New-Object Security.Principal.NTAccount($account)).Translate([Security.Principal.SecurityIdentifier]).Value } catch { $null } }
function Assert-Administrator { if (-not ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole('Administrators')) { throw 'Run as Administrator.' } }
$wdirs = @($WritableDirs | ForEach-Object { Resolve-Dir $_ }); $idirs = @($IgnoreDirs | ForEach-Object { Resolve-Dir $_ })
$script:Exit = 0
Say $(if ($Rollback) { '*** CPA ISOLATION: ROLLBACK ***' } elseif ($Apply) { '*** CPA ISOLATION: APPLYING (approved window) ***' } elseif ($Verify) { '*** CPA ISOLATION: VERIFY (read-only) ***' } else { '*** CPA ISOLATION: READ-ONLY INVENTORY + PLAN ***' }) 'Yellow'

# ---------------- rollback ----------------
if ($Rollback) {
  Assert-Administrator
  if (-not $AcceptCpaChange) { throw 'Rollback rewrites the CPA ACLs. Re-run with -AcceptCpaChange.' }
  if (-not $BackupDir) { throw '-BackupDir is required (the cpa-acl-<id> folder).' }
  Assert-UnderRoots $BackupDir @($BackupRoot)
  [void](Restore-AclBackup $BackupDir @($Root, $BackupRoot) -Apply)
  Say 'ACLs restored and verified against the backup. Now check CPA and Talimi in the browser / with -Verify.' 'Green'; exit 0
}

# ---------------- read-only inventory ----------------
if (-not (Test-Path $script:AppCmdPath)) { throw 'appcmd.exe not found. Run this on the IIS server.' }
if (-not (Test-Path -LiteralPath $Root)) { throw "CPA folder not found: $Root" }
Say "`n== 1. CPA application pool '$CpaPool' (identity and token) ==" 'Cyan'
$cpaId = Get-PoolValue $CpaPool 'processModel.identityType'; $cpaUser = Get-PoolValue $CpaPool 'processModel.userName'; $cpaMgm = Get-PoolValue $CpaPool 'processModel.manualGroupMembership'
Say ("  state={0} identityType={1} userName={2} manualGroupMembership={3} runtime={4}" -f (Get-PoolValue $CpaPool 'state'), $cpaId, $(if ($cpaUser) { $cpaUser } else { '(none)' }), $cpaMgm, (Get-PoolValue $CpaPool 'managedRuntimeVersion'))
$cpaSid = switch ($cpaId) { 'ApplicationPoolIdentity' { Resolve-Sid "IIS APPPOOL\$CpaPool" } 'SpecificUser' { Resolve-Sid $cpaUser } 'NetworkService' { 'S-1-5-20' } 'LocalService' { 'S-1-5-19' } default { $null } }
if (-not $cpaSid) { throw "Cannot determine a safe CPA worker identity (identityType '$cpaId'). LocalSystem is refused; resolve the pool identity first." }
Say "  CPA worker SID: $cpaSid"
$cpaTok = @('S-1-1-0', 'S-1-5-32-545', 'S-1-5-11', $cpaSid); if ($cpaMgm -ne 'true') { $cpaTok += 'S-1-5-32-568' }
Say "`n== 2. Sites and applications that use the CPA pool or the CPA folder ==" 'Cyan'
$appXml = [xml](Invoke-TalimiAppCmd @('list', 'app', '/xml')); $vdXml = [xml](Invoke-TalimiAppCmd @('list', 'vdir', '/xml'))
$apps = @($appXml.SelectNodes('//APP') | ForEach-Object { [pscustomobject]@{ App = $_.GetAttribute('APP.NAME'); Site = $_.GetAttribute('SITE.NAME'); Pool = $_.GetAttribute('APPPOOL.NAME') } })
$apps | Where-Object { $_.Pool -eq $CpaPool } | ForEach-Object { Say "  CPA pool serves: app '$($_.App)' of site '$($_.Site)'" }
$foreignOnPool = @($apps | Where-Object { $_.Pool -eq $CpaPool -and $_.Site -notmatch 'NOA|CPA' }); $foreignOnPool | ForEach-Object { Say "  NOTE: the CPA pool also serves '$($_.App)'" 'Yellow' }
$vds = @($vdXml.SelectNodes('//VDIR') | ForEach-Object { [pscustomobject]@{ Name = $_.GetAttribute('VDIR.NAME'); App = $_.GetAttribute('APP.NAME'); Path = $_.GetAttribute('physicalPath') } })
$cpaApps = @($apps | Where-Object { $_.Pool -eq $CpaPool } | ForEach-Object { $_.App })
$cpaVdirs = @($vds | Where-Object { $_.Path -and (($cpaApps -contains $_.App) -or $_.Path -like ($Root + '*')) })
$cpaVdirs | ForEach-Object { Say "  physical path: $($_.Path)  ($($_.Name))" }
$outsideTree = @($cpaVdirs | Where-Object { $_.Path -notlike ($Root + '*') }); $outsideTree | ForEach-Object { Say "  OUTSIDE the tree this tool changes: $($_.Path) - the CPA owner must review it separately" 'Yellow' }
$otherUsers = @($vds | Where-Object { $_.Path -like ($Root + '*') -and $cpaApps -notcontains $_.App }); $otherUsers | ForEach-Object { Say "  WARNING: another application ($($_.App)) uses a path inside the CPA tree: $($_.Path)" 'Red' }
$siteName = (@($apps | Where-Object { $_.Pool -eq $CpaPool } | Select-Object -First 1 | ForEach-Object { $_.Site }))[0]
$anon = ''; if ($siteName) { try { $x = Invoke-TalimiAppCmd @('list', 'config', $siteName, "-section:$script:AnonSection"); if ($x -match 'userName="([^"]*)"') { $anon = $Matches[1] } } catch { $anon = '?' } }
Say "  CPA site '$siteName' anonymous identity: '$anon' (empty = pool identity)"
$extraReaders = @(); if ($anon -eq 'IUSR') { $extraReaders = @('S-1-5-17'); $cpaTok += 'S-1-5-17'; Say '  CPA serves static content as IUSR: IUSR gets Read/Execute on the CPA tree (it keeps today''s read); it is NOT written.' 'Yellow' }
Say "`n== 3. Talimi identities (measured, not assumed) ==" 'Cyan'
$tMgm = Get-PoolValue $TalimiPool 'processModel.manualGroupMembership'; $tPoolSid = Resolve-Sid "IIS APPPOOL\$TalimiPool"
if (-not $tPoolSid) { throw "Cannot resolve IIS APPPOOL\$TalimiPool." }
$tAnon = ''; try { $x = Invoke-TalimiAppCmd @('list', 'config', $TalimiPool, "-section:$script:AnonSection"); if ($x -match 'userName="([^"]*)"') { $tAnon = $Matches[1] } } catch { $tAnon = '?' }
$talTok = [ordered]@{}
$talTok["pool IIS APPPOOL\$TalimiPool"] = @('S-1-1-0', 'S-1-5-32-545', 'S-1-5-11', $tPoolSid) + $(if ($tMgm -ne 'true') { @('S-1-5-32-568') } else { @() })
if ($tAnon -ne '') { $talTok['anonymous identity ' + $tAnon] = @('S-1-1-0', 'S-1-5-32-545', 'S-1-5-11', 'S-1-5-17', 'S-1-5-32-568') }
$iisUsrs = @(); try { $iisUsrs = @(Get-LocalGroupMember -Group 'IIS_IUSRS' | ForEach-Object { $_.SID.Value }) } catch { }
foreach ($acct in 'svc-talimi-deploy', 'svc-talimi-worker') { $s = Resolve-Sid $acct; if ($s) { $talTok[$acct] = @('S-1-1-0', 'S-1-5-32-545', 'S-1-5-11', $s) + $(if ($iisUsrs -contains $s) { @('S-1-5-32-568') } else { @() }) } else { Say "  ($acct does not exist on this host)" } }
$talTok.Keys | ForEach-Object { Say ("  {0}: token SIDs = {1}" -f $_, ($talTok[$_] -join ', ')) }
Say "  Talimi pool manualGroupMembership=$tMgm (left exactly as it is); Talimi anonymous identity='$tAnon'"
Say "`n== 4. Runtime inventory of the CPA tree (names and counts only; no file content, no secret values) ==" 'Cyan'
$model = Get-CpaTreeModel $Root
$files = @($model | Where-Object { -not $_.IsLink -and -not $_.IsDir })
$files | Group-Object { [IO.Path]::GetExtension($_.Path).ToLowerInvariant() } | Sort-Object Count -Descending | Select-Object -First 12 | ForEach-Object { Say ("  {0,-8} {1}" -f $(if ($_.Name) { $_.Name } else { '(none)' }), $_.Count) }
$dataFiles = @($files | Where-Object { $_.Path -match '\.(mdb|accdb|sqlite3?|db|mdf|ldf|sdf)$' }); if ($dataFiles.Count) { Say "  FILE-BASED DATABASES ($($dataFiles.Count)): their folders need the CPA worker's write access:" 'Yellow'; $dataFiles | Select-Object -First 8 | ForEach-Object { Say "    $($_.Path)" } }
$recent = $files | Where-Object { $_.Modified -and $_.Modified -gt (Get-Date).ToUniversalTime().AddDays(-$RuntimeDays) } | ForEach-Object { Split-Path $_.Path -Parent } | Group-Object | Sort-Object Count -Descending
Say "  directories with files changed in the last $RuntimeDays days (= runtime writes; these must be in -WritableDirs unless deployment-only):"
$recent | Select-Object -First 15 | ForEach-Object { Say ("    {0}  ({1} file(s))" -f $_.Name, $_.Count) }
$namesLike = @($model | Where-Object { $_.IsDir -and -not $_.IsLink -and $_.Path -match '\\(App_Data|uploads?|logs?|temp|tmp|cache|files|documents|attachments|export|backup)s?$' } | ForEach-Object { $_.Path }); if ($namesLike.Count) { Say '  directories whose names suggest writes (for the owner to confirm):'; $namesLike | Select-Object -First 12 | ForEach-Object { Say "    $_" } }
$wc = Join-Path $Root 'web.config'; if (Test-Path -LiteralPath $wc) { try { $x = [xml](Get-Content -LiteralPath $wc -Raw); $cs = @($x.SelectNodes('//connectionStrings/add') | ForEach-Object { $_.name }); Say ("  web.config: connectionStrings names = {0}; appSettings keys = {1} (values are never printed)" -f ($cs -join ','), @($x.SelectNodes('//appSettings/add')).Count) } catch { Say '  web.config could not be parsed (not printed).' } }
try { $svc = @(Get-CimInstance Win32_Service -ErrorAction Stop | Where-Object { $_.PathName -like '*NOA*' }); $svc | ForEach-Object { Say "  SERVICE using NOA: $($_.Name) runs as $($_.StartName)  (that account must keep access)" 'Yellow' } } catch { }
try { $tasks = @(Get-ScheduledTask -ErrorAction Stop | Where-Object { ($_.Actions | ForEach-Object { "$($_.Execute) $($_.Arguments)" }) -match 'NOA' }); $tasks | ForEach-Object { Say "  SCHEDULED TASK using NOA: $($_.TaskPath)$($_.TaskName) runs as $($_.Principal.UserId)  (that account must keep access)" 'Yellow' } } catch { }
$explicit = $model | Where-Object { -not $_.IsLink } | ForEach-Object { $_.Aces } | Where-Object { -not $_.Inherited -and $_.Allow } | Group-Object Sid | Sort-Object Count -Descending
Say '  principals with explicit entries (kept unless broad): ' ; $explicit | Select-Object -First 12 | ForEach-Object { Say ("    {0}  x{1}{2}" -f $_.Name, $_.Count, $(if ($script:CpaBroadSids.Contains($_.Name)) { "   <- BROAD ($($script:CpaBroadSids[$_.Name])), will be removed" } else { '' })) }

# ---------------- plan ----------------
Say "`n== 5. Simulated plan ==" 'Cyan'
$remove = @($script:CpaBroadSids.Keys)
$plan = New-CpaPlan -Model $model -Root $Root -RemoveSids $remove -CpaPoolSid $cpaSid -CpaToken $cpaTok -TalimiTokens $talTok -WritableDirs $wdirs -IgnoreDirs $idirs -RuntimeDays $RuntimeDays -ExtraReaderSids $extraReaders
Say ("  objects={0} reparse points={1} broad entries to remove={2}; CPA worker would lose READ on {3} / WRITE on {4} object(s) (WRITE loss on code is intended)" -f $plan.Objects, $plan.Links, $plan.BroadAcesToRemove, $plan.ReadLossCount, $plan.WriteLossCount)
foreach ($k in $plan.Exposure.Keys) { $e = $plan.Exposure[$k]; Say ("  {0}: reads {1} / writes {2} CPA object(s) TODAY  ->  reads {3} / writes {4} AFTER" -f $k, $e.ReadBefore, $e.WriteBefore, $e.ReadAfter, $e.WriteAfter) $(if ($e.WriteBefore) { 'Red' } elseif ($e.ReadBefore) { 'Yellow' } else { 'Green' }) }
if ($plan.RuntimeUncovered.Count) {
  $prop = @($plan.RuntimeUncovered | Sort-Object { $_.Length } | Where-Object { $d = $_; -not ($wdirs | Where-Object { Test-UnderPath $d $_ }) })
  $top = New-Object System.Collections.Generic.List[string]; foreach ($d in $prop) { if (-not ($top | Where-Object { Test-UnderPath $d $_ })) { $top.Add($d) } }
  Say "`n  EVIDENCE-BASED CANDIDATES for -WritableDirs (files changed in the last $RuntimeDays days; NOT a decision: the CPA owner must confirm each one, or name it in -IgnoreDirs if it is deployment-only):" 'Yellow'
  $top | ForEach-Object { Say "    $_" 'Yellow' }
}
if ($plan.Blockers.Count) { Say "`nBLOCKERS (nothing is applied):" 'Red'; $plan.Blockers | ForEach-Object { Say "  - $_" 'Red' } }
else { Say '  No blockers.' 'Green' }

# ---------------- health adapters ----------------
$baseline = @{}; foreach ($u in $CpaUrls) { $baseline[$u] = (Invoke-HealthRequest $u 30).Status }
$cpaHealth = { $bad = @(); foreach ($u in $CpaUrls) { $ok = $false; for ($i = 0; $i -lt 4 -and -not $ok; $i++) { $s = (Invoke-HealthRequest $u 30).Status; $ok = ($s -eq $baseline[$u] -and $s -ge 200 -and $s -lt 400); if (-not $ok) { Wait-Seconds 5 } }; if (-not $ok) { $bad += "$u=$s (baseline $($baseline[$u]))" } }; @{ Ok = ($bad.Count -eq 0 -and $CpaUrls.Count -gt 0); Detail = $(if ($CpaUrls.Count -eq 0) { 'no -CpaUrls given' } elseif ($bad.Count) { $bad -join ', ' } else { 'all CPA URLs unchanged and healthy' }) } }
$talimiHealth = { $h = Test-TalimiHealth $TalimiUrl $null $TalimiPool 4 5; @{ Ok = $h.Ok; Detail = (Format-HealthResults $h.Results) } }
$fpPaths = @('C:\inetpub\wwwroot', 'C:\inetpub', 'C:\Talimi-Staging', 'C:\Windows\Temp'); $fpFiles = @($script:AppHostConfigPath)

if ($Verify) {
  $v = Test-CpaIsolationState -Root $Root -RemoveSids $remove -CpaPoolSid $cpaSid -CpaToken $cpaTok -TalimiTokens $talTok -WritableDirs $wdirs
  Say "`n== Verification ==" 'Cyan'
  if ($v.Ok) { Say ("  OK: {0} object(s); no Talimi identity can read or write any CPA object; the CPA worker can read everything and write the approved directories." -f $v.Objects) 'Green' } else { $v.Problems | Select-Object -First 15 | ForEach-Object { Say "  - $_" 'Red' }; $script:Exit = 1 }
  $c = & $cpaHealth; $t = & $talimiHealth; Say "  CPA health: $($c.Detail)"; Say "  Talimi health: $($t.Detail)"
  if (-not $c.Ok -or -not $t.Ok) { $script:Exit = 1 }
  if ($Report) { Set-Content -LiteralPath $Report -Value $lines -Encoding ascii }
  exit $script:Exit
}
if (-not $Apply) {
  Say "`nCommands -Apply would run (CPA folder only; nothing recursive that follows links):" 'Cyan'
  Say "  backup : validated ACL backup of $Root -> $BackupRoot\cpa-acl-<id> (also usable with: icacls C:\inetpub\wwwroot /restore <set>\acl.txt)"
  Say "  add    : icacls `"$Root`" /grant `"*${cpaSid}:(OI)(CI)RX`" ; per writable dir: icacls <dir> /grant `"*${cpaSid}:(OI)(CI)M`" ; then link-safe per-object top-up"
  Say "  remove : in-process, per object, explicit Allow entries of $($remove -join ', ')"
  Say "  verify : no Talimi identity reads/writes any object; CPA reads all, writes approved dirs; shared objects unchanged; CPA + Talimi health"
  Say "  undo   : .\Isolate-CpaAcl.ps1 -Rollback -AcceptCpaChange -BackupDir $BackupRoot\cpa-acl-<id>"
  Say "`nDry run finished. Changes: none." 'Green'
  if ($Report) { Set-Content -LiteralPath $Report -Value $lines -Encoding ascii }
  exit $(if ($plan.Blockers.Count) { 1 } else { 0 })
}

# ---------------- apply ----------------
Assert-Administrator
if (-not $AcceptCpaChange -or -not $ApprovalRef) { throw 'Apply needs -AcceptCpaChange and -ApprovalRef <CPA owner approval reference>.' }
if (-not $CpaUrls.Count) { throw 'Apply needs -CpaUrls (the CPA pages that prove it keeps working).' }
$r = Invoke-CpaIsolation -Root $Root -Roots @($Root, $BackupRoot) -BackupRoot $BackupRoot -RemoveSids $remove -CpaPoolSid $cpaSid -CpaToken $cpaTok -TalimiTokens $talTok -WritableDirs $wdirs -IgnoreDirs $idirs -RuntimeDays $RuntimeDays -ExtraReaderSids $extraReaders `
  -FingerprintPaths $fpPaths -FingerprintFiles $fpFiles -CpaHealth $cpaHealth -TalimiHealth $talimiHealth -Apply -ApprovalRef $ApprovalRef
Say "`nOutcome: $($r.Outcome) (run $($r.RunId)). $($r.Message)" $(if ($r.Outcome -eq 'success') { 'Green' } elseif ($r.Outcome -eq 'critical') { 'Red' } else { 'Yellow' })
if ($Report) { Set-Content -LiteralPath $Report -Value $lines -Encoding ascii }
switch ($r.Outcome) { 'success' { exit 0 } 'critical' { exit 2 } default { exit 1 } }
