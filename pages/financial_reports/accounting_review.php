<?php
// pages/financial_reports/accounting_review.php
// تقرير الحالات المحاسبية المعلّقة التي تحتاج قرار المحاسب
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}
require_once '../../config/config.php';
require_once '../../includes/helpers.php';

if (!isAdminOrAccountant()) {
    showMessage('error', 'ليس لديك صلاحية المراجعة المحاسبية');
    echo "<script>window.location.href='../../unauthorized.php';</script>";
    exit;
}

$notice = '';

// =====================================================
// تنفيذ القرار
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $notice = 'error|طلب غير صالح. يرجى تحديث الصفحة والمحاولة مرة أخرى.';
    } else {
        $invoiceId = (int)($_POST['invoice_id'] ?? 0);
        $issueType = (string)($_POST['issue_type'] ?? '');
        $decision  = (string)($_POST['decision'] ?? '');
        $note      = trim((string)($_POST['note'] ?? ''));

        $allowed = [
            'overpaid'       => ['refund', 'credit', 'no_action'],
            'cancelled_paid' => ['refund', 'write_off', 'no_action'],
            'wrong_total'    => ['fix_total', 'no_action'],
        ];

        if ($invoiceId <= 0 || !isset($allowed[$issueType]) || !in_array($decision, $allowed[$issueType], true)) {
            $notice = 'error|بيانات القرار غير صالحة.';
        } else {
            try {
                $stmt = $pdo->prepare("
                    SELECT i.*, p.id AS patient_db_id, p.first_name, p.father_name, p.last_name, p.patient_number
                    FROM invoices i LEFT JOIN patients p ON p.id = i.patient_id
                    WHERE i.id = ? AND i.deleted_at IS NULL
                ");
                $stmt->execute([$invoiceId]);
                $inv = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$inv) {
                    throw new Exception('الفاتورة غير موجودة');
                }
                $patientId = (int)($inv['patient_db_id'] ?? 0);
                $uid = (int)($_SESSION['user_id'] ?? 0);

                // بيانات السند الأصلي لتحديد العملة وسعر الصرف
                $src = $pdo->prepare("
                    SELECT paid_currency, exchange_rate FROM receivables
                    WHERE invoice_id = ? AND deleted_at IS NULL AND transaction_type IN ('PAYMENT','ExADV')
                    ORDER BY id LIMIT 1
                ");
                $src->execute([$invoiceId]);
                $srcRow = $src->fetch(PDO::FETCH_ASSOC);
                $currency = $srcRow['paid_currency'] ?? ($inv['currency'] ?? 'USD');
                $rate = (float)($srcRow['exchange_rate'] ?? 1);
                if ($rate <= 0) $rate = 1;

                $methodStmt = $pdo->query("SELECT id FROM payment_methods WHERE is_active = 1 ORDER BY sort_order LIMIT 1");
                $methodId = (int)($methodStmt->fetchColumn() ?: 1);

                $amountUsd = 0;
                $receiptId = null;
                $receiptNumber = null;
                $needNumbers = in_array($decision, ['refund', 'credit'], true);

                // توليد الأرقام خارج المعاملة (generateInvoiceNumber ينفّذ DDL)
                if ($needNumbers) {
                    $receiptNumber = generateInvoiceNumber($pdo, 'receivables', $decision === 'credit' ? 'RCP' : 'REF');
                    $advNumber = $decision === 'credit' ? generateInvoiceNumber($pdo, 'receivables', 'ADV') : null;
                    $batchId = generateBatchId();
                }

                $pdo->beginTransaction();

                if ($issueType === 'overpaid') {
                    $amountUsd = round((float)$inv['paid_amount'] - (float)$inv['total_amount'], 2);
                    if ($amountUsd <= 0) throw new Exception('لم يعد هناك دفع زائد في هذه الفاتورة');

                    if ($decision === 'refund' || $decision === 'credit') {
                        $localAmount = round($amountUsd * $rate, 2);
                        if ($decision === 'refund') {
                            $st = $pdo->prepare("
                                INSERT INTO receivables
                                (receipt_number, batch_id, invoice_id, patient_id, amount_paid, paid_currency,
                                 exchange_rate, amount_in_usd, payment_date, method_id, notes, status, transaction_type, created_by, created_at)
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), ?, ?, 'COMPLETED', 'REFUND', ?, NOW())
                            ");
                            $st->execute([$receiptNumber, $batchId, $invoiceId, $patientId, -$localAmount, $currency,
                                $rate, -$amountUsd, $methodId, 'رد دفع زائد: ' . ($note ?: $inv['invoice_number']), $uid]);
                            $receiptId = (int)$pdo->lastInsertId();
                        } else {
                            $st = $pdo->prepare("
                                INSERT INTO receivables
                                (receipt_number, advance_number, batch_id, invoice_id, patient_id, amount_paid, paid_currency,
                                 exchange_rate, amount_in_usd, payment_date, method_id, notes, status, transaction_type, created_by, created_at)
                                VALUES (?, ?, ?, NULL, ?, ?, ?, ?, ?, CURDATE(), ?, ?, 'COMPLETED', 'ADVANCE', ?, NOW())
                            ");
                            $st->execute([$receiptNumber, $advNumber, $batchId, $patientId, $localAmount, $currency,
                                $rate, $amountUsd, $methodId, 'تحويل دفع زائد إلى رصيد: ' . ($note ?: $inv['invoice_number']), $uid]);
                            $receiptId = (int)$pdo->lastInsertId();

                            $st = $pdo->prepare("
                                INSERT INTO patient_credits
                                (patient_id, credit_usd, original_currency, original_amount, original_rate,
                                 source_receipt_id, source_invoice_id, status, remaining_usd, created_by, updated_by, created_at)
                                VALUES (?, ?, ?, ?, ?, ?, ?, 'ACTIVE', ?, ?, ?, NOW())
                            ");
                            $st->execute([$patientId, $amountUsd, $currency, $localAmount, $rate, $receiptId, $invoiceId, $amountUsd, $uid, $uid]);
                        }

                        // إعادة المبلغ المدفوع للفاتورة إلى إجماليها بعد إخراج الزائد
                        $st = $pdo->prepare("UPDATE invoices SET paid_amount = total_amount, remaining_amount = 0, status = 'PAID', is_paid = 1, updated_at = NOW() WHERE id = ?");
                        $st->execute([$invoiceId]);
                    }
                } elseif ($issueType === 'cancelled_paid') {
                    $amountUsd = round((float)$inv['paid_amount'], 2);
                    if ($amountUsd <= 0) throw new Exception('لا توجد مدفوعات على هذه الفاتورة');

                    if ($decision === 'refund') {
                        $localAmount = round($amountUsd * $rate, 2);
                        $st = $pdo->prepare("
                            INSERT INTO receivables
                            (receipt_number, batch_id, invoice_id, patient_id, amount_paid, paid_currency,
                             exchange_rate, amount_in_usd, payment_date, method_id, notes, status, transaction_type, created_by, created_at)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), ?, ?, 'COMPLETED', 'REFUND', ?, NOW())
                        ");
                        $st->execute([$receiptNumber, $batchId, $invoiceId, $patientId, -$localAmount, $currency,
                            $rate, -$amountUsd, $methodId, 'رد مدفوعات فاتورة ملغاة: ' . ($note ?: $inv['invoice_number']), $uid]);
                        $receiptId = (int)$pdo->lastInsertId();
                    }
                } elseif ($issueType === 'wrong_total') {
                    $expected = round((float)$inv['subtotal'] - (float)$inv['discount_amount'] + (float)$inv['tax_amount'], 2);
                    if ($decision === 'fix_total') {
                        $st = $pdo->prepare("UPDATE invoices SET total_amount = ?, remaining_amount = GREATEST(0, ? - paid_amount), updated_at = NOW() WHERE id = ?");
                        $st->execute([$expected, $expected, $invoiceId]);
                    }
                    $amountUsd = $expected;
                }

                $st = $pdo->prepare("
                    INSERT INTO accounting_review_decisions
                    (invoice_id, issue_type, decision, note, amount_usd, receipt_id, created_by, created_at, updated_by, updated_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?, NOW())
                    ON DUPLICATE KEY UPDATE
                        decision = VALUES(decision), note = VALUES(note), amount_usd = VALUES(amount_usd),
                        receipt_id = VALUES(receipt_id), updated_by = VALUES(updated_by), updated_at = NOW()
                ");
                $st->execute([$invoiceId, $issueType, $decision, $note ?: null, $amountUsd ?: null, $receiptId, $uid, $uid]);

                logAudit($pdo, 'REVIEW_DECISION', 'invoices', $invoiceId, null, [
                    'issue' => $issueType, 'decision' => $decision, 'amount_usd' => $amountUsd,
                    'receipt' => $receiptNumber, 'note' => $note
                ]);

                $pdo->commit();
                $notice = 'success|تم تسجيل القرار بنجاح' . ($receiptNumber ? ' — السند: ' . $receiptNumber : '');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                error_log('accounting_review: ' . $e->getMessage());
                $notice = 'error|تعذّر تنفيذ القرار: ' . $e->getMessage();
            }
        }
    }
}

// =====================================================
// جلب الحالات والقرارات
// =====================================================
$decisions = [];
try {
    foreach ($pdo->query("SELECT * FROM accounting_review_decisions") as $d) {
        $decisions[$d['invoice_id'] . '|' . $d['issue_type']] = $d;
    }
} catch (Throwable $e) {
    $decisions = [];
}

function patientNameOf($row) {
    return trim(($row['first_name'] ?? '') . ' ' . ($row['father_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
}

function renderCaseRow($row, $issueType, $decisions, $badgeClass, $extraCells, $options) {
    $key = $row['id'] . '|' . $issueType;
    $decision = $decisions[$key] ?? null;
    $done = $decision !== null;
    echo '<tr' . ($done ? ' class="table-secondary"' : '') . '>';
    echo '<td><strong>' . htmlspecialchars($row['invoice_number']) . '</strong><br><small class="text-muted">' . formatDate($row['invoice_date']) . '</small></td>';
    echo '<td>' . htmlspecialchars(patientNameOf($row)) . '<br><small class="text-muted">' . htmlspecialchars($row['patient_number'] ?? '') . '</small></td>';
    echo $extraCells;
    echo '<td>';
    if ($done) {
        echo '<span class="badge bg-success">تمت المراجعة</span><br><small class="text-muted">' . htmlspecialchars($decision['decision']) . '</small>';
        if (!empty($decision['note'])) echo '<br><small>' . htmlspecialchars($decision['note']) . '</small>';
    } else {
        echo '<span class="badge ' . $badgeClass . '">بانتظار القرار</span>';
    }
    echo '</td>';
    echo '<td>';
    if (!$done) {
        echo '<form method="POST" class="d-flex gap-1 flex-wrap" onsubmit="return confirm(\'تأكيد تنفيذ القرار؟\');">';
        echo '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($_SESSION['csrf_token'] ?? '') . '">';
        echo '<input type="hidden" name="invoice_id" value="' . (int)$row['id'] . '">';
        echo '<input type="hidden" name="issue_type" value="' . $issueType . '">';
        echo '<select class="form-select form-select-sm" name="decision" style="width:auto" required>';
        foreach ($options as $val => $label) echo '<option value="' . $val . '">' . $label . '</option>';
        echo '</select>';
        echo '<input type="text" class="form-control form-control-sm" name="note" placeholder="ملاحظة" style="width:110px">';
        echo '<button type="submit" class="btn btn-sm btn-primary">تنفيذ</button>';
        echo '</form>';
    } else {
        echo '<a href="../invoices/view_invoice.php?id=' . (int)$row['id'] . '" target="_blank" class="btn btn-sm btn-outline-primary">الفاتورة</a>';
    }
    echo '</td>';
    echo '</tr>';
}

$csrf = generateCSRFToken();
include '../../includes/header.php';
?>

<div class="container-fluid py-3">
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-clipboard2-check me-2"></i>الحالات المحاسبية المعلّقة</h2>
                <p class="mb-0 small">حالات لا تُصحّح آلياً وتحتاج قرار المحاسب — تُغلق بتسجيل القرار</p>
            </div>
            <a href="Check_movments.php?module=invoices" class="btn btn-light"><i class="bi bi-shield-check me-1"></i>لوحة التدقيق</a>
        </div>
    </div>

    <?php if ($notice): ?>
        <?php [$type, $text] = explode('|', $notice, 2); ?>
        <div class="alert alert-<?php echo $type === 'success' ? 'success' : 'danger'; ?>"><?php echo htmlspecialchars($text); ?></div>
    <?php endif; ?>

    <?php
    $sections = [
        'overpaid' => [
            'title' => 'دفع زائد عن إجمالي الفاتورة',
            'icon'  => 'bi-cash-coin',
            'color' => 'text-warning',
            'badge' => 'bg-warning text-dark',
            'sql'   => "SELECT i.*, p.first_name, p.father_name, p.last_name, p.patient_number,
                               (i.paid_amount - i.total_amount) AS diff_amount
                        FROM invoices i LEFT JOIN patients p ON p.id = i.patient_id
                        WHERE i.status != 'CANCELLED' AND i.paid_amount > i.total_amount + 0.01 AND i.deleted_at IS NULL
                        ORDER BY i.id",
            'options' => ['refund' => 'رد الفائض', 'credit' => 'تحويل لرصيد', 'no_action' => 'لا إجراء'],
            'cells' => function ($r) {
                return '<td class="text-danger"><strong>' . number_format((float)$r['diff_amount'], 2) . '</strong> $</td>'
                     . '<td>' . number_format((float)$r['total_amount'], 2) . ' / ' . number_format((float)$r['paid_amount'], 2) . ' $</td>';
            },
            'heads' => '<th>الفاتورة</th><th>المريض</th><th>الزيادة</th><th>الإجمالي / المدفوع</th>',
        ],
        'cancelled_paid' => [
            'title' => 'فواتير ملغاة عليها مدفوعات',
            'icon'  => 'bi-x-circle',
            'color' => 'text-danger',
            'badge' => 'bg-danger',
            'sql'   => "SELECT i.*, p.first_name, p.father_name, p.last_name, p.patient_number
                        FROM invoices i LEFT JOIN patients p ON p.id = i.patient_id
                        WHERE i.status = 'CANCELLED' AND i.paid_amount > 0.001 AND i.deleted_at IS NULL
                        ORDER BY i.id",
            'options' => ['refund' => 'رد المبلغ', 'write_off' => 'إغلاق محاسبي', 'no_action' => 'لا إجراء'],
            'cells' => function ($r) {
                return '<td class="text-danger"><strong>' . number_format((float)$r['paid_amount'], 2) . '</strong> $</td>'
                     . '<td>' . number_format((float)$r['total_amount'], 2) . ' $</td>';
            },
            'heads' => '<th>الفاتورة</th><th>المريض</th><th>المدفوع</th><th>الإجمالي</th>',
        ],
        'wrong_total' => [
            'title' => 'إجمالي فاتورة لا يطابق معادلة الخصم/الضريبة',
            'icon'  => 'bi-calculator',
            'color' => 'text-info',
            'badge' => 'bg-info text-dark',
            'sql'   => "SELECT i.*, p.first_name, p.father_name, p.last_name, p.patient_number,
                               (i.subtotal - i.discount_amount + i.tax_amount) AS expected_total
                        FROM invoices i LEFT JOIN patients p ON p.id = i.patient_id
                        WHERE i.deleted_at IS NULL AND ABS(i.total_amount - (i.subtotal - i.discount_amount + i.tax_amount)) > 0.01
                        ORDER BY i.id",
            'options' => ['fix_total' => 'تصحيح الإجمالي', 'no_action' => 'إبقاء تاريخي'],
            'cells' => function ($r) {
                return '<td>' . number_format((float)$r['total_amount'], 2) . ' $</td>'
                     . '<td class="text-success"><strong>' . number_format((float)$r['expected_total'], 2) . '</strong> $</td>';
            },
            'heads' => '<th>الفاتورة</th><th>المريض</th><th>المخزّن</th><th>المتوقع</th>',
        ],
    ];

    foreach ($sections as $type => $cfg):
        $rows = $pdo->query($cfg['sql'])->fetchAll(PDO::FETCH_ASSOC);
        $open = 0;
        foreach ($rows as $r) if (!isset($decisions[$r['id'] . '|' . $type])) $open++;
    ?>
        <div class="card shadow-sm mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                <h6 class="mb-0"><i class="bi <?php echo $cfg['icon']; ?> <?php echo $cfg['color']; ?> me-2"></i><?php echo $cfg['title']; ?></h6>
                <span class="badge bg-secondary">المفتوح: <?php echo $open; ?> / <?php echo count($rows); ?></span>
            </div>
            <div class="card-body p-0">
                <?php if (empty($rows)): ?>
                    <div class="empty-state p-4"><p class="text-muted mb-0">لا توجد حالات في هذا القسم</p></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead class="table-light">
                                <tr><?php echo $cfg['heads']; ?><th>الحالة</th><th>القرار</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rows as $r): ?>
                                    <?php renderCaseRow($r, $type, $decisions, $cfg['badge'], $cfg['cells']($r), $cfg['options']); ?>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    <?php endforeach; ?>

    <?php
    $history = $pdo->query("
        SELECT d.*, i.invoice_number, i.invoice_date
        FROM accounting_review_decisions d LEFT JOIN invoices i ON i.id = d.invoice_id
        ORDER BY d.updated_at DESC LIMIT 20
    ")->fetchAll(PDO::FETCH_ASSOC);
    if ($history): ?>
        <div class="card shadow-sm">
            <div class="card-header"><h6 class="mb-0"><i class="bi bi-clock-history me-2"></i>آخر القرارات</h6></div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead class="table-light"><tr><th>الفاتورة</th><th>نوع الحالة</th><th>القرار</th><th>المبلغ</th><th>الملاحظة</th><th>التاريخ</th></tr></thead>
                        <tbody>
                            <?php foreach ($history as $h): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($h['invoice_number'] ?? ('#' . $h['invoice_id'])); ?></td>
                                    <td><?php echo htmlspecialchars($h['issue_type']); ?></td>
                                    <td><?php echo htmlspecialchars($h['decision']); ?></td>
                                    <td><?php echo $h['amount_usd'] !== null ? number_format((float)$h['amount_usd'], 2) . ' $' : '—'; ?></td>
                                    <td><?php echo htmlspecialchars($h['note'] ?? '—'); ?></td>
                                    <td><?php echo htmlspecialchars($h['updated_at'] ?? ''); ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>

<?php include '../../includes/footer.php'; ?>
