<?php
// pages/invoices/update_invoice.php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

if (!hasPermission('invoices', 'allow_edit')) {
    showMessage('danger', 'ليس لديك صلاحية لتعديل الفواتير');
    header('Location: invoices.php');
    exit;
}

// التحقق من CSRF
if (!isset($_POST['csrf_token']) || !validateCSRFToken($_POST['csrf_token'])) {
    showMessage('danger', 'طلب غير صالح');
    header('Location: invoices.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: invoices.php');
    exit;
}

$invoice_id = (int)($_POST['invoice_id'] ?? 0);
$patient_id = (int)($_POST['patient_id'] ?? 0);
$invoice_date = $_POST['invoice_date'] ?? date('Y-m-d');
$due_date = $_POST['due_date'] ?? null;
$notes = cleanInput($_POST['notes'] ?? '');
$discount_percentage = (float)($_POST['discount_percentage'] ?? 0);
$discount_reason = cleanInput($_POST['discount_reason'] ?? '');
$apply_discount = isset($_POST['apply_discount']);
$discount_type = $_POST['discount_type'] ?? 'percentage';
$service_ids = $_POST['service_id'] ?? [];
$quantities = $_POST['quantity'] ?? [];
$unit_prices = $_POST['unit_price'] ?? [];
$item_descriptions = $_POST['item_description'] ?? [];
$item_descriptions_ar = $_POST['item_description_ar'] ?? [];
$item_teeth = $_POST['js_tooth'] ?? [];
$new_paid_amount = (float)($_POST['paid_amount'] ?? 0);
$manual_tax = (float)($_POST['tax_amount'] ?? 0);
$manual_discount = (float)($_POST['discount_amount'] ?? 0);
$doctor_id = !empty($_POST['doctor_id']) ? (int)$_POST['doctor_id'] : null;

if ($invoice_id <= 0 || $patient_id <= 0) {
    showMessage('danger', 'بيانات غير صالحة');
    header('Location: invoices.php');
    exit;
}

// الصلاحيات المتقدمة: مالك الفاتورة أو دور معفى فقط
if (!canEditResource('invoice', $invoice_id)) {
    showMessage('danger', 'لا تملك صلاحية تعديل هذه الفاتورة — تخصّ لطبيبها أو منشئها');
    header('Location: invoices.php');
    exit;
}

// التحقق من وجود خدمات
$hasValidService = false;
foreach ($service_ids as $sid) {
    if ($sid !== '' && $sid !== null) { $hasValidService = true; break; }
}
if (!$hasValidService) {
    showMessage('danger', 'الرجاء إضافة خدمة واحدة على الأقل');
    header('Location: edit_invoice.php?id=' . $invoice_id);
    exit;
}

// حساب المبالغ
$subtotal = 0;
$items = [];

for ($i = 0; $i < count($service_ids); $i++) {
    if ($service_ids[$i] === '' || $service_ids[$i] === null) continue;
    
    $service_id = (int)$service_ids[$i];
    $quantity = (float)($quantities[$i] ?? 1);
    $unit_price = (float)($unit_prices[$i] ?? 0);
    $total = $quantity * $unit_price;
    $subtotal += $total;
    
    $js_tooth = trim((string)($item_teeth[$i] ?? ''));
    if ($js_tooth !== '') {
        $js_tooth = preg_replace('/\s*;\s*/', ';', $js_tooth);
        $js_tooth = preg_replace('/;+/', ';', $js_tooth);
        $js_tooth = trim($js_tooth, '; ');
        if ($js_tooth !== '') { $js_tooth .= ';'; }
    }
    
    $items[] = [
        'service_id' => $service_id,
        'quantity' => $quantity,
        'unit_price' => $unit_price,
        'total' => $total,
        'item_description' => $item_descriptions[$i] ?? '',
        'item_description_ar' => $item_descriptions_ar[$i] ?? '',
        'js_tooth' => $js_tooth !== '' ? $js_tooth : null
    ];
}

if ($subtotal <= 0) {
    showMessage('danger', 'المجموع الكلي يجب أن يكون أكبر من صفر');
    header('Location: edit_invoice.php?id=' . $invoice_id);
    exit;
}

// حساب الخصم حسب النوع المختار (نسبة أو ثابت)
if ($apply_discount && $discount_type === 'percentage') {
    $discount_percentage = max(0, min(100, $discount_percentage));
    $discount_amount = $subtotal * ($discount_percentage / 100);
} elseif ($apply_discount && $discount_type === 'fixed') {
    $discount_amount = $manual_discount;
    $discount_percentage = 0;
} else {
    $discount_amount = 0;
    $discount_percentage = 0;
}
$tax_amount = $manual_tax;
$total_amount = $subtotal - $discount_amount + $tax_amount;

try {
    $pdo->beginTransaction();
    
    // التحقق من حالة الفاتورة الحالية
    $stmt = $pdo->prepare("SELECT status, paid_amount FROM invoices WHERE id = ? AND deleted_at IS NULL FOR UPDATE");
    $stmt->execute([$invoice_id]);
    $current = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$current) {
        throw new Exception('الفاتورة غير موجودة');
    }
    
    // Admin مسموح له تعديل الفاتورة المسددة بالكامل
    if ($current['status'] == 'PAID' && !isAdminUser()) {
        throw new Exception('لا يمكن تعديل فاتورة مدفوعة بالكامل');
    }
    
    if ($current['status'] == 'CANCELLED') {
        throw new Exception('لا يمكن تعديل فاتورة ملغاة');
    }
    
    // حساب المبلغ المدفوع والمتبقي الجديد
    $total_paid = $current['paid_amount'] + $new_paid_amount;
    $new_remaining = $total_amount - $total_paid;
    $new_status = 'ISSUED';
    if ($new_remaining <= 0) {
        $new_status = 'PAID';
        $new_remaining = 0;
    } elseif ($total_paid > 0) {
        $new_status = 'PARTIAL';
    }
    
    // تحديث الفاتورة
    $stmt = $pdo->prepare("
        UPDATE invoices SET
            patient_id = ?,
            invoice_date = ?,
            due_date = ?,
            subtotal = ?,
            tax_amount = ?,
            discount_amount = ?,
            discount_percentage = ?,
            discount_reason = ?,
            total_amount = ?,
            paid_amount = ?,
            remaining_amount = ?,
            status = ?,
            notes = ?,
            doctor_id = ?,
            updated_at = NOW(),
            updated_by = ?
        WHERE id = ?
    ");
    
    $result = $stmt->execute([
        $patient_id,
        $invoice_date,
        $due_date,
        $subtotal,
        $tax_amount,
        $discount_amount,
        $discount_percentage,
        $discount_reason,
        $total_amount,
        $total_paid,
        $new_remaining,
        $new_status,
        $notes,
        $doctor_id,
        $_SESSION['user_id'],
        $invoice_id
    ]);
    
    clampInvoiceAmounts($pdo, $invoice_id);
    
    // حذف عناصر الخدمة القديمة فقط (دون بنود المواد المستهلكة المرتبطة بـ material_sales)
    $stmt = $pdo->prepare("
        DELETE ii FROM invoice_items ii
        LEFT JOIN material_sales ms ON ms.invoice_item_id = ii.id
        WHERE ii.invoice_id = ? AND ms.id IS NULL
    ");
    $stmt->execute([$invoice_id]);
    
    $item_stmt = $pdo->prepare("
        INSERT INTO invoice_items (
            invoice_id, service_id, item_description, item_description_ar,
            quantity, unit_price, total_price, currency, created_by, updated_by, js_tooth, created_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
    ");
    
    foreach ($items as $item) {
        // جلب اسم الخدمة من قاعدة البيانات
        $service_name = $item['item_description'] ?? '';
        $service_name_ar = $item['item_description_ar'] ?? '';
        $stmt_service = $pdo->prepare("SELECT service_name, service_name_ar FROM services WHERE id = ? AND deleted_at IS NULL");
        $stmt_service->execute([$item['service_id']]);
        $service = $stmt_service->fetch(PDO::FETCH_ASSOC);
        if ($service) {
            $service_name = $service['service_name'];
            $service_name_ar = $service['service_name_ar'];
        }
        
        $item_stmt->execute([
            $invoice_id,
            $item['service_id'],
            $service_name,
            $service_name_ar,
            $item['quantity'],
            $item['unit_price'],
            $item['total'],
            getSystemSetting('default_currency', 'financial', 'USD'),
            $_SESSION['user_id'],
            $_SESSION['user_id'],
            $item['js_tooth']
        ]);
    }
    
    // تسجيل في سجل التدقيق
    logAudit($pdo, 'UPDATE', 'invoices', $invoice_id, null, [
        'invoice_id' => $invoice_id,
        'total_amount' => $total_amount,
        'new_status' => $new_status
    ]);
    
    // إنشاء سند قبض إذا تم إدخال مبلغ مدفوع جديد
    if ($new_paid_amount > 0) {
        $receipt_number = generateInvoiceNumber($pdo, 'receipts', 'RCP');
        $default_currency = getSystemSetting('default_currency', 'financial', 'USD');
        $row_doctor_id = function_exists('getInvoiceDoctorId') ? getInvoiceDoctorId($pdo, $invoice_id) : null;
        
        $stmt = $pdo->prepare("
            INSERT INTO receivables (
                receipt_number, batch_id, invoice_id, patient_id, doctor_id,
                amount_paid, paid_currency, amount_in_usd, exchange_rate,
                payment_date, method_id, reference_number, notes,
                status, transaction_type, created_by, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, CURDATE(), 
                (SELECT id FROM payment_methods WHERE is_active = 1 LIMIT 1),
                ?, 'تسديد عند تعديل الفاتورة', 'COMPLETED', 'PAYMENT', ?, NOW())
        ");
        $result = $stmt->execute([
            $receipt_number,
            generateBatchId(),
            $invoice_id,
            $patient_id,
            $row_doctor_id,
            $new_paid_amount,
            $default_currency,
            $new_paid_amount,
            $invoice_id,
            $_SESSION['user_id']
        ]);
    }
    
    // تعديل المواد المستهلكة (السعر محلي، الكمية تؤثر المخزون)
    if (!empty($_POST['mat_qty']) && is_array($_POST['mat_qty']) && function_exists('adjustInvoiceMaterial')) {
        foreach ($_POST['mat_qty'] as $msId => $q) {
            $price = isset($_POST['mat_price'][$msId]) ? (float)$_POST['mat_price'][$msId] : 0;
            adjustInvoiceMaterial($pdo, (int)$msId, (float)$q, $price, $_SESSION['user_id']);
        }
    }

    // إعادة حساب إجماليات الفاتورة بعد تعديل المواد
    $sumStmt = $pdo->prepare("SELECT COALESCE(SUM(total_price), 0) as sub FROM invoice_items WHERE invoice_id = ? AND deleted_at IS NULL");
    $sumStmt->execute([$invoice_id]);
    $newSubtotal = (float)$sumStmt->fetchColumn();
    $newTotal = $newSubtotal - $discount_amount + $tax_amount;
    $totalPaid = $current['paid_amount'] + $new_paid_amount;
    $newRemaining = max(0, $newTotal - $totalPaid);
    $newStatus = $newRemaining <= 0 ? 'PAID' : ($totalPaid > 0 ? 'PARTIAL' : 'ISSUED');
    $pdo->prepare("UPDATE invoices SET subtotal = ?, total_amount = ?, remaining_amount = ?, status = ? WHERE id = ?")
        ->execute([$newSubtotal, $newTotal, $newRemaining, $newStatus, $invoice_id]);

    // تحديث عمولة الطبيب (تقتطع المواد من الأساس حسب نوع النسبة)
    if (function_exists('createDoctorRevenue')) {
        createDoctorRevenue($pdo, $invoice_id);
    }

    $pdo->commit();
    
    showMessage('success', 'تم تحديث الفاتورة بنجاح');
    header('Location: view_invoice.php?id=' . $invoice_id);
    exit;
    
} catch (Exception $e) {
    error_log("Error updating invoice: " . $e->getMessage());
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    showMessage('danger', 'System error. Check logs.');
    header('Location: edit_invoice.php?id=' . $invoice_id);
    exit;
}
?>