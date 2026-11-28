<?php
/**
 * MMC Schema Sync: if0_42108510_mmc ← mmc_db
 * يضيف الحقول المفقودة ويوحد بنية if0 مع mmc_db
 * 
 * التشغيل: php migrations/run_sync_if0.php
 */

// ========== إعدادات قاعدة البيانات المستهدفة (if0) ==========
$DB_HOST = 'localhost';
$DB_PORT = 3306;
$DB_NAME = 'if0_42108510_mmc';
$DB_USER = 'root';
$DB_PASS = '';

echo "╔══════════════════════════════════════════════╗\n";
echo "║  MMC Schema Sync: if0 ← mmc_db             ║\n";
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

$sqlFile = __DIR__ . '/2026_06_26_sync_if0_with_mmc.sql';
if (!file_exists($sqlFile)) {
    die("❌ ملف SQL غير موجود: {$sqlFile}\n");
}

$sql = file_get_contents($sqlFile);
$sql = preg_replace('/--.*$/m', '', $sql);
$sql = preg_replace('/\/\*.*?\*\//s', '', $sql);
$statements = array_filter(array_map('trim', explode(';', $sql)));

echo "─── تنفيذ التعديلات ───\n";
$s = 0; $f = 0; $sk = 0;
foreach ($statements as $i => $stmt) {
    if (empty($stmt) || strpos($stmt, 'DELIMITER') === 0) continue;

    echo str_pad("  [" . ($i + 1) . "]", 6);
    try {
        $pdo->exec($stmt);
        echo " ✅ " . substr(str_replace("\n", " ", $stmt), 0, 70) . "\n";
        $s++;
    } catch (PDOException $e) {
        $msg = $e->getMessage();
        if (strpos($msg, 'Duplicate column') !== false) {
            echo " ℹ️  العمود موجود مسبقاً\n";
            $sk++;
        } elseif (strpos($msg, 'already exists') !== false) {
            echo " ℹ️  موجود مسبقاً\n";
            $sk++;
        } elseif (strpos($msg, 'Duplicate key name') !== false) {
            echo " ℹ️  الفهرس موجود مسبقاً\n";
            $sk++;
        } elseif (strpos($msg, 'Data truncated') !== false) {
            echo " ⚠️  " . substr($msg, 0, 80) . "\n";
            $sk++;
        } else {
            echo " ❌ " . substr($msg, 0, 80) . "\n";
            $f++;
        }
    }
}

echo "\n─── النتيجة ───\n";
echo "  ✅ نجاح: {$s}\n";
echo "  ℹ️  تخطي: {$sk}\n";
echo "  ❌ فشل: {$f}\n";

if ($f === 0) {
    echo "\n✅ تم تزامن بنية if0 مع mmc_db بنجاح!\n";
} else {
    echo "\n⚠️  توجد أخطاء. راجع التفاصيل أعلاه.\n";
}
