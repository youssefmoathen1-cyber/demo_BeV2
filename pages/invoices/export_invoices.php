<?php
// pages/invoices/export_invoices.php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/functions.php';

checkPermission('invoices', 'allow_export');

// جلب معايير التصفية
$search = isset($_GET['search']) ? cleanInput($_GET['search']) : '';
$status_filter = isset($_GET['status']) ? cleanInput($_GET['status']) : '';
$patient_filter = isset($_GET['patient_id']) ? (int)$_GET['patient_id'] : 0;
$date_from = isset($_GET['date_from']) ? cleanInput($_GET['date_from']) : '';
$date_to = isset($_GET['date_to']) ? cleanInput($_GET['date_to']) : '';

// بناء استعلام
$where_conditions = ["i.deleted_at IS NULL"];
$params = [];

// تقييد الصلاحية: المدير والمحاسب يرون الكل، وبقية المستخدمين فواتيرهم فقط
if (!isAdminOrAccountant()) {
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $eid = isset($_SESSION['employee_id']) ? (int)$_SESSION['employee_id'] : 0;
    if ($uid > 0 || $eid > 0) {
        $where_conditions[] = "i.id IN (
            SELECT DISTINCT inv.id FROM invoices inv
            LEFT JOIN patient_visits pv ON inv.visit_id = pv.id
            WHERE inv.created_by = $uid
            OR ($eid > 0 AND pv.doctor_id = $eid)
        )";
    } else {
        $where_conditions[] = "1=0";
    }
}

if (!empty($search)) {
    $where_conditions[] = "(i.invoice_number LIKE ? OR p.first_name LIKE ? OR p.last_name LIKE ? OR p.patient_number LIKE ?)";
    $search_term = "%$search%";
    $params[] = $search_term;
    $params[] = $search_term;
    $params[] = $search_term;
    $params[] = $search_term;
}

if (!empty($status_filter)) {
    $where_conditions[] = "i.status = ?";
    $params[] = $status_filter;
}

if ($patient_filter > 0) {
    $where_conditions[] = "i.patient_id = ?";
    $params[] = $patient_filter;
}

if (!empty($date_from)) {
    $where_conditions[] = "i.invoice_date >= ?";
    $params[] = $date_from;
}

if (!empty($date_to)) {
    $where_conditions[] = "i.invoice_date <= ?";
    $params[] = $date_to;
}

$where_clause = implode(" AND ", $where_conditions);

// جلب البيانات
try {
    $sql = "
        SELECT i.invoice_number, i.invoice_date, i.due_date,
               p.first_name, p.last_name, p.patient_number, p.phone,
               i.subtotal, i.tax_amount, i.discount_amount, i.total_amount,
               i.paid_amount, i.remaining_amount, i.status, i.currency, i.notes
        FROM invoices i
        LEFT JOIN patients p ON i.patient_id = p.id
        WHERE $where_clause
        ORDER BY i.invoice_date DESC
    ";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
} catch (PDOException $e) {
    error_log("Error exporting invoices: " . $e->getMessage());
    showMessage('danger', 'حدث خطأ في تصدير البيانات');
    header('Location: invoices.php');
    exit;
}

// إعداد رؤوس التصدير
$headers = [
    'رقم الفاتورة',
    'تاريخ الفاتورة',
    'تاريخ الاستحقاق',
    'المريض',
    'رقم الملف',
    'الهاتف',
    'المجموع الفرعي',
    'الضريبة',
    'الخصم',
    'الإجمالي',
    'المدفوع',
    'المتبقي',
    'الحالة',
    'العملة',
    'ملاحظات'
];

// تحضير البيانات
function invoiceExportPhoneCell($phone) {
    $raw = trim((string)$phone);
    if ($raw === '') return $raw;
    $digits = preg_replace('/\D+/', '', $raw);
    if ($digits === '') return $raw;
    // أرقام فقط (± ، مسافات، أقواس، شرطات) => خلية رقمية تحافظ على + والصفّر البادئة
    if (preg_replace('/[0-9+ ().\-]/', '', $raw) !== '') return $raw;
    if (strpos($raw, '+') === 0) {
        return ['__number' => true, 'value' => (float)$digits, 'format' => '"+"0'];
    }
    return ['__number' => true, 'value' => (float)$digits, 'format' => str_repeat('0', strlen($digits))];
}

$data = [];
foreach ($invoices as $inv) {
    $data[] = [
        $inv['invoice_number'],
        $inv['invoice_date'],
        $inv['due_date'] ?? '',
        $inv['first_name'] . ' ' . $inv['last_name'],
        $inv['patient_number'],
        invoiceExportPhoneCell($inv['phone'] ?? ''),
        number_format($inv['subtotal'], 2),
        number_format($inv['tax_amount'], 2),
        number_format($inv['discount_amount'], 2),
        number_format($inv['total_amount'], 2),
        number_format($inv['paid_amount'], 2),
        number_format($inv['remaining_amount'], 2),
        $inv['status'],
        $inv['currency'],
        $inv['notes']
    ];
}

// تصدير
$filename = 'invoices_export_' . date('Y-m-d_H-i-s');
exportToExcel($data, $headers, $filename);
?>