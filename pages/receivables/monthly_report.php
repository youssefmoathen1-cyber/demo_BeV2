<?php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

canView('receivables');

$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$date_from = isset($_GET['date_from']) ? trim($_GET['date_from']) : date('Y-m-01');
$date_to = isset($_GET['date_to']) ? trim($_GET['date_to']) : date('Y-m-d');

$is_admin = isAdminOrAccountant();
$where_conditions = ["r.id NOT IN (SELECT receivable_id FROM patient_credit_consumptions WHERE receivable_id IS NOT NULL)"];

$params = [];

if (!$is_admin) {
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $eid = isset($_SESSION['employee_id']) ? (int)$_SESSION['employee_id'] : 0;
    if ($uid > 0 || $eid > 0) {
        $where_conditions[] = "r.id IN (
            SELECT DISTINCT xr.id FROM receivables xr
            LEFT JOIN invoices inv ON xr.invoice_id = inv.id
            LEFT JOIN patient_visits pv ON inv.visit_id = pv.id
            WHERE xr.created_by = $uid
            OR ($eid > 0 AND pv.doctor_id = $eid)
        )";
    } else {
        $where_conditions[] = "1=0";
    }
}

if (!empty($search)) {
    $where_conditions[] = "(r.receipt_number LIKE ? OR r.advance_number LIKE ? OR i.invoice_number LIKE ? OR p.first_name LIKE ? OR p.last_name LIKE ? OR p.patient_number LIKE ?)";
    $search_param = "%{$search}%";
    $params[] = $search_param;
    $params[] = $search_param;
    $params[] = $search_param;
    $params[] = $search_param;
    $params[] = $search_param;
    $params[] = $search_param;
}

if (!empty($date_from)) {
    $where_conditions[] = "DATE(r.payment_date) >= ?";
    $params[] = $date_from;
}

if (!empty($date_to)) {
    $where_conditions[] = "DATE(r.payment_date) <= ?";
    $params[] = $date_to;
}

$where_clause = implode(" AND ", $where_conditions);

try {
    // Monthly transaction type statistics
    $stats_sql = "
        SELECT 
            DATE_FORMAT(r.payment_date, '%Y-%m') as month,
            r.transaction_type,
            COUNT(*) as count,
            COALESCE(SUM(r.amount_in_usd), 0) as total_usd,
            COALESCE(SUM(r.amount_paid), 0) as total_paid
        FROM receivables r
        LEFT JOIN invoices i ON r.invoice_id = i.id
        LEFT JOIN patients p ON r.patient_id = p.id
        WHERE {$where_clause}
        GROUP BY DATE_FORMAT(r.payment_date, '%Y-%m'), r.transaction_type
        ORDER BY month DESC, r.transaction_type
    ";
    $stmt = $pdo->prepare($stats_sql);
    $stmt->execute($params);
    $monthly_stats = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Overall totals
    $total_sql = "
        SELECT 
            r.transaction_type,
            COUNT(*) as total_count,
            COALESCE(SUM(r.amount_in_usd), 0) as total_usd
        FROM receivables r
        LEFT JOIN invoices i ON r.invoice_id = i.id
        WHERE {$where_clause}
        GROUP BY r.transaction_type
        ORDER BY total_count DESC
    ";
    $stmt = $pdo->prepare($total_sql);
    $stmt->execute($params);
    $overall_totals = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Organize data by month
    $months = [];
    foreach ($monthly_stats as $row) {
        $month = $row['month'];
        if (!isset($months[$month])) {
            $months[$month] = [
                'month' => $month,
                'types' => [],
                'total_count' => 0,
                'total_usd' => 0
            ];
        }
        $months[$month]['types'][] = $row;
        $months[$month]['total_count'] += $row['count'];
        $months[$month]['total_usd'] += $row['total_usd'];
    }

    // Transaction type labels
    $type_labels = [
        'PAYMENT' => 'دفعة',
        'REFUND' => 'مرتجع',
        'EXCHANGE_OUT' => 'صرف عملة',
        'ADVANCE' => 'دفعة تحت الحساب',
        'ExADV' => 'توزيع دفعة',
    ];

    $type_colors = [
        'PAYMENT' => 'success',
        'REFUND' => 'danger',
        'EXCHANGE_OUT' => 'warning',
        'ADVANCE' => 'info',
        'ExADV' => 'dark',
    ];

} catch (PDOException $e) {
    error_log("Error fetching monthly stats: " . $e->getMessage());
    showMessage('danger', 'حدث خطأ في جلب البيانات: ');
}

$clinic_info = getClinicInfo($pdo);

include '../../includes/header.php';
?>

<div class="container-fluid py-3 px-3 px-md-4">
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-graph-up me-2"></i> التقرير الشهري لحركات القبض</h2>
                <p class="mb-0 small">إحصائيات نوع المعاملة شهرياً</p>
            </div>
        </div>
    </div>

    <?php if (isset($_SESSION['message'])): ?>
        <div class="alert alert-<?php echo $_SESSION['message']['type']; ?> alert-dismissible fade show" role="alert">
            <?php echo $_SESSION['message']['text']; ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php unset($_SESSION['message']); ?>
    <?php endif; ?>

    <div class="filter-card no-print mb-4">
        <form method="GET" action="?" id="filterForm" autocomplete="off">
            <div class="filter-group">
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-search"></i> بحث</label>
                    <input type="text" class="filter-input" name="search" id="searchInput"
                           placeholder="رقم الإيصال / رقم الفاتورة / اسم المريض"
                           value="<?php echo htmlspecialchars($search); ?>" autocomplete="off">
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-calendar"></i> من</label>
                    <input type="date" class="filter-input" name="date_from" id="dateFrom" 
                           value="<?php echo htmlspecialchars($date_from); ?>" autocomplete="off">
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-calendar"></i> إلى</label>
                    <input type="date" class="filter-input" name="date_to" id="dateTo" 
                           value="<?php echo htmlspecialchars($date_to); ?>" autocomplete="off">
                </div>
                <div class="filter-item" style="flex: 0 0 auto; align-self: end;">
                    <button type="submit" class="btn btn-primary-custom" style="width: 100%; padding: 0.5rem 1rem;">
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
            <button type="button" class="quick-filter-btn reset-btn" onclick="resetFilters()"><i class="bi bi-arrow-counterclockwise"></i>إعادة ضبط</button>
        </div>
    </div>

    <!-- Overall Totals -->
    <div class="row g-3 mb-4">
        <?php foreach ($overall_totals as $total): 
            $type = $total['transaction_type'];
            $label = $type_labels[$type] ?? $type;
            $color = $type_colors[$type] ?? 'secondary';
        ?>
            <div class="col-md-3 col-sm-6">
                <div class="stat-card">
                    <div class="stat-icon bg-<?php echo $color; ?> text-white"><i class="bi bi-receipt"></i></div>
                    <div class="stat-value"><?php echo number_format($total['total_count']); ?></div>
                    <div class="stat-label"><?php echo htmlspecialchars($label); ?></div>
                    <div class="small text-muted"><?php echo number_format($total['total_usd'], 2); ?> USD</div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <!-- Monthly Breakdown -->
    <div class="card">
        <div class="card-header">
            <h5 class="mb-0"><i class="bi bi-calendar3 me-2"></i>التفصيل الشهري</h5>
        </div>
        <div class="card-body">
            <?php if (empty($months)): ?>
                <div class="empty-state text-center py-5">
                    <i class="bi bi-inbox fs-1 text-muted"></i>
                    <h5 class="mt-3 text-muted">لا توجد بيانات</h5>
                    <p class="text-muted">لم يتم العثور على حركات قبض في الفترة المحددة</p>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-dark">
                            <tr>
                                <th>الشهر</th>
                                <th>نوع المعاملة</th>
                                <th class="text-center">العدد</th>
                                <th class="text-end">المجموع (USD)</th>
                                <th class="text-center">نسبة الشهر</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($months as $month_data): 
                                $month_label = date('F Y', strtotime($month_data['month'] . '-01'));
                            ?>
                                <?php foreach ($month_data['types'] as $row): 
                                    $type = $row['transaction_type'];
                                    $label = $type_labels[$type] ?? $type;
                                    $color = $type_colors[$type] ?? 'secondary';
                                    $pct = $month_data['total_count'] > 0 ? round($row['count'] / $month_data['total_count'] * 100, 1) : 0;
                                ?>
                                    <tr>
                                        <td><?php echo $month_label; ?></td>
                                        <td><span class="badge bg-<?php echo $color; ?>"><?php echo htmlspecialchars($label); ?></span></td>
                                        <td class="text-center"><?php echo number_format($row['count']); ?></td>
                                        <td class="text-end"><?php echo number_format($row['total_usd'], 2); ?> USD</td>
                                        <td class="text-center"><span class="badge bg-secondary"><?php echo $pct; ?>%</span></td>
                                    </tr>
                                <?php endforeach; ?>
                                <!-- Month Total Row -->
                                <tr class="table-active fw-bold">
                                    <td colspan="2">إجمالي <?php echo $month_label; ?></td>
                                    <td class="text-center"><?php echo number_format($month_data['total_count']); ?></td>
                                    <td class="text-end"><?php echo number_format($month_data['total_usd'], 2); ?> USD</td>
                                    <td class="text-center">100%</td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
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

const CSRF_TOKEN = '<?php echo generateCSRFToken(); ?>';
</script>

<?php include '../../includes/footer.php'; ?>
</body>
</html>