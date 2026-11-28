<?php
/**
 * TelegramNotifier - فئة إرسال الإخطارات عبر Telegram
 * الإصدار: 1.0.0
 * التاريخ: 2026-06-02
 * الوظيفة: إرسال تنبيهات الرواتب عبر Telegram Bot
 */

class TelegramNotifier {
    private $bot_token;
    private $admin_chat_id;
    private $api_url = 'https://api.telegram.org/bot';
    private $pdo;

    public function __construct($pdo, $bot_token = null) {
        $this->pdo = $pdo;
        
        if ($b = trim((string)(getenv('TELEGRAM_API_BASE') ?: ''))) {
            $this->api_url = rtrim($b, '/') . '/bot';
        }
        
        if ($bot_token) {
            $this->bot_token = $bot_token;
        } elseif (defined('TELEGRAM_BOT_TOKEN') && TELEGRAM_BOT_TOKEN) {
            $this->bot_token = TELEGRAM_BOT_TOKEN;
        } elseif (file_exists(__DIR__ . '/../.env.php')) {
            require_once __DIR__ . '/../.env.php';
            $this->bot_token = $_ENV['TELEGRAM_BOT_TOKEN'] ?? getenv('TELEGRAM_BOT_TOKEN');
        } elseif (file_exists(__DIR__ . '/../config/env.php')) {
            require_once __DIR__ . '/../config/env.php';
            $this->bot_token = getenv('TELEGRAM_BOT_TOKEN') ?: ($_ENV['TELEGRAM_BOT_TOKEN'] ?? '');
        } else {
            $stmt = $this->pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'telegram_bot_token' LIMIT 1");
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $this->bot_token = $row['setting_value'] ?? '';
        }
        
        // الحصول على معرف المدير (يمكن تخزينه في جدول الإعدادات)
        $this->admin_chat_id = $this->getAdminChatId();
    }

    /**
     * صيغة الوقت من الإعدادات العامة — دون الاعتماد على includes/helpers.php،
     * لأن هذه الفئة تُستخدم من سكربتات مستقلة لا تحمّل الدوال المساعدة.
     */
    private function timeFormat() {
        static $format = null;
        if ($format !== null) return $format;
        $format = 'H:i';
        try {
            $stmt = $this->pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'time_format' LIMIT 1");
            $value = $stmt->fetchColumn();
            if (is_string($value) && $value !== '') $format = $value;
        } catch (Throwable $e) {
            // الإبقاء على H:i عند تعذّر قراءة الإعداد
        }
        return $format;
    }

    /**
     * الحصول على معرف المدير من قاعدة البيانات
     */
    private function getAdminChatId() {
        try {
            $stmt = $this->pdo->prepare("SELECT setting_value FROM salary_settings WHERE setting_key = 'telegram_admin_chat_id'");
            $stmt->execute();
            $result = $stmt->fetchColumn();
            return $result ?: getenv('TELEGRAM_ADMIN_CHAT_ID');
        } catch (Exception $e) {
            return getenv('TELEGRAM_ADMIN_CHAT_ID');
        }
    }

    /**
     * إرسال رسالة نصية
     */
    public function sendMessage($chat_id, $message, $parse_mode = 'HTML') {
        if (!$this->bot_token) {
            error_log("Telegram Bot Token غير موجود");
            return false;
        }

        $url = $this->api_url . $this->bot_token . '/sendMessage';
        $data = [
            'chat_id' => $chat_id,
            'text' => $message,
            'parse_mode' => $parse_mode
        ];

        return $this->makeRequest($url, $data);
    }

    /**
     * إرسال مستند (كشف راتب/تقرير) عبر Telegram.
     */
    public function sendDocument($chat_id, $filePath, $caption = '', $parse_mode = 'HTML') {
        if (!$this->bot_token || !is_readable($filePath)) {
            error_log('TelegramNotifier::sendDocument: توكن مفقود أو ملف غير قابل للقراءة');
            return false;
        }
        $url = $this->api_url . $this->bot_token . '/sendDocument';
        $ch = curl_init();
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => [
                'chat_id'   => $chat_id,
                'document'  => new CURLFile($filePath),
                'caption'   => $caption,
                'parse_mode' => $parse_mode,
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => $this->sslVerify(),
            CURLOPT_SSL_VERIFYHOST => $this->sslVerify() ? 2 : 0,
        ];
        $proxy = trim((string)(getenv('TELEGRAM_PROXY') ?: ''));
        if ($proxy !== '') $options[CURLOPT_PROXY] = $proxy;
        $ip = trim((string)(getenv('TELEGRAM_RESOLVE_IP') ?: ''));
        if ($ip !== '') {
            $host = parse_url($url, PHP_URL_HOST) ?: 'api.telegram.org';
            $options[CURLOPT_RESOLVE] = ["{$host}:443:{$ip}"];
        }
        curl_setopt_array($ch, $options);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($httpCode === 200) return true;
        error_log("TelegramNotifier::sendDocument فشل: HTTP {$httpCode} - {$response}");
        return false;
    }

    /**
     * علم التحقق من SSL — نفس سلوك TelegramAPI.
     */
    private function sslVerify() {
        $v = strtolower((string)(getenv('TELEGRAM_SSL_VERIFY') ?: 'true'));
        return !in_array($v, ['0', 'false', 'off', 'no'], true);
    }

    /**
     * إرسال إخطار ببدء حساب الرواتب
     */
    public function notifyPayrollCalculationStarted($month, $total_employees) {
        $arabicMonths = [
            '01' => 'يناير', '02' => 'فبراير', '03' => 'مارس', '04' => 'أبريل',
            '05' => 'مايو', '06' => 'يونيو', '07' => 'يوليو', '08' => 'أغسطس',
            '09' => 'سبتمبر', '10' => 'أكتوبر', '11' => 'نوفمبر', '12' => 'ديسمبر'
        ];
        
        list($year, $month_num) = explode('-', $month);
        $month_name = $arabicMonths[$month_num];
        
        $message = "🔄 <b>بدء حساب الرواتب</b>\n\n";
        $message .= "📅 <b>الشهر:</b> $month_name $year\n";
        $message .= "👥 <b>عدد الموظفين:</b> $total_employees\n";
        $message .= "⏰ <b>الوقت:</b> " . date($this->timeFormat()) . "\n\n";
        $message .= "⚙️ جاري معالجة حساب الرواتب...";
        
        return $this->sendMessage($this->admin_chat_id, $message);
    }

    /**
     * إرسال إخطار بانتهاء حساب الرواتب
     */
    public function notifyPayrollCalculationComplete($month, $total_employees, $total_salary) {
        $arabicMonths = [
            '01' => 'يناير', '02' => 'فبراير', '03' => 'مارس', '04' => 'أبريل',
            '05' => 'مايو', '06' => 'يونيو', '07' => 'يوليو', '08' => 'أغسطس',
            '09' => 'سبتمبر', '10' => 'أكتوبر', '11' => 'نوفمبر', '12' => 'ديسمبر'
        ];
        
        list($year, $month_num) = explode('-', $month);
        $month_name = $arabicMonths[$month_num];
        
        $message = "✅ <b>تم حساب الرواتب بنجاح</b>\n\n";
        $message .= "📅 <b>الشهر:</b> $month_name $year\n";
        $message .= "👥 <b>عدد الموظفين:</b> $total_employees\n";
        $message .= "💰 <b>الإجمالي:</b> " . number_format($total_salary, 2) . " USD\n";
        $message .= "✔️ <b>الحالة:</b> جاهزة للموافقة\n\n";
        $message .= "🔗 اذهب إلى النظام لمراجعة وموافقة الرواتب";
        
        return $this->sendMessage($this->admin_chat_id, $message);
    }

    /**
     * إرسال إخطار بالموافقة على الرواتب
     */
    public function notifyPayrollApproved($month, $total_employees, $total_salary) {
        $arabicMonths = [
            '01' => 'يناير', '02' => 'فبراير', '03' => 'مارس', '04' => 'أبريل',
            '05' => 'مايو', '06' => 'يونيو', '07' => 'يوليو', '08' => 'أغسطس',
            '09' => 'سبتمبر', '10' => 'أكتوبر', '11' => 'نوفمبر', '12' => 'ديسمبر'
        ];
        
        list($year, $month_num) = explode('-', $month);
        $month_name = $arabicMonths[$month_num];
        
        $message = "🎯 <b>تمت الموافقة على جميع الرواتب</b>\n\n";
        $message .= "📅 <b>الشهر:</b> $month_name $year\n";
        $message .= "👥 <b>عدد الموظفين:</b> $total_employees\n";
        $message .= "💰 <b>الإجمالي:</b> " . number_format($total_salary, 2) . " USD\n";
        $message .= "⏳ <b>الحالة:</b> جاهزة للدفع\n\n";
        $message .= "🏦 انتقل إلى قسم الدفعات لتسجيل التحويلات البنكية";
        
        return $this->sendMessage($this->admin_chat_id, $message);
    }

    /**
     * إرسال إخطار بتسجيل دفع
     */
    public function notifyPaymentRecorded($employee_name, $amount, $payment_method) {
        $methods = [
            'BANK_TRANSFER' => '🏦 تحويل بنكي',
            'CASH' => '💵 نقداً',
            'CHECK' => '📄 شيك'
        ];
        
        $message = "✅ <b>تم تسجيل دفع</b>\n\n";
        $message .= "👤 <b>الموظف:</b> $employee_name\n";
        $message .= "💰 <b>المبلغ:</b> " . number_format($amount, 2) . " USD\n";
        $message .= "🔖 <b>الطريقة:</b> " . ($methods[$payment_method] ?? $payment_method) . "\n";
        $message .= "⏰ <b>الوقت:</b> " . date($this->timeFormat()) . "\n";
        
        return $this->sendMessage($this->admin_chat_id, $message);
    }

    /**
     * إرسال تقرير الرواتب الشهري
     */
    public function sendMonthlySummary($month, $stats) {
        $arabicMonths = [
            '01' => 'يناير', '02' => 'فبراير', '03' => 'مارس', '04' => 'أبريل',
            '05' => 'مايو', '06' => 'يونيو', '07' => 'يوليو', '08' => 'أغسطس',
            '09' => 'سبتمبر', '10' => 'أكتوبر', '11' => 'نوفمبر', '12' => 'ديسمبر'
        ];
        
        list($year, $month_num) = explode('-', $month);
        $month_name = $arabicMonths[$month_num];
        
        $message = "📊 <b>تقرير الرواتب الشهري - $month_name $year</b>\n\n";
        $message .= "<b>الملخص الإجمالي:</b>\n";
        $message .= "👥 الموظفون: " . ($stats['total_employees'] ?? 0) . "\n";
        $message .= "💰 الإجمالي: " . number_format($stats['total_gross'] ?? 0, 2) . " USD\n";
        $message .= "✂️ الاستقطاعات: " . number_format($stats['total_deductions'] ?? 0, 2) . " USD\n";
        $message .= "🎯 الصافي: " . number_format($stats['total_net'] ?? 0, 2) . " USD\n\n";
        
        $message .= "<b>الحالة:</b>\n";
        $message .= "⏳ معلق: " . ($stats['pending'] ?? 0) . "\n";
        $message .= "✅ موافق: " . ($stats['approved'] ?? 0) . "\n";
        $message .= "💳 مدفوع: " . ($stats['paid'] ?? 0) . "\n";
        
        return $this->sendMessage($this->admin_chat_id, $message);
    }

    /**
     * إرسال إشعار تسجيل دخول متأخر (بعد الساعة 4 مساءً)
     */
    public function notifyLateCheckIn($employee_name, $check_in_time, $work_date) {
        $message = "⏰ <b>تنبيه تسجيل دخول متأخر</b>\n\n";
        $message .= "👤 <b>الموظف:</b> $employee_name\n";
        $message .= "📅 <b>التاريخ:</b> $work_date\n";
        $message .= "🕐 <b>وقت التسجيل:</b> $check_in_time\n\n";
        $message .= "⚠️ تم تسجيل الدخول بعد الساعة 4:00 مساءً";
        return $this->sendMessage($this->admin_chat_id, $message);
    }

    /**
     * إرسال إشعار عدم تسجيل خروج
     */
    public function notifyMissingCheckOut($employee_name, $check_in_time, $work_date) {
        $message = "❓ <b>تنبيه عدم تسجيل خروج</b>\n\n";
        $message .= "👤 <b>الموظف:</b> $employee_name\n";
        $message .= "📅 <b>التاريخ:</b> $work_date\n";
        $message .= "🕐 <b>وقت الدخول:</b> $check_in_time\n\n";
        $message .= "⚠️ تم تسجيل الدخول ولكن لم يتم تسجيل الخروج بعد";
        return $this->sendMessage($this->admin_chat_id, $message);
    }

    /**
     * إرسال إشعار بعدم اكتمال تسجيل الحضور للموظف
     */
    public function notifyIncompleteAttendance($employee_name, $employee_chat_id, $work_date, $check_in, $check_out) {
        $msg = "⚠️ <b>تنبيه حضور غير مكتمل</b>\n\n";
        $msg .= "📅 <b>التاريخ:</b> $work_date\n";
        if ($check_in && !$check_out) {
            $msg .= "🕐 <b>تم تسجيل دخول:</b> $check_in\n";
            $msg .= "❌ لم يتم تسجيل خروج\n\n";
            $msg .= "يرجى التوجه إلى شؤون الموظفين لتصحيح البيانات.";
        } elseif (!$check_in && $check_out) {
            $msg .= "❌ لم يتم تسجيل دخول\n";
            $msg .= "🕐 <b>تم تسجيل خروج:</b> $check_out\n\n";
            $msg .= "يرجى التوجه إلى شؤون الموظفين لتصحيح البيانات.";
        }
        return $this->sendMessage($employee_chat_id, $msg);
    }

    /**
     * إرسال تقرير الحضور الأسبوعي (كل خميس)
     */
    public function sendWeeklyAttendanceReport($month, $stats, $incomplete_records) {
        $arabicMonths = [
            '01' => 'يناير', '02' => 'فبراير', '03' => 'مارس', '04' => 'أبريل',
            '05' => 'مايو', '06' => 'يونيو', '07' => 'يوليو', '08' => 'أغسطس',
            '09' => 'سبتمبر', '10' => 'أكتوبر', '11' => 'نوفمبر', '12' => 'ديسمبر'
        ];

        list($year, $month_num) = explode('-', $month);
        $month_name = $arabicMonths[$month_num];

        $message = "📊 <b>تقرير الحضور الأسبوعي</b>\n\n";
        $message .= "📅 <b>الشهر:</b> $month_name $year\n";
        $message .= "📆 <b>التاريخ:</b> " . date('Y-m-d') . "\n\n";

        $message .= "<b>إحصائيات عامة:</b>\n";
        $message .= "👥 عدد الموظفين: {$stats['total_employees']}\n";
        $message .= "✅ أيام الحضور: {$stats['total_present']}\n";
        $message .= "❌ أيام الغياب: {$stats['total_absent']}\n";
        $message .= "⏰ أيام التأخير: {$stats['total_late']}\n";
        $message .= "🕐 إجمالي ساعات العمل: {$stats['total_hours']} ساعة\n";
        $message .= "➕ الساعات الإضافية: {$stats['total_overtime']} ساعة\n\n";

        if (!empty($incomplete_records)) {
            $message .= "⚠️ <b>سجلات غير مكتملة تحتاج مراجعة:</b>\n";
            foreach ($incomplete_records as $rec) {
                $name = htmlspecialchars($rec['employee_name']);
                $date = $rec['work_date'];
                if ($rec['check_in'] && !$rec['check_out']) {
                    $message .= "• $name ($date): دخول {$rec['check_in']} - لا يوجد خروج ⚠️\n";
                } elseif (!$rec['check_in'] && $rec['check_out']) {
                    $message .= "• $name ($date): لا يوجد دخول ⚠️ - خروج {$rec['check_out']}\n";
                }
            }
            $message .= "\nيرجى مراجعة شؤون الموظفين لتصحيح هذه السجلات.";
        } else {
            $message .= "✅ جميع سجلات الحضور مكتملة.";
        }

        return $this->sendMessage($this->admin_chat_id, $message);
    }

    /**
     * إرسال رسالة مباشرة لموظف عبر معرف التليجرام الخاص به
     */
    public function sendToEmployee($employee_id, $message) {
        try {
            $stmt = $this->pdo->prepare("SELECT telegram_chat_id, first_name, last_name FROM employees WHERE id = ?");
            $stmt->execute([$employee_id]);
            $emp = $stmt->fetch();
            if ($emp && !empty($emp['telegram_chat_id'])) {
                return $this->sendMessage($emp['telegram_chat_id'], $message);
            }
        } catch (Exception $e) {
            error_log("خطأ في إرسال رسالة للموظف: " . $e->getMessage());
        }
        return false;
    }

    /**
     * إجراء طلب HTTP
     */
    private function makeRequest($url, $data) {
        try {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_POST, 1);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
            curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 10);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, $this->sslVerify());
            curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, $this->sslVerify() ? 2 : 0);
            $p = trim((string)(getenv('TELEGRAM_PROXY') ?: ''));
            if ($p !== '') {
                curl_setopt($ch, CURLOPT_PROXY, $p);
            }
            if ($ip = trim((string)(getenv('TELEGRAM_RESOLVE_IP') ?: ''))) {
                $host = parse_url($this->api_url, PHP_URL_HOST) ?: 'api.telegram.org';
                curl_setopt($ch, CURLOPT_RESOLVE, ["{$host}:443:{$ip}"]);
            }
            
            $response = curl_exec($ch);
            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            
            if ($http_code === 200) {
                return true;
            } else {
                error_log("Telegram API خطأ: HTTP $http_code - $response");
                return false;
            }
        } catch (Exception $e) {
            error_log("خطأ في إرسال رسالة Telegram: " . $e->getMessage());
            return false;
        }
    }
}
?>
