<?php
/**
 * إعادة ترقيم السندات — صفحة مستقلة (للمدير فقط)
 * الأنواع: RCP قبض / ADV تحت الحساب / ExADV توزيع / EXC صرف فائض / REF مرتجع
 */

require_once '../../config/config.php';
require_once '../../includes/helpers.php';
require_once __DIR__ . '/renumber_engine.php';

checkPermission('financial_report', 'allow_view');
if (!isAdminUser()) {
    showMessage('error', 'هذه الصفحة متاحة للمدير فقط');
    header('Location: financial_reports.php');
    exit;
}

$types = renumber_types();
unset($types['INV']); // الفواتير لها صفحتها الخاصة

$type = $_REQUEST['type'] ?? 'RCP';
if (!isset($types[$type])) $type = 'RCP';
$c = $types[$type];

$result = null;
$error = null;
$stats = renumber_stats($pdo, $type);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'run') {
    $postType = $_POST['type'] ?? '';
    if (isset($types[$postType])) {
        try {
            $result = renumber_execute($pdo, $postType);
            $type = $postType;
            $c = $types[$type];
            $stats = renumber_stats($pdo, $type);
        } catch (Exception $e) {
            error_log('renumber_receipts: ' . $e->getMessage());
            $error = $e->getMessage();
        }
    } else {
        $error = 'نوع غير معروف';
    }
}

$page_title = 'إعادة ترقيم السندات';
include '../../includes/header.php';
?>
<div class="container-fluid py-3 px-3 px-md-4">
    <div class="page-header fade-in-up mb-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
        <div>
            <h2><i class="bi bi-arrow-repeat me-2"></i> إعادة ترقيم السندات</h2>
            <p class="mb-0 small text-muted">ترقيم سنوي متسلسل يبدأ من 1 حسب تاريخ السند تصاعدياً.</p>
        </div>
        <a href="renumber_invoices.php" class="btn btn-outline-custom">
            <i class="bi bi-file-text me-1"></i> التحويل إلى ترقيم الفواتير
        </a>
    </div>

    <?php if ($result): ?>
    <div class="alert alert-success">
        <h5 class="alert-heading"><i class="bi bi-check-circle me-1"></i> تمت إعادة الترقيم بنجاح</h5>
        <ul class="mb-0 small">
            <li>النوع: <strong><?= htmlspecialchars($types[$type]['label']) ?></strong></li>
            <li>إجمالي ما رُقّم: <strong><?= (int)$result['total'] ?></strong>
                (نشطة: <?= (int)$result['active'] ?> — محذوفة ناعماً: <?= (int)$result['deleted'] ?>)</li>
            <li>أول رقم: <strong dir="ltr"><?= htmlspecialchars($result['first']) ?></strong></li>
            <li>آخر رقم: <strong dir="ltr"><?= htmlspecialchars($result['last']) ?></strong></li>
            <li>النسخة الاحتياطية: <code><?= htmlspecialchars($result['backup']) ?></code></li>
        </ul>
    </div>
    <?php endif; ?>

    <?php if ($error): ?>
    <div class="alert alert-danger">
        <i class="bi bi-x-circle me-1"></i> فشلت العملية: <?= htmlspecialchars($error) ?>
        <br><small class="text-muted">لم يتغير أي سجل (تم التراجع عن المعاملة بالكامل).</small>
    </div>
    <?php endif; ?>

    <div class="row g-3">
        <div class="col-lg-5">
            <div class="card shadow-sm h-100">
                <div class="card-header bg-primary text-white"><i class="bi bi-tags me-1"></i> نوع السند والوضع الحالي</div>
                <div class="card-body">
                    <form method="get" id="typeForm">
                        <select name="type" class="form-select form-select-lg mb-3" onchange="this.form.submit()">
                            <?php foreach ($types as $k => $t): ?>
                            <option value="<?= $k ?>" <?= $type === $k ? 'selected' : '' ?>><?= htmlspecialchars($t['label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </form>

                    <?php if ($stats): ?>
                    <table class="table table-sm mb-0">
                        <tr><td class="text-muted">السندات النشطة</td><td class="text-end fw-bold"><?= number_format((float)$stats['active_cnt']) ?></td></tr>
                        <tr><td class="text-muted">محذوفة ناعماً (تكمل التسلسل)</td><td class="text-end"><?= number_format((float)$stats['deleted_cnt']) ?></td></tr>
                        <tr><td class="text-muted">أقدم تاريخ</td><td class="text-end"><?= htmlspecialchars($stats['min_date'] ?: '—') ?></td></tr>
                        <tr><td class="text-muted">أحدث تاريخ</td><td class="text-end"><?= htmlspecialchars($stats['max_date'] ?: '—') ?></td></tr>
                        <tr><td class="text-muted">آخر رقم حالياً</td><td class="text-end"><code dir="ltr"><?= htmlspecialchars($stats['latest_number']) ?></code></td></tr>
                    </table>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="col-lg-7">
            <div class="card shadow-sm h-100">
                <div class="card-header bg-danger text-white"><i class="bi bi-exclamation-octagon me-1"></i> عملية حساسة</div>
                <div class="card-body">
                    <div class="alert alert-warning small mb-3">
                        <strong>ماذا سيحدث عند التنفيذ؟</strong>
                        <ol class="mb-0 mt-1 ps-3">
                            <li>تُرقَّم جميع سندات «<?= htmlspecialchars($c['label']) ?>» النشطة من <code dir="ltr"><?= $type ?>-<?= date('Y') ?>-000001</code> حسب التاريخ تصاعدياً.</li>
                            <?php if ($type === 'ADV'): ?>
                            <li>تُحدَّث تلقائياً كل مؤشرات سندات التوزيع (ExADV) التي تشير لأرقام الدفعات المعاد ترقيمها.</li>
                            <?php endif; ?>
                            <li>المحذوفة ناعماً تكمل التسلسل بعد النشطة، وتُحدَّث ملاحظات المراجع وجدول المدفوعات وعدّاد التسلسل تلقائياً.</li>
                            <li>نسخة احتياطية قبل البدء، وأي خطأ يعني تراجعاً كاملاً بلا تغيير.</li>
                        </ol>
                    </div>
                    <div class="alert alert-danger small">
                        <i class="bi bi-printer-fill me-1"></i>
                        إذا كانت هناك إيصالات ورقية مطبوعة بأرقام قديمة فلن تتطابق مع النظام بعد التنفيذ.
                    </div>

                    <form method="post" onsubmit="return confirm('⚠️ تأكيد نهائي!\n\nسيُعاد ترقيم جميع سندات «<?= htmlspecialchars($c['label']) ?>» من الرقم 1 حسب التاريخ.\nلا يمكن التراجع إلا عبر النسخة الاحتياطية.\n\nهل أنت متأكد؟');">
                        <input type="hidden" name="csrf_token" value="<?= function_exists('csrf_token') ? csrf_token() : '' ?>">
                        <input type="hidden" name="type" value="<?= htmlspecialchars($type) ?>">
                        <input type="hidden" name="action" value="run">
                        <button type="submit" class="btn btn-danger btn-lg w-100" <?= ($stats && ((int)$stats['active_cnt'] + (int)$stats['deleted_cnt']) > 0) ? '' : 'disabled' ?>>
                            <i class="bi bi-arrow-repeat me-1"></i> إعادة الترقيم الآن
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
<?php include '../../includes/footer.php'; ?>
