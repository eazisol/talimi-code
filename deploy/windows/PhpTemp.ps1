<#
.SYNOPSIS
  Library (dot-sourced; defines functions only) for the Talimi-ONLY PHP temp folder: C:\Talimi-Staging\tmp.
  Used by Set-TalimiPhpTemp.ps1 (dry run / apply / rollback) and by Harden-TalimiPool.ps1 (fail-closed preflight).

.DESCRIPTION
  Why: with processModel.manualGroupMembership=true the Talimi worker loses BUILTIN\IIS_IUSRS. On the VPS that group is what lets the worker write
  C:\Windows\Temp, the folder PHP falls back to when upload_tmp_dir / sys_temp_dir are unset (uploads, tempnam(), tmpfile()). Hardening therefore
  stayed BLOCKED. The answer is NOT to open the shared C:\Windows\Temp (every site on the server uses it - CPA included). It is to give PHP its own
  folder:
    * C:\Talimi-Staging\tmp, inheritance removed, ACL = SYSTEM Full + Administrators Full + the Talimi pool identity Modify. Nobody else. The pool
      cannot change the ACL or the owner (Modify has neither WRITE_DAC nor WRITE_OWNER). Not under public\, so nothing in it is ever served by IIS.
    * php.ini: upload_tmp_dir and sys_temp_dir point there (the backup of php.ini is kept; rollback restores it byte for byte).
  Nothing here touches C:\Windows\Temp, IIS_IUSRS, CPA, applicationHost.config or the pool setting itself. The hardening preflight keeps treating
  C:\Windows\Temp as a REQUIRED path unless PHP is provably configured not to need it (Test-WindowsTempNotNeeded): the check is not weakened,
  its premise is satisfied.
#>
. (Join-Path $PSScriptRoot 'AclTools.ps1')        # Invoke-Icacls (non-recursive, guarded), Read-ObjectSecurity, Assert-UnderRoots, Test-IsLink
. (Join-Path $PSScriptRoot 'IisHardening.ps1')    # Get-PhpIniPaths, Get-TokenBits, Invoke-HealthRequest, Wait-Seconds, Assert-TalimiScope

$script:SidSystem = 'S-1-5-18'; $script:SidAdmins = 'S-1-5-32-544'
$script:BroadSidNames = @{ 'S-1-1-0' = 'Everyone'; 'S-1-5-32-545' = 'Users'; 'S-1-5-11' = 'Authenticated Users'; 'S-1-5-32-568' = 'IIS_IUSRS'; 'S-1-5-17' = 'IUSR'; 'S-1-5-7' = 'Anonymous'; 'S-1-5-4' = 'Interactive' }
$script:TempKeys = @('upload_tmp_dir', 'sys_temp_dir')
$script:PoolSidPattern = '^S-1-5-82(-\d+){4,5}$'

function Get-TalimiTempDir([string]$Root) { Join-Path $Root 'tmp' }

# ---------------- php.ini text ----------------
function Read-TextKeepingEncoding([string]$Path) {
  $b = [IO.File]::ReadAllBytes($Path)
  $bom = $b.Length -ge 3 -and $b[0] -eq 0xEF -and $b[1] -eq 0xBB -and $b[2] -eq 0xBF
  $enc = New-Object Text.UTF8Encoding($false)
  [pscustomobject]@{ Text = $enc.GetString($b, $(if ($bom) { 3 } else { 0 }), $b.Length - $(if ($bom) { 3 } else { 0 })); Bom = $bom }
}
function Write-TextKeepingEncoding([string]$Path, [string]$Text, [bool]$Bom) {
  $enc = New-Object Text.UTF8Encoding($false)
  $body = $enc.GetBytes($Text)
  $bytes = if ($Bom) { [byte[]](@(0xEF, 0xBB, 0xBF) + $body) } else { $body }
  [IO.File]::WriteAllBytes($Path, $bytes)
}
# Pure. Sets upload_tmp_dir and sys_temp_dir to $Dir. An ACTIVE line is rewritten in place; commented placeholders are left alone; a missing key is appended in a
# marked block. Every other line, the line endings and a trailing newline are preserved exactly.
function Set-PhpIniTemp([string]$Text, [string]$Dir) {
  if ($Dir -notmatch '^[A-Za-z]:\\[^"\r\n;]+$' -or $Dir.EndsWith('\')) { throw "Refusing: '$Dir' is not a plain absolute folder path." }
  $nl = if ($Text.Contains("`r`n")) { "`r`n" } else { "`n" }
  $trailing = $Text.EndsWith("`n")
  $lines = [System.Collections.Generic.List[string]]([regex]::Split($Text, '\r?\n'))
  if ($trailing -and $lines.Count -gt 0 -and $lines[$lines.Count - 1] -eq '') { $lines.RemoveAt($lines.Count - 1) }
  $changes = New-Object System.Collections.Generic.List[string]; $seen = @{}
  for ($i = 0; $i -lt $lines.Count; $i++) {
    $m = [regex]::Match($lines[$i], '^\s*(upload_tmp_dir|sys_temp_dir)\s*=', 'IgnoreCase')
    if (-not $m.Success) { continue }
    $key = $m.Groups[1].Value.ToLowerInvariant(); $want = "$key = `"$Dir`""
    if ($lines[$i] -ne $want) { $changes.Add("$key : '$($lines[$i].Trim())' -> '$want'"); $lines[$i] = $want }
    $seen[$key] = $true
  }
  $missing = @($script:TempKeys | Where-Object { -not $seen.ContainsKey($_) })
  if ($missing.Count) {
    if ($lines.Count -and $lines[$lines.Count - 1].Trim() -ne '') { $lines.Add('') }
    $lines.Add('; Talimi: PHP temp files live in a Talimi-only folder, never in C:\Windows\Temp (Set-TalimiPhpTemp.ps1)')
    foreach ($k in $missing) { $lines.Add("$k = `"$Dir`""); $changes.Add("$k : (not set) -> '$k = `"$Dir`"'") }
  }
  $out = ($lines -join $nl); if ($trailing -or $missing.Count) { $out += $nl }
  [pscustomobject]@{ Text = $out; Changes = $changes.ToArray(); Changed = ($changes.Count -gt 0) }
}
# Pure. Entries of an active open_basedir; when it is set, the temp folder must lie inside one of them or PHP cannot use it.
function Get-OpenBasedirProblems([string]$Text, [string]$Dir) {
  $m = [regex]::Matches($Text, '(?m)^\s*open_basedir\s*=\s*(.*?)\s*$') | Select-Object -Last 1
  if (-not $m) { return @() }
  $v = $m.Groups[1].Value; if ($v.StartsWith('"')) { $e = $v.IndexOf('"', 1); $v = $(if ($e -gt 0) { $v.Substring(1, $e - 1) } else { $v.Trim('"') }) } else { $v = $v.Trim() }
  if (-not $v) { return @() }
  foreach ($entry in ($v -split ';' | Where-Object { $_.Trim() })) { $e = $entry.Trim().TrimEnd('\'); if ($Dir -ieq $e -or $Dir.StartsWith($e + '\', [StringComparison]::OrdinalIgnoreCase)) { return @() } }
  @("php.ini open_basedir = $v does not include $Dir; PHP could not use the temp folder. Add the folder (do not add C:\Windows\Temp) before applying.")
}

# ---------------- php-cgi -i (what the FastCGI binary REALLY loads) ----------------
function ConvertFrom-PhpInfoText([string]$Text) {
  $ini = $null; $set = @{}
  foreach ($line in ($Text -split "\r?\n")) {
    $m = [regex]::Match($line, '^Loaded Configuration File\s*=>\s*(.*?)\s*$'); if ($m.Success) { $ini = $m.Groups[1].Value; continue }
    $m = [regex]::Match($line, '^(upload_tmp_dir|sys_temp_dir|open_basedir)\s*=>\s*(.*?)\s*=>\s*(.*?)\s*$'); if ($m.Success) { $set[$m.Groups[1].Value] = $m.Groups[2].Value }
  }
  [pscustomobject]@{ LoadedIni = $ini; Settings = $set }
}
# adapter (tests replace it): runs `php-cgi.exe -i` read-only and returns its text
function Get-PhpCgiInfoText([string]$PhpCgi) { Push-Location (Split-Path $PhpCgi -Parent); try { (& $PhpCgi -i 2>&1 | Out-String) } finally { Pop-Location } }
function Get-PhpEffectiveProblems($Info, [string]$ExpectedIni, [string]$ExpectedDir) {
  $p = New-Object System.Collections.Generic.List[string]
  if (-not $Info -or -not $Info.LoadedIni) { $p.Add('php-cgi.exe -i did not report a loaded php.ini (cannot prove which configuration PHP uses)'); return $p.ToArray() }
  if ($Info.LoadedIni -ine $ExpectedIni) { $p.Add("php-cgi.exe loads '$($Info.LoadedIni)', not '$ExpectedIni': editing that php.ini would have no effect") }
  foreach ($k in $script:TempKeys) { $v = $Info.Settings[$k]; if (-not $v -or $v -ieq 'no value' -or $v.TrimEnd('\') -ine $ExpectedDir.TrimEnd('\')) { $p.Add("php-cgi.exe reports $k = '$(if ($v) { $v } else { '(unset)' })', expected '$ExpectedDir'") } }
  $p.ToArray()
}

# ---------------- the temp folder's ACL ----------------
# Pure. $Aces = ACEs of the folder. Allowed: SYSTEM, Administrators, the pool; nothing inherited; the pool may read/write/delete but not change the ACL or the owner.
function Get-TempDirAclProblems($Aces, [string]$OwnerSid, [string]$PoolSid) {
  $p = New-Object System.Collections.Generic.List[string]
  foreach ($ace in @($Aces)) {
    if ($ace.AccessControlType -ne 'Allow') { continue }
    $sid = try { $ace.IdentityReference.Translate([Security.Principal.SecurityIdentifier]).Value } catch { [string]$ace.IdentityReference }
    if ($script:BroadSidNames.ContainsKey($sid)) { $p.Add("$($script:BroadSidNames[$sid]) has access to the temp folder (it must be Talimi-only)") }
    elseif ($sid -ne $script:SidSystem -and $sid -ne $script:SidAdmins -and $sid -ne $PoolSid) { $p.Add("unexpected principal $sid has access to the temp folder") }
    if ($ace.PSObject.Properties['IsInherited'] -and $ace.IsInherited) { $p.Add('the temp folder still inherits entries from its parent (inheritance must be disabled)') }
  }
  $bits = Get-TokenBits $Aces @($PoolSid)
  $needBits = [long](0x1 -bor 0x2 -bor 0x4 -bor 0x10000)             # list/read, create files, create folders, delete
  if (($bits -band $needBits) -ne $needBits) { $p.Add('the pool identity cannot read, create and delete files in the temp folder') }
  if (($bits -band 0x40000) -ne 0) { $p.Add('the pool identity can change the ACL of the temp folder (WRITE_DAC)') }
  if (($bits -band 0x80000) -ne 0) { $p.Add('the pool identity can take ownership of the temp folder (WRITE_OWNER)') }
  if ($OwnerSid -and ($OwnerSid -eq $PoolSid -or $script:BroadSidNames.ContainsKey($OwnerSid))) { $p.Add("the temp folder is owned by $OwnerSid (an owner can rewrite the ACL)") }
  @($p | Select-Object -Unique)
}
function Test-TalimiTempDir([string]$Root, [string]$PoolSid) {
  $dir = Get-TalimiTempDir $Root
  if (-not (Test-Path -LiteralPath $dir)) { return [pscustomobject]@{ Exists = $false; Problems = @("$dir does not exist") } }
  if (Test-IsLink $dir) { return [pscustomobject]@{ Exists = $true; Problems = @("$dir is a link (refused)") } }
  $acl = Get-Acl -LiteralPath $dir
  $owner = try { (New-Object Security.Principal.NTAccount($acl.Owner)).Translate([Security.Principal.SecurityIdentifier]).Value } catch { $null }
  [pscustomobject]@{ Exists = $true; Problems = @(Get-TempDirAclProblems @($acl.Access) $owner $PoolSid) }
}
# The ONLY ACL change: a NEW folder directly below $Root. No /T, SIDs not names. $WhatIfOnly returns the command line without running it.
function New-TalimiTempDir([string]$Root, [string]$PoolSid, [switch]$WhatIfOnly, [string]$SidPattern = $script:PoolSidPattern) {
  $dir = Get-TalimiTempDir $Root
  if ($PoolSid -notmatch $SidPattern) { throw "Refusing: '$PoolSid' is not an application-pool SID (S-1-5-82-...)." }
  if ((Split-Path $dir -Parent) -ne $Root -or (Split-Path $dir -Leaf) -ne 'tmp') { throw 'Refusing: the temp folder must be exactly <Root>\tmp.' }
  $args = @($dir, '/inheritance:r', '/grant:r', "*$($script:SidSystem):(OI)(CI)F", '/grant:r', "*$($script:SidAdmins):(OI)(CI)F", '/grant:r', "*${PoolSid}:(OI)(CI)M")
  if ($WhatIfOnly) { return @("New-Item -ItemType Directory $dir", "icacls $($args -join ' ')") }
  if (Test-Path -LiteralPath $dir) { throw "Refusing: $dir already exists." }
  New-Item -ItemType Directory -Path $dir | Out-Null
  try { Invoke-Icacls $args @($Root) | Out-Null } catch { Remove-Item -LiteralPath $dir -Force -ErrorAction SilentlyContinue; throw }
  $dir
}

# ---------------- hardening preflight: is C:\Windows\Temp still needed? ----------------
# Pure. Windows Temp is NOT needed only if BOTH temp keys point to a folder below $Root (never Windows Temp), that folder exists and the token AFTER the
# change can read and write it. $DirInfo: path -> @{ Exists; Aces }. Anything else keeps the dependency (fail closed).
function Test-WindowsTempNotNeeded($IniPaths, [string]$Root, [string]$WinTemp, [hashtable]$DirInfo, [string[]]$TokenAfter) {
  $why = New-Object System.Collections.Generic.List[string]
  $set = @{}; foreach ($i in @($IniPaths)) { $set[$i.Key] = $i.Path }
  foreach ($k in $script:TempKeys) {
    if (-not $set.ContainsKey($k)) { $why.Add("php.ini does not set $k (PHP would fall back to $WinTemp)"); continue }
    $v = ([string]$set[$k]).TrimEnd('\')
    if ($v -ieq $WinTemp.TrimEnd('\') -or $v.StartsWith($WinTemp.TrimEnd('\') + '\', [StringComparison]::OrdinalIgnoreCase)) { $why.Add("php.ini $k points into $WinTemp"); continue }
    if (-not $v.StartsWith($Root.TrimEnd('\') + '\', [StringComparison]::OrdinalIgnoreCase)) { $why.Add("php.ini $k = $v is outside $Root"); continue }
    $di = $DirInfo[$v]
    if (-not $di -or -not $di.Exists) { $why.Add("$k folder $v does not exist"); continue }
    $bits = Get-TokenBits $di.Aces $TokenAfter
    $need = [long](0x1 -bor 0x2 -bor 0x4)
    if (($bits -band $need) -ne $need) { $why.Add("the pool token (after the change) cannot read and write $v") }
  }
  [pscustomobject]@{ Ok = ($why.Count -eq 0); Reasons = $why.ToArray() }
}

# ---------------- plan / apply / rollback ----------------
# adapters (the tests replace them; Wait-Seconds and Invoke-HealthRequest come from IisHardening.ps1)
function Invoke-TalimiPoolRecycle {
  $task = '\Talimi\Recycle-Staging-Pool'                         # the same narrow SYSTEM task Deploy-Backend.ps1 uses; it recycles ONLY Talimi-Staging
  & schtasks.exe /Run /TN $task | Out-Null
  if ($LASTEXITCODE -ne 0) { throw "Could not start scheduled task $task (Setup-Server.ps1 not applied?)." }
  for ($i = 0; $i -lt 30; $i++) {
    Wait-Seconds 2
    $q = (& schtasks.exe /Query /TN $task /FO LIST /V | Out-String)
    if ($q -match 'Status:\s+Ready') { if ($q -match 'Last Result:\s+(\d+)' -and $Matches[1] -ne '0') { throw "Recycle task failed with result $($Matches[1])" }; return }
  }
  throw 'Recycle task did not finish in 60s.'
}
function Get-PoolManualGroupMembership([string]$Pool) { try { Invoke-TalimiAppCmd @('list', 'apppool', $Pool, '/text:processModel.manualGroupMembership') } catch { 'unknown' } }
function Test-PhpTempHealth([string]$ApiUrl, [int]$Retries = 8, [double]$DelaySec = 8) {
  $last = ''
  for ($i = 1; $i -le $Retries; $i++) {
    $u = Invoke-HealthRequest "$ApiUrl/up"; $p = Invoke-HealthRequest "$ApiUrl/api/v1/plans" 30
    $last = "/up=$($u.Status) /api/v1/plans=$($p.Status)"
    if ($u.Status -eq 200 -and $p.Status -eq 200) { return [pscustomobject]@{ Ok = $true; Detail = $last } }
    if ($i -lt $Retries) { Wait-Seconds $DelaySec }
  }
  [pscustomobject]@{ Ok = $false; Detail = $last }
}
function Get-PhpTempPaths([string]$Root, [string]$Admin) {
  [pscustomobject]@{ Dir = (Get-TalimiTempDir $Root); Ini = (Join-Path $Root 'php83\php.ini'); PhpCgi = (Join-Path $Root 'php83\php-cgi.exe'); RunsDir = (Join-Path $Admin 'php-temp') }
}
# Read-only preflight shared by the dry run and the apply. Problems = reasons to refuse (nothing is changed).
function Get-PhpTempPreflight([string]$Root, [string]$Admin, [string]$PoolSid, [string]$SidPattern = $script:PoolSidPattern, [bool]$CheckPhpCgi = $true) {
  $p = Get-PhpTempPaths $Root $Admin; $problems = New-Object System.Collections.Generic.List[string]
  $state = [ordered]@{ IniExists = $false; IniChanges = @(); DirExists = $false; DirOk = $false; Applied = $false }
  if ($PoolSid -notmatch $SidPattern) { $problems.Add("'$PoolSid' is not an application-pool SID") }
  if (-not (Test-Path -LiteralPath $Root)) { $problems.Add("$Root does not exist") }
  if (-not (Test-Path -LiteralPath $p.Ini -PathType Leaf)) { $problems.Add("$($p.Ini) does not exist") }
  else {
    $state.IniExists = $true
    $t = Read-TextKeepingEncoding $p.Ini
    $r = Set-PhpIniTemp $t.Text $p.Dir; $state.IniChanges = $r.Changes
    foreach ($x in (Get-OpenBasedirProblems $t.Text $p.Dir)) { $problems.Add($x) }
  }
  if (Test-Path -LiteralPath $p.Dir) {
    $state.DirExists = $true
    $tt = Test-TalimiTempDir $Root $PoolSid; $state.DirOk = ($tt.Problems.Count -eq 0)
    if (-not $state.DirOk) { foreach ($x in $tt.Problems) { $problems.Add("existing $($p.Dir): $x (it was not created by this tool; not touching it)") } }
  }
  if ($CheckPhpCgi) {
    if (-not (Test-Path -LiteralPath $p.PhpCgi)) { $problems.Add("$($p.PhpCgi) does not exist") }
    else { try { $info = ConvertFrom-PhpInfoText (Get-PhpCgiInfoText $p.PhpCgi); if (-not $info.LoadedIni -or $info.LoadedIni -ine $p.Ini) { $problems.Add("php-cgi.exe loads '$($info.LoadedIni)', not '$($p.Ini)'") } } catch { $problems.Add("cannot run php-cgi.exe -i to confirm which php.ini PHP loads: $($_.Exception.Message)") } }
  }
  $state.Applied = ($state.IniExists -and $state.IniChanges.Count -eq 0 -and $state.DirOk)
  [pscustomobject]@{ Problems = $problems.ToArray(); State = [pscustomobject]$state; Paths = $p }
}
function Save-PhpTempRun([string]$RunsDir, $Run) { New-Item -ItemType Directory -Force -Path (Join-Path $RunsDir "run-$($Run.id)") | Out-Null; $Run.updatedAt = (Get-Date -Format s); $Run | ConvertTo-Json -Depth 6 | Set-Content -LiteralPath (Join-Path $RunsDir "run-$($Run.id)\run.json") -Encoding ascii }
function Get-PhpTempRun([string]$RunsDir, [string]$RunId = '') {
  if (-not (Test-Path -LiteralPath $RunsDir)) { throw "No php-temp runs in $RunsDir" }
  $runs = @(Get-ChildItem -LiteralPath $RunsDir -Directory -Filter 'run-*' | Sort-Object Name | ForEach-Object { Get-Content -LiteralPath (Join-Path $_.FullName 'run.json') -Raw | ConvertFrom-Json })
  if ($RunId) { $r = $runs | Where-Object { $_.id -eq $RunId } | Select-Object -First 1 } else { $r = $runs | Where-Object { $_.status -in @('applied', 'applying', 'failed') } | Select-Object -Last 1 }
  if (-not $r) { throw 'No matching php-temp run to roll back.' }
  $r
}
function Get-FileSha256([string]$Path) { (Get-FileHash -LiteralPath $Path -Algorithm SHA256).Hash.ToLowerInvariant() }

# Restores php.ini from the run's backup (only if it still is what the run wrote), removes the folder only if the run created it and it is empty, recycles, checks health.
function Invoke-PhpTempRollback([string]$Root, [string]$Admin, $Run, [string]$ApiUrl, [switch]$SkipRecycle) {
  $p = Get-PhpTempPaths $Root $Admin; $notes = New-Object System.Collections.Generic.List[string]
  $bak = Join-Path $p.RunsDir "run-$($Run.id)\php.ini.before"
  if (-not (Test-Path -LiteralPath $bak)) { throw "Backup $bak is missing; refusing to guess." }
  if ((Get-FileSha256 $bak) -ne $Run.iniSha256Before) { throw "Backup $bak does not match the recorded hash; refusing." }
  if (Test-Path -LiteralPath $p.Ini) {
    $now = Get-FileSha256 $p.Ini
    if ($Run.iniSha256After -and $now -ne $Run.iniSha256After -and $now -ne $Run.iniSha256Before) { throw "php.ini changed after this run wrote it (hash differs); refusing to overwrite someone else's edit. Backup: $bak" }
  }
  Copy-Item -LiteralPath $bak -Destination $p.Ini -Force
  if ((Get-FileSha256 $p.Ini) -ne $Run.iniSha256Before) { throw 'php.ini was restored but does not match the backup hash.' }
  $notes.Add('php.ini restored byte for byte')
  if ($Run.createdTempDir -and (Test-Path -LiteralPath $p.Dir)) {
    # empty = provably empty: an enumeration error counts as NOT empty (keep the folder); the delete itself is non-recursive and throws on a non-empty folder
    $empty = $false
    try { $empty = -not (@([IO.Directory]::EnumerateFileSystemEntries($p.Dir)).Count) } catch { $empty = $false }
    $removed = $false
    if ($empty -and -not (Test-IsLink $p.Dir)) { try { [IO.Directory]::Delete($p.Dir, $false); $removed = $true } catch { } }
    if ($removed) { $notes.Add("$($p.Dir) removed (empty, created by this run)") }
    else { $notes.Add("$($p.Dir) kept (not empty or not removable); remove it by hand when no longer needed") }
  }
  $health = $null
  if (-not $SkipRecycle) { Invoke-TalimiPoolRecycle; $health = Test-PhpTempHealth $ApiUrl }
  [pscustomobject]@{ Ok = ((-not $health) -or $health.Ok); Notes = $notes.ToArray(); Health = $health }
}
# outcomes: success | refused (nothing changed) | rolled-back (failed, php.ini restored, site healthy) | critical (restore or health failed)
function Invoke-PhpTempApply([string]$Root, [string]$Admin, [string]$Pool, [string]$PoolSid, [string]$ApiUrl, [string]$SidPattern = $script:PoolSidPattern, [string]$RunId = (Get-Date -Format 'yyyyMMdd-HHmmss'), [bool]$CheckPhpCgi = $true) {
  Assert-TalimiScope $Pool 'Talimi-Staging'
  $pre = Get-PhpTempPreflight $Root $Admin $PoolSid $SidPattern $CheckPhpCgi
  if ($pre.Problems.Count) { return [pscustomobject]@{ Outcome = 'refused'; RunId = $RunId; Error = ($pre.Problems -join '; '); Notes = @() } }
  if ($pre.State.Applied) { return [pscustomobject]@{ Outcome = 'success'; RunId = $RunId; Error = ''; Notes = @('already configured: nothing to change, no recycle') } }
  $p = $pre.Paths; $runDir = Join-Path $p.RunsDir "run-$RunId"
  New-Item -ItemType Directory -Force -Path $runDir | Out-Null
  Copy-Item -LiteralPath $p.Ini -Destination (Join-Path $runDir 'php.ini.before') -Force
  $run = [pscustomobject]@{ id = $RunId; status = 'applying'; startedAt = (Get-Date -Format s); updatedAt = ''; iniSha256Before = (Get-FileSha256 $p.Ini); iniSha256After = ''; createdTempDir = $false; tempDir = $p.Dir; changes = $pre.State.IniChanges }
  Save-PhpTempRun $p.RunsDir $run
  $fail = $null
  try {
    if (-not $pre.State.DirExists) { [void](New-TalimiTempDir $Root $PoolSid -SidPattern $SidPattern); $run.createdTempDir = $true; Save-PhpTempRun $p.RunsDir $run }
    $tt = Test-TalimiTempDir $Root $PoolSid
    if ($tt.Problems.Count) { throw "temp folder ACL check failed: $($tt.Problems -join '; ')" }
    $t = Read-TextKeepingEncoding $p.Ini; $r = Set-PhpIniTemp $t.Text $p.Dir
    Write-TextKeepingEncoding $p.Ini $r.Text $t.Bom
    $run.iniSha256After = Get-FileSha256 $p.Ini; Save-PhpTempRun $p.RunsDir $run
    $pp = @(Get-PhpIniPaths $p.Ini)
    foreach ($k in $script:TempKeys) { $e = $pp | Where-Object { $_.Key -eq $k } | Select-Object -Last 1; if (-not $e -or $e.Path.TrimEnd('\') -ine $p.Dir) { throw "php.ini verification failed for $k" } }
    Invoke-TalimiPoolRecycle
    $h = Test-PhpTempHealth $ApiUrl
    if (-not $h.Ok) { throw "health check failed after the change ($($h.Detail))" }
    if ($CheckPhpCgi) { $eff = Get-PhpEffectiveProblems (ConvertFrom-PhpInfoText (Get-PhpCgiInfoText $p.PhpCgi)) $p.Ini $p.Dir; if ($eff.Count) { throw "php-cgi.exe does not report the new settings: $($eff -join '; ')" } }
  } catch { $fail = $_.Exception.Message }
  if (-not $fail) { $run.status = 'applied'; Save-PhpTempRun $p.RunsDir $run; return [pscustomobject]@{ Outcome = 'success'; RunId = $RunId; Error = ''; Notes = @("php.ini updated, $($p.Dir) ready, pool recycled, health OK") } }
  try {
    $rb = Invoke-PhpTempRollback $Root $Admin $run $ApiUrl
    $run.status = $(if ($rb.Ok) { 'rolled-back' } else { 'failed' }); Save-PhpTempRun $p.RunsDir $run
    if ($rb.Ok) { return [pscustomobject]@{ Outcome = 'rolled-back'; RunId = $RunId; Error = $fail; Notes = $rb.Notes } }
    return [pscustomobject]@{ Outcome = 'critical'; RunId = $RunId; Error = "$fail; AND after the restore the site is still unhealthy ($($rb.Health.Detail))"; Notes = $rb.Notes }
  } catch {
    $run.status = 'failed'; Save-PhpTempRun $p.RunsDir $run
    [pscustomobject]@{ Outcome = 'critical'; RunId = $RunId; Error = "$fail; AND the automatic restore failed: $($_.Exception.Message). Backup: $runDir\php.ini.before"; Notes = @() }
  }
}
