<?php
// logout.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// لا تدمير الجلسة إلا إذا كان هناك مستخدم مسجل بالفعل،
// حتى لا تُبطل عمليات إعادة توجيه الحماية الجلسة المجهولة لصفحة الدخول
if (!empty($_SESSION['user_id'])) {
    // تدمير جميع بيانات الجلسة
    $_SESSION = array();

    // حذف كوكي الجلسة
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params["path"], $params["domain"],
            $params["secure"], $params["httponly"]
        );
    }

    // تدمير الجلسة
    session_destroy();
}

// التوجيه لصفحة تسجيل الدخول
header("Location: login.php");
exit();
?>