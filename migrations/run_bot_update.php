<?php
/**
 * MMC Bot Update Migration Runner
 * يشغّل ملف SQL لتصحيح قاعدة بيانات if0_42108510_mmc
 * التشغيل: php migrations/run_bot_update.php
 * 
 * تعليمات الإنتاج (InfinityFree):
 *   - علّق أسطر localhost
 *   - فك تعليق أسطر الإنتاج
 */

// ========== Localhost (Dev) ==========
$DB_HOST = 'localhost';
$DB_PORT = 3306;
$DB_NAME = 'if0_42108510_mmc';
$DB_USER = 'root';
$DB_PASS = '';

// ========== Production (InfinityFree) — فعّل هذي الأسطر عند الرفع ==========
// $DB_HOST = 'sql109.infinityfree.com';
// $DB_PORT = 3306;
// $DB_NAME = 'if0_42108510_mmc';
// $DB_USER = 'if0_42108510';

echo "╔══════════════════════════════════════════════╗\n";
echo "║    MMC Bot Update Migration                 ║\n";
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

// ─── 1. تشغيل ملف SQL ───────────────────────────────
$sqlFile = __DIR__ . '/2026_07_08_bot_update.sql';
if (!file_exists($sqlFile)) {
    die("❌ ملف SQL غير موجود: {$sqlFile}\n");
}

$sql = file_get_contents($sqlFile);
$sql = preg_replace('/--.*$/m', '', $sql);
$statements = array_filter(array_map('trim', explode(';', $sql)));

echo "─── تنفيذ SQL ───\n";
$s = 0; $f = 0; $sk = 0;
foreach ($statements as $stmt) {
    if (empty($stmt)) continue;
    // تجاهل الأسطر الفارغة أو التعليقات
    if (preg_match('/^(INSERT\s+IGNORE|CREATE\s+TABLE|ALTER\s+TABLE)/i', $stmt)) {
        try {
            $pdo->exec($stmt);
            echo "  ✅ " . mb_substr($stmt, 0, 60) . "...\n";
            $s++;
        } catch (PDOException $e) {
            $msg = $e->getMessage();
            if (strpos($msg, 'Duplicate') !== false || strpos($msg, 'already exists') !== false) {
                echo "  ℹ️  " . mb_substr($stmt, 0, 60) . "... (موجود مسبقاً)\n";
                $sk++;
            } else {
                echo "  ❌ " . mb_substr($stmt, 0, 60) . "...\n     " . $msg . "\n";
                $f++;
            }
        }
    }
}
echo "   ✅ {$s} | ℹ️  {$sk} | ❌ {$f}\n\n";

// ─── 2. الأعمدة الشرطية (telegram_chat_id) ─────────
echo "─── الأعمدة الشرطية ───\n";
$schema = $pdo->query("SELECT DATABASE() as db")->fetch()['db'];

$checks = [
    'patients'  => 'اضيف للمرضى',
    'employees' => 'اضيف للموظفين',
];
foreach ($checks as $table => $label) {
    $chk = $pdo->query("SELECT COUNT(*) as c FROM information_schema.COLUMNS WHERE table_schema='{$schema}' AND table_name='{$table}' AND column_name='telegram_chat_id'")->fetch();
    if ($chk['c'] == 0) {
        $pdo->exec("ALTER TABLE {$table} ADD COLUMN telegram_chat_id VARCHAR(50) DEFAULT NULL AFTER mobile");
        echo "  ✅ {$table}.telegram_chat_id: {$label}\n";
    } else {
        echo "  ℹ️  {$table}.telegram_chat_id: موجود مسبقاً\n";
    }
}

// ─── 3. التحقق النهائي ──────────────────────────────
echo "\n─── التحقق النهائي ───\n";

$modCheck = $pdo->query("SELECT id FROM modules WHERE id = 102")->fetch();
echo $modCheck ? "✅ وحدة bot_runner (ID=102): موجودة\n" : "❌ وحدة bot_runner: غير موجودة\n";

$permCheck = $pdo->query("SELECT id FROM role_permissions WHERE module_id = 102 AND role_id = 1")->fetch();
echo $permCheck ? "✅ صلاحية السوبر أدمن للبوت: موجودة\n" : "❌ صلاحية السوبر أدمن للبوت: غير موجودة\n";

$tokenCheck = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'bot_telegram_token'")->fetch();
echo $tokenCheck ? "✅ bot_telegram_token: مضبوط\n" : "❌ bot_telegram_token: غير موجود\n";

echo "\n✅ تم الانتهاء. ارفع الملفات إلى السيرفر.\n";
