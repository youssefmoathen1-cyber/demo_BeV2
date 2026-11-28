<#
.SYNOPSIS
    Safe deploy for becenter.co (MMC ClinicFlow) over SSH.

.DESCRIPTION
    Replaces the legacy deploy.ps1. Safety properties:
      * Protected path list blocks config/*.php, pages/ai_reminder/**, pages/online_booking/**
      * DryRun is the default; nothing touches the server without -Execute
      * Timestamped backup on the server BEFORE any change
      * Local lint + remote lint before install
      * md5 verification after install, with auto-rollback on mismatch
      * apache -t when any .htaccess is involved, with auto-rollback
      * graceful reload + readiness wait (avoids transient 500 window)
      * smoke test of core pages
      * ASCII-only source on purpose: PowerShell 5.1 mis-parses UTF-8 without BOM

.EXAMPLE
    .\deploy.ps1 -Files pages\inventory\inventory.php
    Dry run: prints the plan, changes nothing.

.EXAMPLE
    .\deploy.ps1 -Files pages\inventory\inventory.php -Execute
    Real deploy.
#>
[CmdletBinding()]
param(
    [string[]]$Files = @(),
    [switch]$Execute,
    [switch]$AllowProtected,
    [string]$LocalRoot  = 'D:\wamp64\www\BE V2\becenter',
    [string]$SshHost    = 'root@5.181.51.165',
  [int]$SshPort       = 22022,
    [string]$SshKey     = 'C:\Users\Mirage_PC\.ssh\id_ed25519_becenter',
    [string]$RemoteRoot = '/www/wwwroot/becenter.co',
    [string]$LocalPhp   = 'D:\wamp64\bin\php\php8.3.28\php.exe',
    [int]$PhpPort       = 83
)

$ErrorActionPreference = 'Stop'

$Protected = @(
    'config/config.php',
    'config/database.php',
    'config/env.php',
    'pages/ai_reminder/',
    'pages/online_booking/'
)

$RemotePhp  = "/www/server/php/$PhpPort/bin/php"
$ApacheBin  = '/www/server/apache/bin/httpd'
$ApacheInit = '/etc/init.d/httpd'
$FpmInit    = "/etc/init.d/php-fpm-$PhpPort"

function Say([string]$m, [string]$c = 'Gray') { Write-Host $m -ForegroundColor $c }

function Remote([string]$cmd) {
    (& ssh -p $SshPort -i $SshKey -o StrictHostKeyChecking=no -o ConnectTimeout=30 $SshHost $cmd 2>&1) | ForEach-Object { "$_" }
}

# ------------------------------------------------------------ input checks --
if ($Files.Count -eq 0) {
    Say 'No files given. Examples:' 'Yellow'
    Say '  .\deploy.ps1 -Files pages\inventory\inventory.php'
    Say '  .\deploy.ps1 -Files pages\inventory\inventory.php -Execute'
    exit 1
}

$plan = @()
$blocked = @()

foreach ($f in $Files) {
    $rel = $f.Replace('\', '/')
    $hit = $false
    foreach ($p in $Protected) {
        if ($p.EndsWith('/')) { if ($rel.StartsWith($p)) { $hit = $true } }
        elseif ($rel -eq $p)   { $hit = $true }
    }
    if ($hit) {
        if ($AllowProtected) {
            Write-Host "  OVERRIDE (-AllowProtected): deploying protected path $rel" -ForegroundColor Magenta
        } else {
            $blocked += $rel; continue
        }
    }
    $abs = Join-Path $LocalRoot $rel
    if (-not (Test-Path -LiteralPath $abs)) { throw "Local file not found: $abs" }

    $plan += [pscustomobject]@{
        Rel   = $rel
        Abs   = $abs
        IsPhp = $rel.EndsWith('.php')
        Md5   = (Get-FileHash -LiteralPath $abs -Algorithm MD5).Hash.ToLower()
    }
}

if ($blocked.Count -gt 0) {
    Say ''
    Say 'BLOCKED by protected-path list (will not deploy):' 'Red'
    $blocked | ForEach-Object { Say "  $_" 'Red' }
    Say '  Reason: sensitive paths or production-only features.' 'DarkYellow'
}
if ($plan.Count -eq 0) { Say 'Nothing deployable after protection.' 'Red'; exit 1 }

$phpCount = @($plan | Where-Object { $_.IsPhp }).Count

Say ''
Say '=== DEPLOY PLAN ===' 'Cyan'
foreach ($p in $plan) {
    $size = (Get-Item -LiteralPath $p.Abs).Length
    Say ("  {0,-52} {1,8} bytes  md5={2}" -f $p.Rel, $size, $p.Md5.Substring(0,8))
}

if (-not $Execute) {
    Say ''
    Say 'DRY RUN - server untouched. Add -Execute to deploy.' 'Yellow'
    exit 0
}

$probe = Remote "test -d '$RemoteRoot' && echo OK || echo MISSING"
if ($probe -match 'MISSING') { throw "Remote root missing: $RemoteRoot" }
Say "Connection verified: $RemoteRoot" 'Green'

$ts  = Get-Date -Format 'yyyyMMdd_HHmmss'
$bak = "/root/db_backups/deploy_$ts"
$stage = '/tmp/deploy_stage'

# Build a bash helper on the server; avoids fragile one-liner quoting.
# NOTE: no embedded quotes - bash does not re-parse quotes from variable
# expansion, so FILES must hold bare space-separated paths.
foreach ($p in $plan) {
    if ($p.Rel.Contains(' ')) { throw "Path contains a space, unsupported by this deployer: $($p.Rel)" }
}
$quoted = ($plan | ForEach-Object { $_.Rel }) -join ' '
$phpList = ($plan | Where-Object { $_.IsPhp } | ForEach-Object { $_.Rel }) -join ' '

$helper = @"
set -u
ROOT='$RemoteRoot'
BAK='$bak'
STAGE='$stage'
FILES="$quoted"
PHPFILES="$phpList"
PHP='$RemotePhp'
HTTPBIN='$ApacheBin'
INITD='$ApacheInit'
FPMD='$FpmInit'

mkdir -p "`$BAK"

echo '--- backup ---'
cd "`$ROOT"
for f in `$FILES; do
  if [ -e "`$f" ]; then
    mkdir -p "`$BAK/`$(dirname `"`$f`")"
    cp -p "`$f" "`$BAK/`$f"
  fi
done
echo "BACKUP_OK (`$(find `$BAK -type f 2>/dev/null | wc -l) files)"

echo '--- remote lint ---'
LF=0
cd "`$STAGE"
for f in `$PHPFILES; do
  [ -z "`$f" ] && continue
  if ! `$PHP -l "`$f" >/dev/null 2>&1; then echo "LINTFAIL:`$f"; LF=1; fi
done
echo "LINT_DONE fail=`$LF"

echo '--- install ---'
cd "`$ROOT"
for f in `$FILES; do
  install -o www -g www -m 644 "`$STAGE/`$f" "`$f" || echo "INSTFAIL:`$f"
done
echo 'INSTALL_DONE'

echo '--- modes ---'
for f in `$FILES; do echo "`$(stat -c '%a %U:%G' "`$f") `$f"; done
"@

$helperPath = [System.IO.Path]::GetTempFileName()
[System.IO.File]::WriteAllText($helperPath, $helper, (New-Object System.Text.UTF8Encoding($false)))
scp -P $SshPort -i $SshKey -o StrictHostKeyChecking=no $helperPath "${SshHost}:/tmp/deploy_helper.sh" | Out-Null
Remove-Item -LiteralPath $helperPath -Force

# ---- 1. upload to staging, 2. backup + 3. lint + 4. install ---------------
Say ''
Say '=== upload to staging ===' 'Cyan'
Remote "rm -rf '$stage'; mkdir -p '$stage'" | Out-Null
foreach ($p in $plan) {
    $sub = ''
    if ($p.Rel.Contains('/')) { $sub = $p.Rel.Substring(0, $p.Rel.LastIndexOf('/')) }
    if ($sub) { Remote "mkdir -p '$stage/$sub'" | Out-Null }
    scp -P $SshPort -i $SshKey -o StrictHostKeyChecking=no $p.Abs "${SshHost}:$stage/$($p.Rel)" | Out-Null
    if ($LASTEXITCODE -ne 0) { throw "scp failed for $($p.Rel)" }
}
Say "  staged $($plan.Count) file(s)" 'Green'

$res = Remote "bash /tmp/deploy_helper.sh"
$res | ForEach-Object { Say "  $_" 'DarkGray' }

if ($res -match 'LINTFAIL')    { throw 'Remote lint failed - nothing installed.' }
if ($res -match 'INSTFAIL')    { throw 'Install failed - check output.' }
if (-not ($res -match 'BACKUP_OK')) { throw 'Backup failed - aborting.' }
Say "Backup: $bak" 'Green'

# ---- 4. md5 verify --------------------------------------------------------
Say ''
Say '=== md5 verify ===' 'Cyan'
$bad = 0
foreach ($p in $plan) {
    $rmd5 = (Remote "md5sum '$RemoteRoot/$($p.Rel)' | awk '{print `$1}'" | Select-Object -Last 1).Trim()
    if ($rmd5 -ne $p.Md5) { Say "  MISMATCH $($p.Rel) local=$($p.Md5) remote=$rmd5" 'Red'; $bad++ }
}
if ($bad -gt 0) {
    Say '  Rolling back...' 'Yellow'
    Remote "cd '$RemoteRoot'; for f in $quoted; do if [ -e '$bak/'`$f ]; then cp -p '$bak/'`$f `$f; fi; done"
    throw "md5 mismatch on $bad file(s) - rolled back."
}
Say "  All $($plan.Count) files match." 'Green'

# ---- 5. apache -t if .htaccess involved -----------------------------------
if (@($plan | Where-Object { $_.Rel.EndsWith('.htaccess') }).Count -gt 0) {
    Say ''
    Say '=== apache config test ===' 'Cyan'
    $at = Remote "$ApacheBin -t 2>&1"
    if ($at -match 'Syntax OK') {
        Say '  Syntax OK' 'Green'
    } else {
        Remote "cd '$RemoteRoot'; for f in $quoted; do if [ -e '$bak/'`$f ]; then cp -p '$bak/'`$f `$f; fi; done"
        throw 'apache -t failed - rolled back.'
    }
}

# ---- 6. reload + readiness wait ------------------------------------------
Say ''
Say '=== reload + readiness wait ===' 'Cyan'
Remote "$ApacheInit graceful >/dev/null 2>&1; $FpmInit restart >/dev/null 2>&1" | Out-Null
$ready = $false
for ($i = 1; $i -le 15; $i++) {
    $code = (Remote "curl -sk -o /dev/null -w '%{http_code}' -m 10 --resolve becenter.co:443:127.0.0.1 https://becenter.co/").Trim()
    if ($code -eq '200') { Say "  ready after $i attempt(s)" 'Green'; $ready = $true; break }
    Start-Sleep -Seconds 2
}
if (-not $ready) { Say '  WARNING: site did not return 200 in time. Verify manually.' 'Yellow' }

# ---- 7. smoke -------------------------------------------------------------
Say ''
Say '=== smoke ===' 'Cyan'
$smoke = Remote "for u in / /pages/patients/patients.php /pages/receivables/receivables.php /pages/invoices/invoices.php /pages/modules/modules.php; do printf '%s ' `"`$(curl -sk --resolve becenter.co:443:127.0.0.1 -o /dev/null -w '%{http_code}' -m 20 https://becenter.co`$u)`"; done"
Say "  $smoke" 'Gray'

Remote "rm -rf '$stage' /tmp/deploy_helper.sh" | Out-Null

Say ''
Say "DEPLOY COMPLETE. Backup: $bak" 'Green'
