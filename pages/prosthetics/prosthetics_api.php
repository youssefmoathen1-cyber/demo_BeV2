<?php
// pages/prosthetics/prosthetics_api.php
require_once '../../config/config.php';

header('Content-Type: application/json');

// التحقق من الجلسة — نفس حماية بقية صفحات النظام (لا وصول بدون تسجيل دخول)
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'غير مصرح — يجب تسجيل الدخول']);
    exit;
}

// التحقق من صلاحية الوصول للموديول
if (!hasPermission('prosthetics', 'allow_view')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية']);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'];
$endpoint = $_GET['endpoint'] ?? '';

try {
    switch ($method) {
        case 'GET':
            handleGetRequest($pdo, $endpoint);
            break;
        case 'POST':
            if (!hasPermission('prosthetics', 'allow_add')) { http_response_code(403); echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية الإضافة']); exit; }
            handlePostRequest($pdo, $endpoint);
            break;
        case 'PUT':
            if (!hasPermission('prosthetics', 'allow_edit')) { http_response_code(403); echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية التعديل']); exit; }
            handlePutRequest($pdo, $endpoint);
            break;
        case 'DELETE':
            if (!hasPermission('prosthetics', 'allow_delete')) { http_response_code(403); echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية الحذف']); exit; }
            handleDeleteRequest($pdo, $endpoint);
            break;
        default:
            echo json_encode(['success' => false, 'message' => 'طريقة غير مدعومة']);
            break;
    }
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => 'System error']);
}

function handleGetRequest($pdo, $endpoint) {
    switch ($endpoint) {
        case 'requests':
            $id = $_GET['id'] ?? null;
            if ($id) {
                $stmt = $pdo->prepare("
                    SELECT lr.*, p.first_name, p.last_name, p.patient_number,
                           CONCAT(d.first_name, ' ', d.last_name) as doctor_name,
                           lab.lab_name_ar, st.type_name_ar
                    FROM lab_requests lr
                    LEFT JOIN patients p ON lr.patient_id = p.id
                    LEFT JOIN employees d ON lr.doctor_id = d.id
                    LEFT JOIN laboratories lab ON lr.lab_id = lab.id
                    LEFT JOIN lab_service_types st ON lr.service_type_id = st.id
                    WHERE lr.id = ? AND lr.request_type = 'PROSTHETIC'
                ");
                $stmt->execute([$id]);
                $request = $stmt->fetch(PDO::FETCH_ASSOC);
                echo json_encode(['success' => true, 'data' => $request]);
            } else {
                $stmt = $pdo->query("
                    SELECT lr.*, p.first_name, p.last_name, p.patient_number,
                           CONCAT(d.first_name, ' ', d.last_name) as doctor_name,
                           lab.lab_name_ar
                    FROM lab_requests lr
                    LEFT JOIN patients p ON lr.patient_id = p.id
                    LEFT JOIN employees d ON lr.doctor_id = d.id
                    LEFT JOIN laboratories lab ON lr.lab_id = lab.id
                    WHERE lr.request_type = 'PROSTHETIC'
                    ORDER BY lr.created_at DESC
                    LIMIT 100
                ");
                $requests = $stmt->fetchAll(PDO::FETCH_ASSOC);
                echo json_encode(['success' => true, 'data' => $requests]);
            }
            break;
            
        case 'labs':
            $labs = getProstheticLabsList($pdo);
            echo json_encode(['success' => true, 'data' => $labs]);
            break;
            
        case 'work_types':
            $workTypes = getProstheticWorkTypes($pdo);
            echo json_encode(['success' => true, 'data' => $workTypes]);
            break;
            
        case 'stats':
            $stats = getProstheticStats($pdo);
            echo json_encode(['success' => true, 'data' => $stats]);
            break;
            
        default:
            echo json_encode(['success' => false, 'message' => 'نقطة نهاية غير معروفة']);
            break;
    }
}

function handlePostRequest($pdo, $endpoint) {
    $data = json_decode(file_get_contents('php://input'), true);
    
    switch ($endpoint) {
        case 'request':
            $requestNumber = generateProstheticRequestNumber($pdo);
            $stmt = $pdo->prepare("
                INSERT INTO lab_requests (
                    request_number, request_type, patient_id, doctor_id, lab_id, service_type_id,
                    tooth_numbers, shade, material, priority, cost_estimate, required_date,
                    work_description, work_description_ar, specifications, instructions, status, created_by
                ) VALUES (?, 'PROSTHETIC', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, '', ?, ?, ?, 'REQUESTED', ?)
            ");
            $stmt->execute([
                $requestNumber,
                $data['patient_id'],
                $data['doctor_id'],
                $data['lab_id'],
                $data['service_type_id'],
                $data['tooth_numbers'] ?? null,
                $data['shade'] ?? null,
                $data['material'] ?? null,
                $data['priority'] ?? 'NORMAL',
                $data['cost_estimate'] ?? 0,
                $data['required_date'] ?? null,
                $data['work_description_ar'] ?? '',
                $data['specifications'] ?? '',
                $data['instructions'] ?? '',
                $_SESSION['user_id']
            ]);
            
            echo json_encode(['success' => true, 'message' => 'تم إضافة الطلب بنجاح', 'id' => $pdo->lastInsertId()]);
            break;
            
        case 'lab':
            // توليد رمز المختبر
            $stmt = $pdo->query("SELECT MAX(id) as max_id FROM laboratories");
            $maxId = $stmt->fetch(PDO::FETCH_ASSOC)['max_id'] ?? 0;
            $labCode = 'LAB-' . str_pad($maxId + 1, 4, '0', STR_PAD_LEFT);
            
            $stmt = $pdo->prepare("
                INSERT INTO laboratories (
                    lab_code, lab_name, lab_name_ar, lab_type, contact_person,
                    phone, mobile, email, address, city, country, specialization,
                    turnaround_time, quality_rating, delivery_speed_rating,
                    credit_limit, is_approved, is_active, created_by
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([
                $labCode,
                $data['lab_name'],
                $data['lab_name_ar'],
                $data['lab_type'] ?? 'DENTAL',
                $data['contact_person'] ?? null,
                $data['phone'] ?? null,
                $data['mobile'] ?? null,
                $data['email'] ?? null,
                $data['address'] ?? null,
                $data['city'] ?? null,
                $data['country'] ?? 'تركيا',
                $data['specialization'] ?? null,
                $data['turnaround_time'] ?? null,
                $data['quality_rating'] ?? 0,
                $data['delivery_speed_rating'] ?? 0,
                $data['credit_limit'] ?? 0,
                $data['is_approved'] ?? 0,
                $data['is_active'] ?? 1,
                $_SESSION['user_id']
            ]);
            
            echo json_encode(['success' => true, 'message' => 'تم إضافة المختبر بنجاح', 'id' => $pdo->lastInsertId()]);
            break;
            
        default:
            echo json_encode(['success' => false, 'message' => 'نقطة نهاية غير معروفة']);
            break;
    }
}

function handlePutRequest($pdo, $endpoint) {
    $data = json_decode(file_get_contents('php://input'), true);
    
    switch ($endpoint) {
        case 'request':
            $stmt = $pdo->prepare("
                UPDATE lab_requests SET
                    lab_id = ?,
                    service_type_id = ?,
                    tooth_numbers = ?,
                    shade = ?,
                    material = ?,
                    priority = ?,
                    cost_estimate = ?,
                    final_cost = ?,
                    selling_price = ?,
                    required_date = ?,
                    work_description_ar = ?,
                    specifications = ?,
                    instructions = ?,
                    is_billed_to_patient = ?,
                    is_paid_to_lab = ?
                WHERE id = ? AND request_type = 'PROSTHETIC'
            ");
            $stmt->execute([
                $data['lab_id'],
                $data['service_type_id'],
                $data['tooth_numbers'] ?? null,
                $data['shade'] ?? null,
                $data['material'] ?? null,
                $data['priority'] ?? 'NORMAL',
                $data['cost_estimate'] ?? 0,
                $data['final_cost'] ?? 0,
                $data['selling_price'] ?? 0,
                $data['required_date'] ?? null,
                $data['work_description_ar'] ?? '',
                $data['specifications'] ?? '',
                $data['instructions'] ?? '',
                $data['is_billed_to_patient'] ?? 0,
                $data['is_paid_to_lab'] ?? 0,
                $data['id']
            ]);
            
            echo json_encode(['success' => true, 'message' => 'تم تحديث الطلب بنجاح']);
            break;
            
        default:
            echo json_encode(['success' => false, 'message' => 'نقطة نهاية غير معروفة']);
            break;
    }
}

function handleDeleteRequest($pdo, $endpoint) {
    $data = json_decode(file_get_contents('php://input'), true);
    
    switch ($endpoint) {
        case 'request':
            $stmt = $pdo->prepare("UPDATE lab_requests SET status = 'CANCELLED' WHERE id = ?");
            $stmt->execute([$data['id']]);
            echo json_encode(['success' => true, 'message' => 'تم إلغاء الطلب بنجاح']);
            break;
            
        default:
            echo json_encode(['success' => false, 'message' => 'نقطة نهاية غير معروفة']);
            break;
    }
}
?>