<?php
/**
 * تصدير بيانات النسخة التجريبية من قاعدة becenter_demo إلى Database/02_seed_demo.sql
 * الاستخدام: php scripts/export_demo_seed.php
 * المتغيرات: MYSQLDUMP, DEMO_DB, DB_USER, DB_PASS
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$dump = getenv('MYSQLDUMP') ?: 'mysqldump';
$db = getenv('DEMO_DB') ?: 'becenter_demo';
$user = getenv('DB_USER') ?: 'root';
$pass = getenv('DB_PASS') !== false ? (string)getenv('DB_PASS') : '';

$tables = [
    'roles', 'modules', 'role_permissions', 'departments', 'services',
    'payment_methods', 'payment_types', 'expense_categories', 'salary_systems',
    'shifts', 'system_settings', 'currencies', 'exchange_rates', 'teeth',
    'laboratories', 'employees', 'users', 'patients', 'patient_teeth',
    'patient_visits', 'visit_procedures', 'invoices', 'invoice_items',
    'invoice_payments', 'receivables', 'payments', 'patient_credits',
    'patient_credit_consumptions', 'disbursements', 'disbursement_approvals',
    'operating_expenses', 'cash_closings', 'accounting_entries', 'audit_logs', 'invoice_number_sequence',
];

$cmd = [$dump, '-u', $user];
if ($pass !== '') $cmd[] = '--password=' . $pass;
$cmd = array_merge($cmd, [
    '--default-character-set=utf8mb4', '--no-create-info', '--skip-add-locks',
    '--skip-comments', '--set-gtid-purged=OFF', $db,
], $tables);

$raw = $root . '/Database/_seed_raw.sql';
$pipes = [];
$proc = proc_open($cmd, [1 => ['file', $raw, 'w'], 2 => ['pipe', 'w']], $pipes);
if (!is_resource($proc)) throw new RuntimeException('تعذّر تشغيل mysqldump');
$err = stream_get_contents($pipes[2]);
fclose($pipes[2]);
$code = proc_close($proc);
if ($code !== 0) throw new RuntimeException('mysqldump فشل: ' . $err);

$header = <<<'SQL'
-- ============================================================
-- MMC ClinicFlow — نسخة تجريبية (Demo) — بيانات البذرة
-- المستودع: demo_BeV2   |   المدينة: إدلب، سوريا
-- الفترة: 01-11-2026 → 28-11-2026
-- المحتوى: 12 مريضاً، 14 زيارة، 50 إجراءً، 14 فاتورة،
--          18 سند قبض (منها 6 دفعات تحت الحساب)، 6 توزيعات ExADV،
--          2 مرتجع، 12 سند صرف، 26 حركة دفع موحّدة، 6 مستخدمين.
-- كلمة مرور جميع الحسابات التجريبية: Demo@2026
-- ============================================================

SET FOREIGN_KEY_CHECKS = 0;
SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';

SQL;
file_put_contents($root . '/Database/02_seed_demo.sql', $header . file_get_contents($raw) . "\nSET FOREIGN_KEY_CHECKS = 1;\n");
unlink($raw);
echo 'تم تصدير: Database/02_seed_demo.sql (' . filesize($root . '/Database/02_seed_demo.sql') . " bytes)\n";
