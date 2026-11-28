<?php
/**
 * ربط المصروفات الإرثية بسندات دفع صادرة (idempotent).
 * التشغيل: php migrations/run_backfill_expense_payments.php
 */
if (ob_get_level()) ob_end_clean();

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_NAME'] = '/migrations/run_backfill_expense_payments.php';
$_SERVER['REQUEST_URI'] = '/migrations/run_backfill_expense_payments.php';
session_start();
$_SESSION['user_id'] = 1;
$_SESSION['role_key'] = 'SUPER_ADMIN';

require dirname(__DIR__) . '/config/config.php';
header('Content-Type: text/plain; charset=utf-8');

$created = 0;
$skipped = 0;
try {
    $stmt = $pdo->query("SELECT * FROM operating_expenses WHERE payment_id IS NULL ORDER BY id ASC");
    $expenses = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    die("ERROR: " . $e->getMessage() . "\n");
}

foreach ($expenses as $e) {
    $amount = (float)$e['amount'];
    $base = (float)$e['amount_in_base_currency'];
    $rate = $base > 0 ? round($amount / $base, 6) : 1.0;
    $cc = !empty($e['cost_center_id']) ? (int)$e['cost_center_id'] : (!empty($e['department_id']) ? (int)$e['department_id'] : null);

    $ccName = '';
    if ($cc) {
        try {
            $cs = $pdo->prepare("SELECT department_name FROM departments WHERE id = ? LIMIT 1");
            $cs->execute([$cc]);
            $ccName = (string)$cs->fetchColumn();
        } catch (Throwable $ignore) {}
    }
    if (!empty($e['deleted_at']) || $e['approval_status'] === 'REJECTED') $status = 'CANCELLED';
    elseif ($e['approval_status'] === 'APPROVED') $status = 'COMPLETED';
    else $status = 'PENDING';

    $notes = 'مصروف تشغيلي ' . $e['expense_number'] . ' — ' . ($e['description_ar'] ?? '');
    if ($ccName !== '') $notes .= ' | مركز التكلفة: ' . $ccName;
    $paymentNumber = 'PAY-OUT-' . date('Ym', strtotime($e['expense_date'] ?: 'now')) . '-' . str_pad((string)$e['id'], 6, '0', STR_PAD_LEFT);

    try {
        $chk = $pdo->prepare("SELECT COUNT(*) FROM payments WHERE payment_number = ?");
        $chk->execute([$paymentNumber]);
        if ((int)$chk->fetchColumn() > 0) { $skipped++; continue; }

        $pdo->prepare("INSERT INTO payments (
            payment_number, payment_type_id, direction, source_type, source_id,
            amount, currency, exchange_rate, amount_in_base_currency, amount_in_usd,
            payment_method, payment_date, due_date, reference_number, notes, status,
            cost_center_id, beneficiary, tax_rate, tax_amount, bank_account,
            approval_status, created_by, created_at
            ) VALUES (?, 34, 'OUTGOING', 'EXPENSE', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())")
            ->execute([
                $paymentNumber, (int)$e['id'], $amount, $e['currency'] ?: 'USD', $rate,
                $base, $base, $e['payment_method'] ?: 'CASH', $e['expense_date'],
                $e['due_date'] ?: null, $e['reference_number'] ?: $e['expense_number'],
                $notes, $status, $cc, $e['beneficiary'] ?: null,
                $e['tax_rate'] ?? 0, $e['tax_amount'] ?? 0, $e['bank_account'] ?: null,
                $e['approval_status'] ?: 'PENDING_APPROVAL', $e['created_by'] ?: 1,
            ]);
        $paymentId = (int)$pdo->lastInsertId();
        $pdo->prepare("UPDATE operating_expenses SET payment_id = ? WHERE id = ?")->execute([$paymentId, (int)$e['id']]);
        $pdo->prepare("UPDATE operating_expenses SET cost_center_id = ? WHERE id = ? AND cost_center_id IS NULL")->execute([$cc, (int)$e['id']]);
        if (function_exists('logAudit')) {
            logAudit($pdo, 'INSERT', 'payments', $paymentId, null, [
                'payment_number' => $paymentNumber,
                'expense_id' => (int)$e['id'],
                'cost_center_id' => $cc,
                'status' => $status,
            ]);
        }
        $created++;
    } catch (Throwable $e2) {
        echo "WARN expense {$e['id']}: " . $e2->getMessage() . "\n";
    }
}

echo "CREATED=$created SKIPPED=$skipped DONE\n";
