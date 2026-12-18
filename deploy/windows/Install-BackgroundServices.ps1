<#
.SYNOPSIS
  Registers the Talimi queue worker, scheduler and (optionally) Reverb as Windows scheduled tasks under \Talimi.
  Tasks are registered DISABLED unless -Enable is passed; enabling runs safety gates first. Run as Administrator.
  -Enable still needs explicit owner approval after verification — do not enable by default or from deploy automation.
  Queue-Worker orphans: Run-QueueWorker.ps1 tracks its php child in $Root\queue-worker.pid and only stops that
  prior pid when it is THIS Root's queue:work — never unrelated php. This script does not start workers unless -Enable.
  Touches only Talimi tasks/folders. Never touches CPA.
.EXAMPLE
  $pw = Read-Host -AsSecureString
  .\Install-BackgroundServices.ps1 -WorkerPassword $pw                                    # install, disabled
  .\Install-BackgroundServices.ps1 -WorkerPassword $pw -Enable                            # owner-approved only
  .\Install-BackgroundServices.ps1 -WorkerPassword $pw -Enable -IncludeReverb -ApprovePaidProviders
#>
[CmdletBinding()]
param(
  [Parameter(Mandatory)][securestring]$WorkerPassword,
  [string]$WorkerUser = 'svc-talimi-worker',
  [string]$Root = 'C:\Talimi-Staging',
  [switch]$Enable, [switch]$IncludeReverb, [switch]$ApprovePaidProviders
)
$ErrorActionPreference = 'Stop'
if (-not ([Security.Principal.WindowsPrincipal][Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole('Administrators')) { throw 'Run as Administrator.' }
$backend = "$Root\source\backend"
$cfg = @{}
Get-Content "$backend\.env" | ForEach-Object { if ($_ -match '^\s*([A-Z0-9_]+)\s*=\s*(.*)$') { $cfg[$Matches[1]] = $Matches[2].Trim().Trim('"').Trim("'") } }

# Account + folder permissions are created by Setup-Server.ps1 (standard user; Modify only on storage,
# bootstrap\cache and Talimi logs; read-only elsewhere). This script changes NO ACLs.
if (-not (Get-LocalUser $WorkerUser -ErrorAction SilentlyContinue)) { throw "$WorkerUser missing - run Setup-Server.ps1 -Apply first." }
$plain = [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($WorkerPassword))

if ($Enable) {
  $pend = & "$Root\php83\php.exe" "$backend\artisan" migrate:status --no-interaction | Select-String '\bPending\b'
  if ($pend) { throw 'Pending migrations - refusing to enable background processing.' }
  if ($cfg['QUEUE_CONNECTION'] -ne 'database') { throw "QUEUE_CONNECTION must be 'database' (is '$($cfg['QUEUE_CONNECTION'])')." }
  $paid = @('GEMINI_API_KEY', 'OPENAI_API_KEY', 'TALIMI_EMAIL_API_KEY') | Where-Object { $cfg[$_] }
  if ($paid -and -not $ApprovePaidProviders) { throw "External provider keys are configured ($($paid -join ', ')). Enabling the queue lets users trigger paid calls. Re-run with -ApprovePaidProviders once approved." }
  if ($IncludeReverb) {
    $o = $cfg['REVERB_ALLOWED_ORIGINS']
    if (-not $o -or $o -match '\*') { throw 'Set REVERB_ALLOWED_ORIGINS=https://staging.talimi.co in .env first (wildcard or empty is not allowed).' }
    if (-not $cfg['REVERB_APP_KEY'] -or -not $cfg['REVERB_APP_SECRET']) { throw 'REVERB_APP_ID/KEY/SECRET are not set.' }
  }
}

function Register-TalimiTask($name, $script, $trigger, $settings) {
  $a = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument "-NoProfile -ExecutionPolicy Bypass -File `"$Root\source\deploy\windows\$script`" -Root `"$Root`""
  Register-ScheduledTask -TaskPath '\Talimi\' -TaskName $name -Action $a -Trigger $trigger -Settings $settings -User $WorkerUser -Password $plain -RunLevel Limited -Force | Out-Null
  if ($Enable) { Enable-ScheduledTask -TaskPath '\Talimi\' -TaskName $name | Out-Null } else { Disable-ScheduledTask -TaskPath '\Talimi\' -TaskName $name | Out-Null }
}
$svcSettings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -RestartCount 999 -RestartInterval (New-TimeSpan -Minutes 1) -ExecutionTimeLimit ([TimeSpan]::Zero) -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
$tickSettings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 5) -StartWhenAvailable
$every = New-ScheduledTaskTrigger -Once -At (Get-Date) -RepetitionInterval (New-TimeSpan -Minutes 1)
Register-TalimiTask 'Scheduler' 'Run-Scheduler.ps1' $every $tickSettings
# startup + every 10 min as a watchdog (IgnoreNew makes the repeat a no-op while the supervisor is alive)
$boot = @((New-ScheduledTaskTrigger -AtStartup), (New-ScheduledTaskTrigger -Once -At (Get-Date) -RepetitionInterval (New-TimeSpan -Minutes 10)))
Register-TalimiTask 'Queue-Worker' 'Run-QueueWorker.ps1' $boot $svcSettings
if ($IncludeReverb) { Register-TalimiTask 'Reverb' 'Run-Reverb.ps1' $boot $svcSettings }
Remove-Item "$Root\services.stop" -ErrorAction SilentlyContinue
if ($Enable) { New-Item -ItemType File -Force "$Root\services.enabled" | Out-Null; Get-ScheduledTask -TaskPath '\Talimi\' | Where-Object TaskName -ne 'Recycle-Staging-Pool' | Start-ScheduledTask }
else { Write-Host 'Registered DISABLED. Verify, then re-run with -Enable.' }
