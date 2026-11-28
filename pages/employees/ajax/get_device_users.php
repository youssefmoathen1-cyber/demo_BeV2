<?php
error_reporting(0);
ini_set('display_errors', 0);
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../zk/zk_device.php';

set_time_limit(120);

$deviceId = $_POST['device_id'] ?? null;
if (!$deviceId) {
    echo json_encode(['success' => false, 'message' => 'Device ID is required']);
    exit;
}

$stmt = $pdo->prepare("SELECT * FROM devices WHERE id = ? AND status = 'active'");
$stmt->execute([$deviceId]);
$device = $stmt->fetch();

if (!$device) {
    echo json_encode(['success' => false, 'message' => 'الجهاز غير موجود']);
    exit;
}

date_default_timezone_set('Asia/Damascus');

$users = null;

// ----- الطريقة 1: Python (pyzk) — سريعة وموثوقة -----
$pythonScript = __DIR__ . '/../../../../My_PF01/Modules/attendance/attendance_to_db.py';
exec('where python 2>nul', $pythonOutput, $pythonReturn);
$pythonPath = ($pythonReturn === 0 && !empty($pythonOutput)) ? $pythonOutput[0] : 'python';

if (file_exists($pythonScript)) {
    $command = sprintf(
        '"%s" "%s" --action get_users --ip %s 2>&1',
        $pythonPath,
        $pythonScript,
        $device['device_ip']
    );
    $output = shell_exec($command);
    if ($output && preg_match('/\{.*\}/s', $output, $matches)) {
        $result = json_decode($matches[0], true);
        if ($result && isset($result['success']) && $result['success'] && isset($result['users'])) {
            $users = $result['users'];
        }
    }
}

// ----- الطريقة 2: PHP ZK library (fallback) -----
if ($users === null) {
    $maxAttempts = 3;
    $lastError = '';
    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
        $zk = new ZKDevice($device['device_ip'], $device['device_port'] ?: 4370, 0, 10);
        if (!$zk->connect()) {
            $lastError = 'connect_fail';
            if ($attempt < $maxAttempts) usleep(2000000);
            continue;
        }
        $users = $zk->getUsers();
        $zk->disconnect();
        if ($users === false || $users === null) {
            $lastError = 'get_users_fail';
            if ($attempt < $maxAttempts) usleep(2000000);
            continue;
        }
        if (count($users) === 0) {
            $lastError = 'read_zero';
            if ($attempt < $maxAttempts) usleep(2000000);
            continue;
        }
        break;
    }
    if ($users === false || $users === null || count($users) === 0) {
        echo json_encode(['success' => false, 'message' => 'فشل جلب المستخدمين (الكود: ' . $lastError . ', بعد ' . $maxAttempts . ' محاولات)']);
        exit;
    }
}

// Get already-assigned device_user_ids
$assignedStmt = $pdo->query("SELECT device_user_id FROM employees WHERE device_user_id IS NOT NULL AND device_user_id != '' AND deleted_at IS NULL");
$assigned = [];
foreach ($assignedStmt as $r) {
    $assigned[] = $r['device_user_id'];
}

foreach ($users as &$u) {
    $u['already_assigned'] = in_array($u['user_id'], $assigned);
}
unset($u);

echo json_encode([
    'success' => true,
    'users' => $users,
    'count' => count($users),
    'device' => $device['device_name'],
]);
