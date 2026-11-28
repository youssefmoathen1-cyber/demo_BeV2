<?php
/**
 * مهمة إرسال التقرير المالي اليومي (الخلاصة اليومية) عبر تليجرام
 * تُشغّل عبر Task Scheduler الساعة 11:30 صباحًا
 * ترسل للإداري والمحاسب فقط — جميع الحركات (بدون نطاق صلاحية)
 * 
 * الاستخدام:
 *   php scripts/daily_financial_report.php [--period=today|yesterday|week|month]
 * 
 * --period: الفترة (اختياري، الافتراضي اليوم)
 * 
 * مثال Task Scheduler:
 *   C:\php\php.exe C:\wamp64\www\MMC_MAIN\scripts\daily_financial_report.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("نفذ عبر CLI فقط");
}

// معالجة الوسائط
$period = 'today';
foreach ($argv ?? [] as $arg) {
    if (str_starts_with($arg, '--period=')) {
        $period = substr($arg, 9);
    }
}

// حساب التاريخ حسب الفترة
switch ($period) {
    case 'yesterday':
        $date_from = date('Y-m-d', strtotime('-1 day'));
        $date_to = date('Y-m-d', strtotime('-1 day'));
        break;
    case 'week':
        $date_from = date('Y-m-d', strtotime('monday this week'));
        $date_to = date('Y-m-d');
        break;
    case 'month':
        $date_from = date('Y-m-01');
        $date_to = date('Y-m-t');
        break;
    default:
        $date_from = date('Y-m-d');
        $date_to = date('Y-m-d');
}
$periodLabel = $date_from === $date_to ? $date_from : $date_from . ' - ' . $date_to;

// تهيئة البيئة
define('APP_ROOT', dirname(__DIR__));
require_once APP_ROOT . '/config/env.php';

$dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
$pdo = new PDO($dsn, DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

require_once APP_ROOT . '/includes/helpers.php';
require_once APP_ROOT . '/pages/ai_reminder/bot_functions.php';
require_once APP_ROOT . '/includes/financial_excel.php';

// بناء بيانات قائمة الدخل لليوم (بدون نطاق — جميع الحركات)
echo "📊 الخلاصة اليومية: {$periodLabel}\n";
echo "جارٍ بناء البيانات المالية...\n";

list($common_data, $revenue_by_method, $expenses_by_category, $invoices_report, $supplier_invoices_report) = buildFinancialIncomeStatementData($pdo, $date_from, $date_to, []);

// إنشاء ملف Excel
echo "جارٍ توليد ملف Excel...\n";
$xlsxPath = generateFinancialExcelFile('income_statement', $date_from, $date_to, $common_data, $revenue_by_method, $expenses_by_category, $invoices_report, $supplier_invoices_report);
if (!$xlsxPath) {
    echo "فشل توليد ملف Excel\n";
    exit(1);
}

// تحديد المستلمين: الإداري + المحاسب (مع chat_id) — عبر مصدر الدور الموحّد
$stmt = $pdo->query("
    SELECT DISTINCT e.id, e.first_name, e.last_name, e.telegram_chat_id, e.employee_type,
        (SELECT r.role_key FROM users u JOIN roles r ON r.id = u.role_id
         WHERE (u.employee_id = e.id OR u.id = e.user_id) AND u.deleted_at IS NULL AND u.is_active = 1
         ORDER BY u.id DESC LIMIT 1) as role_key
    FROM employees e
    WHERE e.telegram_chat_id IS NOT NULL AND e.telegram_chat_id != ''
      AND e.deleted_at IS NULL AND e.employment_status = 'ACTIVE'
      AND EXISTS (SELECT 1 FROM users u
                  WHERE (u.employee_id = e.id OR u.id = e.user_id)
                    AND u.is_active = 1 AND u.deleted_at IS NULL)
");
$recipients = array_values(array_filter($stmt->fetchAll(PDO::FETCH_ASSOC), static function ($row) {
    return in_array(mmcRoleKeyGroup($row['role_key']), ['ADMIN', 'ACCOUNTANT'], true);
}));

if (empty($recipients)) {
    echo "⚠️ لا يوجد مستلمون (إداري/محاسب مع chat_id)\n";
    @unlink($xlsxPath);
    exit(0);
}

$successCount = 0;
$caption = "📊 الخلاصة اليومية — {$periodLabel}\n📅 " . date('l d/m/Y');

foreach ($recipients as $emp) {
    $name = trim($emp['first_name'] . ' ' . ($emp['last_name'] ?? ''));
    echo "→ إرسال إلى {$name} ({$emp['telegram_chat_id']})... ";
    $res = sendTelegramDocument((int)$emp['telegram_chat_id'], $xlsxPath, $caption);
    if ($res) {
        echo "✅\n";
        $successCount++;
    } else {
        echo "❌\n";
    }
}

@unlink($xlsxPath);
echo "تم: {$successCount}/" . count($recipients) . " إرسالات ناجحة\n";
