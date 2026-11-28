<?php
// pages/receipts/edit_receipt.php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

checkPermission('receipts', 'allow_edit');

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
        SELECT r.*, i.invoice_number, i.total_amount, i.paid_amount, i.remaining_amount, i.status
        FROM receipts r
        LEFT JOIN invoices i ON r.invoice_id = i.id
        WHERE r.id = ? AND r.deleted_at IS NULL
    ");
    $stmt->execute([$receipt_id]);
    $receipt = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$receipt) {
        showMessage('danger', 'الإيصال غير موجود');
        header('Location: receipts.php');
        exit;
    }
    
    if ($receipt['status'] == 'CANCELLED') {
        showMessage('warning', 'لا يمكن تعديل إيصال لفاتورة ملغاة');
        header('Location: receipts.php');
        exit;
    }
    
} catch (PDOException $e) {
    error_log("Error fetching receipt: " . $e->getMessage());
    showMessage('danger', 'حدث خطأ في جلب البيانات');
    header('Location: receipts.php');
    exit;
}

$currency_symbol = getSystemSetting('currency_symbol', 'financial', '$');
$receipt_methods = [
    'CASH' => 'نقدي',
    'BANK_TRANSFER' => 'تحويل بنكي',
    'CREDIT_CARD' => 'بطاقة ائتمان',
    'CHEQUE' => 'شيك',
    'INSURANCE' => 'تأمين'
];

include '../../includes/header.php';
?>

<div class="container-fluid">
    <div class="page-header">
        <div class="row align-items-center">
            <div class="col">
                <h2 class="mb-0">
                    <i class="fas fa-edit me-2"></i> تعديل الإيصال
                </h2>
                <nav aria-label="breadcrumb">
                    <ol class="breadcrumb mb-0 mt-2">
                        <li class="breadcrumb-item"><a href="../dashboard/dashboard.php">الرئيسية</a></li>
                        <li class="breadcrumb-item"><a href="receipts.php">المقبوضات</a></li>
                        <li class="breadcrumb-item"><a href="view_receipt.php?id=<?php echo $receipt_id; ?>">RCP-<?php echo str_pad($receipt_id, 6, '0', STR_PAD_LEFT); ?></a></li>
                        <li class="breadcrumb-item active">تعديل</li>
                    </ol>
                </nav>
            </div>
        </div>
    </div>
    
    <div class="row">
        <div class="col-md-8 mx-auto">
            <div class="form-card role-card card-item">
                <div class="card-item-header">
                    <h5 class="mb-0"><i class="fas fa-edit text-warning ms-2"></i> تعديل بيانات الإيصال</h5>
                </div>
                <div class="card-item-body">
                    <div class="alert alert-info">
                        <i class="fas fa-info-circle me-2"></i>
                        <strong>ملاحظة:</strong> تعديل الإيصال سيؤثر على مبالغ الفاتورة المرتبطة به.
                    </div>
                    
                    <form method="POST" action="update_receipt.php">
                        <input type="hidden" name="receipt_id" value="<?php echo $receipt_id; ?>">
                        <input type="hidden" name="csrf_token" value="<?php echo generateCSRFToken(); ?>">
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">رقم الفاتورة</label>
                                <input type="text" class="form-control" value="<?php echo htmlspecialchars($receipt['invoice_number']); ?>" readonly disabled>
                            </div>
                            
                            <div class="col-md-6 mb-3">
                                <label class="form-label">تاريخ الإيصال الأصلي</label>
                                <input type="text" class="form-control" value="<?php echo date('Y-m-d', strtotime($receipt['receipt_date'])); ?>" readonly disabled>
                            </div>
                            
                            <div class="col-md-6 mb-3">
                                <label class="form-label required">المبلغ</label>
                                <div class="input-group">
                                    <span class="input-group-text"><?php echo $currency_symbol; ?></span>
                                    <input type="number" name="amount" class="form-control" 
                                           step="0.01" min="0.01" 
                                           value="<?php echo $receipt['amount']; ?>" required>
                                </div>
                                <small class="text-muted">المبلغ الأصلي: <?php echo $currency_symbol . ' ' . number_format($receipt['amount'], 2); ?></small>
                            </div>
                            
                            <div class="col-md-6 mb-3">
                                <label class="form-label required">طريقة السداد</label>
                                <select name="receipt_method" class="form-select" required>
                                    <?php foreach ($receipt_methods as $key => $value): ?>
                                    <option value="<?php echo $key; ?>" <?php echo $receipt['receipt_method'] == $key ? 'selected' : ''; ?>>
                                        <?php echo $value; ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            
                            <div class="col-md-6 mb-3">
                                <label class="form-label">رقم المرجع</label>
                                <input type="text" name="reference_number" class="form-control" 
                                       value="<?php echo htmlspecialchars($receipt['reference_number'] ?? ''); ?>">
                            </div>
                            
                            <div class="col-md-6 mb-3">
                                <label class="form-label">تاريخ القبض</label>
                                <input type="date" name="receipt_date" class="form-control" 
                                       value="<?php echo $receipt['receipt_date']; ?>" required>
                            </div>
                            
                            <div class="col-md-12 mb-3">
                                <label class="form-label">ملاحظات</label>
                                <textarea name="notes" class="form-control" rows="3"><?php echo htmlspecialchars($receipt['notes'] ?? ''); ?></textarea>
                            </div>
                        </div>
                        
                        <div class="alert alert-danger" id="warning_alert" style="display: none;">
                            <i class="fas fa-exclamation-triangle me-2"></i>
                            <strong>تنبيه:</strong> تعديل المبلغ قد يؤثر على حالة الفاتورة. يرجى التأكد من صحة البيانات.
                        </div>
                        
                        <div class="text-center mt-4">
                            <button type="submit" class="btn btn-warning btn-lg">
                                <i class="fas fa-save me-2"></i> تحديث الإيصال
                            </button>
                            <a href="view_receipt.php?id=<?php echo $receipt_id; ?>" class="btn btn-secondary btn-lg">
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
document.addEventListener('DOMContentLoaded', function() {
    const amountInput = document.querySelector('input[name="amount"]');
    const originalAmount = <?php echo $receipt['amount']; ?>;
    const warningAlert = document.getElementById('warning_alert');
    
    amountInput.addEventListener('change', function() {
        if (parseFloat(this.value) !== originalAmount) {
            warningAlert.style.display = 'block';
        } else {
            warningAlert.style.display = 'none';
        }
    });
});
</script>

<?php include '../../includes/footer.php'; ?>