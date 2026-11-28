<?php
/**
 * WhatsApp Notifier — shared helpers for the WhatsApp message queue.
 * Used by: online_booking (public request form), appointments (booking confirm),
 * process_whatsapp.php (batch sender).
 */

if (!defined('WA_API_VERSION')) {
    define('WA_API_VERSION', 'v26.0');
}

if (!function_exists('waGetSettings')) {
    function waGetSettings($pdo) {
        static $settings = null;
        if ($settings !== null) return $settings;
        $settings = ['token' => '', 'phone_number_id' => '', 'driver' => 'OFF', 'gateway_token' => '', 'number' => '', 'gateway_url' => 'http://127.0.0.1:3456', 'admin_chat_id' => ''];
        try {
            $stmt = $pdo->prepare("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('bot_whatsapp_token', 'bot_whatsapp_phone_id', 'bot_whatsapp_driver', 'bot_gateway_token', 'bot_whatsapp_number', 'bot_gateway_url', 'bot_telegram_admin_chat_id')");
            $stmt->execute();
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $key = $row['setting_key'];
                if ($key === 'bot_whatsapp_token') {
                    $settings['token'] = (string)$row['setting_value'];
                } elseif ($key === 'bot_whatsapp_phone_id') {
                    $settings['phone_number_id'] = (string)$row['setting_value'];
                } elseif ($key === 'bot_whatsapp_driver') {
                    $settings['driver'] = strtoupper((string)$row['setting_value']);
                } elseif ($key === 'bot_gateway_token') {
                    $settings['gateway_token'] = (string)$row['setting_value'];
                } elseif ($key === 'bot_whatsapp_number') {
                    $settings['number'] = (string)$row['setting_value'];
                } elseif ($key === 'bot_gateway_url') {
                    $settings['gateway_url'] = rtrim((string)$row['setting_value'], '/');
                } elseif ($key === 'bot_telegram_admin_chat_id') {
                    $settings['admin_chat_id'] = (string)$row['setting_value'];
                }
            }
        } catch (Exception $e) {
            error_log("WhatsApp settings error: " . $e->getMessage());
        }
        return $settings;
    }
}

if (!function_exists('waNormalizePhone')) {
    function waNormalizePhone($phone) {
        $digits = preg_replace('/[^0-9]/', '', (string)$phone);
        if ($digits === '') return '';
        if (strpos($digits, '00') === 0) $digits = substr($digits, 2);
        if (strpos($digits, '963') === 0) return $digits;
        if (strlen($digits) === 10 && $digits[0] === '0') return '963' . substr($digits, 1);
        if (strlen($digits) === 9 && $digits[0] === '9') return '963' . $digits;
        return $digits;
    }
}

if (!function_exists('waValidPhone')) {
    function waValidPhone($phone) {
        $p = waNormalizePhone($phone);
        return $p !== '' && preg_match('/^[1-9]\d{7,14}$/', $p);
    }
}

if (!function_exists('enqueueWhatsApp')) {
    function enqueueWhatsApp($pdo, $phone, $message, $type = 'APPOINTMENT_REQUEST', $appointmentId = null) {
        $stmt = $pdo->prepare("INSERT INTO whatsapp_queue (recipient_phone, message, status, appointment_id, notification_type, created_at) VALUES (?, ?, 'PENDING', ?, ?, NOW())");
        $stmt->execute([$phone, $message, $appointmentId, $type]);
        return (int)$pdo->lastInsertId();
    }
}

/**
 * إرسال عبر بوابة Baileys المحلية (127.0.0.1:3456) — ناقل BAILEYS
 */
if (!function_exists('waGateSend')) {
    function waGateSend($pdo, $phone, $message, array $images = []) {
        $cfg = waGetSettings($pdo);
        if (empty($cfg['gateway_token'])) return false;
        $to = waNormalizePhone($phone);
        if ($to === '' || strlen($to) < 10) return false;

        $payload = ['phone' => $to, 'message' => (string)$message];
        $validImages = [];
        foreach ($images as $img) {
            if (is_string($img) && $img !== '' && is_file($img)) {
                $validImages[] = $img;
            }
        }
        if (!empty($validImages)) {
            $payload['images'] = $validImages;
        }

        $ch = curl_init(($cfg['gateway_url'] ?: 'http://127.0.0.1:3456') . '/send');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-Gateway-Token: ' . $cfg['gateway_token']
            ],
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 3,
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($err || ($httpCode !== 200)) {
            error_log("waGateSend http=$httpCode err=" . $err . " resp=" . substr((string)$response, 0, 200));
            return false;
        }
        $res = json_decode((string)$response, true);
        return !empty($res['ok']);
    }
}

/**
 * قراءة حالة بوابة Baileys المتصلة
 */
if (!function_exists('waGatewayStatus')) {
    function waGatewayStatus($gatewayUrl, $gatewayToken = '') {
        $ch = curl_init(rtrim($gatewayUrl, '/') . '/status');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 4,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_HTTPHEADER => $gatewayToken !== '' ? ['X-Gateway-Token: ' . $gatewayToken] : [],
        ]);
        $resp = curl_exec($ch);
        $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($err || $http !== 200) return ['ok' => false, 'http' => $http, 'error' => $err ?: 'HTTP ' . $http];
        $s = json_decode((string)$resp, true);
        return is_array($s) ? $s : ['ok' => false, 'http' => $http];
    }
}

/**
 * تسمية عرض الناقل (للعرض فقط — القيمة المخزنة في الكود/القاعدة لا تتغير)
 */
if (!function_exists('waDriverLabel')) {
    function waDriverLabel($driver) {
        $d = strtoupper((string)$driver);
        if ($d === 'BAILEYS') return 'Mirage';
        if ($d === 'CLOUD') return 'Meta Cloud API';
        if ($d === 'OFF' || $d === '') return 'معطّل';
        return $d;
    }
}

/**
 * دفع إعدادات البوابة (الرقم + تيليجرام) — POST /config
 */
if (!function_exists('waGatewayPushConfig')) {
    function waGatewayPushConfig($gatewayUrl, $gatewayToken, array $config) {
        $info = [];
        $ch = curl_init(rtrim($gatewayUrl, '/') . '/config');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Gateway-Token: ' . $gatewayToken],
            CURLOPT_POSTFIELDS => json_encode($config),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_CONNECTTIMEOUT => 3,
        ]);
        $resp = curl_exec($ch);
        $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($http === 200) {
            $info = json_decode((string)$resp, true) ?: [];
            return ['ok' => !empty($info['ok']), 'http' => $http, 'info' => $info];
        }
        return ['ok' => false, 'http' => $http, 'info' => $info];
    }
}

/**
 * إلغاء ربط الجلسة وإعادة توليد QR (يُرسل تلقائيًا إلى تيليجرام) — POST /rebind
 */
if (!function_exists('waGatewayRebind')) {
    function waGatewayRebind($gatewayUrl, $gatewayToken) {
        $ch = curl_init(rtrim($gatewayUrl, '/') . '/rebind');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Gateway-Token: ' . $gatewayToken],
            CURLOPT_POSTFIELDS => '{}',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 6,
            CURLOPT_CONNECTTIMEOUT => 3,
        ]);
        $resp = curl_exec($ch);
        $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return $http === 200;
    }
}

if (!function_exists('waSendNow')) {
    function waSendNow($pdo, $phone, $message, array $images = []) {
        $cfg = waGetSettings($pdo);

        // الناقل غير الرسمي (Baileys Gateway)
        if ($cfg['driver'] === 'BAILEYS') {
            return waGateSend($pdo, $phone, $message, $images);
        }

        // الناقل الرسمي (Cloud API)
        if (empty($cfg['token']) || empty($cfg['phone_number_id'])) return false;
        $to = waNormalizePhone($phone);
        if ($to === '' || strlen($to) < 12) return false;

        $apiUrl = 'https://graph.facebook.com/' . WA_API_VERSION . '/' . $cfg['phone_number_id'] . '/messages';
        $payload = json_encode([
            'messaging_product' => 'whatsapp',
            'to' => $to,
            'type' => 'text',
            'text' => ['body' => (string)$message]
        ]);

        $ch = curl_init($apiUrl);
        $verify = function_exists('mmc_ssl_verify') ? mmc_ssl_verify() : true;
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                "Authorization: Bearer {$cfg['token']}",
                'Content-Type: application/json'
            ],
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => $verify,
            CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return ($httpCode === 200 || $httpCode === 201);
    }
}

if (!function_exists('markWhatsAppSent')) {
    function markWhatsAppSent($pdo, $queueId) {
        try {
            $stmt = $pdo->prepare("UPDATE whatsapp_queue SET status = 'SENT', sent_at = NOW() WHERE id = ? AND status = 'PENDING'");
            $stmt->execute([$queueId]);
        } catch (Exception $e) {
            error_log("markWhatsAppSent error: " . $e->getMessage());
        }
    }
}

if (!function_exists('markWhatsAppFailed')) {
    function markWhatsAppFailed($pdo, $queueId, $error) {
        try {
            $stmt = $pdo->prepare("UPDATE whatsapp_queue SET status = 'FAILED', error_message = ? WHERE id = ? AND status = 'PENDING'");
            $stmt->execute([$error, $queueId]);
        } catch (Exception $e) {
            error_log("markWhatsAppFailed error: " . $e->getMessage());
        }
    }
}

/**
 * Enqueue + attempt immediate send. Returns queue id.
 */
if (!function_exists('waNotify')) {
    function waNotify($pdo, $phone, $message, $type = 'APPOINTMENT_REQUEST', $appointmentId = null) {
        $queueId = enqueueWhatsApp($pdo, $phone, $message, $type, $appointmentId);
        if (waSendNow($pdo, $phone, $message)) {
            markWhatsAppSent($pdo, $queueId);
        }
        return $queueId;
    }
}

/**
 * Batch processor: sends all PENDING messages. Returns ['sent'=>int,'failed'=>int].
 */
if (!function_exists('sendPendingWhatsApp')) {
    function sendPendingWhatsApp($pdo, $limit = 10) {
        $cfg = waGetSettings($pdo);
        $result = ['sent' => 0, 'failed' => 0];
        if ($cfg['driver'] !== 'BAILEYS' && (empty($cfg['token']) || empty($cfg['phone_number_id']))) return $result;

        $stmt = $pdo->prepare("SELECT id, recipient_phone, message FROM whatsapp_queue WHERE status = 'PENDING' ORDER BY id ASC LIMIT " . (int)$limit);
        $stmt->execute();
        $pending = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($pending)) return $result;

        foreach ($pending as $msg) {
            $phone = preg_replace('/[^0-9]/', '', $msg['recipient_phone']);
            if (strlen($phone) < 10) {
                markWhatsAppFailed($pdo, $msg['id'], 'Invalid phone number');
                $result['failed']++;
                continue;
            }
            if (waSendNow($pdo, $msg['recipient_phone'], $msg['message'])) {
                markWhatsAppSent($pdo, $msg['id']);
                $result['sent']++;
            } else {
                markWhatsAppFailed($pdo, $msg['id'], 'Sending failed');
                $result['failed']++;
            }
        }
        return $result;
    }
}

/**
 * توكن بوت التيليجرام — من system_settings (bot_telegram_token) ثم ثابت البيئة احتياطاً.
 */
if (!function_exists('_tgBotToken')) {
    function _tgBotToken($pdo) {
        $token = '';
        try {
            $token = (string)$pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'bot_telegram_token' LIMIT 1")->fetchColumn();
        } catch (Exception $e) {
            error_log("tgBotToken error: " . $e->getMessage());
        }
        if ($token === '' && defined('TELEGRAM_BOT_TOKEN')) {
            $token = (string)TELEGRAM_BOT_TOKEN;
        }
        return $token;
    }
}

/**
 * نص دعوة الانضمام لبوت التيليجرام — يُضاف لرسائل الواتساب فقط عند عدم وجود Chat ID للمريض.
 */
if (!function_exists('_tgCtaText')) {
    function _tgCtaText() {
        return "\n──────────────\n"
            . "الرجاء الاشتراك في بوت التيليجرام الخاص بنا\n"
            . "للحصول على خدمة مميزة ✨\n"
            . "@" . (getSystemSetting('bot_telegram_bot_username', null, 'ClinicFbot'));
    }
}

if (!function_exists('tgSendMessage')) {
    function tgSendMessage($pdo, $chatId, $text) {
        $token = _tgBotToken($pdo);
        if ($token === '' || (string)$chatId === '') return false;
        $verify = function_exists('mmc_ssl_verify') ? mmc_ssl_verify() : true;
        $ch = curl_init('https://api.telegram.org/bot' . $token . '/sendMessage');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query([
                'chat_id' => (string)$chatId,
                'text' => (string)$text,
                'disable_web_page_preview' => true,
            ]),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => $verify,
            CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
        ]);
        $resp = curl_exec($ch);
        $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($http !== 200) {
            error_log("tgSendMessage http=$http chat=$chatId resp=" . substr((string)$resp, 0, 200));
            return false;
        }
        return true;
    }
}

if (!function_exists('tgSendPhoto')) {
    function tgSendPhoto($pdo, $chatId, $imagePath, $caption = '') {
        $token = _tgBotToken($pdo);
        if ($token === '' || (string)$chatId === '') return false;
        if (!is_readable($imagePath)) return false;
        $verify = function_exists('mmc_ssl_verify') ? mmc_ssl_verify() : true;
        $ch = curl_init('https://api.telegram.org/bot' . $token . '/sendPhoto');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => [
                'chat_id' => (string)$chatId,
                'photo' => new CURLFile($imagePath),
                'caption' => (string)$caption,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_SSL_VERIFYPEER => $verify,
            CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
        ]);
        $resp = curl_exec($ch);
        $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($http !== 200) {
            error_log("tgSendPhoto http=$http chat=$chatId resp=" . substr((string)$resp, 0, 200));
            return false;
        }
        return true;
    }
}

/**
 * فصل رسالة المريض إلى قناتين:
 * - بلا Chat ID: رسالة واتساب + دعوة الانضمام للبوت.
 * - بوجود Chat ID: نفس الرسالة بلا دعوة، وتُرسل لتيليجرام أيضاً.
 */
if (!function_exists('waPatientMessageChannels')) {
    function waPatientMessageChannels($baseMessage, $telegramChatId) {
        $hasTg = !empty(trim((string)$telegramChatId));
        $waMessage = $baseMessage;
        $tgMessage = null;
        if ($hasTg) {
            $tgMessage = $baseMessage;
        } else {
            $waMessage = $baseMessage . _tgCtaText();
        }
        return ['whatsapp' => $waMessage, 'telegram' => $tgMessage, 'has_telegram' => $hasTg];
    }
}

/**
 * إرسال نص+صور عبر ناقل BAILEYS وإدراج سطر في الطابور — يُرجع معرف الطابور.
 */
if (!function_exists('waSendWithImages')) {
    function waSendWithImages($pdo, $phone, $message, array $images, $type = 'BULK', $appointmentId = null) {
        $qid = enqueueWhatsApp($pdo, $phone, $message, $type, $appointmentId);
        if (waSendNow($pdo, $phone, $message, $images)) {
            markWhatsAppSent($pdo, $qid);
        }
        return $qid;
    }
}

/**
 * الإرسال القياسي للمريض: واتساب (مع الدعوة عند غياب Chat ID) + تيليجرام عند وجود Chat ID.
 */
if (!function_exists('waNotifyPatient')) {
    function waNotifyPatient($pdo, array $patient, $baseMessage, $type = 'APPOINTMENT_REQUEST', $appointmentId = null, array $images = []) {
        $phone = trim((string)($patient['phone'] ?? ''));
        if ($phone === '') $phone = trim((string)($patient['mobile'] ?? ''));
        $channels = waPatientMessageChannels($baseMessage, $patient['telegram_chat_id'] ?? null);
        $result = ['whatsapp' => 0, 'telegram' => false];

        if ($phone !== '') {
            if (!empty($images)) {
                $result['whatsapp'] = waSendWithImages($pdo, $phone, $channels['whatsapp'], $images, $type, $appointmentId);
            } else {
                $result['whatsapp'] = waNotify($pdo, $phone, $channels['whatsapp'], $type, $appointmentId);
            }
        }

        if (!empty($channels['telegram'])) {
            if (!empty($images)) {
                $result['telegram'] = false;
                foreach ($images as $i => $img) {
                    $caption = $i === 0 ? $channels['telegram'] : '';
                    $result['telegram'] = tgSendPhoto($pdo, $patient['telegram_chat_id'], $img, $caption);
                }
            } else {
                $result['telegram'] = tgSendMessage($pdo, $patient['telegram_chat_id'], $channels['telegram']);
            }
        }

        return $result;
    }
}

function _waPatientName($pdo, $patientId) {
    $stmt = $pdo->prepare("SELECT first_name, last_name, phone, mobile, telegram_chat_id FROM patients WHERE id = ?");
    $stmt->execute([$patientId]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

function _waArabicDate($date) {
    $days = ['الأحد', 'الإثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];
    $dayName = $days[date('w', strtotime($date))];
    return $dayName . ' ' . date('Y/m/d', strtotime($date));
}

/**
 * رسالة تأكيد استلام طلب الحجز — تُرسل فوراً عند تسجيل الطلب.
 */
if (!function_exists('notifyAppointmentRequestReceived')) {
    function notifyAppointmentRequestReceived($pdo, $patientId, $departmentName, $requestNumber) {
        $clinicName = getClinicDisplayName();

        $patient = _waPatientName($pdo, $patientId);
        if (!$patient) return 0;
        $phone = $patient['phone'] ?: $patient['mobile'];
        if (empty($phone)) return 0;

        $name = trim($patient['first_name'] . ' ' . $patient['last_name']);
        $message = "✅ تم استلام طلب الحجز الخاص بكم\n"
            . "\nالسلام عليكم و رحمة الله و بركاته\n"
            . "\n" . getTimeGreeting() . " " . ($name ?: 'صديقنا') . "\n"
            . "🏥 العيادة: " . ($departmentName ?: 'المركز') . "\n"
            . "📋 رقم الطلب: " . $requestNumber . "\n"
            . "\nسيقوم فريق الاستقبال بالتواصل معكم لتحديد موعد مناسب.\n"
            . "\nمع تحيات {$clinicName}";

        return waNotifyPatient($pdo, $patient, $message, 'APPOINTMENT_REQUEST')[ 'whatsapp' ];
    }
}

/**
 * رسالة تأكيد تحديد الموعد — التاريخ والساعة + طلب الحضور قبل الموعد بـ 15 دقيقة.
 */
if (!function_exists('notifyAppointmentConfirmed')) {
    function notifyAppointmentConfirmed($pdo, $appointmentId) {
        $stmt = $pdo->prepare("
            SELECT a.*, p.first_name, p.last_name, p.phone, p.mobile, p.telegram_chat_id,
                   e.first_name AS doc_first, e.last_name AS doc_last,
                   d.department_name AS department_name
            FROM appointments a
            JOIN patients p ON a.patient_id = p.id
            LEFT JOIN employees e ON a.doctor_id = e.id
            LEFT JOIN departments d ON a.department_id = d.id
            WHERE a.id = ?
        ");
        $stmt->execute([$appointmentId]);
$app = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$app) return 0;
        $phone = $app['phone'] ?: $app['mobile'];
        if (empty($phone)) return 0;

        $name = trim($app['first_name'] . ' ' . $app['last_name']);
        $departmentName = trim((string)($app['department_name'] ?? '')) ?: 'غير محدد';
        $doctorName = trim($app['doc_first'] . ' ' . $app['doc_last']);
        if ($doctorName === '') $doctorName = $app['doctor_id'] ? 'طبيب العيادة' : 'غير محدد';
        $time = function_exists('formatTime') ? formatTime($app['appointment_time']) : date('H:i', strtotime($app['appointment_time']));
        $clinicName = getClinicDisplayName();

        $message = "✅ تم حجز موعدكم بنجاح\n"
            . "\nالسلام عليكم و رحمة الله و بركاته\n"
            . "\n" . getTimeGreeting() . " " . ($name ?: 'صديقنا') . "\n"
            . "🏥 القسم: " . $departmentName . "\n"
            . "👨⚕️ الطبيب: " . $doctorName . "\n"
            . "📅 التاريخ: " . _waArabicDate($app['appointment_date']) . "\n"
            . "⏰ الساعة: " . $time . "\n"
            . "\n⚠️ ملاحظة: يرجى الحضور قبل الموعد بـ 15 دقيقة على الأقل.\n"
            . "\nمع تمنياتنا لكم بدوام الصحة و العافية\n"
            . "{$clinicName}";

        return waNotifyPatient($pdo, $app, $message, 'APPOINTMENT_CONFIRMED', $appointmentId)['whatsapp'];
    }
}