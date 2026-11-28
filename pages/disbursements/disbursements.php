<?php
/**
 * نظام الصرفيات الموحّد — واجهة سندات الصرف
 */
require_once '../../config/config.php';
require_once '../../includes/helpers.php';
require_once '../../includes/DisbursementService.php';

checkPermission('disbursements', 'allow_view');

$action = $_GET['action'] ?? 'list';
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$msg = '';
$err = '';

// ==================== معالجة الطلبات ====================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        enforceCsrfToken();
        $postAction = $_POST['form_action'] ?? '';

        if ($postAction === 'create') {
            checkPermission('disbursements', 'allow_add');
            $res = mmcCreateDisbursement($pdo, $_POST, (int)($_SESSION['user_id'] ?? 0));
            if (!empty($_FILES['attachment']['tmp_name']) && is_uploaded_file($_FILES['attachment']['tmp_name'])) {
                $dir = APP_ROOT . '/uploads/disbursements';
                if (!is_dir($dir)) @mkdir($dir, 0755, true);
                $ext = strtolower(pathinfo($_FILES['attachment']['name'], PATHINFO_EXTENSION));
                if (in_array($ext, ['pdf', 'jpg', 'jpeg', 'png'], true) && $_FILES['attachment']['size'] <= 5242880) {
                    $path = $dir . '/DISB-' . $res['id'] . '.' . $ext;
                    if (move_uploaded_file($_FILES['attachment']['tmp_name'], $path)) {
                        $rel = 'uploads/disbursements/DISB-' . $res['id'] . '.' . $ext;
                        $pdo->prepare("UPDATE disbursements SET attachment_path=? WHERE id=?")->execute([$rel, $res['id']]);
                    }
                }
            }
            showMessage('success', 'أُنشئ سند الصرف ' . $res['voucher'] . ' — أضف الاعتمادات ثم نفّذه');
            header('Location: disbursements.php?action=view&id=' . $res['id']);
            exit;
        }

        if ($postAction === 'submit') {
            mmcSubmitDisbursement($pdo, (int)($_POST['id'] ?? 0), (int)($_SESSION['user_id'] ?? 0));
            showMessage('success', 'رُفع السند للاعتماد');
        } elseif ($postAction === 'decide') {
            if (!isAdminOrAccountant()) throw new RuntimeException('غير مصرح بالاعتماد');
            $r = mmcDecideDisbursement($pdo, (int)($_POST['id'] ?? 0), $_POST['level'] ?? '',
                (int)($_SESSION['user_id'] ?? 0), $_POST['decision'] ?? '', $_POST['note'] ?? '');
            showMessage('success', $r['status'] === 'APPROVED' ? 'تم اعتماد السند' : ($r['status'] === 'REJECTED' ? 'رُفض السند' : 'سُجّل القرار'));
        } elseif ($postAction === 'pay') {
            if (!isAdminOrAccountant()) throw new RuntimeException('غير مصرح بالتنفيذ');
            mmcPayDisbursement($pdo, (int)($_POST['id'] ?? 0), (int)($_SESSION['user_id'] ?? 0));
            showMessage('success', 'نُفّذ السند وسُجّل القيد المحاسبي');
        } elseif ($postAction === 'reverse') {
            if (!isAdminOrAccountant()) throw new RuntimeException('غير مصرح بالعكس');
            $r = mmcReverseDisbursement($pdo, (int)($_POST['id'] ?? 0), (int)($_SESSION['user_id'] ?? 0), $_POST['reason'] ?? '');
            showMessage('success', 'أُنشئ سند القيد العكسي ' . $r['reversal_voucher']);
        }
    } catch (Throwable $e) {
        showMessage('danger', 'تعذّر تنفيذ الطلب: ' . $e->getMessage());
    }
    header('Location: disbursements.php?action=' . ($action === 'view' ? 'view&id=' . $id : 'list'));
    exit;
}

// ==================== بيانات القوائم المساعدة ====================
$categories = $pdo->query("SELECT id, category_name_ar, category_name FROM expense_categories WHERE is_active=1 ORDER BY category_name_ar")->fetchAll(PDO::FETCH_ASSOC);
$costCenters = $pdo->query("SELECT id, name_ar FROM cost_centers WHERE is_active=1 ORDER BY name_ar")->fetchAll(PDO::FETCH_ASSOC);
$suppliers = $pdo->query("SELECT id, supplier_name_ar, supplier_name FROM suppliers WHERE is_active=1 ORDER BY supplier_name_ar LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);
$employees = $pdo->query("SELECT id, CONCAT(first_name,' ',last_name) name FROM employees WHERE deleted_at IS NULL ORDER BY first_name LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);
$patients = $pdo->query("SELECT id, CONCAT(first_name,' ',last_name) name, patient_number FROM patients WHERE deleted_at IS NULL ORDER BY first_name LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);
$methods = $pdo->query("SELECT method_code, method_name_ar FROM payment_methods WHERE is_active=1 ORDER BY sort_order")->fetchAll(PDO::FETCH_ASSOC);

include '../../includes/header.php';
?>

<div class="container-fluid py-3 px-3 px-md-4">
    <div class="page-header fade-in-up d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <h2><i class="bi bi-cash-stack me-2"></i> نظام الصرفيات الموحّد</h2>
            <p class="mb-0 small text-muted">سند صرف موحّد · اعتماد محاسب ومدير · قيود آلية · عكس رسمي بلا حذف</p>
        </div>
        <div class="d-flex gap-2">
            <a href="disbursements.php" class="btn btn-light"><i class="bi bi-list me-1"></i> السندات</a>
            <a href="disbursements.php?action=report" class="btn btn-light"><i class="bi bi-bar-chart me-1"></i> التقرير</a>
            <a href="disbursements.php?action=create" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i> سند صرف جديد</a>
        </div>
    </div>

    <?php if ($action === 'list'): ?>
        <?php
        $fType = $_GET['type'] ?? '';
        $fStatus = $_GET['status'] ?? '';
        $fFrom = $_GET['date_from'] ?? date('Y-m-01');
        $fTo = $_GET['date_to'] ?? date('Y-m-t');
        $where = ["deleted_at IS NULL", "voucher_date BETWEEN ? AND ?"];
        $params = [$fFrom, $fTo];
        if ($fType !== '') { $where[] = "voucher_type=?"; $params[] = $fType; }
        if ($fStatus !== '') { $where[] = "status=?"; $params[] = $fStatus; }
        $st = $pdo->prepare("SELECT * FROM disbursements WHERE " . implode(' AND ', $where) . " ORDER BY voucher_date DESC, id DESC");
        $st->execute($params);
        $list = $st->fetchAll(PDO::FETCH_ASSOC);
        $total = 0; foreach ($list as $r) { if (in_array($r['status'], ['PAID', 'APPROVED'], true)) $total += (float)$r['amount_in_base_currency']; }
        ?>
        <div class="card mb-3">
            <div class="card-body p-3">
                <form method="get" class="row g-2 align-items-end">
                    <div class="col-md-2"><label class="form-label small">من</label><input type="date" name="date_from" value="<?= htmlspecialchars($fFrom) ?>" class="form-control form-control-sm"></div>
                    <div class="col-md-2"><label class="form-label small">إلى</label><input type="date" name="date_to" value="<?= htmlspecialchars($fTo) ?>" class="form-control form-control-sm"></div>
                    <div class="col-md-3"><label class="form-label small">النوع</label>
                        <select name="type" class="form-select form-select-sm"><option value="">الكل</option>
                        <?php foreach (mmcDisbursementTypes() as $k => $v): ?>
                            <option value="<?= $k ?>" <?= $fType === $k ? 'selected' : '' ?>><?= $v['label'] ?></option>
                        <?php endforeach; ?></select>
                    </div>
                    <div class="col-md-2"><label class="form-label small">الحالة</label>
                        <select name="status" class="form-select form-select-sm"><option value="">الكل</option>
                        <?php foreach (['DRAFT','PENDING_APPROVAL','APPROVED','REJECTED','PAID','REVERSED'] as $s): ?>
                            <option value="<?= $s ?>" <?= $fStatus === $s ? 'selected' : '' ?>><?= mmcDisbursementStatusLabel($s) ?></option>
                        <?php endforeach; ?></select>
                    </div>
                    <div class="col-md-3"><button class="btn btn-sm btn-primary w-100"><i class="bi bi-funnel me-1"></i> تصفية</button></div>
                </form>
            </div>
        </div>

        <div class="stats-grid mb-3">
            <div class="stat-card"><div class="stat-value"><?= count($list) ?></div><div class="stat-label">عدد السندات</div></div>
            <div class="stat-card"><div class="stat-value text-info"><?= number_format($total, 2) ?> USD</div><div class="stat-label">إجمالي المُعتمد/المُنفَّذ</div></div>
        </div>

        <div class="card">
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead><tr><th>رقم السند</th><th>النوع</th><th>المستفيد</th><th>المبلغ</th><th>التاريخ</th><th>الحالة</th><th>مرجع تنفيذي</th><th></th></tr></thead>
                    <tbody>
                    <?php if (!$list): ?><tr><td colspan="8" class="text-center py-4 text-muted">لا توجد سندات</td></tr><?php endif; ?>
                    <?php foreach ($list as $r): ?>
                        <tr>
                            <td><a href="disbursements.php?action=view&id=<?= (int)$r['id'] ?>" class="fw-bold"><i class="bi <?= mmcDisbursementTypes()[$r['voucher_type']]['icon'] ?? '' ?> me-1"></i><?= htmlspecialchars($r['voucher_number']) ?></a></td>
                            <td><?= mmcDisbursementTypeLabel($r['voucher_type']) ?></td>
                            <td><?= htmlspecialchars($r['beneficiary'] ?? '—') ?></td>
                            <td class="fw-bold"><?= number_format((float)$r['amount_in_base_currency'], 2) ?> USD</td>
                            <td><?= htmlspecialchars($r['voucher_date']) ?></td>
                            <td><span class="badge bg-<?= match($r['status']) { 'PAID'=>'success','APPROVED'=>'primary','PENDING_APPROVAL'=>'warning','REJECTED'=>'danger','REVERSED'=>'secondary',default=>'light' } ?>"><?= mmcDisbursementStatusLabel($r['status']) ?></span></td>
                            <td><small class="text-muted"><?= $r['legacy_table'] ? htmlspecialchars($r['legacy_table'] . ' #' . $r['legacy_id']) : '—' ?></small></td>
                            <td><a href="disbursements.php?action=view&id=<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline-secondary">عرض</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

    <?php elseif ($action === 'create'): ?>
        <div class="card">
            <div class="card-header bg-white py-3 fw-bold"><i class="bi bi-plus-circle me-2"></i> سند صرف جديد</div>
            <div class="card-body p-4">
                <form method="post" enctype="multipart/form-data">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                    <input type="hidden" name="form_action" value="create">
                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label fw-bold">نوع الصرف *</label>
                            <select name="voucher_type" id="voucher_type" class="form-select" required>
                                <?php foreach (mmcDisbursementTypes() as $k => $v): ?><option value="<?= $k ?>"><?= $v['label'] ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4"><label class="form-label fw-bold">المستفيد *</label><input name="beneficiary" class="form-control" required maxlength="200" placeholder="اسم المريض/المورد/الموظف أو جهة الصرف"></div>
                        <div class="col-md-4"><label class="form-label fw-bold">تاريخ السند *</label><input type="date" name="voucher_date" value="<?= date('Y-m-d') ?>" class="form-control" required></div>

                        <div class="col-md-3"><label class="form-label fw-bold">المبلغ *</label><input type="number" step="0.0001" min="0.0001" name="amount" class="form-control" required></div>
                        <div class="col-md-2"><label class="form-label fw-bold">العملة</label><input name="currency" value="USD" class="form-control"></div>
                        <div class="col-md-2"><label class="form-label fw-bold">سعر الصرف</label><input type="number" step="0.000001" min="0.000001" name="exchange_rate" value="1" class="form-control"></div>
                        <div class="col-md-2"><label class="form-label fw-bold">طريقة الدفع</label>
                            <select name="payment_method" class="form-select">
                                <?php foreach ($methods as $m): ?><option value="<?= htmlspecialchars($m['method_code']) ?>"><?= htmlspecialchars($m['method_name_ar'] ?? $m['method_code']) ?></option><?php endforeach; ?>
                                <option value="SHAM_CASH">شام كاش</option>
                            </select>
                        </div>
                        <div class="col-md-3"><label class="form-label fw-bold">رقم الإيصال/المرجع</label><input name="receipt_number" class="form-control"></div>

                        <div class="col-md-6" id="grp_category"><label class="form-label">تصنيف المصروف</label><select name="expense_category_id" class="form-select"><option value="">—</option><?php foreach ($categories as $c): ?><option value="<?= (int)$c['id'] ?>"><?= htmlspecialchars($c['category_name_ar'] ?: $c['category_name']) ?></option><?php endforeach; ?></select></div>
                        <div class="col-md-6" id="grp_cost"><label class="form-label">مركز التكلفة</label><select name="cost_center_id" class="form-select"><option value="">—</option><?php foreach ($costCenters as $c): ?><option value="<?= (int)$c['id'] ?>"><?= htmlspecialchars($c['name_ar']) ?></option><?php endforeach; ?></select></div>

                        <div class="col-md-6 d-none" id="grp_supplier"><label class="form-label">المورد</label><select name="supplier_id" class="form-select"><option value="">—</option><?php foreach ($suppliers as $s): ?><option value="<?= (int)$s['id'] ?>"><?= htmlspecialchars($s['supplier_name_ar'] ?: $s['supplier_name']) ?></option><?php endforeach; ?></select></div>
                        <div class="col-md-6 d-none" id="grp_patient"><label class="form-label">المريض</label><select name="patient_id" class="form-select"><option value="">—</option><?php foreach ($patients as $p): ?><option value="<?= (int)$p['id'] ?>"><?= htmlspecialchars($p['name'] . ' (' . $p['patient_number'] . ')') ?></option><?php endforeach; ?></select></div>
                        <div class="col-md-6 d-none" id="grp_invoice"><label class="form-label">رقم الفاتورة (ID)</label><input type="number" name="invoice_id" class="form-control" placeholder="مثال: 7593"></div>
                        <div class="col-md-6 d-none" id="grp_salary"><label class="form-label">سجل الراتب (ID)</label><input type="number" name="source_id" class="form-control" placeholder="معرّف salary_payments"></div>

                        <div class="col-md-8"><label class="form-label">البيان</label><input name="description" class="form-control"></div>
                        <div class="col-md-4"><label class="form-label">المرفقة (pdf/jpg/png ≤ 5MB)</label><input type="file" name="attachment" class="form-control" accept=".pdf,.jpg,.jpeg,.png"></div>
                        <div class="col-12"><label class="form-label">ملاحظات</label><textarea name="notes" rows="2" class="form-control"></textarea></div>
                    </div>
                    <div class="mt-4 d-flex gap-2">
                        <button class="btn btn-primary"><i class="bi bi-save me-1"></i> إنشاء السند</button>
                        <a href="disbursements.php" class="btn btn-light">إلغاء</a>
                    </div>
                </form>
            </div>
        </div>
        <script>
        (function(){
            const t=document.getElementById('voucher_type');
            const map={
              OPERATING_EXPENSE:['grp_category','grp_cost'],
              SUPPLIER_PAYMENT:['grp_supplier','grp_cost'],
              PATIENT_REFUND:['grp_patient'],
              INVOICE_SURPLUS:['grp_invoice','grp_patient'],
              SALARY_PAYMENT:['grp_salary']
            };
            function refresh(){
              ['grp_category','grp_cost','grp_supplier','grp_patient','grp_invoice','grp_salary'].forEach(function(id){
                document.getElementById(id).classList.add('d-none');
              });
              (map[t.value]||[]).forEach(function(id){ document.getElementById(id).classList.remove('d-none'); });
            }
            t.addEventListener('change',refresh); refresh();
        })();
        </script>

    <?php elseif ($action === 'view'):
        $d = mmcGetDisbursement($pdo, $id);
        if (!$d): ?>
            <div class="alert alert-warning">السند غير موجود</div>
        <?php else:
        $approvals = mmcGetDisbursementApprovals($pdo, $id);
        $journal = mmcGetDisbursementJournal($pdo, $id);
        $revJournal = $d['reversing_voucher_id'] ? mmcGetDisbursementJournal($pdo, (int)$d['reversing_voucher_id'], true) : [];
        $threshold = (float)(getSystemSetting('expense_gm_threshold', 'financial', 1000) ?: 1000);
        $needGM = (float)$d['amount_in_base_currency'] >= $threshold;
        ?>
        <div class="card mb-3">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                <span class="fw-bold"><i class="bi <?= mmcDisbursementTypes()[$d['voucher_type']]['icon'] ?? '' ?> me-2"></i><?= htmlspecialchars($d['voucher_number']) ?>
                <span class="badge bg-<?= match($d['status']) { 'PAID'=>'success','APPROVED'=>'primary','PENDING_APPROVAL'=>'warning','REJECTED'=>'danger','REVERSED'=>'secondary',default=>'light' } ?> ms-2"><?= mmcDisbursementStatusLabel($d['status']) ?></span></span>
                <span class="text-muted small">أُنشئ بواسطة مستخدم #<?= (int)$d['requested_by'] ?> في <?= htmlspecialchars($d['created_at']) ?></span>
            </div>
            <div class="card-body p-4">
                <div class="row g-3">
                    <div class="col-md-3"><small class="text-muted">النوع</small><div class="fw-bold"><?= mmcDisbursementTypeLabel($d['voucher_type']) ?></div></div>
                    <div class="col-md-3"><small class="text-muted">المستفيد</small><div class="fw-bold"><?= htmlspecialchars($d['beneficiary'] ?? '—') ?></div></div>
                    <div class="col-md-3"><small class="text-muted">المبلغ</small><div class="fw-bold text-info"><?= number_format((float)$d['amount'], 4) ?> <?= htmlspecialchars($d['currency']) ?></div></div>
                    <div class="col-md-3"><small class="text-muted">المعادل USD</small><div class="fw-bold text-info"><?= number_format((float)$d['amount_in_base_currency'], 2) ?></div></div>
                    <div class="col-md-3"><small class="text-muted">التاريخ</small><div><?= htmlspecialchars($d['voucher_date']) ?></div></div>
                    <div class="col-md-3"><small class="text-muted">طريقة الدفع</small><div><?= htmlspecialchars($d['payment_method']) ?></div></div>
                    <div class="col-md-3"><small class="text-muted">سعر الصرف</small><div><?= htmlspecialchars($d['exchange_rate']) ?></div></div>
                    <div class="col-md-3"><small class="text-muted">المرجع التنفيذي</small><div><?= $d['legacy_table'] ? htmlspecialchars($d['legacy_table'] . ' #' . $d['legacy_id']) : '—' ?></div></div>
                    <div class="col-12"><small class="text-muted">البيان</small><div><?= htmlspecialchars($d['description'] ?? '—') ?></div></div>
                    <?php if (!empty($d['notes'])): ?><div class="col-12"><small class="text-muted">ملاحظات</small><div><?= nl2br(htmlspecialchars($d['notes'])) ?></div></div><?php endif; ?>
                    <?php if (!empty($d['attachment_path'])): ?><div class="col-12"><a href="../../<?= htmlspecialchars($d['attachment_path']) ?>" target="_blank"><i class="bi bi-paperclip me-1"></i> المرفقة</a></div><?php endif; ?>
                </div>

                <div class="mt-4 d-flex flex-wrap gap-2 no-print">
                    <?php if ($d['status'] === 'DRAFT'): ?>
                    <form method="post" onsubmit="return confirm('رفع السند للاعتماد؟');">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>"><input type="hidden" name="form_action" value="submit"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                        <button class="btn btn-warning"><i class="bi bi-send me-1"></i> رفع للاعتماد</button>
                    </form>
                    <?php endif; ?>

                    <?php if ($d['status'] === 'PENDING_APPROVAL' && isAdminOrAccountant()): ?>
                        <?php foreach (($approvals ?: []) as $ap): if ($ap['action'] !== 'PENDING') continue; ?>
                        <div class="border rounded p-2">
                            <div class="small mb-1">اعتماد <?= $ap['level'] === 'ACCOUNTANT' ? 'المحاسب' : 'المدير العام' ?></div>
                            <form method="post" class="d-flex gap-1">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>"><input type="hidden" name="form_action" value="decide"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>"><input type="hidden" name="level" value="<?= htmlspecialchars($ap['level']) ?>">
                                <input name="note" class="form-control form-control-sm" placeholder="ملاحظة (اختياري)">
                                <button name="decision" value="APPROVED" class="btn btn-sm btn-success">اعتماد</button>
                                <button name="decision" value="REJECTED" class="btn btn-sm btn-danger">رفض</button>
                            </form>
                        </div>
                        <?php endforeach; ?>
                    <?php endif; ?>

                    <?php if ($d['status'] === 'APPROVED' && isAdminOrAccountant()): ?>
                    <form method="post" onsubmit="return confirm('تنفيذ الصرف وتسجيل القيد المحاسبي؟');">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>"><input type="hidden" name="form_action" value="pay"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                        <button class="btn btn-success"><i class="bi bi-check2-circle me-1"></i> تنفيذ الصرف</button>
                    </form>
                    <?php endif; ?>

                    <?php if ($d['status'] === 'PAID' && isAdminOrAccountant()): ?>
                    <form method="post" class="d-flex gap-1" onsubmit="return confirm('سيُنشأ سند قيد عكسي ويُلغى الأثر النقدي. متابعة؟');">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>"><input type="hidden" name="form_action" value="reverse"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
                        <input name="reason" class="form-control form-control-sm" placeholder="سبب العكس" required>
                        <button class="btn btn-outline-danger"><i class="bi bi-arrow-counterclockwise me-1"></i> عكس بسند قيد عكسي</button>
                    </form>
                    <?php endif; ?>
                    <a href="disbursements.php?action=print&id=<?= (int)$d['id'] ?>" target="_blank" class="btn btn-light"><i class="bi bi-printer me-1"></i> طباعة</a>
                </div>
            </div>
        </div>

        <div class="row g-3">
            <div class="col-md-6">
                <div class="card h-100"><div class="card-header bg-white fw-bold py-3">سلسلة الاعتماد <?= $needGM ? '(مطلوب مدير عام)' : '' ?></div>
                    <div class="card-body p-3">
                        <table class="table table-sm mb-0"><thead><tr><th>المستوى</th><th>القرار</th><th>المستخدم</th><th>الوقت</th><th>ملاحظة</th></tr></thead><tbody>
                        <?php if (!$approvals): ?><tr><td colspan="5" class="text-muted">لم يُرفع للاعتماد بعد</td></tr><?php endif; ?>
                        <?php foreach ($approvals as $ap): ?><tr>
                            <td><?= $ap['level'] === 'ACCOUNTANT' ? 'محاسب' : 'مدير عام' ?></td>
                            <td><span class="badge bg-<?= $ap['action']==='APPROVED'?'success':($ap['action']==='REJECTED'?'danger':'warning') ?>"><?= match($ap['action']){'APPROVED'=>'معتمد','REJECTED'=>'مرفوض',default=>'قيد الانتظار'} ?></span></td>
                            <td><?= htmlspecialchars($ap['user_name'] ?? ('#' . $ap['user_id'])) ?></td>
                            <td><?= htmlspecialchars($ap['acted_at'] ?? '—') ?></td>
                            <td><?= htmlspecialchars($ap['note'] ?? '—') ?></td>
                        </tr><?php endforeach; ?>
                        </tbody></table>
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card h-100"><div class="card-header bg-white fw-bold py-3">القيد المحاسبي</div>
                    <div class="card-body p-3">
                        <table class="table table-sm mb-0"><thead><tr><th>النوع</th><th>المبلغ</th><th>البيان</th></tr></thead><tbody>
                        <?php foreach (array_merge($journal, $revJournal) as $e): ?><tr>
                            <td><span class="badge bg-<?= $e['entry_type']==='DEBIT'?'primary':'info' ?>"><?= $e['entry_type']==='DEBIT'?'مدين':'دائن' ?></span></td>
                            <td><?= number_format((float)$e['amount'], 2) ?></td>
                            <td><small><?= htmlspecialchars($e['description']) ?></small></td>
                        </tr><?php endforeach; ?>
                        <?php if (!$journal && !$revJournal): ?><tr><td colspan="3" class="text-muted">لم يُسجَّل قيد بعد (قبل التنفيذ)</td></tr><?php endif; ?>
                        </tbody></table>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>

    <?php elseif ($action === 'report'):
        $fFrom = $_GET['date_from'] ?? date('Y-m-01');
        $fTo = $_GET['date_to'] ?? date('Y-m-t');
        $summary = mmcDisbursementSummary($pdo, $fFrom, $fTo);
        $grand = 0; foreach ($summary as $s) { $grand += $s['total']; }
        $st = $pdo->prepare("SELECT * FROM disbursements WHERE deleted_at IS NULL AND status='PAID' AND voucher_date BETWEEN ? AND ? ORDER BY voucher_date DESC LIMIT 200");
        $st->execute([$fFrom, $fTo]);
        $paidRows = $st->fetchAll(PDO::FETCH_ASSOC);
        ?>
        <div class="card mb-3"><div class="card-body p-3">
            <form method="get" class="row g-2 align-items-end">
                <input type="hidden" name="action" value="report">
                <div class="col-md-3"><label class="form-label small">من</label><input type="date" name="date_from" value="<?= htmlspecialchars($fFrom) ?>" class="form-control form-control-sm"></div>
                <div class="col-md-3"><label class="form-label small">إلى</label><input type="date" name="date_to" value="<?= htmlspecialchars($fTo) ?>" class="form-control form-control-sm"></div>
                <div class="col-md-3"><button class="btn btn-sm btn-primary">عرض</button></div>
            </form>
        </div></div>
        <div class="stats-grid mb-3">
            <div class="stat-card"><div class="stat-value"><?= number_format($grand, 2) ?> USD</div><div class="stat-label">إجمالي الصرف المُنفَّذ</div></div>
            <div class="stat-card"><div class="stat-value"><?= array_sum(array_column($summary, 'count')) ?></div><div class="stat-label">عدد السندات المُنفَّذة</div></div>
        </div>
        <div class="card mb-3"><div class="table-responsive"><table class="table table-sm mb-0">
            <thead><tr><th>النوع</th><th>العدد</th><th>الإجمالي (USD)</th><th>النسبة</th></tr></thead><tbody>
            <?php foreach ($summary as $type => $s): ?>
            <tr><td><?= mmcDisbursementTypeLabel($type) ?></td><td><?= $s['count'] ?></td><td><?= number_format($s['total'],2) ?></td>
                <td><?= $grand > 0 ? number_format($s['total']/$grand*100,1) : '0' ?>%</td></tr>
            <?php endforeach; ?>
            <?php if (!$summary): ?><tr><td colspan="4" class="text-center text-muted">لا توجد صرفيات في الفترة</td></tr><?php endif; ?>
            </tbody></table></div></div>
        <div class="card"><div class="table-responsive"><table class="table table-sm table-hover mb-0">
            <thead><tr><th>السند</th><th>النوع</th><th>المستفيد</th><th>المبلغ</th><th>التاريخ</th></tr></thead><tbody>
            <?php foreach ($paidRows as $r): ?><tr>
                <td><a href="disbursements.php?action=view&id=<?= (int)$r['id'] ?>"><?= htmlspecialchars($r['voucher_number']) ?></a></td>
                <td><?= mmcDisbursementTypeLabel($r['voucher_type']) ?></td>
                <td><?= htmlspecialchars($r['beneficiary'] ?? '—') ?></td>
                <td><?= number_format((float)$r['amount_in_base_currency'],2) ?></td>
                <td><?= htmlspecialchars($r['voucher_date']) ?></td>
            </tr><?php endforeach; ?>
            </tbody></table></div></div>

    <?php elseif ($action === 'print'):
        $d = mmcGetDisbursement($pdo, $id);
        if (!$d) { echo '<div class="alert alert-warning">السند غير موجود</div>'; }
        else { ?>
        <div class="card p-4" style="max-width:800px;margin:auto">
            <div class="text-center mb-4"><h3><?= getClinicDisplayName() ?></h3><h5>سند صرف — <?= mmcDisbursementTypeLabel($d['voucher_type']) ?></h5></div>
            <table class="table table-bordered">
                <tr><th>رقم السند</th><td><?= htmlspecialchars($d['voucher_number']) ?></td><th>التاريخ</th><td><?= htmlspecialchars($d['voucher_date']) ?></td></tr>
                <tr><th>المستفيد</th><td colspan="3"><?= htmlspecialchars($d['beneficiary'] ?? '—') ?></td></tr>
                <tr><th>المبلغ</th><td><?= number_format((float)$d['amount'],4) ?> <?= htmlspecialchars($d['currency']) ?></td><th>المعادل USD</th><td><?= number_format((float)$d['amount_in_base_currency'],2) ?></td></tr>
                <tr><th>البيان</th><td colspan="3"><?= htmlspecialchars($d['description'] ?? '—') ?></td></tr>
                <tr><th>طريقة الدفع</th><td><?= htmlspecialchars($d['payment_method']) ?></td><th>الحالة</th><td><?= mmcDisbursementStatusLabel($d['status']) ?></td></tr>
            </table>
            <div class="mt-5 d-flex justify-content-between"><span> المستلم: ........................</span><span>المحاسب: ........................</span><span>المدير: ........................</span></div>
        </div>
        <?php }
    endif; ?>
</div>

<?php include '../../includes/footer.php'; ?>
