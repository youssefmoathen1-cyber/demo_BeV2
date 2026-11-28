<?php
error_reporting(0);
ini_set('display_errors', 0);
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../../config/config.php';
require_once __DIR__ . '/../../../includes/TelegramNotifier.php';
require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../vendor/autoload.php';

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Border;

if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['user_id'])) { echo json_encode(['success'=>false,'message'=>'غير مصرح']); exit; }

$employee_id   = isset($_POST['employee_id']) ? (int)$_POST['employee_id'] : (isset($_POST['id']) ? (int)$_POST['id'] : 0);
$month         = isset($_POST['month']) && $_POST['month'] !== '' ? (int)$_POST['month'] : (int)date('m');
$year          = isset($_POST['year']) && $_POST['year'] !== '' ? (int)$_POST['year'] : (int)date('Y');

if ($employee_id <= 0) { echo json_encode(['success'=>false,'message'=>'معرف موظف غير صالح']); exit; }
if ($month < 1) $month = 1; if ($month > 12) $month = 12;
if ($year < 2000) $year = (int)date('Y');

try {
    ob_start();

// ==================== جلب بيانات الموظف ====================
$stmt = $pdo->prepare("
    SELECT e.*, d.department_name, ss.system_name_ar as salary_system_name
    FROM employees e
    LEFT JOIN departments d ON e.department_id = d.id
    LEFT JOIN salary_systems ss ON e.salary_system_id = ss.id
    WHERE e.id = ? AND e.deleted_at IS NULL
");
$stmt->execute([$employee_id]);
$employee = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$employee) { ob_end_clean(); echo json_encode(['success'=>false,'message'=>'الموظف غير موجود']); exit; }

$stmt = $pdo->prepare("
    SELECT ed.*, d.department_name
    FROM employee_departments ed
    LEFT JOIN departments d ON ed.department_id = d.id
    WHERE ed.employee_id = ? AND ed.is_active = 1
    ORDER BY ed.id
");
$stmt->execute([$employee_id]);
$employeeDepartments = $stmt->fetchAll(PDO::FETCH_ASSOC);
if (empty($employeeDepartments)) {
    $departments = $pdo->query("SELECT id, department_name FROM departments WHERE is_active = 1 ORDER BY department_name")->fetchAll(PDO::FETCH_ASSOC);
    $defaultDeptId = $employee['department_id'] ?? ($departments[0]['id'] ?? 0);
    $employeeDepartments[] = [
        'id' => 0, 'employee_id' => $employee_id, 'department_id' => $defaultDeptId,
        'department_name' => '', 'payment_type' => $employee['payment_type'] ?? 'FIXED',
        'base_salary' => $employee['base_salary'] ?? 0, 'hourly_rate' => $employee['hourly_rate'] ?? 0,
        'commission_rate' => $employee['commission_rate'] ?? 0, 'commission_type' => $employee['commission_type'] ?? 'COLLECTED',
        'target_specialties' => $employee['target_specialties'] ?? 0, 'salary' => $employee['salary'] ?? 0,
    ];
}

// ==================== حساب الاستحقاق (مطابق salary_print.php المُصحّح) ====================
$benefitsFirstDay = date('Y-m-01', strtotime("{$year}-{$month}-01"));
$benefitsLastDay  = date('Y-m-t', strtotime("{$year}-{$month}-01"));

if (!function_exists('getDoctorCommissionByDepartment')) {
    function getDoctorCommissionByDepartment($pdo, $doctor_id, $y, $m) {
        $first = date('Y-m-01', strtotime("{$y}-{$m}-01"));
        $last  = date('Y-m-t', strtotime("{$y}-{$m}-01"));
        $result = [];
        try {
            $stmt = $pdo->prepare("
                SELECT ds.department_id,
                       COALESCE(SUM(r.amount_in_usd), 0) as dept_collected,
                       COUNT(DISTINCT r.id) as receipts_count
                FROM receivables r
                INNER JOIN invoices i ON r.invoice_id = i.id
                INNER JOIN patient_visits pv ON i.visit_id = pv.id
                INNER JOIN (
                    SELECT ii.invoice_id, s.department_id
                    FROM invoice_items ii
                    INNER JOIN services s ON ii.service_id = s.id
                    GROUP BY ii.invoice_id, s.department_id
                ) ds ON ds.invoice_id = i.id
                WHERE pv.doctor_id = ?
                    AND r.payment_date BETWEEN ? AND ?
                    AND r.status = 'COMPLETED' AND r.transaction_type = 'PAYMENT'
                    AND r.deleted_at IS NULL AND i.status != 'CANCELLED' AND i.deleted_at IS NULL
                GROUP BY ds.department_id
            ");
            $stmt->execute([$doctor_id, $first, $last]);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $did = (int)$row['department_id'];
                if ($did > 0) $result[$did] = (float)$row['dept_collected'];
            }
        } catch (PDOException $e) { error_log("Error: " . $e->getMessage()); }
        return $result;
    }
}
$commissionByDept = getDoctorCommissionByDepartment($pdo, $employee['id'], $year, $month);

$patientCollectedData = [];
$stmtR = $pdo->prepare("
    SELECT p.id as patient_id, ds.department_id,
           COALESCE(SUM(r.amount_in_usd), 0) as total_collected
    FROM receivables r
    JOIN invoices i ON r.invoice_id = i.id AND i.deleted_at IS NULL AND i.status != 'CANCELLED'
    JOIN patient_visits pv ON i.visit_id = pv.id
    JOIN patients p ON pv.patient_id = p.id
    INNER JOIN (
        SELECT ii.invoice_id, s.department_id
        FROM invoice_items ii
        INNER JOIN services s ON ii.service_id = s.id
        GROUP BY ii.invoice_id, s.department_id
    ) ds ON ds.invoice_id = i.id
    WHERE pv.doctor_id = ? AND r.payment_date BETWEEN ? AND ?
        AND r.status = 'COMPLETED' AND r.transaction_type = 'PAYMENT' AND r.deleted_at IS NULL
    GROUP BY p.id, ds.department_id
");
$stmtR->execute([$employee['id'], $benefitsFirstDay, $benefitsLastDay]);
while ($row = $stmtR->fetch(PDO::FETCH_ASSOC)) {
    $patientCollectedData[(int)$row['patient_id']][(int)$row['department_id']] = (float)$row['total_collected'];
}

$patientsByDept = [];
$deptTotals = [];
foreach ($employeeDepartments as $dept) {
    $deptId   = (int)$dept['department_id'];
    $deptComm = (float)($dept['commission_rate'] ?? 0);
    $patientsByDept[$deptId] = [];
    $deptTotals[$deptId] = ['total_revenue'=>0,'total_collected'=>0,'total_share'=>0,'patient_count'=>0];

    $officialCollected = $commissionByDept[$deptId] ?? 0;
    $officialCommission = $deptComm > 0 ? ($officialCollected * $deptComm / 100) : 0;

    $stmtP = $pdo->prepare("
        SELECT s.department_id, p.id as patient_id,
               CONCAT_WS(' ', p.first_name, NULLIF(p.father_name,''), p.last_name) as patient_name,
               p.patient_number, s.service_name_ar,
               vs.quantity, vs.unit_price, vs.total_price, vs.final_price, vs.js_tooth
        FROM visit_services vs
        JOIN patient_visits pv ON vs.visit_id = pv.id
        JOIN patients p ON pv.patient_id = p.id
        JOIN services s ON vs.service_id = s.id
        WHERE pv.doctor_id = ? AND s.department_id = ? AND YEAR(pv.visit_date) = ? AND MONTH(pv.visit_date) = ?
            AND pv.status = 'COMPLETED'
        ORDER BY p.first_name, vs.id
    ");
    $stmtP->execute([$employee['id'], $deptId, $year, $month]);

    $patientRevenues = [];
    while ($row = $stmtP->fetch(PDO::FETCH_ASSOC)) {
        $pid = (int)$row['patient_id'];
        $finalPrice = (float)($row['final_price'] ?? $row['total_price']);
        if (!isset($patientRevenues[$pid])) {
            $patientRevenues[$pid] = [
                'patient_name'=>$row['patient_name'], 'patient_number'=>$row['patient_number'],
                'services'=>[], 'total_revenue'=>0,
            ];
        }
        $patientRevenues[$pid]['services'][] = [
            'service_name'=>$row['service_name_ar'],
            'quantity'=>(int)$row['quantity'],
            'unit_price'=>(float)$row['unit_price'],
            'total_price'=>$finalPrice,
            'teeth'=> $row['js_tooth'] ?: '',
        ];
        $patientRevenues[$pid]['total_revenue'] += $finalPrice;
    }

    foreach ($patientRevenues as $pid => $pdata) {
        $patientCollected = $patientCollectedData[$pid][$deptId] ?? 0;
        $patientShare     = $patientCollected * $deptComm / 100;
        $patientsByDept[$deptId][$pid] = [
            'patient_name'=>$pdata['patient_name'], 'patient_number'=>$pdata['patient_number'],
            'services'=>$pdata['services'], 'total_revenue'=>$pdata['total_revenue'],
            'total_collected'=>$patientCollected, 'total_share'=>$patientShare,
        ];
        $deptTotals[$deptId]['total_revenue']  += $pdata['total_revenue'];
        $deptTotals[$deptId]['patient_count']++;
    }
    $deptTotals[$deptId]['total_collected'] = $officialCollected;
    $deptTotals[$deptId]['total_share']     = $officialCommission;
}

// ==================== حساب الصافي (ساعات فعلية من الحضور) ====================
$totalBaseAndFixed = 0; $totalCommission = 0; $totalAllCollected = 0;
$whStmt = $pdo->prepare("SELECT COALESCE(SUM(total_hours),0) AS th FROM attachments
    WHERE employee_id=? AND YEAR(work_date)=? AND MONTH(work_date)=? AND source_type='WORK_HOURS' AND deleted_at IS NULL");
$whStmt->execute([$employee_id, $year, $month]);
$actualHours = max((float)$whStmt->fetchColumn(), 1);
foreach ($employeeDepartments as $dept) {
    $deptId = (int)$dept['department_id'];
    $pt = $dept['payment_type'];
    $b  = (float)($dept['base_salary'] ?? 0);
    $h  = (float)($dept['hourly_rate'] ?? 0);
    $dt = $deptTotals[$deptId] ?? ['total_revenue'=>0,'total_collected'=>0,'total_share'=>0];
    if ($pt === 'FIXED' || $pt === 'FIXED_PERCENTAGE') {
        $totalBaseAndFixed += $b;
    } elseif ($pt === 'HOURLY' || $pt === 'HOURLY_PLUS_COMMISSION') {
        $totalBaseAndFixed += $h * $actualHours;
    }
    $totalCommission += $dt['total_share'];
    $totalAllCollected += $dt['total_collected'];
}
$grandTotalBeforeDeductions = $totalBaseAndFixed + $totalCommission;

$transportation_val = (float)($employee['transportation'] ?? 0);
$housing_val        = (float)($employee['housing'] ?? 0);
$allowances_val     = (float)($employee['allowances'] ?? 0);
$other_benefits_val = (float)($employee['other_benefits'] ?? 0);
$totalAllowances    = $transportation_val + $housing_val + $allowances_val + $other_benefits_val;

$grossSalary = $grandTotalBeforeDeductions + $totalAllowances;
$tax_rate    = (float)($employee['tax_rate'] ?? 0);
$taxAmount   = $tax_rate > 0 ? ($grossSalary * $tax_rate / 100) : 0;
$netSalary   = $grossSalary - $taxAmount;

ob_end_clean();

// ==================== بناء ملف الإكسل ====================
$spreadsheet = new Spreadsheet();
$spreadsheet->getProperties()->setTitle('كشف راتب ' . (getSystemSetting('clinic_name_ar','clinic','العيادة')));

// ---------- Sheet 1: الملخص ----------
$sh = $spreadsheet->getActiveSheet();
$sh->setTitle('ملخص الراتب');
$clinicName = getSystemSetting('clinic_name_ar', 'clinic', getSystemSetting('system_name_ar','general','المركز'));

$sh->setCellValue('A1', $clinicName);
$sh->mergeCells('A1:E1')->getStyle('A1')->applyFromArray(['font'=>['bold'=>true,'size'=>14],'alignment'=>['horizontal'=>Alignment::HORIZONTAL_CENTER]]);
$sh->setCellValue('A2', 'كشف راتب الموظف');
$sh->mergeCells('A2:E2')->getStyle('A2')->applyFromArray(['font'=>['bold'=>true,'size'=>12],'alignment'=>['horizontal'=>Alignment::HORIZONTAL_CENTER]]);
$sh->setCellValue('A3', 'الفترة: ' . str_pad($month,2,'0',STR_PAD_LEFT) . ' / ' . $year);
$sh->mergeCells('A3:E3');

$row = 5;
$sh->setCellValue('A'.$row, 'البيان'); $sh->setCellValue('B'.$row, 'القيمة');
$sh->getStyle('A'.$row.':B'.$row)->applyFromArray(['font'=>['bold'=>true,'color'=>['rgb'=>'1A5276']],'fill'=>['fillType'=>Fill::FILL_SOLID,'startColor'=>['rgb'=>'EAF2F8']]]);
$row++;

$empName = trim(($employee['first_name'] ?? '').' '.($employee['father_name'] ?? '').' '.($employee['last_name'] ?? ''));
$rows = [
    ['الاسم الكامل', $empName],
    ['رقم الموظف', $employee['employee_number'] ?? '-'],
    ['القسم', $employee['department_name'] ?? '-'],
    ['المسمى الوظيفي', $employee['job_title_ar'] ?? ($employee['job_title'] ?? '-')],
    ['نوع الدفع', $employee['payment_type'] ?? '-'],
    ['نظام الراتب', $employee['salary_system_name'] ?? '-'],
    ['تاريخ التوظيف', $employee['hire_date'] ?? '-'],
    ['حالة الموظف', $employee['is_active']==1 ? 'نشط' : 'غير نشط'],
];
foreach ($rows as $r) {
    $sh->setCellValue('A'.$row, $r[0]); $sh->setCellValue('B'.$row, $r[1]);
    $row++;
}

$row++; $sh->setCellValue('A'.$row, '=== ملخص المستحقات ==='); $sh->getStyle('A'.$row)->applyFromArray(['font'=>['bold'=>true,'color'=>['rgb'=>'1A5276']]]); $row++;
$sh->setCellValue('A'.$row, 'إجمالي الأقساط (USD)'); $sh->setCellValue('B'.$row, number_format($totalCommission,2)); $row++;
$sh->setCellValue('A'.$row, 'إجمالي المحصل (USD)'); $sh->setCellValue('B'.$row, number_format($totalAllCollected,2)); $row++;
$sh->setCellValue('A'.$row, 'أساسي + ساعات (USD)'); $sh->setCellValue('B'.$row, number_format($totalBaseAndFixed,2)); $row++;
$sh->setCellValue('A'.$row, 'إجمالي قبل الخصومات (USD)'); $sh->setCellValue('B'.$row, number_format($grandTotalBeforeDeductions,2)); $row++;

$row++; $sh->setCellValue('A'.$row, '=== البدلات والإضافات ==='); $sh->getStyle('A'.$row)->applyFromArray(['font'=>['bold'=>true,'color'=>['rgb'=>'1A5276']]]); $row++;
$sh->setCellValue('A'.$row, 'بدل مواصلات'); $sh->setCellValue('B'.$row, number_format($transportation_val,2)); $row++;
$sh->setCellValue('A'.$row, 'بدل سكن'); $sh->setCellValue('B'.$row, number_format($housing_val,2)); $row++;
$sh->setCellValue('A'.$row, 'بدلات أخرى'); $sh->setCellValue('B'.$row, number_format($allowances_val,2)); $row++;
$sh->setCellValue('A'.$row, 'مزايا أخرى'); $sh->setCellValue('B'.$row, number_format($other_benefits_val,2)); $row++;
$sh->setCellValue('A'.$row, 'إجمالي البدلات (USD)'); $sh->setCellValue('B'.$row, number_format($totalAllowances,2)); $row++;

$row++; $sh->setCellValue('A'.$row, '=== الاستقطاعات ==='); $sh->getStyle('A'.$row)->applyFromArray(['font'=>['bold'=>true,'color'=>['rgb'=>'1A5276']]]); $row++;
$sh->setCellValue('A'.$row, 'معدل الضريبة'); $sh->setCellValue('B'.$row, number_format($tax_rate,2).' %'); $row++;
$sh->setCellValue('A'.$row, 'مبلغ الضريبة (USD)'); $sh->setCellValue('B'.$row, number_format($taxAmount,2)); $row++;

$row++; $sh->setCellValue('A'.$row, '=== الصافي ==='); $sh->getStyle('A'.$row)->applyFromArray(['font'=>['bold'=>true,'color'=>['rgb'=>'158D3F']]]); $row++;
$sh->setCellValue('A'.$row, 'صافي الراتب (USD)');
$sh->setCellValue('B'.$row, number_format($netSalary,2));
$sh->getStyle('B'.$row)->applyFromArray(['font'=>['bold'=>true,'size'=>13,'color'=>['rgb'=>'158D3F']]]);
$row++;
$sh->setCellValue('A'.$row, 'تاريخ الإصدار'); $sh->setCellValue('B'.$row, date('Y-m-d')); $row++;
$sh->setCellValue('A'.$row, 'ملاحظة'); $sh->setCellValue('B'.$row, 'تم إنشاء هذا الكشف تلقائيًا عبر بوت تيليجرام');

$sh->getColumnDimension('A')->setWidth(35);
$sh->getColumnDimension('B')->setWidth(30);

// ---------- Sheet 2: تفاصيل الأقساط ----------
$sh2 = new \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet($spreadsheet, 'تفاصيل الأقساط');
$spreadsheet->addSheet($sh2);
$r = 1;
$sh2->setCellValue('A'.$r, 'القسم');
$sh2->setCellValue('B'.$r, 'نوع الدفع');
$sh2->setCellValue('C'.$r, 'إيرادات المرضى');
$sh2->setCellValue('D'.$r, 'المحصل الرسمي');
$sh2->setCellValue('E'.$r, 'نسبة العمولة');
$sh2->setCellValue('F'.$r, 'عمولة القسم');
$sh2->getStyle('A'.$r.':F'.$r)->applyFromArray([
    'font'        => ['bold'=>true,'color'=>['rgb'=>'FFFFFF']],
    'fill'        => ['fillType'=>Fill::FILL_SOLID,'startColor'=>['rgb'=>'1A5276']],
    'alignment'   => ['horizontal'=>Alignment::HORIZONTAL_CENTER],
]);
$r++;
$commissionTotalAll = 0;
foreach ($employeeDepartments as $dept) {
    $deptId = (int)$dept['department_id'];
    $dt = $deptTotals[$deptId] ?? ['total_revenue'=>0,'total_collected'=>0,'total_share'=>0];
    $cr = (float)($dept['commission_rate'] ?? 0);
    $sh2->setCellValue('A'.$r, $dept['department_name'] ?: 'قسم');
    $sh2->setCellValue('B'.$r, $dept['payment_type']);
    $sh2->setCellValue('C'.$r, number_format($dt['total_revenue'],2));
    $sh2->setCellValue('D'.$r, number_format($dt['total_collected'],2));
    $sh2->setCellValue('E'.$r, number_format($cr,2).' %');
    $sh2->setCellValue('F'.$r, number_format($dt['total_share'],2));
    $commissionTotalAll += $dt['total_share'];
    $r++;
}
$sh2->getStyle('C2:F'.$r)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

// ---------- Sheet 3: المرضى ----------
$sh3 = new \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet($spreadsheet, 'بيانات المرضى');
$spreadsheet->addSheet($sh3);
$r = 1;
$sh3->setCellValue('A'.$r, 'القسم'); $sh3->setCellValue('B'.$r, 'اسم المريض'); $sh3->setCellValue('C'.$r, 'رقم الملف');
$sh3->setCellValue('D'.$r, 'الخدمة'); $sh3->setCellValue('E'.$r, 'الكمية');
$sh3->setCellValue('F'.$r, 'سعر الواحد'); $sh3->setCellValue('G'.$r, 'المحصل'); $sh3->setCellValue('H'.$r, 'حصة الموظف');
$sh3->getStyle('A'.$r.':H'.$r)->applyFromArray([
    'font'      => ['bold'=>true,'color'=>['rgb'=>'FFFFFF']],
    'fill'      => ['fillType'=>Fill::FILL_SOLID,'startColor'=>['rgb'=>'1A5276']],
    'alignment' => ['horizontal'=>Alignment::HORIZONTAL_CENTER],
]);
$r++;
foreach ($employeeDepartments as $dept) {
    $deptId = (int)$dept['department_id'];
    $patients = $patientsByDept[$deptId] ?? [];
    foreach ($patients as $pdata) {
        foreach ($pdata['services'] as $svc) {
            $sh3->setCellValue('A'.$r, $dept['department_name'] ?: 'قسم');
            $sh3->setCellValue('B'.$r, $pdata['patient_name']);
            $sh3->setCellValue('C'.$r, $pdata['patient_number']);
            $sh3->setCellValue('D'.$r, $svc['service_name'].($svc['quantity']>1 ? ' (x'.$svc['quantity'].')' : '').($svc['teeth'] ? ' - الأسنان: '.$svc['teeth'] : ''));
            $sh3->setCellValue('E'.$r, number_format($svc['quantity'],0,'.',''));
            $sh3->setCellValue('F'.$r, number_format($svc['unit_price'],2));
            $sh3->setCellValue('G'.$r, number_format($pdata['total_collected'],2));
            $sh3->setCellValue('H'.$r, number_format($pdata['total_share'],2));
            $r++;
        }
    }
}
$sh3->getStyle('C2:H'.$r)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
foreach (range('A','H') as $col) { $sh3->getColumnDimension($col)->setAutoSize(true); }
foreach (range('A','F') as $col) { $sh2->getColumnDimension($col)->setAutoSize(true); }

// ==================== حفظ وإرسال ====================
$tmpFile = tempnam(sys_get_temp_dir(), 'salary_') . '.xlsx';
$writer = new Xlsx($spreadsheet);
$writer->save($tmpFile);

$testMode = !empty($_POST['test_mode']);
if ($testMode) {
    if (ob_get_level() > 0) ob_end_clean();
    echo json_encode(['success'=>true,'test_mode'=>true,'employee_name'=>$empName,'net_salary'=>number_format($netSalary,2)]);
    exit;
}

if (!isset($employee['telegram_chat_id']) || empty($employee['telegram_chat_id'])) {
    $stmt = $pdo->prepare("SELECT telegram_chat_id FROM employees WHERE id = ?");
    $stmt->execute([$employee_id]);
    $employee['telegram_chat_id'] = $stmt->fetchColumn();
}

$months = ['01'=>'يناير','02'=>'فبراير','03'=>'مارس','04'=>'أبريل','05'=>'مايو','06'=>'يونيو','07'=>'يوليو','08'=>'أغسطس','09'=>'سبتمبر','10'=>'أكتوبر','11'=>'نوفمبر','12'=>'ديسمبر'];
$monthName = $months[str_pad($month,2,'0',STR_PAD_LEFT)] ?? $month;

$caption = "📎 <b>كشف راتب - {$empName}</b>\n";
$caption .= "رقم الموظف: {$employee['employee_number']}\n";
$caption .= "الفترة: {$monthName} {$year}\n";
$caption .= "💰 الصافي المستحق: " . number_format($netSalary,2) . " USD\n";
$caption .= "📅 تم الإنشاء: " . date('Y-m-d H:i');

$telegram = new TelegramNotifier($pdo);
$sent = false;
if (!empty($employee['telegram_chat_id'])) {
    $sent = $telegram->sendDocument($employee['telegram_chat_id'], $tmpFile, $caption);
}

// أرسل نسخة للمدير أيضًا
$adminChat = null;
try {
    $stmt = $pdo->query("SELECT setting_value FROM salary_settings WHERE setting_key = 'telegram_admin_chat_id' LIMIT 1");
    $adminChat = $stmt->fetchColumn();
} catch (Exception $e) {}
if ($adminChat && $sent) {
    $telegram->sendDocument($adminChat, $tmpFile, "📎 نسخة كشف راتب - {$empName} ({$employee['employee_number']}) - {$monthName} {$year}");
}

@unlink($tmpFile);

if ($sent) {
    if (ob_get_level() > 0) ob_end_clean();
    echo json_encode(['success'=>true,'message'=>'تم إرسال كشف الراتب كملف Excel بنجاح','employee_name'=>$empName,'net_salary'=>number_format($netSalary,2)]);
} else {
    if (ob_get_level() > 0) ob_end_clean();
    echo json_encode(['success'=>false,'message'=>'فشل إرسال الملف. تأكد من TELEGRAM_BOT_TOKEN وتوفر chat_id للموظف.','debug'=>['chat_id'=>$employee['telegram_chat_id']??null]]);
}

} catch (Exception $e) {
    if (ob_get_level() > 0) ob_end_clean();
    echo json_encode(['success'=>false,'message'=>'خطأ: ' . $e->getMessage()]);
}
