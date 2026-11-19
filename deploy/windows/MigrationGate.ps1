<#
.SYNOPSIS
  Server-side migration gate (dot-sourced by Deploy-Backend.ps1, Invoke-PullDeploy.ps1 and the tests). Pure functions, no side effects.

.DESCRIPTION
  The GitHub workflow decides which migrations were reviewed and approved and records them in meta.json. The server does not
  trust that alone: the database is the source of truth for what would actually run, so before anything changes the deployer proves
    1. every migration `artisan migrate:status` reports as Pending is in the approved list (no unreviewed migration can run, even if
       the git baseline was wrong or a commit was missed),
    2. the artifact carries a trustworthy baseline (a verified release tag, or a bootstrap attestation that is only valid while the
       server has no releases\current.json),
    3. a migration backup exists, is complete and really is a Laravel database dump (reuses Test-BackupFile from RestoreDrill.ps1).
  Any doubt throws; the caller then stops before maintenance mode and before any schema change.
#>

$script:MigrationNamePattern = '^[0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]{6}_[A-Za-z0-9_]+$'

function Get-PendingMigrationNames([string[]]$StatusLines) {
  $names = New-Object System.Collections.Generic.List[string]
  foreach ($l in @($StatusLines)) {
    if ($l -match '\bPending\b' -or $l -match '\|\s*No\s*\|') {
      $m = [regex]::Match($l, '[0-9]{4}_[0-9]{2}_[0-9]{2}_[0-9]{6}_[A-Za-z0-9_]+')
      if ($m.Success) { $names.Add($m.Value) }
    }
  }
  , @($names | Sort-Object -Unique)
}

function Read-ApprovedMigrations([string]$Path) {
  if (-not $Path) { throw 'No approved-migrations list was supplied (-ApprovedMigrationsFile). Refusing to run migrations without the reviewed list.' }
  if (-not (Test-Path -LiteralPath $Path -PathType Leaf)) { throw "Approved-migrations list not found: $Path" }
  $names = New-Object System.Collections.Generic.List[string]
  foreach ($l in (Get-Content -LiteralPath $Path)) {
    $t = $l.Trim(); if (-not $t) { continue }
    if ($t -cnotmatch $script:MigrationNamePattern) { throw "Approved-migrations list contains an invalid name: '$t'" }
    $names.Add($t)
  }
  , @($names | Sort-Object -Unique)
}

# every pending migration must have been approved; the count of "Pending" lines must equal the names we could parse
function Assert-PendingApproved([string[]]$PendingNames, [int]$PendingLineCount, [string[]]$Approved) {
  if ($PendingLineCount -ne @($PendingNames).Count) {
    throw "migrate:status reports $PendingLineCount pending migration(s) but only $(@($PendingNames).Count) name(s) could be read. Refusing: the pending set cannot be verified."
  }
  $unreviewed = @($PendingNames | Where-Object { @($Approved) -cnotcontains $_ })
  if ($unreviewed.Count -gt 0) {
    throw ("The database has $($unreviewed.Count) pending migration(s) that are NOT in the approved list of this release: " + ($unreviewed -join ', ') +
      '. Refusing before any backup, maintenance mode or schema change. Re-run the staging deploy so its migration review covers them (plan_only first).')
  }
}

# baseline recorded in meta.json by the workflow: verified release tag, or first-release attestation (only while the server has no current.json)
function Assert-DeploymentBaseline([string]$BaselineSource, [string]$BaselineSha, [bool]$CurrentJsonExists) {
  if ($BaselineSha -notmatch '^[0-9a-f]{40}$') { throw 'The release carries no valid baseline commit (meta.json baseline_sha). Refusing an artifact built without the verified-baseline gate.' }
  if ($BaselineSource -cmatch '^verified-tag:staging-[0-9]{8}-[0-9]{6}-[0-9a-f]{7}$') {
    if (-not $CurrentJsonExists) { throw 'The release claims a verified previous release, but this server has no releases\current.json. The server state is unknown; refusing. See docs/release/FIRST-RELEASE-BOOTSTRAP.md.' }
    return
  }
  if ($BaselineSource -ceq 'bootstrap-attested') {
    if ($CurrentJsonExists) { throw 'A bootstrap baseline is only valid for the FIRST release, but this server already has releases\current.json. Refusing.' }
    return
  }
  throw "Unknown baseline source '$BaselineSource'. Refusing (fail closed)."
}

# the migration backup must be complete, a real mysqldump of a Laravel database, and free of statements that could affect other databases
function Assert-MigrationBackup([string]$Path) {
  if (-not (Get-Command Test-BackupFile -ErrorAction SilentlyContinue)) { throw 'Test-BackupFile is not loaded (RestoreDrill.ps1). Cannot verify the migration backup.' }
  $v = Test-BackupFile $Path
  if (-not $v.Ok) { throw ('Migration backup failed verification: ' + ($v.Problems -join '; ')) }
  if ($v.Tables -cnotcontains 'migrations') { throw 'Migration backup has no "migrations" table; it is not a Laravel database backup.' }
  $v
}

# ---- read-only evidence for the first-release bootstrap ----------------------------------------------------------------------
$script:EvidenceRunner = $null   # test hook: scriptblock($Cnf) -> @{ Code; Out; Err }
$script:EvidenceSql = 'SELECT migration FROM migrations ORDER BY id'   # the ONLY statement this evidence collector can send

function Get-RanMigrationEvidence {
  [CmdletBinding()]
  param([string]$Root = 'C:\Talimi-Staging', [string]$EnvFile = '', [string]$OutDir = '', [string]$Mysql = '')
  $ErrorActionPreference = 'Stop'
  if (-not $EnvFile) { $EnvFile = Join-Path $Root 'source\backend\.env' }
  if (-not $OutDir)  { $OutDir = Join-Path $Root 'deploy-logs' }
  if (-not (Test-Path -LiteralPath $EnvFile)) { throw "Cannot read the Laravel .env at $EnvFile" }
  $envMap = Read-EnvFile $EnvFile
  foreach ($k in 'DB_HOST', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD') { if (-not $envMap[$k]) { throw "$k is missing in the Laravel .env" } }
  if ($envMap['DB_DATABASE'] -match '(?i)cpa') { throw "Refusing: DB_DATABASE '$($envMap['DB_DATABASE'])' looks like another application's database." }
  Set-DrillSecrets @($envMap['DB_PASSWORD'])
  New-Item -ItemType Directory -Force -Path $OutDir | Out-Null
  $stamp = (Get-Date).ToUniversalTime().ToString('yyyyMMdd-HHmmss')
  $cnf = Join-Path $OutDir "tmp-evidence-$stamp.cnf"
  try {
    Write-DrillCnf $cnf $envMap['DB_HOST'] $envMap['DB_PORT'] $envMap['DB_USERNAME'] $envMap['DB_PASSWORD']
    if ($script:EvidenceRunner) { $r = & $script:EvidenceRunner $cnf }
    else {
      $exe = Find-MysqlTool $Mysql 'mysql.exe'
      $r = Invoke-Native $exe @("--defaults-extra-file=$cnf", '--batch', '--skip-column-names', "--database=$($envMap['DB_DATABASE'])", '-e', ('"' + $script:EvidenceSql + '"')) $null $OutDir
    }
    if ($r.Code -ne 0) { throw ("Reading the migrations table failed (exit $($r.Code)): " + (Mask-Drill ((@($r.Err) -join ' ')))) }
  } finally { Remove-Item -LiteralPath $cnf -Force -ErrorAction SilentlyContinue }
  $names = @($r.Out | ForEach-Object { "$_".Trim() } | Where-Object { $_ })
  $bad = @($names | Where-Object { $_ -cnotmatch $script:MigrationNamePattern })
  if ($bad.Count -gt 0) { throw "The migrations table holds $($bad.Count) unexpected value(s); evidence not written." }
  if ($names.Count -eq 0) { throw 'The migrations table is empty; evidence not written (the database does not look like a migrated Laravel database).' }
  $file = Join-Path $OutDir "ran-migrations-$stamp.txt"
  Set-Content -LiteralPath $file -Value $names -Encoding ascii
  [pscustomobject]@{ File = $file; Count = $names.Count; Sha256 = (Get-FileHash -LiteralPath $file -Algorithm SHA256).Hash; CurrentJsonPresent = (Test-Path (Join-Path $Root 'releases\current.json')); Names = $names }
}
