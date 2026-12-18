# Runs as SYSTEM via scheduled task \Talimi\Recycle-Staging-Pool. Deliberately takes NO parameters:
# it can recycle exactly one app pool, so the deploy user cannot use it to touch CPA or anything else.
# Installed by Setup-Server.ps1 into C:\Talimi-Admin (not writable by the deploy user).
Import-Module WebAdministration
$pool = 'Talimi-Staging'
if ((Get-WebAppPoolState -Name $pool).Value -eq 'Stopped') { Start-WebAppPool -Name $pool } else { Restart-WebAppPool -Name $pool }
Start-Sleep -Seconds 3
if ((Get-WebAppPoolState -Name $pool).Value -ne 'Started') { exit 1 }
exit 0
