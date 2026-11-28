<?php
if (!function_exists('getTimeGreeting')) {
    function getTimeGreeting() {
        $h = (int)date('G');
        if ($h >= 21) return 'ليلة سعيدة';
        if ($h < 12) return 'صباح الخير';
        return 'مساء الخير';
    }
}

function sendAppointmentBookingNotification($pdo, $appointmentData) {
    $patientId = $appointmentData['patient_id'];
    $serviceId = $appointmentData['service_id'];
    $doctorId = $appointmentData['doctor_id'];

    // جلب معلومات المريض
    $patStmt = $pdo->prepare("SELECT first_name, last_name, telegram_chat_id FROM patients WHERE id = ?");
    $patStmt->execute([$patientId]);
    $patient = $patStmt->fetch(PDO::FETCH_ASSOC);
    if (!$patient || empty($patient['telegram_chat_id'])) return;

    // جلب معلومات الخدمة
    $svcStmt = $pdo->prepare("SELECT service_name, service_name_ar, price, currency FROM services WHERE id = ?");
    $svcStmt->execute([$serviceId]);
    $service = $svcStmt->fetch(PDO::FETCH_ASSOC);

    // جلب اسم الطبيب
    $docStmt = $pdo->prepare("SELECT first_name, last_name FROM employees WHERE id = ?");
    $docStmt->execute([$doctorId]);
    $doctor = $docStmt->fetch(PDO::FETCH_ASSOC);

    $doctorName = $doctor ? $doctor['first_name'] . ' ' . $doctor['last_name'] : 'غير محدد';
    $serviceAr = $service['service_name_ar'] ?? '';
    $serviceEn = $service['service_name'] ?? '';
    $serviceDisplay = $serviceAr;
    if (!empty($serviceEn) && $serviceEn !== $serviceAr) {
        $serviceDisplay .= ' / ' . $serviceEn;
    }
    $price = $service['price'] ?? 0;
    $currency = $service['currency'] ?? '';
    // العملة الافتراضية من إعدادات النظام إذا لم توجد عملة للخدمة
    if (empty($currency)) {
        try {
            $st = $pdo->query("SELECT setting_value FROM currency_settings WHERE setting_key = 'default_currency' LIMIT 1");
            $v = $st->fetchColumn();
            $currency = $v ?: 'USD';
        } catch (Exception $e) { $currency = 'USD'; }
    }
    $date = $appointmentData['appointment_date'];
    $time = $appointmentData['appointment_time'];
    $timeFormatted = date('g:i A', strtotime($time));

    // تحويل التاريخ إلى العربية
    $days = ['الأحد', 'الإثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];
    $dayName = $days[date('w', strtotime($date))];
    $dateFormatted = date('Y/m/d', strtotime($date));

    $message = "🦷 *تأكيد حجز موعد* 🦷\n";
    $message .= "\nالسلام عليكم و رحمة الله و بركاته\n";
    $message .= "\n" . getTimeGreeting() . " *{$patient['first_name']} {$patient['last_name']}*\n";
    $message .= "\nتم حجز موعدك بنجاح 🏥\n";
    $message .= "\n─── ◇ ───\n";
    $message .= "📅 اليوم: {$dayName}\n";
    $message .= "📆 التاريخ: {$dateFormatted}\n";
    $message .= "⏰ الوقت: {$timeFormatted}\n";
    $message .= "👨‍⚕️ الطبيب: {$doctorName}\n";
    $message .= "🏥 الإجراء: {$serviceDisplay}\n";
    $message .= "💰 القيمة: " . number_format((float)$price, 2) . " {$currency}\n";
    $message .= "─── ◇ ───\n";
    $message .= "\nيرجى الالتزام بالموعد 💪\n";
    $message .= "مع تحيات *" . getClinicDisplayName() . "* 🌟";

    $configPath = __DIR__ . DIRECTORY_SEPARATOR . 'config.php';
    $config = file_exists($configPath) ? include $configPath : [];
    $botToken = (string)($config['messaging']['telegram']['token'] ?? '');
    if ($botToken === '') {
        error_log('[appointment_notification] bot_telegram_token فارغ في system_settings — لم يُرسل الإشعار');
        return false;
    }

    require_once __DIR__ . '/telegram_api.php';
    $api = new TelegramAPI($botToken);
    $result = $api->sendMessage($patient['telegram_chat_id'], $message);

    if ($result['success']) {
        error_log("✅ تم إرسال تأكيد الحجز للمريض {$patient['first_name']} {$patient['last_name']}");
    } else {
        error_log("❌ فشل إرسال تأكيد الحجز للمريض {$patient['first_name']} {$patient['last_name']}: " . ($result['error'] ?? 'خطأ غير معروف'));
    }
    return $result['success'];
}
