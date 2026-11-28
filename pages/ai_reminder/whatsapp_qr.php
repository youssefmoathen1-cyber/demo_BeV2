<?php
/**
 * التحقق من QR ربط الواتساب (بوابة Baileys) وإرسال الصورة إلى قناة/شات تليجرام.
 * - GET  {gateway_url}/status : حالة الربط (connected / waiting_qr / ...)
 * - GET  {gateway_url}/qr     : QR الحالي (base64 PNG أو data-URL)
 *
 * الاستخدام:
 *   whatsapp_qr.php            → يجلب QR ويرسله كصورة إلى الشات المسجل في الإعدادات
 *   whatsapp_qr.php?mode=status → فحص حالة الربط فقط (بدون إرسال QR)
 */
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/telegram_api.php';
require_once dirname(__DIR__, 2) . '/includes/whatsapp_notifier.php';

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$out = function ($arr) {
    echo json_encode($arr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
};

try {
    $cfg = waGetSettings($pdo);
    $settingsConfig = require __DIR__ . '/config.php';
    $telegramToken = $settingsConfig['messaging']['telegram']['token'] ?? '';
    $chatId = $cfg['admin_chat_id'] ?? '';
    $gateway = $cfg['gateway_url'] ?: 'http://127.0.0.1:3456';

    if (empty($chatId)) {
        $out(['success' => false, 'message' => 'سجّل معرّف شات تليجرام أولاً (الحقل «شات ID المتابعة») ثم أرسل /start للبوت.']);
        exit;
    }
    $telegram = new TelegramAPI($telegramToken);
    if (!$telegram->isConfigured()) {
        $out(['success' => false, 'message' => 'توكن البوت غير مهيأ في الإعدادات.']);
        exit;
    }

    $verify = function_exists('mmc_ssl_verify') ? mmc_ssl_verify() : true;
    $token = (string)($cfg['gateway_token'] ?? '');
    $ch = curl_init($gateway . '/status');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 4,
        CURLOPT_CONNECTTIMEOUT => 3,
    ]);
    if ($token !== '') {
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['x-gateway-token: ' . $token]);
    }
    $statusResp = curl_exec($ch);
    $statusHttp = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $statusErr = curl_error($ch);
    curl_close($ch);

    if ($statusErr || $statusHttp !== 200) {
        $out(['success' => false, 'message' => 'بوابة Mirage غير متصلة (' . $gateway . '). شغّل البوابة على السيرفر الجديد ثم أعد المحاولة.']);
        exit;
    }

    $status = json_decode((string)$statusResp, true);

    // وضع الصورة: يعيد رمز QR كملف PNG للعرض داخل Modal في الصفحة نفسها.
    // لا يرسل شيئاً إلى تيليجرام ولا يغيّر حالة البوابة، ولا يبتلع الرمز بالتلف.
    if (isset($_GET['mode']) && $_GET['mode'] === 'image') {
        $grab = function () use ($gateway, $token) {
            $c = curl_init($gateway . '/qr');
            curl_setopt_array($c, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 6,
                CURLOPT_CONNECTTIMEOUT => 3,
            ]);
            if ($token !== '') {
                curl_setopt($c, CURLOPT_HTTPHEADER, ['x-gateway-token: ' . $token]);
            }
            $b = curl_exec($c);
            $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
            curl_close($c);
            return ['code' => $code, 'body' => (string)$b];
        };

        $base = '';
        if (!empty($_GET['force'])) {
            $pre = $grab();
            $base = ($pre['code'] === 200 && strlen($pre['body']) >= 100) ? md5($pre['body']) : '';
            $c = curl_init($gateway . '/rebind');
            curl_setopt_array($c, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => 'POST',
                CURLOPT_TIMEOUT => 5,
                CURLOPT_CONNECTTIMEOUT => 3,
            ]);
            if ($token !== '') {
                curl_setopt($c, CURLOPT_HTTPHEADER, ['x-gateway-token: ' . $token]);
            }
            curl_exec($c);
            $rb = (int)curl_getinfo($c, CURLINFO_HTTP_CODE);
            curl_close($c);
            if ($rb !== 200) {
                $out(['success' => false, 'message' => 'فشل تجهيز رمز جديد فورًا (HTTP ' . $rb . ').']);
                exit;
            }
        }

        $limit = !empty($_GET['force']) ? 15 : 5;
        $until = microtime(true) + $limit;
        $img = null;
        do {
            if (!empty($_GET['force'])) { usleep(700000); }
            $try = $grab();
            if ($try['code'] === 200 && strlen($try['body']) >= 100
                && ($base === '' || md5($try['body']) !== $base)) {
                $img = $try;
                break;
            }
        } while (microtime(true) < $until);

        if ($img === null) {
            $out(['success' => false, 'message' => 'لا يوجد رمز QR متاح الآن. اضغط «رمز جديد» ثم أعد المحاولة.']);
            exit;
        }

        header_remove('Content-Type');
        header('Content-Type: image/png');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Content-Length: ' . strlen($img['body']));
        echo $img['body'];
        exit;
    }

    if (!empty($status['connected']) || (($status['status'] ?? '') === 'connected')) {
        $num = $status['number'] ?? $status['phone'] ?? $cfg['number'] ?? '';
        $msg = "✅ واتساب متصل بالفعل" . ($num ? ' برقم ' . $num : '') . " — ليست هناك حاجة لإرسال QR.";
        $telegram->sendMessage($chatId, $msg);
        $out(['success' => true, 'message' => $msg, 'connected' => true]);
        exit;
    }

    if (isset($_GET['mode']) && $_GET['mode'] === 'status') {
        $out(['success' => true, 'message' => 'البوابة تعمل — في انتظار الربط. اضغط «إرسال QR التحقق».']);
        exit;
    }

    $fetchQr = function () use ($gateway, $token) {
        $ch = curl_init($gateway . '/qr');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_CONNECTTIMEOUT => 3,
        ]);
        if ($token !== '') {
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['x-gateway-token: ' . $token]);
        }
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);
        return ['code' => $code, 'type' => $type, 'body' => (string)$body];
    };

    $qrGot = null;

    if (isset($_GET['force'])) {
        $pre = $fetchQr();
        $waitBase = ($pre['code'] === 200 && strlen($pre['body']) >= 100) ? md5($pre['body']) : '';

        $ch = curl_init($gateway . '/rebind');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
        ]);
        if ($token !== '') {
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['x-gateway-token: ' . $token]);
        }
        curl_exec($ch);
        $rbHttp = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($rbHttp !== 200) {
            $out(['success' => false, 'message' => 'فشل تجهيز رمز جديد فورًا (HTTP ' . $rbHttp . ').']);
            exit;
        }
        $qrDeadline = microtime(true) + 15;
        while (microtime(true) < $qrDeadline) {
            usleep(700000);
            $try = $fetchQr();
            if ($try['code'] === 200 && strlen($try['body']) >= 100
                && ($waitBase === '' || md5($try['body']) !== $waitBase)) {
                $qrGot = $try;
                break;
            }
        }
        if ($qrGot === null) {
            $out(['success' => false, 'message' => 'لم تُصدر البوابة رمز QR جديد خلال 15 ثانية. أعد المحاولة.']);
            exit;
        }
    }

    if ($qrGot === null) { $qrGot = $fetchQr(); }
    $qrResp = $qrGot['body'];
    $qrHttp = $qrGot['code'];
    $qrType = $qrGot['type'];
    if ($qrHttp !== 200) {
        $out(['success' => false, 'message' => 'فشل جلب QR من البوابة (HTTP ' . $qrHttp . ').']);
        exit;
    }
    $binary = '';
    if (strpos((string)$qrType, 'image/') === 0) {
        $binary = $qrResp;
    } else {
        $qrData = json_decode((string)$qrResp, true);
        $b64 = $qrData['qr'] ?? $qrData['image'] ?? '';
        if (strpos((string)$b64, 'data:image') === 0) {
            $b64 = substr($b64, strpos($b64, ',') + 1);
        }
        $binary = base64_decode((string)$b64, true);
    }
    if (!$binary || strlen($binary) < 100) {
        $out(['success' => false, 'message' => 'البيانات غير صالحة من البوابة (HTTP ' . $qrHttp . '). حاول بعد ظهور QR.']);
        exit;
    }

    $tmpFile = sys_get_temp_dir() . '/wa_qr_' . date('Ymd_His') . '.png';
    file_put_contents($tmpFile, $binary);

    $num = $cfg['number'] ?: '+963...';
    $sent = $telegram->sendPhoto($chatId, $tmpFile, "📱 لربط رقم واتساب {$num}\nامسح الرمز من الإعدادات في هاتفك خلال دقيقة، ثم أعد الفحص.");
    @unlink($tmpFile);

    if ($sent['success']) {
        $out(['success' => true, 'message' => "أُرسل QR الربط إلى شات تليجرام: {$chatId}. امسحه من هاتفك ثم اضغط «إرسال QR» أو «حالة البوابة» للتأكيد."]);
    } else {
        $out(['success' => false, 'message' => 'فشل إرسال QR إلى تليجرام: ' . ($sent['error'] ?? '')]);
    }
} catch (Exception $e) {
    $out(['success' => false, 'message' => $e->getMessage()]);
}