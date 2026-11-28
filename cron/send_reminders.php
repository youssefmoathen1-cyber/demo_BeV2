<?php
/**
 * إرسال تذكيرات المواعيد عبر تلغرام
 * 
 * التشغيل اليدوي:
 *   php cron/send_reminders.php
 * 
 * التشغيل عبر المتصفح:
 *   index.php?url=cron/send_reminders&key=WrR_MeDiCaL_SeCrEt_KeY_2024
 * 
 * التشغيل الآلي (cron job) - كل 6 ساعات:
 *   0 * /6 * * * php /path/to/cron/send_reminders.php
 */

define('CRON_SECRET_KEY', 'WrR_MeDiCaL_SeCrEt_KeY_2024');

if (php_sapi_name() !== 'cli') {
    $providedKey = $_GET['key'] ?? '';
    if ($providedKey !== CRON_SECRET_KEY) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['status' => 'error', 'message' => 'غير مصرح بالوصول'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
}

require_once __DIR__ . '/../core/autoload.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../includes/TelegramBot.php';

$logFile = __DIR__ . '/reminders_log.txt';

function writeLog($file, $message)
{
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL;
    file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}

try {
    $db = Database::getInstance();

    $reminderHours = TELEGRAM_REMINDER_DEFAULT_HOURS;
    $settingsRow = $db->fetch("SELECT SettingValue FROM Settings WHERE SettingKey = 'ReminderBeforeHours'");
    if ($settingsRow) $reminderHours = (int)$settingsRow['SettingValue'];

    $now = date('Y-m-d H:i:s');
    $upperBound = date('Y-m-d H:i:s', strtotime("+{$reminderHours} hours"));

    $appointments = $db->fetchAll(
        "SELECT a.AppointmentID, a.PatientID, a.AppointmentDateTime, a.Status,
                p.Name AS PatientName, p.Phone AS PatientPhone,
                d.Name AS DoctorName,
                dep.DeptNameAr AS DepartmentName,
                b.Name AS BranchName
         FROM Appointments a
         JOIN Patients p ON a.PatientID = p.PatientID
         LEFT JOIN Doctors d ON a.DoctorID = d.DoctorID
         LEFT JOIN Departments dep ON a.DepartmentID = dep.DeptID
         LEFT JOIN Branches b ON a.BranchID = b.BranchID
         WHERE a.Status IN ('محجوز', 'مؤكد')
           AND a.AppointmentDateTime > :now
           AND a.AppointmentDateTime <= :upper
         ORDER BY a.AppointmentDateTime ASC",
        ['now' => $now, 'upper' => $upperBound]
    );

    if (empty($appointments)) {
        writeLog($logFile, "لا توجد مواعيد تحتاج تذكير");
        $result = ['status' => 'success', 'message' => 'لا توجد تذكيرات', 'total' => 0, 'sent' => 0, 'failed' => 0];
        echo json_encode($result, JSON_UNESCAPED_UNICODE);
        exit;
    }

    $bot = new TelegramBot();
    $sent = 0;
    $failed = 0;
    $details = [];

    foreach ($appointments as $appt) {
        $chatId = $db->fetch(
            "SELECT TelegramChatID FROM Patients WHERE PatientID = :pid",
            ['pid' => $appt['PatientID']]
        )['TelegramChatID'] ?? null;

        $detail = [
            'appointment_id' => (int)$appt['AppointmentID'],
            'patient' => $appt['PatientName'],
            'time' => $appt['AppointmentDateTime'],
        ];

        if (!empty($chatId) && $bot->isEnabled()) {
            $res = $bot->sendAppointmentReminder($chatId, $appt);
            $detail['sent'] = $res['success'];
            if ($res['success']) $sent++; else $failed++;
            $detail['error'] = $res['error'] ?? null;
        } else {
            $detail['sent'] = false;
            $detail['reason'] = empty($chatId) ? 'لا يوجد معرف تلغرام' : 'البوت غير مفعل';
            $failed++;
        }

        $details[] = $detail;
    }

    $summary = "تمت معالجة " . count($appointments) . " موعد - تم الإرسال: {$sent} - فشل: {$failed}";
    writeLog($logFile, $summary);

    echo json_encode([
        'status' => 'success',
        'message' => $summary,
        'total' => count($appointments),
        'sent' => $sent,
        'failed' => $failed,
        'details' => $details,
    ], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    writeLog($logFile, 'خطأ: ' . $e->getMessage());
    $result = ['status' => 'error', 'message' => $e->getMessage()];
    echo json_encode($result, JSON_UNESCAPED_UNICODE);
    error_log('send_reminders error: ' . $e->getMessage());
}
