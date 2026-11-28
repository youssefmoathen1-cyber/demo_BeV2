<?php
require_once __DIR__ . '/telegram_api.php';
require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/financial_excel.php';

function getActiveTelegramToken() {
    global $botToken;
    $cfgPath = __DIR__ . '/config.php';
    if (file_exists($cfgPath)) {
        $cfg = require $cfgPath;
        $t = $cfg['messaging']['telegram']['token'] ?? '';
        if (!empty($t)) {
            // المزامنة: نبقي المتغير العام محدّثاً بقيمة DB
            $botToken = $t;
            return $t;
        }
    }
        if (!empty($botToken)) return $botToken;
        return function_exists('getTelegramBotToken') ? getTelegramBotToken() : '';
}

function getTelegramAPI() {
    return new TelegramAPI(getActiveTelegramToken());
}

function sendTelegram($method, $payload) {
    $api = getTelegramAPI();
    $url = $api->url($method);
    $result = $api->callAPI($url, is_array($payload) ? $payload : [], $method === 'GET' ? 'GET' : 'POST');
    return $result['success'] ? json_encode($result['data']) : false;
}

function sendTelegramDocument($chatId, $filePath, $caption = '', $parseMode = 'Markdown') {
    $api = getTelegramAPI();
    $result = $api->sendDocument($chatId, $filePath, $caption, $parseMode);
    return $result['success'] ? json_encode($result['data']) : false;
}

function sendRoleMenu($pdo, $chatId, $text, $removeKeyboard = true) {
    $user = getUserByChatId($pdo, $chatId);
    if (!$user) {
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $text, 'parse_mode' => 'Markdown']);
        return;
    }
    $menu = buildRoleKeyboard($user, $pdo, $chatId);
    if ($removeKeyboard) {
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => '⌛', 'reply_markup' => json_encode(['remove_keyboard' => true])]);
    }
    sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $text, 'parse_mode' => 'Markdown', 'reply_markup' => $menu]);
}

function getTelegramMenu($pdo, $roleType) {
    // الإدارة ترى أوامر المحاسب أيضاً (لا يوجد role_type=ADMIN في الـ ENUM)
    $roles = $roleType === 'ADMIN' ? ['ADMIN', 'ACCOUNTANT', 'ALL'] : [$roleType, 'ALL'];
    $placeholders = implode(',', array_fill(0, count($roles), '?'));
    $stmt = $pdo->prepare("SELECT command_key, label_ar, callback_data
        FROM telegram_commands
        WHERE parent_key IS NULL AND is_active = 1
          AND role_type IN ($placeholders)
        ORDER BY sort_order ASC, id ASC");
    $stmt->execute($roles);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    return array_values(array_filter($rows, static function ($row) use ($roleType) {
        return mmcTelegramCallbackAllowed($row['callback_data'], $roleType);
    }));
}

function getTelegramSubmenu($pdo, $parentKey, $roleType = '') {
    if ($roleType === 'ADMIN') {
        $stmt = $pdo->prepare("SELECT command_key, label_ar, callback_data
            FROM telegram_commands
            WHERE parent_key = ? AND is_active = 1
              AND role_type IN ('ADMIN', 'ACCOUNTANT', 'ALL')
            ORDER BY sort_order ASC, id ASC");
        $stmt->execute([$parentKey]);
    } elseif ($roleType !== '') {
        $stmt = $pdo->prepare("SELECT command_key, label_ar, callback_data
            FROM telegram_commands
            WHERE parent_key = ? AND is_active = 1
              AND (role_type = ? OR role_type = 'ALL' OR role_type = '')
            ORDER BY sort_order ASC, id ASC");
        $stmt->execute([$parentKey, $roleType]);
    } else {
        $stmt = $pdo->prepare("SELECT command_key, label_ar, callback_data
            FROM telegram_commands
            WHERE parent_key = ? AND is_active = 1
            ORDER BY sort_order ASC, id ASC");
        $stmt->execute([$parentKey]);
    }
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if ($roleType === '') return $rows;
    return array_values(array_filter($rows, static function ($row) use ($roleType) {
        return mmcTelegramCallbackAllowed($row['callback_data'], $roleType);
    }));
}

function findParentCommandByCallback($pdo, $callbackData) {
    $stmt = $pdo->prepare("SELECT id, command_key, label_ar, callback_data
        FROM telegram_commands
        WHERE parent_key IS NULL AND callback_data = ? AND is_active = 1
        ORDER BY id ASC
        LIMIT 1");
    $stmt->execute([$callbackData]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

function getMenuRoleOverride($chatId) {
    $f = sys_get_temp_dir() . '/menu_role_' . $chatId . '.json';
    if (!is_file($f)) return '';
    $d = json_decode((string)@file_get_contents($f), true);
    $r = strtoupper((string)($d['role'] ?? ''));
    return in_array($r, ['ADMIN', 'ACCOUNTANT', 'MEDICAL', 'EMPLOYEE', 'PATIENT'], true) ? $r : '';
}

function resolveMenuRoleType($user, $chatId = '') {
    $override = $chatId !== '' ? getMenuRoleOverride($chatId) : '';
    if ($override !== '') return $override;
    if (!empty($user['role'])) return $user['role'];
    return mmcResolveRole($user['type'] ?? '', $user['employee_type'] ?? null, $user['role_key'] ?? null);
}

function buildRoleKeyboard($user, $pdo = null, $chatId = '') {
    $roleType = resolveMenuRoleType($user, $chatId);
    $cmds = $pdo ? getTelegramMenu($pdo, $roleType) : [];
    $rows = [];
    foreach ($cmds as $c) {
        $rows[] = [['text' => $c['label_ar'], 'callback_data' => $c['callback_data']]];
    }
    if (empty($rows)) {
        $rows[] = [['text' => '🏠 القائمة الرئيسية', 'callback_data' => 'menu_back']];
    }
    return json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE);
}

function sendSubmenu($pdo, $chatId, $parent, $children) {
    $rows = [];
    foreach ($children as $c) {
        $rows[] = [['text' => $c['label_ar'], 'callback_data' => $c['callback_data']]];
    }
    $rows[] = [['text' => '🔙 رجوع للقائمة الرئيسية', 'callback_data' => 'menu_back']];
    $keyboard = json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE);
    sendTelegram('sendMessage', [
        'chat_id' => $chatId,
        'text' => "📂 *{$parent['label_ar']}*\nاختر من القائمة الفرعية:",
        'parse_mode' => 'Markdown',
        'reply_markup' => $keyboard,
    ]);
}

function buildRoleWelcome($user, $firstName) {
    $name = $user['first_name'] ?? $firstName;
    $clinicName = getClinicDisplayName();
    $sal = "السلام عليكم و رحمة الله و بركاته
" . getTimeGreeting() . " {$name} 👋
";
    if ($user['type'] === 'PATIENT') {
        return $sal . "نرحب بك في بوت *{$clinicName}* 🏥\n\nاختر من قائمة المريض 👇";
    }
    $isMedical = in_array($user['employee_type'], ['DOCTOR', 'NURSE', 'TECHNICIAN', 'LAB_TECH']);
    if ($isMedical) {
        return $sal . "نرحب بك في بوت *{$clinicName}* 🏥\n\nاختر من قائمة الطاقم الطبي 👇";
    }
    if (($user['employee_type'] ?? '') === 'ACCOUNTANT') {
        return $sal . "نرحب بك في بوت *{$clinicName}* 🏥\n\nاختر من قائمة المحاسب 👇";
    }
    if (in_array($user['employee_type'] ?? '', ['ADMIN', 'SUPER_ADMIN'], true)) {
        return $sal . "نرحب بك في بوت *{$clinicName}* 🏥\n\nاختر من قائمة الإدارة 👇";
    }
    return $sal . "نرحب بك في بوت *{$clinicName}* 🏥\n\nاختر من قائمة الموظف 👇";
}

// ---------- Patient functions ----------
function normalizePhoneDigits($phone) {
    $s = (string)$phone;
    $ar = strtr($s, [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ]);
    return preg_replace('/[^0-9]/', '', $ar);
}

function findUserByPhone($pdo, $phone) {
    $clean = normalizePhoneDigits($phone);
    if ($clean === '') return null;

    $local = $clean;
    if (str_starts_with($clean, '00')) {
        $local = ltrim(substr($clean, 2), '0');
    } elseif (str_starts_with($clean, '963')) {
        $local = ltrim(substr($clean, 3), '0');
    } else {
        $local = ltrim($clean, '0');
    }

    $patterns = [$clean, $local, '0' . $local, '963' . $local, '+963' . $local, '00963' . $local];
    if (strlen($local) >= 9) {
        $patterns[] = '%' . substr($local, -10);
        $patterns[] = '%' . substr($local, -9);
    }

    $patterns = array_unique(array_filter($patterns));
    $conds = [];
    $params = [];
    foreach ($patterns as $p) {
        if (str_starts_with($p, '%')) {
            $conds[] = "(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '+', ''), '(', ''), ')', ''), '-', '') LIKE ?)";
            $conds[] = "(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(mobile, ' ', ''), '+', ''), '(', ''), ')', ''), '-', '') LIKE ?)";
        } else {
            $conds[] = "(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '+', ''), '(', ''), ')', ''), '-', '') = ?)";
            $conds[] = "(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(mobile, ' ', ''), '+', ''), '(', ''), ')', ''), '-', '') = ?)";
        }
        $params[] = $p; $params[] = $p;
    }
    $where = implode(' OR ', $conds);

    $stmt = $pdo->prepare("SELECT id, first_name, last_name, 'PATIENT' as type, NULL as employee_type, NULL as role_key FROM patients WHERE {$where} LIMIT 1");
    $stmt->execute($params);
    $user = $stmt->fetch();
    if ($user) {
        $user['role'] = 'PATIENT';
        return $user;
    }

    $stmt = $pdo->prepare("SELECT e.id, e.first_name, e.last_name, 'EMPLOYEE' as type, e.employee_type,
        (SELECT r.role_key FROM users u JOIN roles r ON r.id = u.role_id
         WHERE (u.employee_id = e.id OR u.id = e.user_id) AND u.deleted_at IS NULL AND u.is_active = 1
         ORDER BY u.id DESC LIMIT 1) as role_key
        FROM employees e WHERE {$where} LIMIT 1");
    $stmt->execute($params);
    $user = $stmt->fetch();
    if ($user) $user['role'] = mmcResolveRole($user['type'], $user['employee_type'], $user['role_key']);
    return $user;
}

function linkUser($pdo, $user, $chatId) {
    if ($user['type'] === 'PATIENT') {
        $stmt = $pdo->prepare("UPDATE patients SET telegram_chat_id = ? WHERE id = ?");
    } else {
        $stmt = $pdo->prepare("UPDATE employees SET telegram_chat_id = ? WHERE id = ?");
    }
    $stmt->execute([$chatId, $user['id']]);
}

function savePendingChatId($pdo, $chatId) {
    // Clean old entries (older than 1 hour)
    $pdo->exec("DELETE FROM pending_chat_ids WHERE created_at < DATE_SUB(NOW(), INTERVAL 1 HOUR)");
    // Upsert: remove duplicate for same chat_id, insert new
    $pdo->prepare("DELETE FROM pending_chat_ids WHERE chat_id = ?")->execute([$chatId]);
    $pdo->prepare("INSERT INTO pending_chat_ids (chat_id) VALUES (?)")->execute([$chatId]);
}

function logWebhook($chatId, $text, $firstName, $lastName) {
    $logFile = __DIR__ . '/webhook_log.txt';
    if (file_exists($logFile) && filesize($logFile) > 2 * 1024 * 1024) {
        rename($logFile, $logFile . '.' . date('Ymd-His') . '.bak');
    }
    file_put_contents($logFile,
        '[' . date('Y-m-d H:i:s') . "] Chat: {$chatId} | Text: {$text} | Name: {$firstName} {$lastName}\n",
        FILE_APPEND);
}

function getUserByChatId($pdo, $chatId) {
    $stmt = $pdo->prepare("SELECT e.id, e.first_name, e.last_name, 'EMPLOYEE' as type, e.employee_type, e.phone, e.mobile,
        (SELECT r.role_key FROM users u JOIN roles r ON r.id = u.role_id
         WHERE (u.employee_id = e.id OR u.id = e.user_id) AND u.deleted_at IS NULL AND u.is_active = 1
         ORDER BY u.id DESC LIMIT 1) as role_key
        FROM employees e WHERE e.telegram_chat_id = ? LIMIT 1");
    $stmt->execute([$chatId]);
    $user = $stmt->fetch();
    if ($user) {
        $user['role'] = mmcResolveRole($user['type'], $user['employee_type'], $user['role_key']);
        return $user;
    }

    $stmt = $pdo->prepare("SELECT id, first_name, last_name, 'PATIENT' as type, NULL as employee_type, phone, mobile, NULL as role_key FROM patients WHERE telegram_chat_id = ? LIMIT 1");
    $stmt->execute([$chatId]);
    $user = $stmt->fetch();
    if ($user) $user['role'] = 'PATIENT';
    return $user;
}

/**
 * التحقق من وجود رقم هاتف للمستخدم في قاعدة البيانات
 * يعيد true إذا وجد، وإلا يرسل رسالة طلب تسجيل ويعيد false
 */
function verifyUserPhone($pdo, $chatId, $user) {
    $phone = trim((string)($user['phone'] ?? ''));
    if ($phone === '' || $phone === '---') {
        $phone = trim((string)($user['mobile'] ?? ''));
    }
    if (empty($phone) || $phone === '---') {
        sendTelegram('sendMessage', [
            'chat_id' => $chatId,
            'text' => "⚠️ *تنبيه*\n\nلا يوجد رقم هاتف مسجل لحسابك في النظام.\n\nيرجى مراجعة الإدارة لتحديث بياناتك وإضافة رقم الهاتف، ثم أرسل /start لإعادة المحاولة.",
            'parse_mode' => 'Markdown'
        ]);
        return false;
    }
    
    // التحقق من أن الرقم موجود فعلاً في جدول المرضى أو الموظفين
    $phoneClean = preg_replace('/[^0-9]/', '', $phone);
    $found = false;
    
    if ($user['type'] === 'PATIENT') {
        $stmt = $pdo->prepare("SELECT id FROM patients WHERE (phone = ? OR mobile = ?) AND id = ? LIMIT 1");
        $stmt->execute([$phone, $phone, $user['id']]);
        $found = $stmt->fetch() !== false;
    } else {
        $stmt = $pdo->prepare("SELECT id FROM employees WHERE (phone = ? OR mobile = ?) AND id = ? LIMIT 1");
        $stmt->execute([$phone, $phone, $user['id']]);
        $found = $stmt->fetch() !== false;
    }
    
    if (!$found) {
        sendTelegram('sendMessage', [
            'chat_id' => $chatId,
            'text' => "❌ *خطأ في التحقق*\n\nرقم هاتفك المسجل في البوت غير متطابق مع بيانات النظام.\n\nالرجاء إرسال /start لإعادة ربط الحساب، أو التواصل مع الإدارة لتحديث رقم الهاتف.",
            'parse_mode' => 'Markdown'
        ]);
        return false;
    }
    
    return true;
}

function getUpcomingAppointments($pdo, $patientId) {
    $stmt = $pdo->prepare("
        SELECT a.appointment_date, a.appointment_time, a.status,
               e.first_name as doc_first, e.last_name as doc_last,
               s.service_name_ar, s.service_name,
               d.department_name
        FROM appointments a
        JOIN employees e ON a.doctor_id = e.id
        JOIN departments d ON a.department_id = d.id
        LEFT JOIN services s ON a.service_id = s.id
        WHERE a.patient_id = ?
          AND a.appointment_date >= CURDATE()
          AND a.status NOT IN ('CANCELLED', 'COMPLETED')
          AND a.deleted_at IS NULL
        ORDER BY a.appointment_date, a.appointment_time
    ");
    $stmt->execute([$patientId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function getPatientAccount($pdo, $patientId) {
    $stmt = $pdo->prepare("
        SELECT i.invoice_number, i.invoice_date, i.total_amount, i.paid_amount, i.remaining_amount, i.status
        FROM invoices i
        WHERE i.patient_id = ? AND i.deleted_at IS NULL AND i.status NOT IN ('CANCELLED')
        ORDER BY i.invoice_date DESC
    ");
    $stmt->execute([$patientId]);
    $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("
        SELECT COUNT(*) as invoice_count,
               COALESCE(SUM(total_amount), 0) as total_billed,
               COALESCE(SUM(paid_amount), 0) as total_paid,
               COALESCE(SUM(remaining_amount), 0) as total_remaining,
               SUM(CASE WHEN status = 'PAID' THEN 1 ELSE 0 END) as paid_count
        FROM invoices
        WHERE patient_id = ? AND deleted_at IS NULL AND status NOT IN ('CANCELLED')
    ");
    $stmt->execute([$patientId]);
    $summary = $stmt->fetch(PDO::FETCH_ASSOC);

    // رصيد الدفعات المقدمة (تحت الحساب) — بالدولار
    $stmtCredit = $pdo->prepare("
        SELECT COUNT(*) as credit_count,
               COALESCE(SUM(credit_usd), 0) as credit_total_usd,
               COALESCE(SUM(remaining_usd), 0) as credit_remaining_usd
        FROM patient_credits
        WHERE patient_id = ? AND deleted_at IS NULL AND status <> 'CANCELLED'
    ");
    $stmtCredit->execute([$patientId]);
    $credit = $stmtCredit->fetch(PDO::FETCH_ASSOC);

    return ['invoices' => $invoices, 'summary' => $summary, 'credit' => $credit];
}

// ---------- Doctor functions ----------

function getDoctorSchedule($pdo, $doctorId) {
    $stmt = $pdo->prepare("SELECT * FROM doctor_working_hours WHERE doctor_id = ? AND is_active = 1 ORDER BY day_of_week");
    $stmt->execute([$doctorId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function getWaitingPatients($pdo, $doctorId) {
    $stmt = $pdo->prepare("
        SELECT a.id, a.appointment_time,
               p.first_name, p.last_name, p.phone,
               s.service_name_ar
        FROM appointments a
        JOIN patients p ON a.patient_id = p.id
        LEFT JOIN services s ON a.service_id = s.id
        WHERE a.doctor_id = ?
          AND a.appointment_date = CURDATE()
          AND a.status IN ('CONFIRMED', 'WAITING')
          AND a.deleted_at IS NULL
        ORDER BY a.appointment_time
    ");
    $stmt->execute([$doctorId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// ---------- Employee functions ----------
function getEmployeeSchedule($pdo, $employeeId) {
    $stmt = $pdo->prepare("
        SELECT ewh.day_of_week, ewh.start_time, ewh.end_time, ewh.is_active
        FROM attachments ewh
        WHERE ewh.employee_id = ? AND ewh.source_type = 'WORK_HOURS'
        ORDER BY ewh.day_of_week
    ");
    $stmt->execute([$employeeId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}



// ---------- Formatting ----------
if (!function_exists('formatDateAr')) {
function formatDateAr($date) {
    $d = new DateTime($date);
    $days = ['الأحد', 'الإثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];
    $months = ['01' => 'يناير', '02' => 'فبراير', '03' => 'مارس', '04' => 'أبريل',
               '05' => 'مايو', '06' => 'يونيو', '07' => 'يوليو', '08' => 'أغسطس',
               '09' => 'سبتمبر', '10' => 'أكتوبر', '11' => 'نوفمبر', '12' => 'ديسمبر'];
    $dayName = $days[(int)$d->format('w')];
    return "{$dayName} {$d->format('d')} {$months[$d->format('m')]} {$d->format('Y')}";
}
}

if (!function_exists('formatTimeAr')) {
function formatTimeAr($time) {
    $h = (int)date('G', strtotime($time));
    $i = date('i', strtotime($time));
    if ($h >= 5 && $h < 12) $suffix = 'صباحاً';
    elseif ($h == 12) $suffix = 'ظهراً';
    else $suffix = 'مساءً';
    $h12 = ($h % 12 == 0) ? 12 : ($h % 12);
    return str_pad($h12, 2, '0', STR_PAD_LEFT) . ':' . $i . ' ' . $suffix;
}
}

if (!function_exists('formatDayAr')) {
function formatDayAr($dayNum) {
    if (is_string($dayNum)) {
        $map = [
            'SATURDAY' => 'السبت',
            'SUNDAY' => 'الأحد',
            'MONDAY' => 'الاثنين',
            'TUESDAY' => 'الثلاثاء',
            'WEDNESDAY' => 'الأربعاء',
            'THURSDAY' => 'الخميس',
            'FRIDAY' => 'الجمعة',
        ];
        return $map[strtoupper($dayNum)] ?? $dayNum;
    }
    $days = ['', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت', 'الأحد'];
    return $days[(int)$dayNum] ?? $dayNum;
}
}

if (!function_exists('formatMonthAr')) {
function formatMonthAr($month) {
    $months = ['', 'يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'];
    return $months[(int)$month] ?? $month;
}
}

// ---------- Process update ----------
function getFileExt($mime) {
    $map = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];
    return $map[$mime] ?? 'jpg';
}

function handlePhoto($pdo, $chatId, $message, $firstName) {
    $photos = $message['photo'] ?? [];
    if (empty($photos)) return;
    $best = end($photos);
    $fileId = $best['file_id'];

    $api = getTelegramAPI();
    $fileInfo = $api->getFile($fileId);
    if (!$fileInfo['success'] || empty($fileInfo['data']['file_path'])) {
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => '❌ حدث خطأ أثناء معالجة الصورة.', 'parse_mode' => 'Markdown']);
        return;
    }
    $telegramPath = $fileInfo['data']['file_path'];
    $fileData = $api->downloadFile($telegramPath);
    if ($fileData === null || $fileData === '' || strlen($fileData) < 1024) {
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => '❌ فشل تحميل الصورة. حاول إعادة إرسالها.', 'parse_mode' => 'Markdown']);
        return;
    }

    $user = getUserByChatId($pdo, $chatId);
    if (!$user) {
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => '⚠️ يجب ربط حسابك أولاً عبر /start', 'parse_mode' => 'Markdown']);
        return;
    }

    $ext = getFileExt($best['mime_type'] ?? 'image/jpeg');
    $timestamp = date('Y-m-d_H-i-s');
    $size = strlen($fileData);

    if ($user['type'] === 'PATIENT') {
        $stmt = $pdo->prepare("SELECT patient_number FROM patients WHERE id = ?");
        $stmt->execute([$user['id']]);
        $pat = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$pat) {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => '❌ لم يتم العثور على بيانات المريض.', 'parse_mode' => 'Markdown']);
            return;
        }
        $patNum = $pat['patient_number'];
        $dir = __DIR__ . '/../../uploads/files/' . $patNum;
        if (!is_dir($dir)) mkdir($dir, 0755, true);
        $storedName = $patNum . '_' . $timestamp . '.' . $ext;
        $relPath = 'uploads/files/' . $patNum . '/' . $storedName;
        file_put_contents($dir . '/' . $storedName, $fileData);

        $stmt = $pdo->prepare("INSERT INTO patient_files (patient_id, original_name, stored_name, file_path, file_size, file_type, mime_type, uploaded_by, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, NULL, ?)");
        $stmt->execute([$user['id'], $storedName, $storedName, $relPath, $size, $ext, $best['mime_type'] ?? 'image/jpeg', 1]);

        // Link to last visit if exists
        $fileRecordId = $pdo->lastInsertId();
        $stmtV = $pdo->prepare("SELECT id FROM patient_visits WHERE patient_id = ? ORDER BY visit_date DESC, id DESC LIMIT 1");
        $stmtV->execute([$user['id']]);
        $lastVisit = $stmtV->fetch();
        $visitMsg = '';
        if ($lastVisit) {
            $stmtU = $pdo->prepare("UPDATE patient_files SET visit_id = ? WHERE id = ?");
            $stmtU->execute([$lastVisit['id'], $fileRecordId]);
            $visitMsg = ' وربطها بآخر زيارة';
        }
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "✅ تم حفظ الصورة في ملفاتك بنجاح{$visitMsg}.", 'parse_mode' => 'Markdown']);

        // إرسال رسالة في المحادثة الداخلية للأطباء المرتبطين بالمريض
        $patStmt = $pdo->prepare("SELECT first_name, last_name FROM patients WHERE id = ?");
        $patStmt->execute([$user['id']]);
        $patientInfo = $patStmt->fetch(PDO::FETCH_ASSOC);
        if ($patientInfo) {
            $patientFullName = $patientInfo['first_name'] . ' ' . ($patientInfo['father_name'] ?? '') . ' ' . $patientInfo['last_name'];
            $fileUrl = 'uploads/files/' . $patNum . '/' . $storedName;
            notifyDoctorsAboutFile($pdo, $user['id'], $patientFullName, $fileUrl, $storedName);
        }
    } else {
        $dir = __DIR__ . '/../../uploads/employees';
        if (!is_dir($dir)) mkdir($dir, 0755, true);
        $storedName = 'emp_' . $user['id'] . '_' . time() . '.' . $ext;
        file_put_contents($dir . '/' . $storedName, $fileData);
        if (!is_file($dir . '/' . $storedName) || filesize($dir . '/' . $storedName) === 0) {
            @unlink($dir . '/' . $storedName);
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => '❌ فشل حفظ الصورة على الخادم. حاول مجدداً.', 'parse_mode' => 'Markdown']);
            return;
        }
        $stmt = $pdo->prepare("UPDATE employees SET profile_photo = ? WHERE id = ?");
        $stmt->execute([$storedName, $user['id']]);
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "✅ تم تحديث الصورة الشخصية بنجاح.", 'parse_mode' => 'Markdown']);
    }
}

function processUpdate($pdo, $update) {
    global $botToken;
    $token = getActiveTelegramToken();
    if (empty($token)) {
        error_log("processUpdate: active bot token not set");
        return;
    }
    $chatId = null;
    $text = '';
    $firstName = '';
    $lastName = '';
    $phoneNumber = null;

    if (isset($update['message'])) {
        $message = $update['message'];
        $chatId = $message['chat']['id'];
        $text = trim($message['text'] ?? '');
        $firstName = $message['from']['first_name'] ?? '';
        $lastName = $message['from']['last_name'] ?? '';

        if (isset($message['photo'])) {
            handlePhoto($pdo, $chatId, $message, $firstName);
            return;
        }

        if (isset($message['contact'])) {
            $phoneNumber = $message['contact']['phone_number'];
            $text = '/phone';
        }
    }

    if (isset($update['callback_query'])) {
        $cb = $update['callback_query'];
        $chatId = $cb['message']['chat']['id'];
        $callbackData = $cb['data'];
        $firstName = $cb['from']['first_name'] ?? '';

        logWebhook($chatId, "CALLBACK: {$callbackData}", $firstName, '');

        sendTelegram('answerCallbackQuery', [
            'callback_query_id' => $cb['id'],
            'text' => 'جاري المعالجة...'
        ]);

        try {
            handleCallback($pdo, $chatId, $callbackData, $firstName);
        } catch (Throwable $e) {
            error_log("Callback error [{$callbackData}]: " . $e->getMessage() . " at " . $e->getFile() . ":" . $e->getLine());
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ حدث خطأ أثناء المعالجة. الرجاء المحاولة لاحقاً.\n\n*" . getClinicDisplayName() . "* 🏥", 'parse_mode' => 'Markdown']);
        }
        return;
    }

    if (!$chatId) return;

    // إدخال نطاق كشف مخصص (من تاريخ إلى تاريخ)
    $rangeState = sys_get_temp_dir() . '/kashf_range_' . $chatId . '.json';
    if ($text !== '' && file_exists($rangeState)) {
        if (preg_match('/^\s*(\d{4}-\d{2}-\d{2})\s+(\d{4}-\d{2}-\d{2})\s*$/', $text, $m)) {
            @unlink($rangeState);
            $user = getUserByChatId($pdo, $chatId);
            if (!$user) { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ أرسل /start أولاً", 'parse_mode' => 'Markdown']); return; }
            if (!verifyUserPhone($pdo, $chatId, $user)) return;
            $df = $m[1]; $dt = $m[2];
            if ($dt < $df) { $tmp = $df; $df = $dt; $dt = $tmp; }
            sendKashfPeriod($pdo, $chatId, $user, $df, $dt, 'مخصص', '💰', kashfIncludesSalary($df, $dt));
        } else {
            @unlink($rangeState);
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ الصيغة غير صحيحة. أرسل: `YYYY-MM-DD YYYY-MM-DD`", 'parse_mode' => 'Markdown']);
        }
        return;
    }

    // إدخال نطاق مواعيد مخصص (من تاريخ إلى تاريخ)
    $apptRangeState = sys_get_temp_dir() . '/appt_range_' . $chatId . '.json';
    if ($text !== '' && file_exists($apptRangeState)) {
        if (preg_match('/^\s*(\d{4}-\d{2}-\d{2})\s+(\d{4}-\d{2}-\d{2})\s*$/', $text, $m)) {
            @unlink($apptRangeState);
            $user = getUserByChatId($pdo, $chatId);
            if (!$user) { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ أرسل /start أولاً", 'parse_mode' => 'Markdown']); return; }
            if (!verifyUserPhone($pdo, $chatId, $user)) return;
            $df = $m[1]; $dt = $m[2];
            if ($dt < $df) { $tmp = $df; $df = $dt; $dt = $tmp; }
            sendAppointmentsPeriod($pdo, $chatId, $user, $df, $dt, 'مخصص');
        } else {
            @unlink($apptRangeState);
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ الصيغة غير صحيحة. أرسل: `YYYY-MM-DD YYYY-MM-DD`", 'parse_mode' => 'Markdown']);
        }
        return;
    }

    // إدخال نطاق تقرير مالي مخصص (من تاريخ إلى تاريخ)
    $revCustomState = sys_get_temp_dir() . '/rev_custom_' . $chatId . '.json';
    if ($text !== '' && file_exists($revCustomState)) {
        if (preg_match('/^\s*(\d{4}-\d{2}-\d{2})\s+(\d{4}-\d{2}-\d{2})\s*$/', $text, $m)) {
            @unlink($revCustomState);
            $user = getUserByChatId($pdo, $chatId);
            if (!$user) { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ أرسل /start أولاً", 'parse_mode' => 'Markdown']); return; }
            if (($user['employee_type'] ?? '') !== 'ACCOUNTANT') { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ هذه الخدمة للمحاسب فقط.", 'parse_mode' => 'Markdown']); return; }
            if (!verifyUserPhone($pdo, $chatId, $user)) return;
            $df = $m[1]; $dt = $m[2];
            if ($dt < $df) { $tmp = $df; $df = $dt; $dt = $tmp; }
            sendRevenueReport($pdo, $chatId, $df, $dt, 'مخصص');
        } else {
            @unlink($revCustomState);
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ الصيغة غير صحيحة. أرسل: `YYYY-MM-DD YYYY-MM-DD`", 'parse_mode' => 'Markdown']);
        }
        return;
    }

    // إدخال نطاق تقرير إيرادات (سندات القبض) مخصص
    $revRcState = sys_get_temp_dir() . '/rev_receipts_' . $chatId . '.json';
    if ($text !== '' && file_exists($revRcState)) {
        if (preg_match('/^\s*(\d{4}-\d{2}-\d{2})\s+(\d{4}-\d{2}-\d{2})\s*$/', $text, $m)) {
            @unlink($revRcState);
            $user = getUserByChatId($pdo, $chatId);
            if (!$user) { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ أرسل /start أولاً", 'parse_mode' => 'Markdown']); return; }
            if (($user['employee_type'] ?? '') !== 'ACCOUNTANT') { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ هذه الخدمة للمحاسب فقط.", 'parse_mode' => 'Markdown']); return; }
            if (!verifyUserPhone($pdo, $chatId, $user)) return;
            $df = $m[1]; $dt = $m[2];
            if ($dt < $df) { $tmp = $df; $df = $dt; $dt = $tmp; }
            sendReceiptsReport($pdo, $chatId, $df, $dt, 'مخصص');
        } else {
            @unlink($revRcState);
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ الصيغة غير صحيحة. أرسل: `YYYY-MM-DD YYYY-MM-DD`", 'parse_mode' => 'Markdown']);
        }
        return;
    }

    // إدخال نطاق تقرير مصروفات مخصص
    $expCustomState = sys_get_temp_dir() . '/exp_custom_' . $chatId . '.json';
    if ($text !== '' && file_exists($expCustomState)) {
        if (preg_match('/^\s*(\d{4}-\d{2}-\d{2})\s+(\d{4}-\d{2}-\d{2})\s*$/', $text, $m)) {
            @unlink($expCustomState);
            $user = getUserByChatId($pdo, $chatId);
            if (!$user) { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ أرسل /start أولاً", 'parse_mode' => 'Markdown']); return; }
            if (($user['employee_type'] ?? '') !== 'ACCOUNTANT') { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ هذه الخدمة للمحاسب فقط.", 'parse_mode' => 'Markdown']); return; }
            if (!verifyUserPhone($pdo, $chatId, $user)) return;
            $df = $m[1]; $dt = $m[2];
            if ($dt < $df) { $tmp = $df; $df = $dt; $dt = $tmp; }
            sendExpensesReport($pdo, $chatId, $df, $dt, 'مخصص');
        } else {
            @unlink($expCustomState);
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ الصيغة غير صحيحة. أرسل: `YYYY-MM-DD YYYY-MM-DD`", 'parse_mode' => 'Markdown']);
        }
        return;
    }

    // إدخال نطاق تقرير مصروفات (سندات الصرف) مخصص
    $expRcState = sys_get_temp_dir() . '/exp_receipts_' . $chatId . '.json';
    if ($text !== '' && file_exists($expRcState)) {
        if (preg_match('/^\s*(\d{4}-\d{2}-\d{2})\s+(\d{4}-\d{2}-\d{2})\s*$/', $text, $m)) {
            @unlink($expRcState);
            $user = getUserByChatId($pdo, $chatId);
            if (!$user) { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ أرسل /start أولاً", 'parse_mode' => 'Markdown']); return; }
            if (($user['employee_type'] ?? '') !== 'ACCOUNTANT') { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ هذه الخدمة للمحاسب فقط.", 'parse_mode' => 'Markdown']); return; }
            if (!verifyUserPhone($pdo, $chatId, $user)) return;
            $df = $m[1]; $dt = $m[2];
            if ($dt < $df) { $tmp = $df; $df = $dt; $dt = $tmp; }
            sendExpensesReport($pdo, $chatId, $df, $dt, 'مخصص');
        } else {
            @unlink($expRcState);
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ الصيغة غير صحيحة. أرسل: `YYYY-MM-DD YYYY-MM-DD`", 'parse_mode' => 'Markdown']);
        }
        return;
    }

    logWebhook($chatId, $text, $firstName, $lastName);

    if ($text === '/start') {
        savePendingChatId($pdo, $chatId);
        $existingUser = getUserByChatId($pdo, $chatId);
        if ($existingUser) {
            $welcome = buildRoleWelcome($existingUser, $firstName);
            $keyboard = buildRoleKeyboard($existingUser, $pdo, $chatId);
            sendTelegram('sendMessage', [
                'chat_id' => $chatId,
                'text' => $welcome,
                'parse_mode' => 'Markdown',
                'reply_markup' => $keyboard
            ]);
        } else {
            $keyboard = json_encode([
                'keyboard' => [[[
                    'text' => '📱 مشاركة رقم الهاتف',
                    'request_contact' => true
                ]]],
                'resize_keyboard' => true,
                'one_time_keyboard' => true
            ]);
            $msg = "السلام عليكم و رحمة الله و بركاته\n\n" . getTimeGreeting() . " {$firstName} {$lastName} 👋\n";
            $msg .= "للبدء في بوت *" . getClinicDisplayName() . "* 🏥\n\n";
            $msg .= "📱 للاستفادة من جميع الخدمات، الرجاء مشاركة رقم هاتفك أولاً بالضغط على الزر أدناه.";
            sendTelegram('sendMessage', [
                'chat_id' => $chatId,
                'text' => $msg,
                'parse_mode' => 'Markdown',
                'reply_markup' => $keyboard
            ]);
        }
    } elseif ($text === '/phone') {
        $user = findUserByPhone($pdo, $phoneNumber);
        if ($user) {
            linkUser($pdo, $user, $chatId);
            $roleText = '';
            if ($user['type'] === 'PATIENT') {
                $roleText = 'ستصلك تذكيرات مواعيدك';
            } elseif ($user['employee_type'] === 'DOCTOR') {
                $roleText = 'ستصلك تقارير مواعيدك اليومية';
            } else {
                $roleText = 'ستصلك إشعارات العمل';
            }
            $removeKeyboard = json_encode(['remove_keyboard' => true]);
            sendTelegram('sendMessage', [
                'chat_id' => $chatId,
                'text' => "✅ تم التحقق من هويتك!\n\nمرحبا {$user['first_name']} 🙋‍♂️\nتم ربط حساب تليجرام الخاص بك بنجاح.\n{$roleText} عبر هذه المحادثة.\n\nشكراً لثقتكم 💙\n*" . getClinicDisplayName() . "* 🏥",
                'parse_mode' => 'Markdown',
                'reply_markup' => $removeKeyboard
            ]);
            $welcome = buildRoleWelcome($user, $firstName);
            $keyboard = buildRoleKeyboard($user, $pdo, $chatId);
            sendTelegram('sendMessage', [
                'chat_id' => $chatId,
                'text' => $welcome,
                'parse_mode' => 'Markdown',
                'reply_markup' => $keyboard
            ]);
        } else {
            $removeKeyboard = json_encode(['remove_keyboard' => true]);
            sendTelegram('sendMessage', [
                'chat_id' => $chatId,
                'text' => "⚠️ لم نتمكن من العثور على رقم هاتفك في قاعدة البيانات.\n\nيرجى التواصل مع الاستقبال لتسجيل رقمك أولاً، أو التأكد من أن رقم الهاتف المسجل في تليجرام هو نفسه رقمك في العيادة.\n\n🆔 Chat ID الخاص بك:\n`{$chatId}`\n\nيمكنك إعطاء هذا الرقم لموظف الاستقبال لربط حسابك يدوياً.",
                'parse_mode' => 'Markdown',
                'reply_markup' => $removeKeyboard
            ]);
        }
    } elseif ($text === '/chatid') {
        sendTelegram('sendMessage', [
            'chat_id' => $chatId,
            'text' => "🆔 Chat ID الخاص بك:\n`{$chatId}`",
            'parse_mode' => 'Markdown'
        ]);
    } elseif (preg_match('#^/role(?:\s+(\S+))?\s*$#iu', $text, $rm)) {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user) {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ يجب ربط حسابك أولاً.\nأرسل /start", 'parse_mode' => 'Markdown']);
        } else {
            $req = strtoupper(trim($rm[1] ?? ''));
            $valid = ['ADMIN', 'ACCOUNTANT', 'MEDICAL', 'DOCTOR', 'EMPLOYEE', 'PATIENT', 'RESET', 'OFF'];
            $f = sys_get_temp_dir() . '/menu_role_' . $chatId . '.json';
            if ($req === '' || $req === 'RESET' || $req === 'OFF') {
                @unlink($f);
                $keyboard = buildRoleKeyboard($user, $pdo, $chatId);
                sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "✅ عدت القائمة إلى النوع الافتراضي لدورك.", 'parse_mode' => 'Markdown', 'reply_markup' => $keyboard]);
            } elseif (!in_array($req, $valid, true)) {
                sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ الأدوار المتاحة:\n`/role ADMIN`\n`/role ACCOUNTANT`\n`/role DOCTOR`\n`/role EMPLOYEE`\n`/role PATIENT`\n`/role` للإعادة للوضع العادي.", 'parse_mode' => 'Markdown']);
            } else {
                $roleMap = ['DOCTOR' => 'MEDICAL'];
                $stored = $roleMap[$req] ?? $req;
                @file_put_contents($f, json_encode(['role' => $stored, 'ts' => time()]));
                $keyboard = buildRoleKeyboard($user, $pdo, $chatId);
                $names = ['ADMIN' => 'الإدارة', 'ACCOUNTANT' => 'المحاسب', 'MEDICAL' => 'الطاقم الطبي', 'EMPLOYEE' => 'الموظف', 'PATIENT' => 'المريض'];
                sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "✅ تم تبديل القائمة إلى *" . ($names[$stored] ?? $stored) . "* لمعاينة الأزرار.\n\n*ملاحظة:* `/role` لاستعادة القائمة الافتراضية.", 'parse_mode' => 'Markdown', 'reply_markup' => $keyboard]);
            }
        }
    } elseif ($text === '/القائمة' || $text === '/menu' || $text === '/mainmenu') {
        $user = getUserByChatId($pdo, $chatId);
        if ($user) {
            if (!verifyUserPhone($pdo, $chatId, $user)) return;
            $welcome = buildRoleWelcome($user, $firstName);
            $keyboard = buildRoleKeyboard($user, $pdo, $chatId);
            sendTelegram('sendMessage', [
                'chat_id' => $chatId,
                'text' => $welcome,
                'parse_mode' => 'Markdown',
                'reply_markup' => $keyboard
            ]);
        } else {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ يجب ربط حسابك أولاً.\nأرسل /start", 'parse_mode' => 'Markdown']);
        }
    } elseif (in_array($text, ['/مواعيدي', '/appointments', '/myappointments'])) {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user || $user['type'] !== 'PATIENT') {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ هذه الخدمة للمرضى فقط.\nأرسل /start", 'parse_mode' => 'Markdown']);
        } else {
            if (!verifyUserPhone($pdo, $chatId, $user)) return;
            $apps = getUpcomingAppointments($pdo, $user['id']);
            if (empty($apps)) {
                sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "👋 {$user['first_name']}،\n\nلا توجد مواعيد قادمة لك حالياً ✅\n\n*" . getClinicDisplayName() . "* 🏥", 'parse_mode' => 'Markdown']);
            } else {
                $msg = "📋 *مواعيدك القادمة* 📋\n\nمرحبا {$user['first_name']}، إليك مواعيدك القادمة:\n\n";
                foreach ($apps as $a) {
                    $msg .= "━━━━━━━━━━━━━━━━\n📅 " . formatDateAr($a['appointment_date']) . "\n🕐 " . formatTimeAr($a['appointment_time']) . "\n👨‍⚕️ د.{$a['doc_first']} {$a['doc_last']}\n🏥 {$a['service_name_ar']}";
                    if (!empty($a['service_name']) && $a['service_name'] !== $a['service_name_ar']) $msg .= " / {$a['service_name']}";
                    $msg .= "\n📍 {$a['department_name']}";
                    if ($a['status'] === 'CONFIRMED') $msg .= "\n✅ مؤكد";
                }
                $msg .= "\n━━━━━━━━━━━━━━━━\n\n*" . getClinicDisplayName() . "* 🏥";
                sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
            }
        }
    } elseif (in_array($text, ['/حسابي', '/account', '/myaccount'])) {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user || $user['type'] !== 'PATIENT') {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ هذه الخدمة للمرضى فقط.\nأرسل /start", 'parse_mode' => 'Markdown']);
        } else {
            if (!verifyUserPhone($pdo, $chatId, $user)) return;
            $account = getPatientAccount($pdo, $user['id']);
            $s = $account['summary'];
            $c = $account['credit'] ?? null;
            $msg = "💰 *حسابي المالي* 💰\n\nمرحبا {$user['first_name']}، إليك ملخص حسابك:\n\n━━━━━━━━━━━━━━━━\n📊 إجمالي الفواتير: *{$s['invoice_count']}*\n💵 إجمالي المبالغ: *" . formatCurrency($s['total_billed']) . "*\n✅ تم دفعه: *" . formatCurrency($s['total_paid']) . "*\n⚠️ المتبقي: *" . formatCurrency($s['total_remaining']) . "*" . ($s['total_remaining'] > 0 ? " 🔴" : " 🟢");
            if ($c && (float)$c['credit_remaining_usd'] > 0) {
                $msg .= "\n💳 رصيد تحت الحساب (مقدم): *" . number_format((float)$c['credit_remaining_usd'], 2) . " $*";
            }
            $unpaid = array_filter($account['invoices'], fn($inv) => $inv['status'] !== 'PAID');
            if (!empty($unpaid)) {
                $msg .= "\n\n━━━━━━━━━━━━━━━━\n📄 *تفاصيل الفواتير غير المدفوعة:*\n";
                foreach ($unpaid as $inv) {
                    $icon = $inv['status'] === 'PAID' ? '✅' : ($inv['status'] === 'PARTIAL' ? '⚠️' : '📄');
                    $msg .= "\n{$icon} {$inv['invoice_number']}\n   📅 " . formatDateAr($inv['invoice_date']) . "\n   💵 " . formatCurrency($inv['total_amount']);
                    if ($inv['remaining_amount'] > 0 && $inv['remaining_amount'] < $inv['total_amount']) $msg .= " (مدفوع: {$inv['paid_amount']} | باقي: {$inv['remaining_amount']})";
                    elseif ($inv['remaining_amount'] <= 0) $msg .= " ✅ مدفوع بالكامل";
                    else $msg .= " (باقي: {$inv['remaining_amount']})";
                }
            }
            $msg .= "\n━━━━━━━━━━━━━━━━\n\n*" . getClinicDisplayName() . "* 🏥";
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
        }
    } elseif (in_array($text, ['/تحديد موعد', '/book', '/حجز'])) {
        $user = getUserByChatId($pdo, $chatId);
        if ($user && !verifyUserPhone($pdo, $chatId, $user)) return;
        clearSession($pdo, $chatId);
        handleBookingMessage($pdo, $chatId, $text, $firstName);
    } elseif (in_array($text, ['/invoice_reminders', '/تذكيرات_الفواتير', '/فواتير_معلقة'])) {
        $user = getUserByChatId($pdo, $chatId);
        if ($user && !verifyUserPhone($pdo, $chatId, $user)) return;
        handleCallback($pdo, $chatId, 'emp_invoice_reminders', $firstName);
    } else {
        $session = getSession($pdo, $chatId);
        if ($session) {
            handleBookingMessage($pdo, $chatId, $text, $firstName);
        } else {
            $user = getUserByChatId($pdo, $chatId);
            if ($user) {
                if (!verifyUserPhone($pdo, $chatId, $user)) return;
                $welcome = buildRoleWelcome($user, $firstName);
                $keyboard = buildRoleKeyboard($user, $pdo, $chatId);
                sendTelegram('sendMessage', [
                    'chat_id' => $chatId,
                    'text' => "👋 مرحبا {$firstName}!\n\nلست متأكداً مما تقصد 🤔\nاستخدم القائمة الرئيسية 👇",
                    'parse_mode' => 'Markdown',
                    'reply_markup' => $keyboard
                ]);
            } else {
                sendTelegram('sendMessage', [
                    'chat_id' => $chatId,
                    'text' => "👋 مرحبا {$firstName}!\n\nلست متأكداً مما تقصد 🤔\n\n• /start - للاشتراك في الخدمات\n• /تحديد موعد - لحجز موعد جديد\n• /chatid - لمعرفة Chat ID الخاص بك",
                    'parse_mode' => 'Markdown'
                ]);
            }
        }
    }
}

function handleCallback($pdo, $chatId, $callbackData, $firstName) {
    // العودة للقائمة الرئيسية
    if ($callbackData === 'menu_back') {
        sendRoleMenu($pdo, $chatId, "اختر من القائمة 👇", false);
        return;
    }

    // فحص مركزي لصلاحية الأمر الحساس قبل أي معالجة (دفاع إضافي حتى لو ظهر الزر خطأً)
    $actor = getUserByChatId($pdo, $chatId);
    if ($actor && !mmcTelegramCallbackAllowed($callbackData, $actor['role'])) {
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ هذا الأمر غير متاح لدورك الحالي.\n\n*" . getClinicDisplayName() . "* 🏥", 'parse_mode' => 'Markdown']);
        return;
    }

    // القوائم الفرعية: إن كان الـ callback أمراً رئيسياً وله قوائم فرعية نعرضها
    $parentCmd = findParentCommandByCallback($pdo, $callbackData);
    if ($parentCmd) {
        $user = getUserByChatId($pdo, $chatId);
        $roleType = $user ? resolveMenuRoleType($user, $chatId) : 'EMPLOYEE';
        $children = getTelegramSubmenu($pdo, $parentCmd['command_key'], $roleType);
        if (!empty($children)) {
            sendSubmenu($pdo, $chatId, $parentCmd, $children);
            return;
        }
    }

    // Patient callbacks
    if ($callbackData === 'menu_appointments') {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user || $user['type'] !== 'PATIENT') {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ هذه الخدمة للمرضى فقط.\nأرسل /start", 'parse_mode' => 'Markdown']);
            return;
        }
        if (!verifyUserPhone($pdo, $chatId, $user)) return;
        $apps = getUpcomingAppointments($pdo, $user['id']);
        if (empty($apps)) {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "👋 {$user['first_name']}،\n\nلا توجد مواعيد قادمة لك حالياً ✅\n\n*" . getClinicDisplayName() . "* 🏥", 'parse_mode' => 'Markdown']);
        } else {
            $msg = "📋 *مواعيدك القادمة* 📋\n\nمرحبا {$user['first_name']}، إليك مواعيدك القادمة:\n\n";
            foreach ($apps as $a) {
                $msg .= "━━━━━━━━━━━━━━━━\n📅 " . formatDateAr($a['appointment_date']) . "\n🕐 " . formatTimeAr($a['appointment_time']) . "\n👨‍⚕️ د.{$a['doc_first']} {$a['doc_last']}\n🏥 {$a['service_name_ar']}";
                if (!empty($a['service_name']) && $a['service_name'] !== $a['service_name_ar']) $msg .= " / {$a['service_name']}";
                $msg .= "\n📍 {$a['department_name']}";
                if ($a['status'] === 'CONFIRMED') $msg .= "\n✅ مؤكد";
            }
            $msg .= "\n━━━━━━━━━━━━━━━━\n\n*" . getClinicDisplayName() . "* 🏥";
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
        }
        return;
    }

    if ($callbackData === 'menu_account') {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user || $user['type'] !== 'PATIENT') {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ هذه الخدمة للمرضى فقط.\nأرسل /start", 'parse_mode' => 'Markdown']);
            return;
        }
        if (!verifyUserPhone($pdo, $chatId, $user)) return;
        $account = getPatientAccount($pdo, $user['id']);
        $s = $account['summary'];
        $c = $account['credit'] ?? null;
        $msg = "💰 *حسابي المالي* 💰\n\nمرحبا {$user['first_name']}، إليك ملخص حسابك:\n\n━━━━━━━━━━━━━━━━\n📊 إجمالي الفواتير: *{$s['invoice_count']}*\n💵 إجمالي المبالغ: *" . formatCurrency($s['total_billed']) . "*\n✅ تم دفعه: *" . formatCurrency($s['total_paid']) . "*\n⚠️ المتبقي: *" . formatCurrency($s['total_remaining']) . "*" . ($s['total_remaining'] > 0 ? " 🔴" : " 🟢");
        if ($c && (float)$c['credit_remaining_usd'] > 0) {
            $msg .= "\n💳 رصيد تحت الحساب (مقدم): *" . number_format((float)$c['credit_remaining_usd'], 2) . " $*";
        }
        $unpaid = array_filter($account['invoices'], fn($inv) => $inv['status'] !== 'PAID');
        if (!empty($unpaid)) {
            $msg .= "\n\n━━━━━━━━━━━━━━━━\n📄 *تفاصيل الفواتير غير المدفوعة:*\n";
            foreach ($unpaid as $inv) {
                $icon = $inv['status'] === 'PAID' ? '✅' : ($inv['status'] === 'PARTIAL' ? '⚠️' : '📄');
                $msg .= "\n{$icon} {$inv['invoice_number']}\n   📅 " . formatDateAr($inv['invoice_date']) . "\n   💵 " . formatCurrency($inv['total_amount']);
                if ($inv['remaining_amount'] > 0 && $inv['remaining_amount'] < $inv['total_amount']) $msg .= " (مدفوع: {$inv['paid_amount']} | باقي: {$inv['remaining_amount']})";
                elseif ($inv['remaining_amount'] <= 0) $msg .= " ✅ مدفوع بالكامل";
                else $msg .= " (باقي: {$inv['remaining_amount']})";
            }
        }
        $msg .= "\n━━━━━━━━━━━━━━━━\n\n*" . getClinicDisplayName() . "* 🏥";
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
        return;
    }

    if ($callbackData === 'menu_book') {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user || $user['type'] !== 'PATIENT') {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ هذه الخدمة للمرضى فقط.\nأرسل /start", 'parse_mode' => 'Markdown']);
            return;
        }
        if (!verifyUserPhone($pdo, $chatId, $user)) return;
        clearSession($pdo, $chatId);
        handleBookingMessage($pdo, $chatId, '/تحديد موعد', $firstName);
        return;
    }

    // ===== المواعيد الموحّدة (حسب الفترة) =====
    if (in_array($callbackData, ['appt_today', 'appt_yesterday', 'appt_tomorrow', 'appt_week', 'appt_month', 'appt_lastmonth', 'appt_range'])) {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user) { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ أرسل /start أولاً", 'parse_mode' => 'Markdown']); return; }
        if (!verifyUserPhone($pdo, $chatId, $user)) return;

        if ($callbackData === 'appt_range') {
            @file_put_contents(sys_get_temp_dir() . '/appt_range_' . $chatId . '.json', json_encode(['ts' => time()]));
            sendTelegram('sendMessage', [
                'chat_id' => $chatId,
                'text' => "📅 أرسل الفترة بالصيغة:\n`YYYY-MM-DD YYYY-MM-DD`\nمثال: 2026-07-01 2026-07-31",
                'parse_mode' => 'Markdown'
            ]);
            return;
        }

        $range = kashfRangeFromPreset($callbackData);
        if (!$range) { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ فترة غير معروفة", 'parse_mode' => 'Markdown']); return; }
        sendAppointmentsPeriod($pdo, $chatId, $user, $range['from'], $range['to'], kashfLabel($callbackData));
        return;
    }

    // ===== التقرير المالي الموحّد (حسب الفترة) — للمحاسب =====
    if (in_array($callbackData, ['rev_daily', 'rev_weekly', 'rev_monthly', 'rev_custom'])) {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user) { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ أرسل /start أولاً", 'parse_mode' => 'Markdown']); return; }
        if (($user['employee_type'] ?? '') !== 'ACCOUNTANT') { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ هذه الخدمة للمحاسب فقط.", 'parse_mode' => 'Markdown']); return; }
        if (!verifyUserPhone($pdo, $chatId, $user)) return;

        if ($callbackData === 'rev_custom') {
            @file_put_contents(sys_get_temp_dir() . '/rev_custom_' . $chatId . '.json', json_encode(['ts' => time()]));
            sendTelegram('sendMessage', [
                'chat_id' => $chatId,
                'text' => "📅 أرسل الفترة بالصيغة:\n`YYYY-MM-DD YYYY-MM-DD`\nمثال: 2026-07-01 2026-07-31",
                'parse_mode' => 'Markdown'
            ]);
            return;
        }

        $today = date('Y-m-d');
        switch ($callbackData) {
            case 'rev_daily':   $from = $today; $to = $today; $label = 'اليوم'; break;
            case 'rev_weekly':
            // أسبوع السبت-الجمعة
            $dayOfWeek = (int)date('N');
            if ($dayOfWeek == 6) { $weekStart = date('Y-m-d'); }
            elseif ($dayOfWeek == 7) { $weekStart = date('Y-m-d', strtotime('yesterday')); }
            else { $weekStart = date('Y-m-d', strtotime('last saturday')); }
            $from = $weekStart; $to = date('Y-m-d', strtotime($weekStart . ' +6 days'));
            $label = 'هذا الأسبوع'; break;
            case 'rev_monthly': $m = date('Y-m'); $from = "{$m}-01"; $to = date('Y-m-t', strtotime("{$m}-01")); $label = 'هذا الشهر'; break;
            default:            $from = $today; $to = $today; $label = 'مخصص';
        }
        sendRevenueReport($pdo, $chatId, $from, $to, $label);
        return;
    }

    // إدخال تقرير الإيرادات (سندات القبض) — للمحاسب
    if ($callbackData === 'rev_receipts') {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user) { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ أرسل /start أولاً", 'parse_mode' => 'Markdown']); return; }
        if (($user['employee_type'] ?? '') !== 'ACCOUNTANT') { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ هذه الخدمة للمحاسب فقط.", 'parse_mode' => 'Markdown']); return; }
        if (!verifyUserPhone($pdo, $chatId, $user)) return;
        @file_put_contents(sys_get_temp_dir() . '/rev_receipts_' . $chatId . '.json', json_encode(['ts' => time()]));
        sendTelegram('sendMessage', [
            'chat_id' => $chatId,
            'text' => "📥 *تقرير الإيرادات*\n📅 أرسل الفترة بالصيغة:\n`YYYY-MM-DD YYYY-MM-DD`\nمثال: 2026-07-01 2026-07-31",
            'parse_mode' => 'Markdown'
        ]);
        return;
    }

    // ===== تقارير المصروفات — للمحاسب =====
    if (in_array($callbackData, ['exp_daily', 'exp_weekly', 'exp_monthly', 'exp_custom'])) {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user) { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ أرسل /start أولاً", 'parse_mode' => 'Markdown']); return; }
        if (($user['employee_type'] ?? '') !== 'ACCOUNTANT') { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ هذه الخدمة للمحاسب فقط.", 'parse_mode' => 'Markdown']); return; }
        if (!verifyUserPhone($pdo, $chatId, $user)) return;

        if ($callbackData === 'exp_custom') {
            @file_put_contents(sys_get_temp_dir() . '/exp_custom_' . $chatId . '.json', json_encode(['ts' => time()]));
            sendTelegram('sendMessage', [
                'chat_id' => $chatId,
                'text' => "📅 أرسل الفترة بالصيغة:\n`YYYY-MM-DD YYYY-MM-DD`\nمثال: 2026-07-01 2026-07-31",
                'parse_mode' => 'Markdown'
            ]);
            return;
        }

        $today = date('Y-m-d');
        switch ($callbackData) {
            case 'exp_daily':   $from = $today; $to = $today; $label = 'اليوم'; break;
            case 'exp_weekly':
            // أسبوع السبت-الجمعة
            $dayOfWeek = (int)date('N');
            if ($dayOfWeek == 6) { $weekStart = date('Y-m-d'); }
            elseif ($dayOfWeek == 7) { $weekStart = date('Y-m-d', strtotime('yesterday')); }
            else { $weekStart = date('Y-m-d', strtotime('last saturday')); }
            $from = $weekStart; $to = date('Y-m-d', strtotime($weekStart . ' +6 days'));
            $label = 'هذا الأسبوع'; break;
            case 'exp_monthly': $m = date('Y-m'); $from = "{$m}-01"; $to = date('Y-m-t', strtotime("{$m}-01")); $label = 'هذا الشهر'; break;
            default:            $from = $today; $to = $today; $label = 'مخصص';
        }
        sendExpensesReport($pdo, $chatId, $from, $to, $label);
        return;
    }

    if ($callbackData === 'exp_receipts') {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user) { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ أرسل /start أولاً", 'parse_mode' => 'Markdown']); return; }
        if (($user['employee_type'] ?? '') !== 'ACCOUNTANT') { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ هذه الخدمة للمحاسب فقط.", 'parse_mode' => 'Markdown']); return; }
        if (!verifyUserPhone($pdo, $chatId, $user)) return;
        @file_put_contents(sys_get_temp_dir() . '/exp_receipts_' . $chatId . '.json', json_encode(['ts' => time()]));
        sendTelegram('sendMessage', [
            'chat_id' => $chatId,
            'text' => "🧾 *تقرير المصروفات*\n📅 أرسل الفترة بالصيغة:\n`YYYY-MM-DD YYYY-MM-DD`\nمثال: 2026-07-01 2026-07-31",
            'parse_mode' => 'Markdown'
        ]);
        return;
    }

    // ===== تقرير الخلاصة اليومية (Excel) — للمحاسب والإداري =====
    if (in_array($callbackData, ['fin_today', 'fin_yesterday', 'fin_week', 'fin_month'])) {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user) { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ أرسل /start أولاً", 'parse_mode' => 'Markdown']); return; }
        if (!in_array($user['employee_type'] ?? '', ['ACCOUNTANT', 'ADMIN', 'SUPER_ADMIN'])) {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ هذه الخدمة للمحاسب والإداري فقط.", 'parse_mode' => 'Markdown']);
            return;
        }
        if (!verifyUserPhone($pdo, $chatId, $user)) return;

        $today = date('Y-m-d');
        switch ($callbackData) {
            case 'fin_today':     $from = $today; $to = $today; $label = 'اليوم'; break;
            case 'fin_yesterday': $from = date('Y-m-d', strtotime('-1 day')); $to = $from; $label = 'الأمس'; break;
            case 'fin_week':      $from = date('Y-m-d', strtotime('-' . ((date('N') - 6 + 7) % 7) . ' days')); $to = $today; $label = 'هذا الأسبوع'; break;
            case 'fin_month':     $m = date('Y-m'); $from = "{$m}-01"; $to = date('Y-m-t', strtotime("{$m}-01")); $label = 'هذا الشهر'; break;
            default:              $from = $today; $to = $today; $label = 'مخصص';
        }

        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⏳ جارٍ تجهيز الخلاصة اليومية ({$label})..."]);

        try {
            list($cd, $revByMethod, $expByCat, $invRep, $supRep) = buildFinancialIncomeStatementData($pdo, $from, $to, []);
            $xlsx = generateFinancialExcelFile('income_statement', $from, $to, $cd, $revByMethod, $expByCat, $invRep, $supRep);
            if (!$xlsx) {
                sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ تعذّر توليد الملف (مكتبة PhpSpreadsheet غير متوفرة).", 'parse_mode' => 'Markdown']);
                return;
            }
            $caption = "📊 الخلاصة اليومية — {$label} ({$from}";
            if ($from !== $to) $caption .= " ← {$to}";
            $caption .= ")\n🏥 " . getClinicDisplayName() . "";
            $res = sendTelegramDocument((int)$chatId, $xlsx, $caption);
            @unlink($xlsx);
            if (!$res) {
                sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ تعذّر إرسال الملف. حاول مجددًا.", 'parse_mode' => 'Markdown']);
            }
        } catch (Exception $e) {
            error_log("خطأ في تقرير الخلاصة المالية عبر البوت: " . $e->getMessage());
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "❌ حدث خطأ أثناء تجهيز التقرير.", 'parse_mode' => 'Markdown']);
        }
        return;
    }

    // Doctor callbacks

    if ($callbackData === 'med_schedule') {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user || !in_array($user['employee_type'] ?? '', ['DOCTOR', 'NURSE', 'TECHNICIAN', 'LAB_TECH'])) {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ هذه الخدمة للطاقم الطبي فقط.", 'parse_mode' => 'Markdown']);
            return;
        }
        $schedule = getDoctorSchedule($pdo, $user['id']);
        if (empty($schedule)) {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ لم يتم تحديد جدول دوام لك بعد.\nيرجى مراجعة الإدارة.", 'parse_mode' => 'Markdown']);
        } else {
            $msg = "⏰ *جدول الدوام* ⏰\n\nمرحبا د.{$user['first_name']}، جدول دوامك الأسبوعي:\n\n";
            foreach ($schedule as $s) {
                $dayName = formatDayAr($s['day_of_week']);
                $start = $s['start_time'] ? formatTimeAr($s['start_time']) : '--';
                $end = $s['end_time'] ? formatTimeAr($s['end_time']) : '--';
                $active = $s['is_active'] ? '✅' : '❌';
                $msg .= "{$active} {$dayName}: {$start} - {$end}\n";
            }
            $msg .= "\n*" . getClinicDisplayName() . "* 🏥";
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
        }
        return;
    }

    if ($callbackData === 'doc_waiting') {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user || $user['employee_type'] !== 'DOCTOR') {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ هذه الخدمة للأطباء فقط.", 'parse_mode' => 'Markdown']);
            return;
        }
        $patients = getWaitingPatients($pdo, $user['id']);
        if (empty($patients)) {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "✅ لا يوجد مرضى في الانتظار حالياً.\n\n*" . getClinicDisplayName() . "* 🏥", 'parse_mode' => 'Markdown']);
        } else {
            $msg = "👥 *المرضى المنتظرون* 👥\n\n";
            $msg .= "عددهم: *" . count($patients) . "*\n\n";
            foreach ($patients as $p) {
                $msg .= "━━━━━━━━━━━━━━━━\n";
                $msg .= "🕐 {$p['appointment_time']}\n";
                $msg .= "👤 {$p['first_name']} {$p['last_name']}\n";
                if ($p['phone']) $msg .= "📞 {$p['phone']}\n";
                if ($p['service_name_ar']) $msg .= "🏥 {$p['service_name_ar']}\n";
            }
            $msg .= "━━━━━━━━━━━━━━━━\n\n*" . getClinicDisplayName() . "* 🏥";
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
        }
        return;
    }

    // Employee callbacks
    if ($callbackData === 'emp_schedule') {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user || $user['type'] !== 'EMPLOYEE') {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ هذه الخدمة للموظفين فقط.", 'parse_mode' => 'Markdown']);
            return;
        }
        $schedule = getEmployeeSchedule($pdo, $user['id']);
        if (empty($schedule)) {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ لم يتم تحديد جدول دوام لك بعد.", 'parse_mode' => 'Markdown']);
        } else {
            $msg = "📅 *جدول الدوام* 📅\n\nمرحبا {$user['first_name']}، جدول دوامك الأسبوعي:\n\n";
            foreach ($schedule as $s) {
                $dayName = formatDayAr($s['day_of_week']);
                $start = $s['start_time'] ? formatTimeAr($s['start_time']) : '--';
                $end = $s['end_time'] ? formatTimeAr($s['end_time']) : '--';
                $active = $s['is_active'] ? '✅' : '❌';
                $msg .= "{$active} {$dayName}: {$start} - {$end}\n";
            }
            $msg .= "\n*" . getClinicDisplayName() . "* 🏥";
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
        }
        return;
    }

    if ($callbackData === 'emp_notifications') {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user || $user['type'] !== 'EMPLOYEE') {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ هذه الخدمة للموظفين فقط.", 'parse_mode' => 'Markdown']);
            return;
        }
        $stmt = $pdo->prepare("
            SELECT n.title, n.message, n.created_at, n.type
            FROM notifications n
            JOIN notification_tracking nt ON n.id = nt.notification_id
            WHERE nt.employee_id = ? AND DATE(n.created_at) = CURDATE()
            ORDER BY n.created_at DESC
            LIMIT 20
        ");
        $stmt->execute([$user['id']]);
        $notifs = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($notifs)) {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "🔔 لا توجد إشعارات اليوم.\n\n*" . getClinicDisplayName() . "* 🏥", 'parse_mode' => 'Markdown']);
        } else {
            $msg = "🔔 *إشعارات اليوم* 🔔\n\nلديك *" . count($notifs) . "* إشعارات:\n\n";
            foreach ($notifs as $n) {
                $typeIcon = $n['type'] === 'important' ? '🔴' : '📌';
                $msg .= "━━━━━━━━━━━━━━━━\n";
                $msg .= "{$typeIcon} *{$n['title']}*\n";
                $msg .= "{$n['message']}\n";
                $msg .= "🕐 {$n['created_at']}\n";
            }
            $msg .= "━━━━━━━━━━━━━━━━\n\n*" . getClinicDisplayName() . "* 🏥";
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
        }
        return;
    }

    // Invoice reminders - إجراءات مكتملة ليس لها فاتورة وغير مجانية
    if ($callbackData === 'emp_invoice_reminders') {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user || $user['type'] !== 'EMPLOYEE') {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ هذه الخدمة للموظفين فقط.", 'parse_mode' => 'Markdown']);
            return;
        }
        $stmt = $pdo->prepare("
            SELECT vp.id, vp.final_price, vp.quantity,
                   s.service_name_ar,
                   pv.visit_date, pv.id as visit_id,
                   CONCAT(pt.first_name, ' ', pt.last_name) as patient_name,
                   CONCAT(e2.first_name, ' ', e2.last_name) as doctor_name,
                   d.department_name
            FROM visit_procedures vp
            JOIN patient_visits pv ON vp.visit_id = pv.id AND pv.deleted_at IS NULL
            JOIN patients pt ON pv.patient_id = pt.id AND pt.deleted_at IS NULL
            JOIN services s ON vp.service_id = s.id AND s.deleted_at IS NULL
            JOIN departments d ON s.department_id = d.id AND d.deleted_at IS NULL
            LEFT JOIN employees e2 ON vp.doctor_id = e2.id
            WHERE vp.deleted_at IS NULL
              AND vp.status = 'COMPLETED'
              AND vp.is_billed = 0
              AND vp.final_price > 0
              AND d.id IN (SELECT department_id FROM employee_departments WHERE employee_id = ? AND is_active = 1)
            ORDER BY pv.visit_date DESC, vp.id
            LIMIT 20
        ");
        $stmt->execute([$user['id']]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($rows)) {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "✅ *لا توجد إجراءات بدون فاتورة* ✅\n\nجميع الإجراءات مكتملة بالفواتير.\n\n*" . getClinicDisplayName() . "* 🏥", 'parse_mode' => 'Markdown']);
        } else {
            $msg = "🔔 *الإجراءات بدون فاتورة* 🔔\n\nعددها: *" . count($rows) . "*\n\n";
            foreach ($rows as $r) {
                $total = (float)$r['final_price'] * (int)$r['quantity'];
                $msg .= "━━━━━━━━━━━━━━━━\n";
                $msg .= "🩺 *{$r['service_name_ar']}*\n";
                $msg .= "👤 {$r['patient_name']}\n";
                $msg .= "👨‍⚕️ {$r['doctor_name']}\n";
                $msg .= "🏥 {$r['department_name']}\n";
                $msg .= "📅 " . formatDateAr($r['visit_date']) . "\n";
                $msg .= "💵 المبلغ: \$" . number_format($total, 2) . "\n";
            }
            $msg .= "━━━━━━━━━━━━━━━━\n\n*" . getClinicDisplayName() . "* 🏥";
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
        }
        return;
    }

    // Doctor account summary
    if ($callbackData === 'doc_account') {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user) { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ أرسل /start أولاً", 'parse_mode' => 'Markdown']); return; }
        if (!verifyUserPhone($pdo, $chatId, $user)) return;
        
        // جلب نسب العمولة حسب القسم
        $rates = [];
        $stmtR = $pdo->prepare("SELECT department_id, commission_rate FROM employee_departments WHERE employee_id = ? AND is_active = 1");
        $stmtR->execute([$user['id']]);
        while ($r = $stmtR->fetch()) $rates[(int)$r['department_id']] = (float)$r['commission_rate'];
        
        $month = date('m'); $year = date('Y');
        $first_day = "{$year}-{$month}-01";
        
        // جلب الإيرادات والمدفوعات موزعة حسب القسم
        $stmt = $pdo->prepare("
            SELECT s.department_id, d.department_name,
                   COALESCE(SUM(ii.total_price * (i.paid_amount / NULLIF(i.total_amount, 0))), 0) as dept_paid,
                   COALESCE(SUM(ii.total_price), 0) as dept_total,
                   COUNT(DISTINCT i.id) as invoices_count
            FROM invoices i
            JOIN patient_visits pv ON i.visit_id = pv.id
            JOIN invoice_items ii ON ii.invoice_id = i.id
            JOIN services s ON ii.service_id = s.id
            JOIN departments d ON s.department_id = d.id
            WHERE pv.doctor_id = ? AND MONTH(i.invoice_date) = ? AND YEAR(i.invoice_date) = ? AND i.status != 'CANCELLED' AND i.deleted_at IS NULL
            GROUP BY s.department_id, d.department_name
        ");
        $stmt->execute([$user['id'], $month, $year]);
        $depts = $stmt->fetchAll();
        
        if (empty($depts)) {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "💰 *كشف حساب - " . formatMonthAr($month) . " {$year}*\n\nلا توجد فواتير لهذا الشهر.\n\n*" . getClinicDisplayName() . "* 🏥", 'parse_mode' => 'Markdown']);
            return;
        }
        
        $totalRevenue = array_sum(array_column($depts, 'dept_total'));
        $totalPaid = array_sum(array_column($depts, 'dept_paid'));
        $remaining = $totalRevenue - $totalPaid;
        $totalCommissions = 0;
        
        // جلب حالة صرف الراتب للشهر (مدفوع كلياً/جزئياً/معلق)
        $salaryStatus = '';
        $stmtS = $pdo->prepare("SELECT status, net_salary, COALESCE(paid_amount,0) as paid_amount FROM salary_payments WHERE employee_id = ? AND salary_month = ? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1");
        $stmtS->execute([$user['id'], $first_day]);
        $salaryRow = $stmtS->fetch();
        if ($salaryRow) {
            $netSal = (float)$salaryRow['net_salary'];
            $paidSal = (float)$salaryRow['paid_amount'];
            $remSal = $netSal - $paidSal;
            if ($salaryRow['status'] === 'PAID' || ($netSal > 0 && $paidSal >= $netSal)) {
                $salaryStatus = "\n✅ *الراتب: مدفوع كلياً* 💰";
            } elseif ($paidSal > 0) {
                $salaryStatus = "\n⚠️ *الراتب: مدفوع جزئياً* (\$" . number_format($paidSal, 2) . " من \$" . number_format($netSal, 2) . ")";
            } else {
                $salaryStatus = "\n⏳ *الراتب: لم يصرف بعد*";
            }
        }
        
        $msg = "💰 *كشف حساب - " . formatMonthAr($month) . " {$year}* 💰\n\n";
        $msg .= "━━━━━━━━━━━━━━━━\n";
        $msg .= "📊 إجمالي الفواتير: *{$depts[0]['invoices_count']}*\n";
        $msg .= "💵 إجمالي الإيرادات: *\$" . number_format($totalRevenue, 2) . "*\n";
        $msg .= "✅ المدفوع: *\$" . number_format($totalPaid, 2) . "*\n";
        $msg .= "⚠️ المتبقي: *\$" . number_format($remaining, 2) . "*\n\n";
        
        $msg .= "📋 *التفاصيل حسب القسم:*\n";
        $msg .= "━━━━━━━━━━━━━━━━\n";
        foreach ($depts as $d) {
            $rate = $rates[(int)$d['department_id']] ?? 0;
            $comm = (float)$d['dept_paid'] * ($rate / 100);
            $totalCommissions += $comm;
            $msg .= "🏥 *{$d['department_name']}*\n";
            $msg .= "   💵 إيرادات: \$" . number_format($d['dept_total'], 2) . "\n";
            $msg .= "   ✅ مدفوع: \$" . number_format($d['dept_paid'], 2) . "\n";
            if ($rate > 0) {
                $msg .= "   📊 عمولة {$rate}%: *\$" . number_format($comm, 2) . "*\n";
            } else {
                $msg .= "   📊 عمولة: *بدون عمولة*\n";
            }
        }
        $msg .= "━━━━━━━━━━━━━━━━\n";
        $msg .= "💰 *إجمالي عمولتك: \$" . number_format($totalCommissions, 2) . "*\n";
        $msg .= "{$salaryStatus}\n";
        $msg .= "━━━━━━━━━━━━━━━━\n\n*" . getClinicDisplayName() . "* 🏥";
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
        return;
    }

    // ===== كشف الحساب الموحّد (حسب الفترة) =====
    if (in_array($callbackData, ['kashf_today', 'kashf_yesterday', 'kashf_week', 'kashf_month', 'kashf_lastmonth', 'kashf_range'])) {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user) { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ أرسل /start أولاً", 'parse_mode' => 'Markdown']); return; }
        if (!verifyUserPhone($pdo, $chatId, $user)) return;

        if ($callbackData === 'kashf_range') {
            @file_put_contents(sys_get_temp_dir() . '/kashf_range_' . $chatId . '.json', json_encode(['ts' => time()]));
            sendTelegram('sendMessage', [
                'chat_id' => $chatId,
                'text' => "📅 أرسل الفترة بالصيغة:\n`YYYY-MM-DD YYYY-MM-DD`\nمثال: 2026-06-01 2026-06-30",
                'parse_mode' => 'Markdown'
            ]);
            return;
        }

        $range = kashfRangeFromPreset($callbackData);
        if (!$range) { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ فترة غير معروفة", 'parse_mode' => 'Markdown']); return; }
        sendKashfPeriod($pdo, $chatId, $user, $range['from'], $range['to'], kashfLabel($callbackData), '💰', kashfIncludesSalary($range['from'], $range['to']));
        return;
    }

// Medical staff today's appointments (doctor's schedule for today)
    if ($callbackData === 'med_today') {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user) { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ أرسل /start أولاً", 'parse_mode' => 'Markdown']); return; }
        if (!verifyUserPhone($pdo, $chatId, $user)) return;
        $today = date('Y-m-d');
        
        $stmt = $pdo->prepare("
            SELECT pv.id, pv.visit_number, pv.checkin_time, pv.visit_type,
                   CONCAT(p.first_name,' ',p.last_name) as patient_name,
                   p.patient_number, p.phone,
                   d.department_name,
                   s.service_name_ar
            FROM patient_visits pv
            JOIN patients p ON pv.patient_id = p.id
            JOIN departments d ON pv.department_id = d.id
            LEFT JOIN visit_services vs ON vs.visit_id = pv.id
            LEFT JOIN services s ON vs.service_id = s.id
            WHERE pv.doctor_id = ? AND pv.visit_date = ? AND pv.status NOT IN ('CANCELLED','COMPLETED')
            ORDER BY pv.checkin_time
        ");
        $stmt->execute([$user['id'], $today]);
        $appts = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        if (empty($appts)) {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "📋 *مواعيد اليوم* (" . formatDateAr($today) . ")\n\nلا توجد مواعيد مجدولة لهذا اليوم.\n\n*" . getClinicDisplayName() . "* 🏥", 'parse_mode' => 'Markdown']);
        } else {
            $msg = "📋 *مواعيد اليوم* (" . count($appts) . " موعد)\n📅 " . formatDateAr($today) . "\n\n";
            foreach ($appts as $a) {
                $time = $a['checkin_time'] ? formatTimeAr($a['checkin_time']) : '--';
                $type = $a['visit_type'] ? $a['visit_type'] : 'كشف';
                $dept = $a['department_name'] ? $a['department_name'] : '';
                $svc = $a['service_name_ar'] ? $a['service_name_ar'] : '';
                $msg .= "━━━━━━━━━━━━━━━━\n";
                $msg .= "🕐 {$time} | {$type}\n";
                $msg .= "👤 {$a['patient_name']} 📁 #{$a['patient_number']}\n";
                if ($a['phone']) $msg .= "📞 {$a['phone']}\n";
                if ($dept) $msg .= "🏥 {$dept}\n";
                if ($svc) $msg .= "🩺 {$svc}\n";
            }
            $msg .= "━━━━━━━━━━━━━━━━\n\n*" . getClinicDisplayName() . "* 🏥";
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
        }
        return;
    }

// Medical staff upcoming appointments (doctor's upcoming appointments)
    if ($callbackData === 'med_appointments') {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user) { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ أرسل /start أولاً", 'parse_mode' => 'Markdown']); return; }
        if (!verifyUserPhone($pdo, $chatId, $user)) return;
        
        $stmt = $pdo->prepare("
            SELECT pv.id, pv.visit_number, pv.visit_date, pv.checkin_time, pv.visit_type,
                   CONCAT(p.first_name,' ',p.last_name) as patient_name,
                   p.patient_number, p.phone,
                   d.department_name,
                   s.service_name_ar
            FROM patient_visits pv
            JOIN patients p ON pv.patient_id = p.id
            JOIN departments d ON pv.department_id = d.id
            LEFT JOIN visit_services vs ON vs.visit_id = pv.id
            LEFT JOIN services s ON vs.service_id = s.id
            WHERE pv.doctor_id = ? AND pv.visit_date >= CURDATE() AND pv.status NOT IN ('CANCELLED','COMPLETED')
            ORDER BY pv.visit_date, pv.checkin_time
            LIMIT 20
        ");
        $stmt->execute([$user['id']]);
        $appts = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        if (empty($appts)) {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "📅 *مواعيدي القادمة*\n\nلا توجد مواعيد قادمة.\n\n*" . getClinicDisplayName() . "* 🏥", 'parse_mode' => 'Markdown']);
        } else {
            $msg = "📅 *مواعيدي القادمة* (" . count($appts) . " موعد)\n\n";
            $currentDate = '';
            foreach ($appts as $a) {
                $dateStr = formatDateAr($a['visit_date']);
                if ($dateStr !== $currentDate) {
                    $currentDate = $dateStr;
                    $msg .= "━━━━━━━━━━━━━━━━\n";
                    $msg .= "📅 *{$dateStr}*\n";
                }
                $time = $a['checkin_time'] ? formatTimeAr($a['checkin_time']) : '--';
                $type = $a['visit_type'] ? $a['visit_type'] : 'كشف';
                $dept = $a['department_name'] ? $a['department_name'] : '';
                $svc = $a['service_name_ar'] ? $a['service_name_ar'] : '';
                $msg .= "🕐 {$time} | {$type}\n";
                $msg .= "👤 {$a['patient_name']} 📁 #{$a['patient_number']}\n";
                if ($a['phone']) $msg .= "📞 {$a['phone']}\n";
                if ($dept) $msg .= "🏥 {$dept}\n";
                if ($svc) $msg .= "🩺 {$svc}\n";
            }
            $msg .= "━━━━━━━━━━━━━━━━\n\n*" . getClinicDisplayName() . "* 🏥";
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
        }
        return;
    }

// Patient appointments submenu
    if ($callbackData === 'appt_menu') {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user || $user['type'] !== 'PATIENT') {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ هذه الخدمة للمرضى فقط.", 'parse_mode' => 'Markdown']);
            return;
        }
        if (!verifyUserPhone($pdo, $chatId, $user)) return;
        
        $patientId = $user['id'];
        
        // Upcoming appointments
        $stmt = $pdo->prepare("
            SELECT pv.visit_number, pv.visit_date, pv.checkin_time, pv.visit_type,
                   d.department_name, doc.first_name as doc_first, doc.last_name as doc_last
            FROM patient_visits pv
            JOIN departments d ON pv.department_id = d.id
            LEFT JOIN employees doc ON pv.doctor_id = doc.id
            WHERE pv.patient_id = ? AND pv.visit_date >= CURDATE() AND pv.status NOT IN ('CANCELLED','COMPLETED')
            ORDER BY pv.visit_date, pv.checkin_time
            LIMIT 10
        ");
        $stmt->execute([$patientId]);
        $upcoming = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Past appointments (last 5)
        $stmt = $pdo->prepare("
            SELECT pv.visit_number, pv.visit_date, d.department_name
            FROM patient_visits pv
            JOIN departments d ON pv.department_id = d.id
            WHERE pv.patient_id = ? AND pv.status = 'COMPLETED'
            ORDER BY pv.visit_date DESC
            LIMIT 5
        ");
        $stmt->execute([$patientId]);
        $past = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $msg = "📅 *مواعيدي* \n\n";
        if (!empty($upcoming)) {
            $msg .= "🔵 *القادمة:*\n";
            foreach ($upcoming as $a) {
                $dateStr = formatDateAr($a['visit_date']);
                $time = $a['checkin_time'] ? formatTimeAr($a['checkin_time']) : '--';
                $docName = ($a['doc_first'] || $a['doc_last']) ? 'د. ' . $a['doc_first'] . ' ' . $a['doc_last'] : '';
                $msg .= "📅 {$dateStr} 🕐 {$time}\n";
                $msg .= "   🏥 {$a['department_name']} {$docName}\n";
            }
        } else {
            $msg .= "🔵 *القادمة:* لا توجد مواعيد قادمة\n";
        }
        
        if (!empty($past)) {
            $msg .= "\n⚪ *السابقة (آخر 5):*\n";
            foreach ($past as $p) {
                $dateStr = formatDateAr($p['visit_date']);
                $msg .= "📅 {$dateStr} | {$p['department_name']}\n";
            }
        }
        
        $msg .= "\n━━━━━━━━━━━━━━━━\n\n*" . getClinicDisplayName() . "* 🏥";
        
        // Submenu buttons
        $submenu = getTelegramSubmenu($pdo, 'patient_appointments', 'PATIENT');
        if (!empty($submenu)) {
            $rows = [];
            foreach ($submenu as $c) {
                $rows[] = [['text' => $c['label_ar'], 'callback_data' => $c['callback_data']]];
            }
            $rows[] = [['text' => '🔙 رجوع للقائمة الرئيسية', 'callback_data' => 'menu_back']];
            $keyboard = json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE);
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown', 'reply_markup' => $keyboard]);
        } else {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
        }
        return;
    }

// Medical staff today's visits - زيارات اليوم (من patient_visits)
    if ($callbackData === 'med_visits_today') {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user) { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ أرسل /start أولاً", 'parse_mode' => 'Markdown']); return; }
        if (!verifyUserPhone($pdo, $chatId, $user)) return;
        $today = date('Y-m-d');
        
        $stmt = $pdo->prepare("
            SELECT pv.id, pv.visit_number, pv.visit_date, pv.checkin_time, pv.checkout_time,
                   pv.visit_type, pv.status,
                   CONCAT(p.first_name,' ',p.last_name) as patient_name,
                   p.patient_number, p.phone,
                   d.department_name,
                   s.service_name_ar
            FROM patient_visits pv
            JOIN patients p ON pv.patient_id = p.id
            JOIN departments d ON pv.department_id = d.id
            LEFT JOIN visit_services vs ON vs.visit_id = pv.id
            LEFT JOIN services s ON vs.service_id = s.id
            WHERE pv.doctor_id = ? AND pv.visit_date = ? AND pv.deleted_at IS NULL
            ORDER BY pv.checkin_time
        ");
        $stmt->execute([$user['id'], $today]);
        $visits = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        if (empty($visits)) {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "👤 *زيارات اليوم* (" . formatDateAr($today) . ")\n\nلا توجد زيارات لهذا اليوم.\n\n*" . getClinicDisplayName() . "* 🏥", 'parse_mode' => 'Markdown']);
        } else {
            $msg = "👤 *زيارات اليوم* (" . count($visits) . " زيارة)\n📅 " . formatDateAr($today) . "\n\n";
            foreach ($visits as $v) {
                $time = $v['checkin_time'] ? formatTimeAr($v['checkin_time']) : '--';
                $type = $v['visit_type'] ? $v['visit_type'] : 'كشف';
                $status = match($v['status']) {
                    'CHECKED_IN' => '🟢 قيد الانتظار',
                    'IN_PROGRESS' => '🔵 جاري الكشف',
                    'COMPLETED' => '✅ مكتمل',
                    'CANCELLED' => '❌ ملغي',
                    default => $v['status']
                };
                $msg .= "━━━━━━━━━━━━━━━━\n";
                $msg .= "🕐 {$time} | {$type} | {$status}\n";
                $msg .= "👤 {$v['patient_name']} 📁 #{$v['patient_number']}\n";
                if ($v['phone']) $msg .= "📞 {$v['phone']}\n";
                $msg .= "🏥 {$v['department_name']}\n";
                if ($v['service_name_ar']) $msg .= "🩺 {$v['service_name_ar']}\n";
            }
            $msg .= "━━━━━━━━━━━━━━━━\n";
            $msg .= "📊 *إجمالي الزيارات: " . count($visits) . "*\n";
            $msg .= "━━━━━━━━━━━━━━━━\n\n*" . getClinicDisplayName() . "* 🏥";
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
        }
        return;
    }

// Medical staff weekly visits - per department breakdown (زيارات - من patient_visits)
    if ($callbackData === 'med_visits_week') {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user) { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ أرسل /start أولاً", 'parse_mode' => 'Markdown']); return; }
        if (!verifyUserPhone($pdo, $chatId, $user)) return;
        // أسبوع السبت-الجمعة (النظام العربي)
        $dayOfWeek = (int)date('N'); // 1=Mon...6=Sat, 7=Sun
        if ($dayOfWeek == 6) {            // اليوم سبت
            $weekStart = date('Y-m-d');
        } elseif ($dayOfWeek == 7) {      // اليوم أحد
            $weekStart = date('Y-m-d', strtotime('yesterday'));
        } else {                          // اثنين-جمعة
            $weekStart = date('Y-m-d', strtotime('last saturday'));
        }
        $weekEnd = date('Y-m-d', strtotime($weekStart . ' +6 days')); // الجمعة
        
        $stmt = $pdo->prepare("
            SELECT pv.id, pv.visit_number, pv.visit_date, pv.checkin_time, pv.checkout_time,
                   pv.visit_type, pv.status,
                   CONCAT(p.first_name,' ',p.last_name) as patient_name,
                   p.patient_number, p.phone,
                   d.department_name,
                   s.service_name_ar
            FROM patient_visits pv
            JOIN patients p ON pv.patient_id = p.id
            JOIN departments d ON pv.department_id = d.id
            LEFT JOIN visit_services vs ON vs.visit_id = pv.id
            LEFT JOIN services s ON vs.service_id = s.id
            WHERE pv.doctor_id = ? AND pv.visit_date BETWEEN ? AND ? AND pv.deleted_at IS NULL
            ORDER BY pv.visit_date, pv.checkin_time
        ");
        $stmt->execute([$user['id'], $weekStart, $weekEnd]);
        $visits = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        if (empty($visits)) {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "📆 *زيارات الأسبوع* (السبت → الجمعة)\n🗓 " . formatDateAr($weekStart) . " → " . formatDateAr($weekEnd) . "\n\nلا توجد زيارات لهذا الأسبوع.\n\n*" . getClinicDisplayName() . "* 🏥", 'parse_mode' => 'Markdown']);
        } else {
            $msg = "📆 *زيارات الأسبوع* (" . count($visits) . " زيارة)\n🗓 " . formatDateAr($weekStart) . " → " . formatDateAr($weekEnd) . "\n\n";
            $currentDate = '';
            foreach ($visits as $v) {
                $dateStr = formatDateAr($v['visit_date']);
                if ($dateStr !== $currentDate) {
                    $currentDate = $dateStr;
                    $msg .= "\n📅 *{$dateStr}*\n";
                }
                $time = $v['checkin_time'] ? formatTimeAr($v['checkin_time']) : '--';
                $type = $v['visit_type'] ? $v['visit_type'] : 'كشف';
                $status = match($v['status']) {
                    'CHECKED_IN' => '🟢 قيد الانتظار',
                    'IN_PROGRESS' => '🔵 جاري الكشف',
                    'COMPLETED' => '✅ مكتمل',
                    'CANCELLED' => '❌ ملغي',
                    default => $v['status']
                };
                $msg .= "━━━━━━━━━━━━━━━━\n";
                $msg .= "🕐 {$time} | {$type} | {$status}\n";
                $msg .= "👤 {$v['patient_name']} 📁 #{$v['patient_number']}\n";
                if ($v['phone']) $msg .= "📞 {$v['phone']}\n";
                $msg .= "🏥 {$v['department_name']}\n";
                if ($v['service_name_ar']) $msg .= "🩺 {$v['service_name_ar']}\n";
            }
            $msg .= "━━━━━━━━━━━━━━━━\n";
            $msg .= "📊 *إجمالي الزيارات: " . count($visits) . "*\n";
            $msg .= "━━━━━━━━━━━━━━━━\n\n*" . getClinicDisplayName() . "* 🏥";
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
        }
        return;
    }

    // Medical staff weekly procedures - financial view (إجراءات الأسبوع - من الفواتير)
    if ($callbackData === 'med_procs_week') {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user) { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ أرسل /start أولاً", 'parse_mode' => 'Markdown']); return; }
        if (!verifyUserPhone($pdo, $chatId, $user)) return;
        // أسبوع السبت-الجمعة
        $dayOfWeek = (int)date('N');
        if ($dayOfWeek == 6) { $weekStart = date('Y-m-d'); }
        elseif ($dayOfWeek == 7) { $weekStart = date('Y-m-d', strtotime('yesterday')); }
        else { $weekStart = date('Y-m-d', strtotime('last saturday')); }
        $weekEnd = date('Y-m-d', strtotime($weekStart . ' +6 days'));
        
        $procJoin = 'pv.doctor_id = ?';
        $stmt = $pdo->prepare("
            SELECT d.id as dept_id, d.department_name, ii.id, s.service_name_ar, ii.total_price as proc_price,
                   i.id as inv_id, i.total_amount as inv_total,
                   COALESCE(SUM(r.amount_in_usd * (ii.total_price / NULLIF(i.total_amount, 0))), 0) as inv_paid,
                   i.invoice_date as visit_date,
                   CONCAT(p.first_name,' ',p.last_name) as patient_name, p.patient_number
            FROM invoices i
            JOIN patient_visits pv ON i.visit_id = pv.id AND pv.deleted_at IS NULL
            JOIN patients p ON i.patient_id = p.id
            JOIN invoice_items ii ON ii.invoice_id = i.id AND ii.deleted_at IS NULL
            JOIN services s ON ii.service_id = s.id AND s.deleted_at IS NULL
            JOIN departments d ON s.department_id = d.id AND d.deleted_at IS NULL
            LEFT JOIN receivables r ON r.invoice_id = i.id AND r.status = 'COMPLETED' AND r.deleted_at IS NULL
               AND r.transaction_type NOT IN ('REFUND', 'EXCHANGE_OUT')
               AND r.id NOT IN (SELECT receivable_id FROM patient_credit_consumptions WHERE reversed_at IS NOT NULL)
               AND r.payment_date BETWEEN ? AND ?
            WHERE i.deleted_at IS NULL AND i.status != 'CANCELLED'
              AND {$procJoin}
              AND i.invoice_date BETWEEN ? AND ?
            GROUP BY ii.id
            ORDER BY i.invoice_date, d.department_name, ii.id
        ");
        $params = [$weekStart, $weekEnd, $user['id'], $weekStart, $weekEnd];
        $stmt->execute($params);
        $procs = $stmt->fetchAll();
        
        $stmtR = $pdo->prepare("SELECT department_id, commission_rate, commission_type FROM employee_departments WHERE employee_id = ? AND is_active = 1");
        $stmtR->execute([$user['id']]);
        $rateInfo = []; while ($r = $stmtR->fetch()) $rateInfo[(int)$r['department_id']] = ['rate' => (float)$r['commission_rate'], 'type' => $r['commission_type'] ?? 'COLLECTED'];
        
        if (empty($procs)) {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "📋 *إجراءات الأسبوع* (السبت → الجمعة)\n🗓 " . formatDateAr($weekStart) . " → " . formatDateAr($weekEnd) . "\n\nلا توجد إجراءات مفوترة لهذا الأسبوع.\n\n*" . getClinicDisplayName() . "* 🏥", 'parse_mode' => 'Markdown']);
        } else {
            $msg = "📋 *إجراءات الأسبوع* (" . count($procs) . " إجراء)\n🗓 " . formatDateAr($weekStart) . " → " . formatDateAr($weekEnd) . "\n\n";
            $currentDate = ''; $currentDept = ''; $totalPaid = 0; $totalComm = 0;
            foreach ($procs as $p) {
                if ($p['visit_date'] !== $currentDate) { $currentDate = $p['visit_date']; $msg .= "\n📅 " . formatDateAr($currentDate) . "\n"; $currentDept = ''; }
                if ($p['department_name'] !== $currentDept) { $currentDept = $p['department_name']; $ri = $rateInfo[(int)$p['dept_id']] ?? ['rate' => 0, 'type' => 'COLLECTED']; $msg .= "🏥 *{$currentDept}* (نسبتك: {$ri['rate']}%)\n"; }
                $due = (float)$p['proc_price']; $paid = (float)$p['inv_paid']; $rem = $due - $paid;
                $ri = $rateInfo[(int)$p['dept_id']] ?? ['rate' => 0, 'type' => 'COLLECTED'];
                $commBase = match ($ri['type']) { 'REVENUE' => $due, 'COLLECTED' => $paid, 'PROCEDURE' => $due, 'PROFIT' => $paid * 0.7, default => $paid };
                $comm = $ri['rate'] > 0 ? round($commBase * $ri['rate'] / 100, 2) : 0;
                $totalPaid += $paid; $totalComm += $comm;
                $msg .= "━━━━━━━━━━━━━━━━\n";
                $msg .= "🩺 {$p['service_name_ar']} 💵 \$" . number_format($due, 2) . "\n";
                $msg .= "👤 {$p['patient_name']} 📁 #{$p['patient_number']}\n";
                $msg .= "💳 مدفوع: \$" . number_format($paid, 2) . " | باقي: \$" . number_format($rem, 2) . "\n";
                $msg .= "💰 عمولتك: \$" . number_format($comm, 2) . "\n";
            }
            $msg .= "━━━━━━━━━━━━━━━━\n";
            $msg .= "💵 *إجمالي المحصل: \$" . number_format($totalPaid, 2) . "*\n";
            $msg .= "💰 *إجمالي عمولتك: \$" . number_format($totalComm, 2) . "*\n";
            $msg .= "━━━━━━━━━━━━━━━━\n\n*" . getClinicDisplayName() . "* 🏥";
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
        }
        return;
    }

    // Employee hours - current month
    if ($callbackData === 'emp_hours_month') {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user || $user['type'] !== 'EMPLOYEE') { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ هذه الخدمة للموظفين فقط.", 'parse_mode' => 'Markdown']); return; }
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(total_hours),0) as total, COALESCE(SUM(overtime_hours),0) as overtime, COUNT(*) as days, SUM(CASE WHEN status='PRESENT' THEN 1 ELSE 0 END) as present, SUM(CASE WHEN status='ABSENT' THEN 1 ELSE 0 END) as absent, SUM(CASE WHEN status='LATE' THEN 1 ELSE 0 END) as late FROM attachments WHERE employee_id = ? AND YEAR(work_date) = ? AND MONTH(work_date) = ? AND source_type = 'WORK_HOURS' AND deleted_at IS NULL");
        $stmt->execute([$user['id'], date('Y'), date('m')]);
        $h = $stmt->fetch();
        $msg = "⏰ *ساعات العمل - " . formatMonthAr(date('m')) . " " . date('Y') . "* ⏰\n\n";
        $msg .= "━━━━━━━━━━━━━━━━\n";
        $msg .= "📅 أيام العمل: *{$h['days']}*\n";
        $msg .= "✅ حضور: *{$h['present']}*\n";
        $msg .= "❌ غياب: *{$h['absent']}*\n";
        $msg .= "⚠️ تأخير: *{$h['late']}*\n";
        $msg .= "🕐 إجمالي الساعات: *{$h['total']}*\n";
        $msg .= "⏱ ساعات إضافية: *{$h['overtime']}*\n";
        $msg .= "━━━━━━━━━━━━━━━━\n\n*" . getClinicDisplayName() . "* 🏥";
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
        return;
    }

    // Employee tasks
    if ($callbackData === 'emp_tasks') {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user || $user['type'] !== 'EMPLOYEE') { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ هذه الخدمة للموظفين فقط.", 'parse_mode' => 'Markdown']); return; }
        $stmt = $pdo->prepare("
            SELECT t.title, t.description, t.due_date, t.status, t.priority
            FROM tasks t
            WHERE t.assigned_to = ? AND t.deleted_at IS NULL AND t.status != 'COMPLETED'
            ORDER BY t.due_date ASC, t.priority DESC
            LIMIT 20
        ");
        $stmt->execute([$user['id']]);
        $tasks = $stmt->fetchAll();
        if (empty($tasks)) {
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "📋 لا توجد مهام معلقة.\n\n*" . getClinicDisplayName() . "* 🏥", 'parse_mode' => 'Markdown']);
        } else {
            $msg = "📋 *المهام المعلقة* 📋\n\n";
            foreach ($tasks as $t) {
                $pIcon = $t['priority'] === 'HIGH' ? '🔴' : ($t['priority'] === 'MEDIUM' ? '🟡' : '🟢');
                $sIcon = $t['status'] === 'IN_PROGRESS' ? '🔄' : '📄';
                $msg .= "━━━━━━━━━━━━━━━━\n";
                $msg .= "{$pIcon} {$sIcon} *{$t['title']}*\n";
                if ($t['description']) $msg .= "{$t['description']}\n";
                if ($t['due_date']) $msg .= "📅 " . formatDateAr($t['due_date']) . "\n";
            }
            $msg .= "━━━━━━━━━━━━━━━━\n\n*" . getClinicDisplayName() . "* 🏥";
            sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
        }
        return;
    }

    // Employee hours - last month
    if ($callbackData === 'emp_hours_last') {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user || $user['type'] !== 'EMPLOYEE') { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ هذه الخدمة للموظفين فقط.", 'parse_mode' => 'Markdown']); return; }
        $lastMonth = date('m', strtotime('-1 month'));
        $lastYear = date('Y', strtotime('-1 month'));
        $stmt = $pdo->prepare("SELECT COALESCE(SUM(total_hours),0) as total, COALESCE(SUM(overtime_hours),0) as overtime, COUNT(*) as days, SUM(CASE WHEN status='PRESENT' THEN 1 ELSE 0 END) as present, SUM(CASE WHEN status='ABSENT' THEN 1 ELSE 0 END) as absent, SUM(CASE WHEN status='LATE' THEN 1 ELSE 0 END) as late FROM attachments WHERE employee_id = ? AND YEAR(work_date) = ? AND MONTH(work_date) = ? AND source_type = 'WORK_HOURS' AND deleted_at IS NULL");
        $stmt->execute([$user['id'], $lastYear, $lastMonth]);
        $h = $stmt->fetch();
        $msg = "⏰ *ساعات العمل - " . formatMonthAr($lastMonth) . " {$lastYear}* ⏰\n\n";
        $msg .= "━━━━━━━━━━━━━━━━\n";
        $msg .= "📅 أيام العمل: *{$h['days']}*\n";
        $msg .= "✅ حضور: *{$h['present']}*\n";
        $msg .= "❌ غياب: *{$h['absent']}*\n";
        $msg .= "⚠️ تأخير: *{$h['late']}*\n";
        $msg .= "🕐 إجمالي الساعات: *{$h['total']}*\n";
        $msg .= "⏱ ساعات إضافية: *{$h['overtime']}*\n";
        $msg .= "━━━━━━━━━━━━━━━━\n\n*" . getClinicDisplayName() . "* 🏥";
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
        return;
    }

    // Employee fingerprint reminder
    if ($callbackData === 'emp_fingerprint') {
        $user = getUserByChatId($pdo, $chatId);
        if (!$user || $user['type'] !== 'EMPLOYEE') { sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => "⚠️ هذه الخدمة للموظفين فقط.", 'parse_mode' => 'Markdown']); return; }
        $today = date('Y-m-d');
        $dayOfWeek = date('N'); // 1=Monday, 7=Sunday
        $dayNames = ['', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت', 'الأحد'];

        // Check if already fingerprinted today
        $stmt = $pdo->prepare("SELECT id, check_in, check_out, status FROM attachments WHERE employee_id = ? AND work_date = ? AND source_type = 'WORK_HOURS' AND deleted_at IS NULL LIMIT 1");
        $stmt->execute([$user['id'], $today]);
        $att = $stmt->fetch();

        // Get today's expected schedule
        $stmt2 = $pdo->prepare("SELECT start_time, end_time FROM employee_shift_patterns WHERE employee_id = ? AND day_of_week = ? AND is_active = 1 LIMIT 1");
        $stmt2->execute([$user['id'], $dayOfWeek]);
        $shift = $stmt2->fetch();

        $msg = "👆 *تذكير البصمة* 👆\n📅 " . formatDateAr($today) . " - {$dayNames[$dayOfWeek]}\n\n";
        $msg .= "━━━━━━━━━━━━━━━━\n";

        if ($att) {
            $statusText = $att['status'] === 'PRESENT' ? '✅ حاضر' : ($att['status'] === 'LATE' ? '⚠️ متأخر' : ($att['status'] === 'ABSENT' ? '❌ غائب' : '📄 ' . $att['status']));
            $msg .= "✅ *تم تسجيل البصمة اليوم*\n";
            $msg .= "الحالة: {$statusText}\n";
            if ($att['check_in']) $msg .= "🕐 دخول: {$att['check_in']}\n";
            if ($att['check_out']) $msg .= "🕐 خروج: {$att['check_out']}\n";
            if ($att['check_in'] && $att['check_out']) {
                $hours = (strtotime($att['check_out']) - strtotime($att['check_in'])) / 3600;
                $msg .= "⏱ ساعات العمل: " . number_format($hours, 1) . " ساعة\n";
            }
        } else {
            if ($shift) {
                $msg .= "❌ *لم يتم تسجيل البصمة بعد!*\n\n";
                $msg .= "⏰ دوامك اليوم: {$shift['start_time']} - {$shift['end_time']}\n";
                $currentTime = date('H:i');
                if ($currentTime > $shift['start_time']) {
                    $msg .= "⚠️ أنت متأخر! الدوام بدأ الساعة {$shift['start_time']}\n";
                } else {
                    $msg .= "✅ باقي " . (strtotime($shift['start_time']) - strtotime($currentTime)) / 60 . " دقيقة على بداية الدوام\n";
                }
            } else {
                $msg .= "📅 لا يوجد دوام محدد لهذا اليوم\n";
                $msg .= "✅ يمكنك أخذ راحتك اليوم\n";
            }
        }
        $msg .= "━━━━━━━━━━━━━━━━\n\n*" . getClinicDisplayName() . "* 🏥";
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
        return;
    }

    // Booking callback (existing)
    handleBookingCallback($pdo, $chatId, $callbackData);
}

// توليد ملف Excel (XLSX) للكشف — يدعم العربية والجداول أصلاً عبر PhpSpreadsheet


function loadSpreadsheet() {
    if (class_exists('PhpOffice\\PhpSpreadsheet\\Spreadsheet')) return true;
    $autoload = (defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 2)) . '/vendor/autoload.php';
    if (!is_readable($autoload)) return false;
    require_once $autoload;
    return class_exists('PhpOffice\\PhpSpreadsheet\\Spreadsheet');
}

function generateKashfExcel($pdfData) {
    if (!loadSpreadsheet()) return null;

    $ss = new PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $ss->getActiveSheet();
    $sheet->setRightToLeft(true);
    $sheet->setTitle('كشف حساب');

    $money = function ($v) { return is_numeric($v) ? (float)$v : 0; };
    $hdrFill = 'DDEBF7';
    $totFill = 'FCE4D6';

    $row = 1;
    $sheet->setCellValue("A{$row}", ($pdfData['icon'] ?? '') . ' ' . ($pdfData['title'] ?? 'كشف حساب'));
    $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(16);
    $row++;
    $sheet->setCellValue("A{$row}", 'الموظف: ' . ($pdfData['employee'] ?? ''));
    $row++;
    $sheet->setCellValue("A{$row}", 'الفترة: ' . ($pdfData['period'] ?? ''));
    $row += 2;

    $colDefs = $pdfData['columns'] ?? [
        ['key' => 'patient', 'label' => 'المريض'],
        ['key' => 'number', 'label' => 'رقم الملف'],
        ['key' => 'date',   'label' => 'تاريخ الإجراء'],
        ['key' => 'service','label' => 'الخدمة'],
        ['key' => 'due',    'label' => 'الفاتورة'],
        ['key' => 'collected', 'label' => 'المدفوع'],
        ['key' => 'remaining', 'label' => 'الباقي'],
        ['key' => 'share',  'label' => 'حصتك'],
    ];
    $colCount = count($colDefs);
    $lastColLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colCount);

    // تحديد أعمدة الملخص حسب الترتيب الفعلي
    $sumDueCol = ''; $sumCollectedCol = ''; $sumRemainingCol = '';
    foreach ($colDefs as $i => $cd) {
        $letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
        match ($cd['key']) {
            'due' => $sumDueCol = $letter,
            'collected' => $sumCollectedCol = $letter,
            'remaining' => $sumRemainingCol = $letter,
            default => null,
        };
    }
    if (!$sumDueCol) $sumDueCol = 'E';
    if (!$sumCollectedCol) $sumCollectedCol = 'F';
    if (!$sumRemainingCol) $sumRemainingCol = 'G';

    foreach (($pdfData['departments'] ?? []) as $d) {
        $rateLabel = $d['rateText'] ?? '';
        $sheet->setCellValue("A{$row}", $d['name'] . ($rateLabel ? "  ($rateLabel)" : ''));
        $sheet->getStyle("A{$row}")->getFont()->setBold(true);
        $row++;
        foreach ($colDefs as $ci => $cd) {
            $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($ci + 1);
            $sheet->setCellValue("{$col}{$row}", $cd['label']);
        }
        $sheet->getStyle("A{$row}:{$lastColLetter}{$row}")->getFont()->setBold(true);
        $sheet->getStyle("A{$row}:{$lastColLetter}{$row}")->getFill()->setFillType(PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB($hdrFill);
        $row++;

        $isMoneyKey = function($k) { return in_array($k, ['due','collected','remaining','share'], true); };

        foreach (($d['items'] ?? []) as $it) {
            foreach ($colDefs as $ci => $cd) {
                $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($ci + 1);
                $key = $cd['key'];
                if ($key === 'date') {
                    $val = isset($it['date']) && $it['date'] ? formatDateAr($it['date']) : '';
                } elseif ($isMoneyKey($key)) {
                    $val = $money($it[$key] ?? 0);
                } else {
                    $val = $it[$key] ?? '';
                }
                $sheet->setCellValue("{$col}{$row}", $val);
            }
            $row++;
        }

        if (!empty($d['hourly'])) {
            $sheet->setCellValue("A{$row}", '⏰ أجر الساعة');
            $sheet->setCellValue("{$lastColLetter}{$row}", $money($d['hourly']['amount']));
            $row++;
        }

        $sheet->setCellValue("A{$row}", 'إجمالي ' . $d['name']);
        $sheet->setCellValue("{$lastColLetter}{$row}", $money($d['shareTotal']));
        // ملخص مالي للأعمدة الرقمية
        $sheet->setCellValue("{$sumDueCol}{$row}", $money($d['total']));
        $sheet->setCellValue("{$sumCollectedCol}{$row}", $money($d['collected']));
        $sheet->setCellValue("{$sumRemainingCol}{$row}", $money($d['remaining']));
        $sheet->getStyle("A{$row}:{$lastColLetter}{$row}")->getFont()->setBold(true);
        $row += 2;
    }

    $g = $pdfData['grand'] ?? ['due' => 0, 'collected' => 0, 'remaining' => 0, 'share' => 0];
    $sheet->setCellValue("A{$row}", 'الإجمالي العام');
    $sheet->setCellValue("{$sumDueCol}{$row}", $money($g['due']));
    $sheet->setCellValue("{$sumCollectedCol}{$row}", $money($g['collected']));
    $sheet->setCellValue("{$sumRemainingCol}{$row}", $money($g['remaining']));
    $sheet->setCellValue("{$lastColLetter}{$row}", $money($g['share']));
    $sheet->getStyle("A{$row}:{$lastColLetter}{$row}")->getFont()->setBold(true);
    $sheet->getStyle("A{$row}:{$lastColLetter}{$row}")->getFill()->setFillType(PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB($totFill);
    $row++;

    // ===== إفصاح رقابي: حركات مُعكسة بسند قيد عكسي (صافي الأثر = صفر) =====
    if (!empty($pdfData['reversals'])) {
        $row++;
        $sheet->setCellValue("A{$row}", '⚠️ إفصاح — حركات مُعكسة بسند قيد عكسي (صافي الأثر = 0)');
        $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(12);
        $row++;
        $revHead = ['التاريخ', 'سند التوزيع', 'سند العكس', 'الفاتورة', 'المريض', 'المبلغ USD', 'المُعكِس'];
        foreach ($revHead as $ci => $h) {
            $sheet->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($ci + 1) . "{$row}", $h);
        }
        $revLast = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($revHead));
        $sheet->getStyle("A{$row}:{$revLast}{$row}")->getFont()->setBold(true);
        $sheet->getStyle("A{$row}:{$revLast}{$row}")->getFill()->setFillType(PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB($hdrFill);
        $row++;
        $revTotal = 0;
        foreach ($pdfData['reversals'] as $rv) {
            $vals = [
                substr((string)($rv['reversed_at'] ?? ''), 0, 10),
                $rv['exadv_receipt'] ?? ('#' . $rv['consumption_id']),
                $rv['reversal_receipt'] ?? '—',
                $rv['invoice_number'] ?? '—',
                trim($rv['patient_name'] ?? '') ?: '—',
                $money($rv['amount_usd'] ?? 0),
                trim($rv['reversed_by_name'] ?? '') ?: '—',
            ];
            foreach ($vals as $ci => $v) {
                $sheet->setCellValue(\PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($ci + 1) . "{$row}", $v);
            }
            $revTotal += (float)($rv['amount_usd'] ?? 0);
            $row++;
        }
        $sheet->setCellValue("A{$row}", 'الإجمالي (للإفصاح فقط)');
        $sheet->setCellValue("F{$row}", $revTotal);
        $sheet->getStyle("A{$row}:{$revLast}{$row}")->getFont()->setBold(true);
        $row++;
        $sheet->setCellValue("A{$row}", $pdfData['reversalNotice'] ?? '');
        $row++;
    }

    // ===== جدول الايصالات =====
    $receipts = $pdfData['receipts'] ?? [];
    $recCols = $pdfData['receiptColumns'] ?? [];
    if (!empty($receipts) && !empty($recCols)) {
        $recColCount = count($recCols);
        $recLastCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($recColCount);
        $row++;
        $sheet->setCellValue("A{$row}", '🧾 جدول الايصالات');
        $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(14);
        $row++;
        foreach ($recCols as $ci => $cd) {
            $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($ci + 1);
            $sheet->setCellValue("{$col}{$row}", $cd['label']);
        }
        $sheet->getStyle("A{$row}:{$recLastCol}{$row}")->getFont()->setBold(true);
        $sheet->getStyle("A{$row}:{$recLastCol}{$row}")->getFill()->setFillType(PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB($hdrFill);
        $row++;

        $isMoneyRec = function($k) { return in_array($k, ['amount_paid','center_share','doctor_share'], true); };
        $recGrandPaid = 0; $recGrandCenter = 0; $recGrandDoctor = 0;

        foreach ($receipts as $rt) {
            foreach ($recCols as $ci => $cd) {
                $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($ci + 1);
                $key = $cd['key'];
                if ($isMoneyRec($key)) {
                    $sheet->setCellValue("{$col}{$row}", $money($rt[$key] ?? 0));
                } else {
                    $sheet->setCellValue("{$col}{$row}", $rt[$key] ?? '');
                }
            }
            $recGrandPaid += $money($rt['amount_paid'] ?? 0);
            $recGrandCenter += $money($rt['center_share'] ?? 0);
            $recGrandDoctor += $money($rt['doctor_share'] ?? 0);
            $row++;
        }

        $sheet->setCellValue("A{$row}", 'إجمالي الايصالات');
        $sheet->setCellValue("{$recLastCol}{$row}", $money($recGrandDoctor));
        $sheet->setCellValue("D{$row}", $money($recGrandPaid));
        $sheet->setCellValue("E{$row}", $money($recGrandCenter));
        $sheet->getStyle("A{$row}:{$recLastCol}{$row}")->getFont()->setBold(true);
        $sheet->getStyle("A{$row}:{$recLastCol}{$row}")->getFill()->setFillType(PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB($totFill);
        $row++;
    }

    if (!empty($pdfData['salary'])) {
        $sheet->setCellValue("A{$row}", '💼 نظام الراتب: ' . ($pdfData['salary']['system'] ?? ''));
        $row++;
    }
    $sheet->setCellValue("A{$row}", '" . getClinicDisplayName() . " 🏥');
    $sheet->getStyle("A{$row}")->getFont()->setBold(true);

    foreach (range('A', $lastColLetter) as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }
    $sheet->getStyle("B2:{$lastColLetter}{$row}")->getNumberFormat()->setFormatCode('#,##0.00');

    $path = sys_get_temp_dir() . '/kashf_' . uniqid('', true) . '.xlsx';
    $writer = new PhpOffice\PhpSpreadsheet\Writer\Xlsx($ss);
    try {
        $writer->save($path);
    } catch (Throwable $e) {
        return null;
    }
    return $path;
}

function kashfRangeFromPreset($preset) {
    $today = date('Y-m-d');
    switch ($preset) {
        case 'kashf_today':      return ['from' => $today, 'to' => $today];
        case 'kashf_yesterday':  $y = date('Y-m-d', strtotime('yesterday')); return ['from' => $y, 'to' => $y];
        case 'kashf_week':
            // أسبوع السبت-الجمعة (النظام العربي)
            $dayOfWeek = (int)date('N'); // 1=Mon...6=Sat, 7=Sun
            if ($dayOfWeek == 6) {            // اليوم سبت
                $weekStart = date('Y-m-d');
            } elseif ($dayOfWeek == 7) {      // اليوم أحد
                $weekStart = date('Y-m-d', strtotime('yesterday'));
            } else {                          // اثنين-جمعة
                $weekStart = date('Y-m-d', strtotime('last saturday'));
            }
            $weekEnd = date('Y-m-d', strtotime($weekStart . ' +6 days')); // الجمعة
            return ['from' => $weekStart, 'to' => $weekEnd];
        case 'kashf_month':      $m = date('Y-m'); return ['from' => "{$m}-01", 'to' => date('Y-m-t', strtotime("{$m}-01"))];
        case 'kashf_lastmonth':  $lm = date('Y-m', strtotime('first day of last month')); return ['from' => "{$lm}-01", 'to' => date('Y-m-t', strtotime("{$lm}-01"))];
        case 'appt_today':       return ['from' => $today, 'to' => $today];
        case 'appt_yesterday':   $y = date('Y-m-d', strtotime('yesterday')); return ['from' => $y, 'to' => $y];
        case 'appt_week':
            // أسبوع السبت-الجمعة (النظام العربي)
            $dayOfWeek = (int)date('N');
            if ($dayOfWeek == 6) {            // اليوم سبت
                $weekStart = date('Y-m-d');
            } elseif ($dayOfWeek == 7) {      // اليوم أحد
                $weekStart = date('Y-m-d', strtotime('yesterday'));
            } else {                          // اثنين-جمعة
                $weekStart = date('Y-m-d', strtotime('last saturday'));
            }
            $weekEnd = date('Y-m-d', strtotime($weekStart . ' +6 days'));
            return ['from' => $weekStart, 'to' => $weekEnd];
        case 'appt_month':       $m = date('Y-m'); return ['from' => "{$m}-01", 'to' => date('Y-m-t', strtotime("{$m}-01"))];
        case 'appt_lastmonth':   $lm = date('Y-m', strtotime('first day of last month')); return ['from' => "{$lm}-01", 'to' => date('Y-m-t', strtotime("{$lm}-01"))];
        case 'appt_tomorrow':    $t = date('Y-m-d', strtotime('tomorrow')); return ['from' => $t, 'to' => $t];
        default:                 return null;
    }
}

function kashfLabel($preset) {
    return match ($preset) {
        'kashf_today'     => 'اليوم',
        'kashf_yesterday' => 'أمس',
        'kashf_week'      => 'هذا الأسبوع',
        'kashf_month'     => 'هذا الشهر',
        'kashf_lastmonth' => 'الشهر الماضي',
        'appt_today'      => 'اليوم',
        'appt_yesterday'  => 'أمس',
        'appt_week'       => 'هذا الأسبوع',
        'appt_month'      => 'هذا الشهر',
        'appt_lastmonth'  => 'الشهر الماضي',
        'appt_tomorrow'   => 'غداً',
        default           => 'مخصص',
    };
}

function kashfIncludesSalary($from, $to) {
    $d = new DateTime($from);
    return $d->format('Y-m-01') === $from && $d->format('Y-m-t') === $to;
}

/**
 * إفصاح رقابي: استهلاكات رصيد «تحت الحساب» التي عُكست بسند قيد عكسي.
 * تُعرض للتوثيق فقط، ولا تُحتسب ضمن الإيراد/التحصيل/العمولة (صافي أثرها صفر).
 * $doctorId يقيّد النتائج بإجراءات طبيب بعينه (كشف الطبيب).
 */
function mmcGetReversedConsumptions($pdo, $dateFrom, $dateTo, $doctorId = null) {
    $sql = "
        SELECT pcc.id AS consumption_id, pcc.amount_usd, pcc.reversed_at,
               r_ex.receipt_number AS exadv_receipt,
               r_rev.receipt_number AS reversal_receipt,
               i.invoice_number,
               CONCAT(pt.first_name, ' ', pt.last_name) AS patient_name,
               u.full_name AS reversed_by_name
        FROM patient_credit_consumptions pcc
        LEFT JOIN receivables r_ex ON r_ex.id = pcc.receivable_id
        LEFT JOIN receivables r_rev ON r_rev.id = pcc.reversal_receipt_id
        LEFT JOIN invoices i ON i.id = pcc.invoice_id
        LEFT JOIN patients pt ON pt.id = pcc.patient_id
        LEFT JOIN users u ON u.id = pcc.reversed_by
    ";
    $params = [];
    if ($doctorId !== null) {
        $sql .= " LEFT JOIN patient_visits pv ON pv.id = i.visit_id AND pv.deleted_at IS NULL";
    }
    $where = ["pcc.reversed_at IS NOT NULL", "DATE(pcc.reversed_at) BETWEEN ? AND ?"];
    $params[] = $dateFrom;
    $params[] = $dateTo;
    if ($doctorId !== null) {
        $where[] = "pv.doctor_id = ?";
        $params[] = (int)$doctorId;
    }
    $sql .= " WHERE " . implode(' AND ', $where) . " ORDER BY pcc.reversed_at DESC";
    try {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('mmcGetReversedConsumptions: ' . $e->getMessage());
        return [];
    }
}

/** نص الإفصاح الموحّد للحركات المُعكسة (يُستخدم في الكشف والتقرير المالي). */
function mmcReversalNoticeText($reversals, $withDetails = true) {
    if (empty($reversals)) return '';
    $total = 0;
    foreach ($reversals as $rv) { $total += (float)$rv['amount_usd']; }
    $txt = "⚠️ إفصاح — حركات مُعكسة بسند قيد عكسي (" . count($reversals) . ") بقيمة "
         . number_format($total, 2) . " USD\n";
    if ($withDetails) {
        foreach ($reversals as $rv) {
            $txt .= "• " . ($rv['exadv_receipt'] ?? ('#' . $rv['consumption_id']))
                 . " → " . ($rv['reversal_receipt'] ?? '—')
                 . " | " . ($rv['invoice_number'] ?? '—')
                 . " | " . number_format((float)$rv['amount_usd'], 2) . " USD"
                 . " | " . substr((string)$rv['reversed_at'], 0, 10) . "\n";
        }
    }
    $txt .= "صافي الأثر على الإيراد والتحصيل = 0.00 USD (تصحيح توثيقي لا إيراد جديد).";
    return $withDetails ? $txt : str_replace("\n", ' — ', $txt);
}

function sendKashfPeriod($pdo, $chatId, $user, $dateFrom, $dateTo, $periodName, $icon, $includeSalary = false) {
    $isAccountant = in_array($user['role'] ?? '', ['ACCOUNTANT', 'ADMIN'], true);
    // إفصاح الحركات المُعكسة: المحاسب يرى الجميع، والطبيب يرى ما يخص إجراءاته فقط
    $reversalRows = mmcGetReversedConsumptions($pdo, $dateFrom, $dateTo, $isAccountant ? null : (int)($user['id'] ?? 0));
    $salaryInfo = null;

    if (!$isAccountant) {
        $stmtSal = $pdo->prepare("
            SELECT es.base_salary, es.hourly_rate, es.commission_rate, es.commission_type,
                   es.performance_bonus, ss.system_name_ar, ss.system_type
            FROM employee_salaries es
            LEFT JOIN salary_systems ss ON es.salary_system_id = ss.id
            WHERE es.employee_id = ? AND es.is_active = 1
            ORDER BY es.created_at DESC LIMIT 1
        ");
        $stmtSal->execute([$user['id']]);
        $salaryInfo = $stmtSal->fetch();
    }

    $isDoctor = ($user['employee_type'] ?? '') === 'DOCTOR';
    $prefix = $isDoctor ? 'د.' : '';

    // الكشف يعرض حركات المستخدم نفسه، عدا المحاسب فيرى حركات جميع الموظفين
    $employeeLabel = $isAccountant
        ? 'جميع الموظفين'
        : "{$prefix}{$user['first_name']} {$user['last_name']}";

    $pdfData = [
        'title'    => "كشف حساب {$periodName}",
        'employee' => $employeeLabel,
        'period'   => formatDateAr($dateFrom) . ' إلى ' . formatDateAr($dateTo),
        'icon'     => $icon,
        'departments' => [],
    ];

    // ===== تقرير موحّد =====

    $hasHourly = false; $hourlyRate = 0; $totalHours = 0;
    if (!$isAccountant && $salaryInfo && (float)$salaryInfo['hourly_rate'] > 0) {
        $hasHourly = true;
        $hourlyRate = (float)$salaryInfo['hourly_rate'];
        $stmtH = $pdo->prepare("SELECT COUNT(*) as days, COALESCE(SUM(TIMESTAMPDIFF(HOUR, check_in, check_out)), 0) as hours FROM attendance WHERE employee_id = ? AND work_date BETWEEN ? AND ? AND status = 'present'");
        $stmtH->execute([$user['id'], $dateFrom, $dateTo]);
        $att = $stmtH->fetch();
        $totalHours = (int)$att['hours'];
        if ($totalHours <= 0) $totalHours = 160;
    }

    // المحاسب يرى كل الحركات، وباقي الأدوار ترى حركاتها فقط
    $procJoin = $isAccountant ? '1=1' : 'pv.doctor_id = ?';
    $doctorSelect = ', em.first_name as doc_first, em.last_name as doc_last, pv.doctor_id';
    $doctorJoin = 'LEFT JOIN employees em ON pv.doctor_id = em.id';

    $stmt = $pdo->prepare("
        SELECT d.id as dept_id, d.department_name,
               ii.id as item_id, ii.total_price, ii.quantity,
               s.service_name_ar, s.id as service_id,
               i.invoice_date as visit_date,
               CONCAT(pt.first_name, ' ', pt.last_name) as patient_name,
               pt.patient_number,
               i.invoice_number,
               ii.total_price as amount_due,
               ROUND(LEAST(ii.total_price,
                    COALESCE(SUM(r.amount_in_usd * (ii.total_price / NULLIF(i.total_amount, 0))), 0)), 2) as amount_collected,
               ROUND(ii.total_price - LEAST(ii.total_price,
                    COALESCE(SUM(r.amount_in_usd * (ii.total_price / NULLIF(i.total_amount, 0))), 0)), 2) as amount_remaining
               {$doctorSelect}
        FROM invoices i
        JOIN patient_visits pv ON i.visit_id = pv.id AND pv.deleted_at IS NULL
        JOIN patients pt ON i.patient_id = pt.id AND pt.deleted_at IS NULL
        JOIN invoice_items ii ON ii.invoice_id = i.id AND ii.deleted_at IS NULL
        JOIN services s ON ii.service_id = s.id AND s.deleted_at IS NULL
        JOIN departments d ON s.department_id = d.id AND d.deleted_at IS NULL
        {$doctorJoin}
        LEFT JOIN receivables r ON r.invoice_id = i.id AND r.status = 'COMPLETED' AND r.deleted_at IS NULL
           AND r.transaction_type NOT IN ('REFUND', 'EXCHANGE_OUT')
           AND r.id NOT IN (SELECT receivable_id FROM patient_credit_consumptions WHERE reversed_at IS NOT NULL)
           AND r.payment_date BETWEEN ? AND ?
        WHERE i.deleted_at IS NULL AND i.status != 'CANCELLED'
          AND ({$procJoin})
          AND i.invoice_date BETWEEN ? AND ?
        GROUP BY ii.id
        ORDER BY d.department_name, i.invoice_date, ii.id
    ");
    $params = $isAccountant
        ? [$dateFrom, $dateTo, $dateFrom, $dateTo]
        : [$dateFrom, $dateTo, $user['id'], $dateFrom, $dateTo];
    $stmt->execute($params);
    $procedures = $stmt->fetchAll();

    // ===== بناء خريطة نسب العمولة لجميع الأطباء (لجميع الأدوار) =====
    $doctorRateMap = [];
    if (!empty($procedures)) {
        $docIds = [];
        foreach ($procedures as $p) {
            $did = (int)$p['doctor_id'];
            if ($did > 0) $docIds[$did] = true;
        }
        if (!empty($docIds)) {
            $ids = implode(',', array_keys($docIds));
            $stmtR = $pdo->query("
                SELECT employee_id, department_id, commission_rate, commission_type
                FROM employee_departments
                WHERE employee_id IN ($ids) AND is_active = 1
            ");
            while ($r = $stmtR->fetch()) {
                $eid = (int)$r['employee_id'];
                $dept = (int)$r['department_id'];
                if (!isset($doctorRateMap[$eid])) $doctorRateMap[$eid] = [];
                $doctorRateMap[$eid][$dept] = [
                    'rate' => (float)$r['commission_rate'],
                    'type' => $r['commission_type'] ?? 'COLLECTED'
                ];
            }
        }
    }

    if (empty($procedures)) {
        $msg = "{$icon} *كشف حساب {$periodName}* 💰\n\n";
        $msg .= "👤 {$employeeLabel}\n";
        $msg .= "📅 الفترة: " . formatDateAr($dateFrom) . " إلى " . formatDateAr($dateTo) . "\n\n";
        $msg .= "✅ لا توجد حركات لهذه الفترة.\n\n";
        if (!empty($reversalRows)) {
            $msg .= mmcReversalNoticeText($reversalRows) . "\n\n";
        }
        $msg .= "━━━━━━━━━━━━━━━━\n*" . getClinicDisplayName() . "* 🏥";
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
        return;
    }

    $deptData = [];
    foreach ($procedures as $p) {
        $deptId = (int)$p['dept_id'];
        if (!isset($deptData[$deptId])) {
            $deptData[$deptId] = ['name' => $p['department_name'], 'items' => []];
        }
        $deptData[$deptId]['items'][] = $p;
    }

    $msg = "{$icon} *كشف حساب {$periodName}* 💰\n\n";
    $msg .= "👤 {$employeeLabel}\n";
    $msg .= "📅 الفترة: " . formatDateAr($dateFrom) . " إلى " . formatDateAr($dateTo) . "\n\n";

    $grandTotalCollected = 0; $grandTotalShare = 0; $grandHourlyShare = 0;

    foreach ($deptData as $deptId => $dd) {
        // نص العمولة للموظف غير المحاسب
        $rateTxt = '';
        if (!$isAccountant) {
            $userRateInfo = $doctorRateMap[$user['id']][$deptId] ?? null;
            if ($userRateInfo && $userRateInfo['rate'] > 0) {
                $utl = match($userRateInfo['type']) { 'REVENUE' => 'إيرادات', 'COLLECTED' => 'محصل', 'PROCEDURE' => 'إجراءات', 'PROFIT' => 'ربح', default => $userRateInfo['type'] };
                $rateTxt = " ({$userRateInfo['rate']}% على {$utl})";
            }
            $hasComm = $hasHourly ? 'ساعات + عمولة' : 'عمولة';
        }

        $msg .= "━━━━━━━━━━━━━━━━\n";
        if ($isAccountant) {
            $msg .= "🏥 *{$dd['name']}*\n\n";
            $msg .= "📄 `الفاتورة` | 👤 `المريض` | 👨‍⚕️ `الطبيب` | 💵 `المبلغ` | ✅ `المدفوع` | ⏳ `الباقي` | 💰 `الحصة`\n";
        } else {
            $msg .= "🏥 *{$dd['name']}* — {$hasComm}{$rateTxt}\n\n";
            $msg .= "💵 `المبلغ` | ✅ `المدفوع` | ⏳ `الباقي` | 💰 `حصتك`\n";
        }

        $deptTotal = 0; $deptCollected = 0; $deptShare = 0;
        $pdfItems = [];

        foreach ($dd['items'] as $p) {
            $due = (float)$p['amount_due'];
            $collected = (float)$p['amount_collected'];
            $remaining = (float)$p['amount_remaining'];
            $docId = (int)$p['doctor_id'];

            // حساب الحصة لجميع الأدوار
            $docRateInfo = $doctorRateMap[$docId][$deptId] ?? ['rate' => 0, 'type' => 'COLLECTED'];
            $docRate = $docRateInfo['rate'];
            $docCommType = $docRateInfo['type'];
            $docBase = match($docCommType) {
                'REVENUE' => $due, 'COLLECTED' => $collected,
                'PROCEDURE' => $due, 'PROFIT' => $collected * 0.7,
                default => $collected,
            };
            $share = $docRate > 0 ? round($docBase * $docRate / 100, 2) : 0;

            // الفني/الممرض: الحصة تُحسب بنسبته الخاصة على حركات قسمه
            if (!$isAccountant && !$isDoctor) {
                $myRateInfo = $doctorRateMap[$user['id']][$deptId] ?? ['rate' => 0, 'type' => 'COLLECTED'];
                $myBase = match($myRateInfo['type'] ?? 'COLLECTED') {
                    'REVENUE', 'PROCEDURE' => $due,
                    'PROFIT' => $collected * 0.7,
                    default => $collected,
                };
                $share = ($myRateInfo['rate'] > 0) ? round($myBase * $myRateInfo['rate'] / 100, 2) : 0;
            }
            $docName = $p['doc_first'] && $p['doc_last'] ? "{$p['doc_first']} {$p['doc_last']}" : '—';

            $deptTotal += $due;
            $deptCollected += $collected;
            $deptShare += $share;

            if ($isAccountant) {
                $msg .= "📄 {$p['invoice_number']} | 👤 {$p['patient_name']} | 👨‍⚕️ {$docName}\n";
                $msg .= "💵 \$" . number_format($due, 2) . " | ✅ \$" . number_format($collected, 2) . " | ⏳ \$" . number_format($remaining, 2) . " | 💰 \$" . number_format($share, 2) . "\n\n";
            } else {
                $msg .= "👤 {$p['patient_name']} 📁 #{$p['patient_number']}\n";
                $msg .= "• {$p['service_name_ar']}\n";
                $msg .= "💵 \$" . number_format($due, 2) . " | ✅ \$" . number_format($collected, 2) . " | ⏳ \$" . number_format($remaining, 2) . " | 💰 \$" . number_format($share, 2) . "\n\n";
            }

            $pdfItem = [
                'patient' => $p['patient_name'], 'number' => $p['patient_number'],
                'date' => $p['visit_date'], 'service' => $p['service_name_ar'],
                'due' => $due, 'collected' => $collected,
                'remaining' => $remaining, 'share' => $share,
            ];
            if ($isAccountant) {
                $pdfItem['doctor'] = $docName;
                $pdfItem['invoice'] = $p['invoice_number'];
            }
            $pdfItems[] = $pdfItem;
        }

        $hourlyAmount = 0;
        if (!$isAccountant && $hasHourly && $totalHours > 0) {
            $hourlyAmount = $hourlyRate * $totalHours;
            $msg .= "⏰ أجر الساعة (\$" . number_format($hourlyRate, 2) . " × {$totalHours} ساعة)\n";
            $msg .= "💵 \$" . number_format($hourlyAmount, 2) . " | ✅ \$" . number_format($hourlyAmount, 2) . " | ⏳ \$0.00 | 💰 \$" . number_format($hourlyAmount, 2) . "\n\n";
        }

        $deptShareTotal = $deptShare + $hourlyAmount;
        $grandTotalCollected += $deptCollected;
        $grandTotalShare += $deptShare;
        $grandHourlyShare += $hourlyAmount;

        $deptRemaining = $deptTotal - $deptCollected;
        if ($isAccountant) {
            $msg .= "📊 *إجمالي {$dd['name']}*\t💰 \$" . number_format($deptTotal, 2) . " | ✅ \$" . number_format($deptCollected, 2) . " | ⏳ \$" . number_format($deptRemaining, 2) . " | 💰 \$" . number_format($deptShare, 2) . "\n";
        } else {
            $msg .= "📊 *إجمالي {$dd['name']}*\t\$" . number_format($deptTotal, 2) . " | \$" . number_format($deptCollected, 2) . " | \$" . number_format($deptRemaining, 2) . " | \$" . number_format($deptShareTotal, 2) . "\n";
        }

        $pdfData['departments'][] = [
            'name' => $dd['name'],
            'rateText' => $isAccountant ? '' : "{$hasComm}{$rateTxt}",
            'items' => $pdfItems,
            'hourly' => (!$isAccountant && $hasHourly && $hourlyAmount > 0) ? ['amount' => $hourlyAmount] : null,
            'total' => $deptTotal, 'collected' => $deptCollected,
            'remaining' => $deptRemaining, 'shareTotal' => $deptShareTotal,
        ];
    }

    $grandTotalDue = 0;
    foreach ($procedures as $p) { $grandTotalDue += (float)$p['amount_due']; }
    $grandRemaining = $grandTotalDue - $grandTotalCollected;
    $grandAll = $grandTotalShare + $grandHourlyShare;

    $msg .= "━━━━━━━━━━━━━━━━\n";
    $msg .= "📊 *الإجمالي العام:*\n";
    $msg .= "💵 \$" . number_format($grandTotalDue, 2) . " | ✅ \$" . number_format($grandTotalCollected, 2) . " | ⏳ \$" . number_format($grandRemaining, 2) . " | 💰 *\$" . number_format($grandAll, 2) . "*\n";

    if (!$isAccountant && $includeSalary && $salaryInfo) {
        $msg .= "\n━━━━━━━━━━━━━━━━\n";
        $msg .= "💼 *نظام الراتب:* {$salaryInfo['system_name_ar']}\n";
        $bs = (float)$salaryInfo['base_salary']; $hr = (float)$salaryInfo['hourly_rate']; $pb = (float)$salaryInfo['performance_bonus'];
        if ($bs > 0) $msg .= "   💰 أساسي: \$" . number_format($bs, 2) . "\n";
        if ($hr > 0) $msg .= "   ⏰ ساعة: \$" . number_format($hr, 2) . "\n";
        if ($pb > 0) $msg .= "   🎁 مكافأة: \$" . number_format($pb, 2) . "\n";
        $sc = (float)$salaryInfo['commission_rate']; $st = $salaryInfo['commission_type'] ?? 'COLLECTED';
        if ($sc > 0) {
            $tl = match($st) { 'REVENUE' => 'إيرادات', 'COLLECTED' => 'محصل', 'PROCEDURE' => 'إجراءات', 'PROFIT' => 'ربح', default => $st };
            $msg .= "   📊 عمولة نظام: {$sc}% على {$tl}\n";
        }
        $ms = date('Y-m-01', strtotime($dateFrom));
        $ss = $pdo->prepare("SELECT status, net_salary, COALESCE(paid_amount,0) AS paid_amount FROM salary_payments WHERE employee_id=? AND salary_month=? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1");
        $ss->execute([$user['id'], $ms]);
        $sr = $ss->fetch();
        if ($sr) {
            $ns = (float)$sr['net_salary']; $ps = (float)$sr['paid_amount'];
            $msg .= "\n💼 *الراتب الشهري:*\n";
            $msg .= "   💰 صافي: \$" . number_format($ns, 2) . "\n";
            if ($sr['status'] === 'PAID' || ($ns > 0 && $ps >= $ns)) $msg .= "   ✅ *مدفوع كلياً* 💰\n";
            elseif ($ps > 0) $msg .= "   ⚠️ *مدفوع جزئياً* (\$" . number_format($ps, 2) . " من \$" . number_format($ns, 2) . ")\n";
            else $msg .= "   ⏳ *لم يصرف بعد*\n";
        }
    }

    if (!empty($reversalRows)) {
        $msg .= "\n━━━━━━━━━━━━━━━━\n" . mmcReversalNoticeText($reversalRows) . "\n";
    }
    $msg .= "━━━━━━━━━━━━━━━━\n\n*" . getClinicDisplayName() . "* 🏥";
    $pdfData['grand'] = ['due' => $grandTotalDue, 'collected' => $grandTotalCollected, 'remaining' => $grandRemaining, 'share' => $grandAll];
    $pdfData['reversals'] = $reversalRows;
    $pdfData['reversalNotice'] = mmcReversalNoticeText($reversalRows, false);

    // ===== جدول الايصالات (للمحاسب فقط) =====
    $receiptData = [];
    if ($isAccountant) {
        $stmtRec = $pdo->prepare("
            SELECT r.id, r.receipt_number, r.payment_date, r.amount_in_usd,
                   CONCAT(pt.first_name, ' ', pt.last_name) AS patient_name, pt.patient_number,
                   pv.doctor_id, em.first_name AS doc_first, em.last_name AS doc_last,
                   i.id AS invoice_id, i.total_amount,
                   ii.total_price AS item_price, s.department_id
            FROM receivables r
            JOIN invoices i ON r.invoice_id = i.id AND i.deleted_at IS NULL AND i.status != 'CANCELLED'
            JOIN patients pt ON i.patient_id = pt.id AND pt.deleted_at IS NULL
            JOIN patient_visits pv ON i.visit_id = pv.id AND pv.deleted_at IS NULL
            LEFT JOIN employees em ON pv.doctor_id = em.id
            JOIN invoice_items ii ON ii.invoice_id = i.id AND ii.deleted_at IS NULL
            JOIN services s ON ii.service_id = s.id AND s.deleted_at IS NULL
            WHERE r.status = 'COMPLETED' AND r.deleted_at IS NULL
              AND pv.doctor_id = ?
              AND r.payment_date BETWEEN ? AND ?
            ORDER BY r.payment_date, r.id, ii.id
        ");
        $stmtRec->execute([$user['id'], $dateFrom, $dateTo]);
        $rows = $stmtRec->fetchAll();

        // تجميع الايصالات وحساب الحصص
        $receiptGroups = [];
        foreach ($rows as $rec) {
            $rid = (int)$rec['id'];
            if (!isset($receiptGroups[$rid])) {
                $receiptGroups[$rid] = [
                    'receipt_number' => $rec['receipt_number'],
                    'payment_date'   => $rec['payment_date'],
                    'amount_paid'    => (float)$rec['amount_in_usd'],
                    'patient_name'   => $rec['patient_name'],
                    'patient_number' => $rec['patient_number'],
                    'doctor_id'      => (int)$rec['doctor_id'],
                    'doc_name'       => $rec['doc_first'] && $rec['doc_last'] ? "{$rec['doc_first']} {$rec['doc_last']}" : '—',
                    'invoice_id'     => (int)$rec['invoice_id'],
                    'invoice_total'  => (float)$rec['total_amount'],
                    'items'          => [],
                ];
            }
            $receiptGroups[$rid]['items'][] = [
                'dept_id'    => (int)$rec['department_id'],
                'item_price' => (float)$rec['item_price'],
            ];
        }

        if (!empty($receiptGroups)) {
            $msg .= "\n━━━━━━━━━━━━━━━━\n";
            $msg .= "🧾 *جدول الايصالات*\n\n";
            $msg .= "📅 `التاريخ` | 🆔 `رقم الايصال` | 👤 `المريض` | 💵 `المبلغ` | 🏥 `حصة المركز` | 👨‍⚕️ `الطبيب` | 💰 `حصة الطبيب`\n";

            $grandReceiptPaid = 0; $grandReceiptCenter = 0; $grandReceiptDoctor = 0;

            foreach ($receiptGroups as $rg) {
                $docShare = 0;
                $invTotal = $rg['invoice_total'];

                foreach ($rg['items'] as $item) {
                    $ratio = $invTotal > 0 ? $item['item_price'] / $invTotal : 0;
                    $itemCollected = $rg['amount_paid'] * $ratio;

                    $rateInfo = $doctorRateMap[$rg['doctor_id']][$item['dept_id']] ?? ['rate' => 0, 'type' => 'COLLECTED'];
                    $base = match($rateInfo['type']) {
                        'REVENUE' => $itemCollected, 'COLLECTED' => $itemCollected,
                        'PROCEDURE' => $item['item_price'], 'PROFIT' => $itemCollected * 0.7,
                        default => $itemCollected,
                    };
                    $docShare += $rateInfo['rate'] > 0 ? round($base * $rateInfo['rate'] / 100, 2) : 0;
                }

                $centerShare = round($rg['amount_paid'] - $docShare, 2);
                $grandReceiptPaid += $rg['amount_paid'];
                $grandReceiptCenter += $centerShare;
                $grandReceiptDoctor += $docShare;

                $msg .= "📅 {$rg['payment_date']} | 🆔 {$rg['receipt_number']} | 👤 {$rg['patient_name']}\n";
                $msg .= "💵 \$" . number_format($rg['amount_paid'], 2) . " | 🏥 \$" . number_format($centerShare, 2) . " | 👨‍⚕️ {$rg['doc_name']} | 💰 \$" . number_format($docShare, 2) . "\n\n";

                $receiptData[] = [
                    'date'          => $rg['payment_date'],
                    'receipt'       => $rg['receipt_number'],
                    'patient'       => $rg['patient_name'],
                    'amount_paid'   => $rg['amount_paid'],
                    'center_share'  => $centerShare,
                    'doctor'        => $rg['doc_name'],
                    'doctor_share'  => $docShare,
                ];
            }

            $msg .= "📊 *إجمالي الايصالات:* " . count($receiptGroups) . " ايصال\n";
            $msg .= "💵 \$" . number_format($grandReceiptPaid, 2) . " | 🏥 \$" . number_format($grandReceiptCenter, 2) . " | 👨‍⚕️ \$" . number_format($grandReceiptDoctor, 2) . "\n";
        }
    }
    $pdfData['receipts'] = $receiptData;
    if ($isAccountant) {
        $pdfData['columns'] = [
            ['key' => 'patient', 'label' => 'المريض'],
            ['key' => 'number', 'label' => 'رقم الملف'],
            ['key' => 'doctor', 'label' => 'الطبيب'],
            ['key' => 'date', 'label' => 'تاريخ الإجراء'],
            ['key' => 'service', 'label' => 'الخدمة'],
            ['key' => 'invoice', 'label' => 'رقم الفاتورة'],
            ['key' => 'due', 'label' => 'المبلغ'],
            ['key' => 'collected', 'label' => 'المدفوع'],
            ['key' => 'remaining', 'label' => 'الباقي'],
            ['key' => 'share', 'label' => 'حصة الطبيب'],
        ];
        $pdfData['receiptColumns'] = [
            ['key' => 'date', 'label' => 'التاريخ'],
            ['key' => 'receipt', 'label' => 'رقم الايصال'],
            ['key' => 'patient', 'label' => 'المريض'],
            ['key' => 'amount_paid', 'label' => 'المبلغ'],
            ['key' => 'center_share', 'label' => 'حصة المركز'],
            ['key' => 'doctor', 'label' => 'الطبيب'],
            ['key' => 'doctor_share', 'label' => 'حصة الطبيب'],
        ];
    } else {
        $pdfData['columns'] = [
            ['key' => 'patient', 'label' => 'المريض'],
            ['key' => 'number', 'label' => 'رقم الملف'],
            ['key' => 'date', 'label' => 'تاريخ الإجراء'],
            ['key' => 'service', 'label' => 'الخدمة'],
            ['key' => 'due', 'label' => 'المبلغ'],
            ['key' => 'collected', 'label' => 'المدفوع'],
            ['key' => 'remaining', 'label' => 'الباقي'],
            ['key' => 'share', 'label' => 'حصتك'],
        ];
        $pdfData['receiptColumns'] = [];
    }
    if (!$isAccountant && $includeSalary && $salaryInfo) {
        $pdfData['salary'] = ['system' => $salaryInfo['system_name_ar']];
    }
    $excelFile = generateKashfExcel($pdfData);
    if ($excelFile) {
        sendTelegramDocument($chatId, $excelFile, "{$icon} {$pdfData['title']} — {$employeeLabel}");
        @unlink($excelFile);
    } else {
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
    }
}

// ===== تقارير المواعيد الموحّدة (XLSX) =====

function generateAppointmentsExcel($data) {
    if (!loadSpreadsheet()) return null;

    $ss = new PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $ss->getActiveSheet();
    $sheet->setRightToLeft(true);
    $sheet->setTitle(' المواعيد');

    $statusMap = [
        'SCHEDULED' => 'مجدول', 'CONFIRMED' => 'مؤكد', 'IN_PROGRESS' => 'قيد التنفيذ',
        'COMPLETED' => 'مكتمل', 'CANCELLED' => 'ملغي', 'NO_SHOW' => 'لم يحضر',
    ];
    $typeMap = ['NEW' => 'جديد', 'FOLLOW_UP' => 'متابعة', 'CHECKUP' => 'فحص', 'EMERGENCY' => 'طوارئ'];
    $hdrFill = 'D6E4F0';
    $totFill = 'FCE4D6';

    $row = 1;
    $sheet->setCellValue("A{$row}", ($data['icon'] ?? '') . ' ' . ($data['title'] ?? ' المواعيد'));
    $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(16);
    $row++;
    $sheet->setCellValue("A{$row}", 'الموظف: ' . ($data['employee'] ?? ''));
    $row++;
    $sheet->setCellValue("A{$row}", 'الفترة: ' . ($data['period'] ?? ''));
    $row += 2;

    $cols = ['رقم الموعد', 'التاريخ', 'الوقت', 'المدة', 'المريض', 'الهاتف', 'الطبيب', 'الخدمة', 'القسم', 'الحالة', 'النوع'];
    $c = 0;
    foreach ($cols as $h) {
        $col = chr(ord('A') + $c);
        $sheet->setCellValue("{$col}{$row}", $h);
        $c++;
    }
    $sheet->getStyle("A{$row}:K{$row}")->getFont()->setBold(true);
    $sheet->getStyle("A{$row}:K{$row}")->getFill()->setFillType(PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB($hdrFill);
    $row++;

    foreach (($data['appointments'] ?? []) as $a) {
        $sheet->setCellValue("A{$row}", $a['number'] ?? '');
        $sheet->setCellValue("B{$row}", !empty($a['date']) ? formatDateAr($a['date']) : '');
        $sheet->setCellValue("C{$row}", !empty($a['time']) ? formatTimeAr($a['time']) : '');
        $sheet->setCellValue("D{$row}", ($a['duration'] ?? 30) . ' د');
        $sheet->setCellValue("E{$row}", $a['patient'] ?? '');
        $sheet->setCellValue("F{$row}", $a['phone'] ?? '');
        $sheet->setCellValue("G{$row}", $a['doctor'] ?? '');
        $sheet->setCellValue("H{$row}", $a['service'] ?? '');
        $sheet->setCellValue("I{$row}", $a['department'] ?? '');
        $sheet->setCellValue("J{$row}", $statusMap[$a['status']] ?? ($a['status'] ?? ''));
        $sheet->setCellValue("K{$row}", $typeMap[$a['type']] ?? ($a['type'] ?? ''));
        $row++;
    }

    $total = count($data['appointments'] ?? []);
    $sheet->setCellValue("A{$row}", 'إجمالي المواعيد: ' . $total);
    $sheet->getStyle("A{$row}:K{$row}")->getFont()->setBold(true);
    $sheet->getStyle("A{$row}:K{$row}")->getFill()->setFillType(PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB($totFill);
    $row++;
    $sheet->setCellValue("A{$row}", '" . getClinicDisplayName() . " 🏥');
    $sheet->getStyle("A{$row}")->getFont()->setBold(true);

    foreach (range('A', 'K') as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }

    $path = sys_get_temp_dir() . '/appt_' . uniqid('', true) . '.xlsx';
    $writer = new PhpOffice\PhpSpreadsheet\Writer\Xlsx($ss);
    try { $writer->save($path); } catch (Throwable $e) { return null; }
    return $path;
}

function sendAppointmentsPeriod($pdo, $chatId, $user, $dateFrom, $dateTo, $label) {
    $isPatient = ($user['type'] ?? '') === 'PATIENT';
    $isMedical = !$isPatient && ($user['role'] ?? '') === 'MEDICAL';
    $prefix = $isMedical ? 'د.' : '';
    $employeeName = "{$prefix}{$user['first_name']} {$user['last_name']}";

    if ($isPatient) {
        // المريض يرى مواعيده هو فقط حتى لو وصلته قائمة الأوامر العامة
        $doctorFilter = "a.patient_id = ?";
        $params = [$user['id'], $dateFrom, $dateTo];
    } elseif ($isMedical) {
        $doctorFilter = "a.doctor_id = ?";
        $params = [$user['id'], $dateFrom, $dateTo];
    } else {
        $doctorFilter = "1=1";
        $params = [$dateFrom, $dateTo];
    }

    $stmt = $pdo->prepare("
        SELECT a.appointment_number, a.appointment_date, a.appointment_time, a.duration,
               a.status, a.appointment_type, a.notes,
               CONCAT(p.first_name, ' ', p.last_name) as patient_name, p.phone as patient_phone,
               CONCAT(e.first_name, ' ', e.last_name) as doctor_name,
               s.service_name_ar, d.department_name
        FROM appointments a
        JOIN patients p ON a.patient_id = p.id AND p.deleted_at IS NULL
        JOIN employees e ON a.doctor_id = e.id
        JOIN departments d ON a.department_id = d.id AND d.deleted_at IS NULL
        LEFT JOIN services s ON a.service_id = s.id
        WHERE a.deleted_at IS NULL
          AND {$doctorFilter}
          AND a.appointment_date BETWEEN ? AND ?
        ORDER BY a.appointment_date, a.appointment_time
    ");
    $stmt->execute($params);
    $appointments = $stmt->fetchAll();

    if (empty($appointments)) {
        $msg = "📅 *{$label}* — المواعيد\n\n";
        $msg .= "👨‍⚕️ {$employeeName}\n";
        $msg .= "📅 الفترة: " . formatDateAr($dateFrom) . " إلى " . formatDateAr($dateTo) . "\n\n";
        $msg .= "✅ لا توجد مواعيد لهذه الفترة.\n\n";
        $msg .= "━━━━━━━━━━━━━━━━\n*" . getClinicDisplayName() . "* 🏥";
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
        return;
    }

    $data = [
        'icon' => '📅',
        'title' => " المواعيد — {$label}",
        'employee' => $employeeName,
        'period' => formatDateAr($dateFrom) . ' إلى ' . formatDateAr($dateTo),
        'appointments' => [],
    ];

    foreach ($appointments as $a) {
        $data['appointments'][] = [
            'number'     => $a['appointment_number'],
            'date'       => $a['appointment_date'],
            'time'       => $a['appointment_time'],
            'duration'   => $a['duration'] ?? 30,
            'patient'    => $a['patient_name'],
            'phone'      => $a['patient_phone'] ?? '',
            'doctor'     => $a['doctor_name'],
            'service'    => $a['service_name_ar'] ?? '',
            'department' => $a['department_name'] ?? '',
            'status'     => $a['status'],
            'type'       => $a['appointment_type'],
        ];
    }

    $excelFile = generateAppointmentsExcel($data);
    if ($excelFile) {
        sendTelegramDocument($chatId, $excelFile, "📅 {$label} — {$employeeName}");
        @unlink($excelFile);
    } else {
        $fb = "📅 *{$label}* — المواعيد\n\n👨‍⚕️ {$employeeName}\n📅 الفترة: " . formatDateAr($dateFrom) . " إلى " . formatDateAr($dateTo) . "\n\n";
        $i = 1;
        foreach (($data['appointments'] ?? []) as $a) {
            $fb .= "{$i}. " . formatDateAr($a['date']) . " " . formatTimeAr($a['time']) . " — {$a['patient']} ({$a['doctor']})\n";
            $i++;
        }
        $fb .= "\n━━━━━━━━━━━━━━━━\n*" . getClinicDisplayName() . "* 🏥";
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $fb, 'parse_mode' => 'Markdown']);
    }
}

// ===== التقرير المالي / الإيرادات للمحاسب (نموذج موحّد: 3 أقسام) =====

// ترتيب العملات حسب الأولوية: دولار، تركي، سوري، ثم الباقي
function mmcOrderCurrencies($codes) {
    $priority = ['USD', 'TRY', 'SYP'];
    $codes = array_values(array_unique($codes));
    usort($codes, function ($a, $b) use ($priority) {
        $ia = array_search($a, $priority, true);
        $ib = array_search($b, $priority, true);
        if ($ia === false && $ib === false) return strcmp($a, $b);
        if ($ia === false) return 1;
        if ($ib === false) return -1;
        return $ia - $ib;
    });
    return $codes;
}

// رقم عمود إكسل من فهرس صفري
function mmcColLetter($idx) {
    $s = '';
    $idx++;
    while ($idx > 0) {
        $r = ($idx - 1) % 26;
        $s = chr(65 + $r) . $s;
        $idx = intval(($idx - 1) / 26);
    }
    return $s;
}

// ترجمة طريقة الدفع إلى العربية (للترتيب والعرض)
function mmcPaymentMethodAr($m) {
    return match ($m) {
        'CASH' => 'نقدي',
        'CREDIT_CARD' => 'بطاقة ائتمان',
        'BANK_TRANSFER' => 'حوالة بنكية',
        'CHECK' => 'شيك',
        'MOBILE_WALLET' => 'محفظة إلكترونية',
        'INSTALLMENT' => 'تقسيط',
        default => ($m ?: '—'),
    };
}

// مولّد Excel موحّد للتقارير ثلاثية الأقسام (مالي / مصروفات)
function mmcGenerateReportExcel($opts) {
    if (!loadSpreadsheet()) return null;
    $ss = new PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $ss->getActiveSheet();
    $sheet->setRightToLeft(true);
    $sheet->setTitle($opts['sheet'] ?? 'تقرير');
    $money = function ($v) { return is_numeric($v) ? (float)$v : 0; };
    $red = 'FFFF0000';
    $row = 1;

    // العنوان
    $sheet->setCellValue("A{$row}", ($opts['icon'] ?? '📊') . ' ' . ($opts['title'] ?? 'تقرير'));
    $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(16);
    $row++;
    $sheet->setCellValue("A{$row}", 'الفترة: ' . ($opts['period'] ?? ''));
    $row += 2;

    // القسم الأول: ملخص حسب القسم/التصنيف
    $sheet->setCellValue("A{$row}", 'أولاً: ' . ($opts['sectionA']['title'] ?? 'الملخص'));
    $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(13);
    $row++;
    $aHead = $opts['sectionA']['header'] ?? ['البند', 'الإجمالي بالعملة الافتراضية (USD)'];
    foreach ($aHead as $i => $h) { $sheet->setCellValue(mmcColLetter($i) . "{$row}", $h); }
    $sheet->getStyle("A{$row}:" . mmcColLetter(count($aHead) - 1) . "{$row}")->getFont()->setBold(true);
    $row++;
    foreach (($opts['sectionA']['rows'] ?? []) as $r) {
        $sheet->setCellValue("A{$row}", $r['name']);
        $sheet->setCellValue("B{$row}", $money($r['usd']));
        $row++;
    }
    if (!empty($opts['sectionA']['rows'])) {
        $sheet->setCellValue("A{$row}", 'الإجمالي');
        $sheet->setCellValue("B{$row}", $money($opts['sectionA']['totalUsd'] ?? 0));
        $sheet->getStyle("A{$row}:B{$row}")->getFont()->setBold(true);
        $row++;
    }
    $row++;

    // القسم الثاني: جدول الإيصالات المبسّط
    $sheet->setCellValue("A{$row}", 'ثانيًا: ' . ($opts['sectionB']['title'] ?? 'جدول الإيصالات'));
    $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(13);
    $row++;
    $bHead = $opts['sectionB']['header'];
    foreach ($bHead as $i => $h) { $sheet->setCellValue(mmcColLetter($i) . "{$row}", $h); }
    $lastB = mmcColLetter(count($bHead) - 1);
    $sheet->getStyle("A{$row}:{$lastB}{$row}")->getFont()->setBold(true);
    $row++;
    foreach (($opts['sectionB']['rows'] ?? []) as $r) {
        foreach ($r as $i => $v) { $sheet->setCellValue(mmcColLetter($i) . "{$row}", $v); }
        $row++;
    }
    if (!empty($opts['sectionB']['footer'])) {
        foreach ($opts['sectionB']['footer'] as $i => $v) { $sheet->setCellValue(mmcColLetter($i) . "{$row}", $v); }
        $sheet->getStyle("A{$row}:{$lastB}{$row}")->getFont()->setBold(true);
        $row++;
    }
    $row++;

    // القسم الثالث: التحليل حسب العملة
    $sheet->setCellValue("A{$row}", 'ثالثًا: ' . ($opts['sectionC']['title'] ?? 'التحليل حسب العملة'));
    $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(13);
    $row++;
    $curCols = $opts['sectionC']['curCols'];
    $curNames = $opts['sectionC']['curNames'];
    $showExec = !empty($opts['sectionC']['showExecutor']);
    $cHead = ['التاريخ', 'رقم الإيصال/المرجع', 'طريقة الدفع'];
    if ($showExec) { $cHead[] = 'اسم منفذ الإجراء'; }
    foreach ($curCols as $cc) { $cHead[] = ($curNames[$cc] ?? $cc); }
    $cHead[] = 'المدفوع';
    $cHead[] = 'المعادل (USD)';
    foreach ($cHead as $i => $h) { $sheet->setCellValue(mmcColLetter($i) . "{$row}", $h); }
    $lastC = mmcColLetter(count($cHead) - 1);
    $sheet->getStyle("A{$row}:{$lastC}{$row}")->getFont()->setBold(true);
    $row++;
    foreach (($opts['sectionC']['rows'] ?? []) as $r) {
        $ci = 0;
        $sheet->setCellValue(mmcColLetter($ci++) . "{$row}", $r['date']);
        $sheet->setCellValue(mmcColLetter($ci++) . "{$row}", $r['ref']);
        $sheet->setCellValue(mmcColLetter($ci++) . "{$row}", $r['pm'] ?? '—');
        if ($showExec) { $sheet->setCellValue(mmcColLetter($ci++) . "{$row}", $r['executor'] ?? '—'); }
        foreach ($curCols as $cc) {
            $sheet->setCellValue(mmcColLetter($ci++) . "{$row}", $money($r['curvals'][$cc] ?? 0));
        }
        $sheet->setCellValue(mmcColLetter($ci++) . "{$row}", $money($r['paid']));
        $sheet->setCellValue(mmcColLetter($ci++) . "{$row}", $money($r['usd']));
        if (!empty($r['exchange'])) {
            $sheet->getStyle("A{$row}:{$lastC}{$row}")->getFont()->getColor()->setARGB($red);
        }
        $row++;
    }
    // مجاميع القسم الثالث
    $ci = 0;
    $sheet->setCellValue(mmcColLetter($ci++) . "{$row}", 'إجمالي حسب العملة');
    $ci++; // عمود رقم الإيصال/المرجع
    $ci++; // عمود طريقة الدفع
    if ($showExec) { $ci++; } // عمود منفذ الإجراء
    foreach ($curCols as $cc) {
        $sheet->setCellValue(mmcColLetter($ci++) . "{$row}", $money($opts['sectionC']['totalsCur'][$cc] ?? 0));
    }
    $sheet->setCellValue(mmcColLetter($ci++) . "{$row}", $money($opts['sectionC']['totalPaid'] ?? 0));
    $sheet->setCellValue(mmcColLetter($ci++) . "{$row}", $money($opts['sectionC']['grandUsd'] ?? 0));
    $sheet->getStyle("A{$row}:{$lastC}{$row}")->getFont()->setBold(true);
    // القسم الرابع: حصة الطبيب/منفذ الإجراء لكل سند قبض
    $maxLast = $lastC;
    if (!empty($opts['sectionD'])) {
        $row++;
        $sheet->setCellValue("A{$row}", 'رابعًا: ' . ($opts['sectionD']['title'] ?? 'حصة الطبيب/منفذ الإجراء'));
        $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(13);
        $row++;
        $dHead = $opts['sectionD']['header'];
        foreach ($dHead as $i => $h) { $sheet->setCellValue(mmcColLetter($i) . "{$row}", $h); }
        $lastD = mmcColLetter(count($dHead) - 1);
        $sheet->getStyle("A{$row}:{$lastD}{$row}")->getFont()->setBold(true);
        $maxLast = $lastD;
        $row++;
        foreach (($opts['sectionD']['rows'] ?? []) as $r) {
            foreach ($r as $i => $v) { $sheet->setCellValue(mmcColLetter($i) . "{$row}", $v); }
            $row++;
        }
        if (!empty($opts['sectionD']['footer'])) {
            foreach ($opts['sectionD']['footer'] as $i => $v) { $sheet->setCellValue(mmcColLetter($i) . "{$row}", $v); }
            $sheet->getStyle("A{$row}:{$lastD}{$row}")->getFont()->setBold(true);
            $row++;
        }
    }

    // القسم الخامس: إفصاح رقابي — حركات مُعكسة بسند قيد عكسي (صافي الأثر صفر)
    if (!empty($opts['sectionE']['rows'])) {
        $row++;
        $sheet->setCellValue("A{$row}", 'خامسًا: ' . ($opts['sectionE']['title'] ?? 'إفصاح: حركات مُعكسة'));
        $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(13);
        $row++;
        $eHead = $opts['sectionE']['header'];
        foreach ($eHead as $i => $h) { $sheet->setCellValue(mmcColLetter($i) . "{$row}", $h); }
        $lastE = mmcColLetter(count($eHead) - 1);
        $sheet->getStyle("A{$row}:{$lastE}{$row}")->getFont()->setBold(true);
        $maxLast = $lastE;
        $row++;
        foreach ($opts['sectionE']['rows'] as $r) {
            foreach ($r as $i => $v) { $sheet->setCellValue(mmcColLetter($i) . "{$row}", $v); }
            $row++;
        }
        if (!empty($opts['sectionE']['footer'])) {
            foreach ($opts['sectionE']['footer'] as $i => $v) { $sheet->setCellValue(mmcColLetter($i) . "{$row}", $v); }
            $sheet->getStyle("A{$row}:{$lastE}{$row}")->getFont()->setBold(true);
            $row++;
        }
        $sheet->setCellValue("A{$row}", 'صافي الأثر على الإيراد والتحصيل = 0.00 USD (تصحيح توثيقي لا إيراد جديد).');
        $row++;
    }

    $row++;
    $sheet->setCellValue("A{$row}", '" . getClinicDisplayName() . " 🏥');
    $sheet->getStyle("A{$row}")->getFont()->setBold(true);

    foreach (range('A', $maxLast) as $col) { $sheet->getColumnDimension($col)->setAutoSize(true); }

    $path = sys_get_temp_dir() . '/' . ($opts['tmp'] ?? 'rep_') . uniqid('', true) . '.xlsx';
    $writer = new PhpOffice\PhpSpreadsheet\Writer\Xlsx($ss);
    try { $writer->save($path); } catch (Throwable $e) { return null; }
    return $path;
}

function sendFinancialReport($pdo, $chatId, $dateFrom, $dateTo, $periodLabel, $title = 'التقرير المالي') {
    $stmtCur = $pdo->prepare("SELECT currency_code, currency_name_ar FROM currencies WHERE is_active = 1");
    $stmtCur->execute();
    $curNames = [];
    foreach ($stmtCur->fetchAll() as $c) { $curNames[$c['currency_code']] = $c['currency_name_ar']; }

    $stmt = $pdo->prepare("
        SELECT r.receipt_number, r.receivables_date, r.amount_paid, r.paid_currency, r.amount_in_usd, r.transaction_type,
               r.payment_method,
               i.invoice_number, i.total_amount,
               pv.department_id, d.department_name,
               e.first_name AS exec_first, e.last_name AS exec_last,
               CONCAT(p.first_name, ' ', p.last_name) AS patient_name
        FROM receivables r
        LEFT JOIN invoices i ON i.id = r.invoice_id AND i.deleted_at IS NULL
        LEFT JOIN patient_visits pv ON pv.id = i.visit_id AND pv.deleted_at IS NULL
        LEFT JOIN departments d ON d.id = pv.department_id AND d.deleted_at IS NULL
        LEFT JOIN employees e ON e.id = pv.doctor_id
        LEFT JOIN patients p ON p.id = r.patient_id AND p.deleted_at IS NULL
        WHERE r.deleted_at IS NULL AND r.status = 'COMPLETED'
          AND r.transaction_type IN ('PAYMENT', 'ADVANCE', 'EXCHANGE_OUT', 'REFUND')
          AND r.id NOT IN (SELECT receivable_id FROM patient_credit_consumptions WHERE receivable_id IS NOT NULL)
          AND r.id NOT IN (SELECT reversal_receipt_id FROM patient_credit_consumptions WHERE reversal_receipt_id IS NOT NULL)
          AND DATE(r.receivables_date) BETWEEN ? AND ?
        ORDER BY r.payment_method, r.receivables_date, r.receipt_number
    ");
    $stmt->execute([$dateFrom, $dateTo]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // إفصاح رقابي: الحركات المُعكسة بسند قيد عكسي (تُعرض ولا تُحتسب ضمن مبالغ التقرير)
    $reversalRows = mmcGetReversedConsumptions($pdo, $dateFrom, $dateTo);

    if (empty($rows)) {
        $msg = "📊 *{$title} — {$periodLabel}*\n\n📅 الفترة: " . formatDateAr($dateFrom) . ' إلى ' . formatDateAr($dateTo) . "\n\n✅ لا توجد حركات لهذه الفترة.\n\n";
        if (!empty($reversalRows)) $msg .= mmcReversalNoticeText($reversalRows) . "\n\n";
        $msg .= "━━━━━━━━━━━━━━━━\n*" . getClinicDisplayName() . "* 🏥";
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
        return;
    }

    $deptSummary = [];
    $receipts = [];
    $breakdown = [];
    $totalsCur = [];
    $grandUsd = 0;
    $presentCur = [];

    foreach ($rows as $r) {
        $isEx = in_array($r['transaction_type'], ['EXCHANGE_OUT', 'REFUND']);
        $sign = $isEx ? -1 : 1;
        $usd = (float)$r['amount_in_usd'] * $sign;
        $native = (float)$r['amount_paid'] * $sign;
        $cc = $r['paid_currency'];
        $presentCur[$cc] = true;
        $deptName = $r['department_name'] ?: 'عام';
        $execName = trim(($r['exec_first'] ?? '') . ' ' . ($r['exec_last'] ?? ''));
        if ($execName === '') $execName = '—';
        $pmLabel = mmcPaymentMethodAr($r['payment_method']);

        if (!isset($deptSummary[$deptName])) $deptSummary[$deptName] = 0;
        $deptSummary[$deptName] += $usd;

        $dateStr = substr($r['receivables_date'], 0, 10);

        if (!$isEx) {
            $receipts[] = [
                $dateStr,
                $r['receipt_number'],
                $pmLabel,
                $r['patient_name'] ?: '—',
                (float)$r['total_amount'],
                number_format($native, 2) . ' ' . $cc,
            ];
        }

        $curvals = [$cc => $native];
        if (!isset($totalsCur[$cc])) $totalsCur[$cc] = 0;
        $totalsCur[$cc] += $native;
        $grandUsd += $usd;
        $breakdown[] = [
            'date' => $dateStr,
            'ref' => $r['receipt_number'],
            'pm' => $pmLabel,
            'executor' => $execName,
            'curvals' => $curvals,
            'paid' => $native,
            'usd' => $usd,
            'exchange' => $isEx,
        ];
    }

    // ===== القسم الرابع: حصة الطبيب/منفذ الإجراء لكل سند قبض (حسب نوع العمولة) =====
    $stmtD = $pdo->prepare("
        SELECT r.receipt_number, r.receivables_date, r.amount_in_usd, r.payment_method,
               i.total_amount,
               ii.total_price,
               s.department_id AS proc_dept_id, d.department_name AS proc_dept_name,
               pv.doctor_id AS executor_id,
               CONCAT(em.first_name, ' ', em.last_name) AS executor_name,
               ed.commission_rate, ed.commission_type
        FROM receivables r
        JOIN invoices i ON i.id = r.invoice_id AND i.deleted_at IS NULL
        JOIN patient_visits pv ON pv.id = i.visit_id AND pv.deleted_at IS NULL
        JOIN invoice_items ii ON ii.invoice_id = i.id AND ii.deleted_at IS NULL
        JOIN services s ON s.id = ii.service_id AND s.deleted_at IS NULL
        JOIN departments d ON d.id = s.department_id AND d.deleted_at IS NULL
        LEFT JOIN employees em ON em.id = pv.doctor_id
        LEFT JOIN employee_departments ed ON ed.employee_id = pv.doctor_id AND ed.department_id = s.department_id AND ed.is_active = 1
        WHERE r.deleted_at IS NULL AND r.status = 'COMPLETED'
          AND r.transaction_type = 'PAYMENT'
          AND DATE(r.receivables_date) BETWEEN ? AND ?
        ORDER BY r.payment_method, r.receivables_date, r.receipt_number, d.department_name, ii.id
    ");
    $stmtD->execute([$dateFrom, $dateTo]);
    $dRows = $stmtD->fetchAll(PDO::FETCH_ASSOC);

    $dAgg = [];
    foreach ($dRows as $dr) {
        $receipt = $dr['receipt_number'];
        $deptId = (int)$dr['proc_dept_id'];
        $key = $receipt . '|' . $deptId;
        $totalAmt = (float)$dr['total_amount'];
        $ratio = $totalAmt > 0 ? ((float)$dr['total_price'] / $totalAmt) : 0;
        $collected = (float)$dr['amount_in_usd'] * $ratio;
        $due = (float)$dr['total_price'];
        if ($collected > $due) $collected = $due;
        $rate = (float)$dr['commission_rate'];
        $type = $dr['commission_type'] ?: 'COLLECTED';

        switch ($type) {
            case 'REVENUE':   $base = $due; break;
            case 'PROCEDURE': $base = $due; break;
            case 'COLLECTED': $base = $collected; break;
            case 'PROFIT':    $base = $collected * 0.7; break;
            default:          $base = $collected;
        }
        $share = $rate > 0 ? round($base * $rate / 100, 2) : 0;

        if (!isset($dAgg[$key])) {
            $dAgg[$key] = [
                'date' => substr($dr['receivables_date'], 0, 10),
                'receipt' => $receipt,
                'pm' => mmcPaymentMethodAr($dr['payment_method']),
                'dept' => $dr['proc_dept_name'] ?: 'عام',
                'executor' => trim($dr['executor_name'] ?? '') ?: '—',
                'type' => $type,
                'base' => 0,
                'rate' => $rate,
                'share' => 0,
            ];
        }
        $dAgg[$key]['base'] += $base;
        $dAgg[$key]['share'] += $share;
    }

    $dTypeLabel = function ($t) {
        return match ($t) {
            'REVENUE' => 'قيمة الفاتورة',
            'PROCEDURE' => 'قيمة الفاتورة',
            'COLLECTED' => 'المحصل',
            'PROFIT' => 'الربح (70% من المحصل)',
            default => $t,
        };
    };

    $dSectionRows = [];
    $dTotalShare = 0;
    foreach ($dAgg as $rowD) {
        $dSectionRows[] = [
            $rowD['date'],
            $rowD['receipt'],
            $rowD['pm'],
            $rowD['dept'],
            $rowD['executor'],
            $dTypeLabel($rowD['type']),
            number_format($rowD['base'], 2),
            ($rowD['rate'] > 0 ? number_format($rowD['rate'], 2) . '%' : '—'),
            number_format($rowD['share'], 2) . ' USD',
        ];
        $dTotalShare += $rowD['share'];
    }

    $curCols = mmcOrderCurrencies(array_keys($presentCur));

    // إفصاح الحركات المُعكسة (قسم مستقل في Excel — لا يؤثر على مبالغ التقرير)
    $sectionERows = [];
    $sectionETotal = 0;
    foreach ($reversalRows as $rv) {
        $sectionETotal += (float)$rv['amount_usd'];
        $sectionERows[] = [
            substr((string)$rv['reversed_at'], 0, 10),
            $rv['exadv_receipt'] ?? ('#' . $rv['consumption_id']),
            $rv['reversal_receipt'] ?? '—',
            $rv['invoice_number'] ?? '—',
            trim($rv['patient_name'] ?? '') ?: '—',
            number_format((float)$rv['amount_usd'], 2) . ' USD',
            trim($rv['reversed_by_name'] ?? '') ?: '—',
        ];
    }

    $aRows = []; $aTotal = 0;
    foreach ($deptSummary as $name => $usd) { $aRows[] = ['name' => $name, 'usd' => $usd]; $aTotal += $usd; }

    $invTotal = 0; $usdBTotal = 0;
    foreach ($rows as $r) {
        if ($r['transaction_type'] !== 'EXCHANGE_OUT') {
            $invTotal += (float)$r['total_amount'];
            $usdBTotal += (float)$r['amount_in_usd'];
        }
    }
    $bFooter = ['الإجمالي', '', '', '', number_format($invTotal, 2), number_format($usdBTotal, 2) . ' USD'];

    $opts = [
        'icon' => '📊',
        'title' => "{$title} — {$periodLabel}",
        'period' => formatDateAr($dateFrom) . ' إلى ' . formatDateAr($dateTo),
        'sheet' => 'التقرير المالي',
        'tmp' => 'fin_',
        'sectionA' => [
            'title' => 'ملخص الإيرادات حسب الأقسام',
            'header' => ['القسم', 'الإيراد بالعملة الافتراضية (USD)'],
            'rows' => $aRows,
            'totalUsd' => $aTotal,
        ],
        'sectionB' => [
            'title' => 'جدول الإيصالات (سندات القبض)',
            'header' => ['التاريخ', 'رقم الإيصال', 'طريقة الدفع', 'اسم المريض', 'قيمة الفاتورة', 'المدفوع حسب العملة'],
            'rows' => $receipts,
            'footer' => $bFooter,
        ],
        'sectionC' => [
            'title' => 'التحليل حسب العملة',
            'curCols' => $curCols,
            'curNames' => $curNames,
            'showExecutor' => true,
            'rows' => $breakdown,
            'totalsCur' => $totalsCur,
            'totalPaid' => '',
            'grandUsd' => $grandUsd,
        ],
        'sectionD' => [
            'title' => 'حصة الطبيب/منفذ الإجراء لكل سند قبض',
            'header' => ['التاريخ', 'رقم الإيصال', 'طريقة الدفع', 'القسم', 'المنفذ', 'نوع العمولة', 'الأساس', 'النسبة', 'الحصة (USD)'],
            'rows' => $dSectionRows,
            'footer' => ['الإجمالي', '', '', '', '', '', '', '', number_format($dTotalShare, 2) . ' USD'],
        ],
        'sectionE' => [
            'title' => 'إفصاح: حركات مُعكسة بسند قيد عكسي (صافي الأثر = صفر)',
            'header' => ['التاريخ', 'سند التوزيع', 'سند العكس', 'الفاتورة', 'المريض', 'المبلغ', 'المُعكِس'],
            'rows' => $sectionERows,
            'footer' => ['الإجمالي (للإفصاح فقط)', '', '', '', '', number_format($sectionETotal, 2) . ' USD', ''],
        ],
    ];

    $excelFile = mmcGenerateReportExcel($opts);
    if ($excelFile) {
        sendTelegramDocument($chatId, $excelFile, "📊 {$title} — {$periodLabel}");
        @unlink($excelFile);
    } else {
        $fb = "📊 *{$title} — {$periodLabel}*\n\n📅 الفترة: " . formatDateAr($dateFrom) . ' إلى ' . formatDateAr($dateTo) . "\n\n";
        $fb .= "أولاً: ملخص الأقسام (USD)\n";
        foreach ($aRows as $ar) { $fb .= "• {$ar['name']}: " . number_format($ar['usd'], 2) . "\n"; }
        $fb .= "الإجمالي: " . number_format($aTotal, 2) . " USD\n\n";
        $fb .= "ثالثًا: التحليل حسب العملة\n";
        foreach ($curCols as $cc) { $fb .= "• {$curNames[$cc]}: " . number_format($totalsCur[$cc] ?? 0, 2) . " {$cc}\n"; }
        $fb .= "المجموع الكلي: " . number_format($grandUsd, 2) . " USD\n";
        $fb .= "\nرابعًا: إجمالي حصة الطبيب/المنفذ: " . number_format($dTotalShare, 2) . " USD\n";
        if (!empty($reversalRows)) {
            $fb .= "\n━━━━━━━━━━━━━━\n" . mmcReversalNoticeText($reversalRows) . "\n";
        }
        $fb .= "\n━━━━━━━━━━━━━━\n*" . getClinicDisplayName() . "* 🏥";
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $fb, 'parse_mode' => 'Markdown']);
    }
}

function sendRevenueReport($pdo, $chatId, $dateFrom, $dateTo, $periodLabel) {
    sendFinancialReport($pdo, $chatId, $dateFrom, $dateTo, $periodLabel, 'التقرير المالي');
}

function sendReceiptsReport($pdo, $chatId, $dateFrom, $dateTo, $label) {
    sendFinancialReport($pdo, $chatId, $dateFrom, $dateTo, $label, 'الإيرادات');
}

// ===== تقرير المصروفات (سندات الصرف) للمحاسب =====

function sendExpensesReport($pdo, $chatId, $dateFrom, $dateTo, $label) {
    $stmtCur = $pdo->prepare("SELECT currency_code, currency_name_ar FROM currencies WHERE is_active = 1");
    $stmtCur->execute();
    $curNames = [];
    foreach ($stmtCur->fetchAll() as $c) { $curNames[$c['currency_code']] = $c['currency_name_ar']; }

    $stmt = $pdo->prepare("
        SELECT e.expense_number, e.reference_number, e.expense_date, e.amount, e.currency, e.description, e.description_ar,
               e.amount_in_base_currency, c.category_name_ar
        FROM operating_expenses e
        LEFT JOIN expense_categories c ON c.id = e.expense_category_id AND c.deleted_at IS NULL
        WHERE e.deleted_at IS NULL AND e.approval_status = 'APPROVED'
          AND e.expense_date BETWEEN ? AND ?
        ORDER BY e.expense_date, e.expense_number
    ");
    $stmt->execute([$dateFrom, $dateTo]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($rows)) {
        $msg = "🧾 *المصروفات — {$label}*\n\n📅 الفترة: " . formatDateAr($dateFrom) . ' إلى ' . formatDateAr($dateTo) . "\n\n✅ لا توجد مصروفات لهذه الفترة.\n\n━━━━━━━━━━━━━━\n*" . getClinicDisplayName() . "* 🏥";
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
        return;
    }

    // توحيد التقارير: المعادل المعتمد هو الحقل المخزَّن وقت الصرف، لا إعادة تحويل آخرة
    // (الدالة القديمة كانت تقسم على سعر exchange_rates فتختلف عن الملخص المالي).

    $catSummary = [];
    $receipts = [];
    $breakdown = [];
    $totalsCur = [];
    $grandUsd = 0;
    $presentCur = [];

    foreach ($rows as $r) {
        $cc = $r['currency'] ?: 'USD';
        $amount = (float)$r['amount'];
        $usd = (float)$r['amount_in_base_currency'];

        $presentCur[$cc] = true;
        $catName = $r['category_name_ar'] ?: 'أخرى';
        if (!isset($catSummary[$catName])) $catSummary[$catName] = 0;
        $catSummary[$catName] += $usd;

        $ref = $r['reference_number'] ?: $r['expense_number'];
        $dateStr = $r['expense_date'];

        $receipts[] = [
            $dateStr,
            $ref,
            $catName,
            $amount,
            number_format($amount, 2) . ' ' . $cc,
        ];

        $curvals = [$cc => $amount];
        if (!isset($totalsCur[$cc])) $totalsCur[$cc] = 0;
        $totalsCur[$cc] += $amount;
        $grandUsd += $usd;
        $breakdown[] = [
            'date' => $dateStr,
            'ref' => $ref,
            'curvals' => $curvals,
            'paid' => $amount,
            'usd' => $usd,
            'exchange' => false,
        ];
    }

    $curCols = mmcOrderCurrencies(array_keys($presentCur));
    $aRows = []; $aTotal = 0;
    foreach ($catSummary as $name => $usd) { $aRows[] = ['name' => $name, 'usd' => $usd]; $aTotal += $usd; }

    $amtTotal = 0;
    foreach ($rows as $r) { $amtTotal += (float)$r['amount']; }
    $bFooter = ['الإجمالي', '', '', number_format($amtTotal, 2), number_format($grandUsd, 2) . ' USD'];

    $opts = [
        'icon' => '🧾',
        'title' => "المصروفات — {$label}",
        'period' => formatDateAr($dateFrom) . ' إلى ' . formatDateAr($dateTo),
        'sheet' => 'المصروفات',
        'tmp' => 'exp_',
        'sectionA' => [
            'title' => 'ملخص المصروفات حسب التصنيف',
            'header' => ['التصنيف', 'الإجمالي بالعملة الافتراضية (USD)'],
            'rows' => $aRows,
            'totalUsd' => $aTotal,
        ],
        'sectionB' => [
            'title' => 'جدول المصروفات',
            'header' => ['التاريخ', 'رقم المرجع', 'التصنيف', 'قيمة المصروف', 'المدفوع حسب العملة'],
            'rows' => $receipts,
            'footer' => $bFooter,
        ],
        'sectionC' => [
            'title' => 'التحليل حسب العملة',
            'curCols' => $curCols,
            'curNames' => $curNames,
            'rows' => $breakdown,
            'totalsCur' => $totalsCur,
            'totalPaid' => '',
            'grandUsd' => $grandUsd,
        ],
    ];

    $excelFile = mmcGenerateReportExcel($opts);
    if ($excelFile) {
        sendTelegramDocument($chatId, $excelFile, "🧾 المصروفات — {$label}");
        @unlink($excelFile);
    } else {
        $fb = "🧾 *المصروفات — {$label}*\n\n📅 الفترة: " . formatDateAr($dateFrom) . ' إلى ' . formatDateAr($dateTo) . "\n\n";
        $fb .= "أولاً: ملخص التصنيفات (USD)\n";
        foreach ($aRows as $ar) { $fb .= "• {$ar['name']}: " . number_format($ar['usd'], 2) . "\n"; }
        $fb .= "الإجمالي: " . number_format($aTotal, 2) . " USD\n\n";
        $fb .= "ثالثًا: التحليل حسب العملة\n";
        foreach ($curCols as $cc) { $fb .= "• {$curNames[$cc]}: " . number_format($totalsCur[$cc] ?? 0, 2) . " {$cc}\n"; }
        $fb .= "المجموع الكلي: " . number_format($grandUsd, 2) . " USD\n";
        $fb .= "\n━━━━━━━━━━━━━━\n*" . getClinicDisplayName() . "* 🏥";
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $fb, 'parse_mode' => 'Markdown']);
    }
}



// ===== نهاية تقارير المواعيد =====

/**
 * إرسال رسالة في المحادثة الداخلية للأطباء عند رفع مريض ملفاً
 */
function notifyDoctorsAboutFile($pdo, $patientId, $patientName, $fileUrl, $fileName) {
    // جلب الأطباء الذين لديهم مواعيد مع هذا المريض
    $stmt = $pdo->prepare("
        SELECT DISTINCT e.id as employee_id
        FROM appointments a
        JOIN employees e ON a.doctor_id = e.id
        WHERE a.patient_id = ? AND a.deleted_at IS NULL
    ");
    $stmt->execute([$patientId]);
    $doctors = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($doctors)) return;

    // جلب user_id لكل طبيب
    foreach ($doctors as $doc) {
        $userStmt = $pdo->prepare("SELECT id FROM users WHERE employee_id = ? AND is_active = 1 AND deleted_at IS NULL");
        $userStmt->execute([$doc['employee_id']]);
        $userIds = $userStmt->fetchAll(PDO::FETCH_COLUMN);
        if (empty($userIds)) continue;

        $senderUserId = 1; // مستخدم النظام الافتراضي
        foreach ($userIds as $doctorUserId) {
            // البحث عن محادثة مباشرة موجودة
            $convStmt = $pdo->prepare("
                SELECT c.id FROM conversations c
                INNER JOIN conversation_participants cp1 ON c.id = cp1.conversation_id AND cp1.user_id = ? AND cp1.left_at IS NULL
                INNER JOIN conversation_participants cp2 ON c.id = cp2.conversation_id AND cp2.user_id = ? AND cp2.left_at IS NULL
                WHERE c.type = 'direct' AND c.status = 'active'
                ORDER BY c.id DESC LIMIT 1
            ");
            $convStmt->execute([$senderUserId, $doctorUserId]);
            $conv = $convStmt->fetch(PDO::FETCH_ASSOC);

            if ($conv) {
                $convId = $conv['id'];
            } else {
                $stmt2 = $pdo->prepare("INSERT INTO conversations (type, created_by) VALUES ('direct', ?)");
                $stmt2->execute([$senderUserId]);
                $convId = $pdo->lastInsertId();
                $stmt2 = $pdo->prepare("INSERT INTO conversation_participants (conversation_id, user_id) VALUES (?, ?)");
                $stmt2->execute([$convId, $senderUserId]);
                $stmt2->execute([$convId, $doctorUserId]);
            }

            $msg = "ملف جديد من مريض\n";
            $msg .= "المريض: {$patientName}\n";
            $msg .= "المحتوى: {$fileName}\n\n";
            $msg .= "رابط الملف: {$fileUrl}";

            $stmt3 = $pdo->prepare("INSERT INTO messages (conversation_id, sender_id, type, content, status, created_at) VALUES (?, ?, 'text', ?, 'sent', NOW())");
            $stmt3->execute([$convId, $senderUserId, $msg]);

            $pdo->prepare("UPDATE conversations SET updated_at = NOW() WHERE id = ?")->execute([$convId]);
        }
    }
}
