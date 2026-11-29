<?php
/** إنشاء إقفالات صندوق للأيام الثلاثة الأخيرة التي فيها حركات (يمنع تنبيه cash.missing_closing). */
$host = getenv('DB_HOST') ?: 'localhost';
$name = getenv('DB_NAME') ?: 'becenter_demo';
$user = getenv('DB_USER') ?: 'root';
$pass = getenv('DB_PASS') !== false ? (string)getenv('DB_PASS') : '';
$pdo = new PDO("mysql:host={$host};dbname={$name};charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$created = 0;
for ($i = 1; $i <= 3; $i++) {
    $day = date('Y-m-d', strtotime("-{$i} day"));
    $q = $pdo->prepare("SELECT
        (SELECT COUNT(*) FROM receivables WHERE DATE(payment_date)=? AND deleted_at IS NULL) +
        (SELECT COUNT(*) FROM disbursements WHERE voucher_date=? AND deleted_at IS NULL AND status='PAID') +
        (SELECT COUNT(*) FROM operating_expenses WHERE expense_date=? AND deleted_at IS NULL AND approval_status='APPROVED')");
    $q->execute([$day, $day, $day]);
    $tx = (int)$q->fetchColumn();
    if ($tx === 0) continue;

    $q = $pdo->prepare("SELECT id, status FROM cash_closings WHERE closing_date=? AND deleted_at IS NULL LIMIT 1");
    $q->execute([$day]);
    $existing = $q->fetch(PDO::FETCH_ASSOC);

    $q = $pdo->prepare("SELECT COALESCE(SUM(amount_in_usd),0) FROM receivables
        WHERE DATE(payment_date)=? AND deleted_at IS NULL AND status='COMPLETED'
          AND transaction_type IN ('PAYMENT','ADVANCE')
          AND id NOT IN (SELECT receivable_id FROM patient_credit_consumptions WHERE receivable_id IS NOT NULL)");
    $q->execute([$day]);
    $in = (float)$q->fetchColumn();

    $q = $pdo->prepare("SELECT COALESCE(SUM(amount_in_base_currency),0) FROM disbursements
        WHERE voucher_date=? AND deleted_at IS NULL AND status='PAID'");
    $q->execute([$day]);
    $out = (float)$q->fetchColumn();
    $net = round($in - $out, 2);

    $data = [$in, $out, $net, $net, $net];
    if ($existing) {
        $pdo->prepare("UPDATE cash_closings SET status='CLOSED', expected_in=?, expected_out=?,
            expected_net=?, counted_total=?, closing_balance=?, closed_by=1, closed_at=NOW(),
            notes='إقفال تجريبي — نسخة إدلب' WHERE id=?")->execute([...$data, $existing['id']]);
    } else {
        $pdo->prepare("INSERT INTO cash_closings
            (closing_date, status, opening_balance, expected_in, expected_out, expected_net,
             counted_total, variance, closing_balance, notes, created_by, closed_by, closed_at)
            VALUES (?, 'CLOSED', 0, ?, ?, ?, ?, 0, ?, ?, 1, 1, NOW())")
            ->execute([$day, ...$data, 'إقفال تجريبي — نسخة إدلب']);
    }
    $created++;
}
echo date('Y-m-d H:i:s') . " — cash closings created: {$created}\n";
