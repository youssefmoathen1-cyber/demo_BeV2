<?php
/**
 * MMC Deploy Migration Runner
 * يشغّل ملف SQL التصحيحي لقاعدة البيانات if0_42108510_mmc
 * التشغيل: php migrations/run_deploy_migration.php
 */

// ========== إعدادات الإنتاج (InfinityFree) ==========
// لفّ التعليق على الأسطر أعلاه واستبدلها بهذه:
$DB_HOST = 'sql109.infinityfree.com';
$DB_PORT = 3306;
$DB_NAME = 'if0_42108510_mmc';
$DB_USER = 'if0_42108510';

echo "╔══════════════════════════════════════════════╗\n";
echo "║    MMC Deploy Migration Runner              ║\n";
echo "╚══════════════════════════════════════════════╝\n\n";
echo "🔗 {$DB_HOST}/{$DB_NAME}\n\n";

try {
    $dsn = "mysql:host={$DB_HOST};port={$DB_PORT};dbname={$DB_NAME};charset=utf8mb4";
    $pdo = new PDO($dsn, $DB_USER, $DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    echo "✅ اتصال ناجح\n\n";
} catch (PDOException $e) {
    die("❌ فشل الاتصال: " . $e->getMessage() . "\n");
}

// ========== تنفيذ ملف SQL الأساسي ==========
$sqlFile = __DIR__ . '/2026_06_26_deploy_prep.sql';
if (!file_exists($sqlFile)) {
    die("❌ ملف SQL غير موجود: {$sqlFile}\n");
}

$sql = file_get_contents($sqlFile);
$sql = preg_replace('/--.*$/m', '', $sql);
$statements = array_filter(array_map('trim', explode(';', $sql)));

echo "─── ملف SQL الأساسي ───\n";
$s = 0; $f = 0; $sk = 0;
foreach ($statements as $stmt) {
    if (empty($stmt) || strpos($stmt, 'DELIMITER') === 0) continue;
    try {
        $pdo->exec($stmt);
        echo "  ✅ " . substr($stmt, 0, 60) . "...\n";
        $s++;
    } catch (PDOException $e) {
        $msg = $e->getMessage();
        if (strpos($msg, 'Duplicate index') !== false || strpos($msg, 'already exists') !== false || strpos($msg, 'Duplicate column') !== false) {
            echo "  ℹ️  " . substr($stmt, 0, 60) . "... (موجود مسبقاً)\n";
            $sk++;
        } else {
            echo "  ❌ " . substr($stmt, 0, 60) . "...\n     " . $msg . "\n";
            $f++;
        }
    }
}
echo "   ✅ {$s} | ℹ️  {$sk} | ❌ {$f}\n\n";

// ========== الأعمدة الشرطية (PHP logic) ==========
echo "─── الأعمدة الشرطية ───\n";

$schema = $pdo->query("SELECT DATABASE() as db")->fetch()['db'];

// التحقق من telegram_chat_id في patients
$chk1 = $pdo->query("SELECT COUNT(*) as c FROM information_schema.COLUMNS WHERE table_schema='{$schema}' AND table_name='patients' AND column_name='telegram_chat_id'")->fetch();
if ($chk1['c'] == 0) {
    $pdo->exec("ALTER TABLE patients ADD COLUMN telegram_chat_id VARCHAR(50) DEFAULT NULL AFTER mobile");
    echo "  ✅ patients.telegram_chat_id: أضيف\n";
} else {
    echo "  ℹ️  patients.telegram_chat_id: موجود\n";
}

// التحقق من telegram_chat_id في employees
$chk2 = $pdo->query("SELECT COUNT(*) as c FROM information_schema.COLUMNS WHERE table_schema='{$schema}' AND table_name='employees' AND column_name='telegram_chat_id'")->fetch();
if ($chk2['c'] == 0) {
    $pdo->exec("ALTER TABLE employees ADD COLUMN telegram_chat_id VARCHAR(50) DEFAULT NULL AFTER mobile");
    echo "  ✅ employees.telegram_chat_id: أضيف\n";
} else {
    echo "  ℹ️  employees.telegram_chat_id: موجود\n";
}

// ========== الفحص النهائي ==========
echo "\n─── الفحص النهائي ───\n";

$idx = $pdo->query("SHOW INDEX FROM system_settings WHERE Key_name = 'uk_setting_key'")->fetch();
echo $idx ? "✅ UNIQUE INDEX uk_setting_key: موجود\n" : "❌ UNIQUE INDEX: غير موجود\n";

$cnt = $pdo->query("SELECT COUNT(*) as c FROM system_settings")->fetch();
echo "📊 system_settings: {$cnt['c']} سجل\n";

$dups = $pdo->query("SELECT setting_key, COUNT(*) as cnt FROM system_settings GROUP BY setting_key HAVING cnt > 1")->fetchAll();
if ($dups) {
    echo "⚠️  توجد تكرارات:\n";
    foreach ($dups as $d) echo "  {$d['setting_key']}: {$d['cnt']}\n";
} else {
    echo "✅ لا توجد تكرارات\n";
}

echo "\n✅ تم الانتهاء. يمكنك الآن رفع الملفات للسيرفر.\n";
