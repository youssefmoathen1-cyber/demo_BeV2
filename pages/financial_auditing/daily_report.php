<?php
/**
 * التقرير المالي اليومي
 * - تفصيل المقبوضات حسب طريقة الدفع
 * - إيرادات الأطباء + العمولات المستحقة
 */

$date_from = $_GET['date_from'] ?? date('Y-m-d');
$date_to   = $_GET['date_to']   ?? date('Y-m-d');

// تبديل التواريخ المعكوسة تلقائياً
if ($date_from > $date_to) { [$date_from, $date_to] = [$date_to, $date_from]; }

$currency_symbol = '$';

// ── 1. إجمالي المقبوضات اليومية ──
$total_received_usd = 0;
$total_receipts     = 0;
try {
    $stmt = $pdo->prepare("
        SELECT COALESCE(SUM(r.amount_in_usd), 0) AS total_usd,
               COUNT(*) AS cnt
        FROM receivables r
        WHERE r.deleted_at IS NULL
          AND r.status = 'COMPLETED'
          AND r.transaction_type IN ('PAYMENT','ADVANCE')
          AND r.payment_date BETWEEN ? AND ?
    ");
    $stmt->execute([$date_from, $date_to]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $total_received_usd = (float)$row['total_usd'];
    $total_receipts     = (int)$row['cnt'];
} catch (PDOException $e) {
    error_log("Daily report total error: " . $e->getMessage());
}

// ── 2. تفصيل حسب طريقة الدفع ──
$by_method = [];
try {
    $stmt = $pdo->prepare("
        SELECT COALESCE(pm.method_name_ar, r.payment_method) AS method_label,
               r.payment_method AS method_code,
               SUM(r.amount_in_usd) AS total_usd,
               COUNT(*) AS cnt
        FROM receivables r
        LEFT JOIN payment_methods pm ON r.method_id = pm.id
        WHERE r.deleted_at IS NULL
          AND r.status = 'COMPLETED'
          AND r.transaction_type IN ('PAYMENT','ADVANCE')
          AND r.payment_date BETWEEN ? AND ?
        GROUP BY r.method_id, r.payment_method, pm.method_name_ar
        ORDER BY total_usd DESC
    ");
    $stmt->execute([$date_from, $date_to]);
    $by_method = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Daily report method breakdown error: " . $e->getMessage());
}

// ── 3. إيرادات الأطباء ──
$doctor_revenues = [];
try {
    $stmt = $pdo->prepare("
        SELECT e.id AS doctor_id,
               CONCAT_WS(' ', e.first_name, NULLIF(e.father_name,''), e.last_name) AS doctor_name,
               e.commission_rate,
               e.commission_type,
               COUNT(DISTINCT i.id) AS invoice_count,
               COALESCE(SUM(i.total_amount), 0) AS total_invoiced,
               COALESCE(SUM(i.paid_amount), 0) AS total_collected
        FROM invoices i
        LEFT JOIN patient_visits v ON i.visit_id = v.id
        LEFT JOIN employees e ON v.doctor_id = e.id
        WHERE i.deleted_at IS NULL
          AND i.status != 'CANCELLED'
          AND i.invoice_date BETWEEN ? AND ?
          AND e.employee_type = 'DOCTOR'
        GROUP BY e.id, e.first_name, e.father_name, e.last_name,
                 e.commission_rate, e.commission_type
        ORDER BY total_collected DESC
    ");
    $stmt->execute([$date_from, $date_to]);
    $doctor_revenues = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Daily report doctor revenue error: " . $e->getMessage());
}

// حساب العمولة لكل طبيب
foreach ($doctor_revenues as &$doc) {
    $rate  = (float)$doc['commission_rate'];
    $type  = strtoupper($doc['commission_type'] ?? 'COLLECTED');
    $base  = 0;
    if ($type === 'COLLECTED') {
        $base = (float)$doc['total_collected'];
    } elseif ($type === 'REVENUE') {
        $base = (float)$doc['total_invoiced'];
    } else {
        $base = (float)$doc['total_collected'];
    }
    $doc['commission_amount'] = round($base * $rate / 100, 2);
}
unset($doc);

$total_commission = array_sum(array_column($doctor_revenues, 'commission_amount'));
?>

<!-- فلتر التاريخ -->
<div class="filter-card mb-4">
    <form method="GET" class="d-flex flex-wrap gap-2 align-items-end">
        <input type="hidden" name="tab" value="daily">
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
            <a href="?tab=daily&date_from=<?php echo date('Y-m-d'); ?>&date_to=<?php echo date('Y-m-d'); ?>"
               class="btn btn-outline-secondary rounded-pill">اليوم</a>
            <a href="?tab=daily&date_from=<?php echo date('Y-m-d', strtotime('-' . ((date('N') - 6 + 7) % 7) . ' days')); ?>&date_to=<?php echo date('Y-m-d'); ?>"
               class="btn btn-outline-secondary rounded-pill">هذا الأسبوع</a>
            <a href="?tab=daily&date_from=<?php echo date('Y-m-01'); ?>&date_to=<?php echo date('Y-m-d'); ?>"
               class="btn btn-outline-secondary rounded-pill">هذا الشهر</a>
        </div>
    </form>
</div>

<!-- بطاقات الملخص -->
<div class="stats-grid mb-4">
    <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-cash-stack text-success"></i></div>
        <div class="stat-value"><?php echo $currency_symbol . ' ' . number_format($total_received_usd, 2); ?></div>
        <div class="stat-label">إجمالي المقبوضات</div>
        <div class="small text-muted"><?php echo $total_receipts; ?> سند قبض</div>
    </div>
    <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-people text-primary"></i></div>
        <div class="stat-value"><?php echo count($doctor_revenues); ?></div>
        <div class="stat-label">عدد الاطباء المستفيدين</div>
    </div>
    <div class="stat-card">
        <div class="stat-icon"><i class="bi bi-cash-coin text-warning"></i></div>
        <div class="stat-value"><?php echo $currency_symbol . ' ' . number_format($total_commission, 2); ?></div>
        <div class="stat-label">عمولات مستحقة</div>
    </div>
</div>

<!-- تفصيل حسب طريقة الدفع -->
<div class="card mb-4">
    <div class="card-header bg-white">
        <h5 class="mb-0"><i class="bi bi-credit-card me-2"></i> المقبوضات حسب طريقة الدفع</h5>
    </div>
    <div class="card-body p-0">
        <?php if (empty($by_method)): ?>
            <div class="empty-state py-4">
                <i class="bi bi-inbox"></i>
                <p class="text-muted mb-0">لا توجد مقبوضات في الفترة المحددة</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>طريقة الدفع</th>
                            <th class="text-center">عدد السندات</th>
                            <th class="text-end">المبلغ (USD)</th>
                            <th class="text-end">النسبة</th>
                            <th style="width:30%">الرسم</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($by_method as $m):
                            $pct = $total_received_usd > 0 ? ($m['total_usd'] / $total_received_usd * 100) : 0;
                        ?>
                        <tr>
                            <td><strong><?php echo htmlspecialchars($m['method_label']); ?></strong></td>
                            <td class="text-center"><?php echo number_format($m['cnt']); ?></td>
                            <td class="text-end"><?php echo number_format($m['total_usd'], 2); ?> <?php echo $currency_symbol; ?></td>
                            <td class="text-end"><?php echo number_format($pct, 1); ?>%</td>
                            <td>
                                <div class="progress" style="height:20px;">
                                    <div class="progress-bar bg-success" role="progressbar"
                                         style="width: <?php echo $pct; ?>%"
                                         aria-valuenow="<?php echo $pct; ?>" aria-valuemin="0" aria-valuemax="100">
                                    </div>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot class="table-light">
                        <tr>
                            <th>الإجمالي</th>
                            <th class="text-center"><?php echo number_format($total_receipts); ?></th>
                            <th class="text-end"><?php echo number_format($total_received_usd, 2); ?> <?php echo $currency_symbol; ?></th>
                            <th class="text-end">100%</th>
                            <th></th>
                        </tr>
                    </tfoot>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<!-- إيرادات الأطباء -->
<div class="card">
    <div class="card-header bg-white">
        <h5 class="mb-0"><i class="bi bi-person-badge me-2"></i> إيرادات الأطباء والعمولات</h5>
    </div>
    <div class="card-body p-0">
        <?php if (empty($doctor_revenues)): ?>
            <div class="empty-state py-4">
                <i class="bi bi-inbox"></i>
                <p class="text-muted mb-0">لا توجد إيرادات أطباء في الفترة المحددة</p>
            </div>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>الطبيب</th>
                            <th class="text-center">عدد الفواتير</th>
                            <th class="text-end">إجمالي الفواتير</th>
                            <th class="text-end">المتحصّل</th>
                            <th class="text-center">نسبة العمولة</th>
                            <th class="text-end">العمولة المستحقة</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($doctor_revenues as $doc): ?>
                        <tr>
                            <td><strong><?php echo htmlspecialchars($doc['doctor_name']); ?></strong></td>
                            <td class="text-center"><?php echo number_format($doc['invoice_count']); ?></td>
                            <td class="text-end"><?php echo number_format($doc['total_invoiced'], 2); ?> <?php echo $currency_symbol; ?></td>
                            <td class="text-end text-success fw-bold"><?php echo number_format($doc['total_collected'], 2); ?> <?php echo $currency_symbol; ?></td>
                            <td class="text-center"><?php echo (int)$doc['commission_rate']; ?>%</td>
                            <td class="text-end text-success fw-bold"><?php echo number_format($doc['commission_amount'], 2); ?> <?php echo $currency_symbol; ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot class="table-light">
                        <tr>
                            <th>الإجمالي</th>
                            <th class="text-center"><?php echo number_format(array_sum(array_column($doctor_revenues, 'invoice_count'))); ?></th>
                            <th class="text-end"><?php echo number_format(array_sum(array_column($doctor_revenues, 'total_invoiced')), 2); ?> <?php echo $currency_symbol; ?></th>
                            <th class="text-end"><?php echo number_format(array_sum(array_column($doctor_revenues, 'total_collected')), 2); ?> <?php echo $currency_symbol; ?></th>
                            <th></th>
                            <th class="text-end"><?php echo number_format($total_commission, 2); ?> <?php echo $currency_symbol; ?></th>
                        </tr>
                    </tfoot>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>
