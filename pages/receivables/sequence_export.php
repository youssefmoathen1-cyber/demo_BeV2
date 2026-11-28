<?php
/**
 * تصدير «تسلسل السندات» إلى Excel حسب تاريخ الإنشاء (created_at).
 * ورقة أولى بالسندات، وورقة ثانية بسجل التعديلات (الحقل / القيمة القديمة / الجديدة).
 */
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

checkPermission('receivables', 'allow_export');
if (!isAdminOrAccountant()) {
    header('Location: ' . BASE_URL . '/pages/unauthorized.php');
    exit;
}

$created_from = isset($_GET['created_from']) ? trim($_GET['created_from']) : date('Y-m-01');
$created_to   = isset($_GET['created_to']) ? trim($_GET['created_to']) : date('Y-m-d');
$receipt_from = isset($_GET['receipt_from']) ? trim($_GET['receipt_from']) : '';
$receipt_to   = isset($_GET['receipt_to']) ? trim($_GET['receipt_to']) : '';
$status_filter = isset($_GET['status']) ? trim($_GET['status']) : '';
$type_filter   = isset($_GET['transaction_type']) ? trim($_GET['transaction_type']) : '';
$search        = isset($_GET['search']) ? trim($_GET['search']) : '';
$audit_filter  = isset($_GET['audit_filter']) ? trim($_GET['audit_filter']) : '';

$range = receiptNumberRangeFilter($receipt_from, $receipt_to);

$where = [];
$params = [];
if (!empty($created_from)) { $where[] = "DATE(r.created_at) >= ?"; $params[] = $created_from; }
if (!empty($created_to))   { $where[] = "DATE(r.created_at) <= ?"; $params[] = $created_to; }
if (!empty($range['where'])) { $where[] = $range['where']; $params = array_merge($params, $range['params']); }
if (!empty($status_filter)) { $where[] = "r.status = ?"; $params[] = $status_filter; }
if (!empty($type_filter))   { $where[] = "r.transaction_type = ?"; $params[] = $type_filter; }
if (!empty($search)) {
    $where[] = "(r.receipt_number LIKE ? OR r.invoice_number LIKE ? OR r.reference_number LIKE ? OR p.first_name LIKE ? OR p.last_name LIKE ? OR p.patient_number LIKE ?)";
    $sp = "%{$search}%";
    for ($i = 0; $i < 6; $i++) $params[] = $sp;
}
if ($audit_filter === 'modified') { $where[] = "r.updated_by IS NOT NULL"; }
if ($audit_filter === 'printed')  { $where[] = "r.printed_at IS NOT NULL"; }
$whereSql = !empty($where) ? implode(' AND ', $where) : '1=1';

try {
    $stmt = $pdo->prepare("
        SELECT r.id, r.receipt_number, r.created_at, r.created_by,
               uc.full_name AS created_by_name,
               r.updated_at, r.updated_by, uu.full_name AS updated_by_name,
               r.printed_at, r.printed_by, up.full_name AS printed_by_name,
               r.amount_paid, r.paid_currency, r.amount_in_usd,
               r.status, r.transaction_type, r.payment_date,
               p.first_name, p.father_name, p.last_name, p.patient_number,
               i.invoice_number
        FROM receivables r
        LEFT JOIN patients p ON r.patient_id = p.id
        LEFT JOIN invoices i ON r.invoice_id = i.id
        LEFT JOIN users uc ON r.created_by = uc.id
        LEFT JOIN users uu ON r.updated_by = uu.id
        LEFT JOIN users up ON r.printed_by = up.id
        WHERE {$whereSql}
        ORDER BY r.created_at ASC, r.id ASC
        LIMIT 5000
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('sequence_export: ' . $e->getMessage());
    $rows = [];
}

// عدد أحداث التعديل لكل سند
$update_counts = [];
try {
    $ids = array_map(static fn($r) => (int)$r['id'], $rows);
    if (!empty($ids)) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $cStmt = $pdo->prepare("SELECT record_id, COUNT(*) AS c FROM audit_logs WHERE table_name = 'receivables' AND action IN ('UPDATE','CANCEL','DELETE') AND record_id IN ({$in}) GROUP BY record_id");
        $cStmt->execute($ids);
        foreach ($cStmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $update_counts[(int)$c['record_id']] = (int)$c['c'];
        }
    }
} catch (Throwable $e) {
    error_log('sequence_export counts: ' . $e->getMessage());
}

// سجل التعديلات للسندات المصدّرة
$audit_rows = [];
try {
    $ids = array_map(static fn($r) => (int)$r['id'], $rows);
    if (!empty($ids)) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $colsStmt = $pdo->query("SHOW COLUMNS FROM audit_logs");
        $cols = array_column($colsStmt->fetchAll(PDO::FETCH_ASSOC), 'Field');
        $oldCol = in_array('old_data', $cols, true) ? 'old_data' : 'old_values';
        $newCol = in_array('new_data', $cols, true) ? 'new_data' : 'new_values';
        $aStmt = $pdo->prepare("
            SELECT al.record_id, al.action, al.created_at, al.user_id, u.full_name,
                   al.$oldCol AS old_values, al.$newCol AS new_values
            FROM audit_logs al
            LEFT JOIN users u ON al.user_id = u.id
            WHERE al.table_name = 'receivables'
              AND al.action IN ('UPDATE','CANCEL','DELETE','PRINT')
              AND al.record_id IN ({$in})
            ORDER BY al.created_at ASC, al.id ASC
        ");
        $aStmt->execute($ids);
        $receiptNumbers = [];
        foreach ($rows as $r) $receiptNumbers[(int)$r['id']] = $r['receipt_number'];
        foreach ($aStmt->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $old = json_decode((string)$a['old_values'], true);
            $new = json_decode((string)$a['new_values'], true);
            $old = is_array($old) ? $old : [];
            $new = is_array($new) ? $new : [];
            $keys = array_unique(array_merge(array_keys($old), array_keys($new)));
            if (empty($keys)) $keys = [''];
            foreach ($keys as $k) {
                $audit_rows[] = [
                    'receipt_number' => $receiptNumbers[(int)$a['record_id']] ?? '',
                    'at' => $a['created_at'],
                    'action' => $a['action'],
                    'by' => $a['full_name'] ?: ('مستخدم #' . (int)$a['user_id']),
                    'field' => $k !== '' ? receiptFieldLabel($k) : '',
                    'old' => $k !== '' ? (string)($old[$k] ?? '') : '',
                    'new' => $k !== '' ? (string)($new[$k] ?? '') : '',
                ];
            }
        }
    }
} catch (Throwable $e) {
    error_log('sequence_export audit: ' . $e->getMessage());
}

$suffix = preg_replace('/[^0-9-]/', '', $created_from) . '_to_' . preg_replace('/[^0-9-]/', '', $created_to);

// نسخة CSV احتياطية إن لم تتوفر ZipArchive
if (!class_exists('ZipArchive')) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="sequence_created_' . $suffix . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['رقم السند', 'وقت الإنشاء', 'بواسطة', 'آخر تعديل', 'بواسطة', 'وقت الطباعة', 'بواسطة', 'المريض', 'الفاتورة', 'المبلغ', 'العملة', 'المعادل USD', 'الحالة']);
    foreach ($rows as $r) {
        fputcsv($out, [
            $r['receipt_number'], $r['created_at'], $r['created_by_name'] ?? '',
            $r['updated_by'] ? $r['updated_at'] : '', $r['updated_by_name'] ?? '',
            $r['printed_at'] ?? '', $r['printed_by_name'] ?? '',
            trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')), $r['invoice_number'] ?? '',
            number_format((float)$r['amount_paid'], 2), $r['paid_currency'],
            number_format((float)$r['amount_in_usd'], 2), $r['status'],
        ]);
    }
    fclose($out);
    exit;
}

/** هروب آمن لنصوص XML */
function sx_esc($v): string
{
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', (string)$v);
    return htmlspecialchars($v, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

/** حرف العمود */
function sx_col(int $n): string
{
    $s = '';
    while ($n > 0) { $n--; $s = chr(65 + ($n % 26)) . $s; $n = intdiv($n, 26); }
    return $s;
}

/** بناء ورقة من مصفوفة صفوف؛ كل خلية [قيمة, رقمي؟] */
function sx_sheet(array $rows): string
{
    $cols = 0;
    foreach ($rows as $row) $cols = max($cols, count($row));
    $cols = max(1, $cols);
    $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<dimension ref="A1:' . sx_col($cols) . count($rows) . '"/>'
        . '<sheetViews><sheetView workbookViewId="0" rightToLeft="1"/></sheetViews>'
        . '<sheetData>';
    foreach ($rows as $ri => $row) {
        $xml .= '<row r="' . ($ri + 1) . '">';
        foreach ($row as $ci => $cell) {
            [$value, $numeric] = $cell;
            $ref = sx_col($ci + 1) . ($ri + 1);
            if ($numeric) {
                $xml .= '<c r="' . $ref . '"><v>' . sx_esc((string)(float)$value) . '</v></c>';
            } else {
                $xml .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . sx_esc($value) . '</t></is></c>';
            }
        }
        $xml .= '</row>';
    }
    return $xml . '</sheetData></worksheet>';
}

$mainRows = [[['تسلسل السندات — من ' . $created_from . ' إلى ' . $created_to, false]]];
$mainRows[] = [
    ['رقم السند', false], ['وقت الإنشاء', false], ['تم الإنشاء بواسطة', false],
    ['آخر تعديل', false], ['آخر تعديل بواسطة', false], ['عدد التعديلات', false],
    ['وقت الطباعة', false], ['تمت الطباعة بواسطة', false], ['المريض', false],
    ['رقم الملف', false], ['الفاتورة', false], ['المبلغ', false], ['العملة', false],
    ['المعادل USD', false], ['طريقة/نوع المعاملة', false], ['الحالة', false], ['ملاحظات', false],
];
foreach ($rows as $r) {
    $mainRows[] = [
        [$r['receipt_number'], false], [$r['created_at'], false], [$r['created_by_name'] ?? '', false],
        [$r['updated_by'] ? $r['updated_at'] : '', false], [$r['updated_by_name'] ?? '', false],
        [(int)($update_counts[(int)$r['id']] ?? 0), true],
        [$r['printed_at'] ?? '', false], [$r['printed_by_name'] ?? '', false],
        [trim(($r['first_name'] ?? '') . ' ' . ($r['father_name'] ?? '') . ' ' . ($r['last_name'] ?? '')), false],
        [$r['patient_number'] ?? '', false], [$r['invoice_number'] ?? '', false],
        [(float)$r['amount_paid'], true], [$r['paid_currency'], false],
        [(float)$r['amount_in_usd'], true], [$r['transaction_type'], false], [$r['status'], false],
        [$r['notes'] ?? '', false],
    ];
}

$auditSheetRows = [[['سجل التعديلات — ' . count($audit_rows) . ' سجل', false]]];
$auditSheetRows[] = [
    ['رقم السند', false], ['التاريخ والوقت', false], ['الإجراء', false],
    ['بواسطة', false], ['الحقل', false], ['القيمة القديمة', false], ['القيمة الجديدة', false],
];
foreach ($audit_rows as $a) {
    $auditSheetRows[] = [
        [$a['receipt_number'], false], [$a['at'], false], [$a['action'], false],
        [$a['by'], false], [$a['field'], false], [$a['old'], false], [$a['new'], false],
    ];
}

$names = ['تسلسل السندات', 'سجل التعديلات'];
$specs = [$mainRows, $auditSheetRows];

$wbSheets = '';
$wbRels = '';
$overrides = '';
foreach ($names as $i => $name) {
    $n = $i + 1;
    $wbSheets .= '<sheet name="' . sx_esc($name) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
    $wbRels .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
    $overrides .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
}

$workbook = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
    . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>' . $wbSheets . '</sheets></workbook>';
$rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
    . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $wbRels
    . '<Relationship Id="rId99" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
$rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
    . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
    . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>';
$types = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
    . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
    . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
    . '<Default Extension="xml" ContentType="application/xml"/>'
    . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
    . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
    . $overrides . '</Types>';
$styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
    . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="1"><font><sz val="11"/><name val="Calibri"/></font></fonts><fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="1"><xf xfId="0"/></cellXfs></styleSheet>';

$tmp = tempnam(sys_get_temp_dir(), 'seq_');
$zip = new ZipArchive();
if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="sequence_created_' . $suffix . '.csv"');
    echo 'تعذر إنشاء Excel';
    exit;
}
$zip->addFromString('[Content_Types].xml', $types);
$zip->addFromString('_rels/.rels', $rootRels);
$zip->addFromString('xl/workbook.xml', $workbook);
$zip->addFromString('xl/_rels/workbook.xml.rels', $rels);
$zip->addFromString('xl/styles.xml', $styles);
foreach ($specs as $i => $sheetRows) {
    $zip->addFromString('xl/worksheets/sheet' . ($i + 1) . '.xml', sx_sheet($sheetRows));
}
$zip->close();

header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="sequence_created_' . $suffix . '.xlsx"');
header('Cache-Control: max-age=0');
header('Content-Length: ' . filesize($tmp));
readfile($tmp);
unlink($tmp);
exit;
