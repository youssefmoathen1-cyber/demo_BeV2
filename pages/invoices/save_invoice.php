<?php
// pages/invoices/save_invoice.php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

// التحقق من الصلاحية
if (!hasPermission('invoices', 'allow_add')) {
    showMessage('danger', 'ليس لديك صلاحية لإضافة الفواتير');
    header('Location: invoices.php');
    exit;
}

// التحقق من CSRF
if (!isset($_POST['csrf_token']) || !validateCSRFToken($_POST['csrf_token'])) {
    showMessage('danger', 'طلب غير صالح');
    header('Location: invoices.php');
    exit;
}

// التحقق من البيانات
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: invoices.php');
    exit;
}

$action = $_POST['action'] ?? 'draft';
$patient_id = (int)($_POST['patient_id'] ?? 0);
$doctor_id = (int)($_POST['doctor_id'] ?? 0);
$invoice_date = $_POST['invoice_date'] ?? date('Y-m-d');
$due_date = $_POST['due_date'] ?? null;
$notes = cleanInput($_POST['notes'] ?? '');
$discount_percentage = (float)($_POST['discount_percentage'] ?? 0);
$service_ids = $_POST['service_id'] ?? [];
$quantities = $_POST['quantity'] ?? [];
$unit_prices = $_POST['unit_price'] ?? [];
$item_descriptions = $_POST['item_description'] ?? [];
$item_descriptions_ar = $_POST['item_description_ar'] ?? [];
$item_teeth = $_POST['js_tooth'] ?? [];

// التحقق من وجود مريض
if ($patient_id <= 0) {
    showMessage('danger', 'الرجاء اختيار المريض');
    header('Location: create_invoice.php');
    exit;
}

// التحقق من وجود خدمات
$hasValidService = false;
foreach ($service_ids as $sid) {
    if ($sid !== '' && $sid !== null) { $hasValidService = true; break; }
}
if (!$hasValidService) {
    showMessage('danger', 'الرجاء إضافة خدمة واحدة على الأقل');
    header('Location: create_invoice.php');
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
        'js_tooth' => $js_tooth !== '' ? $js_tooth : null
    ];
}

if ($subtotal <= 0) {
    showMessage('danger', 'المجموع الكلي يجب أن يكون أكبر من صفر');
    header('Location: create_invoice.php');
    exit;
}

$discount_amount = $subtotal * ($discount_percentage / 100);
$tax_rate = getSystemSetting('tax_rate', 'financial', 0);
$tax_amount = ($subtotal - $discount_amount) * ($tax_rate / 100);
$total_amount = $subtotal - $discount_amount + $tax_amount;

// إنشاء رقم فاتورة جديد
$invoice_number = generateInvoiceNumber($pdo, 'invoices', 'INV');

try {
    $pdo->beginTransaction();
    
    // إدراج الفاتورة
    $stmt = $pdo->prepare("
        INSERT INTO invoices (
            invoice_number, patient_id, doctor_id, invoice_date, due_date,
            subtotal, tax_amount, discount_amount, total_amount,
            paid_amount, remaining_amount, status, currency,
            discount_percentage, notes, created_by, updated_by, created_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
    ");
    
    $status = ($action === 'issue') ? 'ISSUED' : 'DRAFT';
    
$stmt->execute([
        $invoice_number,
        $patient_id,
        $doctor_id ?: null,
        $invoice_date,
        $due_date ?: null,
        $subtotal,
        $tax_amount,
        $discount_amount,
        $total_amount,
        0, // paid_amount
        $total_amount, // remaining_amount
        $status,
        getSystemSetting('default_currency', 'financial', 'USD'),
        $discount_percentage,
        $notes,
        $_SESSION['user_id'],
        $_SESSION['user_id']
    ]);
    
    $invoice_id = $pdo->lastInsertId();
    clampInvoiceAmounts($pdo, $invoice_id);
    
    // إدراج عناصر الفاتورة
    $item_stmt = $pdo->prepare("
        INSERT INTO invoice_items (
            invoice_id, service_id, item_description, item_description_ar,
            quantity, unit_price, total_price, currency, created_by, updated_by, js_tooth, created_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
    ");
    
    foreach ($items as $item) {
        // جلب اسم الخدمة
        $service_name = '';
        $service_name_ar = '';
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
    
    // استهلاك مواد الخدمات المسجلة عند تسجيل الفاتورة مباشرة (تسحب من المستودع/جدول المواد)
    $materialsTotal = 0.0;
    if (function_exists('consumeServiceMaterialsForDirectInvoice')) {
        $materialsTotal = consumeServiceMaterialsForDirectInvoice($pdo, $invoice_id, $_SESSION['user_id']);
    }
    if ($materialsTotal > 0) {
        $pdo->prepare("UPDATE invoices SET total_amount = total_amount + ?, remaining_amount = remaining_amount + ? WHERE id = ?")
            ->execute([$materialsTotal, $materialsTotal, $invoice_id]);
        $total_amount += $materialsTotal;
    }

    // تسجيل في سجل التدقيق
    logAudit($pdo, 'CREATE', 'invoices', $invoice_id, null, [
        'invoice_number' => $invoice_number,
        'patient_id' => $patient_id,
        'total_amount' => $total_amount,
        'status' => $status
    ]);
    
    // إنشاء سجل عمولة الطبيب إذا كانت الفاتورة صادرة ومرتبطة بزيارة
    if ($status === 'ISSUED') {
        $visitId = (int)($_POST['visit_id'] ?? 0);
        createDoctorRevenue($pdo, $invoice_id, $visitId ?: null);
    }
    
    $pdo->commit();

    // لا استقطاع تلقائي لرصيد تحت الحساب — يتم فقط بطلب صريح من المحاسب من صفحة الفاتورة
    $message = $action === 'issue' ? 'تم إصدار الفاتورة بنجاح' : 'تم حفظ الفاتورة كمسودة بنجاح';
    showMessage('success', $message);
    
    header('Location: view_invoice.php?id=' . $invoice_id);
    exit;
    
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log("Error saving invoice: " . $e->getMessage());
    showMessage('danger', 'حدث خطأ أثناء حفظ الفاتورة: ');
    header('Location: create_invoice.php');
    exit;
}
?>