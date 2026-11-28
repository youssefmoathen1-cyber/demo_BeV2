<?php
/**
 * Polling Bot for Telegram (MMC clinic bot)
 * شغّل من سطر الأوامر فقط:
 *   php polling_bot.php
 */

// عند الفتح من المتصفح - عرض حالة البوت (محلي فقط)
if (php_sapi_name() !== 'cli') {
    if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
        http_response_code(403);
        exit('Forbidden');
    }
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html dir="rtl"><head><meta charset="UTF-8"><title>حالة البوت</title>';
    echo '<style>body{font-family:system-ui;max-width:600px;margin:50px auto;padding:20px;background:#f5f5f5}';
    echo '.card{background:#fff;border-radius:12px;padding:24px;margin:12px 0;box-shadow:0 2px 8px rgba(0,0,0,0.1)}';
    echo '.ok{color:#16a34a}.err{color:#dc2626}</style></head><body>';
    echo '<h1>🤖 حالة بوت MMC</h1>';
    
    // Check PID file
    $pidFile = __DIR__ . '/polling_bot.pid';
    if (file_exists($pidFile)) {
        $pid = trim(file_get_contents($pidFile));
        echo '<div class="card"><h3 class="ok">✅ البوت يعمل</h3><p>PID: ' . $pid . '</p></div>';
    } else {
        echo '<div class="card"><h3 class="err">⚠️ البوت متوقف</h3><p>لتشغيل البوت: <code>php polling_bot.php</code> من سطر الأوامر</p></div>';
    }
    
    // Check DB connection
    try {
        require_once __DIR__ . '/../../config/env.php';
        $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $cnt = $pdo->query("SELECT COUNT(*) FROM employees WHERE telegram_chat_id IS NOT NULL AND telegram_chat_id != ''")->fetchColumn();
        echo '<div class="card"><h3 class="ok">🗄️ قاعدة البيانات: متصلة</h3><p>المشتركون في البوت: ' . $cnt . '</p></div>';
    } catch (Exception $e) {
        echo '<div class="card"><h3 class="err">❌ قاعدة البيانات: ' . $e->getMessage() . '</h3></div>';
    }
    
    echo '<div style="text-align:center;margin-top:20px;color:#666;font-size:13px">البوت يعمل بوضع Long-Polling. لا يفتح من المتصفح.</div>';
    echo '</body></html>';
    exit;
}

// --- Bootstrap (CLI only below) ---
if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__, 2));
}
require_once APP_ROOT . '/config/env.php';
if (!function_exists('mmc_ssl_verify')) {
    function mmc_ssl_verify() {
        $v = strtolower((string)(defined('TELEGRAM_SSL_VERIFY') ? TELEGRAM_SSL_VERIFY : (getenv('TELEGRAM_SSL_VERIFY') ?: 'true')));
        return !in_array($v, ['0', 'false', 'off', 'no'], true);
    }
}

// --- PID file lock to prevent multiple instances (HTTP 409 conflict) ---
$pidFile = __DIR__ . '/polling_bot.pid';
if (file_exists($pidFile)) {
    $oldPid = trim(file_get_contents($pidFile));
    if ($oldPid && function_exists('posix_kill')) {
        if (posix_kill((int)$oldPid, 0)) {
            die("[" . date('Y-m-d H:i:s') . "] Another instance (PID $oldPid) is already running.\n");
        }
    } elseif ($oldPid) {
        // Windows fallback: check if process exists via tasklist
        $out = [];
        exec("tasklist /fi \"PID eq $oldPid\" /fo csv 2>nul", $out);
        if (count($out) > 1 && strpos(implode('', $out), 'php') !== false) {
            die("[" . date('Y-m-d H:i:s') . "] Another instance (PID $oldPid) is already running.\n");
        }
    }
    // Stale PID file
}
file_put_contents($pidFile, getmypid());
register_shutdown_function(function() use ($pidFile) { @unlink($pidFile); });

$dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
];
try {
    $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
} catch (PDOException $e) {
    echo '[' . date('Y-m-d H:i:s') . "] DB Error: " . $e->getMessage() . PHP_EOL;
    exit(1);
}

    $aiConfig = @include __DIR__ . '/config.php';
    $botToken = (string)($aiConfig['messaging']['telegram']['token'] ?? '');
    if ($botToken === '') {
        echo "[" . date('Y-m-d H:i:s') . "] ERROR: bot_telegram_token is empty in system_settings\n";
        exit(1);
    }
$apiBase = defined('TELEGRAM_API_BASE') ? TELEGRAM_API_BASE : (getenv('TELEGRAM_API_BASE') ?: 'https://api.telegram.org');
$apiUrl = rtrim($apiBase, '/') . "/bot{$botToken}";

require_once __DIR__ . '/bot_functions.php';
require_once __DIR__ . '/booking.php';

// --- Verify bot token with getMe ---
$ch = curl_init($apiUrl . '/getMe');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 10,
    CURLOPT_SSL_VERIFYPEER => mmc_ssl_verify(), CURLOPT_SSL_VERIFYHOST => (mmc_ssl_verify() ? 2 : 0),
]);
$meResp = curl_exec($ch);
$meHttp = curl_getinfo($ch, CURLINFO_HTTP_CODE);
if ($meHttp !== 200) {
        echo "[" . date('Y-m-d H:i:s') . "] ERROR: Invalid bot token! Check bot_telegram_token in system_settings" . PHP_EOL;
    exit(1);
}
$meData = json_decode($meResp, true);
echo "[" . date('Y-m-d H:i:s') . "] Bot @" . ($meData['result']['username'] ?? '?') . " authenticated." . PHP_EOL;

// Hybrid Fallback Mode: لا تحذف webhook، فقط اقرأ التحديثات
// webhook هو الأساس، polling يعمل كشبكة أمان للتحديثات الفائتة
echo "[" . date('Y-m-d H:i:s') . "] Hybrid mode: webhook active + polling fallback" . PHP_EOL;
// Periodic cleanup counters

// --- Rotate logs if too large (>5MB) ---
$logFile = __DIR__ . '/polling_log.txt';
if (file_exists($logFile) && filesize($logFile) > 5 * 1024 * 1024) {
    $backup = $logFile . '.' . date('Ymd-His') . '.bak';
    rename($logFile, $backup);
}

$cleanupCounter = 0;

// --- Hybrid Fallback Polling Loop ---
// الفرق عن الوضع العادي: timeout=60 (أطول)، بدون حذف webhook
$offset = 0;
$maxRetries = 5;

echo "[" . date('Y-m-d H:i:s') . "] Polling bot started. Waiting for messages..." . PHP_EOL;
echo "[" . date('Y-m-d H:i:s') . "] Send /start to @" . ($meData['result']['username'] ?? 'the bot') . " on Telegram" . PHP_EOL;
file_put_contents($logFile, '[' . date('Y-m-d H:i:s') . "] Polling bot started\n", FILE_APPEND);

while (true) {
    try {
        $url = $apiUrl . "/getUpdates?offset={$offset}&timeout=60&limit=100";
        $ch = curl_init($url);
        $resolveIp = defined('TELEGRAM_RESOLVE_IP') ? TELEGRAM_RESOLVE_IP : (getenv('TELEGRAM_RESOLVE_IP') ?: '');
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 65,
            CURLOPT_SSL_VERIFYPEER => mmc_ssl_verify(), CURLOPT_SSL_VERIFYHOST => (mmc_ssl_verify() ? 2 : 0),
        ];
        if (!empty($resolveIp)) {
            $opts[CURLOPT_RESOLVE] = ["api.telegram.org:443:{$resolveIp}"];
        }
        curl_setopt_array($ch, $opts);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);

        if ($curlError) {
            throw new Exception("cURL error: {$curlError}");
        }

        if ($httpCode === 409) {
            $raw = json_decode($response, true);
            $desc = $raw['description'] ?? 'HTTP 409 Conflict';
            throw new Exception("HTTP 409 Conflict: {$desc}");
        }
        if ($httpCode !== 200) {
            throw new Exception("HTTP {$httpCode}: {$response}");
        }

        $data = json_decode($response, true);

        if (!$data || !isset($data['ok']) || !$data['ok']) {
            $desc = $data['description'] ?? 'unknown error';
            throw new Exception("API error: {$desc}");
        }

        $updates = $data['result'] ?? [];

        foreach ($updates as $update) {
            $updateId = $update['update_id'] ?? 0;
            if ($updateId >= $offset) {
                $offset = $updateId + 1;
            }

            try {
                processUpdate($pdo, $update);
            } catch (Exception $e) {
                $errMsg = '[' . date('Y-m-d H:i:s') . "] Error processing update {$updateId}: " . $e->getMessage() . PHP_EOL;
                echo $errMsg;
                file_put_contents($logFile, $errMsg, FILE_APPEND);
            }
        }

        if (empty($updates)) {
            $logMsg = "[" . date('Y-m-d H:i:s') . "] No updates (offset={$offset})" . PHP_EOL;
            echo $logMsg;
        } else {
            $logMsg = "[" . date('Y-m-d H:i:s') . "] Processed " . count($updates) . " updates (offset={$offset})" . PHP_EOL;
            echo $logMsg;
            file_put_contents($logFile, $logMsg, FILE_APPEND);
            // حفظ offset في قاعدة البيانات (اتساق مع telegram_polling.php ومنع تكرار المعالجة بعد إعادة التشغيل)
            try {
                $pdo->prepare("UPDATE system_settings SET setting_value = ?, updated_at = NOW() WHERE setting_key = 'bot_poll_offset'")
                    ->execute([(string)$offset]);
            } catch (Exception $e) {
                file_put_contents($logFile, '[' . date('Y-m-d H:i:s') . "] Offset save failed: " . $e->getMessage() . PHP_EOL, FILE_APPEND);
            }
        }

        $maxRetries = 5;

        // Periodic cleanup (~200 loops ≈ every 2 hours)
        $cleanupCounter++;
        if ($cleanupCounter >= 200) {
            $cleanupCounter = 0;
            try {
                cleanupStaleSessions($pdo);
            } catch (Exception $e) {
                file_put_contents($logFile, '[' . date('Y-m-d H:i:s') . "] Cleanup error: " . $e->getMessage() . PHP_EOL, FILE_APPEND);
            }
        }

    } catch (Exception $e) {
        $errMsg = '[' . date('Y-m-d H:i:s') . "] Polling error: " . $e->getMessage() . PHP_EOL;
        echo $errMsg;
        file_put_contents($logFile, $errMsg, FILE_APPEND);

        $maxRetries--;
        if ($maxRetries <= 0) {
            echo "[" . date('Y-m-d H:i:s') . "] Too many errors, restarting in 10 seconds..." . PHP_EOL;
            sleep(10);
            $maxRetries = 5;
        } else {
            sleep(3);
        }
    }
}
