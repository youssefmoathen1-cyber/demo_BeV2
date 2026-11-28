<?php
/**
 * تسلسل السندات — استعلام مستقل عن صفحة المقبوضات
 * يعرض تاريخ/ساعة الإنشاء والمُنشئ، التعديل والمُعدّل، وطباعة السند.
 * للمسؤول والمحاسب فقط.
 */
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

canView('receivables');

if (!isAdminOrAccountant()) {
    header('Location: ' . BASE_URL . '/pages/unauthorized.php');
    exit;
}

$created_from = isset($_GET['created_from']) ? trim($_GET['created_from']) : date('Y-m-01');
$created_to   = isset($_GET['created_to']) ? trim($_GET['created_to']) : date('Y-m-d');
$receipt_from = isset($_GET['receipt_from']) ? trim($_GET['receipt_from']) : '';
$receipt_to   = isset($_GET['receipt_to']) ? trim($_GET['receipt_to']) : '';
$status_filter = isset($_GET['status']) ? trim($_GET['status']) : '';
$type_filter   = isset($_GET['transaction_type']) ? trim($_GET['transaction_type']) : '';
$search        = isset($_GET['search']) ? trim($_GET['search']) : '';
$audit_filter  = isset($_GET['audit_filter']) ? trim($_GET['audit_filter']) : '';

$range = receiptNumberRangeFilter($receipt_from, $receipt_to);
$page  = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$limit = 50;
$offset = ($page - 1) * $limit;

$where = [];
$params = [];

if (!empty($created_from)) { $where[] = "DATE(r.created_at) >= ?"; $params[] = $created_from; }
if (!empty($created_to))   { $where[] = "DATE(r.created_at) <= ?"; $params[] = $created_to; }
if (!empty($range['where'])) { $where[] = $range['where']; $params = array_merge($params, $range['params']); }
if (!empty($status_filter)) { $where[] = "r.status = ?"; $params[] = $status_filter; }
if (!empty($type_filter))   { $where[] = "r.transaction_type = ?"; $params[] = $type_filter; }
if (!empty($search)) {
    $where[] = "(r.receipt_number LIKE ? OR r.invoice_number LIKE ? OR r.reference_number LIKE ? OR p.first_name LIKE ? OR p.last_name LIKE ? OR p.patient_number LIKE ?)";
    $sp = "%{$search}%";
    for ($i = 0; $i < 6; $i++) $params[] = $sp;
}
if ($audit_filter === 'modified') { $where[] = "r.updated_by IS NOT NULL"; }
if ($audit_filter === 'printed')  { $where[] = "r.printed_at IS NOT NULL"; }

$whereSql = !empty($where) ? implode(' AND ', $where) : '1=1';

$total_records = 0;
$rows = [];
$update_counts = [];
try {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM receivables r LEFT JOIN patients p ON r.patient_id = p.id WHERE {$whereSql}");
    $stmt->execute($params);
    $total_records = (int)$stmt->fetchColumn();

    $sql = "SELECT
                r.id, r.receipt_number, r.created_at, r.created_by,
                uc.full_name AS created_by_name,
                r.updated_at, r.updated_by, uu.full_name AS updated_by_name,
                r.printed_at, r.printed_by, up.full_name AS printed_by_name,
                r.amount_paid, r.paid_currency, r.amount_in_usd,
                r.status, r.transaction_type, r.payment_date, r.notes,
                p.first_name, p.father_name, p.last_name, p.patient_number,
                i.invoice_number
            FROM receivables r
            LEFT JOIN patients p ON r.patient_id = p.id
            LEFT JOIN invoices i ON r.invoice_id = i.id
            LEFT JOIN users uc ON r.created_by = uc.id
            LEFT JOIN users uu ON r.updated_by = uu.id
            LEFT JOIN users up ON r.printed_by = up.id
            WHERE {$whereSql}
            ORDER BY r.created_at DESC, r.id DESC
            LIMIT {$limit} OFFSET {$offset}";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $ids = array_map(static fn($r) => (int)$r['id'], $rows);
    if (!empty($ids)) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $cStmt = $pdo->prepare("SELECT record_id, COUNT(*) AS c FROM audit_logs WHERE table_name = 'receivables' AND action IN ('UPDATE','CANCEL','DELETE') AND record_id IN ({$in}) GROUP BY record_id");
        $cStmt->execute($ids);
        foreach ($cStmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $update_counts[(int)$c['record_id']] = (int)$c['c'];
        }
    }
} catch (Throwable $e) {
    error_log('sequence.php: ' . $e->getMessage());
    showMessage('danger', 'حدث خطأ في جلب بيانات التسلسل: ');
}

$total_pages = (int)ceil($total_records / $limit);
$clinic_info = getClinicInfo($pdo);

include '../../includes/header.php';
?>
<div class="container-fluid py-3 px-3 px-md-4">
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-list-ol me-2"></i> تسلسل السندات</h2>
                <p class="mb-0 small">استعلام مستقل عن المقبوضات — الإنشاء والتعديل والطباعة مع أسماء المستخدمين</p>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <a href="receivables.php" class="toolbar-btn-modern tb-ghost"><i class="bi bi-arrow-right"></i> المقبوضات</a>
                <?php if (hasPermission('receivables', 'allow_export')): ?>
                <a href="sequence_export.php?<?php echo htmlspecialchars(http_build_query($_GET)); ?>" class="toolbar-btn-modern tb-ghost">
                    <i class="bi bi-file-earmark-excel text-success"></i> تصدير إكسل حسب تاريخ الإنشاء
                </a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="filter-card no-print mb-3">
        <form method="GET" action="?" id="filterForm" autocomplete="off">
            <div class="filter-group">
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-search"></i> بحث</label>
                    <input type="text" class="filter-input" name="search" value="<?php echo htmlspecialchars($search); ?>" placeholder="رقم السند / الفاتورة / المريض">
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-calendar"></i> أُنشئ من</label>
                    <input type="date" class="filter-input" name="created_from" value="<?php echo htmlspecialchars($created_from); ?>">
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-calendar"></i> أُنشئ إلى</label>
                    <input type="date" class="filter-input" name="created_to" value="<?php echo htmlspecialchars($created_to); ?>">
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-hash"></i> من رقم السند</label>
                    <input type="text" class="filter-input" name="receipt_from" value="<?php echo htmlspecialchars($receipt_from); ?>" placeholder="RCP-2026-000001">
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-hash"></i> إلى رقم السند</label>
                    <input type="text" class="filter-input" name="receipt_to" value="<?php echo htmlspecialchars($receipt_to); ?>" placeholder="RCP-2026-000100">
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-tag"></i> الحالة</label>
                    <select class="filter-input" name="status">
                        <option value="">الكل</option>
                        <option value="COMPLETED" <?php echo $status_filter === 'COMPLETED' ? 'selected' : ''; ?>>مكتمل</option>
                        <option value="CANCELLED" <?php echo $status_filter === 'CANCELLED' ? 'selected' : ''; ?>>ملغى</option>
                    </select>
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-shield-lock"></i> التدقيق</label>
                    <select class="filter-input" name="audit_filter">
                        <option value="">الكل</option>
                        <option value="modified" <?php echo $audit_filter === 'modified' ? 'selected' : ''; ?>>سندات معدّلة</option>
                        <option value="printed" <?php echo $audit_filter === 'printed' ? 'selected' : ''; ?>>سندات مطبوعة</option>
                    </select>
                </div>
                <div class="filter-item" style="flex:0 0 auto; align-self:end;">
                    <button type="submit" class="toolbar-btn-modern tb-danger" style="width:100%;"><i class="bi bi-search"></i> بحث</button>
                </div>
            </div>
        </form>
    </div>

    <?php if (!empty($range['error'])): ?>
    <div class="alert alert-warning"><i class="bi bi-exclamation-triangle me-1"></i> <?php echo htmlspecialchars($range['error']); ?></div>
    <?php endif; ?>

    <div class="alert alert-info small">
        إجمالي السندات في النطاق: <strong><?php echo number_format($total_records); ?></strong> — مرتبة حسب وقت الإنشاء.
    </div>

    <?php if (empty($rows)): ?>
        <div class="empty-state text-center py-5"><i class="bi bi-inbox fs-1 text-muted"></i><h5 class="mt-3">لا توجد سندات</h5></div>
    <?php else: ?>
    <div class="card">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead class="table-dark">
                        <tr>
                            <th>رقم السند</th><th>المريض / الفاتورة</th><th class="text-end">المبلغ</th>
                            <th>وقت الإنشاء</th><th>بواسطة</th>
                            <th>آخر تعديل</th><th>بواسطة</th><th>عدد التعديلات</th>
                            <th>وقت الطباعة</th><th>بواسطة</th><th>إجراء</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($rows as $r): ?>
                        <tr>
                            <td><a href="view.php?id=<?php echo (int)$r['id']; ?>" target="_blank" class="fw-bold text-decoration-none"><?php echo htmlspecialchars($r['receipt_number']); ?></a></td>
                            <td>
                                <?php echo htmlspecialchars(trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''))); ?>
                                <?php if (!empty($r['patient_number'])): ?>
                                    <div class="small text-muted"><?php echo htmlspecialchars($r['patient_number']); ?></div>
                                <?php endif; ?>
                                <?php if (!empty($r['invoice_number'])): ?>
                                    <div class="small text-muted"><?php echo htmlspecialchars($r['invoice_number']); ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="text-end"><?php echo number_format((float)$r['amount_paid'], 2); ?> <?php echo htmlspecialchars($r['paid_currency']); ?></td>
                            <td><?php echo htmlspecialchars(date('Y/m/d H:i:s', strtotime($r['created_at']))); ?></td>
                            <td><?php echo htmlspecialchars($r['created_by_name'] ?? '—'); ?></td>
                            <td><?php echo !empty($r['updated_by']) ? htmlspecialchars(date('Y/m/d H:i:s', strtotime($r['updated_at']))) : '—'; ?></td>
                            <td><?php echo htmlspecialchars($r['updated_by_name'] ?? '—'); ?></td>
                            <td><?php echo (int)($update_counts[(int)$r['id']] ?? 0); ?></td>
                            <td>
                                <?php if (!empty($r['printed_at'])): ?>
                                    <span class="text-success"><i class="bi bi-printer"></i> <?php echo htmlspecialchars(date('Y/m/d H:i:s', strtotime($r['printed_at']))); ?></span>
                                <?php else: ?><span class="text-muted">—</span><?php endif; ?>
                            </td>
                            <td><?php echo htmlspecialchars($r['printed_by_name'] ?? '—'); ?></td>
                            <td><a href="view.php?id=<?php echo (int)$r['id']; ?>" target="_blank" class="btn btn-sm btn-outline-primary"><i class="bi bi-eye"></i> تفاصيل</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <?php if ($total_pages > 1): ?>
    <div class="pagination-wrapper mt-3">
        <nav><ul class="pagination pagination-sm">
            <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>">
                <a class="page-link" href="?<?php echo http_build_query(array_merge($_GET, ['page' => $page - 1])); ?>"><i class="bi bi-chevron-right"></i></a>
            </li>
            <?php for ($i = max(1, $page - 2); $i <= min($total_pages, $page + 2); $i++): ?>
            <li class="page-item <?php echo $i == $page ? 'active' : ''; ?>">
                <a class="page-link" href="?<?php echo http_build_query(array_merge($_GET, ['page' => $i])); ?>"><?php echo $i; ?></a>
            </li>
            <?php endfor; ?>
            <li class="page-item <?php echo $page >= $total_pages ? 'disabled' : ''; ?>">
                <a class="page-link" href="?<?php echo http_build_query(array_merge($_GET, ['page' => $page + 1])); ?>"><i class="bi bi-chevron-left"></i></a>
            </li>
        </ul></nav>
    </div>
    <?php endif; ?>
    <?php endif; ?>
</div>

<?php include '../../includes/footer.php'; ?>
</body>
</html>
