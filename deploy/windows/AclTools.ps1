<#
.SYNOPSIS
  Shared helpers for Setup-Server.ps1, Restore-TalimiAcl.ps1 and Test-AclRollback.ps1 (dot-sourced; defines functions only).

.DESCRIPTION
  Facts verified with a disposable test folder (see Test-AclRollback.ps1):
   * `icacls <dir> /save f /T` stores every name RELATIVE TO THE PARENT of <dir> (first line is just "<dir leaf>").
     So the restore MUST target the PARENT:  icacls <parent> /restore f      (NOT  icacls <dir> /restore f).
   * The save file holds DACLs only. It does NOT hold owners (no O: section). Owners are saved separately (owners.csv).
   * icacls exits 0 even when it fails on some files with /C; the "Failed processing N files" line must be parsed.
  Every helper fails closed (throws) on any error, missing file, count mismatch or hash mismatch.
#>

function Assert-UnderRoots([string]$Path, [string[]]$Roots) {
  $full = [IO.Path]::GetFullPath($Path).TrimEnd('\')
  foreach ($r in $Roots) { $rr = [IO.Path]::GetFullPath($r).TrimEnd('\'); if ($full -ieq $rr -or $full.StartsWith($rr + '\', [StringComparison]::OrdinalIgnoreCase)) { return } }
  throw "Guard: refusing path outside the allowed roots: $Path"
}

# Runs icacls.exe, fails closed on exit code or on 'Failed processing N files' with N > 0. Returns the output text.
function Invoke-Icacls([string[]]$IcaclsArgs, [string[]]$Roots) {
  foreach ($t in $IcaclsArgs) { if ($t -match '^[A-Za-z]:\\') { Assert-UnderRoots $t $Roots } }
  $out = (& icacls.exe @IcaclsArgs 2>&1 | Out-String)
  if ($LASTEXITCODE -ne 0) { throw "icacls $($IcaclsArgs -join ' ') failed (exit $LASTEXITCODE): $out" }
  if ($out -match 'Failed processing (\d+) files' -and [int]$Matches[1] -gt 0) { throw "icacls $($IcaclsArgs -join ' ') failed on $($Matches[1]) object(s): $out" }
  $out
}

function Get-SidString([string]$Account) { (New-Object Security.Principal.NTAccount($Account)).Translate([Security.Principal.SecurityIdentifier]).Value }
function Get-OwnerSid([string]$Path) {
  $o = (Get-Acl -LiteralPath $Path -ErrorAction Stop).Owner
  if (-not $o) { throw "No owner readable for $Path" }
  try { (New-Object Security.Principal.NTAccount($o)).Translate([Security.Principal.SecurityIdentifier]).Value } catch { if ($o -match '^S-1-') { $o } else { throw "Cannot resolve owner '$o' of $Path" } }
}

# Objects icacls /T processes: the root and everything below; reparse points (junctions/symlinks) are listed but not entered.
function Get-TreeObjects([string]$Root) {
  $result = New-Object System.Collections.Generic.List[string]
  $result.Add([IO.Path]::GetFullPath($Root).TrimEnd('\'))
  $stack = New-Object System.Collections.Generic.Stack[string]; $stack.Push($result[0])
  while ($stack.Count) {
    $dir = $stack.Pop()
    $di = New-Object IO.DirectoryInfo($dir)
    foreach ($e in $di.EnumerateFileSystemInfos()) {          # throws on access errors: fail closed
      $result.Add($e.FullName)
      if (($e.Attributes -band [IO.FileAttributes]::Directory) -and -not ($e.Attributes -band [IO.FileAttributes]::ReparsePoint)) { $stack.Push($e.FullName) }
    }
  }
  $result
}

# Creates a complete, verified backup set: acl.txt (DACLs), owners.csv (path,ownerSid), manifest.json (counts + SHA-256).
function New-AclBackup([string]$Root, [string]$Dir, [string[]]$Roots, [switch]$AllowInternalReparse) {
  Assert-UnderRoots $Root $Roots; Assert-UnderRoots $Dir $Roots
  if (-not (Test-Path -LiteralPath $Root)) { throw "Backup root does not exist: $Root" }
  if (Test-Path -LiteralPath $Dir) { throw "Backup directory already exists (refusing to overwrite): $Dir" }
  $rootFull = [IO.Path]::GetFullPath($Root).TrimEnd([char]92)
  $objects = @(Get-TreeObjects $Root)                         # throws on unreadable folders: fail closed
  # icacls /T FOLLOWS junctions/symlinks (observed in Test-AclRollback.ps1), so a link leaving the tree would let Setup change ACLs elsewhere.
  $links = @($objects | Where-Object { [IO.File]::GetAttributes($_) -band [IO.FileAttributes]::ReparsePoint })
  foreach ($l in $links) {
    $t = @((Get-Item -LiteralPath $l -Force).Target)[0]
    $full = if ($t) { [IO.Path]::GetFullPath($t).TrimEnd([char]92) } else { $null }
    $inside = $AllowInternalReparse -and $full -and ($full -ieq $rootFull -or $full.StartsWith($rootFull + [char]92, [StringComparison]::OrdinalIgnoreCase))
    if (-not $inside) { throw "Reparse point inside the tree: $l -> $t. icacls /T would follow it. Resolve it first (links that stay inside the tree need -AllowInternalReparse); refusing." }
  }
  New-Item -ItemType Directory -Path $Dir -ErrorAction Stop | Out-Null
  $acl = Join-Path $Dir 'acl.txt'; $own = Join-Path $Dir 'owners.csv'
  $out = Invoke-Icacls @($Root, '/save', $acl, '/T', '/C') $Roots
  if ($out -notmatch 'Successfully processed (\d+) files') { throw "Could not parse icacls save result: $out" }
  $processed = [int]$Matches[1]
  if (-not (Test-Path -LiteralPath $acl) -or (Get-Item -LiteralPath $acl).Length -lt 10) { throw 'ACL backup file missing or empty' }
  $rows = New-Object System.Collections.Generic.List[object]
  foreach ($p in $objects) { $rp = [bool]([IO.File]::GetAttributes($p) -band [IO.FileAttributes]::ReparsePoint); $rows.Add([pscustomobject]@{ Path = $p; OwnerSid = $(if ($rp) { 'reparse' } else { Get-OwnerSid $p }); Reparse = $rp }) }
  if (($links.Count -eq 0 -and $rows.Count -ne $processed) -or $rows.Count -gt $processed) { throw "Object count mismatch: icacls processed $processed, owner scan found $($rows.Count). Not continuing (fail closed)." }
  $rows | Export-Csv -LiteralPath $own -NoTypeInformation -Encoding UTF8
  $manifest = [ordered]@{ root = $rootFull; created = (Get-Date -Format s); host = $env:COMPUTERNAME; by = $env:USERNAME; objects = $processed; ownerRows = $rows.Count; reparsePoints = $links.Count
    aclSha256 = (Get-FileHash -LiteralPath $acl -Algorithm SHA256).Hash; ownersSha256 = (Get-FileHash -LiteralPath $own -Algorithm SHA256).Hash
    restore = 'Restore-TalimiAcl.ps1 -BackupDir <this folder> -Apply   (native alternative: icacls <PARENT of root> /restore acl.txt, Administrator; owners come from owners.csv)' }
  $manifest | ConvertTo-Json | Set-Content -LiteralPath (Join-Path $Dir 'manifest.json') -Encoding UTF8
  Test-AclBackup $Dir | Out-Null
  $manifest
}

# Parses an icacls /save file into an ordered list of (Name, Sddl); parents always come before their children.
function Read-AclSave([string]$File) {
  $list = New-Object System.Collections.Generic.List[object]; $name = $null
  foreach ($l in (Get-Content -LiteralPath $File -Encoding Unicode)) { if (-not $l) { continue }; if ($l -match '^(D|S|O|G):') { if ($name) { $list.Add([pscustomobject]@{ Name = $name; Sddl = $l }) } } else { $name = $l } }
  ,$list
}
function ConvertFrom-AclSave([string]$File) { $d = @{}; foreach ($i in (Read-AclSave $File)) { $d[$i.Name] = $i.Sddl }; $d }

# Verifies a backup set. Returns the manifest; throws on any inconsistency.
function Test-AclBackup([string]$Dir) {
  foreach ($f in 'acl.txt', 'owners.csv', 'manifest.json') { if (-not (Test-Path -LiteralPath (Join-Path $Dir $f))) { throw "Backup incomplete: $f missing in $Dir" } }
  $m = Get-Content -LiteralPath (Join-Path $Dir 'manifest.json') -Raw | ConvertFrom-Json
  if ((Get-FileHash -LiteralPath (Join-Path $Dir 'acl.txt') -Algorithm SHA256).Hash -ne $m.aclSha256) { throw 'acl.txt hash differs from manifest (modified or corrupt)' }
  if ((Get-FileHash -LiteralPath (Join-Path $Dir 'owners.csv') -Algorithm SHA256).Hash -ne $m.ownersSha256) { throw 'owners.csv hash differs from manifest (modified or corrupt)' }
  $leaf = Split-Path $m.root -Leaf
  $names = @(Get-Content -LiteralPath (Join-Path $Dir 'acl.txt') -Encoding Unicode | Where-Object { $_ -and $_ -notmatch '^(D|S|O|G):' -and $_ -notmatch '^\s*$' })
  if ($names.Count -ne [int]$m.objects) { throw "acl.txt has $($names.Count) objects, manifest says $($m.objects)" }
  $bad = @($names | Where-Object { $_ -ne $leaf -and -not $_.StartsWith($leaf + '\', [StringComparison]::OrdinalIgnoreCase) })
  if ($bad.Count) { throw "acl.txt names objects outside '$leaf' (first: $($bad[0])); restore refused" }
  if (@(Import-Csv -LiteralPath (Join-Path $Dir 'owners.csv')).Count -ne [int]$m.ownerRows) { throw 'owners.csv row count differs from manifest' }
  $m
}

# Objects whose owner is one of the given risky SIDs (an owner can rewrite an ACL).
function Get-RiskyOwnerRows([string]$OwnersCsv, [string[]]$RiskySids) { @(Import-Csv -LiteralPath $OwnersCsv | Where-Object { $RiskySids -contains $_.OwnerSid }) }

# Restores DACLs and owners from a backup set, then VERIFIES the result against the backup. Without -Apply only reports.
# DACL restore is done per object from the saved SDDL (same data icacls /restore uses) so it can be verified and tested without
# the privileges icacls /restore needs. The native alternative is:  icacls <PARENT of root> /restore <acl.txt>   (Administrator).
function Restore-AclBackup([string]$Dir, [string[]]$Roots, [switch]$Apply) {
  $m = Test-AclBackup $Dir
  $root = [string]$m.root; Assert-UnderRoots $root $Roots
  $parent = Split-Path $root -Parent
  $items = Read-AclSave (Join-Path $Dir 'acl.txt')
  $rows = @(Import-Csv -LiteralPath (Join-Path $Dir 'owners.csv') | Where-Object { $_.Reparse -ne 'True' })
  $missing = 0; $ownerDiffs = New-Object System.Collections.Generic.List[object]
  foreach ($r in $rows) { if (Test-Path -LiteralPath $r.Path) { $cur = Get-OwnerSid $r.Path; if ($cur -ne $r.OwnerSid) { $ownerDiffs.Add([pscustomobject]@{ Path = $r.Path; Current = $cur; Original = $r.OwnerSid }) } } else { $missing++ } }
  Write-Host ("Restore plan: {0} object ACL(s) from {1}\acl.txt (names relative to '{2}'); {3} owner(s) differ from the original; {4} object(s) no longer exist (skipped)" -f $items.Count, $Dir, $parent, $ownerDiffs.Count, $missing)
  $ownerDiffs | Select-Object -First 10 | ForEach-Object { Write-Host ("   owner {0}: {1} -> {2}" -f $_.Path, $_.Current, $_.Original) }
  if (-not $Apply) { return [pscustomobject]@{ Applied = $false; OwnerDiffs = $ownerDiffs.Count; Missing = $missing } }
  $reparse = @{}; Import-Csv -LiteralPath (Join-Path $Dir 'owners.csv') | Where-Object { $_.Reparse -eq 'True' } | ForEach-Object { $reparse[$_.Path] = 1 }
  foreach ($i in $items) {                                  # parents first
    $p = Join-Path $parent $i.Name; Assert-UnderRoots $p $Roots
    if (-not (Test-Path -LiteralPath $p) -or $reparse.ContainsKey($p)) { continue }
    # Write ONLY the DACL (Set-Acl would also try the audit/SACL section and needs SeSecurityPrivilege).
    $item = Get-Item -LiteralPath $p -Force -ErrorAction Stop
    if ($item.PSIsContainer) { $sec = New-Object Security.AccessControl.DirectorySecurity } else { $sec = New-Object Security.AccessControl.FileSecurity }
    $sec.SetSecurityDescriptorSddlForm($i.Sddl, [Security.AccessControl.AccessControlSections]::Access)
    $item.SetAccessControl($sec)
  }
  foreach ($d in $ownerDiffs) { Invoke-Icacls @($d.Path, '/setowner', ('*' + $d.Original)) $Roots | Out-Null }
  # verification: every saved DACL and every owner must equal the backup (objects created after the backup are ignored)
  $tmp = Join-Path $Dir ('verify-{0}.tmp' -f [guid]::NewGuid().ToString('N'))   # inside the backup folder (allowed root)
  try {
    Invoke-Icacls @($root, '/save', $tmp, '/T', '/C') $Roots | Out-Null
    $orig = ConvertFrom-AclSave (Join-Path $Dir 'acl.txt'); $now = ConvertFrom-AclSave $tmp
    $diff = @($orig.Keys | Where-Object { (Test-Path -LiteralPath (Join-Path $parent $_)) -and -not $reparse.ContainsKey((Join-Path $parent $_)) -and (-not $now.ContainsKey($_) -or $now[$_] -ne $orig[$_]) })
    if ($diff.Count) { throw "Verification failed: $($diff.Count) object(s) differ from the backup (first: $($diff[0]))" }
  } finally { if (Test-Path -LiteralPath $tmp) { [IO.File]::Delete($tmp) } }
  foreach ($r in $rows) { if ((Test-Path -LiteralPath $r.Path) -and (Get-OwnerSid $r.Path) -ne $r.OwnerSid) { throw "Verification failed: owner of $($r.Path) differs from the backup" } }
  Write-Host 'Restore verified: DACLs and owners equal the backup.' -ForegroundColor Green
  [pscustomobject]@{ Applied = $true; OwnerDiffs = $ownerDiffs.Count; Missing = $missing }
}
