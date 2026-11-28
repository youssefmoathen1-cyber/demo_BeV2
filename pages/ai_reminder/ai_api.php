<?php
class AIApi {
    private $provider;
    private $apiKey;
    private $model;

    public function __construct($provider, $apiKey, $model = null) {
        $this->provider = $provider;
        $this->apiKey = $apiKey;
        $this->model = $model ?: $this->defaultModel();
    }

    private function defaultModel() {
        switch ($this->provider) {
            case 'openai': return 'gpt-4o-mini';
            case 'deepseek': return 'deepseek-chat';
            case 'gemini': return 'gemini-2.0-flash';
            default: return 'gpt-4o-mini';
        }
    }

    public function generateMessage($prompt) {
        switch ($this->provider) {
            case 'openai': return $this->callOpenAI($prompt);
            case 'deepseek': return $this->callDeepSeek($prompt);
            case 'gemini': return $this->callGemini($prompt);
            default: return ['success' => false, 'error' => 'مزود غير معروف'];
        }
    }

    private function callOpenAI($prompt) {
        $url = 'https://api.openai.com/v1/chat/completions';
        $data = [
            'model' => $this->model,
            'messages' => [['role' => 'user', 'content' => $prompt]],
            'temperature' => 0.8,
            'max_tokens' => 500,
        ];
        return $this->httpPost($url, $data, [
            'Authorization: Bearer ' . $this->apiKey,
            'Content-Type: application/json',
        ]);
    }

    private function callDeepSeek($prompt) {
        $url = 'https://api.deepseek.com/v1/chat/completions';
        $data = [
            'model' => $this->model,
            'messages' => [['role' => 'user', 'content' => $prompt]],
            'temperature' => 0.8,
            'max_tokens' => 500,
        ];
        return $this->httpPost($url, $data, [
            'Authorization: Bearer ' . $this->apiKey,
            'Content-Type: application/json',
        ]);
    }

    private function callGemini($prompt) {
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$this->model}:generateContent?key={$this->apiKey}";
        $data = [
            'contents' => [
                ['parts' => [['text' => $prompt]]]
            ],
            'generationConfig' => [
                'temperature' => 0.8,
                'maxOutputTokens' => 500,
                'topP' => 0.95,
            ]
        ];
        $result = $this->httpPost($url, $data, ['Content-Type: application/json']);
        if (!$result['success']) return $result;
        $decoded = json_decode($result['raw'], true);
        if (isset($decoded['candidates'][0]['content']['parts'][0]['text'])) {
            return ['success' => true, 'text' => $decoded['candidates'][0]['content']['parts'][0]['text']];
        }
        return ['success' => false, 'error' => $decoded['error']['message'] ?? 'خطأ غير معروف'];
    }

    private function httpPost($url, $data, $headers) {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($data),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);

        if ($curlError) {
            return ['success' => false, 'error' => $curlError];
        }

        if ($httpCode !== 200) {
            $decoded = json_decode($response, true);
            $err = $decoded['error']['message'] ?? $decoded['message'] ?? 'HTTP ' . $httpCode;
            return ['success' => false, 'error' => $err];
        }

        if ($this->provider === 'gemini') {
            return ['success' => true, 'raw' => $response];
        }

        $decoded = json_decode($response, true);
        $text = $decoded['choices'][0]['message']['content'] ?? null;
        if ($text) {
            return ['success' => true, 'text' => trim($text)];
        }
        return ['success' => false, 'error' => 'استجابة غير متوقعة'];
    }

    public function patientReminderPrompt($patientName, $doctorName, $date, $time, $department, $appointmentNumber) {
        return "أنت مساعد طبي في " . getClinicDisplayName() . "الة تذكير جميلة ومؤثرة باللغة العربية الفصحى للمريض {$patientName} لتذكيره بموعده في {$date} الساعة {$time} عند الدكتور {$doctorName} في قسم {$department}. رقم الموعد: {$appointmentNumber}. استخدم رموزاً تعبيرية مناسبة، وكن لطيفاً ومهنياً. اذكر أنهم ينتظرونه. وذكر أنه يمكنه الاتصال لتعديل الموعد. اجعل الرسالة دافئة وجذابة.";
    }

    public function doctorReminderPrompt($doctorName, $appointmentsList) {
        $list = '';
        foreach ($appointmentsList as $i => $a) {
            $num = $i + 1;
            $list .= "{$num}. {$a['appointment_time']} - {$a['patient_first_name']} {$a['patient_last_name']} (هاتف: {$a['patient_phone']})\n";
        }
        return "أنت مساعد طبي في " . getClinicDisplayName() . "الة مهنية وجميلة للدكتور {$doctorName} تحتوي على قائمة مواعيده ليوم غد. قائمة المواعيد:\n{$list}\nاستخدم رموزاً تعبيرية مناسبة. كن مهنياً وواضحاً. اتمنى له يوماً موفقاً.";
    }
}
