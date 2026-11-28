<?php
// pages/receipts/delete_receipt.php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

checkPermission('receivables', 'allow_delete');

// التحقق من CSRF
if (!isset($_GET['csrf_token']) || !verifyCSRFToken($_GET['csrf_token'])) {
    showMessage('danger', 'خطأ في التحقق من الأمان. الرجاء المحاولة مرة أخرى.');
    header('Location: receipts.php');
    exit;
}

$receipt_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($receipt_id <= 0) {
    showMessage('danger', 'معرف الإيصال غير صالح');
    header('Location: receipts.php');
    exit;
}

try {
    // بدء المعاملة
    $pdo->beginTransaction();
    
    // جلب بيانات الإيصال والفاتورة المرتبطة
    $stmt = $pdo->prepare("
        SELECT r.*, i.id as invoice_id, i.paid_amount, i.total_amount, i.status
        FROM receipts r
        LEFT JOIN invoices i ON r.invoice_id = i.id
        WHERE r.id = ? AND r.deleted_at IS NULL
        FOR UPDATE
    ");
    $stmt->execute([$receipt_id]);
    $receipt = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$receipt) {
        throw new Exception('الإيصال غير موجود');
    }

    if (!canDeleteResource('receipt', $receipt_id)) {
        $pdo->rollBack();
        showMessage('danger', 'لا تملك صلاحية حذف هذا الإيصال');
        header('Location: receipts.php');
        exit;
    }
    
    // التحقق من أن الفاتورة غير ملغاة
    if ($receipt['status'] == 'CANCELLED') {
        throw new Exception('لا يمكن حذف إيصال لفاتورة ملغاة');
    }
    
    // حساب المبالغ الجديدة للفاتورة
    $new_paid_amount = $receipt['paid_amount'] - $receipt['amount'];
    $new_remaining_amount = $receipt['total_amount'] - $new_paid_amount;
    
    // تحديد حالة الفاتورة الجديدة
    if ($new_paid_amount <= 0) {
        $new_status = 'ISSUED';
    } elseif ($new_remaining_amount <= 0) {
        $new_status = 'PAID';
    } else {
        $new_status = 'PARTIALLY_PAID';
    }
    
    // حذف الإيصال (soft delete)
    $stmt = $pdo->prepare("UPDATE receipts SET deleted_at = NOW() WHERE id = ?");
    $stmt->execute([$receipt_id]);
    
    // تحديث الفاتورة
    $stmt = $pdo->prepare("
        UPDATE invoices 
        SET paid_amount = ?, 
            remaining_amount = ?, 
            status = ?,
            updated_at = NOW()
        WHERE id = ?
    ");
    $stmt->execute([$new_paid_amount, $new_remaining_amount, $new_status, $receipt['invoice_id']]);
    clampInvoiceAmounts($pdo, $receipt['invoice_id']);
    
    // حذف القيود المحاسبية المرتبطة (اختياري حسب نظامك)
    $stmt = $pdo->prepare("DELETE FROM accounting_entries WHERE reference_type = 'RECEIPT' AND reference_id = ?");
    $stmt->execute([$receipt_id]);
    
    // تأكيد المعاملة
    $pdo->commit();
    
    showMessage('success', 'تم حذف الإيصال بنجاح');
    header('Location: receipts.php');
    exit;
    
} catch (Exception $e) {
    // التراجع عن المعاملة في حالة الخطأ
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    
    error_log("Error deleting receipt: " . $e->getMessage());
    showMessage('danger', 'حدث خطأ أثناء حذف الإيصال: ');
    header('Location: receipts.php');
    exit;
}
?>