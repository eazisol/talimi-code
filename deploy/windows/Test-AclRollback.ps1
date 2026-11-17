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
  -SimulateProtectedFlagUnrepresentable reproduces what the Windows Server 2025 VPS showed: a DACL written through the OS path with the protected
  request comes back WITHOUT the auto-inherited flag, and no other method produces protected+flag. -SimulateWindowsServer2025 = both simulations.
  -SimulateNoFlagOnCreate clears the auto-inherited flag right after every fixture file is created, to prove on any machine that the
  fixtures do not depend on the creation default of the Windows version (Windows 11 sets the flag, the VPS evidently does not).
#>
[CmdletBinding()]
param([switch]$RequireAdministrator, [switch]$AttemptPrivileged, [switch]$SimulateNoFlagOnCreate, [switch]$SimulateProtectedFlagUnrepresentable, [switch]$SimulateWindowsServer2025)
$ErrorActionPreference = 'Stop'
. "$PSScriptRoot\AclTools.ps1"
if ($SimulateWindowsServer2025) { $SimulateNoFlagOnCreate = $true; $SimulateProtectedFlagUnrepresentable = $true }
if ($SimulateProtectedFlagUnrepresentable) {
  # Test-only model of the observed Server 2025 behaviour. The product code is untouched: only the OS-path writer is wrapped here.
  $script:RealSetDaclOsPath = ${function:Set-DaclOsPath}
  function Set-DaclOsPath([string]$Path, [string]$Sddl) {
    & $script:RealSetDaclOsPath $Path $Sddl
    if ((Get-DaclControlFlags $Sddl) -band [Security.AccessControl.ControlFlags]::DiscretionaryAclProtected) {
      $now = (Read-ObjectSecurity $Path).Sddl; if ($now -match '^D:([A-Z]*)(\(.*)$') { Set-DaclVerbatim $Path (('D:' + ($Matches[1] -replace 'AI|AR', '')) + $Matches[2]) }
    }
  }
}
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
$fail = 0; $skipped = 0; $completed = $false; $privRan = $false; $driveMapped = $false; $letter = ''
function Expect([string]$name, [bool]$cond) { if ($cond) { Write-Host "PASS  $name" -ForegroundColor Green } else { Write-Host "FAIL  $name" -ForegroundColor Red; $script:fail++ } }
# Fixture helpers. Creation defaults differ between Windows versions, so a fixture never relies on them: every state is SET and READ BACK.
function Set-AutoInheritedState([string]$p, [bool]$want) {
  $sddl = (Read-ObjectSecurity $p).Sddl
  if ($sddl -notmatch '^D:([A-Z]*)(\(.*)$') { throw "unexpected SDDL for ${p}: $sddl" }
  $prot = $Matches[1].Contains('P'); $rest = $Matches[2]
  [void](Set-DaclExact $p ('D:' + $(if ($prot) { 'P' } else { '' }) + $(if ($want) { 'AI' } else { '' }) + $rest))
}
function New-TestFile([string]$p) { Set-Content -LiteralPath $p -Value 'x'; if ($SimulateNoFlagOnCreate) { Set-AutoInheritedState $p $false } }
# Independent captures: icacls /save (Win32 view) and the .NET owner reader. They never use the tool's own reader.
function Capture-Icacls([string]$root) { $t = Join-Path $base ('cap-' + [guid]::NewGuid().ToString('N') + '.txt'); icacls.exe $root /save $t /T /C | Out-Null; $d = ConvertFrom-AclSave $t; [IO.File]::Delete($t); $d }
function Capture-Owners([string[]]$paths) { $h = @{}; foreach ($p in $paths) { $h[$p] = (Get-Item -LiteralPath $p -Force).GetAccessControl('Owner').GetOwner([Security.Principal.SecurityIdentifier]).Value }; $h }
# Compares the current state with the CAPTURED original SDDLs. A difference is acceptable ONLY for an object whose original was protected AND flagged,
# when the ACEs/masks/SIDs/order/protection are identical, the flag is the only difference, and the restore REPORTED the object as flag-only.
# (For a protected DACL there are no inherited ACEs; the OS-managed bit cannot be set on every Windows version - observed on Server 2025.)
function Get-RestoreProblems([hashtable]$origSddl, $restoreResult) {
  $pf = [Security.AccessControl.ControlFlags]::DiscretionaryAclProtected; $af = [Security.AccessControl.ControlFlags]::DiscretionaryAclAutoInherited
  $problems = @(); $accepted = @()
  foreach ($k in $origSddl.Keys) {
    $now = Snap $k; if ($now -eq $origSddl[$k]) { continue }
    $o = Get-DaclControlFlags $origSddl[$k]
    if (($o -band $pf) -and ($o -band $af) -and (Test-DaclSemanticEqual $origSddl[$k] $now) -and -not ((Get-DaclControlFlags $now) -band $af) -and (@($restoreResult.FlagOnly) -contains $k)) { $accepted += $k }
    else { $problems += (($k -replace [regex]::Escape($base), '<tmp>') + ': ' + (Compare-DaclSddl $origSddl[$k] $now)) }
  }
  [pscustomobject]@{ Problems = $problems; Accepted = $accepted; Unexpected = @(@($restoreResult.FlagOnly) | Where-Object { $accepted -notcontains $_ }) }
}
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
  Write-Host ('INFO  observed on this Windows: icacls /T {0} a junction and changed the ACL of a file OUTSIDE the tree. The tool never relies on this either way: Invoke-Icacls refuses /T and the walkers are asserted below to leave outside files untouched.' -f $(if (HasAce "$outside\secret.txt" $USERS) { 'FOLLOWS' } else { 'does not follow' }))
  icacls.exe $outside /remove:g "*$USERS" /T /C | Out-Null
  icacls.exe $root /grant "*${EVERYONE}:(OI)(CI)(R)" | Out-Null
  Write-Host ('INFO  observed on this Windows: icacls WITHOUT /T (OS inheritance) {0} the junction (outside file {1})' -f $(if (HasAce "$outside\secret.txt" $EVERYONE) { 'FOLLOWS' } else { 'does not follow' }), $(if (HasAce "$outside\secret.txt" $EVERYONE) { 'CHANGED' } else { 'untouched' }))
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

  Write-Host "`n-- 3b. REGRESSION: backup root directly under a drive root (the VPS failure): real UTF-16LE bytes, every path, owner and hash --"
  $nameCases = @(
    @('C:\Talimi-Staging', 'C:\', 'Talimi-Staging'), @('C:\Talimi-Staging\source\backend', 'C:\', 'Talimi-Staging\source\backend'),
    @('C:\x\Talimi-Staging', 'C:\x', 'Talimi-Staging'), @('D:\a b\Talimi-Staging\f.txt', 'D:\a b', 'Talimi-Staging\f.txt'))
  Expect 'the old formula really lost the first character under a drive root (documents the root cause)' (('C:\Talimi-Staging'.Substring('C:\'.Length + 1)) -eq 'alimi-Staging')
  Expect 'Get-RelativeName is correct for drive-root parents, ordinary parents and names with spaces' (@($nameCases | Where-Object { (Get-RelativeName $_[0] $_[1]) -ne $_[2] }).Count -eq 0)
  Expect 'Get-RelativeName refuses a path that is not below the parent' (Throws { Get-RelativeName 'C:\Other\x' 'C:\Talimi-Staging' })
  $letter = [string]([char[]]'ZYXWVUTSRQPONMLKJIH' | Where-Object { -not (Test-Path "$($_):\") } | Select-Object -First 1)
  $driveReal = Join-Path $base 'DriveReal'; New-Item -ItemType Directory $driveReal | Out-Null
  cmd /c "subst ${letter}: `"$driveReal`"" | Out-Null
  $driveMapped = $true
  try {
    Expect "fixture: a virtual drive ${letter}: exists, so the backup root's parent is a DRIVE ROOT ('${letter}:\')" (Test-Path "${letter}:\")
    $dr = "${letter}:\Talimi-Test"; $drAdm = "${letter}:\Talimi-Admin"
    New-Item -ItemType Directory "$dr\source\backend\public", "$dr\source\backend\storage\app\public", "$drAdm\acl-backup" | Out-Null
    Set-Content "$dr\source\backend\.env" 'S=1'; Set-Content "$dr\source\backend\storage\app\public\upload.txt" 'u'
    cmd /c "mklink /J `"$dr\source\backend\public\storage`" `"$dr\source\backend\storage\app\public`"" | Out-Null
    $drRoots = @($dr, $drAdm); $drAllowed = @{ "$dr\source\backend\public\storage" = "$dr\source\backend\storage\app\public" }
    Expect 'the parent of the backup root has a trailing separator, as on the VPS' ((Split-Path $dr -Parent) -eq "${letter}:\")
    $drM = New-AclBackup $dr "$drAdm\acl-backup\original" $drRoots $drAllowed
    $accl = "$drAdm\acl-backup\original\acl.txt"; $bytes = [IO.File]::ReadAllBytes($accl)
    Expect 'acl.txt starts with the UTF-16LE BOM (FF-FE) followed by the character T (54-00), not a truncated name' ($bytes[0] -eq 255 -and $bytes[1] -eq 254 -and $bytes[2] -eq 84 -and $bytes[3] -eq 0 -and $bytes[4] -eq 97 -and $bytes[5] -eq 0)
    $decoded = [Text.Encoding]::Unicode.GetString($bytes, 2, $bytes.Length - 2) -split "`r?`n"
    Expect 'an independent decode of the raw bytes gives the root name Talimi-Test as the first line' ($decoded[0] -eq 'Talimi-Test')
    $entries = @(foreach ($i in (Read-AclEntries $accl)) { $i })
    $live = @(Get-TreeObjects $dr | Where-Object { -not (Test-IsLink $_) } | ForEach-Object { $_.Substring($dr.Length - 'Talimi-Test'.Length) })
    Expect 'every acl.txt entry is a real object of the live tree (set equality with an independent path computation), no entry lost or invented' ($entries.Count -eq $live.Count -and @($entries | Where-Object { $live -notcontains $_.Name }).Count -eq 0)
    $ownRows = @(Import-Csv "$drAdm\acl-backup\original\owners.csv")
    Expect 'every owners.csv path lies under the root and maps to exactly one acl.txt entry; the storage link is recorded as a link' ((@($ownRows | Where-Object { $_.Reparse -ne 'True' }).Count -eq $entries.Count) -and (@($ownRows | Where-Object { $_.Reparse -eq 'True' }).Count -eq 1) -and @($ownRows | Where-Object { -not $_.Path.StartsWith("$dr", [StringComparison]::OrdinalIgnoreCase) }).Count -eq 0)
    $mf = Get-Content "$drAdm\acl-backup\original\manifest.json" -Raw | ConvertFrom-Json
    Expect 'the manifest records the root, the counts and SHA-256 values equal to an independent hash of the files' ($mf.root -eq $dr -and [int]$mf.objects -eq $entries.Count -and $mf.aclSha256 -eq (Get-FileHash $accl -Algorithm SHA256).Hash -and $mf.ownersSha256 -eq (Get-FileHash "$drAdm\acl-backup\original\owners.csv" -Algorithm SHA256).Hash)
    Expect 'the complete validator passes and the backup matches the live tree object by object' ((Test-AclBackup "$drAdm\acl-backup\original").objects -eq $entries.Count -and (Test-BackupAgainstLive "$drAdm\acl-backup\original" $drRoots) -eq $entries.Count)
    $drDry = Restore-AclBackup "$drAdm\acl-backup\original" $drRoots
    Expect 'restore compatibility: the dry run resolves every object (nothing missing, no owner difference, nothing behind a link)' ($drDry.Missing -eq 0 -and $drDry.OwnerDiffs -eq 0 -and $drDry.Linked -eq 0)
    $drOrig = @{}; foreach ($p in (Get-TreeObjects $dr)) { if (-not (Test-IsLink $p)) { $drOrig[$p] = Snap $p } }
    foreach ($p in $drOrig.Keys) { $it = Get-Item $p -Force; $s = if ($it.PSIsContainer) { New-Object Security.AccessControl.DirectorySecurity } else { New-Object Security.AccessControl.FileSecurity }; $s.SetSecurityDescriptorSddlForm("D:(A;;FA;;;SY)(A;;FA;;;BA)(A;;FA;;;$me)(A;;FR;;;WD)", 'Access'); $it.SetAccessControl($s) }
    $drRes = Restore-AclBackup "$drAdm\acl-backup\original" $drRoots -Apply
    $drRp = Get-RestoreProblems $drOrig $drRes
    Expect ('restore from a drive-root-parent backup returns every DACL to the captured original' + $(if ($drRp.Problems.Count) { ' -> ' + ($drRp.Problems -join ' || ') })) ($drRes.Applied -and $drRp.Problems.Count -eq 0 -and $drRp.Unexpected.Count -eq 0)
    Expect 'the storage link and the uploaded file behind it are untouched' ((Test-IsLink "$dr\source\backend\public\storage") -and (Get-Content "$dr\source\backend\storage\app\public\upload.txt") -eq 'u')
    Expect 'a corrupted copy of that file (first character of every name removed, hash refreshed) is rejected by the complete validator' (& {
      Copy-Item "$drAdm\acl-backup\original" "$drAdm\acl-backup\corrupt" -Recurse
      $ln = @(Get-Content "$drAdm\acl-backup\corrupt\acl.txt" -Encoding Unicode); for ($k = 0; $k -lt $ln.Count; $k += 2) { $ln[$k] = $ln[$k].Substring(1) }
      [IO.File]::WriteAllLines("$drAdm\acl-backup\corrupt\acl.txt", $ln, [Text.Encoding]::Unicode)
      $cm = Get-Content "$drAdm\acl-backup\corrupt\manifest.json" -Raw | ConvertFrom-Json; $cm.aclSha256 = (Get-FileHash "$drAdm\acl-backup\corrupt\acl.txt" -Algorithm SHA256).Hash; $cm | ConvertTo-Json | Set-Content "$drAdm\acl-backup\corrupt\manifest.json" -Encoding UTF8
      $msg = ''; try { Test-AclBackup "$drAdm\acl-backup\corrupt" | Out-Null } catch { $msg = $_.Exception.Message }
      $msg -match 'root name|outside' })
    Remove-Link "$dr\source\backend\public\storage"
  } finally {
    Remove-Link "$dr\source\backend\public\storage"
    if ($driveMapped) { cmd /c "subst ${letter}: /d" | Out-Null }
  }
  Expect 'the virtual drive was removed again' (-not (Test-Path "${letter}:\"))

  Write-Host "`n-- 3c. an INVALID existing original is never touched; a separate validated baseline is created, reused, and never replaced silently --"
  $st = "$base\SetupTree"; New-Item -ItemType Directory "$st\source\backend" | Out-Null; Set-Content "$st\source\backend\.env" 'S=1'
  $ab1 = "$base\ab1"; New-Item -ItemType Directory $ab1 | Out-Null; $rootsC = @($base)
  [void](New-AclBackup $st "$ab1\original" $rootsC @{})
  $ln = @(Get-Content "$ab1\original\acl.txt" -Encoding Unicode); for ($k = 0; $k -lt $ln.Count; $k += 2) { $ln[$k] = $ln[$k].Substring(1) }          # exactly the VPS file: first character of every name missing
  [IO.File]::WriteAllLines("$ab1\original\acl.txt", $ln, [Text.Encoding]::Unicode)
  $cm = Get-Content "$ab1\original\manifest.json" -Raw | ConvertFrom-Json; $cm.aclSha256 = (Get-FileHash "$ab1\original\acl.txt" -Algorithm SHA256).Hash; $cm | ConvertTo-Json | Set-Content "$ab1\original\manifest.json" -Encoding UTF8
  $snapOrig = { param($d) (Get-ChildItem $d -Recurse -File | Sort-Object FullName | ForEach-Object { '{0}|{1}|{2}|{3}' -f $_.Name, $_.Length, (Get-FileHash $_.FullName).Hash, $_.LastWriteTimeUtc.Ticks }) -join ';' }
  $origBefore = & $snapOrig "$ab1\original"
  Expect 'fixture: the existing original is INVALID in exactly the way seen on the VPS (hashes consistent, names truncated)' (Throws { Test-AclBackup "$ab1\original" })
  $plan1 = Resolve-SetupBackup $st $ab1 $rootsC @{} -PlanOnly
  Expect 'plan only: reports "recover" for the invalid original and creates nothing' ($plan1.Action -eq 'recover' -and @(Get-ChildItem $ab1 -Directory).Count -eq 1 -and -not (Test-Path "$ab1\baseline.json"))
  $res1 = Resolve-SetupBackup $st $ab1 $rootsC @{}
  Expect 'a SEPARATE recovery backup is created, fully valid, and matches the live tree' ($res1.Action -eq 'recover' -and (Split-Path $res1.Dir -Leaf) -like 'recovery-*' -and (Test-AclBackup $res1.Dir).objects -gt 0 -and (Test-BackupAgainstLive $res1.Dir $rootsC) -gt 0)
  Expect 'the invalid original is byte-for-byte, timestamp-for-timestamp unchanged (not overwritten, deleted or repaired)' ((& $snapOrig "$ab1\original") -eq $origBefore)
  $ptr1 = Read-BaselinePointer $ab1
  Expect 'baseline.json names the recovery set and records the invalid original with the reason' ($ptr1.dir -eq $res1.Dir -and @($ptr1.invalidBackups).Count -eq 1 -and $ptr1.invalidBackups[0].dir -eq "$ab1\original" -and $ptr1.invalidBackups[0].reason -match 'root name|outside')
  Expect 'cross-check: the tree is unchanged since the failed attempt (every descriptor identical)' ($res1.CrossCheck.Unchanged -and $res1.CrossCheck.Identical -eq $res1.CrossCheck.Compared -and $res1.CrossCheck.Compared -gt 0)
  $dirsBefore = @(Get-ChildItem $ab1 -Directory).Count
  $res1b = Resolve-SetupBackup $st $ab1 $rootsC @{}
  Expect 'resume: running it again REUSES the validated baseline and creates nothing new' ($res1b.Action -eq 'reuse' -and $res1b.Dir -eq $res1.Dir -and @(Get-ChildItem $ab1 -Directory).Count -eq $dirsBefore)
  $recAcl = Join-Path $res1.Dir 'acl.txt'; $recBytes = [IO.File]::ReadAllBytes($recAcl)
  [IO.File]::WriteAllBytes($recAcl, ($recBytes + [byte[]](1, 2)))
  Expect 'a baseline that was modified after validation is refused (never silently replaced)' ((Throws { Resolve-SetupBackup $st $ab1 $rootsC @{} }) -and @(Get-ChildItem $ab1 -Directory).Count -eq $dirsBefore)
  [IO.File]::WriteAllBytes($recAcl, $recBytes)
  $ab2 = "$base\ab2"; New-Item -ItemType Directory $ab2 | Out-Null; Copy-Item "$ab1\original" "$ab2\original" -Recurse
  Expect 'if the ACL phase already started, an invalid original cannot be replaced by a "pristine" baseline: refused, nothing created' ((Throws { Resolve-SetupBackup $st $ab2 $rootsC @{} -AclPhaseStarted }) -and @(Get-ChildItem $ab2 -Directory).Count -eq 1)
  $ab3 = "$base\ab3"; New-Item -ItemType Directory $ab3 | Out-Null; [void](New-AclBackup $st "$ab3\original" $rootsC @{})
  $res3 = Resolve-SetupBackup $st $ab3 $rootsC @{}
  Expect 'a VALID existing original is adopted (pointer written) without creating another backup' ($res3.Action -eq 'adopt' -and (Read-BaselinePointer $ab3).dir -eq "$ab3\original" -and @(Get-ChildItem $ab3 -Directory).Count -eq 1)
  $ab4 = "$base\ab4"; New-Item -ItemType Directory $ab4 | Out-Null
  $realTbl = ${function:Test-BackupAgainstLive}
  function Test-BackupAgainstLive { throw 'simulated live cross-check failure' }
  $failedMsg = ''; try { [void](New-AclBackup $st "$ab4\original" $rootsC @{}) } catch { $failedMsg = $_.Exception.Message }
  Set-Item -Path function:Test-BackupAgainstLive -Value $realTbl
  $failedSets = @(Get-ChildItem $ab4 -Directory | Where-Object { $_.Name -like 'original.failed-*' })
  Expect 'a failed backup never leaves an "original": the incomplete set is KEPT as original.failed-*, nothing partial remains' ($failedMsg -match 'FAILED' -and -not (Test-Path "$ab4\original") -and $failedSets.Count -eq 1 -and @(Get-ChildItem $ab4 -Directory | Where-Object { $_.Name -like '*.partial-*' }).Count -eq 0 -and @(Get-ChildItem $failedSets[0].FullName -File).Count -eq 3)

  Write-Host "`n-- 3d. resumable setup state: partial setup can never be reported as complete; no secrets in the state --"
  $adm = "$base\adm"; New-Item -ItemType Directory $adm | Out-Null
  $s0 = Initialize-SetupState $adm
  Expect 'a new setup state starts in-progress with no phase done' ($s0.status -eq 'in-progress' -and @($s0.phases.PSObject.Properties).Count -eq 0)
  Set-SetupPhase $adm 'accounts' 'done'; Set-SetupPhase $adm 'admin-lock' 'done'; Set-SetupPhase $adm 'backup' 'started'
  Expect 'completion is refused while any phase is not done (cannot report a partial setup as complete)' ((Throws { Complete-SetupState $adm }) -and (Get-SetupState $adm).status -ne 'complete')
  Set-SetupFailed $adm 'backup' ('boom ' * 400)
  $sf = Get-SetupState $adm
  Expect 'a failure is recorded with the phase and a bounded message' ($sf.status -eq 'failed' -and $sf.failedPhase -eq 'backup' -and $sf.error.Length -le 500)
  $s1 = Initialize-SetupState $adm
  Expect 'resume: re-initialising keeps the phases already done and clears the failure' ($s1.status -eq 'in-progress' -and $s1.failedPhase -eq '' -and $s1.phases.accounts.status -eq 'done' -and $s1.phases.'admin-lock'.status -eq 'done')
  Expect 'Test-SetupPhaseStarted reports exactly the phases that were entered' ((Test-SetupPhaseStarted $adm 'backup') -and -not (Test-SetupPhaseStarted $adm 'acl-changes'))
  foreach ($ph in $script:SetupPhases) { Set-SetupPhase $adm $ph 'done' }
  Complete-SetupState $adm
  Expect 'only when EVERY phase is done does the state become complete' ((Get-SetupState $adm).status -eq 'complete' -and $script:SetupPhases.Count -eq 7)
  Expect 'the state file contains no secret-like content' ((Get-Content (Join-Path $adm 'setup-state.json') -Raw) -notmatch '(?i)password|secret|token|pw\b')
  $setupText = Get-Content (Join-Path (Split-Path $PSScriptRoot -Parent | Join-Path -ChildPath 'windows') 'Setup-Server.ps1') -Raw
  Expect 'Setup-Server.ps1 never prints, logs or stores a service-account password' ($setupText -notmatch 'shown once' -and $setupText -notmatch '(?m)Write-Host[^\n]*\$pw' -and $setupText -match '\$pw = \$null')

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
  $rp5 = Get-RestoreProblems $orig $res
  if ($rp5.Accepted.Count) { Write-Host ('INFO  {0} protected+flagged original(s) restored with the OS-managed flag missing (reported as flag-only): this Windows could not set the flag on a protected DACL' -f $rp5.Accepted.Count) }
  Expect ('restore -Apply returns every saved DACL to the backup state (verified inside the function)' + $(if ($rp5.Problems.Count -or $rp5.Unexpected.Count) { ' -> ' + ($rp5.Problems -join ' || ') + ' | unexpected flag-only: ' + ($rp5.Unexpected -join ', ') })) ($res.Applied -and $rp5.Problems.Count -eq 0 -and $rp5.Unexpected.Count -eq 0)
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

  Write-Host "`n-- 5a2. capability matrix: which DACL states can THIS Windows represent? (a fixture establishes a state, reads it back and uses what was ACHIEVED) --"
  $protFlag = [Security.AccessControl.ControlFlags]::DiscretionaryAclProtected
  $expl = "(A;OICI;FA;;;SY)(A;OICI;FA;;;BA)(A;OICI;FA;;;$me)"
  $capRoot = "$base\Cap"; New-Item -ItemType Directory $capRoot | Out-Null
  function Get-State([string]$p) { $f = Get-DaclControlFlags (Snap $p); [pscustomobject]@{ Flag = [bool]($f -band $aiFlag); Protected = [bool]($f -band $protFlag); Text = [string]$f } }
  # Tries, in order, every native method known to produce "protected + auto-inherited". Returns the method that WORKED (verified by reading the descriptor back) or $null.
  function Try-EstablishProtectedAi([string]$p) {
    $ok = { $s = Get-State $p; $s.Flag -and $s.Protected }
    Set-DaclOsPath $p "D:PAI$expl";                                         if (& $ok) { return 'SetNamedSecurityInfo with PROTECTED_DACL on the explicit ACEs' }
    Set-DaclOsPath $p "D:AI$expl"; Set-DaclOsPath $p "D:PAI$expl";         if (& $ok) { return 'flag first on an unprotected DACL, then SetNamedSecurityInfo with PROTECTED_DACL' }
    if (-not $SimulateProtectedFlagUnrepresentable) { Set-DaclOsPath $p "D:AI$expl"; icacls.exe $p /inheritance:d | Out-Null; if (& $ok) { return 'flag first, then icacls /inheritance:d' } }
    $null
  }
  New-TestFile "$capRoot\u.txt"
  Set-AutoInheritedState "$capRoot\u.txt" $true;  $capUAI = (Get-State "$capRoot\u.txt").Flag -and -not (Get-State "$capRoot\u.txt").Protected
  Set-AutoInheritedState "$capRoot\u.txt" $false; $capUNo = -not (Get-State "$capRoot\u.txt").Flag
  New-Item -ItemType Directory "$capRoot\pd" | Out-Null; [void](Set-DaclExact "$capRoot\pd" "D:P$expl"); $capPNo = (Get-State "$capRoot\pd").Protected -and -not (Get-State "$capRoot\pd").Flag
  New-Item -ItemType Directory "$capRoot\pai" | Out-Null; $paiMethod = Try-EstablishProtectedAi "$capRoot\pai"
  Write-Host ("INFO  capability: unprotected + flag = {0}; unprotected, no flag = {1}; protected, no flag = {2}; protected + flag = {3}" -f $(if ($capUAI) { 'yes' } else { 'NO' }), $(if ($capUNo) { 'yes' } else { 'NO' }), $(if ($capPNo) { 'yes' } else { 'NO' }), $(if ($paiMethod) { "yes (via: $paiMethod)" } else { 'NO - not representable on this Windows by any tried method (observed flags: ' + (Get-State "$capRoot\pai").Text + ')' }))
  Expect 'required capabilities exist: unprotected+flag, unprotected without flag, protected without flag (the states real Talimi files are in)' ($capUAI -and $capUNo -and $capPNo)
  $script:paiRepresentable = [bool]$paiMethod

  Write-Host "`n-- 5b. exact restore of DACLs WITH and WITHOUT the flag, protected or not; expectations come from CAPTURED originals, never from wishes --"
  $ax = "$base\AiRoot"; New-Item -ItemType Directory "$ax\dProt", "$ax\dPai" | Out-Null
  [void](Set-DaclExact "$ax\dProt" ("D:P(A;OICI;FA;;;SY)(A;OICI;FA;;;BA)(A;OICI;FA;;;$me)(A;OICI;0x1301bf;;;S-1-5-32-545)"))      # protected, no flag (verbatim write: always representable)
  $dPaiMethod = Try-EstablishProtectedAi "$ax\dPai"
  if (-not $dPaiMethod) { [void](Set-DaclExact "$ax\dPai" "D:P$expl") }                                                           # not representable here: use the protected state that IS (tested for the flag in 5e)
  foreach ($f in "$ax\f1.txt", "$ax\f2.txt", "$ax\dProt\g.txt", "$ax\dPai\h.txt") { New-TestFile $f }                          # children created after their parent's DACL, so inherited ACEs are consistent
  $required = [ordered]@{ "$ax" = $true; "$ax\f1.txt" = $true; "$ax\f2.txt" = $false; "$ax\dProt\g.txt" = $true; "$ax\dPai\h.txt" = $false }
  foreach ($k in $required.Keys) { Set-AutoInheritedState $k $required[$k] }
  $axObjs = @(Get-TreeObjects $ax)
  $ax0 = @{}; foreach ($p in $axObjs) { $ax0[$p] = Read-ObjectSecurity $p }                                                    # capture 1: the tool's reader
  $axIc0 = Capture-Icacls $ax; $axOwn0 = Capture-Owners $axObjs                                                                # capture 2 and 3: independent readers (icacls /save, .NET owner)
  $fixBad = @($required.Keys | Where-Object { [bool]((Get-DaclControlFlags $ax0[$_].Sddl) -band $aiFlag) -ne $required[$_] } | ForEach-Object { '{0} expected flag={1} observed {2}' -f ($_ -replace [regex]::Escape($base), '<tmp>'), $required[$_], (Get-DaclControlFlags $ax0[$_].Sddl) })
  Expect ('fixture: every REQUIRED state was established and read back (flag and no-flag, protected and unprotected)' + $(if ($fixBad) { ' -> ' + ($fixBad -join '; ') })) ($fixBad.Count -eq 0)
  $dProtS = Get-State "$ax\dProt"; $dPaiS = Get-State "$ax\dPai"
  Expect ('fixture: both folders are protected; dProt has no flag; dPai has the flag exactly when a verified method established it (' + $(if ($dPaiMethod) { 'established via ' + $dPaiMethod } else { 'not representable here, using protected-without-flag' }) + ')') ($dProtS.Protected -and -not $dProtS.Flag -and $dPaiS.Protected -and ($dPaiS.Flag -eq [bool]$dPaiMethod))
  [void](New-AclBackup $ax "$backups\ai-orig" $roots @{})
  foreach ($p in $axObjs) { $it = Get-Item $p -Force; $s = if ($it.PSIsContainer) { New-Object Security.AccessControl.DirectorySecurity } else { New-Object Security.AccessControl.FileSecurity }; $s.SetSecurityDescriptorSddlForm("D:(A;;FA;;;SY)(A;;FA;;;BA)(A;;FA;;;$me)(A;;FR;;;WD)", 'Access'); $it.SetAccessControl($s) }      # OS path: changes every ACE and the flag/protection everywhere
  Write-Host ('INFO  observed: after a write through the OS path, objects carrying the flag = {0} of {1}; protected objects = {2}' -f @($axObjs | Where-Object { (Get-State $_).Flag }).Count, $axObjs.Count, @($axObjs | Where-Object { (Get-State $_).Protected }).Count)
  $rai = Restore-AclBackup "$backups\ai-orig" $roots -Apply
  $exBad = @($ax0.Keys | Where-Object { (Snap $_) -ne $ax0[$_].Sddl } | ForEach-Object { ($_ -replace [regex]::Escape($base), '<tmp>') + ': ' + (Compare-DaclSddl $ax0[$_].Sddl (Snap $_)) })
  $axMap = @{}; foreach ($k in $ax0.Keys) { $axMap[$k] = $ax0[$k].Sddl }
  $rp = Get-RestoreProblems $axMap $rai
  if ($rp.Accepted.Count) { Write-Host ('INFO  {0} protected+flagged original(s) restored without the OS-managed flag (reported as flag-only)' -f $rp.Accepted.Count) }
  Expect ('restore is EXACT against the originally captured descriptors (ACE order, SIDs, masks, protection; the OS-managed flag only where this Windows cannot set it on a protected DACL, and then reported)' + $(if ($rp.Problems.Count -or $rp.Unexpected.Count) { ' -> differing: ' + ($rp.Problems -join ' || ') + ' | unexpected flag-only: ' + ($rp.Unexpected -join ', ') })) ($rai.Applied -and $rp.Problems.Count -eq 0 -and $rp.Unexpected.Count -eq 0)
  $axIc1 = Capture-Icacls $ax; $acceptedRel = @($rp.Accepted | ForEach-Object { $_.Substring($base.Length + 1) })
  $icBad = @($axIc0.Keys | Where-Object { $axIc1[$_] -ne $axIc0[$_] -and -not ($acceptedRel -contains $_ -and (Test-DaclSemanticEqual $axIc0[$_] $axIc1[$_])) })
  Expect ('restore is exact against the INDEPENDENT icacls /save capture taken before the mutation' + $(if ($icBad) { ' -> differs: ' + ($icBad -join ', ') })) ($icBad.Count -eq 0)
  $axOwn1 = Capture-Owners $axObjs; $ownBad = @($axObjs | Where-Object { $axOwn1[$_] -ne $axOwn0[$_] })
  Expect ('original owners are restored (independent .NET reader)' + $(if ($ownBad) { ' -> differs: ' + ($ownBad -join ', ') })) ($ownBad.Count -eq 0)
  $stateBad = @($axObjs | Where-Object { ((Get-State $_).Flag -ne [bool]((Get-DaclControlFlags $ax0[$_].Sddl) -band $aiFlag) -and ($rp.Accepted -notcontains $_)) -or (Get-State $_).Protected -ne [bool]((Get-DaclControlFlags $ax0[$_].Sddl) -band $protFlag) })
  Expect ('every object keeps the flag and protection state it had when captured' + $(if ($stateBad) { ' -> ' + (($stateBad | ForEach-Object { ($_ -replace [regex]::Escape($base), '<tmp>') + ' now ' + (Get-State $_).Text }) -join '; ') })) ($stateBad.Count -eq 0)
  Expect 'meaningful content intact: four ACEs with the original masks, SIDs, inheritance flags and order on the protected folder' ((Test-DaclSemanticEqual $ax0["$ax\dProt"].Sddl (Snap "$ax\dProt")) -and @((New-Object Security.AccessControl.RawSecurityDescriptor ('O:SYG:SY' + (Snap "$ax\dProt"))).DiscretionaryAcl).Count -eq 4)

  Write-Host "`n-- 5e. a SAVED descriptor that is protected AND flagged, whether or not this Windows can create one --"
  # Redesign for a state Windows may be unable to produce: a synthetic saved descriptor (edited into a real backup set) is restored. The invariant
  # tested is the real security one: ACEs, masks, SIDs, order and PROTECTION are identical; if only the OS-managed bit differs it is REPORTED, never silent.
  $se = "$base\SynRoot"; New-Item -ItemType Directory "$se\q" | Out-Null; [void](Set-DaclExact "$se\q" "D:P$expl")
  [void](New-AclBackup $se "$backups\syn-orig" $roots @{})
  $synLines = @(Get-Content "$backups\syn-orig\acl.txt" -Encoding Unicode)
  for ($k = 0; $k -lt $synLines.Count - 1; $k++) { if ($synLines[$k] -eq 'SynRoot\q') { $synLines[$k + 1] = $synLines[$k + 1] -replace '^D:P(?!AI)', 'D:PAI' } }
  [IO.File]::WriteAllLines("$backups\syn-orig\acl.txt", $synLines, [Text.Encoding]::Unicode)
  $synM = Get-Content "$backups\syn-orig\manifest.json" -Raw | ConvertFrom-Json; $synM.aclSha256 = (Get-FileHash "$backups\syn-orig\acl.txt" -Algorithm SHA256).Hash; $synM | ConvertTo-Json | Set-Content "$backups\syn-orig\manifest.json" -Encoding UTF8
  $synSaved = $null; foreach ($i in (Read-AclSave "$backups\syn-orig\acl.txt")) { if ($i.Name -eq 'SynRoot\q') { $synSaved = $i.Sddl } }
  if (-not $synSaved) { throw 'synthetic fixture: the saved entry for SynRoot\q was not found' }
  Expect 'fixture: the synthetic saved descriptor really is protected and flagged' (((Get-DaclControlFlags $synSaved) -band $protFlag) -and ((Get-DaclControlFlags $synSaved) -band $aiFlag))
  $sq = New-Object Security.AccessControl.DirectorySecurity; $sq.SetSecurityDescriptorSddlForm("D:(A;;FA;;;SY)(A;;FA;;;BA)(A;;FA;;;$me)(A;;FR;;;WD)", 'Access'); (Get-Item "$se\q").SetAccessControl($sq)
  $rsy = Restore-AclBackup "$backups\syn-orig" $roots -Apply
  $qNow = Snap "$se\q"; $qExact = ($qNow -eq $synSaved); $qReported = @($rsy.FlagOnly | Where-Object { $_ -like '*\q' }).Count -eq 1
  Write-Host ('INFO  observed: restoring a protected+flagged descriptor on this Windows -> {0}' -f $(if ($qExact) { 'EXACT (including the flag)' } else { 'ACEs and protection restored; the OS-managed flag cannot be set here and is reported as flag-only' }))
  Expect 'synthetic protected+flag: identical ACEs, masks, SIDs, order and PROTECTION after restore' ($rsy.Applied -and (Test-DaclSemanticEqual $synSaved $qNow) -and ((Get-DaclControlFlags $qNow) -band $protFlag))
  Expect 'synthetic protected+flag: if (and only if) the flag differs it is reported as flag-only; an exact restore reports nothing' (($qExact -and -not $qReported) -or (-not $qExact -and $qReported))
  Expect 'synthetic protected+flag: nothing besides the OS-managed bit can differ' ($qExact -or ($qNow.Replace('D:P', 'D:PAI') -eq $synSaved -or (Test-DaclSemanticEqual $synSaved $qNow)))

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
    $privRan = $true
    } catch { Expect ("privileged section aborted: " + ($_.Exception.Message -replace '\s+', ' ')) $false }     # never a silent pass: an error here is a FAIL
    $ErrorActionPreference = 'Stop'
  }
  @([pscustomobject]@{ Path = 'a'; OwnerSid = 'S-1-5-32-545'; Reparse = 'False' }, [pscustomobject]@{ Path = 'b'; OwnerSid = 'S-1-5-32-544'; Reparse = 'False' }, [pscustomobject]@{ Path = 'c'; OwnerSid = 'S-1-1-0'; Reparse = 'False' }) | Export-Csv "$backups\fake-owners.csv" -NoTypeInformation
  Expect 'risky-owner detection finds Users/Everyone-owned objects, not Administrators' ((Get-RiskyOwnerRows "$backups\fake-owners.csv" @('S-1-5-32-545', 'S-1-1-0', 'S-1-5-11')).Count -eq 2)
  $completed = $true
}
catch { Expect ("test script aborted: " + ($_.Exception.Message -replace '\s+', ' ')) $false }
finally {
  foreach ($j in "$B\public\storage", "$root\extlink", "$root\toolslink") { Remove-Link $j }
  if ($driveMapped -and $letter) { cmd /c "subst ${letter}: /d" 2>&1 | Out-Null }
  if (Test-Path $base) {
    Assert-Disposable $base
    $ErrorActionPreference = 'Continue'
    if ($isAdmin) { icacls.exe $base /setowner '*S-1-5-32-544' /T /C 2>&1 | Out-Null }     # disposable tree only (links already removed): let cleanup succeed after owner tests
    icacls.exe $base /reset /T /C 2>&1 | Out-Null; [IO.Directory]::Delete($base, $true)
  }
}
if (-not $completed) { Write-Host 'FAIL  the test body did not run to completion (incomplete execution can never pass)' -ForegroundColor Red; $fail++ }
if (($isAdmin -or $AttemptPrivileged) -and -not $privRan) { Write-Host 'FAIL  the privileged section did not run to completion (sections 9a/9b/9c incomplete)' -ForegroundColor Red; $fail++ }
Write-Host ("`nOffline ACL rollback test: {0}; skipped (need Administrator): {1}" -f $(if ($fail) { "$fail FAILED" } else { 'all executed checks passed' }), $skipped)
exit $(if ($fail) { 1 } else { 0 })
