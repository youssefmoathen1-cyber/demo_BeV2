<?php
// pages/appointments/appointments.php - إدارة المواعيد مع نظام ساعات العمل والبحث عن المرضى

ob_start();
require_once '../../config/config.php';
require_once '../../includes/functions.php';
require_once '../../includes/whatsapp_notifier.php';
require_once __DIR__ . '/appointments_helper.php';

// بداية الجلسة إذا لم تكن بدأت
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    header('Location: ../../auth/login.php');
    exit;
}

canView('appointments') or die('ليس لديك صلاحية لعرض المواعيد');

// الحصول على إجراء الطلب
$action = $_GET['action'] ?? 'list';
$appointmentId = $_GET['id'] ?? 0;
$patientId = $_GET['patient_id'] ?? 0;
$doctorId = $_GET['doctor_id'] ?? 0;


/**
 * إنشاء رقم زيارة جديد
 */
function generateVisitNumberFromAppointment() {
    global $pdo;
    
    try {
        $year = date('Y');
        
        $stmt = $pdo->prepare("SELECT visit_number FROM patient_visits WHERE visit_number LIKE ? ORDER BY id DESC LIMIT 1");
        $pattern = "VISIT-{$year}-%";
        $stmt->execute([$pattern]);
        $lastVisit = $stmt->fetch();
        
        if ($lastVisit && isset($lastVisit['visit_number'])) {
            $parts = explode('-', $lastVisit['visit_number']);
            $lastNumber = isset($parts[2]) ? intval($parts[2]) : 0;
            $newNumber = str_pad($lastNumber + 1, 4, '0', STR_PAD_LEFT);
        } else {
            $newNumber = '0001';
        }
        
        return "VISIT-{$year}-{$newNumber}";
        
    } catch (Exception $e) {
        error_log("Error generating visit number: " . $e->getMessage());
        return "VISIT-" . date('Y') . "-" . rand(1000, 9999);
    }
}

/**
 * إنشاء زيارة تلقائياً من الموعد المكتمل
 */
function createVisitFromAppointment($appointmentId) {
    global $pdo, $_SESSION;
    
    try {
        error_log("=== createVisitFromAppointment START ===");
        
        // 1. جلب بيانات الموعد
        $stmt = $pdo->prepare("
            SELECT a.*, p.patient_number 
            FROM appointments a 
            JOIN patients p ON a.patient_id = p.id 
            WHERE a.id = ?
        ");
        $stmt->execute([$appointmentId]);
        $appointment = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$appointment) {
            error_log("ERROR: Appointment not found: " . $appointmentId);
            return false;
        }
        
        error_log("Appointment found: " . print_r($appointment, true));
        
        // 2. التحقق من عدم وجود زيارة مسبقة
        $checkStmt = $pdo->prepare("SELECT id FROM patient_visits WHERE appointment_id = ?");
        $checkStmt->execute([$appointmentId]);
        if ($checkStmt->fetch()) {
            error_log("Visit already exists for appointment: " . $appointmentId);
            return true;
        }
        
        // 3. إنشاء رقم الزيارة
        $visitNumber = generateVisitNumberFromAppointment();
        error_log("Visit number: " . $visitNumber);
        
        // 4. إدراج الزيارة - استخدم استعلام بسيط أولاً للاختبار
        $sql = "INSERT INTO patient_visits SET
            visit_number = :visit_number,
            patient_id = :patient_id,
            doctor_id = :doctor_id,
            department_id = :department_id,
            appointment_id = :appointment_id,
            treatment_plan_item_id = :treatment_plan_item_id,
            visit_date = :visit_date,
            checkin_time = :checkin_time,
            visit_type = 'APPOINTMENT',
            status = 'IN_PROGRESS',
            notes = :notes,
            created_by = :created_by,
            created_at = NOW()";
        
        $insertStmt = $pdo->prepare($sql);
        
        $result = $insertStmt->execute([
            ':visit_number' => $visitNumber,
            ':patient_id' => $appointment['patient_id'],
            ':doctor_id' => $appointment['doctor_id'],
            ':department_id' => $appointment['department_id'],
            ':appointment_id' => $appointmentId,
            ':treatment_plan_item_id' => $appointment['treatment_plan_item_id'] ?? null,
            ':visit_date' => date('Y-m-d'),
            ':checkin_time' => date('Y-m-d H:i:s'),
            ':notes' => $appointment['notes'] ?? null,
            ':created_by' => $_SESSION['user_id']
        ]);
        
        if (!$result) {
            $error = $insertStmt->errorInfo();
            error_log("SQL Error: " . print_r($error, true));
            throw new Exception('فشل في إنشاء الزيارة: ' . ($error[2] ?? 'خطأ غير معروف'));
        }
        
        $visitId = $pdo->lastInsertId();
        error_log("SUCCESS: Visit created - ID: $visitId, Number: $visitNumber");
        
        // 5. إضافة الخدمة إلى visit_services (إذا وجدت)
        if (!empty($appointment['service_id'])) {
            // جلب سعر الخدمة
            $serviceStmt = $pdo->prepare("SELECT price FROM services WHERE id = ?");
            $serviceStmt->execute([$appointment['service_id']]);
            $service = $serviceStmt->fetch();
            $servicePrice = $service['price'] ?? 0;
            
            $serviceSql = "INSERT INTO visit_services SET
                visit_id = :visit_id,
                service_id = :service_id,
                quantity = 1,
                unit_price = :unit_price,
                total_price = :total_price,
                final_price = :final_price,
                currency = 'USD',
                notes = :notes,
                created_by = :created_by,
                created_at = NOW(),
                updated_at = NOW()";
            
            $serviceInsert = $pdo->prepare($serviceSql);
            $serviceInsert->execute([
                ':visit_id' => $visitId,
                ':service_id' => $appointment['service_id'],
                ':unit_price' => 0,
                ':total_price' => 0,
                ':final_price' => 0,
                ':notes' => 'تمت الإضافة تلقائياً من الموعد: ' . $appointment['appointment_number'],
                ':created_by' => $_SESSION['user_id']
            ]);
            
            error_log("Service added to visit with zero value - Service ID: {$appointment['service_id']}");
        }
        
        return true;
        
    } catch (Exception $e) {
        error_log("ERROR in createVisitFromAppointment: " . $e->getMessage());
        return false;
    }
}

/**
 * إكمال الموعد وإنشاء زيارة مرتبطة
 */
function handleCompleteAppointment($appointmentId) {
    global $pdo, $permissionsManager, $userPermissions;
    
    if (!$permissionsManager->canEdit('appointments', $userPermissions, $_SESSION['user_id'])) {
        $_SESSION['message'] = ['type' => 'error', 'text' => 'ليس لديك صلاحية لإكمال المواعيد'];
        return false;
    }

    if (!canEditResource('appointment', (int)$appointmentId)) {
        $_SESSION['message'] = ['type' => 'error', 'text' => 'لا تملك صلاحية تعديل هذا الموعد'];
        return false;
    }

    try {
        $pdo->beginTransaction();

        // تحديث حالة الموعد
        $updateStmt = $pdo->prepare("UPDATE appointments SET status = 'COMPLETED', updated_at = NOW() WHERE id = ?");
        $updateResult = $updateStmt->execute([$appointmentId]);
        
        if (!$updateResult) {
            throw new Exception('فشل في تحديث حالة الموعد');
        }
        
        // إنشاء الزيارة
        $visitCreated = createVisitFromAppointment($appointmentId);
        
        if ($visitCreated) {
            $pdo->commit();
            
            // إشعار الطبيب
            $appStmt = $pdo->prepare("SELECT * FROM appointments WHERE id = ?");
            $appStmt->execute([$appointmentId]);
            $appData = $appStmt->fetch(PDO::FETCH_ASSOC);
            if ($appData) {
                $appData['status'] = 'COMPLETED';
                notifyDoctorAppointment($pdo, $appData['doctor_id'], 'complete', $appData, (int)$_SESSION['user_id']);
            }
            
            // جلب رقم الزيارة
            $visitStmt = $pdo->prepare("SELECT visit_number FROM patient_visits WHERE appointment_id = ? ORDER BY id DESC LIMIT 1");
            $visitStmt->execute([$appointmentId]);
            $visit = $visitStmt->fetch();
            
            if ($visit) {
                $_SESSION['message'] = [
                    'type' => 'success',
                    'text' => '✓ تم إكمال الموعد وإنشاء زيارة تلقائياً برقم: ' . $visit['visit_number']
                ];
            } else {
                $_SESSION['message'] = ['type' => 'success', 'text' => '✓ تم إكمال الموعد وإنشاء زيارة تلقائياً'];
            }
            return true;
        } else {
            throw new Exception('فشل في إنشاء الزيارة المرتبطة');
        }
        
    } catch (Exception $e) {
        $pdo->rollBack();
        error_log("Error completing appointment: " . $e->getMessage());
        $_SESSION['message'] = ['type' => 'error', 'text' => 'حدث خطأ أثناء إكمال الموعد: '];
        return false;
    }
}
/**
 * التحقق من وجود جدول ساعات العمل
 */
function checkWorkingHoursTable2() {
    global $pdo;
    try {
        $result = $pdo->query("SHOW TABLES LIKE 'doctor_working_hours'");
        return $result->rowCount() > 0;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * إنشاء جدول ساعات العمل إذا لم يكن موجوداً
 */
function createWorkingHoursTableIfNotExists2() {
    global $pdo;
    
    try {
        $tableExists = checkWorkingHoursTable2();
        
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
                    KEY `idx_doctor_id` (`doctor_id`),
                    KEY `idx_day_of_week` (`day_of_week`)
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

createWorkingHoursTableIfNotExists2();









function sendDoctorNotification($doctorId, $appointmentId, $type, $title, $message) {
    global $pdo;
    
    try {
        $stmt = $pdo->prepare("
            INSERT INTO doctor_notifications (doctor_id, appointment_id, notification_type, title, message) 
            VALUES (?, ?, ?, ?, ?)
        ");
        return $stmt->execute([$doctorId, $appointmentId, $type, $title, $message]);
    } catch (Exception $e) {
        error_log("Error sending notification: " . $e->getMessage());
        return false;
    }
}

function canViewAllData($userId, $permissionsManager) {
    if ($permissionsManager->isUserSuperAdmin($userId)) {
        return true;
    }
    
    try {
        global $pdo;
        $stmt = $pdo->prepare("SELECT role_id FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $user = $stmt->fetch();
        
        if ($user) {
            $allowedRoles = [1, 2, 5, 6]; // super_admin, admin, receptionist, accountant
            if (in_array($user['role_id'], $allowedRoles)) {
                return true;
            }
        }
    } catch (Exception $e) {
        error_log("Error checking user role: " . $e->getMessage());
    }
    
    return false;
}



function getFilteredAppointments($filters = []) {
    global $pdo, $_SESSION, $permissionsManager;
    
    try {
        $whereConditions = [];
        $params = [];
        
        $userCanViewAll = canViewAllData($_SESSION['user_id'], $permissionsManager);
        
        if (!$userCanViewAll && isset($_SESSION['employee_id'])) {
            $whereConditions[] = "a.doctor_id = ?";
            $params[] = $_SESSION['employee_id'];
        }
        
        if (!empty($filters['search'])) {
            $whereConditions[] = "(p.first_name LIKE ? OR p.last_name LIKE ? OR p.patient_number LIKE ? OR a.appointment_number LIKE ? OR e.first_name LIKE ? OR e.last_name LIKE ?)";
            $searchTerm = "%{$filters['search']}%";
            $params = array_merge($params, [$searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm]);
        }
        
        if (!empty($filters['status'])) {
            $whereConditions[] = "a.status = ?";
            $params[] = $filters['status'];
        } else {
            $whereConditions[] = "a.status NOT IN ('COMPLETED', 'CANCELLED')";
        }
        
        if (!empty($filters['date'])) {
            $whereConditions[] = "a.appointment_date = ?";
            $params[] = $filters['date'];
        }
        
        if (!empty($filters['doctor_id']) && $userCanViewAll) {
            $whereConditions[] = "a.doctor_id = ?";
            $params[] = $filters['doctor_id'];
        }
        
        if (!empty($filters['department_id'])) {
            $whereConditions[] = "a.department_id = ?";
            $params[] = $filters['department_id'];
        }
        
        if (empty($filters['date']) && !empty($filters['time_range'])) {
            switch ($filters['time_range']) {
                case 'today':
                    $whereConditions[] = "a.appointment_date = CURDATE()";
                    break;
                case 'tomorrow':
                    $whereConditions[] = "a.appointment_date = DATE_ADD(CURDATE(), INTERVAL 1 DAY)";
                    break;
                case 'this_week':
                    $week = getWeekRange(0);
                    $whereConditions[] = "a.appointment_date BETWEEN ? AND ?";
                    $params[] = $week['from'];
                    $params[] = $week['to'];
                    break;
                case 'next_week':
                    $week = getWeekRange(1);
                    $whereConditions[] = "a.appointment_date BETWEEN ? AND ?";
                    $params[] = $week['from'];
                    $params[] = $week['to'];
                    break;
                case 'this_month':
                    $whereConditions[] = "MONTH(a.appointment_date) = MONTH(CURDATE()) AND YEAR(a.appointment_date) = YEAR(CURDATE())";
                    break;
                case 'all':
                    break;
            }
        } elseif (empty($filters['date']) && empty($filters['time_range'])) {
            $whereConditions[] = "a.appointment_date = CURDATE()";
        }
        
        $whereClause = '';
        if (!empty($whereConditions)) {
            $whereClause = 'WHERE ' . implode(' AND ', $whereConditions);
        }

        
        $sql = "
            SELECT a.*, 
                   p.first_name as patient_first_name, p.last_name as patient_last_name,
                   p.patient_number, p.phone, p.mobile,
                   e.first_name as doctor_first_name,
                   e.father_name as doctor_father_name,
                   e.last_name as doctor_last_name,
                   d.department_name,
                   s.service_name_ar,
                   s.price as service_price,
                   s.requires_followup,
                   s.followup_days,
                   s.recovery_interval
            FROM appointments a
            JOIN patients p ON a.patient_id = p.id
            JOIN employees e ON a.doctor_id = e.id
            JOIN departments d ON a.department_id = d.id
            LEFT JOIN services s ON a.service_id = s.id
            {$whereClause} 
            ORDER BY a.appointment_datetime ASC
        ";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
        
    } catch (Exception $e) {
        error_log("Error getting filtered appointments: " . $e->getMessage());
        return [];
    }
}

function handleCancelAppointment($appointmentId) {
    global $pdo, $permissionsManager, $userPermissions;
    
    if (!$permissionsManager->canEdit('appointments', $userPermissions, $_SESSION['user_id'])) {
        showMessage('error', 'ليس لديك صلاحية لإلغاء المواعيد');
        return false;
    }

    if (!canEditResource('appointment', (int)$appointmentId)) {
        showMessage('error', 'لا تملك صلاحية تعديل هذا الموعد');
        return false;
    }

    try {
        // جلب بيانات الموعد قبل الإلغاء
        $stmt = $pdo->prepare("SELECT * FROM appointments WHERE id = ?");
        $stmt->execute([$appointmentId]);
        $appData = $stmt->fetch(PDO::FETCH_ASSOC);
        
        $reason = trim($_GET['reason'] ?? $_POST['reason'] ?? '');
        $stmt = $pdo->prepare("
            UPDATE appointments
            SET status = 'CANCELLED',
                updated_at = CURRENT_TIMESTAMP,
                updated_by = ?,
                cancelled_by = ?,
                cancelled_at = NOW(),
                cancellation_reason = CASE WHEN LENGTH(?) > 0 THEN ? ELSE cancellation_reason END
            WHERE id = ?
        ");
        $uid = (int)$_SESSION['user_id'];
        $result = $stmt->execute([$uid, $uid, $reason, $reason, $appointmentId]);
        
        if ($result) {
            logAudit($pdo, 'CANCEL', 'appointments', $appointmentId, null, ['status' => 'CANCELLED']);
    if ($appData) {
        $appData['status'] = 'CANCELLED';
        notifyDoctorAppointment($pdo, $appData['doctor_id'], 'cancel', $appData, (int)$_SESSION['user_id']);
    }
            showMessage('success', 'تم إلغاء الموعد بنجاح');
            return true;
        } else {
            showMessage('error', 'فشل في إلغاء الموعد');
            return false;
        }
    } catch (Exception $e) {
        error_log("Error canceling appointment: " . $e->getMessage());
        showMessage('error', 'حدث خطأ أثناء إلغاء الموعد');
        return false;
    }
}

function handleAddAppointment($data) {
    global $pdo, $_SESSION;
    
    if (!hasPermission('appointments', 'allow_add')) {
        showMessage('error', 'ليس لديك صلاحية لإضافة مواعيد');
        return;
    }
    
    try {
        // معالجة طلب من قائمة الانتظار: يقرر الموظف بين مريض مسجّل مشابه أو إضبارة جديدة
        $waitingId = (int)($data['waiting_id'] ?? 0);
        if ($waitingId) {
            $wlStmt = $pdo->prepare("SELECT w.patient_id, w.department_id, w.doctor_id, w.status, p.first_name, p.father_name, p.last_name FROM appointment_waiting_list w LEFT JOIN patients p ON w.patient_id = p.id WHERE w.id = ?");
            $wlStmt->execute([$waitingId]);
            $wlRow = $wlStmt->fetch(PDO::FETCH_ASSOC);
            if (!$wlRow || $wlRow['status'] !== 'WAITING') {
                showMessage('error', 'سجل قائمة الانتظار غير صالح');
                return;
            }
            // "مريض جديد": نحجز للمريض المسجّل في الطلب وتُنشأ الإضبارة تلقائياً عند الحجز
            if (!empty($data['create_new_patient_waiting'])) {
                $data['patient_id'] = (int)$wlRow['patient_id'];
            }
            if (!empty($data['patient_id'])) {
                // المطابقة بالاسم المبسّط (أول + أخير) بآلية التطبيع نفسها المستخدمة في البحث:
                // ديمة=ديمه، عائشة=عائشه، أحمد=احمد، المحمد=محمد
                $reqFirst = trim((string)($wlRow['first_name'] ?? ''));
                $reqLast  = trim((string)($wlRow['last_name'] ?? ''));
                $reqFull  = trim($reqFirst . ' ' . $reqLast);
                $chosenId = (int)$data['patient_id'];
                $nameSearch = buildWordSearchConditions($reqFull, ['first_name', 'last_name'], 'named');
                $checkSql = "SELECT id FROM patients WHERE id = :chosen AND status = 'ACTIVE' AND ({$nameSearch['conditions']})";
                $checkStmt = $pdo->prepare($checkSql);
                $checkStmt->bindValue(':chosen', $chosenId, PDO::PARAM_INT);
                foreach ($nameSearch['params'] as $k => $v) {
                    $checkStmt->bindValue($k, $v, PDO::PARAM_STR);
                }
                $checkStmt->execute();
                if (!$checkStmt->fetch()) {
                    showMessage('error', 'المريض المختار لا يطابق الاسم المسجّل في الطلب (مع مراعاة اختلافات الإملاء)');
                    return;
                }
                // إن اختار الموظف مريضاً مسجّلاً مسبقاً بنفس الاسم نحدّث الطلب ليرتبط به
                if ((int)$wlRow['patient_id'] !== $chosenId) {
                    $pdo->prepare("UPDATE appointment_waiting_list SET patient_id = ?, updated_at = NOW() WHERE id = ?")->execute([$chosenId, $waitingId]);
                }
            }
            if (!empty($wlRow['doctor_id']) && (int)$wlRow['doctor_id'] !== (int)($data['doctor_id'] ?? 0)) {
                showMessage('error', 'المريض مسجّل في القائمة لطبيب آخر');
                return;
            }
            if (!empty($wlRow['department_id']) && (int)$wlRow['department_id'] !== (int)($data['department_id'] ?? 0)) {
                showMessage('error', 'العيادة المختارة لا تطابق طلب المريض في القائمة');
                return;
            }
        }

        $requiredFields = ['patient_id', 'doctor_id', 'department_id', 'service_id', 'appointment_date', 'appointment_time'];
        $missingFields = [];
        
        foreach ($requiredFields as $field) {
            if (empty($data[$field])) {
                $missingFields[] = $field;
            }
        }
        
        if (!empty($missingFields)) {
            showMessage('error', 'الحقول التالية مطلوبة: ' . implode(', ', $missingFields));
            return;
        }
        
        // الحصول على مدة الخدمة
        $serviceStmt = $pdo->prepare("SELECT procedure_duration, recovery_interval, department_id FROM services WHERE id = ?");
        $serviceStmt->execute([$data['service_id']]);
        $service = $serviceStmt->fetch(PDO::FETCH_ASSOC);
        if (!$service || $service['department_id'] != $data['department_id']) {
            showMessage('error', 'الخدمة المختارة لا تنتمي إلى القسم المحدد');
            return;
        }
        $duration = ($service['procedure_duration'] ?? 30) + ($service['recovery_interval'] ?? 5);

        // التحقق من عدم تضارب الوقت مع موعد موجود مسبقاً
        $conflictStmt = $pdo->prepare("
            SELECT id FROM appointments
            WHERE doctor_id = ? AND appointment_date = ? AND status NOT IN ('CANCELLED')
              AND TIME_TO_SEC(?) < TIME_TO_SEC(appointment_time) + (duration * 60)
              AND TIME_TO_SEC(?) + (? * 60) > TIME_TO_SEC(appointment_time)
            LIMIT 1
        ");
        $conflictStmt->execute([
            $data['doctor_id'],
            $data['appointment_date'],
            $data['appointment_time'],
            $data['appointment_time'],
            $duration
        ]);
        if ($conflictStmt->fetch()) {
            showMessage('error', 'الوقت المحدد متضارب مع موعد موجود مسبقاً لهذا الطبيب');
            return;
        }

        // التحقق من إضبارة المريض: تُنشأ تلقائياً برقم قياسي عند الحجز
        $patientFileNumber = ensurePatientFileNumber($pdo, (int)$data['patient_id']);

        // إنشاء رقم الموعد
$appointmentNumber = generateAppointmentNumber($pdo);
        
        $appointmentDatetime = $data['appointment_date'] . ' ' . $data['appointment_time'];
        
        $stmt = $pdo->prepare("
            INSERT INTO appointments (
                appointment_number, patient_id, doctor_id, department_id, service_id,
                appointment_date, appointment_time, appointment_datetime, duration,
                status, appointment_type, booking_source, notes, created_by, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'APP', ?, ?, NOW())
        ");
        
        $result = $stmt->execute([
            $appointmentNumber,
            $data['patient_id'],
            $data['doctor_id'],
            $data['department_id'],
            $data['service_id'],
            $data['appointment_date'],
            $data['appointment_time'],
            $appointmentDatetime,
            $duration,
            $data['status'] ?? 'SCHEDULED',
            $data['appointment_type'] ?? 'NEW',
            $data['notes'] ?? null,
            $_SESSION['user_id']
        ]);
        
        if ($result) {
            $newId = $pdo->lastInsertId();
            logAudit($pdo, 'INSERT', 'appointments', $newId, null, $data);
            // إشعار الطبيب
            notifyDoctorAppointment($pdo, $data['doctor_id'], 'add', $data, (int)$_SESSION['user_id']);
            // تحديد الطلب من قائمة الانتظار
            if ($waitingId) {
                $pdo->prepare("UPDATE appointment_waiting_list SET status = 'BOOKED', updated_at = NOW() WHERE id = ?")->execute([$waitingId]);
            }
            // إشعار المريض عبر واتساب (وتيليجرام عند وجود Chat ID) بتاريخ وساعة الموعد
            try {
                notifyAppointmentConfirmed($pdo, $newId);
            } catch (Exception $e) {
                error_log("WhatsApp notification failed: " . $e->getMessage());
            }
            showMessage('success', 'تم إضافة الموعد بنجاح');
            header('Location: appointments.php?action=view&id=' . $newId);
            exit;
        } else {
            showMessage('error', 'فشل في إضافة الموعد');
        }
        
    } catch (Exception $e) {
        error_log("Error adding appointment: " . $e->getMessage());
        showMessage('error', 'حدث خطأ أثناء إضافة الموعد: ');
    }
}

function handleEditAppointment($data, $appointmentId) {
    global $pdo, $permissionsManager, $userPermissions;
    
    if (!$permissionsManager->canEdit('appointments', $userPermissions, $_SESSION['user_id'])) {
        showMessage('error', 'ليس لديك صلاحية لتعديل المواعيد');
        return;
    }

    if (!canEditResource('appointment', (int)$appointmentId)) {
        showMessage('error', 'لا تملك صلاحية تعديل هذا الموعد');
        return;
    }

    try {
        if (empty($data['patient_id']) || empty($data['doctor_id']) || empty($data['department_id']) || empty($data['service_id']) || empty($data['appointment_date']) || empty($data['appointment_time'])) {
            showMessage('error', 'يرجى ملء جميع الحقول المطلوبة');
            return;
        }
        
        $serviceId = $data['service_id'];
        $serviceStmt = $pdo->prepare("SELECT procedure_duration, recovery_interval, department_id FROM services WHERE id = ?");
        $serviceStmt->execute([$serviceId]);
        $service = $serviceStmt->fetch(PDO::FETCH_ASSOC);
        if (!$service || $service['department_id'] != $data['department_id']) {
            showMessage('error', 'الخدمة المختارة لا تنتمي إلى القسم المحدد');
            return;
        }
        $duration = ($service['procedure_duration'] ?? 30) + ($service['recovery_interval'] ?? 5);
        
        // التحقق من عدم تضارب الوقت مع موعد موجود مسبقاً (استثناء الموعد الحالي)
        $conflictStmt = $pdo->prepare("
            SELECT id FROM appointments
            WHERE doctor_id = ? AND appointment_date = ? AND status NOT IN ('CANCELLED') AND id != ?
              AND TIME_TO_SEC(?) < TIME_TO_SEC(appointment_time) + (duration * 60)
              AND TIME_TO_SEC(?) + (? * 60) > TIME_TO_SEC(appointment_time)
            LIMIT 1
        ");
        $conflictStmt->execute([
            $data['doctor_id'],
            $data['appointment_date'],
            $appointmentId,
            $data['appointment_time'],
            $data['appointment_time'],
            $duration
        ]);
        if ($conflictStmt->fetch()) {
            showMessage('error', 'الوقت المحدد متضارب مع موعد موجود مسبقاً لهذا الطبيب');
            return;
        }
        
        $stmt = $pdo->prepare("
            UPDATE appointments SET 
            patient_id = ?, doctor_id = ?, department_id = ?, service_id = ?, 
            appointment_date = ?, appointment_time = ?, appointment_datetime = ?, 
            duration = ?, status = ?, appointment_type = ?, notes = ?,
            updated_at = CURRENT_TIMESTAMP 
            WHERE id = ?
        ");
        
        $appointmentDatetime = $data['appointment_date'] . ' ' . $data['appointment_time'];
        
        $result = $stmt->execute([
            $data['patient_id'],
            $data['doctor_id'],
            $data['department_id'],
            $serviceId,
            $data['appointment_date'],
            $data['appointment_time'],
            $appointmentDatetime,
            $duration,
            $data['status'] ?? 'SCHEDULED',
            $data['appointment_type'] ?? 'NEW',
            $data['notes'] ?? null,
            $appointmentId
        ]);
        
        if ($result) {
            logAudit($pdo, 'UPDATE', 'appointments', $appointmentId, null, $data);
            notifyDoctorAppointment($pdo, $data['doctor_id'], 'edit', $data, (int)$_SESSION['user_id']);
            showMessage('success', 'تم تحديث الموعد بنجاح');
            header('Location: appointments.php');
            exit;
        }
    } catch (Exception $e) {
        error_log("Error editing appointment: " . $e->getMessage());
        showMessage('error', 'حدث خطأ أثناء تحديث الموعد');
    }
}

function handleUpdateStatus($data, $appointmentId) {
    global $pdo, $permissionsManager, $userPermissions;
    
    if (!$permissionsManager->canEdit('appointments', $userPermissions, $_SESSION['user_id'])) {
        showMessage('error', 'ليس لديك صلاحية لتعديل حالة المواعيد');
        return;
    }

    if (!canEditResource('appointment', (int)$appointmentId)) {
        showMessage('error', 'لا تملك صلاحية تعديل هذا الموعد');
        return;
    }

    try {
        // إذا كانت الحالة COMPLETED، قم بإنشاء الزيارة أولاً
        if ($data['status'] === 'COMPLETED') {
            handleCompleteAppointment($appointmentId);
            return;
        }
        
        $stmt = $pdo->prepare("UPDATE appointments SET status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
        $result = $stmt->execute([$data['status'], $appointmentId]);
        
        if ($result) {
            logAudit($pdo, 'UPDATE_STATUS', 'appointments', $appointmentId, null, ['status' => $data['status']]);
            
            // إشعار الطبيب
            $appStmt = $pdo->prepare("SELECT * FROM appointments WHERE id = ?");
            $appStmt->execute([$appointmentId]);
            $appData = $appStmt->fetch(PDO::FETCH_ASSOC);
            if ($appData) {
                $appData['appointment_date'] = $appData['appointment_date'] ?? '';
                $appData['appointment_time'] = $appData['appointment_time'] ?? '';
                $appData['status'] = $data['status'];
                notifyDoctorAppointment($pdo, $appData['doctor_id'], 'update_status', $appData, (int)$_SESSION['user_id']);
            }
            
            showMessage('success', 'تم تحديث حالة الموعد بنجاح');
            header('Location: appointments.php');
            exit;
        }
    } catch (Exception $e) {
        error_log("Error updating status: " . $e->getMessage());
        showMessage('error', 'حدث خطأ أثناء تحديث حالة الموعد');
    }
}

function moveAppointmentToWaiting($pdo, $ap, $userId) {
    $patientId    = (int)($ap['patient_id'] ?? 0);
    $departmentId = (int)($ap['department_id'] ?? 0);
    $doctorId     = (int)($ap['doctor_id'] ?? 0);
    $serviceId    = (int)($ap['service_id'] ?? 0);
    if (!$patientId || !$departmentId || !$serviceId) return false;
    $chk = $pdo->prepare("SELECT id FROM appointment_waiting_list WHERE patient_id = ? AND department_id = ? AND service_id = ? AND status = 'WAITING'");
    $chk->execute([$patientId, $departmentId, $serviceId]);
    if ($chk->fetch()) return false;
    $pdo->prepare("INSERT INTO appointment_waiting_list (patient_id, department_id, doctor_id, service_id, status, requested_by, created_at) VALUES (?, ?, ?, ?, 'WAITING', ?, NOW())")
        ->execute([$patientId, $departmentId, ($doctorId ?: null), $serviceId, $userId]);
    return true;
}

function handleCancelAndWaiting($appointmentId) {
    global $pdo, $permissionsManager, $userPermissions, $_SESSION;
    if (!$permissionsManager->canEdit('appointments', $userPermissions, $_SESSION['user_id'])) {
        showMessage('error', 'ليس لديك صلاحية لتعديل المواعيد');
        header('Location: appointments.php?action=view&id=' . $appointmentId);
        exit;
    }
    $stmt = $pdo->prepare("SELECT * FROM appointments WHERE id = ?");
    $stmt->execute([$appointmentId]);
    $ap = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$ap) {
        showMessage('error', 'الموعد غير موجود');
        header('Location: appointments.php');
        exit;
    }
    try {
        $reason = trim($_GET['reason'] ?? $_POST['reason'] ?? '');
        $uid = (int)$_SESSION['user_id'];
        $pdo->beginTransaction();
        $pdo->prepare("
            UPDATE appointments
            SET status = 'CANCELLED',
                updated_at = CURRENT_TIMESTAMP,
                updated_by = ?,
                cancelled_by = ?,
                cancelled_at = NOW(),
                cancellation_reason = CASE WHEN LENGTH(?) > 0 THEN ? ELSE cancellation_reason END
            WHERE id = ?
        ")->execute([$uid, $uid, $reason, $reason, $appointmentId]);
        logAudit($pdo, 'UPDATE_STATUS', 'appointments', $appointmentId, null, ['status' => 'CANCELLED']);
        moveAppointmentToWaiting($pdo, $ap, (int)$_SESSION['user_id']);
        $pdo->commit();
        $appData = $ap;
        $appData['status'] = 'CANCELLED';
        notifyDoctorAppointment($pdo, $ap['doctor_id'], 'update_status', $appData, (int)$_SESSION['user_id']);
        showMessage('success', 'تم إلغاء الموعد ونقل المريض إلى قائمة الانتظار');
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("cancel_and_waiting error: " . $e->getMessage());
        showMessage('error', 'حدث خطأ أثناء إلغاء الموعد');
    }
    header('Location: appointments.php?action=view&id=' . $appointmentId);
    exit;
}



function handleSaveWorkingHours($data, $doctorId) {
    global $pdo;
    
    if (!$doctorId) {
        showMessage('error', 'لم يتم تحديد الطبيب');
        return;
    }
    
    try {
        if (!createWorkingHoursTableIfNotExists2()) {
            showMessage('error', 'فشل في إنشاء جدول ساعات العمل');
            return;
        }
        
        $pdo->beginTransaction();
        
        $deleteStmt = $pdo->prepare("DELETE FROM doctor_working_hours WHERE doctor_id = ?");
        $deleteStmt->execute([$doctorId]);
        
        $insertStmt = $pdo->prepare("
            INSERT INTO doctor_working_hours 
            (doctor_id, day_of_week, start_time, end_time, is_active, max_appointments_per_day, appointment_interval) 
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        
        $days = ['SATURDAY', 'SUNDAY', 'MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY'];
        
        foreach ($days as $day) {
            $isActive = isset($data['is_active'][$day]) ? 1 : 0;
            $startTime = !empty($data['start_time'][$day]) ? $data['start_time'][$day] : '09:00';
            $endTime = !empty($data['end_time'][$day]) ? $data['end_time'][$day] : '17:00';
            $maxAppointments = !empty($data['max_appointments'][$day]) ? $data['max_appointments'][$day] : 20;
            $interval = !empty($data['appointment_interval'][$day]) ? $data['appointment_interval'][$day] : 15;
            
            $insertStmt->execute([
                $doctorId,
                $day,
                $startTime . ':00',
                $endTime . ':00',
                $isActive,
                $maxAppointments,
                $interval
            ]);
        }
        
        $pdo->commit();
        showMessage('success', 'تم حفظ ساعات العمل بنجاح');
        header("Location: appointments.php?action=working_hours&doctor_id={$doctorId}");
        exit;
        
    } catch (Exception $e) {
        $pdo->rollBack();
        error_log("Error saving working hours: " . $e->getMessage());
        showMessage('error', 'حدث خطأ أثناء حفظ ساعات العمل: ');
    }
}

function handleDoctorWorkingHours($doctorId) {
    global $pdo;
    
    if (!$doctorId) {
        echo json_encode(['error' => 'لم يتم تحديد الطبيب']);
        return;
    }
    
    $workingHours = getDoctorWorkingHours($doctorId);
    echo json_encode($workingHours);
    exit;
}

function handleSearchPatients() {
    global $pdo;
    
    if (!isset($_GET['term']) || strlen(trim($_GET['term'])) < 2) {
        echo json_encode([]);
        return;
    }
    
    $term = trim($_GET['term']);
    $nameSearch = buildWordSearchConditions($term, ['first_name', 'father_name', 'last_name']);
    
    try {
        $sql = "SELECT id, first_name, father_name, last_name, patient_number 
                FROM patients 
                WHERE status = 'ACTIVE' 
                AND ({$nameSearch['conditions']} OR patient_number LIKE :search)
                ORDER BY first_name, last_name
                LIMIT 20";
        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':search', '%' . $term . '%', PDO::PARAM_STR);
        foreach ($nameSearch['params'] as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->execute();
        $patients = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $results = [];
        foreach ($patients as $patient) {
            $fullName = trim($patient['first_name'] . ' ' . ($patient['father_name'] ?? '') . ' ' . $patient['last_name']);
            $results[] = [
                'id' => $patient['id'],
                'label' => $fullName . ' - ' . $patient['patient_number'],
                'value' => $fullName,
                'first_name' => $patient['first_name'],
                'father_name' => $patient['father_name'],
                'last_name' => $patient['last_name'],
                'patient_number' => $patient['patient_number']
            ];
        }
        
        echo json_encode($results);
    } catch (Exception $e) {
        error_log("Error searching patients: " . $e->getMessage());
        echo json_encode(['error' => 'حدث خطأ أثناء البحث']);
    }
    exit;
}

function handlePatientBalance() {
    global $pdo;

    header('Content-Type: application/json; charset=utf-8');
    $patientId = (int)($_GET['patient_id'] ?? 0);
    if ($patientId <= 0) {
        echo json_encode(['error' => 'معرف مريض غير صالح']);
        exit;
    }

    try {
        // إجمالي المتبقي على الفواتير (بالدولار — عملة الفواتير)
        $stmt = $pdo->prepare("
            SELECT COALESCE(SUM(remaining_amount), 0) AS remaining_invoices
            FROM invoices
            WHERE patient_id = ? AND deleted_at IS NULL AND status NOT IN ('CANCELLED')
        ");
        $stmt->execute([$patientId]);
        $remainingInvoices = (float)$stmt->fetchColumn();

        // رصيد الدفعات المقدمة المتبقي (تحت الحساب) بالدولار
        $stmt2 = $pdo->prepare("
            SELECT COALESCE(SUM(remaining_usd), 0) AS advance_credit
            FROM patient_credits
            WHERE patient_id = ? AND deleted_at IS NULL AND status <> 'CANCELLED'
        ");
        $stmt2->execute([$patientId]);
        $advanceCredit = (float)$stmt2->fetchColumn();

        // الرصيد الصافي = المتبقي على الفواتير - الدفعة المقدمة
        $netDue = round($remainingInvoices - $advanceCredit, 2);

        $curr = 'USD';
        $fmt = function ($v) use ($curr) {
            return function_exists('formatCurrency') ? formatCurrency($v, $curr) : (number_format($v, 2) . ' $');
        };

        echo json_encode([
            'remaining_invoices' => round($remainingInvoices, 2),
            'advance_credit'     => round($advanceCredit, 2),
            'net_due'            => $netDue,
            'currency'           => $curr,
            'remaining_invoices_fmt' => $fmt($remainingInvoices),
            'advance_credit_fmt'     => $fmt($advanceCredit),
            'net_due_fmt'            => $fmt(abs($netDue)),
        ]);
    } catch (Exception $e) {
        error_log("Error fetching patient balance: " . $e->getMessage());
        echo json_encode(['error' => 'حدث خطأ أثناء جلب الرصيد']);
    }
    exit;
}

// معالجة النماذج
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = cleanInput($_POST);
    
    switch ($action) {
        case 'add':
            handleAddAppointment($data);
            break;
        case 'edit':
            handleEditAppointment($data, $appointmentId);
            break;
        case 'update_status':
            handleUpdateStatus($data, $appointmentId);
            break;
        case 'get_available_slots':
            handleGetAvailableSlots2($data);
            break;
        case 'save_working_hours':
            handleSaveWorkingHours($data, $_GET['doctor_id'] ?? 0);
            break;
        case 'getDoctorWorkingHours':
            handleDoctorWorkingHours($_GET['doctor_id'] ?? 0);
            break;
        case 'add_waiting':
            handleAddToWaitingList($data);
            break;
        case 'remove_waiting':
            handleRemoveFromWaitingList($data);
            break;
        case 'calendar_drop_add':
            handleCalendarDropAdd($data);
            break;
        case 'calendar_move':
            handleCalendarMove($data);
            break;
    }
}

// معالجة طلبات GET (للإجراءات السريعة)
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action'])) {
    if ($_GET['action'] === 'update_status' && isset($_GET['id']) && isset($_GET['status'])) {
        $status = $_GET['status'];
        $appointmentId = (int)$_GET['id'];
        
        if ($status === 'COMPLETED') {
            handleCompleteAppointment($appointmentId);
        } elseif ($status === 'CANCELLED') {
            handleCancelAppointment($appointmentId);
        } else {
            $data = ['status' => $status];
            handleUpdateStatus($data, $appointmentId);
        }
        header('Location: appointments.php');
        exit;
    } elseif ($_GET['action'] === 'search_patients') {
        handleSearchPatients();
    } elseif ($_GET['action'] === 'patient_balance') {
        handlePatientBalance();
    } elseif ($_GET['action'] === 'cancel_and_waiting' && isset($_GET['id'])) {
        handleCancelAndWaiting((int)$_GET['id']);
    }
}

if (($_GET['action'] ?? '') === 'get_waiting_cards') {
    header('Content-Type: text/html; charset=utf-8');
    echo renderWaitingCards(getWaitingList('WAITING', (int)($_GET['doctor_id'] ?? 0)));
    exit;
}

?>

<?php include '../../includes/header.php'; ?>

<style>
    .time-slot {
        border:1px solid var(--border-color); border-radius:5px; padding:8px 12px; margin:5px;
        cursor:pointer; transition:all .3s; display:inline-block; min-width:120px; text-align:center;
    }
    .time-slot:hover { background:var(--light); border-color:var(--primary); }
    .time-slot.selected { background:var(--primary); color:white; border-color:var(--primary); }
    .slot-container { max-height:300px; overflow-y:auto; border:1px solid var(--border-color); border-radius:5px; padding:10px; }
    .permission-info {
        background:var(--primary-light); border-right:4px solid var(--primary);
        padding:10px 15px; margin-bottom:20px; border-radius:8px;
    }
    @media (max-width:768px) { .card-action span { display:none; } }
</style>

<div class="container-fluid py-3 px-3 px-md-4">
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

        $userCanViewAll = canViewAllData($_SESSION['user_id'], $permissionsManager);
        if (!$userCanViewAll && isset($_SESSION['employee_id'])) {
            echo '<div class="permission-info">
                    <i class="fas fa-info-circle me-2"></i>
                    <strong>ملاحظة:</strong> أنت تشاهد فقط المواعيد والمرضى المرتبطين بحسابك.
                  </div>';
        }

        switch ($action) {
            case 'add':
                showAddForm((int)$patientId, (int)($_GET['waiting_id'] ?? 0));
                break;
            case 'edit':
                showEditForm($appointmentId);
                break;
            case 'view':
                showAppointmentDetails($appointmentId);
                break;
            case 'working_hours':
                showWorkingHoursManagement();
                break;
            case 'calendar':
                showCalendarView();
                break;
            case 'waiting':
                showWaitingListView();
                break;
            default:
                showAppointmentsList();
                break;
        }
        ?>
    </div>
</div>

<script>
function getAvailableSlots() {
    var doctorId = $('#doctor_id').val();
    var appointmentDate = $('#appointment_date').val();
    var serviceId = $('#service_id').val();
    
    console.log('Getting slots for:', {doctorId: doctorId, appointmentDate: appointmentDate, serviceId: serviceId});
    
    if (!doctorId || !appointmentDate || !serviceId) {
        $('#availableSlots').html('<div class="alert alert-warning">يرجى اختيار الطبيب والتاريخ والخدمة أولاً</div>');
        $('#appointment_time').val('');
        return;
    }
    
    $('#availableSlots').html('<div class="text-center py-3"><i class="fas fa-spinner fa-spin fa-2x"></i><br><span>جاري البحث عن الأوقات المتاحة...</span></div>');
    
    $.ajax({
        url: 'appointments.php?action=get_available_slots',
        type: 'POST',
        data: {
            doctor_id: doctorId,
            appointment_date: appointmentDate,
            service_id: serviceId
        },
        dataType: 'json',
        success: function(response) {
            console.log('Response:', response);
            var html = '';
            
            if (response.error) {
                html = '<div class="alert alert-danger">' + response.error + '</div>';
                $('#appointment_time').val('');
            } else if (response.length === 0) {
                html = '<div class="alert alert-warning">لا توجد أوقات متاحة في هذا التاريخ</div>';
                $('#appointment_time').val('');
            } else {
                html = '<h6 class="mb-3">الأوقات المتاحة:</h6><div class="slot-container">';
                for (var i = 0; i < response.length; i++) {
                    var slot = response[i];
                    html += '<div class="time-slot" data-time="' + slot.time + '" onclick="selectTimeSlot(this)">' + slot.display + '</div>';
                }
                html += '</div>';
                $('#appointment_time').val('');
            }
            
            $('#availableSlots').html(html);
        },
        error: function(xhr, status, error) {
            console.error('AJAX Error:', error);
            console.error('Response Text:', xhr.responseText);
            var msg = 'حدث خطأ في الاتصال بالخادم';
            if (xhr.responseText) {
                try {
                    var parsed = JSON.parse(xhr.responseText);
                    if (parsed.message) msg = parsed.message;
                    else if (parsed.error) msg = parsed.error;
                } catch (e) {
                    if (xhr.status) msg += ' (' + xhr.status + ')';
                }
            }
            $('#availableSlots').html('<div class="alert alert-danger">' + msg + '</div>');
        }
    });
}

function selectTimeSlot(element) {
    $('.time-slot').removeClass('selected');
    $(element).addClass('selected');
    $('#appointment_time').val($(element).data('time'));
    console.log('Selected time:', $(element).data('time'));
}

function filterByDepartment() {
    var deptId = $('#department_id').val();
    
    $('#doctor_id option, #service_id option').each(function() {
        var $opt = $(this);
        if ($opt.val() === '') return;
        var optDepts = String($opt.data('department') || '').split(',');
        if (!deptId || optDepts.indexOf(String(deptId)) !== -1) {
            $opt.show();
        } else {
            $opt.hide();
        }
    });
    
    var docVal = $('#doctor_id').val();
    if (docVal) {
        var $docSelected = $('#doctor_id option[value="' + docVal + '"]');
        if ($docSelected.length && $docSelected.is(':hidden')) {
            $('#doctor_id').val('');
        }
    }
    
    var svcVal = $('#service_id').val();
    if (svcVal) {
        var $svcSelected = $('#service_id option[value="' + svcVal + '"]');
        if ($svcSelected.length && $svcSelected.is(':hidden')) {
            $('#service_id').val('');
        }
    }
}

$(document).ready(function() {
    $('#department_id').on('change', function() {
        filterByDepartment();
    });
    filterByDepartment();
    
    $('#doctor_id, #appointment_date, #service_id').on('change', function() {
        console.log('Change detected on:', $(this).attr('id'));
        getAvailableSlots();
    });
    
    var today = new Date().toISOString().split('T')[0];
    $('#appointment_date').attr('min', today);
    
    var urlParams = new URLSearchParams(window.location.search);
    var appointmentDate = urlParams.get('appointment_date');
    if (appointmentDate) {
        $('#appointment_date').val(appointmentDate);
        if ($('#doctor_id').val() && $('#service_id').val()) {
            getAvailableSlots();
        }
    }
});

function confirmCancel(appointmentId) {
    if (!confirm('هل أنت متأكد من إلغاء هذا الموعد؟')) return;
    var reason = prompt('اختياري: أدخل سبب الإلغاء:');
    if (reason === null) return;
    var reasonParam = '&reason=' + encodeURIComponent(reason || '');
    if (confirm('هل تريد نقل المريض إلى قائمة الانتظار؟')) {
        window.location.href = 'appointments.php?action=cancel_and_waiting&id=' + appointmentId + reasonParam;
    } else {
        window.location.href = 'appointments.php?action=update_status&id=' + appointmentId + '&status=CANCELLED' + reasonParam;
    }
}

function confirmComplete(appointmentId) {
    if (confirm('هل أنت متأكد من إكمال هذا الموعد؟ سيتم إنشاء زيارة مرتبطة تلقائياً.')) {
        window.location.href = 'appointments.php?action=update_status&id=' + appointmentId + '&status=COMPLETED';
    }
}

function deleteEntity(type, id, name, status) {
    if (!id || id <= 0) { alert('معرف غير صحيح'); return; }
    var msg;
    if (type === 'appointment' && status === 'COMPLETED') {
        msg = '⚠️ تحذير: هذا الموعد مكتمل ومرتبط بزيارة!\n\nسيتم حذف الموعد والزيارة وجميع خدماتها وإجراءاتها وفواتيرها ومدفوعاتها.\n\nلا يمكن التراجع عن هذا الإجراء!';
    } else {
        msg = 'هل أنت متأكد من حذف (' + name + ') نهائياً؟\n\nلا يمكن التراجع عن هذا الإجراء!';
    }
    if (!confirm(msg)) return;
    var moveToWaiting = false;
    if (type === 'appointment') {
        moveToWaiting = confirm('هل تريد نقل المريض إلى قائمة الانتظار قبل الحذف؟');
    }
    var form = document.createElement('form');
    form.method = 'POST';
    form.action = '../data_previous/delete_handler.php';
    form.style.display = 'none';
    var fields = [
        ['csrf_token', '<?php echo generateCSRFToken(); ?>'],
        ['entity_type', type],
        ['entity_id', id]
    ];
    if (moveToWaiting) { fields.push(['move_to_waiting', '1']); }
    fields.forEach(function(f) {
        var inp = document.createElement('input');
        inp.type = 'hidden';
        inp.name = f[0];
        inp.value = f[1];
        form.appendChild(inp);
    });
    document.body.appendChild(form);
    form.submit();
}
</script>
</body>
</html>

<?php
// دوال العرض (بقيت كما هي مع تعديل بسيط في confirmComplete)
function showAddForm($patientId = 0, $waitingId = 0) {
    global $pdo, $permissionsManager, $userPermissions;
    
    if (!$permissionsManager->canAdd('appointments', $userPermissions, $_SESSION['user_id'])) {
        showMessage('error', 'ليس لديك صلاحية لإضافة مواعيد');
        header('Location: appointments.php');
        exit;
    }
    
    $doctors = getDoctorsList($pdo, true);
    $departmentsStmt = $pdo->prepare("SELECT id, department_name FROM departments WHERE is_active = 1 ORDER BY department_name");
    $departmentsStmt->execute();
    $departments = $departmentsStmt->fetchAll();
    
    $servicesStmt = $pdo->prepare("SELECT id, service_name_ar, procedure_duration, recovery_interval, department_id FROM services WHERE is_active = 1 ORDER BY service_name_ar");
    $servicesStmt->execute();
    $services = $servicesStmt->fetchAll();
    
    $patient = null;
    if ($patientId) {
        $patientStmt = $pdo->prepare("SELECT id, first_name, father_name, last_name, patient_number, phone, mobile FROM patients WHERE id = ?");
        $patientStmt->execute([$patientId]);
        $patient = $patientStmt->fetch();
    }

    $waitingRequest = null;
    $waitingReqName = '';
    if ($waitingId) {
        $wlStmt = $pdo->prepare("SELECT w.*, d.department_name, p.first_name AS req_first, p.father_name AS req_father, p.last_name AS req_last, p.phone AS req_phone, p.patient_number AS req_file FROM appointment_waiting_list w LEFT JOIN departments d ON w.department_id = d.id LEFT JOIN patients p ON w.patient_id = p.id WHERE w.id = ? AND w.status = 'WAITING'");
        $wlStmt->execute([$waitingId]);
        $waitingRequest = $wlStmt->fetch(PDO::FETCH_ASSOC);
        // لا نثبّت المريض تلقائياً: يعرض الموظف الأسماء المشابهة ويختار مريضاً مسجّلاً مسبقاً أو ينشئ إضبارة جديدة
        if ($waitingRequest) {
            $waitingReqName = trim(implode(' ', array_filter([
                (string)($waitingRequest['req_first'] ?? ''),
                (string)($waitingRequest['req_father'] ?? ''),
                (string)($waitingRequest['req_last'] ?? ''),
            ], fn($v) => $v !== '')));
        }
    }
    ?>
    
    <style>
        .time-slot {
            border: 1px solid var(--border-color);
            border-radius: 5px;
            padding: 8px 12px;
            margin: 5px;
            cursor: pointer;
            transition: all 0.3s;
            display: inline-block;
            min-width: 120px;
            text-align: center;
        }
        .time-slot:hover {
            background: var(--light);
            border-color: var(--primary);
        }
        .time-slot.selected {
            background: var(--primary);
            color: white;
            border-color: var(--primary);
        }
        .slot-container {
            max-height: 300px;
            overflow-y: auto;
            border: 1px solid var(--border-color);
            border-radius: 5px;
            padding: 10px;
        }
        .patient-autocomplete-container {
            position: relative;
            width: 100%;
        }
        #patient_name {
            position: relative;
            z-index: 2;
        }
        .patient-autocomplete-container .ui-autocomplete,
        .waiting-patient-autocomplete .ui-autocomplete {
            position: absolute;
            top: calc(100% + 0.25rem);
            left: 0;
            right: 0;
            min-width: 100%;
            width: auto;
            box-sizing: border-box;
            background: var(--card-bg);
            border: 1px solid var(--border-color);
            border-radius: 0 0 0.5rem 0.5rem;
            box-shadow: 0 10px 24px rgba(0, 0, 0, 0.12);
            max-height: 240px;
            overflow-y: auto;
            overflow-x: hidden;
            z-index: 1100;
        }
        .ui-menu-item {
            padding: 10px 14px;
            cursor: pointer;
            border-bottom: 1px solid var(--border-color);
            color: var(--text-color);
            white-space: normal;
            word-break: break-word;
        }
        .ui-menu-item:last-child {
            border-bottom: none;
        }
        .ui-menu-item:hover,
        .ui-menu-item.ui-state-focus {
            background: rgba(var(--primary-rgb), 0.12);
        }
        #patient_search_result {
            border: 1px solid var(--border-color);
            border-radius: 0.5rem;
            background: var(--card-bg);
            min-height: 54px;
            padding: 0.75rem;
            margin-top: 0.5rem;
            width: 100%;
            box-sizing: border-box;
        }
        .selected-patient-info {
            background: var(--primary-light);
            border: 1px solid var(--primary);
            border-radius: 0.5rem;
            padding: 0.85rem;
            margin-top: 0.5rem;
            width: 100%;
            box-sizing: border-box;
        }
        @media (max-width: 991px) {
            .patient-autocomplete-container {
                width: 100%;
            }
            .patient-autocomplete-container .ui-autocomplete,
        .waiting-patient-autocomplete .ui-autocomplete {
                top: calc(100% + 0.5rem);
                left: 0;
                right: 0;
                min-width: calc(100% - 1rem);
                margin: 0 0.5rem;
            }
        }
        @media (max-width: 575px) {
            .patient-autocomplete-container .ui-autocomplete,
        .waiting-patient-autocomplete .ui-autocomplete {
                max-height: 180px;
                border-radius: 0.75rem;
                padding: 0;
            }
            .ui-menu-item {
                padding: 12px 16px;
            }
            #patient_search_result,
            .selected-patient-info {
                padding: 0.85rem;
            }
        }
        .similar-list-header {
            font-size: 0.85rem;
            font-weight: 600;
            color: var(--primary, #8b5cf6);
            margin-bottom: 0.35rem;
        }
        #patient_similar_list {
            border: 1px dashed var(--border-color);
            border-radius: 0.5rem;
            padding: 0.5rem;
            background: var(--filter-bg);
        }
        .similar-patient-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.5rem;
            padding: 0.45rem 0.6rem;
            border-radius: 0.4rem;
            margin-bottom: 0.25rem;
            background: var(--card-bg);
            border: 1px solid var(--border-color);
        }
        .similar-patient-row.muted {
            color: var(--text-muted);
            border-style: dashed;
            justify-content: flex-start;
        }
        .similar-patient-row.new-file {
            border-color: var(--success);
            background: rgba(var(--success-rgb), 0.12);
        }
        .sim-name {
            font-size: 0.9rem;
        }
        .similar-patient-row button {
            white-space: nowrap;
        }
        </style>
    
    <div class="dashboard-content mt-4">
        <div class="container-fluid">

            <div class="row">
                <div class="col-md-8">
                    <div class="form-card role-card card-item">
                        <div class="card-item-header">
                            <h5 class="mb-0"><i class="fas fa-calendar-plus text-primary ms-2"></i>بيانات الموعد</h5>
                        </div>
                        <div class="card-item-body">
                            <form method="POST" action="appointments.php?action=add" id="appointmentForm">
                                <input type="hidden" name="csrf_token" value="<?php echo generateCSRFToken(); ?>">
                                <?php if ($waitingRequest): ?>
                                <div class="alert alert-warning">
                                    <i class="fas fa-hourglass-half me-2"></i>
                                    <strong>طلب من قائمة الانتظار</strong> (#<?php echo (int)$waitingRequest['id']; ?>)
                                    — العيادة: <?php echo htmlspecialchars((string)($waitingRequest['department_name'] ?? 'غير محددة')); ?>
                                    <?php if (!empty($waitingRequest['notes'])): ?>
                                        <div class="small mt-2"><i class="fas fa-stethoscope me-1"></i>الشكاية: <?php echo htmlspecialchars($waitingRequest['notes']); ?></div>
                                    <?php endif; ?>
                                    <?php if ($waitingReqName !== ''): ?>
                                        <div class="small mt-2">
                                            <i class="fas fa-user me-1"></i>الاسم المسجّل في الطلب: <strong><?php echo htmlspecialchars($waitingReqName); ?></strong>
                                            <?php if (!empty($waitingRequest['req_file'])): ?>
                                                — رقم الإضبارة: <strong dir="ltr"><?php echo htmlspecialchars($waitingRequest['req_file']); ?></strong>
                                            <?php endif; ?>
                                        </div>
                                        <div class="small mt-1 text-muted">
                                            <i class="fas fa-hand-pointer me-1"></i>اختر مريضاً مسجّلاً من «الأسماء المشابهة» أو اضغط «مريض جديد» لإنشاء إضبارة تلقائياً عند الحجز
                                        </div>
                                    <?php endif; ?>
                                    <input type="hidden" name="waiting_id" value="<?php echo (int)$waitingRequest['id']; ?>">
                                </div>
                                <?php endif; ?>
                                <?php if ($patient): ?>
                                <div class="alert alert-info">
                                    <i class="fas fa-info-circle me-2"></i>
                                    يتم إضافة موعد للمريض: <strong><?php echo htmlspecialchars($patient['first_name'] . ' ' . ($patient['father_name'] ?? '') . ' ' . $patient['last_name']); ?></strong>
                                    <?php if (!empty($patient['patient_number'])): ?>
                                        <span class="badge bg-primary ms-1" dir="ltr">إضبارة: <?php echo htmlspecialchars($patient['patient_number']); ?></span>
                                    <?php endif; ?>
                                    <input type="hidden" name="patient_id" value="<?php echo $patient['id']; ?>">
                                </div>
                                <div id="patient_balance_info" class="mb-3" data-patient-id="<?php echo (int)$patient['id']; ?>"></div>
                                <?php else: ?>
                                <div class="mb-3 patient-autocomplete-container">
                                    <label for="patient_name" class="form-label">المريض * <small class="text-muted"><?php echo $waitingRequest ? '(اختر مريضاً مسجّلاً مشابهاً أو أنشئ إضبارة جديدة)' : '(بحث بالاسم أو رقم الإضبارة)'; ?></small></label>
                                    <input type="text" class="form-select width-100" id="patient_name" 
                                           placeholder="ابحث باسم المريض (الأول، الأب، الأخير)" 
                                           autocomplete="off" aria-autocomplete="list" aria-haspopup="true"
                                           <?php if ($waitingRequest): ?>data-req-name="<?php echo htmlspecialchars($waitingReqName, ENT_QUOTES); ?>"<?php endif; ?>>
                                    <input type="hidden" id="patient_id" name="patient_id" <?php echo $waitingRequest ? '' : 'required'; ?>>
                                </div>
                                    <div id="patient_similar_list" class="mt-2"></div>
                                    <div id="patient_search_result" class="mt-1  "></div>
                                    <input type="hidden" name="create_new_patient_waiting" id="create_new_patient_waiting" value="">
                                    <div id="patient_balance_info" class="mt-2"></div>
                                    <div class="form-text text-muted">
                                        <i class="fas fa-info-circle"></i> <?php echo $waitingRequest ? 'الأسماء المشابهة تُعرض تلقائياً — أو عدّل الاسم للبحث الدقيق' : 'ابدأ بكتابة اسم المريض (حرفين على الأقل) للبحث'; ?>

                                    </div>
                                <?php endif; ?>
                                
                                <div class="row">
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
                                        <label for="doctor_id" class="form-label">الطبيب *</label>
                                        <select class="form-select" id="doctor_id" name="doctor_id" required>
                                            <option value="">اختر الطبيب</option>
                                            <?php foreach ($doctors as $doctor): ?>
                                                <option value="<?php echo $doctor['id']; ?>" data-department="<?php echo htmlspecialchars($doctor['department_ids'] ?? $doctor['department_id']); ?>">
<?php echo htmlspecialchars($doctor['first_name']) . ' ' . htmlspecialchars((string)($doctor['father_name'] ?? '')) . ' ' . htmlspecialchars($doctor['last_name']); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>

                                    <div class="col-md-6 mb-3">
                                        <label for="service_id" class="form-label">الخدمة *</label>
                                        <select class="form-select" id="service_id" name="service_id" required>
                                            <option value="">اختر الخدمة</option>
                                            <?php foreach ($services as $service): ?>
                                                <option value="<?php echo $service['id']; ?>" data-department="<?php echo $service['department_id']; ?>">
                                                    <?php echo htmlspecialchars($service['service_name_ar']); ?>
                                                    (<?php echo $service['procedure_duration']; ?> دقيقة)
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    
                                    <div class="col-md-6 mb-3">
                                        <label for="appointment_date" class="form-label">تاريخ الموعد *</label>
                                        <input type="date" class="form-select width-100" id="appointment_date" name="appointment_date" required>
                                    </div>
                                    
                                    <div class="col-12 mb-3">
                                        <label class="form-label">الوقت المتاح *</label>
                                        <div id="availableSlots">
                                            <div class="alert alert-info">
                                                <i class="fas fa-info-circle me-2"></i>
                                                يرجى اختيار الطبيب والتاريخ والخدمة أولاً لعرض الأوقات المتاحة
                                            </div>
                                        </div>
                                        <input type="hidden" id="appointment_time" name="appointment_time" required>
                                    </div>
                                    
                                    <div class="col-md-6 mb-3">
                                        <label for="status" class="form-label">حالة الموعد</label>
                                        <select class="form-select" id="status" name="status">
                                            <option value="SCHEDULED">مجدول</option>
                                            <option value="CONFIRMED">مؤكد</option>
                                        </select>
                                    </div>
                                    
                                    <div class="col-md-6 mb-3">
                                        <label for="appointment_type" class="form-label">نوع الموعد</label>
                                        <select class="form-select" id="appointment_type" name="appointment_type">
                                            <option value="NEW">جديد</option>
                                            <option value="FOLLOW_UP">متابعة</option>
                                            <option value="CHECKUP">فحص</option>
                                            <option value="EMERGENCY">طوارئ</option>
                                        </select>
                                    </div>
                                    
                                    <div class="col-12 mb-3">
                                        <label for="notes" class="form-label">ملاحظات</label>
                                        <textarea class="form-select width-100" id="notes" name="notes" rows="3"></textarea>
                                    </div>
                                </div>
                                
                                <div class="d-flex gap-2">
                                    <button type="submit" class="btn btn-primary"><i class="fas fa-save me-2"></i>حفظ الموعد</button>
                                    <a href="appointments.php" class="btn btn-light">إلغاء</a>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
                
                <div class="col-md-4">
                    <div class="card shadow-sm">
                        <div class="card-header bg-info text-white">
                            <h6 class="card-title mb-0">معلومات مهمة</h6>
                        </div>
                        <div class="card-body">
                            <div class="alert alert-info">
                                <h6><i class="fas fa-info-circle me-2"></i>تعليمات:</h6>
                                <ul class="mb-0 ps-3">
                                    <li>الحقول المميزة بـ * إجبارية</li>
                                    <li>سيتم عرض الأوقات المتاحة فقط بناءً على ساعات عمل الطبيب</li>
                                    <li>يتم احتساب مدة الموعد تلقائياً حسب الخدمة المختارة</li>
                                    <li>يتم إرسال إشعار تلقائي للطبيب عند حجز موعد جديد</li>
                                    <li>لا يمكن حجز موعدين في نفس الوقت لنفس الطبيب</li>
                                    <li><strong>عند إكمال الموعد، سيتم إنشاء زيارة مرتبطة تلقائياً</strong></li>
                                </ul>
                            </div>
                            
                            <div class="alert alert-light">
                                <h6><i class="fas fa-clock me-2"></i>معلومات التوقيت:</h6>
                                <p class="mb-1">فترة الاستراحة بين المواعيد: <strong>5 دقائق</strong></p>
                                <p class="mb-0">يتم احتساب المدة الإجمالية: <strong>مدة الخدمة + 5 دقائق</strong></p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    
    <script>
    $(document).ready(function() {
        $("#patient_name").autocomplete({
            appendTo: ".patient-autocomplete-container",
            source: function(request, response) {
                if (request.term.length < 2) {
                    response([]);
                    return;
                }
                $.ajax({
                    url: "appointments.php?action=search_patients",
                    type: "GET",
                    dataType: "json",
                    data: { term: request.term },
                    success: function(data) {
                        if (data && data.length > 0 && !data.error) {
                            response(data);
                        } else {
                            response([{ label: "لا توجد نتائج", value: "", id: null }]);
                        }
                    },
                    error: function() {
                        response([{ label: "حدث خطأ في البحث", value: "", id: null }]);
                    }
                });
            },
            minLength: 2,
            select: function(event, ui) {
                if (ui.item.id) {
                    $("#patient_id").val(ui.item.id);
                    $("#patient_search_result").html(`
                        <div class="selected-patient-info">
                            <i class="fas fa-check-circle text-success me-2"></i>
                            <strong>تم اختيار المريض:</strong> ${ui.item.label}
                            <button type="button" class="btn btn-sm btn-link float-end" onclick="clearPatientSelection()">
                                <i class="fas fa-times"></i> تغيير
                            </button>
                        </div>
                    `);
                    $("#patient_name").val(ui.item.value);
                    loadPatientBalance(ui.item.id);
                } else {
                    $("#patient_id").val('');
                    $("#patient_search_result").html('');
                    $("#patient_balance_info").html('');
                }
                return false;
            },
            change: function(event, ui) {
                if (!ui.item) {
                    clearPatientSelection();
                }
            }
        });

        window.loadPatientBalance = function(patientId) {
            var $box = $("#patient_balance_info");
            if (!patientId) { $box.html(''); return; }
            $box.html('<div class="text-muted small"><i class="fas fa-spinner fa-spin me-1"></i> جاري حساب رصيد المريض...</div>');
            $.ajax({
                url: "appointments.php?action=patient_balance",
                type: "GET",
                dataType: "json",
                data: { patient_id: patientId },
                success: function(d) {
                    if (!d || d.error) {
                        $box.html('<div class="alert alert-warning py-2 mb-0 small">تعذّر جلب رصيد المريض</div>');
                        return;
                    }
                    var net = parseFloat(d.net_due);
                    var advance = parseFloat(d.advance_credit);
                    var advanceLine = advance > 0
                        ? `<div class="small">💳 دفعة مقدمة (تحت الحساب): <strong>${d.advance_credit_fmt}</strong></div>`
                        : '';
                    var cls, icon, title;
                    if (net > 0) {
                        cls = 'alert-danger'; icon = 'fa-exclamation-triangle';
                        title = `مطلوب من المريض: <strong>${d.net_due_fmt}</strong>`;
                    } else if (net < 0) {
                        cls = 'alert-success'; icon = 'fa-wallet';
                        title = `للمريض رصيد دائن: <strong>${d.net_due_fmt}</strong>`;
                    } else {
                        cls = 'alert-success'; icon = 'fa-check-circle';
                        title = `الحساب مسدد بالكامل`;
                    }
                    $box.html(`
                        <div class="alert ${cls} py-2 mb-0">
                            <div><i class="fas ${icon} me-1"></i> ${title}</div>
                            <div class="small text-muted mt-1">إجمالي المتبقي على الفواتير: ${d.remaining_invoices_fmt}</div>
                            ${advanceLine}
                        </div>
                    `);
                },
                error: function() {
                    $box.html('<div class="alert alert-warning py-2 mb-0 small">تعذّر جلب رصيد المريض</div>');
                }
            });
        };

        window.clearPatientSelection = function() {
            $("#patient_id").val('');
            $("#patient_name").val('');
            $("#patient_search_result").html('');
            $("#patient_balance_info").html('');
            $("#patient_name").focus();
        };

        // ===== حجز من قائمة الانتظار: اختيار مريض مسجّل مشابه أو إنشاء إضبارة جديدة =====
        window._simResults = [];
        window.selectExistingSimilarPatient = function(idx) {
            var item = window._simResults[idx];
            if (!item || !item.id) return;
            $("#patient_id").val(item.id);
            $("#create_new_patient_waiting").val('');
            $("#patient_search_result").html(`
                <div class="selected-patient-info">
                    <i class="fas fa-check-circle text-success me-2"></i>
                    <strong>تم اختيار مريض مسجّل مسبقاً:</strong> ${item.label}
                    <button type="button" class="btn btn-sm btn-link float-end" onclick="clearPatientSelectionFromReq()"><i class="fas fa-times"></i> تغيير</button>
                </div>
            `);
            $("#patient_name").val(item.value);
            $("#patient_similar_list").html('');
            loadPatientBalance(item.id);
        };

        window.clearPatientSelectionFromReq = function() {
            $("#patient_id").val('');
            $("#create_new_patient_waiting").val('');
            $("#patient_search_result").html('');
            $("#patient_balance_info").html('');
            renderSimilarPatients();
        };

        window.renderSimilarPatients = function() {
            var $box = $("#patient_similar_list");
            var term = $.trim($("#patient_name").val());
            if (term.length < 2) {
                $box.html('<div class="form-text text-muted">اكتب حرفين على الأقل للبحث</div>');
                return;
            }
            $box.html('<div class="form-text text-muted"><i class="fas fa-spinner fa-spin"></i> جاري البحث عن أسماء مشابهة...</div>');
            $.ajax({
                url: "appointments.php?action=search_patients",
                type: "GET",
                dataType: "json",
                data: { term: term },
                success: function(data) {
                    window._simResults = data && data.length ? data : [];
                    var html = '<div class="similar-list-header"><i class="fas fa-users me-1"></i>الأسماء المشابهة:</div>';
                    if (window._simResults.length === 0) {
                        html += '<div class="similar-patient-row muted">لا يوجد مريض مسجّل بهذا الاسم</div>';
                    } else {
                        window._simResults.forEach(function(it, i) {
                            if (!it.id) return;
                            html += '<div class="similar-patient-row">'
                                + '<span class="sim-name">' + (it.label || '') + '</span>'
                                + '<button type="button" class="btn btn-sm btn-outline-primary" onclick="selectExistingSimilarPatient(' + i + ')"><i class="fas fa-user-check me-1"></i>احجز لهذا المريض</button>'
                                + '</div>';
                        });
                    }
                    var reqNameSafe = $("<div>").text(reqName).html();
                    html += '<div class="similar-patient-row new-file">'
                        + '<span class="sim-name">أنشئ إضبارة جديدة باسم: <strong>' + reqNameSafe + '</strong></span>'
                        + '<button type="button" class="btn btn-sm btn-success" id="btn_new_file"><i class="fas fa-file-medical me-1"></i>مريض جديد</button>'
                        + '</div>';
                    $box.html(html);
                    $("#btn_new_file").on("click", function() {
                        $("#patient_id").val('');
                        $("#create_new_patient_waiting").val('1');
                        $("#patient_similar_list").html('');
                        $("#patient_search_result").html(`
                            <div class="selected-patient-info">
                                <i class="fas fa-file-medical text-primary me-2"></i>
                                <strong>إضبارة جديدة</strong> ستُنشأ تلقائياً عند الحجز باسم: <strong>${reqNameSafe}</strong>
                                <button type="button" class="btn btn-sm btn-link float-end" onclick="clearPatientSelectionFromReq()"><i class="fas fa-times"></i> تغيير</button>
                            </div>
                        `);
                        $("#patient_balance_info").html('');
                    });
                },
                error: function() {
                    $box.html('<div class="form-text text-danger">خطأ في البحث</div>');
                }
            });
        };

        var reqName = $("#patient_name").data("req-name");
        if (reqName) {
            $("#patient_name").val(reqName);
            $("#patient_similar_list").html('<div class="form-text text-muted"><i class="fas fa-spinner fa-spin"></i> جاري البحث عن أسماء مشابهة...</div>');
            renderSimilarPatients();
            $("#patient_name").on("keyup", function() {
                clearTimeout(window._simTimer);
                window._simTimer = setTimeout(renderSimilarPatients, 350);
                $("#create_new_patient_waiting").val('');
            });
        }

        // عند الحفظ من طلب قائمة الانتظار يجب اختيار مريض مسجّل أو خيار "مريض جديد"
        $("#appointmentForm").on("submit", function(e) {
            if ($("#patient_name").data("req-name")) {
                if (!$.trim($("#patient_id").val()) && !$.trim($("#create_new_patient_waiting").val())) {
                    e.preventDefault();
                    alert("يرجى اختيار مريض مسجّل من الأسماء المشابهة أو اختيار «مريض جديد»");
                    return false;
                }
            }
        });

        // في حال كان المريض محدداً مسبقاً (فتح الصفحة من ملف المريض)
        var preId = $("#patient_balance_info").data("patient-id");
        if (preId) { loadPatientBalance(preId); }
        
        function getAvailableSlots() {
            var doctorId = $('#doctor_id').val();
            var appointmentDate = $('#appointment_date').val();
            var serviceId = $('#service_id').val();
            
            if (!doctorId || !appointmentDate || !serviceId) {
                $('#availableSlots').html('<div class="alert alert-warning">يرجى اختيار الطبيب والتاريخ والخدمة أولاً</div>');
                $('#appointment_time').val('');
                return;
            }
            
            $('#availableSlots').html('<div class="text-center py-3"><i class="fas fa-spinner fa-spin fa-2x"></i><br><span>جاري البحث عن الأوقات المتاحة...</span></div>');
            
            $.ajax({
                url: 'appointments.php?action=get_available_slots',
                type: 'POST',
                data: {
                    doctor_id: doctorId,
                    appointment_date: appointmentDate,
                    service_id: serviceId
                },
                dataType: 'json',
                success: function(response) {
                    var html = '';
                    
                    if (response.error) {
                        html = '<div class="alert alert-danger">' + response.error + '</div>';
                        $('#appointment_time').val('');
                    } else if (response.length === 0) {
                        html = '<div class="alert alert-warning">لا توجد أوقات متاحة في هذا التاريخ</div>';
                        $('#appointment_time').val('');
                    } else {
                        html = '<h6 class="mb-3">الأوقات المتاحة:</h6><div class="slot-container">';
                        for (var i = 0; i < response.length; i++) {
                            var slot = response[i];
                            html += '<div class="time-slot" data-time="' + slot.time + '" onclick="selectTimeSlot(this)">' + slot.display + '</div>';
                        }
                        html += '</div>';
                        $('#appointment_time').val('');
                    }
                    
                    $('#availableSlots').html(html);
                },
                error: function(xhr) {
                    var msg = 'حدث خطأ في الاتصال بالخادم';
                    if (xhr && xhr.responseText) {
                        try {
                            var parsed = JSON.parse(xhr.responseText);
                            if (parsed.message) msg = parsed.message;
                            else if (parsed.error) msg = parsed.error;
                        } catch (e) {
                            if (xhr.status) msg += ' (' + xhr.status + ')';
                        }
                    }
                    $('#availableSlots').html('<div class="alert alert-danger">' + msg + '</div>');
                }
            });
        }
        
        function selectTimeSlot(element) {
            $('.time-slot').removeClass('selected');
            $(element).addClass('selected');
            $('#appointment_time').val($(element).data('time'));
        }
        
        window.selectTimeSlot = selectTimeSlot;
        
        function filterByDepartment() {
            var deptId = $('#department_id').val();
            
            $('#doctor_id option, #service_id option').each(function() {
                var $opt = $(this);
                if ($opt.val() === '') return;
                var optDepts = String($opt.data('department') || '').split(',');
                if (!deptId || optDepts.indexOf(String(deptId)) !== -1) {
                    $opt.show();
                } else {
                    $opt.hide();
                }
            });
            
            var docVal = $('#doctor_id').val();
            if (docVal) {
                var $docSelected = $('#doctor_id option[value="' + docVal + '"]');
                if ($docSelected.length && $docSelected.is(':hidden')) {
                    $('#doctor_id').val('');
                }
            }
            
            var svcVal = $('#service_id').val();
            if (svcVal) {
                var $svcSelected = $('#service_id option[value="' + svcVal + '"]');
                if ($svcSelected.length && $svcSelected.is(':hidden')) {
                    $('#service_id').val('');
                }
            }
            
            // تحديد الطبيب تلقائياً إذا كان هناك مطابق واحد فقط ولم يُختر طبيب
            if (deptId && !$('#doctor_id').val()) {
                var matches = $('#doctor_id option').filter(function() {
                    var v = $(this).val();
                    if (!v) return false;
                    var depts = String($(this).data('department') || '').split(',');
                    return depts.indexOf(String(deptId)) !== -1;
                });
                if (matches.length === 1) {
                    $('#doctor_id').val(matches.first().val()).trigger('change');
                }
            }
        }

        $('#department_id').on('change', function() {
            filterByDepartment();
        });

        // عند اختيار الطبيب أولاً: تعبئة قسمه الرئيسي تلقائياً إن لم يُختر قسم
        $('#doctor_id').on('change', function() {
            if ($('#department_id').val()) return;
            var mainDept = String($(this).find(':selected').data('department') || '').split(',')[0];
            if (mainDept) {
                $('#department_id').val(mainDept).trigger('change');
            }
        });

        $('#doctor_id, #appointment_date, #service_id').on('change', function() {
            getAvailableSlots();
        });
        
        var today = new Date().toISOString().split('T')[0];
        $('#appointment_date').attr('min', today);
        filterByDepartment();
        
        var urlParams = new URLSearchParams(window.location.search);
        var appointmentDate = urlParams.get('appointment_date');
        if (appointmentDate) {
            $('#appointment_date').val(appointmentDate);
            if ($('#doctor_id').val() && $('#service_id').val()) {
                getAvailableSlots();
            }
        }
    });
    </script>
    <?php
}

function showEditForm($appointmentId) {
    global $pdo, $permissionsManager, $userPermissions;
    
    if (!$permissionsManager->canEdit('appointments', $userPermissions, $_SESSION['user_id'])) {
        showMessage('error', 'ليس لديك صلاحية لتعديل المواعيد');
        header('Location: appointments.php');
        exit;
    }
    
    $stmt = $pdo->prepare("
        SELECT a.*, 
               p.first_name as patient_first_name, p.last_name as patient_last_name,
               p.patient_number, a.service_id
        FROM appointments a
        JOIN patients p ON a.patient_id = p.id
        WHERE a.id = ?
    ");
    $stmt->execute([$appointmentId]);
    $appointment = $stmt->fetch();
    
    if (!$appointment) {
        showMessage('error', 'الموعد غير موجود');
        header('Location: appointments.php');
        exit;
    }
    
    $doctors = getDoctorsList($pdo, true);
    $departmentsStmt = $pdo->prepare("SELECT id, department_name FROM departments WHERE is_active = 1 ORDER BY department_name");
    $departmentsStmt->execute();
    $departments = $departmentsStmt->fetchAll();
    
    $servicesStmt = $pdo->prepare("SELECT id, service_name_ar, procedure_duration, recovery_interval, department_id FROM services WHERE is_active = 1 ORDER BY service_name_ar");
    $servicesStmt->execute();
    $services = $servicesStmt->fetchAll();
    
    $appointmentDateFormatted = date('Y-m-d', strtotime($appointment['appointment_date']));
    $appointmentTimeFormatted = formatTime($appointment['appointment_time']);
    
    $initialSlots = getAvailableTimeSlots2($appointment['doctor_id'], $appointmentDateFormatted, $appointment['service_id'], $appointmentId);
    ?>
    <div class="container-fluid">

        <div class="row">
            <div class="col-md-8">
                <div class="form-card role-card card-item">
                    <div class="card-item-header">
                        <h5 class="mb-0"><i class="fas fa-edit text-warning ms-2"></i>تعديل بيانات الموعد</h5>
                    </div>
                    <div class="card-item-body">
                        <form method="POST" action="appointments.php?action=edit&id=<?php echo $appointmentId; ?>" id="editAppointmentForm">
                            <input type="hidden" name="csrf_token" value="<?php echo generateCSRFToken(); ?>">
                            <div class="alert alert-info">
                                <i class="fas fa-info-circle me-2"></i>
                                المريض: <strong><?php echo htmlspecialchars($appointment['patient_first_name']) . ' ' . htmlspecialchars($appointment['patient_last_name']); ?></strong>
                                - <?php echo htmlspecialchars($appointment['patient_number']); ?>
                                <input type="hidden" name="patient_id" value="<?php echo $appointment['patient_id']; ?>">
                            </div>
                            
                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label for="doctor_id" class="form-label">الطبيب *</label>
                                    <select class="form-select" id="doctor_id" name="doctor_id" required>
                                        <option value="">اختر الطبيب</option>
                                        <?php foreach ($doctors as $doctor): ?>
                                            <option value="<?php echo $doctor['id']; ?>" 
                                                <?php echo $doctor['id'] == $appointment['doctor_id'] ? 'selected' : ''; ?>
                                                data-department="<?php echo htmlspecialchars($doctor['department_ids'] ?? $doctor['department_id']); ?>">
                                                <?php echo htmlspecialchars($doctor['first_name']) . ' ' . htmlspecialchars($doctor['father_name']) . ' ' . htmlspecialchars($doctor['last_name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="department_id" class="form-label">القسم *</label>
                                    <select class="form-select" id="department_id" name="department_id" required>
                                        <option value="">اختر القسم</option>
                                        <?php foreach ($departments as $department): ?>
                                            <option value="<?php echo $department['id']; ?>" 
                                                <?php echo $department['id'] == $appointment['department_id'] ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($department['department_name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="service_id" class="form-label">الخدمة *</label>
                                    <select class="form-select" id="service_id" name="service_id" required>
                                        <option value="">اختر الخدمة</option>
                                        <?php foreach ($services as $service): ?>
                                            <option value="<?php echo $service['id']; ?>" 
                                                <?php echo $service['id'] == $appointment['service_id'] ? 'selected' : ''; ?>
                                                data-duration="<?php echo $service['procedure_duration']; ?>"
                                                data-department="<?php echo $service['department_id']; ?>">
                                                <?php echo htmlspecialchars($service['service_name_ar']); ?>
                                                (<?php echo $service['procedure_duration']; ?> دقيقة)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="appointment_date" class="form-label">تاريخ الموعد *</label>
                                    <input type="date" class="form-select width-100" id="appointment_date" name="appointment_date" 
                                           value="<?php echo $appointmentDateFormatted; ?>" 
                                           min="<?php echo date('Y-m-d'); ?>" required>
                                </div>
                                
                                <div class="col-12 mb-3">
                                    <label class="form-label">اختر الوقت *</label>
                                    <div id="availableSlotsContainer">
                                        <?php if (isset($initialSlots['error'])): ?>
                                            <div class="alert alert-danger"><?php echo $initialSlots['error']; ?></div>
                                        <?php elseif (empty($initialSlots)): ?>
                                            <div class="alert alert-warning">لا توجد أوقات متاحة في هذا التاريخ</div>
                                        <?php else: ?>
                                            <h6 class="mb-3">الأوقات المتاحة (تم استبعاد الموعد الحالي <?php echo htmlspecialchars($appointment['appointment_number']); ?>):</h6>
                                            <div class="slot-container">
                                                <?php 
                                                $isSameDoctorAndDate = true;
                                                foreach ($initialSlots as $slot): 
                                                    $isCurrentTime = ($slot['time'] === $appointmentTimeFormatted);
                                                    $selectedClass = $isCurrentTime ? 'selected' : '';
                                                ?>
                                                    <div class="time-slot <?php echo $selectedClass; ?>" data-time="<?php echo $slot['time']; ?>" onclick="selectTimeSlot(this)">
                                                        <?php echo $slot['display']; ?>
                                                        <?php if ($isCurrentTime): ?>
                                                            <br><small class="text-success">✓ الوقت الحالي للموعد <?php echo htmlspecialchars($appointment['appointment_number']); ?></small>
                                                        <?php endif; ?>
                                                    </div>
                                                <?php endforeach; ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                    <input type="hidden" id="appointment_time" name="appointment_time" value="<?php echo $appointmentTimeFormatted; ?>" required>
                                    <div class="form-text mt-2">سيتم استبعاد الموعد الحالي (<?php echo htmlspecialchars($appointment['appointment_number']); ?>) من قائمة المواعيد المحجوزة</div>
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="status" class="form-label">حالة الموعد</label>
                                    <select class="form-select" id="status" name="status">
                                        <option value="SCHEDULED" <?php echo $appointment['status'] == 'SCHEDULED' ? 'selected' : ''; ?>>مجدول</option>
                                        <option value="CONFIRMED" <?php echo $appointment['status'] == 'CONFIRMED' ? 'selected' : ''; ?>>مؤكد</option>
                                        <option value="IN_PROGRESS" <?php echo $appointment['status'] == 'IN_PROGRESS' ? 'selected' : ''; ?>>قيد التنفيذ</option>
                                        <option value="COMPLETED" <?php echo $appointment['status'] == 'COMPLETED' ? 'selected' : ''; ?>>مكتمل</option>
                                        <option value="CANCELLED" <?php echo $appointment['status'] == 'CANCELLED' ? 'selected' : ''; ?>>ملغى</option>
                                        <option value="NO_SHOW" <?php echo $appointment['status'] == 'NO_SHOW' ? 'selected' : ''; ?>>لم يحضر</option>
                                    </select>
                                </div>
                                
                                <div class="col-md-6 mb-3">
                                    <label for="appointment_type" class="form-label">نوع الموعد</label>
                                    <select class="form-select" id="appointment_type" name="appointment_type">
                                        <option value="NEW" <?php echo $appointment['appointment_type'] == 'NEW' ? 'selected' : ''; ?>>جديد</option>
                                        <option value="FOLLOW_UP" <?php echo $appointment['appointment_type'] == 'FOLLOW_UP' ? 'selected' : ''; ?>>متابعة</option>
                                        <option value="CHECKUP" <?php echo $appointment['appointment_type'] == 'CHECKUP' ? 'selected' : ''; ?>>فحص</option>
                                        <option value="EMERGENCY" <?php echo $appointment['appointment_type'] == 'EMERGENCY' ? 'selected' : ''; ?>>طوارئ</option>
                                    </select>
                                </div>
                                
                                <div class="col-12 mb-3">
                                    <label for="notes" class="form-label">ملاحظات</label>
                                    <textarea class="form-select width-100" id="notes" name="notes" rows="3"><?php echo htmlspecialchars($appointment['notes'] ?? ''); ?></textarea>
                                </div>
                            </div>
                            
                            <div class="d-flex gap-2">
                                <button type="submit" class="btn btn-primary">
                                    <i class="fas fa-save me-2"></i>حفظ التعديلات
                                </button>
                                <a href="appointments.php" class="btn btn-light">إلغاء</a>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
            
            <div class="col-md-4">
                <div class="card shadow-sm">
                    <div class="card-header bg-info text-white">
                        <h6 class="card-title mb-0">معلومات الموعد</h6>
                    </div>
                    <div class="card-body">
                        <div class="appointment-info">
                            <p><strong>رقم الموعد:</strong> <?php echo htmlspecialchars($appointment['appointment_number']); ?></p>
                            <p><strong>معرف الموعد:</strong> <?php echo $appointment['id']; ?></p>
                            <p><strong>تاريخ الإضافة:</strong> <?php echo formatDateTime($appointment['created_at']); ?></p>
                            <p><strong>آخر تحديث:</strong> <?php echo formatDateTime($appointment['updated_at']); ?></p>
                            <p><strong>مدة الموعد الحالية:</strong> <?php echo $appointment['duration']; ?> دقيقة</p>
                            <p><strong>الوقت الحالي:</strong> <?php echo $appointmentTimeFormatted; ?></p>
                        </div>
                        
                        <div class="mt-3">
                            <h6 class="border-bottom pb-2">الإجراءات السريعة:</h6>
                            <div class="d-grid gap-2">
                                <?php if ($appointment['status'] == 'SCHEDULED' && hasPermission('appointments', 'allow_edit')): ?>
                                <button onclick="confirmCancel(<?php echo $appointmentId; ?>)" class="btn btn-danger btn-sm">
                                    <i class="fas fa-times me-2"></i>إلغاء الموعد
                                </button>
                                <?php endif; ?>
                                
                                <?php if (in_array($appointment['status'], ['SCHEDULED', 'CONFIRMED']) && hasPermission('appointments', 'allow_edit')): ?>
                                <button onclick="confirmComplete(<?php echo $appointmentId; ?>)" class="btn btn-success btn-sm">
                                    <i class="fas fa-check me-2"></i>إكمال الموعد
                                </button>
                                <?php endif; ?>
                                
                                <a href="../patients/patients.php?action=view&id=<?php echo $appointment['patient_id']; ?>" class="btn btn-light btn-sm">
                                    <i class="fas fa-user me-2"></i>عرض بيانات المريض
                                </a>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
    var currentAppointmentId = <?php echo $appointmentId; ?>;
    var currentAppointmentNumber = '<?php echo $appointment['appointment_number']; ?>';
    var currentAppointmentTime = '<?php echo $appointmentTimeFormatted; ?>';
    var currentDoctorId = '<?php echo $appointment['doctor_id']; ?>';
    var currentServiceId = '<?php echo $appointment['service_id']; ?>';
    var currentDate = '<?php echo $appointmentDateFormatted; ?>';
    
    function loadAvailableSlots() {
        var doctorId = $('#doctor_id').val();
        var appointmentDate = $('#appointment_date').val();
        var serviceId = $('#service_id').val();
        
        if (!doctorId || !appointmentDate || !serviceId) {
            $('#availableSlotsContainer').html('<div class="alert alert-warning">يرجى اختيار الطبيب والتاريخ والخدمة أولاً</div>');
            $('#appointment_time').val('');
            return;
        }
        
        $('#availableSlotsContainer').html('<div class="text-center py-3"><i class="fas fa-spinner fa-spin fa-2x"></i><br><span>جاري البحث عن الأوقات المتاحة...</span></div>');
        
        $.ajax({
            url: 'appointments.php?action=get_available_slots',
            type: 'POST',
            data: {
                doctor_id: doctorId,
                appointment_date: appointmentDate,
                service_id: serviceId,
                appointment_id: currentAppointmentId
            },
            dataType: 'json',
            success: function(response) {
                var html = '';
                
                if (response.error) {
                    html = '<div class="alert alert-danger">' + response.error + '</div>';
                    $('#appointment_time').val('');
                } else if (response.length === 0) {
                    html = '<div class="alert alert-warning">لا توجد أوقات متاحة في هذا التاريخ</div>';
                    $('#appointment_time').val('');
                } else {
                    html = '<h6 class="mb-3">الأوقات المتاحة (تم استبعاد الموعد الحالي ' + currentAppointmentNumber + '):</h6><div class="slot-container">';
                    var foundCurrent = false;
                    var isSameDoctorAndDate = (doctorId == currentDoctorId && appointmentDate == currentDate);
                    
                    for (var i = 0; i < response.length; i++) {
                        var slot = response[i];
                        var isCurrentTime = (slot.time === currentAppointmentTime && isSameDoctorAndDate && serviceId == currentServiceId);
                        var selectedClass = isCurrentTime ? 'selected' : '';
                        html += '<div class="time-slot ' + selectedClass + '" data-time="' + slot.time + '" onclick="selectTimeSlot(this)">' + 
                                    slot.display + 
                                    (isCurrentTime ? '<br><small class="text-success">✓ الوقت الحالي للموعد ' + currentAppointmentNumber + '</small>' : '') +
                                '</div>';
                        if (isCurrentTime) {
                            foundCurrent = true;
                        }
                    }
                    html += '</div>';
                    
                    if (foundCurrent) {
                        $('#appointment_time').val(currentAppointmentTime);
                    } else {
                        $('#appointment_time').val('');
                        $('.time-slot').removeClass('selected');
                        if (isSameDoctorAndDate) {
                            html += '<div class="alert alert-warning mt-2">⚠️ الوقت الحالي (' + currentAppointmentTime + ') غير متاح حالياً، يرجى اختيار وقت جديد</div>';
                            $('#availableSlotsContainer').html(html);
                            return;
                        }
                    }
                }
                
                $('#availableSlotsContainer').html(html);
            },
            error: function(xhr) {
                var msg = 'حدث خطأ في الاتصال بالخادم';
                if (xhr && xhr.responseText) {
                    try {
                        var parsed = JSON.parse(xhr.responseText);
                        if (parsed.message) msg = parsed.message;
                        else if (parsed.error) msg = parsed.error;
                    } catch (e) {
                        if (xhr.status) msg += ' (' + xhr.status + ')';
                    }
                }
                $('#availableSlotsContainer').html('<div class="alert alert-danger">' + msg + '</div>');
            }
        });
    }

    function selectTimeSlot(element) {
        $('.time-slot').removeClass('selected');
        $(element).addClass('selected');
        $('#appointment_time').val($(element).data('time'));
    }

    function filterByDepartment() {
        var deptId = $('#department_id').val();
        
        $('#doctor_id option, #service_id option').each(function() {
            var $opt = $(this);
            if ($opt.val() === '') return;
            var optDepts = String($opt.data('department') || '').split(',');
            if (!deptId || optDepts.indexOf(String(deptId)) !== -1) {
                $opt.show();
            } else {
                $opt.hide();
            }
        });
        
        var docVal = $('#doctor_id').val();
        if (docVal) {
            var $docSelected = $('#doctor_id option[value="' + docVal + '"]');
            if ($docSelected.length && $docSelected.is(':hidden')) {
                $('#doctor_id').val('');
            }
        }
        
        var svcVal = $('#service_id').val();
        if (svcVal) {
            var $svcSelected = $('#service_id option[value="' + svcVal + '"]');
            if ($svcSelected.length && $svcSelected.is(':hidden')) {
                $('#service_id').val('');
            }
        }
    }

    $(document).ready(function() {
        $('#department_id').on('change', function() {
            filterByDepartment();
        });

        // عند تغيير الطبيب: تعبئة قسمه الرئيسي تلقائياً إن لم يُختر قسم
        $('#doctor_id').on('change', function() {
            if ($('#department_id').val()) return;
            var mainDept = String($(this).find(':selected').data('department') || '').split(',')[0];
            if (mainDept) {
                $('#department_id').val(mainDept).trigger('change');
            }
        });

        $('#doctor_id, #appointment_date, #service_id').on('change', function() {
            loadAvailableSlots();
        });
        
        var today = new Date().toISOString().split('T')[0];
        $('#appointment_date').attr('min', today);
        filterByDepartment();
        
        var initialHtml = $('#availableSlotsContainer').html();
        if (initialHtml && initialHtml.indexOf('slot-container') === -1 && initialHtml.indexOf('alert') === -1) {
            setTimeout(function() {
                loadAvailableSlots();
            }, 500);
        }
    });
    
    function confirmCancel(id) {
        var reason = prompt('هل أنت متأكد من إلغاء هذا الموعد؟\nاختياري: أدخل سبب الإلغاء:');
        if (reason === null) return;
        var url = 'appointments.php?action=update_status&id=' + id + '&status=CANCELLED&reason=' + encodeURIComponent(reason || '');
        window.location.href = url;
    }
    
    function confirmComplete(id) {
        if (confirm('هل أنت متأكد من إكمال هذا الموعد؟ سيتم إنشاء زيارة مرتبطة تلقائياً.')) {
            window.location.href = 'appointments.php?action=update_status&id=' + id + '&status=COMPLETED';
        }
    }
    </script>
    
    <style>
        .time-slot {
            border: 1px solid var(--border-color);
            border-radius: 5px;
            padding: 8px 12px;
            margin: 5px;
            cursor: pointer;
            transition: all 0.3s;
            display: inline-block;
            min-width: 120px;
            text-align: center;
        }
        .time-slot:hover {
            background: var(--light);
            border-color: var(--primary);
        }
        .time-slot.selected {
            background: var(--primary);
            color: white;
            border-color: var(--primary);
        }
        .slot-container {
            max-height: 300px;
            overflow-y: auto;
            border: 1px solid var(--border-color);
            border-radius: 5px;
            padding: 10px;
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
        }
    </style>
    <?php
}

function showAppointmentDetails($appointmentId) {
    global $pdo, $permissionsManager, $userPermissions;
    
    $stmt = $pdo->prepare("
        SELECT a.*, 
               p.first_name as patient_first_name, p.last_name as patient_last_name,
               p.patient_number, p.phone, p.mobile, p.email,
               e.first_name as doctor_first_name, 
               e.father_name as doctor_father_name,
               e.last_name as doctor_last_name,
               d.department_name,
               s.service_name_ar,
               uc.full_name as created_by_name,
               uu.full_name as updated_by_name,
               ux.full_name as cancelled_by_name
        FROM appointments a
        JOIN patients p ON a.patient_id = p.id
        JOIN employees e ON a.doctor_id = e.id
        JOIN departments d ON a.department_id = d.id
        LEFT JOIN services s ON a.service_id = s.id
        LEFT JOIN users uc ON a.created_by = uc.id
        LEFT JOIN users uu ON a.updated_by = uu.id
        LEFT JOIN users ux ON a.cancelled_by = ux.id
        WHERE a.id = ?
    ");
    $stmt->execute([$appointmentId]);
    $appointment = $stmt->fetch();
    
    if (!$appointment) {
        showMessage('error', 'الموعد غير موجود');
        header('Location: appointments.php');
        exit;
    }

    $sourceBadge = [
        'TELEGRAM' => '<span class="text-info"><i class="fab fa-telegram-plane me-1"></i>بوت تليجرام</span>',
        'WHATSAPP' => '<span class="text-success"><i class="fab fa-whatsapp me-1"></i>بوت واتساب</span>',
        'APP'      => '<span class="text-secondary"><i class="fas fa-desktop me-1"></i>تطبيق النظام</span>',
    ];
    $bookingSource = $appointment['booking_source'] ?? 'APP';
    $bookingSourceBadge = $sourceBadge[$bookingSource] ?? '<span class="text-secondary">' . htmlspecialchars($bookingSource) . '</span>';
    ?>
    <div class="container-fluid">

        <div class="row">
            <div class="col-lg-6 mb-4">
                <div class="card shadow">
                    <div class="card-header bg-primary text-white">
                        <h6 class="mb-0"><i class="fas fa-info-circle me-2"></i>معلومات الموعد</h6>
                    </div>
                    <div class="card-body">
                        <div class="text-center mb-3">
                            <div class="bg-primary text-white rounded-circle d-flex align-items-center justify-content-center mx-auto mb-2" 
                                 style="width: 60px; height: 60px; font-size: 1.2rem;">
                                <i class="fas fa-calendar-check"></i>
                            </div>
                            <h5 class="text-primary"><?php echo htmlspecialchars($appointment['appointment_number']); ?></h5>
                            <?php 
                            $statusBadge = [
                                'SCHEDULED' => 'disabled',
                                'CONFIRMED' => 'info',
                                'IN_PROGRESS' => 'pending',
                                'COMPLETED' => 'active',
                                'CANCELLED' => 'inactive',
                                'NO_SHOW' => 'disabled'
                            ];
                            $statusText = [
                                'SCHEDULED' => 'مجدول',
                                'CONFIRMED' => 'مؤكد',
                                'IN_PROGRESS' => 'قيد التنفيذ',
                                'COMPLETED' => 'مكتمل',
                                'CANCELLED' => 'ملغى',
                                'NO_SHOW' => 'لم يحضر'
                            ];
                            ?>
                            <span class="system-badge <?php echo $statusBadge[$appointment['status']] ?? 'disabled'; ?>">
                                <?php echo $statusText[$appointment['status']] ?? $appointment['status']; ?>
                            </span>
                        </div>
                        
                        <div class="appointment-details">
                            <div class="detail-item row align-items-center py-2 border-bottom">
                                <div class="col-5"><strong><i class="fas fa-calendar me-2 text-muted"></i>التاريخ:</strong></div>
                                <div class="col-7"><?php echo formatDate($appointment['appointment_date']); ?></div>
                            </div>
                            <div class="detail-item row align-items-center py-2 border-bottom">
                                <div class="col-5"><strong><i class="fas fa-clock me-2 text-muted"></i>الوقت:</strong></div>
                                <div class="col-7"><?php echo formatTime($appointment['appointment_time']); ?></div>
                            </div>
                            <div class="detail-item row align-items-center py-2 border-bottom">
                                <div class="col-5"><strong><i class="fas fa-user-md me-2 text-muted"></i>الطبيب:</strong></div>
                                <div class="col-7"><?php echo htmlspecialchars($appointment['doctor_first_name'] . ' ' . $appointment['doctor_father_name'] . ' ' . $appointment['doctor_last_name']); ?></div>
                            </div>
                            <div class="detail-item row align-items-center py-2 border-bottom">
                                <div class="col-5"><strong><i class="fas fa-building me-2 text-muted"></i>القسم:</strong></div>
                                <div class="col-7"><?php echo htmlspecialchars($appointment['department_name']); ?></div>
                            </div>
                            <?php if (!empty($appointment['service_name_ar'])): ?>
                            <div class="detail-item row align-items-center py-2 border-bottom">
                                <div class="col-5"><strong><i class="fas fa-procedures me-2 text-muted"></i>الخدمة:</strong></div>
                                <div class="col-7"><?php echo htmlspecialchars($appointment['service_name_ar']); ?></div>
                            </div>
                            <?php endif; ?>
                            <div class="detail-item row align-items-center py-2 border-bottom">
                                <div class="col-5"><strong><i class="fas fa-clock me-2 text-muted"></i>المدة:</strong></div>
                                <div class="col-7"><?php echo $appointment['duration']; ?> دقيقة</div>
                            </div>
                            <div class="detail-item row align-items-center py-2 border-bottom">
                                <div class="col-5"><strong><i class="fas fa-route me-2 text-muted"></i>طريقة الحجز:</strong></div>
                                <div class="col-7"><?php echo $bookingSourceBadge; ?></div>
                            </div>
                            <div class="detail-item row align-items-center py-2 border-bottom">
                                <div class="col-5"><strong><i class="fas fa-plus-circle me-2 text-muted"></i>تاريخ الإضافة:</strong></div>
                                <div class="col-7"><?php echo formatDateTime($appointment['created_at']); ?></div>
                            </div>
                            <div class="detail-item row align-items-center py-2">
                                <div class="col-5"><strong><i class="fas fa-edit me-2 text-muted"></i>آخر تحديث:</strong></div>
                                <div class="col-7"><?php echo formatDateTime($appointment['updated_at']); ?></div>
                            </div>
                        </div>
                        
                        <?php if (!empty($appointment['notes'])): ?>
                        <div class="mt-3">
                            <h6><i class="fas fa-sticky-note me-2 text-warning"></i>ملاحظات:</h6>
                            <div class="alert alert-warning"><?php echo nl2br(htmlspecialchars($appointment['notes'])); ?></div>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="col-lg-6 mb-4">
                <div class="card shadow">
                    <div class="card-header bg-success text-white">
                        <h6 class="mb-0"><i class="fas fa-user-injured me-2"></i>معلومات المريض</h6>
                    </div>
                    <div class="card-body">
                        <div class="text-center mb-3">
                            <div class="bg-success text-white rounded-circle d-flex align-items-center justify-content-center mx-auto mb-2" 
                                 style="width: 60px; height: 60px; font-size: 1.2rem;">
                                <?php 
                                $firstChar = mb_substr($appointment['patient_first_name'], 0, 1);
                                echo $firstChar;
                                ?>
                            </div>
                            <h5 class="text-success"><?php echo htmlspecialchars($appointment['patient_first_name']) . ' ' . htmlspecialchars($appointment['patient_last_name']); ?></h5>
                            <span class="system-badge disabled mt-1"><?php echo htmlspecialchars($appointment['patient_number']); ?></span>
                        </div>
                        
                        <div class="patient-contact">
                            <?php if (!empty($appointment['phone'])): ?>
                            <div class="contact-item mb-2">
                                <i class="fas fa-phone text-success me-2"></i>
                                <a href="tel:<?php echo htmlspecialchars($appointment['phone']); ?>"><?php echo htmlspecialchars($appointment['phone']); ?></a>
                            </div>
                            <?php endif; ?>
                            <?php if (!empty($appointment['mobile'])): ?>
                            <div class="contact-item mb-2">
                                <i class="fas fa-mobile-alt text-success me-2"></i>
                                <a href="tel:<?php echo htmlspecialchars($appointment['mobile']); ?>"><?php echo htmlspecialchars($appointment['mobile']); ?></a>
                            </div>
                            <?php endif; ?>
                            <?php if (!empty($appointment['email'])): ?>
                            <div class="contact-item mb-2">
                                <i class="fas fa-envelope text-success me-2"></i>
                                <a href="mailto:<?php echo htmlspecialchars($appointment['email']); ?>"><?php echo htmlspecialchars($appointment['email']); ?></a>
                            </div>
                            <?php endif; ?>
                        </div>
                        
                        <div class="mt-3">
                            <a href="../patients/patients.php?action=view&id=<?php echo $appointment['patient_id']; ?>" class="btn btn-outline-success w-100">
                                <i class="fas fa-external-link-alt me-2"></i>عرض الملف الشخصي للمريض
                            </a>
                        </div>
                    </div>
                </div>

                <div class="card shadow mt-4">
                    <div class="card-header bg-warning text-dark">
                        <h6 class="mb-0"><i class="fas fa-bolt me-2"></i>الإجراءات السريعة</h6>
                    </div>
                    <div class="card-body">
                        <div class="d-grid gap-2">
                            <?php if ($appointment['status'] == 'SCHEDULED' && hasPermission('appointments', 'allow_edit')): ?>
                            <button onclick="confirmCancel(<?php echo $appointmentId; ?>)" class="btn btn-danger">
                                <i class="fas fa-times me-2"></i>إلغاء الموعد
                            </button>
                            <?php endif; ?>
                            <?php if (in_array($appointment['status'], ['SCHEDULED', 'CONFIRMED']) && hasPermission('appointments', 'allow_edit')): ?>
                            <button onclick="confirmComplete(<?php echo $appointmentId; ?>)" class="btn btn-success">
                                <i class="fas fa-check me-2"></i>إكمال الموعد
                            </button>
                            <?php endif; ?>
                            <?php if (hasPermission('appointments', 'allow_edit')): ?>
                            <a href="appointments.php?action=edit&id=<?php echo $appointmentId; ?>" class="btn btn-light">
                                <i class="fas fa-edit me-2"></i>تعديل الموعد
                            </a>
                            <?php endif; ?>
                            <?php if ($permissionsManager->isUserSuperAdmin($_SESSION['user_id']) || hasPermission('appointments', 'allow_delete')): ?>
                            <button type="button" onclick="deleteEntity('appointment', <?php echo $appointmentId; ?>, '<?php echo addslashes($appointment['appointment_number']); ?>', '<?php echo $appointment['status']; ?>')" class="btn btn-danger">
                                <i class="fas fa-trash me-2"></i>حذف الموعد
                            </button>
                            <?php endif; ?>
                            <a href="../patients/patients.php?action=view&id=<?php echo $appointment['patient_id']; ?>" class="btn btn-light">
                                <i class="fas fa-user me-2"></i>عرض بيانات المريض
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card shadow mt-4">
            <div class="card-header bg-secondary text-white">
                <h6 class="mb-0"><i class="fas fa-history me-2"></i>سجل الإضافة والتعديل والإلغاء</h6>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-sm table-bordered align-middle mb-0">
                        <tbody>
                            <tr>
                                <th class="w-25 bg-light"><i class="fas fa-user-plus me-2 text-primary"></i>منشئ الموعد</th>
                                <td>
                                    <?php
                                    $createdByName = trim($appointment['created_by_name'] ?? '');
                                    if ($createdByName === '') {
                                        if ($bookingSource === 'TELEGRAM') {
                                            echo '<span class="text-info"><i class="fab fa-telegram-plane me-1"></i>بوت تليجرام</span>';
                                        } elseif ($bookingSource === 'WHATSAPP') {
                                            echo '<span class="text-success"><i class="fab fa-whatsapp me-1"></i>بوت واتساب</span>';
                                        } else {
                                            echo '<span class="text-muted">— غير معروف —</span>';
                                        }
                                    } else {
                                        echo htmlspecialchars($createdByName);
                                        if (!empty($appointment['created_by'])) {
                                            echo ' <small class="text-muted">(#' . (int)$appointment['created_by'] . ')</small>';
                                        }
                                    }
                                    ?>
                                </td>
                            </tr>
                            <tr>
                                <th class="bg-light"><i class="fas fa-clock me-2 text-primary"></i>تاريخ الإنشاء</th>
                                <td><?php echo formatDateTime($appointment['created_at']); ?></td>
                            </tr>
                            <tr>
                                <th class="bg-light"><i class="fas fa-user-edit me-2 text-warning"></i>آخر من عدّل</th>
                                <td>
                                    <?php
                                    $updatedByName = trim($appointment['updated_by_name'] ?? '');
                                    if (!empty($appointment['updated_by']) && $updatedByName !== '') {
                                        echo htmlspecialchars($updatedByName) . ' <small class="text-muted">(#' . (int)$appointment['updated_by'] . ')</small>';
                                    } else {
                                        echo '<span class="text-muted">— لا يوجد —</span>';
                                    }
                                    ?>
                                </td>
                            </tr>
                            <tr>
                                <th class="bg-light"><i class="fas fa-clock me-2 text-warning"></i>تاريخ التعديل</th>
                                <td><?php echo formatDateTime($appointment['updated_at']); ?></td>
                            </tr>
                            <?php if (($appointment['status'] ?? '') === 'CANCELLED'): ?>
                            <tr>
                                <th class="bg-light"><i class="fas fa-user-times me-2 text-danger"></i>من ألغى</th>
                                <td>
                                    <?php
                                    $cancelledByName = trim($appointment['cancelled_by_name'] ?? '');
                                    if (!empty($appointment['cancelled_by']) && $cancelledByName !== '') {
                                        echo htmlspecialchars($cancelledByName) . ' <small class="text-muted">(#' . (int)$appointment['cancelled_by'] . ')</small>';
                                    } else {
                                        echo '<span class="text-muted">— غير معروف —</span>';
                                    }
                                    ?>
                                </td>
                            </tr>
                            <tr>
                                <th class="bg-light"><i class="fas fa-clock me-2 text-danger"></i>تاريخ الإلغاء</th>
                                <td><?php echo formatDateTime($appointment['cancelled_at'] ?? $appointment['updated_at']); ?></td>
                            </tr>
                            <tr>
                                <th class="bg-light"><i class="fas fa-comment-dots me-2 text-danger"></i>سبب الإلغاء</th>
                                <td><?php echo !empty($appointment['cancellation_reason']) ? nl2br(htmlspecialchars($appointment['cancellation_reason'])) : '<span class="text-muted">— بدون سبب —</span>'; ?></td>
                            </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <script>
    function confirmCancel(id) {
        var reason = prompt('هل أنت متأكد من إلغاء هذا الموعد؟\nاختياري: أدخل سبب الإلغاء:');
    if (reason === null) return;
        var url = 'appointments.php?action=update_status&id=' + id + '&status=CANCELLED&reason=' + encodeURIComponent(reason || '');
        window.location.href = url;
    }
    function confirmComplete(id) {
        if (confirm('هل أنت متأكد من إكمال هذا الموعد؟ سيتم إنشاء زيارة مرتبطة تلقائياً.')) {
            window.location.href = 'appointments.php?action=update_status&id=' + id + '&status=COMPLETED';
        }
    }
    </script>
    <?php
}

function showWorkingHoursManagement() {
    global $pdo, $permissionsManager, $userPermissions, $_SESSION;
    
    if (!canViewAllData($_SESSION['user_id'], $permissionsManager)) {
        showMessage('error', 'ليس لديك صلاحية للوصول إلى هذه الصفحة');
        header('Location: appointments.php');
        exit;
    }
    
    $doctors = getDoctorsList($pdo, true);
    
    if (empty($doctors)) {
        echo '<div class="alert alert-warning">لا توجد أطباء مسجلين في النظام</div>';
        return;
    }
    
    $selectedDoctor = $_GET['doctor_id'] ?? ($doctors[0]['id'] ?? null);
    
    $workingHours = [];
    if ($selectedDoctor) {
        $workingHours = getDoctorWorkingHours($selectedDoctor);
    }
    ?>
    
    <div class="container-fluid">

        <div class="row">
            <div class="col-md-12">
                <div class="card">
                    <div class="card-header">
                        <h5 class="card-title mb-0">ساعات العمل</h5>
                    </div>
                    <div class="card-body">
                        <form method="GET" class="row g-3 mb-4" autocomplete="off">
                            <input type="hidden" name="action" value="working_hours">
                            <div class="col-md-6 d-flex align-items-end gap-2">
                                <div class="flex-grow-1">
                                    <label class="form-label">اختر الطبيب:</label>
                                    <select name="doctor_id" class="form-select" autocomplete="off">
                                        <option value="">-- اختر الطبيب --</option>
                                        <?php $deptNamesMapWh = getDepartmentsNameMap($pdo, false); ?>
                                        <?php foreach ($doctors as $doctor): ?>
                                            <option value="<?php echo $doctor['id']; ?>" 
                                                <?php echo $selectedDoctor == $doctor['id'] ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($doctor['first_name'] . ' ' . $doctor['father_name'] . ' ' . $doctor['last_name'] . formatDoctorDeptSuffix($doctor['department_ids'] ?? '', $deptNamesMapWh)); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <button type="submit" class="btn btn-primary mb-1"><i class="fas fa-eye me-1"></i>عرض</button>
                            </div>
                        </form>
                        
                        <?php if ($selectedDoctor && !empty($workingHours)): ?>
                        <form method="POST" action="appointments.php?action=save_working_hours&doctor_id=<?php echo $selectedDoctor; ?>">
                            <input type="hidden" name="csrf_token" value="<?php echo generateCSRFToken(); ?>">
                            <div class="alert alert-info py-2 mb-2" style="font-size:13px;">
                                <i class="fas fa-info-circle"></i> أدخل الأوقات بنظام 24 ساعة (مثلاً 15:00 للساعة 3 مساءً، 19:00 للساعة 7 مساءً).
                            </div>
                            <div class="table-responsive">
                                <table class="table table-bordered working-hours-table">
                                    <thead class="table-light" style="text-align: center;">
                                        <tr>
                                            <th width="15%">اليوم</th>
                                            <th width="10%">الحالة</th>
                                            <th width="15%">وقت البدء</th>
                                            <th width="15%">وقت الانتهاء</th>
                                            <th width="20%">الحد الأقصى للمواعيد</th>
                                            <th width="25%">الفترة بين المواعيد (دقائق)</th>
                                        </tr>
                                    </thead>
                                    <tbody style="text-align: center;">
                                        <?php
                                        $arabicDays = [
                                            'SATURDAY' => 'السبت',
                                            'SUNDAY' => 'الأحد',
                                            'MONDAY' => 'الإثنين',
                                            'TUESDAY' => 'الثلاثاء',
                                            'WEDNESDAY' => 'الأربعاء',
                                            'THURSDAY' => 'الخميس',
                                            'FRIDAY' => 'الجمعة'
                                        ];
                                        
                                        foreach ($workingHours as $hours): 
                                            $dayKey = $hours['day_of_week'];
                                            $dayName = $arabicDays[$dayKey] ?? $dayKey;
                                        ?>
                                            <tr>
                                                <td><strong><?php echo $dayName; ?></strong></td>
                                                <td>
                                                    <div class="form-check form-switch">
                                                        <input class="form-check-input day-toggle" type="checkbox" 
                                                               name="is_active[<?php echo $dayKey; ?>]" 
                                                               value="1" 
                                                               <?php echo $hours['is_active'] ? 'checked' : ''; ?>>
                                                    </div>
                                                </td>
                                                <td>
                                                    <input type="time" class="form-select width-100 time-input" 
                                                           name="start_time[<?php echo $dayKey; ?>]" 
                                                           value="<?php echo substr($hours['start_time'], 0, 5); ?>"
                                                           <?php echo !$hours['is_active'] ? 'disabled' : ''; ?>>
                                                </td>
                                                <td>
                                                    <input type="time" class="form-select time-input" 
                                                           name="end_time[<?php echo $dayKey; ?>]" 
                                                           value="<?php echo substr($hours['end_time'], 0, 5); ?>"
                                                           <?php echo !$hours['is_active'] ? 'disabled' : ''; ?>>
                                                </td>
                                                <td>
                                                    <input type="number" class="form-select width-100" 
                                                           name="max_appointments[<?php echo $dayKey; ?>]" 
                                                           value="<?php echo $hours['max_appointments_per_day']; ?>"
                                                           min="1" max="100"
                                                           <?php echo !$hours['is_active'] ? 'disabled' : ''; ?>>
                                                </td>
                                                <td>
                                                    <input type="number" class="form-select width-100" 
                                                           name="appointment_interval[<?php echo $dayKey; ?>]" 
                                                           value="<?php echo $hours['appointment_interval']; ?>"
                                                           min="5" max="60" step="5"
                                                           <?php echo !$hours['is_active'] ? 'disabled' : ''; ?>>
                                                </td>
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
                                    <li>الفترة بين المواعيد تحدد المدة بالدقائق بين كل موعد والموعد التالي</li>
                                    <li><strong>عند إكمال الموعد، سيتم إنشاء زيارة مرتبطة تلقائياً</strong></li>
                                </ul>
                            </div>
                            
                            <div class="d-flex gap-2 mt-4">
                                <button type="submit" name="save_working_hours" class="btn btn-primary">
                                    <i class="fas fa-save me-2"></i>حفظ ساعات العمل
                                </button>
                                <a href="appointments.php" class="btn btn-light">إلغاء</a>
                            </div>
                        </form>
                        <?php elseif ($selectedDoctor): ?>
                            <div class="alert alert-warning text-center">
                                <i class="fas fa-exclamation-triangle me-2"></i>
                                لم يتم العثور على ساعات عمل للطبيب المحدد
                            </div>
                        <?php else: ?>
                            <div class="alert alert-info text-center">
                                <i class="fas fa-info-circle me-2"></i>
                                يرجى اختيار طبيب لعرض وإدارة ساعات العمل
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script>
    $(document).ready(function() {
        $('.day-toggle').change(function() {
            const isChecked = $(this).is(':checked');
            const row = $(this).closest('tr');
            row.find('.time-input, .form-select').prop('disabled', !isChecked);
            
            if (isChecked) {
                const startTime = row.find('input[name*="start_time"]');
                const endTime = row.find('input[name*="end_time"]');
                const maxAppointments = row.find('input[name*="max_appointments"]');
                const interval = row.find('input[name*="appointment_interval"]');
                
                if (!startTime.val()) startTime.val('09:00');
                if (!endTime.val()) endTime.val('17:00');
                if (!maxAppointments.val()) maxAppointments.val('20');
                if (!interval.val()) interval.val('15');
            }
        });
        
        $('.day-toggle:checked').each(function() {
            const row = $(this).closest('tr');
            row.find('.time-input, .form-select').prop('disabled', false);
        });
    });
    </script>
    <?php
}

function getCalendarAppointments($doctorId, $startDate, $endDate) {
    global $pdo;
    try {
        $sql = "
            SELECT a.id, a.appointment_number, a.appointment_date, a.appointment_time, a.duration, a.status, a.appointment_type,
                   p.first_name as patient_first_name, p.father_name as patient_father_name, p.last_name as patient_last_name, p.patient_number,
                   s.service_name_ar, s.procedure_duration, s.recovery_interval
            FROM appointments a
            JOIN patients p ON a.patient_id = p.id
            LEFT JOIN services s ON a.service_id = s.id
            WHERE a.doctor_id = ?
              AND a.appointment_date BETWEEN ? AND ?
              AND a.status NOT IN ('CANCELLED')
            ORDER BY a.appointment_date ASC, a.appointment_time ASC
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$doctorId, $startDate, $endDate]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        error_log("Error getting calendar appointments: " . $e->getMessage());
        return [];
    }
}

function showCalendarView() {
    global $pdo, $permissionsManager, $userPermissions, $_SESSION;

    $userCanViewAll = canViewAllData($_SESSION['user_id'], $permissionsManager);

    // تحديد الطبيب
    $doctorId = 0;
    if ($userCanViewAll) {
        $doctorId = (int)($_GET['doctor_id'] ?? 0);
    } else {
        $doctorId = (int)($_SESSION['employee_id'] ?? 0);
    }

    // نطاق 30 يوماً مع تنقّل بين النوافذ
    $window = 30;
    $co = (int)($_GET['co'] ?? 0);
    if ($co < 0) { $co = 0; }
    $startDate = date('Y-m-d', strtotime("+{$co} days"));
    $endDate   = date('Y-m-d', strtotime("{$startDate} +" . ($window - 1) . " days"));

    $doctors = [];
    if ($userCanViewAll) {
        $doctors = getDoctorsList($pdo, true);
    }

    $tmin = function($t) {
        $p = explode(':', (string)$t);
        return ((int)($p[0] ?? 0)) * 60 + ((int)($p[1] ?? 0));
    };

    // المحور الزمني ثابت: من 9:00 صباحاً حتى 9:00 مساءً
    $whMap = [];
    $globalStartMin = 9 * 60;
    $globalEndMin   = 21 * 60;
    if ($doctorId) {
        $whList = getDoctorWorkingHours($doctorId);
        foreach ($whList as $wh) {
            $whMap[$wh['day_of_week']] = $wh;
        }
    }

    // جلب المواعيد وتجميعها حسب التاريخ
    $appointments = $doctorId ? getCalendarAppointments($doctorId, $startDate, $endDate) : [];
    $byDate = [];
    foreach ($appointments as $a) {
        $byDate[$a['appointment_date']][] = $a;
    }

    $pxPerMin = 2.0;
    $hourH = (int)(60 * $pxPerMin);
    $halfH = (int)(15 * $pxPerMin);
    $timelineHeight = (int)(($globalEndMin - $globalStartMin) * $pxPerMin);

    $arabicDays = [
        'SATURDAY' => 'السبت', 'SUNDAY' => 'الأحد', 'MONDAY' => 'الإثنين',
        'TUESDAY' => 'الثلاثاء', 'WEDNESDAY' => 'الأربعاء', 'THURSDAY' => 'الخميس', 'FRIDAY' => 'الجمعة'
    ];
    $arabicMonths = [
        'Jan' => 'يناير', 'Feb' => 'فبراير', 'Mar' => 'مارس', 'Apr' => 'أبريل', 'May' => 'مايو', 'Jun' => 'يونيو',
        'Jul' => 'يوليو', 'Aug' => 'أغسطس', 'Sep' => 'سبتمبر', 'Oct' => 'أكتوبر', 'Nov' => 'نوفمبر', 'Dec' => 'ديسمبر'
    ];
    $statusMeta = [
        'SCHEDULED'   => ['label' => 'مجدول',      'cls' => 'secondary'],
        'CONFIRMED'   => ['label' => 'مؤكد',       'cls' => 'info'],
        'IN_PROGRESS' => ['label' => 'قيد التنفيذ', 'cls' => 'warning'],
        'COMPLETED'   => ['label' => 'مكتمل',      'cls' => 'success'],
        'CANCELLED'   => ['label' => 'ملغى',       'cls' => 'danger'],
        'NO_SHOW'     => ['label' => 'لم يحضر',    'cls' => 'dark']
    ];

    // قائمة الانتظار في تقويم الطبيب تخصّه وحده، وكل القائمة عند عدم التحديد
    $waiting = getWaitingList('WAITING', $doctorId);

    // بناء الأعمدة
    $colsHtml = '';
    $selectedDoctorName = '';
    if ($doctorId) {
        foreach ($doctors as $d) {
            if ($d['id'] == $doctorId) { $selectedDoctorName = $d['first_name'] . ' ' . $d['father_name'] . ' ' . $d['last_name']; break; }
        }
        if (!$selectedDoctorName) {
            $stmt = $pdo->prepare("SELECT first_name, father_name, last_name FROM employees WHERE id = ?");
            $stmt->execute([$doctorId]);
            $emp = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($emp) { $selectedDoctorName = trim($emp['first_name'] . ' ' . $emp['father_name'] . ' ' . $emp['last_name']); }
        }
    }

    for ($i = 0; $i < $window; $i++) {
        $date = date('Y-m-d', strtotime("{$startDate} +{$i} days"));
        $ts = strtotime($date);
        $dayKey = strtoupper(date('l', $ts));
        $wh = $whMap[$dayKey] ?? null;
        // بدون طبيب محدد نعرض كل الأيام صالحة للسحب بدل رسالة «غير متاح»
        $active = $doctorId ? ($wh && !empty($wh['is_active'])) : true;
        $dateAppointments = $byDate[$date] ?? [];
        $isToday = ($date === date('Y-m-d'));

        $dnum = date('j', $ts);
        $mname = $arabicMonths[date('M', $ts)] ?? date('M', $ts);
        $wname = $arabicDays[$dayKey] ?? $dayKey;

        $blocksHtml = '';

        if ($active) {
            $sMin = $tmin($wh['start_time']);
            $eMin = $tmin($wh['end_time']);
            if ($sMin > $globalStartMin) {
                $h = (int)(($sMin - $globalStartMin) * $pxPerMin);
                $blocksHtml .= "<div class='cal-shade' style='top:0;height:{$h}px'></div>";
            }
            if ($eMin < $globalEndMin) {
                $top = (int)(($eMin - $globalStartMin) * $pxPerMin);
                $h = (int)(($globalEndMin - $eMin) * $pxPerMin);
                $blocksHtml .= "<div class='cal-shade' style='top:{$top}px;height:{$h}px'></div>";
            }
            if (!empty($wh['break_start']) && !empty($wh['break_end']) && $wh['break_start'] !== '00:00:00' && $wh['break_end'] !== '00:00:00') {
                $bS = $tmin($wh['break_start']);
                $bE = $tmin($wh['break_end']);
                if ($bS < $bE) {
                    $top = (int)(($bS - $globalStartMin) * $pxPerMin);
                    $h = (int)(($bE - $bS) * $pxPerMin);
                    $blocksHtml .= "<div class='cal-break' style='top:{$top}px;height:{$h}px' title='فترة راحة'></div>";
                }
            }
        } else {
            $blocksHtml .= "<div class='cal-off' style='top:0;height:{$timelineHeight}px'><span>غير متاح</span></div>";
        }

        foreach ($dateAppointments as $a) {
            $blocksHtml .= renderCalendarBlock($a, $globalStartMin, $pxPerMin, $statusMeta);
        }

        $colCls = $isToday ? 'cal-col today' : 'cal-col';
        $colsHtml .= "
            <div class='{$colCls}' data-date='{$date}'>
                <div class='cal-col-header'>
                    <div class='cal-dnum'>{$dnum}</div>
                    <div class='cal-dname'>{$wname}</div>
                    <div class='cal-mname'>{$mname}</div>
                </div>
                <div class='cal-timeline' style='height:{$timelineHeight}px;background-size:auto {$halfH}px;'>
                    {$blocksHtml}
                </div>
            </div>";
    }

    $doctorOptions = '';
    $deptNamesMapCal = getDepartmentsNameMap($pdo, false);
    foreach ($doctors as $d) {
        $doctorOptions .= "<option value=\"{$d['id']}\"" . ($d['id'] == $doctorId ? ' selected' : '') . ">" .
            htmlspecialchars($d['first_name'] . ' ' . $d['father_name'] . ' ' . $d['last_name'] . formatDoctorDeptSuffix($d['department_ids'] ?? '', $deptNamesMapCal)) . "</option>";
    }

    // تسميات محور الوقت (عند تمام الساعة فقط)
    $axisLabels = '';
    for ($h = 9; $h <= 21; $h++) {
        $top = (int)(($h - 9) * 60 * $pxPerMin);
        $axisLabels .= "<div class='cal-axis-label' style='top:{$top}px'>" . sprintf('%02d:00', $h) . "</div>";
    }
    ?>
    <style>
        .cal-toolbar { display:flex; flex-wrap:wrap; gap:12px; align-items:center; margin-bottom:14px; }
        .cal-range { font-weight:600; }
        .cal-scroll { overflow-x:auto; padding-bottom:10px; border:1px solid var(--border-color); border-radius:8px; background:var(--card-bg); }
        .cal-grid { display:flex; min-width:max-content; }
        .cal-axis { width:58px; flex:0 0 58px; border-right:1px solid var(--border-color); display:flex; flex-direction:column; background:var(--card-bg); }
        .cal-axis-head { height:58px; display:flex; align-items:center; justify-content:center; border-bottom:1px solid var(--border-color); background:var(--light); font-weight:700; font-size:.8rem; }
        .cal-axis-body { position:relative; background-image:repeating-linear-gradient(to bottom, var(--border-color) 0, var(--border-color) 1px, transparent 1px, transparent {$halfH}px); }
        .cal-axis-label { position:absolute; right:5px; transform:translateY(-50%); font-size:.72rem; color:var(--text-muted); white-space:nowrap; font-weight:600; }
        .cal-col { width:155px; flex:0 0 155px; border-left:1px solid var(--border-color); display:flex; flex-direction:column; }
        .cal-col:first-child { border-left:none; }
        .cal-col.today .cal-col-header { background:var(--primary); color:#fff; }
        .cal-col-header { text-align:center; padding:6px 4px; height:58px; display:flex; flex-direction:column; align-items:center; justify-content:center; border-bottom:1px solid var(--border-color); background:var(--light); position:sticky; top:0; }
        .cal-dnum { font-size:1.1rem; font-weight:700; line-height:1.1; }
        .cal-dname { font-size:.82rem; }
        .cal-mname { font-size:.72rem; opacity:.7; }
        .cal-timeline { position:relative; background-image:repeating-linear-gradient(to bottom, var(--border-color) 0, var(--border-color) 1px, transparent 1px, transparent {$halfH}px); }
        .cal-shade { position:absolute; left:0; right:0; background:var(--filter-bg); }
        .cal-break { position:absolute; left:0; right:0; background:repeating-linear-gradient(45deg, rgba(var(--danger-rgb),.14), rgba(var(--danger-rgb),.14) 6px, var(--card-bg) 6px, var(--card-bg) 12px); }
        .cal-off { position:absolute; left:0; right:0; background:var(--filter-bg); display:flex; align-items:center; justify-content:center; color:var(--text-muted); font-size:.8rem; }
        .cal-block { position:absolute; left:4px; right:4px; border-radius:6px; padding:3px 6px; color:#fff; overflow:hidden; font-size:.7rem; line-height:1.15; box-shadow:0 1px 2px rgba(0,0,0,.18); text-decoration:none; border:1px solid rgba(0,0,0,.05); }
        .cal-block:hover { filter:brightness(1.05); }
        .cal-block .cb-time { font-weight:700; }
        .cal-block .cb-patient { font-weight:600; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .cal-block .cb-service { white-space:nowrap; overflow:hidden; text-overflow:ellipsis; opacity:.95; }
        .cal-block .cb-dur { opacity:.85; }
        .cal-legend { display:flex; gap:16px; flex-wrap:wrap; margin-top:12px; font-size:.82rem; color:var(--text-muted); }
        .cal-legend span { display:inline-flex; align-items:center; gap:6px; }
        .cal-legend i { width:13px; height:13px; border-radius:3px; display:inline-block; }
        .wait-drag-chip { cursor:grab; background:var(--primary-light); border:1px solid var(--primary); border-radius:8px; padding:6px 10px; min-width:140px; max-width:220px; user-select:none; color:var(--text-color); }
        .wait-drag-chip .wc-name { font-weight:600; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .wait-drag-chip .wc-meta { font-size:.74rem; color:var(--text-muted); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .wait-drag-chip.selected { outline:2px solid var(--primary); background:rgba(var(--primary-rgb),.22); }
        .wait-drag-chip.booked { opacity:.45; text-decoration:line-through; cursor:default; }
        .wait-drag-chip.disabled { opacity:.5; cursor:not-allowed; background:var(--filter-bg); border-color:var(--border-color); }

        .cal-busy-note { font-size:.78rem; color:var(--danger); margin-top:6px; }
        .wait-drag-chip.dragging { opacity:.6; }
        .cal-col.cal-drop-hover .cal-timeline { background-color:rgba(var(--success-rgb),.18) !important; box-shadow: inset 0 0 0 2px var(--success); }
        .cal-block-drag { cursor:grab; }
    </style>

    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="fas fa-calendar-week me-2"></i>مواعيد<?php if ($selectedDoctorName): ?><span style="color:#ffffff;"> (<?php echo htmlspecialchars($selectedDoctorName); ?>)</span><?php endif; ?></h2>
                <p class="mb-0 small">عرض مواعيد الطبيب على مدى 30 يوماً وفق ساعات العمل</p>
            </div>
        </div>
    </div>

    <div class="cal-toolbar no-print">
        <a href="appointments.php" class="btn btn-outline-secondary"><i class="fas fa-arrow-right me-1"></i>رجوع</a>
        <?php if ($userCanViewAll && $doctorOptions): ?>
        <form method="GET" action="appointments.php" class="d-flex align-items-center gap-2" autocomplete="off" id="calDoctorForm">
            <input type="hidden" name="action" value="calendar">
            <input type="hidden" name="co" value="<?php echo $co; ?>">
            <label class="form-label mb-0">الطبيب:</label>
            <select name="doctor_id" id="cal_doctor_id" class="form-select" style="width:auto;" autocomplete="off">
                <option value="">-- اختر الطبيب --</option>
                <?php echo $doctorOptions; ?>
            </select>
            <button type="submit" class="btn btn-primary"><i class="fas fa-eye me-1"></i>عرض</button>
        </form>
        <?php endif; ?>

        <div class="btn-group" role="group">
            <a href="appointments.php?action=calendar&co=<?php echo max(0, $co - 1); ?>&doctor_id=<?php echo $doctorId; ?>" class="btn btn-light">
                <i class="fas fa-chevron-right me-1"></i>السابق
            </a>
            <a href="appointments.php?action=calendar&doctor_id=<?php echo $doctorId; ?>" class="btn btn-light">
                <i class="fas fa-calendar-day me-1"></i>اليوم
            </a>
            <a href="appointments.php?action=calendar&co=<?php echo $co + 1; ?>&doctor_id=<?php echo $doctorId; ?>" class="btn btn-light">
                التالي<i class="fas fa-chevron-left ms-1"></i>
            </a>
        </div>

        <span class="cal-range"><?php echo formatDate($startDate) . ' — ' . formatDate($endDate); ?></span>
        <?php if ($selectedDoctorName): ?>
            <span class="badge bg-primary"><?php echo htmlspecialchars($selectedDoctorName); ?></span>
        <?php endif; ?>
    </div>

        <div class="card shadow-sm mb-3">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h6 class="mb-0"><i class="fas fa-user-clock me-2"></i>قائمة الانتظار — اسحب المريض إلى يوم، أو انقر عليه ثم اختر اليوم</h6>
                <span class="badge bg-secondary" id="calWaitingCount"><?php echo count($waiting); ?></span>
            </div>
            <div class="card-body">
                <div id="calWaitingPanel">
                    <?php echo renderCalendarWaitingPanel($waiting, $doctorId); ?>
                </div>
            </div>
        </div>

        <div class="cal-scroll">
            <div class="cal-grid">
                <div class="cal-axis">
                    <div class="cal-axis-head">الوقت</div>
                    <div class="cal-axis-body" style="height:{$timelineHeight}px;background-size:auto {$halfH}px;">
                        <?php echo $axisLabels; ?>
                    </div>
                </div>
                <?php echo $colsHtml; ?>
            </div>
        </div>

        <div class="cal-legend">
            <?php foreach ($statusMeta as $m): ?>
                <span><i class="bg-<?php echo $m['cls']; ?>"></i><?php echo $m['label']; ?></span>
            <?php endforeach; ?>
            <span><i style="background:repeating-linear-gradient(45deg, rgba(var(--danger-rgb),.14), rgba(var(--danger-rgb),.14) 6px, var(--card-bg) 6px, var(--card-bg) 12px);"></i>فترة راحة</span>
            <span><i style="background:var(--filter-bg);"></i>خارج ساعات العمل</span>
        </div>

        <script>
        $(function(){
            var GLOBAL_START = <?php echo (int)$globalStartMin; ?>;
            var PX_PER_MIN = <?php echo $pxPerMin; ?>;
            var DOCTOR_ID = <?php echo (int)$doctorId; ?>;
            var justDragged = false;

            function minToTime(m){ var h = Math.floor(m/60), mm = m%60; return (h<10?'0':'')+h+':'+(mm<10?'0':'')+mm; }
            function timeToMin(t){ var p = (t||'0').split(':'); return ((+p[0])*60) + (+p[1]); }

            function buildBlock(id, date, time, dur, name, svc){
                var top = Math.max(0, Math.round((timeToMin(time) - GLOBAL_START) * PX_PER_MIN));
                var h = Math.max(15 * PX_PER_MIN, Math.round(dur * PX_PER_MIN));
                return "<div class='cal-block bg-secondary cal-block-drag' data-id='"+id+"' data-date='"+date+"' data-time='"+time+"' style='top:"+top+"px;height:"+h+"px' title='"+name+" - "+svc+" ("+dur+" د)'>"+
                    "<div class='cb-time'>"+time+"</div>"+
                    "<div class='cb-patient'>"+name+"</div>"+
                    "<div class='cb-service'>"+svc+"</div>"+
                    "<div class='cb-dur'>"+dur+" دقيقة</div></div>";
            }

            function bindBlock($b){
                $b.draggable({ revert:'invalid', zIndex:1000, helper:'original',
                    start:function(){ $(this).css('opacity',.7); },
                    stop:function(){ $(this).css({ opacity:1, width:'', left:'' }); } });
                $b.off('dragstop.block').on('dragstop.block', function(){ justDragged = true; setTimeout(function(){ justDragged = false; }, 60); });
                $b.off('click.block').on('click.block', function(){ if(justDragged) return; window.location = 'appointments.php?action=view&id=' + $(this).data('id'); });
            }

            $('.cal-block-drag').each(function(){ bindBlock($(this)); });

            $('.wait-drag-chip').not('.disabled').draggable({ helper:'clone', zIndex:1000,
                start:function(){ $(this).addClass('dragging'); },
                stop:function(){ $(this).removeClass('dragging'); } });

            var selectedWaiting = null;
            $('.wait-drag-chip').on('click', function(){
                if ($(this).hasClass('dragging')) return;
                if ($(this).hasClass('booked') || $(this).hasClass('disabled')) return;
                $('.wait-drag-chip').removeClass('selected');
                $(this).addClass('selected');
                selectedWaiting = {
                    patientId: $(this).data('patient-id'),
                    serviceId: $(this).data('service-id'),
                    departmentId: $(this).data('department-id'),
                    doctorId: $(this).data('doctor-id'),
                    waitingId: $(this).data('waiting-id')
                };
            });

            $('.cal-col').droppable({
                accept: '.cal-block-drag, .wait-drag-chip',
                hoverClass: 'cal-drop-hover',
                drop: function(event, ui){
                    var $col = $(this);
                    var date = $col.data('date');
                    var $tl = $col.find('.cal-timeline');
                    var y = event.pageY - $tl.offset().top;
                    var prefMin = GLOBAL_START + Math.round(y / PX_PER_MIN / 15) * 15;
                    var $drag = ui.draggable;
                    if ($drag.hasClass('wait-drag-chip')) {
                        calendarDropAdd($drag.data('patient-id'), $drag.data('service-id'), $drag.data('department-id'), $drag.data('waiting-id'), date, prefMin, $drag, $drag.data('doctor-id'));
                    } else if ($drag.hasClass('cal-block-drag')) {
                        var $origCol = $drag.closest('.cal-col');
                        calendarMove($drag.data('id'), date, prefMin, $drag, $col, $origCol);
                    }
                }
            });

            $('.cal-col').on('click', function(e){
                if (e.target.closest('.cal-block-drag')) return;
                if (!selectedWaiting) return;
                var date = $(this).data('date');
                calendarDropAdd(selectedWaiting.patientId, selectedWaiting.serviceId, selectedWaiting.departmentId, selectedWaiting.waitingId, date, null, $('.wait-drag-chip.selected'), selectedWaiting.doctorId);
            });

            function calendarDropAdd(pid, sid, did, wid, date, prefMin, $chip, chipDoctorId){
                var fd = new FormData();
                fd.append('csrf_token', window.csrfToken || '');
                fd.append('patient_id', pid);
                fd.append('service_id', sid);
                fd.append('department_id', did);
                // عند عرض كل الأطباء يُؤخذ الطبيب من بيانات المريض في قائمة الانتظار
                fd.append('doctor_id', chipDoctorId || DOCTOR_ID);
                fd.append('date', date);
                fd.append('pref_min', prefMin === null ? '' : prefMin);
                fd.append('waiting_id', wid);
                fetch('appointments.php?action=calendar_drop_add', { method:'POST', headers:{ 'X-CSRF-Token': window.csrfToken || '' }, body: fd })
                .then(function(r){ return r.json(); })
                .then(function(res){
                    if (res && res.success) {
                        var name = $chip.find('.wc-name').text();
                        var svc = $chip.find('.wc-meta').text();
                        var html = buildBlock(res.id, res.date, res.time, res.duration, name, svc);
                        var $col = $('.cal-col[data-date="'+res.date+'"]');
                        $col.find('.cal-timeline').append(html);
                        bindBlock($col.find('.cal-block-drag').last());
                        if (wid) { $('.wait-drag-chip[data-waiting-id="'+wid+'"]').addClass('booked').removeClass('selected'); }
                        if (window.showToast) window.showToast('تم الحجز في '+res.date+' الساعة '+res.time, 'success');
                    } else {
                        alert((res && res.message) ? res.message : 'تعذر الحجز');
                    }
                })
                .catch(function(){ alert('تعذر الحجز'); });
            }

            function calendarMove(aid, date, prefMin, $block, $col, $origCol){
                var revertBlock = function(){
                    var top = Math.max(0, Math.round((timeToMin($block.data('time')) - GLOBAL_START) * PX_PER_MIN));
                    $block.css('top', top + 'px');
                    $origCol.find('.cal-timeline').append($block);
                };
                var fd = new FormData();
                fd.append('csrf_token', window.csrfToken || '');
                fd.append('appointment_id', aid);
                fd.append('date', date);
                fd.append('pref_min', prefMin);
                fetch('appointments.php?action=calendar_move', { method:'POST', headers:{ 'X-CSRF-Token': window.csrfToken || '' }, body: fd })
                .then(function(r){ return r.json(); })
                .then(function(res){
                    if (res && res.success) {
                        $block.attr('data-date', res.date).attr('data-time', res.time);
                        var top = Math.max(0, Math.round((timeToMin(res.time) - GLOBAL_START) * PX_PER_MIN));
                        $block.css('top', top + 'px');
                        $block.find('.cb-time').text(res.time);
                        $col.find('.cal-timeline').append($block);
                        if (window.showToast) window.showToast('تم نقل الموعد إلى '+res.date+' '+res.time, 'success');
                    } else {
                        revertBlock();
                        alert((res && res.message) ? res.message : 'تعذر النقل');
                    }
                })
                .catch(function(){ revertBlock(); alert('تعذر النقل'); });
            }
        });
        </script>
    <?php
}

function renderCalendarBlock($a, $globalStartMin, $pxPerMin, $statusMeta) {
    $tmin = function($t){ $p = explode(':', (string)$t); return ((int)($p[0] ?? 0)) * 60 + ((int)($p[1] ?? 0)); };
    $startMin = $tmin($a['appointment_time']);
    $proc = (int)($a['procedure_duration'] ?? 0);
    $dur  = $proc > 0 ? $proc : (int)($a['duration'] ?? 30);
    $top  = (int)(($startMin - $globalStartMin) * $pxPerMin);
    if ($top < 0) { $top = 0; }
    $h    = max((int)(15 * $pxPerMin), (int)($dur * $pxPerMin));
    $meta = $statusMeta[$a['status']] ?? ['label' => $a['status'], 'cls' => 'secondary'];
    $pname = htmlspecialchars(trim($a['patient_first_name'] . ' ' . ($a['patient_father_name'] ?? '') . ' ' . $a['patient_last_name']));
    $svc   = htmlspecialchars($a['service_name_ar'] ?? '—');
    $timeLabel = substr($a['appointment_time'], 0, 5);
    $id = (int)$a['id'];
    $date = htmlspecialchars($a['appointment_date']);
    $time = htmlspecialchars($a['appointment_time']);
    return "<div class='cal-block bg-{$meta['cls']} cal-block-drag' data-id='{$id}' data-date='{$date}' data-time='{$time}' style='top:{$top}px;height:{$h}px' title='{$pname} - {$svc} ({$dur} د)'>
        <div class='cb-time'>{$timeLabel}</div>
        <div class='cb-patient'>{$pname}</div>
        <div class='cb-service'>{$svc}</div>
        <div class='cb-dur'>{$dur} دقيقة</div>
    </div>";
}

function renderCalendarWaitingPanel($waiting, $calendarDoctorId = 0) {
    if (empty($waiting)) {
        return '<div class="text-center text-muted py-2 small">لا يوجد مرضى في قائمة الانتظار حالياً</div>';
    }
    $html = '<div class="d-flex flex-wrap gap-2" id="calWaitingChips">';
    foreach ($waiting as $w) {
        $pname = htmlspecialchars(trim($w['patient_first_name'] . ' ' . ($w['patient_father_name'] ?? '') . ' ' . $w['patient_last_name']));
        $svc   = htmlspecialchars($w['service_name_ar'] ?? '—');
        $pno   = htmlspecialchars((string)($w['patient_number'] ?? '—'));
        $dname = htmlspecialchars(trim(($w['doctor_first_name'] ?? '') . ' ' . ($w['doctor_father_name'] ?? '') . ' ' . ($w['doctor_last_name'] ?? '')));
        $meta  = $svc . (!empty($dname) ? ' • د. ' . $dname : '');
        $waitingDoctorId = (int)($w['doctor_id'] ?? 0);
        $noService = empty($w['service_id']);
        $disabled = ($calendarDoctorId > 0 && $waitingDoctorId > 0 && $waitingDoctorId !== (int)$calendarDoctorId);
        if ($disabled || $noService) {
            $hint = $noService
                ? 'طلب من البوابة — الإجراء يحدده الاستقبال (احجز عبر نموذج المواعيد)'
                : 'هذا المريض مسجّل لطبيب آخر';
            $html .= "<div class='wait-drag-chip disabled' title='{$hint}'>
                <div class='wc-name'>{$pname}</div>
                <div class='wc-meta'>{$meta} • <span dir='ltr'>{$pno}</span> • " . ($noService ? '(بلا إجراء)' : '(طبيب آخر)') . "</div>
            </div>";
        } else {
            $html .= "<div class='wait-drag-chip' data-patient-id='" . (int)$w['patient_id'] . "' data-service-id='" . (int)$w['service_id'] . "' data-department-id='" . (int)$w['department_id'] . "' data-doctor-id='" . $waitingDoctorId . "' data-waiting-id='" . (int)$w['id'] . "' title='اسحب إلى يوم أو انقر ثم اختر اليوم'>
                <div class='wc-name'>{$pname}</div>
                <div class='wc-meta'>{$meta} • <span dir='ltr'>{$pno}</span></div>
            </div>";
        }
    }
    $html .= '</div>';
    return $html;
}

function calendarGetWorkingHoursForDate($doctorId, $date) {
    $whList = getDoctorWorkingHours($doctorId);
    $dayKey = strtoupper(date('l', strtotime($date)));
    foreach ($whList as $wh) {
        if (($wh['day_of_week'] ?? '') === $dayKey) return $wh;
    }
    return null;
}

function calendarHasConflict($doctorId, $date, $startMin, $durMin, $excludeId = 0) {
    global $pdo;
    $startSec = $startMin * 60;
    $endSec = ($startMin + $durMin) * 60;
    $sql = "SELECT id FROM appointments
            WHERE doctor_id = ? AND appointment_date = ? AND status NOT IN ('CANCELLED')
              AND ? < TIME_TO_SEC(appointment_time) + (duration * 60)
              AND ? > TIME_TO_SEC(appointment_time)";
    $params = [$doctorId, $date, $startSec, $endSec];
    if ($excludeId) { $sql .= " AND id <> ?"; $params[] = $excludeId; }
    $sql .= " LIMIT 1";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (bool)$stmt->fetch();
}

function calendarFindFreeSlot($doctorId, $date, $prefMin, $durMin, $excludeId = 0, $patientId = 0) {
    global $pdo;
    $wh = calendarGetWorkingHoursForDate($doctorId, $date);
    if (!$wh || empty($wh['is_active'])) return null;
    $tmin = function($t){ $p = explode(':', (string)$t); return ((int)($p[0] ?? 0)) * 60 + ((int)($p[1] ?? 0)); };
    $s = $tmin($wh['start_time']);
    $e = $tmin($wh['end_time']);
    $bS = (!empty($wh['break_start']) && $wh['break_start'] !== '00:00:00') ? $tmin($wh['break_start']) : null;
    $bE = (!empty($wh['break_end']) && $wh['break_end'] !== '00:00:00') ? $tmin($wh['break_end']) : null;
    $step = 15;
    $inWh    = function($m) use ($s, $e, $durMin) { return $m >= $s && $m + $durMin <= $e; };
    $inBreak = function($m) use ($bS, $bE, $durMin) { return $bS !== null && $bE !== null && $m < $bE && $m + $durMin > $bS; };
    $isFree  = function($m) use ($doctorId, $date, $durMin, $excludeId) { return !calendarHasConflict($doctorId, $date, $m, $durMin, $excludeId); };

    // 1) الموضع المطلوب (الإفلات): إن كان شاغراً ضمن ساعات العمل وخارج فترة الراحة → ثبّته كما هو
    if ($prefMin > 0) {
        $cand = max((int)$prefMin, $s);
        if ($cand + $durMin > $e) { $cand = $e - $durMin; }
        if ($cand >= $s && $inWh($cand) && !$inBreak($cand) && $isFree($cand)) {
            return $cand;
        }
        // 2) لا يوجد شاغر عند موضع الإفلات → التسلسل بعد الموعد السابق (وقت الموعد السابق + مدة الإجراء)
        //    نثبّت الصندوق عند نهاية الموعد السابق دون تغيير أي موعد آخر
        $desiredSec = (int)$prefMin * 60;
        $prevEnd = null;
        if ($patientId) {
            $stmt = $pdo->prepare("SELECT MAX(TIME_TO_SEC(appointment_time) + (duration * 60)) AS endsec
                FROM appointments WHERE doctor_id = ? AND appointment_date = ? AND patient_id = ?
                AND status NOT IN ('CANCELLED') AND id <> ? AND TIME_TO_SEC(appointment_time) <= ?");
            $stmt->execute([$doctorId, $date, $patientId, $excludeId, $desiredSec]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && $row['endsec'] !== null) { $prevEnd = (int)ceil($row['endsec'] / 60); }
        }
        if ($prevEnd === null) {
            $stmt = $pdo->prepare("SELECT MAX(TIME_TO_SEC(appointment_time) + (duration * 60)) AS endsec
                FROM appointments WHERE doctor_id = ? AND appointment_date = ?
                AND status NOT IN ('CANCELLED') AND id <> ? AND TIME_TO_SEC(appointment_time) <= ?");
            $stmt->execute([$doctorId, $date, $excludeId, $desiredSec]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row && $row['endsec'] !== null) { $prevEnd = (int)ceil($row['endsec'] / 60); }
        }
        if ($prevEnd === null) { $prevEnd = $s; }
        $cand = (int)(ceil($prevEnd / $step) * $step);
        if ($cand >= $s && $inWh($cand) && !$inBreak($cand) && $isFree($cand)) {
            return $cand;
        }
        return null;
    }

    // 3) بدون موضع محدد (نقر للإضافة) → أول شاغر من بداية الدوام
    for ($m = $s; $m + $durMin <= $e; $m += $step) {
        if (!$inBreak($m) && $isFree($m)) { return $m; }
    }
    return null;
}

function handleCalendarDropAdd($data) {
    global $pdo, $_SESSION;
    $isAjax = !empty($_SERVER['HTTP_X_CSRF_TOKEN']);
    $respond = function($ok, $msg, $extra = []) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array_merge(['success' => $ok, 'message' => $msg], $extra));
        exit;
    };
    if (!hasPermission('appointments', 'allow_add')) {
        if ($isAjax) $respond(false, 'ليس لديك صلاحية لإضافة مواعيد');
        showMessage('error', 'ليس لديك صلاحية لإضافة مواعيد');
        header('Location: appointments.php?action=calendar'); exit;
    }
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        if ($isAjax) $respond(false, 'رمز الحماية غير صالح');
        showMessage('error', 'رمز الحماية غير صالح');
        header('Location: appointments.php?action=calendar'); exit;
    }
    $patientId = (int)($data['patient_id'] ?? 0);
    $serviceId = (int)($data['service_id'] ?? 0);
    $departmentId = (int)($data['department_id'] ?? 0);
    $doctorId = (int)($data['doctor_id'] ?? 0);
    $date = $data['date'] ?? '';
    $prefMin = (int)($data['pref_min'] ?? 0);
    if (!$patientId || !$serviceId || !$departmentId || !$doctorId || !$date) {
        if ($isAjax) $respond(false, 'بيانات غير مكتملة');
        showMessage('error', 'بيانات غير مكتملة'); header('Location: appointments.php?action=calendar'); exit;
    }
    $svcStmt = $pdo->prepare("SELECT procedure_duration, recovery_interval, department_id FROM services WHERE id = ?");
    $svcStmt->execute([$serviceId]);
    $service = $svcStmt->fetch(PDO::FETCH_ASSOC);
    if (!$service || (int)$service['department_id'] !== $departmentId) {
        if ($isAjax) $respond(false, 'الخدمة لا تنتمي إلى القسم المحدد');
        showMessage('error', 'الخدمة لا تنتمي إلى القسم المحدد');
        header('Location: appointments.php?action=calendar'); exit;
    }
    $waitingId = (int)($data['waiting_id'] ?? 0);
    if ($waitingId) {
        $wStmt = $pdo->prepare("SELECT patient_id, department_id, doctor_id, status FROM appointment_waiting_list WHERE id = ?");
        $wStmt->execute([$waitingId]);
        $wRow = $wStmt->fetch(PDO::FETCH_ASSOC);
        if (!$wRow || $wRow['status'] !== 'WAITING') {
            if ($isAjax) $respond(false, 'سجل قائمة الانتظار غير صالح');
            showMessage('error', 'سجل قائمة الانتظار غير صالح');
            header('Location: appointments.php?action=calendar&doctor_id=' . $doctorId); exit;
        }
        if ((int)$wRow['patient_id'] !== (int)$patientId) {
            if ($isAjax) $respond(false, 'المريض لا يطابق طلب قائمة الانتظار');
            showMessage('error', 'المريض لا يطابق طلب قائمة الانتظار');
            header('Location: appointments.php?action=calendar&doctor_id=' . $doctorId); exit;
        }
        if (!empty($wRow['doctor_id']) && (int)$wRow['doctor_id'] !== (int)$doctorId) {
            if ($isAjax) $respond(false, 'لا يمكن حجز مريض مسجّل لطبيب آخر');
            showMessage('error', 'لا يمكن حجز مريض مسجّل لطبيب آخر');
            header('Location: appointments.php?action=calendar&doctor_id=' . $doctorId); exit;
        }
        if (!empty($wRow['department_id']) && (int)$wRow['department_id'] !== (int)$departmentId) {
            if ($isAjax) $respond(false, 'العيادة المختارة لا تطابق طلب المريض في القائمة');
            showMessage('error', 'العيادة المختارة لا تطابق طلب المريض في القائمة');
            header('Location: appointments.php?action=calendar&doctor_id=' . $doctorId); exit;
        }
    }
    $duration = (int)$service['procedure_duration'] + (int)$service['recovery_interval'];
    if ($duration <= 0) { $duration = 30; }
    $free = calendarFindFreeSlot($doctorId, $date, $prefMin, $duration, 0, $patientId);
    if ($free === null) {
        if ($isAjax) $respond(false, 'لا تتوفر فترة متاحة في هذا اليوم ضمن ساعات العمل');
        showMessage('error', 'لا تتوفر فترة متاحة في هذا اليوم');
        header('Location: appointments.php?action=calendar'); exit;
    }
    if (calendarHasConflict($doctorId, $date, $free, $duration, 0)) {
        if ($isAjax) $respond(false, 'يتعارض مع موعد قائم في هذا الوقت');
        showMessage('error', 'يتعارض مع موعد قائم في هذا الوقت');
        header('Location: appointments.php?action=calendar&doctor_id=' . $doctorId); exit;
    }
    ensurePatientFileNumber($pdo, (int)$patientId);
    $time = sprintf('%02d:%02d:00', intdiv($free, 60), $free % 60);
    $appointmentNumber = generateAppointmentNumber($pdo);
    $appointmentDatetime = $date . ' ' . $time;
    $stmt = $pdo->prepare("
        INSERT INTO appointments (appointment_number, patient_id, doctor_id, department_id, service_id, appointment_date, appointment_time, appointment_datetime, duration, status, appointment_type, booking_source, created_by, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'SCHEDULED', 'NEW', 'APP', ?, NOW())
    ");
    $stmt->execute([$appointmentNumber, $patientId, $doctorId, $departmentId, $serviceId, $date, $time, $appointmentDatetime, $duration, $_SESSION['user_id']]);
    $newId = $pdo->lastInsertId();
    logAudit($pdo, 'INSERT', 'appointments', $newId, null, $data);
    $waitingId = (int)($data['waiting_id'] ?? 0);
    if ($waitingId) {
        $pdo->prepare("UPDATE appointment_waiting_list SET status = 'BOOKED', updated_at = NOW() WHERE id = ?")->execute([$waitingId]);
    }
    try {
        notifyAppointmentConfirmed($pdo, $newId);
    } catch (Exception $e) {
        error_log("WhatsApp notification failed: " . $e->getMessage());
    }
    if ($isAjax) {
        $respond(true, 'تم الحجز بنجاح', ['id' => $newId, 'date' => $date, 'time' => substr($time, 0, 5), 'duration' => $duration, 'status' => 'SCHEDULED', 'patient_id' => $patientId, 'waiting_id' => $waitingId]);
    }
    showMessage('success', 'تم إضافة الموعد');
    header('Location: appointments.php?action=calendar&doctor_id=' . $doctorId);
    exit;
}

function handleCalendarMove($data) {
    global $pdo, $_SESSION;
    $isAjax = !empty($_SERVER['HTTP_X_CSRF_TOKEN']);
    $respond = function($ok, $msg, $extra = []) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array_merge(['success' => $ok, 'message' => $msg], $extra));
        exit;
    };
    if (!hasPermission('appointments', 'allow_edit')) {
        if ($isAjax) $respond(false, 'ليس لديك صلاحية لتعديل المواعيد');
        showMessage('error', 'ليس لديك صلاحية'); header('Location: appointments.php?action=calendar'); exit;
    }
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        if ($isAjax) $respond(false, 'رمز الحماية غير صالح');
        showMessage('error', 'رمز الحماية غير صالح'); header('Location: appointments.php?action=calendar'); exit;
    }
    $id = (int)($data['appointment_id'] ?? 0);
    $date = $data['date'] ?? '';
    $prefMin = (int)($data['pref_min'] ?? 0);
    if (!$id || !$date) {
        if ($isAjax) $respond(false, 'بيانات غير مكتملة');
        showMessage('error', 'بيانات غير مكتملة'); header('Location: appointments.php?action=calendar'); exit;
    }
    $stmt = $pdo->prepare("SELECT * FROM appointments WHERE id = ?");
    $stmt->execute([$id]);
    $ap = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$ap) {
        if ($isAjax) $respond(false, 'الموعد غير موجود');
        showMessage('error', 'الموعد غير موجود'); header('Location: appointments.php?action=calendar'); exit;
    }
    if (!canEditResource('appointment', $id)) {
        if ($isAjax) $respond(false, 'لا تملك صلاحية تعديل هذا الموعد');
        showMessage('error', 'لا تملك صلاحية تعديل هذا الموعد'); header('Location: appointments.php?action=calendar'); exit;
    }
    $doctorId = (int)$ap['doctor_id'];
    $duration = (int)$ap['duration'];
    $free = calendarFindFreeSlot($doctorId, $date, $prefMin, $duration, $id, (int)($ap['patient_id'] ?? 0));
    if ($free === null) {
        if ($isAjax) $respond(false, 'لا تتوفر فترة متاحة في هذا اليوم');
        showMessage('error', 'لا تتوفر فترة متاحة'); header('Location: appointments.php?action=calendar'); exit;
    }
    if (calendarHasConflict($doctorId, $date, $free, $duration, $id)) {
        if ($isAjax) $respond(false, 'يتعارض مع موعد قائم في هذا الوقت');
        showMessage('error', 'يتعارض مع موعد قائم في هذا الوقت'); header('Location: appointments.php?action=calendar&doctor_id=' . $doctorId); exit;
    }
    $time = sprintf('%02d:%02d:00', intdiv($free, 60), $free % 60);
    $pdo->prepare("UPDATE appointments SET appointment_date = ?, appointment_time = ?, appointment_datetime = ?, updated_at = NOW(), updated_by = ? WHERE id = ?")
        ->execute([$date, $time, $date . ' ' . $time, $_SESSION['user_id'], $id]);
    logAudit($pdo, 'UPDATE', 'appointments', $id, $ap, ['appointment_date' => $date, 'appointment_time' => $time]);
    if ($isAjax) {
        $respond(true, 'تم نقل الموعد', ['id' => $id, 'date' => $date, 'time' => substr($time, 0, 5), 'duration' => $duration]);
    }
    showMessage('success', 'تم نقل الموعد');
    header('Location: appointments.php?action=calendar&doctor_id=' . $doctorId);
    exit;
}

function ensureWaitingListTable() {
    global $pdo;
    try {
        $exists = $pdo->query("SHOW TABLES LIKE 'appointment_waiting_list'")->rowCount() > 0;
        if ($exists) return true;
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `appointment_waiting_list` (
                `id` int NOT NULL AUTO_INCREMENT,
                `patient_id` int NOT NULL,
                `department_id` int NOT NULL,
                `doctor_id` int DEFAULT NULL COMMENT 'الطبيب المطلوب الحجز عنده',
                `service_id` int DEFAULT NULL COMMENT 'الإجراء المطلوب',
                `status` enum('WAITING','BOOKED','CANCELLED') NOT NULL DEFAULT 'WAITING',
                `notes` text,
                `requested_by` int DEFAULT NULL,
                `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_patient` (`patient_id`),
                KEY `idx_status` (`status`),
                KEY `idx_doctor` (`doctor_id`),
                KEY `idx_department` (`department_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
        ");
        return true;
    } catch (Exception $e) {
        error_log("Error creating waiting list table: " . $e->getMessage());
        return false;
    }
}

function getWaitingList($status = 'WAITING', $doctorId = 0) {
    global $pdo, $permissionsManager;
    try {
        $userCanViewAll = canViewAllData($_SESSION['user_id'], $permissionsManager);
        
        $where = "WHERE w.status = ?";
        $params = [$status];
        
        // غير المخولين يرون مرضاهم فقط دائماً؛ أما المخولون فيرون قائمة الطبيب المحدد،
        // وعند عدم تحديد طبيب (0) تُعرض كل القائمة.
        if (!$userCanViewAll && isset($_SESSION['employee_id'])) {
            $where .= " AND w.doctor_id = ?";
            $params[] = $_SESSION['employee_id'];
        } elseif ((int)$doctorId > 0) {
            $where .= " AND w.doctor_id = ?";
            $params[] = (int)$doctorId;
        }
        
        $sql = "SELECT w.*,
                       p.first_name as patient_first_name, p.father_name as patient_father_name, p.last_name as patient_last_name, p.patient_number,
                       d.department_name,
                       e.first_name as doctor_first_name, e.father_name as doctor_father_name, e.last_name as doctor_last_name,
                       s.service_name_ar
                FROM appointment_waiting_list w
                JOIN patients p ON w.patient_id = p.id
                LEFT JOIN departments d ON w.department_id = d.id
                LEFT JOIN employees e ON w.doctor_id = e.id
                LEFT JOIN services s ON w.service_id = s.id
                $where
                ORDER BY w.created_at ASC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        error_log("Error getting waiting list: " . $e->getMessage());
        return [];
    }
}

function handleAddToWaitingList($data) {
    global $pdo;
    $isAjax = !empty($_SERVER['HTTP_X_CSRF_TOKEN']);
    $respond = function($ok, $msg) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => $ok, 'message' => $msg]);
        exit;
    };
    if (!hasPermission('appointments', 'allow_add')) {
        if ($isAjax) $respond(false, 'ليس لديك صلاحية لإضافة مرضى لقائمة الانتظار');
        showMessage('error', 'ليس لديك صلاحية لإضافة مرضى لقائمة الانتظار');
        header('Location: appointments.php?action=waiting');
        exit;
    }
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        if ($isAjax) $respond(false, 'رمز الحماية غير صالح');
        showMessage('error', 'رمز الحماية غير صالح');
        header('Location: appointments.php?action=waiting');
        exit;
    }
    $patientId    = (int)($data['patient_id'] ?? 0);
    $departmentId = (int)($data['department_id'] ?? 0);
    $doctorId     = (int)($data['doctor_id'] ?? 0);
    $serviceId    = (int)($data['service_id'] ?? 0);
    if (!$patientId || !$departmentId || !$doctorId || !$serviceId) {
        if ($isAjax) $respond(false, 'يرجى اختيار العيادة والطبيب والإجراء والمريض');
        showMessage('error', 'يرجى اختيار العيادة والطبيب والإجراء والمريض');
        header('Location: appointments.php?action=waiting');
        exit;
    }
    $chk = $pdo->prepare("SELECT id FROM appointment_waiting_list WHERE patient_id = ? AND department_id = ? AND service_id = ? AND status = 'WAITING'");
    $chk->execute([$patientId, $departmentId, $serviceId]);
    if ($chk->fetch()) {
        if ($isAjax) $respond(false, 'المريض موجود مسبقاً في قائمة الانتظار');
        showMessage('info', 'المريض موجود مسبقاً في قائمة الانتظار');
        header('Location: appointments.php?action=waiting');
        exit;
    }
    $stmt = $pdo->prepare("
        INSERT INTO appointment_waiting_list (patient_id, department_id, doctor_id, service_id, status, requested_by, created_at)
        VALUES (?, ?, ?, ?, 'WAITING', ?, NOW())
    ");
    $stmt->execute([$patientId, $departmentId, $doctorId, $serviceId, $_SESSION['user_id']]);
    logAudit($pdo, 'INSERT', 'appointment_waiting_list', $pdo->lastInsertId(), null, $data);
    if ($isAjax) $respond(true, 'تمت إضافة المريض إلى قائمة الانتظار');
    showMessage('success', 'تمت إضافة المريض إلى قائمة الانتظار');
    header('Location: appointments.php?action=waiting');
    exit;
}

function handleRemoveFromWaitingList($data) {
    global $pdo;
    $isAjax = !empty($_SERVER['HTTP_X_CSRF_TOKEN']);
    $respond = function($ok, $msg) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => $ok, 'message' => $msg]);
        exit;
    };
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        if ($isAjax) $respond(false, 'رمز الحماية غير صالح');
        showMessage('error', 'رمز الحماية غير صالح');
        header('Location: appointments.php?action=waiting');
        exit;
    }
    $id = (int)($data['delete_waiting'] ?? 0);
    if ($id > 0) {
        $stmt = $pdo->prepare("UPDATE appointment_waiting_list SET status = 'CANCELLED', updated_at = NOW() WHERE id = ?");
        $stmt->execute([$id]);
        logAudit($pdo, 'CANCEL', 'appointment_waiting_list', $id, null, ['status' => 'CANCELLED']);
        if ($isAjax) $respond(true, 'تم حذف المريض من قائمة الانتظار');
        showMessage('success', 'تم حذف المريض من قائمة الانتظار');
    }
    if ($isAjax) $respond(false, 'لم يتم تحديد سجل للحذف');
    header('Location: appointments.php?action=waiting');
    exit;
}

function renderWaitingCards($waiting) {
    $csrf = generateCSRFToken();
    $csrfInput = '<input type="hidden" name="csrf_token" value="' . $csrf . '">';
    $html = '';
    $html .= '
    <div class="card shadow-sm mb-4">
        <div class="card-header"><h6 class="mb-0"><i class="fas fa-list me-2"></i>قائمة الانتظار المؤقتة (' . count($waiting) . ')</h6></div>
        <div class="card-body">';
    if (empty($waiting)) {
        $html .= '<div class="text-center text-muted py-3">لا يوجد مرضى في قائمة الانتظار حالياً</div>';
    } else {
        $html .= '<div>';
        foreach ($waiting as $w) {
            $pname = htmlspecialchars(trim($w['patient_first_name'] . ' ' . ($w['patient_father_name'] ?? '') . ' ' . $w['patient_last_name']));
            $dname = $w['doctor_first_name'] ? htmlspecialchars($w['doctor_first_name'] . ' ' . $w['doctor_father_name'] . ' ' . $w['doctor_last_name']) : 'غير محدّد';
            $sname = $w['service_name_ar'] ? htmlspecialchars($w['service_name_ar']) : 'يحدده الاستقبال';
            $meta = htmlspecialchars($w['department_name']) . ' • ' . $dname . ' • ' . $sname . '<span class="wc-ib">إضبارة: ' . htmlspecialchars((string)($w['patient_number'] ?? '—')) . '</span>';
            $complaint = trim($w['notes'] ?? '');
            $confirmMsg = addslashes('حذف ' . $pname . ' من قائمة الانتظار؟');
            $html .= '
                <span class="wait-chip">
                    <span>
                        <span class="wc-name">' . $pname . '</span>
                        <span class="wc-meta d-block">' . $meta . '</span>
                        ' . ($complaint !== '' ? '<span class="wc-meta d-block"><i class="fas fa-stethoscope"></i> ' . htmlspecialchars($complaint) . '</span>' : '') . '
                    </span>
                    <form method="post" action="appointments.php?action=remove_waiting" style="display:inline;">
                        ' . $csrfInput . '
                        <input type="hidden" name="delete_waiting" value="' . (int)$w['id'] . '">
                        <button type="submit" class="wc-x" title="حذف من القائمة" onclick="return confirm(\'' . $confirmMsg . '\');"><i class="fas fa-times"></i></button>
                    </form>
                </span>';
        }
        $html .= '</div>';
    }
    $html .= '
        </div>
    </div>';

    $html .= '
    <div class="card shadow-sm">
        <div class="card-header"><h6 class="mb-0"><i class="fas fa-table me-2"></i>تفاصيل قائمة الانتظار</h6></div>
        <div class="card-body table-responsive">';
    if (empty($waiting)) {
        $html .= '<div class="text-center text-muted py-3">لا توجد سجلات</div>';
    } else {
        $html .= '
            <table class="table table-hover align-middle">
                <thead>
                    <tr>
                        <th>#</th><th>المريض</th><th>العيادة</th><th>الطبيب المطلوب</th><th>الإجراء</th><th>الشكاية</th><th>أُضيف في</th><th>إجراءات</th>
                    </tr>
                </thead>
                <tbody>';
        $i = 1;
        foreach ($waiting as $w) {
            $pname = htmlspecialchars(trim($w['patient_first_name'] . ' ' . ($w['patient_father_name'] ?? '') . ' ' . $w['patient_last_name']) . ' — إضبارة: ' . $w['patient_number']);
            $dname = $w['doctor_first_name'] ? htmlspecialchars($w['doctor_first_name'] . ' ' . $w['doctor_father_name'] . ' ' . $w['doctor_last_name']) : 'غير محدّد';
            $html .= '
                    <tr>
                        <td>' . $i++ . '</td>
                        <td>' . $pname . '</td>
                        <td>' . htmlspecialchars($w['department_name']) . '</td>
                        <td>' . $dname . '</td>
                        <td>' . ($w['service_name_ar'] ? htmlspecialchars($w['service_name_ar']) : '<span class="text-muted">يحدده الاستقبال</span>') . '</td>
                        <td class="text-muted" style="max-width:220px;">' . (!empty($w['notes']) ? htmlspecialchars($w['notes']) : '<span class="text-muted">—</span>') . '</td>
                        <td>' . formatDateTime($w['created_at']) . '</td>
                        <td>
                            <a href="appointments.php?action=add&waiting_id=' . (int)$w['id'] . '" class="btn btn-sm btn-outline-primary" title="حجز موعد"><i class="fas fa-calendar-plus"></i></a>
                            <form method="post" action="appointments.php?action=remove_waiting" style="display:inline;">
                                ' . $csrfInput . '
                                <input type="hidden" name="delete_waiting" value="' . (int)$w['id'] . '">
                                <button type="submit" class="btn btn-sm btn-outline-danger" title="حذف" onclick="return confirm(\'حذف من القائمة؟\');"><i class="fas fa-times"></i></button>
                            </form>
                        </td>
                    </tr>';
        }
        $html .= '
                </tbody>
            </table>';
    }
    $html .= '
        </div>
    </div>';
    return $html;
}

function showWaitingListView() {
    global $pdo;
    ensureWaitingListTable();

    $selDept    = (int)($_GET['department_id'] ?? 0);
    $selDoctor  = (int)($_GET['doctor_id'] ?? 0);
    $selService = (int)($_GET['service_id'] ?? 0);

    $departments = $pdo->query("SELECT id, department_name FROM departments WHERE is_active = 1 ORDER BY department_name")->fetchAll();
    $doctors     = getDoctorsList($pdo, true);
    $services    = $pdo->query("SELECT id, service_name_ar, department_id FROM services WHERE is_active = 1 ORDER BY service_name_ar")->fetchAll();
    $waiting     = getWaitingList('WAITING');
    ?>
    <style>
        .wait-chip { display:inline-flex; align-items:center; gap:8px; background:var(--primary-light, #ede9fe); border:1px solid var(--primary, #8b5cf6); color:var(--text-color,#222); border-radius:30px; padding:6px 12px 6px 8px; margin:5px; vertical-align:middle; }
        .wait-chip .wc-name { font-weight:700; }
        .wait-chip .wc-meta { font-size:.72rem; opacity:.75; }
        .wait-chip .wc-ib { display:block; margin-top:2px; color:var(--primary,#8b5cf6); font-weight:600; }
        .wait-chip .wc-x { border:none; background:var(--danger,#ef4444); color:#fff; width:22px; height:22px; border-radius:50%; display:inline-flex; align-items:center; justify-content:center; cursor:pointer; }
        .wait-chip .wc-x:hover { filter:brightness(1.1); }
        .patient-autocomplete-container .ui-autocomplete,
        .waiting-patient-autocomplete .ui-autocomplete { z-index:2000; background:var(--card-bg); border:1px solid var(--primary,#8b5cf6); border-radius:8px; max-height:260px; overflow-y:auto; }
        .ui-autocomplete .ui-menu-item-wrapper { padding:8px 12px; cursor:pointer; color:var(--text-color); }
        .ui-autocomplete .ui-menu-item-wrapper.ui-state-active { background:rgba(var(--primary-rgb),.12); }
    </style>

    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="fas fa-hourglass-half me-2"></i>قائمة الانتظار لحجز المواعيد</h2>
                <p class="mb-0 small">طلبات الحجز من البوابة تصل هنا تلقائياً — ابحث عن المرضى وأضفهم يدوياً مع تحديد العيادة والطبيب والإجراء</p>
            </div>
            <a href="appointments.php" class="btn btn-light"><i class="fas fa-arrow-right me-1"></i>العودة</a>
        </div>
    </div>

    <div class="card shadow-sm mb-4">
        <div class="card-header bg-info text-white"><h6 class="mb-0"><i class="fas fa-user-plus me-2"></i>إضافة مريض إلى قائمة الانتظار</h6></div>
        <div class="card-body">
            <form method="post" action="appointments.php?action=add_waiting" id="waitingAddForm" class="row g-3">
                <?php csrfField(); ?>
                <input type="hidden" name="patient_id" id="w_patient_id" required>
                <div class="col-md-3">
                    <label class="form-label">العيادة *</label>
                    <select name="department_id" id="w_department_id" class="form-select" required>
                        <option value="">اختر العيادة</option>
                        <?php foreach ($departments as $d): ?>
                        <option value="<?php echo $d['id']; ?>" <?php echo $d['id'] == $selDept ? 'selected' : ''; ?>><?php echo htmlspecialchars($d['department_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label">الطبيب المطلوب *</label>
                    <select name="doctor_id" id="w_doctor_id" class="form-select" required>
                        <option value="">اختر الطبيب</option>
                        <?php foreach ($doctors as $doc): ?>
                        <option value="<?php echo $doc['id']; ?>" data-department="<?php echo htmlspecialchars($doc['department_ids'] ?? $doc['department_id']); ?>" <?php echo $doc['id'] == $selDoctor ? 'selected' : ''; ?>><?php echo htmlspecialchars($doc['first_name'] . ' ' . $doc['father_name'] . ' ' . $doc['last_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label">الإجراء *</label>
                    <select name="service_id" id="w_service_id" class="form-select" required>
                        <option value="">اختر الإجراء</option>
                        <?php foreach ($services as $svc): ?>
                        <option value="<?php echo $svc['id']; ?>" data-department="<?php echo $svc['department_id']; ?>" <?php echo $svc['id'] == $selService ? 'selected' : ''; ?>><?php echo htmlspecialchars($svc['service_name_ar']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label">المريض *</label>
                    <div class="waiting-patient-autocomplete position-relative">
                        <input type="text" id="w_patient_name" class="form-control" placeholder="ابحث بالاسم أو رقم المريض..." autocomplete="off" aria-label="بحث عن مريض">
                    </div>
                    <div class="form-text text-muted">ابدأ بكتابة اسم المريض (حرفين على الأقل) — يمكن إضافة أكثر من مريض</div>
                </div>
                <div class="col-12">
                    <button type="submit" class="btn btn-primary"><i class="fas fa-plus me-1"></i>إضافة إلى قائمة الانتظار</button>
                </div>
            </form>
        </div>
    </div>

    <div id="waitingCards">
        <?php echo renderWaitingCards($waiting); ?>
    </div>

    <script>
    $(function(){
        var $input = $('#w_patient_name');
        if (!$input.length) return;
        $input.autocomplete({
            appendTo: '.waiting-patient-autocomplete',
            minLength: 2,
            source: function(request, response){
                fetch(BASE_URL + '/pages/appointments/appointments.php?action=search_patients&term=' + encodeURIComponent(request.term), {
                    headers: { 'X-CSRF-Token': window.csrfToken || '' }
                })
                .then(function(r){ return r.json(); })
                .then(function(data){ response(Array.isArray(data) ? data : []); })
                .catch(function(){ response([]); });
            },
            open: function(){
                // عرض القائمة = عرض الحقل (بحد أدنى 240px وأقصى 420px) ولا تتجاوز الشاشة
                var $w = $(this).autocomplete('widget');
                var w = Math.min(Math.max($(this).outerWidth(), 240), $(window).width() - 24, 420);
                $w.css({ 'width': w + 'px', 'left': 'auto', 'right': 0,
                         'max-width': 'calc(100vw - 24px)', 'white-space': 'normal' });
            },
            select: function(event, ui){
                if (ui.item && ui.item.id) {
                    $('#w_patient_id').val(ui.item.id);
                    $('#waitingAddForm').trigger('submit');
                }
                return false;
            }
        });

        function filterWaitingDept() {
            var dept = $('#w_department_id').val();
            $('#w_doctor_id option, #w_service_id option').each(function(){
                var $o = $(this);
                if ($o.val() === '') return;
                var odList = String($o.data('department') || '').split(',');
                if (!dept || odList.indexOf(String(dept)) !== -1) $o.show(); else $o.hide();
            });
            var dv = $('#w_doctor_id').val();
            if (dv) { var $d = $('#w_doctor_id option[value="' + dv + '"]'); if ($d.length && $d.is(':hidden')) $('#w_doctor_id').val(''); }
            var sv = $('#w_service_id').val();
            if (sv) { var $s = $('#w_service_id option[value="' + sv + '"]'); if ($s.length && $s.is(':hidden')) $('#w_service_id').val(''); }
            // تحديد الطبيب تلقائياً إذا كان هناك مطابق واحد فقط ولم يُختر طبيب
            if (dept && !$('#w_doctor_id').val()) {
                var matches = $('#w_doctor_id option').filter(function(){
                    var v = $(this).val();
                    if (!v) return false;
                    return String($(this).data('department') || '').split(',').indexOf(String(dept)) !== -1;
                });
                if (matches.length === 1) $('#w_doctor_id').val(matches.first().val());
            }
        }
        $('#w_department_id').on('change', filterWaitingDept);

        // عند اختيار الطبيب أولاً: تعبئة قسمه الرئيسي تلقائياً إن لم تُختر العيادة
        $('#w_doctor_id').on('change', function(){
            if ($('#w_department_id').val()) return;
            var mainDept = String($(this).find(':selected').data('department') || '').split(',')[0];
            if (mainDept) { $('#w_department_id').val(mainDept).trigger('change'); }
        });

        filterWaitingDept();

        $('#waitingAddForm').on('submit', function(e){
            e.preventDefault();
            var patientId = $('#w_patient_id').val();
            if (!patientId) { alert('يرجى اختيار مريض من نتائج البحث'); return; }
            if (!$('#w_department_id').val() || !$('#w_doctor_id').val() || !$('#w_service_id').val()) { alert('يرجى اختيار العيادة والطبيب والإجراء'); return; }
            var fd = new FormData(this);
            fetch('appointments.php?action=add_waiting', {
                method: 'POST',
                body: fd
            })
            .then(function(r){ return r.json(); })
            .then(function(res){
                if (res && res.success) {
                    $('#w_patient_id').val('');
                    $('#w_patient_name').val('');
                    $('#w_department_id').val('');
                    $('#w_doctor_id').val('');
                    $('#w_service_id').val('');
                    if (typeof filterWaitingDept === 'function') { filterWaitingDept(); }
                    return fetch('appointments.php?action=get_waiting_cards', { headers: { 'X-CSRF-Token': window.csrfToken || '' } });
                } else {
                    alert((res && res.message) ? res.message : 'حدث خطأ أثناء الإضافة');
                    throw new Error('add_waiting_failed');
                }
            })
            .then(function(r){ return r.text(); })
            .then(function(html){ $('#waitingCards').html(html); if (window.showToast) window.showToast('تمت الإضافة إلى قائمة الانتظار', 'success'); })
            .catch(function(e){});
        });

        $(document).on('submit', 'form[action*="remove_waiting"]', function(e){
            e.preventDefault();
            var fd = new FormData(this);
            fetch('appointments.php?action=remove_waiting', {
                method: 'POST',
                body: fd
            })
            .then(function(r){ return r.json(); })
            .then(function(res){
                if (res && res.success) {
                    return fetch('appointments.php?action=get_waiting_cards', { headers: { 'X-CSRF-Token': window.csrfToken || '' } });
                } else {
                    alert((res && res.message) ? res.message : 'حدث خطأ أثناء الحذف');
                    throw new Error('remove_failed');
                }
            })
            .then(function(r){ return r.text(); })
            .then(function(html){ $('#waitingCards').html(html); if (window.showToast) window.showToast('تم الحذف من قائمة الانتظار', 'success'); })
            .catch(function(e){});
        });
    });
    </script>
    <?php
}

function showAppointmentsList() {
    global $pdo, $permissionsManager, $userPermissions, $_SESSION;
    
    $filters = [
        'search' => $_GET['search'] ?? '',
        'status' => $_GET['status'] ?? '',
        'date' => $_GET['date'] ?? '',
        'doctor_id' => $_GET['doctor_id'] ?? '',
        'department_id' => $_GET['department_id'] ?? '',
        'time_range' => $_GET['time_range'] ?? 'today'
    ];
    
    $appointments = getFilteredAppointments($filters);
    if (!empty($filters['date'])) {
        $filters['time_range'] = 'all';
    }
    $doctors = getDoctorsList($pdo, true);
    
    $departmentsStmt = $pdo->prepare("SELECT id, department_name FROM departments WHERE is_active = 1 ORDER BY department_name");
    $departmentsStmt->execute();
    $departments = $departmentsStmt->fetchAll();
    ?>
    
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="fas fa-calendar-alt me-2"></i>إدارة المواعيد</h2>
                <p class="mb-0 small">عرض وإدارة مواعيد المرضى</p>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <?php if (hasPermission('appointments', 'allow_add')): ?>
                <a href="appointments.php?action=add" class="btn btn-light">
                    <i class="bi bi-plus-lg me-2"></i>إضافة موعد جديد
                </a>
                <?php endif; ?>
                <?php if (canViewAllData($_SESSION['user_id'], $GLOBALS['permissionsManager'])): ?>
                <a href="appointments.php?action=working_hours" class="btn btn-light">
                    <i class="fas fa-clock me-2"></i>ساعات العمل
                </a>
                <?php endif; ?>
                <a href="appointments.php?action=calendar" class="btn btn-light">
                    <i class="fas fa-calendar-week me-2"></i>التقويم
                </a>
                <a href="appointments.php?action=waiting" class="btn btn-light">
                    <i class="fas fa-hourglass-half me-2"></i>قائمة الانتظار
                </a>
            </div>
        </div>
    </div>

    <div class="filter-card no-print">
        <form method="GET" action="appointments.php" class="filter-form">
            <input type="hidden" name="action" value="list">
            <div class="row g-3">
                <div class="col-md-3">
                    <input type="text" name="search" class="form-select width-100" placeholder="بحث شامل (مريض، طبيب، رقم موعد)..." value="<?php echo htmlspecialchars($filters['search']); ?>">
                </div>
                <div class="col-md-2">
                    <select name="status" class="form-select">
                        <option value="">جميع الحالات</option>
                        <option value="SCHEDULED" <?php echo $filters['status'] === 'SCHEDULED' ? 'selected' : ''; ?>>مجدول</option>
                        <option value="CONFIRMED" <?php echo $filters['status'] === 'CONFIRMED' ? 'selected' : ''; ?>>مؤكد</option>
                        <option value="IN_PROGRESS" <?php echo $filters['status'] === 'IN_PROGRESS' ? 'selected' : ''; ?>>قيد التنفيذ</option>
                        <option value="COMPLETED" <?php echo $filters['status'] === 'COMPLETED' ? 'selected' : ''; ?>>مكتمل</option>
                        <option value="CANCELLED" <?php echo $filters['status'] === 'CANCELLED' ? 'selected' : ''; ?>>ملغى</option>
                        <option value="NO_SHOW" <?php echo $filters['status'] === 'NO_SHOW' ? 'selected' : ''; ?>>لم يحضر</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <select name="time_range" class="form-select">
                        <option value="today" <?php echo $filters['time_range'] === 'today' ? 'selected' : ''; ?>>اليوم</option>
                        <option value="tomorrow" <?php echo $filters['time_range'] === 'tomorrow' ? 'selected' : ''; ?>>غداً</option>
                        <option value="this_week" <?php echo $filters['time_range'] === 'this_week' ? 'selected' : ''; ?>>هذا الأسبوع</option>
                        <option value="next_week" <?php echo $filters['time_range'] === 'next_week' ? 'selected' : ''; ?>>الأسبوع القادم</option>
                        <option value="this_month" <?php echo $filters['time_range'] === 'this_month' ? 'selected' : ''; ?>>هذا الشهر</option>
                        <option value="all" <?php echo $filters['time_range'] === 'all' ? 'selected' : ''; ?>>كل المواعيد</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <input type="date" name="date" class="form-select width-100" value="<?php echo htmlspecialchars($filters['date']); ?>" title="فلتر بيوم محدد">
                </div>
                <?php if (canViewAllData($_SESSION['user_id'], $GLOBALS['permissionsManager'])): ?>
                <div class="col-md-2">
                    <select name="doctor_id" class="form-select">
                        <option value="">جميع الأطباء</option>
                        <?php $deptNamesMapList = getDepartmentsNameMap($pdo, false); ?>
                        <?php foreach ($doctors as $doctor): ?>
                            <option value="<?php echo $doctor['id']; ?>" <?php echo $filters['doctor_id'] == $doctor['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($doctor['first_name'] . ' ' . $doctor['father_name'] . ' ' . $doctor['last_name'] . formatDoctorDeptSuffix($doctor['department_ids'] ?? '', $deptNamesMapList)); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-primary w-100">
                        <i class="fas fa-search me-2"></i>بحث
                    </button>
                </div>
                <div class="col-md-1">
                    <a href="appointments.php" class="btn btn-light w-100">
                        <i class="fas fa-refresh me-2"></i>إعادة
                    </a>
                </div>
            </div>
        </form>
    </div>

    <div class="filter-info-hint" style="margin: 12px 0; padding: 10px 14px; background: var(--primary-light); border: 1px solid var(--card-border); border-right: 3px solid var(--primary); border-radius: var(--radius-sm); font-size: 0.88rem; color: var(--text-color);">
        <i class="fas fa-info-circle me-2" style="color: var(--primary);"></i>
        تُعرض تلقائياً المواعيد <strong>المجدولة والمؤكدة وقيد التنفيذ</strong> فقط، مرتبة من الأقدم للأحدث. لعرض المواعيد المكتملة أو الملغاة، استخدم فلتر «الحالة».
    </div>

    <div class="card-grid">
        <?php if (empty($appointments)): ?>
            <div class="empty-state fade-in-up">
                <i class="bi bi-calendar-x"></i>
                <h4>لا توجد مواعيد</h4>
                <p class="text-muted">قم بإضافة أول موعد للنظام</p>
                <?php if (hasPermission('appointments', 'allow_add')): ?>
                <a href="appointments.php?action=add" class="btn btn-primary-custom"><i class="bi bi-plus-lg me-2"></i>إضافة موعد جديد</a>
                <?php endif; ?>
            </div>
        <?php else: ?>
                <?php $cardIdx = 0; foreach ($appointments as $appointment): $cardIdx++; 
                    $shareBadge = [
                        'SCHEDULED' => 'secondary',
                        'CONFIRMED' => 'info',
                        'IN_PROGRESS' => 'warning',
                        'COMPLETED' => 'success',
                        'CANCELLED' => 'danger',
                        'NO_SHOW' => 'secondary'
                    ];
                    $statusText = [
                        'SCHEDULED' => 'مجدول',
                        'CONFIRMED' => 'مؤكد',
                        'IN_PROGRESS' => 'قيد التنفيذ',
                        'COMPLETED' => 'مكتمل',
                        'CANCELLED' => 'ملغى',
                        'NO_SHOW' => 'لم يحضر'
                    ];
                ?>
                <div class="card-item fade-in-up" style="animation-delay: <?php echo $cardIdx * 0.04; ?>s">
                    <div class="card-item-header">
                        <div class="d-flex align-items-center gap-3">
                            <div class="card-icon-box"><i class="fas fa-calendar-alt"></i></div>
                            <div>
                                <div class="card-title"><?php echo htmlspecialchars($appointment['appointment_number']); ?></div>
                                <div class="card-subtitle"><i class="bi bi-tag me-1"></i><?php echo formatDate($appointment['appointment_date']); ?> | <?php echo formatTime($appointment['appointment_time']); ?></div>
                            </div>
                        </div>
                        <span class="card-badge <?php echo $shareBadge[$appointment['status']] ?? 'secondary'; ?>">
                            <?php echo $statusText[$appointment['status']] ?? $appointment['status']; ?>
                        </span>
                    </div>
                    <div class="card-item-body">
                        <div class="card-desc">
                            <div class="d-flex align-items-center gap-2" style="padding:.3rem 0;font-size:.88rem;">
                                <i class="fas fa-user-injured" style="width:18px;color:var(--text-muted);text-align:center;"></i>
                                <strong><?php echo htmlspecialchars($appointment['patient_first_name'] . ' ' . $appointment['patient_last_name']); ?></strong>
                                <span style="font-family:monospace;font-size:.75rem;color:var(--text-muted);"><?php echo htmlspecialchars($appointment['patient_number']); ?></span>
                            </div>
                            <div class="d-flex align-items-center gap-2" style="padding:.3rem 0;font-size:.88rem;">
                                <i class="fas fa-user-md" style="width:18px;color:var(--text-muted);text-align:center;"></i>
                                <span><?php echo htmlspecialchars($appointment['doctor_first_name'] . ' ' . $appointment['doctor_father_name'] . ' ' . $appointment['doctor_last_name']); ?></span>
                            </div>
                            <?php if (!empty($appointment['department_name'])): ?>
                            <div class="d-flex align-items-center gap-2" style="padding:.3rem 0;font-size:.88rem;">
                                <i class="fas fa-building" style="width:18px;color:var(--text-muted);text-align:center;"></i>
                                <span><?php echo htmlspecialchars($appointment['department_name']); ?></span>
                            </div>
                            <?php endif; ?>
                            <?php if (!empty($appointment['service_name_ar'])): ?>
                            <div class="d-flex align-items-center gap-2" style="padding:.3rem 0;font-size:.88rem;">
                                <i class="fas fa-stethoscope" style="width:18px;color:var(--text-muted);text-align:center;"></i>
                                <span><?php echo htmlspecialchars($appointment['service_name_ar'] ?? '---'); ?></span>
                            </div>
                            <?php endif; ?>
                        </div>
                        <div class="card-stats">
                            <span class="card-stat"><i class="fas fa-clock text-primary"></i><?php echo $appointment['duration']; ?> دقيقة</span>
                            <span class="card-stat"><i class="fas fa-tag text-info"></i><?php echo $appointment['appointment_type'] ?? 'NEW'; ?></span>
                        </div>
                    </div>
                    <div class="card-item-footer">
                        <a href="appointments.php?action=view&id=<?php echo $appointment['id']; ?>" class="card-action view info" title="عرض التفاصيل"><i class="fas fa-eye"></i><span>عرض</span></a>
                        <?php if (hasPermission('appointments', 'allow_edit') && (resourceBypassesAll('appointment') || canEditResource('appointment', (int)$appointment['id']))): ?>
                        <a href="appointments.php?action=edit&id=<?php echo $appointment['id']; ?>" class="card-action edit warning" title="تعديل"><i class="fas fa-edit"></i><span>تعديل</span></a>
                        <?php endif; ?>
                        <?php if ($appointment['status'] == 'SCHEDULED' && hasPermission('appointments', 'allow_edit') && (resourceBypassesAll('appointment') || canEditResource('appointment', (int)$appointment['id']))): ?>
                        <button onclick="confirmCancel(<?php echo $appointment['id']; ?>)" class="card-action cancel danger" title="إلغاء"><i class="fas fa-times"></i><span>إلغاء</span></button>
                        <?php endif; ?>
                        <?php if (($appointment['status'] == 'SCHEDULED' || $appointment['status'] == 'CONFIRMED') && hasPermission('appointments', 'allow_edit') && (resourceBypassesAll('appointment') || canEditResource('appointment', (int)$appointment['id']))): ?>
                        <button onclick="confirmComplete(<?php echo $appointment['id']; ?>)" class="card-action complete success" title="إكمال"><i class="fas fa-check"></i><span>إكمال</span></button>
                        <?php endif; ?>
                        <?php if ($is_super_admin || hasPermission('appointments', 'allow_delete')): ?>
                        <button type="button" onclick="deleteEntity('appointment', <?php echo $appointment['id']; ?>, '<?php echo addslashes($appointment['appointment_number']); ?>', '<?php echo $appointment['status']; ?>')" class="card-action force-delete" title="حذف"><i class="fas fa-trash"></i><span>حذف</span></button>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
        <?php endif; ?>
    </div>
    
    <script>
    function confirmCancel(appointmentId) {
        var reason = prompt('هل أنت متأكد من إلغاء هذا الموعد؟\nاختياري: أدخل سبب الإلغاء:');
        if (reason === null) return;
        var url = 'appointments.php?action=update_status&id=' + appointmentId + '&status=CANCELLED&reason=' + encodeURIComponent(reason || '');
        window.location.href = url;
    }
    function confirmComplete(appointmentId) {
        if (confirm('هل أنت متأكد من إكمال هذا الموعد؟ سيتم إنشاء زيارة مرتبطة تلقائياً.')) {
            window.location.href = 'appointments.php?action=update_status&id=' + appointmentId + '&status=COMPLETED';
        }
    }
    </script>
    <?php
}

include '../../includes/footer.php';
ob_end_flush();
?>