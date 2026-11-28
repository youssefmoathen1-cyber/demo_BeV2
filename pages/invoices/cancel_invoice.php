<?php
// pages/invoices/cancel_invoice.php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

// التحقق من الصلاحية
if (!hasPermission('invoices', 'cancel')) {
    jsonResponse(['success' => false, 'message' => 'ليس لديك صلاحية لإلغاء الفواتير'], 403);
}

// التحقق من CSRF
if (!isset($_POST['csrf_token']) || !validateCSRFToken($_POST['csrf_token'])) {
    jsonResponse(['success' => false, 'message' => 'طلب غير صالح'], 400);
}

$invoice_id = isset($_POST['invoice_id']) ? (int)$_POST['invoice_id'] : 0;
$cancellation_reason = cleanInput($_POST['cancellation_reason'] ?? '');

if ($invoice_id <= 0) {
    jsonResponse(['success' => false, 'message' => 'معرف الفاتورة غير صالح'], 400);
}

// الصلاحيات المتقدمة: مالك الفاتورة أو دور معفى فقط
if (!canCancelResource('invoice', $invoice_id)) {
    jsonResponse(['success' => false, 'message' => 'لا تملك صلاحية إلغاء هذه الفاتورة — تخصّ لطبيبها أو منشئها'], 403);
}

if (empty($cancellation_reason)) {
    jsonResponse(['success' => false, 'message' => 'الرجاء إدخال سبب الإلغاء'], 400);
}

try {
    // التحقق من وجود الفاتورة
    $stmt = $pdo->prepare("SELECT invoice_number, status, paid_amount, patient_id, currency FROM invoices WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$invoice_id]);
    $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$invoice) {
        jsonResponse(['success' => false, 'message' => 'الفاتورة غير موجودة'], 404);
    }
    
    // Admin مسموح له إلغاء الفاتورة المسددة بالكامل (مع تحويل المدفوع لدفعة تحت الحساب)
    if ($invoice['status'] == 'PAID' && !isAdminUser()) {
        jsonResponse(['success' => false, 'message' => 'لا يمكن إلغاء فاتورة مدفوعة بالكامل'], 400);
    }

    if ($invoice['status'] == 'CANCELLED') {
        jsonResponse(['success' => false, 'message' => 'الفاتورة ملغاة بالفعل'], 400);
    }

    // جلب اسم المستخدم أو الموظف المرتبط (الاسم الثلاثي)
    $userStmt = $pdo->prepare("
        SELECT COALESCE(
            CONCAT_WS(' ', e.first_name, NULLIF(e.father_name,''), e.last_name), 
            u.full_name, u.username
        ) as display_name 
        FROM users u 
        LEFT JOIN employees e ON u.employee_id = e.id 
        WHERE u.id = ?
    ");
    $userStmt->execute([$_SESSION['user_id']]);
    $user = $userStmt->fetch(PDO::FETCH_ASSOC);
    $userName = $user['display_name'] ?? 'مستخدم غير معروف';

    // تحويل المدفوع إلى دفعة تحت الحساب عند وجود مبالغ مسددة
    $paidAmount = (float)$invoice['paid_amount'];
    $advanceReceiptNumber = null;
    $advanceNumber = null;
    $batch_id = null;
    if ($paidAmount > 0) {
        // توليد الأرقام خارج المعاملة (generateInvoiceNumber ينفذ DDL)
        $advanceReceiptNumber = generateInvoiceNumber($pdo, 'receipts', 'RCP');
        $advanceNumber = generateInvoiceNumber($pdo, 'receipts', 'ADV');
        $batch_id = generateBatchId();
    }

    // بدء المعاملة
    $pdo->beginTransaction();

    // تحديث حالة الفاتورة وتصفير المدفوع/المتبقي (الفاتورة الملغاة لا تُحتسب في المحصل أو المستحق)
    $stmt = $pdo->prepare("
        UPDATE invoices 
        SET status = 'CANCELLED', 
            paid_amount = 0,
            remaining_amount = 0,
            notes = CONCAT(IFNULL(notes, ''), '\n\n[تم الإلغاء في ', NOW(), ' بواسطة: ', ?, '] سبب الإلغاء: ', ?),
            updated_at = NOW(),
            updated_by = ?
        WHERE id = ?
    ");
    $stmt->execute([$userName, $cancellation_reason, $_SESSION['user_id'], $invoice_id]);
    
    // إلغاء المقبوضات المرتبطة (تحديث حالتها)
    $stmt = $pdo->prepare("
        UPDATE receivables 
        SET status = 'CANCELLED', 
            notes = CONCAT(IFNULL(notes, ''), '\nتم الإلغاء بسبب إلغاء الفاتورة: ', ?),
            updated_at = NOW(),
            updated_by = ?
        WHERE invoice_id = ? AND status = 'COMPLETED'
    ");
    $stmt->execute([$cancellation_reason, $_SESSION['user_id'], $invoice_id]);

    // تحويل المبلغ المسدد إلى دفعة تحت الحساب (رصيد دائن) للمريض
    $convertedUsd = 0;
    if ($paidAmount > 0 && $advanceReceiptNumber !== null) {
        // إجمالي ما دفعته فعلياً بالدولار من سندات القبض المسددة للفاتورة (قبل إلغائها)
        $usdStmt = $pdo->prepare("SELECT COALESCE(SUM(amount_in_usd), 0) FROM receivables WHERE invoice_id = ? AND status = 'COMPLETED' AND amount_in_usd > 0");
        $usdStmt->execute([$invoice_id]);
        $convertedUsd = (float)$usdStmt->fetchColumn();
        if ($convertedUsd <= 0) {
            $convertedUsd = $paidAmount; // احتياطي: استخدم المبلغ الاسمي
        }

        $invCurrency = strtoupper(trim($invoice['currency'] ?? 'USD')) ?: 'USD';
        $convRate = ($paidAmount > 0 && abs($paidAmount - $convertedUsd) > 0.001) ? ($convertedUsd / $paidAmount) : 1;

        // سند قبض جديد بنوع ADVANCE يمثل الدفعة تحت الحساب
        $stmt = $pdo->prepare("
            INSERT INTO receivables (receipt_number, batch_id, advance_number, patient_id, invoice_currency, amount_paid, paid_currency, exchange_rate, amount_in_usd, payment_date, method_id, notes, status, transaction_type, created_by, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), 1, ?, 'COMPLETED', 'ADVANCE', ?, NOW())
        ");
        $stmt->execute([
            $advanceReceiptNumber,
            $batch_id,
            $advanceNumber,
            (int)$invoice['patient_id'],
            $invCurrency,
            $paidAmount,
            $invCurrency,
            $convRate,
            $convertedUsd,
            'تحويل مدفوعات الفاتورة الملغاة ' . $invoice['invoice_number'] . ' إلى دفعة تحت الحساب — سبب الإلغاء: ' . $cancellation_reason,
            $_SESSION['user_id']
        ]);
        $newReceiptId = (int)$pdo->lastInsertId();

        // تسجيل الرصيد تحت حساب المريض
        $stmt = $pdo->prepare("
            INSERT INTO patient_credits (patient_id, credit_usd, original_currency, original_amount, original_rate, source_receipt_id, source_invoice_id, status, remaining_usd, created_by, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, 'ACTIVE', ?, ?, NOW())
        ");
        $stmt->execute([
            (int)$invoice['patient_id'],
            $convertedUsd,
            $invCurrency,
            $paidAmount,
            $convRate,
            $newReceiptId,
            $invoice_id,
            $convertedUsd,
            $_SESSION['user_id']
        ]);
    }

    // إرجاع المواد المستهلكة إلى المستودع (أو جدول المواد) عند إلغاء الفاتورة
    if (function_exists('returnInvoiceMaterialsToStock')) {
        returnInvoiceMaterialsToStock($pdo, $invoice_id, $_SESSION['user_id']);
    }
    
    $pdo->commit();
    
    // تسجيل في سجل التدقيق
    logAudit($pdo, 'CANCEL', 'invoices', $invoice_id, null, [
        'invoice_number' => $invoice['invoice_number'],
        'cancellation_reason' => $cancellation_reason,
        'converted_credit_usd' => $convertedUsd,
        'advance_receipt_number' => $advanceReceiptNumber
    ]);

    // إرسال إشعار للطبيب
    notifyDoctorInvoiceCancelled($pdo, $invoice_id, $cancellation_reason, $userName);

    if ($convertedUsd > 0) {
        jsonResponse(['success' => true, 'message' => 'تم إلغاء الفاتورة وتحويل المبلغ المسدد (' . number_format($convertedUsd, 2) . ' USD) إلى دفعة تحت الحساب برقم ' . $advanceNumber]);
    }
    jsonResponse(['success' => true, 'message' => 'تم إلغاء الفاتورة بنجاح']);
    
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Error cancelling invoice: " . $e->getMessage());
    jsonResponse(['success' => false, 'message' => 'حدث خطأ أثناء إلغاء الفاتورة: '], 500);
}
?>