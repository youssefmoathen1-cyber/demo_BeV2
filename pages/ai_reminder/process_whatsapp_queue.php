<?php
/**
 * WhatsApp Queue Processor - Run via cron every minute
 * Processes pending WhatsApp messages from the queue
 */
require_once __DIR__ . '/../../config/env.php';

$dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
];

try {
    $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
} catch (PDOException $e) {
    error_log("WhatsApp Queue Processor DB Error: " . $e->getMessage());
    exit(1);
}

require_once __DIR__ . '/../../includes/whatsapp_notifier.php';

// Process pending messages (max 20 per run to avoid timeout)
$result = sendPendingWhatsApp($pdo, 20);

if ($result['sent'] > 0 || $result['failed'] > 0) {
    error_log("WhatsApp Queue: Sent={$result['sent']}, Failed={$result['failed']}");
}