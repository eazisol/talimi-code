<#
.SYNOPSIS
  Pull-based Talimi staging deployer. Runs every minute as scheduled task \Talimi\Pull-Deploy under svc-talimi-deploy
  (a standard user). NO GitHub Actions runner exists on this server and no workflow code ever executes here.

.DESCRIPTION
  Trust model (GitHub Free private repo: no branch protection, no required reviewers, no artifact attestations):
  the controls that CANNOT be edited by someone with repo write access live on THIS server, in C:\Talimi-Admin.

  A candidate is an in-progress GitHub Actions RUN. It is deployed only if ALL of these hold:
    1. run.repository == expected repo, head_repository == same repo (no forks), event is push|workflow_dispatch
    2. run.head_branch == 'staging' and run.path is the staging-deploy or staging-rollback workflow file
    3. run.triggering_actor.login is listed in C:\Talimi-Admin\allowed-actors.txt   (server-side allowlist)
    4. run is in_progress and was created < 90 minutes ago (no replay of old runs)
    5. the artifact 'backend-release' belongs to THAT run (artifact bytes are immutable and run-bound; a release asset
       or comment can be edited by any writer, a run artifact cannot be modified in place)
    6. the downloaded artifact's SHA-256 equals the digest GitHub reports for it, and the inner backend.zip equals
       the sha256 in meta.json
    7. mode deploy:   meta.sha == run.head_sha, and CI jobs ('CI checks / ...') and the migration gate all succeeded
       mode rollback: run is the rollback workflow, meta.sha is an ancestor of staging AND carries a staging-* release tag
    8. the commit is on the staging branch (compare API)
  Each run id is attempted once: it is recorded in seen-runs.txt when it is REJECTED or CLAIMED for deployment, never merely
  because it was noticed. A run whose artifact is not uploaded yet (the build job is still running) is DEFERRED and looked at
  again on the next poll, bounded by check 4 (90 minutes) and by a retry limit for transient GitHub/network errors
  (see PullDeployState.ps1). Fails closed: any missing field = no deploy. Every rejection and give-up is logged and reported
  as a commit status.
  Progress is reported as commit status 'talimi/staging-backend'; the workflow additionally verifies the LIVE site SHA,
  so a forged status cannot produce a green release.

  Honest limit: anyone who can push to 'staging' AND is in allowed-actors can deploy. Anyone with repo write access can
  also read repository secrets from a workflow on another branch (no environment protection on Free private repos).
#>
[CmdletBinding()]
param(
  [string]$Root  = 'C:\Talimi-Staging',
  [string]$Admin = 'C:\Talimi-Admin',
  [string]$Repo  = 'eazisol/talimi-code'
)
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'MigrationGate.ps1')                    # baseline + approved-migration assertions (pure functions)
. (Join-Path $PSScriptRoot 'PullDeployState.ps1')                  # seen/deferred run bookkeeping, job verdict, lock diagnosis (pure functions)
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
$MaxTransientErrors = 5                                            # API / network / download errors tolerated per run before it is rejected
$Releases = Join-Path $Root 'releases'
$LogDir = Join-Path $Root 'deploy-logs'
function Log([string]$m) { $m = Protect-LogText $m @($token); try { Add-Content (Join-Path $LogDir 'pull-deploy.log') ("[{0}] {1}" -f (Get-Date -Format s), $m) } catch { [Console]::Error.WriteLine($m) } }
try { New-Item -ItemType Directory -Force -Path $Releases, $LogDir | Out-Null } catch { [Console]::Error.WriteLine("pull-deploy: cannot create $Releases / $LogDir : $($_.Exception.Message)"); exit 1 }
$tokenFile = Join-Path $Admin 'secrets\github-deploy.token'
$allowFile = Join-Path $Admin 'allowed-actors.txt'
if (-not (Test-Path $tokenFile) -or -not (Test-Path $allowFile)) { exit 0 }          # not configured: do nothing
$allowed = @(Get-Content $allowFile | ForEach-Object { $_.Trim().ToLower() } | Where-Object { $_ -and -not $_.StartsWith('#') })
if ($allowed.Count -eq 0) { exit 0 }
$token = (Get-Content $tokenFile -Raw).Trim()
$h = @{ Authorization = "Bearer $token"; Accept = 'application/vnd.github+json'; 'X-GitHub-Api-Version' = '2022-11-28'; 'User-Agent' = 'talimi-pull-deployer' }
$api = "https://api.github.com/repos/$Repo"
$okPaths = @('.github/workflows/staging-deploy.yml', '.github/workflows/staging-rollback.yml')

# single instance: one poller at a time. A busy lock is normal; a lock that CANNOT BE OPENED is a permission problem and must be loud.
$lockPath = Join-Path $Root 'pull.lock'
$lock = $null
try { $lock = [IO.File]::Open($lockPath, 'OpenOrCreate', 'ReadWrite', 'None') }
catch {
  $kind = Get-LockFailureKind $_.Exception
  if ($kind -eq 'busy') { Log 'another poller instance holds pull.lock; skipping this poll'; exit 0 }
  Log "CANNOT OPEN $lockPath ($kind): $($_.Exception.Message -replace '[\r\n]+', ' ') - the deploy account needs Modify on that file (docs/release/PULL-DEPLOY-POLLER.md)"
  exit 1
}
$seenFile = Join-Path $Releases 'seen-runs.txt'

function Set-Status([string]$sha, [string]$state, [string]$desc) {
  $desc = Protect-LogText $desc @($token)
  $body = @{ state = $state; context = 'talimi/staging-backend'; description = $desc.Substring(0, [math]::Min(140, $desc.Length)) } | ConvertTo-Json
  Invoke-RestMethod "$api/statuses/$sha" -Method Post -Headers $h -Body $body -ContentType 'application/json' | Out-Null
}
# a status that cannot be posted is logged, never silently dropped (the deploy workflow then times out visibly instead of hanging unexplained)
function Report([string]$sha, [string]$state, [string]$desc) {
  try { Set-Status $sha $state $desc } catch { Log "could not report '$state' for ${sha}: $($_.Exception.Message -replace '[\r\n]+', ' ')" }
}
function Need([bool]$cond, [string]$why) { if (-not $cond) { throw "provenance: $why" } }

# Not ready yet: remember that we looked (this is NOT an attempt), tell GitHub once, log now and then, try again on the next poll.
function Defer($run, $st, [string]$stateFile, [string]$sha, [string]$tag, [string]$why) {
  $st.polls++
  if (-not $st.notified) { Report $sha 'pending' "$tag $why"; $st.notified = $true }
  if ($st.polls -eq 1 -or $st.polls % 5 -eq 0) { Log "run $($run.id) deferred (poll $($st.polls)): $why" }
  Save-RunState $stateFile $st
  return 'deferred'
}

# Returns 'deployed' | 'failed' | 'rejected' (the run is finished) or 'deferred' (not ready / transient: look again next poll).
function Invoke-Run($run) {
  $runId = [string]$run.id; $tag = "run=$runId"
  $sha = $run.head_sha
  $stateFile = Join-Path $Releases "run-state-$runId.json"
  $st = Get-RunState $stateFile
  $claimed = $false
  try {
    # 1-4: who/where/when (final when they fail)
    Need ($run.repository.full_name -eq $Repo -and $run.head_repository.full_name -eq $Repo) 'repository or fork mismatch'
    Need ($run.event -in @('push', 'workflow_dispatch')) "event $($run.event)"
    Need ($run.head_branch -eq 'staging') 'not the staging branch'
    Need ($allowed -contains $run.triggering_actor.login.ToLower()) "actor '$($run.triggering_actor.login)' not in allowed-actors.txt"
    Need (([datetime]::UtcNow - ([datetime]$run.created_at).ToUniversalTime()).TotalMinutes -lt 90) 'run is too old (no artifact within 90 minutes)'

    # 5: artifact bound to this run. Not uploaded yet = the build job is still running: DEFER (this is not an attempt)
    $arts = @((Invoke-RestMethod "$api/actions/runs/$runId/artifacts" -Headers $h).artifacts | Where-Object { $_.name -eq 'backend-release' -and -not $_.expired })
    if ($arts.Count -eq 0) { return (Defer $run $st $stateFile $sha $tag 'waiting for the backend-release artifact (build job still running)') }
    Need ($arts.Count -eq 1) 'more than one backend-release artifact'
    $art = $arts[0]
    Need ($art.workflow_run.id -eq $run.id -and $art.workflow_run.head_sha -eq $sha) 'artifact is not bound to this run'
    $dm = [regex]::Match([string]$art.digest, '^sha256:([0-9a-f]{64})$')            # explicit match object: no dependence on the automatic $Matches variable
    Need $dm.Success 'GitHub did not report an artifact digest (refusing unverifiable artifact)'
    $wantDigest = $dm.Groups[1].Value

    # 7a: the CI jobs and the migration gate of a deploy run. Still running / not reported yet = DEFER; finished without success = final.
    $isDeployRun = ($run.path -eq '.github/workflows/staging-deploy.yml')
    if ($isDeployRun) {
      $jobs = (Invoke-RestMethod "$api/actions/runs/$runId/jobs?per_page=100" -Headers $h).jobs
      $verdict = Get-JobsVerdict $jobs
      if ($verdict.State -eq 'wait') { return (Defer $run $st $stateFile $sha $tag "waiting for the run's checks ($($verdict.Why))") }
      Need ($verdict.State -eq 'ready') $verdict.Why
    }

    # 7b: Deploy-Backend.ps1 must be able to take ITS lock (C:\Talimi-Staging\deploy.lock). A permission problem here used to fail the
    # deployment before it could log anything (Staging Deploy #23). Defer (the same run continues once an admin fixes the ACL) instead of claiming.
    $lockProbe = Test-LockAccess (Join-Path $Root 'deploy.lock')
    if ($lockProbe.State -ne 'ok') { return (Defer $run $st $stateFile $sha $tag "waiting: $($lockProbe.Message)") }

    # 6: download + digest
    $wrap = Join-Path $Releases "incoming-$runId.zip"
    # Network problems and HTTP errors throw sanitized, non-'provenance' messages (transient: retried, bounded). The signed URL is a
    # short-lived credential: it is never logged or reported (Protect-LogText), and no Authorization header is sent to it.
    $loc = Get-ArtifactRedirect "$api/actions/artifacts/$($art.id)/zip" $h
    Need ($loc -like 'https://*') 'artifact download location is not an https URL (refusing)'
    Save-SignedUrl $loc $wrap
    Need ((Get-FileHash $wrap -Algorithm SHA256).Hash.ToLower() -eq $wantDigest) 'artifact bytes do not match the digest GitHub reports'

    # unpack wrapper (zip-slip safe) -> meta.json + backend.zip
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    $tmp = Join-Path $Releases "incoming-$runId"
    if (Test-Path $tmp) { Remove-Item $tmp -Recurse -Force }
    New-Item -ItemType Directory -Path $tmp | Out-Null
    $za = [IO.Compression.ZipFile]::OpenRead($wrap)
    try {
      foreach ($e in $za.Entries) { Need ($e.FullName -in @('backend.zip', 'meta.json')) "unexpected entry $($e.FullName)" }
      foreach ($e in $za.Entries) { [IO.Compression.ZipFileExtensions]::ExtractToFile($e, (Join-Path $tmp $e.FullName)) }
    } finally { $za.Dispose() }
    $meta = Get-Content (Join-Path $tmp 'meta.json') -Raw | ConvertFrom-Json
    $zip = Join-Path $tmp 'backend.zip'
    Need ($meta.sha -match '^[0-9a-f]{40}$' -and $meta.sha256 -match '^[0-9a-f]{64}$' -and $meta.mode -in @('deploy', 'rollback')) 'meta.json malformed'
    Need ((Get-FileHash $zip -Algorithm SHA256).Hash.ToLower() -eq $meta.sha256) 'backend.zip does not match meta.json'
    Need ($meta.run -eq $runId) 'meta.json belongs to another run'
    $sha = $meta.sha

    # 7-8: what the run proved
    $cmp = Invoke-RestMethod "$api/compare/staging...$sha" -Headers $h
    Need ($cmp.status -in @('identical', 'behind')) "commit is not on staging (compare: $($cmp.status))"
    if ($meta.mode -eq 'deploy') {
      Need ($run.path -eq '.github/workflows/staging-deploy.yml') 'deploy artifact from a non-deploy workflow'
      Need ($meta.sha -eq $run.head_sha) 'artifact commit differs from the run commit'
      # trustworthy baseline + the migration list the gate reviewed (fail closed on artifacts built without them)
      Need ($meta.PSObject.Properties['baseline_sha'] -and $meta.PSObject.Properties['baseline_source'] -and $meta.PSObject.Properties['migrations']) 'meta.json lacks the verified migration baseline (artifact built without the baseline gate)'
      try { Assert-DeploymentBaseline ([string]$meta.baseline_source) ([string]$meta.baseline_sha) (Test-Path (Join-Path $Releases 'current.json')) } catch { Need $false $_.Exception.Message }
      $approvedNames = @($meta.migrations | Where-Object { $_ })
      foreach ($n in $approvedNames) { Need ([string]$n -cmatch '^[0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]{6}_[A-Za-z0-9_]+$') "invalid migration name in meta.json: $n" }
      $approvedFile = Join-Path $tmp 'approved-migrations.txt'
      [IO.File]::WriteAllLines($approvedFile, [string[]]$approvedNames)            # an empty list is a valid, explicit "no migrations approved"
    } else {
      Need ($run.path -eq '.github/workflows/staging-rollback.yml') 'rollback artifact from a non-rollback workflow'
      $sha7 = $sha.Substring(0, 7)
      $refs = Invoke-RestMethod "$api/git/matching-refs/tags/staging-?per_page=100" -Headers $h
      $hit = @($refs | Where-Object { $_.ref -like "*-$sha7" })
      Need ($hit.Count -ge 1) 'rollback target has no staging-* release tag (was never a verified release)'
      $tobj = $hit[0].object
      if ($tobj.type -eq 'tag') { $tobj = (Invoke-RestMethod $tobj.url -Headers $h).object }
      Need ($tobj.sha -eq $sha) 'release tag does not point at the rollback commit'
    }

    # CLAIM: everything is verified and the next step changes the server. From here on the run is final - it is never attempted twice, even
    # if this process dies. Written (and read back) BEFORE Deploy-Backend.ps1 starts; if it cannot be recorded, nothing is deployed.
    try { Add-SeenRun $seenFile $runId } catch { Need $false "cannot record the run as attempted, refusing to deploy without the duplicate guard ($($_.Exception.Message))" }
    $claimed = $true
    Remove-RunState $stateFile
    Log "run $runId claimed for deployment (sha $sha, mode $($meta.mode))"

    Set-Status $sha 'pending' "$tag deploying"
    $a2 = @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', (Join-Path $Admin 'Deploy-Backend.ps1'), '-Sha', $sha, '-ReleaseZip', $zip)
    if ($meta.mode -eq 'rollback') { $a2 += '-SkipMigrations' } else { $a2 += @('-ApprovedMigrationsFile', $approvedFile) }
    # Windows PowerShell 5.1 turns ANY stderr line of a native command into a TERMINATING error while $ErrorActionPreference is 'Stop' (it is, script-wide).
    # That would abort this handler mid-way and replace the child's real result with the raw error text. Collect the output under 'Continue' instead.
    $oldEap = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    try { $out = @(& powershell.exe @a2 2>&1 | ForEach-Object { "$_" }); $code = $LASTEXITCODE } finally { $ErrorActionPreference = $oldEap }
    # whatever the child printed (stdout AND stderr), sanitized: the run's own record of WHY it failed, even when Deploy-Backend.ps1 could not write its own log
    $sum = Get-DeployFailureSummary $out @($token)
    $line = $sum.Result
    $prev = if ($line -and ($line -match 'PREVIOUS=([^\s;]+)')) { $matches[1] } else { 'unknown' }
    if ($code -eq 0) { Set-Status $sha 'success' "$tag deployed prev=$prev"; Log "run $runId deployed $sha"; return 'deployed' }
    $outFile = Join-Path $LogDir "pull-run-$runId.output.log"
    try { Set-Content -LiteralPath $outFile -Value @($sum.Lines | Select-Object -First 400) -Encoding ASCII } catch { Log "could not write ${outFile}: $($_.Exception.Message)" }
    $why = if ($sum.Reason) { $sum.Reason } else { "no output from Deploy-Backend.ps1 (exit $code)" }
    $res = if ($line) { ($line -replace 'DEPLOY_RESULT=', '' -replace ';PREVIOUS=.*$', '') } else { "no DEPLOY_RESULT, exit $code" }
    Set-Status $sha 'failure' "$tag failed: $res - $why"
    Log "run $runId deploy FAILED (exit $code) result=$res reason=$why; sanitized child output: $outFile"
    return 'failed'
  } catch {
    $msg = $_.Exception.Message -replace '[\r\n]+', ' '
    $final = $claimed -or $msg -like 'provenance:*'
    if (-not $final) {
      # transient (network / GitHub API / download) before the claim: retry a bounded number of times, then give up loudly
      $st.errors++
      if ($st.errors -lt $MaxTransientErrors) {
        Save-RunState $stateFile $st
        Log "run $runId transient error $($st.errors)/${MaxTransientErrors}, will retry: $msg"
        return 'deferred'
      }
      $msg = "gave up after $($st.errors) transient errors: $msg"
    }
    if (-not $claimed) {
      try { Add-SeenRun $seenFile $runId } catch { Log "could not record rejected run ${runId}: $($_.Exception.Message)" }
      Remove-RunState $stateFile
    }
    Report $sha 'failure' "$tag $msg"
    Log "run $runId rejected/failed: $msg"
    return $(if ($claimed) { 'failed' } else { 'rejected' })
  } finally {
    Remove-Item (Join-Path $Releases "incoming-$runId.zip"), (Join-Path $Releases "incoming-$runId") -Recurse -Force -ErrorAction SilentlyContinue
  }
}

$exitCode = 0
try {
  $bad = Test-StateFoldersWritable @($Releases, $LogDir)
  if ($bad.Count) { throw "the deploy account cannot write its state folders: $($bad -join '; ') (grant svc-talimi-deploy Modify; Setup-Server.ps1 does this)" }
  $seen = Read-SeenRuns $seenFile
  $runs = (Invoke-RestMethod "$api/actions/runs?branch=staging&status=in_progress&per_page=10" -Headers $h).workflow_runs
  foreach ($run in (Select-CandidateRuns $runs $seen $okPaths)) {
    $outcome = [string]@(Invoke-Run $run)[-1]
    if ($outcome -in @('deployed', 'failed')) { break }                            # one deployment per poll; deferred/rejected runs never block newer ones
  }
} catch {
  Log "poll failed: $($_.Exception.Message -replace '[\r\n]+', ' ')"
  $exitCode = 1
} finally { if ($lock) { $lock.Dispose() } }
exit $exitCode
