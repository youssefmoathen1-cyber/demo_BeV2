<?php
/**
 * ترحيل اكتمال بيانات الصرف — المثلث الذهبي (قيد + مستند + اعتماد)
 * المرحلة 1: أعمدة أساسية | 2: مرفقات متعددة مصنفة | 3: سلسلة اعتماد
 * - آمن للإعادة (يفحص وجود كل عمود/جدول قبل الإنشاء)
 *
 * التشغيل محلياً: php migrations/run_migration_20260823_expense_completeness.php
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
    die("ERROR: تعذّر الاتصال: " . $e->getMessage() . "\n");
}

echo "DB: {$db['name']} @ {$db['host']}\n--------------------------------------------------\n";

function col_exists(PDO $pdo, string $table, string $col): bool {
    $s = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?");
    $s->execute([$table, $col]);
    return (int)$s->fetchColumn() > 0;
}
function tbl_exists(PDO $pdo, string $t): bool {
    $s = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?");
    $s->execute([$t]);
    return (int)$s->fetchColumn() > 0;
}
function add_col(PDO $pdo, string $table, string $col, string $def): void {
    if (col_exists($pdo, $table, $col)) { echo "موجود: $table.$col\n"; return; }
    if (!tbl_exists($pdo, $table)) { echo "الجدول غائب (تجاهل): $table\n"; return; }
    $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$col` $def");
    echo "أُضيف: $table.$col\n";
}

/* ===== المرحلة 1: أعمدة أساسية ===== */
foreach (['operating_expenses', 'payments'] as $T) {
    add_col($pdo, $T, 'beneficiary',      "VARCHAR(200) NULL COMMENT 'جهة الصرف / المستفيد'");
    add_col($pdo, $T, 'cost_center_id',   "INT NULL COMMENT 'مركز التكلفة'");
    add_col($pdo, $T, 'tax_rate',         "DECIMAL(5,2) NULL COMMENT 'نسبة VAT %'");
    add_col($pdo, $T, 'tax_amount',       "DECIMAL(12,4) NULL COMMENT 'قيمة الضريبة'");
    add_col($pdo, $T, 'bank_account',     "VARCHAR(60) NULL COMMENT 'حساب البنك المستفيد (تحويل)'");
    // سلسلة الاعتماد
    add_col($pdo, $T, 'approval_status',  "ENUM('DRAFT','PENDING_APPROVAL','APPROVED','REJECTED') NOT NULL DEFAULT 'APPROVED' COMMENT 'السجلات القديمة معتمدة تلقائياً'");
    add_col($pdo, $T, 'requested_by',     "INT NULL");
    add_col($pdo, $T, 'approved_by',      "INT NULL");
    add_col($pdo, $T, 'approved_at',      "DATETIME NULL");
}
add_col($pdo, 'operating_expenses', 'due_date',      "DATE NULL COMMENT 'تاريخ الاستحقاق'");
add_col($pdo, 'operating_expenses', 'accrual_type',  "ENUM('CURRENT','PREPAID','ACCRUED') NOT NULL DEFAULT 'CURRENT' COMMENT 'الاستحقاق المحاسبي'");
add_col($pdo, 'operating_expenses', 'period_from',   "DATE NULL COMMENT 'الفترة من'");
add_col($pdo, 'operating_expenses', 'period_to',     "DATE NULL COMMENT 'الفترة إلى'");

// فهارس
foreach ([['operating_expenses','approval_status'], ['operating_expenses','cost_center_id'],
          ['payments','approval_status'], ['payments','cost_center_id']] as [$t,$c]) {
    try {
        $chk = $pdo->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=?");
        $idxName = "idx_{$t}_{$c}";
        $chk->execute([$t, $idxName]);
        if ((int)$chk->fetchColumn() === 0 && tbl_exists($pdo, $t)) {
            $pdo->exec("ALTER TABLE `$t` ADD INDEX `$idxName` (`$c`)");
            echo "فهرس: $idxName\n";
        }
    } catch (Exception $e) { echo "تحذير فهرس $t.$c: " . $e->getMessage() . "\n"; }
}

/* ===== مراكز التكلفة ===== */
if (!tbl_exists($pdo, 'cost_centers')) {
    $pdo->exec("CREATE TABLE cost_centers (
        id INT AUTO_INCREMENT PRIMARY KEY,
        code VARCHAR(30) NOT NULL UNIQUE,
        name_ar VARCHAR(120) NOT NULL,
        is_active TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    echo "أنشئ جدول cost_centers\n";
}
$pdo->exec("INSERT IGNORE INTO cost_centers (code, name_ar) VALUES ('MAIN','العيادة الرئيسية')");
echo "seed مراكز التكلفة جاهز\n";

/* ===== المرحلة 2: المرفقات المتعددة المصنفة ===== */
if (!tbl_exists($pdo, 'expense_attachments')) {
    $pdo->exec("CREATE TABLE expense_attachments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        parent_table ENUM('operating_expenses','payments') NOT NULL,
        parent_id INT NOT NULL,
        doc_type ENUM('TAX_INVOICE','DISBURSEMENT_ORDER','RECEIPT_REPORT','CONTRACT','STATEMENT','BANK_SLIP','PAYROLL','AMORTIZATION','OTHER') NOT NULL DEFAULT 'OTHER',
        file_path VARCHAR(500) NOT NULL,
        original_name VARCHAR(255) NULL,
        uploaded_by INT NULL,
        uploaded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        deleted_at TIMESTAMP NULL,
        INDEX idx_ea_parent (parent_table, parent_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    echo "أنشئ جدول expense_attachments\n";
} else { echo "موجود: expense_attachments\n"; }

/* ===== المرحلة 3: سلسلة الاعتماد ===== */
if (!tbl_exists($pdo, 'expense_approvals')) {
    $pdo->exec("CREATE TABLE expense_approvals (
        id INT AUTO_INCREMENT PRIMARY KEY,
        parent_table ENUM('operating_expenses','payments') NOT NULL,
        parent_id INT NOT NULL,
        level ENUM('SUPERVISOR','ACCOUNTANT','GENERAL_MANAGER') NOT NULL,
        user_id INT NULL,
        action ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING',
        note TEXT NULL,
        acted_at DATETIME NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_approval (parent_table, parent_id, level),
        INDEX idx_ea_parent (parent_table, parent_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
    echo "أنشئ جدول expense_approvals\n";
} else { echo "موجود: expense_approvals\n"; }

/* ===== إعداد العتبة والمستويات ===== */
$pdo->exec("INSERT IGNORE INTO system_settings (setting_key, setting_value, setting_group, data_type, description) VALUES
    ('expense_gm_threshold','1000','expenses','FLOAT','المبلغ الذي يستوجب موافقة المدير العام (بUSD)'),
    ('expense_require_supervisor','0','expenses','BOOLEAN','اشتراط موافقة المشرف المباشر')");
echo "seed إعدادات الاعتماد جاهز\n";

echo "--------------------------------------------------\nاكتمل الترحيل بنجاح.\n";
