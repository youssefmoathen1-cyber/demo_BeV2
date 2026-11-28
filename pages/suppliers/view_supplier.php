<?php
/**
 * صفحة عرض تفاصيل المورد - ClinicFlow System
 * الإصدار: 2.1.0
 * آخر تحديث: 2026-03-26
 */

// ==================== إعدادات الصفحة الأساسية ====================
require_once '../../config/config.php';

// التحقق من صلاحية العرض
checkPermission('suppliers', 'allow_view');

$supplier_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($supplier_id <= 0) {
    header('Location: suppliers.php');
    exit;
}

// ==================== دوال مساعدة ====================

/**
 * تنسيق العملة
 */
function formatCurrencyView($amount) {
    return number_format((float)$amount, 2, '.', ',') . ' USD';
}

/**
 * ترجمة نوع المورد
 */
function translateSupplierTypeView($type) {
    $translations = [
        'LAB'       => 'مخبر',
        'MATERIAL'  => 'مواد طبية',
        'EQUIPMENT' => 'معدات',
        'SERVICE'   => 'خدمات',
        'OTHER'     => 'أخرى'
    ];
    return $translations[$type] ?? $type;
}

/**
 * ترجمة حالة الفاتورة
 */
function translateInvoiceStatusView($status) {
    $translations = [
        'DRAFT'     => 'مسودة',
        'ISSUED'    => 'صادرة',
        'PARTIAL'   => 'مدفوعة جزئياً',
        'PAID'      => 'مدفوعة بالكامل',
        'OVERDUE'   => 'متأخرة',
        'CANCELLED' => 'ملغاة'
    ];
    return $translations[$status] ?? $status;
}

/**
 * تنسيق التاريخ بالعربية
 */
function formatDateArView($date) {
    if (empty($date)) return '-';
    $arabicMonths = ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'];
    $timestamp = strtotime($date);
    $day = date('j', $timestamp);
    $month = $arabicMonths[date('n', $timestamp) - 1];
    $year = date('Y', $timestamp);
    return $day . ' ' . $month . ' ' . $year;
}

// ==================== جلب بيانات المورد ====================
try {
    $stmt = $pdo->prepare("
        SELECT s.*,
               (SELECT COUNT(*) FROM supplier_invoices WHERE supplier_id = s.id AND deleted_at IS NULL) as invoices_count,
               (SELECT COALESCE(SUM(total_amount), 0) FROM supplier_invoices WHERE supplier_id = s.id AND deleted_at IS NULL) as total_amount,
               (SELECT COALESCE(SUM(paid_amount), 0) FROM supplier_invoices WHERE supplier_id = s.id AND deleted_at IS NULL) as total_paid,
               (SELECT COALESCE(SUM(remaining_amount), 0) FROM supplier_invoices WHERE supplier_id = s.id AND status NOT IN ('PAID', 'CANCELLED') AND deleted_at IS NULL) as total_due,
               u.full_name as created_by_name,
               u2.full_name as updated_by_name
        FROM suppliers s
        LEFT JOIN users u ON s.created_by = u.id
        LEFT JOIN users u2 ON s.updated_by = u2.id
        WHERE s.id = ? AND s.deleted_at IS NULL
    ");
    $stmt->execute([$supplier_id]);
    $supplier = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$supplier) {
        header('Location: suppliers.php');
        exit;
    }
    
    // جلب فواتير المورد
    $stmt = $pdo->prepare("
        SELECT * FROM supplier_invoices 
        WHERE supplier_id = ? AND deleted_at IS NULL
        ORDER BY invoice_date DESC, created_at DESC
        LIMIT 10
    ");
    $stmt->execute([$supplier_id]);
    $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
} catch (PDOException $e) {
    error_log("خطأ في جلب بيانات المورد: " . $e->getMessage());
    header('Location: suppliers.php');
    exit;
}

// معلومات العيادة
$clinic_info = getClinicInfo($pdo);

// ألوان نوع المورد
$typeColors = [
    'LAB' => ['bg' => '#e3f2fd', 'color' => '#1976d2', 'icon' => 'bi-flask'],
    'MATERIAL' => ['bg' => '#e8f5e9', 'color' => '#388e3c', 'icon' => 'bi-box'],
    'EQUIPMENT' => ['bg' => '#fff3e0', 'color' => '#f57c00', 'icon' => 'bi-tools'],
    'SERVICE' => ['bg' => '#f3e5f5', 'color' => '#7b1fa2', 'icon' => 'bi-briefcase'],
    'OTHER' => ['bg' => '#eceff1', 'color' => '#546e7a', 'icon' => 'bi-building']
];
$typeColor = $typeColors[$supplier['supplier_type']] ?? $typeColors['OTHER'];
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>عرض المورد | <?php echo htmlspecialchars($clinic_info['name_ar'] ?? 'ClinicFlow'); ?></title>
    
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.rtl.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@300;400;500;700&display=swap" rel="stylesheet">
</head>
<body>

<?php include '../../includes/header.php'; ?>

<div class="container-fluid py-4 px-3 px-md-4">
    
    
    <div class="row g-4">
        <!-- معلومات المورد -->
        <div class="col-lg-5">
            <div class="glass-card">
                <div class="p-4">
                    <div class="d-flex align-items-center gap-3 mb-4">
                        <div class="type-badge" style="background: <?php echo $typeColor['bg']; ?>; color: <?php echo $typeColor['color']; ?>;">
                            <i class="bi <?php echo $typeColor['icon']; ?>"></i>
                            <?php echo translateSupplierTypeView($supplier['supplier_type']); ?>
                        </div>
                        <div class="status-badge <?php echo $supplier['is_active'] ? 'status-active' : 'status-inactive'; ?>">
                            <i class="bi bi-<?php echo $supplier['is_active'] ? 'check-circle' : 'x-circle'; ?> me-1"></i>
                            <?php echo $supplier['is_active'] ? 'نشط' : 'غير نشط'; ?>
                        </div>
                    </div>
                    
                    <h5 class="mb-3"><i class="bi bi-info-circle me-2"></i> معلومات أساسية</h5>
                    
                    <div class="info-row">
                        <span class="info-label">رمز المورد:</span>
                        <span class="info-value fw-bold"><?php echo htmlspecialchars($supplier['supplier_code']); ?></span>
                    </div>
                    <div class="info-row">
                        <span class="info-label">الاسم (بالعربية):</span>
                        <span class="info-value"><?php echo htmlspecialchars($supplier['supplier_name_ar']); ?></span>
                    </div>
                    <?php if ($supplier['supplier_name']): ?>
                    <div class="info-row">
                        <span class="info-label">الاسم (بالإنجليزية):</span>
                        <span class="info-value"><?php echo htmlspecialchars($supplier['supplier_name']); ?></span>
                    </div>
                    <?php endif; ?>
                    <?php if ($supplier['contact_person']): ?>
                    <div class="info-row">
                        <span class="info-label">جهة الاتصال:</span>
                        <span class="info-value"><?php echo htmlspecialchars($supplier['contact_person']); ?></span>
                    </div>
                    <?php endif; ?>
                    
                    <h5 class="mb-3 mt-4"><i class="bi bi-telephone me-2"></i> معلومات الاتصال</h5>
                    
                    <?php if ($supplier['phone']): ?>
                    <div class="info-row">
                        <span class="info-label">الهاتف:</span>
                        <span class="info-value"><?php echo htmlspecialchars($supplier['phone']); ?></span>
                    </div>
                    <?php endif; ?>
                    <?php if ($supplier['mobile']): ?>
                    <div class="info-row">
                        <span class="info-label">المحمول:</span>
                        <span class="info-value"><?php echo htmlspecialchars($supplier['mobile']); ?></span>
                    </div>
                    <?php endif; ?>
                    <?php if ($supplier['email']): ?>
                    <div class="info-row">
                        <span class="info-label">البريد الإلكتروني:</span>
                        <span class="info-value">
                            <a href="mailto:<?php echo htmlspecialchars($supplier['email']); ?>">
                                <?php echo htmlspecialchars($supplier['email']); ?>
                            </a>
                        </span>
                    </div>
                    <?php endif; ?>
                    <?php if ($supplier['address']): ?>
                    <div class="info-row">
                        <span class="info-label">العنوان:</span>
                        <span class="info-value"><?php echo nl2br(htmlspecialchars($supplier['address'])); ?></span>
                    </div>
                    <?php endif; ?>
                    
                    <h5 class="mb-3 mt-4"><i class="bi bi-calculator me-2"></i> معلومات مالية</h5>
                    
                    <div class="info-row">
                        <span class="info-label">شروط الدفع:</span>
                        <span class="info-value"><?php echo $supplier['payment_terms']; ?> يوم</span>
                    </div>
                    <div class="info-row">
                        <span class="info-label">حد الائتمان:</span>
                        <span class="info-value"><?php echo $supplier['credit_limit'] > 0 ? formatCurrencyView($supplier['credit_limit']) : 'غير محدود'; ?></span>
                    </div>
                    <?php if ($supplier['tax_number']): ?>
                    <div class="info-row">
                        <span class="info-label">الرقم الضريبي:</span>
                        <span class="info-value"><?php echo htmlspecialchars($supplier['tax_number']); ?></span>
                    </div>
                    <?php endif; ?>
                    <?php if ($supplier['account_number']): ?>
                    <div class="info-row">
                        <span class="info-label">رقم الحساب البنكي:</span>
                        <span class="info-value"><?php echo htmlspecialchars($supplier['account_number']); ?></span>
                    </div>
                    <?php endif; ?>
                    
                    <?php if ($supplier['notes']): ?>
                    <h5 class="mb-3 mt-4"><i class="bi bi-file-text me-2"></i> ملاحظات</h5>
                    <div class="info-row">
                        <span class="info-value"><?php echo nl2br(htmlspecialchars($supplier['notes'])); ?></span>
                    </div>
                    <?php endif; ?>
                    
                    <div class="info-row mt-3">
                        <span class="info-label">تاريخ الإنشاء:</span>
                        <span class="info-value"><?php echo formatDateArView($supplier['created_at']); ?></span>
                    </div>
                    <?php if ($supplier['updated_at'] && $supplier['updated_at'] != $supplier['created_at']): ?>
                    <div class="info-row">
                        <span class="info-label">آخر تحديث:</span>
                        <span class="info-value"><?php echo formatDateArView($supplier['updated_at']); ?></span>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        
        <!-- الإحصائيات والفواتير -->
        <div class="col-lg-7">
            <!-- بطاقات الإحصائيات -->
            <div class="row g-3 mb-4">
                <div class="col-md-4">
                    <div class="glass-card">
                        <div class="p-3 text-center">
                            <i class="bi bi-receipt fs-1 text-primary"></i>
                            <div class="stat-number"><?php echo number_format($supplier['invoices_count']); ?></div>
                            <div class="text-muted">إجمالي الفواتير</div>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="glass-card">
                        <div class="p-3 text-center">
                            <i class="bi bi-cash-stack fs-1 text-success"></i>
                            <div class="stat-number"><?php echo formatCurrencyView($supplier['total_paid']); ?></div>
                            <div class="text-muted">المبالغ المدفوعة</div>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="glass-card">
                        <div class="p-3 text-center">
                            <i class="bi bi-clock-history fs-1 text-danger"></i>
                            <div class="stat-number <?php echo $supplier['total_due'] > 0 ? 'text-danger' : ''; ?>">
                                <?php echo formatCurrencyView($supplier['total_due']); ?>
                            </div>
                            <div class="text-muted">المبالغ المستحقة</div>
                        </div>
                    </div>
                </div>
            </div>
            
            <!-- فواتير المورد -->
            <div class="glass-card">
                <div class="p-3 border-bottom">
                    <div class="d-flex justify-content-between align-items-center">
                        <h5 class="mb-0"><i class="bi bi-receipt me-2"></i> فواتير المورد</h5>
                        <?php if (hasPermission('supplier_invoices', 'allow_add')): ?>
                        <a href="../supplier_invoices/add_supplier_invoice.php?supplier_id=<?php echo $supplier_id; ?>" class="btn btn-sm btn-primary">
                            <i class="bi bi-plus-lg me-1"></i> فاتورة جديدة
                        </a>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th>رقم الفاتورة</th>
                                <th>التاريخ</th>
                                <th>تاريخ الاستحقاق</th>
                                <th class="text-end">المبلغ</th>
                                <th class="text-end">المدفوع</th>
                                <th class="text-end">المتبقي</th>
                                <th>الحالة</th>
                            </thead>
                            <tbody>
                                <?php if (empty($invoices)): ?>
                                <tr>
                                    <td colspan="7" class="text-center py-4 text-muted">
                                        <i class="bi bi-receipt fs-3 d-block mb-2 opacity-50"></i>
                                        لا توجد فواتير لهذا المورد
                                    </td>
                                </tr>
                                <?php else: ?>
                                    <?php foreach ($invoices as $invoice): ?>
                                    <tr class="invoice-row" onclick="window.location='../supplier_invoices/view_supplier_invoice.php?id=<?php echo $invoice['id']; ?>'">
                                        <td>
                                            <strong><?php echo htmlspecialchars($invoice['invoice_number']); ?></strong>
                                        </td>
                                        <td><?php echo formatDateArView($invoice['invoice_date']); ?></td>
                                        <td class="<?php echo strtotime($invoice['due_date']) < time() && $invoice['remaining_amount'] > 0 ? 'text-danger' : ''; ?>">
                                            <?php echo formatDateArView($invoice['due_date']); ?>
                                        </td>
                                        <td class="text-end"><?php echo number_format($invoice['total_amount'], 2); ?> USD</td>
                                        <td class="text-end text-success"><?php echo number_format($invoice['paid_amount'], 2); ?> USD</td>
                                        <td class="text-end <?php echo $invoice['remaining_amount'] > 0 ? 'text-danger' : 'text-success'; ?>">
                                            <?php echo number_format($invoice['remaining_amount'], 2); ?> USD
                                        </td>
                                        <td>
                                            <span class="invoice-badge <?php 
                                                echo $invoice['status'] == 'PAID' ? 'bg-success-subtle text-success-emphasis' : 
                                                    ($invoice['status'] == 'OVERDUE' ? 'bg-danger-subtle text-danger-emphasis' : 
                                                    'bg-warning-subtle text-warning-emphasis'); 
                                            ?>">
                                                <?php echo translateInvoiceStatusView($invoice['status']); ?>
                                            </span>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if (count($invoices) >= 10): ?>
                    <div class="p-3 text-center border-top">
                        <a href="../supplier_invoices/supplier_invoices.php?supplier_id=<?php echo $supplier_id; ?>" class="btn btn-sm btn-outline-primary">
                            عرض جميع الفواتير <i class="bi bi-arrow-left me-1"></i>
                        </a>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
// منع انتشار حدث النقر من الأزرار إلى الصف
document.querySelectorAll('.invoice-row .btn').forEach(btn => {
    btn.addEventListener('click', function(e) {
        e.stopPropagation();
    });
});

// تأثيرات دخول العناصر
document.addEventListener('DOMContentLoaded', function() {
    const observer = new IntersectionObserver((entries) => {
        entries.forEach(entry => {
            if (entry.isIntersecting) {
                entry.target.style.opacity = '1';
                entry.target.style.transform = 'translateY(0)';
            }
        });
    }, { threshold: 0.1 });
    
    document.querySelectorAll('.glass-card').forEach(card => {
        card.style.opacity = '0';
        card.style.transform = 'translateY(20px)';
        card.style.transition = 'opacity 0.4s ease, transform 0.4s ease';
        observer.observe(card);
    });
});
</script>

<?php include '../../includes/footer.php'; ?>
</body>
</html>