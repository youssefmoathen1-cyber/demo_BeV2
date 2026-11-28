<?php
/**
 * صفحة إدارة أسعار الصرف - ClinicFlow System
 */

// تعريف الوصول المسموح
define('ACCESS_ALLOWED', true);

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    header('Location: ../../login.php');
    exit;
}

// =============================================
// 1. معالجة طلب تصدير البيانات
// =============================================
if (isset($_GET['export']) && $_GET['export'] === 'excel') {
    exportExchangeRatesToExcel($pdo);
    exit;
}

// =============================================
// 2. معالجة طلب تحديث سعر صرف فردي (AJAX)
// =============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] === 'XMLHttpRequest') {
    handleAjaxRequest($pdo);
    exit;
}

// =============================================
// 3. المتغيرات والإعدادات الأساسية
// =============================================
$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$base_currency_filter = isset($_GET['base_currency']) ? trim($_GET['base_currency']) : '';
$target_currency_filter = isset($_GET['target_currency']) ? trim($_GET['target_currency']) : '';
$is_active_filter = isset($_GET['is_active']) ? (int)$_GET['is_active'] : -1;
$date_from = isset($_GET['date_from']) ? $_GET['date_from'] : '';
$date_to = isset($_GET['date_to']) ? $_GET['date_to'] : '';

$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 20;
$offset = ($page - 1) * $limit;

// جلب العملات المتاحة
$currencies = [];
try {
    $stmt = $pdo->query("SELECT currency_code, currency_name, currency_name_ar, currency_symbol, is_primary, is_active FROM currencies WHERE is_active = 1 ORDER BY is_primary DESC, currency_code");
    $currencies = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching currencies: " . $e->getMessage());
}

// =============================================
// 4. بناء استعلام SQL الأساسي مع الفلاتر
// =============================================
$where_conditions = [];
$params = [];

if (!empty($search)) {
    $where_conditions[] = "(er.base_currency LIKE ? OR er.target_currency LIKE ? OR c.currency_name_ar LIKE ?)";
    $search_param = "%{$search}%";
    $params[] = $search_param;
    $params[] = $search_param;
    $params[] = $search_param;
}

if (!empty($base_currency_filter)) {
    $where_conditions[] = "er.base_currency = ?";
    $params[] = $base_currency_filter;
}

if (!empty($target_currency_filter)) {
    $where_conditions[] = "er.target_currency = ?";
    $params[] = $target_currency_filter;
}

if ($is_active_filter !== -1) {
    $where_conditions[] = "er.is_active = ?";
    $params[] = $is_active_filter;
}

if (!empty($date_from)) {
    $where_conditions[] = "er.effective_date >= ?";
    $params[] = $date_from;
}

if (!empty($date_to)) {
    $where_conditions[] = "er.effective_date <= ?";
    $params[] = $date_to;
}

// استبعاد السجلات المحذوفة (soft delete)
$where_conditions[] = "er.deleted_at IS NULL";

$where_clause = !empty($where_conditions) ? "WHERE " . implode(" AND ", $where_conditions) : "";

// =============================================
// 5. جلب البيانات الرئيسية مع الترحيل
// =============================================
$total_records = 0;
$total_pages = 0;
$exchange_rates = [];

try {
    // حساب العدد الإجمالي
    $count_sql = "SELECT COUNT(*) as total FROM exchange_rates er LEFT JOIN currencies c ON er.target_currency = c.currency_code {$where_clause}";
    $stmt = $pdo->prepare($count_sql);
    $stmt->execute($params);
    $total_records = $stmt->fetch(PDO::FETCH_ASSOC)['total'];
    $total_pages = ceil($total_records / $limit);

    // جلب البيانات
    $sql = "SELECT 
                er.*,
                c.currency_name_ar,
                c.currency_name,
                c.currency_symbol,
                c.is_primary,
                u.full_name as created_by_name
            FROM exchange_rates er
            LEFT JOIN currencies c ON er.target_currency = c.currency_code
            LEFT JOIN users u ON er.created_by = u.id
            {$where_clause}
            ORDER BY er.is_active DESC, er.effective_date DESC, er.base_currency ASC, er.target_currency ASC
            LIMIT {$limit} OFFSET {$offset}";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $exchange_rates = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
} catch (PDOException $e) {
    error_log("Error fetching exchange rates: " . $e->getMessage());
    $error_message = "حدث خطأ في جلب البيانات: ";
}

// جلب العملات الأساسية المتاحة
$base_currencies = [];
try {
    $stmt = $pdo->query("SELECT DISTINCT base_currency FROM exchange_rates ORDER BY base_currency");
    $base_currencies = $stmt->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('USD', $base_currencies)) {
        array_unshift($base_currencies, 'USD');
    }
} catch (PDOException $e) {
    error_log("Error fetching base currencies: " . $e->getMessage());
}

// جلب العملات الهدف المتاحة
$target_currencies = [];
try {
    $stmt = $pdo->query("SELECT DISTINCT target_currency FROM exchange_rates ORDER BY target_currency");
    $target_currencies = $stmt->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException $e) {
    error_log("Error fetching target currencies: " . $e->getMessage());
}

// معلومات العيادة
$clinic_info = getClinicInfo($pdo);
$default_currency = 'USD';
$stmt = $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'default_currency' LIMIT 1");
if ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
    $default_currency = $row['setting_value'];
}

include '../../includes/header.php';
?>

<style>
    .rates-table-container {
        background: var(--card-bg);
        border-radius: 20px;
        overflow-x: auto;
        box-shadow: var(--shadow-sm);
    }
    .rates-table {
        width: 100%;
        border-collapse: collapse;
    }
    .rates-table th,
    .rates-table td {
        padding: 1rem;
        text-align: right;
        border-bottom: 1px solid var(--border);
    }
    .rates-table th {
        background: var(--light);
        font-weight: 600;
    }
    .status-badge-active {
        background: rgba(22,163,74,0.12);
        color: var(--success);
        padding: 0.25rem 0.75rem;
        border-radius: 20px;
        font-size: 0.75rem;
    }
    .status-badge-inactive {
        background: rgba(220,38,38,0.12);
        color: var(--danger);
        padding: 0.25rem 0.75rem;
        border-radius: 20px;
        font-size: 0.75rem;
    }
    .btn-sm-custom {
        padding: 0.25rem 0.5rem;
        font-size: 0.75rem;
        border-radius: 8px;
    }
    .modal-backdrop-custom {
        position: fixed;
        top: 0; left: 0; right: 0; bottom: 0;
        background: rgba(0,0,0,0.5);
        display: none;
        justify-content: center;
        align-items: center;
        z-index: 1050;
    }
    .modal-backdrop-custom.active { display: flex; }
</style>

<!-- Modal إضافة / تعديل سعر صرف -->
<div id="rateModal" class="modal-backdrop-custom">
    <div class="modal-content" style="max-width: 500px; width: 90%; background: var(--card-bg); border-radius: 20px;">
            <div class="modal-header" style="padding: 1rem; border-bottom: 1px solid var(--border-color);">
            <h5 class="modal-title" id="modalTitle">إضافة سعر صرف جديد</h5>
            <button type="button" class="btn-close" onclick="closeModal()"></button>
        </div>
        <form id="rateForm">
            <input type="hidden" name="rate_id" id="rate_id" value="0">
            <div class="modal-body" style="padding: 1rem;">
                <div class="mb-3">
                    <label class="form-label">العملة الأساسية</label>
                    <select class="form-select" name="base_currency" id="base_currency" required>
                        <option value="">اختر العملة الأساسية</option>
                        <?php foreach ($currencies as $curr): ?>
                        <option value="<?php echo htmlspecialchars($curr['currency_code']); ?>">
                            <?php echo htmlspecialchars($curr['currency_name_ar'] . ' (' . $curr['currency_code'] . ')'); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label">العملة الهدف</label>
                    <select class="form-select" name="target_currency" id="target_currency" required>
                        <option value="">اختر العملة الهدف</option>
                        <?php foreach ($currencies as $curr): ?>
                        <option value="<?php echo htmlspecialchars($curr['currency_code']); ?>">
                            <?php echo htmlspecialchars($curr['currency_name_ar'] . ' (' . $curr['currency_code'] . ')'); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label">سعر الصرف</label>
                    <input type="number" step="0.0001" class="form-control" name="exchange_rate" id="exchange_rate" 
                           placeholder="مثال: 3.75" required>
                    <small class="text-muted">1 عملة أساسية = سعر الصرف عملة هدف</small>
                </div>
                <div class="mb-3">
                    <label class="form-label">تاريخ السريان</label>
                    <input type="date" class="form-control" name="effective_date" id="effective_date" 
                           value="<?php echo date('Y-m-d'); ?>">
                </div>
                <div class="form-check">
                    <input type="checkbox" class="form-check-input" name="is_active" id="is_active" value="1" checked>
                    <label class="form-check-label">نشط</label>
                </div>
            </div>
            <div class="modal-footer" style="padding: 1rem; border-top: 1px solid var(--border-color);">
                <button type="button" class="btn btn-secondary" onclick="closeModal()">إلغاء</button>
                <button type="submit" class="btn btn-primary" id="submitBtn">حفظ</button>
            </div>
        </form>
    </div>
</div>

<div class="container-fluid py-3 px-3 px-md-4">
    <!-- رأس الصفحة -->
    <div class="page-header">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h4><i class="bi bi-currency-exchange me-2"></i> أسعار الصرف</h4>
                <p class="mb-0 small opacity-75">إدارة أسعار صرف العملات للمعاملات المالية</p>
            </div>
            <div>
                <button type="button" class="btn btn-light" onclick="openAddModal()">
                    <i class="bi bi-plus-lg"></i> سعر صرف جديد
                </button>
                <button type="button" class="btn btn-outline-light ms-2" onclick="refreshRates()">
                    <i class="bi bi-arrow-repeat"></i> تحديث الأسعار
                </button>
                <button type="button" class="btn btn-outline-light ms-2" onclick="fetchSptodayRates()" title="جلب الأسعار من sp-today.com (تلقائي كل 30 دقيقة)">
                    <i class="bi bi-cloud-download"></i> جلب من sp-today
                </button>
                <a href="?export=excel" class="btn btn-outline-light ms-2">
                    <i class="bi bi-file-excel"></i> تصدير
                </a>
            </div>
        </div>
    </div>

    <!-- بطاقات الإحصائيات -->
    <div class="stats-grid">
        <div class="stat-card">
            <div class="stat-value"><?php echo number_format($total_records); ?></div>
            <div class="text-muted small">إجمالي أسعار الصرف</div>
        </div>
        <div class="stat-card">
            <div class="stat-value"><?php echo count($currencies); ?></div>
            <div class="text-muted small">العملات المتاحة</div>
        </div>
        <div class="stat-card">
            <div class="stat-value"><?php echo htmlspecialchars($default_currency); ?></div>
            <div class="text-muted small">العملة الأساسية</div>
        </div>
        <div class="stat-card">
            <div class="stat-value" id="lastUpdate">-</div>
            <div class="text-muted small">آخر تحديث</div>
        </div>
    </div>

    <!-- فلتر البحث -->
    <div class="filter-card">
        <form method="GET" action="?" id="filterForm">
            <div class="row g-2">
                <div class="col-md-3">
                    <input type="text" class="form-control form-control-sm" name="search" placeholder="بحث..." value="<?php echo htmlspecialchars($search); ?>">
                </div>
                <div class="col-md-2">
                    <select class="form-select form-select-sm" name="base_currency">
                        <option value="">كل العملات الأساسية</option>
                        <?php foreach ($base_currencies as $bc): ?>
                            <option value="<?php echo htmlspecialchars($bc); ?>" <?php echo $base_currency_filter == $bc ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($bc); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <select class="form-select form-select-sm" name="target_currency">
                        <option value="">كل العملات الهدف</option>
                        <?php foreach ($target_currencies as $tc): ?>
                            <option value="<?php echo htmlspecialchars($tc); ?>" <?php echo $target_currency_filter == $tc ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($tc); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <select class="form-select form-select-sm" name="is_active">
                        <option value="-1">الكل</option>
                        <option value="1" <?php echo $is_active_filter == 1 ? 'selected' : ''; ?>>نشط</option>
                        <option value="0" <?php echo $is_active_filter == 0 ? 'selected' : ''; ?>>غير نشط</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <select class="form-select form-select-sm" name="limit" onchange="this.form.submit()">
                        <option value="10" <?php echo $limit == 10 ? 'selected' : ''; ?>>10 للصفحة</option>
                        <option value="20" <?php echo $limit == 20 ? 'selected' : ''; ?>>20 للصفحة</option>
                        <option value="50" <?php echo $limit == 50 ? 'selected' : ''; ?>>50 للصفحة</option>
                        <option value="100" <?php echo $limit == 100 ? 'selected' : ''; ?>>100 للصفحة</option>
                    </select>
                </div>
                <div class="col-md-1">
                    <button type="submit" class="btn btn-primary btn-sm w-100">بحث</button>
                </div>
            </div>
        </form>
    </div>

    <!-- جدول أسعار الصرف -->
    <div class="rates-table-container">
        <?php if (isset($error_message)): ?>
            <div class="alert alert-danger m-3"><?php echo $error_message; ?></div>
        <?php elseif (empty($exchange_rates)): ?>
            <div class="text-center py-5">
                <i class="bi bi-inbox fs-1 text-muted"></i>
                <p class="text-muted mt-2">لا توجد أسعار صرف مسجلة</p>
                <button type="button" class="btn btn-primary" onclick="openAddModal()">إضافة سعر صرف جديد</button>
            </div>
        <?php else: ?>
            <table class="rates-table">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>العملة الأساسية</th>
                        <th>العملة الهدف</th>
                        <th>سعر الصرف</th>
                        <th>تاريخ السريان</th>
                        <th>الحالة</th>
                        <th>تاريخ الإنشاء</th>
                        <th>الإجراءات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($exchange_rates as $index => $rate): ?>
                    <tr>
                        <td><?php echo $offset + $index + 1; ?></td>
                        <td>
                            <strong><?php echo htmlspecialchars($rate['base_currency']); ?></strong>
                        </td>
                        <td>
                            <?php echo htmlspecialchars($rate['target_currency']); ?>
                            <small class="text-muted d-block"><?php echo htmlspecialchars($rate['currency_name_ar'] ?? ''); ?></small>
                        </td>
                        <td class="fw-bold text-primary">
                            1 <?php echo $rate['base_currency']; ?> = 
                            <?php echo number_format($rate['exchange_rate'], 4); ?> <?php echo $rate['target_currency']; ?>
                        </td>
                        <td><?php echo date('Y/m/d', strtotime($rate['effective_date'])); ?></td>
                        <td>
                            <?php if ($rate['is_active']): ?>
                                <span class="status-badge-active"><i class="bi bi-check-circle-fill"></i> نشط</span>
                            <?php else: ?>
                                <span class="status-badge-inactive"><i class="bi bi-x-circle-fill"></i> غير نشط</span>
                            <?php endif; ?>
                        </td>
                        <td><?php echo date('Y/m/d', strtotime($rate['created_at'])); ?></td>
                        <td>
                            <div class="btn-group btn-group-sm" role="group">
                                <button class="btn btn-outline-warning" onclick="editRate(<?php echo $rate['id']; ?>)" title="تعديل">
                                    <i class="bi bi-pencil"></i>
                                </button>
                                <button class="btn btn-outline-info" onclick="viewRate(<?php echo $rate['id']; ?>)" title="عرض">
                                    <i class="bi bi-eye"></i>
                                </button>
                                <button class="btn btn-outline-<?php echo $rate['is_active'] ? 'danger' : 'success'; ?>"
                                        onclick="toggleRateStatus(<?php echo $rate['id']; ?>, <?php echo $rate['is_active']; ?>)"
                                        title="<?php echo $rate['is_active'] ? 'تعطيل' : 'تفعيل'; ?>">
                                    <i class="bi bi-<?php echo $rate['is_active'] ? 'x-circle' : 'check-circle'; ?>"></i>
                                </button>
                                <button class="btn btn-outline-dark" onclick="deleteRate(<?php echo $rate['id']; ?>)" title="حذف">
                                    <i class="bi bi-trash"></i>
                                </button>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

    <!-- ترقيم الصفحات -->
    <?php if ($total_pages > 1): ?>
        <div class="d-flex justify-content-between align-items-center mt-3 flex-wrap gap-2">
            <div class="text-muted small">
                عرض <?php echo min($offset + 1, $total_records); ?> - <?php echo min($offset + $limit, $total_records); ?>
                من <?php echo number_format($total_records); ?>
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

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
// ==================== دوال عامة ====================
function showLoading(show) {
    const overlay = document.getElementById('loadingOverlay');
    if (overlay) {
        overlay.style.display = show ? 'flex' : 'none';
    }
}

// ==================== تحديث تاريخ آخر تحديث ====================
function updateLastUpdateInfo() {
    fetch('get_last_update.php')
        .then(response => response.json())
        .then(data => {
            const lastUpdateSpan = document.getElementById('lastUpdate');
            if (lastUpdateSpan) {
                if (data.success && data.last_update) {
                    lastUpdateSpan.innerHTML = data.last_update;
                } else {
                    lastUpdateSpan.innerHTML = 'غير متوفر';
                }
            }
        })
        .catch(error => {
            console.error('Error:', error);
            const lastUpdateSpan = document.getElementById('lastUpdate');
            if (lastUpdateSpan) lastUpdateSpan.innerHTML = 'خطأ';
        });
}

// ==================== جلب الأسعار من sp-today.com ====================
function fetchSptodayRates() {
    Swal.fire({
        title: 'جلب الأسعار من sp-today.com',
        text: 'سيتم جلب أحدث أسعار الصرف من موقع الليرة اليوم وتحديث الجدول.',
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#198754',
        confirmButtonText: 'نعم، جلب',
        cancelButtonText: 'إلغاء'
    }).then((result) => {
        if (!result.isConfirmed) return;
        showLoading(true);
        fetch('sptoday_sync.php?force=1', { credentials: 'same-origin' })
            .then(response => response.json())
            .then(data => {
                showLoading(false);
                if (data.success) {
                    Swal.fire({
                        icon: 'success', title: 'تم الجلب', text: data.message,
                        confirmButtonColor: '#198754'
                    }).then(() => location.reload());
                } else {
                    Swal.fire({ icon: 'error', title: 'خطأ', text: data.message || 'تعذّر الجلب' });
                }
            })
            .catch(error => {
                showLoading(false);
                Swal.fire({ icon: 'error', title: 'خطأ', text: 'تعذّر الاتصال: ' + error });
            });
    });
}

// ==================== تحديث أسعار الصرف من API ====================
function refreshRates() {
    Swal.fire({
        title: 'تحديث أسعار الصرف',
        text: 'هل تريد تحديث أسعار الصرف من المصدر الخارجي؟',
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#17a2b8',
        confirmButtonText: 'نعم، تحديث',
        cancelButtonText: 'إلغاء'
    }).then((result) => {
        if (result.isConfirmed) {
            showLoading(true);
            
            fetch('update_rates.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: new URLSearchParams({
                    csrf_token: '<?php echo generateCSRFToken(); ?>'
                })
            })
            .then(response => response.json())
            .then(data => {
                showLoading(false);
                if (data.success) {
                    Swal.fire({
                        icon: 'success',
                        title: 'تم التحديث',
                        text: data.message,
                        confirmButtonColor: '#17a2b8'
                    }).then(() => {
                        location.reload();
                    });
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'خطأ',
                        text: data.message || 'حدث خطأ في تحديث الأسعار',
                        confirmButtonColor: '#17a2b8'
                    });
                }
            })
            .catch(error => {
                showLoading(false);
                Swal.fire({
                    icon: 'error',
                    title: 'خطأ',
                    text: 'حدث خطأ في الاتصال بالخادم',
                    confirmButtonColor: '#17a2b8'
                });
                console.error('Error:', error);
            });
        }
    });
}

// ==================== تبديل حالة سعر الصرف ====================
function toggleRateStatus(id, currentStatus) {
    const newStatus = currentStatus ? 0 : 1;
    const actionText = newStatus ? 'تفعيل' : 'تعطيل';
    
    Swal.fire({
        title: `${actionText} سعر الصرف`,
        text: `هل أنت متأكد من ${actionText} هذا السعر؟`,
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#17a2b8',
        confirmButtonText: `نعم، ${actionText}`,
        cancelButtonText: 'إلغاء'
    }).then((result) => {
        if (result.isConfirmed) {
            showLoading(true);
            
            fetch('save_rate.php', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                },
                body: new URLSearchParams({
                    action: 'toggle',
                    rate_id: id,
                    is_active: newStatus,
                    csrf_token: '<?php echo generateCSRFToken(); ?>'
                })
            })
            .then(response => response.json())
            .then(data => {
                showLoading(false);
                if (data.success) {
                    Swal.fire({
                        icon: 'success',
                        title: 'تم',
                        text: data.message,
                        confirmButtonColor: '#17a2b8'
                    }).then(() => {
                        location.reload();
                    });
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'خطأ',
                        text: data.message || 'حدث خطأ',
                        confirmButtonColor: '#17a2b8'
                    });
                }
            })
            .catch(error => {
                showLoading(false);
                Swal.fire({
                    icon: 'error',
                    title: 'خطأ',
                    text: 'حدث خطأ في الاتصال بالخادم',
                    confirmButtonColor: '#17a2b8'
                });
                console.error('Error:', error);
            });
        }
    });
}

// ==================== فتح مودال الإضافة ====================
function openAddModal() {
    document.getElementById('modalTitle').innerHTML = 'إضافة سعر صرف جديد';
    document.getElementById('rate_id').value = '0';
    document.getElementById('base_currency').value = '';
    document.getElementById('target_currency').value = '';
    document.getElementById('exchange_rate').value = '';
    document.getElementById('effective_date').value = new Date().toISOString().split('T')[0];
    document.getElementById('is_active').checked = true;
    document.getElementById('rateModal').classList.add('active');
}

// ==================== تعديل سعر الصرف ====================
function editRate(id) {
    showLoading(true);
    fetch('get_rate.php?id=' + id)
        .then(response => response.json())
        .then(data => {
            showLoading(false);
            if (data.success) {
                document.getElementById('modalTitle').innerHTML = 'تعديل سعر الصرف';
                document.getElementById('rate_id').value = data.data.id;
                document.getElementById('base_currency').value = data.data.base_currency;
                document.getElementById('target_currency').value = data.data.target_currency;
                document.getElementById('exchange_rate').value = data.data.exchange_rate;
                document.getElementById('effective_date').value = data.data.effective_date;
                document.getElementById('is_active').checked = data.data.is_active == 1;
                document.getElementById('rateModal').classList.add('active');
            } else {
                Swal.fire({
                    icon: 'error',
                    title: 'خطأ',
                    text: data.message || 'حدث خطأ في جلب البيانات',
                    confirmButtonColor: '#17a2b8'
                });
            }
        })
        .catch(error => {
            showLoading(false);
            Swal.fire({
                icon: 'error',
                title: 'خطأ',
                text: 'حدث خطأ في الاتصال بالخادم',
                confirmButtonColor: '#17a2b8'
            });
            console.error('Error:', error);
        });
}

// ==================== عرض تفاصيل سعر الصرف ====================
function viewRate(id) {
    showLoading(true);
    fetch('get_rate.php?id=' + id)
        .then(response => response.json())
        .then(data => {
            showLoading(false);
            if (data.success) {
                Swal.fire({
                    title: 'تفاصيل سعر الصرف',
                    html: `
                        <div style="text-align: right;">
                            <p><strong>العملة الأساسية:</strong> ${data.data.base_currency}</p>
                            <p><strong>العملة الهدف:</strong> ${data.data.target_currency}</p>
                            <p><strong>سعر الصرف:</strong> 1 ${data.data.base_currency} = ${parseFloat(data.data.exchange_rate).toFixed(4)} ${data.data.target_currency}</p>
                            <p><strong>تاريخ السريان:</strong> ${data.data.effective_date}</p>
                            <p><strong>الحالة:</strong> ${data.data.is_active ? 'نشط' : 'غير نشط'}</p>
                            <p><strong>تاريخ الإنشاء:</strong> ${data.data.created_at}</p>
                            <p><strong>أنشئ بواسطة:</strong> ${data.data.created_by_name || '-'}</p>
                        </div>
                    `,
                    icon: 'info',
                    confirmButtonColor: '#17a2b8'
                });
            } else {
                Swal.fire({
                    icon: 'error',
                    title: 'خطأ',
                    text: data.message || 'حدث خطأ في جلب البيانات',
                    confirmButtonColor: '#17a2b8'
                });
            }
        })
        .catch(error => {
            showLoading(false);
            Swal.fire({
                icon: 'error',
                title: 'خطأ',
                text: 'حدث خطأ في الاتصال بالخادم',
                confirmButtonColor: '#17a2b8'
            });
            console.error('Error:', error);
        });
}

// ==================== حذف سعر الصرف ====================
function deleteRate(id) {
    Swal.fire({
        title: 'حذف سعر الصرف',
        text: 'هل أنت متأكد من حذف هذا السعر؟ لا يمكن التراجع عن العملية.',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        cancelButtonColor: '#3085d6',
        confirmButtonText: 'نعم، حذف',
        cancelButtonText: 'إلغاء'
    }).then((result) => {
        if (result.isConfirmed) {
            showLoading(true);

            const fd = new FormData();
            fd.append('action', 'delete');
            fd.append('rate_id', id);
            fd.append('csrf_token', '<?php echo generateCSRFToken(); ?>');

            fetch('save_rate.php', {
                method: 'POST',
                body: fd
            })
            .then(response => response.json())
            .then(data => {
                showLoading(false);
                if (data.success) {
                    Swal.fire({
                        icon: 'success',
                        title: 'تم الحذف',
                        text: data.message,
                        confirmButtonColor: '#17a2b8'
                    }).then(() => {
                        location.reload();
                    });
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'خطأ',
                        text: data.message || 'حدث خطأ في حذف السعر',
                        confirmButtonColor: '#17a2b8'
                    });
                }
            })
            .catch(error => {
                showLoading(false);
                Swal.fire({
                    icon: 'error',
                    title: 'خطأ',
                    text: 'حدث خطأ في الاتصال بالخادم',
                    confirmButtonColor: '#17a2b8'
                });
                console.error('Error:', error);
            });
        }
    });
}

// ==================== إغلاق المودال ====================
function closeModal() {
    document.getElementById('rateModal').classList.remove('active');
}

// ==================== معالجة إرسال النموذج ====================
document.getElementById('rateForm')?.addEventListener('submit', function(e) {
    e.preventDefault();
    
    const baseCurrency = document.getElementById('base_currency').value;
    const targetCurrency = document.getElementById('target_currency').value;
    const exchangeRate = document.getElementById('exchange_rate').value;
    
    if (!baseCurrency || !targetCurrency || !exchangeRate) {
        Swal.fire({
            icon: 'error',
            title: 'خطأ',
            text: 'يرجى تعبئة جميع الحقول المطلوبة',
            confirmButtonColor: '#17a2b8'
        });
        return;
    }
    
    if (baseCurrency === targetCurrency) {
        Swal.fire({
            icon: 'error',
            title: 'خطأ',
            text: 'لا يمكن إضافة سعر صرف لنفس العملة',
            confirmButtonColor: '#17a2b8'
        });
        return;
    }
    
    if (parseFloat(exchangeRate) <= 0) {
        Swal.fire({
            icon: 'error',
            title: 'خطأ',
            text: 'يرجى إدخال سعر صرف صحيح أكبر من صفر',
            confirmButtonColor: '#17a2b8'
        });
        return;
    }
    
    const submitBtn = document.getElementById('submitBtn');
    submitBtn.disabled = true;
    submitBtn.innerHTML = 'جاري الحفظ...';
    
    const formData = new FormData(this);
    formData.append('action', 'save');
    formData.append('csrf_token', '<?php echo generateCSRFToken(); ?>');
    
    fetch('save_rate.php', {
        method: 'POST',
        body: formData
    })
    .then(response => response.json())
    .then(data => {
        submitBtn.disabled = false;
        submitBtn.innerHTML = 'حفظ';
        
        if (data.success) {
            Swal.fire({
                icon: 'success',
                title: 'تم الحفظ',
                text: data.message,
                confirmButtonColor: '#17a2b8'
            }).then(() => {
                location.reload();
            });
        } else {
            Swal.fire({
                icon: 'error',
                title: 'خطأ',
                text: data.message || 'حدث خطأ في حفظ البيانات',
                confirmButtonColor: '#17a2b8'
            });
        }
    })
    .catch(error => {
        submitBtn.disabled = false;
        submitBtn.innerHTML = 'حفظ';
        Swal.fire({
            icon: 'error',
            title: 'خطأ',
            text: 'حدث خطأ في الاتصال بالخادم',
            confirmButtonColor: '#17a2b8'
        });
        console.error('Error:', error);
    });
});

// ==================== إغلاق المودال عند النقر خارج المحتوى ====================
document.getElementById('rateModal')?.addEventListener('click', function(e) {
    if (e.target === this) closeModal();
});

// ==================== تهيئة الصفحة ====================
document.addEventListener('DOMContentLoaded', function() {
    updateLastUpdateInfo();
    setInterval(updateLastUpdateInfo, 30000);
});
</script>

<?php include '../../includes/footer.php'; ?>
</body>
</html>

<?php
// =============================================
// دوال مساعدة للصفحة
// =============================================

/**
 * تصدير أسعار الصرف إلى CSV
 */
function exportExchangeRatesToExcel($pdo) {
    try {
        $sql = "SELECT 
                    er.base_currency,
                    er.target_currency,
                    c.currency_name_ar,
                    er.exchange_rate,
                    er.effective_date,
                    CASE WHEN er.is_active = 1 THEN 'نشط' ELSE 'غير نشط' END as status,
                    er.created_at
                FROM exchange_rates er
                LEFT JOIN currencies c ON er.target_currency = c.currency_code
                ORDER BY er.is_active DESC, er.effective_date DESC, er.base_currency ASC, er.target_currency ASC";
        
        $stmt = $pdo->query($sql);
        $data = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="exchange_rates_' . date('Y-m-d') . '.csv"');
        
        $output = fopen('php://output', 'w');
        fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF)); // BOM for UTF-8
        
        fputcsv($output, ['العملة الأساسية', 'العملة الهدف', 'اسم العملة', 'سعر الصرف', 'تاريخ السريان', 'الحالة', 'تاريخ الإنشاء']);
        
        foreach ($data as $row) {
            fputcsv($output, [
                $row['base_currency'],
                $row['target_currency'],
                $row['currency_name_ar'] ?? '',
                number_format($row['exchange_rate'], 4),
                date('Y-m-d', strtotime($row['effective_date'])),
                $row['status'],
                date('Y-m-d H:i', strtotime($row['created_at']))
            ]);
        }
        
        fclose($output);
        exit;
        
    } catch (PDOException $e) {
        error_log("Export error: " . $e->getMessage());
        echo "حدث خطأ في تصدير البيانات";
        exit;
    }
}

/**
 * معالجة طلبات AJAX
 */
function handleAjaxRequest($pdo) {
    $action = isset($_POST['action']) ? $_POST['action'] : '';
    
    if ($action === 'toggle') {
        if (!canEdit('exchange_rates')) {
            echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية التعديل']);
            exit;
        }
        $rate_id = isset($_POST['rate_id']) ? (int)$_POST['rate_id'] : 0;
        $is_active = isset($_POST['is_active']) ? (int)$_POST['is_active'] : 0;
        
        if ($rate_id <= 0) {
            echo json_encode(['success' => false, 'message' => 'معرف غير صحيح']);
            exit;
        }
        
        try {
            $stmt = $pdo->prepare("UPDATE exchange_rates SET is_active = ?, updated_at = NOW() WHERE id = ?");
            $stmt->execute([$is_active, $rate_id]);
            
            echo json_encode(['success' => true, 'message' => 'تم ' . ($is_active ? 'تفعيل' : 'تعطيل') . ' سعر الصرف بنجاح']);
            
        } catch (PDOException $e) {
            error_log("Toggle error: " . $e->getMessage());
            echo json_encode(['success' => false, 'message' => 'حدث خطأ: ']);
        }
        exit;
    }
    
    echo json_encode(['success' => false, 'message' => 'إجراء غير معروف']);
    exit;
}
?>