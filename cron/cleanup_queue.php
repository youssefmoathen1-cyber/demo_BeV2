<?php
/**
 * Queue Cleanup Script
 * Run daily via cron to delete queue entries older than 3 days.
 * 
 * Cron: 0 3 * * * php /path/to/cron/cleanup_queue.php
 */

// Bootstrap with full path
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../core/autoload.php';
require_once __DIR__ . '/../core/Database.php';

$db = Database::getInstance();

try {
    $deleted = $db->execute(
        "DELETE FROM Queue WHERE EntryTime < DATE_SUB(NOW(), INTERVAL 3 DAY)"
    );
    
    // Also clean up old queue entries that are finished
    $deletedFinished = $db->execute(
        "DELETE FROM Queue WHERE Status = 'منتهي' AND EntryTime < DATE_SUB(NOW(), INTERVAL 3 DAY)"
    );

    echo date('Y-m-d H:i:s') . " - Cleanup: {$deleted} queue entries deleted (including {$deletedFinished} finished).\n";
} catch (Exception $e) {
    echo date('Y-m-d H:i:s') . " - ERROR: " . $e->getMessage() . "\n";
}
