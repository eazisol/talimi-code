<#
.SYNOPSIS
  OFFLINE-capable test of Get-PortableNode.ps1 (hash pinning, refusal paths, zip-slip, idempotence, no system-wide change).
  Uses only disposable folders under %TEMP% (talimi-nodetest-*). Needs the official archive: pass -Zip <node-v22.22.3-win-x64.zip>
  or let it download one into %TEMP% (internet). Never touches C:\Talimi-*, PATH, registry, IIS, services or CPA.
#>
param([string]$Zip = '')
$ErrorActionPreference = 'Stop'
$script = Join-Path $PSScriptRoot 'Get-PortableNode.ps1'
$base = Join-Path ([IO.Path]::GetTempPath()) ('talimi-nodetest-' + [guid]::NewGuid().ToString('N').Substring(0, 8))
New-Item -ItemType Directory -Path $base | Out-Null
$fail = 0; $ranAll = $false
function Expect([string]$name, [bool]$cond) { if ($cond) { Write-Host "PASS  $name" -ForegroundColor Green } else { Write-Host "FAIL  $name" -ForegroundColor Red; $script:fail++ } }
function Throws([scriptblock]$b) { try { & $b | Out-Null; $false } catch { $true } }
try {
  if (-not $Zip) {
    $Zip = Join-Path $base 'node-v22.22.3-win-x64.zip'
    Write-Host 'No -Zip given: downloading the official archive for the test ...'
    [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
    Invoke-WebRequest -Uri 'https://nodejs.org/dist/v22.22.3/node-v22.22.3-win-x64.zip' -OutFile $Zip -UseBasicParsing
  }
  $pathBefore = $env:PATH; $regBefore = (Get-ItemProperty 'HKCU:\Environment' -Name Path -ErrorAction SilentlyContinue).Path
  $psExe = (Get-Command powershell.exe).Source
  function Invoke-Get([string[]]$a) { $ErrorActionPreference = 'Continue'; $o = & $psExe -NoProfile -ExecutionPolicy Bypass -File $script @a 2>&1 | ForEach-Object { "$_" }; $code = $LASTEXITCODE; [pscustomobject]@{ Code = $code; Out = ($o -join "`n") } }     # child errors arrive on stderr: judge by exit code and text

  Write-Host "`n-- refusals --"
  $r = Invoke-Get @('-Destination', 'C:\Windows\Temp\node-evil', '-OfflineZip', $Zip)
  Expect 'a destination outside C:\Talimi-Staging\tools is refused (no system-wide install)' ($r.Code -ne 0 -and $r.Out -match 'Refusing destination' -and -not (Test-Path 'C:\Windows\Temp\node-evil'))
  $r = Invoke-Get @('-Destination', 'C:\Program Files\nodejs', '-OfflineZip', $Zip)
  Expect 'Program Files is refused' ($r.Code -ne 0 -and $r.Out -match 'Refusing destination')
  $bad = Join-Path $base 'tampered.zip'; Copy-Item $Zip $bad; $fs = [IO.File]::Open($bad, 'Append'); $fs.WriteByte(0); $fs.Close()
  $d1 = Join-Path $base 'dest-bad'
  $r = Invoke-Get @('-Destination', $d1, '-OfflineZip', $bad)
  Expect 'a tampered archive (one extra byte) fails the pinned SHA-256 and nothing is extracted' ($r.Code -ne 0 -and $r.Out -match 'SHA-256 mismatch' -and -not (Test-Path $d1))
  $r = Invoke-Get @('-Destination', (Join-Path $base 'dest-missing'), '-OfflineZip', (Join-Path $base 'does-not-exist.zip'))
  Expect 'a missing offline archive fails closed' ($r.Code -ne 0)

  Write-Host "`n-- zip-slip safety (helper only; a crafted archive would already fail the pinned hash) --"
  . $script -SelfTest
  Add-Type -AssemblyName System.IO.Compression.FileSystem
  $evil = Join-Path $base 'evil.zip'; $za = [IO.Compression.ZipFile]::Open($evil, 'Create'); $en = $za.CreateEntry('..\..\escaped.txt'); $sw = New-Object IO.StreamWriter($en.Open()); $sw.Write('x'); $sw.Dispose(); $za.Dispose()
  $stage = Join-Path $base 'stage'; New-Item -ItemType Directory $stage | Out-Null
  Expect 'an archive entry that escapes the destination is rejected before anything is written' ((Throws { Expand-ZipSafe $evil $stage }) -and -not (Test-Path (Join-Path $base 'escaped.txt')) -and @(Get-ChildItem $stage -Recurse).Count -eq 0)

  Write-Host "`n-- install, verify, reuse --"
  $dest = Join-Path $base 'tools\node'
  $r = Invoke-Get @('-Destination', $dest, '-OfflineZip', $Zip)
  $nodeExe = Join-Path $dest 'node.exe'
  Expect 'the genuine archive installs (hash equals the pinned value)' ($r.Code -eq 0 -and (Test-Path $nodeExe))
  Expect 'node.exe reports the pinned version' ((& $nodeExe --version) -eq 'v22.22.3')
  $m = Get-Content (Join-Path $dest 'node.verified.json') -Raw | ConvertFrom-Json
  Expect 'a verification record with the archive hash and the node.exe hash is written' ($m.archiveSha256 -eq '6c8d54f635feff4df76c2ca80f45332eb2ff57d25226edce36592e51a177ee33' -and $m.nodeExeSha256.Length -eq 64)
  $out = (& $nodeExe (Join-Path (Split-Path $PSScriptRoot -Parent) 'scripts\security-regression.mjs') 2>&1) -join "`n"
  Expect 'the portable runtime runs the Talimi security regression successfully' ($LASTEXITCODE -eq 0 -and $out -match 'Security regression: all checks passed')
  $r = Invoke-Get @('-Destination', $dest)          # no -OfflineZip: must reuse without any download
  Expect 'a second run reuses the verified runtime without downloading' ($r.Code -eq 0 -and $r.Out -match 'already installed and verified')
  $mk = Join-Path $dest 'node.verified.json'; $mj = Get-Content $mk -Raw | ConvertFrom-Json; $mj.nodeExeSha256 = ('0' * 64); $mj | ConvertTo-Json | Set-Content $mk -Encoding ascii     # models a node.exe that no longer matches its record
  $r = Invoke-Get @('-Destination', $dest)
  Expect 'a node.exe that does not match its verification record is refused (never silently reused)' ($r.Code -ne 0 -and $r.Out -match 'does not match its verification record')
  Expect 'no PATH or registry change was made by any run' ($env:PATH -eq $pathBefore -and (Get-ItemProperty 'HKCU:\Environment' -Name Path -ErrorAction SilentlyContinue).Path -eq $regBefore)
  $ranAll = $true
} catch { Write-Host ("FAIL  test aborted: " + ($_.Exception.Message -replace '\s+', ' ')) -ForegroundColor Red; $fail++ }
finally { Remove-Item -LiteralPath $base -Recurse -Force -ErrorAction SilentlyContinue }
if (-not $ranAll -and -not $fail) { Write-Host 'FAIL  the test did not run to completion' -ForegroundColor Red; $fail++ }
Write-Host ("`nPortable Node test: {0}" -f $(if ($fail) { "$fail FAILED" } else { 'all checks passed' }))
exit $(if ($fail) { 1 } else { 0 })
