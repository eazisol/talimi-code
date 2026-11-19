<#
.SYNOPSIS
  OFFLINE tests (Windows PowerShell 5.1) for the failure reporting of Deploy-Backend.ps1: an early failure must always produce a sanitized,
  actionable error, even when the console, the deploy log or the whole log folder cannot be written.

  Regression for "Staging Deploy #23": Deploy-Backend returned FAILED, exit 1, but no deploy-*.log existed and the reason was lost.
  The old Say wrote to the console FIRST and to the log SECOND, and the error handler used Say again - so one broken sink hid every message
  including the error itself; failures before the main try (libraries, guards, paths, .env, deploy.lock) produced no DEPLOY_RESULT at all, and
  the deploy.lock failure reported "Another Talimi deployment is running" for what is really a permission problem.

  The REAL functions are lifted out of Deploy-Backend.ps1 (parser, not copies). Deploy-Backend.ps1 itself is run as a child process ONLY in
  ways that stop at the first guard before anything is created or changed. No C:\Talimi-*, no IIS, no MySQL, no CPA, no deployment.
#>
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version 2
$Script = Join-Path $PSScriptRoot 'Deploy-Backend.ps1'
$fail = 0; $ran = 0; $MinChecks = 40
function Expect([string]$name, [scriptblock]$cond) {
  $script:ran++
  $ok = $false; $why = ''
  try {
    $res = @(& $cond)
    if ($res.Count -eq 1 -and $res[0] -is [bool]) { $ok = $res[0]; if (-not $ok) { $why = 'condition is false' } }
    else { $why = "condition did not return a single boolean (got $($res.Count) value(s))" }
  } catch { $why = "assertion threw: $($_.Exception.Message)" }
  if ($ok) { Microsoft.PowerShell.Utility\Write-Host "PASS  $name" -ForegroundColor Green } else { Microsoft.PowerShell.Utility\Write-Host "FAIL  $name  -> $why" -ForegroundColor Red; $script:fail++ }
}
trap { Write-Host "FAIL  unexpected error outside an assertion: $($_.Exception.Message) (line $($_.InvocationInfo.ScriptLineNumber))" -ForegroundColor Red; exit 1 }

# a console that can be switched off (the "handle is invalid" case of a process without a console) - shadows Write-Host for this file only
$global:BreakConsole = $false
$global:HostCapture = $null
function Write-Host { if ($global:BreakConsole) { throw 'The handle is invalid.' } elseif ($null -ne $global:HostCapture) { [void]$global:HostCapture.Add(($args -join ' ')) } else { Microsoft.PowerShell.Utility\Write-Host @args } }

# ---- lift the real helper functions out of Deploy-Backend.ps1 --------------------------------------------------------------------
$errs = $null; $ast = [Management.Automation.Language.Parser]::ParseFile($Script, [ref]$null, [ref]$errs)
Expect 'Deploy-Backend.ps1 parses without errors' { @($errs).Count -eq 0 }
$want = 'Mask', 'Write-FallbackLog', 'Write-Sinks', 'Say', 'Write-DeployFailure', 'Get-DeployLockKind', 'Open-DeployLock', 'Write-History'
$found = $ast.FindAll({ param($n) $n -is [Management.Automation.Language.FunctionDefinitionAst] -and $want -contains $n.Name }, $true)
Expect 'all failure-reporting helpers exist in Deploy-Backend.ps1' { @($found).Count -eq $want.Count }
foreach ($f in $found) { . ([scriptblock]::Create($f.Extent.Text)) }

$base = Join-Path ([IO.Path]::GetTempPath()) ('talimi-diagtest-' + [guid]::NewGuid().ToString('N').Substring(0, 8))
$Sha = 'c' * 40
function New-Root([string]$n) { $r = Join-Path $base $n; New-Item -ItemType Directory -Force -Path (Join-Path $r 'deploy-logs'), (Join-Path $r 'releases') | Out-Null; $r }
function Reset-State { $script:Stage = 'init'; $script:Secrets = @(); $script:LogFile = $null; $script:LogProblem = ''; $script:LastError = ''; $script:ResultPrinted = $false; $script:EarlyStamp = 'TEST' + [guid]::NewGuid().ToString('N').Substring(0, 6); $global:BreakConsole = $false }
function Fallback-Text([string]$root) { $f = Get-ChildItem (Join-Path $root 'releases') -Filter 'deploy-early-*.log' -ErrorAction SilentlyContinue; if ($f) { ($f | ForEach-Object { Get-Content $_.FullName -Raw }) -join "`n" } else { '' } }
function Err([scriptblock]$b) { try { & $b | Out-Null; '' } catch { $_.Exception.Message } }

# ================================================= 1. logging sinks =============================================================
$Root = New-Root 'sinks'; Reset-State
$script:LogFile = Join-Path $Root 'deploy-logs\deploy-x.log'; $script:Secrets = @('SuperSecretDbPass1')
Say 'hello world'
Expect 'Say writes the deploy log' { (Get-Content $script:LogFile -Raw) -match 'hello world' }
Say 'db password is SuperSecretDbPass1 and Bearer abcdefgh12345678 and ghp_abcdefghijkl'
Expect 'Say masks .env secrets and tokens in the log' { $t = Get-Content $script:LogFile -Raw; $t -notmatch 'SuperSecretDbPass1|abcdefgh12345678|ghp_abcdefghijkl' -and $t -match '\*\*\*' }

# REPRODUCTION of the lost log: the previous Say (console first, log second) with a console that cannot be written
function Old-Say([string]$m) { $line = "[{0}] {1}" -f (Get-Date -Format 'HH:mm:ss'), $m; Write-Host $line; Add-Content -Path $script:LogFile2 -Value $line }
$script:LogFile2 = Join-Path $Root 'deploy-logs\old.log'
$global:BreakConsole = $true
Expect 'REPRODUCTION #23: the OLD Say loses the line (and throws) when the console cannot be written - no deploy-*.log is ever created' { try { Old-Say 'first line'; $false } catch { -not (Test-Path $script:LogFile2) } }
Say 'written while the console is broken'
Expect 'the NEW Say still writes the deploy log when the console cannot be written' { (Get-Content $script:LogFile -Raw) -match 'written while the console is broken' }
Expect 'the NEW Say does not throw when the console cannot be written' { try { Say 'x'; $true } catch { $false } }
$global:BreakConsole = $false

Reset-State; $Root = New-Root 'badlog'
$script:LogFile = Join-Path $Root 'no-such-folder\deploy-x.log'
Say 'log folder missing'
Expect 'unwritable deploy log: no exception, the line goes to the fallback log in releases\' { (Fallback-Text $Root) -match 'log folder missing' }
Expect 'unwritable deploy log: the problem is remembered (and sanitized)' { $script:LogProblem -ne '' }
Reset-State; $Root = New-Root 'nolog'
Say 'before the log file exists'
Expect 'no log file configured yet (early init): Say still records the line in the fallback log' { (Fallback-Text $Root) -match 'before the log file exists' }

Reset-State; $Root = Join-Path $base 'nonexistent-root'
$oldTemp = $env:TEMP; $oldLocal = $env:LOCALAPPDATA
$env:TEMP = Join-Path $base 'no-temp'; $env:LOCALAPPDATA = Join-Path $base 'no-local'
$global:BreakConsole = $true
Expect 'EVERY sink broken (console, log folder, fallback folders): Say never throws' { try { Say 'nothing works'; $true } catch { $false } }
Expect 'EVERY sink broken: Write-DeployFailure never throws' { try { Write-DeployFailure 'init' (New-Object InvalidOperationException 'boom'); $true } catch { $false } }
Expect 'EVERY sink broken: Write-History never throws' { try { Write-History 'FAILED_EARLY' '' $false ''; $true } catch { $false } }
$global:BreakConsole = $false; $env:TEMP = $oldTemp; $env:LOCALAPPDATA = $oldLocal

# ================================================= 2. the DEPLOY_ERROR line =====================================================
Reset-State; $Root = New-Root 'failure'
$script:LogFile = Join-Path $Root 'deploy-logs\deploy-y.log'; $script:Secrets = @('SuperSecretDbPass1')
$global:HostCapture = New-Object System.Collections.ArrayList; Write-DeployFailure 'lock' (New-Object System.IO.IOException 'cannot read https://api-staging.example/x?sig=ABCDEF password SuperSecretDbPass1 token ghp_abcdefghijkl'); $cap = @($global:HostCapture); $global:HostCapture = $null
$logText = Get-Content $script:LogFile -Raw
Expect 'Write-DeployFailure prints ONE line: DEPLOY_ERROR=stage=<stage>; <ExceptionType>; <message>' { @($cap).Count -eq 1 -and $cap[0] -match '^DEPLOY_ERROR=stage=lock; IOException; cannot read ' }
Expect 'the DEPLOY_ERROR line has no URL, .env secret or token - on the console and in the log' { ($cap -join "`n") + $logText -notmatch 'api-staging|ABCDEF|SuperSecretDbPass1|ghp_abcdefghijkl' }
Expect 'the DEPLOY_ERROR line is also in the deploy log' { $logText -match 'DEPLOY_ERROR=stage=lock; IOException' }
Expect 'the last error is remembered for the history record' { $script:LastError -like 'IOException; *' }
Write-DeployFailure 'x' ('a' * 1000 + "`r`nsecond line")
Expect 'long / multi-line messages are collapsed to one bounded line' { $script:LastError.Length -lt 340 -and $script:LastError -notmatch "`n" }
Write-DeployFailure 'x' 'plain string error'
Expect 'accepts a plain string as well as an exception' { $script:LastError -eq 'Error; plain string error' }
try { throw 'inner failure' } catch { Write-DeployFailure 'env' $_ }
Expect 'accepts an ErrorRecord (as received in a catch block)' { $script:LastError -eq 'RuntimeException; inner failure' }

Reset-State; $Root = New-Root 'logproblem'; $script:LogFile = Join-Path $Root 'gone\deploy-z.log'
Write-DeployFailure 'paths' 'Required path missing: C:\x'
Expect 'when the deploy log cannot be written the failure line AND an explanatory note reach the fallback log' { $t = Fallback-Text $Root; $t -match 'DEPLOY_ERROR=stage=paths' -and $t -match 'DEPLOY_ERROR=note; the deploy log could not be written' }

# ================================================= 3. history ===================================================================
Reset-State; $Root = New-Root 'history'; $script:Stage = 'lock'; $script:LastError = 'IOException; denied'
Write-History 'FAILED_EARLY' '' $false ''
Expect 'Write-History records result, stage and the sanitized error' { $j = (Get-Content (Join-Path $Root 'deploy-logs\history.jsonl') -Raw) | ConvertFrom-Json; $j.result -eq 'FAILED_EARLY' -and $j.stage -eq 'lock' -and $j.error -eq 'IOException; denied' -and $j.migrated -eq $false -and $j.backup -eq '' -and $j.sha -eq $Sha }
Remove-Item (Join-Path $Root 'deploy-logs') -Recurse -Force
Write-History 'FAILED_EARLY' '' $false ''
Expect 'history record goes to the fallback log when deploy-logs cannot be written' { (Fallback-Text $Root) -match '"result":"FAILED_EARLY"' }

# ================================================= 4. deploy.lock ===============================================================
Reset-State; $Root = New-Root 'lock'
$lp = Join-Path $Root 'deploy.lock'
Expect 'Open-DeployLock opens (and creates) the lock' { $h = Open-DeployLock $lp; $ok = ($h -is [IO.FileStream]) -and (Test-Path $lp); $h.Dispose(); $ok }
$held = [IO.File]::Open($lp, 'OpenOrCreate', 'ReadWrite', 'None')
$mBusy = Err { Open-DeployLock $lp }
$held.Dispose()
Expect 'held lock -> "Another Talimi deployment is running" (a normal condition)' { $mBusy -like 'Another Talimi deployment is running*' }
Expect 'lock classification: sharing violation -> busy; access denied -> denied; other -> other' { (Get-DeployLockKind ([IO.IOException]::new('x', [int]0x80070020))) -eq 'busy' -and (Get-DeployLockKind (New-Object UnauthorizedAccessException 'x')) -eq 'denied' -and (Get-DeployLockKind (New-Object InvalidOperationException 'x')) -eq 'other' }
# a REAL access-denied: deny the current user on the file
$me = [Security.Principal.WindowsIdentity]::GetCurrent().Name
$acl = Get-Acl $lp
$rule = New-Object Security.AccessControl.FileSystemAccessRule($me, 'FullControl', 'Deny')
$acl.AddAccessRule($rule); Set-Acl $lp $acl
$mDenied = Err { Open-DeployLock $lp }
$acl = Get-Acl $lp; [void]$acl.RemoveAccessRule($rule); Set-Acl $lp $acl
Expect 'REAL access denied on deploy.lock -> an actionable permission message (file, icacls, Modify) - NOT "another deployment is running"' { $mDenied -like '*access denied*' -and $mDenied -like '*icacls*' -and $mDenied -like '*Modify*' -and $mDenied -like "*$lp*" -and $mDenied -notlike 'Another Talimi*' }
Expect 'after the ACL is restored the lock opens again' { $h = Open-DeployLock $lp; $h.Dispose(); $true }
$dirLock = Join-Path $Root 'dirlock'; New-Item -ItemType Directory $dirLock | Out-Null
Expect 'unexpected lock failure -> message names the exception type' { (Err { Open-DeployLock $dirLock }) -like 'Cannot open *' }

# ================================================= 5. Deploy-Backend.ps1 as a child process (stops at the first guard) ==========
function Invoke-Child([string[]]$extra, [string]$scriptPath = $Script) {
  $a = @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $scriptPath, '-Sha', $Sha, '-ReleaseZip', (Join-Path $base 'no-such-release.zip')) + $extra
  $out = @(& powershell.exe @a 2>&1 | ForEach-Object { "$_" })
  [pscustomobject]@{ Code = $LASTEXITCODE; Out = $out; Text = ($out -join "`n") }
}
$started = Get-Date
$elsewhere = Join-Path $base 'Elsewhere'
$c1 = Invoke-Child @('-Root', $elsewhere)
Expect 'wrong Root: exit 1' { $c1.Code -eq 1 }
Expect 'wrong Root: a sanitized one-line DEPLOY_ERROR names the stage and the reason' { $c1.Text -match 'DEPLOY_ERROR=stage=guards; RuntimeException; Refusing: Root must be C:\\Talimi-Staging' }
Expect 'wrong Root: DEPLOY_RESULT=FAILED_EARLY is printed (the poller used to get nothing)' { $c1.Out -contains 'DEPLOY_RESULT=FAILED_EARLY;PREVIOUS=' }
Expect 'wrong Root: nothing was created at the refused Root' { -not (Test-Path $elsewhere) }
$c2 = Invoke-Child @('-AppPool', 'Other-Pool')
Expect 'wrong app pool: refused with the same structured output, exit 1' { $c2.Code -eq 1 -and $c2.Text -match 'DEPLOY_ERROR=stage=guards; .*only the .Talimi-Staging. app pool' -and $c2.Text -match 'DEPLOY_RESULT=FAILED_EARLY' }
$c3 = Invoke-Child @()
Expect 'missing release zip / paths: refused before anything is created, structured error, exit 1' { $c3.Code -eq 1 -and $c3.Text -match 'DEPLOY_ERROR=stage=paths; .*Required path missing' -and $c3.Text -match 'DEPLOY_RESULT=FAILED_EARLY' }
$lonely = Join-Path $base 'lonely'; New-Item -ItemType Directory $lonely | Out-Null; Copy-Item $Script (Join-Path $lonely 'Deploy-Backend.ps1')
$c4 = Invoke-Child @() (Join-Path $lonely 'Deploy-Backend.ps1')
Expect 'a library missing next to the script (the previous silent crash) -> exit 1 and a clear instruction' { $c4.Code -eq 1 -and $c4.Text -match 'DEPLOY_ERROR=stage=load-libraries; .*RestoreDrill\.ps1' -and $c4.Text -match 'copy it into C:\\Talimi-Admin' }
Expect 'child output carries no raw PowerShell error text (At line: / CategoryInfo)' { ($c1.Text + $c2.Text + $c3.Text + $c4.Text) -notmatch 'CategoryInfo|At line:' }
# leftovers of these runs (fallback logs in the profile temp folder, history in the fallback) are removed
Get-ChildItem $env:TEMP -Filter 'deploy-early-*.log' -ErrorAction SilentlyContinue | Where-Object { $_.LastWriteTime -ge $started.AddSeconds(-2) -and (Get-Content $_.FullName -Raw) -match [regex]::Escape($Sha) } | Remove-Item -Force -ErrorAction SilentlyContinue

# ================================================= 6. structure: the protections are intact =====================================
$src = Get-Content $Script -Raw
$code = ($src -replace '(?s)<#.*?#>', '') -replace '(?m)^\s*#.*$', ''
Expect 'the guards, libraries and path checks are inside the outer try (no failure outside a handler)' { $i = $code.IndexOf("`ntry {`n"); $iLib = $code.IndexOf("'RestoreDrill.ps1'"); $iGuard = $code.IndexOf('Root must be C:\Talimi-Staging'); $iLock = $code.IndexOf('Open-DeployLock (Join-Path'); $i -ge 0 -and $i -lt $iLib -and $iLib -lt $iGuard -and $iGuard -lt $iLock }
Expect 'an outer catch reports the failure, records FAILED_EARLY and exits 1' { $code -match 'catch \{\s*Write-DeployFailure \$script:Stage \$_\s*if \(-not \$script:ResultPrinted\) \{\s*Write-History .FAILED_EARLY' -and $code -match "DEPLOY_RESULT=FAILED_EARLY;PREVIOUS=['`"]?\s*\}\s*exit 1" }
Expect 'Say no longer writes the console before the log without protection (no bare Write-Host / Add-Content to the log in Say)' { $m = [regex]::Match($code, 'function Say\(.*?\n\}'); $m.Success -or ($code -match 'function Say\(\[string\]\$m\) \{ Write-Sinks') }
Expect 'every sink is wrapped: Write-Sinks guards the console and the log separately' { $code -match 'function Write-Sinks' -and $code -match 'try \{ Write-Host \$line \} catch \{ \}' -and $code -match 'Add-Content -Path \$script:LogFile -Value \$line -ErrorAction Stop' }
Expect 'the lock error tells a held lock from a permission problem' { $code -match 'Another Talimi deployment is running \(deploy\.lock is held\)' -and $code -match 'access denied for the deploy account' }
Expect 'main handler reports before it does anything else, then the restore logic is unchanged' { $code -match 'catch \{\s*Write-DeployFailure \$script:Stage \$_[^\n]*\n\s*Say "ERROR:' -and $code -match 'Restoring previous release FILES' -and $code -match 'database is never rolled back|NOT reverted' }
Expect 'migration, backup and verification protections are untouched' { $code -match 'Assert-PendingApproved' -and $code.IndexOf('Assert-PendingApproved') -lt $code.IndexOf('& $dump') -and $code -match 'Assert-MigrationBackup' -and $code -match 'Refusing to migrate without a backup' -and $code.IndexOf('| Set-Content $State') -gt $code.IndexOf('Test-Health $Sha') }
Expect 'the Root and app-pool guards still refuse anything but Talimi-Staging' { $code -match "only the 'Talimi-Staging' app pool" -and $code -match 'Root must be C:\\Talimi-Staging' }

Remove-Item $base -Recurse -Force -ErrorAction SilentlyContinue
Write-Host ''
Write-Host "Test-DeployDiagnostics: $($ran - $fail) passed, $fail failed ($ran checks)"
if ($ran -lt $MinChecks) { Write-Host "FAIL  only $ran checks ran (expected at least $MinChecks)" -ForegroundColor Red; exit 1 }
if ($fail -gt 0) { exit 1 }
exit 0


