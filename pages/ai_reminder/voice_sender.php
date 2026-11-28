<?php
// voice_sender.php

class VoiceMessageSender {
    private $telegram;
    private $pdo;
    private $ttsApiUrl = 'https://api.voicerss.org/'; // خدمة تحويل النص إلى صوت
    
    public function __construct($telegram, $pdo) {
        $this->telegram = $telegram;
        $this->pdo = $pdo;
    }
    
    /**
     * إرسال رسالة صوتية
     */
    public function sendVoiceMessage($chatId, $text, $lang = 'ar-sa') {
        // 1. تحويل النص إلى صوت
        $audioFile = $this->textToSpeech($text, $lang);
        if (!$audioFile) {
            return ['success' => false, 'error' => 'Failed to generate audio'];
        }
        
        // 2. إرسال الملف الصوتي عبر تليجرام
        return $this->sendAudio($chatId, $audioFile);
    }
    
    /**
     * تحويل النص إلى صوت (TTS)
     */
    private function textToSpeech($text, $lang = 'ar-sa') {
        // استخدام Google TTS أو خدمة مشابهة
        $text = urlencode($text);
        $url = "https://translate.google.com/translate_tts?ie=UTF-8&tl={$lang}&client=tw-ob&q={$text}";
        
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
            CURLOPT_SSL_VERIFYPEER => false
        ]);
        
        $audioData = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        
        if ($httpCode !== 200 || empty($audioData)) {
            return null;
        }
        
        // حفظ الملف مؤقتاً
        $tempFile = __DIR__ . '/temp/voice_' . uniqid() . '.mp3';
        file_put_contents($tempFile, $audioData);
        
        return $tempFile;
    }
    
    /**
     * إرسال الملف الصوتي عبر تليجرام
     */
    public function sendAudio($chatId, $audioFile, $caption = '') {
        if (!file_exists($audioFile)) {
            return ['success' => false, 'error' => 'Audio file not found'];
        }
        
        $url = $this->telegram->url('sendVoice');
        
        $postFields = [
            'chat_id' => $chatId,
            'voice' => new CURLFile($audioFile),
            'caption' => $caption
        ];
        
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $postFields,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => mmc_ssl_verify(), CURLOPT_SSL_VERIFYHOST => (mmc_ssl_verify() ? 2 : 0)
        ]);
        
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        
        // حذف الملف المؤقت
        @unlink($audioFile);
        
        $decoded = json_decode($response, true);
        
        if ($httpCode === 200 && isset($decoded['ok']) && $decoded['ok']) {
            return ['success' => true, 'data' => $decoded['result']];
        }
        
        return ['success' => false, 'error' => $decoded['description'] ?? 'Unknown error'];
    }
    
    /**
     * إرسال تذكير صوتي للمريض
     */
    public function sendPatientVoiceReminder($patient, $appointment) {
        $text = $this->generateVoiceText($patient, $appointment);
        return $this->sendVoiceMessage($patient['telegram_chat_id'], $text);
    }
    
    /**
     * توليد نص التذكير الصوتي
     */
    private function generateVoiceText($patient, $appointment) {
        $date = date('d F Y', strtotime($appointment['appointment_date']));
        $time = date('h:i A', strtotime($appointment['appointment_time']));
        
        return "عزيزي {$patient['first_name']}، هذا تذكير بموعدك مع الدكتور {$appointment['doctor_name']} يوم {$date} الساعة {$time}. نتمنى لك الشفاء العاجل.";
    }
}
