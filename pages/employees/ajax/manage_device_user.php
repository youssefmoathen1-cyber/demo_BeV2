<?php
header('Content-Type: application/json');

try {
    require_once __DIR__ . '/../../../config/config.php';

    if (!canEdit('employees')) {
        echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية']);
        exit;
    }

    $deviceId  = $_POST['device_id'] ?? null;
    $action    = $_POST['action'] ?? ''; // add or edit
    $uid       = (int)($_POST['uid'] ?? 0);
    $name      = $_POST['name'] ?? '';
    $privilege = (int)($_POST['privilege'] ?? 0);
    $password  = $_POST['password'] ?? '';
    $userId    = $_POST['user_id'] ?? '';

    if (!$deviceId || !$action || !$uid) {
        echo json_encode(['success' => false, 'message' => 'بيانات ناقصة']);
        exit;
    }

    // Get device info
    $stmt = $pdo->prepare("SELECT * FROM devices WHERE id = ? AND status = 'active'");
    $stmt->execute([$deviceId]);
    $device = $stmt->fetch();

    if (!$device) {
        echo json_encode(['success' => false, 'message' => 'الجهاز غير موجود أو غير نشط']);
        exit;
    }

    date_default_timezone_set('Asia/Damascus');

    require_once __DIR__ . '/../zk/zk_device.php';
    $zk = new ZKDevice($device['device_ip'], $device['device_port'] ?: 4370);

    if (!$zk->connect()) {
        echo json_encode(['success' => false, 'message' => 'فشل الاتصال بالجهاز']);
        exit;
    }

    if ($action === 'add' || $action === 'edit') {
        $zk->setUser($uid, $name, $privilege, $password, '', $userId ?: (string)$uid);
        $zk->disconnect();
        echo json_encode(['success' => true, 'message' => 'تم ' . ($action === 'add' ? 'إضافة' : 'تحديث') . ' المستخدم بنجاح']);
    } elseif ($action === 'delete') {
        $zk->deleteUser($uid);
        $zk->disconnect();
        echo json_encode(['success' => true, 'message' => 'تم حذف المستخدم بنجاح']);
    } else {
        $zk->disconnect();
        echo json_encode(['success' => false, 'message' => 'إجراء غير معروف']);
    }

} catch (Throwable $e) {
    error_log("manage_device_user error: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'خطأ: ' . $e->getMessage()]);
}
