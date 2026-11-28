<?php

date_default_timezone_set('Asia/Damascus');

require_once __DIR__ . '/../config/env.php';

$dbConfig = [
    'host' => 'localhost',
    'name' => 'MMC_DB',
    'user' => 'root',
    'pass' => '',
    'charset' => 'utf8mb4',
];

try {
    $pdo = new PDO(
        "mysql:host={$dbConfig['host']};dbname={$dbConfig['name']};charset={$dbConfig['charset']}",
        $dbConfig['user'], $dbConfig['pass'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
} catch (Exception $e) {
    echo '[' . date('Y-m-d H:i:s') . '] DB Error: ' . $e->getMessage() . PHP_EOL;
    exit(1);
}

require_once __DIR__ . '/../includes/TelegramNotifier.php';

$notifier = new TelegramNotifier($pdo);

$firstDay = date('Y-m-01');
$lastDay = date('Y-m-t');
$month = date('Y-m');

// Stats
$stmt = $pdo->query("
    SELECT 
        COUNT(DISTINCT a.employee_id) as total_employees,
        COALESCE(SUM(CASE WHEN a.status = 'present' OR a.status = 'late' THEN 1 ELSE 0 END), 0) as total_present,
        COALESCE(SUM(CASE WHEN a.status = 'absent' THEN 1 ELSE 0 END), 0) as total_absent,
        COALESCE(SUM(CASE WHEN a.status = 'late' THEN 1 ELSE 0 END), 0) as total_late,
        COALESCE(SUM(wh.total_hours), 0) as total_hours,
        COALESCE(SUM(wh.overtime_hours), 0) as total_overtime
    FROM attachments wh
    JOIN attendance a ON wh.employee_id = a.employee_id AND wh.work_date = a.work_date
    WHERE wh.source_type = 'WORK_HOURS' AND wh.work_date BETWEEN '$firstDay' AND '$lastDay'
");
$stats = $stmt->fetch();

$stats['total_employees'] = $pdo->query("
    SELECT COUNT(*) FROM employees 
    WHERE deleted_at IS NULL AND employee_type NOT IN ('DOCTOR')
    AND id IN (SELECT DISTINCT employee_id FROM attendance WHERE work_date BETWEEN '$firstDay' AND '$lastDay')
")->fetchColumn();

// Incomplete records
$stmt = $pdo->query("
    SELECT a.*, e.first_name, e.last_name
    FROM attendance a
    JOIN employees e ON a.employee_id = e.id
    WHERE a.work_date BETWEEN '$firstDay' AND '$lastDay'
    AND (
        (a.check_in IS NOT NULL AND a.check_out IS NULL)
        OR (a.check_in IS NULL AND a.check_out IS NOT NULL)
    )
    ORDER BY a.work_date DESC
");
$incomplete = $stmt->fetchAll();

echo '[' . date('Y-m-d H:i:s') . "] Sending weekly attendance report for {$month}...\n";
$notifier->sendWeeklyAttendanceReport($month, $stats, $incomplete);
echo '[' . date('Y-m-d H:i:s') . "] Report sent.\n";
