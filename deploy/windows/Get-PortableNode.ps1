<#
.SYNOPSIS
  Provides a PORTABLE, VERIFIED Node.js runtime for the Talimi security regression on the VPS, without installing anything system-wide.
  Talimi-only: files go to C:\Talimi-Staging\tools\node. No installer, no PATH change, no registry change, no service, no IIS or CPA involvement.

.DESCRIPTION
  * Pinned version and SHA-256 (v22.22.3, win-x64 zip). The archive hash must equal the pinned value in this script AND the entry in the official
    SHASUMS256.txt downloaded from nodejs.org (the same value was computed independently when this script was written). Any mismatch deletes the
    download and stops; nothing is extracted.
  * Extraction is zip-slip safe (every entry must stay under the destination).
  * -OfflineZip <file> verifies and uses an archive you copied to the server yourself (no internet needed).
  * Idempotent: an existing verified runtime (marker file + node.exe reporting the pinned version) is reused without downloading.
  * Dry run by default? No: it only writes under the destination, which is refused unless it is inside C:\Talimi-Staging\tools.
  Trust note: the hash is pinned in this repository (reviewed by the owner); the SHASUMS256.txt PGP signature is not verified here.

.EXAMPLE
  .\Get-PortableNode.ps1                              # download, verify, extract to C:\Talimi-Staging\tools\node
  .\Get-PortableNode.ps1 -OfflineZip D:\node-v22.22.3-win-x64.zip
  & 'C:\Talimi-Staging\tools\node\node.exe' ..\scripts\security-regression.mjs
#>
[CmdletBinding()]
param(
  [string]$Destination = 'C:\Talimi-Staging\tools\node',
  [string]$OfflineZip = '',
  [switch]$SelfTest
)
$ErrorActionPreference = 'Stop'
$Version = 'v22.22.3'
$ArchiveName = "node-$Version-win-x64.zip"
$PinnedSha256 = '6c8d54f635feff4df76c2ca80f45332eb2ff57d25226edce36592e51a177ee33'
$BaseUrl = "https://nodejs.org/dist/$Version"
$AllowedRoots = @('C:\Talimi-Staging\tools')

function Test-DestinationAllowed([string]$Path) {
  $full = [IO.Path]::GetFullPath($Path).TrimEnd([char]92)
  foreach ($r in $AllowedRoots) { if ($full -ieq $r -or $full.StartsWith($r + [char]92, [StringComparison]::OrdinalIgnoreCase)) { return $true } }
  # test hook: a disposable folder created by Test-PortableNode.ps1 under %TEMP%
  $tmp = [IO.Path]::GetFullPath([IO.Path]::GetTempPath()).TrimEnd([char]92)
  if ($full.StartsWith($tmp + [char]92, [StringComparison]::OrdinalIgnoreCase) -and ($full.Substring($tmp.Length + 1).Split([char]92)[0] -like 'talimi-nodetest-*')) { return $true }
  $false
}
function Get-FileSha256([string]$Path) { (Get-FileHash -LiteralPath $Path -Algorithm SHA256).Hash.ToLowerInvariant() }
# Zip-slip safe extraction: every entry must resolve inside $Dest.
function Expand-ZipSafe([string]$Zip, [string]$Dest) {
  Add-Type -AssemblyName System.IO.Compression.FileSystem
  $destFull = [IO.Path]::GetFullPath($Dest).TrimEnd([char]92) + [char]92
  $za = [IO.Compression.ZipFile]::OpenRead($Zip)
  try {
    foreach ($e in $za.Entries) {
      $target = [IO.Path]::GetFullPath((Join-Path $Dest $e.FullName))
      if (-not $target.StartsWith($destFull, [StringComparison]::OrdinalIgnoreCase)) { throw "Unsafe archive entry (path traversal): $($e.FullName)" }
    }
    foreach ($e in $za.Entries) {
      $target = [IO.Path]::GetFullPath((Join-Path $Dest $e.FullName))
      if ($e.FullName.EndsWith('/') -or $e.FullName.EndsWith('\')) { New-Item -ItemType Directory -Force -Path $target | Out-Null }
      else { New-Item -ItemType Directory -Force -Path (Split-Path $target -Parent) | Out-Null; [IO.Compression.ZipFileExtensions]::ExtractToFile($e, $target, $true) }
    }
  } finally { $za.Dispose() }
}
if ($SelfTest) { return }       # lets Test-PortableNode.ps1 dot-source the helpers above without running the install

if (-not (Test-DestinationAllowed $Destination)) { throw "Refusing destination '$Destination': only C:\Talimi-Staging\tools\... is allowed (no system-wide install, nothing outside Talimi)." }
$nodeExe = Join-Path $Destination 'node.exe'; $marker = Join-Path $Destination 'node.verified.json'

# idempotent reuse
if ((Test-Path -LiteralPath $nodeExe) -and (Test-Path -LiteralPath $marker)) {
  $m = Get-Content -LiteralPath $marker -Raw | ConvertFrom-Json
  if ($m.version -eq $Version -and $m.archiveSha256 -eq $PinnedSha256 -and (Get-FileSha256 $nodeExe) -eq $m.nodeExeSha256 -and (& $nodeExe --version) -eq $Version) {
    Write-Host "Portable Node $Version already installed and verified: $nodeExe" -ForegroundColor Green; $nodeExe; return
  }
  throw "Existing runtime in $Destination does not match its verification record. Remove that folder yourself (it is Talimi-only) and re-run."
}

$work = Join-Path ([IO.Path]::GetTempPath()) ('talimi-nodeget-' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $work | Out-Null
try {
  $zip = Join-Path $work $ArchiveName
  if ($OfflineZip) { if (-not (Test-Path -LiteralPath $OfflineZip)) { throw "OfflineZip not found: $OfflineZip" }; Copy-Item -LiteralPath $OfflineZip -Destination $zip }
  else {
    [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
    Write-Host "Downloading $BaseUrl/$ArchiveName ..."
    Invoke-WebRequest -Uri "$BaseUrl/$ArchiveName" -OutFile $zip -UseBasicParsing
  }
  $actual = Get-FileSha256 $zip
  if ($actual -ne $PinnedSha256) { throw "SHA-256 mismatch: archive is $actual, pinned value is $PinnedSha256. Nothing was extracted." }
  if (-not $OfflineZip) {                                                  # second, independent source of truth: the official checksum list
    $sums = Join-Path $work 'SHASUMS256.txt'; Invoke-WebRequest -Uri "$BaseUrl/SHASUMS256.txt" -OutFile $sums -UseBasicParsing
    $line = @(Get-Content -LiteralPath $sums | Where-Object { $_ -match ([regex]::Escape($ArchiveName) + '$') })
    if ($line.Count -ne 1 -or ($line[0] -split '\s+')[0].ToLowerInvariant() -ne $actual) { throw 'The official SHASUMS256.txt does not list the same hash for this archive. Nothing was extracted.' }
  }
  $stage = Join-Path $work 'stage'; New-Item -ItemType Directory -Path $stage | Out-Null
  Expand-ZipSafe $zip $stage
  $inner = Join-Path $stage "node-$Version-win-x64"
  if (-not (Test-Path -LiteralPath (Join-Path $inner 'node.exe'))) { throw 'The archive does not contain node.exe where expected.' }
  if (Test-Path -LiteralPath $Destination) { if (@(Get-ChildItem -LiteralPath $Destination -Force).Count) { throw "Destination $Destination exists and is not empty." } } else { New-Item -ItemType Directory -Force -Path (Split-Path $Destination -Parent) | Out-Null }
  Move-Item -LiteralPath $inner -Destination $Destination
  $reported = (& $nodeExe --version)
  if ($reported -ne $Version) { throw "node.exe reports '$reported', expected $Version." }
  [ordered]@{ version = $Version; archiveSha256 = $actual; nodeExeSha256 = (Get-FileSha256 $nodeExe); verifiedAt = (Get-Date -Format s); source = $(if ($OfflineZip) { 'offline zip' } else { $BaseUrl }) } | ConvertTo-Json | Set-Content -LiteralPath $marker -Encoding ascii
  Write-Host "Portable Node $Version verified and installed (Talimi-only): $nodeExe" -ForegroundColor Green
  $nodeExe
} finally { Remove-Item -LiteralPath $work -Recurse -Force -ErrorAction SilentlyContinue }
