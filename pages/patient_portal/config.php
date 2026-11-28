<?php
define('APP_ROOT', dirname(__DIR__, 2));
require_once APP_ROOT . '/config/database.php';
require_once APP_ROOT . '/includes/cache.php';
require_once APP_ROOT . '/includes/helpers.php';
require_once APP_ROOT . '/includes/functions.php';
require_once APP_ROOT . '/config/security.php';

$scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
if (strpos($scriptName, '/MMC/') === 0) {
    define('BASE_URL', '/MMC');
} elseif (strpos($scriptName, '/Final_BC/') === 0) {
    define('BASE_URL', '/Final_BC');
} elseif (strpos($scriptName, '/BC02/') === 0) {
    define('BASE_URL', '/BC02');
} else {
    define('BASE_URL', '');
}

date_default_timezone_set('Asia/Damascus');
mb_internal_encoding('UTF-8');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function isPatientLoggedIn() {
    return isset($_SESSION['patient_id']) && isset($_SESSION['portal_logged_in']) && $_SESSION['portal_logged_in'] === true;
}

function requirePatientLogin() {
    if (!isPatientLoggedIn()) {
        header('Location: ' . BASE_URL . '/pages/patient_portal/login.php');
        exit;
    }
}

function getPatientData($pdo, $patientId) {
    $stmt = $pdo->prepare("SELECT * FROM patients WHERE id = ? AND is_active = 1");
    $stmt->execute([$patientId]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

function getPatientAppointments($pdo, $patientId, $limit = 10) {
    $stmt = $pdo->prepare("SELECT a.*, e.first_name as doc_first, e.last_name as doc_last, e.specialization_ar, s.service_name_ar 
        FROM appointments a 
        LEFT JOIN employees e ON a.doctor_id = e.id 
        LEFT JOIN services s ON a.service_id = s.id 
        WHERE a.patient_id = ? AND a.deleted_at IS NULL 
        ORDER BY a.appointment_date DESC, a.appointment_time DESC 
        LIMIT ?");
    $stmt->execute([$patientId, $limit]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function getPatientVisits($pdo, $patientId, $limit = 10) {
    $stmt = $pdo->prepare("SELECT pv.*, e.first_name as doc_first, e.last_name as doc_last 
        FROM patient_visits pv 
        LEFT JOIN employees e ON pv.doctor_id = e.id 
        WHERE pv.patient_id = ? 
        ORDER BY pv.visit_date DESC 
        LIMIT ?");
    $stmt->execute([$patientId, $limit]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function getPatientInvoices($pdo, $patientId, $limit = 10) {
    $stmt = $pdo->prepare("SELECT i.* FROM invoices i WHERE i.patient_id = ? AND i.deleted_at IS NULL ORDER BY i.created_at DESC LIMIT ?");
    $stmt->execute([$patientId, $limit]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function getPatientPrescriptions($pdo, $patientId, $limit = 10) {
    $stmt = $pdo->prepare("SELECT p.*, e.first_name as doc_first, e.last_name as doc_last 
        FROM prescriptions p 
        LEFT JOIN employees e ON p.doctor_id = e.id 
        WHERE p.patient_id = ? 
        ORDER BY p.prescription_date DESC 
        LIMIT ?");
    $stmt->execute([$patientId, $limit]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function getPatientMedicalRecords($pdo, $patientId, $limit = 10) {
    $stmt = $pdo->prepare("SELECT mr.*, e.first_name as doc_first, e.last_name as doc_last 
        FROM medical_records mr 
        LEFT JOIN employees e ON mr.doctor_id = e.id 
        WHERE mr.patient_id = ? AND mr.deleted_at IS NULL 
        ORDER BY mr.record_date DESC 
        LIMIT ?");
    $stmt->execute([$patientId, $limit]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function getPortalAccount($pdo, $patientId) {
    $stmt = $pdo->prepare("SELECT * FROM patient_portal_accounts WHERE patient_id = ?");
    $stmt->execute([$patientId]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}