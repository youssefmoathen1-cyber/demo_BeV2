<?php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}
require_once '../../config/config.php';
require_once '../../includes/functions.php';

checkPermission('receivables', 'allow_export');

$date_from = isset($_GET['date_from']) ? trim($_GET['date_from']) : date('Y-m-d', strtotime('-30 days'));
$date_to = isset($_GET['date_to']) ? trim($_GET['date_to']) : date('Y-m-d');

$is_admin = isAdminOrAccountant();

// ===== helper functions (from export.php) =====
function cr_xml_esc($v): string { return htmlspecialchars((string)$v, ENT_QUOTES | ENT_XML1, 'UTF-8'); }
function cr_col_letter(int $n): string {
    $s = '';
    while ($n > 0) { $n--; $s = chr(65 + ($n % 26)) . $s; $n = intdiv($n, 26); }
    return $s;
}
function cr_vis_len(?string $v): int {
    $v = (string)$v; $len = 0; $max = mb_strlen($v, 'UTF-8');
    for ($i = 0; $i < $max; $i++) { $c = mb_substr($v, $i, 1, 'UTF-8'); $len += strlen($c) > 1 ? 2 : 1; }
    return $len;
}
function cr_excel_serial(string $date): float {
    $dt = DateTime::createFromFormat('Y-m-d', trim($date), new DateTimeZone('UTC'));
    if ($dt === false) $dt = new DateTime($date, new DateTimeZone('UTC'));
    return (float)$dt->getTimestamp() / 86400 + 25569;
}
function cr_ws_xml(array $rows, int $numCols, ?string $autoFilterRef, bool $rtl = true): string {
    $widths = array_fill(0, $numCols, 0);
    foreach ($rows as $row) {
        foreach ($row as $ci => $cell) {
            $t = $cell[0]; $txt = $t === 'num' ? number_format((float)$cell[1], 2) : (string)$cell[1];
            $w = cr_vis_len($txt); if ($w > $widths[$ci]) $widths[$ci] = $w;
        }
    }
    $lastCol = cr_col_letter($numCols);
    $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
    $xml .= '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
    $xml .= '<dimension ref="A1:'.$lastCol.count($rows).'"/>';
    $xml .= '<sheetViews><sheetView workbookViewId="0"'.($rtl ? ' rightToLeft="1"' : '').'/></sheetViews>';
    $xml .= '<sheetFormatPr defaultRowHeight="15"/>';
    $xml .= '<cols>';
    foreach ($widths as $i => $w) { $c = $i + 1; $xml .= '<col min="'.$c.'" max="'.$c.'" width="'.min(70, max(8.5, $w + 1)).'" customWidth="1"/>'; }
    $xml .= '</cols><sheetData>';
    foreach ($rows as $ri => $row) {
        $rn = $ri + 1; $xml .= '<row r="'.$rn.'">';
        foreach ($row as $ci => $cell) {
            [$t, $v, $s] = $cell; $ref = cr_col_letter($ci + 1) . $rn; $sAttr = $s ? ' s="'.$s.'"' : '';
            if ($t === 'num') $xml .= '<c r="'.$ref.'"'.$sAttr.'><v>'.cr_xml_esc((string)(float)$v).'</v></c>';
            elseif ($t === 'formula') $xml .= '<c r="'.$ref.'"'.$sAttr.'><f>'.cr_xml_esc($v).'</f></c>';
            else $xml .= '<c r="'.$ref.'"'.$sAttr.' t="inlineStr"><is><t xml:space="preserve">'.cr_xml_esc($v).'</t></is></c>';
        }
        $xml .= '</row>';
    }
    $xml .= '</sheetData>';
    $xml .= '</worksheet>';
    return $xml;
}
function cr_styles_xml(): string {
    return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts>'
        . '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF2F5496"/><bgColor indexed="64"/></patternFill></fill></fills>'
        . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
        . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
        . '<cellXfs count="4"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
        . '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
        . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
        . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/></cellXfs>'
        . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
        . '</styleSheet>';
}
function cr_receipt_row(array $rec): array {
    return [
        ['inline', $rec['receipt_number'], 0],
        ['inline', $rec['payment_date'], 0],
        ['inline', $rec['patient_name'] ?? '', 0],
        ['inline', $rec['invoice_number'] ?? '', 0],
        ['inline', $rec['doctor_name'] ?? '', 0],
        ['num', (float)$rec['amount_paid'], 2],
        ['inline', $rec['paid_currency'], 0],
        ['num', (float)($rec['amount_in_usd'] ?? 0), 2],
        ['inline', $rec['method_name'] ?? '', 0],
        ['inline', $rec['notes'] ?? '', 0],
    ];
}

// ===== جلب الأقسام =====
$depts = [];
try {
    $ds = $pdo->query("SELECT id, department_name FROM departments WHERE is_active = 1 ORDER BY department_name");
    $depts = $ds->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) { $depts = []; }

$revHeaders = ['رقم السند','التاريخ','المريض','رقم الفاتورة','منفذ الإجراء','المبلغ','العملة','≈USD','طريقة قبض','ملاحظات'];
$headerCells = [];
foreach ($revHeaders as $h) $headerCells[] = ['inline', $h, 1];

// ===== جلب الإيصالات (إيرادات) =====
$baseWhere = "r.status IN ('COMPLETED','CANCELLED') AND r.transaction_type IN ('PAYMENT','ADVANCE') AND DATE(r.payment_date) BETWEEN ? AND ?";
$baseParams = [$date_from, $date_to];

$allReceipts = [];
try {
    $sql = "SELECT r.receipt_number, r.payment_date, r.transaction_type, r.amount_paid, r.paid_currency,
                   r.amount_in_usd, r.notes, r.status,
                   CONCAT(p.first_name,' ',COALESCE(p.father_name,''),' ',p.last_name) as patient_name,
                   i.invoice_number,
                   COALESCE((SELECT CONCAT(e2.first_name,' ',e2.last_name) FROM patient_visits pv2 JOIN employees e2 ON pv2.doctor_id=e2.id WHERE pv2.id=i.visit_id),'') as doctor_name,
                   COALESCE(pm.method_name_ar,'غير محدد') as method_name,
                   i.id as invoice_id
            FROM receivables r
            LEFT JOIN invoices i ON r.invoice_id=i.id
            LEFT JOIN patients p ON r.patient_id=p.id
            LEFT JOIN payment_methods pm ON r.method_id=pm.id
            WHERE $baseWhere
            ORDER BY r.payment_date ASC, r.id ASC";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($baseParams);
    $allReceipts = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) { $allReceipts = []; }

// خريطة: invoice_id => department_ids
$invDeptMap = [];
try {
    $stmt = $pdo->query("SELECT ii.invoice_id, s.department_id
                          FROM invoice_items ii
                          JOIN services s ON ii.service_id = s.id
                          GROUP BY ii.invoice_id, s.department_id");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $invDeptMap[(int)$r['invoice_id']][] = (int)$r['department_id'];
    }
} catch (Exception $e) {}

// ===== بناء sheets: one per department + "غير محدد" =====
$sheetNames = [];
$sheetSpecs = [];
$deptReceipts = [];
foreach ($depts as $d) $deptReceipts[$d['id']] = [];
$deptReceipts[0] = []; // غير محدد

foreach ($allReceipts as $rec) {
    $invId = (int)($rec['invoice_id'] ?? 0);
    $deptIds = $invDeptMap[$invId] ?? [];
    if (empty($deptIds)) $deptIds = [0];
    foreach ($deptIds as $did) {
        if (!isset($deptReceipts[$did])) $deptReceipts[$did] = [];
        $deptReceipts[$did][] = $rec;
    }
}

// summary sheet first
$summaryRows = [];
$summaryRows[] = [['inline', 'إيرادات العيادات — ملخص', 9]];
$summaryRows[] = [['inline','القسم',1],['inline','عدد السندات',1],['inline','الإجمالي USD',1]];
foreach ($depts as $d) {
    $rs = $deptReceipts[$d['id']] ?? [];
    $total = 0.0;
    foreach ($rs as $r) $total += (float)($r['amount_in_usd'] ?? 0);
    $summaryRows[] = [
        ['inline', $d['department_name'], 0],
        ['num', count($rs), 0],
        ['num', $total, 2],
    ];
}
// غير محدد
$rs = $deptReceipts[0] ?? [];
if (count($rs) > 0) {
    $total = 0.0;
    foreach ($rs as $r) $total += (float)($r['amount_in_usd'] ?? 0);
    $summaryRows[] = [
        ['inline', 'غير محدد', 0],
        ['num', count($rs), 0],
        ['num', $total, 2],
    ];
}
$sheetNames[] = 'ملخص';
$sheetSpecs[] = ['rows' => $summaryRows, 'numCols' => 3, 'filter' => null];

foreach ($depts as $d) {
    $rs = $deptReceipts[$d['id']] ?? [];
    if (empty($rs)) continue;
    $rows = [];
    $rows[] = [['inline', $d['department_name'] . ' — ' . count($rs) . ' سند', 9]];
    $rows[] = $headerCells;
    foreach ($rs as $rec) $rows[] = cr_receipt_row($rec);
    $total = 0.0;
    foreach ($rs as $r) if (empty($r['deleted_at'])) $total += (float)($r['amount_in_usd'] ?? 0);
    $totRow = [];
    for ($c = 0; $c < 5; $c++) $totRow[] = ['inline', '', 0];
    $totRow[] = ['inline', 'الإجمالي', 0];
    for ($c = 6; $c < 7; $c++) $totRow[] = ['inline', '', 0];
    $totRow[] = ['num', $total, 2];
    for ($c = 8; $c < 10; $c++) $totRow[] = ['inline', '', 0];
    $rows[] = $totRow;
    $sheetNames[] = mb_substr($d['department_name'], 0, 31);
    $sheetSpecs[] = ['rows' => $rows, 'numCols' => 10, 'filter' => 'A2:J'.(count($rs)+2)];
}

// غير محدد
$rs = $deptReceipts[0] ?? [];
if (!empty($rs)) {
    $rows = [];
    $rows[] = [['inline', 'غير محدد — ' . count($rs) . ' سند', 9]];
    $rows[] = $headerCells;
    foreach ($rs as $rec) $rows[] = cr_receipt_row($rec);
    $sheetNames[] = 'غير محدد';
    $sheetSpecs[] = ['rows' => $rows, 'numCols' => 10, 'filter' => 'A2:J'.(count($rs)+2)];
}

// ===== XLSX generation (XlsxReport: جداول رسمية + مخططات + لوحة مؤشرات) =====
require_once '../../includes/xlsx_report.php';

$excel = new XlsxReport();

// تحويل تنسيق الخلايا القديم [type, value, style] إلى [value, type, style]
$normalizeCells = function (array $rows): array {
    foreach ($rows as &$row) {
        foreach ($row as &$cell) {
            if (isset($cell[0], $cell[1]) && in_array($cell[0], ['inline', 'num', 'formula'], true)) {
                $cell = [$cell[1], $cell[0], $cell[2] ?? 0];
            }
        }
        unset($cell);
    }
    unset($row);
    return $rows;
};

// ملخص + مخططات مبنية على بيانات الملخص
$summaryCats = [];
$summaryVals = [];
$summaryCounts = [];
foreach ($summaryRows as $i => $row) {
    if ($i < 2 || !isset($row[0][1], $row[1][1], $row[2][1])) continue;
    $summaryCats[] = (string)$row[0][1];
    $summaryCounts[] = (float)$row[1][1];
    $summaryVals[] = (float)$row[2][1];
}
$summaryDataEnd = count($summaryRows);

$summaryCharts = [];
if (!empty($summaryCats)) {
    $summaryCharts[] = [
        'type' => 'bar',
        'title' => 'الإيرادات حسب القسم (USD)',
        'cats' => $summaryCats,
        'vals' => $summaryVals,
        'cat_ref' => "'ملخص'!\$A\$3:\$A\${$summaryDataEnd}",
        'val_ref' => "'ملخص'!\$C\$3:\$C\${$summaryDataEnd}",
        'col' => 4, 'row' => 1, 'width' => 15, 'height' => 16,
    ];
    $summaryCharts[] = [
        'type' => 'pie',
        'title' => 'توزيع الإيرادات حسب القسم',
        'cats' => $summaryCats,
        'vals' => $summaryVals,
        'cat_ref' => "'ملخص'!\$A\$3:\$A\${$summaryDataEnd}",
        'val_ref' => "'ملخص'!\$C\$3:\$C\${$summaryDataEnd}",
        'col' => 4, 'row' => 18, 'width' => 15, 'height' => 16,
    ];
}

$grandTotal = array_sum($summaryVals);
$grandCount = array_sum($summaryCounts);
$summaryRows[] = [['الإجمالي', false, 5], [(float)$grandCount, 'num', 14], [(float)$grandTotal, 'num', 4]];

$excel->addSheet('ملخص', $normalizeCells($summaryRows), [
    'freeze' => 2,
    'table' => ['ref' => 'A2:C' . $summaryDataEnd, 'columns' => ['القسم', 'عدد السندات', 'الإجمالي USD']],
    'charts' => $summaryCharts,
]);

foreach ($sheetSpecs as $si => $s) {
    if ($si === 0) continue; // الملخص أُضيف أعلاه مع المخططات
    $dataEnd = count($s['rows']);
    if ($dataEnd >= 3 && ($s['rows'][$dataEnd - 1][0][1] ?? '') === 'الإجمالي') $dataEnd--;
    $excel->addSheet($sheetNames[$si] ?? ('ورقة ' . ($si + 1)), $normalizeCells($s['rows']), [
        'freeze' => 2,
        'table' => ['ref' => 'A2:J' . $dataEnd, 'columns' => $revHeaders],
    ]);
}

$excel->download('clinic_revenues_' . $date_from . '_to_' . $date_to);
