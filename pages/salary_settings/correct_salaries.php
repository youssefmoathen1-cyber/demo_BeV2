<?php
// pages/employees/correct_salaries.php
/**
 * صفحة إدارة الرواتب والأجور - متكاملة
 * الإصدار: 3.2.0
 * التاريخ: 2026-04-07
 * الوظائف: عرض، إضافة، تعديل، تفعيل/تعطيل، حذف
 * أنظمة الدفع: راتب ثابت، بالساعة، ساعات + عمولة، عمولة فقط، ثابت + عمولة
 */

require_once '../../config/config.php';

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    echo "<script>window.location.href = '../../logout.php';</script>";
    exit;
}

// التحقق من الصلاحيات
if (!hasPermission('employees', 'allow_view')) {
    echo "<script>window.location.href = '../../unauthorized.php';</script>";
    exit;
}

$action = $_GET['action'] ?? 'list';
$employee_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

// ==================== دوال مساعدة ====================

function formatCurrencySalary($amount) {
    if ($amount === null || $amount === '') return '---';
    return number_format((float)$amount, 2, '.', ',') . ' USD';
}

function formatNumberSalary($number) {
    return number_format((float)$number, 0, '.', ',');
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

function getEmployeeTypeTextSalary($type) {
    $texts = [
        'DOCTOR' => 'طبيب',
        'NURSE' => 'ممرض',
        'ADMIN' => 'إداري',
        'ACCOUNTANT' => 'محاسب',
        'RECEPTIONIST' => 'استقبال',
        'LAB_TECH' => 'فني مخبر'
    ];
    return $texts[$type] ?? $type;
}

function getPaymentTypeTextSalary($type) {
    $texts = [
        'FIXED' => 'راتب ثابت',
        'HOURLY' => 'بالساعة',
        'HOURLY_PLUS_COMMISSION' => 'ساعات + عمولة',
        'PERCENTAGE' => 'نسبة عمولة فقط',
        'FIXED_PERCENTAGE' => 'راتب ثابت + عمولة',
        'PERFORMANCE' => 'على أساس الأداء'
    ];
    return $texts[$type] ?? $type;
}

function getEmploymentStatusText($status) {
    $texts = [
        'ACTIVE' => 'نشط',
        'INACTIVE' => 'غير نشط',
        'SUSPENDED' => 'موقوف'
    ];
    return $texts[$status] ?? $status;
}

function getEmploymentStatusBadgeClass($status) {
    $classes = [
        'ACTIVE' => 'bg-success',
        'INACTIVE' => 'bg-secondary',
        'SUSPENDED' => 'bg-warning'
    ];
    return $classes[$status] ?? 'bg-light';
}

function safeGet($array, $key, $default = 0) {
    return isset($array[$key]) ? $array[$key] : $default;
}

// دالة إنشاء رقم موظف
function generateEmployeeNumberSalary($pdo) {
    $year = date('Y');
    $stmt = $pdo->prepare("SELECT employee_number FROM employees WHERE employee_number LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute(["EMP-{$year}-%"]);
    $lastEmployee = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($lastEmployee) {
        $lastNumber = intval(substr($lastEmployee['employee_number'], -4));
        $newNumber = str_pad($lastNumber + 1, 4, '0', STR_PAD_LEFT);
    } else {
        $newNumber = '0001';
    }
    
    return "EMP-{$year}-{$newNumber}";
}

/**
 * دالة حساب العمولة الفعلية للطبيب من الفواتير والإيصالات
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param int $doctor_id معرف الطبيب
 * @param int $year السنة
 * @param int $month الشهر
 * @param string $commission_type نوع العمولة (COLLECTED/REVENUE)
 * @param float $commission_rate نسبة العمولة
 * @return array ['amount' => float, 'details' => array]
 */
function getDoctorActualCommission($pdo, $doctor_id, $year, $month, $commission_type, $commission_rate) {
    $first_day = date('Y-m-01', strtotime("{$year}-{$month}-01"));
    $last_day = date('Y-m-t', strtotime("{$year}-{$month}-01"));
    
    $commission_amount = 0;
    $details = [
        'total_revenue' => 0,
        'total_collected' => 0,
        'invoices_count' => 0,
        'receipts_count' => 0
    ];
    
    try {
        if ($commission_type == 'REVENUE') {
            // حساب العمولة من إجمالي الفواتير (الإيرادات)
            $stmt = $pdo->prepare("
                SELECT 
                    COALESCE(SUM(i.total_amount), 0) as total_revenue,
                    COUNT(DISTINCT i.id) as invoices_count
                FROM invoices i
                INNER JOIN patient_visits pv ON i.visit_id = pv.id
                WHERE pv.doctor_id = ? 
                    AND i.invoice_date BETWEEN ? AND ?
                    AND i.status != 'CANCELLED'
                    AND i.deleted_at IS NULL
            ");
            $stmt->execute([$doctor_id, $first_day, $last_day]);
            $data = $stmt->fetch(PDO::FETCH_ASSOC);
            
            $details['total_revenue'] = floatval($data['total_revenue']);
            $details['invoices_count'] = intval($data['invoices_count']);
            $commission_amount = $details['total_revenue'] * ($commission_rate / 100);
            
        } else {
            // حساب العمولة من المبالغ المحصلة (COLLECTED - الافتراضي)
            // من جدول receivables (المقبوضات)
            $stmt = $pdo->prepare("
                SELECT 
                    COALESCE(SUM(r.amount_in_usd), 0) as total_collected,
                    COUNT(DISTINCT r.id) as receipts_count
                FROM receivables r
                INNER JOIN invoices i ON r.invoice_id = i.id
                INNER JOIN patient_visits pv ON i.visit_id = pv.id
                WHERE pv.doctor_id = ? 
                    AND r.payment_date BETWEEN ? AND ?
                    AND r.status = 'COMPLETED'
                    AND r.deleted_at IS NULL
            ");
            $stmt->execute([$doctor_id, $first_day, $last_day]);
            $data = $stmt->fetch(PDO::FETCH_ASSOC);
            
            $details['total_collected'] = floatval($data['total_collected']);
            $details['receipts_count'] = intval($data['receipts_count']);
            $commission_amount = $details['total_collected'] * ($commission_rate / 100);
        }
        
    } catch (PDOException $e) {
        error_log("Error calculating doctor commission: " . $e->getMessage());
    }
    
    return ['amount' => $commission_amount, 'details' => $details];
}

/**
 * دالة حساب العمولة الفعلية للممرض/فني مخبر من الإجراءات
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param int $assistant_id معرف المساعد (ممرض/فني)
 * @param int $year السنة
 * @param int $month الشهر
 * @param string $commission_type نوع العمولة (PROCEDURE/PERCENTAGE)
 * @param float $commission_rate نسبة/قيمة العمولة
 * @return array ['amount' => float, 'details' => array]
 */
function getAssistantActualCommission($pdo, $assistant_id, $year, $month, $commission_type, $commission_rate) {
    $first_day = date('Y-m-01', strtotime("{$year}-{$month}-01"));
    $last_day = date('Y-m-t', strtotime("{$year}-{$month}-01"));
    
    $commission_amount = 0;
    $details = [
        'procedures_count' => 0,
        'total_procedures_value' => 0
    ];
    
    try {
        if ($commission_type == 'PROCEDURE') {
            // عمولة بقيمة ثابتة لكل إجراء
            $stmt = $pdo->prepare("
                SELECT 
                    COUNT(*) as procedures_count
                FROM visit_procedures vp
                WHERE vp.assistant_id = ? 
                    AND DATE(vp.created_at) BETWEEN ? AND ?
                    AND vp.status = 'COMPLETED'
            ");
            $stmt->execute([$assistant_id, $first_day, $last_day]);
            $data = $stmt->fetch(PDO::FETCH_ASSOC);
            
            $details['procedures_count'] = intval($data['procedures_count']);
            $commission_amount = $details['procedures_count'] * $commission_rate;
            
        } else {
            // عمولة بنسبة من قيمة الإجراءات (PERCENTAGE)
            $stmt = $pdo->prepare("
                SELECT 
                    COALESCE(SUM(vp.final_price), 0) as total_procedures_value,
                    COUNT(*) as procedures_count
                FROM visit_procedures vp
                WHERE vp.assistant_id = ? 
                    AND DATE(vp.created_at) BETWEEN ? AND ?
                    AND vp.status = 'COMPLETED'
            ");
            $stmt->execute([$assistant_id, $first_day, $last_day]);
            $data = $stmt->fetch(PDO::FETCH_ASSOC);
            
            $details['total_procedures_value'] = floatval($data['total_procedures_value']);
            $details['procedures_count'] = intval($data['procedures_count']);
            $commission_amount = $details['total_procedures_value'] * ($commission_rate / 100);
        }
        
    } catch (PDOException $e) {
        error_log("Error calculating assistant commission: " . $e->getMessage());
    }
    
    return ['amount' => $commission_amount, 'details' => $details];
}

/**
 * دالة حساب العمولة الفعلية للموظف حسب نوعه
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param int $employee_id معرف الموظف
 * @param string $employee_type نوع الموظف
 * @param int $year السنة
 * @param int $month الشهر
 * @param string $commission_type نوع العمولة
 * @param float $commission_rate نسبة/قيمة العمولة
 * @return array ['amount' => float, 'details' => array]
 */
function getEmployeeActualCommission($pdo, $employee_id, $employee_type, $year, $month, $commission_type, $commission_rate) {
    if ($commission_rate <= 0) {
        return ['amount' => 0, 'details' => ['message' => 'نسبة العمولة 0%']];
    }
    
    switch ($employee_type) {
        case 'DOCTOR':
            return getDoctorActualCommission($pdo, $employee_id, $year, $month, $commission_type, $commission_rate);
        case 'NURSE':
        case 'LAB_TECH':
            return getAssistantActualCommission($pdo, $employee_id, $year, $month, $commission_type, $commission_rate);
        default:
            return ['amount' => 0, 'details' => ['message' => 'هذا النوع من الموظفين لا يشمل عمولات']];
    }
}

/**
 * دالة حساب ساعات العمل للموظف في شهر محدد
 */
function getEmployeeWorkHours($pdo, $employee_id, $year, $month) {
    $first_day = date('Y-m-01', strtotime("{$year}-{$month}-01"));
    $last_day = date('Y-m-t', strtotime("{$year}-{$month}-01"));
    
    $stmt = $pdo->prepare("
        SELECT 
            COALESCE(SUM(total_hours), 0) as total_hours,
            COALESCE(SUM(overtime_hours), 0) as overtime_hours,
            COUNT(*) as working_days,
            SUM(CASE WHEN status = 'PRESENT' THEN 1 ELSE 0 END) as present_days,
            SUM(CASE WHEN status = 'ABSENT' THEN 1 ELSE 0 END) as absent_days,
            SUM(CASE WHEN status = 'LATE' THEN 1 ELSE 0 END) as late_days,
            SUM(CASE WHEN status = 'VACATION' THEN 1 ELSE 0 END) as vacation_days,
            SUM(CASE WHEN status = 'SICK_LEAVE' THEN 1 ELSE 0 END) as sick_days
        FROM attachments
        WHERE employee_id = ? 
            AND YEAR(work_date) = ? 
            AND MONTH(work_date) = ?
            AND source_type = 'WORK_HOURS'
            AND deleted_at IS NULL
    ");
    $stmt->execute([$employee_id, $year, $month]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

// ==================== معالجة POST ====================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        // ==================== إضافة موظف جديد ====================
        if ($action == 'add') {
            $data = $_POST;
            
            // التحقق من البيانات المطلوبة
            if (empty($data['first_name']) || empty($data['last_name']) || empty($data['employee_type'])) {
                throw new Exception('الاسم الأول واسم العائلة ونوع الموظف مطلوبة');
            }
            
            $employeeNumber = generateEmployeeNumberSalary($pdo);
            
            // حساب الراتب الإجمالي
            $salary = null;
            if ($data['payment_type'] == 'FIXED') {
                $salary = $data['base_salary'] ?? 0;
            } elseif ($data['payment_type'] == 'FIXED_PERCENTAGE') {
                $salary = $data['base_salary'] ?? 0;
            } elseif ($data['payment_type'] == 'HOURLY_PLUS_COMMISSION') {
                $salary = null;
            }
            
            $stmt = $pdo->prepare("
                INSERT INTO employees (
                    employee_number, first_name, father_name, last_name,
                    national_id, date_of_birth, gender, phone, mobile, email,
                    address, job_title, job_title_ar, department_id, employee_type,
                    hire_date, payment_type, base_salary, commission_rate,
                    target_specialties, salary, employment_status, hourly_rate,
                    commission_type, created_by, updated_by, is_active
                ) VALUES (
                    :employee_number, :first_name, :father_name, :last_name,
                    :national_id, :date_of_birth, :gender, :phone, :mobile, :email,
                    :address, :job_title, :job_title_ar, :department_id, :employee_type,
                    :hire_date, :payment_type, :base_salary, :commission_rate,
                    :target_specialties, :salary, :employment_status, :hourly_rate,
                    :commission_type, :created_by, :updated_by, :is_active
                )
            ");
            
            $result = $stmt->execute([
                ':employee_number' => $employeeNumber,
                ':first_name' => $data['first_name'],
                ':father_name' => $data['father_name'] ?? null,
                ':last_name' => $data['last_name'],
                ':national_id' => $data['national_id'] ?? null,
                ':date_of_birth' => !empty($data['date_of_birth']) ? $data['date_of_birth'] : null,
                ':gender' => $data['gender'] ?? null,
                ':phone' => $data['phone'] ?? null,
                ':mobile' => $data['mobile'] ?? null,
                ':email' => $data['email'] ?? null,
                ':address' => $data['address'] ?? null,
                ':job_title' => $data['job_title'] ?? null,
                ':job_title_ar' => $data['job_title_ar'] ?? null,
                ':department_id' => !empty($data['department_id']) ? $data['department_id'] : null,
                ':employee_type' => $data['employee_type'],
                ':hire_date' => !empty($data['hire_date']) ? $data['hire_date'] : null,
                ':payment_type' => $data['payment_type'] ?? 'FIXED',
                ':base_salary' => $data['base_salary'] ?? 0,
                ':commission_rate' => $data['commission_rate'] ?? 0,
                ':target_specialties' => $data['target_specialties'] ?? 0,
                ':salary' => $salary,
                ':employment_status' => $data['employment_status'] ?? 'ACTIVE',
                ':hourly_rate' => $data['hourly_rate'] ?? 0,
                ':commission_type' => $data['commission_type'] ?? 'COLLECTED',
                ':created_by' => $_SESSION['user_id'],
                ':updated_by' => $_SESSION['user_id'],
                ':is_active' => isset($data['is_active']) ? 1 : 1
            ]);
            
            if ($result) {
                $_SESSION['message'] = ['type' => 'success', 'text' => 'تم إضافة الموظف بنجاح'];
                header('Location: correct_salaries.php');
                exit;
            } else {
                throw new Exception('فشل إضافة الموظف');
            }
        }
        
        // ==================== تعديل بيانات الموظف ====================
        elseif ($action == 'update_salary') {
            $data = $_POST;
            
            if (empty($employee_id)) {
                throw new Exception('معرف الموظف غير صالح');
            }
            
            // تحديث بيانات الموظف الأساسية (شخصية + وظيفية)
            $stmt = $pdo->prepare("
                UPDATE employees SET
                    first_name = :first_name,
                    father_name = :father_name,
                    last_name = :last_name,
                    national_id = :national_id,
                    date_of_birth = :date_of_birth,
                    gender = :gender,
                    phone = :phone,
                    mobile = :mobile,
                    email = :email,
                    address = :address,
                    job_title = :job_title,
                    job_title_ar = :job_title_ar,
                    department_id = :department_id,
                    employee_type = :employee_type,
                    hire_date = :hire_date,
                    employment_status = :employment_status,
                    updated_at = NOW(),
                    updated_by = :updated_by
                WHERE id = :id
            ");
            
            $stmt->execute([
                ':first_name' => $data['first_name'],
                ':father_name' => $data['father_name'] ?? null,
                ':last_name' => $data['last_name'],
                ':national_id' => $data['national_id'] ?? null,
                ':date_of_birth' => !empty($data['date_of_birth']) ? $data['date_of_birth'] : null,
                ':gender' => $data['gender'] ?? null,
                ':phone' => $data['phone'] ?? null,
                ':mobile' => $data['mobile'] ?? null,
                ':email' => $data['email'] ?? null,
                ':address' => $data['address'] ?? null,
                ':job_title' => $data['job_title'] ?? null,
                ':job_title_ar' => $data['job_title_ar'] ?? null,
                ':department_id' => !empty($data['department_id']) ? $data['department_id'] : null,
                ':employee_type' => $data['employee_type'],
                ':hire_date' => !empty($data['hire_date']) ? $data['hire_date'] : null,
                ':employment_status' => $data['employment_status'] ?? 'ACTIVE',
                ':updated_by' => $_SESSION['user_id'],
                ':id' => $employee_id
            ]);
            
            // حفظ بيانات الأقسام والرواتب في employee_departments
            if (!empty($data['dept']) && is_array($data['dept'])) {
                $totalSalary = 0;
                $firstDept = null;
                
                $pdo->prepare("UPDATE employee_departments SET is_active = 0 WHERE employee_id = ?")->execute([$employee_id]);
                
                foreach ($data['dept'] as $dept) {
                    $deptId = (int)($dept['department_id'] ?? 0);
                    if ($deptId <= 0) continue;
                    
                    $paymentType = $dept['payment_type'] ?? 'FIXED';
                    $baseSalary = (float)($dept['base_salary'] ?? 0);
                    $hourlyRate = (float)($dept['hourly_rate'] ?? 0);
                    $commissionRate = (float)($dept['commission_rate'] ?? 0);
                    $commissionType = $dept['commission_type'] ?? 'COLLECTED';
                    $target = (float)($dept['target_specialties'] ?? 0);
                    
                    $deptSalary = match($paymentType) {
                        'FIXED' => $baseSalary,
                        'FIXED_PERCENTAGE' => $baseSalary + (($commissionRate * $target) / 100),
                        'HOURLY' => $hourlyRate * 160,
                        'PERCENTAGE' => ($commissionRate * $target) / 100,
                        'HOURLY_PLUS_COMMISSION' => ($hourlyRate * 160) + (($commissionRate * $target) / 100),
                        default => 0
                    };
                    $totalSalary += $deptSalary;
                    
                    if ($firstDept === null) $firstDept = $dept;
                    
                    $pdo->prepare("
                        INSERT INTO employee_departments (employee_id, department_id, payment_type, base_salary, hourly_rate, commission_rate, commission_type, target_specialties, salary, is_active)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
                        ON DUPLICATE KEY UPDATE
                            payment_type = VALUES(payment_type), base_salary = VALUES(base_salary), hourly_rate = VALUES(hourly_rate),
                            commission_rate = VALUES(commission_rate), commission_type = VALUES(commission_type),
                            target_specialties = VALUES(target_specialties), salary = VALUES(salary), is_active = 1, updated_at = NOW()
                    ")->execute([$employee_id, $deptId, $paymentType, $baseSalary, $hourlyRate, $commissionRate, $commissionType, $target, $deptSalary]);
                }
                
                // تحديث حقل employees للتوافق مع الأنظمة القديمة
                if ($firstDept !== null) {
                    $sysId = match($firstDept['payment_type'] ?? 'FIXED') {
                        'FIXED' => 1, 'HOURLY' => 2, 'PERCENTAGE' => 3,
                        'FIXED_PERCENTAGE' => 4, 'HOURLY_PLUS_COMMISSION' => 12,
                        default => 1
                    };
                    $pdo->prepare("
                        UPDATE employees SET
                            payment_type = ?, base_salary = ?, hourly_rate = ?, commission_rate = ?,
                            commission_type = ?, target_specialties = ?, salary = ?, salary_system_id = ?,
                            updated_at = NOW(), updated_by = ?
                        WHERE id = ?
                    ")->execute([
                        $firstDept['payment_type'] ?? 'FIXED', $firstDept['base_salary'] ?? 0,
                        $firstDept['hourly_rate'] ?? 0, $firstDept['commission_rate'] ?? 0,
                        $firstDept['commission_type'] ?? 'COLLECTED', $firstDept['target_specialties'] ?? 0,
                        $totalSalary, $sysId, $_SESSION['user_id'], $employee_id
                    ]);
                }
            }
            
            $_SESSION['message'] = ['type' => 'success', 'text' => 'تم تحديث بيانات الموظف بنجاح'];
            header('Location: correct_salaries.php');
            exit;
        }
        
        // ==================== تبديل حالة التفعيل ====================
        elseif ($action == 'toggle_status') {
            if (empty($employee_id)) {
                throw new Exception('معرف الموظف غير صالح');
            }
            
            $stmt = $pdo->prepare("
                UPDATE employees 
                SET is_active = NOT is_active, 
                    updated_at = NOW(), 
                    updated_by = :updated_by 
                WHERE id = :id
            ");
            $result = $stmt->execute([
                ':updated_by' => $_SESSION['user_id'],
                ':id' => $employee_id
            ]);
            
            if ($result) {
                $_SESSION['message'] = ['type' => 'success', 'text' => 'تم تغيير حالة الموظف بنجاح'];
                header('Location: correct_salaries.php');
                exit;
            } else {
                throw new Exception('فشل تغيير حالة الموظف');
            }
        }
        
        // ==================== تبديل حالة التوظيف ====================
        elseif ($action == 'toggle_employment') {
            if (empty($employee_id)) {
                throw new Exception('معرف الموظف غير صالح');
            }
            
            $current = $pdo->prepare("SELECT employment_status FROM employees WHERE id = ?");
            $current->execute([$employee_id]);
            $current_status = $current->fetchColumn();
            
            $new_status = $current_status == 'ACTIVE' ? 'INACTIVE' : 'ACTIVE';
            
            $stmt = $pdo->prepare("
                UPDATE employees 
                SET employment_status = :status,
                    updated_at = NOW(), 
                    updated_by = :updated_by 
                WHERE id = :id
            ");
            $result = $stmt->execute([
                ':status' => $new_status,
                ':updated_by' => $_SESSION['user_id'],
                ':id' => $employee_id
            ]);
            
            if ($result) {
                $_SESSION['message'] = ['type' => 'success', 'text' => 'تم تغيير حالة التوظيف بنجاح'];
                header('Location: correct_salaries.php');
                exit;
            } else {
                throw new Exception('فشل تغيير حالة التوظيف');
            }
        }
        
        // ==================== حذف موظف ====================
        elseif ($action == 'delete') {
            if (empty($employee_id)) {
                throw new Exception('معرف الموظف غير صالح');
            }
            
            // التحقق من وجود رواتب مرتبطة
            $check_stmt = $pdo->prepare("SELECT id FROM salary_payments WHERE employee_id = ? AND deleted_at IS NULL LIMIT 1");
            $check_stmt->execute([$employee_id]);
            if ($check_stmt->fetch()) {
                throw new Exception('لا يمكن حذف الموظف لأنه لديه رواتب مسجلة');
            }
            
            $stmt = $pdo->prepare("
                UPDATE employees 
                SET deleted_at = NOW(), 
                    deleted_by = :deleted_by 
                WHERE id = :id
            ");
            $result = $stmt->execute([
                ':deleted_by' => $_SESSION['user_id'],
                ':id' => $employee_id
            ]);
            
            if ($result) {
                $_SESSION['message'] = ['type' => 'success', 'text' => 'تم حذف الموظف بنجاح'];
                header('Location: correct_salaries.php');
                exit;
            } else {
                throw new Exception('فشل حذف الموظف');
            }
        }
        
        // ==================== تصحيح جميع الرواتب ====================
        elseif ($action == 'correct_all') {
            $stmt = $pdo->prepare("
                UPDATE employees SET
                    salary = CASE 
                        WHEN payment_type = 'FIXED' THEN base_salary
                        WHEN payment_type = 'FIXED_PERCENTAGE' THEN base_salary
                        ELSE NULL
                    END,
                    updated_at = NOW(),
                    updated_by = :updated_by
                WHERE is_active = 1 AND deleted_at IS NULL
            ");
            $result = $stmt->execute([':updated_by' => $_SESSION['user_id']]);
            
            if ($result) {
                $_SESSION['message'] = ['type' => 'success', 'text' => 'تم تصحيح رواتب جميع الموظفين بنجاح'];
                header('Location: correct_salaries.php');
                exit;
            } else {
                throw new Exception('فشل تصحيح الرواتب');
            }
        }
        
    } catch (Exception $e) {
        $_SESSION['message'] = ['type' => 'error', 'text' => 'حدث خطأ: '];
        if ($action == 'update_salary' && $employee_id > 0) {
            header("Location: correct_salaries.php?action=edit&id={$employee_id}");
        } elseif ($action == 'add') {
            header("Location: correct_salaries.php?action=add");
        } else {
            header('Location: correct_salaries.php');
        }
        exit;
    }
}

// ==================== عرض الصفحة ====================
include '../../includes/header.php';

// جلب بيانات الموظف للتعديل أو العرض
$employee = null;
if (($action == 'edit' || $action == 'view') && $employee_id > 0) {
    $stmt = $pdo->prepare("
        SELECT e.*, 
               d.department_name,
               u.username as created_by_name,
               u2.username as updated_by_name
        FROM employees e
        LEFT JOIN departments d ON e.department_id = d.id
        LEFT JOIN users u ON e.created_by = u.id
        LEFT JOIN users u2 ON e.updated_by = u2.id
        WHERE e.id = ? AND e.deleted_at IS NULL
    ");
    $stmt->execute([$employee_id]);
    $employee = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$employee && ($action == 'edit' || $action == 'view')) {
        $_SESSION['message'] = ['type' => 'error', 'text' => 'الموظف غير موجود'];
        header('Location: correct_salaries.php');
        exit;
    }
}

// جلب قائمة الأقسام
$departments = [];
try {
    $dept_stmt = $pdo->query("SELECT id, department_name FROM departments WHERE is_active = 1 ORDER BY department_name");
    $departments = $dept_stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("خطأ في جلب الأقسام: " . $e->getMessage());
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

// هجرة البيانات الحالية (مرة واحدة)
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

// جلب أقسام الموظف وأنظمة الدفع للتعديل
$employeeDepartments = [];
if ($action == 'edit' && $employee_id > 0) {
    try {
        $stmt = $pdo->prepare("
            SELECT ed.*, d.department_name
            FROM employee_departments ed
            LEFT JOIN departments d ON ed.department_id = d.id
            WHERE ed.employee_id = ? AND ed.is_active = 1
            ORDER BY ed.id
        ");
        $stmt->execute([$employee_id]);
        $employeeDepartments = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error fetching employee departments: " . $e->getMessage());
    }
    
    if (empty($employeeDepartments)) {
        $defaultDeptId = !empty($departments) ? $departments[0]['id'] : 0;
        $employeeDepartments[] = [
            'id' => 0, 'employee_id' => $employee_id, 'department_id' => $defaultDeptId,
            'department_name' => '', 'payment_type' => $employee['payment_type'] ?? 'FIXED',
            'base_salary' => $employee['base_salary'] ?? 0, 'hourly_rate' => $employee['hourly_rate'] ?? 0,
            'commission_rate' => $employee['commission_rate'] ?? 0, 'commission_type' => $employee['commission_type'] ?? 'COLLECTED',
            'target_specialties' => $employee['target_specialties'] ?? 0, 'salary' => $employee['salary'] ?? 0,
        ];
    }
}

// جلب قائمة الموظفين للعرض
$employees = [];
$stats = [
    'total' => 0,
    'fixed' => 0,
    'hourly' => 0,
    'hourly_commission' => 0,
    'percentage' => 0,
    'fixed_percentage' => 0,
    'total_salary' => 0,
    'active' => 0,
    'inactive' => 0,
    'doctors' => 0,
    'nurses' => 0,
    'admins' => 0
];

try {
    $stmt = $pdo->query("
        SELECT 
            e.*, 
            d.department_name
        FROM employees e
        LEFT JOIN departments d ON e.department_id = d.id
        WHERE e.deleted_at IS NULL
        ORDER BY e.first_name ASC
    ");
    $employees = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    foreach ($employees as $emp) {
        $stats['total']++;
        
        switch ($emp['payment_type']) {
            case 'FIXED':
                $stats['fixed']++;
                break;
            case 'HOURLY':
                $stats['hourly']++;
                break;
            case 'HOURLY_PLUS_COMMISSION':
                $stats['hourly_commission']++;
                break;
            case 'PERCENTAGE':
                $stats['percentage']++;
                break;
            case 'FIXED_PERCENTAGE':
                $stats['fixed_percentage']++;
                break;
        }
        
        if ($emp['is_active']) {
            $stats['active']++;
        } else {
            $stats['inactive']++;
        }
        
        switch ($emp['employee_type']) {
            case 'DOCTOR':
                $stats['doctors']++;
                break;
            case 'NURSE':
                $stats['nurses']++;
                break;
            case 'ADMIN':
                $stats['admins']++;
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

// دالة لعرض تفاصيل العمولة الفعلية
function renderCommissionDetails($pdo, $employee, $year, $month) {
    if ($employee['commission_rate'] <= 0) {
        return '<div class="alert alert-secondary mt-2">لا توجد عمولة لهذا الموظف (نسبة العمولة 0%)</div>';
    }
    
    $commission_data = getEmployeeActualCommission(
        $pdo, 
        $employee['id'], 
        $employee['employee_type'], 
        $year, 
        $month, 
        $employee['commission_type'] ?? 'COLLECTED', 
        $employee['commission_rate']
    );
    
    if ($commission_data['amount'] == 0) {
        return '<div class="alert alert-warning mt-2">
                    <i class="fas fa-info-circle me-2"></i>
                    لا توجد بيانات عمولة لهذا الشهر. 
                    ' . ($employee['employee_type'] == 'DOCTOR' ? 
                        'لم يتم تسجيل أي فواتير أو إيصالات للطبيب في هذا الشهر.' : 
                        'لم يتم تسجيل أي إجراءات للموظف في هذا الشهر.') . '
                </div>';
    }
    
    $details = $commission_data['details'];
    $html = '<div class="alert alert-info mt-2">';
    $html .= '<i class="fas fa-chart-line me-2"></i>';
    $html .= '<strong>العمولة الفعلية للشهر الحالي: ' . formatCurrencySalary($commission_data['amount']) . '</strong><br>';
    
    if ($employee['employee_type'] == 'DOCTOR') {
        if (isset($details['total_revenue']) && $details['total_revenue'] > 0) {
            $html .= '<small class="text-muted">';
            $html .= 'إجمالي الإيرادات: ' . formatCurrencySalary($details['total_revenue']) . ' | ';
            $html .= 'عدد الفواتير: ' . $details['invoices_count'] . '<br>';
            $html .= '</small>';
        }
        if (isset($details['total_collected']) && $details['total_collected'] > 0) {
            $html .= '<small class="text-muted">';
            $html .= 'المبلغ المحصل: ' . formatCurrencySalary($details['total_collected']) . ' | ';
            $html .= 'عدد الإيصالات: ' . $details['receipts_count'] . '<br>';
            $html .= '</small>';
        }
        $html .= '<small class="text-muted">';
        $html .= 'نسبة العمولة: ' . $employee['commission_rate'] . '%';
        $html .= ' | نوع العمولة: ' . (($employee['commission_type'] ?? 'COLLECTED') == 'REVENUE' ? 'نسبة من الإيرادات' : 'نسبة من المبلغ المحصل');
        $html .= '</small>';
    } else {
        $html .= '<small class="text-muted">';
        $html .= 'عدد الإجراءات: ' . ($details['procedures_count'] ?? 0) . ' | ';
        if (isset($details['total_procedures_value']) && $details['total_procedures_value'] > 0) {
            $html .= 'قيمة الإجراءات: ' . formatCurrencySalary($details['total_procedures_value']) . '<br>';
        }
        $html .= 'نسبة/قيمة العمولة: ' . $employee['commission_rate'];
        $html .= (($employee['commission_type'] ?? 'COLLECTED') == 'PROCEDURE' ? ' لكل إجراء' : '%');
        $html .= '</small>';
    }
    
    $html .= '</div>';
    return $html;
}
?>

<div class="container-fluid" dir="rtl">
    <div class="dashboard-content mt-4">
        <div class="container-fluid">
            
            
            <!-- إحصائيات سريعة -->
            <div class="row mb-4">
                <div class="col-xl-2 col-md-4 mb-3">
                    <div class="card stat-card border-start border-primary border-4">
                        <div class="card-body">
                            <div class="small text-primary">إجمالي الموظفين</div>
                            <div class="h4 mb-0 fw-bold"><?php echo $stats['total']; ?></div>
                        </div>
                    </div>
                </div>
                <div class="col-xl-2 col-md-4 mb-3">
                    <div class="card stat-card border-start border-success border-4">
                        <div class="card-body">
                            <div class="small text-success">نشطاء</div>
                            <div class="h4 mb-0 fw-bold"><?php echo $stats['active']; ?></div>
                        </div>
                    </div>
                </div>
                <div class="col-xl-2 col-md-4 mb-3">
                    <div class="card stat-card border-start border-danger border-4">
                        <div class="card-body">
                            <div class="small text-danger">غير نشطاء</div>
                            <div class="h4 mb-0 fw-bold"><?php echo $stats['inactive']; ?></div>
                        </div>
                    </div>
                </div>
                <div class="col-xl-2 col-md-4 mb-3">
                    <div class="card stat-card border-start border-info border-4">
                        <div class="card-body">
                            <div class="small text-info">أطباء</div>
                            <div class="h4 mb-0 fw-bold"><?php echo $stats['doctors']; ?></div>
                        </div>
                    </div>
                </div>
                <div class="col-xl-2 col-md-4 mb-3">
                    <div class="card stat-card border-start border-secondary border-4">
                        <div class="card-body">
                            <div class="small text-secondary">ممرضين</div>
                            <div class="h4 mb-0 fw-bold"><?php echo $stats['nurses']; ?></div>
                        </div>
                    </div>
                </div>
                <div class="col-xl-2 col-md-4 mb-3">
                    <div class="card stat-card border-start border-warning border-4">
                        <div class="card-body">
                            <div class="small text-warning">إجمالي الرواتب</div>
                            <div class="h4 mb-0 fw-bold"><?php echo formatCurrencySalary($stats['total_salary']); ?></div>
                        </div>
                    </div>
                </div>
            </div>
            
            <!-- إحصائيات أنظمة الدفع -->
            <div class="row mb-4">
                <div class="col-md-12">
                    <div class="card">
                        <div class="card-body">
                            <h6 class="mb-3"><i class="fas fa-chart-pie me-2"></i>توزيع أنظمة الدفع</h6>
                            <div class="row text-center">
                                <div class="col">
                                    <span class="badge bg-primary">راتب ثابت</span>
                                    <div class="h5 mt-1"><?php echo $stats['fixed']; ?></div>
                                </div>
                                <div class="col">
                                    <span class="badge bg-info">بالساعة</span>
                                    <div class="h5 mt-1"><?php echo $stats['hourly']; ?></div>
                                </div>
                                <div class="col">
                                    <span class="badge bg-success">ساعات + عمولة</span>
                                    <div class="h5 mt-1"><?php echo $stats['hourly_commission']; ?></div>
                                </div>
                                <div class="col">
                                    <span class="badge bg-warning">عمولة فقط</span>
                                    <div class="h5 mt-1"><?php echo $stats['percentage']; ?></div>
                                </div>
                                <div class="col">
                                    <span class="badge bg-secondary">ثابت + عمولة</span>
                                    <div class="h5 mt-1"><?php echo $stats['fixed_percentage']; ?></div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            
            <?php if ($action == 'add'): ?>
            <!-- ==================== نموذج إضافة موظف جديد ==================== -->
            <div class="card mb-4">
                <div class="card-header bg-success text-white">
                    <h5 class="mb-0"><i class="fas fa-user-plus me-2"></i>إضافة موظف جديد</h5>
                </div>
                <div class="card-body">
                    <form method="POST" action="?action=add">
                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <label class="form-label">الاسم الأول <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="first_name" required>
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">اسم الأب</label>
                                <input type="text" class="form-control" name="father_name">
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">اسم العائلة <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="last_name" required>
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <label class="form-label">رقم الهوية</label>
                                <input type="text" class="form-control" name="national_id">
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">تاريخ الميلاد</label>
                                <input type="date" class="form-control" name="date_of_birth">
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">الجنس</label>
                                <select class="form-select" name="gender">
                                    <option value="">اختر</option>
                                    <option value="MALE">ذكر</option>
                                    <option value="FEMALE">أنثى</option>
                                </select>
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <label class="form-label">رقم الهاتف</label>
                                <input type="text" class="form-control" name="phone">
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">رقم المحمول</label>
                                <input type="text" class="form-control" name="mobile">
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">البريد الإلكتروني</label>
                                <input type="email" class="form-control" name="email">
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-12 mb-3">
                                <label class="form-label">العنوان</label>
                                <textarea class="form-control" name="address" rows="2"></textarea>
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <label class="form-label">نوع الموظف <span class="text-danger">*</span></label>
                                <select class="form-select" name="employee_type" required id="employee_type_add" onchange="toggleSalaryFieldsAdd()">
                                    <option value="">اختر</option>
                                    <option value="DOCTOR">طبيب</option>
                                    <option value="NURSE">ممرض</option>
                                    <option value="ADMIN">إداري</option>
                                    <option value="ACCOUNTANT">محاسب</option>
                                    <option value="RECEPTIONIST">استقبال</option>
                                    <option value="LAB_TECH">فني مخبر</option>
                                </select>
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">القسم</label>
                                <select class="form-select" name="department_id">
                                    <option value="">اختر</option>
                                    <?php foreach ($departments as $dept): ?>
                                    <option value="<?php echo $dept['id']; ?>"><?php echo safeHtml($dept['department_name']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">تاريخ التعيين</label>
                                <input type="date" class="form-control" name="hire_date">
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <label class="form-label">المسمى الوظيفي (عربي)</label>
                                <input type="text" class="form-control" name="job_title_ar">
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">المسمى الوظيفي (English)</label>
                                <input type="text" class="form-control" name="job_title">
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">الحالة الوظيفية</label>
                                <select class="form-select" name="employment_status">
                                    <option value="ACTIVE">نشط</option>
                                    <option value="INACTIVE">غير نشط</option>
                                    <option value="SUSPENDED">موقوف</option>
                                </select>
                            </div>
                        </div>
                        
                        <hr>
                        <h6 class="mb-3"><i class="fas fa-money-bill-wave me-2"></i>معلومات الراتب</h6>
                        
                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <label class="form-label">نظام الدفع <span class="text-danger">*</span></label>
                                <select class="form-select" name="payment_type" id="payment_type_add" required onchange="toggleSalaryFieldsAdd()">
                                    <option value="FIXED">راتب ثابت</option>
                                    <option value="HOURLY">بالساعة</option>
                                    <option value="HOURLY_PLUS_COMMISSION">ساعات + عمولة</option>
                                    <option value="PERCENTAGE">نسبة عمولة فقط</option>
                                    <option value="FIXED_PERCENTAGE">راتب ثابت + عمولة</option>
                                </select>
                                <small class="text-muted">اختر نظام الدفع المناسب للموظف</small>
                            </div>
                            
                            <div class="col-md-4 mb-3 fixed-field-add">
                                <label class="form-label">الراتب الأساسي</label>
                                <input type="number" step="0.01" class="form-control" name="base_salary" id="base_salary_add" value="0">
                            </div>
                            
                            <div class="col-md-4 mb-3 hourly-field-add" style="display:none;">
                                <label class="form-label">الأجر بالساعة <span class="text-danger">*</span></label>
                                <input type="number" step="0.01" class="form-control" name="hourly_rate" id="hourly_rate_add" value="0">
                                <small class="text-muted">يتم ضرب عدد ساعات العمل بهذا السعر</small>
                            </div>
                            
                            <div class="col-md-4 mb-3 commission-field-add" style="display:none;">
                                <label class="form-label">نسبة العمولة (%)</label>
                                <input type="number" step="0.01" class="form-control" name="commission_rate" id="commission_rate_add" value="0">
                            </div>
                            
                            <div class="col-md-4 mb-3 commission-field-add" style="display:none;">
                                <label class="form-label">نوع العمولة</label>
                                <select class="form-select" name="commission_type">
                                    <option value="COLLECTED">نسبة من المبلغ المحصل (من الإيصالات)</option>
                                    <option value="REVENUE">نسبة من إجمالي الإيرادات (من الفواتير)</option>
                                    <option value="PROCEDURE">قيمة ثابتة لكل إجراء</option>
                                </select>
                                <small class="text-muted">
                                    <i class="fas fa-info-circle"></i> 
                                    للأطباء: يفضل "نسبة من المبلغ المحصل" أو "نسبة من الإيرادات"<br>
                                    للممرضين/الفنيين: يمكن استخدام "قيمة ثابتة لكل إجراء" أو "نسبة"
                                </small>
                            </div>
                            
                            <div class="col-md-4 mb-3 commission-field-add" style="display:none;">
                                <label class="form-label">الأهداف الخاصة (قيمة الهدف)</label>
                                <input type="number" step="0.01" class="form-control" name="target_specialties" value="0">
                                <small class="text-muted">لحساب العمولة كنسبة من الهدف (اختياري)</small>
                            </div>
                        </div>
                        
                        <div class="alert alert-info mt-3" id="salary_preview_add">
                            <strong>الراتب الإجمالي المتوقع:</strong> 
                            <span id="preview_amount_add">0.00 USD</span>
                        </div>
                        
                        <hr>
                        <div class="d-flex justify-content-end gap-2">
                            <a href="correct_salaries.php" class="btn btn-secondary">إلغاء</a>
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-save ms-2"></i>حفظ الموظف
                            </button>
                        </div>
                    </form>
                </div>
            </div>
            
            <?php elseif ($action == 'edit' && $employee): ?>
            <!-- ==================== نموذج تعديل بيانات الموظف ==================== -->
            <div class="card mb-4">
                <div class="card-header bg-warning text-white">
                    <h5 class="mb-0"><i class="fas fa-user-edit me-2"></i>تعديل بيانات الموظف</h5>
                </div>
                <div class="card-body">
                    <div class="row mb-4">
                        <div class="col-md-6">
                            <p><strong>الرقم الوظيفي:</strong> <?php echo safeHtml($employee['employee_number']); ?></p>
                        </div>
                    </div>
                    
                    <form method="POST" action="?action=update_salary&id=<?php echo $employee['id']; ?>">
                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <label class="form-label">الاسم الأول <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="first_name" value="<?php echo safeHtml($employee['first_name']); ?>" required>
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">اسم الأب</label>
                                <input type="text" class="form-control" name="father_name" value="<?php echo safeHtml($employee['father_name']); ?>">
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">اسم العائلة <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="last_name" value="<?php echo safeHtml($employee['last_name']); ?>" required>
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <label class="form-label">رقم الهوية</label>
                                <input type="text" class="form-control" name="national_id" value="<?php echo safeHtml($employee['national_id']); ?>">
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">تاريخ الميلاد</label>
                                <input type="date" class="form-control" name="date_of_birth" value="<?php echo $employee['date_of_birth']; ?>">
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">الجنس</label>
                                <select class="form-select" name="gender">
                                    <option value="">اختر</option>
                                    <option value="MALE" <?php echo $employee['gender'] == 'MALE' ? 'selected' : ''; ?>>ذكر</option>
                                    <option value="FEMALE" <?php echo $employee['gender'] == 'FEMALE' ? 'selected' : ''; ?>>أنثى</option>
                                </select>
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <label class="form-label">رقم الهاتف</label>
                                <input type="text" class="form-control" name="phone" value="<?php echo safeHtml($employee['phone']); ?>">
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">رقم المحمول</label>
                                <input type="text" class="form-control" name="mobile" value="<?php echo safeHtml($employee['mobile']); ?>">
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">البريد الإلكتروني</label>
                                <input type="email" class="form-control" name="email" value="<?php echo safeHtml($employee['email']); ?>">
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-12 mb-3">
                                <label class="form-label">العنوان</label>
                                <textarea class="form-control" name="address" rows="2"><?php echo safeHtml($employee['address']); ?></textarea>
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <label class="form-label">نوع الموظف <span class="text-danger">*</span></label>
                                <select class="form-select" name="employee_type" required id="employee_type_edit" onchange="toggleSalaryFieldsEdit()">
                                    <option value="DOCTOR" <?php echo $employee['employee_type'] == 'DOCTOR' ? 'selected' : ''; ?>>طبيب</option>
                                    <option value="NURSE" <?php echo $employee['employee_type'] == 'NURSE' ? 'selected' : ''; ?>>ممرض</option>
                                    <option value="ADMIN" <?php echo $employee['employee_type'] == 'ADMIN' ? 'selected' : ''; ?>>إداري</option>
                                    <option value="ACCOUNTANT" <?php echo $employee['employee_type'] == 'ACCOUNTANT' ? 'selected' : ''; ?>>محاسب</option>
                                    <option value="RECEPTIONIST" <?php echo $employee['employee_type'] == 'RECEPTIONIST' ? 'selected' : ''; ?>>استقبال</option>
                                    <option value="LAB_TECH" <?php echo $employee['employee_type'] == 'LAB_TECH' ? 'selected' : ''; ?>>فني مخبر</option>
                                </select>
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">القسم</label>
                                <select class="form-select" name="department_id">
                                    <option value="">اختر</option>
                                    <?php foreach ($departments as $dept): ?>
                                    <option value="<?php echo $dept['id']; ?>" <?php echo $employee['department_id'] == $dept['id'] ? 'selected' : ''; ?>>
                                        <?php echo safeHtml($dept['department_name']); ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">تاريخ التعيين</label>
                                <input type="date" class="form-control" name="hire_date" value="<?php echo $employee['hire_date']; ?>">
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <label class="form-label">المسمى الوظيفي (عربي)</label>
                                <input type="text" class="form-control" name="job_title_ar" value="<?php echo safeHtml($employee['job_title_ar']); ?>">
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">المسمى الوظيفي (English)</label>
                                <input type="text" class="form-control" name="job_title" value="<?php echo safeHtml($employee['job_title']); ?>">
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">الحالة الوظيفية</label>
                                <select class="form-select" name="employment_status">
                                    <option value="ACTIVE" <?php echo $employee['employment_status'] == 'ACTIVE' ? 'selected' : ''; ?>>نشط</option>
                                    <option value="INACTIVE" <?php echo $employee['employment_status'] == 'INACTIVE' ? 'selected' : ''; ?>>غير نشط</option>
                                    <option value="SUSPENDED" <?php echo $employee['employment_status'] == 'SUSPENDED' ? 'selected' : ''; ?>>موقوف</option>
                                </select>
                            </div>
                        </div>
                        
                        <hr>
                        <h6 class="mb-3"><i class="fas fa-money-bill-wave me-2"></i>معلومات الراتب (الأقسام)</h6>
                        
                        <div id="deptCardsContainer">
                            <?php foreach ($employeeDepartments as $di => $ed): ?>
                            <div class="card mb-3 dept-card" style="border:1px solid var(--border);border-radius:8px;" data-index="<?php echo $di; ?>">
                                <div class="card-header d-flex justify-content-between align-items-center py-2">
                                    <h6 class="mb-0" style="font-size:0.9rem;"><i class="fas fa-building ms-2"></i><span class="dept-header"><?php echo htmlspecialchars($ed['department_name'] ?: 'قسم جديد'); ?></span></h6>
                                    <button type="button" class="btn btn-sm btn-outline-danger remove-dept" onclick="removeDept(this)" <?php echo $di === 0 ? 'disabled' : ''; ?>>
                                        <i class="fas fa-times"></i>
                                    </button>
                                </div>
                                <div class="card-body py-2">
                                    <div class="row">
                                        <div class="col-md-6 mb-2">
                                            <label class="form-label small">القسم <span class="text-danger">*</span></label>
                                            <select class="form-select form-select-sm dept-select" name="dept[<?php echo $di; ?>][department_id]" required onchange="updateDeptHeader(this)">
                                                <option value="">-- اختر القسم --</option>
                                                <?php foreach ($departments as $dept): ?>
                                                <option value="<?php echo $dept['id']; ?>" <?php echo $dept['id'] == $ed['department_id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($dept['department_name']); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-md-6 mb-2">
                                            <label class="form-label small">نظام الدفع <span class="text-danger">*</span></label>
                                            <select class="form-select form-select-sm payment-select" name="dept[<?php echo $di; ?>][payment_type]" required onchange="toggleDeptFields(this); calculateAll()">
                                                <option value="FIXED" <?php echo $ed['payment_type'] == 'FIXED' ? 'selected' : ''; ?>>راتب ثابت</option>
                                                <option value="HOURLY" <?php echo $ed['payment_type'] == 'HOURLY' ? 'selected' : ''; ?>>بالساعة</option>
                                                <option value="PERCENTAGE" <?php echo $ed['payment_type'] == 'PERCENTAGE' ? 'selected' : ''; ?>>نسبة عمولة فقط</option>
                                                <option value="HOURLY_PLUS_COMMISSION" <?php echo $ed['payment_type'] == 'HOURLY_PLUS_COMMISSION' ? 'selected' : ''; ?>>ساعات + عمولة</option>
                                                <option value="FIXED_PERCENTAGE" <?php echo $ed['payment_type'] == 'FIXED_PERCENTAGE' ? 'selected' : ''; ?>>راتب ثابت + عمولة</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="row dept-fields">
                                        <div class="col-md-6 mb-2 field-base-salary" style="display:<?php echo in_array($ed['payment_type'], ['FIXED', 'FIXED_PERCENTAGE']) ? 'block' : 'none'; ?>">
                                            <label class="form-label small">الراتب الأساسي</label>
                                            <input type="number" step="0.01" class="form-control form-control-sm dept-base-salary" name="dept[<?php echo $di; ?>][base_salary]" value="<?php echo $ed['base_salary']; ?>" oninput="calculateAll()">
                                        </div>
                                        <div class="col-md-6 mb-2 field-hourly-rate" style="display:<?php echo in_array($ed['payment_type'], ['HOURLY', 'HOURLY_PLUS_COMMISSION']) ? 'block' : 'none'; ?>">
                                            <label class="form-label small">الأجر بالساعة</label>
                                            <input type="number" step="0.01" class="form-control form-control-sm dept-hourly-rate" name="dept[<?php echo $di; ?>][hourly_rate]" value="<?php echo $ed['hourly_rate']; ?>" oninput="calculateAll()">
                                        </div>
                                        <div class="col-md-6 mb-2 field-commission-rate" style="display:<?php echo in_array($ed['payment_type'], ['PERCENTAGE', 'HOURLY_PLUS_COMMISSION', 'FIXED_PERCENTAGE']) ? 'block' : 'none'; ?>">
                                            <label class="form-label small">نسبة العمولة (%)</label>
                                            <input type="number" step="0.01" class="form-control form-control-sm dept-commission-rate" name="dept[<?php echo $di; ?>][commission_rate]" value="<?php echo $ed['commission_rate']; ?>" oninput="calculateAll()">
                                        </div>
                                        <div class="col-md-6 mb-2 field-commission-type" style="display:<?php echo in_array($ed['payment_type'], ['PERCENTAGE', 'HOURLY_PLUS_COMMISSION', 'FIXED_PERCENTAGE']) ? 'block' : 'none'; ?>">
                                            <label class="form-label small">نوع العمولة</label>
                                            <select class="form-select form-select-sm dept-commission-type" name="dept[<?php echo $di; ?>][commission_type]">
                                                <option value="COLLECTED" <?php echo ($ed['commission_type'] ?? 'COLLECTED') == 'COLLECTED' ? 'selected' : ''; ?>>نسبة من المحصل</option>
                                                <option value="REVENUE" <?php echo ($ed['commission_type'] ?? '') == 'REVENUE' ? 'selected' : ''; ?>>نسبة من الإيرادات</option>
                                                <option value="PROCEDURE" <?php echo ($ed['commission_type'] ?? '') == 'PROCEDURE' ? 'selected' : ''; ?>>قيمة لكل إجراء</option>
                                            </select>
                                        </div>
                                        <div class="col-md-6 mb-2 field-target" style="display:<?php echo in_array($ed['payment_type'], ['PERCENTAGE', 'HOURLY_PLUS_COMMISSION', 'FIXED_PERCENTAGE']) ? 'block' : 'none'; ?>">
                                            <label class="form-label small">الهدف (قيمة)</label>
                                            <input type="number" step="0.01" class="form-control form-control-sm dept-target" name="dept[<?php echo $di; ?>][target_specialties]" value="<?php echo $ed['target_specialties']; ?>" oninput="calculateAll()">
                                        </div>
                                    </div>
                                    <div class="small text-success mt-1">
                                        راتب القسم: <strong class="dept-salary-preview"><?php echo formatCurrencySalary($ed['salary']); ?></strong>
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        
                        <button type="button" class="btn btn-sm btn-outline-primary mb-3" onclick="addDept()">
                            <i class="fas fa-plus ms-1"></i> إضافة قسم
                        </button>
                        
                        <template id="deptTemplate">
                            <div class="card mb-3 dept-card" style="border:1px solid var(--border);border-radius:8px;" data-index="__IDX__">
                                <div class="card-header d-flex justify-content-between align-items-center py-2">
                                    <h6 class="mb-0" style="font-size:0.9rem;"><i class="fas fa-building ms-2"></i><span class="dept-header">قسم جديد</span></h6>
                                    <button type="button" class="btn btn-sm btn-outline-danger remove-dept" onclick="removeDept(this)">
                                        <i class="fas fa-times"></i>
                                    </button>
                                </div>
                                <div class="card-body py-2">
                                    <div class="row">
                                        <div class="col-md-6 mb-2">
                                            <label class="form-label small">القسم <span class="text-danger">*</span></label>
                                            <select class="form-select form-select-sm dept-select" name="dept[__IDX__][department_id]" required onchange="updateDeptHeader(this)">
                                                <option value="">-- اختر القسم --</option>
                                                <?php foreach ($departments as $dept): ?>
                                                <option value="<?php echo $dept['id']; ?>"><?php echo htmlspecialchars($dept['department_name']); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-md-6 mb-2">
                                            <label class="form-label small">نظام الدفع <span class="text-danger">*</span></label>
                                            <select class="form-select form-select-sm payment-select" name="dept[__IDX__][payment_type]" required onchange="toggleDeptFields(this); calculateAll()">
                                                <option value="FIXED">راتب ثابت</option>
                                                <option value="HOURLY">بالساعة</option>
                                                <option value="PERCENTAGE">نسبة عمولة فقط</option>
                                                <option value="HOURLY_PLUS_COMMISSION">ساعات + عمولة</option>
                                                <option value="FIXED_PERCENTAGE">راتب ثابت + عمولة</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="row dept-fields">
                                        <div class="col-md-6 mb-2 field-base-salary" style="display:none">
                                            <label class="form-label small">الراتب الأساسي</label>
                                            <input type="number" step="0.01" class="form-control form-control-sm dept-base-salary" name="dept[__IDX__][base_salary]" value="0" oninput="calculateAll()">
                                        </div>
                                        <div class="col-md-6 mb-2 field-hourly-rate" style="display:none">
                                            <label class="form-label small">الأجر بالساعة</label>
                                            <input type="number" step="0.01" class="form-control form-control-sm dept-hourly-rate" name="dept[__IDX__][hourly_rate]" value="0" oninput="calculateAll()">
                                        </div>
                                        <div class="col-md-6 mb-2 field-commission-rate" style="display:none">
                                            <label class="form-label small">نسبة العمولة (%)</label>
                                            <input type="number" step="0.01" class="form-control form-control-sm dept-commission-rate" name="dept[__IDX__][commission_rate]" value="0" oninput="calculateAll()">
                                        </div>
                                        <div class="col-md-6 mb-2 field-commission-type" style="display:none">
                                            <label class="form-label small">نوع العمولة</label>
                                            <select class="form-select form-select-sm dept-commission-type" name="dept[__IDX__][commission_type]">
                                                <option value="COLLECTED">نسبة من المحصل</option>
                                                <option value="REVENUE">نسبة من الإيرادات</option>
                                                <option value="PROCEDURE">قيمة لكل إجراء</option>
                                            </select>
                                        </div>
                                        <div class="col-md-6 mb-2 field-target" style="display:none">
                                            <label class="form-label small">الهدف (قيمة)</label>
                                            <input type="number" step="0.01" class="form-control form-control-sm dept-target" name="dept[__IDX__][target_specialties]" value="0" oninput="calculateAll()">
                                        </div>
                                    </div>
                                    <div class="small text-success mt-1">
                                        راتب القسم: <strong class="dept-salary-preview">$0.00</strong>
                                    </div>
                                </div>
                            </div>
                        </template>
                        
                        <div class="alert alert-info py-2 mt-2" id="salary_preview_edit">
                            <strong>إجمالي الراتب (جميع الأقسام):</strong>
                            <span id="preview_amount_edit" class="fw-bold"><?php echo formatCurrencySalary($employee['salary']); ?></span>
                        </div>
                        
                        <hr>
                        <div class="d-flex justify-content-end gap-2">
                            <a href="correct_salaries.php" class="btn btn-secondary">إلغاء</a>
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-save ms-2"></i>حفظ التعديلات
                            </button>
                        </div>
                    </form>
                </div>
            </div>
            
            <?php elseif ($action == 'view' && $employee): ?>
            <!-- ==================== عرض تفاصيل الموظف ==================== -->
            <?php
            // التنقل بين الموظفين
            $prevEmployee = $nextEmployee = null;
            try {
                $navStmt = $pdo->query("SELECT id, first_name, last_name, employee_number FROM employees WHERE deleted_at IS NULL ORDER BY first_name ASC");
                $allEmps = $navStmt->fetchAll(PDO::FETCH_ASSOC);
                $currentIdx = -1;
                foreach ($allEmps as $i => $e) {
                    if ($e['id'] == $employee['id']) { $currentIdx = $i; break; }
                }
                if ($currentIdx > 0) $prevEmployee = $allEmps[$currentIdx - 1];
                if ($currentIdx < count($allEmps) - 1) $nextEmployee = $allEmps[$currentIdx + 1];
            } catch (PDOException $e) {
                logException('salary_settings\correct_salaries:loadNavigation', $e);
            }
            ?>
            
            <!-- الصف 1: الصورة + معلومات الاتصال + المعلومات الشخصية -->
            <div class="row g-4 mb-4">
                <div class="col-md-4">
                    <div class="card text-center">
                        <div class="card-body">
                            <div class="mb-3" style="position:relative;">
                                <?php 
                                $photoExists = !empty($employee['profile_photo']) && file_exists(dirname(__DIR__, 2) . '/uploads/employees/' . $employee['profile_photo']);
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
                            <h4 class="mb-1"><?php echo safeHtml($employee['first_name'] . ' ' . ($employee['father_name'] ? $employee['father_name'] . ' ' : '') . $employee['last_name']); ?></h4>
                            <p class="text-muted mb-2"><?php echo getEmployeeTypeTextSalary($employee['employee_type']); ?></p>
                            <hr>
                            <strong class="text-primary"><?php echo safeHtml($employee['employee_number']); ?></strong>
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
                    <div class="card mt-4">
                        <div class="card-header">
                            <h6 class="card-title mb-0"><i class="fas fa-phone ms-2"></i>معلومات الاتصال</h6>
                        </div>
                        <div class="card-body">
                            <div class="info-item"><strong>رقم الهاتف:</strong> <span><?php echo safeHtml($employee['phone'] ?? '---'); ?></span></div>
                            <div class="info-item"><strong>رقم المحمول:</strong> <span><?php echo safeHtml($employee['mobile'] ?? '---'); ?></span></div>
                            <div class="info-item"><strong>البريد الإلكتروني:</strong> <span><?php echo safeHtml($employee['email'] ?? '---'); ?></span></div>
                            <div class="info-item"><strong>العنوان:</strong> <span><?php echo safeHtml($employee['address'] ?? '---'); ?></span></div>
                        </div>
                    </div>
                </div>
                <div class="col-md-8">
                    <div class="card h-100">
                        <div class="card-header">
                            <h6 class="card-title mb-0"><i class="fas fa-user ms-2"></i>المعلومات الشخصية</h6>
                        </div>
                        <div class="card-body">
                            <div class="row">
                                <div class="col-md-6"><strong>الاسم الكامل:</strong><br><?php echo safeHtml($employee['first_name'] . ' ' . ($employee['father_name'] ? $employee['father_name'] . ' ' : '') . $employee['last_name']); ?></div>
                                <div class="col-md-6"><strong>رقم الهوية:</strong><br><?php echo safeHtml($employee['national_id'] ?? '---'); ?></div>
                                <div class="col-md-6"><strong>تاريخ الميلاد:</strong><br><?php echo formatDateArSalary($employee['date_of_birth']); ?></div>
                                <div class="col-md-6"><strong>الجنس:</strong><br><?php echo $employee['gender'] == 'MALE' ? 'ذكر' : ($employee['gender'] == 'FEMALE' ? 'أنثى' : '---'); ?></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            
            <!-- الصف 2: الوظيفة + الراتب -->
            <div class="row g-4 mb-4">
                <div class="col-md-6">
                    <div class="card h-100">
                        <div class="card-header">
                            <h6 class="card-title mb-0"><i class="fas fa-briefcase ms-2"></i>معلومات الوظيفة</h6>
                        </div>
                        <div class="card-body">
                            <div class="info-item"><strong>نوع الموظف:</strong> <span><?php echo getEmployeeTypeTextSalary($employee['employee_type']); ?></span></div>
                            <div class="info-item"><strong>القسم:</strong> <span><?php echo safeHtml($employee['department_name'] ?? '---'); ?></span></div>
                            <div class="info-item"><strong>المسمى الوظيفي:</strong> <span><?php echo safeHtml($employee['job_title_ar'] ?? $employee['job_title'] ?? '---'); ?></span></div>
                            <div class="info-item"><strong>تاريخ التعيين:</strong> <span><?php echo formatDateArSalary($employee['hire_date']); ?></span></div>
                        </div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="card h-100">
                        <div class="card-header">
                            <h6 class="card-title mb-0"><i class="fas fa-money-bill-wave ms-2"></i>معلومات الراتب</h6>
                        </div>
                        <div class="card-body">
                            <div class="info-item"><strong>نظام الدفع:</strong> <span><?php echo getPaymentTypeTextSalary($employee['payment_type']); ?></span></div>
                            <div class="info-item"><strong>الراتب الأساسي:</strong> <span><?php echo formatCurrencySalary($employee['base_salary']); ?></span></div>
                            <?php if ($employee['hourly_rate'] > 0): ?>
                            <div class="info-item"><strong>الأجر بالساعة:</strong> <span><?php echo formatCurrencySalary($employee['hourly_rate']); ?> / ساعة</span></div>
                            <?php endif; ?>
                            <?php if ($employee['commission_rate'] > 0): ?>
                            <div class="info-item"><strong>نسبة العمولة:</strong> <span><?php echo $employee['commission_rate']; ?>%
                                <small class="text-muted">(<?php 
                                switch($employee['commission_type'] ?? 'COLLECTED') {
                                    case 'REVENUE': echo 'نسبة من إجمالي الإيرادات'; break;
                                    case 'PROCEDURE': echo 'قيمة ثابتة لكل إجراء'; break;
                                    default: echo 'نسبة من المبلغ المحصل';
                                } ?>)</small>
                            </span></div>
                            <div class="info-item"><strong>الأهداف الخاصة:</strong> <span><?php echo formatCurrencySalary($employee['target_specialties']); ?></span></div>
                            <?php endif; ?>
                            <div class="info-item"><strong class="text-success">الراتب الإجمالي:</strong> <span class="fw-bold text-success"><?php echo $employee['salary'] ? formatCurrencySalary($employee['salary']) : '---'; ?></span></div>
                        </div>
                    </div>
                </div>
            </div>
            
            <!-- الصف 3: تحليل الراتب الديناميكي + العمولة (إن وجدت) -->
            <div class="row g-4 mb-4">
                <div class="col-md-6">
                    <div class="card h-100">
                        <div class="card-header">
                            <h6 class="card-title mb-0"><i class="fas fa-calculator ms-2"></i>تحليل احتساب الراتب</h6>
                        </div>
                        <div class="card-body">
                            <?php 
                            $salary = (float)($employee['salary'] ?? 0);
                            $base = (float)($employee['base_salary'] ?? 0);
                            $hourly = (float)($employee['hourly_rate'] ?? 0);
                            $commissionRate = (float)($employee['commission_rate'] ?? 0);
                            $target = (float)($employee['target_specialties'] ?? 0);
                            $paymentType = $employee['payment_type'];
                            $commissionAmount = $target > 0 ? ($commissionRate * $target) / 100 : 0;
                            $hourlyTotal = $hourly * 160;
                            ?>
                            <table class="table table-sm table-borderless mb-0">
                                <tbody>
                                    <?php if ($paymentType == 'FIXED'): ?>
                                        <tr><td>الراتب الأساسي</td><td class="text-start"><?php echo formatCurrencySalary($base); ?></td></tr>
                                        <tr class="table-active"><td><strong>الإجمالي</strong></td><td class="text-start"><strong><?php echo formatCurrencySalary($base); ?></strong></td></tr>
                                    <?php elseif ($paymentType == 'HOURLY'): ?>
                                        <tr><td>الأجر بالساعة</td><td class="text-start"><?php echo formatCurrencySalary($hourly); ?></td></tr>
                                        <tr><td>الساعات الافتراضية شهرياً</td><td class="text-start">160 ساعة</td></tr>
                                        <tr><td>الحساب</td><td class="text-start"><?php echo formatCurrencySalary($hourly); ?> × 160</td></tr>
                                        <tr class="table-active"><td><strong>الإجمالي</strong></td><td class="text-start"><strong><?php echo formatCurrencySalary($hourlyTotal); ?></strong></td></tr>
                                    <?php elseif ($paymentType == 'PERCENTAGE'): ?>
                                        <tr><td>نسبة العمولة</td><td class="text-start"><?php echo $commissionRate; ?>%</td></tr>
                                        <tr><td>قيمة الهدف</td><td class="text-start"><?php echo formatCurrencySalary($target); ?></td></tr>
                                        <tr><td>الحساب</td><td class="text-start"><?php echo $commissionRate; ?>% × <?php echo formatCurrencySalary($target); ?></td></tr>
                                        <tr class="table-active"><td><strong>الإجمالي</strong></td><td class="text-start"><strong><?php echo formatCurrencySalary($commissionAmount); ?></strong></td></tr>
                                    <?php elseif ($paymentType == 'HOURLY_PLUS_COMMISSION'): ?>
                                        <tr><td>الأجر بالساعة</td><td class="text-start"><?php echo formatCurrencySalary($hourly); ?> × 160</td></tr>
                                        <tr><td>مجموع الساعات</td><td class="text-start"><?php echo formatCurrencySalary($hourlyTotal); ?></td></tr>
                                        <tr><td>نسبة العمولة</td><td class="text-start"><?php echo $commissionRate; ?>% × <?php echo formatCurrencySalary($target); ?></td></tr>
                                        <tr><td>قيمة العمولة</td><td class="text-start"><?php echo formatCurrencySalary($commissionAmount); ?></td></tr>
                                        <tr class="table-active"><td><strong>الإجمالي</strong></td><td class="text-start"><strong><?php echo formatCurrencySalary($hourlyTotal + $commissionAmount); ?></strong></td></tr>
                                    <?php elseif ($paymentType == 'FIXED_PERCENTAGE'): ?>
                                        <tr><td>الراتب الأساسي</td><td class="text-start"><?php echo formatCurrencySalary($base); ?></td></tr>
                                        <tr><td>نسبة العمولة</td><td class="text-start"><?php echo $commissionRate; ?>% × <?php echo formatCurrencySalary($target); ?></td></tr>
                                        <tr><td>قيمة العمولة</td><td class="text-start"><?php echo formatCurrencySalary($commissionAmount); ?></td></tr>
                                        <tr class="table-active"><td><strong>الإجمالي</strong></td><td class="text-start"><strong><?php echo formatCurrencySalary($base + $commissionAmount); ?></strong></td></tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
                <div class="col-md-6">
                    <?php if ($employee['commission_rate'] > 0 && ($paymentType == 'PERCENTAGE' || $paymentType == 'HOURLY_PLUS_COMMISSION' || $paymentType == 'FIXED_PERCENTAGE')): 
                        $current_year = date('Y');
                        $current_month = date('m');
                        $commissionHtml = renderCommissionDetails($pdo, $employee, $current_year, $current_month);
                    ?>
                    <div class="card h-100">
                        <div class="card-header d-flex justify-content-between align-items-center">
                            <h6 class="card-title mb-0"><i class="fas fa-chart-line ms-2 text-primary"></i>العمولة الفعلية (الشهر الحالي)</h6>
                            <span class="badge bg-light text-dark"><?php echo $current_year . '/' . str_pad($current_month, 2, '0', STR_PAD_LEFT); ?></span>
                        </div>
                        <div class="card-body">
                            <?php echo $commissionHtml; ?>
                        </div>
                    </div>
                    <?php else: ?>
                    <div class="card h-100">
                        <div class="card-header">
                            <h6 class="card-title mb-0"><i class="fas fa-info-circle ms-2 text-muted"></i>ملخص الراتب</h6>
                        </div>
                        <div class="card-body d-flex flex-column align-items-center justify-content-center h-100">
                            <div class="text-center py-4">
                                <div style="font-size:2.5rem;font-weight:800;color:var(--success);">
                                    <?php echo $employee['salary'] ? formatCurrencySalary($employee['salary']) : '---'; ?>
                                </div>
                                <p class="text-muted mb-0">الراتب الإجمالي</p>
                                <div class="mt-3">
                                    <span class="system-badge info"><?php echo getPaymentTypeTextSalary($paymentType); ?></span>
                                    <span class="system-badge <?php echo $employee['is_active'] ? 'active' : 'inactive'; ?> ms-1">
                                        <?php echo $employee['is_active'] ? 'نشط' : 'غير نشط'; ?>
                                    </span>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            
            <!-- معلومات النظام -->
            <div class="card">
                <div class="card-header">
                    <h6 class="card-title mb-0"><i class="fas fa-clock ms-2"></i>معلومات النظام</h6>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-3"><strong>تاريخ الإنشاء:</strong><br><?php echo formatDateArSalary($employee['created_at']); ?></div>
                        <div class="col-md-3"><strong>آخر تحديث:</strong><br><?php echo formatDateArSalary($employee['updated_at']); ?></div>
                        <div class="col-md-3"><strong>تم الإنشاء بواسطة:</strong><br><?php echo safeHtml($employee['created_by_name'] ?? '---'); ?></div>
                        <div class="col-md-3"><strong>آخر تحديث بواسطة:</strong><br><?php echo safeHtml($employee['updated_by_name'] ?? '---'); ?></div>
                    </div>
                </div>
            </div>
            
            <?php else: ?>
            <!-- ==================== قائمة الموظفين (بطاقات) ==================== -->
            
            <!-- زر التصحيح الجماعي -->
            <div class="filter-card mb-4 d-flex align-items-center justify-content-between flex-wrap gap-3">
                <div>
                    <form method="POST" action="?action=correct_all" class="d-inline">
                        <button type="submit" class="btn btn-primary-custom" onclick="return confirm('هل أنت متأكد من تصحيح رواتب جميع الموظفين؟')">
                            <i class="fas fa-sync-alt ms-2"></i>تصحيح جميع الرواتب
                        </button>
                    </form>
                    <span class="text-muted me-3 small">
                        <i class="fas fa-info-circle"></i>
                        يحدّث "الراتب الإجمالي" للموظفين ذوي النظام الثابت فقط
                    </span>
                </div>
            </div>
            
            <!-- بطاقات الموظفين -->
            <?php if (empty($employees)): ?>
            <div class="empty-state fade-in-up">
                <i class="fas fa-users"></i>
                <h4>لا توجد موظفين</h4>
                <p class="text-muted small">لم يتم إضافة أي موظف بعد. اضغط على "موظف جديد" للإضافة.</p>
            </div>
            <?php else: ?>
            <div class="role-grid">
                <?php $loopIdx = 0; foreach ($employees as $emp): $loopIdx++; ?>
                <div class="role-card fade-in-up" style="animation-delay:<?php echo $loopIdx*0.04; ?>s">
                    <div class="role-card-header">
                        <div class="d-flex align-items-center gap-3">
                            <div class="role-icon-box" style="<?php 
                                $empPhotoExists = !empty($emp['profile_photo']) && file_exists(dirname(__DIR__, 2) . '/uploads/employees/' . $emp['profile_photo']);
                                $empPhotoUrl = $empPhotoExists ? (BASE_URL . '/uploads/employees/' . $emp['profile_photo']) : '';
                                if ($empPhotoExists) {
                                    echo 'background-image:url(\'' . $empPhotoUrl . '\');background-size:cover;background-position:center;font-size:0;';
                                } else {
                                    echo 'background:var(--primary-gradient);';
                                }
                            ?>"><?php if (!$empPhotoExists): $fc = mb_substr($emp['first_name'], 0, 1); $lc = mb_substr($emp['last_name'], 0, 1); echo $fc . $lc; endif; ?></div>
                            <div>
                                <div class="role-name-text"><?php echo safeHtml($emp['first_name'] . ' ' . ($emp['father_name'] ? $emp['father_name'] . ' ' : '') . $emp['last_name']); ?></div>
                                <div class="role-key-text"><?php echo safeHtml($emp['employee_number']); ?></div>
                            </div>
                        </div>
                        <span class="system-badge <?php echo $emp['is_active'] ? 'active' : 'disabled'; ?> rounded-pill"><?php echo $emp['is_active'] ? 'نشط' : 'غير نشط'; ?></span>
                    </div>
                    <div class="role-card-body">
                        <div class="role-desc">
                            <span class="system-badge disabled"><?php echo getEmployeeTypeTextSalary($emp['employee_type']); ?></span>
                            <?php echo getPaymentTypeTextSalary($emp['payment_type']); ?>
                            <?php if ($emp['department_name']): ?>
                            | <?php echo safeHtml($emp['department_name']); ?>
                            <?php endif; ?>
                        </div>
                        <div class="role-stats">
                            <span class="role-stat-item"><i class="fas fa-dollar-sign"></i> الأساسي: <?php echo formatCurrencySalary($emp['base_salary']); ?></span>
                            <?php if ($emp['commission_rate'] > 0): ?>
                            <span class="role-stat-item"><i class="fas fa-percent"></i> عمولة: <?php echo $emp['commission_rate']; ?>%</span>
                            <?php endif; ?>
                            <?php if ($emp['hourly_rate'] > 0): ?>
                            <span class="role-stat-item"><i class="fas fa-clock"></i> <?php echo formatCurrencySalary($emp['hourly_rate']); ?>/ساعة</span>
                            <?php endif; ?>
                            <span class="role-stat-item"><i class="fas fa-money-bill-wave text-success"></i> الإجمالي: <?php echo $emp['salary'] ? formatCurrencySalary($emp['salary']) : '---'; ?></span>
                            <span class="role-stat-item"><i class="fas fa-briefcase"></i> <?php echo getEmploymentStatusText($emp['employment_status']); ?></span>
                        </div>
                    </div>
                    <div class="role-actions">
                        <a href="correct_salaries.php?action=view&id=<?php echo $emp['id']; ?>" class="action-btn view-btn" title="عرض"><i class="fas fa-eye"></i><span>عرض</span></a>
                        <a href="correct_salaries.php?action=edit&id=<?php echo $emp['id']; ?>" class="action-btn edit-btn" title="تعديل"><i class="fas fa-pencil"></i><span>تعديل</span></a>
                        <form method="POST" action="?action=toggle_status&id=<?php echo $emp['id']; ?>" class="d-inline" onsubmit="return confirm('هل أنت متأكد من تغيير حالة الحساب؟')">
                            <button type="submit" class="action-btn <?php echo $emp['is_active'] ? 'delete-btn' : 'view-btn'; ?>" title="<?php echo $emp['is_active'] ? 'تعطيل' : 'تفعيل'; ?>"><i class="fas fa-power-off"></i><span><?php echo $emp['is_active'] ? 'تعطيل' : 'تفعيل'; ?></span></button>
                        </form>
                        <form method="POST" action="?action=toggle_employment&id=<?php echo $emp['id']; ?>" class="d-inline" onsubmit="return confirm('هل أنت متأكد من تغيير حالة التوظيف؟')">
                            <button type="submit" class="action-btn delete-btn" title="<?php echo $emp['employment_status'] == 'ACTIVE' ? 'إنهاء التوظيف' : 'إعادة التوظيف'; ?>"><i class="fas fa-briefcase"></i><span><?php echo $emp['employment_status'] == 'ACTIVE' ? 'إنهاء' : 'توظيف'; ?></span></button>
                        </form>
                        <form method="POST" action="?action=delete&id=<?php echo $emp['id']; ?>" class="d-inline" onsubmit="return confirm('هل أنت متأكد من حذف الموظف؟ لا يمكن التراجع عن هذا الإجراء.')">
                            <button type="submit" class="action-btn delete-btn" title="حذف"><i class="fas fa-trash"></i><span>حذف</span></button>
                        </form>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<style>
.stat-card {
    border-radius: 10px;
    transition: transform 0.3s ease, box-shadow 0.3s ease;
    border: none;
    box-shadow: 0 2px 10px rgba(0,0,0,0.05);
}
.stat-card:hover {
    transform: translateY(-5px);
    box-shadow: 0 4px 15px rgba(0,0,0,0.1);
}
.info-section {
    background: #f8f9fa;
    border-radius: 8px;
    padding: 15px;
    margin-bottom: 15px;
}
.info-section h6 {
    border-bottom: 1px solid #dee2e6;
    padding-bottom: 8px;
    margin-bottom: 12px;
}
.commission-field-add, .commission-field-edit,
.fixed-field-add, .fixed-field-edit,
.hourly-field-add, .hourly-field-edit {
    transition: all 0.3s ease;
}
.doctor-avatar {
    width: 110px; height: 110px; border-radius: 50%;
    display: flex; align-items: center; justify-content: center;
    color: white; font-size: 2.5rem; font-weight: 900;
    margin: 0 auto;
    box-shadow: 0 10px 40px rgba(0,0,0,0.12);
    transition: transform 0.3s ease;
    position: relative;
}
.doctor-avatar:not(.has-photo) {
    background: var(--primary-gradient, linear-gradient(135deg, #3b82f6, #2563eb));
}
.doctor-avatar.has-photo { background: none; }
.doctor-avatar:hover { transform: scale(1.08); }
.doctor-avatar::after {
    content: ''; position: absolute; inset: -4px; border-radius: 50%;
    background: var(--primary-gradient, linear-gradient(135deg, #3b82f6, #2563eb));
    z-index: -1; animation: avatarSpin 4s linear infinite; opacity: 0.5;
}
@keyframes avatarSpin { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }
.info-row {
    padding: 6px 10px; border-radius: 6px;
    transition: all 0.2s ease; margin: 0;
}
.info-row:hover {
    background: rgba(var(--primary-rgb), 0.05);
    transform: translateX(-3px);
}
.info-row strong {
    display: inline-block; min-width: 110px;
    color: var(--text-muted, #64748b);
    font-weight: 600; font-size: 0.85rem;
}
.section-title {
    background: linear-gradient(135deg, rgba(var(--primary-rgb), 0.07) 0%, transparent 100%);
    border-right: 4px solid var(--primary);
    padding: 10px 14px; display: flex; align-items: center; gap: 10px;
    font-weight: 700; font-size: 0.95rem; color: var(--text-color);
    border-radius: 0 6px 6px 0;
}
.section-title i {
    width: 28px; height: 28px;
    display: flex; align-items: center; justify-content: center;
    background: rgba(var(--primary-rgb), 0.1);
    border-radius: 6px; font-size: 0.85rem; color: var(--primary);
}
.opacity-50 { opacity: 0.5; }
</style>
<script>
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
    var preview = document.getElementById('preview_amount_edit');
    if (preview) preview.textContent = formatCurrency(total);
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

document.addEventListener('DOMContentLoaded', function() {
    if (document.querySelector('.dept-card')) {
        calculateAll();
    }
    if (document.getElementById('payment_type_add')) {
        toggleSalaryFieldsAdd();
    }
});
</script>
</div>
<?php //include '../../includes/footer.php'; ?>
