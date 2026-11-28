<?php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

header('Content-Type: application/json; charset=utf-8');

$payment_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($payment_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'معرف الدفعة غير صالح']);
    exit;
}

try {
    $stmt = $pdo->prepare("
        SELECT p.*,
               pm.method_name_ar, pm.method_icon, pm.method_color,
               u.full_name as created_by_name,
               s.supplier_name, s.supplier_code,
               CONCAT(e.first_name, ' ', e.last_name) as employee_name,
               l.lab_name_ar as lab_name
        FROM payments p
        LEFT JOIN payment_methods pm ON p.payment_method = pm.method_code
        LEFT JOIN users u ON p.created_by = u.id
        LEFT JOIN suppliers s ON p.source_type = 'SUPPLIER' AND p.source_id = s.id
        LEFT JOIN employees e ON p.source_type = 'EMPLOYEE' AND p.source_id = e.id
        LEFT JOIN laboratories l ON p.source_type = 'LAB' AND p.source_id = l.id
        WHERE p.id = ? AND p.deleted_at IS NULL
    ");
    $stmt->execute([$payment_id]);
    $payment = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$payment) {
        echo json_encode(['success' => false, 'message' => 'الدفعة غير موجودة']);
        exit;
    }

    $source_types = [
        'PATIENT' => 'مريض',
        'SUPPLIER' => 'مورد',
        'EMPLOYEE' => 'موظف',
        'EXPENSE' => 'مصروف تشغيلي',
        'LAB' => 'مخبر',
        'INSURANCE' => 'شركة تأمين',
        'OTHER' => 'أخرى'
    ];

    $source_name = '';
    switch ($payment['source_type']) {
        case 'SUPPLIER': $source_name = $payment['supplier_name'] ?? ''; break;
        case 'EMPLOYEE': $source_name = $payment['employee_name'] ?? ''; break;
        case 'LAB': $source_name = $payment['lab_name'] ?? ''; break;
        case 'EXPENSE': $source_name = 'مصروف تشغيلي'; break;
        default: $source_name = $source_types[$payment['source_type']] ?? '';
    }

    $data = [
        'id' => (int)$payment['id'],
        'payment_number' => $payment['payment_number'],
        'payment_date' => $payment['payment_date'],
        'payment_date_formatted' => date('Y/m/d', strtotime($payment['payment_date'])),
        'direction' => $payment['direction'],
        'direction_text' => $payment['direction'] == 'INCOMING' ? 'وارد (قبض)' : 'صادر (دفع)',
        'source_type' => $payment['source_type'],
        'source_type_text' => $source_types[$payment['source_type']] ?? $payment['source_type'],
        'source_id' => $payment['source_id'],
        'source_name' => $source_name,
        'amount' => (float)$payment['amount'],
        'amount_formatted' => number_format($payment['amount'], 2),
        'currency' => $payment['currency'],
        'exchange_rate' => (float)$payment['exchange_rate'],
        'amount_in_base_currency' => (float)$payment['amount_in_base_currency'],
        'amount_in_usd_formatted' => number_format($payment['amount_in_base_currency'], 2),
        'payment_method' => $payment['payment_method'],
        'method_name_ar' => $payment['method_name_ar'] ?? 'نقدي',
        'method_icon' => $payment['method_icon'] ?? 'bi-cash',
        'method_color' => $payment['method_color'] ?? '#28a745',
        'reference_number' => $payment['reference_number'] ?? '',
        'bank_name' => $payment['bank_name'] ?? '',
        'check_number' => $payment['check_number'] ?? '',
        'check_date' => $payment['check_date'] ?? '',
        'notes' => $payment['notes'] ?? '',
        'status' => $payment['status'],
        'status_text' => $payment['status'] == 'COMPLETED' ? 'مكتملة' : ($payment['status'] == 'PENDING' ? 'معلقة' : ($payment['status'] == 'FAILED' ? 'فاشلة' : ($payment['status'] == 'REFUNDED' ? 'مسترجع' : ($payment['status'] == 'CANCELLED' ? 'ملغاة' : $payment['status'])))),
        'created_by_name' => $payment['created_by_name'] ?? '-',
        'created_at' => $payment['created_at'],
        'created_at_formatted' => date('Y/m/d H:i:s', strtotime($payment['created_at']))
    ];

    echo json_encode(['success' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    error_log("Error fetching payment details: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'حدث خطأ في جلب البيانات']);
}
