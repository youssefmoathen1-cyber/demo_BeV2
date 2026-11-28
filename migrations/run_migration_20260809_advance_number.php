<?php
/**
 * ترحيل: إضافة عمود advance_number إلى جدول receivables
 * - آمن للإعادة (idempotent)
 * - متوافق مع InfinityFree (بدون DELIMITER/إجراءات مخزّنة)
 * - يعمل من المتصفح أو CLI
 *
 * التشغيل من السيرفر: php migrations/run_migration_20260809_advance_number.php
 * أو من المتصفح:      https://mmc.free.je/y/migrations/run_migration_20260809_advance_number.php
 *
 * الغرض:
 *   اعتماد آلية «الرقمين» للدفعات تحت الحساب:
 *     receipt_number = RCP-... (إيصال القبض — تسلسل المقبوضات)
 *     advance_number = ADV-... (هوية الدفعة/الرصيد تحت الحساب)
 */

// منع أي مخرجات عرضية قبل إنشاء الاتصال
if (ob_get_level()) ob_end_clean();

// قراءة إعدادات قاعدة البيانات من .env إن وُجد، وإلا من الثوابت الافتراضية
$envFile = __DIR__ . '/../.env';
$db = [
    'host' => 'localhost',
    'name' => 'if0_42108510_mmc',
    'user' => 'root',
    'pass' => '',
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

// السماح بتجاوز عبر متغيرات البيئة
foreach (['DB_HOST' => 'host', 'DB_NAME' => 'name', 'DB_USER' => 'user', 'DB_PASS' => 'pass', 'DB_CHARSET' => 'charset'] as $env => $key) {
    if (getenv($env) !== false && getenv($env) !== '') {
        $db[$key] = getenv($env);
    }
}

if (PHP_SAPI !== 'cli') {
    header('Content-Type: text/plain; charset=utf-8');
}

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

echo "قاعدة البيانات: {$db['name']} @ {$db['host']}\n";
echo "--------------------------------------------------\n";

// (1) إضافة العمود إن لم يوجد
try {
    $cols = $pdo->query("SHOW COLUMNS FROM `receivables`")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('advance_number', $cols, true)) {
        $pdo->exec("ALTER TABLE `receivables` ADD COLUMN `advance_number` VARCHAR(50) NULL COMMENT 'هوية الدفعة تحت الحساب (ADV-...)' AFTER `reference_number`");
        echo "تم: إضافة عمود receivables.advance_number\n";
    } else {
        echo "موجود مسبقًا: receivables.advance_number (يتجاهل)\n";
    }
} catch (Exception $e) {
    echo "فشل إضافة العمود: " . $e->getMessage() . "\n";
}

// (2) backfill: السجلات التاريخية (transaction_type=ADVANCE) تأخذ رقمها القديم كهوية
try {
    $rows = $pdo->exec("
        UPDATE `receivables`
        SET advance_number = receipt_number
        WHERE transaction_type = 'ADVANCE'
          AND advance_number IS NULL
          AND receipt_number LIKE 'ADV-%'
    ");
    echo "تم backfill: عدد الصفوف المحدّثة = " . (int)$rows . "\n";
} catch (Exception $e) {
    echo "فشل backfill: " . $e->getMessage() . "\n";
}

// (3) تقرير تحقق
try {
    $row = $pdo->query("
        SELECT
            COUNT(*) AS total_advance,
            SUM(advance_number IS NULL) AS no_adv_number
        FROM `receivables`
        WHERE transaction_type = 'ADVANCE'
    ")->fetch();
    echo "--------------------------------------------------\n";
    echo "سندات ADVANCE: {$row['total_advance']} | بلا رقم دفعة: {$row['no_adv_number']}\n";
    echo "اكتمل الترحيل بنجاح.\n";
} catch (Exception $e) {
    echo "فشل تقرير التحقق: " . $e->getMessage() . "\n";
}
