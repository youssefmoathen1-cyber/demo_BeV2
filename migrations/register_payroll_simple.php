<?php
/**
 * سكريبت تسجيل وحدة الرواتب - نسخة مبسطة
 * التاريخ: 2026-06-02
 */

// Suppress output buffering from config.php
ob_start();

// Database configuration
$db_host = 'localhost';
$db_user = 'root';
$db_pass = '';
$db_name = 'MMC_DB';

try {
    // Connect to database
    $pdo = new PDO(
        "mysql:host={$db_host};dbname={$db_name}",
        $db_user,
        $db_pass,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
    
    $pdo->exec("SET NAMES utf8mb4");
    
    echo "[✓] Database connection successful\n";
    
    $pdo->beginTransaction();
    
    // 1. Register Payroll Module
    echo "\n[1] Registering Payroll Module...\n";
    
    $moduleKey = 'payroll';
    $moduleName = 'إدارة الرواتب والأجور';
    $moduleIcon = 'bi-calculator-lg';
    $moduleRoute = '/pages/payroll/index.php';
    
    // Check if module exists
    $stmt = $pdo->prepare("SELECT id FROM modules WHERE module_key = ?");
    $stmt->execute([$moduleKey]);
    $existingModule = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($existingModule) {
        $module_id = $existingModule['id'];
        echo "  [~] Module already exists (ID: {$module_id})\n";
    } else {
        // Add new module
        $stmt = $pdo->prepare("
            INSERT INTO modules (module_key, module_name, module_name_ar, icon, route, is_active, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, 1, NOW(), NOW())
        ");
        $stmt->execute([$moduleKey, 'Payroll', $moduleName, $moduleIcon, $moduleRoute]);
        $module_id = $pdo->lastInsertId();
        echo "  [✓] Module added successfully (ID: {$module_id})\n";
    }
    
    // 2. Get admin and accountant users
    echo "\n[2] Fetching Admin/Accountant Users...\n";
    
    $stmt = $pdo->prepare("
        SELECT u.id, u.full_name, r.role_key 
        FROM users u 
        LEFT JOIN roles r ON u.role_id = r.id
        WHERE (r.role_key IN ('admin', 'ADMIN') OR r.role_key IN ('accountant', 'ACCOUNTANT'))
        AND u.is_active = 1
    ");
    $stmt->execute();
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    echo "  [✓] Found " . count($users) . " users\n";
    
    // 3. Grant permissions
    echo "\n[3] Granting Permissions...\n";
    
    $grantedCount = 0;
    foreach ($users as $user) {
        $userId = $user['id'];
        $userName = $user['full_name'];
        $roleKey = $user['role_key'];
        
        // Check if permission already exists
        $stmt = $pdo->prepare("
            SELECT id FROM user_permissions 
            WHERE user_id = ? AND module_id = ?
        ");
        $stmt->execute([$userId, $module_id]);
        $existingPerm = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$existingPerm) {
            // Determine delete permission (admin=1, accountant=0)
            $canDelete = (strpos(strtolower($roleKey), 'admin') !== false) ? 1 : 0;
            
            // Insert permissions
            $stmt = $pdo->prepare("
                INSERT INTO user_permissions 
                (user_id, module_id, allow_view, allow_add, allow_edit, allow_delete, 
                 allow_export, allow_print, statistics, manage, cancel, allow_approve, allow_verify, is_active, created_at)
                VALUES (?, ?, 1, 1, 1, ?, 1, 1, 1, 1, 1, 1, 1, 1, NOW())
            ");
            $stmt->execute([$userId, $module_id, $canDelete]);
            $grantedCount++;
            echo "  [✓] User: {$userName} (ID: {$userId}, Role: {$roleKey}) - Delete Permission: " . ($canDelete ? "Yes" : "No") . "\n";
        } else {
            echo "  [~] User: {$userName} (ID: {$userId}) - Already has permissions\n";
        }
    }
    
    $pdo->commit();
    
    echo "\n" . str_repeat("=", 60) . "\n";
    echo "✨ SUCCESS: Payroll module registered successfully!\n";
    echo "   Module ID: {$module_id}\n";
    echo "   Users granted permissions: {$grantedCount}\n";
    echo "   Module URL: {$moduleRoute}\n";
    echo str_repeat("=", 60) . "\n";
    
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo "❌ Database Error: " . $e->getMessage() . "\n";
    exit(1);
} catch (Exception $e) {
    if (isset($pdo) && isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    echo "❌ Error: " . $e->getMessage() . "\n";
    exit(1);
}

ob_end_clean();
?>
