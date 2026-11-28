<?php
define('ACCESS_ALLOWED', true);
require_once __DIR__ . '/../../config/config.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonError('Method not allowed', 405);
}

$user_id = $_SESSION['user_id'] ?? null;
if (!$user_id) {
    jsonError('غير مصرح', 401);
}

$input = json_decode(file_get_contents('php://input'), true);
$query = trim($input['query'] ?? '');
$conversation_id = isset($input['conversation_id']) ? (int)$input['conversation_id'] : null;

if (empty($query)) {
    jsonError('الرجاء إدخال سؤالك');
}

$aiConfig = [];
try {
    $cfg = require __DIR__ . '/../ai_reminder/config.php';
    $aiConfig = $cfg['ai'] ?? [];
} catch (Exception $e) {
    $aiConfig = [
        'enabled' => defined('LLM_API_KEY') && !empty(LLM_API_KEY),
        'provider' => defined('LLM_PROVIDER') ? LLM_PROVIDER : 'deepseek',
        'api_key' => defined('LLM_API_KEY') ? LLM_API_KEY : '',
        'model' => defined('LLM_MODEL') ? LLM_MODEL : '',
    ];
}

if (!$aiConfig['enabled'] || empty($aiConfig['api_key'])) {
    jsonError('خدمة المساعد الذكي غير متاحة حالياً', 503);
}

require_once __DIR__ . '/../ai_reminder/ai_api.php';
$ai = new AIApi($aiConfig['provider'], $aiConfig['api_key'], $aiConfig['model']);

$prompt = "أنت مساعد ذكي لإدارة مركز بي للتجميل و طب الاسنان. لديك صلاحية للاستعلام عن:\n"
    . "- المواعيد وجدول الأطباء\n"
    . "- معلومات المرضى\n"
    . "- الفواتير والمدفوعات\n"
    . "- الفحوصات والمختبر\n\n"
    . "أجب باللغة العربية الفصحى. كن مهنياً ومختصراً.\n\n"
    . "سؤال المستخدم: {$query}";

$result = $ai->generateMessage($prompt);

if ($result['success']) {
    http_response_code(200);
    echo json_encode([
        'success' => true,
        'message' => $result['text'],
        'data' => null,
        'conversation_id' => $conversation_id,
        'action_url' => null,
    ], JSON_UNESCAPED_UNICODE);
} else {
    jsonError($result['error'] ?? 'فشل الاتصال بالمساعد الذكي', 503);
}
