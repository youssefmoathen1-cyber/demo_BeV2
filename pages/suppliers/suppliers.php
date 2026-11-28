<?php
/**
 * صفحة إدارة الموردين - ClinicFlow System
 * الإصدار: 2.1.0
 * آخر تحديث: 2026-03-26
 */

// ==================== إعدادات الصفحة الأساسية ====================
require_once '../../config/config.php';

// التحقق من صلاحية الوصول للموردين
checkPermission('suppliers', 'allow_view');

// ==================== دوال مساعدة ====================

/**
 * تنسيق العملة
 */
function formatCurrencySupplier($amount) {
    global $pdo;
    $symbol = getSystemSetting('currency_symbol', 'financial', '$');
    return number_format((float)$amount, 2, '.', ',') . ' ' . $symbol;
}

/**
 * ترجمة نوع المورد
 */
function translateSupplierType($type) {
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
 * تحديد شارة نوع المورد
 */
function getSupplierTypeBadgeClass($type) {
    $classes = [
        'LAB'       => 'bg-info-subtle text-info-emphasis',
        'MATERIAL'  => 'bg-success-subtle text-success-emphasis',
        'EQUIPMENT' => 'bg-warning-subtle text-warning-emphasis',
        'SERVICE'   => 'bg-primary-subtle text-primary-emphasis',
        'OTHER'     => 'bg-secondary-subtle text-secondary-emphasis'
    ];
    return $classes[$type] ?? 'bg-light text-dark';
}

/**
 * ترجمة حالة المورد
 */
function translateSupplierStatus($is_active) {
    return $is_active ? 'نشط' : 'غير نشط';
}

/**
 * تحديد شارة حالة المورد
 */
function getSupplierStatusBadgeClass($is_active) {
    return $is_active ? 'bg-success-subtle text-success-emphasis' : 'bg-danger-subtle text-danger-emphasis';
}

/**
 * تنسيق التاريخ بالعربية
 */
function formatDateArSupplier($date) {
    if (empty($date)) return '-';
    $arabicMonths = ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'];
    $timestamp = strtotime($date);
    $day = date('j', $timestamp);
    $month = $arabicMonths[date('n', $timestamp) - 1];
    $year = date('Y', $timestamp);
    return $day . ' ' . $month . ' ' . $year;
}

// ==================== معاملات الفلتر والبحث ====================
$type = $_GET['type'] ?? 'all';
$status = $_GET['status'] ?? 'all';
$search = $_GET['search'] ?? '';
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$per_page = 20;
$offset = ($page - 1) * $per_page;

// بناء استعلام الفلتر
$where_conditions = [];
$params = [];

if ($type !== 'all') {
    $where_conditions[] = "supplier_type = ?";
    $params[] = strtoupper($type);
}

if ($status !== 'all') {
    $is_active = ($status == 'active') ? 1 : 0;
    $where_conditions[] = "is_active = ?";
    $params[] = $is_active;
}

if (!empty($search)) {
    $where_conditions[] = "(supplier_code LIKE ? OR supplier_name LIKE ? OR supplier_name_ar LIKE ? OR contact_person LIKE ? OR phone LIKE ? OR email LIKE ?)";
    $search_term = "%{$search}%";
    $params[] = $search_term;
    $params[] = $search_term;
    $params[] = $search_term;
    $params[] = $search_term;
    $params[] = $search_term;
    $params[] = $search_term;
}

$where_clause = !empty($where_conditions) ? "WHERE " . implode(" AND ", $where_conditions) : "";

// جلب إجمالي السجلات للترقيم
try {
    $count_stmt = $pdo->prepare("
        SELECT COUNT(*) as total
        FROM suppliers
        {$where_clause}
    ");
    $count_stmt->execute($params);
    $total_records = $count_stmt->fetch(PDO::FETCH_ASSOC)['total'];
    $total_pages = ceil($total_records / $per_page);

    // جلب الموردين
    $stmt = $pdo->prepare("
        SELECT 
            s.*,
            (SELECT COUNT(*) FROM supplier_invoices WHERE supplier_id = s.id) as invoices_count,
            (SELECT COALESCE(SUM(remaining_amount), 0) FROM supplier_invoices WHERE supplier_id = s.id AND status NOT IN ('PAID', 'CANCELLED')) as total_remaining
        FROM suppliers s
        {$where_clause}
        ORDER BY s.supplier_name ASC
        LIMIT ? OFFSET ?
    ");
    $params[] = $per_page;
    $params[] = $offset;
    $stmt->execute($params);
    $suppliers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
} catch (PDOException $e) {
    error_log("خطأ في جلب الموردين: " . $e->getMessage());
    $suppliers = [];
    $total_records = 0;
    $total_pages = 0;
}

// جلب إحصائيات سريعة
try {
    $stats_stmt = $pdo->prepare("
        SELECT 
            COUNT(*) as total,
            COUNT(CASE WHEN supplier_type = 'LAB' THEN 1 END) as labs,
            COUNT(CASE WHEN supplier_type = 'MATERIAL' THEN 1 END) as materials,
            COUNT(CASE WHEN supplier_type = 'EQUIPMENT' THEN 1 END) as equipment,
            COUNT(CASE WHEN supplier_type = 'SERVICE' THEN 1 END) as services,
            COUNT(CASE WHEN is_active = 1 THEN 1 END) as active,
            COUNT(CASE WHEN is_active = 0 THEN 1 END) as inactive
        FROM suppliers
    ");
    $stats_stmt->execute();
    $stats = $stats_stmt->fetch(PDO::FETCH_ASSOC);
    
} catch (PDOException $e) {
    error_log("خطأ في جلب إحصائيات الموردين: " . $e->getMessage());
    $stats = ['total' => 0, 'labs' => 0, 'materials' => 0, 'equipment' => 0, 'services' => 0, 'active' => 0, 'inactive' => 0];
}

// معلومات العيادة
$clinic_info = getClinicInfo($pdo);
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>🏭 إدارة الموردين | <?php echo htmlspecialchars($clinic_info['name_ar'] ?? 'ClinicFlow'); ?></title>
    <!-- المكتبات الخارجية -->
</head>
<body>

<?php include '../../includes/header.php'; ?>

<div class="container-fluid py-4 px-3 px-md-4">
    
    <!-- عنوان الصفحة -->

    <!-- بطاقات الإحصائيات -->
    <div class="row g-3 mb-4">
        <div class="col-6 col-md-4 col-lg-2">
            <div class="stats-card <?php echo $type == 'all' ? 'active' : ''; ?>" onclick="window.location='?type=all&<?php echo http_build_query(array_filter(['status'=>$status, 'search'=>$search])); ?>'">
                <div class="stats-number"><?php echo number_format($stats['total'] ?? 0); ?></div>
                <div class="stats-label">إجمالي الموردين</div>
            </div>
        </div>
        <div class="col-6 col-md-4 col-lg-2">
            <div class="stats-card <?php echo $type == 'LAB' ? 'active' : ''; ?>" onclick="window.location='?type=LAB&<?php echo http_build_query(array_filter(['status'=>$status, 'search'=>$search])); ?>'">
                <div class="stats-number"><?php echo number_format($stats['labs'] ?? 0); ?></div>
                <div class="stats-label">مخابر</div>
                <small class="text-info">مختبرات التحاليل والأسنان</small>
            </div>
        </div>
        <div class="col-6 col-md-4 col-lg-2">
            <div class="stats-card <?php echo $type == 'MATERIAL' ? 'active' : ''; ?>" onclick="window.location='?type=MATERIAL&<?php echo http_build_query(array_filter(['status'=>$status, 'search'=>$search])); ?>'">
                <div class="stats-number"><?php echo number_format($stats['materials'] ?? 0); ?></div>
                <div class="stats-label">مواد طبية</div>
                <small class="text-success">مستلزمات طبية</small>
            </div>
        </div>
        <div class="col-6 col-md-4 col-lg-2">
            <div class="stats-card <?php echo $type == 'EQUIPMENT' ? 'active' : ''; ?>" onclick="window.location='?type=EQUIPMENT&<?php echo http_build_query(array_filter(['status'=>$status, 'search'=>$search])); ?>'">
                <div class="stats-number"><?php echo number_format($stats['equipment'] ?? 0); ?></div>
                <div class="stats-label">معدات</div>
                <small class="text-warning">أجهزة ومعدات</small>
            </div>
        </div>
        <div class="col-6 col-md-4 col-lg-2">
            <div class="stats-card <?php echo $type == 'SERVICE' ? 'active' : ''; ?>" onclick="window.location='?type=SERVICE&<?php echo http_build_query(array_filter(['status'=>$status, 'search'=>$search])); ?>'">
                <div class="stats-number"><?php echo number_format($stats['services'] ?? 0); ?></div>
                <div class="stats-label">خدمات</div>
                <small class="text-primary">خدمات خارجية</small>
            </div>
        </div>
        <div class="col-6 col-md-4 col-lg-2">
            <div class="stats-card <?php echo $status == 'active' ? 'active' : ''; ?>" onclick="window.location='?status=active&<?php echo http_build_query(array_filter(['type'=>$type, 'search'=>$search])); ?>'">
                <div class="stats-number"><?php echo number_format($stats['active'] ?? 0); ?></div>
                <div class="stats-label">نشط</div>
                <small class="text-success">موردين نشطين</small>
            </div>
        </div>
    </div>

    <!-- فلتر البحث -->
    <div class="auto-filter-card no-print">
        <form method="GET" class="row g-3 align-items-end">
            <div class="col-md-4">
                <label class="form-label text-muted">بحث</label>
                <input type="text" class="form-control bg-transparent" name="search" 
                       placeholder="رمز المورد / الاسم / رقم الهاتف / البريد" value="<?php echo htmlspecialchars($search); ?>">
            </div>
            <div class="col-md-3">
                <label class="form-label text-muted">نوع المورد</label>
                <select class="form-select bg-transparent" name="type">
                    <option value="all" <?php echo $type == 'all' ? 'selected' : ''; ?>>جميع الأنواع</option>
                    <option value="LAB" <?php echo $type == 'LAB' ? 'selected' : ''; ?>>مخبر</option>
                    <option value="MATERIAL" <?php echo $type == 'MATERIAL' ? 'selected' : ''; ?>>مواد طبية</option>
                    <option value="EQUIPMENT" <?php echo $type == 'EQUIPMENT' ? 'selected' : ''; ?>>معدات</option>
                    <option value="SERVICE" <?php echo $type == 'SERVICE' ? 'selected' : ''; ?>>خدمات</option>
                    <option value="OTHER" <?php echo $type == 'OTHER' ? 'selected' : ''; ?>>أخرى</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label text-muted">الحالة</label>
                <select class="form-select bg-transparent" name="status">
                    <option value="all" <?php echo $status == 'all' ? 'selected' : ''; ?>>جميع الحالات</option>
                    <option value="active" <?php echo $status == 'active' ? 'selected' : ''; ?>>نشط</option>
                    <option value="inactive" <?php echo $status == 'inactive' ? 'selected' : ''; ?>>غير نشط</option>
                </select>
            </div>
            <div class="col-md-3">
                <div class="d-flex gap-2">
                    <button type="submit" class="btn btn-primary flex-grow-1">
                        <i class="bi bi-search me-1"></i> بحث
                    </button>
                    <a href="suppliers.php" class="btn btn-light">
                        <i class="bi bi-arrow-repeat me-1"></i> إعادة ضبط
                    </a>
                </div>
            </div>
        </form>
    </div>

    <!-- جدول الموردين -->
    <div class="glass-card">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="border-bottom">
                    <tr>
                        <th class="py-3">الرمز</th>
                        <th class="py-3">اسم المورد</th>
                        <th class="py-3">نوع المورد</th>
                        <th class="py-3">جهة الاتصال</th>
                        <th class="py-3">الهاتف</th>
                        <th class="py-3">البريد الإلكتروني</th>
                        <th class="py-3 text-end">الفواتير</th>
                        <th class="py-3 text-end">المستحقات</th>
                        <th class="py-3">الحالة</th>
                        <th class="py-3 text-center">الإجراءات</th>
                    </thead>
                <tbody>
                    <?php if (empty($suppliers)): ?>
                    <tr>
                        <td colspan="10" class="text-center py-5">
                            <div class="empty-state">
                                <i class="bi bi-truck"></i>
                                <h6>لا توجد موردين</h6>
                                <p class="text-muted">لم يتم العثور على موردين تطابق معايير البحث</p>
                                <?php if (hasPermission('suppliers', 'allow_add')): ?>
                                <a href="add_supplier.php" class="btn btn-primary mt-2">
                                    <i class="bi bi-plus-lg me-1"></i> إضافة مورد جديد
                                </a>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php else: ?>
                        <?php foreach ($suppliers as $supplier): ?>
                        <tr class="supplier-row" onclick="window.location='view_supplier.php?id=<?php echo $supplier['id']; ?>'">
                            <td class="py-3">
                                <strong><?php echo htmlspecialchars($supplier['supplier_code']); ?></strong>
                            </td>
                            <td class="py-3">
                                <div><?php echo htmlspecialchars($supplier['supplier_name_ar'] ?: $supplier['supplier_name']); ?></div>
                                <small class="text-muted"><?php echo htmlspecialchars($supplier['supplier_name']); ?></small>
                            </td>
                            <td class="py-3">
                                <span class="supplier-badge <?php echo getSupplierTypeBadgeClass($supplier['supplier_type']); ?>">
                                    <?php echo translateSupplierType($supplier['supplier_type']); ?>
                                </span>
                            </td>
                            <td class="py-3">
                                <?php echo htmlspecialchars($supplier['contact_person'] ?? '-'); ?>
                            </td>
                            <td class="py-3">
                                <?php if ($supplier['phone']): ?>
                                <i class="bi bi-telephone me-1"></i> <?php echo htmlspecialchars($supplier['phone']); ?>
                                <?php elseif ($supplier['mobile']): ?>
                                <i class="bi bi-phone me-1"></i> <?php echo htmlspecialchars($supplier['mobile']); ?>
                                <?php else: ?>
                                -
                                <?php endif; ?>
                            </td>
                            <td class="py-3">
                                <?php echo $supplier['email'] ? htmlspecialchars($supplier['email']) : '-'; ?>
                            </td>
                            <td class="py-3 text-end">
                                <?php echo number_format($supplier['invoices_count'] ?? 0); ?>
                            </td>
                            <td class="py-3 text-end">
                                <span class="debt-amount <?php echo ($supplier['total_remaining'] ?? 0) > 0 ? 'text-danger' : 'text-success'; ?>">
                                    <?php echo formatCurrencySupplier($supplier['total_remaining'] ?? 0); ?>
                                </span>
                            </td>
                            <td class="py-3">
                                <span class="supplier-badge <?php echo getSupplierStatusBadgeClass($supplier['is_active']); ?>">
                                    <?php echo translateSupplierStatus($supplier['is_active']); ?>
                                </span>
                            </td>
                            <td class="py-3 text-center">
                                <div class="d-flex justify-content-center gap-1">
                                    <a href="view_supplier.php?id=<?php echo $supplier['id']; ?>" class="btn btn-sm btn-outline-primary btn-action" title="عرض">
                                        <i class="bi bi-eye"></i>
                                    </a>
                                    <?php if (hasPermission('suppliers', 'allow_edit')): ?>
                                    <a href="edit_supplier.php?id=<?php echo $supplier['id']; ?>" class="btn btn-sm btn-outline-warning btn-action" title="تعديل">
                                        <i class="bi bi-pencil"></i>
                                    </a>
                                    <?php endif; ?>
                                    <?php if (hasPermission('supplier_invoices', 'allow_add')): ?>
                                    <a href="../supplier_invoices/add_supplier_invoice.php?supplier_id=<?php echo $supplier['id']; ?>" class="btn btn-sm btn-outline-info btn-action" title="فاتورة جديدة">
                                        <i class="bi bi-receipt"></i>
                                    </a>
                                    <?php endif; ?>
                                    <?php if (hasPermission('suppliers', 'allow_delete') && $supplier['invoices_count'] == 0): ?>
                                    <button class="btn btn-sm btn-outline-danger btn-action" onclick="event.stopPropagation(); deleteSupplier(<?php echo $supplier['id']; ?>, '<?php echo htmlspecialchars($supplier['supplier_code']); ?>')" title="حذف">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                    <?php endif; ?>
                                </div>
                            </td>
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
                عرض <?php echo min($offset + 1, $total_records); ?> - <?php echo min($offset + $per_page, $total_records); ?> من <?php echo number_format($total_records); ?> مورد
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
/**
 * حذف مورد
 */
function deleteSupplier(id, supplierCode) {
    if (confirm(`هل أنت متأكد من حذف المورد ${supplierCode}؟\nلا يمكن التراجع عن هذا الإجراء.`)) {
        $.ajax({
            url: 'delete_supplier.php',
            type: 'POST',
            data: { id: id },
            dataType: 'json',
            success: function(response) {
                if (response.success) {
                    location.reload();
                } else {
                    alert('حدث خطأ: ' + (response.message || 'لم يتم حذف المورد'));
                }
            },
            error: function() {
                alert('حدث خطأ في الاتصال بالخادم');
            }
        });
    }
}

/**
 * تصدير الموردين
 */
function exportSuppliers() {
    const params = new URLSearchParams(window.location.search);
    params.set('export', 'excel');
    window.location.href = 'export_suppliers.php?' + params.toString();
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
document.querySelectorAll('.supplier-row .btn').forEach(btn => {
    btn.addEventListener('click', function(e) {
        e.stopPropagation();
    });
});
</script>

<?php include '../../includes/footer.php'; ?>
</body>
</html>