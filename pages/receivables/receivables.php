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
$date_from = isset($_GET['date_from']) ? trim($_GET['date_from']) : date('Y-m-d');
$date_to = isset($_GET['date_to']) ? trim($_GET['date_to']) : date('Y-m-d');
$patient_id = isset($_GET['patient_id']) ? (int)$_GET['patient_id'] : 0;
$doctor_id = isset($_GET['doctor_id']) ? (int)$_GET['doctor_id'] : 0;
$department_id = isset($_GET['department_id']) ? (int)$_GET['department_id'] : 0;
$status_filter = isset($_GET['status']) ? trim($_GET['status']) : '';
$transaction_type_filter = isset($_GET['transaction_type']) ? trim($_GET['transaction_type']) : '';
$receipt_from = isset($_GET['receipt_from']) ? trim($_GET['receipt_from']) : '';
$receipt_to = isset($_GET['receipt_to']) ? trim($_GET['receipt_to']) : '';

$patient_display_name = '';
if ($patient_id > 0) {
    try {
        $stmt = $pdo->prepare("SELECT CONCAT(first_name, ' ', last_name, ' (', patient_number, ')') as display_name FROM patients WHERE id = ?");
        $stmt->execute([$patient_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) $patient_display_name = $row['display_name'];
    } catch (PDOException $e) {}
}

$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 20;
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

$is_admin = isAdminOrAccountant();

// نطاق أرقام السندات (كشف متسلسل من رقم إلى رقم)
$range = receiptNumberRangeFilter($receipt_from, $receipt_to);
$seq_max_rows = 500;
$seq_too_large = $range['sequential'] && ($range['to_seq'] - $range['from_seq'] + 1) > $seq_max_rows;

$where_conditions = []; // عرض كل السندات بلا استثناء (شامل سندات التوزيع ExADV)
$permission_condition = '';
$non_admin_type_condition = '';

$pay_types_sql = $is_admin ? "IN ('PAYMENT','ADVANCE')" : "= 'PAYMENT'";

// فلتر الحالة
if ($status_filter === 'cancelled') {
    $where_conditions[] = "r.status = 'CANCELLED'";
    $where_conditions[] = "r.deleted_at IS NULL";
} else {
    // الافتراضي: السندات النشطة + المحذوفة ناعماً (تُعرض بشارة حمراء باهتة ولا تدخل الإحصائيات)
    $where_conditions[] = "((r.status = 'COMPLETED' AND r.deleted_at IS NULL) OR r.deleted_at IS NOT NULL)";
    // للغير مدراء: السماح بـ PAYMENT و ExADV، لكن منع ADVANCE/EXCHANGE_OUT/REFUND
    if (!$is_admin) {
        $non_admin_type_condition = (!empty($transaction_type_filter) && $transaction_type_filter === 'ExADV')
            ? "r.transaction_type = 'ExADV'"
            : "r.transaction_type = 'PAYMENT'";
        $where_conditions[] = $non_admin_type_condition;
    }
}

$pay_types_sql = $is_admin ? "IN ('PAYMENT','ADVANCE')" : "= 'PAYMENT'";

$params = [];

// تقييد الصلاحية
if (!$is_admin) {
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $eid = isset($_SESSION['employee_id']) ? (int)$_SESSION['employee_id'] : 0;
    if ($uid > 0 || $eid > 0) {
        $permission_condition = "r.id IN (
            SELECT DISTINCT xr.id FROM receivables xr
            LEFT JOIN invoices inv ON xr.invoice_id = inv.id
            LEFT JOIN patient_visits pv ON inv.visit_id = pv.id
            WHERE xr.created_by = $uid
            OR ($eid > 0 AND pv.doctor_id = $eid)
        )";
    } else {
        // لا يملك معرّفًا: لا يرى أي إيصال
        $permission_condition = "1=0";
    }
    $where_conditions[] = $permission_condition;
}

if (!empty($search)) {
    // استعلامات فرعية بدل الأعمدة المستعارة (i./p.) حتى تعمل كل استعلامات الإحصاء
    // التي لا تنضم إلى الجداول نفسها — كان ذلك يسبب Unknown column 'p.first_name'.
    $where_conditions[] = "(CAST(r.id AS CHAR) LIKE ?
        OR r.receipt_number LIKE ? OR r.advance_number LIKE ? OR r.batch_id LIKE ?
        OR r.invoice_id IN (SELECT id FROM invoices WHERE invoice_number LIKE ?)
        OR r.patient_id IN (SELECT id FROM patients WHERE first_name LIKE ? OR last_name LIKE ? OR patient_number LIKE ?))";
    $search_param = "%{$search}%";
    $params[] = $search_param;
    $params[] = $search_param;
    $params[] = $search_param;
    $params[] = $search_param;
    $params[] = $search_param;
    $params[] = $search_param;
    $params[] = $search_param;
    $params[] = $search_param;
}

if ($method_id > 0) {
    $where_conditions[] = "r.method_id = ?";
    $params[] = $method_id;
}

if (!empty($currency_filter)) {
    $where_conditions[] = "r.paid_currency = ?";
    $params[] = $currency_filter;
}

// نطاق أرقام السندات يتجاوز فلتر التاريخ الافتراضي (اليوم)
if (empty($search) && !$range['active']) {
    if (!empty($date_from)) {
        $where_conditions[] = "DATE(r.payment_date) >= ?";
        $params[] = $date_from;
    }

    if (!empty($date_to)) {
        $where_conditions[] = "DATE(r.payment_date) <= ?";
        $params[] = $date_to;
    }
}

if ($patient_id > 0) {
    $where_conditions[] = "r.patient_id = ?";
    $params[] = $patient_id;
}

if ($doctor_id > 0) {
    $where_conditions[] = "r.invoice_id IN (SELECT inv.id FROM invoices inv WHERE inv.visit_id IN (SELECT id FROM patient_visits WHERE doctor_id = ?))";
    $params[] = $doctor_id;
}

if ($department_id > 0) {
    $where_conditions[] = "r.invoice_id IN (SELECT id FROM invoices WHERE department_id = ?)";
    $params[] = $department_id;
}

// تجنب تكرار فلتر transaction_type إذا تم إضافته مسبقاً
$already_has_transaction_type = false;
foreach ($where_conditions as $cond) {
    if (strpos($cond, 'r.transaction_type') !== false) {
        $already_has_transaction_type = true;
        break;
    }
}

if (!empty($transaction_type_filter) && !$already_has_transaction_type) {
    $where_conditions[] = "r.transaction_type = ?";
    $params[] = $transaction_type_filter;
}

if (!empty($range['where'])) {
    $where_conditions[] = $range['where'];
    $params = array_merge($params, $range['params']);
}

$where_clause = implode(" AND ", $where_conditions);

// شرط موحّد لكل الاستعلامات المالية — يضمن تطابق الإحصائيات مع الشجرة مع البطاقات
$aggWhere = "{$where_clause} AND r.deleted_at IS NULL AND r.transaction_type IN ('PAYMENT','ADVANCE')";

$total_records = 0;
$total_pages = 0;
$receipts = [];

try {
    // DEBUG
    error_log("DEBUG where_clause: " . $where_clause);
    error_log("DEBUG params: " . print_r($params, true));
    
    $count_sql = "SELECT COUNT(*) as total 
                  FROM receivables r
                  LEFT JOIN invoices i ON r.invoice_id = i.id
                  WHERE {$where_clause}";
    $stmt = $pdo->prepare($count_sql);
    $stmt->execute($params);
    $total_records = $stmt->fetch(PDO::FETCH_ASSOC)['total'];
    $total_pages = ceil($total_records / $limit);
    
    error_log("DEBUG total_records: " . $total_records);

    $sql = "SELECT 
                r.*,
                i.invoice_number, i.total_amount as invoice_total, i.status as invoice_status,
                p.id as patient_id, p.first_name, p.father_name, p.last_name, p.patient_number,
                pm.method_name_ar, pm.method_icon, pm.method_color,
                CONCAT(p.first_name, ' ', p.last_name) as display_patient_name,
                p.patient_number as display_patient_number,
                CASE 
                    WHEN r.status = 'CANCELLED' THEN 'ملغى'
                    WHEN r.transaction_type = 'PAYMENT' THEN 'دفعة'
                    WHEN r.transaction_type = 'EXCHANGE_OUT' THEN 'صرف عملة'
                    WHEN r.transaction_type = 'ADVANCE' THEN 'دفعة تحت الحساب'
                    WHEN r.transaction_type = 'ExADV' THEN 'توزيع دفعة'
                    WHEN r.transaction_type = 'REFUND' THEN 'سند قيد عكسي / مسترد'
                    ELSE 'غير محدد'
                END as transaction_type_label,
                CASE 
                    WHEN r.status = 'CANCELLED' THEN 'danger'
                    WHEN r.transaction_type = 'PAYMENT' THEN 'success'
                    WHEN r.transaction_type = 'EXCHANGE_OUT' THEN 'warning'
                    WHEN r.transaction_type = 'ADVANCE' THEN 'info'
                    WHEN r.transaction_type = 'ExADV' THEN 'dark'
                    WHEN r.transaction_type = 'REFUND' THEN 'danger'
                    ELSE 'secondary'
                END as transaction_type_color
            FROM receivables r
            LEFT JOIN invoices i ON r.invoice_id = i.id
            LEFT JOIN patients p ON r.patient_id = p.id
            LEFT JOIN payment_methods pm ON r.method_id = pm.id
            WHERE {$where_clause}
            ORDER BY r.payment_date DESC, r.created_at DESC, r.id DESC
            LIMIT {$limit} OFFSET {$offset}";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $receipts = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    error_log("DEBUG receipts count: " . count($receipts));

} catch (PDOException $e) {
    error_log("Error fetching Receivables: " . $e->getMessage());
    showMessage('danger', 'حدث خطأ في جلب البيانات: ');
}

$stats = [
    'total_in_usd' => 0,
    'advance_total_usd' => 0,
    'total_count' => 0,
    'rcp_count' => 0,
    'rcp_total' => 0,
    'advance_count' => 0,
    'advance_total' => 0,
    'today_total' => 0,
    'today_count' => 0,
    'cancelled_count' => 0,
    'total_payments' => 0,
    'total_exchanges' => 0
];

try {
    $stats_sql = "SELECT
                    COALESCE(SUM(CASE WHEN r.transaction_type IN ('PAYMENT','ADVANCE') THEN r.amount_in_usd ELSE 0 END), 0) as total_in_usd,
                    COALESCE(SUM(CASE WHEN r.transaction_type IN ('PAYMENT','ADVANCE') THEN 1 ELSE 0 END), 0) as total_count,
                    COALESCE(SUM(CASE WHEN r.transaction_type IN ('PAYMENT','ADVANCE') THEN 1 ELSE 0 END), 0) as total_receipts,
                    COALESCE(SUM(CASE WHEN r.transaction_type IN ('PAYMENT','ADVANCE') THEN 1 ELSE 0 END), 0) as total_payments,
                    COALESCE(SUM(CASE WHEN r.transaction_type IN ('EXCHANGE_OUT','REFUND') THEN 1 ELSE 0 END), 0) as total_exchanges,
                    COALESCE(SUM(CASE WHEN r.transaction_type IN ('PAYMENT','ADVANCE') THEN r.amount_in_usd ELSE 0 END), 0) as rcp_count,
                    COALESCE(SUM(CASE WHEN r.transaction_type IN ('PAYMENT','ADVANCE') THEN r.amount_in_usd ELSE 0 END), 0) as rcp_total,
                    COALESCE(SUM(CASE WHEN DATE(r.payment_date) = CURDATE() AND r.transaction_type IN ('PAYMENT','ADVANCE') THEN r.amount_in_usd ELSE 0 END), 0) as today_total,
                    COALESCE(SUM(CASE WHEN DATE(r.payment_date) = CURDATE() AND r.transaction_type IN ('PAYMENT','ADVANCE') THEN 1 ELSE 0 END), 0) as today_count
                  FROM receivables r
                  LEFT JOIN invoices i ON r.invoice_id = i.id
                  WHERE {$aggWhere}";
    $stmt = $pdo->prepare($stats_sql);
    $stmt->execute($params);
    $stats_new = $stmt->fetch(PDO::FETCH_ASSOC);
    $stats = array_merge($stats, $stats_new);

    // Count cancelled receipts
    $cancel_where = str_replace("r.status = 'COMPLETED'", "r.status = 'CANCELLED'", $where_clause) . " AND r.deleted_at IS NULL";
    $cancel_sql = "SELECT COUNT(*) as cancelled_count FROM receivables r LEFT JOIN invoices i ON r.invoice_id = i.id WHERE {$cancel_where}";
    $stmt = $pdo->prepare($cancel_sql);
    $stmt->execute($params);
    $cancel_row = $stmt->fetch(PDO::FETCH_ASSOC);
    $stats['cancelled_count'] = (int)($cancel_row['cancelled_count'] ?? 0);

} catch (PDOException $e) {
    error_log("Error fetching totals: " . $e->getMessage());
}

$method_map = [];
foreach ($payment_methods as $pm) {
    $method_map[$pm['id']] = $pm;
}

$totals_by_method = [];
try {
    $combined_sql = "SELECT
        r.method_id,
        r.paid_currency,
        COUNT(*) as count,
        COALESCE(SUM(r.amount_in_usd), 0) as total_amount_usd,
        COALESCE(SUM(r.amount_paid), 0) as total_amount_paid
    FROM receivables r
    LEFT JOIN invoices i ON r.invoice_id = i.id
    WHERE {$aggWhere}
    GROUP BY r.method_id, r.paid_currency
    ORDER BY r.method_id, r.paid_currency";

    $stmt = $pdo->prepare($combined_sql);
    $stmt->execute($params);
    $flat_data = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($flat_data as $row) {
        $m_id = (int)($row['method_id'] ?? 0);
        $currency = strtoupper(trim($row['paid_currency'] ?? ''));
        
        if (!isset($totals_by_method[$m_id])) {
            $pm = $method_map[$m_id] ?? [];
            $totals_by_method[$m_id] = [
                'method_id' => $m_id,
                'method_name_ar' => $pm['method_name_ar'] ?? 'غير محدد',
                'method_icon' => $pm['method_icon'] ?? 'bi-cash',
                'method_color' => $pm['method_color'] ?? '#28a745',
                'total_count' => 0,
                'total_payments_usd' => 0,
                'net_usd' => 0,
                'currencies' => []
            ];
        }
        
        if (!isset($totals_by_method[$m_id]['currencies'][$currency])) {
            $totals_by_method[$m_id]['currencies'][$currency] = [
                'paid_currency' => $currency,
                'payments_count' => 0,
                'payments_amount' => 0,
                'payments_usd' => 0,
                'net_amount' => 0,
                'net_usd' => 0
            ];
        }
        
        $cnt = (int)$row['count'];
        $usd = (float)$row['total_amount_usd'];
        $amt = (float)$row['total_amount_paid'];
        
        $totals_by_method[$m_id]['total_count'] += $cnt;
        $totals_by_method[$m_id]['total_payments_usd'] += $usd;
        
        if (!isset($totals_by_method[$m_id]['currencies'][$currency])) {
            $totals_by_method[$m_id]['currencies'][$currency] = [
                'paid_currency' => $currency,
                'payments_count' => 0,
                'payments_amount' => 0,
                'payments_usd' => 0,
                'net_amount' => 0,
                'net_usd' => 0
            ];
        }
        $totals_by_method[$m_id]['currencies'][$currency]['payments_count'] += $cnt;
        $totals_by_method[$m_id]['currencies'][$currency]['payments_amount'] += $amt;
        $totals_by_method[$m_id]['currencies'][$currency]['payments_usd'] += $usd;
        $totals_by_method[$m_id]['currencies'][$currency]['net_usd'] = $totals_by_method[$m_id]['total_payments_usd'];
        
        $totals_by_method[$m_id]['net_usd'] = $totals_by_method[$m_id]['total_payments_usd'];
    }
} catch (PDOException $e) {
    error_log("Error fetching combined totals: " . $e->getMessage());
}

$method_totals = [];
try {
    $method_sql = "SELECT
                        r.method_id as id,
                        COUNT(*) as count,
                        COALESCE(SUM(r.amount_in_usd), 0) as net_usd
                    FROM receivables r
                    LEFT JOIN invoices i ON r.invoice_id = i.id
                    WHERE {$aggWhere}
                    GROUP BY r.method_id
                    ORDER BY net_usd DESC";
    $stmt = $pdo->prepare($method_sql);
    $stmt->execute($params);
    $method_totals = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching method totals: " . $e->getMessage());
}

$currency_balances = [];
try {
                    $balance_sql = "SELECT 
                        r.paid_currency,
                        COALESCE(SUM(CASE 
                            WHEN r.transaction_type IN ('PAYMENT','ADVANCE') THEN r.amount_paid
                            ELSE 0
                        END), 0) as gross_amount,
                        COALESCE(SUM(CASE 
                            WHEN r.transaction_type IN ('PAYMENT','ADVANCE') THEN r.amount_in_usd
                            ELSE 0
                        END), 0) as gross_usd
                    FROM receivables r
                    LEFT JOIN invoices i ON r.invoice_id = i.id
                    WHERE {$aggWhere}
                    GROUP BY r.paid_currency
                    HAVING gross_amount != 0 OR gross_usd != 0
                    ORDER BY gross_usd DESC";
    $stmt = $pdo->prepare($balance_sql);
    $stmt->execute($params);
    $currency_balances = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching currency balances: " . $e->getMessage());
}

$default_currency = getSystemSetting('default_currency', 'financial', 'USD');
$currency_symbol = getSystemSetting('currency_symbol', 'financial', '$');
$clinic_info = getClinicInfo($pdo);

// ===== كشف متسلسل من رقم إلى رقم (إظهار الأرقام المفقودة أيضاً) =====
$sequence_rows = [];
$sequence_found = 0;
$sequence_missing = 0;
$labelPrefix = $range['prefix'] . '-' . $range['year'] . '-';
if ($range['sequential'] && !$seq_too_large && empty($range['error'])) {
    $seqSql = "SELECT
            r.id, r.receipt_number, r.payment_date, r.transaction_type, r.status,
            r.deleted_at, r.is_fully_paid, r.amount_paid, r.paid_currency,
            r.amount_in_usd, r.notes,
            CONCAT(p.first_name, ' ', p.last_name) as patient_name, p.patient_number,
            i.invoice_number,
            COALESCE(pm.method_name_ar, 'نقدي') as method_name
        FROM receivables r
        LEFT JOIN invoices i ON r.invoice_id = i.id
        LEFT JOIN patients p ON r.patient_id = p.id
        LEFT JOIN payment_methods pm ON r.method_id = pm.id
        WHERE {$range['where']}";
    if ($permission_condition !== '') $seqSql .= " AND {$permission_condition}";
    if ($non_admin_type_condition !== '') $seqSql .= " AND {$non_admin_type_condition}";
    $seqSql .= " ORDER BY CAST(SUBSTRING_INDEX(r.receipt_number, '-', -1) AS UNSIGNED) ASC, r.id ASC";

    try {
        $seqStmt = $pdo->prepare($seqSql);
        $seqStmt->execute($range['params']);
        foreach ($seqStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $seq = (int)substr(strrchr($row['receipt_number'], '-'), 1);
            if (!isset($sequence_rows[$seq])) {
                $sequence_rows[$seq] = $row;
                $sequence_found++;
            }
        }
    } catch (PDOException $e) {
        error_log("Error fetching sequential receipts: " . $e->getMessage());
    }

    for ($s = $range['from_seq']; $s <= $range['to_seq']; $s++) {
        if (!isset($sequence_rows[$s])) $sequence_missing++;
    }
}

include '../../includes/header.php';
?>

<div class="container-fluid py-3 px-3 px-md-4">
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-cash-stack me-2"></i> المقبوضات</h2>
                <p class="mb-0 small">
                    <i class="bi bi-calendar3 me-1"></i> 
                    <?php 
                    if ($range['active']) {
                        echo "كشف متسلسل حسب رقم السند";
                    } elseif (!empty($date_from) && !empty($date_to)) {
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
                    <?php if ($range['active']): ?>
                        <span class="system-badge info ms-2"><i class="bi bi-list-ol"></i>
                            <?php echo htmlspecialchars($receipt_from !== '' ? $receipt_from : '...'); ?> ←→ <?php echo htmlspecialchars($receipt_to !== '' ? $receipt_to : '...'); ?>
                        </span>
                    <?php endif; ?>
                </p>
            </div>
            <div class="d-flex gap-2 flex-wrap">
            <style>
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
                <?php if (hasPermission('Receivables', 'allow_add')): ?>
                    <a href="add.php" class="toolbar-btn-modern tb-danger">
                        <i class="bi bi-plus-lg"></i> إيصال جديد
                    </a>
                <?php endif; ?>
                <?php if (isAdminOrAccountant()): ?>
                    <a href="sequence.php" class="toolbar-btn-modern tb-ghost">
                        <i class="bi bi-list-ol"></i> تسلسل السندات
                    </a>
                    <a href="missing.php" class="toolbar-btn-modern tb-ghost">
                        <i class="bi bi-journal-text"></i> توثيق المفقودة
                    </a>
                <?php endif; ?>
                <?php if (hasPermission('receivables', 'allow_export')): ?>
                <div class="dropdown">
                    <button class="toolbar-btn-modern tb-ghost dropdown-toggle" type="button" data-bs-toggle="dropdown" title="تصدير">
                        <i class="bi bi-download"></i>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <li><a class="dropdown-item" href="export.php?<?php echo http_build_query($_GET); ?>">
                            <i class="bi bi-file-excel text-success"></i> كشف بالايصالات
                        </a></li>
                        <li><a class="dropdown-item" href="clinic_revenues.php?date_from=<?php echo urlencode($_GET['date_from'] ?? date('Y-m-d')); ?>&date_to=<?php echo urlencode($_GET['date_to'] ?? date('Y-m-d')); ?>">
                            <i class="bi bi-building text-primary"></i> إيرادات العيادات (Excel)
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

    <div class="stats-grid">
        <div class="stat-card" onclick="resetFilters()">
            <div class="stat-icon"><i class="bi bi-cash-stack"></i></div>
            <div class="stat-value"><?php echo number_format($stats['total_in_usd'], 2); ?> <small style="font-size:0.7rem;">USD</small></div>
            <div class="stat-label">صافي المقبوضات</div>
            <div class="small text-muted"><?php echo number_format($stats['total_receipts']); ?> عملية</div>
        </div>
        <div class="stat-card" onclick="setDateRange('today')">
            <div class="stat-icon"><i class="bi bi-calendar-day"></i></div>
            <div class="stat-value"><?php echo number_format($stats['today_total'], 2); ?> <small style="font-size:0.7rem;">USD</small></div>
            <div class="stat-label">صافي اليوم</div>
            <div class="small text-muted"><?php echo number_format($stats['today_count']); ?> إيصال</div>
        </div>
        <div class="stat-card" onclick="filterByTransactionType('PAYMENT')" style="cursor:pointer;">
            <div class="stat-icon"><i class="bi bi-plus-circle-fill text-success"></i></div>
            <div class="stat-value"><?php echo number_format($stats['total_payments']); ?></div>
            <div class="stat-label">الإيرادات (PAYMENT)</div>
            <div class="small text-success">إجمالي قبضات</div>
        </div>
        <?php if (isAdminOrAccountant()): ?>
        <div class="stat-card" onclick="filterByTransactionType('EXCHANGE_OUT')" style="cursor:pointer;">
            <div class="stat-icon"><i class="bi bi-dash-circle-fill text-danger"></i></div>
            <div class="stat-value"><?php echo number_format($stats['total_exchanges']); ?></div>
            <div class="stat-label">المرتجعات (EXCHANGE)</div>
            <div class="small text-danger">إجمالي المرتجعات</div>
        </div>
        <?php endif; ?>
    </div>

    <?php if (!empty($currency_balances)): ?>
    <div class="row g-2 mb-3">
        <div class="col-12">
            <div class="card border-0 bg-light">
                <div class="card-body py-2">
                    <div class="d-flex flex-wrap gap-3 align-items-center">
                        <span class="fw-bold small"><i class="bi bi-coin"></i> رصيد العملات:</span>
                        <?php foreach ($currency_balances as $cb): 
                            $symbol = '';
                            foreach ($currencies as $c) {
                                if ($c['currency_code'] == $cb['paid_currency']) {
                                    $symbol = $c['currency_symbol'] ?? '';
                                    break;
                                }
                            }
                        ?>
                        <div class="badge bg-white text-dark border p-2" style="font-size:0.8rem;">
                            <div class="fw-bold"><?php echo $symbol . ' ' . $cb['paid_currency']; ?></div>
                            <div class="text-success small">مقبوضات: <?php echo number_format($cb['gross_amount'], 2); ?> (≈ <?php echo number_format($cb['gross_usd'], 2); ?> USD)</div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <div class="d-flex gap-2 mb-3 flex-wrap">
        <a href="?<?php echo http_build_query(array_merge($_GET, ['transaction_type' => '', 'page' => 1])); ?>" 
           class="btn btn-sm <?php echo empty($transaction_type_filter) ? 'btn-primary' : 'btn-outline-secondary'; ?> rounded-pill px-3">
            <i class="bi bi-grid"></i> الكل
        </a>
        <a href="?<?php echo http_build_query(array_merge($_GET, ['transaction_type' => 'PAYMENT', 'page' => 1])); ?>"
           class="btn btn-sm <?php echo $transaction_type_filter === 'PAYMENT' ? 'btn-success' : 'btn-outline-secondary'; ?> rounded-pill px-3">
            <i class="bi bi-cash-stack"></i> إيرادات (PAYMENT)
        </a>
        <?php if (isAdminOrAccountant()): ?>
        <a href="?<?php echo http_build_query(array_merge($_GET, ['transaction_type' => 'EXCHANGE_OUT', 'page' => 1])); ?>"
           class="btn btn-sm <?php echo $transaction_type_filter === 'EXCHANGE_OUT' ? 'btn-warning' : 'btn-outline-secondary'; ?> rounded-pill px-3">
            <i class="bi bi-arrow-left-right"></i> صرف عملة (EXCHANGE)
        </a>
        <a href="?<?php echo http_build_query(array_merge($_GET, ['transaction_type' => 'ADVANCE', 'page' => 1])); ?>"
           class="btn btn-sm <?php echo $transaction_type_filter === 'ADVANCE' ? 'btn-info' : 'btn-outline-secondary'; ?> rounded-pill px-3">
            <i class="bi bi-gem"></i> دفعة تحت الحساب (ADVANCE)
        </a>
        <a href="?<?php echo http_build_query(array_merge($_GET, ['transaction_type' => 'ExADV', 'page' => 1])); ?>"
           class="btn btn-sm <?php echo $transaction_type_filter === 'ExADV' ? 'btn-dark' : 'btn-outline-secondary'; ?> rounded-pill px-3">
            <i class="bi bi-arrow-down-right-circle"></i> توزيع دفعة (ExADV)
        </a>
        <?php endif; ?>
    </div>

    <div class="filter-card no-print">
        <form method="GET" action="?" id="filterForm" autocomplete="off">
            <div class="filter-group">
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-search"></i> بحث</label>
                    <input type="text" class="filter-input" name="search" id="searchInput"
                           placeholder="رقم الإيصال / رقم الفاتورة / اسم المريض"
                           value="<?php echo htmlspecialchars($search); ?>" autocomplete="off">
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-tag"></i> الحالة</label>
                    <select class="filter-input" name="status" id="statusSelect" autocomplete="off">
                        <option value="" <?php echo $status_filter === '' ? 'selected' : ''; ?>>الكل</option>
                        <option value="cancelled" <?php echo $status_filter === 'cancelled' ? 'selected' : ''; ?>>ملغى</option>
                        <option value="completed" <?php echo $status_filter === 'completed' ? 'selected' : ''; ?>>مكتمل</option>
                    </select>
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-person"></i> المريض</label>
                    <div class="position-relative w-100" style="position:relative;">
                        <input type="text" class="filter-input" id="patientSearchInput"
                               placeholder="ابحث بالاسم أو الرقم..."
                               autocomplete="off"
                               value="<?php echo htmlspecialchars($patient_display_name); ?>">
                        <input type="hidden" name="patient_id" id="patientIdHidden" value="<?php echo $patient_id; ?>">
                        <div id="patientSearchResults" class="header-search-results"></div>
                    </div>
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-person-badge"></i> منفذ الإجراء</label>
                    <select class="filter-input" name="doctor_id" id="doctorSelect" autocomplete="off">
                        <option value="">الكل</option>
                        <?php foreach ($doctors_list as $doc): ?>
                            <option value="<?php echo $doc['id']; ?>" <?php echo $doctor_id == $doc['id'] ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($doc['first_name'] . ' ' . ($doc['father_name'] ?? '') . ' ' . $doc['last_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-credit-card"></i> طريقة قبض</label>
                    <select class="filter-input" name="method_id" id="methodSelect" autocomplete="off">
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
                    <select class="filter-input" name="currency" id="currencySelect" autocomplete="off">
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
                    <label class="filter-label"><i class="bi bi-tag"></i> نوع المعاملة</label>
                    <select class="filter-input" name="transaction_type" id="transactionTypeSelect" autocomplete="off">
                        <option value="">الكل</option>
                        <option value="PAYMENT" <?php echo $transaction_type_filter === 'PAYMENT' ? 'selected' : ''; ?>>دفعة (PAYMENT)</option>
                        <option value="ADVANCE" <?php echo $transaction_type_filter === 'ADVANCE' ? 'selected' : ''; ?>>دفعة تحت الحساب (ADVANCE)</option>
                        <option value="EXCHANGE_OUT" <?php echo $transaction_type_filter === 'EXCHANGE_OUT' ? 'selected' : ''; ?>>صرف عملة (EXCHANGE_OUT)</option>
                        <option value="REFUND" <?php echo $transaction_type_filter === 'REFUND' ? 'selected' : ''; ?>>مرتجع (REFUND)</option>
                        <option value="ExADV" <?php echo $transaction_type_filter === 'ExADV' ? 'selected' : ''; ?>>توزيع دفعة (ExADV)</option>
                    </select>
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-hash"></i> من رقم السند</label>
                    <input type="text" class="filter-input" name="receipt_from" id="receiptFrom"
                           placeholder="RCP-2026-000001" value="<?php echo htmlspecialchars($receipt_from); ?>" autocomplete="off">
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-hash"></i> إلى رقم السند</label>
                    <input type="text" class="filter-input" name="receipt_to" id="receiptTo"
                           placeholder="RCP-2026-000100" value="<?php echo htmlspecialchars($receipt_to); ?>" autocomplete="off">
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-calendar"></i> من</label>
                    <input type="date" class="filter-input" name="date_from" id="dateFrom" value="<?php echo htmlspecialchars($date_from); ?>" autocomplete="off">
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-calendar"></i> إلى</label>
                    <input type="date" class="filter-input" name="date_to" id="dateTo" value="<?php echo htmlspecialchars($date_to); ?>" autocomplete="off">
                </div>
                <div class="filter-item" style="flex: 0 0 auto; align-self: end;">
                    <button type="submit" class="toolbar-btn-modern tb-danger" style="width: 100%;">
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

    <?php if (!empty($totals_by_method)): ?>
    <?php
    $renumber_grand_total_usd_unused_guard = null;
    $grand_total_usd = 0.0;
    foreach ($totals_by_method as $m) { $grand_total_usd += (float)($m['total_payments_usd'] ?? 0); }
    ?>
    <style>
    .method-cards{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,285px),1fr));gap:1rem;margin-bottom:1.25rem}
    .method-card{background:var(--card-bg);border:1px solid var(--border);border-radius:14px;padding:.9rem 1rem;box-shadow:var(--shadow-sm,var(--shadow));transition:all .2s ease}
    .method-card:hover{transform:translateY(-3px);box-shadow:var(--shadow)}
    .method-card .mh{display:flex;align-items:center;justify-content:space-between;gap:.5rem;margin-bottom:.5rem;padding-bottom:.5rem;border-bottom:2px solid var(--border,#dee2e6)}
    .mc-tree{width:100%;border-collapse:collapse;font-size:.78rem}
    .mc-tree th{text-align:right;color:var(--text-muted,#6c757d);font-weight:600;padding:3px 4px;border-bottom:1px solid var(--border,#dee2e6)}
    .mc-tree td{padding:4px;border-bottom:1px dashed var(--border,#e9ecef)}
    .mc-tree td.num,.mc-tree th.num{text-align:left;font-variant-numeric:tabular-nums}
    .mc-tree tfoot td{border-bottom:none;border-top:2px solid var(--border,#dee2e6);font-weight:700;padding-top:6px}
    @media(max-width:480px){.method-cards{grid-template-columns:1fr}}
    </style>
    <div class="method-cards no-print">
    <?php foreach ($totals_by_method as $m): ?>
        <div class="method-card">
            <div class="mh">
                <span class="d-flex align-items-center gap-2">
                    <i class="<?php echo htmlspecialchars($m['method_icon']); ?>" style="color:<?php echo htmlspecialchars($m['method_color']); ?>;font-size:1.15rem"></i>
                    <strong class="small"><?php echo htmlspecialchars($m['method_name_ar']); ?></strong>
                </span>
                <span class="system-badge info"><?php echo number_format((float)$m['total_count']); ?> سند</span>
            </div>
            <table class="mc-tree">
                <thead>
                    <tr><th>العملة</th><th class="num">المجموع</th><th class="num">المعادل $</th></tr>
                </thead>
                <tbody>
                <?php foreach ($m['currencies'] as $curr): $ccyColor = receivables_ccy_color((string)$curr['paid_currency']); ?>
                    <tr>
                        <td style="color:<?php echo $ccyColor; ?>;font-weight:600"><?php echo htmlspecialchars($curr['paid_currency']); ?></td>
                        <td class="num" style="color:<?php echo $ccyColor; ?>;"><?php echo number_format((float)$curr['payments_amount'], 2); ?></td>
                        <td class="num text-muted"><?php echo number_format((float)$curr['payments_usd'], 2); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <td>الإجمالي (العملة الأساسبة)</td>
                        <td class="num" colspan="2" style="color:<?php echo htmlspecialchars($m['method_color']); ?>"><?php echo number_format((float)$m['total_payments_usd'], 2); ?> USD</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    <?php endforeach; ?>
    <?php if ($grand_total_usd > 0): ?>
        <div class="method-card" style="background:linear-gradient(135deg,#198754,#0f5132);border:none;color:#fff;display:flex;flex-direction:column;justify-content:center;text-align:center">
            <div class="small" style="opacity:.85"><i class="bi bi-sum me-1"></i>المجموع الكلي لكل طرق قبض</div>
            <div class="fs-4 fw-bold"><?php echo number_format($grand_total_usd, 2); ?> USD</div>
        </div>
    <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if (!empty($range['error'])): ?>
        <div class="alert alert-warning no-print">
            <i class="bi bi-exclamation-triangle me-1"></i> <?php echo htmlspecialchars($range['error']); ?>
        </div>
    <?php endif; ?>

    <?php if ($seq_too_large): ?>
        <div class="alert alert-warning no-print">
            <i class="bi bi-exclamation-triangle me-1"></i>
            النطاق كبير (<?php echo number_format($range['to_seq'] - $range['from_seq'] + 1); ?> رقم) — قلّصه إلى <?php echo (int)$seq_max_rows; ?> رقم أو أقل لعرض الكشف المتسلسل.
        </div>
    <?php endif; ?>

    <?php if ($range['sequential'] && !$seq_too_large): ?>
    <div class="card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
            <h5 class="mb-0"><i class="bi bi-list-ol me-2"></i> كشف متسلسل:
                <span class="text-primary"><?php echo htmlspecialchars($labelPrefix . str_pad((string)$range['from_seq'], $range['pad'], '0', STR_PAD_LEFT)); ?></span>
                إلى
                <span class="text-primary"><?php echo htmlspecialchars($labelPrefix . str_pad((string)$range['to_seq'], $range['pad'], '0', STR_PAD_LEFT)); ?></span>
            </h5>
            <div class="d-flex gap-2 align-items-center no-print">
                <span class="system-badge active">موجود: <?php echo (int)$sequence_found; ?></span>
                <span class="system-badge warning" style="background:#fff3cd;color:#664d03;">مفقود: <?php echo (int)$sequence_missing; ?></span>
                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="window.print()"><i class="bi bi-printer"></i> طباعة</button>
                <a class="btn btn-sm btn-outline-primary" href="sequence_range_export.php?receipt_from=<?php echo urlencode($receipt_from); ?>&receipt_to=<?php echo urlencode($receipt_to); ?>" title="تصدير السندات المتسلسلة في هذا النطاق فقط"><i class="bi bi-download"></i> Excel</a>
            </div>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead class="table-dark">
                        <tr>
                            <th>#</th><th>رقم السند</th><th>التاريخ</th><th>النوع</th><th>المريض</th>
                            <th>الفاتورة</th><th class="text-end">المبلغ</th><th>العملة</th>
                            <th class="text-end">≈USD</th><th>طريقة قبض</th><th>الحالة</th><th>ملاحظات</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php for ($s = $range['from_seq']; $s <= $range['to_seq']; $s++):
                        $seqNumber = $labelPrefix . str_pad((string)$s, $range['pad'], '0', STR_PAD_LEFT);
                        $seqRow = $sequence_rows[$s] ?? null;
                    ?>
                        <?php if (!$seqRow): ?>
                        <tr class="table-warning">
                            <td><?php echo (int)$s; ?></td>
                            <td><span class="badge bg-warning text-dark"><?php echo htmlspecialchars($seqNumber); ?></span></td>
                            <td colspan="10" class="text-warning fw-bold"><i class="bi bi-exclamation-triangle me-1"></i> مفقود — لا يوجد سند بهذا الرقم</td>
                        </tr>
                        <?php else:
                            $seqDeleted = !empty($seqRow['deleted_at']);
                            $seqCancelled = $seqRow['status'] === 'CANCELLED';
                            $seqRefund = in_array($seqRow['transaction_type'], ['EXCHANGE_OUT', 'REFUND'], true);
                            $rowClass = $seqDeleted ? 'table-danger opacity-75'
                                : ($seqCancelled ? 'table-danger'
                                : ($seqRefund ? 'table-warning'
                                : ($seqRow['transaction_type'] === 'ADVANCE' ? 'table-info' : '')));
                        ?>
                        <tr class="<?php echo $rowClass; ?>">
                            <td><?php echo (int)$s; ?></td>
                            <td><a href="view.php?id=<?php echo (int)$seqRow['id']; ?>" target="_blank" class="fw-bold text-decoration-none"><?php echo htmlspecialchars($seqRow['receipt_number']); ?></a></td>
                            <td><?php echo htmlspecialchars(date('Y/m/d', strtotime($seqRow['payment_date']))); ?></td>
                            <td><?php echo htmlspecialchars($seqRow['transaction_type']); ?></td>
                            <td><?php echo htmlspecialchars(trim(($seqRow['patient_name'] ?? '') . ' (' . ($seqRow['patient_number'] ?? '') . ')')); ?></td>
                            <td><?php echo htmlspecialchars($seqRow['invoice_number'] ?? ''); ?></td>
                            <td class="text-end"><?php echo number_format((float)$seqRow['amount_paid'], 2); ?></td>
                            <td><?php echo htmlspecialchars($seqRow['paid_currency']); ?></td>
                            <td class="text-end"><?php echo number_format((float)$seqRow['amount_in_usd'], 2); ?></td>
                            <td><?php echo htmlspecialchars($seqRow['method_name'] ?? ''); ?></td>
                            <td>
                                <?php if ($seqDeleted): ?>
                                    <span class="badge bg-secondary">محذوف</span>
                                <?php elseif ($seqCancelled): ?>
                                    <span class="badge bg-danger">ملغى</span>
                                <?php elseif ($seqRow['is_fully_paid']): ?>
                                    <span class="badge bg-success">مكتمل</span>
                                <?php else: ?>
                                    <span class="badge bg-light text-dark">غير مكتمل</span>
                                <?php endif; ?>
                            </td>
                            <td><?php echo htmlspecialchars(mb_strimwidth((string)($seqRow['notes'] ?? ''), 0, 40, '...')); ?></td>
                        </tr>
                        <?php endif; ?>
                    <?php endfor; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <style>
    /* البطاقة المحذوفة: حمراء باهتة بالكامل (هيدر+جسم+فوتر) */
    .role-card.is-deleted,
    .role-card.is-deleted .card-item-header,
    .role-card.is-deleted .card-item-body,
    .role-card.is-deleted .card-item-footer{
        background:#fdecec !important;
        border-color:#f1c2c2 !important;
    }
    .role-card.is-deleted .card-title,
    .role-card.is-deleted .card-subtitle,
    .role-card.is-deleted .card-desc{color:#7a1f1f;}
    /* بطاقة توزيع قبضة: رمادية فاتحة بالكامل */
    .role-card.is-exadv,
    .role-card.is-exadv .card-item-header,
    .role-card.is-exadv .card-item-body,
    .role-card.is-exadv .card-item-footer{
        background:#f1f3f5 !important;
        border-color:#dde1e6 !important;
    }
    </style>
    <div id="receiptsGrid">
        <?php if (empty($receipts)): ?>
            <div class="empty-state">
                <i class="bi bi-inbox"></i>
                <h5>لا توجد مقبوضات</h5>
                <p>لم يتم العثور على مقبوضات في الفترة المحددة</p>
                <?php if (hasPermission('Receivables', 'allow_add')): ?>
                    <a href="add.php" class="toolbar-btn-modern tb-danger">
                        <i class="bi bi-plus-lg me-2"></i> إضافة إيصال جديد
                    </a>
                <?php endif; ?>
            </div>
        <?php else: 
            $currency_map = [];
            foreach ($currencies as $c) {
                $currency_map[$c['currency_code']] = $c['currency_name_ar'] ?? $c['currency_code'];
            }
            ?>
            <div class="role-grid">
            <?php $rIdx = 0; foreach ($receipts as $row): $rIdx++;
                $isCancelled = $row['status'] === 'CANCELLED';
                $isDeleted = !empty($row['deleted_at']);
                $isRefund = $row['transaction_type'] === 'EXCHANGE_OUT';
                $isAdvance = $row['transaction_type'] === 'ADVANCE';
                $isExAdv = $row['transaction_type'] === 'ExADV';
                $cardBorderColor = $isCancelled ? '#dc3545' : ($isRefund ? '#dc3545' : ($isAdvance ? '#0dcaf0' : ($isExAdv ? '#343a40' : 'var(--border)')));
                $cardIcon = $isCancelled ? 'bi-x-circle' : ($isRefund ? 'bi-arrow-return-left' : ($isAdvance ? 'bi-gem' : ($isExAdv ? 'bi-arrow-down-right-circle' : 'bi-receipt')));
                $cardIconColor = $isCancelled ? '#dc3545' : ($isRefund ? '#dc3545' : ($isAdvance ? '#0dcaf0' : ($isExAdv ? '#343a40' : '')));
                $amountColor = $isCancelled ? '#dc3545' : ($isRefund ? '#dc3545' : ($isAdvance ? '#0dcaf0' : ($isExAdv ? '#343a40' : 'var(--primary)')));
            ?>
                <div class="role-card card-item fade-in-up <?php echo $isDeleted ? 'is-deleted' : (!$isExAdv ? '' : ' is-exadv'); ?>" style="animation-delay:<?php echo $rIdx*0.04; ?>s;<?php echo !$isDeleted ? ($isRefund ? 'border-right:3px solid #dc3545;' : ($isAdvance ? 'border-right:3px solid #0dcaf0;' : ($isExAdv ? 'border-right:3px solid #adb5bd;' : ''))) : 'border-right:3px solid #e79c9c;'; ?>">
                    <div class="role-card-header card-item-header">
                        <div class="d-flex align-items-center gap-3">
                            <div class="role-icon-box card-icon-box" style="<?php echo $isRefund ? 'background:#fce4ec;' : ($isAdvance ? 'background:#e7f7fb;' : ($isExAdv ? 'background:#e9ecef;' : '')); ?>">
                                <i class="bi <?php echo $cardIcon; ?>" style="<?php echo $cardIconColor ? "color:{$cardIconColor};" : ''; ?>"></i>
                            </div>
                            <div>
                                <div class="role-name-text card-title"><?php echo htmlspecialchars($row['receipt_number']); ?></div>
                                <div class="role-key-text card-subtitle" title="تاريخ قبض"><i class="bi bi-calendar3 me-1"></i><?php echo date('Y/m/d', strtotime($row['payment_date'])); ?></div>
                                <div class="role-key-text card-subtitle" title="تاريخ ووقت إنشاء السند"><i class="bi bi-clock me-1"></i>السند: <?php echo date('Y/m/d H:i:s', strtotime($row['created_at'])); ?></div>
                                <?php if (!empty($row['updated_by']) && strtotime($row['updated_at']) > strtotime($row['created_at'])): ?>
                                <div class="role-key-text card-subtitle" title="تاريخ ووقت آخر تعديل"><i class="bi bi-pencil-square me-1"></i>التعديل: <?php echo date('Y/m/d H:i:s', strtotime($row['updated_at'])); ?></div>
                                <?php endif; ?>
                                <?php if (!empty($row['printed_at'])): ?>
                                <div class="role-key-text card-subtitle text-success" title="تاريخ ووقت الطباعة"><i class="bi bi-printer me-1"></i>الطباعة: <?php echo date('Y/m/d H:i:s', strtotime($row['printed_at'])); ?></div>
                                <?php endif; ?>
                                <?php if (($isAdvance || $isExAdv) && !empty($row['advance_number']) && $row['advance_number'] !== $row['receipt_number']): ?>
                                <div class="role-key-text card-subtitle"><i class="bi bi-gem me-1"></i>رقم قبضة: <?php echo htmlspecialchars($row['advance_number']); ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="d-flex gap-2 align-items-center flex-wrap">
                            <span class="system-badge <?php echo $row['transaction_type_color']; ?>">
                                <i class="bi <?php echo $cardIcon; ?>"></i>
                                <?php echo htmlspecialchars($row['transaction_type_label']); ?>
                            </span>
                            <?php if (!empty($row['printed_at'])): ?>
                            <span class="system-badge active" title="<?php echo htmlspecialchars(date('Y/m/d H:i:s', strtotime($row['printed_at']))); ?>"><i class="bi bi-printer"></i> مطبوع</span>
                            <?php endif; ?>
                            <?php if ($isDeleted): ?>
                            <span class="system-badge danger" style="background:#f8d7da;color:#842029;"><i class="bi bi-trash3-fill"></i> محذوف</span>
                            <?php elseif ($row['status'] === 'CANCELLED'): ?>
                            <span class="system-badge danger"><i class="bi bi-x-circle-fill"></i> ملغى</span>
                            <?php elseif ($row['is_fully_paid']): ?>
                            <span class="system-badge active"><i class="bi bi-check-circle-fill"></i> مكتمل</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="role-card-body card-item-body">
                        <div class="role-desc card-desc">
                            <i class="bi bi-person-circle text-primary me-1"></i>
                            <?php echo htmlspecialchars($row['display_patient_name'] ?? $row['first_name'] . ' ' . $row['last_name']); ?>
                            <span class="text-muted">(<?php echo htmlspecialchars($row['display_patient_number'] ?? $row['patient_number']); ?>)</span>
                            <?php if (!empty($row['invoice_number'])): ?>
                            <br><i class="bi bi-file-text text-secondary me-1"></i>فاتورة: <?php echo htmlspecialchars($row['invoice_number']); ?>
                            <?php endif; ?>
                            <?php if ($isRefund && !empty($row['target_currency'])): ?>
                            <br><i class="bi bi-arrow-left-right text-warning me-1"></i>إلى: <?php echo htmlspecialchars($row['target_currency']); ?>
                            <?php endif; ?>
                        </div>
                        <div class="role-stats card-stats">
                            <?php $ccyColor = receivables_ccy_color((string)$row['paid_currency']); ?>
                            <span class="role-stat-item card-stat" style="color:<?php echo $ccyColor; ?>;border-color:<?php echo $ccyColor; ?>66;background:<?php echo $ccyColor; ?>14;">
                                <i class="bi bi-cash-stack"></i><?php echo number_format($row['amount_paid'], 2); ?> <?php echo htmlspecialchars($row['paid_currency']); ?>
                            </span>
                            <span class="role-stat-item card-stat text-muted"><i class="bi bi-currency-dollar"></i>ما يعادل: <?php echo number_format($row['amount_in_usd'], 2); ?> USD</span>
                            <span class="role-stat-item card-stat">
                                <i class="<?php echo htmlspecialchars($row['method_icon'] ?? 'bi-cash'); ?>" style="color:<?php echo htmlspecialchars($row['method_color'] ?? '#28a745'); ?>"></i>
                                <?php echo htmlspecialchars($row['method_name_ar'] ?? 'نقدي'); ?>
                            </span>
                            <?php if (!empty($row['notes'])): ?>
                            <span class="role-stat-item card-stat"><i class="bi bi-chat-text text-muted"></i><?php echo htmlspecialchars(mb_strimwidth($row['notes'], 0, 30, '...')); ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="role-actions card-item-footer">
                        <a href="view.php?id=<?php echo (int)$row['id']; ?>" class="action-btn card-action info view-btn" title="عرض التفاصيل">
                            <i class="bi bi-eye"></i><span>عرض</span>
                        </a>
                        <?php if (hasPermission('Receivables', 'allow_print')): ?>
                        <a href="print.php?id=<?php echo (int)$row['id']; ?>" class="action-btn card-action print-btn" title="طباعة الإيصال" target="_blank">
                            <i class="bi bi-printer"></i><span>طباعة</span>
                        </a>
                        <?php endif; ?>
                        <?php if (!$isDeleted && hasPermission('Receivables', 'allow_edit') && $row['transaction_type'] === 'PAYMENT' && !receiptLockedByPrint($row)): ?>
                            <a href="edit.php?id=<?php echo (int)$row['id']; ?>" class="action-btn card-action warning edit-btn" title="تعديل الإيصال">
                                <i class="bi bi-pencil"></i><span>تعديل</span>
                            </a>
                        <?php endif; ?>
                        <?php if (!$isDeleted && ($is_super_admin || hasPermission('Receivables', 'allow_delete'))): ?>
                            <button class="action-btn card-action danger delete-btn" onclick="cancelReceipt(<?php echo (int)$row['id']; ?>, '<?php echo addslashes($row['receipt_number']); ?>')" title="إلغاء الإيصال">
                                <i class="bi bi-x-circle"></i><span>إلغاء</span>
                            </button>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>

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
    // نطاق الأرقام يتجاوز التاريخ — يُفرَّغ عند استخدام فلتر تاريخ سريع
    if (form.querySelector('#receiptFrom')) form.querySelector('#receiptFrom').value = '';
    if (form.querySelector('#receiptTo')) form.querySelector('#receiptTo').value = '';
    form.submit();
}

function resetFilters() {
    const url = new URL(window.location.href);
    const type = url.searchParams.get('transaction_type') || '';
    url.search = '';
    if (type) url.searchParams.set('transaction_type', type);
    window.location.href = url.toString();
}

function filterByTransactionType(type) {
    const url = new URL(window.location.href);
    if (type) {
        url.searchParams.set('transaction_type', type);
    } else {
        url.searchParams.delete('transaction_type');
    }
    url.searchParams.delete('page');
    window.location.href = url.toString();
}

function filterByStatus(status) {
    const statusSelect = document.getElementById('statusSelect');
    if (statusSelect) statusSelect.value = status;
    const form = document.getElementById('filterForm');
    if (form) form.submit();
}

function filterByMethod(methodId) {
    const methodSelect = document.getElementById('methodSelect');
    if (methodSelect) methodSelect.value = methodId;
    const form = document.getElementById('filterForm');
    if (form) form.submit();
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
function cancelReceipt(id, number) {
    if (!confirm('هل أنت متأكد من إلغاء الإيصال (' + number + ')؟\nلا يمكن التراجع عن هذا الإجراء.')) return;
    var xhr = new XMLHttpRequest();
    xhr.open('POST', 'delete.php', true);
    xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
    xhr.onload = function() {
        try {
            var data = JSON.parse(xhr.responseText);
            if (data.success) {
                showToast('تم إلغاء الإيصال بنجاح', 'success');
                setTimeout(function() { location.reload(); }, 1000);
            } else {
                showToast(data.message || 'حدث خطأ في إلغاء الإيصال', 'error');
            }
        } catch(e) {
            showToast('حدث خطأ في الاتصال بالخادم', 'error');
        }
    };
    xhr.onerror = function() { showToast('حدث خطأ في الاتصال بالخادم', 'error'); };
    xhr.send('id=' + id + '&csrf_token=' + encodeURIComponent(CSRF_TOKEN));
}

function showToast(message, type = 'success') {
    const toast = document.getElementById('toastNotification');
    if (!toast) {
        alert(message);
        return;
    }
    const toastIcon = document.getElementById('toastIcon');
    const toastMessage = document.getElementById('toastMessage');
    
    toast.className = 'toast-notification toast-' + type;
    toastIcon.innerHTML = type === 'success' ? '✓' : '✗';
    toastMessage.innerHTML = message;
    toast.style.display = 'flex';
    setTimeout(() => { toast.style.display = 'none'; }, 3000);
}
</script>

<?php include '../../includes/footer.php'; ?>
</body>
</html>
