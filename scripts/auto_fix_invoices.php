<?php
/**
 * ضبط تلقائي لحالات الفواتير (self-healing)
 *
 * يُصحّح أي تعارض بين المبالغ والحالة:
 *   - PAID  بمتبقي > 0      => PARTIAL
 *   - ISSUED بمدفوع > 0     => PARTIAL
 *   - PARTIAL/ISSUED بمتبقي 0 => PAID
 *   - علم is_paid المخالف للمتبقي
 * تُحترم الحالات CANCELLED / DRAFT / OVERDUE ولا تُغيَّر.
 *
 * التشغيل اليدوي:
 *   php scripts/auto_fix_invoices.php
 *
 * الجدولة المقترحة (يومياً 03:10):
 *   10 3 * * * /usr/bin/php /www/wwwroot/becenter.co/scripts/auto_fix_invoices.php >> /www/wwwroot/becenter.co/logs/auto_fix_invoices.log 2>&1
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

// تجنّب تحذيرات config.php عند التشغيل من سطر الأوامر
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['PHP_SELF'] = basename(__FILE__);

define('PUBLIC_LANDING_PAGE', true);
require_once __DIR__ . '/../config/config.php';

$logFile = __DIR__ . '/../logs/auto_fix_invoices.log';

function writeAutoFixLog($file, $message) {
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL;
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}

$result = [
    'paid_to_partial'  => 0,
    'issued_to_partial'=> 0,
    'to_paid'          => 0,
    'is_paid_fixed'    => 0,
];

try {
    $pdo->beginTransaction();

    // 1) فاتورة مدفوعة بالكامل في الحالة لكنها تحمل متبقياً => جزئية
    $st = $pdo->prepare("UPDATE invoices SET status = CASE WHEN paid_amount > 0.001 THEN 'PARTIAL' ELSE 'ISSUED' END,
                         is_paid = 0, updated_at = NOW()
                         WHERE status = 'PAID' AND remaining_amount > 0.001 AND deleted_at IS NULL");
    $st->execute();
    $result['paid_to_partial'] = $st->rowCount();

    // 2) فاتورة صادرة عليها مدفوع فعلي => جزئية
    $st = $pdo->prepare("UPDATE invoices SET status = 'PARTIAL', is_paid = 0, updated_at = NOW()
                         WHERE status = 'ISSUED' AND paid_amount > 0.001 AND remaining_amount > 0.001 AND deleted_at IS NULL");
    $st->execute();
    $result['issued_to_partial'] = $st->rowCount();

    // 3) فاتورة جزئية/صادرة أُغلقت فعلياً => مدفوعة
    $st = $pdo->prepare("UPDATE invoices SET status = 'PAID', is_paid = 1, updated_at = NOW()
                         WHERE status IN ('PARTIAL','ISSUED') AND remaining_amount <= 0.001 AND deleted_at IS NULL");
    $st->execute();
    $result['to_paid'] = $st->rowCount();

    // 4) توحيد علم is_paid مع المتبقي (بيانات قديمة) — دون لمس updated_at
    $st = $pdo->prepare("UPDATE invoices SET is_paid = 1
                         WHERE status = 'PAID' AND remaining_amount <= 0.001 AND is_paid = 0 AND deleted_at IS NULL");
    $st->execute();
    $legacyPaid = $st->rowCount();

    $st = $pdo->prepare("UPDATE invoices SET is_paid = 0
                         WHERE is_paid = 1 AND remaining_amount > 0.001 AND deleted_at IS NULL
                           AND status NOT IN ('CANCELLED','DRAFT','OVERDUE')");
    $st->execute();
    $legacyUnpaid = $st->rowCount();
    $result['is_paid_fixed'] = $legacyPaid + $legacyUnpaid;

    $total = array_sum($result);
    if ($total > 0 && function_exists('logAudit')) {
        logAudit($pdo, 'AUTO_FIX', 'invoices', null, null, $result);
    }

    $pdo->commit();
    $message = $total > 0
        ? "تم تصحيح {$total} فاتورة: " . json_encode($result, JSON_UNESCAPED_UNICODE)
        : 'لا توجد فواتير تحتاج تصحيحاً';
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $message = 'خطأ: ' . $e->getMessage();
    error_log('auto_fix_invoices: ' . $e->getMessage());
}

writeAutoFixLog($logFile, $message);
echo $message . PHP_EOL;
