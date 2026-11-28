<?php
// pages/prosthetics/prosthetics_ajax.php
require_once '../../config/config.php';

header('Content-Type: application/json');

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'غير مصرح']);
    exit;
}

$action = $_GET['action'] ?? '';

try {
    switch ($action) {
        case 'get_patient_info':
            $patientId = (int)$_GET['patient_id'];
            $stmt = $pdo->prepare("SELECT id, first_name, last_name, patient_number, phone FROM patients WHERE id = ?");
            $stmt->execute([$patientId]);
            $patient = $stmt->fetch(PDO::FETCH_ASSOC);
            echo json_encode(['success' => true, 'data' => $patient]);
            break;
            
        case 'get_doctor_info':
            $doctorId = (int)$_GET['doctor_id'];
            $stmt = $pdo->prepare("SELECT id, first_name, last_name FROM employees WHERE id = ?");
            $stmt->execute([$doctorId]);
            $doctor = $stmt->fetch(PDO::FETCH_ASSOC);
            echo json_encode(['success' => true, 'data' => $doctor]);
            break;
            
        case 'get_lab_info':
            $labId = (int)$_GET['lab_id'];
            $stmt = $pdo->prepare("SELECT * FROM laboratories WHERE id = ?");
            $stmt->execute([$labId]);
            $lab = $stmt->fetch(PDO::FETCH_ASSOC);
            echo json_encode(['success' => true, 'data' => $lab]);
            break;
            
        case 'get_work_type_info':
            $workTypeId = (int)$_GET['work_type_id'];
            $stmt = $pdo->prepare("SELECT * FROM lab_service_types WHERE id = ?");
            $stmt->execute([$workTypeId]);
            $workType = $stmt->fetch(PDO::FETCH_ASSOC);
            echo json_encode(['success' => true, 'data' => $workType]);
            break;
            
        case 'check_availability':
            $doctorId = (int)$_GET['doctor_id'];
            $date = $_GET['date'];
            $time = $_GET['time'];
            
            $stmt = $pdo->prepare("
                SELECT COUNT(*) as count FROM appointments 
                WHERE doctor_id = ? AND appointment_date = ? AND appointment_time = ?
            ");
            $stmt->execute([$doctorId, $date, $time]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            
            echo json_encode(['success' => true, 'available' => $result['count'] == 0]);
            break;
            
        case 'update_request_status':
            if (!hasPermission('prosthetics', 'allow_edit')) {
                echo json_encode(['success' => false, 'message' => 'لا تملك الصلاحية']);
                exit;
            }
            
            $requestId = (int)$_POST['id'];
            $status = $_POST['status'];
            $notes = $_POST['notes'] ?? '';
            $userId = $_SESSION['user_id'];
            
            $pdo->beginTransaction();
            
            // تحديث حالة الطلب
            $stmt = $pdo->prepare("UPDATE lab_requests SET status = ? WHERE id = ?");
            $stmt->execute([$status, $requestId]);
            
            // تسجيل التغيير
            $historyStmt = $pdo->prepare("
                INSERT INTO lab_request_status_history (lab_request_id, status, notes, changed_by) 
                VALUES (?, ?, ?, ?)
            ");
            $historyStmt->execute([$requestId, $status, $notes, $userId]);
            
            $pdo->commit();
            
            echo json_encode(['success' => true, 'message' => 'تم تحديث الحالة بنجاح']);
            break;
            
        case 'get_requests_stats':
            $stats = getProstheticStats($pdo);
            echo json_encode(['success' => true, 'data' => $stats]);
            break;
            
        case 'get_labs_ranking':
            $stmt = $pdo->query("
                SELECT lab_name_ar, quality_rating, delivery_speed_rating, 
                       (SELECT COUNT(*) FROM lab_requests WHERE lab_id = laboratories.id AND request_type = 'PROSTHETIC') as requests_count
                FROM laboratories 
                WHERE lab_type IN ('DENTAL', 'PROSTHETIC') AND is_active = 1
                ORDER BY quality_rating DESC, delivery_speed_rating DESC
                LIMIT 10
            ");
            $labs = $stmt->fetchAll(PDO::FETCH_ASSOC);
            echo json_encode(['success' => true, 'data' => $labs]);
            break;
            
        default:
            echo json_encode(['success' => false, 'message' => 'إجراء غير معروف']);
            break;
    }
} catch (PDOException $e) {
    echo json_encode(['success' => false, 'message' => 'خطأ في قاعدة البيانات: ']);
}
?>