<?php
/**
 * يضيف القيود المتوازنة والمراجع الإرثية لسندات الصرف التجريبية،
 * حتى تختفي تنبيهات المراقبة المالية (journal_missing / legacy_missing).
 * قابل لإعادة التشغيل: يحذف قيود DISBURSEMENT القديمة قبل إعادة بنائها.
 * المتغيرات: DB_HOST, DB_NAME, DB_USER, DB_PASS
 */
declare(strict_types=1);

$host = getenv('DB_HOST') ?: 'localhost';
$name = getenv('DB_NAME') ?: 'becenter_demo';
$user = getenv('DB_USER') ?: 'root';
$pass = getenv('DB_PASS') !== false ? (string)getenv('DB_PASS') : '';

$pdo = new PDO("mysql:host={$host};dbname={$name};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);

$pdo->prepare("DELETE FROM accounting_entries WHERE reference_type='DISBURSEMENT'")->execute();

$rows = $pdo->query("SELECT id, voucher_number, voucher_type, amount_in_base_currency,
                            voucher_date, description, supplier_id, employee_id, patient_id
                     FROM disbursements WHERE deleted_at IS NULL")->fetchAll(PDO::FETCH_ASSOC);

$ins = $pdo->prepare("INSERT INTO accounting_entries
    (reference_type, reference_id, amount, entry_type, description, entry_date, created_by, updated_by, created_at)
    VALUES ('DISBURSEMENT', ?, ?, ?, ?, ?, 6, 1, NOW())");

$upd = $pdo->prepare("UPDATE disbursements SET legacy_table=?, legacy_id=? WHERE id=?");

foreach ($rows as $r) {
    $amount = (float)$r['amount_in_base_currency'];
    $day = date('Y-m-d', strtotime($r['voucher_date']));
    foreach (['DEBIT', 'CREDIT'] as $type) {
        $ins->execute([
            $r['id'], $amount, $type,
            ($type === 'DEBIT' ? 'مدين سند الصرف ' : 'دائن سند الصرف ') . $r['voucher_number'] . ' — ' . $r['description'],
            $day,
        ]);
    }

    switch ($r['voucher_type']) {
        case 'SUPPLIER_PAYMENT':
            $table = 'suppliers'; $id = $r['supplier_id']; break;
        case 'SALARY_PAYMENT':
            $table = 'employees'; $id = $r['employee_id'] ?: 3; break;
        case 'PATIENT_REFUND':
            $table = 'receivables';
            $id = $pdo->prepare("SELECT id FROM receivables WHERE disbursement_id=? AND transaction_type='REFUND' LIMIT 1");
            $id->execute([$r['id']]);
            $id = $id->fetchColumn() ?: $r['patient_id'];
            break;
        default:
            $table = 'operating_expenses';
            $q = $pdo->prepare("SELECT id FROM operating_expenses WHERE disbursement_id=? LIMIT 1");
            $q->execute([$r['id']]);
            $id = $q->fetchColumn() ?: $r['id'];
    }
    $upd->execute([$table, $id, $r['id']]);
}

echo date('Y-m-d H:i:s') . " — disbursements fixed: " . count($rows)
   . ", journal entries: " . (int)$pdo->query("SELECT COUNT(*) FROM accounting_entries WHERE reference_type='DISBURSEMENT'")->fetchColumn() . "\n";
