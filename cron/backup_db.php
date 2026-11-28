<?php
$startTime = microtime(true);

require_once __DIR__ . '/../core/autoload.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/Database.php';

$backupDir = BACKUP_DIR;
$logFile   = $backupDir . 'backup_log.txt';
$dbName    = DB_NAME;
$dbUser    = DB_USER;
$dbPass    = DB_PASS;
$dbHost    = DB_HOST;

$mysqldumpPath = 'C:\wamp64\bin\mysql\mysql9.1.0\bin\mysqldump.exe';

$timestamp  = date('Ymd_His');
$filename   = "backup_{$timestamp}.sql";
$filePath   = $backupDir . $filename;

function writeLog($logFile, $message)
{
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL;
    file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
}

try {
    if (!is_dir($backupDir)) {
        if (!mkdir($backupDir, 0755, true)) {
            throw new Exception('فشل إنشاء مجلد النسخ الاحتياطي: ' . $backupDir);
        }
    }

    if (!file_exists($mysqldumpPath)) {
        throw new Exception('ملف mysqldump غير موجود في المسار: ' . $mysqldumpPath);
    }

    $command = sprintf(
        '"%s" --host=%s --user=%s %s %s > "%s" 2>&1',
        $mysqldumpPath,
        escapeshellarg($dbHost),
        escapeshellarg($dbUser),
        !empty($dbPass) ? '--password=' . escapeshellarg($dbPass) : '',
        escapeshellarg($dbName),
        $filePath
    );

    exec($command, $output, $returnCode);

    if ($returnCode !== 0) {
        $errorOutput = is_array($output) ? implode("\n", $output) : $output;
        throw new Exception("فشل تنفيذ mysqldump (الكود: {$returnCode}): " . $errorOutput);
    }

    if (!file_exists($filePath) || filesize($filePath) === 0) {
        throw new Exception('تم إنشاء ملف النسخ الاحتياطي لكنه فارغ');
    }

    $fileSize = round(filesize($filePath) / 1024 / 1024, 2);

    try {
        $db = Database::getInstance();
        $retentionSetting = $db->fetch(
            "SELECT SettingValue FROM Settings WHERE SettingKey = 'backup_retention_days'"
        );
        $retentionDays = $retentionSetting ? (int)$retentionSetting['SettingValue'] : 7;
    } catch (Exception $e) {
        $retentionDays = 7;
    }

    $deletedCount = 0;
    $cutoffTime = time() - ($retentionDays * 86400);

    foreach (glob($backupDir . 'backup_*.sql') as $oldFile) {
        if (filemtime($oldFile) < $cutoffTime) {
            if (unlink($oldFile)) {
                $deletedCount++;
            }
        }
    }

    $elapsed = round(microtime(true) - $startTime, 2);
    $msg = "تم النسخ الاحتياطي بنجاح: {$filename} ({$fileSize} MB) - حذف {$deletedCount} نسخة قديمة - المدة: {$elapsed} ثانية";
    writeLog($logFile, $msg);

    echo $msg . PHP_EOL;
    exit(0);

} catch (Exception $e) {
    $msg = "فشل النسخ الاحتياطي: " . $e->getMessage();
    writeLog($logFile, $msg);
    echo $msg . PHP_EOL;
    exit(1);
}
