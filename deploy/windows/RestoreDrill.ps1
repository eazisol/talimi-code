<#
.SYNOPSIS
  Library for the staging database backup/restore drill (dot-sourced by Invoke-RestoreDrill.ps1 and Test-RestoreDrill.ps1).

.DESCRIPTION
  Restores a SQL backup of talimi_staging into a UNIQUE TEMPORARY database named talimi_drill_<yyyyMMdd>_<HHmmss>_<6 hex>,
  verifies the backup file, the restored tables and the schema, then drops the temporary database again. The backup file is
  never modified or deleted. The live database is only ever read through information_schema (schema names only, no row counts).

  Safety model (every item is covered by Test-RestoreDrill.ps1):
   * Plan mode is the default: no database connection, nothing is created. -Execute needs -ApprovalRef AND
     -ApproveCreateDropTempDatabase before the temporary database is created or dropped.
   * Every SQL statement the drill sends is checked by Assert-SafeStatement (allowlist). Anything else is refused before it
     leaves the script, so talimi_staging, any other database and any CPA database cannot be written to.
   * The restore runs with --database=<temp> only, after the dump was scanned for statements that could escape it
     (CREATE/DROP DATABASE, USE, mysql client commands such as \! or source, GRANT/USER statements).
   * Credentials only ever live in a temporary --defaults-extra-file inside the restricted backups folder (removed in
     finally); they are never on a command line, and everything printed or logged is masked.
   * The temporary database is dropped only if THIS run created it and its name matches the drill pattern exactly.
#>

$script:MysqlRunner = $null   # test hook: scriptblock($Cnf, $Sql, $InputFile, $Database) -> @{ Code; Out; Err }
$script:DumpRunner  = $null   # test hook: scriptblock($Cnf, $Database, $ResultFile) -> @{ Code; Out; Err }
$script:SecretValues = @()
$script:DrillLog = $null

function Set-DrillSecrets([string[]]$Values) { $script:SecretValues = @($Values | Where-Object { $_ -and $_.Length -ge 4 }) }
function Mask-Drill([string]$Text) { if ($null -eq $Text) { return '' }; foreach ($s in $script:SecretValues) { $Text = $Text.Replace($s, '***') }; $Text }
function Say-Drill([string]$Message) {
  $line = '[{0}] {1}' -f (Get-Date -Format 'HH:mm:ss'), (Mask-Drill $Message)
  Write-Host $line
  if ($script:DrillLog) { Add-Content -Path $script:DrillLog -Value $line }
}

# ---- names ---------------------------------------------------------------------------------------------------------
$script:DrillNamePattern = '^talimi_drill_[0-9]{8}_[0-9]{6}_[0-9a-f]{6}$'

function New-DrillDatabaseName {
  'talimi_drill_{0}_{1}' -f (Get-Date).ToUniversalTime().ToString('yyyyMMdd_HHmmss'), ([guid]::NewGuid().ToString('N').Substring(0, 6))
}

function Test-DrillDatabaseName([string]$Name, [string]$LiveDatabase) {
  if ($Name -cnotmatch $script:DrillNamePattern) { return $false }
  if ($LiveDatabase -and $Name -ieq $LiveDatabase) { return $false }
  if ($Name -match 'cpa') { return $false }
  $true
}

function Assert-DrillDatabaseName([string]$Name, [string]$LiveDatabase) {
  if (-not (Test-DrillDatabaseName $Name $LiveDatabase)) { throw "Refusing: '$Name' is not a valid temporary drill database name (expected talimi_drill_yyyyMMdd_HHmmss_xxxxxx, never the live database)." }
}

# ---- SQL allowlist -------------------------------------------------------------------------------------------------
function Assert-SafeStatement([string]$Sql, [string]$LiveDatabase) {
  $s = ($Sql -replace '\s+', ' ').Trim()
  $schemaCols = "^SELECT (table_name|table_name, COUNT\(\*\)) FROM information_schema\.(tables|columns) WHERE table_schema='[A-Za-z0-9_]{1,64}'( AND table_type='BASE TABLE')?( GROUP BY table_name)? ORDER BY table_name$"
  $ok = $false
  if ($s -ceq 'SELECT VERSION()') { $ok = $true }
  elseif ($s -cmatch $schemaCols) { $ok = $true }
  elseif ($s -cmatch "^SELECT schema_name FROM information_schema\.schemata WHERE schema_name='[A-Za-z0-9_]{1,64}'$") { $ok = $true }
  elseif ($s -cmatch '^(CREATE DATABASE|DROP DATABASE) `([A-Za-z0-9_]+)`( CHARACTER SET utf8mb4)?$') {
    Assert-DrillDatabaseName $Matches[2] $LiveDatabase
    $ok = (($Matches[1] -eq 'CREATE DATABASE') -eq [bool]$Matches[3])
  }
  elseif ($s -cmatch '^SELECT COUNT\(\*\), IFNULL\(MAX\(batch\), 0\) FROM `([A-Za-z0-9_]+)`\.`migrations`$') {
    Assert-DrillDatabaseName $Matches[1] $LiveDatabase
    $ok = $true
  }
  if (-not $ok) { throw "Refusing a SQL statement that is not on the restore-drill allowlist: $s" }
}

# ---- credentials file (never a command line) -----------------------------------------------------------------------
function ConvertTo-CnfValue([string]$Value) { '"' + ($Value.Replace('\', '\\').Replace('"', '\"')) + '"' }

function Write-DrillCnf([string]$Path, [string]$DbHost, [string]$Port, [string]$User, [string]$Password) {
  $lines = @('[client]', "host=$(ConvertTo-CnfValue $DbHost)", "user=$(ConvertTo-CnfValue $User)", "password=$(ConvertTo-CnfValue $Password)")
  if ($Port) { $lines += "port=$Port" }
  [IO.File]::WriteAllText($Path, (($lines -join "`r`n") + "`r`n"), (New-Object Text.UTF8Encoding($false)))
}

function Read-EnvFile([string]$Path) {
  $map = @{}
  foreach ($l in (Get-Content -LiteralPath $Path)) { if ($l -match '^\s*([A-Z0-9_]+)\s*=\s*(.*)$') { $map[$Matches[1]] = $Matches[2].Trim().Trim('"').Trim("'") } }
  $map
}

# ---- backup file verification --------------------------------------------------------------------------------------
$script:DangerousLine = '(?i)^\s*((/\*!\d+\s+)?((CREATE|DROP)\s+(DATABASE|SCHEMA)\b|USE\s|GRANT\s|REVOKE\s|(CREATE|ALTER|DROP|RENAME)\s+USER\b|SET\s+PASSWORD\b|SYSTEM\s|SOURCE\s|TEE\s|PAGER\s|CONNECT\s|LOAD\s+DATA\b|SHUTDOWN\b|INSTALL\s+PLUGIN\b)|\\)'

function Test-BackupFile([string]$Path) {
  $problems = New-Object System.Collections.Generic.List[string]
  $tables = New-Object System.Collections.Generic.List[string]
  $hash = ''; $bytes = 0L
  if (-not (Test-Path -LiteralPath $Path -PathType Leaf)) {
    $problems.Add("backup file not found: $Path")
    return [pscustomobject]@{ Ok = $false; Problems = @($problems); Tables = @(); Sha256 = ''; Bytes = 0L }
  }
  $bytes = (Get-Item -LiteralPath $Path).Length
  if ($bytes -lt 1024) { $problems.Add("backup is suspiciously small ($bytes bytes)") }
  $first = @(Get-Content -LiteralPath $Path -TotalCount 5 -ErrorAction SilentlyContinue)
  if (-not ($first | Where-Object { $_ -match '^-- (MySQL|MariaDB) dump' })) { $problems.Add('missing "-- MySQL dump" header (not a mysqldump file)') }
  $tail = ''
  $fs = [IO.File]::Open($Path, 'Open', 'Read', 'ReadWrite')
  try {
    $n = [int][math]::Min(8192, $fs.Length); [void]$fs.Seek(-$n, 'End')
    $buf = New-Object byte[] $n; [void]$fs.Read($buf, 0, $n); $tail = [Text.Encoding]::UTF8.GetString($buf)
  } finally { $fs.Dispose() }
  if ($tail -notmatch '-- Dump completed') { $problems.Add('backup does not end with "-- Dump completed" (truncated or interrupted dump)') }
  $badLines = 0
  foreach ($line in [IO.File]::ReadLines($Path)) {
    if ($line.Length -gt 0 -and $line[0] -ne '-' -and $line -match $script:DangerousLine) {
      $badLines++
      if ($badLines -le 3) { $problems.Add("backup contains a statement the drill refuses to replay: " + ($line.Trim().Substring(0, [math]::Min(60, $line.Trim().Length)))) }
    }
    if ($line -match '^CREATE TABLE (IF NOT EXISTS )?`([^`]+)`') { $tables.Add($Matches[2]) }
  }
  if ($tables.Count -eq 0) { $problems.Add('backup contains no CREATE TABLE statements') }
  $hash = (Get-FileHash -LiteralPath $Path -Algorithm SHA256).Hash
  [pscustomobject]@{ Ok = ($problems.Count -eq 0); Problems = @($problems); Tables = @($tables | Sort-Object -Unique); Sha256 = $hash; Bytes = $bytes }
}

# ---- tool lookup + execution ---------------------------------------------------------------------------------------
function Find-MysqlTool([string]$Explicit, [string]$Name) {
  if ($Explicit) { if (Test-Path -LiteralPath $Explicit -PathType Leaf) { return $Explicit } else { throw "$Name not found at $Explicit" } }
  $c = Get-Command $Name -ErrorAction SilentlyContinue
  if ($c) { return $c.Source }
  foreach ($g in (Get-ChildItem "C:\Program Files\MySQL\*\bin\$Name" -ErrorAction SilentlyContinue)) { return $g.FullName }
  throw "$Name was not found. Pass the path with -Mysql / -MysqlDump."
}

function Invoke-Native([string]$Exe, [string[]]$ArgList, [string]$StdinFile, [string]$WorkDir) {
  $so = Join-Path $WorkDir ("out-" + [guid]::NewGuid().ToString('N').Substring(0, 8) + '.tmp'); $se = "$so.err"
  try {
    $p = @{ FilePath = $Exe; ArgumentList = $ArgList; Wait = $true; PassThru = $true; NoNewWindow = $true; RedirectStandardOutput = $so; RedirectStandardError = $se }
    if ($StdinFile) { $p.RedirectStandardInput = $StdinFile }
    $proc = Start-Process @p
    $out = if (Test-Path $so) { @(Get-Content -LiteralPath $so) } else { @() }
    $err = if (Test-Path $se) { @(Get-Content -LiteralPath $se) } else { @() }
    [pscustomobject]@{ Code = $proc.ExitCode; Out = $out; Err = $err }
  } finally { Remove-Item $so, $se -Force -ErrorAction SilentlyContinue }
}

function Invoke-DrillMysql([string]$Cnf, [string]$Sql, [string]$InputFile, [string]$Database, [string]$LiveDatabase) {
  if ($Sql) { Assert-SafeStatement $Sql $LiveDatabase; Say-Drill "    SQL> $(($Sql -replace '\s+', ' ').Trim())" }
  if ($InputFile) {
    Assert-DrillDatabaseName $Database $LiveDatabase      # a file is only ever replayed into the temporary database
    Say-Drill "    restore file into $Database"
  }
  if ($script:MysqlRunner) { return (& $script:MysqlRunner $Cnf $Sql $InputFile $Database) }
  $a = @("--defaults-extra-file=$Cnf", '--batch', '--skip-column-names', '--default-character-set=utf8mb4')
  if ($InputFile) { $a += '--max-allowed-packet=256M' }
  if ($Database) { $a += "--database=$Database" }
  if ($Sql) { $a += @('-e', ('"' + $Sql + '"')) }
  Invoke-Native $script:MysqlExe $a $InputFile (Split-Path $Cnf)
}

function Invoke-DrillDump([string]$Cnf, [string]$Database, [string]$ResultFile) {
  if ($script:DumpRunner) { return (& $script:DumpRunner $Cnf $Database $ResultFile) }
  Invoke-Native $script:DumpExe @("--defaults-extra-file=$Cnf", '--single-transaction', '--routines', '--triggers', '--no-tablespaces', "--result-file=$ResultFile", $Database) $null (Split-Path $Cnf)
}

function Assert-MysqlOk($Result, [string]$What) {
  if ($Result.Code -ne 0) {
    $e = (@($Result.Err) -join ' ' ) ; $e = (Mask-Drill $e); if ($e.Length -gt 400) { $e = $e.Substring(0, 400) }
    throw "$What failed (exit $($Result.Code)): $e"
  }
}

# ---- schema comparison ---------------------------------------------------------------------------------------------
function Compare-TableSets([string[]]$Expected, [string[]]$Actual) {
  $e = @($Expected | Sort-Object -Unique); $a = @($Actual | Sort-Object -Unique)
  [pscustomobject]@{
    Missing    = @($e | Where-Object { $a -cnotcontains $_ })
    Unexpected = @($a | Where-Object { $e -cnotcontains $_ })
  }
}

# ---- the drill -----------------------------------------------------------------------------------------------------
function Invoke-RestoreDrill {
  [CmdletBinding()]
  param(
    [string]$Root = 'C:\Talimi-Staging',
    [string]$BackupFile = '',
    [switch]$CreateBackup,
    [switch]$Execute,
    [string]$ApprovalRef = '',
    [switch]$ApproveCreateDropTempDatabase,
    [switch]$KeepDatabase,
    [switch]$SkipLiveCompare,
    [string]$DrillDefaultsFile = '',
    [string]$Mysql = '',
    [string]$MysqlDump = '',
    [string]$EnvFile = '',
    [string]$BackupDir = '',
    [string]$LogDir = ''
  )
  $ErrorActionPreference = 'Stop'
  $stamp = (Get-Date).ToUniversalTime().ToString('yyyyMMdd-HHmmss')
  if (-not $EnvFile)   { $EnvFile = Join-Path $Root 'source\backend\.env' }
  if (-not $BackupDir) { $BackupDir = Join-Path $Root 'backups' }
  if (-not $LogDir)    { $LogDir = Join-Path $Root 'deploy-logs' }
  $script:DrillLog = $null   # set only once the .env was found: nothing is created on a host that is not the staging server

  $report = [ordered]@{ time = (Get-Date).ToUniversalTime().ToString('s') + 'Z'; mode = $(if ($Execute) { 'execute' } else { 'plan' }); result = 'FAILED'; approval = $ApprovalRef
    tempDatabase = ''; backupFile = ''; backupSha256 = ''; backupBytes = 0; backupUnchanged = $null; backupCreatedByDrill = $false
    tablesInBackup = 0; tablesRestored = 0; migrationsRows = $null; liveDrift = @(); tempDatabaseDropped = $null; mysqlVersion = ''; problems = @() }
  $created = $false; $drill = ''; $cnfLive = $null; $cnfDrill = $null; $lock = $null; $live = ''
  try {
    if (-not (Test-Path -LiteralPath $EnvFile)) { throw "Cannot read the Laravel .env at $EnvFile" }
    foreach ($dir in @($BackupDir, $LogDir)) { New-Item -ItemType Directory -Force -Path $dir | Out-Null }
    $script:DrillLog = Join-Path $LogDir "restore-drill-$stamp.log"
    $envMap = Read-EnvFile $EnvFile
    foreach ($k in 'DB_HOST', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD') { if (-not $envMap[$k]) { throw "$k is missing in the Laravel .env" } }
    if ($envMap['DB_CONNECTION'] -and $envMap['DB_CONNECTION'] -notmatch '^(mysql|mariadb)$') { throw "DB_CONNECTION is '$($envMap['DB_CONNECTION'])'; the drill only supports MySQL." }
    $live = $envMap['DB_DATABASE']
    if ($live -match '(?i)cpa') { throw "Refusing: DB_DATABASE '$live' looks like a CPA database." }
    Set-DrillSecrets @($envMap['DB_PASSWORD'])
    Say-Drill "Restore drill ($($report.mode)) for live database '$live' (never modified). Log: $script:DrillLog"

    # ---- approval gate ------------------------------------------------------------------------------------------
    if ($Execute) {
      if ($ApprovalRef -notmatch '^[A-Za-z0-9._#:/-]{4,64}$') { throw 'Execute needs -ApprovalRef <reference of the approval, 4-64 chars, e.g. a ticket id or "owner-2026-11-19">.' }
      if (-not $ApproveCreateDropTempDatabase) { throw 'Execute needs -ApproveCreateDropTempDatabase: it states that creating and dropping the temporary database on this server is approved.' }
    }

    # ---- pick the backup ----------------------------------------------------------------------------------------
    if ($BackupFile -and $CreateBackup) { throw 'Use either -BackupFile or -CreateBackup, not both.' }
    $dumpFile = $BackupFile
    if (-not $dumpFile -and -not $CreateBackup) {
      $latest = Get-ChildItem -LiteralPath $BackupDir -Filter '*.sql' -ErrorAction SilentlyContinue | Sort-Object LastWriteTime -Descending | Select-Object -First 1
      if (-not $latest) {
        if ($Execute) { throw "No backup given and no *.sql in $BackupDir. Use -CreateBackup or -BackupFile." }
        Say-Drill "No existing *.sql backup in $BackupDir. The plan continues; a real run needs -CreateBackup (fresh read-only dump) or -BackupFile."
      } else { $dumpFile = $latest.FullName; Say-Drill "Using the newest existing backup: $dumpFile" }
    }
    if ($CreateBackup -and -not $Execute) { Say-Drill 'Plan: -CreateBackup would run mysqldump (read-only, --single-transaction) into the backups folder; nothing is dumped in plan mode.' }

    $drill = New-DrillDatabaseName
    Assert-DrillDatabaseName $drill $live
    $report.tempDatabase = $drill

    if (-not $Execute) {
      if ($dumpFile) {
        $chk = Test-BackupFile $dumpFile
        $report.backupFile = $dumpFile; $report.backupSha256 = $chk.Sha256; $report.backupBytes = $chk.Bytes; $report.tablesInBackup = $chk.Tables.Count
        if (-not $chk.Ok) { throw ("Backup file verification failed: " + ($chk.Problems -join '; ')) }
        Say-Drill "Backup file verified offline: $($chk.Bytes) bytes, $($chk.Tables.Count) tables, sha256 $($chk.Sha256)"
      }
      # readiness: the MySQL client tools a real run needs must exist (a missing tool fails the plan, so it is found before the real run)
      if (-not $script:MysqlRunner) { $script:MysqlExe = Find-MysqlTool $Mysql 'mysql.exe'; Say-Drill "mysql client: $script:MysqlExe" }
      if ($CreateBackup -and -not $script:DumpRunner) { $script:DumpExe = Find-MysqlTool $MysqlDump 'mysqldump.exe'; Say-Drill "mysqldump: $script:DumpExe" }
      if ($CreateBackup) { Say-Drill "A real run would write the fresh backup to $(Join-Path $BackupDir "drill-backup-$stamp.sql") (kept, never deleted)." }
      if (-not $dumpFile -and -not $CreateBackup) { $report.problems = @('plan note: no backup available yet; use -CreateBackup for a real run') }
      Say-Drill "PLAN ONLY (no database connection made, nothing created). A real run would create '$drill', restore, verify, then drop it."
      Say-Drill 'To run it: add -Execute -ApprovalRef <ref> -ApproveCreateDropTempDatabase'
      $report.result = 'PLAN'
    }
    else {

    # ---- execute ------------------------------------------------------------------------------------------------
    $script:MysqlExe = if ($script:MysqlRunner) { 'mysql' } else { Find-MysqlTool $Mysql 'mysql.exe' }
    if ($CreateBackup) { $script:DumpExe = if ($script:DumpRunner) { 'mysqldump' } else { Find-MysqlTool $MysqlDump 'mysqldump.exe' } }
    try { $lock = [IO.File]::Open((Join-Path $BackupDir 'restore-drill.lock'), 'OpenOrCreate', 'ReadWrite', 'None') } catch { throw 'Another restore drill is running.' }

    $cnfLive = Join-Path $BackupDir "tmp-drill-live-$stamp.cnf"
    Write-DrillCnf $cnfLive $envMap['DB_HOST'] $envMap['DB_PORT'] $envMap['DB_USERNAME'] $envMap['DB_PASSWORD']
    $cnfDrill = $cnfLive
    if ($DrillDefaultsFile) {
      if (-not (Test-Path -LiteralPath $DrillDefaultsFile -PathType Leaf)) { throw "-DrillDefaultsFile not found: $DrillDefaultsFile" }
      $cnfDrill = $DrillDefaultsFile
      $dtxt = Get-Content -LiteralPath $DrillDefaultsFile -Raw
      $dm = [regex]::Match($dtxt, '(?im)^\s*password\s*=\s*"?([^"\r\n]+)"?'); if ($dm.Success) { Set-DrillSecrets @($envMap['DB_PASSWORD'], $dm.Groups[1].Value) }
    }

    $r = Invoke-DrillMysql $cnfLive 'SELECT VERSION()' $null $null $live
    Assert-MysqlOk $r 'Connecting to MySQL'
    $report.mysqlVersion = (@($r.Out) -join '').Trim(); Say-Drill "MySQL server version: $($report.mysqlVersion)"

    if ($CreateBackup) {
      # The dump is written to <final>.partial and only renamed to the final *.sql name after it verified. A failed or interrupted dump therefore
      # never leaves a *.sql that a later run could mistake for a good backup, and the path is reported even when the dump fails.
      $finalFile = Join-Path $BackupDir "drill-backup-$stamp.sql"
      $dumpFile = "$finalFile.partial"
      $report.backupFile = $dumpFile; $report.backupCreatedByDrill = $true
      Say-Drill "Creating a fresh backup of '$live' (read-only dump) -> $dumpFile"
      $d = Invoke-DrillDump $cnfLive $live $dumpFile
      Assert-MysqlOk $d 'mysqldump'
      if (-not (Test-Path -LiteralPath $dumpFile -PathType Leaf)) { throw "mysqldump reported success but wrote no file at $dumpFile" }
    }
    $chk = Test-BackupFile $dumpFile
    if ($CreateBackup -and $chk.Ok) {
      Move-Item -LiteralPath $dumpFile -Destination $finalFile
      $dumpFile = $finalFile; Say-Drill "Fresh backup verified and kept as $finalFile"
    }
    $report.backupFile = $dumpFile; $report.backupSha256 = $chk.Sha256; $report.backupBytes = $chk.Bytes; $report.tablesInBackup = $chk.Tables.Count
    if (-not $chk.Ok) { throw ("Backup file verification failed: " + ($chk.Problems -join '; ')) }
    Say-Drill "Backup file verified: $($chk.Bytes) bytes, $($chk.Tables.Count) tables, sha256 $($chk.Sha256)"

    # ---- create the temporary database --------------------------------------------------------------------------
    $r = Invoke-DrillMysql $cnfDrill "SELECT schema_name FROM information_schema.schemata WHERE schema_name='$drill'" $null $null $live
    Assert-MysqlOk $r 'Checking the temporary database name'
    if ((@($r.Out) -join '').Trim()) { throw "Temporary database '$drill' already exists; refusing to reuse it." }
    $r = Invoke-DrillMysql $cnfDrill ('CREATE DATABASE `' + $drill + '` CHARACTER SET utf8mb4') $null $null $live
    if ($r.Code -ne 0) { throw ("Creating the temporary database failed. The MySQL account used probably lacks the CREATE privilege on talimi_drill_%. " +
      "Either have a DBA run: GRANT ALL ON ``talimi\_drill\_%``.* TO '<account>'@'<host>' (scoped to drill databases only), or pass -DrillDefaultsFile <my.cnf style file of a privileged account>. Detail: " + (Mask-Drill ((@($r.Err) -join ' ')))) }
    $created = $true; Say-Drill "Created temporary database $drill"

    # ---- restore --------------------------------------------------------------------------------------------------
    $r = Invoke-DrillMysql $cnfDrill $null $dumpFile $drill $live
    Assert-MysqlOk $r 'Restoring the backup into the temporary database'
    Say-Drill 'Restore finished without errors'

    # ---- verify restored tables + schema ---------------------------------------------------------------------------
    $q = "SELECT table_name FROM information_schema.tables WHERE table_schema='$drill' AND table_type='BASE TABLE' ORDER BY table_name"
    $r = Invoke-DrillMysql $cnfDrill $q $null $null $live; Assert-MysqlOk $r 'Reading the restored tables'
    $restored = @($r.Out | Where-Object { $_ -and $_.Trim() } | ForEach-Object { $_.Trim() })
    $report.tablesRestored = $restored.Count
    $cmp = Compare-TableSets $chk.Tables $restored
    if ($cmp.Missing.Count -gt 0 -or $cmp.Unexpected.Count -gt 0) {
      throw ("Restored tables differ from the backup. Missing: [$($cmp.Missing -join ', ')] Unexpected: [$($cmp.Unexpected -join ', ')]")
    }
    $q = "SELECT table_name, COUNT(*) FROM information_schema.columns WHERE table_schema='$drill' GROUP BY table_name ORDER BY table_name"
    $r = Invoke-DrillMysql $cnfDrill $q $null $null $live; Assert-MysqlOk $r 'Reading the restored columns'
    $withCols = @($r.Out | Where-Object { $_ -match '\S' } | ForEach-Object { ($_ -split "`t")[0].Trim() })
    $noCols = @($restored | Where-Object { $withCols -cnotcontains $_ })
    if ($noCols.Count -gt 0) { throw "Restored tables without any column: $($noCols -join ', ')" }
    Say-Drill "Schema verified: $($restored.Count) tables restored, all match the backup, every table has columns"

    if ($restored -ccontains 'migrations') {
      $r = Invoke-DrillMysql $cnfDrill ('SELECT COUNT(*), IFNULL(MAX(batch), 0) FROM `' + $drill + '`.`migrations`') $null $null $live; Assert-MysqlOk $r 'Reading the restored migrations table'
      $parts = ((@($r.Out) -join '') -split "`t"); $report.migrationsRows = [int]$parts[0]
      if ($report.migrationsRows -lt 1) { throw 'The restored migrations table is empty (the backup holds no migration history).' }
      Say-Drill "Migration history present: $($report.migrationsRows) entries, latest batch $($parts[1].Trim()) (informational, not compared with live counts)"
    } else { throw 'The backup has no "migrations" table; it is not a Laravel database backup.' }

    if (-not $SkipLiveCompare) {
      $q = "SELECT table_name FROM information_schema.tables WHERE table_schema='$live' AND table_type='BASE TABLE' ORDER BY table_name"
      $r = Invoke-DrillMysql $cnfLive $q $null $null $live
      if ($r.Code -eq 0) {
        $liveTables = @($r.Out | Where-Object { $_ -and $_.Trim() } | ForEach-Object { $_.Trim() })
        $d2 = Compare-TableSets $liveTables $restored
        $drift = @(); foreach ($t in $d2.Missing) { $drift += "live has '$t', backup does not" }; foreach ($t in $d2.Unexpected) { $drift += "backup has '$t', live does not" }
        $report.liveDrift = $drift
        if ($drift.Count -eq 0) { Say-Drill 'Live schema comparison: table sets are identical (names only; row counts are deliberately not compared)' }
        else { Say-Drill "Live schema comparison (informational, expected when the backup is older than the live schema): $($drift -join '; ')" }
      } else { Say-Drill 'Live schema comparison skipped: the live schema could not be read (informational only).' }
    }
    $report.result = 'PASSED'
    }
  }
  catch {
    $report.result = 'FAILED'; $report.problems = @($report.problems) + (Mask-Drill $_.Exception.Message)
    Say-Drill "FAILED: $(Mask-Drill $_.Exception.Message)"
  }
  finally {
    if ($created) {
      if ($KeepDatabase) { Say-Drill "Temporary database kept as requested (-KeepDatabase): $drill. Drop it later with the same script's cleanup or a DBA." ; $report.tempDatabaseDropped = $false }
      else {
        try {
          $r = Invoke-DrillMysql $cnfDrill ('DROP DATABASE `' + $drill + '`') $null $null $live
          Assert-MysqlOk $r 'Dropping the temporary database'
          $r = Invoke-DrillMysql $cnfDrill "SELECT schema_name FROM information_schema.schemata WHERE schema_name='$drill'" $null $null $live
          if ((@($r.Out) -join '').Trim()) { throw 'the temporary database still exists after DROP' }
          $report.tempDatabaseDropped = $true; Say-Drill "Dropped temporary database $drill"
        } catch {
          $report.tempDatabaseDropped = $false; $report.result = 'FAILED'
          $report.problems = @($report.problems) + ("Cleanup failed: " + (Mask-Drill $_.Exception.Message))
          Say-Drill ("CLEANUP FAILED - drop it manually with a DBA account: DROP DATABASE ``$drill``;  (" + (Mask-Drill $_.Exception.Message) + ')')
        }
      }
    }
    if ($report.backupFile -and $report.backupSha256 -and (Test-Path -LiteralPath $report.backupFile)) {
      $after = (Get-FileHash -LiteralPath $report.backupFile -Algorithm SHA256).Hash
      $report.backupUnchanged = ($after -eq $report.backupSha256)
      if (-not $report.backupUnchanged) { $report.result = 'FAILED'; $report.problems = @($report.problems) + 'The backup file changed during the drill.' }
      else { Say-Drill "Backup file preserved and unchanged: $($report.backupFile)" }
    }
    foreach ($c in @($cnfLive)) { if ($c) { Remove-Item -LiteralPath $c -Force -ErrorAction SilentlyContinue } }
    if ($lock) { $lock.Dispose(); Remove-Item (Join-Path $BackupDir 'restore-drill.lock') -Force -ErrorAction SilentlyContinue }
    if ($script:DrillLog) {
      $jsonPath = Join-Path $LogDir "restore-drill-$stamp.json"
      ([pscustomobject]$report | ConvertTo-Json -Depth 5) | Set-Content -LiteralPath $jsonPath -Encoding utf8
      Say-Drill "RESULT: $($report.result)  (report: $jsonPath)"
    } else { Write-Host "RESULT: $($report.result)" }
  }
  [pscustomobject]$report
}
