<?php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

header('Content-Type: application/json; charset=utf-8');

$invoice_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($invoice_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'معرف الفاتورة غير صالح']);
    exit;
}

// تقييد الصلاحية: غير المدير/المحاسب يرى فواتيره فقط
$scopeCond = "";
if (!isAdminOrAccountant()) {
    $uid = (int)($_SESSION['user_id'] ?? 0);
    $eid = isset($_SESSION['employee_id']) ? (int)$_SESSION['employee_id'] : 0;
    $scopeCond = " AND i.id IN (
        SELECT DISTINCT inv.id FROM invoices inv
        LEFT JOIN patient_visits pv ON inv.visit_id = pv.id
        WHERE inv.created_by = $uid
        OR ($eid > 0 AND pv.doctor_id = $eid)
    )";
}

try {
    $stmt = $pdo->prepare("
        SELECT i.*, 
               p.first_name, p.last_name, p.patient_number,
               COALESCE(CONCAT_WS(' ', e.first_name, NULLIF(e.father_name,''), e.last_name), u.full_name, u.username) as created_by_name
        FROM invoices i
        LEFT JOIN patients p ON i.patient_id = p.id
        LEFT JOIN users u ON i.created_by = u.id
        LEFT JOIN employees e ON u.employee_id = e.id
        WHERE i.id = ? AND i.deleted_at IS NULL $scopeCond
    ");
    $stmt->execute([$invoice_id]);
    $invoice = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$invoice) {
        echo json_encode(['success' => false, 'message' => 'الفاتورة غير موجودة']);
        exit;
    }

    $statuses = [
        'DRAFT' => 'مسودة',
        'ISSUED' => 'صادرة',
        'PARTIAL' => 'مدفوعة جزئياً',
        'PAID' => 'مدفوعة',
        'OVERDUE' => 'متأخرة',
        'CANCELLED' => 'ملغاة'
    ];

    $data = [
        'invoice_number' => $invoice['invoice_number'],
        'invoice_date' => $invoice['invoice_date'],
        'due_date' => $invoice['due_date'] ?? null,
        'total_amount' => (float)$invoice['total_amount'],
        'subtotal' => (float)$invoice['subtotal'],
        'tax_amount' => (float)$invoice['tax_amount'],
        'paid_amount' => (float)$invoice['paid_amount'],
        'remaining_amount' => (float)$invoice['remaining_amount'],
        'status' => $invoice['status'],
        'status_text' => $statuses[$invoice['status']] ?? $invoice['status'],
        'patient_name' => ($invoice['first_name'] ?? '') . ' ' . ($invoice['last_name'] ?? ''),
        'patient_number' => $invoice['patient_number'] ?? '-',
        'notes' => $invoice['notes'] ?? null,
        'created_by_name' => $invoice['created_by_name'] ?? '-',
        'created_at' => $invoice['created_at']
    ];

    echo json_encode(['success' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
} catch (Exception $e) {
    error_log("Error fetching invoice details: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'حدث خطأ في جلب البيانات']);
}
