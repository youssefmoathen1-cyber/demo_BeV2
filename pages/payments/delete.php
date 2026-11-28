<?php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'طريقة الطلب غير مسموح بها']);
    exit;
}

if (!isset($_POST['csrf_token']) || !verifyCSRFToken($_POST['csrf_token'])) {
    echo json_encode(['success' => false, 'message' => 'طلب غير صالح. يرجى تحديث الصفحة']);
    exit;
}

if (!checkPermission('payments', 'allow_delete')) {
    echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية لحذف المدفوعات']);
    exit;
}

$payment_id = isset($_POST['id']) ? (int)$_POST['id'] : 0;

if ($payment_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'معرف الدفعة غير صحيح']);
    exit;
}

try {
    $stmt = $pdo->prepare("SELECT * FROM payments WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$payment_id]);
    $payment = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$payment) {
        echo json_encode(['success' => false, 'message' => 'الدفعة غير موجودة أو تم حذفها مسبقاً']);
        exit;
    }

    if (!canDeleteResource('payment', $payment_id)) {
        echo json_encode(['success' => false, 'message' => 'لا تملك صلاحية حذف هذه الدفعة']);
        exit;
    }

    $pdo->beginTransaction();

    if (isAdminOrAccountant()) {
        $stmt = $pdo->prepare("UPDATE payments SET deleted_at = NOW(), status = 'CANCELLED' WHERE id = ?");
        $stmt->execute([$payment_id]);
    } else {
        $stmt = $pdo->prepare("UPDATE payments SET status = 'CANCELLED', notes = CONCAT(IFNULL(notes, ''), ' | ملغي بواسطة المستخدم') WHERE id = ?");
        $stmt->execute([$payment_id]);
        $pdo->commit();
        jsonResponse(['success' => true, 'message' => 'تم إلغاء الدفعة بنجاح']);
        exit;
    }

    logAudit($pdo, 'DELETE', 'payments', $payment_id, [
        'payment_number' => $payment['payment_number'],
        'amount' => $payment['amount'],
        'currency' => $payment['currency'],
        'direction' => $payment['direction'],
        'status' => $payment['status']
    ], [
        'reason' => 'حذف يدوي من قبل المستخدم',
        'deleted_at' => date('Y-m-d H:i:s')
    ]);

    $pdo->commit();

    jsonResponse([
        'success' => true,
        'message' => 'تم حذف الدفعة بنجاح',
        'data' => [
            'payment_id' => $payment_id,
            'payment_number' => $payment['payment_number']
        ]
    ]);

} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Error deleting payment #{$payment_id}: " . $e->getMessage());
    jsonResponse(['success' => false, 'message' => 'حدث خطأ تقني أثناء حذف الدفعة'], 500);

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Unexpected error deleting payment #{$payment_id}: " . $e->getMessage());
    jsonResponse(['success' => false, 'message' => 'حدث خطأ غير متوقع'], 500);
}
