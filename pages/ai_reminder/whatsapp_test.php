<?php
/**
 * أداة فحص إعدادات واتساب واتصال الـ API.
 * الاستخدام:
 *   - CLI:        php whatsapp_test.php [رقم تجريبي بصيغة 9639XXXXXXXX]
 *   - متصفح:      whatsapp_test.php  (بعد تسجيل الدخول) + اختياري ?number=9639XXXXXXXX
 * تعرض: صحة المفتاح، بيانات الرقم المسجل لدى Meta، وحالة رقم تجريبي على واتساب.
 */
if (php_sapi_name() !== 'cli') {
    if (session_status() === PHP_SESSION_NONE) session_start();
    if (empty($_SESSION['user_id'])) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Unauthorized']);
        exit;
    }
}

if (php_sapi_name() === 'cli') {
    require_once dirname(__DIR__, 2) . '/config/env.php';
    $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
} else {
    require_once dirname(__DIR__, 2) . '/config/config.php';
}
require_once dirname(__DIR__, 2) . '/includes/whatsapp_notifier.php';

$out = function ($arr) {
    if (php_sapi_name() !== 'cli') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($arr, JSON_UNESCAPED_UNICODE);
    } else {
        echo json_encode($arr, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    }
};

try {
    $cfg = waGetSettings($pdo);
    $result = ['success' => true, 'keys_present' => false, 'driver' => $cfg['driver']];

    if ($cfg['driver'] === 'BAILEYS') {
        $gateway = $cfg['gateway_url'] ?: 'http://127.0.0.1:3456';
        $ch = curl_init($gateway . '/status');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
        ]);
        $resp = curl_exec($ch);
        $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($err || $http !== 200) {
            $result['success'] = false;
            $result['api_ok'] = false;
            $result['message'] = 'بوابة Mirage غير متصلة (' . $gateway . ') — افحص تشغيل البوابة على السيرفر.';
            $out($result);
            exit;
        }
        $st = json_decode((string)$resp, true);
        $result['api_ok'] = true;
        $result['gateway'] = $gateway;
        $result['connected'] = !empty($st['connected']) || (($st['status'] ?? '') === 'connected');
        $result['wa_number'] = $st['number'] ?? $st['phone'] ?? $cfg['number'] ?? '';
        $result['status'] = $st['status'] ?? ($result['connected'] ? 'connected' : 'waiting_qr');
        if (!empty($cfg['number'])) $result['configured_number'] = $cfg['number'];
        $result['message'] = $result['connected']
            ? '✅ بايلس متصل' . ($result['wa_number'] ? ' برقم ' . $result['wa_number'] : '')
            : 'البوابة تعمل — في انتظار ربط QR. اضغط «إرسال QR التحقق» من الإعدادات لمسح الرمز من الهاتف.';
        $out($result);
        exit;
    }

    $result['keys_present'] = false;

    if (empty($cfg['token']) || empty($cfg['phone_number_id'])) {
        $result['keys_present'] = false;
        $result['message'] = 'غير مُدخل: bot_whatsapp_token / bot_whatsapp_phone_id — حدّثها من pages/ai_reminder/settings.php';
        $out($result);
        exit;
    }
    $result['keys_present'] = true;
    $result['phone_number_id'] = $cfg['phone_number_id'];
    $result['phone_id_masked'] = substr($cfg['phone_id_masked'] ?? ($cfg['phone_number_id']), 0, 4) . '...' . substr($cfg['phone_number_id'], -4);
    $result['token_masked'] = substr($cfg['token'], 0, 6) . '...' . substr($cfg['token'], -4);

    $verify = function_exists('mmc_ssl_verify') ? mmc_ssl_verify() : true;
    $api = 'https://graph.facebook.com/' . WA_API_VERSION . '/';
    $getUrl = $api . $cfg['phone_number_id'] . '?fields=verified_name,display_phone_number,quality_rating,status,messaging_limit_tier';

    $ch = curl_init($getUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $cfg['token']],
        CURLOPT_SSL_VERIFYPEER => $verify,
        CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
    ]);
    $resp = curl_exec($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($http === 200) {
        $info = json_decode($resp, true);
        $result['api_ok'] = true;
        $result['phone'] = [
            'verified_name' => $info['verified_name'] ?? '',
            'display_phone_number' => $info['display_phone_number'] ?? '',
            'quality_rating' => $info['quality_rating'] ?? '',
            'status' => $info['status'] ?? '',
            'messaging_limit_tier' => $info['messaging_limit_tier'] ?? '',
        ];
    } else {
        $result['api_ok'] = false;
        $err = json_decode($resp, true);
        $result['error'] = $err['error']['message'] ?? ('HTTP ' . $http);
        $result['error_code'] = $err['error']['code'] ?? null;
    }

    $testNumber = null;
    if (php_sapi_name() === 'cli' && isset($argv[1])) $testNumber = $argv[1];
    elseif (isset($_GET['number'])) $testNumber = $_GET['number'];
    if ($testNumber !== null) {
        $norm = waNormalizePhone($testNumber);
        $result['check_number'] = ['input' => $testNumber, 'normalized' => $norm];
        if (strlen($norm) === 12 && strpos($norm, '963') === 0 && $result['api_ok']) {
            $ch = curl_init($api . $cfg['phone_number_id'] . '/contacts');
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $cfg['token'], 'Content-Type: application/json'],
                CURLOPT_POSTFIELDS => json_encode(['blocking' => 'no_wait', 'contacts' => [['phones' => ['+' . $norm]]]]),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_SSL_VERIFYPEER => $verify,
                CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
            ]);
            $cr = curl_exec($ch);
            $ch2 = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $decoded = json_decode($cr, true);
            $st = $decoded['contacts'][0]['status'] ?? '';
            $result['check_number']['wa_status'] = strtoupper($st);
            $result['check_number']['wa_id'] = $decoded['contacts'][0]['wa_id'] ?? null;
            $result['check_number']['http'] = $ch2;
        } else {
            $result['check_number']['note'] = 'رقم غير صالح بصيغة 963 + 9 خانات أو API غير مفعّل';
        }
    }

    $result['message'] = $result['api_ok']
        ? 'الاتصال بالـ API سليم — الرقم: ' . ($result['phone']['display_phone_number'] ?? '') . ' (' . ($result['phone']['verified_name'] ?? '') . ')'
        : 'فشل الاتصال — ' . ($result['error'] ?? 'No request ever sent');
    $out($result);
} catch (Exception $e) {
    $out(['success' => false, 'message' => $e->getMessage()]);
}