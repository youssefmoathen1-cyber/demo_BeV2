<?php
/**
 * telegram_diag.php — تشخيص حظر Telegram على الاستضافة
 * ارفعه وافتحه من المتصفح: /pages/ai_reminder/telegram_diag.php
 * (اختياري) مرّر التوكن عبر: ?token=123456:ABCdef...
 */
header('Content-Type: text/html; charset=utf-8');
echo "<!DOCTYPE html><html dir=rtl><head><meta charset=utf-8></head><body><pre style='font-family:monospace;direction:ltr;text-align:left;background:#0f172a;color:#e2e8f0;padding:20px'>";

// --- تحميل التوكن ---
$token = '';
$cfgPath = __DIR__ . '/config.php';
if (file_exists($cfgPath)) {
    $cfg = require $cfgPath;
    $token = $cfg['messaging']['telegram']['token'] ?? '';
}
if (empty($token) && isset($_GET['token'])) {
    $token = preg_replace('/[^0-9A-Za-z:_\\-]/', '', (string)$_GET['token']);
}
$ep = $token ? "/bot{$token}/getMe" : '';

function curlTest($url, $timeout = 12) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_HEADER         => false,
    ]);
    $t0  = microtime(true);
    $body = curl_exec($ch);
    $ms  = round((microtime(true) - $t0) * 1000);
    $err = curl_error($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    return ['http' => $http, 'err' => $err, 'ms' => $ms, 'body' => substr((string)$body, 0, 160)];
}

function dnsIP($host) {
    $ip = gethostbyname($host);
    return ($ip === $host) ? false : $ip;
}

echo "===== 1) تحليل DNS =====\n";
$ipTg = dnsIP('api.telegram.org');
$ipGl = dnsIP('www.google.com');
echo "api.telegram.org  -> IP: " . ($ipTg ?: 'فشل (NXDOMAIN / sinkhole)') . "\n";
echo "www.google.com     -> IP: " . ($ipGl ?: 'فشل') . "  (مرجع للخروج العام)\n\n";

echo "===== 2) اتصال عادي بـ api.telegram.org (عبر DNS) =====\n";
if ($ep) {
    $r = curlTest("https://api.telegram.org{$ep}");
    echo "HTTP={$r['http']} | err={$r['err']} | ms={$r['ms']}\n{$r['body']}\n";
} else {
    echo "لا يوجد توكن — مرّره عبر ?token=\n";
}
echo "\n";

echo "===== 3) اتصال بـ IP المباشر 149.154.167.220:443 (تجاوز DNS) =====\n";
if ($ep) {
    $r = curlTest("https://149.154.167.220:443{$ep}");
    echo "HTTP={$r['http']} | err={$r['err']} | ms={$r['ms']}\n{$r['body']}\n";
} else {
    echo "لا يوجد توكن\n";
}
echo "\n";

echo "===== 4) اتصال بمرجع خارجي (www.google.com) =====\n";
$r = curlTest("https://www.google.com", 12);
echo "HTTP={$r['http']} | err={$r['err']} | ms={$r['ms']}\n\n";

echo "===== الاستنتاج =====\n";
if ($ipTg === false) {
    echo "- DNS لـ api.telegram.org غير محلول (sinkhole / حظر على مستوى DNS).\n";
}
if (stripos($r['err'] ?? '', 'Could not resolve') !== false) {
    echo "- تأكيد: الخطأ متعلق بتحليل الاسم (DNS).\n";
}
if (!empty($r['err']) && $r['http'] == 0) {
    // connect to google failed entirely
    echo "- فشل الاتصال بـ google أيضًا: لا يوجد خروج إنترنت عام من الاستضافة.\n";
} else {
    echo "- الاتصال بـ google نجح لكن تليجرام فشل => تليجرام محظور تحديدًا (وليس انقطاع إنترنت عام).\n";
}
echo "</pre></body></html>";
