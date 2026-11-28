<?php
/**
 * المراقبة المالية — مشغّل CLI
 * الاستخدام:
 *   php scripts/financial_monitor.php [--quick] [--no-notify] [--notify-critical] [--json]
 *   --quick           قواعد الحرجة فقط (القيود، سندات الصرف)
 *   --no-notify       منع إرسال تليجرام
 *   --notify-critical إرسال موجز فقط عند وجود نتائج حرجة (يتجاوز تعطيل الإرسال العام)
 *   --json            إخراج JSON بدل النص
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("نفذ عبر CLI فقط\n");
}

define('APP_ROOT', dirname(__DIR__));
require_once APP_ROOT . '/config/env.php';

$dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
$pdo = new PDO($dsn, DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
require_once APP_ROOT . '/includes/helpers.php';
require_once APP_ROOT . '/includes/FinancialMonitorService.php';

$quick = false; $noNotify = false; $criticalOnly = false; $asJson = false;
foreach ($argv ?? [] as $arg) {
    if ($arg === '--quick') $quick = true;
    if ($arg === '--no-notify') $noNotify = true;
    if ($arg === '--notify-critical') $criticalOnly = true;
    if ($arg === '--json') $asJson = true;
}

try {
    $run = mmcMonitorRun($pdo, $quick ? 'QUICK' : 'FULL', 0, $quick);
    $notify = null;
    if (!$noNotify) {
        if ($criticalOnly) {
            // وضع التنبيه الحرج فقط: لا يُرسل إلا إذا وُجدت نتيجة حرجة
            if ((int)($run['counts']['CRITICAL'] ?? 0) > 0) {
                $notify = mmcMonitorNotify($pdo, $run, true);
            } else {
                $notify = ['sent' => 0, 'skipped' => true, 'reason' => 'لا توجد نتائج حرجة'];
            }
        } else {
            $notify = mmcMonitorNotify($pdo, $run, false);
        }
    }
    $run['notification'] = $notify;

    if ($asJson) {
        echo json_encode($run, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
    } else {
        $c = $run['counts'];
        echo '[' . date('Y-m-d H:i:s') . '] تشغيل #' . $run['run_id']
            . ' (' . ($quick ? 'QUICK' : 'FULL') . ') — ' . $run['total'] . ' نتيجة'
            . ' [حرجة ' . $c['CRITICAL'] . ' | عالية ' . $c['HIGH'] . ' | متوسطة ' . $c['WARN'] . ' | معلومات ' . $c['INFO'] . ']'
            . ($run['baseline'] ? ' (خط الأساس)' : '') . PHP_EOL;
        if ($notify !== null) {
            echo '  إرسال تليجرام: ' . ($notify['sent'] ?? 0) . '/' . ($notify['recipients'] ?? 0)
                . (isset($notify['skipped']) ? ' (مُتخطى: ' . ($notify['reason'] ?? 'مُعطّل') . ')' : '') . PHP_EOL;
        }
    }
    exit(0);
} catch (Throwable $e) {
    $msg = '[' . date('Y-m-d H:i:s') . '] فشل المراقبة: ' . get_class($e) . ': ' . $e->getMessage() . PHP_EOL;
    fwrite(STDERR, $msg);
    error_log('financial_monitor: ' . $e->getMessage());
    exit(1);
}
