<?php
class MessageTemplates {
    private $aiConfig;
    private $pdo;
    private $ai;

    public function __construct($aiConfig, $pdo = null) {
        $this->aiConfig = $aiConfig;
        $this->pdo = $pdo;
        if ($aiConfig['enabled'] && !empty($aiConfig['api_key'])) {
            require_once __DIR__ . '/ai_api.php';
            $this->ai = new AIApi($aiConfig['provider'] ?? 'openai', $aiConfig['api_key'], $aiConfig['model'] ?? null);
        }
    }

    public function patientReminder($patientName, $doctorName, $date, $time, $department, $appointmentNumber) {
        if ($this->ai) {
            $prompt = $this->ai->patientReminderPrompt($patientName, $doctorName, $date, $time, $department, $appointmentNumber);
            $result = $this->ai->generateMessage($prompt);
            if ($result['success']) {
                return $result['text'];
            }
        }

        $dateFormatted = $this->formatDate($date);
        $timeFormatted = $this->formatTime($time);
        $greeting = getTimeGreeting();
        $clinicName = getClinicDisplayName();

        $templates = [
            "السلام عليكم و رحمة الله و بركاته

{$greeting} {$patientName}،

تذكير بموعدك:

📅 التاريخ: {$dateFormatted}
⏰ الوقت: {$timeFormatted}
👨‍⚕️ الطبيب: د. {$doctorName}
🏥 القسم: {$department}
🔢 رقم الموعد: {$appointmentNumber}

يرجى الحضور قبل 10 دقائق من الموعد.
لتعديل أو إلغاء الموعد، يرجى الاتصال بنا مسبقاً.

{$clinicName} ☎️",

            "السلام عليكم و رحمة الله و بركاته

{$greeting} {$patientName}،

موعدك: {$dateFormatted} الساعة {$timeFormatted}
مع د. {$doctorName} — {$department}
رقم الموعد: {$appointmentNumber}

للاستفسار: {$clinicName}",

            "السلام عليكم و رحمة الله و بركاته

{$greeting} {$patientName}،

تذكير: موعدك {$dateFormatted} الساعة {$timeFormatted}
الطبيب: د. {$doctorName}
القسم: {$department}

{$clinicName}",
        ];

        $template = $templates[array_rand($templates)];
        $defaultFooter = "نرجو منك الالتزام بالموعد في الوقت المحدد.\nفي حال رغبت في تعديل أو إلغاء الموعد، يرجى الاتصال بنا مسبقاً.\n\nمع أطيب التمنيات بالشفاء العاجل 🕊️\n" . getClinicDisplayName() . " ☎️\n\nملاحظة: هذا الرقم هو مجيب آلي و ليس بشري.\nفي حال احتجت المساعدة أو الاستفسار يرجى التواصل على الأرقام التالية:\n+963 985 379 379\n+963 980 561 754\n+963 940 842 448";
        $footer = '';
        if (function_exists('getSystemSetting')) {
            $footer = (string)getSystemSetting('patient_reminder_footer', null, $defaultFooter);
        } else {
            $footer = $defaultFooter;
        }
        if (trim($footer) !== '') {
            $template = rtrim($template) . "\n\n" . trim($footer);
        }
        return $template;
    }

    public function doctorReminder($doctorName, $appointments) {
        if ($this->ai && !empty($appointments)) {
            $prompt = $this->ai->doctorReminderPrompt($doctorName, $appointments);
            $result = $this->ai->generateMessage($prompt);
            if ($result['success']) {
                return $result['text'];
            }
        }

        $greeting = getTimeGreeting();
        $clinicName = getClinicDisplayName();

        if (empty($appointments)) {
            return "السلام عليكم و رحمة الله و بركاته\n\n{$greeting} د. {$doctorName}،\n\nلا توجد مواعيد مجدولة.\n\n{$clinicName}";
        }

        $count = count($appointments);
        $list = '';
        $department = '';
        foreach ($appointments as $i => $a) {
            $time = $this->formatTimeAr($a['appointment_time']);
            $patientFull = $a['patient_first_name'] . ' ' . $a['patient_last_name'];
            $phone = $a['patient_phone'] ?? $a['patient_mobile'] ?? '';
            $serviceAr = !empty($a['service_name_ar']) ? $a['service_name_ar'] : ($a['appointment_type'] ?? 'استشارة');
            $patientLabel = ($a['patient_gender'] ?? '') === 'MALE' ? 'المريض' : 'المريضة';
            if (empty($department) && !empty($a['department_name'])) {
                $department = $a['department_name'];
            }
            $list .= "\n━━━━━━━━━━━━━━━━";
            $list .= "\n🕐 {$time}";
            $list .= "\n• {$patientLabel}: {$patientFull}";
            $list .= "\n• الخدمة: {$serviceAr}";
            $list .= "\n• الهاتف: {$phone}";
        }
        $list .= "\n━━━━━━━━━━━━━━━━";

        $dateFormatted = $this->formatDate($appointments[0]['appointment_date']);

        $message = "السلام عليكم و رحمة الله و بركاته\n\n{$greeting} د. {$doctorName}،\n";
        $message .= "\nمواعيدك {$dateFormatted}:\n";
        $message .= "{$list}\n";
        $message .= "\n📊 إجمالي المواعيد: {$count}";
        if (!empty($department)) {
            $message .= "\n🏥 القسم: {$department}";
        }
        $message .= "\n\n{$clinicName} 🏥";

        return $message;
    }

    public function technicianReminder($techName, $orders) {
        $greeting = getTimeGreeting();
        $clinicName = getClinicDisplayName();
        $count = count($orders);
        $list = '';
        foreach ($orders as $i => $o) {
            $num = $i + 1;
            $patient = (!empty($o['patient_first_name']) ? $o['patient_first_name'] . ' ' . ($o['patient_last_name'] ?? '') : '---');
            $service = !empty($service_type_name = $o['service_type_name'] ?? '') ? $service_type_name : (!empty($o['work_description_ar']) ? $o['work_description_ar'] : 'تعويض سني');
            $statusTexts = ['REQUESTED' => '🆕 مطلوب', 'SENT_TO_LAB' => '🔬 في المختبر', 'IN_PROGRESS' => '⚙️ قيد التصنيع', 'READY' => '✅ جاهز'];
            $status = $statusTexts[$o['status']] ?? $o['status'];
            $list .= "\n━━━━━━━━━━━━━━━━";
            $list .= "\n{$num}. {$status}";
            $list .= "\n• المريض: {$patient}";
            $list .= "\n• الخدمة: {$service}";
            if (!empty($o['expected_delivery_date'])) {
                $list .= "\n• 📅 تسليم: " . $this->formatDate($o['expected_delivery_date']);
            }
        }
        if (!empty($list)) $list .= "\n━━━━━━━━━━━━━━━━";

        $dateFormatted = $this->formatDate(date('Y-m-d', strtotime('+1 day')));

        $message = "السلام عليكم و رحمة الله و بركاته\n\n{$greeting} {$techName}،\n";
        $message .= "\nقائمة الأعمال {$dateFormatted}:\n";
        $message .= "{$list}\n";
        $message .= "\n📊 إجمالي الطلبات: {$count}";
        $message .= "\n\n{$clinicName} 🏥";

        return $message;
    }

    private function formatDate($date) {
        $d = new DateTime($date);
        $days = ['الأحد', 'الإثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];
        $months = [
            '01' => 'يناير', '02' => 'فبراير', '03' => 'مارس', '04' => 'أبريل',
            '05' => 'مايو', '06' => 'يونيو', '07' => 'يوليو', '08' => 'أغسطس',
            '09' => 'سبتمبر', '10' => 'أكتوبر', '11' => 'نوفمبر', '12' => 'ديسمبر'
        ];
        $dayName = $days[(int)$d->format('w')];
        $day = $d->format('d');
        $month = $months[$d->format('m')];
        $year = $d->format('Y');
        return "{$dayName} {$day} {$month} {$year}";
    }

    public function formatTime($time) {
        $t = new DateTime($time);
        return $t->format('g:i A');
    }

    private function formatTimeAr($time) {
        $h = (int)date('G', strtotime($time));
        $i = date('i', strtotime($time));
        if ($h >= 5 && $h < 12) {
            $suffix = 'صباحاً';
        } elseif ($h == 12) {
            $suffix = 'ظهراً';
        } else {
            $suffix = 'مساءً';
        }
        $h12 = ($h % 12 == 0) ? 12 : ($h % 12);
        return str_pad($h12, 2, '0', STR_PAD_LEFT) . ':' . $i . ' ' . $suffix;
    }
}
