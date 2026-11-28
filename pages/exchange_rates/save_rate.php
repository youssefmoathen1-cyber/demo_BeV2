<?php
/**
 * حفظ سعر الصرف (إضافة / تعديل)
 */

define('ACCESS_ALLOWED', true);

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

header('Content-Type: application/json');

// التحقق من طريقة الطلب
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'طريقة الطلب غير مسموح بها']);
    exit;
}

// التحقق من CSRF
if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
    echo json_encode(['success' => false, 'message' => 'طلب غير صالح. يرجى تحديث الصفحة']);
    exit;
}

$action = isset($_POST['action']) ? $_POST['action'] : 'save';
$rate_id = isset($_POST['rate_id']) ? (int)$_POST['rate_id'] : 0;

// التحقق من الصلاحية
if ($action === 'toggle') {
    if (!canEdit('exchange_rates')) {
        echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية التعديل']);
        exit;
    }
} elseif ($action === 'delete') {
    if (!canDelete('exchange_rates')) {
        echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية الحذف']);
        exit;
    }
} else {
    $needed = $rate_id > 0 ? 'allow_edit' : 'allow_add';
    if (!hasPermission('exchange_rates', $needed)) {
        echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية تنفيذ هذا الإجراء']);
        exit;
    }
}
$base_currency = isset($_POST['base_currency']) ? strtoupper(trim($_POST['base_currency'])) : '';
$target_currency = isset($_POST['target_currency']) ? strtoupper(trim($_POST['target_currency'])) : '';
$exchange_rate = isset($_POST['exchange_rate']) ? (float)$_POST['exchange_rate'] : 0;
$effective_date = isset($_POST['effective_date']) ? $_POST['effective_date'] : date('Y-m-d');
$is_active = isset($_POST['is_active']) ? 1 : 0;

// التحقق من صحة البيانات
if ($action === 'save') {
    if (empty($base_currency) || empty($target_currency)) {
        echo json_encode(['success' => false, 'message' => 'يرجى اختيار العملات']);
        exit;
    }

    if ($base_currency === $target_currency) {
        echo json_encode(['success' => false, 'message' => 'لا يمكن إضافة سعر صرف لنفس العملة']);
        exit;
    }

    if ($exchange_rate <= 0) {
        echo json_encode(['success' => false, 'message' => 'يرجى إدخال سعر صرف صحيح أكبر من صفر']);
        exit;
    }
}

try {
    if ($action === 'toggle') {
        // تبديل الحالة
        $rate_id = isset($_POST['rate_id']) ? (int)$_POST['rate_id'] : 0;
        $is_active = isset($_POST['is_active']) ? (int)$_POST['is_active'] : 0;
        
        if ($rate_id <= 0) {
            echo json_encode(['success' => false, 'message' => 'معرف غير صحيح']);
            exit;
        }
        
        $stmt = $pdo->prepare("UPDATE exchange_rates SET is_active = ?, updated_at = NOW() WHERE id = ?");
        $stmt->execute([$is_active, $rate_id]);
        
        echo json_encode(['success' => true, 'message' => 'تم ' . ($is_active ? 'تفعيل' : 'تعطيل') . ' سعر الصرف بنجاح']);
        
    } elseif ($action !== 'delete' && $rate_id > 0) {
        // تعديل
        $stmt = $pdo->prepare("UPDATE exchange_rates SET exchange_rate = ?, effective_date = ?, is_active = ?, updated_at = NOW() WHERE id = ?");
        $stmt->execute([$exchange_rate, $effective_date, $is_active, $rate_id]);
        
        echo json_encode(['success' => true, 'message' => 'تم تحديث سعر الصرف بنجاح']);
        
    } elseif ($action === 'delete') {
        // حذف ناعم (soft delete)
        if ($rate_id <= 0) {
            echo json_encode(['success' => false, 'message' => 'معرف غير صحيح']);
            exit;
        }
        $stmt = $pdo->prepare("UPDATE exchange_rates SET deleted_at = NOW(), updated_at = NOW() WHERE id = ?");
        $stmt->execute([$rate_id]);
        
        echo json_encode(['success' => true, 'message' => 'تم حذف سعر الصرف بنجاح']);
        
    } else {
        // إضافة جديدة - التحقق من عدم وجود نفس الزوج
        $stmt = $pdo->prepare("SELECT id FROM exchange_rates WHERE base_currency = ? AND target_currency = ?");
        $stmt->execute([$base_currency, $target_currency]);
        if ($stmt->fetch()) {
            echo json_encode(['success' => false, 'message' => 'سعر الصرف موجود مسبقاً']);
            exit;
        }
        
        $stmt = $pdo->prepare("INSERT INTO exchange_rates (base_currency, target_currency, exchange_rate, effective_date, is_active, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())");
        $stmt->execute([$base_currency, $target_currency, $exchange_rate, $effective_date, $is_active, $_SESSION['user_id']]);
        
        echo json_encode(['success' => true, 'message' => 'تم إضافة سعر الصرف بنجاح']);
    }
    
} catch (PDOException $e) {
    error_log("Error saving exchange rate: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'حدث خطأ في حفظ البيانات: ']);
}
?>