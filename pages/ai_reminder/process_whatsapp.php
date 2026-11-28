<?php
/**
 * معالجة وإرسال رسائل الواتساب المعلقة
 * يعمل من CLI (عارض مهام/كرون) أو من المتصفح بعد تسجيل الدخول.
 */
if (php_sapi_name() !== 'cli') {
    if (session_status() === PHP_SESSION_NONE) session_start();
    if (!isset($_SESSION['user_id'])) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Unauthorized']);
        exit;
    }
}

require_once dirname(__DIR__, 2) . '/config/env.php';

$dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
$pdo = new PDO($dsn, DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

require_once dirname(__DIR__, 2) . '/includes/whatsapp_notifier.php';

$result = sendPendingWhatsApp($pdo, 10);

if (php_sapi_name() === 'cli') {
    echo "Sent: {$result['sent']}, Failed: {$result['failed']}\n";
} else {
    header('Content-Type: application/json');
    echo json_encode(['success' => ($result['failed'] === 0), 'sent' => $result['sent'], 'failed' => $result['failed']]);
}