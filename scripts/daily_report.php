<?php
/**
 * Daily Appointment Report
 * يُشغّل عبر Task Scheduler يومياً الساعة 23:30
 * بديل عن generate_daily_report() في Python
 *
 * التشغيل: php scripts/daily_report.php
 */
define('APP_ROOT', dirname(__DIR__));
require_once APP_ROOT . '/config/env.php';

$dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
$pdo = new PDO($dsn, DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$today = date('Y-m-d');
$logFile = APP_ROOT . '/logs/daily_report.log';
if (!is_dir(dirname($logFile))) mkdir(dirname($logFile), 0775, true);

try {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) as total,
               SUM(CASE WHEN status = 'COMPLETED' THEN 1 ELSE 0 END) as completed,
               SUM(CASE WHEN status = 'CANCELLED' THEN 1 ELSE 0 END) as cancelled,
               SUM(CASE WHEN status = 'NO_SHOW' THEN 1 ELSE 0 END) as no_show
        FROM appointments WHERE appointment_date = ?
    ");
    $stmt->execute([$today]);
    $stats = $stmt->fetch();

    $msg = "[" . date('Y-m-d H:i:s') . "] تقرير يومي {$today}:\n"
         . "  إجمالي المواعيد: {$stats['total']}\n"
         . "  منجز: {$stats['completed']}\n"
         . "  ملغي: {$stats['cancelled']}\n"
         . "  عدم حضور: {$stats['no_show']}\n";

    file_put_contents($logFile, $msg, FILE_APPEND);
    echo $msg;

} catch (Exception $e) {
    $err = "[" . date('Y-m-d H:i:s') . "] خطأ: " . $e->getMessage() . "\n";
    file_put_contents($logFile, $err, FILE_APPEND);
    echo $err;
    exit(1);
}