<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/telegram_api.php';

if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$config = require __DIR__ . '/config.php';
$telegram = new TelegramAPI($config['messaging']['telegram']['token'] ?? '');

if (!$telegram->isConfigured()) {
    echo json_encode(['success' => false, 'message' => 'التوكن غير مهيأ']);
    exit;
}

// وجهة الاختبار = وجهة الإرسال الحقيقي: معرّف الشات المحفوظ في الإعدادات.
// لا نستخدم getUpdates() هنا إطلاقاً: تفشل بـ 409 أثناء وجود webhook،
// ولا تُرجع محادثات سبق استهلاكها، فتعطي "لا توجد محادثات" رغم وجود الشات.
$chatId = trim((string)($config['messaging']['telegram']['admin_chat_id'] ?? ''));

if ($chatId === '' && isset($pdo)) {
    try {
        $row = $pdo->query("SELECT chat_id FROM pending_chat_ids ORDER BY created_at DESC LIMIT 1")->fetch();
        if ($row && !empty($row['chat_id'])) {
            $chatId = trim((string)$row['chat_id']);
        }
    } catch (Exception $e) {}
}

if ($chatId === '') {
    echo json_encode(['success' => false, 'message' => 'لا يوجد معرّف شات محفوظ. أرسل /start للبوت ثم اضغط «تحديث Chat ID» في هذه الصفحة.']);
    exit;
}

$g = getTimeGreeting();
$testMessage = "السلام عليكم و رحمة الله و بركاته\n\n{$g}\n\n✅ نظام التذكيرات الذكية يعمل بنجاح!\n\n📅 تم إعداد بوت *ClinicFlow* لتذكيرك بمواعيد المرضى.\n\n💬 سيتم إرسال التذكيرات تلقائياً بشكل يومي.\n\n*مركز بي للتجميل و طب الاسنان* 🏥";

$result = $telegram->sendMessage($chatId, $testMessage);

if ($result['success']) {
    echo json_encode([
        'success' => true,
        'message' => 'تم إرسال رسالة الاختبار بنجاح ✅ إلى الشات ' . $chatId,
        'chat_id' => $chatId,
    ]);
} else {
    echo json_encode(['success' => false, 'message' => 'فشل الإرسال: ' . ($result['error'] ?? '')]);
}
