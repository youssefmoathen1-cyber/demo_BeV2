<?php
// pages/users/terminate_session.php - إنهاء جلسة محددة

require_once '../../config/config.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'غير مصرح']);
    exit;
}

// التحقق من CSRF token
if (!isset($_POST['csrf_token']) || !verifyCSRFToken($_POST['csrf_token'])) {
    echo json_encode(['success' => false, 'message' => 'طلب غير صالح']);
    exit;
}

$userId = (int)$_SESSION['user_id'];
$sessionId = $_POST['session_id'] ?? '';
$currentSessionId = session_id();

if (empty($sessionId)) {
    echo json_encode(['success' => false, 'message' => 'معرف الجلسة مطلوب']);
    exit;
}

// منع إنهاء الجلسة الحالية
if ($sessionId === $currentSessionId) {
    echo json_encode(['success' => false, 'message' => 'لا يمكن إنهاء الجلسة الحالية']);
    exit;
}

try {
    $stmt = $pdo->prepare("DELETE FROM sessions WHERE id = ? AND user_id = ?");
    $stmt->execute([$sessionId, $userId]);
    
    if ($stmt->rowCount() > 0) {
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false, 'message' => 'الجلسة غير موجودة أو تم إنهاؤها مسبقاً']);
    }
} catch (PDOException $e) {
    error_log("Error terminating session: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'حدث خطأ في قاعدة البيانات']);
}
?>