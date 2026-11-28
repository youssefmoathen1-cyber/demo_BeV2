<?php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/functions.php';

checkPermission('receivables', 'allow_export');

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

$is_admin = isAdminOrAccountant();

// نطاق أرقام السندات (كشف متسلسل من رقم إلى رقم)
$range = receiptNumberRangeFilter($receipt_from, $receipt_to);
$seq_max_rows = 500;
$seq_too_large = $range['sequential'] && ($range['to_seq'] - $range['from_seq'] + 1) > $seq_max_rows;
if ($range['sequential']) {
    $fileSuffix = $range['prefix'] . '-' . $range['year'] . '-' . str_pad((string)$range['from_seq'], $range['pad'], '0', STR_PAD_LEFT)
        . '_to_' . str_pad((string)$range['to_seq'], $range['pad'], '0', STR_PAD_LEFT);
} elseif ($range['active']) {
    $fileSuffix = preg_replace('/[^A-Za-z0-9_-]/', '_', ($receipt_from !== '' ? $receipt_from : 'all') . '_to_' . ($receipt_to !== '' ? $receipt_to : 'all'));
} else {
    $fileSuffix = $date_from . '_to_' . $date_to;
}

// تضمين السندات المحذوفة ناعماً (deleted_at IS NOT NULL) لتتوافق مع صفحة المقبوضات وقاعدة البيانات
$where_conditions = [];
$permission_condition = '';

if ($status_filter === 'cancelled') {
    $where_conditions[] = "r.status = 'CANCELLED'";
} else {
    // الافتراضي: المعتمدة + الملغاة معاً (الملغاة تظهر بخلفية حمراء في Excel)
    $where_conditions[] = "r.status IN ('COMPLETED','CANCELLED')";
    if (!$is_admin) {
        $where_conditions[] = "r.transaction_type = 'PAYMENT'";
    }
}

$params = [];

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
        $permission_condition = "1=0";
    }
    $where_conditions[] = $permission_condition;
}

if (!empty($search)) {
    $where_conditions[] = "(CAST(r.id AS CHAR) LIKE ? OR r.receipt_number LIKE ? OR r.advance_number LIKE ? OR r.batch_id LIKE ? OR i.invoice_number LIKE ? OR p.first_name LIKE ? OR p.last_name LIKE ? OR p.patient_number LIKE ?)";
    for ($i = 0; $i < 8; $i++) $params[] = "%{$search}%";
}

if ($method_id > 0) { $where_conditions[] = "r.method_id = ?"; $params[] = $method_id; }
if (!empty($currency_filter)) { $where_conditions[] = "r.paid_currency = ?"; $params[] = $currency_filter; }
// نطاق أرقام السندات يتجاوز فلتر التاريخ الافتراضي (اليوم)
if (!$range['active'] && !empty($date_from)) { $where_conditions[] = "DATE(r.payment_date) >= ?"; $params[] = $date_from; }
if (!$range['active'] && !empty($date_to)) { $where_conditions[] = "DATE(r.payment_date) <= ?"; $params[] = $date_to; }
if ($patient_id > 0) { $where_conditions[] = "r.patient_id = ?"; $params[] = $patient_id; }

if ($doctor_id > 0) {
    $where_conditions[] = "r.invoice_id IN (SELECT inv.id FROM invoices inv WHERE inv.visit_id IN (SELECT id FROM patient_visits WHERE doctor_id = ?))";
    $params[] = $doctor_id;
}

if ($department_id > 0) {
    $where_conditions[] = "r.invoice_id IN (SELECT id FROM invoices WHERE department_id = ?)";
    $params[] = $department_id;
}

if (!empty($transaction_type_filter)) {
    $where_conditions[] = "r.transaction_type = ?";
    $params[] = $transaction_type_filter;
}

if ($status_filter === 'fully_paid') { $where_conditions[] = "r.is_fully_paid = 1"; }
elseif ($status_filter === 'partially_paid') { $where_conditions[] = "r.is_fully_paid = 0"; }

if (!empty($range['where'])) {
    $where_conditions[] = $range['where'];
    $params = array_merge($params, $range['params']);
}

$where_clause = implode(" AND ", $where_conditions);

try {
    // جلب كل السندات مع تصنيفها
    $sql = "SELECT
                r.receipt_number,
                r.advance_number,
                r.payment_date,
                r.transaction_type,
                CASE
                    WHEN r.status = 'CANCELLED' THEN 'ملغى'
                    WHEN r.transaction_type = 'PAYMENT' THEN 'دفعة'
                    WHEN r.transaction_type = 'EXCHANGE_OUT' THEN 'صرف عملة'
                    WHEN r.transaction_type = 'ADVANCE' THEN 'دفعة تحت الحساب'
                    WHEN r.transaction_type = 'ExADV' THEN 'توزيع دفعة'
                    WHEN r.transaction_type = 'REFUND' THEN 'مرتجع'
                    ELSE r.transaction_type
                END as transaction_type_label,
                CONCAT(p.first_name, ' ', COALESCE(p.father_name,''),' ', p.last_name) as patient_name,
                p.patient_number,
                i.invoice_number,
                COALESCE(
                    (SELECT CONCAT(e2.first_name, ' ', e2.last_name)
                     FROM patient_visits pv2
                     JOIN employees e2 ON pv2.doctor_id = e2.id
                     WHERE pv2.id = i.visit_id),
                    ''
                ) as doctor_name,
                r.amount_paid, r.paid_currency, r.amount_in_usd, r.exchange_rate,
                r.deleted_at, r.deleted_by,
                COALESCE(pm.method_name_ar, 'غير محدد') as method_name,
                r.method_id,
                CASE WHEN r.is_fully_paid = 1 THEN 'مكتمل' ELSE 'غير مكتمل' END as payment_status,
                r.notes, r.target_currency, r.status
            FROM receivables r
            LEFT JOIN invoices i ON r.invoice_id = i.id
            LEFT JOIN patients p ON r.patient_id = p.id
            LEFT JOIN payment_methods pm ON r.method_id = pm.id
            WHERE {$where_clause}
            ORDER BY r.payment_date ASC, r.created_at ASC, r.id ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $all_receipts = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    error_log("Error exporting receivables: " . $e->getMessage());
    header('Location: receivables.php');
    exit;
}

// ===== تصنيف: إيرادات مقابل مصروفات =====
$revenues = [];   // PAYMENT + ADVANCE (نقد داخلي)
$expenses = [];   // EXCHANGE_OUT + REFUND + ExADV (نقد خارجي أو تطبيق رصيد)

foreach ($all_receipts as $r) {
    if (in_array($r['transaction_type'], ['PAYMENT','ADVANCE'], true)) {
        $revenues[] = $r;
    } else {
        $expenses[] = $r;
    }
}

// رصيد العملات (للإيرادات فقط، باستثناء المحذوفة)
$currency_balances = [];
if ($range['active']) {
    // مع نطاق الأرقام يُحسب الرصيد من السندات المطابقة للنطاق لا من فترة التاريخ
    $agg = [];
    foreach ($all_receipts as $r) {
        if (!empty($r['deleted_at']) || ($r['status'] ?? '') !== 'COMPLETED') continue;
        if (!in_array($r['transaction_type'], ['PAYMENT', 'ADVANCE'], true)) continue;
        $ccy = $r['paid_currency'];
        if (!isset($agg[$ccy])) {
            $agg[$ccy] = ['paid_currency' => $ccy, 'gross_amount' => 0.0, 'gross_usd' => 0.0];
        }
        $agg[$ccy]['gross_amount'] += (float)$r['amount_paid'];
        $agg[$ccy]['gross_usd'] += (float)($r['amount_in_usd'] ?? 0);
    }
    $currency_balances = array_values($agg);
    usort($currency_balances, function ($a, $b) { return $b['gross_usd'] <=> $a['gross_usd']; });
} else {
    try {
        $cbStmt = $pdo->prepare("SELECT paid_currency,
            COALESCE(SUM(CASE WHEN transaction_type IN ('PAYMENT','ADVANCE') THEN amount_paid ELSE 0 END),0) AS gross_amount,
            COALESCE(SUM(CASE WHEN transaction_type IN ('PAYMENT','ADVANCE') THEN amount_in_usd ELSE 0 END),0) AS gross_usd
        FROM receivables
        WHERE deleted_at IS NULL AND status='COMPLETED'
          AND DATE(payment_date) BETWEEN ? AND ?
        GROUP BY paid_currency
        HAVING gross_amount != 0 OR gross_usd != 0
        ORDER BY gross_usd DESC");
        $cbStmt->execute([$date_from, $date_to]);
        $currency_balances = $cbStmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {}
}

// بيانات الكشف المتسلسل (من رقم إلى رقم) — تُستخدم في ورقة Excel ونسخة CSV
$sequence_map = [];
$seq_label_prefix = $range['prefix'] . '-' . $range['year'] . '-';
if ($range['sequential'] && !$seq_too_large && empty($range['error'])) {
    $seqSql = "SELECT
            r.id, r.receipt_number, r.payment_date, r.transaction_type, r.status,
            r.deleted_at, r.amount_paid, r.paid_currency, r.amount_in_usd, r.notes,
            CONCAT(p.first_name, ' ', p.last_name) as patient_name,
            i.invoice_number,
            COALESCE(pm.method_name_ar, 'نقدي') as method_name
        FROM receivables r
        LEFT JOIN invoices i ON r.invoice_id = i.id
        LEFT JOIN patients p ON r.patient_id = p.id
        LEFT JOIN payment_methods pm ON r.method_id = pm.id
        WHERE {$range['where']}";
    if ($permission_condition !== '') $seqSql .= " AND {$permission_condition}";
    $seqSql .= " ORDER BY CAST(SUBSTRING_INDEX(r.receipt_number, '-', -1) AS UNSIGNED) ASC, r.id ASC";
    try {
        $seqStmt = $pdo->prepare($seqSql);
        $seqStmt->execute($range['params']);
        foreach ($seqStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $seq = (int)substr(strrchr($row['receipt_number'], '-'), 1);
            if (!isset($sequence_map[$seq])) $sequence_map[$seq] = $row;
        }
    } catch (PDOException $e) {
        error_log("Error exporting sequential receipts: " . $e->getMessage());
    }
}

// ---- Generate Excel (XlsxReport: جداول رسمية + مخططات + لوحة مؤشرات) ----
require_once '../../includes/xlsx_report.php';

if (!function_exists('oe_excel_serial')) {
    function oe_excel_serial(string $date): float
    {
        $dt = DateTime::createFromFormat('Y-m-d', trim($date), new DateTimeZone('UTC'));
        if ($dt === false) $dt = new DateTime($date, new DateTimeZone('UTC'));
        return (float)$dt->getTimestamp() / 86400 + 25569;
    }
}

$excel = new XlsxReport();

// ========== لوحة المؤشرات ==========
// تُشتق الأرقام من السندات المحمّلة فعلياً (نفس فلاتر التصدير)
$dashStats = ['usd' => 0.0, 'count' => 0, 'today' => 0.0];
$methodAgg = [];
foreach ($all_receipts as $r) {
    if (!in_array($r['transaction_type'], ['PAYMENT', 'ADVANCE'], true) || !empty($r['deleted_at'])) continue;
    $usd = (float)($r['amount_in_usd'] ?? 0);
    $dashStats['usd'] += $usd;
    $dashStats['count']++;
    if (($r['payment_date'] ?? '') === date('Y-m-d')) $dashStats['today'] += $usd;
    $mName = $r['method_name'] ?? 'غير محدد';
    if (!isset($methodAgg[$mName])) $methodAgg[$mName] = 0.0;
    $methodAgg[$mName] += $usd;
}

$dashRows = [
    [['كشف المقبوضات — لوحة المؤشرات', false, 9]],
    [['الفترة', false, 12], [$date_from . ' ←→ ' . $date_to, false, 0]],
    [['صافي المقبوضات USD', false, 12], [$dashStats['usd'], 'num', 2]],
    [['عدد السندات', false, 12], [(float)$dashStats['count'], 'num', 14]],
    [['صافي اليوم USD', false, 12], [$dashStats['today'], 'num', 2]],
    [['', false, 0], ['', false, 0]],
    [['طريقة القبض', false, 1], ['الإجمالي USD', false, 1]],
];
$methodStart = count($dashRows) + 1;
$methodCats = [];
$methodVals = [];
foreach ($methodAgg as $mName => $mUsd) {
    $methodCats[] = (string)$mName;
    $methodVals[] = (float)$mUsd;
    $dashRows[] = [[(string)$mName, false, 0], [(float)$mUsd, 'num', 2]];
}
$methodEnd = count($dashRows);

$dashRows[] = [['', false, 0], ['', false, 0]];
$dashRows[] = [['العملة', false, 1], ['المقبوضات', false, 1]];
$currencyStart = count($dashRows) + 1;
$currencyCats = [];
$currencyVals = [];
foreach ($currency_balances as $cb) {
    $currencyCats[] = (string)$cb['paid_currency'];
    $currencyVals[] = (float)$cb['gross_usd'];
    $dashRows[] = [[(string)$cb['paid_currency'], false, 0], [(float)$cb['gross_usd'], 'num', 2]];
}
$currencyEnd = count($dashRows);

$dashCharts = [];
if (!empty($methodCats) && $methodEnd >= $methodStart) {
    $dashCharts[] = [
        'type' => 'bar',
        'title' => 'الإيرادات حسب طريقة القبض',
        'cats' => $methodCats,
        'vals' => $methodVals,
        'cat_ref' => "'لوحة المؤشرات'!\$A\${$methodStart}:\$A\${$methodEnd}",
        'val_ref' => "'لوحة المؤشرات'!\$B\${$methodStart}:\$B\${$methodEnd}",
        'col' => 3, 'row' => 1, 'width' => 15, 'height' => 16,
    ];
}
if (!empty($currencyCats) && $currencyEnd >= $currencyStart) {
    $dashCharts[] = [
        'type' => 'pie',
        'title' => 'توزيع العملات (USD)',
        'cats' => $currencyCats,
        'vals' => $currencyVals,
        'cat_ref' => "'لوحة المؤشرات'!\$A\${$currencyStart}:\$A\${$currencyEnd}",
        'val_ref' => "'لوحة المؤشرات'!\$B\${$currencyStart}:\$B\${$currencyEnd}",
        'col' => 3, 'row' => 18, 'width' => 15, 'height' => 16,
    ];
}
$excel->addSheet('لوحة المؤشرات', $dashRows, ['freeze' => 1, 'charts' => $dashCharts]);

// ========== رصيد العملات ==========
$cbRows = [[['رصيد العملات', 9]]];
foreach ($currency_balances as $cb) {
    $symbol = '';
    try {
        $sc = $pdo->query("SELECT currency_symbol FROM currencies WHERE currency_code=" . $pdo->quote($cb['paid_currency']) . " LIMIT 1")->fetchColumn();
        $symbol = $sc ?: '';
    } catch (Exception $e) {}
    $cbRows[] = [[$symbol . ' ' . $cb['paid_currency'], 12]];
    $cbRows[] = [
        ['مقبوضات:', 11],
        [number_format((float)$cb['gross_amount'], 2) . ' ' . $cb['paid_currency'], 11],
        ['≈ ' . number_format((float)$cb['gross_usd'], 2) . ' USD', 11],
    ];
}
$excel->addSheet('رصيد العملات', $cbRows);

// ========== الإيرادات ==========
$revHeaders = ['رقم السند', 'رقم قبضة الأصلية', 'التاريخ', 'النوع', 'المريض', 'رقم الملف', 'رقم الفاتورة', 'منفذ الإجراء', 'المبلغ', 'العملة', 'ما يعادل USD', 'سعر الصرف', 'طريقة قبض', 'الحالة', 'ملاحظات'];
$headerCells = [];
foreach ($revHeaders as $h) $headerCells[] = [$h, false, 1];

$cellsForReceipt = function (array $rec, int $style = 0): array {
    $numStyle = $style ? 7 : 2;
    $dateStyle = $style ? 8 : 3;
    return [
        [$rec['receipt_number'], false, $style],
        [$rec['advance_number'] ?? '', false, $style],
        [oe_excel_serial($rec['payment_date']), 'num', $dateStyle],
        [$rec['transaction_type_label'], false, $style],
        [$rec['patient_name'] ?? '', false, $style],
        [$rec['patient_number'] ?? '', false, $style],
        [$rec['invoice_number'] ?? '', false, $style],
        [$rec['doctor_name'] ?? '', false, $style],
        [(float)$rec['amount_paid'], 'num', $numStyle],
        [$rec['paid_currency'], false, $style],
        [(float)($rec['amount_in_usd'] ?? 0), 'num', $numStyle],
        [!empty($rec['exchange_rate']) ? number_format((float)$rec['exchange_rate'], 4) : '', false, $style],
        [$rec['method_name'] ?? '', false, $style],
        [!empty($rec['deleted_at']) ? 'محذوف' : ($rec['payment_status'] ?? ''), false, $style],
        [$rec['notes'] ?? '', false, $style],
    ];
};

$revTotalUsd = 0.0;
foreach ($revenues as $rr) if (empty($rr['deleted_at'])) $revTotalUsd += (float)($rr['amount_in_usd'] ?? 0);

$revRows = [[['الإيرادات — ' . count($revenues) . ' سند', false, 9]], $headerCells];
foreach ($revenues as $rec) $revRows[] = $cellsForReceipt($rec);
$revLastDataRow = count($revRows);
$totalsRow = [];
for ($c = 0; $c < 8; $c++) $totalsRow[] = ['', false, 5];
$totalsRow[7] = ['الإجمالي', false, 5];
for ($c = 8; $c < 10; $c++) $totalsRow[] = ['', false, 5];
$totalsRow[] = [$revTotalUsd, 'num', 4];
$revRows[] = $totalsRow;
$excel->addSheet('الإيرادات', $revRows, [
    'freeze' => 2,
    'table' => ['ref' => 'A2:O' . $revLastDataRow, 'columns' => $revHeaders],
]);

// ========== توزيع دفعات تحت الحساب ==========
$expRows = [[['توزيع دفعات تحت الحساب — ' . count($expenses) . ' عملية', false, 9]], $headerCells];
foreach ($expenses as $rec) $expRows[] = $cellsForReceipt($rec);
$expLastDataRow = count($expRows);
$excel->addSheet('توزيع دفعات تحت الحساب', $expRows, [
    'freeze' => 2,
    'table' => ['ref' => 'A2:O' . $expLastDataRow, 'columns' => $revHeaders],
]);

// ========== الكشف المتسلسل (إن وُجد نطاق) ==========
if (!empty($range['where']) && $range['sequential'] && !$seq_too_large && empty($range['error'])) {
    $seqMap = [];
    foreach ($all_receipts as $r) {
        $s = (int)substr(strrchr($r['receipt_number'], '-'), 1);
        if (!isset($seqMap[$s])) $seqMap[$s] = $r;
    }
    $seqPrefix = $range['prefix'] . '-' . $range['year'] . '-';
    $seqHeaders = ['#', 'رقم السند', 'التاريخ', 'النوع', 'المريض', 'رقم الملف', 'الفاتورة', 'المبلغ', 'العملة', '≈USD', 'طريقة قبض', 'الحالة', 'ملاحظات'];
    $seqRows = [[['كشف متسلسل: ' . $range['from_raw'] . ' إلى ' . $range['to_raw'], false, 9]]];
    $seqHeaderCells = [];
    foreach ($seqHeaders as $h) $seqHeaderCells[] = [$h, false, 1];
    $seqRows[] = $seqHeaderCells;
    for ($s = $range['from_seq']; $s <= $range['to_seq']; $s++) {
        $r = $seqMap[$s] ?? null;
        if (!$r) {
            $no = $seqPrefix . str_pad((string)$s, $range['pad'], '0', STR_PAD_LEFT);
            $line = [[(float)$s, 'num', 7], [$no, false, 6], ['', false, 6], ['', false, 6], ['', false, 6], ['', false, 6], ['', false, 6], ['', false, 6], ['', false, 6], ['', false, 6], ['', false, 6], ['مفقود', false, 6], ['لا يوجد سند بهذا الرقم', false, 6]];
            $seqRows[] = $line;
        } else {
            $seqRows[] = [
                [(float)$s, 'num', 2],
                [$r['receipt_number'], false, 0],
                [oe_excel_serial($r['payment_date']), 'num', 3],
                [$r['transaction_type_label'], false, 0],
                [$r['patient_name'] ?? '', false, 0],
                [$r['patient_number'] ?? '', false, 0],
                [$r['invoice_number'] ?? '', false, 0],
                [(float)$r['amount_paid'], 'num', 2],
                [$r['paid_currency'], false, 0],
                [(float)($r['amount_in_usd'] ?? 0), 'num', 2],
                [$r['method_name'] ?? '', false, 0],
                [$r['payment_status'] ?? '', false, 0],
                [$r['notes'] ?? '', false, 0],
            ];
        }
    }
    $seqLastDataRow = count($seqRows);
    $excel->addSheet('الكشف المتسلسل', $seqRows, [
        'freeze' => 2,
        'table' => ['ref' => 'A2:M' . $seqLastDataRow, 'columns' => $seqHeaders],
    ]);
}

$excel->download('receivables_' . $fileSuffix);
