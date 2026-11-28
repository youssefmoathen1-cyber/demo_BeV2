<?php
/**
 * تطبيق ترحيل تصحيح عمود batch_id على جدول receivables
 * - آمن للإعادة (idempotent)
 * - يتصل مباشرة بقاعدة البيانات (بدون session_start/redirect)
 *
 * التشغيل من السيرفر: php migrations/run_receivables_batch_id.php
 * أو من المتصفح:  https://mmc.free.je/y/migrations/run_receivables_batch_id.php
 */

if (ob_get_level()) ob_end_clean();

$envFile = __DIR__ . '/../.env';
$db = [
    'host'    => 'localhost',
    'name'    => 'if0_42108510_mmc',
    'user'    => 'root',
    'pass'    => '',
    'charset' => 'utf8mb4',
];

if (is_file($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || strpos($line, '#') === 0) continue;
        if (preg_match('/^DB_(HOST|NAME|USER|PASS|CHARSET)\s*=\s*(.*)$/i', $line, $m)) {
            $db[strtolower($m[1])] = trim($m[2], "\"' ");
        }
    }
}

foreach (['DB_HOST' => 'host', 'DB_NAME' => 'name', 'DB_USER' => 'user', 'DB_PASS' => 'pass', 'DB_CHARSET' => 'charset'] as $env => $key) {
    if (getenv($env) !== false && getenv($env) !== '') {
        $db[$key] = getenv($env);
    }
}

header('Content-Type: text/plain; charset=utf-8');

try {
    $pdo = new PDO(
        "mysql:host={$db['host']};dbname={$db['name']};charset={$db['charset']}",
        $db['user'],
        $db['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $pdo->exec("SET NAMES {$db['charset']} COLLATE {$db['charset']}_unicode_ci");
} catch (PDOException $e) {
    http_response_code(503);
    die("ERROR: تعذّر الاتصال بقاعدة البيانات: " . $e->getMessage() . "\n");
}

$log = function (string $msg) { echo "• $msg\n"; };

function columnExists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare("
        SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND COLUMN_NAME = ?
        LIMIT 1
    ");
    $stmt->execute([$table, $column]);
    return (bool) $stmt->fetchColumn();
}

function indexExists(PDO $pdo, string $table, string $index): bool
{
    $stmt = $pdo->prepare("
        SELECT 1 FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = ?
          AND INDEX_NAME = ?
        LIMIT 1
    ");
    $stmt->execute([$table, $index]);
    return (bool) $stmt->fetchColumn();
}

$log("قاعدة البيانات: {$db['name']} @ {$db['host']}");
$log("--------------------------------------------------");

// (1) ضبط نوع/إلزامية عمود batch_id
//     ملاحظة: يجب فحص IS_NULLABLE أيضًا، لأن فحص COLUMN_TYPE وحده يعتبر
//     varchar(100) NOT NULL "سليمًا" فلا يخفّف القيد، فيبقى الخطأ
//     1364 "Field 'batch_id' doesn't have a default value" عند أي INSERT
//     لا يمرّر batch_id (وهي معظم المسارات).
$colInfo = $pdo->query("
    SELECT COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'receivables' AND COLUMN_NAME = 'batch_id'
")->fetch();

$colType = $colInfo['COLUMN_TYPE'] ?? false;
$colNullable = strcasecmp((string)($colInfo['IS_NULLABLE'] ?? 'NO'), 'YES') === 0;

if ($colType === false) {
    try {
        $pdo->exec("
            ALTER TABLE `receivables`
                ADD COLUMN `batch_id` VARCHAR(100) NULL
                COMMENT 'معرّف الحركة الواحدة يربط سندات نفس عملية التوزيع'
                AFTER `receipt_number`
        ");
        $log("تم: إضافة عمود receivables.batch_id");
    } catch (Exception $e) {
        $log("فشل: إضافة عمود batch_id — " . $e->getMessage());
    }
} elseif (strcasecmp(trim($colType), 'varchar(100)') !== 0 || !$colNullable) {
    try {
        $pdo->exec("
            ALTER TABLE `receivables`
                MODIFY COLUMN `batch_id` VARCHAR(100) NULL
                COMMENT 'معرّف الحركة الواحدة يربط سندات نفس عملية التوزيع'
        ");
        $log("تم: تصحيح receivables.batch_id إلى VARCHAR(100) NULL (كان: $colType " . ($colNullable ? 'NULL' : 'NOT NULL') . ")");
    } catch (Exception $e) {
        $log("فشل: تصحيح عمود batch_id — " . $e->getMessage());
    }
} else {
    $log("موجود مسبقًا وبالنوع الصحيح: receivables.batch_id VARCHAR(100) NULL (يتجاهل)");
}

// (2) إضافة فهرس idx_batch_id
if (indexExists($pdo, 'receivables', 'idx_batch_id')) {
    $log("موجود مسبقًا: receivables.idx_batch_id (يتجاهل)");
} else {
    try {
        $pdo->exec("ALTER TABLE `receivables` ADD INDEX `idx_batch_id` (`batch_id`)");
        $log("تم: إضافة فهرس receivables.idx_batch_id");
    } catch (Exception $e) {
        $log("فشل: إضافة فهرس idx_batch_id — " . $e->getMessage());
    }
}

// (3) إعادة حساب batch_id لجميع الصفوف (حتمي، متوافق مع print.php)
//     نستخدم جدولًا مؤقتًا لتفادي قيد MySQL (لا يمكن تحديث الجدول الهدف داخل استعلام فرعي من نفسه)
$total = (int) $pdo->query("SELECT COUNT(*) FROM `receivables`")->fetchColumn();
$log("إجمالي الصفوف: $total — إعادة حساب batch_id لكل الصفوف");

try {
    $pdo->exec("UPDATE `receivables` SET `batch_id` = NULL WHERE `batch_id` = '' OR `batch_id` = '0'");
} catch (Exception $e) {
    $log("تحذير: تعذّر تطبيع batch_id — " . $e->getMessage());
}

try {
    $pdo->exec("DROP TEMPORARY TABLE IF EXISTS _batch_tmp");
    $pdo->exec("
        CREATE TEMPORARY TABLE _batch_tmp (id INT PRIMARY KEY, bid VARCHAR(100)) AS
        SELECT
            r2.id AS id,
            CONCAT(
                'B',
                DATE_FORMAT(g.mints, '%Y%m%d%H%i%s'),
                '-',
                LPAD(r2.patient_id, 6, '0'),
                '-',
                LPAD(COALESCE(r2.created_by, 0), 4, '0')
            ) AS bid
        FROM `receivables` r2
        JOIN (
            SELECT
                patient_id,
                COALESCE(created_by, 0) AS cby,
                DATE_FORMAT(created_at, '%Y%m%d%H%i') AS mn,
                MIN(created_at) AS mints
            FROM `receivables`
            GROUP BY patient_id, COALESCE(created_by, 0), DATE_FORMAT(created_at, '%Y%m%d%H%i')
        ) g
          ON g.patient_id <=> r2.patient_id
         AND g.cby        =  COALESCE(r2.created_by, 0)
         AND g.mn         =  DATE_FORMAT(r2.created_at, '%Y%m%d%H%i')
    ");
    $aff = $pdo->exec("UPDATE `receivables` r JOIN _batch_tmp t ON t.id = r.id SET r.batch_id = t.bid");
    $pdo->exec("DROP TEMPORARY TABLE IF EXISTS _batch_tmp");
    $log("تم: إعادة حساب batch_id لـ " . ($aff === false ? '0' : $aff) . " صفًا");
} catch (Exception $e) {
    $log("فشل: إعادة حساب batch_id — " . $e->getMessage());
}

$after = (int) $pdo->query("SELECT COUNT(*) FROM `receivables` WHERE `batch_id` IS NULL")->fetchColumn();
$log("صفوف بلا batch_id بعد التصحيح: $after");

$log("--------------------------------------------------");
$log("انتهى ترحيل batch_id.");
