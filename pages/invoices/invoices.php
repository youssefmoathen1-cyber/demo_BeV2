<?php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

checkPermission('invoices', 'allow_view');

$search = isset($_GET['search']) ? cleanInput($_GET['search']) : '';
$status_filter = isset($_GET['status']) ? cleanInput($_GET['status']) : '';
$patient_filter = isset($_GET['patient_id']) ? (int)$_GET['patient_id'] : 0;

$patient_display_name = '';
if ($patient_filter > 0) {
    try {
        $stmt = $pdo->prepare("SELECT CONCAT(first_name, ' ', last_name, ' (', patient_number, ')') as display_name FROM patients WHERE id = ?");
        $stmt->execute([$patient_filter]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) $patient_display_name = $row['display_name'];
    } catch (PDOException $e) {}
}
$doctor_filter = isset($_GET['doctor_id']) ? (int)$_GET['doctor_id'] : 0;
$date_from = isset($_GET['date_from']) ? cleanInput($_GET['date_from']) : date('Y-m-d');

$date_to = isset($_GET['date_to']) ? cleanInput($_GET['date_to']) : date('Y-m-d');
$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$limit = 20;
$offset = ($page - 1) * $limit;

$where_conditions = []; // عرض الفواتير yما في ذلك المحذوفة (حذف ناعم)
$params = [];

// تقييد الصلاحية: المدير (admin) والمحاسب يرون كل الفواتير،
// وبقية المستخدمين يرون فقط فواتيرهم (أنشأها هم أو تخص زياراتهم كطبيب)
$_seeAll = isAdminOrAccountant();
if (!$_seeAll) {
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $eid = isset($_SESSION['employee_id']) ? (int)$_SESSION['employee_id'] : 0;
    if ($uid > 0 || $eid > 0) {
        $where_conditions[] = "i.id IN (
            SELECT DISTINCT inv.id FROM invoices inv
            LEFT JOIN patient_visits pv ON inv.visit_id = pv.id
            WHERE inv.created_by = $uid
            OR ($eid > 0 AND pv.doctor_id = $eid)
        )";
    } else {
        // لا يملك معرّفًا: لا يرى أي فاتورة
        $where_conditions[] = "1=0";
    }
}

if (!empty($search)) {
    $where_conditions[] = "(i.invoice_number LIKE ? OR p.first_name LIKE ? OR p.last_name LIKE ? OR p.patient_number LIKE ?)";
    $search_term = "%$search%";
    $params[] = $search_term;
    $params[] = $search_term;
    $params[] = $search_term;
    $params[] = $search_term;
}

if (!empty($status_filter)) {
    $where_conditions[] = "i.status = ?";
    $params[] = $status_filter;
} else {
    // لا استبعاد افتراضي: عرض المحذوفة (CANCELLED) أيضاً
}

if ($patient_filter > 0) {
    $where_conditions[] = "i.patient_id = ?";
    $params[] = $patient_filter;
}

if ($doctor_filter > 0) {
    $where_conditions[] = "i.visit_id IN (SELECT id FROM patient_visits WHERE doctor_id = ?)";
    $params[] = $doctor_filter;
}

if (!empty($date_from)) {
    $where_conditions[] = "i.invoice_date >= ?";
    $params[] = $date_from;
}

if (!empty($date_to)) {
    $where_conditions[] = "i.invoice_date <= ?";
    $params[] = $date_to;
}

$where_clause = implode(" AND ", $where_conditions);

$doctors_list = [];
try {
    $doctors_list = QueryCache::remember($pdo,
        "SELECT id, first_name, father_name, last_name FROM employees WHERE employee_type IN ('DOCTOR','NURSE','TECHNICIAN','LAB_TECH') AND (employment_status = 'ACTIVE' OR employment_status IS NULL) ORDER BY first_name",
        [], 300);
} catch (PDOException $e) {
    error_log("Error fetching doctors: " . $e->getMessage());
}

$statuses = [
    'DRAFT' => 'مسودة',
    'ISSUED' => 'صادرة',
    'PARTIAL' => 'مدفوعة جزئياً',
    'PAID' => 'مدفوعة',
    'OVERDUE' => 'متأخرة',
    'CANCELLED' => 'ملغاة'
];

$total_records = 0;
$total_pages = 0;
$invoices = [];

try {
    $count_sql = "SELECT COUNT(*) as total FROM invoices i LEFT JOIN patients p ON i.patient_id = p.id WHERE $where_clause";
    $stmt = $pdo->prepare($count_sql);
    $stmt->execute($params);
    $total_records = $stmt->fetch(PDO::FETCH_ASSOC)['total'];
    $total_pages = ceil($total_records / $limit);

    $sql = "SELECT i.id, i.invoice_number, i.invoice_date, i.due_date, i.status,
                   i.subtotal, i.tax_amount, i.discount_amount, i.total_amount, i.paid_amount, i.remaining_amount,
                   i.currency, i.notes, i.created_at, i.deleted_at,
                   p.first_name as patient_first_name, p.father_name as patient_father_name,
                   p.last_name as patient_last_name, p.patient_number, p.phone as patient_phone
            FROM invoices i
            LEFT JOIN patients p ON i.patient_id = p.id
            WHERE $where_clause
            ORDER BY i.invoice_date DESC, i.created_at DESC
            LIMIT $limit OFFSET $offset";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching invoices: " . $e->getMessage());
    showMessage('danger', 'حدث خطأ في جلب البيانات');
}

try {
    // استعلام واحد للإحصائيات يحترم شروط التصفية كلها (بما فيها CANCELLED)
    $stats_sql = "SELECT
                    COUNT(*) as total_count,
                    COALESCE(SUM(total_amount), 0) as total_amount,
                    COALESCE(SUM(paid_amount), 0) as total_paid,
                    COALESCE(SUM(remaining_amount), 0) as total_remaining,
                    SUM(CASE WHEN due_date IS NOT NULL AND due_date < CURDATE() AND status NOT IN ('PAID','CANCELLED') THEN 1 ELSE 0 END) as overdue_count
                  FROM invoices i
                  WHERE $where_clause";
    $stmt = $pdo->prepare($stats_sql);
    $stmt->execute($params);
    $stats = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching invoice stats: " . $e->getMessage());
    $stats = ['total_count' => 0, 'total_amount' => 0, 'total_paid' => 0, 'total_remaining' => 0, 'overdue_count' => 0];
}

$totals_by_status = [];
try {
    $status_sql = "SELECT i.status, COUNT(*) as count, COALESCE(SUM(i.total_amount), 0) as total_amount,
                          COALESCE(SUM(i.paid_amount), 0) as total_paid, COALESCE(SUM(i.remaining_amount), 0) as total_remaining
                   FROM invoices i WHERE $where_clause
                   GROUP BY i.status ORDER BY FIELD(i.status, 'DRAFT','ISSUED','PARTIAL','PAID','OVERDUE','CANCELLED')";
    $stmt = $pdo->prepare($status_sql);
    $stmt->execute($params);
    $totals_by_status = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching status totals: " . $e->getMessage());
}

$currency_symbol = getSystemSetting('currency_symbol', 'financial', '$');

include '../../includes/header.php';
?>


<!-- Invoice Details Modal -->


<div class="container-fluid py-3 px-3 px-md-4">
    <!-- رأس الصفحة -->
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-file-text me-2"></i> فواتير الإيرادات</h2>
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
                <?php if (hasPermission('invoices', 'allow_add')): ?>
                    <a href="create_invoice.php" class="toolbar-btn-modern tb-danger">
                        <i class="bi bi-plus-lg"></i> إنشاء فاتورة
                    </a>
                <?php endif; ?>
                <?php if (hasPermission('invoices', 'allow_export')): ?>
                <div class="dropdown">
                    <button class="toolbar-btn-modern tb-ghost dropdown-toggle" type="button" data-bs-toggle="dropdown" title="تصدير">
                        <i class="bi bi-download"></i>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <li><a class="dropdown-item" href="export_invoices.php?<?php echo http_build_query($_GET); ?>">
                            <i class="bi bi-file-excel text-success"></i> Excel
                        </a></li>
                        <li><a class="dropdown-item" href="#" onclick="window.print()">
                            <i class="bi bi-printer"></i> طباعة
                        </a></li>
                    </ul>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- بطاقات الإحصائيات -->
    <div class="stats-grid">
        <div class="stat-card" onclick="resetFilters()">
            <div class="stat-icon"><i class="bi bi-file-text"></i></div>
            <div class="stat-value"><?php echo number_format($stats['total_count'] ?? 0); ?></div>
            <div class="stat-label">إجمالي الفواتير</div>
            <div class="small text-muted"><?php echo number_format($stats['total_amount'] ?? 0, 2); ?> <?php echo $currency_symbol; ?></div>
        </div>
        <div class="stat-card" onclick="filterByStatus('ISSUED')">
            <div class="stat-icon"><i class="bi bi-cash-stack"></i></div>
            <div class="stat-value"><?php echo $currency_symbol . ' ' . number_format($stats['total_amount'] ?? 0, 2); ?></div>
            <div class="stat-label">إجمالي الإيرادات</div>
            <div class="small text-muted"><?php echo number_format($stats['total_paid'] ?? 0, 2); ?> مسدد</div>
        </div>
        <div class="stat-card" onclick="filterByStatus('PAID')">
            <div class="stat-icon"><i class="bi bi-check-circle-fill"></i></div>
            <div class="stat-value"><?php echo $currency_symbol . ' ' . number_format($stats['total_paid'] ?? 0, 2); ?></div>
            <div class="stat-label">المقبوضات</div>
            <div class="small text-muted"><?php echo number_format($stats['total_count'] > 0 ? round(($stats['total_paid'] / max($stats['total_amount'], 1)) * 100, 1) : 0, 1); ?>% نسبة التحصيل</div>
        </div>
        <div class="stat-card" onclick="filterByStatus('PARTIAL')">
            <div class="stat-icon"><i class="bi bi-clock-history"></i></div>
            <div class="stat-value"><?php echo $currency_symbol . ' ' . number_format($stats['total_remaining'] ?? 0, 2); ?></div>
            <div class="stat-label">المبلغ المتبقي</div>
            <div class="small text-muted"><?php echo number_format($stats['overdue_count'] ?? 0); ?> فاتورة متأخرة</div>
        </div>
    </div>

    <!-- ملخص الحالات والمبالغ -->
    <div class="summary-grid">
        <div class="summary-card">
            <div class="summary-title">
                <i class="bi bi-pie-chart"></i>
                <span>ملخص الحالات</span>
            </div>
            <?php if (empty($totals_by_status)): ?>
                <div class="text-center text-muted py-3 small">لا توجد بيانات</div>
            <?php else: ?>
            <div class="status-summary-grid">
                <?php foreach ($totals_by_status as $st):
                    $status_label = $statuses[$st['status']] ?? $st['status'];
                    $status_icon = '';
                    $st_color = '#6c757d';
                    switch ($st['status']) {
                        case 'DRAFT': $status_icon = 'bi-file-earmark'; $st_color = '#6c757d'; break;
                        case 'ISSUED': $status_icon = 'bi-send'; $st_color = '#1565c0'; break;
                        case 'PARTIAL': $status_icon = 'bi-clock-history'; $st_color = '#ed6c02'; break;
                        case 'PAID': $status_icon = 'bi-check-circle-fill'; $st_color = '#b71c1c'; break;
                        case 'OVERDUE': $status_icon = 'bi-exclamation-triangle-fill'; $st_color = '#c62828'; break;
                        case 'CANCELLED': $status_icon = 'bi-x-circle'; $st_color = '#c62828'; break;
                    }
                ?>
                <?php
                    $st_paid = (float)($st['total_paid'] ?? 0);
                    $st_remaining = (float)($st['total_remaining'] ?? 0);
                ?>
                <div class="status-item" onclick="filterByStatus('<?php echo $st['status']; ?>')">
                    <div class="status-item-header">
                        <i class="bi <?php echo $status_icon; ?>" style="color:<?php echo $st_color; ?>"></i>
                        <span class="status-label"><?php echo htmlspecialchars($status_label); ?></span>
                    </div>
                    <div class="status-item-body">
                        <span class="status-value" style="color:<?php echo $st_color; ?>"><?php echo $currency_symbol . ' ' . number_format($st['total_amount'], 2); ?></span>
                        <span class="system-badge info"><?php echo number_format($st['count']); ?></span>
                    </div>
                    <div class="status-item-footer small text-muted mt-1 d-flex justify-content-between">
                        <span>مدفوع: <?php echo $currency_symbol . ' ' . number_format($st_paid, 2); ?></span>
                        <span>متبقي: <?php echo $currency_symbol . ' ' . number_format($st_remaining, 2); ?></span>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
        <div class="summary-card">
            <div class="summary-title">
                <i class="bi bi-graph-up"></i>
                <span>ملخص المبالغ</span>
            </div>
            <?php
            $paid_pct = $stats['total_amount'] > 0 ? round(($stats['total_paid'] / $stats['total_amount']) * 100, 1) : 0;
            $remaining_pct = $stats['total_amount'] > 0 ? round(($stats['total_remaining'] / $stats['total_amount']) * 100, 1) : 0;
            ?>
            <div class="mb-3">
                <div class="d-flex justify-content-between small mb-1">
                    <span class="text-success"><i class="bi bi-check-circle-fill"></i> مدفوع</span>
                    <span class="fw-bold"><?php echo $paid_pct; ?>%</span>
                </div>
                <div class="progress" style="height:8px;border-radius:10px;">
                    <div class="progress-bar bg-success" style="width:<?php echo $paid_pct; ?>%;border-radius:10px;"></div>
                </div>
            </div>
            <div class="mb-3">
                <div class="d-flex justify-content-between small mb-1">
                    <span class="text-warning"><i class="bi bi-clock-history"></i> متبقي</span>
                    <span class="fw-bold"><?php echo $remaining_pct; ?>%</span>
                </div>
                <div class="progress" style="height:8px;border-radius:10px;">
                    <div class="progress-bar bg-warning" style="width:<?php echo $remaining_pct; ?>%;border-radius:10px;"></div>
                </div>
            </div>
            <div class="d-flex justify-content-between small text-muted mt-3 pt-2 border-top">
                <span>إجمالي الفواتير: <?php echo number_format($stats['total_count'] ?? 0); ?></span>
                <span>متأخرة: <?php echo number_format($stats['overdue_count'] ?? 0); ?></span>
            </div>
        </div>
    </div>

    <!-- فلتر البحث المتقدم -->
    <div class="filter-card fade-in-up no-print">
        <form method="GET" action="?" id="filterForm">
            <div class="filter-group">
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-search"></i> بحث</label>
                    <input type="text" class="filter-input" name="search" id="searchInput"
                           placeholder="رقم الفاتورة / اسم المريض"
                           value="<?php echo htmlspecialchars($search); ?>">
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-tag"></i> الحالة</label>
                    <select class="filter-input" name="status" id="statusSelect">
                        <option value="">الكل</option>
                        <?php foreach ($statuses as $key => $value): ?>
                            <option value="<?php echo $key; ?>" <?php echo $status_filter == $key ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($value); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-person"></i> المريض</label>
                    <div class="position-relative w-100" style="position:relative;">
                        <input type="text" class="filter-input" id="patientSearchInput"
                               placeholder="ابحث بالاسم أو الرقم..."
                               autocomplete="off"
                               value="<?php echo htmlspecialchars($patient_display_name); ?>">
                        <input type="hidden" name="patient_id" id="patientIdHidden" value="<?php echo $patient_filter; ?>">
                        <div id="patientSearchResults" class="header-search-results"></div>
                    </div>
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-person-badge"></i> منفذ الإجراء</label>
                    <select class="filter-input" name="doctor_id" id="doctorSelect">
                        <option value="">الكل</option>
                        <?php foreach ($doctors_list as $doc): ?>
                            <option value="<?php echo $doc['id']; ?>" <?php echo $doctor_filter == $doc['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($doc['first_name'] . ' ' . ($doc['father_name'] ?? '') . ' ' . $doc['last_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-calendar"></i> من</label>
                    <input type="date" class="filter-input" name="date_from" id="dateFrom" value="<?php echo htmlspecialchars($date_from); ?>">
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-calendar"></i> إلى</label>
                    <input type="date" class="filter-input" name="date_to" id="dateTo" value="<?php echo htmlspecialchars($date_to); ?>">
                </div>
                <div class="filter-item" style="flex: 0 0 auto; align-self: end;">
                    <button type="submit" class="toolbar-btn-modern tb-danger" style="width:100%;">
                        <i class="bi bi-search"></i> بحث
                    </button>
                </div>
            </div>
        </form>
        <div class="filter-buttons">
            <button type="button" class="quick-filter-btn" onclick="setDateRange('today')"><i class="bi bi-calendar-day"></i>اليوم</button>
            <button type="button" class="quick-filter-btn" onclick="setDateRange('yesterday')"><i class="bi bi-calendar-day"></i>الأمس</button>
            <button type="button" class="quick-filter-btn" onclick="setDateRange('week')"><i class="bi bi-calendar-week"></i>آخر 7 أيام</button>
            <button type="button" class="quick-filter-btn" onclick="setDateRange('month')"><i class="bi bi-calendar-month"></i>هذا الشهر</button>
            <button type="button" class="quick-filter-btn" onclick="setDateRange('quarter')"><i class="bi bi-calendar-range"></i>آخر 3 أشهر</button>
            <button type="button" class="quick-filter-btn" onclick="filterByStatus('PAID')"><i class="bi bi-check-circle-fill text-success"></i>مدفوعة</button>
            <button type="button" class="quick-filter-btn" onclick="filterByStatus('PARTIAL')"><i class="bi bi-clock-history text-warning"></i>مدفوعة جزئياً</button>
            <button type="button" class="quick-filter-btn" onclick="filterByStatus('ISSUED')"><i class="bi bi-send text-info"></i>غير مدفوعة</button>
            <button type="button" class="quick-filter-btn reset-btn" onclick="resetFilters()"><i class="bi bi-arrow-counterclockwise"></i>إعادة ضبط</button>
        </div>
    </div>

    <?php echo displaySessionMessages(); ?>

    <!-- عرض الفواتير -->
    <div class="role-grid">
        <?php if (empty($invoices)): ?>
            <div class="empty-state">
                <i class="bi bi-inbox"></i>
                <h5>لا توجد فواتير</h5>
                <p>لم يتم العثور على فواتير في الفترة المحددة</p>
                <?php if (hasPermission('invoices', 'allow_add')): ?>
                    <a href="create_invoice.php" class="toolbar-btn-modern tb-danger">
                        <i class="bi bi-plus-lg me-2"></i> إنشاء الفاتورة الأولى
                    </a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <?php $invIdx = 0; foreach ($invoices as $invoice): $invIdx++;
                $remaining = $invoice['total_amount'] - $invoice['paid_amount'];
                $is_overdue = !empty($invoice['due_date']) && $invoice['due_date'] < date('Y-m-d') && $invoice['status'] != 'PAID' && $invoice['status'] != 'CANCELLED';
                $status_text = $statuses[$invoice['status']] ?? $invoice['status'];
                ?>
                <div class="role-card card-item fade-in-up" style="animation-delay:<?php echo $invIdx*0.04; ?>s">
                    <div class="role-card-header card-item-header">
                        <div class="d-flex align-items-center gap-3">
                            <div class="role-icon-box card-icon-box">
                                <i class="bi bi-receipt"></i>
                            </div>
                            <div>
                                <div class="role-name-text card-title"><?php echo htmlspecialchars($invoice['invoice_number']); ?>
<?php if (!empty($invoice['deleted_at'])): ?><span class="system-badge inactive ms-2">محذوف</span><?php endif; ?>
</div>
                                <div class="role-key-text card-subtitle"><i class="bi bi-calendar3 me-1"></i><?php echo date('Y/m/d', strtotime($invoice['invoice_date'])); ?></div>
                            </div>
                        </div>
                        <div class="d-flex gap-1 flex-wrap">
                            <?php if ($is_overdue): ?>
                                <span class="system-badge inactive"><i class="bi bi-exclamation-triangle-fill"></i> متأخرة</span>
                            <?php endif; ?>
                            <span class="system-badge <?php
                                switch ($invoice['status']) {
                                    case 'PAID': echo 'active'; break;
                                    case 'PARTIAL': echo 'pending'; break;
                                    case 'DRAFT': case 'ISSUED': echo 'info'; break;
                                    case 'OVERDUE': echo 'pending'; break;
                                    case 'CANCELLED': echo 'inactive'; break;
                                    default: echo 'disabled';
                                }
                            ?>">
                            <i class="bi <?php
                                switch ($invoice['status']) {
                                    case 'PAID': echo 'bi-check-circle-fill'; break;
                                    case 'PARTIAL': echo 'bi-clock-history'; break;
                                    case 'DRAFT': echo 'bi-file-earmark'; break;
                                    case 'ISSUED': echo 'bi-send'; break;
                                    case 'OVERDUE': echo 'bi-exclamation-triangle-fill'; break;
                                    case 'CANCELLED': echo 'bi-x-circle'; break;
                                    default: echo 'bi-question-circle';
                                }
                            ?>"></i>
                                <?php echo $status_text; ?>
                            </span>
                        </div>
                    </div>
                    <div class="role-card-body card-item-body">
                        <div class="role-desc card-desc">
                            <i class="bi bi-person-circle text-primary me-1"></i>
                            <?php echo htmlspecialchars(($invoice['patient_first_name'] ?? '') . ' ' . ($invoice['patient_last_name'] ?? '')); ?>
                            <span class="text-muted">(<?php echo htmlspecialchars($invoice['patient_number'] ?? '—'); ?>)</span>
                            <?php if (!empty($invoice['patient_phone'])): ?>
                            <br><i class="bi bi-telephone text-secondary me-1"></i><?php echo htmlspecialchars($invoice['patient_phone']); ?>
                            <?php endif; ?>
                        </div>
                        <div class="role-stats card-stats">
                            <span class="role-stat-item card-stat"><i class="bi bi-cash-stack <?php echo !empty($invoice['deleted_at']) ? 'text-danger' : 'text-primary'; ?>"></i><?php echo number_format(!empty($invoice['deleted_at']) ? 0 : $invoice['total_amount'], 2); ?> <?php echo $currency_symbol; ?></span>
                            <span class="role-stat-item card-stat"><i class="bi bi-check-circle text-success"></i><?php echo number_format($invoice['paid_amount'], 2); ?> <?php echo $currency_symbol; ?></span>
                            <span class="role-stat-item card-stat"><i class="bi bi-clock text-warning"></i><?php echo number_format($remaining, 2); ?> <?php echo $currency_symbol; ?></span>
                            <?php if (!empty($invoice['due_date'])): ?>
                            <span class="role-stat-item card-stat"><i class="bi bi-calendar-exclamation text-danger"></i><?php echo date('Y/m/d', strtotime($invoice['due_date'])); ?></span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- أزرار الإجراءات -->
                    <div class="role-actions card-item-footer invoice-actions">
                        <div class="action-row">
                            <?php if (hasPermission('invoices', 'allow_view')): ?>
                            <a href="view_invoice.php?id=<?php echo (int)$invoice['id']; ?>" class="action-btn card-action info view-btn" title="عرض التفاصيل">
                                <i class="bi bi-eye"></i><span>عرض</span>
                            </a>
                            <?php endif; ?>
                            <?php if (hasPermission('invoices', 'allow_print')): ?>
                            <a href="print_invoice.php?id=<?php echo (int)$invoice['id']; ?>" class="action-btn card-action print-btn" title="طباعة الفاتورة" target="_blank">
                                <i class="bi bi-printer"></i><span>طباعة</span>
                            </a>
                            <?php endif; ?>
                        </div>
                        <div class="action-row">
                            <?php if (hasPermission('invoices', 'allow_edit') && ($invoice['status'] != 'PAID' || isAdminUser()) && $invoice['status'] != 'CANCELLED' && (resourceBypassesAll('invoice') || canEditResource('invoice', (int)$invoice['id']))): ?>
                            <a href="edit_invoice.php?id=<?php echo (int)$invoice['id']; ?>" class="action-btn card-action warning edit-btn" title="تعديل الفاتورة">
                                <i class="bi bi-pencil"></i><span>تعديل</span>
                            </a>
                            <?php endif; ?>
                            <?php if (hasPermission('receipts', 'allow_add') && $remaining > 0 && $invoice['status'] != 'CANCELLED'): ?>
                            <a href="../Receivables/add.php?invoice_id=<?php echo (int)$invoice['id']; ?>" class="action-btn card-action cash-btn" title="تسجيل قبض">
                                <i class="bi bi-cash"></i><span>قبض</span>
                            </a>
                            <?php endif; ?>
                            <?php if (hasPermission('invoices', 'cancel') && ($invoice['status'] != 'PAID' || isAdminUser()) && $invoice['status'] != 'CANCELLED' && (resourceBypassesAll('invoice') || canCancelResource('invoice', (int)$invoice['id']))): ?>
                            <button class="action-btn card-action danger delete-btn" onclick="cancelInvoice(<?php echo (int)$invoice['id']; ?>, '<?php echo htmlspecialchars($invoice['invoice_number'], ENT_QUOTES); ?>')" title="إلغاء الفاتورة">
                                <i class="bi bi-x-lg"></i><span>إلغاء</span>
                            </button>
                            <?php endif; ?>
                        </div>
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

<script>
let currentInvoiceId = null;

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
        case 'yesterday':
            fromDate = new Date(today);
            fromDate.setDate(today.getDate() - 1);
            toDate = new Date(today);
            toDate.setDate(today.getDate() - 1);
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
        case 'quarter':
            fromDate = new Date(today);
            fromDate.setMonth(today.getMonth() - 3);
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

function filterByStatus(status) {
    const statusSelect = document.getElementById('statusSelect');
    if (statusSelect) statusSelect.value = status;
    const form = document.getElementById('filterForm');
    if (form) form.submit();
}

function openModal(invoiceId) {
    currentInvoiceId = invoiceId;
    const modal = document.getElementById('invoiceModal');
    const modalBody = document.getElementById('modalBody');
    if (!modal || !modalBody) return;

    modal.classList.add('active');
    modalBody.innerHTML = '<div style="text-align:center;padding:2rem;"><div class="loading-spinner" style="margin:0 auto;"></div><p style="margin-top:1rem;">جاري التحميل...</p></div>';

    fetch('get_invoice_details.php?id=' + invoiceId)
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                renderInvoiceDetails(data.data);
            } else {
                modalBody.innerHTML = '<div class="text-center text-danger py-3">' + (data.message || 'حدث خطأ في جلب البيانات') + '</div>';
            }
        })
        .catch(error => {
            console.error('Error:', error);
            modalBody.innerHTML = '<div class="text-center text-danger py-3">حدث خطأ في الاتصال بالخادم</div>';
        });
}

function closeModal() {
    const modal = document.getElementById('invoiceModal');
    if (modal) {
        modal.classList.remove('active');
        currentInvoiceId = null;
    }
}

function renderInvoiceDetails(data) {
    const modalBody = document.getElementById('modalBody');
    if (!modalBody) return;

    const statusText = data.status_text || data.status || '-';
    const remaining = (data.total_amount || 0) - (data.paid_amount || 0);

    modalBody.innerHTML = `
    <div class="p-3">
        <div class="text-center mb-4 border-bottom pb-3">
            <i class="bi bi-file-text fs-1 text-success"></i>
            <h4 class="mt-2">فاتورة إيرادات</h4>
            <p class="text-muted fw-bold">${data.invoice_number || ''}</p>
        </div>
        <div class="row g-3">
            <div class="col-6"><small class="text-muted">رقم الفاتورة</small><div class="fw-bold">${data.invoice_number || '-'}</div></div>
            <div class="col-6"><small class="text-muted">تاريخ الفاتورة</small><div>${data.invoice_date || '-'}</div></div>
            ${data.due_date ? `<div class="col-6"><small class="text-muted">تاريخ الاستحقاق</small><div>${data.due_date}</div></div>` : ''}
            <div class="col-6"><small class="text-muted">الحالة</small><div>${statusText}</div></div>
            <div class="col-12"><small class="text-muted">المريض</small><div class="fw-bold">${data.patient_name || '-'}</div><small class="text-muted">رقم الملف: ${data.patient_number || '-'}</small></div>
            <div class="col-12"><hr class="my-1"></div>
            <div class="col-6"><small class="text-muted">الإجمالي</small><div class="fs-5 fw-bold">${data.total_amount || 0} <?php echo $currency_symbol; ?></div></div>
            <div class="col-6"><small class="text-muted">المدفوع</small><div class="fs-5 fw-bold text-success">${data.paid_amount || 0} <?php echo $currency_symbol; ?></div></div>
            <div class="col-6"><small class="text-muted">المتبقي</small><div class="fs-5 fw-bold ${remaining > 0 ? 'text-danger' : 'text-success'}">${remaining} <?php echo $currency_symbol; ?></div></div>
            ${data.notes ? `<div class="col-12"><small class="text-muted">ملاحظات</small><div>${data.notes}</div></div>` : ''}
        </div>
        <div class="border-top mt-4 pt-3 text-center text-muted small">
            <i class="bi bi-user me-1"></i>تم بواسطة: ${data.created_by_name || '-'}<br>
            <i class="bi bi-clock me-1"></i>${data.created_at || '-'}
        </div>
    </div>
    `;
}

function printInvoice() {
    if (currentInvoiceId) {
        window.open('print_invoice.php?id=' + currentInvoiceId, '_blank');
    } else {
        showToast('يرجى فتح تفاصيل الفاتورة أولاً', 'error');
    }
}

function cancelInvoice(id, number) {
    const reason = prompt(`هل أنت متأكد من إلغاء الفاتورة ${number}؟\nيرجى إدخال سبب الإلغاء:`);
    if (!reason || reason.trim() === '') return;
    showLoading(true);
    fetch('cancel_invoice.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'invoice_id=' + id + '&cancellation_reason=' + encodeURIComponent(reason.trim()) + '&csrf_token=<?php echo generateCSRFToken(); ?>'
    })
    .then(response => response.json())
    .then(data => {
        showLoading(false);
        if (data.success) {
            showToast('تم إلغاء الفاتورة بنجاح', 'success');
            setTimeout(() => location.reload(), 1000);
        } else {
            showToast(data.message || 'حدث خطأ في إلغاء الفاتورة', 'error');
        }
    })
    .catch(error => {
        showLoading(false);
        showToast('حدث خطأ في الاتصال بالخادم', 'error');
        console.error('Error:', error);
    });
}

document.addEventListener('DOMContentLoaded', function() {
    const modalBackdrop = document.getElementById('invoiceModal');
    if (modalBackdrop) {
        modalBackdrop.addEventListener('click', function(e) {
            if (e.target === this) closeModal();
        });
    }
    document.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') closeModal();
    });

    // Patient autocomplete search
    (function() {
        var $input = $('#patientSearchInput');
        if (!$input.length) return;
        var $hidden = $('#patientIdHidden');
        var $box = $('#patientSearchResults');
        var timer = null;

        function esc(s) { return $('<div>').text(s == null ? '' : s).html(); }

        function render(list) {
            $box.empty();
            if (!list.length) {
                $box.css('display','none');
                return;
            }
            list.forEach(function(p) {
                var $a = $('<a class="header-search-item" href="#"></a>');
                var name = (p.label || '').split(' - ')[0];
                $a.append('<div class="hsi-name">' + esc(name) + '</div>');
                $a.append('<div class="hsi-num"><i class="fas fa-id-card me-1"></i>' + esc(p.patient_number) + '</div>');
                $a.on('click', function(e) {
                    e.preventDefault();
                    $hidden.val(p.id);
                    $input.val(p.label);
                    $box.css('display','none').empty();
                    $('#filterForm').submit();
                });
                $box.append($a);
            });
            $box.css('display','block');
        }

        $input.on('input', function() {
            var q = $.trim($input.val());
            clearTimeout(timer);
            if (q.length < 2) {
                $box.css('display','none').empty();
                if ($hidden.val() != '0') {
                    $hidden.val('0');
                    $('#filterForm').submit();
                }
                return;
            }
            timer = setTimeout(function() {
                fetch(BASE_URL + '/pages/appointments/appointments.php?action=search_patients&term=' + encodeURIComponent(q), {
                    headers: { 'X-CSRF-Token': window.csrfToken || '' }
                })
                .then(function(r) { return r.json(); })
                .then(function(data) {
                    if (data && data.error) { $box.css('display','none').empty(); return; }
                    render(Array.isArray(data) ? data : []);
                })
                .catch(function() { $box.css('display','none').empty(); });
            }, 250);
        });

        $(document).on('click', function(e) {
            if (!$(e.target).closest('#patientSearchInput, #patientSearchResults').length) {
                $box.css('display','none').empty();
            }
        });
        $input.on('keydown', function(e) {
            if (e.key === 'Escape') { $box.css('display','none').empty(); $input.blur(); }
        });
    })();
});
</script>

<?php include '../../includes/footer.php'; ?>
</body>
</html>
