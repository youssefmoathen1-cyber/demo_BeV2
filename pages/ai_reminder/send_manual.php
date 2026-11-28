<?php
error_reporting(0);
ini_set('display_errors', 0);
require_once __DIR__ . '/../../config/config.php';


if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['user_id'])) { header('Location: ../../auth/login.php'); exit; }

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_POST['employee_id']) || empty($_POST['date'])) {
    echo json_encode(['success' => false, 'message' => 'بيانات غير كاملة']);
    exit;
}

$employeeId = (int)$_POST['employee_id'];
$date = $_POST['date'];

try {
    // جلب بيانات الموظف
    $stmt = $pdo->prepare("SELECT id, first_name, last_name, employee_type, telegram_chat_id, department_id FROM employees WHERE id = ?");
    $stmt->execute([$employeeId]);
    $employee = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$employee || empty($employee['telegram_chat_id'])) {
        echo json_encode(['success' => false, 'message' => 'الموظف غير موجود أو لا يوجد Chat ID']);
        exit;
    }

    // جلب مواعيد ذلك اليوم
    $sql = "
        SELECT a.*,
               p.first_name as patient_first_name, p.last_name as patient_last_name,
               p.phone as patient_phone, p.mobile as patient_mobile,
               p.gender as patient_gender,
               d.department_name,
               s.service_name, s.service_name_ar
        FROM appointments a
        JOIN patients p ON a.patient_id = p.id
        JOIN departments d ON a.department_id = d.id
        LEFT JOIN services s ON a.service_id = s.id
        WHERE a.doctor_id = ? AND a.appointment_date = ?
          AND a.status IN ('SCHEDULED', 'CONFIRMED')
          AND a.deleted_at IS NULL
        ORDER BY a.appointment_time
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$employeeId, $date]);
    $appointments = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // جلب إعدادات التذكيرات
    $config = include __DIR__ . '/config.php';
    require_once __DIR__ . '/telegram_api.php';
    require_once __DIR__ . '/message_templates.php';

    $messenger = new TelegramAPI($config['messaging']['telegram']['token']);
    $templates = new MessageTemplates($config['ai']);

    $employeeName = $employee['first_name'] . ' ' . $employee['last_name'];

    if ($employee['employee_type'] === 'DOCTOR') {
        $message = $templates->doctorReminder($employeeName, $appointments);
    } else {
        $message = $templates->technicianReminder($employeeName, $appointments);
    }

    $result = $messenger->sendMessage($employee['telegram_chat_id'], $message);

    if ($result['success']) {
        echo json_encode(['success' => true, 'message' => '✅ تم إرسال التذكير بنجاح']);
    } else {
        echo json_encode(['success' => false, 'message' => '❌ فشل الإرسال: ' . ($result['error'] ?? 'خطأ غير معروف')]);
    }

} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => '❌ خطأ: ' . $e->getMessage()]);
}
