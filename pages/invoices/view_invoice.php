<?php
/**
 * view_invoice.php
 * صفحة عرض تفاصيل الفاتورة
 * 
 * @package ClinicFlow
 * @subpackage Invoices
 */

if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

// ==================== التحقق من الصلاحيات ====================
checkPermission('invoices', 'allow_view');

// ==================== المتغيرات الأساسية ====================
$invoice_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($invoice_id <= 0) {
    showMessage('danger', 'معرف الفاتورة غير صالح');
    header('Location: invoices.php');
    exit;
}

// تطبيق رصيد تحت الحساب (دفعات مقدمة) — بطلب صريح من المحاسب فقط (POST + CSRF)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['apply_credit'])) {
    if (!canApplyPatientCredit()) {
        showMessage('danger', 'هذا الإجراء مخصص للمحاسب فقط');
        header('Location: view_invoice.php?id=' . $invoice_id);
        exit;
    }
    enforceCsrfToken();
    if (function_exists('applyPatientCreditToInvoice')) {
        $applied = applyPatientCreditToInvoice($pdo, $invoice_id);
        if ($applied > 0) {
            logAudit($pdo, 'UPDATE', 'invoices', $invoice_id, null, ['action' => 'تطبيق رصيد تحت الحساب بطلب صريح', 'amount_usd' => $applied]);
            showMessage('success', 'تم اقتطاع ' . number_format($applied, 2) . ' USD من رصيد تحت الحساب وترحيله للفاتورة');
        } else {
            showMessage('info', 'لا يوجد رصيد تحت الحساب كافٍ لتطبيقه على هذه الفاتورة');
        }
    }
    header('Location: view_invoice.php?id=' . $invoice_id);
    exit;
}

// عكس استقطاع رصيد تحت الحساب بسند قيد عكسي — للمحاسب فقط
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reverse_credit'])) {
    if (!canApplyPatientCredit()) {
        showMessage('danger', 'هذا الإجراء مخصص للمحاسب فقط');
        header('Location: view_invoice.php?id=' . $invoice_id);
        exit;
    }
    enforceCsrfToken();
    try {
        $rev = reversePatientCreditApplication($pdo, (int)($_POST['consumption_id'] ?? 0), (int)($_SESSION['user_id'] ?? 0));
        showMessage('success', 'تم إنشاء سند القيد العكسي ' . $rev['receipt'] . ' بقيمة ' . number_format($rev['amount'], 2) . ' USD وإعادة الرصيد للفاتورة');
    } catch (Throwable $e) {
        showMessage('danger', 'تعذّر عكس الاستقطاع: ' . $e->getMessage());
    }
    header('Location: view_invoice.php?id=' . $invoice_id);
    exit;
}

// ==================== جلب البيانات من قاعدة البيانات ====================
$invoice = null;
$items = [];
$receipts = [];

try {
    // 1. جلب معلومات الفاتورة مع بيانات المريض
    $stmt = $pdo->prepare("
        SELECT i.*, 
               p.id as patient_id, 
               p.first_name, 
               p.father_name, 
               p.last_name, 
               p.patient_number, 
               p.phone, 
               p.email,
                p.address,
                COALESCE(CONCAT_WS(' ', e1.first_name, NULLIF(e1.father_name,''), e1.last_name), u.full_name, u.username) as created_by_name,
                COALESCE(CONCAT_WS(' ', e2.first_name, NULLIF(e2.father_name,''), e2.last_name), u2.full_name, u2.username) as updated_by_name,
               doc.id as doctor_id,
               doc.first_name as doctor_first_name,
               doc.father_name as doctor_father_name,
               doc.last_name as doctor_last_name,
               doc.employee_number as doctor_employee_number
        FROM invoices i
        LEFT JOIN patients p ON i.patient_id = p.id
        LEFT JOIN patient_visits pv ON i.visit_id = pv.id
        LEFT JOIN employees doc ON COALESCE(i.doctor_id, pv.doctor_id) = doc.id
        LEFT JOIN users u ON i.created_by = u.id
        LEFT JOIN employees e1 ON u.employee_id = e1.id
        LEFT JOIN users u2 ON i.updated_by = u2.id
        LEFT JOIN employees e2 ON u2.employee_id = e2.id
        WHERE i.id = ? AND i.deleted_at IS NULL
    ");
    $stmt->execute([$invoice_id]);
    $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$invoice) {
        showMessage('danger', 'الفاتورة غير موجودة');
        header('Location: invoices.php');
        exit;
    }
    
    // 2. جلب عناصر الفاتورة (الخدمات)
    $stmt = $pdo->prepare("
        SELECT ii.*, s.service_name, s.service_name_ar, s.service_code
        FROM invoice_items ii
        LEFT JOIN services s ON ii.service_id = s.id AND s.deleted_at IS NULL
        WHERE ii.invoice_id = ? AND ii.deleted_at IS NULL
        ORDER BY ii.id
    ");
    $stmt->execute([$invoice_id]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // 3. جلب إيصالات القبض (صافي بعد خصم المرتجعات)
    $stmt = $pdo->prepare("
        SELECT 
            r.id,
            r.receipt_number,
            r.amount_paid - COALESCE(exc.total_refund, 0) as amount_paid,
            r.paid_currency,
            r.amount_in_usd - COALESCE(exc.total_refund_usd, 0) as amount_in_usd,
            r.exchange_rate,
            r.payment_date,
            r.method_id,
            r.reference_number,
            r.notes,
            r.created_at,
            pm.method_name_ar,
            pm.method_code,
            pm.method_icon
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
        ORDER BY r.payment_date DESC, r.created_at DESC
    ");
    $stmt->execute([$invoice_id, $invoice_id]);
    $receipts = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
} catch (PDOException $e) {
    error_log("Error fetching invoice: " . $e->getMessage());
    showMessage('danger', 'حدث خطأ في جلب البيانات: ');
    header('Location: invoices.php');
    exit;
}

// ==================== إعدادات النظام ====================
$tax_rate = getSystemSetting('tax_rate', 'financial', 0);
$default_currency = getSystemSetting('default_currency', 'financial', 'USD');
$currency_symbol = getSystemSetting('currency_symbol', 'financial', '$');

// تعريف رموز العملات
$currency_symbols = [
    'USD' => '$',
    'EUR' => '€',
    'GBP' => '£',
    'TRY' => '₺',
    'SYP' => '£S',
    'SAR' => '﷼',
    'AED' => 'د.إ',
    'KWD' => 'د.ك'
];

// تعريف حالات الفاتورة
$status_badge = [
    'DRAFT' => ['class' => 'secondary', 'text' => 'مسودة'],
    'ISSUED' => ['class' => 'info', 'text' => 'صادرة'],
    'PAID' => ['class' => 'success', 'text' => 'مدفوعة'],
    'PARTIAL' => ['class' => 'warning', 'text' => 'مدفوعة جزئياً'],
    'PARTIALLY_PAID' => ['class' => 'warning', 'text' => 'مدفوعة جزئياً'],
    'CANCELLED' => ['class' => 'danger', 'text' => 'ملغاة'],
    'OVERDUE' => ['class' => 'danger', 'text' => 'منتهية']
];

// تحديد الحالة للعرض
$display_status = $invoice['status'];
if ($display_status == 'PARTIAL') $display_status = 'PARTIALLY_PAID';

// حساب النسبة المئوية للمدفوعات
$payment_percentage = ($invoice['total_amount'] > 0) 
    ? ($invoice['paid_amount'] / $invoice['total_amount']) * 100 
    : 0;

// حساب إجمالي المقبوضات
$total_receipts_usd = array_sum(array_column($receipts, 'amount_in_usd'));

// ==================== تضمين الهيدر ====================
include '../../includes/header.php';
?>

<style>
    .print-menu {
        display: none;
        position: absolute;
        top: 100%;
        right: 0;
        z-index: 1000;
        min-width: 220px;
        background: var(--card-bg);
        border: 1px solid var(--border-color);
        border-radius: 8px;
        box-shadow: var(--shadow-lg);
        padding: 8px 0;
    }
    .print-menu a {
        display: block;
        padding: 8px 16px;
        text-decoration: none;
        color: var(--text-color);
        transition: background 0.2s;
    }
    .print-menu a:hover { background-color: var(--light); }
    .dropdown-toggle-split { border-left: 1px solid rgba(255,255,255,0.2); }
    .dropdown-toggle-split::after {
        display: inline-block;
        margin-left: 0.255em;
        vertical-align: 0.255em;
        content: "";
        border-top: 0.3em solid;
        border-right: 0.3em solid transparent;
        border-bottom: 0;
        border-left: 0.3em solid transparent;
    }
    @media (max-width: 768px) {
        .btn span.d-none { display: inline-block !important; }
    }
</style>

<div class="container-fluid">
    <!-- ==================== رأس الصفحة مع الإجراءات ==================== -->
    <div class="page-header">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h4 class="mb-1"><i class="fas fa-file-invoice me-2 text-primary"></i> عرض الفاتورة</h4>
                <nav aria-label="breadcrumb">
                    <ol class="breadcrumb mb-0 small">
                        <li class="breadcrumb-item"><a href="../dashboard/dashboard.php"><i class="fas fa-home"></i> الرئيسية</a></li>
                        <li class="breadcrumb-item"><a href="invoices.php"><i class="fas fa-file-invoice"></i> الفواتير</a></li>
                        <li class="breadcrumb-item active"><?php echo htmlspecialchars($invoice['invoice_number']); ?></li>
                    </ol>
                </nav>
            </div>
            <div class="d-flex gap-2 flex-wrap no-print">
                <?php if ($invoice['status'] != 'CANCELLED' && ($invoice['status'] != 'PAID' || isAdminUser())): ?>
                <a href="edit_invoice.php?id=<?php echo $invoice_id; ?>" class="action-btn edit-btn" title="تعديل الفاتورة">
                    <i class="fas fa-edit"></i> تعديل
                </a>
                <?php endif; ?>
                <?php if ($invoice['remaining_amount'] > 0 && $invoice['status'] != 'CANCELLED'): ?>
                <a href="../receivables/add.php?invoice_id=<?php echo $invoice_id; ?>" class="action-btn cash-btn" title="تسجيل قبض">
                    <i class="fas fa-hand-holding-usd"></i> قبض
                </a>
                <?php if (canApplyPatientCredit()): ?>
                <form method="post" action="view_invoice.php?id=<?php echo $invoice_id; ?>" onsubmit="return confirm('سيتم اقتطاع رصيد تحت الحساب من هذه الفاتورة. متابعة؟');" class="d-inline">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'] ?? ''); ?>">
                    <button type="submit" name="apply_credit" value="1" class="action-btn credit-btn" title="تطبيق رصيد تحت الحساب (المحاسب فقط)" style="background:var(--info);border-color:var(--info);color:#fff">
                        <i class="bi bi-gem"></i> من الرصيد
                    </button>
                </form>
                <?php endif; ?>
                <?php endif; ?>
                <div class="btn-group" style="position:relative">
                    <button type="button" class="action-btn print-btn" onclick="window.open('print_invoice_a4.php?id=<?php echo $invoice_id; ?>', '_blank')" title="طباعة A4">
                        <i class="fas fa-print"></i> طباعة
                    </button>
                    <button type="button" class="action-btn print-btn" style="padding:0.5rem 0.6rem;border-right:1px solid rgba(255,255,255,0.2)" onclick="togglePrintMenu()" title="خيارات الطباعة">
                        <i class="fas fa-chevron-down" style="font-size:0.65rem"></i>
                    </button>
                    <div id="printMenu" class="print-menu">
                        <a href="#" onclick="window.open('print_invoice_a4.php?id=<?php echo $invoice_id; ?>', '_blank'); hidePrintMenu(); return false;">
                            <i class="fas fa-file-alt me-2"></i> طباعة A4 (فاتورة كاملة)
                        </a>
                        <a href="#" onclick="window.open('print_invoice_pos.php?id=<?php echo $invoice_id; ?>&paper=80', '_blank'); hidePrintMenu(); return false;">
                            <i class="fas fa-receipt me-2"></i> طباعة كاشير (80mm)
                        </a>
                        <a href="#" onclick="window.open('print_invoice_pos.php?id=<?php echo $invoice_id; ?>&paper=58', '_blank'); hidePrintMenu(); return false;">
                            <i class="fas fa-receipt me-2"></i> طباعة كاشير (58mm)
                        </a>
                        <hr>
                        <a href="#" onclick="window.print(); hidePrintMenu(); return false;">
                            <i class="fas fa-print me-2"></i> طباعة الصفحة الحالية
                        </a>
                    </div>
                </div>
                <a href="invoices.php" class="action-btn" title="العودة للقائمة" style="background:var(--secondary);color:white;border-color:var(--secondary)">
                    <i class="fas fa-arrow-right"></i> رجوع
                </a>
            </div>
        </div>
    </div>
    
    <!-- ==================== بطاقات الإحصائيات ==================== -->
    <div class="stats-grid mb-4">
        <div class="stat-card">
            <div class="stat-icon"><i class="fas fa-file-invoice"></i></div>
            <div class="stat-value"><?php echo $currency_symbol . ' ' . number_format($invoice['total_amount'], 2); ?></div>
            <div class="stat-label">إجمالي الفاتورة</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon"><i class="fas fa-check-circle text-success"></i></div>
            <div class="stat-value text-success"><?php echo $currency_symbol . ' ' . number_format($invoice['paid_amount'], 2); ?></div>
            <div class="stat-label">المدفوع</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon"><i class="fas fa-clock text-danger"></i></div>
            <div class="stat-value text-danger"><?php echo $currency_symbol . ' ' . number_format($invoice['remaining_amount'], 2); ?></div>
            <div class="stat-label">المتبقي</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon"><i class="fas fa-receipt text-info"></i></div>
            <div class="stat-value"><?php echo count($receipts); ?></div>
            <div class="stat-label">المقبوضات</div>
        </div>
    </div>
    
    <div class="row">
        <!-- ==================== العمود الرئيسي (يمين) ==================== -->
        <div class="col-lg-8">
            <!-- بطاقة معلومات الفاتورة -->
            <div class="card mb-3">
                <div class="card-header bg-light">
                    <h5 class="mb-0">
                        <i class="fas fa-info-circle text-primary me-2"></i> 
                        معلومات الفاتورة
                    </h5>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6">
                            <table class="table table-sm table-borderless">
                                <tr>
                                    <th style="width: 40%;">رقم الفاتورة:</th>
                                    <td><strong><?php echo htmlspecialchars($invoice['invoice_number']); ?></strong></td>
                                </tr>
                                <tr>
                                    <th>تاريخ الفاتورة:</th>
                                    <td><?php echo date('Y-m-d', strtotime($invoice['invoice_date'])); ?></td>
                                </tr>
                                <tr>
                                    <th>تاريخ الاستحقاق:</th>
                                    <td><?php echo $invoice['due_date'] ? date('Y-m-d', strtotime($invoice['due_date'])) : '<span class="text-muted">غير محدد</span>'; ?></td>
                                </tr>
                                <tr>
                                    <th>الطبيب المعالج:</th>
                                    <td>
                                        <?php if (!empty($invoice['doctor_first_name'])): ?>
                                        <strong><?php echo htmlspecialchars(trim($invoice['doctor_first_name'] . ' ' . ($invoice['doctor_father_name'] ?? '') . ' ' . $invoice['doctor_last_name'])); ?></strong>
                                        <?php else: ?>
                                        <span class="text-muted">غير محدد</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <tr>
                                    <th>الحالة:</th>
                                    <td>
                                        <span class="badge bg-<?php echo $status_badge[$display_status]['class']; ?>">
                                            <i class="fas <?php echo $display_status == 'PAID' ? 'fa-check-circle' : ($display_status == 'CANCELLED' ? 'fa-times-circle' : 'fa-info-circle'); ?> me-1"></i>
                                            <?php echo $status_badge[$display_status]['text']; ?>
                                        </span>
                                    </td>
                                </tr>
                            </table>
                        </div>
                        <div class="col-md-6">
                            <table class="table table-sm table-borderless">
                                <tr>
                                    <th style="width: 40%;">تاريخ الإنشاء:</th>
                                    <td><?php echo date('Y-m-d H:i', strtotime($invoice['created_at'])); ?></td>
                                </tr>
                                <tr>
                                    <th>تم الإنشاء بواسطة:</th>
                                    <td><?php echo htmlspecialchars($invoice['created_by_name'] ?? 'نظام'); ?></td>
                                </tr>
                                <?php if ($invoice['updated_at'] && $invoice['updated_at'] != $invoice['created_at']): ?>
                                <tr>
                                    <th>آخر تحديث:</th>
                                    <td><?php echo date('Y-m-d H:i', strtotime($invoice['updated_at'])); ?></td>
                                </tr>
                                <tr>
                                    <th>تم التحديث بواسطة:</th>
                                    <td><?php echo htmlspecialchars($invoice['updated_by_name'] ?? '-'); ?></td>
                                </tr>
                                <?php endif; ?>
                            </table>
                        </div>
                    </div>
                    
                    <?php if (!empty($invoice['notes'])): ?>
                    <div class="alert alert-secondary mt-2">
                        <i class="fas fa-sticky-note me-2"></i>
                        <strong>ملاحظات:</strong>
                        <p class="mb-0 mt-1"><?php echo nl2br(htmlspecialchars($invoice['notes'])); ?></p>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            
            <!-- بطاقة معلومات المريض -->
            <div class="card mb-3">
                <div class="card-header bg-light">
                    <h5 class="mb-0">
                        <i class="fas fa-user text-primary me-2"></i> 
                        معلومات المريض
                    </h5>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6">
                            <table class="table table-sm table-borderless">
                                <tr>
                                    <th style="width: 40%;">رقم الملف:</th>
                                    <td><?php echo htmlspecialchars($invoice['patient_number'] ?? '-'); ?></td>
                                </tr>
                                <tr>
                                    <th>الاسم الكامل:</th>
                                    <td>
                                        <strong><?php echo htmlspecialchars(trim(($invoice['first_name'] ?? '') . ' ' . ($invoice['father_name'] ?? '') . ' ' . ($invoice['last_name'] ?? ''))); ?></strong>
                                    </td>
                                </tr>
                            </table>
                        </div>
                        <div class="col-md-6">
                            <table class="table table-sm table-borderless">
                                <tr>
                                    <th style="width: 40%;">رقم الهاتف:</th>
                                    <td>
                                        <?php if (!empty($invoice['phone'])): ?>
                                        <a href="tel:<?php echo $invoice['phone']; ?>"><?php echo htmlspecialchars($invoice['phone']); ?></a>
                                        <?php else: ?>
                                        <span class="text-muted">غير محدد</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <tr>
                                    <th>البريد الإلكتروني:</th>
                                    <td>
                                        <?php if (!empty($invoice['email'])): ?>
                                        <a href="mailto:<?php echo $invoice['email']; ?>"><?php echo htmlspecialchars($invoice['email']); ?></a>
                                        <?php else: ?>
                                        <span class="text-muted">غير محدد</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            </table>
                        </div>
                    </div>
                    <?php if (!empty($invoice['address'])): ?>
                    <div class="mt-2">
                        <i class="fas fa-map-marker-alt text-muted me-2"></i>
                        <strong>العنوان:</strong> <?php echo htmlspecialchars($invoice['address']); ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            
            <!-- بطاقة الخدمات -->
            <div class="card mb-3">
                <div class="card-header bg-light">
                    <h5 class="mb-0">
                        <i class="fas fa-procedures text-primary me-2"></i> 
                        الخدمات والإجراءات
                    </h5>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-bordered mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th style="width: 50px;">#</th>
                                    <th>الخدمة</th>
                                    <th style="width: 80px;" class="text-center">الكمية</th>
                                    <th style="width: 120px;" class="text-end">سعر الوحدة</th>
                                    <th style="width: 120px;" class="text-end">الإجمالي</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($items)): ?>
                                    <?php foreach ($items as $index => $item): ?>
                                    <tr>
                                        <td class="text-center"><?php echo $index + 1; ?></td>
                                        <td>
                                            <?php echo htmlspecialchars($item['item_description_ar'] ?? $item['service_name_ar'] ?? $item['service_name'] ?? $item['item_description'] ?? 'خدمة غير معروفة'); ?>
                                            <?php if (!empty($item['service_code'])): ?>
                                            <br><small class="text-muted">(<?php echo htmlspecialchars($item['service_code']); ?>)</small>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-center"><?php echo $item['quantity']; ?></td>
                                        <td class="text-end"><?php echo $currency_symbol . ' ' . number_format($item['unit_price'], 2); ?></td>
                                        <td class="text-end"><?php echo $currency_symbol . ' ' . number_format($item['total_price'], 2); ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="5" class="text-center text-muted">
                                            <i class="fas fa-info-circle me-2"></i> لا توجد خدمات في هذه الفاتورة
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                            <tfoot class="table-light">
                                <tr>
                                    <td colspan="4" class="text-end fw-bold">المجموع الفرعي:</td>
                                    <td class="text-end"><?php echo $currency_symbol . ' ' . number_format($invoice['subtotal'], 2); ?></td>
                                </tr>
                                <?php if (($invoice['discount_amount'] ?? 0) > 0): ?>
                                <tr>
                                    <td colspan="4" class="text-end fw-bold">
                                        الخصم (<?php echo $invoice['discount_percentage']; ?>%):
                                        <?php if (!empty($invoice['discount_reason'])): ?>
                                        <br><small class="text-muted">السبب: <?php echo htmlspecialchars($invoice['discount_reason']); ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-end text-danger">- <?php echo $currency_symbol . ' ' . number_format($invoice['discount_amount'], 2); ?></td>
                                </tr>
                                <?php endif; ?>
                                <tr>
                                    <td colspan="4" class="text-end fw-bold">الضريبة (<?php echo $tax_rate; ?>%):</span>
                                    <td class="text-end"><?php echo $currency_symbol . ' ' . number_format($invoice['tax_amount'], 2); ?></td>
                                </tr>
                                <tr class="table-primary">
                                    <td colspan="4" class="text-end fw-bold">الإجمالي النهائي:</td>
                                    <td class="text-end fw-bold"><?php echo $currency_symbol . ' ' . number_format($invoice['total_amount'], 2); ?></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
            </div>
            
            <!-- بطاقة إيصالات القبض -->
            <div class="card mb-3">
                <div class="card-header bg-light d-flex justify-content-between align-items-center">
                    <h5 class="mb-0">
                        <i class="fas fa-receipt text-primary me-2"></i> 
                        إيصالات القبض
                    </h5>
                    <?php if ($invoice['remaining_amount'] > 0 && $invoice['status'] != 'CANCELLED'): ?>
                    <a href="../receivables/add.php?invoice_id=<?php echo $invoice_id; ?>" class="btn btn-sm btn-success">
                        <i class="fas fa-plus me-1"></i> تسجيل قبض
                    </a>
                    <?php endif; ?>
                </div>
                <div class="card-body p-0">
                    <?php if (!empty($receipts)): ?>
                    <div class="table-responsive">
                        <table class="table table-sm mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>رقم الإيصال</th>
                                    <th>التاريخ</th>
                                    <th>المعادل (USD)</th>
                                    <th>طريقة السداد</th>
                                    <th>المرجع</th>
                                    <th style="width: 80px;">الإجراءات</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($receipts as $receipt): 
                                    $paid_currency = $receipt['paid_currency'];
                                    $sym = $currency_symbols[$paid_currency] ?? $paid_currency;
                                ?>
                                <tr>
                                    <td>
                                        <a href="../receivables/view.php?id=<?php echo $receipt['id']; ?>" class="text-decoration-none">
                                            <?php echo htmlspecialchars($receipt['receipt_number']); ?>
                                        </a>
                                    </td>
                                    <td><?php echo date('Y-m-d', strtotime($receipt['payment_date'] ?? $receipt['created_at'])); ?></td>
                                    <td class="text-success fw-bold">
                                        $ <?php echo number_format($receipt['amount_in_usd'], 2); ?>
                                    </td>
                                    <td>
                                        <span class="badge bg-info">
                                            <i class="fas <?php echo $receipt['method_icon'] ?? 'fa-money-bill'; ?> me-1"></i>
                                            <?php echo htmlspecialchars($receipt['method_name_ar'] ?? 'نقدي'); ?>
                                        </span>
                                    </td>
                                    <td><?php echo htmlspecialchars($receipt['reference_number'] ?? '—'); ?></td>
                                    <td>
                                        <div class="btn-group btn-group-sm">
                                            <a href="../receivables/view.php?id=<?php echo $receipt['id']; ?>" class="btn btn-info" title="عرض">
                                                <i class="fas fa-eye"></i>
                                            </a>
                                            <a href="../receivables/print.php?id=<?php echo $receipt['id']; ?>" class="btn btn-secondary" title="طباعة" target="_blank">
                                                <i class="fas fa-print"></i>
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot class="table-light">
                                <tr>
                                    <td colspan="2" class="text-end fw-bold">إجمالي المقبوضات (USD):</td>
                                    <td colspan="4" class="fw-bold text-success">
                                        $ <?php echo number_format($total_receipts_usd, 2); ?>
                                    </td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                    <?php else: ?>
                    <div class="text-center py-5">
                        <i class="fas fa-receipt fa-4x text-muted mb-3"></i>
                        <p class="text-muted mb-0">لا توجد إيصالات قبض مسجلة لهذه الفاتورة</p>
                        <?php if ($invoice['remaining_amount'] > 0 && $invoice['status'] != 'CANCELLED'): ?>
                        <a href="../receivables/add.php?invoice_id=<?php echo $invoice_id; ?>" class="btn btn-sm btn-success mt-3">
                            <i class="fas fa-plus me-1"></i> تسجيل قبض
                        </a>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        
        <!-- ==================== العمود الجانبي (يسار) ==================== -->
        <div class="col-lg-4">
            <!-- بطاقة ملخص الدفع -->
            <div class="card mb-3">
                <div class="card-header bg-light">
                    <h5 class="mb-0">
                        <i class="fas fa-chart-line text-primary me-2"></i> 
                        ملخص الدفع
                    </h5>
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <div class="d-flex justify-content-between mb-1">
                            <span class="text-muted">نسبة السداد:</span>
                            <span class="fw-bold"><?php echo number_format($payment_percentage, 1); ?>%</span>
                        </div>
                        <div class="progress" style="height: 10px;">
                            <div class="progress-bar bg-success" role="progressbar" 
                                 style="width: <?php echo $payment_percentage; ?>%">
                            </div>
                        </div>
                    </div>
                    
                    <table class="table table-sm table-borderless mb-0">
                        <tr>
                            <th class="ps-0">إجمالي الفاتورة:</th>
                            <td class="text-end"><?php echo $currency_symbol . ' ' . number_format($invoice['total_amount'], 2); ?></td>
                        </tr>
                        <tr class="text-success">
                            <th class="ps-0">المبلغ المدفوع:</th>
                            <td class="text-end"><?php echo $currency_symbol . ' ' . number_format($invoice['paid_amount'], 2); ?></td>
                        </tr>
                        <tr class="text-danger">
                            <th class="ps-0">المبلغ المتبقي:</th>
                            <td class="text-end"><?php echo $currency_symbol . ' ' . number_format($invoice['remaining_amount'], 2); ?></td>
                        </tr>
                        <?php if (!empty($receipts)): ?>
                        <tr>
                            <th class="ps-0">عدد الإيصالات:</th>
                            <td class="text-end"><?php echo count($receipts); ?></td>
                        </tr>
                        <?php endif; ?>
                    </table>
                    
                    <?php if ($invoice['remaining_amount'] > 0 && $invoice['status'] != 'CANCELLED'): ?>
                    <div class="d-grid gap-2 mt-3">
                        <a href="../receivables/add.php?invoice_id=<?php echo $invoice_id; ?>" class="btn btn-success">
                            <i class="fas fa-hand-holding-usd me-2"></i> تسجيل قبض جديد
                        </a>
                    </div>
                    <?php elseif ($invoice['status'] == 'PAID'): ?>
                    <div class="alert alert-success mt-3 mb-0">
                        <i class="fas fa-check-circle me-2"></i>
                        تم سداد الفاتورة بالكامل
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            
            <!-- بطاقة الإجراءات -->
            <div class="card mb-3">
                <div class="card-item-header">
                    <i class="fas fa-cog text-primary"></i> الإجراءات
                </div>
                <div class="card-item-body">
<div class="role-actions">
                <?php if ($invoice['status'] != 'CANCELLED' && ($invoice['status'] != 'PAID' || isAdminUser())): ?>
                    <?php if (isAdminUser() || $invoice['status'] != 'PAID'): ?>
                    <a href="edit_invoice.php?id=<?php echo $invoice_id; ?>" class="action-btn edit-btn w-100">
                        <i class="fas fa-edit"></i> تعديل الفاتورة
                    </a>
                    <?php endif; ?>
                    <button type="button" class="action-btn delete-btn w-100" onclick="showCancelModal()">
                        <i class="fas fa-times"></i> إلغاء الفاتورة
                    </button>
                <?php endif; ?>
                        <?php if (!empty($receipts)): ?>
                        <button type="button" class="action-btn" onclick="printReceiptsSummary()" style="background:var(--info);border-color:var(--info);color:#fff">
                            <i class="fas fa-receipt"></i> طباعة مع الإيصالات
                        </button>
                        <?php endif; ?>
                        <a href="invoices.php" class="action-btn" style="background:var(--secondary);border-color:var(--secondary);color:#fff">
                            <i class="fas fa-arrow-right"></i> العودة للقائمة
                        </a>
                    </div>
                </div>
            </div>
            
            <!-- بطاقة معلومات إضافية -->
            <div class="card">
                <div class="card-item-header">
                    <i class="fas fa-question-circle text-primary"></i> معلومات إضافية
                </div>
                <div class="card-item-body">
                    <ul class="list-unstyled mb-0 info-tips">
                        <li><i class="fas fa-print text-info me-2"></i> يمكنك طباعة الفاتورة بأحجام مختلفة</li>
                        <li><i class="fas fa-hand-holding-usd text-success me-2"></i> يمكن تسجيل دفعات متعددة على نفس الفاتورة</li>
                        <li><i class="fas fa-chart-line text-warning me-2"></i> يتم تحديث المتبقي تلقائياً عند تسجيل أي قبض</li>
                        <li><i class="fas fa-shield-alt text-danger me-2"></i> الفواتير المدفوعة بالكامل لا يمكن تعديلها</li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ==================== مودال إلغاء الفاتورة ==================== -->
<div class="modal fade" id="cancelInvoiceModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-danger text-white">
                <h5 class="modal-title">
                    <i class="fas fa-exclamation-triangle me-2"></i>
                    إلغاء الفاتورة
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p>هل أنت متأكد من إلغاء الفاتورة <strong><?php echo htmlspecialchars($invoice['invoice_number']); ?></strong>؟</p>
                <div class="mb-3">
                    <label for="cancellation_reason" class="form-label required">سبب الإلغاء:</label>
                    <textarea id="cancellation_reason" class="form-control" rows="3" placeholder="أدخل سبب الإلغاء..."></textarea>
                </div>
                <?php if ($invoice['status'] == 'PAID' && isAdminUser()): ?>
                <div class="alert alert-info">
                    <i class="fas fa-info-circle me-2"></i>
                    <strong>ملاحظة هامة:</strong> عند إلغاء الفاتورة المدفوعة بالكامل، سيتم تحويل المبلغ المدفوع إلى دفعة تحت الحساب (Credit Balance) للمريض، وإلغاء جميع إيصالات القبض المرتبطة، وسيبقى الرصيد متاحاً لاستخدامات المريض الطبية لاحقاً.
                </div>
                <?php endif; ?>
                <div class="alert alert-warning">
                    <i class="fas fa-exclamation-triangle me-2"></i>
                    <strong>تنبيه:</strong> سيتم إلغاء جميع إيصالات القبض المرتبطة بهذه الفاتورة.
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                    <i class="fas fa-times me-1"></i> إلغاء
                </button>
                <button type="button" class="btn btn-danger" onclick="confirmCancelInvoice()">
                    <i class="fas fa-check me-1"></i> نعم، إلغاء الفاتورة
                </button>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>

<script>
// ==================== دوال قائمة الطباعة ====================
function togglePrintMenu() {
    var menu = document.getElementById('printMenu');
    if (menu.style.display === 'none' || menu.style.display === '') {
        menu.style.display = 'block';
        // إغلاق القائمة عند النقر خارجها
        setTimeout(function() {
            document.addEventListener('click', function closeMenu(e) {
                if (!menu.contains(e.target) && !e.target.closest('.dropdown-toggle-split')) {
                    menu.style.display = 'none';
                    document.removeEventListener('click', closeMenu);
                }
            });
        }, 10);
    } else {
        menu.style.display = 'none';
    }
}

function hidePrintMenu() {
    document.getElementById('printMenu').style.display = 'none';
}

// ==================== دوال إلغاء الفاتورة ====================
function showCancelModal() {
    $('#cancelInvoiceModal').modal('show');
}

function confirmCancelInvoice() {
    const reason = $('#cancellation_reason').val();
    
    if (!reason.trim()) {
        Swal.fire({
            title: 'تنبيه',
            text: 'الرجاء إدخال سبب الإلغاء',
            icon: 'warning'
        });
        return;
    }
    
    $.ajax({
        url: 'cancel_invoice.php',
        method: 'POST',
        data: {
            invoice_id: <?php echo $invoice_id; ?>,
            cancellation_reason: reason,
            csrf_token: '<?php echo generateCSRFToken(); ?>'
        },
        dataType: 'json',
        success: function(response) {
            if (response.success) {
                $('#cancelInvoiceModal').modal('hide');
                Swal.fire({
                    title: 'تم الإلغاء',
                    text: response.message,
                    icon: 'success'
                }).then(() => {
                    window.location.href = 'invoices.php';
                });
            } else {
                Swal.fire({
                    title: 'خطأ',
                    text: response.message,
                    icon: 'error'
                });
            }
        },
        error: function(xhr) {
            let message = 'حدث خطأ أثناء معالجة الطلب';
            if (xhr.responseJSON && xhr.responseJSON.message) {
                message = xhr.responseJSON.message;
            }
            Swal.fire({
                title: 'خطأ',
                text: message,
                icon: 'error'
            });
        }
    });
}

// ==================== طباعة إيصالات القبض ====================
function printReceiptsSummary() {
    window.open('print_invoice_a4.php?id=<?php echo $invoice_id; ?>', '_blank', 'width=800,height=600');
}

// ==================== تحميل الصفحة ====================
$(document).ready(function() {
    // إغلاق المودال عند الضغط على ESC
    $(document).keyup(function(e) {
        if (e.key === "Escape") {
            $('#cancelInvoiceModal').modal('hide');
        }
    });
    
    // إغلاق قائمة الطباعة عند النقر في أي مكان آخر
    $(document).click(function(e) {
        if (!$(e.target).closest('.btn-group').length) {
            $('#printMenu').hide();
        }
    });
});
</script>

<style>
.table th, .table td { vertical-align: middle; }

.badge { font-size: 0.85rem; padding: 0.35rem 0.65rem; }

.btn-group .btn { margin-left: 2px; }

.info-tips li { padding: 0.35rem 0; }
.info-tips li:not(:last-child) { border-bottom: 1px solid var(--border-color, #eee); }

/* قائمة الطباعة المنسدلة */
.print-menu {
    position: absolute;
    top: 100%;
    right: 0;
    left: auto;
    min-width: 220px;
    background: var(--card-bg, #fff);
    border: 1px solid var(--border-color, #ddd);
    border-radius: 8px;
    box-shadow: 0 6px 20px rgba(0,0,0,0.12);
    z-index: 1000;
    display: none;
    padding: 0.5rem;
}
.print-menu a {
    display: flex;
    align-items: center;
    padding: 0.55rem 0.75rem;
    border-radius: 6px;
    color: var(--text-color, #333);
    text-decoration: none;
    transition: background 0.15s;
    font-size: 0.9rem;
}
.print-menu a:hover { background: var(--light, #f5f5f5); }
.print-menu hr { margin: 0.35rem 0; opacity: 0.5; }

@media (max-width: 768px) {
    .table-responsive { font-size: 0.85rem; }
}

@media print {
    .no-print, .action-btn, .stats-grid, .btn, .modal, .alert-info, .breadcrumb, .btn-group, .print-menu { display: none !important; }
    .card { border: none !important; box-shadow: none !important; break-inside: avoid; }
    body { padding: 0 !important; margin: 0 !important; background: var(--card-bg); }
    .container-fluid { padding: 0 !important; }
    .badge { border: 1px solid var(--border-color) !important; background: var(--light) !important; color: var(--text-color) !important; }
    table { break-inside: avoid; }
    .card-header, .card-item-header { background: var(--light) !important; border-bottom: 1px solid var(--border-color) !important; }
}

.required:after { content: " *"; color: var(--danger); }
a.text-decoration-none:hover { text-decoration: underline !important; }
</style>

<?php if (canApplyPatientCredit()): ?>
<?php
$reversalStmt = $pdo->prepare("
    SELECT pcc.id, pcc.amount_usd, pcc.created_at, r.receipt_number
    FROM patient_credit_consumptions pcc
    LEFT JOIN receivables r ON r.id = pcc.receivable_id
    WHERE pcc.invoice_id = ? AND pcc.reversed_at IS NULL
    ORDER BY pcc.id DESC
");
$reversalStmt->execute([$invoice_id]);
$activeCreditConsumptions = $reversalStmt->fetchAll(PDO::FETCH_ASSOC);
?>
<?php if (!empty($activeCreditConsumptions)): ?>
<div class="card no-print" style="margin-top:1rem">
    <div class="card-header bg-white py-3 fw-bold">
        <i class="bi bi-arrow-counterclockwise"></i> استقطاعات رصيد تحت الحساب القابلة للعكس
    </div>
    <div class="card-body p-3">
        <table class="table table-sm align-middle mb-0">
            <thead><tr><th>رقم سند التوزيع</th><th>المبلغ</th><th>التاريخ</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($activeCreditConsumptions as $ac): ?>
                <tr>
                    <td><?php echo htmlspecialchars($ac['receipt_number'] ?? ('#' . $ac['id'])); ?></td>
                    <td><?php echo number_format((float)$ac['amount_usd'], 2); ?> USD</td>
                    <td><?php echo htmlspecialchars($ac['created_at']); ?></td>
                    <td>
                        <form method="post" action="view_invoice.php?id=<?php echo $invoice_id; ?>" onsubmit="return confirm('سيتم إنشاء سند قيد عكسي وإعادة المبلغ إلى رصيد المريض. متابعة؟');" class="d-inline">
                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'] ?? ''); ?>">
                            <input type="hidden" name="consumption_id" value="<?php echo (int)$ac['id']; ?>">
                            <button type="submit" name="reverse_credit" value="1" class="btn btn-sm btn-outline-danger">
                                <i class="bi bi-arrow-counterclockwise"></i> عكس بسند قيد عكسي
                            </button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>
<?php endif; ?>

<?php include '../../includes/footer.php'; ?>