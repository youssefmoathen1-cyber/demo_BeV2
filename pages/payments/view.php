<?php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

checkPermission('payments', 'allow_view');

$payment_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($payment_id <= 0) {
    showMessage('danger', 'معرف الدفعة غير صحيح.', 'payments.php');
    exit;
}

$payment = null;
try {
    $stmt = $pdo->prepare("
        SELECT p.*,
               pm.method_name_ar, pm.method_icon, pm.method_color,
               u.full_name as created_by_name,
               up.full_name as updated_by_name,
               s.supplier_name, s.supplier_code,
               CONCAT(e.first_name, ' ', e.last_name) as employee_name,
               l.lab_name_ar as lab_name
        FROM payments p
        LEFT JOIN payment_methods pm ON p.payment_method = pm.method_code
        LEFT JOIN users u ON p.created_by = u.id
        LEFT JOIN users up ON p.updated_by = up.id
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
    error_log("Error fetching payment: " . $e->getMessage());
    showMessage('danger', 'حدث خطأ في جلب بيانات الدفعة.', 'payments.php');
    exit;
}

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

$clinic_info = getClinicInfo($pdo);
include '../../includes/header.php';
?>

<div class="container-fluid py-3">
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-cash-stack me-2"></i> تفاصيل الدفعة</h2>
                <p class="mb-0 small"><?php echo htmlspecialchars($payment['payment_number']); ?></p>
            </div>
            <a href="payments.php" class="btn btn-light">
                <i class="bi bi-arrow-right"></i> العودة إلى القائمة
            </a>
        </div>
    </div>

    <div class="details-card card-item">
        <div class="card-item-header">
            <h6><i class="bi bi-info-circle"></i> معلومات الدفعة</h6>
            <span class="system-badge <?php echo $payment['status'] == 'COMPLETED' ? 'active' : 'pending'; ?>">
                <i class="bi <?php echo $payment['status'] == 'COMPLETED' ? 'bi-check-circle-fill' : 'bi-clock-history'; ?>"></i>
                <?php echo $status_labels[$payment['status']] ?? $payment['status']; ?>
            </span>
        </div>
        <div class="card-item-body">
            <div class="info-grid">
                <div class="info-item">
                    <div class="info-label"><i class="bi bi-hash"></i> رقم الدفعة</div>
                    <div class="info-value"><?php echo htmlspecialchars($payment['payment_number']); ?></div>
                </div>
                <div class="info-item">
                    <div class="info-label"><i class="bi bi-calendar3"></i> تاريخ الدفع</div>
                    <div class="info-value"><?php echo date('Y/m/d', strtotime($payment['payment_date'])); ?></div>
                </div>
                <div class="info-item">
                    <div class="info-label"><i class="bi bi-arrow-left-right"></i> الاتجاه</div>
                    <div class="info-value">
                        <?php if ($payment['direction'] == 'INCOMING'): ?>
                            <span class="text-success"><i class="bi bi-arrow-down-circle"></i> وارد (قبض)</span>
                        <?php else: ?>
                            <span class="text-danger"><i class="bi bi-arrow-up-circle"></i> صادر (دفع)</span>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="info-item">
                    <div class="info-label"><i class="bi bi-tag"></i> نوع المصدر</div>
                    <div class="info-value"><?php echo $source_types[$payment['source_type']] ?? $payment['source_type']; ?></div>
                </div>
                <div class="info-item">
                    <div class="info-label"><i class="bi bi-person"></i> اسم المصدر</div>
                    <div class="info-value"><?php echo htmlspecialchars($display_name); ?></div>
                </div>
                <div class="info-item">
                    <div class="info-label"><i class="bi bi-cash"></i> المبلغ</div>
                    <div class="info-value info-value-amount">
                        <?php echo number_format($payment['amount'], 2); ?>
                        <span style="font-size:0.8rem;"><?php echo htmlspecialchars($payment['currency']); ?></span>
                    </div>
                </div>
                <div class="info-item">
                    <div class="info-label"><i class="bi bi-currency-dollar"></i> المعادل بالدولار</div>
                    <div class="info-value info-value-amount">
                        <?php echo number_format($payment['amount_in_base_currency'], 2); ?> USD
                    </div>
                </div>
                <?php if ($payment['exchange_rate'] > 0): ?>
                <div class="info-item">
                    <div class="info-label"><i class="bi bi-calculator"></i> سعر الصرف</div>
                    <div class="info-value">
                        1 <?php echo htmlspecialchars($payment['currency']); ?> = <?php echo number_format($payment['exchange_rate'], 4); ?> USD
                    </div>
                </div>
                <?php endif; ?>
                <div class="info-item">
                    <div class="info-label"><i class="bi bi-credit-card"></i> طريقة الدفع</div>
                    <div class="info-value">
                        <span class="method-badge" style="background:<?php echo htmlspecialchars($payment['method_color'] ?? '#28a745'); ?>15;color:<?php echo htmlspecialchars($payment['method_color'] ?? '#28a745'); ?>;">
                            <i class="<?php echo htmlspecialchars($payment['method_icon'] ?? 'bi-cash'); ?>"></i>
                            <?php echo htmlspecialchars($payment['method_name_ar'] ?? 'نقدي'); ?>
                        </span>
                    </div>
                </div>
                <?php if (!empty($payment['reference_number'])): ?>
                <div class="info-item">
                    <div class="info-label"><i class="bi bi-upc-scan"></i> الرقم المرجعي</div>
                    <div class="info-value"><?php echo htmlspecialchars($payment['reference_number']); ?></div>
                </div>
                <?php endif; ?>
                <?php if (!empty($payment['bank_name'])): ?>
                <div class="info-item">
                    <div class="info-label"><i class="bi bi-building"></i> اسم البنك</div>
                    <div class="info-value"><?php echo htmlspecialchars($payment['bank_name']); ?></div>
                </div>
                <?php endif; ?>
                <?php if (!empty($payment['check_number'])): ?>
                <div class="info-item">
                    <div class="info-label"><i class="bi bi-upc-scan"></i> رقم الشيك</div>
                    <div class="info-value"><?php echo htmlspecialchars($payment['check_number']); ?></div>
                </div>
                <?php endif; ?>
                <?php if (!empty($payment['check_date'])): ?>
                <div class="info-item">
                    <div class="info-label"><i class="bi bi-calendar"></i> تاريخ الشيك</div>
                    <div class="info-value"><?php echo date('Y/m/d', strtotime($payment['check_date'])); ?></div>
                </div>
                <?php endif; ?>
            </div>

            <?php if (!empty($payment['notes'])): ?>
            <div class="info-item mt-3" style="background:var(--light);">
                <div class="info-label"><i class="bi bi-chat-text"></i> ملاحظات</div>
                <div class="info-value"><?php echo nl2br(htmlspecialchars($payment['notes'])); ?></div>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="details-card card-item">
        <div class="card-item-header">
            <h6><i class="bi bi-info-circle"></i> معلومات النظام</h6>
        </div>
        <div class="card-item-body">
            <div class="info-grid">
                <div class="info-item">
                    <div class="info-label"><i class="bi bi-person"></i> تم الإنشاء بواسطة</div>
                    <div class="info-value"><?php echo htmlspecialchars($payment['created_by_name'] ?? '—'); ?></div>
                </div>
                <div class="info-item">
                    <div class="info-label"><i class="bi bi-clock"></i> تاريخ الإنشاء</div>
                    <div class="info-value"><?php echo date('Y/m/d H:i:s', strtotime($payment['created_at'])); ?></div>
                </div>
                <?php if ($payment['updated_by']): ?>
                <div class="info-item">
                    <div class="info-label"><i class="bi bi-pencil-square"></i> آخر تحديث بواسطة</div>
                    <div class="info-value"><?php echo htmlspecialchars($payment['updated_by_name'] ?? '—'); ?></div>
                </div>
                <div class="info-item">
                    <div class="info-label"><i class="bi bi-clock-history"></i> تاريخ آخر تحديث</div>
                    <div class="info-value"><?php echo date('Y/m/d H:i:s', strtotime($payment['updated_at'])); ?></div>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="action-buttons no-print" style="margin-top:1rem;justify-content:center;">
        <?php if (hasPermission('payments', 'allow_edit')): ?>
            <a href="edit.php?id=<?php echo $payment_id; ?>" class="btn-action btn-edit">
                <i class="bi bi-pencil"></i> تعديل
            </a>
        <?php endif; ?>
        <?php if (hasPermission('payments', 'allow_print')): ?>
            <a href="print.php?id=<?php echo $payment_id; ?>" target="_blank" class="btn-action btn-print">
                <i class="bi bi-printer"></i> طباعة
            </a>
        <?php endif; ?>
        <a href="payments.php" class="btn-action">
            <i class="bi bi-arrow-right"></i> العودة إلى القائمة
        </a>
    </div>
</div>

<?php include '../../includes/footer.php'; ?>
</body>
</html>
