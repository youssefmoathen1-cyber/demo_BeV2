<?php

$dbConfig = [
    'host' => 'localhost',
    'name' => 'MMC_db',
    'user' => 'root',
    'pass' => '',
    'charset' => 'utf8mb4',
];

try {
    $pdo = new PDO(
        "mysql:host={$dbConfig['host']};dbname={$dbConfig['name']};charset={$dbConfig['charset']}",
        $dbConfig['user'], $dbConfig['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
} catch (Exception $e) {
    echo 'خطأ في الاتصال: ' . $e->getMessage() . PHP_EOL;
    exit(1);
}

echo "🔄 جاري تنفيذ تحديثات نظام الحضور...\n\n";

$sqlFile = __DIR__ . '/2026_06_03_attendance_enhancements.sql';
if (!file_exists($sqlFile)) {
    die("❌ ملف غير موجود: $sqlFile\n");
}

$sql = file_get_contents($sqlFile);
$sql = preg_replace('/--.*$/m', '', $sql);
$sql = preg_replace('/\/\*.*?\*\//s', '', $sql);

$statements = explode(';', $sql);
$successCount = 0;
$errorCount = 0;

foreach ($statements as $statement) {
    $statement = trim($statement);
    if (empty($statement)) continue;
    if (strpos($statement, 'DELIMITER') === 0) continue;

    try {
        $pdo->exec($statement);
        $successCount++;
        $short = mb_substr($statement, 0, 80);
        echo "✅ $short...\n";
    } catch (Exception $e) {
        $msg = $e->getMessage();
        if (strpos($msg, 'already exists') !== false || strpos($msg, 'Duplicate column') !== false || strpos($msg, 'Duplicate entry') !== false) {
            echo "ℹ️  موجود بالفعل (تم تخطيه)\n";
            $successCount++;
        } else {
            echo "❌ $msg\n";
            $errorCount++;
        }
    }
}

echo "\n" . str_repeat("=", 50) . "\n";
echo "✅ تم بنجاح: $successCount\n";
if ($errorCount > 0) echo "⚠️  أخطاء: $errorCount\n";
echo str_repeat("=", 50) . "\n";
