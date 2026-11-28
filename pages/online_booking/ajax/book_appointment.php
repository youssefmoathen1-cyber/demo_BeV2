<?php
require_once dirname(__DIR__) . '/config.php';
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'طلب غير صحيح'], JSON_UNESCAPED_UNICODE);
    exit;
}

$token = $_POST['csrf_token'] ?? '';
if (!isset($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
    echo json_encode(['success' => false, 'message' => 'فشل التحقق من صحة الطلب'], JSON_UNESCAPED_UNICODE);
    exit;
}

$data = [
    'first_name' => trim($_POST['first_name'] ?? ''),
    'father_name' => trim($_POST['father_name'] ?? ''),
    'last_name' => trim($_POST['last_name'] ?? ''),
    'phone' => trim($_POST['phone'] ?? ''),
    'email' => trim($_POST['email'] ?? ''),
    'gender' => $_POST['gender'] ?? 'MALE',
    'dob' => $_POST['dob'] ?? null,
    'notes' => trim($_POST['notes'] ?? ''),
    'doctor_id' => (int)($_POST['doctor_id'] ?? 0),
    'service_id' => (int)($_POST['service_id'] ?? 0),
    'appointment_date' => $_POST['appointment_date'] ?? '',
    'appointment_time' => $_POST['appointment_time'] ?? '',
];

if (empty($data['first_name']) || empty($data['last_name']) || empty($data['phone'])) {
    echo json_encode(['success' => false, 'message' => 'يرجى ملء الحقول الإلزامية'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (!$data['doctor_id'] || !$data['service_id'] || !$data['appointment_date'] || !$data['appointment_time']) {
    echo json_encode(['success' => false, 'message' => 'يرجى اختيار الطبيب والخدمة والموعد'], JSON_UNESCAPED_UNICODE);
    exit;
}

$existingSlots = getPublicSlots($pdo, $data['doctor_id'], $data['appointment_date'], $data['service_id']);
$slotStillAvailable = false;
foreach ($existingSlots as $s) {
    if ($s['time'] === $data['appointment_time']) { $slotStillAvailable = true; break; }
}
if (!$slotStillAvailable) {
    echo json_encode(['success' => false, 'message' => 'هذا الموعد غير متاح حالياً، يرجى اختيار وقت آخر'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $result = createOnlineAppointment($pdo, $data);

    $stmt = $pdo->prepare("SELECT first_name, last_name FROM employees WHERE id = ?");
    $stmt->execute([$data['doctor_id']]);
    $doc = $stmt->fetch(PDO::FETCH_ASSOC);

    echo json_encode([
        'success' => true,
        'message' => 'تم حجز الموعد بنجاح',
        'appointment_number' => $result['appointment_number'],
        'appointment_date' => $data['appointment_date'],
        'appointment_time' => $data['appointment_time'],
        'doctor_name' => 'د. ' . ($doc['first_name'] ?? '') . ' ' . ($doc['last_name'] ?? ''),
        'patient_id' => $result['patient_id'],
    ], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    error_log("Online booking error: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'حدث خطأ في النظام. يرجى المحاولة لاحقاً'], JSON_UNESCAPED_UNICODE);
}