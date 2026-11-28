<?php
// pages/employees/employees.php - إدارة الموظفين (نسخة مطورة)
require_once '../../config/config.php';
require_once '../../includes/helpers.php';

// بداية الجلسة إذا لم تكن بدأت
if (session_status() === PHP_SESSION_NONE) {
    session_start();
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

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    header('Location: ../../auth/login.php');
    exit;
}

// التحقق من الصلاحيات
$myEmployeeId = (int)($_SESSION['employee_id'] ?? 0);
$isEmployeeManager = isAdminOrAccountant() || hasPermission('hr', 'allow_edit') || hasPermission('hr', 'manage') || canEdit('employees');
if (!canView('employees') && $myEmployeeId <= 0) {
    echo '<div class="alert alert-danger">ليس لديك صلاحية للوصول إلى هذه الصفحة</div>';
    exit;
}

// الحصول على إجراء الطلب
$action = $_GET['action'] ?? 'list';
$employeeId = $_GET['id'] ?? 0;
$employment_status = $_GET['employment_status'] ?? '';
$tab = $_GET['tab'] ?? 'basic'; // تبويب العرض في صفحة التفاصيل

// تعريف المصفوفات المساعدة للعرض
$typeText = [
    'DOCTOR' => 'طبيب',
    'NURSE' => 'ممرض',
    'ADMIN' => 'إداري',
    'RECEPTIONIST' => 'استقبال',
    'TECHNICIAN' => 'فني',
    'ACCOUNTANT' => 'محاسب'
];

$employmentTypeText = [
    'full_time' => 'دوام كامل',
    'part_time' => 'دوام جزئي',
    'contract' => 'عقد',
    'temporary' => 'مؤقت'
];

$deductionTypes = [
    'loan' => 'قسط سلفة',
    'advance' => 'سلفة',
    'absence' => 'خصم غياب',
    'late' => 'تأخير',
    'penalty' => 'مخالفة',
    'insurance' => 'تأمين',
    'tax' => 'ضريبة',
    'other' => 'أخرى'
];

$statusClass = [
    'pending' => 'system-badge pending',
    'approved' => 'system-badge active',
    'rejected' => 'system-badge inactive',
    'paid' => 'system-badge info'
];

$statusText = [
    'pending' => 'قيد المراجعة',
    'approved' => 'معتمد',
    'rejected' => 'مرفوض',
    'paid' => 'مدفوع'
];

$attStatus = [
    'present' => 'حاضر',
    'absent' => 'غائب',
    'late' => 'متأخر',
    'early_leave' => 'مغادرة مبكرة',
    'holiday' => 'عطلة',
    'half_day' => 'نصف يوم',
    'off_day' => 'يوم راحة'
];

function formatCurrencySalary($amount) {
    if ($amount === null || $amount === '') return '---';
    return number_format((float)$amount, 2, '.', ',') . ' USD';
}

// دالة موحّدة لرفض الصلاحية
function denyEmployeeAction() {
    showMessage('error', 'ليس لديك صلاحية لتنفيذ هذا الإجراء');
    header('Location: employees.php');
    exit;
}

// معالجة تحديث الحالة (GET)
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'update_status' && !empty($employment_status)) {
    if (!canEdit('employees')) denyEmployeeAction();
    handleUpdateStatus(['employment_status' => $employment_status], $employeeId);
}

// معالج الحذف (GET)
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'delete') {
    if (!canDelete('employees')) denyEmployeeAction();
    handleDeleteEmployee($employeeId);
}

// معالجة النماذج (POST)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = cleanInput($_POST);
    if (!empty($_POST['action'])) $action = $_POST['action'];
    
    // خريطة الصلاحية المطلوبة لكل إجراء
    $addActions = ['add', 'add_bonus', 'add_loan', 'add_deduction', 'add_allowance', 'add_leave_request', 'add_permission', 'save_work_hours', 'save_attendance_settings'];
    $editActions = ['edit', 'update_status', 'update_leave_status'];
    $deleteActions = ['delete', 'delete_work_hours'];
    if (in_array($action, $addActions, true) && !canAdd('employees')) denyEmployeeAction();
    if (in_array($action, $editActions, true) && !canEdit('employees')) denyEmployeeAction();
    if (in_array($action, $deleteActions, true) && !canDelete('employees')) denyEmployeeAction();

    switch ($action) {
        case 'add':
            handleAddEmployee($data);
            break;
        case 'edit':
            handleEditEmployee($data, $employeeId);
            break;
        case 'update_status':
            handleUpdateStatus($data, $employeeId);
            break;
        case 'add_bonus':
            handleAddBonus($data, $employeeId);
            break;
        case 'add_loan':
            handleAddLoan($data, $employeeId);
            break;
        case 'add_deduction':
            handleAddDeduction($data, $employeeId);
            break;
        case 'add_allowance':
            handleAddAllowance($data, $employeeId);
            break;
        case 'add_leave_request':
            handleAddLeaveRequest($data, $employeeId);
            break;
        case 'update_leave_status':
            handleUpdateLeaveStatus($data, $_GET['leave_id'] ?? 0);
            break;
        // يمكن إضافة delete هنا إذا أردت دعم POST أيضاً
        case 'save_work_hours':
            handleSaveWorkHours($data, $employeeId);
            break;
        case 'delete_work_hours':
            handleDeleteWorkHours($data);
            break;
        case 'save_attendance_settings':
            handleSaveAttendanceSettings($data, $employeeId);
            break;
        case 'add_permission':
            handleAddPermission($data, $employeeId);
            break;
        case 'delete':
            handleDeleteEmployee($employeeId);
            break;
    }
}


// ==============================================
// دالة إضافة موظف جديد
// ==============================================

function handleAddEmployee($data) {
    global $pdo;
    
    // التحقق من الصلاحيات
    if (!canAdd('employees')) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'ليس لديك صلاحية لإضافة موظفين'];
        header('Location: employees.php');
        exit;
    }
    
    try {
        $pdo->beginTransaction();
        
        // معالجة الصورة الشخصية
        $profilePhoto = null;
        if (isset($_FILES['profile_photo']) && $_FILES['profile_photo']['error'] === UPLOAD_ERR_OK) {
            $photoCheck = validateUploadedFile($_FILES['profile_photo'], ['jpg','jpeg','png','gif','webp'], 5 * 1024 * 1024);
            if (!$photoCheck['ok']) {
                $pdo->rollBack();
                showMessage('error', 'الصورة الشخصية: ' . $photoCheck['error']);
                header('Location: employees.php?action=add');
                exit;
            }
            $uploadDir = '../../uploads/employees/';
            if (!file_exists($uploadDir)) {
                mkdir($uploadDir, 0755, true);
            }
            
            $profilePhoto = 'emp_' . uniqid() . '.' . $photoCheck['ext'];
            $uploadPath = $uploadDir . $profilePhoto;
            move_uploaded_file($_FILES['profile_photo']['tmp_name'], $uploadPath);
        }
        
        // توليد رقم موظف تلقائي
        $year = date('Y');
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM employees WHERE employee_number LIKE 'EMP-{$year}-%'");
        $stmt->execute();
        $count = $stmt->fetchColumn() + 1;
        $employeeNumber = "EMP-{$year}-" . str_pad($count, 4, '0', STR_PAD_LEFT);
        
        // إعداد بيانات الحقول العددية
        $monthlySalary = !empty($data['monthly_salary']) ? floatval($data['monthly_salary']) : (!empty($data['base_salary']) ? floatval($data['base_salary']) : 0);
        $hourlyRate = !empty($data['hourly_rate']) ? floatval($data['hourly_rate']) : 0;
        $allowances = !empty($data['allowances']) ? floatval($data['allowances']) : 0;
        $transportation = !empty($data['transportation']) ? floatval($data['transportation']) : 0;
        $housing = !empty($data['housing']) ? floatval($data['housing']) : 0;
        
        // حساب إجمالي الراتب
        $totalSalary = $monthlySalary + $allowances + $transportation + $housing;
        
        // تحديد نوع الدفع
        $paymentType = determinePaymentType($data);
        
        // تحويل salary_type من واجهة المستخدم إلى قيمة ENUM في قاعدة البيانات
        $salaryType = $data['salary_type'] ?? 'monthly';
        if ($salaryType === 'fixed') $salaryType = 'monthly';
        elseif ($salaryType === 'hourly_commission') $salaryType = 'hourly';
        
        $stmt = $pdo->prepare("
            INSERT INTO employees (
                employee_number, profile_photo, employee_code, device_user_id, device_id,
                first_name, father_name, last_name, full_name_ar, full_name_en,
                national_id, date_of_birth, gender, phone, mobile, email, address,
                job_title, job_title_ar, department_id, employee_type, hire_date,
                employment_type, salary_type, monthly_salary, hourly_rate, currency,
                payment_type, base_salary, commission_rate, target_specialties,
                salary, allowances, transportation, housing, employment_status,
                telegram_chat_id, created_by, updated_by, created_at, updated_at
            ) VALUES (
                :employee_number, :profile_photo, :employee_code, :device_user_id, :device_id,
                :first_name, :father_name, :last_name, :full_name_ar, :full_name_en,
                :national_id, :date_of_birth, :gender, :phone, :mobile, :email, :address,
                :job_title, :job_title_ar, :department_id, :employee_type, :hire_date,
                :employment_type, :salary_type, :monthly_salary, :hourly_rate, :currency,
                :payment_type, :base_salary, :commission_rate, :target_specialties,
                :salary, :allowances, :transportation, :housing, :employment_status,
                :telegram_chat_id, :created_by, :updated_by, NOW(), NOW()
            )
        ");
        
        $stmt->execute([
            ':employee_number' => $employeeNumber,
            ':profile_photo' => $profilePhoto,
            ':employee_code' => !empty($data['employee_code']) ? $data['employee_code'] : null,
            ':device_user_id' => !empty($data['device_user_id']) ? $data['device_user_id'] : null,
            ':device_id' => !empty($data['device_id']) ? $data['device_id'] : null,
            ':first_name' => $data['first_name'],
            ':father_name' => $data['father_name'] ?? null,
            ':last_name' => $data['last_name'],
            ':full_name_ar' => $data['full_name_ar'] ?? null,
            ':full_name_en' => $data['full_name_en'] ?? null,
            ':national_id' => $data['national_id'] ?? null,
            ':date_of_birth' => !empty($data['date_of_birth']) ? $data['date_of_birth'] : null,
            ':gender' => $data['gender'] ?? null,
            ':phone' => $data['phone'] ?? null,
            ':mobile' => $data['mobile'] ?? null,
            ':email' => $data['email'] ?? null,
            ':address' => $data['address'] ?? null,
            ':job_title' => $data['job_title_en'] ?? null,
            ':job_title_ar' => $data['job_title_ar'] ?? null,
            ':department_id' => $data['department_id'],
            ':employee_type' => $data['employee_type'],
            ':hire_date' => !empty($data['hire_date']) ? $data['hire_date'] : null,
            ':employment_type' => $data['employment_type'] ?? 'full_time',
            ':salary_type' => $salaryType,
            ':monthly_salary' => $monthlySalary,
            ':hourly_rate' => $hourlyRate,
            ':currency' => $data['currency'] ?? 'USD',
            ':payment_type' => $paymentType,
            ':base_salary' => !empty($data['base_salary']) ? intval($data['base_salary']) : 0,
            ':commission_rate' => !empty($data['commission_rate']) ? intval($data['commission_rate']) : 0,
            ':target_specialties' => !empty($data['target_specialties']) ? intval($data['target_specialties']) : 0,
            ':salary' => $totalSalary,
            ':allowances' => $allowances,
            ':transportation' => $transportation,
            ':housing' => $housing,
            ':employment_status' => $data['employment_status'] ?? 'ACTIVE',
            ':telegram_chat_id' => $data['telegram_chat_id'] ?? null,
            ':created_by' => $_SESSION['user_id'],
            ':updated_by' => $_SESSION['user_id']
        ]);
        
        $employeeId = $pdo->lastInsertId();
        
        // تسجيل النشاط
        $logStmt = $pdo->prepare("
            INSERT INTO activity_logs (user_id, action, description, ip_address, user_agent, created_at)
            VALUES (?, ?, ?, ?, ?, NOW())
        ");
        $employeeName = $data['first_name'] . ' ' . $data['last_name'];
        $description = "تم إضافة موظف جديد: $employeeName";
        $logStmt->execute([
            $_SESSION['user_id'],
            'add_employee',
            $description,
            $_SERVER['REMOTE_ADDR'] ?? null,
            $_SERVER['HTTP_USER_AGENT'] ?? null
        ]);
        
        $pdo->commit();
        
        $_SESSION['flash_message'] = ['type' => 'success', 'text' => 'تم إضافة الموظف بنجاح'];
        header("Location: employees.php?action=view&id=$employeeId");
        exit;
        
    } catch (Exception $e) {
        $pdo->rollBack();
        error_log("Error adding employee: " . $e->getMessage());
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'حدث خطأ أثناء إضافة الموظف: '];
        header('Location: employees.php?action=add');
        exit;
    }
}

function handleAddBonus($data, $employeeId) {
    global $pdo;
    
    if (!canEdit('employees')) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'ليس لديك صلاحية'];
        header("Location: employees.php?action=view&id=$employeeId&tab=bonuses");
        exit;
    }
    
    try {
        $stmt = $pdo->prepare("
            INSERT INTO employee_bonuses (
                employee_id, bonus_type, amount, currency, bonus_date, reason, status, created_by
            ) VALUES (?, ?, ?, ?, ?, ?, 'pending', ?)
        ");
        $stmt->execute([
            $employeeId,
            $data['bonus_type'],
            $data['amount'],
            $data['currency'] ?? 'USD',
            $data['bonus_date'],
            $data['reason'] ?? null,
            $_SESSION['user_id']
        ]);
        
        $_SESSION['flash_message'] = ['type' => 'success', 'text' => 'تم إضافة المكافأة بنجاح'];
    } catch (Exception $e) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'خطأ: '];
    }
    
    header("Location: employees.php?action=view&id=$employeeId&tab=bonuses");
    exit;
}

function handleAddLoan($data, $employeeId) {
    global $pdo;
    
    if (!canEdit('employees')) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'ليس لديك صلاحية'];
        header("Location: employees.php?action=view&id=$employeeId&tab=loans");
        exit;
    }
    
    try {
        $pdo->beginTransaction();
        
        $installmentAmount = $data['installment_amount'] ?? ($data['amount'] / $data['installments_count']);
        $remainingAmount = $data['amount'];
        
        $stmt = $pdo->prepare("
            INSERT INTO employee_loans (
                employee_id, loan_type, amount, currency, request_date,
                installments_count, installment_amount, paid_amount, remaining_amount,
                reason, status, created_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, ?, 'pending', ?)
        ");
        $stmt->execute([
            $employeeId,
            $data['loan_type'],
            $data['amount'],
            $data['currency'] ?? 'USD',
            $data['request_date'],
            $data['installments_count'],
            $installmentAmount,
            $remainingAmount,
            $data['reason'] ?? null,
            $_SESSION['user_id']
        ]);
        
        $loanId = $pdo->lastInsertId();
        
        // إنشاء الأقساط
        $dueDate = new DateTime($data['request_date']);
        for ($i = 1; $i <= $data['installments_count']; $i++) {
            $dueDate->modify('+1 month');
            $stmt2 = $pdo->prepare("
                INSERT INTO employee_loan_installments (
                    loan_id, installment_number, due_date, amount, status
                ) VALUES (?, ?, ?, ?, 'pending')
            ");
            $stmt2->execute([$loanId, $i, $dueDate->format('Y-m-d'), $installmentAmount]);
        }
        
        $pdo->commit();
        $_SESSION['flash_message'] = ['type' => 'success', 'text' => 'تم إضافة السلفة بنجاح'];
    } catch (Exception $e) {
        $pdo->rollBack();
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'خطأ: '];
    }
    
    header("Location: employees.php?action=view&id=$employeeId&tab=loans");
    exit;
}

function handleAddDeduction($data, $employeeId) {
    global $pdo;
    
    if (!canEdit('employees')) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'ليس لديك صلاحية'];
        header("Location: employees.php?action=view&id=$employeeId&tab=deductions");
        exit;
    }
    
    try {
        $stmt = $pdo->prepare("
            INSERT INTO employee_deductions (
                employee_id, deduction_type, amount, deduction_date, reason, status, created_by
            ) VALUES (?, ?, ?, ?, ?, 'pending', ?)
        ");
        $stmt->execute([
            $employeeId,
            $data['deduction_type'],
            $data['amount'],
            $data['deduction_date'],
            $data['reason'] ?? null,
            $_SESSION['user_id']
        ]);
        
        $_SESSION['flash_message'] = ['type' => 'success', 'text' => 'تم إضافة الخصم بنجاح'];
    } catch (Exception $e) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'خطأ: '];
    }
    
    header("Location: employees.php?action=view&id=$employeeId&tab=deductions");
    exit;
}

function handleAddAllowance($data, $employeeId) {
    global $pdo;
    
    if (!canEdit('employees')) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'ليس لديك صلاحية'];
        header("Location: employees.php?action=view&id=$employeeId&tab=allowances");
        exit;
    }
    
    try {
        $stmt = $pdo->prepare("
            INSERT INTO employee_allowances (
                employee_id, allowance_type, amount, currency, effective_from, notes, created_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $employeeId,
            $data['allowance_type'],
            $data['amount'],
            $data['currency'] ?? 'USD',
            $data['effective_from'],
            $data['notes'] ?? null,
            $_SESSION['user_id']
        ]);
        
        $_SESSION['flash_message'] = ['type' => 'success', 'text' => 'تم إضافة البدل بنجاح'];
    } catch (Exception $e) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'خطأ: '];
    }
    
    header("Location: employees.php?action=view&id=$employeeId&tab=allowances");
    exit;
}

function handleAddLeaveRequest($data, $employeeId) {
    global $pdo;
    
    if (!canEdit('employees')) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'ليس لديك صلاحية'];
        header("Location: employees.php?action=view&id=$employeeId&tab=leaves");
        exit;
    }
    
    try {
        $stmt = $pdo->prepare("
            INSERT INTO employee_leave_requests (
                employee_id, leave_type, start_date, end_date, reason, status, created_by
            ) VALUES (?, ?, ?, ?, ?, 'pending', ?)
        ");
        $stmt->execute([
            $employeeId,
            $data['leave_type'],
            $data['start_date'],
            $data['end_date'],
            $data['reason'] ?? null,
            $_SESSION['user_id']
        ]);
        
        $_SESSION['flash_message'] = ['type' => 'success', 'text' => 'تم إضافة طلب الإجازة بنجاح'];
    } catch (Exception $e) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'خطأ: '];
    }
    
    header("Location: employees.php?action=view&id=$employeeId&tab=leaves");
    exit;
}

function handleUpdateLeaveStatus($data, $leaveId) {
    global $pdo;
    
    if (!canEdit('employees')) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'ليس لديك صلاحية'];
        header('Location: employees.php');
        exit;
    }
    
    try {
        $status = $data['status'];
        $rejectionReason = $data['rejection_reason'] ?? null;
        
        if ($status == 'approved') {
            $stmt = $pdo->prepare("
                UPDATE employee_leave_requests 
                SET status = ?, approved_by = ?, approved_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$status, $_SESSION['user_id'], $leaveId]);
        } else {
            $stmt = $pdo->prepare("
                UPDATE employee_leave_requests 
                SET status = ?, rejection_reason = ?
                WHERE id = ?
            ");
            $stmt->execute([$status, $rejectionReason, $leaveId]);
        }
        
        $_SESSION['flash_message'] = ['type' => 'success', 'text' => 'تم تحديث حالة الإجازة بنجاح'];
    } catch (Exception $e) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'خطأ: '];
    }
    
    header('Location: employees.php');
    exit;
}

function handleSaveWorkHours($data, $employeeId) {
    global $pdo;
    
    if (!canEdit('employees')) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'ليس لديك صلاحية'];
        header("Location: employees.php?action=view&id=$employeeId&tab=work_hours");
        exit;
    }
    
    try {
        $work_date = $data['work_date'];
        $check_in = !empty($data['check_in']) ? $work_date . ' ' . $data['check_in'] : null;
        $check_out = !empty($data['check_out']) ? $work_date . ' ' . $data['check_out'] : null;
        $total_hours = floatval($data['total_hours'] ?? 0);
        $overtime_hours = floatval($data['overtime_hours'] ?? 0);
        $status = $data['status'] ?? 'PRESENT';
        $edit_id = intval($data['edit_id'] ?? 0);

        if (empty($work_date)) {
            $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'الرجاء اختيار التاريخ'];
            header("Location: employees.php?action=view&id=$employeeId&tab=work_hours");
            exit;
        }

        if ($edit_id > 0) {
            $stmt = $pdo->prepare("UPDATE attachments SET work_date=?, check_in=?, check_out=?, total_hours=?, overtime_hours=?, status=? WHERE source_type='WORK_HOURS' AND id=? AND employee_id=?");
            $stmt->execute([$work_date, $check_in, $check_out, $total_hours, $overtime_hours, $status, $edit_id, $employeeId]);
            $_SESSION['flash_message'] = ['type' => 'success', 'text' => 'تم تحديث السجل بنجاح'];
        } else {
            $stmt = $pdo->prepare("INSERT INTO attachments (attachment_uuid, source_type, source_id, employee_id, work_date, check_in, check_out, total_hours, overtime_hours, status, file_name, file_path) VALUES (UUID(), 'WORK_HOURS', ?, ?, ?, ?, ?, ?, ?, ?, '', '')");
            $stmt->execute([$employeeId, $employeeId, $work_date, $check_in, $check_out, $total_hours, $overtime_hours, $status]);
            $_SESSION['flash_message'] = ['type' => 'success', 'text' => 'تم إضافة السجل بنجاح'];
        }
    } catch (Exception $e) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'خطأ: ' . $e->getMessage()];
    }
    
    $fromDate = $_GET['from_date'] ?? '';
    $toDate = $_GET['to_date'] ?? '';
    $dateParams = ($fromDate && $toDate) ? "&from_date=$fromDate&to_date=$toDate" : '';
    header("Location: employees.php?action=view&id=$employeeId&tab=work_hours$dateParams");
    exit;
}

function handleDeleteWorkHours($data) {
    global $pdo;
    $employeeId = intval($data['employee_id'] ?? 0);
    $recordId = intval($data['record_id'] ?? 0);

    if (!canEdit('employees') || !$recordId) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'ليس لديك صلاحية'];
        header("Location: employees.php?action=view&id=$employeeId&tab=work_hours");
        exit;
    }

    try {
        $stmt = $pdo->prepare("DELETE FROM attachments WHERE source_type='WORK_HOURS' AND id=? AND employee_id=?");
        $stmt->execute([$recordId, $employeeId]);
        $_SESSION['flash_message'] = ['type' => 'success', 'text' => 'تم حذف السجل بنجاح'];
    } catch (Exception $e) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'خطأ: '];
    }
    
    $fd = $_GET['from_date'] ?? '';
    $td = $_GET['to_date'] ?? '';
    $dp = ($fd && $td) ? "&from_date=$fd&to_date=$td" : '';
    header("Location: employees.php?action=view&id=$employeeId&tab=work_hours$dp");
    exit;
}

function handleAddPermission($data, $employeeId) {
    global $pdo;

    if (!canEdit('employees')) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'ليس لديك صلاحية'];
        header("Location: employees.php?action=view&id=$employeeId&tab=attendance_settings");
        exit;
    }

    try {
        $stmt = $pdo->prepare("
            INSERT INTO employee_permissions
            (employee_id, permission_date, start_time, end_time, total_hours, reason, status, approved_by, approved_at, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)
        ");
        $status = $data['status'] ?? 'PENDING';
        $approvedBy = ($status === 'APPROVED') ? $_SESSION['user_id'] : null;
        $stmt->execute([
            $employeeId,
            $data['permission_date'],
            !empty($data['start_time']) ? $data['start_time'] : null,
            !empty($data['end_time']) ? $data['end_time'] : null,
            floatval($data['total_hours'] ?? 0),
            $data['reason'] ?? '',
            $status,
            $approvedBy,
            $_SESSION['user_id']
        ]);
        $_SESSION['flash_message'] = ['type' => 'success', 'text' => 'تم إضافة الإذن الساعي بنجاح'];
    } catch (Exception $e) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'خطأ: ' . $e->getMessage()];
    }

    header("Location: employees.php?action=view&id=$employeeId&tab=attendance_settings");
    exit;
}

function handleSaveAttendanceSettings($data, $employeeId) {
    global $pdo;

    if (!canEdit('employees')) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'ليس لديك صلاحية'];
        header("Location: employees.php?action=view&id=$employeeId&tab=attendance_settings");
        exit;
    }

    try {
        $existing = $pdo->prepare("SELECT id FROM employee_attendance_settings WHERE employee_id = ? AND is_active = 1");
        $existing->execute([$employeeId]);
        $row = $existing->fetch();

        $lateGrace = intval($data['late_grace_minutes'] ?? 0);
        $earlyGrace = intval($data['early_leave_grace_minutes'] ?? 0);
        $autoOvertime = isset($data['auto_approve_overtime']) ? 1 : 0;
        $maxOvertime = floatval($data['max_overtime_per_day'] ?? 0);
        $requireBreak = isset($data['require_break']) ? 1 : 0;
        $breakDuration = intval($data['break_duration'] ?? 0);
        $effectiveFrom = $data['effective_from'] ?? date('Y-m-d');
        $effectiveTo = !empty($data['effective_to']) ? $data['effective_to'] : null;
        $enableTracking = isset($data['enable_attendance_tracking']) ? 1 : 0;
        $monthlyHours = floatval($data['monthly_working_hours'] ?? 160);
        $overtimeRate = floatval($data['overtime_rate'] ?? 1.5);
        $overtimeHourlyRate = !empty($data['overtime_hourly_rate']) ? floatval($data['overtime_hourly_rate']) : null;
        $latePenalty = floatval($data['late_penalty_per_hour'] ?? 0);
        $permHours = floatval($data['monthly_permission_hours'] ?? 0);

        if ($row) {
            $stmt = $pdo->prepare("
                UPDATE employee_attendance_settings SET
                    late_grace_minutes = ?, early_leave_grace_minutes = ?,
                    auto_approve_overtime = ?, max_overtime_per_day = ?,
                    require_break = ?, break_duration = ?,
                    effective_from = ?, effective_to = ?,
                    enable_attendance_tracking = ?,
                    monthly_working_hours = ?, overtime_rate = ?,
                    overtime_hourly_rate = ?, late_penalty_per_hour = ?,
                    monthly_permission_hours = ?
                WHERE id = ?
            ");
            $stmt->execute([$lateGrace, $earlyGrace, $autoOvertime, $maxOvertime,
                $requireBreak, $breakDuration, $effectiveFrom, $effectiveTo,
                $enableTracking, $monthlyHours, $overtimeRate,
                $overtimeHourlyRate, $latePenalty, $permHours, $row['id']]);
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO employee_attendance_settings
                (employee_id, late_grace_minutes, early_leave_grace_minutes,
                 auto_approve_overtime, max_overtime_per_day,
                 require_break, break_duration,
                 effective_from, effective_to, is_active, created_by,
                 enable_attendance_tracking, monthly_working_hours, overtime_rate,
                 overtime_hourly_rate, late_penalty_per_hour, monthly_permission_hours)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$employeeId, $lateGrace, $earlyGrace,
                $autoOvertime, $maxOvertime,
                $requireBreak, $breakDuration,
                $effectiveFrom, $effectiveTo, $_SESSION['user_id'],
                $enableTracking, $monthlyHours, $overtimeRate,
                $overtimeHourlyRate, $latePenalty, $permHours]);
        }

        $_SESSION['flash_message'] = ['type' => 'success', 'text' => 'تم حفظ إعدادات الحضور بنجاح'];
    } catch (Exception $e) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'خطأ في حفظ الإعدادات: ' . $e->getMessage()];
    }

    header("Location: employees.php?action=view&id=$employeeId&tab=attendance_settings");
    exit;
}

/**
 * دالة تحديث حالة التوظيف
 * @param array $data البيانات (قد تكون من POST أو GET)
 * @param int $employeeId معرف الموظف
 * @return void
 */
function handleUpdateStatus($data, $employeeId) {
    global $pdo;
    
    // التحقق من الصلاحيات
    if (!canEdit('employees')) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'ليس لديك صلاحية لتغيير حالة الموظفين'];
        header('Location: employees.php');
        exit;
    }
    
    // تحديد الحالة الجديدة
    $newStatus = null;
    if (isset($data['employment_status'])) {
        $newStatus = $data['employment_status'];
    } elseif (isset($_GET['employment_status'])) {
        $newStatus = $_GET['employment_status'];
    }
    
    // التحقق من صحة الحالة
    $validStatuses = ['ACTIVE', 'INACTIVE', 'SUSPENDED'];
    if (!$newStatus || !in_array($newStatus, $validStatuses)) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'حالة غير صالحة'];
        header('Location: employees.php');
        exit;
    }
    
    try {
        // الحصول على بيانات الموظف القديمة للتسجيل
        $oldStmt = $pdo->prepare("SELECT employment_status, first_name, last_name FROM employees WHERE id = ?");
        $oldStmt->execute([$employeeId]);
        $oldData = $oldStmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$oldData) {
            $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'الموظف غير موجود'];
            header('Location: employees.php');
            exit;
        }
        
        $employeeName = $oldData['first_name'] . ' ' . $oldData['last_name'];
        $oldStatus = $oldData['employment_status'];
        
        // تحديث الحالة
        $stmt = $pdo->prepare("
            UPDATE employees 
            SET employment_status = :status, 
                updated_by = :updated_by, 
                updated_at = NOW()
            WHERE id = :employee_id
        ");
        
        $stmt->execute([
            ':status' => $newStatus,
            ':updated_by' => $_SESSION['user_id'],
            ':employee_id' => $employeeId
        ]);
        
        // تسجيل النشاط باستخدام الدالة من helpers.php
        $statusText = [
            'ACTIVE' => 'نشط',
            'INACTIVE' => 'غير نشط',
            'SUSPENDED' => 'موقوف'
        ];
        
        $oldDataLog = ['employment_status' => $oldStatus];
        $newDataLog = ['employment_status' => $newStatus];
        
        logAudit($pdo, 'UPDATE_STATUS', 'employees', $employeeId, $oldDataLog, $newDataLog);
        
        // رسالة النجاح
        $message = "تم تغيير حالة الموظف $employeeName من " . ($statusText[$oldStatus] ?? $oldStatus) . 
                   " إلى " . ($statusText[$newStatus] ?? $newStatus);
        
        $_SESSION['flash_message'] = ['type' => 'success', 'text' => $message];
        
    } catch (Exception $e) {
        error_log("Error updating employee status: " . $e->getMessage());
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'حدث خطأ أثناء تحديث حالة الموظف: '];
    }
    
    // العودة إلى الصفحة السابقة
    $redirectUrl = isset($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : 'employees.php';
    header("Location: $redirectUrl");
    exit;
}

/**
 * دالة تعديل بيانات موظف
 * @param array $data بيانات الموظف من $_POST
 * @param int $employeeId معرف الموظف
 * @return void
 */
function handleEditEmployee($data, $employeeId) {
    global $pdo;
    
    // التحقق من الصلاحيات
    if (!canEdit('employees')) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'ليس لديك صلاحية لتعديل بيانات الموظفين'];
        header('Location: employees.php');
        exit;
    }
    
    // التحقق من وجود الموظف
    $checkStmt = $pdo->prepare("SELECT id, first_name, last_name, profile_photo FROM employees WHERE id = ?");
    $checkStmt->execute([$employeeId]);
    $employee = $checkStmt->fetch();
    
    if (!$employee) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'الموظف غير موجود'];
        header('Location: employees.php');
        exit;
    }
    
    try {
        $pdo->beginTransaction();
        
        // معالجة الصورة الشخصية
        $profilePhoto = $employee['profile_photo']; // الاحتفاظ بالصورة القديمة افتراضياً
        
        if (isset($_FILES['profile_photo']) && $_FILES['profile_photo']['error'] === UPLOAD_ERR_OK) {
            $photoCheck = validateUploadedFile($_FILES['profile_photo'], ['jpg','jpeg','png','gif','webp'], 5 * 1024 * 1024);
            if (!$photoCheck['ok']) {
                $pdo->rollBack();
                showMessage('error', 'الصورة الشخصية: ' . $photoCheck['error']);
                header('Location: employees.php?action=edit&id=' . ($employee['id'] ?? ''));
                exit;
            }
            $uploadDir = '../../uploads/employees/';
            if (!file_exists($uploadDir)) {
                mkdir($uploadDir, 0755, true);
            }
            
            // حذف الصورة القديمة إذا وجدت
            if (!empty($employee['profile_photo']) && file_exists($uploadDir . $employee['profile_photo'])) {
                unlink($uploadDir . $employee['profile_photo']);
            }
            
            $profilePhoto = 'emp_' . uniqid() . '.' . $photoCheck['ext'];
            $uploadPath = $uploadDir . $profilePhoto;
            move_uploaded_file($_FILES['profile_photo']['tmp_name'], $uploadPath);
        }
        
        // إعداد بيانات الحقول العددية
        $allowances = !empty($data['allowances']) ? floatval($data['allowances']) : 0;
        $transportation = !empty($data['transportation']) ? floatval($data['transportation']) : 0;
        $housing = !empty($data['housing']) ? floatval($data['housing']) : 0;
        
        // تحديث بيانات الموظف الأساسية
        $stmt = $pdo->prepare("
            UPDATE employees SET
                profile_photo = :profile_photo,
                employee_code = :employee_code,
                device_user_id = :device_user_id,
                device_id = :device_id,
                first_name = :first_name,
                father_name = :father_name,
                last_name = :last_name,
                full_name_ar = :full_name_ar,
                full_name_en = :full_name_en,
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
                employment_type = :employment_type,
                telegram_chat_id = :telegram_chat_id,
                employment_status = :employment_status,
                allowances = :allowances,
                transportation = :transportation,
                housing = :housing,
                updated_by = :updated_by,
                updated_at = NOW()
            WHERE id = :employee_id
        ");
        
        $stmt->execute([
            ':profile_photo' => $profilePhoto,
            ':employee_code' => !empty($data['employee_code']) ? $data['employee_code'] : null,
            ':device_user_id' => !empty($data['device_user_id']) ? $data['device_user_id'] : null,
            ':device_id' => !empty($data['device_id']) ? $data['device_id'] : null,
            ':first_name' => $data['first_name'],
            ':father_name' => $data['father_name'] ?? null,
            ':last_name' => $data['last_name'],
            ':full_name_ar' => $data['full_name_ar'] ?? null,
            ':full_name_en' => $data['full_name_en'] ?? null,
            ':national_id' => $data['national_id'] ?? null,
            ':date_of_birth' => !empty($data['date_of_birth']) ? $data['date_of_birth'] : null,
            ':gender' => $data['gender'] ?? null,
            ':phone' => $data['phone'] ?? null,
            ':mobile' => $data['mobile'] ?? null,
            ':email' => $data['email'] ?? null,
            ':address' => $data['address'] ?? null,
            ':job_title' => $data['job_title_en'] ?? null,
            ':job_title_ar' => $data['job_title_ar'] ?? null,
            ':department_id' => $data['department_id'],
            ':employee_type' => $data['employee_type'],
            ':hire_date' => !empty($data['hire_date']) ? $data['hire_date'] : null,
            ':employment_type' => $data['employment_type'] ?? 'full_time',
            ':telegram_chat_id' => $data['telegram_chat_id'] ?? null,
            ':employment_status' => $data['employment_status'] ?? 'ACTIVE',
            ':allowances' => $allowances,
            ':transportation' => $transportation,
            ':housing' => $housing,
            ':updated_by' => $_SESSION['user_id'],
            ':employee_id' => $employeeId
        ]);
        
        // حفظ بيانات الأقسام والرواتب
        $totalSalary = 0;
        $firstDept = null;
        if (!empty($data['dept']) && is_array($data['dept'])) {
            $pdo->prepare("UPDATE employee_departments SET is_active = 0 WHERE employee_id = ?")->execute([$employeeId]);
            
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
                    'HOURLY' => $hourlyRate * 160,
                    'PERCENTAGE' => ($commissionRate * $target) / 100,
                    'HOURLY_PLUS_COMMISSION' => ($hourlyRate * 160) + (($commissionRate * $target) / 100),
                    'FIXED_PERCENTAGE' => $baseSalary + (($commissionRate * $target) / 100),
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
                ")->execute([$employeeId, $deptId, $paymentType, $baseSalary, $hourlyRate, $commissionRate, $commissionType, $target, $deptSalary]);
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
                        updated_at = NOW()
                    WHERE id = ?
                ")->execute([
                    $firstDept['payment_type'] ?? 'FIXED', $firstDept['base_salary'] ?? 0,
                    $firstDept['hourly_rate'] ?? 0, $firstDept['commission_rate'] ?? 0,
                    $firstDept['commission_type'] ?? 'COLLECTED', $firstDept['target_specialties'] ?? 0,
                    $totalSalary, $sysId, $employeeId
                ]);
            }
        }
        
        // تسجيل النشاط في جدول activity_logs
        $logStmt = $pdo->prepare("
            INSERT INTO activity_logs (user_id, action, description, ip_address, user_agent, created_at)
            VALUES (?, ?, ?, ?, ?, NOW())
        ");
        $employeeName = $employee['first_name'] . ' ' . $employee['last_name'];
        $description = "تم تعديل بيانات الموظف: $employeeName (ID: $employeeId)";
        $logStmt->execute([
            $_SESSION['user_id'],
            'edit_employee',
            $description,
            $_SERVER['REMOTE_ADDR'] ?? null,
            $_SERVER['HTTP_USER_AGENT'] ?? null
        ]);
        
        $pdo->commit();
        
        $_SESSION['flash_message'] = ['type' => 'success', 'text' => 'تم تحديث بيانات الموظف بنجاح'];
        header("Location: employees.php?action=view&id=$employeeId");
        exit;
        
    } catch (Exception $e) {
        $pdo->rollBack();
        error_log("Error editing employee: " . $e->getMessage());
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'حدث خطأ أثناء تعديل بيانات الموظف: '];
        header("Location: employees.php?action=edit&id=$employeeId");
        exit;
    }
}

/**
 * تحديد نوع نظام الدفع
 * @param array $data بيانات الموظف
 * @return string نوع الدفع
 */
function determinePaymentType($data) {
    $salaryType = $data['salary_type'] ?? 'monthly';
    $commissionRate = !empty($data['commission_rate']) ? intval($data['commission_rate']) : 0;
    $baseSalary = !empty($data['base_salary']) ? intval($data['base_salary']) : 0;
    
    if ($salaryType === 'hourly' || $salaryType === 'hourly_commission') {
        return 'HOURLY';
    } elseif ($commissionRate > 0 && $baseSalary > 0) {
        return 'FIXED_PERCENTAGE';
    } elseif ($commissionRate > 0) {
        return 'PERCENTAGE';
    } else {
        return 'FIXED';
    }
}

// ==============================================
// دالة تسجيل النشاطات (إذا لم تكن موجودة في helpers.php)
// ==============================================
function Emp_logActivity($pdo, $action, $description, $recordId = null) {
    try {
        // التحقق من وجود جدول activity_logs
        $checkTable = $pdo->query("SHOW TABLES LIKE 'activity_logs'");
        if ($checkTable->rowCount() == 0) {
            return false;
        }
        
        $stmt = $pdo->prepare("
            INSERT INTO activity_logs (user_id, action, description, record_id, ip_address, user_agent, created_at)
            VALUES (?, ?, ?, ?, ?, ?, NOW())
        ");
        
        $stmt->execute([
            $_SESSION['user_id'] ?? 0,
            $action,
            $description,
            $recordId,
            $_SERVER['REMOTE_ADDR'] ?? null,
            $_SERVER['HTTP_USER_AGENT'] ?? null
        ]);
        
        return true;
    } catch (Exception $e) {
        error_log("Activity log error: " . $e->getMessage());
        return false;
    }
}

// ==============================================
// دالة حذف موظف (حذف ناعم Soft Delete)
// ==============================================

// ==============================================
// دالة حذف موظف (حذف ناعم Soft Delete) - النسخة المصححة
// ==============================================

function handleDeleteEmployee($employeeId) {
    global $pdo;
    
    // التحقق من الصلاحيات
    if (!canDelete('employees')) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'ليس لديك صلاحية لحذف الموظفين'];
        header('Location: employees.php');
        exit;
    }
    
    // التحقق من وجود الموظف
    $checkStmt = $pdo->prepare("SELECT id, first_name, last_name, employment_status FROM employees WHERE id = ?");
    $checkStmt->execute([$employeeId]);
    $employee = $checkStmt->fetch();
    
    if (!$employee) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'الموظف غير موجود'];
        header('Location: employees.php');
        exit;
    }
    
    // منع حذف المستخدم الحالي (نفسه)
    if ($employeeId == $_SESSION['user_id']) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'لا يمكنك حذف حسابك الخاص'];
        header('Location: employees.php');
        exit;
    }
    
    // منع حذف السوبر أدمن (اختياري)
    $userStmt = $pdo->prepare("SELECT role_id FROM users WHERE employee_id = ?");
    $userStmt->execute([$employeeId]);
    $user = $userStmt->fetch();
    
    if ($user && $user['role_id'] == 1) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'لا يمكن حذف حساب المدير العام'];
        header('Location: employees.php');
        exit;
    }
    
    try {
        $pdo->beginTransaction();
        
        $employeeName = $employee['first_name'] . ' ' . $employee['last_name'];
        
        // نسخة باستخدام المعاملات المسماة (named parameters)
        $stmt = $pdo->prepare("
            UPDATE employees 
            SET deleted_at = NOW(), 
                deleted_by = :deleted_by,
                is_active = 0,
                employment_status = 'INACTIVE',
                updated_by = :updated_by,
                updated_at = NOW()
            WHERE id = :employee_id
        ");

        $stmt->execute([
            ':deleted_by' => $_SESSION['user_id'],
            ':updated_by' => $_SESSION['user_id'],
            ':employee_id' => $employeeId
        ]);
                
        // إذا كان الموظف مرتبط بحساب مستخدم، قم بتعطيل الحساب أيضاً
        $updateUserStmt = $pdo->prepare("
            UPDATE users 
            SET is_active = 0, 
                deleted_at = NOW(),
                deleted_by = ?
            WHERE employee_id = ?
        ");
        $updateUserStmt->execute([
            $_SESSION['user_id'],
            $employeeId
        ]);
        
        // تسجيل النشاط - استخدام logAudit إذا كانت موجودة
        if (function_exists('logAudit')) {
            logAudit($pdo, 'DELETE', 'employees', $employeeId, null, ['deleted' => true]);
        }
        
        // تسجيل في activity_logs
        $logStmt = $pdo->prepare("
            INSERT INTO activity_logs (user_id, action, description, ip_address, user_agent, created_at)
            VALUES (?, ?, ?, ?, ?, NOW())
        ");
        $description = "تم حذف الموظف: $employeeName (ID: $employeeId)";
        $logStmt->execute([
            $_SESSION['user_id'],
            'delete_employee',
            $description,
            $_SERVER['REMOTE_ADDR'] ?? null,
            $_SERVER['HTTP_USER_AGENT'] ?? null
        ]);
        
        $pdo->commit();
        
        $_SESSION['flash_message'] = ['type' => 'success', 'text' => "تم حذف الموظف $employeeName بنجاح"];
        
    } catch (Exception $e) {
        $pdo->rollBack();
        error_log("Error deleting employee: " . $e->getMessage());
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'حدث خطأ أثناء حذف الموظف: '];
    }
    
    header('Location: employees.php');
    exit;
}


?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>إدارة الموظفين - مركز بي للتجميل و طب الاسنان</title>
    <link href="../../assets/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/css/all.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700;800;900&display=swap" rel="stylesheet">

</head>
<body>
    <?php include '../../includes/header.php'; ?>
    
    <div class="container-fluid">
        <div class="dashboard-content mt-4">
            <div class="container-fluid">
                <?php
                // عرض الرسائل
                if (isset($_SESSION['flash_message'])) {
                    $message = $_SESSION['flash_message'];
                    $alertClass = $message['type'] === 'success' ? 'alert-success' : 'alert-danger';
                    echo "<div class='alert {$alertClass} alert-dismissible fade show' role='alert'>
                            <div class='d-flex align-items-center'>
                                <i class='fas fa-" . ($message['type'] === 'success' ? 'check-circle' : 'exclamation-circle') . " me-2'></i>
                                <div>{$message['text']}</div>
                            </div>
                            <button type='button' class='btn-close' data-bs-dismiss='alert'></button>
                          </div>";
                    unset($_SESSION['flash_message']);
                }

                // عرض الصفحات
                switch ($action) {
                    case 'add':
                        showAddForm();
                        break;
                    case 'edit':
                        showEditForm($employeeId);
                        break;
                    case 'view':
                        showEmployeeDetails($employeeId, $tab);
                        break;
                    default:
                        showEmployeesList();
                        break;
                }
                ?>
            </div>
        </div>
    </div>

    <script>
    // دوال JavaScript الموجودة مع إضافات جديدة
    function fetchTelegramChatId(inputId, ev) {
        const btn = ev ? ev.target : event.target;
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';
        fetch('../ai_reminder/get_chat_id.php')
            .then(r => { if (!r.ok) throw new Error('خطأ في الخادم: ' + r.status); return r.text(); })
            .then(text => {
                try { return JSON.parse(text); } 
                catch(e) { throw new Error('استجابة غير صالحة من الخادم'); }
            })
            .then(data => {
                if (data.success && data.chat_id) {
                    document.getElementById(inputId).value = data.chat_id;
                    alert('✅ تم جلب Chat ID: ' + data.chat_id);
                } else {
                    alert('⚠️ ' + (data.message || 'لم يتم العثور على Chat ID. أرسل /start للبوت @ClinicFbot أولاً.'));
                }
            })
            .catch(e => alert('❌ خطأ: ' + e.message))
            .finally(() => {
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-sync"></i>';
            });
    }

    function sendManualReminder(event) {
        event.preventDefault();
        const form = document.getElementById('manualReminderForm');
        const btn = form.querySelector('button[type="submit"]');
        const resultDiv = document.getElementById('reminderResult');
        const formData = new FormData();
        formData.append('employee_id', form.employee_id.value);
        formData.append('date', form.reminder_date.value);

        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> جاري الإرسال...';
        resultDiv.innerHTML = '<span class="text-info">⏳ جاري الإرسال...</span>';

        fetch('../ai_reminder/send_manual.php', {
            method: 'POST',
            body: formData
        })
        .then(r => { if (!r.ok) throw new Error('خطأ في الخادم: ' + r.status); return r.text(); })
        .then(text => {
            try { return JSON.parse(text); }
            catch(e) { throw new Error('استجابة غير صالحة من الخادم'); }
        })
        .then(data => {
            if (data.success) {
                resultDiv.innerHTML = '<span class="text-success">' + data.message + '</span>';
            } else {
                resultDiv.innerHTML = '<span class="text-danger">' + data.message + '</span>';
            }
        })
        .catch(e => {
            resultDiv.innerHTML = '<span class="text-danger">❌ خطأ: ' + e.message + '</span>';
        })
        .finally(() => {
            btn.disabled = false;
            btn.innerHTML = '<i class="fab fa-telegram me-1"></i>إرسال التذكير';
        });
    }

    function confirmDeactivate(employeeId) {
        if (confirm('هل أنت متأكد من إلغاء تفعيل هذا الموظف؟')) {
            window.location.href = 'employees.php?action=update_status&id=' + employeeId + '&employment_status=INACTIVE';
        }
    }

    function confirmActivate(employeeId) {
        if (confirm('هل أنت متأكد من تفعيل هذا الموظف؟')) {
            window.location.href = 'employees.php?action=update_status&id=' + employeeId + '&employment_status=ACTIVE';
        }
    }

    function confirmSuspend(employeeId) {
        if (confirm('هل أنت متأكد من تعليق هذا الموظف؟')) {
            window.location.href = 'employees.php?action=update_status&id=' + employeeId + '&employment_status=SUSPENDED';
        }
    }
    
    function toggleSalaryFields() {
        var salaryType = document.getElementById('salary_type');
        if (!salaryType) return;
        var val = salaryType.value;
        
        var fBase = document.getElementById('base_salary_field');
        var fHourly = document.getElementById('hourly_rate_field');
        var fComm = document.getElementById('commission_rate_field');
        var fCommType = document.getElementById('commission_type_field');
        
        [fBase, fHourly, fComm, fCommType].forEach(function(f) { if (f) f.style.display = 'none'; });
        
        if (val === 'fixed') {
            if (fBase) fBase.style.display = 'block';
        } else if (val === 'hourly') {
            if (fHourly) fHourly.style.display = 'block';
        } else if (val === 'hourly_commission') {
            if (fHourly) fHourly.style.display = 'block';
            if (fComm) fComm.style.display = 'block';
            if (fCommType) fCommType.style.display = 'block';
        }
    }
    
    function togglePaymentFields() {
        const paymentType = document.getElementById('payment_type');
        if (!paymentType) return;
        const paymentTypeValue = paymentType.value;
        const baseSalaryField = document.getElementById('base_salary_field_commission');
        const commissionRateField = document.getElementById('commission_rate_field');
        const targetSpecialtiesField = document.getElementById('target_specialties_field');
        if (baseSalaryField && commissionRateField && targetSpecialtiesField) {
            switch(paymentTypeValue) {
                case 'SALARY_ONLY': baseSalaryField.style.display = 'block'; commissionRateField.style.display = 'none'; targetSpecialtiesField.style.display = 'none'; break;
                case 'COMMISSION_ONLY': baseSalaryField.style.display = 'none'; commissionRateField.style.display = 'block'; targetSpecialtiesField.style.display = 'block'; break;
                case 'SALARY_COMMISSION': baseSalaryField.style.display = 'block'; commissionRateField.style.display = 'block'; targetSpecialtiesField.style.display = 'block'; break;
                default: baseSalaryField.style.display = 'block'; commissionRateField.style.display = 'none'; targetSpecialtiesField.style.display = 'none';
            }
        }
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
        if (val === 'FIXED') return base;
        if (val === 'HOURLY') return hourly * 160;
        if (val === 'PERCENTAGE') return (commRate * target) / 100;
        if (val === 'HOURLY_PLUS_COMMISSION') return (hourly * 160) + ((commRate * target) / 100);
        if (val === 'FIXED_PERCENTAGE') return base + ((commRate * target) / 100);
        return 0;
    }
    function calculateAll() {
        var total = 0;
        document.querySelectorAll('.dept-card').forEach(function(card) {
            var s = calcDeptSalary(card);
            total += s;
            var prev = card.querySelector('.dept-salary-preview');
            if (prev) prev.textContent = formatCurrency(s);
        });
        var preview = document.getElementById('preview_amount');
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
    
    function previewProfilePhoto(input) {
        if (input.files && input.files[0]) {
            var reader = new FileReader();
            reader.onload = function(e) {
                var preview = document.getElementById('profile_photo_preview');
                if (preview) {
                    preview.src = e.target.result;
                    preview.style.display = 'block';
                }
            };
            reader.readAsDataURL(input.files[0]);
        }
    }
    
    function showTab(tabName) {
        var url = new URL(window.location.href);
        url.searchParams.set('tab', tabName);
        if (tabName !== 'work_hours') {
            url.searchParams.delete('from_date');
            url.searchParams.delete('to_date');
        }
        window.location.href = url.toString();
    }
 
    // دالة تأكيد الحذف
    function confirmDelete(employeeId, employeeName) {
    Swal.fire({
        title: 'هل أنت متأكد؟',
        html: `هل تريد حذف الموظف <strong>${employeeName}</strong>؟<br><br>
               <span class="text-danger">تنبيه: هذا الإجراء لا يمكن التراجع عنه، وسيتم تعطيل حساب المستخدم المرتبط أيضاً.</span>`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        cancelButtonColor: '#3085d6',
        confirmButtonText: 'نعم، احذف',
        cancelButtonText: 'إلغاء'
    }).then((result) => {
        if (result.isConfirmed) {
            window.location.href = 'employees.php?action=delete&id=' + employeeId;
        }
    });
}

function deleteEntity(type, id, name) {
    if (!confirm('هل أنت متأكد من حذف (' + name + ') نهائياً؟\n\nسيتم حذف جميع السجلات المرتبطة.\nلا يمكن التراجع عن هذا الإجراء!')) return;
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
    
    function filterDeviceUsers(query) {
        const sel = document.getElementById('device_user_id');
        if (!sel) return;
        for (let i = 0; i < sel.options.length; i++) {
            const opt = sel.options[i];
            const text = opt.text + ' ' + opt.value;
            opt.style.display = text.includes(query) ? '' : 'none';
        }
    }

    function loadDeviceUsers(deviceId) {
        const status = document.getElementById('deviceUsersStatus');
        const sel = document.getElementById('device_user_id');
        const btn = document.getElementById('loadUsersBtn');
        const search = document.getElementById('deviceUserSearch');
        if (!deviceId) { status.textContent = ''; if (sel) { sel.innerHTML = '<option value="">-- اختر مستخدم --</option>'; } return; }
        status.textContent = 'جاري الاتصال بالجهاز...';
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';
        if (sel) sel.innerHTML = '<option value="">جاري التحميل...</option>';
        if (search) search.value = '';
        fetch('ajax/get_device_users.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: 'device_id=' + encodeURIComponent(deviceId)
        })
        .then(r => r.json())
        .then(data => {
            if (data.success && data.users) {
                const currentVal = sel.dataset.currentValue || '';
                let html = '<option value="">-- اختر مستخدم --</option>';
                data.users.forEach(function(u) {
                    const uid = u.user_id || String(u.uid);
                    const label = uid + ' - ' + u.name + (u.already_assigned ? ' (مستخدم)' : '');
                    const selected = uid === currentVal || String(u.uid) === currentVal ? ' selected' : '';
                    html += '<option value="' + uid + '"' + selected + ' data-label="' + label.replace(/"/g, '&quot;') + '">' + label + '</option>';
                });
                sel.innerHTML = html;
                sel.classList.remove('border-danger', 'border-success');
                sel.classList.add(currentVal ? 'border-success' : 'border-danger');
                status.textContent = data.count + ' مستخدم من ' + data.device;
            } else {
                sel.innerHTML = '<option value="">-- لا يوجد مستخدمين --</option>';
                status.textContent = data.message || 'فشل الاتصال';
            }
        })
        .catch(e => {
            sel.innerHTML = '<option value="">-- خطأ في الاتصال --</option>';
            status.textContent = 'خطأ: ' + e.message;
        })
        .finally(() => {
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-sync"></i>';
        });
    }

    function updateDeviceUserIdStyle() {
        const sel = document.getElementById('device_user_id');
        if (sel) {
            const val = sel.dataset.currentValue || sel.value || '';
            sel.classList.remove('border-danger', 'border-success');
            sel.classList.add(val ? 'border-success' : 'border-danger');
        }
    }

    document.addEventListener('DOMContentLoaded', function() {
        toggleSalaryFields();
        togglePaymentFields();
        updateDeviceUserIdStyle();
        
        const paymentTypeSelect = document.getElementById('payment_type');
        if (paymentTypeSelect) {
            paymentTypeSelect.addEventListener('change', togglePaymentFields);
        }
        
        const salaryTypeSelect = document.getElementById('salary_type');
        if (salaryTypeSelect) {
            salaryTypeSelect.addEventListener('change', toggleSalaryFields);
        }

        const devSelect = document.getElementById('device_id');
        if (devSelect) {
            devSelect.addEventListener('change', function() { loadDeviceUsers(this.value); });
        }

        const duiSelect = document.getElementById('device_user_id');
        if (duiSelect) {
            duiSelect.addEventListener('change', function() {
                this.dataset.currentValue = this.value;
                updateDeviceUserIdStyle();
            });
        }
        
        const profilePhotoInput = document.getElementById('profile_photo');
        if (profilePhotoInput) {
            profilePhotoInput.addEventListener('change', function() {
                previewProfilePhoto(this);
            });
        }

        // Work hours modal - auto calculate total from check_in/check_out
        function calcWorkHours() {
            const ci = document.getElementById('wh_check_in').value;
            const co = document.getElementById('wh_check_out').value;
            if (ci && co) {
                const [h1, m1] = ci.split(':').map(Number);
                const [h2, m2] = co.split(':').map(Number);
                const diff = (h2 * 60 + m2) - (h1 * 60 + m1);
                if (diff > 0) {
                    document.getElementById('wh_total_hours').value = (diff / 60).toFixed(2);
                }
            }
        }
        const whCi = document.getElementById('wh_check_in');
        const whCo = document.getElementById('wh_check_out');
        if (whCi) whCi.addEventListener('change', calcWorkHours);
        if (whCo) whCo.addEventListener('change', calcWorkHours);

        // Edit work hours - populate modal
        document.querySelectorAll('.edit-work-hours').forEach(function(btn) {
            btn.addEventListener('click', function() {
                document.getElementById('wh_edit_id').value = this.dataset.id;
                document.getElementById('wh_work_date').value = this.dataset.work_date;
                document.getElementById('wh_check_in').value = this.dataset.check_in;
                document.getElementById('wh_check_out').value = this.dataset.check_out;
                document.getElementById('wh_total_hours').value = this.dataset.total_hours;
                document.getElementById('wh_overtime_hours').value = this.dataset.overtime_hours;
                document.getElementById('wh_status').value = this.dataset.status;
                document.getElementById('whModalTitle').innerHTML = '<i class=\"fas fa-edit\"></i> تعديل سجل حضور';
                new bootstrap.Modal(document.getElementById('workHoursModal')).show();
            });
        });

        // Reset modal on open for new records
        document.getElementById('workHoursModal')?.addEventListener('show.bs.modal', function(e) {
            if (document.getElementById('wh_edit_id').value === '0') {
                document.getElementById('whModalTitle').innerHTML = '<i class=\"fas fa-clock\"></i> إضافة سجل حضور';
                document.getElementById('wh_work_date').value = new Date().toISOString().split('T')[0];
            }
        });
    });
    </script>
</body>
</html>

<?php
// ==============================================
// دوال العرض
// ==============================================

function showEmployeesList() {
    global $pdo, $isEmployeeManager, $myEmployeeId;
    
    // البحث والتصفية
    $search = $_GET['search'] ?? '';
    $status = $_GET['status'] ?? '';
    $department = $_GET['department'] ?? '';
    $employeeType = $_GET['employee_type'] ?? '';
    
    $whereConditions = ["1=1"];
    $params = [];

    // موظف عادي: يرى سجله فقط
    if (!$isEmployeeManager && $myEmployeeId > 0) {
        $whereConditions[] = "e.id = ?";
        $params[] = $myEmployeeId;
    } elseif (!$isEmployeeManager) {
        $whereConditions[] = "1=0";
    }
    
    if (!empty($search)) {
        $whereConditions[] = "(e.first_name LIKE ? OR e.last_name LIKE ? OR e.employee_number LIKE ? OR e.employee_code LIKE ? OR e.national_id LIKE ? OR e.full_name_ar LIKE ?)";
        $searchTerm = "%$search%";
        $params = array_merge($params, [$searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm]);
    }
    
    if (!empty($status)) {
        $whereConditions[] = "e.employment_status = ?";
        $params[] = $status;
    }
    
    if (!empty($department)) {
        $whereConditions[] = "e.department_id = ?";
        $params[] = $department;
    }
    
    if (!empty($employeeType)) {
        $whereConditions[] = "e.employee_type = ?";
        $params[] = $employeeType;
    }
    
    $whereClause = 'WHERE ' . implode(' AND ', $whereConditions);
    
    $sql = "
        SELECT e.*, d.department_name 
        FROM employees e 
        LEFT JOIN departments d ON e.department_id = d.id 
        $whereClause 
        ORDER BY CONCAT(e.first_name, ' ', e.last_name) COLLATE utf8mb4_unicode_ci ASC, e.id ASC
    ";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $employees = $stmt->fetchAll();
    
    // الحصول على قائمة الأقسام للتصفية
    $departmentsStmt = $pdo->prepare("SELECT id, department_name FROM departments WHERE is_active = 1 ORDER BY department_name");
    $departmentsStmt->execute();
    $allDepartments = $departmentsStmt->fetchAll();
    
    // إحصائيات الموظفين
    $statsSql = "
        SELECT 
            COUNT(*) as total,
            SUM(CASE WHEN employment_status = 'ACTIVE' THEN 1 ELSE 0 END) as active,
            SUM(CASE WHEN employment_status = 'INACTIVE' THEN 1 ELSE 0 END) as inactive,
            SUM(CASE WHEN employment_status = 'SUSPENDED' THEN 1 ELSE 0 END) as suspended,
            SUM(CASE WHEN employee_type = 'DOCTOR' THEN 1 ELSE 0 END) as doctors
        FROM employees
    ";
    if (!$isEmployeeManager && $myEmployeeId > 0) {
        $statsSql .= " WHERE id = ?";
        $statsStmt = $pdo->prepare($statsSql);
        $statsStmt->execute([$myEmployeeId]);
    } elseif (!$isEmployeeManager) {
        $statsStmt = $pdo->prepare($statsSql . " WHERE 1=0");
        $statsStmt->execute();
    } else {
        $statsStmt = $pdo->prepare($statsSql);
        $statsStmt->execute();
    }
    $stats = $statsStmt->fetch();
    ?>
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="fas fa-users me-2"></i>إدارة الموظفين</h2>
                <p class="mb-0 small">عرض وإدارة بيانات الموظفين في المركز الطبي</p>
            </div>
            <div class="d-flex gap-2">
                <?php if (canAdd('employees')): ?>
                <a href="employees.php?action=add" class="btn btn-light"><i class="fas fa-plus me-2"></i>إضافة موظف جديد</a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- إحصائيات سريعة -->
    <div class="stats-grid mb-4">
        <div class="stat-card">
            <div class="stat-icon"><i class="fas fa-users"></i></div>
            <div class="stat-value"><?php echo $stats['total']; ?></div>
            <div class="stat-label">إجمالي الموظفين</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon"><i class="fas fa-user-check"></i></div>
            <div class="stat-value"><?php echo $stats['active']; ?></div>
            <div class="stat-label">موظفين نشطين</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon"><i class="fas fa-user-md"></i></div>
            <div class="stat-value"><?php echo $stats['doctors']; ?></div>
            <div class="stat-label">أطباء</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon"><i class="fas fa-user-slash"></i></div>
            <div class="stat-value"><?php echo $stats['suspended']; ?></div>
            <div class="stat-label">موظفين موقوفين</div>
        </div>
    </div>

    <!-- شريط البحث والتصفية -->
    <div class="filter-card fade-in-up no-print">
        <form method="GET" action="?">
            <div class="filter-group">
                <div class="filter-item">
                    <label class="filter-label"><i class="fas fa-search"></i> بحث</label>
                    <input type="text" class="filter-input" name="search" placeholder="بحث باسم الموظف أو الرقم..." value="<?php echo htmlspecialchars($search); ?>">
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="fas fa-building"></i> القسم</label>
                    <select name="department" class="filter-input">
                        <option value="">جميع الأقسام</option>
                        <?php foreach ($allDepartments as $dept): ?>
                            <option value="<?php echo $dept['id']; ?>" <?php echo $department == $dept['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($dept['department_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="fas fa-user-tag"></i> النوع</label>
                    <select name="employee_type" class="filter-input">
                        <option value="">جميع الأنواع</option>
                        <option value="DOCTOR" <?php echo $employeeType === 'DOCTOR' ? 'selected' : ''; ?>>طبيب</option>
                        <option value="NURSE" <?php echo $employeeType === 'NURSE' ? 'selected' : ''; ?>>ممرض</option>
                        <option value="ADMIN" <?php echo $employeeType === 'ADMIN' ? 'selected' : ''; ?>>إداري</option>
                        <option value="RECEPTIONIST" <?php echo $employeeType === 'RECEPTIONIST' ? 'selected' : ''; ?>>استقبال</option>
                        <option value="TECHNICIAN" <?php echo $employeeType === 'TECHNICIAN' ? 'selected' : ''; ?>>فني</option>
                    </select>
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="fas fa-toggle-on"></i> الحالة</label>
                    <select name="status" class="filter-input">
                        <option value="">جميع الحالات</option>
                        <option value="ACTIVE" <?php echo $status === 'ACTIVE' ? 'selected' : ''; ?>>نشط</option>
                        <option value="INACTIVE" <?php echo $status === 'INACTIVE' ? 'selected' : ''; ?>>غير نشط</option>
                        <option value="SUSPENDED" <?php echo $status === 'SUSPENDED' ? 'selected' : ''; ?>>موقوف</option>
                    </select>
                </div>
                <div class="filter-item" style="flex:0 0 auto;align-self:end;">
                    <button type="submit" class="btn btn-light" style="width:100%;padding:.5rem 1rem;">
                        <i class="fas fa-search"></i> بحث
                    </button>
                </div>
            </div>
        </form>
    </div>

    <!-- Employee Cards Grid -->
    <div class="role-grid">
        <?php if (empty($employees)): ?>
            <div class="empty-state fade-in-up">
                <i class="fas fa-users-slash"></i>
                <h4>لا يوجد موظفين</h4>
                <p class="text-muted small">لم يتم إضافة أي موظفين بعد</p>
                <?php if (canAdd('employees')): ?>
                <a href="employees.php?action=add" class="btn btn-light"><i class="fas fa-plus me-2"></i>إضافة موظف</a>
                <?php endif; ?>
            </div>
        <?php else: ?>
                <?php $empIdx = 0; foreach ($employees as $employee): $empIdx++;
                    $typeBadge2 = [
                        'DOCTOR' => 'system-badge active',
                        'NURSE' => 'system-badge info',
                        'ADMIN' => 'system-badge info',
                        'RECEPTIONIST' => 'system-badge pending',
                        'TECHNICIAN' => 'system-badge disabled',
                        'ACCOUNTANT' => 'system-badge info'
                    ];
                    $typeText2 = [
                        'DOCTOR' => 'طبيب',
                        'NURSE' => 'ممرض',
                        'ADMIN' => 'إداري',
                        'RECEPTIONIST' => 'استقبال',
                        'TECHNICIAN' => 'فني',
                        'ACCOUNTANT' => 'محاسب'
                    ];
                    $statusBadge2 = [
                        'ACTIVE' => 'system-badge active',
                        'INACTIVE' => 'system-badge inactive',
                        'SUSPENDED' => 'system-badge pending'
                    ];
                    $statusText2 = [
                        'ACTIVE' => 'نشط',
                        'INACTIVE' => 'غير نشط',
                        'SUSPENDED' => 'موقوف'
                    ];
                ?>
                <div class="role-card card-item fade-in-up" style="animation-delay: <?php echo $empIdx * 0.04; ?>s">
                    <div class="role-card-header card-item-header">
                        <div class="d-flex align-items-center gap-3">
                            <div class="role-icon-box card-icon-box" style="border-radius: 50%; overflow: hidden;">
                            <?php $empPhotoUrl = (!empty($employee['profile_photo']) && file_exists(__DIR__ . '/../../uploads/employees/' . $employee['profile_photo'])) ? BASE_URL . '/uploads/employees/' . rawurlencode($employee['profile_photo']) : null; ?>
                            <?php if ($empPhotoUrl): ?>
                                <img src="<?php echo $empPhotoUrl; ?>" 
                                     style="width: 100%; height: 100%; object-fit: cover;" 
                                     alt="صورة الموظف">
                                <?php else: ?>
                                    <?php 
                                    $firstChar = mb_substr($employee['first_name'] ?? '?', 0, 1);
                                    $lastChar = mb_substr($employee['last_name'] ?? '?', 0, 1);
                                    echo '<i class="bi bi-person-fill"></i>';
                                    ?>
                                <?php endif; ?>
                            </div>
                            <div style="min-width:0">
                                <div class="emp-name-2"><?php echo htmlspecialchars(($employee['first_name'] ?? '') . ' ' . ($employee['last_name'] ?? '')); ?></div>
                                <div class="emp-number-2"><?php echo htmlspecialchars($employee['employee_number'] ?? ''); ?></div>
                            </div>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <span class="<?php echo $statusBadge2[$employee['employment_status']] ?? 'system-badge disabled'; ?>">
                                <?php echo $statusText2[$employee['employment_status']] ?? $employee['employment_status']; ?>
                            </span>
                            <?php if (!empty($employee['telegram_chat_id'])): ?>
                                <span class="system-badge active" title="مشترك في نظام المراسلة"><i class="fab fa-telegram"></i></span>
                            <?php else: ?>
                                <span class="system-badge inactive" title="غير مشترك - أرسل /start للبوت @ClinicFbot"><i class="fab fa-telegram"></i></span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="role-card-body card-item-body">
                        <div class="emp-info-row-2">
                            <i class="fas fa-building"></i>
                            <span><?php echo htmlspecialchars($employee['department_name'] ?? '---'); ?></span>
                        </div>
                        <div class="emp-info-row-2">
                            <i class="fas fa-user-tag"></i>
                            <span class="<?php echo $typeBadge2[$employee['employee_type']] ?? 'system-badge disabled'; ?>">
                                <?php echo $typeText2[$employee['employee_type']] ?? $employee['employee_type']; ?>
                            </span>
                        </div>
                        <?php if (!empty($employee['job_title_ar'])): ?>
                        <div class="emp-info-row-2">
                            <i class="fas fa-briefcase"></i>
                            <span><?php echo htmlspecialchars($employee['job_title_ar']); ?></span>
                        </div>
                        <?php endif; ?>
                        <?php if (!empty($employee['phone'])): ?>
                        <div class="emp-info-row-2">
                            <i class="fas fa-phone"></i>
                            <span dir="ltr"><?php echo htmlspecialchars($employee['phone']); ?></span>
                        </div>
                        <?php endif; ?>
                    </div>
                    <div class="role-actions card-item-footer">
                        <a href="employees.php?action=view&id=<?php echo $employee['id']; ?>" class="action-btn view-btn card-action info"><i class="fas fa-eye"></i><span>عرض</span></a>
                        <?php if (canEdit('employees')): ?>
                        <a href="employees.php?action=edit&id=<?php echo $employee['id']; ?>" class="action-btn edit-btn card-action warning"><i class="fas fa-edit"></i><span>تعديل</span></a>
                        <?php endif; ?>
                        <?php if (canDelete('employees')): ?>
                        <button onclick="deleteEntity('employee', <?php echo $employee['id']; ?>, '<?php echo addslashes($employee['first_name'] . ' ' . $employee['last_name']); ?>')" class="action-btn delete-btn card-action danger"><i class="fas fa-trash-alt"></i><span>حذف</span></button>
                        <?php endif; ?>
                        <?php if ($employee['employment_status'] == 'ACTIVE' && canEdit('employees')): ?>
                        <button onclick="confirmDeactivate(<?php echo $employee['id']; ?>)" class="action-btn"><i class="fas fa-user-times"></i><span>إلغاء</span></button>
                        <button onclick="confirmSuspend(<?php echo $employee['id']; ?>)" class="action-btn"><i class="fas fa-user-slash"></i><span>تعليق</span></button>
                        <?php endif; ?>
                        <?php if ($employee['employment_status'] == 'INACTIVE' && canEdit('employees')): ?>
                        <button onclick="confirmActivate(<?php echo $employee['id']; ?>)" class="action-btn"><i class="fas fa-user-check"></i><span>تفعيل</span></button>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
        <?php endif; ?>
    </div>
    <script>
    // توزيع أزرار الإجراءات: 3 كحد أقصى في السطر، وبعرض متساوٍ لكل الأزرار
    (function() {
        document.querySelectorAll('.role-actions.card-item-footer:not(.invoice-actions)').forEach(function(el) {
            var items = Array.prototype.filter.call(el.children, function(c) {
                return c.tagName === 'A' || c.tagName === 'BUTTON' || c.tagName === 'FORM';
            });
            var cols = Math.min(items.length || 1, 3);
            el.style.gridTemplateColumns = 'repeat(' + cols + ', minmax(0, 1fr))';
        });
    })();
    </script>
    <?php
}

function showEmployeeDetails($employeeId, $activeTab = 'basic') {
    global $pdo, $typeText, $employmentTypeText, $deductionTypes, $statusClass, $statusText, $attStatus, $isEmployeeManager, $myEmployeeId;
    if (!$isEmployeeManager && (int)$employeeId !== $myEmployeeId) {
        echo '<div class="alert alert-danger">ليس لديك صلاحية لعرض هذا الموظف</div>';
        return;
    }
    
    // الحصول على بيانات الموظف الأساسية
    $stmt = $pdo->prepare("
        SELECT e.*, d.department_name 
        FROM employees e 
        LEFT JOIN departments d ON e.department_id = d.id 
        WHERE e.id = ?
    ");
    $stmt->execute([$employeeId]);
    $employee = $stmt->fetch();
    
    if (!$employee) {
        echo '<div class="alert alert-danger">الموظف غير موجود</div>';
        return;
    }
    
    // جلب جميع البيانات المرتبطة (استعلامات محددة الأعمدة لتحسين الأداء)
    $allowancesStmt = $pdo->prepare("SELECT id, employee_id, allowance_type, amount, currency, effective_from, effective_to FROM employee_allowances WHERE employee_id = ? ORDER BY effective_from DESC");
    $allowancesStmt->execute([$employeeId]);
    $allowancesList = $allowancesStmt->fetchAll();
    
    $attendanceSettingsStmt = $pdo->prepare("SELECT id, employee_id, default_shift_id, late_grace_minutes, early_leave_grace_minutes, auto_approve_overtime, max_overtime_per_day, require_break, break_duration, effective_from, effective_to, enable_attendance_tracking, monthly_working_hours, overtime_rate, overtime_hourly_rate, late_penalty_per_hour, monthly_permission_hours FROM employee_attendance_settings WHERE employee_id = ? AND is_active = 1");
    $attendanceSettingsStmt->execute([$employeeId]);
    $attendanceSettings = $attendanceSettingsStmt->fetch();
    
    $bonusesStmt = $pdo->prepare("SELECT id, employee_id, bonus_type, amount, bonus_date, status, notes FROM employee_bonuses WHERE employee_id = ? ORDER BY bonus_date DESC");
    $bonusesStmt->execute([$employeeId]);
    $bonusesList = $bonusesStmt->fetchAll();
    
    $contractsStmt = $pdo->prepare("SELECT id, employee_id, contract_code, contract_type, start_date, end_date, monthly_salary, hourly_rate, currency, is_current FROM employee_contracts WHERE employee_id = ? ORDER BY start_date DESC");
    $contractsStmt->execute([$employeeId]);
    $contractsList = $contractsStmt->fetchAll();
    
    $deductionsStmt = $pdo->prepare("SELECT id, employee_id, deduction_type, amount, deduction_date, status, reason FROM employee_deductions WHERE employee_id = ? ORDER BY deduction_date DESC");
    $deductionsStmt->execute([$employeeId]);
    $deductionsList = $deductionsStmt->fetchAll();
    
    $leaveBalanceStmt = $pdo->prepare("SELECT id, employee_id, leave_type, total_days, used_days, remaining_days, year FROM employee_leave_balance WHERE employee_id = ? ORDER BY year DESC");
    $leaveBalanceStmt->execute([$employeeId]);
    $leaveBalanceList = $leaveBalanceStmt->fetchAll();
    
    $leaveRequestsStmt = $pdo->prepare("SELECT id, employee_id, leave_type, start_date, end_date, status, reason FROM employee_leave_requests WHERE employee_id = ? ORDER BY created_at DESC");
    $leaveRequestsStmt->execute([$employeeId]);
    $leaveRequestsList = $leaveRequestsStmt->fetchAll();
    
    $loansStmt = $pdo->prepare("SELECT id, employee_id, loan_type, amount, paid_amount, remaining_amount, status, request_date FROM employee_loans WHERE employee_id = ? ORDER BY request_date DESC");
    $loansStmt->execute([$employeeId]);
    $loansList = $loansStmt->fetchAll();
    
    $loanInstallmentsStmt = $pdo->prepare("
        SELECT eli.id, eli.loan_id, eli.installment_number, eli.amount as installment_amount, eli.due_date, eli.paid_date, eli.status, el.loan_type, el.amount as total_amount 
        FROM employee_loan_installments eli 
        JOIN employee_loans el ON eli.loan_id = el.id 
        WHERE el.employee_id = ? 
        ORDER BY eli.due_date DESC
    ");
    $loanInstallmentsStmt->execute([$employeeId]);
    $loanInstallmentsList = $loanInstallmentsStmt->fetchAll();
    
    $salarySettingsStmt = $pdo->prepare("SELECT id, employee_id, base_salary, hourly_rate, commission_rate, commission_type, performance_bonus, target_revenue, effective_from FROM employee_salaries WHERE employee_id = ? AND is_active = 1 ORDER BY effective_from DESC");
    $salarySettingsStmt->execute([$employeeId]);
    $salarySettingsList = $salarySettingsStmt->fetchAll();
    
    $whFromDate = $_GET['from_date'] ?? date('Y-m-01');
    $whToDate = $_GET['to_date'] ?? date('Y-m-t');
    $workHoursStmt = $pdo->prepare("
        SELECT id, employee_id, work_date, check_in, check_out, total_hours, overtime_hours, status FROM attachments WHERE source_type='WORK_HOURS' 
        AND employee_id = ? AND work_date BETWEEN ? AND ?
        ORDER BY work_date DESC
    ");
    $workHoursStmt->execute([$employeeId, $whFromDate, $whToDate]);
    $workHoursList = $workHoursStmt->fetchAll();
    
    // حساب إجماليات
    $totalDeductions = array_sum(array_map(function($d) { return $d['amount']; },
        array_filter($deductionsList, function($d) { return in_array($d['status'] ?? '', ['approved', 'paid']); })
    ));
    
    $totalBonuses = array_sum(array_map(function($b) { return $b['amount']; },
        array_filter($bonusesList, function($b) { return in_array($b['status'] ?? '', ['approved', 'paid']); })
    ));
    
    $totalLoans = array_sum(array_column($loansList, 'amount'));
    $remainingLoans = array_sum(array_column($loansList, 'remaining_amount'));
    
    $totalWorkHours = array_sum(array_column($workHoursList, 'total_hours'));
    $totalOvertime = array_sum(array_column($workHoursList, 'overtime_hours'));
    ?>
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="fas fa-user me-2"></i>ملف الموظف: <?php echo htmlspecialchars(($employee['first_name'] ?? '') . ' ' . ($employee['last_name'] ?? '')); ?></h2>
                <p class="mb-0 small">عرض تفاصيل ومعلومات الموظف</p>
            </div>
            <div class="d-flex gap-2">
                <a href="employees.php" class="btn btn-light"><i class="fas fa-arrow-right me-2"></i>العودة للقائمة</a>
                <?php if (canEdit('employees')): ?>
                <a href="employees.php?action=edit&id=<?php echo $employeeId; ?>" class="btn btn-light"><i class="fas fa-edit me-2"></i>تعديل</a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- إحصائيات سريعة -->
    <div class="stats-grid">
        <div class="stat-card">
            <i class="fas fa-money-bill-wave stat-icon"></i>
            <div class="stat-value"><?php echo number_format($employee['monthly_salary'] ?? 0, 2); ?></div>
            <div class="stat-label">الراتب الشهري</div>
        </div>
        <div class="stat-card">
            <i class="fas fa-gift stat-icon"></i>
            <div class="stat-value"><?php echo number_format($totalBonuses, 2); ?></div>
            <div class="stat-label">إجمالي المكافآت</div>
        </div>
        <div class="stat-card">
            <i class="fas fa-minus-circle stat-icon"></i>
            <div class="stat-value"><?php echo number_format($totalDeductions, 2); ?></div>
            <div class="stat-label">الخصومات</div>
        </div>
        <div class="stat-card">
            <i class="fas fa-hand-holding-usd stat-icon"></i>
            <div class="stat-value"><?php echo number_format($remainingLoans, 2); ?></div>
            <div class="stat-label">المتبقي من السلف</div>
        </div>
    </div>

    <!-- تبويبات العرض -->
    <ul class="nav nav-tabs mb-3" style="flex-wrap: wrap;">
        <li class="nav-item">
            <a class="nav-link <?php echo $activeTab == 'basic' ? 'active' : ''; ?>" href="#" onclick="showTab('basic'); return false;">
                <i class="fas fa-info-circle"></i> معلومات أساسية
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?php echo $activeTab == 'contracts' ? 'active' : ''; ?>" href="#" onclick="showTab('contracts'); return false;">
                <i class="fas fa-file-contract"></i> العقود
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?php echo $activeTab == 'allowances' ? 'active' : ''; ?>" href="#" onclick="showTab('allowances'); return false;">
                <i class="fas fa-plus-circle"></i> البدلات
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?php echo $activeTab == 'bonuses' ? 'active' : ''; ?>" href="#" onclick="showTab('bonuses'); return false;">
                <i class="fas fa-gift"></i> المكافآت
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?php echo $activeTab == 'deductions' ? 'active' : ''; ?>" href="#" onclick="showTab('deductions'); return false;">
                <i class="fas fa-minus-circle"></i> الخصومات
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?php echo $activeTab == 'loans' ? 'active' : ''; ?>" href="#" onclick="showTab('loans'); return false;">
                <i class="fas fa-hand-holding-usd"></i> السلف
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?php echo $activeTab == 'installments' ? 'active' : ''; ?>" href="#" onclick="showTab('installments'); return false;">
                <i class="fas fa-calendar-week"></i> أقساط السلف
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?php echo $activeTab == 'leaves' ? 'active' : ''; ?>" href="#" onclick="showTab('leaves'); return false;">
                <i class="fas fa-umbrella-beach"></i> الإجازات
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?php echo $activeTab == 'leave_balance' ? 'active' : ''; ?>" href="#" onclick="showTab('leave_balance'); return false;">
                <i class="fas fa-chart-line"></i> رصيد الإجازات
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?php echo $activeTab == 'work_hours' ? 'active' : ''; ?>" href="#" onclick="showTab('work_hours'); return false;">
                <i class="fas fa-clock"></i> ساعات العمل
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?php echo $activeTab == 'attendance_settings' ? 'active' : ''; ?>" href="#" onclick="showTab('attendance_settings'); return false;">
                <i class="fas fa-sliders-h"></i> إعدادات الحضور
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?php echo $activeTab == 'salary_settings' ? 'active' : ''; ?>" href="#" onclick="showTab('salary_settings'); return false;">
                <i class="fas fa-coins"></i> إعدادات الراتب
            </a>
        </li>
    </ul>

    <div class="tab-content">
        <?php if ($activeTab == 'basic'): ?>
        <!-- تبويب المعلومات الأساسية (كما هو موجود سابقاً) -->
        <div class="row">
            <div class="col-md-4">
                <div class="card">
                    <div class="card-body text-center">
                        <div class="employee-avatar mb-3" style="width: 120px; height: 120px; margin: 0 auto;">
                            <?php $empPhotoUrl = (!empty($employee['profile_photo']) && file_exists(__DIR__ . '/../../uploads/employees/' . $employee['profile_photo'])) ? BASE_URL . '/uploads/employees/' . rawurlencode($employee['profile_photo']) : null; ?>
                            <?php if ($empPhotoUrl): ?>
                                <img src="<?php echo $empPhotoUrl; ?>" 
                                     style="width: 100%; height: 100%; object-fit: cover; border-radius: 50%;" alt="صورة الموظف">
                            <?php else: ?>
                                <?php 
                                $firstChar = mb_substr($employee['first_name'] ?? '?', 0, 1);
                                $lastChar = mb_substr($employee['last_name'] ?? '?', 0, 1);
                                echo '<div style="width: 100%; height: 100%; display: flex; align-items: center; justify-content: center; background: var(--primary-gradient); color: white; font-size: 2.5rem; font-weight: bold; border-radius: 50%;">' . $firstChar . $lastChar . '</div>';
                                ?>
                            <?php endif; ?>
                        </div>
                        <h4 class="mb-1"><?php echo htmlspecialchars(($employee['first_name'] ?? '') . ' ' . ($employee['last_name'] ?? '')); ?></h4>
                        <p class="text-muted mb-2"><?php echo htmlspecialchars($employee['job_title_ar'] ?? $employee['job_title'] ?? '---'); ?></p>
                        
                        <?php 
                        $statusBadge = ['ACTIVE' => 'system-badge active', 'INACTIVE' => 'system-badge inactive', 'SUSPENDED' => 'system-badge pending'];
                        $statusTextLocal = ['ACTIVE' => 'نشط', 'INACTIVE' => 'غير نشط', 'SUSPENDED' => 'موقوف'];
                        ?>
                        <span class="<?php echo $statusBadge[$employee['employment_status']] ?? 'system-badge disabled'; ?> mb-3">
                            <?php echo $statusTextLocal[$employee['employment_status']] ?? $employee['employment_status']; ?>
                        </span>
                        
                        <div class="mt-3">
                            <strong class="text-primary"><?php echo htmlspecialchars($employee['employee_number'] ?? ''); ?></strong>
                            <p class="text-muted small">رقم الموظف</p>
                            <?php if (!empty($employee['employee_code'])): ?>
                                <strong class="text-secondary"><?php echo htmlspecialchars($employee['employee_code']); ?></strong>
                                <p class="text-muted small">كود الموظف</p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                
                <div class="card mt-3">
                    <div class="card-header">
                        <h6 class="card-title mb-0">معلومات الاتصال</h6>
                    </div>
                    <div class="card-body">
                        <div class="info-item"><strong>الجوال:</strong> <span><?php echo htmlspecialchars($employee['mobile'] ?? '---'); ?></span></div>
                        <div class="info-item"><strong>الهاتف:</strong> <span><?php echo htmlspecialchars($employee['phone'] ?? '---'); ?></span></div>
                        <div class="info-item"><strong>البريد:</strong> <span><?php echo htmlspecialchars($employee['email'] ?? '---'); ?></span></div>
                        <div class="info-item"><strong>العنوان:</strong> <span><?php echo htmlspecialchars($employee['address'] ?? '---'); ?></span></div>
                        <div class="info-item"><strong>تليجرام:</strong>
                            <span>
                                <?php if (!empty($employee['telegram_chat_id'])): ?>
                                    <span class="system-badge active fs-6 py-2 px-3"><i class="fab fa-telegram me-1"></i>✅ مشترك في نظام المراسلة</span>
                                <?php else: ?>
                                    <span class="system-badge inactive fs-6 py-2 px-3"><i class="fab fa-telegram me-1"></i>❌ غير مشترك - اطلب منه إرسال /start للبوت @ClinicFbot</span>
                                <?php endif; ?>
                            </span>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="col-md-8">
                <div class="card">
                    <div class="card-header">
                        <h6 class="card-title mb-0">المعلومات الشخصية</h6>
                    </div>
                    <div class="card-body">
                        <div class="row">
                            <div class="col-md-6"><strong>الاسم الكامل (عربي):</strong><br><?php echo htmlspecialchars($employee['full_name_ar'] ?? '---'); ?></div>
                            <div class="col-md-6"><strong>الاسم الكامل (إنجليزي):</strong><br><?php echo htmlspecialchars($employee['full_name_en'] ?? '---'); ?></div>
                            <div class="col-md-6"><strong>الرقم الوطني:</strong><br><?php echo htmlspecialchars($employee['national_id'] ?? '---'); ?></div>
                            <div class="col-md-6"><strong>تاريخ الميلاد:</strong><br><?php echo $employee['date_of_birth'] ? date('Y-m-d', strtotime($employee['date_of_birth'])) : '---'; ?></div>
                            <div class="col-md-6"><strong>الجنس:</strong><br><?php echo ($employee['gender'] ?? '') == 'MALE' ? 'ذكر' : (($employee['gender'] ?? '') == 'FEMALE' ? 'أنثى' : '---'); ?></div>
                            <div class="col-md-6"><strong>فصيلة الدم:</strong><br><?php echo htmlspecialchars($employee['blood_type'] ?? '---'); ?></div>
                        </div>
                    </div>
                </div>
                
                <div class="card mt-3">
                    <div class="card-header">
                        <h6 class="card-title mb-0">المعلومات الوظيفية</h6>
                    </div>
                    <div class="card-body">
                        <div class="row">
                            <div class="col-md-6"><strong>القسم:</strong><br><?php echo htmlspecialchars($employee['department_name'] ?? '---'); ?></div>
                            <div class="col-md-6"><strong>نوع الموظف:</strong><br><?php echo $typeText[$employee['employee_type']] ?? $employee['employee_type']; ?></div>
                            <div class="col-md-6"><strong>نوع التوظيف:</strong><br><?php echo $employmentTypeText[$employee['employment_type']] ?? $employee['employment_type']; ?></div>
                            <div class="col-md-6"><strong>تاريخ التعيين:</strong><br><?php echo $employee['hire_date'] ? date('Y-m-d', strtotime($employee['hire_date'])) : '---'; ?></div>
                            <div class="col-md-6"><strong>المسمى الوظيفي (عربي):</strong><br><?php echo htmlspecialchars($employee['job_title_ar'] ?? '---'); ?></div>
                            <div class="col-md-6"><strong>المسمى الوظيفي (إنجليزي):</strong><br><?php echo htmlspecialchars($employee['job_title'] ?? '---'); ?></div>
                        </div>
                    </div>
                </div>
                
                <div class="card mt-3">
                    <div class="card-header">
                        <h6 class="card-title mb-0">معلومات الراتب</h6>
                    </div>
                    <div class="card-body">
                        <div class="row">
                            <div class="col-md-6"><strong>نوع الأجر:</strong><br><?php echo ($employee['salary_type'] ?? 'monthly') == 'monthly' ? 'شهري' : 'ساعي'; ?></div>
                            <?php if (($employee['salary_type'] ?? 'monthly') == 'monthly'): ?>
                            <div class="col-md-6"><strong>الراتب الشهري:</strong><br><?php echo number_format($employee['monthly_salary'] ?? 0, 2); ?> <?php echo $employee['currency'] ?? 'USD'; ?></div>
                            <?php else: ?>
                            <div class="col-md-6"><strong>أجر الساعة:</strong><br><?php echo number_format($employee['hourly_rate'] ?? 0, 2); ?> <?php echo $employee['currency'] ?? 'USD'; ?></div>
                            <?php endif; ?>
                            <div class="col-md-6"><strong>البدلات:</strong><br><?php echo number_format($employee['allowances'] ?? 0, 2); ?> <?php echo $employee['currency'] ?? 'USD'; ?></div>
                            <div class="col-md-6"><strong>بدل النقل:</strong><br><?php echo number_format($employee['transportation'] ?? 0, 2); ?> <?php echo $employee['currency'] ?? 'USD'; ?></div>
                            <div class="col-md-6"><strong>بدل السكن:</strong><br><?php echo number_format($employee['housing'] ?? 0, 2); ?> <?php echo $employee['currency'] ?? 'USD'; ?></div>
                            <div class="col-md-6"><strong>نظام الدفع:</strong><br><?php echo htmlspecialchars($employee['payment_type'] ?? '---'); ?></div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- إرسال تذكير يدوي -->
            <?php if (!empty($employee['telegram_chat_id'])): ?>
            <div class="card mt-3">
                <div class="card-header">
                    <h6 class="card-title mb-0"><i class="fab fa-telegram text-primary me-1"></i>إرسال تذكير مواعيد</h6>
                </div>
                <div class="card-body">
                    <form id="manualReminderForm" method="post">
                        <input type="hidden" name="employee_id" value="<?php echo $employee['id']; ?>">
                        <div class="mb-2">
                            <label class="form-label small">اختر التاريخ</label>
                            <input type="date" class="form-control form-control-sm" name="reminder_date" value="<?php echo date('Y-m-d', strtotime('+1 day')); ?>">
                        </div>
                        <button type="submit" class="btn btn-primary btn-sm w-100" onclick="sendManualReminder(event)">
                            <i class="fab fa-telegram me-1"></i>إرسال التذكير
                        </button>
                    </form>
                    <div id="reminderResult" class="mt-2 small"></div>
                </div>
            </div>
            <?php endif; ?>
        </div>
        
        <?php elseif ($activeTab == 'contracts'): ?>
        <!-- تبويب العقود -->
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h6 class="card-title mb-0">عقود الموظف</h6>
                <?php if (canAdd('employees')): ?>
                <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#addContractModal">
                    <i class="fas fa-plus"></i> إضافة عقد
                </button>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <?php if (empty($contractsList)): ?>
                    <div class="empty-state"><i class="fas fa-file-contract"></i><p>لا توجد عقود مسجلة</p></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-striped">
                            <thead><tr><th>كود العقد</th><th>النوع</th><th>تاريخ البدء</th><th>تاريخ الانتهاء</th><th>الراتب/أجر الساعة</th><th>الحالي</th></tr></thead>
                            <tbody>
                                <?php foreach ($contractsList as $contract): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($contract['contract_code']); ?></td>
                                    <td><?php echo $contract['contract_type'] == 'monthly' ? 'شهري' : 'ساعي'; ?></td>
                                    <td><?php echo date('Y-m-d', strtotime($contract['start_date'])); ?></td>
                                    <td><?php echo $contract['end_date'] ? date('Y-m-d', strtotime($contract['end_date'])) : '---'; ?></td>
                                    <td><?php echo $contract['contract_type'] == 'monthly' ? number_format($contract['monthly_salary'], 2) : number_format($contract['hourly_rate'], 2); ?> <?php echo $contract['currency']; ?></td>
                                    <td><?php echo $contract['is_current'] ? '<span class="system-badge active">نشط</span>' : '<span class="system-badge disabled">منتهي</span>'; ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        
        <?php elseif ($activeTab == 'allowances'): ?>
        <!-- تبويب البدلات -->
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h6 class="card-title mb-0">بدلات الموظف</h6>
                <?php if (canAdd('employees')): ?>
                <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#addAllowanceModal">
                    <i class="fas fa-plus"></i> إضافة بدل
                </button>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <?php if (empty($allowancesList)): ?>
                    <div class="empty-state"><i class="fas fa-plus-circle"></i><p>لا توجد بدلات مسجلة</p></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-striped">
                            <thead><tr><th>نوع البدل</th><th>المبلغ</th><th>العملة</th><th>تاريخ السريان</th><th>تاريخ الانتهاء</th><th>الحالة</th></tr></thead>
                            <tbody>
                                <?php 
                                $allowanceTypeText = [
                                    'housing' => 'بدل سكن', 'transportation' => 'بدل نقل', 'meals' => 'بدل وجبات',
                                    'education' => 'بدل تعليم', 'health' => 'تأمين صحي', 'other' => 'أخرى'
                                ];
                                foreach ($allowancesList as $allowance): ?>
                                <tr>
                                    <td><?php echo $allowanceTypeText[$allowance['allowance_type']] ?? $allowance['allowance_type']; ?></td>
                                    <td><?php echo number_format($allowance['amount'], 2); ?></td>
                                    <td><?php echo $allowance['currency']; ?></td>
                                    <td><?php echo date('Y-m-d', strtotime($allowance['effective_from'])); ?></td>
                                    <td><?php echo $allowance['effective_to'] ? date('Y-m-d', strtotime($allowance['effective_to'])) : '---'; ?></td>
                                    <td><?php echo $allowance['is_active'] ? '<span class="system-badge active">نشط</span>' : '<span class="system-badge disabled">غير نشط</span>'; ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        
        <?php elseif ($activeTab == 'bonuses'): ?>
        <!-- تبويب المكافآت -->
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h6 class="card-title mb-0">مكافآت الموظف</h6>
                <?php if (canAdd('employees')): ?>
                <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#addBonusModal">
                    <i class="fas fa-plus"></i> إضافة مكافأة
                </button>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <?php if (empty($bonusesList)): ?>
                    <div class="empty-state"><i class="fas fa-gift"></i><p>لا توجد مكافآت مسجلة</p></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-striped">
                            <thead><tr><th>النوع</th><th>المبلغ</th><th>التاريخ</th><th>السبب</th><th>الحالة</th></tr></thead>
                            <tbody>
                                <?php 
                                $bonusTypeText = [
                                    'performance' => 'مكافأة أداء', 'holiday' => 'مكافأة عيد', 
                                    'attendance' => 'مكافأة حضور', 'special' => 'مكافأة خاصة', 'other' => 'أخرى'
                                ];
                                foreach ($bonusesList as $bonus): ?>
                                <tr>
                                    <td><?php echo $bonusTypeText[$bonus['bonus_type']] ?? $bonus['bonus_type']; ?></td>
                                    <td><?php echo number_format($bonus['amount'], 2); ?> <?php echo $bonus['currency']; ?></td>
                                    <td><?php echo date('Y-m-d', strtotime($bonus['bonus_date'])); ?></td>
                                    <td><?php echo htmlspecialchars($bonus['reason'] ?? '---'); ?></td>
                                    <td><span class="<?php echo $statusClass[$bonus['status']] ?? 'system-badge disabled'; ?>"><?php echo $statusText[$bonus['status']] ?? $bonus['status']; ?></span></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        
        <?php elseif ($activeTab == 'deductions'): ?>
        <!-- تبويب الخصومات -->
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h6 class="card-title mb-0">خصومات الموظف</h6>
                <?php if (canAdd('employees')): ?>
                <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#addDeductionModal">
                    <i class="fas fa-plus"></i> إضافة خصم
                </button>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <?php if (empty($deductionsList)): ?>
                    <div class="empty-state"><i class="fas fa-minus-circle"></i><p>لا توجد خصومات مسجلة</p></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-striped">
                            <thead><tr><th>نوع الخصم</th><th>المبلغ</th><th>تاريخ الخصم</th><th>السبب</th><th>الحالة</th></tr></thead>
                            <tbody>
                                <?php foreach ($deductionsList as $deduction): ?>
                                <tr>
                                    <td><?php echo $deductionTypes[$deduction['deduction_type']] ?? $deduction['deduction_type']; ?></td>
                                    <td><?php echo number_format($deduction['amount'], 2); ?> <?php echo $deduction['currency'] ?? 'USD'; ?></td>
                                    <td><?php echo date('Y-m-d', strtotime($deduction['deduction_date'])); ?></td>
                                    <td><?php echo htmlspecialchars($deduction['reason'] ?? '---'); ?></td>
                                    <td><span class="<?php echo $statusClass[$deduction['status']] ?? 'system-badge disabled'; ?>"><?php echo $statusText[$deduction['status']] ?? $deduction['status']; ?></span></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        
        <?php elseif ($activeTab == 'loans'): ?>
        <!-- تبويب السلف -->
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h6 class="card-title mb-0">سلف الموظف</h6>
                <?php if (canAdd('employees')): ?>
                <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#addLoanModal">
                    <i class="fas fa-plus"></i> إضافة سلفة
                </button>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <?php if (empty($loansList)): ?>
                    <div class="empty-state"><i class="fas fa-hand-holding-usd"></i><p>لا توجد سلف مسجلة</p></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-striped">
                            <thead><tr><th>النوع</th><th>المبلغ</th><th>تاريخ الطلب</th><th>عدد الأقساط</th><th>قيمة القسط</th><th>المتبقي</th><th>الحالة</th></tr></thead>
                            <tbody>
                                <?php 
                                $loanTypeText = [
                                    'salary_advance' => 'سلفة راتب', 'personal_loan' => 'قرض شخصي',
                                    'emergency' => 'حالة طارئة', 'other' => 'أخرى'
                                ];
                                foreach ($loansList as $loan): ?>
                                <tr>
                                    <td><?php echo $loanTypeText[$loan['loan_type']] ?? $loan['loan_type']; ?></td>
                                    <td><?php echo number_format($loan['amount'], 2); ?> <?php echo $loan['currency']; ?></td>
                                    <td><?php echo date('Y-m-d', strtotime($loan['request_date'])); ?></td>
                                    <td><?php echo $loan['installments_count']; ?></td>
                                    <td><?php echo number_format($loan['installment_amount'], 2); ?></td>
                                    <td><?php echo number_format($loan['remaining_amount'], 2); ?></td>
                                    <td><span class="<?php echo $statusClass[$loan['status']] ?? 'system-badge disabled'; ?>"><?php echo $statusText[$loan['status']] ?? $loan['status']; ?></span></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        
        <?php elseif ($activeTab == 'installments'): ?>
        <!-- تبويب أقساط السلف -->
        <div class="card">
            <div class="card-header">
                <h6 class="card-title mb-0">أقساط السلف</h6>
            </div>
            <div class="card-body">
                <?php if (empty($loanInstallmentsList)): ?>
                    <div class="empty-state"><i class="fas fa-calendar-week"></i><p>لا توجد أقساط مسجلة</p></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-striped">
                            <thead><tr><th>رقم القسط</th><th>نوع السلفة</th><th>المبلغ الإجمالي</th><th>قيمة القسط</th><th>تاريخ الاستحقاق</th><th>تاريخ الدفع</th><th>الحالة</th></tr></thead>
                            <tbody>
                                <?php foreach ($loanInstallmentsList as $installment): ?>
                                <tr>
                                    <td><?php echo $installment['installment_number']; ?></td>
                                    <td><?php echo $loanTypeText[$installment['loan_type']] ?? $installment['loan_type']; ?></td>
                                    <td><?php echo number_format($installment['total_amount'], 2); ?></td>
                                    <td><?php echo number_format($installment['amount'], 2); ?></td>
                                    <td><?php echo date('Y-m-d', strtotime($installment['due_date'])); ?></td>
                                    <td><?php echo $installment['paid_date'] ? date('Y-m-d', strtotime($installment['paid_date'])) : '---'; ?></td>
                                    <td><span class="<?php echo $statusClass[$installment['status']] ?? 'system-badge disabled'; ?>"><?php echo $statusText[$installment['status']] ?? $installment['status']; ?></span></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        
        <?php elseif ($activeTab == 'leaves'): ?>
        <!-- تبويب الإجازات -->
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h6 class="card-title mb-0">طلبات الإجازات</h6>
                <?php if (canAdd('employees')): ?>
                <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#addLeaveRequestModal">
                    <i class="fas fa-plus"></i> إضافة طلب إجازة
                </button>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <?php if (empty($leaveRequestsList)): ?>
                    <div class="empty-state"><i class="fas fa-umbrella-beach"></i><p>لا توجد طلبات إجازة</p></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-striped">
                            <thead><tr><th>نوع الإجازة</th><th>تاريخ البداية</th><th>تاريخ النهاية</th><th>عدد الأيام</th><th>السبب</th><th>الحالة</th></table></thead>
                            <tbody>
                                <?php 
                                $leaveTypeText = [
                                    'annual' => 'إجازة سنوية', 'sick' => 'إجازة مرضية', 'emergency' => 'إجازة طارئة',
                                    'maternity' => 'إجازة أمومة', 'unpaid' => 'إجازة بدون راتب', 'other' => 'أخرى'
                                ];
                                foreach ($leaveRequestsList as $leave): 
                                    $days = (strtotime($leave['end_date']) - strtotime($leave['start_date'])) / (60 * 60 * 24) + 1;
                                ?>
                                <tr>
                                    <td><?php echo $leaveTypeText[$leave['leave_type']] ?? $leave['leave_type']; ?></td>
                                    <td><?php echo date('Y-m-d', strtotime($leave['start_date'])); ?></td>
                                    <td><?php echo date('Y-m-d', strtotime($leave['end_date'])); ?></td>
                                    <td><?php echo $days; ?></td>
                                    <td><?php echo htmlspecialchars($leave['reason'] ?? '---'); ?></td>
                                    <td><span class="<?php echo $statusClass[$leave['status']] ?? 'system-badge disabled'; ?>"><?php echo $statusText[$leave['status']] ?? $leave['status']; ?></span></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        
        <?php elseif ($activeTab == 'leave_balance'): ?>
        <!-- تبويب رصيد الإجازات -->
        <div class="card">
            <div class="card-header">
                <h6 class="card-title mb-0">رصيد الإجازات</h6>
            </div>
            <div class="card-body">
                <?php if (empty($leaveBalanceList)): ?>
                    <div class="empty-state"><i class="fas fa-chart-line"></i><p>لا يوجد رصيد إجازات مسجل</p></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-striped">
                            <thead><tr><th>السنة</th><th>نوع الإجازة</th><th>إجمالي الأيام</th><th>الأيام المستخدمة</th><th>الأيام المتبقية</th></tr></thead>
                            <tbody>
                                <?php foreach ($leaveBalanceList as $balance): ?>
                                <tr>
                                    <td><?php echo $balance['year']; ?></td>
                                    <td><?php echo $leaveTypeText[$balance['leave_type']] ?? $balance['leave_type']; ?></td>
                                    <td><?php echo number_format($balance['total_days'], 1); ?></td>
                                    <td><?php echo number_format($balance['used_days'], 1); ?></td>
                                    <td><?php echo number_format($balance['remaining_days'], 1); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        
        <?php elseif ($activeTab == 'work_hours'): ?>
        <!-- تبويب ساعات العمل -->
        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                <h6 class="card-title mb-0">ساعات العمل</h6>
                <div class="d-flex gap-2 align-items-center">
                    <form method="GET" class="d-flex gap-2 align-items-center flex-wrap">
                        <input type="hidden" name="action" value="view">
                        <input type="hidden" name="id" value="<?php echo $employeeId; ?>">
                        <input type="hidden" name="tab" value="work_hours">
                        <label class="small mb-0">من</label>
                        <input type="date" name="from_date" class="form-control form-control-sm" style="width:140px" value="<?php echo $whFromDate; ?>">
                        <label class="small mb-0">إلى</label>
                        <input type="date" name="to_date" class="form-control form-control-sm" style="width:140px" value="<?php echo $whToDate; ?>">
                        <button type="submit" class="btn btn-sm btn-primary-custom"><i class="fas fa-search"></i> عرض</button>
                    </form>
                    <?php if (canEdit('employees')): ?>
                    <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#workHoursModal">
                        <i class="fas fa-plus"></i> إضافة سجل
                    </button>
                    <?php endif; ?>
                </div>
            </div>
            <div class="card-body">
                <div class="row mb-3">
                    <div class="col-md-4">
                        <div class="alert alert-info">
                            <strong>إجمالي ساعات العمل:</strong> <?php echo number_format($totalWorkHours, 2); ?> ساعة
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="alert alert-warning">
                            <strong>إجمالي الساعات الإضافية:</strong> <?php echo number_format($totalOvertime, 2); ?> ساعة
                        </div>
                    </div>
                </div>
                
                <style>
                .role-card.card-missing { border-right: 4px solid #dc3545; }
                .role-card.card-ok { border-right: 4px solid #28a745; }
                </style>
                
                <?php if (empty($workHoursList)): ?>
                    <div class="empty-state"><i class="fas fa-clock"></i><p>لا توجد ساعات عمل مسجلة في هذه الفترة</p></div>
                <?php else: 
                    $workStatusText = [
                        'PRESENT' => 'حاضر', 'ABSENT' => 'غائب', 'LATE' => 'متأخر',
                        'HALF_DAY' => 'نصف يوم', 'VACATION' => 'إجازة', 'SICK_LEAVE' => 'إجازة مرضية'
                    ];
                    $workStatusBadge = [
                        'PRESENT' => 'system-badge active', 'ABSENT' => 'system-badge inactive', 'LATE' => 'system-badge pending',
                        'HALF_DAY' => 'system-badge info', 'VACATION' => 'system-badge info', 'SICK_LEAVE' => 'system-badge disabled'
                    ];
                ?>
                    <div class="role-grid">
                    <?php foreach ($workHoursList as $wh):
                        $missingAttendance = empty($wh['check_in']) || empty($wh['check_out']);
                    ?>
                    <div class="role-card card-item fade-in-up <?php echo $missingAttendance ? 'card-missing' : 'card-ok'; ?>">
                        <div class="role-card-header card-item-header">
                            <div class="d-flex align-items-center gap-3">
                                <div class="role-icon-box card-icon-box">
                                    <i class="fas fa-calendar-day"></i>
                                </div>
                                <div>
                                    <div class="role-name-text card-title"><?php echo date('Y-m-d', strtotime($wh['work_date'])); ?></div>
                                    <div class="role-key-text card-subtitle"><i class="fas fa-clock ms-1"></i>سجل حضور</div>
                                </div>
                            </div>
                            <span class="<?php echo $workStatusBadge[$wh['status']] ?? 'system-badge disabled'; ?>"><?php echo $workStatusText[$wh['status']] ?? $wh['status']; ?></span>
                        </div>
                        <div class="role-card-body card-item-body">
                            <div class="role-desc card-desc">
                                <i class="fas fa-sign-in-alt ms-1 text-primary"></i>دخول: <strong><?php echo $wh['check_in'] ? formatTime($wh['check_in']) : '<span class="text-danger fw-bold">---</span>'; ?></strong>
                                <span class="mx-2">|</span>
                                <i class="fas fa-sign-out-alt ms-1 text-secondary"></i>خروج: <strong><?php echo $wh['check_out'] ? formatTime($wh['check_out']) : '<span class="text-danger fw-bold">---</span>'; ?></strong>
                            </div>
                            <div class="role-stats card-stats">
                                <span class="role-stat-item card-stat">
                                    <i class="fas fa-hourglass-half text-primary"></i>
                                    <?php echo number_format($wh['total_hours'], 2); ?> ساعة
                                </span>
                                <span class="role-stat-item card-stat">
                                    <i class="fas fa-bolt text-warning"></i>
                                    <?php echo number_format($wh['overtime_hours'], 2); ?> إضافية
                                </span>
                            </div>
                        </div>
                        <?php if (canEdit('employees')): ?>
                        <div class="role-actions card-item-footer">
                            <button class="action-btn card-action edit-work-hours" title="تعديل"
                                data-id="<?php echo $wh['id']; ?>"
                                data-work_date="<?php echo $wh['work_date']; ?>"
                                data-check_in="<?php echo $wh['check_in'] ? date('H:i', strtotime($wh['check_in'])) : ''; ?>"
                                data-check_out="<?php echo $wh['check_out'] ? date('H:i', strtotime($wh['check_out'])) : ''; ?>"
                                data-total_hours="<?php echo $wh['total_hours']; ?>"
                                data-overtime_hours="<?php echo $wh['overtime_hours']; ?>"
                                data-status="<?php echo $wh['status']; ?>">
                                <i class="fas fa-edit"></i> تعديل
                            </button>
                            <form method="POST" style="display:inline" onsubmit="return confirm('حذف هذا السجل؟')">
                                <input type="hidden" name="action" value="delete_work_hours">
                                <input type="hidden" name="employee_id" value="<?php echo $employeeId; ?>">
                                <input type="hidden" name="record_id" value="<?php echo $wh['id']; ?>">
                                <button class="action-btn card-action" type="submit" title="حذف" style="color:#dc3545;">
                                    <i class="fas fa-trash"></i> حذف
                                </button>
                            </form>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Modal إضافة/تعديل ساعات العمل -->
        <div class="modal fade" id="workHoursModal" tabindex="-1">
            <div class="modal-dialog">
                <div class="modal-content">
                    <form method="POST">
                        <input type="hidden" name="action" value="save_work_hours">
                        <input type="hidden" name="edit_id" id="wh_edit_id" value="0">
                        <div class="modal-header">
                            <h5 class="modal-title" id="whModalTitle"><i class="fas fa-clock"></i> إضافة سجل حضور</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body">
                            <div class="mb-3">
                                <label class="form-label">التاريخ <span class="text-danger">*</span></label>
                                <input type="date" name="work_date" id="wh_work_date" class="form-control" required>
                            </div>
                            <div class="row mb-3">
                                <div class="col-6">
                                    <label class="form-label">وقت الدخول</label>
                                    <input type="time" name="check_in" id="wh_check_in" class="form-control">
                                </div>
                                <div class="col-6">
                                    <label class="form-label">وقت الخروج</label>
                                    <input type="time" name="check_out" id="wh_check_out" class="form-control">
                                </div>
                            </div>
                            <div class="row mb-3">
                                <div class="col-6">
                                    <label class="form-label">إجمالي الساعات</label>
                                    <input type="number" name="total_hours" id="wh_total_hours" class="form-control" step="0.01" min="0">
                                </div>
                                <div class="col-6">
                                    <label class="form-label">الساعات الإضافية</label>
                                    <input type="number" name="overtime_hours" id="wh_overtime_hours" class="form-control" step="0.01" min="0">
                                </div>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">الحالة</label>
                                <select name="status" id="wh_status" class="form-select">
                                    <option value="PRESENT">حاضر</option>
                                    <option value="LATE">متأخر</option>
                                    <option value="HALF_DAY">نصف يوم</option>
                                    <option value="ABSENT">غائب</option>
                                    <option value="VACATION">إجازة</option>
                                    <option value="SICK_LEAVE">مرضية</option>
                                </select>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                            <button type="submit" class="btn btn-primary">حفظ</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        
        <?php elseif ($activeTab == 'attendance_settings'): ?>
        <!-- تبويب إعدادات الحضور -->
        <?php
        $as = $attendanceSettings ?: [];
        $isDoctor = ($employee['employee_type'] ?? '') === 'DOCTOR';
        $disabledAttr = $isDoctor ? 'disabled' : '';
        $trackingMsg = $isDoctor ? '<div class="alert alert-info mb-3"><i class="fas fa-info-circle"></i> إعدادات الحضور غير مفعلة للأطباء. يتم احتساب الرواتب بناءً على العمولات فقط.</div>' : '';
        ?>
        <!-- Shift info -->
        <?php
        $shiftInfo = null;
        if (!$isDoctor) {
            require_once __DIR__ . '/../../includes/shift_helper.php';
            $shiftInfo = getEmployeeShift($pdo, $employeeId, date('Y-m-d'));
            // Also get weekly pattern
            $patternStmt = $pdo->prepare("
                SELECT p.day_of_week, s.shift_name_ar, s.start_time, s.end_time, s.color, s.overnight
                FROM employee_shift_patterns p
                JOIN shifts s ON p.shift_id = s.id
                WHERE p.employee_id = ? AND (p.effective_to IS NULL OR p.effective_to >= CURDATE())
                ORDER BY p.day_of_week
            ");
            $patternStmt->execute([$employeeId]);
            $weeklyPattern = $patternStmt->fetchAll(PDO::FETCH_ASSOC);
        }
        ?>
        <?php if (!$isDoctor): ?>
        <div class="form-card role-card card-item mb-4 fade-in-up">
            <div class="card-item-header">
                <h6 class="mb-0"><i class="fas fa-clock ms-1"></i>الوردية الحالية</h6>
                <a href="../shifts/shifts.php?action=patterns&emp_id=<?php echo $employeeId; ?>" class="btn btn-sm btn-outline-primary">إدارة الورديات</a>
            </div>
            <div class="card-item-body">
                <?php if ($shiftInfo): ?>
                <div class="d-flex align-items-center gap-3 flex-wrap">
                    <span class="badge" style="background:<?php echo $shiftInfo['color'] ?? '#6c757d'; ?>; color:#fff; font-size:14px; padding:6px 14px;">
                        <?php echo htmlspecialchars($shiftInfo['shift_name_ar']); ?>
                    </span>
                    <span><i class="fas fa-sun"></i> <?php echo $shiftInfo['start_time']; ?></span>
                    <span><i class="fas fa-arrow-left"></i></span>
                    <span><i class="fas fa-moon"></i> <?php echo $shiftInfo['end_time']; ?></span>
                    <?php if ($shiftInfo['overnight']): ?>
                    <span class="badge bg-dark">ليلة</span>
                    <?php endif; ?>
                </div>
                <?php if (!empty($weeklyPattern)): ?>
                <hr>
                <div class="d-flex gap-2 flex-wrap">
                    <?php $dayNames = ['الأحد','الإثنين','الثلاثاء','الأربعاء','الخميس','الجمعة','السبت']; ?>
                    <?php foreach ($weeklyPattern as $p): ?>
                    <span class="badge" style="background:<?php echo $p['color'] ?? '#6c757d'; ?>; color:#fff">
                        <?php echo $dayNames[$p['day_of_week']] ?? ''; ?>: <?php echo htmlspecialchars($p['shift_name_ar']); ?>
                    </span>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
                <?php else: ?>
                <p class="text-muted mb-0">لا توجد وردية محددة لهذا الموظف. <a href="../shifts/shifts.php?action=patterns&emp_id=<?php echo $employeeId; ?>">تحديد نمط ورديات</a></p>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>

        <div class="card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h6 class="card-title mb-0">إعدادات الحضور والانصراف</h6>
                <?php if (!$isDoctor && canEdit('employees')): ?>
                <button type="button" class="btn btn-sm btn-primary-custom" id="toggleAttendanceFormBtn" onclick="toggleAttendanceForm();">
                    <i class="fas fa-cog"></i> تعديل الإعدادات
                </button>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <?php echo $trackingMsg; ?>
                
                <?php if (!$attendanceSettings && !$isDoctor): ?>
                    <div class="empty-state"><i class="fas fa-sliders-h"></i><p>لا توجد إعدادات حضور مسجلة. قم بإضافة الإعدادات أدناه.</p></div>
                <?php endif; ?>

                <?php if ($attendanceSettings && !$isDoctor): ?>
                <div class="row mb-3">
                    <div class="col-md-6">
                        <table class="table table-bordered">
                            <tr><th style="width: 50%;">تتبع الحضور</th><td><?php echo ($as['enable_attendance_tracking'] ?? 0) ? '<span class="badge bg-success">مفعل</span>' : '<span class="badge bg-secondary">غير مفعل</span>'; ?></td></tr>
                            <tr><th>المهلة المسموحة للتأخير</th><td><?php echo $as['late_grace_minutes'] ?? '---'; ?> دقيقة</td></tr>
                            <tr><th>المهلة المسموحة للخروج المبكر</th><td><?php echo $as['early_leave_grace_minutes'] ?? '---'; ?> دقيقة</td></tr>
                            <tr><th>اعتماد الساعات الإضافية تلقائياً</th><td><?php echo ($as['auto_approve_overtime'] ?? 0) ? 'نعم' : 'لا'; ?></td></tr>
                            <tr><th>الحد الأقصى للساعات الإضافية يومياً</th><td><?php echo $as['max_overtime_per_day'] ?? '---'; ?> ساعة</td></tr>
                            <tr><th>ساعات العمل الشهرية العظمى</th><td><?php echo $as['monthly_working_hours'] ?? '160'; ?> ساعة</td></tr>
                            <tr><th>معامل الساعات الإضافية</th><td><?php echo $as['overtime_rate'] ?? '1.50'; ?>x</td></tr>
                        </table>
                    </div>
                    <div class="col-md-6">
                        <table class="table table-bordered">
                            <tr><th style="width: 50%;">يتطلب استراحة</th><td><?php echo ($as['require_break'] ?? 1) ? 'نعم' : 'لا'; ?></td></tr>
                            <tr><th>مدة الاستراحة</th><td><?php echo $as['break_duration'] ?? '---'; ?> دقيقة</td></tr>
                            <tr><th>أجر الساعة الإضافية</th><td><?php echo $as['overtime_hourly_rate'] ? number_format($as['overtime_hourly_rate'], 2) : '---'; ?></td></tr>
                            <tr><th>عقوبة التأخير لكل ساعة</th><td><?php echo number_format($as['late_penalty_per_hour'] ?? 0, 2); ?></td></tr>
                            <tr><th>الإذونات الساعية المسموحة شهرياً</th><td><?php echo $as['monthly_permission_hours'] ?? '0'; ?> ساعة</td></tr>
                            <tr><th>تاريخ السريان من</th><td><?php echo date('Y-m-d', strtotime($as['effective_from'])); ?></td></tr>
                            <tr><th>تاريخ السريان إلى</th><td><?php echo $as['effective_to'] ? date('Y-m-d', strtotime($as['effective_to'])) : 'مستمر'; ?></td></tr>
                        </table>
                    </div>
                </div>
                <?php endif; ?>

                <?php if (!$isDoctor && canEdit('employees')): ?>
                <div id="attendanceSettingsForm" class="<?php echo $attendanceSettings ? 'd-none' : ''; ?>">
                    <hr>
                    <h6 class="mb-3"><i class="fas fa-edit"></i> <?php echo $attendanceSettings ? 'تعديل' : 'إضافة'; ?> إعدادات الحضور</h6>
                    <form method="POST" action="employees.php?action=save_attendance_settings&id=<?php echo $employeeId; ?>">
                        <input type="hidden" name="employee_id" value="<?php echo $employeeId; ?>">
                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" id="enable_attendance_tracking" name="enable_attendance_tracking" value="1" <?php echo ($as['enable_attendance_tracking'] ?? 0) ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="enable_attendance_tracking">تفعيل تتبع الحضور</label>
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-3 mb-3">
                                <label class="form-label">مهلة التأخير (دقيقة)</label>
                                <input type="number" class="form-control" name="late_grace_minutes" value="<?php echo $as['late_grace_minutes'] ?? 10; ?>" min="0">
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label">مهلة الخروج المبكر (دقيقة)</label>
                                <input type="number" class="form-control" name="early_leave_grace_minutes" value="<?php echo $as['early_leave_grace_minutes'] ?? 10; ?>" min="0">
                            </div>
                            <div class="col-md-3 mb-3">
                                <div class="form-check form-switch mt-4">
                                    <input class="form-check-input" type="checkbox" id="auto_approve_overtime" name="auto_approve_overtime" value="1" <?php echo ($as['auto_approve_overtime'] ?? 0) ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="auto_approve_overtime">اعتماد ساعات إضافية تلقائياً</label>
                                </div>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label">الحد الأقصى للساعات الإضافية يومياً</label>
                                <input type="number" step="0.5" class="form-control" name="max_overtime_per_day" value="<?php echo $as['max_overtime_per_day'] ?? 3; ?>" min="0">
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-3 mb-3">
                                <label class="form-label">ساعات العمل الشهرية العظمى</label>
                                <input type="number" step="1" class="form-control" name="monthly_working_hours" value="<?php echo $as['monthly_working_hours'] ?? 160; ?>" min="1">
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label">معامل الساعات الإضافية (x)</label>
                                <input type="number" step="0.1" class="form-control" name="overtime_rate" value="<?php echo $as['overtime_rate'] ?? 1.5; ?>" min="1">
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label">أجر الساعة الإضافية (إذا كان مختلفاً)</label>
                                <input type="number" step="0.01" class="form-control" name="overtime_hourly_rate" value="<?php echo $as['overtime_hourly_rate'] ?? ''; ?>" placeholder="اتركه فارغاً لاستخدام المعامل">
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label">عقوبة التأخير لكل ساعة</label>
                                <input type="number" step="0.01" class="form-control" name="late_penalty_per_hour" value="<?php echo $as['late_penalty_per_hour'] ?? 0; ?>" min="0">
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-3 mb-3">
                                <label class="form-label">الإذونات الساعية المسموحة شهرياً</label>
                                <input type="number" step="0.5" class="form-control" name="monthly_permission_hours" value="<?php echo $as['monthly_permission_hours'] ?? 0; ?>" min="0">
                            </div>
                            <div class="col-md-3 mb-3">
                                <div class="form-check form-switch mt-4">
                                    <input class="form-check-input" type="checkbox" id="require_break" name="require_break" value="1" <?php echo ($as['require_break'] ?? 1) ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="require_break">يتطلب استراحة</label>
                                </div>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label">مدة الاستراحة (دقيقة)</label>
                                <input type="number" class="form-control" name="break_duration" value="<?php echo $as['break_duration'] ?? 60; ?>" min="0">
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-3 mb-3">
                                <label class="form-label">تاريخ السريان من</label>
                                <input type="date" class="form-control" name="effective_from" value="<?php echo $as['effective_from'] ?? date('Y-m-d'); ?>" required>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label">تاريخ السريان إلى (اختياري)</label>
                                <input type="date" class="form-control" name="effective_to" value="<?php echo $as['effective_to'] ?? ''; ?>">
                            </div>
                        </div>
                        <button type="submit" class="btn btn-primary-custom"><i class="fas fa-save"></i> حفظ الإعدادات</button>
                        <button type="button" class="btn btn-secondary me-2" onclick="toggleAttendanceForm();"><i class="fas fa-times"></i> إلغاء</button>
                    </form>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- قسم الإذونات الساعية -->
        <?php if (!$isDoctor && $attendanceSettings && ($as['monthly_permission_hours'] ?? 0) > 0): ?>
        <?php
        $permStmt = $pdo->prepare("
            SELECT ep.*, u.full_name as approved_by_name
            FROM employee_permissions ep
            LEFT JOIN users u ON ep.approved_by = u.id
            WHERE ep.employee_id = ?
            ORDER BY ep.permission_date DESC
            LIMIT 20
        ");
        $permStmt->execute([$employeeId]);
        $permissions = $permStmt->fetchAll();

        $permMonthStmt = $pdo->prepare("
            SELECT COALESCE(SUM(total_hours), 0) as total
            FROM employee_permissions
            WHERE employee_id = ? AND status = 'APPROVED'
            AND DATE_FORMAT(permission_date, '%Y-%m') = DATE_FORMAT(CURDATE(), '%Y-%m')
        ");
        $permMonthStmt->execute([$employeeId]);
        $permMonthTotal = $permMonthStmt->fetchColumn();
        $permRemaining = max(0, ($as['monthly_permission_hours'] ?? 0) - $permMonthTotal);
        ?>
        <div class="card mt-3">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h6 class="card-title mb-0"><i class="fas fa-clock"></i> الإذونات الساعية</h6>
                <div>
                    <span class="badge bg-info ms-2">المستخدم هذا الشهر: <?php echo $permMonthTotal; ?> ساعة</span>
                    <span class="badge bg-<?php echo $permRemaining > 0 ? 'success' : 'danger'; ?>">المتبقي: <?php echo $permRemaining; ?> ساعة</span>
                    <?php if (canEdit('employees')): ?>
                    <button type="button" class="btn btn-sm btn-primary-custom ms-2" onclick="openPermissionModal(<?php echo $employeeId; ?>)">
                        <i class="fas fa-plus"></i> إضافة إذن
                    </button>
                    <?php endif; ?>
                </div>
            </div>
            <div class="card-body">
                <?php if (empty($permissions)): ?>
                <p class="text-muted">لا توجد إذونات مسجلة</p>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm table-bordered">
                        <thead><tr><th>التاريخ</th><th>من</th><th>إلى</th><th>الساعات</th><th>السبب</th><th>الحالة</th><th>الموافقة</th></tr></thead>
                        <tbody>
                            <?php foreach ($permissions as $p): ?>
                            <tr>
                                <td><?php echo $p['permission_date']; ?></td>
                                <td><?php echo $p['start_time'] ? formatTime($p['start_time']) : '---'; ?></td>
                                <td><?php echo $p['end_time'] ? formatTime($p['end_time']) : '---'; ?></td>
                                <td><?php echo $p['total_hours']; ?></td>
                                <td><?php echo htmlspecialchars($p['reason'] ?? ''); ?></td>
                                <td><?php
                                    $ps = ['PENDING' => 'warning', 'APPROVED' => 'success', 'REJECTED' => 'danger', 'CANCELLED' => 'secondary'];
                                    echo '<span class="badge bg-' . ($ps[$p['status']] ?? 'secondary') . '">' . $p['status'] . '</span>';
                                ?></td>
                                <td><?php echo $p['approved_by_name'] ?? '---'; ?></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- Modal إضافة إذن ساعي -->
        <div class="modal fade" id="permissionModal" tabindex="-1">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title">إضافة إذن ساعي</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <form method="POST" action="employees.php?action=add_permission&id=<?php echo $employeeId; ?>">
                        <div class="modal-body">
                            <input type="hidden" name="employee_id" value="<?php echo $employeeId; ?>">
                            <div class="mb-3">
                                <label class="form-label">التاريخ</label>
                                <input type="date" class="form-control" name="permission_date" value="<?php echo date('Y-m-d'); ?>" required>
                            </div>
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">من الساعة</label>
                                    <input type="time" class="form-control" name="start_time" id="perm_start_time" onchange="calcPermHours()">
                                </div>
                                <div class="col-md-6 mb-3">
                                    <label class="form-label">إلى الساعة</label>
                                    <input type="time" class="form-control" name="end_time" id="perm_end_time" onchange="calcPermHours()">
                                </div>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">عدد الساعات</label>
                                <input type="number" step="0.5" class="form-control" name="total_hours" id="perm_total_hours" required min="0.5">
                            </div>
                            <div class="mb-3">
                                <label class="form-label">السبب</label>
                                <textarea class="form-control" name="reason" rows="2"></textarea>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">الحالة</label>
                                <select class="form-select" name="status">
                                    <option value="APPROVED">معتمد</option>
                                    <option value="PENDING">قيد المراجعة</option>
                                </select>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                            <button type="submit" class="btn btn-primary">حفظ</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        <script>
        function toggleAttendanceForm() {
            var form = document.getElementById('attendanceSettingsForm');
            if (form) {
                form.classList.toggle('d-none');
                console.log('Attendance form toggled, d-none:', form.classList.contains('d-none'));
            } else {
                console.error('attendanceSettingsForm not found in DOM');
            }
        }
        function openPermissionModal(empId) {
            new bootstrap.Modal(document.getElementById('permissionModal')).show();
        }
        function calcPermHours() {
            var start = document.getElementById('perm_start_time').value;
            var end = document.getElementById('perm_end_time').value;
            if (start && end) {
                var s = start.split(':'), e = end.split(':');
                var mins = (parseInt(e[0])*60+parseInt(e[1])) - (parseInt(s[0])*60+parseInt(s[1]));
                if (mins > 0) document.getElementById('perm_total_hours').value = (mins/60).toFixed(1);
            }
        }
        </script>
        <?php endif; ?>
        
        <?php elseif ($activeTab == 'salary_settings'): ?>
        <!-- تبويب إعدادات الراتب -->
        <div class="card">
            <div class="card-header">
                <h6 class="card-title mb-0">إعدادات الراتب والعمولة</h6>
            </div>
            <div class="card-body">
                <?php if (empty($salarySettingsList)): ?>
                    <div class="empty-state"><i class="fas fa-coins"></i><p>لا توجد إعدادات راتب مسجلة</p></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-striped">
                            <thead><tr><th>الراتب الأساسي</th><th>أجر الساعة</th><th>نسبة العمولة</th><th>نوع العمولة</th><th>مكافأة الأداء</th><th>تاريخ السريان</th></tr></thead>
                            <tbody>
                                <?php 
                                $commissionTypeText = [
                                    'REVENUE' => 'الإيرادات', 'PROFIT' => 'الأرباح',
                                    'COLLECTED' => 'المحصل', 'PROCEDURE' => 'الإجراءات'
                                ];
                                foreach ($salarySettingsList as $setting): ?>
                                <tr>
                                    <td><?php echo number_format($setting['base_salary'], 2); ?></td>
                                    <td><?php echo number_format($setting['hourly_rate'], 2); ?></td>
                                    <td><?php echo $setting['commission_rate']; ?>%</td>
                                    <td><?php echo $commissionTypeText[$setting['commission_type']] ?? $setting['commission_type']; ?></td>
                                    <td><?php echo $setting['performance_bonus']; ?>%</td>
                                    <td><?php echo date('Y-m-d', strtotime($setting['effective_from'])); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
    <?php
}


function showAddForm() {
    global $pdo;
    
    if (!canAdd('employees')) {
        echo '<div class="alert alert-danger">ليس لديك صلاحية لإضافة موظفين</div>';
        return;
    }
    
    // الحصول على قائمة الأقسام
    $departmentsStmt = $pdo->prepare("SELECT id, department_name FROM departments WHERE is_active = 1 ORDER BY department_name");
    $departmentsStmt->execute();
    $departments = $departmentsStmt->fetchAll();
    
    $devicesStmt = $pdo->prepare("SELECT id, device_name, device_ip FROM devices WHERE status = 'active' ORDER BY device_name");
    $devicesStmt->execute();
    $devices = $devicesStmt->fetchAll();
    ?>
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="fas fa-user-plus me-2"></i>إضافة موظف جديد</h2>
                <p class="mb-0 small">إضافة موظف جديد إلى النظام</p>
            </div>
            <a href="employees.php" class="btn btn-light"><i class="fas fa-arrow-right me-2"></i>العودة للقائمة</a>
        </div>
    </div>

    <div class="form-card role-card card-item">
        <div class="card-item-header">
            <h5 class="mb-0"><i class="fas fa-user-plus text-primary ms-2"></i>بيانات الموظف الأساسية</h5>
        </div>
        <div class="card-item-body">
            <form method="POST" action="employees.php?action=add" enctype="multipart/form-data" id="employeeForm">
                <!-- الصورة الشخصية -->
                <div class="row">
                    <div class="col-md-12 text-center mb-3">
                        <label class="form-label">الصورة الشخصية</label>
                        <div><img id="profile_photo_preview" src="<?php echo BASE_URL; ?>/assets/images/default-avatar.png" class="profile-photo-preview" style="width: 120px; height: 120px; object-fit: cover; border-radius: 50%;"></div>
                        <input type="file" class="form-control mt-2" id="profile_photo" name="profile_photo" accept="image/*" style="width: auto; display: inline-block;">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4">
                        <div class="mb-3">
                            <label for="employee_code" class="form-label">كود الموظف</label>
                            <input type="text" class="form-control" id="employee_code" name="employee_code" placeholder="اختياري">
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="mb-3">
                            <label for="device_id" class="form-label">جهاز البصمة</label>
                            <select class="form-select" id="device_id" name="device_id">
                                <option value="">-- بدون جهاز --</option>
                                <?php foreach ($devices as $device): ?>
                                    <option value="<?php echo $device['id']; ?>"><?php echo htmlspecialchars($device['device_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="mb-3">
                            <label for="device_user_id" class="form-label">رقم المستخدم في الجهاز</label>
                            <div class="input-group">
                                <select class="form-select" id="device_user_id" name="device_user_id">
                                    <option value="">-- اختر مستخدم --</option>
                                </select>
                                <button type="button" class="btn btn-outline-primary" id="loadUsersBtn" onclick="loadDeviceUsers(document.getElementById('device_id').value)" title="جلب المستخدمين من الجهاز">
                                    <i class="fas fa-sync"></i>
                                </button>
                            </div>
                            <div class="mt-1">
                                <input type="text" class="form-control form-control-sm" id="deviceUserSearch" placeholder="ابحث عن موظف..." oninput="filterDeviceUsers(this.value)">
                            </div>
                            <small class="text-muted" id="deviceUsersStatus"></small>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4">
                        <div class="mb-3">
                            <label for="first_name" class="form-label">الاسم الأول <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="first_name" name="first_name" required>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="mb-3">
                            <label for="father_name" class="form-label">اسم الأب</label>
                            <input type="text" class="form-control" id="father_name" name="father_name">
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="mb-3">
                            <label for="last_name" class="form-label">اسم العائلة <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="last_name" name="last_name" required>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4">
                        <div class="mb-3">
                            <label for="full_name_ar" class="form-label">الاسم الكامل (عربي)</label>
                            <input type="text" class="form-control" id="full_name_ar" name="full_name_ar">
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="mb-3">
                            <label for="full_name_en" class="form-label">الاسم الكامل (إنجليزي)</label>
                            <input type="text" class="form-control" id="full_name_en" name="full_name_en">
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="mb-3">
                            <label for="national_id" class="form-label">الرقم الوطني</label>
                            <input type="text" class="form-control" id="national_id" name="national_id">
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4">
                        <div class="mb-3">
                            <label for="phone" class="form-label">رقم الهاتف</label>
                            <input type="tel" class="form-control" id="phone" name="phone">
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="mb-3">
                            <label for="mobile" class="form-label">رقم الجوال</label>
                            <input type="tel" class="form-control" id="mobile" name="mobile">
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="mb-3">
                            <label for="email" class="form-label">البريد الإلكتروني</label>
                            <input type="email" class="form-control" id="email" name="email">
                        </div>
                    </div>
                </div>

                <div class="row mb-3">
                    <div class="col-md-4">
                        <div class="mb-3">
                            <label for="telegram_chat_id" class="form-label"><i class="fab fa-telegram text-primary me-1"></i>تليجرام Chat ID</label>
                            <div class="input-group">
                                <input type="text" class="form-control" id="telegram_chat_id" name="telegram_chat_id" dir="ltr" maxlength="50" placeholder="مثال: 8404433993">
                                <button type="button" class="btn btn-outline-primary" onclick="fetchTelegramChatId('telegram_chat_id', event)" title="جلب Chat ID من البوت">
                                    <i class="fas fa-sync"></i>
                                </button>
                            </div>
                            <small class="text-muted">اطلب من الموظف إرسال /start للبوت @ClinicFbot ثم اضغط الزر</small>
                        </div>
                    </div>
                </div>

                <div class="mb-3">
                    <label for="address" class="form-label">العنوان</label>
                    <textarea class="form-control" id="address" name="address" rows="2"></textarea>
                </div>

                <hr>

                <div class="row">
                    <div class="col-md-4">
                        <div class="mb-3">
                            <label for="job_title_ar" class="form-label">المسمى الوظيفي (عربي)</label>
                            <input type="text" class="form-control" id="job_title_ar" name="job_title_ar">
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="mb-3">
                            <label for="job_title_en" class="form-label">المسمى الوظيفي (إنجليزي)</label>
                            <input type="text" class="form-control" id="job_title_en" name="job_title_en">
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="mb-3">
                            <label for="department_id" class="form-label">القسم <span class="text-danger">*</span></label>
                            <select class="form-select" id="department_id" name="department_id" required>
                                <option value="">اختر القسم</option>
                                <?php foreach ($departments as $dept): ?>
                                    <option value="<?php echo $dept['id']; ?>"><?php echo htmlspecialchars($dept['department_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4">
                        <div class="mb-3">
                            <label for="employee_type" class="form-label">نوع الموظف <span class="text-danger">*</span></label>
                                <select class="form-select" id="employee_type" name="employee_type" required>
                                    <option value="">اختر النوع</option>
                                    <option value="DOCTOR">طبيب</option>
                                    <option value="NURSE">ممرض</option>
                                    <option value="ADMIN">إداري</option>
                                    <option value="RECEPTIONIST">استقبال</option>
                                    <option value="TECHNICIAN">فني</option>
                                    <option value="ACCOUNTANT">محاسب</option>
                                </select>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="mb-3">
                            <label for="hire_date" class="form-label">تاريخ التعيين</label>
                            <input type="date" class="form-control" id="hire_date" name="hire_date">
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="mb-3">
                            <label for="employment_type" class="form-label">نوع التوظيف</label>
                            <select class="form-select" id="employment_type" name="employment_type">
                                <option value="full_time">دوام كامل</option>
                                <option value="part_time">دوام جزئي</option>
                                <option value="contract">عقد</option>
                                <option value="temporary">مؤقت</option>
                            </select>
                        </div>
                    </div>
                </div>

                <hr>

                <div class="row">
                    <div class="col-md-3">
                        <div class="mb-3">
                            <label for="salary_type" class="form-label">نظام الراتب</label>
                            <select class="form-select" id="salary_type" name="salary_type" onchange="toggleSalaryFields()">
                                <option value="fixed">راتب ثابت (شهري)</option>
                                <option value="hourly">ساعي فقط</option>
                                <option value="hourly_commission">ساعي + عمولة</option>
                            </select>
                        </div>
                    </div>
                    <div class="col-md-3" id="base_salary_field" style="display:none;">
                        <div class="mb-3">
                            <label for="base_salary" class="form-label">الراتب الأساسي</label>
                            <input type="number" step="0.01" class="form-control" id="base_salary" name="base_salary" value="0">
                        </div>
                    </div>
                    <div class="col-md-3" id="hourly_rate_field" style="display:none;">
                        <div class="mb-3">
                            <label for="hourly_rate" class="form-label">أجر الساعة</label>
                            <input type="number" step="0.01" class="form-control" id="hourly_rate" name="hourly_rate" value="0">
                        </div>
                    </div>
                    <div class="col-md-3" id="commission_rate_field" style="display:none;">
                        <div class="mb-3">
                            <label for="commission_rate" class="form-label">نسبة العمولة (%)</label>
                            <input type="number" step="0.01" class="form-control" id="commission_rate" name="commission_rate" value="0">
                        </div>
                    </div>
                    <div class="col-md-3" id="commission_type_field" style="display:none;">
                        <div class="mb-3">
                            <label for="commission_type" class="form-label">نوع العمولة</label>
                            <select class="form-select" id="commission_type" name="commission_type">
                                <option value="REVENUE">الإيرادات</option>
                                <option value="PROFIT">الأرباح</option>
                                <option value="COLLECTED">المحصل</option>
                                <option value="PROCEDURE">الإجراءات</option>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-3">
                        <div class="mb-3">
                            <label for="allowances" class="form-label">البدلات</label>
                            <input type="number" step="0.01" class="form-control" id="allowances" name="allowances" value="0">
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="mb-3">
                            <label for="transportation" class="form-label">بدل النقل</label>
                            <input type="number" step="0.01" class="form-control" id="transportation" name="transportation" value="0">
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="mb-3">
                            <label for="housing" class="form-label">بدل السكن</label>
                            <input type="number" step="0.01" class="form-control" id="housing" name="housing" value="0">
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="mb-3">
                            <label for="currency" class="form-label">العملة</label>
                            <select class="form-select" id="currency" name="currency">
                                <option value="USD">USD</option>
                                <option value="EUR">EUR</option>
                                <option value="SYP">SYP</option>
                                <option value="TRY">TRY</option>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4">
                        <div class="mb-3">
                            <label for="employment_status" class="form-label">حالة التوظيف</label>
                            <select class="form-select" id="employment_status" name="employment_status">
                                <option value="ACTIVE">نشط</option>
                                <option value="INACTIVE">غير نشط</option>
                                <option value="SUSPENDED">موقوف</option>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="d-flex justify-content-end mt-4">
                    <a href="employees.php" class="btn btn-secondary me-2">إلغاء</a>
                    <button type="submit" class="btn btn-primary">إضافة الموظف</button>
                </div>
            </form>
        </div>
    </div>
    <?php
}

function showEditForm($employeeId) {
    global $pdo;
    
    if (!canEdit('employees')) {
        echo '<div class="alert alert-danger">ليس لديك صلاحية لتعديل بيانات الموظفين</div>';
        return;
    }

    // الحصول على بيانات الموظف
    $stmt = $pdo->prepare("SELECT * FROM employees WHERE id = ?");
    $stmt->execute([$employeeId]);
    $employee = $stmt->fetch();
    
    if (!$employee) {
        echo '<div class="alert alert-danger">الموظف غير موجود</div>';
        return;
    }
    
    // الحصول على قائمة الأقسام
    $departmentsStmt = $pdo->prepare("SELECT id, department_name FROM departments WHERE is_active = 1 ORDER BY department_name");
    $departmentsStmt->execute();
    $departments = $departmentsStmt->fetchAll();
    
    // جلب أقسام الموظف وأنظمة الدفع للتعديل
    $employeeDepartments = [];
    $edStmt = $pdo->prepare("
        SELECT ed.*, d.department_name
        FROM employee_departments ed
        LEFT JOIN departments d ON ed.department_id = d.id
        WHERE ed.employee_id = ? AND ed.is_active = 1
        ORDER BY ed.id
    ");
    $edStmt->execute([$employeeId]);
    $employeeDepartments = $edStmt->fetchAll(PDO::FETCH_ASSOC);
    
    if (empty($employeeDepartments)) {
        $defaultDeptId = $employee['department_id'] ?? ($departments[0]['id'] ?? 0);
        $employeeDepartments[] = [
            'id' => 0, 'employee_id' => $employeeId, 'department_id' => $defaultDeptId,
            'department_name' => '', 'payment_type' => $employee['payment_type'] ?? 'FIXED',
            'base_salary' => $employee['base_salary'] ?? 0, 'hourly_rate' => $employee['hourly_rate'] ?? 0,
            'commission_rate' => $employee['commission_rate'] ?? 0, 'commission_type' => $employee['commission_type'] ?? 'COLLECTED',
            'target_specialties' => $employee['target_specialties'] ?? 0, 'salary' => $employee['salary'] ?? 0,
        ];
    }
    
    $devicesStmt = $pdo->prepare("SELECT id, device_name, device_ip FROM devices WHERE status = 'active' ORDER BY device_name");
    $devicesStmt->execute();
    $devices = $devicesStmt->fetchAll();
    ?>
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="fas fa-user-edit me-2"></i>تعديل بيانات الموظف</h2>
                <p class="mb-0 small">تعديل بيانات الموظف في النظام</p>
            </div>
            <a href="employees.php" class="btn btn-light"><i class="fas fa-arrow-right me-2"></i>العودة للقائمة</a>
        </div>
    </div>

    <div class="form-card role-card card-item mb-3">
        <div class="card-item-header">
            <h5 class="mb-0"><i class="fas fa-user-edit text-warning ms-2"></i>تعديل بيانات الموظف</h5>
            <span class="badge bg-primary"><?php echo htmlspecialchars(($employee['first_name'] ?? '') . ' ' . ($employee['last_name'] ?? '')); ?></span>
        </div>
    </div>
    
    <form method="POST" action="employees.php?action=edit&id=<?php echo $employeeId; ?>" enctype="multipart/form-data">
        <?php csrfField(); ?>
        <input type="hidden" name="existing_profile_photo" value="<?php echo htmlspecialchars($employee['profile_photo'] ?? ''); ?>">

        <div class="row">
            <!-- Card: الصورة الشخصية -->
            <div class="col-md-4">
                <div class="form-card role-card card-item mb-3">
                    <div class="card-item-header">
                        <h6 class="mb-0"><i class="fas fa-camera ms-1"></i>الصورة الشخصية</h6>
                    </div>
                    <div class="card-item-body">
                        <div class="text-center">
                            <img id="profile_photo_preview" src="<?php echo (!empty($employee['profile_photo']) && file_exists(__DIR__ . '/../../uploads/employees/' . $employee['profile_photo'])) ? BASE_URL . '/uploads/employees/' . rawurlencode($employee['profile_photo']) : BASE_URL . '/assets/images/default-avatar.png'; ?>" 
                                 style="width: 120px; height: 120px; object-fit: cover; border-radius: 50%;">
                            <div class="mt-2">
                                <input type="file" class="form-control" id="profile_photo" name="profile_photo" accept="image/*" style="width: auto; display: inline-block;">
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Card: بصمة الموظف -->
            <div class="col-md-8">
                <div class="form-card role-card card-item mb-3">
                    <div class="card-item-header">
                        <h6 class="mb-0"><i class="fas fa-fingerprint ms-1"></i>بصمة الموظف</h6>
                    </div>
                    <div class="card-item-body">
                        <div class="row">
                            <div class="col-md-4">
                                <div class="mb-3">
                                    <label for="device_id" class="form-label">جهاز البصمة</label>
                                    <select class="form-select" id="device_id" name="device_id">
                                        <option value="">-- بدون جهاز --</option>
                                        <?php foreach ($devices as $device): ?>
                                            <option value="<?php echo $device['id']; ?>" <?php echo ($employee['device_id'] ?? '') == $device['id'] ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($device['device_name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="mb-3">
                                    <label for="device_user_id" class="form-label">رقم المستخدم في الجهاز</label>
                                    <div class="input-group">
                                        <select class="form-select" id="device_user_id" name="device_user_id" data-current-value="<?php echo htmlspecialchars($employee['device_user_id'] ?? ''); ?>">
                                            <option value="">-- اختر مستخدم --</option>
                                        </select>
                                        <button type="button" class="btn btn-outline-primary" id="loadUsersBtn" onclick="loadDeviceUsers(document.getElementById('device_id').value)" title="جلب المستخدمين من الجهاز">
                                            <i class="fas fa-sync"></i>
                                        </button>
                                    </div>
                                    <div class="mt-1">
                                        <input type="text" class="form-control form-control-sm" id="deviceUserSearch" placeholder="ابحث عن موظف..." oninput="filterDeviceUsers(this.value)">
                                    </div>
                                    <small class="text-muted" id="deviceUsersStatus"></small>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="mb-3">
                                    <label for="employee_code" class="form-label">كود الموظف</label>
                                    <input type="text" class="form-control" id="employee_code" name="employee_code" value="<?php echo htmlspecialchars($employee['employee_code'] ?? ''); ?>">
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="row">
            <!-- Card: البيانات الشخصية -->
            <div class="col-md-6">
                <div class="form-card role-card card-item mb-3">
                    <div class="card-item-header">
                        <h6 class="mb-0"><i class="fas fa-user ms-1"></i>البيانات الشخصية</h6>
                    </div>
                    <div class="card-item-body">
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="first_name" class="form-label">الاسم الأول <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" id="first_name" name="first_name" value="<?php echo htmlspecialchars($employee['first_name']); ?>" required>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="father_name" class="form-label">اسم الأب</label>
                                    <input type="text" class="form-control" id="father_name" name="father_name" value="<?php echo htmlspecialchars($employee['father_name'] ?? ''); ?>">
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="last_name" class="form-label">اسم العائلة <span class="text-danger">*</span></label>
                                    <input type="text" class="form-control" id="last_name" name="last_name" value="<?php echo htmlspecialchars($employee['last_name']); ?>" required>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="national_id" class="form-label">الرقم الوطني</label>
                                    <input type="text" class="form-control" id="national_id" name="national_id" value="<?php echo htmlspecialchars($employee['national_id'] ?? ''); ?>">
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="full_name_ar" class="form-label">الاسم الكامل (عربي)</label>
                                    <input type="text" class="form-control" id="full_name_ar" name="full_name_ar" value="<?php echo htmlspecialchars($employee['full_name_ar'] ?? ''); ?>">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="full_name_en" class="form-label">الاسم الكامل (إنجليزي)</label>
                                    <input type="text" class="form-control" id="full_name_en" name="full_name_en" value="<?php echo htmlspecialchars($employee['full_name_en'] ?? ''); ?>">
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="phone" class="form-label">رقم الهاتف</label>
                                    <input type="tel" class="form-control" id="phone" name="phone" value="<?php echo htmlspecialchars($employee['phone'] ?? ''); ?>">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="mobile" class="form-label">رقم الجوال</label>
                                    <input type="tel" class="form-control" id="mobile" name="mobile" value="<?php echo htmlspecialchars($employee['mobile'] ?? ''); ?>">
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-12">
                                <div class="mb-3">
                                    <label for="email" class="form-label">البريد الإلكتروني</label>
                                    <input type="email" class="form-control" id="email" name="email" value="<?php echo htmlspecialchars($employee['email'] ?? ''); ?>">
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-7">
                                <div class="mb-3">
                                    <label for="address" class="form-label">العنوان</label>
                                    <textarea class="form-control" id="address" name="address" rows="3"><?php echo htmlspecialchars($employee['address'] ?? ''); ?></textarea>
                                </div>
                            </div>
                            <div class="col-md-5">
                                <div class="mb-3">
                                    <label for="telegram_chat_id" class="form-label"><i class="fab fa-telegram text-primary me-1"></i>تليجرام Chat ID</label>
                                    <div class="input-group">
                                        <input type="text" class="form-control" id="telegram_chat_id" name="telegram_chat_id" dir="ltr" maxlength="50" placeholder="مثال: 8404433993"
                                               value="<?php echo htmlspecialchars($employee['telegram_chat_id'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                                        <button type="button" class="btn btn-outline-primary" onclick="fetchTelegramChatId('telegram_chat_id', event)" title="جلب Chat ID من البوت">
                                            <i class="fas fa-sync"></i>
                                        </button>
                                    </div>
                                    <small class="text-muted">اطلب من الموظف إرسال /start للبوت @ClinicFbot ثم اضغط الزر</small>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Card: البيانات الوظيفية -->
            <div class="col-md-6">
                <div class="form-card role-card card-item mb-3">
                    <div class="card-item-header">
                        <h6 class="mb-0"><i class="fas fa-briefcase ms-1"></i>البيانات الوظيفية</h6>
                    </div>
                    <div class="card-item-body">
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="job_title_ar" class="form-label">المسمى الوظيفي (عربي)</label>
                                    <input type="text" class="form-control" id="job_title_ar" name="job_title_ar" value="<?php echo htmlspecialchars($employee['job_title_ar'] ?? ''); ?>">
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="job_title_en" class="form-label">المسمى الوظيفي (إنجليزي)</label>
                                    <input type="text" class="form-control" id="job_title_en" name="job_title_en" value="<?php echo htmlspecialchars($employee['job_title'] ?? ''); ?>">
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="department_id" class="form-label">القسم <span class="text-danger">*</span></label>
                                    <select class="form-select" id="department_id" name="department_id" required>
                                        <option value="">اختر القسم</option>
                                        <?php foreach ($departments as $dept): ?>
                                            <option value="<?php echo $dept['id']; ?>" <?php echo ($employee['department_id'] ?? '') == $dept['id'] ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($dept['department_name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="employee_type" class="form-label">نوع الموظف <span class="text-danger">*</span></label>
                                    <select class="form-select" id="employee_type" name="employee_type" required>
                                        <option value="">اختر النوع</option>
                                        <option value="DOCTOR" <?php echo ($employee['employee_type'] ?? '') == 'DOCTOR' ? 'selected' : ''; ?>>طبيب</option>
                                        <option value="NURSE" <?php echo ($employee['employee_type'] ?? '') == 'NURSE' ? 'selected' : ''; ?>>ممرض</option>
                                        <option value="ADMIN" <?php echo ($employee['employee_type'] ?? '') == 'ADMIN' ? 'selected' : ''; ?>>إداري</option>
                                        <option value="RECEPTIONIST" <?php echo ($employee['employee_type'] ?? '') == 'RECEPTIONIST' ? 'selected' : ''; ?>>استقبال</option>
                                        <option value="TECHNICIAN" <?php echo ($employee['employee_type'] ?? '') == 'TECHNICIAN' ? 'selected' : ''; ?>>فني</option>
                                        <option value="ACCOUNTANT" <?php echo ($employee['employee_type'] ?? '') == 'ACCOUNTANT' ? 'selected' : ''; ?>>محاسب</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                        <div class="row">
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="employment_type" class="form-label">نوع التوظيف</label>
                                    <select class="form-select" id="employment_type" name="employment_type">
                                        <option value="full_time" <?php echo ($employee['employment_type'] ?? 'full_time') == 'full_time' ? 'selected' : ''; ?>>دوام كامل</option>
                                        <option value="part_time" <?php echo ($employee['employment_type'] ?? '') == 'part_time' ? 'selected' : ''; ?>>دوام جزئي</option>
                                        <option value="contract" <?php echo ($employee['employment_type'] ?? '') == 'contract' ? 'selected' : ''; ?>>عقد</option>
                                        <option value="temporary" <?php echo ($employee['employment_type'] ?? '') == 'temporary' ? 'selected' : ''; ?>>مؤقت</option>
                                    </select>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <div class="mb-3">
                                    <label for="hire_date" class="form-label">تاريخ التعيين</label>
                                    <input type="date" class="form-control" id="hire_date" name="hire_date" value="<?php echo $employee['hire_date'] ? date('Y-m-d', strtotime($employee['hire_date'])) : ''; ?>">
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Card: الراتب (متعدد الأقسام) -->
        <div class="form-card role-card card-item mb-3">
            <div class="card-item-header">
                <h6 class="mb-0"><i class="fas fa-coins ms-1"></i>معلومات الراتب (الأقسام)</h6>
            </div>
            <div class="card-item-body">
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
                            <button type="button" class="btn btn-sm btn-outline-danger remove-dept" onclick="removeDept(this)"><i class="fas fa-times"></i></button>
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
                                    <input type="number" step="0.01" class="form-control form-control-sm dept-base-salary" name="dept[__IDX__][base_salary]" value="0" oninput="calculateAll()">
                                </div>
                                <div class="col-md-6 mb-2 field-hourly-rate" style="display:none">
                                    <input type="number" step="0.01" class="form-control form-control-sm dept-hourly-rate" name="dept[__IDX__][hourly_rate]" value="0" oninput="calculateAll()">
                                </div>
                                <div class="col-md-6 mb-2 field-commission-rate" style="display:none">
                                    <input type="number" step="0.01" class="form-control form-control-sm dept-commission-rate" name="dept[__IDX__][commission_rate]" value="0" oninput="calculateAll()">
                                </div>
                                <div class="col-md-6 mb-2 field-commission-type" style="display:none">
                                    <select class="form-select form-select-sm dept-commission-type" name="dept[__IDX__][commission_type]">
                                        <option value="COLLECTED">نسبة من المحصل</option>
                                        <option value="REVENUE">نسبة من الإيرادات</option>
                                        <option value="PROCEDURE">قيمة لكل إجراء</option>
                                    </select>
                                </div>
                                <div class="col-md-6 mb-2 field-target" style="display:none">
                                    <input type="number" step="0.01" class="form-control form-control-sm dept-target" name="dept[__IDX__][target_specialties]" value="0" oninput="calculateAll()">
                                </div>
                            </div>
                            <div class="small text-success mt-1">
                                راتب القسم: <strong class="dept-salary-preview">$0.00</strong>
                            </div>
                        </div>
                    </div>
                </template>
                
                <div class="alert alert-info py-2 mt-2">
                    <strong>إجمالي الراتب (جميع الأقسام):</strong>
                    <span id="preview_amount" class="fw-bold"><?php echo formatCurrencySalary($employee['salary']); ?></span>
                </div>
            </div>
        </div>

        <div class="row">
            <!-- Card: حالة التوظيف + الأزرار -->
            <div class="col-md-6">
                <div class="form-card role-card card-item">
                    <div class="card-item-header">
                        <h6 class="mb-0"><i class="fas fa-check-circle ms-1"></i>حالة التوظيف</h6>
                    </div>
                    <div class="card-item-body">
                        <div class="row">
                            <div class="col-md-12">
                                <div class="mb-3">
                                    <label for="employment_status" class="form-label">حالة التوظيف</label>
                                    <select class="form-select" id="employment_status" name="employment_status">
                                        <option value="ACTIVE" <?php echo ($employee['employment_status'] ?? 'ACTIVE') == 'ACTIVE' ? 'selected' : ''; ?>>نشط</option>
                                        <option value="INACTIVE" <?php echo ($employee['employment_status'] ?? '') == 'INACTIVE' ? 'selected' : ''; ?>>غير نشط</option>
                                        <option value="SUSPENDED" <?php echo ($employee['employment_status'] ?? '') == 'SUSPENDED' ? 'selected' : ''; ?>>موقوف</option>
                                    </select>
                                </div>
                            </div>
                        </div>
                        <div class="d-flex justify-content-end gap-2 mt-3">
                            <a href="employees.php" class="btn btn-secondary">إلغاء</a>
                            <button type="submit" class="btn btn-primary">تحديث البيانات</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </form>
    
    <script>
        toggleSalaryFields();
        document.getElementById('salary_type')?.addEventListener('change', toggleSalaryFields);
        if (document.querySelector('.dept-card')) { calculateAll(); }
    </script>
    <?php
}

?>
