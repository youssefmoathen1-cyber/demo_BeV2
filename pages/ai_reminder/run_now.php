<?php
if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['user_id'])) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

define('REMINDER_RETURN_JSON', true);
header('Content-Type: application/json');

// Capture log lines already in file before running
$logFile = __DIR__ . '/reminder_log.txt';
$beforeLines = file_exists($logFile) ? count(file($logFile)) : 0;

require_once __DIR__ . '/send_reminders.php';

// Read new log lines added during this run
$afterLines = file_exists($logFile) ? file($logFile) : [];
$newLines = array_slice($afterLines, $beforeLines);

$sent = 0;
$failed = 0;
foreach ($newLines as $line) {
    if (str_contains($line, '✅') || str_contains($line, 'نجاح')) $sent++;
    if (str_contains($line, '❌') || str_contains($line, 'فشل')) $failed++;
}

echo json_encode([
    'success' => true,
    'sent' => $sent,
    'failed' => $failed,
    'message' => "تم التشغيل: $sent رسالة ناجحة، $failed فاشلة"
]);
