<?php
define('APP_ROOT', dirname(__DIR__, 2));
require_once APP_ROOT . '/config/env.php';

echo "=== DATABASE TEST ===\n";
try {
    $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $stmt = $pdo->query("SELECT COUNT(*) as cnt FROM employees WHERE telegram_chat_id IS NOT NULL AND telegram_chat_id != ''");
    $r = $stmt->fetch();
    $stmt2 = $pdo->query("SELECT COUNT(*) as cnt FROM patients WHERE telegram_chat_id IS NOT NULL AND telegram_chat_id != ''");
    $r2 = $stmt2->fetch();
    echo "✅ Database connected.\n";
    echo "   Employees on bot: {$r['cnt']}\n";
    echo "   Patients on bot: {$r2['cnt']}\n";
} catch (Exception $e) {
    echo "❌ Database error: " . $e->getMessage() . "\n";
}

echo "\n=== BOT TEST ===\n";
$config = require __DIR__ . '/config.php';
$token = $config['messaging']['telegram']['token'];

if (empty($token)) {
    echo "bot_telegram_token not configured in system_settings\n";
    exit;
}

$me = json_decode(file_get_contents("https://api.telegram.org/bot{$token}/getMe"), true);
if ($me['ok'] ?? false) {
    echo "✅ Bot @" . $me['result']['username'] . " connected.\n";
    echo "   Name: " . $me['result']['first_name'] . "\n";
} else {
    echo "❌ Invalid bot token!\n";
}

echo "\n=== WEBHOOK INFO ===\n";
$info = json_decode(file_get_contents("https://api.telegram.org/bot{$token}/getWebhookInfo"), true);
if ($info['ok'] ?? false) {
    $wh = $info['result'];
    echo "URL: " . ($wh['url'] ?: 'not set') . "\n";
    echo "Pending: {$wh['pending_update_count']}\n";
    echo "Last Error: " . ($wh['last_error_message'] ?? 'none') . "\n";
} else {
    echo "❌ Failed to get webhook info\n";
}

echo "\n=== CONFIG SUMMARY ===\n";
echo "AI Enabled: " . ($config['ai']['enabled'] ? '✅' : '❌') . "\n";
echo "AI Provider: {$config['ai']['provider']}\n";
echo "WhatsApp: " . (!empty($config['messaging']['whatsapp']['token']) ? '✅' : '❌') . "\n";
echo "Webhook Secret: " . (strlen($config['webhook']['secret']) > 10 ? '✅ set' : '❌ missing') . "\n";
