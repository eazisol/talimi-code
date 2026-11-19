<#
.SYNOPSIS
  Applies ONE verified backend release artifact to the Talimi-Staging IIS site. Idempotent, scoped to Talimi.

.DESCRIPTION
  Not run by GitHub workflow code. It is started by Invoke-PullDeploy.ps1 (a scheduled task under svc-talimi-deploy),
  and both scripts live in C:\Talimi-Admin, which the deploy account can read but not modify.

  Input is a zip built and tested on a GitHub-hosted runner (composer already run; no composer, git or GitHub
  credentials are needed here). Order: lock -> stage + validate -> keep previous release -> switch files ->
  caches -> [backup + maintenance + migrate] -> release marker -> recycle ONLY Talimi-Staging -> health -> log scan -> record.
  On failure after the switch, the previous release FILES are restored. The database is NEVER rolled back or restored
  automatically, and destructive database reset commands and general seeding are never run.

  Preserved untouched: backend\.env, backend\public\web.config, storage\, bootstrap\cache, uploads, logs.
  Never touches: the CPA site, its app pool, bindings, certificate, SQL Server database or files.
#>
[CmdletBinding()]
param(
  [Parameter(Mandatory)][ValidatePattern('^[0-9a-f]{40}$')][string]$Sha,
  [Parameter(Mandatory)][string]$ReleaseZip,
  [switch]$SkipMigrations,                               # rollback mode: files only
  [string]$Root      = 'C:\Talimi-Staging',
  [string]$AppPool   = 'Talimi-Staging',                 # hard guard: no other pool is ever touched
  [string]$ApiUrl    = 'https://api-staging.talimi.co',
  [string]$MysqlDump = '',
  [string]$ApprovedMigrationsFile = ''                   # names the workflow's migration review approved (written by Invoke-PullDeploy from meta.json)
)

Set-StrictMode -Version 2
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'RestoreDrill.ps1')           # Test-BackupFile (backup verification)
. (Join-Path $PSScriptRoot 'MigrationGate.ps1')          # pending-vs-approved gate, baseline and backup assertions
if ($AppPool -ne 'Talimi-Staging') { throw "Refusing: only the 'Talimi-Staging' app pool may be recycled (got '$AppPool')." }
if ($Root -ne 'C:\Talimi-Staging') { throw "Refusing: Root must be C:\Talimi-Staging (got '$Root')." }

$Backend  = Join-Path $Root 'source\backend'
$Php      = Join-Path $Root 'php83\php.exe'
$Releases = Join-Path $Root 'releases'
$LogDir   = Join-Path $Root 'deploy-logs'
$BakDir   = Join-Path $Root 'backups'
$State    = Join-Path $Releases 'current.json'
$stamp    = (Get-Date).ToUniversalTime().ToString('yyyyMMdd-HHmmss')
foreach ($p in @($Php, $Backend, (Join-Path $Backend '.env'), $ReleaseZip)) { if (-not (Test-Path $p)) { throw "Required path missing: $p" } }
New-Item -ItemType Directory -Force -Path $LogDir, $BakDir, $Releases | Out-Null

# ---- secrets masking: every sensitive .env value is replaced in anything printed -------------------------
$envMap = @{}
Get-Content (Join-Path $Backend '.env') | ForEach-Object {
  if ($_ -match '^\s*([A-Z0-9_]+)\s*=\s*(.*)$') { $envMap[$Matches[1]] = $Matches[2].Trim().Trim('"').Trim("'") }
}
$secretValues = @($envMap.GetEnumerator() | Where-Object { $_.Key -match 'PASSWORD|SECRET|KEY|TOKEN|PASS' -and $_.Value.Length -ge 6 } | ForEach-Object { $_.Value })
function Mask([string]$t) { foreach ($s in $secretValues) { $t = $t.Replace($s, '***') }; $t }
$script:LogFile = Join-Path $LogDir "deploy-$stamp-$($Sha.Substring(0,7)).log"
function Say([string]$m) { $line = "[{0}] {1}" -f (Get-Date -Format 'HH:mm:ss'), (Mask $m); Write-Host $line; Add-Content -Path $script:LogFile -Value $line }

function Run([string]$exe, [string[]]$a, [string]$cwd = $Backend, [switch]$AllowFail) {
  Push-Location $cwd
  try {
    $old = $ErrorActionPreference; $ErrorActionPreference = 'Continue'
    $out = & $exe @a 2>&1 | ForEach-Object { "$_" }
    $code = $LASTEXITCODE
    $ErrorActionPreference = $old
  } finally { Pop-Location }
  foreach ($l in $out) { if ($l.Trim()) { Say ("    " + $l) } }
  if ($code -ne 0 -and -not $AllowFail) { throw "Command failed ($code): $(Split-Path $exe -Leaf) $($a -join ' ')" }
  return ,$out
}
function Artisan([string[]]$a, [switch]$AllowFail) { Run $Php (@('artisan') + $a + @('--no-interaction')) $Backend -AllowFail:$AllowFail }

# ---- single-flight lock ---------------------------------------------------------------------------------
try { $lock = [System.IO.File]::Open((Join-Path $Root 'deploy.lock'), 'OpenOrCreate', 'ReadWrite', 'None') }
catch { throw 'Another Talimi deployment is running.' }

$result = 'FAILED'; $previous = ''; $migrated = $false; $wentDown = $false; $switched = $false; $backupFile = ''; $restoreDir = ''
$logFile = Join-Path $Backend 'storage\logs\laravel.log'
$logStart = if (Test-Path $logFile) { (Get-Item $logFile).Length } else { 0 }

function Expand-Release([string]$zip, [string]$dest) {
  Add-Type -AssemblyName System.IO.Compression.FileSystem
  New-Item -ItemType Directory -Force -Path $dest | Out-Null
  $destFull = [IO.Path]::GetFullPath($dest + '\')
  $za = [IO.Compression.ZipFile]::OpenRead($zip)
  try {
    foreach ($e in $za.Entries) {
      $target = [IO.Path]::GetFullPath((Join-Path $dest $e.FullName))
      if (-not $target.StartsWith($destFull, [StringComparison]::OrdinalIgnoreCase)) { throw "Unsafe path in release archive: $($e.FullName)" }
    }
  } finally { $za.Dispose() }
  [IO.Compression.ZipFile]::ExtractToDirectory($zip, $dest)
}

# ---- reparse points (junctions/symlinks) ---------------------------------------------------------------------
# Laravel's `storage:link` leaves backend\public\storage -> backend\storage\app\public in the LIVE tree but not in a release.
# robocopy /MIR would purge it AND (verified on a disposable tree) delete the real uploads behind it, and /XJ alone does not prevent
# that. So the exact link path is excluded, every other link stops the deploy, and the link + its target are verified afterwards.
$StorageLink   = Join-Path $Backend 'public\storage'
$StorageTarget = Join-Path $Backend 'storage\app\public'
function Get-ReparsePaths([string]$dir) {            # lists reparse points below $dir; never enters them
  $found = New-Object System.Collections.Generic.List[string]
  $stack = New-Object System.Collections.Generic.Stack[string]; $stack.Push($dir)
  while ($stack.Count) {
    foreach ($e in (New-Object IO.DirectoryInfo($stack.Pop())).EnumerateFileSystemInfos()) {
      if ($e.Attributes -band [IO.FileAttributes]::ReparsePoint) { $found.Add($e.FullName) }
      elseif ($e.Attributes -band [IO.FileAttributes]::Directory) { $stack.Push($e.FullName) }
    }
  }
  ,$found
}
function Get-LinkTargetFull([string]$link) {
  $t = @((Get-Item -LiteralPath $link -Force).Target)[0]
  if (-not $t) { return $null }
  $full = if ([IO.Path]::IsPathRooted($t)) { [IO.Path]::GetFullPath($t) } else { [IO.Path]::GetFullPath((Join-Path (Split-Path $link -Parent) $t)) }
  $full.TrimEnd([char]92)
}
function Assert-OnlyStorageLink {                     # fail closed on any other reparse point in the live backend
  foreach ($l in (Get-ReparsePaths $Backend)) {
    if ($l.TrimEnd([char]92) -ine $StorageLink.TrimEnd([char]92)) { throw "Unexpected reparse point in the live backend: $l. Refusing to sync (robocopy would follow or purge it)." }
    $t = Get-LinkTargetFull $l
    if ($t -ine $StorageTarget.TrimEnd([char]92)) { throw "Storage link points to '$t', expected '$StorageTarget'. Refusing." }
  }
}

# Copies a release tree over the backend. /MIR removes files that no longer exist in the release, but the excluded
# directories/files below are never read, written or deleted (storage, caches, and the storage LINK itself).
function Sync-Release([string]$srcDir) {
  foreach ($need in @('artisan', 'vendor\autoload.php', 'bootstrap\app.php', 'public\index.php')) { if (-not (Test-Path (Join-Path $srcDir $need))) { throw "Release is incomplete, missing $need" } }
  Assert-OnlyStorageLink
  $hadLink = Test-Path -LiteralPath $StorageLink
  $xd = @((Join-Path $Backend 'storage'), (Join-Path $Backend 'bootstrap\cache'), $StorageLink)
  $xf = @('.env', 'web.config', 'version.json')
  $script:switched = $true
  $null = & robocopy.exe $srcDir $Backend /MIR /XJ /NFL /NDL /NJH /NJS /NP /R:2 /W:2 /XD @xd /XF @xf 2>&1
  if ($LASTEXITCODE -ge 8) { throw "robocopy failed ($LASTEXITCODE)" }
  foreach ($keep in @((Join-Path $Backend '.env'), (Join-Path $Backend 'public\web.config'))) { if (-not (Test-Path $keep)) { throw "Protected file missing after sync: $keep" } }
  if ($hadLink) {                                     # the link and the uploads behind it must have survived
    if (-not (Test-Path -LiteralPath $StorageLink) -or -not ((Get-Item -LiteralPath $StorageLink -Force).Attributes -band [IO.FileAttributes]::ReparsePoint)) { throw 'The public\storage link disappeared during the sync.' }
    if (-not (Test-Path -LiteralPath $StorageTarget -PathType Container)) { throw 'The storage\app\public target disappeared during the sync.' }
  }
}

function Apply-Caches {
  Artisan @('package:discover') | Out-Null
  Artisan @('optimize:clear') | Out-Null
  Artisan @('config:cache') | Out-Null
  Artisan @('route:cache') | Out-Null
  Artisan @('event:cache') -AllowFail | Out-Null
}

function Recycle-Pool {
  Say "Recycling app pool '$AppPool' (only this pool, via the narrow SYSTEM task)"
  $task = '\Talimi\Recycle-Staging-Pool'
  & schtasks.exe /Run /TN $task | Out-Null
  if ($LASTEXITCODE -ne 0) { throw "Could not start scheduled task $task (Setup-Server.ps1 not applied?)." }
  for ($i = 0; $i -lt 30; $i++) {
    Start-Sleep -Seconds 2
    $q = (& schtasks.exe /Query /TN $task /FO LIST /V | Out-String)
    if ($q -match 'Status:\s+Ready') {
      if ($q -match 'Last Result:\s+(\d+)' -and $Matches[1] -ne '0') { throw "Recycle task failed with result $($Matches[1])" }
      return
    }
  }
  throw 'Recycle task did not finish in 60s.'
}

function Test-Health([string]$wantSha) {
  $ok = $false
  for ($i = 1; $i -le 12 -and -not $ok; $i++) {
    try {
      $up = Invoke-WebRequest "$ApiUrl/up" -UseBasicParsing -TimeoutSec 20
      $plans = Invoke-RestMethod "$ApiUrl/api/v1/plans" -TimeoutSec 20 -Headers @{ Accept = 'application/json' }
      $ver = $null
      try { $ver = Invoke-RestMethod "$ApiUrl/version.json" -TimeoutSec 20 } catch { }
      if ($up.StatusCode -eq 200 -and $plans.data.Count -gt 0 -and $ver -and $ver.sha -eq $wantSha) { $ok = $true }
      else { Say "health attempt $i not ready (up=$($up.StatusCode) plans=$($plans.data.Count) sha=$(if($ver){$ver.sha.Substring(0,7)}else{'n/a'}))" }
    } catch { Say "health attempt $i error: $($_.Exception.Message)" }
    if (-not $ok) { Start-Sleep -Seconds 5 }
  }
  return $ok
}

try {
  Say "Deploy $Sha  (mode: $(if($SkipMigrations){'files-only/rollback'}else{'deploy'}))"

  # ---- previous release: recorded state, or a one-time baseline copy of what is live right now ------------
  if (Test-Path $State) { $cur = Get-Content $State -Raw | ConvertFrom-Json; $previous = $cur.sha; $restoreDir = $cur.dir }
  if (-not $restoreDir -or -not (Test-Path $restoreDir)) {
    $restoreDir = Join-Path $Releases 'baseline'
    if (-not (Test-Path (Join-Path $restoreDir 'artisan'))) {
      Say 'First artifact deploy: saving a baseline copy of the live backend (excluding .env, storage, caches)'
      $null = & robocopy.exe $Backend $restoreDir /E /XJ /NFL /NDL /NJH /NJS /NP /R:2 /W:2 /XD (Join-Path $Backend 'storage') (Join-Path $Backend 'bootstrap\cache') (Join-Path $Backend '.git') $StorageLink /XF '.env'
      if ($LASTEXITCODE -ge 8) { throw "baseline copy failed ($LASTEXITCODE)" }
    }
    if (-not $previous) { $previous = 'baseline' }
  }
  Say "Previous release: $previous"

  # ---- stage + validate + switch the new release -----------------------------------------------------------
  $relDir = Join-Path $Releases "backend-$Sha"
  if (Test-Path $relDir) { Remove-Item $relDir -Recurse -Force }
  Expand-Release $ReleaseZip $relDir
  Sync-Release $relDir
  Apply-Caches

  # ---- migrations: detect, back up, maintenance, apply ---------------------------------------------------
  $status = Artisan @('migrate:status') -AllowFail
  $pending = @($status | Where-Object { $_ -match '\bPending\b' })
  Say "Pending migrations: $($pending.Count)"
  if ($pending.Count -gt 0 -and -not $SkipMigrations) {
    # Fail-closed review gate BEFORE any backup, maintenance mode or schema change: the database (not git) says what would run,
    # and every one of those migrations must be in the list the workflow reviewed and approved. A missing list stops the deploy.
    $pendingNames = Get-PendingMigrationNames $status
    $approvedNames = Read-ApprovedMigrations $ApprovedMigrationsFile
    Assert-PendingApproved $pendingNames $pending.Count $approvedNames
    Say "Migration gate: all $($pendingNames.Count) pending migration(s) are in the approved list: $($pendingNames -join ', ')"

    $dump = $MysqlDump
    if (-not $dump) { $c = Get-Command mysqldump.exe -ErrorAction SilentlyContinue; if ($c) { $dump = $c.Source } }
    if (-not $dump) { foreach ($g in (Get-ChildItem 'C:\Program Files\MySQL\*\bin\mysqldump.exe' -ErrorAction SilentlyContinue)) { $dump = $g.FullName } }
    if (-not $dump) { throw 'Schema changes are pending but mysqldump.exe was not found. Refusing to migrate without a backup.' }

    $cnf = Join-Path $BakDir "tmp-$stamp.cnf"                           # inside the restricted backups folder; credentials never on a command line
    Set-Content -Path $cnf -Value "[client]`nhost=$($envMap['DB_HOST'])`nport=$($envMap['DB_PORT'])`nuser=$($envMap['DB_USERNAME'])`npassword=$($envMap['DB_PASSWORD'])" -Encoding ascii
    $backupFile = Join-Path $BakDir "pre-$($Sha.Substring(0,7))-$stamp.sql"
    try {
      & $dump "--defaults-extra-file=$cnf" --single-transaction --routines --triggers --no-tablespaces "--result-file=$backupFile" $envMap['DB_DATABASE'] 2>&1 | ForEach-Object { Say "    $_" }
      if ($LASTEXITCODE -ne 0) { throw 'mysqldump failed' }
    } finally { Remove-Item $cnf -Force -ErrorAction SilentlyContinue }
    if (-not (Test-Path $backupFile) -or (Get-Item $backupFile).Length -lt 1024) { throw 'Backup is missing or suspiciously small; aborting before any schema change.' }
    if ((Get-Content $backupFile -Tail 3 | Out-String) -notmatch 'Dump completed') { throw 'Backup does not end with "Dump completed"; aborting before any schema change.' }
    $bv = Assert-MigrationBackup $backupFile                              # real mysqldump of a Laravel database, complete, nothing that could leave the database
    Say "Backup verified: $backupFile ($([math]::Round((Get-Item $backupFile).Length/1MB,2)) MB, $($bv.Tables.Count) tables, sha256 $($bv.Sha256))"
    Get-ChildItem $BakDir -Filter 'pre-*.sql' | Sort-Object LastWriteTime -Descending | Select-Object -Skip 10 | Remove-Item -Force

    Artisan @('down', '--retry=60') | Out-Null; $wentDown = $true
    Artisan @('migrate', '--force') | Out-Null; $migrated = $true
    Artisan @('config:cache') | Out-Null
  } elseif ($pending.Count -gt 0) {
    Say 'Rollback mode: pending migrations from other releases are left alone (no schema changes).'
  }

  # ---- release marker, workers, app pool -----------------------------------------------------------------
  $marker = '{"sha":"' + $Sha + '","builtAt":"' + (Get-Date).ToUniversalTime().ToString('s') + 'Z","environment":"staging"}'
  Set-Content -Path (Join-Path $Backend 'public\version.json') -Value $marker -Encoding ascii
  if ($wentDown) { Artisan @('up') | Out-Null; $wentDown = $false }
  if (Test-Path (Join-Path $Root 'services.enabled')) { Artisan @('queue:restart') | Out-Null; Artisan @('reverb:restart') -AllowFail | Out-Null }
  Recycle-Pool

  # ---- verify ---------------------------------------------------------------------------------------------
  Artisan @('migrate:status') | Out-Null                                  # proves MySQL access with the new code
  if (-not (Test-Health $Sha)) { throw "Health check failed: $ApiUrl did not report $Sha" }

  if (Test-Path $logFile) {                                               # counts only, never content (may hold personal data)
    $fs = [System.IO.File]::Open($logFile, 'Open', 'Read', 'ReadWrite')
    try { $null = $fs.Seek([math]::Min($logStart, $fs.Length), 'Begin'); $txt = (New-Object System.IO.StreamReader($fs)).ReadToEnd() } finally { $fs.Dispose() }
    $errs = ([regex]::Matches($txt, '\.ERROR:')).Count; $crit = ([regex]::Matches($txt, '\.(CRITICAL|EMERGENCY|ALERT):')).Count
    Say "laravel.log since deploy start: $errs ERROR, $crit CRITICAL+"
    if ($crit -gt 0) { throw 'CRITICAL entries appeared in laravel.log during the deploy window.' }
  }

  # ---- record as current; keep the last 5 release folders plus the baseline -------------------------------
  # reached ONLY after the files switched, migrations (if any) succeeded, the pool recycled, the API reported this SHA and the log scan was clean
  @{ sha = $Sha; dir = $relDir; time = (Get-Date).ToUniversalTime().ToString('s') + 'Z'; verified = 'health-check+log-scan'; migrated = $migrated; backup = $backupFile } | ConvertTo-Json | Set-Content $State -Encoding ascii
  Get-ChildItem $Releases -Directory -Filter 'backend-*' | Sort-Object LastWriteTime -Descending | Select-Object -Skip 5 | Remove-Item -Recurse -Force
  $result = 'SUCCESS'
  Say "SUCCESS: backend is on $Sha"
}
catch {
  Say "ERROR: $($_.Exception.Message)"
  if ($switched -and $restoreDir -and (Test-Path $restoreDir)) {
    try {
      Say "Restoring previous release FILES from $restoreDir (database untouched$(if($migrated){' - NOTE: migrations from this release WERE applied and are NOT reverted'}))"
      Sync-Release $restoreDir
      Apply-Caches
      if ($wentDown) { Artisan @('up') -AllowFail | Out-Null; $wentDown = $false }
      Recycle-Pool
      $result = 'FAILED_RESTORED_PREVIOUS_CODE'
    } catch { Say "RESTORE FAILED: $($_.Exception.Message) - site may need manual attention (docs/release/RELEASE.md)"; $result = 'FAILED_RESTORE_ERROR' }
  } elseif ($wentDown) { Artisan @('up') -AllowFail | Out-Null }
}
finally {
  $rec = [ordered]@{ time = (Get-Date).ToUniversalTime().ToString('s') + 'Z'; sha = $Sha; previous = $previous; result = $result; migrated = $migrated; backup = $backupFile }
  Add-Content -Path (Join-Path $LogDir 'history.jsonl') -Value ($rec | ConvertTo-Json -Compress)
  Write-Output ("DEPLOY_RESULT={0};PREVIOUS={1}" -f $result, $previous)
  if ($lock) { $lock.Dispose() }
}
if ($result -ne 'SUCCESS') { exit 1 }
exit 0
