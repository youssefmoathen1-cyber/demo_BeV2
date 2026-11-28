<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../employees/zk/zk_device.php';
require_once __DIR__ . '/../../../includes/shift_helper.php';

$deviceId = $_POST['device_id'] ?? null;
$dateFrom = $_POST['date_from'] ?? null;
$dateTo = $_POST['date_to'] ?? null;

if (!$deviceId || !$dateFrom || !$dateTo) {
    echo json_encode(['success' => false, 'message' => 'جميع الحقول مطلوبة: الجهاز، تاريخ من، تاريخ إلى']);
    exit;
}

if ($dateFrom > $dateTo) {
    echo json_encode(['success' => false, 'message' => 'تاريخ البداية يجب أن يكون قبل تاريخ النهاية']);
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

if ($logs === false) {
    echo json_encode(['success' => false, 'message' => 'فشل قراءة سجلات الحضور من الجهاز']);
    exit;
}

if (empty($logs)) {
    echo json_encode(['success' => true, 'message' => 'تم الاتصال. لا توجد تسجيلات على الجهاز.', 'count' => 0]);
    exit;
}

// Fetch all employees with device_user_id
$stmt = $pdo->query("SELECT id, device_user_id FROM employees WHERE device_user_id IS NOT NULL AND device_user_id != '' AND deleted_at IS NULL");
$empMap = [];
foreach ($stmt as $r) {
    $empMap[trim($r['device_user_id'])] = $r['id'];
}

$inserted = 0;
$dateFromTs = strtotime($dateFrom . ' 00:00:00');
$dateToTs = strtotime($dateTo . ' 23:59:59');

// Track already-processed dates per employee to handle check_in/check_out logic
$processedDates = [];

foreach ($logs as $log) {
    $uid = trim($log['user_id']);
    if (!isset($empMap[$uid])) continue;

    $empId = $empMap[$uid];
    $logTimestamp = strtotime($log['datetime']);
    $logDate = date('Y-m-d', $logTimestamp);

    // Filter by requested date range
    if ($logTimestamp < $dateFromTs || $logTimestamp > $dateToTs) continue;

    $logDateTime = $log['datetime'];

    // Check if this exact log already exists in attendance
    $stmt = $pdo->prepare("SELECT id FROM attendance WHERE employee_id = ? AND work_date = ? AND check_in = ?");
    $stmt->execute([$empId, $logDate, $logDateTime]);
    if ($stmt->fetch()) continue;

    // Check if there's already a record for this date
    $stmt = $pdo->prepare("SELECT id, check_in, check_out FROM attendance WHERE employee_id = ? AND work_date = ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$empId, $logDate]);
    $existing = $stmt->fetch();

    if (!$existing) {
        // First record of the day → check_in
        $shift = getEmployeeShift($pdo, $empId, $logDate);
        $status = 'present';
        if ($shift) {
            $shiftStartTs = strtotime($logDate . ' ' . $shift['start_time']);
            $checkInTs = strtotime($logDateTime);
            $graceMinutes = 15;
            if ($checkInTs > ($shiftStartTs + $graceMinutes * 60)) {
                $status = 'late';
            }
        }
        $stmt = $pdo->prepare("INSERT INTO attendance (employee_id, work_date, check_in, status) VALUES (?, ?, ?, ?)");
        $stmt->execute([$empId, $logDate, $logDateTime, $status]);
        $inserted++;
    } elseif ($existing['check_in'] && !$existing['check_out'] && $logDateTime > $existing['check_in']) {
        // Has check_in but no check_out and new time is later → check_out
        $stmt = $pdo->prepare("UPDATE attendance SET check_out = ? WHERE id = ?");
        $stmt->execute([$logDateTime, $existing['id']]);
        $inserted++;

        // Calculate shift-based hours
        $shift = getEmployeeShift($pdo, $empId, $logDate);
        if ($shift) {
            $calc = calculateShiftHours($existing['check_in'], $logDateTime, $shift);
            $totalHours = $calc['total_hours'];
            $overtime = $calc['overtime_hours'];
            $whStatus = ($calc['is_late'] ? 'LATE' : 'PRESENT');
        } else {
            $checkInTime = strtotime($existing['check_in']);
            $checkOutTime = strtotime($logDateTime);
            $totalHours = round(($checkOutTime - $checkInTime) / 3600, 2);
            $overtime = max(0, $totalHours - 8);
            $whStatus = 'PRESENT';
        }

        $stmt = $pdo->prepare("INSERT INTO attachments (attachment_uuid, source_type, source_id, employee_id, work_date, check_in, check_out, total_hours, overtime_hours, status, file_name, file_path) VALUES (UUID(), 'WORK_HOURS', ?, ?, ?, ?, ?, ?, ?, ?, '', '') ON DUPLICATE KEY UPDATE check_in=VALUES(check_in), check_out=VALUES(check_out), total_hours=VALUES(total_hours), overtime_hours=VALUES(overtime_hours), status=VALUES(status)");
        $stmt->execute([$empId, $empId, $logDate, $existing['check_in'], $logDateTime, $totalHours, $overtime, $whStatus]);
    }
}

// Update last_sync
$stmt = $pdo->prepare("UPDATE devices SET last_sync = NOW() WHERE id = ?");
$stmt->execute([$deviceId]);

echo json_encode([
    'success' => true,
    'message' => "تمت المزامنة بنجاح مع {$device['device_name']} للمدة {$dateFrom} → {$dateTo}",
    'count' => $inserted,
    'device' => $device['device_name'],
]);
