<?php
/**
 * Run migration to add new modules to the modules table
 */
require_once __DIR__ . '/../config/config.php';

try {
    $sql = file_get_contents(__DIR__ . '/2026_06_04_add_modules.sql');
    $statements = array_filter(array_map('trim', explode(';', $sql)));
    
    $count = 0;
    foreach ($statements as $stmt) {
        if (!empty($stmt) && stripos($stmt, 'INSERT') === 0) {
            $pdo->exec($stmt);
            $count++;
        }
    }
    
    echo "Migration completed. $count statements executed.\n";
    
    // Verify
    $modules = $pdo->query("SELECT id, module_key, module_name_ar, is_active FROM modules WHERE module_key IN ('shifts', '*../ai_reminder/index.php', '*../patient_portal/dashboard.php', '*../online_booking/index.php')")->fetchAll(PDO::FETCH_ASSOC);
    
    echo "\nModules added/verified:\n";
    foreach ($modules as $m) {
        $url = (strpos($m['module_key'], '*') === 0) ? substr($m['module_key'], 1) : '../' . $m['module_key'] . '/' . $m['module_key'] . '.php';
        echo "  - {$m['module_name_ar']} (id={$m['id']}) → {$url}\n";
    }
    
    // Check role_permissions
    $perms = $pdo->query("
        SELECT m.module_name_ar, rp.role_id, rp.allow_view 
        FROM role_permissions rp 
        JOIN modules m ON rp.module_id = m.id 
        WHERE m.module_key IN ('shifts', '*../ai_reminder/index.php', '*../patient_portal/dashboard.php', '*../online_booking/index.php')
        AND rp.role_id = 1
    ")->fetchAll(PDO::FETCH_ASSOC);
    
    echo "\nSuper admin permissions:\n";
    foreach ($perms as $p) {
        echo "  - {$p['module_name_ar']}: allow_view={$p['allow_view']}\n";
    }
    
} catch (Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
