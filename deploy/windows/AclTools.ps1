<#
.SYNOPSIS
  Shared helpers for Setup-Server.ps1, Restore-TalimiAcl.ps1 and Test-AclRollback.ps1 (dot-sourced; defines functions only).

.DESCRIPTION
  Facts verified on disposable folders (Test-AclRollback.ps1):
   * `icacls <dir> /T` FOLLOWS junctions and changes ACLs of the TARGET, also outside the tree (/L does not prevent it).
     `icacls` WITHOUT /T relies on OS inheritance propagation, which does NOT follow a junction.
     GetAccessControl() on a link path reads the TARGET's ACL, so link objects themselves are never read or written here.
   * `icacls /save` stores names relative to the PARENT folder and no owners; a non-elevated `icacls /restore` exits 1300.
  Therefore nothing in this file (or in Setup-Server.ps1) runs a recursive icacls. Recursive work is done by walking the tree
  with Get-TreeObjects, which lists a link but never descends into it, and by reading/writing each object's security in-process.
  Links are governed by an exact allow-list (link path -> expected target); any other reparse point stops the script.
  Every helper fails closed (throws) on any error, missing file, count mismatch, hash mismatch or unexpected link.
#>

function Assert-UnderRoots([string]$Path, [string[]]$Roots) {
  $full = [IO.Path]::GetFullPath($Path).TrimEnd([char]92)
  foreach ($r in $Roots) { $rr = [IO.Path]::GetFullPath($r).TrimEnd([char]92); if ($full -ieq $rr -or $full.StartsWith($rr + [char]92, [StringComparison]::OrdinalIgnoreCase)) { return } }
  throw "Guard: refusing path outside the allowed roots: $Path"
}

# Runs icacls.exe for NON-recursive work. Refuses /T (it follows links), checks the exit code and 'Failed processing N files'.
function Invoke-Icacls([string[]]$IcaclsArgs, [string[]]$Roots) {
  foreach ($t in $IcaclsArgs) { if ($t -match '^[A-Za-z]:\\') { Assert-UnderRoots $t $Roots } }
  if ($IcaclsArgs -contains '/T' -or $IcaclsArgs -contains '/t') { throw 'Guard: recursive icacls (/T) follows junctions and is not allowed here; use the link-safe helpers.' }
  $out = (& icacls.exe @IcaclsArgs 2>&1 | Out-String)
  if ($LASTEXITCODE -ne 0) { throw "icacls $($IcaclsArgs -join ' ') failed (exit $LASTEXITCODE): $out" }
  if ($out -match 'Failed processing (\d+) files' -and [int]$Matches[1] -gt 0) { throw "icacls $($IcaclsArgs -join ' ') failed on $($Matches[1]) object(s): $out" }
  $out
}

function Get-SidString([string]$Account) { (New-Object Security.Principal.NTAccount($Account)).Translate([Security.Principal.SecurityIdentifier]).Value }
function Test-IsLink([string]$Path) { [bool]([IO.File]::GetAttributes($Path) -band [IO.FileAttributes]::ReparsePoint) }

# One in-process read of owner + DACL (SDDL). Never call this on a link object (it would read the target).
function Read-ObjectSecurity([string]$Path) {
  $item = Get-Item -LiteralPath $Path -Force -ErrorAction Stop
  if ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw "Refusing to read security through a link: $Path" }
  $sec = $item.GetAccessControl([Security.AccessControl.AccessControlSections]'Access,Owner')
  [pscustomobject]@{ OwnerSid = $sec.GetOwner([Security.Principal.SecurityIdentifier]).Value; Sddl = $sec.GetSecurityDescriptorSddlForm([Security.AccessControl.AccessControlSections]::Access); Item = $item }
}
function Get-OwnerSid([string]$Path) { (Read-ObjectSecurity $Path).OwnerSid }

# Objects of a tree: the root and everything below. A reparse point (junction/symlink) is LISTED but never entered.
function Get-TreeObjects([string]$Root) {
  $result = New-Object System.Collections.Generic.List[string]
  $result.Add([IO.Path]::GetFullPath($Root).TrimEnd([char]92))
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

# True when no component between $Root and $Path (inclusive of $Path itself) is a reparse point.
function Test-LinkFreePath([string]$Path, [string]$Root, [hashtable]$Cache = @{}) {
  $rootFull = [IO.Path]::GetFullPath($Root).TrimEnd([char]92)
  $cur = [IO.Path]::GetFullPath($Path).TrimEnd([char]92)
  while ($cur.Length -ge $rootFull.Length) {
    if ($Cache.ContainsKey($cur)) { if (-not $Cache[$cur]) { return $false } }
    else { $ok = -not ((Test-Path -LiteralPath $cur) -and (Test-IsLink $cur)); $Cache[$cur] = $ok; if (-not $ok) { return $false } }
    if ($cur -ieq $rootFull) { break }
    $cur = Split-Path $cur -Parent
  }
  $true
}

# Link policy. $AllowedLinks maps an exact link path to its exact expected target (both inside the tree). Any other reparse point,
# a missing/relocated target, or a target that is itself reached through a link stops the script.
function Test-TreeLinks([string]$Root, [hashtable]$AllowedLinks = @{}, [string[]]$Objects = $null) {
  $rootFull = [IO.Path]::GetFullPath($Root).TrimEnd([char]92)
  if (-not $Objects) { $Objects = @(Get-TreeObjects $Root) }
  $allowed = @{}; foreach ($k in $AllowedLinks.Keys) { $allowed[[IO.Path]::GetFullPath($k).TrimEnd([char]92).ToLowerInvariant()] = [IO.Path]::GetFullPath($AllowedLinks[$k]).TrimEnd([char]92) }
  $found = @()
  foreach ($l in $Objects) {
    if (-not (Test-IsLink $l)) { continue }
    $key = $l.TrimEnd([char]92).ToLowerInvariant()
    $t = @((Get-Item -LiteralPath $l -Force).Target)[0]
    if (-not $allowed.ContainsKey($key)) { throw "Unexpected reparse point (not on the allow-list): $l -> $t. Recursive operations would follow it; refusing." }
    if (-not $t) { throw "Link $l has no readable target; refusing." }
    $full = if ([IO.Path]::IsPathRooted($t)) { [IO.Path]::GetFullPath($t) } else { [IO.Path]::GetFullPath((Join-Path (Split-Path $l -Parent) $t)) }
    $full = $full.TrimEnd([char]92)
    if ($full -ine $allowed[$key]) { throw "Link $l points to '$full' but the allow-list expects '$($allowed[$key])'; refusing." }
    if (-not ($full.StartsWith($rootFull + [char]92, [StringComparison]::OrdinalIgnoreCase))) { throw "Link $l target is outside the tree: $full; refusing." }
    if (-not (Test-Path -LiteralPath $full -PathType Container)) { throw "Link $l target does not exist: $full; refusing." }
    if (-not (Test-LinkFreePath $full $Root)) { throw "Link $l target is itself reached through a link: $full; refusing." }
    $found += [pscustomobject]@{ Link = $l; Target = $full }
  }
  $found
}

# Removes EXPLICIT Allow entries of the given SIDs from every object of the tree (replaces `icacls /remove:g <sid> /T`, which follows links).
function Remove-LinkSafeGrants([string]$Root, [string[]]$Sids, [string[]]$Roots, [hashtable]$AllowedLinks = @{}) {
  Assert-UnderRoots $Root $Roots
  $objs = @(Get-TreeObjects $Root); [void](Test-TreeLinks $Root $AllowedLinks $objs)
  $changed = 0
  foreach ($p in $objs) {
    if (Test-IsLink $p) { continue }
    $item = Get-Item -LiteralPath $p -Force -ErrorAction Stop
    $sec = $item.GetAccessControl([Security.AccessControl.AccessControlSections]::Access)
    $hit = $false
    foreach ($rule in @($sec.GetAccessRules($true, $false, [Security.Principal.SecurityIdentifier]))) {
      if ($Sids -contains $rule.IdentityReference.Value -and $rule.AccessControlType -eq 'Allow') { [void]$sec.RemoveAccessRuleSpecific($rule); $hit = $true }
    }
    if ($hit) { $item.SetAccessControl($sec); $changed++ }
  }
  foreach ($p in $objs) {                                                  # verify: nothing explicit is left
    if (Test-IsLink $p) { continue }
    $sec = (Get-Item -LiteralPath $p -Force).GetAccessControl([Security.AccessControl.AccessControlSections]::Access)
    foreach ($rule in @($sec.GetAccessRules($true, $false, [Security.Principal.SecurityIdentifier]))) { if ($Sids -contains $rule.IdentityReference.Value -and $rule.AccessControlType -eq 'Allow') { throw "Verification failed: $p still has an explicit entry for $($rule.IdentityReference.Value)" } }
  }
  $changed
}

# Grants $Rights ('Modify' etc.) to $Sid on every object of the tree that does not already have them (replaces `icacls <dir> /grant ... /T`).
function Add-LinkSafeGrant([string]$Root, [string]$Sid, [Security.AccessControl.FileSystemRights]$Rights, [string[]]$Roots, [hashtable]$AllowedLinks = @{}) {
  Assert-UnderRoots $Root $Roots
  $objs = @(Get-TreeObjects $Root); [void](Test-TreeLinks $Root $AllowedLinks $objs)
  $sidObj = New-Object Security.Principal.SecurityIdentifier($Sid); $mask = [long][uint32][int]$Rights; $changed = 0
  foreach ($p in $objs) {
    if (Test-IsLink $p) { continue }
    $item = Get-Item -LiteralPath $p -Force -ErrorAction Stop
    $sec = $item.GetAccessControl([Security.AccessControl.AccessControlSections]::Access)
    $have = [long]0
    foreach ($rule in @($sec.GetAccessRules($true, $true, [Security.Principal.SecurityIdentifier]))) { if ($rule.IdentityReference.Value -eq $Sid -and $rule.AccessControlType -eq 'Allow') { $have = $have -bor [long][uint32][int]$rule.FileSystemRights } }
    if (($have -band $mask) -eq $mask) { continue }
    $flags = if ($item.PSIsContainer) { 'ContainerInherit,ObjectInherit' } else { 'None' }
    $sec.AddAccessRule((New-Object Security.AccessControl.FileSystemAccessRule($sidObj, $Rights, $flags, 'None', 'Allow')))
    $item.SetAccessControl($sec); $changed++
  }
  $changed
}

# Creates a complete, verified backup set: acl.txt (name relative to the PARENT, then SDDL; links omitted), owners.csv, manifest.json.
function New-AclBackup([string]$Root, [string]$Dir, [string[]]$Roots, [hashtable]$AllowedLinks = @{}) {
  Assert-UnderRoots $Root $Roots; Assert-UnderRoots $Dir $Roots
  if (-not (Test-Path -LiteralPath $Root)) { throw "Backup root does not exist: $Root" }
  if (Test-Path -LiteralPath $Dir) { throw "Backup directory already exists (refusing to overwrite): $Dir" }
  $rootFull = [IO.Path]::GetFullPath($Root).TrimEnd([char]92); $parent = Split-Path $rootFull -Parent
  $objects = @(Get-TreeObjects $Root)                         # throws on unreadable folders: fail closed
  $links = @(Test-TreeLinks $Root $AllowedLinks $objects)     # throws on any link that is not allow-listed
  New-Item -ItemType Directory -Path $Dir -ErrorAction Stop | Out-Null
  $acl = Join-Path $Dir 'acl.txt'; $own = Join-Path $Dir 'owners.csv'
  $lines = New-Object System.Collections.Generic.List[string]; $rows = New-Object System.Collections.Generic.List[object]; $n = 0
  foreach ($p in $objects) {
    if (Test-IsLink $p) { $rows.Add([pscustomobject]@{ Path = $p; OwnerSid = 'reparse'; Reparse = $true }); continue }
    $s = Read-ObjectSecurity $p
    $lines.Add($p.Substring($parent.Length + 1)); $lines.Add($s.Sddl); $lines.Add('')
    $rows.Add([pscustomobject]@{ Path = $p; OwnerSid = $s.OwnerSid; Reparse = $false }); $n++
  }
  if ($n -ne $objects.Count - $links.Count) { throw 'Object count mismatch while writing the backup. Not continuing (fail closed).' }
  [IO.File]::WriteAllLines($acl, $lines, [Text.Encoding]::Unicode)
  $rows | Export-Csv -LiteralPath $own -NoTypeInformation -Encoding UTF8
  $manifest = [ordered]@{ root = $rootFull; created = (Get-Date -Format s); host = $env:COMPUTERNAME; by = $env:USERNAME; objects = $n; ownerRows = $rows.Count; reparsePoints = $links.Count
    links = @($links | ForEach-Object { "$($_.Link) -> $($_.Target)" })
    aclSha256 = (Get-FileHash -LiteralPath $acl -Algorithm SHA256).Hash; ownersSha256 = (Get-FileHash -LiteralPath $own -Algorithm SHA256).Hash
    restore = 'Restore-TalimiAcl.ps1 -BackupDir <this folder> -Apply  (links are never read or written; icacls <PARENT of root> /restore acl.txt is an unproven Administrator-only alternative)' }
  $manifest | ConvertTo-Json | Set-Content -LiteralPath (Join-Path $Dir 'manifest.json') -Encoding UTF8
  Test-AclBackup $Dir | Out-Null
  $manifest
}

# Parses an acl.txt into an ordered list of (Name, Sddl); parents always come before their children.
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
  $items = Read-AclSave (Join-Path $Dir 'acl.txt')
  if ($items.Count -ne [int]$m.objects) { throw "acl.txt has $($items.Count) objects, manifest says $($m.objects)" }
  $bad = @($items | Where-Object { $_.Name -ne $leaf -and -not $_.Name.StartsWith($leaf + '\', [StringComparison]::OrdinalIgnoreCase) })
  if ($bad.Count) { throw "acl.txt names objects outside '$leaf' (first: $($bad[0].Name)); restore refused" }
  if (@(Import-Csv -LiteralPath (Join-Path $Dir 'owners.csv')).Count -ne [int]$m.ownerRows) { throw 'owners.csv row count differs from manifest' }
  $m
}

# Objects whose owner is one of the given risky SIDs (an owner can rewrite an ACL).
function Get-RiskyOwnerRows([string]$OwnersCsv, [string[]]$RiskySids) { @(Import-Csv -LiteralPath $OwnersCsv | Where-Object { $_.Reparse -ne 'True' -and $RiskySids -contains $_.OwnerSid }) }

# Restores DACLs and owners from a backup set, then VERIFIES the result against the backup. Without -Apply only reports.
# Links (and anything below a link) are never written: every path is re-checked live for reparse points before it is touched.
function Restore-AclBackup([string]$Dir, [string[]]$Roots, [switch]$Apply) {
  $m = Test-AclBackup $Dir
  $root = [string]$m.root; Assert-UnderRoots $root $Roots
  $parent = Split-Path $root -Parent
  $items = Read-AclSave (Join-Path $Dir 'acl.txt')
  $rows = @(Import-Csv -LiteralPath (Join-Path $Dir 'owners.csv') | Where-Object { $_.Reparse -ne 'True' })
  $cache = @{}; $missing = 0; $linked = 0; $ownerDiffs = New-Object System.Collections.Generic.List[object]
  foreach ($r in $rows) {
    if (-not (Test-Path -LiteralPath $r.Path)) { $missing++; continue }
    if (-not (Test-LinkFreePath $r.Path $root $cache)) { $linked++; continue }
    $cur = Get-OwnerSid $r.Path; if ($cur -ne $r.OwnerSid) { $ownerDiffs.Add([pscustomobject]@{ Path = $r.Path; Current = $cur; Original = $r.OwnerSid }) }
  }
  Write-Host ("Restore plan: {0} object ACL(s) from {1}\acl.txt (names relative to '{2}'); {3} owner(s) differ from the original; {4} object(s) no longer exist (skipped); {5} object(s) now behind a link (skipped, never written)" -f $items.Count, $Dir, $parent, $ownerDiffs.Count, $missing, $linked)
  $ownerDiffs | Select-Object -First 10 | ForEach-Object { Write-Host ("   owner {0}: {1} -> {2}" -f $_.Path, $_.Current, $_.Original) }
  if (-not $Apply) { return [pscustomobject]@{ Applied = $false; OwnerDiffs = $ownerDiffs.Count; Missing = $missing; Linked = $linked } }
  foreach ($i in $items) {                                    # parents first
    $p = Join-Path $parent $i.Name; Assert-UnderRoots $p $Roots
    if (-not (Test-Path -LiteralPath $p)) { continue }
    if (-not (Test-LinkFreePath $p $root $cache)) { continue }
    $item = Get-Item -LiteralPath $p -Force -ErrorAction Stop
    if ($item.PSIsContainer) { $sec = New-Object Security.AccessControl.DirectorySecurity } else { $sec = New-Object Security.AccessControl.FileSecurity }
    $sec.SetSecurityDescriptorSddlForm($i.Sddl, [Security.AccessControl.AccessControlSections]::Access)    # DACL section only (Set-Acl would need SeSecurityPrivilege)
    $item.SetAccessControl($sec)
  }
  foreach ($d in $ownerDiffs) { Invoke-Icacls @($d.Path, '/setowner', ('*' + $d.Original)) $Roots | Out-Null }
  foreach ($i in $items) {                                    # verification: every restorable DACL and owner must equal the backup
    $p = Join-Path $parent $i.Name
    if (-not (Test-Path -LiteralPath $p) -or -not (Test-LinkFreePath $p $root $cache)) { continue }
    if ((Read-ObjectSecurity $p).Sddl -ne $i.Sddl) { throw "Verification failed: DACL of $p differs from the backup" }
  }
  foreach ($r in $rows) { if ((Test-Path -LiteralPath $r.Path) -and (Test-LinkFreePath $r.Path $root $cache) -and (Get-OwnerSid $r.Path) -ne $r.OwnerSid) { throw "Verification failed: owner of $($r.Path) differs from the backup" } }
  Write-Host 'Restore verified: DACLs and owners equal the backup.' -ForegroundColor Green
  [pscustomobject]@{ Applied = $true; OwnerDiffs = $ownerDiffs.Count; Missing = $missing; Linked = $linked }
}
