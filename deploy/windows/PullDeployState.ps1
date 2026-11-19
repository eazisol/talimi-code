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

# ---- keeping tokens and signed download URLs out of logs and commit statuses ---------------------------------------------------
# Applied to EVERY log line and every status description. Signed artifact URLs carry a short-lived credential in their query string.
function Protect-LogText([string]$Text, [string[]]$Secrets = @()) {
  $t = [string]$Text
  foreach ($s in @($Secrets)) { if ($s -and $s.Length -ge 6) { $t = $t.Replace($s, '[token]') } }
  $t = [regex]::Replace($t, 'https?://[^\s''"<>)\]]+', '[url]')
  $t = [regex]::Replace($t, '(?i)\b(bearer|token|basic)\s+[A-Za-z0-9_\-\.=+/]{8,}', '$1 [token]')
  $t = [regex]::Replace($t, '(gh[pousr]_|github_pat_)[A-Za-z0-9_]{6,}', '[token]')
  $t = [regex]::Replace($t, '(?i)\b(sig|sv|se|sp|sr|st|spr|skoid|sktid|token|x-amz-signature|x-amz-credential|jwt)=[^&\s]+', '$1=[redacted]')
  $t
}

# ---- artifact download (Windows PowerShell 5.1 safe) ---------------------------------------------------------------------------
# WHY NOT Invoke-WebRequest -MaximumRedirection 0: on Windows PowerShell 5.1 a 302 then throws an InvalidOperationException whose
# .Response is $null, so `$_.Exception.Response.Headers['Location']` is "Cannot index into a null array" (Staging Deploy #21) and the
# redirect target is never read. HttpWebRequest with AllowAutoRedirect = $false returns the 3xx response normally, headers included.
# These two functions throw messages that contain only the HTTP status or the network status - never a URL or a header value.
# (Test seam: they are defined only when nothing named like them exists yet, so Test-PullDeploy.ps1 can stand in for the network.)
function New-GetRequest([string]$Url, [hashtable]$Headers, [int]$TimeoutMs, [int]$ReadWriteMs) {
  $req = [Net.HttpWebRequest]::Create($Url)
  $req.Method = 'GET'; $req.AllowAutoRedirect = $false; $req.Timeout = $TimeoutMs; $req.ReadWriteTimeout = $ReadWriteMs
  $req.UserAgent = 'talimi-pull-deployer'
  foreach ($k in @($Headers.Keys)) {
    if ($k -eq 'User-Agent') { $req.UserAgent = [string]$Headers[$k] }
    elseif ($k -eq 'Accept') { $req.Accept = [string]$Headers[$k] }
    else { $req.Headers[$k] = [string]$Headers[$k] }
  }
  $req
}
function Get-ResponseSafe([Net.HttpWebRequest]$Req, [string]$What) {
  try { return [Net.HttpWebResponse]$Req.GetResponse() }
  catch [Net.WebException] {
    if ($_.Exception.Response) { return [Net.HttpWebResponse]$_.Exception.Response }      # 4xx / 5xx still carry a response
    throw "$What failed: network error ($($_.Exception.Status))"                          # DNS, TLS, connect, timeout: no response at all
  }
  catch { throw "$What failed: $($_.Exception.GetType().Name)" }
}
if (-not (Test-Path function:Get-ArtifactRedirect)) {
  # Asks the GitHub API for the artifact and returns the signed download URL (the Location of its 302). Sends the Authorization header
  # to api.github.com only.
  function Get-ArtifactRedirect([string]$Url, [hashtable]$Headers) {
    $resp = Get-ResponseSafe (New-GetRequest $Url $Headers 60000 60000) 'artifact redirect request'
    try {
      $code = [int]$resp.StatusCode
      if ($code -in 301, 302, 303, 307, 308) {
        $loc = [string]$resp.Headers['Location']
        if ([string]::IsNullOrWhiteSpace($loc)) { throw "artifact redirect (HTTP $code) carried no Location header" }
        return $loc
      }
      throw "artifact redirect request returned HTTP $code (expected a redirect)"
    } finally { $resp.Close() }
  }
}
if (-not (Test-Path function:Save-SignedUrl)) {
  # Downloads the signed URL to a file WITHOUT any Authorization header. At most 3 further redirects, never from https to another scheme.
  function Save-SignedUrl([string]$Url, [string]$OutFile) {
    $scheme = ([Uri]$Url).Scheme
    try {
      for ($hop = 0; $hop -le 3; $hop++) {
        $resp = Get-ResponseSafe (New-GetRequest $Url @{} 60000 120000) 'artifact download'
        try {
          $code = [int]$resp.StatusCode
          if ($code -in 301, 302, 303, 307, 308) {
            $next = [string]$resp.Headers['Location']
            if ([string]::IsNullOrWhiteSpace($next)) { throw "artifact download redirect (HTTP $code) carried no Location header" }
            $u = New-Object Uri ([Uri]$Url), $next
            if ($u.Scheme -ne $scheme) { throw 'artifact download redirect changes the URL scheme (refused)' }
            $Url = $u.AbsoluteUri; continue
          }
          if ($code -ne 200) { throw "artifact download returned HTTP $code" }
          $fs = [IO.File]::Create($OutFile)
          try { $resp.GetResponseStream().CopyTo($fs) } finally { $fs.Dispose() }
          return
        } finally { $resp.Close() }
      }
      throw 'artifact download: too many redirects'
    } catch {
      Remove-Item -LiteralPath $OutFile -Force -ErrorAction SilentlyContinue           # never leave a partial file behind
      $m = $_.Exception.Message
      if ($m -like 'artifact download*') { throw $m }
      throw "artifact download failed: $($_.Exception.GetType().Name)"                   # e.g. connection reset while streaming
    }
  }
}

# ---- can the deploy script take its own lock? ------------------------------------------------------------------------------------
# Deploy-Backend.ps1 opens C:\Talimi-Staging\deploy.lock. The deploy account cannot create files in C:\Talimi-Staging itself, so a missing
# or un-granted deploy.lock fails EVERY deployment before it logs anything. The poller checks this BEFORE it claims a run, so a permission
# problem defers the run (fix the ACL, the same run continues) instead of burning it.
# State: ok | busy (another deployment holds it: normal) | denied (permission: needs an admin) | other
function Test-LockAccess([string]$Path) {
  $h = $null
  try { $h = [IO.File]::Open($Path, 'OpenOrCreate', 'ReadWrite', 'None'); return [pscustomobject]@{ State = 'ok'; Message = '' } }
  catch {
    $ex = $_.Exception; $k = Get-LockFailureKind $ex
    $name = Split-Path $Path -Leaf
    $msg = switch ($k) {
      'busy'   { "$name is held by another deployment" }
      'denied' { "the deploy account cannot open $name (access denied): grant it Modify on that file" }
      default  { "cannot open ${name}: $($ex.GetType().Name)" }
    }
    return [pscustomobject]@{ State = $k; Message = $msg }
  } finally { if ($h) { $h.Dispose() } }
}

# ---- what a failed Deploy-Backend.ps1 run tells GitHub and the log -----------------------------------------------------------------
# Input: the child's merged stdout/stderr lines. Output: the DEPLOY_RESULT line, a one-line sanitized reason, and the sanitized output.
function Get-DeployFailureSummary([string[]]$Lines, [string[]]$Secrets = @()) {
  $clean = @($Lines | ForEach-Object { (Protect-LogText ([string]$_) $Secrets).TrimEnd() } | Where-Object { $_.Trim() })
  $result = ($clean | Where-Object { $_ -like 'DEPLOY_RESULT=*' } | Select-Object -Last 1)
  $err = ($clean | Where-Object { $_ -like '*DEPLOY_ERROR=stage=*' } | Select-Object -Last 1)
  $reason = ''
  if ($err) { $reason = ($err -replace '^.*DEPLOY_ERROR=', '') }
  else {
    $cand = @($clean | Where-Object { $_ -notlike 'DEPLOY_RESULT=*' -and $_ -notmatch '^\s*(At line:|\+ |CategoryInfo|FullyQualifiedErrorId)' }) | Select-Object -Last 1
    if ($cand) { $reason = [string]$cand }
  }
  $reason = ([regex]::Replace($reason, '\s+', ' ')).Trim()
  if ($reason.Length -gt 200) { $reason = $reason.Substring(0, 200) + '...' }
  [pscustomobject]@{ Result = $result; Reason = $reason; Lines = $clean }
}

