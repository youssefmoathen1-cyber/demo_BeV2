<?php
/**
 * TelegramBot — إرسال رسائل تلغرام
 */

require_once __DIR__ . '/../config/telegram.php';

class TelegramBot
{
    private $token;
    private $apiUrl;

    public function __construct()
    {
        $this->token = TELEGRAM_BOT_TOKEN;
        $this->apiUrl = TELEGRAM_API_URL;
        // Check database for enabled/disabled status
        try {
            $db = Database::getInstance();
            $row = $db->fetch("SELECT SettingValue FROM Settings WHERE SettingKey = 'telegram_bot_enabled'");
            if ($row && $row['SettingValue'] === '0') {
                $this->token = ''; // Disable bot
            }
        } catch (\Exception $e) {
            // Ignore errors if table doesn't exist etc.
        }
    }

    public function isEnabled(): bool
    {
        return !empty($this->token);
    }

    /**
     * إرسال رسالة إلى chat_id محدد
     */
    public function sendMessage(string $chatId, string $message): array
    {
        if (!$this->isEnabled() || empty($chatId)) {
            return ['success' => false, 'error' => 'البوت غير مفعل أو chat_id فارغ'];
        }

        $url = $this->apiUrl . 'sendMessage';
        $data = [
            'chat_id' => $chatId,
            'text' => $message,
            'parse_mode' => 'HTML',
        ];

        return $this->call($url, $data);
    }

    /**
     * إرسال رسالة تذكير موعد لمريض
     */
    public function sendAppointmentReminder(string $chatId, array $appointment): array
    {
        $date = date('Y-m-d h:i A', strtotime($appointment['AppointmentDateTime']));
        $message = "🩺 <b>تذكير بموعدك</b>\n\n"
                 . "📅 التاريخ: {$date}\n"
                 . ($appointment['DoctorName'] ? "👨‍⚕️ الطبيب: {$appointment['DoctorName']}\n" : '')
                 . ($appointment['DepartmentName'] ? "🏥 القسم: {$appointment['DepartmentName']}\n" : '')
                 . ($appointment['BranchName'] ? "📍 الفرع: {$appointment['BranchName']}\n" : '')
                 . "\nيرجى الحضور قبل الموعد بـ 10 دقائق."
                 . "\n\nشكراً لكم";

        return $this->sendMessage($chatId, $message);
    }

    /**
     * إرسال إشعار بموعد جديد للطبيب
     */
    public function sendNewAppointmentNotification(string $chatId, array $appointment): array
    {
        $date = date('Y-m-d h:i A', strtotime($appointment['AppointmentDateTime']));
        $message = "📋 <b>موعد جديد</b>\n\n"
                 . "👤 المريض: {$appointment['PatientName']}\n"
                 . "📅 التاريخ: {$date}\n"
                 . ($appointment['ProcedureName'] ? "🩻 الإجراء: {$appointment['ProcedureName']}\n" : '')
                 . "\nتم حجز موعد جديد";

        return $this->sendMessage($chatId, $message);
    }

    /**
     * استدعاء API تلغرام
     */
    private function call(string $url, array $data): array
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($data),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => false,
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        $result = json_decode($response, true);

        if ($error) {
            return ['success' => false, 'error' => $error];
        }

        return [
            'success' => ($httpCode === 200 && ($result['ok'] ?? false)),
            'response' => $result,
            'http_code' => $httpCode,
        ];
    }

    /**
     * اختبار البوت — إرسال رسالة اختبار
     */
    public function test(string $chatId): array
    {
        return $this->sendMessage($chatId, "✅ <b>البوت يعمل!</b>\n\nتم الاتصال بنجاح بنظام WRR.\n" . date('Y-m-d H:i:s'));
    }
}
