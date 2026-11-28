<?php
// pages/invoices/print_invoice_a4.php - طباعة A4
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

$invoice_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($invoice_id <= 0) {
    die('معرف الفاتورة غير صالح');
}

// جلب بيانات الفاتورة (نفس الكود السابق ولكن بدون أزرار الطباعة)
// ... (نفس الكود من print_invoice.php السابق مع إزالة أزرار الطباعة وإضافة زر طباعة واحد)

// جلب بيانات الفاتورة كاملة
$invoice = null;
$items = [];
$receipts = [];

try {
    // جلب معلومات الفاتورة مع بيانات المريض
    $stmt = $pdo->prepare("
        SELECT i.*, 
               p.id as patient_id, p.first_name, p.father_name, p.last_name, p.patient_number, p.phone, p.email, p.address,
               u.username as created_by_name
        FROM invoices i
        LEFT JOIN patients p ON i.patient_id = p.id
        LEFT JOIN users u ON i.created_by = u.id
        WHERE i.id = ? AND i.deleted_at IS NULL
    ");
    $stmt->execute([$invoice_id]);
    $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$invoice) {
        die('الفاتورة غير موجودة');
    }
    
    // جلب عناصر الفاتورة
    $stmt = $pdo->prepare("
        SELECT ii.*, s.service_name, s.service_name_ar
        FROM invoice_items ii
        LEFT JOIN services s ON ii.service_id = s.id
        WHERE ii.invoice_id = ?
        ORDER BY ii.id
    ");
    $stmt->execute([$invoice_id]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // جلب المقبوضات (صافي بعد خصم المرتجعات)
    $stmt = $pdo->prepare("
        SELECT 
            r.id,
            r.receipt_number,
            r.amount_paid - COALESCE(exc.total_refund, 0) as amount,
            r.paid_currency,
            r.amount_in_usd - COALESCE(exc.total_refund_usd, 0) as amount_in_usd,
            r.exchange_rate,
            r.payment_date as receipt_date,
            r.method_id,
            r.reference_number,
            r.notes,
            pm.method_name_ar as receipt_method
        FROM receivables r
        LEFT JOIN payment_methods pm ON r.method_id = pm.id
        LEFT JOIN (
            SELECT invoice_id, paid_currency,
                   SUM(amount_paid) as total_refund,
                   SUM(amount_in_usd) as total_refund_usd
            FROM receivables
            WHERE invoice_id = ? AND receipt_number LIKE 'EXC-%' AND deleted_at IS NULL AND status = 'COMPLETED'
            GROUP BY invoice_id, paid_currency
        ) exc ON r.invoice_id = exc.invoice_id AND r.paid_currency = exc.paid_currency
        WHERE r.invoice_id = ? AND r.deleted_at IS NULL AND r.status = 'COMPLETED' AND r.receipt_number NOT LIKE 'EXC-%'
        ORDER BY r.payment_date DESC
    ");
    $stmt->execute([$invoice_id, $invoice_id]);
    $receipts = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
} catch (PDOException $e) {
    die('حدث خطأ في جلب البيانات: ');
}

// إعدادات النظام
$company_name = getSystemSetting('system_name_ar') ?: getSystemSetting('clinic_name_ar', 'general', 'نظام العيادة');
$company_address = getSystemSetting('clinic_address', 'clinic', '');
$company_phone = getSystemSetting('clinic_phone', 'clinic', '');
$company_email = getSystemSetting('clinic_email', 'clinic', '');
$tax_rate = getSystemSetting('tax_rate', 'financial', 0);
$currency_symbol = getSystemSetting('currency_symbol', 'financial', '$');
$invoice_footer_text = getSystemSetting('invoice_footer_text_ar', 'financial', 'شكراً لثقتكم بنا');

$currency_symbols = ['USD' => '$', 'TRY' => '₺', 'EUR' => '€', 'GBP' => '£', 'SYP' => '£S'];
$currency_names = ['USD' => 'دولار', 'TRY' => 'ليرة تركية', 'EUR' => 'يورو', 'GBP' => 'جنيه', 'SYP' => 'ليرة سورية'];

$status_text = ['DRAFT' => 'مسودة', 'ISSUED' => 'صادرة', 'PAID' => 'مدفوعة', 'PARTIAL' => 'مدفوعة جزئياً', 'CANCELLED' => 'ملغاة'];

// دالة استخراج أرقام الأسنان من عناصر الفاتورة
function getPrintInvoiceItemTeeth($item) {
    $toothCodes = [];
    if (!empty($item['js_tooth'])) {
        $toothCodes = array_filter(explode(';', $item['js_tooth']));
    }
    if (empty($toothCodes) && !empty($item['item_description_ar'])) {
        // نمط: "الأسنان: 11، 21" (جمع - متعدد)
        if (preg_match('/الأسنان:\s*([\d,\s]+)/u', $item['item_description_ar'], $m)) {
            $toothCodes = array_map('trim', explode(',', $m[1]));
        }
        // نمط: "السن: 46" (مفرد)
        elseif (preg_match('/السن:\s*(\d+)/u', $item['item_description_ar'], $m)) {
            $toothCodes = [$m[1]];
        }
    }
    return $toothCodes;
}
?>
<!DOCTYPE html>
<html dir="rtl" lang="ar">
<head>
    <meta charset="UTF-8">
    <title>فاتورة <?php echo htmlspecialchars($invoice['invoice_number']); ?></title>
    <style>
        @media print {
            body { margin: 0; padding: 0; }
            .no-print { display: none; }
            .invoice-container { margin: 0; padding: 15px; }
        }
        body {
            direction: rtl;
            padding: 20px;
            font-size: 14px;
        }
        .invoice-container {
            max-width: 1000px;
            margin: 0 auto;
            background: #fff;
        }
        .invoice-header {
            text-align: center;
            padding: 15px;
            border-bottom: 2px solid #4CAF50;
        }
        .company-name {
            font-size: 22px;
            font-weight: bold;
            color: #4CAF50;
        }
        .invoice-title {
            text-align: center;
            padding: 10px;
            background: #4CAF50;
            color: white;
            font-size: 18px;
            font-weight: bold;
        }
        .info-table, .items-table, .totals-table, .receipts-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 15px;
        }
        .info-table td, .items-table td, .items-table th, .totals-table td, .receipts-table td, .receipts-table th {
            border: 1px solid #ddd;
            padding: 8px;
        }
        .info-table td:first-child, .totals-table td:first-child {
            background: #f5f5f5;
            font-weight: bold;
            width: 30%;
        }
        .items-table th, .receipts-table th {
            background: #4CAF50;
            color: white;
            text-align: center;
        }
        .items-table td, .receipts-table td {
            text-align: center;
        }
        .totals-table {
            width: 350px;
            margin-right: auto;
        }
        .footer {
            text-align: center;
            padding: 15px;
            border-top: 1px solid #ddd;
            font-size: 12px;
            color: #666;
        }
        .status-paid { background: #4CAF50; color: white; padding: 3px 8px; border-radius: 3px; }
        .status-partial { background: #FF9800; color: white; padding: 3px 8px; border-radius: 3px; }
        .status-issued { background: #2196F3; color: white; padding: 3px 8px; border-radius: 3px; }
        .text-end { text-align: left; }
        .fw-bold { font-weight: bold; }
        .text-success { color: green; }
        .text-danger { color: red; }
        .no-print { text-align: center; margin-bottom: 20px; }
        .btn-print { background: #4CAF50; color: white; border: none; padding: 10px 20px; cursor: pointer; border-radius: 5px; }
    </style>
</head>
<body>
    <div class="no-print">
        <button class="btn-print" onclick="window.print()">🖨️ طباعة الفاتورة</button>
        <button class="btn-print" onclick="window.close()" style="background: #f44336; margin-right: 10px;">❌ إغلاق</button>
    </div>
    
    <div class="invoice-container">
        <div class="invoice-header">
            <div class="company-name"><?php echo htmlspecialchars($company_name); ?></div>
            <div class="company-details">
                <?php if ($company_address): echo htmlspecialchars($company_address) . '<br>'; endif; ?>
                <?php if ($company_phone): echo 'هاتف: ' . htmlspecialchars($company_phone); endif; ?>
                <?php if ($company_email): echo ' | بريد: ' . htmlspecialchars($company_email); endif; ?>
            </div>
        </div>
        
        <div class="invoice-title">
            فاتورة رقم: <?php echo htmlspecialchars($invoice['invoice_number']); ?>
        </div>
        
        <div class="invoice-body">
            <table class="info-table">
                <tr><td>رقم الفاتورة:</td><td><strong><?php echo htmlspecialchars($invoice['invoice_number']); ?></strong></td>
                    <td>التاريخ:</td><td><?php echo date('Y-m-d', strtotime($invoice['invoice_date'])); ?></td></tr>
                <tr><td>حالة الفاتورة:</td>
                    <td><span class="status-<?php echo strtolower($invoice['status'] == 'PARTIAL' ? 'partial' : $invoice['status']); ?>"><?php echo $status_text[$invoice['status']] ?? $invoice['status']; ?></span></td>
                    <td>تاريخ الاستحقاق:</td><td><?php echo $invoice['due_date'] ? date('Y-m-d', strtotime($invoice['due_date'])) : 'غير محدد'; ?></td></tr>
                <tr><td>اسم المريض:</td><td colspan="3"><strong><?php echo htmlspecialchars($invoice['first_name'] . ' ' . $invoice['last_name']); ?></strong></td></tr>
                <tr><td>رقم المريض:</td><td><?php echo htmlspecialchars($invoice['patient_number']); ?></td>
                    <td>الهاتف:</td><td><?php echo htmlspecialchars($invoice['phone'] ?? 'غير محدد'); ?></td></tr>
            </table>
            
            <?php if (!empty($items)): ?>
            <table class="items-table">
                <thead><tr><th>#</th><th>الخدمة</th><th>الأسنان</th><th>الكمية</th><th>سعر الوحدة</th><th>الإجمالي</th></tr></thead>
                <tbody>
                    <?php foreach ($items as $index => $item): 
                        $itemTeeth = getPrintInvoiceItemTeeth($item);
                    ?>
                    <tr><td><?php echo $index + 1; ?></td>
                        <td style="text-align:right;"><?php echo htmlspecialchars($item['service_name_ar'] ?? $item['service_name']); ?></td>
                        <td>
                            <?php if (!empty($itemTeeth)): ?>
                                <?php foreach ($itemTeeth as $tooth): ?>
                                <span style="display:inline-block;background:#e3f2fd;color:#1565c0;padding:2px 6px;border-radius:3px;margin:1px;font-size:11px;"><?php echo htmlspecialchars(trim($tooth)); ?></span>
                                <?php endforeach; ?>
                            <?php else: ?>
                            <span style="color:#999;">—</span>
                            <?php endif; ?>
                        </td>
                        <td><?php echo $item['quantity']; ?></td>
                        <td><?php echo $currency_symbol . ' ' . number_format($item['unit_price'], 2); ?></td>
                        <td><?php echo $currency_symbol . ' ' . number_format($item['total_price'], 2); ?></td></tr>
                    <?php endforeach; ?>
                </tbody>
             </table>
            <?php endif; ?>
            
            <table class="totals-table">
                <tr><td>المجموع الفرعي:</td><td><?php echo $currency_symbol . ' ' . number_format($invoice['subtotal'], 2); ?></td></tr>
                <?php if (($invoice['discount_amount'] ?? 0) > 0): ?>
                <tr><td>الخصم (<?php echo $invoice['discount_percentage']; ?>%):</td><td style="color:red;">- <?php echo $currency_symbol . ' ' . number_format($invoice['discount_amount'], 2); ?></td></tr>
                <?php endif; ?>
                <tr><td>الضريبة (<?php echo $tax_rate; ?>%):</td><td><?php echo $currency_symbol . ' ' . number_format($invoice['tax_amount'], 2); ?></td></tr>
                <tr style="background:#4CAF50;color:black;"><td>الإجمالي النهائي:</td><td><?php echo $currency_symbol . ' ' . number_format($invoice['total_amount'], 2); ?></td></tr>
                <tr><td>المقبوض:</td><td class="text-success"><?php echo $currency_symbol . ' ' . number_format($invoice['paid_amount'], 2); ?></td></tr>
                <tr><td>المتبقي:</td><td class="<?php echo ($invoice['remaining_amount'] ?? 0) > 0 ? 'text-danger' : 'text-success'; ?>"><?php echo $currency_symbol . ' ' . number_format($invoice['remaining_amount'] ?? 0, 2); ?></td></tr>
            </table>
            
            <?php if (!empty($receipts)): ?>
            <h4>💰 إيصالات القبض</h4>
            <table class="receipts-table">
                <thead><tr><th>رقم الإيصال</th><th>التاريخ</th><th>المعادل (USD)</th><th>طريقة السداد</th><th>المرجع</th></tr></thead>
                <tbody>
                    <?php foreach ($receipts as $receipt): ?>
                    <tr><td><?php echo htmlspecialchars($receipt['receipt_number']); ?></td>
                        <td><?php echo date('Y-m-d', strtotime($receipt['receipt_date'])); ?></td>
                        <td>$ <?php echo number_format($receipt['amount_in_usd'], 2); ?></td>
                        <td><?php echo htmlspecialchars($receipt['receipt_method'] ?? 'نقدي'); ?></td>
                        <td><?php echo htmlspecialchars($receipt['reference_number'] ?? '—'); ?></td></tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
            
            <?php if (!empty($invoice['notes'])): ?>
            <div style="margin-top:15px;padding:10px;background:#f5f5f5;border-radius:5px;">
                <strong>ملاحظات:</strong><br><?php echo nl2br(htmlspecialchars($invoice['notes'])); ?>
            </div>
            <?php endif; ?>
        </div>
        
        <div class="footer">
            <?php echo htmlspecialchars($invoice_footer_text); ?><br>
            هذه الفاتورة معتمدة من النظام
        </div>
    </div>
</body>
</html>