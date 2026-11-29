<?php
/**
 * فحص صحة بيانات النسخة التجريبية بعد أي استيراد أو نشر.
 * الاستخدام: php scripts/health_check.php
 * المتغيرات: DB_HOST, DB_NAME, DB_USER, DB_PASS
 */
declare(strict_types=1);

$host = getenv('DB_HOST') ?: 'localhost';
$name = getenv('DB_NAME') ?: 'becenter_demo';
$user = getenv('DB_USER') ?: 'root';
$pass = getenv('DB_PASS') !== false ? (string)getenv('DB_PASS') : '';

try {
    $pdo = new PDO("mysql:host={$host};dbname={$name};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
} catch (Throwable $e) {
    fwrite(STDERR, "❌ اتصال قاعدة البيانات فشل: {$e->getMessage()}\n");
    exit(1);
}

$expected = [
    'patients' => 12, 'patient_visits' => 14, 'visit_procedures' => 50,
    'invoices' => 14, 'invoice_items' => 50, 'receivables' => 26,
    'payments' => 26, 'disbursements' => 12, 'patient_credits' => 6,
    'users' => 6, 'modules' => 78,
];

$fail = 0;
foreach ($expected as $table => $want) {
    $got = (int)$pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
    $ok = $got === $want;
    if (!$ok) $fail++;
    echo ($ok ? '✅' : '❌') . " {$table}: {$got} (المتوقع {$want})\n";
}

$checks = [
    'ربط السندات بحركات الدفع' => "SELECT COUNT(*) FROM receivables WHERE payment_id IS NOT NULL",
    'سندات غير مربوطة بحركاتها' => "SELECT COUNT(*) FROM receivables r WHERE r.id IN (SELECT receivable_id FROM payments WHERE receivable_id IS NOT NULL) AND r.payment_id IS NULL",
    'فواتير متوازنة (paid+remaining=total)' => "SELECT COUNT(*) FROM invoices WHERE ABS(paid_amount + remaining_amount - total_amount) > 0.001",
];
foreach ($checks as $label => $sql) {
    $v = (int)$pdo->query($sql)->fetchColumn();
    $ok = in_array($label, ['سندات غير مربوطة بحركاتها', 'فواتير متوازنة (paid+remaining=total)'], true) ? $v === 0 : $v > 0;
    if (!$ok) $fail++;
    echo ($ok ? '✅' : '❌') . " {$label}: {$v}\n";
}

$period = $pdo->query("SELECT MIN(payment_date) mn, MAX(payment_date) mx FROM receivables")->fetch();
echo "ℹ️  الفترة: {$period['mn']} → {$period['mx']}\n";

if ($fail > 0) {
    fwrite(STDERR, "❌ فحص صحة البيانات فشل ({$fail} مشكلة)\n");
    exit(1);
}
echo "✅ جميع فحوصات البيانات نجحت\n";
