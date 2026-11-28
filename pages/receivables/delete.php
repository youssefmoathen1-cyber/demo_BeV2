<?php
/**
 * ملف حذف الإيصال - ClinicFlow System
 * الإصدار: 2.0.0
 * الميزة: حذف ناعم مع تحديث الفاتورة المرتبطة تلقائياً وتسجيل التدقيق
 */

// منع الوصول المباشر
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

// تعيين رأس الاستجابة كـ JSON
header('Content-Type: application/json');

// التحقق من طريقة الطلب
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'طريقة الطلب غير مسموح بها']);
    exit;
}

// التحقق من صلاحية الحذف
if (!hasPermission('Receivables', 'allow_delete')) {
    echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية لحذف الإيصالات']);
    exit;
}

// التحقق من معرف الإيصال
$receipt_id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
if ($receipt_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'معرف الإيصال غير صحيح']);
    exit;
}

// التحقق من CSRF (إلزامي لمنع إلغاء السندات عبر طلبات مزورة)
if (!isset($_POST['csrf_token']) || !verifyCSRFToken($_POST['csrf_token'])) {
    echo json_encode(['success' => false, 'message' => 'طلب غير صالح (CSRF). يرجى تحديث الصفحة']);
    exit;
}

try {
    // جلب بيانات الإيصال مع التحقق من أنه غير محذوف مسبقاً
    $stmt = $pdo->prepare("
        SELECT 
            r.*,
            i.id as invoice_id, i.total_amount, i.paid_amount as invoice_paid,
            i.remaining_amount as invoice_remaining, i.currency as invoice_currency,
            i.status as invoice_status
        FROM receivables r
        LEFT JOIN invoices i ON r.invoice_id = i.id
        WHERE r.id = ? AND r.deleted_at IS NULL
    ");
    $stmt->execute([$receipt_id]);
    $receipt = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$receipt) {
        echo json_encode(['success' => false, 'message' => 'الإيصال غير موجود أو تم حذفه مسبقاً']);
        exit;
    }
    
    // منع إلغاء الإيصالات الملغية مسبقاً
    if ($receipt['status'] === 'CANCELLED') {
        echo json_encode(['success' => false, 'message' => 'الإيصال ملغي مسبقاً']);
        exit;
    }
    
    // بدء المعاملة لضمان سلامة البيانات
    $pdo->beginTransaction();
    
    // ==================== الخطوة 1: تحديث الفاتورة المرتبطة (إن وجدت) ====================
    // الإيصالات المستردة (EXCHANGE_OUT) لا تؤثر على paid_amount في الفاتورة
    if ($receipt['invoice_id'] && $receipt['transaction_type'] !== 'EXCHANGE_OUT') {
        // إعادة حساب إجمالي المدفوعات للفاتورة (باستثناء الإيصال الذي سيتم حذفه)
        $stmt = $pdo->prepare("
            SELECT COALESCE(SUM(amount_in_usd), 0) as total_paid
            FROM receivables
            WHERE invoice_id = ? 
            AND id != ? 
            AND deleted_at IS NULL 
            AND status != 'CANCELLED'
            AND transaction_type != 'EXCHANGE_OUT'
        ");
        $stmt->execute([$receipt['invoice_id'], $receipt_id]);
        $new_total_paid = $stmt->fetch(PDO::FETCH_ASSOC)['total_paid'];
        
        // حساب المتبقي الجديد وتحديد الحالة
        $new_remaining = max(0, $receipt['total_amount'] - $new_total_paid);
        
        if ($new_remaining <= 0) {
            $new_status = 'PAID';
        } elseif ($new_total_paid > 0) {
            $new_status = 'PARTIAL';
        } else {
            $new_status = 'ISSUED';
        }
        
        // تحديث سجل الفاتورة
        $stmt = $pdo->prepare("
            UPDATE invoices 
            SET paid_amount = ?,
                remaining_amount = ?,
                status = ?,
                updated_at = NOW(),
                updated_by = ?
            WHERE id = ?
        ");
        $stmt->execute([
            $new_total_paid,
            $new_remaining,
            $new_status,
            $_SESSION['user_id'] ?? null,
            $receipt['invoice_id']
        ]);
        clampInvoiceAmounts($pdo, $receipt['invoice_id']);
    }
    
    // ==================== الخطوة 2: الحذف الناعم للإيصال ====================
    if (isAdminOrAccountant()) {
        // المدير: حذف ناعم مع deleted_at
        $stmt = $pdo->prepare("
            UPDATE receivables 
            SET deleted_at = NOW(),
                deleted_by = ?,
                status = 'CANCELLED'
            WHERE id = ?
        ");
        $stmt->execute([
            $_SESSION['user_id'] ?? null,
            $receipt_id
        ]);
    } else {
        // المستخدم العادي: إلغاء فقط (لا يختفي من القائمة)
        $stmt = $pdo->prepare("
            UPDATE receivables 
            SET status = 'CANCELLED',
                notes = CONCAT(IFNULL(notes, ''), ' | ملغي بواسطة المستخدم ', ?),
                updated_at = NOW()
            WHERE id = ?
        ");
        $stmt->execute([
            $_SESSION['user_id'] ?? null,
            $receipt_id
        ]);
        // لا نقوم بتحديث الفاتورة للمستخدمين العاديين
        echo json_encode(['success' => true, 'message' => 'تم إلغاء الإيصال بنجاح']);
        $pdo->commit();
        exit;
    }
    
    // ==================== الخطوة 2.5: الربط بقبضات تحت الحساب ====================
    // نفس فكرة صفحة المريض المالية: السند وقبضة وجهان لعملة واحدة
    if ($receipt['transaction_type'] === 'ADVANCE') {
        // إلغاء سند القبض الخاص بدفعة تحت الحساب ⇒ إلغاء رصيد قبضة المرتبط
        $stmt = $pdo->prepare("
            UPDATE patient_credits
            SET status = 'CANCELLED',
                remaining_usd = 0,
                cancellation_reason = CONCAT(IFNULL(cancellation_reason, ''), ' | ألغي تلقائياً بإلغاء السند ', ?),
                updated_at = NOW(),
                updated_by = ?
            WHERE source_receipt_id = ? AND deleted_at IS NULL AND status IN ('ACTIVE','PARTIAL')
        ");
        $stmt->execute([$receipt['receipt_number'], $_SESSION['user_id'] ?? null, $receipt_id]);
    }
    if ($receipt['transaction_type'] === 'ExADV') {
        // إلغاء سند التوزيع ⇒ إعادة المبلغ المستهلك إلى الرصيد الأصلي وحذف سجل الاستهلاك
        $stmt = $pdo->prepare("SELECT patient_credit_id, amount_usd FROM patient_credit_consumptions WHERE receivable_id = ?");
        $stmt->execute([$receipt_id]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $cons) {
            $up = $pdo->prepare("UPDATE patient_credits SET remaining_usd = remaining_usd + ?, updated_at = NOW() WHERE id = ?");
            $up->execute([(float)$cons['amount_usd'], (int)$cons['patient_credit_id']]);
            $fix = $pdo->prepare("
                UPDATE patient_credits
                SET status = CASE
                    WHEN remaining_usd <= 0.001 THEN 'CONSUMED'
                    WHEN remaining_usd >= credit_usd - 0.001 THEN 'ACTIVE'
                    ELSE 'PARTIAL' END
                WHERE id = ?
            ");
            $fix->execute([(int)$cons['patient_credit_id']]);
        }
        $pdo->prepare("DELETE FROM patient_credit_consumptions WHERE receivable_id = ?")->execute([$receipt_id]);
    }

    // ==================== الخطوة 3: تسجيل عملية التدقيق ====================
    logAudit($pdo, 'DELETE', 'receivables', $receipt_id, [
        'receipt_number' => $receipt['receipt_number'],
        'amount_paid' => $receipt['amount_paid'],
        'paid_currency' => $receipt['paid_currency'],
        'amount_in_usd' => $receipt['amount_in_usd'],
        'invoice_id' => $receipt['invoice_id'],
        'payment_date' => $receipt['payment_date'],
        'status' => $receipt['status']
    ], [
        'reason' => 'حذف يدوي من قبل المستخدم',
        'deleted_at' => date('Y-m-d H:i:s')
    ]);
    
    // ==================== الخطوة 4: حذف المزامنة من جدول payments ====================
    deleteSyncedPayment($pdo, $receipt_id);
    
    // إتمام المعاملة
    $pdo->commit();
    
    // إشعار الطبيب
    if ($receipt['invoice_id']) {
        notifyDoctorReceivable($pdo, $receipt['invoice_id'], $receipt['receipt_number'], 'delete', [
            'amount_in_usd' => $receipt['amount_in_usd'],
            'payment_date' => $receipt['payment_date']
        ]);
    }
    
    // إرجاع استجابة النجاح
    echo json_encode([
        'success' => true,
        'message' => 'تم حذف الإيصال بنجاح',
        'data' => [
            'receipt_id' => $receipt_id,
            'receipt_number' => $receipt['receipt_number'],
            'invoice_updated' => (bool)$receipt['invoice_id'],
            'new_invoice_status' => ($receipt['invoice_id'] && !empty($new_status)) ? $new_status : null
        ]
    ]);
    exit;
    
} catch (PDOException $e) {
    // التراجع عن المعاملة في حال حدوث خطأ
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    
    // تسجيل الخطأ في سجل النظام
    error_log("Error deleting receipt #{$receipt_id}: " . $e->getMessage());
    
    // إرجاع استجابة الخطأ
    echo json_encode([
        'success' => false,
        'message' => 'حدث خطأ تقني أثناء حذف الإيصال. يرجى مراجعة سجلات النظام'
    ]);
    
} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    
    error_log("Unexpected error deleting receipt #{$receipt_id}: " . $e->getMessage());
    
    echo json_encode([
        'success' => false,
        'message' => 'حدث خطأ غير متوقع. يرجى المحاولة لاحقاً'
    ]);
}

