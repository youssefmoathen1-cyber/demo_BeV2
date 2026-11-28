<?php
/**
 * WhatsApp Cloud API Webhook
 *  - GET  : تحقق Meta (hub.mode / hub.verify_token / hub.challenge)
 *  - POST : استقبال الأحداث (رسائل واردة + حالات التسليم)
 *
 * رابط التحقق (يُدخل في Meta):
 *   https://app.becenter.co/pages/ai_reminder/whatsapp_webhook.php
 * Verify token (يُضبط في system_settings عبر settings.php):
 *   bot_whatsapp_webhook_verify
 */
require_once dirname(__DIR__, 2) . '/config/env.php';

$verifyToken = '';
try {
    $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $stmt = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
        $stmt->execute(['bot_whatsapp_webhook_verify']);
        $verified = $stmt->fetchColumn();
        if (!$verified) {
            $stmt->execute(['bot_webhook_secret']);
            $verified = $stmt->fetchColumn();
        }
        $verifyToken = $verified ?: '';
} catch (Exception $e) {
    $verifyToken = '';
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'GET') {
    $mode = $_GET['hub_mode'] ?? '';
    $token = $_GET['hub_verify_token'] ?? '';
    $challenge = $_GET['hub_challenge'] ?? '';
    if ($mode === 'subscribe' && $verifyToken !== '' && hash_equals($verifyToken, (string)$token) && $challenge !== '') {
        header('Content-Type: text/plain');
        echo $challenge;
        exit;
    }
    http_response_code(403);
    exit('Forbidden');
}

$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!$data) {
    http_response_code(200);
    exit('OK');
}

try {
    $logDir = dirname(__DIR__, 2) . '/logs';
    if (!is_dir($logDir)) @mkdir($logDir, 0755, true);
    $line = date('Y-m-d H:i:s') . ' ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
    @file_put_contents($logDir . '/whatsapp_webhook.log', $line, FILE_APPEND | LOCK_EX);
} catch (Exception $e) {}

http_response_code(200);
header('Content-Type: text/plain');
exit('OK');