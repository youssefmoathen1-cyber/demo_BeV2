<?php
// pages/invoices/print_settings.php - إعدادات الطباعة
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

checkPermission('settings', 'manage');

// حفظ الإعدادات
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $default_printer_type = $_POST['default_printer_type'] ?? 'a4';
    $pos_paper_size = $_POST['pos_paper_size'] ?? '80';
    $print_copies = (int)($_POST['print_copies'] ?? 1);
    $show_watermark = isset($_POST['show_watermark']) ? 1 : 0;
    
    // حفظ في session أو قاعدة بيانات
    $_SESSION['print_settings'] = [
        'default_printer_type' => $default_printer_type,
        'pos_paper_size' => $pos_paper_size,
        'print_copies' => $print_copies,
        'show_watermark' => $show_watermark
    ];
    
    showMessage('success', 'تم حفظ إعدادات الطباعة بنجاح');
    header('Location: print_settings.php');
    exit;
}

// جلب الإعدادات الحالية
$settings = $_SESSION['print_settings'] ?? [
    'default_printer_type' => 'a4',
    'pos_paper_size' => '80',
    'print_copies' => 1,
    'show_watermark' => 0
];

include '../../includes/header.php';
?>

<div class="container-fluid">
    <div class="page-header">
        <h2 class="mb-0"><i class="fas fa-print me-2"></i> إعدادات الطباعة</h2>
    </div>
    
    <div class="row">
        <div class="col-md-6">
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0">إعدادات الطابعة</h5>
                </div>
                <div class="card-body">
                    <form method="POST">
                        <div class="mb-3">
                            <label class="form-label">نوع الطابعة الافتراضي</label>
                            <select name="default_printer_type" class="form-select">
                                <option value="a4" <?php echo $settings['default_printer_type'] == 'a4' ? 'selected' : ''; ?>>طابعة عادية (A4)</option>
                                <option value="pos" <?php echo $settings['default_printer_type'] == 'pos' ? 'selected' : ''; ?>>طابعة كاشير (POS)</option>
                            </select>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">حجم ورق الكاشير</label>
                            <select name="pos_paper_size" class="form-select">
                                <option value="58" <?php echo $settings['pos_paper_size'] == '58' ? 'selected' : ''; ?>>58 مم</option>
                                <option value="80" <?php echo $settings['pos_paper_size'] == '80' ? 'selected' : ''; ?>>80 مم</option>
                            </select>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">عدد النسخ الافتراضي</label>
                            <input type="number" name="print_copies" class="form-control" min="1" max="5" value="<?php echo $settings['print_copies']; ?>">
                        </div>
                        
                        <div class="mb-3 form-check">
                            <input type="checkbox" name="show_watermark" class="form-check-input" id="show_watermark" <?php echo $settings['show_watermark'] ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="show_watermark">إظهار علامة مائية على الفواتير المدفوعة</label>
                        </div>
                        
                        <button type="submit" class="btn btn-primary">حفظ الإعدادات</button>
                    </form>
                </div>
            </div>
        </div>
        
        <div class="col-md-6">
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0">تعليمات الطباعة</h5>
                </div>
                <div class="card-body">
                    <h6>للطباعة على طابعة A4:</h6>
                    <ul>
                        <li>استخدم خيار "طباعة A4" من قائمة الطباعة</li>
                        <li>اضبط هوامش الصفحة على "افتراضي"</li>
                    </ul>
                    
                    <h6>للطباعة على طابعة كاشير:</h6>
                    <ul>
                        <li>استخدم خيار "طباعة كاشير" من قائمة الطباعة</li>
                        <li>في إعدادات الطباعة، اختر "بدون هوامش" (Margins: None)</li>
                        <li>اختر حجم الورق المناسب (58mm أو 80mm)</li>
                        <li>يفضل استخدام متصفح Chrome للحصول على أفضل النتائج</li>
                    </ul>
                    
                    <div class="alert alert-info mt-3">
                        <i class="fas fa-info-circle me-2"></i>
                        <strong>ملاحظة:</strong> تأكد من تثبيت تعريف الطابعة الحرارية بشكل صحيح على جهازك.
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php include '../../includes/footer.php'; ?>