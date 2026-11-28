<?php
/**
 * ترحيل: فهارس لتسريع ودجتس الداشبورد (~50 استعلاماً لكل تحميل)
 * - آمن للإعادة (يفحص وجود كل فهرس قبل إضافته)
 * - يعمل من المتصفح أو CLI
 *
 * التشغيل محلياً: php migrations/run_migration_20260823_dashboard_indexes.php
 * على السيرفر:    https://<domain>/y/migrations/run_migration_20260823_dashboard_indexes.php
 */

if (ob_get_level()) ob_end_clean();

$envFile = dirname(__DIR__) . '/.env';
$db = ['host'=>'localhost','name'=>'if0_42108510_mmc','user'=>'root','pass'=>'','charset'=>'utf8mb4'];
if (is_file($envFile)) {
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || strpos($line, '#') === 0) continue;
        if (preg_match('/^DB_(HOST|NAME|USER|PASS|CHARSET)\s*=\s*(.*)$/i', $line, $m)) {
            $db[strtolower($m[1])] = trim($m[2], "\"' ");
        }
    }
}
foreach (['DB_HOST'=>'host','DB_NAME'=>'name','DB_USER'=>'user','DB_PASS'=>'pass'] as $env => $key) {
    if (getenv($env) !== false && getenv($env) !== '') $db[$key] = getenv($env);
}

if (PHP_SAPI !== 'cli') header('Content-Type: text/plain; charset=utf-8');

try {
    $pdo = new PDO("mysql:host={$db['host']};dbname={$db['name']};charset={$db['charset']}",
        $db['user'], $db['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
} catch (PDOException $e) {
    http_response_code(503);
    die("ERROR: تعذّر الاتصال بقاعدة البيانات: " . $e->getMessage() . "\n");
}

echo "DB: {$db['name']} @ {$db['host']}\n--------------------------------------------------\n";

/** [table, index_name, columns] */
$indexes = [
    ['patient_visits',  'idx_pv_doctor_deleted',   'doctor_id, deleted_at'],
    ['patient_visits',  'idx_pv_status',           'status'],
    ['appointments',    'idx_appt_date_status',    'appointment_date, status'],
    ['appointments',    'idx_appt_doctor',         'doctor_id'],
    ['doctor_revenues', 'idx_dr_doctor_date',      'doctor_id, revenue_date'],
    ['receivables',     'idx_rec_paydate_type',    'payment_date, transaction_type'],
    ['receivables',     'idx_rec_status_deleted',  'status, deleted_at'],
    ['invoices',        'idx_inv_patient_status',  'patient_id, status'],
    ['invoices',        'idx_inv_date',            'invoice_date'],
    ['audit_log',       'idx_audit_created',       'created_at'],
];

$added = 0; $skipped = 0;
foreach ($indexes as [$table, $idxName, $cols]) {
    try {
        $chk = $pdo->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS
                              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?");
        $chk->execute([$table, $idxName]);
        if ((int)$chk->fetchColumn() > 0) { echo "موجود مسبقاً: $table.$idxName\n"; $skipped++; continue; }

        // تأكد من وجود الجدول أصلاً
        $tchk = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES
                               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
        $tchk->execute([$table]);
        if ((int)$tchk->fetchColumn() === 0) { echo "الجدول غير موجود (تجاهل): $table\n"; continue; }

        $pdo->exec("ALTER TABLE `$table` ADD INDEX `$idxName` ($cols)");
        echo "أُضيف: $table.$idxName ($cols)\n"; $added++;
    } catch (Exception $e) {
        echo "فشل $table.$idxName: " . $e->getMessage() . "\n";
    }
}

echo "--------------------------------------------------\nأُضيف=$added تم تجاوزه=$skipped — اكتمل.\n";
