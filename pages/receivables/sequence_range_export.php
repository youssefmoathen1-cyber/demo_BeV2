<?php
/**
 * تصدير «كشف متسلسل» — السندات الواقعة داخل نطاق رقمي محدد فقط (من رقم إلى رقم).
 * ورقة واحدة، مع صفوف «مفقود» للأرقام غير الموجودة.
 */
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

checkPermission('receivables', 'allow_export');

$receipt_from = isset($_GET['receipt_from']) ? trim($_GET['receipt_from']) : '';
$receipt_to   = isset($_GET['receipt_to']) ? trim($_GET['receipt_to']) : '';
$range = receiptNumberRangeFilter($receipt_from, $receipt_to);

if (!$range['sequential']) {
    showMessage('warning', 'يجب إدخال رقمي بداية ونهاية صحيحين للكشف المتسلسل.', 'receivables.php');
    exit;
}
if (($range['to_seq'] - $range['from_seq'] + 1) > 500) {
    showMessage('warning', 'النطاق كبير جداً — الحد الأقصى 500 رقم للتصدير.', 'receivables.php');
    exit;
}

$rows = [];
try {
    $stmt = $pdo->prepare("
        SELECT r.id, r.receipt_number, r.payment_date, r.transaction_type, r.status,
               r.amount_paid, r.paid_currency, r.amount_in_usd, r.notes,
               r.created_at, r.updated_at, r.printed_at,
               CONCAT(p.first_name, ' ', p.last_name) AS patient_name, p.patient_number,
               i.invoice_number,
               COALESCE(pm.method_name_ar, 'نقدي') AS method_name,
               uc.full_name AS created_by_name, uu.full_name AS updated_by_name,
               up.full_name AS printed_by_name
        FROM receivables r
        LEFT JOIN invoices i ON r.invoice_id = i.id
        LEFT JOIN patients p ON r.patient_id = p.id
        LEFT JOIN payment_methods pm ON r.method_id = pm.id
        LEFT JOIN users uc ON r.created_by = uc.id
        LEFT JOIN users uu ON r.updated_by = uu.id
        LEFT JOIN users up ON r.printed_by = up.id
        WHERE {$range['where']}
        ORDER BY CAST(SUBSTRING_INDEX(r.receipt_number, '-', -1) AS UNSIGNED) ASC, r.id ASC
    ");
    $stmt->execute($range['params']);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $seq = (int)substr(strrchr($r['receipt_number'], '-'), 1);
        if (!isset($rows[$seq])) $rows[$seq] = $r;
    }
} catch (Throwable $e) {
    error_log('sequence_range_export: ' . $e->getMessage());
}

$labelPrefix = $range['prefix'] . '-' . $range['year'] . '-';
$fileName = 'sequence_' . $range['prefix'] . '-' . $range['year'] . '-'
    . str_pad((string)$range['from_seq'], $range['pad'], '0', STR_PAD_LEFT)
    . '_to_' . str_pad((string)$range['to_seq'], $range['pad'], '0', STR_PAD_LEFT);

require_once '../../includes/xlsx_report.php';

$excel = new XlsxReport();

// ========== ملخص النطاق ==========
$seqStats = ['count' => 0, 'missing' => 0, 'usd' => 0.0, 'printed' => 0];
$typeAgg = [];
$currencyAgg = [];
for ($s = $range['from_seq']; $s <= $range['to_seq']; $s++) {
    $r = $rows[$s] ?? null;
    if (!$r) { $seqStats['missing']++; continue; }
    $seqStats['count']++;
    $seqStats['usd'] += (float)($r['amount_in_usd'] ?? 0);
    if (!empty($r['printed_at'])) $seqStats['printed']++;
    $t = $r['transaction_type'] ?? 'PAYMENT';
    if (!isset($typeAgg[$t])) $typeAgg[$t] = 0.0;
    $typeAgg[$t] += (float)($r['amount_in_usd'] ?? 0);
    $c = $r['paid_currency'] ?? 'USD';
    if (!isset($currencyAgg[$c])) $currencyAgg[$c] = 0.0;
    $currencyAgg[$c] += (float)($r['amount_in_usd'] ?? 0);
}

$rangeLabel = $labelPrefix . str_pad((string)$range['from_seq'], $range['pad'], '0', STR_PAD_LEFT)
    . ' ←→ ' . $labelPrefix . str_pad((string)$range['to_seq'], $range['pad'], '0', STR_PAD_LEFT);

$dashRows = [
    [['كشف متسلسل — ملخص النطاق', false, 9]],
    [['النطاق', false, 12], [$rangeLabel, false, 0]],
    [['سندات موجودة', false, 12], [(float)$seqStats['count'], 'num', 14]],
    [['أرقام مفقودة', false, 12], [(float)$seqStats['missing'], 'num', 14]],
    [['سندات مطبوعة', false, 12], [(float)$seqStats['printed'], 'num', 14]],
    [['الإجمالي USD', false, 12], [$seqStats['usd'], 'num', 2]],
    [['', false, 0], ['', false, 0]],
    [['نوع المعاملة', false, 1], ['الإجمالي USD', false, 1]],
];
$typeStart = count($dashRows) + 1;
$typeCats = [];
$typeVals = [];
foreach ($typeAgg as $t => $v) {
    $typeCats[] = (string)$t;
    $typeVals[] = (float)$v;
    $dashRows[] = [[(string)$t, false, 0], [(float)$v, 'num', 2]];
}
$typeEnd = count($dashRows);

$dashRows[] = [['', false, 0], ['', false, 0]];
$dashRows[] = [['العملة', false, 1], ['الإجمالي USD', false, 1]];
$ccyStart = count($dashRows) + 1;
$ccyCats = [];
$ccyVals = [];
foreach ($currencyAgg as $c => $v) {
    $ccyCats[] = (string)$c;
    $ccyVals[] = (float)$v;
    $dashRows[] = [[(string)$c, false, 0], [(float)$v, 'num', 2]];
}
$ccyEnd = count($dashRows);

$dashCharts = [];
if (!empty($typeCats)) {
    $dashCharts[] = [
        'type' => 'bar', 'title' => 'الإجمالي حسب نوع المعاملة',
        'cats' => $typeCats, 'vals' => $typeVals,
        'cat_ref' => "'ملخص النطاق'!\$A\${$typeStart}:\$A\${$typeEnd}",
        'val_ref' => "'ملخص النطاق'!\$B\${$typeStart}:\$B\${$typeEnd}",
        'col' => 3, 'row' => 1, 'width' => 15, 'height' => 16,
    ];
}
if (!empty($ccyCats)) {
    $dashCharts[] = [
        'type' => 'pie', 'title' => 'توزيع العملات',
        'cats' => $ccyCats, 'vals' => $ccyVals,
        'cat_ref' => "'ملخص النطاق'!\$A\${$ccyStart}:\$A\${$ccyEnd}",
        'val_ref' => "'ملخص النطاق'!\$B\${$ccyStart}:\$B\${$ccyEnd}",
        'col' => 3, 'row' => 18, 'width' => 15, 'height' => 16,
    ];
}
$excel->addSheet('ملخص النطاق', $dashRows, ['freeze' => 1, 'charts' => $dashCharts]);

// ========== كشف متسلسل ==========
$headers = ['#', 'رقم السند', 'التاريخ', 'النوع', 'المريض', 'الفاتورة', 'المبلغ', 'العملة', '≈USD', 'طريقة قبض', 'الحالة', 'وقت الإنشاء', 'آخر تعديل', 'وقت الطباعة', 'تمت الطباعة بواسطة', 'ملاحظات'];
$detailRows = [[['كشف متسلسل: ' . $rangeLabel, false, 9]]];
$headerCells = [];
foreach ($headers as $h) $headerCells[] = [$h, false, 1];
$detailRows[] = $headerCells;

for ($s = $range['from_seq']; $s <= $range['to_seq']; $s++) {
    $r = $rows[$s] ?? null;
    if (!$r) {
        $no = $labelPrefix . str_pad((string)$s, $range['pad'], '0', STR_PAD_LEFT);
        $line = [[(float)$s, 'num', 7], [$no, false, 6], ['', false, 6], ['', false, 6], ['', false, 6], ['', false, 6], ['', false, 6], ['', false, 6], ['', false, 6], ['', false, 6], ['', false, 6], ['مفقود', false, 6], ['', false, 6], ['', false, 6], ['', false, 6], ['لا يوجد سند بهذا الرقم', false, 6]];
        $detailRows[] = $line;
        continue;
    }
    $detailRows[] = [
        [(float)$s, 'num', 2],
        [$r['receipt_number'], false, 0],
        [$r['payment_date'], false, 0],
        [$r['transaction_type'], false, 0],
        [$r['patient_name'] ?? '', false, 0],
        [$r['invoice_number'] ?? '', false, 0],
        [(float)$r['amount_paid'], 'num', 2],
        [$r['paid_currency'], false, 0],
        [(float)$r['amount_in_usd'], 'num', 2],
        [$r['method_name'] ?? '', false, 0],
        [$r['status'], false, 0],
        [$r['created_at'], false, 0],
        [!empty($r['updated_by_name']) ? $r['updated_at'] : '', false, 0],
        [$r['printed_at'] ?? '', false, 0],
        [$r['printed_by_name'] ?? '', false, 0],
        [$r['notes'] ?? '', false, 0],
    ];
}
$detailLastRow = count($detailRows);
$excel->addSheet('كشف متسلسل', $detailRows, [
    'freeze' => 2,
    'table' => ['ref' => 'A2:P' . $detailLastRow, 'columns' => $headers],
]);

$excel->download($fileName);
