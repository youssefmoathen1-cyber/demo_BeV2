<?php

class TelegramAPI {
    public $token;
    private $apiUrl;
    private $apiBase;

    public function __construct($token) {
        $this->token = $token;
        $this->apiBase = defined('TELEGRAM_API_BASE') ? TELEGRAM_API_BASE : (getenv('TELEGRAM_API_BASE') ?: 'https://api.telegram.org');
        $this->apiUrl = rtrim($this->apiBase, '/') . "/bot{$token}";
    }

    public function isConfigured() {
        return !empty($this->token);
    }

    public function url($method) {
        return $this->apiUrl . '/' . $method;
    }

    public function sendMessage($chatId, $text, $parseMode = 'Markdown') {
        $url = $this->apiUrl . '/sendMessage';

        $data = [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => $parseMode,
            'disable_web_page_preview' => true,
        ];

        return $this->callAPI($url, $data);
    }

    public function getUpdates() {
        $url = $this->apiUrl . '/getUpdates';
        return $this->callAPI($url, [], 'GET');
    }

    public function setWebhook($url) {
        $endpoint = $this->apiUrl . '/setWebhook';
        return $this->callAPI($endpoint, ['url' => $url]);
    }

    public function deleteWebhook() {
        $endpoint = $this->apiUrl . '/deleteWebhook';
        return $this->callAPI($endpoint, [], 'GET');
    }

    public function getWebhookInfo() {
        $endpoint = $this->apiUrl . '/getWebhookInfo';
        return $this->callAPI($endpoint, [], 'GET');
    }

    public function getMe() {
        $endpoint = $this->apiUrl . '/getMe';
        return $this->callAPI($endpoint, [], 'GET');
    }

    public function getFile($fileId) {
        $endpoint = $this->apiUrl . '/getFile';
        return $this->callAPI($endpoint, ['file_id' => $fileId]);
    }

    public function downloadFile($filePath) {
        $url = rtrim($this->apiBase, '/') . "/file/bot{$this->token}/{$filePath}";
        $ch = curl_init($url);
        $verify = $this->sslVerify();
        $resolveIp = $this->resolveIp();
        $host = parse_url($url, PHP_URL_HOST) ?: 'api.telegram.org';
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_SSL_VERIFYPEER => $verify,
            CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
        ]);
        if (!empty($resolveIp) && $host !== '') {
            curl_setopt($ch, CURLOPT_RESOLVE, ["{$host}:443:{$resolveIp}"]);
        }
        $data = curl_exec($ch);
        $curlError = curl_error($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($curlError || $httpCode !== 200 || !is_string($data) || $data === '') {
            error_log("TelegramAPI::downloadFile failed: error={$curlError} http={$httpCode} size=" . (is_string($data) ? strlen($data) : -1));
            return null;
        }
        return $data;
    }

    public function handleWebhook($callback) {
        $input = json_decode(file_get_contents('php://input'), true);
        if (!$input || !isset($input['message'])) return;

        $msg = $input['message'];
        $chatId = $msg['chat']['id'];
        $text = $msg['text'] ?? '';
        $username = $msg['from']['username'] ?? '';
        $firstName = $msg['from']['first_name'] ?? '';

        $callback($chatId, $text, $username, $firstName, $msg);
    }

    private function sslVerify() {
        $v = strtolower((string)(getenv('TELEGRAM_SSL_VERIFY') ?: (defined('TELEGRAM_SSL_VERIFY') ? TELEGRAM_SSL_VERIFY : 'true')));
        return !in_array($v, ['0', 'false', 'off', 'no'], true);
    }

    private function resolveIp() {
        $ip = defined('TELEGRAM_RESOLVE_IP') ? TELEGRAM_RESOLVE_IP : (getenv('TELEGRAM_RESOLVE_IP') ?: '');
        return trim((string)$ip);
    }

    private function buildCurlOptions($url, $method) {
        $proxy = defined('TELEGRAM_PROXY') ? TELEGRAM_PROXY : getenv('TELEGRAM_PROXY');
        $verify = $this->sslVerify();
        $resolveIp = $this->resolveIp();
        $host = parse_url($url, PHP_URL_HOST) ?: 'api.telegram.org';
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_SSL_VERIFYPEER => $verify,
            CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
        ];
        if (!empty($proxy)) {
            $options[CURLOPT_PROXY] = $proxy;
        }
        if (!empty($resolveIp) && $host !== '') {
            $options[CURLOPT_RESOLVE] = ["{$host}:443:{$resolveIp}"];
        }
        if ($method === 'POST') {
            $options[CURLOPT_POST] = true;
        }
        return [$options, $proxy];
    }

    public function sendPhoto($chatId, $imagePath, $caption = '') {
        if (!is_readable($imagePath)) {
            return ['success' => false, 'error' => 'الصورة غير قابلة للقراءة'];
        }
        $url = $this->apiUrl . '/sendPhoto';
        $ch = curl_init();
        list($options) = $this->buildCurlOptions($url, 'POST');
        $options[CURLOPT_POSTFIELDS] = [
            'chat_id' => $chatId,
            'photo' => new CURLFile($imagePath),
            'caption' => $caption,
        ];
        curl_setopt_array($ch, $options);
        return $this->execCurl($ch);
    }

    public function sendDocument($chatId, $filePath, $caption = '', $parseMode = 'Markdown') {
        if (!is_readable($filePath)) {
            return ['success' => false, 'error' => 'الملف غير قابل للقراءة'];
        }
        $url = $this->apiUrl . '/sendDocument';
        $ch = curl_init();
        list($options) = $this->buildCurlOptions($url, 'POST');
        $options[CURLOPT_POSTFIELDS] = [
            'chat_id'  => $chatId,
            'document' => new CURLFile($filePath),
            'caption'  => $caption,
            'parse_mode' => $parseMode,
        ];
        curl_setopt_array($ch, $options);
        return $this->execCurl($ch);
    }

    public function callAPI($url, $data = [], $method = 'POST') {
        $ch = curl_init();
        list($options) = $this->buildCurlOptions($url, $method);

        if ($method === 'POST') {
            $options[CURLOPT_POSTFIELDS] = http_build_query($data);
        }

        curl_setopt_array($ch, $options);
        return $this->execCurl($ch);
    }

    private function execCurl($ch) {
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);

        if ($curlError) {
            return ['success' => false, 'error' => $curlError];
        }

        $decoded = json_decode($response, true);

        if ($httpCode === 200 && isset($decoded['ok']) && $decoded['ok'] === true) {
            return ['success' => true, 'data' => $decoded['result']];
        }

        $errorMsg = $decoded['description'] ?? 'خطأ غير معروف';
        return ['success' => false, 'error' => $errorMsg];
    }
}
