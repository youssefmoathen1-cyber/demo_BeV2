<?php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

checkPermission('payments', 'allow_print');

$payment_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($payment_id <= 0) {
    showMessage('danger', 'معرف الدفعة غير صحيح.', 'payments.php');
    exit;
}

$payment = null;
try {
    $stmt = $pdo->prepare("
        SELECT p.*,
               pm.method_name_ar, pm.method_code, pm.method_icon, pm.method_color,
               u.full_name as created_by_name,
               s.supplier_name,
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
        showMessage('danger', 'الدفعة غير موجودة أو تم حذفها.', 'payments.php');
        exit;
    }
} catch (PDOException $e) {
    error_log("Print Error: " . $e->getMessage());
    showMessage('danger', 'حدث خطأ في جلب بيانات الدفعة.', 'payments.php');
    exit;
}

$clinic_info = getClinicInfo($pdo);

$source_types = [
    'PATIENT' => 'مريض',
    'SUPPLIER' => 'مورد',
    'EMPLOYEE' => 'موظف',
    'EXPENSE' => 'مصروف تشغيلي',
    'LAB' => 'مخبر',
    'INSURANCE' => 'شركة تأمين',
    'OTHER' => 'أخرى'
];

$status_labels = [
    'COMPLETED' => 'مكتملة',
    'PENDING' => 'معلقة',
    'FAILED' => 'فاشلة',
    'REFUNDED' => 'مسترجع',
    'CANCELLED' => 'ملغاة'
];

$display_name = '';
switch ($payment['source_type']) {
    case 'SUPPLIER': $display_name = $payment['supplier_name'] ?? $source_types['SUPPLIER']; break;
    case 'EMPLOYEE': $display_name = $payment['employee_name'] ?? $source_types['EMPLOYEE']; break;
    case 'LAB': $display_name = $payment['lab_name'] ?? $source_types['LAB']; break;
    case 'EXPENSE': $display_name = 'مصروف تشغيلي'; break;
    default: $display_name = $source_types[$payment['source_type']] ?? $payment['source_type'];
}

$direction_text = $payment['direction'] == 'INCOMING' ? 'وارد (قبض)' : 'صادر (دفع)';
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>طباعة الدفعة | <?php echo htmlspecialchars($clinic_info['name_ar'] ?? 'ClinicFlow'); ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700;800&display=swap" rel="stylesheet">
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Tajawal', sans-serif;
            color: #111827;
            line-height: 1.6;
            background: #fff;
            padding: 20px;
        }
        .print-wrapper {
            max-width: 210mm;
            margin: 0 auto;
            padding: 10mm 15mm;
            background: #fff;
        }
        .print-header {
            text-align: center;
            border-bottom: 2px solid #111827;
            padding-bottom: 15px;
            margin-bottom: 20px;
        }
        .clinic-name { font-size: 1.5rem; font-weight: 800; }
        .clinic-address { font-size: 0.85rem; color: #6b7280; margin-top: 4px; }
        .doc-title { font-size: 1.2rem; font-weight: 700; margin-top: 8px; }
        .doc-meta { font-size: 0.85rem; color: #6b7280; margin-top: 4px; }
        .info-table { width: 100%; border-collapse: collapse; margin: 15px 0; }
        .info-table td { padding: 8px 12px; border-bottom: 1px dotted #d1d5db; }
        .info-table .label { font-weight: 500; color: #6b7280; width: 35%; }
        .info-table .value { font-weight: 600; color: #111827; }
        .amount-value { font-size: 1.1rem; font-weight: 800; color: #16a34a; }
        .section-title {
            font-weight: 700; font-size: 1rem;
            margin: 15px 0 8px; padding-bottom: 5px;
            border-bottom: 1px solid #111827;
        }
        .notes-box {
            background: #f9fafb; padding: 10px; border-radius: 4px;
            margin-top: 10px; font-size: 0.9rem;
            border: 1px solid #e5e7eb;
        }
        .print-footer {
            text-align: center;
            border-top: 2px solid #111827;
            padding-top: 15px;
            margin-top: 25px;
            font-size: 0.85rem;
            color: #6b7280;
        }
        .thank-msg { font-weight: 700; font-size: 1rem; color: #111827; margin-bottom: 4px; }
        .signature { text-align: left; margin-top: 30px; font-size: 0.9rem; }
        .print-controls {
            position: fixed; bottom: 20px; left: 50%; transform: translateX(-50%);
            background: #fff; padding: 10px 20px; border-radius: 30px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.15); z-index: 9999;
            display: flex; gap: 10px; align-items: center;
            border: 1px solid #e5e7eb;
        }
        .ctrl-btn {
            padding: 8px 16px; border: none; border-radius: 20px; cursor: pointer;
            font-weight: 600; font-family: inherit; font-size: 0.85rem;
            transition: opacity 0.2s;
        }
        .btn-print { background: #16a34a; color: #fff; }
        .btn-close { background: #ef4444; color: #fff; }
        .ctrl-btn:hover { opacity: 0.85; }
        .status-label {
            display: inline-block; padding: 2px 10px; border-radius: 12px;
            font-size: 0.8rem; font-weight: 600;
        }
        .status-completed { background: #d1fae5; color: #065f46; }
        .status-pending { background: #fef3c7; color: #92400e; }
        .status-failed { background: #fee2e2; color: #991b1b; }
        .status-refunded { background: #dbeafe; color: #1e40af; }
        .status-cancelled { background: #f3f4f6; color: #4b5563; }
        @media print {
            body { background: #fff; padding: 0; }
            .print-controls { display: none !important; }
            .print-wrapper { box-shadow: none; padding: 0; max-width: 100%; }
            @page { margin: 10mm; size: A4; }
        }
    </style>
</head>
<body>

<div class="print-wrapper">
    <div class="print-header">
        <div class="clinic-name"><?php echo htmlspecialchars($clinic_info['name_ar'] ?? 'ClinicFlow'); ?></div>
        <?php if (!empty($clinic_info['address'])): ?>
        <div class="clinic-address"><?php echo htmlspecialchars($clinic_info['address']); ?></div>
        <?php endif; ?>
        <div class="doc-title"><?php echo $direction_text == 'وارد (قبض)' ? 'سند قبض' : 'سند صرف'; ?></div>
        <div class="doc-meta">رقم: <strong><?php echo htmlspecialchars($payment['payment_number']); ?></strong> | التاريخ: <?php echo date('Y-m-d H:i', strtotime($payment['created_at'])); ?></div>
    </div>

    <div class="section-title">معلومات الدفعة</div>
    <table class="info-table">
        <tr><td class="label">رقم الدفعة</td><td class="value"><?php echo htmlspecialchars($payment['payment_number']); ?></td></tr>
        <tr><td class="label">تاريخ الدفع</td><td class="value"><?php echo date('Y/m/d', strtotime($payment['payment_date'])); ?></td></tr>
        <tr><td class="label">الاتجاه</td><td class="value"><?php echo $direction_text; ?></td></tr>
        <tr><td class="label">نوع المصدر</td><td class="value"><?php echo $source_types[$payment['source_type']] ?? $payment['source_type']; ?></td></tr>
        <tr><td class="label">اسم المصدر</td><td class="value"><?php echo htmlspecialchars($display_name); ?></td></tr>
        <tr><td class="label">المبلغ</td><td class="value amount-value"><?php echo number_format($payment['amount'], 2); ?> <?php echo htmlspecialchars($payment['currency']); ?></td></tr>
        <tr><td class="label">المعادل بالدولار</td><td class="value amount-value"><?php echo number_format($payment['amount_in_base_currency'], 2); ?> USD</td></tr>
        <?php if ($payment['exchange_rate'] > 0): ?>
        <tr><td class="label">سعر الصرف</td><td class="value" style="font-family:monospace;">1 <?php echo htmlspecialchars($payment['currency']); ?> = <?php echo number_format($payment['exchange_rate'], 4); ?> USD</td></tr>
        <?php endif; ?>
        <tr><td class="label">طريقة الدفع</td><td class="value"><?php echo htmlspecialchars($payment['method_name_ar'] ?? 'نقدي'); ?></td></tr>
        <?php if (!empty($payment['reference_number'])): ?>
        <tr><td class="label">الرقم المرجعي</td><td class="value" style="font-family:monospace;"><?php echo htmlspecialchars($payment['reference_number']); ?></td></tr>
        <?php endif; ?>
        <?php if (!empty($payment['bank_name'])): ?>
        <tr><td class="label">اسم البنك</td><td class="value"><?php echo htmlspecialchars($payment['bank_name']); ?></td></tr>
        <?php endif; ?>
        <?php if (!empty($payment['check_number'])): ?>
        <tr><td class="label">رقم الشيك</td><td class="value"><?php echo htmlspecialchars($payment['check_number']); ?></td></tr>
        <?php endif; ?>
        <tr><td class="label">الحالة</td><td class="value"><span class="status-label status-<?php echo strtolower($payment['status']); ?>"><?php echo $status_labels[$payment['status']] ?? $payment['status']; ?></span></td></tr>
    </table>

    <?php if (!empty($payment['notes'])): ?>
    <div class="section-title">ملاحظات</div>
    <div class="notes-box"><?php echo nl2br(htmlspecialchars($payment['notes'])); ?></div>
    <?php endif; ?>

    <div class="print-footer">
        <div class="thank-msg">شكراً لثقتكم بنا</div>
        <div>تم الإنشاء بواسطة: <?php echo htmlspecialchars($payment['created_by_name'] ?? 'النظام'); ?></div>
        <div class="signature">التوقيع: __________________________</div>
    </div>
</div>

<div class="print-controls no-print">
    <button class="ctrl-btn btn-print" onclick="window.print()">🖨️ طباعة</button>
    <button class="ctrl-btn btn-close" onclick="window.close()">✕ إغلاق</button>
</div>

<script>
window.addEventListener('load', function() {
    setTimeout(function() {
        window.print();
    }, 500);
});
</script>

</body>
</html>
