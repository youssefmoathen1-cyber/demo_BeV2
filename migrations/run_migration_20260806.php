<?php
// Migration: Add cancellation tracking fields to patient_credits
// Run this file once via browser, then DELETE it immediately after!
// URL: https://mmc.free.je/y/migrations/run_migration_20260806.php

require_once __DIR__ . '/../config/config.php';

header('Content-Type: text/html; charset=utf-8');
echo '<h2>Migration 2026-08-06: patient_credits cancellation fields</h2>';
echo '<pre>';

try {
    $pdo = new PDO(
        "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET,
        DB_USER,
        DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    $columns = $pdo->query("SHOW COLUMNS FROM `patient_credits`")->fetchAll(PDO::FETCH_COLUMN);

    $sqls = [];

    if (!in_array('cancellation_reason', $columns)) {
        $sqls[] = "ALTER TABLE `patient_credits` ADD COLUMN `cancellation_reason` varchar(500) DEFAULT NULL COMMENT 'سبب الإلغاء' AFTER `remaining_usd`";
    } else {
        echo "✓ Column `cancellation_reason` already exists\n";
    }

    if (!in_array('cancelled_by', $columns)) {
        $sqls[] = "ALTER TABLE `patient_credits` ADD COLUMN `cancelled_by` int(11) DEFAULT NULL COMMENT 'معرف المستخدم الذي ألغى' AFTER `cancellation_reason`";
    } else {
        echo "✓ Column `cancelled_by` already exists\n";
    }

    if (!in_array('cancelled_at', $columns)) {
        $sqls[] = "ALTER TABLE `patient_credits` ADD COLUMN `cancelled_at` timestamp NULL DEFAULT NULL COMMENT 'تاريخ الإلغاء' AFTER `cancelled_by`";
    } else {
        echo "✓ Column `cancelled_at` already exists\n";
    }

    $indexes = $pdo->query("SHOW INDEX FROM `patient_credits` WHERE Key_name = 'idx_patient_credits_cancelled_by'")->fetchAll();
    if (empty($indexes)) {
        $sqls[] = "ALTER TABLE `patient_credits` ADD INDEX `idx_patient_credits_cancelled_by` (`cancelled_by`)";
    } else {
        echo "✓ Index `idx_patient_credits_cancelled_by` already exists\n";
    }

    $indexes = $pdo->query("SHOW INDEX FROM `patient_credits` WHERE Key_name = 'idx_patient_credits_cancelled_at'")->fetchAll();
    if (empty($indexes)) {
        $sqls[] = "ALTER TABLE `patient_credits` ADD INDEX `idx_patient_credits_cancelled_at` (`cancelled_at`)";
    } else {
        echo "✓ Index `idx_patient_credits_cancelled_at` already exists\n";
    }

    if (empty($sqls)) {
        echo "\n✅ All columns and indexes already exist. Migration already applied.\n";
    } else {
        foreach ($sqls as $sql) {
            echo "Executing: $sql\n";
            $pdo->exec($sql);
            echo "✓ Done\n";
        }
        echo "\n✅ Migration completed successfully!\n";
    }

} catch (Exception $e) {
    echo "❌ Error: " . $e->getMessage() . "\n";
}

echo '</pre>';
echo '<p><strong>⚠️ Delete this file after running it for security!</strong></p>';