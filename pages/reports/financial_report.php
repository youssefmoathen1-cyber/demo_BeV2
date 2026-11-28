<?php
/**
 * صفحة التقارير المالية المتقدمة - ClinicFlow System
 * الإصدار: 2.0.0
 * آخر تحديث: 2026-03-26
 * تعرض: تقارير الإيرادات والمصروفات والأرباح مع رسوم بيانية
 */

require_once '../../config/config.php';

// التحقق من صلاحية الوصول
checkPermission('financial_report', 'allow_view');

// ==================== دوال مساعدة ====================

function getSourceTypeText($type) {
    $texts = [
        'PATIENT' => 'مرضى',
        'SUPPLIER' => 'موردين',
        'EMPLOYEE' => 'رواتب',
        'INSURANCE' => 'تأمين',
        'LAB' => 'مخابر',
        'OTHER' => 'أخرى',
        'PATIENT_INVOICE' => 'فواتير مرضى',
        'SUPPLIER_INVOICE' => 'فواتير موردين'
    ];
    return $texts[$type] ?? $type;
}

function getPaymentMethodText($method) {
    $texts = [
        'CASH' => 'نقدي',
        'BANK_TRANSFER' => 'تحويل بنكي',
        'CHECK' => 'شيك',
        'CREDIT_CARD' => 'بطاقة ائتمان',
        'MOBILE_WALLET' => 'محفظة إلكترونية', 'SHAM_CASH' => 'شام كاش'
    ];
    return $texts[$method] ?? $method;
}

// ==================== معاملات الفلتر ====================
$report_type = $_GET['report_type'] ?? 'summary';
$period = $_GET['period'] ?? 'today';
$year = isset($_GET['year']) ? (int)$_GET['year'] : date('Y');
$month = isset($_GET['month']) ? (int)$_GET['month'] : date('m');
$date_from = $_GET['date_from'] ?? date('Y-m-01');
$date_to = $_GET['date_to'] ?? date('Y-m-d');
$export = isset($_GET['export']) ? $_GET['export'] : false;

// تحديد نطاق التاريخ
switch ($period) {
    case 'today':
        $date_from = date('Y-m-d');
        $date_to = date('Y-m-d');
        break;
    case 'week':
        $date_from = date('Y-m-d', strtotime('-' . ((date('N') - 6 + 7) % 7) . ' days'));
        $date_to = date('Y-m-d');
        break;
    case 'month':
        $date_from = date('Y-m-01', strtotime("{$year}-{$month}-01"));
        $date_to = date('Y-m-t', strtotime("{$year}-{$month}-01"));
        break;
    case 'previous_month':
        $prev_month = date('m') - 1;
        $prev_year = date('Y');
        if ($prev_month < 1) { $prev_month = 12; $prev_year--; }
        $date_from = date('Y-m-01', strtotime("{$prev_year}-{$prev_month}-01"));
        $date_to = date('Y-m-t', strtotime("{$prev_year}-{$prev_month}-01"));
        break;
    case 'quarter':
        $quarter = ceil($month / 3);
        $start_month = ($quarter - 1) * 3 + 1;
        $date_from = date('Y-m-01', strtotime("{$year}-{$start_month}-01"));
        $date_to = date('Y-m-t', strtotime("{$year}-" . ($start_month + 2) . "-01"));
        break;
    case 'year':
        $date_from = date('Y-01-01', strtotime("{$year}-01-01"));
        $date_to = date('Y-12-31', strtotime("{$year}-12-31"));
        break;
}

// ==================== جلب البيانات ====================
try {
    // نطاق المستخدم: إذا لم يكن Admin أو Accountant، قيد النتائج بالمُنشئ
    $payScope = !isAdminOrAccountant() ? " AND p.created_by = " . (int)$_SESSION['user_id'] : "";
    $recScope = !isAdminOrAccountant() ? " AND r.created_by = " . (int)$_SESSION['user_id'] : "";
    // 1. إجمالي الإيرادات (من payments + receivables)
    $revenue_stmt = $pdo->prepare("
        SELECT 
            COALESCE(SUM(combined.amount), 0) as total_revenue,
            COUNT(*) as transactions_count,
            AVG(combined.amount) as avg_transaction
        FROM (
            SELECT amount_in_base_currency as amount, payment_date
            FROM payments p
            WHERE direction = 'INCOMING' 
                AND status = 'COMPLETED'
                AND deleted_at IS NULL {$payScope}
            UNION ALL
            SELECT amount_in_usd, payment_date
            FROM receivables r
            WHERE status = 'COMPLETED'
                AND deleted_at IS NULL
                AND transaction_type = 'PAYMENT' {$recScope}
        ) combined
        WHERE DATE(combined.payment_date) BETWEEN ? AND ?
    ");
    $revenue_stmt->execute([$date_from, $date_to]);
    $revenue = $revenue_stmt->fetch(PDO::FETCH_ASSOC);
    
    // 2. إجمالي المصروفات (من payments + operating_expenses)
    $expenses_stmt = $pdo->prepare("
        SELECT 
            COALESCE(SUM(combined.amount), 0) as total_expenses,
            COUNT(*) as transactions_count
        FROM (
            SELECT amount_in_base_currency as amount, payment_date as trans_date
            FROM payments p
            WHERE direction = 'OUTGOING' 
                AND status = 'COMPLETED'
                AND deleted_at IS NULL {$payScope}
            UNION ALL
            SELECT amount_in_base_currency, expense_date
            FROM operating_expenses
        ) combined
        WHERE DATE(combined.trans_date) BETWEEN ? AND ?
    ");
    $expenses_stmt->execute([$date_from, $date_to]);
    $expenses = $expenses_stmt->fetch(PDO::FETCH_ASSOC);
    
    // 3. الإيرادات حسب المصدر (من payments + receivables)
    $revenue_by_source_stmt = $pdo->prepare("
        SELECT 
            combined.source_type,
            COUNT(*) as count,
            COALESCE(SUM(combined.amount), 0) as total_amount
        FROM (
            SELECT source_type, amount_in_base_currency as amount
            FROM payments p
            WHERE direction = 'INCOMING' 
                AND status = 'COMPLETED'
                AND deleted_at IS NULL {$payScope}
            UNION ALL
            SELECT 'RECEIVABLE' as source_type, amount_in_usd
            FROM receivables r
            WHERE status = 'COMPLETED'
                AND deleted_at IS NULL
                AND transaction_type = 'PAYMENT' {$recScope}
        ) combined
        WHERE DATE(combined.payment_date) BETWEEN ? AND ?
        GROUP BY combined.source_type
        ORDER BY total_amount DESC
    ");
    $revenue_by_source_stmt->execute([$date_from, $date_to]);
    $revenue_by_source = $revenue_by_source_stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // 4. المصروفات حسب نوع المصدر
    $expenses_by_source_stmt = $pdo->prepare("
        SELECT 
            source_type,
            COUNT(*) as count,
            COALESCE(SUM(amount), 0) as total_amount
        FROM payments p
        WHERE direction = 'OUTGOING' 
            AND status = 'COMPLETED'
            AND deleted_at IS NULL {$payScope}
            AND DATE(payment_date) BETWEEN ? AND ?
        GROUP BY source_type
        ORDER BY total_amount DESC
    ");
    $expenses_by_source_stmt->execute([$date_from, $date_to]);
    $expenses_by_source = $expenses_by_source_stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // 5. الإيرادات اليومية (للمخطط)
    $daily_revenue_stmt = $pdo->prepare("
        SELECT 
            DATE(combined.payment_date) as date,
            COALESCE(SUM(combined.amount), 0) as total
        FROM (
            SELECT payment_date, amount_in_base_currency as amount
            FROM payments p
            WHERE direction = 'INCOMING' 
                AND status = 'COMPLETED'
                AND deleted_at IS NULL {$payScope}
            UNION ALL
            SELECT payment_date, amount_in_usd
            FROM receivables r
            WHERE status = 'COMPLETED'
                AND deleted_at IS NULL
                AND transaction_type = 'PAYMENT' {$recScope}
        ) combined
        WHERE DATE(combined.payment_date) BETWEEN ? AND ?
        GROUP BY DATE(combined.payment_date)
        ORDER BY date
    ");
    $daily_revenue_stmt->execute([$date_from, $date_to]);
    $daily_revenue = $daily_revenue_stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // 6. الإيرادات الشهرية (للمخطط السنوي)
    $monthly_revenue_stmt = $pdo->prepare("
        SELECT 
            MONTH(combined.payment_date) as month,
            COALESCE(SUM(combined.amount), 0) as total
        FROM (
            SELECT payment_date, amount_in_base_currency as amount
            FROM payments p
            WHERE direction = 'INCOMING' 
                AND status = 'COMPLETED'
                AND deleted_at IS NULL {$payScope}
            UNION ALL
            SELECT payment_date, amount_in_usd
            FROM receivables r
            WHERE status = 'COMPLETED'
                AND deleted_at IS NULL
                AND transaction_type = 'PAYMENT' {$recScope}
        ) combined
        WHERE YEAR(combined.payment_date) = ?
        GROUP BY MONTH(combined.payment_date)
        ORDER BY month
    ");
    $monthly_revenue_stmt->execute([$year]);
    $monthly_revenue = $monthly_revenue_stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // 7. المصروفات الشهرية
    $monthly_expenses_stmt = $pdo->prepare("
        SELECT 
            MONTH(expense_date) as month,
            COALESCE(SUM(amount_in_base_currency), 0) as total
        FROM operating_expenses
        WHERE YEAR(expense_date) = ?
        GROUP BY MONTH(expense_date)
        ORDER BY month
    ");
    $monthly_expenses_stmt->execute([$year]);
    $monthly_expenses = $monthly_expenses_stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // 8. أفضل 10 عملاء حسب الإيرادات
    $top_clients_stmt = $pdo->prepare("
        SELECT 
            p.source_type,
            p.source_id,
            CASE 
                WHEN p.source_type = 'PATIENT' THEN (
                    SELECT CONCAT(first_name, ' ', last_name) 
                    FROM patients WHERE id = p.source_id
                )
                WHEN p.source_type = 'INSURANCE' THEN 'تأمين'
                ELSE p.source_type
            END as client_name,
            COUNT(*) as transactions_count,
            COALESCE(SUM(p.amount), 0) as total_amount
        FROM payments p
        WHERE p.direction = 'INCOMING' 
            AND p.status = 'COMPLETED'
            AND p.deleted_at IS NULL {$payScope}
            AND DATE(p.payment_date) BETWEEN ? AND ?
        GROUP BY p.source_type, p.source_id
        ORDER BY total_amount DESC
        LIMIT 10
    ");
    $top_clients_stmt->execute([$date_from, $date_to]);
    $top_clients = $top_clients_stmt->fetchAll(PDO::FETCH_ASSOC);

    // 9. أفضل 10 موردين حسب المصروفات
    $top_suppliers_stmt = $pdo->prepare("\n        SELECT \n            p.source_type,\n            p.source_id,\n            CASE \n                WHEN p.source_type = 'SUPPLIER' THEN (SELECT supplier_name_ar FROM suppliers WHERE id = p.source_id)\n                WHEN p.source_type = 'EMPLOYEE' THEN (SELECT CONCAT(first_name, ' ', last_name) FROM employees WHERE id = p.source_id)\n                ELSE p.source_type\n            END as supplier_name,\n            COUNT(*) as transactions_count,\n            COALESCE(SUM(p.amount), 0) as total_amount\n        FROM payments p\n        WHERE p.direction = 'OUTGOING' \n            AND p.status = 'COMPLETED'\n            AND p.deleted_at IS NULL {$payScope}\n            AND DATE(p.payment_date) BETWEEN ? AND ?\n        GROUP BY p.source_type, p.source_id\n        ORDER BY total_amount DESC\n        LIMIT 10\n    ");
    $top_suppliers_stmt->execute([$date_from, $date_to]);
    $top_suppliers = $top_suppliers_stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // 10. طرق الدفع
    $payment_methods_stmt = $pdo->prepare("
        SELECT 
            payment_method,
            COUNT(*) as count,
            COALESCE(SUM(amount), 0) as total_amount
        FROM payments
        WHERE status = 'COMPLETED'
            AND deleted_at IS NULL
            AND DATE(payment_date) BETWEEN ? AND ?
        GROUP BY payment_method
        ORDER BY total_amount DESC
    ");
    $payment_methods_stmt->execute([$date_from, $date_to]);
    $payment_methods = $payment_methods_stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // 11. إحصائيات الفواتير
    $invoices_stats_stmt = $pdo->prepare("
        SELECT 
            COUNT(*) as total_invoices,
            COALESCE(SUM(total_amount), 0) as total_amount,
            COALESCE(SUM(paid_amount), 0) as paid_amount,
            COALESCE(SUM(remaining_amount), 0) as remaining_amount,
            COUNT(CASE WHEN status = 'PAID' THEN 1 END) as paid_count,
            COUNT(CASE WHEN status = 'PARTIAL' THEN 1 END) as partial_count,
            COUNT(CASE WHEN status = 'OVERDUE' THEN 1 END) as overdue_count
        FROM invoices
        WHERE deleted_at IS NULL
            AND DATE(invoice_date) BETWEEN ? AND ?
    ");
    $invoices_stats_stmt->execute([$date_from, $date_to]);
    $invoices_stats = $invoices_stats_stmt->fetch(PDO::FETCH_ASSOC);
    
    // 12. إحصائيات فواتير الموردين
    $supplier_invoices_stats_stmt = $pdo->prepare("
        SELECT 
            COUNT(*) as total_invoices,
            COALESCE(SUM(total_amount), 0) as total_amount,
            COALESCE(SUM(paid_amount), 0) as paid_amount,
            COALESCE(SUM(remaining_amount), 0) as remaining_amount,
            COUNT(CASE WHEN status = 'PAID' THEN 1 END) as paid_count,
            COUNT(CASE WHEN status = 'PARTIAL' THEN 1 END) as partial_count,
            COUNT(CASE WHEN status = 'OVERDUE' THEN 1 END) as overdue_count
        FROM supplier_invoices
        WHERE deleted_at IS NULL
            AND DATE(invoice_date) BETWEEN ? AND ?
    ");
    $supplier_invoices_stats_stmt->execute([$date_from, $date_to]);
    $supplier_invoices_stats = $supplier_invoices_stats_stmt->fetch(PDO::FETCH_ASSOC);
    
    // حساب المؤشرات المالية
    $net_profit = ($revenue['total_revenue'] ?? 0) - ($expenses['total_expenses'] ?? 0);
    $profit_margin = ($revenue['total_revenue'] ?? 0) > 0 
        ? ($net_profit / ($revenue['total_revenue'] ?? 1)) * 100 
        : 0;
    $collection_rate = ($invoices_stats['total_amount'] ?? 0) > 0
        ? (($invoices_stats['paid_amount'] ?? 0) / ($invoices_stats['total_amount'] ?? 1)) * 100
        : 0;
    
} catch (PDOException $e) {
    error_log("خطأ في جلب البيانات المالية: " . $e->getMessage());
    $revenue = ['total_revenue' => 0, 'transactions_count' => 0, 'avg_transaction' => 0];
    $expenses = ['total_expenses' => 0, 'transactions_count' => 0];
    $revenue_by_source = [];
    $expenses_by_source = [];
    $daily_revenue = [];
    $monthly_revenue = [];
    $monthly_expenses = [];
    $top_clients = [];
    $top_suppliers = [];
    $payment_methods = [];
    $invoices_stats = ['total_invoices' => 0, 'total_amount' => 0, 'paid_amount' => 0, 'remaining_amount' => 0, 'paid_count' => 0, 'partial_count' => 0, 'overdue_count' => 0];
    $supplier_invoices_stats = ['total_invoices' => 0, 'total_amount' => 0, 'paid_amount' => 0, 'remaining_amount' => 0];
    $net_profit = 0;
    $profit_margin = 0;
    $collection_rate = 0;
}

// تجهيز بيانات المخطط الشهري
$monthly_chart_data = [];
for ($i = 1; $i <= 12; $i++) {
    $revenue_month = 0;
    $expense_month = 0;
    foreach ($monthly_revenue as $mr) {
        if ($mr['month'] == $i) {
            $revenue_month = $mr['total'];
            break;
        }
    }
    foreach ($monthly_expenses as $me) {
        if ($me['month'] == $i) {
            $expense_month = $me['total'];
            break;
        }
    }
    $monthly_chart_data[] = [
        'month' => getMonthName($i),
        'revenue' => $revenue_month,
        'expenses' => $expense_month,
        'profit' => $revenue_month - $expense_month
    ];
}

// تجهيز بيانات المخطط اليومي
$daily_chart_data = [];
foreach ($daily_revenue as $dr) {
    $daily_chart_data[] = [
        'date' => formatDateAr($dr['date']),
        'amount' => $dr['total']
    ];
}

$clinic_info = getClinicInfo($pdo);
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>التقارير المالية | <?php echo safeHtml($clinic_info['name_ar'] ?? 'ClinicFlow'); ?></title>
    
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.rtl.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@300;400;500;700&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    

</head>
<body>

<?php include '../../includes/header.php'; ?>

<div class="container-fluid py-4 px-3 px-md-4">
    
    <!-- عنوان الصفحة -->

    <!-- فلتر التقارير -->
    <div class="filter-section no-print">
        <form method="GET" class="row g-3 align-items-end">
            <div class="col-md-2">
                <label class="form-label">نوع التقرير</label>
                <select name="report_type" class="form-select">
                    <option value="summary" <?php echo $report_type == 'summary' ? 'selected' : ''; ?>>تقرير شامل</option>
                    <option value="revenue" <?php echo $report_type == 'revenue' ? 'selected' : ''; ?>>تقرير الإيرادات</option>
                    <option value="expenses" <?php echo $report_type == 'expenses' ? 'selected' : ''; ?>>تقرير المصروفات</option>
                    <option value="profit" <?php echo $report_type == 'profit' ? 'selected' : ''; ?>>تقرير الأرباح</option>
                    <option value="patients" <?php echo $report_type == 'patients' ? 'selected' : ''; ?>>تقرير العملاء</option>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label">الفترة</label>
                <div class="btn-group w-100" role="group">
                    <a href="?period=today&report_type=<?php echo $report_type; ?>" 
                       class="btn btn-light btn-period <?php echo $period == 'today' ? 'active' : ''; ?>">اليوم</a>
                    <a href="?period=week&report_type=<?php echo $report_type; ?>" 
                       class="btn btn-light btn-period <?php echo $period == 'week' ? 'active' : ''; ?>">أسبوع</a>
                    <a href="?period=month&year=<?php echo $year; ?>&month=<?php echo $month; ?>&report_type=<?php echo $report_type; ?>" 
                        class="btn btn-light btn-period <?php echo $period == 'month' ? 'active' : ''; ?>">شهر</a>
                    <a href="?period=previous_month&report_type=<?php echo $report_type; ?>" 
                        class="btn btn-light btn-period <?php echo $period == 'previous_month' ? 'active' : ''; ?>">الشهر السابق</a>
                    <a href="?period=quarter&year=<?php echo $year; ?>&month=<?php echo $month; ?>&report_type=<?php echo $report_type; ?>"
                       class="btn btn-light btn-period <?php echo $period == 'quarter' ? 'active' : ''; ?>">ربع سنة</a>
                    <a href="?period=year&year=<?php echo $year; ?>&report_type=<?php echo $report_type; ?>" 
                       class="btn btn-light btn-period <?php echo $period == 'year' ? 'active' : ''; ?>">سنة</a>
                </div>
            </div>
            
            <?php if ($period == 'month' || $period == 'quarter'): ?>
            <div class="col-md-2">
                <label class="form-label">السنة</label>
                <select name="year" class="form-select">
                    <?php for ($y = date('Y') - 3; $y <= date('Y'); $y++): ?>
                        <option value="<?php echo $y; ?>" <?php echo $year == $y ? 'selected' : ''; ?>><?php echo $y; ?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">الشهر</label>
                <select name="month" class="form-select">
                    <?php for ($m = 1; $m <= 12; $m++): ?>
                        <option value="<?php echo $m; ?>" <?php echo $month == $m ? 'selected' : ''; ?>><?php echo getMonthName($m); ?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <?php endif; ?>
            
            <div class="col-md-3">
                <button type="submit" class="btn btn-primary w-100">
                    <i class="bi bi-calendar-check me-1"></i> عرض التقرير
                </button>
            </div>
        </form>
        
<div class="filter-info">
             <i class="bi bi-info-circle me-2"></i>
             <strong>الفترة الحالية:</strong> <?php echo formatDateAr($date_from); ?> - <?php echo formatDateAr($date_to); ?>
             <strong>| تاريخ العمل:</strong> <?php echo formatDateAr($date_from); ?> - <?php echo formatDateAr($date_to); ?>
             <?php if ($period == 'month'): ?>
                (شهر <?php echo getMonthName($month); ?> <?php echo $year; ?>)
            <?php elseif ($period == 'previous_month'):
                $pm = date('m') - 1; $py = date('Y');
                if ($pm < 1) { $pm = 12; $py--; }
            ?>
                (الشهر السابق: <?php echo getMonthName($pm); ?> <?php echo $py; ?>)
            <?php elseif ($period == 'quarter'): ?>
                (الربع <?php echo ceil($month / 3); ?> من سنة <?php echo $year; ?>)
            <?php elseif ($period == 'year'): ?>
                (سنة <?php echo $year; ?>)
            <?php elseif ($period == 'week'): ?>
                (الأسبوع الحالي)
            <?php elseif ($period == 'today'): ?>
                (اليوم)
            <?php endif; ?>
            <a href="financial_report.php" class="float-start text-decoration-none">
                <i class="bi bi-arrow-repeat"></i> إعادة ضبط
            </a>
        </div>
    </div>

    <!-- بطاقات المؤشرات الرئيسية -->
    <div class="row g-3 mb-4">
        <div class="col-md-6 col-lg-3">
            <div class="stats-card">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="stats-number text-success"><?php echo formatCurrency($revenue['total_revenue']); ?></div>
                        <div class="stats-label">إجمالي الإيرادات</div>
                        <small><?php echo number_format($revenue['transactions_count']); ?> عملية</small>
                    </div>
                    <div class="bg-success bg-opacity-10 p-2 rounded-3">
                        <i class="bi bi-arrow-down-up text-success fs-4"></i>
                    </div>
                </div>
                <div class="mt-2">
                    <small class="text-muted">متوسط العملية: <?php echo formatCurrency($revenue['avg_transaction']); ?></small>
                </div>
            </div>
        </div>
        
        <div class="col-md-6 col-lg-3">
            <div class="stats-card">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="stats-number text-danger"><?php echo formatCurrency($expenses['total_expenses']); ?></div>
                        <div class="stats-label">إجمالي المصروفات</div>
                        <small><?php echo number_format($expenses['transactions_count']); ?> عملية</small>
                    </div>
                    <div class="bg-danger bg-opacity-10 p-2 rounded-3">
                        <i class="bi bi-arrow-up-short text-danger fs-4"></i>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="col-md-6 col-lg-3">
            <div class="stats-card">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="stats-number <?php echo $net_profit >= 0 ? 'profit-positive' : 'profit-negative'; ?>">
                            <?php echo formatCurrency($net_profit); ?>
                        </div>
                        <div class="stats-label">صافي الربح</div>
                        <small class="<?php echo $profit_margin >= 0 ? 'text-success' : 'text-danger'; ?>">
                            هامش ربح <?php echo number_format(abs($profit_margin), 1); ?>%
                        </small>
                    </div>
                    <div class="bg-<?php echo $net_profit >= 0 ? 'success' : 'danger'; ?> bg-opacity-10 p-2 rounded-3">
                        <i class="bi bi-graph-up text-<?php echo $net_profit >= 0 ? 'success' : 'danger'; ?> fs-4"></i>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="col-md-6 col-lg-3">
            <div class="stats-card">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="stats-number">
                            <?php 
                            $total_transactions = ($revenue['transactions_count'] ?? 0) + ($expenses['transactions_count'] ?? 0);
                            echo number_format($total_transactions);
                            ?>
                        </div>
                        <div class="stats-label">إجمالي المعاملات</div>
                        <small>وارد: <?php echo number_format($revenue['transactions_count'] ?? 0); ?> | صادر: <?php echo number_format($expenses['transactions_count'] ?? 0); ?></small>
                    </div>
                    <div class="bg-info bg-opacity-10 p-2 rounded-3">
                        <i class="bi bi-calculator text-info fs-4"></i>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- بطاقات إضافية للفواتير -->
    <div class="row g-3 mb-4">
        <div class="col-md-6">
            <div class="stats-card">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="stats-number"><?php echo number_format($invoices_stats['total_invoices']); ?></div>
                        <div class="stats-label">فواتير المرضى</div>
                        <small class="text-muted">إجمالي: <?php echo formatCurrency($invoices_stats['total_amount']); ?></small>
                    </div>
                    <div class="bg-primary bg-opacity-10 p-2 rounded-3">
                        <i class="bi bi-receipt text-primary fs-4"></i>
                    </div>
                </div>
                <div class="mt-2">
                    <div class="progress" style="height: 6px;">
                        <div class="progress-bar bg-success" style="width: <?php echo $collection_rate; ?>%;"></div>
                    </div>
                    <small class="text-muted">نسبة التحصيل: <?php echo number_format($collection_rate, 1); ?>%</small>
                </div>
                <div class="mt-2">
                    <small>
                        مدفوعة: <?php echo number_format($invoices_stats['paid_count']); ?> | 
                        جزئية: <?php echo number_format($invoices_stats['partial_count']); ?> | 
                        متأخرة: <?php echo number_format($invoices_stats['overdue_count']); ?>
                    </small>
                </div>
            </div>
        </div>
        
        <div class="col-md-6">
            <div class="stats-card">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <div class="stats-number"><?php echo number_format($supplier_invoices_stats['total_invoices']); ?></div>
                        <div class="stats-label">فواتير الموردين</div>
                        <small class="text-muted">إجمالي: <?php echo formatCurrency($supplier_invoices_stats['total_amount']); ?></small>
                    </div>
                    <div class="bg-warning bg-opacity-10 p-2 rounded-3">
                        <i class="bi bi-truck text-warning fs-4"></i>
                    </div>
                </div>
                <div class="mt-2">
                    <div class="progress" style="height: 6px;">
                        <div class="progress-bar bg-danger" style="width: <?php echo ($supplier_invoices_stats['total_amount'] > 0) ? (($supplier_invoices_stats['paid_amount'] / $supplier_invoices_stats['total_amount']) * 100) : 0; ?>%;"></div>
                    </div>
                    <small class="text-muted">مدفوع: <?php echo formatCurrency($supplier_invoices_stats['paid_amount']); ?> | متبقي: <?php echo formatCurrency($supplier_invoices_stats['remaining_amount']); ?></small>
                </div>
            </div>
        </div>
    </div>

    <!-- المخططات البيانية -->
    <div class="row g-3 mb-4">
        <!-- المخطط اليومي -->
        <?php if (!empty($daily_chart_data)): ?>
        <div class="col-lg-6">
            <div class="report-card">
                <h6 class="mb-3"><i class="bi bi-calendar-week me-2"></i> الإيرادات اليومية</h6>
                <canvas id="dailyChart" style="height: 250px;"></canvas>
            </div>
        </div>
        <?php endif; ?>
        
        <!-- المخطط الشهري -->
        <div class="col-lg-6">
            <div class="report-card">
                <h6 class="mb-3"><i class="bi bi-bar-chart-line me-2"></i> الإيرادات والمصروفات الشهرية (<?php echo $year; ?>)</h6>
                <canvas id="monthlyChart" style="height: 250px;"></canvas>
            </div>
        </div>
    </div>

    <!-- توزيع الإيرادات والمصروفات حسب المصدر -->
    <div class="row g-3 mb-4">
        <div class="col-md-6">
            <div class="report-card">
                <h6 class="mb-3 text-success"><i class="bi bi-pie-chart me-2"></i> توزيع الإيرادات حسب المصدر</h6>
                <?php if (empty($revenue_by_source)): ?>
                    <div class="text-center py-4 text-muted">
                        <i class="bi bi-inbox fs-1"></i>
                        <p class="mt-2">لا توجد بيانات إيرادات في هذه الفترة</p>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm">
                            <thead class="table-light">
                                <tr>
                                    <th>المصدر</th>
                                    <th class="text-center">عدد العمليات</th>
                                    <th class="text-end">المبلغ</th>
                                    <th class="text-end">النسبة</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($revenue_by_source as $source): 
                                    $percentage = ($revenue['total_revenue'] > 0) ? ($source['total_amount'] / $revenue['total_revenue'] * 100) : 0;
                                    $source_text = getSourceTypeText($source['source_type']);
                                ?>
                                <tr>
                                    <td><?php echo safeHtml($source_text); ?></td>
                                    <td class="text-center"><?php echo number_format($source['count']); ?></td>
                                    <td class="text-end"><?php echo formatCurrency($source['total_amount']); ?></td>
                                    <td class="text-end"><?php echo number_format($percentage, 1); ?>%</td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot class="table-light">
                                <tr>
                                    <th>الإجمالي</th>
                                    <th class="text-center"><?php echo number_format($revenue['transactions_count']); ?></th>
                                    <th class="text-end"><?php echo formatCurrency($revenue['total_revenue']); ?></th>
                                    <th class="text-end">100%</th>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        
        <div class="col-md-6">
            <div class="report-card">
                <h6 class="mb-3 text-danger"><i class="bi bi-pie-chart me-2"></i> توزيع المصروفات حسب المصدر</h6>
                <?php if (empty($expenses_by_source)): ?>
                    <div class="text-center py-4 text-muted">
                        <i class="bi bi-inbox fs-1"></i>
                        <p class="mt-2">لا توجد بيانات مصروفات في هذه الفترة</p>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm">
                            <thead class="table-light">
                                <tr>
                                    <th>المصدر</th>
                                    <th class="text-center">عدد العمليات</th>
                                    <th class="text-end">المبلغ</th>
                                    <th class="text-end">النسبة</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($expenses_by_source as $source): 
                                    $percentage = ($expenses['total_expenses'] > 0) ? ($source['total_amount'] / $expenses['total_expenses'] * 100) : 0;
                                    $source_text = getSourceTypeText($source['source_type']);
                                ?>
                                <tr>
                                    <td><?php echo safeHtml($source_text); ?></td>
                                    <td class="text-center"><?php echo number_format($source['count']); ?></td>
                                    <td class="text-end"><?php echo formatCurrency($source['total_amount']); ?></td>
                                    <td class="text-end"><?php echo number_format($percentage, 1); ?>%</td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot class="table-light">
                                <tr>
                                    <th>الإجمالي</th>
                                    <th class="text-center"><?php echo number_format($expenses['transactions_count']); ?></th>
                                    <th class="text-end"><?php echo formatCurrency($expenses['total_expenses']); ?></th>
                                    <th class="text-end">100%</th>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- أفضل العملاء والموردين -->
    <div class="row g-3 mb-4">
        <div class="col-md-6">
            <div class="report-card">
                <h6 class="mb-3"><i class="bi bi-trophy me-2 text-warning"></i> أفضل 10 عملاء</h6>
                <?php if (empty($top_clients)): ?>
                    <div class="text-center py-4 text-muted">
                        <i class="bi bi-inbox fs-1"></i>
                        <p class="mt-2">لا توجد بيانات عملاء في هذه الفترة</p>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover">
                            <thead class="table-light">
                                <tr>
                                    <th>#</th>
                                    <th>اسم العميل</th>
                                    <th class="text-center">عدد العمليات</th>
                                    <th class="text-end">الإجمالي</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($top_clients as $index => $client): ?>
                                <tr>
                                    <td><?php echo $index + 1; ?></td>
                                    <td><?php echo safeHtml($client['client_name']); ?></td>
                                    <td class="text-center"><?php echo number_format($client['transactions_count']); ?></td>
                                    <td class="text-end"><?php echo formatCurrency($client['total_amount']); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        
        <div class="col-md-6">
            <div class="report-card">
                <h6 class="mb-3"><i class="bi bi-truck me-2 text-danger"></i> أفضل 10 موردين</h6>
                <?php if (empty($top_suppliers)): ?>
                    <div class="text-center py-4 text-muted">
                        <i class="bi bi-inbox fs-1"></i>
                        <p class="mt-2">لا توجد بيانات موردين في هذه الفترة</p>
                    </div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm table-hover">
                            <thead class="table-light">
                                <tr>
                                    <th>#</th>
                                    <th>اسم المورد</th>
                                    <th class="text-center">عدد العمليات</th>
                                    <th class="text-end">الإجمالي</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($top_suppliers as $index => $supplier): ?>
                                <tr>
                                    <td><?php echo $index + 1; ?></td>
                                    <td><?php echo safeHtml($supplier['supplier_name']); ?></td>
                                    <td class="text-center"><?php echo number_format($supplier['transactions_count']); ?></td>
                                    <td class="text-end"><?php echo formatCurrency($supplier['total_amount']); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- طرق الدفع -->
    <div class="row">
        <div class="col-12">
            <div class="report-card">
                <h6 class="mb-3"><i class="bi bi-credit-card me-2"></i> توزيع طرق الدفع</h6>
                <?php if (empty($payment_methods)): ?>
                    <div class="text-center py-4 text-muted">
                        <i class="bi bi-inbox fs-1"></i>
                        <p class="mt-2">لا توجد بيانات طرق دفع في هذه الفترة</p>
                    </div>
                <?php else: ?>
                    <div class="row">
                        <div class="col-md-4">
                            <canvas id="paymentMethodsChart" style="height: 200px;"></canvas>
                        </div>
                        <div class="col-md-8">
                            <div class="table-responsive">
                                <table class="table table-sm">
                                    <thead class="table-light">
                                        <tr>
                                            <th>طريقة الدفع</th>
                                            <th class="text-center">عدد العمليات</th>
                                            <th class="text-end">المبلغ</th>
                                            <th class="text-end">النسبة</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php 
                                        $total_payments = array_sum(array_column($payment_methods, 'total_amount'));
                                        foreach ($payment_methods as $method): 
                                            $percentage = ($total_payments > 0) ? ($method['total_amount'] / $total_payments * 100) : 0;
                                            $method_text = getPaymentMethodText($method['payment_method']);
                                        ?>
                                        <tr>
                                            <td><?php echo safeHtml($method_text); ?></td>
                                            <td class="text-center"><?php echo number_format($method['count']); ?></td>
                                            <td class="text-end"><?php echo formatCurrency($method['total_amount']); ?></td>
                                            <td class="text-end"><?php echo number_format($percentage, 1); ?>%</td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                    <tfoot class="table-light">
                                        <tr>
                                            <th>الإجمالي</th>
                                            <th class="text-center"><?php echo number_format(array_sum(array_column($payment_methods, 'count'))); ?></th>
                                            <th class="text-end"><?php echo formatCurrency($total_payments); ?></th>
                                            <th class="text-end">100%</th>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/html2pdf.js/0.10.1/html2pdf.bundle.min.js"></script>

<script>
// المخطط اليومي
<?php if (!empty($daily_chart_data)): ?>
const dailyCtx = document.getElementById('dailyChart').getContext('2d');
new Chart(dailyCtx, {
    type: 'line',
    data: {
        labels: <?php echo json_encode(array_column($daily_chart_data, 'date')); ?>,
        datasets: [{
            label: 'الإيرادات',
            data: <?php echo json_encode(array_column($daily_chart_data, 'amount')); ?>,
            borderColor: '#28a745',
            backgroundColor: 'rgba(40, 167, 69, 0.1)',
            fill: true,
            tension: 0.3,
            pointBackgroundColor: '#28a745',
            pointBorderColor: '#fff',
            pointRadius: 4,
            pointHoverRadius: 6
        }]
    },
    options: {
        responsive: true,
        maintainAspectRatio: true,
        plugins: {
            tooltip: {
                callbacks: {
                    label: function(context) {
                        return 'الإيرادات: ' + new Intl.NumberFormat('en-US', { 
                            style: 'currency', 
                            currency: 'USD' 
                        }).format(context.raw);
                    }
                }
            },
            legend: {
                position: 'top',
                rtl: true
            }
        },
        scales: {
            y: {
                beginAtZero: true,
                ticks: {
                    callback: function(value) {
                        return '$' + value.toLocaleString();
                    }
                }
            }
        }
    }
});
<?php endif; ?>

// المخطط الشهري
const monthlyCtx = document.getElementById('monthlyChart').getContext('2d');
const monthlyData = <?php echo json_encode($monthly_chart_data); ?>;

new Chart(monthlyCtx, {
    type: 'bar',
    data: {
        labels: monthlyData.map(item => item.month),
        datasets: [
            {
                label: 'الإيرادات',
                data: monthlyData.map(item => item.revenue),
                backgroundColor: 'rgba(40, 167, 69, 0.7)',
                borderColor: '#28a745',
                borderWidth: 1,
                borderRadius: 8
            },
            {
                label: 'المصروفات',
                data: monthlyData.map(item => item.expenses),
                backgroundColor: 'rgba(220, 53, 69, 0.7)',
                borderColor: '#dc3545',
                borderWidth: 1,
                borderRadius: 8
            },
            {
                label: 'صافي الربح',
                data: monthlyData.map(item => item.profit),
                type: 'line',
                backgroundColor: 'transparent',
                borderColor: '#ffc107',
                borderWidth: 2,
                tension: 0.3,
                fill: false,
                pointBackgroundColor: '#ffc107',
                pointBorderColor: '#fff',
                pointRadius: 4,
                pointHoverRadius: 6
            }
        ]
    },
    options: {
        responsive: true,
        maintainAspectRatio: true,
        plugins: {
            tooltip: {
                callbacks: {
                    label: function(context) {
                        return context.dataset.label + ': ' + new Intl.NumberFormat('en-US', { 
                            style: 'currency', 
                            currency: 'USD' 
                        }).format(context.raw);
                    }
                }
            },
            legend: {
                position: 'top',
                rtl: true
            }
        },
        scales: {
            y: {
                beginAtZero: true,
                ticks: {
                    callback: function(value) {
                        return '$' + value.toLocaleString();
                    }
                }
            }
        }
    }
});

// مخطط طرق الدفع
<?php if (!empty($payment_methods)): ?>
const methodsCtx = document.getElementById('paymentMethodsChart').getContext('2d');
const methodsData = <?php echo json_encode($payment_methods); ?>;
const methodLabels = methodsData.map(m => {
    switch(m.payment_method) {
        case 'CASH': return 'نقدي';
        case 'BANK_TRANSFER': return 'تحويل بنكي';
        case 'CHECK': return 'شيك';
        case 'CREDIT_CARD': return 'بطاقة ائتمان';
        case 'MOBILE_WALLET': return 'محفظة إلكترونية';
        case 'SHAM_CASH': return 'شام كاش';
        default: return m.payment_method;
    }
});
const methodAmounts = methodsData.map(m => m.total_amount);

new Chart(methodsCtx, {
    type: 'doughnut',
    data: {
        labels: methodLabels,
        datasets: [{
            data: methodAmounts,
            backgroundColor: ['#28a745', '#17a2b8', '#ffc107', '#6f42c1', '#fd7e14'],
            borderWidth: 0
        }]
    },
    options: {
        responsive: true,
        maintainAspectRatio: true,
        plugins: {
            legend: {
                position: 'bottom',
                rtl: true,
                labels: {
                    font: { family: 'Tajawal' }
                }
            },
            tooltip: {
                callbacks: {
                    label: function(context) {
                        let label = context.label || '';
                        let value = context.raw;
                        let total = context.dataset.data.reduce((a, b) => a + b, 0);
                        let percentage = ((value / total) * 100).toFixed(1);
                        return `${label}: ${new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD' }).format(value)} (${percentage}%)`;
                    }
                }
            }
        }
    }
});
<?php endif; ?>

// تصدير PDF
function exportToPDF() {
    const element = document.querySelector('.container-fluid');
    const opt = {
        margin: [0.5, 0.5, 0.5, 0.5],
        filename: 'التقرير_المالي_<?php echo date('Y-m-d'); ?>.pdf',
        image: { type: 'jpeg', quality: 0.98 },
        html2canvas: { scale: 2, letterRendering: true },
        jsPDF: { unit: 'in', format: 'a4', orientation: 'portrait' }
    };
    html2pdf().set(opt).from(element).save();
}

// تصدير Excel (محاكاة)
function exportToExcel() {
    window.location.href = 'export_financial_report.php?<?php echo http_build_query($_GET); ?>';
}

// تحسين الطباعة
window.onbeforeprint = function() {
    document.querySelectorAll('.no-print').forEach(el => el.style.display = 'none');
};

window.onafterprint = function() {
    document.querySelectorAll('.no-print').forEach(el => el.style.display = '');
};
</script>

<?php include '../../includes/footer.php'; ?>
</body>
</html>