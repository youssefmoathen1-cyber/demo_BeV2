<?php
// pages/prosthetics/prosthetics.php
require_once '../../config/config.php';

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    echo "<script>window.location.href = '../../auth/login.php';</script>";
    exit;
}

// التحقق من الصلاحيات
if (!hasPermission('prosthetics', 'allow_view')) {
    echo "<script>window.location.href = '../../unauthorized.php';</script>";
    exit;
}

// =====================================================
// معالجة الإجراءات (POST)
// =====================================================

$userId = $_SESSION['user_id'];

// معالجة إضافة طلب تركيبة
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];
    
    if ($action === 'add_request') {
        if (!hasPermission('prosthetics', 'allow_add')) {
            showMessage('error', 'ليس لديك صلاحية لإضافة طلب تركيبة');
            header("Location: prosthetics.php?tab=requests");
            exit;
        }
        
        $requestNumber = generateProstheticRequestNumber($pdo);
        $patientId = (int)$_POST['patient_id'];
        $doctorId = (int)$_POST['doctor_id'];
        $labId = (int)$_POST['lab_id'];
        $serviceTypeId = (int)$_POST['service_type_id'];
        $toothNumbers = !empty($_POST['tooth_numbers']) ? $_POST['tooth_numbers'] : null;
        $shade = !empty($_POST['shade']) ? $_POST['shade'] : null;
        $material = !empty($_POST['material']) ? $_POST['material'] : null;
        $priority = $_POST['priority'] ?? 'NORMAL';
        $costEstimate = !empty($_POST['cost_estimate']) ? (float)$_POST['cost_estimate'] : 0;
        $requiredDate = !empty($_POST['required_date']) ? $_POST['required_date'] : null;
        $workDescription = $_POST['work_description_ar'] ?? '';
        $specifications = $_POST['specifications'] ?? '';
        $instructions = $_POST['instructions'] ?? '';
        
        try {
            $stmt = $pdo->prepare("
                INSERT INTO lab_requests (
                    request_number, request_type, patient_id, doctor_id, lab_id, service_type_id,
                    tooth_numbers, shade, material, priority, cost_estimate, required_date,
                    work_description, work_description_ar, specifications, instructions, status, created_by
                ) VALUES (
                    :request_number, 'PROSTHETIC', :patient_id, :doctor_id, :lab_id, :service_type_id,
                    :tooth_numbers, :shade, :material, :priority, :cost_estimate, :required_date,
                    '', :work_description_ar, :specifications, :instructions, 'REQUESTED', :created_by
                )
            ");
            
            $stmt->execute([
                ':request_number' => $requestNumber,
                ':patient_id' => $patientId,
                ':doctor_id' => $doctorId,
                ':lab_id' => $labId,
                ':service_type_id' => $serviceTypeId,
                ':tooth_numbers' => $toothNumbers,
                ':shade' => $shade,
                ':material' => $material,
                ':priority' => $priority,
                ':cost_estimate' => $costEstimate,
                ':required_date' => $requiredDate,
                ':work_description_ar' => $workDescription,
                ':specifications' => $specifications,
                ':instructions' => $instructions,
                ':created_by' => $userId
            ]);
            
            showMessage('success', 'تم إضافة طلب التركيبة بنجاح');
            header("Location: prosthetics.php?tab=requests");
            exit;
        } catch (PDOException $e) {
            error_log("Error adding prosthetic request: " . $e->getMessage());
            showMessage('error', 'حدث خطأ أثناء إضافة الطلب: ');
            header("Location: prosthetics.php?tab=requests&action=add_request");
            exit;
        }
    }
    
    elseif ($action === 'edit_request') {
        if (!hasPermission('prosthetics', 'allow_edit')) {
            showMessage('error', 'ليس لديك صلاحية لتعديل طلب تركيبة');
            header("Location: prosthetics.php?tab=requests");
            exit;
        }
        
        $requestId = (int)$_POST['id'] ?? 0;
        if (!$requestId) {
            showMessage('error', 'معرف الطلب غير صالح');
            header("Location: prosthetics.php?tab=requests");
            exit;
        }
        
        $labId = (int)$_POST['lab_id'];
        $serviceTypeId = (int)$_POST['service_type_id'];
        $toothNumbers = !empty($_POST['tooth_numbers']) ? $_POST['tooth_numbers'] : null;
        $shade = !empty($_POST['shade']) ? $_POST['shade'] : null;
        $material = !empty($_POST['material']) ? $_POST['material'] : null;
        $priority = $_POST['priority'] ?? 'NORMAL';
        $costEstimate = !empty($_POST['cost_estimate']) ? (float)$_POST['cost_estimate'] : 0;
        $finalCost = !empty($_POST['final_cost']) ? (float)$_POST['final_cost'] : 0;
        $sellingPrice = !empty($_POST['selling_price']) ? (float)$_POST['selling_price'] : 0;
        $requiredDate = !empty($_POST['required_date']) ? $_POST['required_date'] : null;
        $workDescription = $_POST['work_description_ar'] ?? '';
        $specifications = $_POST['specifications'] ?? '';
        $instructions = $_POST['instructions'] ?? '';
        $isBilled = isset($_POST['is_billed_to_patient']) ? 1 : 0;
        $isPaid = isset($_POST['is_paid_to_lab']) ? 1 : 0;
        
        try {
            $stmt = $pdo->prepare("
                UPDATE lab_requests SET
                    lab_id = :lab_id,
                    service_type_id = :service_type_id,
                    tooth_numbers = :tooth_numbers,
                    shade = :shade,
                    material = :material,
                    priority = :priority,
                    cost_estimate = :cost_estimate,
                    final_cost = :final_cost,
                    selling_price = :selling_price,
                    required_date = :required_date,
                    work_description_ar = :work_description_ar,
                    specifications = :specifications,
                    instructions = :instructions,
                    is_billed_to_patient = :is_billed,
                    is_paid_to_lab = :is_paid,
                    updated_at = NOW()
                WHERE id = :id AND request_type = 'PROSTHETIC'
            ");
            
            $stmt->execute([
                ':lab_id' => $labId,
                ':service_type_id' => $serviceTypeId,
                ':tooth_numbers' => $toothNumbers,
                ':shade' => $shade,
                ':material' => $material,
                ':priority' => $priority,
                ':cost_estimate' => $costEstimate,
                ':final_cost' => $finalCost,
                ':selling_price' => $sellingPrice,
                ':required_date' => $requiredDate,
                ':work_description_ar' => $workDescription,
                ':specifications' => $specifications,
                ':instructions' => $instructions,
                ':is_billed' => $isBilled,
                ':is_paid' => $isPaid,
                ':id' => $requestId
            ]);
            
            showMessage('success', 'تم تحديث طلب التركيبة بنجاح');
            header("Location: prosthetics.php?tab=requests&action=view_request&id=" . $requestId);
            exit;
        } catch (PDOException $e) {
            error_log("Error updating prosthetic request: " . $e->getMessage());
            showMessage('error', 'حدث خطأ أثناء تحديث الطلب: ');
            header("Location: prosthetics.php?tab=requests&action=edit_request&id=" . $requestId);
            exit;
        }
    }
    
    elseif ($action === 'update_status') {
        if (!hasPermission('prosthetics', 'allow_edit')) {
            showMessage('error', 'ليس لديك صلاحية لتغيير حالة الطلب');
            header("Location: prosthetics.php?tab=requests");
            exit;
        }
        
        $requestId = (int)$_POST['id'] ?? 0;
        $newStatus = $_POST['status'] ?? '';
        $notes = $_POST['notes'] ?? '';
        
        if (!$requestId || !$newStatus) {
            showMessage('error', 'بيانات غير صالحة');
            header("Location: prosthetics.php?tab=requests");
            exit;
        }
        
        try {
            // تحديث حالة الطلب
            $stmt = $pdo->prepare("
                UPDATE lab_requests 
                SET status = :status, updated_at = NOW()
                WHERE id = :id AND request_type = 'PROSTHETIC'
            ");
            $stmt->execute([':status' => $newStatus, ':id' => $requestId]);
            
            // تسجيل التغيير في سجل الحالة
            $historyStmt = $pdo->prepare("
                INSERT INTO lab_request_status_history (lab_request_id, status, notes, changed_by)
                VALUES (:request_id, :status, :notes, :changed_by)
            ");
            $historyStmt->execute([
                ':request_id' => $requestId,
                ':status' => $newStatus,
                ':notes' => $notes,
                ':changed_by' => $userId
            ]);
            
            showMessage('success', 'تم تحديث حالة الطلب بنجاح');
            header("Location: prosthetics.php?tab=requests&action=view_request&id=" . $requestId);
            exit;
        } catch (PDOException $e) {
            error_log("Error updating request status: " . $e->getMessage());
            showMessage('error', 'حدث خطأ أثناء تحديث الحالة');
            header("Location: prosthetics.php?tab=requests&action=view_request&id=" . $requestId);
            exit;
        }
    }
    
    elseif ($action === 'add_lab') {
        if (!hasPermission('prosthetics', 'allow_add')) {
            showMessage('error', 'ليس لديك صلاحية لإضافة مختبر');
            header("Location: prosthetics.php?tab=labs");
            exit;
        }
        
        // توليد رمز المختبر
        $stmt = $pdo->query("SELECT MAX(id) as max_id FROM laboratories");
        $maxId = $stmt->fetch(PDO::FETCH_ASSOC)['max_id'] ?? 0;
        $labCode = 'LAB-' . str_pad($maxId + 1, 4, '0', STR_PAD_LEFT);
        
        $labNameAr = $_POST['lab_name_ar'] ?? '';
        $labName = $_POST['lab_name'] ?? '';
        $labType = $_POST['lab_type'] ?? 'DENTAL';
        $contactPerson = $_POST['contact_person'] ?? '';
        $phone = $_POST['phone'] ?? '';
        $mobile = $_POST['mobile'] ?? '';
        $email = $_POST['email'] ?? '';
        $address = $_POST['address'] ?? '';
        $city = $_POST['city'] ?? '';
        $country = $_POST['country'] ?? 'تركيا';
        $specialization = $_POST['specialization'] ?? '';
        $turnaroundTime = !empty($_POST['turnaround_time']) ? (int)$_POST['turnaround_time'] : null;
        $qualityRating = !empty($_POST['quality_rating']) ? (float)$_POST['quality_rating'] : 0;
        $deliverySpeedRating = !empty($_POST['delivery_speed_rating']) ? (float)$_POST['delivery_speed_rating'] : 0;
        $creditLimit = !empty($_POST['credit_limit']) ? (float)$_POST['credit_limit'] : 0;
        $isApproved = isset($_POST['is_approved']) ? 1 : 0;
        $isActive = isset($_POST['is_active']) ? 1 : 0;
        
        try {
            $stmt = $pdo->prepare("
                INSERT INTO laboratories (
                    lab_code, lab_name, lab_name_ar, lab_type, contact_person,
                    phone, mobile, email, address, city, country, specialization,
                    turnaround_time, quality_rating, delivery_speed_rating,
                    credit_limit, is_approved, is_active, created_by
                ) VALUES (
                    :lab_code, :lab_name, :lab_name_ar, :lab_type, :contact_person,
                    :phone, :mobile, :email, :address, :city, :country, :specialization,
                    :turnaround_time, :quality_rating, :delivery_speed_rating,
                    :credit_limit, :is_approved, :is_active, :created_by
                )
            ");
            
            $stmt->execute([
                ':lab_code' => $labCode,
                ':lab_name' => $labName,
                ':lab_name_ar' => $labNameAr,
                ':lab_type' => $labType,
                ':contact_person' => $contactPerson,
                ':phone' => $phone,
                ':mobile' => $mobile,
                ':email' => $email,
                ':address' => $address,
                ':city' => $city,
                ':country' => $country,
                ':specialization' => $specialization,
                ':turnaround_time' => $turnaroundTime,
                ':quality_rating' => $qualityRating,
                ':delivery_speed_rating' => $deliverySpeedRating,
                ':credit_limit' => $creditLimit,
                ':is_approved' => $isApproved,
                ':is_active' => $isActive,
                ':created_by' => $userId
            ]);
            
            showMessage('success', 'تم إضافة المختبر بنجاح');
            header("Location: prosthetics.php?tab=labs");
            exit;
        } catch (PDOException $e) {
            error_log("Error adding lab: " . $e->getMessage());
            showMessage('error', 'حدث خطأ أثناء إضافة المختبر: ');
            header("Location: prosthetics.php?tab=labs&action=add_lab");
            exit;
        }
    }
    
    elseif ($action === 'edit_lab') {
        if (!hasPermission('prosthetics', 'allow_edit')) {
            showMessage('error', 'ليس لديك صلاحية لتعديل المختبر');
            header("Location: prosthetics.php?tab=labs");
            exit;
        }
        
        $labId = (int)$_POST['id'] ?? 0;
        if (!$labId) {
            showMessage('error', 'معرف المختبر غير صالح');
            header("Location: prosthetics.php?tab=labs");
            exit;
        }
        
        $labNameAr = $_POST['lab_name_ar'] ?? '';
        $labName = $_POST['lab_name'] ?? '';
        $labType = $_POST['lab_type'] ?? 'DENTAL';
        $contactPerson = $_POST['contact_person'] ?? '';
        $phone = $_POST['phone'] ?? '';
        $mobile = $_POST['mobile'] ?? '';
        $email = $_POST['email'] ?? '';
        $address = $_POST['address'] ?? '';
        $city = $_POST['city'] ?? '';
        $country = $_POST['country'] ?? 'تركيا';
        $specialization = $_POST['specialization'] ?? '';
        $turnaroundTime = !empty($_POST['turnaround_time']) ? (int)$_POST['turnaround_time'] : null;
        $qualityRating = !empty($_POST['quality_rating']) ? (float)$_POST['quality_rating'] : 0;
        $deliverySpeedRating = !empty($_POST['delivery_speed_rating']) ? (float)$_POST['delivery_speed_rating'] : 0;
        $creditLimit = !empty($_POST['credit_limit']) ? (float)$_POST['credit_limit'] : 0;
        $isApproved = isset($_POST['is_approved']) ? 1 : 0;
        $isActive = isset($_POST['is_active']) ? 1 : 0;
        
        try {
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
                    quality_rating = :quality_rating,
                    delivery_speed_rating = :delivery_speed_rating,
                    credit_limit = :credit_limit,
                    is_approved = :is_approved,
                    is_active = :is_active,
                    updated_at = NOW()
                WHERE id = :id
            ");
            
            $stmt->execute([
                ':lab_name' => $labName,
                ':lab_name_ar' => $labNameAr,
                ':lab_type' => $labType,
                ':contact_person' => $contactPerson,
                ':phone' => $phone,
                ':mobile' => $mobile,
                ':email' => $email,
                ':address' => $address,
                ':city' => $city,
                ':country' => $country,
                ':specialization' => $specialization,
                ':turnaround_time' => $turnaroundTime,
                ':quality_rating' => $qualityRating,
                ':delivery_speed_rating' => $deliverySpeedRating,
                ':credit_limit' => $creditLimit,
                ':is_approved' => $isApproved,
                ':is_active' => $isActive,
                ':id' => $labId
            ]);
            
            showMessage('success', 'تم تحديث المختبر بنجاح');
            header("Location: prosthetics.php?tab=labs&action=view_lab&id=" . $labId);
            exit;
        } catch (PDOException $e) {
            error_log("Error updating lab: " . $e->getMessage());
            showMessage('error', 'حدث خطأ أثناء تحديث المختبر: ');
            header("Location: prosthetics.php?tab=labs&action=edit_lab&id=" . $labId);
            exit;
        }
    }
    
    elseif ($action === 'add_work_type') {
        if (!hasPermission('prosthetics', 'allow_add')) {
            showMessage('error', 'ليس لديك صلاحية لإضافة نوع تركيبة');
            header("Location: prosthetics.php?tab=work_types");
            exit;
        }
        
        // توليد رمز النوع
        $stmt = $pdo->query("SELECT MAX(id) as max_id FROM lab_service_types");
        $maxId = $stmt->fetch(PDO::FETCH_ASSOC)['max_id'] ?? 0;
        $typeCode = 'WT-' . str_pad($maxId + 1, 4, '0', STR_PAD_LEFT);
        
        $typeNameAr = $_POST['type_name_ar'] ?? '';
        $typeName = $_POST['type_name'] ?? '';
        $workType = $_POST['work_type'] ?? 'CROWN';
        $estimatedDuration = !empty($_POST['estimated_duration']) ? (int)$_POST['estimated_duration'] : 7;
        $standardCost = !empty($_POST['standard_cost']) ? (float)$_POST['standard_cost'] : 0;
        $standardPrice = !empty($_POST['standard_price']) ? (float)$_POST['standard_price'] : 0;
        $descriptionAr = $_POST['description_ar'] ?? '';
        $description = $_POST['description'] ?? '';
        $isActive = isset($_POST['is_active']) ? 1 : 0;
        
        try {
            $stmt = $pdo->prepare("
                INSERT INTO lab_service_types (
                    type_code, type_name, type_name_ar, lab_type, work_type,
                    estimated_duration, standard_cost, standard_price,
                    description_ar, description, is_active, created_by
                ) VALUES (
                    :type_code, :type_name, :type_name_ar, 'PROSTHETIC', :work_type,
                    :estimated_duration, :standard_cost, :standard_price,
                    :description_ar, :description, :is_active, :created_by
                )
            ");
            
            $stmt->execute([
                ':type_code' => $typeCode,
                ':type_name' => $typeName,
                ':type_name_ar' => $typeNameAr,
                ':work_type' => $workType,
                ':estimated_duration' => $estimatedDuration,
                ':standard_cost' => $standardCost,
                ':standard_price' => $standardPrice,
                ':description_ar' => $descriptionAr,
                ':description' => $description,
                ':is_active' => $isActive,
                ':created_by' => $userId
            ]);
            
            showMessage('success', 'تم إضافة نوع التركيبة بنجاح');
            header("Location: prosthetics.php?tab=work_types");
            exit;
        } catch (PDOException $e) {
            error_log("Error adding work type: " . $e->getMessage());
            showMessage('error', 'حدث خطأ أثناء إضافة نوع التركيبة: ');
            header("Location: prosthetics.php?tab=work_types&action=add_work_type");
            exit;
        }
    }
    
    elseif ($action === 'edit_work_type') {
        if (!hasPermission('prosthetics', 'allow_edit')) {
            showMessage('error', 'ليس لديك صلاحية لتعديل نوع التركيبة');
            header("Location: prosthetics.php?tab=work_types");
            exit;
        }
        
        $workTypeId = (int)$_POST['id'] ?? 0;
        if (!$workTypeId) {
            showMessage('error', 'معرف نوع التركيبة غير صالح');
            header("Location: prosthetics.php?tab=work_types");
            exit;
        }
        
        $typeNameAr = $_POST['type_name_ar'] ?? '';
        $typeName = $_POST['type_name'] ?? '';
        $workType = $_POST['work_type'] ?? 'CROWN';
        $estimatedDuration = !empty($_POST['estimated_duration']) ? (int)$_POST['estimated_duration'] : 7;
        $standardCost = !empty($_POST['standard_cost']) ? (float)$_POST['standard_cost'] : 0;
        $standardPrice = !empty($_POST['standard_price']) ? (float)$_POST['standard_price'] : 0;
        $descriptionAr = $_POST['description_ar'] ?? '';
        $description = $_POST['description'] ?? '';
        $isActive = isset($_POST['is_active']) ? 1 : 0;
        
        try {
            $stmt = $pdo->prepare("
                UPDATE lab_service_types SET
                    type_name = :type_name,
                    type_name_ar = :type_name_ar,
                    work_type = :work_type,
                    estimated_duration = :estimated_duration,
                    standard_cost = :standard_cost,
                    standard_price = :standard_price,
                    description_ar = :description_ar,
                    description = :description,
                    is_active = :is_active,
                    updated_at = NOW()
                WHERE id = :id AND lab_type = 'PROSTHETIC'
            ");
            
            $stmt->execute([
                ':type_name' => $typeName,
                ':type_name_ar' => $typeNameAr,
                ':work_type' => $workType,
                ':estimated_duration' => $estimatedDuration,
                ':standard_cost' => $standardCost,
                ':standard_price' => $standardPrice,
                ':description_ar' => $descriptionAr,
                ':description' => $description,
                ':is_active' => $isActive,
                ':id' => $workTypeId
            ]);
            
            showMessage('success', 'تم تحديث نوع التركيبة بنجاح');
            header("Location: prosthetics.php?tab=work_types");
            exit;
        } catch (PDOException $e) {
            error_log("Error updating work type: " . $e->getMessage());
            showMessage('error', 'حدث خطأ أثناء تحديث نوع التركيبة: ');
            header("Location: prosthetics.php?tab=work_types&action=edit_work_type&work_id=" . $workTypeId);
            exit;
        }
    }
}

function getProstheticLabsList($pdo) {
    try {
        $stmt = $pdo->query("
            SELECT id, lab_code, lab_name_ar, lab_name, contact_person, 
                   phone, mobile, email, address, specialization, 
                   quality_rating, delivery_speed_rating, is_active, is_approved
            FROM laboratories 
            WHERE lab_type IN ('DENTAL', 'PROSTHETIC') AND is_active = 1
            ORDER BY is_approved DESC, quality_rating DESC, lab_name_ar
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error getting prosthetic labs: " . $e->getMessage());
        return [];
    }
}

function getProstheticWorkTypes($pdo) {
    try {
        $stmt = $pdo->query("
            SELECT id, type_code, type_name_ar, type_name, work_type,
                   description_ar, estimated_duration, standard_cost, standard_price,
                   is_active
            FROM lab_service_types
            WHERE lab_type IN ('DENTAL', 'PROSTHETIC') 
            AND work_type IN ('CROWN', 'BRIDGE', 'DENTURE', 'IMPLANT', 'ORTHODONTIC')
            AND is_active = 1
            ORDER BY work_type, type_name_ar
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error getting prosthetic work types: " . $e->getMessage());
        return [];
    }
}

function getProstheticMaterials($pdo) {
    try {
        $stmt = $pdo->query("
            SELECT DISTINCT material FROM lab_requests 
            WHERE request_type = 'PROSTHETIC' AND material IS NOT NULL AND material != ''
            UNION SELECT 'زيركون' UNION SELECT 'بورسلين' UNION SELECT 'أكريلك' 
            UNION SELECT 'تيتانيوم' UNION SELECT 'ذهب' UNION SELECT 'بورسلين - زيركون'
            ORDER BY material
        ");
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        return ['زيركون', 'بورسلين', 'أكريلك', 'تيتانيوم', 'ذهب'];
    }
}

function getProstheticShades($pdo) {
    try {
        $stmt = $pdo->query("
            SELECT DISTINCT shade FROM lab_requests 
            WHERE request_type = 'PROSTHETIC' AND shade IS NOT NULL AND shade != ''
            UNION SELECT 'A1' UNION SELECT 'A2' UNION SELECT 'A3' UNION SELECT 'A3.5' 
            UNION SELECT 'A4' UNION SELECT 'B1' UNION SELECT 'B2' UNION SELECT 'B3' 
            UNION SELECT 'B4' UNION SELECT 'C1' UNION SELECT 'C2' UNION SELECT 'C3' 
            UNION SELECT 'C4' UNION SELECT 'D2' UNION SELECT 'D3' UNION SELECT 'D4'
            ORDER BY shade
        ");
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        return ['A1', 'A2', 'A3', 'A3.5', 'A4', 'B1', 'B2', 'B3', 'B4', 'C1', 'C2', 'C3', 'C4', 'D2', 'D3', 'D4'];
    }
}

function getProstheticStats($pdo) {
    $stats = [];
    
    try {
        // إحصائيات الطلبات الأساسية (بدون work_type)
        $requestsStmt = $pdo->query("
            SELECT 
                COUNT(*) as total_requests,
                SUM(CASE WHEN status = 'REQUESTED' THEN 1 ELSE 0 END) as pending,
                SUM(CASE WHEN status = 'SENT_TO_LAB' THEN 1 ELSE 0 END) as sent,
                SUM(CASE WHEN status = 'IN_PROGRESS' THEN 1 ELSE 0 END) as in_progress,
                SUM(CASE WHEN status = 'READY' THEN 1 ELSE 0 END) as ready,
                SUM(CASE WHEN status = 'DELIVERED' THEN 1 ELSE 0 END) as delivered,
                SUM(CASE WHEN status = 'APPROVED' THEN 1 ELSE 0 END) as approved,
                SUM(CASE WHEN status = 'RETURNED' THEN 1 ELSE 0 END) as returned,
                SUM(CASE WHEN status = 'CANCELLED' THEN 1 ELSE 0 END) as cancelled
            FROM lab_requests
            WHERE request_type = 'PROSTHETIC'
        ");
        $stats['requests'] = $requestsStmt->fetch(PDO::FETCH_ASSOC);
        
        // إحصائيات أنواع العمل من خلال JOIN مع lab_service_types
        $workTypeStmt = $pdo->query("
            SELECT 
                lst.work_type,
                COUNT(lr.id) as count
            FROM lab_requests lr
            LEFT JOIN lab_service_types lst ON lr.service_type_id = lst.id
            WHERE lr.request_type = 'PROSTHETIC'
                AND lst.work_type IS NOT NULL
            GROUP BY lst.work_type
        ");
        $workTypes = $workTypeStmt->fetchAll(PDO::FETCH_ASSOC);
        
        // تهيئة قيم أنواع العمل
        $stats['requests']['crowns'] = 0;
        $stats['requests']['bridges'] = 0;
        $stats['requests']['dentures'] = 0;
        $stats['requests']['implants'] = 0;
        $stats['requests']['orthodontic'] = 0;
        
        foreach ($workTypes as $wt) {
            $workType = strtoupper($wt['work_type']);
            switch ($workType) {
                case 'CROWN':
                    $stats['requests']['crowns'] = $wt['count'];
                    break;
                case 'BRIDGE':
                    $stats['requests']['bridges'] = $wt['count'];
                    break;
                case 'DENTURE':
                    $stats['requests']['dentures'] = $wt['count'];
                    break;
                case 'IMPLANT':
                    $stats['requests']['implants'] = $wt['count'];
                    break;
                case 'ORTHODONTIC':
                    $stats['requests']['orthodontic'] = $wt['count'];
                    break;
            }
        }
        
        // الإحصائيات المالية
        $financeStmt = $pdo->query("
            SELECT 
                SUM(cost_estimate) as total_estimated,
                SUM(final_cost) as total_cost,
                SUM(selling_price) as total_selling,
                SUM(CASE WHEN is_billed_to_patient = 1 THEN selling_price ELSE 0 END) as billed_to_patient,
                SUM(CASE WHEN is_paid_to_lab = 1 THEN final_cost ELSE 0 END) as paid_to_lab,
                AVG(final_cost) as avg_cost,
                AVG(selling_price) as avg_price
            FROM lab_requests
            WHERE request_type = 'PROSTHETIC'
        ");
        $stats['finance'] = $financeStmt->fetch(PDO::FETCH_ASSOC);
        
        // تعيين القيم الافتراضية إذا كانت فارغة
        if (!$stats['requests']) {
            $stats['requests'] = [
                'total_requests' => 0, 'pending' => 0, 'sent' => 0, 
                'in_progress' => 0, 'ready' => 0, 'delivered' => 0, 
                'approved' => 0, 'returned' => 0, 'cancelled' => 0,
                'crowns' => 0, 'bridges' => 0, 'dentures' => 0, 'implants' => 0, 'orthodontic' => 0
            ];
        }
        if (!$stats['finance']) {
            $stats['finance'] = [
                'total_estimated' => 0, 'total_cost' => 0, 'total_selling' => 0,
                'billed_to_patient' => 0, 'paid_to_lab' => 0, 'avg_cost' => 0, 'avg_price' => 0
            ];
        }
        
    } catch (PDOException $e) {
        error_log("Error getting prosthetic stats: " . $e->getMessage());
        $stats['requests'] = [
            'total_requests' => 0, 'pending' => 0, 'sent' => 0, 
            'in_progress' => 0, 'ready' => 0, 'delivered' => 0,
            'approved' => 0, 'returned' => 0, 'cancelled' => 0,
            'crowns' => 0, 'bridges' => 0, 'dentures' => 0, 'implants' => 0, 'orthodontic' => 0
        ];
        $stats['finance'] = [
            'total_estimated' => 0, 'total_cost' => 0, 'total_selling' => 0,
            'billed_to_patient' => 0, 'paid_to_lab' => 0, 'avg_cost' => 0, 'avg_price' => 0
        ];
    }
    
    return $stats;
}

// دالة إنشاء رقم طلب التركيبة
function generateProstheticRequestNumber($pdo) {
    $year = date('Y');
    $stmt = $pdo->prepare("SELECT request_number FROM lab_requests WHERE request_number LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute(["PRO-{$year}-%"]);
    $lastRequest = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($lastRequest) {
        $lastNumber = intval(substr($lastRequest['request_number'], -4));
        $newNumber = str_pad($lastNumber + 1, 4, '0', STR_PAD_LEFT);
    } else {
        $newNumber = '0001';
    }
    
    return "PRO-{$year}-{$newNumber}";
}

// دالة إضافة مختبرات افتراضية
function insertDefaultLabs($pdo) {
    $defaultLabs = [
        [
            'lab_code' => 'LAB-001',
            'lab_name' => 'Elite Dental Lab',
            'lab_name_ar' => 'مختبر إيليت لطب الأسنان',
            'lab_type' => 'DENTAL',
            'contact_person' => 'أحمد محمد',
            'phone' => '+905551234567',
            'mobile' => '+905551234568',
            'email' => 'info@elitedental.com',
            'address' => 'إسطنبول، تركيا',
            'city' => 'إسطنبول',
            'country' => 'تركيا',
            'specialization' => 'تيجان وجسور',
            'turnaround_time' => 7,
            'quality_rating' => 4.5,
            'delivery_speed_rating' => 4.2,
            'credit_limit' => 5000,
            'is_approved' => 1,
            'is_active' => 1
        ],
        [
            'lab_code' => 'LAB-002',
            'lab_name' => 'Perfect Crown Lab',
            'lab_name_ar' => 'مختبر التيجان المثالية',
            'lab_type' => 'PROSTHETIC',
            'contact_person' => 'محمد علي',
            'phone' => '+905551234569',
            'mobile' => '+905551234570',
            'email' => 'info@perfectcrown.com',
            'address' => 'أنقرة، تركيا',
            'city' => 'أنقرة',
            'country' => 'تركيا',
            'specialization' => 'تيجان زركون',
            'turnaround_time' => 5,
            'quality_rating' => 4.8,
            'delivery_speed_rating' => 4.5,
            'credit_limit' => 8000,
            'is_approved' => 1,
            'is_active' => 1
        ],
        [
            'lab_code' => 'LAB-003',
            'lab_name' => 'Denture Pro Lab',
            'lab_name_ar' => 'مختبر الأطقم الاحترافية',
            'lab_type' => 'PROSTHETIC',
            'contact_person' => 'سارة خالد',
            'phone' => '+905551234571',
            'mobile' => '+905551234572',
            'email' => 'info@denturepro.com',
            'address' => 'إزمير، تركيا',
            'city' => 'إزمير',
            'country' => 'تركيا',
            'specialization' => 'أطقم أسنان',
            'turnaround_time' => 10,
            'quality_rating' => 4.2,
            'delivery_speed_rating' => 4.0,
            'credit_limit' => 3000,
            'is_approved' => 1,
            'is_active' => 1
        ]
    ];
    
    $stmt = $pdo->prepare("
        INSERT INTO laboratories (
            lab_code, lab_name, lab_name_ar, lab_type, contact_person,
            phone, mobile, email, address, city, country, specialization,
            turnaround_time, quality_rating, delivery_speed_rating,
            credit_limit, is_approved, is_active, created_by
        ) VALUES (
            :lab_code, :lab_name, :lab_name_ar, :lab_type, :contact_person,
            :phone, :mobile, :email, :address, :city, :country, :specialization,
            :turnaround_time, :quality_rating, :delivery_speed_rating,
            :credit_limit, :is_approved, :is_active, :created_by
        )
    ");
    
    foreach ($defaultLabs as $lab) {
        try {
            $stmt->execute([
                ':lab_code' => $lab['lab_code'],
                ':lab_name' => $lab['lab_name'],
                ':lab_name_ar' => $lab['lab_name_ar'],
                ':lab_type' => $lab['lab_type'],
                ':contact_person' => $lab['contact_person'],
                ':phone' => $lab['phone'],
                ':mobile' => $lab['mobile'],
                ':email' => $lab['email'],
                ':address' => $lab['address'],
                ':city' => $lab['city'],
                ':country' => $lab['country'],
                ':specialization' => $lab['specialization'],
                ':turnaround_time' => $lab['turnaround_time'],
                ':quality_rating' => $lab['quality_rating'],
                ':delivery_speed_rating' => $lab['delivery_speed_rating'],
                ':credit_limit' => $lab['credit_limit'],
                ':is_approved' => $lab['is_approved'],
                ':is_active' => $lab['is_active'],
                ':created_by' => 1
            ]);
        } catch (PDOException $e) {
            error_log("Error inserting default lab: " . $e->getMessage());
        }
    }
}

// =====================================================
// بدء العرض
// =====================================================

$action = $_GET['action'] ?? 'list';
$prostheticId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$labId = isset($_GET['lab_id']) ? (int)$_GET['lab_id'] : 0;

// تضمين الهيدر
include '../../includes/header.php';

// عرض المحتوى
$activeTab = $_GET['tab'] ?? 'requests';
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
                ?>
                
                <div class="page-header fade-in-up">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
                        <div>
                            <h2><i class="fas fa-crown me-2"></i>التركيبات</h2>
                            <p class="mb-0 small">إدارة طلبات ومتابعة التركيبات</p>
                        </div>
                        <div class="d-flex gap-2">
                            <?php if ($activeTab === 'requests' && hasPermission('prosthetics', 'allow_add')): ?>
                            <a href="prosthetics.php?tab=requests&action=add_request" class="btn btn-light"><i class="fas fa-plus me-2"></i>طلب تركيبة</a>
                            <?php elseif ($activeTab === 'labs' && hasPermission('prosthetics', 'allow_add')): ?>
                            <a href="prosthetics.php?tab=labs&action=add_lab" class="btn btn-light"><i class="fas fa-plus me-2"></i>مختبر جديد</a>
                            <?php elseif ($activeTab === 'work_types' && hasPermission('prosthetics', 'allow_add')): ?>
                            <a href="prosthetics.php?tab=work_types&action=add_work_type" class="btn btn-light"><i class="fas fa-plus me-2"></i>نوع جديد</a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                
                <!-- تبويبات الصفحة -->
                <ul class="nav nav-tabs mb-4">
                    <li class="nav-item">
                        <a class="nav-link <?php echo $activeTab == 'requests' ? 'active' : ''; ?>" href="prosthetics.php?tab=requests">
                            <i class="fas fa-crown ms-2"></i>طلبات التركيبات
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?php echo $activeTab == 'labs' ? 'active' : ''; ?>" href="prosthetics.php?tab=labs">
                            <i class="fas fa-industry ms-2"></i>مختبرات التركيبات
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?php echo $activeTab == 'work_types' ? 'active' : ''; ?>" href="prosthetics.php?tab=work_types">
                            <i class="fas fa-cogs ms-2"></i>أنواع التركيبات
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?php echo $activeTab == 'appointments' ? 'active' : ''; ?>" href="prosthetics.php?tab=appointments">
                            <i class="fas fa-calendar-alt ms-2"></i>مواعيد التركيبات
                        </a>
                    </li>
                </ul>
                
                <?php
                // تضمين دوال العرض
                require_once 'prosthetics_functions.php';
                
                // عرض المحتوى حسب التبويب والإجراء
                if ($action == 'add_request' && $activeTab == 'requests') {
                    showAddProstheticRequestForm($pdo);
                } elseif ($action == 'edit_request' && $activeTab == 'requests') {
                    showEditProstheticRequestForm($pdo, $prostheticId);
                } elseif ($action == 'view_request' && $activeTab == 'requests') {
                    showProstheticRequestDetails($pdo, $prostheticId);
                } elseif ($action == 'add_lab' && $activeTab == 'labs') {
                    showAddProstheticLabForm($pdo);
                } elseif ($action == 'edit_lab' && $activeTab == 'labs') {
                    showEditProstheticLabForm($pdo, $labId);
                } elseif ($action == 'view_lab' && $activeTab == 'labs') {
                    showProstheticLabDetails($pdo, $labId);
                } elseif ($action == 'add_work_type' && $activeTab == 'work_types') {
                    showAddProstheticWorkTypeForm($pdo);
                } elseif ($action == 'edit_work_type' && $activeTab == 'work_types') {
                    showEditProstheticWorkTypeForm($pdo, isset($_GET['work_id']) ? (int)$_GET['work_id'] : 0);
                } elseif ($activeTab == 'requests') {
                    showProstheticRequestsList($pdo);
                } elseif ($activeTab == 'labs') {
                    showProstheticLabsList($pdo);
                } elseif ($activeTab == 'work_types') {
                    showProstheticWorkTypesList($pdo);
                } elseif ($activeTab == 'appointments') {
                    showProstheticAppointmentsList($pdo);
                }
                ?>
            </div>
        </div>
    </div>
</div>




<script>
function confirmDelete(itemName) {
    return confirm('هل أنت متأكد من حذف "' + itemName + '"؟');
}

function updateRequestStatus(requestId, status) {
    if (confirm('هل أنت متأكد من تغيير حالة هذا الطلب؟')) {
        document.getElementById('status_form_' + requestId).submit();
    }
}

function showToothSelector() {
    var modal = new bootstrap.Modal(document.getElementById('toothSelectorModal'));
    modal.show();
}

function selectTooth(toothNumber) {
    var input = document.getElementById('tooth_numbers');
    if (input) {
        var currentValue = input.value;
        if (currentValue) {
            input.value = currentValue + ', ' + toothNumber;
        } else {
            input.value = toothNumber;
        }
    }
}

function calculateTotal() {
    var costEstimate = parseFloat(document.getElementById('cost_estimate').value) || 0;
    var finalCost = parseFloat(document.getElementById('final_cost').value) || 0;
    var sellingPrice = parseFloat(document.getElementById('selling_price').value) || 0;
    
    document.getElementById('profit_margin').value = sellingPrice - costEstimate;
}

// AJAX functions
function loadPatientInfo(patientId) {
    $.ajax({
        url: 'prosthetics_ajax.php?action=get_patient_info&patient_id=' + patientId,
        type: 'GET',
        dataType: 'json',
        success: function(response) {
            if (response.success) {
                $('#patient_phone').val(response.data.phone);
            }
        }
    });
}

function loadLabInfo(labId) {
    $.ajax({
        url: 'prosthetics_ajax.php?action=get_lab_info&lab_id=' + labId,
        type: 'GET',
        dataType: 'json',
        success: function(response) {
            if (response.success) {
                $('#lab_contact').val(response.data.contact_person);
                $('#lab_phone').val(response.data.phone);
            }
        }
    });
}

function checkAvailability(doctorId, date, time) {
    $.ajax({
        url: 'prosthetics_ajax.php?action=check_availability',
        type: 'GET',
        data: {doctor_id: doctorId, date: date, time: time},
        dataType: 'json',
        success: function(response) {
            if (response.available) {
                $('#availability_status').html('<span class="text-success">متاح</span>');
            } else {
                $('#availability_status').html('<span class="text-danger">غير متاح</span>');
            }
        }
    });
}
</script>

<?php
include '../../includes/footer.php';
?>