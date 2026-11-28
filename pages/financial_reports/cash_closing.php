<?php
/**
 * إقفال الحركة المالية لصندوق اليومية
 */
require_once '../../config/config.php';
require_once '../../includes/helpers.php';
require_once '../../includes/CashClosingService.php';

checkPermission('cash_closing', 'allow_view');

$date = $_GET['date'] ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$date)) $date = date('Y-m-d');
$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        enforceCsrfToken();
        $action = $_POST['form_action'] ?? '';
        $postDate = $_POST['closing_date'] ?? $date;
        if ($action === 'save') {
            checkPermission('cash_closing', 'allow_add');
            $lines = [];
            foreach (($_POST['lines'] ?? []) as $key => $val) {
                [$direction, $currency, $method] = explode('|', $key, 3) + [ '', '', '' ];
                $lines[] = [
                    'direction' => $direction, 'currency' => $currency, 'payment_method' => $method,
                    'counted_amount' => $val,
                    'notes' => $_POST['line_notes'][$key] ?? null,
                ];
            }
            $r = mmcCashClosingSave($pdo, $postDate, $lines, $_POST['notes'] ?? '', $_POST['discrepancy_reason'] ?? '', (int)($_SESSION['user_id'] ?? 0));
            showMessage('success', 'حُفظ إقفال يوم ' . $postDate . ' — الفرق: ' . number_format($r['variance'], 2) . ' USD');
        } elseif (in_array($action, ['REVIEWED', 'CLOSED', 'REOPENED', 'DRAFT'], true)) {
            if (!isAdminOrAccountant()) throw new RuntimeException('غير مصرح بتغيير حالة الإقفال');
            mmcCashClosingStatus($pdo, $postDate, $action, (int)($_SESSION['user_id'] ?? 0), $_POST['status_reason'] ?? '');
            showMessage('success', 'أُضيفت حالة الإقفال: ' . mmcCashClosingStatusLabel($action));
        }
        if (!empty($_FILES['attachment']['tmp_name']) && is_uploaded_file($_FILES['attachment']['tmp_name'])) {
            $closing = mmcCashClosingGet($pdo, $postDate);
            if ($closing) {
                $dir = APP_ROOT . '/uploads/cash_closings';
                if (!is_dir($dir)) @mkdir($dir, 0755, true);
                $ext = strtolower(pathinfo($_FILES['attachment']['name'], PATHINFO_EXTENSION));
                if (in_array($ext, ['pdf', 'jpg', 'jpeg', 'png'], true) && $_FILES['attachment']['size'] <= 5242880) {
                    $path = $dir . '/CLOSE-' . (int)$closing['id'] . '.' . $ext;
                    if (move_uploaded_file($_FILES['attachment']['tmp_name'], $path)) {
                        $rel = 'uploads/cash_closings/CLOSE-' . (int)$closing['id'] . '.' . $ext;
                        $pdo->prepare("UPDATE cash_closings SET attachment_path=? WHERE id=?")->execute([$rel, (int)$closing['id']]);
                    }
                }
            }
        }
    } catch (Throwable $e) {
        showMessage('danger', 'تعذّر تنفيذ الطلب: ' . $e->getMessage());
    }
    header('Location: cash_closing.php?date=' . urlencode($postDate));
    exit;
}

$closing = mmcCashClosingGet($pdo, $date);
$expected = mmcCashClosingExpected($pdo, $date);
$history = mmcCashClosingHistory($pdo, 30);
$opening = $closing ? (float)$closing['opening_balance'] : mmcCashOpeningBalance($pdo, $date);

// دمج المتوقع مع العدّ المحفوظ
$countedMap = [];
foreach (($closing['lines'] ?? []) as $l) {
    $countedMap[$l['direction'] . '|' . $l['currency'] . '|' . $l['payment_method']] = $l;
}
$viewLines = [];
foreach ($expected['lines'] as $l) {
    $key = $l['direction'] . '|' . $l['currency'] . '|' . $l['payment_method'];
    $l['key'] = $key;
    $l['counted_amount'] = $countedMap[$key]['counted_amount'] ?? null;
    $l['notes'] = $countedMap[$key]['notes'] ?? null;
    $viewLines[] = $l;
}

$status = $closing['status'] ?? 'DRAFT';
$isLocked = $status === 'CLOSED';

include '../../includes/header.php';
?>

<div class="container-fluid py-3 px-3 px-md-4">
    <div class="page-header fade-in-up d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <h2><i class="bi bi-cash-coin me-2"></i> إقفال حركة الصندوق اليومية</h2>
            <p class="mb-0 small text-muted">المتوقع من السندات المعتمدة مقابل العدّ الفعلي — إقفال موثّق بلا تعديل على الحركات الأصلية.</p>
        </div>
        <div class="d-flex gap-2 flex-wrap no-print">
            <a href="../receivables/receivables.php" class="btn btn-light"><i class="bi bi-receipt me-1"></i> السندات</a>
            <a href="../reports/cash_fund_report.php" class="btn btn-light"><i class="bi bi-wallet2 me-1"></i> كشف الصندوق</a>
        </div>
    </div>

    <div class="card mb-3"><div class="card-body p-3">
        <form method="get" class="row g-2 align-items-end">
            <div class="col-md-3"><label class="form-label small">تاريخ الإقفال</label>
                <input type="date" name="date" value="<?= htmlspecialchars($date) ?>" class="form-control form-control-sm"></div>
            <div class="col-md-2"><button class="btn btn-sm btn-primary"><i class="bi bi-arrow-clockwise me-1"></i> تحميل</button></div>
            <div class="col-md-7 text-end">
                <span class="badge bg-<?= match($status) { 'CLOSED'=>'success','REVIEWED'=>'warning','REOPENED'=>'info',default=>'secondary' } ?> fs-6">
                    <?= mmcCashClosingStatusLabel($status) ?>
                </span>
                <?php if ($closing && $closing['closed_at']): ?>
                    <small class="text-muted">أُقفل في <?= htmlspecialchars($closing['closed_at']) ?> بواسطة <?= htmlspecialchars($closing['closed_by_name'] ?? ('#' . (int)$closing['closed_by'])) ?></small>
                <?php endif; ?>
            </div>
        </form>
    </div></div>

    <div class="stats-grid mb-3">
        <div class="stat-card"><div class="stat-value"><?= number_format($opening, 2) ?></div><div class="stat-label">الرصيد الافتتاحي</div></div>
        <div class="stat-card"><div class="stat-value text-success"><?= number_format((float)($closing['expected_in'] ?? $expected['expected_in']), 2) ?></div><div class="stat-label">متوقع وارد (USD)</div></div>
        <div class="stat-card"><div class="stat-value text-danger"><?= number_format((float)($closing['expected_out'] ?? $expected['expected_out']), 2) ?></div><div class="stat-label">متوقع صادر (USD)</div></div>
        <div class="stat-card"><div class="stat-value"><?= number_format((float)($closing['expected_net'] ?? $expected['expected_net']), 2) ?></div><div class="stat-label">صافي المتوقع</div></div>
        <div class="stat-card"><div class="stat-value text-info"><?= number_format((float)($closing['counted_total'] ?? 0), 2) ?></div><div class="stat-label">العدّ الفعلي</div></div>
        <div class="stat-card"><div class="stat-value <?= abs((float)($closing['variance'] ?? 0)) > 0.01 ? 'text-danger' : 'text-success' ?>"><?= number_format((float)($closing['variance'] ?? 0), 2) ?></div><div class="stat-label">الفرق (USD)</div></div>
    </div>

    <?php if ($isLocked): ?>
        <div class="alert alert-success py-2 small"><i class="bi bi-lock-fill me-1"></i> هذا اليوم مُقفَل. أي تعديل يتطلب إعادة فتح من مدير النظام مع سبب موثّق.</div>
    <?php endif; ?>

    <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
        <input type="hidden" name="closing_date" value="<?= htmlspecialchars($date) ?>">

        <div class="card mb-3"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
            <thead><tr><th>الاتجاه</th><th>العملة</th><th>طريقة الدفع</th><th>المتوقع</th><th>المعادل USD</th><th>العدّ الفعلي</th><th>الفرق</th><th>ملاحظة</th></tr></thead>
            <tbody>
            <?php if (!$viewLines): ?><tr><td colspan="8" class="text-center py-4 text-muted">لا توجد حركات متوقعة في هذا اليوم</td></tr><?php endif; ?>
            <?php foreach ($viewLines as $l): ?>
                <?php $v = ($l['counted_amount'] !== null && $l['counted_amount'] !== '') ? round((float)$l['counted_amount'] - (float)$l['expected_amount'], 4) : null; ?>
                <tr>
                    <td><span class="badge bg-<?= $l['direction'] === 'IN' ? 'success' : 'warning' ?>"><?= $l['direction'] === 'IN' ? 'وارد' : 'صادر' ?></span></td>
                    <td class="fw-bold"><?= htmlspecialchars($l['currency']) ?></td>
                    <td><?= htmlspecialchars($l['payment_method']) ?></td>
                    <td><?= number_format((float)$l['expected_amount'], 4) ?></td>
                    <td><?= number_format((float)$l['expected_usd'], 2) ?></td>
                    <td>
                        <input type="number" step="0.0001" min="0" class="form-control form-control-sm" style="width:130px"
                               name="lines[<?= htmlspecialchars($l['key']) ?>]" value="<?= $l['counted_amount'] !== null ? htmlspecialchars($l['counted_amount']) : '' ?>"
                               placeholder="—" <?= $isLocked ? 'disabled' : '' ?>>
                    </td>
                    <td class="<?= $v !== null && abs($v) > 0.01 ? 'text-danger fw-bold' : '' ?>"><?= $v !== null ? number_format($v, 4) : '—' ?></td>
                    <td><input name="line_notes[<?= htmlspecialchars($l['key']) ?>]" class="form-control form-control-sm" value="<?= htmlspecialchars($l['notes'] ?? '') ?>" <?= $isLocked ? 'disabled' : '' ?>></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div></div>

        <div class="card mb-3"><div class="card-body p-3">
            <div class="row g-3">
                <div class="col-md-5"><label class="form-label small">ملاحظات الإقفال</label>
                    <textarea name="notes" rows="3" class="form-control form-control-sm" <?= $isLocked ? 'disabled' : '' ?>><?= htmlspecialchars($closing['notes'] ?? '') ?></textarea></div>
                <div class="col-md-5"><label class="form-label small">سبب الفرق (إلزامي عند وجود فرق قبل الإقفال)</label>
                    <textarea name="discrepancy_reason" rows="3" class="form-control form-control-sm" <?= $isLocked ? 'disabled' : '' ?>><?= htmlspecialchars($closing['discrepancy_reason'] ?? '') ?></textarea></div>
                <div class="col-md-2"><label class="form-label small">مرفقة (pdf/صورة)</label>
                    <input type="file" name="attachment" class="form-control form-control-sm" accept=".pdf,.jpg,.jpeg,.png" <?= $isLocked ? 'disabled' : '' ?>>
                    <?php if (!empty($closing['attachment_path'])): ?><a class="small" href="../../<?= htmlspecialchars($closing['attachment_path']) ?>" target="_blank">المشفوع الحالي</a><?php endif; ?>
                </div>
            </div>
        </div></div>

        <div class="d-flex flex-wrap gap-2 no-print mb-4">
            <?php if (!$isLocked): ?>
                <button name="form_action" value="save" class="btn btn-primary"><i class="bi bi-save me-1"></i> حفظ العدّ والمتوقع</button>
                <?php if (in_array($status, ['DRAFT', 'REVIEWED', 'REOPENED'], true) && isAdminOrAccountant()): ?>
                    <button name="form_action" value="REVIEWED" class="btn btn-outline-warning"><i class="bi bi-eye me-1"></i> رفع للمراجعة</button>
                <?php endif; ?>
                <?php if ($status === 'REVIEWED' && isAdminOrAccountant()): ?>
                    <input name="status_reason" class="form-control" style="width:220px" placeholder="ملاحظة الإقفال (اختياري)">
                    <button name="form_action" value="CLOSED" class="btn btn-success" onclick="return confirm('إقفال حركة اليوم نهائيًا؟');"><i class="bi bi-lock me-1"></i> إقفال اليوم</button>
                <?php endif; ?>
            <?php else: ?>
                <?php if (function_exists('isAdminUser') && isAdminUser()): ?>
                    <input name="status_reason" class="form-control" style="width:260px" placeholder="سبب إعادة الفتح (إلزامي)" required>
                    <button name="form_action" value="REOPENED" class="btn btn-outline-danger" onclick="return confirm('إعادة فتح اليوم المُقفَل؟ سيُسجَّب السبب في سجل التدقيق.');"><i class="bi bi-unlock me-1"></i> إعادة فتح</button>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </form>

    <div class="card"><div class="card-header bg-white py-3 fw-bold"><i class="bi bi-clock-history me-2"></i> سجل الإقفاليات الأخيرة</div>
        <div class="table-responsive"><table class="table table-sm table-hover mb-0">
            <thead><tr><th>التاريخ</th><th>الحالة</th><th>متوقع</th><th>العدّ</th><th>الفرق</th><th>أُقفل بواسطة</th><th>وقت الإقفال</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($history as $h): ?>
                <tr>
                    <td><a href="?date=<?= htmlspecialchars($h['closing_date']) ?>"><?= htmlspecialchars($h['closing_date']) ?></a></td>
                    <td><span class="badge bg-<?= match($h['status']) { 'CLOSED'=>'success','REVIEWED'=>'warning','REOPENED'=>'info',default=>'secondary' } ?>"><?= mmcCashClosingStatusLabel($h['status']) ?></span></td>
                    <td><?= number_format((float)$h['expected_net'], 2) ?></td>
                    <td><?= number_format((float)$h['counted_total'], 2) ?></td>
                    <td><?= number_format((float)$h['variance'], 2) ?></td>
                    <td><?= htmlspecialchars($h['closed_by_name'] ?? ('#' . (int)$h['closed_by'])) ?></td>
                    <td><?= htmlspecialchars($h['closed_at'] ?? '—') ?></td>
                    <td><a class="btn btn-sm btn-outline-secondary" href="?date=<?= htmlspecialchars($h['closing_date']) ?>">عرض</a></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$history): ?><tr><td colspan="8" class="text-center text-muted">لا توجد إقفاليات بعد</td></tr><?php endif; ?>
            </tbody>
        </table></div>
    </div>
</div>

<?php include '../../includes/footer.php'; ?>
