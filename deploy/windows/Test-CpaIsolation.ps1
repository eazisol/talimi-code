<#
.SYNOPSIS
  OFFLINE test of CpaIsolation.ps1 on DISPOSABLE folders under %TEMP% (a CPA-like tree with IIS_IUSRS Full + Users Read, a Talimi sibling, a fake
  applicationHost.config). No real CPA path, IIS setting, pool, account or service is touched. Stand-in SIDs: S-1-5-19 = CPA pool, S-1-5-20 = Talimi pool,
  S-1-5-17 = IUSR, S-1-5-6 = a custom account that must be preserved.
#>
$ErrorActionPreference = 'Stop'
. "$PSScriptRoot\AclTools.ps1"
. "$PSScriptRoot\CpaIsolation.ps1"
$base = Join-Path ([IO.Path]::GetTempPath()) ('talimi-cpatest-' + [guid]::NewGuid().ToString('N').Substring(0, 8))
New-Item -ItemType Directory -Path $base | Out-Null
$fail = 0; $completed = $false
function Expect([string]$name, [bool]$cond) { if ($cond) { Write-Host "PASS  $name" -ForegroundColor Green } else { Write-Host "FAIL  $name" -ForegroundColor Red; $script:fail++ } }
function Throws([scriptblock]$b) { try { & $b | Out-Null; $false } catch { $true } }
$me = [Security.Principal.WindowsIdentity]::GetCurrent().User.Value
$cpaSid = 'S-1-5-19'; $broad = @($script:CpaBroadSids.Keys)
$cpaTok = @('S-1-1-0', 'S-1-5-32-545', 'S-1-5-11', 'S-1-5-32-568', $cpaSid)                      # CPA worker today: IIS_IUSRS is in the token
$talTok = [ordered]@{ 'Talimi pool' = @('S-1-1-0', 'S-1-5-32-545', 'S-1-5-11', 'S-1-5-32-568', 'S-1-5-20'); 'IUSR' = @('S-1-1-0', 'S-1-5-32-545', 'S-1-5-11', 'S-1-5-32-568', 'S-1-5-17'); 'svc-talimi-deploy' = @('S-1-1-0', 'S-1-5-32-545', 'S-1-5-11', 'S-1-5-2') }

function New-FakeCpa([string]$name) {
  $wr = Join-Path $base $name; $noa = Join-Path $wr 'NOA'
  New-Item -ItemType Directory -Path "$noa\bin", "$noa\App_Data", "$noa\uploads\2026", "$noa\logs", "$noa\static", "$wr\Talimi" | Out-Null
  Set-Content "$noa\web.config" '<configuration/>'; Set-Content "$noa\bin\app.dll" 'dll'; Set-Content "$noa\static\a.png" 'png'
  Set-Content "$noa\App_Data\cache.bin" 'x'; Set-Content "$noa\uploads\2026\doc.pdf" 'x'; Set-Content "$noa\logs\app.log" 'x'
  (Get-Item "$noa\bin\app.dll").LastWriteTime = (Get-Date).AddDays(-400); (Get-Item "$noa\web.config").LastWriteTime = (Get-Date).AddDays(-400); (Get-Item "$noa\static\a.png").LastWriteTime = (Get-Date).AddDays(-400)
  icacls.exe $noa /inheritance:r /grant "*${me}:(OI)(CI)F" '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F' '*S-1-5-32-568:(OI)(CI)F' '*S-1-5-32-545:(OI)(CI)RX' '*S-1-5-6:(OI)(CI)R' | Out-Null
  Set-Content "$wr\Talimi\x.txt" 't'; Set-Content (Join-Path $base 'applicationHost.config') '<cfg/>'
  $noa
}
function Snapshot-Acls([string]$root) { $h = @{}; foreach ($p in (Get-TreeObjects $root)) { $s = Read-ObjectSecurity $p; $h[$p] = $s.Sddl + '|' + $s.OwnerSid }; $h }
function Diff-Acls($a, $b) { @($a.Keys | Where-Object { $a[$_] -ne $b[$_] }).Count + @($b.Keys | Where-Object { -not $a.ContainsKey($_) }).Count }
$ok = { @{ Ok = $true; Detail = 'ok' } }
function Run([string]$noa, [hashtable]$o) {
  $wr = Split-Path $noa -Parent; $bk = Join-Path $base 'backups'
  $args2 = @{ Root = $noa; Roots = @($noa, $bk); BackupRoot = $bk; RemoveSids = $broad; CpaPoolSid = $cpaSid; CpaToken = $cpaTok; TalimiTokens = $talTok
              WritableDirs = @("$noa\App_Data", "$noa\uploads", "$noa\logs"); FingerprintPaths = @($wr, $base, "$wr\Talimi"); FingerprintFiles = @((Join-Path $base 'applicationHost.config'))
              CpaHealth = $ok; TalimiHealth = $ok }
  foreach ($k in $o.Keys) { $args2[$k] = $o[$k] }
  Invoke-CpaIsolation @args2
}

try {
  Write-Host "`n-- 1. preflight (read-only) --"
  $noa = New-FakeCpa 'w1'; $before = Snapshot-Acls $noa
  $r = Run $noa @{ WritableDirs = @() }
  Expect 'without a writable-directory list the run is BLOCKED: the CPA worker would lose write on directories with recent file changes' ($r.Outcome -eq 'blocked' -and ($r.Details.Blockers -join ' ') -match 'lose WRITE' -and $r.Details.RuntimeUncovered.Count -ge 3)
  $r = Run $noa @{}
  Expect 'with the owner-confirmed writable directories the preflight passes' ($r.Outcome -eq 'preflight-ok' -and $r.Details.ReadLossCount -eq 0)
  Expect 'exposure is measured: the Talimi pool, IUSR and the deploy account CAN read today; the Talimi pool and IUSR can WRITE through IIS_IUSRS; nobody can after' ($r.Details.Exposure['Talimi pool'].ReadBefore -ge 8 -and $r.Details.Exposure['Talimi pool'].WriteBefore -ge 8 -and $r.Details.Exposure['IUSR'].WriteBefore -ge 8 -and $r.Details.Exposure['svc-talimi-deploy'].ReadBefore -ge 8 -and $r.Details.Exposure['svc-talimi-deploy'].WriteBefore -eq 0 -and (@($r.Details.Exposure.Values | Where-Object { $_.ReadAfter -or $_.WriteAfter }).Count -eq 0))
  Expect 'the preflight changed nothing (every ACL and owner identical)' ((Diff-Acls $before (Snapshot-Acls $noa)) -eq 0 -and -not (Test-Path (Join-Path $base 'backups')))

  Write-Host "`n-- 2. pure plan rules (synthetic model) --"
  $mk = { param($path, $owner, $aces, $dir) [pscustomobject]@{ Path = $path; IsLink = $false; Target = ''; Owner = $owner; Aces = $aces; IsDir = $dir; Modified = (Get-Date).AddDays(-900) } }
  $ace = { param($sid, $bits) [pscustomobject]@{ Sid = $sid; Allow = $true; Bits = $bits; InheritOnly = $false; Inherited = $false } }
  $full = [long]0x1F01FF
  $m1 = @(& $mk 'C:\x\NOA' 'S-1-5-32-545' @((& $ace 'S-1-5-18' $full), (& $ace 'S-1-5-32-544' $full), (& $ace 'S-1-5-32-568' $full)) $true)
  $p1 = New-CpaPlan -Model $m1 -Root 'C:\x\NOA' -RemoveSids $broad -CpaPoolSid $cpaSid -CpaToken $cpaTok -TalimiTokens $talTok
  Expect 'an owner that is Users (a broad principal) blocks the plan' (($p1.Blockers -join ' ') -match 'Owner of C:\\x\\NOA')
  $m2 = @(& $mk 'C:\x\NOA' 'S-1-5-32-544' @((& $ace 'S-1-5-32-568' $full)) $true)
  $p2 = New-CpaPlan -Model $m2 -Root 'C:\x\NOA' -RemoveSids $broad -CpaPoolSid $cpaSid -CpaToken $cpaTok -TalimiTokens $talTok
  Expect 'a tree where SYSTEM/Administrators would lose control is refused' (($p2.Blockers -join ' ') -match 'SYSTEM and Administrators')
  $m3 = @(& $mk 'C:\x\NOA' 'S-1-5-32-544' @((& $ace 'S-1-5-18' $full), (& $ace 'S-1-5-32-544' $full), (& $ace 'S-1-5-20' ([long]0x1))) $true)
  $p3 = New-CpaPlan -Model $m3 -Root 'C:\x\NOA' -RemoveSids $broad -CpaPoolSid $cpaSid -CpaToken $cpaTok -TalimiTokens $talTok
  Expect 'a DIRECT grant to the Talimi pool (not a broad group) is not removed by the plan and is reported as remaining exposure' (($p3.Blockers -join ' ') -match "Talimi identity 'Talimi pool' would still READ")
  $inh = [pscustomobject]@{ Sid = 'S-1-5-32-568'; Allow = $true; Bits = $full; InheritOnly = $true; Inherited = $false }
  Expect 'an inherit-only entry does not count as access to the object itself' ((Get-CpaEffective @($inh) @('S-1-5-32-568')).Write -eq $false)

  Write-Host "`n-- 3. a reparse point inside the tree stops the run --"
  $noaL = New-FakeCpa 'w2'; New-Item -ItemType Directory "$base\w2\outside" | Out-Null; cmd /c "mklink /J `"$noaL\shared`" `"$base\w2\outside`"" | Out-Null
  $r = Run $noaL @{}
  Expect 'blocked, link named, nothing followed or changed' ($r.Outcome -eq 'blocked' -and ($r.Details.Blockers -join ' ') -match 'Reparse point inside the CPA tree' -and $r.Details.Links -eq 1)
  $threw = Throws { New-AclBackup $noaL (Join-Path $base 'bk-link') @($noaL, $base) }
  Expect 'the backup helper independently refuses the same tree' $threw
  cmd /c "rmdir `"$noaL\shared`"" | Out-Null

  Write-Host "`n-- 4. approval, health before, apply --"
  Expect 'apply without an approval reference is refused' (Throws { Run $noa @{ Apply = $true } })
  $r = Run $noa @{ Apply = $true; ApprovalRef = 'T-1'; CpaHealth = { @{ Ok = $false; Detail = 'CPA down' } } }
  Expect 'apply is refused when an application is unhealthy before the change; nothing written' ($r.Outcome -eq 'blocked' -and $r.Message -match 'not healthy' -and (Diff-Acls $before (Snapshot-Acls $noa)) -eq 0 -and -not (Test-Path (Join-Path $base 'backups')))
  $fpPaths = @((Split-Path $noa -Parent), $base, (Join-Path (Split-Path $noa -Parent) 'Talimi')); $fpFiles = @((Join-Path $base 'applicationHost.config')); $fpBefore = Get-CpaFingerprint $fpPaths $fpFiles
  $r = Run $noa @{ Apply = $true; ApprovalRef = 'T-2' }
  $afterAcl = Snapshot-Acls $noa
  Expect 'apply succeeds: validated backup, grants, removals, verification, health' ($r.Outcome -eq 'success' -and (Test-Path (Join-Path $base "backups\cpa-acl-$($r.RunId)\manifest.json")))
  $v = Test-CpaIsolationState -Root $noa -RemoveSids $broad -CpaPoolSid $cpaSid -CpaToken @($cpaSid) -TalimiTokens $talTok -WritableDirs @("$noa\App_Data", "$noa\uploads", "$noa\logs")
  Expect 'independent verification: no Talimi identity reads or writes ANY object; the CPA worker reads everything and writes the approved directories' ($v.Ok -and $v.Objects -ge 12)
  $acls = @($afterAcl.Values | Where-Object { $_ -match 'S-1-5-32-568|S-1-5-32-545' -and $_ -notmatch 'S-1-5-32-544' })
  $cpaOnly = Get-CpaTreeModel $noa
  $wcfg = $cpaOnly | Where-Object { $_.Path -like '*\web.config' }; $bin = $cpaOnly | Where-Object { $_.Path -like '*\bin' }; $upl = $cpaOnly | Where-Object { $_.Path -like '*\uploads\2026\doc.pdf' }
  Expect 'least privilege: the CPA worker (without IIS_IUSRS) reads web.config, cannot write code in bin, can write uploads' ((Get-CpaEffective $wcfg.Aces @($cpaSid)).Read -and -not (Get-CpaEffective $bin.Aces @($cpaSid)).Write -and (Get-CpaEffective $upl.Aces @($cpaSid)).Write)
  Expect 'other principals are preserved untouched (SYSTEM, Administrators, the custom account S-1-5-6 still hold their entries; none of the broad ones remain)' ((@($cpaOnly | ForEach-Object { $_.Aces } | Where-Object { $_.Sid -eq 'S-1-5-6' }).Count -ge 8) -and (@($cpaOnly | ForEach-Object { $_.Aces } | Where-Object { $broad -contains $_.Sid }).Count -eq 0) -and (@($cpaOnly | Where-Object { $_.Aces.Sid -contains 'S-1-5-18' -and $_.Aces.Sid -contains 'S-1-5-32-544' }).Count -eq $cpaOnly.Count))
  Expect 'outside objects are byte-identical: shared parent, base, the Talimi folder and the IIS config file' ((Compare-CpaFingerprint $fpBefore (Get-CpaFingerprint $fpPaths $fpFiles)).Count -eq 0 -and $fpBefore.Count -eq 4)
  $rep = Run $noa @{}
  Expect 'running the preflight again afterwards finds nothing left to remove (idempotent)' ($rep.Outcome -eq 'preflight-ok' -and $rep.Details.BroadAcesToRemove -eq 0)

  Write-Host "`n-- 5. failure after the change restores the exact original ACLs --"
  $noa2 = New-FakeCpa 'w3'; $orig2 = Snapshot-Acls $noa2
  $script:n = 0; $flaky = { $script:n++; if ($script:n -eq 3) { @{ Ok = $false; Detail = 'CPA 500 after the change' } } else { @{ Ok = $true; Detail = 'ok' } } }
  $r = Run $noa2 @{ Apply = $true; ApprovalRef = 'T-3'; CpaHealth = $flaky }
  Expect 'CPA failing after the change -> rolled-back, both applications healthy again' ($r.Outcome -eq 'rolled-back' -and $r.Message -match 'CPA 500')
  Expect 'every DACL and owner equals the original after the rollback (verified object by object)' ((Diff-Acls $orig2 (Snapshot-Acls $noa2)) -eq 0)
  $noa3 = New-FakeCpa 'w4'; $orig3 = Snapshot-Acls $noa3
  $r = Run $noa3 @{ Apply = $true; ApprovalRef = 'T-4'; TalimiHealth = { $script:tn++; if ($script:tn -ge 2) { @{ Ok = $false; Detail = 'Talimi 503' } } else { @{ Ok = $true; Detail = 'ok' } } } }
  Expect 'if Talimi becomes unhealthy and stays so, the run ends CRITICAL (never reported as rolled back) with exact recovery commands' ($r.Outcome -eq 'critical' -and $r.Message -match 'CRITICAL' -and $r.Message -match 'Isolate-CpaAcl\.ps1 -Rollback' -and $r.Message -match 'Talimi 503')
  Expect 'and the ACLs were still restored exactly' ((Diff-Acls $orig3 (Snapshot-Acls $noa3)) -eq 0)

  Write-Host "`n-- 5b. CPA serves static files as IUSR: IUSR keeps READ; if Talimi also runs as IUSR the plan refuses --"
  $noa5 = New-FakeCpa 'w5'; $tokNoIusr = [ordered]@{ 'Talimi pool' = $talTok['Talimi pool']; 'svc-talimi-deploy' = $talTok['svc-talimi-deploy'] }
  $r = Run $noa5 @{ TalimiTokens = $tokNoIusr; ExtraReaderSids = @('S-1-5-17'); CpaToken = ($cpaTok + 'S-1-5-17') }
  Expect 'IUSR as a CPA reader while Talimi does not use IUSR: preflight passes' ($r.Outcome -eq 'preflight-ok')
  $r = Run $noa5 @{ ExtraReaderSids = @('S-1-5-17'); CpaToken = ($cpaTok + 'S-1-5-17') }
  Expect 'IUSR as a CPA reader while the Talimi anonymous identity is also IUSR: BLOCKED (set Talimi anonymous to the pool identity first)' ($r.Outcome -eq 'blocked' -and ($r.Details.Blockers -join ' ') -match "Talimi identity 'IUSR' would still READ")
  $r = Run $noa5 @{ TalimiTokens = $tokNoIusr; ExtraReaderSids = @('S-1-5-17'); CpaToken = ($cpaTok + 'S-1-5-17'); Apply = $true; ApprovalRef = 'T-5' }
  $m5 = Get-CpaTreeModel $noa5 | Where-Object { $_.Path -like '*\web.config' }
  Expect 'after apply IUSR can read but not write; the Talimi tokens cannot read' ($r.Outcome -eq 'success' -and (Get-CpaEffective $m5.Aces @('S-1-5-17')).Read -and -not (Get-CpaEffective $m5.Aces @('S-1-5-17')).Write -and -not (Get-CpaEffective $m5.Aces $talTok['Talimi pool']).Read)

  Write-Host "`n-- 6. the guards --"
  Expect 'Assert-UnderRoots refuses a path outside the CPA tree and the backup root' (Throws { Assert-UnderRoots "$base\w1\Talimi" @($noa, (Join-Path $base 'backups')) })
  Expect 'Invoke-Icacls refuses /T' (Throws { Invoke-Icacls @($noa, '/grant', '*S-1-5-19:(OI)(CI)R', '/T') @($noa) })
  $completed = $true
} catch { Write-Host ("FAIL  test aborted: " + ($_.Exception.Message -replace '\s+', ' ')) -ForegroundColor Red; $fail++ }
finally {
  if (Test-Path $base) { try { Get-ChildItem $base -Recurse -Force -Directory -ErrorAction SilentlyContinue | Where-Object { $_.Attributes -band [IO.FileAttributes]::ReparsePoint } | ForEach-Object { cmd /c "rmdir `"$($_.FullName)`"" | Out-Null }; [IO.Directory]::Delete($base, $true) } catch { Write-Host "cleanup note: $($_.Exception.Message)" } }
}
if (-not $completed -and -not $fail) { Write-Host 'FAIL  the test did not run to completion' -ForegroundColor Red; $fail++ }
Write-Host ("`nCPA isolation test: {0}" -f $(if ($fail) { "$fail FAILED" } else { 'all checks passed' }))
exit $(if ($fail) { 1 } else { 0 })
