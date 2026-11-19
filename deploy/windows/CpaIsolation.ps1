<#
.SYNOPSIS
  Library (dot-sourced; defines functions only) for the permanent, least-privilege isolation of the CPA site folder from Talimi on the SHARED VPS:
  read-only model + plan, controlled apply with a validated backup, verification and rollback. Used by Isolate-CpaAcl.ps1 and Test-CpaIsolation.ps1.

.DESCRIPTION
  Design (see docs/release/CPA-ISOLATION.md):
   * The ONLY thing that changes is the ACL of the CPA site folder tree (C:\inetpub\wwwroot\NOA): the broad grants BUILTIN\IIS_IUSRS, BUILTIN\Users,
     NT AUTHORITY\Authenticated Users and Everyone are removed, and the CPA pool identity gets explicit rights instead (Read/Execute on the tree,
     Modify only on the directories the CPA owner confirms). Every other principal already on the tree (SYSTEM, Administrators, custom accounts) is kept as is.
   * No IIS setting, no pool, no Talimi object, no shared Windows/IIS folder (C:\Windows\Temp, C:\inetpub\temp, ASP.NET temporary files) is changed. The CPA pool
     keeps its IIS_IUSRS token membership, so every shared grant it relies on keeps working. Talimi is NOT changed either: it simply stops matching the
     removed grants (its token still carries IIS_IUSRS/Users, which no longer grant anything on CPA).
   * No recursive icacls: trees are walked with Get-TreeObjects (a link is listed, never entered) and written in-process (Remove-LinkSafeGrants / Add-LinkSafeGrant).
     Any reparse point inside the tree stops the run (a link target could be modified or could keep a broad grant).
   * Fail closed: the plan is simulated first. It is refused if the CPA token would lose READ anywhere, would lose WRITE on a directory with recent file
     changes that the owner did not list, if an owner is a broad principal, if administrators would lose control, or if any Talimi token would still read or write.
   * Apply = backup (validated, restorable) -> grants -> removals -> independent verification -> health of CPA and Talimi; any failure restores the backup and
     verifies again. Critical (manual recovery) is reported with exact commands when the restore itself cannot be verified.
  All external effects go through small adapter calls so Test-CpaIsolation.ps1 can drive everything against disposable folders.
#>

$script:CpaBroadSids = [ordered]@{ 'S-1-5-32-568' = 'BUILTIN\IIS_IUSRS'; 'S-1-5-32-545' = 'BUILTIN\Users'; 'S-1-5-11' = 'NT AUTHORITY\Authenticated Users'; 'S-1-1-0' = 'Everyone' }
$script:CpaR = [long](0x1 -bor 0x8 -bor 0x80)
$script:CpaW = [long](0x2 -bor 0x4 -bor 0x10 -bor 0x40 -bor 0x100 -bor 0x10000 -bor 0x40000 -bor 0x80000)
$script:CpaAdminSids = @('S-1-5-18', 'S-1-5-32-544')

function Get-CpaBits([long]$rights) {
  $r = [long][uint32]($rights -band 0xFFFFFFFF)
  if ($r -band 0x10000000) { $r = $r -bor $script:CpaW -bor $script:CpaR }
  if ($r -band 0x40000000) { $r = $r -bor $script:CpaW }
  if ($r -band 0x80000000) { $r = $r -bor $script:CpaR }
  $r
}

# ---------------- model of the tree (read-only) ----------------
# Node: Path, IsLink, Target, Owner (SID), Aces = list of @{ Sid; Allow; Bits; InheritOnly; Inherited }
function Get-CpaTreeModel([string]$Root) {
  $nodes = New-Object System.Collections.Generic.List[object]
  foreach ($p in @(Get-TreeObjects $Root)) {
    if (Test-IsLink $p) { $nodes.Add([pscustomobject]@{ Path = $p; IsLink = $true; Target = (@((Get-Item -LiteralPath $p -Force).Target)[0]); Owner = ''; Aces = @(); IsDir = $true; Modified = $null }); continue }
    $item = Get-Item -LiteralPath $p -Force -ErrorAction Stop
    $sec = $item.GetAccessControl([Security.AccessControl.AccessControlSections]::Access -bor [Security.AccessControl.AccessControlSections]::Owner)
    $aces = New-Object System.Collections.Generic.List[object]
    foreach ($a in @($sec.GetAccessRules($true, $true, [Security.Principal.SecurityIdentifier]))) {
      $aces.Add([pscustomobject]@{ Sid = $a.IdentityReference.Value; Allow = ($a.AccessControlType -eq 'Allow'); Bits = (Get-CpaBits ([long][int]$a.FileSystemRights)); InheritOnly = [bool]($a.PropagationFlags -band [Security.AccessControl.PropagationFlags]::InheritOnly); Inherited = [bool]$a.IsInherited })
    }
    $nodes.Add([pscustomobject]@{ Path = $p; IsLink = $false; Target = ''; Owner = $sec.GetOwner([Security.Principal.SecurityIdentifier]).Value; Aces = $aces.ToArray(); IsDir = [bool]$item.PSIsContainer; Modified = $item.LastWriteTimeUtc })
  }
  $nodes.ToArray()
}
# effective data rights of a token over ACEs (deny subtracted without ordering = conservative; inherit-only entries do not apply to the object itself)
function Get-CpaEffective($Aces, [string[]]$TokenSids) {
  $a = [long]0; $d = [long]0
  foreach ($ace in $Aces) {
    if ($ace.InheritOnly -or ($TokenSids -notcontains $ace.Sid)) { continue }
    if ($ace.Allow) { $a = $a -bor $ace.Bits } else { $d = $d -bor $ace.Bits }
  }
  $e = $a -band (-bnot $d)
  [pscustomobject]@{ Read = (($e -band $script:CpaR) -ne 0); Write = (($e -band $script:CpaW) -ne 0) }
}
function Test-UnderPath([string]$Path, [string]$Parent) { $p = $Path.TrimEnd([char]92); $q = $Parent.TrimEnd([char]92); ($p -ieq $q) -or $p.StartsWith($q + [char]92, [StringComparison]::OrdinalIgnoreCase) }

# ---------------- the plan (pure; no disk access except through the model) ----------------
# Params: Model, Root, RemoveSids, CpaPoolSid, CpaToken (SIDs of the CPA worker), TalimiTokens (name -> SIDs), WritableDirs (absolute), IgnoreDirs (absolute), RuntimeDays
# Returns: Blockers[], Warnings[], Counts, Exposure (before/after per Talimi identity), CpaLoss
function New-CpaPlan {
  param($Model, [string]$Root, [string[]]$RemoveSids, [string]$CpaPoolSid, [string[]]$CpaToken, $TalimiTokens, [string[]]$WritableDirs = @(), [string[]]$IgnoreDirs = @(), [int]$RuntimeDays = 60, [string[]]$ExtraReaderSids = @())
  $blockers = New-Object System.Collections.Generic.List[string]; $warn = New-Object System.Collections.Generic.List[string]
  $links = @($Model | Where-Object IsLink)
  foreach ($l in $links) { $blockers.Add("Reparse point inside the CPA tree: $($l.Path) -> $($l.Target). A link target outside the tree cannot be proven unchanged by an in-tree ACL change; the CPA owner must list and handle it (not followed, not changed).") }
  $nodes = @($Model | Where-Object { -not $_.IsLink })
  if (-not $nodes.Count) { $blockers.Add('The CPA tree is empty or unreadable.') }
  $cutoff = (Get-Date).ToUniversalTime().AddDays(-$RuntimeDays)
  $newAces = {
    param($n)
    $keep = New-Object System.Collections.Generic.List[object]
    foreach ($a in $n.Aces) { if ($RemoveSids -notcontains $a.Sid) { $keep.Add($a) } }
    foreach ($x in $ExtraReaderSids) { $keep.Add([pscustomobject]@{ Sid = $x; Allow = $true; Bits = $script:CpaR; InheritOnly = $false; Inherited = $false }) }     # e.g. IUSR when CPA serves static files anonymously
    if ($CpaPoolSid) {
      $keep.Add([pscustomobject]@{ Sid = $CpaPoolSid; Allow = $true; Bits = $script:CpaR; InheritOnly = $false; Inherited = $false })    # Read + Execute (traverse) on the whole tree
      foreach ($w in $WritableDirs) { if (Test-UnderPath $n.Path $w) { $keep.Add([pscustomobject]@{ Sid = $CpaPoolSid; Allow = $true; Bits = ($script:CpaR -bor $script:CpaW); InheritOnly = $false; Inherited = $false }) ; break } }
    }
    $keep.ToArray()
  }
  $exp = [ordered]@{}; foreach ($k in $TalimiTokens.Keys) { $exp[$k] = [ordered]@{ ReadBefore = 0; WriteBefore = 0; ReadAfter = 0; WriteAfter = 0; Examples = @() } }
  $readLoss = New-Object System.Collections.Generic.List[string]; $writeLoss = New-Object System.Collections.Generic.List[string]; $runtimeUncovered = New-Object System.Collections.Generic.List[string]
  $dirsWithRecent = @{}
  foreach ($n in $nodes) { if (-not $n.IsDir -and $n.Modified -and $n.Modified -gt $cutoff) { $dirsWithRecent[(Split-Path $n.Path -Parent)] = $true } }
  $adminOk = $false
  $allTalimiSids = @($TalimiTokens.Values | ForEach-Object { $_ })
  foreach ($n in $nodes) {
    $after = & $newAces $n
    $cb = Get-CpaEffective $n.Aces $CpaToken; $ca = Get-CpaEffective $after $CpaToken
    if ($cb.Read -and -not $ca.Read) { $readLoss.Add($n.Path) }
    if ($cb.Write -and -not $ca.Write) {
      $writeLoss.Add($n.Path)
      $dir = if ($n.IsDir) { $n.Path } else { Split-Path $n.Path -Parent }
      if ($dirsWithRecent.ContainsKey($dir) -and -not ($IgnoreDirs | Where-Object { Test-UnderPath $dir $_ })) { $runtimeUncovered.Add($dir) }
    }
    foreach ($k in $TalimiTokens.Keys) {
      $tb = Get-CpaEffective $n.Aces $TalimiTokens[$k]; $ta = Get-CpaEffective $after $TalimiTokens[$k]
      if ($tb.Read) { $exp[$k].ReadBefore++ }; if ($tb.Write) { $exp[$k].WriteBefore++ }
      if ($ta.Read) { $exp[$k].ReadAfter++ }; if ($ta.Write) { $exp[$k].WriteAfter++ }
      if (($ta.Read -or $ta.Write) -and $exp[$k].Examples.Count -lt 5) { $exp[$k].Examples += $n.Path }
    }
    if ($n.Path.TrimEnd([char]92) -ieq $Root.TrimEnd([char]92)) {
      $ad = Get-CpaEffective $after @('S-1-5-18'); $ab = Get-CpaEffective $after @('S-1-5-32-544'); $adminOk = ($ad.Write -and $ab.Write)
      if (-not ($ad.Write -and $ab.Write)) { $blockers.Add('After the change SYSTEM and Administrators would not both keep write control of the CPA root; the plan is refused (add them first).') }
    }
    $ownerBad = ($n.Owner -notin $script:CpaAdminSids) -and (($RemoveSids -contains $n.Owner) -or ($allTalimiSids -contains $n.Owner))
    if ($ownerBad) { $blockers.Add("Owner of $($n.Path) is a broad or Talimi principal ($($n.Owner)): an owner can rewrite the ACL. Needs a CPA-owner-approved owner change first (not done by this tool).") }
  }
  if ($readLoss.Count) { $blockers.Add("The CPA worker would LOSE READ on $($readLoss.Count) object(s), first: $(@($readLoss | Select-Object -First 3) -join '; '). Not applied: this would break CPA.") }
  if ($runtimeUncovered.Count) { $u = @($runtimeUncovered | Select-Object -Unique); $blockers.Add("The CPA worker would lose WRITE on $($u.Count) director(y/ies) where files changed in the last $RuntimeDays days (runtime writes): $(@($u | Select-Object -First 5) -join '; '). The CPA owner must list them in -WritableDirs (or in -IgnoreDirs if they are deployment-only).") }
  foreach ($k in $exp.Keys) { if ($exp[$k].ReadAfter -or $exp[$k].WriteAfter) { $blockers.Add("Talimi identity '$k' would still READ $($exp[$k].ReadAfter) / WRITE $($exp[$k].WriteAfter) CPA object(s) after the change, e.g. $(@($exp[$k].Examples) -join '; ')") } }
  foreach ($d in $WritableDirs) { if (-not (Test-UnderPath $d $Root)) { $blockers.Add("Writable directory outside the CPA tree: $d") } elseif (-not ($nodes | Where-Object { $_.IsDir -and $_.Path.TrimEnd([char]92) -ieq $d.TrimEnd([char]92) })) { $blockers.Add("Writable directory does not exist: $d") } }
  if ($WritableDirs | Where-Object { $_.TrimEnd([char]92) -ieq $Root.TrimEnd([char]92) }) { $blockers.Add('The CPA root itself cannot be a writable directory (code would stay writable by the worker).') }
  $broadLeft = @($nodes | ForEach-Object { $_.Aces } | Where-Object { $_.Allow -and $RemoveSids -contains $_.Sid }).Count
  [pscustomobject]@{ Blockers = $blockers.ToArray(); Warnings = $warn.ToArray(); Objects = $nodes.Count; Links = $links.Count; BroadAcesToRemove = $broadLeft; Exposure = $exp; ReadLossCount = $readLoss.Count; WriteLossCount = $writeLoss.Count; WriteLossDirs = @($writeLoss | Select-Object -First 20); RuntimeUncovered = @($runtimeUncovered | Select-Object -Unique) }
}

# ---------------- verification against the REAL disk (independent of the plan) ----------------
function Test-CpaIsolationState {
  param([string]$Root, [string[]]$RemoveSids, [string]$CpaPoolSid, [string[]]$CpaToken, $TalimiTokens, [string[]]$WritableDirs = @())
  $model = Get-CpaTreeModel $Root; $problems = New-Object System.Collections.Generic.List[string]
  foreach ($l in @($model | Where-Object IsLink)) { $problems.Add("link inside the tree: $($l.Path)") }
  foreach ($n in @($model | Where-Object { -not $_.IsLink })) {
    foreach ($k in $TalimiTokens.Keys) { $e = Get-CpaEffective $n.Aces $TalimiTokens[$k]; if ($e.Read -or $e.Write) { $problems.Add("Talimi identity '$k' can $(if ($e.Write) { 'WRITE' } else { 'READ' }) $($n.Path)") } }
    if ($n.Owner -in $RemoveSids) { $problems.Add("owner of $($n.Path) is $($n.Owner)") }
    $c = Get-CpaEffective $n.Aces $CpaToken
    if ($CpaPoolSid -and -not $c.Read) { $problems.Add("CPA worker cannot READ $($n.Path)") }
    foreach ($w in $WritableDirs) { if ((Test-UnderPath $n.Path $w) -and $n.IsDir -and $CpaPoolSid -and -not $c.Write) { $problems.Add("CPA worker cannot WRITE the approved writable directory $($n.Path)") } }
  }
  [pscustomobject]@{ Ok = ($problems.Count -eq 0); Problems = $problems.ToArray(); Objects = $model.Count }
}
# SDDL / hash fingerprints of things that must NOT change (shared parents, Talimi root, IIS config file, link targets)
function Get-CpaFingerprint([string[]]$Paths, [string[]]$Files = @()) {
  $h = [ordered]@{}
  foreach ($p in $Paths) { if (Test-Path -LiteralPath $p) { try { $h["acl:$p"] = (Get-Acl -LiteralPath $p).Sddl } catch { $h["acl:$p"] = '(unreadable)' } } else { $h["acl:$p"] = '(missing)' } }
  foreach ($f in $Files) { if (Test-Path -LiteralPath $f) { $h["sha256:$f"] = (Get-FileHash -LiteralPath $f -Algorithm SHA256).Hash } else { $h["sha256:$f"] = '(missing)' } }
  $h
}
function Compare-CpaFingerprint($A, $B) { @($A.Keys | Where-Object { [string]$A[$_] -ne [string]$B[$_] } | ForEach-Object { "$_ changed" }) }

# ---------------- the controlled run ----------------
# Health scriptblocks return @{ Ok = $bool; Detail = 'text' }. Outcomes: preflight-ok | blocked | success | rolled-back | critical
function Invoke-CpaIsolation {
  param([string]$Root, [string[]]$Roots, [string]$BackupRoot, [string[]]$RemoveSids, [string]$CpaPoolSid, [string[]]$CpaToken, $TalimiTokens, [string[]]$WritableDirs = @(), [string[]]$IgnoreDirs = @(),
        [int]$RuntimeDays = 60, [string[]]$ExtraReaderSids = @(), [string[]]$FingerprintPaths = @(), [string[]]$FingerprintFiles = @(), [scriptblock]$CpaHealth, [scriptblock]$TalimiHealth, [switch]$Apply, [string]$ApprovalRef = '')
  $id = (Get-Date -Format 'yyyyMMdd-HHmmss') + '-' + [guid]::NewGuid().ToString('N').Substring(0, 6)
  $res = { param($o, $m, $x) [pscustomobject]@{ Outcome = $o; RunId = $id; Message = $m; Details = $x } }
  $model = Get-CpaTreeModel $Root
  $plan = New-CpaPlan -Model $model -Root $Root -RemoveSids $RemoveSids -CpaPoolSid $CpaPoolSid -CpaToken $CpaToken -TalimiTokens $TalimiTokens -WritableDirs $WritableDirs -IgnoreDirs $IgnoreDirs -RuntimeDays $RuntimeDays -ExtraReaderSids $ExtraReaderSids
  if ($plan.Blockers.Count) { return (& $res 'blocked' ("Preflight refused ($($plan.Blockers.Count) blocker(s)). Nothing was changed.") $plan) }
  if (-not $Apply) { return (& $res 'preflight-ok' 'Preflight passed. Nothing was changed.' $plan) }
  if (-not $ApprovalRef) { throw 'Apply needs -ApprovalRef (the CPA owner approval reference).' }
  # health BEFORE: both applications must be healthy now, otherwise a failure could not be told from a pre-existing one
  $c0 = & $CpaHealth; $t0 = & $TalimiHealth
  if (-not $c0.Ok -or -not $t0.Ok) { return (& $res 'blocked' "Refused: applications are not healthy before the change (CPA: $($c0.Detail); Talimi: $($t0.Detail)). Nothing was changed." $plan) }
  $fp0 = Get-CpaFingerprint $FingerprintPaths $FingerprintFiles
  $bdir = Join-Path $BackupRoot "cpa-acl-$id"
  New-Item -ItemType Directory -Force -Path $BackupRoot | Out-Null
  $run = [ordered]@{ id = $id; at = (Get-Date -Format s); approval = $ApprovalRef; root = $Root; backup = $bdir; status = 'prepared'; error = '' }
  $save = { $run | ConvertTo-Json | Set-Content -LiteralPath (Join-Path $BackupRoot "cpa-run-$id.json") -Encoding ascii }
  & $save
  try {
    [void](New-AclBackup $Root $bdir $Roots)                    # validated: structure, hashes, live cross-check; throws if any link / unreadable object
    $run.status = 'backup-validated'; & $save
    if ($CpaPoolSid) {                                          # 1. add first: CPA keeps working while broad grants still exist
      [void](Invoke-Icacls @($Root, '/grant', "*${CpaPoolSid}:(OI)(CI)RX") $Roots)
      [void](Add-LinkSafeGrant $Root $CpaPoolSid ([Security.AccessControl.FileSystemRights]'ReadAndExecute') $Roots)
      foreach ($w in $WritableDirs) { [void](Invoke-Icacls @($w, '/grant', "*${CpaPoolSid}:(OI)(CI)M") $Roots); [void](Add-LinkSafeGrant $w $CpaPoolSid ([Security.AccessControl.FileSystemRights]'Modify') $Roots) }
    }
    foreach ($x in $ExtraReaderSids) { [void](Invoke-Icacls @($Root, '/grant', "*${x}:(OI)(CI)RX") $Roots); [void](Add-LinkSafeGrant $Root $x ([Security.AccessControl.FileSystemRights]'ReadAndExecute') $Roots) }
    $c1 = & $CpaHealth; if (-not $c1.Ok) { throw "CPA unhealthy after adding the CPA-specific grants: $($c1.Detail)" }
    $run.status = 'grants-added'; & $save
    [void](Remove-LinkSafeGrants $Root $RemoveSids $Roots)      # 2. remove the broad grants (explicit entries, link-safe, verified)
    $run.status = 'broad-removed'; & $save
    $v = Test-CpaIsolationState -Root $Root -RemoveSids $RemoveSids -CpaPoolSid $CpaPoolSid -CpaToken $CpaToken -TalimiTokens $TalimiTokens -WritableDirs $WritableDirs
    if (-not $v.Ok) { throw "Verification failed ($($v.Problems.Count)): $(@($v.Problems | Select-Object -First 4) -join ' || ')" }
    $d = Compare-CpaFingerprint $fp0 (Get-CpaFingerprint $FingerprintPaths $FingerprintFiles); if ($d.Count) { throw "Objects that must not change did change: $($d -join '; ')" }
    $c2 = & $CpaHealth; $t2 = & $TalimiHealth
    if (-not $c2.Ok) { throw "CPA unhealthy after the change: $($c2.Detail)" }
    if (-not $t2.Ok) { throw "Talimi unhealthy after the change: $($t2.Detail)" }
    $run.status = 'validated'; & $save
    return (& $res 'success' 'Applied and verified: CPA healthy, Talimi healthy, no Talimi identity can read or write CPA.' $v)
  } catch {
    $err = $_.Exception.Message; $run.status = 'failed'; $run.error = ($err -replace '\s+', ' '); & $save
    $rb = $null
    try {
      if (Test-Path -LiteralPath (Join-Path $bdir 'manifest.json')) { $rb = Restore-AclBackup $bdir $Roots -Apply }
      else { $rb = [pscustomobject]@{ Applied = $false; Note = 'no validated backup exists; nothing had been changed' } }
    } catch { $rb = [pscustomobject]@{ Applied = $false; Note = "restore failed: $($_.Exception.Message)" } }
    $d = Compare-CpaFingerprint $fp0 (Get-CpaFingerprint $FingerprintPaths $FingerprintFiles)
    $c3 = & $CpaHealth; $t3 = & $TalimiHealth
    if ($c3.Ok -and $t3.Ok -and -not $d.Count -and ($rb.Applied -or $rb.Note -like 'no validated backup*')) { $run.status = 'rolled-back'; & $save; return (& $res 'rolled-back' "The change failed ($err); the ACLs were restored from the validated backup and both applications are healthy." $rb) }
    $run.status = 'rollback-failed'; & $save
    $msg = "CRITICAL: the change failed ($err) AND the restore did not return a verified, healthy state (restore: $(if ($rb.Note) { $rb.Note } else { 'applied' }); CPA: $($c3.Detail); Talimi: $($t3.Detail); changed fingerprints: $(if ($d.Count) { $d -join ', ' } else { 'none' })). Recovery: .\Isolate-CpaAcl.ps1 -Rollback -BackupDir `"$bdir`" -AcceptCpaChange (Administrator), or icacls `"$(Split-Path $Root -Parent)`" /restore `"$bdir\acl.txt`"; then check CPA and Talimi URLs."
    return (& $res 'critical' $msg $rb)
  }
}
