<?php
// pages/receipts/save_receipt.php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

checkPermission('receivables', 'allow_add');

// دالة التحقق من CSRF (إذا لم تكن موجودة في helpers.php)
if (!function_exists('verifyCSRFToken')) {
    function verifyCSRFToken($token) {
        if (!isset($_SESSION['csrf_token'])) {
            return false;
        }
        return hash_equals($_SESSION['csrf_token'], $token);
    }
}

// التحقق من CSRF
if (!isset($_POST['csrf_token']) || !verifyCSRFToken($_POST['csrf_token'])) {
    showMessage('danger', 'خطأ في التحقق من الأمان. الرجاء تحديث الصفحة والمحاولة مرة أخرى.');
    header('Location: receipts.php');
    exit;
}

$invoice_id = isset($_POST['invoice_id']) ? (int)$_POST['invoice_id'] : 0;
$amount = isset($_POST['amount']) ? (float)$_POST['amount'] : 0;
$receipt_method = isset($_POST['receipt_method']) ? trim($_POST['receipt_method']) : '';
$reference_number = isset($_POST['reference_number']) ? trim($_POST['reference_number']) : null;
$receipt_date = isset($_POST['receipt_date']) ? trim($_POST['receipt_date']) : '';
$notes = isset($_POST['notes']) ? trim($_POST['notes']) : null;

// التحقق من صحة البيانات
$errors = [];
if ($invoice_id <= 0) {
    $errors[] = 'معرف الفاتورة غير صالح';
}
if ($amount <= 0) {
    $errors[] = 'المبلغ يجب أن يكون أكبر من صفر';
}
if (empty($receipt_method)) {
    $errors[] = 'الرجاء اختيار طريقة السداد';
}
if (empty($receipt_date)) {
    $errors[] = 'الرجاء إدخال تاريخ القبض';
}

if (!empty($errors)) {
    showMessage('danger', implode('<br>', $errors));
    header('Location: add_receipt.php?invoice_id=' . $invoice_id);
    exit;
}

// التحقق من أن طريقة الدفع تتطلب رقم مرجع
if (in_array($receipt_method, ['CHEQUE', 'BANK_TRANSFER', 'INSURANCE']) && empty($reference_number)) {
    showMessage('danger', 'رقم المرجع مطلوب لطريقة السداد هذه');
    header('Location: add_receipt.php?invoice_id=' . $invoice_id);
    exit;
}

try {
    // بدء المعاملة
    $pdo->beginTransaction();
    
    // جلب بيانات الفاتورة مع قفل الصف
    $stmt = $pdo->prepare("SELECT * FROM invoices WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
    $stmt->execute([$invoice_id]);
    $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$invoice) {
        throw new Exception('الفاتورة غير موجودة');
    }
    
    // التحقق من حالة الفاتورة
    if ($invoice['status'] == 'CANCELLED') {
        throw new Exception('لا يمكن إضافة قبض لفاتورة ملغاة');
    }
    
    if ($invoice['status'] == 'PAID') {
        throw new Exception('الفاتورة مدفوعة بالكامل بالفعل');
    }
    
    // التحقق من أن المبلغ لا يتجاوز المتبقي
    if ($amount > $invoice['remaining_amount']) {
        throw new Exception('المبلغ المدخل (' . number_format($amount, 2) . ') أكبر من المبلغ المتبقي (' . number_format($invoice['remaining_amount'], 2) . ')');
    }
    
    // إدراج سجل القبض
    $stmt = $pdo->prepare("
        INSERT INTO receipts (invoice_id, amount, receipt_method, reference_number, receipt_date, notes, created_at, created_by)
        VALUES (?, ?, ?, ?, ?, ?, NOW(), ?)
    ");
    $stmt->execute([
        $invoice_id,
        $amount,
        $receipt_method,
        $reference_number,
        $receipt_date,
        $notes,
        $_SESSION['user_id']
    ]);
    
    $receipt_id = $pdo->lastInsertId();
    
    // حساب المبالغ الجديدة للفاتورة
    $new_paid_amount = $invoice['paid_amount'] + $amount;
    $new_remaining_amount = $invoice['total_amount'] - $new_paid_amount;
    
    // تحديد حالة الفاتورة الجديدة
    if ($new_remaining_amount <= 0) {
        $new_status = 'PAID';
    } else {
        $new_status = 'PARTIALLY_PAID';
    }
    
    // تحديث الفاتورة
    $stmt = $pdo->prepare("
        UPDATE invoices 
        SET paid_amount = ?, 
            remaining_amount = ?, 
            status = ?,
            updated_at = NOW()
        WHERE id = ?
    ");
    $stmt->execute([$new_paid_amount, $new_remaining_amount, $new_status, $invoice_id]);
    clampInvoiceAmounts($pdo, $invoice_id);
    
    // تأكيد المعاملة
    $pdo->commit();
    
    // رسالة نجاح
    $_SESSION['success_message'] = 'تم تسجيل القبض بنجاح. رقم الإيصال: RCP-' . str_pad($receipt_id, 6, '0', STR_PAD_LEFT);
    header('Location: ../invoices/view_invoice.php?id=' . $invoice_id);
    exit;
    
} catch (Exception $e) {
    // التراجع عن المعاملة في حالة الخطأ
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    
    error_log("Error saving receipt: " . $e->getMessage());
    showMessage('danger', 'حدث خطأ أثناء تسجيل القبض: ');
    header('Location: add_receipt.php?invoice_id=' . $invoice_id);
    exit;
}
?>