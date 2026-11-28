<?php
/**
 * صفحة عرض تفاصيل الإيصال - ClinicFlow System
 * الإصدار: 2.0.0
 */

if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

//checkPermission('Receivables', 'allow_view');
canView('receivables');

$receipt_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($receipt_id <= 0) {
    showMessage('danger', 'معرف الإيصال غير صحيح.', 'receivables.php');
    exit;
}

// جلب بيانات الإيصال مع جميع المعلومات المرتبطة
$receipt = null;
$invoice = null;
$patient = null;
$created_by_user = null;

try {
    $stmt = $pdo->prepare("
        SELECT 
            r.*,
            i.invoice_number, i.total_amount, i.paid_amount as invoice_paid, 
            i.remaining_amount as invoice_remaining, i.currency as invoice_currency,
            i.status as invoice_status, i.invoice_date, i.due_date, i.notes as invoice_notes,
            p.id as patient_id, p.first_name, p.father_name, p.last_name, 
            p.patient_number, p.phone, p.mobile, p.email, p.address,
            pm.method_name_ar, pm.method_code, pm.method_icon, pm.method_color,
            u.full_name as created_by_name, pu.full_name as printed_by_name
        FROM receivables r
        LEFT JOIN invoices i ON r.invoice_id = i.id
        LEFT JOIN patients p ON r.patient_id = p.id
        LEFT JOIN payment_methods pm ON r.method_id = pm.id
        LEFT JOIN users u ON r.created_by = u.id
        LEFT JOIN users pu ON r.printed_by = pu.id
        WHERE r.id = ?
    ");
    $stmt->execute([$receipt_id]);
    $receipt = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$receipt) {
        showMessage('danger', 'الإيصال غير موجود أو تم حذفه.', 'receivables.php');
        exit;
    }
    
    // تقييد الصلاحية: غير المدير/المحاسب لا يرى إلا مقبوضاته
    // (أنشأها هو، أو تخص زيارةً هو طبيبها)
    if (!isAdminOrAccountant()) {
        $uid = (int)($_SESSION['user_id'] ?? 0);
        $eid = isset($_SESSION['employee_id']) ? (int)$_SESSION['employee_id'] : 0;
        $belongs = ($uid > 0 && (int)$receipt['created_by'] === $uid);
        if (!$belongs && $eid > 0 && !empty($receipt['invoice_id'])) {
            $chk = $pdo->prepare("
                SELECT 1 FROM invoices inv
                LEFT JOIN patient_visits pv ON inv.visit_id = pv.id
                WHERE inv.id = ? AND pv.doctor_id = ? LIMIT 1
            ");
            $chk->execute([(int)$receipt['invoice_id'], $eid]);
            $belongs = (bool)$chk->fetchColumn();
        }
        if (!$belongs) {
            showMessage('danger', 'غير مصرّح لك بعرض هذا الإيصال.', 'receivables.php');
            exit;
        }
    }
    
    // جلب المستخدم الذي قام بالتعديل الأخير
    if ($receipt['updated_by']) {
        $stmt = $pdo->prepare("SELECT full_name FROM users WHERE id = ?");
        $stmt->execute([$receipt['updated_by']]);
        $updated_by = $stmt->fetch(PDO::FETCH_ASSOC);
        $receipt['updated_by_name'] = $updated_by['full_name'] ?? 'غير معروف';
    }
    
} catch (PDOException $e) {
    error_log("Error fetching receipt: " . $e->getMessage());
    showMessage('danger', 'حدث خطأ في جلب بيانات الإيصال.', 'receivables.php');
    exit;
}

// سجل التدقيق الكامل للسند (الإنشاء + التعديلات + الطباعة)
$audit_trail = receiptAuditTrail($pdo, $receipt_id);

// حساب سعر الصرف إذا كان مفقوداً
if ($receipt['exchange_rate'] <= 0 && $receipt['amount_paid'] > 0 && $receipt['amount_in_usd'] > 0) {
    $receipt['exchange_rate'] = $receipt['amount_paid'] / $receipt['amount_in_usd'];
}

// جلب جميع الإيصالات الأخرى لنفس الفاتورة (إن وجدت)
$other_receipts = [];
if ($receipt['invoice_id']) {
    try {
        $stmt = $pdo->prepare("
            SELECT r.id, r.receipt_number, r.amount_paid, r.paid_currency, r.amount_in_usd, 
                   r.payment_date, r.method_id, r.status, r.transaction_type, pm.method_name_ar
            FROM receivables r
            LEFT JOIN payment_methods pm ON r.method_id = pm.id
            WHERE r.invoice_id = ? AND r.id != ? AND r.deleted_at IS NULL
            ORDER BY r.payment_date DESC
        ");
        $stmt->execute([$receipt['invoice_id'], $receipt_id]);
        $other_receipts = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error fetching other receipts: " . $e->getMessage());
    }
}

$clinic_info = getClinicInfo($pdo);
$currency_symbol = getSystemSetting('currency_symbol', 'financial', '$');
$default_currency = getSystemSetting('default_currency', 'financial', 'USD');

// عرض رسالة نجاح إذا تم التوجيه من add.php أو edit.php
$show_success = isset($_GET['success']) ? true : false;

include '../../includes/header.php';
?>

<style>
    .details-container { max-width: 1200px; margin: 0 auto; }
    .details-card {
        background: var(--card-bg);
        border-radius: var(--radius);
        box-shadow: var(--shadow);
        overflow: hidden;
        transition: var(--transition);
        margin-bottom: 1.5rem;
    }
    .details-card:hover { box-shadow: var(--shadow-lg); }
    .card-item-header {
        background: linear-gradient(135deg, var(--light) 0%, var(--card-bg) 100%);
        padding: 1rem 1.5rem;
        border-bottom: 2px solid var(--border);
        display: flex;
        justify-content: space-between;
        align-items: center;
        flex-wrap: wrap;
        gap: 0.75rem;
    }
    .card-item-header h6 {
        margin: 0; font-weight: 700; color: var(--dark);
        display: flex; align-items: center; gap: 0.5rem;
    }
    .card-item-body { padding: 1.5rem; }
    .status-badge {
        display: inline-flex;
        align-items: center;
        gap: 0.35rem;
        padding: 0.35rem 1rem;
        border-radius: 30px;
        font-size: 0.7rem;
        font-weight: 600;
    }
    .status-completed { background: rgba(22,163,74,0.12); color: var(--success); }
    .status-pending { background: rgba(245,158,11,0.12); color: var(--warning); }
    .status-cancelled { background: rgba(220,38,38,0.12); color: var(--danger); }
    .status-refunded { background: rgba(14,165,233,0.12); color: var(--info); }
    .invoice-status-paid { background: rgba(22,163,74,0.12); color: var(--success); padding: 0.2rem 0.6rem; border-radius: 20px; font-size: 0.65rem; font-weight: 600; }
    .invoice-status-partial { background: rgba(245,158,11,0.12); color: var(--warning); }
    .invoice-status-issued { background: rgba(14,165,233,0.12); color: var(--info); }
    .invoice-status-overdue { background: rgba(220,38,38,0.12); color: var(--danger); }
    .info-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
        gap: 1rem;
    }
    .info-item {
        padding: 0.75rem;
        background: var(--light);
        border-radius: var(--radius-sm);
        transition: var(--transition);
    }
    .info-item:hover { background: var(--hover-bg); transform: translateX(-3px); }
    .info-label {
        font-size: 0.65rem; font-weight: 600; color: var(--secondary);
        text-transform: uppercase; letter-spacing: 0.5px;
        margin-bottom: 0.25rem; display: flex; align-items: center; gap: 0.35rem;
    }
    .info-value { font-size: 0.95rem; font-weight: 600; color: var(--dark); word-break: break-word; }
    .info-value-amount { font-size: 1.2rem; font-weight: 800; color: var(--primary); }
    .table-custom { width: 100%; border-collapse: collapse; }
    .table-custom th, .table-custom td {
        padding: 0.75rem; text-align: right;
        border-bottom: 1px solid var(--border);
    }
    .table-custom th {
        background: var(--light); font-weight: 700;
        font-size: 0.75rem; color: var(--secondary);
    }
    .action-buttons { display: flex; gap: 0.75rem; flex-wrap: wrap; }
    .btn-action {
        padding: 0.5rem 1rem; border-radius: 10px;
        font-size: 0.75rem; font-weight: 600;
        display: inline-flex; align-items: center; gap: 0.5rem;
        transition: var(--transition); cursor: pointer;
        background: var(--card-bg); border: 1px solid var(--border);
        color: var(--text-muted); text-decoration: none;
    }
    .btn-action:hover { transform: translateY(-2px); text-decoration: none; }
    .method-badge {
        display: inline-flex; align-items: center; gap: 0.4rem;
        padding: 0.3rem 0.8rem; border-radius: 25px;
        font-size: 0.7rem; font-weight: 500;
    }
    .exchange-rate-box {
        background: var(--primary-light);
        border-radius: var(--radius-sm);
        padding: 0.75rem 1rem; text-align: center;
    }
    .exchange-rate-box .rate-value { font-size: 1.1rem; font-weight: 800; color: var(--primary); }
    .alert-success-custom {
        background: rgba(22,163,74,0.12); color: var(--success);
        border-right: 4px solid var(--success);
        padding: 0.75rem 1rem; border-radius: var(--radius-sm);
        margin-bottom: 1rem; display: flex; align-items: center; gap: 0.5rem;
    }
    @media (max-width: 768px) {
        .card-item-body { padding: 1rem; }
        .info-grid { grid-template-columns: 1fr; }
        .card-item-header { flex-direction: column; text-align: center; }
    }
    @media print {
        .action-buttons, .btn-back, .page-header-mini { display: none !important; }
        .details-card { box-shadow: none; border: 1px solid var(--border-color); break-inside: avoid; }
    }
</style>

<div class="container-fluid py-3">
    <div class="details-container">
        <!-- رأس الصفحة -->
        <div class="page-header-mini no-print">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div>
                    <h5><i class="bi bi-receipt me-2"></i> تفاصيل الإيصال</h5>
                    <p>رقم الإيصال: <?php echo htmlspecialchars($receipt['receipt_number']); ?></p>
                </div>
                <div>
                    <a href="receivables.php" class="btn btn-back btn-action">
                        <i class="bi bi-arrow-right"></i> العودة إلى القائمة
                    </a>
                </div>
            </div>
        </div>
        
        <!-- رسالة النجاح -->
        <?php if ($show_success): ?>
        <div class="alert-success-custom no-print">
            <i class="bi bi-check-circle-fill fs-5"></i>
            <span>تمت العملية بنجاح!</span>
        </div>
        <?php endif; ?>
        
        <!-- البطاقة الرئيسية - معلومات الإيصال -->
        <div class="details-card card-item">
            <div class="card-item-header">
                <h6><i class="bi bi-cash-stack"></i> معلومات الإيصال</h6>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <div class="status-badge <?php 
                        echo $receipt['status'] == 'COMPLETED' ? 'status-completed' : 
                             ($receipt['status'] == 'PENDING' ? 'status-pending' : 
                             ($receipt['status'] == 'CANCELLED' ? 'status-cancelled' : 'status-refunded'));
                    ?>">
                        <i class="bi <?php 
                            echo $receipt['status'] == 'COMPLETED' ? 'bi-check-circle-fill' : 
                                 ($receipt['status'] == 'PENDING' ? 'bi-clock-history' : 
                                 ($receipt['status'] == 'CANCELLED' ? 'bi-x-circle-fill' : 'bi-arrow-repeat'));
                        ?>"></i>
                        <?php 
                            echo $receipt['status'] == 'COMPLETED' ? 'مكتمل' : 
                                 ($receipt['status'] == 'PENDING' ? 'قيد الانتظار' : 
                                 ($receipt['status'] == 'CANCELLED' ? 'ملغي' : 
                                       ($receipt['transaction_type'] == 'EXCHANGE_OUT' ? 'مرتجع' : 
                                  ($receipt['transaction_type'] == 'ADVANCE' ? 'دفعة تحت الحساب' : 'مسترد'))));
                        ?>
                    </div>
                    <?php if (($receipt['transaction_type'] ?? 'PAYMENT') === 'EXCHANGE_OUT'): ?>
                    <span class="status-badge status-refunded">
                        <i class="bi bi-arrow-return-left"></i> نوع: مرتجع
                    </span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="card-item-body">
                <div class="info-grid">
                    <div class="info-item">
                        <div class="info-label"><i class="bi bi-hash"></i> رقم الإيصال</div>
                        <div class="info-value"><?php echo htmlspecialchars($receipt['receipt_number']); ?></div>
                    </div>
                    <?php if (in_array(($receipt['transaction_type'] ?? 'PAYMENT'), ['ADVANCE', 'ExADV'], true) && !empty($receipt['advance_number']) && $receipt['advance_number'] !== $receipt['receipt_number']): ?>
                    <div class="info-item">
                        <div class="info-label"><i class="bi bi-gem"></i> رقم قبضة</div>
                        <div class="info-value"><?php echo htmlspecialchars($receipt['advance_number']); ?></div>
                    </div>
                    <?php endif; ?>
                    <div class="info-item">
                        <div class="info-label"><i class="bi bi-calendar3"></i> تاريخ قبض</div>
                        <div class="info-value"><?php echo date('Y/m/d', strtotime($receipt['payment_date'])); ?></div>
                    </div>
                    <div class="info-item">
                        <div class="info-label"><i class="bi bi-cash"></i> المبلغ المدفوع</div>
                        <div class="info-value info-value-amount">
                            <?php echo number_format($receipt['amount_paid'], 2); ?> 
                            <span style="font-size: 0.8rem;"><?php echo htmlspecialchars($receipt['paid_currency']); ?></span>
                        </div>
                    </div>
                    <div class="info-item">
                        <div class="info-label"><i class="bi bi-currency-dollar"></i> المعادل بالدولار</div>
                        <div class="info-value info-value-amount">
                            <?php echo number_format($receipt['amount_in_usd'], 2); ?> USD
                        </div>
                    </div>
                    <div class="info-item">
                        <div class="info-label"><i class="bi bi-credit-card"></i> طريقة قبض</div>
                        <div class="info-value">
                            <span class="method-badge" style="background: <?php echo htmlspecialchars($receipt['method_color'] ?? '#28a745'); ?>15; color: <?php echo htmlspecialchars($receipt['method_color'] ?? '#28a745'); ?>;">
                                <i class="<?php echo htmlspecialchars($receipt['method_icon'] ?? 'bi-cash'); ?>"></i>
                                <?php echo htmlspecialchars($receipt['method_name_ar'] ?? 'نقدي'); ?>
                            </span>
                        </div>
                    </div>
                    <div class="info-item">
                        <div class="info-label"><i class="bi bi-check-circle"></i> حالة السداد</div>
                        <div class="info-value">
                            <?php if ($receipt['is_fully_paid']): ?>
                                <span class="status-completed" style="display: inline-flex; align-items: center; gap: 0.25rem; padding: 0.2rem 0.6rem;">
                                    <i class="bi bi-check-circle-fill"></i> مدفوع بالكامل
                                </span>
                            <?php else: ?>
                                <span class="status-pending" style="display: inline-flex; align-items: center; gap: 0.25rem; padding: 0.2rem 0.6rem;">
                                    <i class="bi bi-clock-history"></i> مدفوع جزئياً
                                </span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="info-item">
                        <div class="info-label"><i class="bi bi-arrow-left-right"></i> نوع المعاملة</div>
                        <div class="info-value">
                            <?php if (($receipt['transaction_type'] ?? 'PAYMENT') === 'EXCHANGE_OUT'): ?>
                                <span class="status-refunded" style="display: inline-flex; align-items: center; gap: 0.25rem; padding: 0.2rem 0.6rem; border-radius: 20px;">
                                    <i class="bi bi-arrow-return-left"></i> صرف
                                </span>
                            <?php elseif (($receipt['transaction_type'] ?? 'PAYMENT') === 'ADVANCE'): ?>
                                <span class="status-info" style="display: inline-flex; align-items: center; gap: 0.25rem; padding: 0.2rem 0.6rem; border-radius: 20px;">
                                    <i class="bi bi-gem"></i> دفعة تحت الحساب
                                </span>
                            <?php elseif (($receipt['transaction_type'] ?? 'PAYMENT') === 'ExADV'): ?>
                                <span class="status-info" style="display: inline-flex; align-items: center; gap: 0.25rem; padding: 0.2rem 0.6rem; border-radius: 20px;">
                                    <i class="bi bi-arrow-down-right-circle"></i> توزيع دفعة
                                </span>
                            <?php else: ?>
                                <span class="status-completed" style="display: inline-flex; align-items: center; gap: 0.25rem; padding: 0.2rem 0.6rem; border-radius: 20px;">
                                    <i class="bi bi-receipt"></i> قبض
                                </span>
                            <?php endif; ?>
                            <?php if (($receipt['transaction_type'] ?? 'PAYMENT') === 'EXCHANGE_OUT' && !empty($receipt['target_currency'])): ?>
                            <div class="info-item" style="background: #fff3cd;">
                                <div class="info-label"><i class="bi bi-arrow-left-right text-warning"></i> العملة المستهدفة</div>
                                <div class="info-value"><?php echo htmlspecialchars($receipt['target_currency']); ?></div>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
            
            <!-- سعر الصرف -->
                <?php if ($receipt['exchange_rate'] > 0): ?>
                <div class="exchange-rate-box mt-3">
                    <i class="bi bi-calculator-fill me-1"></i>
                    سعر الصرف المستخدم: 
                    <span class="rate-value">
                        1 <?php echo htmlspecialchars($receipt['paid_currency']); ?> = 
                        <?php echo number_format($receipt['exchange_rate'], $receipt['paid_currency'] == 'SYP' ? 2 : 4); ?> USD
                    </span>
                </div>
                <?php endif; ?>
                
                <!-- الملاحظات إن وجدت -->
                <?php if (!empty($receipt['notes'])): ?>
                <div class="info-item mt-3" style="background: var(--light);">
                    <div class="info-label"><i class="bi bi-chat-text"></i> ملاحظات</div>
                    <div class="info-value"><?php echo nl2br(htmlspecialchars($receipt['notes'])); ?></div>
                </div>
                <?php endif; ?>
            </div>
        </div>
        
        <!-- معلومات المريض -->
        <div class="details-card card-item">
            <div class="card-item-header">
                <h6><i class="bi bi-person-circle"></i> معلومات المريض</h6>
            </div>
            <div class="card-item-body">
                <div class="info-grid">
                    <div class="info-item">
                        <div class="info-label"><i class="bi bi-person-badge"></i> الاسم الكامل</div>
                        <div class="info-value">
                            <?php 
                            $full_name = trim(($receipt['first_name'] ?? '') . ' ' . ($receipt['father_name'] ?? '') . ' ' . ($receipt['last_name'] ?? ''));
                            echo !empty($full_name) ? htmlspecialchars($full_name) : '—';
                            ?>
                        </div>
                    </div>
                    <div class="info-item">
                        <div class="info-label"><i class="bi bi-folder"></i> رقم الملف</div>
                        <div class="info-value"><?php echo htmlspecialchars($receipt['patient_number'] ?? '—'); ?></div>
                    </div>
                    <div class="info-item">
                        <div class="info-label"><i class="bi bi-telephone"></i> رقم الهاتف</div>
                        <div class="info-value"><?php echo htmlspecialchars($receipt['phone'] ?? $receipt['mobile'] ?? '—'); ?></div>
                    </div>
                    <div class="info-item">
                        <div class="info-label"><i class="bi bi-envelope"></i> البريد الإلكتروني</div>
                        <div class="info-value"><?php echo htmlspecialchars($receipt['email'] ?? '—'); ?></div>
                    </div>
                </div>
            </div>
        </div>
        
        <!-- معلومات الفاتورة المرتبطة -->
        <?php if ($receipt['invoice_id']): ?>
        <div class="details-card card-item">
            <div class="card-item-header">
                <h6><i class="bi bi-receipt"></i> معلومات الفاتورة المرتبطة</h6>
                <div class="invoice-status-badge">
                    <span class="invoice-status-<?php echo strtolower($receipt['invoice_status'] ?? 'issued'); ?> status-badge">
                        <?php 
                            echo $receipt['invoice_status'] == 'PAID' ? 'مدفوعة بالكامل' : 
                                 ($receipt['invoice_status'] == 'PARTIAL' ? 'مدفوعة جزئياً' : 
                                 ($receipt['invoice_status'] == 'ISSUED' ? 'صادرة' : 
                                 ($receipt['invoice_status'] == 'OVERDUE' ? 'متأخرة' : 'مسودة')));
                        ?>
                    </span>
                </div>
            </div>
            <div class="card-item-body">
                <div class="info-grid">
                    <div class="info-item">
                        <div class="info-label"><i class="bi bi-hash"></i> رقم الفاتورة</div>
                        <div class="info-value">
                            <a href="../invoices/view_invoice.php?id=<?php echo $receipt['invoice_id']; ?>" style="color: var(--primary); text-decoration: none;">
                                <?php echo htmlspecialchars($receipt['invoice_number']); ?>
                                <i class="bi bi-box-arrow-up-right ms-1" style="font-size: 0.7rem;"></i>
                            </a>
                        </div>
                    </div>
                    <div class="info-item">
                        <div class="info-label"><i class="bi bi-calendar"></i> تاريخ الفاتورة</div>
                        <div class="info-value"><?php echo date('Y/m/d', strtotime($receipt['invoice_date'])); ?></div>
                    </div>
                    <div class="info-item">
                        <div class="info-label"><i class="bi bi-cash-stack"></i> إجمالي الفاتورة</div>
                        <div class="info-value">
                            <?php echo number_format($receipt['total_amount'], 2); ?> 
                            <?php echo htmlspecialchars($receipt['invoice_currency'] ?? 'USD'); ?>
                        </div>
                    </div>
                    <div class="info-item">
                        <div class="info-label"><i class="bi bi-currency-dollar"></i> المبلغ المدفوع</div>
                        <div class="info-value text-success">
                            <?php echo number_format($receipt['invoice_paid'], 2); ?> USD
                        </div>
                    </div>
                    <div class="info-item">
                        <div class="info-label"><i class="bi bi-pie-chart"></i> المبلغ المتبقي</div>
                        <div class="info-value text-danger">
                            <?php echo number_format($receipt['invoice_remaining'], 2); ?> USD
                        </div>
                    </div>
                    <?php if ($receipt['due_date']): ?>
                    <div class="info-item">
                        <div class="info-label"><i class="bi bi-calendar-exclamation"></i> تاريخ الاستحقاق</div>
                        <div class="info-value"><?php echo date('Y/m/d', strtotime($receipt['due_date'])); ?></div>
                    </div>
                    <?php endif; ?>
                </div>
                
                <!-- ملاحظات الفاتورة إن وجدت -->
                <?php if (!empty($receipt['invoice_notes'])): ?>
                <div class="info-item mt-3" style="background: var(--light);">
                    <div class="info-label"><i class="bi bi-chat-text"></i> ملاحظات الفاتورة</div>
                    <div class="info-value"><?php echo nl2br(htmlspecialchars($receipt['invoice_notes'])); ?></div>
                </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
        
        <!-- الإيصالات الأخرى لنفس الفاتورة -->
        <?php if (!empty($other_receipts)): ?>
        <div class="details-card card-item">
            <div class="card-item-header">
                <h6><i class="bi bi-list-ul"></i> الإيصالات الأخرى لهذه الفاتورة</h6>
                <span class="text-muted small"><?php echo count($other_receipts); ?> إيصال</span>
            </div>
            <div class="card-item-body p-0">
                <div class="table-responsive">
                    <table class="table-custom">
                        <thead>
                            <tr>
                                <th>رقم الإيصال</th>
                                <th>تاريخ قبض</th>
                                <th>المبلغ</th>
                                <th>طريقة قبض</th>
                                <th>الحالة</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($other_receipts as $or): ?>
                            <tr>
                                <td><?php echo htmlspecialchars($or['receipt_number']); ?></td>
                                <td><?php echo date('Y/m/d', strtotime($or['payment_date'])); ?></td>
                                <td>
                                    <?php echo number_format($or['amount_paid'], 2); ?> 
                                    <?php echo htmlspecialchars($or['paid_currency']); ?>
                                    <small class="text-muted d-block">≈ <?php echo number_format($or['amount_in_usd'], 2); ?> USD</small>
                                </td>
                                <td><?php echo htmlspecialchars($or['method_name_ar'] ?? 'نقدي'); ?></td>
                                <td>
                                    <?php if (($or['transaction_type'] ?? 'PAYMENT') === 'EXCHANGE_OUT'): ?>
                                    <span class="status-badge status-refunded">
                                        <i class="bi bi-arrow-return-left"></i> مرتجع
                                    </span>
                                    <?php else: ?>
                                    <span class="status-badge <?php echo $or['status'] == 'COMPLETED' ? 'status-completed' : 'status-pending'; ?>">
                                        <?php echo $or['status'] == 'COMPLETED' ? 'مكتمل' : 'قيد الانتظار'; ?>
                                    </span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <a href="view.php?id=<?php echo $or['id']; ?>" class="btn-action" style="padding: 0.25rem 0.5rem;">
                                        <i class="bi bi-eye"></i>
                                    </a>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <?php endif; ?>
        
        <!-- معلومات الإنشاء والتحديث والطباعة -->
        <div class="details-card card-item">
            <div class="card-item-header">
                <h6><i class="bi bi-info-circle"></i> معلومات النظام والتدقيق</h6>
                <?php if (!empty($receipt['printed_at'])): ?>
                    <span class="status-badge status-completed"><i class="bi bi-printer"></i> مطبوع</span>
                <?php endif; ?>
            </div>
            <div class="card-item-body">
                <div class="info-grid">
                    <div class="info-item">
                        <div class="info-label"><i class="bi bi-person"></i> تم الإنشاء بواسطة</div>
                        <div class="info-value"><?php echo htmlspecialchars($receipt['created_by_name'] ?? '—'); ?></div>
                    </div>
                    <div class="info-item">
                        <div class="info-label"><i class="bi bi-clock"></i> تاريخ ووقت الإنشاء</div>
                        <div class="info-value"><?php echo date('Y/m/d H:i:s', strtotime($receipt['created_at'])); ?></div>
                    </div>
                    <?php if ($receipt['updated_by']): ?>
                    <div class="info-item">
                        <div class="info-label"><i class="bi bi-pencil-square"></i> آخر تعديل بواسطة</div>
                        <div class="info-value"><?php echo htmlspecialchars($receipt['updated_by_name'] ?? '—'); ?></div>
                    </div>
                    <div class="info-item">
                        <div class="info-label"><i class="bi bi-clock-history"></i> تاريخ آخر تعديل</div>
                        <div class="info-value"><?php echo date('Y/m/d H:i:s', strtotime($receipt['updated_at'])); ?></div>
                    </div>
                    <?php endif; ?>
                    <?php if (!empty($receipt['printed_at'])): ?>
                    <div class="info-item">
                        <div class="info-label"><i class="bi bi-printer"></i> وقت الطباعة</div>
                        <div class="info-value"><?php echo date('Y/m/d H:i:s', strtotime($receipt['printed_at'])); ?></div>
                    </div>
                    <div class="info-item">
                        <div class="info-label"><i class="bi bi-person-check"></i> تمت الطباعة بواسطة</div>
                        <div class="info-value"><?php echo htmlspecialchars($receipt['printed_by_name'] ?? '—'); ?></div>
                    </div>
                    <?php endif; ?>
                </div>
                <?php if (receiptLockedByPrint($receipt)): ?>
                <div class="alert alert-warning mt-3 mb-0 small">
                    <i class="bi bi-lock-fill me-1"></i> السند مطبوع ومغلق للتعديل — مدير النظام فقط يمكنه تعديله، وكل تعديل يُسجَّل في سجل التدقيق.
                </div>
                <?php endif; ?>
            </div>
        </div>

        <!-- سجل التدقيق -->
        <?php if (!empty($audit_trail)): ?>
        <div class="details-card card-item">
            <div class="card-item-header">
                <h6><i class="bi bi-clock-history"></i> سجل التدقيق</h6>
                <span class="text-muted small"><?php echo count($audit_trail); ?> حدث</span>
            </div>
            <div class="card-item-body p-0">
                <div class="table-responsive">
                    <table class="table-custom">
                        <thead>
                            <tr><th>التاريخ والوقت</th><th>الإجراء</th><th>بواسطة</th><th>التفاصيل</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($audit_trail as $ev): ?>
                            <tr>
                                <td><?php echo htmlspecialchars(date('Y/m/d H:i:s', strtotime($ev['at']))); ?></td>
                                <td><span class="status-badge status-completed"><?php echo htmlspecialchars($ev['action_label']); ?></span></td>
                                <td><?php echo htmlspecialchars($ev['by']); ?></td>
                                <td>
                                    <?php if (empty($ev['changes'])): ?>
                                        <span class="text-muted">—</span>
                                    <?php else: ?>
                                        <?php foreach ($ev['changes'] as $ch): ?>
                                        <div class="small mb-1">
                                            <strong><?php echo htmlspecialchars($ch['label']); ?>:</strong>
                                            <span class="text-danger"><?php echo htmlspecialchars((string)($ch['old'] ?? '—')); ?></span>
                                            <i class="bi bi-arrow-left mx-1"></i>
                                            <span class="text-success"><?php echo htmlspecialchars((string)($ch['new'] ?? '—')); ?></span>
                                        </div>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        <?php endif; ?>
        
        <!-- أزرار الإجراءات -->
        <div class="action-buttons no-print" style="margin-top: 1rem; justify-content: center;">
            <?php if (canPrint('Receivables')): ?>
                <a href="print.php?id=<?php echo $receipt_id; ?>" target="_blank" class="btn-action btn-print">
                    <i class="bi bi-printer"></i> طباعة
                </a>
            <?php endif; ?>
            <?php if (canEdit('receivables') && !receiptLockedByPrint($receipt)): ?>
            <a href="edit.php?id=<?php echo $receipt_id; ?>" class="btn-action btn-edit">
                <i class="bi bi-pencil"></i> تعديل
            </a>
            <?php endif; ?>
            <?php if (canDelete('receivables')): ?>
            <button onclick="deleteReceipt(<?php echo $receipt_id; ?>, '<?php echo addslashes($receipt['receipt_number']); ?>')" class="btn-action btn-delete">
                <i class="bi bi-trash"></i> حذف
            </button>
            <?php endif; ?>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<script>
const CSRF_TOKEN = '<?php echo generateCSRFToken(); ?>';
function deleteReceipt(id, receiptNumber) {
    Swal.fire({
        title: 'هل أنت متأكد؟',
        text: `هل تريد حذف الإيصال ${receiptNumber}؟ لا يمكن التراجع عن هذا الإجراء.`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#dc3545',
        cancelButtonColor: '#6c757d',
        confirmButtonText: 'نعم، احذف',
        cancelButtonText: 'إلغاء'
    }).then((result) => {
        if (result.isConfirmed) {
            showLoading(true);
            
            fetch('delete.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: 'id=' + id + '&csrf_token=' + encodeURIComponent(CSRF_TOKEN)
            })
            .then(response => response.json())
            .then(data => {
                showLoading(false);
                if (data.success) {
                    Swal.fire({
                        icon: 'success',
                        title: 'تم الحذف',
                        text: 'تم حذف الإيصال بنجاح',
                        confirmButtonColor: '#28a745'
                    }).then(() => {
                        window.location.href = 'receivables.php';
                    });
                } else {
                    Swal.fire({
                        icon: 'error',
                        title: 'خطأ',
                        text: data.message || 'حدث خطأ في حذف الإيصال',
                        confirmButtonColor: '#28a745'
                    });
                }
            })
            .catch(error => {
                showLoading(false);
                Swal.fire({
                    icon: 'error',
                    title: 'خطأ',
                    text: 'حدث خطأ في الاتصال بالخادم',
                    confirmButtonColor: '#28a745'
                });
                console.error('Error:', error);
            });
        }
    });
}

function showLoading(show) {
    if (show) {
        Swal.fire({
            title: 'جاري المعالجة...',
            allowOutsideClick: false,
            didOpen: () => {
                Swal.showLoading();
            }
        });
    } else {
        Swal.close();
    }
}
</script>

<?php include '../../includes/footer.php'; ?>
</body>
</html>