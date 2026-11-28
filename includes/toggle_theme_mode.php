<?php
/**
 * AJAX endpoint to toggle theme mode (dark/light)
 * يحفظ تفضيل وضع الإضاءة للمستخدم
 */

include_once __DIR__ . '/../config/config.php';

if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');

// Verify user is logged in
if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Not authenticated']);
    exit;
}

// Verify CSRF token
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = '';
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    foreach ($headers as $headerName => $headerValue) {
        if (strtolower($headerName) === 'x-csrf-token') {
            $csrfToken = $headerValue;
            break;
        }
    }
    if (empty($csrfToken)) {
        $csrfToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    }
    if (empty($csrfToken)) {
        $csrfToken = $_POST['csrf_token'] ?? '';
    }
    if (!validateCSRFToken($csrfToken)) {
        echo json_encode(['success' => false, 'message' => 'Invalid CSRF token']);
        exit;
    }
} else {
    echo json_encode(['success' => false, 'message' => 'POST required']);
    exit;
}

$mode = $_POST['mode'] ?? '';
if (!in_array($mode, ['dark', 'light'])) {
    echo json_encode(['success' => false, 'message' => 'Invalid mode']);
    exit;
}

try {
    $stmt = $pdo->prepare("UPDATE users SET theme_mode = ? WHERE id = ?");
    $stmt->execute([$mode, $_SESSION['user_id']]);
    $_SESSION['theme_mode'] = $mode;
    echo json_encode(['success' => true, 'mode' => $mode]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}