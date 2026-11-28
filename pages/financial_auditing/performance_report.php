<?php
/**
 * تقرير مستوى الأداء — تحليل المرضى
 * - المرضى الجدد vs العائدين
 * - معدل الاحتفاظ
 * - أكثر الأطباء والخدمات طلبًا
 * - متوسط الفاتورة ونسبة التحصيل
 */

$date_from = $_GET['date_from'] ?? date('Y-m-01');
$date_to   = $_GET['date_to']   ?? date('Y-m-d');

$currency_symbol = '$';

// ── 1. إجمالي المرضى في الفترة ──
$total_patients = 0;
$new_patients   = 0;
$returning      = 0;
try {
    $stmt = $pdo->prepare("
        SELECT COUNT(DISTINCT i.patient_id) AS total
        FROM invoices i
        WHERE i.deleted_at IS NULL
          AND i.status != 'CANCELLED'
          AND i.invoice_date BETWEEN ? AND ?
    ");
    $stmt->execute([$date_from, $date_to]);
    $total_patients = (int)$stmt->fetchColumn();
} catch (PDOException $e) {
    error_log("Performance total patients error: " . $e->getMessage());
}

// المرضى الجدد: أول زيارة في الفترة = أول فاتورة他们在 الفترة
try {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS new_cnt
        FROM (
            SELECT i.patient_id
            FROM invoices i
            WHERE i.deleted_at IS NULL
              AND i.status != 'CANCELLED'
              AND i.invoice_date BETWEEN ? AND ?
            GROUP BY i.patient_id
            HAVING MIN(i.invoice_date) >= ?
        ) sub
    ");
    $stmt->execute([$date_from, $date_to, $date_from]);
    $new_patients = (int)$stmt->fetchColumn();
} catch (PDOException $e) {
    error_log("Performance new patients error: " . $e->getMessage());
}

// المرضى العائدون: فاتورة في الفترة + فاتورة سابقة قبل الفترة
try {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS ret_cnt
        FROM (
            SELECT DISTINCT i.patient_id
            FROM invoices i
            WHERE i.deleted_at IS NULL
              AND i.status != 'CANCELLED'
              AND i.invoice_date BETWEEN ? AND ?
              AND i.patient_id IN (
                  SELECT DISTINCT patient_id FROM invoices
                  WHERE deleted_at IS NULL AND status != 'CANCELLED' AND invoice_date < ?
              )
        ) sub
    ");
    $stmt->execute([$date_from, $date_to, $date_from]);
    $returning = (int)$stmt->fetchColumn();
} catch (PDOException $e) {
    error_log("Performance returning patients error: " . $e->getMessage());
}

$retention_rate = $total_patients > 0 ? round($returning / $total_patients * 100, 1) : 0;

// ── 2. إحصائيات الفواتير ──
$avg_invoice     = 0;
$total_invoiced  = 0;
$total_collected = 0;
$collection_rate = 0;
$invoice_count   = 0;
$partial_count   = 0;
$overdue_count   = 0;
try {
    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS cnt,
               COALESCE(SUM(total_amount), 0) AS invoiced,
               COALESCE(SUM(paid_amount), 0) AS collected,
               SUM(CASE WHEN status = 'PARTIAL' THEN 1 ELSE 0 END) AS partial,
               SUM(CASE WHEN status = 'OVERDUE' THEN 1 ELSE 0 END) AS overdue
        FROM invoices
        WHERE deleted_at IS NULL
          AND status != 'CANCELLED'
          AND invoice_date BETWEEN ? AND ?
    ");
    $stmt->execute([$date_from, $date_to]);
    $inv = $stmt->fetch(PDO::FETCH_ASSOC);
    $invoice_count   = (int)$inv['cnt'];
    $total_invoiced  = (float)$inv['invoiced'];
    $total_collected = (float)$inv['collected'];
    $partial_count   = (int)$inv['partial'];
    $overdue_count   = (int)$inv['overdue'];
    $avg_invoice     = $invoice_count > 0 ? round($total_invoiced / $invoice_count, 2) : 0;
    $collection_rate = $total_invoiced > 0 ? round($total_collected / $total_invoiced * 100, 1) : 0;
} catch (PDOException $e) {
    error_log("Performance invoice stats error: " . $e->getMessage());
}

// ── 3. أكثر الأطباء عددًا ──
$top_doctors = [];
try {
    $stmt = $pdo->prepare("
        SELECT CONCAT_WS(' ', e.first_name, NULLIF(e.father_name,''), e.last_name) AS doctor_name,
               COUNT(DISTINCT v.patient_id) AS patient_count,
               COUNT(DISTINCT v.id) AS visit_count
        FROM patient_visits v
        LEFT JOIN employees e ON v.doctor_id = e.id
        WHERE v.deleted_at IS NULL
          AND v.status = 'COMPLETED'
          AND v.visit_date BETWEEN ? AND ?
          AND e.employee_type = 'DOCTOR'
        GROUP BY e.id, e.first_name, e.father_name, e.last_name
        ORDER BY patient_count DESC
        LIMIT 10
    ");
    $stmt->execute([$date_from, $date_to]);
    $top_doctors = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Performance top doctors error: " . $e->getMessage());
}

// ── 4. أكثر الخدمات طلبًا ──
$top_services = [];
try {
    $stmt = $pdo->prepare("
        SELECT COALESCE(s.service_name_ar, s.service_name, ii.item_description) AS service_name,
               COUNT(*) AS usage_count,
               SUM(ii.total_price) AS total_amount
        FROM invoice_items ii
        LEFT JOIN invoices i ON ii.invoice_id = i.id
        LEFT JOIN services s ON ii.service_id = s.id
        WHERE i.deleted_at IS NULL
          AND i.status != 'CANCELLED'
          AND i.invoice_date BETWEEN ? AND ?
        GROUP BY s.id, s.service_name_ar, s.service_name, ii.item_description
        ORDER BY usage_count DESC
        LIMIT 10
    ");
    $stmt->execute([$date_from, $date_to]);
    $top_services = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Performance top services error: " . $e->getMessage());
}
?>

<!-- فلتر التاريخ -->
<div class="filter-card mb-4">
    <form method="GET" class="d-flex flex-wrap gap-2 align-items-end">
        <input type="hidden" name="tab" value="performance">
        <div class="filter-item">
            <label class="filter-label"><i class="bi bi-calendar"></i> من</label>
            <input type="date" class="filter-input" name="date_from" value="<?php echo htmlspecialchars($date_from); ?>">
        </div>
        <div class="filter-item">
            <label class="filter-label"><i class="bi bi-calendar-check"></i> إلى</label>
            <input type="date" class="filter-input" name="date_to" value="<?php echo htmlspecialchars($date_to); ?>">
        </div>
        <button type="submit" class="btn btn-primary btn-sm rounded-pill px-3">
            <i class="bi bi-search"></i> عرض
        </button>
        <div class="btn-group btn-group-sm">
            <a href="?tab=performance&date_from=<?php echo date('Y-m-d', strtotime('first day of this month')); ?>&date_to=<?php echo date('Y-m-d'); ?>"
               class="btn btn-outline-secondary rounded-pill">هذا الشهر</a>
            <a href="?tab=performance&date_from=<?php echo date('Y-m-d', strtotime('first day of this year')); ?>&date_to=<?php echo date('Y-m-d'); ?>"
               class="btn btn-outline-secondary rounded-pill">هذا العام</a>
        </div>
    </form>
</div>

<!-- بطاقات المؤشرات -->
<div class="stats-grid mb-4">
    <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-people text-primary"></i></div>
        <div class="stat-value"><?php echo number_format($total_patients); ?></div>
        <div class="stat-label">إجمالي المرضى</div>
    </div>
    <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-person-plus text-success"></i></div>
        <div class="stat-value"><?php echo number_format($new_patients); ?></div>
        <div class="stat-label">مرضى جدد</div>
    </div>
    <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-arrow-repeat text-info"></i></div>
        <div class="stat-value"><?php echo number_format($returning); ?></div>
        <div class="stat-label">مرضى عائدون</div>
    </div>
    <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-heart text-warning"></i></div>
        <div class="stat-value"><?php echo $retention_rate; ?>%</div>
        <div class="stat-label">معدل الاحتفاظ</div>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-md-3">
        <div class="card h-100">
            <div class="card-body text-center">
                <div class="text-primary fw-bold fs-4"><?php echo $currency_symbol . ' ' . number_format($avg_invoice, 2); ?></div>
                <div class="text-muted small">متوسط الفاتورة</div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card h-100">
            <div class="card-body text-center">
                <div class="text-success fw-bold fs-4"><?php echo $collection_rate; ?>%</div>
                <div class="text-muted small">نسبة التحصيل</div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card h-100">
            <div class="card-body text-center">
                <div class="text-warning fw-bold fs-4"><?php echo $partial_count; ?></div>
                <div class="text-muted small">فواتير جزئية</div>
            </div>
        </div>
    </div>
    <div class="col-md-3">
        <div class="card h-100">
            <div class="card-body text-center">
                <div class="text-danger fw-bold fs-4"><?php echo $overdue_count; ?></div>
                <div class="text-muted small">فواتير متأخرة</div>
            </div>
        </div>
    </div>
</div>

<!-- جدولين جنباً إلى جنب: الأطباء + الخدمات -->
<div class="row g-3 mb-4">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header bg-white">
                <h6 class="mb-0"><i class="bi bi-person-badge me-2"></i> أكثر الأطباء عددًا</h6>
            </div>
            <div class="card-body p-0">
                <?php if (empty($top_doctors)): ?>
                    <div class="empty-state py-3"><p class="text-muted mb-0">لا توجد بيانات</p></div>
                <?php else: ?>
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>#</th>
                            <th>الطبيب</th>
                            <th class="text-center">مرضى</th>
                            <th class="text-center">زيارات</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($top_doctors as $i => $d): ?>
                        <tr>
                            <td><?php echo $i + 1; ?></td>
                            <td><strong><?php echo htmlspecialchars($d['doctor_name']); ?></strong></td>
                            <td class="text-center"><?php echo number_format($d['patient_count']); ?></td>
                            <td class="text-center"><?php echo number_format($d['visit_count']); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header bg-white">
                <h6 class="mb-0"><i class="bi bi-gear me-2"></i> أكثر الخدمات طلبًا</h6>
            </div>
            <div class="card-body p-0">
                <?php if (empty($top_services)): ?>
                    <div class="empty-state py-3"><p class="text-muted mb-0">لا توجد بيانات</p></div>
                <?php else: ?>
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>#</th>
                            <th>الخدمة</th>
                            <th class="text-center">عدد</th>
                            <th class="text-end">المبلغ</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($top_services as $i => $s): ?>
                        <tr>
                            <td><?php echo $i + 1; ?></td>
                            <td><strong><?php echo htmlspecialchars($s['service_name']); ?></strong></td>
                            <td class="text-center"><?php echo number_format($s['usage_count']); ?></td>
                            <td class="text-end"><?php echo number_format($s['total_amount'], 2); ?> <?php echo $currency_symbol; ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- ملخص المبالغ -->
<div class="card">
    <div class="card-body">
        <div class="row text-center">
            <div class="col-md-4">
                <div class="text-muted small mb-1">إجمالي الفواتير</div>
                <div class="fs-5 fw-bold text-primary"><?php echo $currency_symbol . ' ' . number_format($total_invoiced, 2); ?></div>
            </div>
            <div class="col-md-4">
                <div class="text-muted small mb-1">إجمالي المتحصّل</div>
                <div class="fs-5 fw-bold text-success"><?php echo $currency_symbol . ' ' . number_format($total_collected, 2); ?></div>
            </div>
            <div class="col-md-4">
                <div class="text-muted small mb-1">المتبقي</div>
                <div class="fs-5 fw-bold text-danger"><?php echo $currency_symbol . ' ' . number_format($total_invoiced - $total_collected, 2); ?></div>
            </div>
        </div>
    </div>
</div>
