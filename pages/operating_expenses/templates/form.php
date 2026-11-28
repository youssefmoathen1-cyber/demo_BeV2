<?php
/**
 * نموذج تسجيل/تعديل مصروف تشغيلي — مبسط (صفحة واحدة، أقسام قابلة للطي)
 * المتغيرات: $pdo $isEdit $expense $expenseId $allCategories $costCenters
 */
$docTypes = expense_doc_types();
$ccyList  = ['USD','SYP','TRY','EUR','SAR','AED'];
$v        = fn($k, $d = '') => htmlspecialchars((string)($expense[$k] ?? $d));
$attCount = $isEdit ? count(expense_attachments($pdo, 'operating_expenses', (int)$expenseId)) : 0;
?>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/oe.css">
<div class="row"><div class="col-lg-9 mx-auto">

<form method="post" id="expForm" enctype="multipart/form-data"
      data-edit="<?= $isEdit ? 1 : 0 ?>"
      onsubmit="return validateExpForm()">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
    <input type="hidden" name="action" value="<?= $isEdit ? 'edit' : 'add' ?>">
    <?php if ($isEdit): ?><input type="hidden" name="id" value="<?= (int)$expenseId ?>"><?php endif; ?>

    <div class="oe-formcard mb-4">
        <div class="oe-formhead d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <h5 class="mb-0 fw-bold"><i class="bi bi-receipt-cutoff me-2"></i>
                    <?= $isEdit ? 'تعديل مصروف ' . htmlspecialchars($expense['expense_number'] ?? '') : 'تسجيل مصروف جديد' ?></h5>
                <small style="opacity:.85">الحقول المعلّمة * مطلوبة</small>
            </div>
            <div class="text-center">
                <div class="oe-ring r-red" id="liveRing" style="--p:0;background:conic-gradient(currentColor calc(var(--p)*1%), rgba(255,255,255,.25) 0)"><span id="livePct">0%</span></div>
                <small style="opacity:.85;font-size:.65rem">اكتمال</small>
            </div>
        </div>

        <!-- ===== أساسيات ===== -->
        <div class="p-3 p-md-4">
            <h6 class="oe-sect mb-3 mt-0" style="border-top:none;padding-top:0"><i class="bi bi-card-list me-1"></i>الأساسيات</h6>
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label oe-req">تاريخ المصروف</label>
                    <input type="date" name="expense_date" class="form-control" required value="<?= $v('expense_date', date('Y-m-d')) ?>">
                </div>
                <div class="col-md-8">
                    <label class="form-label oe-req">الفئة</label>
                    <select name="expense_category_id" class="form-select" required>
                        <option value="">— اختر فئة —</option>
                        <?php foreach ($allCategories as $cat): ?>
                        <option value="<?= (int)$cat['id'] ?>" <?= ($expense['expense_category_id'] ?? '') == $cat['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($cat['category_name_ar']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-4">
                    <label class="form-label oe-req">المبلغ</label>
                    <input type="number" step="0.01" min="0.01" name="amount" id="amountInput" class="form-control" required
                           value="<?= $v('amount') ?>" oninput="calcVat(); liveComplete()">
                </div>
                <div class="col-md-2">
                    <label class="form-label">العملة</label>
                    <select name="currency" class="form-select">
                        <?php foreach ($ccyList as $cy): ?>
                        <option <?= ($expense['currency'] ?? 'USD') === $cy ? 'selected' : '' ?>><?= $cy ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label oe-req">المستفيد</label>
                    <input type="text" name="beneficiary" class="form-control" maxlength="200" required
                           value="<?= $v('beneficiary') ?>" placeholder="مورد / موظف / جهة" oninput="liveComplete()">
                </div>

                <div class="col-12">
                    <label class="form-label oe-req">الوصف</label>
                    <textarea name="description_ar" class="form-control" rows="2" required
                          placeholder="مثال: شراء مستلزمات مكتبية لشهر 2026" oninput="liveComplete()"><?= $v('description_ar') ?></textarea>
                </div>
            </div>

            <!-- ===== الدفع ===== -->
            <h6 class="oe-sect"><i class="bi bi-wallet2 me-1"></i> الدفع</h6>
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label">طريقة الدفع</label>
                    <select name="payment_method" id="pmSelect" class="form-select">
                        <?php foreach (['CASH'=>'نقداً','CREDIT_CARD'=>'بطاقة ائتمان','BANK_TRANSFER'=>'تحويل بنكي','CHECK'=>'شيك','MOBILE_WALLET'=>'محفظة إلكترونية','SHAM_CASH'=>'شام كاش'] as $mk => $mv): ?>
                        <option value="<?= $mk ?>" <?= ($expense['payment_method'] ?? 'CASH') === $mk ? 'selected' : '' ?>><?= $mv ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4 bank-f d-none">
                    <label class="form-label">رقم مرجع/إيصال</label>
                    <input type="text" name="reference_number" class="form-control" value="<?= $v('reference_number') ?>">
                </div>
                <div class="col-md-4 bank-f d-none">
                    <label class="form-label">حساب بنكي</label>
                    <input type="text" name="bank_account" class="form-control" maxlength="60" value="<?= $v('bank_account') ?>">
                </div>
                <div class="col-md-4 check-f d-none">
                    <label class="form-label">رقم الشيك</label>
                    <input type="text" name="receipt_number" class="form-control" value="<?= $v('receipt_number') ?>">
                </div>
            </div>

            <!-- ===== متقدم (قابل للطي) ===== -->
            <details class="mt-3" <?= ($isEdit && (($expense['tax_rate'] ?? 0) > 0 || !empty($expense['cost_center_id']) || !empty($expense['due_date']) || !empty($expense['accrual_type']) && $expense['accrual_type'] !== 'CURRENT')) ? 'open' : '' ?>>
                <summary class="oe-sect mb-2" style="cursor:pointer;list-style:none"><i class="bi bi-sliders me-1"></i> خيارات متقدمة (ضريبة، مركز تكلفة، استحقاق، مرفقات، اعتماد)</summary>
                <div class="row g-3 mt-1">
                    <div class="col-md-3">
                        <label class="form-label">نسبة الضريبة (VAT) %</label>
                        <input type="number" step="0.01" min="0" max="100" name="tax_rate" id="taxRateInput" class="form-control"
                               value="<?= $v('tax_rate') ?>" placeholder="0" oninput="calcVat(); liveComplete()">
                        <small class="oe-hint" id="vatPreview"></small>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">تاريخ الاستحقاق</label>
                        <input type="date" name="due_date" class="form-control" value="<?= $v('due_date') ?>">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">مركز التكلفة (القسم)</label>
                        <select name="department_id" class="form-select">
                            <option value="">— اختر قسم —</option>
                            <?php foreach ($costCenters as $cc): ?>
                            <option value="<?= (int)$cc['id'] ?>" <?= ($expense['department_id'] ?? '') == $cc['id'] ? 'selected' : '' ?>>
                                <?= htmlspecialchars($cc['department_name'] ?? '') ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label">نوع الاستحقاق</label>
                        <select name="accrual_type" class="form-select" onchange="toggleAccrual(this.value)">
                            <?php foreach (['CURRENT'=>'جاري','PREPAID'=>'مدفوع مقدماً','ACCRUED'=>'مستحق'] as $ak => $av): ?>
                            <option value="<?= $ak ?>" <?= ($expense['accrual_type'] ?? 'CURRENT') === $ak ? 'selected' : '' ?>><?= $av ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-3 accrual-period <?= ($expense['accrual_type'] ?? 'CURRENT') === 'CURRENT' ? 'd-none' : '' ?>">
                        <label class="form-label">من</label><input type="date" name="period_from" class="form-control" value="<?= $v('period_from') ?>">
                    </div>
                    <div class="col-md-3 accrual-period <?= ($expense['accrual_type'] ?? 'CURRENT') === 'CURRENT' ? 'd-none' : '' ?>">
                        <label class="form-label">إلى</label><input type="date" name="period_to" class="form-control" value="<?= $v('period_to') ?>">
                    </div>

                    <div class="col-12">
                        <label class="form-label">مرفقات (اختياري)</label>
                        <input type="file" name="attachment_files[]" class="form-control form-control-sm mb-1"
                               accept=".jpg,.jpeg,.png,.webp,.pdf,.doc,.docx,.xls,.xlsx" onchange="liveComplete()">
                        <small class="oe-hint">يمكن إضافة المزيد بعد الحفظ. حد أقصى 30% من مساحة التخزين.</small>
                    </div>

                    <div class="col-12">
                        <label class="form-label">ملاحظة اعتماد (اختياري)</label>
                        <textarea name="approval_note" class="form-control" rows="2" placeholder="ملاحظة للمعتمدين"><?= $v('approval_note') ?></textarea>
                    </div>
                </div>
            </details>

            <div class="d-flex justify-content-between align-items-center mt-4 pt-3 border-top">
                <a href="operating_expenses.php" class="toolbar-btn-modern tb-ghost">إلغاء</a>
                <button type="submit" id="submitBtn" class="toolbar-btn-modern tb-danger">
                    <i class="fas fa-save ms-1"></i> <?= $isEdit ? 'حفظ التعديلات' : 'حفظ المصروف' ?>
                </button>
            </div>
        </div>
    </div>
</form>
</div>

<script>
const DOC_TYPES = <?= json_encode($docTypes, JSON_UNESCAPED_UNICODE) ?>;
function toggleAccrual(v){ document.querySelectorAll('.accrual-period').forEach(e=>e.classList.toggle('d-none', v==='CURRENT')); }
const pmSel = document.getElementById('pmSelect');
if (pmSel) {
    const syncPM = () => {
        document.querySelectorAll('.bank-f').forEach(e=>e.classList.toggle('d-none', pmSel.value!=='BANK_TRANSFER'));
        document.querySelectorAll('.check-f').forEach(e=>e.classList.toggle('d-none', pmSel.value!=='CHECK'));
    };
    pmSel.addEventListener('change', syncPM); syncPM();
}
function calcVat(){
    const amt = parseFloat(document.getElementById('amountInput').value || 0);
    const rate = parseFloat(document.getElementById('taxRateInput').value || 0);
    const pv = document.getElementById('vatPreview');
    if (rate > 0 && amt > 0) { const vat = Math.round(amt*rate/(100+rate)*100)/100; pv.textContent = `VAT: ${vat.toLocaleString()} (صافي: ${(amt-vat).toLocaleString()})`; }
    else if (pv) pv.textContent = '';
    liveComplete();
}
function liveComplete(){
    const ring = document.getElementById('liveRing'), pctEl = document.getElementById('livePct');
    if (!ring || !pctEl) return;
    let p = 0;
    const dateOk = !!document.querySelector('[name=expense_date]').value;
    const amtOk = +document.getElementById('amountInput').value > 0;
    const catOk = !!document.querySelector('[name=expense_category_id]').value;
    const benOk = document.querySelector('[name=beneficiary]').value.trim() !== '';
    const descOk = document.querySelector('[name=description_ar]').value.trim() !== '';
    if (dateOk && amtOk && catOk && benOk && descOk) p += 70;
    if (document.querySelector('input[type=file]').files.length > 0) p += 30;
    ring.style.setProperty('--p', p); pctEl.textContent = p + '%';
    ring.className = 'oe-ring ' + (p >= 100 ? 'r-green' : (p >= 70 ? 'r-amber' : 'r-red'));
}
function validateExpForm(){ return confirm('هل تؤكد حفظ المصروف؟'); }
document.addEventListener('input', e=>{ if (e.target.closest('#expForm')) liveComplete(); });
document.addEventListener('DOMContentLoaded', liveComplete);
</script>
