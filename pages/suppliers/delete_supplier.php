<?php
/**
 * حذف مورد (حذف ناعم) - ClinicFlow System
 * الإصدار: 2.1.0
 * آخر تحديث: 2026-03-26
 */

// ==================== إعدادات الصفحة الأساسية ====================
require_once '../../config/config.php';

// التحقق من صلاحية الحذف
checkPermission('suppliers', 'allow_delete');

// تعيين رأس JSON
header('Content-Type: application/json');

$response = ['success' => false, 'message' => ''];

// التحقق من طريقة الطلب
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $response['message'] = 'طريقة طلب غير صالحة';
    echo json_encode($response);
    exit;
}

// الحصول على معرف المورد
$supplier_id = isset($_POST['id']) ? (int)$_POST['id'] : 0;

if ($supplier_id <= 0) {
    $response['message'] = 'معرف مورد غير صالح';
    echo json_encode($response);
    exit;
}

try {
    // جلب معلومات المورد
    $stmt = $pdo->prepare("
        SELECT supplier_code, supplier_name_ar 
        FROM suppliers 
        WHERE id = ? AND deleted_at IS NULL
    ");
    $stmt->execute([$supplier_id]);
    $supplier = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$supplier) {
        $response['message'] = 'المورد غير موجود';
        echo json_encode($response);
        exit;
    }
    
    // التحقق من وجود فواتير مرتبطة بالمورد
    $stmt = $pdo->prepare("
        SELECT COUNT(*) as count 
        FROM supplier_invoices 
        WHERE supplier_id = ? AND deleted_at IS NULL
    ");
    $stmt->execute([$supplier_id]);
    $invoices_count = $stmt->fetchColumn();
    
    if ($invoices_count > 0) {
        $response['message'] = 'لا يمكن حذف المورد لأن لديه ' . $invoices_count . ' فواتير مرتبطة. قم بحذف الفواتير أولاً.';
        echo json_encode($response);
        exit;
    }
    
    // حذف ناعم للمورد
    $stmt = $pdo->prepare("
        UPDATE suppliers 
        SET deleted_at = NOW(), 
            deleted_by = ? 
        WHERE id = ?
    ");
    $stmt->execute([$_SESSION['user_id'], $supplier_id]);
    
    // تسجيل في سجل التدقيق
    if (function_exists('logAudit')) {
        logAudit($pdo, 'DELETE', 'suppliers', $supplier_id, null, [
            'supplier_code' => $supplier['supplier_code'],
            'supplier_name' => $supplier['supplier_name_ar']
        ]);
    }
    
    $response['success'] = true;
    $response['message'] = 'تم حذف المورد بنجاح';
    
} catch (PDOException $e) {
    error_log("خطأ في حذف المورد: " . $e->getMessage());
    $response['message'] = 'حدث خطأ في قاعدة البيانات';
}

echo json_encode($response);
?>