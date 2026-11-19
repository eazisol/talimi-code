<#
.SYNOPSIS
  Pure helpers for Invoke-PullDeploy.ps1: which runs are candidates, when a run counts as "attempted", how long to keep retrying,
  and how lock / permission problems are told apart. No network, no deployment. Tested offline by Test-PullDeploy.ps1.

.DESCRIPTION
  Run lifecycle (the rule that fixes "seen before the artifact exists"):
    candidate -> [deferred, zero or more polls] -> claimed (id written to seen-runs.txt) -> deployed | failed
                                              \-> rejected (provenance failure, id written to seen-runs.txt)
  * A run is written to seen-runs.txt only when it is REJECTED (a provenance check failed - never retried, as before) or CLAIMED
    (everything was verified and the next step is Deploy-Backend.ps1). Merely not being ready yet is NOT an attempt.
  * "Not ready" (artifact not uploaded, CI jobs still running) defers the run: nothing is recorded as an attempt, the next poll
    looks again. The existing 90-minute age check bounds this, so a run that never produces an artifact is rejected, reported
    to GitHub and then ignored - it can never wait forever.
  * Transient problems before the claim (GitHub API / network / download errors) are retried a bounded number of times, then
    the run is rejected and reported. Provenance failures and anything AFTER the claim are final (one attempt per run).
#>

# ---- seen-runs.txt --------------------------------------------------------------------------------------------------------------
function Read-SeenRuns([string]$File) {
  if (-not (Test-Path -LiteralPath $File)) { return @() }
  @(Get-Content -LiteralPath $File | ForEach-Object { "$_".Trim() } | Where-Object { $_ })
}

# Records the id and PROVES it was recorded (read back). Throws when it cannot: the caller must then not deploy.
function Add-SeenRun([string]$File, [string]$Id) {
  if ($Id -notmatch '^[0-9]{1,20}$') { throw "invalid run id '$Id'" }
  if ((Read-SeenRuns $File) -contains $Id) { return }
  Add-Content -LiteralPath $File -Value $Id
  if ((Read-SeenRuns $File) -notcontains $Id) { throw "could not record run $Id in $File" }
}

# ---- candidate selection --------------------------------------------------------------------------------------------------------
# Oldest first. Runs already seen (rejected or claimed), and runs of other workflows, are never candidates.
function Select-CandidateRuns($Runs, [string[]]$Seen, [string[]]$OkPaths) {
  @(@($Runs) | Where-Object { $_ -and ($OkPaths -contains $_.path) -and (@($Seen) -notcontains [string]$_.id) } | Sort-Object { [datetime]$_.created_at })
}

# ---- per-run state for deferred runs (not an attempt; deleted when the run is rejected or claimed) -------------------------------
function Get-RunState([string]$File) {
  $s = [pscustomobject]@{ polls = 0; errors = 0; notified = $false }
  if (Test-Path -LiteralPath $File) {
    try {
      $j = Get-Content -LiteralPath $File -Raw | ConvertFrom-Json
      if ($j.PSObject.Properties['polls'])    { $s.polls = [int]$j.polls }
      if ($j.PSObject.Properties['errors'])   { $s.errors = [int]$j.errors }
      if ($j.PSObject.Properties['notified']) { $s.notified = [bool]$j.notified }
    } catch { }   # unreadable state = start counting again; it only ever delays a give-up
  }
  $s
}
function Save-RunState([string]$File, $State) { $State | ConvertTo-Json -Compress | Set-Content -LiteralPath $File -Encoding ASCII }
function Remove-RunState([string]$File) { Remove-Item -LiteralPath $File -Force -ErrorAction SilentlyContinue }

# ---- what the run's jobs say ------------------------------------------------------------------------------------------------
# 'ready'  : >= 4 CI jobs and the migration gate exist and every one completed with success
# 'reject' : a CI job or the gate COMPLETED without success (final)
# 'wait'   : jobs are missing or still running (GitHub has not finished the run's earlier stages): look again next poll
function Get-JobsVerdict($Jobs) {
  $all = @($Jobs)
  $ci = @($all | Where-Object { $_.name -like 'CI checks*' })
  $gate = @($all | Where-Object { $_.name -like 'Migration approval gate*' })
  foreach ($j in @($ci) + @($gate)) {
    if ($j.status -eq 'completed' -and $j.conclusion -ne 'success') { return [pscustomobject]@{ State = 'reject'; Why = "job '$($j.name)' concluded '$($j.conclusion)'" } }
  }
  if ($ci.Count -lt 4) { return [pscustomobject]@{ State = 'wait'; Why = "only $($ci.Count) CI check job(s) reported so far" } }
  if ($gate.Count -ne 1) { return [pscustomobject]@{ State = 'wait'; Why = "migration approval gate job not reported yet ($($gate.Count))" } }
  foreach ($j in @($ci) + @($gate)) {
    if ($j.status -ne 'completed') { return [pscustomobject]@{ State = 'wait'; Why = "job '$($j.name)' is still $($j.status)" } }
  }
  [pscustomobject]@{ State = 'ready'; Why = '' }
}

# ---- failures of the single-instance lock and of the state folders ----------------------------------------------------------------
# busy   = another poller instance holds pull.lock (normal; skip quietly)
# denied = the account cannot open/create the file (a PERMISSION problem; must be loud)
function Get-LockFailureKind($Exception) {
  $e = $Exception
  while ($e) {
    if ($e -is [UnauthorizedAccessException] -or $e -is [System.Security.SecurityException]) { return 'denied' }
    if ($e -is [System.IO.IOException]) {
      $code = $e.HResult -band 0xFFFF
      if ($code -eq 32 -or $code -eq 33) { return 'busy' }          # ERROR_SHARING_VIOLATION / ERROR_LOCK_VIOLATION
    }
    $e = $e.InnerException
  }
  'other'
}

# Proves the account can create, read and delete a file in every state folder. Returns the folders that fail (empty = all fine).
function Test-StateFoldersWritable([string[]]$Dirs) {
  $bad = @()
  foreach ($d in $Dirs) {
    $probe = Join-Path $d ('.probe-' + [guid]::NewGuid().ToString('N').Substring(0, 8))
    try { Set-Content -LiteralPath $probe -Value 'x' -ErrorAction Stop; $null = Get-Content -LiteralPath $probe -ErrorAction Stop; Remove-Item -LiteralPath $probe -Force -ErrorAction Stop }
    catch { $bad += ("{0} ({1})" -f $d, ($_.Exception.Message -replace '[\r\n]+', ' ')) }
  }
  , $bad
}
