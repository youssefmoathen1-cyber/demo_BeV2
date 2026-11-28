<?php
// auth/check_session.php - للتحقق من الجلسة في طلبات AJAX
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json');

if (isset($_SESSION['user_id']) && isset($_SESSION['last_activity'])) {
    $inactivity_limit = 1800; // 30 دقيقة
    if ((time() - $_SESSION['last_activity']) > $inactivity_limit) {
        session_unset();
        session_destroy();
        echo json_encode([
            'session_expired' => true, 
            'redirect' => 'index.php?inactive=1',
            'message' => 'انتهت جلستك بسبب عدم النشاط'
        ]);
        exit;
    }
    
    $_SESSION['last_activity'] = time();
    echo json_encode([
        'session_expired' => false,
        'user_id' => $_SESSION['user_id'],
        'username' => $_SESSION['username'] ?? ''
    ]);
} else {
    echo json_encode([
        'session_expired' => true, 
        'redirect' => 'index.php?expired=1',
        'message' => 'انتهت جلستك، يرجى تسجيل الدخول مرة أخرى'
    ]);
}
?>