<?php
header('Content-Type: application/json');

try {
    require_once __DIR__ . '/../../../config/config.php';

    if (!canEdit('employees')) {
        echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية']);
        exit;
    }

    $employeeId = $_POST['employee_id'] ?? null;
    $deviceUserId = $_POST['device_user_id'] ?? null;

    if (!$employeeId || !$deviceUserId) {
        echo json_encode(['success' => false, 'message' => 'بيانات ناقصة']);
        exit;
    }

    // Check if device_user_id already taken by another employee
    $stmt = $pdo->prepare("SELECT id, first_name, last_name FROM employees WHERE device_user_id = ? AND id != ? AND deleted_at IS NULL");
    $stmt->execute([$deviceUserId, $employeeId]);
    if ($existing = $stmt->fetch()) {
        echo json_encode(['success' => false, 'message' => 'رقم المستخدم ' . $deviceUserId . ' مرتبط بالفعل بـ ' . $existing['first_name'] . ' ' . $existing['last_name']]);
        exit;
    }

    $stmt = $pdo->prepare("UPDATE employees SET device_user_id = ? WHERE id = ?");
    $stmt->execute([$deviceUserId, $employeeId]);

    echo json_encode(['success' => true, 'message' => 'تم ربط المستخدم ' . $deviceUserId . ' بالموظف بنجاح']);
} catch (Throwable $e) {
    error_log("link_device_user error: " . $e->getMessage() . " at " . $e->getFile() . ":" . $e->getLine());
    echo json_encode(['success' => false, 'message' => 'خطأ: ' . $e->getMessage()]);
}
