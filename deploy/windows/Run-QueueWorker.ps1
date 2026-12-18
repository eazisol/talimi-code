# Supervised Laravel queue worker for Windows (no PCNTL). Started by scheduled task \Talimi\Queue-Worker.
# - Single instance (exclusive lock + task MultipleInstances=IgnoreNew).
# - Waits until no migrations are pending, so jobs never run on a half-migrated schema.
# - Worker recycles itself (--max-time) and is hard-killed if it exceeds max-time + 2000s, because
#   Laravel's --timeout needs PCNTL and is NOT enforced on Windows. Jobs carry tries=3.
# - retry_after vs --timeout: DB_QUEUE_RETRY_AFTER (default 2000s) MUST stay greater than this
#   script's --timeout=1800 (and ProcessLectureJob's $timeout). If retry_after <= timeout, a
#   long job can be released to another worker while still running. Keep retry_after > timeout.
# - Orphan php child: if the scheduled task/supervisor stops, the php queue:work child can
#   survive. This script writes $Root\queue-worker.pid and, on start, only stops that prior
#   pid when its command line is THIS Root's php running queue:work — never unrelated php.
# - Tasks stay DISABLED by default (Install-BackgroundServices.ps1 without -Enable). Passing
#   -Enable still needs explicit owner approval after verification; do not enable from here.
# - Stops cleanly when C:\Talimi-Staging\services.stop exists.
param([string]$Root = 'C:\Talimi-Staging')
$ErrorActionPreference = 'Continue'
$backend = "$Root\source\backend"; $php = "$Root\php83\php.exe"; $log = "$Root\logs\queue.log"
$pidFile = "$Root\queue-worker.pid"
if ((Test-Path $log) -and (Get-Item $log).Length -gt 20MB) { Move-Item $log "$log.1" -Force }
$lock = $null
try { $lock = [IO.File]::Open("$Root\queue.lock", 'OpenOrCreate', 'ReadWrite', 'None') } catch { exit 0 }
function L($m) { Add-Content $log ("[{0}] {1}" -f (Get-Date -Format s), $m) }

# True only for the PID we previously recorded when it is still our Talimi queue:work child.
function Test-IsOwnTalimiQueueWorker([int]$ProcessId) {
  $proc = Get-CimInstance Win32_Process -Filter "ProcessId=$ProcessId" -ErrorAction SilentlyContinue
  if (-not $proc -or $proc.Name -ne 'php.exe') { return $false }
  $cmd = [string]$proc.CommandLine
  if (-not $cmd -or ($cmd -notlike '*queue:work*')) { return $false }
  $exe = [string]$proc.ExecutablePath
  if ($exe -and ($exe -like "$Root\*")) { return $true }
  # Fallback when ExecutablePath is unavailable: CommandLine must reference this Root.
  if ($cmd -like "*$Root*" -and $cmd -like '*queue:work*') { return $true }
  return $false
}

function Clear-WorkerPidFile([int]$ExpectId = 0) {
  if (-not (Test-Path -LiteralPath $pidFile)) { return }
  if ($ExpectId -gt 0) {
    $raw = (Get-Content -LiteralPath $pidFile -ErrorAction SilentlyContinue | Select-Object -First 1)
    $cur = 0; [void][int]::TryParse(("$raw").Trim(), [ref]$cur)
    if ($cur -ne $ExpectId) { return }
  }
  Remove-Item -LiteralPath $pidFile -Force -ErrorAction SilentlyContinue
}

# Reclaim only our own orphaned worker from a prior supervisor death. Never touch other php.
function Stop-OwnOrphanQueueWorker {
  if (-not (Test-Path -LiteralPath $pidFile)) { return }
  $raw = (Get-Content -LiteralPath $pidFile -ErrorAction SilentlyContinue | Select-Object -First 1)
  $oldId = 0
  if (-not [int]::TryParse(("$raw").Trim(), [ref]$oldId) -or $oldId -le 0) {
    Clear-WorkerPidFile; return
  }
  $alive = Get-Process -Id $oldId -ErrorAction SilentlyContinue
  if (-not $alive) { Clear-WorkerPidFile; return }
  if (-not (Test-IsOwnTalimiQueueWorker $oldId)) {
    L "pid file $oldId is not our Talimi queue:work - refusing to kill; clearing stale pid file"
    Clear-WorkerPidFile
    return
  }
  L "orphan own queue:work pid $oldId still alive - stopping before start"
  & taskkill.exe /PID $oldId /T /F 2>$null | Out-Null
  Start-Sleep -Seconds 1
  Clear-WorkerPidFile
}

L 'supervisor start'
Stop-OwnOrphanQueueWorker
while (-not (Test-Path "$Root\services.stop")) {
  $pending = & $php "$backend\artisan" migrate:status --no-interaction 2>&1 | Select-String '\bPending\b'
  if ($pending) { L 'migrations pending - not starting worker'; Start-Sleep 30; continue }
  Stop-OwnOrphanQueueWorker
  $p = Start-Process $php -ArgumentList @('artisan', 'queue:work', 'database', '--queue=default', '--tries=3', '--timeout=1800', '--sleep=3', '--max-time=3600', '--max-jobs=200', '--no-interaction') `
        -WorkingDirectory $backend -PassThru -WindowStyle Hidden -RedirectStandardOutput "$Root\logs\queue-worker.out" -RedirectStandardError "$Root\logs\queue-worker.err"
  Set-Content -LiteralPath $pidFile -Value $p.Id -Encoding ASCII -Force
  L "worker pid $($p.Id) started"
  if (-not $p.WaitForExit((3600 + 2000) * 1000)) { L "worker $($p.Id) exceeded hard limit - killing"; & taskkill.exe /PID $p.Id /T /F | Out-Null }
  L "worker exited code $($p.ExitCode)"
  Clear-WorkerPidFile $p.Id
  Start-Sleep 5
}
L 'supervisor stop (services.stop present)'
Clear-WorkerPidFile
