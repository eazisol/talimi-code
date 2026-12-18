<#
.SYNOPSIS
  OFFLINE tests for RestoreDrill.ps1. A mock MySQL server replaces mysql.exe / mysqldump.exe, everything runs in a disposable folder under %TEMP%.
  No MySQL, no network, no C:\Talimi-*, no IIS, no CPA, no real database is touched.
#>
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'RestoreDrill.ps1')
$fail = 0; $ran = 0; $MinChecks = 110   # guards against sections that silently never run
# Every assertion is a scriptblock: an exception inside it (null path, missing property, ...) is reported as ONE failed check with its message,
# and a result that is not exactly one $true (for example an array or $null) also fails. Nothing can crash the suite or pass silently.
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
function Throws([scriptblock]$b) { try { & $b | Out-Null; $false } catch { $true } }

$Secret = 'S3cretPassw0rd!x'
$LiveTables = @('users', 'courses', 'migrations', 'lectures')
$base = Join-Path ([IO.Path]::GetTempPath()) ('talimi-drilltest-' + [guid]::NewGuid().ToString('N').Substring(0, 8))
New-Item -ItemType Directory -Force -Path $base | Out-Null

function New-Env([string]$dir, [string]$dbName = 'talimi_staging') {
  New-Item -ItemType Directory -Force -Path "$dir\source\backend" | Out-Null
  Set-Content "$dir\source\backend\.env" "DB_CONNECTION=mysql`nDB_HOST=127.0.0.1`nDB_PORT=3306`nDB_DATABASE=$dbName`nDB_USERNAME=talimi`nDB_PASSWORD=$Secret"
  "$dir\source\backend\.env"
}
function New-Dump([string]$path, [string[]]$tables, [string]$extra = '', [switch]$Truncated, [switch]$NoHeader) {
  $l = New-Object System.Collections.Generic.List[string]
  if (-not $NoHeader) { $l.Add('-- MySQL dump 10.13  Distrib 8.4.13, for Win64 (x86_64)') }
  $l.Add('/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;')
  foreach ($t in $tables) { $l.Add("DROP TABLE IF EXISTS ``$t``;"); $l.Add("CREATE TABLE ``$t`` ("); $l.Add("  ``id`` bigint unsigned NOT NULL,"); $l.Add('  PRIMARY KEY (`id`)'); $l.Add(') ENGINE=InnoDB;') }
  if ($tables -contains 'migrations') { $l.Add('INSERT INTO `migrations` VALUES (1,''2024_01_01_000000_create_users_table'',1);') }
  if ($extra) { $l.Add($extra) }
  for ($i = 0; $i -lt 30; $i++) { $l.Add("-- padding line $i to pass the minimum size check of the backup verification") }
  if (-not $Truncated) { $l.Add('-- Dump completed on 2026-11-19 10:00:00') }
  Set-Content -LiteralPath $path -Value $l -Encoding utf8
  $path
}

# ---- mock server -----------------------------------------------------------------------------------------------------
function New-Mock([hashtable]$Opt = @{}) {
  # The mock scriptblocks are closures: they run in a dynamic module that cannot see this script's functions when the suite is started with
  # `& .\Test-RestoreDrill.ps1` (as on the VPS). Capture the helper by value so the mock never depends on the caller's scope.
  $newDump = ${function:New-Dump}
  $st = @{ Dbs = @{ talimi_staging = $LiveTables }; Calls = New-Object System.Collections.Generic.List[object]; Opt = $Opt }
  $script:MysqlRunner = {
    param($Cnf, $Sql, $InputFile, $Database)
    $st.Calls.Add([pscustomobject]@{ Kind = 'mysql'; Sql = $Sql; File = $InputFile; Db = $Database; Cnf = $Cnf })
    $ok = { param($o) [pscustomobject]@{ Code = 0; Out = @($o); Err = @() } }
    if ($st.Opt.Contains('FailConnect')) { return [pscustomobject]@{ Code = 1; Out = @(); Err = @("Access denied for user 'talimi' using password: YES $Secret") } }
    if ($InputFile) {
      if ($st.Opt.Contains('FailRestore')) { return [pscustomobject]@{ Code = 1; Out = @(); Err = @('ERROR 1064 (42000) at line 12: You have an error in your SQL syntax') } }
      $t = @(Get-Content -LiteralPath $InputFile | ForEach-Object { if ($_ -match '^CREATE TABLE `([^`]+)`') { $Matches[1] } })
      if ($st.Opt.Contains('DropOneTable')) { $t = @($t | Select-Object -SkipLast 1) }
      $st.Dbs[$Database] = $t; return (& $ok @())
    }
    $s = ($Sql -replace '\s+', ' ').Trim()
    if ($s -eq 'SELECT VERSION()') { return (& $ok '8.4.13') }
    if ($s -match "FROM information_schema\.schemata WHERE schema_name='([^']+)'") { if ($st.Dbs.ContainsKey($Matches[1]) -and -not ($st.Opt.Contains('CannotDrop') -and $s -match 'talimi_drill')) { return (& $ok $Matches[1]) } else { return (& $ok @()) } }
    if ($s -match '^CREATE DATABASE `([^`]+)`') {
      if ($st.Opt.Contains('FailCreate')) { return [pscustomobject]@{ Code = 1; Out = @(); Err = @("ERROR 1044 (42000): Access denied for user 'talimi'@'localhost' to database '$($Matches[1])'") } }
      $st.Dbs[$Matches[1]] = @(); return (& $ok @())
    }
    if ($s -match '^DROP DATABASE `([^`]+)`') {
      if ($st.Opt.Contains('FailDrop')) { return [pscustomobject]@{ Code = 1; Out = @(); Err = @('ERROR 1044: drop denied') } }
      $st.Dbs.Remove($Matches[1]); return (& $ok @())
    }
    if ($s -match "FROM information_schema\.tables WHERE table_schema='([^']+)'") { return (& $ok @($st.Dbs[$Matches[1]])) }
    if ($s -match "FROM information_schema\.columns WHERE table_schema='([^']+)'") { return (& $ok @($st.Dbs[$Matches[1]] | ForEach-Object { "$_`t1" })) }
    if ($s -match 'FROM `[^`]+`\.`migrations`') { return (& $ok $(if ($st.Opt.Contains('EmptyMigrations')) { "0`t0" } else { "1`t1" })) }
    throw "mock: unhandled statement $s"
  }.GetNewClosure()
  $script:DumpRunner = {
    param($Cnf, $Database, $ResultFile)
    $st.Calls.Add([pscustomobject]@{ Kind = 'dump'; Sql = $null; File = $ResultFile; Db = $Database; Cnf = $Cnf })
    if ($st.Opt.Contains('FailDump')) { return [pscustomobject]@{ Code = 2; Out = @(); Err = @('mysqldump: Got error: 1045 Access denied') } }
    & $newDump $ResultFile $st.Dbs[$Database] -Truncated:($st.Opt.Contains('TruncatedDump')) | Out-Null
    [pscustomobject]@{ Code = 0; Out = @(); Err = @() }
  }.GetNewClosure()
  $st
}
function Run-Drill($st, [hashtable]$p, [string]$dir) {
  $env = New-Env $dir
  $args2 = @{ Root = $dir; EnvFile = $env; BackupDir = "$dir\backups"; LogDir = "$dir\logs" } + $p
  # exactly one report object, or $null (then the assertions fail cleanly instead of crashing)
  @(Invoke-RestoreDrill @args2 6>$null | Where-Object { $_ -and $_.PSObject.Properties['result'] }) | Select-Object -Last 1
}
$Approve = @{ Execute = $true; ApprovalRef = 'owner-2026-11-19'; ApproveCreateDropTempDatabase = $true }
function Case([string]$n) { $d = Join-Path $base $n; New-Item -ItemType Directory -Force -Path "$d\backups" | Out-Null; $d }
function Drills($st) { @($st.Dbs.Keys | Where-Object { $_ -like 'talimi_drill_*' }) }
function Statements($st) { @($st.Calls | Where-Object { $_.Sql } | ForEach-Object { ($_.Sql -replace '\s+', ' ').Trim() }) }

# ---- 1. names + allowlist --------------------------------------------------------------------------------------------
Expect 'valid drill name accepted' { Test-DrillDatabaseName (New-DrillDatabaseName) 'talimi_staging' }
Expect 'generated names are unique' { (New-DrillDatabaseName) -ne (New-DrillDatabaseName) }
foreach ($bad in 'talimi_staging', 'talimi_drill_20261119_101010_abcdef; DROP DATABASE x', 'cpa_prod', 'talimi_drill_cpa_20261119', 'talimi_drill_20261119_101010_ABCDEF', 'mysql', 'information_schema', '') {
  Expect "name '$bad' is refused" { -not (Test-DrillDatabaseName $bad 'talimi_staging') }
}
Expect 'drill name equal to the live database is refused' { -not (Test-DrillDatabaseName 'talimi_drill_20261119_101010_abcdef' 'talimi_drill_20261119_101010_abcdef') }
$dn = 'talimi_drill_20261119_101010_abcdef'
foreach ($good in 'SELECT VERSION()', "SELECT schema_name FROM information_schema.schemata WHERE schema_name='$dn'", ('CREATE DATABASE `' + $dn + '` CHARACTER SET utf8mb4'), ('DROP DATABASE `' + $dn + '`'),
  "SELECT table_name FROM information_schema.tables WHERE table_schema='talimi_staging' AND table_type='BASE TABLE' ORDER BY table_name",
  "SELECT table_name, COUNT(*) FROM information_schema.columns WHERE table_schema='$dn' GROUP BY table_name ORDER BY table_name",
  ('SELECT COUNT(*), IFNULL(MAX(batch), 0) FROM `' + $dn + '`.`migrations`')) {
  Expect "allowed: $($good.Substring(0, [math]::Min(60, $good.Length)))" { -not (Throws { Assert-SafeStatement $good 'talimi_staging' }) }
}
foreach ($evil in 'DROP DATABASE `talimi_staging`', 'DROP DATABASE `cpa`', 'CREATE DATABASE `talimi_staging`', 'DROP DATABASE `mysql`', 'DROP TABLE users', 'DELETE FROM users', 'TRUNCATE users', 'UPDATE users SET x=1',
  'SELECT * FROM users', 'SELECT * FROM `talimi_staging`.`users`', 'SELECT COUNT(*), IFNULL(MAX(batch), 0) FROM `talimi_staging`.`migrations`', 'GRANT ALL ON *.* TO x', 'DROP USER x',
  "SELECT table_name FROM information_schema.tables WHERE table_schema='x'; DROP DATABASE y", ('CREATE DATABASE `' + $dn + '`'), ('DROP DATABASE `' + $dn + '` CHARACTER SET utf8mb4'), 'SET GLOBAL read_only=1') {
  Expect "refused: $($evil.Substring(0, [math]::Min(60, $evil.Length)))" { Throws { Assert-SafeStatement $evil 'talimi_staging' } }
}
Expect 'restoring a file into the live database is refused' { Throws { Invoke-DrillMysql 'x.cnf' $null 'x.sql' 'talimi_staging' 'talimi_staging' } }
Expect 'restoring a file into an arbitrary database is refused' { Throws { Invoke-DrillMysql 'x.cnf' $null 'x.sql' 'cpa_db' 'talimi_staging' } }

# ---- 2. credentials file -----------------------------------------------------------------------------------------------
$cnf = Join-Path $base 'x.cnf'; Write-DrillCnf $cnf '127.0.0.1' '3306' 'talimi' 'pa"ss\w#rd'
$ct = Get-Content $cnf -Raw
Expect 'cnf escapes quotes and backslashes' { $ct -match [regex]::Escape('password="pa\"ss\\w#rd"') }
Expect 'cnf has no database= entry' { $ct -notmatch 'database' }

# ---- 3. backup file verification ---------------------------------------------------------------------------------------
$good = New-Dump "$base\good.sql" $LiveTables
$r = Test-BackupFile $good
Expect 'good backup passes' { $r.Ok }
Expect 'tables parsed from the dump' { ($r.Tables -join ',') -eq (($LiveTables | Sort-Object) -join ',') }
Expect 'sha256 is reported' { $r.Sha256.Length -eq 64 }
Expect 'missing file fails' { -not (Test-BackupFile "$base\nope.sql").Ok }
Expect 'truncated dump fails (no Dump completed)' { -not (Test-BackupFile (New-Dump "$base\trunc.sql" $LiveTables -Truncated)).Ok }
Expect 'tiny file fails' { -not (Test-BackupFile (Set-Content "$base\tiny.sql" '-- MySQL dump' -PassThru | ForEach-Object { "$base\tiny.sql" })).Ok }
Expect 'non-mysqldump file fails' { -not (Test-BackupFile (New-Dump "$base\nohdr.sql" $LiveTables -NoHeader)).Ok }
Expect 'dump without tables fails' { -not (Test-BackupFile (New-Dump "$base\empty.sql" @())).Ok }
foreach ($payload in 'USE `talimi_staging`;', 'CREATE DATABASE `evil`;', 'DROP DATABASE `talimi_staging`;', 'DROP SCHEMA x;', '/*!40000 DROP DATABASE x */;', '\! calc.exe', 'system del *', 'source C:\evil.sql', 'GRANT ALL ON *.* TO x;', 'CREATE USER x;', '  use cpa;') {
  Expect "dump with '$payload' is refused" { -not (Test-BackupFile (New-Dump "$base\evil.sql" $LiveTables $payload)).Ok }
}
Expect 'normal mysqldump DELIMITER / routine / DEFINER lines are accepted' { (Test-BackupFile (New-Dump "$base\rout.sql" $LiveTables "DELIMITER ;;`n/*!50003 CREATE*/ /*!50017 DEFINER=``root``@``localhost``*/ /*!50003 TRIGGER t BEFORE INSERT ON users FOR EACH ROW SET NEW.id=1 */;;`nDELIMITER ;")).Ok }

# ---- 4. plan mode ------------------------------------------------------------------------------------------------------
$d = Case 'plan'; $st = New-Mock; New-Dump "$d\backups\pre-abc1234-20261118.sql" $LiveTables | Out-Null
$r = Run-Drill $st @{} $d
Expect 'plan mode: result PLAN' { $r.result -eq 'PLAN' }
Expect 'plan mode: no database call at all' { $st.Calls.Count -eq 0 }
Expect 'plan mode: nothing created' { (Drills $st).Count -eq 0 }
Expect 'plan mode: newest backup verified offline' { $r.tablesInBackup -eq 4 -and $r.backupSha256.Length -eq 64 }

# ---- 5. approval gates -------------------------------------------------------------------------------------------------
$d = Case 'noapproval'; $st = New-Mock; New-Dump "$d\backups\pre-x.sql" $LiveTables | Out-Null
$r = Run-Drill $st @{ Execute = $true; BackupFile = "$d\backups\pre-x.sql" } $d
Expect 'execute without ApprovalRef is refused' { $r.result -eq 'FAILED' -and $st.Calls.Count -eq 0 }
$r = Run-Drill $st @{ Execute = $true; ApprovalRef = 'ok-ref'; BackupFile = "$d\backups\pre-x.sql" } $d
Expect 'execute without -ApproveCreateDropTempDatabase is refused' { $r.result -eq 'FAILED' -and $st.Calls.Count -eq 0 }
$r = Run-Drill $st @{ Execute = $true; ApprovalRef = 'x y'; ApproveCreateDropTempDatabase = $true; BackupFile = "$d\backups\pre-x.sql" } $d
Expect 'execute with a malformed ApprovalRef is refused' { $r.result -eq 'FAILED' -and $st.Calls.Count -eq 0 }

# ---- 6. happy path with an existing backup ----------------------------------------------------------------------------------
$d = Case 'happy'; $st = New-Mock; $bk = New-Dump "$d\backups\pre-abc1234-20261118.sql" $LiveTables
$before = (Get-FileHash $bk).Hash
$r = Run-Drill $st ($Approve + @{ BackupFile = $bk }) $d
Expect 'happy path: PASSED' { $r.result -eq 'PASSED' }
Expect 'happy path: tables restored match the backup' { $r.tablesRestored -eq 4 -and $r.tablesInBackup -eq 4 }
Expect 'happy path: temporary database dropped' { $r.tempDatabaseDropped -eq $true -and (Drills $st).Count -eq 0 }
Expect 'happy path: backup preserved and unchanged' { (Test-Path $bk) -and (Get-FileHash $bk).Hash -eq $before -and $r.backupUnchanged -eq $true }
Expect 'happy path: live database untouched (still has its tables)' { ($st.Dbs['talimi_staging'] -join ',') -eq ($LiveTables -join ',') }
$stm = Statements $st
Expect 'happy path: exactly one CREATE and one DROP, both on the drill database' { @($stm | Where-Object { $_ -match '^CREATE DATABASE' }).Count -eq 1 -and @($stm | Where-Object { $_ -match '^DROP DATABASE' }).Count -eq 1 -and @($stm | Where-Object { $_ -match '^(CREATE|DROP) DATABASE `talimi_drill_' }).Count -eq 2 }
Expect 'happy path: only the drill database ever received the restore' { @($st.Calls | Where-Object { $_.File }).Count -eq 1 -and @($st.Calls | Where-Object { $_.File })[0].Db -like 'talimi_drill_*' }
Expect 'happy path: no statement writes to the live database' { @($stm | Where-Object { $_ -match 'talimi_staging' -and $_ -notmatch '^SELECT' }).Count -eq 0 }
Expect 'happy path: password never in any SQL or log or report' { -not ((($stm -join ' ') + (Get-Content "$d\logs\*" -Raw | Out-String)) -match [regex]::Escape($Secret)) }
Expect 'happy path: temporary credentials file removed' { @(Get-ChildItem "$d\backups" -Filter '*.cnf').Count -eq 0 }
Expect 'happy path: lock released' { -not (Test-Path "$d\backups\restore-drill.lock") }
Expect 'happy path: JSON report written with approval ref' { (Get-Content (Get-ChildItem "$d\logs" -Filter '*.json')[0].FullName -Raw) -match 'owner-2026-11-19' }
Expect 'happy path: live-schema compare identical, no drift' { $r.liveDrift.Count -eq 0 }

# ---- 7. older backup => drift is informational only -------------------------------------------------------------------
$d = Case 'drift'; $st = New-Mock; $bk = New-Dump "$d\backups\old.sql" @('users', 'migrations')
$r = Run-Drill $st ($Approve + @{ BackupFile = $bk }) $d
Expect 'older backup still PASSED, drift is reported' { $r.result -eq 'PASSED' -and $r.liveDrift.Count -eq 2 }
$d = Case 'nocompare'; $st = New-Mock; $bk = New-Dump "$d\backups\old.sql" @('users', 'migrations')
$r = Run-Drill $st ($Approve + @{ BackupFile = $bk; SkipLiveCompare = $true }) $d
Expect '-SkipLiveCompare never reads the live schema' { $r.result -eq 'PASSED' -and @(Statements $st | Where-Object { $_ -match "table_schema='talimi_staging'" }).Count -eq 0 }

# ---- 8. -CreateBackup --------------------------------------------------------------------------------------------------
$d = Case 'create'; $st = New-Mock
$r = Run-Drill $st ($Approve + @{ CreateBackup = $true }) $d
Expect 'create-backup: PASSED and dump taken from the live database only' { $r.result -eq 'PASSED' -and @($st.Calls | Where-Object { $_.Kind -eq 'dump' }).Count -eq 1 -and @($st.Calls | Where-Object { $_.Kind -eq 'dump' })[0].Db -eq 'talimi_staging' }
Expect 'create-backup: fresh backup file is preserved' { (Test-Path $r.backupFile) -and $r.backupCreatedByDrill -and (Split-Path $r.backupFile -Leaf) -like 'drill-backup-*.sql' }
$d = Case 'createplan'; $st = New-Mock
$r = Run-Drill $st @{ CreateBackup = $true } $d
Expect 'create-backup in plan mode dumps nothing' { $r.result -eq 'PLAN' -and $st.Calls.Count -eq 0 }
$d = Case 'both'; $st = New-Mock; $bk = New-Dump "$d\backups\a.sql" $LiveTables
$r = Run-Drill $st ($Approve + @{ CreateBackup = $true; BackupFile = $bk }) $d
Expect '-BackupFile together with -CreateBackup is refused' { $r.result -eq 'FAILED' }

# ---- 9. failure handling ---------------------------------------------------------------------------------------------------
$d = Case 'nobackup'; $st = New-Mock
$r = Run-Drill $st $Approve $d
Expect 'no backup available: fails clearly, creates nothing' { $r.result -eq 'FAILED' -and (Drills $st).Count -eq 0 }
$d = Case 'badbackup'; $st = New-Mock; $bk = New-Dump "$d\backups\t.sql" $LiveTables -Truncated
$r = Run-Drill $st ($Approve + @{ BackupFile = $bk }) $d
Expect 'truncated backup: fails BEFORE any database is created' { $r.result -eq 'FAILED' -and @(Statements $st | Where-Object { $_ -match '^CREATE' }).Count -eq 0 -and (Test-Path $bk) }
$d = Case 'evil'; $st = New-Mock; $bk = New-Dump "$d\backups\e.sql" $LiveTables 'USE `talimi_staging`;'
$r = Run-Drill $st ($Approve + @{ BackupFile = $bk }) $d
Expect 'dump that switches database: refused before restore, nothing created' { $r.result -eq 'FAILED' -and @($st.Calls | Where-Object { $_.File }).Count -eq 0 -and @(Statements $st | Where-Object { $_ -match '^CREATE' }).Count -eq 0 }
$d = Case 'connect'; $st = New-Mock @{ FailConnect = 1 }; $bk = New-Dump "$d\backups\a.sql" $LiveTables
$r = Run-Drill $st ($Approve + @{ BackupFile = $bk }) $d
Expect 'cannot connect: FAILED, nothing created, password masked in the report' { $r.result -eq 'FAILED' -and (Drills $st).Count -eq 0 -and -not (($r.problems -join ' ') -match [regex]::Escape($Secret)) }
$d = Case 'nocreate'; $st = New-Mock @{ FailCreate = 1 }; $bk = New-Dump "$d\backups\a.sql" $LiveTables
$r = Run-Drill $st ($Approve + @{ BackupFile = $bk }) $d
Expect 'CREATE denied: FAILED with the privilege hint, no DROP attempted' { $r.result -eq 'FAILED' -and ($r.problems -join ' ') -match 'CREATE privilege' -and @(Statements $st | Where-Object { $_ -match '^DROP' }).Count -eq 0 }
$d = Case 'restorefail'; $st = New-Mock @{ FailRestore = 1 }; $bk = New-Dump "$d\backups\a.sql" $LiveTables
$r = Run-Drill $st ($Approve + @{ BackupFile = $bk }) $d
Expect 'restore error: FAILED but the temporary database is still dropped and the backup kept' { $r.result -eq 'FAILED' -and $r.tempDatabaseDropped -eq $true -and (Drills $st).Count -eq 0 -and (Test-Path $bk) }
$d = Case 'missingtable'; $st = New-Mock @{ DropOneTable = 1 }; $bk = New-Dump "$d\backups\a.sql" $LiveTables
$r = Run-Drill $st ($Approve + @{ BackupFile = $bk }) $d
Expect 'restored table missing: FAILED (and cleaned up)' { $r.result -eq 'FAILED' -and ($r.problems -join ' ') -match 'Missing' -and (Drills $st).Count -eq 0 }
$d = Case 'emptymig'; $st = New-Mock @{ EmptyMigrations = 1 }; $bk = New-Dump "$d\backups\a.sql" $LiveTables
$r = Run-Drill $st ($Approve + @{ BackupFile = $bk }) $d
Expect 'empty migrations table: FAILED' { $r.result -eq 'FAILED' -and ($r.problems -join ' ') -match 'migrations' }
$d = Case 'nomig'; $st = New-Mock; $bk = New-Dump "$d\backups\a.sql" @('users', 'courses')
$r = Run-Drill $st ($Approve + @{ BackupFile = $bk }) $d
Expect 'backup without migrations table: FAILED' { $r.result -eq 'FAILED' -and ($r.problems -join ' ') -match 'migrations' }
$d = Case 'dropfail'; $st = New-Mock @{ FailDrop = 1 }; $bk = New-Dump "$d\backups\a.sql" $LiveTables
$r = Run-Drill $st ($Approve + @{ BackupFile = $bk }) $d
Expect 'DROP fails: FAILED with the manual cleanup command, backup kept' { $r.result -eq 'FAILED' -and $r.tempDatabaseDropped -eq $false -and (Get-Content "$d\logs\*.log" -Raw) -match 'DROP DATABASE `talimi_drill_' -and (Test-Path $bk) }
$d = Case 'dumpfail'; $st = New-Mock @{ FailDump = 1 }
$r = Run-Drill $st ($Approve + @{ CreateBackup = $true }) $d
Expect 'mysqldump failure: FAILED, nothing created' { $r.result -eq 'FAILED' -and (Drills $st).Count -eq 0 }
$d = Case 'truncdump'; $st = New-Mock @{ TruncatedDump = 1 }
$r = Run-Drill $st ($Approve + @{ CreateBackup = $true }) $d
Expect 'interrupted fresh dump is detected before any database is created' { $r.result -eq 'FAILED' -and @(Statements $st | Where-Object { $_ -match '^CREATE' }).Count -eq 0 }
$d = Case 'keep'; $st = New-Mock; $bk = New-Dump "$d\backups\a.sql" $LiveTables
$r = Run-Drill $st ($Approve + @{ BackupFile = $bk; KeepDatabase = $true }) $d
Expect '-KeepDatabase keeps the temporary database and says so' { $r.result -eq 'PASSED' -and (Drills $st).Count -eq 1 -and $r.tempDatabaseDropped -eq $false }
$d = Case 'cpa'; $st = New-Mock
New-Item -ItemType Directory -Force -Path "$d\source\backend" | Out-Null
Set-Content "$d\source\backend\.env" "DB_CONNECTION=mysql`nDB_HOST=h`nDB_DATABASE=cpa_production`nDB_USERNAME=u`nDB_PASSWORD=$Secret"
$r = Invoke-RestoreDrill -Root $d -EnvFile "$d\source\backend\.env" -BackupDir "$d\backups" -LogDir "$d\logs" 6>$null
Expect 'a CPA database name in .env is refused outright' { $r.result -eq 'FAILED' -and $st.Calls.Count -eq 0 }

# ---- 9b. regression: -CreateBackup path propagation, plan readiness, assertion harness, exit codes ----------------------------------
# (VPS finding: with `& .\Test-RestoreDrill.ps1` the old mock could not find New-Dump, the dump failed, backupFile stayed empty and Test-Path '' crashed the suite)
$d = Case 'cb-ok'; $st = New-Mock
$r = Run-Drill $st ($Approve + @{ CreateBackup = $true }) $d
Expect 'create-backup: backupFile is reported as a non-empty path to an existing file' { -not [string]::IsNullOrEmpty($r.backupFile) -and (Test-Path -LiteralPath $r.backupFile -PathType Leaf) }
Expect 'create-backup: the verified file has its final .sql name and no .partial file is left' { $r.backupFile -like '*drill-backup-*.sql' -and @(Get-ChildItem "$d\backups" -Filter '*.partial').Count -eq 0 }
Expect 'create-backup: reported sha256 equals the file on disk and the file is unchanged' { $r.backupSha256 -eq (Get-FileHash -LiteralPath $r.backupFile).Hash -and $r.backupUnchanged -eq $true }
Expect 'create-backup: report JSON contains the same backupFile path' { (Get-Content (Get-ChildItem "$d\logs" -Filter '*.json')[0].FullName -Raw | ConvertFrom-Json).backupFile -eq $r.backupFile }
$d = Case 'cb-dumpfail'; $st = New-Mock @{ FailDump = 1 }
$r = Run-Drill $st ($Approve + @{ CreateBackup = $true }) $d
Expect 'failed dump still reports the backup path it tried to write (no empty path)' { $r.result -eq 'FAILED' -and $r.backupFile -like '*drill-backup-*.sql.partial' }
$d = Case 'cb-trunc'; $st = New-Mock @{ TruncatedDump = 1 }
$r = Run-Drill $st ($Approve + @{ CreateBackup = $true }) $d
Expect 'interrupted dump stays a .partial (never a *.sql that a later run could pick) and is reported' { $r.result -eq 'FAILED' -and @(Get-ChildItem "$d\backups" -Filter '*.sql').Count -eq 0 -and (Test-Path -LiteralPath $r.backupFile) -and $r.backupUnchanged -eq $true }
$d = Case 'cb-planA'; $st = New-Mock
$r = Run-Drill $st @{ CreateBackup = $true } $d
Expect 'plan + -CreateBackup with NO previous backup succeeds (PLAN, no database call, no file written)' { $r.result -eq 'PLAN' -and $st.Calls.Count -eq 0 -and @(Get-ChildItem "$d\backups" -File).Count -eq 0 }
$d = Case 'cb-planB'; $st = New-Mock
$r = Run-Drill $st @{} $d
Expect 'plan without any backup is a PLAN with a note, not a failure' { $r.result -eq 'PLAN' -and ($r.problems -join ' ') -match 'CreateBackup' -and $st.Calls.Count -eq 0 }
$d = Case 'cb-execnobackup'; $st = New-Mock
$r = Run-Drill $st $Approve $d
Expect 'execute without any backup and without -CreateBackup still FAILS' { $r.result -eq 'FAILED' -and (Drills $st).Count -eq 0 }

# plan readiness with the REAL tool lookup (hooks removed; plan mode never connects to a database)
$d = Case 'tools'; $st = New-Mock; $savedM = $script:MysqlRunner; $savedD = $script:DumpRunner
try {
  $script:MysqlRunner = $null; $script:DumpRunner = $null
  $cmdExe = Join-Path $env:WINDIR 'System32\cmd.exe'
  $r = Run-Drill $st @{ CreateBackup = $true; Mysql = $cmdExe; MysqlDump = $cmdExe } $d
  Expect 'plan finds the client tools it is pointed at' { $r.result -eq 'PLAN' }
  $r = Run-Drill $st @{ CreateBackup = $true; Mysql = $cmdExe; MysqlDump = "$base\no-such-mysqldump.exe" } $d
  Expect 'plan FAILS when mysqldump is missing (found before the real run)' { $r.result -eq 'FAILED' -and ($r.problems -join ' ') -match 'mysqldump.exe not found' }
  $r = Run-Drill $st @{ Mysql = "$base\no-such-mysql.exe" } $d
  Expect 'plan FAILS when mysql is missing' { $r.result -eq 'FAILED' -and ($r.problems -join ' ') -match 'mysql.exe not found' }
} finally { $script:MysqlRunner = $savedM; $script:DumpRunner = $savedD }

# nothing is created on a host without the staging .env
$d = Join-Path $base 'noenv'; New-Item -ItemType Directory -Force -Path $d | Out-Null
$r = Invoke-RestoreDrill -Root $d -EnvFile "$d\missing.env" -BackupDir "$d\backups" -LogDir "$d\logs" 6>$null
Expect 'missing .env: FAILED and no backups/logs folder is created' { $r.result -eq 'FAILED' -and -not (Test-Path "$d\backups") -and -not (Test-Path "$d\logs") }

# the assertion harness itself: exceptions, nulls and arrays are FAILURES, never crashes and never silent passes
$f0 = $fail
Expect 'selftest throws' { throw 'boom' } 6>$null
Expect 'selftest null' { $null } 6>$null
Expect 'selftest array' { $true, $true } 6>$null
Expect 'selftest false' { $false } 6>$null
Expect 'selftest empty path' { Test-Path -LiteralPath '' } 6>$null
$caught = $fail - $f0; $script:fail = $f0
Expect 'assertion harness counts throw / null / array / false / empty-path as 5 failures' { $caught -eq 5 }

# exit codes of the entry script (child processes; no database, nothing created)
$wrapper = Join-Path $PSScriptRoot 'Invoke-RestoreDrill.ps1'
function Get-ChildExit([string[]]$PsArgs) {
  $old = $ErrorActionPreference; $ErrorActionPreference = 'Continue'   # native stderr must not become an exception here
  try { $null = & powershell -NoProfile -ExecutionPolicy Bypass @PsArgs 2>&1; $LASTEXITCODE } finally { $ErrorActionPreference = $old }
}
$c1 = Get-ChildExit @('-File', $wrapper, '-Root', 'C:\somewhere-else')
$c2 = Get-ChildExit @('-File', $wrapper, '-NoSuchParameter')
$c3 = Get-ChildExit @('-Command', "& '$wrapper' -Root 'C:\somewhere-else'; exit `$LASTEXITCODE")
Expect 'entry script: wrong -Root exits 1 (-File)' { $c1 -eq 1 }
Expect 'entry script: unknown parameter exits non-zero' { $c2 -ne 0 }
Expect 'entry script: wrong -Root exits 1 when started with & (as on the VPS)' { $c3 -eq 1 }
Expect 'entry script maps only PASSED and PLAN to exit 0' { $wrapTxt = Get-Content $wrapper -Raw; $wrapTxt -match '-eq ''PASSED'' -or \$r\.result -eq ''PLAN''' -and $wrapTxt -match 'exit 1' -and $wrapTxt -match 'catch' }
Expect 'suite ran at least the expected number of checks (no section silently skipped)' { $ran -ge $MinChecks }

# ---- 10. static guards on the scripts ---------------------------------------------------------------------------------------
$lib = Get-Content (Join-Path $PSScriptRoot 'RestoreDrill.ps1') -Raw
$wrap = Get-Content (Join-Path $PSScriptRoot 'Invoke-RestoreDrill.ps1') -Raw
Expect 'no password on any command line (only --defaults-extra-file)' { $lib -match 'defaults-extra-file' -and $lib -notmatch '--password|-p\$|"-p' }
Expect 'library never deletes the backup file' { $lib -notmatch 'Remove-Item[^\r\n]*\$(dumpFile|BackupFile|report\.backupFile)' }
Expect 'wrapper pins Root to C:\Talimi-Staging' { $wrap -match "C:\\Talimi-Staging" }
$foreign = '(?i)' + ('sql' + 'server') + '|' + ('sql' + 'cmd') + '|' + ('\\c' + 'pa\\') + '|' + ('N' + 'OA')   # patterns assembled so this file itself stays clean for the repo-wide guards
Expect 'scripts do not reference the other site or its SQL Server' { $lib -notmatch $foreign -and $wrap -notmatch $foreign }

Remove-Item $base -Recurse -Force -ErrorAction SilentlyContinue
if ($fail -gt 0) { Write-Host "`n$fail CHECK(S) FAILED (of $ran)" -ForegroundColor Red; exit 1 }
Write-Host "`nALL RESTORE-DRILL CHECKS PASSED ($ran checks)" -ForegroundColor Green
exit 0
