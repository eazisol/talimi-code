<#
.SYNOPSIS
  OFFLINE test of the ACL backup / restore / owner recovery logic used by Setup-Server.ps1.
  Works only on a disposable folder it creates under %TEMP% (talimi-acltest-<guid>) and deletes afterwards.
  Never touches C:\Talimi-*, IIS, services, accounts, CPA or any other path. Needs no administrator rights, so the
  checks that need Administrator (native `icacls /restore`, owner WRITE) are reported as SKIP, never as PASS.
#>
$ErrorActionPreference = 'Stop'
. "$PSScriptRoot\AclTools.ps1"
$base = Join-Path ([IO.Path]::GetTempPath()) ('talimi-acltest-' + [guid]::NewGuid().ToString('N'))
$root = Join-Path $base 'Talimi-Test'           # plays C:\Talimi-Staging
$backups = Join-Path $base 'backups'            # plays C:\Talimi-Admin\acl-backup
$roots = @($base)
$fail = 0; $skipped = 0
function Expect([string]$name, [bool]$cond) { if ($cond) { Write-Host "PASS  $name" -ForegroundColor Green } else { Write-Host "FAIL  $name" -ForegroundColor Red; $script:fail++ } }
function Throws([scriptblock]$b) { try { & $b | Out-Null; $false } catch { $true } }
function Snapshot([string]$p) { $t = Join-Path $base ('snap-' + [guid]::NewGuid().ToString('N') + '.txt'); icacls.exe $p /save $t /T /C | Out-Null; $d = ConvertFrom-AclSave $t; [IO.File]::Delete($t); foreach ($k in @($d.Keys | Where-Object { $_ -like '*toolslink' })) { $d.Remove($k) }; $d }   # the link object's own DACL is not restored (it grants no access to data)
function Same($a, $b) { @($a.Keys | Where-Object { -not $b.ContainsKey($_) -or $b[$_] -ne $a[$_] }).Count -eq 0 }
function Remove-Link([string]$p) { if (Test-Path -LiteralPath $p) { cmd /c "rmdir `"$p`"" | Out-Null } }   # removes the link, never its target
try {
  New-Item -ItemType Directory -Path "$root\source\backend\storage", "$root\source\backend\app", "$root\tools", $backups | Out-Null
  Set-Content "$root\source\backend\app\code.php" '<?php'; Set-Content "$root\source\backend\storage\log.txt" 'x'; Set-Content "$root\source\backend\.env" 'SECRET=1'
  $me = [Security.Principal.WindowsIdentity]::GetCurrent().User.Value

  Write-Host "`n-- 1. base path of icacls /save and /restore --"
  $raw = Join-Path $base 'raw.txt'
  icacls.exe $root /save $raw /T /C | Out-Null
  Expect "save file names are relative to the PARENT (first line = '$(Split-Path $root -Leaf)')" ((Get-Content $raw -Encoding Unicode | Select-Object -First 1) -eq (Split-Path $root -Leaf))
  Expect 'save file holds DACLs only: no owner (O:) section, so owners must be saved separately' (@(Get-Content $raw -Encoding Unicode | Where-Object { $_ -match '^O:' }).Count -eq 0)
  $before = Snapshot $root
  icacls.exe $root /inheritance:r | Out-Null; icacls.exe $root /grant "*S-1-5-32-545:(OI)(CI)M" /T /C | Out-Null
  Expect 'mutation changed the DACLs' (-not (Same $before (Snapshot $root)))
  $ErrorActionPreference = 'Continue'; $null = icacls.exe $base /restore $raw 2>&1; $code = $LASTEXITCODE; $ErrorActionPreference = 'Stop'
  if ($code -eq 1300) { Write-Host 'SKIP  native `icacls <PARENT> /restore` needs Administrator (exit 1300 here, nothing restored). Verify once on the VPS: Restore-TalimiAcl.ps1 -UseIcacls' -ForegroundColor Yellow; $skipped++ }
  else { Expect 'native icacls /restore with the PARENT as base restores the DACLs exactly' (Same $before (Snapshot $root)) }

  Write-Host "`n-- 2. New-AclBackup / Restore-AclBackup (the code Setup-Server uses) --"
  icacls.exe $root /reset /T /C | Out-Null                                    # known clean state for section 2
  cmd /c "mklink /J `"$root\junction`" `"$base\backups`"" | Out-Null          # link that leaves the tree
  Expect 'a junction pointing OUTSIDE the tree makes the backup refuse (icacls /T would follow it)' (Throws { New-AclBackup $root "$backups\refused" $roots -AllowInternalReparse })
  Expect 'no half-written backup folder is left behind after that refusal' (-not (Test-Path "$backups\refused"))
  Remove-Link "$root\junction"
  cmd /c "mklink /J `"$root\toolslink`" `"$root\tools`"" | Out-Null           # link that stays inside the tree
  Expect 'an internal link is refused unless explicitly allowed' (Throws { New-AclBackup $root "$backups\refused2" $roots })
  $m = New-AclBackup $root "$backups\original" $roots -AllowInternalReparse
  Expect 'manifest lists objects, owner rows, reparse points and SHA-256 hashes' ($m.objects -ge 8 -and $m.reparsePoints -eq 1 -and $m.aclSha256.Length -eq 64 -and $m.ownerRows -eq @(Import-Csv "$backups\original\owners.csv").Count)
  Expect 'second backup into the same folder is refused' (Throws { New-AclBackup $root "$backups\original" $roots -AllowInternalReparse })
  $orig = Snapshot $root
  icacls.exe $root /inheritance:r | Out-Null; icacls.exe $root /grant "*S-1-5-32-545:(OI)(CI)M" "*S-1-1-0:(OI)(CI)R" /T /C | Out-Null
  icacls.exe "$root\source\backend\.env" /inheritance:r /grant "*${me}:F" | Out-Null
  New-Item -ItemType Directory "$root\newly-created" | Out-Null                # created after the backup (like releases\)
  $dry = Restore-AclBackup "$backups\original" $roots
  Expect 'restore without -Apply changes nothing' ((-not $dry.Applied) -and -not (Same $orig (Snapshot $root)))
  $res = Restore-AclBackup "$backups\original" $roots -Apply
  Expect 'restore -Apply returns every saved DACL to the original (verified inside the function)' ($res.Applied -and (Same $orig (Snapshot $root)))
  Expect 'owners equal the backup after restore' (@(Import-Csv "$backups\original\owners.csv" | Where-Object { $_.Reparse -ne 'True' -and (Get-OwnerSid $_.Path) -ne $_.OwnerSid }).Count -eq 0)

  Write-Host "`n-- 3. fail closed --"
  Expect 'path outside the allowed roots is rejected' (Throws { Assert-UnderRoots 'C:\Windows' $roots })
  Expect 'icacls on a path outside the roots is rejected before it runs' (Throws { Invoke-Icacls @('C:\Windows', '/grant', 'Everyone:R') $roots })
  Expect 'icacls failure (unknown principal) throws' (Throws { Invoke-Icacls @($root, '/grant', 'NoSuchPrincipal-xyz:R') $roots })
  Copy-Item "$backups\original" "$backups\tampered" -Recurse; Add-Content "$backups\tampered\acl.txt" 'junk' -Encoding Unicode
  Expect 'tampered acl.txt (hash mismatch) is refused' (Throws { Restore-AclBackup "$backups\tampered" $roots -Apply })
  Copy-Item "$backups\original" "$backups\incomplete" -Recurse; [IO.File]::Delete("$backups\incomplete\owners.csv")
  Expect 'incomplete backup set (missing owners.csv) is refused' (Throws { Test-AclBackup "$backups\incomplete" })
  Expect 'restore of a backup whose root is outside the allowed roots is refused' (Throws { Restore-AclBackup "$backups\original" @('D:\somewhere-else') -Apply })

  Write-Host "`n-- 4. original owners (icacls /save does not keep them) --"
  Copy-Item "$backups\original" "$backups\owners-changed" -Recurse
  $rows = @(Import-Csv "$backups\owners-changed\owners.csv"); ($rows | Where-Object { $_.Reparse -ne 'True' } | Select-Object -Skip 1 -First 1).OwnerSid = 'S-1-5-21-1-2-3-9999'
  $rows | Export-Csv "$backups\owners-changed\owners.csv" -NoTypeInformation -Encoding UTF8
  $mj = Get-Content "$backups\owners-changed\manifest.json" -Raw | ConvertFrom-Json; $mj.ownersSha256 = (Get-FileHash "$backups\owners-changed\owners.csv" -Algorithm SHA256).Hash
  $mj | ConvertTo-Json | Set-Content "$backups\owners-changed\manifest.json" -Encoding UTF8
  $dry2 = Restore-AclBackup "$backups\owners-changed" $roots
  Expect 'an original owner that differs from the current owner is detected and planned (dry run)' ($dry2.OwnerDiffs -eq 1)
  Expect 'owner restore that cannot be performed fails closed (no silent success)' (Throws { Restore-AclBackup "$backups\owners-changed" $roots -Apply })
  Write-Host 'SKIP  owner WRITE success path (icacls /setowner to another principal) needs Administrator; only its fail-closed behaviour is tested here.' -ForegroundColor Yellow; $skipped++
  @([pscustomobject]@{ Path = 'a'; OwnerSid = 'S-1-5-32-545' }, [pscustomobject]@{ Path = 'b'; OwnerSid = 'S-1-5-32-544' }, [pscustomobject]@{ Path = 'c'; OwnerSid = 'S-1-1-0' }) | Export-Csv "$backups\fake-owners.csv" -NoTypeInformation
  Expect 'risky-owner detection finds Users/Everyone-owned objects, not Administrators' ((Get-RiskyOwnerRows "$backups\fake-owners.csv" @('S-1-5-32-545', 'S-1-1-0', 'S-1-5-11')).Count -eq 2)
}
finally {
  foreach ($j in 'junction', 'toolslink') { Remove-Link "$root\$j" }
  if (Test-Path $base) { icacls.exe $base /reset /T /C 2>&1 | Out-Null; [IO.Directory]::Delete($base, $true) }
}
Write-Host ("`nOffline ACL rollback test: {0}; skipped (need Administrator): {1}" -f $(if ($fail) { "$fail FAILED" } else { 'all executed checks passed' }), $skipped)
exit $(if ($fail) { 1 } else { 0 })
