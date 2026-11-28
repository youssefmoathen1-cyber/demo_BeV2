<?php
// pages/invoices/get_patient_info.php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

$patient_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($patient_id <= 0) {
    jsonResponse(['success' => false, 'message' => 'معرف المريض غير صالح']);
    exit;
}

try {
    $stmt = $pdo->prepare("
        SELECT id, first_name, father_name, last_name, patient_number, phone, email, address
        FROM patients
        WHERE id = ? AND status = 'ACTIVE' AND deleted_at IS NULL
    ");
    $stmt->execute([$patient_id]);
    $patient = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($patient) {
        jsonResponse([
            'success' => true,
            'data' => $patient
        ]);
    } else {
        jsonResponse(['success' => false, 'message' => 'المريض غير موجود']);
    }
    
} catch (PDOException $e) {
    error_log("Error getting patient info: " . $e->getMessage());
    jsonResponse(['success' => false, 'message' => 'حدث خطأ في جلب البيانات']);
}
?>