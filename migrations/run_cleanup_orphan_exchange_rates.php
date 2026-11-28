<?php
/**
 * حذف صفوف exchange_rates للعملات غير المسجّلة في جدول currencies.
 * آمن للإعادة (idempotent). لا يحذف شيئاً دون --execute.
 *
 * التشغيل:
 *   php migrations/run_cleanup_orphan_exchange_rates.php           (معاينة)
 *   php migrations/run_cleanup_orphan_exchange_rates.php --execute  (تنفيذ)
 */
if (ob_get_level()) ob_end_clean();

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_NAME'] = '/migrations/run_cleanup_orphan_exchange_rates.php';
$_SERVER['REQUEST_URI'] = '/migrations/run_cleanup_orphan_exchange_rates.php';
session_start();
$_SESSION['user_id'] = 1;
$_SESSION['role_key'] = 'SUPER_ADMIN';

require dirname(__DIR__) . '/config/config.php';
header('Content-Type: text/plain; charset=utf-8');

$execute = in_array('--execute', $argv ?? [], true);

try {
    $totalBefore = (int)$pdo->query("SELECT COUNT(*) FROM exchange_rates")->fetchColumn();

    $groupSql = "SELECT er.target_currency, COUNT(*) AS rows_count, SUM(er.is_active = 1) AS active_count
                 FROM exchange_rates er
                 WHERE er.target_currency NOT IN (SELECT currency_code FROM currencies)
                 GROUP BY er.target_currency
                 ORDER BY er.target_currency";
    $groups = $pdo->query($groupSql)->fetchAll(PDO::FETCH_ASSOC);

    $orphanRows = 0;
    $orphanActive = 0;
    foreach ($groups as $g) {
        $orphanRows += (int)$g['rows_count'];
        $orphanActive += (int)$g['active_count'];
        echo "• {$g['target_currency']}: {$g['rows_count']} صفوف (نشطة: {$g['active_count']})\n";
    }

    echo "الإجمالي قبل: {$totalBefore}\n";
    echo "الصفوف المراد حذفها: {$orphanRows} (منها نشطة: {$orphanActive})\n";

    // تحذير: لا تُحذف الصفوف النشطة تلقائياً إن وُجدت — تُعطَّل أولاً ثم تُحذف في نفس التنفيذ
    if ($execute && $orphanRows > 0) {
        if ($orphanActive > 0) {
            $pdo->exec("UPDATE exchange_rates SET is_active = 0 WHERE target_currency NOT IN (SELECT currency_code FROM currencies)");
        }
        $stmt = $pdo->prepare("DELETE FROM exchange_rates WHERE target_currency NOT IN (SELECT currency_code FROM currencies)");
        $stmt->execute();
        $deleted = $stmt->rowCount();
        if (function_exists('logAudit')) {
            logAudit($pdo, 'DELETE', 'exchange_rates', 0, null, [
                'reason' => 'عملات غير مسجلة في جدول currencies',
                'deleted_rows' => $deleted,
            ]);
        }
        echo "تم حذف {$deleted} صف\n";
    } elseif (!$execute) {
        echo "DRY RUN — أضف --execute للتنفيذ الفعلي.\n";
    }

    $totalAfter = (int)$pdo->query("SELECT COUNT(*) FROM exchange_rates")->fetchColumn();
    echo "الإجمالي بعد: {$totalAfter}\nDONE\n";
} catch (Throwable $e) {
    http_response_code(500);
    echo "ERROR: " . $e->getMessage() . "\n";
}
