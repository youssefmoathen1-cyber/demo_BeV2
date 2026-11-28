<?php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

canView('receivables');

$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$method_id = isset($_GET['method_id']) ? (int)$_GET['method_id'] : 0;
$currency_filter = isset($_GET['currency']) ? trim($_GET['currency']) : '';
$date_from = isset($_GET['date_from']) ? trim($_GET['date_from']) : date('Y-m-01');
$date_to = isset($_GET['date_to']) ? trim($_GET['date_to']) : date('Y-m-d');
$patient_id = isset($_GET['patient_id']) ? (int)$_GET['patient_id'] : 0;
$doctor_id = isset($_GET['doctor_id']) ? (int)$_GET['doctor_id'] : 0;

$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 50;
$offset = ($page - 1) * $limit;

$currencies = [];
try {
    $stmt = $pdo->query("SELECT currency_code, currency_name_ar, currency_symbol FROM currencies WHERE is_active = 1 ORDER BY is_primary DESC, currency_code");
    $currencies = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching currencies: " . $e->getMessage());
}

$payment_methods = [];
try {
    $stmt = $pdo->query("SELECT id, method_code, method_name_ar, method_icon, method_color FROM payment_methods WHERE is_active = 1 ORDER BY sort_order");
    $payment_methods = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching payment methods: " . $e->getMessage());
}

$doctors_list = [];
try {
    $doctors_list = QueryCache::remember($pdo,
        "SELECT id, first_name, father_name, last_name FROM employees WHERE employee_type IN ('DOCTOR','NURSE','TECHNICIAN','LAB_TECH') AND (employment_status = 'ACTIVE' OR employment_status IS NULL) ORDER BY first_name",
        [], 300);
} catch (PDOException $e) {
    error_log("Error fetching doctors: " . $e->getMessage());
}

// Load doctor rates for share calculation
$doctorRateMap = [];
try {
    $stmt = $pdo->prepare("
        SELECT dr.doctor_id, dr.department_id, dr.rate, dr.rate_type
        FROM doctor_rates dr
        WHERE dr.is_active = 1
    ");
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $rate) {
        $doctorRateMap[$rate['doctor_id']][$rate['department_id']] = [
            'rate' => (float)$rate['rate'],
            'type' => $rate['rate_type']
        ];
    }
} catch (PDOException $e) {
    error_log("Error fetching doctor rates: " . $e->getMessage());
}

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

if ($patient_id > 0) {
    $where_conditions[] = "r.patient_id = ?";
    $params[] = $patient_id;
}

if ($doctor_id > 0) {
    $where_conditions[] = "r.invoice_id IN (SELECT inv.id FROM invoices inv WHERE inv.visit_id IN (SELECT id FROM patient_visits WHERE doctor_id = ?))";
    $params[] = $doctor_id;
}

if (!empty($transaction_type_filter)) {
    $where_conditions[] = "r.transaction_type = ?";
    $params[] = $transaction_type_filter;
}

// Always filter for ExADV type
$where_conditions[] = "r.transaction_type = 'ExADV'";

$where_clause = implode(" AND ", $where_conditions);

$total_records = 0;
$total_pages = 0;
$exadv_rows = [];

try {
    // Count query
    $count_sql = "SELECT COUNT(*) as total 
                  FROM receivables r
                  LEFT JOIN invoices i ON r.invoice_id = i.id
                  LEFT JOIN patients p ON r.patient_id = p.id
                  LEFT JOIN patient_visits pv ON i.visit_id = pv.id
                  LEFT JOIN employees doc ON pv.doctor_id = doc.id
                  WHERE {$where_clause}";
    $stmt = $pdo->prepare($count_sql);
    $stmt->execute($params);
    $total_records = $stmt->fetch(PDO::FETCH_ASSOC)['total'];
    $total_pages = ceil($total_records / $limit);

    // Main query with doctor shares calculation
    $sql = "SELECT 
                r.id,
                r.receipt_number,
                r.payment_date,
                r.amount_in_usd,
                r.amount_paid,
                r.paid_currency,
                r.exchange_rate,
                r.notes,
                r.invoice_id,
                r.batch_id,
                CONCAT(p.first_name, ' ', p.father_name, ' ', p.last_name) as patient_name,
                p.patient_number,
                i.invoice_number,
                i.total_amount as invoice_total,
                pv.doctor_id,
                CONCAT(doc.first_name, ' ', doc.father_name, ' ', doc.last_name) as doctor_name,
                doc.specialization_ar
            FROM receivables r
            LEFT JOIN invoices i ON r.invoice_id = i.id
            LEFT JOIN patients p ON r.patient_id = p.id
            LEFT JOIN patient_visits pv ON i.visit_id = pv.id
            LEFT JOIN employees doc ON pv.doctor_id = doc.id
            WHERE {$where_clause}
            ORDER BY r.payment_date DESC, r.created_at DESC
            LIMIT {$limit} OFFSET {$offset}";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // Calculate doctor/center shares for each ExADV
    $exadv_rows = [];
    foreach ($rows as $row) {
        $amount_usd = (float)$row['amount_in_usd'];
        $invoice_total = (float)$row['invoice_total'];
        $doctor_id = (int)$row['doctor_id'];
        
        // Get invoice items for distribution
        $stmtItems = $pdo->prepare("
            SELECT ii.total_price as item_price, s.department_id, s.service_name_ar
            FROM invoice_items ii
            JOIN services s ON ii.service_id = s.id
            WHERE ii.invoice_id = ? AND ii.deleted_at IS NULL AND s.deleted_at IS NULL
        ");
        $stmtItems->execute([$row['invoice_id']]);
        $items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);
        
        $docShare = 0;
        $invoice_total = (float)$row['invoice_total'];
        
        foreach ($items as $item) {
            $ratio = $invoice_total > 0 ? (float)$item['item_price'] / $invoice_total : 0;
            $itemCollected = (float)$row['amount_in_usd'] * $ratio;
            
            $dept_id = (int)$item['department_id'];
            $rateInfo = $doctorRateMap[$row['doctor_id']][$dept_id] ?? ['rate' => 0, 'type' => 'COLLECTED'];
            
            $base = $itemCollected;
            if ($rateInfo['type'] === 'REVENUE') {
                $base = $itemCollected;
            } elseif ($rateInfo['type'] === 'COLLECTED') {
                $base = $itemCollected;
            } elseif ($rateInfo['type'] === 'PROCEDURE') {
                $base = (float)$item['item_price'];
            } elseif ($rateInfo['type'] === 'PROFIT') {
                $base = $itemCollected * 0.7;
            }
            
            if ($rateInfo['rate'] > 0) {
                $docShare += round($base * $rateInfo['rate'] / 100, 2);
            }
        }
        
        $centerShare = round($row['amount_in_usd'] - $docShare, 2);
        
        $exadv_rows[] = [
            'receipt_number' => $row['receipt_number'],
            'payment_date' => $row['payment_date'],
            'amount_usd' => $row['amount_in_usd'],
            'patient_name' => $row['patient_name'],
            'patient_number' => $row['patient_number'],
            'invoice_number' => $row['invoice_number'],
            'doctor_name' => $row['doctor_name'] ?? '—',
            'docShare' => $docShare,
            'centerShare' => $centerShare,
        ];
    }
    
} catch (PDOException $e) {
    error_log("Error fetching ExADV report: " . $e->getMessage());
    showMessage('danger', 'حدث خطأ في جلب البيانات: ');
}

$clinic_info = getClinicInfo($pdo);

include '../../includes/header.php';
?>

<div class="container-fluid py-3 px-3 px-md-4">
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-arrow-down-right-circle me-2"></i> تقرير توزيع قبضات (ExADV)</h2>
                <p class="mb-0 small">تفاصيل حصة الطبيب وحصة المركز لحركات توزيع قبضات</p>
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

    <div class="stats-grid mb-4">
        <div class="stat-card">
            <div class="stat-icon"><i class="bi bi-arrow-down-right-circle"></i></div>
            <div class="stat-value"><?php echo number_format($total_records); ?></div>
            <div class="stat-label">إجمالي حركات ExADV</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon"><i class="bi bi-currency-dollar"></i></div>
            <div class="stat-value"><?php 
                $total_usd = array_sum(array_column($exadv_rows, 'amount_usd'));
                echo number_format($total_usd, 2); 
            ?> USD</div>
            <div class="stat-label">إجمالي القيمة</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon"><i class="bi bi-person-vcard"></i></div>
            <div class="stat-value"><?php 
                $total_doctor = array_sum(array_column($exadv_rows, 'docShare'));
                echo number_format($total_doctor, 2); 
            ?> USD</div>
            <div class="stat-label">إجمالي حصة الطبيب</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon"><i class="bi bi-building"></i></div>
            <div class="stat-value"><?php 
                $total_center = array_sum(array_column($exadv_rows, 'centerShare'));
                echo number_format($total_center, 2); 
            ?> USD</div>
            <div class="stat-label">إجمالي حصة المركز</div>
        </div>
    </div>

    <div class="filter-card no-print mb-4">
        <form method="GET" action="?" id="filterForm">
            <div class="filter-group">
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-search"></i> بحث</label>
                    <input type="text" class="filter-input" name="search" id="searchInput"
                           placeholder="رقم الإيصال / رقم الفاتورة / اسم المريض"
                           value="<?php echo htmlspecialchars($search); ?>">
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-person"></i> المريض</label>
                    <div class="position-relative w-100" style="position:relative;">
                        <input type="text" class="filter-input" id="patientSearchInput"
                               placeholder="ابحث بالاسم أو الرقم..."
                               autocomplete="off"
                               value="">
                        <input type="hidden" name="patient_id" id="patientIdHidden" value="<?php echo $patient_id; ?>">
                        <div id="patientSearchResults" class="header-search-results"></div>
                    </div>
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-person-badge"></i> منفذ الإجراء</label>
                    <select class="filter-input" name="doctor_id" id="doctorSelect">
                        <option value="">الكل</option>
                        <?php foreach ($doctors_list as $doc): ?>
                            <option value="<?php echo $doc['id']; ?>" <?php echo $doctor_id == $doc['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($doc['first_name'] . ' ' . ($doc['father_name'] ?? '') . ' ' . $doc['last_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-currency-dollar"></i> العملة</label>
                    <select class="filter-input" name="currency" id="currencySelect">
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
                    <label class="filter-label"><i class="bi bi-calendar"></i> من</label>
                    <input type="date" class="filter-input" name="date_from" id="dateFrom" value="<?php echo htmlspecialchars($date_from); ?>">
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-calendar"></i> إلى</label>
                    <input type="date" class="filter-input" name="date_to" id="dateTo" value="<?php echo htmlspecialchars($date_to); ?>">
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

    <div class="table-responsive">
        <table class="table table-hover align-middle">
            <thead class="table-dark">
                <tr>
                    <th>رقم الحركة</th>
                    <th>القيمة بالدولار</th>
                    <th>التاريخ</th>
                    <th>اسم المريض</th>
                    <th>الطبيب المستفيد</th>
                    <th>رقم الفاتورة</th>
                    <th>حصة الطبيب</th>
                    <th>حصة المركز</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($exadv_rows)): ?>
                    <tr>
                        <td colspan="8" class="text-center py-5">
                            <i class="bi bi-inbox fs-1 text-muted"></i>
                            <h5 class="mt-3 text-muted">لا توجد حركات ExADV</h5>
                            <p class="text-muted">لم يتم العثور على حركات توزيع دفعات في الفترة المحددة</p>
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($exadv_rows as $row): ?>
                    <tr>
                        <td class="fw-bold"><?php echo htmlspecialchars($row['receipt_number']); ?></td>
                        <td class="fw-bold text-success"><?php echo number_format($row['amount_usd'], 2); ?> USD</td>
                        <td><?php echo date('Y/m/d', strtotime($row['payment_date'])); ?></td>
                        <td>
                            <strong><?php echo htmlspecialchars($row['patient_name']); ?></strong>
                            <br><small class="text-muted"><?php echo htmlspecialchars($row['patient_number']); ?></small>
                        </td>
                        <td>
                            <?php echo htmlspecialchars($row['doctor_name'] ?? '—'); ?>
                        </td>
                        <td><?php echo htmlspecialchars($row['invoice_number'] ?? '—'); ?></td>
                        <td class="fw-bold text-primary"><?php echo number_format($row['docShare'], 2); ?> USD</td>
                        <td class="fw-bold text-success"><?php echo number_format($row['centerShare'], 2); ?> USD</td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($total_pages > 1): ?>
    <div class="pagination-wrapper mt-4">
        <div class="text-muted small">
            <?php echo min($offset + 1, $total_records); ?> - <?php echo min($offset + $limit, $total_records); ?>
            من <?php echo number_format($total_records); ?>
        </div>
        <nav>
            <ul class="pagination pagination-sm justify-content-center">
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

// Patient autocomplete search
(function() {
    var $input = $('#patientSearchInput');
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
                headers: { 'X-CSRF-Token': CSRF_TOKEN }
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

const CSRF_TOKEN = '<?php echo generateCSRFToken(); ?>';
</script>

<?php include '../../includes/footer.php'; ?>
</body>
</html>