<?php
/**
 * اختبار إرسال واتساب عبر Baileys Gateway
 * POST JSON: { number: "963..." }
 * يستخدم bot_gateway_url + bot_gateway_token من system_settings
 */
define('MMC_API_PUBLIC_ENTRY', true);
require_once dirname(__DIR__, 2) . '/config/env.php';

$dbHost = defined('DB_HOST') ? DB_HOST : (getenv('DB_HOST') ?: 'localhost');
$dbName = defined('DB_NAME') ? DB_NAME : (getenv('DB_NAME') ?: 'if0_42108510_mmc');
$dbUser = defined('DB_USER') ? DB_USER : (getenv('DB_USER') ?: 'root');
$dbPass = defined('DB_PASS') ? DB_PASS : (getenv('DB_PASS') ?: '');
$dbCharset = defined('DB_CHARSET') ? DB_CHARSET : (getenv('DB_CHARSET') ?: 'utf8mb4');

header('Content-Type: application/json; charset=utf-8');

try {
    $pdo = new PDO("mysql:host=$dbHost;dbname=$dbName;charset=$dbCharset", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (Throwable $e) {
    echo json_encode(['success' => false, 'message' => 'db error']);
    exit;
}

$settings = [];
try {
    $stmt = $pdo->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'bot_%'");
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $settings[str_replace('bot_', '', $row['setting_key'])] = $row['setting_value'];
    }
} catch (Throwable $e) {}

$gwUrl = rtrim($settings['gateway_url'] ?? getenv('WHATSAPP_GATEWAY_URL') ?: 'http://127.0.0.1:3456', '/');
$gwToken = $settings['gateway_token'] ?? getenv('GATEWAY_TOKEN') ?: '';

$raw = file_get_contents('php://input');
$data = json_decode($raw, true) ?: $_POST;
$num = preg_replace('/[^0-9]/', '', (string)($data['number'] ?? ''));

if (strlen($num) < 10) {
    echo json_encode(['success' => false, 'message' => 'رقم غير صالح']);
    exit;
}
if (empty($gwToken)) {
    echo json_encode(['success' => false, 'message' => 'Gateway Token غير مضبوط']);
    exit;
}

$ch = curl_init(rtrim($gwUrl, '/') . '/send');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_TIMEOUT, 15);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['phone' => $num, 'message' => 'رسالة اختبار من نظام MMC ClinicFlow ✅']));
curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json', 'X-Gateway-Token: ' . $gwToken]);
$resp = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$err = curl_error($ch);
curl_close($ch);

if ($err) {
    echo json_encode(['success' => false, 'message' => 'curl error: ' . $err]);
    exit;
}
$json = json_decode($resp, true);
if ($code === 200 && !empty($json['ok'])) {
    echo json_encode(['success' => true, 'message' => 'تم إرسال رسالة اختبار إلى ' . $num]);
} else {
    echo json_encode(['success' => false, 'message' => ($json['error'] ?? 'فشل') . ' (HTTP ' . $code . ')']);
}
