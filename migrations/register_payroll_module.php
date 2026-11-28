<?php
/**
 * سكريبت تسجيل وحدة الرواتب في النظام
 * التاريخ: 2026-06-02
 */

set_time_limit(0);
error_reporting(E_ALL);
ini_set('display_errors', '1');

require_once dirname(__DIR__) . '/config/config.php';

// Output to browser/console
ob_start();
echo "[Script Started]\n";
flush();

try {
    $pdo->beginTransaction();
    
    // 1. إضافة وحدة الرواتب
    echo "[1] Adding Payroll Module...\n";
    flush();
    
    $moduleKey = 'payroll';
    $moduleName = 'إدارة الرواتب والأجور';
    $moduleIcon = 'bi-calculator-lg';
    $moduleRoute = '/pages/payroll/index.php';
    
    $checkModuleStmt = $pdo->prepare("SELECT id FROM modules WHERE module_key = ?");
    $checkModuleStmt->execute([$moduleKey]);
    $existingModule = $checkModuleStmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$existingModule) {
        $addModuleStmt = $pdo->prepare("
            INSERT INTO modules (module_key, module_name, module_name_ar, icon, route, is_active, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, 1, NOW(), NOW())
        ");
        $addModuleStmt->execute([$moduleKey, 'Payroll', $moduleName, $moduleIcon, $moduleRoute]);
        $module_id = $pdo->lastInsertId();
        echo "[✓] Payroll module added with ID: {$module_id}\n";
    } else {
        $module_id = $existingModule['id'];
        echo "[✓] Payroll module already exists with ID: {$module_id}\n";
    }
    flush();
    
    // 2. الحصول على المستخدمين من نوع Admin و Accountant
    echo "[2] Fetching Admin/Accountant users...\n";
    flush();
    
    $adminStmt = $pdo->prepare("
        SELECT u.id, r.role_key 
        FROM users u 
        LEFT JOIN roles r ON u.role_id = r.id
        WHERE r.role_key IN ('admin', 'ADMIN', 'accountant', 'ACCOUNTANT') 
        AND u.is_active = 1
    ");
    $adminStmt->execute();
    $admins = $adminStmt->fetchAll(PDO::FETCH_ASSOC);
    
    echo "[✓] Found " . count($admins) . " admin/accountant users\n";
    flush();
    
    // 3. منح الصلاحيات للمديرين والمحاسبين
    echo "[3] Granting permissions...\n";
    flush();
    
    $grantedCount = 0;
    foreach ($admins as $admin) {
        $userId = $admin['id'];
        $roleKey = $admin['role_key'];
        
        // التحقق من وجود صلاحيات موجودة
        $checkPermStmt = $pdo->prepare("
            SELECT id FROM user_permissions 
            WHERE user_id = ? AND module_id = ?
        ");
        $checkPermStmt->execute([$userId, $module_id]);
        $existingPerm = $checkPermStmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$existingPerm) {
            // جميع الصلاحيات للمديرين والمحاسبين
            $insertPermStmt = $pdo->prepare("
                INSERT INTO user_permissions 
                (user_id, module_id, allow_view, allow_add, allow_edit, allow_delete, 
                 allow_export, allow_print, statistics, manage, cancel, allow_approve, allow_verify, is_active, created_at)
                VALUES (?, ?, 1, 1, 1, ?, 1, 1, 1, 1, 1, 1, 1, 1, NOW())
            ");
            
            // قيمة allow_delete: 1 للـ admin، 0 للـ accountant
            $canDelete = (strpos(strtolower($roleKey), 'admin') !== false) ? 1 : 0;
            
            $insertPermStmt->execute([$userId, $module_id, $canDelete]);
            $grantedCount++;
            echo "  [✓] User #{$userId} ({$roleKey}) granted permissions\n";
        } else {
            echo "  [~] User #{$userId} already has permissions\n";
        }
        flush();
    }
    
    $pdo->commit();
    
    echo "[✓] Successfully registered payroll module!\n";
    echo "[Summary] Total users granted permissions: {$grantedCount}\n";
    flush();
    
} catch (PDOException $e) {
    $pdo->rollBack();
    echo "[✗] Database error: " . $e->getMessage() . "\n";
    flush();
    exit(1);
} catch (Exception $e) {
    $pdo->rollBack();
    echo "[✗] Error: " . $e->getMessage() . "\n";
    flush();
    exit(1);
}

$output = ob_get_clean();
echo $output;
?>
