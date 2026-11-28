<?php
/**
 * صفحة عرض تفاصيل فاتورة المورد - ClinicFlow System
 * الإصدار: 1.0.0
 * آخر تحديث: 2026-03-26
 */

require_once '../../config/config.php';

// التحقق من صلاحية العرض
checkPermission('supplier_invoices', 'allow_view');

$invoice_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($invoice_id <= 0) {
    $_SESSION['error'] = 'رقم الفاتورة غير صحيح';
    header('Location: supplier_invoices.php');
    exit;
}

// جلب بيانات الفاتورة
try {
    $stmt = $pdo->prepare("
        SELECT 
            si.*,
            s.supplier_code,
            s.supplier_name,
            s.supplier_name_ar,
            s.supplier_type,
            s.contact_person,
            s.phone,
            s.email,
            s.address,
            s.tax_number,
            u.username as created_by_name
        FROM supplier_invoices si
        INNER JOIN suppliers s ON si.supplier_id = s.id
        LEFT JOIN users u ON si.created_by = u.id
        WHERE si.id = ? AND si.deleted_at IS NULL
    ");
    $stmt->execute([$invoice_id]);
    $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$invoice) {
        $_SESSION['error'] = 'الفاتورة غير موجودة';
        header('Location: supplier_invoices.php');
        exit;
    }
    
    // جلب بنود الفاتورة
    $items_stmt = $pdo->prepare("
        SELECT * FROM supplier_invoice_items 
        WHERE supplier_invoice_id = ?
        ORDER BY id
    ");
    $items_stmt->execute([$invoice_id]);
    $items = $items_stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // جلب سجل المدفوعات
    $payments_stmt = $pdo->prepare("
        SELECT 
            p.*,
            u.username as created_by_name,
            pt.type_name_ar as payment_type_name
        FROM payments p
        LEFT JOIN users u ON p.created_by = u.id
        LEFT JOIN payment_types pt ON p.payment_type_id = pt.id
        WHERE p.source_type = 'SUPPLIER' AND p.source_id = ?
        ORDER BY p.payment_date DESC, p.created_at DESC
    ");
    $payments_stmt->execute([$invoice_id]);
    $payments = $payments_stmt->fetchAll(PDO::FETCH_ASSOC);
    
} catch (PDOException $e) {
    error_log("خطأ في جلب بيانات الفاتورة: " . $e->getMessage());
    $_SESSION['error'] = 'حدث خطأ في تحميل البيانات';
    header('Location: supplier_invoices.php');
    exit;
}

// ==================== دوال مساعدة ====================

function getStatusBadgeClass($status) {
    $classes = [
        'DRAFT' => 'system-badge disabled',
        'ISSUED' => 'system-badge info',
        'PARTIAL' => 'system-badge pending',
        'PAID' => 'system-badge active',
        'OVERDUE' => 'system-badge inactive',
        'CANCELLED' => 'system-badge disabled'
    ];
    return $classes[$status] ?? 'system-badge disabled';
}

function getStatusText($status) {
    $texts = [
        'DRAFT' => 'مسودة',
        'ISSUED' => 'صادرة',
        'PARTIAL' => 'مدفوعة جزئياً',
        'PAID' => 'مدفوعة بالكامل',
        'OVERDUE' => 'متأخرة',
        'CANCELLED' => 'ملغاة'
    ];
    return $texts[$status] ?? $status;
}

function getSupplierTypeBadgeClass($type) {
    $classes = [
        'LAB' => 'system-badge info',
        'MATERIAL' => 'system-badge active',
        'EQUIPMENT' => 'system-badge pending',
        'SERVICE' => 'system-badge info',
        'OTHER' => 'system-badge disabled'
    ];
    return $classes[$type] ?? 'system-badge disabled';
}

function getSupplierTypeText($type) {
    $texts = [
        'LAB' => 'مخبر',
        'MATERIAL' => 'مواد طبية',
        'EQUIPMENT' => 'معدات',
        'SERVICE' => 'خدمات',
        'OTHER' => 'أخرى'
    ];
    return $texts[$type] ?? $type;
}

// معلومات العيادة
$clinic_info = getClinicInfo($pdo);

// حساب الأيام المتأخرة
$overdue_days = 0;
if ($invoice['status'] != 'PAID' && $invoice['status'] != 'CANCELLED') {
    $today = new DateTime();
    $due_date = new DateTime($invoice['due_date']);
    $diff = $today->diff($due_date);
    $overdue_days = (int)$diff->format('%r%a');
    $overdue_days = $overdue_days > 0 ? $overdue_days : 0;
}
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>عرض فاتورة المورد | <?php echo htmlspecialchars($clinic_info['name_ar'] ?? 'ClinicFlow'); ?></title>
    
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.rtl.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@300;400;500;700&display=swap" rel="stylesheet">
    

</head>
<body>

<?php include '../../includes/header.php'; ?>

<div class="container-fluid py-4 px-3 px-md-4">
    

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
// تحسين الطباعة
window.onbeforeprint = function() {
    document.querySelectorAll('.no-print').forEach(el => el.style.display = 'none');
};

window.onafterprint = function() {
    document.querySelectorAll('.no-print').forEach(el => el.style.display = '');
};
</script>

<?php include '../../includes/footer.php'; ?>
</body>
</html>