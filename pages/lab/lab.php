<?php
// pages/lab/lab.php
require_once '../../config/config.php';

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    echo "<script>window.location.href = '../../auth/login.php';</script>";
    exit;
}

// التحقق من الصلاحيات
if (!hasPermission('lab', 'allow_view')) {
    echo "<script>window.location.href = '../../unauthorized.php';</script>";
    exit;
}

// دالة إنشاء رقم طلب المختبر
function generateLabRequestNumber($pdo) {
    $year = date('Y');
    $stmt = $pdo->prepare("SELECT request_number FROM lab_requests WHERE request_number LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute(["LAB-{$year}-%"]);
    $lastRequest = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($lastRequest) {
        $lastNumber = intval(substr($lastRequest['request_number'], -4));
        $newNumber = str_pad($lastNumber + 1, 4, '0', STR_PAD_LEFT);
    } else {
        $newNumber = '0001';
    }
    
    return "LAB-{$year}-{$newNumber}";
}

// دالة جلب إحصائيات المختبر
function getLabStats($pdo) {
    $stats = [];
    
    try {
        $requestsStmt = $pdo->query("
            SELECT 
                COUNT(*) as total_requests,
                SUM(CASE WHEN status = 'REQUESTED' THEN 1 ELSE 0 END) as pending,
                SUM(CASE WHEN status = 'SENT_TO_LAB' THEN 1 ELSE 0 END) as sent,
                SUM(CASE WHEN status = 'IN_PROGRESS' THEN 1 ELSE 0 END) as in_progress,
                SUM(CASE WHEN status = 'READY' THEN 1 ELSE 0 END) as ready,
                SUM(CASE WHEN status = 'DELIVERED' THEN 1 ELSE 0 END) as delivered,
                SUM(CASE WHEN status = 'APPROVED' THEN 1 ELSE 0 END) as approved,
                SUM(CASE WHEN status = 'REJECTED' THEN 1 ELSE 0 END) as rejected,
                SUM(CASE WHEN status = 'CANCELLED' THEN 1 ELSE 0 END) as cancelled
            FROM lab_requests
            WHERE DATE(request_date) >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
        ");
        $stats['requests'] = $requestsStmt->fetch(PDO::FETCH_ASSOC);
        
        $labsStmt = $pdo->query("
            SELECT 
                COUNT(*) as total_labs,
                SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active_labs,
                SUM(CASE WHEN lab_type = 'DENTAL' THEN 1 ELSE 0 END) as dental_labs,
                SUM(CASE WHEN lab_type = 'MEDICAL' THEN 1 ELSE 0 END) as medical_labs,
                SUM(CASE WHEN lab_type = 'PROSTHETIC' THEN 1 ELSE 0 END) as prosthetic_labs
            FROM laboratories
        ");
        $stats['labs'] = $labsStmt->fetch(PDO::FETCH_ASSOC);
        
        $financeStmt = $pdo->query("
            SELECT 
                SUM(cost_estimate) as total_estimated,
                SUM(final_cost) as total_cost,
                SUM(selling_price) as total_selling,
                SUM(CASE WHEN is_billed_to_patient = 1 THEN selling_price ELSE 0 END) as billed_to_patient,
                SUM(CASE WHEN is_paid_to_lab = 1 THEN final_cost ELSE 0 END) as paid_to_lab
            FROM lab_requests
            WHERE DATE(request_date) >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
        ");
        $stats['finance'] = $financeStmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$stats['requests']) $stats['requests'] = ['total_requests' => 0, 'pending' => 0, 'sent' => 0, 'in_progress' => 0, 'ready' => 0, 'delivered' => 0, 'approved' => 0, 'rejected' => 0, 'cancelled' => 0];
        if (!$stats['labs']) $stats['labs'] = ['total_labs' => 0, 'active_labs' => 0, 'dental_labs' => 0, 'medical_labs' => 0, 'prosthetic_labs' => 0];
        if (!$stats['finance']) $stats['finance'] = ['total_estimated' => 0, 'total_cost' => 0, 'total_selling' => 0, 'billed_to_patient' => 0, 'paid_to_lab' => 0];
        
    } catch (PDOException $e) {
        error_log("Error getting lab stats: " . $e->getMessage());
        $stats['requests'] = ['total_requests' => 0, 'pending' => 0, 'sent' => 0, 'in_progress' => 0, 'ready' => 0, 'delivered' => 0, 'approved' => 0, 'rejected' => 0, 'cancelled' => 0];
        $stats['labs'] = ['total_labs' => 0, 'active_labs' => 0, 'dental_labs' => 0, 'medical_labs' => 0, 'prosthetic_labs' => 0];
        $stats['finance'] = ['total_estimated' => 0, 'total_cost' => 0, 'total_selling' => 0, 'billed_to_patient' => 0, 'paid_to_lab' => 0];
    }
    
    return $stats;
}

// دالة جلب قائمة المختبرات
function getLaboratoriesList($pdo) {
    try {
        $stmt = $pdo->query("SELECT id, lab_code, lab_name_ar, lab_name, lab_type, contact_person, phone, is_active FROM laboratories WHERE is_active = 1 ORDER BY lab_name_ar");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }
}


// دالة جلب أنواع الخدمات
function getServiceTypesList($pdo) {
    try {
        $stmt = $pdo->query("SELECT id, type_code, type_name_ar, type_name, lab_type, work_type, estimated_duration, standard_cost, standard_price, is_active FROM lab_service_types WHERE is_active = 1 ORDER BY type_name_ar");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }
}

// معالجة الإجراءات
$action = $_GET['action'] ?? 'list';
$labRequestId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$labId = isset($_GET['lab_id']) ? (int)$_GET['lab_id'] : 0;
$serviceId = isset($_GET['service_id']) ? (int)$_GET['service_id'] : 0;

// معالجة POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = cleanInput($_POST);
    
    try {
        switch ($action) {
            case 'add_request':
                handleAddLabRequest($pdo, $data);
                break;
            case 'edit_request':
                handleEditLabRequest($pdo, $data, $labRequestId);
                break;
            case 'update_status':
                handleUpdateLabRequestStatus($pdo, $labRequestId, $data['status'], $data['notes'] ?? null);
                break;
            case 'add_lab':
                handleAddLaboratory($pdo, $data);
                break;
            case 'edit_lab':
                handleEditLaboratory($pdo, $data, $labId);
                break;
            case 'delete_lab':
                handleDeleteLaboratory($pdo, $labId);
                break;
            case 'toggle_lab_status':
                handleToggleLabStatus($pdo, $labId);
                break;
            case 'add_service':
                handleAddServiceType($pdo, $data);
                break;
            case 'edit_service':
                handleEditServiceType($pdo, $data, $serviceId);
                break;
            case 'delete_service':
                handleDeleteServiceType($pdo, $serviceId);
                break;
            case 'toggle_service_status':
                handleToggleServiceStatus($pdo, $serviceId);
                break;
        }
    } catch (Exception $e) {
        showMessage('error', 'حدث خطأ: ');
        header("Location: lab.php");
        exit;
    }
}

// =====================================================
// دوال المعالجة
// =====================================================

function handleAddLabRequest($pdo, $data) {
    try {
        $pdo->beginTransaction();
        
        if (empty($data['patient_id'])) {
            showMessage('error', 'يرجى اختيار المريض');
            header('Location: lab.php?action=add_request&tab=requests');
            exit;
        }
        
        if (empty($data['doctor_id'])) {
            showMessage('error', 'يرجى اختيار الطبيب');
            header('Location: lab.php?action=add_request&tab=requests');
            exit;
        }
        
        if (empty($data['lab_id'])) {
            showMessage('error', 'يرجى اختيار المختبر');
            header('Location: lab.php?action=add_request&tab=requests');
            exit;
        }
        
        $requestNumber = generateLabRequestNumber($pdo);
        
        $stmt = $pdo->prepare("
            INSERT INTO lab_requests (
                request_number, request_type, patient_id, visit_id, doctor_id, lab_id,
                service_type_id, request_date, required_date, work_description, work_description_ar,
                instructions, status, priority, cost_estimate, currency, created_by
            ) VALUES (
                :request_number, :request_type, :patient_id, :visit_id, :doctor_id, :lab_id,
                :service_type_id, :request_date, :required_date, :work_description, :work_description_ar,
                :instructions, :status, :priority, :cost_estimate, :currency, :created_by
            )
        ");
        
        $result = $stmt->execute([
            ':request_number' => $requestNumber,
            ':request_type' => $data['request_type'] ?? 'LAB_TEST',
            ':patient_id' => $data['patient_id'],
            ':visit_id' => !empty($data['visit_id']) ? $data['visit_id'] : null,
            ':doctor_id' => $data['doctor_id'],
            ':lab_id' => $data['lab_id'],
            ':service_type_id' => !empty($data['service_type_id']) ? $data['service_type_id'] : null,
            ':request_date' => $data['request_date'] ?? date('Y-m-d'),
            ':required_date' => !empty($data['required_date']) ? $data['required_date'] : null,
            ':work_description' => $data['work_description'] ?? null,
            ':work_description_ar' => $data['work_description_ar'] ?? null,
            ':instructions' => $data['instructions'] ?? null,
            ':status' => 'REQUESTED',
            ':priority' => $data['priority'] ?? 'NORMAL',
            ':cost_estimate' => $data['cost_estimate'] ?? 0,
            ':currency' => $data['currency'] ?? 'USD',
            ':created_by' => $_SESSION['user_id']
        ]);
        
        if ($result) {
            $pdo->commit();
            showMessage('success', 'تم إضافة طلب المختبر بنجاح');
            header('Location: lab.php?tab=requests');
            exit;
        }
    } catch (PDOException $e) {
        $pdo->rollBack();
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        header('Location: lab.php?action=add_request&tab=requests');
        exit;
    }
}

function handleEditLabRequest($pdo, $data, $labRequestId) {
    try {
        $pdo->beginTransaction();
        
        $checkStmt = $pdo->prepare("SELECT id FROM lab_requests WHERE id = ?");
        $checkStmt->execute([$labRequestId]);
        if (!$checkStmt->fetch()) {
            showMessage('error', 'طلب المختبر غير موجود');
            header('Location: lab.php?tab=requests');
            exit;
        }

        if (!canEditResource('lab_request', (int)$labRequestId)) {
            $pdo->rollBack();
            showMessage('error', 'لا تملك صلاحية تعديل هذا الطلب');
            header('Location: lab.php?tab=requests');
            exit;
        }
        
        $stmt = $pdo->prepare("
            UPDATE lab_requests SET
                lab_id = :lab_id,
                service_type_id = :service_type_id,
                required_date = :required_date,
                work_description = :work_description,
                work_description_ar = :work_description_ar,
                instructions = :instructions,
                priority = :priority,
                cost_estimate = :cost_estimate,
                currency = :currency,
                updated_at = NOW()
            WHERE id = :id
        ");
        
        $result = $stmt->execute([
            ':lab_id' => $data['lab_id'],
            ':service_type_id' => !empty($data['service_type_id']) ? $data['service_type_id'] : null,
            ':required_date' => !empty($data['required_date']) ? $data['required_date'] : null,
            ':work_description' => $data['work_description'] ?? null,
            ':work_description_ar' => $data['work_description_ar'] ?? null,
            ':instructions' => $data['instructions'] ?? null,
            ':priority' => $data['priority'] ?? 'NORMAL',
            ':cost_estimate' => $data['cost_estimate'] ?? 0,
            ':currency' => $data['currency'] ?? 'USD',
            ':id' => $labRequestId
        ]);
        
        if ($result) {
            $pdo->commit();
            showMessage('success', 'تم تحديث طلب المختبر بنجاح');
            header('Location: lab.php?action=view_request&id=' . $labRequestId . '&tab=requests');
            exit;
        }
    } catch (PDOException $e) {
        $pdo->rollBack();
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        header('Location: lab.php?action=edit_request&id=' . $labRequestId . '&tab=requests');
        exit;
    }
}

function handleUpdateLabRequestStatus($pdo, $labRequestId, $status, $notes = null) {
    try {
        $pdo->beginTransaction();
        
        $checkStmt = $pdo->prepare("SELECT id, status FROM lab_requests WHERE id = ?");
        $checkStmt->execute([$labRequestId]);
        $request = $checkStmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$request) {
            showMessage('error', 'طلب المختبر غير موجود');
            header('Location: lab.php?tab=requests');
            exit;
        }

        if (!canEditResource('lab_request', (int)$labRequestId)) {
            $pdo->rollBack();
            showMessage('error', 'لا تملك صلاحية تعديل هذا الطلب');
            header('Location: lab.php?tab=requests');
            exit;
        }
        
        $stmt = $pdo->prepare("UPDATE lab_requests SET status = :status, updated_at = NOW() WHERE id = :id");
        $result = $stmt->execute([':status' => $status, ':id' => $labRequestId]);
        
        if ($result) {
            $historyStmt = $pdo->prepare("
                INSERT INTO lab_request_status_history (lab_request_id, status, notes, changed_by, changed_at)
                VALUES (:lab_request_id, :status, :notes, :changed_by, NOW())
            ");
            $historyStmt->execute([
                ':lab_request_id' => $labRequestId,
                ':status' => $status,
                ':notes' => $notes,
                ':changed_by' => $_SESSION['user_id']
            ]);
            
            // تحديث التواريخ حسب الحالة
            $dateUpdates = [
                'SENT_TO_LAB' => 'sent_date',
                'IN_PROGRESS' => 'lab_received_date',
                'READY' => 'lab_completed_date',
                'DELIVERED' => 'actual_delivery_date'
            ];
            
            if (isset($dateUpdates[$status])) {
                $pdo->prepare("UPDATE lab_requests SET {$dateUpdates[$status]} = NOW() WHERE id = ?")->execute([$labRequestId]);
            }
            
            $pdo->commit();
            showMessage('success', 'تم تحديث حالة الطلب بنجاح');
        }
        
        header('Location: lab.php?action=view_request&id=' . $labRequestId . '&tab=requests');
        exit;
        
    } catch (PDOException $e) {
        $pdo->rollBack();
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        header('Location: lab.php?tab=requests');
        exit;
    }
}

function handleAddLaboratory($pdo, $data) {
    try {
        $pdo->beginTransaction();
        
        $labCode = 'LAB-' . date('Y') . '-' . str_pad(rand(1, 9999), 4, '0', STR_PAD_LEFT);
        
        $stmt = $pdo->prepare("
            INSERT INTO laboratories (
                lab_code, lab_name, lab_name_ar, lab_type, contact_person,
                phone, mobile, email, address, city, country, specialization,
                turnaround_time, account_number, tax_number, payment_terms,
                currency, credit_limit, is_active, created_by
            ) VALUES (
                :lab_code, :lab_name, :lab_name_ar, :lab_type, :contact_person,
                :phone, :mobile, :email, :address, :city, :country, :specialization,
                :turnaround_time, :account_number, :tax_number, :payment_terms,
                :currency, :credit_limit, :is_active, :created_by
            )
        ");
        
        $result = $stmt->execute([
            ':lab_code' => $labCode,
            ':lab_name' => $data['lab_name'],
            ':lab_name_ar' => $data['lab_name_ar'],
            ':lab_type' => $data['lab_type'] ?? 'MEDICAL',
            ':contact_person' => $data['contact_person'] ?? null,
            ':phone' => $data['phone'] ?? null,
            ':mobile' => $data['mobile'] ?? null,
            ':email' => $data['email'] ?? null,
            ':address' => $data['address'] ?? null,
            ':city' => $data['city'] ?? null,
            ':country' => $data['country'] ?? 'سوريا',
            ':specialization' => $data['specialization'] ?? null,
            ':turnaround_time' => $data['turnaround_time'] ?? null,
            ':account_number' => $data['account_number'] ?? null,
            ':tax_number' => $data['tax_number'] ?? null,
            ':payment_terms' => $data['payment_terms'] ?? null,
            ':currency' => $data['currency'] ?? 'USD',
            ':credit_limit' => $data['credit_limit'] ?? 0,
            ':is_active' => isset($data['is_active']) ? 1 : 1,
            ':created_by' => $_SESSION['user_id']
        ]);
        
        if ($result) {
            $pdo->commit();
            showMessage('success', 'تم إضافة المختبر بنجاح');
            header('Location: lab.php?tab=labs');
            exit;
        }
    } catch (PDOException $e) {
        $pdo->rollBack();
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        header('Location: lab.php?action=add_lab&tab=labs');
        exit;
    }
}

function handleEditLaboratory($pdo, $data, $labId) {
    try {
        $pdo->beginTransaction();
        
        $checkStmt = $pdo->prepare("SELECT id FROM laboratories WHERE id = ?");
        $checkStmt->execute([$labId]);
        if (!$checkStmt->fetch()) {
            showMessage('error', 'المختبر غير موجود');
            header('Location: lab.php?tab=labs');
            exit;
        }
        
        $stmt = $pdo->prepare("
            UPDATE laboratories SET
                lab_name = :lab_name,
                lab_name_ar = :lab_name_ar,
                lab_type = :lab_type,
                contact_person = :contact_person,
                phone = :phone,
                mobile = :mobile,
                email = :email,
                address = :address,
                city = :city,
                country = :country,
                specialization = :specialization,
                turnaround_time = :turnaround_time,
                account_number = :account_number,
                tax_number = :tax_number,
                payment_terms = :payment_terms,
                currency = :currency,
                credit_limit = :credit_limit,
                is_active = :is_active,
                updated_at = NOW()
            WHERE id = :id
        ");
        
        $result = $stmt->execute([
            ':lab_name' => $data['lab_name'],
            ':lab_name_ar' => $data['lab_name_ar'],
            ':lab_type' => $data['lab_type'] ?? 'MEDICAL',
            ':contact_person' => $data['contact_person'] ?? null,
            ':phone' => $data['phone'] ?? null,
            ':mobile' => $data['mobile'] ?? null,
            ':email' => $data['email'] ?? null,
            ':address' => $data['address'] ?? null,
            ':city' => $data['city'] ?? null,
            ':country' => $data['country'] ?? 'سوريا',
            ':specialization' => $data['specialization'] ?? null,
            ':turnaround_time' => $data['turnaround_time'] ?? null,
            ':account_number' => $data['account_number'] ?? null,
            ':tax_number' => $data['tax_number'] ?? null,
            ':payment_terms' => $data['payment_terms'] ?? null,
            ':currency' => $data['currency'] ?? 'USD',
            ':credit_limit' => $data['credit_limit'] ?? 0,
            ':is_active' => isset($data['is_active']) ? 1 : 0,
            ':id' => $labId
        ]);
        
        if ($result) {
            $pdo->commit();
            showMessage('success', 'تم تحديث المختبر بنجاح');
            header('Location: lab.php?tab=labs');
            exit;
        }
    } catch (PDOException $e) {
        $pdo->rollBack();
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        header('Location: lab.php?action=edit_lab&id=' . $labId . '&tab=labs');
        exit;
    }
}

function handleDeleteLaboratory($pdo, $labId) {
    try {
        $checkStmt = $pdo->prepare("SELECT id, lab_name_ar FROM laboratories WHERE id = ?");
        $checkStmt->execute([$labId]);
        $lab = $checkStmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$lab) {
            showMessage('error', 'المختبر غير موجود');
            header('Location: lab.php?tab=labs');
            exit;
        }
        
        $usageStmt = $pdo->prepare("SELECT COUNT(*) FROM lab_requests WHERE lab_id = ?");
        $usageStmt->execute([$labId]);
        $usageCount = $usageStmt->fetchColumn();
        
        if ($usageCount > 0) {
            showMessage('error', 'لا يمكن حذف المختبر لأنه مرتبط بـ ' . $usageCount . ' طلب');
            header('Location: lab.php?tab=labs');
            exit;
        }
        
        $stmt = $pdo->prepare("DELETE FROM laboratories WHERE id = ?");
        $result = $stmt->execute([$labId]);
        
        if ($result) {
            showMessage('success', 'تم حذف المختبر بنجاح');
        } else {
            showMessage('error', 'حدث خطأ أثناء حذف المختبر');
        }
        
        header('Location: lab.php?tab=labs');
        exit;
        
    } catch (PDOException $e) {
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        header('Location: lab.php?tab=labs');
        exit;
    }
}

function handleToggleLabStatus($pdo, $labId) {
    try {
        $stmt = $pdo->prepare("UPDATE laboratories SET is_active = NOT is_active, updated_at = NOW() WHERE id = ?");
        $result = $stmt->execute([$labId]);
        
        if ($result) {
            showMessage('success', 'تم تغيير حالة المختبر بنجاح');
        } else {
            showMessage('error', 'حدث خطأ أثناء تغيير الحالة');
        }
        
        header('Location: lab.php?tab=labs');
        exit;
        
    } catch (PDOException $e) {
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        header('Location: lab.php?tab=labs');
        exit;
    }
}

function handleAddServiceType($pdo, $data) {
    try {
        $typeCode = 'SVC-' . date('Y') . '-' . str_pad(rand(1, 9999), 4, '0', STR_PAD_LEFT);
        
        $stmt = $pdo->prepare("
            INSERT INTO lab_service_types (
                type_code, type_name, type_name_ar, lab_type, work_type,
                description, description_ar, estimated_duration, standard_cost,
                standard_price, currency, is_active, created_by
            ) VALUES (
                :type_code, :type_name, :type_name_ar, :lab_type, :work_type,
                :description, :description_ar, :estimated_duration, :standard_cost,
                :standard_price, :currency, :is_active, :created_by
            )
        ");
        
        $result = $stmt->execute([
            ':type_code' => $typeCode,
            ':type_name' => $data['type_name'],
            ':type_name_ar' => $data['type_name_ar'],
            ':lab_type' => $data['lab_type'] ?? 'MEDICAL',
            ':work_type' => $data['work_type'] ?? null,
            ':description' => $data['description'] ?? null,
            ':description_ar' => $data['description_ar'] ?? null,
            ':estimated_duration' => $data['estimated_duration'] ?? 7,
            ':standard_cost' => $data['standard_cost'] ?? 0,
            ':standard_price' => $data['standard_price'] ?? 0,
            ':currency' => $data['currency'] ?? 'USD',
            ':is_active' => isset($data['is_active']) ? 1 : 1,
            ':created_by' => $_SESSION['user_id']
        ]);
        
        if ($result) {
            showMessage('success', 'تم إضافة نوع الخدمة بنجاح');
        }
        
        header('Location: lab.php?tab=services');
        exit;
        
    } catch (PDOException $e) {
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        header('Location: lab.php?action=add_service&tab=services');
        exit;
    }
}

function handleEditServiceType($pdo, $data, $serviceId) {
    try {
        $checkStmt = $pdo->prepare("SELECT id FROM lab_service_types WHERE id = ?");
        $checkStmt->execute([$serviceId]);
        if (!$checkStmt->fetch()) {
            showMessage('error', 'نوع الخدمة غير موجود');
            header('Location: lab.php?tab=services');
            exit;
        }
        
        $stmt = $pdo->prepare("
            UPDATE lab_service_types SET
                type_name = :type_name,
                type_name_ar = :type_name_ar,
                lab_type = :lab_type,
                work_type = :work_type,
                description = :description,
                description_ar = :description_ar,
                estimated_duration = :estimated_duration,
                standard_cost = :standard_cost,
                standard_price = :standard_price,
                currency = :currency,
                is_active = :is_active,
                updated_at = NOW()
            WHERE id = :id
        ");
        
        $result = $stmt->execute([
            ':type_name' => $data['type_name'],
            ':type_name_ar' => $data['type_name_ar'],
            ':lab_type' => $data['lab_type'] ?? 'MEDICAL',
            ':work_type' => $data['work_type'] ?? null,
            ':description' => $data['description'] ?? null,
            ':description_ar' => $data['description_ar'] ?? null,
            ':estimated_duration' => $data['estimated_duration'] ?? 7,
            ':standard_cost' => $data['standard_cost'] ?? 0,
            ':standard_price' => $data['standard_price'] ?? 0,
            ':currency' => $data['currency'] ?? 'USD',
            ':is_active' => isset($data['is_active']) ? 1 : 0,
            ':id' => $serviceId
        ]);
        
        if ($result) {
            showMessage('success', 'تم تحديث نوع الخدمة بنجاح');
        }
        
        header('Location: lab.php?tab=services');
        exit;
        
    } catch (PDOException $e) {
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        header('Location: lab.php?action=edit_service&service_id=' . $serviceId . '&tab=services');
        exit;
    }
}

function handleDeleteServiceType($pdo, $serviceId) {
    try {
        $checkStmt = $pdo->prepare("SELECT id, type_name_ar FROM lab_service_types WHERE id = ?");
        $checkStmt->execute([$serviceId]);
        $service = $checkStmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$service) {
            showMessage('error', 'نوع الخدمة غير موجود');
            header('Location: lab.php?tab=services');
            exit;
        }
        
        $usageStmt = $pdo->prepare("SELECT COUNT(*) FROM lab_requests WHERE service_type_id = ?");
        $usageStmt->execute([$serviceId]);
        $usageCount = $usageStmt->fetchColumn();
        
        if ($usageCount > 0) {
            showMessage('error', 'لا يمكن حذف نوع الخدمة لأنه مرتبط بـ ' . $usageCount . ' طلب');
            header('Location: lab.php?tab=services');
            exit;
        }
        
        $stmt = $pdo->prepare("DELETE FROM lab_service_types WHERE id = ?");
        $result = $stmt->execute([$serviceId]);
        
        if ($result) {
            showMessage('success', 'تم حذف نوع الخدمة بنجاح');
        } else {
            showMessage('error', 'حدث خطأ أثناء حذف نوع الخدمة');
        }
        
        header('Location: lab.php?tab=services');
        exit;
        
    } catch (PDOException $e) {
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        header('Location: lab.php?tab=services');
        exit;
    }
}

function handleToggleServiceStatus($pdo, $serviceId) {
    try {
        $stmt = $pdo->prepare("UPDATE lab_service_types SET is_active = NOT is_active, updated_at = NOW() WHERE id = ?");
        $result = $stmt->execute([$serviceId]);
        
        if ($result) {
            showMessage('success', 'تم تغيير حالة نوع الخدمة بنجاح');
        } else {
            showMessage('error', 'حدث خطأ أثناء تغيير الحالة');
        }
        
        header('Location: lab.php?tab=services');
        exit;
        
    } catch (PDOException $e) {
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        header('Location: lab.php?tab=services');
        exit;
    }
}

// تضمين الهيدر
include '../../includes/header.php';
?>

<div class="container-fluid" dir="rtl">
    <div class="row">
        <div class="dashboard-content mt-4">
            <div class="container-fluid">
                <?php
                // عرض الرسائل
                if (isset($_SESSION['message'])) {
                    $message = $_SESSION['message'];
                    $alertClass = $message['type'] === 'success' ? 'alert-success' : 'alert-danger';
                    echo "<div class='alert {$alertClass} alert-dismissible fade show' role='alert'>
                            <i class='fas fa-info-circle ms-2'></i>
                            {$message['text']}
                            <button type='button' class='btn-close' data-bs-dismiss='alert'></button>
                          </div>";
                    unset($_SESSION['message']);
                }
                
                // عرض المحتوى حسب الإجراء
                $activeTab = $_GET['tab'] ?? 'requests';
                ?>
                
                
                <!-- تبويبات الصفحة -->
                <ul class="nav nav-tabs mb-4">
                    <li class="nav-item">
                        <a class="nav-link <?php echo $activeTab == 'requests' ? 'active' : ''; ?>" href="lab.php?tab=requests">
                            <i class="fas fa-flask ms-2"></i>طلبات المختبر
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?php echo $activeTab == 'labs' ? 'active' : ''; ?>" href="lab.php?tab=labs">
                            <i class="fas fa-building ms-2"></i>المختبرات
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?php echo $activeTab == 'services' ? 'active' : ''; ?>" href="lab.php?tab=services">
                            <i class="fas fa-cogs ms-2"></i>أنواع الخدمات
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?php echo $activeTab == 'invoices' ? 'active' : ''; ?>" href="lab.php?tab=invoices">
                            <i class="fas fa-file-invoice ms-2"></i>فواتير المختبر
                        </a>
                    </li>
                </ul>
                
                <?php
                // عرض المحتوى حسب التبويب والإجراء
                if ($action == 'add_request' && $activeTab == 'requests') {
                    showAddLabRequestForm($pdo);
                } elseif ($action == 'edit_request' && $activeTab == 'requests') {
                    showEditLabRequestForm($pdo, $labRequestId);
                } elseif ($action == 'view_request' && $activeTab == 'requests') {
                    showLabRequestDetails($pdo, $labRequestId);
                } elseif ($action == 'add_lab' && $activeTab == 'labs') {
                    showAddLaboratoryForm($pdo);
                } elseif ($action == 'edit_lab' && $activeTab == 'labs') {
                    showEditLaboratoryForm($pdo, $labId);
                } elseif ($action == 'view_lab' && $activeTab == 'labs') {
                    showLaboratoryDetails($pdo, $labId);
                } elseif ($action == 'add_service' && $activeTab == 'services') {
                    showAddServiceTypeForm($pdo);
                } elseif ($action == 'edit_service' && $activeTab == 'services') {
                    showEditServiceTypeForm($pdo, $serviceId);
                } elseif ($activeTab == 'requests') {
                    showLabRequestsList($pdo);
                } elseif ($activeTab == 'labs') {
                    showLaboratoriesList($pdo);
                } elseif ($activeTab == 'services') {
                    showServiceTypesList($pdo);
                } elseif ($activeTab == 'invoices') {
                    showLabInvoicesList($pdo);
                }
                ?>
            </div>
        </div>
    </div>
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

function updateRequestStatus(requestId, status) {
    if (confirm('هل أنت متأكد من تغيير حالة هذا الطلب؟')) {
        document.getElementById('status_form_' + requestId).submit();
    }
}
</script>

<?php

// =====================================================
// دوال العرض الرئيسية
// =====================================================

function showLabRequestsList($pdo) {
    $search = $_GET['search'] ?? '';
    $status = $_GET['status'] ?? '';
    $labId = isset($_GET['lab_id']) ? (int)$_GET['lab_id'] : 0;
    $dateFrom = $_GET['date_from'] ?? '';
    $dateTo = $_GET['date_to'] ?? '';
    
    $sql = "
        SELECT lr.*, 
               p.first_name, p.last_name, p.patient_number,
               CONCAT(d.first_name, ' ', d.last_name) as doctor_name,
               lab.lab_name_ar,
               (SELECT COUNT(*) FROM lab_request_items WHERE lab_request_id = lr.id) as items_count
        FROM lab_requests lr
        LEFT JOIN patients p ON lr.patient_id = p.id
        LEFT JOIN employees d ON lr.doctor_id = d.id
        LEFT JOIN laboratories lab ON lr.lab_id = lab.id
        WHERE 1=1
    ";
    
    $params = [];
    
    if (!empty($search)) {
        $sql .= " AND (lr.request_number LIKE :search OR p.first_name LIKE :search OR p.last_name LIKE :search OR p.patient_number LIKE :search)";
        $params[':search'] = "%$search%";
    }
    
    if (!empty($status)) {
        $sql .= " AND lr.status = :status";
        $params[':status'] = $status;
    }
    
    if ($labId > 0) {
        $sql .= " AND lr.lab_id = :lab_id";
        $params[':lab_id'] = $labId;
    }
    
    if (!empty($dateFrom)) {
        $sql .= " AND DATE(lr.request_date) >= :date_from";
        $params[':date_from'] = $dateFrom;
    }
    
    if (!empty($dateTo)) {
        $sql .= " AND DATE(lr.request_date) <= :date_to";
        $params[':date_to'] = $dateTo;
    }
    
    $sql .= " ORDER BY lr.request_date DESC, lr.id DESC";
    
    $stmt = $pdo->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->execute();
    $requests = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $labs = getLaboratoriesList($pdo);
    $stats = getLabStats($pdo);
    ?>
    
    <!-- الإحصائيات السريعة -->
    <div class="row mb-4">
        <div class="col-xl-2 col-md-4 mb-3">
            <div class="card stat-card border-start border-primary border-4">
                <div class="card-body">
                    <div class="small text-primary">إجمالي الطلبات</div>
                    <div class="h4 mb-0 fw-bold"><?php echo $stats['requests']['total_requests']; ?></div>
                </div>
            </div>
        </div>
        <div class="col-xl-2 col-md-4 mb-3">
            <div class="card stat-card border-start border-warning border-4">
                <div class="card-body">
                    <div class="small text-warning">قيد الانتظار</div>
                    <div class="h4 mb-0 fw-bold"><?php echo $stats['requests']['pending']; ?></div>
                </div>
            </div>
        </div>
        <div class="col-xl-2 col-md-4 mb-3">
            <div class="card stat-card border-start border-info border-4">
                <div class="card-body">
                    <div class="small text-info">قيد التنفيذ</div>
                    <div class="h4 mb-0 fw-bold"><?php echo $stats['requests']['in_progress']; ?></div>
                </div>
            </div>
        </div>
        <div class="col-xl-2 col-md-4 mb-3">
            <div class="card stat-card border-start border-success border-4">
                <div class="card-body">
                    <div class="small text-success">جاهز للتسليم</div>
                    <div class="h4 mb-0 fw-bold"><?php echo $stats['requests']['ready']; ?></div>
                </div>
            </div>
        </div>
        <div class="col-xl-2 col-md-4 mb-3">
            <div class="card stat-card border-start border-secondary border-4">
                <div class="card-body">
                    <div class="small text-secondary">تم التسليم</div>
                    <div class="h4 mb-0 fw-bold"><?php echo $stats['requests']['delivered']; ?></div>
                </div>
            </div>
        </div>
        <div class="col-xl-2 col-md-4 mb-3">
            <div class="card stat-card border-start border-danger border-4">
                <div class="card-body">
                    <div class="small text-danger">مرفوض/ملغي</div>
                    <div class="h4 mb-0 fw-bold"><?php echo $stats['requests']['rejected'] + $stats['requests']['cancelled']; ?></div>
                </div>
            </div>
        </div>
    </div>
    
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="mb-1"><i class="fas fa-flask text-primary ms-2"></i>طلبات المختبر</h4>
            <p class="text-muted mb-0">إدارة ومتابعة طلبات التحاليل والتركيبات</p>
        </div>
        <div>
            <?php if (hasPermission('laboratory', 'allow_add')): ?>
            <a href="lab.php?tab=requests&action=add_request" class="btn-primary-custom">
                <i class="bi bi-plus-lg me-2"></i>طلب جديد
            </a>
            <?php endif; ?>
        </div>
    </div>
    
    <!-- البحث والتصفية -->
    <div class="card mb-4">
        <div class="card-body">
            <form method="GET" class="row g-3">
                <input type="hidden" name="tab" value="requests">
                <div class="col-md-3">
                    <div class="search-box">
                        <input type="text" class="form-control" name="search" placeholder="بحث برقم الطلب أو اسم المريض..." value="<?php echo htmlspecialchars($search); ?>">
                        <i class="fas fa-search search-icon"></i>
                    </div>
                </div>
                <div class="col-md-2">
                    <select class="form-select" name="status">
                        <option value="">جميع الحالات</option>
                        <option value="REQUESTED" <?php echo $status == 'REQUESTED' ? 'selected' : ''; ?>>قيد الطلب</option>
                        <option value="SENT_TO_LAB" <?php echo $status == 'SENT_TO_LAB' ? 'selected' : ''; ?>>مرسل للمختبر</option>
                        <option value="IN_PROGRESS" <?php echo $status == 'IN_PROGRESS' ? 'selected' : ''; ?>>قيد التنفيذ</option>
                        <option value="READY" <?php echo $status == 'READY' ? 'selected' : ''; ?>>جاهز للتسليم</option>
                        <option value="DELIVERED" <?php echo $status == 'DELIVERED' ? 'selected' : ''; ?>>تم التسليم</option>
                        <option value="APPROVED" <?php echo $status == 'APPROVED' ? 'selected' : ''; ?>>معتمد</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <select class="form-select" name="lab_id">
                        <option value="">جميع المختبرات</option>
                        <?php foreach ($labs as $lab): ?>
                        <option value="<?php echo $lab['id']; ?>" <?php echo $labId == $lab['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($lab['lab_name_ar']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <input type="date" class="form-control" name="date_from" placeholder="من تاريخ" value="<?php echo htmlspecialchars($dateFrom); ?>">
                </div>
                <div class="col-md-2">
                    <input type="date" class="form-control" name="date_to" placeholder="إلى تاريخ" value="<?php echo htmlspecialchars($dateTo); ?>">
                </div>
                <div class="col-md-1">
                    <button type="submit" class="btn-outline-custom w-100"><i class="fas fa-filter"></i></button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- بطاقات الطلبات -->
    <div class="role-grid">
        <?php if (empty($requests)): ?>
        <div class="empty-state fade-in-up">
            <i class="fas fa-flask"></i>
            <h4>لا توجد طلبات مختبر</h4>
            <p class="text-muted small">لا توجد طلبات في هذا القسم</p>
        </div>
        <?php else: ?>
        <?php foreach ($requests as $req): ?>
        <div class="role-card fade-in-up">
            <div class="role-card-header">
                <div class="d-flex align-items-center gap-3">
                    <div class="role-icon-box"><i class="fas fa-flask"></i></div>
                    <div>
                        <div class="role-name-text"><?php echo htmlspecialchars($req['request_number']); ?></div>
                        <div class="role-key-text">#<?php echo $req['id']; ?></div>
                    </div>
                </div>
                <?php
                $statusLabels = [
                    'REQUESTED' => 'قيد الطلب', 'SENT_TO_LAB' => 'مرسل للمختبر',
                    'IN_PROGRESS' => 'قيد التنفيذ', 'READY' => 'جاهز للتسليم',
                    'DELIVERED' => 'تم التسليم', 'APPROVED' => 'معتمد',
                    'REJECTED' => 'مرفوض', 'CANCELLED' => 'ملغي'
                ];
                $statusBadgeClasses = [
                    'REQUESTED' => 'info', 'SENT_TO_LAB' => 'pending',
                    'IN_PROGRESS' => 'info', 'READY' => 'info',
                    'DELIVERED' => 'active', 'APPROVED' => 'active',
                    'REJECTED' => 'inactive', 'CANCELLED' => 'disabled'
                ];
                ?>
                <span class="system-badge <?php echo $statusBadgeClasses[$req['status']] ?? 'disabled'; ?> rounded-pill">
                    <?php echo $statusLabels[$req['status']] ?? $req['status']; ?>
                </span>
            </div>
            <div class="role-card-body">
                <div class="role-desc">
                    <i class="fas fa-user ms-1"></i> <?php echo htmlspecialchars($req['first_name'] . ' ' . $req['last_name']); ?>
                    <br><small class="text-muted"><?php echo htmlspecialchars($req['patient_number']); ?></small>
                </div>
                <div class="role-stats">
                    <span class="role-stat-item"><i class="fas fa-user-md"></i> <?php echo htmlspecialchars($req['doctor_name']); ?></span>
                    <span class="role-stat-item"><i class="fas fa-building"></i> <?php echo htmlspecialchars($req['lab_name_ar']); ?></span>
                    <span class="role-stat-item"><i class="fas fa-calendar"></i> <?php echo formatDate($req['request_date']); ?></span>
                    <span class="role-stat-item"><i class="fas fa-clock"></i> <?php echo $req['required_date'] ? formatDate($req['required_date']) : '---'; ?></span>
                    <?php
                    $priorityLabels = ['LOW' => 'منخفضة', 'NORMAL' => 'عادية', 'HIGH' => 'عالية', 'URGENT' => 'عاجلة'];
                    $priorityIcons = ['LOW' => 'fa-arrow-down', 'NORMAL' => 'fa-minus', 'HIGH' => 'fa-arrow-up', 'URGENT' => 'fa-exclamation'];
                    ?>
                    <span class="role-stat-item"><i class="fas <?php echo $priorityIcons[$req['priority']] ?? 'fa-minus'; ?>"></i> <?php echo $priorityLabels[$req['priority']] ?? $req['priority']; ?></span>
                    <?php if ($req['items_count'] > 0): ?>
                    <span class="role-stat-item"><i class="fas fa-list"></i> <?php echo $req['items_count']; ?> صنف</span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="role-actions">
                <a href="lab.php?tab=requests&action=view_request&id=<?php echo $req['id']; ?>" class="action-btn view-btn"><i class="fas fa-eye"></i><span>عرض</span></a>
                <?php if (hasPermission('laboratory', 'allow_edit') && $req['status'] != 'APPROVED' && $req['status'] != 'CANCELLED'): ?>
                <a href="lab.php?tab=requests&action=edit_request&id=<?php echo $req['id']; ?>" class="action-btn edit-btn"><i class="fas fa-edit"></i><span>تعديل</span></a>
                <?php endif; ?>
                <?php if (hasPermission('laboratory', 'allow_edit') && $req['status'] == 'REQUESTED'): ?>
                <form method="POST" style="display:inline-flex;flex:1;">
                    <input type="hidden" name="action" value="update_status">
                    <input type="hidden" name="status" value="SENT_TO_LAB">
                    <input type="hidden" name="id" value="<?php echo $req['id']; ?>">
                    <button type="submit" class="action-btn edit-btn" title="إرسال للمختبر" onclick="return confirm('هل أنت متأكد من إرسال هذا الطلب للمختبر؟')">
                        <i class="fas fa-paper-plane"></i><span>إرسال</span>
                    </button>
                </form>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>
    <?php
}

function showAddLabRequestForm($pdo) {
    $patients = getPatientsList($pdo);
    $doctors = getDoctorsList($pdo);
    $laboratories = getLaboratoriesList($pdo);
    $serviceTypes = getServiceTypesList($pdo);
    ?>
    

    <div class="form-card role-card card-item">
        <div class="card-item-body">
            <form method="POST">
                <input type="hidden" name="action" value="add_request">
                
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">المريض <span class="text-danger">*</span></label>
                        <select class="form-select" name="patient_id" required>
                            <option value="">اختر المريض</option>
                            <?php foreach ($patients as $pat): ?>
                            <option value="<?php echo $pat['id']; ?>"><?php echo htmlspecialchars($pat['first_name'] . ' ' . $pat['last_name'] . ' - ' . $pat['patient_number']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الطبيب <span class="text-danger">*</span></label>
                        <select class="form-select" name="doctor_id" required>
                            <option value="">اختر الطبيب</option>
                            <?php foreach ($doctors as $doc): ?>
                            <option value="<?php echo $doc['id']; ?>"><?php echo htmlspecialchars($doc['first_name'] . ' ' . $doc['last_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">المختبر <span class="text-danger">*</span></label>
                        <select class="form-select" name="lab_id" required>
                            <option value="">اختر المختبر</option>
                            <?php foreach ($laboratories as $lab): ?>
                            <option value="<?php echo $lab['id']; ?>"><?php echo htmlspecialchars($lab['lab_name_ar']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">نوع الخدمة</label>
                        <select class="form-select" name="service_type_id">
                            <option value="">اختر نوع الخدمة</option>
                            <?php foreach ($serviceTypes as $service): ?>
                            <option value="<?php echo $service['id']; ?>"><?php echo htmlspecialchars($service['type_name_ar']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">نوع الطلب</label>
                        <select class="form-select" name="request_type">
                            <option value="LAB_TEST">تحليل مخبري</option>
                            <option value="PROSTHETIC">تركيبات سنية</option>
                        </select>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">الأولوية</label>
                        <select class="form-select" name="priority">
                            <option value="LOW">منخفضة</option>
                            <option value="NORMAL" selected>عادية</option>
                            <option value="HIGH">عالية</option>
                            <option value="URGENT">عاجلة</option>
                        </select>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">التكلفة التقديرية</label>
                        <input type="number" step="0.01" class="form-control" name="cost_estimate" placeholder="0.00">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">تاريخ الطلب</label>
                        <input type="date" class="form-control" name="request_date" value="<?php echo date('Y-m-d'); ?>">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">تاريخ الاستحقاق</label>
                        <input type="date" class="form-control" name="required_date">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">وصف العمل (عربي)</label>
                        <textarea class="form-control" name="work_description_ar" rows="3" placeholder="وصف تفصيلي للعمل المطلوب بالعربية..."></textarea>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">وصف العمل (English)</label>
                        <textarea class="form-control" name="work_description" rows="3" placeholder="Work description in English..."></textarea>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label">تعليمات إضافية</label>
                    <textarea class="form-control" name="instructions" rows="2" placeholder="تعليمات خاصة للمختبر..."></textarea>
                </div>

                <hr class="my-4">

                <div class="d-flex justify-content-end gap-2">
                    <a href="lab.php?tab=requests" class="btn-outline-custom">إلغاء</a>
                    <button type="submit" class="btn-primary-custom"><i class="fas fa-save ms-2"></i>حفظ الطلب</button>
                </div>
            </form>
        </div>
    </div>
    <?php
}

function showEditLabRequestForm($pdo, $labRequestId) {
    if (!$labRequestId) {
        showMessage('error', 'معرف الطلب غير صالح');
        header('Location: lab.php?tab=requests');
        exit;
    }
    
    $stmt = $pdo->prepare("
        SELECT lr.*, p.first_name, p.last_name, p.patient_number,
               CONCAT(d.first_name, ' ', d.last_name) as doctor_name,
               lab.lab_name_ar
        FROM lab_requests lr
        LEFT JOIN patients p ON lr.patient_id = p.id
        LEFT JOIN employees d ON lr.doctor_id = d.id
        LEFT JOIN laboratories lab ON lr.lab_id = lab.id
        WHERE lr.id = ?
    ");
    $stmt->execute([$labRequestId]);
    $request = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$request) {
        showMessage('error', 'طلب المختبر غير موجود');
        header('Location: lab.php?tab=requests');
        exit;
    }
    
    $laboratories = getLaboratoriesList($pdo);
    $serviceTypes = getServiceTypesList($pdo);
    ?>
    

    <div class="form-card role-card card-item">
        <div class="card-item-body">
            <div class="alert alert-info mb-4">
                <div class="row">
                    <div class="col-md-4"><strong>المريض:</strong> <?php echo htmlspecialchars($request['first_name'] . ' ' . $request['last_name']); ?></div>
                    <div class="col-md-4"><strong>رقم المريض:</strong> <?php echo htmlspecialchars($request['patient_number']); ?></div>
                    <div class="col-md-4"><strong>الطبيب:</strong> <?php echo htmlspecialchars($request['doctor_name']); ?></div>
                </div>
            </div>
            
            <form method="POST">
                <input type="hidden" name="action" value="edit_request">
                
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">المختبر <span class="text-danger">*</span></label>
                        <select class="form-select" name="lab_id" required>
                            <option value="">اختر المختبر</option>
                            <?php foreach ($laboratories as $lab): ?>
                            <option value="<?php echo $lab['id']; ?>" <?php echo $request['lab_id'] == $lab['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($lab['lab_name_ar']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">نوع الخدمة</label>
                        <select class="form-select" name="service_type_id">
                            <option value="">اختر نوع الخدمة</option>
                            <?php foreach ($serviceTypes as $service): ?>
                            <option value="<?php echo $service['id']; ?>" <?php echo $request['service_type_id'] == $service['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($service['type_name_ar']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">الأولوية</label>
                        <select class="form-select" name="priority">
                            <option value="LOW" <?php echo $request['priority'] == 'LOW' ? 'selected' : ''; ?>>منخفضة</option>
                            <option value="NORMAL" <?php echo $request['priority'] == 'NORMAL' ? 'selected' : ''; ?>>عادية</option>
                            <option value="HIGH" <?php echo $request['priority'] == 'HIGH' ? 'selected' : ''; ?>>عالية</option>
                            <option value="URGENT" <?php echo $request['priority'] == 'URGENT' ? 'selected' : ''; ?>>عاجلة</option>
                        </select>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">التكلفة التقديرية</label>
                        <input type="number" step="0.01" class="form-control" name="cost_estimate" value="<?php echo $request['cost_estimate']; ?>">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">تاريخ الاستحقاق</label>
                        <input type="date" class="form-control" name="required_date" value="<?php echo $request['required_date']; ?>">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">وصف العمل (عربي)</label>
                        <textarea class="form-control" name="work_description_ar" rows="3"><?php echo htmlspecialchars($request['work_description_ar'] ?? ''); ?></textarea>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">وصف العمل (English)</label>
                        <textarea class="form-control" name="work_description" rows="3"><?php echo htmlspecialchars($request['work_description'] ?? ''); ?></textarea>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label">تعليمات إضافية</label>
                    <textarea class="form-control" name="instructions" rows="2"><?php echo htmlspecialchars($request['instructions'] ?? ''); ?></textarea>
                </div>

                <hr class="my-4">

                <div class="d-flex justify-content-end gap-2">
                    <a href="lab.php?tab=requests" class="btn-outline-custom">إلغاء</a>
                    <button type="submit" class="btn-primary-custom"><i class="fas fa-save ms-2"></i>حفظ التعديلات</button>
                </div>
            </form>
        </div>
    </div>
    <?php
}

function showLabRequestDetails($pdo, $labRequestId) {
    if (!$labRequestId) {
        showMessage('error', 'معرف الطلب غير صالح');
        header('Location: lab.php?tab=requests');
        exit;
    }
    
    $stmt = $pdo->prepare("
        SELECT lr.*, 
               p.first_name, p.last_name, p.patient_number, p.phone,
               CONCAT(d.first_name, ' ', d.last_name) as doctor_name,
               lab.lab_name_ar, lab.lab_name, lab.phone as lab_phone, lab.email as lab_email,
               st.type_name_ar, st.type_name
        FROM lab_requests lr
        LEFT JOIN patients p ON lr.patient_id = p.id
        LEFT JOIN employees d ON lr.doctor_id = d.id
        LEFT JOIN laboratories lab ON lr.lab_id = lab.id
        LEFT JOIN lab_service_types st ON lr.service_type_id = st.id
        WHERE lr.id = ?
    ");
    $stmt->execute([$labRequestId]);
    $request = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$request) {
        showMessage('error', 'طلب المختبر غير موجود');
        header('Location: lab.php?tab=requests');
        exit;
    }
    
    $historyStmt = $pdo->prepare("
        SELECT h.*, u.username as changed_by_name
        FROM lab_request_status_history h
        LEFT JOIN users u ON h.changed_by = u.id
        WHERE h.lab_request_id = ?
        ORDER BY h.changed_at DESC
    ");
    $historyStmt->execute([$labRequestId]);
    $history = $historyStmt->fetchAll(PDO::FETCH_ASSOC);
    ?>
    

    <div class="row">
        <div class="col-md-8">
            <div class="request-card mb-4">
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6">
                            <div class="section-title"><i class="fas fa-user ms-2"></i>معلومات المريض</div>
                            <p><strong>الاسم:</strong> <?php echo htmlspecialchars($request['first_name'] . ' ' . $request['last_name']); ?></p>
                            <p><strong>رقم المريض:</strong> <?php echo htmlspecialchars($request['patient_number']); ?></p>
                            <p><strong>الهاتف:</strong> <?php echo htmlspecialchars($request['phone'] ?? '---'); ?></p>
                        </div>
                        <div class="col-md-6">
                            <div class="section-title"><i class="fas fa-user-md ms-2"></i>معلومات الطبيب</div>
                            <p><strong>الطبيب:</strong> <?php echo htmlspecialchars($request['doctor_name']); ?></p>
                            <p><strong>تاريخ الطلب:</strong> <?php echo formatDate($request['request_date']); ?></p>
                            <p><strong>تاريخ الاستحقاق:</strong> <?php echo $request['required_date'] ? formatDate($request['required_date']) : '---'; ?></p>
                        </div>
                    </div>
                    
                    <div class="row mt-3">
                        <div class="col-md-6">
                            <div class="section-title"><i class="fas fa-industry ms-2"></i>معلومات المختبر</div>
                            <p><strong>المختبر:</strong> <?php echo htmlspecialchars($request['lab_name_ar']); ?></p>
                            <p><strong>الهاتف:</strong> <?php echo htmlspecialchars($request['lab_phone'] ?? '---'); ?></p>
                            <p><strong>البريد:</strong> <?php echo htmlspecialchars($request['lab_email'] ?? '---'); ?></p>
                        </div>
                        <div class="col-md-6">
                            <div class="section-title"><i class="fas fa-tasks ms-2"></i>معلومات الطلب</div>
                            <p><strong>نوع الطلب:</strong> <?php echo $request['request_type'] == 'LAB_TEST' ? 'تحليل مخبري' : 'تركيبات سنية'; ?></p>
                            <p><strong>نوع الخدمة:</strong> <?php echo htmlspecialchars($request['type_name_ar'] ?? '---'); ?></p>
                            <p><strong>الأولوية:</strong> 
                                <?php
                                $priorityLabels = ['LOW' => 'منخفضة', 'NORMAL' => 'عادية', 'HIGH' => 'عالية', 'URGENT' => 'عاجلة'];
                                echo $priorityLabels[$request['priority']] ?? $request['priority'];
                                ?>
                            </p>
                            <p><strong>التكلفة التقديرية:</strong> <?php echo formatCurrency($request['cost_estimate']); ?> <?php echo $request['currency']; ?></p>
                        </div>
                    </div>
                    
                    <div class="row mt-3">
                        <div class="col-12">
                            <div class="section-title"><i class="fas fa-align-left ms-2"></i>وصف العمل</div>
                            <div class="bg-light p-3 rounded mb-3">
                                <strong>عربي:</strong><br>
                                <?php echo nl2br(htmlspecialchars($request['work_description_ar'] ?? 'لا يوجد')); ?>
                            </div>
                            <div class="bg-light p-3 rounded">
                                <strong>English:</strong><br>
                                <?php echo nl2br(htmlspecialchars($request['work_description'] ?? 'No description')); ?>
                            </div>
                        </div>
                    </div>
                    
                    <?php if (!empty($request['instructions'])): ?>
                    <div class="row mt-3">
                        <div class="col-12">
                            <div class="section-title"><i class="fas fa-info-circle ms-2"></i>تعليمات إضافية</div>
                            <div class="bg-light p-3 rounded"><?php echo nl2br(htmlspecialchars($request['instructions'])); ?></div>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            
            <?php if (!empty($history)): ?>
            <div class="request-card mb-4">
                <div class="card-body">
                    <div class="section-title"><i class="fas fa-history ms-2"></i>سجل التغييرات</div>
                    <div class="table-responsive">
                        <table class="table table-sm">
                            <thead>
                                <tr><th>التاريخ</th><th>الحالة</th><th>ملاحظات</th><th>بواسطة</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($history as $h): ?>
                                <tr>
                                    <td><?php echo formatDateTime($h['changed_at']); ?></td>
                                    <td>
                                        <?php
                                        $statusLabels = [
                                            'REQUESTED' => 'قيد الطلب',
                                            'SENT_TO_LAB' => 'مرسل للمختبر',
                                            'IN_PROGRESS' => 'قيد التنفيذ',
                                            'READY' => 'جاهز للتسليم',
                                            'DELIVERED' => 'تم التسليم',
                                            'APPROVED' => 'معتمد',
                                            'REJECTED' => 'مرفوض',
                                            'CANCELLED' => 'ملغي'
                                        ];
                                        echo $statusLabels[$h['status']] ?? $h['status'];
                                        ?>
                                    </td>
                                    <td><?php echo htmlspecialchars($h['notes'] ?? '---'); ?></td>
                                    <td><?php echo htmlspecialchars($h['changed_by_name'] ?? '---'); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>
        
        <div class="col-md-4">
            <div class="request-card mb-4">
                <div class="card-body">
                    <div class="section-title"><i class="fas fa-chart-line ms-2"></i>الحالة الحالية</div>
                    <div class="text-center mb-3">
                        <?php
                        $badgeClassMap = [
                            'REQUESTED' => 'info', 'SENT_TO_LAB' => 'pending',
                            'IN_PROGRESS' => 'info', 'READY' => 'info',
                            'DELIVERED' => 'active', 'APPROVED' => 'active',
                            'REJECTED' => 'inactive', 'CANCELLED' => 'disabled'
                        ];
                        $badgeClass = $badgeClassMap[$request['status']] ?? 'disabled';
                        $statusLabels = [
                            'REQUESTED' => 'قيد الطلب',
                            'SENT_TO_LAB' => 'مرسل للمختبر',
                            'IN_PROGRESS' => 'قيد التنفيذ',
                            'READY' => 'جاهز للتسليم',
                            'DELIVERED' => 'تم التسليم',
                            'APPROVED' => 'معتمد',
                            'REJECTED' => 'مرفوض',
                            'CANCELLED' => 'ملغي'
                        ];
                        ?>
                        <span class="system-badge <?php echo $badgeClass; ?> fs-5 px-3 py-2">
                            <?php echo $statusLabels[$request['status']] ?? $request['status']; ?>
                        </span>
                    </div>
                    
                    <?php if (hasPermission('laboratory', 'allow_edit') && $request['status'] != 'APPROVED' && $request['status'] != 'CANCELLED'): ?>
                    <div class="section-title mt-3"><i class="fas fa-exchange-alt ms-2"></i>تغيير الحالة</div>
                    <form method="POST">
                        <input type="hidden" name="action" value="update_status">
                        <input type="hidden" name="id" value="<?php echo $request['id']; ?>">
                        <select class="form-select mb-2" name="status">
                            <option value="REQUESTED" <?php echo $request['status'] == 'REQUESTED' ? 'selected' : ''; ?>>قيد الطلب</option>
                            <option value="SENT_TO_LAB" <?php echo $request['status'] == 'SENT_TO_LAB' ? 'selected' : ''; ?>>مرسل للمختبر</option>
                            <option value="IN_PROGRESS" <?php echo $request['status'] == 'IN_PROGRESS' ? 'selected' : ''; ?>>قيد التنفيذ</option>
                            <option value="READY" <?php echo $request['status'] == 'READY' ? 'selected' : ''; ?>>جاهز للتسليم</option>
                            <option value="DELIVERED" <?php echo $request['status'] == 'DELIVERED' ? 'selected' : ''; ?>>تم التسليم</option>
                            <option value="APPROVED" <?php echo $request['status'] == 'APPROVED' ? 'selected' : ''; ?>>معتمد</option>
                            <option value="REJECTED" <?php echo $request['status'] == 'REJECTED' ? 'selected' : ''; ?>>مرفوض</option>
                            <option value="CANCELLED" <?php echo $request['status'] == 'CANCELLED' ? 'selected' : ''; ?>>ملغي</option>
                        </select>
                        <textarea class="form-control mb-2" name="notes" rows="2" placeholder="ملاحظات (اختياري)"></textarea>
                        <button type="submit" class="btn-primary-custom w-100">تحديث الحالة</button>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
            
            <div class="request-card">
                <div class="card-body">
                    <div class="section-title"><i class="fas fa-clock ms-2"></i>معلومات التسجيل</div>
                    <p><strong>تاريخ الإنشاء:</strong> <?php echo formatDateTime($request['created_at']); ?></p>
                    <p><strong>آخر تحديث:</strong> <?php echo formatDateTime($request['updated_at']); ?></p>
                    <?php if ($request['sent_date']): ?>
                    <p><strong>تاريخ الإرسال:</strong> <?php echo formatDateTime($request['sent_date']); ?></p>
                    <?php endif; ?>
                    <?php if ($request['lab_received_date']): ?>
                    <p><strong>تاريخ استلام المختبر:</strong> <?php echo formatDateTime($request['lab_received_date']); ?></p>
                    <?php endif; ?>
                    <?php if ($request['lab_completed_date']): ?>
                    <p><strong>تاريخ إنجاز المختبر:</strong> <?php echo formatDateTime($request['lab_completed_date']); ?></p>
                    <?php endif; ?>
                    <?php if ($request['actual_delivery_date']): ?>
                    <p><strong>تاريخ التسليم الفعلي:</strong> <?php echo formatDateTime($request['actual_delivery_date']); ?></p>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <?php
}

function showLaboratoriesList($pdo) {
    $search = $_GET['search'] ?? '';
    $type = $_GET['type'] ?? '';
    
    $sql = "SELECT * FROM laboratories WHERE 1=1";
    $params = [];
    
    if (!empty($search)) {
        $sql .= " AND (lab_name LIKE :search OR lab_name_ar LIKE :search OR contact_person LIKE :search)";
        $params[':search'] = "%$search%";
    }
    
    if (!empty($type)) {
        $sql .= " AND lab_type = :type";
        $params[':type'] = $type;
    }
    
    $sql .= " ORDER BY lab_name_ar";
    
    $stmt = $pdo->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->execute();
    $laboratories = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $stats = getLabStats($pdo);
    ?>
    
    
    <!-- بطاقات المختبرات -->
    <div class="role-grid">
        <?php if (empty($laboratories)): ?>
        <div class="empty-state fade-in-up">
            <i class="fas fa-building"></i>
            <h4>لا توجد مختبرات</h4>
            <p class="text-muted small">لا توجد مختبرات في هذا القسم</p>
        </div>
        <?php else: ?>
        <?php foreach ($laboratories as $lab): ?>
        <div class="role-card fade-in-up">
            <div class="role-card-header">
                <div class="d-flex align-items-center gap-3">
                    <div class="role-icon-box"><i class="fas fa-building"></i></div>
                    <div>
                        <div class="role-name-text"><?php echo htmlspecialchars($lab['lab_name_ar']); ?></div>
                        <div class="role-key-text"><?php echo htmlspecialchars($lab['lab_code']); ?></div>
                    </div>
                </div>
                <span class="system-badge <?php echo $lab['is_active'] ? 'active' : 'disabled'; ?> rounded-pill"><?php echo $lab['is_active'] ? 'نشط' : 'غير نشط'; ?></span>
            </div>
            <div class="role-card-body">
                <div class="role-desc">
                    <?php echo htmlspecialchars($lab['lab_name']); ?>
                    <?php if ($lab['contact_person']): ?><br><small class="text-muted"><?php echo htmlspecialchars($lab['contact_person']); ?></small><?php endif; ?>
                </div>
                <div class="role-stats">
                    <?php
                    $types = ['DENTAL' => 'طب أسنان', 'MEDICAL' => 'طب عام', 'PROSTHETIC' => 'تركيبات'];
                    ?>
                    <span class="role-stat-item"><i class="fas fa-tag"></i> <?php echo $types[$lab['lab_type']] ?? $lab['lab_type']; ?></span>
                    <span class="role-stat-item"><i class="fas fa-phone"></i> <?php echo htmlspecialchars($lab['phone'] ?? '---'); ?></span>
                    <?php if ($lab['city']): ?>
                    <span class="role-stat-item"><i class="fas fa-city"></i> <?php echo htmlspecialchars($lab['city']); ?></span>
                    <?php endif; ?>
                    <?php if ($lab['turnaround_time']): ?>
                    <span class="role-stat-item"><i class="fas fa-clock"></i> <?php echo $lab['turnaround_time']; ?> يوم</span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="role-actions">
                <a href="lab.php?tab=labs&action=view_lab&id=<?php echo $lab['id']; ?>" class="action-btn view-btn"><i class="fas fa-eye"></i><span>عرض</span></a>
                <?php if (hasPermission('laboratory', 'allow_edit')): ?>
                <a href="lab.php?tab=labs&action=edit_lab&id=<?php echo $lab['id']; ?>" class="action-btn edit-btn"><i class="fas fa-edit"></i><span>تعديل</span></a>
                <a href="lab.php?tab=labs&action=toggle_lab_status&id=<?php echo $lab['id']; ?>" class="action-btn view-btn" onclick="return confirm('<?php echo $lab['is_active'] ? 'تعطيل' : 'تفعيل'; ?> هذا المختبر؟')">
                    <i class="fas fa-<?php echo $lab['is_active'] ? 'ban' : 'check'; ?>"></i><span><?php echo $lab['is_active'] ? 'تعطيل' : 'تفعيل'; ?></span>
                </a>
                <?php endif; ?>
                <?php if ($is_super_admin || hasPermission('laboratory', 'allow_delete')): ?>
                <button onclick="deleteEntity('lab_request', <?php echo $lab['id']; ?>, '<?php echo addslashes($lab['lab_name_ar']); ?>')" class="action-btn delete-btn"><i class="fas fa-trash"></i><span>حذف</span></button>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>
    <?php
}

function showAddLaboratoryForm($pdo) {
    ?>

    <div class="form-card role-card card-item">
        <div class="card-item-body">
            <form method="POST">
                <input type="hidden" name="action" value="add_lab">
                
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الاسم بالعربية <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="lab_name_ar" required>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الاسم بالإنجليزية <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="lab_name" required>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">نوع المختبر</label>
                        <select class="form-select" name="lab_type">
                            <option value="MEDICAL">طب عام</option>
                            <option value="DENTAL">طب أسنان</option>
                            <option value="PROSTHETIC">تركيبات سنية</option>
                        </select>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">شخص الاتصال</label>
                        <input type="text" class="form-control" name="contact_person">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">الهاتف</label>
                        <input type="text" class="form-control" name="phone">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">المحمول</label>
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
                        <label class="form-label">المدينة</label>
                        <input type="text" class="form-control" name="city">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">الدولة</label>
                        <input type="text" class="form-control" name="country" value="سوريا">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">التخصص</label>
                        <input type="text" class="form-control" name="specialization">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">مدة التنفيذ المتوقعة (أيام)</label>
                        <input type="number" class="form-control" name="turnaround_time">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">شروط الدفع</label>
                        <textarea class="form-control" name="payment_terms" rows="2"></textarea>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">الرقم الضريبي</label>
                        <input type="text" class="form-control" name="tax_number">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">رقم الحساب</label>
                        <input type="text" class="form-control" name="account_number">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">الحد الائتماني</label>
                        <input type="number" step="0.01" class="form-control" name="credit_limit" value="0">
                    </div>
                </div>

                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" name="is_active" id="is_active" checked>
                    <label class="form-check-label" for="is_active">نشط</label>
                </div>

                <hr class="my-4">

                <div class="d-flex justify-content-end gap-2">
                    <a href="lab.php?tab=labs" class="btn-outline-custom">إلغاء</a>
                    <button type="submit" class="btn-primary-custom"><i class="fas fa-save ms-2"></i>حفظ المختبر</button>
                </div>
            </form>
        </div>
    </div>
    <?php
}

function showEditLaboratoryForm($pdo, $labId) {
    if (!$labId) {
        showMessage('error', 'معرف المختبر غير صالح');
        header('Location: lab.php?tab=labs');
        exit;
    }
    
    $stmt = $pdo->prepare("SELECT * FROM laboratories WHERE id = ?");
    $stmt->execute([$labId]);
    $lab = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$lab) {
        showMessage('error', 'المختبر غير موجود');
        header('Location: lab.php?tab=labs');
        exit;
    }
    ?>
    

    <div class="form-card role-card card-item">
        <div class="card-item-body">
            <form method="POST">
                <input type="hidden" name="action" value="edit_lab">
                
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الاسم بالعربية <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="lab_name_ar" value="<?php echo htmlspecialchars($lab['lab_name_ar']); ?>" required>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الاسم بالإنجليزية <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="lab_name" value="<?php echo htmlspecialchars($lab['lab_name']); ?>" required>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">نوع المختبر</label>
                        <select class="form-select" name="lab_type">
                            <option value="MEDICAL" <?php echo $lab['lab_type'] == 'MEDICAL' ? 'selected' : ''; ?>>طب عام</option>
                            <option value="DENTAL" <?php echo $lab['lab_type'] == 'DENTAL' ? 'selected' : ''; ?>>طب أسنان</option>
                            <option value="PROSTHETIC" <?php echo $lab['lab_type'] == 'PROSTHETIC' ? 'selected' : ''; ?>>تركيبات سنية</option>
                        </select>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">شخص الاتصال</label>
                        <input type="text" class="form-control" name="contact_person" value="<?php echo htmlspecialchars($lab['contact_person'] ?? ''); ?>">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">الهاتف</label>
                        <input type="text" class="form-control" name="phone" value="<?php echo htmlspecialchars($lab['phone'] ?? ''); ?>">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">المحمول</label>
                        <input type="text" class="form-control" name="mobile" value="<?php echo htmlspecialchars($lab['mobile'] ?? ''); ?>">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">البريد الإلكتروني</label>
                        <input type="email" class="form-control" name="email" value="<?php echo htmlspecialchars($lab['email'] ?? ''); ?>">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-12 mb-3">
                        <label class="form-label">العنوان</label>
                        <textarea class="form-control" name="address" rows="2"><?php echo htmlspecialchars($lab['address'] ?? ''); ?></textarea>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">المدينة</label>
                        <input type="text" class="form-control" name="city" value="<?php echo htmlspecialchars($lab['city'] ?? ''); ?>">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">الدولة</label>
                        <input type="text" class="form-control" name="country" value="<?php echo htmlspecialchars($lab['country'] ?? 'سوريا'); ?>">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">التخصص</label>
                        <input type="text" class="form-control" name="specialization" value="<?php echo htmlspecialchars($lab['specialization'] ?? ''); ?>">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">مدة التنفيذ المتوقعة (أيام)</label>
                        <input type="number" class="form-control" name="turnaround_time" value="<?php echo $lab['turnaround_time']; ?>">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">شروط الدفع</label>
                        <textarea class="form-control" name="payment_terms" rows="2"><?php echo htmlspecialchars($lab['payment_terms'] ?? ''); ?></textarea>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">الرقم الضريبي</label>
                        <input type="text" class="form-control" name="tax_number" value="<?php echo htmlspecialchars($lab['tax_number'] ?? ''); ?>">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">رقم الحساب</label>
                        <input type="text" class="form-control" name="account_number" value="<?php echo htmlspecialchars($lab['account_number'] ?? ''); ?>">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">الحد الائتماني</label>
                        <input type="number" step="0.01" class="form-control" name="credit_limit" value="<?php echo $lab['credit_limit']; ?>">
                    </div>
                </div>

                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" name="is_active" id="is_active" <?php echo $lab['is_active'] ? 'checked' : ''; ?>>
                    <label class="form-check-label" for="is_active">نشط</label>
                </div>

                <hr class="my-4">

                <div class="d-flex justify-content-end gap-2">
                    <a href="lab.php?tab=labs" class="btn-outline-custom">إلغاء</a>
                    <button type="submit" class="btn-primary-custom"><i class="fas fa-save ms-2"></i>حفظ التعديلات</button>
                </div>
            </form>
        </div>
    </div>
    <?php
}

function showLaboratoryDetails($pdo, $labId) {
    if (!$labId) {
        showMessage('error', 'معرف المختبر غير صالح');
        header('Location: lab.php?tab=labs');
        exit;
    }
    
    $stmt = $pdo->prepare("
        SELECT l.*,
               (SELECT COUNT(*) FROM lab_requests WHERE lab_id = l.id) as requests_count,
               (SELECT SUM(cost_estimate) FROM lab_requests WHERE lab_id = l.id) as total_estimated,
               (SELECT SUM(final_cost) FROM lab_requests WHERE lab_id = l.id) as total_cost
        FROM laboratories l
        WHERE l.id = ?
    ");
    $stmt->execute([$labId]);
    $lab = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$lab) {
        showMessage('error', 'المختبر غير موجود');
        header('Location: lab.php?tab=labs');
        exit;
    }
    ?>
    

    <div class="row">
        <div class="col-md-8">
            <div class="lab-card mb-4">
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6">
                            <div class="section-title"><i class="fas fa-info-circle ms-2"></i>معلومات أساسية</div>
                            <p><strong>الاسم بالعربية:</strong> <?php echo htmlspecialchars($lab['lab_name_ar']); ?></p>
                            <p><strong>الاسم بالإنجليزية:</strong> <?php echo htmlspecialchars($lab['lab_name']); ?></p>
                            <p><strong>نوع المختبر:</strong> 
                                <?php
                                $types = ['DENTAL' => 'طب أسنان', 'MEDICAL' => 'طب عام', 'PROSTHETIC' => 'تركيبات'];
                                echo $types[$lab['lab_type']] ?? $lab['lab_type'];
                                ?>
                            </p>
                            <p><strong>التخصص:</strong> <?php echo htmlspecialchars($lab['specialization'] ?? '---'); ?></p>
                        </div>
                        <div class="col-md-6">
                            <div class="section-title"><i class="fas fa-phone ms-2"></i>معلومات الاتصال</div>
                            <p><strong>شخص الاتصال:</strong> <?php echo htmlspecialchars($lab['contact_person'] ?? '---'); ?></p>
                            <p><strong>الهاتف:</strong> <?php echo htmlspecialchars($lab['phone'] ?? '---'); ?></p>
                            <p><strong>المحمول:</strong> <?php echo htmlspecialchars($lab['mobile'] ?? '---'); ?></p>
                            <p><strong>البريد الإلكتروني:</strong> <?php echo htmlspecialchars($lab['email'] ?? '---'); ?></p>
                        </div>
                    </div>
                    
                    <div class="row mt-3">
                        <div class="col-12">
                            <div class="section-title"><i class="fas fa-map-marker-alt ms-2"></i>العنوان</div>
                            <p><?php echo htmlspecialchars($lab['address'] ?? 'لا يوجد'); ?></p>
                            <p><strong>المدينة:</strong> <?php echo htmlspecialchars($lab['city'] ?? '---'); ?> | <strong>الدولة:</strong> <?php echo htmlspecialchars($lab['country'] ?? '---'); ?></p>
                        </div>
                    </div>
                    
                    <div class="row mt-3">
                        <div class="col-md-6">
                            <div class="section-title"><i class="fas fa-clock ms-2"></i>معلومات العمل</div>
                            <p><strong>مدة التنفيذ المتوقعة:</strong> <?php echo $lab['turnaround_time'] ? $lab['turnaround_time'] . ' يوم' : '---'; ?></p>
                            <p><strong>شروط الدفع:</strong> <?php echo nl2br(htmlspecialchars($lab['payment_terms'] ?? '---')); ?></p>
                        </div>
                        <div class="col-md-6">
                            <div class="section-title"><i class="fas fa-chart-line ms-2"></i>إحصائيات</div>
                            <p><strong>عدد الطلبات:</strong> <?php echo $lab['requests_count']; ?> طلب</p>
                            <p><strong>إجمالي التكلفة التقديرية:</strong> <?php echo formatCurrency($lab['total_estimated']); ?> <?php echo $lab['currency']; ?></p>
                            <p><strong>إجمالي التكلفة الفعلية:</strong> <?php echo formatCurrency($lab['total_cost']); ?> <?php echo $lab['currency']; ?></p>
                            <p><strong>الحد الائتماني:</strong> <?php echo formatCurrency($lab['credit_limit']); ?> <?php echo $lab['currency']; ?></p>
                        </div>
                    </div>
                    
                    <div class="row mt-3">
                        <div class="col-12">
                            <div class="section-title"><i class="fas fa-file-invoice ms-2"></i>معلومات مالية</div>
                            <p><strong>الرقم الضريبي:</strong> <?php echo htmlspecialchars($lab['tax_number'] ?? '---'); ?></p>
                            <p><strong>رقم الحساب:</strong> <?php echo htmlspecialchars($lab['account_number'] ?? '---'); ?></p>
                            <p><strong>اسم البنك:</strong> <?php echo htmlspecialchars($lab['bank_name'] ?? '---'); ?></p>
                            <p><strong>رقم الحساب البنكي:</strong> <?php echo htmlspecialchars($lab['bank_account_number'] ?? '---'); ?></p>
                            <p><strong>الآيبان:</strong> <?php echo htmlspecialchars($lab['iban'] ?? '---'); ?></p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="col-md-4">
            <div class="lab-card mb-4">
                <div class="card-body">
                    <div class="section-title"><i class="fas fa-chart-simple ms-2"></i>الحالة</div>
                    <div class="text-center mb-3">
                        <?php if ($lab['is_active']): ?>
                        <span class="system-badge active fs-5 px-3 py-2">نشط</span>
                        <?php else: ?>
                        <span class="system-badge inactive fs-5 px-3 py-2">غير نشط</span>
                        <?php endif; ?>
                    </div>
                    
                    <div class="section-title mt-3"><i class="fas fa-clock ms-2"></i>معلومات التسجيل</div>
                    <p><strong>تاريخ الإنشاء:</strong> <?php echo formatDateTime($lab['created_at']); ?></p>
                    <p><strong>آخر تحديث:</strong> <?php echo formatDateTime($lab['updated_at']); ?></p>
                </div>
            </div>
            
            <div class="lab-card">
                <div class="card-body">
                    <div class="section-title"><i class="fas fa-star ms-2"></i>التقييم</div>
                    <div class="text-center">
                        <h5 class="mb-0"><?php echo $lab['quality_rating'] ? number_format($lab['quality_rating'], 1) : 'غير مقيم'; ?>/5</h5>
                        <p class="text-muted">تقييم الجودة</p>
                        <h5 class="mb-0"><?php echo $lab['delivery_speed_rating'] ? number_format($lab['delivery_speed_rating'], 1) : 'غير مقيم'; ?>/5</h5>
                        <p class="text-muted">سرعة التسليم</p>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php
}

function showServiceTypesList($pdo) {
    $search = $_GET['search'] ?? '';
    $type = $_GET['type'] ?? '';
    
    $sql = "SELECT * FROM lab_service_types WHERE 1=1";
    $params = [];
    
    if (!empty($search)) {
        $sql .= " AND (type_name LIKE :search OR type_name_ar LIKE :search)";
        $params[':search'] = "%$search%";
    }
    
    if (!empty($type)) {
        $sql .= " AND lab_type = :type";
        $params[':type'] = $type;
    }
    
    $sql .= " ORDER BY type_name_ar";
    
    $stmt = $pdo->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->execute();
    $serviceTypes = $stmt->fetchAll(PDO::FETCH_ASSOC);
    ?>
    
    
    <!-- بطاقات أنواع الخدمات -->
    <div class="role-grid">
        <?php if (empty($serviceTypes)): ?>
        <div class="empty-state fade-in-up">
            <i class="fas fa-cogs"></i>
            <h4>لا توجد أنواع خدمات</h4>
            <p class="text-muted small">لا توجد خدمات في هذا القسم</p>
        </div>
        <?php else: ?>
        <?php foreach ($serviceTypes as $service): ?>
        <div class="role-card fade-in-up">
            <div class="role-card-header">
                <div class="d-flex align-items-center gap-3">
                    <div class="role-icon-box"><i class="fas fa-cogs"></i></div>
                    <div>
                        <div class="role-name-text"><?php echo htmlspecialchars($service['type_name_ar']); ?></div>
                        <div class="role-key-text"><?php echo htmlspecialchars($service['type_code']); ?></div>
                    </div>
                </div>
                <span class="system-badge <?php echo $service['is_active'] ? 'active' : 'disabled'; ?> rounded-pill"><?php echo $service['is_active'] ? 'نشط' : 'غير نشط'; ?></span>
            </div>
            <div class="role-card-body">
                <div class="role-desc">
                    <?php echo htmlspecialchars($service['type_name']); ?>
                    <?php if (!empty($service['description_ar'])): ?><br><small class="text-muted"><?php echo htmlspecialchars($service['description_ar']); ?></small><?php endif; ?>
                </div>
                <div class="role-stats">
                    <?php
                    $types = ['DENTAL' => 'طب أسنان', 'MEDICAL' => 'طب عام', 'PROSTHETIC' => 'تركيبات'];
                    $workTypes = ['CROWN' => 'تاج', 'BRIDGE' => 'جسر', 'DENTURE' => 'طقم أسنان', 'IMPLANT' => 'زراعة', 'ORTHODONTIC' => 'تقويم', 'ANALYSIS' => 'تحليل', 'CULTURE' => 'مزرعة', 'OTHER' => 'أخرى'];
                    ?>
                    <span class="role-stat-item"><i class="fas fa-tag"></i> <?php echo $types[$service['lab_type']] ?? $service['lab_type']; ?></span>
                    <span class="role-stat-item"><i class="fas fa-wrench"></i> <?php echo $workTypes[$service['work_type']] ?? $service['work_type'] ?? '---'; ?></span>
                    <span class="role-stat-item"><i class="fas fa-clock"></i> <?php echo $service['estimated_duration']; ?> يوم</span>
                    <span class="role-stat-item"><i class="fas fa-dollar-sign"></i> <?php echo formatCurrency($service['standard_price']); ?> <?php echo $service['currency']; ?></span>
                </div>
            </div>
            <div class="role-actions">
                <?php if (hasPermission('laboratory', 'allow_edit')): ?>
                <a href="lab.php?tab=services&action=edit_service&service_id=<?php echo $service['id']; ?>" class="action-btn edit-btn"><i class="fas fa-edit"></i><span>تعديل</span></a>
                <a href="lab.php?tab=services&action=toggle_service_status&service_id=<?php echo $service['id']; ?>" class="action-btn view-btn" onclick="return confirm('<?php echo $service['is_active'] ? 'تعطيل' : 'تفعيل'; ?> هذا النوع؟')">
                    <i class="fas fa-<?php echo $service['is_active'] ? 'ban' : 'check'; ?>"></i><span><?php echo $service['is_active'] ? 'تعطيل' : 'تفعيل'; ?></span>
                </a>
                <a href="lab.php?tab=services&action=delete_service&service_id=<?php echo $service['id']; ?>" class="action-btn delete-btn" onclick="return confirmDelete('<?php echo addslashes($service['type_name_ar']); ?>')"><i class="fas fa-trash"></i><span>حذف</span></a>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>
    <?php
}

function showAddServiceTypeForm($pdo) {
    ?>

    <div class="form-card role-card card-item">
        <div class="card-item-body">
            <form method="POST">
                <input type="hidden" name="action" value="add_service">
                
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الاسم بالعربية <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="type_name_ar" required>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الاسم بالإنجليزية <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="type_name" required>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">نوع المختبر</label>
                        <select class="form-select" name="lab_type">
                            <option value="MEDICAL">طب عام</option>
                            <option value="DENTAL">طب أسنان</option>
                            <option value="PROSTHETIC">تركيبات سنية</option>
                        </select>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">نوع العمل</label>
                        <select class="form-select" name="work_type">
                            <option value="">اختر نوع العمل</option>
                            <option value="CROWN">تاج (Crown)</option>
                            <option value="BRIDGE">جسر (Bridge)</option>
                            <option value="DENTURE">طقم أسنان (Denture)</option>
                            <option value="IMPLANT">زراعة (Implant)</option>
                            <option value="ORTHODONTIC">تقويم (Orthodontic)</option>
                            <option value="ANALYSIS">تحليل (Analysis)</option>
                            <option value="CULTURE">مزرعة (Culture)</option>
                            <option value="OTHER">أخرى (Other)</option>
                        </select>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">المدة المتوقعة (أيام)</label>
                        <input type="number" class="form-control" name="estimated_duration" value="7">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">العملة</label>
                        <select class="form-select" name="currency">
                            <option value="USD">دولار أمريكي (USD)</option>
                            <option value="EUR">يورو (EUR)</option>
                            <option value="TRY">ليرة تركية (TRY)</option>
                            <option value="SYP">ليرة سورية (SYP)</option>
                        </select>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">التكلفة القياسية</label>
                        <input type="number" step="0.01" class="form-control" name="standard_cost" value="0">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">السعر القياسي</label>
                        <input type="number" step="0.01" class="form-control" name="standard_price" value="0">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الوصف (عربي)</label>
                        <textarea class="form-control" name="description_ar" rows="3"></textarea>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الوصف (English)</label>
                        <textarea class="form-control" name="description" rows="3"></textarea>
                    </div>
                </div>

                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" name="is_active" id="is_active" checked>
                    <label class="form-check-label" for="is_active">نشط</label>
                </div>

                <hr class="my-4">

                <div class="d-flex justify-content-end gap-2">
                    <a href="lab.php?tab=services" class="btn-outline-custom">إلغاء</a>
                    <button type="submit" class="btn-primary-custom"><i class="fas fa-save ms-2"></i>حفظ النوع</button>
                </div>
            </form>
        </div>
    </div>
    <?php
}

function showEditServiceTypeForm($pdo, $serviceId) {
    if (!$serviceId) {
        showMessage('error', 'معرف نوع الخدمة غير صالح');
        header('Location: lab.php?tab=services');
        exit;
    }
    
    $stmt = $pdo->prepare("SELECT * FROM lab_service_types WHERE id = ?");
    $stmt->execute([$serviceId]);
    $service = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$service) {
        showMessage('error', 'نوع الخدمة غير موجود');
        header('Location: lab.php?tab=services');
        exit;
    }
    ?>
    

    <div class="form-card role-card card-item">
        <div class="card-item-body">
            <form method="POST">
                <input type="hidden" name="action" value="edit_service">
                
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الاسم بالعربية <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="type_name_ar" value="<?php echo htmlspecialchars($service['type_name_ar']); ?>" required>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الاسم بالإنجليزية <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="type_name" value="<?php echo htmlspecialchars($service['type_name']); ?>" required>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">نوع المختبر</label>
                        <select class="form-select" name="lab_type">
                            <option value="MEDICAL" <?php echo $service['lab_type'] == 'MEDICAL' ? 'selected' : ''; ?>>طب عام</option>
                            <option value="DENTAL" <?php echo $service['lab_type'] == 'DENTAL' ? 'selected' : ''; ?>>طب أسنان</option>
                            <option value="PROSTHETIC" <?php echo $service['lab_type'] == 'PROSTHETIC' ? 'selected' : ''; ?>>تركيبات سنية</option>
                        </select>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">نوع العمل</label>
                        <select class="form-select" name="work_type">
                            <option value="">اختر نوع العمل</option>
                            <option value="CROWN" <?php echo $service['work_type'] == 'CROWN' ? 'selected' : ''; ?>>تاج (Crown)</option>
                            <option value="BRIDGE" <?php echo $service['work_type'] == 'BRIDGE' ? 'selected' : ''; ?>>جسر (Bridge)</option>
                            <option value="DENTURE" <?php echo $service['work_type'] == 'DENTURE' ? 'selected' : ''; ?>>طقم أسنان (Denture)</option>
                            <option value="IMPLANT" <?php echo $service['work_type'] == 'IMPLANT' ? 'selected' : ''; ?>>زراعة (Implant)</option>
                            <option value="ORTHODONTIC" <?php echo $service['work_type'] == 'ORTHODONTIC' ? 'selected' : ''; ?>>تقويم (Orthodontic)</option>
                            <option value="ANALYSIS" <?php echo $service['work_type'] == 'ANALYSIS' ? 'selected' : ''; ?>>تحليل (Analysis)</option>
                            <option value="CULTURE" <?php echo $service['work_type'] == 'CULTURE' ? 'selected' : ''; ?>>مزرعة (Culture)</option>
                            <option value="OTHER" <?php echo $service['work_type'] == 'OTHER' ? 'selected' : ''; ?>>أخرى (Other)</option>
                        </select>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">المدة المتوقعة (أيام)</label>
                        <input type="number" class="form-control" name="estimated_duration" value="<?php echo $service['estimated_duration']; ?>">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">العملة</label>
                        <select class="form-select" name="currency">
                            <option value="USD" <?php echo $service['currency'] == 'USD' ? 'selected' : ''; ?>>دولار أمريكي (USD)</option>
                            <option value="EUR" <?php echo $service['currency'] == 'EUR' ? 'selected' : ''; ?>>يورو (EUR)</option>
                            <option value="TRY" <?php echo $service['currency'] == 'TRY' ? 'selected' : ''; ?>>ليرة تركية (TRY)</option>
                            <option value="SYP" <?php echo $service['currency'] == 'SYP' ? 'selected' : ''; ?>>ليرة سورية (SYP)</option>
                        </select>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">التكلفة القياسية</label>
                        <input type="number" step="0.01" class="form-control" name="standard_cost" value="<?php echo $service['standard_cost']; ?>">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">السعر القياسي</label>
                        <input type="number" step="0.01" class="form-control" name="standard_price" value="<?php echo $service['standard_price']; ?>">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الوصف (عربي)</label>
                        <textarea class="form-control" name="description_ar" rows="3"><?php echo htmlspecialchars($service['description_ar'] ?? ''); ?></textarea>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الوصف (English)</label>
                        <textarea class="form-control" name="description" rows="3"><?php echo htmlspecialchars($service['description'] ?? ''); ?></textarea>
                    </div>
                </div>

                <div class="form-check mb-3">
                    <input class="form-check-input" type="checkbox" name="is_active" id="is_active" <?php echo $service['is_active'] ? 'checked' : ''; ?>>
                    <label class="form-check-label" for="is_active">نشط</label>
                </div>

                <hr class="my-4">

                <div class="d-flex justify-content-end gap-2">
                    <a href="lab.php?tab=services" class="btn-outline-custom">إلغاء</a>
                    <button type="submit" class="btn-primary-custom"><i class="fas fa-save ms-2"></i>حفظ التعديلات</button>
                </div>
            </form>
        </div>
    </div>
    <?php
}

function showLabInvoicesList($pdo) {
    ?>
    
    <div class="card">
        <div class="card-body">
            <div class="alert alert-info text-center">
                <i class="fas fa-info-circle fa-2x mb-2"></i>
                <h5>جاري تطوير هذه الميزة</h5>
                <p class="mb-0">سيتم إضافة إدارة فواتير المختبرات قريباً</p>
            </div>
        </div>
    </div>
    <?php
}

include '../../includes/footer.php';
?>