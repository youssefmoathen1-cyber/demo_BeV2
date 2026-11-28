<?php
// pages/users/get_sessions.php - جلب الجلسات النشطة للمستخدم الحالي

require_once '../../config/config.php';

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'غير مصرح']);
    exit;
}

$userId = (int)$_SESSION['user_id'];
$currentSessionId = session_id();

try {
    // جلب جميع جلسات المستخدم من جدول sessions
    // ملاحظة: جدول sessions يخزن session_id كـ id
    $stmt = $pdo->prepare("
        SELECT id, ip_address, user_agent, last_activity 
        FROM sessions 
        WHERE user_id = ?
        ORDER BY last_activity DESC
    ");
    $stmt->execute([$userId]);
    $sessions = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // إضافة علامة للجلسة الحالية
    foreach ($sessions as &$session) {
        $session['is_current'] = ($session['id'] === $currentSessionId);
    }
    
    echo json_encode([
        'success' => true,
        'sessions' => $sessions
    ]);
} catch (PDOException $e) {
    error_log("Error fetching sessions: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'حدث خطأ في قاعدة البيانات']);
}
?>