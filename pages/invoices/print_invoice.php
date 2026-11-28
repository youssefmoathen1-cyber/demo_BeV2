<?php
// pages/invoices/print_invoice.php - شاشة اختيار نوع الطباعة
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

$invoice_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($invoice_id <= 0) {
    die('معرف الفاتورة غير صالح');
}

// جلب بيانات الفاتورة
try {
    $stmt = $pdo->prepare("SELECT invoice_number, total_amount FROM invoices WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$invoice_id]);
    $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$invoice) {
        die('الفاتورة غير موجودة');
    }
} catch (PDOException $e) {
    die('حدث خطأ في جلب البيانات');
}

include '../../includes/header.php';
?>

<div class="container-fluid">
    <div class="page-header">
        <div class="row align-items-center">
            <div class="col">
                <h2 class="mb-0">
                    <i class="fas fa-print me-2"></i> طباعة الفاتورة
                </h2>
                <nav aria-label="breadcrumb">
                    <ol class="breadcrumb mb-0 mt-2">
                        <li class="breadcrumb-item"><a href="../dashboard/dashboard.php">الرئيسية</a></li>
                        <li class="breadcrumb-item"><a href="invoices.php">الفواتير</a></li>
                        <li class="breadcrumb-item"><a href="view_invoice.php?id=<?php echo $invoice_id; ?>"><?php echo htmlspecialchars($invoice['invoice_number']); ?></a></li>
                        <li class="breadcrumb-item active">طباعة</li>
                    </ol>
                </nav>
            </div>
        </div>
    </div>
    
    <div class="row justify-content-center">
        <div class="col-md-8">
            <div class="card">
                <div class="card-header bg-primary text-white">
                    <h5 class="mb-0"><i class="fas fa-print me-2"></i> اختر نوع الطباعة</h5>
                </div>
                <div class="card-body">
                    <div class="row">
                        <!-- خيار الطباعة A4 -->
                        <div class="col-md-6 mb-3">
                            <div class="card h-100 border-primary">
                                <div class="card-body text-center">
                                    <i class="fas fa-file-alt fa-4x text-primary mb-3"></i>
                                    <h4>طباعة A4</h4>
                                    <p class="text-muted">طباعة فاتورة كاملة على ورق A4<br>
                                    مناسبة للطابعات العادية</p>
                                    <a href="print_invoice_a4.php?id=<?php echo $invoice_id; ?>" class="btn btn-primary" target="_blank">
                                        <i class="fas fa-print me-2"></i> طباعة A4
                                    </a>
                                </div>
                            </div>
                        </div>
                        
                        <!-- خيار طباعة الكاشير -->
                        <div class="col-md-6 mb-3">
                            <div class="card h-100 border-success">
                                <div class="card-body text-center">
                                    <i class="fas fa-receipt fa-4x text-success mb-3"></i>
                                    <h4>طباعة كاشير (POS)</h4>
                                    <p class="text-muted">طباعة فاتورة مختصرة على ورق حراري<br>
                                    مناسبة لطابعات الكاشير 58mm أو 80mm</p>
                                    <a href="print_invoice_pos.php?id=<?php echo $invoice_id; ?>" class="btn btn-success" target="_blank">
                                        <i class="fas fa-print me-2"></i> طباعة كاشير
                                    </a>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <hr>
                    
                    <div class="alert alert-info">
                        <i class="fas fa-info-circle me-2"></i>
                        <strong>ملاحظة:</strong> يمكنك تغيير إعدادات الطباعة من خلال قائمة "ملف" ← "إعدادات الطباعة" في المتصفح.
                        للطباعة على طابعة كاشير، يفضل استخدام متصفح Chrome مع ضبط هوامش الصفحة على "بدون هوامش".
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include '../../includes/footer.php'; ?>