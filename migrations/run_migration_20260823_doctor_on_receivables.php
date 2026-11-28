<?php
/**
 * ترحيل: إضافة عمود doctor_id إلى جدول receivables
 * القاعدة المحاسبية المعتمدة:
 *   كل حركة مالية = مريض + فاتورة (إن وُجدت) + طبيب/منفذ الإجراء
 *   الدفعات المقدمة (ADVANCE) وسندات الصرف (EXCHANGE_OUT) بلا فاتورة وبلا طبيب — المريض فقط
 * - آمن للإعادة (idempotent)
 * - متوافق مع InfinityFree (بدون DELIMITER/إجراءات مخزّنة)
 * - يعمل من المتصفح أو CLI
 *
 * التشغيل من السيرفر: php migrations/run_migration_20260823_doctor_on_receivables.php
 */

if (ob_get_level()) ob_end_clean();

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
    if (!in_array('doctor_id', $cols, true)) {
        $pdo->exec("ALTER TABLE `receivables` ADD COLUMN `doctor_id` INT(11) NULL DEFAULT NULL COMMENT 'الطبيب/منفذ الإجراء (NULL للمقدمات وسندات الصرف)' AFTER `patient_id`");
        echo "تم: إضافة عمود receivables.doctor_id\n";
    } else {
        echo "موجود مسبقًا: receivables.doctor_id (يتجاهل)\n";
    }
} catch (Exception $e) {
    die("فشل إضافة العمود: " . $e->getMessage() . "\n");
}

// (2) فهرس لتسريع التقارير حسب الطبيب
try {
    $idx = $pdo->query("SHOW INDEX FROM `receivables` WHERE Key_name = 'idx_receivables_doctor'")->fetchAll();
    if (empty($idx)) {
        $pdo->exec("ALTER TABLE `receivables` ADD INDEX `idx_receivables_doctor` (`doctor_id`)");
        echo "تم: إنشاء الفهرس idx_receivables_doctor\n";
    } else {
        echo "موجود مسبقًا: idx_receivables_doctor (يتجاهل)\n";
    }
} catch (Exception $e) {
    echo "تحذير (الفهرس): " . $e->getMessage() . "\n";
}

// (3) backfill: اشتقاق الطبيب للسجلات التاريخية عبر invoice → visit → doctor_id
//     يُملأ فقط لسندات PAYMENT / ExADV (ذات الفاتورة). المقدمات والصرف تبقى NULL عمداً.
try {
    $rows = $pdo->exec("
        UPDATE `receivables` r
        JOIN `invoices` i  ON r.invoice_id = i.id AND i.deleted_at IS NULL
        JOIN `patient_visits` pv ON i.visit_id = pv.id AND pv.deleted_at IS NULL
        SET r.doctor_id = pv.doctor_id
        WHERE r.doctor_id IS NULL
          AND r.transaction_type IN ('PAYMENT','ExADV')
          AND r.deleted_at IS NULL
    ");
    echo "تم backfill: عدد السندات المرتبطة بطبيب = " . (int)$rows . "\n";
} catch (Exception $e) {
    echo "فشل backfill: " . $e->getMessage() . "\n";
}

// (4) تقرير تحقق
try {
    $row = $pdo->query("
        SELECT
            COUNT(*) AS total_rows,
            SUM(transaction_type IN ('PAYMENT','ExADV') AND invoice_id IS NOT NULL AND doctor_id IS NULL) AS payment_without_doctor,
            SUM(transaction_type IN ('ADVANCE','EXCHANGE_OUT') AND doctor_id IS NOT NULL) AS advance_with_doctor,
            SUM(transaction_type = 'ADVANCE' AND invoice_id IS NOT NULL) AS advance_with_invoice
        FROM `receivables`
        WHERE deleted_at IS NULL
    ")->fetch();
    echo "--------------------------------------------------\n";
    echo "إجمالي السندات النشطة: {$row['total_rows']}\n";
    echo "سندات قبض/توزيع بلا طبيب (متوقع 0 بعد backfill): " . (int)$row['payment_without_doctor'] . "\n";
    echo "مقدمات/صرف لها طبيب (متوقع 0): " . (int)$row['advance_with_doctor'] . "\n";
    echo "مقدمات مرتبطة بفاتورة (متوقع 0): " . (int)$row['advance_with_invoice'] . "\n";
    echo "اكتمل الترحيل بنجاح.\n";
} catch (Exception $e) {
    echo "فشل تقرير التحقق: " . $e->getMessage() . "\n";
}
