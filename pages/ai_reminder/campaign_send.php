<?php
/**
 * إرسال رسائل الدعوة الجماعية لأرقام واتساب الصالحة فقط.
 * النص من ملف campaign_message.txt — استخدام {name} للاسم الشخصي.
 *
 * CLI: php campaign_send.php [--limit 30] [--delay 3] [--test +9639XXXXXXXX]
 * متصفح (بعد الدخول): campaign_send.php?limit=30&delay=3
 * --test: يرسل رسالة تجريبية واحدة إلى رقم محدد أولاً ثم يتوقف.
 */
if (php_sapi_name() !== 'cli') {
    if (session_status() === PHP_SESSION_NONE) session_start();
    if (empty($_SESSION['user_id'])) {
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

$out = function ($arr) {
    if (php_sapi_name() !== 'cli') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($arr, JSON_UNESCAPED_UNICODE);
    } else {
        echo json_encode($arr, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    }
};

$args = array_slice($argv ?? [], 1);
$state = [
    'limit' => 30,
    'delay' => 3,
    'test' => '',
];
foreach ($args as $a) {
    if (strpos($a, '--limit=') === 0) $state['limit'] = (int)substr($a, 8);
    elseif (strpos($a, '--delay=') === 0) $state['delay'] = (float)substr($a, 8);
    elseif (strpos($a, '--test=') === 0) $state['test'] = trim(substr($a, 7));
}
if (php_sapi_name() !== 'cli') {
    $state['limit'] = (int)($_GET['limit'] ?? $state['limit']);
    $state['delay'] = (float)($_GET['delay'] ?? $state['delay']);
    $state['test'] = trim((string)($_GET['test'] ?? $state['test']));
}

try {
    $cfg = waGetSettings($pdo);
    if (empty($cfg['token']) || empty($cfg['phone_number_id'])) {
        $out(['success' => false, 'message' => 'مفاتيح واتساب غير مضبوطة — أدخلها من pages/ai_reminder/settings.php (bot_whatsapp_token / bot_whatsapp_phone_id) ثم أعد التنفيذ']);
        exit;
    }

    $msgFile = __DIR__ . '/campaign_message.txt';
    if (!file_exists($msgFile)) {
        $out(['success' => false, 'message' => 'ملف الرسالة غير موجود: campaign_message.txt']);
        exit;
    }
    $template = file_get_contents($msgFile);
    if (trim($template) === '') {
        $out(['success' => false, 'message' => 'ملف الرسالة فارغ — اكتب نص الدعوة مع {name} للاسم الشخصي']);
        exit;
    }

    $personalize = function ($name, $raw) use ($template) {
        return str_replace(['{name}', '{phone}'], [$name, $raw], $template);
    };

    if ($state['test'] !== '') {
        $testPhone = waNormalizePhone($state['test']);
        $testName = 'العميل';
        $sample = $pdo->query("SELECT name FROM whatsapp_campaign_recipients WHERE wa_status = 'VALID' ORDER BY id LIMIT 1")->fetch();
        if ($sample) $testName = $sample['name'];
        $ok = waSendNow($pdo, $testPhone, $personalize($testName, $testPhone));
        $out(['success' => $ok, 'message' => $ok ? 'أُرسلت الرسالة التجريبية إلى ' . $testPhone : 'فشل إرسال الرسالة التجريبية إلى ' . $testPhone]);
        exit;
    }

    $stmt = $pdo->prepare("SELECT id, name, phone FROM whatsapp_campaign_recipients WHERE wa_status = 'VALID' AND campaign_status = 'PENDING' ORDER BY id LIMIT " . (int)$state['limit']);
    $stmt->execute();
    $recipients = $stmt->fetchAll();
    if (empty($recipients)) {
        $out(['success' => true, 'message' => 'لا توجد دعوات معلقة — شغّل campaign_prepare.php أولاً لبناء القائمة وفحص الأرقام', 'sent' => 0, 'failed' => 0]);
        exit;
    }

    $sent = 0; $failed = 0; $skipped = 0;
    foreach ($recipients as $r) {
        $msg = $personalize($r['name'], $r['phone']);
        $qid = enqueueWhatsApp($pdo, $r['phone'], $msg, 'CAMPAIGN_EVENT');
        if (waSendNow($pdo, $r['phone'], $msg)) {
            markWhatsAppSent($pdo, $qid);
            $pdo->prepare("UPDATE whatsapp_campaign_recipients SET campaign_status = 'SENT', error = NULL, updated_at = NOW() WHERE id = ?")->execute([(int)$r['id']]);
            $sent++;
        } else {
            markWhatsAppFailed($pdo, $qid, 'Campaign send failed');
            $pdo->prepare("UPDATE whatsapp_campaign_recipients SET campaign_status = 'FAILED', error = 'فشل الإرسال', updated_at = NOW() WHERE id = ?")->execute([(int)$r['id']]);
            $failed++;
        }
        if ($state['delay'] > 0) sleep((int)$state['delay']);
    }

    $remaining = $pdo->query("SELECT COUNT(*) FROM whatsapp_campaign_recipients WHERE wa_status = 'VALID' AND campaign_status = 'PENDING'")->fetchColumn();
    $out([
        'success' => true,
        'message' => 'تمت معالجة ' . count($recipients) . ' رسالة',
        'sent' => $sent,
        'failed' => $failed,
        'skipped' => $skipped,
        'باقي' => (int)$remaining,
        'تنبيه' => 'راجع حدود المراسلة اليومية في Meta Cloud API (عادة 1000 رسالة عمل / 24 ساعة للرقم غير الموثّق) قبل المتابعة',
    ]);
} catch (Exception $e) {
    $out(['success' => false, 'message' => $e->getMessage()]);
}