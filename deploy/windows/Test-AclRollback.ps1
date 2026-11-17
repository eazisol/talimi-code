<#
.SYNOPSIS
  OFFLINE test of the link-safe ACL backup / modification / restore logic used by Setup-Server.ps1.
  Works only on a disposable folder it creates under %TEMP% (talimi-acltest-<guid>) and deletes afterwards. It models
  Laravel's public\storage link with a junction. Never touches C:\Talimi-*, IIS, services, accounts, CPA or any other path.
  Without elevation, the checks that need Administrator are reported as SKIP, never as PASS. When run as Administrator
  (section 9) it ALSO tests, on disposable folders only: owner restoration to originals other than the current user
  (SYSTEM, Administrators) and the native `icacls <PARENT> /restore` (an icacls-made file and Talimi's own acl.txt),
  and any failure there is a hard FAIL. -RequireAdministrator turns "not elevated" itself into a FAIL (use it on the VPS).
  -AttemptPrivileged runs section 9 even when not elevated, to show that privileged failures are reported clearly.
  -SimulateNoFlagOnCreate clears the auto-inherited flag right after every fixture file is created, to prove on any machine that the
  fixtures do not depend on the creation default of the Windows version (Windows 11 sets the flag, the VPS evidently does not).
#>
[CmdletBinding()]
param([switch]$RequireAdministrator, [switch]$AttemptPrivileged, [switch]$SimulateNoFlagOnCreate)
$ErrorActionPreference = 'Stop'
. "$PSScriptRoot\AclTools.ps1"
$isAdmin = ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
$tempRoot = [IO.Path]::GetFullPath([IO.Path]::GetTempPath()).TrimEnd([char]92)
# Privileged operations are only ever allowed on the disposable folder this script created under %TEMP%.
function Assert-Disposable([string]$p) {
  $full = [IO.Path]::GetFullPath($p).TrimEnd([char]92)
  if (-not ($full.StartsWith($tempRoot + [char]92, [StringComparison]::OrdinalIgnoreCase) -and (Split-Path $full -Leaf) -like 'talimi-acltest-*')) { throw "Refusing privileged test outside a disposable %TEMP%\talimi-acltest-* folder: $p" }
}
$base = Join-Path ([IO.Path]::GetTempPath()) ('talimi-acltest-' + [guid]::NewGuid().ToString('N'))
$root = Join-Path $base 'Talimi-Test'           # plays C:\Talimi-Staging
$B = "$root\source\backend"                     # plays backend
$outside = Join-Path $base 'OUTSIDE'            # plays "anything outside the Talimi tree" (e.g. another site)
$backups = Join-Path $base 'backups'            # plays C:\Talimi-Admin\acl-backup
$roots = @($base)
$allowed = @{ "$B\public\storage" = "$B\storage\app\public" }       # the one verified Laravel link (exact path + exact target)
$USERS = 'S-1-5-32-545'; $EVERYONE = 'S-1-1-0'
$fail = 0; $skipped = 0
function Expect([string]$name, [bool]$cond) { if ($cond) { Write-Host "PASS  $name" -ForegroundColor Green } else { Write-Host "FAIL  $name" -ForegroundColor Red; $script:fail++ } }
# Fixture helpers. Creation defaults differ between Windows versions, so a fixture never relies on them: every state is SET and READ BACK.
function Set-AutoInheritedState([string]$p, [bool]$want) {
  $sddl = (Read-ObjectSecurity $p).Sddl
  if ($sddl -notmatch '^D:([A-Z]*)(\(.*)$') { throw "unexpected SDDL for ${p}: $sddl" }
  $prot = $Matches[1].Contains('P'); $rest = $Matches[2]
  [void](Set-DaclExact $p ('D:' + $(if ($prot) { 'P' } else { '' }) + $(if ($want) { 'AI' } else { '' }) + $rest))
}
function New-TestFile([string]$p) { Set-Content -LiteralPath $p -Value 'x'; if ($SimulateNoFlagOnCreate) { Set-AutoInheritedState $p $false } }
function Throws([scriptblock]$b) { try { & $b | Out-Null; $false } catch { $true } }
function Remove-Link([string]$p) { if (Test-Path -LiteralPath $p) { cmd /c "rmdir `"$p`"" | Out-Null } }   # removes the link, never its target
function HasAce([string]$p, [string]$sid) { [bool](@((Get-Item -LiteralPath $p -Force).GetAccessControl('Access').GetAccessRules($true, $true, [Security.Principal.SecurityIdentifier]) | Where-Object { $_.IdentityReference.Value -eq $sid }).Count) }
function Snap([string]$p) { (Read-ObjectSecurity $p).Sddl }
# Classify a restore result per object: Exact (identical SDDL), Semantic (identical except the OS-managed auto-inherited bit), Different (anything else).
function Classify([hashtable]$expected, [scriptblock]$actualFor) { $r = @{ Exact = 0; Semantic = 0; Different = @() }; foreach ($k in $expected.Keys) { $a = & $actualFor $k; if ($a -eq $expected[$k]) { $r.Exact++ } elseif ($a -and (Test-DaclSemanticEqual $expected[$k] $a)) { $r.Semantic++ } else { $r.Different += $k } }; $r }
try {
  New-Item -ItemType Directory -Path "$B\storage\app\public", "$B\app", "$B\public", "$root\tools", $backups, $outside | Out-Null
  Set-Content "$B\app\code.php" '<?php'; Set-Content "$B\storage\app\public\upload.txt" 'x'; Set-Content "$B\.env" 'SECRET=1'; Set-Content "$outside\secret.txt" 'other site'
  cmd /c "mklink /J `"$B\public\storage`" `"$B\storage\app\public`"" | Out-Null          # the Laravel storage link (internal)
  $me = [Security.Principal.WindowsIdentity]::GetCurrent().User.Value

  Write-Host "`n-- 1. facts that drive the design (proved on disposable folders) --"
  cmd /c "mklink /J `"$root\extlink`" `"$outside`"" | Out-Null                                                    # a link that LEAVES the tree
  icacls.exe $root /grant "*${USERS}:(R)" /T /C | Out-Null
  Expect 'icacls /T FOLLOWS a junction and changes the ACL of a file OUTSIDE the tree (why /T is banned)' (HasAce "$outside\secret.txt" $USERS)
  icacls.exe $outside /remove:g "*$USERS" /T /C | Out-Null
  icacls.exe $root /grant "*${EVERYONE}:(OI)(CI)(R)" | Out-Null
  Expect 'icacls WITHOUT /T (OS inheritance) does not follow the junction: outside file untouched' (-not (HasAce "$outside\secret.txt" $EVERYONE))
  Expect 'Get-TreeObjects lists the link but never enters it (no OUTSIDE\secret.txt, no objects below the link)' ((@(Get-TreeObjects $root) -notcontains "$root\extlink\secret.txt") -and (@(Get-TreeObjects $root) -contains "$root\extlink"))
  Expect 'Invoke-Icacls refuses /T' (Throws { Invoke-Icacls @($root, '/grant', "*${USERS}:R", '/T') $roots })
  Expect 'Read-ObjectSecurity refuses a link (reading it would read the target)' (Throws { Read-ObjectSecurity "$root\extlink" })
  # CREATOR OWNER behaviour is environment-dependent (owner of a new object is the user when not elevated, Administrators when elevated,
  # and SDDL prints well-known SIDs as aliases such as BA). So the tests OBSERVE what this Windows does instead of assuming it:
  # the effect of the template is measured against a control parent without it, and SIDs are compared structurally.
  function Get-Aces([string]$sddl) { @((New-Object Security.AccessControl.RawSecurityDescriptor ('O:SYG:SY' + $sddl)).DiscretionaryAcl) }
  $co = "$base\CoParent"; $co0 = "$base\CoControl"
  foreach ($d in $co, $co0) { New-Item -ItemType Directory $d | Out-Null }
  icacls.exe $co /grant '*S-1-3-0:(OI)(CI)(IO)(F)' | Out-Null                                  # template parent; the control parent has none
  New-Item -ItemType Directory "$co\child", "$co0\child" | Out-Null
  $sT = Read-ObjectSecurity "$co\child"; $sC = Read-ObjectSecurity "$co0\child"
  $acesT = Get-Aces $sT.Sddl; $acesC = Get-Aces $sC.Sddl
  $ownerSid = $sT.OwnerSid
  $extra = @($acesT | Where-Object { $_.SecurityIdentifier.Value -eq $ownerSid -and ([int]$_.AceFlags -band 16) -and $_.AccessMask -eq 0x1F01FF })
  $templateEffect = ($acesT.Count -gt $acesC.Count) -or (@($acesC | Where-Object { $_.SecurityIdentifier.Value -eq $ownerSid -and $_.AccessMask -eq 0x1F01FF }).Count -lt $extra.Count)
  Write-Host ("INFO  observed here: new objects are owned by {0}; CREATOR OWNER template adds {1} ACE(s) vs a control parent (control {2} ACEs, template {3})" -f $ownerSid, ($acesT.Count - $acesC.Count), $acesC.Count, $acesT.Count)
  if (-not $templateEffect) {
    Write-Host 'INFO  this Windows did not materialize a CREATOR OWNER ACE for the child: the owner-before-DACL ordering is not observable here, but is asserted structurally (phase order) below and exercised by 9c when elevated'
  } else {
    Expect 'observed: the CREATOR OWNER template materializes an inherited full-control ACE for the child''s OWNER SID' ($extra.Count -ge 1)
    # fake "saved while the owner was someone else": rewrite that ACE's SID structurally (alias-independent)
    $fakeSid = if ($ownerSid -eq $USERS) { New-Object Security.Principal.SecurityIdentifier($EVERYONE) } else { New-Object Security.Principal.SecurityIdentifier($USERS) }
    $rsd = New-Object Security.AccessControl.RawSecurityDescriptor ('O:SYG:SY' + $sT.Sddl)
    for ($k = 0; $k -lt $rsd.DiscretionaryAcl.Count; $k++) { $ace = $rsd.DiscretionaryAcl[$k]; if ($ace.SecurityIdentifier.Value -eq $ownerSid -and $ace.AccessMask -eq 0x1F01FF -and ([int]$ace.AceFlags -band 16)) { $rsd.DiscretionaryAcl.RemoveAce($k); $rsd.DiscretionaryAcl.InsertAce($k, (New-Object Security.AccessControl.CommonAce($ace.AceFlags, $ace.AceQualifier, $ace.AccessMask, $fakeSid, $false, $null))); break } }
    $faked = $rsd.GetSddlForm([Security.AccessControl.AccessControlSections]::Access)
    Expect 'the faked SDDL really differs from the real one' ($faked -ne $sT.Sddl)
    $diBox = New-Object IO.DirectoryInfo("$co\child"); $secBox = New-Object Security.AccessControl.DirectorySecurity
    $secBox.SetSecurityDescriptorSddlForm($faked, [Security.AccessControl.AccessControlSections]::Access); $diBox.SetAccessControl($secBox)
    $after = (Read-ObjectSecurity "$co\child").Sddl
    $obs = if ($after -eq $sT.Sddl) { 're-materialized with the CURRENT owner' } elseif ($after -eq $faked) { 'kept the saved SID' } else { 'something else' }
    Write-Host "INFO  observed: writing a saved DACL through the OS path -> $obs"
    Expect 'observed: the OS path re-materializes owner-dependent ACEs with the CURRENT owner (so owners must be restored BEFORE DACLs)' ($after -eq $sT.Sddl -and $after -ne $faked)
    $cmp = Compare-DaclSddl $faked $sT.Sddl
    Expect 'Compare-DaclSddl names the exact differing ACE and both SIDs (diagnostics for any future mismatch)' ($cmp -match 'ACE\[' -and $cmp -match [regex]::Escape($ownerSid) -and $cmp -match [regex]::Escape($fakeSid.Value))
  }
  Expect 'Compare-DaclSddl reports identical DACLs as formatting-only' ((Compare-DaclSddl $sT.Sddl $sT.Sddl) -match 'structurally equal')
  icacls.exe $root /remove:g "*$EVERYONE" | Out-Null; icacls.exe $root /remove:g "*$USERS" /T /C 2>$null | Out-Null
  Remove-Link "$root\extlink"; icacls.exe $outside /reset /T /C | Out-Null

  Write-Host "`n-- 2. link policy: exact allow-list, no broad switch --"
  Expect 'the verified internal storage link (exact path + exact target) is accepted' ((@(Test-TreeLinks $root $allowed)).Count -eq 1)
  cmd /c "mklink /J `"$root\extlink`" `"$outside`"" | Out-Null
  Expect 'an EXTERNAL link is refused' (Throws { Test-TreeLinks $root $allowed })
  Expect 'an external link also stops the link-safe walkers (nothing is changed)' ((Throws { Remove-LinkSafeGrants $root @($USERS) $roots $allowed }) -and -not (HasAce "$outside\secret.txt" $USERS))
  Remove-Link "$root\extlink"
  cmd /c "mklink /J `"$root\toolslink`" `"$root\tools`"" | Out-Null
  Expect 'another INTERNAL link that is not on the allow-list is refused too' (Throws { Test-TreeLinks $root $allowed })
  Remove-Link "$root\toolslink"
  Remove-Link "$B\public\storage"; cmd /c "mklink /J `"$B\public\storage`" `"$B\app`"" | Out-Null                 # allowed path, WRONG target
  Expect 'the allowed link pointing at a different target is refused' (Throws { Test-TreeLinks $root $allowed })
  Remove-Link "$B\public\storage"; cmd /c "mklink /J `"$B\public\storage`" `"$outside`"" | Out-Null                 # allowed path retargeted outside
  Expect 'the allowed link retargeted OUTSIDE the tree is refused' (Throws { Test-TreeLinks $root $allowed })
  Remove-Link "$B\public\storage"; cmd /c "mklink /J `"$B\public\storage`" `"$B\storage\app\public`"" | Out-Null
  Expect 'link restored to the exact target is accepted again' ((@(Test-TreeLinks $root $allowed)).Count -eq 1)

  Write-Host "`n-- 3. backup never reads or follows the link; link and target are preserved --"
  Expect 'a backup with a non-allow-listed link is refused and leaves no folder' ((Throws { New-AclBackup $root "$backups\refused" $roots @{} }) -and -not (Test-Path "$backups\refused"))
  $m = New-AclBackup $root "$backups\original" $roots $allowed
  $names = @((Read-AclSave "$backups\original\acl.txt") | ForEach-Object { $_.Name })
  Expect 'manifest: link recorded, objects exclude the link, hashes present' ($m.reparsePoints -eq 1 -and $m.aclSha256.Length -eq 64 -and $m.ownerRows -eq $m.objects + 1)
  Expect 'acl.txt has NO entry for the link and none below it' (-not ($names | Where-Object { $_ -like '*\public\storage' -or $_ -like '*\public\storage\*' }))
  Expect 'the target is backed up once, through its real path' (@($names | Where-Object { $_ -like '*\storage\app\public\upload.txt' }).Count -eq 1)
  Expect 'owners.csv marks the link as reparse' (@(Import-Csv "$backups\original\owners.csv" | Where-Object { $_.Reparse -eq 'True' }).Count -eq 1)
  Expect 'second backup into the same folder is refused' (Throws { New-AclBackup $root "$backups\original" $roots $allowed })
  Expect 'link and target survive the backup unchanged' ((Test-IsLink "$B\public\storage") -and ((@((Get-Item "$B\public\storage" -Force).Target)[0]) -ieq "$B\storage\app\public") -and (Test-Path "$B\storage\app\public\upload.txt"))

  Write-Host "`n-- 4. modification through the link-safe walkers --"
  icacls.exe $root /inheritance:r | Out-Null; icacls.exe $root /grant "*${me}:(OI)(CI)F" "*${USERS}:(OI)(CI)M" "*${EVERYONE}:(OI)(CI)R" | Out-Null      # no /T: inheritance only
  icacls.exe "$B\app\code.php" /grant "*${USERS}:W" | Out-Null                                                     # an EXPLICIT entry on a child, like the real server
  icacls.exe "$B\storage\app\public\upload.txt" /grant "*${USERS}:W" | Out-Null
  icacls.exe "$outside\secret.txt" /grant "*${USERS}:R" | Out-Null                                                # pre-existing outside ACL: must stay exactly as is
  $outsideBefore = Snap "$outside\secret.txt"
  $removed = Remove-LinkSafeGrants $root @($USERS, $EVERYONE) $roots $allowed
  Expect 'explicit entries removed from children (including the explicit write on code.php)' ($removed -ge 1 -and -not (HasAce "$B\app\code.php" $USERS) -and -not (HasAce "$B\storage\app\public\upload.txt" $EVERYONE))
  Expect 'the target of the link was cleaned once, through its real path' (-not (HasAce "$B\storage\app\public\upload.txt" $USERS))
  Expect 'a file OUTSIDE the tree is untouched by the walker' ((Snap "$outside\secret.txt") -eq $outsideBefore)
  Expect 'link and target preserved after the walker' ((Test-IsLink "$B\public\storage") -and (Test-Path "$B\storage\app\public\upload.txt"))
  Expect 'running the walker again changes nothing (idempotent)' ((Remove-LinkSafeGrants $root @($USERS, $EVERYONE) $roots $allowed) -eq 0)
  $g1 = Add-LinkSafeGrant "$B\storage" $USERS ([Security.AccessControl.FileSystemRights]::Modify) $roots $allowed
  Expect 'Add-LinkSafeGrant gives Modify on storage (dirs and files) and nothing outside' ($g1 -ge 1 -and (HasAce "$B\storage\app\public\upload.txt" $USERS) -and (Snap "$outside\secret.txt") -eq $outsideBefore)
  Expect 'Add-LinkSafeGrant is idempotent' ((Add-LinkSafeGrant "$B\storage" $USERS ([Security.AccessControl.FileSystemRights]::Modify) $roots $allowed) -eq 0)

  Write-Host "`n-- 5. restore: DACLs + owners verified; never writes through a link --"
  $orig = @{}; foreach ($p in (Get-TreeObjects $root)) { if (-not (Test-IsLink $p)) { $orig[$p] = Snap $p } }
  # backup of the CURRENT state (after modification) plays "original" for this section
  $m2 = New-AclBackup $root "$backups\second" $roots $allowed
  icacls.exe $root /grant "*${EVERYONE}:(OI)(CI)(R)" | Out-Null; icacls.exe "$B\app\code.php" /grant "*${USERS}:W" | Out-Null
  New-Item -ItemType Directory "$root\newly-created" | Out-Null                                                 # created after the backup (like releases\)
  $dry = Restore-AclBackup "$backups\second" $roots
  Expect 'restore without -Apply changes nothing' ((-not $dry.Applied) -and (HasAce "$B\app\code.php" $USERS))
  $res = Restore-AclBackup "$backups\second" $roots -Apply
  Expect 'restore -Apply returns every saved DACL to the backup state (verified inside the function)' ($res.Applied -and @($orig.Keys | Where-Object { (Snap $_) -ne $orig[$_] }).Count -eq 0)
  Expect 'restore phases run in the required order: owners, then DACLs, then independent verification' (($res.Phases -join ',') -eq 'owners,dacl,verify')
  # the link is retargeted OUTSIDE after the backup: restore must not write through it
  icacls.exe "$outside\secret.txt" /grant "*${EVERYONE}:W" | Out-Null; $outsideNow = Snap "$outside\secret.txt"
  Remove-Link "$B\public\storage"; cmd /c "mklink /J `"$B\public\storage`" `"$outside`"" | Out-Null
  icacls.exe "$B\app\code.php" /grant "*${USERS}:W" | Out-Null
  $res2 = Restore-AclBackup "$backups\second" $roots -Apply
  Expect 'restore with the link retargeted outside still repairs the tree but never writes outside' ($res2.Applied -and (Snap "$outside\secret.txt") -eq $outsideNow -and -not (HasAce "$B\app\code.php" $USERS))
  Remove-Link "$B\public\storage"; cmd /c "mklink /J `"$B\public\storage`" `"$B\storage\app\public`"" | Out-Null

  Write-Host "`n-- 5a. environment probe: what THIS Windows does (the fixtures below never rely on creation defaults) --"
  $aiFlag = [Security.AccessControl.ControlFlags]::DiscretionaryAclAutoInherited
  $pr = "$base\Probe"; New-Item -ItemType Directory $pr | Out-Null; New-TestFile "$pr\fresh.txt"
  $freshHasFlag = [bool]((Get-DaclControlFlags (Snap "$pr\fresh.txt")) -band $aiFlag)
  Write-Host ("INFO  observed: a freshly created file {0} the auto-inherited flag (creation defaults differ between Windows versions; Windows 11 sets it, Server 2025 may not)" -f $(if ($freshHasFlag) { 'CARRIES' } else { 'does NOT carry' }))
  $probeSddl = Snap "$pr\fresh.txt"
  Set-AutoInheritedState "$pr\fresh.txt" $true
  Expect 'capability: a DACL write through the OS path SETS the auto-inherited flag' ([bool]((Get-DaclControlFlags (Snap "$pr\fresh.txt")) -band $aiFlag))
  Set-AutoInheritedState "$pr\fresh.txt" $false
  Expect 'capability: a verbatim DACL write CLEARS the auto-inherited flag' (-not [bool]((Get-DaclControlFlags (Snap "$pr\fresh.txt")) -band $aiFlag))
  Set-AutoInheritedState "$pr\fresh.txt" $true
  Expect 'capability: the flag can be set again after being cleared (both states are reproducible on demand)' ([bool]((Get-DaclControlFlags (Snap "$pr\fresh.txt")) -band $aiFlag))

  Write-Host "`n-- 5b. OS-managed SE_DACL_AUTO_INHERITED: exact restore of DACLs WITH and WITHOUT the flag, protected or not --"
  # Deterministic fixture: every object's flag and protection state is SET EXPLICITLY and READ BACK; nothing depends on creation defaults.
  $ax = "$base\AiRoot"; New-Item -ItemType Directory "$ax\dProt", "$ax\dPai" | Out-Null
  [void](Set-DaclExact "$ax\dProt" ("D:P(A;OICI;FA;;;SY)(A;OICI;FA;;;BA)(A;OICI;FA;;;$me)(A;OICI;0x1301bf;;;S-1-5-32-545)"))      # protected, no flag (verbatim)
  [void](Set-DaclExact "$ax\dPai" ("D:PAI(A;OICI;FA;;;SY)(A;OICI;FA;;;BA)(A;OICI;FA;;;$me)"))                                   # protected + flag (OS path)
  foreach ($f in "$ax\f1.txt", "$ax\f2.txt", "$ax\dProt\g.txt", "$ax\dPai\h.txt") { New-TestFile $f }                        # children created after their parent's DACL, so inherited ACEs are consistent
  $want = [ordered]@{ "$ax" = $true; "$ax\f1.txt" = $true; "$ax\f2.txt" = $false; "$ax\dProt\g.txt" = $true; "$ax\dPai\h.txt" = $false }
  foreach ($k in $want.Keys) { Set-AutoInheritedState $k $want[$k] }
  $want["$ax\dProt"] = $false; $want["$ax\dPai"] = $true                                                                       # set above
  $axObjs = @(Get-TreeObjects $ax); $ax0 = @{}; foreach ($p in $axObjs) { $ax0[$p] = Read-ObjectSecurity $p }
  $fixBad = @($want.Keys | Where-Object { [bool]((Get-DaclControlFlags $ax0[$_].Sddl) -band $aiFlag) -ne $want[$_] } | ForEach-Object { '{0} expected {1} observed {2}' -f ($_ -replace [regex]::Escape($base), '<tmp>'), $want[$_], (Get-DaclControlFlags $ax0[$_].Sddl) })
  Expect ('fixture: the tree has the required mix of objects WITH and WITHOUT the auto-inherited flag, protected and unprotected' + $(if ($fixBad) { ' -> ' + ($fixBad -join '; ') })) ($fixBad.Count -eq 0)
  $protBad = @(@("$ax\dProt", "$ax\dPai") | Where-Object { -not ((Get-DaclControlFlags $ax0[$_].Sddl) -band [Security.AccessControl.ControlFlags]::DiscretionaryAclProtected) })
  Expect 'fixture: both folders are protected (inheritance blocked) and the other objects are not' ($protBad.Count -eq 0 -and -not ((Get-DaclControlFlags $ax0["$ax\f1.txt"].Sddl) -band [Security.AccessControl.ControlFlags]::DiscretionaryAclProtected))
  [void](New-AclBackup $ax "$backups\ai-orig" $roots @{})
  foreach ($p in $axObjs) { $it = Get-Item $p -Force; $s = if ($it.PSIsContainer) { New-Object Security.AccessControl.DirectorySecurity } else { New-Object Security.AccessControl.FileSecurity }; $s.SetSecurityDescriptorSddlForm("D:(A;;FA;;;SY)(A;;FA;;;BA)(A;;FA;;;$me)(A;;FR;;;WD)", 'Access'); $it.SetAccessControl($s) }      # OS path: sets the flag everywhere and changes every ACE
  Write-Host ('INFO  observed: after a write through the OS path, objects carrying the auto-inherited flag = {0} of {1}' -f @($axObjs | Where-Object { (Get-DaclControlFlags (Snap $_)) -band $aiFlag }).Count, $axObjs.Count)
  $rai = Restore-AclBackup "$backups\ai-orig" $roots -Apply
  $exBad = @($ax0.Keys | Where-Object { (Snap $_) -ne $ax0[$_].Sddl } | ForEach-Object { ($_ -replace [regex]::Escape($base), '<tmp>') + ': ' + (Compare-DaclSddl $ax0[$_].Sddl (Snap $_)) })
  Expect ('every DACL is restored EXACTLY, including presence or absence of the auto-inherited flag, protection and ACE order' + $(if ($exBad.Count -or $rai.FlagOnly.Count) { ' -> differing: ' + ($exBad -join ' || ') + $(if ($rai.FlagOnly.Count) { ' | flag-only: ' + (($rai.FlagOnly | ForEach-Object { $_ -replace [regex]::Escape($base), '<tmp>' }) -join ', ') }) })) ($rai.Applied -and $rai.FlagOnly.Count -eq 0 -and $exBad.Count -eq 0)
  $stateBad = @($want.Keys | Where-Object { [bool]((Get-DaclControlFlags (Snap $_)) -band $aiFlag) -ne $want[$_] })
  Expect ('every object keeps its ORIGINAL flag state after the restore (flag where it had it, none where it had none)' + $(if ($stateBad.Count) { ' -> ' + (($stateBad | ForEach-Object { ($_ -replace [regex]::Escape($base), '<tmp>') + ' expected ' + $want[$_] + ' observed ' + (Get-DaclControlFlags (Snap $_)) }) -join '; ') })) ($stateBad.Count -eq 0)
  $protAfter = @(@("$ax\dProt", "$ax\dPai") | Where-Object { -not ((Get-DaclControlFlags (Snap $_)) -band [Security.AccessControl.ControlFlags]::DiscretionaryAclProtected) })
  Expect 'protection (inheritance blocked) is preserved on the protected folders' ($protAfter.Count -eq 0)
  Expect 'meaningful content intact: four ACEs with the original masks, SIDs, inheritance flags and order on the protected folder' ((Test-DaclSemanticEqual $ax0["$ax\dProt"].Sddl (Snap "$ax\dProt")) -and @((New-Object Security.AccessControl.RawSecurityDescriptor ('O:SYG:SY' + (Snap "$ax\dProt"))).DiscretionaryAcl).Count -eq 4)

  Write-Host "`n-- 5c. flag present but inherited ACEs stale vs the parent (cannot be reproduced exactly by any API) --"
  $sx = "$base\StaleRoot"; New-Item -ItemType Directory "$sx\p" | Out-Null
  [void](Set-DaclExact "$sx\p" ("D:PAI(A;OICI;FA;;;SY)(A;OICI;FA;;;BA)(A;OICI;FA;;;$me)"))
  New-TestFile "$sx\p\c.txt"
  Set-AutoInheritedState "$sx\p\c.txt" $true                                                                                   # explicit: flag set while consistent with the parent
  [void](Set-DaclExact "$sx\p" ("D:P(A;OICI;FA;;;SY)(A;OICI;FA;;;BA)(A;OICI;FA;;;$me)(A;OICI;0x1200a9;;;WD)"))                 # verbatim write: does NOT propagate, so c.txt keeps its older inherited ACEs
  $sx0 = @{}; foreach ($p in (Get-TreeObjects $sx)) { $sx0[$p] = Read-ObjectSecurity $p }
  $cAces = @((New-Object Security.AccessControl.RawSecurityDescriptor ('O:SYG:SY' + $sx0["$sx\p\c.txt"].Sddl)).DiscretionaryAcl).Count
  $pAces = @((New-Object Security.AccessControl.RawSecurityDescriptor ('O:SYG:SY' + $sx0["$sx\p"].Sddl)).DiscretionaryAcl).Count
  $staleFlag = [bool]((Get-DaclControlFlags $sx0["$sx\p\c.txt"].Sddl) -band $aiFlag)
  Expect ("fixture: c.txt has the auto-inherited flag but fewer inherited ACEs than its parent now provides (stale) -> flag={0}, c.txt ACEs={1}, parent ACEs={2}" -f $staleFlag, $cAces, $pAces) ($staleFlag -and $cAces -lt $pAces)
  [void](New-AclBackup $sx "$backups\stale-orig" $roots @{})
  foreach ($p in (Get-TreeObjects $sx)) { $it = Get-Item $p -Force; $s = if ($it.PSIsContainer) { New-Object Security.AccessControl.DirectorySecurity } else { New-Object Security.AccessControl.FileSecurity }; $s.SetSecurityDescriptorSddlForm("D:(A;;FA;;;SY)(A;;FA;;;BA)(A;;FA;;;$me)", 'Access'); $it.SetAccessControl($s) }
  $rst = Restore-AclBackup "$backups\stale-orig" $roots -Apply
  $cNow = Snap "$sx\p\c.txt"
  Expect 'stale case: restore succeeds and reports exactly this object as flag-only (nothing hidden)' ($rst.Applied -and $rst.FlagOnly.Count -eq 1 -and $rst.FlagOnly[0] -like '*\c.txt')
  Expect 'stale case: ACEs, masks, SIDs, inheritance flags, order and protection are IDENTICAL; only the auto-inherited bit differs' ($cNow -ne $sx0["$sx\p\c.txt"].Sddl -and (Test-DaclSemanticEqual $sx0["$sx\p\c.txt"].Sddl $cNow) -and -not ((Get-DaclControlFlags $cNow) -band $aiFlag))
  Expect 'stale case: every other object (the protected parent, the root) is restored EXACTLY' (@($sx0.Keys | Where-Object { $_ -notlike '*\c.txt' -and (Snap $_) -ne $sx0[$_].Sddl }).Count -eq 0)
  Expect 'the semantic comparison never hides a real difference (mask, SID, protection, ACE flags, order, count)' (-not (Test-DaclSemanticEqual 'D:AI(A;;FA;;;SY)' 'D:AI(A;;0x1301bf;;;SY)') -and -not (Test-DaclSemanticEqual 'D:AI(A;;FA;;;SY)' 'D:AI(A;;FA;;;BA)') -and -not (Test-DaclSemanticEqual 'D:PAI(A;;FA;;;SY)' 'D:AI(A;;FA;;;SY)') -and -not (Test-DaclSemanticEqual 'D:AI(A;OICI;FA;;;SY)' 'D:AI(A;;FA;;;SY)') -and -not (Test-DaclSemanticEqual 'D:AI(A;;FA;;;SY)(A;;FA;;;BA)' 'D:AI(A;;FA;;;BA)(A;;FA;;;SY)') -and -not (Test-DaclSemanticEqual 'D:AI(A;;FA;;;SY)' 'D:AI(A;;FA;;;SY)(A;;FA;;;BA)') -and (Test-DaclSemanticEqual 'D:(A;ID;FA;;;SY)' 'D:AI(A;ID;FA;;;SY)'))

  Write-Host "`n-- 5d. stored ACE order and REAL effective permissions (the .NET security classes would re-order the DACL) --"
  $od = "$base\OrderRoot"; New-Item -ItemType Directory $od | Out-Null
  $stored = "D:P(A;;FA;;;$me)(D;;0x2;;;$me)(A;;FA;;;SY)(A;;FA;;;BA)"            # NON-canonical on purpose: an allow BEFORE a deny for the same SID, so the effective result depends on ORDER
  $storedNorm = (New-Object Security.AccessControl.RawSecurityDescriptor ('O:SYG:SY' + $stored)).GetSddlForm([Security.AccessControl.AccessControlSections]::Access)     # same text formatter as the readers (e.g. mask 0x2 prints as DC)
  New-TestFile "$od\f.txt"; [void](Set-DaclExact "$od\f.txt" $stored)
  $icaclsOf = { param($p) $t = Join-Path $base ('o-' + [guid]::NewGuid().ToString('N') + '.txt'); icacls.exe $p /save $t | Out-Null; $v = (Get-Content $t -Encoding Unicode | Select-Object -Skip 1 -First 1); [IO.File]::Delete($t); $v }
  Expect 'the native reader reports the DACL exactly as icacls /save does, in the STORED order' ((Snap "$od\f.txt") -eq (& $icaclsOf "$od\f.txt") -and (Snap "$od\f.txt") -eq $storedNorm)
  $netView = (Get-Item "$od\f.txt" -Force).GetAccessControl('Access').GetSecurityDescriptorSddlForm('Access')
  Write-Host ('INFO  observed: the .NET security classes report this DACL {0}' -f $(if ($netView -eq $storedNorm) { 'in the stored order' } else { 'RE-ORDERED (deny first), which is why they are not used for backup or restore' }))
  $canWrite = { try { Add-Content -LiteralPath "$od\f.txt" -Value 'w' -ErrorAction Stop; $true } catch { $false } }
  Expect 'effective permission: with the stored allow-before-deny order the owner can write (Windows evaluates the stored order)' (& $canWrite)
  [void](New-AclBackup $od "$backups\order-orig" $roots @{})
  $sd = New-Object Security.AccessControl.FileSecurity; $sd.SetSecurityDescriptorSddlForm("D:(A;;FA;;;SY)(A;;FA;;;BA)(A;;FA;;;$me)(A;;FR;;;WD)", 'Access'); (Get-Item "$od\f.txt").SetAccessControl($sd)       # mutate through the OS path
  $rord = Restore-AclBackup "$backups\order-orig" $roots -Apply
  Expect 'restore returns the DACL in the exact stored order (allow before deny preserved), exact SDDL, no flag-only' ($rord.Applied -and (Snap "$od\f.txt") -eq $storedNorm -and (& $icaclsOf "$od\f.txt") -eq $storedNorm -and $rord.FlagOnly.Count -eq 0)
  Expect 'effective permission is unchanged after restore (the owner can still write; a canonicalizing restore would deny it)' (& $canWrite)
  $acesAfter = @((New-Object Security.AccessControl.RawSecurityDescriptor ('O:SYG:SY' + (Snap "$od\f.txt"))).DiscretionaryAcl)
  Expect 'ACE sequence after restore: allow, deny, allow, allow with the original masks and SIDs' ($acesAfter.Count -eq 4 -and $acesAfter[0].AceType -eq 'AccessAllowed' -and $acesAfter[1].AceType -eq 'AccessDenied' -and $acesAfter[1].AccessMask -eq 2 -and $acesAfter[0].SecurityIdentifier.Value -eq $me)

  Write-Host "`n-- 6. fail closed (unchanged guarantees) --"
  Expect 'path outside the allowed roots is rejected' (Throws { Assert-UnderRoots 'C:\Windows' $roots })
  Expect 'icacls on a path outside the roots is rejected before it runs' (Throws { Invoke-Icacls @('C:\Windows', '/grant', 'Everyone:R') $roots })
  Expect 'icacls failure (unknown principal) throws' (Throws { Invoke-Icacls @($root, '/grant', 'NoSuchPrincipal-xyz:R') $roots })
  Copy-Item "$backups\original" "$backups\tampered" -Recurse; Add-Content "$backups\tampered\acl.txt" 'junk' -Encoding Unicode
  Expect 'tampered acl.txt (hash mismatch) is refused' (Throws { Restore-AclBackup "$backups\tampered" $roots -Apply })
  Copy-Item "$backups\original" "$backups\incomplete" -Recurse; [IO.File]::Delete("$backups\incomplete\owners.csv")
  Expect 'incomplete backup set (missing owners.csv) is refused' (Throws { Test-AclBackup "$backups\incomplete" })
  Expect 'restore of a backup whose root is outside the allowed roots is refused' (Throws { Restore-AclBackup "$backups\original" @('D:\somewhere-else') -Apply })

  Write-Host "`n-- 7. original owners --"
  Copy-Item "$backups\original" "$backups\owners-changed" -Recurse
  $rows = @(Import-Csv "$backups\owners-changed\owners.csv"); ($rows | Where-Object { $_.Reparse -ne 'True' } | Select-Object -Skip 1 -First 1).OwnerSid = 'S-1-5-21-1-2-3-9999'
  $rows | Export-Csv "$backups\owners-changed\owners.csv" -NoTypeInformation -Encoding UTF8
  $mj = Get-Content "$backups\owners-changed\manifest.json" -Raw | ConvertFrom-Json; $mj.ownersSha256 = (Get-FileHash "$backups\owners-changed\owners.csv" -Algorithm SHA256).Hash
  $mj | ConvertTo-Json | Set-Content "$backups\owners-changed\manifest.json" -Encoding UTF8
  Expect 'an original owner that differs from the current owner is detected and planned (dry run)' ((Restore-AclBackup "$backups\owners-changed" $roots).OwnerDiffs -eq 1)
  Expect 'owner restore that cannot be performed fails closed (no silent success)' (Throws { Restore-AclBackup "$backups\owners-changed" $roots -Apply })
  Write-Host "`n-- 8. syntax that needs no privilege: icacls /setowner accepts the *SID form --"
  Set-Content "$base\ownme.txt" 'x'
  Expect 'icacls /setowner *<SID> works (own SID; the form Restore-AclBackup uses)' ((Throws { Invoke-Icacls @("$base\ownme.txt", '/setowner', ('*' + $me)) $roots }) -eq $false -and (Get-OwnerSid "$base\ownme.txt") -eq $me)

  Write-Host "`n-- 9. PRIVILEGED (Administrator): owner write + native icacls restore, disposable folders only --"
  if (-not $isAdmin -and -not $AttemptPrivileged) {
    if ($RequireAdministrator) { Expect 'Administrator elevation (required by -RequireAdministrator)' $false }
    else {
      Write-Host 'SKIP  owner WRITE restore (original owner other than the current user) needs Administrator. Run elevated, or pass -RequireAdministrator to make this a failure.' -ForegroundColor Yellow; $skipped++
      Write-Host 'SKIP  native `icacls <PARENT> /restore` (own acl.txt and an icacls-made file) needs Administrator (exit 1300 without it). Run elevated.' -ForegroundColor Yellow; $skipped++
    }
  } else {
    try {
    $ErrorActionPreference = 'Continue'      # native icacls may write to stderr (e.g. the deliberately wrong restore base); results are checked via exit codes and state
    Assert-Disposable $base
    $privs = (whoami /priv) -join "`n"
    if ($isAdmin) { Expect 'elevated token holds SeRestorePrivilege and SeTakeOwnershipPrivilege (needed by setowner/restore)' ($privs -match 'SeRestorePrivilege' -and $privs -match 'SeTakeOwnershipPrivilege') }
    $SYSTEM = 'S-1-5-18'; $ADMINS = 'S-1-5-32-544'

    # 9a. owner write: originals are deliberately NOT the current user (SYSTEM and Administrators)
    $ow = "$base\OwnerRoot"; New-Item -ItemType Directory "$ow\d" | Out-Null; Set-Content "$ow\a.txt" 'x'; Set-Content "$ow\d\b.txt" 'x'
    icacls.exe "$ow\a.txt" /setowner "*$SYSTEM" | Out-Null; icacls.exe "$ow\d" /setowner "*$ADMINS" | Out-Null
    foreach ($p in "$ow\a.txt", "$ow\d") { icacls.exe $p /reset | Out-Null }       # re-materialize inherited ACEs for the CURRENT owner, so the "original" is a state Windows itself produces
    $o0 = @{}; foreach ($p in (Get-TreeObjects $ow)) { $o0[$p] = Read-ObjectSecurity $p }
    Expect '9a setup: originals include SYSTEM and Administrators owners' ($o0["$ow\a.txt"].OwnerSid -eq $SYSTEM -and $o0["$ow\d"].OwnerSid -eq $ADMINS)
    [void](New-AclBackup $ow "$backups\owner-orig" $roots @{})
    foreach ($p in (Get-TreeObjects $ow)) { icacls.exe $p /setowner "*$USERS" | Out-Null }
    icacls.exe "$ow\a.txt" /grant "*${EVERYONE}:W" | Out-Null                                                   # DACL change too
    Expect '9a mutation changed owners to Users' (@(Get-TreeObjects $ow | Where-Object { (Get-OwnerSid $_) -ne $USERS }).Count -eq 0)
    $dr = Restore-AclBackup "$backups\owner-orig" $roots
    Expect '9a dry run plans the owner restore and changes nothing' ((-not $dr.Applied) -and $dr.OwnerDiffs -ge 3 -and (Get-OwnerSid "$ow\a.txt") -eq $USERS)
    $rr = Restore-AclBackup "$backups\owner-orig" $roots -Apply
    $bad = @($o0.Keys | Where-Object { (Get-OwnerSid $_) -ne $o0[$_].OwnerSid -or (Read-ObjectSecurity $_).Sddl -ne $o0[$_].Sddl })
    Expect '9a every ORIGINAL owner (SYSTEM, Administrators, ...) and DACL is restored exactly' ($rr.Applied -and $bad.Count -eq 0)
    $ow2 = "$base\OwnerRoot2"; New-Item -ItemType Directory $ow2 | Out-Null; Set-Content "$ow2\f.txt" 'x'; [void](New-AclBackup $ow2 "$backups\owner-orig2" $roots @{})
    $rows2 = @(Import-Csv "$backups\owner-orig2\owners.csv"); $rows2[0].OwnerSid = 'S-1-5-21-1-2-3-9999'; $rows2 | Export-Csv "$backups\owner-orig2\owners.csv" -NoTypeInformation -Encoding UTF8
    $mj2 = Get-Content "$backups\owner-orig2\manifest.json" -Raw | ConvertFrom-Json; $mj2.ownersSha256 = (Get-FileHash "$backups\owner-orig2\owners.csv" -Algorithm SHA256).Hash; $mj2 | ConvertTo-Json | Set-Content "$backups\owner-orig2\manifest.json" -Encoding UTF8
    Expect '9a an unrestorable owner (unknown SID) still fails closed even when elevated' (Throws { Restore-AclBackup "$backups\owner-orig2" $roots -Apply })

    # 9c. the failure seen on the VPS: parent with a CREATOR OWNER template (as %TEMP% and many data folders have), owners changed, restore
    $cp = "$base\CoParent2"; New-Item -ItemType Directory $cp | Out-Null; icacls.exe $cp /grant '*S-1-3-0:(OI)(CI)(IO)(F)' | Out-Null
    $cr = "$cp\OwnerRoot"; New-Item -ItemType Directory "$cr\d" | Out-Null; Set-Content "$cr\a.txt" 'x'; Set-Content "$cr\d\b.txt" 'x'
    $c0 = @{}; foreach ($p in (Get-TreeObjects $cr)) { $c0[$p] = Read-ObjectSecurity $p }
    $usersAcesBefore = @((New-Object Security.AccessControl.RawSecurityDescriptor ('O:SYG:SY' + $c0[$cr].Sddl)).DiscretionaryAcl | Where-Object { $_.SecurityIdentifier.Value -eq $USERS }).Count
    Write-Host ('INFO  9c environment: owner of new objects = {0}; ACEs naming Users on the root before the test = {1}' -f $c0[$cr].OwnerSid, $usersAcesBefore)
    [void](New-AclBackup $cr "$backups\co-orig" $roots @{})
    foreach ($p in (Get-TreeObjects $cr)) { icacls.exe $p /setowner "*$USERS" | Out-Null }
    $cres = Restore-AclBackup "$backups\co-orig" $roots -Apply
    $cbad = @($c0.Keys | Where-Object { (Get-OwnerSid $_) -ne $c0[$_].OwnerSid -or (Read-ObjectSecurity $_).Sddl -ne $c0[$_].Sddl })
    Expect '9c EVERY original owner and DACL (incl. owner-dependent inherited ACEs, flags, order) is restored exactly' ($cres.Applied -and $cbad.Count -eq 0 -and ($cres.Phases -join ',') -eq 'owners,dacl,verify')
    Expect '9c the restored root has exactly as many ACEs naming the temporary owner (Users) as before (none baked in)' (@((New-Object Security.AccessControl.RawSecurityDescriptor ('O:SYG:SY' + (Read-ObjectSecurity $cr).Sddl)).DiscretionaryAcl | Where-Object { $_.SecurityIdentifier.Value -eq $USERS }).Count -eq $usersAcesBefore)

    # 9b. native icacls restore with the PARENT as base
    $nt = "$base\NativeRoot"; New-Item -ItemType Directory "$nt\sub" | Out-Null; Set-Content "$nt\sub\f.txt" 'x'
    $nat1 = Join-Path $base 'native-icacls.txt'; icacls.exe $nt /save $nat1 /T /C | Out-Null
    $before1 = ConvertFrom-AclSave $nat1
    icacls.exe $nt /inheritance:r | Out-Null; icacls.exe $nt /grant "*${USERS}:(OI)(CI)M" /T /C | Out-Null
    $out = icacls.exe $nt /restore $nat1 2>&1 | Out-String                                                      # WRONG base (the folder itself)
    $afterWrong = Join-Path $base 'after-wrong.txt'; icacls.exe $nt /save $afterWrong /T /C | Out-Null
    Expect '9b the OLD documented command (restore with the folder itself as base) does not restore' (@((ConvertFrom-AclSave $afterWrong).Keys | Where-Object { (ConvertFrom-AclSave $afterWrong)[$_] -ne $before1[$_] }).Count -gt 0)
    $out = icacls.exe $base /restore $nat1 2>&1 | Out-String
    $okExit = ($LASTEXITCODE -eq 0 -and $out -match 'Successfully processed' -and $out -notmatch 'Failed processing [1-9]')
    $afterRight = Join-Path $base 'after-right.txt'; icacls.exe $nt /save $afterRight /T /C | Out-Null; $a2 = ConvertFrom-AclSave $afterRight
    $c1 = Classify $before1 { param($k) $a2[$k] }
    Write-Host ('INFO  9b native restore of an icacls-made file: exact={0} semantic-only(auto-inherited bit normalized by Windows)={1} different={2}' -f $c1.Exact, $c1.Semantic, $c1.Different.Count)
    Expect '9b native `icacls <PARENT> /restore` of an icacls-made file restores every DACL (exactly, or differing ONLY in the OS-managed auto-inherited bit)' ($okExit -and $c1.Different.Count -eq 0)
    # our own acl.txt through the native command
    [void](New-AclBackup $nt "$backups\native-own" $roots @{}); $own = ConvertFrom-AclSave "$backups\native-own\acl.txt"
    icacls.exe $nt /inheritance:r | Out-Null; icacls.exe $nt /grant "*${EVERYONE}:(OI)(CI)R" /T /C | Out-Null
    $out2 = icacls.exe $base /restore "$backups\native-own\acl.txt" 2>&1 | Out-String
    $okExit2 = ($LASTEXITCODE -eq 0 -and $out2 -match 'Successfully processed' -and $out2 -notmatch 'Failed processing [1-9]')
    $c2 = Classify $own { param($k) (Read-ObjectSecurity (Join-Path $base $k)).Sddl }
    Write-Host ('INFO  9b native restore of Talimi acl.txt: exact={0} semantic-only={1} different={2}' -f $c2.Exact, $c2.Semantic, $c2.Different.Count)
    Expect '9b native `icacls <PARENT> /restore` of Talimi''s OWN acl.txt restores every DACL (exactly, or differing ONLY in the OS-managed auto-inherited bit)' ($okExit2 -and $c2.Different.Count -eq 0)
    $rfin = Restore-AclBackup "$backups\native-own" $roots -Apply
    Expect '9b the supported restore then returns EVERY DACL to the backup EXACTLY (strict equality, flags included)' ($rfin.Applied -and (Classify $own { param($k) (Read-ObjectSecurity (Join-Path $base $k)).Sddl }).Exact -eq $own.Count)
    } catch { Expect ("privileged section aborted: " + ($_.Exception.Message -replace '\s+', ' ')) $false }     # never a silent pass: an error here is a FAIL
    $ErrorActionPreference = 'Stop'
  }
  @([pscustomobject]@{ Path = 'a'; OwnerSid = 'S-1-5-32-545'; Reparse = 'False' }, [pscustomobject]@{ Path = 'b'; OwnerSid = 'S-1-5-32-544'; Reparse = 'False' }, [pscustomobject]@{ Path = 'c'; OwnerSid = 'S-1-1-0'; Reparse = 'False' }) | Export-Csv "$backups\fake-owners.csv" -NoTypeInformation
  Expect 'risky-owner detection finds Users/Everyone-owned objects, not Administrators' ((Get-RiskyOwnerRows "$backups\fake-owners.csv" @('S-1-5-32-545', 'S-1-1-0', 'S-1-5-11')).Count -eq 2)
}
catch { Expect ("test script aborted: " + ($_.Exception.Message -replace 's+', ' ')) $false }
finally {
  foreach ($j in "$B\public\storage", "$root\extlink", "$root\toolslink") { Remove-Link $j }
  if (Test-Path $base) {
    Assert-Disposable $base
    $ErrorActionPreference = 'Continue'
    if ($isAdmin) { icacls.exe $base /setowner '*S-1-5-32-544' /T /C 2>&1 | Out-Null }     # disposable tree only (links already removed): let cleanup succeed after owner tests
    icacls.exe $base /reset /T /C 2>&1 | Out-Null; [IO.Directory]::Delete($base, $true)
  }
}
Write-Host ("`nOffline ACL rollback test: {0}; skipped (need Administrator): {1}" -f $(if ($fail) { "$fail FAILED" } else { 'all executed checks passed' }), $skipped)
exit $(if ($fail) { 1 } else { 0 })
