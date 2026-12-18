<#
.SYNOPSIS
  READ-ONLY resource measurement for the shared Talimi / NOA (CPA) Windows server.
.DESCRIPTION
  Samples CPU, memory, disk, network, IIS worker processes (per application pool), PHP / queue / FFmpeg / MySQL
  processes and the IIS request queue for a number of minutes, then writes ONE JSON file and ONE CSV file.
  It changes nothing: no service, pool, site, ACL, file or setting is touched, nothing is started or stopped,
  and no application URL is requested. It never reads files inside any web root (only process, counter and
  disk-space information), so it cannot read NOA data or any .env file.
  Run it as an Administrator (needed to read other users' process counters). It adds about 1-2 % of one CPU.
  Choose a window that includes a normal busy period and, if possible, one lecture upload/processing run.
.PARAMETER Minutes   Sampling length, default 30 (minimum 5, maximum 240).
.PARAMETER IntervalSeconds   Sample interval, default 15 (minimum 5).
.PARAMETER OutDir    Where the two result files go, default .\capacity-<timestamp> (created if missing).
#>
[CmdletBinding()]
param(
  [ValidateRange(5,240)][int]$Minutes = 30,
  [ValidateRange(5,300)][int]$IntervalSeconds = 15,
  [string]$OutDir = ''
)
Set-StrictMode -Version 2
$ErrorActionPreference = 'Stop'
if (-not $OutDir) { $OutDir = Join-Path (Get-Location) ('capacity-' + (Get-Date -Format 'yyyyMMdd-HHmmss')) }
New-Item -ItemType Directory -Force -Path $OutDir | Out-Null

$os   = Get-CimInstance Win32_OperatingSystem
$cs   = Get-CimInstance Win32_ComputerSystem
$cpu  = Get-CimInstance Win32_Processor
$static = [ordered]@{
  host            = $env:COMPUTERNAME
  os              = $os.Caption + ' ' + $os.Version
  logical_cpus    = ($cpu | Measure-Object NumberOfLogicalProcessors -Sum).Sum
  cpu_name        = ($cpu | Select-Object -First 1).Name
  ram_gb          = [math]::Round($cs.TotalPhysicalMemory / 1GB, 1)
  pagefile_gb     = [math]::Round((Get-CimInstance Win32_PageFileUsage | Measure-Object AllocatedBaseSize -Sum).Sum / 1KB, 1)
  uptime_hours    = [math]::Round(((Get-Date) - $os.LastBootUpTime).TotalHours, 1)
  disks           = @(Get-CimInstance Win32_LogicalDisk -Filter 'DriveType=3' | ForEach-Object {
                      [ordered]@{ drive = $_.DeviceID; size_gb = [math]::Round($_.Size/1GB,1); free_gb = [math]::Round($_.FreeSpace/1GB,1) } })
}

# IIS application pool name for each w3wp (parsed from the command line: "-ap <pool>"), process names only.
function Get-PoolName($cmd) { if ($cmd -match '-ap\s+"?([^"\s]+)"?') { $Matches[1] } else { '?' } }
$watch = 'w3wp','php','php-cgi','php-fpm','ffmpeg','ffprobe','mysqld','mariadbd','node','sqlservr','php-win'

$samples = New-Object System.Collections.Generic.List[object]
$counters = '\Processor(_Total)\% Processor Time','\Memory\Available MBytes','\Memory\% Committed Bytes In Use',
            '\PhysicalDisk(_Total)\% Disk Time','\PhysicalDisk(_Total)\Avg. Disk Queue Length',
            '\Network Interface(*)\Bytes Total/sec','\System\Processor Queue Length'
$iis = $null
try { $null = Get-Counter '\HTTP Service Request Queues(*)\CurrentQueueSize' -ErrorAction Stop; $iis = $true } catch { $iis = $false }

$end = (Get-Date).AddMinutes($Minutes)
Write-Host "Sampling every $IntervalSeconds s for $Minutes min. Read-only. Output: $OutDir"
while ((Get-Date) -lt $end) {
  $c = Get-Counter -Counter $counters -ErrorAction SilentlyContinue
  $v = @{}; foreach ($s in $c.CounterSamples) { $v[$s.Path] = $s.CookedValue }
  $get = { param($frag) ($v.GetEnumerator() | Where-Object { $_.Key -like "*$frag*" } | Measure-Object Value -Sum).Sum }
  $procs = Get-CimInstance Win32_Process | Where-Object { $watch -contains ($_.Name -replace '\.exe$','').ToLower() }
  $byName = $procs | Group-Object { ($_.Name -replace '\.exe$','').ToLower() + $(if ($_.Name -like 'w3wp*') { ':' + (Get-PoolName $_.CommandLine) } else { '' }) } | ForEach-Object {
      [ordered]@{ name = $_.Name; count = $_.Count; working_set_mb = [math]::Round(($_.Group | Measure-Object WorkingSetSize -Sum).Sum / 1MB, 0) } }
  $q = $null
  if ($iis) { try { $q = (Get-Counter '\HTTP Service Request Queues(*)\CurrentQueueSize' -ErrorAction Stop).CounterSamples | ForEach-Object { [ordered]@{ queue = $_.InstanceName; size = $_.CookedValue } } } catch {} }
  $samples.Add([ordered]@{
    t                  = (Get-Date).ToString('s')
    cpu_pct            = [math]::Round((& $get 'processor(_total)\% processor time'), 1)
    cpu_queue          = [math]::Round((& $get 'processor queue length'), 1)
    mem_available_mb   = [math]::Round((& $get 'available mbytes'), 0)
    mem_committed_pct  = [math]::Round((& $get '% committed bytes'), 1)
    disk_busy_pct      = [math]::Round((& $get '% disk time'), 1)
    disk_queue         = [math]::Round((& $get 'avg. disk queue'), 2)
    net_bytes_sec      = [math]::Round((& $get 'bytes total/sec'), 0)
    processes          = @($byName)
    http_queues        = $q
  })
  Start-Sleep -Seconds $IntervalSeconds
}

function Stat($name) {
  $x = @($samples | ForEach-Object { $_[$name] }) | Sort-Object
  if (-not $x.Count) { return $null }
  [ordered]@{ min = $x[0]; avg = [math]::Round(($x | Measure-Object -Average).Average, 1); p95 = $x[[math]::Min($x.Count-1, [math]::Floor($x.Count*0.95))]; max = $x[-1] }
}
$summary = [ordered]@{
  cpu_pct = Stat 'cpu_pct'; cpu_queue = Stat 'cpu_queue'; mem_available_mb = Stat 'mem_available_mb'
  mem_committed_pct = Stat 'mem_committed_pct'; disk_busy_pct = Stat 'disk_busy_pct'; disk_queue = Stat 'disk_queue'; net_bytes_sec = Stat 'net_bytes_sec'
}
$result = [ordered]@{ taken = (Get-Date).ToString('s'); minutes = $Minutes; interval_seconds = $IntervalSeconds; static = $static; summary = $summary; samples = $samples }
$result | ConvertTo-Json -Depth 8 | Set-Content -Path (Join-Path $OutDir 'capacity.json') -Encoding UTF8
$samples | ForEach-Object { [pscustomobject]@{ t=$_.t; cpu_pct=$_.cpu_pct; cpu_queue=$_.cpu_queue; mem_available_mb=$_.mem_available_mb; mem_committed_pct=$_.mem_committed_pct; disk_busy_pct=$_.disk_busy_pct; disk_queue=$_.disk_queue; net_bytes_sec=$_.net_bytes_sec } } |
  Export-Csv -Path (Join-Path $OutDir 'capacity.csv') -NoTypeInformation -Encoding UTF8
Write-Host "Done. Files: $(Join-Path $OutDir 'capacity.json') and capacity.csv. Nothing was changed on this server."
