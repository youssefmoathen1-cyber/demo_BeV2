<?php
/**
 * تطبيق الترحيلات المعلّقة على قاعدة الإنتاج (if0_42108510_mmc) عبر PHP
 * - آمن للإعادة (idempotent)
 * - لا يستخدم DELIMITER أو إجراءات مخزّنة (لتجنّب رفض phpMyAdmin/InfinityFree)
 * - يتصل مباشرة بقاعدة البيانات (بدون session_start/redirect)
 *
 * التشغيل من السيرفر: php migrations/run_deploy_pending.php
 * أو من المتصفح: https://mmc.free.je/y/migrations/run_deploy_pending.php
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

$log = function (string $msg) {
    echo "• $msg\n";
};

$ok = 0;
$fail = 0;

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

function tableExists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare("
        SELECT 1 FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
        LIMIT 1
    ");
    $stmt->execute([$table]);
    return (bool) $stmt->fetchColumn();
}

function run(PDO $pdo, string $sql, string $label, int &$ok, int &$fail, $log): void
{
    try {
        $pdo->exec($sql);
        $ok++;
        $log("تم: $label");
    } catch (Exception $e) {
        $fail++;
        $log("فشل: $label — " . $e->getMessage());
    }
}

$log("قاعدة البيانات: {$db['name']} @ {$db['host']}");
$log("--------------------------------------------------");

// ============================================================
// (1) ميزة «الدفعة تحت الحساب» (رصيد دائن للمريض)
// ============================================================
$log("[1] جداول رصيد المريض");

run($pdo, "
    ALTER TABLE `receivables`
        MODIFY COLUMN `transaction_type`
        enum('PAYMENT','REFUND','EXCHANGE_OUT','ADVANCE') NOT NULL DEFAULT 'PAYMENT'
", "تعديل enum receivables.transaction_type", $ok, $fail, $log);

if (!tableExists($pdo, 'patient_credits')) {
    run($pdo, "
        CREATE TABLE `patient_credits` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `patient_id` int(11) NOT NULL COMMENT 'معرف المريض',
            `credit_usd` decimal(12,4) NOT NULL COMMENT 'قيمة الرصيد بالدولار (USD)',
            `original_currency` varchar(10) DEFAULT 'USD' COMMENT 'عملة الدفعة الأصلية',
            `original_amount` decimal(12,4) DEFAULT NULL COMMENT 'مبلغ الدفعة بالعملة الأصلية',
            `original_rate` decimal(10,6) DEFAULT 1.000000 COMMENT 'سعر الصرف الأصلي',
            `source_receipt_id` int(11) DEFAULT NULL COMMENT 'معرف سند القبض من نوع ADVANCE',
            `source_invoice_id` int(11) DEFAULT NULL COMMENT 'الفاتورة التي نتج عنها الفائض',
            `status` enum('ACTIVE','PARTIAL','CONSUMED','CANCELLED') DEFAULT 'ACTIVE',
            `remaining_usd` decimal(12,4) DEFAULT 0.0000 COMMENT 'الرصيد المتبقي بالدولار',
            `created_by` int(11) DEFAULT NULL,
            `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
            `updated_by` int(11) DEFAULT NULL,
            `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
            `deleted_at` timestamp NULL DEFAULT NULL,
            `deleted_by` int(11) DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_patient_credits_patient` (`patient_id`),
            KEY `idx_patient_credits_status` (`status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
    ", "إنشاء patient_credits", $ok, $fail, $log);
} else {
    $log("موجود مسبقًا: patient_credits (يتجاهل)");
}

if (!tableExists($pdo, 'patient_credit_consumptions')) {
    run($pdo, "
        CREATE TABLE `patient_credit_consumptions` (
            `id` int(11) NOT NULL AUTO_INCREMENT,
            `patient_credit_id` int(11) NOT NULL COMMENT 'معرف الرصيد المستهلك',
            `patient_id` int(11) NOT NULL,
            `invoice_id` int(11) DEFAULT NULL COMMENT 'الفاتورة التي استُهلك الرصيد عليها',
            `receivable_id` int(11) DEFAULT NULL COMMENT 'سند القبض الناتج عن الاستهلاك',
            `amount_usd` decimal(12,4) NOT NULL COMMENT 'المبلغ المستهلك بالدولار',
            `created_by` int(11) DEFAULT NULL,
            `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
            PRIMARY KEY (`id`),
            KEY `idx_patient_credit_consumptions_credit` (`patient_credit_id`),
            KEY `idx_patient_credit_consumptions_patient` (`patient_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
    ", "إنشاء patient_credit_consumptions", $ok, $fail, $log);
} else {
    $log("موجود مسبقًا: patient_credit_consumptions (يتجاهل)");
}

// ============================================================
// (2) فهارس أداء على مفاتيح أجنبية
// ============================================================
$log("--------------------------------------------------");
$log("[2] فهارس الأداء");

$indexes = [
    ['invoice_items',                    'idx_service_id',                       'service_id'],
    ['receivables',                      'idx_payment_id',                       'payment_id'],
    ['payments',                         'idx_receivable_id',                    'receivable_id'],
    ['payments',                         'idx_destination_id',                   'destination_id'],
    ['doctor_revenues',                  'idx_service_id',                       'service_id'],
    ['doctor_revenues',                  'idx_procedure_id',                     'procedure_id'],
    ['doctor_revenues',                  'idx_source_id',                        'source_id'],
    ['appointments',                     'idx_service_id',                       'service_id'],
    ['appointments',                     'idx_source_id',                        'source_id'],
    ['appointments',                     'idx_referred_to_doctor_id',            'referred_to_doctor_id'],
    ['patient_visits',                   'idx_referred_to_doctor_id',            'referred_to_doctor_id'],
    ['patient_visits',                   'idx_referred_to_department_id',        'referred_to_department_id'],
    ['visit_procedures',                 'idx_patient_tooth_id',                 'patient_tooth_id'],
    ['visit_procedures',                 'idx_prescription_id',                  'prescription_id'],
    ['patient_credit_consumptions',      'idx_invoice_id',                       'invoice_id'],
    ['patient_credit_consumptions',      'idx_receivable_id',                    'receivable_id'],
];

foreach ($indexes as [$table, $index, $column]) {
    if (!tableExists($pdo, $table)) {
        $log("يتجاهل: الجدول $table غير موجود");
        continue;
    }
    if (indexExists($pdo, $table, $index)) {
        $log("موجود مسبقًا: $table.$index (يتجاهل)");
        continue;
    }
    run($pdo, "ALTER TABLE `$table` ADD INDEX `$index` (`$column`)", "فهرس $table.$index", $ok, $fail, $log);
}

$log("--------------------------------------------------");
$log("انتهى. نجح: $ok | فشل: $fail");
