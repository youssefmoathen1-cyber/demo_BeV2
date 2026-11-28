<?php
// Public access - skip auth check by using a custom bootstrap
define('APP_ROOT', dirname(__DIR__, 2));
if (!defined('PUBLIC_LANDING_PAGE')) {
    define('PUBLIC_LANDING_PAGE', true);
}
require_once APP_ROOT . '/config/database.php';
require_once APP_ROOT . '/includes/cache.php';
require_once APP_ROOT . '/includes/helpers.php';
require_once APP_ROOT . '/includes/functions.php';
require_once APP_ROOT . '/includes/whatsapp_notifier.php';
require_once APP_ROOT . '/config/security.php';

// Auto-detect BASE_URL (same logic as config/config.php)
if (!defined('BASE_URL')) {
    $scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
    $scriptLower = strtolower($scriptName);
    if (strpos($scriptLower, '/mmc/') === 0) {
        define('BASE_URL', '/MMC');
    } else {
        $docRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
        $appDir = APP_ROOT;
        if ($docRoot && strpos($appDir, $docRoot) === 0) {
            $relPath = str_replace('\\', '/', substr($appDir, strlen($docRoot)));
            define('BASE_URL', $relPath ?: '');
        } else {
            define('BASE_URL', '');
        }
    }
}

date_default_timezone_set('Asia/Damascus');
mb_internal_encoding('UTF-8');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function getPublicDepartments($pdo) {
    $stmt = $pdo->prepare("SELECT id, department_name, department_type, description FROM departments WHERE is_active = 1 ORDER BY department_name");
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function findOrCreatePatient($pdo, $data) {
    // لا مطابقة بالهاتف: يُنشأ سجل مريض جديد دائماً بالاسم المسجل،
    // ويتولى موظف الاستقبال مطابقة الاسم يدوياً من قائمة الانتظار
    $patientNumber = generatePatientNumber($pdo);
    $phone = $data['phone'];

    $stmt = $pdo->prepare("INSERT INTO patients (patient_number, first_name, father_name, last_name, phone, mobile, email, gender, date_of_birth, status, is_active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'ACTIVE', 1, NOW(), NOW())");
    $stmt->execute([$patientNumber, $data['first_name'], $data['father_name'] ?? '', $data['last_name'], $phone, $phone, $data['email'] ?? '', $data['gender'] ?? 'MALE', $data['dob'] ?? null]);
    $patientId = (int)$pdo->lastInsertId();

    logAudit($pdo, 'INSERT', 'patients', $patientId, null, [
        'patient_number' => $patientNumber,
        'first_name' => $data['first_name'],
        'last_name' => $data['last_name'],
        'phone' => $phone,
        'source' => 'patient_request',
    ]);
    return $patientId;
}

/**
 * تسجيل طلب حجز من المريض (العيادة + الشكاية) إلى قائمة الانتظار.
 * يعيد ['request_number' => int, 'patient_id' => int]
 */
function createWaitingRequest($pdo, $data) {
    // منع تكرار طلب WAITING لنفس الاسم الثلاثي ونفس العيادة (الهوية = الاسم الثلاثي، لا الهاتف)
    $parts = array_filter([
        trim((string)($data['first_name'] ?? '')),
        trim((string)($data['father_name'] ?? '')),
        trim((string)($data['last_name'] ?? '')),
    ], fn($v) => $v !== '');
    $fullName = implode(' ', $parts);
    $chk = $pdo->prepare("SELECT w.id, w.patient_id FROM appointment_waiting_list w JOIN patients p ON w.patient_id = p.id WHERE w.department_id = ? AND w.status = 'WAITING' AND CONCAT_WS(' ', TRIM(p.first_name), TRIM(COALESCE(p.father_name, '')), TRIM(p.last_name)) = ? ORDER BY w.id DESC LIMIT 1");
    $chk->execute([$data['department_id'], $fullName]);
    $existing = $chk->fetch(PDO::FETCH_ASSOC);
    if ($existing) {
        return ['request_number' => (int)$existing['id'], 'patient_id' => (int)$existing['patient_id'], 'existing' => true];
    }

    $patientId = (int)findOrCreatePatient($pdo, $data);

    $stmt = $pdo->prepare("INSERT INTO appointment_waiting_list (patient_id, department_id, doctor_id, service_id, status, notes, requested_by, created_at) VALUES (?, ?, NULL, NULL, 'WAITING', ?, NULL, NOW())");
    $stmt->execute([$patientId, $data['department_id'], $data['complaint'] ?? '']);
    $waitingId = (int)$pdo->lastInsertId();

    logAudit($pdo, 'INSERT', 'appointment_waiting_list', $waitingId, null, [
        'patient_id' => $patientId,
        'department_id' => $data['department_id'],
        'notes' => $data['complaint'] ?? '',
        'source' => 'patient_request',
    ]);

    return ['request_number' => $waitingId, 'patient_id' => $patientId, 'existing' => false];
}