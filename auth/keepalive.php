<?php
/**
 * تجديد نبض الجلسة — يُستدعى عبر JS لإبقاء الجلسة حيّة
 * ويمنع انتهاءها أثناء بقاء التبويب مفتوحًا.
 */
session_start();
require_once __DIR__ . '/../config/database.php';

header('Content-Type: application/json; charset=utf-8');

if (empty($_SESSION['user_id'])) {
    echo json_encode(['ok' => false, 'reason' => 'no_session']);
    exit;
}

$_SESSION['last_activity'] = time();

try {
    $sid = session_id();
    $pdo->prepare("UPDATE sessions SET last_activity = ? WHERE id = ?")
        ->execute([time(), $sid]);
} catch (Throwable $e) {
    // تجاهل أخطاء الجدول المساعد
}

echo json_encode([
    'ok'          => true,
    'last_activity' => $_SESSION['last_activity'],
]);
