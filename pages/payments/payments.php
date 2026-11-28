<?php
/**
 * صفحة إدارة المدفوعات (صادر) - ClinicFlow System
 * الإصدار: 3.0.0
 * التصميم: مطابق لنموذج المقبوضات
 */

if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

checkPermission('payments', 'allow_view');

// =============================================
// 1. المتغيرات والإعدادات الأساسية
// =============================================
$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$method_id = isset($_GET['method_id']) ? (int)$_GET['method_id'] : 0;
$currency_filter = isset($_GET['currency']) ? trim($_GET['currency']) : '';
$date_from = isset($_GET['date_from']) ? trim($_GET['date_from']) : '';
$date_to = isset($_GET['date_to']) ? trim($_GET['date_to']) : '';
$source_type = isset($_GET['source_type']) ? trim($_GET['source_type']) : '';
$category_id = isset($_GET['category_id']) ? (int)$_GET['category_id'] : 0;
$status_filter = isset($_GET['status']) ? trim($_GET['status']) : '';
$cost_center_id = isset($_GET['cost_center_id']) ? (int)$_GET['cost_center_id'] : 0;

$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 20;
$offset = ($page - 1) * $limit;

// جلب قائمة العملات
$currencies = [];
try {
    $stmt = $pdo->query("SELECT currency_code, currency_name_ar, currency_symbol FROM currencies WHERE is_active = 1 ORDER BY is_primary DESC, currency_code");
    $currencies = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching currencies: " . $e->getMessage());
}

// جلب طرق الدفع
$payment_methods = [];
try {
    $stmt = $pdo->query("SELECT id, method_code, method_name_ar, method_icon, method_color FROM payment_methods WHERE is_active = 1 ORDER BY sort_order");
    $payment_methods = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching payment methods: " . $e->getMessage());
}

// جلب فئات المصاريف
$expense_types = [];
try {
    $stmt = $pdo->query("SELECT id, category_code, category_name_ar FROM expense_categories WHERE is_active = 1 ORDER BY category_name_ar");
    $expense_types = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching expense categories: " . $e->getMessage());
}

// مراكز التكلفة (الأقسام)
$cost_centers = [];
try {
    $stmt = $pdo->query("SELECT id, department_name FROM departments WHERE is_active = 1 AND deleted_at IS NULL ORDER BY department_name");
    $cost_centers = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching cost centers: " . $e->getMessage());
}

// أنواع المصادر للمدفوعات الصادرة
$source_types = [
    'SUPPLIER' => 'مورد',
    'EMPLOYEE' => 'موظف',
    'LAB' => 'مخبر',
    'EXPENSE' => 'مصروف تشغيلي',
    'TAX' => 'ضريبة',
    'RENT' => 'إيجار',
    'OTHER' => 'أخرى'
];

// =============================================
// 2. بناء استعلام SQL الأساسي مع الفلاتر
// =============================================
$where_conditions = ["p.deleted_at IS NULL", "p.direction = 'OUTGOING'"];
$params = [];

if (!isAdminOrAccountant()) {
    $where_conditions[] = "p.created_by = ?";
    $params[] = $_SESSION['user_id'];
}

if (!empty($search)) {
    $where_conditions[] = "(p.payment_number LIKE ? OR p.reference_number LIKE ? OR p.notes LIKE ?)";
    $search_param = "%{$search}%";
    $params[] = $search_param;
    $params[] = $search_param;
    $params[] = $search_param;
}

if ($method_id > 0) {
    $where_conditions[] = "p.payment_method = (SELECT method_code FROM payment_methods WHERE id = ?)";
    $params[] = $method_id;
}

if (!empty($currency_filter)) {
    $where_conditions[] = "p.currency = ?";
    $params[] = $currency_filter;
}

if (!empty($date_from)) {
    $where_conditions[] = "DATE(p.payment_date) >= ?";
    $params[] = $date_from;
}

if (!empty($date_to)) {
    $where_conditions[] = "DATE(p.payment_date) <= ?";
    $params[] = $date_to;
}

if (!empty($source_type)) {
    $where_conditions[] = "p.source_type = ?";
    $params[] = $source_type;
}

if ($category_id > 0 && $source_type === 'EXPENSE') {
    $where_conditions[] = "p.source_type = 'EXPENSE'";
}

if (!empty($status_filter)) {
    $where_conditions[] = "p.status = ?";
    $params[] = $status_filter;
}

if ($cost_center_id > 0) {
    $where_conditions[] = "p.cost_center_id = ?";
    $params[] = $cost_center_id;
}

$where_clause = implode(" AND ", $where_conditions);

// =============================================
// 3. جلب البيانات الرئيسية (المدفوعات) مع الترحيل
// =============================================
$total_records = 0;
$total_pages = 0;
$payments = [];

try {
    // حساب العدد الإجمالي
    $count_sql = "SELECT COUNT(*) as total FROM payments p WHERE {$where_clause}";
    $stmt = $pdo->prepare($count_sql);
    $stmt->execute($params);
    $total_records = $stmt->fetch(PDO::FETCH_ASSOC)['total'];
    $total_pages = ceil($total_records / $limit);

    // جلب البيانات مع JOINs
    $sql = "SELECT 
                p.*,
                pm.method_name_ar, pm.method_icon, pm.method_color,
                s.supplier_name,
                s.supplier_code,
                CONCAT(e.first_name, ' ', e.last_name) as employee_name,
                l.lab_name_ar as lab_name,
                u.full_name as created_by_name
            FROM payments p
            LEFT JOIN payment_methods pm ON p.payment_method = pm.method_code
            LEFT JOIN suppliers s ON p.source_type = 'SUPPLIER' AND p.source_id = s.id
            LEFT JOIN employees e ON p.source_type = 'EMPLOYEE' AND p.source_id = e.id
            LEFT JOIN laboratories l ON p.source_type = 'LAB' AND p.source_id = l.id
            LEFT JOIN users u ON p.created_by = u.id
            WHERE {$where_clause}
            ORDER BY p.payment_date DESC, p.created_at DESC
            LIMIT {$limit} OFFSET {$offset}";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
} catch (PDOException $e) {
    error_log("Error fetching payments: " . $e->getMessage());
    showMessage('danger', 'حدث خطأ في جلب البيانات: ');
}

// =============================================
// 4. جلب الإحصائيات والمجاميع
// =============================================
$stats = [
    'total_outgoing' => 0,
    'total_in_usd' => 0,
    'today_total' => 0,
    'today_count' => 0,
    'avg_amount' => 0,
    'total_payments' => 0,
    'completed_count' => 0
];

try {
    $stats_sql = "SELECT 
                    COUNT(*) as total_payments,
                    COALESCE(SUM(amount), 0) as total_outgoing,
                    COALESCE(SUM(amount_in_base_currency), 0) as total_in_usd,
                    COALESCE(AVG(amount_in_base_currency), 0) as avg_amount,
                    SUM(CASE WHEN status = 'COMPLETED' THEN 1 ELSE 0 END) as completed_count,
                    SUM(CASE WHEN DATE(payment_date) = CURDATE() THEN amount_in_base_currency ELSE 0 END) as today_total,
                    SUM(CASE WHEN DATE(payment_date) = CURDATE() THEN 1 ELSE 0 END) as today_count
                  FROM payments p
                  WHERE {$where_clause}";
    $stmt = $pdo->prepare($stats_sql);
    $stmt->execute($params);
    $stats = $stmt->fetch(PDO::FETCH_ASSOC);
    
} catch (PDOException $e) {
    error_log("Error fetching stats: " . $e->getMessage());
}

// =============================================
// المجاميع حسب طريقة الدفع
// =============================================
$method_totals = [];
try {
    $method_sql = "SELECT 
                        pm.id,
                        pm.method_code,
                        pm.method_name_ar,
                        pm.method_icon,
                        pm.method_color,
                        COUNT(*) as count,
                        COALESCE(SUM(p.amount_in_base_currency), 0) as total_in_usd
                    FROM payments p
                    LEFT JOIN payment_methods pm ON p.payment_method = pm.method_code
                    WHERE {$where_clause}
                    GROUP BY pm.id, pm.method_code, pm.method_name_ar, pm.method_icon, pm.method_color
                    ORDER BY total_in_usd DESC";
    $stmt = $pdo->prepare($method_sql);
    $stmt->execute($params);
    $method_totals = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching method totals: " . $e->getMessage());
}

// المجاميع حسب نوع المصدر
$source_totals = [];
try {
    $source_sql = "SELECT 
                        source_type,
                        COUNT(*) as count,
                        COALESCE(SUM(amount_in_base_currency), 0) as total_in_usd
                    FROM payments p
                    WHERE {$where_clause}
                    GROUP BY source_type
                    ORDER BY total_in_usd DESC";
    $stmt = $pdo->prepare($source_sql);
    $stmt->execute($params);
    $source_totals = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching source totals: " . $e->getMessage());
}

// المجاميع حسب مركز التكلفة
$cost_center_totals = [];
try {
    $cc_sql = "SELECT d.id, d.department_name, COUNT(*) as count,
                      COALESCE(SUM(p.amount_in_base_currency), 0) as total_in_usd
               FROM payments p
               JOIN departments d ON p.cost_center_id = d.id
               WHERE {$where_clause}
               GROUP BY d.id, d.department_name
               ORDER BY total_in_usd DESC";
    $stmt = $pdo->prepare($cc_sql);
    $stmt->execute($params);
    $cost_center_totals = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching cost center totals: " . $e->getMessage());
}

// إعدادات العملة
$default_currency = getSystemSetting('default_currency', 'financial', 'USD');
$currency_symbol = getSystemSetting('currency_symbol', 'financial', '$');

// معلومات العيادة
$clinic_info = getClinicInfo($pdo);

include '../../includes/header.php';
?>



<div class="container-fluid py-3 px-3 px-md-4">
    <!-- رأس الصفحة -->
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-cash-stack me-2"></i> المدفوعات (صادر)</h2>
                <p class="mb-0 small">
                    <i class="bi bi-calendar3 me-1"></i> 
                    <?php 
                    if (!empty($date_from) && !empty($date_to)) {
                        echo "من " . htmlspecialchars($date_from) . " إلى " . htmlspecialchars($date_to);
                    } elseif (!empty($date_from)) {
                        echo "من " . htmlspecialchars($date_from);
                    } elseif (!empty($date_to)) {
                        echo "حتى " . htmlspecialchars($date_to);
                    } else {
                        echo "جميع الفترات";
                    }
                    ?>
                    <?php if (!empty($search)): ?>
                        <span class="system-badge info ms-2"><i class="bi bi-search"></i> <?php echo htmlspecialchars($search); ?></span>
                    <?php endif; ?>
                </p>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <style>
                /* أزرار شريط الأدوات الموحدة */
                .toolbar-btn-modern{display:inline-flex;align-items:center;justify-content:center;gap:.5rem;height:42px;padding:0 1.25rem;border-radius:12px;font-size:.85rem;font-weight:600;line-height:1;border:1px solid transparent;cursor:pointer;text-decoration:none;transition:all .2s ease}
                .toolbar-btn-modern i{font-size:1rem}
                .toolbar-btn-modern:hover{text-decoration:none;transform:translateY(-2px)}
                .toolbar-btn-modern:active{transform:translateY(0)}
                .toolbar-btn-modern:focus-visible{outline:none;box-shadow:0 0 0 3px rgba(220,53,69,.3)}
                .tb-danger{background:linear-gradient(135deg,var(--danger,#dc3545),color-mix(in srgb,var(--danger,#dc3545) 75%,#000));color:#fff;box-shadow:0 4px 14px color-mix(in srgb,var(--danger,#dc3545) 35%,transparent)}
                .tb-danger:hover{color:#fff;box-shadow:0 8px 22px color-mix(in srgb,var(--danger,#dc3545) 45%,transparent)}
                .tb-ghost{background:var(--card-bg,#fff);border-color:var(--border,#dee2e6);color:var(--text-color,#212529)}
                .tb-ghost:hover{border-color:var(--danger,#dc3545);color:var(--danger,#dc3545);background:color-mix(in srgb,var(--danger,#dc3545) 6%,transparent);box-shadow:none}
                @media(max-width:480px){.toolbar-btn-modern{height:38px;padding:0 .9rem;font-size:.8rem}}
                </style>
                <?php if (hasPermission('payments', 'allow_add')): ?>
                    <a href="add.php" class="toolbar-btn-modern tb-danger">
                        <i class="bi bi-plus-lg"></i> إضافة دفعة
                    </a>
                <?php endif; ?>
                <div class="dropdown">
                    <button class="toolbar-btn-modern tb-ghost dropdown-toggle" type="button" data-bs-toggle="dropdown" title="تصدير">
                        <i class="bi bi-download"></i>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <li><a class="dropdown-item" href="?<?php echo http_build_query(array_merge($_GET, ['export' => 'excel'])); ?>">
                            <i class="bi bi-file-excel text-success"></i> Excel
                        </a></li>
                        <li><a class="dropdown-item" href="#" onclick="window.print()">
                            <i class="bi bi-printer"></i> طباعة
                        </a></li>
                    </ul>
                </div>
            </div>
        </div>
    </div>

    <!-- بطاقات الإحصائيات -->
    <div class="stats-grid">
        <div class="stat-card" onclick="resetFilters()">
            <div class="stat-icon"><i class="bi bi-cash-stack"></i></div>
            <div class="stat-value stat-negative"><?php echo number_format($stats['total_in_usd'], 2); ?> <small style="font-size:0.7rem;">USD</small></div>
            <div class="stat-label">إجمالي المدفوعات</div>
            <div class="small text-muted"><?php echo number_format($stats['total_payments']); ?> عملية</div>
        </div>
        <div class="stat-card" onclick="setDateRange('today')">
            <div class="stat-icon"><i class="bi bi-calendar-day"></i></div>
            <div class="stat-value stat-negative"><?php echo number_format($stats['today_total'], 2); ?> <small style="font-size:0.7rem;">USD</small></div>
            <div class="stat-label">مدفوعات اليوم</div>
            <div class="small text-muted"><?php echo number_format($stats['today_count']); ?> دفعة</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon"><i class="bi bi-graph-up"></i></div>
            <div class="stat-value"><?php echo number_format($stats['avg_amount'], 2); ?> <small style="font-size:0.7rem;">USD</small></div>
            <div class="stat-label">متوسط الدفعة</div>
        </div>
        <div class="stat-card" onclick="filterByStatus('COMPLETED')">
            <div class="stat-icon"><i class="bi bi-check-circle-fill"></i></div>
            <div class="stat-value"><?php echo number_format(($stats['completed_count'] / max($stats['total_payments'], 1)) * 100, 1); ?>%</div>
            <div class="stat-label">نسبة الإنجاز</div>
            <div class="small text-muted"><?php echo number_format($stats['completed_count']); ?> مكتمل</div>
        </div>
    </div>

    <!-- ملخص طرق الدفع وأنواع المصادر -->
    <div class="summary-grid">
        <div class="summary-card">
            <div class="summary-title">
                <i class="bi bi-credit-card"></i>
                <span>طرق الدفع</span>
            </div>
            <?php if (empty($method_totals)): ?>
                <div class="text-center text-muted py-2 small">لا توجد بيانات</div>
            <?php else: ?>
                <?php foreach ($method_totals as $mt): ?>
                    <div class="d-flex justify-content-between align-items-center py-2 border-bottom" style="cursor: pointer;" onclick="filterByMethod(<?php echo $mt['id']; ?>)">
                        <span>
                            <i class="<?php echo htmlspecialchars($mt['method_icon'] ?? 'bi-cash'); ?>" style="color: <?php echo htmlspecialchars($mt['method_color'] ?? '#dc3545'); ?>"></i>
                            <?php echo htmlspecialchars($mt['method_name_ar'] ?? 'غير محدد'); ?>
                            <span class="badge bg-light text-dark ms-2 small"><?php echo number_format($mt['count']);?></span>
                        </span>
                        <span class="fw-bold small text-danger"><?php echo number_format($mt['total_in_usd'], 2); ?> USD</span>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <div class="summary-card">
            <div class="summary-title">
                <i class="bi bi-tag"></i>
                <span>المدفوعات حسب النوع</span>
            </div>
            <?php if (empty($source_totals)): ?>
                <div class="text-center text-muted py-2 small">لا توجد بيانات</div>
            <?php else: ?>
                <?php foreach ($source_totals as $st): ?>
                    <div class="d-flex justify-content-between align-items-center py-2 border-bottom" style="cursor: pointer;" onclick="filterBySource('<?php echo $st['source_type']; ?>')">
                        <span>
                            <?php 
                            $icons = [
                                'SUPPLIER' => 'bi-building',
                                'EMPLOYEE' => 'bi-person-badge',
                                'LAB' => 'bi-flask',
                                'EXPENSE' => 'bi-receipt',
                                'TAX' => 'bi-bank',
                                'RENT' => 'bi-house',
                                'OTHER' => 'bi-box'
                            ];
                            $icon = $icons[$st['source_type']] ?? 'bi-cash';
                            ?>
                            <i class="<?php echo $icon; ?> text-danger"></i>
                            <?php echo $source_types[$st['source_type']] ?? $st['source_type']; ?>
                        </span>
                        <span class="fw-bold small text-danger"><?php echo number_format($st['total_in_usd'], 2);?> USD</span>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <!-- فلتر البحث المتقدم -->
    <div class="filter-card no-print">
        <form method="GET" id="filterForm">
            <div class="filter-group">
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-search"></i> بحث</label>
                    <input type="text" class="filter-input" name="search" id="searchInput"
                           placeholder="رقم الدفعة / المرجع / ملاحظات"
                           value="<?php echo htmlspecialchars($search); ?>">
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-credit-card"></i> طريقة الدفع</label>
                    <select class="filter-select" name="method_id" id="methodSelect">
                        <option value="0">الكل</option>
                        <?php foreach ($payment_methods as $pm): ?>
                            <option value="<?php echo $pm['id']; ?>" <?php echo $method_id == $pm['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($pm['method_name_ar']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-currency-dollar"></i> العملة</label>
                    <select class="filter-select" name="currency" id="currencySelect">
                        <option value="">الكل</option>
                        <?php foreach ($currencies as $curr): ?>
                            <option value="<?php echo htmlspecialchars($curr['currency_code']); ?>" 
                                    <?php echo $currency_filter == $curr['currency_code'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars(($curr['currency_symbol'] ?? '') . ' ' . ($curr['currency_name_ar'] ?? $curr['currency_code'])); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-tag"></i> نوع الدفع</label>
                    <select class="filter-select" name="source_type" id="sourceTypeSelect">
                        <option value="">الكل</option>
                        <?php foreach ($source_types as $key => $name): ?>
                            <option value="<?php echo $key; ?>" <?php echo $source_type == $key ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($name); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-building"></i> مركز التكلفة</label>
                    <select class="filter-select" name="cost_center_id" id="costCenterSelect">
                        <option value="0">الكل</option>
                        <?php foreach ($cost_centers as $cc): ?>
                            <option value="<?php echo $cc['id']; ?>" <?php echo $cost_center_id == $cc['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($cc['department_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php if ($source_type === 'EXPENSE'): ?>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-folder"></i> فئة المصروف</label>
                    <select class="filter-select" name="category_id" id="categorySelect">
                        <option value="0">الكل</option>
                        <?php foreach ($expense_types as $cat): ?>
                            <option value="<?php echo $cat['id']; ?>" <?php echo $category_id == $cat['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($cat['category_name_ar']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-calendar"></i> من</label>
                    <input type="date" class="filter-input" name="date_from" id="dateFrom" value="<?php echo htmlspecialchars($date_from); ?>">
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-calendar"></i> إلى</label>
                    <input type="date" class="filter-input" name="date_to" id="dateTo" value="<?php echo htmlspecialchars($date_to); ?>">
                </div>
                <div class="filter-item" style="flex: 0 0 auto; align-self: end;">
                    <button type="submit" class="toolbar-btn-modern tb-danger" style="width: 100%;">
                        <i class="bi bi-search"></i> بحث
                    </button>
                </div>
            </div>
        </form>
        <div class="filter-buttons">
            <button type="button" class="quick-filter-btn" onclick="setDateRange('today')">اليوم</button>
            <button type="button" class="quick-filter-btn" onclick="setDateRange('week')">آخر 7 أيام</button>
            <button type="button" class="quick-filter-btn" onclick="setDateRange('month')">هذا الشهر</button>
            <button type="button" class="quick-filter-btn" onclick="resetFilters()">إعادة ضبط</button>
        </div>
    </div>

    <!-- عرض المدفوعات -->
    <div class="role-grid" id="paymentsGrid">
        <?php if (empty($payments)): ?>
            <div class="empty-state">
                <i class="bi bi-inbox"></i>
                <h5>لا توجد مدفوعات</h5>
                <p>لم يتم العثور على مدفوعات في الفترة المحددة</p>
                <?php if (hasPermission('payments', 'allow_add')): ?>
                    <a href="add.php" class="toolbar-btn-modern tb-danger">
                        <i class="bi bi-plus-lg me-2"></i> إضافة دفعة جديدة
                    </a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <?php $pIdx = 0; foreach ($payments as $row): $pIdx++; 
                $source_icons = [
                    'SUPPLIER' => 'bi-building',
                    'EMPLOYEE' => 'bi-person-badge',
                    'LAB' => 'bi-flask',
                    'EXPENSE' => 'bi-receipt',
                    'TAX' => 'bi-bank',
                    'RENT' => 'bi-house',
                    'OTHER' => 'bi-box'
                ];
                $sIcon = $source_icons[$row['source_type']] ?? 'bi-cash';
                $display_name = '';
                switch ($row['source_type']) {
                    case 'SUPPLIER': $display_name = $row['supplier_name'] ?? 'مورد'; break;
                    case 'EMPLOYEE': $display_name = $row['employee_name'] ?? 'موظف'; break;
                    case 'LAB': $display_name = $row['lab_name'] ?? 'مخبر'; break;
                    case 'EXPENSE': $display_name = 'مصروف تشغيلي'; break;
                    default: $display_name = $source_types[$row['source_type']] ?? $row['source_type'];
                }
                $ccNameRow = '';
                if (!empty($row['cost_center_id'])) {
                    foreach ($cost_centers as $cc) {
                        if ((int)$cc['id'] === (int)$row['cost_center_id']) { $ccNameRow = $cc['department_name']; break; }
                    }
                }
                ?>
                <div class="role-card card-item fade-in-up" style="animation-delay:<?php echo $pIdx*0.04; ?>s">
                    <div class="role-card-header card-item-header">
                        <div class="d-flex align-items-center gap-3">
                            <div class="role-icon-box card-icon-box">
                                <i class="<?php echo $sIcon; ?>"></i>
                            </div>
                            <div>
                                <div class="role-name-text card-title"><?php echo htmlspecialchars($display_name); ?></div>
                                <div class="role-key-text card-subtitle"><i class="bi bi-calendar3 me-1"></i><?php echo date('Y/m/d', strtotime($row['payment_date'])); ?> | <?php echo htmlspecialchars($row['payment_number']); ?></div>
                            </div>
                        </div>
                        <span class="system-badge <?php echo $row['status'] == 'COMPLETED' ? 'active' : 'pending'; ?>">
                            <i class="bi <?php echo $row['status'] == 'COMPLETED' ? 'bi-check-circle-fill' : 'bi-clock-history'; ?>"></i>
                            <?php echo $row['status'] == 'COMPLETED' ? 'مكتمل' : ($row['status'] == 'PENDING' ? 'قيد الانتظار' : $row['status']); ?>
                        </span>
                    </div>
                    <div class="role-card-body card-item-body">
                        <div class="role-desc card-desc">
                            <i class="bi bi-tag text-primary me-1"></i><?php echo $source_types[$row['source_type']] ?? $row['source_type']; ?>
                            <?php if ($row['source_type'] === 'SUPPLIER' && !empty($row['supplier_code'])): ?>
                            <span class="text-muted">(<?php echo htmlspecialchars($row['supplier_code']); ?>)</span>
                            <?php endif; ?>
                        </div>
                        <div class="role-stats card-stats">
                            <span class="role-stat-item card-stat"><i class="bi bi-cash-stack text-danger"></i><?php echo number_format($row['amount'], 2); ?> <?php echo htmlspecialchars($row['currency']); ?></span>
                            <span class="role-stat-item card-stat"><i class="bi bi-currency-dollar text-success"></i>≈ <?php echo number_format($row['amount_in_base_currency'], 2); ?> USD</span>
                            <span class="role-stat-item card-stat">
                                <i class="<?php echo htmlspecialchars($row['method_icon'] ?? 'bi-cash'); ?>" style="color:<?php echo htmlspecialchars($row['method_color'] ?? '#dc3545'); ?>"></i>
                                <?php echo htmlspecialchars($row['method_name_ar'] ?? 'نقدي'); ?>
                            </span>
                            <?php if (!empty($row['reference_number'])): ?>
                            <span class="role-stat-item card-stat"><i class="bi bi-upc-scan text-muted"></i><?php echo htmlspecialchars($row['reference_number']); ?></span>
                            <?php endif; ?>
                            <?php if ($ccNameRow !== ''): ?>
                            <span class="role-stat-item card-stat"><i class="bi bi-building text-info"></i><?php echo htmlspecialchars($ccNameRow); ?></span>
                            <?php endif; ?>
                            <?php if (!empty($row['notes'])): ?>
                            <span class="role-stat-item card-stat"><i class="bi bi-chat-text text-muted"></i><?php echo htmlspecialchars(mb_strimwidth($row['notes'], 0, 30, '...')); ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="role-actions card-item-footer">
                        <a href="view.php?id=<?php echo (int)$row['id']; ?>" class="action-btn card-action info view-btn" title="عرض التفاصيل">
                            <i class="bi bi-eye"></i><span>عرض</span>
                        </a>
                        <?php if (hasPermission('payments', 'allow_print')): ?>
                        <a href="print.php?id=<?php echo (int)$row['id']; ?>" class="action-btn card-action print-btn" title="طباعة" target="_blank">
                            <i class="bi bi-printer"></i><span>طباعة</span>
                        </a>
                        <?php endif; ?>
                        <?php if (hasPermission('payments', 'allow_edit') && (resourceBypassesAll('payment') || canEditResource('payment', (int)$row['id']))): ?>
                            <a href="edit.php?id=<?php echo (int)$row['id']; ?>" class="action-btn card-action warning edit-btn" title="تعديل">
                                <i class="bi bi-pencil"></i><span>تعديل</span>
                            </a>
                        <?php endif; ?>
                        <?php if (($is_super_admin || hasPermission('payments', 'allow_delete')) && (resourceBypassesAll('payment') || canDeleteResource('payment', (int)$row['id']))): ?>
                            <button class="action-btn card-action danger delete-btn" onclick="deleteEntity('payment', <?php echo (int)$row['id']; ?>, '<?php echo addslashes($row['payment_number']); ?>')" title="حذف">
                                <i class="bi bi-trash"></i><span>حذف</span>
                            </button>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <!-- ترقيم الصفحات -->
    <?php if ($total_pages > 1): ?>
        <div class="pagination-wrapper">
            <div class="text-muted small">
                <?php echo min($offset + 1, $total_records); ?> - <?php echo min($offset + $limit, $total_records); ?>
                من <?php echo number_format($total_records); ?>
            </div>
            <nav>
                <ul class="pagination pagination-sm">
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

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<script>
// ==================== دوال الفلترة ====================
function formatDate(date) {
    const year = date.getFullYear();
    const month = String(date.getMonth() + 1).padStart(2, '0');
    const day = String(date.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
}

function setDateRange(range) {
    const today = new Date();
    let fromDate, toDate;

    switch(range) {
        case 'today':
            fromDate = new Date(today);
            toDate = new Date(today);
            break;
        case 'week':
            fromDate = new Date(today);
            fromDate.setDate(today.getDate() - 7);
            toDate = new Date(today);
            break;
        case 'month':
            fromDate = new Date(today.getFullYear(), today.getMonth(), 1);
            toDate = new Date(today);
            break;
        default:
            return;
    }

    const form = document.getElementById('filterForm');
    if (!form) return;

    form.querySelector('#dateFrom').value = formatDate(fromDate);
    form.querySelector('#dateTo').value = formatDate(toDate);
    form.submit();
}

function resetFilters() {
    const url = new URL(window.location.href);
    url.search = '';
    window.location.href = url.toString();
}

function filterByMethod(methodId) {
    const methodSelect = document.getElementById('methodSelect');
    if (methodSelect) methodSelect.value = methodId;
    const form = document.getElementById('filterForm');
    if (form) form.submit();
}

function filterBySource(sourceType) {
    const sourceSelect = document.getElementById('sourceTypeSelect');
    if (sourceSelect) sourceSelect.value = sourceType;
    const form = document.getElementById('filterForm');
    if (form) form.submit();
}

function filterByStatus(status) {
    const url = new URL(window.location.href);
    url.searchParams.set('status', status);
    url.searchParams.delete('page');
    window.location.href = url.toString();
}

function showLoading(show) {
    const overlay = document.getElementById('loadingOverlay');
    if (overlay) overlay.style.display = show ? 'flex' : 'none';
}

const CSRF_TOKEN = '<?php echo generateCSRFToken(); ?>';
function deletePayment(id, paymentNumber) {
    Swal.fire({
        title: 'هل أنت متأكد؟',
        text: `هل تريد حذف الدفعة ${paymentNumber}؟ لا يمكن التراجع عن هذا الإجراء.`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#dc3545',
        cancelButtonColor: '#6c757d',
        confirmButtonText: 'نعم، احذف',
        cancelButtonText: 'إلغاء'
    }).then((result) => {
        if (result.isConfirmed) {
            showLoading(true);
            
            fetch('delete.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: 'id=' + id + '&csrf_token=' + encodeURIComponent(CSRF_TOKEN)
            })
            .then(response => response.json())
            .then(data => {
                showLoading(false);
                if (data.success) {
                    Swal.fire({
                        icon: 'success',
                        title: 'تم الحذف',
                        text: 'تم حذف الدفعة بنجاح',
                        confirmButtonColor: '#dc3545'
                    }).then(() => {
                        location.reload();
                    });
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'خطأ',
                        text: data.message || 'حدث خطأ في حذف الدفعة',
                        confirmButtonColor: '#dc3545'
                    });
                }
            })
            .catch(error => {
                showLoading(false);
                Swal.fire({
                    icon: 'error',
                    title: 'خطأ',
                    text: 'حدث خطأ في الاتصال بالخادم',
                    confirmButtonColor: '#dc3545'
                });
                console.error('Error:', error);
            });
        }
    });
}

function deleteEntity(type, id, name) {
    if (!confirm('هل أنت متأكد من حذف (' + name + ') نهائياً؟\n\nلا يمكن التراجع عن هذا الإجراء!')) return;
    var fd = new FormData();
    fd.append('csrf_token', '<?php echo $_SESSION['csrf_token'] ?? ''; ?>');
    fd.append('entity_type', type);
    fd.append('entity_id', id);
    var form = document.createElement('form');
    form.method = 'POST'; form.action = '../data_previous/delete_handler.php';
    var f = {csrf_token: fd.get('csrf_token'), entity_type: fd.get('entity_type'), entity_id: fd.get('entity_id')};
    for (var k in f) { var i = document.createElement('input'); i.type = 'hidden'; i.name = k; i.value = f[k]; form.appendChild(i); }
    document.body.appendChild(form); form.submit();
}


</script>

<?php include '../../includes/footer.php'; ?>
</body>
</html>