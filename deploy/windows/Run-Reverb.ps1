# Supervised Laravel Reverb (WebSocket) server. Binds to localhost only; TLS/wss is terminated by IIS (reverse proxy).
param([string]$Root = 'C:\Talimi-Staging', [int]$Port = 8081)
$backend = "$Root\source\backend"; $php = "$Root\php83\php.exe"; $log = "$Root\logs\reverb.log"
$lock = $null
try { $lock = [IO.File]::Open("$Root\reverb.lock", 'OpenOrCreate', 'ReadWrite', 'None') } catch { exit 0 }
function L($m) { Add-Content $log ("[{0}] {1}" -f (Get-Date -Format s), $m) }
while (-not (Test-Path "$Root\services.stop")) {
  $p = Start-Process $php -ArgumentList @('artisan', 'reverb:start', '--host=127.0.0.1', "--port=$Port", '--no-interaction') -WorkingDirectory $backend -PassThru -WindowStyle Hidden `
        -RedirectStandardOutput "$Root\logs\reverb.out" -RedirectStandardError "$Root\logs\reverb.err"
  L "reverb pid $($p.Id) on 127.0.0.1:$Port"
  $p.WaitForExit(); L "reverb exited code $($p.ExitCode)"; Start-Sleep 5
}
