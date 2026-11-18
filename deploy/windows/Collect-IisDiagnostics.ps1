<#
.SYNOPSIS
  READ-ONLY diagnostics for the Talimi-Staging pool: pool state and failure/processModel settings, worker processes, System/Application
  events from WAS/W3SVC/IIS/FastCGI/Application Error, and the HTTPERR tail. Changes nothing, starts nothing, touches no other pool or site.
.DESCRIPTION
  Use it after a failed Harden-TalimiPool.ps1 -Apply to find WHY WAS stopped the pool (typically Rapid-Fail Protection after repeated worker crashes,
  event ids 5002/5009/5010/5011/5057/5059 from WAS). Output goes to the console and, with -OutFile, to a file (default: none).
.EXAMPLE
  .\Collect-IisDiagnostics.ps1 -SinceMinutes 240 -OutFile C:\Talimi-Admin\iis-backup\diag.txt
#>
[CmdletBinding()]
param(
  [ValidateSet('Talimi-Staging')][string]$Pool = 'Talimi-Staging',
  [ValidateRange(5, 2880)][int]$SinceMinutes = 120,
  [string]$OutFile = ''
)
$ErrorActionPreference = 'Stop'
. "$PSScriptRoot\IisHardening.ps1"
$text = Get-IisDiagnostics $Pool $SinceMinutes
Write-Host $text
if ($OutFile) { Set-Content -LiteralPath $OutFile -Value $text -Encoding ascii; Write-Host "Saved to $OutFile" }
