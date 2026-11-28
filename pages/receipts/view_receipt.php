<?php
// pages/receipts/view_receipt.php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

checkPermission('receipts', 'allow_view');

$receipt_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($receipt_id <= 0) {
    showMessage('danger', 'معرف الإيصال غير صالح');
    header('Location: receipts.php');
    exit;
}

// جلب بيانات الإيصال
$receipt = null;
try {
    $stmt = $pdo->prepare("
        SELECT r.*, 
               i.invoice_number, i.total_amount, i.subtotal, i.tax_amount, i.discount_amount, i.discount_percentage,
               i.paid_amount as invoice_paid, i.remaining_amount as invoice_remaining, i.invoice_date, i.notes as invoice_notes,
               p.id as patient_id, p.first_name, p.father_name, p.last_name, p.patient_number, p.phone, p.email, p.address
        FROM receipts r
        LEFT JOIN invoices i ON r.invoice_id = i.id
        LEFT JOIN patients p ON i.patient_id = p.id
        WHERE r.id = ? AND r.deleted_at IS NULL
    ");
    $stmt->execute([$receipt_id]);
    $receipt = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$receipt) {
        showMessage('danger', 'الإيصال غير موجود');
        header('Location: receipts.php');
        exit;
    }
} catch (PDOException $e) {
    error_log("Error fetching receipt: " . $e->getMessage());
    showMessage('danger', 'حدث خطأ في جلب البيانات');
    header('Location: receipts.php');
    exit;
}

// جلب إعدادات النظام
$currency_symbol = getSystemSetting('currency_symbol', 'financial', '$');
$company_name = getSystemSetting('company_name', 'general', 'نظام العيادة');
$company_address = getSystemSetting('company_address', 'general', '');
$company_phone = getSystemSetting('company_phone', 'general', '');
$company_email = getSystemSetting('company_email', 'general', '');
$tax_number = getSystemSetting('tax_number', 'financial', '');

$receipt_methods = [
    'CASH' => 'نقدي',
    'BANK_TRANSFER' => 'تحويل بنكي',
    'CREDIT_CARD' => 'بطاقة ائتمان',
    'CHEQUE' => 'شيك',
    'INSURANCE' => 'تأمين'
];

$receipt_number = 'RCP-' . str_pad($receipt['id'], 6, '0', STR_PAD_LEFT);

include '../../includes/header.php';
?>

<div class="container-fluid">
    
    <div class="row" id="receiptContent">
        <div class="col-md-8 mx-auto">
            <div class="card role-card card-item">
                <div class="card-item-header">
                    <h4 class="mb-0"><?php echo htmlspecialchars($company_name); ?></h4>
                    <small>إيصال قبض</small>
                </div>
                <div class="card-item-body">
                    <div class="row mb-4">
                        <div class="col-6">
                            <strong>رقم الإيصال:</strong> <?php echo $receipt_number; ?><br>
                            <strong>التاريخ:</strong> <?php echo date('Y-m-d', strtotime($receipt['payment_date'])); ?><br>
                            <strong>وقت الطباعة:</strong> <?php echo date('Y-m-d H:i:s'); ?>
                        </div>
                        <div class="col-6 text-end">
                            <strong>الفاتورة رقم:</strong> <?php echo htmlspecialchars($receipt['invoice_number']); ?><br>
                            <strong>تاريخ الفاتورة:</strong> <?php echo date('Y-m-d', strtotime($receipt['invoice_date'])); ?>
                        </div>
                    </div>
                    
                    <div class="alert alert-light">
                        <h6><i class="bi bi-person me-2"></i> معلومات المريض</h6>
                        <div class="row">
                            <div class="col-md-6">
                                <strong>الاسم:</strong> <?php echo htmlspecialchars($receipt['first_name'] . ' ' . $receipt['last_name']); ?><br>
                                <strong>رقم المريض:</strong> <?php echo htmlspecialchars($receipt['patient_number']); ?>
                            </div>
                            <div class="col-md-6">
                                <strong>الهاتف:</strong> <?php echo htmlspecialchars($receipt['phone'] ?? 'غير محدد'); ?><br>
                                <strong>العنوان:</strong> <?php echo htmlspecialchars($receipt['address'] ?? 'غير محدد'); ?>
                            </div>
                        </div>
                    </div>
                    
                    <table class="table table-bordered">
                        <tr>
                            <th style="width: 60%;">إجمالي الفاتورة</th>
                            <td class="text-end"><?php echo $currency_symbol . ' ' . number_format($receipt['total_amount'], 2); ?></td>
                        </tr>
                        <tr>
                            <th>المقبوض سابقاً</th>
                            <td class="text-end text-success"><?php echo $currency_symbol . ' ' . number_format($receipt['invoice_paid'] - $receipt['amount'], 2); ?></td>
                        </tr>
                        <tr class="table-success">
                            <th><strong>المبلغ المقبوض الآن</strong></th>
                            <td class="text-end fw-bold text-success"><?php echo $currency_symbol . ' ' . number_format($receipt['amount'], 2); ?></td>
                        </tr>
                        <tr>
                            <th>المتبقي بعد القبض</th>
                            <td class="text-end <?php echo $receipt['invoice_remaining'] == 0 ? 'text-success' : 'text-danger'; ?>">
                                <?php echo $currency_symbol . ' ' . number_format($receipt['invoice_remaining'], 2); ?>
                            </td>
                        </tr>
                    </table>
                    
                    <table class="table table-sm table-borderless">
                        <tr>
                            <th style="width: 40%;">طريقة السداد:</th>
                            <td>
                                <span class="system-badge info"><?php echo $receipt_methods[$receipt['receipt_method']] ?? $receipt['receipt_method']; ?></span>
                            </td>
                        </tr>
                        <?php if ($receipt['reference_number']): ?>
                        <tr>
                            <th>رقم المرجع:</th>
                            <td><?php echo htmlspecialchars($receipt['reference_number']); ?></td>
                        </tr>
                        <?php endif; ?>
                        <?php if ($receipt['notes']): ?>
                        <tr>
                            <th>ملاحظات:</th>
                            <td><?php echo nl2br(htmlspecialchars($receipt['notes'])); ?></td>
                        </tr>
                        <?php endif; ?>
                    </table>
                    
                    <div class="row mt-4">
                        <div class="col-6">
                            <hr>
                            <small>توقيع المستلم</small>
                        </div>
                        <div class="col-6 text-end">
                            <hr>
                            <small>توقيع المحصل</small>
                        </div>
                    </div>
                    
                    <div class="text-center mt-4">
                        <small class="text-muted">شكراً لثقتكم بنا</small><br>
                        <small class="text-muted">هذا الإيصال معتمد من قبل النظام</small>
                        <?php if ($tax_number): ?>
                        <br><small class="text-muted">الرقم الضريبي: <?php echo htmlspecialchars($tax_number); ?></small>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>



<?php include '../../includes/footer.php'; ?>