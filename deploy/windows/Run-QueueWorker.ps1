# Supervised Laravel queue worker for Windows (no PCNTL). Started by scheduled task \Talimi\Queue-Worker.
# - Single instance (exclusive lock + task MultipleInstances=IgnoreNew).
# - Waits until no migrations are pending, so jobs never run on a half-migrated schema.
# - Worker recycles itself (--max-time) and is hard-killed if it exceeds max-time + 2000s, because
#   Laravel's --timeout needs PCNTL and is NOT enforced on Windows. Jobs carry tries=3 and retry_after=2000.
# - Stops cleanly when C:\Talimi-Staging\services.stop exists.
param([string]$Root = 'C:\Talimi-Staging')
$ErrorActionPreference = 'Continue'
$backend = "$Root\source\backend"; $php = "$Root\php83\php.exe"; $log = "$Root\logs\queue.log"
if ((Test-Path $log) -and (Get-Item $log).Length -gt 20MB) { Move-Item $log "$log.1" -Force }
$lock = $null
try { $lock = [IO.File]::Open("$Root\queue.lock", 'OpenOrCreate', 'ReadWrite', 'None') } catch { exit 0 }
function L($m) { Add-Content $log ("[{0}] {1}" -f (Get-Date -Format s), $m) }
L 'supervisor start'
while (-not (Test-Path "$Root\services.stop")) {
  $pending = & $php "$backend\artisan" migrate:status --no-interaction 2>&1 | Select-String '\bPending\b'
  if ($pending) { L 'migrations pending - not starting worker'; Start-Sleep 30; continue }
  $p = Start-Process $php -ArgumentList @('artisan', 'queue:work', 'database', '--queue=default', '--tries=3', '--timeout=1800', '--sleep=3', '--max-time=3600', '--max-jobs=200', '--no-interaction') `
        -WorkingDirectory $backend -PassThru -WindowStyle Hidden -RedirectStandardOutput "$Root\logs\queue-worker.out" -RedirectStandardError "$Root\logs\queue-worker.err"
  L "worker pid $($p.Id) started"
  if (-not $p.WaitForExit((3600 + 2000) * 1000)) { L "worker $($p.Id) exceeded hard limit - killing"; & taskkill.exe /PID $p.Id /T /F | Out-Null }
  L "worker exited code $($p.ExitCode)"
  Start-Sleep 5
}
L 'supervisor stop (services.stop present)'
