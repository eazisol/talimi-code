<#
.SYNOPSIS
  READ-ONLY isolation audit. Changes nothing: only Get-Acl, Get-Local*, icacls without modify switches and
  `appcmd list` (read verbs). Never writes to any ACL, group, IIS setting, file or service.

  1. Talimi paths: which broad principals (Users, Authenticated Users, Everyone, IIS_IUSRS) can read/write them.
  2. Talimi-Staging app pool: identityType and processModel.manualGroupMembership, i.e. whether the worker token
     will automatically carry BUILTIN\IIS_IUSRS.
  3. Other-site paths (for example the CPA site folder and web.config): EFFECTIVE read/write for each Talimi identity
     (web worker = pool virtual account, deploy account, worker account), computed from the ACL and the token groups
     each identity would hold. Report only; this tool never modifies the other site.

.PARAMETER OtherSitePaths
  Files/folders of another site to report on (read-only), e.g. 'C:\inetpub\wwwroot\NOA','C:\inetpub\wwwroot\NOA\web.config'.
.PARAMETER OtherPools
  Names of other application pools whose identity settings should be LISTED (read-only), e.g. the CPA pool.

.NOTES
  Token-group model (Microsoft documentation, IIS 7.5+):
   * Pool identity = ApplicationPoolIdentity: worker token holds the virtual account IIS APPPOOL\<pool> plus Everyone,
     Users, Authenticated Users, Service, ...
   * processModel.manualGroupMembership = false (DEFAULT): IIS also adds BUILTIN\IIS_IUSRS to that token automatically.
     = true: IIS does NOT add it; the account then only has IIS_IUSRS rights if somebody added it to the group.
  Deny ACEs are subtracted without ordering (conservative simplification). The result is a model, not a logon test:
  confirm with the one-time proof in SECURITY-GATE.md section 6 before relying on it.
  Exit code: 0 = no Talimi identity can read/write the other paths, 1 = read exposure, 2 = write exposure.

.EXAMPLE
  .\Audit-Isolation.ps1 -OtherSitePaths 'C:\inetpub\wwwroot\NOA','C:\inetpub\wwwroot\NOA\web.config' -OtherPools '<cpa pool name>'
#>
[CmdletBinding()]
param(
  [string[]]$OtherSitePaths = @(),
  [string[]]$OtherPools = @(),
  [string]$Root = 'C:\Talimi-Staging',
  [string]$Admin = 'C:\Talimi-Admin',
  [string]$Pool = 'Talimi-Staging'
)
Set-StrictMode -Off
$sidUsers = 'S-1-5-32-545'; $sidAuth = 'S-1-5-11'; $sidEveryone = 'S-1-1-0'; $sidIisUsrs = 'S-1-5-32-568'
$broadSids = @($sidUsers, $sidAuth, $sidEveryone, $sidIisUsrs)
$nameOf = @{ $sidUsers = 'Users'; $sidAuth = 'Authenticated Users'; $sidEveryone = 'Everyone'; $sidIisUsrs = 'IIS_IUSRS' }

# FileSystemRights bit masks (long, so GenericXxx bits do not overflow)
$WRITE_MASK = [long](0x2 -bor 0x4 -bor 0x10 -bor 0x40 -bor 0x100 -bor 0x10000 -bor 0x40000 -bor 0x80000)
$READ_MASK  = [long](0x1 -bor 0x8 -bor 0x80)
function Rights-Bits($ace) {
  $r = [long][uint32]([int]$ace.FileSystemRights -band 0xFFFFFFFF)
  if ($r -band 0x10000000) { $r = $r -bor $WRITE_MASK -bor $READ_MASK }   # GENERIC_ALL
  if ($r -band 0x40000000) { $r = $r -bor $WRITE_MASK }                   # GENERIC_WRITE
  if ($r -band 0x80000000) { $r = $r -bor $READ_MASK }                    # GENERIC_READ
  $r
}
function Sid-Of([string]$account) {
  try { (New-Object Security.Principal.NTAccount($account)).Translate([Security.Principal.SecurityIdentifier]).Value } catch { $null }
}
function Describe-Rights([long]$bits) {
  $parts = @()
  if ($bits -band $READ_MASK)  { $parts += 'READ' }
  if ($bits -band $WRITE_MASK) { $parts += 'WRITE' }
  if ($parts.Count -eq 0) { 'none' } else { $parts -join '+' }
}
function Effective-Bits([string]$path, [string[]]$tokenSids) {
  $allow = [long]0; $deny = [long]0
  foreach ($ace in (Get-Acl -LiteralPath $path).Access) {
    $s = $null; try { $s = $ace.IdentityReference.Translate([Security.Principal.SecurityIdentifier]).Value } catch { }
    if (-not $s -or $tokenSids -notcontains $s) { continue }
    $b = Rights-Bits $ace
    if ($ace.AccessControlType -eq 'Allow') { $allow = $allow -bor $b } else { $deny = $deny -bor $b }
  }
  $allow -band (-bnot $deny)
}

# ---------- identities and the token groups each would hold ----------
$manual = $null; $idType = $null
$appcmd = Join-Path $env:windir 'system32\inetsrv\appcmd.exe'
function Pool-Setting([string]$name, [string]$attr) {
  if (-not (Test-Path $appcmd)) { return $null }
  $v = (& $appcmd list apppool "$name" "/text:$attr" 2>$null | Out-String).Trim()
  if ($v) { $v } else { $null }
}
$idType = Pool-Setting $Pool 'processModel.identityType'
$manual = Pool-Setting $Pool 'processModel.manualGroupMembership'
$poolSid = Sid-Of "IIS APPPOOL\$Pool"
$common = @($sidEveryone, $sidUsers, $sidAuth, 'S-1-5-6', 'S-1-5-15')   # Service / This Organization (virtual-account tokens)
$identities = @()
$webSids = @($common)
if ($poolSid) { $webSids += $poolSid }
$iisAutoAdded = ($idType -eq 'ApplicationPoolIdentity' -and $manual -ne 'true')
if ($iisAutoAdded -or ($null -eq $idType)) { $webSids += $sidIisUsrs }        # unknown config: assume the IIS default (worst case)
$identities += [pscustomobject]@{ Name = "Talimi web worker (IIS APPPOOL\$Pool)"; Sids = $webSids }
foreach ($u in 'svc-talimi-deploy', 'svc-talimi-worker') {
  $sid = Sid-Of $u
  if (-not $sid) { continue }
  $sids = @($sidEveryone, $sidUsers, $sidAuth, 'S-1-5-4', 'S-1-2-0', $sid)  # Network/Interactive/Batch kept minimal
  foreach ($g in (Get-LocalGroup -ErrorAction SilentlyContinue)) {
    if (Get-LocalGroupMember $g -ErrorAction SilentlyContinue | Where-Object { $_.SID.Value -eq $sid }) { $sids += $g.SID.Value }
  }
  $identities += [pscustomobject]@{ Name = $u; Sids = ($sids | Select-Object -Unique) }
}

Write-Host '== IIS_IUSRS and application pool identity ==' -ForegroundColor Cyan
$members = @(Get-LocalGroupMember -SID $sidIisUsrs -ErrorAction SilentlyContinue | ForEach-Object { $_.Name })
Write-Host ("IIS_IUSRS explicit members: {0}" -f $(if ($members.Count) { $members -join ', ' } else { '(none)' }))
if (-not (Test-Path $appcmd)) { Write-Host 'appcmd.exe not found: IIS pool settings not readable here (run on the VPS).' -ForegroundColor Yellow }
else {
  Write-Host ("Pool '{0}': identityType={1}  manualGroupMembership={2}" -f $Pool, $(if ($idType) { $idType } else { '?' }), $(if ($manual) { $manual } else { '?' }))
  if ($iisAutoAdded) { Write-Host "  -> IIS adds BUILTIN\IIS_IUSRS to this pool's worker token automatically (default). Anything granted to IIS_IUSRS is granted to Talimi PHP." -ForegroundColor Yellow }
  elseif ($manual -eq 'true') { Write-Host '  -> manualGroupMembership=true: IIS_IUSRS is NOT added to the token; Talimi PHP gets IIS_IUSRS rights only if the pool account was added to the group.' -ForegroundColor Green }
  foreach ($op in $OtherPools) {
    Write-Host ("Pool '{0}' (listed read-only): identityType={1}  manualGroupMembership={2}  userName={3}" -f $op,
      (Pool-Setting $op 'processModel.identityType'), (Pool-Setting $op 'processModel.manualGroupMembership'), (Pool-Setting $op 'processModel.userName'))
  }
}

# ---------- Talimi paths ----------
Write-Host "`n== Talimi paths (broad principals must NOT appear) ==" -ForegroundColor Cyan
function Audit-Talimi([string]$p) {
  if (-not (Test-Path $p)) { Write-Host ("TALIMI   MISSING   {0}" -f $p); return }
  $hits = @()
  foreach ($ace in (Get-Acl -LiteralPath $p).Access) {
    $s = $null; try { $s = $ace.IdentityReference.Translate([Security.Principal.SecurityIdentifier]).Value } catch { }
    if ($s -and $broadSids -contains $s -and $ace.AccessControlType -eq 'Allow') { $hits += ("{0}: {1}" -f $nameOf[$s], (Describe-Rights (Rights-Bits $ace))) }
  }
  $state = if ($hits.Count -eq 0) { 'OK       ' } elseif ($hits -match 'WRITE') { 'WRITE!   ' } else { 'READ-ONLY' }
  Write-Host ("TALIMI   {0} {1}" -f $state, $p)
  $hits | ForEach-Object { Write-Host ("            " + $_) }
}
foreach ($p in $Root, "$Root\source\backend\.env", "$Root\source\backend\public\web.config", "$Root\source\backend\storage", "$Root\tools", "$Root\php83", "$Root\git", "$Root\backups", $Admin, "$Admin\secrets") { Audit-Talimi $p }

# ---------- other site: effective access per Talimi identity ----------
$exit = 0
if ($OtherSitePaths.Count) {
  Write-Host "`n== Other site: effective access of each Talimi identity (READ-ONLY model; nothing is modified) ==" -ForegroundColor Cyan
  foreach ($p in $OtherSitePaths) {
    if (-not (Test-Path $p)) { Write-Host ("OTHER    MISSING   {0}" -f $p); continue }
    Write-Host ("OTHER    {0}" -f $p)
    foreach ($i in $identities) {
      $bits = Effective-Bits $p $i.Sids
      $d = Describe-Rights $bits
      $via = @()
      foreach ($ace in (Get-Acl -LiteralPath $p).Access) {
        $s = $null; try { $s = $ace.IdentityReference.Translate([Security.Principal.SecurityIdentifier]).Value } catch { }
        if ($s -and $i.Sids -contains $s -and $ace.AccessControlType -eq 'Allow' -and (Rights-Bits $ace) -band ($READ_MASK -bor $WRITE_MASK)) {
          $label = if ($nameOf.ContainsKey($s)) { $nameOf[$s] } else { [string]$ace.IdentityReference }
          $via += ("{0}({1})" -f $label, (Describe-Rights (Rights-Bits $ace)))
        }
      }
      $color = if ($d -like '*WRITE*') { 'Red' } elseif ($d -like '*READ*') { 'Yellow' } else { 'Green' }
      Write-Host ("           {0,-46} {1,-11} via {2}" -f $i.Name, $d, $(if ($via.Count) { ($via | Select-Object -Unique) -join ', ' } else { '-' })) -ForegroundColor $color
      if ($d -like '*WRITE*') { $exit = 2 } elseif ($d -like '*READ*' -and $exit -lt 1) { $exit = 1 }
    }
  }
  Write-Host "`nAny READ/WRITE line means code running as that Talimi identity (PHP in the app pool, artisan, queue worker, a malicious dependency) can read/modify that item." -ForegroundColor Yellow
  Write-Host 'Talimi tooling must not and does not change the other site. The fix belongs to its owner (see docs/release/SECURITY-GATE.md section 6), or Talimi moves to another VM.' -ForegroundColor Yellow
}

Write-Host "`n== Accounts ==" -ForegroundColor Cyan
foreach ($u in 'svc-talimi-deploy', 'svc-talimi-worker') {
  $m = Get-LocalGroup | Where-Object { (Get-LocalGroupMember $_ -ErrorAction SilentlyContinue | Where-Object Name -like "*\$u") } | Select-Object -ExpandProperty Name
  Write-Host ("{0}: groups = {1}  (must NOT include Administrators or IIS_IUSRS)" -f $u, ($m -join ', '))
}
Write-Host "`n== Recycle task ACL ==" -ForegroundColor Cyan
try { $svc = New-Object -ComObject Schedule.Service; $svc.Connect(); $svc.GetFolder('\Talimi').GetTask('Recycle-Staging-Pool').GetSecurityDescriptor(4) } catch { 'task not found' }
exit $exit
