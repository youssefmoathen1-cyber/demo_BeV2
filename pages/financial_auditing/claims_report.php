<?php
/**
 * تقرير بالمطالبات — المبالغ المستحقة على المرضى
 * - فواتير غير مدفوعة بالكامل
 * - فواتير متأخرة (OVERDUE)
 * - أعلى المدينين
 * - بحث حسب مريض
 * - تصدير CSV
 */

// ── التصدير ──
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    require_once '../../config/config.php';
    require_once '../../includes/helpers.php';
    checkPermission('financial_auditing', 'allow_export');

    $search  = $_GET['search'] ?? '';
    $status  = $_GET['status_filter'] ?? '';
    $min_rem = isset($_GET['min_remaining']) ? (float)$_GET['min_remaining'] : 0;

    $where_cl  = ["i.deleted_at IS NULL", "i.remaining_amount > 0.01", "i.status != 'CANCELLED'"];
    $params = [];
    if (!empty($search)) {
        $where_cl[] = "(i.patient_id IN (SELECT id FROM patients WHERE CONCAT(first_name,' ',last_name) LIKE ? OR patient_number LIKE ?) OR i.invoice_number LIKE ?)";
        $s = "%$search%";
        $params = array_merge($params, [$s, $s, $s]);
    }
    if (!empty($status)) {
        $where_cl[] = "i.status = ?";
        $params[] = $status;
    }
    if ($min_rem > 0) {
        $where_cl[] = "i.remaining_amount >= ?";
        $params[] = $min_rem;
    }
    $where_sql = implode(' AND ', $where_cl);

    $sql = "SELECT i.invoice_number, i.invoice_date, i.due_date, i.total_amount, i.paid_amount, i.remaining_amount, i.status,
                   CONCAT_WS(' ', p.first_name, NULLIF(p.father_name,''), p.last_name) AS patient_name,
                   p.patient_number, p.phone, p.insurance_provider
            FROM invoices i
            LEFT JOIN patients p ON i.patient_id = p.id
            WHERE $where_sql
            ORDER BY i.remaining_amount DESC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="claims_report_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF));
    fputcsv($out, ['رقم الفاتورة', 'تاريخ الفاتورة', 'تاريخ الاستحقاق', 'الإجمالي', 'المدفوع', 'المتبقي', 'الحالة', 'المريض', 'رقم المريض', 'الهاتف', 'شركة التأمين']);
    foreach ($rows as $r) {
        fputcsv($out, [
            $r['invoice_number'], $r['invoice_date'], $r['due_date'],
            $r['total_amount'], $r['paid_amount'], $r['remaining_amount'],
            $r['status'], $r['patient_name'], $r['patient_number'],
            $r['phone'], $r['insurance_provider']
        ]);
    }
    fclose($out);
    exit;
}

// ── عرض الصفحة ──
$search  = $_GET['search'] ?? '';
$status  = $_GET['status_filter'] ?? '';
$min_rem = isset($_GET['min_remaining']) ? (float)$_GET['min_remaining'] : 0;

$currency_symbol = '$';

// ── 1. إحصائيات عامة ──
$stats = ['total_unpaid' => 0, 'overdue_count' => 0, 'overdue_amount' => 0, 'partial_count' => 0, 'partial_amount' => 0];
try {
    $s = $pdo->query("
        SELECT
            COALESCE(SUM(remaining_amount), 0) AS total_unpaid,
            SUM(CASE WHEN status = 'OVERDUE' THEN 1 ELSE 0 END) AS overdue_count,
            COALESCE(SUM(CASE WHEN status = 'OVERDUE' THEN remaining_amount ELSE 0 END), 0) AS overdue_amount,
            SUM(CASE WHEN status = 'PARTIAL' THEN 1 ELSE 0 END) AS partial_count,
            COALESCE(SUM(CASE WHEN status = 'PARTIAL' THEN remaining_amount ELSE 0 END), 0) AS partial_amount
        FROM invoices
        WHERE deleted_at IS NULL AND remaining_amount > 0.01 AND status != 'CANCELLED'
    ")->fetch(PDO::FETCH_ASSOC);
    $stats = $s;
} catch (PDOException $e) {
    error_log("Claims stats error: " . $e->getMessage());
}

// ── 2. أعلى المدينين ──
$top_debtors = [];
try {
    $top_debtors = $pdo->query("
        SELECT p.id AS patient_id,
               CONCAT_WS(' ', p.first_name, NULLIF(p.father_name,''), p.last_name) AS patient_name,
               p.patient_number, p.phone, p.insurance_provider,
               COUNT(i.id) AS invoice_count,
               SUM(i.remaining_amount) AS total_remaining
        FROM invoices i
        LEFT JOIN patients p ON i.patient_id = p.id
        WHERE i.deleted_at IS NULL
          AND i.remaining_amount > 0.01
          AND i.status != 'CANCELLED'
        GROUP BY p.id, p.first_name, p.father_name, p.last_name, p.patient_number, p.phone, p.insurance_provider
        ORDER BY total_remaining DESC
        LIMIT 20
    ")->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Claims top debtors error: " . $e->getMessage());
}

// ── 3. قائمة الفواتير المعلقة ──
$where_cl  = ["i.deleted_at IS NULL", "i.remaining_amount > 0.01", "i.status != 'CANCELLED'"];
$params = [];
if (!empty($search)) {
    $where_cl[] = "(i.patient_id IN (SELECT id FROM patients WHERE CONCAT(first_name,' ',last_name) LIKE ? OR patient_number LIKE ? OR phone LIKE ?) OR i.invoice_number LIKE ?)";
    $s = "%$search%";
    $params = array_merge($params, [$s, $s, $s, $s]);
}
if (!empty($status)) {
    $where_cl[] = "i.status = ?";
    $params[] = $status;
}
if ($min_rem > 0) {
    $where_cl[] = "i.remaining_amount >= ?";
    $params[] = $min_rem;
}
$where_sql = implode(' AND ', $where_cl);

$claims = [];
try {
    $stmt = $pdo->prepare("
        SELECT i.id, i.invoice_number, i.invoice_date, i.due_date,
               i.total_amount, i.paid_amount, i.remaining_amount, i.status,
               p.id AS patient_id,
               CONCAT_WS(' ', p.first_name, NULLIF(p.father_name,''), p.last_name) AS patient_name,
               p.patient_number, p.phone, p.insurance_provider
        FROM invoices i
        LEFT JOIN patients p ON i.patient_id = p.id
        WHERE $where_sql
        ORDER BY i.remaining_amount DESC
        LIMIT 200
    ");
    $stmt->execute($params);
    $claims = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Claims list error: " . $e->getMessage());
}
?>

<!-- فلتر + بحث -->
<div class="filter-card mb-4">
    <form method="GET" class="d-flex flex-wrap gap-2 align-items-end" id="claimsFilterForm">
        <input type="hidden" name="tab" value="claims">
        <div class="filter-item flex-grow-1">
            <label class="filter-label"><i class="bi bi-search"></i> بحث</label>
            <input type="text" class="filter-input" name="search" placeholder="اسم المريض / رقم المريض / رقم الفاتورة"
                   value="<?php echo htmlspecialchars($search); ?>">
        </div>
        <div class="filter-item">
            <label class="filter-label"><i class="bi bi-funnel"></i> الحالة</label>
            <select class="filter-input" name="status_filter">
                <option value="">الكل</option>
                <option value="ISSUED" <?php echo $status === 'ISSUED' ? 'selected' : ''; ?>>صادرة (ISSUED)</option>
                <option value="PARTIAL" <?php echo $status === 'PARTIAL' ? 'selected' : ''; ?>>جزئية (PARTIAL)</option>
                <option value="OVERDUE" <?php echo $status === 'OVERDUE' ? 'selected' : ''; ?>>متأخرة (OVERDUE)</option>
            </select>
        </div>
        <div class="filter-item">
            <label class="filter-label"><i class="bi bi-cash"></i> الحد الأدنى</label>
            <input type="number" step="0.01" class="filter-input" name="min_remaining" style="width:110px"
                   placeholder="0.00" value="<?php echo $min_rem > 0 ? $min_rem : ''; ?>">
        </div>
        <button type="submit" class="btn btn-primary btn-sm rounded-pill px-3">
            <i class="bi bi-search"></i> بحث
        </button>
        <button type="submit" formaction="?tab=claims&export=csv" class="btn btn-success btn-sm rounded-pill px-3">
            <i class="bi bi-download"></i> تصدير CSV
        </button>
    </form>
</div>

<!-- بطاقات الملخص -->
<div class="stats-grid mb-4">
    <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-exclamation-circle text-danger"></i></div>
        <div class="stat-value"><?php echo $currency_symbol . ' ' . number_format($stats['total_unpaid'], 2); ?></div>
        <div class="stat-label">إجمالي المبالغ المستحقة</div>
    </div>
    <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-clock-history text-warning"></i></div>
        <div class="stat-value"><?php echo number_format($stats['overdue_count']); ?></div>
        <div class="stat-label">فواتير متأخرة</div>
        <div class="small text-danger"><?php echo $currency_symbol . ' ' . number_format($stats['overdue_amount'], 2); ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-hourglass-split text-info"></i></div>
        <div class="stat-value"><?php echo number_format($stats['partial_count']); ?></div>
        <div class="stat-label">فواتير جزئية</div>
        <div class="small text-warning"><?php echo $currency_symbol . ' ' . number_format($stats['partial_amount'], 2); ?></div>
    </div>
    <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-people text-primary"></i></div>
        <div class="stat-value"><?php echo count($top_debtors); ?></div>
        <div class="stat-label">مدينون نشطون</div>
    </div>
</div>

<!-- أعلى المدينين -->
<?php if (!empty($top_debtors)): ?>
<div class="card mb-4">
    <div class="card-header bg-white">
        <h5 class="mb-0"><i class="bi bi-person-exclamation me-2"></i> أعلى المدينين</h5>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>#</th>
                        <th>المريض</th>
                        <th>رقم المريض</th>
                        <th>الهاتف</th>
                        <th>شركة التأمين</th>
                        <th class="text-center">عدد الفواتير</th>
                        <th class="text-end">المبلغ المستحق</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($top_debtors as $i => $d): ?>
                    <tr>
                        <td><?php echo $i + 1; ?></td>
                        <td><strong><?php echo htmlspecialchars($d['patient_name']); ?></strong></td>
                        <td><?php echo htmlspecialchars($d['patient_number']); ?></td>
                        <td><?php echo htmlspecialchars($d['phone']); ?></td>
                        <td><?php echo htmlspecialchars($d['insurance_provider'] ?? '-'); ?></td>
                        <td class="text-center"><?php echo number_format($d['invoice_count']); ?></td>
                        <td class="text-end text-danger fw-bold"><?php echo number_format($d['total_remaining'], 2); ?> <?php echo $currency_symbol; ?></td>
                        <td>
                            <a href="../patients/view_patient.php?id=<?php echo (int)$d['patient_id']; ?>"
                               class="btn btn-sm btn-outline-primary rounded-pill" target="_blank">عرض</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- قائمة الفواتير المعلقة -->
<div class="card">
    <div class="card-header bg-white d-flex justify-content-between align-items-center">
        <h5 class="mb-0"><i class="bi bi-file-earmark-text me-2"></i> الفواتير المعلقة</h5>
        <span class="badge bg-secondary"><?php echo count($claims); ?> فاتورة</span>
    </div>
    <div class="card-body p-0">
        <?php if (empty($claims)): ?>
            <div class="empty-state py-4">
                <i class="bi bi-check-circle"></i>
                <h5>لا توجد فواتير معلقة</h5>
                <p class="text-muted">جميع الفواتير مدفوعة بالكامل أو لا تطابق معايير البحث.</p>
            </div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>رقم الفاتورة</th>
                        <th>المريض</th>
                        <th>التاريخ</th>
                        <th>الاستحقاق</th>
                        <th class="text-end">الإجمالي</th>
                        <th class="text-end">المدفوع</th>
                        <th class="text-end">المتبقي</th>
                        <th class="text-center">الحالة</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($claims as $c):
                        $days_overdue = (!empty($c['due_date']) && $c['status'] === 'OVERDUE')
                            ? (int)(date_diff(date_create($c['due_date']), date_create(date('Y-m-d')))->format('%a'))
                            : 0;
                    ?>
                    <tr class="<?php echo $c['status'] === 'OVERDUE' ? 'table-danger' : ''; ?>">
                        <td><strong><?php echo htmlspecialchars($c['invoice_number']); ?></strong></td>
                        <td>
                            <?php echo htmlspecialchars($c['patient_name']); ?>
                            <small class="text-muted">(<?php echo htmlspecialchars($c['patient_number']); ?>)</small>
                        </td>
                        <td><?php echo date('Y/m/d', strtotime($c['invoice_date'])); ?></td>
                        <td>
                            <?php echo !empty($c['due_date']) ? date('Y/m/d', strtotime($c['due_date'])) : '-'; ?>
                            <?php if ($days_overdue > 0): ?>
                                <span class="badge bg-danger ms-1"><?php echo $days_overdue; ?> يوم</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-end"><?php echo number_format($c['total_amount'], 2); ?></td>
                        <td class="text-end text-success"><?php echo number_format($c['paid_amount'], 2); ?></td>
                        <td class="text-end text-danger fw-bold"><?php echo number_format($c['remaining_amount'], 2); ?></td>
                        <td class="text-center">
                            <?php
                            $badge = 'secondary';
                            if ($c['status'] === 'OVERDUE') $badge = 'danger';
                            elseif ($c['status'] === 'PARTIAL') $badge = 'warning';
                            elseif ($c['status'] === 'ISSUED') $badge = 'info';
                            ?>
                            <span class="badge bg-<?php echo $badge; ?>"><?php echo $c['status']; ?></span>
                        </td>
                        <td>
                            <a href="../invoices/view_invoice.php?id=<?php echo (int)$c['id']; ?>"
                               class="btn btn-sm btn-outline-secondary rounded-pill" target="_blank">عرض</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>
