<?php
/**
 * save_receivable.php
 * معالجة عمليات سندات القبض والمقبوضات (AJAX/PDO)
 * يدعم: إضافة سند قبض، دفعة سريعة لفاتورة، تعديل، حذف ناعم، جلب تفاصيل
 *
 * القاعدة المحاسبية المعتمدة:
 *   سند القبض (PAYMENT) = مريض + فاتورة + طبيب/منفذ الإجراء (يُشتق تلقائياً من الزيارة)
 */

require_once __DIR__ . '/../../../config/config.php';

if (!function_exists('sendJsonResponse')) {
    /**
     * إرسال استجابة JSON
     */
    function sendJsonResponse($success, $message, $data = null) {
        header('Content-Type: application/json');
        $response = ['success' => $success, 'message' => $message];
        if ($data !== null) {
            $response['data'] = $data;
        }
        echo json_encode($response, JSON_UNESCAPED_UNICODE);
        exit;
    }
}

// التحقق من تسجيل الدخول
if (!isLoggedIn()) {
    sendJsonResponse(false, 'يجب تسجيل الدخول أولاً');
}

// التحقق من الصلاحية لإضافة/تعديل سندات القبض
$action = $_POST['action'] ?? 'create';
if (!hasPermission('receivables', 'allow_add') && !in_array($action, ['edit', 'delete'], true)) {
    sendJsonResponse(false, 'ليس لديك صلاحية لإضافة سندات قبض');
}

switch ($action) {
    case 'create':
        createReceivable();
        break;
    case 'quick_payment':
        quickPayment();
        break;
    case 'edit':
        editReceivable();
        break;
    case 'delete':
        deleteReceivable();
        break;
    case 'get_details':
        getReceivableDetails();
        break;
    default:
        sendJsonResponse(false, 'إجراء غير معروف');
}

/**
 * إنشاء سند قبض جديد
 */
function createReceivable() {
    global $pdo;

    $patient_id = intval($_POST['patient_id'] ?? 0);
    $invoice_id = $_POST['invoice_id'] ?? null;
    $amount_paid = floatval($_POST['amount_paid'] ?? 0);
    $paid_currency = $_POST['paid_currency'] ?? 'USD';
    $exchange_rate = floatval($_POST['exchange_rate'] ?? 1);
    if ($exchange_rate <= 0) $exchange_rate = 1;
    $method_id = intval($_POST['method_id'] ?? 0);
    if ($method_id <= 0) {
        $mc = $_POST['payment_method'] ?? 'CASH';
        $st = $pdo->prepare("SELECT id FROM payment_methods WHERE method_code = ? LIMIT 1");
        $st->execute([$mc]);
        $method_id = (int)$st->fetchColumn() ?: 1;
    }
    $payment_date = $_POST['payment_date'] ?? date('Y-m-d');
    $reference_number = $_POST['reference_number'] ?? null;
    $notes = $_POST['notes'] ?? null;

    if ($patient_id <= 0) {
        sendJsonResponse(false, 'معرف المريض غير صحيح');
    }
    if ($amount_paid <= 0) {
        sendJsonResponse(false, 'المبلغ المدفوع يجب أن يكون أكبر من صفر');
    }

    $amount_in_usd = round($amount_paid * $exchange_rate, 2);

    // التحقق من وجود المريض
    $stmt = $pdo->prepare("SELECT id, first_name, father_name, last_name FROM patients WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$patient_id]);
    $patient = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$patient) {
        sendJsonResponse(false, 'المريض غير موجود');
    }

    // معالجة الفاتورة
    $final_invoice_id = null;
    $invoice_number = null;
    $invoice_currency = 'USD';

    if ($invoice_id === 'new') {
        $result = createNewInvoiceForPatient($patient_id, $amount_in_usd, 'USD', 1, $notes);
        if (!$result['success']) {
            sendJsonResponse(false, $result['message']);
        }
        $final_invoice_id = $result['invoice_id'];
        $invoice_number = $result['invoice_number'];
        $invoice_currency = $result['currency'];
    } elseif (!empty($invoice_id) && is_numeric($invoice_id)) {
        $stmt = $pdo->prepare("SELECT id, invoice_number, total_amount, paid_amount, remaining_amount, currency FROM invoices WHERE id = ? AND deleted_at IS NULL");
        $stmt->execute([(int)$invoice_id]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$invoice) {
            sendJsonResponse(false, 'الفاتورة غير موجودة');
        }
        $final_invoice_id = (int)$invoice['id'];
        $invoice_number = $invoice['invoice_number'];
        $invoice_currency = $invoice['currency'];

        // التحقق من أن المبلغ لا يتجاوز المتبقي (مقارنة بعملة الفاتورة)
        $amount_in_invoice_currency = convertCurrency($amount_paid, $paid_currency, $invoice_currency, $exchange_rate);
        if ((float)$amount_in_invoice_currency > (float)$invoice['remaining_amount'] + 0.001) {
            sendJsonResponse(false, 'المبلغ المدفوع يتجاوز المبلغ المتبقي على الفاتورة');
        }
    }

    // الطبيب/منفذ الإجراء من الفاتورة (NULL إن لم توجد فاتورة)
    $row_doctor_id = function_exists('getInvoiceDoctorId') ? getInvoiceDoctorId($pdo, $final_invoice_id) : null;

    // توليد رقم الإيصال و batch_id قبل بدء المعاملة
    $receipt_number = generateReceiptNumber($pdo);
    $batch_id = generateBatchId();

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            INSERT INTO receivables (
                receipt_number, batch_id, invoice_id, invoice_number, invoice_currency,
                patient_id, doctor_id,
                amount_paid, paid_currency, exchange_rate,
                amount_in_usd, amount_in_invoice_currency, method_id,
                payment_date, reference_number, notes,
                status, transaction_type, created_by, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'COMPLETED', 'PAYMENT', ?, NOW())
        ");
        $stmt->execute([
            $receipt_number,
            $batch_id,
            $final_invoice_id,
            $invoice_number,
            $invoice_currency,
            $patient_id,
            $row_doctor_id,
            $amount_paid,
            $paid_currency,
            $exchange_rate,
            $amount_in_usd,
            convertCurrency($amount_paid, $paid_currency, $invoice_currency, $exchange_rate),
            $method_id,
            $payment_date,
            $reference_number ?: null,
            $notes ?: null,
            $_SESSION['user_id'] ?? 1
        ]);
        $receipt_id = (int)$pdo->lastInsertId();

        // تحديث الفاتورة إذا كانت مرتبطة
        if ($final_invoice_id) {
            applyPaymentToInvoice($pdo, $final_invoice_id, (float)convertCurrency($amount_paid, $paid_currency, $invoice_currency, $exchange_rate));
        }

        logAudit($pdo, 'INSERT', 'receivables', $receipt_id, null, [
            'receipt_number' => $receipt_number,
            'patient_id' => $patient_id,
            'invoice_id' => $final_invoice_id,
            'doctor_id' => $row_doctor_id,
            'amount_paid' => $amount_paid,
            'paid_currency' => $paid_currency
        ]);

        // مزامنة مع جدول payments
        syncReceivableToPayments($pdo, $receipt_id);

        $pdo->commit();

        sendJsonResponse(true, 'تم تسجيل سند القبض بنجاح', [
            'receipt_id' => $receipt_id,
            'receipt_number' => $receipt_number,
            'patient_name' => trim($patient['first_name'] . ' ' . ($patient['father_name'] ?? '') . ' ' . $patient['last_name'])
        ]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('save_receivable/create: ' . $e->getMessage());
        sendJsonResponse(false, 'حدث خطأ أثناء تسجيل السند');
    }
}

/**
 * دفعة سريعة لفاتورة محددة
 */
function quickPayment() {
    global $pdo;

    $patient_id = intval($_POST['patient_id'] ?? 0);
    $invoice_id = intval($_POST['invoice_id'] ?? 0);
    $amount_paid = floatval($_POST['amount_paid'] ?? 0);
    $paid_currency = $_POST['paid_currency'] ?? 'USD';
    $exchange_rate = floatval($_POST['exchange_rate'] ?? 1);
    if ($exchange_rate <= 0) $exchange_rate = 1;
    $method_id = intval($_POST['method_id'] ?? 0);
    if ($method_id <= 0) {
        $mc = $_POST['payment_method'] ?? 'CASH';
        $st = $pdo->prepare("SELECT id FROM payment_methods WHERE method_code = ? LIMIT 1");
        $st->execute([$mc]);
        $method_id = (int)$st->fetchColumn() ?: 1;
    }
    $payment_date = $_POST['payment_date'] ?? date('Y-m-d');
    $notes = $_POST['notes'] ?? null;

    if ($invoice_id <= 0) {
        sendJsonResponse(false, 'معرف الفاتورة غير صحيح');
    }
    if ($amount_paid <= 0) {
        sendJsonResponse(false, 'المبلغ المدفوع يجب أن يكون أكبر من صفر');
    }

    $stmt = $pdo->prepare("SELECT id, invoice_number, total_amount, paid_amount, remaining_amount, currency, patient_id FROM invoices WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$invoice_id]);
    $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$invoice) {
        sendJsonResponse(false, 'الفاتورة غير موجودة');
    }
    if ((int)$invoice['patient_id'] !== $patient_id) {
        sendJsonResponse(false, 'الفاتورة لا تخص هذا المريض');
    }

    $amount_in_invoice_currency = (float)convertCurrency($amount_paid, $paid_currency, $invoice['currency'], $exchange_rate);
    if ($amount_in_invoice_currency > (float)$invoice['remaining_amount'] + 0.001) {
        sendJsonResponse(false, 'المبلغ المدفوع يتجاوز المبلغ المتبقي على الفاتورة');
    }

    $amount_in_usd = round($amount_paid * $exchange_rate, 2);

    // الطبيب/منفذ الإجراء من الفاتورة
    $row_doctor_id = function_exists('getInvoiceDoctorId') ? getInvoiceDoctorId($pdo, $invoice_id) : null;

// توليد رقم الإيصال و batch_id قبل بدء المعاملة
    $receipt_number = generateReceiptNumber($pdo);
    $batch_id = generateBatchId();

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            INSERT INTO receivables (
                receipt_number, batch_id, invoice_id, invoice_number, invoice_currency,
                patient_id, doctor_id,
                amount_paid, paid_currency, exchange_rate,
                amount_in_usd, amount_in_invoice_currency, method_id,
                payment_date, notes, status, transaction_type, created_by, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'COMPLETED', 'PAYMENT', ?, NOW())
        ");
        $stmt->execute([
            $receipt_number,
            $batch_id,
            $invoice_id,
            $invoice['invoice_number'],
            $invoice['currency'],
            $patient_id,
            $row_doctor_id,
            $amount_paid,
            $paid_currency,
            $exchange_rate,
            $amount_in_usd,
            $amount_in_invoice_currency,
            $method_id,
            $payment_date,
            $notes ?: null,
            $_SESSION['user_id'] ?? 1
        ]);
        $receipt_id = (int)$pdo->lastInsertId();

        applyPaymentToInvoice($pdo, $invoice_id, $amount_in_invoice_currency);

        logAudit($pdo, 'INSERT', 'receivables', $receipt_id, null, [
            'receipt_number' => $receipt_number,
            'invoice_id' => $invoice_id,
            'doctor_id' => $row_doctor_id,
            'amount_paid' => $amount_paid,
            'type' => 'quick_payment'
        ]);

        syncReceivableToPayments($pdo, $receipt_id);

        $pdo->commit();

        sendJsonResponse(true, 'تم تسجيل الدفعة بنجاح', [
            'receipt_id' => $receipt_id,
            'receipt_number' => $receipt_number,
            'invoice_id' => $invoice_id,
            'invoice_number' => $invoice['invoice_number']
        ]);
    } catch (Exception $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('save_receivable/quick_payment: ' . $e->getMessage());
        sendJsonResponse(false, 'حدث خطأ أثناء تسجيل الدفعة');
    }
}

/**
 * تعديل سند قبض
 */
function editReceivable() {
    global $pdo;

    if (!hasPermission('receivables', 'allow_edit')) {
        sendJsonResponse(false, 'ليس لديك صلاحية لتعديل سندات القبض');
    }

    $receipt_id = intval($_POST['receipt_id'] ?? 0);
    $amount_paid = floatval($_POST['amount_paid'] ?? 0);
    $paid_currency = $_POST['paid_currency'] ?? 'USD';
    $exchange_rate = floatval($_POST['exchange_rate'] ?? 1);
    if ($exchange_rate <= 0) $exchange_rate = 1;
    $method_id = intval($_POST['method_id'] ?? 0);
    if ($method_id <= 0) {
        $mc = $_POST['payment_method'] ?? 'CASH';
        $st = $pdo->prepare("SELECT id FROM payment_methods WHERE method_code = ? LIMIT 1");
        $st->execute([$mc]);
        $method_id = (int)$st->fetchColumn() ?: 1;
    }
    $payment_date = $_POST['payment_date'] ?? date('Y-m-d');
    $reference_number = $_POST['reference_number'] ?? null;
    $notes = $_POST['notes'] ?? null;

    if ($receipt_id <= 0) {
        sendJsonResponse(false, 'معرف سند القبض غير صحيح');
    }
    if ($amount_paid <= 0) {
        sendJsonResponse(false, 'المبلغ المدفوع يجب أن يكون أكبر من صفر');
    }

    $stmt = $pdo->prepare("
        SELECT r.*, i.currency as invoice_currency
        FROM receivables r
        LEFT JOIN invoices i ON r.invoice_id = i.id
        WHERE r.id = ? AND r.deleted_at IS NULL
    ");
    $stmt->execute([$receipt_id]);
    $oldReceipt = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$oldReceipt) {
        sendJsonResponse(false, 'سند القبض غير موجود');
    }
    if (receiptLockedByPrint($oldReceipt)) {
        sendJsonResponse(false, 'لا يمكن تعديل السند بعد طباعته — مدير النظام فقط يمكنه التعديل');
    }

    $oldInvoiceId = $oldReceipt['invoice_id'] ? (int)$oldReceipt['invoice_id'] : null;
    $oldAmountInInvoiceCurrency = (float)($oldReceipt['amount_in_invoice_currency'] ?? 0);
    $invoice_currency = $oldReceipt['invoice_currency'] ?? 'USD';
    $newAmountInInvoiceCurrency = (float)convertCurrency($amount_paid, $paid_currency, $invoice_currency, $exchange_rate);
    $amount_in_usd = round($amount_paid * $exchange_rate, 2);

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            UPDATE receivables SET
                amount_paid = ?,
                paid_currency = ?,
                exchange_rate = ?,
                amount_in_usd = ?,
                amount_in_invoice_currency = ?,
                method_id = ?,
                payment_date = ?,
                reference_number = ?,
                notes = ?,
                updated_by = ?,
                updated_at = NOW()
            WHERE id = ?
        ");
        $stmt->execute([
            $amount_paid,
            $paid_currency,
            $exchange_rate,
            $amount_in_usd,
            $newAmountInInvoiceCurrency,
            $method_id,
            $payment_date,
            $reference_number ?: null,
            $notes ?: null,
            $_SESSION['user_id'] ?? 1,
            $receipt_id
        ]);

        // تحديث الفاتورة: إلغاء الأثر السابق ثم تطبيق الجديد
        if ($oldInvoiceId) {
            revertInvoicePayment($pdo, $oldInvoiceId, $oldAmountInInvoiceCurrency);
            applyPaymentToInvoice($pdo, $oldInvoiceId, $newAmountInInvoiceCurrency);
        }

        logAudit($pdo, 'UPDATE', 'receivables', $receipt_id, [
            'amount_paid' => $oldReceipt['amount_paid'],
            'paid_currency' => $oldReceipt['paid_currency'],
            'amount_in_invoice_currency' => $oldAmountInInvoiceCurrency
        ], [
            'receipt_number' => $oldReceipt['receipt_number'],
            'amount_paid' => $amount_paid,
            'paid_currency' => $paid_currency,
            'amount_in_invoice_currency' => $newAmountInInvoiceCurrency
        ]);

        $pdo->commit();

        sendJsonResponse(true, 'تم تحديث سند القبض بنجاح');
    } catch (Exception $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('save_receivable/edit: ' . $e->getMessage());
        sendJsonResponse(false, 'حدث خطأ أثناء تعديل السند');
    }
}

/**
 * حذف سند قبض (حذف ناعم)
 */
function deleteReceivable() {
    global $pdo;

    if (!hasPermission('receivables', 'allow_delete')) {
        sendJsonResponse(false, 'ليس لديك صلاحية لحذف سندات القبض');
    }

    $receipt_id = intval($_POST['receipt_id'] ?? 0);
    if ($receipt_id <= 0) {
        sendJsonResponse(false, 'معرف سند القبض غير صحيح');
    }

    $stmt = $pdo->prepare("
        SELECT r.*, i.currency as invoice_currency
        FROM receivables r
        LEFT JOIN invoices i ON r.invoice_id = i.id
        WHERE r.id = ? AND r.deleted_at IS NULL
    ");
    $stmt->execute([$receipt_id]);
    $receipt = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$receipt) {
        sendJsonResponse(false, 'سند القبض غير موجود');
    }

    $invoice_id = $receipt['invoice_id'] ? (int)$receipt['invoice_id'] : null;
    $amountInInvoiceCurrency = (float)($receipt['amount_in_invoice_currency'] ?? 0);
    $invoice_currency = $receipt['invoice_currency'] ?? 'USD';
    // احتياط: سندات قديمة بلا مبلغ محوَّل — احسبه الآن
    if ($amountInInvoiceCurrency <= 0) {
        $amountInInvoiceCurrency = (float)convertCurrency((float)$receipt['amount_paid'], $receipt['paid_currency'], $invoice_currency, (float)$receipt['exchange_rate']);
    }

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("UPDATE receivables SET deleted_at = NOW(), deleted_by = ? WHERE id = ?");
        $stmt->execute([$_SESSION['user_id'] ?? 1, $receipt_id]);

        // استعادة رصيد الفاتورة
        if ($invoice_id) {
            revertInvoicePayment($pdo, $invoice_id, $amountInInvoiceCurrency);
        }

        logAudit($pdo, 'DELETE', 'receivables', $receipt_id, [
            'receipt_number' => $receipt['receipt_number'],
            'patient_id' => $receipt['patient_id'],
            'invoice_id' => $invoice_id,
            'amount_in_invoice_currency' => $amountInInvoiceCurrency
        ], null);

        // حذف المزامنة من جدول payments
        deleteSyncedPayment($pdo, $receipt_id);

        $pdo->commit();

        sendJsonResponse(true, 'تم حذف سند القبض بنجاح');
    } catch (Exception $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log('save_receivable/delete: ' . $e->getMessage());
        sendJsonResponse(false, 'حدث خطأ أثناء حذف السند');
    }
}

/**
 * الحصول على تفاصيل سند قبض
 */
function getReceivableDetails() {
    global $pdo;

    $receipt_id = intval($_GET['receipt_id'] ?? $_POST['receipt_id'] ?? 0);
    if ($receipt_id <= 0) {
        sendJsonResponse(false, 'معرف سند القبض غير صحيح');
    }

    $stmt = $pdo->prepare("
        SELECT r.*,
               p.first_name, p.father_name, p.last_name, p.patient_number,
               CONCAT(p.first_name, ' ', p.father_name, ' ', p.last_name) as patient_name,
               CONCAT_WS(' ', doc.first_name, doc.father_name, doc.last_name) as doctor_name
        FROM receivables r
        JOIN patients p ON r.patient_id = p.id
        LEFT JOIN employees doc ON r.doctor_id = doc.id
        WHERE r.id = ? AND r.deleted_at IS NULL
    ");
    $stmt->execute([$receipt_id]);
    $receipt = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$receipt) {
        sendJsonResponse(false, 'سند القبض غير موجود');
    }

    sendJsonResponse(true, 'تم جلب البيانات', $receipt);
}

/**
 * إنشاء فاتورة جديدة للمريض (بدون زيارة — بلا طبيب)
 */
function createNewInvoiceForPatient($patient_id, $amount_usd, $currency, $exchange_rate, $notes = null) {
    global $pdo;

    // توليد رقم الفاتورة خارج أي معاملة (DDL)
    $invoice_number = generateInvoiceNumber($pdo, 'invoices', 'INV');

    $invoice_date = date('Y-m-d');
    $due_date = date('Y-m-d', strtotime('+30 days'));
    $total_amount = (float)$amount_usd;

    try {
        $stmt = $pdo->prepare("
            INSERT INTO invoices (
                invoice_number, patient_id, invoice_date, due_date,
                subtotal, tax_amount, discount_amount, total_amount,
                paid_amount, remaining_amount, currency, status,
                direction, notes, created_by, updated_by, created_at
            ) VALUES (?, ?, ?, ?, ?, 0, 0, ?, 0, ?, ?, 'ISSUED', 'INCOMING', ?, ?, NOW())
        ");
        $stmt->execute([
            $invoice_number,
            $patient_id,
            $invoice_date,
            $due_date,
            $total_amount,
            $total_amount,
            $currency ?: 'USD',
            $notes ?: null,
            $_SESSION['user_id'] ?? 1,
            $_SESSION['user_id'] ?? 1
        ]);

        return [
            'success' => true,
            'invoice_id' => (int)$pdo->lastInsertId(),
            'invoice_number' => $invoice_number,
            'currency' => $currency ?: 'USD'
        ];
    } catch (Exception $e) {
        error_log('save_receivable/createNewInvoiceForPatient: ' . $e->getMessage());
        return ['success' => false, 'message' => 'خطأ في إنشاء الفاتورة'];
    }
}

/**
 * تطبيق دفعة على الفاتورة (محسوبة في PHP لتجنب الازدواج داخل UPDATE)
 * يجب استدعاؤها داخل معاملة مفتوحة
 */
function applyPaymentToInvoice($pdo, $invoice_id, $amount_in_invoice_currency) {
    $stmt = $pdo->prepare("SELECT total_amount, paid_amount FROM invoices WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
    $stmt->execute([(int)$invoice_id]);
    $inv = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$inv) return false;

    $total = (float)$inv['total_amount'];
    $newPaid = min($total, max(0, (float)$inv['paid_amount']) + (float)$amount_in_invoice_currency);
    $newRemaining = max(0, round($total - $newPaid, 2));
    $newStatus = $newRemaining <= 0.001 ? 'PAID' : ($newPaid > 0 ? 'PARTIAL' : 'ISSUED');

    $stmt = $pdo->prepare("UPDATE invoices SET paid_amount = ?, remaining_amount = ?, status = ?, is_paid = ?, updated_at = NOW() WHERE id = ?");
    $stmt->execute([$newPaid, $newRemaining, $newStatus, $newRemaining <= 0.001 ? 1 : 0, (int)$invoice_id]);
    if (function_exists('clampInvoiceAmounts')) {
        clampInvoiceAmounts($pdo, (int)$invoice_id);
    }
    return true;
}

/**
 * استرجاع دفعة من الفاتورة (للحذف أو التعديل)
 * يجب استدعاؤها داخل معاملة مفتوحة
 */
function revertInvoicePayment($pdo, $invoice_id, $amount_in_invoice_currency) {
    $stmt = $pdo->prepare("SELECT total_amount, paid_amount FROM invoices WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
    $stmt->execute([(int)$invoice_id]);
    $inv = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$inv) return false;

    $total = (float)$inv['total_amount'];
    $newPaid = min(max(0, (float)$inv['paid_amount']), max(0, (float)$inv['paid_amount'] - (float)$amount_in_invoice_currency));
    $newRemaining = max(0, round($total - $newPaid, 2));
    $newStatus = $newRemaining <= 0.001 ? 'PAID' : ($newPaid > 0 ? 'PARTIAL' : 'ISSUED');

    $stmt = $pdo->prepare("UPDATE invoices SET paid_amount = ?, remaining_amount = ?, status = ?, is_paid = ?, updated_at = NOW() WHERE id = ?");
    $stmt->execute([$newPaid, $newRemaining, $newStatus, $newRemaining <= 0.001 ? 1 : 0, (int)$invoice_id]);
    if (function_exists('clampInvoiceAmounts')) {
        clampInvoiceAmounts($pdo, (int)$invoice_id);
    }
    return true;
}

/**
 * تحويل العملة
 */
function convertCurrency($amount, $from_currency, $to_currency, $exchange_rate = null) {
    $amount = (float)$amount;
    if ($from_currency === $to_currency || !$to_currency) {
        return $amount;
    }

    global $pdo;

    if ($exchange_rate === null || (float)$exchange_rate <= 0) {
        try {
            $stmt = $pdo->prepare("SELECT exchange_rate FROM exchange_rates WHERE base_currency = ? AND target_currency = ? AND is_active = 1 AND deleted_at IS NULL ORDER BY effective_date DESC, id DESC LIMIT 1");
            $stmt->execute([$from_currency, $to_currency]);
            $rate = $stmt->fetchColumn();
            if ($rate !== false && (float)$rate > 0) {
                $exchange_rate = (float)$rate;
            } else {
                // جرّب الاتجاه المعاكس واقلب المعدل
                $stmt = $pdo->prepare("SELECT exchange_rate FROM exchange_rates WHERE base_currency = ? AND target_currency = ? AND is_active = 1 AND deleted_at IS NULL ORDER BY effective_date DESC, id DESC LIMIT 1");
                $stmt->execute([$to_currency, $from_currency]);
                $rate = $stmt->fetchColumn();
                $exchange_rate = ($rate !== false && (float)$rate > 0) ? 1 / (float)$rate : 1;
            }
        } catch (Exception $e) {
            error_log('save_receivable/convertCurrency: ' . $e->getMessage());
            $exchange_rate = 1;
        }
    }

    return round($amount * (float)$exchange_rate, 2);
}
?>
