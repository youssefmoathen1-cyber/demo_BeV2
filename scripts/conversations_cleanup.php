<?php
/**
 * تنظيف المحادثات الخاملة (الإشعارات المركزية).
 * CLI: php scripts/conversations_cleanup.php [--days N] [--dry-run]
 * يحذف المحادثات التي لم يحدث فيها نشاط (أحدث رسالة، أو تاريخ الإنشاء إن لم توجد رسائل)
 * منذ أكثر من N يوماً. الافتراضي N=30.
 * تُستدعى من كرون يومي: 0 4 * * * php scripts/conversations_cleanup.php --days=30
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

$days = 30;
$dryRun = false;
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--dry-run') {
        $dryRun = true;
    } elseif (preg_match('/^--days=(\d+)$/', $a, $m)) {
        $days = (int)$m[1];
    } elseif (preg_match('/^--days (\d+)$/', $a, $m)) {
        $days = (int)$m[1];
    }
}
$days = max(0, (int)$days);
$cutoff = date('Y-m-d H:i:s', time() - $days * 86400);

require_once __DIR__ . '/../config/env.php';
$dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
$pdo = new PDO($dsn, DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

$sel = $pdo->prepare("
    SELECT c.id,
           COALESCE((SELECT MAX(m.created_at) FROM messages m WHERE m.conversation_id = c.id AND m.is_deleted = 0), c.created_at) AS last_activity
    FROM conversations c
    WHERE c.deleted_at IS NULL
      AND COALESCE((SELECT MAX(m.created_at) FROM messages m WHERE m.conversation_id = c.id AND m.is_deleted = 0), c.created_at) < ?
    ORDER BY last_activity
");
$sel->execute([$cutoff]);
$rows = $sel->fetchAll(PDO::FETCH_ASSOC);
$ids = array_column($rows, 'id');

$deleted = 0;
$messageRows = 0;
if (!empty($ids) && !$dryRun) {
    $chunks = array_chunk($ids, 500);
    foreach ($chunks as $chunk) {
        $in = implode(',', array_map('intval', $chunk));
        $cntM = $pdo->query("SELECT COUNT(*) FROM messages WHERE conversation_id IN ($in)")->fetchColumn();
        $messageRows += (int)$cntM;
        $pdo->exec("DELETE FROM message_reads    WHERE message_id IN (SELECT id FROM messages WHERE conversation_id IN ($in))");
        $pdo->exec("DELETE FROM message_actions  WHERE message_id IN (SELECT id FROM messages WHERE conversation_id IN ($in))");
        $pdo->exec("DELETE FROM message_transfers WHERE message_id IN (SELECT id FROM messages WHERE conversation_id IN ($in))");
        $pdo->exec("DELETE FROM messages WHERE conversation_id IN ($in)");
        $pdo->exec("DELETE FROM conversation_participants WHERE conversation_id IN ($in)");
        $deleted += $pdo->exec("DELETE FROM conversations WHERE id IN ($in)");
    }
} else {
    $messageRows = (int)$pdo->query(
        "SELECT COUNT(*) FROM messages WHERE conversation_id IN (" . (empty($ids) ? '0' : implode(',', array_map('intval', $ids))) . ")"
    )->fetchColumn();
}

$out = sprintf(
    "[%s] %s days=%d cutoff=%s conversations=%d messages=%d ids=%s" . PHP_EOL,
    date('Y-m-d H:i:s'),
    $dryRun ? 'DRY-RUN' : 'CLEAN',
    $days,
    $cutoff,
    $dryRun ? count($ids) : $deleted,
    $messageRows,
    empty($ids) ? '-' : implode(',', array_slice($ids, 0, 12)) . (count($ids) > 12 ? ',...' : '')
);
fwrite(STDOUT, $out);
file_put_contents(dirname(__DIR__) . '/logs/conversations_cleanup.log', $out, FILE_APPEND);
exit(0);