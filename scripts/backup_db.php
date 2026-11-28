<?php
/**
 * MMC Database Backup Script
 * ينسخ قاعدة بيانات الإنتاج إلى ملف SQL محلياً ويحفظه في Google Drive
 * 
 * تشغيل يدوي: php backup_db.php
 * تشغيل تلقائي كل 30 دقيقة: أضف الملف إلى Windows Task Scheduler
 */

// ==== الإعدادات ====
// قاعدة البيانات المحلية (WAMP)
$dbConfig = [
    'host'    => 'localhost',
    'port'    => '3306',
    'name'    => 'mmc_db',
    'user'    => 'root',
    'pass'    => '',
    'charset' => 'utf8mb4',
];

// مجلد الحفظ - غيّره إلى مجلد Google Drive على جهازك
$backupDir = 'C:\\wamp64\\backups\\mmc_db';
// للتكامل مع Google Drive Desktop:
// $backupDir = 'C:\\Users\\mirag\\Google Drive\\MMC_Backups';

$keepDays = 7; // الاحتفاظ بنسخ آخر 7 أيام فقط

// ==== التنفيذ ====
date_default_timezone_set('Asia/Damascus');
$timestamp = date('Y-m-d_H-i-s');
$dateLabel = date('Y-m-d');

// إنشاء مجلد النسخ الاحتياطي
if (!is_dir($backupDir)) {
    mkdir($backupDir, 0755, true);
}

$backupFile = "$backupDir/mmc_backup_{$timestamp}.sql";
$logFile    = "$backupDir/backup.log";

function logMsg($msg) {
    global $logFile;
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg . PHP_EOL;
    echo $line;
    @file_put_contents($logFile, $line, FILE_APPEND);
}

logMsg("بدء النسخ الاحتياطي...");

try {
    // الاتصال بقاعدة البيانات
    $dsn = "mysql:host={$dbConfig['host']};port={$dbConfig['port']};dbname={$dbConfig['name']};charset={$dbConfig['charset']}";
    $pdo = new PDO($dsn, $dbConfig['user'], $dbConfig['pass'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES {$dbConfig['charset']}",
    ]);
    
    logMsg("تم الاتصال بقاعدة البيانات: {$dbConfig['name']}");
    
    // فتح ملف النسخ الاحتياطي
    $handle = fopen($backupFile, 'w');
    if (!$handle) {
        throw new Exception("لا يمكن إنشاء ملف النسخ الاحتياطي: $backupFile");
    }
    
    // كتابة رأس الملف
    fwrite($handle, "-- ============================================\n");
    fwrite($handle, "-- MMC Database Backup\n");
    fwrite($handle, "-- Date: " . date('Y-m-d H:i:s') . "\n");
    fwrite($handle, "-- Database: {$dbConfig['name']}\n");
    fwrite($handle, "-- ============================================\n\n");
    fwrite($handle, "SET FOREIGN_KEY_CHECKS = 0;\n");
    fwrite($handle, "SET AUTOCOMMIT = 0;\n");
    fwrite($handle, "START TRANSACTION;\n\n");
    
    // جلب جميع الجداول
    $tables = $pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN);
    $totalTables = count($tables);
    logMsg("عدد الجداول: $totalTables");
    
    $processedTables = 0;
    
    foreach ($tables as $table) {
        $processedTables++;
        
        // CREATE TABLE
        $stmt = $pdo->query("SHOW CREATE TABLE `$table`");
        $row = $stmt->fetch(PDO::FETCH_NUM);
        fwrite($handle, "-- Structure for table `$table`\n");
        fwrite($handle, "DROP TABLE IF EXISTS `$table`;\n");
        fwrite($handle, $row[1] . ";\n\n");
        
        // INSERT DATA (in chunks for large tables)
        $countStmt = $pdo->query("SELECT COUNT(*) FROM `$table`");
        $rowCount = $countStmt->fetchColumn();
        
        if ($rowCount > 0) {
            fwrite($handle, "-- Data for table `$table` ($rowCount rows)\n");
            
            $offset = 0;
            $chunkSize = 500;
            
            while ($offset < $rowCount) {
                $chunkStmt = $pdo->query("SELECT * FROM `$table` LIMIT $chunkSize OFFSET $offset");
                $rows = $chunkStmt->fetchAll(PDO::FETCH_ASSOC);
                
                if (!empty($rows)) {
                    $columns = array_keys($rows[0]);
                    $colList = '`' . implode('`, `', $columns) . '`';
                    
                    $values = [];
                    foreach ($rows as $row) {
                        $escaped = [];
                        foreach ($row as $val) {
                            if ($val === null) {
                                $escaped[] = 'NULL';
                            } else {
                                $escaped[] = $pdo->quote($val);
                            }
                        }
                        $values[] = '(' . implode(', ', $escaped) . ')';
                    }
                    
                    fwrite($handle, "INSERT INTO `$table` ($colList) VALUES\n");
                    fwrite($handle, implode(",\n", $values) . ";\n\n");
                }
                
                $offset += $chunkSize;
            }
        } else {
            fwrite($handle, "-- Table `$table` is empty\n\n");
        }
        
        // Progress
        if ($processedTables % 10 === 0) {
            logMsg("تقدم: $processedTables / $totalTables جداول");
        }
    }
    
    fwrite($handle, "COMMIT;\n");
    fwrite($handle, "SET FOREIGN_KEY_CHECKS = 1;\n");
    fclose($handle);
    
    $fileSize = round(filesize($backupFile) / 1024 / 1024, 2);
    logMsg("✅ تم النسخ الاحتياطي: $backupFile ($fileSize MB)");
    
    // ==== تنظيف النسخ القديمة ====
    $files = glob("$backupDir/mmc_backup_*.sql");
    $cutoff = time() - ($keepDays * 86400);
    $deleted = 0;
    
    foreach ($files as $file) {
        if (filemtime($file) < $cutoff) {
            unlink($file);
            $deleted++;
        }
    }
    
    if ($deleted > 0) {
        logMsg("🧹 تم حذف $deleted نسخة قديمة (أقدم من $keepDays أيام)");
    }
    
    logMsg("اكتمل النسخ الاحتياطي بنجاح");
    
} catch (Exception $e) {
    logMsg("❌ فشل النسخ الاحتياطي: " . $e->getMessage());
    exit(1);
}
