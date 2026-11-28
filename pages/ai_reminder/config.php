<?php
require_once dirname(__DIR__, 2) . '/config/env.php';

$baseUrl = defined('BASE_URL') ? BASE_URL : 'https://app.becenter.co';

// المصدر الوحيد للحقيقة هو جدول system_settings — لا تُقرأ أي قيم بوت من .env
$db = [
    'telegram_token' => '',
    'telegram_bot_username' => '',
    'webhook_secret' => '',
    'webhook_url' => '',
    'whatsapp_token' => '',
    'whatsapp_phone_id' => '',
    'whatsapp_webhook_verify' => '',
    'whatsapp_number' => '',
    'whatsapp_number_cloud' => '',
    'whatsapp_number_baileys' => '',
    'whatsapp_driver' => '',
    'gateway_url' => '',
    'gateway_token' => '',
    'telegram_admin_chat_id' => '',
    'ai_provider' => 'none',
    'ai_api_key' => '',
    'ai_model' => '',
    'ai_enabled' => '0',
    'ai_widget_enabled' => '',
    'scheduling_doctor_time' => '19:00',
    'scheduling_patient_time' => '10:00',
    'scheduling_day_offset' => '1',
];

try {
    $pdoLocal = $GLOBALS['pdo'] ?? null;
    if (!$pdoLocal) {
        $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
        $pdoLocal = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
    $stmt = $pdoLocal->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key LIKE 'bot_%'");
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        // تُحذف البادئة العلوية "bot_" فقط — str_replace كانت تحذف كل التكرارات
        // فمفتاح مثل bot_telegram_bot_username يُحوَّل إلى telegram_username ويُهمَل.
        $key = str_starts_with($row['setting_key'], 'bot_') ? substr($row['setting_key'], 4) : $row['setting_key'];
        if (array_key_exists($key, $db)) {
            $db[$key] = $row['setting_value'];
        }
    }
    $stW = $pdoLocal->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'ai_widget_enabled' LIMIT 1");
    $stW->execute();
    $rowW = $stW->fetch(PDO::FETCH_ASSOC);
    if ($rowW) {
        $db['ai_widget_enabled'] = $rowW['setting_value'];
    }
} catch (Exception $e) {}

if ($db['webhook_secret'] === '' && $db['telegram_token'] !== '') {
    $db['webhook_secret'] = hash('sha256', $db['telegram_token'] . '_webhook_secret');
}

$isFakeKey = $db['ai_api_key'] === 'your_llm_api_key_here' || str_contains($db['ai_api_key'], 'your_');
$aiEnabled = $db['ai_enabled'] === '1' && !empty($db['ai_api_key']) && !$isFakeKey;
$aiProvider = $aiEnabled ? strtolower($db['ai_provider']) : 'none';
$aiModel = $db['ai_model'] ?: ($aiProvider === 'deepseek' ? 'deepseek-chat' : ($aiProvider === 'gemini' ? 'gemini-2.0-flash' : 'gpt-4o-mini'));
$whUrl = $db['webhook_url'] ?: rtrim($baseUrl, '/') . '/pages/ai_reminder/webhook.php';

return [
    'messaging' => [
        'provider' => 'telegram',
        'telegram' => [
            'token' => $db['telegram_token'],
            'bot_username' => ltrim(trim((string)$db['telegram_bot_username']), '@'),
            'admin_chat_id' => $db['telegram_admin_chat_id'],
        ],
        'whatsapp' => [
            'api_url' => 'https://graph.facebook.com/' . (defined('WA_API_VERSION') ? WA_API_VERSION : 'v26.0'),
            'token' => $db['whatsapp_token'],
            'phone_number_id' => $db['whatsapp_phone_id'],
            'webhook_verify' => $db['whatsapp_webhook_verify'],
            'number' => $db['whatsapp_number'],
            'number_cloud' => $db['whatsapp_number_cloud'],
            'number_baileys' => $db['whatsapp_number_baileys'],
            'driver' => strtoupper((string)$db['whatsapp_driver']),
            'gateway_url' => $db['gateway_url'] ?: 'http://127.0.0.1:3456',
            'gateway_token' => $db['gateway_token'],
        ],
    ],
    'ai' => [
        'enabled' => $aiEnabled,
        'provider' => $aiProvider,
        'api_key' => $db['ai_api_key'],
        'model' => $aiModel,
        'widget_enabled' => $db['ai_widget_enabled'] === '1',
    ],
    'scheduling' => [
        'doctor_reminder_time' => $db['scheduling_doctor_time'],
        'patient_reminder_time' => $db['scheduling_patient_time'],
        'reminder_day_offset' => (int)$db['scheduling_day_offset'],
        'timezone' => 'Asia/Damascus',
    ],
    'webhook' => [
        'secret' => $db['webhook_secret'],
        'url' => $whUrl,
    ],
];
