<?php
/**
 * Run migration to create visit_invoice_reminders table
 * Used by the daily reminder script to track completed visits without invoices
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$_SESSION['user_id'] = 1;
$_SESSION['role_key'] = 'SUPER_ADMIN';
require_once __DIR__ . '/../config/config.php';

try {
    $sql = "
        CREATE TABLE IF NOT EXISTS `visit_invoice_reminders` (
            `id` int AUTO_INCREMENT PRIMARY KEY,
            `visit_id` int NOT NULL,
            `visit_number` varchar(100) NOT NULL,
            `patient_name` varchar(200) NOT NULL,
            `last_reminded_at` timestamp NULL,
            `reminder_count` int DEFAULT 0,
            `is_resolved` tinyint(1) DEFAULT 0,
            `resolved_at` timestamp NULL,
            `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
            `updated_at` timestamp ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `idx_visit` (`visit_id`),
            KEY `idx_resolved` (`is_resolved`),
            KEY `idx_last_reminded` (`last_reminded_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ";
    $pdo->exec($sql);
    echo "Migration completed: visit_invoice_reminders table created.\n";
} catch (Exception $e) {
    echo "Migration error: " . $e->getMessage() . "\n";
}
