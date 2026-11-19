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
  Each run id is attempted once. Fails closed: any missing field = no deploy.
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
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
$Releases = Join-Path $Root 'releases'
$LogDir = Join-Path $Root 'deploy-logs'
New-Item -ItemType Directory -Force -Path $Releases, $LogDir | Out-Null
$tokenFile = Join-Path $Admin 'secrets\github-deploy.token'
$allowFile = Join-Path $Admin 'allowed-actors.txt'
if (-not (Test-Path $tokenFile) -or -not (Test-Path $allowFile)) { exit 0 }          # not configured: do nothing
$allowed = @(Get-Content $allowFile | ForEach-Object { $_.Trim().ToLower() } | Where-Object { $_ -and -not $_.StartsWith('#') })
if ($allowed.Count -eq 0) { exit 0 }
$token = (Get-Content $tokenFile -Raw).Trim()
$h = @{ Authorization = "Bearer $token"; Accept = 'application/vnd.github+json'; 'X-GitHub-Api-Version' = '2022-11-28'; 'User-Agent' = 'talimi-pull-deployer' }
$api = "https://api.github.com/repos/$Repo"
$okPaths = @('.github/workflows/staging-deploy.yml', '.github/workflows/staging-rollback.yml')

try { $lock = [IO.File]::Open((Join-Path $Root 'pull.lock'), 'OpenOrCreate', 'ReadWrite', 'None') } catch { exit 0 }
$seenFile = Join-Path $Releases 'seen-runs.txt'
$seen = if (Test-Path $seenFile) { @(Get-Content $seenFile) } else { @() }

function Log([string]$m) { Add-Content (Join-Path $LogDir 'pull-deploy.log') ("[{0}] {1}" -f (Get-Date -Format s), $m) }
function Set-Status([string]$sha, [string]$state, [string]$desc) {
  $body = @{ state = $state; context = 'talimi/staging-backend'; description = $desc.Substring(0, [math]::Min(140, $desc.Length)) } | ConvertTo-Json
  Invoke-RestMethod "$api/statuses/$sha" -Method Post -Headers $h -Body $body -ContentType 'application/json' | Out-Null
}
function Need([bool]$cond, [string]$why) { if (-not $cond) { throw "provenance: $why" } }

try {
  $runs = (Invoke-RestMethod "$api/actions/runs?branch=staging&status=in_progress&per_page=10" -Headers $h).workflow_runs
  $run = $runs | Where-Object { $okPaths -contains $_.path -and ($seen -notcontains [string]$_.id) } | Sort-Object { [datetime]$_.created_at } | Select-Object -First 1
  if (-not $run) { exit 0 }
  Add-Content $seenFile ([string]$run.id)                                          # one attempt per run, ever
  $runId = [string]$run.id; $tag = "run=$runId"
  $sha = $run.head_sha
  try {
    # 1-4: who/where/when
    Need ($run.repository.full_name -eq $Repo -and $run.head_repository.full_name -eq $Repo) 'repository or fork mismatch'
    Need ($run.event -in @('push', 'workflow_dispatch')) "event $($run.event)"
    Need ($run.head_branch -eq 'staging') 'not the staging branch'
    Need ($allowed -contains $run.triggering_actor.login.ToLower()) "actor '$($run.triggering_actor.login)' not in allowed-actors.txt"
    Need (([datetime]::UtcNow - ([datetime]$run.created_at).ToUniversalTime()).TotalMinutes -lt 90) 'run is too old'

    # 5: artifact bound to this run
    $arts = (Invoke-RestMethod "$api/actions/runs/$runId/artifacts" -Headers $h).artifacts | Where-Object { $_.name -eq 'backend-release' -and -not $_.expired }
    if (-not $arts) { exit 0 }                                                    # not uploaded yet (job still building): retry next minute
    Need (@($arts).Count -eq 1) 'more than one backend-release artifact'
    $art = $arts | Select-Object -First 1
    Need ($art.workflow_run.id -eq $run.id -and $art.workflow_run.head_sha -eq $sha) 'artifact is not bound to this run'
    Need ($art.digest -match '^sha256:([0-9a-f]{64})$') 'GitHub did not report an artifact digest (refusing unverifiable artifact)'
    $wantDigest = $Matches[1]

    Set-Status $sha 'pending' "$tag verifying"
    $wrap = Join-Path $Releases "incoming-$runId.zip"
    $loc = $null
    try { Invoke-WebRequest "$api/actions/artifacts/$($art.id)/zip" -Headers $h -MaximumRedirection 0 -UseBasicParsing -ErrorAction Stop | Out-Null }
    catch { $loc = $_.Exception.Response.Headers['Location'] }
    Need ($loc -like 'https://*') 'artifact download redirect missing'
    Invoke-WebRequest $loc -OutFile $wrap -UseBasicParsing                         # signed URL: no Authorization header is sent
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
      $jobs = (Invoke-RestMethod "$api/actions/runs/$runId/jobs?per_page=100" -Headers $h).jobs
      $ci = @($jobs | Where-Object { $_.name -like 'CI checks*' })
      Need ($ci.Count -ge 4) 'CI check jobs not found'
      Need (@($ci | Where-Object { $_.conclusion -ne 'success' }).Count -eq 0) 'a CI check job did not succeed'
      $gate = @($jobs | Where-Object { $_.name -like 'Migration approval gate*' })
      Need ($gate.Count -eq 1 -and $gate[0].conclusion -eq 'success') 'migration approval gate did not succeed'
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

    Set-Status $sha 'pending' "$tag deploying"
    $a2 = @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', (Join-Path $Admin 'Deploy-Backend.ps1'), '-Sha', $sha, '-ReleaseZip', $zip)
    if ($meta.mode -eq 'rollback') { $a2 += '-SkipMigrations' } else { $a2 += @('-ApprovedMigrationsFile', $approvedFile) }
    $out = & powershell.exe @a2 2>&1 | ForEach-Object { "$_" }
    $code = $LASTEXITCODE
    $line = ($out | Where-Object { $_ -like 'DEPLOY_RESULT=*' } | Select-Object -Last 1)
    $prev = if ($line -match 'PREVIOUS=(\S+)') { $Matches[1] } else { 'unknown' }
    if ($code -eq 0) { Set-Status $sha 'success' "$tag deployed prev=$prev" }
    else { Set-Status $sha 'failure' ("$tag " + ($line -replace 'DEPLOY_RESULT=', 'failed: ') + ' (see server deploy-logs)') }
  } catch {
    $msg = $_.Exception.Message -replace '[\r\n]+', ' '
    try { Set-Status $sha 'failure' "$tag $msg" } catch { }
    Log "run $runId rejected/failed: $msg"
  } finally {
    Remove-Item (Join-Path $Releases "incoming-$runId.zip"), (Join-Path $Releases "incoming-$runId") -Recurse -Force -ErrorAction SilentlyContinue
  }
} finally { if ($lock) { $lock.Dispose() } }
