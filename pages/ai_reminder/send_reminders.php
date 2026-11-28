<?php
if (defined('REMINDER_RUNNING')) return;
define('REMINDER_RUNNING', true);

$isWeb = PHP_SAPI !== 'cli';

// وضع التشغيل: all, doctors, patients, technicians, invoices
$mode = $_GET['mode'] ?? 'all';
if (isset($argv) && is_array($argv)) {
    foreach ($argv as $arg) {
        if (strpos($arg, '--mode=') === 0) {
            $mode = substr($arg, 7);
        }
    }
}

// Bootstrap لبيئة CLI - تجنب مشاكل الجلسة والـ headers في config.php
if (!$isWeb) {
    define('APP_ROOT', dirname(__DIR__, 2));
    require_once APP_ROOT . '/config/env.php';
    define('BASE_URL', '');
    $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];
    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        $pdo->exec("SET time_zone = '+03:00'");
    } catch (PDOException $e) {
        die("Database Connection Failed: " . $e->getMessage());
    }
    require_once APP_ROOT . '/includes/helpers.php';
    require_once APP_ROOT . '/includes/functions.php';
    require_once APP_ROOT . '/config/permissions.php';
} else {
    require_once __DIR__ . '/../../config/config.php';
}

require_once __DIR__ . '/telegram_api.php';
require_once __DIR__ . '/message_templates.php';

$config = require __DIR__ . '/config.php';
date_default_timezone_set($config['scheduling']['timezone']);

// حماية ويب: السماح فقط للمستخدمين المسجّلين (CLI غير مقيد)
if ($isWeb) {
    if (session_status() === PHP_SESSION_NONE) session_start();
    if (empty($_SESSION['user_id'])) {
        http_response_code(403);
        exit('Unauthorized');
    }
}

$logFile = __DIR__ . '/reminder_log.txt';
$logLines = [];

// Rotate log if >5MB
if (file_exists($logFile) && filesize($logFile) > 5 * 1024 * 1024) {
    rename($logFile, $logFile . '.' . date('Ymd-His') . '.bak');
}

function writeLog($msg) {
    global $logFile, $logLines, $isWeb;
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg;
    file_put_contents($logFile, $line . PHP_EOL, FILE_APPEND);
    $logLines[] = $line;
    if (!$isWeb) echo $line . PHP_EOL;
}

// Start output buffering for web
if ($isWeb) ob_start();

try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `reminder_logs` (
          `id` int NOT NULL AUTO_INCREMENT,
          `appointment_id` int DEFAULT NULL,
          `recipient_type` enum('DOCTOR','PATIENT','TECHNICIAN') NOT NULL,
          `recipient_name` varchar(200) NOT NULL,
          `recipient_phone` varchar(20) NOT NULL,
          `message` text NOT NULL,
          `status` enum('SENT','FAILED','PENDING') DEFAULT 'PENDING',
          `response` text,
          `sent_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
          `appointment_date` date DEFAULT NULL,
          `appointment_time` time DEFAULT NULL,
          PRIMARY KEY (`id`),
          KEY `idx_appointment` (`appointment_id`),
          KEY `idx_sent_at` (`sent_at`),
          KEY `idx_status` (`status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
    ");
} catch (Exception $e) {
    writeLog("⚠️ خطأ في إنشاء جدول التذكيرات: " . $e->getMessage());
}

// تحديث هيكل الجدول إن لزم
try {
    $pdo->exec("ALTER TABLE `reminder_logs` MODIFY COLUMN `recipient_type` enum('DOCTOR','PATIENT','TECHNICIAN') NOT NULL");
} catch (Exception $e) {}

$provider = $config['messaging']['provider'] ?? 'telegram';
$messenger = null;
if ($provider === 'telegram') {
    $messenger = new TelegramAPI($config['messaging']['telegram']['token'] ?? '');
}
$templates = new MessageTemplates($config['ai'], $pdo);

if (!$messenger || !$messenger->isConfigured()) {
    writeLog("⚠️ لم يتم إعداد أي مراسلة. يرجى ضبط التوكن في الإعدادات.");
    exit;
}

writeLog("=== بدء تشغيل التذكيرات (الوضع: {$mode}) ===");
try {
    runReminders($pdo, $config, $messenger, $templates, $mode);
} catch (Exception $e) {
    writeLog("⚠️ خطأ عام: " . $e->getMessage());
    error_log("Reminder System Error: " . $e->getMessage());
}
writeLog("=== انتهى التشغيل (الوضع: {$mode}) ===");

// Web output: render HTML results (skip if JSON mode requested by run_now.php)
if ($isWeb && !defined('REMINDER_RETURN_JSON')):
    $html = ob_get_clean();
    $total = count($logLines);
    $sent = 0; $fail = 0; $warn = 0;
    $logHtml = '';
    foreach ($logLines as $l) {
        $cls = (strpos($l, '✅') !== false || strpos($l, 'نجاح') !== false) ? 'success'
             : ((strpos($l, '❌') !== false || strpos($l, 'فشل') !== false) ? 'fail'
             : (strpos($l, '⚠️') !== false ? 'warn' : 'info'));
        if ($cls === 'success') $sent++;
        elseif ($cls === 'fail') $fail++;
        elseif ($cls === 'warn') $warn++;
        $logHtml .= '<div class="log-entry ' . $cls . '">' . htmlspecialchars($l) . '</div>';
    }
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>نتائج إرسال التذكيرات</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <style>
        body { background: var(--light); font-family: 'Segoe UI', system-ui, sans-serif; }
        .summary-card { border: none; border-radius: 16px; box-shadow: 0 2px 12px rgba(0,0,0,0.08); }
        .stat-icon { width: 48px; height: 48px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 24px; }
        .log-entry { padding: 6px 12px; border-radius: 8px; margin-bottom: 4px; font-size: 14px; font-family: 'Consolas', monospace; direction: ltr; text-align: left; }
        .log-entry.success { background: #d4edda; color: var(--success); }
        .log-entry.fail { background: #f8d7da; color: var(--danger); }
        .log-entry.warn { background: #fff3cd; color: var(--warning); }
        .log-entry.info { background: #e2e3f5; color: var(--dark); }
    </style>
</head>
<body>
    <?php include __DIR__ . '/../../includes/header.php'; ?>
    <div class="container py-4">
        <div class="text-center mb-4">
            <h4 class="fw-bold"><i class="bi bi-bell-fill text-primary"></i> نتائج إرسال التذكيرات</h4>
            <span class="system-badge disabled">الوضع: <?= htmlspecialchars($mode) ?></span>
            <a href="javascript:history.back()" class="btn btn-sm btn-light ms-2"><i class="bi bi-arrow-right"></i> رجوع</a>
        </div>
        <div class="row g-3 mb-4">
            <div class="col-3">
                <div class="summary-card card p-3 text-center">
                    <div class="stat-icon bg-primary bg-opacity-10 text-primary mx-auto mb-2"><i class="bi bi-list-ul"></i></div>
                    <div class="fs-3 fw-bold"><?= $total ?></div>
                    <div class="text-muted small">إجمالي</div>
                </div>
            </div>
            <div class="col-3">
                <div class="summary-card card p-3 text-center">
                    <div class="stat-icon bg-success bg-opacity-10 text-success mx-auto mb-2"><i class="bi bi-check-circle"></i></div>
                    <div class="fs-3 fw-bold text-success"><?= $sent ?></div>
                    <div class="text-muted small">تم الإرسال</div>
                </div>
            </div>
            <div class="col-3">
                <div class="summary-card card p-3 text-center">
                    <div class="stat-icon bg-danger bg-opacity-10 text-danger mx-auto mb-2"><i class="bi bi-x-circle"></i></div>
                    <div class="fs-3 fw-bold text-danger"><?= $fail ?></div>
                    <div class="text-muted small">فشل</div>
                </div>
            </div>
            <div class="col-3">
                <div class="summary-card card p-3 text-center">
                    <div class="stat-icon bg-warning bg-opacity-10 text-warning mx-auto mb-2"><i class="bi bi-exclamation-triangle"></i></div>
                    <div class="fs-3 fw-bold text-warning"><?= $warn ?></div>
                    <div class="text-muted small">تحذيرات</div>
                </div>
            </div>
        </div>
        <div class="summary-card card">
            <div class="card-header bg-white d-flex justify-content-between align-items-center py-3">
                <span class="fw-bold"><i class="bi bi-list-ul"></i> سجل التشغيل</span>
                <button class="btn btn-sm btn-light" onclick="location.reload()"><i class="bi bi-arrow-clockwise"></i> إعادة التشغيل</button>
            </div>
            <div class="card-body p-3" style="max-height:500px;overflow-y:auto;" id="logContainer">
                <?= $logHtml ?>
            </div>
        </div>
    </div>
    <script>
        const container = document.getElementById('logContainer');
        if (container) container.scrollTop = container.scrollHeight;
    </script>
</body>
</html>
<?php
    exit;
elseif ($isWeb && defined('REMINDER_RETURN_JSON')):
    // In JSON mode (called from run_now.php), just clean the buffer without output
    ob_get_clean();
    return;
endif;

if ($isWeb):
    include __DIR__ . '/../../includes/footer.php';
endif;

function getChatIdsByRole($pdo, $roleGroups) {
    // مصدر واحد لتصنيف المستلمين: role_key يُمرَّر عبر mmcRoleKeyGroup (غير حساس لحالة الحروف)
    $sql = "SELECT DISTINCT e.id, e.first_name, e.last_name, e.telegram_chat_id, e.employee_type,
            (SELECT r.role_key FROM users u JOIN roles r ON r.id = u.role_id
             WHERE (u.employee_id = e.id OR u.id = e.user_id) AND u.deleted_at IS NULL AND u.is_active = 1
             ORDER BY u.id DESC LIMIT 1) as role_key
            FROM employees e
            WHERE e.telegram_chat_id IS NOT NULL AND e.telegram_chat_id != ''
              AND e.employment_status = 'ACTIVE'
              AND EXISTS (SELECT 1 FROM users u
                          WHERE (u.employee_id = e.id OR u.id = e.user_id)
                            AND u.is_active = 1 AND u.deleted_at IS NULL)";
    $stmt = $pdo->query($sql);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    return array_values(array_filter($rows, static function ($row) use ($roleGroups) {
        return in_array(mmcRoleKeyGroup($row['role_key']), $roleGroups, true);
    }));
}

function getVisitDoctorChatId($pdo, $doctorId) {
    $stmt = $pdo->prepare("SELECT id, first_name, last_name, telegram_chat_id FROM employees WHERE id = ? AND telegram_chat_id IS NOT NULL AND telegram_chat_id != ''");
    $stmt->execute([$doctorId]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

function getEmployeesWithChatId($pdo) {
    $stmt = $pdo->prepare("SELECT id, first_name, last_name, telegram_chat_id, employee_type FROM employees WHERE telegram_chat_id IS NOT NULL AND telegram_chat_id != '' AND employment_status = 'ACTIVE'");
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function processInvoiceReminders($pdo, $messenger) {
    $sentCount = 0;
    $failCount = 0;
    
    $reminders = $pdo->prepare("
        SELECT vr.*, pv.doctor_id
        FROM visit_invoice_reminders vr
        JOIN patient_visits pv ON vr.visit_id = pv.id
        WHERE vr.is_resolved = 0
          AND vr.reminder_count < 3
          AND (vr.last_reminded_at IS NULL OR DATE(vr.last_reminded_at) < CURDATE())
    ");
    $reminders->execute();
    $rows = $reminders->fetchAll(PDO::FETCH_ASSOC);
    
    if (empty($rows)) {
        writeLog("لا توجد تذكيرات فواتير معلقة.");
        return ['sent' => 0, 'failed' => 0];
    }
    
    writeLog("--- إرسال تذكيرات الفواتير المعلقة ---");
    writeLog("تم العثور على " . count($rows) . " تذكير فاتورة.");
    
    $accountants = getChatIdsByRole($pdo, ['ACCOUNTANT']);
    $receptions = getChatIdsByRole($pdo, ['RECEPTIONIST']);
    $admins = getChatIdsByRole($pdo, ['ADMIN']);
    
    foreach ($rows as $row) {
        $visitNumber = $row['visit_number'];
        $patientName = $row['patient_name'];
        $visitId = $row['visit_id'];
        $doctorId = $row['doctor_id'];
        
        $message = "⚠️ *تذكير: زيارة مكتملة بدون فاتورة* ⚠️\n\n"
                 . "🔢 رقم الزيارة: {$visitNumber}\n"
                 . "👤 المريض: {$patientName}\n"
                 . "📅 التاريخ: " . date('Y-m-d') . "\n\n"
                 . "يرجى متابعة إنشاء الفاتورة في أقرب وقت.\n\n"
                 . "*" . getClinicDisplayName() . "* 🏥";
        
        // Send to visit doctor
        $doctor = getVisitDoctorChatId($pdo, $doctorId);
        $recipients = [];
        if ($doctor && !empty($doctor['telegram_chat_id'])) {
            $recipients[] = ['name' => 'د.' . $doctor['first_name'] . ' ' . $doctor['last_name'], 'chat_id' => $doctor['telegram_chat_id']];
        }
        foreach ($accountants as $acc) {
            $recipients[] = ['name' => $acc['first_name'] . ' ' . $acc['last_name'], 'chat_id' => $acc['telegram_chat_id']];
        }
        foreach ($receptions as $rec) {
            $recipients[] = ['name' => $rec['first_name'] . ' ' . $rec['last_name'], 'chat_id' => $rec['telegram_chat_id']];
        }
        foreach ($admins as $adm) {
            $recipients[] = ['name' => $adm['first_name'] . ' ' . $adm['last_name'], 'chat_id' => $adm['telegram_chat_id']];
        }
        
        $uniqueRecipients = [];
        foreach ($recipients as $r) {
            $key = $r['chat_id'];
            if (!isset($uniqueRecipients[$key])) {
                $uniqueRecipients[$key] = $r;
            }
        }
        
        foreach ($uniqueRecipients as $r) {
            $result = $messenger->sendMessage($r['chat_id'], $message);
            if ($result['success']) {
                writeLog("✅ تم إرسال تذكير فاتورة إلى " . $r['name']);
                $sentCount++;
            } else {
                writeLog("❌ فشل إرسال تذكير فاتورة إلى " . $r['name'] . ": " . ($result['error'] ?? ''));
                $failCount++;
            }
        }
        
        // Update reminder record
        $update = $pdo->prepare("UPDATE visit_invoice_reminders SET last_reminded_at = NOW(), reminder_count = reminder_count + 1 WHERE id = ?");
        $update->execute([$row['id']]);
    }
    
    return ['sent' => $sentCount, 'failed' => $failCount];
}

function getTomorrowAppointments($pdo) {
    $tomorrow = date('Y-m-d', strtotime('+1 day'));
    $sql = "
        SELECT a.*,
               p.first_name as patient_first_name, p.last_name as patient_last_name,
               p.phone as patient_phone, p.mobile as patient_mobile, p.telegram_chat_id as patient_chat_id,
               p.gender as patient_gender,
               e.first_name as doctor_first_name, e.last_name as doctor_last_name,
               e.phone as doctor_phone, e.mobile as doctor_mobile, e.telegram_chat_id as doctor_chat_id,
               e.employee_type,
               d.department_name,
               s.service_name, s.service_name_ar
        FROM appointments a
        JOIN patients p ON a.patient_id = p.id
        JOIN employees e ON a.doctor_id = e.id
        JOIN departments d ON a.department_id = d.id
        LEFT JOIN services s ON a.service_id = s.id
        WHERE a.appointment_date = ?
          AND a.status IN ('SCHEDULED', 'CONFIRMED')
          AND a.deleted_at IS NULL
        ORDER BY a.doctor_id, a.appointment_time
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$tomorrow]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function appointmentHasFlagColumn($pdo, $flagCol) {
    static $cache = [];
    if (array_key_exists($flagCol, $cache)) return $cache[$flagCol];
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointments' AND COLUMN_NAME = ?");
    $stmt->execute([$flagCol]);
    $cache[$flagCol] = (int)$stmt->fetchColumn() > 0;
    return $cache[$flagCol];
}

function getAppointmentsInWindow($pdo, $fromMin, $toMin, $flagCol) {
    $allowed = ['reminder_24h_sent', 'reminder_1h_sent'];
    if (!in_array($flagCol, $allowed, true)) $flagCol = 'reminder_24h_sent';
    $from = date('Y-m-d H:i:s', strtotime("+{$fromMin} minutes"));
    $to = date('Y-m-d H:i:s', strtotime("+{$toMin} minutes"));
    // إن لم تُنفَّذ الترحيلة بعد، نمنع التكرار عبر سجل التذكيرات بدل العمود
    if (appointmentHasFlagColumn($pdo, $flagCol)) {
        $flagCondition = "AND a.{$flagCol} = 0";
    } else {
        $flagCondition = "AND NOT EXISTS (SELECT 1 FROM reminder_logs rl
            WHERE rl.appointment_id = a.id AND rl.recipient_type = 'PATIENT'
              AND rl.status = 'SENT' AND DATE(rl.sent_at) = CURDATE())";
    }
    $sql = "
        SELECT a.*,
               p.first_name as patient_first_name, p.last_name as patient_last_name,
               p.phone as patient_phone, p.mobile as patient_mobile, p.telegram_chat_id as patient_chat_id,
               e.first_name as doctor_first_name, e.last_name as doctor_last_name,
               d.department_name
        FROM appointments a
        JOIN patients p ON a.patient_id = p.id
        JOIN employees e ON a.doctor_id = e.id
        JOIN departments d ON a.department_id = d.id
        WHERE a.appointment_datetime BETWEEN ? AND ?
          AND a.status IN ('SCHEDULED', 'CONFIRMED')
          AND a.deleted_at IS NULL
          {$flagCondition}
        ORDER BY a.appointment_datetime
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$from, $to]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function getTomorrowProstheticOrders($pdo) {
    $tomorrow = date('Y-m-d', strtotime('+1 day'));
    $sql = "
        SELECT lr.id, lr.request_number, lr.expected_delivery_date, lr.status,
               lr.work_description, lr.work_description_ar, lr.material,
               lr.service_type_id,
               p.first_name as patient_first_name, p.last_name as patient_last_name,
               p.phone as patient_phone,
               lst.service_type_name
        FROM lab_requests lr
        LEFT JOIN patients p ON lr.patient_id = p.id
        LEFT JOIN lab_service_types lst ON lr.service_type_id = lst.id
        WHERE lr.request_type = 'PROSTHETIC'
          AND (lr.expected_delivery_date = ?
             OR (lr.expected_delivery_date IS NULL AND lr.status IN ('IN_PROGRESS', 'SENT_TO_LAB')))
          AND lr.status NOT IN ('DELIVERED', 'CANCELLED', 'RETURNED')
          AND lr.deleted_at IS NULL
        ORDER BY lr.expected_delivery_date, lr.status
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$tomorrow]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function getTechniciansWithChatId($pdo) {
    $sql = "
        SELECT id, first_name, last_name, employee_number, telegram_chat_id
        FROM employees
        WHERE employee_type IN ('TECHNICIAN', 'LAB_TECH')
          AND telegram_chat_id IS NOT NULL
          AND telegram_chat_id != ''
          AND (employment_status = 'ACTIVE' OR employment_status IS NULL)
    ";
    $stmt = $pdo->query($sql);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function groupByDoctor($appointments) {
    $grouped = [];
    foreach ($appointments as $a) {
        $docId = $a['doctor_id'];
        if (!isset($grouped[$docId])) {
            $grouped[$docId] = [
                'doctor_name' => $a['doctor_first_name'] . ' ' . $a['doctor_last_name'],
                'doctor_chat_id' => $a['doctor_chat_id'],
                'appointments' => []
            ];
        }
        $grouped[$docId]['appointments'][] = $a;
    }
    return $grouped;
}

function getChatId($appointments, $field) {
    foreach ($appointments as $a) {
        if (!empty($a[$field])) return $a[$field];
    }
    return null;
}

function logReminder($pdo, $appointmentId, $type, $name, $recipientId, $message, $status, $response = null) {
    $sql = "INSERT INTO reminder_logs
            (appointment_id, recipient_type, recipient_name, recipient_phone, message, status, response, appointment_date, appointment_time)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$appointmentId, $type, $name, $recipientId, $message, $status, $response, null, null]);
}

function markReminderSent($pdo, $appointmentId) {
    $stmt = $pdo->prepare("UPDATE appointments SET reminder_sent = 1 WHERE id = ?");
    $stmt->execute([$appointmentId]);
}

function reminderAlreadySentToday($pdo, $appointmentId, $type) {
    $stmt = $pdo->prepare("SELECT 1 FROM reminder_logs
        WHERE appointment_id = ? AND recipient_type = ? AND status = 'SENT'
          AND DATE(sent_at) = CURDATE() LIMIT 1");
    $stmt->execute([$appointmentId, $type]);
    return $stmt->fetchColumn() !== false;
}

function runReminders($pdo, $config, $messenger, $templates, $mode = 'all') {
    if ($mode === 'patients') $mode = 'patients_24h';
    $sentCount = 0;
    $failCount = 0;

    // ========== 1. تذكيرات الموظفين (الأطباء + الآخرون) ==========
    if ($mode === 'all' || $mode === 'doctors' || $mode === 'staff') {
        $appointments = getTomorrowAppointments($pdo);
        writeLog("تم العثور على " . count($appointments) . " موعد ليوم غد");
        $grouped = !empty($appointments) ? groupByDoctor($appointments) : [];
        $tomorrow = date('Y-m-d', strtotime('+1 day'));

        if ($mode === 'staff') {
            // إرسال إشعار لكل موظف لديه Chat ID (حتى بدون مواعيد)
            $staff = getEmployeesWithChatId($pdo);
            writeLog("--- إرسال تذكيرات الموظفين (" . count($staff) . ") ---");
            foreach ($staff as $emp) {
                $empId = (int)$emp['id'];
                $chatId = $emp['telegram_chat_id'];
                $fullName = $emp['first_name'] . ' ' . $emp['last_name'];
                if (isset($grouped[$empId]) && !empty($grouped[$empId]['appointments'])) {
                    $message = $templates->doctorReminder($fullName, $grouped[$empId]['appointments']);
                } else {
                    $total = count($appointments);
                    if ($total > 0) {
                        $message = "📋 *تذكير يومي*\n\nأهلاً {$fullName}،\n\nلا توجد مواعيد مسندة إليك غداً ({$tomorrow}).\nإجمالي مواعيد الغد: *{$total}*.\n\n*" . getClinicDisplayName() . "* 🏥";
                    } else {
                        $message = "📋 *تذكير يومي*\n\nأهلاً {$fullName}،\n\nلا توجد مواعيد غداً.\n\n*" . getClinicDisplayName() . "* 🏥";
                    }
                }

                $result = $messenger->sendMessage($chatId, $message);
                $status = $result['success'] ? 'SENT' : 'FAILED';
                $responseStr = $result['success'] ? 'ok' : ($result['error'] ?? '');

                if ($result['success']) {
                    if (isset($grouped[$empId])) {
                        foreach ($grouped[$empId]['appointments'] as $a) {
                            logReminder($pdo, $a['id'], 'DOCTOR', $fullName, $chatId, $message, $status, $responseStr);
                            markReminderSent($pdo, $a['id']);
                        }
                    }
                    writeLog("✅ تم إرسال تذكير إلى " . $fullName);
                    $sentCount++;
                } else {
                    if (isset($grouped[$empId])) {
                        foreach ($grouped[$empId]['appointments'] as $a) {
                            logReminder($pdo, $a['id'], 'DOCTOR', $fullName, $chatId, $message, $status, $responseStr);
                        }
                    }
                    writeLog("❌ فشل إرسال تذكير إلى " . $fullName . ": " . ($result['error'] ?? ''));
                    $failCount++;
                }
            }
        } else {
            // doctors / all (سلوك سابق): فقط الأطباء الذين لديهم مواعيد
            writeLog("--- إرسال تذكيرات الأطباء ---");
            foreach ($grouped as $doctorId => $group) {
                $chatId = $group['doctor_chat_id'];
                if (empty($chatId)) {
                    writeLog("⚠️ د." . $group['doctor_name'] . " لا يوجد Chat ID. تخطي...");
                    continue;
                }

                $message = $templates->doctorReminder($group['doctor_name'], $group['appointments']);
                $result = $messenger->sendMessage($chatId, $message);

                $status = $result['success'] ? 'SENT' : 'FAILED';
                $responseStr = $result['success'] ? 'ok' : ($result['error'] ?? '');

                if ($result['success']) {
                    foreach ($group['appointments'] as $a) {
                        logReminder($pdo, $a['id'], 'DOCTOR', $group['doctor_name'], $chatId, $message, $status, $responseStr);
                        markReminderSent($pdo, $a['id']);
                    }
                    writeLog("✅ تم إرسال تذكير إلى د." . $group['doctor_name']);
                    $sentCount++;
                } else {
                    foreach ($group['appointments'] as $a) {
                        logReminder($pdo, $a['id'], 'DOCTOR', $group['doctor_name'], $chatId, $message, $status, $responseStr);
                    }
                    writeLog("❌ فشل إرسال تذكير إلى د." . $group['doctor_name'] . ": " . ($result['error'] ?? ''));
                    $failCount++;
                }
            }
            if (empty($appointments)) {
                writeLog("لا توجد مواعيد ليوم غد.");
            }
        }
    }

    // ========== 2. تذكيرات المرضى ==========
    if ($mode === 'all' || $mode === 'patients') {
        if (!isset($appointments)) {
            $appointments = getTomorrowAppointments($pdo);
        }

        if (!empty($appointments)) {
            writeLog("--- إرسال تذكيرات المرضى ---");
            foreach ($appointments as $a) {
                $patientName = $a['patient_first_name'] . ' ' . $a['patient_last_name'];
                $doctorName = $a['doctor_first_name'] . ' ' . $a['doctor_last_name'];
                $chatId = $a['patient_chat_id'];

                if (reminderAlreadySentToday($pdo, $a['id'], 'PATIENT')) {
                    writeLog("⏭ تخطي تذكير مكرر للمريض " . $patientName);
                    continue;
                }

                if (empty($chatId)) {
                    writeLog("⚠️ المريض " . $patientName . " لا يوجد Chat ID. تخطي...");
                    continue;
                }

                $message = $templates->patientReminder(
                    $patientName, $doctorName,
                    $a['appointment_date'], $a['appointment_time'],
                    $a['department_name'], $a['appointment_number']
                );
                $result = $messenger->sendMessage($chatId, $message);
                $status = $result['success'] ? 'SENT' : 'FAILED';
                $responseStr = $result['success'] ? 'ok' : ($result['error'] ?? '');
                logReminder($pdo, $a['id'], 'PATIENT', $patientName, $chatId, $message, $status, $responseStr);
                if ($result['success']) {
                    writeLog("✅ تم إرسال تذكير إلى " . $patientName);
                    $sentCount++;
                } else {
                    writeLog("❌ فشل إرسال تذكير إلى " . $patientName . ": " . ($result['error'] ?? ''));
                    $failCount++;
                }
            }
        } else {
            writeLog("لا توجد مواعيد ليوم غد.");
        }
    }

    // ========== 2b. تذكيرات المرضى (24h / 1h) ==========
    if ($mode === 'patients_24h' || $mode === 'patients_1h') {
        $is24 = ($mode === 'patients_24h');
        $fromMin = $is24 ? (23 * 60) : 50;
        $toMin   = $is24 ? (25 * 60) : 70;
        $flagCol = $is24 ? 'reminder_24h_sent' : 'reminder_1h_sent';
        $label   = $is24 ? '24 ساعة' : 'ساعة';
        $appts   = getAppointmentsInWindow($pdo, $fromMin, $toMin, $flagCol);
        writeLog("تم العثور على " . count($appts) . " موعد ({$label})");

        foreach ($appts as $a) {
            $patientName = $a['patient_first_name'] . ' ' . $a['patient_last_name'];
            $doctorName  = $a['doctor_first_name'] . ' ' . $a['doctor_last_name'];
            $chatId      = $a['patient_chat_id'];
            $phone       = !empty($a['patient_mobile']) ? $a['patient_mobile'] : $a['patient_phone'];
            $message     = $templates->patientReminder($patientName, $doctorName, $a['appointment_date'], $a['appointment_time'], $a['department_name'], $a['appointment_number']);

            $sent = false;
            if (!empty($chatId)) {
                $result = $messenger->sendMessage($chatId, $message);
                $sent   = $result['success'];
                $status = $sent ? 'SENT' : 'FAILED';
                $resp   = $sent ? 'ok' : ($result['error'] ?? '');
                logReminder($pdo, $a['id'], 'PATIENT', $patientName, $chatId, $message, $status, $resp);
            } elseif (!empty($phone)) {
                $stmtQ = $pdo->prepare("INSERT INTO whatsapp_queue (recipient_phone, message, status, appointment_id, notification_type) VALUES (?, ?, 'PENDING', ?, ?)");
                $stmtQ->execute([$phone, $message, $a['id'], $is24 ? 'APPOINTMENT_REMINDER_24H' : 'APPOINTMENT_REMINDER_1H']);
                $sent = true;
                writeLog(" queued WhatsApp for " . $patientName);
            } else {
                writeLog("⚠️ المريض " . $patientName . " لا يوجد Chat ID/هاتف. تخطي...");
                continue;
            }

            if ($sent) {
                if (appointmentHasFlagColumn($pdo, $flagCol)) {
                    $pdo->prepare("UPDATE appointments SET {$flagCol} = 1 WHERE id = ?")->execute([$a['id']]);
                }
                writeLog("✅ تذكير ({$label}) إلى " . $patientName);
                $sentCount++;
            } else {
                writeLog("❌ فشل تذكير ({$label}) إلى " . $patientName);
                $failCount++;
            }
        }
    }

    // ========== 3. تذكيرات الفنيين (طلبات التعويضات) ==========
    if ($mode === 'all' || $mode === 'technicians') {
        writeLog("--- إرسال تذكيرات الفنيين ---");
        $technicians = getTechniciansWithChatId($pdo);
        $orders = $technicians ? getTomorrowProstheticOrders($pdo) : [];

        if (empty($technicians)) {
            writeLog("لا يوجد فنيين مسجلين في نظام المراسلة.");
        } elseif (empty($orders)) {
            writeLog("لا توجد طلبات تعويضات قيد العمل.");
            foreach ($technicians as $tech) {
                $techName = $tech['first_name'] . ' ' . $tech['last_name'];
                $message = "👋 صباح الخير *{$techName}*،\n\nلا توجد طلبات تعويضات أو أعمال مخبرية ليوم غد.\nاستمتع بيومك 😊\n\n*" . getClinicDisplayName() . "* 🏥";
                $result = $messenger->sendMessage($tech['telegram_chat_id'], $message);
                if ($result['success']) {
                    writeLog("✅ تم إرسال إشعار إلى الفني " . $techName);
                    $sentCount++;
                } else {
                    writeLog("❌ فشل إرسال إشعار إلى الفني " . $techName);
                    $failCount++;
                }
            }
        } else {
            writeLog("تم العثور على " . count($orders) . " طلب تعويض قيد العمل");
            foreach ($technicians as $tech) {
                $techName = $tech['first_name'] . ' ' . $tech['last_name'];
                $message = $templates->technicianReminder($techName, $orders);
                $result = $messenger->sendMessage($tech['telegram_chat_id'], $message);
                if ($result['success']) {
                    writeLog("✅ تم إرسال تذكير إلى الفني " . $techName);
                    $sentCount++;
                } else {
                    writeLog("❌ فشل إرسال تذكير إلى الفني " . $techName);
                    $failCount++;
                }
            }
        }
    }

    // ========== 4. تذكيرات الفواتير المعلقة (زيارة بدون فاتورة) ==========
    if ($mode === 'all' || $mode === 'invoices') {
        writeLog("--- إرسال تذكيرات الفواتير المعلقة ---");
        $invResult = processInvoiceReminders($pdo, $messenger);
        $sentCount += $invResult['sent'];
        $failCount += $invResult['failed'];
    }

    writeLog("=== إجمالي التشغيل: نجاح {$sentCount} | فشل {$failCount} ===");
}
