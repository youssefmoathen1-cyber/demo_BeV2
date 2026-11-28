<?php
/**
 * صفحة التقارير المالية المتقدمة - ClinicFlow System
 * الإصدار: 2.1.0
 * آخر تحديث: 2026-05-27
 * 
 * الميزات:
 * - تقارير الإيرادات والمصروفات (من receivables و operating_expenses)
 * - تقارير الأرباح والخسائر
 * - تقارير الفواتير والمدفوعات
 * - تقارير الضرائب
 * - تقارير المقارنة السنوية
 * - تصدير PDF و Excel
 * - عرض المخطط الشهري وأفضل العملاء بجانب بعضهما
 */

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

// التحقق من صلاحية الوصول
checkPermission('financial_report', 'allow_view');

// تخزين وتحميل تفضيلات التقرير من الجلسة (لتحسين تجربة المستخدم)
if (!isset($_SESSION['financial_report'])) {
    $_SESSION['financial_report'] = [
        'report_type' => 'income_statement',
        'period' => 'today',
        'year' => date('Y'),
        'month' => date('m'),
        'date_from' => date('Y-m-01'),
        'date_to' => date('Y-m-d'),
    ];
}

// دمج القيم المرسلة منGET مع الجلسة (لحفظ التفضيلات عند التبديل)
$sessionPref = &$_SESSION['financial_report'];
$report_type = $_GET['report_type'] ?? $sessionPref['report_type'];
$period = $_GET['period'] ?? $sessionPref['period'];
$year = isset($_GET['year']) ? (int)$_GET['year'] : $sessionPref['year'];
$month = isset($_GET['month']) ? (int)$_GET['month'] : $sessionPref['month'];
$date_from = $_GET['date_from'] ?? ($period === 'custom' ? $_GET['date_from'] ?? $sessionPref['date_from'] : date('Y-m-01'));
$date_to = $_GET['date_to'] ?? ($period === 'custom' ? $_GET['date_to'] ?? $sessionPref['date_to'] : date('Y-m-d'));

// تحديث الجلسة بالقيم الجديدة
$sessionPref['report_type'] = $report_type;
$sessionPref['period'] = $period;
$sessionPref['year'] = $year;
$sessionPref['month'] = $month;
$sessionPref['date_from'] = $date_from;
$sessionPref['date_to'] = $date_to;

// ==================== دوال مساعدة ====================

function getPaymentMethodText($method) {
    $texts = [
        'CASH' => 'نقدي',
        'BANK_TRANSFER' => 'تحويل بنكي',
        'CHECK' => 'شيك',
        'CREDIT_CARD' => 'بطاقة ائتمان',
        'MOBILE_WALLET' => 'محفظة إلكترونية', 'SHAM_CASH' => 'شام كاش', 'SHAM_CASH' => 'شام كاش',
        'INSTALLMENT' => 'دفعة على الحساب',
        'SHAM_CASH' => 'شام كاش'
    ];
    return $texts[$method] ?? $method;
}

function getQuarterName($quarter) {
    $quarters = [
        1 => 'الربع الأول (يناير - مارس)',
        2 => 'الربع الثاني (أبريل - يونيو)',
        3 => 'الربع الثالث (يوليو - سبتمبر)',
        4 => 'الربع الرابع (أكتوبر - ديسمبر)'
    ];
    return $quarters[$quarter] ?? '';
}

function getReportTypeName($type) {
    $names = [
        'income_statement' => 'قائمة الدخل (الإيرادات والمصروفات)',
        'balance_sheet' => 'الميزانية العمومية',
        'cash_flow' => 'قائمة التدفقات النقدية',
        'invoices' => 'تقرير الفواتير',
        'tax_report' => 'تقرير الضرائب',
        'comparative' => 'تقرير المقارنة السنوية',
        'profit_loss' => 'تقرير الأرباح والخسائر',
        'payment_methods' => 'تقرير طرق الدفع'
    ];
    return $names[$type] ?? 'تقرير مالي';
}

function formatNumber($number) {
    return number_format((float)$number, 0, '.', ',');
}

// Initialize report preferences with defaults and session support
$reportDefaults = [
    'report_type' => 'income_statement',
    'period' => 'today',
    'year' => date('Y'),
    'month' => date('m'),
];

// Start session and load saved preferences (for auto-completion of previous data)
session_start();
$sessionKey = 'financial_report_prefs';
if (isset($_SESSION[$sessionKey])) {
    // merge session preferences with defaults, favoring session values
    $prefs = array_merge($reportDefaults, $_SESSION[$sessionKey]);
} else {
    $prefs = $reportDefaults;
    $_SESSION[$sessionKey] = $prefs;
}

// Apply GET parameters (form submission) - they override session values
// but we preserve session when period is 'custom' with explicit dates
$report_type = $_GET['report_type'] ?? $prefs['report_type'];
$period = $_GET['period'] ?? $prefs['period'];

// year and month are only used for month/year period types
$year = isset($_GET['year']) ? (int)$_GET['year'] : $prefs['year'];
$month = isset($_GET['month']) ? (int)$_GET['month'] : $prefs['month'];

// date range defaults - use session values as fallback
// for non-custom periods, use PHP defaults; for custom, use GET or session
$date_from = $_GET['date_from'] ?? (
    $period === 'custom' ? ($_GET['date_from'] ?? $prefs['date_from']) : date('Y-m-01')
);
$date_to = $_GET['date_to'] ?? (
    $period === 'custom' ? ($_GET['date_to'] ?? $prefs['date_to']) : date('Y-m-d')
);

// save preferences back to session
$_SESSION[$sessionKey]['report_type'] = $report_type;
$_SESSION[$sessionKey]['period'] = $period;
$_SESSION[$sessionKey]['year'] = $year;
$_SESSION[$sessionKey]['month'] = $month;
$_SESSION[$sessionKey]['date_from'] = $date_from;
$_SESSION[$sessionKey]['date_to'] = $date_to;

// ==================== معاملات الفلتر ====================
$compare_year = isset($_GET['compare_year']) ? (int)$_GET['compare_year'] : $year - 1;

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
    case 'quarter':
        $start_month = ($quarter - 1) * 3 + 1;
        $date_from = date('Y-m-01', strtotime("{$year}-{$start_month}-01"));
        $date_to = date('Y-m-t', strtotime("{$year}-" . ($start_month + 2) . "-01"));
        break;
    case 'year':
        $date_from = date('Y-01-01', strtotime("{$year}-01-01"));
        $date_to = date('Y-12-31', strtotime("{$year}-12-31"));
        break;
    case 'custom':
        // استخدام القيم المدخلة
        break;
}

// ==================== جلب البيانات حسب نوع التقرير ====================
try {
/// //==================== نطاق العرض (تصفية حسب الدور) ==================//
/// determines data scope per user role:
/// - Non-admin/accountant: sees only their own patient visits/invoices
/// - Admin/accountant: sees all data
/// Notes: expenses are generally not doctor-linked per permission scope.
$uid   = (int)($_SESSION['user_id'] ?? 0);
$eid   = isset($_SESSION['employee_id']) ? (int)$_SESSION['employee_id'] : 0;
$isAdmin = isAdminOrAccountant();

if ($isAdmin) {
    //admin sees everything
    $scopeInvoices   = '';
    $scopeReceivable = '';
    $scopePaymentInc = '';
    $scopeMaterial   = '';
    $scopeCommission = '';
    $scopeExpense    = '';
} else {
    //non-admin: restrict to own doctor's patients
    $visitIds = $eid > 0 ? "SELECT DISTINCT id FROM patient_visits WHERE doctor_id = $eid" : "SELECT 0";
    $invoiceIds = "SELECT DISTINCT id FROM invoices WHERE visit_id IN ($visitIds)";
    $scopeInvoices   = " AND visit_id IN ($visitIds)";
    $scopeReceivable = " AND invoice_id IN ($invoiceIds)";
    $scopePaymentInc = " AND invoice_id IN ($invoiceIds)";
    $scopeMaterial   = " AND invoice_id IN ($invoiceIds)";
    $scopeCommission = $eid > 0 ? " AND doctor_id = $eid" : '';
    $scopeExpense    = '';
}

    // التحقق من وجود عمود payment_id (بعد تشغيل سكريبت الترحيل)
    $hasPaymentId = false;
    try {
        $pdo->query("SELECT payment_id FROM receivables LIMIT 1");
        $hasPaymentId = true;
    } catch (PDOException $e) {
        $hasPaymentId = false;
    }
    $typeIn = "AND transaction_type IN ('PAYMENT','ADVANCE')";
    $recFilter = $hasPaymentId ? "AND payment_id IS NULL $typeIn" : $typeIn;
    $recFilterR = $hasPaymentId ? "AND r.payment_id IS NULL $typeIn" : "AND r.transaction_type IN ('PAYMENT','ADVANCE')";
    // استبعاد سندات تطبيق الدفعة تحت الحساب (نقد سبق احتسابه وقت الاستلام)
    $creditApplied = "SELECT receivable_id FROM patient_credit_consumptions WHERE receivable_id IS NOT NULL";
    $creditExclR = "AND r.id NOT IN ($creditApplied)";
    $creditExclP = "AND p.receivable_id NOT IN ($creditApplied)";
    
    // 1+2+4. الملخص المالي الموحّد (أساس نقدي - مصدر حقيقة واحد)
    $common_data = [
        'revenue' => ['total' => 0, 'count' => 0],
        'expenses' => ['total' => 0, 'count' => 0]
    ];
    $fin = getFinancialSummary($pdo, $date_from, $date_to, [
        'receivables' => $scopeReceivable,
        'payments'    => $scopePaymentInc,
        'material'    => $scopeMaterial,
        'commission'  => $scopeCommission,
    ]);
    $common_data['revenue']['total'] = $fin['revenue'];
    $common_data['revenue']['count'] = $fin['revenue_count'];
    $common_data['expenses']['total'] = $fin['expenses'];
    $common_data['expenses']['count'] = 0;
    $common_data['net_profit'] = $fin['net_profit'];
    $common_data['profit_margin'] = $fin['profit_margin'];

    // مقاييس إضافية للعرض
    $common_data['collections'] = $fin['collections'];
    $common_data['refunds'] = $fin['refunds'];
    $common_data['advances_received'] = $fin['advances_received'];
    $common_data['material_revenue'] = $fin['material_revenue'];
    $common_data['commission'] = $fin['commission'];
    $common_data['credit_balance'] = $fin['credit_balance'];

    // متوافق مع المتغيرات القديمة المستخدمة في تقارير فرعية
    $revenue_data = $common_data['revenue'];
    $expenses_data = $common_data['expenses'];
    $revenue_payments = ['total' => 0, 'count' => 0];
    $revenue_receivables = ['total' => 0, 'count' => 0];
    $supplier_paid = ['total' => 0, 'count' => 0];
    $other_outgoing = ['total' => 0, 'count' => 0];
    
    // ==================== تقارير محددة ====================
    
    // تقرير الإيرادات حسب طريقة الدفع (من payments + receivables)
    $revenue_by_method = [];
    $stmt = $pdo->prepare("
        SELECT 
            COALESCE(pm.method_name_ar, 'غير محدد') as method_name,
            COUNT(*) as count,
            COALESCE(SUM(combined.amount), 0) as total
        FROM (
            SELECT p.payment_method as method_code, p.amount_in_base_currency as amount, p.payment_date
            FROM payments p
            WHERE p.direction = 'INCOMING' AND p.status = 'COMPLETED' AND p.deleted_at IS NULL $scopePaymentInc
            UNION ALL
            SELECT pm2.method_code, r.amount_in_usd, r.payment_date
            FROM receivables r
            LEFT JOIN payment_methods pm2 ON r.method_id = pm2.id
            WHERE r.status = 'COMPLETED' AND r.deleted_at IS NULL $scopeReceivable {$recFilterR}
        ) combined
        LEFT JOIN payment_methods pm ON combined.method_code = pm.method_code
        WHERE DATE(combined.payment_date) BETWEEN ? AND ?
        GROUP BY pm.method_name_ar
        ORDER BY total DESC
    ");
    $stmt->execute([$date_from, $date_to]);
    $revenue_by_method = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // تقرير المصروفات حسب الفئة (من operating_expenses + فواتير الموردين + payments صادر)
    $expenses_by_category = [];
    try {
        $stmt = $pdo->prepare("
            SELECT 
                combined.category_name,
                COUNT(*) as count,
                COALESCE(SUM(combined.amount), 0) as total
            FROM (
                SELECT ec.category_name_ar as category_name, oe.amount_in_base_currency as amount
                FROM operating_expenses oe
                LEFT JOIN expense_categories ec ON oe.expense_category_id = ec.id
                WHERE oe.deleted_at IS NULL AND oe.approval_status = 'APPROVED' $scopeExpense AND DATE(oe.expense_date) BETWEEN ? AND ?
                UNION ALL
                SELECT 'موردون' as category_name, p.amount_in_base_currency as amount
                FROM payments p
                WHERE p.direction = 'OUTGOING' AND p.status = 'COMPLETED' AND p.deleted_at IS NULL $scopeExpense
                AND p.source_type = 'SUPPLIER'
                AND DATE(p.payment_date) BETWEEN ? AND ?
                UNION ALL
                SELECT 
                    CASE p.source_type
                        WHEN 'EMPLOYEE' THEN 'رواتب'
                        WHEN 'INSURANCE' THEN 'تأمين'
                        WHEN 'LAB' THEN 'مخابر'
                        WHEN 'OTHER' THEN 'أخرى'
                        ELSE p.source_type
                    END as category_name,
                    p.amount_in_base_currency as amount
                FROM payments p
                WHERE p.direction = 'OUTGOING' AND p.status = 'COMPLETED' AND p.deleted_at IS NULL $scopeExpense
                AND p.source_type NOT IN ('EXPENSE', 'SUPPLIER')
                AND DATE(p.payment_date) BETWEEN ? AND ?
            ) combined
            GROUP BY combined.category_name
            ORDER BY total DESC
        ");
        $stmt->execute([$date_from, $date_to, $date_from, $date_to, $date_from, $date_to]);
        $expenses_by_category = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("خطأ في تقرير المصروفات حسب الفئة: " . $e->getMessage());
        $expenses_by_category = [];
    }
    
    // تقرير الفواتير
    $invoices_report = [];
    $stmt = $pdo->prepare("
        SELECT 
            COUNT(*) as total_invoices,
            COALESCE(SUM(total_amount), 0) as total_amount,
            COALESCE(SUM(paid_amount), 0) as paid_amount,
            COALESCE(SUM(remaining_amount), 0) as remaining_amount,
            COUNT(CASE WHEN status = 'PAID' THEN 1 END) as paid_count,
            COUNT(CASE WHEN status = 'PARTIAL' THEN 1 END) as partial_count,
            COUNT(CASE WHEN status = 'OVERDUE' THEN 1 END) as overdue_count,
            COUNT(CASE WHEN status = 'CANCELLED' THEN 1 END) as cancelled_count
        FROM invoices
        WHERE deleted_at IS NULL
            $scopeInvoices
            AND status != 'CANCELLED'
            AND DATE(invoice_date) BETWEEN ? AND ?
    ");
    $stmt->execute([$date_from, $date_to]);
    $invoices_report = $stmt->fetch(PDO::FETCH_ASSOC);
    
    // تقرير فواتير الموردين
    $supplier_invoices_report = [];
    $stmt = $pdo->prepare("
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
            $scopeExpense
            AND DATE(invoice_date) BETWEEN ? AND ?
    ");
    $stmt->execute([$date_from, $date_to]);
    $supplier_invoices_report = $stmt->fetch(PDO::FETCH_ASSOC);
    
    // تقرير طرق الدفع (من payments + receivables)
    $payment_methods_report = [];
    $stmt = $pdo->prepare("
        SELECT 
            COALESCE(pm.method_name_ar, 'غير محدد') as payment_method,
            COUNT(*) as count,
            COALESCE(SUM(combined.amount_in_usd), 0) as total,
            COALESCE(SUM(combined.amount_paid), 0) as amount_paid
        FROM (
            SELECT p.payment_method as method_code, p.amount_in_base_currency as amount_in_usd, p.amount as amount_paid, p.payment_date
            FROM payments p
            WHERE p.direction = 'INCOMING' AND p.status = 'COMPLETED' AND p.deleted_at IS NULL $scopePaymentInc
            $creditExclP
            UNION ALL
            SELECT pm2.method_code, r.amount_in_usd, r.amount_paid, r.payment_date
            FROM receivables r
            LEFT JOIN payment_methods pm2 ON r.method_id = pm2.id
            WHERE r.status = 'COMPLETED' AND r.deleted_at IS NULL $scopeReceivable {$recFilterR}
            $creditExclR
        ) combined
        LEFT JOIN payment_methods pm ON combined.method_code = pm.method_code
        WHERE DATE(combined.payment_date) BETWEEN ? AND ?
        GROUP BY pm.method_name_ar
        ORDER BY total DESC
    ");
    $stmt->execute([$date_from, $date_to]);
    $payment_methods_report = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // تقرير الضرائب (من invoices)
    $tax_report = [];
    $stmt = $pdo->prepare("
        SELECT 
            COUNT(*) as taxable_invoices,
            COALESCE(SUM(total_amount), 0) as total_amount,
            COALESCE(SUM(tax_amount), 0) as total_tax
        FROM invoices
        WHERE deleted_at IS NULL
            $scopeInvoices
            AND tax_amount > 0
            AND DATE(invoice_date) BETWEEN ? AND ?
    ");
    $stmt->execute([$date_from, $date_to]);
    $tax_report = $stmt->fetch(PDO::FETCH_ASSOC);
    
    // تقرير المقارنة السنوية
    $comparative_data = [];
    if ($report_type == 'comparative') {
        $prev_year = $year - 1;
        
        // الإيرادات للعام الحالي (من payments + receivables) — مع استبعاد تطبيقات الرصيد المقدم
        $stmt = $pdo->prepare("
            SELECT 
                MONTH(combined.payment_date) as month,
                COALESCE(SUM(combined.amount), 0) as revenue
            FROM (
                SELECT payment_date, amount_in_base_currency as amount
                FROM payments
                WHERE direction = 'INCOMING' AND status = 'COMPLETED' AND deleted_at IS NULL $scopePaymentInc
                  AND receivable_id NOT IN ($creditApplied) AND YEAR(payment_date) = ?
                UNION ALL
                SELECT payment_date, amount_in_usd
                FROM receivables
                WHERE status = 'COMPLETED' AND deleted_at IS NULL $scopeReceivable {$recFilter}
                  AND id NOT IN ($creditApplied) AND YEAR(payment_date) = ?
            ) combined
            GROUP BY MONTH(combined.payment_date)
        ");
        $stmt->execute([$year, $year]);
        $current_revenue = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // المصروفات للعام الحالي (تشغيلية + موردون + أخرى — أساس نقدي)
        $stmt = $pdo->prepare("
            SELECT 
                MONTH(combined.expense_date) as month,
                COALESCE(SUM(combined.amount), 0) as expenses
            FROM (
                SELECT expense_date, amount_in_base_currency as amount
                FROM operating_expenses
                WHERE 1=1 $scopeExpense AND YEAR(expense_date) = ?
                UNION ALL
                SELECT payment_date as expense_date, amount_in_base_currency as amount
                FROM payments
                WHERE direction = 'OUTGOING' AND status = 'COMPLETED' AND deleted_at IS NULL $scopeExpense
                  AND source_type = 'SUPPLIER' AND YEAR(payment_date) = ?
                UNION ALL
                SELECT payment_date as expense_date, amount_in_base_currency as amount
                FROM payments
                WHERE direction = 'OUTGOING' AND status = 'COMPLETED' AND deleted_at IS NULL $scopeExpense
                  AND source_type NOT IN ('EXPENSE','SUPPLIER') AND YEAR(payment_date) = ?
            ) combined
            GROUP BY MONTH(combined.expense_date)
        ");
        $stmt->execute([$year, $year, $year]);
        $current_expenses = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // الإيرادات للعام السابق (من payments + receivables) — مع استبعاد تطبيقات الرصيد المقدم
        $stmt = $pdo->prepare("
            SELECT 
                MONTH(combined.payment_date) as month,
                COALESCE(SUM(combined.amount), 0) as revenue
            FROM (
                SELECT payment_date, amount_in_base_currency as amount
                FROM payments
                WHERE direction = 'INCOMING' AND status = 'COMPLETED' AND deleted_at IS NULL $scopePaymentInc
                  AND receivable_id NOT IN ($creditApplied) AND YEAR(payment_date) = ?
                UNION ALL
                SELECT payment_date, amount_in_usd
                FROM receivables
                WHERE status = 'COMPLETED' AND deleted_at IS NULL $scopeReceivable {$recFilter}
                  AND id NOT IN ($creditApplied) AND YEAR(payment_date) = ?
            ) combined
            GROUP BY MONTH(combined.payment_date)
        ");
        $stmt->execute([$prev_year, $prev_year]);
        $prev_revenue = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // المصروفات للعام السابق
        $stmt = $pdo->prepare("
            SELECT 
                MONTH(expense_date) as month,
                COALESCE(SUM(amount_in_base_currency), 0) as expenses
            FROM operating_expenses
            WHERE 1=1 $scopeExpense AND YEAR(expense_date) = ?
            GROUP BY MONTH(expense_date)
        ");
        $stmt->execute([$prev_year]);
        $prev_expenses = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        for ($i = 1; $i <= 12; $i++) {
            $current_rev = 0;
            $current_exp = 0;
            $prev_rev = 0;
            $prev_exp = 0;
            
            foreach ($current_revenue as $d) {
                if ($d['month'] == $i) { $current_rev = $d['revenue']; break; }
            }
            foreach ($current_expenses as $d) {
                if ($d['month'] == $i) { $current_exp = $d['expenses']; break; }
            }
            foreach ($prev_revenue as $d) {
                if ($d['month'] == $i) { $prev_rev = $d['revenue']; break; }
            }
            foreach ($prev_expenses as $d) {
                if ($d['month'] == $i) { $prev_exp = $d['expenses']; break; }
            }
            
            $comparative_data[] = [
                'month' => getMonthName($i),
                'current_revenue' => $current_rev,
                'current_expenses' => $current_exp,
                'current_profit' => $current_rev - $current_exp,
                'prev_revenue' => $prev_rev,
                'prev_expenses' => $prev_exp,
                'prev_profit' => $prev_rev - $prev_exp,
                'revenue_change' => $prev_rev > 0 ? (($current_rev - $prev_rev) / $prev_rev) * 100 : 0
            ];
        }
    }
    
    // تقرير الإيرادات الشهرية (من payments + receivables)
    $monthly_revenue = [];
    $stmt = $pdo->prepare("
        SELECT 
            MONTH(combined.payment_date) as month,
            COALESCE(SUM(combined.amount), 0) as total
        FROM (
            SELECT payment_date, amount_in_base_currency as amount
            FROM payments
            WHERE direction = 'INCOMING' AND status = 'COMPLETED' AND deleted_at IS NULL $scopePaymentInc AND YEAR(payment_date) = ?
            UNION ALL
            SELECT payment_date, amount_in_usd
            FROM receivables
            WHERE status = 'COMPLETED' AND deleted_at IS NULL $scopeReceivable {$recFilter} AND YEAR(payment_date) = ?
        ) combined
        GROUP BY MONTH(combined.payment_date)
        ORDER BY month
    ");
    $stmt->execute([$year, $year]);
    $monthly_revenue = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // تقرير المصروفات الشهرية
    $monthly_expenses = [];
    $stmt = $pdo->prepare("
        SELECT 
            MONTH(expense_date) as month,
            COALESCE(SUM(amount_in_base_currency), 0) as total
        FROM operating_expenses
        WHERE 1=1 $scopeExpense AND YEAR(expense_date) = ?
        GROUP BY MONTH(expense_date)
        ORDER BY month
    ");
    $stmt->execute([$year]);
    $monthly_expenses = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // أفضل 10 عملاء (من payments + receivables)
    $top_clients = [];
    $stmt = $pdo->prepare("
        SELECT 
            combined.patient_id,
            CONCAT(p.first_name, ' ', IFNULL(p.father_name, ''), ' ', p.last_name) as patient_name,
            COUNT(*) as receipts_count,
            COALESCE(SUM(combined.amount), 0) as total_amount
        FROM (
            SELECT p.source_id as patient_id, p.amount_in_base_currency as amount
            FROM payments p
            WHERE p.direction = 'INCOMING' AND p.source_type = 'PATIENT'
                AND p.status = 'COMPLETED' AND p.deleted_at IS NULL $scopePaymentInc
                AND DATE(p.payment_date) BETWEEN ? AND ?
            UNION ALL
            SELECT r.patient_id, r.amount_in_usd
            FROM receivables r
            WHERE r.status = 'COMPLETED' AND r.deleted_at IS NULL $scopeReceivable {$recFilterR}
                AND DATE(r.payment_date) BETWEEN ? AND ?
        ) combined
        JOIN patients p ON combined.patient_id = p.id
        GROUP BY combined.patient_id, p.first_name, p.father_name, p.last_name
        ORDER BY total_amount DESC
        LIMIT 10
    ");
    $stmt->execute([$date_from, $date_to, $date_from, $date_to]);
    $top_clients = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
} catch (PDOException $e) {
    error_log("خطأ في جلب البيانات المالية: " . $e->getMessage());
    $common_data = ['revenue' => ['total' => 0, 'count' => 0], 'expenses' => ['total' => 0, 'count' => 0], 'net_profit' => 0, 'profit_margin' => 0];
    $revenue_by_method = [];
    $expenses_by_category = [];
    $invoices_report = ['total_invoices' => 0, 'total_amount' => 0, 'paid_amount' => 0, 'remaining_amount' => 0, 'paid_count' => 0, 'partial_count' => 0, 'overdue_count' => 0];
    $supplier_invoices_report = ['total_invoices' => 0, 'total_amount' => 0, 'paid_amount' => 0, 'remaining_amount' => 0, 'paid_count' => 0, 'partial_count' => 0, 'overdue_count' => 0];
    $payment_methods_report = [];
    $tax_report = ['taxable_invoices' => 0, 'total_amount' => 0, 'total_tax' => 0];
    $comparative_data = [];
    $monthly_revenue = [];
    $monthly_expenses = [];
    $top_clients = [];
}

// تجهيز بيانات المخطط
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

$clinic_info = getClinicInfo($pdo);
// header.php يفتح المستند كاملاً (DOCTYPE/head بالأصول/body) — لا هيكل ذاتي هنا
$page_title = 'التقارير المالية المتقدمة';
include '../../includes/header.php';
?>

<div class="container-fluid py-4 px-3 px-md-4">
    
    <!-- عنوان الصفحة -->
    <div class="page-header">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h4 class="mb-1"><i class="bi bi-file-text me-2"></i> التقارير المالية المتقدمة</h4>
                <p class="mb-0 opacity-75">تحليل شامل للإيرادات والمصروفات والأرباح مع تقارير متعددة</p>
            </div>
            <div class="d-flex gap-2 no-print">
                <a href="renumber_receipts.php" class="btn btn-outline-warning" title="للمدير فقط">
                    <i class="bi bi-arrow-repeat me-1"></i> إعادة ترقيم
                </a>
                <a href="reconciliation.php" class="btn btn-light">
                    <i class="bi bi-shield-check me-1"></i> تقرير التسوية
                </a>
                <a href="../disbursements/disbursements.php?action=report" class="btn btn-light">
                    <i class="bi bi-cash-stack me-1"></i> تقرير الصرفيات
                </a>
                <a href="financial_monitoring.php" class="btn btn-outline-primary">
                    <i class="bi bi-shield-check me-1"></i> المراقبة المالية
                </a>
                <a href="cash_closing.php" class="btn btn-outline-success">
                    <i class="bi bi-cash-coin me-1"></i> إقفال الصندوق
                </a>
                <button onclick="window.print()" class="btn btn-light">
                    <i class="bi bi-printer me-1"></i> طباعة
                </button>
            </div>
        </div>
    </div>

    <!-- فلتر التقارير -->
    <div class="filter-section no-print">
        <form method="GET" action="?" class="row g-3 align-items-end" id="reportForm">
            <div class="col-md-5">
                <label class="form-label fw-semibold">نوع التقرير</label>
                <select name="report_type" class="form-select" onchange="this.form.submit()">
                    <option value="income_statement" <?php echo $report_type == 'income_statement' ? 'selected' : ''; ?>>قائمة الدخل</option>
                    <option value="balance_sheet" <?php echo $report_type == 'balance_sheet' ? 'selected' : ''; ?>>الميزانية العمومية</option>
                    <option value="cash_flow" <?php echo $report_type == 'cash_flow' ? 'selected' : ''; ?>>التدفقات النقدية</option>
                    <option value="invoices" <?php echo $report_type == 'invoices' ? 'selected' : ''; ?>>تقرير الفواتير</option>
                    <option value="tax_report" <?php echo $report_type == 'tax_report' ? 'selected' : ''; ?>>تقرير الضرائب</option>
                    <option value="comparative" <?php echo $report_type == 'comparative' ? 'selected' : ''; ?>>المقارنة السنوية</option>
                    <option value="profit_loss" <?php echo $report_type == 'profit_loss' ? 'selected' : ''; ?>>الأرباح والخسائر</option>
                    <option value="payment_methods" <?php echo $report_type == 'payment_methods' ? 'selected' : ''; ?>>طرق الدفع</option>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label fw-semibold">الفترة</label>
                <div class="btn-group w-100" role="group">
                    <a href="?period=today&report_type=<?php echo $report_type; ?>" 
                       class="btn btn-light btn-sm <?php echo $period == 'today' ? 'active' : ''; ?>">اليوم</a>
                    <a href="?period=week&report_type=<?php echo $report_type; ?>" 
                       class="btn btn-light btn-sm <?php echo $period == 'week' ? 'active' : ''; ?>">أسبوع</a>
                    <a href="?period=month&year=<?php echo $year; ?>&month=<?php echo $month; ?>&report_type=<?php echo $report_type; ?>" 
                       class="btn btn-light btn-sm <?php echo $period == 'month' ? 'active' : ''; ?>">شهر</a>
                    <a href="?period=year&year=<?php echo $year; ?>&report_type=<?php echo $report_type; ?>" 
                       class="btn btn-light btn-sm <?php echo $period == 'year' ? 'active' : ''; ?>">سنة</a>
                </div>
            </div>
            <div class="col-md-2">
                <label class="form-label fw-semibold">السنة</label>
                <select name="year" class="form-select" onchange="this.form.submit()">
                    <?php for ($y = date('Y') - 3; $y <= date('Y'); $y++): ?>
                        <option value="<?php echo $y; ?>" <?php echo $year == $y ? 'selected' : ''; ?>><?php echo $y; ?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label fw-semibold">الشهر</label>
                <select name="month" class="form-select" onchange="this.form.submit()">
                    <?php for ($m = 1; $m <= 12; $m++): ?>
                        <option value="<?php echo $m; ?>" <?php echo $month == $m ? 'selected' : ''; ?>><?php echo getMonthName($m); ?></option>
                    <?php endfor; ?>
                </select>
            </div>
        </form>
        
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 text-muted small p-2 bg-light rounded mt-3">
            <div>
                <i class="bi bi-info-circle me-2"></i>
                <strong>الفترة:</strong> <?php echo date('Y-m-d', strtotime($date_from)); ?> - <?php echo date('Y-m-d', strtotime($date_to)); ?>
                <span class="mx-2">|</span>
                <strong>التقرير:</strong> <?php echo getReportTypeName($report_type); ?>
            </div>
            <?php if (!isAdminOrAccountant()): ?>
            <span class="badge bg-info text-dark rounded-pill">
                <i class="bi bi-person-badge me-1"></i> بياناتك فقط: <?php echo safeHtml($_SESSION['full_name'] ?? ''); ?>
            </span>
            <?php else: ?>
            <span class="badge bg-secondary rounded-pill">
                <i class="bi bi-globe me-1"></i> جميع البيانات
            </span>
            <?php endif; ?>
        </div>
    </div>

    <!-- ==================== قائمة الدخل ==================== -->
    <?php if ($report_type == 'income_statement'): ?>
    <div class="card">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h5 class="mb-0"><i class="bi bi-graph-up me-2 text-primary"></i> قائمة الدخل</h5>
            <button class="btn btn-sm btn-light no-print" onclick="window.print()"><i class="bi bi-printer me-1"></i> طباعة</button>
        </div>
        
        <div class="row g-3 mb-4">
            <div class="col-md-4">
                <div class="stat-card">
                    <div class="stat-value text-success"><?php echo formatCurrency($common_data['revenue']['total']); ?></div>
                    <div class="stat-label">إجمالي الإيرادات</div>
                    <small><?php echo number_format($common_data['revenue']['count']); ?> عملية</small>
                </div>
            </div>
            <div class="col-md-4">
                <div class="stat-card">
                    <div class="stat-value text-danger"><?php echo formatCurrency($common_data['expenses']['total']); ?></div>
                    <div class="stat-label">إجمالي المصروفات</div>
                    <small><?php echo number_format($common_data['expenses']['count']); ?> عملية</small>
                </div>
            </div>
            <div class="col-md-4">
                <div class="stat-card">
                    <div class="stat-value <?php echo $common_data['net_profit'] >= 0 ? 'text-success' : 'text-danger'; ?>">
                        <?php echo formatCurrency($common_data['net_profit']); ?>
                    </div>
                    <div class="stat-label">صافي الدخل (الربح)</div>
                    <small>هامش ربح <?php echo number_format($common_data['profit_margin'], 1); ?>%</small>
                </div>
            </div>
        </div>

        <div class="row g-3 mb-2">
            <div class="col-md-3">
                <div class="stat-card border-info">
                    <div class="stat-value text-info"><?php echo formatCurrency($common_data['material_revenue']); ?></div>
                    <div class="stat-label">مبيعات المواد (القيمة)</div>
                    <small>من material_sales — مُدرجة ضمن التحصيل</small>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card border-warning">
                    <div class="stat-value text-warning"><?php echo formatCurrency($common_data['commission']); ?></div>
                    <div class="stat-label">عمولات الأطباء</div>
                    <small>من doctor_revenues</small>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card border-secondary">
                    <div class="stat-value text-secondary"><?php echo formatCurrency($common_data['collections']); ?></div>
                    <div class="stat-label">إجمالي التحصيل النقدي</div>
                    <small>شامل الدفعات تحت الحساب</small>
                </div>
            </div>
            <?php if (isAdminOrAccountant()): ?>
            <div class="col-md-3">
                <div class="stat-card border-dark">
                    <div class="stat-value text-dark"><?php echo formatCurrency($common_data['credit_balance']); ?></div>
                    <div class="stat-label">رصيد تحت الحساب المتبقي</div>
                    <small>دفعات مقدمة غير مستهلكة</small>
                </div>
            </div>
            <?php endif; ?>
        </div>
        
        <div class="row">
            <div class="col-md-6">
                <h6 class="mb-3 text-success"><i class="bi bi-cash-stack me-2"></i> تفاصيل الإيرادات</h6>
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead class="table-light">
                            <tr><th>طريقة الدفع</th><th class="text-center">العدد</th><th class="text-end">المبلغ</th><th class="text-end">النسبة</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($revenue_by_method as $method): 
                                $percentage = $common_data['revenue']['total'] > 0 ? ($method['total'] / $common_data['revenue']['total'] * 100) : 0;
                            ?>
                            <tr><td><?php echo safeHtml($method['method_name'] ?? 'غير محدد'); ?></td>
                                <td class="text-center"><?php echo number_format($method['count']); ?></td>
                                <td class="text-end"><?php echo formatCurrency($method['total']); ?></td>
                                <td class="text-end"><?php echo number_format($percentage, 1); ?>%</td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot class="table-light"><tr class="fw-bold"><td>الإجمالي</td>
                            <td class="text-center"><?php echo number_format($common_data['revenue']['count']); ?></td>
                            <td class="text-end"><?php echo formatCurrency($common_data['revenue']['total']); ?></td>
                            <td class="text-end">100%</td>
                        </tr></tfoot>
                    </table>
                </div>
            </div>
            <div class="col-md-6">
                <h6 class="mb-3 text-danger"><i class="bi bi-receipt me-2"></i> تفاصيل المصروفات</h6>
                <div class="table-responsive">
                    <table class="table table-sm">
                        <thead class="table-light"><tr><th>فئة المصروف</th><th class="text-center">العدد</th><th class="text-end">المبلغ</th><th class="text-end">النسبة</th></tr></thead>
                        <tbody>
                            <?php foreach ($expenses_by_category as $cat): 
                                $percentage = $common_data['expenses']['total'] > 0 ? ($cat['total'] / $common_data['expenses']['total'] * 100) : 0;
                            ?>
                            <tr><td><?php echo safeHtml($cat['category_name'] ?? 'أخرى'); ?></td>
                                <td class="text-center"><?php echo number_format($cat['count']); ?></td>
                                <td class="text-end"><?php echo formatCurrency($cat['total']); ?></td>
                                <td class="text-end"><?php echo number_format($percentage, 1); ?>%</td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot class="table-light"><tr class="fw-bold"><td>الإجمالي</td>
                            <td class="text-center"><?php echo number_format($common_data['expenses']['count']); ?></td>
                            <td class="text-end"><?php echo formatCurrency($common_data['expenses']['total']); ?></td>
                            <td class="text-end">100%</td>
                        </tr></tfoot>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ==================== الميزانية العمومية ==================== -->
    <?php if ($report_type == 'balance_sheet'): ?>
    <div class="card">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h5 class="mb-0"><i class="bi bi-pie-chart me-2 text-primary"></i> الميزانية العمومية</h5>
            <button class="btn btn-sm btn-light no-print" onclick="window.print()"><i class="bi bi-printer me-1"></i> طباعة</button>
        </div>
        
        <div class="row">
            <div class="col-md-6">
                <div class="summary-box mb-3">
                    <h6 class="text-success mb-3"><i class="bi bi-building me-2"></i> الأصول</h6>
                    <div class="d-flex justify-content-between mb-2">
                        <span>النقدية المحصلة</span>
                        <strong><?php echo formatCurrency($common_data['revenue']['total']); ?></strong>
                    </div>
                    <div class="d-flex justify-content-between mb-2">
                        <span>المستحقات (فواتير غير مدفوعة)</span>
                        <strong><?php echo formatCurrency($invoices_report['remaining_amount']); ?></strong>
                    </div>
                    <div class="d-flex justify-content-between pt-2 border-top">
                        <span class="fw-bold">إجمالي الأصول</span>
                        <strong class="text-success fs-5"><?php echo formatCurrency($common_data['revenue']['total'] + $invoices_report['remaining_amount']); ?></strong>
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="summary-box mb-3">
                    <h6 class="text-danger mb-3"><i class="bi bi-credit-card me-2"></i> الالتزامات</h6>
                    <div class="d-flex justify-content-between mb-2">
                        <span>مستحقات للموردين</span>
                        <strong><?php echo formatCurrency($supplier_invoices_report['remaining_amount']); ?></strong>
                    </div>
                    <div class="d-flex justify-content-between mb-2">
                        <span>مصروفات مستحقة</span>
                        <strong><?php echo formatCurrency(0); ?></strong>
                    </div>
                    <div class="d-flex justify-content-between pt-2 border-top">
                        <span class="fw-bold">إجمالي الالتزامات</span>
                        <strong class="text-danger fs-5"><?php echo formatCurrency($supplier_invoices_report['remaining_amount']); ?></strong>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ==================== التدفقات النقدية ==================== -->
    <?php if ($report_type == 'cash_flow'): ?>
    <div class="card">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h5 class="mb-0"><i class="bi bi-cash-stack me-2 text-primary"></i> قائمة التدفقات النقدية</h5>
            <button class="btn btn-sm btn-light no-print" onclick="window.print()"><i class="bi bi-printer me-1"></i> طباعة</button>
        </div>
        
        <div class="row">
            <div class="col-md-6">
                <div class="summary-box mb-3">
                    <h6 class="text-success mb-3"><i class="bi bi-arrow-down-up me-2"></i> التدفقات النقدية الداخلة</h6>
                    <div class="d-flex justify-content-between mb-2">
                        <span>مدفوعات من المرضى</span>
                        <strong><?php echo formatCurrency($common_data['revenue']['total']); ?></strong>
                    </div>
                    <div class="d-flex justify-content-between pt-2 border-top">
                        <span class="fw-bold">إجمالي التدفقات الداخلة</span>
                        <strong class="text-success"><?php echo formatCurrency($common_data['revenue']['total']); ?></strong>
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="summary-box mb-3">
                    <h6 class="text-danger mb-3"><i class="bi bi-arrow-up-short me-2"></i> التدفقات النقدية الخارجة</h6>
                    <div class="d-flex justify-content-between mb-2">
                        <span>مدفوعات للموردين</span>
                        <strong><?php echo formatCurrency($common_data['expenses']['total']); ?></strong>
                    </div>
                    <div class="d-flex justify-content-between pt-2 border-top">
                        <span class="fw-bold">إجمالي التدفقات الخارجة</span>
                        <strong class="text-danger"><?php echo formatCurrency($common_data['expenses']['total']); ?></strong>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="summary-box mt-3">
            <div class="row">
                <div class="col-md-12">
                    <div class="text-center">
                        <small class="text-muted">صافي التدفق النقدي</small>
                        <div class="fs-3 fw-bold <?php echo $common_data['net_profit'] >= 0 ? 'text-success' : 'text-danger'; ?>">
                            <?php echo formatCurrency($common_data['net_profit']); ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ==================== تقرير الفواتير ==================== -->
    <?php if ($report_type == 'invoices'): ?>
    <div class="card">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h5 class="mb-0"><i class="bi bi-receipt me-2 text-primary"></i> تقرير الفواتير</h5>
            <button class="btn btn-sm btn-light no-print" onclick="window.print()"><i class="bi bi-printer me-1"></i> طباعة</button>
        </div>
        
        <div class="row g-3 mb-4">
            <div class="col-md-3">
                <div class="stat-card">
                    <div class="stat-value"><?php echo formatNumber($invoices_report['total_invoices']); ?></div>
                    <div class="stat-label">إجمالي الفواتير</div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card">
                    <div class="stat-value text-success"><?php echo formatNumber($invoices_report['paid_count']); ?></div>
                    <div class="stat-label">مدفوعة بالكامل</div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card">
                    <div class="stat-value text-warning"><?php echo formatNumber($invoices_report['partial_count']); ?></div>
                    <div class="stat-label">مدفوعة جزئياً</div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card">
                    <div class="stat-value text-danger"><?php echo formatNumber($invoices_report['overdue_count']); ?></div>
                    <div class="stat-label">متأخرة</div>
                </div>
            </div>
        </div>
        
        <div class="row">
            <div class="col-md-6">
                <div class="bg-light p-3 rounded border">
                    <h6 class="mb-3">فواتير المرضى</h6>
                    <div class="d-flex justify-content-between mb-2">
                        <span>إجمالي الفواتير</span>
                        <strong><?php echo formatCurrency($invoices_report['total_amount']); ?></strong>
                    </div>
                    <div class="d-flex justify-content-between mb-2">
                        <span>المبلغ المدفوع</span>
                        <strong class="text-success"><?php echo formatCurrency($invoices_report['paid_amount']); ?></strong>
                    </div>
                    <div class="d-flex justify-content-between mb-2">
                        <span>المبلغ المتبقي</span>
                        <strong class="text-danger"><?php echo formatCurrency($invoices_report['remaining_amount']); ?></strong>
                    </div>
                    <div class="progress mt-2" style="height: 8px;">
                        <div class="progress-bar bg-success" style="width: <?php echo $invoices_report['total_amount'] > 0 ? ($invoices_report['paid_amount'] / $invoices_report['total_amount'] * 100) : 0; ?>%;"></div>
                    </div>
                    <small class="text-muted">نسبة التحصيل: <?php echo $invoices_report['total_amount'] > 0 ? number_format(($invoices_report['paid_amount'] / $invoices_report['total_amount'] * 100), 1) : 0; ?>%</small>
                </div>
            </div>
            <div class="col-md-6">
                <div class="bg-light p-3 rounded border">
                    <h6 class="mb-3">فواتير الموردين</h6>
                    <div class="d-flex justify-content-between mb-2">
                        <span>إجمالي الفواتير</span>
                        <strong><?php echo formatCurrency($supplier_invoices_report['total_amount']); ?></strong>
                    </div>
                    <div class="d-flex justify-content-between mb-2">
                        <span>المبلغ المدفوع</span>
                        <strong class="text-success"><?php echo formatCurrency($supplier_invoices_report['paid_amount']); ?></strong>
                    </div>
                    <div class="d-flex justify-content-between mb-2">
                        <span>المبلغ المتبقي</span>
                        <strong class="text-danger"><?php echo formatCurrency($supplier_invoices_report['remaining_amount']); ?></strong>
                    </div>
                    <div class="progress mt-2" style="height: 8px;">
                        <div class="progress-bar bg-danger" style="width: <?php echo $supplier_invoices_report['total_amount'] > 0 ? ($supplier_invoices_report['paid_amount'] / $supplier_invoices_report['total_amount'] * 100) : 0; ?>%;"></div>
                    </div>
                    <small class="text-muted">نسبة السداد: <?php echo $supplier_invoices_report['total_amount'] > 0 ? number_format(($supplier_invoices_report['paid_amount'] / $supplier_invoices_report['total_amount'] * 100), 1) : 0; ?>%</small>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ==================== تقرير الضرائب ==================== -->
    <?php if ($report_type == 'tax_report'): ?>
    <div class="card">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h5 class="mb-0"><i class="bi bi-calculator me-2 text-primary"></i> تقرير الضرائب</h5>
            <button class="btn btn-sm btn-light no-print" onclick="window.print()"><i class="bi bi-printer me-1"></i> طباعة</button>
        </div>
        
        <div class="row">
            <div class="col-md-4">
                <div class="stat-card">
                    <div class="stat-value"><?php echo formatNumber($tax_report['taxable_invoices']); ?></div>
                    <div class="stat-label">الفواتير الخاضعة للضريبة</div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="stat-card">
                    <div class="stat-value"><?php echo formatCurrency($tax_report['total_amount']); ?></div>
                    <div class="stat-label">القيمة الخاضعة للضريبة</div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="stat-card">
                    <div class="stat-value text-warning"><?php echo formatCurrency($tax_report['total_tax']); ?></div>
                    <div class="stat-label">إجمالي الضريبة</div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ==================== تقرير المقارنة السنوية ==================== -->
    <?php if ($report_type == 'comparative' && !empty($comparative_data)): ?>
    <div class="card">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h5 class="mb-0"><i class="bi bi-graph-up me-2 text-primary"></i> تقرير المقارنة السنوية: <?php echo $year; ?> مقابل <?php echo $year - 1; ?></h5>
            <button class="btn btn-sm btn-light no-print" onclick="window.print()"><i class="bi bi-printer me-1"></i> طباعة</button>
        </div>
        
        <div class="table-responsive">
            <table class="table table-bordered table-hover">
                <thead class="table-light">
                    <tr class="text-center">
                        <th>الشهر</th>
                        <th colspan="2"><?php echo $year; ?></th>
                        <th colspan="2"><?php echo $year - 1; ?></th>
                        <th>التغير %</th>
                    </tr>
                    <tr class="text-center">
                        <th></th>
                        <th>الإيرادات</th><th>الربح</th>
                        <th>الإيرادات</th><th>الربح</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($comparative_data as $data): ?>
                    <tr>
                        <td class="fw-bold"><?php echo $data['month']; ?></td>
                        <td class="text-end text-success"><?php echo formatCurrency($data['current_revenue']); ?></td>
                        <td class="text-end <?php echo $data['current_profit'] >= 0 ? 'text-success' : 'text-danger'; ?>">
                            <?php echo formatCurrency($data['current_profit']); ?>
                        </td>
                        <td class="text-end text-success"><?php echo formatCurrency($data['prev_revenue']); ?></td>
                        <td class="text-end <?php echo $data['prev_profit'] >= 0 ? 'text-success' : 'text-danger'; ?>">
                            <?php echo formatCurrency($data['prev_profit']); ?>
                        </td>
                        <td class="text-center <?php echo $data['revenue_change'] >= 0 ? 'text-success' : 'text-danger'; ?>">
                            <?php echo number_format($data['revenue_change'], 1); ?>%
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <!-- ==================== تقرير الأرباح والخسائر ==================== -->
    <?php if ($report_type == 'profit_loss'): ?>
    <div class="card">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h5 class="mb-0"><i class="bi bi-bar-chart-line me-2 text-primary"></i> تقرير الأرباح والخسائر</h5>
            <button class="btn btn-sm btn-light no-print" onclick="window.print()"><i class="bi bi-printer me-1"></i> طباعة</button>
        </div>
        
        <div class="row g-3 mb-4">
            <div class="col-md-6">
                <div class="bg-light p-3 rounded border">
                    <h6 class="mb-3">ملخص الفترة</h6>
                    <div class="d-flex justify-content-between mb-2">
                        <span>إجمالي الإيرادات</span>
                        <strong class="text-success"><?php echo formatCurrency($common_data['revenue']['total']); ?></strong>
                    </div>
                    <div class="d-flex justify-content-between mb-2">
                        <span>إجمالي المصروفات</span>
                        <strong class="text-danger"><?php echo formatCurrency($common_data['expenses']['total']); ?></strong>
                    </div>
                    <div class="d-flex justify-content-between pt-2 border-top">
                        <span class="fw-bold">صافي الربح/الخسارة</span>
                        <strong class="fs-5 <?php echo $common_data['net_profit'] >= 0 ? 'text-success' : 'text-danger'; ?>">
                            <?php echo formatCurrency($common_data['net_profit']); ?>
                        </strong>
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="bg-light p-3 rounded border">
                    <h6 class="mb-3">المؤشرات المالية</h6>
                    <div class="d-flex justify-content-between mb-2">
                        <span>هامش الربح الإجمالي</span>
                        <strong><?php echo number_format($common_data['profit_margin'], 1); ?>%</strong>
                    </div>
                    <?php 
                    $days = (strtotime($date_to) - strtotime($date_from)) / (60 * 60 * 24) + 1;
                    ?>
                    <div class="d-flex justify-content-between mb-2">
                        <span>متوسط الإيراد اليومي</span>
                        <strong><?php echo formatCurrency($common_data['revenue']['total'] / max($days, 1)); ?></strong>
                    </div>
                    <div class="d-flex justify-content-between">
                        <span>متوسط المصروف اليومي</span>
                        <strong><?php echo formatCurrency($common_data['expenses']['total'] / max($days, 1)); ?></strong>
                    </div>
                </div>
            </div>
        </div>
        
        <canvas id="profitLossChart" style="height: 300px;"></canvas>
    </div>
    <?php endif; ?>

    <!-- ==================== تقرير طرق الدفع ==================== -->
    <?php if ($report_type == 'payment_methods'): ?>
    <div class="card">
        <div class="d-flex justify-content-between align-items-center mb-4">
            <h5 class="mb-0"><i class="bi bi-credit-card me-2 text-primary"></i> تقرير طرق الدفع</h5>
            <button class="btn btn-sm btn-light no-print" onclick="window.print()"><i class="bi bi-printer me-1"></i> طباعة</button>
        </div>
        
        <div class="row">
            <div class="col-md-5">
                <canvas id="paymentMethodsChart" style="height: 250px;"></canvas>
            </div>
            <div class="col-md-7">
                <div class="table-responsive">
                    <table class="table table-bordered">
                        <thead class="table-light">
                            <tr>
                                <th>طريقة الدفع</th>
                                <th class="text-center">العدد</th>
                                <th class="text-end">المبلغ</th>
                                <th class="text-end">النسبة</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php 
                            $total_all = array_sum(array_column($payment_methods_report, 'total'));
                            foreach ($payment_methods_report as $method): 
                                $percentage = $total_all > 0 ? ($method['total'] / $total_all * 100) : 0;
                            ?>
                            <tr>
                                <td><?php echo safeHtml($method['payment_method'] ?? 'غير محدد'); ?></td>
                                <td class="text-center"><?php echo number_format($method['count']); ?></td>
                                <td class="text-end fw-bold text-success"><?php echo formatCurrency($method['total']); ?></td>
                                <td class="text-end"><?php echo number_format($percentage, 1); ?>%</td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot class="table-light">
                            <tr class="fw-bold">
                                <td>الإجمالي</td>
                                <td class="text-center"><?php echo number_format(array_sum(array_column($payment_methods_report, 'count'))); ?></td>
                                <td class="text-end"><?php echo formatCurrency($total_all); ?></td>
                                <td class="text-end">100%</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- ==================== المخطط الشهري وأفضل العملاء (بجوار بعضهما) ==================== -->
    <?php if ($report_type != 'comparative' && $report_type != 'payment_methods'): ?>
    <div class="card">
        <div class="row">
            <div class="col-md-6">
                <h6 class="mb-3"><i class="bi bi-bar-chart-line me-2 text-primary"></i> الإيرادات والمصروفات الشهرية (<?php echo $year; ?>)</h6>
                <canvas id="monthlyChart" style="height: 280px; width: 100%;"></canvas>
            </div>
            <div class="col-md-6">
                <h6 class="mb-3"><i class="bi bi-trophy me-2 text-warning"></i> أفضل 10 عملاء</h6>
                <div class="table-responsive" style="max-height: 300px; overflow-y: auto;">
                    <table class="table table-sm table-hover">
                        <thead class="table-light">
                            <tr>
                                <th>#</th>
                                <th>اسم المريض</th>
                                <th class="text-center">عدد الإيصالات</th>
                                <th class="text-end">الإجمالي</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!empty($top_clients)): ?>
                                <?php foreach ($top_clients as $index => $client): ?>
                                <tr>
                                    <td><?php echo $index + 1; ?></td>
                                    <td><?php echo safeHtml($client['patient_name']); ?></td>
                                    <td class="text-center"><?php echo number_format($client['receipts_count']); ?></td>
                                    <td class="text-end"><?php echo formatCurrency($client['total_amount']); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="4" class="text-center text-muted">لا توجد بيانات كافية لعرض أفضل العملاء</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- تذييل التقرير -->
    <div class="text-center text-muted small mt-4 no-print">
        <i class="bi bi-clock-history me-1"></i> تم إنشاء التقرير في: <?php echo date('Y-m-d H:i'); ?>
        <?php if (!isAdminOrAccountant()): ?>
        <span class="mx-2">|</span>
        <i class="bi bi-person-badge me-1"></i> النطاق: بيانات <?php echo safeHtml($_SESSION['full_name'] ?? ''); ?> فقط
        <?php else: ?>
        <span class="mx-2">|</span>
        <i class="bi bi-globe me-1"></i> النطاق: جميع البيانات
        <?php endif; ?>
    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
// المخطط الشهري
const monthlyCtx = document.getElementById('monthlyChart')?.getContext('2d');
if (monthlyCtx) {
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
                    pointRadius: 4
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
                            return context.dataset.label + ': $' + context.raw.toLocaleString();
                        }
                    }
                },
                legend: { position: 'top', rtl: true }
            },
            scales: {
                y: { beginAtZero: true, ticks: { callback: function(value) { return '$' + value.toLocaleString(); } } }
            }
        }
    });
}

// مخطط الأرباح والخسائر
const profitLossCtx = document.getElementById('profitLossChart')?.getContext('2d');
if (profitLossCtx) {
    const monthlyData = <?php echo json_encode($monthly_chart_data); ?>;
    new Chart(profitLossCtx, {
        type: 'line',
        data: {
            labels: monthlyData.map(item => item.month),
            datasets: [{
                label: 'صافي الربح/الخسارة',
                data: monthlyData.map(item => item.profit),
                borderColor: '#ffc107',
                backgroundColor: 'rgba(255, 193, 7, 0.1)',
                fill: true,
                tension: 0.3,
                pointBackgroundColor: '#ffc107',
                pointBorderColor: '#fff',
                pointRadius: 5
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: true,
            plugins: {
                tooltip: {
                    callbacks: {
                        label: function(context) {
                            return 'صافي الربح: $' + context.raw.toLocaleString();
                        }
                    }
                }
            }
        }
    });
}

// مخطط طرق الدفع
const methodsCtx = document.getElementById('paymentMethodsChart')?.getContext('2d');
if (methodsCtx) {
    const methodsData = <?php echo json_encode($payment_methods_report); ?>;
    const methodLabels = methodsData.map(m => m.payment_method || 'غير محدد');
    const methodAmounts = methodsData.map(m => m.total);
    
    new Chart(methodsCtx, {
        type: 'doughnut',
        data: {
            labels: methodLabels,
            datasets: [{
                data: methodAmounts,
                backgroundColor: ['#28a745', '#17a2b8', '#ffc107', '#6f42c1', '#fd7e14', '#20c997', '#dc3545'],
                borderWidth: 0
            }]
        },
        options: {
            responsive: true,
            maintainAspectRatio: true,
            plugins: {
                legend: { position: 'bottom', rtl: true },
                tooltip: {
                    callbacks: {
                        label: function(context) {
                            let total = context.dataset.data.reduce((a, b) => a + b, 0);
                            let percentage = ((context.raw / total) * 100).toFixed(1);
                            return `${context.label}: $${context.raw.toLocaleString()} (${percentage}%)`;
                        }
                    }
                }
            }
        }
    });
}
</script>

<?php include '../../includes/footer.php'; ?>