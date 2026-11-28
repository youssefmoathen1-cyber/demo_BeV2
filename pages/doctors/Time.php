<?php
// pages/doctors/doctors.php - إدارة الأطباء مع ساعات العمل
require_once '../../config/config.php';

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    header('Location: ../../auth/login.php');
    exit;
}

// التحقق من صلاحية مشاهدة الأطباء
checkPermission('doctors', 'allow_view');

// دوال مساعدة
function showMessage($type, $message) {
    $_SESSION['message'] = ['type' => $type, 'text' => $message];
}

function cleanInput($data) {
    foreach ($data as $key => $value) {
        if (is_string($value)) {
            $data[$key] = trim(htmlspecialchars($value, ENT_QUOTES, 'UTF-8'));
        }
    }
    return $data;
}

function formatDate($date) {
    if (empty($date)) return '---';
    return date('Y/m/d', strtotime($date));
}

function formatDateTime($datetime) {
    if (empty($datetime)) return '---';
    return date('Y/m/d H:i', strtotime($datetime));
}

function formatTime($time) {
    if (empty($time)) return '---';
    return date('H:i', strtotime($time));
}

function formatCurrency($amount, $currency = 'ر.س') {
    if ($amount === null || $amount === '') return '0.00 ' . $currency;
    return number_format((float)$amount, 2) . ' ' . $currency;
}

/**
 * تسجيل عمليات التدقيق
 */
function logAudit($pdo, $action, $table, $recordId, $oldValues = null, $newValues = null) {
    try {
        $userId = $_SESSION['user_id'] ?? null;
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? null;
        
        $stmt = $pdo->prepare("
            INSERT INTO audit_logs (user_id, action, table_name, record_id, old_values, new_values, ip_address, user_agent, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        
        return $stmt->execute([
            $userId,
            $action,
            $table,
            $recordId,
            $oldValues ? json_encode($oldValues, JSON_UNESCAPED_UNICODE) : null,
            $newValues ? json_encode($newValues, JSON_UNESCAPED_UNICODE) : null,
            $ip,
            $userAgent
        ]);
    } catch (Exception $e) {
        error_log("Error in logAudit: " . $e->getMessage());
        return false;
    }
}

// الحصول على إجراء الطلب
$action = $_GET['action'] ?? 'list';
$doctorId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

// دوال ساعات العمل
function checkWorkingHoursTable($pdo) {
    try {
        $result = $pdo->query("SHOW TABLES LIKE 'doctor_working_hours'");
        return $result->rowCount() > 0;
    } catch (Exception $e) {
        return false;
    }
}

function createWorkingHoursTableIfNotExists($pdo) {
    try {
        $tableExists = checkWorkingHoursTable($pdo);
        
        if (!$tableExists) {
            $sql = "
                CREATE TABLE IF NOT EXISTS `doctor_working_hours` (
                    `id` int NOT NULL AUTO_INCREMENT,
                    `doctor_id` int NOT NULL,
                    `day_of_week` enum('SATURDAY','SUNDAY','MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY') NOT NULL,
                    `start_time` time NOT NULL DEFAULT '09:00:00',
                    `end_time` time NOT NULL DEFAULT '17:00:00',
                    `is_active` tinyint(1) DEFAULT '1',
                    `max_appointments_per_day` int DEFAULT '20',
                    `appointment_interval` int DEFAULT '15',
                    `break_start` time DEFAULT NULL,
                    `break_end` time DEFAULT NULL,
                    `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    `created_by` int DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `unique_doctor_day` (`doctor_id`,`day_of_week`),
                    KEY `idx_doctor_id` (`doctor_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
            ";
            $pdo->exec($sql);
            return true;
        }
        return true;
    } catch (Exception $e) {
        error_log("Error creating working hours table: " . $e->getMessage());
        return false;
    }
}

function getDoctorWorkingHours($pdo, $doctorId) {
    if (!$doctorId) {
        return [];
    }
    
    try {
        if (!checkWorkingHoursTable($pdo)) {
            return createDefaultWorkingHours($pdo, $doctorId);
        }
        
        $stmt = $pdo->prepare("
            SELECT * FROM doctor_working_hours 
            WHERE doctor_id = ? 
            ORDER BY FIELD(day_of_week, 'SATURDAY', 'SUNDAY', 'MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY')
        ");
        $stmt->execute([$doctorId]);
        $result = $stmt->fetchAll();
        
        if (empty($result)) {
            $defaultHours = createDefaultWorkingHours($pdo, $doctorId);
            saveDefaultWorkingHours($pdo, $doctorId, $defaultHours);
            return $defaultHours;
        }
        
        return $result;
    } catch (Exception $e) {
        error_log("Error getting doctor working hours: " . $e->getMessage());
        return createDefaultWorkingHours($pdo, $doctorId);
    }
}

function createDefaultWorkingHours($pdo, $doctorId) {
    $defaultHours = [];
    $days = ['SATURDAY', 'SUNDAY', 'MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY'];
    
    foreach ($days as $day) {
        $defaultHours[] = [
            'doctor_id' => $doctorId,
            'day_of_week' => $day,
            'start_time' => '09:00:00',
            'end_time' => '17:00:00',
            'is_active' => ($day !== 'FRIDAY') ? 1 : 0,
            'max_appointments_per_day' => 20,
            'appointment_interval' => 15,
            'break_start' => null,
            'break_end' => null
        ];
    }
    
    return $defaultHours;
}

function saveDefaultWorkingHours($pdo, $doctorId, $workingHours) {
    try {
        if (!checkWorkingHoursTable($pdo)) {
            return false;
        }
        
        $stmt = $pdo->prepare("
            INSERT INTO doctor_working_hours 
            (doctor_id, day_of_week, start_time, end_time, is_active, max_appointments_per_day, appointment_interval) 
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        
        foreach ($workingHours as $hours) {
            $stmt->execute([
                $hours['doctor_id'],
                $hours['day_of_week'],
                $hours['start_time'],
                $hours['end_time'],
                $hours['is_active'],
                $hours['max_appointments_per_day'],
                $hours['appointment_interval']
            ]);
        }
        return true;
    } catch (Exception $e) {
        error_log("Error saving default working hours: " . $e->getMessage());
        return false;
    }
}

function saveDoctorWorkingHours($pdo, $data, $doctorId) {
    if (!$doctorId) {
        return false;
    }
    
    if (!hasPermission('doctors', 'allow_edit')) {
        showMessage('error', 'ليس لديك صلاحية لتعديل ساعات العمل');
        return false;
    }
    
    try {
        if (!createWorkingHoursTableIfNotExists($pdo)) {
            showMessage('error', 'فشل في إنشاء جدول ساعات العمل');
            return false;
        }
        
        $pdo->beginTransaction();
        
        $deleteStmt = $pdo->prepare("DELETE FROM doctor_working_hours WHERE doctor_id = ?");
        $deleteStmt->execute([$doctorId]);
        
        $insertStmt = $pdo->prepare("
            INSERT INTO doctor_working_hours 
            (doctor_id, day_of_week, start_time, end_time, is_active, max_appointments_per_day, appointment_interval, created_by) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        
        $days = ['SATURDAY', 'SUNDAY', 'MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY'];
        
        foreach ($days as $day) {
            $isActive = isset($data['is_active'][$day]) ? 1 : 0;
            $startTime = !empty($data['start_time'][$day]) ? $data['start_time'][$day] : '09:00';
            $endTime = !empty($data['end_time'][$day]) ? $data['end_time'][$day] : '17:00';
            $maxAppointments = !empty($data['max_appointments'][$day]) ? (int)$data['max_appointments'][$day] : 20;
            $interval = !empty($data['appointment_interval'][$day]) ? (int)$data['appointment_interval'][$day] : 15;
            
            $insertStmt->execute([
                $doctorId, $day, $startTime . ':00', $endTime . ':00',
                $isActive, $maxAppointments, $interval, $_SESSION['user_id']
            ]);
        }
        
        $pdo->commit();
        logAudit($pdo, 'UPDATE_WORKING_HOURS', 'doctor_working_hours', $doctorId, null, $data);
        showMessage('success', 'تم حفظ ساعات العمل بنجاح');
        return true;
        
    } catch (Exception $e) {
        $pdo->rollBack();
        error_log("Error saving working hours: " . $e->getMessage());
        showMessage('error', 'حدث خطأ أثناء حفظ ساعات العمل: ');
        return false;
    }
}

// دوال الحصول على البيانات
function getDoctorById($pdo, $doctorId) {
    $stmt = $pdo->prepare("
        SELECT e.*, d.department_name
        FROM employees e
        LEFT JOIN departments d ON e.department_id = d.id
        WHERE e.id = ?
    ");
    $stmt->execute([$doctorId]);
    return $stmt->fetch();
}

function getDoctorsList($pdo, $filters = []) {
    $whereConditions = ["e.employee_type = 'DOCTOR'"];
    $params = [];
    
    if (!empty($filters['search'])) {
        $whereConditions[] = "(e.first_name LIKE ? OR e.last_name LIKE ? OR e.employee_number LIKE ? OR e.medical_license_number LIKE ?)";
        $searchTerm = "%{$filters['search']}%";
        $params = array_merge($params, [$searchTerm, $searchTerm, $searchTerm, $searchTerm]);
    }
    
    if (!empty($filters['status'])) {
        $whereConditions[] = "e.employment_status = ?";
        $params[] = $filters['status'];
    }
    
    if (!empty($filters['department'])) {
        $whereConditions[] = "e.department_id = ?";
        $params[] = $filters['department'];
    }
    
    $whereClause = 'WHERE ' . implode(' AND ', $whereConditions);
    
    $sql = "
        SELECT e.*, d.department_name
        FROM employees e
        LEFT JOIN departments d ON e.department_id = d.id
        $whereClause 
        ORDER BY e.first_name, e.last_name
    ";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchAll();
}

function getDepartments($pdo) {
    $stmt = $pdo->prepare("SELECT id, department_name FROM departments WHERE is_active = 1 ORDER BY department_name");
    $stmt->execute();
    return $stmt->fetchAll();
}

function generateEmployeeNumber($pdo) {
    $year = date('Y');
    $stmt = $pdo->prepare("SELECT employee_number FROM employees WHERE employee_number LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute(["EMP-{$year}-%"]);
    $lastEmployee = $stmt->fetch();
    
    if ($lastEmployee) {
        $lastNumber = intval(substr($lastEmployee['employee_number'], -4));
        $newNumber = str_pad($lastNumber + 1, 4, '0', STR_PAD_LEFT);
    } else {
        $newNumber = '0001';
    }
    
    return "EMP-{$year}-{$newNumber}";
}

// دوال المعالجة
function handleAddDoctor($pdo, $data) {
    if (!hasPermission('doctors', 'allow_add')) {
        showMessage('error', 'ليس لديك صلاحية لإضافة أطباء');
        return;
    }
    
    try {
        if (empty($data['first_name']) || empty($data['last_name']) || empty($data['department_id']) || empty($data['employee_type'])) {
            showMessage('error', 'يرجى ملء جميع الحقول المطلوبة');
            return;
        }
        
        if (!empty($data['national_id'])) {
            $checkStmt = $pdo->prepare("SELECT id FROM employees WHERE national_id = ?");
            $checkStmt->execute([$data['national_id']]);
            if ($checkStmt->fetch()) {
                showMessage('error', 'رقم الهوية موجود مسبقاً');
                return;
            }
        }
        
        if (!empty($data['email'])) {
            $checkStmt = $pdo->prepare("SELECT id FROM employees WHERE email = ?");
            $checkStmt->execute([$data['email']]);
            if ($checkStmt->fetch()) {
                showMessage('error', 'البريد الإلكتروني موجود مسبقاً');
                return;
            }
        }
        
        $employeeNumber = generateEmployeeNumber($pdo);
        
        $stmt = $pdo->prepare("
            INSERT INTO employees 
            (employee_number, first_name, father_name, last_name, national_id, date_of_birth, 
             gender, phone, mobile, email, address, job_title, department_id, employee_type, 
             hire_date, salary, employment_status, medical_license_number, specialization, 
             qualifications, payment_type, base_salary, commission_rate, target_specialties,
             created_by, created_at) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        
        $result = $stmt->execute([
            $employeeNumber,
            $data['first_name'],
            $data['father_name'] ?? null,
            $data['last_name'],
            $data['national_id'] ?? null,
            $data['date_of_birth'] ?? null,
            $data['gender'] ?? null,
            $data['phone'] ?? null,
            $data['mobile'] ?? null,
            $data['email'] ?? null,
            $data['address'] ?? null,
            $data['job_title'] ?? null,
            $data['department_id'],
            $data['employee_type'],
            $data['hire_date'] ?? null,
            !empty($data['salary']) ? (float)$data['salary'] : null,
            $data['employment_status'] ?? 'ACTIVE',
            $data['medical_license_number'] ?? null,
            $data['specialization'] ?? null,
            $data['qualifications'] ?? null,
            $data['payment_type'] ?? 'SALARY_ONLY',
            0,
            0,
            0,
            $_SESSION['user_id']
        ]);
        
        if ($result) {
            $newDoctorId = $pdo->lastInsertId();
            $newData = getDoctorById($pdo, $newDoctorId);
            logAudit($pdo, 'INSERT', 'employees', $newDoctorId, null, $newData);
            
            // إنشاء ساعات عمل افتراضية للطبيب الجديد
            createDefaultWorkingHours($pdo, $newDoctorId);
            saveDefaultWorkingHours($pdo, $newDoctorId, createDefaultWorkingHours($pdo, $newDoctorId));
            
            showMessage('success', 'تم إضافة الطبيب بنجاح');
            header('Location: doctors.php');
            exit;
        }
    } catch (Exception $e) {
        error_log("Error in handleAddDoctor: " . $e->getMessage());
        showMessage('error', 'حدث خطأ أثناء إضافة الطبيب: ');
    }
}

function handleEditDoctor($pdo, $data, $doctorId) {
    if (!hasPermission('doctors', 'allow_edit')) {
        showMessage('error', 'ليس لديك صلاحية لتعديل بيانات الأطباء');
        return;
    }
    
    try {
        if (empty($data['first_name']) || empty($data['last_name']) || empty($data['department_id']) || empty($data['employee_type'])) {
            showMessage('error', 'يرجى ملء جميع الحقول المطلوبة');
            return;
        }
        
        $oldData = getDoctorById($pdo, $doctorId);
        
        if (!empty($data['national_id']) && $data['national_id'] != ($oldData['national_id'] ?? '')) {
            $checkStmt = $pdo->prepare("SELECT id FROM employees WHERE national_id = ? AND id != ?");
            $checkStmt->execute([$data['national_id'], $doctorId]);
            if ($checkStmt->fetch()) {
                showMessage('error', 'رقم الهوية موجود مسبقاً');
                return;
            }
        }
        
        if (!empty($data['email']) && $data['email'] != ($oldData['email'] ?? '')) {
            $checkStmt = $pdo->prepare("SELECT id FROM employees WHERE email = ? AND id != ?");
            $checkStmt->execute([$data['email'], $doctorId]);
            if ($checkStmt->fetch()) {
                showMessage('error', 'البريد الإلكتروني موجود مسبقاً');
                return;
            }
        }
        
        $stmt = $pdo->prepare("
            UPDATE employees SET 
            first_name = ?, father_name = ?, last_name = ?, national_id = ?, date_of_birth = ?,
            gender = ?, phone = ?, mobile = ?, email = ?, address = ?, job_title = ?, 
            department_id = ?, employee_type = ?, hire_date = ?, salary = ?, employment_status = ?,
            medical_license_number = ?, specialization = ?, qualifications = ?,
            updated_at = CURRENT_TIMESTAMP, updated_by = ?
            WHERE id = ?
        ");
        
        $result = $stmt->execute([
            $data['first_name'],
            $data['father_name'] ?? null,
            $data['last_name'],
            $data['national_id'] ?? null,
            $data['date_of_birth'] ?? null,
            $data['gender'] ?? null,
            $data['phone'] ?? null,
            $data['mobile'] ?? null,
            $data['email'] ?? null,
            $data['address'] ?? null,
            $data['job_title'] ?? null,
            $data['department_id'],
            $data['employee_type'],
            $data['hire_date'] ?? null,
            !empty($data['salary']) ? (float)$data['salary'] : null,
            $data['employment_status'] ?? 'ACTIVE',
            $data['medical_license_number'] ?? null,
            $data['specialization'] ?? null,
            $data['qualifications'] ?? null,
            $_SESSION['user_id'],
            $doctorId
        ]);
        
        if ($result) {
            $newData = getDoctorById($pdo, $doctorId);
            logAudit($pdo, 'UPDATE', 'employees', $doctorId, $oldData, $newData);
            showMessage('success', 'تم تحديث بيانات الطبيب بنجاح');
            header('Location: doctors.php');
            exit;
        }
    } catch (Exception $e) {
        error_log("Error in handleEditDoctor: " . $e->getMessage());
        showMessage('error', 'حدث خطأ أثناء تحديث بيانات الطبيب: ');
    }
}

function handleUpdateStatus($pdo, $data, $doctorId) {
    if (!hasPermission('doctors', 'allow_edit')) {
        showMessage('error', 'ليس لديك صلاحية لتعديل حالة الأطباء');
        return;
    }
    
    try {
        $oldData = getDoctorById($pdo, $doctorId);
        $status = $data['employment_status'];
        
        $stmt = $pdo->prepare("UPDATE employees SET employment_status = ?, updated_at = CURRENT_TIMESTAMP, updated_by = ? WHERE id = ?");
        $result = $stmt->execute([$status, $_SESSION['user_id'], $doctorId]);
        
        if ($result) {
            $newData = getDoctorById($pdo, $doctorId);
            logAudit($pdo, 'UPDATE_STATUS', 'employees', $doctorId, $oldData, $newData);
            
            $statusMessages = [
                'ACTIVE' => 'تم تفعيل الطبيب بنجاح',
                'INACTIVE' => 'تم إلغاء تفعيل الطبيب بنجاح',
                'SUSPENDED' => 'تم تعليق الطبيب بنجاح'
            ];
            showMessage('success', $statusMessages[$status] ?? 'تم تحديث حالة الطبيب بنجاح');
            header('Location: doctors.php');
            exit;
        }
    } catch (Exception $e) {
        error_log("Error in handleUpdateStatus: " . $e->getMessage());
        showMessage('error', 'حدث خطأ أثناء تحديث حالة الطبيب: ');
    }
}

function handleDeleteDoctor($pdo, $doctorId) {
    if (!hasPermission('doctors', 'allow_delete')) {
        showMessage('error', 'ليس لديك صلاحية لحذف الأطباء');
        return;
    }
    
    try {
        $oldData = getDoctorById($pdo, $doctorId);
        
        $appointmentsCheck = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE doctor_id = ?");
        $appointmentsCheck->execute([$doctorId]);
        $appointmentsCount = $appointmentsCheck->fetchColumn();
        
        if ($appointmentsCount > 0) {
            showMessage('error', 'لا يمكن حذف الطبيب لأنه مرتبط بـ ' . $appointmentsCount . ' موعد');
            return;
        }
        
        // حذف ساعات العمل المرتبطة
        $deleteHoursStmt = $pdo->prepare("DELETE FROM doctor_working_hours WHERE doctor_id = ?");
        $deleteHoursStmt->execute([$doctorId]);
        
        $stmt = $pdo->prepare("DELETE FROM employees WHERE id = ?");
        $result = $stmt->execute([$doctorId]);
        
        if ($result) {
            logAudit($pdo, 'DELETE', 'employees', $doctorId, $oldData, null);
            showMessage('success', 'تم حذف الطبيب بنجاح');
            header('Location: doctors.php');
            exit;
        }
    } catch (Exception $e) {
        error_log("Error in handleDeleteDoctor: " . $e->getMessage());
        showMessage('error', 'حدث خطأ أثناء حذف الطبيب: ');
    }
}

// معالجة النماذج
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = cleanInput($_POST);
    
    switch ($action) {
        case 'add':
            handleAddDoctor($pdo, $data);
            break;
        case 'edit':
            handleEditDoctor($pdo, $data, $doctorId);
            break;
        case 'update_status':
            handleUpdateStatus($pdo, $data, $doctorId);
            break;
        case 'save_working_hours':
            saveDoctorWorkingHours($pdo, $data, $doctorId);
            header('Location: doctors.php?action=view&id=' . $doctorId . '&tab=working_hours');
            exit;
            break;
    }
}

// معالجة طلبات GET
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action'])) {
    if ($_GET['action'] === 'update_status' && isset($_GET['id']) && isset($_GET['employment_status'])) {
        handleUpdateStatus($pdo, ['employment_status' => $_GET['employment_status']], (int)$_GET['id']);
        header('Location: doctors.php');
        exit;
    } elseif ($_GET['action'] === 'delete' && isset($_GET['id'])) {
        handleDeleteDoctor($pdo, (int)$_GET['id']);
        header('Location: doctors.php');
        exit;
    }
}

// محاولة إنشاء جدول ساعات العمل
createWorkingHoursTableIfNotExists($pdo);

?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>إدارة الأطباء - مركز بي للتجميل و طب الاسنان</title>
    <link href="../../assets/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/css/all.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
    <style>
        .btn-group-sm .btn {
            padding: 0.25rem 0.5rem;
            font-size: 0.875rem;
        }
        .doctor-card {
            border: none;
            border-radius: 10px;
        }
        .stat-card {
            border: none;
            border-radius: 10px;
        }
        .status-badge {
            font-size: 0.8rem;
        }
        .doctor-avatar {
            width: 80px;
            height: 80px;
            border-radius: 50%;
            background: var(--primary-gradient);
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-size: 2rem;
            font-weight: bold;
            margin: 0 auto;
        }
        .working-hours-table th {
            background-color: var(--light);
            text-align: center;
            vertical-align: middle;
        }
        .working-hours-table td {
            vertical-align: middle;
        }
        .nav-tabs .nav-link {
            color: var(--text-color);
            border: none;
            padding: 0.75rem 1rem;
        }
        .nav-tabs .nav-link.active {
            color: var(--primary);
            background-color: var(--light);
            border-bottom: 3px solid var(--primary);
        }
    </style>
</head>
<body>
    <?php include '../../includes/header.php'; ?>

    <div class="container-fluid mt-4">
        <?php
        if (isset($_SESSION['message'])) {
            $message = $_SESSION['message'];
            $alertClass = $message['type'] === 'success' ? 'alert-success' : 'alert-danger';
            echo "<div class='alert {$alertClass} alert-dismissible fade show' role='alert'>
                    {$message['text']}
                    <button type='button' class='btn-close' data-bs-dismiss='alert'></button>
                  </div>";
            unset($_SESSION['message']);
        }

        switch ($action) {
            case 'add':
                showAddForm($pdo);
                break;
            case 'edit':
                showEditForm($pdo, $doctorId);
                break;
            case 'view':
                showDoctorDetails($pdo, $doctorId);
                break;
            default:
                showDoctorsList($pdo);
                break;
        }
        ?>
    </div>

    <script src="../../assets/js/jquery-3.7.1.min.js"></script>
    <script src="../../assets/js/bootstrap.bundle.min.js"></script>
    <script>
    function confirmDeactivate(doctorId) {
        if (confirm('هل أنت متأكد من إلغاء تفعيل هذا الطبيب؟')) {
            window.location.href = 'doctors.php?action=update_status&id=' + doctorId + '&employment_status=INACTIVE';
        }
    }

    function confirmActivate(doctorId) {
        if (confirm('هل أنت متأكد من تفعيل هذا الطبيب؟')) {
            window.location.href = 'doctors.php?action=update_status&id=' + doctorId + '&employment_status=ACTIVE';
        }
    }

    function confirmSuspend(doctorId) {
        if (confirm('هل أنت متأكد من تعليق هذا الطبيب؟')) {
            window.location.href = 'doctors.php?action=update_status&id=' + doctorId + '&employment_status=SUSPENDED';
        }
    }
    
    function confirmDelete(doctorId, doctorName) {
        if (confirm(`⚠️ هل أنت متأكد من حذف الطبيب "${doctorName}"؟ هذا الإجراء نهائي ولا يمكن التراجع عنه.`)) {
            window.location.href = 'doctors.php?action=delete&id=' + doctorId;
        }
    }
    
    function showTab(tabId) {
        const url = new URL(window.location);
        url.searchParams.set('tab', tabId);
        window.history.replaceState({}, '', url);
        
        document.querySelectorAll('.tab-pane').forEach(pane => {
            pane.classList.remove('show', 'active');
        });
        document.querySelectorAll('.nav-link').forEach(link => {
            link.classList.remove('active');
        });
        
        document.getElementById(tabId).classList.add('show', 'active');
        document.querySelector(`.nav-link[data-tab="${tabId}"]`).classList.add('active');
    }
    
    $(document).ready(function() {
        $('.day-toggle').change(function() {
            const isChecked = $(this).is(':checked');
            const row = $(this).closest('tr');
            row.find('.time-input, input[type="number"]').prop('disabled', !isChecked);
            
            if (isChecked) {
                const startTime = row.find('input[name*="start_time"]');
                const endTime = row.find('input[name*="end_time"]');
                if (!startTime.val()) startTime.val('09:00');
                if (!endTime.val()) endTime.val('17:00');
            }
        });
        
        $('.day-toggle:checked').each(function() {
            const row = $(this).closest('tr');
            row.find('.time-input, input[type="number"]').prop('disabled', false);
        });
    });
    </script>
</body>
</html>

<?php
// دوال العرض
function showDoctorsList($pdo) {
    $filters = [
        'search' => $_GET['search'] ?? '',
        'status' => $_GET['status'] ?? '',
        'department' => $_GET['department'] ?? ''
    ];
    
    $doctors = getDoctorsList($pdo, $filters);
    $allDepartments = getDepartments($pdo);
    
    $statusBadge = [
        'ACTIVE' => 'system-badge active',
        'INACTIVE' => 'system-badge disabled',
        'SUSPENDED' => 'system-badge pending'
    ];
    $statusText = [
        'ACTIVE' => 'نشط',
        'INACTIVE' => 'غير نشط',
        'SUSPENDED' => 'موقوف'
    ];
    ?>

    <!-- شريط البحث والتصفية -->
    <div class="card mb-4">
        <div class="card-body">
            <form method="GET" class="row g-3">
                <div class="col-md-3">
                    <input type="text" name="search" class="form-control" placeholder="بحث باسم الطبيب أو رقم الرخصة..." value="<?php echo htmlspecialchars($filters['search']); ?>">
                </div>
                <div class="col-md-2">
                    <select name="status" class="form-select">
                        <option value="">جميع الحالات</option>
                        <option value="ACTIVE" <?php echo $filters['status'] === 'ACTIVE' ? 'selected' : ''; ?>>نشط</option>
                        <option value="INACTIVE" <?php echo $filters['status'] === 'INACTIVE' ? 'selected' : ''; ?>>غير نشط</option>
                        <option value="SUSPENDED" <?php echo $filters['status'] === 'SUSPENDED' ? 'selected' : ''; ?>>موقوف</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <select name="department" class="form-select">
                        <option value="">جميع الأقسام</option>
                        <?php foreach ($allDepartments as $dept): ?>
                            <option value="<?php echo $dept['id']; ?>" <?php echo $filters['department'] == $dept['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($dept['department_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-primary w-100">
                        <i class="fas fa-search me-2"></i>بحث
                    </button>
                </div>
                <div class="col-md-3">
                    <a href="doctors.php" class="btn btn-secondary w-100">
                        <i class="fas fa-refresh me-2"></i>إعادة تعيين
                    </a>
                </div>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <h5 class="card-title mb-0">قائمة الأطباء</h5>
        </div>
        <div class="card-body">
            <?php if (empty($doctors)): ?>
                <div class="text-center py-4">
                    <i class="fas fa-user-md fa-3x text-muted mb-3"></i>
                    <h5 class="text-muted">لا توجد أطباء</h5>
                    <p class="text-muted">قم بإضافة أول طبيب للنظام</p>
                    <?php if (hasPermission('doctors', 'allow_add')): ?>
                    <a href="doctors.php?action=add" class="btn btn-primary">إضافة طبيب جديد</a>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr>
                                <th>الصورة</th>
                                <th>الطبيب</th>
                                <th>رقم الموظف</th>
                                <th>التخصص</th>
                                <th>القسم</th>
                                <th>رقم الرخصة</th>
                                <th>الحالة</th>
                                <th>الإجراءات</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($doctors as $doctor): ?>
                                <tr>
                                    <td>
                                        <div class="doctor-avatar">
                                            <?php 
                                            $firstChar = mb_substr($doctor['first_name'], 0, 1);
                                            $lastChar = mb_substr($doctor['last_name'], 0, 1);
                                            echo $firstChar . $lastChar;
                                            ?>
                                        </div>
                                    </td>
                                    <td>
                                        <strong><?php echo htmlspecialchars($doctor['first_name'] . ' ' . $doctor['last_name']); ?></strong>
                                        <?php if (!empty($doctor['job_title'])): ?>
                                        <br>
                                        <small class="text-muted"><?php echo htmlspecialchars($doctor['job_title']); ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <strong class="text-primary"><?php echo htmlspecialchars($doctor['employee_number']); ?></strong>
                                    </td>
                                    <td>
                                        <?php echo htmlspecialchars($doctor['specialization'] ?? '---'); ?>
                                    </td>
                                    <td>
                                        <?php echo htmlspecialchars($doctor['department_name'] ?? '---'); ?>
                                    </td>
                                    <td>
                                        <?php echo htmlspecialchars($doctor['medical_license_number'] ?? '---'); ?>
                                    </td>
                                    <td>
                                        <span class="<?php echo $statusBadge[$doctor['employment_status']] ?? 'system-badge disabled'; ?>">
                                            <?php echo $statusText[$doctor['employment_status']] ?? $doctor['employment_status']; ?>
                                        </span>
                                    </td>
                                    <td>
                                        <div class="btn-group btn-group-sm">
                                            <a href="doctors.php?action=view&id=<?php echo $doctor['id']; ?>" 
                                               class="btn btn-info" title="عرض التفاصيل">
                                                <i class="fas fa-eye"></i>
                                            </a>
                                            <?php if (hasPermission('doctors', 'allow_edit')): ?>
                                            <a href="doctors.php?action=edit&id=<?php echo $doctor['id']; ?>" 
                                               class="btn btn-warning" title="تعديل">
                                                <i class="fas fa-edit"></i>
                                            </a>
                                            <?php endif; ?>
                                            
                                            <?php if ($doctor['employment_status'] == 'ACTIVE' && hasPermission('doctors', 'allow_edit')): ?>
                                            <button onclick="confirmDeactivate(<?php echo $doctor['id']; ?>)" 
                                                    class="btn btn-secondary" title="إلغاء التفعيل">
                                                <i class="fas fa-user-times"></i>
                                            </button>
                                            <button onclick="confirmSuspend(<?php echo $doctor['id']; ?>)" 
                                                    class="btn btn-warning" title="تعليق">
                                                <i class="fas fa-user-slash"></i>
                                            </button>
                                            <?php endif; ?>
                                            
                                            <?php if ($doctor['employment_status'] == 'INACTIVE' && hasPermission('doctors', 'allow_edit')): ?>
                                            <button onclick="confirmActivate(<?php echo $doctor['id']; ?>)" 
                                                    class="btn btn-success" title="تفعيل">
                                                <i class="fas fa-user-check"></i>
                                            </button>
                                            <?php endif; ?>
                                            
                                            <?php if (hasPermission('doctors', 'allow_delete')): ?>
                                            <button onclick="confirmDelete(<?php echo $doctor['id']; ?>, '<?php echo htmlspecialchars($doctor['first_name'] . ' ' . $doctor['last_name']); ?>')" 
                                                    class="btn btn-danger" title="حذف">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <?php
}
function showAddForm($pdo) {
    if (!hasPermission('doctors', 'allow_add')) {
        showMessage('error', 'ليس لديك صلاحية لإضافة أطباء');
        header('Location: doctors.php');
        exit;
    }
    
    $departments = getDepartments($pdo);
    ?>
    <div class="container-fluid">

        <div class="row">
            <div class="col-md-8">
                <div class="form-card role-card card-item">
                    <div class="card-item-header">
                        <h5 class="mb-0"><i class="fas fa-user-md text-primary ms-2"></i>بيانات الطبيب</h5>
                    </div>
                    <div class="card-item-body">
                        <form method="POST" action="doctors.php?action=add" class="doctor-form">
                            <!-- نفس حقول النموذج السابقة -->
                            <div class="row">
                                <div class="col-md-4 mb-3">
                                    <label for="first_name" class="form-label">الاسم الأول *</label>
                                    <input type="text" class="form-control" id="first_name" name="first_name" required>
                                </div>
                                
                                <div class="col-md-4 mb-3">
                                    <label for="father_name" class="form-label">اسم الأب</label>
                                    <input type="text" class="form-control" id="father_name" name="father_name">
                                </div>
                                
                                <div class="col-md-4 mb-3">
                                    <label for="last_name" class="form-label">الاسم الأخير *</label>
                                    <input type="text" class="form-control" id="last_name" name="last_name" required>
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="national_id" class="form-label">رقم الهوية</label>
                                    <input type="text" class="form-control" id="national_id" name="national_id">
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="date_of_birth" class="form-label">تاريخ الميلاد</label>
                                    <input type="date" class="form-control" id="date_of_birth" name="date_of_birth">
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="gender" class="form-label">الجنس</label>
                                    <select class="form-select" id="gender" name="gender">
                                        <option value="">اختر الجنس</option>
                                        <option value="MALE">ذكر</option>
                                        <option value="FEMALE">أنثى</option>
                                    </select>
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="employee_type" class="form-label">نوع الموظف *</label>
                                    <select class="form-select" id="employee_type" name="employee_type" required>
                                        <option value="">اختر النوع</option>
                                        <option value="DOCTOR" selected>طبيب</option>
                                        <option value="NURSE">ممرض</option>
                                        <option value="ADMIN">إداري</option>
                                        <option value="RECEPTIONIST">موظف استقبال</option>
                                    </select>
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="phone" class="form-label">هاتف</label>
                                    <input type="text" class="form-control" id="phone" name="phone">
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="mobile" class="form-label">جوال</label>
                                    <input type="text" class="form-control" id="mobile" name="mobile">
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="email" class="form-label">البريد الإلكتروني</label>
                                    <input type="email" class="form-control" id="email" name="email">
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="department_id" class="form-label">القسم *</label>
                                    <select class="form-select" id="department_id" name="department_id" required>
                                        <option value="">اختر القسم</option>
                                        <?php foreach ($departments as $department): ?>
                                            <option value="<?php echo $department['id']; ?>">
                                                <?php echo htmlspecialchars($department['department_name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="job_title" class="form-label">المسمى الوظيفي</label>
                                    <input type="text" class="form-control" id="job_title" name="job_title">
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="specialization" class="form-label">التخصص</label>
                                    <input type="text" class="form-control" id="specialization" name="specialization">
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="medical_license_number" class="form-label">رقم الرخصة الطبية</label>
                                    <input type="text" class="form-control" id="medical_license_number" name="medical_license_number">
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="hire_date" class="form-label">تاريخ التعيين</label>
                                    <input type="date" class="form-control" id="hire_date" name="hire_date">
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="salary" class="form-label">الراتب</label>
                                    <input type="number" step="0.01" class="form-control" id="salary" name="salary">
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="employment_status" class="form-label">حالة التوظيف</label>
                                    <select class="form-select" id="employment_status" name="employment_status">
                                        <option value="ACTIVE" selected>نشط</option>
                                        <option value="INACTIVE">غير نشط</option>
                                        <option value="SUSPENDED">موقوف</option>
                                    </select>
                                </div>
                                
                                <div class="col-12 mb-3">
                                    <label for="address" class="form-label">العنوان</label>
                                    <textarea class="form-control" id="address" name="address" rows="2"></textarea>
                                </div>
                                
                                <div class="col-12 mb-3">
                                    <label for="qualifications" class="form-label">المؤهلات</label>
                                    <textarea class="form-control" id="qualifications" name="qualifications" rows="3" placeholder="المؤهلات العلمية والدورات التدريبية..."></textarea>
                                </div>
                            </div>
                            
                            <div class="d-flex gap-2">
                                <button type="submit" class="btn btn-primary">
                                    <i class="fas fa-save me-2"></i>حفظ الطبيب
                                </button>
                                <a href="doctors.php" class="btn btn-secondary">إلغاء</a>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
            
            <div class="col-md-4">
                <div class="form-card role-card card-item">
                    <div class="card-item-header">
                        <h6 class="mb-0"><i class="fas fa-info-circle text-info ms-2"></i>معلومات مهمة</h6>
                    </div>
                    <div class="card-item-body">
                        <div class="alert alert-info">
                            <h6><i class="fas fa-info-circle me-2"></i>تعليمات:</h6>
                            <ul class="mb-0 ps-3">
                                <li>الحقول المميزة بـ * إجبارية</li>
                                <li>رقم الموظف سيتم إنشاؤه تلقائياً</li>
                                <li>يجب اختيار نوع الموظف كـ "طبيب"</li>
                                <li>رقم الرخصة الطبية مهم للممارسة</li>
                                <li>سيتم إنشاء ساعات عمل افتراضية تلقائياً</li>
                            </ul>
                        </div>
                        
                        <div class="alert alert-warning">
                            <h6><i class="fas fa-exclamation-triangle me-2"></i>ملاحظات:</h6>
                            <ul class="mb-0 ps-3">
                                <li>يمكن تعديل ساعات العمل لاحقاً من صفحة تفاصيل الطبيب</li>
                                <li>ساعات العمل الافتراضية: من 9 صباحاً إلى 5 مساءً (ما عدا الجمعة)</li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php
}

function showEditForm($pdo, $doctorId) {
    if (!hasPermission('doctors', 'allow_edit')) {
        showMessage('error', 'ليس لديك صلاحية لتعديل بيانات الأطباء');
        header('Location: doctors.php');
        exit;
    }
    
    $doctor = getDoctorById($pdo, $doctorId);
    
    if (!$doctor) {
        showMessage('error', 'الطبيب غير موجود');
        header('Location: doctors.php');
        exit;
    }
    
    $departments = getDepartments($pdo);
    ?>
    <div class="container-fluid">

        <div class="row">
            <div class="col-md-8">
                <div class="form-card role-card card-item">
                    <div class="card-item-header">
                        <h5 class="mb-0"><i class="fas fa-edit text-warning ms-2"></i>تعديل بيانات الطبيب</h5>
                    </div>
                    <div class="card-item-body">
                        <form method="POST" action="doctors.php?action=edit&id=<?php echo $doctorId; ?>" class="doctor-form">
                            <!-- نفس حقول النموذج السابقة مع تعبئة القيم -->
                            <div class="row">
                                <div class="col-md-4 mb-3">
                                    <label for="first_name" class="form-label">الاسم الأول *</label>
                                    <input type="text" class="form-control" id="first_name" name="first_name" 
                                           value="<?php echo htmlspecialchars($doctor['first_name']); ?>" required>
                                </div>
                                
                                <div class="col-md-4 mb-3">
                                    <label for="father_name" class="form-label">اسم الأب</label>
                                    <input type="text" class="form-control" id="father_name" name="father_name"
                                           value="<?php echo htmlspecialchars($doctor['father_name'] ?? ''); ?>">
                                </div>
                                
                                <div class="col-md-4 mb-3">
                                    <label for="last_name" class="form-label">الاسم الأخير *</label>
                                    <input type="text" class="form-control" id="last_name" name="last_name" 
                                           value="<?php echo htmlspecialchars($doctor['last_name']); ?>" required>
                                </div>
                                
                                <!-- باقي الحقول بنفس الشكل مع تعبئة القيم -->
                                <div class="col-md-6 mb-3">
                                    <label for="national_id" class="form-label">رقم الهوية</label>
                                    <input type="text" class="form-control" id="national_id" name="national_id"
                                           value="<?php echo htmlspecialchars($doctor['national_id'] ?? ''); ?>">
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="date_of_birth" class="form-label">تاريخ الميلاد</label>
                                    <input type="date" class="form-control" id="date_of_birth" name="date_of_birth"
                                           value="<?php echo htmlspecialchars($doctor['date_of_birth'] ?? ''); ?>">
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="gender" class="form-label">الجنس</label>
                                    <select class="form-select" id="gender" name="gender">
                                        <option value="">اختر الجنس</option>
                                        <option value="MALE" <?php echo ($doctor['gender'] ?? '') === 'MALE' ? 'selected' : ''; ?>>ذكر</option>
                                        <option value="FEMALE" <?php echo ($doctor['gender'] ?? '') === 'FEMALE' ? 'selected' : ''; ?>>أنثى</option>
                                    </select>
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="employee_type" class="form-label">نوع الموظف *</label>
                                    <select class="form-select" id="employee_type" name="employee_type" required>
                                        <option value="">اختر النوع</option>
                                        <option value="DOCTOR" <?php echo ($doctor['employee_type'] ?? '') === 'DOCTOR' ? 'selected' : ''; ?>>طبيب</option>
                                        <option value="NURSE" <?php echo ($doctor['employee_type'] ?? '') === 'NURSE' ? 'selected' : ''; ?>>ممرض</option>
                                        <option value="ADMIN" <?php echo ($doctor['employee_type'] ?? '') === 'ADMIN' ? 'selected' : ''; ?>>إداري</option>
                                        <option value="RECEPTIONIST" <?php echo ($doctor['employee_type'] ?? '') === 'RECEPTIONIST' ? 'selected' : ''; ?>>موظف استقبال</option>
                                    </select>
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="phone" class="form-label">هاتف</label>
                                    <input type="text" class="form-control" id="phone" name="phone"
                                           value="<?php echo htmlspecialchars($doctor['phone'] ?? ''); ?>">
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="mobile" class="form-label">جوال</label>
                                    <input type="text" class="form-control" id="mobile" name="mobile"
                                           value="<?php echo htmlspecialchars($doctor['mobile'] ?? ''); ?>">
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="email" class="form-label">البريد الإلكتروني</label>
                                    <input type="email" class="form-control" id="email" name="email"
                                           value="<?php echo htmlspecialchars($doctor['email'] ?? ''); ?>">
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="department_id" class="form-label">القسم *</label>
                                    <select class="form-select" id="department_id" name="department_id" required>
                                        <option value="">اختر القسم</option>
                                        <?php foreach ($departments as $department): ?>
                                            <option value="<?php echo $department['id']; ?>" 
                                                <?php echo ($doctor['department_id'] ?? '') == $department['id'] ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($department['department_name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="job_title" class="form-label">المسمى الوظيفي</label>
                                    <input type="text" class="form-control" id="job_title" name="job_title"
                                           value="<?php echo htmlspecialchars($doctor['job_title'] ?? ''); ?>">
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="specialization" class="form-label">التخصص</label>
                                    <input type="text" class="form-control" id="specialization" name="specialization"
                                           value="<?php echo htmlspecialchars($doctor['specialization'] ?? ''); ?>">
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="medical_license_number" class="form-label">رقم الرخصة الطبية</label>
                                    <input type="text" class="form-control" id="medical_license_number" name="medical_license_number"
                                           value="<?php echo htmlspecialchars($doctor['medical_license_number'] ?? ''); ?>">
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="hire_date" class="form-label">تاريخ التعيين</label>
                                    <input type="date" class="form-control" id="hire_date" name="hire_date"
                                           value="<?php echo htmlspecialchars($doctor['hire_date'] ?? ''); ?>">
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="salary" class="form-label">الراتب</label>
                                    <input type="number" step="0.01" class="form-control" id="salary" name="salary"
                                           value="<?php echo htmlspecialchars($doctor['salary'] ?? ''); ?>">
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="employment_status" class="form-label">حالة التوظيف</label>
                                    <select class="form-select" id="employment_status" name="employment_status">
                                        <option value="ACTIVE" <?php echo ($doctor['employment_status'] ?? '') === 'ACTIVE' ? 'selected' : ''; ?>>نشط</option>
                                        <option value="INACTIVE" <?php echo ($doctor['employment_status'] ?? '') === 'INACTIVE' ? 'selected' : ''; ?>>غير نشط</option>
                                        <option value="SUSPENDED" <?php echo ($doctor['employment_status'] ?? '') === 'SUSPENDED' ? 'selected' : ''; ?>>موقوف</option>
                                    </select>
                                </div>
                                
                                <div class="col-12 mb-3">
                                    <label for="address" class="form-label">العنوان</label>
                                    <textarea class="form-control" id="address" name="address" rows="2"><?php echo htmlspecialchars($doctor['address'] ?? ''); ?></textarea>
                                </div>
                                
                                <div class="col-12 mb-3">
                                    <label for="qualifications" class="form-label">المؤهلات</label>
                                    <textarea class="form-control" id="qualifications" name="qualifications" rows="3"><?php echo htmlspecialchars($doctor['qualifications'] ?? ''); ?></textarea>
                                </div>
                            </div>
                            
                            <div class="d-flex gap-2">
                                <button type="submit" class="btn btn-warning">
                                    <i class="fas fa-save me-2"></i>تحديث البيانات
                                </button>
                                <a href="doctors.php" class="btn btn-secondary">إلغاء</a>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-md-4">
                <div class="form-card role-card card-item">
                    <div class="card-item-header">
                        <h6 class="mb-0"><i class="fas fa-info-circle text-info ms-2"></i>معلومات الطبيب</h6>
                    </div>
                    <div class="card-item-body">
                        <div class="text-center mb-4">
                            <div class="doctor-avatar mb-3">
                                <?php 
                                $firstChar = mb_substr($doctor['first_name'], 0, 1);
                                $lastChar = mb_substr($doctor['last_name'], 0, 1);
                                echo $firstChar . $lastChar;
                                ?>
                            </div>
                            <h5><?php echo htmlspecialchars($doctor['first_name'] . ' ' . $doctor['last_name']); ?></h5>
                            <p class="text-muted"><?php echo htmlspecialchars($doctor['employee_number']); ?></p>
                        </div>
                        
                        <div class="doctor-info">
                            <div class="mb-3">
                                <strong><i class="fas fa-calendar me-2"></i>تاريخ الإضافة:</strong>
                                <span class="text-muted"><?php echo formatDateTime($doctor['created_at']); ?></span>
                            </div>
                            
                            <div class="mb-3">
                                <strong><i class="fas fa-edit me-2"></i>آخر تحديث:</strong>
                                <span class="text-muted"><?php echo formatDateTime($doctor['updated_at']); ?></span>
                            </div>
                            
                            <div class="mb-3">
                                <strong><i class="fas fa-building me-2"></i>القسم:</strong>
                                <span class="text-muted"><?php echo htmlspecialchars($doctor['department_name'] ?? '---'); ?></span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php
}

function showDoctorDetails($pdo, $doctorId) {
    $doctor = getDoctorById($pdo, $doctorId);
    
    if (!$doctor) {
        showMessage('error', 'الطبيب غير موجود');
        header('Location: doctors.php');
        exit;
    }
    
    $workingHours = getDoctorWorkingHours($pdo, $doctorId);
    $activeTab = $_GET['tab'] ?? 'info';
    
    $statusBadge = [
        'ACTIVE' => 'system-badge active',
        'INACTIVE' => 'system-badge disabled',
        'SUSPENDED' => 'system-badge pending'
    ];
    $statusText = [
        'ACTIVE' => 'نشط',
        'INACTIVE' => 'غير نشط',
        'SUSPENDED' => 'موقوف'
    ];
    
    $arabicDays = [
        'SATURDAY' => 'السبت', 'SUNDAY' => 'الأحد', 'MONDAY' => 'الإثنين',
        'TUESDAY' => 'الثلاثاء', 'WEDNESDAY' => 'الأربعاء', 'THURSDAY' => 'الخميس', 'FRIDAY' => 'الجمعة'
    ];
    ?>
    <div class="container-fluid">

        <!-- التبويبات -->
        <div class="card">
            <div class="card-header bg-light">
                <ul class="nav nav-tabs card-header-tabs" id="doctorTabs" role="tablist">
                    <li class="nav-item">
                        <button class="nav-link <?php echo $activeTab === 'info' ? 'active' : ''; ?>" 
                                data-tab="info" onclick="showTab('info')">
                            <i class="fas fa-info-circle me-2"></i>المعلومات الأساسية
                        </button>
                    </li>
                    <li class="nav-item">
                        <button class="nav-link <?php echo $activeTab === 'working_hours' ? 'active' : ''; ?>" 
                                data-tab="working_hours" onclick="showTab('working_hours')">
                            <i class="fas fa-clock me-2"></i>ساعات العمل
                        </button>
                    </li>
                </ul>
            </div>
            <div class="card-body">
                <div class="tab-content">
                    <!-- المعلومات الأساسية -->
                    <div class="tab-pane fade <?php echo $activeTab === 'info' ? 'show active' : ''; ?>" id="info">
                        <div class="row">
                            <div class="col-md-4">
                                <div class="card doctor-card shadow-sm">
                                    <div class="card-body text-center">
                                        <div class="doctor-avatar mb-3">
                                            <?php 
                                            $firstChar = mb_substr($doctor['first_name'], 0, 1);
                                            $lastChar = mb_substr($doctor['last_name'], 0, 1);
                                            echo $firstChar . $lastChar;
                                            ?>
                                        </div>
                                        <h6><?php echo htmlspecialchars($doctor['first_name'] . ' ' . $doctor['last_name']); ?></h6>
                                        <p class="text-muted"><?php echo htmlspecialchars($doctor['employee_number']); ?></p>
                                        
                                        <?php if (!empty($doctor['specialization'])): ?>
                                        <p class="text-success"><strong>التخصص:</strong> <?php echo htmlspecialchars($doctor['specialization']); ?></p>
                                        <?php endif; ?>
                                        
                                        <div class="mt-3">
                                            <span class="fs-6 <?php echo $statusBadge[$doctor['employment_status']] ?? 'system-badge disabled'; ?>">
                                                <?php echo $statusText[$doctor['employment_status']] ?? $doctor['employment_status']; ?>
                                            </span>
                                        </div>
                                    </div>
                                </div>
                                
                                <div class="card doctor-card shadow-sm mt-4">
                                    <div class="card-header bg-info text-white">
                                        <h6 class="card-title mb-0">معلومات الاتصال</h6>
                                    </div>
                                    <div class="card-body">
                                        <?php if (!empty($doctor['mobile'])): ?>
                                        <div class="mb-2">
                                            <i class="fas fa-mobile-alt text-success me-2"></i>
                                            <a href="tel:<?php echo htmlspecialchars($doctor['mobile']); ?>"><?php echo htmlspecialchars($doctor['mobile']); ?></a>
                                        </div>
                                        <?php endif; ?>
                                        
                                        <?php if (!empty($doctor['phone'])): ?>
                                        <div class="mb-2">
                                            <i class="fas fa-phone text-success me-2"></i>
                                            <a href="tel:<?php echo htmlspecialchars($doctor['phone']); ?>"><?php echo htmlspecialchars($doctor['phone']); ?></a>
                                        </div>
                                        <?php endif; ?>
                                        
                                        <?php if (!empty($doctor['email'])): ?>
                                        <div class="mb-2">
                                            <i class="fas fa-envelope text-success me-2"></i>
                                            <a href="mailto:<?php echo htmlspecialchars($doctor['email']); ?>"><?php echo htmlspecialchars($doctor['email']); ?></a>
                                        </div>
                                        <?php endif; ?>
                                        
                                        <?php if (!empty($doctor['address'])): ?>
                                        <div class="mb-2">
                                            <i class="fas fa-map-marker-alt text-success me-2"></i>
                                            <?php echo htmlspecialchars($doctor['address']); ?>
                                        </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="col-md-8">
                                <div class="card doctor-card shadow-sm">
                                    <div class="card-header bg-primary text-white">
                                        <h6 class="card-title mb-0">البيانات الشخصية والمهنية</h6>
                                    </div>
                                    <div class="card-body">
                                        <div class="row">
                                            <div class="col-md-6 mb-3">
                                                <strong>الاسم الكامل:</strong>
                                                <p class="text-muted"><?php echo htmlspecialchars($doctor['first_name'] . ' ' . ($doctor['father_name'] ? $doctor['father_name'] . ' ' : '') . $doctor['last_name']); ?></p>
                                            </div>
                                            
                                            <div class="col-md-6 mb-3">
                                                <strong>رقم الهوية:</strong>
                                                <p class="text-muted"><?php echo htmlspecialchars($doctor['national_id'] ?? '---'); ?></p>
                                            </div>
                                            
                                            <div class="col-md-6 mb-3">
                                                <strong>تاريخ الميلاد:</strong>
                                                <p class="text-muted"><?php echo formatDate($doctor['date_of_birth']); ?></p>
                                            </div>
                                            
                                            <div class="col-md-6 mb-3">
                                                <strong>الجنس:</strong>
                                                <p class="text-muted"><?php echo ($doctor['gender'] == 'MALE') ? 'ذكر' : (($doctor['gender'] == 'FEMALE') ? 'أنثى' : '---'); ?></p>
                                            </div>
                                            
                                            <div class="col-md-6 mb-3">
                                                <strong>القسم:</strong>
                                                <p class="text-muted"><?php echo htmlspecialchars($doctor['department_name'] ?? '---'); ?></p>
                                            </div>
                                            
                                            <div class="col-md-6 mb-3">
                                                <strong>المسمى الوظيفي:</strong>
                                                <p class="text-muted"><?php echo htmlspecialchars($doctor['job_title'] ?? '---'); ?></p>
                                            </div>
                                            
                                            <div class="col-md-6 mb-3">
                                                <strong>رقم الرخصة الطبية:</strong>
                                                <p class="text-muted"><?php echo htmlspecialchars($doctor['medical_license_number'] ?? '---'); ?></p>
                                            </div>
                                            
                                            <div class="col-md-6 mb-3">
                                                <strong>تاريخ التعيين:</strong>
                                                <p class="text-muted"><?php echo formatDate($doctor['hire_date']); ?></p>
                                            </div>
                                            
                                            <div class="col-md-6 mb-3">
                                                <strong>الراتب:</strong>
                                                <p class="text-muted"><?php echo !empty($doctor['salary']) ? formatCurrency($doctor['salary']) : '---'; ?></p>
                                            </div>
                                            
                                            <?php if (!empty($doctor['qualifications'])): ?>
                                            <div class="col-12 mb-3">
                                                <strong>المؤهلات:</strong>
                                                <p class="text-muted"><?php echo nl2br(htmlspecialchars($doctor['qualifications'])); ?></p>
                                            </div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                                
                                <div class="card doctor-card shadow-sm mt-4">
                                    <div class="card-header bg-secondary text-white">
                                        <h6 class="card-title mb-0">معلومات النظام</h6>
                                    </div>
                                    <div class="card-body">
                                        <div class="row">
                                            <div class="col-md-6">
                                                <strong>تاريخ الإنشاء:</strong>
                                                <p class="text-muted"><?php echo formatDateTime($doctor['created_at']); ?></p>
                                            </div>
                                            <div class="col-md-6">
                                                <strong>آخر تحديث:</strong>
                                                <p class="text-muted"><?php echo formatDateTime($doctor['updated_at']); ?></p>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <!-- ساعات العمل -->
                    <div class="tab-pane fade <?php echo $activeTab === 'working_hours' ? 'show active' : ''; ?>" id="working_hours">
                        <div class="card">
                            <div class="card-header bg-info text-white">
                                <h5 class="card-title mb-0">
                                    <i class="fas fa-clock me-2"></i>ساعات عمل الطبيب
                                </h5>
                            </div>
                            <div class="card-body">
                                <form method="POST" action="doctors.php?action=save_working_hours&id=<?php echo $doctorId; ?>">
                                    <div class="table-responsive">
                                        <table class="table table-bordered working-hours-table">
                                            <thead class="table-light">
                                                <tr class="text-center">
                                                    <th width="20%">اليوم</th>
                                                    <th width="10%">الحالة</th>
                                                    <th width="20%">وقت البدء</th>
                                                    <th width="20%">وقت الانتهاء</th>
                                                    <th width="15%">الحد الأقصى للمواعيد</th>
                                                    <th width="15%">الفترة بين المواعيد</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($workingHours as $hours): 
                                                    $dayKey = $hours['day_of_week'];
                                                    $dayName = $arabicDays[$dayKey] ?? $dayKey;
                                                ?>
                                                <tr class="text-center">
                                                    <td><strong><?php echo $dayName; ?></strong></td>
                                                    <td>
                                                        <div class="form-check form-switch d-inline-block">
                                                            <input class="form-check-input day-toggle" type="checkbox" 
                                                                   name="is_active[<?php echo $dayKey; ?>]" 
                                                                   value="1" 
                                                                   <?php echo $hours['is_active'] ? 'checked' : ''; ?>>
                                                        </div>
                                                    </td>
                                                    <td>
                                                        <input type="time" class="form-control time-input" 
                                                               name="start_time[<?php echo $dayKey; ?>]" 
                                                               value="<?php echo substr($hours['start_time'], 0, 5); ?>"
                                                               <?php echo !$hours['is_active'] ? 'disabled' : ''; ?>>
                                                    </td>
                                                    <td>
                                                        <input type="time" class="form-control time-input" 
                                                               name="end_time[<?php echo $dayKey; ?>]" 
                                                               value="<?php echo substr($hours['end_time'], 0, 5); ?>"
                                                               <?php echo !$hours['is_active'] ? 'disabled' : ''; ?>>
                                                    </td>
                                                    <td>
                                                        <input type="number" class="form-control" 
                                                               name="max_appointments[<?php echo $dayKey; ?>]" 
                                                               value="<?php echo $hours['max_appointments_per_day']; ?>"
                                                               min="1" max="100"
                                                               <?php echo !$hours['is_active'] ? 'disabled' : ''; ?>>
                                                    </td>
                                                    <td>
                                                        <input type="number" class="form-control" 
                                                               name="appointment_interval[<?php echo $dayKey; ?>]" 
                                                               value="<?php echo $hours['appointment_interval']; ?>"
                                                               min="5" max="60" step="5"
                                                               <?php echo !$hours['is_active'] ? 'disabled' : ''; ?>>
                                                     </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                    
                                    <div class="alert alert-info mt-3">
                                        <i class="fas fa-info-circle me-2"></i>
                                        <strong>ملاحظات:</strong>
                                        <ul class="mb-0 mt-2">
                                            <li>يمكنك تفعيل أو تعطيل أي يوم باستخدام زر التبديل</li>
                                            <li>سيتم تعطيل الحقول تلقائياً للأيام المعطلة</li>
                                            <li>الحد الأقصى للمواعيد: عدد المواعيد المسموح بها في اليوم الواحد</li>
                                            <li>الفترة بين المواعيد: المدة بالدقائق بين كل موعد والموعد التالي</li>
                                        </ul>
                                    </div>
                                    
                                    <?php if (hasPermission('doctors', 'allow_edit')): ?>
                                    <div class="d-flex gap-2 mt-4">
                                        <button type="submit" class="btn btn-primary">
                                            <i class="fas fa-save me-2"></i>حفظ ساعات العمل
                                        </button>
                                        <a href="doctors.php?action=view&id=<?php echo $doctorId; ?>" class="btn btn-secondary">إلغاء</a>
                                    </div>
                                    <?php endif; ?>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php
}
?>