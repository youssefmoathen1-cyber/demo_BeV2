<?php
// auth/refresh_session.php - تجديد الجلسة
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json');

if (isset($_SESSION['user_id'])) {
    $_SESSION['last_activity'] = time();
    echo json_encode(['success' => true, 'message' => 'تم تجديد الجلسة']);
} else {
    echo json_encode([
        'success' => false, 
        'session_expired' => true,
        'redirect' => 'index.php?expired=1'
    ]);
}
?>