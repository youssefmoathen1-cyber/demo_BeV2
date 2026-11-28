<?php
// pages/ai_reminder/db_backup.php - معالج مستقل لنسخ قاعدة البيانات احتياطياً
$isCli = (php_sapi_name() === 'cli');
$secret = (string)(defined('BACKUP_CRON_KEY') ? BACKUP_CRON_KEY : (getenv('BACKUP_CRON_KEY') ?: ''));
if (!$isCli) {
    if ($secret === '' || !isset($_GET['key']) || !hash_equals($secret, (string)$_GET['key'])) {
        // السماح للمستخدم المسجل أيضاً
        if (session_status() === PHP_SESSION_NONE) @session_start();
        if (!isset($_SESSION['user_id'])) {
            http_response_code(403);
            exit('Forbidden');
        }
    }
} else {
    if (session_status() === PHP_SESSION_NONE) @session_start();
}

$base = dirname(__DIR__, 2);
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
if (!defined('DB_CHARSET')) define('DB_CHARSET', 'utf8mb4');

$backupDir = $base . '/backups';
if (!is_dir($backupDir)) {
    @mkdir($backupDir, 0755, true);
}
@file_put_contents($backupDir . '/.htaccess', "Order Deny,Allow\nDeny from all\n");
@file_put_contents($backupDir . '/index.html', '');

$action = $_GET['action'] ?? 'create';
if ($action === 'download') {
    $file = basename((string)($_GET['file'] ?? ''));
    if ($file === '' || strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'sql' || !preg_match('/^becenter_db_[0-9]{4}-[0-9]{2}-[0-9]{2}_[0-9]{2}-[0-9]{2}-[0-9]{2}\.sql$/', $file)) {
        http_response_code(400);
        exit('Invalid file');
    }
    $path = $backupDir . '/' . $file;
    if (!is_file($path)) {
        http_response_code(404);
        exit('Not found');
    }
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $file . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}
if ($action === 'list') {
    $files = array();
    foreach (glob($backupDir . '/becenter_db_*.sql') as $f) {
        if (is_file($f)) {
            $files[] = array('file' => basename($f), 'size' => filesize($f), 'date' => date('Y-m-d H:i:s', filemtime($f)));
        }
    }
    usort($files, function($a,$b){ return strcmp($b['date'],$a['date']); });
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array('ok'=>true,'count'=>count($files),'files'=>$files), JSON_UNESCAPED_UNICODE);
    exit;
}

// create backup
$cands = array('/www/server/mysql/bin/mysqldump','/usr/bin/mysqldump','/usr/local/mysql/bin/mysqldump','/usr/local/bin/mysqldump','/usr/bin/mariadb-dump');
$dump = 'mysqldump';
foreach ($cands as $c) {
    if (is_executable($c)) { $dump = $c; break; }
}
$stamp = date('Y-m-d_H-i-s');
$sqlFile = $backupDir . '/becenter_db_' . $stamp . '.sql';
$errFile = $sqlFile . '.err';
putenv('MYSQL_PWD=' . DB_PASS);
$cmd = escapeshellcmd($dump) . ' --single-transaction --quick --routines --triggers --events --hex-blob --default-character-set=' . escapeshellarg(DB_CHARSET) . ' -h ' . escapeshellarg(DB_HOST) . ' -u ' . escapeshellarg(DB_USER) . ' ' . escapeshellarg(DB_NAME) . ' > ' . escapeshellarg($sqlFile) . ' 2> ' . escapeshellarg($errFile);
$ret = 0; $out = array();
exec($cmd, $out, $ret);
$size = file_exists($sqlFile) ? filesize($sqlFile) : 0;
$ok = ($ret === 0 && $size > 1024);
if (!$ok && file_exists($sqlFile)) @unlink($sqlFile);
@file_put_contents($backupDir . '/db_backup.log', '['.date('Y-m-d H:i:s').'] ret='.$ret.' size='.$size.' '.($ok?'OK':'FAIL').PHP_EOL, FILE_APPEND);
if (!$ok) {
    $detail = file_exists($errFile) ? trim(@file_get_contents($errFile)) : 'dump failed';
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo "BACKUP_FAILED\n$detail\n";
    exit;
}
@unlink($errFile);
header('Content-Type: text/plain; charset=utf-8');
echo "BACKUP_OK\n" . basename($sqlFile) . "\n$size\n";
exit;
