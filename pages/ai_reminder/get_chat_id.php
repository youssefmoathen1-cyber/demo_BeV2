<?php
error_reporting(0);
ini_set('display_errors', 0);
header('Content-Type: application/json; charset=utf-8');

define('APP_ROOT', dirname(__DIR__, 2));
require_once APP_ROOT . '/config/env.php';

try {
    $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    // اقرأ من pending_chat_ids فقط — لا نعتمد على outbound API (الاستضافة قد تحجبه)
    $stmt = $pdo->prepare("SELECT chat_id FROM pending_chat_ids ORDER BY created_at DESC LIMIT 1");
    $stmt->execute();
    $row = $stmt->fetch();
    if ($row) {
        $pdo->prepare("DELETE FROM pending_chat_ids WHERE chat_id = ?")->execute([$row['chat_id']]);
        echo json_encode([
            'success' => true,
            'chat_id' => $row['chat_id'],
            'message' => '✅ تم جلب Chat ID بنجاح'
        ]);
        exit;
    }

    echo json_encode(['success' => false, 'message' => '⚠️ لم يتم العثور على Chat ID بانتظار التسجيل.
الخطوات:
1️⃣ افتح محادثة البوت في تليجرام وأرسل /start
2️⃣ عد إلى صفحة الإعدادات واضغط زر السحر مرة أخرى']);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => 'خطأ: ' . $e->getMessage()]);
}
