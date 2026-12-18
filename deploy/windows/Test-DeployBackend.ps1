<#
.SYNOPSIS
  OFFLINE test of the file-sync part of Deploy-Backend.ps1 (the real Sync-Release / link functions are extracted from the script
  with the PowerShell AST and run against a disposable tree under %TEMP%). Never touches C:\Talimi-*, IIS, services, CPA or a database.

.DESCRIPTION
  Guards the defect found in the Phase-2 review: with the original flags `robocopy /MIR ... /XD storage` a deploy would purge the
  Laravel `public\storage` junction AND delete the real uploads behind it (verified here as a negative control). The script now
  excludes the exact link path, stops on any other reparse point, and verifies the link and its target after the sync.
#>
$ErrorActionPreference = 'Stop'
$script = Join-Path $PSScriptRoot 'Deploy-Backend.ps1'
$ast = [System.Management.Automation.Language.Parser]::ParseFile($script, [ref]$null, [ref]$null)
$need = 'Get-ReparsePaths', 'Get-LinkTargetFull', 'Assert-OnlyStorageLink', 'Sync-Release'
$defs = $ast.FindAll({ param($n) $n -is [System.Management.Automation.Language.FunctionDefinitionAst] -and $need -contains $n.Name }, $true)
if ($defs.Count -ne $need.Count) { throw "Could not find all functions in Deploy-Backend.ps1 (found $($defs.Count)/$($need.Count))" }
$assign = $ast.FindAll({ param($n) $n -is [System.Management.Automation.Language.AssignmentStatementAst] -and $n.Left.Extent.Text -in '$StorageLink', '$StorageTarget' }, $true)
$fail = 0
function Expect([string]$name, [bool]$cond) { if ($cond) { Write-Host "PASS  $name" -ForegroundColor Green } else { Write-Host "FAIL  $name" -ForegroundColor Red; $script:fail++ } }
function Throws([scriptblock]$b) { try { & $b | Out-Null; $false } catch { $true } }
function Is-Link([string]$p) { (Test-Path -LiteralPath $p) -and [bool]((Get-Item -LiteralPath $p -Force).Attributes -band [IO.FileAttributes]::ReparsePoint) }
function Remove-Link([string]$p) { if (Test-Path -LiteralPath $p) { cmd /c "rmdir `"$p`"" | Out-Null } }

function New-Case([string]$name, [switch]$WithLink) {
  $base = Join-Path ([IO.Path]::GetTempPath()) ("talimi-acltest-deploy-$name-" + [guid]::NewGuid().ToString('N').Substring(0, 8))
  $live = "$base\live"; $rel = "$base\release"
  New-Item -ItemType Directory "$live\public", "$live\storage\app\public", "$live\bootstrap\cache", "$live\app", "$rel\app", "$rel\public", "$rel\vendor", "$rel\bootstrap" | Out-Null
  Set-Content "$live\.env" 'SECRET=live'; Set-Content "$live\public\web.config" '<live/>'; Set-Content "$live\public\old-file.txt" 'removed in new release'; Set-Content "$live\app\old.php" 'old'
  Set-Content "$live\storage\app\public\upload.txt" 'a customer upload'; Set-Content "$live\bootstrap\cache\services.php" 'cache'
  Set-Content "$rel\artisan" 'x'; Set-Content "$rel\vendor\autoload.php" 'x'; Set-Content "$rel\bootstrap\app.php" 'x'; Set-Content "$rel\public\index.php" 'new'; Set-Content "$rel\app\new.php" 'new'
  if ($WithLink) { cmd /c "mklink /J `"$live\public\storage`" `"$live\storage\app\public`"" | Out-Null }
  [pscustomobject]@{ Base = $base; Live = $live; Rel = $rel }
}
function Invoke-Sync($case) {
  # runs the REAL functions from Deploy-Backend.ps1 with $Backend pointing at the disposable live tree
  $Backend = $case.Live
  foreach ($a in $assign) { Invoke-Expression $a.Extent.Text }
  foreach ($d in $defs) { Invoke-Expression $d.Extent.Text }
  $script:switched = $false
  Sync-Release $case.Rel
}
function Remove-Case($case) {
  Remove-Link "$($case.Live)\public\storage"; Remove-Link "$($case.Live)\public\extra"
  if (Test-Path $case.Base) { cmd /c "rmdir /s /q `"$($case.Base)`"" 2>&1 | Out-Null }
}
$cases = @()
try {
  Write-Host "`n-- 1. negative control: the ORIGINAL flags destroy the link and the uploads --"
  $c = New-Case 'old' -WithLink; $cases += $c
  & robocopy.exe $c.Rel $c.Live /MIR /NFL /NDL /NJH /NJS /NP /R:1 /W:1 /XD "$($c.Live)\storage" "$($c.Live)\bootstrap\cache" /XF .env web.config version.json 2>&1 | Out-Null
  Write-Host ('INFO  observed with this robocopy: the ORIGINAL flags {0} (link purged: {1}; upload behind it deleted: {2}). The tests below assert the PRODUCT never does either, whatever this robocopy version does.' -f $(if (-not (Is-Link "$($c.Live)\public\storage") -and -not (Test-Path "$($c.Live)\storage\app\public\upload.txt")) { 'DESTROY the link and the uploads' } else { 'did not destroy everything here' }), (-not (Is-Link "$($c.Live)\public\storage")), (-not (Test-Path "$($c.Live)\storage\app\public\upload.txt")))

  Write-Host "`n-- 2. real Sync-Release with the storage link present --"
  $c = New-Case 'link' -WithLink; $cases += $c
  Invoke-Sync $c
  Expect 'the public\storage link survives and is still a link' (Is-Link "$($c.Live)\public\storage")
  Expect 'the uploads behind the link are untouched' ((Get-Content "$($c.Live)\storage\app\public\upload.txt") -eq 'a customer upload')
  Expect 'the link still resolves to the same target' ((@((Get-Item "$($c.Live)\public\storage" -Force).Target)[0]) -ieq "$($c.Live)\storage\app\public")
  Expect 'new code is deployed and removed files are purged' ((Test-Path "$($c.Live)\app\new.php") -and -not (Test-Path "$($c.Live)\app\old.php") -and -not (Test-Path "$($c.Live)\public\old-file.txt"))
  Expect '.env and public\web.config are preserved byte-for-byte' ((Get-Content "$($c.Live)\.env") -eq 'SECRET=live' -and (Get-Content "$($c.Live)\public\web.config") -eq '<live/>')
  Expect 'storage and bootstrap\cache are preserved' ((Test-Path "$($c.Live)\bootstrap\cache\services.php") -and (Test-Path "$($c.Live)\storage\app\public\upload.txt"))
  Invoke-Sync $c
  Expect 'a second sync (idempotent) keeps everything' ((Is-Link "$($c.Live)\public\storage") -and (Test-Path "$($c.Live)\storage\app\public\upload.txt"))

  Write-Host "`n-- 3. no link yet (fresh server) --"
  $c = New-Case 'nolink'; $cases += $c
  Invoke-Sync $c
  Expect 'sync works without a storage link and does not create one' (-not (Test-Path "$($c.Live)\public\storage") -and (Test-Path "$($c.Live)\app\new.php"))

  Write-Host "`n-- 4. fail closed on unexpected links (nothing is purged) --"
  $c = New-Case 'extra' -WithLink; $cases += $c
  $outside = "$($c.Base)\OUTSIDE"; New-Item -ItemType Directory $outside | Out-Null; Set-Content "$outside\other-site.txt" 'not ours'
  cmd /c "mklink /J `"$($c.Live)\public\extra`" `"$outside`"" | Out-Null
  Expect 'an extra link (even one pointing outside) stops the deploy before robocopy' (Throws { Invoke-Sync $c })
  Expect 'nothing was purged or changed after that refusal' ((Test-Path "$($c.Live)\app\old.php") -and (Test-Path "$outside\other-site.txt") -and (Test-Path "$($c.Live)\storage\app\public\upload.txt"))
  $c2 = New-Case 'retarget' -WithLink; $cases += $c2
  Remove-Link "$($c2.Live)\public\storage"; $out2 = "$($c2.Base)\OUTSIDE"; New-Item -ItemType Directory $out2 | Out-Null; Set-Content "$out2\x.txt" 'x'
  cmd /c "mklink /J `"$($c2.Live)\public\storage`" `"$out2`"" | Out-Null
  Expect 'the storage link retargeted elsewhere stops the deploy' ((Throws { Invoke-Sync $c2 }) -and (Test-Path "$out2\x.txt") -and (Test-Path "$($c2.Live)\app\old.php"))

  Write-Host "`n-- 5. baseline copy (/E /XJ /XD ... link) does not copy or follow the link --"
  $c = New-Case 'base' -WithLink; $cases += $c
  $Backend = $c.Live; foreach ($a in $assign) { Invoke-Expression $a.Extent.Text }
  & robocopy.exe $Backend "$($c.Base)\baseline" /E /XJ /NFL /NDL /NJH /NJS /NP /R:1 /W:1 /XD "$Backend\storage" "$Backend\bootstrap\cache" "$Backend\.git" $StorageLink /XF .env 2>&1 | Out-Null
  Expect 'the baseline holds no copy of the link or of the uploads' (-not (Test-Path "$($c.Base)\baseline\public\storage") -and -not (Test-Path "$($c.Base)\baseline\storage"))
  Expect 'the baseline still holds the application code' (Test-Path "$($c.Base)\baseline\app\old.php")
}
finally { foreach ($x in $cases) { Remove-Case $x } }
Write-Host ("`nDeploy-Backend sync test: {0}" -f $(if ($fail) { "$fail FAILED" } else { 'all checks passed' }))
exit $(if ($fail) { 1 } else { 0 })
