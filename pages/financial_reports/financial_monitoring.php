<?php
/**
 * لوحة المراقبة المالية — عرض نتائج الفحوص وإدارتها
 */
require_once '../../config/config.php';
require_once '../../includes/helpers.php';
require_once '../../includes/FinancialMonitorService.php';

checkPermission('financial_monitoring', 'allow_view');

/** اسم منفّذ الحدث: الاسم الكامل ← اسم المستخدم ← اسم الموظف ← معرّف / النظام */
function mmcAuditActor($row) {
    $uid = (int)($row['user_id'] ?? 0);
    if ($uid === 0) return 'النظام / مهمة مجدولة';
    $name = trim((string)($row['full_name'] ?? ''));
    if ($name === '') $name = trim((string)($row['first_name'] ?? '') . ' ' . (string)($row['last_name'] ?? ''));
    if ($name === '') $name = trim((string)($row['username'] ?? ''));
    if ($name === '') $name = 'مستخدم محذوف #' . $uid;
    $username = trim((string)($row['username'] ?? ''));
    return $name . ($username !== '' ? " ({$username})" : '') . ' — #' . $uid;
}

/** تفاصيل الحدث بصيغة مقروءة، مع ذكر اسم المنفّذ صراحةً */
function mmcAuditDetails($row) {
    $out = '👤 ' . mmcAuditActor($row);
    foreach (['new_values', 'old_values'] as $col) {
        $raw = (string)($row[$col] ?? '');
        if ($raw === '') continue;
        $data = json_decode($raw, true);
        if (!is_array($data)) { $out .= ' | ' . mb_substr($raw, 0, 180); continue; }
        $parts = [];
        foreach ($data as $k => $v) {
            if (is_array($v)) $v = json_encode($v, JSON_UNESCAPED_UNICODE);
            $parts[] = $k . ': ' . mb_substr((string)$v, 0, 100);
        }
        $out .= ' | ' . ($col === 'new_values' ? 'بعد: ' : 'قبل: ') . implode('، ', array_slice($parts, 0, 6));
    }
    return $out;
}

$msg = '';
$action = $_GET['action'] ?? 'findings';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        enforceCsrfToken();
        $postAction = $_POST['form_action'] ?? '';
        if ($postAction === 'run') {
            $quick = !empty($_POST['quick']);
            $r = mmcMonitorRun($pdo, 'MANUAL', (int)($_SESSION['user_id'] ?? 0), $quick);
            showMessage('success', 'اكتمل الفحص #' . $r['run_id'] . ' — ' . $r['total'] . ' نتيجة'
                . ($r['baseline'] ? ' (أُنشئ خط الأساس)' : ''));
        } elseif ($postAction === 'status') {
            if (!isAdminOrAccountant()) throw new RuntimeException('غير مصرح بتغيير حالة التنبيهات');
            mmcMonitorSetStatus($pdo, (int)($_POST['id'] ?? 0), $_POST['new_status'] ?? '',
                (int)($_SESSION['user_id'] ?? 0), $_POST['note'] ?? '');
            showMessage('success', 'سُجّل قرار التنبيه في سجل التدقيق');
        }
    } catch (Throwable $e) {
        showMessage('danger', 'تعذّر تنفيذ الطلب: ' . $e->getMessage());
    }
    header('Location: financial_monitoring.php?action=' . urlencode($action));
    exit;
}

$counts = mmcMonitorCounts($pdo);
$lastRun = mmcMonitorLastRun($pdo);
$baselineAt = trim((string)mmcMonitorSetting('monitor_baseline_at', ''));

$fStatus = $_GET['status'] ?? 'OPEN';
$fSeverity = $_GET['severity'] ?? '';
$fRule = $_GET['rule'] ?? '';
$fBaseline = $_GET['baseline'] ?? '0';
$findings = mmcMonitorFindings($pdo, [
    'status' => $fStatus, 'severity' => $fSeverity, 'rule' => $fRule,
    'baseline' => $fBaseline, 'limit' => 300,
]);
$runs = $pdo->query("SELECT * FROM financial_monitor_runs ORDER BY id DESC LIMIT 30")->fetchAll(PDO::FETCH_ASSOC);

// أحداث التدقيق الحساسة — مع اسم المستخدم صراحةً + فلاتر لكل عمود + ترقيم (20/صفحة)
$auditActionLabels = [
    'DELETE' => 'حذف', 'PAY' => 'تنفيذ صرف', 'REVERSE' => 'عكس',
    'REFUND' => 'استرداد', 'APPROVED' => 'اعتماد', 'REJECTED' => 'رفض',
    'MONITOR_OPEN' => 'تنبيه مفتوح', 'MONITOR_ACK' => 'قيد المعالجة',
    'MONITOR_RESOLVED' => 'إغلاق تنبيه', 'MONITOR_IGNORED' => 'تجاهل تنبيه',
];
$auditBase = "(a.action IN ('DELETE','PAY','REVERSE','REFUND','APPROVED','REJECTED') OR a.action LIKE 'MONITOR_%')";

$auditQ        = trim((string)($_GET['audit_q'] ?? ''));
$auditDateFrom = trim((string)($_GET['audit_date_from'] ?? ''));
$auditDateTo   = trim((string)($_GET['audit_date_to'] ?? ''));
$auditAction   = trim((string)($_GET['audit_action'] ?? ''));
$auditTable    = trim((string)($_GET['audit_table'] ?? ''));
$auditRecord   = trim((string)($_GET['audit_record'] ?? ''));

$auditWhere = [$auditBase];
$auditParams = [];
if ($auditQ !== '') {
    $auditWhere[] = "(u.full_name LIKE ? OR u.username LIKE ? OR a.table_name LIKE ?
        OR a.new_values LIKE ? OR a.old_values LIKE ? OR CAST(a.record_id AS CHAR) LIKE ?)";
    $like = '%' . $auditQ . '%';
    $auditParams = array_fill(0, 6, $like);
}
if ($auditDateFrom !== '') { $auditWhere[] = 'DATE(a.created_at) >= ?'; $auditParams[] = $auditDateFrom; }
if ($auditDateTo   !== '') { $auditWhere[] = 'DATE(a.created_at) <= ?'; $auditParams[] = $auditDateTo; }
if ($auditAction   !== '') { $auditWhere[] = 'a.action = ?'; $auditParams[] = $auditAction; }
if ($auditTable    !== '') { $auditWhere[] = 'a.table_name = ?'; $auditParams[] = $auditTable; }
if ($auditRecord   !== '') { $auditWhere[] = 'CAST(a.record_id AS CHAR) LIKE ?'; $auditParams[] = '%' . $auditRecord . '%'; }
$auditWhereSql = implode(' AND ', $auditWhere);

$auditFrom = "FROM audit_logs a
    LEFT JOIN users u ON u.id = a.user_id
    LEFT JOIN employees e ON e.id = u.employee_id
    WHERE $auditWhereSql";

$auditPerPage = 20;
$countStmt = $pdo->prepare("SELECT COUNT(*) $auditFrom");
$countStmt->execute($auditParams);
$auditTotal = (int)$countStmt->fetchColumn();
$auditPages = max(1, (int)ceil($auditTotal / $auditPerPage));
$auditPage  = min(max(1, (int)($_GET['audit_page'] ?? 1)), $auditPages);
$auditOffset = ($auditPage - 1) * $auditPerPage;

$auditStmt = $pdo->prepare("SELECT a.*, u.full_name, u.username, u.deleted_at AS user_deleted,
        e.first_name, e.last_name
    $auditFrom ORDER BY a.id DESC LIMIT $auditPerPage OFFSET $auditOffset");
$auditStmt->execute($auditParams);
$auditRows = $auditStmt->fetchAll(PDO::FETCH_ASSOC);

// خيارات الجداول من البيانات الفعلية
$auditTableOptions = $pdo->query("SELECT DISTINCT a.table_name FROM audit_logs a
    WHERE $auditBase ORDER BY a.table_name")->fetchAll(PDO::FETCH_COLUMN);

$auditPageUrl = static function ($n) {
    $p = $_GET;
    $p['action'] = 'audit';
    $p['audit_page'] = $n;
    return '?' . http_build_query($p);
};

include '../../includes/header.php';
?>

<div class="container-fluid py-3 px-3 px-md-4">
    <div class="page-header fade-in-up d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            <h2><i class="bi bi-shield-check me-2"></i> المراقبة المالية</h2>
            <p class="mb-0 small text-muted">
                فحوص آلية على التسوية والأرصدة والقيود والصرفيات — دون مساس بالسجلات التاريخية.
                <?php if ($baselineAt): ?> خط الأساس: <?= htmlspecialchars($baselineAt) ?><?php endif; ?>
            </p>
        </div>
        <div class="d-flex gap-2 flex-wrap no-print">
            <a href="reconciliation.php" class="btn btn-light"><i class="bi bi-arrow-left-right me-1"></i> التسوية</a>
            <a href="../disbursements/disbursements.php" class="btn btn-light"><i class="bi bi-cash-stack me-1"></i> الصرفيات</a>
            <form method="post" onsubmit="return confirm('تشغيل فحص المراقبة الآن؟');">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                <input type="hidden" name="form_action" value="run">
                <button class="btn btn-primary"><i class="bi bi-play-fill me-1"></i> تشغيل فحص</button>
            </form>
            <form method="post" onsubmit="return confirm('تشغيل الفحص السريع للقيود والصرفيات؟');">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                <input type="hidden" name="form_action" value="run">
                <input type="hidden" name="quick" value="1">
                <button class="btn btn-outline-primary"><i class="bi bi-lightning me-1"></i> فحص سريع</button>
            </form>
        </div>
    </div>

    <div class="stats-grid mb-3">
        <div class="stat-card"><div class="stat-value text-danger"><?= (int)$counts['critical_open'] ?></div><div class="stat-label">تنبيهات حرجة مفتوحة</div></div>
        <div class="stat-card"><div class="stat-value text-warning"><?= (int)$counts['high_open'] ?></div><div class="stat-label">تنبيهات عالية مفتوحة</div></div>
        <div class="stat-card"><div class="stat-value"><?= (int)$counts['open'] ?></div><div class="stat-label">إجمالي المفتوح</div></div>
        <div class="stat-card"><div class="stat-value text-success"><?= (int)$counts['resolved'] ?></div><div class="stat-label">مُغلَّقة</div></div>
        <div class="stat-card"><div class="stat-value text-info"><?= (int)$counts['baseline'] ?></div><div class="stat-label">خط الأساس (موثّق)</div></div>
        <div class="stat-card"><div class="stat-value small"><?= $lastRun ? htmlspecialchars($lastRun['finished_at'] ?? $lastRun['started_at']) : '—' ?></div><div class="stat-label">آخر تشغيل</div></div>
    </div>

    <?php if ($lastRun && $lastRun['status'] === 'FAILED'): ?>
        <div class="alert alert-danger"><i class="bi bi-x-octagon me-1"></i> آخر تشغيل فشل. راجع سجل أخطاء PHP أو شغّل الفحص يدويًا.</div>
    <?php endif; ?>

    <ul class="nav nav-tabs mb-3">
        <li class="nav-item"><a class="nav-link <?= $action === 'findings' ? 'active' : '' ?>" href="?action=findings">التنبيهات</a></li>
        <li class="nav-item"><a class="nav-link <?= $action === 'runs' ? 'active' : '' ?>" href="?action=runs">سجل التشغيل</a></li>
        <li class="nav-item"><a class="nav-link <?= $action === 'audit' ? 'active' : '' ?>" href="?action=audit">أحداث التدقيق الحساسة</a></li>
    </ul>

    <?php if ($action === 'findings'): ?>
        <div class="card mb-3"><div class="card-body p-3">
            <form method="get" class="row g-2 align-items-end">
                <input type="hidden" name="action" value="findings">
                <div class="col-md-3"><label class="form-label small">الحالة</label>
                    <select name="status" class="form-select form-select-sm">
                        <?php foreach (['OPEN' => 'مفتوح', 'ACK' => 'قيد المعالجة', 'RESOLVED' => 'مُغلَّق', 'IGNORED' => 'متجاهَل'] as $k => $v): ?>
                            <option value="<?= $k ?>" <?= $fStatus === $k ? 'selected' : '' ?>><?= $v ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2"><label class="form-label small">الشدة</label>
                    <select name="severity" class="form-select form-select-sm"><option value="">الكل</option>
                        <?php foreach (['CRITICAL' => 'حرجة', 'HIGH' => 'عالية', 'WARN' => 'متوسطة', 'INFO' => 'معلومات'] as $k => $v): ?>
                            <option value="<?= $k ?>" <?= $fSeverity === $k ? 'selected' : '' ?>><?= $v ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3"><label class="form-label small">القاعدة</label><input name="rule" value="<?= htmlspecialchars($fRule) ?>" class="form-control form-control-sm" placeholder="مثال: recon"></div>
                <div class="col-md-2"><label class="form-label small">النوع</label>
                    <select name="baseline" class="form-select form-select-sm">
                        <option value="0" <?= $fBaseline === '0' ? 'selected' : '' ?>>الحالية</option>
                        <option value="1" <?= $fBaseline === '1' ? 'selected' : '' ?>>خط الأساس</option>
                    </select>
                </div>
                <div class="col-md-2"><button class="btn btn-sm btn-primary w-100"><i class="bi bi-funnel me-1"></i> تصفية</button></div>
            </form>
        </div></div>

        <div class="card"><div class="table-responsive"><table class="table table-hover align-middle mb-0">
            <thead><tr><th>الشدة</th><th>التنبيه</th><th>المتوقع</th><th>الفعلي</th><th>الفرق</th><th>آخر ظهور</th><th>الحالة</th><th>إجراء</th></tr></thead>
            <tbody>
            <?php if (!$findings): ?><tr><td colspan="8" class="text-center py-4 text-muted">لا توجد تنبيهات بهذه التصفية</td></tr><?php endif; ?>
            <?php foreach ($findings as $f): ?>
                <tr>
                    <td><span class="badge bg-<?= match($f['severity']) { 'CRITICAL'=>'danger','HIGH'=>'warning','WARN'=>'info',default=>'secondary' } ?>"><?= match($f['severity']) { 'CRITICAL'=>'حرجة','HIGH'=>'عالية','WARN'=>'متوسطة',default=>'معلومات' } ?></span></td>
                    <td>
                        <div class="fw-bold small"><?= htmlspecialchars($f['title']) ?></div>
                        <small class="text-muted"><?= htmlspecialchars($f['rule_key']) ?> — <?= htmlspecialchars($f['entity_type'] ?? '') ?> #<?= (int)$f['entity_id'] ?></small>
                        <?php if ($f['baseline']): ?><span class="badge bg-secondary ms-1">خط أساس</span><?php endif; ?>
                    </td>
                    <td><small><?= htmlspecialchars($f['expected'] ?? '—') ?></small></td>
                    <td><small><?= htmlspecialchars($f['actual'] ?? '—') ?></small></td>
                    <td><?= $f['diff_amount'] !== null ? number_format((float)$f['diff_amount'], 2) : '—' ?></td>
                    <td><small><?= htmlspecialchars($f['last_seen_at']) ?></small></td>
                    <td><span class="badge bg-<?= match($f['status']) { 'OPEN'=>'danger','ACK'=>'warning','RESOLVED'=>'success',default=>'secondary' } ?>"><?= match($f['status']) { 'OPEN'=>'مفتوح','ACK'=>'قيد المعالجة','RESOLVED'=>'مُغلَّق',default=>'متجاهَل' } ?></span></td>
                    <td class="no-print">
                        <?php if ($f['ref_url']): ?><a href="<?= htmlspecialchars($f['ref_url']) ?>" class="btn btn-sm btn-outline-secondary">عرض</a><?php endif; ?>
                        <?php if (isAdminOrAccountant()): ?>
                        <form method="post" class="d-inline-flex gap-1" onsubmit="return confirm('تغيير حالة التنبيه؟');">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                            <input type="hidden" name="form_action" value="status">
                            <input type="hidden" name="id" value="<?= (int)$f['id'] ?>">
                            <input name="note" class="form-control form-control-sm" style="width:110px" placeholder="ملاحظة">
                            <select name="new_status" class="form-select form-select-sm" style="width:95px">
                                <option value="ACK">معالجة</option><option value="RESOLVED">إغلاق</option><option value="IGNORED">تجاهل</option>
                            </select>
                            <button class="btn btn-sm btn-outline-primary">حفظ</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div></div>

    <?php elseif ($action === 'runs'): ?>
        <div class="card"><div class="table-responsive"><table class="table table-hover align-middle mb-0">
            <thead><tr><th>#</th><th>النوع</th><th>البداية</th><th>النهاية</th><th>الحالة</th><th>النتائج</th><th>حرجة</th><th>إرسال</th></tr></thead>
            <tbody>
            <?php foreach ($runs as $r): ?>
                <tr>
                    <td>#<?= (int)$r['id'] ?></td><td><?= htmlspecialchars($r['run_type']) ?></td>
                    <td><?= htmlspecialchars($r['started_at']) ?></td><td><?= htmlspecialchars($r['finished_at'] ?? '—') ?></td>
                    <td><span class="badge bg-<?= $r['status'] === 'COMPLETED' ? 'success' : ($r['status'] === 'FAILED' ? 'danger' : 'warning') ?>"><?= htmlspecialchars($r['status']) ?></span></td>
                    <td><?= (int)$r['findings_count'] ?></td><td><?= (int)$r['critical_count'] ?></td>
                    <td><?= $r['notified_at'] ? htmlspecialchars($r['notified_at']) : '—' ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$runs): ?><tr><td colspan="8" class="text-center text-muted">لا توجد تشغيلات بعد</td></tr><?php endif; ?>
            </tbody>
        </table></div></div>

    <?php elseif ($action === 'audit'): ?>
        <div class="alert alert-info py-2 small"><i class="bi bi-info-circle me-1"></i> أحداث الحذف والعكس والاعتماد وتغيير حالات التنبيه — يظهر اسم المستخدم المنفّذ صراحةً في كل سطر.</div>
        <div class="card mb-3"><div class="card-body p-3">
            <form method="get" class="row g-2 align-items-end">
                <input type="hidden" name="action" value="audit">
                <div class="col-md-2"><label class="form-label small">الوقت من</label>
                    <input type="date" name="audit_date_from" value="<?= htmlspecialchars($auditDateFrom) ?>" class="form-control form-control-sm"></div>
                <div class="col-md-2"><label class="form-label small">الوقت إلى</label>
                    <input type="date" name="audit_date_to" value="<?= htmlspecialchars($auditDateTo) ?>" class="form-control form-control-sm"></div>
                <div class="col-md-2"><label class="form-label small">الإجراء</label>
                    <select name="audit_action" class="form-select form-select-sm"><option value="">الكل</option>
                        <?php foreach ($auditActionLabels as $k => $label): ?>
                            <option value="<?= htmlspecialchars($k) ?>" <?= $auditAction === $k ? 'selected' : '' ?>><?= $label ?> (<?= $k ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2"><label class="form-label small">الجدول</label>
                    <select name="audit_table" class="form-select form-select-sm"><option value="">الكل</option>
                        <?php foreach ($auditTableOptions as $tbl): if (!$tbl) continue; ?>
                            <option value="<?= htmlspecialchars($tbl) ?>" <?= $auditTable === $tbl ? 'selected' : '' ?>><?= htmlspecialchars($tbl) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2"><label class="form-label small">رقم السجل</label>
                    <input name="audit_record" value="<?= htmlspecialchars($auditRecord) ?>" class="form-control form-control-sm" placeholder="مثال: 6085"></div>
                <div class="col-md-2"><label class="form-label small">بحث عام</label>
                    <input name="audit_q" value="<?= htmlspecialchars($auditQ) ?>" class="form-control form-control-sm" placeholder="الاسم / النص"></div>
                <div class="col-md-12 mt-2 d-flex align-items-center gap-2 flex-wrap">
                    <button class="btn btn-sm btn-primary"><i class="bi bi-funnel me-1"></i> تصفية</button>
                    <a href="?action=audit" class="btn btn-sm btn-light">إعادة تعيين</a>
                    <span class="ms-auto small text-muted">الإجمالي: <strong><?= number_format($auditTotal) ?></strong> حدث — صفحة <?= $auditPage ?> من <?= $auditPages ?> (20/صفحة)</span>
                </div>
            </form>
        </div></div>
        <div class="card"><div class="table-responsive"><table class="table table-sm table-hover mb-0">
            <thead><tr><th>الوقت</th><th>الإجراء</th><th>الجدول</th><th>السجل</th><th>المستخدم (المنفّذ)</th><th>التفاصيل</th></tr></thead>
            <tbody>
            <?php foreach ($auditRows as $a): ?>
                <tr>
                    <td><small><?= htmlspecialchars($a['created_at']) ?></small></td>
                    <td><span class="badge bg-secondary" title="<?= htmlspecialchars($a['action']) ?>"><?= htmlspecialchars($auditActionLabels[$a['action']] ?? $a['action']) ?></span></td>
                    <td><?= htmlspecialchars($a['table_name']) ?></td>
                    <td>#<?= (int)$a['record_id'] ?></td>
                    <td class="fw-bold small"><?= htmlspecialchars(mmcAuditActor($a)) ?></td>
                    <td><small class="text-muted"><?= htmlspecialchars(mmcAuditDetails($a)) ?></small></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$auditRows): ?><tr><td colspan="6" class="text-center text-muted">لا توجد أحداث بهذه التصفية</td></tr><?php endif; ?>
            </tbody>
        </table></div>
        <?php if ($auditPages > 1): ?>
        <div class="card-footer bg-white py-2 no-print">
            <nav><ul class="pagination pagination-sm justify-content-center mb-0">
                <li class="page-item <?= $auditPage <= 1 ? 'disabled' : '' ?>">
                    <a class="page-link" href="<?= htmlspecialchars($auditPageUrl(max(1, $auditPage - 1))) ?>">« السابق</a></li>
                <?php
                $pStart = max(1, $auditPage - 3);
                $pEnd = min($auditPages, $pStart + 6);
                $pStart = max(1, $pEnd - 6);
                for ($i = $pStart; $i <= $pEnd; $i++): ?>
                    <li class="page-item <?= $i === $auditPage ? 'active' : '' ?>">
                        <a class="page-link" href="<?= htmlspecialchars($auditPageUrl($i)) ?>"><?= $i ?></a></li>
                <?php endfor; ?>
                <li class="page-item <?= $auditPage >= $auditPages ? 'disabled' : '' ?>">
                    <a class="page-link" href="<?= htmlspecialchars($auditPageUrl(min($auditPages, $auditPage + 1))) ?>">التالي »</a></li>
            </ul></nav>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>

<?php include '../../includes/footer.php'; ?>
