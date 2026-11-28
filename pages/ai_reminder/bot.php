<?php
require_once dirname(__DIR__, 2) . '/config/env.php';
$config = require __DIR__ . '/config.php';
$token = $config['messaging']['telegram']['token'];
if (empty($token)) { echo "Token not set"; exit; }

$dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
$pdo = new PDO($dsn, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

require_once __DIR__ . '/bot_functions.php';
require_once __DIR__ . '/booking.php';

header('Content-Type: text/html; charset=utf-8');
$apiBase = defined('TELEGRAM_API_BASE') ? TELEGRAM_API_BASE : (getenv('TELEGRAM_API_BASE') ?: 'https://api.telegram.org');
$api = rtrim($apiBase, '/') . "/bot{$token}";
$offsetFile = __DIR__ . '/offset.txt';
$offset = file_exists($offsetFile) ? (int)file_get_contents($offsetFile) : 0;

// حارس الدايمون: إذا كان polling_bot.php يعمل (cron) فلا نستطلع من المتصفح — getUpdates من مكانين يُرجع 409
$daemonActive = false;
$pidFile = __DIR__ . '/polling_bot.pid';
if (is_file($pidFile)) {
    $oldPid = (int) trim((string) file_get_contents($pidFile));
    if ($oldPid > 0) {
        if (function_exists('exec')) {
            $out = [];
            $rc = 0;
            exec("ps -p {$oldPid} -o pid= 2>/dev/null", $out, $rc);
            $daemonActive = $rc === 0 && (int) trim((string) ($out[0] ?? '')) === $oldPid;
        } elseif (function_exists('posix_kill')) {
            if (@posix_kill($oldPid, 0)) {
                $daemonActive = true;
            } else {
                $daemonActive = posix_get_last_error() === 1; // EPERM: العملية موجودة
            }
        }
    }
}

$updates = [];
if (!$daemonActive) {
$ch = curl_init("{$api}/getUpdates?offset={$offset}&timeout=15&limit=10");
$resolveIp = defined('TELEGRAM_RESOLVE_IP') ? TELEGRAM_RESOLVE_IP : (getenv('TELEGRAM_RESOLVE_IP') ?: '149.154.167.220');
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_SSL_VERIFYPEER => mmc_ssl_verify(), CURLOPT_SSL_VERIFYHOST => (mmc_ssl_verify() ? 2 : 0)]);
if (!empty($resolveIp)) {
    curl_setopt($ch, CURLOPT_RESOLVE, ["api.telegram.org:443:{$resolveIp}"]);
}
$res = curl_exec($ch);
$err = curl_error($ch);
$http = curl_getinfo($ch, CURLINFO_HTTP_CODE);

if (!$err && $http === 200) {
    $data = json_decode($res, true);
    if ($data && $data['ok']) {
        $updates = $data['result'] ?? [];
    }
}
}
foreach ($updates as $upd) {
    $uid = $upd['update_id'];
    $offset = $uid + 1;
    try {
        processUpdate($pdo, $upd);
    } catch (Exception $e) {
        error_log("Bot error {$uid}: " . $e->getMessage());
    }
}

file_put_contents($offsetFile, $offset);
?>
<!DOCTYPE html>
<html>
<head><meta charset="utf-8"><meta http-equiv="refresh" content="5">
<style>body{font-family:sans-serif;background:#0f172a;color:#e2e8f0;padding:20px;text-align:center}
.ok{color:#22c55e}.info{color:#60a5fa}.count{font-size:3rem;font-weight:700}.label{color:#64748b;font-size:.9rem}</style>
</head>
<body>
<div class="count <?php echo count($updates) > 0 ? 'ok' : 'info'; ?>"><?php echo count($updates); ?></div>
<div class="label">آخر تحديث</div>
<div style="margin-top:30px;font-size:12px;color:#475569">
البوت يعمل - يتم التحديث كل 5 ثوانٍ<br>
<?php echo date('Y-m-d H:i:s'); ?><br>
<?php if ($daemonActive): ?>
🛰️ وضع العرض فقط — الدايمون (polling_bot.php) يتولى الاستطلاع على الخادم.<br>
<?php else: ?>
لا تغلق هذه الصفحة<br>
<?php endif; ?>
</div>
</body>
</html>
