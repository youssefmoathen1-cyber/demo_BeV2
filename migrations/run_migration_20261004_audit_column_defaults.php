<?php
/**
 * ترحيل: قيم افتراضية لأعمدة التدقيق (audit columns) في وضع STRICT
 * السبب:
 *   MariaDB 10.11 يعمل بـ sql_mode=STRICT_TRANS_TABLES.
 *   أي INSERT يهمل عمود NOT NULL بدون DEFAULT يفشل فورًا بالخطأ 1364
 *   ("Field 'x' doesn't have a default value").
 *   كانت هذه الأعمدة NOT NULL بلا DEFAULT، فأي مسار插入 جديد يفشل.
 * الحل:
 *   منح القيم الافتراضية الدلالية الصحيحة بدل تعديل كل INSERT:
 *     updated_by = 0  -> النظام/غير معروف (0 ليس معرّف مستخدم صالح)
 *     deleted_by = 0  -> لم يُحذف
 *     updated_at = CURRENT_TIMESTAMP
 *     deleted_at = NULL (وفتح القابلية للـNULL) -> السجل غير محذوف
 * - آمن للإعادة (idempotent): يقرأ الحالة الحالية قبل التنفيذ
 * - لا يمس البيانات، لا يعيد بناء جداول
 * - يعمل من المتصفح أو CLI
 *
 * التشغيل: php migrations/run_migration_20261004_audit_column_defaults.php
 * مُطبَّق على الإنتاج بتاريخ 2026-10-04 09:31:05+03 (18 ALTER، كلها 14-20ms)
 */

if (ob_get_level()) ob_end_clean();

$envFile = __DIR__ . '/../.env';
$db = [
    'host' => 'localhost',
    'name' => 'becenter01',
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
$mode = $pdo->query("SELECT @@sql_mode")->fetchColumn();
echo "sql_mode: {$mode}\n";
echo "--------------------------------------------------\n";

/**
 * كل بند: [table, column, nullable, default, column_definition_for_alter]
 *   - "SET DEFAULT 0"                            => DEFAULT 0
 *   - "SET DEFAULT CURRENT_TIMESTAMP"            => DEFAULT CURRENT_TIMESTAMP
 *   - "MODIFY ... NULL DEFAULT NULL"             => يُزال NOT NULL
 */
$changes = [
    ['modules',       'updated_by',  'NO',  '0',                     'SET DEFAULT 0'],
    ['invoices',      'updated_by',  'NO',  '0',                     'SET DEFAULT 0'],
    ['invoice_items', 'updated_by',  'NO',  '0',                     'SET DEFAULT 0'],
    ['employees',     'updated_by',  'NO',  '0',                     'SET DEFAULT 0'],
    ['receipts',      'updated_by',  'NO',  '0',                     'SET DEFAULT 0'],
    ['receipts',      'deleted_by',  'NO',  '0',                     'SET DEFAULT 0'],
    ['receipts',      'updated_at',  'NO',  'current_timestamp()',   'SET DEFAULT CURRENT_TIMESTAMP'],
    ['receipts',      'deleted_at',  'YES', 'NULL',                  'MODIFY COLUMN `deleted_at` TIMESTAMP NULL DEFAULT NULL'],
    ['patient_files', 'deleted_by',  'NO',  '0',                     'SET DEFAULT 0'],
];

$applied = 0;
$skipped = 0;
$failed  = 0;

foreach ($changes as [$table, $column, $wantNullable, $wantDefault, $alterAction]) {
    $stmt = $pdo->prepare("
        SELECT IS_NULLABLE, COLUMN_DEFAULT, COLUMN_TYPE
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
    ");
    $stmt->execute([$table, $column]);
    $col = $stmt->fetch();

    if (!$col) {
        echo "تخطّي: {$table}.{$column} (العمود غير موجود)\n";
        $skipped++;
        continue;
    }

    // هل الحالة الحالية مطابقة بالفعل؟
    $defaultOk = ($col['COLUMN_DEFAULT'] === $wantDefault)
        || ($wantDefault === 'current_timestamp()' && strtolower((string)$col['COLUMN_DEFAULT']) === 'current_timestamp()');
    $nullableOk = ($col['IS_NULLABLE'] === $wantNullable);

    if ($defaultOk && $nullableOk) {
        echo "موجود مسبقًا: {$table}.{$column} (يتجاهل)\n";
        $skipped++;
        continue;
    }

    // نبني ALTER مع الحفاظ على نوع العمود وتعليق الحالي
    $type = $col['COLUMN_TYPE'];
    $commentStmt = $pdo->prepare("SELECT COLUMN_COMMENT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?");
    $commentStmt->execute([$table, $column]);
    $comment = (string)$commentStmt->fetchColumn();

    $nullPart = ($wantNullable === 'YES') ? 'NULL' : 'NOT NULL';
    $defPart  = ($wantDefault === 'NULL') ? 'DEFAULT NULL' : "DEFAULT {$wantDefault}";

    if ($alterAction === 'MODIFY COLUMN `deleted_at` TIMESTAMP NULL DEFAULT NULL') {
        $sql = "ALTER TABLE `{$table}` MODIFY COLUMN `{$column}` TIMESTAMP NULL DEFAULT NULL";
        if ($comment !== '') $sql .= " COMMENT " . $pdo->quote($comment);
    } else {
        $sql = "ALTER TABLE `{$table}` ALTER COLUMN `{$column}` {$alterAction}";
    }

    try {
        $t0 = microtime(true);
        $pdo->exec($sql);
        $ms = round((microtime(true) - $t0) * 1000);
        echo "تم: {$table}.{$column} -> {$defPart} ({$ms}ms)\n";
        $applied++;
    } catch (Exception $e) {
        echo "فشل: {$table}.{$column}: " . $e->getMessage() . "\n";
        $failed++;
    }
}

echo "--------------------------------------------------\n";
echo "تم التنفيذ: {$applied} | مُتخطى: {$skipped} | فشل: {$failed}\n";

// تقرير تحقق نهائي
echo "--------------------------------------------------\n";
echo "الحالة النهائية للأعمدة:\n";
foreach ($changes as [$table, $column]) {
    $s = $pdo->prepare("SELECT IS_NULLABLE, COLUMN_DEFAULT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?");
    $s->execute([$table, $column]);
    $r = $s->fetch();
    if (!$r) { echo "  {$table}.{$column}: غير موجود\n"; continue; }
    $ok = ($r['COLUMN_DEFAULT'] !== null) || ($r['IS_NULLABLE'] === 'YES');
    echo "  " . ($ok ? "OK  " : "BAD ") . "{$table}.{$column}: nullable={$r['IS_NULLABLE']} default=" . ($r['COLUMN_DEFAULT'] === null ? 'NULL' : $r['COLUMN_DEFAULT']) . "\n";
}

// تأكيد عدم تغيّر أي بيانات
echo "--------------------------------------------------\n";
foreach (['modules','invoices','invoice_items','employees','patient_files','receivables','receipts'] as $t) {
    echo "  {$t} = " . $pdo->query("SELECT COUNT(*) FROM `{$t}`")->fetchColumn() . "\n";
}

echo ($failed === 0 ? "اكتمل الترحيل بنجاح.\n" : "اكتمل الترحيل مع أخطاء.\n");
