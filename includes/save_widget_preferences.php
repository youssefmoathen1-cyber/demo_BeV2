<?php
/**
 * AJAX endpoint to save user dashboard widget preferences
 * يحفظ ترتيب ورؤية ودجتس لوحة التحكم
 */

include_once __DIR__ . '/../config/config.php';

if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'POST required']);
    exit;
}

// CSRF check
$headers = function_exists('getallheaders') ? getallheaders() : [];
$csrfHeader = '';
foreach ($headers as $headerName => $headerValue) {
    if (strtolower($headerName) === 'x-csrf-token') {
        $csrfHeader = $headerValue;
        break;
    }
}
if (empty($csrfHeader)) {
    $csrfHeader = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
}
if (!validateCSRFToken($csrfHeader)) {
    echo json_encode(['success' => false, 'message' => 'Invalid CSRF token']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
$widgets = $input['widgets'] ?? [];

if (empty($widgets) || !is_array($widgets)) {
    echo json_encode(['success' => false, 'message' => 'Invalid data']);
    exit;
}

$userId = (int)$_SESSION['user_id'];

try {
    $pdo->beginTransaction();

    $upsertStmt = $pdo->prepare("
        INSERT INTO user_dashboard_widgets (user_id, widget_key, is_visible, sort_order)
        VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE is_visible = VALUES(is_visible), sort_order = VALUES(sort_order)
    ");

    foreach ($widgets as $widget) {
        $key = $widget['widget_key'] ?? '';
        $visible = !empty($widget['is_visible']) ? 1 : 0;
        $order = (int)($widget['sort_order'] ?? 0);

        if (empty($key)) continue;

        $upsertStmt->execute([$userId, $key, $visible, $order]);
    }

    $pdo->commit();
    echo json_encode(['success' => true]);
} catch (Exception $e) {
    $pdo->rollBack();
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}