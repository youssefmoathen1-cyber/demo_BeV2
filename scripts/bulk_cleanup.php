<?php
/**
 * تنظيف بيانات الإرسال الجماعي.
 * CLI: php scripts/bulk_cleanup.php [--days N] [--all]
 * يحذف ملفات الوظائف والصور وسجلات whatsapp_queue (نوع BULK) الأقدم من N يوماً.
 * الافتراضي N=90. --all يحذف كل شيء من نوع BULK مهما كان عمره.
 * تُستدعى من كرون يومي: 0 3 * * * php scripts/bulk_cleanup.php --days=90
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}

$days = 90;
$purgeAll = false;
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--all') {
        $purgeAll = true;
    } elseif (preg_match('/^--days=(\d+)$/', $a, $m)) {
        $days = (int)$m[1];
    } elseif (preg_match('/^--days (\d+)$/', $a, $m)) {
        $days = (int)$m[1];
    }
}
$days = max(0, (int)$days);

require_once __DIR__ . '/../config/env.php';
$dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
$pdo = new PDO($dsn, DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

$bulkDir = dirname(__DIR__) . '/logs/bulk';
$uploadDir = dirname(__DIR__) . '/uploads/bulk';
$cutoff = $purgeAll ? 0 : time() - $days * 86400;

$removedFiles = 0;
$removedBytes = 0;
foreach (scandir($bulkDir) ?: [] as $fn) {
    if ($fn === '.' || $fn === '..') continue;
    $f = $bulkDir . '/' . $fn;
    if (!is_file($f)) continue;
    if (!$purgeAll && filemtime($f) > $cutoff) continue;
    $removedBytes += filesize($f);
    @unlink($f);
    $removedFiles++;
}
foreach (scandir($uploadDir) ?: [] as $fn) {
    if ($fn === '.' || $fn === '..') continue;
    $f = $uploadDir . '/' . $fn;
    if (!is_file($f)) continue;
    if (!$purgeAll && filemtime($f) > $cutoff) continue;
    $removedBytes += filesize($f);
    @unlink($f);
    $removedFiles++;
}

$sql = $purgeAll
    ? "DELETE FROM whatsapp_queue WHERE notification_type = 'BULK'"
    : "DELETE FROM whatsapp_queue WHERE notification_type = 'BULK' AND COALESCE(sent_at, created_at) < ?";
$st = $pdo->prepare($sql);
if ($purgeAll) {
    $st->execute();
} else {
    $st->execute([date('Y-m-d H:i:s', $cutoff)]);
}
$deletedRows = $st->rowCount();

$out = sprintf(
    "[%s] %s days=%d files=%d bytes=%d queue_rows=%d bulkdir=%s uploads=%s" . PHP_EOL,
    date('Y-m-d H:i:s'),
    $purgeAll ? 'PURGE-ALL' : 'CLEAN',
    $days,
    $removedFiles,
    $removedBytes,
    $deletedRows,
    is_dir($bulkDir) ? 'ok' : 'missing',
    is_dir($uploadDir) ? 'ok' : 'missing'
);
fwrite(STDOUT, $out);
file_put_contents(dirname(__DIR__) . '/logs/bulk_cleanup.log', $out, FILE_APPEND);
exit(0);