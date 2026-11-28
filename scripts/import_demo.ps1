param(
    [string]$DbName = 'becenter_demo',
    [string]$DbUser = 'root',
    [string]$DbPass = '',
    [string]$MySql  = 'mysql'
)

$root = Split-Path -Parent $PSScriptRoot
$schema = Join-Path $root 'Database\01_schema.sql'
$seed   = Join-Path $root 'Database\02_seed_demo.sql'

foreach ($f in @($schema, $seed)) {
    if (-not (Test-Path $f)) { throw "ملف غير موجود: $f" }
}

$auth = @('-u', $DbUser)
if ($DbPass -ne '') { $auth += "--password=$DbPass" }

Write-Host "== إنشاء قاعدة البيانات: $DbName =="
& $MySql @auth --default-character-set=utf8mb4 -e "CREATE DATABASE IF NOT EXISTS ``$DbName`` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;"
if ($LASTEXITCODE -ne 0) { throw 'فشل إنشاء قاعدة البيانات' }

# SOURCE يقرأ الملف داخل mysql مباشرة، فيحافظ على ترميز UTF-8 للنصوص العربية
$schemaSrc = ($schema -replace '\\', '/') -replace "'", "''"
$seedSrc   = ($seed -replace '\\', '/') -replace "'", "''"

Write-Host "== استيراد البنية =="
& $MySql @auth --default-character-set=utf8mb4 $DbName -e "SOURCE $schemaSrc;"
if ($LASTEXITCODE -ne 0) { throw 'فشل استيراد البنية' }

Write-Host "== استيراد البيانات التجريبية =="
& $MySql @auth --default-character-set=utf8mb4 $DbName -e "SOURCE $seedSrc;"
if ($LASTEXITCODE -ne 0) { throw 'فشل استيراد البيانات' }

Write-Host "تم. تحقق من البيانات:"
& $MySql @auth --default-character-set=utf8mb4 $DbName -e "SELECT (SELECT COUNT(*) FROM patients) AS patients, (SELECT COUNT(*) FROM visit_procedures) AS procedures, (SELECT COUNT(*) FROM receivables) AS receipts, (SELECT COUNT(*) FROM disbursements) AS vouchers;"
