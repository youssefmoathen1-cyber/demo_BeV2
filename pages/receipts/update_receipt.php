<?php
// pages/receipts/update_receipt.php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

checkPermission('receivables', 'allow_edit');

// التحقق من CSRF
if (!isset($_POST['csrf_token']) || !verifyCSRFToken($_POST['csrf_token'])) {
    showMessage('danger', 'خطأ في التحقق من الأمان');
    header('Location: receipts.php');
    exit;
}

$receipt_id = isset($_POST['receipt_id']) ? (int)$_POST['receipt_id'] : 0;
$amount = isset($_POST['amount']) ? (float)$_POST['amount'] : 0;
$receipt_method = isset($_POST['receipt_method']) ? trim($_POST['receipt_method']) : '';
$reference_number = isset($_POST['reference_number']) ? trim($_POST['reference_number']) : null;
$receipt_date = isset($_POST['receipt_date']) ? trim($_POST['receipt_date']) : '';
$notes = isset($_POST['notes']) ? trim($_POST['notes']) : null;

if ($receipt_id <= 0) {
    showMessage('danger', 'معرف الإيصال غير صالح');
    header('Location: receipts.php');
    exit;
}

try {
    $pdo->beginTransaction();
    
    // جلب بيانات الإيصال القديم
    $stmt = $pdo->prepare("SELECT * FROM receipts WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
    $stmt->execute([$receipt_id]);
    $old_receipt = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$old_receipt) {
        throw new Exception('الإيصال غير موجود');
    }

    if (!canEditResource('receipt', $receipt_id)) {
        $pdo->rollBack();
        showMessage('danger', 'لا تملك صلاحية تعديل هذا الإيصال');
        header('Location: receipts.php');
        exit;
    }
    
    // جلب بيانات الفاتورة
    $stmt = $pdo->prepare("SELECT * FROM invoices WHERE id = ? FOR UPDATE");
    $stmt->execute([$old_receipt['invoice_id']]);
    $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
    
    // حساب المبالغ الجديدة للفاتورة
    $new_paid_amount = $invoice['paid_amount'] - $old_receipt['amount'] + $amount;
    $new_remaining_amount = $invoice['total_amount'] - $new_paid_amount;
    
    // تحديد حالة الفاتورة الجديدة
    if ($new_paid_amount <= 0) {
        $new_status = 'ISSUED';
    } elseif ($new_remaining_amount <= 0) {
        $new_status = 'PAID';
    } else {
        $new_status = 'PARTIALLY_PAID';
    }
    
    // تحديث الإيصال
    $stmt = $pdo->prepare("
        UPDATE receipts 
        SET amount = ?, receipt_method = ?, reference_number = ?, receipt_date = ?, notes = ?, updated_at = NOW()
        WHERE id = ?
    ");
    $stmt->execute([$amount, $receipt_method, $reference_number, $receipt_date, $notes, $receipt_id]);
    
    // تحديث الفاتورة
    $stmt = $pdo->prepare("
        UPDATE invoices 
        SET paid_amount = ?, remaining_amount = ?, status = ?, updated_at = NOW()
        WHERE id = ?
    ");
    $stmt->execute([$new_paid_amount, $new_remaining_amount, $new_status, $invoice['id']]);
    clampInvoiceAmounts($pdo, $invoice['id']);
    
    $pdo->commit();
    
    showMessage('success', 'تم تحديث الإيصال بنجاح');
    header('Location: view_receipt.php?id=' . $receipt_id);
    exit;
    
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Error updating receipt: " . $e->getMessage());
    showMessage('danger', 'حدث خطأ: ');
    header('Location: edit_receipt.php?id=' . $receipt_id);
    exit;
}
?>