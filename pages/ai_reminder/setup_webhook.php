<?php
// Bootstrap directly - bypass config.php (no session/CSRF needed for CLI)
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}
define('APP_ROOT', dirname(__DIR__, 2));
require_once APP_ROOT . '/config/env.php';

$config = require __DIR__ . '/config.php';
$token = $config['messaging']['telegram']['token'];
$webhookUrl = $config['webhook']['url'];
$secretToken = $config['webhook']['secret'];

if (empty($token)) {
    die("ERROR: bot_telegram_token is empty in system_settings (table system_settings).\n");
}

echo "=== Webhook Setup ===\n";
echo "ًں“، URL: {$webhookUrl}\n";
echo "ًں”‘ Secret Token: " . (empty($secretToken) ? 'missing' : 'set') . "\n\n";

$payload = [
    'url' => $webhookUrl,
    'secret_token' => $secretToken,
    'max_connections' => 40,
    'allowed_updates' => json_encode(['message', 'callback_query']),
];

$verify = function_exists('mmc_ssl_verify') ? mmc_ssl_verify() : true;
$apiBase = defined('TELEGRAM_API_BASE') ? TELEGRAM_API_BASE : (getenv('TELEGRAM_API_BASE') ?: 'https://api.telegram.org');
$resolveIp = defined('TELEGRAM_RESOLVE_IP') ? TELEGRAM_RESOLVE_IP : (getenv('TELEGRAM_RESOLVE_IP') ?: '149.154.167.220');
$ch = curl_init(rtrim($apiBase, '/') . "/bot{$token}/setWebhook");
$whOpts = [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => http_build_query($payload),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 15,
    CURLOPT_SSL_VERIFYPEER => $verify, CURLOPT_SSL_VERIFYHOST => ($verify ? 2 : 0),
];
if (!empty($resolveIp)) {
    $whOpts[CURLOPT_RESOLVE] = ["api.telegram.org:443:{$resolveIp}"];
}
curl_setopt_array($ch, $whOpts);
$resp = curl_exec($ch);
$http = curl_getinfo($ch, CURLINFO_HTTP_CODE);

$result = json_decode($resp, true);
if (isset($result['ok']) && $result['ok']) {
    echo "âœ… Webhook registered successfully!\n";
} else {
    echo "â‌Œ Failed: " . ($result['description'] ?? $resp) . "\n";
}

echo "\n--- Current Webhook Info ---\n";
$ch2 = curl_init(rtrim($apiBase, '/') . "/bot{$token}/getWebhookInfo");
$whOpts2 = [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 10,
    CURLOPT_SSL_VERIFYPEER => $verify, CURLOPT_SSL_VERIFYHOST => ($verify ? 2 : 0),
];
if (!empty($resolveIp)) {
    $whOpts2[CURLOPT_RESOLVE] = ["api.telegram.org:443:{$resolveIp}"];
}
curl_setopt_array($ch2, $whOpts2);
$info = json_decode(curl_exec($ch2), true);
if ($info['ok'] ?? false) {
    $wh = $info['result'];
    echo "URL: " . ($wh['url'] ?: 'not set') . "\n";
    echo "Has Custom Cert: " . ($wh['has_custom_certificate'] ? 'yes' : 'no') . "\n";
    echo "Pending: {$wh['pending_update_count']}\n";
    echo "Last Error: " . ($wh['last_error_message'] ?? 'none') . "\n";
    echo "Max Connections: {$wh['max_connections']}\n";
    echo "Allowed Updates: " . json_encode($wh['allowed_updates'] ?? []) . "\n";
} else {
    echo "Failed to get webhook info\n";
}
