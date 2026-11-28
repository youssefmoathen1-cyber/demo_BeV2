<?php
// translator.php

class Translator {
    private $pdo;
    private $defaultLang = 'ar';
    private $supportedLangs = ['ar', 'en', 'fr', 'tr', 'ku', 'ur'];
    
    // ملفات اللغة
    private $translations = [];
    
    public function __construct($pdo) {
        $this->pdo = $pdo;
        $this->loadTranslations();
    }
    
    /**
     * تحميل الترجمات من قاعدة البيانات
     */
    private function loadTranslations() {
        $sql = "SELECT lang_key, lang_value, language_code FROM translations";
        $stmt = $this->pdo->query($sql);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        foreach ($rows as $row) {
            $this->translations[$row['language_code']][$row['lang_key']] = $row['lang_value'];
        }
    }
    
    /**
     * الحصول على لغة المريض المفضلة
     */
    public function getPatientLanguage($patientId) {
        $sql = "SELECT preferred_language FROM patients WHERE id = ?";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$patientId]);
        $lang = $stmt->fetchColumn();
        return in_array($lang, $this->supportedLangs) ? $lang : $this->defaultLang;
    }
    
    /**
     * ترجمة نص
     */
    public function translate($key, $lang = 'ar', $params = []) {
        if (!in_array($lang, $this->supportedLangs)) {
            $lang = $this->defaultLang;
        }
        
        $text = $this->translations[$lang][$key] ?? $this->translations[$this->defaultLang][$key] ?? $key;
        
        // استبدال المتغيرات
        foreach ($params as $k => $v) {
            $text = str_replace('{' . $k . '}', $v, $text);
        }
        
        return $text;
    }
    
    /**
     * توليد رسالة تذكير بلغة المريض
     */
    public function getPatientReminder($patient, $appointment, $doctor) {
        $lang = $this->getPatientLanguage($patient['id']);
        $template = new MessageTemplates($this->getAIConfig());
        
        // الحصول على النص الأساسي
        $baseMessage = $template->patientReminder(
            $patient['first_name'] . ' ' . $patient['last_name'],
            $doctor['first_name'] . ' ' . $doctor['last_name'],
            $appointment['appointment_date'],
            $appointment['appointment_time'],
            $appointment['department_name'],
            $appointment['appointment_number']
        );
        
        // ترجمة النص إذا كانت اللغة ليست العربية
        if ($lang !== 'ar') {
            return $this->translateReminder($baseMessage, $lang);
        }
        
        return $baseMessage;
    }
    
    /**
     * ترجمة التذكير باستخدام Google Translate API
     */
    private function translateReminder($text, $targetLang) {
        // استخدام Google Translate API
        $apiKey = 'YOUR_GOOGLE_TRANSLATE_API_KEY';
        $url = "https://translation.googleapis.com/language/translate/v2";
        
        $data = [
            'q' => $text,
            'target' => $targetLang,
            'key' => $apiKey
        ];
        
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($data),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10
        ]);
        
        $response = curl_exec($ch);
        
        $result = json_decode($response, true);
        
        if (isset($result['data']['translations'][0]['translatedText'])) {
            return $result['data']['translations'][0]['translatedText'];
        }
        
        return $text; // Fallback
    }
}
