<?php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

$invoice_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$paper_size = isset($_GET['paper']) ? $_GET['paper'] : '80';

if ($invoice_id <= 0) {
    die('معرف الفاتورة غير صالح');
}

$invoice = null;
$items = [];
$receipts = [];

try {
    $stmt = $pdo->prepare("
        SELECT i.*, p.first_name, p.last_name, p.patient_number
        FROM invoices i
        LEFT JOIN patients p ON i.patient_id = p.id
        WHERE i.id = ? AND i.deleted_at IS NULL
    ");
    $stmt->execute([$invoice_id]);
    $invoice = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$invoice) die('الفاتورة غير موجودة');

    $stmt = $pdo->prepare("
        SELECT ii.*, s.service_name_ar
        FROM invoice_items ii
        LEFT JOIN services s ON ii.service_id = s.id
        WHERE ii.invoice_id = ?
    ");
    $stmt->execute([$invoice_id]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $stmt = $pdo->prepare("
        SELECT r.receipt_number, r.amount_paid, r.paid_currency, r.payment_date, pm.method_name_ar as receipt_method
        FROM receivables r
        LEFT JOIN payment_methods pm ON r.method_id = pm.id
        WHERE r.invoice_id = ? AND r.deleted_at IS NULL AND r.status = 'COMPLETED' AND r.receipt_number NOT LIKE 'EXC-%'
    ");
    $stmt->execute([$invoice_id]);
    $receipts = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (PDOException $e) {
    die('خطأ');
}

$company_name = getSystemSetting('system_name_ar') ?: getSystemSetting('clinic_name_ar', 'general', 'عيادتنا');
$company_phone = getSystemSetting('clinic_phone', 'clinic', '');
$clinic_address = getSystemSetting('clinic_address', 'clinic', '');
$currency_symbol = getSystemSetting('currency_symbol', 'financial', '$');
$currency_symbols = ['USD' => '$', 'TRY' => '₺', 'EUR' => '€'];

$width = ($paper_size == '58') ? 32 : 48;

function center($text, $w) {
    $len = mb_strlen($text);
    $pad = max(0, (int)(($w - $len) / 2));
    return str_repeat(' ', $pad) . $text;
}

function right($text, $w) {
    $len = mb_strlen($text);
    $pad = max(0, $w - $len);
    return str_repeat(' ', $pad) . $text;
}

header('Content-Type: text/plain; charset=utf-8');
echo str_repeat('=', $width) . "\n";
echo right($company_name, $width) . "\n";
echo "\n";
if ($clinic_address) {
    echo right($clinic_address, $width) . "\n";
    echo "\n";
}
echo str_repeat('=', $width) . "\n";
echo center('فاتورة ضريبية', $width) . "\n";
echo "\n";
echo center($invoice['invoice_number'], $width) . "\n";
echo str_repeat('-', $width) . "\n";

$d = date('Y-m-d', strtotime($invoice['invoice_date']));
$t = date('h:i A');
echo center('التاريخ:  ' . $d . '  الوقت: ' . $t, $width) . "\n";
echo str_repeat('-', $width) . "\n";

echo center('المريض:' . $invoice['first_name'] . ' ' . $invoice['last_name'], $width) . "\n";
echo center('رقم الملف:' . $invoice['patient_number'], $width) . "\n";
echo str_repeat('-', $width) . "\n";

echo "\n";
echo center('الخدمات', $width) . "\n";
echo str_repeat('-', $width) . "\n";

$total = 0;
foreach ($items as $item):
    $name = $item['service_name_ar'] ?? 'خدمة';
    $qty = $item['quantity'];
    $price = $item['unit_price'];
    $line_total = $item['total_price'];
    $total += $line_total;
    $t = $currency_symbol . number_format($line_total, 2);
    $d = $qty . ' × ' . $currency_symbol . number_format($price, 2);
    $sp = max(1, $width - mb_strlen($name) - mb_strlen($t) - mb_strlen('  ') - mb_strlen($d));
    echo $name . str_repeat(' ', $sp) . $t . '  ' . $d . "\n";
endforeach;

$tax_amount = $invoice['tax_amount'];
$discount = $invoice['discount_amount'];
$grand_total = $invoice['total_amount'];

echo str_repeat('-', $width) . "\n";
echo 'المجموع: ' . $currency_symbol . number_format($invoice['subtotal'], 2) . "\n";
if ($discount > 0) {
    echo 'الخصم: - ' . $currency_symbol . number_format($discount, 2) . "\n";
}
echo 'الضريبة: ' . $currency_symbol . number_format($tax_amount, 2) . "\n";
echo str_repeat('=', $width) . "\n";
echo 'الإجمالي: ' . $currency_symbol . number_format($grand_total, 2) . "\n";
echo str_repeat('-', $width) . "\n";
echo 'المدفوع: ' . $currency_symbol . number_format($invoice['paid_amount'], 2) . "\n";
if ($invoice['remaining_amount'] > 0) {
    echo 'الباقي: ' . $currency_symbol . number_format($invoice['remaining_amount'], 2) . "\n";
}
echo str_repeat('-', $width) . "\n";

echo "\n";
echo center('شكراً لزيارتكم', $width) . "\n";
echo center('مع تمنياتنا بالشفاء العاجل', $width) . "\n";
echo str_repeat('=', $width) . "\n";
