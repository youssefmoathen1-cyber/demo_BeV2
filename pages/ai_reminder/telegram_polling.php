<?php
/**
 * AJAX endpoint — دورة واحدة من getUpdates
 * يُستخدم من صفحة bot_runner.php
 */
define('APP_ROOT', dirname(__DIR__, 2));
require_once APP_ROOT . '/config/config.php';
set_time_limit(0);
$sslVerify = !in_array(strtolower((string)(getenv('TELEGRAM_SSL_VERIFY') ?: 'true')), ['0', 'false', 'off', 'no'], true);

// دعم البروكسي وعنوان API المخصص (مفيد عند حجب DNS لـ api.telegram.org)
$apiBase = rtrim(getenv('TELEGRAM_API_BASE') ?: 'https://api.telegram.org', '/');
$proxy = trim((string)(getenv('TELEGRAM_PROXY') ?: ''));
$apiHost = parse_url($apiBase, PHP_URL_HOST) ?: 'api.telegram.org';
$resolveIp = trim((string)(getenv('TELEGRAM_RESOLVE_IP') ?: '149.154.167.220'));

// اتصال DB لحفظ الـoffset (الكتابة إلى ملف قد لا تكون مسموحة على الاستضافة المشتركة)
$pdoOffset = null;
try {
    $pdoOffset = new PDO('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (Exception $e) { $pdoOffset = null; }

function mmcCurlOpts(array $opts): array {
    global $proxy, $apiHost, $resolveIp;
    if ($proxy !== '') {
        $opts[CURLOPT_PROXY] = $proxy;
    }
    if ($resolveIp !== '' && $apiHost !== '') {
        $opts[CURLOPT_RESOLVE] = ["{$apiHost}:443:{$resolveIp}"];
    }
    return $opts;
}

// كشف وجود webhook مُفعَّل (دون حذفه) — التهيئة عبر webhook والاستطلاع متعارضان على بوت واحد
function isWebhookActive(string $apiUrl, bool $sslVerify): bool {
    $ch = curl_init($apiUrl . '/getWebhookInfo');
    curl_setopt_array($ch, mmcCurlOpts([
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => $sslVerify, CURLOPT_SSL_VERIFYHOST => $sslVerify ? 2 : 0,
    ]));
    $r = curl_exec($ch);
    $d = json_decode((string)$r, true);
    return ($d && !empty($d['ok']) && !empty($d['result']['url']));
}

header('Content-Type: application/json; charset=utf-8');

// فقط المستخدم المسجل دخول
if (!isset($_SESSION['user_id'])) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'غير مصرح'], JSON_UNESCAPED_UNICODE);
    exit;
}

$config = require __DIR__ . '/config.php';
$token = $config['messaging']['telegram']['token'] ?? '';
if (empty($token)) {
    echo json_encode(['status' => 'error', 'message' => 'التوكن غير مهيأ'], JSON_UNESCAPED_UNICODE);
    exit;
}

$apiUrl = $apiBase . "/bot{$token}";
$offsetFile = __DIR__ . '/telegram_offset.txt';
$logFile = __DIR__ . '/polling_log.txt';

function getOffset(): int {
    global $pdoOffset, $offsetFile;
    if ($pdoOffset) {
        try {
            $v = $pdoOffset->query("SELECT setting_value FROM system_settings WHERE setting_key='bot_poll_offset'")->fetchColumn();
            return $v === false ? 0 : (int)$v;
        } catch (Exception $e) {}
    }
    return file_exists($offsetFile) ? (int) trim(file_get_contents($offsetFile)) : 0;
}
function saveOffset(int $offset): void {
    global $pdoOffset, $offsetFile;
    if ($pdoOffset) {
        try {
            $pdoOffset->prepare("INSERT INTO system_settings (setting_key, setting_value, updated_by, updated_at) VALUES ('bot_poll_offset', ?, 1, NOW()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), updated_at = NOW()")->execute([(string)$offset]);
            return;
        } catch (Exception $e) {}
    }
    @file_put_contents($offsetFile, $offset);
}
function writePollingLog(string $msg): void {
    global $logFile;
    file_put_contents($logFile, '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL, FILE_APPEND | LOCK_EX);
}

require_once __DIR__ . '/bot_functions.php';
require_once __DIR__ . '/booking.php';

// حارس الدايمون: إذا كان polling_bot.php يعمل بالفعل (cron) فلا نستطلع من المتصفح.
// تشغيل getUpdates متزامنًا من مكانين يُرجع 409 من تيلغرام ويُسقط استجابة البوت للرسائل.
function pollingDaemonActive(string $dir): bool {
    $pidFile = $dir . '/polling_bot.pid';
    if (!is_file($pidFile)) return false;
    $pid = (int) trim((string) file_get_contents($pidFile));
    if ($pid <= 0) return false;
    if (function_exists('exec')) {
        $out = [];
        exec("ps -p {$pid} -o pid= 2>/dev/null", $out, $rc);
        return $rc === 0 && (int) trim((string) ($out[0] ?? '')) === $pid;
    }
    if (function_exists('posix_kill')) {
        if (@posix_kill($pid, 0)) return true;
        return posix_get_last_error() === 1; // EPERM: العملية موجودة لكن ليست لمستخدمنا
    }
    return false;
}

if (pollingDaemonActive(__DIR__)) {
    echo json_encode([
        'status'  => 'daemon_active',
        'message' => 'البوت يعمل عبر الدايمون على الخادم (polling_bot.php). أُوقف استطلاع المتصفح لأن getUpdates من مكانين يتعارضان ويسقطان رسائل البوت.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $processed = 0;
    if (isWebhookActive($apiUrl, $sslVerify)) {
        // البوت يستخدم webhook — لا يمكن الاستطلاع في نفس الوقت (يتعارض مع getUpdates ويسبب تكرار الرسائل)
        echo json_encode([
            'status'  => 'webhook_active',
            'message' => 'البوت يستخدم webhook حاليًا — أوقف الاستطلاع (bot_runner) أو احذف الـwebhook لتشغيل الاستطلاع. لا يمكن تشغيلهما معًا على بوت واحد.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $offset = getOffset();

    // getUpdates — long polling (timeout=15), Telegram يرد فور وصول رسالة
    $url = $apiUrl . "/getUpdates?offset={$offset}&timeout=15&limit=100";
    $ch = curl_init($url);
    curl_setopt_array($ch, mmcCurlOpts([
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => $sslVerify, CURLOPT_SSL_VERIFYHOST => $sslVerify ? 2 : 0,
    ]));
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);

    if ($curlError) {
        echo json_encode(['status' => 'error', 'message' => 'cURL: ' . $curlError], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Handle webhook conflict — try deleting webhook then retry
    $data = json_decode($response, true);
    if ($httpCode !== 200 || !$data || !isset($data['ok']) || !$data['ok']) {
        $desc = $data['description'] ?? "HTTP {$httpCode}";
        // إذا كان تعارض webhook، نحاول حذفه
        if (strpos($desc, 'webhook') !== false) {
            $whUrl = $apiUrl . '/deleteWebhook';
            $whCh = curl_init($whUrl);
            curl_setopt_array($whCh, mmcCurlOpts([
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 10,
                CURLOPT_SSL_VERIFYPEER => $sslVerify, CURLOPT_SSL_VERIFYHOST => $sslVerify ? 2 : 0,
            ]));
            curl_exec($whCh);
            writePollingLog('Webhook deleted, retrying...');
            sleep(1);
            // Retry
            $ch2 = curl_init($apiUrl . "/getUpdates?offset={$offset}&timeout=30&limit=100");
            curl_setopt_array($ch2, mmcCurlOpts([
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 35,
                CURLOPT_SSL_VERIFYPEER => $sslVerify, CURLOPT_SSL_VERIFYHOST => $sslVerify ? 2 : 0,
            ]));
            $response = curl_exec($ch2);
            $httpCode = curl_getinfo($ch2, CURLINFO_HTTP_CODE);
            if ($httpCode !== 200) {
                echo json_encode(['status' => 'error', 'message' => "HTTP {$httpCode} after webhook delete"], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $data = json_decode($response, true);
            if (!$data || !isset($data['ok']) || !$data['ok']) {
                echo json_encode(['status' => 'error', 'message' => $data['description'] ?? 'API error after retry'], JSON_UNESCAPED_UNICODE);
                exit;
            }
        } else {
            echo json_encode(['status' => 'error', 'message' => $desc], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    $updates = $data['result'] ?? [];
    foreach ($updates as $update) {
        $updateId = $update['update_id'] ?? 0;
        if ($updateId >= $offset) {
            $offset = $updateId + 1;
        }
        try {
            processUpdate($pdo, $update);
            $processed++;
        } catch (Exception $e) {
            writePollingLog("Error processing update {$updateId}: " . $e->getMessage());
        }
    }

    saveOffset($offset);

    $msg = "Processed {$processed} updates (offset={$offset})";
    if ($processed > 0) {
        writePollingLog($msg);
    }

    echo json_encode([
        'status' => 'success',
        'processed' => $processed,
        'message' => $msg,
        'offset' => $offset,
    ], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
