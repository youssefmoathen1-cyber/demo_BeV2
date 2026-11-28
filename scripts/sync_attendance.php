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

require_once __DIR__ . '/../pages/employees/zk/zk_device.php';
require_once __DIR__ . '/../includes/TelegramNotifier.php';
require_once __DIR__ . '/../includes/shift_helper.php';

$notifier = new TelegramNotifier($pdo);

$stmt = $pdo->query("SELECT * FROM devices WHERE status = 'active'");
$devices = $stmt->fetchAll();

if (empty($devices)) {
    echo '[' . date('Y-m-d H:i:s') . '] No active devices found.' . PHP_EOL;
    exit(0);
}

$stmt = $pdo->query("SELECT id, device_user_id, first_name, last_name FROM employees WHERE device_user_id IS NOT NULL AND device_user_id != '' AND deleted_at IS NULL");
$empMap = [];
$empNames = [];
foreach ($stmt as $r) {
    $uid = trim($r['device_user_id']);
    $empMap[$uid] = $r['id'];
    $empNames[$r['id']] = $r['first_name'] . ' ' . $r['last_name'];
}

$totalInserted = 0;
$totalDevices = 0;

foreach ($devices as $device) {
    echo '[' . date('Y-m-d H:i:s') . '] Connecting to ' . $device['device_name'] . ' (' . $device['device_ip'] . ')... ';

    $zk = new ZKDevice($device['device_ip'], $device['device_port'] ?: 4370);

    if (!$zk->connect()) {
        echo "FAILED (connection failed)\n";
        continue;
    }

    $logs = $zk->getAttendanceLogs();
    $zk->disconnect();

    if ($logs === false || empty($logs)) {
        echo "OK (no new logs)\n";
        $totalDevices++;
        continue;
    }

    $inserted = 0;
    $today = date('Y-m-d');
    $processedToday = [];

    foreach ($logs as $log) {
        $uid = trim($log['user_id']);
        if (!isset($empMap[$uid])) continue;

        $empId = $empMap[$uid];
        $logDate = substr($log['datetime'], 0, 10);

        if ($logDate < date('Y-m-d', strtotime('-30 days'))) continue;

        $stmt = $pdo->prepare("SELECT id FROM attendance WHERE employee_id = ? AND work_date = ? AND check_in = ?");
        $stmt->execute([$empId, $logDate, $log['datetime']]);
        if ($stmt->fetch()) continue;

        $stmt = $pdo->prepare("SELECT id, check_in, check_out FROM attendance WHERE employee_id = ? AND work_date = ? ORDER BY id DESC LIMIT 1");
        $stmt->execute([$empId, $logDate]);
        $existing = $stmt->fetch();

        if (!$existing) {
            // Determine status based on shift (check if late)
            $shift = getEmployeeShift($pdo, $empId, $logDate);
            $status = 'present';
            if ($shift) {
                $shiftStartTs = strtotime($logDate . ' ' . $shift['start_time']);
                $checkInTs = strtotime($log['datetime']);
                $graceMinutes = 15;
                if ($checkInTs > ($shiftStartTs + $graceMinutes * 60)) {
                    $status = 'late';
                }
            }

            $stmt = $pdo->prepare("INSERT INTO attendance (employee_id, work_date, check_in, status) VALUES (?, ?, ?, ?)");
            $stmt->execute([$empId, $logDate, $log['datetime'], $status]);
            $inserted++;
            $processedToday[$empId] = ['check_in' => $log['datetime'], 'check_out' => null];
        } elseif ($existing['check_in'] && !$existing['check_out'] && $log['datetime'] > $existing['check_in']) {
            $stmt = $pdo->prepare("UPDATE attendance SET check_out = ? WHERE id = ?");
            $stmt->execute([$log['datetime'], $existing['id']]);
            $inserted++;

            // Calculate shift-based hours
            $shift = getEmployeeShift($pdo, $empId, $logDate);
            if ($shift) {
                $calc = calculateShiftHours($existing['check_in'], $log['datetime'], $shift);
                $totalHours = $calc['total_hours'];
                $overtime = $calc['overtime_hours'];
                $whStatus = ($calc['is_late'] ? 'LATE' : 'PRESENT');
            } else {
                $totalHours = round((strtotime($log['datetime']) - strtotime($existing['check_in'])) / 3600, 2);
                $overtime = max(0, $totalHours - 8);
                $whStatus = 'PRESENT';
            }

            $stmt = $pdo->prepare("INSERT INTO attachments (attachment_uuid, source_type, source_id, employee_id, work_date, check_in, check_out, total_hours, overtime_hours, status, file_name, file_path) VALUES (UUID(), 'WORK_HOURS', ?, ?, ?, ?, ?, ?, ?, ?, '', '') ON DUPLICATE KEY UPDATE check_in=VALUES(check_in), check_out=VALUES(check_out), total_hours=VALUES(total_hours), overtime_hours=VALUES(overtime_hours), status=VALUES(status)");
            $stmt->execute([$empId, $empId, $logDate, $existing['check_in'], $log['datetime'], $totalHours, $overtime, $whStatus]);

            $processedToday[$empId] = ['check_in' => $existing['check_in'], 'check_out' => $log['datetime']];
        }
    }

    $pdo->prepare("UPDATE devices SET last_sync = NOW() WHERE id = ?")->execute([$device['id']]);

    echo "OK ({$inserted} new records)\n";
    $totalInserted += $inserted;
    $totalDevices++;
}

// Check for anomalies based on shift
$today = date('Y-m-d');

$stmt = $pdo->prepare("
    SELECT a.*, e.first_name, e.last_name, e.telegram_chat_id, e.id as emp_id
    FROM attendance a
    JOIN employees e ON a.employee_id = e.id
    WHERE a.work_date = ? AND a.check_in IS NOT NULL
    AND a.check_out IS NULL
");
$stmt->execute([$today]);
$anomalies = $stmt->fetchAll();

foreach ($anomalies as $a) {
    $empName = $a['first_name'] . ' ' . $a['last_name'];
    $checkInTime = date('H:i', strtotime($a['check_in']));

    echo "[" . date('Y-m-d H:i:s') . "] WARNING: {$empName} checked in at {$checkInTime} but no check-out.\n";
    $notifier->notifyMissingCheckOut($empName, $checkInTime, $today);

    if (!empty($a['telegram_chat_id'])) {
        $notifier->notifyIncompleteAttendance($empName, $a['telegram_chat_id'], $today, date('H:i', strtotime($a['check_in'])), null);
    }

    // Check if late based on shift
    $shift = getEmployeeShift($pdo, $a['emp_id'], $today);
    if ($shift) {
        $shiftStartTs = strtotime($today . ' ' . $shift['start_time']);
        $checkInTs = strtotime($a['check_in']);
        $graceMinutes = 15;
        if ($checkInTs > ($shiftStartTs + $graceMinutes * 60)) {
            echo "[" . date('Y-m-d H:i:s') . "] WARNING: {$empName} late check-in at {$checkInTime} (shift starts {$shift['start_time']}).\n";
            $notifier->notifyLateCheckIn($empName, $checkInTime, $today);
        }
    } else {
        // Fallback: hardcoded 4 PM
        $fourPM = $today . ' 16:00:00';
        if (strtotime($a['check_in']) >= strtotime($fourPM)) {
            echo "[" . date('Y-m-d H:i:s') . "] WARNING: {$empName} late check-in at {$checkInTime}.\n";
            $notifier->notifyLateCheckIn($empName, $checkInTime, $today);
        }
    }
}

echo '[' . date('Y-m-d H:i:s') . "] Sync complete: {$totalDevices} devices, {$totalInserted} new records.\n";
