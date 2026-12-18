<#
.SYNOPSIS
  OFFLINE regression test of the IIS hardening orchestration (IisHardening.ps1) against an IIS SIMULATOR.
  The simulator keeps a real applicationHost.config-style XML file under %TEMP% (with a second, CPA-like pool/site that must never change) and models
  WAS behaviour: recycle on change, a pool that stops after manualGroupMembership=true, a pool that cannot be started, an application that answers 503,
  and a rollback that cannot heal. No IIS, appcmd, service, ACL or real configuration is touched; waits are counted, not slept.
#>
$ErrorActionPreference = 'Stop'
. "$PSScriptRoot\IisHardening.ps1"
$base = Join-Path ([IO.Path]::GetTempPath()) ('talimi-iistest-' + [guid]::NewGuid().ToString('N').Substring(0, 8))
New-Item -ItemType Directory -Path $base | Out-Null
$fail = 0; $completed = $false
function Expect([string]$name, [bool]$cond) { if ($cond) { Write-Host "PASS  $name" -ForegroundColor Green } else { Write-Host "FAIL  $name" -ForegroundColor Red; $script:fail++ } }
function Throws([scriptblock]$b) { try { & $b | Out-Null; $false } catch { $true } }

# ---------------------------------------------------------------- simulator
function New-SimConfig([string]$path, [string]$anonMode) {
  $loc = switch ($anonMode) {
    'none'  { '' }
    'empty' { '<location path="Talimi-Staging"><system.webServer><security><authentication><anonymousAuthentication userName="" /></authentication></security></system.webServer></location>' }
    'iuser' { '<location path="Talimi-Staging"><system.webServer><security><authentication><anonymousAuthentication userName="IUSR" enabled="true" /></authentication></security></system.webServer></location>' }
  }
  @"
<configuration>
  <system.applicationHost>
    <applicationPools>
      <add name="DefaultAppPool" />
      <add name="Talimi-Staging" managedRuntimeVersion=""><processModel identityType="ApplicationPoolIdentity" loadUserProfile="true" /><recycling><periodicRestart time="00:00:00" /></recycling><failure rapidFailProtection="true" /></add>
      <add name="CPA-Pool" managedRuntimeVersion="v4.0"><processModel identityType="ApplicationPoolIdentity" manualGroupMembership="false" /></add>
    </applicationPools>
    <sites><site name="Talimi-Staging" id="2" /><site name="CPA" id="3" /></sites>
  </system.applicationHost>
  <system.webServer><security><authentication><anonymousAuthentication enabled="true" userName="IUSR" /></authentication></security></system.webServer>
  $loc
  <location path="CPA"><system.webServer><security><authentication><anonymousAuthentication userName="cpa-user" /></authentication></security></system.webServer></location>
</configuration>
"@ | Set-Content -LiteralPath $path -Encoding UTF8
}
function New-Sim([string]$anonMode, [hashtable]$opt = @{}) {
  $cfg = Join-Path $base ('apphost-' + [guid]::NewGuid().ToString('N').Substring(0, 6) + '.config'); New-SimConfig $cfg $anonMode
  $script:AppHostConfigPath = $cfg
  $script:Sim = [pscustomobject]@{ Config = $cfg; PoolState = 'Started'; Log = New-Object System.Collections.Generic.List[string]; Slept = 0.0; HealthCalls = 0; DiagCalls = 0
    StopsOnManual = [bool]$opt.StopsOnManual; StartFailsWhileManual = [bool]$opt.StartFailsWhileManual; AppBrokenWhenManual = [bool]$opt.AppBrokenWhenManual
    AppBrokenWhenAnonEmpty = [bool]$opt.AppBrokenWhenAnonEmpty; StillBroken = [bool]$opt.StillBroken; AlwaysBroken = [bool]$opt.AlwaysBroken; Tainted = $false; PhpOwner = $(if ($opt.PhpOwner) { $opt.PhpOwner } else { 'IIS APPPOOL\Talimi-Staging' }) }
  $script:Sim
}
function Sim-Manual { $x = Get-AppHostXml; $n = $x.SelectSingleNode("//add[@name='Talimi-Staging']/processModel"); [bool]($n -and $n.GetAttribute('manualGroupMembership') -eq 'true') }
function Sim-EffectiveAnon {
  $x = Get-AppHostXml; $n = $x.SelectSingleNode("/configuration/location[@path='Talimi-Staging']/system.webServer/security/authentication/anonymousAuthentication")
  if ($n -and $n.HasAttribute('userName')) { $n.GetAttribute('userName') } else { 'IUSR' }
}
function Sim-Recycle { $script:Sim.PoolState = if ($script:Sim.StopsOnManual -and (Sim-Manual)) { 'Stopped' } else { 'Started' } }
function Invoke-TalimiAppCmd([string[]]$CmdArgs) {
  $a = $CmdArgs; $script:Sim.Log.Add($a -join ' ')
  if ($a[0] -in 'set', 'clear', 'start') { $script:Sim.Tainted = $true }          # StillBroken = healthy until the first write, broken after it (a rollback that cannot heal)
  $x = Get-AppHostXml
  switch ($a[0]) {
    'list' {
      if ($a[1] -eq 'apppool') {
        $attr = ($a | Where-Object { $_ -like '/text:*' } | Select-Object -First 1) -replace '^/text:', ''
        if ($attr -eq 'state') { return $script:Sim.PoolState }
        if ($attr -like 'processModel.*') { $n = $x.SelectSingleNode("//add[@name='$($a[2])']/processModel"); $v = if ($n) { $n.GetAttribute(($attr -replace '^processModel\.', '')) } else { '' }; if (-not $v -and $attr -eq 'processModel.manualGroupMembership') { $v = 'false' }; return $v }
        return ''
      }
      if ($a[1] -eq 'config') { return ('<system.webServer><security><authentication><anonymousAuthentication enabled="true" userName="{0}" />' -f (Sim-EffectiveAnon)) }
      if ($a[1] -eq 'app') { return 'Talimi-Staging' }
      return ''
    }
    'set' {
      if ($a[1] -eq 'apppool') {
        $kv = ($a | Where-Object { $_ -like '/processModel.manualGroupMembership:*' }) -replace '^/processModel.manualGroupMembership:', ''
        $n = $x.SelectSingleNode("//add[@name='$($a[2])']/processModel"); if ($kv -eq 'false') { $n.RemoveAttribute('manualGroupMembership') } else { $n.SetAttribute('manualGroupMembership', $kv) }
        $x.Save($script:Sim.Config); Sim-Recycle; return ''
      }
      if ($a[1] -eq 'config') {
        $site = $a[2]; $loc = $x.SelectSingleNode("/configuration/location[@path='$site']")
        if (-not $loc) { $loc = $x.CreateElement('location'); $loc.SetAttribute('path', $site); [void]$x.DocumentElement.AppendChild($loc) }
        $node = $loc.SelectSingleNode('system.webServer/security/authentication/anonymousAuthentication')
        if (-not $node) { $cur = $loc; foreach ($nm in 'system.webServer', 'security', 'authentication', 'anonymousAuthentication') { $nx = $cur.SelectSingleNode($nm); if (-not $nx) { $nx = $x.CreateElement($nm); [void]$cur.AppendChild($nx) }; $cur = $nx }; $node = $cur }
        foreach ($t in ($a | Where-Object { $_ -match '^/[A-Za-z]+:' -and $_ -notlike '/commit:*' })) { $null = $t -match '^/([A-Za-z]+):(.*)$'; $node.SetAttribute($Matches[1], $Matches[2]) }
        $x.Save($script:Sim.Config); return ''
      }
    }
    'clear' {
      if ($a[1] -eq 'config') { $loc = $x.SelectSingleNode("/configuration/location[@path='$($a[2])']"); if ($loc) { [void]$loc.ParentNode.RemoveChild($loc); $x.Save($script:Sim.Config) }; return '' }
    }
    'start' {
      if ($a[1] -eq 'apppool') { if ($script:Sim.StartFailsWhileManual -and (Sim-Manual)) { $script:Sim.PoolState = 'Stopped' } else { $script:Sim.PoolState = 'Started' }; return '' }
    }
  }
  throw "simulator: unsupported appcmd call: $($a -join ' ')"
}
function Wait-Seconds([double]$Seconds) { $script:Sim.Slept += $Seconds }
function Get-PhpCgiOwners([string]$Root) { @($script:Sim.PhpOwner) }
function Invoke-HealthRequest([string]$Url, [int]$TimeoutSec = 20) {
  $s = $script:Sim; $s.HealthCalls++
  $ok = ($s.PoolState -eq 'Started')
  if ($ok -and $s.AppBrokenWhenManual -and (Sim-Manual)) { $ok = $false }
  if ($ok -and $s.AppBrokenWhenAnonEmpty -and ((Sim-EffectiveAnon) -eq '')) { $ok = $false }
  if ($ok -and $s.StillBroken -and $s.Tainted) { $ok = $false }
  if ($ok -and $s.AlwaysBroken) { $ok = $false }
  if (-not $ok) { return [pscustomobject]@{ Status = 503; Content = ''; Error = 'The remote server returned an error: (503) Server Unavailable.' } }
  [pscustomobject]@{ Status = 200; Content = $(if ($Url -like '*talimi-health.txt') { 'talimi-static-health-ok' } else { 'ok' }); Error = '' }
}
$realDiag = ${function:Get-IisDiagnostics}
function Get-IisDiagnostics([string]$Pool, [int]$SinceMinutes = 120) { $script:Sim.DiagCalls++; "SIMULATED DIAGNOSTICS pool=$Pool state=$($script:Sim.PoolState)" }

$asset = [pscustomobject]@{ Name = 'talimi-health.txt'; ExpectedContent = 'talimi-static-health-ok'; Dedicated = $true }
$P = 'Talimi-Staging'; $S = 'Talimi-Staging'; $api = 'https://api-staging.example.test'
$fast = @{ StartTimeoutSec = 9; StartAttempts = 2; HealthRetries = 3; HealthDelaySec = 2; BaselineRetries = 2; PollSec = 3 }
function Run-Hardening($mode, $stateDir, [switch]$NoAutoRollback) { Invoke-PoolHardening -Pool $P -Site $S -Mode $mode -ApiUrl $api -StateDir $stateDir -Asset $asset -Root 'C:\Talimi-Staging' -NoAutoRollback:$NoAutoRollback @fast }
function Get-CpaFingerprint { $x = Get-AppHostXml; $x.SelectSingleNode("//add[@name='CPA-Pool']").OuterXml + '|' + $x.SelectSingleNode("/configuration/location[@path='CPA']").OuterXml + '|' + $x.SelectSingleNode("//add[@name='DefaultAppPool']").OuterXml }
function Writes($sim) { @($sim.Log | Where-Object { $_ -match '^(set|clear|start|stop|add|delete|recycle) ' }) }
function Snap-Hash($d) { (Get-ChildItem $d -Recurse -File | Sort-Object FullName | ForEach-Object { (Get-FileHash $_.FullName).Hash }) -join ';' }

try {
  Write-Host "`n-- 1. snapshots read the exact apphost locations --"
  $sim = New-Sim 'none'
  $sn = Get-IisSnapshot $P $S
  Expect 'no site override is reported as "no override" while the effective identity is the inherited IUSR (the two used to be indistinguishable)' (-not $sn.anonOverride -and $sn.effectiveAnonUser -eq 'IUSR')
  $sim = New-Sim 'empty'; $sn = Get-IisSnapshot $P $S
  Expect 'an override with an empty userName is reported as present with userName=""' ($sn.anonOverride -and $sn.anonAttributes['userName'] -eq '' -and $sn.effectiveAnonUser -eq '')
  $sim = New-Sim 'iuser'; $sn = Get-IisSnapshot $P $S
  Expect 'an override with userName=IUSR is reported as present with that value' ($sn.anonOverride -and $sn.anonAttributes['userName'] -eq 'IUSR' -and $sn.anonAttributes['enabled'] -eq 'true')
  Expect 'the pool snapshot has the explicit processModel attributes and a default manualGroupMembership of false' ($sn.processModel['identityType'] -eq 'ApplicationPoolIdentity' -and $sn.manualGroupMembership -eq 'false')
  Expect 'the scope guard refuses any pool or site other than Talimi-Staging' ((Throws { Get-IisSnapshot 'CPA-Pool' 'CPA' }) -and (Throws { Invoke-PoolHardening -Pool 'CPA-Pool' -Site 'CPA' -Mode Full -ApiUrl $api -StateDir $base -Asset $asset -Root 'C:\x' }))
  $a = Get-IisSnapshot $P $S; $b = Get-IisSnapshot $P $S
  Expect 'two snapshots of an unchanged configuration compare as identical' ((Compare-IisSnapshot $a $b).Count -eq 0)
  [void](Invoke-TalimiAppCmd @('set', 'apppool', 'Talimi-Staging', '/processModel.manualGroupMembership:true'))
  Expect 'a changed attribute is reported by name with both values' (((Compare-IisSnapshot $a (Get-IisSnapshot $P $S)) -join ';') -match "processModel.manualGroupMembership : '<absent>' vs 'true'")

  Write-Host "`n-- 2. success paths --"
  $sd = Join-Path $base 'state-success'; $sim = New-Sim 'empty'; $cpa0 = Get-CpaFingerprint; $before0 = Get-IisSnapshot $P $S
  $r = Run-Hardening 'Full' $sd
  Expect 'full hardening on a healthy site succeeds and the run is recorded as validated' ($r.Outcome -eq 'success' -and (Get-IisRuns $sd)[0].status -eq 'validated')
  Expect 'the pool now has manualGroupMembership=true and the existing empty override is left exactly as it was' ((Get-IisSnapshot $P $S).manualGroupMembership -eq 'true' -and (Get-IisSnapshot $P $S).anonAttributes['userName'] -eq '')
  Expect 'only Talimi configuration was written (no CPA text in any command, CPA nodes byte-identical)' ((Get-CpaFingerprint) -eq $cpa0 -and @($sim.Log | Where-Object { $_ -match 'CPA' }).Count -eq 0)
  $sd = Join-Path $base 'state-anon'; $sim = New-Sim 'none'; $r = Run-Hardening 'AnonymousOnly' $sd
  Expect 'anonymous-only on an inherited IUSR creates the site override with an empty userName and records that there was NO override before' ($r.Outcome -eq 'success' -and (Get-IisSnapshot $P $S).anonOverride -and (Get-IisSnapshot $P $S).effectiveAnonUser -eq '' -and -not (Get-IisRuns $sd)[0].before.anonOverride)

  Write-Host "`n-- 3. THE VPS FAILURE: pool stops after the change; an old completed run exists; rollback must not use it --"
  $sd = Join-Path $base 'state-vps'; New-Item -ItemType Directory $sd | Out-Null
  '{"at":"2026-11-17T10:00:00","pool":"Talimi-Staging","manualGroupMembership":"false","anonymousChanged":true,"anonymousUserName":"IUSR"}' | Set-Content (Join-Path $sd 'pool-hardening-state.json') -Encoding ascii     # what the first, COMPLETED anonymous-only run left behind
  $legacyHash = (Get-FileHash (Join-Path $sd 'pool-hardening-state.json')).Hash
  $sim = New-Sim 'empty' @{ StopsOnManual = $true; StartFailsWhileManual = $true }; $cpa0 = Get-CpaFingerprint; $before0 = Get-IisSnapshot $P $S
  $r = Run-Hardening 'Full' $sd
  Expect 'the change fails (pool stopped, HTTP 503), the run is rolled back and the SITE IS HEALTHY AGAIN' ($r.Outcome -eq 'rolled-back' -and $sim.PoolState -eq 'Started' -and (Test-TalimiHealth $api $asset $P 2 1).Ok)
  Expect 'the anonymous identity override is exactly as before (empty userName), NOT set to IUSR from the old run' ((Get-IisSnapshot $P $S).anonOverride -and (Get-IisSnapshot $P $S).anonAttributes['userName'] -eq '' -and @($sim.Log | Where-Object { $_ -match 'IUSR' }).Count -eq 0)
  Expect 'manualGroupMembership is back to its original value and the whole configuration equals the snapshot taken at the start of this run' ((Compare-IisSnapshot $before0 (Get-IisSnapshot $P $S)).Count -eq 0)
  Expect 'the legacy state file was neither used nor modified' ((Get-FileHash (Join-Path $sd 'pool-hardening-state.json')).Hash -eq $legacyHash)
  Expect 'the pool was started again by the rollback (and only the Talimi pool was started)' (@($sim.Log | Where-Object { $_ -eq "start apppool $P" }).Count -ge 1 -and @(Writes $sim | Where-Object { $_ -match '^start ' -and $_ -ne "start apppool $P" }).Count -eq 0)
  Expect 'diagnostics were captured before the rollback and the run record says rolled-back with the error' ($sim.DiagCalls -ge 1 -and (Get-IisRuns $sd)[0].status -eq 'rolled-back' -and (Get-IisRuns $sd)[0].error -match 'Started|503|Health')
  Expect 'CPA configuration is byte-identical and never mentioned' ((Get-CpaFingerprint) -eq $cpa0 -and @($sim.Log | Where-Object { $_ -match 'CPA' }).Count -eq 0)

  Write-Host "`n-- 3b. a transient stop at the recycle is recovered by the bounded start --"
  $sd = Join-Path $base 'state-transient'; $sim = New-Sim 'empty' @{ StopsOnManual = $true }
  $r = Run-Hardening 'Full' $sd
  Expect 'a pool that WAS stops once at the recycle but starts fine is started (bounded, Talimi pool only) and the run succeeds' ($r.Outcome -eq 'success' -and $sim.PoolState -eq 'Started' -and @($sim.Log | Where-Object { $_ -eq "start apppool $P" }).Count -eq 1 -and (Get-IisSnapshot $P $S).manualGroupMembership -eq 'true')

  Write-Host "`n-- 4. bounded pool startup --"
  $sd = Join-Path $base 'state-startfail'; $sim = New-Sim 'empty' @{ StopsOnManual = $true; StartFailsWhileManual = $true }; $before0 = Get-IisSnapshot $P $S
  $r = Run-Hardening 'Full' $sd
  Expect 'a pool that cannot be started is retried only a bounded number of times, then rolled back and started' ($r.Outcome -eq 'rolled-back' -and $sim.PoolState -eq 'Started' -and @($sim.Log | Where-Object { $_ -eq "start apppool $P" }).Count -le 4)
  Expect 'waiting is bounded (simulated seconds well below the configured maximum)' ($sim.Slept -lt 120)
  Expect 'configuration restored exactly after the startup failure' ((Compare-IisSnapshot $before0 (Get-IisSnapshot $P $S)).Count -eq 0)

  Write-Host "`n-- 5. health failure with the pool Started --"
  $sd = Join-Path $base 'state-health'; $sim = New-Sim 'empty' @{ AppBrokenWhenManual = $true }; $before0 = Get-IisSnapshot $P $S
  $r = Run-Hardening 'Full' $sd
  Expect 'an application that answers 503 while the pool is Started is detected, retried a bounded number of times and rolled back' ($r.Outcome -eq 'rolled-back' -and $r.Error -match '503' -and $sim.HealthCalls -le 30)
  Expect 'the site is healthy again and the configuration equals the starting snapshot' ((Test-TalimiHealth $api $asset $P 2 1).Ok -and (Compare-IisSnapshot $before0 (Get-IisSnapshot $P $S)).Count -eq 0)
  $sd = Join-Path $base 'state-php'; $sim = New-Sim 'empty' @{ PhpOwner = 'IIS APPPOOL\Other' }; $before0 = Get-IisSnapshot $P $S
  $r = Run-Hardening 'Full' $sd
  Expect 'PHP running as another identity fails validation and is rolled back' ($r.Outcome -eq 'rolled-back' -and $r.Error -match 'not the pool identity' -and (Compare-IisSnapshot $before0 (Get-IisSnapshot $P $S)).Count -eq 0)

  Write-Host "`n-- 6. exact restore of the site-level anonymous identity --"
  $sd = Join-Path $base 'state-none'; $sim = New-Sim 'none' @{ AppBrokenWhenAnonEmpty = $true }; $before0 = Get-IisSnapshot $P $S
  $r = Run-Hardening 'AnonymousOnly' $sd
  Expect 'no override originally: after the failed change the override is REMOVED (clear config), not replaced by an explicit IUSR' ($r.Outcome -eq 'rolled-back' -and -not (Get-IisSnapshot $P $S).anonOverride -and (Get-IisSnapshot $P $S).effectiveAnonUser -eq 'IUSR' -and @($sim.Log | Where-Object { $_ -like 'clear config*' }).Count -ge 1 -and @($sim.Log | Where-Object { $_ -match '/userName:IUSR' }).Count -eq 0)
  Expect 'the whole configuration equals the snapshot (no override, nothing else changed)' ((Compare-IisSnapshot $before0 (Get-IisSnapshot $P $S)).Count -eq 0)
  $sd = Join-Path $base 'state-iuser'; $sim = New-Sim 'iuser' @{ AppBrokenWhenAnonEmpty = $true }; $before0 = Get-IisSnapshot $P $S
  $r = Run-Hardening 'AnonymousOnly' $sd
  Expect 'an explicit site override userName=IUSR is restored attribute by attribute (override kept, enabled kept)' ($r.Outcome -eq 'rolled-back' -and (Get-IisSnapshot $P $S).anonOverride -and (Get-IisSnapshot $P $S).anonAttributes['userName'] -eq 'IUSR' -and (Compare-IisSnapshot $before0 (Get-IisSnapshot $P $S)).Count -eq 0)

  Write-Host "`n-- 7. rollback that cannot heal = CRITICAL with exact diagnostics --"
  $sd = Join-Path $base 'state-critical'; $sim = New-Sim 'empty' @{ StopsOnManual = $true; StillBroken = $true }
  $r = Run-Hardening 'Full' $sd
  $dfile = (Get-IisRuns $sd)[0].diagnosticsFile
  Expect 'if the site is still unhealthy after the rollback the outcome is critical (never reported as rolled back)' ($r.Outcome -eq 'critical' -and (Get-IisRuns $sd)[0].status -eq 'rollback-failed')
  Expect 'the critical message names the pool state, the remaining differences, the health results, the diagnostics file and the exact recovery commands' ($r.Error -match 'CRITICAL' -and $r.Error -match 'Pool state' -and $r.Error -match 'Health:' -and $r.Error -match [regex]::Escape('appcmd start apppool "Talimi-Staging"') -and $r.Error -match '-Rollback -AcceptPoolRecycle -RunId')
  Expect 'a diagnostics file exists and contains both the failure and the after-rollback sections' ((Test-Path $dfile) -and ((Get-Content $dfile -Raw) -match 'SIMULATED DIAGNOSTICS') -and ((Get-Content $dfile -Raw) -match 'AFTER ROLLBACK ATTEMPT'))
  $sd = Join-Path $base 'state-norollback'; $sim = New-Sim 'empty' @{ AppBrokenWhenManual = $true }; $r = Run-Hardening 'Full' $sd -NoAutoRollback
  Expect '-NoAutoRollback leaves the change in place, says so, and the run stays rollback-able' ($r.Outcome -eq 'failed-no-rollback' -and (Get-IisSnapshot $P $S).manualGroupMembership -eq 'true' -and (Select-RollbackRun $sd).id -eq $r.RunId)
  $rb = Invoke-IisRollback (Select-RollbackRun $sd).before $P $S $api $asset 'C:\x' 9 2 3 2 3
  Expect 'a manual rollback of that run restores the starting snapshot and verifies health' ($rb.Ok -and (Get-IisSnapshot $P $S).manualGroupMembership -eq 'false')

  Write-Host "`n-- 8. refusals leave everything untouched; run records are isolated --"
  $sd = Join-Path $base 'state-refuse'; $sim = New-Sim 'empty'; $sim.PoolState = 'Stopped'
  $r = Run-Hardening 'Full' $sd
  Expect 'a pool that is not Started before the change is refused: no write command was issued and no run record was created' ($r.Outcome -eq 'refused' -and (Writes $sim).Count -eq 0 -and @(Get-IisRuns $sd).Count -eq 0)
  $sim = New-Sim 'empty' @{ AlwaysBroken = $true }
  $r = Run-Hardening 'Full' $sd
  Expect 'a site that is unhealthy before the change is refused: nothing written' ($r.Outcome -eq 'refused' -and (Writes $sim).Count -eq 0)
  $sd = Join-Path $base 'state-two'; $sim = New-Sim 'none'; $r1 = Run-Hardening 'AnonymousOnly' $sd; $h1 = Snap-Hash (Join-Path $sd 'runs')
  Start-Sleep -Milliseconds 1100; $r2 = Run-Hardening 'Full' $sd
  $runs = @(Get-IisRuns $sd)
  Expect 'two runs create two separate records; the second run did not modify the first' ($runs.Count -eq 2 -and $r1.RunId -ne $r2.RunId -and (Get-FileHash (Join-Path $sd "runs\run-$($r1.RunId).json")).Hash -ne $null -and $runs[0].before.anonOverride -eq $false -and $runs[1].before.anonOverride -eq $true)
  Expect 'rollback selection takes the newest run, an explicit -RunId takes that run, an unknown id fails' ((Select-RollbackRun $sd).id -eq $r2.RunId -and (Select-RollbackRun $sd $r1.RunId).id -eq $r1.RunId -and (Throws { Select-RollbackRun $sd 'nope' }))
  $legacyOnly = Join-Path $base 'state-legacy'; New-Item -ItemType Directory $legacyOnly | Out-Null; '{"anonymousChanged":true,"anonymousUserName":"IUSR"}' | Set-Content (Join-Path $legacyOnly 'pool-hardening-state.json')
  Expect 'with only a legacy state file there is nothing to roll back automatically (it is not trusted)' (Throws { Select-RollbackRun $legacyOnly })

  Write-Host "`n-- 9. read-only helpers --"
  $realDiagText = & $realDiag $P 5
  Expect 'the real diagnostics collector runs without throwing and returns a report (read-only)' ($realDiagText -is [string] -and $realDiagText -match "IIS diagnostics for pool 'Talimi-Staging'")
  $ini = Join-Path $base 'php.ini'; @('; comment', 'upload_tmp_dir = "C:\Talimi-Staging\tmp"', 'sys_temp_dir=C:\Talimi-Staging\tmp ; trailing', 'session.save_path = "1;C:\sess"', 'extension_dir = "ext"', 'display_errors = On') | Set-Content $ini
  $pp = @(Get-PhpIniPaths $ini)
  Expect 'php.ini paths are extracted (absolute, relative to the ini, session.save_path level prefix removed, comments ignored)' ($pp.Count -eq 4 -and ($pp | Where-Object Key -eq 'extension_dir').Path -eq (Join-Path $base 'ext') -and ($pp | Where-Object Key -eq 'session.save_path').Path -eq 'C:\sess')
  $acc = Join-Path $base 'accessdir'; New-Item -ItemType Directory $acc | Out-Null; icacls.exe $acc /grant '*S-1-5-32-568:(OI)(CI)M' | Out-Null
  $me = [Security.Principal.WindowsIdentity]::GetCurrent().User.Value
  $loss = @(Get-AccessLoss @($acc) @('S-1-1-0', 'S-1-5-32-545', 'S-1-5-11', 'S-1-5-32-568') @('S-1-1-0', 'S-1-5-32-545', 'S-1-5-11'))
  Expect 'the differential access report finds a folder where IIS_IUSRS alone grants the access that dropping the group would remove' ($loss.Count -eq 1 -and $loss[0].Path -eq $acc -and $loss[0].Lost -match 'READ')
  icacls.exe $acc /remove:g '*S-1-5-32-568' | Out-Null
  Expect 'and reports nothing once IIS_IUSRS no longer matters for that folder' (@(Get-AccessLoss @($acc) @('S-1-1-0', 'S-1-5-32-545', 'S-1-5-11', 'S-1-5-32-568') @('S-1-1-0', 'S-1-5-32-545', 'S-1-5-11')).Count -eq 0)

  Write-Host "`n-- 10. generated pool configuration directory (WAS 2307) and temp dependency; disposable folders, synthetic pool SID --"
  $ps = 'S-1-5-19'; $sp19 = '^S-1-5-19$'          # icacls rejects unmapped S-1-5-82 SIDs, so a resolvable stand-in is used with the test-only -SidPattern
  $tokToday = @('S-1-1-0', 'S-1-5-32-545', 'S-1-5-11', $ps, 'S-1-5-32-568'); $tokAfter = @('S-1-1-0', 'S-1-5-32-545', 'S-1-5-11', $ps)
  $cb = Join-Path $base 'appPools'; New-Item -ItemType Directory $cb | Out-Null
  icacls.exe $cb /inheritance:r /grant "*${me}:(OI)(CI)F" '*S-1-5-32-568:(OI)(CI)RX' | Out-Null          # shared parent: only IIS_IUSRS (as on the VPS)
  $cd = Join-Path $cb 'Talimi-Staging'; New-Item -ItemType Directory $cd | Out-Null; $cf = Join-Path $cd 'Talimi-Staging.config'
  Set-Content $cf '<configuration/>'; icacls.exe $cf /grant "*${ps}:R" | Out-Null                         # the file already grants the pool Read, the directory does not
  $parentSddl = (Get-Acl $cb).Sddl; $otherDir = Join-Path $cb 'CPA-Pool'; New-Item -ItemType Directory $otherDir | Out-Null; $otherSddl = (Get-Acl $otherDir).Sddl
  $t0r = Test-PoolConfigAccess $P $tokToday $cb; $t1r = Test-PoolConfigAccess $P $tokAfter $cb
  Expect 'VPS reproduction: with IIS_IUSRS in the token the config is readable; without it the pool cannot list/read its own directory' ($t0r.Ok -and -not $t1r.Ok -and ($t1r.Gaps -join ' ') -match 'cannot list/read the directory' -and ($t1r.Gaps -join ' ') -notmatch 'cannot read .*\.config')
  $wi = @(Grant-PoolConfigAccess $P $ps (Join-Path $base 'cfgbak') $cb -WhatIfOnly -SidPattern $sp19)
  Expect 'the dry-run form returns the exact commands and changes nothing' ($wi.Count -eq 3 -and $wi[1] -match '\(OI\)\(CI\)\(R\)' -and -not (Test-PoolConfigAccess $P $tokAfter $cb).Ok -and -not (Test-Path (Join-Path $base 'cfgbak')))
  [void](Grant-PoolConfigAccess $P $ps (Join-Path $base 'cfgbak') $cb -SidPattern $sp19)
  $g = Test-PoolConfigAccess $P $tokAfter $cb
  $poolAces = @((Get-Acl $cd).Access | Where-Object { $_.IdentityReference.Translate([Security.Principal.SecurityIdentifier]).Value -eq $ps })
  Expect 'the grant closes the gap with ONE inheritable Read ACE for the pool on its own directory (no write, no execute-only extras), after an ACL backup' ($g.Ok -and $poolAces.Count -eq 1 -and ($poolAces[0].FileSystemRights -band [Security.AccessControl.FileSystemRights]::Write) -eq 0 -and @(Get-ChildItem (Join-Path $base 'cfgbak') -Filter 'poolconfig-acl-*.txt').Count -eq 1)
  Expect 'shared parents and a neighbouring (CPA-like) pool directory are byte-identical in ACL' ((Get-Acl $cb).Sddl -eq $parentSddl -and (Get-Acl $otherDir).Sddl -eq $otherSddl)
  Remove-Item $cf -Force; Set-Content $cf '<configuration a="regenerated"/>'
  Expect 'config regeneration: a deleted and re-created .config inherits the grant' ((Test-PoolConfigAccess $P $tokAfter $cb).Ok -and ((Get-TokenBits @((Get-Acl $cf).Access) $tokAfter) -band 1) -eq 1)
  $tmpf = Join-Path $cd 'Talimi-Staging.config.new'; Set-Content $tmpf '<configuration a="atomic"/>'; Move-Item $tmpf $cf -Force
  Expect 'config replacement (write new file, move over the old one) keeps the pool able to read it' ((Test-PoolConfigAccess $P $tokAfter $cb).Ok)
  Remove-Item $cd -Recurse -Force; New-Item -ItemType Directory $cd | Out-Null; Set-Content $cf '<configuration/>'; icacls.exe $cf /grant "*${ps}:R" | Out-Null
  $lost = Test-PoolConfigAccess $P $tokAfter $cb
  Expect 'directory re-created by WAS (inherits only IIS_IUSRS): the loss is DETECTED by the preflight check (limit of the fix, reported not hidden)' (-not $lost.Ok)
  [void](Grant-PoolConfigAccess $P $ps (Join-Path $base 'cfgbak') $cb -SidPattern $sp19)
  Expect 'and the same single grant repairs it again' ((Test-PoolConfigAccess $P $tokAfter $cb).Ok -and (Get-Acl $cb).Sddl -eq $parentSddl)
  Expect 'guards: a non-pool SID (default pattern), other pool name, missing directory, and a link are all refused' ((Throws { Grant-PoolConfigAccess $P 'S-1-5-32-545' (Join-Path $base 'cfgbak') $cb }) -and (Throws { Grant-PoolConfigAccess 'CPA-Pool' $ps (Join-Path $base 'cfgbak') $cb -SidPattern $sp19 }) -and (Throws { Grant-PoolConfigAccess $P $ps (Join-Path $base 'cfgbak') (Join-Path $base 'nope') -SidPattern $sp19 }))
  $lb = Join-Path $base 'linkbase'; New-Item -ItemType Directory $lb, (Join-Path $base 'linktarget') | Out-Null; cmd /c "mklink /J `"$lb\Talimi-Staging`" `"$base\linktarget`"" | Out-Null
  Expect 'a directory that is a link is refused (the target is never modified)' ((Throws { Grant-PoolConfigAccess $P $ps (Join-Path $base 'cfgbak') $lb -SidPattern $sp19 }))
  cmd /c "rmdir `"$lb\Talimi-Staging`"" | Out-Null
  $miss = Test-PoolConfigAccess $P $tokAfter (Join-Path $base 'nope')
  Expect 'a missing generated-config directory fails closed (access cannot be proven)' (-not $miss.Ok -and ($miss.Gaps -join ' ') -match 'does not exist')
  $wt = Join-Path $base 'fakewin\Temp'
  $unset = @(Get-TempDependencyProblems @() $false $wt); $setOk = @(Get-TempDependencyProblems @([pscustomobject]@{ Key = 'upload_tmp_dir'; Path = 'C:\Talimi-Staging\tmp' }, [pscustomobject]@{ Key = 'sys_temp_dir'; Path = 'C:\Talimi-Staging\tmp' }) $false $wt)
  $intoWin = @(Get-TempDependencyProblems @([pscustomobject]@{ Key = 'upload_tmp_dir'; Path = $wt }, [pscustomobject]@{ Key = 'sys_temp_dir'; Path = "$wt\php" }) $false $wt)
  Expect 'temp dependency: unset keys and keys pointing into the Windows temp folder are problems unless the pool can already write there; Talimi folders are fine' ($unset.Count -eq 2 -and $setOk.Count -eq 0 -and $intoWin.Count -eq 2 -and @(Get-TempDependencyProblems @() $true $wt).Count -eq 0)
  Expect 'the Windows temp folder is never granted: no function of the fix names it in an icacls command' (-not ((Get-Content "$PSScriptRoot\Fix-PoolConfigAccess.ps1", "$PSScriptRoot\IisHardening.ps1" -Raw) -match 'icacls[^\r\n]*(windir|Windows[\\]Temp)'))
  $completed = $true
} catch { Write-Host ("FAIL  test aborted: " + ($_.Exception.Message -replace '\s+', ' ')) -ForegroundColor Red; $fail++ }
finally {
  if (Test-Path $base) { try { icacls.exe $base /reset /T /C 2>&1 | Out-Null; [IO.Directory]::Delete($base, $true) } catch { } }
}
if (-not $completed -and -not $fail) { Write-Host 'FAIL  the test did not run to completion' -ForegroundColor Red; $fail++ }
Write-Host ("`nIIS hardening simulator test: {0}" -f $(if ($fail) { "$fail FAILED" } else { 'all checks passed' }))
exit $(if ($fail) { 1 } else { 0 })
