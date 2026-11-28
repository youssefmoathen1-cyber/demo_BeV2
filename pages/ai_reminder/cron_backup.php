<?php
// Standalone backup script (CLI cron + optional web trigger with secret key).
// Does NOT include config.php, so it bypasses the web login redirect.
$isCli = (php_sapi_name() === 'cli');
$secret = (string)(defined('BACKUP_CRON_KEY') ? BACKUP_CRON_KEY : (getenv('BACKUP_CRON_KEY') ?: ''));
if (!$isCli) {
    if ($secret === '' || !isset($_GET['key']) || !hash_equals($secret, (string) $_GET['key'])) {
        http_response_code(403);
        exit('Forbidden');
    }
}

$base = dirname(__DIR__, 2); // .../becenter
if (file_exists($base . '/config/.env.php')) {
    require_once $base . '/config/.env.php';
}
if (file_exists($base . '/config/env.php')) {
    require_once $base . '/config/env.php';
}
if (!defined('DB_HOST')) define('DB_HOST', 'localhost');
if (!defined('DB_NAME')) define('DB_NAME', 'be_data');
if (!defined('DB_USER')) define('DB_USER', 'root');
if (!defined('DB_PASS')) define('DB_PASS', '');

$backupDir = $base . '/backups';
if (!is_dir($backupDir)) {
    @mkdir($backupDir, 0755, true);
}

$stamp = date('Y-m-d_H-i-s');
$file  = $backupDir . '/becenter_db_' . $stamp . '.sql';
$err   = $file . '.err';

$candidates = [
    '/www/server/mysql/bin/mysqldump',
    '/usr/bin/mysqldump',
    '/usr/local/mysql/bin/mysqldump',
    '/usr/local/bin/mysqldump',
];
$dump = null;
foreach ($candidates as $c) {
    if (is_executable($c)) {
        $dump = $c;
        break;
    }
}
if ($dump === null) {
    $found = '';
    // shell_exec قد يكون معطّلاً في بيئة الاستضافة
    if (function_exists('shell_exec')) {
        $found = trim((string) @shell_exec('command -v mysqldump 2>/dev/null'));
    }
    $dump = ($found !== '') ? $found : 'mysqldump';
}

putenv('MYSQL_PWD=' . DB_PASS);
$cmd = escapeshellcmd($dump)
    . ' --single-transaction --quick --no-tablespaces'
    . ' -h ' . escapeshellarg(DB_HOST)
    . ' -u ' . escapeshellarg(DB_USER)
    . ' ' . escapeshellarg(DB_NAME)
    . ' > ' . escapeshellarg($file)
    . ' 2> ' . escapeshellarg($err);

$output = [];
$ret = 0;
exec($cmd, $output, $ret);

$size = file_exists($file) ? filesize($file) : 0;
$ok = ($ret === 0 && $size > 0);
if (!$ok && file_exists($file)) {
    @unlink($file);
}

@file_put_contents(
    $backupDir . '/cron.log',
    '[' . date('Y-m-d H:i:s') . '] ret=' . $ret . ' size=' . $size . ($ok ? ' OK' : ' FAIL') . "\n",
    FILE_APPEND
);

foreach (glob($backupDir . '/becenter_db_*.sql') as $f) {
    if (filemtime($f) < time() - 14 * 86400) {
        @unlink($f);
        @unlink($f . '.err');
    }
}

if ($ok) {
    @unlink($err);
    if (!$isCli) {
        header('Content-Type: text/plain; charset=utf-8');
        echo 'OK ' . basename($file) . ' (' . $size . " bytes)\n";
    }
    exit(0);
}

$details = file_exists($err) ? trim(@file_get_contents($err)) : 'unknown error';
if (!$isCli) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "FAIL ret=$ret\n" . $details . "\n";
} else {
    fwrite(STDERR, "FAIL ret=$ret: " . $details . "\n");
    exit(1);
}
