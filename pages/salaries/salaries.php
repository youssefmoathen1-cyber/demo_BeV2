<?php
// pages/salaries/salaries.php
/**
 * صفحة إدارة الرواتب - متكاملة
 * الإصدار: 2.0.0
 * التاريخ: 2026-06-01
 * الوظائف: عرض، تعديل، عرض تفاصيل، تصحيح جماعي
 * أنظمة الدفع: راتب ثابت، بالساعة، عمولة فقط، ثابت + عمولة
 */

require_once '../../config/config.php';

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    echo "<script>window.location.href = '../../logout.php';</script>";
    exit;
}

// ==================== صلاحيات الوصول ====================
// كل طبيب/موظف/فني يمكنه دخول الصفحة وعرض بياناته فقط (قراءة)
// admin + محاسب + HR: تعديل
// حذف: admin فقط
if (!isset($_SESSION['user_id'])) {
    echo "<script>window.location.href = '../../logout.php';</script>";
    exit;
}

function isHrSalaryUser() {
    if (!isset($_SESSION['user_id'])) return false;
    if ((int)$_SESSION['user_id'] === 1) return true;
    $role_key = strtoupper((string)($_SESSION['role_key'] ?? ''));
    if (in_array($role_key, ['HR', 'HR_MANAGER', 'HR_ADMIN', 'HR_STAFF'], true)) return true;
    // أي مستخدم يملك صلاحية على موديول شؤون العاملين (hr) يُعامل كـ HR
    if (function_exists('hasPermission')) {
        if (hasPermission('hr', 'allow_edit') || hasPermission('hr', 'manage')) {
            return true;
        }
    }
    return false;
}

$isSalaryAdmin    = isAdminUser();                 // admin فقط
$isSalaryEditor   = isAdminOrAccountant() || isHrSalaryUser(); // admin + محاسب + HR (تعديل)
$isSalaryHr       = isHrSalaryUser();
$myEmployeeId     = (int)($_SESSION['employee_id'] ?? 0);

// دخول الصفحة: محرر (admin/accountant/HR) أو موظف (لديه employee_id) أو من يملك صلاحية عرض employees
$canEnterPage = $isSalaryEditor || $myEmployeeId > 0 || hasPermission('employees', 'allow_view');
if (!$canEnterPage) {
    echo "<script>window.location.href = '../../unauthorized.php';</script>";
    exit;
}

// ==================== دوال مساعدة ====================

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
            // COLLECTED: sum receipts in period, grouped by invoice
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

/**
 * حساب العمولة الفعلية للطبيب موزعة حسب الأقسام
 * @return array [department_id => collected_amount, ...]
 */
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
    } catch (PDOException $e) { error_log("Error calculating doctor commission by dept: " . $e->getMessage()); }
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

function getAssistantActualCommission($pdo, $assistant_id, $year, $month, $commission_type, $commission_rate) {
    $first_day = date('Y-m-01', strtotime("{$year}-{$month}-01"));
    $last_day = date('Y-m-t', strtotime("{$year}-{$month}-01"));
    $commission_amount = 0;
    $details = ['procedures_count' => 0, 'total_procedures_value' => 0];
    try {
        if ($commission_type == 'PROCEDURE') {
            $stmt = $pdo->prepare("
                SELECT COUNT(*) as procedures_count FROM visit_procedures vp
                WHERE vp.assistant_id = ? AND DATE(vp.created_at) BETWEEN ? AND ? AND vp.status = 'COMPLETED'");
            $stmt->execute([$assistant_id, $first_day, $last_day]);
            $data = $stmt->fetch(PDO::FETCH_ASSOC);
            $details['procedures_count'] = intval($data['procedures_count']);
            $commission_amount = $details['procedures_count'] * $commission_rate;
        } else {
            $stmt = $pdo->prepare("
                SELECT COALESCE(SUM(vp.final_price), 0) as total_procedures_value, COUNT(*) as procedures_count
                FROM visit_procedures vp WHERE vp.assistant_id = ? AND DATE(vp.created_at) BETWEEN ? AND ? AND vp.status = 'COMPLETED'");
            $stmt->execute([$assistant_id, $first_day, $last_day]);
            $data = $stmt->fetch(PDO::FETCH_ASSOC);
            $details['total_procedures_value'] = floatval($data['total_procedures_value']);
            $details['procedures_count'] = intval($data['procedures_count']);
            $commission_amount = $details['total_procedures_value'] * ($commission_rate / 100);
        }
    } catch (PDOException $e) { error_log("Error calculating assistant commission: " . $e->getMessage()); }
    return ['amount' => $commission_amount, 'details' => $details];
}

function getEmployeeActualCommission($pdo, $employee_id, $employee_type, $year, $month, $commission_type, $commission_rate) {
    if ($commission_rate <= 0) return ['amount' => 0, 'details' => ['message' => 'نسبة العمولة 0%']];
    switch ($employee_type) {
        case 'DOCTOR': return getDoctorActualCommission($pdo, $employee_id, $year, $month, $commission_type, $commission_rate);
        case 'NURSE':
        case 'LAB_TECH': return getAssistantActualCommission($pdo, $employee_id, $year, $month, $commission_type, $commission_rate);
        case 'TECHNICIAN':
            // محاولة مسار الطبيب أولاً (لدى بعض الفنيين سجلات كطبيب)
            $docComm = getDoctorActualCommission($pdo, $employee_id, $year, $month, $commission_type, $commission_rate);
            if ($docComm['amount'] > 0) return $docComm;
            return getAssistantActualCommission($pdo, $employee_id, $year, $month, $commission_type, $commission_rate);
        default: return ['amount' => 0, 'details' => ['message' => 'هذا النوع من الموظفين لا يشمل عمولات']];
    }
}

function getDoctorCommissionReceipts($pdo, $doctor_id, $year, $month) {
    $first_day = date('Y-m-01', strtotime("{$year}-{$month}-01"));
    $last_day = date('Y-m-t', strtotime("{$year}-{$month}-01"));
    try {
        $stmt = $pdo->prepare("
            SELECT r.id, r.receipt_number, r.amount_in_usd, r.amount_paid, r.paid_currency, r.payment_date,
                   i.id as invoice_id, i.invoice_number, i.total_amount,
                   p.id as patient_id, p.first_name, p.father_name, p.last_name, p.patient_number
            FROM receivables r
            INNER JOIN invoices i ON r.invoice_id = i.id
            INNER JOIN patient_visits pv ON i.visit_id = pv.id
            INNER JOIN patients p ON i.patient_id = p.id
            WHERE pv.doctor_id = ? AND r.payment_date BETWEEN ? AND ? AND r.status = 'COMPLETED' AND r.deleted_at IS NULL
            ORDER BY r.payment_date, r.id");
        $stmt->execute([$doctor_id, $first_day, $last_day]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) { error_log("Error fetching doctor commission receipts: " . $e->getMessage()); return []; }
}

function getEmployeeWorkHours($pdo, $employee_id, $year, $month) {
    $first_day = date('Y-m-01', strtotime("{$year}-{$month}-01"));
    $last_day = date('Y-m-t', strtotime("{$year}-{$month}-01"));
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(total_hours), 0) as total_hours, COALESCE(SUM(overtime_hours), 0) as overtime_hours,
               COUNT(*) as working_days, SUM(CASE WHEN status = 'PRESENT' THEN 1 ELSE 0 END) as present_days,
               SUM(CASE WHEN status = 'ABSENT' THEN 1 ELSE 0 END) as absent_days,
               SUM(CASE WHEN status = 'LATE' THEN 1 ELSE 0 END) as late_days,
               SUM(CASE WHEN status = 'VACATION' THEN 1 ELSE 0 END) as vacation_days,
               SUM(CASE WHEN status = 'SICK_LEAVE' THEN 1 ELSE 0 END) as sick_days
        FROM attachments WHERE employee_id = ? AND YEAR(work_date) = ? AND MONTH(work_date) = ? AND source_type = 'WORK_HOURS' AND deleted_at IS NULL");
    $stmt->execute([$employee_id, $year, $month]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

function renderCommissionDetails($pdo, $employee, $year, $month) {
    if ($employee['commission_rate'] <= 0) return '<div class="alert alert-secondary mt-2">لا توجد عمولة لهذا الموظف (نسبة العمولة 0%)</div>';
    $commission_data = getEmployeeActualCommission($pdo, $employee['id'], $employee['employee_type'], $year, $month, $employee['commission_type'] ?? 'COLLECTED', $employee['commission_rate']);
    if ($commission_data['amount'] == 0) {
        return '<div class="alert alert-warning mt-2"><i class="fas fa-info-circle me-2"></i>لا توجد بيانات عمولة لهذا الشهر. ' .
            (in_array($employee['employee_type'], ['DOCTOR', 'TECHNICIAN']) ? 'لم يتم تسجيل أي فواتير أو إيصالات للموظف في هذا الشهر.' : 'لم يتم تسجيل أي إجراءات للموظف في هذا الشهر.') . '</div>';
    }
    $details = $commission_data['details'];
    $html = '<div class="alert alert-info mt-2"><i class="fas fa-chart-line me-2"></i>';
    $html .= '<strong>العمولة الفعلية للشهر الحالي: ' . formatCurrencySalary($commission_data['amount']) . '</strong><br>';
    if (isset($details['total_revenue']) || isset($details['total_collected'])) {
        if (isset($details['total_revenue']) && $details['total_revenue'] > 0)
            $html .= '<small class="text-muted">إجمالي الإيرادات: ' . formatCurrencySalary($details['total_revenue']) . ' | عدد الفواتير: ' . ($details['invoices_count'] ?? 0) . '<br></small>';
        if (isset($details['total_collected']) && $details['total_collected'] > 0)
            $html .= '<small class="text-muted">المبلغ المحصل: ' . formatCurrencySalary($details['total_collected']) . ' | عدد الإيصالات: ' . ($details['receipts_count'] ?? 0) . '<br></small>';
        $html .= '<small class="text-muted">نسبة العمولة: ' . $employee['commission_rate'] . '% | نوع العمولة: ' . (($employee['commission_type'] ?? 'COLLECTED') == 'REVENUE' ? 'نسبة من الإيرادات' : 'نسبة من المبلغ المحصل') . '</small>';
    } else {
        $html .= '<small class="text-muted">عدد الإجراءات: ' . ($details['procedures_count'] ?? 0) . ' | ';
        if (isset($details['total_procedures_value']) && $details['total_procedures_value'] > 0) $html .= 'قيمة الإجراءات: ' . formatCurrencySalary($details['total_procedures_value']) . '<br>';
        $html .= 'نسبة/قيمة العمولة: ' . $employee['commission_rate'] . (($employee['commission_type'] ?? 'COLLECTED') == 'PROCEDURE' ? ' لكل إجراء' : '%') . '</small>';
    }
    $html .= '</div>';
    return $html;
}

// تأكد من وجود جدول employee_departments
try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS employee_departments (
          id INT AUTO_INCREMENT PRIMARY KEY,
          employee_id INT NOT NULL,
          department_id INT NOT NULL,
          payment_type VARCHAR(50) NOT NULL DEFAULT 'FIXED',
          base_salary DECIMAL(12,2) DEFAULT 0,
          hourly_rate DECIMAL(10,2) DEFAULT 0,
          commission_rate DECIMAL(5,2) DEFAULT 0,
          commission_type VARCHAR(20) DEFAULT 'COLLECTED',
          target_specialties DECIMAL(12,2) DEFAULT 0,
          salary DECIMAL(12,2) DEFAULT 0,
          is_active TINYINT(1) DEFAULT 1,
          created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
          updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
          UNIQUE KEY unique_emp_dept (employee_id, department_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
} catch (PDOException $e) {
    error_log("Error creating employee_departments table: " . $e->getMessage());
}

// هجرة البيانات الحالية إلى employee_departments (مرة واحدة)
try {
    $check = $pdo->query("SELECT COUNT(*) as cnt FROM employee_departments")->fetch();
    if ($check['cnt'] == 0) {
        $pdo->exec("
            INSERT IGNORE INTO employee_departments (employee_id, department_id, payment_type, base_salary, hourly_rate, commission_rate, commission_type, target_specialties, salary)
            SELECT e.id, e.department_id, COALESCE(e.payment_type, 'FIXED'), COALESCE(e.base_salary, 0), COALESCE(e.hourly_rate, 0), COALESCE(e.commission_rate, 0), COALESCE(e.commission_type, 'COLLECTED'), COALESCE(e.target_specialties, 0), COALESCE(e.salary, 0)
            FROM employees e
            WHERE e.department_id IS NOT NULL AND e.deleted_at IS NULL
        ");
    }
} catch (PDOException $e) {
    error_log("Error migrating salary data: " . $e->getMessage());
}

// جلب قائمة الأقسام
$departments = [];
try {
    $stmt = $pdo->query("SELECT id, department_name FROM departments WHERE is_active = 1 ORDER BY department_name");
    $departments = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching departments: " . $e->getMessage());
}

$action = $_GET['action'] ?? 'list';
$employee_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;


// ==================== معالجة POST ====================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if ($action == 'update_salary') {
            if (!$isSalaryEditor) {
                throw new Exception('ليس لديك صلاحية تعديل الرواتب');
            }
            if (!$isSalaryEditor && (int)$employee_id !== $myEmployeeId) {
                throw new Exception('ليس لديك صلاحية تعديل هذا الموظف');
            }
            $data = $_POST;
            
            // التحقق من البيانات
            if (empty($data['dept']) || !is_array($data['dept'])) {
                throw new Exception('يجب إضافة قسم واحد على الأقل');
            }
            
            $totalSalary = 0;
            $firstDept = null;
            
            $pdo->beginTransaction();
            
            // تعطيل السجلات القديمة
            $pdo->prepare("UPDATE employee_departments SET is_active = 0 WHERE employee_id = ?")->execute([$employee_id]);
            
            foreach ($data['dept'] as $idx => $dept) {
                $deptId = (int)($dept['department_id'] ?? 0);
                if ($deptId <= 0) continue;
                
                $paymentType = $dept['payment_type'] ?? 'FIXED';
                $baseSalary = (float)($dept['base_salary'] ?? 0);
                $hourlyRate = (float)($dept['hourly_rate'] ?? 0);
                $commissionRate = (float)($dept['commission_rate'] ?? 0);
                $commissionType = $dept['commission_type'] ?? 'COLLECTED';
                $target = (float)($dept['target_specialties'] ?? 0);

                // جلب الساعات الفعلية من جدول الحضور
                $calcYear = (int)($data['salary_year'] ?? date('Y'));
                $calcMonth = (int)($data['salary_month'] ?? date('m'));
                $workHours = getEmployeeWorkHours($pdo, $employee_id, $calcYear, $calcMonth);
                $actualHours = max((float)($workHours['total_hours'] ?? 0), 1); // حد أدنى 1 ساعة

                // حساب الراتب لهذا القسم
                $deptSalary = 0;
                switch ($paymentType) {
                    case 'FIXED':
                        $deptSalary = $baseSalary;
                        break;
                    case 'FIXED_PERCENTAGE':
                        $deptSalary = $baseSalary + (($commissionRate * $target) / 100);
                        break;
                    case 'HOURLY':
                        $deptSalary = $hourlyRate * $actualHours;
                        break;
                    case 'PERCENTAGE':
                        $deptSalary = ($commissionRate * $target) / 100;
                        break;
                    case 'HOURLY_PLUS_COMMISSION':
                        $deptSalary = ($hourlyRate * $actualHours) + (($commissionRate * $target) / 100);
                        break;
                }
                $totalSalary += $deptSalary;
                
                if ($firstDept === null) $firstDept = $dept;
                
                // Upsert في employee_departments
                $stmt = $pdo->prepare("
                    INSERT INTO employee_departments (employee_id, department_id, payment_type, base_salary, hourly_rate, commission_rate, commission_type, target_specialties, salary, is_active)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
                    ON DUPLICATE KEY UPDATE
                        payment_type = VALUES(payment_type),
                        base_salary = VALUES(base_salary),
                        hourly_rate = VALUES(hourly_rate),
                        commission_rate = VALUES(commission_rate),
                        commission_type = VALUES(commission_type),
                        target_specialties = VALUES(target_specialties),
                        salary = VALUES(salary),
                        is_active = 1,
                        updated_at = NOW()
                ");
                $stmt->execute([$employee_id, $deptId, $paymentType, $baseSalary, $hourlyRate, $commissionRate, $commissionType, $target, $deptSalary]);
            }
            
            if ($firstDept === null) {
                $pdo->rollBack();
                throw new Exception('لم يتم حفظ أي قسم');
            }
            
            // تحديث حقل employees للتوافق مع الأنظمة القديمة
            $sysId = match($firstDept['payment_type'] ?? 'FIXED') {
                'FIXED' => 1, 'HOURLY' => 2, 'PERCENTAGE' => 3,
                'FIXED_PERCENTAGE' => 4, 'HOURLY_PLUS_COMMISSION' => 12,
                default => 1
            };
            $stmt = $pdo->prepare("
                UPDATE employees SET
                    department_id = ?,
                    payment_type = ?,
                    base_salary = ?,
                    hourly_rate = ?,
                    commission_rate = ?,
                    commission_type = ?,
                    target_specialties = ?,
                    salary = ?,
                    salary_system_id = ?,
                    updated_at = NOW(),
                    updated_by = ?
                WHERE id = ?
            ");
            $stmt->execute([
                $firstDept['department_id'],
                $firstDept['payment_type'] ?? 'FIXED',
                $firstDept['base_salary'] ?? 0,
                $firstDept['hourly_rate'] ?? 0,
                $firstDept['commission_rate'] ?? 0,
                $firstDept['commission_type'] ?? 'COLLECTED',
                $firstDept['target_specialties'] ?? 0,
                $totalSalary,
                $sysId,
                $_SESSION['user_id'],
                $employee_id
            ]);
            
            $pdo->commit();
            
            $_SESSION['message'] = ['type' => 'success', 'text' => 'تم تحديث بيانات الراتب بنجاح'];
            header("Location: salaries.php");
            exit;
        } elseif ($action == 'correct_all') {
            if (!$isSalaryEditor) {
                throw new Exception('ليس لديك صلاحية تصحيح الرواتب');
            }
            // تصحيح جميع رواتب الموظفين دفعة واحدة في employee_salaries
            $stmt = $pdo->prepare("
                UPDATE employee_salaries es
                JOIN employees e ON e.id = es.employee_id
                SET es.updated_at = NOW()
                WHERE es.is_active = 1 AND e.deleted_at IS NULL
            ");
            $result = $stmt->execute();
            
            // Also sync legacy employee.salary field
            $stmt2 = $pdo->prepare("
                UPDATE employees SET
                    salary = CASE 
                        WHEN payment_type = 'FIXED' THEN base_salary
                        WHEN payment_type = 'FIXED_PERCENTAGE' THEN base_salary + ((commission_rate * target_specialties) / 100)
                        WHEN payment_type = 'HOURLY' THEN hourly_rate * 160
                        WHEN payment_type = 'PERCENTAGE' THEN (commission_rate * target_specialties) / 100
                        WHEN payment_type = 'HOURLY_PLUS_COMMISSION' THEN (hourly_rate * 160) + ((commission_rate * target_specialties) / 100)
                        ELSE NULL
                    END,
                    updated_at = NOW(),
                    updated_by = :updated_by
                WHERE is_active = 1 AND deleted_at IS NULL
            ");
            $result2 = $stmt2->execute([':updated_by' => $_SESSION['user_id']]);
            
            if ($result) {
                $_SESSION['message'] = ['type' => 'success', 'text' => 'تم تصحيح رواتب جميع الموظفين بنجاح'];
                header('Location: salaries.php');
                exit;
            } else {
                throw new Exception('فشل تصحيح الرواتب');
            }
        }
    } catch (Exception $e) {
        $_SESSION['message'] = ['type' => 'error', 'text' => 'حدث خطأ: '];
        if ($action == 'update_salary' && $employee_id > 0) {
            header("Location: salaries.php?action=edit&id={$employee_id}");
        } else {
            header('Location: salaries.php');
        }
        exit;
    }
}

// ==================== عرض الصفحة ====================
include '../../includes/header.php';

// جلب بيانات الموظف للتعديل
$employee = null;
$employeeDepartments = [];
if (($action == 'edit' || $action == 'view') && $employee_id > 0) {
    $query = "
        SELECT e.*, 
               d.department_name,
               ss.system_name_ar as salary_system_name
        FROM employees e
        LEFT JOIN departments d ON e.department_id = d.id
        LEFT JOIN salary_systems ss ON e.salary_system_id = ss.id
        WHERE e.id = ? AND e.deleted_at IS NULL
    ";
    if ($action == 'view') {
        $query = "
            SELECT e.*, 
                   d.department_name,
                   ss.system_name_ar as salary_system_name,
                    cr.full_name as created_by_name,
                    up.full_name as updated_by_name
            FROM employees e
            LEFT JOIN departments d ON e.department_id = d.id
            LEFT JOIN salary_systems ss ON e.salary_system_id = ss.id
            LEFT JOIN users cr ON e.created_by = cr.id
            LEFT JOIN users up ON e.updated_by = up.id
            WHERE e.id = ? AND e.deleted_at IS NULL
        ";
    }
    $stmt = $pdo->prepare($query);
    $stmt->execute([$employee_id]);
    $employee = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$employee) {
        $_SESSION['message'] = ['type' => 'error', 'text' => 'الموظف غير موجود'];
        header('Location: salaries.php');
        exit;
    }

    // موظف عادي: puede ver solo sus propios datos
    if (!$isSalaryEditor && (int)$employee_id !== $myEmployeeId) {
        echo "<script>window.location.href = '../../unauthorized.php';</script>";
        exit;
    }
    // edición solo para admin/accountant/HR
    if ($action === 'edit' && !$isSalaryEditor) {
        header("Location: salaries.php?action=view&id={$employee_id}");
        exit;
    }
    
    // جلب أقسام الموظف وأنظمة الدفع
    $employeeDepartments = [];
    if ($action == 'edit' || $action == 'view') {
        $stmt = $pdo->prepare("
            SELECT ed.*, d.department_name
            FROM employee_departments ed
            LEFT JOIN departments d ON ed.department_id = d.id
            WHERE ed.employee_id = ? AND ed.is_active = 1
            ORDER BY ed.id
        ");
        $stmt->execute([$employee_id]);
        $employeeDepartments = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // إذا ما في سجلات بعد، نضيف سجل افتراضي
        if (empty($employeeDepartments)) {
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
    }
}

// جلب قائمة الموظفين للعرض
$employees = [];
$stats = [
    'total' => 0,
    'fixed' => 0,
    'percentage' => 0,
    'fixed_percentage' => 0,
    'hourly' => 0,
    'hourly_commission' => 0,
    'total_salary' => 0
];

try {
    $listSql = "
        SELECT 
            e.id, e.employee_number, e.first_name, e.father_name, e.last_name, 
            e.employee_type, e.payment_type, e.base_salary, 
            e.commission_rate, e.target_specialties, e.salary,
            e.hourly_rate, e.commission_type, e.is_active, e.profile_photo,
            es.base_salary as es_base_salary, es.hourly_rate as es_hourly_rate,
            es.commission_rate as es_commission_rate, es.commission_type as es_commission_type,
            ss.system_name_ar as salary_system_name
        FROM employees e
        LEFT JOIN employee_salaries es ON e.id = es.employee_id AND es.is_active = 1
        LEFT JOIN salary_systems ss ON es.salary_system_id = ss.id
    ";
    if ($isSalaryEditor) {
        $listSql .= " WHERE e.deleted_at IS NULL";
        $listStmt = $pdo->query($listSql . " ORDER BY e.first_name ASC");
        $employees = $listStmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        if ($myEmployeeId > 0) {
            $listStmt = $pdo->prepare($listSql . " WHERE e.id = ? AND e.deleted_at IS NULL ORDER BY e.first_name ASC");
            $listStmt->execute([$myEmployeeId]);
            $employees = $listStmt->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $employees = [];
        }
    }
    
    foreach ($employees as $emp) {
        $stats['total']++;
        
        switch ($emp['payment_type']) {
            case 'FIXED':
                $stats['fixed']++;
                break;
            case 'PERCENTAGE':
                $stats['percentage']++;
                break;
            case 'FIXED_PERCENTAGE':
                $stats['fixed_percentage']++;
                break;
            case 'HOURLY':
                $stats['hourly']++;
                break;
            case 'HOURLY_PLUS_COMMISSION':
                $stats['hourly_commission']++;
                break;
        }
        
        $stats['total_salary'] += $emp['salary'] ?? 0;
    }
} catch (PDOException $e) {
    error_log("خطأ في جلب بيانات الموظفين: " . $e->getMessage());
}

// عرض رسائل الجلسة
if (isset($_SESSION['message'])) {
    $message = $_SESSION['message'];
    $alertClass = $message['type'] === 'success' ? 'alert-success' : 'alert-danger';
    echo "<div class='alert {$alertClass} alert-dismissible fade show m-3' role='alert'>
            <i class='fas fa-" . ($message['type'] === 'success' ? 'check-circle' : 'exclamation-triangle') . " ms-2'></i>
            {$message['text']}
            <button type='button' class='btn-close' data-bs-dismiss='alert'></button>
          </div>";
    unset($_SESSION['message']);
}
?>

<div class="container-fluid" dir="rtl">

    <!-- رأس الصفحة -->
    
    <!-- إحصائيات سريعة -->
    <div class="stats-grid mb-4">
        <div class="stat-card">
            <div class="stat-icon"><i class="fas fa-users"></i></div>
            <div class="stat-value"><?php echo $stats['total']; ?></div>
            <div class="stat-label">إجمالي الموظفين</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon"><i class="fas fa-money-bill-wave"></i></div>
            <div class="stat-value"><?php echo $stats['fixed']; ?></div>
            <div class="stat-label">راتب ثابت</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon"><i class="fas fa-clock"></i></div>
            <div class="stat-value"><?php echo $stats['hourly'] + $stats['hourly_commission']; ?></div>
            <div class="stat-label">بالساعة</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon"><i class="fas fa-percent"></i></div>
            <div class="stat-value"><?php echo $stats['percentage']; ?></div>
            <div class="stat-label">عمولة فقط</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon"><i class="fas fa-plus-circle"></i></div>
            <div class="stat-value"><?php echo $stats['fixed_percentage']; ?></div>
            <div class="stat-label">ثابت + عمولة</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon"><i class="fas fa-coins"></i></div>
            <div class="stat-value"><?php echo formatCurrencySalary($stats['total_salary']); ?></div>
            <div class="stat-label">إجمالي الرواتب</div>
        </div>
    </div>

    <?php if ($action == 'view' && $employee): ?>
    <!-- ==================== عرض تفاصيل الموظف ==================== -->
    
    <?php
    $printLogo = getSystemSetting('print_logo', 'print', '');
    $clinicName = getSystemSetting('clinic_name_ar', 'clinic', getSystemSetting('system_name_ar', 'general', 'المركز'));
    $clinicAddress = getSystemSetting('clinic_address', 'clinic', '');
    $clinicPhone = getSystemSetting('clinic_phone', 'clinic', '');
    $clinicMobile = getSystemSetting('clinic_mobile', 'clinic', '');
    $clinicEmail = getSystemSetting('clinic_email', 'clinic', '');
    $clinicWebsite = getSystemSetting('clinic_website', 'clinic', '');
    $logoPath = !empty($printLogo) && file_exists(dirname(__DIR__, 2) . '/' . $printLogo) ? BASE_URL . '/' . $printLogo : '';
    ?>
    
    <!-- رأس العيادة -->
    <div class="card mb-4 clinic-header">
        <div class="card-body d-flex align-items-center gap-4 flex-wrap">
            <?php if ($logoPath): ?>
            <div class="clinic-logo">
                <img src="<?php echo $logoPath; ?>" alt="شعار العيادة" style="max-height:70px;width:auto;">
            </div>
            <?php else: ?>
            <div class="clinic-logo-placeholder d-flex align-items-center justify-content-center" style="width:70px;height:70px;background:var(--light);border-radius:12px;font-size:28px;color:var(--primary);">
                <i class="fas fa-hospital"></i>
            </div>
            <?php endif; ?>
            <div>
                <h4 class="mb-1"><?php echo htmlspecialchars($clinicName); ?></h4>
                <p class="text-muted mb-0 small">
                    <?php if ($clinicPhone): ?><i class="fas fa-phone ms-1"></i><?php echo htmlspecialchars($clinicPhone); ?><?php endif; ?>
                    <?php if ($clinicPhone && $clinicAddress): ?><span class="mx-2">|</span><?php endif; ?>
                    <?php if ($clinicAddress): ?><i class="fas fa-map-marker-alt ms-1"></i><?php echo htmlspecialchars($clinicAddress); ?><?php endif; ?>
                </p>
            </div>
        </div>
    </div>
    
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div></div>
        <div class="d-flex flex-wrap gap-2">
            <button onclick="sendSalaryViaBot(<?= $employee_id ?>, <?= ($benefits_month ?? (int)date('m')) ?>, <?= ($benefits_year ?? (int)date('Y')) ?>)" class="action-btn" style="background:var(--info);color:#fff;border-color:var(--info);" id="btnSendBot">
                <i class="bi bi-send"></i> إرسال عبر البوت
            </button>
            <button onclick="sendSalaryExcel(<?= $employee_id ?>, <?= ($benefits_month ?? (int)date('m')) ?>, <?= ($benefits_year ?? (int)date('Y')) ?>)" class="action-btn" style="background:#2e7d32;color:#fff;border-color:#2e7d32;" id="btnSendExcel">
                <i class="bi bi-file-earmark-excel"></i> إرسال كشف Excel
            </button>
            <?php if ($isSalaryEditor): ?>
            <a href="salaries.php?action=edit&id=<?php echo $employee['id']; ?>" class="action-btn edit-btn">
                <i class="fas fa-pencil"></i> تعديل الراتب
            </a>
            <?php endif; ?>
            <a href="salaries.php" class="action-btn view-btn">
                <i class="fas fa-arrow-right"></i> رجوع
            </a>
        </div>
    </div>
    
    <div class="row">
        <div class="col-md-4">
            <div class="card text-center">
                <div class="card-body">
                    <div class="mb-3" style="position:relative;">
                        <?php 
                        $photoPath = dirname(__DIR__, 2) . '/uploads/employees/' . $employee['profile_photo'];
                        $photoExists = !empty($employee['profile_photo']) && file_exists($photoPath);
                        $photoUrl = $photoExists ? (BASE_URL . '/uploads/employees/' . $employee['profile_photo']) : '';
                        ?>
                        <?php if ($photoExists): ?>
                            <div class="doctor-avatar has-photo" style="background-image:url('<?php echo $photoUrl; ?>');background-size:cover;background-position:center;font-size:0;"></div>
                        <?php else: ?>
                            <div class="doctor-avatar">
                                <?php 
                                $firstChar = mb_substr($employee['first_name'], 0, 1);
                                $lastChar = mb_substr($employee['last_name'], 0, 1);
                                echo $firstChar . $lastChar;
                                ?>
                            </div>
                        <?php endif; ?>
                    </div>
                    <h4 class="mb-1"><?php echo htmlspecialchars($employee['first_name'] . ' ' . ($employee['father_name'] ? $employee['father_name'] . ' ' : '') . $employee['last_name']); ?></h4>
                    <p class="text-muted mb-2"><?php echo getEmployeeTypeTextSalary($employee['employee_type']); ?></p>
                    <hr>
                    <strong class="text-primary"><?php echo htmlspecialchars($employee['employee_number']); ?></strong>
                    <p class="text-muted small mb-0">الرقم الوظيفي</p>
                    <hr>
                    <div class="d-flex justify-content-center gap-1">
                        <span class="system-badge <?php echo $employee['employment_status'] == 'ACTIVE' ? 'active' : 'inactive'; ?>"><?php echo getEmploymentStatusText($employee['employment_status']); ?></span>
                        <?php if ($employee['is_active']): ?>
                        <span class="system-badge active">نشط</span>
                        <?php else: ?>
                        <span class="system-badge inactive">غير نشط</span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-header">
                    <h6 class="card-title mb-0"><i class="fas fa-user ms-2"></i>المعلومات الشخصية</h6>
                </div>
                <div class="card-body">
                    <div class="info-item"><strong>الاسم الكامل:</strong> <span><?php echo htmlspecialchars($employee['first_name'] . ' ' . ($employee['father_name'] ? $employee['father_name'] . ' ' : '') . $employee['last_name']); ?></span></div>
                    <div class="info-item"><strong>رقم الهوية:</strong> <span><?php echo htmlspecialchars($employee['national_id'] ?? '---'); ?></span></div>
                    <div class="info-item"><strong>تاريخ الميلاد:</strong> <span><?php echo formatDateArSalary($employee['date_of_birth']); ?></span></div>
                    <div class="info-item"><strong>الجنس:</strong> <span><?php echo $employee['gender'] == 'MALE' ? 'ذكر' : ($employee['gender'] == 'FEMALE' ? 'أنثى' : '---'); ?></span></div>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-header">
                    <h6 class="card-title mb-0"><i class="fas fa-phone ms-2"></i>معلومات الاتصال</h6>
                </div>
                <div class="card-body">
                    <div class="info-item"><strong>رقم الهاتف:</strong> <span><?php echo htmlspecialchars($employee['phone'] ?? '---'); ?></span></div>
                    <div class="info-item"><strong>رقم المحمول:</strong> <span><?php echo htmlspecialchars($employee['mobile'] ?? '---'); ?></span></div>
                    <div class="info-item"><strong>البريد الإلكتروني:</strong> <span><?php echo htmlspecialchars($employee['email'] ?? '---'); ?></span></div>
                    <div class="info-item"><strong>العنوان:</strong> <span><?php echo htmlspecialchars($employee['address'] ?? '---'); ?></span></div>
                </div>
            </div>
        </div>
    </div>
    
    <?php
    $benefits_month = isset($_GET['benefits_month']) ? (int)$_GET['benefits_month'] : (int)date('m');
    $benefits_year = isset($_GET['benefits_year']) ? (int)$_GET['benefits_year'] : (int)date('Y');
    if ($benefits_month < 1) $benefits_month = 1;
    if ($benefits_month > 12) $benefits_month = 12;
    if ($benefits_year < 2000) $benefits_year = (int)date('Y');
    if ($benefits_year > 2100) $benefits_year = (int)date('Y');
    
    $benefitsFirstDay = date('Y-m-01', strtotime("{$benefits_year}-{$benefits_month}-01"));
    $benefitsLastDay = date('Y-m-t', strtotime("{$benefits_year}-{$benefits_month}-01"));
    
    // حساب المبالغ المحصلة حسب القسم (مرة واحدة لجميع الأقسام)
    $commissionByDept = getDoctorCommissionByDepartment($pdo, $employee['id'], $benefits_year, $benefits_month, $employee['commission_type'] ?? 'COLLECTED');
    ?>
    
    <div class="row g-4 mb-4">
        <div class="col-md-6">
            <div class="card">
                <div class="card-header">
                    <h6 class="card-title mb-0"><i class="fas fa-briefcase ms-2"></i>معلومات الوظيفة</h6>
                </div>
                <div class="card-body">
                    <div class="info-item"><strong>نوع الموظف:</strong> <span><?php echo getEmployeeTypeTextSalary($employee['employee_type']); ?></span></div>
                    <div class="info-item"><strong>القسم:</strong> <span><?php echo htmlspecialchars($employee['department_name'] ?? '---'); ?></span></div>
                    <div class="info-item"><strong>المسمى الوظيفي:</strong> <span><?php echo htmlspecialchars($employee['job_title_ar'] ?? $employee['job_title'] ?? '---'); ?></span></div>
                    <div class="info-item"><strong>تاريخ التعيين:</strong> <span><?php echo formatDateArSalary($employee['hire_date']); ?></span></div>
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="card h-100">
                <div class="card-header">
                    <h6 class="card-title mb-0"><i class="fas fa-info-circle ms-2 text-muted"></i>ملخص الرواتب (الأقسام)</h6>
                </div>
                <div class="card-body">
                    <?php 
                    $totalDeptSalary = 0;
                    foreach ($employeeDepartments as $dept):
                        $pt = $dept['payment_type'];
                        $b = (float)($dept['base_salary'] ?? 0);
                        $h = (float)($dept['hourly_rate'] ?? 0);
                        $cr = (float)($dept['commission_rate'] ?? 0);
                        $tg = (float)($dept['target_specialties'] ?? 0);
                        $dc = $commissionByDept[(int)$dept['department_id']] ?? 0;
                        $actualComm = $cr > 0 ? ($dc * $cr / 100) : 0;
                        $ds = match($pt) { 
                            'FIXED' => $b, 
                            'HOURLY' => $h * 160, 
                            'PERCENTAGE' => $actualComm > 0 ? $actualComm : (($cr * $tg) / 100), 
                            'HOURLY_PLUS_COMMISSION' => ($h * 160) + ($actualComm > 0 ? $actualComm : (($cr * $tg) / 100)), 
                            'FIXED_PERCENTAGE' => $b + ($actualComm > 0 ? $actualComm : (($cr * $tg) / 100)), 
                            default => 0 
                        };
                        $totalDeptSalary += $ds;
                    ?>
                    <div class="info-item"><strong><?php echo htmlspecialchars($dept['department_name'] ?? 'قسم'); ?>:</strong>
                        <span><?php echo getPaymentTypeTextSalary($pt); ?> | <strong class="<?php echo $ds > 0 ? 'text-success' : 'text-muted'; ?>"><?php echo formatCurrencySalary($ds); ?></strong></span>
                    </div>
                    <?php endforeach; ?>
                    <div class="info-item"><strong class="text-success">الإجمالي الكلي:</strong> <span class="fw-bold text-success"><?php echo formatCurrencySalary($totalDeptSalary); ?></span></div>
                </div>
            </div>
        </div>
    <?php 
    $salary_val = (float)($employee['salary'] ?? 0);
    $base = (float)($employee['base_salary'] ?? 0);
    $hourly = (float)($employee['hourly_rate'] ?? 0);
    $commissionRate = (float)($employee['commission_rate'] ?? 0);
    $target = (float)($employee['target_specialties'] ?? 0);
    $paymentType = $employee['payment_type'];
    $commissionAmount = $target > 0 ? ($commissionRate * $target) / 100 : 0;
    $hourlyTotal = $hourly * 160;
    
    // ============ استعلام جديد: تفاصيل المرضى لكل قسم ============
    $patientsByDept = [];  // [$deptId][$patientId] = {name, number, services[], total, collected, share}
    $deptTotals = [];      // [$deptId] = {total_revenue, total_collected, total_share, patient_count}
    
    // جلب المحصل الفعلي لكل مريض من سندات القبض مباشرة (مرة واحدة)
$patientCollectedData = [];
$stmtR = $pdo->prepare("
    SELECT p.id as patient_id,
           s.department_id,
           COALESCE(SUM(i.total_amount - i.remaining_amount), 0) as total_collected
    FROM invoices i
    JOIN invoice_items ii ON ii.invoice_id = i.id
    JOIN services s ON ii.service_id = s.id
    JOIN patient_visits pv ON i.visit_id = pv.id
    JOIN patients p ON pv.patient_id = p.id
    WHERE pv.doctor_id = ? 
        AND i.invoice_date BETWEEN ? AND ?
        AND i.status != 'CANCELLED' AND i.deleted_at IS NULL
        AND i.paid_amount > 0
    GROUP BY p.id, s.department_id
");
    $stmtR->execute([$employee['id'], $benefitsFirstDay, $benefitsLastDay]);
    while ($row = $stmtR->fetch(PDO::FETCH_ASSOC)) {
        $patientCollectedData[(int)$row['patient_id']][(int)$row['department_id']] = (float)$row['total_collected'];
    }
    
    foreach ($employeeDepartments as $dept) {
        $deptId = (int)$dept['department_id'];
        $deptCommRate = (float)($dept['commission_rate'] ?? 0);
        $deptCommType = $dept['commission_type'] ?? 'COLLECTED';
        $deptPaymentType = $dept['payment_type'];
        
        $patientsByDept[$deptId] = [];
        $deptTotals[$deptId] = ['total_revenue' => 0, 'total_collected' => 0, 'total_share' => 0, 'patient_count' => 0];
        
        $officialDeptCollected = $commissionByDept[$deptId] ?? 0;
        $officialDeptCommission = $deptCommRate > 0 ? ($officialDeptCollected * $deptCommRate / 100) : 0;
        
        $stmtP = $pdo->prepare("
            SELECT 
                s.department_id,
                p.id as patient_id,
                CONCAT_WS(' ', p.first_name, NULLIF(p.father_name,''), p.last_name) as patient_name,
                p.patient_number,
                vs.service_id,
                s.service_name_ar,
                vs.quantity,
                vs.unit_price,
                vs.total_price,
                vs.final_price,
                vs.js_tooth
            FROM visit_services vs
            JOIN patient_visits pv ON vs.visit_id = pv.id
            JOIN patients p ON pv.patient_id = p.id
            JOIN services s ON vs.service_id = s.id
            WHERE pv.doctor_id = ? 
                AND s.department_id = ?
                AND YEAR(pv.visit_date) = ? 
                AND MONTH(pv.visit_date) = ? 
                AND pv.status = 'COMPLETED'
            ORDER BY p.first_name, vs.id
        ");
        $stmtP->execute([$employee['id'], $deptId, $benefits_year, $benefits_month]);
        
        $patientRevenues = [];
        while ($row = $stmtP->fetch(PDO::FETCH_ASSOC)) {
            $pid = (int)$row['patient_id'];
            $finalPrice = (float)($row['final_price'] ?? $row['total_price']);
            
            if (!isset($patientRevenues[$pid])) {
                $patientRevenues[$pid] = [
                    'patient_name' => $row['patient_name'],
'patient_number' => $row['patient_number'],
                'services' => [],
                'total_revenue' => 0,
                'invoice_total' => 0,
            ];
        }
        $patientRevenues[$pid]['services'][] = [
            'service_name' => $row['service_name_ar'],
            'quantity' => (int)$row['quantity'],
            'unit_price' => (float)$row['unit_price'],
            'total_price' => $finalPrice,
            'teeth' => $row['js_tooth'] ?: '',
        ];
        $patientRevenues[$pid]['total_revenue'] += $finalPrice;
        // Track invoice total_amount (only once per invoice)
        if (!empty($row['inv_id']) && !empty($row['inv_total'])) {
            $invId = $row['inv_id'];
            if (!isset($patientRevenues[$pid]['invoiced_totals'][$invId])) {
                $patientRevenues[$pid]['invoiced_totals'][$invId] = (float)$row['inv_total'];
            }
        }
        }
        
        foreach ($patientRevenues as $pid => $pdata) {
            $patientCollected = $patientCollectedData[$pid][$deptId] ?? 0;
            $patientShare = $patientCollected * $deptCommRate / 100;
            
            // Sum invoice totals for this patient
            $patientInvoiceTotal = array_sum($pdata['invoiced_totals'] ?? []);
            
            $patientsByDept[$deptId][$pid] = [
                'patient_name' => $pdata['patient_name'],
                'patient_number' => $pdata['patient_number'],
                'services' => $pdata['services'],
                'total_revenue' => $pdata['total_revenue'],
                'total_collected' => $patientCollected,
                'total_share' => $patientShare,
                'invoice_total' => $patientInvoiceTotal,
            ];
            
            $deptTotals[$deptId]['total_revenue'] += $pdata['total_revenue'];
            $deptTotals[$deptId]['patient_count']++;
        }
        
        // استخدام القيم الرسمية بدلاً من المحسوبة
        $deptTotals[$deptId]['total_collected'] = $officialDeptCollected;
        $deptTotals[$deptId]['total_share'] = $officialDeptCommission;
    }
    ?>
    <div class="row g-4 mb-4 no-print">
        <div class="col-md-6">
            <div class="card">
                <div class="card-header">
                    <h6 class="card-title mb-0"><i class="fas fa-calculator ms-2"></i>تحليل احتساب الراتب</h6>
                </div>
                <div class="card-body">
                    <table class="table table-sm table-borderless mb-0">
                        <tbody>
                    <?php 
$totalDeptSalary = 0;
                    
                    // بناء تفاصيل الكشف حسب الفاتورة والإيصالات (الآلية المُصحَّحة)
                    $deptRates = [];
                    foreach ($employeeDepartments as $dd) {
                        $deptRates[(int)$dd['department_id']] = (float)($dd['commission_rate'] ?? 0);
                    }
                    $breakdown = getDoctorInvoiceBreakdown($pdo, $employee['id'], $benefits_year, $benefits_month, $employee['commission_type'] ?? 'COLLECTED', $deptRates);
                    $patientsByDept = $breakdown['invoices'];
                    $deptTotals = $breakdown['totals'];
    
    foreach ($employeeDepartments as $dept):
                                $b = (float)($dept['base_salary'] ?? 0);
                                $h = (float)($dept['hourly_rate'] ?? 0);
                                $cr = (float)($dept['commission_rate'] ?? 0);
                                $tg = (float)($dept['target_specialties'] ?? 0);
                                $ht = $h * 160;
                                $ca = $tg > 0 ? ($cr * $tg) / 100 : 0;
                                $dc = $commissionByDept[(int)$dept['department_id']] ?? 0;
                                $actualComm = $cr > 0 ? ($dc * $cr / 100) : 0;
                                $ds = match($pt) { 
                                    'FIXED' => $b, 
                                    'HOURLY' => $ht, 
                                    'PERCENTAGE' => $actualComm > 0 ? $actualComm : $ca, 
                                    'HOURLY_PLUS_COMMISSION' => $ht + ($actualComm > 0 ? $actualComm : $ca), 
                                    'FIXED_PERCENTAGE' => $b + ($actualComm > 0 ? $actualComm : $ca), 
                                    default => 0 
                                };
                                $totalDeptSalary += $ds;
                            ?>
                            <tr class="cat-head" style="background:#eaf2f8;">
                                <td colspan="2"><strong><?php echo htmlspecialchars($dept['department_name'] ?? 'قسم'); ?> (<?php echo getPaymentTypeTextSalary($pt); ?>)</strong></td>
                            </tr>
                            <?php if ($pt == 'FIXED' || $pt == 'FIXED_PERCENTAGE'): ?>
                            <tr><td>الراتب الأساسي</td><td class="text-start"><?php echo formatCurrencySalary($b); ?></td></tr>
                            <?php endif; ?>
                            <?php if ($pt == 'HOURLY' || $pt == 'HOURLY_PLUS_COMMISSION'): ?>
                            <tr><td>أجر الساعة (<?php echo formatCurrencySalary($h); ?> × 160)</td><td class="text-start"><?php echo formatCurrencySalary($ht); ?></td></tr>
                            <?php endif; ?>
                            <?php if ($pt == 'PERCENTAGE' || $pt == 'HOURLY_PLUS_COMMISSION' || $pt == 'FIXED_PERCENTAGE'): ?>
                            <tr><td>العمولة (<?php echo $cr; ?>% من <?php echo formatCurrencySalary($dc); ?>)</td><td class="text-start"><?php echo formatCurrencySalary($actualComm); ?></td></tr>
                            <?php endif; ?>
                            <tr class="table-active"><td><strong>إجمالي القسم</strong></td><td class="text-start"><strong><?php echo formatCurrencySalary($ds); ?></strong></td></tr>
                            <?php endforeach; ?>
                            <tr style="background:#d5f5e3;"><td><strong>الإجمالي الكلي</strong></td><td class="text-start"><strong><?php echo formatCurrencySalary($totalDeptSalary); ?></strong></td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <?php
        $actualCommissionData = getEmployeeActualCommission($pdo, $employee['id'], $employee['employee_type'], $benefits_year, $benefits_month, $employee['commission_type'] ?? 'COLLECTED', $employee['commission_rate']);
        $actualCommission = $actualCommissionData['amount'];
        $actualCommissionDetails = $actualCommissionData['details'];
        $commissionReceipts = ($actualCommission > 0)
            ? getDoctorCommissionReceipts($pdo, $employee['id'], $benefits_year, $benefits_month)
            : [];
        ?>
        <?php
        // التحليل موجود على اليمين، الملخص انتقل للصف العلوي
        ?>
        <div class="col-md-6">
            <?php if ($employee['commission_rate'] > 0 && ($paymentType == 'PERCENTAGE' || $paymentType == 'HOURLY_PLUS_COMMISSION' || $paymentType == 'FIXED_PERCENTAGE')): 
                $commissionHtml = renderCommissionDetails($pdo, $employee, $benefits_year, $benefits_month);
            ?>
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h6 class="card-title mb-0"><i class="fas fa-chart-line ms-2 text-primary"></i>العمولة الفعلية</h6>
                    <span class="badge bg-light text-dark"><?php echo $benefits_year . '/' . str_pad($benefits_month, 2, '0', STR_PAD_LEFT); ?></span>
                </div>
                <div class="card-body">
                    <?php echo $commissionHtml; ?>
                </div>
            </div>
            <?php else: ?>
            <div class="card">
                <div class="card-header">
                    <h6 class="card-title mb-0"><i class="fas fa-info-circle ms-2 text-muted"></i>ملخص الراتب</h6>
                </div>
                <div class="card-body">
                    <div class="info-item"><strong>نظام الدفع:</strong> <span><?php echo getPaymentTypeTextSalary($paymentType); ?></span></div>
                    <div class="info-item"><strong>الراتب الأساسي:</strong> <span><?php echo formatCurrencySalary($base); ?></span></div>
                    <?php if ($hourly > 0): ?>
                    <div class="info-item"><strong>الأجر بالساعة:</strong> <span><?php echo formatCurrencySalary($hourly); ?> / ساعة</span></div>
                    <?php endif; ?>
                    <div class="info-item"><strong class="text-success">الراتب الإجمالي المسجل:</strong> <span class="fw-bold text-success"><?php echo $employee['salary'] ? formatCurrencySalary($employee['salary']) : '---'; ?></span></div>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
    
    <?php
    $allowances_val = (float)($employee['allowances'] ?? 0);
    $transportation_val = (float)($employee['transportation'] ?? 0);
    $housing_val = (float)($employee['housing'] ?? 0);
    $other_benefits_val = (float)($employee['other_benefits'] ?? 0);
    $overtime_rate = (float)($employee['overtime_rate'] ?? 1.5);
    $tax_rate = (float)($employee['tax_rate'] ?? 0);
    $total_allowances = $allowances_val + $transportation_val + $housing_val + $other_benefits_val;
    ?>
    
    <!-- جدول الاستحقاقات -->
    
    <?php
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
    ?>
    <style>
        .print-only { display: none; }
        .salary-print-table { width: 100%; border-collapse: collapse; font-size: 13px; }
        .salary-print-table th { background: #1a5276; color: #fff; padding: 8px 10px; text-align: center; border: 1px solid #1a5276; }
        .salary-print-table td { padding: 7px 10px; border: 1px solid #dee2e6; }
        .salary-print-table .cat-head td { background: #eaf2f8; font-weight: 700; font-size: 14px; }
        .salary-print-table .total-row td { background: #d5f5e3; font-weight: 700; }
        .salary-print-table .sub-table { width: 100%; border-collapse: collapse; font-size: 12px; }
        .salary-print-table .sub-table th { background: #5b7d9a; color: #fff; padding: 5px 7px; font-size: 11px; }
        .salary-print-table .sub-table td { padding: 4px 7px; border: 1px solid #dee2e6; }
    </style>
    <style media="print">
        @page { size: A4 portrait; margin: 0.5cm; }
        html, body { height: auto; background: #fff !important; margin: 0 !important; padding: 0 !important; }
        .print-only { display: block !important; }
        .no-print { display: none !important; }
        body * { visibility: hidden; }
        .salary-print-area, .salary-print-area * { visibility: visible; }
        .salary-print-area { width: 100%; }
        .salary-print-table { page-break-inside: avoid; }
        .letterhead { direction: rtl; margin-bottom: 14px; }
        .letterhead-top { display: flex; align-items: flex-start; justify-content: space-between; gap: 15px; }
        .letterhead-logo { flex-shrink: 0; }
        .letterhead-logo img { width: 70px; height: 70px; }
        .letterhead-info { text-align: right; flex: 1; }
        .letterhead-clinic-name { font-size: 22px; font-weight: 800; color: #1a5276; margin-bottom: 2px; }
        .letterhead-details { font-size: 11px; color: #555; line-height: 1.8; }
        .letterhead-details span { margin-left: 12px; white-space: nowrap; }
        .letterhead-divider { border-top: 3px solid #1a5276; margin: 10px 0; }
        .letterhead-title-area { text-align: center; margin: 8px 0; }
        .letterhead-title { font-size: 18px; font-weight: 800; color: #2c3e50; letter-spacing: 0.5px; }
        .letterhead-period { font-size: 13px; color: #555; margin-top: 2px; }
        .letterhead-thin-line { border-top: 1px solid #999; margin: 8px 0; }
        .emp-info-bar { border: 1px solid #bbb; padding: 6px 14px; margin-bottom: 12px; background: #f5f7fa; font-size: 12px; display: flex; justify-content: space-between; direction: rtl; }
        .salary-print-table { width: 100%; border-collapse: collapse; font-size: 12px; margin-bottom: 10px; }
        .salary-print-table th { background: #1a5276; color: #fff; padding: 7px 10px; text-align: center; border: 1px solid #1a5276; }
        .salary-print-table td { padding: 6px 10px; border: 1px solid #ccc; }
        .salary-print-table .cat-head td { background: #eaf2f8; font-weight: 700; font-size: 13px; }
        .salary-print-table .total-row td { background: #d5f5e3; font-weight: 700; }
        .salary-print-table .sub-table { width: 100%; border-collapse: collapse; font-size: 11px; }
        .salary-print-table .sub-table th { background: #5b7d9a; color: #fff; padding: 4px 7px; font-size: 11px; }
        .salary-print-table .sub-table td { padding: 4px 7px; border: 1px solid #ddd; }
        .salary-print-footer { text-align: center; font-size: 10px; color: #888; border-top: 1px solid #ccc; padding-top: 8px; margin-top: 6px; direction: rtl; }
    </style>
    <div class="card mb-4 salary-print-area">
        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2 no-print">
            <div class="d-flex align-items-center gap-2">
                <h6 class="card-title mb-0"><i class="fas fa-file-invoice-dollar ms-2 text-success"></i>جدول الاستحقاقات الشهري</h6>
                <form method="get" class="d-flex align-items-center gap-1 me-3">
                    <input type="hidden" name="action" value="view">
                    <input type="hidden" name="id" value="<?php echo $employee['id']; ?>">
                    <label class="small text-muted ms-1">الشهر:</label>
                    <select name="benefits_month" class="form-select form-select-sm" style="width:auto;">
                        <?php for ($m = 1; $m <= 12; $m++): ?>
                        <option value="<?php echo $m; ?>" <?php echo $m == $benefits_month ? 'selected' : ''; ?>><?php echo str_pad($m, 2, '0', STR_PAD_LEFT); ?></option>
                        <?php endfor; ?>
                    </select>
                    <label class="small text-muted ms-1">السنة:</label>
                    <select name="benefits_year" class="form-select form-select-sm" style="width:auto;">
                        <?php for ($y = date('Y') - 5; $y <= date('Y') + 1; $y++): ?>
                        <option value="<?php echo $y; ?>" <?php echo $y == $benefits_year ? 'selected' : ''; ?>><?php echo $y; ?></option>
                        <?php endfor; ?>
                    </select>
                    <button type="submit" class="btn btn-sm btn-outline-primary"><i class="fas fa-search"></i></button>
                    <a href="salaries.php?action=view&id=<?php echo $employee['id']; ?>" class="btn btn-sm btn-outline-secondary"><i class="fas fa-times"></i></a>
                </form>
            </div>
            <span class="badge bg-success no-print">شهر <?php echo str_pad($benefits_month, 2, '0', STR_PAD_LEFT) . ' / ' . $benefits_year; ?></span>
            <a href="salary_print.php?action=view&id=<?php echo $employee['id']; ?>&benefits_month=<?php echo $benefits_month; ?>&benefits_year=<?php echo $benefits_year; ?>" target="_blank" class="btn btn-sm btn-outline-secondary no-print" title="طباعة التقرير (صفحة مستقلة)"><i class="fas fa-print"></i></a>
        </div>
        <div class="card-body p-0">
            <div class="letterhead print-only">
                <div class="letterhead-top">
                    <?php if (!empty($printLogo)): ?>
                    <div class="letterhead-logo">
                        <img src="<?php echo BASE_URL . '/' . $printLogo; ?>" alt="شعار المنشأة">
                    </div>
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
                    <div class="letterhead-period">شهر <?php echo str_pad($benefits_month, 2, '0', STR_PAD_LEFT) . ' / ' . $benefits_year; ?></div>
                </div>
                <div class="letterhead-thin-line"></div>
            </div>
            <div class="emp-info-bar print-only">
                <span><strong>الموظف:</strong> <?php echo htmlspecialchars($employee['first_name'] . ' ' . ($employee['father_name'] ?? '') . ' ' . $employee['last_name']); ?></span>
                <span><strong>الرقم الوظيفي:</strong> <?php echo htmlspecialchars($employee['employee_number']); ?></span>
                <span><strong>نظام الدفع:</strong> <?php echo getPaymentTypeTextSalary($paymentType); ?></span>
                <span><strong>الفترة:</strong> <?php echo str_pad($benefits_month, 2, '0', STR_PAD_LEFT) . ' / ' . $benefits_year; ?></span>
            </div>
            <table class="salary-print-table mb-0">
                <thead>
                    <tr>
                        <th>المريض / الخدمة</th>
                        <th class="text-center">قيمة الفاتورة</th>
                        <th class="text-center">المحصل</th>
                        <th class="text-center">المدفوع قبل الفترة</th>
                        <th class="text-center">حصة الطبيب</th>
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
                        
                        // تسمية نوع العمولة
                        $commLabel = match($ct) {
                            'REVENUE' => 'نسبة من الإيرادات',
                            'PROCEDURE' => 'قيمة ثابتة لكل إجراء',
                            default => 'نسبة من المحصل'
                        };
                    ?>
                    <tr class="cat-head">
                        <td colspan="5"><strong><i class="fas fa-building ms-1"></i><?= htmlspecialchars($deptName) ?> — <?= getPaymentTypeTextSalary($pt) ?> (<?= $cr ?>% <?= $commLabel ?>)</strong></td>
                    </tr>
                    
                    <?php if (!empty($patients)): ?>
                        <?php foreach ($patients as $pid => $pdata): ?>
                        <tr>
                            <td>
                                <strong>👤 <?= htmlspecialchars($pdata['patient_name']) ?></strong>
                                <small class="text-muted">📁 #<?= htmlspecialchars($pdata['patient_number']) ?></small>
                                <br><small class="text-muted">🧾 <?= htmlspecialchars($pdata['invoice_number']) ?></small>
                                <?php foreach ($pdata['services'] as $svc): ?>
                                <br><small style="margin-right:20px;">• <?= htmlspecialchars($svc['service_name']) ?> 
                                    <?php if ($svc['quantity'] > 1): ?>(×<?= $svc['quantity'] ?>)<?php endif ?>
                                    <?php if ($svc['teeth']): ?><span class="text-info">🦷 <?= htmlspecialchars($svc['teeth']) ?></span><?php endif ?>
                                </small>
                                <?php endforeach; ?>
                            </td>
                            <td class="text-center"><?= formatCurrencySalary($pdata['invoice_total']) ?></td>
                            <td class="text-center text-success"><?= formatCurrencySalary($pdata['total_collected']) ?></td>
                            <td class="text-center"><?= $ct === 'REVENUE' ? '—' : formatCurrencySalary($pdata['paid_before']) ?></td>
                            <td class="text-center fw-bold"><?= formatCurrencySalary($pdata['total_share']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr><td colspan="5" class="text-muted text-center">لا توجد خدمات لهذا القسم في الفترة المحددة</td></tr>
                    <?php endif; ?>
                    
                    <?php if ($pt === 'FIXED' || $pt === 'FIXED_PERCENTAGE'): ?>
                    <tr style="background:#fef9e7;">
                        <td><strong>الراتب الأساسي</strong></td>
                        <td class="text-center"><?= formatCurrencySalary($b) ?></td>
                        <td class="text-center">—</td>
                        <td class="text-center">—</td>
                        <td class="text-center"><?= formatCurrencySalary($b) ?></td>
                    </tr>
                    <?php $totalBaseAndFixed += $b; ?>
                    <?php elseif ($pt === 'HOURLY' || $pt === 'HOURLY_PLUS_COMMISSION'): ?>
                    <tr style="background:#fef9e7;">
                        <td><strong>أجر الساعة (<?= formatCurrencySalary($h) ?> × 160)</strong></td>
                        <td class="text-center"><?= formatCurrencySalary($ht) ?></td>
                        <td class="text-center">—</td>
                        <td class="text-center">—</td>
                        <td class="text-center"><?= formatCurrencySalary($ht) ?></td>
                    </tr>
                    <?php $totalBaseAndFixed += $ht; ?>
                    <?php endif; ?>
                    
                    <tr>
                        <td><strong>إجمالي المحصل — <?= htmlspecialchars($deptName) ?></strong></td>
                        <td class="text-center"><strong><?= formatCurrencySalary($dt['total_revenue']) ?></strong></td>
                        <td class="text-center text-success"><strong><?= formatCurrencySalary($dt['total_collected']) ?></strong></td>
                        <td class="text-center"><strong><?= $ct === 'REVENUE' ? '—' : formatCurrencySalary($dt['paid_before']) ?></strong></td>
                        <td class="text-center"><strong><?= formatCurrencySalary($dt['total_share']) ?></strong></td>
                    </tr>
                    <?php 
                        $totalCommission += $dt['total_share'];
                        $totalAllCollected += $dt['total_collected'];
                        if ($ct !== 'REVENUE') $totalPaidBefore += $dt['paid_before'] ?? 0;
                    ?>
                    <?php endforeach; ?>
                    
                    <tr class="total-row" style="background:#d5f5e3; font-size:1.1em;">
                        <td><strong>🟰 إجمالي جميع الأقسام</strong></td>
                        <td class="text-center"><strong><?= formatCurrencySalary(array_sum(array_column($deptTotals, 'total_revenue'))) ?></strong></td>
                        <td class="text-center text-success"><strong><?= formatCurrencySalary($totalAllCollected) ?></strong></td>
                        <td class="text-center"><strong><?= formatCurrencySalary($totalPaidBefore) ?></strong></td>
                        <td class="text-center"><strong><?= formatCurrencySalary($totalCommission) ?></strong></td>
                    </tr>
                    
                    <?php $grandTotalBeforeDeductions = $totalBaseAndFixed + $totalCommission; ?>
                    <tr class="total-row" style="background:#eaf2f8; font-size:1.1em;">
                        <td><strong>💵 إجمالي المستحقات = أساسي (<?= formatCurrencySalary($totalBaseAndFixed) ?>) + عمولات (<?= formatCurrencySalary($totalCommission) ?>)</strong></td>
                        <td class="text-center" colspan="4"><strong style="font-size:1.15em;"><?= formatCurrencySalary($grandTotalBeforeDeductions) ?></strong></td>
                    </tr>

                    <?php if ($total_allowances > 0): ?>
                    <tr class="cat-head">
                        <td colspan="5"><strong><i class="fas fa-gift ms-1"></i>البدلات والإضافات</strong></td>
                    </tr>
                    <?php if ($transportation_val > 0): ?>
                    <tr><td>بدل مواصلات</td><td class="text-center"><?= formatCurrencySalary($transportation_val) ?></td><td class="text-center">—</td><td class="text-center">—</td><td class="text-center"><?= formatCurrencySalary($transportation_val) ?></td></tr>
                    <?php endif; ?>
                    <?php if ($housing_val > 0): ?>
                    <tr><td>بدل سكن</td><td class="text-center"><?= formatCurrencySalary($housing_val) ?></td><td class="text-center">—</td><td class="text-center">—</td><td class="text-center"><?= formatCurrencySalary($housing_val) ?></td></tr>
                    <?php endif; ?>
                    <?php if ($allowances_val > 0): ?>
                    <tr><td>بدلات أخرى</td><td class="text-center"><?= formatCurrencySalary($allowances_val) ?></td><td class="text-center">—</td><td class="text-center">—</td><td class="text-center"><?= formatCurrencySalary($allowances_val) ?></td></tr>
                    <?php endif; ?>
                    <?php if ($other_benefits_val > 0): ?>
                    <tr><td>مزايا أخرى</td><td class="text-center"><?= formatCurrencySalary($other_benefits_val) ?></td><td class="text-center">—</td><td class="text-center">—</td><td class="text-center"><?= formatCurrencySalary($other_benefits_val) ?></td></tr>
                    <?php endif; ?>
                    <?php endif; ?>
                    
                    <?php $grossSalary = $grandTotalBeforeDeductions + $total_allowances; ?>
                    <?php $taxAmount = $tax_rate > 0 ? ($grossSalary * $tax_rate / 100) : 0; ?>

                    <?php if ($tax_rate > 0): ?>
                    <tr class="cat-head">
                        <td colspan="5"><strong><i class="fas fa-minus-circle ms-1 text-danger"></i>الخصومات</strong></td>
                    </tr>
                    <tr><td>الضريبة (<?= $tax_rate ?>%)</td><td class="text-center text-danger">- <?= formatCurrencySalary($taxAmount) ?></td><td class="text-center">—</td><td class="text-center">—</td><td class="text-center text-danger">- <?= formatCurrencySalary($taxAmount) ?></td></tr>
                    <?php endif; ?>

                    <?php $netSalary = $grossSalary - $taxAmount; ?>
                    <tr class="total-row" style="background:#abebc6; font-size:1.2em;">
                        <td><strong>✅ صافي الراتب المستحق</strong></td>
                        <td class="text-center" colspan="4"><strong style="font-size:1.3em;color:#166534;"><?= formatCurrencySalary($netSalary) ?></strong></td>
                    </tr>
                </tbody>
            </table>
            <div class="salary-print-footer print-only">
                <?php echo htmlspecialchars($footerText); ?><br>
                <span>تمت الطباعة في: <?php echo $printDate; ?> الساعة <?php echo $printTime; ?></span>
            </div>
        </div>
    </div>

    <div class="card mb-4 no-print">
        <div class="card-header">
            <h6 class="card-title mb-0"><i class="fas fa-clock ms-2"></i>معلومات النظام</h6>
        </div>
        <div class="card-body">
            <div class="row">
                <div class="col-md-3"><strong>تاريخ الإنشاء:</strong><br><?php echo formatDateArSalary($employee['created_at']); ?></div>
                <div class="col-md-3"><strong>آخر تحديث:</strong><br><?php echo formatDateArSalary($employee['updated_at']); ?></div>
                <div class="col-md-3"><strong>تم الإنشاء بواسطة:</strong><br><?php echo htmlspecialchars($employee['created_by_name'] ?? '---'); ?></div>
                <div class="col-md-3"><strong>آخر تحديث بواسطة:</strong><br><?php echo htmlspecialchars($employee['updated_by_name'] ?? '---'); ?></div>
            </div>
        </div>
    </div>
    
    <div class="d-flex justify-content-center flex-wrap gap-3 mt-3 mb-4">
        <?php if ($isSalaryEditor): ?>
        <a href="salaries.php?action=edit&id=<?php echo $employee['id']; ?>" class="action-btn edit-btn px-4 py-2">
            <i class="fas fa-pencil"></i> تعديل الراتب
        </a>
        <?php endif; ?>
        <a href="salaries.php" class="action-btn view-btn px-4 py-2">
            <i class="fas fa-arrow-right"></i> رجوع للقائمة
        </a>
    </div>

    <?php elseif ($action == 'edit' && $employee): ?>
    <!-- ==================== نموذج تعديل الراتب (متعدد الأقسام) ==================== -->

    <!-- بطاقة تعريفية مصغرة -->
    <div class="card mb-4">
        <div class="card-body d-flex align-items-center gap-4 flex-wrap">
            <div style="position:relative;flex-shrink:0;">
                <?php 
                $photoExists = !empty($employee['profile_photo']) && file_exists(dirname(__DIR__, 2) . '/uploads/employees/' . $employee['profile_photo']);
                $photoUrl = $photoExists ? (BASE_URL . '/uploads/employees/' . $employee['profile_photo']) : '';
                ?>
                <?php if ($photoExists): ?>
                    <div class="doctor-avatar has-photo" style="background-image:url('<?php echo $photoUrl; ?>');background-size:cover;background-position:center;font-size:0;width:60px;height:60px;"></div>
                <?php else: ?>
                    <div class="doctor-avatar" style="width:60px;height:60px;font-size:1.2rem;">
                        <?php 
                        echo mb_substr($employee['first_name'], 0, 1) . mb_substr($employee['last_name'], 0, 1);
                        ?>
                    </div>
                <?php endif; ?>
            </div>
            <div>
                <h5 class="mb-1"><?php echo htmlspecialchars($employee['first_name'] . ' ' . ($employee['father_name'] ? $employee['father_name'] . ' ' : '') . $employee['last_name']); ?></h5>
                <p class="text-muted mb-0"><?php echo getEmployeeTypeTextSalary($employee['employee_type']); ?> | #<?php echo htmlspecialchars($employee['employee_number']); ?></p>
            </div>
            <div class="me-auto"></div>
            <div class="text-start small">
                <span class="text-muted">إجمالي الرواتب (جميع الأقسام):</span>
                <strong class="text-success">
                    <?php 
                    $totalDeptSalary = 0;
                    foreach ($employeeDepartments as $dept) {
                        $base = (float)($dept['base_salary'] ?? 0);
                        $hourly = (float)($dept['hourly_rate'] ?? 0);
                        $commRate = (float)($dept['commission_rate'] ?? 0);
                        $target = (float)($dept['target_specialties'] ?? 0);
                        $paymentType = $dept['payment_type'];
                        $deptSalary = 0;
                        if ($paymentType == 'FIXED') $deptSalary = $base;
                        elseif ($paymentType == 'HOURLY') $deptSalary = $hourly * 160;
                        elseif ($paymentType == 'PERCENTAGE') $deptSalary = ($commRate * $target) / 100;
                        elseif ($paymentType == 'HOURLY_PLUS_COMMISSION') $deptSalary = ($hourly * 160) + (($commRate * $target) / 100);
                        elseif ($paymentType == 'FIXED_PERCENTAGE') $deptSalary = $base + (($commRate * $target) / 100);
                        $totalDeptSalary += $deptSalary;
                    }
                    echo $totalDeptSalary > 0 ? formatCurrencySalary($totalDeptSalary) : 'غير محدد';
                    ?>
                </strong>
            </div>
        </div>
    </div>

    <!-- نموذج تعديل الأقسام والرواتب -->
    <form method="POST" action="?action=update_salary&id=<?php echo $employee['id']; ?>" id="salaryForm">
        
        <div id="deptCardsContainer">
            <?php foreach ($employeeDepartments as $di => $ed): ?>
            <div class="card mb-3 dept-card" data-index="<?php echo $di; ?>">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h6 class="card-title mb-0"><i class="fas fa-building ms-2"></i><span class="dept-header"><?php echo htmlspecialchars($ed['department_name'] ?? 'قسم جديد'); ?></span></h6>
                    <button type="button" class="btn btn-sm btn-outline-danger remove-dept" onclick="removeDept(this)" <?php echo $di === 0 ? 'disabled' : ''; ?>>
                        <i class="fas fa-times"></i>
                    </button>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">القسم <span class="text-danger">*</span></label>
                            <select class="form-select dept-select" name="dept[<?php echo $di; ?>][department_id]" required onchange="updateDeptHeader(this)">
                                <option value="">-- اختر القسم --</option>
                                <?php foreach ($departments as $dept): ?>
                                <option value="<?php echo $dept['id']; ?>" <?php echo $dept['id'] == $ed['department_id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($dept['department_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">نظام الدفع <span class="text-danger">*</span></label>
                            <select class="form-select payment-select" name="dept[<?php echo $di; ?>][payment_type]" required onchange="toggleDeptFields(this); calculateAll()">
                                <option value="FIXED" <?php echo $ed['payment_type'] == 'FIXED' ? 'selected' : ''; ?>>راتب ثابت</option>
                                <option value="HOURLY" <?php echo $ed['payment_type'] == 'HOURLY' ? 'selected' : ''; ?>>بالساعة</option>
                                <option value="PERCENTAGE" <?php echo $ed['payment_type'] == 'PERCENTAGE' ? 'selected' : ''; ?>>نسبة عمولة فقط</option>
                                <option value="HOURLY_PLUS_COMMISSION" <?php echo $ed['payment_type'] == 'HOURLY_PLUS_COMMISSION' ? 'selected' : ''; ?>>ساعات + عمولة</option>
                                <option value="FIXED_PERCENTAGE" <?php echo $ed['payment_type'] == 'FIXED_PERCENTAGE' ? 'selected' : ''; ?>>راتب ثابت + عمولة</option>
                            </select>
                        </div>
                    </div>
                    <div class="row dept-fields">
                        <div class="col-md-6 mb-3 field-base-salary" style="display:<?php echo in_array($ed['payment_type'], ['FIXED', 'FIXED_PERCENTAGE']) ? 'block' : 'none'; ?>">
                            <label class="form-label">الراتب الأساسي</label>
                            <input type="number" step="0.01" class="form-control dept-base-salary" name="dept[<?php echo $di; ?>][base_salary]" value="<?php echo $ed['base_salary']; ?>" oninput="calculateAll()">
                        </div>
                        <div class="col-md-6 mb-3 field-hourly-rate" style="display:<?php echo in_array($ed['payment_type'], ['HOURLY', 'HOURLY_PLUS_COMMISSION']) ? 'block' : 'none'; ?>">
                            <label class="form-label">الأجر بالساعة</label>
                            <input type="number" step="0.01" class="form-control dept-hourly-rate" name="dept[<?php echo $di; ?>][hourly_rate]" value="<?php echo $ed['hourly_rate']; ?>" oninput="calculateAll()">
                            <small class="text-muted">للموظفين بنظام الدفع بالساعة</small>
                        </div>
                        <div class="col-md-6 mb-3 field-commission-rate" style="display:<?php echo in_array($ed['payment_type'], ['PERCENTAGE', 'HOURLY_PLUS_COMMISSION', 'FIXED_PERCENTAGE']) ? 'block' : 'none'; ?>">
                            <label class="form-label">نسبة العمولة (%)</label>
                            <input type="number" step="0.01" class="form-control dept-commission-rate" name="dept[<?php echo $di; ?>][commission_rate]" value="<?php echo $ed['commission_rate']; ?>" oninput="calculateAll()">
                        </div>
                        <div class="col-md-6 mb-3 field-commission-type" style="display:<?php echo in_array($ed['payment_type'], ['PERCENTAGE', 'HOURLY_PLUS_COMMISSION', 'FIXED_PERCENTAGE']) ? 'block' : 'none'; ?>">
                            <label class="form-label">نوع العمولة</label>
                            <select class="form-select dept-commission-type" name="dept[<?php echo $di; ?>][commission_type]">
                                <option value="COLLECTED" <?php echo ($ed['commission_type'] ?? 'COLLECTED') == 'COLLECTED' ? 'selected' : ''; ?>>نسبة من المبلغ المحصل</option>
                                <option value="REVENUE" <?php echo ($ed['commission_type'] ?? '') == 'REVENUE' ? 'selected' : ''; ?>>نسبة من إجمالي الإيرادات</option>
                                <option value="PROCEDURE" <?php echo ($ed['commission_type'] ?? '') == 'PROCEDURE' ? 'selected' : ''; ?>>قيمة ثابتة لكل إجراء</option>
                            </select>
                        </div>
                        <div class="col-md-6 mb-3 field-target" style="display:<?php echo in_array($ed['payment_type'], ['PERCENTAGE', 'HOURLY_PLUS_COMMISSION', 'FIXED_PERCENTAGE']) ? 'block' : 'none'; ?>">
                            <label class="form-label">الأهداف الخاصة (قيمة)</label>
                            <input type="number" step="0.01" class="form-control dept-target" name="dept[<?php echo $di; ?>][target_specialties]" value="<?php echo $ed['target_specialties']; ?>" oninput="calculateAll()">
                            <small class="text-muted">قيمة الهدف لحساب العمولة</small>
                        </div>
                    </div>
                    <div class="dept-preview text-success small">
                        <i class="fas fa-calculator ms-1"></i>راتب هذا القسم: <strong class="dept-salary-preview"><?php echo formatCurrencySalary($ed['salary']); ?></strong>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        
        <div class="d-flex gap-2 mb-4">
            <button type="button" class="btn btn-outline-primary" onclick="addDept()">
                <i class="fas fa-plus ms-1"></i> إضافة قسم آخر
            </button>
        </div>
        
        <div class="alert alert-info" id="salary_preview">
            <strong><i class="fas fa-calculator ms-1"></i>إجمالي الراتب المتوقع (جميع الأقسام):</strong>
            <span id="preview_amount" class="fw-bold" style="font-size:1.2rem;"><?php echo formatCurrencySalary($employee['salary']); ?></span>
        </div>
        
        <hr>
        <div class="d-flex justify-content-end gap-2">
            <a href="salaries.php" class="btn btn-outline-custom">إلغاء</a>
            <button type="submit" class="btn btn-primary-custom">
                <i class="fas fa-save ms-2"></i>حفظ التعديلات
            </button>
        </div>
    </form>

    <!-- قالب مخفي لإضافة قسم جديد -->
    <template id="deptTemplate">
        <div class="card mb-3 dept-card" data-index="__IDX__">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h6 class="card-title mb-0"><i class="fas fa-building ms-2"></i><span class="dept-header">قسم جديد</span></h6>
                <button type="button" class="btn btn-sm btn-outline-danger remove-dept" onclick="removeDept(this)">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div class="card-body">
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">القسم <span class="text-danger">*</span></label>
                        <select class="form-select dept-select" name="dept[__IDX__][department_id]" required onchange="updateDeptHeader(this)">
                            <option value="">-- اختر القسم --</option>
                            <?php foreach ($departments as $dept): ?>
                            <option value="<?php echo $dept['id']; ?>"><?php echo htmlspecialchars($dept['department_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">نظام الدفع <span class="text-danger">*</span></label>
                        <select class="form-select payment-select" name="dept[__IDX__][payment_type]" required onchange="toggleDeptFields(this); calculateAll()">
                            <option value="FIXED">راتب ثابت</option>
                            <option value="HOURLY">بالساعة</option>
                            <option value="PERCENTAGE">نسبة عمولة فقط</option>
                            <option value="HOURLY_PLUS_COMMISSION">ساعات + عمولة</option>
                            <option value="FIXED_PERCENTAGE">راتب ثابت + عمولة</option>
                        </select>
                    </div>
                </div>
                <div class="row dept-fields">
                    <div class="col-md-6 mb-3 field-base-salary" style="display:none">
                        <label class="form-label">الراتب الأساسي</label>
                        <input type="number" step="0.01" class="form-control dept-base-salary" name="dept[__IDX__][base_salary]" value="0" oninput="calculateAll()">
                    </div>
                    <div class="col-md-6 mb-3 field-hourly-rate" style="display:none">
                        <label class="form-label">الأجر بالساعة</label>
                        <input type="number" step="0.01" class="form-control dept-hourly-rate" name="dept[__IDX__][hourly_rate]" value="0" oninput="calculateAll()">
                        <small class="text-muted">للموظفين بنظام الدفع بالساعة</small>
                    </div>
                    <div class="col-md-6 mb-3 field-commission-rate" style="display:none">
                        <label class="form-label">نسبة العمولة (%)</label>
                        <input type="number" step="0.01" class="form-control dept-commission-rate" name="dept[__IDX__][commission_rate]" value="0" oninput="calculateAll()">
                    </div>
                    <div class="col-md-6 mb-3 field-commission-type" style="display:none">
                        <label class="form-label">نوع العمولة</label>
                        <select class="form-select dept-commission-type" name="dept[__IDX__][commission_type]">
                            <option value="COLLECTED">نسبة من المبلغ المحصل</option>
                            <option value="REVENUE">نسبة من إجمالي الإيرادات</option>
                            <option value="PROCEDURE">قيمة ثابتة لكل إجراء</option>
                        </select>
                    </div>
                    <div class="col-md-6 mb-3 field-target" style="display:none">
                        <label class="form-label">الأهداف الخاصة (قيمة)</label>
                        <input type="number" step="0.01" class="form-control dept-target" name="dept[__IDX__][target_specialties]" value="0" oninput="calculateAll()">
                        <small class="text-muted">قيمة الهدف لحساب العمولة</small>
                    </div>
                </div>
                <div class="dept-preview text-success small">
                    <i class="fas fa-calculator ms-1"></i>راتب هذا القسم: <strong class="dept-salary-preview">$0.00</strong>
                </div>
            </div>
        </div>
    </template>

    <?php else: ?>
    <!-- ==================== قائمة الموظفين ==================== -->
    
    <!-- أزرار الإجراءات -->
    <?php if ($isSalaryEditor): ?>
    <div class="d-flex flex-wrap gap-2 mb-4">
        <form method="POST" action="?action=correct_all" class="d-inline">
            <button type="submit" class="btn btn-primary-custom" onclick="return confirm('هل أنت متأكد من تصحيح رواتب جميع الموظفين؟ سيتم تحديث الراتب الإجمالي تلقائياً لكافة أنظمة الدفع.')">
                <i class="fas fa-sync-alt ms-2"></i>تصحيح جميع الرواتب
            </button>
        </form>
        <span class="text-muted small d-flex align-items-center">
            <i class="fas fa-info-circle ms-1"></i>
            يحسب الراتب الإجمالي تلقائياً حسب نظام الدفع
        </span>
    </div>
    <?php endif; ?>

    <?php if (empty($employees)): ?>
    <div class="empty-state fade-in-up">
        <i class="fas fa-users-slash"></i>
        <h4>لا يوجد موظفين</h4>
        <p class="text-muted small">لا توجد بيانات رواتب للموظفين</p>
    </div>
    <?php else: ?>
    
    <!-- فلتر سريع -->
    <div class="d-flex flex-wrap gap-2 mb-3">
        <button class="quick-filter-btn active" data-filter="all">الكل (<?php echo $stats['total']; ?>)</button>
        <button class="quick-filter-btn" data-filter="FIXED">ثابت (<?php echo $stats['fixed']; ?>)</button>
        <button class="quick-filter-btn" data-filter="HOURLY">بالساعة (<?php echo $stats['hourly'] + $stats['hourly_commission']; ?>)</button>
        <button class="quick-filter-btn" data-filter="PERCENTAGE">عمولة (<?php echo $stats['percentage']; ?>)</button>
        <button class="quick-filter-btn" data-filter="FIXED_PERCENTAGE">ثابت+عمولة (<?php echo $stats['fixed_percentage']; ?>)</button>
    </div>
    
    <div class="role-grid" id="employeeGrid">
        <?php $loopIdx = 0; foreach ($employees as $emp): $loopIdx++; ?>
        <div class="role-card fade-in-up employee-card" data-payment="<?php echo htmlspecialchars($emp['payment_type']); ?>" style="animation-delay: <?php echo $loopIdx * 0.035; ?>s">
            <div class="role-card-header">
                <div class="d-flex align-items-center gap-3">
                    <div class="role-icon-box">
                        <?php 
                        $hasCardPhoto = !empty($emp['profile_photo']) && file_exists(dirname(__DIR__, 2) . '/uploads/employees/' . $emp['profile_photo']);
                        if ($hasCardPhoto): ?>
                            <img src="<?php echo BASE_URL; ?>/uploads/employees/<?php echo htmlspecialchars($emp['profile_photo']); ?>" 
                                 style="width:44px;height:44px;border-radius:50%;object-fit:cover;">
                        <?php else: ?>
                            <i class="fas fa-user"></i>
                        <?php endif; ?>
                    </div>
                    <div>
                        <div class="role-name-text"><?php echo htmlspecialchars($emp['first_name'] . ' ' . ($emp['father_name'] ? $emp['father_name'] . ' ' : '') . $emp['last_name']); ?></div>
                        <div class="role-key-text">#<?php echo htmlspecialchars($emp['employee_number']); ?></div>
                    </div>
                </div>
                <span class="system-badge <?php echo $emp['is_active'] ? 'active' : 'disabled'; ?> rounded-pill"><?php echo $emp['is_active'] ? 'نشط' : 'غير نشط'; ?></span>
            </div>
            <div class="role-card-body">
                <div class="role-desc">
                    <?php echo getEmployeeTypeTextSalary($emp['employee_type']); ?> | <?php echo getPaymentTypeTextSalary($emp['payment_type']); ?>
                </div>
                <div class="role-stats">
                    <span class="role-stat-item"><i class="fas fa-money-bill"></i> الأساسي: <?php echo formatCurrencySalary($emp['base_salary']); ?></span>
                    <span class="role-stat-item"><i class="fas fa-percentage"></i> العمولة: <?php echo $emp['commission_rate'] > 0 ? $emp['commission_rate'] . '%' : '---'; ?></span>
                    <span class="role-stat-item"><i class="fas fa-clock"></i> أجر/ساعة: <?php echo $emp['hourly_rate'] ? formatCurrencySalary($emp['hourly_rate']) : '---'; ?></span>
                    <span class="role-stat-item"><i class="fas fa-calculator"></i> <strong>الإجمالي:</strong> 
                        <?php 
                        $empTotal = (float)$emp['salary'];
                        if ($empTotal > 0) {
                            echo formatCurrencySalary($empTotal);
                        } elseif ($emp['payment_type'] == 'PERCENTAGE' && $emp['commission_rate'] > 0) {
                            echo '<span class="text-info">حسب الإيرادات</span>';
                        } else {
                            echo '---';
                        }
                        ?>
                    </span>
                </div>
            </div>
            <div class="role-actions">
                <a href="salaries.php?action=view&id=<?php echo $emp['id']; ?>" class="action-btn view-btn" title="عرض"><i class="fas fa-eye"></i><span>عرض</span></a>
                <?php if ($isSalaryEditor): ?>
                <a href="salaries.php?action=edit&id=<?php echo $emp['id']; ?>" class="action-btn edit-btn" title="تعديل"><i class="fas fa-pencil"></i><span>تعديل</span></a>
                <?php endif; ?>
                <?php if ($isSalaryAdmin): ?>
                <button onclick="deleteEntity('employee', <?php echo $emp['id']; ?>, '<?php echo addslashes(trim($emp['first_name'] . ' ' . $emp['last_name'])); ?>')" class="action-btn delete-btn" title="حذف"><i class="fas fa-trash"></i><span>حذف</span></button>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>
    
</div>

<script>
function deleteEntity(type, id, name) {
    if (!confirm('هل أنت متأكد من حذف (' + name + ') ؟\nلا يمكن التراجع عن هذا الإجراء!')) return;
    var fd = new FormData();
    fd.append('csrf_token', '<?php echo generateCSRFToken(); ?>');
    fd.append('entity_type', type);
    fd.append('entity_id', id);
    var form = document.createElement('form');
    form.method = 'POST'; form.action = '../data_previous/delete_handler.php';
    var f = {csrf_token: fd.get('csrf_token'), entity_type: fd.get('entity_type'), entity_id: fd.get('entity_id')};
    for (var k in f) { var i = document.createElement('input'); i.type = 'hidden'; i.name = k; i.value = f[k]; form.appendChild(i); }
    document.body.appendChild(form); form.submit();
}
function toggleDeptFields(selectEl) {
    var card = selectEl.closest('.dept-card');
    if (!card) return;
    var val = selectEl.value;
    card.querySelector('.field-base-salary').style.display = (val === 'FIXED' || val === 'FIXED_PERCENTAGE') ? 'block' : 'none';
    card.querySelector('.field-hourly-rate').style.display = (val === 'HOURLY' || val === 'HOURLY_PLUS_COMMISSION') ? 'block' : 'none';
    var showComm = (val === 'PERCENTAGE' || val === 'HOURLY_PLUS_COMMISSION' || val === 'FIXED_PERCENTAGE');
    card.querySelector('.field-commission-rate').style.display = showComm ? 'block' : 'none';
    card.querySelector('.field-commission-type').style.display = showComm ? 'block' : 'none';
    card.querySelector('.field-target').style.display = showComm ? 'block' : 'none';
}

function calcDeptSalary(card) {
    var val = card.querySelector('.payment-select').value;
    var base = parseFloat(card.querySelector('.dept-base-salary')?.value) || 0;
    var hourly = parseFloat(card.querySelector('.dept-hourly-rate')?.value) || 0;
    var commRate = parseFloat(card.querySelector('.dept-commission-rate')?.value) || 0;
    var target = parseFloat(card.querySelector('.dept-target')?.value) || 0;
    var total = 0;
    if (val === 'FIXED') total = base;
    else if (val === 'HOURLY') total = hourly * 160;
    else if (val === 'PERCENTAGE') total = (commRate * target) / 100;
    else if (val === 'HOURLY_PLUS_COMMISSION') total = (hourly * 160) + ((commRate * target) / 100);
    else if (val === 'FIXED_PERCENTAGE') total = base + ((commRate * target) / 100);
    return total;
}

function calculateAll() {
    var total = 0;
    document.querySelectorAll('.dept-card').forEach(function(card) {
        var s = calcDeptSalary(card);
        total += s;
        var prev = card.querySelector('.dept-salary-preview');
        if (prev) prev.textContent = formatCurrency(s);
    });
    document.getElementById('preview_amount').textContent = formatCurrency(total);
}

function updateDeptHeader(selectEl) {
    var card = selectEl.closest('.dept-card');
    if (!card) return;
    var header = card.querySelector('.dept-header');
    var selected = selectEl.options[selectEl.selectedIndex];
    header.textContent = selected ? selected.text : 'قسم جديد';
}

function addDept() {
    var container = document.getElementById('deptCardsContainer');
    var idx = container.querySelectorAll('.dept-card').length;
    var html = document.getElementById('deptTemplate').innerHTML.replace(/__IDX__/g, idx);
    var temp = document.createElement('div');
    temp.innerHTML = html;
    container.appendChild(temp.firstElementChild);
    calculateAll();
}

function removeDept(btn) {
    var card = btn.closest('.dept-card');
    if (card && document.querySelectorAll('.dept-card').length > 1) {
        card.remove();
        // إعادة ترتيب indices
        document.querySelectorAll('.dept-card').forEach(function(c, i) {
            c.dataset.index = i;
            c.querySelectorAll('[name^="dept["]').forEach(function(el) {
                el.name = el.name.replace(/dept\[\d+\]/, 'dept[' + i + ']');
            });
        });
        calculateAll();
    }
}

function formatCurrency(amount) {
    return amount.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2}) + ' USD';
}

// فلتر سريع حسب نظام الدفع
document.addEventListener('DOMContentLoaded', function() {
    var filterBtns = document.querySelectorAll('.quick-filter-btn');
    var cards = document.querySelectorAll('.employee-card');
    
    filterBtns.forEach(function(btn) {
        btn.addEventListener('click', function() {
            filterBtns.forEach(function(b) { b.classList.remove('active'); });
            this.classList.add('active');
            
            var filter = this.getAttribute('data-filter');
            cards.forEach(function(card) {
                if (filter === 'all' || card.getAttribute('data-payment') === filter) {
                    card.style.display = '';
                } else {
                    card.style.display = 'none';
                }
            });
        });
    });
    
    if (document.getElementById('salaryForm')) {
        calculateAll();
    }
});

function sendSalaryViaBot(id, month, year) {
    if (!confirm('هل أنت متأكد من إرسال كشف الراتب عبر البوت؟')) return;
    var btn = document.getElementById('btnSendBot');
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> جاري الإرسال...';
    
    fetch('ajax/send_salary_bot.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'employee_id=' + id + '&month=' + (month || '') + '&year=' + (year || '')
    })
    .then(r => r.text())
    .then(text => { try { return JSON.parse(text); } catch(e) { throw new Error('استجابة غير صالحة'); } })
    .then(data => {
        if (data.success) alert('✅ ' + data.message);
        else alert('⚠️ ' + data.message);
    })
    .catch(e => alert('❌ خطأ: ' + e.message))
    .finally(() => {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-send"></i> إرسال عبر البوت';
    });
}

function sendSalaryExcel(id, month, year) {
    if (!confirm('هل أنت متأكد من إرسال كشف الراتب بصيغة Excel عبر البوت؟')) return;
    var btn = document.getElementById('btnSendExcel');
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> جاري الإرسال...';

    var formData = new FormData();
    formData.append('employee_id', id);
    formData.append('month', month || '');
    formData.append('year', year || '');

    fetch('ajax/send_salary_excel.php', {
        method: 'POST',
        headers: { 'X-CSRF-Token': window.csrfToken || '' },
        body: formData
    })
    .then(r => r.text())
    .then(text => { try { return JSON.parse(text); } catch(e) { throw new Error('استجابة غير صالحة'); } })
    .then(data => {
        if (data.success) alert('✅ ' + (data.message || 'تم إرسال كشف الراتب بصيغة Excel بنجاح'));
        else alert('⚠️ ' + (data.message || 'فشل الإرسال'));
    })
    .catch(e => alert('❌ خطأ: ' + e.message))
    .finally(() => {
        btn.disabled = false;
        btn.innerHTML = '<i class="bi bi-file-earmark-excel"></i> إرسال كشف Excel';
    });
}
</script>

<?php include '../../includes/footer.php'; ?>