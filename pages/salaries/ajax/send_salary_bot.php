<?php
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
ini_set('display_errors', 0);
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/TelegramNotifier.php';

if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['user_id'])) { echo json_encode(['success'=>false,'message'=>'غير مصرح']); exit; }

// CSRF
$token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['csrf_token'] ?? '';
if (empty($token) || !hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
    echo json_encode(['success'=>false,'message'=>'طلب غير صالح (CSRF)']); exit;
}

$salary_id = isset($_POST['salary_id']) ? (int)$_POST['salary_id'] : 0;
$employee_id = isset($_POST['employee_id']) ? (int)$_POST['employee_id'] : 0;
$month = isset($_POST['month']) && $_POST['month'] !== '' ? (int)$_POST['month'] : (int)date('m');
$year = isset($_POST['year']) && $_POST['year'] !== '' ? (int)$_POST['year'] : (int)date('Y');

if ($salary_id <= 0 && $employee_id <= 0) { echo json_encode(['success'=>false,'message'=>'معرف غير صالح']); exit; }

try {
    if ($salary_id > 0) {
        $stmt = $pdo->prepare("
            SELECT sp.*, e.telegram_chat_id,
                   CONCAT_WS(' ', e.first_name, NULLIF(e.father_name,''), e.last_name) as employee_name,
                   e.employee_number, d.department_name
            FROM salary_payments sp
            INNER JOIN employees e ON sp.employee_id = e.id
            LEFT JOIN departments d ON e.department_id = d.id
            WHERE sp.id = ? AND sp.deleted_at IS NULL");
        $stmt->execute([$salary_id]);
        $salary = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$salary) { echo json_encode(['success'=>false,'message'=>'الراتب غير موجود']); exit; }
    } else {
        $empStmt = $pdo->prepare("SELECT telegram_chat_id, first_name, father_name, last_name, employee_number FROM employees WHERE id = ? AND deleted_at IS NULL");
        $empStmt->execute([$employee_id]);
        $emp = $empStmt->fetch(PDO::FETCH_ASSOC);
        if (!$emp) { echo json_encode(['success'=>false,'message'=>'الموظف غير موجود']); exit; }

        $employeeName = trim(implode(' ', array_filter([$emp['first_name'], $emp['father_name'], $emp['last_name']])));
        $salaryMonth = sprintf('%04d-%02d', $year, $month);

        // ابحث عن راتب مسجل أولاً
        $spStmt = $pdo->prepare("SELECT * FROM salary_payments WHERE employee_id = ? AND salary_month = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1");
        $spStmt->execute([$employee_id, $salaryMonth]);
        $spRow = $spStmt->fetch(PDO::FETCH_ASSOC);

        if ($spRow) {
            $spRow['telegram_chat_id'] = $emp['telegram_chat_id'];
            $spRow['employee_name'] = $employeeName;
            $spRow['employee_number'] = $emp['employee_number'];
            $spRow['department_name'] = '';
            $salary = $spRow;
        } else {
            // احسب على الطاير من employee_departments
            $deptStmt = $pdo->prepare("SELECT ed.*, d.department_name FROM employee_departments ed JOIN departments d ON ed.department_id = d.id WHERE ed.employee_id = ? AND ed.is_active = 1");
            $deptStmt->execute([$employee_id]);
            $depts = $deptStmt->fetchAll(PDO::FETCH_ASSOC);

            $firstDay = date('Y-m-01', strtotime("{$year}-{$month}-01"));
            $lastDay = date('Y-m-t', strtotime("{$year}-{$month}-01"));
            $totalBase = 0; $totalCommission = 0; $deptNames = [];

            // ساعات فعلية من الحضور
            $whStmt = $pdo->prepare("SELECT COALESCE(SUM(total_hours),0) AS th FROM attachments
                WHERE employee_id=? AND YEAR(work_date)=? AND MONTH(work_date)=? AND source_type='WORK_HOURS' AND deleted_at IS NULL");
            $whStmt->execute([$employee_id, $year, $month]);
            $actualHours = max((float)$whStmt->fetchColumn(), 1);

            foreach ($depts as $d) {
                $b = (float)$d['base_salary']; $h = (float)$d['hourly_rate'];
                $cr = (float)$d['commission_rate']; $ct = $d['commission_type'];
                $tg = (float)$d['target_specialties']; $deptNames[] = $d['department_name'];

                $actualComm = 0;
                if ($cr > 0 && in_array($ct, ['REVENUE','COLLECTED','PROFIT'])) {
                    if ($ct === 'REVENUE') {
                        $rStmt = $pdo->prepare("SELECT COALESCE(SUM(i.total_amount), 0) FROM invoices i JOIN patient_visits pv ON i.visit_id = pv.id AND pv.deleted_at IS NULL INNER JOIN (SELECT ii.invoice_id, s.department_id FROM invoice_items ii JOIN services s ON ii.service_id = s.id GROUP BY ii.invoice_id, s.department_id) ds ON ds.invoice_id = i.id WHERE pv.doctor_id = ? AND i.deleted_at IS NULL AND i.status != 'CANCELLED' AND i.invoice_date BETWEEN ? AND ? AND ds.department_id = ?");
                    } else {
                        $rStmt = $pdo->prepare("SELECT COALESCE(SUM(r.amount_in_usd), 0) FROM receivables r JOIN invoices i ON r.invoice_id = i.id JOIN patient_visits pv ON i.visit_id = pv.id AND pv.deleted_at IS NULL INNER JOIN (SELECT ii.invoice_id, s.department_id FROM invoice_items ii JOIN services s ON ii.service_id = s.id GROUP BY ii.invoice_id, s.department_id) ds ON ds.invoice_id = i.id WHERE pv.doctor_id = ? AND r.status = 'COMPLETED' AND r.transaction_type IN ('PAYMENT','ADVANCE') AND r.deleted_at IS NULL AND i.deleted_at IS NULL AND i.status != 'CANCELLED' AND r.payment_date BETWEEN ? AND ? AND ds.department_id = ?");
                    }
                    $rStmt->execute([$employee_id, $firstDay, $lastDay, $d['department_id']]);
                    $base = (float)$rStmt->fetchColumn();
                    $actualComm = $base * $cr / 100;
                }

                switch ($d['payment_type']) {
                    case 'FIXED': $totalBase += $b; break;
                    case 'HOURLY': $totalBase += $h * $actualHours; break;
                    case 'PERCENTAGE': $totalCommission += $actualComm > 0 ? $actualComm : (($cr * $tg) / 100); break;
                    case 'HOURLY_PLUS_COMMISSION': $totalBase += $h * $actualHours; $totalCommission += $actualComm > 0 ? $actualComm : (($cr * $tg) / 100); break;
                    case 'FIXED_PERCENTAGE': $totalBase += $b; $totalCommission += $actualComm > 0 ? $actualComm : (($cr * $tg) / 100); break;
                }
            }

            $salary = [
                'telegram_chat_id' => $emp['telegram_chat_id'],
                'employee_name' => $employeeName,
                'employee_number' => $emp['employee_number'],
                'department_name' => implode('، ', $deptNames),
                'salary_month' => $salaryMonth,
                'payment_number' => 'SAL-' . $year . '-' . str_pad($month, 2, '0', STR_PAD_LEFT),
                'base_salary' => $totalBase,
                'commission_amount' => $totalCommission,
                'bonus_amount' => 0, 'overtime_hours' => 0, 'overtime_amount' => 0,
                'deductions' => 0, 'net_salary' => $totalBase + $totalCommission, 'payment_method' => ''
            ];
        }
    }

    if (empty($salary['telegram_chat_id'])) {
        echo json_encode(['success'=>false,'message'=>'الموظف غير مشترك في البوت. يجب تعيين Chat ID للموظف من صفحة الموظفين.']); exit;
    }

    $months = ['01'=>'يناير','02'=>'فبراير','03'=>'مارس','04'=>'أبريل','05'=>'مايو','06'=>'يونيو',
               '07'=>'يوليو','08'=>'أغسطس','09'=>'سبتمبر','10'=>'أكتوبر','11'=>'نوفمبر','12'=>'ديسمبر'];
    $salMonth = explode('-', $salary['salary_month'] ?? date('Y-m'));
    $monthName = $months[$salMonth[1] ?? '01'] ?? '';
    $yearStr = $salMonth[0] ?? '';

    $printUrl = BASE_URL . '/pages/salaries/salary_print.php?action=view&id=' . $employee_id . '&benefits_month=' . $month . '&benefits_year=' . $year;

    $msg = "<b>📋 كشف راتب - {$salary['employee_name']}</b>\n";
    $msg .= "رقم الموظف: {$salary['employee_number']}\n";
    $msg .= "الأقسام: " . ($salary['department_name'] ?: '-') . "\n";
    $msg .= "الشهر: {$monthName} {$yearStr}\n";
    $msg .= "═══════════════════\n";
    $msg .= "💰 الراتب الأساسي: " . number_format($salary['base_salary'] ?? 0, 2) . " USD\n";
    $msg .= "💵 العمولات: " . number_format($salary['commission_amount'] ?? 0, 2) . " USD\n";
    $msg .= "🎁 المكافآت: " . number_format($salary['bonus_amount'] ?? 0, 2) . " USD\n";
    $msg .= "⏰ الإضافي: " . number_format($salary['overtime_amount'] ?? 0, 2) . " USD\n";
    $msg .= "➖ الخصومات: " . number_format($salary['deductions'] ?? 0, 2) . " USD\n";
    $msg .= "═══════════════════\n";
    $msg .= "✅ <b>صافي الراتب: " . number_format($salary['net_salary'] ?? 0, 2) . " USD</b>\n";
    if (!empty($salary['payment_method'])) $msg .= "💳 طريقة الدفع: {$salary['payment_method']}\n";
    $msg .= "📅 تاريخ الإصدار: " . date('Y-m-d') . "\n";
    $msg .= "\n📎 <a href=\"{$printUrl}\">كشف كامل بالمستحقات والراتب</a>";

    $telegram = new TelegramNotifier($pdo);
    $result = $telegram->sendMessage($salary['telegram_chat_id'], $msg);

    if ($result) {
        echo json_encode(['success'=>true,'message'=>'تم إرسال كشف الراتب بنجاح']);
    } else {
        echo json_encode(['success'=>false,'message'=>'فشل إرسال الرسالة. تأكد من TELEGRAM_BOT_TOKEN في ملف .env.']);
    }

} catch (Exception $e) {
    echo json_encode(['success'=>false,'message'=>'خطأ: ' . $e->getMessage()]);
}
