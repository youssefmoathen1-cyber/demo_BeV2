<?php
define('ACCESS_ALLOWED', true);
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../config/config.php';

$dbOk = false;
try {
    $pdo = getDbConnection();
    $pdo->query('SELECT 1');
    $dbOk = true;
} catch (Exception $e) {
}

http_response_code(200);
echo json_encode([
    'status' => 'OK',
    'timestamp' => date('Y-m-d H:i:s'),
    'php_version' => PHP_VERSION,
    'database' => $dbOk ? 'connected' : 'disconnected',
    'assistant' => defined('LLM_API_KEY') && !empty(LLM_API_KEY) ? 'configured' : 'missing_api_key',
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
