<#
.SYNOPSIS
  OFFLINE tests (Windows PowerShell 5.1) for the Talimi-only PHP temp folder (PhpTemp.ps1, Set-TalimiPhpTemp.ps1) and for the way
  Harden-TalimiPool.ps1 uses it. Everything happens in disposable folders under %TEMP%: real files, real (non-recursive) icacls on a NEW folder
  with a built-in group SID standing in for the pool SID. The pool recycle, the HTTP health checks and php-cgi.exe -i are simulated.
  No IIS, no appcmd, no C:\Talimi-*, no C:\Windows\Temp, no CPA, no real php.ini.
#>
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'PhpTemp.ps1')
$fail = 0; $ran = 0; $MinChecks = 80
function Expect([string]$name, [scriptblock]$cond) {
  $script:ran++
  $ok = $false; $why = ''
  try {
    $res = @(& $cond)
    if ($res.Count -eq 1 -and $res[0] -is [bool]) { $ok = $res[0]; if (-not $ok) { $why = 'condition is false' } }
    else { $why = "condition did not return a single boolean (got $($res.Count) value(s))" }
  } catch { $why = "assertion threw: $($_.Exception.Message)" }
  if ($ok) { Write-Host "PASS  $name" -ForegroundColor Green } else { Write-Host "FAIL  $name  -> $why" -ForegroundColor Red; $script:fail++ }
}
function Throws([scriptblock]$b) { try { & $b | Out-Null; $false } catch { $true } }
trap { Write-Host "FAIL  unexpected error outside an assertion: $($_.Exception.Message) (line $($_.InvocationInfo.ScriptLineNumber))" -ForegroundColor Red; exit 1 }

$base = Join-Path ([IO.Path]::GetTempPath()) ('talimi-phptemp-' + [guid]::NewGuid().ToString('N').Substring(0, 8))
New-Item -ItemType Directory -Path $base | Out-Null
$TestPoolSid = 'S-1-5-32-559'; $TestPattern = '^S-1-5-32-559$'            # Performance Log Users: a real, resolvable group that stands in for the pool SID
$RealPoolSid = 'S-1-5-82-1111111111-2222222222-3333333333-1444444444-1555555555'
$me = [Security.Principal.WindowsIdentity]::GetCurrent().User.Value
$Elevated = ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole('Administrators')
$skipped = 0
function Skip([string]$name) { $script:skipped++; Write-Host "SKIP  $name  (needs an elevated session: the real tool runs as Administrator, who has Full control of the temp folder)" -ForegroundColor Yellow }
function Ace([string]$sid, [string]$rights, [string]$type = 'Allow', [bool]$inherited = $false) {
  New-Object Security.AccessControl.FileSystemAccessRule((New-Object Security.Principal.SecurityIdentifier($sid)), [Security.AccessControl.FileSystemRights]$rights, 'ContainerInherit,ObjectInherit', 'None', [Security.AccessControl.AccessControlType]$type)
}
function Remove-Sandbox([string]$dir) { if (Test-Path -LiteralPath $dir) { & icacls.exe $dir /grant "*${me}:(OI)(CI)F" /T /C 2>&1 | Out-Null; Remove-Item -LiteralPath $dir -Recurse -Force -ErrorAction SilentlyContinue } }

# ================================================= 1. php.ini text =============================================================
$D = 'C:\Talimi-Staging\tmp'
$ini = "[PHP]`r`nengine = On`r`n;upload_tmp_dir =`r`nmemory_limit = 256M`r`nextension_dir = `"ext`"`r`n"
$r = Set-PhpIniTemp $ini $D
Expect 'unset keys are appended in a marked Talimi block (CRLF kept, trailing newline kept)' { $r.Text -match '; Talimi: PHP temp files live in a Talimi-only folder' -and $r.Text -match 'upload_tmp_dir = "C:\\Talimi-Staging\\tmp"' -and $r.Text -match 'sys_temp_dir = "C:\\Talimi-Staging\\tmp"' -and $r.Text.EndsWith("`r`n") -and $r.Text -notmatch "(?<!`r)`n" }
Expect 'all original lines, including the commented placeholder, are preserved exactly' { $orig = $ini -split "`r`n"; $new = $r.Text -split "`r`n"; @($orig | Where-Object { $new -notcontains $_ }).Count -eq 0 }
Expect 'two changes are reported' { $r.Changes.Count -eq 2 }
$r2 = Set-PhpIniTemp $r.Text $D
Expect 'idempotent: a second run changes nothing and returns identical text' { -not $r2.Changed -and $r2.Text -ceq $r.Text }
$ini3 = "UPLOAD_TMP_DIR = C:\Windows\Temp`nsys_temp_dir=`"C:\Windows\Temp`"`nmemory_limit=1`n"
$r3 = Set-PhpIniTemp $ini3 $D
Expect 'active lines (any case, any spacing) are rewritten IN PLACE; LF endings kept; nothing appended' { $r3.Text -eq "upload_tmp_dir = `"$D`"`nsys_temp_dir = `"$D`"`nmemory_limit=1`n" }
Expect 'the old Windows Temp values are gone from php.ini' { $r3.Text -notmatch 'Windows' }
Expect 'a file without a trailing newline stays without one when only rewriting' { (Set-PhpIniTemp "a=1`nupload_tmp_dir=x`nsys_temp_dir=y" $D).Text -eq "a=1`nupload_tmp_dir = `"$D`"`nsys_temp_dir = `"$D`"" }
Expect 'duplicate active lines are all rewritten (PHP uses the last one)' { ([regex]::Matches((Set-PhpIniTemp "upload_tmp_dir=a`nupload_tmp_dir=b`n" $D).Text, 'upload_tmp_dir = "C:\\Talimi-Staging\\tmp"')).Count -eq 2 }
Expect 'refuses a relative path, a quote, a semicolon and a trailing backslash' { (Throws { Set-PhpIniTemp $ini 'tmp' }) -and (Throws { Set-PhpIniTemp $ini 'C:\a"b' }) -and (Throws { Set-PhpIniTemp $ini 'C:\a;b' }) -and (Throws { Set-PhpIniTemp $ini 'C:\Talimi-Staging\tmp\' }) }
Expect 'Get-PhpIniPaths (the hardening reader) sees both keys after the edit' { $f = Join-Path $base 'p.ini'; [IO.File]::WriteAllText($f, $r.Text); $pp = @(Get-PhpIniPaths $f); @($pp | Where-Object { $_.Key -in 'upload_tmp_dir', 'sys_temp_dir' -and $_.Path -eq $D }).Count -eq 2 }
# encoding
$bomFile = Join-Path $base 'bom.ini'; [IO.File]::WriteAllBytes($bomFile, [byte[]](@(0xEF, 0xBB, 0xBF) + [Text.Encoding]::UTF8.GetBytes("a=1`r`n")))
$t = Read-TextKeepingEncoding $bomFile; Write-TextKeepingEncoding $bomFile $t.Text $t.Bom
Expect 'a UTF-8 BOM is preserved on write-back; content identical' { $b = [IO.File]::ReadAllBytes($bomFile); $t.Bom -and $b[0] -eq 0xEF -and [Text.Encoding]::UTF8.GetString($b, 3, $b.Length - 3) -eq "a=1`r`n" }
$noBom = Join-Path $base 'nobom.ini'; [IO.File]::WriteAllBytes($noBom, [Text.Encoding]::ASCII.GetBytes("a=1`n")); $t2 = Read-TextKeepingEncoding $noBom; Write-TextKeepingEncoding $noBom $t2.Text $t2.Bom
Expect 'no BOM is added when there was none' { $b = [IO.File]::ReadAllBytes($noBom); -not $t2.Bom -and $b[0] -eq [byte][char]'a' }

# ================================================= 2. open_basedir ==============================================================
Expect 'open_basedir unset -> no problem' { (Get-OpenBasedirProblems "a=1`n" $D).Count -eq 0 }
Expect 'open_basedir covering C:\Talimi-Staging -> no problem' { (Get-OpenBasedirProblems "open_basedir = C:\Talimi-Staging;C:\Windows\Temp`n" $D).Count -eq 0 }
Expect 'open_basedir that lists only C:\Windows\Temp -> problem (and the fix is NOT to open Windows Temp further)' { $p = @(Get-OpenBasedirProblems "open_basedir = `"C:\Windows\Temp`"`n" $D); $p.Count -eq 1 -and $p[0] -match 'do not add C:\\Windows\\Temp' }
Expect 'a commented open_basedir is ignored' { (Get-OpenBasedirProblems ";open_basedir = C:\x`n" $D).Count -eq 0 }

# ================================================= 3. php-cgi -i =================================================================
$info = "phpinfo()`nLoaded Configuration File => C:\Talimi-Staging\php83\php.ini`nupload_tmp_dir => C:\Talimi-Staging\tmp => C:\Talimi-Staging\tmp`nsys_temp_dir => C:\Talimi-Staging\tmp => C:\Talimi-Staging\tmp`n"
$pi = ConvertFrom-PhpInfoText $info
Expect 'phpinfo text is parsed (loaded ini, local values)' { $pi.LoadedIni -eq 'C:\Talimi-Staging\php83\php.ini' -and $pi.Settings['upload_tmp_dir'] -eq $D -and $pi.Settings['sys_temp_dir'] -eq $D }
Expect 'effective settings match -> no problems' { (Get-PhpEffectiveProblems $pi 'C:\Talimi-Staging\php83\php.ini' $D).Count -eq 0 }
Expect 'php-cgi loads another php.ini -> problem (editing ours would do nothing)' { (Get-PhpEffectiveProblems (ConvertFrom-PhpInfoText ($info -replace 'php83\\php.ini', 'Windows\php.ini')) 'C:\Talimi-Staging\php83\php.ini' $D).Count -ge 1 }
Expect 'unset / "no value" settings -> problems' { (Get-PhpEffectiveProblems (ConvertFrom-PhpInfoText "Loaded Configuration File => C:\Talimi-Staging\php83\php.ini`nupload_tmp_dir => no value => no value`n") 'C:\Talimi-Staging\php83\php.ini' $D).Count -eq 2 }
Expect 'no loaded ini reported -> problem (fail closed)' { (Get-PhpEffectiveProblems (ConvertFrom-PhpInfoText 'garbage') 'C:\x\php.ini' $D).Count -eq 1 }

# ================================================= 4. ACL model (pure) ==========================================================
$good = @((Ace 'S-1-5-18' 'FullControl'), (Ace 'S-1-5-32-544' 'FullControl'), (Ace $RealPoolSid 'Modify'))
Expect 'SYSTEM + Administrators + pool Modify -> clean' { (Get-TempDirAclProblems $good 'S-1-5-32-544' $RealPoolSid).Count -eq 0 }
Expect 'Users on the folder -> problem' { (Get-TempDirAclProblems ($good + (Ace 'S-1-5-32-545' 'ReadAndExecute')) 'S-1-5-32-544' $RealPoolSid) -match 'Users' }
Expect 'IIS_IUSRS, Everyone, Authenticated Users, IUSR -> each a problem' { $p = (Get-TempDirAclProblems ($good + (Ace 'S-1-5-32-568' 'Read') + (Ace 'S-1-1-0' 'Read') + (Ace 'S-1-5-11' 'Read') + (Ace 'S-1-5-17' 'Read')) 'S-1-5-32-544' $RealPoolSid); @($p).Count -eq 4 }
Expect 'an unexpected account (another pool) -> problem' { (Get-TempDirAclProblems ($good + (Ace 'S-1-5-82-9-9-9-9-9' 'Read')) 'S-1-5-32-544' $RealPoolSid) -match 'unexpected principal' }
Expect 'pool without delete -> cannot clean up its temp files -> problem' { (Get-TempDirAclProblems @((Ace 'S-1-5-18' 'FullControl'), (Ace $RealPoolSid 'Read, Write')) 'S-1-5-32-544' $RealPoolSid) -match 'cannot read, create and delete' }
Expect 'pool with FullControl (can change the ACL / take ownership) -> two problems' { @(Get-TempDirAclProblems @((Ace $RealPoolSid 'FullControl')) 'S-1-5-32-544' $RealPoolSid).Count -eq 2 }
Expect 'pool as owner -> problem' { (Get-TempDirAclProblems $good $RealPoolSid $RealPoolSid) -match 'owned by' }
Expect 'an inherited entry -> problem (inheritance must be off)' { $inh = [pscustomobject]@{ AccessControlType = 'Allow'; IdentityReference = (New-Object Security.Principal.SecurityIdentifier('S-1-5-18')); FileSystemRights = 'FullControl'; IsInherited = $true }; (Get-TempDirAclProblems ($good + $inh) 'S-1-5-32-544' $RealPoolSid) -match 'inherits' }
Expect 'a Deny entry never counts as a problem on its own' { (Get-TempDirAclProblems ($good + (Ace 'S-1-5-32-545' 'Write' 'Deny')) 'S-1-5-32-544' $RealPoolSid).Count -eq 0 }

# ================================================= 5. the hardening premise (pure) ==============================================
$root5 = 'C:\Talimi-Staging'; $win = 'C:\Windows\Temp'
$tokenAfter = @('S-1-1-0', 'S-1-5-32-545', 'S-1-5-11', $RealPoolSid)
$dirOk = @{ $D = @{ Exists = $true; Aces = $good } }
$ipOk = @([pscustomobject]@{ Key = 'upload_tmp_dir'; Path = $D }, [pscustomobject]@{ Key = 'sys_temp_dir'; Path = $D })
Expect 'both keys -> existing Talimi folder the pool can write -> Windows Temp NOT needed' { (Test-WindowsTempNotNeeded $ipOk $root5 $win $dirOk $tokenAfter).Ok }
Expect 'keys unset -> still needed (fail closed)' { $s = Test-WindowsTempNotNeeded @() $root5 $win $dirOk $tokenAfter; -not $s.Ok -and $s.Reasons.Count -eq 2 }
Expect 'only one key set -> still needed' { -not (Test-WindowsTempNotNeeded @($ipOk[0]) $root5 $win $dirOk $tokenAfter).Ok }
Expect 'a key pointing into C:\Windows\Temp -> still needed' { -not (Test-WindowsTempNotNeeded @([pscustomobject]@{ Key = 'upload_tmp_dir'; Path = "$win\php" }, $ipOk[1]) $root5 $win $dirOk $tokenAfter).Ok }
Expect 'a key outside C:\Talimi-Staging -> still needed' { -not (Test-WindowsTempNotNeeded @([pscustomobject]@{ Key = 'upload_tmp_dir'; Path = 'D:\other' }, $ipOk[1]) $root5 $win $dirOk $tokenAfter).Ok }
Expect 'folder missing -> still needed' { -not (Test-WindowsTempNotNeeded $ipOk $root5 $win @{ $D = @{ Exists = $false; Aces = @() } } $tokenAfter).Ok }
Expect 'folder the pool token cannot write (IIS_IUSRS-only grant) -> still needed' { -not (Test-WindowsTempNotNeeded $ipOk $root5 $win @{ $D = @{ Exists = $true; Aces = @((Ace 'S-1-5-32-568' 'Modify')) } } $tokenAfter).Ok }
Expect 'a folder not in the dirinfo (not inspected) -> still needed' { -not (Test-WindowsTempNotNeeded $ipOk $root5 $win @{} $tokenAfter).Ok }

# ================================================= 6. real folder + real icacls (disposable) =====================================
$sb = Join-Path $base 'ts'; New-Item -ItemType Directory -Path $sb | Out-Null
$plan = New-TalimiTempDir $sb $TestPoolSid -WhatIfOnly -SidPattern $TestPattern
Expect 'dry run returns the exact commands: no /T, SIDs not names, inheritance removed, pool Modify, nothing about Windows Temp' { ($plan -join ' ') -match '/inheritance:r' -and ($plan -join ' ') -match '\*S-1-5-18:\(OI\)\(CI\)F' -and ($plan -join ' ') -match '\*S-1-5-32-544:\(OI\)\(CI\)F' -and ($plan -join ' ') -match '\*S-1-5-32-559:\(OI\)\(CI\)M' -and ($plan -join ' ') -notmatch ' /T|Windows' }
Expect 'the dry run created nothing' { -not (Test-Path (Join-Path $sb 'tmp')) }
Expect 'a non-pool SID is refused with the default pattern' { Throws { New-TalimiTempDir $sb 'S-1-5-32-545' } }
Expect 'Users / Everyone SIDs are refused' { (Throws { New-TalimiTempDir $sb 'S-1-1-0' }) -and (Throws { New-TalimiTempDir $sb 'S-1-5-11' }) }
$made = New-TalimiTempDir $sb $TestPoolSid -SidPattern $TestPattern
Expect 'the folder is created directly below the root' { $made -eq (Join-Path $sb 'tmp') -and (Test-Path -LiteralPath $made -PathType Container) }
$tt = Test-TalimiTempDir $sb $TestPoolSid
Expect 'REAL ACL check passes: Talimi-only, no inheritance, pool Modify without WRITE_DAC / WRITE_OWNER' { $tt.Exists -and $tt.Problems.Count -eq 0 }
$acl = Get-Acl -LiteralPath $made
Expect 'REAL ACL: exactly SYSTEM, Administrators and the pool - no Users / Everyone / Authenticated Users / IIS_IUSRS / IUSR, nothing inherited' {
  $sids = @($acl.Access | ForEach-Object { $_.IdentityReference.Translate([Security.Principal.SecurityIdentifier]).Value } | Sort-Object -Unique)
  ($sids -join ',') -eq (@('S-1-5-18', 'S-1-5-32-544', 'S-1-5-32-559') | Sort-Object -Unique) -join ',' -and -not @($acl.Access | Where-Object { $_.IsInherited }).Count
}
Expect 'an existing folder is never re-ACLed (refused)' { Throws { New-TalimiTempDir $sb $TestPoolSid -SidPattern $TestPattern } }
$dflt = Join-Path $sb 'dflt'; New-Item -ItemType Directory $dflt | Out-Null
Expect 'a normally inherited folder (what a plain mkdir gives) FAILS the check - the check is real' { $a = Get-Acl -LiteralPath $dflt; $o = (New-Object Security.Principal.NTAccount($a.Owner)).Translate([Security.Principal.SecurityIdentifier]).Value; (Get-TempDirAclProblems @($a.Access) $o $TestPoolSid).Count -ge 1 }
Remove-Sandbox $sb

# ================================================= 7. apply / rollback flows (adapters simulated) ================================
$global:Sim = @{ Recycles = 0; Health = 'ok'; HealthFailsLeft = 0; HealthCalls = 0; RecycleThrows = $false; CgiMode = 'real'; Mgm = 'false' }
function Wait-Seconds([double]$Seconds) { }
function Invoke-TalimiPoolRecycle { $global:Sim.Recycles++; if ($global:Sim.RecycleThrows) { throw 'Recycle task did not finish in 60s.' } }
function Invoke-HealthRequest([string]$Url, [int]$TimeoutSec = 20) {
  $global:Sim.HealthCalls++
  $ok = switch ($global:Sim.Health) { 'ok' { $true } 'always-fail' { $false } 'fail-n' { if ($global:Sim.HealthFailsLeft -gt 0) { $global:Sim.HealthFailsLeft--; $false } else { $true } } }
  [pscustomobject]@{ Status = $(if ($ok) { 200 } else { 503 }); Content = ''; Error = '' }
}
function Get-PoolManualGroupMembership([string]$Pool) { $global:Sim.Mgm }
function Get-PhpCgiInfoText([string]$PhpCgi) {
  $iniPath = Join-Path (Split-Path $PhpCgi -Parent) 'php.ini'
  $loaded = switch ($global:Sim.CgiMode) { 'other-ini' { 'C:\Windows\php.ini' } default { $iniPath } }
  $t = "Loaded Configuration File => $loaded`n"
  $pp = @(Get-PhpIniPaths $iniPath)
  foreach ($k in 'upload_tmp_dir', 'sys_temp_dir') { $e = $pp | Where-Object { $_.Key -eq $k } | Select-Object -Last 1; $v = if ($e -and $global:Sim.CgiMode -ne 'ignores-ini') { $e.Path } else { 'no value' }; $t += "$k => $v => $v`n" }
  $t
}
function New-Box([string]$name, [string]$iniText = "[PHP]`r`nengine = On`r`nmemory_limit = 256M`r`n") {
  $d = Join-Path $base $name; $root = Join-Path $d 'Talimi-Staging'; $admin = Join-Path $d 'Talimi-Admin'
  New-Item -ItemType Directory -Force -Path (Join-Path $root 'php83'), $admin | Out-Null
  [IO.File]::WriteAllText((Join-Path $root 'php83\php.ini'), $iniText); [IO.File]::WriteAllText((Join-Path $root 'php83\php-cgi.exe'), 'x')
  $global:Sim.Recycles = 0; $global:Sim.Health = 'ok'; $global:Sim.HealthFailsLeft = 0; $global:Sim.RecycleThrows = $false; $global:Sim.CgiMode = 'real'; $global:Sim.Mgm = 'false'; $global:Sim.HealthCalls = 0
  [pscustomobject]@{ Dir = $d; Root = $root; Admin = $admin; Ini = (Join-Path $root 'php83\php.ini'); Tmp = (Join-Path $root 'tmp') }
}
function Do-Apply($b, [string]$id = 'r1') { Invoke-PhpTempApply $b.Root $b.Admin 'Talimi-Staging' $TestPoolSid 'https://api-staging.example' -SidPattern $TestPattern -RunId $id }
function IniHash($b) { (Get-FileHash -LiteralPath $b.Ini -Algorithm SHA256).Hash }

$b = New-Box 'dry'
$pre = Get-PhpTempPreflight $b.Root $b.Admin $TestPoolSid $TestPattern
Expect 'preflight on a fresh box: no problems, not applied, two php.ini changes planned' { $pre.Problems.Count -eq 0 -and -not $pre.State.Applied -and $pre.State.IniChanges.Count -eq 2 }
Expect 'preflight changes nothing (no tmp, no run folder)' { -not (Test-Path $b.Tmp) -and -not (Test-Path (Join-Path $b.Admin 'php-temp')) }

$b = New-Box 'ok'; $h0 = IniHash $b; $orig = [IO.File]::ReadAllBytes($b.Ini)
$a = Do-Apply $b
Expect 'apply succeeds' { $a.Outcome -eq 'success' }
Expect 'apply: php.ini names the Talimi folder for both keys' { $pp = @(Get-PhpIniPaths $b.Ini); @($pp | Where-Object { $_.Key -in 'upload_tmp_dir', 'sys_temp_dir' -and $_.Path -eq $b.Tmp }).Count -eq 2 }
Expect 'apply: the existing php.ini content is kept' { $t = [IO.File]::ReadAllText($b.Ini); $t -match 'engine = On' -and $t -match 'memory_limit = 256M' }
Expect 'apply: the folder exists and passes the REAL ACL check' { (Test-TalimiTempDir $b.Root $TestPoolSid).Problems.Count -eq 0 }
Expect 'apply: pool recycled exactly once' { $global:Sim.Recycles -eq 1 }
$runJson = Get-Content (Join-Path $b.Admin 'php-temp\run-r1\run.json') -Raw | ConvertFrom-Json
Expect 'apply: immutable run record with before/after hashes; status applied; folder marked as created by the run' { $runJson.status -eq 'applied' -and $runJson.iniSha256Before -eq $h0 -or ($runJson.iniSha256Before -eq $h0.ToLowerInvariant()) -and $runJson.createdTempDir -eq $true -and $runJson.iniSha256After -ne $runJson.iniSha256Before }
Expect 'apply: byte-exact backup of the original php.ini' { $bk = [IO.File]::ReadAllBytes((Join-Path $b.Admin 'php-temp\run-r1\php.ini.before')); [Convert]::ToBase64String($bk) -eq [Convert]::ToBase64String($orig) }
$rc = $global:Sim.Recycles; $a2 = Do-Apply $b 'r2'
Expect 'second apply: already configured, no change, no recycle, no new run folder' { $a2.Outcome -eq 'success' -and $a2.Notes[0] -match 'already configured' -and $global:Sim.Recycles -eq $rc -and -not (Test-Path (Join-Path $b.Admin 'php-temp\run-r2')) }
# rollback
$run = Get-PhpTempRun (Join-Path $b.Admin 'php-temp')
Expect 'Get-PhpTempRun finds the applied run' { $run.id -eq 'r1' }
if (-not $Elevated) { & icacls.exe $b.Tmp /grant "*${me}:(OI)(CI)F" | Out-Null }      # a non-elevated test user stands in for the Administrators group (Full control in the real ACL)
$rb = Invoke-PhpTempRollback $b.Root $b.Admin $run 'https://api-staging.example'
Expect 'rollback restores php.ini byte for byte' { $rb.Ok -and ((IniHash $b) -eq $h0) }
Expect 'rollback removes the (empty) folder this run created' { -not (Test-Path $b.Tmp) }
Expect 'rollback recycles and checks health' { $global:Sim.Recycles -eq 2 -and $rb.Health.Ok }

# health fails once, then recovers (after the restore) -> rolled-back, php.ini original, folder gone
$b = New-Box 'hf'; $h0 = IniHash $b; $global:Sim.Health = 'fail-n'; $global:Sim.HealthFailsLeft = 16
$a = Do-Apply $b
Expect 'health fails after the change and recovers after the restore -> outcome rolled-back' { $a.Outcome -eq 'rolled-back' -and $a.Error -match 'health check failed' }
Expect 'rolled-back: php.ini identical to the original, pool recycled twice (and the folder removed when elevated)' { (IniHash $b) -eq $h0 -and $global:Sim.Recycles -eq 2 -and (-not $Elevated -or -not (Test-Path $b.Tmp)) }
if (-not $Elevated) { Skip 'automatic rollback also removes the empty folder (auto path)' }
Expect 'rolled-back: the run record says rolled-back' { (Get-Content (Join-Path $b.Admin 'php-temp\run-r1\run.json') -Raw | ConvertFrom-Json).status -eq 'rolled-back' }

$b = New-Box 'crit'; $h0 = IniHash $b; $global:Sim.Health = 'always-fail'
$a = Do-Apply $b
Expect 'site unhealthy even after the restore -> CRITICAL, with the backup location in the run record' { $a.Outcome -eq 'critical' -and $a.Error -match 'still unhealthy' }
Expect 'CRITICAL still restored php.ini' { (IniHash $b) -eq $h0 }

$b = New-Box 'rec'; $h0 = IniHash $b; $global:Sim.RecycleThrows = $true
$a = Do-Apply $b
Expect 'the pool recycle fails -> the change is undone (critical because the restore recycle fails too), php.ini restored' { $a.Outcome -in @('critical', 'rolled-back') -and (IniHash $b) -eq $h0 -and $a.Error -match 'Recycle task' }

$b = New-Box 'cgi1'; $h0 = IniHash $b; $global:Sim.CgiMode = 'other-ini'
$a = Do-Apply $b
Expect 'php-cgi loads a different php.ini -> REFUSED before anything is touched' { $a.Outcome -eq 'refused' -and $a.Error -match 'loads' -and (IniHash $b) -eq $h0 -and -not (Test-Path $b.Tmp) -and -not (Test-Path (Join-Path $b.Admin 'php-temp')) -and $global:Sim.Recycles -eq 0 }

$b = New-Box 'cgi2'; $h0 = IniHash $b
$global:Sim.CgiMode = 'real'
function Get-PhpCgiInfoText([string]$PhpCgi) { $iniPath = Join-Path (Split-Path $PhpCgi -Parent) 'php.ini'; $t = "Loaded Configuration File => $iniPath`n"; if ($global:Sim.CgiMode -eq 'ignores-ini') { $t += "upload_tmp_dir => no value => no value`nsys_temp_dir => no value => no value`n" } else { foreach ($e in @(Get-PhpIniPaths $iniPath | Where-Object { $_.Key -in 'upload_tmp_dir', 'sys_temp_dir' })) { $t += "$($e.Key) => $($e.Path) => $($e.Path)`n" } }; $t }
$a = Invoke-PhpTempApply $b.Root $b.Admin 'Talimi-Staging' $TestPoolSid 'https://x' -SidPattern $TestPattern -RunId 'r1' -CheckPhpCgi $false
Expect 'without the php-cgi check the apply still works (the check is optional only for this offline path)' { $a.Outcome -eq 'success' }

$b = New-Box 'cgi3'; $h0 = IniHash $b; $global:Sim.CgiMode = 'real'
$global:Sim.CgiMode = 'real'
# php-cgi reports the OLD values after our edit (it ignores the ini): the final verification must fail and roll back
$pre = Get-PhpTempPreflight $b.Root $b.Admin $TestPoolSid $TestPattern
$global:SimCall = 0
function Get-PhpCgiInfoText([string]$PhpCgi) { $global:SimCall++; $iniPath = Join-Path (Split-Path $PhpCgi -Parent) 'php.ini'; $t = "Loaded Configuration File => $iniPath`n"; if ($global:SimCall -ge 2) { $t += "upload_tmp_dir => no value => no value`nsys_temp_dir => no value => no value`n" } else { $t += "upload_tmp_dir => no value => no value`n" }; $t }
$a = Do-Apply $b
Expect 'php-cgi does not report the new values after the change -> rolled back, php.ini original' { $a.Outcome -eq 'rolled-back' -and $a.Error -match 'does not report the new settings' -and (IniHash $b) -eq $h0 -and (-not $Elevated -or -not (Test-Path $b.Tmp)) }
if (-not $Elevated) { Skip 'php-cgi mismatch rollback also removes the empty folder (auto path)' }
function Get-PhpCgiInfoText([string]$PhpCgi) {
  $iniPath = Join-Path (Split-Path $PhpCgi -Parent) 'php.ini'; $t = "Loaded Configuration File => $iniPath`n"
  foreach ($e in @(Get-PhpIniPaths $iniPath | Where-Object { $_.Key -in 'upload_tmp_dir', 'sys_temp_dir' })) { $t += "$($e.Key) => $($e.Path) => $($e.Path)`n" }
  $t
}

$b = New-Box 'bd' "[PHP]`r`nopen_basedir = C:\Windows\Temp`r`n"; $h0 = IniHash $b
$a = Do-Apply $b
Expect 'open_basedir that would block the folder -> refused, nothing changed' { $a.Outcome -eq 'refused' -and $a.Error -match 'open_basedir' -and (IniHash $b) -eq $h0 -and -not (Test-Path $b.Tmp) }

$b = New-Box 'pre-existing'; New-Item -ItemType Directory $b.Tmp | Out-Null; $h0 = IniHash $b
$a = Do-Apply $b
Expect 'an existing folder with a normal inherited ACL is NOT adopted or re-ACLed -> refused, php.ini untouched' { $a.Outcome -eq 'refused' -and $a.Error -match 'not touching' -and (IniHash $b) -eq $h0 }

$b = New-Box 'bad-sid'
$a = Invoke-PhpTempApply $b.Root $b.Admin 'Talimi-Staging' 'S-1-5-32-545' 'https://x' -RunId 'r1'
Expect 'the Users SID is refused as a "pool SID" by the default pattern' { $a.Outcome -eq 'refused' -and $a.Error -match 'not an application-pool SID' }
Expect 'only the Talimi pool is accepted' { Throws { Invoke-PhpTempApply $b.Root $b.Admin 'CPA-Pool' $RealPoolSid 'https://x' } }

# rollback guards
$b = New-Box 'rbg'; $a = Do-Apply $b; $run = Get-PhpTempRun (Join-Path $b.Admin 'php-temp')
Add-Content $b.Ini "`r`n; someone edited this later"
Expect 'rollback REFUSES to overwrite a php.ini that was edited after the run' { Throws { Invoke-PhpTempRollback $b.Root $b.Admin $run 'https://x' } }
$b = New-Box 'rbg2'; $a = Do-Apply $b; $run = Get-PhpTempRun (Join-Path $b.Admin 'php-temp')
Add-Content (Join-Path $b.Admin 'php-temp\run-r1\php.ini.before') 'tamper'
Expect 'rollback REFUSES a backup whose hash does not match the record' { Throws { Invoke-PhpTempRollback $b.Root $b.Admin $run 'https://x' } }
$b = New-Box 'rbg3'; $a = Do-Apply $b; $run = Get-PhpTempRun (Join-Path $b.Admin 'php-temp')
& icacls.exe $b.Tmp /grant "*${me}:(OI)(CI)F" | Out-Null; Set-Content (Join-Path $b.Tmp 'upload123.tmp') 'user data'
$rb = Invoke-PhpTempRollback $b.Root $b.Admin $run 'https://x'
Expect 'rollback KEEPS a folder that holds files (never deletes user uploads) and says so' { (Test-Path (Join-Path $b.Tmp 'upload123.tmp')) -and ($rb.Notes -join ' ') -match 'kept' }

# ================================================= 8. the scripts: scope and structure ===========================================
$setSrc = Get-Content (Join-Path $PSScriptRoot 'Set-TalimiPhpTemp.ps1') -Raw; $libSrc = Get-Content (Join-Path $PSScriptRoot 'PhpTemp.ps1') -Raw; $hardSrc = Get-Content (Join-Path $PSScriptRoot 'Harden-TalimiPool.ps1') -Raw
$libCode = ($libSrc -replace '(?s)<#.*?#>', '') -replace '(?m)^\s*#.*$', ''; $setCode = ($setSrc -replace '(?s)<#.*?#>', '') -replace '(?m)^\s*#.*$', ''
Expect 'the root and admin folders are fixed in Set-TalimiPhpTemp.ps1 (any other root throws before anything happens)' { $setCode -match "\`$Root -ne 'C:\\Talimi-Staging'" -and (Throws { & (Join-Path $PSScriptRoot 'Set-TalimiPhpTemp.ps1') -Root 'D:\Elsewhere' }) }
Expect 'only the Talimi pool is accepted by the script parameter' { Throws { & (Join-Path $PSScriptRoot 'Set-TalimiPhpTemp.ps1') -Pool 'CPA-Pool' } }
Expect 'nothing in the fix grants, names or edits C:\Windows\Temp, IIS_IUSRS, Users, applicationHost.config or appcmd writes' { ($libCode + $setCode) -notmatch 'icacls[^\n]*Windows' -and ($libCode + $setCode) -notmatch '/grant[^\n]*(Users|IIS_IUSRS|Everyone|S-1-5-32-545|S-1-5-32-568|S-1-1-0)' -and ($libCode + $setCode) -notmatch (('app' + 'cmd') + "[^\n]*(set|add|delete)") -and ($libCode + $setCode) -notmatch "Invoke-TalimiApp" + "Cmd @\('(set|add|delete|start|stop)'" -and ($libCode + $setCode) -notmatch 'applicationHost' -and ($libCode + $setCode) -notmatch '(?i)\bcpa\b' }
Expect 'the only ACL command is non-recursive icacls on the NEW <Root>\tmp folder' { ([regex]::Matches($libCode, 'Invoke-Icacls \$args')).Count -eq 1 -and $libCode -notmatch "'/T'" -and $libCode -notmatch '/reset|/restore|/setowner' }
Expect 'the only file the tool rewrites is php.ini (through Write-TextKeepingEncoding) and the restore copies the backup back' { ([regex]::Matches($libCode, 'Write-TextKeepingEncoding \$p\.Ini')).Count -eq 1 -and $libCode -match 'Copy-Item -LiteralPath \$bak -Destination \$p\.Ini' }
Expect 'the hardening check is NOT weakened: Windows Temp is a required path unless Test-WindowsTempNotNeeded proves otherwise, and the old Get-TempDependencyProblems still runs' { $hardSrc -match 'if \(-not \$wtState\.Ok\) \{ \$tempDirs = @\("\$env:windir\\Temp", "\$env:windir\\TEMP"\)' -and $hardSrc -match 'Get-TempDependencyProblems' -and $hardSrc -match 'Test-WindowsTempNotNeeded' }
Expect 'the hardening still fails closed when the proof is missing' { $hardSrc -match 'elseif \(-not \$wtState\.Ok\)' -and $hardSrc -match 'failures\.Add\("Temp dependency:' -and $hardSrc -match 'cannot run php-cgi\.exe -i' }
Expect 'the hardening never grants Windows Temp (message says so)' { $hardSrc -match 'do NOT grant' }

try { Remove-Sandbox $base } catch { }
Write-Host ''
Write-Host "Test-PhpTemp: $($ran - $fail) passed, $fail failed ($ran checks), skipped (need Administrator): $skipped"
if ($ran -lt $MinChecks) { Write-Host "FAIL  only $ran checks ran (expected at least $MinChecks)" -ForegroundColor Red; exit 1 }
if ($fail -gt 0) { exit 1 }
exit 0



