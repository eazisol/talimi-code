<#
.SYNOPSIS
  OFFLINE end-to-end tests for Invoke-PullDeploy.ps1 and PullDeployState.ps1. The REAL poller script runs against a mocked GitHub API
  (Invoke-RestMethod, Get-ArtifactRedirect and Save-SignedUrl are replaced by functions in this file's scope) with a fake Deploy-Backend.ps1,
  in temp folders. The real download helpers are tested against a real HTTP server on 127.0.0.1 (loopback only).
  No internet, no VPS, no C:\Talimi-*, no IIS, no MySQL, no CPA, no real deployment.

  Regression for "Staging Deploy #21" ("Cannot index into a null array" after 5 transient retries): on Windows PowerShell 5.1,
  Invoke-WebRequest -MaximumRedirection 0 throws an InvalidOperationException with a $null .Response on a 302, so
  $_.Exception.Response.Headers['Location'] indexed $null. The earlier mock of that call modelled a response that 5.1 never produces.

  Regression for "Staging Deploy #19": the run id was written to seen-runs.txt BEFORE the build job had uploaded the artifact, the poller
  then exited 0, and every later poll skipped the run for ever -> the workflow waited 30 minutes and failed.
#>
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'PullDeployState.ps1')
$RealGetRedirect = ${function:Get-ArtifactRedirect}; $RealSaveSigned = ${function:Save-SignedUrl}     # captured before the end-to-end mocks replace them
$Poller = Join-Path $PSScriptRoot 'Invoke-PullDeploy.ps1'
Add-Type -AssemblyName System.IO.Compression.FileSystem
Add-Type -TypeDefinition 'public class TdResp { public System.Collections.Hashtable Headers = new System.Collections.Hashtable(); } public class TdEx : System.Exception { public TdResp Response = new TdResp(); public TdEx() : base("redirect") {} }'
$fail = 0; $ran = 0; $MinChecks = 100
function Expect([string]$name, [scriptblock]$cond) {
  $script:ran++
  $ok = $false; $why = ''
  try {
    $res = @(& $cond)
    if ($res.Count -eq 1 -and $res[0] -is [bool]) { $ok = $res[0]; if (-not $ok) { $why = 'condition is false' } }
    else { $why = "condition did not return a single boolean (got $($res.Count) value(s))" }
  } catch { $why = "assertion threw: $($_.Exception.Message)" }
  if ($ok) { Write-Host "PASS  $name" -ForegroundColor Green } else { Write-Host "FAIL  $name  -> $why" -ForegroundColor Red; $script:fail++ }
}
trap { Write-Host "FAIL  unexpected error outside an assertion: $($_.Exception.Message) (line $($_.InvocationInfo.ScriptLineNumber))" -ForegroundColor Red; exit 1 }

$base = Join-Path ([IO.Path]::GetTempPath()) ('talimi-pulltest-' + [guid]::NewGuid().ToString('N').Substring(0, 8))
New-Item -ItemType Directory -Force -Path $base | Out-Null
$SHA = 'a' * 40; $BASESHA = 'b' * 40; $Repo = 'eazisol/talimi-code'

# ------------------------------------------------------------------ mocked GitHub ------------------------------------------------
$global:Api = $null
function New-Api { @{ runs = @(); artifacts = @{}; jobs = @{}; statuses = New-Object System.Collections.ArrayList; calls = 0; artifactErrors = 0; artifactAlwaysFail = $false; listFails = $false; zipFor = @{}; noRedirect = $false; compare = 'behind' } }
function Invoke-RestMethod {
  param([Parameter(Position = 0)][string]$Uri, $Headers, $Method, $Body, $ContentType)
  $global:Api.calls++
  if ($Uri -match '/statuses/([0-9a-f]{40})$' -and $Method -eq 'Post') {
    $b = $Body | ConvertFrom-Json
    [void]$global:Api.statuses.Add([pscustomobject]@{ sha = $Matches[1]; state = $b.state; description = $b.description }); return @{}
  }
  if ($Uri -match '/actions/runs\?branch=staging') { if ($global:Api.listFails) { throw 'GitHub API 503' }; return @{ workflow_runs = $global:Api.runs } }
  if ($Uri -match '/actions/runs/(\d+)/artifacts$') {
    if ($global:Api.artifactAlwaysFail) { throw 'The remote name could not be resolved' }
    if ($global:Api.artifactErrors -gt 0) { $global:Api.artifactErrors--; throw 'GitHub API 502 Bad Gateway' }
    return @{ artifacts = @($global:Api.artifacts[$Matches[1]]) }
  }
  if ($Uri -match '/actions/runs/(\d+)/jobs') { return @{ jobs = @($global:Api.jobs[$Matches[1]]) } }
  if ($Uri -match '/compare/') { return @{ status = $global:Api.compare } }
  throw "unmocked GitHub call: $Uri"
}
# The two network helpers are replaced for the end-to-end scenarios (their REAL implementations are tested against a real local HTTP
# server in section 1b, using the copies captured right after the dot-source above).
function Get-ArtifactRedirect([string]$Url, [hashtable]$Headers) {
  $global:Api.calls++
  if ($global:Api.noRedirect) { throw 'artifact redirect (HTTP 302) carried no Location header' }
  if ($global:Api.redirectError) { throw $global:Api.redirectError }
  $null = $Url -match 'artifacts/(\d+)/zip'
  return ('https://signed.example/' + (([int]$Matches[1]) - 9000) + '?sig=SECRETSIG&sv=2021-06-08')
}
function Save-SignedUrl([string]$Url, [string]$OutFile) {
  $global:Api.calls++
  if ($global:Api.downloadError) { throw $global:Api.downloadError }
  $null = $Url -match 'signed.example/(\d+)'
  Copy-Item -LiteralPath $global:Api.zipFor[$Matches[1]] -Destination $OutFile -Force
}

# ------------------------------------------------------------------ sandbox ------------------------------------------------------
function New-Sandbox([string]$name) {
  $d = Join-Path $base $name
  $root = Join-Path $d 'Talimi-Staging'; $admin = Join-Path $d 'Talimi-Admin'
  New-Item -ItemType Directory -Force -Path (Join-Path $root 'releases'), (Join-Path $root 'deploy-logs'), (Join-Path $admin 'secrets') | Out-Null
  Set-Content (Join-Path $admin 'secrets\github-deploy.token') 'ghp_FAKE_TOKEN_FOR_TESTS'
  Set-Content (Join-Path $admin 'allowed-actors.txt') "# test`r`ndeployer"
  # fake Deploy-Backend.ps1: records every invocation, honours fail.flag
  Set-Content (Join-Path $admin 'Deploy-Backend.ps1') @'
param([string]$Sha, [string]$ReleaseZip, [string]$ApprovedMigrationsFile, [switch]$SkipMigrations)
Add-Content (Join-Path $PSScriptRoot 'deploy-calls.txt') ("$Sha migrations=" + $(if ($ApprovedMigrationsFile) { (Get-Content $ApprovedMigrationsFile) -join ',' } else { 'none' }) + " skip=$SkipMigrations")
$flag = Join-Path $PSScriptRoot 'fail.flag'
if (Test-Path $flag) {
  $mode = (Get-Content $flag -Raw).Trim()
  if ($mode -eq 'error') { Write-Output 'DEPLOY_ERROR=stage=lock; UnauthorizedAccessException; Cannot open C:\Talimi-Staging\deploy.lock: access denied for the deploy account. url https://pipelines.actions.githubusercontent.com/a/b.zip?sig=SECRETSIG token ghp_FAKE_TOKEN_FOR_TESTS'; Write-Output 'DEPLOY_RESULT=FAILED_EARLY;PREVIOUS='; exit 1 }
  if ($mode -eq 'crash') { [Console]::Error.WriteLine('The term ''Foo-Bar'' is not recognized as the name of a cmdlet. Bearer abcdefgh12345678'); exit 1 }
  if ($mode -eq 'silent') { exit 1 }
  Write-Output 'DEPLOY_RESULT=failed reason=smoke'; exit 3
}
Write-Output 'DEPLOY_RESULT=ok PREVIOUS=1234567'
exit 0
'@
  $global:Api = New-Api
  [pscustomobject]@{ Root = $root; Admin = $admin; Releases = (Join-Path $root 'releases'); Seen = (Join-Path $root 'releases\seen-runs.txt'); Log = (Join-Path $root 'deploy-logs\pull-deploy.log'); Calls = (Join-Path $admin 'deploy-calls.txt') }
}
function New-Run([long]$id, [string]$path = '.github/workflows/staging-deploy.yml', [int]$ageMinutes = 2, [string]$actor = 'deployer', [string]$branch = 'staging') {
  @{ id = $id; path = $path; event = 'workflow_dispatch'; head_branch = $branch; head_sha = $SHA; created_at = [datetime]::UtcNow.AddMinutes(-$ageMinutes).ToString('o')
     repository = @{ full_name = $Repo }; head_repository = @{ full_name = $Repo }; triggering_actor = @{ login = $actor } }
}
function Add-GoodJobs([long]$id) {
  $global:Api.jobs[[string]$id] = @(1..4 | ForEach-Object { @{ name = "CI checks / job$_"; status = 'completed'; conclusion = 'success' } }) + @(@{ name = 'Migration approval gate'; status = 'completed'; conclusion = 'success' })
}
# builds a real wrapper zip (meta.json + backend.zip) exactly as the workflow uploads it, and registers it as the run's artifact
function Add-Artifact([long]$id, [hashtable]$metaOverride = @{}, [string]$mode = 'deploy', [string]$digestOverride = '') {
  $w = Join-Path $base ("art-$id-" + [guid]::NewGuid().ToString('N').Substring(0, 6)); New-Item -ItemType Directory -Path $w | Out-Null
  $inner = Join-Path $w 'backend.zip'; Set-Content $inner "release payload $id"
  $meta = [ordered]@{ sha = $SHA; sha256 = (Get-FileHash $inner -Algorithm SHA256).Hash.ToLower(); mode = $mode; run = [string]$id
                      baseline_sha = $BASESHA; baseline_source = 'bootstrap-attested'; migrations = @('2026_11_10_000000_add_planner_tables') }
  foreach ($k in $metaOverride.Keys) { $meta[$k] = $metaOverride[$k] }
  ($meta | ConvertTo-Json) | Set-Content (Join-Path $w 'meta.json') -Encoding ASCII
  $wrap = Join-Path $w 'wrap.zip'
  $za = [IO.Compression.ZipFile]::Open($wrap, 'Create')
  try { foreach ($n in 'backend.zip', 'meta.json') { [void][IO.Compression.ZipFileExtensions]::CreateEntryFromFile($za, (Join-Path $w $n), $n) } } finally { $za.Dispose() }
  $dg = if ($digestOverride) { $digestOverride } else { 'sha256:' + (Get-FileHash $wrap -Algorithm SHA256).Hash.ToLower() }
  $global:Api.zipFor[[string]$id] = $wrap; $global:CurrentArtifactRun = $id
  $global:Api.artifacts[[string]$id] = @(@{ id = 9000 + $id; name = 'backend-release'; expired = $false; digest = $dg; workflow_run = @{ id = $id; head_sha = $SHA } })
}
function Invoke-Poll($sb) {
  $global:LASTEXITCODE = 0
  & $Poller -Root $sb.Root -Admin $sb.Admin -Repo $Repo | Out-Null
  [pscustomobject]@{ Code = $LASTEXITCODE }
}
function Seen($sb) { @(Read-SeenRuns $sb.Seen) }
function Deploys($sb) { if (Test-Path $sb.Calls) { @(Get-Content $sb.Calls).Count } else { 0 } }
function Log-Text($sb) { if (Test-Path $sb.Log) { Get-Content $sb.Log -Raw } else { '' } }
function Statuses($sb, [string]$id) { , @($global:Api.statuses | Where-Object { $_.description -like "run=$id *" }) }

# ========================================================= 1. pure helpers ======================================================
$u = Join-Path $base 'unit'; New-Item -ItemType Directory -Path $u | Out-Null
$sf = Join-Path $u 'seen.txt'
Expect 'no seen file -> empty list' { (Read-SeenRuns $sf).Count -eq 0 }
Add-SeenRun $sf '101'; Add-SeenRun $sf '101'; Add-SeenRun $sf '102'
Expect 'Add-SeenRun is idempotent and reads back' { (Read-SeenRuns $sf).Count -eq 2 }
Expect 'Add-SeenRun refuses a non-numeric id' { try { Add-SeenRun $sf '1;rm'; $false } catch { $true } }
Expect 'Add-SeenRun throws when the file cannot be written (a directory is in the way)' { $d = Join-Path $u 'asdir'; New-Item -ItemType Directory $d | Out-Null; try { Add-SeenRun $d '5'; $false } catch { $true } }
$okp = @('.github/workflows/staging-deploy.yml', '.github/workflows/staging-rollback.yml')
$runsA = @((New-Run 3), (New-Run 1 -ageMinutes 30), (New-Run 2 '.github/workflows/other.yml'), (New-Run 4 -ageMinutes 10))
Expect 'candidates: oldest first, other workflows excluded' { (Select-CandidateRuns $runsA @() $okp | ForEach-Object { $_.id }) -join ',' -eq '1,4,3' }
Expect 'candidates: seen runs are excluded' { (Select-CandidateRuns $runsA @('1', '4') $okp | ForEach-Object { $_.id }) -join ',' -eq '3' }
Expect 'candidates: nothing in progress -> none' { @(Select-CandidateRuns @() @() $okp).Count -eq 0 }
function J([string]$n, [string]$s, [string]$c = '') { @{ name = $n; status = $s; conclusion = $c } }
$allOk = @(1..4 | ForEach-Object { J "CI checks / j$_" 'completed' 'success' }) + @(J 'Migration approval gate' 'completed' 'success')
Expect 'jobs verdict: all green -> ready' { (Get-JobsVerdict $allOk).State -eq 'ready' }
Expect 'jobs verdict: no jobs yet -> wait (not reject)' { (Get-JobsVerdict @()).State -eq 'wait' }
Expect 'jobs verdict: a CI job still running -> wait' { (Get-JobsVerdict (@(1..3 | ForEach-Object { J "CI checks / j$_" 'completed' 'success' }) + @(J 'CI checks / j4' 'in_progress') + @(J 'Migration approval gate' 'completed' 'success'))).State -eq 'wait' }
Expect 'jobs verdict: gate queued -> wait' { (Get-JobsVerdict (@(1..4 | ForEach-Object { J "CI checks / j$_" 'completed' 'success' }) + @(J 'Migration approval gate' 'queued'))).State -eq 'wait' }
Expect 'jobs verdict: a completed CI failure -> reject' { (Get-JobsVerdict (@(J 'CI checks / j1' 'completed' 'failure') + $allOk[1..4])).State -eq 'reject' }
Expect 'jobs verdict: skipped gate counts as not success -> reject' { (Get-JobsVerdict (@($allOk[0..3]) + @(J 'Migration approval gate' 'completed' 'skipped'))).State -eq 'reject' }
Expect 'jobs verdict: three CI jobs only -> wait, never ready' { (Get-JobsVerdict (@($allOk[0..2]) + @($allOk[4]))).State -eq 'wait' }
$stf = Join-Path $u 'state.json'
Expect 'run state defaults' { $s = Get-RunState $stf; $s.polls -eq 0 -and $s.errors -eq 0 -and -not $s.notified }
Save-RunState $stf ([pscustomobject]@{ polls = 3; errors = 2; notified = $true })
Expect 'run state round-trips' { $s = Get-RunState $stf; $s.polls -eq 3 -and $s.errors -eq 2 -and $s.notified }
Set-Content $stf '{ not json'
Expect 'corrupt run state -> defaults (never throws)' { (Get-RunState $stf).errors -eq 0 }
Expect 'Remove-RunState deletes it' { Remove-RunState $stf; -not (Test-Path $stf) }
Expect 'lock kind: UnauthorizedAccessException -> denied' { (Get-LockFailureKind (New-Object UnauthorizedAccessException 'x')) -eq 'denied' }
Expect 'lock kind: sharing violation (HRESULT 0x80070020) -> busy' { (Get-LockFailureKind ([System.IO.IOException]::new('in use', [int]0x80070020))) -eq 'busy' }
Expect 'lock kind: wrapped in an outer exception still classified' { (Get-LockFailureKind (New-Object Exception 'outer', (New-Object UnauthorizedAccessException 'in'))) -eq 'denied' }
Expect 'lock kind: unrelated error -> other' { (Get-LockFailureKind (New-Object InvalidOperationException 'x')) -eq 'other' }
Expect 'state folders writable: existing folder -> none reported' { (Test-StateFoldersWritable @($u)).Count -eq 0 }
Expect 'state folders writable: missing folder is reported with its path' { $b = Test-StateFoldersWritable @((Join-Path $u 'nope\deeper')); $b.Count -eq 1 -and $b[0] -like '*nope*' }

# ========================================================= 1b. artifact download helpers against a REAL local HTTP server =======
$port = 20000 + (Get-Random -Maximum 20000)
$routes = [hashtable]::Synchronized(@{})
$listener = New-Object Net.HttpListener; $listener.Prefixes.Add("http://127.0.0.1:$port/"); $listener.Start()
$srvRs = [runspacefactory]::CreateRunspace(); $srvRs.Open(); $srvPs = [powershell]::Create(); $srvPs.Runspace = $srvRs
[void]$srvPs.AddScript({
  param($l, $routes)
  while ($l.IsListening) {
    try { $c = $l.GetContext() } catch { break }
    try {
      $r = $c.Response; $p = $c.Request.Url.AbsolutePath; $rt = $routes[$p]
      $routes['_seen_' + $p] = @{ auth = [string]$c.Request.Headers['Authorization'] }
      if (-not $rt) { $r.StatusCode = 404 }
      elseif ($rt.abort) { $r.Abort(); continue }
      else {
        $r.StatusCode = $rt.code
        if ($rt.location) { $r.AddHeader('Location', $rt.location) }
        if ($rt.body) { $b = [Text.Encoding]::ASCII.GetBytes($rt.body); $r.ContentLength64 = $b.Length; $r.OutputStream.Write($b, 0, $b.Length) }
      }
      $r.Close()
    } catch { }
  }
}).AddArgument($listener).AddArgument($routes)
$null = $srvPs.BeginInvoke()
$srv = "http://127.0.0.1:$port"; $apiHdr = @{ Authorization = 'Bearer ghp_FAKE_TOKEN_FOR_TESTS'; Accept = 'application/vnd.github+json'; 'X-GitHub-Api-Version' = '2022-11-28'; 'User-Agent' = 'talimi-pull-deployer' }
$routes['/redir'] = @{ code = 302; location = "$srv/file?sig=SECRETSIG&se=2026" }
$routes['/file'] = @{ code = 200; body = 'zipbytes' }
$routes['/ok200'] = @{ code = 200; body = 'x' }
$routes['/gone'] = @{ code = 404 }
$routes['/boom'] = @{ code = 500 }
$routes['/forbidden'] = @{ code = 403 }
$routes['/noloc'] = @{ code = 302 }
$routes['/hop'] = @{ code = 302; location = '/file' }
$routes['/loop'] = @{ code = 302; location = '/loop' }
$routes['/downgrade'] = @{ code = 302; location = 'https://127.0.0.1:1/x?sig=SECRETSIG' }
$routes['/abort'] = @{ abort = $true }
function Err([scriptblock]$b) { try { & $b | Out-Null; '' } catch { $_.Exception.Message } }
$out1 = Join-Path $u 'dl.zip'

Expect 'REPRODUCTION of #21 on Windows PowerShell 5.1: Invoke-WebRequest -MaximumRedirection 0 throws with a NULL .Response, so the old Location lookup is "Cannot index into a null array"' {
  if ($PSVersionTable.PSVersion.Major -ne 5) { return $true }          # the defect is specific to Windows PowerShell 5.1 (the VPS runs it)
  try { Invoke-WebRequest "$srv/redir" -MaximumRedirection 0 -UseBasicParsing -ErrorAction Stop | Out-Null; $false }
  catch {
    $nullResp = ($null -eq $_.Exception.Response)
    $msg = try { $null = $_.Exception.Response.Headers['Location']; 'no error' } catch { $_.Exception.Message }
    $nullResp -and $msg -match 'null array'
  }
}
Expect 'Get-ArtifactRedirect (real, loopback server): returns the Location of the 302' { (& $RealGetRedirect "$srv/redir" $apiHdr) -eq "$srv/file?sig=SECRETSIG&se=2026" }
Expect 'Get-ArtifactRedirect sends the Authorization header to the API endpoint' { $routes['_seen_/redir'].auth -eq 'Bearer ghp_FAKE_TOKEN_FOR_TESTS' }
Expect 'Get-ArtifactRedirect: a 200 instead of a redirect is an error that names only the status' { $m = Err { & $RealGetRedirect "$srv/ok200" $apiHdr }; $m -like '*returned HTTP 200*' }
Expect 'Get-ArtifactRedirect: 404 -> "HTTP 404" (a 4xx response is read, not a null-array crash)' { (Err { & $RealGetRedirect "$srv/gone" $apiHdr }) -like '*HTTP 404*' }
Expect 'Get-ArtifactRedirect: 403 and 500 are reported by status' { (Err { & $RealGetRedirect "$srv/forbidden" $apiHdr }) -like '*HTTP 403*' -and (Err { & $RealGetRedirect "$srv/boom" $apiHdr }) -like '*HTTP 500*' }
Expect 'Get-ArtifactRedirect: 302 without a Location header -> clear error, never a null index' { $m = Err { & $RealGetRedirect "$srv/noloc" $apiHdr }; $m -like '*no Location header*' -and $m -notmatch 'null' }
Expect 'Get-ArtifactRedirect: connection refused (no HTTP response at all) -> "network error", no URL in the message' { $m = Err { & $RealGetRedirect 'http://127.0.0.1:1/secret-path?sig=SECRETSIG' $apiHdr }; $m -like '*network error*' -and $m -notmatch '127\.0\.0\.1|secret-path|SECRETSIG|null array' }
Expect 'Get-ArtifactRedirect: connection dropped by the server -> "network error"' { (Err { & $RealGetRedirect "$srv/abort" $apiHdr }) -like '*network error*' }
Expect 'no helper error message contains the token' { (Err { & $RealGetRedirect "$srv/gone" $apiHdr }) -notmatch 'ghp_|Bearer' }
Expect 'Save-SignedUrl (real): downloads the bytes' { & $RealSaveSigned "$srv/file?sig=SECRETSIG" $out1; (Get-Content $out1 -Raw) -eq 'zipbytes' }
Expect 'Save-SignedUrl sends NO Authorization header to the signed URL' { $routes['_seen_/file'].auth -eq '' }
Expect 'Save-SignedUrl follows a relative redirect (same scheme)' { Remove-Item $out1 -Force; & $RealSaveSigned "$srv/hop" $out1; (Get-Content $out1 -Raw) -eq 'zipbytes' }
Expect 'Save-SignedUrl: 403 -> "HTTP 403" and no partial file' { $m = Err { & $RealSaveSigned "$srv/forbidden?sig=SECRETSIG" $out1 }; $m -like '*HTTP 403*' -and $m -notmatch 'SECRETSIG|127\.0\.0\.1' -and -not (Test-Path $out1) }
Expect 'Save-SignedUrl: redirect loop is cut off' { (Err { & $RealSaveSigned "$srv/loop" $out1 }) -like '*too many redirects*' }
Expect 'Save-SignedUrl: a redirect that changes the scheme is refused' { $m = Err { & $RealSaveSigned "$srv/downgrade" $out1 }; $m -like '*scheme*' -and $m -notmatch 'SECRETSIG' }
Expect 'Save-SignedUrl: network failure -> "network error" without the URL, no file' { $m = Err { & $RealSaveSigned 'http://127.0.0.1:1/x?sig=SECRETSIG' $out1 }; $m -like '*network error*' -and $m -notmatch 'SECRETSIG|127\.0\.0\.1' -and -not (Test-Path $out1) }
Expect 'Save-SignedUrl: connection dropped by the server -> clean error' { (Err { & $RealSaveSigned "$srv/abort" $out1 }) -like 'artifact download*' }

# log / status hygiene
Expect 'Protect-LogText removes signed URLs and their query strings' { $t = Protect-LogText 'failed https://pipelines.actions.githubusercontent.com/x/y.zip?sig=ABCDEF&se=2026 end'; $t -notmatch 'pipelines|ABCDEF|sig=' -and $t -match 'end' }
Expect 'Protect-LogText removes the exact token and token-shaped strings and Bearer values' { $t = Protect-LogText 'a ghp_abcdefghijklmnop b github_pat_11ABCDEFG_xyz c Authorization: Bearer abcdefgh12345678 d SECRETTOKEN123' @('SECRETTOKEN123'); $t -notmatch 'ghp_abc|github_pat_11|abcdefgh12345678|SECRETTOKEN123' }
Expect 'Protect-LogText removes bare sig= parameters' { (Protect-LogText 'x sig=AAAA&sv=2021') -notmatch 'AAAA|2021' }
Expect 'Protect-LogText leaves ordinary messages readable' { (Protect-LogText 'provenance: actor not in allowed-actors.txt') -eq 'provenance: actor not in allowed-actors.txt' }
Expect 'Protect-LogText tolerates empty input and null secrets' { (Protect-LogText '' @($null, '')) -eq '' }

# end-to-end: a failing download never leaks the signed URL or the token into the log or the commit statuses
$sb = New-Sandbox 'leak'
$script:Api.runs = @(New-Run 44); Add-GoodJobs 44; Add-Artifact 44
$global:Api.downloadError = 'Unable to connect: https://pipelines.actions.githubusercontent.com/abc/artifact.zip?sig=SECRETSIG&se=2026 Authorization: Bearer ghp_FAKE_TOKEN_FOR_TESTS'
1..5 | ForEach-Object { Invoke-Poll $sb | Out-Null }
$allText = ((Log-Text $sb) + "`n" + (($global:Api.statuses | ForEach-Object { $_.description }) -join "`n"))
Expect 'download errors are retried, then given up and reported - WITHOUT the signed URL, host, signature or token anywhere in the log or statuses' { $allText -match 'gave up after 5' -and $allText -notmatch 'SECRETSIG|ghp_FAKE|pipelines\.actions|signed\.example' }
$sb = New-Sandbox 'leak-ok'
$script:Api.runs = @(New-Run 45); Add-GoodJobs 45; Add-Artifact 45
Invoke-Poll $sb | Out-Null
$allText = ((Log-Text $sb) + "`n" + (($global:Api.statuses | ForEach-Object { $_.description }) -join "`n"))
Expect 'successful download: signed URL and token never appear in the log or statuses either' { (Deploys $sb) -eq 1 -and $allText -notmatch 'SECRETSIG|ghp_FAKE|signed\.example' }
$sb = New-Sandbox 'http-404'
$script:Api.runs = @(New-Run 46); Add-GoodJobs 46; Add-Artifact 46
$global:Api.redirectError = 'artifact redirect request returned HTTP 404 (expected a redirect)'
Invoke-Poll $sb | Out-Null
Expect 'HTTP error on the redirect request -> logged with the status, run stays retryable' { (Seen $sb) -notcontains '46' -and (Log-Text $sb) -match 'transient error 1/5.*HTTP 404' }
$global:Api.redirectError = $null; Invoke-Poll $sb | Out-Null
Expect 'HTTP error clears -> deployed' { (Deploys $sb) -eq 1 }
$global:Api.downloadError = $null

# ========================================================= 2. the regression: artifact not ready ================================
$sb = New-Sandbox 'late-artifact'
$global:Api.runs = @(New-Run 19); Add-GoodJobs 19
$r1 = Invoke-Poll $sb
Expect 'REGRESSION #19: artifact missing -> poll exits 0' { $r1.Code -eq 0 }
Expect 'REGRESSION #19: artifact missing -> the run is NOT recorded in seen-runs.txt' { (Seen $sb) -notcontains '19' }
Expect 'artifact missing -> nothing deployed' { (Deploys $sb) -eq 0 }
Expect 'artifact missing -> GitHub is told once that the server is waiting (status description starts with run=ID)' { $s = Statuses $sb '19'; $s.Count -eq 1 -and $s[0].state -eq 'pending' -and $s[0].description -like '*backend-release artifact*' }
Expect 'artifact missing -> deferral is logged' { (Log-Text $sb) -match 'run 19 deferred' }
$r2 = Invoke-Poll $sb; $r3 = Invoke-Poll $sb
Expect 'still missing after more polls -> still not seen, still nothing deployed' { (Seen $sb) -notcontains '19' -and (Deploys $sb) -eq 0 -and $r2.Code -eq 0 -and $r3.Code -eq 0 }
Expect 'repeated waiting does not spam GitHub statuses (one notification)' { (Statuses $sb '19').Count -eq 1 }
Add-Artifact 19
$r4 = Invoke-Poll $sb
Expect 'artifact appears -> the NEXT poll deploys it (the run was never skipped)' { $r4.Code -eq 0 -and (Deploys $sb) -eq 1 }
Expect 'deploy call carries the run sha and the approved migrations from meta.json' { (Get-Content $sb.Calls -Raw) -match "^$SHA migrations=2026_11_10_000000_add_planner_tables skip=False" }
Expect 'deployed run is now recorded in seen-runs.txt' { (Seen $sb) -contains '19' }
Expect 'success is reported to GitHub (run=ID deployed prev=...)' { $s = Statuses $sb '19'; $s[-1].state -eq 'success' -and $s[-1].description -like '*deployed prev=1234567*' }
Expect 'deferred-run state file is cleaned up' { @(Get-ChildItem $sb.Releases -Filter 'run-state-*').Count -eq 0 }
Expect 'incoming files are cleaned up' { @(Get-ChildItem $sb.Releases -Filter 'incoming-*').Count -eq 0 }
$r5 = Invoke-Poll $sb; $r6 = Invoke-Poll $sb
Expect 'DUPLICATE: further polls of the same run never deploy again' { (Deploys $sb) -eq 1 -and $r5.Code -eq 0 -and $r6.Code -eq 0 }

# ========================================================= 3. checks still running ==============================================
$sb = New-Sandbox 'jobs-running'
$global:Api.runs = @(New-Run 30); Add-Artifact 30
$global:Api.jobs['30'] = @(1..3 | ForEach-Object { J "CI checks / j$_" 'completed' 'success' }) + @(J 'CI checks / j4' 'in_progress') + @(J 'Migration approval gate' 'queued')
Invoke-Poll $sb | Out-Null
Expect 'artifact present but CI jobs still running -> deferred, not seen, not deployed' { (Seen $sb) -notcontains '30' -and (Deploys $sb) -eq 0 -and (Statuses $sb '30').Count -eq 1 }
Add-GoodJobs 30; Invoke-Poll $sb | Out-Null
Expect 'CI jobs finish -> deployed on the next poll' { (Deploys $sb) -eq 1 -and (Seen $sb) -contains '30' }

$sb = New-Sandbox 'jobs-failed'
$global:Api.runs = @(New-Run 31); Add-Artifact 31
$global:Api.jobs['31'] = @(J 'CI checks / j1' 'completed' 'failure') + @(2..4 | ForEach-Object { J "CI checks / j$_" 'completed' 'success' }) + @(J 'Migration approval gate' 'completed' 'success')
Invoke-Poll $sb | Out-Null; $n = $global:Api.statuses.Count; Invoke-Poll $sb | Out-Null
Expect 'a CI job that COMPLETED with failure -> run rejected for good (seen), never deployed' { (Seen $sb) -contains '31' -and (Deploys $sb) -eq 0 }
Expect 'rejection is reported to GitHub as failure with the reason, and logged' { $s = Statuses $sb '31'; $s[-1].state -eq 'failure' -and $s[-1].description -like '*CI checks / j1*' -and (Log-Text $sb) -match 'run 31 rejected' }
Expect 'a rejected run is not re-reported on later polls' { $global:Api.statuses.Count -eq $n }

# ========================================================= 4. transient errors: bounded retry ===================================
$sb = New-Sandbox 'transient-recovers'
$global:Api.runs = @(New-Run 40); Add-GoodJobs 40; Add-Artifact 40
$global:Api.artifactErrors = 2
Invoke-Poll $sb | Out-Null; Invoke-Poll $sb | Out-Null
Expect 'two GitHub API errors in a row -> not seen, nothing deployed, logged for retry' { (Seen $sb) -notcontains '40' -and (Deploys $sb) -eq 0 -and (Log-Text $sb) -match 'transient error 2/5' }
Expect 'transient errors are not reported as a final failure' { @(Statuses $sb '40' | Where-Object { $_.state -eq 'failure' }).Count -eq 0 }
Invoke-Poll $sb | Out-Null
Expect 'API recovers -> the run deploys (recovery after errors)' { (Deploys $sb) -eq 1 -and (Seen $sb) -contains '40' }

$sb = New-Sandbox 'transient-forever'
$global:Api.runs = @(New-Run 41); Add-GoodJobs 41; Add-Artifact 41
$global:Api.artifactAlwaysFail = $true
1..4 | ForEach-Object { Invoke-Poll $sb | Out-Null }
Expect 'four transient failures -> still retrying (not seen)' { (Seen $sb) -notcontains '41' }
Invoke-Poll $sb | Out-Null
Expect 'fifth transient failure -> given up: recorded as seen, reported failure "gave up", logged' { $s = Statuses $sb '41'; (Seen $sb) -contains '41' -and $s[-1].state -eq 'failure' -and $s[-1].description -like '*gave up after 5*' -and (Log-Text $sb) -match 'gave up' }
$global:Api.artifactAlwaysFail = $false; $n = $global:Api.statuses.Count; Invoke-Poll $sb | Out-Null
Expect 'after giving up the run is ignored (no loop, no extra statuses, no deploy)' { $global:Api.statuses.Count -eq $n -and (Deploys $sb) -eq 0 }

$sb = New-Sandbox 'redirect-missing'
$global:Api.runs = @(New-Run 42); Add-GoodJobs 42; Add-Artifact 42
$global:Api.noRedirect = $true; Invoke-Poll $sb | Out-Null
Expect 'download redirect missing (artifact not finalized) -> transient retry, not final' { (Seen $sb) -notcontains '42' -and (Log-Text $sb) -match 'transient error 1/5' }
$global:Api.noRedirect = $false; Invoke-Poll $sb | Out-Null
Expect 'redirect appears -> deployed' { (Deploys $sb) -eq 1 }

$sb = New-Sandbox 'never-ready'
$global:Api.runs = @(New-Run 43 -ageMinutes 95); Add-GoodJobs 43
Invoke-Poll $sb | Out-Null
Expect 'BOUNDED WAIT: no artifact and the run is older than 90 minutes -> rejected, seen, reported' { $s = Statuses $sb '43'; (Seen $sb) -contains '43' -and $s[-1].state -eq 'failure' -and $s[-1].description -like '*too old*' -and (Deploys $sb) -eq 0 }

# ========================================================= 5. provenance failures are final =====================================
$sb = New-Sandbox 'bad-actor'
$global:Api.runs = @(New-Run 50 -actor 'mallory'); Add-GoodJobs 50; Add-Artifact 50
Invoke-Poll $sb | Out-Null
Expect 'actor not in allowed-actors.txt -> rejected, seen, nothing deployed' { (Seen $sb) -contains '50' -and (Deploys $sb) -eq 0 -and (Statuses $sb '50')[-1].description -like '*not in allowed-actors*' }

$sb = New-Sandbox 'bad-branch'
$global:Api.runs = @(New-Run 51 -branch 'feature/x'); Add-GoodJobs 51; Add-Artifact 51
Invoke-Poll $sb | Out-Null
Expect 'run from a non-staging branch -> rejected' { (Seen $sb) -contains '51' -and (Deploys $sb) -eq 0 }

$sb = New-Sandbox 'bad-digest'
$global:Api.runs = @(New-Run 52); Add-GoodJobs 52; Add-Artifact 52 -digestOverride ('sha256:' + ('0' * 64))
Invoke-Poll $sb | Out-Null
Expect 'artifact bytes differ from the reported digest -> rejected, never deployed' { (Seen $sb) -contains '52' -and (Deploys $sb) -eq 0 -and (Statuses $sb '52')[-1].description -like '*digest*' }

$sb = New-Sandbox 'bad-meta-run'
$global:Api.runs = @(New-Run 53); Add-GoodJobs 53; Add-Artifact 53 -metaOverride @{ run = '999' }
Invoke-Poll $sb | Out-Null
Expect 'meta.json of another run -> rejected' { (Seen $sb) -contains '53' -and (Deploys $sb) -eq 0 }

$sb = New-Sandbox 'no-baseline'
$global:Api.runs = @(New-Run 54); Add-GoodJobs 54; Add-Artifact 54 -metaOverride @{ baseline_source = 'verified-tag:staging-20261101-120000-abcdef1' }
Invoke-Poll $sb | Out-Null
Expect 'BASELINE kept: claims a verified previous release but the server has no current.json -> rejected, nothing deployed' { (Seen $sb) -contains '54' -and (Deploys $sb) -eq 0 -and (Statuses $sb '54')[-1].description -like '*current.json*' }

$sb = New-Sandbox 'bootstrap-twice'
Set-Content (Join-Path $sb.Releases 'current.json') '{"sha":"x"}'
$global:Api.runs = @(New-Run 55); Add-GoodJobs 55; Add-Artifact 55
Invoke-Poll $sb | Out-Null
Expect 'BOOTSTRAP kept: bootstrap baseline is refused once current.json exists' { (Seen $sb) -contains '55' -and (Deploys $sb) -eq 0 -and (Statuses $sb '55')[-1].description -like '*FIRST release*' }

$sb = New-Sandbox 'bad-migration-name'
$global:Api.runs = @(New-Run 56); Add-GoodJobs 56; Add-Artifact 56 -metaOverride @{ migrations = @('..\..\evil') }
Invoke-Poll $sb | Out-Null
Expect 'MIGRATION APPROVAL kept: invalid migration name in meta.json -> rejected' { (Seen $sb) -contains '56' -and (Deploys $sb) -eq 0 }

$sb = New-Sandbox 'no-migrations-field'
$global:Api.runs = @(New-Run 57); Add-GoodJobs 57; Add-Artifact 57
# rebuild the artifact WITHOUT the migrations property
$w = Join-Path $base 'nomig'; New-Item -ItemType Directory -Path $w | Out-Null
Set-Content (Join-Path $w 'backend.zip') 'p'; $o = [ordered]@{ sha = $SHA; sha256 = (Get-FileHash (Join-Path $w 'backend.zip') -Algorithm SHA256).Hash.ToLower(); mode = 'deploy'; run = '57'; baseline_sha = $BASESHA; baseline_source = 'bootstrap-attested' }
($o | ConvertTo-Json) | Set-Content (Join-Path $w 'meta.json') -Encoding ASCII
$wrap = Join-Path $w 'wrap.zip'; $za = [IO.Compression.ZipFile]::Open($wrap, 'Create')
try { foreach ($n in 'backend.zip', 'meta.json') { [void][IO.Compression.ZipFileExtensions]::CreateEntryFromFile($za, (Join-Path $w $n), $n) } } finally { $za.Dispose() }
$global:Api.zipFor['57'] = $wrap; $global:CurrentArtifactRun = 57; $global:Api.artifacts['57'][0].digest = 'sha256:' + (Get-FileHash $wrap -Algorithm SHA256).Hash.ToLower()
Invoke-Poll $sb | Out-Null
Expect 'artifact without the reviewed migration list -> rejected (fail closed)' { (Seen $sb) -contains '57' -and (Deploys $sb) -eq 0 }

$sb = New-Sandbox 'rollback-wrong-workflow'
$global:Api.runs = @(New-Run 58); Add-GoodJobs 58; Add-Artifact 58 -mode 'rollback'
Invoke-Poll $sb | Out-Null
Expect 'rollback artifact from the deploy workflow -> rejected' { (Seen $sb) -contains '58' -and (Deploys $sb) -eq 0 }

$sb = New-Sandbox 'not-on-staging'
$global:Api.runs = @(New-Run 59); Add-GoodJobs 59; Add-Artifact 59; $global:Api.compare = 'diverged'
Invoke-Poll $sb | Out-Null
Expect 'commit not on staging -> rejected' { (Seen $sb) -contains '59' -and (Deploys $sb) -eq 0 }

# ========================================================= 6. deployment failure and duplicates =================================
$sb = New-Sandbox 'deploy-fails'
$global:Api.runs = @(New-Run 60); Add-GoodJobs 60; Add-Artifact 60
Set-Content (Join-Path $sb.Admin 'fail.flag') '1'
$f1 = Invoke-Poll $sb; Invoke-Poll $sb | Out-Null; Invoke-Poll $sb | Out-Null
Expect 'failed deployment is reported to GitHub as failure with the server result' { $s = Statuses $sb '60'; $s[-1].state -eq 'failure' -and $s[-1].description -like '*failed: failed reason=smoke*' }
Expect 'failed deployment is final: exactly ONE attempt, never retried automatically' { (Deploys $sb) -eq 1 -and (Seen $sb) -contains '60' }
Expect 'failed deployment is logged' { (Log-Text $sb) -match 'run 60 deploy FAILED \(exit 3\)' }

$sb = New-Sandbox 'older-deferred'
$global:Api.runs = @((New-Run 70 -ageMinutes 20), (New-Run 71 -ageMinutes 5)); Add-GoodJobs 70; Add-GoodJobs 71; Add-Artifact 71
Invoke-Poll $sb | Out-Null
Expect 'an older run still waiting for its artifact does not block a newer, ready run' { (Deploys $sb) -eq 1 -and (Seen $sb) -contains '71' -and (Seen $sb) -notcontains '70' }

$sb = New-Sandbox 'one-per-poll'
$global:Api.runs = @((New-Run 72 -ageMinutes 9), (New-Run 73 -ageMinutes 5)); Add-GoodJobs 72; Add-GoodJobs 73; Add-Artifact 72; Add-Artifact 73
Invoke-Poll $sb | Out-Null
Expect 'at most ONE deployment per poll (oldest first)' { (Deploys $sb) -eq 1 -and (Seen $sb) -contains '72' -and (Seen $sb) -notcontains '73' }
Invoke-Poll $sb | Out-Null
Expect 'the second run is deployed on the next poll, sequentially' { (Deploys $sb) -eq 2 -and (Seen $sb) -contains '73' }

$sb = New-Sandbox 'already-seen'
Add-SeenRun $sb.Seen '80'
$global:Api.runs = @(New-Run 80); Add-GoodJobs 80; Add-Artifact 80
Invoke-Poll $sb | Out-Null
Expect 'a run already in seen-runs.txt (earlier attempt, also after a crash) is never deployed again' { (Deploys $sb) -eq 0 }

# ========================================================= 7. lock and permissions =============================================
$sb = New-Sandbox 'locked'
$global:Api.runs = @(New-Run 90); Add-GoodJobs 90; Add-Artifact 90
$held = [IO.File]::Open((Join-Path $sb.Root 'pull.lock'), 'OpenOrCreate', 'ReadWrite', 'None')
try { $rl = Invoke-Poll $sb } finally { $held.Dispose() }
Expect 'CONCURRENCY: another instance holds pull.lock -> exit 0, no API call, nothing deployed' { $rl.Code -eq 0 -and $global:Api.calls -eq 0 -and (Deploys $sb) -eq 0 }
Expect 'a busy lock is logged as such (not as a permission error)' { (Log-Text $sb) -match 'another poller instance holds pull.lock' -and (Log-Text $sb) -notmatch 'CANNOT OPEN' }
$rl2 = Invoke-Poll $sb
Expect 'lock released -> the next poll works and deploys' { $rl2.Code -eq 0 -and (Deploys $sb) -eq 1 }
Expect 'lock is released at the end of a poll (can be opened exclusively again)' { try { $x = [IO.File]::Open((Join-Path $sb.Root 'pull.lock'), 'Open', 'ReadWrite', 'None'); $x.Dispose(); $true } catch { $false } }

$sb = New-Sandbox 'lock-unopenable'
$global:Api.runs = @(New-Run 91); Add-GoodJobs 91; Add-Artifact 91
New-Item -ItemType Directory -Path (Join-Path $sb.Root 'pull.lock') | Out-Null     # a directory where the lock file should be: cannot be opened as a file
$rl = Invoke-Poll $sb
Expect 'PERMISSIONS: a lock file that cannot be opened -> exit 1 (visible in Task Scheduler), loud log with the fix, nothing deployed' { $rl.Code -eq 1 -and (Log-Text $sb) -match 'CANNOT OPEN' -and (Log-Text $sb) -match 'Modify' -and $global:Api.calls -eq 0 -and (Deploys $sb) -eq 0 }

$sb = New-Sandbox 'seen-unwritable'
$global:Api.runs = @(New-Run 92); Add-GoodJobs 92; Add-Artifact 92
New-Item -ItemType Directory -Path $sb.Seen | Out-Null                            # seen-runs.txt is a directory: it can be neither read nor written
$rs = Invoke-Poll $sb
Expect 'NO DUPLICATE GUARD -> NO DEPLOYMENT: seen-runs.txt unusable -> exit 1, logged, nothing deployed' { $rs.Code -eq 1 -and (Deploys $sb) -eq 0 -and (Log-Text $sb) -match 'poll failed' }

$sb = New-Sandbox 'api-down'
$global:Api.listFails = $true
$ra = Invoke-Poll $sb
Expect 'run list unavailable -> exit 1 with a log line (no silent crash)' { $ra.Code -eq 1 -and (Log-Text $sb) -match 'poll failed: .*503' }

$sb = New-Sandbox 'unconfigured'
Remove-Item (Join-Path $sb.Admin 'secrets\github-deploy.token')
$global:Api.runs = @(New-Run 93); Add-GoodJobs 93; Add-Artifact 93
$rc = Invoke-Poll $sb
Expect 'no token file -> does nothing (exit 0, no API call, no deploy)' { $rc.Code -eq 0 -and $global:Api.calls -eq 0 -and (Deploys $sb) -eq 0 }

# ========================================================= 7b. Staging Deploy #23: a child failure must be explained =====================
function Show-All($sb, [string]$id) { (Log-Text $sb) + "`n" + ((Statuses $sb $id | ForEach-Object { $_.description }) -join "`n") }
$sb = New-Sandbox 'child-error'
$script:Api.runs = @(New-Run 100); Add-GoodJobs 100; Add-Artifact 100
Set-Content (Join-Path $sb.Admin 'fail.flag') 'error'
Invoke-Poll $sb | Out-Null
$all = Show-All $sb '100'; $outLog = Join-Path $sb.Root 'deploy-logs\pull-run-100.output.log'
Expect '#23: the GitHub status carries the stage and reason of the failed deployment, not just "failed"' { $s = (Statuses $sb '100')[-1]; $s.state -eq 'failure' -and $s.description -like '*FAILED_EARLY*' -and $s.description -like '*stage=lock*' }
Expect '#23: the poller log carries the result, the reason and where the sanitized child output is' { (Log-Text $sb) -match 'deploy FAILED \(exit 1\) result=FAILED_EARLY reason=stage=lock; UnauthorizedAccessException' -and (Log-Text $sb) -match 'pull-run-100\.output\.log' }
Expect '#23: the sanitized child output is saved for the run' { (Test-Path $outLog) -and (Get-Content $outLog -Raw) -match 'DEPLOY_ERROR=stage=lock' }
Expect '#23: no token, signed URL or signature in the log, the statuses or the saved output' { ($all + (Get-Content $outLog -Raw)) -notmatch 'SECRETSIG|ghp_FAKE|pipelines\.actions' }
Expect '#23: a failed deployment is still final (one attempt) and the PREVIOUS value of FAILED_EARLY is handled' { (Deploys $sb) -eq 1 -and (Seen $sb) -contains '100' }

$sb = New-Sandbox 'child-crash'
$script:Api.runs = @(New-Run 101); Add-GoodJobs 101; Add-Artifact 101
Set-Content (Join-Path $sb.Admin 'fail.flag') 'crash'
Invoke-Poll $sb | Out-Null
Expect 'child that dies with a raw PowerShell error and NO DEPLOY_RESULT: status says so and shows the last error line' { $d = (Statuses $sb '101')[-1].description; $d -like '*no DEPLOY_RESULT, exit 1*' -and $d -like '*Foo-Bar*' }
Expect 'raw child error text is sanitized too (Bearer value)' { (Show-All $sb '101') -notmatch 'abcdefgh12345678' }

$sb = New-Sandbox 'child-silent'
$script:Api.runs = @(New-Run 102); Add-GoodJobs 102; Add-Artifact 102
Set-Content (Join-Path $sb.Admin 'fail.flag') 'silent'
Invoke-Poll $sb | Out-Null
Expect 'child that prints nothing at all: the status still says the exit code and that there was no output' { $d = (Statuses $sb '102')[-1].description; $d -like '*no DEPLOY_RESULT, exit 1*' -and $d -like '*no output*' }

# deploy.lock is checked BEFORE the run is claimed: the same run continues once an admin fixes the ACL
$sb = New-Sandbox 'deploylock-denied'
$script:Api.runs = @(New-Run 103); Add-GoodJobs 103; Add-Artifact 103
$dl = Join-Path $sb.Root 'deploy.lock'; Set-Content $dl 'x'
$me = [Security.Principal.WindowsIdentity]::GetCurrent().Name; $acl = Get-Acl $dl; $rule = New-Object Security.AccessControl.FileSystemAccessRule($me, 'FullControl', 'Deny'); $acl.AddAccessRule($rule); Set-Acl $dl $acl
Invoke-Poll $sb | Out-Null
Expect '#23: deploy.lock not openable (REAL access denied) -> the run is deferred, NOT claimed, nothing deployed' { (Seen $sb) -notcontains '103' -and (Deploys $sb) -eq 0 }
Expect '#23: the permission problem is reported to GitHub once, with the fix' { $s = Statuses $sb '103'; $s.Count -eq 1 -and $s[0].state -eq 'pending' -and $s[0].description -like '*deploy.lock*access denied*Modify*' }
$acl = Get-Acl $dl; [void]$acl.RemoveAccessRule($rule); Set-Acl $dl $acl
Invoke-Poll $sb | Out-Null
Expect 'after the ACL is fixed the SAME run is deployed' { (Deploys $sb) -eq 1 -and (Seen $sb) -contains '103' }

$sb = New-Sandbox 'deploylock-busy'
$script:Api.runs = @(New-Run 104); Add-GoodJobs 104; Add-Artifact 104
$held = [IO.File]::Open((Join-Path $sb.Root 'deploy.lock'), 'OpenOrCreate', 'ReadWrite', 'None')
try { Invoke-Poll $sb | Out-Null } finally { $held.Dispose() }
Expect 'deploy.lock held by another deployment -> deferred, not claimed' { (Seen $sb) -notcontains '104' -and (Deploys $sb) -eq 0 -and (Statuses $sb '104')[0].description -like '*held by another deployment*' }

# pure helpers
Expect 'Test-LockAccess: free file -> ok' { (Test-LockAccess (Join-Path $u 'free.lock')).State -eq 'ok' }
Expect 'Test-LockAccess: missing folder -> other, message names only the file' { $r = Test-LockAccess (Join-Path $u 'nodir\x.lock'); $r.State -eq 'other' -and $r.Message -notmatch 'nodir' }
Expect 'Get-DeployFailureSummary: DEPLOY_ERROR line wins; sanitized' { $s = Get-DeployFailureSummary @('noise', 'DEPLOY_ERROR=stage=backup; IOException; failed at https://x.example/a?sig=1', 'DEPLOY_RESULT=FAILED;PREVIOUS=abc') @(); $s.Reason -like 'stage=backup; IOException; failed at*' -and $s.Reason -notmatch 'x\.example|sig=' -and $s.Result -eq 'DEPLOY_RESULT=FAILED;PREVIOUS=abc' }
Expect 'Get-DeployFailureSummary: without DEPLOY_ERROR the last meaningful line is the reason, PowerShell position noise is skipped' { $s = Get-DeployFailureSummary @('boom happened', 'At line:1 char:5', '+ CategoryInfo : x') @(); $s.Reason -eq 'boom happened' }
Expect 'Get-DeployFailureSummary: empty output -> empty reason' { (Get-DeployFailureSummary @() @()).Reason -eq '' }

# ========================================================= 8. structure of the poller (guards against re-introducing the bug) ==========
$src = Get-Content $Poller -Raw
$code = ($src -replace '(?m)^\s*#.*$', '') -replace '(?s)<#.*?#>', ''
Expect 'the run is no longer recorded the moment it is noticed (no Add-Content to the seen file)' { $code -notmatch 'Add-Content\s+\$seenFile' }
Expect 'the only places a run id is recorded are the reject path and the claim' { ([regex]::Matches($code, 'Add-SeenRun \$seenFile \$runId')).Count -eq 2 }
Expect 'the claim happens AFTER the artifact check, the job check, the digest check, the baseline and migration checks - and BEFORE Deploy-Backend' {
  $iArt = $code.IndexOf("'backend-release'"); $iJobs = $code.IndexOf('Get-JobsVerdict'); $iDig = $code.IndexOf('do not match the digest'); $iBase = $code.IndexOf('Assert-DeploymentBaseline'); $iMig = $code.IndexOf('approved-migrations.txt')
  $iClaim = $code.IndexOf('# CLAIM'); if ($iClaim -lt 0) { $iClaim = $code.IndexOf('Add-SeenRun $seenFile $runId } catch') }
  $iDep = $code.IndexOf("'Deploy-Backend.ps1'")
  $iArt -ge 0 -and $iJobs -gt $iArt -and $iDig -gt $iJobs -and $iBase -gt $iDig -and $iMig -gt $iBase -and $iClaim -gt $iMig -and $iDep -gt $iClaim
}
Expect 'an empty artifact list defers instead of exiting' { $code -match 'if \(\$arts\.Count -eq 0\) \{ return \(Defer' -and $code -notmatch 'if \(-not \$arts\) \{ exit 0 \}' }
Expect 'status reporting failures are logged, not swallowed' { $code -match 'function Report' -and $code -match "could not report" -and $code -notmatch 'try \{ Set-Status \$sha .failure. "\$tag \$msg" \} catch \{ \}' }
Expect 'the lock failure is diagnosed (busy vs denied) instead of a silent exit 0' { $code -match 'Get-LockFailureKind' -and $code -notmatch 'catch \{ exit 0 \}' }
Expect 'the poller no longer reads a redirect from $_.Exception.Response, no longer calls Invoke-WebRequest / Invoke-RestMethod for the artifact, and extracts the digest with [regex]::Match' { $code -notmatch 'Exception\.Response' -and $code -notmatch 'Invoke-WebRequest' -and $code -match '\[regex\]::Match\(\[string\]\$art\.digest' -and $code -match 'Get-ArtifactRedirect' -and $code -match 'Save-SignedUrl' }
Expect 'digest verification is intact: the reported sha256 is required, the downloaded bytes are hashed against it, https is required for the signed URL' { $code -match "\^sha256:" -and $code -match 'artifact bytes do not match the digest GitHub reports' -and $code -match "\`$loc -like 'https://\*'" -and $code.IndexOf('Save-SignedUrl') -lt $code.IndexOf('do not match the digest') }
Expect 'every log line and status description goes through Protect-LogText' { $code -match 'function Log\(\[string\]\$m\) \{ \$m = Protect-LogText' -and $code -match '\$desc = Protect-LogText' }
Expect 'the poller still runs only the fixed admin-owned Deploy-Backend.ps1' { $code -match "Join-Path \`$Admin 'Deploy-Backend\.ps1'" }

try { $listener.Stop(); $srvPs.Dispose(); $srvRs.Dispose() } catch { }
Remove-Item $base -Recurse -Force -ErrorAction SilentlyContinue
Write-Host ''
Write-Host "Test-PullDeploy: $($ran - $fail) passed, $fail failed ($ran checks)"
if ($ran -lt $MinChecks) { Write-Host "FAIL  only $ran checks ran (expected at least $MinChecks): the suite did not execute fully" -ForegroundColor Red; exit 1 }
if ($fail -gt 0) { exit 1 }
exit 0





