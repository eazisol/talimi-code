<#
.SYNOPSIS
  OFFLINE test of the link-safe ACL backup / modification / restore logic used by Setup-Server.ps1.
  Works only on a disposable folder it creates under %TEMP% (talimi-acltest-<guid>) and deletes afterwards. It models
  Laravel's public\storage link with a junction. Never touches C:\Talimi-*, IIS, services, accounts, CPA or any other path.
  Needs no administrator rights, so checks that need Administrator are reported as SKIP, never as PASS.
#>
$ErrorActionPreference = 'Stop'
. "$PSScriptRoot\AclTools.ps1"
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
  Write-Host 'SKIP  owner WRITE success path (icacls /setowner to another principal) needs Administrator; only its fail-closed behaviour is tested here.' -ForegroundColor Yellow; $skipped++
  Write-Host 'SKIP  native `icacls <PARENT> /restore` of acl.txt needs Administrator (it exits 1300 without it); the supported rollback is Restore-TalimiAcl.ps1.' -ForegroundColor Yellow; $skipped++
  @([pscustomobject]@{ Path = 'a'; OwnerSid = 'S-1-5-32-545'; Reparse = 'False' }, [pscustomobject]@{ Path = 'b'; OwnerSid = 'S-1-5-32-544'; Reparse = 'False' }, [pscustomobject]@{ Path = 'c'; OwnerSid = 'S-1-1-0'; Reparse = 'False' }) | Export-Csv "$backups\fake-owners.csv" -NoTypeInformation
  Expect 'risky-owner detection finds Users/Everyone-owned objects, not Administrators' ((Get-RiskyOwnerRows "$backups\fake-owners.csv" @('S-1-5-32-545', 'S-1-1-0', 'S-1-5-11')).Count -eq 2)
}
finally {
  foreach ($j in "$B\public\storage", "$root\extlink", "$root\toolslink") { Remove-Link $j }
  if (Test-Path $base) { icacls.exe $base /reset /T /C 2>&1 | Out-Null; [IO.Directory]::Delete($base, $true) }
}
Write-Host ("`nOffline ACL rollback test: {0}; skipped (need Administrator): {1}" -f $(if ($fail) { "$fail FAILED" } else { 'all executed checks passed' }), $skipped)
exit $(if ($fail) { 1 } else { 0 })
