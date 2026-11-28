<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../employees/zk/zk_device.php';

$deviceId = $_POST['device_id'] ?? null;
$dateFrom = $_POST['date_from'] ?? null;
$dateTo = $_POST['date_to'] ?? null;

if (!$deviceId || !$dateFrom || !$dateTo) {
    echo json_encode(['success' => false, 'message' => 'جميع الحقول مطلوبة']);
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

// Ensure temp_attendance table exists
$pdo->exec("CREATE TABLE IF NOT EXISTS temp_attendance (
    id INT AUTO_INCREMENT PRIMARY KEY,
    device_user_id VARCHAR(20) NOT NULL,
    attendance_datetime DATETIME NOT NULL,
    status VARCHAR(20) DEFAULT '',
    device_id INT DEFAULT NULL,
    is_edited TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_device_user_date (device_user_id, attendance_datetime)
)");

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
    echo json_encode(['success' => true, 'message' => 'تم الاتصال. لا توجد تسجيلات على الجهاز.', 'count' => 0, 'device' => $device['device_name']]);
    exit;
}

$dateFromTs = strtotime($dateFrom . ' 00:00:00');
$dateToTs = strtotime($dateTo . ' 23:59:59');

$inserted = 0;
$records = [];

$checkStmt = $pdo->prepare("SELECT COUNT(*) FROM temp_attendance WHERE device_user_id = ? AND attendance_datetime = ?");
$insertStmt = $pdo->prepare("INSERT INTO temp_attendance (device_user_id, attendance_datetime, status, device_id) VALUES (?, ?, ?, ?)");

foreach ($logs as $log) {
    $logTimestamp = strtotime($log['datetime']);

    if ($logTimestamp < $dateFromTs || $logTimestamp > $dateToTs) continue;

    $uid = trim($log['user_id']);
    $logDateTime = $log['datetime'];
    $status = $log['status'] ?? '';

    $checkStmt->execute([$uid, $logDateTime]);
    if ($checkStmt->fetchColumn() > 0) continue;

    $insertStmt->execute([$uid, $logDateTime, $status, $deviceId]);
    $records[] = ['device_user_id' => $uid, 'datetime' => $logDateTime];
    $inserted++;
}

// Get employee names for matched device_user_ids
$empStmt = $pdo->query("SELECT device_user_id, CONCAT(first_name, ' ', last_name) as name FROM employees WHERE device_user_id IS NOT NULL AND device_user_id != '' AND deleted_at IS NULL");
$empMap = [];
foreach ($empStmt as $r) { $empMap[$r['device_user_id']] = $r['name']; }

// Attach employee name to each record
foreach ($records as &$rec) {
    $rec['employee_name'] = $empMap[$rec['device_user_id']] ?? '(غير معروف)';
}
unset($rec);

echo json_encode([
    'success' => true,
    'message' => "تم جلب {$inserted} سجل جديد من جهاز {$device['device_name']} للمدة {$dateFrom} → {$dateTo}",
    'count' => $inserted,
    'records' => $records,
    'device' => $device['device_name'],
]);
