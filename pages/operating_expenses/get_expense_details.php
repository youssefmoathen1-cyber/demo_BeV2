<?php
// pages/operating_expenses/get_expense_details.php

require_once '../../config/config.php';
checkPermission('operating_expenses', 'allow_view');

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($id <= 0) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'معرف غير صحيح']);
    exit;
}

$stmt = $pdo->prepare("
    SELECT e.*, ec.category_name_ar as category_name, ec.category_code
    FROM operating_expenses e
    LEFT JOIN expense_categories ec ON e.expense_category_id = ec.id
    WHERE e.id = ?
");
$stmt->execute([$id]);
$expense = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$expense) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'المصروف غير موجود']);
    exit;
}

$methods = [
    'CASH' => 'نقدي', 'CREDIT_CARD' => 'بطاقة ائتمان', 'BANK_TRANSFER' => 'تحويل بنكي',
    'CHECK' => 'شيك', 'MOBILE_WALLET' => 'محفظة إلكترونية', 'SHAM_CASH' => 'شام كاش'
];

ob_start();
?>
<div class="p-3">
    <div class="text-center mb-4 border-bottom pb-3">
        <i class="bi bi-receipt fs-1 text-warning"></i>
        <h4 class="mt-2">تفاصيل المصروف</h4>
        <p class="text-muted fw-bold"><?php echo htmlspecialchars($expense['expense_number']); ?></p>
    </div>
    <div class="row g-3">
        <div class="col-6">
            <small class="text-muted">رقم المصروف</small>
            <div class="fw-bold"><?php echo htmlspecialchars($expense['expense_number']); ?></div>
        </div>
        <div class="col-6">
            <small class="text-muted">التاريخ</small>
            <div><?php echo htmlspecialchars($expense['expense_date']); ?></div>
        </div>
        <div class="col-6">
            <small class="text-muted">الفئة</small>
            <div><span class="badge" style="background:var(--primary-light, #fff3e0);color:var(--primary-dark, #e06b0a);font-size:0.85rem;padding:0.3rem 0.8rem;"><?php echo htmlspecialchars($expense['category_name'] ?? '---'); ?></span></div>
        </div>
        <div class="col-6">
            <small class="text-muted">المبلغ</small>
            <div class="fs-5 fw-bold text-danger"><?php echo number_format((float)$expense['amount'], 2); ?> <?php echo htmlspecialchars($expense['currency']); ?></div>
            <small class="text-muted">ما يعادل: <?php echo number_format((float)$expense['amount_in_base_currency'], 2); ?></small>
        </div>
        <div class="col-6">
            <small class="text-muted">طريقة الدفع</small>
            <div><?php echo $methods[$expense['payment_method']] ?? $expense['payment_method']; ?></div>
        </div>
        <div class="col-6">
            <small class="text-muted">رقم الإيصال</small>
            <div><?php echo htmlspecialchars($expense['receipt_number'] ?? '---'); ?></div>
        </div>
        <?php if (!empty($expense['reference_number'])): ?>
        <div class="col-6">
            <small class="text-muted">الرقم المرجعي</small>
            <div><?php echo htmlspecialchars($expense['reference_number']); ?></div>
        </div>
        <?php endif; ?>
        <?php if (!empty($expense['description_ar'])): ?>
        <div class="col-12">
            <small class="text-muted">الوصف (عربي)</small>
            <div class="border rounded p-2 bg-light"><?php echo nl2br(htmlspecialchars($expense['description_ar'])); ?></div>
        </div>
        <?php endif; ?>
        <?php if (!empty($expense['description'])): ?>
        <div class="col-12">
            <small class="text-muted">الوصف (إنجليزي)</small>
            <div class="border rounded p-2 bg-light"><?php echo nl2br(htmlspecialchars($expense['description'])); ?></div>
        </div>
        <?php endif; ?>
        <?php if (!empty($expense['notes'])): ?>
        <div class="col-12">
            <small class="text-muted">ملاحظات</small>
            <div><?php echo nl2br(htmlspecialchars($expense['notes'])); ?></div>
        </div>
        <?php endif; ?>
        <?php if (!empty($expense['attachment_path'])): ?>
        <div class="col-12">
            <small class="text-muted">المرفقات المؤيدة</small>
            <div>
                <?php
                $attList = expense_attachments($pdo, 'operating_expenses', (int)$expense['id']);
                $dtl = function_exists('expense_doc_types') ? expense_doc_types() : [];
                if ($attList): foreach ($attList as $a): ?>
                    <a href="<?= BASE_URL ?>/<?= ltrim($a['file_path'], '/') ?>" target="_blank" class="badge bg-light text-dark border me-1 mb-1 p-2">
                        <i class="bi bi-file-earmark-text text-danger"></i>
                        <?= htmlspecialchars($dtl[$a['doc_type']] ?? $a['doc_type']) ?>: <?= htmlspecialchars($a['original_name'] ?: basename($a['file_path'])) ?>
                    </a>
                <?php endforeach; else: ?>
                    <span class="text-danger small"><i class="bi bi-exclamation-triangle"></i> لا يوجد مستند إثبات — بيانات ناقصة</span>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
        <?php if (!empty($expense['beneficiary']) || !empty($expense['tax_amount'])): ?>
        <div class="col-md-6"><small class="text-muted">جهة الصرف</small><div><?php echo htmlspecialchars($expense['beneficiary'] ?? '—'); ?></div></div>
        <?php if (!empty($expense['tax_amount'])): ?>
        <div class="col-md-6"><small class="text-muted">ضريبة VAT</small><div><?php echo number_format((float)$expense['tax_amount'],2); ?> (<?php echo htmlspecialchars($expense['tax_rate'] ?? ''); ?>%) من الإجمالي</div></div>
        <?php endif; ?>
        <?php if (!empty($expense['accrual_type']) && $expense['accrual_type'] !== 'CURRENT'): ?>
        <div class="col-md-6"><small class="text-muted">الاستحقاق المحاسبي</small><div><?= $expense['accrual_type']==='PREPAID'?'مصروف مقدم':'مصروف مستحق' ?> <?= htmlspecialchars(trim(($expense['period_from'] ?? '').' → '.($expense['period_to'] ?? ''), ' →')) ?></div></div>
        <?php endif; ?>
        <?php endif; ?>
    </div>

    <?php
    // سلسلة الاعتماد + مؤشر الاكتمال (المثلث الذهبي)
    $apprRows = expense_approvals_map($pdo, 'operating_expenses', [(int)$expense['id']])[(int)$expense['id']] ?? [];
    $attCount = count($attList ?? []);
    $comp = expense_completeness($expense, $attCount, $apprRows);
    $lvNames = ['SUPERVISOR'=>'المشرف المباشر','ACCOUNTANT'=>'المحاسب','GENERAL_MANAGER'=>'المدير العام'];
    ?>
    <div class="border-top mt-3 pt-3">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <strong><i class="bi bi-stamp me-1"></i> سلسلة الاعتماد</strong>
            <span class="badge bg-<?= $comp['percent']>=100?'success':($comp['percent']>=70?'warning text-dark':'danger') ?>">
                اكتمال البيانات: <?= (int)$comp['percent'] ?>%
            </span>
        </div>
        <?php if ($comp['missing']): ?>
        <div class="alert alert-warning py-1 px-2 small mb-2">نواقص: <?= htmlspecialchars(implode('، ', $comp['missing'])) ?></div>
        <?php endif; ?>
        <?php foreach (expense_required_levels((float)($expense['amount_in_base_currency'] ?? 0)) as $lvl):
            $a = $apprRows[$lvl] ?? null; $ok = ($a['action'] ?? '')==='APPROVED'; $rej = ($a['action'] ?? '')==='REJECTED'; ?>
        <div class="d-flex justify-content-between border-bottom py-1 small">
            <span><?= $lvNames[$lvl] ?? $lvl ?></span>
            <span class="badge bg-<?= $ok?'success':($rej?'danger':'secondary') ?>"><?= $ok?'معتمد':($rej?'مرفوض':'بانتظار') ?><?= !empty($a['acted_at']) ? ' — '.$a['acted_at'] : '' ?></span>
        </div>
        <?php endforeach; ?>
    </div>
    <div class="border-top mt-4 pt-3 text-center text-muted small">
        <i class="bi bi-clock me-1"></i><?php echo htmlspecialchars($expense['created_at'] ?? ''); ?>
    </div>
</div>
<?php
$html = ob_get_clean();

header('Content-Type: application/json');
echo json_encode(['success' => true, 'html' => $html]);
exit;
