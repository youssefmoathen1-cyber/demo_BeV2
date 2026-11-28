<?php
define('APP_ROOT', dirname(__DIR__, 2));
require_once APP_ROOT . '/config/env.php';

$config = require __DIR__ . '/config.php';
$expectedSecret = $config['webhook']['secret'];

$receivedSecret = $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '';
if ($expectedSecret === '' || $receivedSecret === '' || !hash_equals($expectedSecret, $receivedSecret)) {
    http_response_code(403);
    file_put_contents(__DIR__ . '/webhook_log.txt', '[' . date('Y-m-d H:i:s') . "] Forbidden webhook request (missing or invalid secret)\n", FILE_APPEND);
    exit;
}

$dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
];
try {
    $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
} catch (PDOException $e) {
    http_response_code(500);
    file_put_contents(__DIR__ . '/webhook_errors.log', '[' . date('Y-m-d H:i:s') . '] DB Error: ' . $e->getMessage() . PHP_EOL, FILE_APPEND);
    exit;
}

$botToken = $config['messaging']['telegram']['token'];

require_once __DIR__ . '/bot_functions.php';
require_once __DIR__ . '/booking.php';

$input = file_get_contents('php://input');
$update = json_decode($input, true);

if (!$update) {
    http_response_code(200);
    exit;
}

processUpdate($pdo, $update);

http_response_code(200);
