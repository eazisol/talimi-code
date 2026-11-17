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
#>
[CmdletBinding()]
param([switch]$RequireAdministrator, [switch]$AttemptPrivileged)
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
function Throws([scriptblock]$b) { try { & $b | Out-Null; $false } catch { $true } }
function Remove-Link([string]$p) { if (Test-Path -LiteralPath $p) { cmd /c "rmdir `"$p`"" | Out-Null } }   # removes the link, never its target
function HasAce([string]$p, [string]$sid) { [bool](@((Get-Item -LiteralPath $p -Force).GetAccessControl('Access').GetAccessRules($true, $true, [Security.Principal.SecurityIdentifier]) | Where-Object { $_.IdentityReference.Value -eq $sid }).Count) }
function Snap([string]$p) { (Read-ObjectSecurity $p).Sddl }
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
  # ROOT CAUSE of the elevated failure: an inherited CREATOR OWNER ACE is materialized with the object's CURRENT owner whenever its DACL is written.
  $co = "$base\CoParent"; New-Item -ItemType Directory $co | Out-Null; icacls.exe $co /grant '*S-1-3-0:(OI)(CI)(IO)(F)' | Out-Null
  New-Item -ItemType Directory "$co\child" | Out-Null
  $s1 = (Read-ObjectSecurity "$co\child").Sddl
  Expect 'a child of a CREATOR OWNER template carries an inherited ACE with its OWNER SID' ($s1 -match [regex]::Escape($me))
  $faked = $s1.Replace($me, 'S-1-5-32-544')                                       # "saved while the owner was Administrators"
  $diBox = New-Object IO.DirectoryInfo("$co\child"); $secBox = New-Object Security.AccessControl.DirectorySecurity
  $secBox.SetSecurityDescriptorSddlForm($faked, [Security.AccessControl.AccessControlSections]::Access); $diBox.SetAccessControl($secBox)
  Expect 'writing a saved DACL re-materializes that ACE with the CURRENT owner (so owners must be restored BEFORE DACLs)' ((Read-ObjectSecurity "$co\child").Sddl -eq $s1 -and (Read-ObjectSecurity "$co\child").Sddl -ne $faked)
  $cmp = Compare-DaclSddl $faked $s1
  Expect 'Compare-DaclSddl names the exact differing ACE and SIDs (diagnostics for any future mismatch)' ($cmp -match 'ACE\[' -and $cmp -match 'S-1-5-32-544' -and $cmp -match [regex]::Escape($me))
  Expect 'Compare-DaclSddl reports identical DACLs as formatting-only' ((Compare-DaclSddl $s1 $s1) -match 'structurally equal')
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
    Expect '9c setup: DACLs contain an owner-dependent inherited ACE for the original owner' ($c0[$cr].Sddl -match [regex]::Escape($c0[$cr].OwnerSid))
    [void](New-AclBackup $cr "$backups\co-orig" $roots @{})
    foreach ($p in (Get-TreeObjects $cr)) { icacls.exe $p /setowner "*$USERS" | Out-Null }
    $cres = Restore-AclBackup "$backups\co-orig" $roots -Apply
    $cbad = @($c0.Keys | Where-Object { (Get-OwnerSid $_) -ne $c0[$_].OwnerSid -or (Read-ObjectSecurity $_).Sddl -ne $c0[$_].Sddl })
    Expect '9c EVERY original owner and DACL (incl. owner-dependent inherited ACEs, flags, order) is restored exactly' ($cres.Applied -and $cbad.Count -eq 0 -and ($cres.Phases -join ',') -eq 'owners,dacl,verify')
    Expect '9c the restored root carries NO ACE for the temporary owner (Users)' (-not ((Read-ObjectSecurity $cr).Sddl -match [regex]::Escape($USERS)))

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
    Expect '9b native `icacls <PARENT> /restore` of an icacls-made file restores every DACL exactly' ($okExit -and @($before1.Keys | Where-Object { $a2[$_] -ne $before1[$_] }).Count -eq 0)
    # our own acl.txt through the native command
    [void](New-AclBackup $nt "$backups\native-own" $roots @{}); $own = ConvertFrom-AclSave "$backups\native-own\acl.txt"
    icacls.exe $nt /inheritance:r | Out-Null; icacls.exe $nt /grant "*${EVERYONE}:(OI)(CI)R" /T /C | Out-Null
    $out2 = icacls.exe $base /restore "$backups\native-own\acl.txt" 2>&1 | Out-String
    $okExit2 = ($LASTEXITCODE -eq 0 -and $out2 -match 'Successfully processed' -and $out2 -notmatch 'Failed processing [1-9]')
    $bad2 = @($own.Keys | Where-Object { (Read-ObjectSecurity (Join-Path $base $_)).Sddl -ne $own[$_] })
    Expect '9b native `icacls <PARENT> /restore` of Talimi''s OWN acl.txt restores every DACL exactly' ($okExit2 -and $bad2.Count -eq 0)
    Expect '9b Restore-AclBackup and the native command agree on the final state' ((Restore-AclBackup "$backups\native-own" $roots -Apply).Applied)
    } catch { Expect ("privileged section aborted: " + ($_.Exception.Message -replace '\s+', ' ')) $false }     # never a silent pass: an error here is a FAIL
    $ErrorActionPreference = 'Stop'
  }
  @([pscustomobject]@{ Path = 'a'; OwnerSid = 'S-1-5-32-545'; Reparse = 'False' }, [pscustomobject]@{ Path = 'b'; OwnerSid = 'S-1-5-32-544'; Reparse = 'False' }, [pscustomobject]@{ Path = 'c'; OwnerSid = 'S-1-1-0'; Reparse = 'False' }) | Export-Csv "$backups\fake-owners.csv" -NoTypeInformation
  Expect 'risky-owner detection finds Users/Everyone-owned objects, not Administrators' ((Get-RiskyOwnerRows "$backups\fake-owners.csv" @('S-1-5-32-545', 'S-1-1-0', 'S-1-5-11')).Count -eq 2)
}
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
