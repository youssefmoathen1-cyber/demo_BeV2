<?php
/**
 * صفحة إدارة فواتير الموردين - ClinicFlow System
 * الإصدار: 2.2.0
 * آخر تحديث: 2026-03-26
 */

// ==================== إعدادات الصفحة الأساسية ====================
require_once '../../config/config.php';

// التحقق من صلاحية الوصول لفواتير الموردين
checkPermission('supplier_invoices', 'allow_view');

// ==================== دوال مساعدة ====================

/**
 * تنسيق العملة
 */
function formatCurrencySupplierInv($amount) {
    return number_format((float)$amount, 2, '.', ',') . ' USD';
}

/**
 * ترجمة حالة الفاتورة
 */
function translateInvoiceStatusSupplier($status) {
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
 * تحديد شارة حالة الفاتورة
 */
function getInvoiceStatusBadgeClassSupplier($status) {
    $classes = [
        'DRAFT'     => 'bg-secondary-subtle text-secondary-emphasis',
        'ISSUED'    => 'bg-info-subtle text-info-emphasis',
        'PARTIAL'   => 'bg-warning-subtle text-warning-emphasis',
        'PAID'      => 'bg-success-subtle text-success-emphasis',
        'OVERDUE'   => 'bg-danger-subtle text-danger-emphasis',
        'CANCELLED' => 'bg-dark-subtle text-dark-emphasis'
    ];
    return $classes[$status] ?? 'bg-light text-dark';
}

/**
 * ترجمة نوع المورد
 */
function translateSupplierTypeInv($type) {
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
 * تنسيق التاريخ بالعربية
 */
function formatDateArSupplierInv($date) {
    if (empty($date) || $date === '0000-00-00') return '-';
    
    $arabicMonths = ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 
                     'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'];
    
    $timestamp = strtotime($date);
    if (!$timestamp) return '-';
    
    $day = date('j', $timestamp);
    $month = $arabicMonths[date('n', $timestamp) - 1];
    $year = date('Y', $timestamp);
    
    return $day . ' ' . $month . ' ' . $year;
}

/**
 * حساب الأيام المتأخرة
 */
function getOverdueDaysSupplier($due_date) {
    if (empty($due_date)) return 0;
    $today = new DateTime();
    $due = new DateTime($due_date);
    $diff = $today->diff($due);
    $days = (int)$diff->format('%r%a');
    return $days > 0 ? $days : 0;
}

// ==================== معاملات الفلتر والبحث ====================
$status = $_GET['status'] ?? 'all';
$supplier_type = $_GET['supplier_type'] ?? 'all';
$supplier_id = isset($_GET['supplier_id']) ? (int)$_GET['supplier_id'] : 0;
$search = $_GET['search'] ?? '';
$date_from = $_GET['date_from'] ?? date('Y-m-01');
$date_to = $_GET['date_to'] ?? date('Y-m-d');
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$per_page = 20;
$offset = ($page - 1) * $per_page;

// ==================== استعلام جلب البيانات ====================
try {
    // بناء شروط WHERE بشكل منظم
    $where_conditions = ["si.deleted_at IS NULL"];
    $params = [];

    if (!isAdminOrAccountant()) {
        $where_conditions[] = "si.created_by = ?";
        $params[] = $_SESSION['user_id'];
    }

    // فلتر الحالة
    if ($status !== 'all') {
        $where_conditions[] = "si.status = ?";
        $params[] = strtoupper($status);
    }

    // فلتر نوع المورد
    if ($supplier_type !== 'all') {
        $where_conditions[] = "s.supplier_type = ?";
        $params[] = strtoupper($supplier_type);
    }

    // فلتر المورد المحدد
    if ($supplier_id > 0) {
        $where_conditions[] = "si.supplier_id = ?";
        $params[] = $supplier_id;
    }

    // فلتر البحث النصي
    if (!empty($search)) {
        $where_conditions[] = "(si.invoice_number LIKE ? OR s.supplier_name LIKE ? OR s.supplier_name_ar LIKE ? OR s.supplier_code LIKE ?)";
        $search_term = "%{$search}%";
        $params[] = $search_term;
        $params[] = $search_term;
        $params[] = $search_term;
        $params[] = $search_term;
    }

    // ✅ فلتر التاريخ - تم التحسين لضمان المقارنة الصحيحة
    if (!empty($date_from)) {
        $where_conditions[] = "DATE(si.invoice_date) >= DATE(?)";
        $params[] = $date_from;
    }

    if (!empty($date_to)) {
        $where_conditions[] = "DATE(si.invoice_date) <= DATE(?)";
        $params[] = $date_to;
    }

    $where_clause = implode(" AND ", $where_conditions);

    // جلب إجمالي السجلات للترقيم
    $count_stmt = $pdo->prepare("
        SELECT COUNT(*) as total
        FROM supplier_invoices si
        INNER JOIN suppliers s ON si.supplier_id = s.id
        WHERE {$where_clause}
    ");
    $count_stmt->execute($params);
    $total_records = $count_stmt->fetch(PDO::FETCH_ASSOC)['total'];
    $total_pages = ceil($total_records / $per_page);

    // جلب الفواتير مع ترتيب أولويات
    $stmt = $pdo->prepare("
        SELECT 
            si.id,
            si.invoice_number,
            si.invoice_date,
            si.due_date,
            si.subtotal,
            si.tax_amount,
            si.discount_amount,
            si.total_amount,
            si.paid_amount,
            si.remaining_amount,
            si.status,
            si.notes,
            si.created_at,
            s.id as supplier_id,
            s.supplier_code,
            s.supplier_name,
            s.supplier_name_ar,
            s.supplier_type,
            s.contact_person,
            s.phone,
            (SELECT COUNT(*) FROM supplier_invoice_items WHERE supplier_invoice_id = si.id) as items_count
        FROM supplier_invoices si
        INNER JOIN suppliers s ON si.supplier_id = s.id
        WHERE {$where_clause}
        ORDER BY 
            CASE 
                WHEN si.status = 'OVERDUE' THEN 1
                WHEN si.status = 'PARTIAL' THEN 2
                WHEN si.status = 'ISSUED' THEN 3
                ELSE 4
            END,
            si.due_date ASC,
            si.created_at DESC
        LIMIT ? OFFSET ?
    ");
    
    // ✅ إضافة معاملات LIMIT و OFFSET إلى نهاية مصفوفة المعاملات
    $params[] = $per_page;
    $params[] = $offset;
    $stmt->execute($params);
    $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
} catch (PDOException $e) {
    error_log("خطأ في جلب فواتير الموردين: " . $e->getMessage());
    $invoices = [];
    $total_records = 0;
    $total_pages = 0;
}

// ==================== جلب الإحصائيات ====================
try {
    // الإحصائيات الأساسية
    $stats_stmt = $pdo->prepare("
        SELECT 
            COUNT(*) as total,
            COALESCE(SUM(total_amount), 0) as total_amount,
            COALESCE(SUM(paid_amount), 0) as total_paid,
            COALESCE(SUM(remaining_amount), 0) as total_remaining,
            COUNT(CASE WHEN status = 'PAID' THEN 1 END) as paid_count,
            COUNT(CASE WHEN status = 'PARTIAL' THEN 1 END) as partial_count,
            COUNT(CASE WHEN status = 'OVERDUE' THEN 1 END) as overdue_count,
            COUNT(CASE WHEN status = 'ISSUED' THEN 1 END) as issued_count,
            COUNT(CASE WHEN status = 'DRAFT' THEN 1 END) as draft_count
        FROM supplier_invoices
        WHERE deleted_at IS NULL
    ");
    $stats_stmt->execute();
    $stats = $stats_stmt->fetch(PDO::FETCH_ASSOC);
    
    // إحصائيات حسب نوع المورد
    $type_stats_stmt = $pdo->prepare("
        SELECT 
            s.supplier_type,
            COUNT(si.id) as invoices_count,
            COALESCE(SUM(si.remaining_amount), 0) as total_due
        FROM supplier_invoices si
        INNER JOIN suppliers s ON si.supplier_id = s.id
        WHERE si.deleted_at IS NULL AND si.status NOT IN ('PAID', 'CANCELLED')
        GROUP BY s.supplier_type
    ");
    $type_stats_stmt->execute();
    $type_stats = $type_stats_stmt->fetchAll(PDO::FETCH_ASSOC);
    
} catch (PDOException $e) {
    error_log("خطأ في جلب إحصائيات فواتير الموردين: " . $e->getMessage());
    $stats = [
        'total' => 0, 'total_amount' => 0, 'total_paid' => 0, 'total_remaining' => 0,
        'paid_count' => 0, 'partial_count' => 0, 'overdue_count' => 0, 
        'issued_count' => 0, 'draft_count' => 0
    ];
    $type_stats = [];
}

// ==================== جلب قائمة الموردين للفلتر ====================
$suppliers_list = [];
try {
    $stmt = $pdo->prepare("
        SELECT id, supplier_code, supplier_name_ar, supplier_type 
        FROM suppliers 
        WHERE is_active = 1 AND deleted_at IS NULL
        ORDER BY supplier_name_ar
    ");
    $stmt->execute();
    $suppliers_list = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("خطأ في جلب قائمة الموردين: " . $e->getMessage());
}

// معلومات العيادة
$clinic_info = getClinicInfo($pdo);
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>📄 فواتير الموردين | <?php echo htmlspecialchars($clinic_info['name_ar'] ?? 'ClinicFlow'); ?></title>
    
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.rtl.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css" rel="stylesheet">

</head>
<body>

<?php include '../../includes/header.php'; ?>

<div class="container-fluid py-4 px-3 px-md-4">
    
    <!-- عنوان الصفحة -->

    <!-- بطاقات الإحصائيات -->
    <div class="row g-3 mb-4">
        <div class="col-6 col-md-4 col-lg-2">
            <div class="stats-card <?php echo $status == 'all' ? 'active' : ''; ?>" 
                 onclick="window.location='?status=all&supplier_type=<?php echo urlencode($supplier_type); ?>&search=<?php echo urlencode($search); ?>&date_from=<?php echo urlencode($date_from); ?>&date_to=<?php echo urlencode($date_to); ?>'">
                <div class="stats-number"><?php echo number_format($stats['total'] ?? 0); ?></div>
                <div class="stats-label">إجمالي الفواتير</div>
                <small class="text-muted"><?php echo formatCurrencySupplierInv($stats['total_amount'] ?? 0); ?></small>
            </div>
        </div>
        <div class="col-6 col-md-4 col-lg-2">
            <div class="stats-card <?php echo $status == 'PAID' ? 'active' : ''; ?>" 
                 onclick="window.location='?status=PAID&supplier_type=<?php echo urlencode($supplier_type); ?>&search=<?php echo urlencode($search); ?>&date_from=<?php echo urlencode($date_from); ?>&date_to=<?php echo urlencode($date_to); ?>'">
                <div class="stats-number"><?php echo number_format($stats['paid_count'] ?? 0); ?></div>
                <div class="stats-label">مدفوعة</div>
                <small class="text-success">مكتملة</small>
            </div>
        </div>
        <div class="col-6 col-md-4 col-lg-2">
            <div class="stats-card <?php echo $status == 'PARTIAL' ? 'active' : ''; ?>" 
                 onclick="window.location='?status=PARTIAL&supplier_type=<?php echo urlencode($supplier_type); ?>&search=<?php echo urlencode($search); ?>&date_from=<?php echo urlencode($date_from); ?>&date_to=<?php echo urlencode($date_to); ?>'">
                <div class="stats-number"><?php echo number_format($stats['partial_count'] ?? 0); ?></div>
                <div class="stats-label">مدفوعة جزئياً</div>
                <small class="text-warning">بحاجة متابعة</small>
            </div>
        </div>
        <div class="col-6 col-md-4 col-lg-2">
            <div class="stats-card <?php echo $status == 'OVERDUE' ? 'active' : ''; ?>" 
                 onclick="window.location='?status=OVERDUE&supplier_type=<?php echo urlencode($supplier_type); ?>&search=<?php echo urlencode($search); ?>&date_from=<?php echo urlencode($date_from); ?>&date_to=<?php echo urlencode($date_to); ?>'">
                <div class="stats-number"><?php echo number_format($stats['overdue_count'] ?? 0); ?></div>
                <div class="stats-label">متأخرة</div>
                <small class="text-danger"><?php echo formatCurrencySupplierInv($stats['total_remaining'] ?? 0); ?> مستحق</small>
            </div>
        </div>
        <div class="col-6 col-md-4 col-lg-2">
            <div class="stats-card <?php echo $status == 'ISSUED' ? 'active' : ''; ?>" 
                 onclick="window.location='?status=ISSUED&supplier_type=<?php echo urlencode($supplier_type); ?>&search=<?php echo urlencode($search); ?>&date_from=<?php echo urlencode($date_from); ?>&date_to=<?php echo urlencode($date_to); ?>'">
                <div class="stats-number"><?php echo number_format($stats['issued_count'] ?? 0); ?></div>
                <div class="stats-label">صادرة</div>
                <small class="text-info">غير مدفوعة</small>
            </div>
        </div>
        <div class="col-6 col-md-4 col-lg-2">
            <div class="stats-card">
                <div class="stats-number"><?php echo formatCurrencySupplierInv($stats['total_paid'] ?? 0); ?></div>
                <div class="stats-label">إجمالي المدفوع</div>
                <small class="text-success">للموردين</small>
            </div>
        </div>
    </div>

    <!-- فلتر البحث -->
    <div class="auto-filter-card no-print">
        <form method="GET" class="row g-3 align-items-end" id="filterForm">
            <div class="col-md-3">
                <label class="form-label text-muted">بحث</label>
                <input type="text" class="form-control bg-transparent" name="search" 
                       placeholder="رقم الفاتورة / اسم المورد" value="<?php echo htmlspecialchars($search); ?>">
            </div>
            <div class="col-md-2">
                <label class="form-label text-muted">الحالة</label>
                <select class="form-select bg-transparent" name="status">
                    <option value="all" <?php echo $status == 'all' ? 'selected' : ''; ?>>جميع الحالات</option>
                    <option value="PAID" <?php echo $status == 'PAID' ? 'selected' : ''; ?>>مدفوعة</option>
                    <option value="PARTIAL" <?php echo $status == 'PARTIAL' ? 'selected' : ''; ?>>مدفوعة جزئياً</option>
                    <option value="OVERDUE" <?php echo $status == 'OVERDUE' ? 'selected' : ''; ?>>متأخرة</option>
                    <option value="ISSUED" <?php echo $status == 'ISSUED' ? 'selected' : ''; ?>>صادرة</option>
                    <option value="DRAFT" <?php echo $status == 'DRAFT' ? 'selected' : ''; ?>>مسودة</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label text-muted">نوع المورد</label>
                <select class="form-select bg-transparent" name="supplier_type">
                    <option value="all" <?php echo $supplier_type == 'all' ? 'selected' : ''; ?>>جميع الأنواع</option>
                    <option value="LAB" <?php echo $supplier_type == 'LAB' ? 'selected' : ''; ?>>مخبر</option>
                    <option value="MATERIAL" <?php echo $supplier_type == 'MATERIAL' ? 'selected' : ''; ?>>مواد طبية</option>
                    <option value="EQUIPMENT" <?php echo $supplier_type == 'EQUIPMENT' ? 'selected' : ''; ?>>معدات</option>
                    <option value="SERVICE" <?php echo $supplier_type == 'SERVICE' ? 'selected' : ''; ?>>خدمات</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label text-muted">من تاريخ</label>
                <input type="date" class="form-control bg-transparent" name="date_from" value="<?php echo htmlspecialchars($date_from); ?>">
            </div>
            <div class="col-md-2">
                <label class="form-label text-muted">إلى تاريخ</label>
                <input type="date" class="form-control bg-transparent" name="date_to" value="<?php echo htmlspecialchars($date_to); ?>">
            </div>
            <div class="col-md-1">
                <div class="d-flex gap-2">
                    <button type="submit" class="btn btn-primary w-100">
                        <i class="bi bi-search me-1"></i> بحث
                    </button>
                </div>
            </div>
            <div class="col-md-12 mt-2">
                <a href="supplier_invoices.php" class="btn btn-light btn-sm">
                    <i class="bi bi-arrow-repeat me-1"></i> إعادة ضبط الفلاتر
                </a>
            </div>
        </form>
    </div>

    <!-- توزيع المستحقات حسب نوع المورد -->
    <?php if (!empty($type_stats)): ?>
    <div class="row mb-4">
        <div class="col-12">
            <div class="glass-card">
                <div class="p-3">
                    <h6 class="mb-3"><i class="bi bi-pie-chart me-2"></i> توزيع المستحقات حسب نوع المورد</h6>
                    <div class="d-flex flex-wrap gap-3">
                        <?php 
                        $total_due = array_sum(array_column($type_stats, 'total_due'));
                        foreach ($type_stats as $stat):
                            $percentage = $total_due > 0 ? ($stat['total_due'] / $total_due) * 100 : 0;
                            $type_name = translateSupplierTypeInv($stat['supplier_type']);
                            $type_class = match($stat['supplier_type']) {
                                'LAB' => 'bg-info',
                                'MATERIAL' => 'bg-success',
                                'EQUIPMENT' => 'bg-warning',
                                'SERVICE' => 'bg-primary',
                                default => 'bg-secondary'
                            };
                        ?>
                        <div class="flex-grow-1" style="min-width: 150px;">
                            <div class="d-flex justify-content-between mb-1">
                                <span>
                                    <span class="type-badge <?php echo $type_class; ?> text-white"><?php echo $type_name; ?></span>
                                </span>
                                <span class="small"><?php echo number_format($percentage, 1); ?>%</span>
                            </div>
                            <div class="progress" style="height: 8px;">
                                <div class="progress-bar <?php echo $type_class; ?>" style="width: <?php echo $percentage; ?>%;"></div>
                            </div>
                            <div class="d-flex justify-content-between mt-1">
                                <small class="text-muted"><?php echo $stat['invoices_count']; ?> فاتورة</small>
                                <small><?php echo formatCurrencySupplierInv($stat['total_due']); ?></small>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- جدول الفواتير -->
    <div class="glass-card">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="border-bottom">
                    <tr>
                        <th class="py-3">رقم الفاتورة</th>
                        <th class="py-3">المورد</th>
                        <th class="py-3">النوع</th>
                        <th class="py-3">تاريخ الفاتورة</th>
                        <th class="py-3">تاريخ الاستحقاق</th>
                        <th class="py-3 text-end">المبلغ</th>
                        <th class="py-3 text-end">المدفوع</th>
                        <th class="py-3 text-end">المتبقي</th>
                        <th class="py-3">الحالة</th>
                        <th class="py-3">البنود</th>
                        <th class="py-3 text-center">الإجراءات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($invoices)): ?>
                    <tr>
                        <td colspan="11" class="text-center py-5">
                            <div class="empty-state">
                                <i class="bi bi-receipt"></i>
                                <h6>لا توجد فواتير</h6>
                                <p class="text-muted">لم يتم العثور على فواتير تطابق معايير البحث</p>
                                <?php if (hasPermission('supplier_invoices', 'allow_add')): ?>
                                <a href="add_supplier_invoice.php" class="btn btn-primary mt-2">
                                    <i class="bi bi-plus-lg me-1"></i> إضافة فاتورة جديدة
                                </a>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php else: ?>
                        <?php foreach ($invoices as $invoice): 
                            $overdue_days = getOverdueDaysSupplier($invoice['due_date'] ?? '');
                            $is_overdue = $invoice['status'] == 'OVERDUE' || ($invoice['status'] != 'PAID' && $overdue_days > 0 && ($invoice['remaining_amount'] ?? 0) > 0);
                            $type_class = match($invoice['supplier_type'] ?? 'OTHER') {
                                'LAB' => 'bg-info',
                                'MATERIAL' => 'bg-success',
                                'EQUIPMENT' => 'bg-warning',
                                'SERVICE' => 'bg-primary',
                                default => 'bg-secondary'
                            };
                        ?>
                        <tr class="invoice-row" onclick="window.location='view_supplier_invoice.php?id=<?php echo $invoice['id']; ?>'">
                            <td class="py-3">
                                <strong><?php echo htmlspecialchars($invoice['invoice_number'] ?? ''); ?></strong>
                            </td>
                            <td class="py-3">
                                <div><?php echo htmlspecialchars($invoice['supplier_name_ar'] ?: ($invoice['supplier_name'] ?? '')); ?></div>
                                <small class="text-muted"><?php echo htmlspecialchars($invoice['supplier_code'] ?? ''); ?></small>
                            </td>
                            <td class="py-3">
                                <span class="type-badge <?php echo $type_class; ?> text-white">
                                    <?php echo translateSupplierTypeInv($invoice['supplier_type'] ?? 'OTHER'); ?>
                                </span>
                            </td>
                            <td class="py-3"><?php echo formatDateArSupplierInv($invoice['invoice_date'] ?? ''); ?></td>
                            <td class="py-3 <?php echo $is_overdue ? 'text-danger fw-bold' : ''; ?>">
                                <?php echo formatDateArSupplierInv($invoice['due_date'] ?? ''); ?>
                                <?php if ($is_overdue && ($invoice['status'] ?? '') != 'PAID'): ?>
                                    <br><small class="text-danger">(متأخرة <?php echo $overdue_days; ?> يوم)</small>
                                <?php endif; ?>
                            </td>
                            <td class="py-3 text-end amount-cell"><?php echo formatCurrencySupplierInv($invoice['total_amount'] ?? 0); ?></td>
                            <td class="py-3 text-end amount-cell text-success"><?php echo formatCurrencySupplierInv($invoice['paid_amount'] ?? 0); ?></td>
                            <td class="py-3 text-end amount-cell <?php echo ($invoice['remaining_amount'] ?? 0) > 0 ? 'text-danger' : 'text-success'; ?>">
                                <?php echo formatCurrencySupplierInv($invoice['remaining_amount'] ?? 0); ?>
                            </td>
                            <td class="py-3">
                                <span class="invoice-badge <?php echo getInvoiceStatusBadgeClassSupplier($invoice['status'] ?? 'DRAFT'); ?>">
                                    <?php echo translateInvoiceStatusSupplier($invoice['status'] ?? 'DRAFT'); ?>
                                </span>
                            </td>
                            <td class="py-3 text-center">
                                <span class="system-badge disabled"><?php echo $invoice['items_count'] ?? 0; ?></span>
                            </td>
                            <td class="py-3 text-center">
                                <div class="d-flex justify-content-center gap-1">
                                    <a href="view_supplier_invoice.php?id=<?php echo $invoice['id']; ?>" class="btn btn-sm btn-outline-primary btn-action" title="عرض" onclick="event.stopPropagation()">
                                        <i class="bi bi-eye"></i>
                                    </a>
                                    <?php if (hasPermission('supplier_invoices', 'allow_edit') && ($invoice['status'] ?? '') != 'PAID' && ($invoice['status'] ?? '') != 'CANCELLED'): ?>
                                    <a href="edit_supplier_invoice.php?id=<?php echo $invoice['id']; ?>" class="btn btn-sm btn-outline-warning btn-action" title="تعديل" onclick="event.stopPropagation()">
                                        <i class="bi bi-pencil"></i>
                                    </a>
                                    <?php endif; ?>
                                    <?php if (($invoice['remaining_amount'] ?? 0) > 0 && hasPermission('payments', 'allow_add')): ?>
                                    <a href="../payments/add.php?supplier_invoice_id=<?php echo $invoice['id']; ?>&type=supplier" class="btn btn-sm btn-outline-success btn-action" title="تسجيل دفعة" onclick="event.stopPropagation()">
                                        <i class="bi bi-cash"></i>
                                    </a>
                                    <?php endif; ?>
                                    <?php if (hasPermission('supplier_invoices', 'allow_delete') && ($invoice['status'] ?? '') == 'DRAFT'): ?>
                                    <button class="btn btn-sm btn-outline-danger btn-action" onclick="event.stopPropagation(); deleteInvoice(<?php echo $invoice['id']; ?>, '<?php echo htmlspecialchars($invoice['invoice_number'] ?? ''); ?>')" title="حذف">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                    <?php endif; ?>
                                </div>
                              </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
              </table>
        </div>

        <!-- ترقيم الصفحات -->
        <?php if ($total_pages > 1): ?>
        <div class="d-flex justify-content-between align-items-center p-3 border-top">
            <div class="text-muted small">
                عرض <?php echo min($offset + 1, $total_records); ?> - <?php echo min($offset + $per_page, $total_records); ?> من <?php echo number_format($total_records); ?> فاتورة
            </div>
            <nav>
                <ul class="pagination pagination-sm mb-0">
                    <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>">
                        <a class="page-link" href="?<?php echo http_build_query(array_merge($_GET, ['page' => $page - 1])); ?>">
                            <i class="bi bi-chevron-right"></i>
                        </a>
                    </li>
                    <?php
                    $start_page = max(1, $page - 2);
                    $end_page = min($total_pages, $page + 2);
                    for ($i = $start_page; $i <= $end_page; $i++):
                    ?>
                    <li class="page-item <?php echo $i == $page ? 'active' : ''; ?>">
                        <a class="page-link" href="?<?php echo http_build_query(array_merge($_GET, ['page' => $i])); ?>"><?php echo $i; ?></a>
                    </li>
                    <?php endfor; ?>
                    <li class="page-item <?php echo $page >= $total_pages ? 'disabled' : ''; ?>">
                        <a class="page-link" href="?<?php echo http_build_query(array_merge($_GET, ['page' => $page + 1])); ?>">
                            <i class="bi bi-chevron-left"></i>
                        </a>
                    </li>
                </ul>
            </nav>
        </div>
        <?php endif; ?>
    </div>

</div>


<script>
const CSRF_TOKEN = '<?php echo generateCSRFToken(); ?>';

/**
 * حذف فاتورة مورد
 */
function deleteInvoice(id, invoiceNumber) {
    if (confirm(`هل أنت متأكد من حذف الفاتورة ${invoiceNumber}؟\nلا يمكن التراجع عن هذا الإجراء.`)) {
        $.ajax({
            url: 'delete_supplier_invoice.php',
            type: 'POST',
            data: { id: id, csrf_token: CSRF_TOKEN },
            dataType: 'json',
            success: function(response) {
                if (response.success) {
                    location.reload();
                } else {
                    alert('حدث خطأ: ' + (response.message || 'لم يتم حذف الفاتورة'));
                }
            },
            error: function() {
                alert('حدث خطأ في الاتصال بالخادم');
            }
        });
    }
}

/**
 * تأثيرات دخول العناصر
 */
document.addEventListener('DOMContentLoaded', function() {
    const observer = new IntersectionObserver((entries) => {
        entries.forEach(entry => {
            if (entry.isIntersecting) {
                entry.target.style.opacity = '1';
                entry.target.style.transform = 'translateY(0)';
            }
        });
    }, { threshold: 0.1 });

    document.querySelectorAll('.glass-card, .stats-card').forEach(card => {
        card.style.opacity = '0';
        card.style.transform = 'translateY(20px)';
        card.style.transition = 'opacity 0.4s ease, transform 0.4s ease';
        observer.observe(card);
    });
});

// منع انتشار حدث النقر من الأزرار إلى الصف
document.querySelectorAll('.invoice-row .btn').forEach(btn => {
    btn.addEventListener('click', function(e) {
        e.stopPropagation();
    });
});

// التأكد من صحة نطاق التاريخ
document.getElementById('filterForm')?.addEventListener('submit', function(e) {
    let dateFrom = document.querySelector('[name="date_from"]').value;
    let dateTo = document.querySelector('[name="date_to"]').value;
    
    if (dateFrom && dateTo && dateFrom > dateTo) {
        e.preventDefault();
        alert('تاريخ "من" يجب أن يكون أقل من أو يساوي تاريخ "إلى"');
    }
});
</script>

<?php include '../../includes/footer.php'; ?>
</body>
</html>