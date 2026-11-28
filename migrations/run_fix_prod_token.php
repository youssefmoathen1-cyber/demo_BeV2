<?php
/**
 * MMC Fix Production Token
 * يصلح bot_telegram_token في system_settings
 * التشغيل: php migrations/run_fix_prod_token.php "<TOKEN>"
 *
 * الإعدادات تُقرأ من ملف .env (DB_HOST/DB_NAME/DB_USER/DB_PASS)
 * والتوكن يُمرَّر كوسيط سطر أوامر أو عبر متغير البيئة BOT_TELEGRAM_TOKEN.
 * لا تُخزَّن أي أسرار داخل هذا الملف.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

require_once __DIR__ . '/../config/env.php';

$DB_HOST = getenv('DB_HOST') ?: 'localhost';
$DB_PORT = getenv('DB_PORT') ?: 3306;
$DB_NAME = getenv('DB_NAME') ?: 'mmc_db';
$DB_USER = getenv('DB_USER') ?: 'root';
$DB_PASS = getenv('DB_PASS') ?: '';

$token = $argv[1] ?? (getenv('BOT_TELEGRAM_TOKEN') ?: '');
if ($token === '') {
    fwrite(STDERR, "❌ التوكن مطلوب: php run_fix_prod_token.php \"<TOKEN>\" (أو ضبط BOT_TELEGRAM_TOKEN)\n");
    exit(1);
}

try {
    $pdo = new PDO("mysql:host={$DB_HOST};port={$DB_PORT};dbname={$DB_NAME};charset=utf8mb4", $DB_USER, $DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

    $stmt = $pdo->prepare("UPDATE system_settings SET setting_value = ?, updated_at = NOW() WHERE setting_key = 'bot_telegram_token'");
    $stmt->execute([$token]);

    $cnt = $stmt->rowCount();
    echo "✅ bot_telegram_token محدث لـ @ClinicFbot. {$cnt} صف(وف) متأثرة.\n";

    $check = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'bot_telegram_token'")->fetchColumn();
    echo "🔑 القيمة الحالية: {$check}\n";
} catch (Exception $e) {
    echo "❌ خطأ: " . $e->getMessage() . "\n";
}
