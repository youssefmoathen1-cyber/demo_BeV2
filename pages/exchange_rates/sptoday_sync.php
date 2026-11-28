<?php
/**
 * جلب أسعار صرف sp-today وتحديثها — يستدعى من زر «جلب من sp-today» أو cron كل 30 دقيقة.
 * الاستجابة JSON.
 */
define('MMC_API_PUBLIC_ENTRY', true);
define('ACCESS_ALLOWED', true);
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/helpers.php';

header('Content-Type: application/json; charset=utf-8');

$force = !empty($_GET['force'])
    || ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['force']))
    || in_array('--force', $argv ?? [], true);

$isCli = (PHP_SAPI === 'cli');
$isCron = !empty($_GET['cron_key']) && defined('SYNC_CRON_KEY') && hash_equals((string)SYNC_CRON_KEY, (string)$_GET['cron_key']);
if (!$isCli && !$isCron) {
    if (!isset($_SESSION['user_id'])) {
        echo json_encode(['success' => false, 'message' => 'يجب تسجيل الدخول']);
        exit;
    }
    if (!canEdit('exchange_rates')) {
        echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية التعديل']);
        exit;
    }
}

try {
    if (!$force && !$isCron && !sptoday_is_due(30)) {
        $cache = sptoday_read_cache();
        echo json_encode([
            'success' => true,
            'skipped' => true,
            'message' => 'تم الجلب مؤخراً — لا حاجة لتحديث جديد (آخر جلب: ' . ($cache['fetched_at'] ?? '?') . ')',
            'fetched_at' => $cache['fetched_at'] ?? null,
        ]);
        exit;
    }

    $rates = sptoday_fetch_rates();
    list($updated, $skipped) = sptoday_store_rates($pdo, $rates);
    $staleDeleted = sptoday_delete_stale_rates($pdo, 72);
    sptoday_write_cache($rates);

    echo json_encode([
        'success' => true,
        'message' => "تم تحديث {$updated} سعر صرف من sp-today.com" . ($staleDeleted > 0 ? "، وحذف {$staleDeleted} سعر قديم (أكثر من 72 ساعة)" : ''),
        'updated_count' => $updated,
        'stale_deleted' => $staleDeleted,
        'rates' => $rates,
        'fetched_at' => date('Y-m-d H:i:s'),
    ]);
} catch (Throwable $e) {
    error_log('sptoday_endpoint: ' . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'فشل جلب الأسعار: ' . $e->getMessage()]);
}
