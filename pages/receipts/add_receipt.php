<?php
// pages/receipts/add_receipt.php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

checkPermission('receipts', 'allow_add');

$invoice_id = isset($_GET['invoice_id']) ? (int)$_GET['invoice_id'] : 0;

if ($invoice_id <= 0) {
    showMessage('danger', 'معرف الفاتورة غير صالح');
    header('Location: ../invoices/invoices.php');
    exit;
}

// جلب بيانات الفاتورة
$invoice = null;
try {
    $stmt = $pdo->prepare("
        SELECT i.*, 
               p.first_name, p.father_name, p.last_name, p.patient_number, p.phone, p.email
        FROM invoices i
        LEFT JOIN patients p ON i.patient_id = p.id
        WHERE i.id = ? AND i.deleted_at IS NULL
    ");
    $stmt->execute([$invoice_id]);
    $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$invoice) {
        showMessage('danger', 'الفاتورة غير موجودة');
        header('Location: ../invoices/invoices.php');
        exit;
    }
    
    if ($invoice['status'] == 'CANCELLED') {
        showMessage('warning', 'لا يمكن إضافة قبض لفاتورة ملغاة');
        header('Location: ../invoices/view_invoice.php?id=' . $invoice_id);
        exit;
    }
    
    if ($invoice['status'] == 'PAID') {
        showMessage('warning', 'الفاتورة مدفوعة بالكامل');
        header('Location: ../invoices/view_invoice.php?id=' . $invoice_id);
        exit;
    }
    
} catch (PDOException $e) {
    error_log("Error fetching invoice: " . $e->getMessage());
    showMessage('danger', 'حدث خطأ في جلب البيانات');
    header('Location: ../invoices/invoices.php');
    exit;
}

$currency_symbol = getSystemSetting('currency_symbol', 'financial', '$');
$company_name = getSystemSetting('company_name', 'general', 'نظام العيادة');

include '../../includes/header.php';
?>

<div class="container-fluid">
    <div class="page-header">
        <div class="row align-items-center">
            <div class="col">
                <h2 class="mb-0">
                    <i class="fas fa-hand-holding-usd me-2"></i> تسجيل قبض جديد
                </h2>
                <nav aria-label="breadcrumb">
                    <ol class="breadcrumb mb-0 mt-2">
                        <li class="breadcrumb-item"><a href="../dashboard/dashboard.php">الرئيسية</a></li>
                        <li class="breadcrumb-item"><a href="receipts.php">المقبوضات</a></li>
                        <li class="breadcrumb-item"><a href="../invoices/view_invoice.php?id=<?php echo $invoice_id; ?>"><?php echo htmlspecialchars($invoice['invoice_number']); ?></a></li>
                        <li class="breadcrumb-item active">تسجيل قبض</li>
                    </ol>
                </nav>
            </div>
        </div>
    </div>
    
    <div class="row">
        <div class="col-md-6 mx-auto">
            <div class="form-card role-card card-item">
                <div class="card-item-header">
                    <h5 class="mb-0"><i class="fas fa-receipt text-success ms-2"></i> إيصال قبض</h5>
                    <span class="badge bg-success"><?php echo htmlspecialchars($company_name); ?></span>
                </div>
                <div class="card-item-body">
                    <div class="alert alert-info">
                        <div class="row">
                            <div class="col-md-6">
                                <small class="text-muted">رقم الفاتورة:</small><br>
                                <strong><?php echo htmlspecialchars($invoice['invoice_number']); ?></strong>
                            </div>
                            <div class="col-md-6">
                                <small class="text-muted">المريض:</small><br>
                                <strong><?php echo htmlspecialchars($invoice['first_name'] . ' ' . $invoice['last_name']); ?></strong>
                            </div>
                            <div class="col-md-6 mt-2">
                                <small class="text-muted">إجمالي الفاتورة:</small><br>
                                <strong><?php echo $currency_symbol . ' ' . number_format($invoice['total_amount'], 2); ?></strong>
                            </div>
                            <div class="col-md-6 mt-2">
                                <small class="text-muted">المقبوض سابقاً:</small><br>
                                <strong class="text-success"><?php echo $currency_symbol . ' ' . number_format($invoice['paid_amount'], 2); ?></strong>
                            </div>
                            <div class="col-md-6 mt-2">
                                <small class="text-muted">المتبقي للقبض:</small><br>
                                <strong class="text-danger"><?php echo $currency_symbol . ' ' . number_format($invoice['remaining_amount'], 2); ?></strong>
                            </div>
                        </div>
                    </div>
                    
                    <form method="POST" action="save_receipt.php">
                        <input type="hidden" name="invoice_id" value="<?php echo $invoice_id; ?>">
                        <input type="hidden" name="csrf_token" value="<?php echo generateCSRFToken(); ?>">
                        
                        <div class="mb-3">
                            <label class="form-label required">المبلغ المقبوض</label>
                            <div class="input-group">
                                <span class="input-group-text"><?php echo $currency_symbol; ?></span>
                                <input type="number" name="amount" id="amount" class="form-control" 
                                       step="0.01" min="0.01" max="<?php echo $invoice['remaining_amount']; ?>" 
                                       required onchange="checkFullPayment()">
                            </div>
                            <small class="text-muted">الحد الأقصى: <?php echo $currency_symbol . ' ' . number_format($invoice['remaining_amount'], 2); ?></small>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label required">طريقة السداد</label>
                            <select name="receipt_method" id="receipt_method" class="form-select" required>
                                <option value="">اختر طريقة السداد</option>
                                <option value="CASH">نقدي</option>
                                <option value="BANK_TRANSFER">تحويل بنكي</option>
                                <option value="CREDIT_CARD">بطاقة ائتمان</option>
                                <option value="CHEQUE">شيك</option>
                                <option value="INSURANCE">تأمين</option>
                            </select>
                        </div>
                        
                        <div class="mb-3" id="reference_field" style="display: none;">
                            <label class="form-label">رقم المرجع <span class="text-danger">*</span></label>
                            <input type="text" name="reference_number" id="reference_number" class="form-control" 
                                   placeholder="رقم الشيك / رقم الإذن / رقم التحويل">
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label required">تاريخ القبض</label>
                            <input type="date" name="receipt_date" class="form-control" 
                                   value="<?php echo date('Y-m-d'); ?>" required>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">ملاحظات</label>
                            <textarea name="notes" class="form-control" rows="3" 
                                      placeholder="أي ملاحظات إضافية..."></textarea>
                        </div>
                        
                        <div class="alert alert-warning" id="full_payment_alert" style="display: none;">
                            <i class="fas fa-info-circle me-2"></i>
                            <strong>تنبيه:</strong> سيتم ترحيل الفاتورة كمدفوعة بالكامل بعد تسجيل هذا القبض.
                        </div>
                        
                        <div class="text-center">
                            <button type="submit" class="btn btn-success btn-lg">
                                <i class="fas fa-save me-2"></i> تسجيل القبض
                            </button>
                            <a href="../invoices/view_invoice.php?id=<?php echo $invoice_id; ?>" class="btn btn-secondary btn-lg">
                                <i class="fas fa-times me-2"></i> إلغاء
                            </a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
function checkFullPayment() {
    const amount = parseFloat(document.getElementById('amount').value) || 0;
    const remaining = <?php echo $invoice['remaining_amount']; ?>;
    const alertDiv = document.getElementById('full_payment_alert');
    
    if (Math.abs(amount - remaining) < 0.01 && amount > 0) {
        alertDiv.style.display = 'block';
    } else {
        alertDiv.style.display = 'none';
    }
}

document.getElementById('receipt_method').addEventListener('change', function() {
    const method = this.value;
    const referenceField = document.getElementById('reference_field');
    const referenceInput = document.getElementById('reference_number');
    
    if (method === 'CHEQUE' || method === 'BANK_TRANSFER' || method === 'INSURANCE') {
        referenceField.style.display = 'block';
        referenceInput.required = true;
    } else {
        referenceField.style.display = 'none';
        referenceInput.required = false;
        referenceInput.value = '';
    }
});
</script>

<?php include '../../includes/footer.php'; ?>