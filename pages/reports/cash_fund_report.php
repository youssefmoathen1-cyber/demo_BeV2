<?php
require_once '../../config/config.php';

checkPermission('financial_report', 'allow_view');

// ==================== معاملات الفلتر ====================
$tab = $_GET['tab'] ?? 'fund';
$period = $_GET['period'] ?? 'month';
$date_from = $_GET['date_from'] ?? date('Y-m-01');
$date_to = $_GET['date_to'] ?? date('Y-m-d');

switch ($period) {
    case 'today':    $date_from = date('Y-m-d'); $date_to = date('Y-m-d'); break;
    case 'yesterday': $date_from = date('Y-m-d', strtotime('-1 day')); $date_to = $date_from; break;
    case 'week':     $date_from = date('Y-m-d', strtotime('-' . ((date('N') - 6 + 7) % 7) . ' days')); $date_to = date('Y-m-d'); break;
    case 'month':    $date_from = date('Y-m-01'); $date_to = date('Y-m-t'); break;
    case 'previous_month':
        $pm = date('m') - 1; $py = date('Y');
        if ($pm < 1) { $pm = 12; $py--; }
        $date_from = date('Y-m-01', strtotime("{$py}-{$pm}-01"));
        $date_to = date('Y-m-t', strtotime("{$py}-{$pm}-01"));
        break;
}

// ==================== جلب العملات وطرق الدفع ====================
$currency_map = [];
try { $cur = $pdo->query("SELECT currency_code FROM currencies WHERE is_active=1"); while($c = $cur->fetch(PDO::FETCH_ASSOC)) $currency_map[$c['currency_code']] = $c['currency_code']; } catch(Exception $e) {
    logException('cash_fund_report:loadCurrencies', $e);
}
$currency_map['USD'] = 'USD';

$method_map = [];
try { $pm = $pdo->query("SELECT id, method_name_ar, method_icon, method_color FROM payment_methods"); while($m = $pm->fetch(PDO::FETCH_ASSOC)) $method_map[$m['id']] = $m; } catch(Exception $e) {
    logException('cash_fund_report:loadPaymentMethods', $e);
}

// استبعاد سندات استهلاك الرصيد المقدم (تطبيق دفعة تحت الحساب على فاتورة)
// حتى لا تُحتسب النقدية مرتين: مرة عند استلام الدفعة (ADVANCE) ومرة عند استهلاكها (PAYMENT)
$exclCreditAlias = "AND r.id NOT IN (SELECT receivable_id FROM patient_credit_consumptions WHERE receivable_id IS NOT NULL)";
$exclCreditPlain = "AND id NOT IN (SELECT receivable_id FROM patient_credit_consumptions WHERE receivable_id IS NOT NULL)";

// تبديل التواريخ المعكوسة تلقائياً
if ($date_from > $date_to) { [$date_from, $date_to] = [$date_to, $date_from]; }

// ==================== بيانات تبويب اليومية (إيرادات ومصروفات كل يوم) ====================
$daily_rows = [];
$daily_grand_rev = 0; $daily_grand_exp = 0;
if ($tab === 'daily') {
    try {
        $stmt = $pdo->prepare("
            SELECT d.day,
                   COALESCE(rev.total, 0) AS revenue,
                   COALESCE(rev.cnt, 0) AS rev_cnt,
                   COALESCE(exp.total, 0) AS expenses,
                   COALESCE(exp.cnt, 0) AS exp_cnt
            FROM (
                SELECT DISTINCT DATE(payment_date) AS day FROM receivables
                WHERE status='COMPLETED' AND deleted_at IS NULL
                  AND DATE(payment_date) BETWEEN ? AND ?
                UNION
                SELECT DISTINCT DATE(expense_date) FROM operating_expenses
                WHERE deleted_at IS NULL AND approval_status='APPROVED'
                  AND DATE(expense_date) BETWEEN ? AND ?
            ) d
            LEFT JOIN (
                SELECT DATE(payment_date) AS day, COALESCE(SUM(amount_in_usd),0) AS total, COUNT(*) AS cnt
                FROM receivables
                WHERE status='COMPLETED' AND deleted_at IS NULL
                  AND transaction_type IN ('PAYMENT','ADVANCE')
                  AND DATE(payment_date) BETWEEN ? AND ?
                  $exclCreditPlain
                GROUP BY DATE(payment_date)
            ) rev ON rev.day = d.day
            LEFT JOIN (
                SELECT DATE(expense_date) AS day, COALESCE(SUM(amount_in_base_currency),0) AS total, COUNT(*) AS cnt
                FROM operating_expenses
                WHERE deleted_at IS NULL AND approval_status='APPROVED'
                  AND DATE(expense_date) BETWEEN ? AND ?
                GROUP BY DATE(expense_date)
            ) exp ON exp.day = d.day
            ORDER BY d.day ASC
        ");
        $stmt->execute([$date_from,$date_to,$date_from,$date_to,$date_from,$date_to,$date_from,$date_to]);
        $daily_rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($daily_rows as $d) {
            $daily_grand_rev += (float)$d['revenue'];
            $daily_grand_exp += (float)$d['expenses'];
        }
    } catch(Exception $e) { error_log('daily tab: '.$e->getMessage()); $daily_rows = []; }
}

// ==================== بيانات تبويب الصندوق ====================
$fund_rows = [];
$fund_total_payments = 0;
$fund_total_exchanges = 0;
if ($tab === 'fund') {
    try {
        $stmt = $pdo->prepare("
            SELECT r.id, r.receipt_number, r.payment_date, r.amount_paid, r.paid_currency,
                   r.exchange_rate, r.amount_in_usd, r.transaction_type, r.method_id, r.notes,
                   r.target_currency, p.first_name, p.last_name, p.patient_number
            FROM receivables r
            LEFT JOIN patients p ON r.patient_id = p.id
            WHERE r.status = 'COMPLETED'
              AND r.deleted_at IS NULL
              AND DATE(r.payment_date) BETWEEN ? AND ?
              $exclCreditAlias
            ORDER BY r.payment_date ASC, r.id ASC
        ");
        $stmt->execute([$date_from, $date_to]);
        $fund_rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $sumStmt = $pdo->prepare("
            SELECT transaction_type, COALESCE(SUM(ABS(amount_in_usd)),0) as total
            FROM receivables
            WHERE status='COMPLETED' AND deleted_at IS NULL
              AND DATE(payment_date) BETWEEN ? AND ?
              $exclCreditPlain
              AND id NOT IN (SELECT reversal_receipt_id FROM patient_credit_consumptions WHERE reversal_receipt_id IS NOT NULL)
            GROUP BY transaction_type
        ");
        $sumStmt->execute([$date_from, $date_to]);
        foreach ($sumStmt->fetchAll(PDO::FETCH_ASSOC) as $s) {
            if (in_array($s['transaction_type'], ['PAYMENT','ADVANCE'], true)) $fund_total_payments = (float)$s['total'];
            else $fund_total_exchanges = (float)$s['total'];
        }
    } catch(Exception $e) { $fund_rows = []; }
}

// ==================== بيانات تبويب طرق الدفع (حسب طريقة الدفع + العملة) ====================
$method_currency_rows = [];
$method_grand_pay = 0;
$method_grand_exch = 0;
$method_total_combos = 0;
if ($tab === 'methods') {
    try {
        $stmt = $pdo->prepare("
            SELECT r.method_id, r.paid_currency,
                   r.transaction_type,
                   COUNT(*) as cnt,
                   COALESCE(SUM(r.amount_paid),0) as total_paid,
                   COALESCE(SUM(r.amount_in_usd),0) as total_usd
            FROM receivables r
            WHERE r.status='COMPLETED' AND r.deleted_at IS NULL
              AND DATE(r.payment_date) BETWEEN ? AND ?
              $exclCreditAlias
            GROUP BY r.method_id, r.paid_currency, r.transaction_type
            ORDER BY r.method_id, r.paid_currency, r.transaction_type
        ");
        $stmt->execute([$date_from, $date_to]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        // تجميع: method_id → paid_currency → {pay_cnt, pay_total, exch_cnt, exch_total}
        foreach ($rows as $r) {
            $mid = $r['method_id'];
            $cur = $r['paid_currency'] ?: 'USD';
            if (!isset($method_currency_rows[$mid])) $method_currency_rows[$mid] = [];
            if (!isset($method_currency_rows[$mid][$cur])) $method_currency_rows[$mid][$cur] = ['pay_cnt'=>0,'pay_paid'=>0.0,'pay_total'=>0.0,'exch_cnt'=>0,'exch_paid'=>0.0,'exch_total'=>0.0];
            if (in_array($r['transaction_type'], ['PAYMENT','ADVANCE'], true)) {
                $method_currency_rows[$mid][$cur]['pay_cnt'] += (int)$r['cnt'];
                $method_currency_rows[$mid][$cur]['pay_paid'] += (float)$r['total_paid'];
                $method_currency_rows[$mid][$cur]['pay_total'] += (float)$r['total_usd'];
                $method_grand_pay += (float)$r['total_usd'];
            } else {
                $method_currency_rows[$mid][$cur]['exch_cnt'] += (int)$r['cnt'];
                $method_currency_rows[$mid][$cur]['exch_paid'] += (float)$r['total_paid'];
                $method_currency_rows[$mid][$cur]['exch_total'] += (float)$r['total_usd'];
                $method_grand_exch += (float)$r['total_usd'];
            }
            $method_total_combos++;
        }
    } catch(Exception $e) { $method_currency_rows = []; }
}

// ==================== بيانات تبويب المدفوعات المقدمة (تحت الحساب) لكل مريض ====================
$adv_summary = [];        // ملخص لكل مريض
$adv_credits = [];        // patient_id => [حركات الدفعات المقدمة]
$adv_consumptions = [];   // patient_credit_id => [حركات الاستهلاك]
$adv_grand_total = 0;
$adv_grand_remaining = 0;
if ($tab === 'advances') {
    try {
        // ملخص لكل مريض
        $stmt = $pdo->prepare("
            SELECT pc.patient_id,
                   CONCAT(p.first_name,' ',IFNULL(p.father_name,''),' ',p.last_name) AS patient_name,
                   p.patient_number,
                   COUNT(*) AS credit_count,
                   COALESCE(SUM(pc.credit_usd),0) AS total_credit,
                   COALESCE(SUM(pc.remaining_usd),0) AS total_remaining
            FROM patient_credits pc
            JOIN patients p ON pc.patient_id = p.id
            WHERE pc.deleted_at IS NULL AND pc.status <> 'CANCELLED'
            GROUP BY pc.patient_id, patient_name, p.patient_number
            HAVING total_credit > 0
            ORDER BY total_remaining DESC, patient_name ASC
        ");
        $stmt->execute();
        $adv_summary = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($adv_summary as $s) {
            $adv_grand_total += (float)$s['total_credit'];
            $adv_grand_remaining += (float)$s['total_remaining'];
        }

        // تفاصيل الدفعات المقدمة
        $stmt = $pdo->prepare("
            SELECT pc.id, pc.patient_id, pc.credit_usd, pc.remaining_usd, pc.original_currency,
                   pc.original_amount, pc.original_rate, pc.status, pc.created_at,
                   pc.source_receipt_id, r.receipt_number
            FROM patient_credits pc
            LEFT JOIN receivables r ON pc.source_receipt_id = r.id
            WHERE pc.deleted_at IS NULL AND pc.status <> 'CANCELLED'
            ORDER BY pc.patient_id, pc.created_at ASC, pc.id ASC
        ");
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $adv_credits[$c['patient_id']][] = $c;
        }

        // تفاصيل الاستهلاك
        $stmt = $pdo->prepare("
            SELECT c.patient_credit_id, c.patient_id, c.amount_usd, c.created_at,
                   c.invoice_id, i.invoice_number, c.receivable_id, r.receipt_number
            FROM patient_credit_consumptions c
            LEFT JOIN invoices i ON c.invoice_id = i.id
            LEFT JOIN receivables r ON c.receivable_id = r.id
            ORDER BY c.created_at ASC, c.id ASC
        ");
        $stmt->execute();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $cc) {
            $adv_consumptions[$cc['patient_credit_id']][] = $cc;
        }
    } catch(Exception $e) { $adv_summary = []; }
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>تقارير الصندوق | <?php echo safeHtml($clinic_info['name_ar'] ?? 'ClinicFlow'); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.rtl.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@300;400;500;700&display=swap" rel="stylesheet">
    <style>
        body { font-family: 'Tajawal', sans-serif; background:#f8f9fa; }
        .stat-card { border-radius:12px; border:none; box-shadow:0 2px 8px rgba(0,0,0,.06); transition:.2s; }
        .stat-card:hover { box-shadow:0 4px 16px rgba(0,0,0,.1); }
        .stat-card .stat-icon { font-size:1.8rem; opacity:.15; position:absolute; left:16px; top:12px; }
        .stat-card .stat-value { font-size:1.6rem; font-weight:700; }
        .stat-card .stat-label { font-size:.85rem; opacity:.75; }
        .table-receipt { font-size:.88rem; }
        .table-receipt th { background:#e9ecef; font-weight:600; white-space:nowrap; }
        .running-balance { font-weight:600; direction:ltr; display:inline-block; text-align:right; }
        .badge-pay { background:#d1e7dd; color:#0f5132; }
        .badge-exch { background:#f8d7da; color:#842029; }
        .filter-section { background:#fff; border-radius:12px; padding:1.25rem; box-shadow:0 1px 4px rgba(0,0,0,.05); margin-bottom:1.25rem; }
        .fund-total-row { font-weight:700; background:#f1f3f5; }
        .fund-total-row td { border-top:3px solid #adb5bd; }
        .summary-table td:first-child { font-weight:600; }
        .no-print {  }
        @media print {
            .no-print { display:none !important; }
            .stat-card { box-shadow:none; border:1px solid #dee2e6; }
            .filter-section { box-shadow:none; border:1px solid #dee2e6; }
        }
    </style>
</head>
<body>
<?php include '../../includes/header.php'; ?>

<div class="container-fluid py-4 px-3 px-md-4">

    <!-- عنوان الصفحة -->
    <div class="d-flex justify-content-between align-items-center mb-3 no-print">
        <h4 class="mb-0"><i class="fas fa-cash-register me-2 text-success"></i>تقارير الصندوق</h4>
        <button class="btn btn-outline-secondary btn-sm" onclick="window.print()"><i class="fas fa-print me-1"></i>طباعة</button>
    </div>

    <!-- الفلتر -->
    <div class="filter-section no-print">
        <form method="GET" class="row g-2 align-items-end">
            <div class="col-md-2">
                <label class="form-label small">من تاريخ</label>
                <input type="date" name="date_from" class="form-control form-control-sm" value="<?php echo $date_from; ?>">
            </div>
            <div class="col-md-2">
                <label class="form-label small">إلى تاريخ</label>
                <input type="date" name="date_to" class="form-control form-control-sm" value="<?php echo $date_to; ?>">
            </div>
            <div class="col-md-4">
                <label class="form-label small">فترة سريعة</label>
                <div class="btn-group btn-group-sm w-100" role="group">
                    <a href="?tab=<?php echo $tab; ?>&period=today" class="btn btn-outline-primary <?php echo $period==='today'?'active':''; ?>">اليوم</a>
                    <a href="?tab=<?php echo $tab; ?>&period=yesterday" class="btn btn-outline-primary <?php echo $period==='yesterday'?'active':''; ?>">أمس</a>
                    <a href="?tab=<?php echo $tab; ?>&period=week" class="btn btn-outline-primary <?php echo $period==='week'?'active':''; ?>">الأسبوع</a>
                    <a href="?tab=<?php echo $tab; ?>&period=month" class="btn btn-outline-primary <?php echo $period==='month'?'active':''; ?>">الشهر</a>
                    <a href="?tab=<?php echo $tab; ?>&period=previous_month" class="btn btn-outline-primary <?php echo $period==='previous_month'?'active':''; ?>">الشهر السابق</a>
                    <a href="?tab=<?php echo $tab; ?>&date_from=<?php echo date('Y-m-01'); ?>&date_to=<?php echo date('Y-m-d'); ?>" class="btn btn-outline-primary <?php echo $period==='custom'?'active':''; ?>">مخصص</a>
                </div>
            </div>
            <div class="col-md-2 d-flex align-items-end gap-1">
                <input type="hidden" name="tab" value="<?php echo $tab; ?>">
                <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-search me-1"></i>عرض</button>
            </div>
         </form>
     </div>

     <div class="filter-info mb-3">
         <i class="bi bi-info-circle me-2"></i>
         <strong>الفترة الحالية:</strong> <?php echo formatDateAr($date_from); ?> - <?php echo formatDateAr($date_to); ?>
         <strong>| تاريخ العمل:</strong> <?php echo formatDateAr($date_from); ?> - <?php echo formatDateAr($date_to); ?>
     </div>

     <!-- تبويبات -->
    <ul class="nav nav-tabs no-print mb-3">
        <li class="nav-item">
            <a class="nav-link <?php echo $tab==='fund'?'active':''; ?>" href="?tab=fund&date_from=<?php echo $date_from; ?>&date_to=<?php echo $date_to; ?>">
                <i class="fas fa-list me-1"></i>كشف بموجودات الصندوق
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?php echo $tab==='methods'?'active':''; ?>" href="?tab=methods&date_from=<?php echo $date_from; ?>&date_to=<?php echo $date_to; ?>">
                <i class="fas fa-credit-card me-1"></i>الإيرادات والتَّصريف حسب طريقة الدفع
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?php echo $tab==='advances'?'active':''; ?>" href="?tab=advances&date_from=<?php echo $date_from; ?>&date_to=<?php echo $date_to; ?>">
                <i class="fas fa-hand-holding-usd me-1"></i>المدفوعات المقدمة لكل مريض
            </a>
        </li>
        <li class="nav-item">
            <a class="nav-link <?php echo $tab==='daily'?'active':''; ?>" href="?tab=daily&date_from=<?php echo $date_from; ?>&date_to=<?php echo $date_to; ?>">
                <i class="fas fa-calendar-day me-1"></i>اليومية (إيرادات ومصروفات)
            </a>
        </li>
    </ul>

<?php if ($tab === 'fund'): ?>
    <!-- ====================== تبويب 1: كشف بموجودات الصندوق ====================== -->
    <?php
        // تجميع صافي النقدية من بيانات الإيصالات
        $fund_method_currency = [];
        foreach ($fund_rows as $row) {
            $mid = (int)$row['method_id'];
            $cur = $row['paid_currency'] ?: 'USD';
            $isPay = in_array($row['transaction_type'], ['PAYMENT','ADVANCE'], true);
            $amt = (float)$row['amount_paid'];
            $usd = (float)$row['amount_in_usd'];
            if (!isset($fund_method_currency[$mid])) $fund_method_currency[$mid] = [];
            if (!isset($fund_method_currency[$mid][$cur])) $fund_method_currency[$mid][$cur] = ['pay_cnt'=>0,'pay_paid'=>0.0,'pay_total'=>0.0,'exch_cnt'=>0,'exch_paid'=>0.0,'exch_total'=>0.0];
            if ($isPay) {
                $fund_method_currency[$mid][$cur]['pay_cnt']++;
                $fund_method_currency[$mid][$cur]['pay_paid'] += $amt;
                $fund_method_currency[$mid][$cur]['pay_total'] += $usd;
            } else {
                $fund_method_currency[$mid][$cur]['exch_cnt']++;
                $fund_method_currency[$mid][$cur]['exch_paid'] += $amt;
                $fund_method_currency[$mid][$cur]['exch_total'] += $usd;
            }
        }
    ?>
    <!-- ====================== صافي النقدية لكل طريقة دفع / عملة ====================== -->
    <?php if (count($fund_method_currency) > 0): ?>
    <div class="mb-4" id="netCashSectionFund">
        <div class="d-flex align-items-center gap-2 mb-3">
            <i class="fas fa-coins fs-4 text-success"></i>
            <h5 class="mb-0 fw-bold">صافي النقدية (حسب المقبوض والتصريف)</h5>
        </div>
        <?php foreach ($fund_method_currency as $mid => $currencies):
            $fm = $method_map[$mid] ?? [];
            $mn = htmlspecialchars($fm['method_name_ar'] ?? '—');
        ?>
        <div class="card stat-card mb-3">
            <div class="card-body">
                <h6 class="fw-bold mb-3" style="color:<?php echo $fm['method_color'] ?? '#28a745'; ?>;">
                    <i class="<?php echo $fm['method_icon'] ?? 'bi-cash'; ?> ms-1"></i>
                    <?php echo $mn; ?>
                </h6>
                <div class="row g-2">
                    <?php foreach ($currencies as $cur => $d):
                        $net = $d['pay_paid'] - $d['exch_paid'];
                        $netUsd = $d['pay_total'] - $d['exch_total'];
                    ?>
                    <div class="col-md-4 col-sm-6">
                        <div class="p-3 rounded-3 border" style="background:#f8fbff;">
                            <div class="small text-muted mb-1"><?php echo htmlspecialchars($cur); ?></div>
                            <div class="fw-bold fs-5 <?php echo $net<0?'text-danger':'text-success'; ?>">
                                <?php echo number_format(abs($net), 2); ?>
                                <small><?php echo htmlspecialchars($cur); ?></small>
                            </div>
                            <div class="small text-muted mt-1">
                                مقبوض: <?php echo number_format($d['pay_paid'], 2); ?> |
                                صرف: <?php echo number_format($d['exch_paid'], 2); ?> |
                                صافي USD: <?php echo number_format($netUsd, 2); ?>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if (count($fund_rows) > 0): ?>
    <div class="table-responsive">
        <table class="table table-bordered table-receipt mb-0" style="min-width:900px;">
            <thead>
                <tr>
                    <th>#</th>
                    <th>رقم الإيصال</th>
                    <th>التاريخ</th>
                    <th>المريض</th>
                    <th>النوع</th>
                    <th>طريقة الدفع</th>
                    <th>العملة</th>
                    <th style="text-align:right;">المبلغ</th>
                    <th style="text-align:right;">سعر الصرف</th>
                    <th style="text-align:right;">المعادل USD</th>
                    <th style="text-align:right;">الرصيد التراكمي</th>
                    <th>بيان</th>
                </tr>
            </thead>
            <tbody>
                <?php $running = 0; $i = 0; ?>
                <?php foreach ($fund_rows as $row): 
                    $i++;
            $isPay = in_array($row['transaction_type'], ['PAYMENT','ADVANCE'], true);
                    $usdVal = (float)$row['amount_in_usd'];
                    $signVal = $isPay ? $usdVal : -$usdVal;
                    $running += $signVal;
                    $patientName = trim(($row['first_name']??'') . ' ' . ($row['last_name']??''));
                ?>
                <tr>
                    <td><?php echo $i; ?></td>
                    <td><a href="../receivables/view.php?id=<?php echo $row['id']; ?>" target="_blank"><?php echo htmlspecialchars($row['receipt_number']); ?></a></td>
                    <td><?php echo $row['payment_date']; ?></td>
                    <td><?php echo htmlspecialchars($patientName ?: '—'); ?></td>
                    <td><span class="badge <?php echo $isPay?'badge-pay':'badge-exch'; ?>"><?php echo $row['transaction_type']==='ADVANCE'?'دفعة مقدمة':($isPay?'إيراد':'صرف'); ?></span></td>
                    <td><?php echo htmlspecialchars(($method_map[$row['method_id']] ?? [])['method_name_ar'] ?? '—'); ?></td>
                    <td><span class="badge bg-secondary"><?php echo htmlspecialchars($row['paid_currency']); ?></span></td>
                    <td style="text-align:right; direction:ltr;"><?php echo number_format((float)$row['amount_paid'], 2); ?></td>
                    <td style="text-align:right; direction:ltr;"><?php echo number_format((float)$row['exchange_rate'], 4); ?></td>
                    <td style="text-align:right; direction:ltr;"><?php echo number_format($usdVal, 2); ?></td>
                    <td style="text-align:right; direction:ltr;"><?php echo number_format($running, 2); ?></td>
                    <td><small><?php echo htmlspecialchars($row['notes'] ?? ''); ?></small></td>
                </tr>
                <?php endforeach; ?>
                <!-- سطر الإجماليات -->
                <tr class="fund-total-row">
                    <td colspan="7" class="text-center">الإجمالي</td>
                    <td style="text-align:right; direction:ltr;">—</td>
                    <td style="text-align:right; direction:ltr;">—</td>
                    <td style="text-align:right; direction:ltr; font-weight:700;"><?php echo number_format($fund_total_payments - $fund_total_exchanges, 2); ?></td>
                    <td style="text-align:right; direction:ltr; font-weight:700;"><?php echo number_format($running, 2); ?></td>
                    <td></td>
                </tr>
            </tbody>
        </table>
    </div>
    <?php else: ?>
    <div class="alert alert-info">لا توجد إيصالات في هذه الفترة.</div>
    <?php endif; ?>

<?php elseif ($tab === 'methods'): ?>
    <!-- ====================== تبويب 2: الإيرادات والتَّصريف حسب طريقة الدفع ====================== -->
    <div class="d-flex justify-content-between align-items-center mb-2 no-print">
        <span></span>
        <button class="btn btn-outline-success btn-sm" onclick="printMethodsLandscape()">
            <i class="fas fa-print me-1"></i>طباعة عرضية
        </button>
    </div>
    <?php if (count($method_currency_rows) > 0): ?>
    <!-- ====================== صافي النقدية لكل طريقة دفع / عملة ====================== -->
    <div class="mb-4" id="netCashSection">
        <div class="d-flex align-items-center gap-2 mb-3">
            <i class="fas fa-coins fs-4 text-success"></i>
            <h5 class="mb-0 fw-bold">صافي النقدية (حسب المقبوض والتصريف)</h5>
        </div>
        <?php foreach ($method_currency_rows as $mid => $currencies):
            $mm = $method_map[$mid] ?? [];
            $methodName = htmlspecialchars($mm['method_name_ar'] ?? '—');
        ?>
        <div class="card stat-card mb-3">
            <div class="card-body">
                <h6 class="fw-bold mb-3" style="color:<?php echo $mm['method_color'] ?? '#28a745'; ?>;">
                    <i class="<?php echo $mm['method_icon'] ?? 'bi-cash'; ?> ms-1"></i>
                    <?php echo $methodName; ?>
                </h6>
                <div class="row g-2">
                    <?php foreach ($currencies as $cur => $d):
                        $net = $d['pay_paid'] - $d['exch_paid'];
                        $netUsd = $d['pay_total'] - $d['exch_total'];
                    ?>
                    <div class="col-md-4 col-sm-6">
                        <div class="p-3 rounded-3 border" style="background:#f8fbff;">
                            <div class="small text-muted mb-1"><?php echo htmlspecialchars($cur); ?></div>
                            <div class="fw-bold fs-5 <?php echo $net<0?'text-danger':'text-success'; ?>">
                                <?php echo number_format(abs($net), 2); ?>
                                <small><?php echo htmlspecialchars($cur); ?></small>
                            </div>
                            <div class="small text-muted mt-1">
                                مقبوض: <?php echo number_format($d['pay_paid'], 2); ?> |
                                صرف: <?php echo number_format($d['exch_paid'], 2); ?> |
                                صافي USD: <?php echo number_format($netUsd, 2); ?>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <div class="table-responsive">
        <table class="table table-bordered table-receipt" style="min-width:1050px;">
            <thead>
                <tr>
                    <th>طريقة الدفع</th>
                    <th>العملة</th>
                    <th class="text-center">عدد الإيرادات</th>
                    <th style="text-align:right;">الإيراد بالعملة</th>
                    <th style="text-align:right;">إجمالي الإيرادات (USD)</th>
                    <th class="text-center">عدد التَّصريف</th>
                    <th style="text-align:right;">إجمالي التَّصريف (USD)</th>
                    <th style="text-align:right;">إجمالي التَّصريف (بالعملة)</th>
                    <th style="text-align:right;">الصافي بالعملة</th>
                    <th style="text-align:right;">الصافي (USD)</th>
                </tr>
            </thead>
            <tbody>
                <?php $sumPay=0; $sumExch=0; $sumExchPaid=0; $curIdx=0; ?>
                <?php foreach ($method_currency_rows as $mid => $currencies):
                    $methodName = htmlspecialchars(($method_map[$mid] ?? [])['method_name_ar'] ?? '—');
                    $methodPaySum = 0; $methodExchSum = 0;
                    $methodPayPaid = 0; $methodExchPaid = 0;
                ?>
                    <?php foreach ($currencies as $cur => $d):
                        $curIdx++;
                        $netUsd = $d['pay_total'] - $d['exch_total'];
                        $netPaid = $d['pay_paid'] - $d['exch_paid'];
                        $methodPaySum += $d['pay_total']; $methodExchSum += $d['exch_total'];
                        $methodPayPaid += $d['pay_paid']; $methodExchPaid += $d['exch_paid'];
                        $sumPay += $d['pay_total']; $sumExch += $d['exch_total'];
                        $sumExchPaid += $d['exch_paid'];
                    ?>
                    <tr>
                        <td nowrap><strong><?php echo $methodName; ?></strong></td>
                        <td><span class="badge bg-secondary"><?php echo htmlspecialchars($cur); ?></span></td>
                        <td class="text-center"><?php echo $d['pay_cnt']; ?></td>
                        <td style="text-align:right; direction:ltr;"><?php echo number_format($d['pay_paid'], 2); ?></td>
                        <td style="text-align:right; direction:ltr;"><?php echo number_format($d['pay_total'], 2); ?></td>
                        <td class="text-center"><?php echo $d['exch_cnt']; ?></td>
                        <td style="text-align:right; direction:ltr;"><?php echo number_format($d['exch_total'], 2); ?></td>
                        <td style="text-align:right; direction:ltr;"><?php echo number_format($d['exch_paid'], 2); ?> <?php echo htmlspecialchars($cur); ?></td>
                        <td style="text-align:right; direction:ltr; <?php echo $netPaid<0?'color:#842029':'color:#0f5132'; ?>"><?php echo number_format(abs($netPaid), 2); ?> <?php echo htmlspecialchars($cur); ?></td>
                        <td style="text-align:right; direction:ltr; font-weight:700; <?php echo $netUsd<0?'color:#842029':'color:#0f5132'; ?>"><?php echo number_format($netUsd, 2); ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <!-- سطر إجمالي طريقة الدفع -->
                    <tr style="background:#f1f3f5;">
                        <td colspan="2" class="text-center" style="font-weight:600;">إجمالي <?php echo $methodName; ?></td>
                        <td class="text-center"><?php echo array_sum(array_column($currencies, 'pay_cnt')); ?></td>
                        <td style="text-align:right; direction:ltr; font-weight:600;">—</td>
                        <td style="text-align:right; direction:ltr; font-weight:600;"><?php echo number_format($methodPaySum, 2); ?></td>
                        <td class="text-center"><?php echo array_sum(array_column($currencies, 'exch_cnt')); ?></td>
                        <td style="text-align:right; direction:ltr; font-weight:600;"><?php echo number_format($methodExchSum, 2); ?></td>
                        <td style="text-align:right; direction:ltr; font-weight:600;">—</td>
                        <td style="text-align:right; direction:ltr; font-weight:600;">—</td>
                        <td style="text-align:right; direction:ltr; font-weight:700;"><?php echo number_format($methodPaySum - $methodExchSum, 2); ?></td>
                    </tr>
                <?php endforeach; ?>
                <!-- سطر الإجمالي الكلي -->
                <tr class="fund-total-row">
                    <td colspan="2" class="text-center" style="font-weight:700;">الإجمالي العام</td>
                    <td class="text-center"><?php
                        $totalPayCnt = 0; $totalExchCnt = 0;
                        foreach ($method_currency_rows as $currencies) {
                            foreach ($currencies as $d) {
                                $totalPayCnt += $d['pay_cnt'];
                                $totalExchCnt += $d['exch_cnt'];
                            }
                        }
                        echo $totalPayCnt;
                    ?></td>
                    <td style="text-align:right; direction:ltr; font-weight:700;">—</td>
                    <td style="text-align:right; direction:ltr; font-weight:700;"><?php echo number_format($sumPay, 2); ?></td>
                    <td class="text-center"><?php echo $totalExchCnt; ?></td>
                    <td style="text-align:right; direction:ltr; font-weight:700;"><?php echo number_format($sumExch, 2); ?></td>
                    <td style="text-align:right; direction:ltr; font-weight:700;">—</td>
                    <td style="text-align:right; direction:ltr; font-weight:700;">—</td>
                    <td style="text-align:right; direction:ltr; font-weight:700;"><?php echo number_format($sumPay - $sumExch, 2); ?></td>
                </tr>
            </tbody>
        </table>
    </div>
    <?php else: ?>
    <div class="alert alert-info">لا توجد بيانات في هذه الفترة.</div>
    <?php endif; ?>

<?php elseif ($tab === 'advances'): ?>
    <!-- ====================== تبويب 3: المدفوعات المقدمة (تحت الحساب) لكل مريض ====================== -->
    <div class="alert alert-secondary py-2 small no-print">
        <i class="fas fa-info-circle me-1"></i>
        هذا الكشف يعرض أرصدة الدفعات المقدمة الحالية لكل مريض (لقطة لحظية، غير مرتبط بفترة التاريخ).
    </div>

    <?php
        $adv_grand_consumed = $adv_grand_total - $adv_grand_remaining;
    ?>
    <!-- بطاقات الإجماليات -->
    <div class="row g-3 mb-4">
        <div class="col-md-4 col-6">
            <div class="card stat-card text-center position-relative">
                <div class="card-body">
                    <i class="fas fa-hand-holding-usd stat-icon text-primary"></i>
                    <div class="stat-value text-primary"><?php echo number_format($adv_grand_total, 2); ?></div>
                    <div class="stat-label">إجمالي المقدم (USD)</div>
                </div>
            </div>
        </div>
        <div class="col-md-4 col-6">
            <div class="card stat-card text-center position-relative">
                <div class="card-body">
                    <i class="fas fa-file-invoice-dollar stat-icon text-warning"></i>
                    <div class="stat-value text-warning"><?php echo number_format($adv_grand_consumed, 2); ?></div>
                    <div class="stat-label">المستهلك على الفواتير (USD)</div>
                </div>
            </div>
        </div>
        <div class="col-md-4 col-12">
            <div class="card stat-card text-center position-relative">
                <div class="card-body">
                    <i class="fas fa-wallet stat-icon text-success"></i>
                    <div class="stat-value text-success"><?php echo number_format($adv_grand_remaining, 2); ?></div>
                    <div class="stat-label">الرصيد المتبقي (USD)</div>
                </div>
            </div>
        </div>
    </div>

    <?php if (count($adv_summary) > 0): ?>
    <div class="table-responsive">
        <table class="table table-bordered table-receipt" style="min-width:900px;">
            <thead>
                <tr>
                    <th>#</th>
                    <th>المريض</th>
                    <th>رقم الملف</th>
                    <th class="text-center">عدد الدفعات</th>
                    <th style="text-align:right;">إجمالي المقدم (USD)</th>
                    <th style="text-align:right;">المستهلك (USD)</th>
                    <th style="text-align:right;">الرصيد المتبقي (USD)</th>
                    <th class="text-center no-print">التفاصيل</th>
                </tr>
            </thead>
            <tbody>
                <?php $ai = 0; foreach ($adv_summary as $s):
                    $ai++;
                    $pid = (int)$s['patient_id'];
                    $consumed = (float)$s['total_credit'] - (float)$s['total_remaining'];
                ?>
                <tr>
                    <td><?php echo $ai; ?></td>
                    <td><?php echo htmlspecialchars(trim($s['patient_name']) ?: '—'); ?></td>
                    <td><?php echo htmlspecialchars($s['patient_number'] ?? '—'); ?></td>
                    <td class="text-center"><?php echo (int)$s['credit_count']; ?></td>
                    <td style="text-align:right; direction:ltr;"><?php echo number_format((float)$s['total_credit'], 2); ?></td>
                    <td style="text-align:right; direction:ltr;"><?php echo number_format($consumed, 2); ?></td>
                    <td style="text-align:right; direction:ltr; font-weight:700; <?php echo ((float)$s['total_remaining'])>0.001?'color:#0f5132':'color:#6c757d'; ?>"><?php echo number_format((float)$s['total_remaining'], 2); ?></td>
                    <td class="text-center no-print">
                        <button class="btn btn-sm btn-outline-secondary py-0 px-2" type="button" data-bs-toggle="collapse" data-bs-target="#advDetail<?php echo $pid; ?>">
                            <i class="fas fa-chevron-down"></i>
                        </button>
                    </td>
                </tr>
                <tr class="collapse" id="advDetail<?php echo $pid; ?>">
                    <td colspan="8" style="background:#fbfcfe;">
                        <?php $credits = $adv_credits[$pid] ?? []; ?>
                        <?php if (count($credits) > 0): ?>
                        <table class="table table-sm mb-0" style="font-size:.82rem;">
                            <thead>
                                <tr>
                                    <th>تاريخ الدفعة</th>
                                    <th>سند القبض</th>
                                    <th style="text-align:right;">المبلغ الأصلي</th>
                                    <th style="text-align:right;">القيمة (USD)</th>
                                    <th style="text-align:right;">المتبقي (USD)</th>
                                    <th>الحالة</th>
                                    <th>الاستهلاك</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($credits as $c):
                                    $cons = $adv_consumptions[$c['id']] ?? [];
                                    $statusMap = ['ACTIVE'=>'نشط','PARTIAL'=>'مستهلك جزئياً','CONSUMED'=>'مستهلك بالكامل'];
                                ?>
                                <tr>
                                    <td><?php echo date('Y-m-d', strtotime($c['created_at'])); ?></td>
                                    <td>
                                        <?php if (!empty($c['source_receipt_id'])): ?>
                                        <a href="../receivables/view.php?id=<?php echo (int)$c['source_receipt_id']; ?>" target="_blank"><?php echo htmlspecialchars($c['receipt_number'] ?? '—'); ?></a>
                                        <?php else: ?>—<?php endif; ?>
                                    </td>
                                    <td style="text-align:right; direction:ltr;"><?php echo number_format((float)($c['original_amount'] ?? 0), 2) . ' ' . htmlspecialchars($c['original_currency'] ?? 'USD'); ?></td>
                                    <td style="text-align:right; direction:ltr;"><?php echo number_format((float)$c['credit_usd'], 2); ?></td>
                                    <td style="text-align:right; direction:ltr;"><?php echo number_format((float)$c['remaining_usd'], 2); ?></td>
                                    <td><span class="badge bg-light text-dark"><?php echo $statusMap[$c['status']] ?? htmlspecialchars($c['status']); ?></span></td>
                                    <td>
                                        <?php if (count($cons) > 0): ?>
                                            <?php foreach ($cons as $cc): ?>
                                            <div class="small">
                                                <?php echo date('Y-m-d', strtotime($cc['created_at'])); ?> —
                                                <?php echo number_format((float)$cc['amount_usd'], 2); ?> USD
                                                <?php if (!empty($cc['invoice_number'])): ?>
                                                → فاتورة <a href="../invoices/view_invoice.php?id=<?php echo (int)$cc['invoice_id']; ?>" target="_blank"><?php echo htmlspecialchars($cc['invoice_number']); ?></a>
                                                <?php endif; ?>
                                            </div>
                                            <?php endforeach; ?>
                                        <?php else: ?>
                                            <span class="text-muted small">لا يوجد</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                        <?php else: ?>
                        <span class="text-muted small">لا توجد تفاصيل.</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                <tr class="fund-total-row">
                    <td colspan="4" class="text-center">الإجمالي العام</td>
                    <td style="text-align:right; direction:ltr; font-weight:700;"><?php echo number_format($adv_grand_total, 2); ?></td>
                    <td style="text-align:right; direction:ltr; font-weight:700;"><?php echo number_format($adv_grand_consumed, 2); ?></td>
                    <td style="text-align:right; direction:ltr; font-weight:700;"><?php echo number_format($adv_grand_remaining, 2); ?></td>
                    <td class="no-print"></td>
                </tr>
            </tbody>
        </table>
    </div>
    <?php else: ?>
    <div class="alert alert-info">لا توجد مدفوعات مقدمة مسجّلة.</div>
    <?php endif; ?>

<?php endif; ?>

<?php if ($tab === 'daily'): ?>
<!-- ====================== تبويب 4: اليومية (إيرادات ومصروفات كل يوم) ====================== -->
<style>
.oe-daily-tbl{width:100%;border-collapse:collapse;font-size:.85rem}
.oe-daily-tbl th{background:#e9ecef;padding:.55rem .7rem;text-align:right;font-weight:600;white-space:nowrap}
.oe-daily-tbl td{padding:.45rem .7rem;border-bottom:1px solid #dee2e6}
.oe-daily-tbl td.num{text-align:right;font-variant-numeric:tabular-nums;direction:ltr}
.oe-daily-tbl tfoot td{font-weight:700;background:#f1f3f5;border-top:3px solid #adb5bd;padding:.6rem}
.oe-daily-tbl tr:hover td{background:#f8fbff}
.d-net-pos{color:#198754;font-weight:700}
.d-net-neg{color:#dc3545;font-weight:700}
</style>

<div class="row g-3 mb-4">
    <div class="col-md-4"><div class="card stat-card text-center position-relative"><div class="card-body">
        <i class="fas fa-arrow-down stat-icon text-success"></i>
        <div class="stat-value text-success"><?php echo number_format($daily_grand_rev, 2); ?></div>
        <div class="stat-label">إجمالي الإيرادات (USD)</div>
    </div></div></div>
    <div class="col-md-4"><div class="card stat-card text-center position-relative"><div class="card-body">
        <i class="fas fa-arrow-up stat-icon text-danger"></i>
        <div class="stat-value text-danger"><?php echo number_format($daily_grand_exp, 2); ?></div>
        <div class="stat-label">إجمالي المصروفات (USD)</div>
    </div></div></div>
    <div class="col-md-4"><div class="card stat-card text-center position-relative"><div class="card-body">
        <i class="fas fa-balance-scale stat-icon <?= ($daily_grand_rev-$daily_grand_exp)>=0?'text-success':'text-danger' ?>"></i>
        <div class="stat-value <?= ($daily_grand_rev-$daily_grand_exp)>=0?'text-success':'text-danger' ?>"><?php echo number_format($daily_grand_rev-$daily_grand_exp, 2); ?></div>
        <div class="stat-label">صافي الفترة (USD)</div>
    </div></div></div>
</div>

<?php if (!empty($daily_rows)): ?>
<div class="table-responsive">
<table class="oe-daily-tbl" style="min-width:650px;">
    <thead><tr>
        <th>اليوم</th>
        <th class="num">الإيرادات (USD)</th>
        <th class="text-center">عدد السندات</th>
        <th class="num">المصروفات (USD)</th>
        <th class="text-center">عدد العمليات</th>
        <th class="num">الصافي اليومي (USD)</th>
        <th style="width:28%">الرسم</th>
    </tr></thead>
    <tbody>
    <?php foreach ($daily_rows as $d):
        $rev = (float)$d['revenue'];
        $exp = (float)$d['expenses'];
        $net = $rev - $exp;
        $maxFlow = max(array_column($daily_rows,'revenue') ?: [1]);
        $barW = $maxFlow > 0 ? min(100, max(abs($net)/$maxFlow*100, abs($rev)/$maxFlow*100)) : 0;
    ?>
    <tr>
        <td><strong><?= htmlspecialchars($d['day']) ?></strong> <small class="text-muted">(<?= date('D', strtotime($d['day'])) ?>)</small></td>
        <td class="num text-success"><?= number_format($rev, 2) ?></td>
        <td class="text-center"><?= (int)$d['rev_cnt'] ?></td>
        <td class="num text-danger"><?= $exp > 0 ? number_format($exp, 2) : '—' ?></td>
        <td class="text-center"><?= (int)$d['exp_cnt'] ?: '—' ?></td>
        <td class="num <?= $net >= 0 ? 'd-net-pos' : 'd-net-neg' ?>"><?= number_format($net, 2) ?></td>
        <td><div style="height:8px;background:#e9ecef;border-radius:4px;overflow:hidden;">
            <div style="height:100%;width:<?= round($barW) ?>%;background:<?= $net>=0?'#198754':'#dc3545' ?>;"></div>
        </div></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
    <tfoot><tr>
        <td>الإجمالي الكلي</td>
        <td class="num"><?php echo number_format($daily_grand_rev, 2) ?></td>
        <td class="text-center"><?= array_sum(array_column($daily_rows,'rev_cnt')) ?></td>
        <td class="num"><?= number_format($daily_grand_exp, 2) ?></td>
        <td class="text-center"><?= array_sum(array_column($daily_rows,'exp_cnt')) ?></td>
        <td class="num <?= ($daily_grand_rev-$daily_grand_exp)>=0?'d-net-pos':'d-net-neg' ?>"><?= number_format($daily_grand_rev-$daily_grand_exp, 2) ?></td>
        <td></td>
    </tr></tfoot>
</table>
</div>
<?php else: ?>
<div class="alert alert-info">لا توجد حركات مالية في هذه الفترة.</div>
<?php endif; ?>

<?php endif; ?>

</div><!-- /.container-fluid -->

<script>
function printMethodsLandscape() {
    var netSection = document.getElementById('netCashSection')?.outerHTML || '';
    var tableHtml = document.querySelector('.table-receipt')?.outerHTML || '';
    var content = netSection + '<div style="page-break-before:always;"></div>' + tableHtml;
    var title = '<?php echo ($tab === 'methods') ? 'تقرير الإيرادات والتَّصريف حسب طريقة الدفع' : ''; ?>';
    var period = 'من <?php echo $date_from; ?> إلى <?php echo $date_to; ?>';
    var clinicName = '<?php echo safeHtml($clinic_info['name_ar'] ?? ''); ?>';
    
    if (!tableHtml) { alert('لا توجد بيانات للطباعة'); return; }
    
    var w = window.open('', '_blank', 'width=1100,height=800');
    w.document.write('<!DOCTYPE html><html dir="rtl" lang="ar"><head><meta charset="UTF-8">');
    w.document.write('<title>طباعة - ' + title + '</title>');
    w.document.write('<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.rtl.min.css" rel="stylesheet">');
    w.document.write('<style>');
    w.document.write('@page { size: landscape; margin: 8mm; }');
    w.document.write('body { font-family: "Tajawal", sans-serif; padding:0; }');
    w.document.write('.print-header { text-align:center; margin-bottom:15px; }');
    w.document.write('.print-header h5 { margin:2px 0; }');
    w.document.write('.print-header .period { font-size:0.9rem; color:#666; }');
    w.document.write('table { width:100%; border-collapse:collapse; font-size:0.85rem; }');
    w.document.write('th { background:#e9ecef; padding:6px 8px; text-align:center; white-space:nowrap; }');
    w.document.write('td { padding:5px 8px; border:1px solid #dee2e6; }');
    w.document.write('.bg-secondary { background:#6c757d; color:#fff; padding:2px 6px; border-radius:4px; font-size:0.8rem; }');
    w.document.write('.text-end { text-align:right; }');
    w.document.write('.fw-bold { font-weight:700; }');
    w.document.write('.fund-total-row td { border-top:3px solid #adb5bd; font-weight:700; }');
    w.document.write('tr[style*="background:#f1f3f5"] td { background:#f1f3f5; font-weight:600; }');
    w.document.write('.no-print { display:none; }');
    w.document.write('</style></head><body>');
    w.document.write('<div class="print-header">');
    w.document.write('<h5>' + clinicName + '</h5>');
    w.document.write('<h5>' + title + '</h5>');
    w.document.write('<div class="period">' + period + '</div>');
    w.document.write('</div>');
    w.document.write(tableHtml);
    w.document.write('</body></html>');
    w.document.close();
    setTimeout(function() { w.print(); w.close(); }, 500);
}
</script>

<?php include '../../includes/footer.php'; ?>
</body>
</html>

