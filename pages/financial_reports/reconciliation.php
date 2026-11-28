<?php
/**
 * تقرير تسوية (Reconciliation) — ClinicFlow System
 * يطابق المدفوع المُخزَّن في الفواتير (invoices.paid_amount) مع المصدر الحقيقي:
 *   مجموع سندات القبض (PAYMENT/ADVANCE غير الملغاة) + استهلاك رصيد تحت الحساب،
 *   مقسّر عند إجمالي الفاتورة. يُبرز أي تباين لسهولة المعالجة.
 */

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

checkPermission('financial_report', 'allow_view');

$date_from = isset($_GET['date_from']) ? cleanInput($_GET['date_from']) : '';
$date_to   = isset($_GET['date_to']) ? cleanInput($_GET['date_to']) : '';

$where = "i.status != 'CANCELLED' AND i.deleted_at IS NULL";
$params = [];
if (!empty($date_from)) { $where .= " AND i.invoice_date >= ?"; $params[] = $date_from; }
if (!empty($date_to))   { $where .= " AND i.invoice_date <= ?"; $params[] = $date_to; }

// استعلام التسوية: المدفوع المحسوب مقابل المخزَّن
$sql = "
SELECT i.id, i.invoice_number, i.invoice_date, i.total_amount,
       i.paid_amount AS stored_paid, i.remaining_amount AS stored_rem, i.status,
       p.first_name, p.last_name, p.patient_number,
       (SELECT COALESCE(SUM(r.amount_in_usd),0)
        FROM receivables r
        WHERE r.invoice_id = i.id AND r.deleted_at IS NULL AND r.status != 'CANCELLED'
          AND r.transaction_type IN ('PAYMENT','ADVANCE')
          AND r.id NOT IN (SELECT receivable_id FROM patient_credit_consumptions WHERE receivable_id IS NOT NULL)
       ) AS recv_paid,
       (SELECT COALESCE(SUM(pcc.amount_usd),0)
        FROM patient_credit_consumptions pcc WHERE pcc.invoice_id = i.id AND pcc.reversed_at IS NULL
       ) AS credit_applied
FROM invoices i
LEFT JOIN patients p ON i.patient_id = p.id
WHERE $where
ORDER BY i.invoice_date DESC, i.id DESC
";

$rows = [];
try {
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Reconciliation error: " . $e->getMessage());
    showMessage('danger', 'حدث خطأ في جلب بيانات التسوية');
}

$mismatches = [];
$total_stored = 0; $total_expected = 0; $abs_diff = 0;
foreach ($rows as $r) {
    $expected = min(round($r['recv_paid'] + $r['credit_applied'], 2), round($r['total_amount'], 2));
    $stored   = round($r['stored_paid'], 2);
    $diff     = round($stored - $expected, 2);
    $total_stored   += $stored;
    $total_expected += $expected;
    if (abs($diff) > 0.01) {
        $r['expected_paid'] = $expected;
        $r['diff'] = $diff;
        $mismatches[] = $r;
    }
}
$abs_diff = round(abs($total_stored - $total_expected), 2);

// فحوصات إضافية
$emptyType = $pdo->query("SELECT COUNT(*) FROM receivables WHERE (transaction_type IS NULL OR transaction_type='') AND deleted_at IS NULL")->fetchColumn();
$creditBad = $pdo->query("
    SELECT COUNT(*) FROM patient_credits pc WHERE pc.deleted_at IS NULL AND pc.status != 'CONSUMED'
    AND ROUND(pc.remaining_usd,2) != ROUND(pc.credit_usd - COALESCE((SELECT SUM(amount_usd) FROM patient_credit_consumptions pcc WHERE pcc.patient_credit_id=pc.id AND pcc.reversed_at IS NULL),0),2)
")->fetchColumn();

// إفصاح رقابي: استهلاكات رصيد «تحت الحساب» التي عُكست بسند قيد عكسي خلال الفترة.
// تُعرض للتوثيق فقط، ولا تُحتسب ضمن مبالغ التسوية (صافي أثرها صفر).
$revSql = "
    SELECT pcc.id AS consumption_id, pcc.amount_usd, pcc.reversed_at,
           r_ex.receipt_number AS exadv_receipt,
           r_rev.receipt_number AS reversal_receipt,
           i.invoice_number,
           CONCAT(pt.first_name, ' ', pt.last_name) AS patient_name,
           u.full_name AS reversed_by_name
    FROM patient_credit_consumptions pcc
    LEFT JOIN receivables r_ex ON r_ex.id = pcc.receivable_id
    LEFT JOIN receivables r_rev ON r_rev.id = pcc.reversal_receipt_id
    LEFT JOIN invoices i ON i.id = pcc.invoice_id
    LEFT JOIN patients pt ON pt.id = pcc.patient_id
    LEFT JOIN users u ON u.id = pcc.reversed_by
    WHERE pcc.reversed_at IS NOT NULL
";
$revParams = [];
if (!empty($date_from)) { $revSql .= " AND DATE(pcc.reversed_at) >= ?"; $revParams[] = $date_from; }
if (!empty($date_to))   { $revSql .= " AND DATE(pcc.reversed_at) <= ?"; $revParams[] = $date_to; }
$revSql .= " ORDER BY pcc.reversed_at DESC";
$reversedRows = [];
$reversedTotal = 0;
try {
    $revStmt = $pdo->prepare($revSql);
    $revStmt->execute($revParams);
    foreach ($revStmt->fetchAll(PDO::FETCH_ASSOC) as $rr) {
        $reversedRows[] = $rr;
        $reversedTotal += (float)$rr['amount_usd'];
    }
} catch (PDOException $e) {
    error_log('Reconciliation reversals: ' . $e->getMessage());
}

$default_currency = getSystemSetting('currency', 'financial', 'USD');
$currency_symbol = getSystemSetting('currency_symbol', 'financial', '$');

include '../../includes/header.php';
?>

<div class="container-fluid py-3 px-3 px-md-4">
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-shield-check me-2"></i> تقرير التسوية المحاسبي</h2>
                <p class="mb-0 small text-muted">
                    مطابقة المدفوع المُخزَّن في الفواتير مع سندات القبض الفعلية (PAYMENT/ADVANCE) + استهلاك رصيد تحت الحساب.
                </p>
            </div>
            <a href="financial_reports.php" class="btn btn-light"><i class="bi bi-arrow-right"></i> التقارير المالية</a>
        </div>
    </div>

    <!-- ملخص -->
    <div class="stats-grid mb-3">
        <div class="stat-card">
            <div class="stat-icon"><i class="bi bi-file-text"></i></div>
            <div class="stat-value"><?php echo number_format(count($rows)); ?></div>
            <div class="stat-label">إجمالي الفواتير المفحوصة</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon"><i class="bi bi-check-circle-fill"></i></div>
            <div class="stat-value text-success"><?php echo number_format(count($rows) - count($mismatches)); ?></div>
            <div class="stat-label">متطابقة</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon"><i class="bi bi-exclamation-triangle-fill"></i></div>
            <div class="stat-value text-danger"><?php echo number_format(count($mismatches)); ?></div>
            <div class="stat-label">غير متطابقة</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon"><i class="bi bi-cash-stack"></i></div>
            <div class="stat-value"><?php echo $currency_symbol . ' ' . number_format($abs_diff, 2); ?></div>
            <div class="stat-label">مجموع مقدار الاختلاف</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon"><i class="bi bi-arrow-counterclockwise"></i></div>
            <div class="stat-value text-warning"><?php echo number_format(count($reversedRows)); ?></div>
            <div class="stat-label">حركات مُعكسة (إفصاح)</div>
        </div>
    </div>

    <!-- فحوصات سلامة سريعة -->
    <div class="alert <?php echo ($emptyType==0 && $creditBad==0) ? 'alert-success' : 'alert-warning'; ?>">
        <i class="bi bi-info-circle"></i>
        فحوصات إضافية: سندات قبض بنوع فارغ = <strong><?php echo $emptyType; ?></strong> |
        أرصدة تحت حساب غير متطابقة = <strong><?php echo $creditBad; ?></strong>
    </div>

    <?php if (empty($mismatches)): ?>
        <div class="empty-state">
            <i class="bi bi-check-circle"></i>
            <h5>لا توجد تباينات</h5>
            <p>جميع الفواتير المفحوصة متطابقة مع سندات القبض الخاصة بها. النظام متوازن حاليًا.</p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                    <tr>
                        <th>رقم الفاتورة</th>
                        <th>المريض</th>
                        <th>التاريخ</th>
                        <th>الإجمالي</th>
                        <th>المدفوع المخزَّن</th>
                        <th>المدفوع المحسوب</th>
                        <th>الفرق</th>
                        <th>الحالة</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($mismatches as $m): ?>
                    <tr>
                        <td><strong><?php echo htmlspecialchars($m['invoice_number']); ?></strong></td>
                        <td><?php echo htmlspecialchars(($m['first_name'] ?? '') . ' ' . ($m['last_name'] ?? '')); ?>
                            <small class="text-muted">(<?php echo htmlspecialchars($m['patient_number'] ?? '-'); ?>)</small></td>
                        <td><?php echo date('Y/m/d', strtotime($m['invoice_date'])); ?></td>
                        <td><?php echo number_format($m['total_amount'], 2); ?> <?php echo $currency_symbol; ?></td>
                        <td class="text-danger"><?php echo number_format($m['stored_paid'], 2); ?></td>
                        <td class="text-success"><?php echo number_format($m['expected_paid'], 2); ?></td>
                        <td><span class="badge bg-danger"><?php echo ($m['diff']>0?'+':'') . number_format($m['diff'], 2); ?></span></td>
                        <td><?php echo htmlspecialchars($m['status']); ?></td>
                        <td>
                            <a href="../invoices/view_invoice.php?id=<?php echo (int)$m['id']; ?>" class="btn btn-sm btn-outline-secondary">عرض</a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

    <!-- إفصاح رقابي: الحركات المُعكسة بسند قيد عكسي -->
    <?php if (!empty($reversedRows)): ?>
    <div class="card mt-4">
        <div class="card-header bg-white py-3 fw-bold">
            <i class="bi bi-arrow-counterclockwise me-2"></i> إفصاح: استهلاكات رصيد مُعكسة بسند قيد عكسي
            <span class="badge bg-warning text-dark ms-2"><?php echo count($reversedRows); ?> حركة</span>
        </div>
        <div class="card-body p-3">
            <div class="alert alert-info py-2 small mb-3">
                <i class="bi bi-info-circle me-1"></i>
                هذه الحركات أُلغيت بموجب سند قيد عكسي؛ <strong>لا تُحتسب</strong> ضمن المدفوع المحسوب أو أرصدة تحت الحساب القائمة،
                وصافي أثرها على الإيراد والتحصيل = <strong>0.00</strong>. تُعرض هنا للإفصاح والتتبع فقط.
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead>
                        <tr>
                            <th>سند التوزيع الأصلي</th>
                            <th>سند القيد العكسي</th>
                            <th>الفاتورة</th>
                            <th>المريض</th>
                            <th>المبلغ</th>
                            <th>المُعكِس</th>
                            <th>تاريخ العكس</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($reversedRows as $rv): ?>
                        <tr>
                            <td><?php echo htmlspecialchars($rv['exadv_receipt'] ?? ('#' . $rv['consumption_id'])); ?></td>
                            <td class="fw-bold text-danger"><?php echo htmlspecialchars($rv['reversal_receipt'] ?? '—'); ?></td>
                            <td><?php echo htmlspecialchars($rv['invoice_number'] ?? '—'); ?></td>
                            <td><?php echo htmlspecialchars(trim($rv['patient_name'] ?? '') ?: '—'); ?></td>
                            <td><?php echo number_format((float)$rv['amount_usd'], 2); ?> <?php echo $currency_symbol; ?></td>
                            <td><?php echo htmlspecialchars(trim($rv['reversed_by_name'] ?? '') ?: '—'); ?></td>
                            <td><?php echo !empty($rv['reversed_at']) ? date('Y/m/d', strtotime($rv['reversed_at'])) : '—'; ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr class="fw-bold">
                            <td colspan="4">الإجمالي (للإفصاح فقط — صافي الأثر صفر)</td>
                            <td><?php echo number_format($reversedTotal, 2); ?> <?php echo $currency_symbol; ?></td>
                            <td colspan="2"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php include '../../includes/footer.php'; ?>
