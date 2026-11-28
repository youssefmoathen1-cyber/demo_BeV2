<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../zk/zk_device.php';

$deviceId = $_POST['device_id'] ?? $_GET['device_id'] ?? null;
if (!$deviceId) {
    echo json_encode(['success' => false, 'message' => 'معرف الجهاز مطلوب']);
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM devices WHERE id = ? AND status = 'active'");
$stmt->execute([$deviceId]);
$device = $stmt->fetch();

if (!$device) {
    echo json_encode(['success' => false, 'message' => 'الجهاز غير موجود أو غير نشط']);
    exit;
}

date_default_timezone_set('Asia/Damascus');

$zk = new ZKDevice($device['device_ip'], $device['device_port'] ?: 4370);

if (!$zk->connect()) {
    echo json_encode(['success' => false, 'message' => 'فشل الاتصال بالجهاز ' . $device['device_name']]);
    exit;
}

$logs = $zk->getAttendanceLogs();
$zk->disconnect();

if ($logs === false || empty($logs)) {
    echo json_encode(['success' => true, 'message' => 'تم الاتصال. لا توجد تسجيلات جديدة.', 'count' => 0]);
    exit;
}

// Fetch all employees with device_user_id
$stmt = $pdo->query("SELECT id, device_user_id FROM employees WHERE device_user_id IS NOT NULL AND device_user_id != '' AND deleted_at IS NULL");
$empMap = [];
foreach ($stmt as $r) {
    $empMap[trim($r['device_user_id'])] = $r['id'];
}

$inserted = 0;
$today = date('Y-m-d');

foreach ($logs as $log) {
    $uid = trim($log['user_id']);
    if (!isset($empMap[$uid])) continue;

    $empId = $empMap[$uid];
    $logDate = substr($log['datetime'], 0, 10);
    $logTime = substr($log['datetime'], 11);

    // Ignore old records (more than 30 days ago)
    if ($logDate < date('Y-m-d', strtotime('-30 days'))) continue;

    // Check if this exact log already exists in attendance
    $stmt = $pdo->prepare("SELECT id FROM attendance WHERE employee_id = ? AND work_date = ? AND check_in = ?");
    $stmt->execute([$empId, $logDate, $log['datetime']]);
    if ($stmt->fetch()) continue;

    // Check if there's already a record for this date
    $stmt = $pdo->prepare("SELECT id, check_in, check_out FROM attendance WHERE employee_id = ? AND work_date = ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$empId, $logDate]);
    $existing = $stmt->fetch();

    if (!$existing) {
        // First record of the day → check_in
        $stmt = $pdo->prepare("INSERT INTO attendance (employee_id, work_date, check_in, status) VALUES (?, ?, ?, 'present')");
        $stmt->execute([$empId, $logDate, $log['datetime']]);
        $inserted++;
    } elseif ($existing['check_in'] && !$existing['check_out'] && $log['datetime'] > $existing['check_in']) {
        // Has check_in but no check_out and new time is later → check_out
        $stmt = $pdo->prepare("UPDATE attendance SET check_out = ? WHERE id = ?");
        $stmt->execute([$log['datetime'], $existing['id']]);
        $inserted++;

        // Also update attachments (employee_work_hours migrated)
        $checkIn = strtotime($existing['check_in']);
        $checkOut = strtotime($log['datetime']);
        $totalHours = round(($checkOut - $checkIn) / 3600, 2);
        $overtime = max(0, $totalHours - 8);

        $stmt = $pdo->prepare("INSERT INTO attachments (attachment_uuid, source_type, source_id, employee_id, work_date, check_in, check_out, total_hours, overtime_hours, status, file_name, file_path) VALUES (UUID(), 'WORK_HOURS', ?, ?, ?, ?, ?, ?, ?, 'PRESENT', '', '') ON DUPLICATE KEY UPDATE source_type='WORK_HOURS', source_id=VALUES(source_id), check_in=VALUES(check_in), check_out=VALUES(check_out), total_hours=VALUES(total_hours), overtime_hours=VALUES(overtime_hours), status=VALUES(status)");
        $stmt->execute([$empId, $empId, $logDate, $existing['check_in'], $log['datetime'], $totalHours, $overtime]);
    } elseif ($existing['check_in'] && $existing['check_out']) {
        // Already has both check_in and check_out for today - record as note
        // Could add as additional record or skip
        continue;
    }
}

// Update last_sync
$stmt = $pdo->prepare("UPDATE devices SET last_sync = NOW() WHERE id = ?");
$stmt->execute([$deviceId]);

echo json_encode([
    'success' => true,
    'message' => "تمت المزامنة بنجاح مع {$device['device_name']}",
    'count' => $inserted,
    'device' => $device['device_name'],
]);
