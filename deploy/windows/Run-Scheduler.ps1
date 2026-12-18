# One scheduler tick. Triggered every minute by scheduled task \Talimi\Scheduler (MultipleInstances=IgnoreNew).
param([string]$Root = 'C:\Talimi-Staging')
if (Test-Path "$Root\services.stop") { exit 0 }
$log = "$Root\logs\scheduler.log"
if ((Test-Path $log) -and (Get-Item $log).Length -gt 10MB) { Move-Item $log "$log.1" -Force }
$out = & "$Root\php83\php.exe" "$Root\source\backend\artisan" schedule:run --no-interaction 2>&1
if ($LASTEXITCODE -ne 0) { Add-Content $log ("[{0}] FAILED {1}`n{2}" -f (Get-Date -Format s), $LASTEXITCODE, ($out -join "`n")) }
exit $LASTEXITCODE
