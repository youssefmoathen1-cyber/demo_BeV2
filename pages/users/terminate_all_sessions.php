<?php
require_once '../../config/config.php';

header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'غير مصرح']);
    exit;
}

if (!isset($_POST['csrf_token']) || !verifyCSRFToken($_POST['csrf_token'])) {
    echo json_encode(['success' => false, 'message' => 'طلب غير صالح']);
    exit;
}

$userId = (int)$_SESSION['user_id'];
$currentSessionId = session_id();

try {
    $stmt = $pdo->prepare("DELETE FROM sessions WHERE user_id = ? AND id != ?");
    $stmt->execute([$userId, $currentSessionId]);
    $count = $stmt->rowCount();

    echo json_encode([
        'success' => true,
        'message' => "تم إنهاء {$count} جلسة بنجاح"
    ]);
} catch (PDOException $e) {
    error_log("Error terminating all sessions: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'حدث خطأ في قاعدة البيانات']);
}
