<?php
// pages/salaries/salary_print.php
// صفحة مستقلة لطباعة كشف المستحقات والراتب (ترويسة نظامية)
require_once '../../config/config.php';
require_once '../../includes/TelegramNotifier.php';

if (!isset($_SESSION['user_id'])) {
    echo "<script>window.location.href = '../../logout.php';</script>";
    exit;
}

// Allow entry; detailed permission check after employee_id is parsed

// ==================== دوال مساعدة (مطابقة لصفحة الرواتب) ====================

function formatCurrencySalary($amount) {
    if ($amount === null || $amount === '') return '---';
    return number_format((float)$amount, 2, '.', ',') . ' USD';
}

function getEmployeeTypeTextSalary($type) {
    $texts = [
        'DOCTOR' => 'طبيب',
        'NURSE' => 'ممرض',
        'ADMIN' => 'إداري',
        'ACCOUNTANT' => 'محاسب',
        'RECEPTIONIST' => 'استقبال',
        'LAB_TECH' => 'فني مخبر',
        'TECHNICIAN' => 'فني',
        'PHARMACIST' => 'صيدلي',
        'OTHER' => 'آخر'
    ];
    return $texts[$type] ?? $type;
}

function getPaymentTypeTextSalary($type) {
    $texts = [
        'FIXED' => 'راتب ثابت',
        'HOURLY' => 'بالساعة',
        'PERCENTAGE' => 'نسبة عمولة فقط',
        'HOURLY_PLUS_COMMISSION' => 'ساعات + عمولة',
        'FIXED_PERCENTAGE' => 'راتب ثابت + عمولة'
    ];
    return $texts[$type] ?? $type;
}

function getEmploymentStatusText($status) {
    $texts = [
        'ACTIVE' => 'نشط',
        'INACTIVE' => 'غير نشط',
        'ON_LEAVE' => 'في إجازة',
        'TERMINATED' => 'منتهي الخدمة'
    ];
    return $texts[$status] ?? $status;
}

function formatDateArSalary($date) {
    if (empty($date) || $date === '0000-00-00') return '-';
    $arabicMonths = ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو',
                     'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'];
    $timestamp = strtotime($date);
    if (!$timestamp) return '-';
    $day = date('j', $timestamp);
    $month = $arabicMonths[date('n', $timestamp) - 1];
    $year = date('Y', $timestamp);
    return $day . ' ' . $month . ' ' . $year;
}

function getDoctorActualCommission($pdo, $doctor_id, $year, $month, $commission_type, $commission_rate) {
    $first_day = date('Y-m-01', strtotime("{$year}-{$month}-01"));
    $last_day = date('Y-m-t', strtotime("{$year}-{$month}-01"));
    $commission_amount = 0;
    $details = ['total_revenue' => 0, 'total_collected' => 0, 'invoices_count' => 0, 'receipts_count' => 0];
    try {
        if ($commission_type == 'REVENUE') {
            $stmt = $pdo->prepare("
                SELECT COALESCE(SUM(i.total_amount), 0) as total_revenue, COUNT(DISTINCT i.id) as invoices_count
                FROM invoices i INNER JOIN patient_visits pv ON i.visit_id = pv.id
                WHERE pv.doctor_id = ? AND i.invoice_date BETWEEN ? AND ? AND i.status != 'CANCELLED' AND i.deleted_at IS NULL");
            $stmt->execute([$doctor_id, $first_day, $last_day]);
            $data = $stmt->fetch(PDO::FETCH_ASSOC);
            $details['total_revenue'] = floatval($data['total_revenue']);
            $details['invoices_count'] = intval($data['invoices_count']);
            $commission_amount = $details['total_revenue'] * ($commission_rate / 100);
        } else {
            // COLLECTED: sum receipts in period
            $stmt = $pdo->prepare("
                SELECT 
                    COALESCE(SUM(r.amount_in_usd), 0) as total_collected,
                    COUNT(DISTINCT r.id) as receipts_count
                FROM receivables r 
                INNER JOIN invoices i ON r.invoice_id = i.id 
                INNER JOIN patient_visits pv ON i.visit_id = pv.id
                WHERE pv.doctor_id = ? AND r.payment_date BETWEEN ? AND ? 
                    AND r.status = 'COMPLETED' AND r.transaction_type = 'PAYMENT'
                    AND r.deleted_at IS NULL
                    AND i.status != 'CANCELLED' AND i.deleted_at IS NULL");
            $stmt->execute([$doctor_id, $first_day, $last_day]);
            $data = $stmt->fetch(PDO::FETCH_ASSOC);
            $details['total_collected'] = floatval($data['total_collected']);
            $details['receipts_count'] = intval($data['receipts_count']);
            $commission_amount = $details['total_collected'] * ($commission_rate / 100);
}
    } catch (PDOException $e) { error_log("Error calculating doctor commission: " . $e->getMessage()); }
    return ['amount' => $commission_amount, 'details' => $details];
}

function getDoctorCommissionByDepartment($pdo, $doctor_id, $year, $month, $commission_type) {
    $first_day = date('Y-m-01', strtotime("{$year}-{$month}-01"));
    $last_day = date('Y-m-t', strtotime("{$year}-{$month}-01"));
    $result = [];
    try {
        if ($commission_type == 'REVENUE') {
            $stmt = $pdo->prepare("
                SELECT 
                    ds.department_id,
                    COALESCE(SUM(i.total_amount), 0) as dept_collected,
                    COUNT(DISTINCT i.id) as invoices_count
                FROM invoices i
                INNER JOIN patient_visits pv ON i.visit_id = pv.id
                INNER JOIN (
                    SELECT ii.invoice_id, s.department_id
                    FROM invoice_items ii
                    INNER JOIN services s ON ii.service_id = s.id
                    GROUP BY ii.invoice_id, s.department_id
                ) ds ON ds.invoice_id = i.id
                WHERE pv.doctor_id = ? 
                    AND i.invoice_date BETWEEN ? AND ? 
                    AND i.status != 'CANCELLED' AND i.deleted_at IS NULL
                GROUP BY ds.department_id
            ");
        } else {
            // COLLECTED: sum receipts in period, grouped by department
            $stmt = $pdo->prepare("
                SELECT 
                    ds.department_id,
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
                    AND r.status = 'COMPLETED' 
                    AND r.transaction_type = 'PAYMENT'
                    AND r.deleted_at IS NULL
                    AND i.status != 'CANCELLED' AND i.deleted_at IS NULL
                GROUP BY ds.department_id
            ");
        }
        $stmt->execute([$doctor_id, $first_day, $last_day]);
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $deptId = (int)$row['department_id'];
            if ($deptId > 0) {
                $result[$deptId] = (float)$row['dept_collected'];
            }
        }
    } catch (PDOException $e) { error_log("Error: " . $e->getMessage()); }
    return $result;
}

/**
 * بناء تفاصيل كشف الراتب حسب الفاتورة والإيصالات
 * - COLLECTED: جلب سندات القبض خلال الفترة ثم الفواتير المرتبطة بها بغض النظر عن تاريخ الفاتورة
 *   المحصل = مجموع سندات القبض للفترة لكل فاتورة، قيمة الفاتورة = total_amount
 *   المدفوع قبل الفترة = paid_amount - المحصل (عمود عرض فقط)
 *   + عرض الفواتير خلال الفترة التي ليس لها سندات قبض (المحصل = 0)
 * - REVENUE: الفواتير خلال الفترة ومجموع total_amount
 */
function getDoctorInvoiceBreakdown($pdo, $doctor_id, $year, $month, $commission_type, $deptRates) {
    $first_day = date('Y-m-01', strtotime("{$year}-{$month}-01"));
    $last_day = date('Y-m-t', strtotime("{$year}-{$month}-01"));
    $invoices = [];
    $totals = [];
    try {
        if ($commission_type == 'REVENUE') {
            $stmt = $pdo->prepare("
                SELECT
                    i.id as invoice_id, i.invoice_number, i.total_amount, i.paid_amount,
                    ds.department_id,
                    CONCAT_WS(' ', p.first_name, NULLIF(p.father_name,''), p.last_name) as patient_name,
                    p.patient_number,
                    i.total_amount as collected
                FROM invoices i
                INNER JOIN patient_visits pv ON i.visit_id = pv.id
                INNER JOIN patients p ON pv.patient_id = p.id
                INNER JOIN (
                    SELECT ii.invoice_id, s.department_id
                    FROM invoice_items ii
                    INNER JOIN services s ON ii.service_id = s.id
                    GROUP BY ii.invoice_id, s.department_id
                ) ds ON ds.invoice_id = i.id
                WHERE pv.doctor_id = ? AND i.invoice_date BETWEEN ? AND ?
                    AND i.status != 'CANCELLED' AND i.deleted_at IS NULL
                GROUP BY i.id, ds.department_id
                ORDER BY i.invoice_number
            ");
            $stmt->execute([$doctor_id, $first_day, $last_day]);
        } else {
            $stmt = $pdo->prepare("
                SELECT
                    r.invoice_id, i.invoice_number, i.total_amount, i.paid_amount,
                    ds.department_id,
                    CONCAT_WS(' ', p.first_name, NULLIF(p.father_name,''), p.last_name) as patient_name,
                    p.patient_number,
                    COALESCE(SUM(r.amount_in_usd), 0) as collected
                FROM receivables r
                INNER JOIN invoices i ON r.invoice_id = i.id
                INNER JOIN patient_visits pv ON i.visit_id = pv.id
                INNER JOIN patients p ON pv.patient_id = p.id
                INNER JOIN (
                    SELECT ii.invoice_id, s.department_id
                    FROM invoice_items ii
                    INNER JOIN services s ON ii.service_id = s.id
                    GROUP BY ii.invoice_id, s.department_id
                ) ds ON ds.invoice_id = i.id
                WHERE pv.doctor_id = ? AND r.payment_date BETWEEN ? AND ?
                    AND r.status = 'COMPLETED' AND r.transaction_type = 'PAYMENT'
                    AND r.deleted_at IS NULL
                    AND i.status != 'CANCELLED' AND i.deleted_at IS NULL
                GROUP BY r.invoice_id, ds.department_id

                UNION ALL

                SELECT
                    i.id as invoice_id, i.invoice_number, i.total_amount, i.paid_amount,
                    ds.department_id,
                    CONCAT_WS(' ', p.first_name, NULLIF(p.father_name,''), p.last_name) as patient_name,
                    p.patient_number,
                    0.00 as collected
                FROM invoices i
                INNER JOIN patient_visits pv ON i.visit_id = pv.id
                INNER JOIN patients p ON pv.patient_id = p.id
                INNER JOIN (
                    SELECT ii.invoice_id, s.department_id
                    FROM invoice_items ii
                    INNER JOIN services s ON ii.service_id = s.id
                    GROUP BY ii.invoice_id, s.department_id
                ) ds ON ds.invoice_id = i.id
                WHERE pv.doctor_id = ? AND i.invoice_date BETWEEN ? AND ?
                    AND i.status != 'CANCELLED' AND i.deleted_at IS NULL
                    AND NOT EXISTS (
                        SELECT 1 FROM receivables r2
                        WHERE r2.invoice_id = i.id AND r2.status = 'COMPLETED'
                          AND r2.transaction_type = 'PAYMENT' AND r2.deleted_at IS NULL
                    )
                GROUP BY i.id, ds.department_id
                ORDER BY invoice_number
            ");
            $stmt->execute([$doctor_id, $first_day, $last_day, $doctor_id, $first_day, $last_day]);
        }
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $deptId = (int)$row['department_id'];
            $invId = (int)$row['invoice_id'];
            $total = (float)$row['total_amount'];
            $collected = (float)$row['collected'];
            $paidBefore = max(0, (float)$row['paid_amount'] - $collected);
            $rate = (float)($deptRates[$deptId] ?? 0);
            $share = $collected * $rate / 100;
            $patientName = trim($row['patient_name'] ?? '');
            if ($patientName === '') $patientName = '---';
            if (!isset($invoices[$deptId][$invId])) {
                $invoices[$deptId][$invId] = [
                    'patient_name' => $patientName,
                    'patient_number' => $row['patient_number'] ?? '---',
                    'invoice_id' => $invId,
                    'invoice_number' => $row['invoice_number'] ?? '---',
                    'services' => [],
                    'invoice_total' => $total,
                    'total_collected' => $collected,
                    'paid_before' => $paidBefore,
                    'total_share' => $share,
                ];
            }
            if (!isset($totals[$deptId])) {
                $totals[$deptId] = ['total_revenue' => 0, 'total_collected' => 0, 'total_share' => 0, 'paid_before' => 0, 'patient_count' => 0];
            }
            $totals[$deptId]['total_revenue'] += $total;
            $totals[$deptId]['total_collected'] += $collected;
            $totals[$deptId]['total_share'] += $share;
            $totals[$deptId]['paid_before'] += $paidBefore;
            $totals[$deptId]['patient_count']++;
        }
    } catch (PDOException $e) { error_log("Error building invoice breakdown: " . $e->getMessage()); }
    return ['invoices' => $invoices, 'totals' => $totals];
}

// ==================== جلب بيانات الموظف ====================
$employee_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$benefits_month = isset($_GET['benefits_month']) ? (int)$_GET['benefits_month'] : (int)date('m');
$benefits_year = isset($_GET['benefits_year']) ? (int)$_GET['benefits_year'] : (int)date('Y');
if ($benefits_month < 1) $benefits_month = 1;
if ($benefits_month > 12) $benefits_month = 12;
if ($benefits_year < 2000) $benefits_year = (int)date('Y');
if ($benefits_year > 2100) $benefits_year = (int)date('Y');

if ($employee_id <= 0) {
    header('Location: salaries.php');
    exit;
}

$myEmployeeId = (int)($_SESSION['employee_id'] ?? 0);
$isSalaryEditor = isAdminOrAccountant() || hasPermission('hr', 'allow_edit') || hasPermission('hr', 'manage') || hasPermission('employees', 'allow_edit');
if (!$isSalaryEditor && $myEmployeeId !== $employee_id) {
    echo "<script>window.location.href = '../../unauthorized.php';</script>";
    exit;
}

$employee = null;
$employeeDepartments = [];
$stmt = $pdo->prepare("
    SELECT e.*,
           d.department_name,
           ss.system_name_ar as salary_system_name
    FROM employees e
    LEFT JOIN departments d ON e.department_id = d.id
    LEFT JOIN salary_systems ss ON e.salary_system_id = ss.id
    WHERE e.id = ? AND e.deleted_at IS NULL
");
$stmt->execute([$employee_id]);
$employee = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$employee) {
    header('Location: salaries.php');
    exit;
}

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
    $departments = [];
    $stmtD = $pdo->query("SELECT id, department_name FROM departments WHERE is_active = 1 ORDER BY department_name");
    $departments = $stmtD->fetchAll(PDO::FETCH_ASSOC);
    $defaultDeptId = $employee['department_id'] ?? ($departments[0]['id'] ?? 0);
    $employeeDepartments[] = [
        'id' => 0,
        'employee_id' => $employee_id,
        'department_id' => $defaultDeptId,
        'department_name' => '',
        'payment_type' => $employee['payment_type'] ?? 'FIXED',
        'base_salary' => $employee['base_salary'] ?? 0,
        'hourly_rate' => $employee['hourly_rate'] ?? 0,
        'commission_rate' => $employee['commission_rate'] ?? 0,
        'commission_type' => $employee['commission_type'] ?? 'COLLECTED',
        'target_specialties' => $employee['target_specialties'] ?? 0,
        'salary' => $employee['salary'] ?? 0,
    ];
}

// ==================== حساب الاستحقاق (نفس منطق الصفحة المُصحَّح) ====================
$benefitsFirstDay = date('Y-m-01', strtotime("{$benefits_year}-{$benefits_month}-01"));
$benefitsLastDay = date('Y-m-t', strtotime("{$benefits_year}-{$benefits_month}-01"));

$commissionByDept = getDoctorCommissionByDepartment($pdo, $employee['id'], $benefits_year, $benefits_month, $employee['commission_type'] ?? 'COLLECTED');

// بناء تفاصيل الكشف حسب الفاتورة والإيصالات (الآلية المُصحَّحة)
$deptRates = [];
foreach ($employeeDepartments as $dd) {
    $deptRates[(int)$dd['department_id']] = (float)($dd['commission_rate'] ?? 0);
}
$breakdown = getDoctorInvoiceBreakdown($pdo, $employee['id'], $benefits_year, $benefits_month, $employee['commission_type'] ?? 'COLLECTED', $deptRates);
$patientsByDept = $breakdown['invoices'];
$deptTotals = $breakdown['totals'];

// ==================== إعدادات الترويسة ====================
$printDate = date('Y-m-d');
$printTime = date('H:i');

$printLogo = getSystemSetting('print_logo', 'print', '');
$clinicName = getSystemSetting('clinic_name_ar', 'clinic', getSystemSetting('system_name_ar', 'general', 'المركز'));
$clinicAddress = getSystemSetting('clinic_address', 'clinic', '');
$clinicPhone = getSystemSetting('clinic_phone', 'clinic', '');
$clinicMobile = getSystemSetting('clinic_mobile', 'clinic', '');
$clinicEmail = getSystemSetting('clinic_email', 'clinic', '');
$clinicWebsite = getSystemSetting('clinic_website', 'clinic', '');
$clinicTaxNum = getSystemSetting('clinic_tax_number', 'clinic', '');
$clinicRegNum = getSystemSetting('clinic_commercial_register', 'clinic', '');
$footerText = getSystemSetting('report_footer_text', 'reports', '');
$logoPath = !empty($printLogo) && file_exists(dirname(__DIR__, 2) . '/' . $printLogo) ? BASE_URL . '/' . $printLogo : '';

$periodLabel = str_pad($benefits_month, 2, '0', STR_PAD_LEFT) . ' / ' . $benefits_year;
$employeeFullName = trim(($employee['first_name'] ?? '') . ' ' . ($employee['father_name'] ?? '') . ' ' . ($employee['last_name'] ?? ''));
$paymentType = $employee['payment_type'];
$allowances_val = (float)($employee['allowances'] ?? 0);
$transportation_val = (float)($employee['transportation'] ?? 0);
$housing_val = (float)($employee['housing'] ?? 0);
$other_benefits_val = (float)($employee['other_benefits'] ?? 0);
$tax_rate = (float)($employee['tax_rate'] ?? 0);
$total_allowances = $allowances_val + $transportation_val + $housing_val + $other_benefits_val;
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<title>كشف المستحقات والراتب — <?php echo htmlspecialchars($employeeFullName); ?></title>
<style>
    * { box-sizing: border-box; }
    body { font-family: 'Segoe UI', Tahoma, Arial, sans-serif; margin: 0; padding: 0; background: #fff; color: #222; font-size: 12px; direction: rtl; }
    .page { max-width: 210mm; margin: 0 auto; padding: 10mm 12mm; }
    /* الترويسة */
    .letterhead { direction: rtl; margin-bottom: 14px; }
    .letterhead-top { display: flex; align-items: flex-start; justify-content: space-between; gap: 15px; }
    .letterhead-logo { flex-shrink: 0; }
    .letterhead-logo img { width: 75px; height: 75px; object-fit: contain; }
    .letterhead-info { text-align: right; flex: 1; }
    .letterhead-clinic-name { font-size: 23px; font-weight: 800; color: #1a5276; margin-bottom: 3px; }
    .letterhead-details { font-size: 11px; color: #555; line-height: 1.8; }
    .letterhead-details span { margin-left: 12px; white-space: nowrap; }
    .letterhead-divider { border-top: 3px solid #1a5276; margin: 10px 0; }
    .letterhead-title-area { text-align: center; margin: 8px 0; }
    .letterhead-title { font-size: 19px; font-weight: 800; color: #2c3e50; }
    .letterhead-period { font-size: 13px; color: #555; margin-top: 3px; }
    .letterhead-thin-line { border-top: 1px solid #999; margin: 8px 0; }
    /* شريط بيانات الموظف */
    .emp-info-bar { border: 1px solid #bbb; padding: 7px 14px; margin-bottom: 12px; background: #f5f7fa; font-size: 12px; display: flex; flex-wrap: wrap; justify-content: space-between; gap: 6px 12px; direction: rtl; }
    .emp-info-bar span { white-space: nowrap; }
    /* الجدول */
    table.salary-print-table { width: 100%; border-collapse: collapse; font-size: 12px; margin-bottom: 12px; }
    .salary-print-table th { background: #1a5276; color: #fff; padding: 7px 10px; text-align: center; border: 1px solid #1a5276; }
    .salary-print-table td { padding: 6px 10px; border: 1px solid #ccc; vertical-align: top; }
    .salary-print-table .cat-head td { background: #eaf2f8; font-weight: 700; font-size: 13px; }
    .salary-print-table .total-row td { background: #d5f5e3; font-weight: 700; }
    .salary-print-table .net-row td { background: #abebc6; font-weight: 700; }
    .salary-print-table .base-row td { background: #fef9e7; }
    .salary-print-table .sub { font-size: 11px; color: #555; }
    .right { text-align: right; }
    .center { text-align: center; }
    .text-success { color: #166534; }
    .text-danger { color: #b91c1c; }
    /* التوقيعات */
    .signatures { display: flex; justify-content: space-between; gap: 20px; margin: 26px 0 18px; direction: rtl; }
    .signature-box { flex: 1; text-align: center; }
    .signature-line { border-top: 1px solid #333; margin-top: 34px; padding-top: 6px; font-size: 12px; font-weight: 700; }
    /* التذييل */
    .salary-print-footer { text-align: center; font-size: 10px; color: #888; border-top: 1px solid #ccc; padding-top: 8px; margin-top: 6px; direction: rtl; }
    .toolbar { text-align: center; margin: 10px 0 20px; display: flex; gap: 10px; justify-content: center; flex-wrap: wrap; }
    .toolbar button { padding: 8px 22px; font-size: 14px; cursor: pointer; border: none; border-radius: 6px; color: #fff; transition: opacity 0.2s; }
    .toolbar button:hover { opacity: 0.85; }
    .toolbar button:disabled { opacity: 0.5; cursor: not-allowed; }
    .btn-print { background: #6c757d; }
    .btn-bot { background: var(--info, #0d6efd); }
    .btn-excel { background: #2e7d32; }
    @page { size: A4 portrait; margin: 0.5cm; }
    @media print {
        .toolbar { display: none; }
        body { background: #fff; }
    }
</style>
</head>
<body>
<div class="page">

    <div class="toolbar">
        <button onclick="window.print()" class="btn-print">🖨️ طباعة</button>
        <button onclick="sendSalaryPrintBot(<?= $employee_id ?>, <?= $benefits_month ?>, <?= $benefits_year ?>)" class="btn-bot" id="btnPrintBot">📨 إرسال عبر البوت</button>
        <button onclick="sendSalaryPrintExcel(<?= $employee_id ?>, <?= $benefits_month ?>, <?= $benefits_year ?>)" class="btn-excel" id="btnPrintExcel">📎 إرسال كشف Excel</button>
    </div>

    <!-- ===== الترويسة النظامية ===== -->
    <div class="letterhead">
        <div class="letterhead-top">
            <?php if (!empty($logoPath)): ?>
            <div class="letterhead-logo"><img src="<?php echo htmlspecialchars($logoPath); ?>" alt="شعار المنشأة"></div>
            <?php endif; ?>
            <div class="letterhead-info">
                <div class="letterhead-clinic-name"><?php echo htmlspecialchars($clinicName); ?></div>
                <div class="letterhead-details">
                    <div><?php echo htmlspecialchars($clinicAddress); ?></div>
                    <div>
                        <?php if (!empty($clinicPhone)): ?><span>هاتف: <?php echo htmlspecialchars($clinicPhone); ?></span><?php endif; ?>
                        <?php if (!empty($clinicMobile)): ?><span>جوال: <?php echo htmlspecialchars($clinicMobile); ?></span><?php endif; ?>
                        <?php if (!empty($clinicEmail)): ?><span>بريد: <?php echo htmlspecialchars($clinicEmail); ?></span><?php endif; ?>
                        <?php if (!empty($clinicWebsite)): ?><span>ويب: <?php echo htmlspecialchars($clinicWebsite); ?></span><?php endif; ?>
                    </div>
                    <div>
                        <?php if (!empty($clinicTaxNum)): ?><span>الرقم الضريبي: <?php echo htmlspecialchars($clinicTaxNum); ?></span><?php endif; ?>
                        <?php if (!empty($clinicRegNum)): ?><span>السجل التجاري: <?php echo htmlspecialchars($clinicRegNum); ?></span><?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
        <div class="letterhead-divider"></div>
        <div class="letterhead-title-area">
            <div class="letterhead-title">كشف بالمستحقات والراتب</div>
            <div class="letterhead-period">عن الفترة: شهر <?php echo $periodLabel; ?></div>
        </div>
        <div class="letterhead-thin-line"></div>
    </div>

    <!-- ===== بيانات الموظف ===== -->
    <div class="emp-info-bar">
        <span><strong>اسم الموظف:</strong> <?php echo htmlspecialchars($employeeFullName); ?></span>
        <span><strong>الرقم الوظيفي:</strong> <?php echo htmlspecialchars($employee['employee_number'] ?? '—'); ?></span>
        <span><strong>المسمى الوظيفي:</strong> <?php echo htmlspecialchars($employee['job_title_ar'] ?? $employee['job_title'] ?? '—'); ?></span>
        <span><strong>القسم:</strong> <?php echo htmlspecialchars($employee['department_name'] ?? '—'); ?></span>
        <span><strong>نوع الموظف:</strong> <?php echo getEmployeeTypeTextSalary($employee['employee_type']); ?></span>
        <span><strong>نظام الدفع:</strong> <?php echo getPaymentTypeTextSalary($paymentType); ?></span>
        <span><strong>تاريخ التعيين:</strong> <?php echo formatDateArSalary($employee['hire_date']); ?></span>
        <span><strong>الحالة:</strong> <?php echo getEmploymentStatusText($employee['employment_status'] ?? 'ACTIVE'); ?></span>
        <span><strong>الفترة:</strong> <?php echo $periodLabel; ?></span>
    </div>

    <!-- ===== جدول الاستحقاق ===== -->
    <table class="salary-print-table">
        <thead>
            <tr>
                <th style="width:45%;">المريض / الخدمة</th>
                <th class="center">قيمة الفاتورة</th>
                <th class="center">المحصل</th>
                <th class="center">المدفوع قبل الفترة</th>
                <th class="center">حصة الطبيب</th>
            </tr>
        </thead>
        <tbody>
            <?php
            $totalBaseAndFixed = 0;
            $totalCommission = 0;
            $totalAllCollected = 0;
            $totalPaidBefore = 0;

            foreach ($employeeDepartments as $dept):
                $deptId = (int)$dept['department_id'];
                $deptName = $dept['department_name'] ?? 'قسم';
                $pt = $dept['payment_type'];
                $b = (float)($dept['base_salary'] ?? 0);
                $h = (float)($dept['hourly_rate'] ?? 0);
                $cr = (float)($dept['commission_rate'] ?? 0);
                $ct = $dept['commission_type'] ?? 'COLLECTED';
                $ht = $h * 160;

                $dt = $deptTotals[$deptId] ?? ['total_revenue' => 0, 'total_collected' => 0, 'total_share' => 0, 'paid_before' => 0];
                $patients = $patientsByDept[$deptId] ?? [];

                $commLabel = match($ct) {
                    'REVENUE' => 'نسبة من الإيرادات',
                    'PROCEDURE' => 'قيمة ثابتة لكل إجراء',
                    default => 'نسبة من المحصل'
                };
            ?>
            <tr class="cat-head">
                <td colspan="5"><?php echo htmlspecialchars($deptName); ?> — <?php echo getPaymentTypeTextSalary($pt); ?><?php if ($cr > 0): ?> (<?php echo $cr; ?>% <?php echo $commLabel; ?>)<?php endif; ?></td>
            </tr>

            <?php if (!empty($patients)): ?>
                <?php foreach ($patients as $pid => $pdata): ?>
                <tr>
                    <td>
                        <strong><?php echo htmlspecialchars($pdata['patient_name']); ?></strong>
                        <small class="sub"> — #<?php echo htmlspecialchars($pdata['patient_number']); ?></small>
                        <br><span class="sub">🧾 <?php echo htmlspecialchars($pdata['invoice_number']); ?></span>
                        <?php foreach ($pdata['services'] as $svc): ?>
                        <br><span class="sub">• <?php echo htmlspecialchars($svc['service_name']); ?>
                            <?php if ($svc['quantity'] > 1): ?>(×<?php echo $svc['quantity']; ?>)<?php endif; ?>
                            <?php if ($svc['teeth']): ?>(الأسنان: <?php echo htmlspecialchars($svc['teeth']); ?>)<?php endif; ?>
                        </span>
                        <?php endforeach; ?>
                    </td>
                    <td class="center"><?php echo formatCurrencySalary($pdata['invoice_total']); ?></td>
                    <td class="center"><?php echo formatCurrencySalary($pdata['total_collected']); ?></td>
                    <td class="center"><?php echo $ct === 'REVENUE' ? '—' : formatCurrencySalary($pdata['paid_before']); ?></td>
                    <td class="center"><?php echo formatCurrencySalary($pdata['total_share']); ?></td>
                </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr><td colspan="5" class="center sub">لا توجد خدمات لهذا القسم في الفترة المحددة</td></tr>
            <?php endif; ?>

            <?php if ($pt === 'FIXED' || $pt === 'FIXED_PERCENTAGE'): ?>
            <tr class="base-row">
                <td><strong>الراتب الأساسي</strong></td>
                <td class="center"><?php echo formatCurrencySalary($b); ?></td>
                <td class="center">—</td>
                <td class="center">—</td>
                <td class="center"><?php echo formatCurrencySalary($b); ?></td>
            </tr>
            <?php $totalBaseAndFixed += $b; ?>
            <?php elseif ($pt === 'HOURLY' || $pt === 'HOURLY_PLUS_COMMISSION'): ?>
            <tr class="base-row">
                <td><strong>أجر الساعة (<?php echo formatCurrencySalary($h); ?> × 160)</strong></td>
                <td class="center"><?php echo formatCurrencySalary($ht); ?></td>
                <td class="center">—</td>
                <td class="center">—</td>
                <td class="center"><?php echo formatCurrencySalary($ht); ?></td>
            </tr>
            <?php $totalBaseAndFixed += $ht; ?>
            <?php endif; ?>

            <tr>
                <td><strong>إجمالي المحصل — <?php echo htmlspecialchars($deptName); ?></strong></td>
                <td class="center"><strong><?php echo formatCurrencySalary($dt['total_revenue']); ?></strong></td>
                <td class="center text-success"><strong><?php echo formatCurrencySalary($dt['total_collected']); ?></strong></td>
                <td class="center"><strong><?php echo $ct === 'REVENUE' ? '—' : formatCurrencySalary($dt['paid_before']); ?></strong></td>
                <td class="center"><strong><?php echo formatCurrencySalary($dt['total_share']); ?></strong></td>
            </tr>
            <?php
                $totalCommission += $dt['total_share'];
                $totalAllCollected += $dt['total_collected'];
                if ($ct !== 'REVENUE') $totalPaidBefore += $dt['paid_before'] ?? 0;
            ?>
            <?php endforeach; ?>

            <tr class="total-row">
                <td><strong>إجمالي جميع الأقسام</strong></td>
                <td class="center"><strong><?php echo formatCurrencySalary(array_sum(array_column($deptTotals, 'total_revenue'))); ?></strong></td>
                <td class="center text-success"><strong><?php echo formatCurrencySalary($totalAllCollected); ?></strong></td>
                <td class="center"><strong><?php echo formatCurrencySalary($totalPaidBefore); ?></strong></td>
                <td class="center"><strong><?php echo formatCurrencySalary($totalCommission); ?></strong></td>
            </tr>

            <?php $grandTotalBeforeDeductions = $totalBaseAndFixed + $totalCommission; ?>
            <tr class="total-row">
                <td><strong>إجمالي المستحقات = أساسي (<?php echo formatCurrencySalary($totalBaseAndFixed); ?>) + عمولات (<?php echo formatCurrencySalary($totalCommission); ?>)</strong></td>
                <td class="center" colspan="4"><strong style="font-size:1.1em;"><?php echo formatCurrencySalary($grandTotalBeforeDeductions); ?></strong></td>
            </tr>

            <?php if ($total_allowances > 0): ?>
            <tr class="cat-head"><td colspan="5"><strong>البدلات والإضافات</strong></td></tr>
            <?php if ($transportation_val > 0): ?>
            <tr><td>بدل مواصلات</td><td class="center"><?php echo formatCurrencySalary($transportation_val); ?></td><td class="center">—</td><td class="center">—</td><td class="center"><?php echo formatCurrencySalary($transportation_val); ?></td></tr>
            <?php endif; ?>
            <?php if ($housing_val > 0): ?>
            <tr><td>بدل سكن</td><td class="center"><?php echo formatCurrencySalary($housing_val); ?></td><td class="center">—</td><td class="center">—</td><td class="center"><?php echo formatCurrencySalary($housing_val); ?></td></tr>
            <?php endif; ?>
            <?php if ($allowances_val > 0): ?>
            <tr><td>بدلات أخرى</td><td class="center"><?php echo formatCurrencySalary($allowances_val); ?></td><td class="center">—</td><td class="center">—</td><td class="center"><?php echo formatCurrencySalary($allowances_val); ?></td></tr>
            <?php endif; ?>
            <?php if ($other_benefits_val > 0): ?>
            <tr><td>مزايا أخرى</td><td class="center"><?php echo formatCurrencySalary($other_benefits_val); ?></td><td class="center">—</td><td class="center">—</td><td class="center"><?php echo formatCurrencySalary($other_benefits_val); ?></td></tr>
            <?php endif; ?>
            <?php endif; ?>

            <?php $grossSalary = $grandTotalBeforeDeductions + $total_allowances; ?>
            <?php $taxAmount = $tax_rate > 0 ? ($grossSalary * $tax_rate / 100) : 0; ?>

            <?php if ($tax_rate > 0): ?>
            <tr class="cat-head"><td colspan="5"><strong>الخصومات</strong></td></tr>
            <tr><td>الضريبة (<?php echo $tax_rate; ?>%)</td><td class="center text-danger">- <?php echo formatCurrencySalary($taxAmount); ?></td><td class="center">—</td><td class="center">—</td><td class="center text-danger">- <?php echo formatCurrencySalary($taxAmount); ?></td></tr>
            <?php endif; ?>

            <?php $netSalary = $grossSalary - $taxAmount; ?>
            <tr class="net-row">
                <td><strong>صافي الراتب المستحق</strong></td>
                <td class="center" colspan="4"><strong style="font-size:1.25em;color:#166534;"><?php echo formatCurrencySalary($netSalary); ?></strong></td>
            </tr>
        </tbody>
    </table>

    <!-- ===== التوقيعات ===== -->
    <div class="signatures">
        <div class="signature-box">
            <div>إعداد المحاسب</div>
            <div class="signature-line">الاسم / التوقيع</div>
        </div>
        <div class="signature-box">
            <div>اعتماد المدير</div>
            <div class="signature-line">الاسم / التوقيع</div>
        </div>
        <div class="signature-box">
            <div>توقيع الموظف</div>
            <div class="signature-line">الاسم / التوقيع</div>
        </div>
    </div>

    <div class="salary-print-footer">
        <?php echo htmlspecialchars($footerText); ?><br>
        <span>تمت الطباعة في: <?php echo $printDate; ?> الساعة <?php echo $printTime; ?></span>
    </div>
</div>

<script>
    var csrfToken = '<?php echo generateCSRFToken(); ?>';
    window.onload = function () {
        setTimeout(function () { window.print(); }, 400);
    };

    function sendSalaryPrintBot(id, month, year) {
        if (!confirm('هل أنت متأكد من إرسال كشف الراتب عبر البوت؟')) return;
        var btn = document.getElementById('btnPrintBot');
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> جاري الإرسال...';

        fetch('ajax/send_salary_bot.php', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'X-CSRF-Token': csrfToken || ''
            },
            body: 'employee_id=' + id + '&month=' + (month || '') + '&year=' + (year || '')
        })
        .then(r => r.text())
        .then(text => {
            try { return JSON.parse(text); }
            catch(e) { throw new Error('استجابة غير صالحة من السيرفر: ' + text.substring(0, 200)); }
        })
        .then(data => {
            if (data.success) alert('✅ ' + (data.message || 'تم الإرسال بنجاح'));
            else alert('⚠️ ' + (data.message || 'فشل الإرسال'));
        })
        .catch(e => alert('❌ خطأ: ' + e.message))
        .finally(() => {
            btn.disabled = false;
            btn.innerHTML = '📨 إرسال عبر البوت';
        });
    }

    function sendSalaryPrintExcel(id, month, year) {
        if (!confirm('هل أنت متأكد من إرسال كشف الراتب بصيغة Excel عبر البوت؟')) return;
        var btn = document.getElementById('btnPrintExcel');
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> جاري الإرسال...';

        var formData = new FormData();
        formData.append('employee_id', id);
        formData.append('month', month || '');
        formData.append('year', year || '');

        fetch('ajax/send_salary_excel.php', {
            method: 'POST',
            headers: { 
                'X-CSRF-Token': csrfToken || '',
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: formData
        })
        .then(r => r.text())
        .then(text => {
            try { return JSON.parse(text); }
            catch(e) { throw new Error('استجابة غير صالحة من السيرفر: ' + text.substring(0, 200)); }
        })
        .then(data => {
            if (data.success) alert('✅ ' + (data.message || 'تم إرسال كشف الراتب بصيغة Excel بنجاح'));
            else alert('⚠️ ' + (data.message || 'فشل الإرسال'));
        })
        .catch(e => alert('❌ خطأ: ' + e.message))
        .finally(() => {
            btn.disabled = false;
            btn.innerHTML = '📎 إرسال كشف Excel';
        });
    }
</script>
</body>
</html>
