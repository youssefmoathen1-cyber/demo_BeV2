<?php
/**
 * حجز المواعيد عبر بوت تليجرام
 * إدارة تدفق المحادثة التفاعلي لحجز موعد
 */

$__telegramApi = null;

// توحيد منطقة التوقيت مع إعدادات النظام (Asia/Damascus) لتطابق منطق اليوم/الوقت مع العيادة
if (stripos(PHP_OS, 'WIN') !== 0) {
    @date_default_timezone_set('Asia/Damascus');
}

function botSend($method, $payload) {
    global $__telegramApi;
    $token = '';
    if (function_exists('getActiveTelegramToken')) {
        $token = getActiveTelegramToken();
    }
        if (empty($token)) return false;
    if (!$__telegramApi) {
        require_once __DIR__ . '/telegram_api.php';
        $__telegramApi = new TelegramAPI($token);
    }
    $url = rtrim(defined('TELEGRAM_API_BASE') ? TELEGRAM_API_BASE : (getenv('TELEGRAM_API_BASE') ?: 'https://api.telegram.org'), '/') . "/bot{$token}/{$method}";
    $result = $__telegramApi->callAPI($url, is_array($payload) ? $payload : [], 'POST');
    return $result['success'] ? json_encode($result['data']) : false;
}

function cleanupStaleSessions($pdo) {
    $stmt = $pdo->prepare("DELETE FROM booking_sessions WHERE updated_at < DATE_SUB(NOW(), INTERVAL 24 HOUR)");
    $stmt->execute();
}

function getSession($pdo, $chatId) {
    $stmt = $pdo->prepare("SELECT * FROM booking_sessions WHERE chat_id = ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$chatId]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

function saveSession($pdo, $chatId, $patientId, $step, $data) {
    $json = json_encode($data, JSON_UNESCAPED_UNICODE);
    // الجدول لا يملك UNIQUE على chat_id، فيجب التحديث على أحدث جلسة بدل INSERT مكرر
    $cur = $pdo->prepare("SELECT id FROM booking_sessions WHERE chat_id = ? ORDER BY id DESC LIMIT 1");
    $cur->execute([$chatId]);
    $sid = $cur->fetchColumn();
    if ($sid) {
        $up = $pdo->prepare("UPDATE booking_sessions SET step = ?, data = ?, patient_id = ?, updated_at = NOW() WHERE id = ?");
        $up->execute([$step, $json, $patientId, $sid]);
    } else {
        $in = $pdo->prepare("INSERT INTO booking_sessions (chat_id, patient_id, step, data) VALUES (?, ?, ?, ?)");
        $in->execute([$chatId, $patientId, $step, $json]);
    }
}

function clearSession($pdo, $chatId) {
    $stmt = $pdo->prepare("DELETE FROM booking_sessions WHERE chat_id = ?");
    $stmt->execute([$chatId]);
}

function bookingFormatPrice($pdo, $price, $serviceCurrency = null) {
    // العملة الافتراضية من جدول الإعدادات، وتُفضَّل عملة الخدمة إن وُجدت
    $default = null;
    $symbolSetting = null;
    try {
        $st = $pdo->query("SELECT setting_key, setting_value FROM currency_settings WHERE setting_key IN ('default_currency', 'currency_symbol')");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if ($r['setting_key'] === 'default_currency' && trim((string)$r['setting_value']) !== '') $default = trim((string)$r['setting_value']);
            if ($r['setting_key'] === 'currency_symbol' && trim((string)$r['setting_value']) !== '') $symbolSetting = trim((string)$r['setting_value']);
        }
        if (empty($default)) {
            $s = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'currency' AND setting_group = 'financial' LIMIT 1");
            $s->execute();
            $v = $s->fetchColumn();
            if ($v) $default = $v;
        }
    } catch (Exception $e) {}
    $code = (!empty($serviceCurrency)) ? $serviceCurrency : ($default ?: 'USD');
    $symbolsMap = [
        'USD' => '$', 'EUR' => '€', 'GBP' => '£', 'SAR' => '﷼', 'EGP' => 'E£',
        'LYD' => 'ل.د', 'TND' => 'د.ت', 'DZD' => 'د.ج', 'MAD' => 'د.م.', 'AED' => 'د.إ',
        'QAR' => 'ر.ق', 'KWD' => 'د.ك', 'BHD' => 'د.ب', 'OMR' => 'ر.ع.', 'JOD' => 'د.ا',
        'SYP' => 'ل.س', 'TRY' => '₺'
    ];
    $symbol = ($code === ($default ?: 'USD') && $symbolSetting) ? $symbolSetting : ($symbolsMap[$code] ?? $code);
    $decimals = 2;
    try {
        $d = $pdo->query("SELECT setting_value FROM currency_settings WHERE setting_key = 'decimal_places' LIMIT 1")->fetchColumn();
        if ($d !== false && $d !== null) $decimals = (int)$d;
    } catch (Exception $e) {}
    return number_format((float)$price, $decimals) . ' ' . $symbol;
}

function makeInlineKeyboard($buttons, $cols = 1) {
    $rows = [];
    $row = [];
    foreach ($buttons as $i => $b) {
        $row[] = $b;
        if (count($row) >= $cols) {
            $rows[] = $row;
            $row = [];
        }
    }
    if (!empty($row)) $rows[] = $row;
    return json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE);
}

function makeReplyKeyboard($buttons, $oneTime = true) {
    return json_encode([
        'keyboard' => array_map(fn($b) => [$b], $buttons),
        'resize_keyboard' => true,
        'one_time_keyboard' => $oneTime
    ], JSON_UNESCAPED_UNICODE);
}

function removeKeyboard() {
    return json_encode(['remove_keyboard' => true]);
}

// ========== خطوات الحجز ==========

function bookingStepStart($pdo, $chatId, $firstName) {
    // عرض الأقسام (العيادات)
    $depts = $pdo->query("SELECT id, department_name FROM departments WHERE is_active = 1 ORDER BY department_name")->fetchAll(PDO::FETCH_ASSOC);

    $buttons = [];
    foreach ($depts as $d) {
        $buttons[] = ['text' => $d['department_name'], 'callback_data' => 'dept_' . $d['id']];
    }
    $buttons[] = ['text' => '❌ إلغاء', 'callback_data' => 'cancel'];

    botSend('sendMessage', [
        'chat_id' => $chatId,
        'text' => "👋 {$firstName}!\n\nاختر العيادة التي ترغب بحجز موعد فيها:",
        'reply_markup' => makeInlineKeyboard($buttons, 1),
        'parse_mode' => 'Markdown'
    ]);
}

function bookingStepDepartment($pdo, $chatId, $deptId) {
    session_write_close(); // allow parallel requests

    $session = getSession($pdo, $chatId);
    if (!$session) return;

    $data = json_decode($session['data'], true) ?: [];
    $data['department_id'] = $deptId;
    saveSession($pdo, $chatId, $session['patient_id'], 'SELECT_DOCTOR', $data);

    // عرض أطباء القسم
    $stmt = $pdo->prepare("
        SELECT id, first_name, last_name FROM employees
        WHERE department_id = ? AND employee_type = 'DOCTOR' AND employment_status = 'ACTIVE'
        ORDER BY first_name
    ");
    $stmt->execute([$deptId]);
    $doctors = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($doctors)) {
        botSend('sendMessage', [
            'chat_id' => $chatId,
            'text' => "⚠️ لا يوجد أطباء نشطون في هذا القسم حاليًا.\nالرجاء اختيار عيادة أخرى أو المحاولة لاحقًا.",
            'reply_markup' => makeInlineKeyboard([
                ['text' => '🔙 رجوع للأقسام', 'callback_data' => 'back_to_depts'],
                ['text' => '❌ إلغاء الحجز', 'callback_data' => 'cancel'],
            ], 1),
            'parse_mode' => 'Markdown'
        ]);
        return;
    }

    $buttons = [];
    foreach ($doctors as $doc) {
        $buttons[] = ['text' => "د.{$doc['first_name']} {$doc['last_name']}", 'callback_data' => 'doc_' . $doc['id']];
    }
    $buttons[] = ['text' => '🩺 أي طبيب', 'callback_data' => 'doc_any'];
    $buttons[] = ['text' => '🔙 رجوع', 'callback_data' => 'back_to_depts'];
    $buttons[] = ['text' => '❌ إلغاء', 'callback_data' => 'cancel'];

    // جلب اسم القسم
    $deptStmt = $pdo->prepare("SELECT department_name FROM departments WHERE id = ?");
    $deptStmt->execute([$deptId]);
    $deptName = $deptStmt->fetchColumn();

    botSend('sendMessage', [
        'chat_id' => $chatId,
        'text' => "🏥 قسم: {$deptName}\n\nاختر الطبيب المطلوب، أو اختر \"أي طبيب\" للحجز مع أول طبيب متاح:",
        'reply_markup' => makeInlineKeyboard($buttons, 1),
        'parse_mode' => 'Markdown'
    ]);
}

function bookingStepDoctor($pdo, $chatId, $doctorId) {
    $session = getSession($pdo, $chatId);
    if (!$session) return;

    $data = json_decode($session['data'], true) ?: [];
    if ($doctorId !== 'any') {
        $data['doctor_id'] = $doctorId;
    } else {
        $data['doctor_id'] = 'any';
    }
    saveSession($pdo, $chatId, $session['patient_id'], 'SELECT_SERVICE', $data);

    // عرض الخدمات المتاحة (مرتبطة بالقسم المحدد)
    $deptId = $data['department_id'];
    $stmt = $pdo->prepare("
        SELECT id, service_name_ar, service_name, price, currency FROM services
        WHERE department_id = ? AND is_active = 1
        ORDER BY service_name_ar
    ");
    $stmt->execute([$deptId]);
    $services = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $buttons = [];
    foreach ($services as $s) {
        $label = $s['service_name_ar'];
        if (!empty($s['price'])) $label .= " (" . bookingFormatPrice($pdo, $s['price'], $s['currency'] ?? null) . ")";
        $buttons[] = ['text' => $label, 'callback_data' => 'svc_' . $s['id']];
    }

    // لا توجد خدمات فعّالة لهذا القسم — رسالة توضيحية بدل شاشة خالية من الإجراءات
    if (empty($services)) {
        botSend('sendMessage', [
            'chat_id' => $chatId,
            'text' => "⚠️ لا توجد خدمات متاحة حاليًا لهذا القسم.\nيمكنك اختيار طبيب آخر أو الرجوع لتجربة قسم مختلف:",
            'reply_markup' => makeInlineKeyboard([
                ['text' => '🔙 رجوع للأطباء', 'callback_data' => 'back_to_doctors'],
                ['text' => '🏥 رجوع للأقسام', 'callback_data' => 'back_to_depts'],
                ['text' => '❌ إلغاء', 'callback_data' => 'cancel'],
            ], 1),
            'parse_mode' => 'Markdown'
        ]);
        return;
    }

    $buttons[] = ['text' => '🔙 رجوع', 'callback_data' => 'back_to_doctors'];
    $buttons[] = ['text' => '❌ إلغاء', 'callback_data' => 'cancel'];

    botSend('sendMessage', [
        'chat_id' => $chatId,
        'text' => "🦷 اختر الخدمة أو الإجراء المطلوب:",
        'reply_markup' => makeInlineKeyboard($buttons, 1),
        'parse_mode' => 'Markdown'
    ]);
}

function bookingStepService($pdo, $chatId, $serviceId) {
    $session = getSession($pdo, $chatId);
    if (!$session) return;

    $data = json_decode($session['data'], true) ?: [];
    $data['service_id'] = $serviceId;
    saveSession($pdo, $chatId, $session['patient_id'], 'SELECT_DATE', $data);

    // جلب اسم الخدمة
    $svcStmt = $pdo->prepare("SELECT service_name_ar, price, currency FROM services WHERE id = ?");
    $svcStmt->execute([$serviceId]);
    $service = $svcStmt->fetch(PDO::FETCH_ASSOC);

    $msg = "🦷 الخدمة: {$service['service_name_ar']}";
    if (!empty($service['price'])) $msg .= " (" . bookingFormatPrice($pdo, $service['price'], $service['currency'] ?? null) . ")";
    $msg .= "\n\n📅 الآن، الرجاء إرسال التاريخ المطلوب (مثال: 2026-05-25)";

    botSend('sendMessage', [
        'chat_id' => $chatId,
        'text' => $msg,
        'reply_markup' => makeInlineKeyboard([['text' => '❌ إلغاء الحجز', 'callback_data' => 'cancel']], 1),
        'parse_mode' => 'Markdown'
    ]);
}

function bookingStepDate($pdo, $chatId, $dateText) {
    $session = getSession($pdo, $chatId);
    if (!$session) return;

    $data = json_decode($session['data'], true) ?: [];

    // التحقق من صحة التاريخ - دعم صيغ متعددة
    $formats = ['Y-m-d', 'd-m-Y', 'Y/m/d', 'd/m/Y', 'Y.m.d', 'd.m.Y'];
    $date = null;
    foreach ($formats as $fmt) {
        $d = DateTime::createFromFormat($fmt, $dateText);
        if ($d && $d->format($fmt) === $dateText) {
            $date = $d;
            break;
        }
    }

    if (!$date) {
        botSend('sendMessage', [
            'chat_id' => $chatId,
            'text' => "⚠️ صيغة التاريخ غير صحيحة.\nالرجاء إرسال التاريخ بصيغة YYYY-MM-DD (مثال: 2026-05-25)\nأو DD-MM-YYYY (مثال: 25-05-2026)",
            'reply_markup' => makeInlineKeyboard([['text' => '❌ إلغاء الحجز', 'callback_data' => 'cancel']], 1),
        ]);
        return;
    }

    $dateStr = $date->format('Y-m-d');

    // التأكد أن التاريخ ليس في الماضي
    $today = new DateTime('today');
    if ($date < $today) {
        botSend('sendMessage', [
            'chat_id' => $chatId,
            'text' => "⚠️ لا يمكن حجز موعد في التاريخ الماضي.\nالرجاء اختيار تاريخ اليوم أو تاريخ لاحق،\nأو اضغط «إلغاء الحجز» للخروج.",
            'reply_markup' => makeInlineKeyboard([['text' => '❌ إلغاء الحجز', 'callback_data' => 'cancel']], 1),
        ]);
        return;
    }

    $data['appointment_date'] = $dateStr;
    saveSession($pdo, $chatId, $session['patient_id'], 'SELECT_TIME', $data);

    // البحث عن الأوقات المتاحة
    $departmentId = $data['department_id'];
    $serviceId = $data['service_id'];
    $doctorId = $data['doctor_id'];

    // الحصول على مدة الخدمة (procedure_duration + recovery_interval)
    $svcStmt = $pdo->prepare("SELECT procedure_duration, recovery_interval FROM services WHERE id = ?");
    $svcStmt->execute([$serviceId]);
    $svc = $svcStmt->fetch(PDO::FETCH_ASSOC);
    $procDuration = (int)($svc['procedure_duration'] ?? 30);
    $recovery = (int)($svc['recovery_interval'] ?? 5);
    $duration = $procDuration + $recovery;

    // جلب الأطباء (إذا كان any، نجلب كل أطباء القسم النشطين)
    if ($doctorId === 'any') {
        $docStmt = $pdo->prepare("
            SELECT id, first_name, last_name FROM employees
            WHERE department_id = ? AND employee_type = 'DOCTOR' AND employment_status = 'ACTIVE'
            ORDER BY first_name
        ");
        $docStmt->execute([$departmentId]);
        $doctors = $docStmt->fetchAll(PDO::FETCH_ASSOC);

        if (empty($doctors)) {
            botSend('sendMessage', [
                'chat_id' => $chatId,
                'text' => "⚠️ لا يوجد أطباء نشطون في هذا القسم.\nالرجاء اختيار عيادة أخرى أو المحاولة لاحقًا.",
                'reply_markup' => makeInlineKeyboard([
                    ['text' => '🔙 رجوع للأقسام', 'callback_data' => 'back_to_depts'],
                    ['text' => '❌ إلغاء الحجز', 'callback_data' => 'cancel'],
                ], 1),
                'parse_mode' => 'Markdown'
            ]);
            return;
        }

        // نأخذ أول طبيب متاح
        $availableDoc = null;
        foreach ($doctors as $doc) {
            $slots = getAvailableSlots($pdo, $doc['id'], $dateStr, $duration);
            if (!empty($slots)) {
                $availableDoc = $doc;
                $availableSlots = $slots;
                break;
            }
        }

        if (!$availableDoc) {
            botSend('sendMessage', [
                'chat_id' => $chatId,
                'text' => "⚠️ عذراً، لا توجد أوقات متاحة في هذا اليوم لأي طبيب في هذا القسم.\nالرجاء اختيار تاريخ آخر.",
                'reply_markup' => json_encode(['remove_keyboard' => true]),
            ]);
            return;
        }

        $data['doctor_id'] = $availableDoc['id'];
        $doctorName = "د.{$availableDoc['first_name']} {$availableDoc['last_name']}";
    } else {
        $docStmt = $pdo->prepare("SELECT first_name, last_name FROM employees WHERE id = ?");
        $docStmt->execute([$doctorId]);
        $doc = $docStmt->fetch(PDO::FETCH_ASSOC);
        $doctorName = "د.{$doc['first_name']} {$doc['last_name']}";

        $availableSlots = getAvailableSlots($pdo, $doctorId, $dateStr, $duration);
        if (empty($availableSlots)) {
            botSend('sendMessage', [
                'chat_id' => $chatId,
                'text' => "⚠️ عذراً، {$doctorName} غير متوفر في هذا اليوم.\nالرجاء اختيار تاريخ آخر.",
                'reply_markup' => json_encode(['remove_keyboard' => true]),
            ]);
            return;
        }
    }

    $data['_doctor_name'] = $doctorName;
    saveSession($pdo, $chatId, $session['patient_id'], 'SELECT_TIME', $data);

    $dateFormatted = formatDateAr($dateStr);
    $msg = "👨‍⚕️ الطبيب: {$doctorName}\n📅 التاريخ: {$dateFormatted}\n⏱ المدة: {$duration} دقيقة\n\nاختر الوقت المناسب:";

    // عرض الأوقات المتاحة كأزرار
    $buttons = [];
    foreach ($availableSlots as $slot) {
        $buttons[] = ['text' => $slot['display'], 'callback_data' => 'time_' . $slot['value']];
    }
    $buttons[] = ['text' => '🔙 تاريخ آخر', 'callback_data' => 'back_to_date'];
    $buttons[] = ['text' => '❌ إلغاء', 'callback_data' => 'cancel'];

    // إذا كان هناك أكثر من 8 أوقات، نعرضهم بصفحتين (بسطرين)
    botSend('sendMessage', [
        'chat_id' => $chatId,
        'text' => $msg,
        'reply_markup' => makeInlineKeyboard($buttons, 2),
        'parse_mode' => 'Markdown'
    ]);
}

function getAvailableSlots($pdo, $doctorId, $dateStr, $duration) {
    // الحصول على يوم الأسبوع
    $dayOfWeek = strtoupper(date('l', strtotime($dateStr)));
    $isToday = ($dateStr === date('Y-m-d'));
    $now = time();

    // التحقق من عدم وجود إجازة موافق عليها للطبيب في هذا التاريخ
    $leaveStmt = $pdo->prepare("
        SELECT id FROM employee_leave_requests
        WHERE employee_id = ? AND status = 'approved'
          AND start_date <= ? AND end_date >= ?
        LIMIT 1
    ");
    $leaveStmt->execute([$doctorId, $dateStr, $dateStr]);
    if ($leaveStmt->fetch()) {
        return [];
    }

    // جلب ساعات عمل الطبيب لذلك اليوم
    $whStmt = $pdo->prepare("
        SELECT start_time, end_time, appointment_interval, max_appointments_per_day, is_active
        FROM doctor_working_hours
        WHERE doctor_id = ? AND day_of_week = ? AND is_active = 1
        LIMIT 1
    ");
    $whStmt->execute([$doctorId, $dayOfWeek]);
    $wh = $whStmt->fetch(PDO::FETCH_ASSOC);

    if (!$wh) {
        // إذا ما في ساعات عمل مسجلة، نستخدم الافتراضي 9:00 - 21:00
        $startHour = 9;
        $endHour = 21;
        $interval = 15;
        $maxPerDay = 0;
    } else {
        $startHour = (int)date('G', strtotime($wh['start_time']));
        $endHour = (int)date('G', strtotime($wh['end_time']));
        $interval = (int)($wh['appointment_interval'] ?? 15);
        $maxPerDay = (int)($wh['max_appointments_per_day'] ?? 0);
    }

    // حماية: الفاصل الزمني يجب ألا يكون صفراً أو سالباً (منع حلقة لا نهائية)
    if ($interval <= 0) $interval = 15;
    if ($endHour <= $startHour) return [];

    $intervalSec = $interval * 60;
    $durationSec = $duration * 60;

    // جلب المواعيد الموجودة (غير الملغية وغير المحذوفة)
    $stmt = $pdo->prepare("
        SELECT appointment_time, COALESCE(duration, 0) as duration FROM appointments
        WHERE doctor_id = ? AND appointment_date = ?
          AND status NOT IN ('CANCELLED') AND deleted_at IS NULL
        ORDER BY appointment_time
    ");
    $stmt->execute([$doctorId, $dateStr]);
    $existing = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // إذا كان الحد الأقصى للمواعيد اليومية محدداً وتم الوصول إليه
    if ($maxPerDay > 0 && count($existing) >= $maxPerDay) {
        return [];
    }

    $bookedSlots = [];
    foreach ($existing as $appt) {
        $start = strtotime($dateStr . ' ' . $appt['appointment_time']);
        $apptDuration = max((int)$appt['duration'], 15);
        $end = $start + ($apptDuration * 60);
        $bookedSlots[] = ['start' => $start, 'end' => $end];
    }

    // توليد الفترات المتاحة
    $startTime = strtotime("{$dateStr} {$startHour}:00:00");
    $endTime = strtotime("{$dateStr} {$endHour}:00:00");
    $available = [];

    $currentTime = $startTime;
    while ($currentTime + $durationSec <= $endTime) {
        $slotStart = $currentTime;
        $slotEnd = $currentTime + $durationSec;

        // إذا كان اليوم هو اليوم، نتخطى الفترات الماضية
        if ($isToday && $slotStart < $now) {
            $currentTime += $intervalSec;
            continue;
        }

        // تحقق من عدم التعارض مع المواعيد الموجودة
        $conflict = false;
        foreach ($bookedSlots as $booked) {
            if (($slotStart >= $booked['start'] && $slotStart < $booked['end']) ||
                ($slotEnd > $booked['start'] && $slotEnd <= $booked['end']) ||
                ($slotStart <= $booked['start'] && $slotEnd >= $booked['end'])) {
                $conflict = true;
                break;
            }
        }

        if (!$conflict) {
            $timeStart = date('H:i', $slotStart);
            $timeEnd = date('H:i', $slotEnd);
            $available[] = [
                'value' => $timeStart,
                'display' => $timeStart . ' - ' . $timeEnd
            ];
        }

        $currentTime += $intervalSec;
    }

    return $available;
}

function bookingStepTime($pdo, $chatId, $timeStr) {
    $session = getSession($pdo, $chatId);
    if (!$session) return;

    $data = json_decode($session['data'], true) ?: [];
    $data['appointment_time'] = $timeStr;
    $data['patient_id'] = $session['patient_id'];
    saveSession($pdo, $chatId, $session['patient_id'], 'CONFIRM', $data);

    // إنشاء الموعد
    $result = createAppointment($pdo, $chatId, $data);

    if ($result['success']) {
        clearSession($pdo, $chatId);

        // إرسال تأكيد للمريض
        $dateFormatted = formatDateAr($data['appointment_date']);
        $timeStart = date('H:i', strtotime($timeStr));
        $hEnd = strtotime($timeStr) + ($result['duration'] * 60);
        $timeEnd = date('H:i', $hEnd);
        $timeFmt = $timeStart . ' - ' . $timeEnd;

        // جلب اسم الخدمة
        $svcStmt = $pdo->prepare("SELECT service_name_ar, service_name FROM services WHERE id = ?");
        $svcStmt->execute([$data['service_id']]);
        $svc = $svcStmt->fetch(PDO::FETCH_ASSOC);
        $serviceDisplay = $svc['service_name_ar'];
        if (!empty($svc['service_name']) && $svc['service_name'] !== $svc['service_name_ar']) {
            $serviceDisplay .= " / {$svc['service_name']}";
        }

        $msg = "السلام عليكم و رحمة الله و بركاته\n\n";
        $msg .= getTimeGreeting() . "\n\n";
        $msg .= "✅ *تم حجز موعدك بنجاح!* 🎉\n\n";
        $msg .= "━━━━━━━━━━━━━━━━\n";
        $msg .= "📅 التاريخ: {$dateFormatted}\n";
        $msg .= "🕐 الوقت: {$timeFmt}\n";
        $msg .= "👨‍⚕️ الطبيب: {$data['_doctor_name']}\n";
        $msg .= "🦷 الخدمة: {$serviceDisplay}\n";
        $msg .= "━━━━━━━━━━━━━━━━\n\n";
        $msg .= "📞 سيتم التواصل معك من قبل موظف الاستقبال في أقرب وقت لتأكيد الحجز.\n\n";
        $msg .= "شكراً لثقتكم 💙\n*" . getClinicDisplayName() . "* 🏥";

        botSend('sendMessage', [
            'chat_id' => $chatId,
            'text' => $msg,
            'reply_markup' => removeKeyboard(),
            'parse_mode' => 'Markdown'
        ]);
    } else {
        botSend('sendMessage', [
            'chat_id' => $chatId,
            'text' => "❌ عذراً، حدث خطأ أثناء الحجز: {$result['message']}\n\nالرجاء المحاولة مرة أخرى لاحقاً.",
            'reply_markup' => removeKeyboard(),
        ]);
    }
}

function createAppointment($pdo, $chatId, $data) {
    try {
        // التحقق من وجود المريض
        $patCheck = $pdo->prepare("SELECT id FROM patients WHERE id = ? AND status = 'ACTIVE'");
        $patCheck->execute([$data['patient_id']]);
        if (!$patCheck->fetch()) {
            return ['success' => false, 'message' => 'المريض غير موجود أو غير نشط'];
        }

        // جلب رقم الموعد (APP-YYYY-NNNN)
        $year = date('Y');
        $numStmt = $pdo->prepare("SELECT appointment_number FROM appointments WHERE appointment_number LIKE ? ORDER BY id DESC LIMIT 1");
        $numStmt->execute(["APP-{$year}-%"]);
        $lastNum = $numStmt->fetch(PDO::FETCH_ASSOC);
        if ($lastNum) {
            $parts = explode('-', $lastNum['appointment_number']);
            $nextNum = (int)end($parts) + 1;
        } else {
            $nextNum = 1;
        }
        $appointmentNumber = 'APP-' . $year . '-' . str_pad($nextNum, 4, '0', STR_PAD_LEFT);

        // الحصول على مدة الخدمة (procedure_duration + recovery_interval)
        $svcStmt = $pdo->prepare("SELECT procedure_duration, recovery_interval FROM services WHERE id = ?");
        $svcStmt->execute([$data['service_id']]);
        $svc = $svcStmt->fetch(PDO::FETCH_ASSOC);
        $procDuration = (int)($svc['procedure_duration'] ?? 30);
        $recovery = (int)($svc['recovery_interval'] ?? 5);
        $duration = $procDuration + $recovery;

        // التحقق من عدم تضارب الوقت مع موعد موجود مسبقاً
        $conflictStmt = $pdo->prepare("
            SELECT id FROM appointments
            WHERE doctor_id = ? AND appointment_date = ? AND status NOT IN ('CANCELLED') AND deleted_at IS NULL
              AND TIME_TO_SEC(?) < TIME_TO_SEC(appointment_time) + (duration * 60)
              AND TIME_TO_SEC(?) + (? * 60) > TIME_TO_SEC(appointment_time)
            LIMIT 1
        ");
        $conflictStmt->execute([
            $data['doctor_id'],
            $data['appointment_date'],
            $data['appointment_time'],
            $data['appointment_time'],
            $duration
        ]);
        if ($conflictStmt->fetch()) {
            return ['success' => false, 'message' => 'الوقت المحدد متضارب مع موعد موجود مسبقاً لهذا الطبيب'];
        }

        $appointmentDatetime = $data['appointment_date'] . ' ' . $data['appointment_time'];

        // إدخال الموعد
        $stmt = $pdo->prepare("
            INSERT INTO appointments
            (appointment_number, patient_id, doctor_id, department_id, service_id,
             appointment_date, appointment_time, appointment_datetime, duration,
             status, appointment_type, booking_source, notes, created_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'SCHEDULED', 'NEW', 'TELEGRAM', 'حجز عبر بوت تليجرام', NULL, NOW())
        ");
        $stmt->execute([
            $appointmentNumber,
            $data['patient_id'],
            $data['doctor_id'],
            $data['department_id'],
            $data['service_id'],
            $data['appointment_date'],
            $data['appointment_time'],
            $appointmentDatetime,
            $duration,
        ]);

        $appointmentId = $pdo->lastInsertId();

        // إرسال إشعار للطبيب عبر تليجرام
        notifyDoctor($pdo, $data, $appointmentNumber);

        return ['success' => true, 'message' => 'تم الحجز بنجاح', 'appointment_id' => $appointmentId, 'duration' => $duration];
    } catch (Exception $e) {
        error_log("Booking error: " . $e->getMessage());
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

if (!function_exists('notifyDoctor')) {
function notifyDoctor($pdo, $data, $appointmentNumber) {
    // جلب chat_id الطبيب
    $stmt = $pdo->prepare("SELECT first_name, last_name, telegram_chat_id FROM employees WHERE id = ?");
    $stmt->execute([$data['doctor_id']]);
    $doctor = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$doctor || empty($doctor['telegram_chat_id'])) return;

    // جلب اسم المريض
    $patStmt = $pdo->prepare("SELECT first_name, last_name FROM patients WHERE id = ?");
    $patStmt->execute([$data['patient_id']]);
    $patient = $patStmt->fetch(PDO::FETCH_ASSOC);
    $patientName = $patient ? $patient['first_name'] . ' ' . $patient['last_name'] : '---';

    // جلب اسم الخدمة
    $svcStmt = $pdo->prepare("SELECT service_name_ar, service_name FROM services WHERE id = ?");
    $svcStmt->execute([$data['service_id']]);
    $svc = $svcStmt->fetch(PDO::FETCH_ASSOC);
    $serviceDisplay = $svc['service_name_ar'];
    if (!empty($svc['service_name']) && $svc['service_name'] !== $svc['service_name_ar']) {
        $serviceDisplay .= " / {$svc['service_name']}";
    }

    // الحصول على مدة الخدمة
    $svcD = $pdo->prepare("SELECT procedure_duration, recovery_interval FROM services WHERE id = ?");
    $svcD->execute([$data['service_id']]);
    $svcD2 = $svcD->fetch(PDO::FETCH_ASSOC);
    $dur = (int)($svcD2['procedure_duration'] ?? 30) + (int)($svcD2['recovery_interval'] ?? 5);

    $timeStart = date('H:i', strtotime($data['appointment_time']));
    $hEnd = strtotime($data['appointment_time']) + ($dur * 60);
    $timeEnd = date('H:i', $hEnd);
    $timeFmt = $timeStart . ' - ' . $timeEnd;
    $dateFmt = formatDateAr($data['appointment_date']);

    $msg = "🆕 *حجز موعد جديد عبر بوت العيادة* 🤖\n\n";
    $msg .= "━━━━━━━━━━━━━━━━\n";
    $msg .= "👤 المريض: {$patientName}\n";
    $msg .= "📅 التاريخ: {$dateFmt}\n";
    $msg .= "🕐 الوقت: {$timeFmt}\n";
    $msg .= "🦷 الخدمة: {$serviceDisplay}\n";
    $msg .= "🔢 رقم الموعد: {$appointmentNumber}\n";
    $msg .= "━━━━━━━━━━━━━━━━\n\n";
    $msg .= "تم الحجز تلقائياً عبر بوت العيادة.\n*" . getClinicDisplayName() . "* 🏥";

    botSend('sendMessage', [
        'chat_id' => $doctor['telegram_chat_id'],
        'text' => $msg,
        'parse_mode' => 'Markdown'
    ]);

    // إرسال رسالة في المحادثة الداخلية للطبيب
    $userStmt = $pdo->prepare("SELECT id FROM users WHERE employee_id = ? AND is_active = 1 AND deleted_at IS NULL");
    $userStmt->execute([$data['doctor_id']]);
    $doctorUserIds = $userStmt->fetchAll(PDO::FETCH_COLUMN);
    foreach ($doctorUserIds as $doctorUserId) {
        $senderUserId = 1;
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
        $innerMsg = "حجز موعد جديد\nالمريض: {$patientName}\nالتاريخ: {$dateFmt}\nالوقت: {$timeFmt}\nالخدمة: {$serviceDisplay}";
        $stmt3 = $pdo->prepare("INSERT INTO messages (conversation_id, sender_id, type, content, status, created_at) VALUES (?, ?, 'text', ?, 'sent', NOW())");
        $stmt3->execute([$convId, $senderUserId, $innerMsg]);
        $pdo->prepare("UPDATE conversations SET updated_at = NOW() WHERE id = ?")->execute([$convId]);
    }
}
}

// ========== معالج طلبات الحجز ==========

function handleBookingCallback($pdo, $chatId, $callbackData) {
    $session = getSession($pdo, $chatId);
    if (!$session) return false;

    if ($callbackData === 'cancel') {
        clearSession($pdo, $chatId);
        botSend('sendMessage', [
            'chat_id' => $chatId,
            'text' => '❌ تم إلغاء عملية الحجز.',
            'reply_markup' => removeKeyboard(),
        ]);
        return true;
    }

    if ($callbackData === 'back_to_depts') {
        clearSession($pdo, $chatId);
        bookingStepStart($pdo, $chatId, '');
        return true;
    }

    if ($callbackData === 'back_to_doctors') {
        $data = json_decode($session['data'], true) ?: [];
        $data['service_id'] = null;
        saveSession($pdo, $chatId, $session['patient_id'], 'SELECT_DOCTOR', $data);
        bookingStepDepartment($pdo, $chatId, $data['department_id']);
        return true;
    }

    if ($callbackData === 'back_to_date') {
        $data = json_decode($session['data'], true) ?: [];
        $data['appointment_date'] = null;
        saveSession($pdo, $chatId, $session['patient_id'], 'SELECT_DATE', $data);
        bookingStepService($pdo, $chatId, $data['service_id']);
        return true;
    }

    // معالجة اختيارات الأزرار
    if (str_starts_with($callbackData, 'dept_')) {
        $deptId = substr($callbackData, 5);
        bookingStepDepartment($pdo, $chatId, $deptId);
        return true;
    }

    if (str_starts_with($callbackData, 'doc_')) {
        $docId = substr($callbackData, 4);
        if ($docId === 'any') {
            bookingStepDoctor($pdo, $chatId, 'any');
        } else {
            bookingStepDoctor($pdo, $chatId, $docId);
        }
        return true;
    }

    if (str_starts_with($callbackData, 'svc_')) {
        $svcId = substr($callbackData, 4);
        bookingStepService($pdo, $chatId, $svcId);
        return true;
    }

    if (str_starts_with($callbackData, 'time_')) {
        $time = substr($callbackData, 5);
        bookingStepTime($pdo, $chatId, $time);
        return true;
    }

    return false;
}

function handleBookingMessage($pdo, $chatId, $text, $firstName) {
    $session = getSession($pdo, $chatId);

    if (!$session) {
        // بداية حجز جديدة
        $patStmt = $pdo->prepare("SELECT id FROM patients WHERE telegram_chat_id = ? LIMIT 1");
        $patStmt->execute([$chatId]);
        $patient = $patStmt->fetch(PDO::FETCH_ASSOC);

        if (!$patient) {
            botSend('sendMessage', [
                'chat_id' => $chatId,
                'text' => "⚠️ يجب ربط حسابك أولاً.\nأرسل /start للاشتراك في الخدمة.",
                'reply_markup' => removeKeyboard(),
            ]);
            return;
        }

        saveSession($pdo, $chatId, $patient['id'], 'SELECT_DEPARTMENT', []);
        bookingStepStart($pdo, $chatId, $firstName);
        return;
    }

    $step = $session['step'];
    $data = json_decode($session['data'], true) ?: [];

    if ($step === 'SELECT_DATE') {
        bookingStepDate($pdo, $chatId, $text);
        return;
    }

    // إذا وصلنا هنا، الرسالة النصية غير متوقعة في هذه المرحلة
    botSend('sendMessage', [
        'chat_id' => $chatId,
        'text' => "⚠️ لم أفهم المدخل. الرجاء استخدام الأزرار أعلاه.",
    ]);
}
