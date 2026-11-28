<?php
// pages/backup/backup.php - إدارة النسخ الاحتياطي
require_once '../../config/config.php';

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    header('Location: ' . APP_ROOT . '/auth/logout.php');
    exit;
}

// التحقق من صلاحية مشاهدة النسخ الاحتياطي
checkPermission('backup', 'allow_view');

// استخدام المتغيرات العامة من config.php
global $pdo;

// إنشاء كائن الصلاحيات إذا لم يكن موجوداً
if (!isset($permissions_obj)) {
    $permissions_obj = new Permissions($pdo);
}

// مسار حفظ النسخ الاحتياطية (استخدام APP_ROOT بدلاً من ROOT_PATH)
define('BACKUP_PATH', APP_ROOT . '/backups/');

// إنشاء مجلد النسخ الاحتياطية إذا لم يكن موجوداً
if (!file_exists(BACKUP_PATH)) {
    mkdir(BACKUP_PATH, 0755, true);
}

// =====================================================
// دالة إنشاء إشعار عند إنشاء نسخة احتياطية
// =====================================================

/**
 * تنسيق حجم الملف بطريقة مقروءة
 */
function formatFileSize($bytes, $precision = 2) {
    // إذا كان الحجم null أو 0
    if ($bytes === null || $bytes === 0) {
        return '0 B';
    }
    
    // وحدات القياس
    $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
    
    // حساب الوحدة المناسبة
    $unitIndex = floor(log($bytes, 1024));
    
    // التأكد من عدم تجاوز الوحدات المتاحة
    $unitIndex = min($unitIndex, count($units) - 1);
    
    // حساب القيمة
    $value = $bytes / pow(1024, $unitIndex);
    
    // تنسيق القيمة
    $formattedValue = number_format($value, $precision, '.', ',');
    
    return $formattedValue . ' ' . $units[$unitIndex];
}


/**
 * إنشاء إشعار للمسؤولين عند إنشاء نسخة احتياطية
 */
function createBackupNotification($pdo, $filename, $type, $size, $created_by, $tables_count = 0) {
    try {
        // التحقق من وجود جدول الإشعارات
        $stmt = $pdo->query("SHOW TABLES LIKE 'notifications'");
        if ($stmt->rowCount() == 0) {
            // إذا لم يوجد جدول الإشعارات، لا نفعل شيئاً
            return true;
        }
        
        // الحصول على معلومات المستخدم المنشئ
        $stmt = $pdo->prepare("SELECT full_name, username FROM users WHERE id = ?");
        $stmt->execute([$created_by]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        $user_name = $user['full_name'] ?? $user['username'] ?? 'مستخدم غير معروف';
        
        // تنسيق حجم الملف
        $size_formatted = formatFileSize($size);
        
        // تحديد نص الإشعار حسب نوع النسخة
        $type_text = $type == 'auto' ? 'تلقائية' : 'يدوية';
        $type_icon = $type == 'auto' ? '🤖' : '👤';
        
        // إنشاء عنوان الإشعار
        $title = "نسخة احتياطية جديدة";
        
        // إنشاء نص الإشعار
        $message = sprintf(
            "%s تم إنشاء نسخة احتياطية %s\n\n" .
            "📁 اسم الملف: %s\n" .
            "📦 الحجم: %s\n" .
            "📊 عدد الجداول: %s جدول\n" .
            "👤 تم الإنشاء بواسطة: %s\n" .
            "⏰ وقت الإنشاء: %s\n\n" .
            "🔒 تم حفظ النسخة في مجلد backups/",
            $type_icon,
            $type_text,
            $filename,
            $size_formatted,
            number_format($tables_count),
            $user_name,
            date('Y-m-d H:i:s')
        );
        
        // الحصول على جميع المستخدمين من نوع ADMIN و SUPER_ADMIN
        $stmt = $pdo->prepare("
            SELECT DISTINCT u.id, u.full_name, u.username 
            FROM users u
            LEFT JOIN roles r ON u.role_id = r.id
            WHERE u.is_active = 1 
            AND u.id != ? 
            AND (r.role_key IN ('ADMIN', 'SUPER_ADMIN') OR u.role_id = 1 OR u.is_admin = 1)
        ");
        $stmt->execute([$created_by]);
        $admins = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // إذا لم يوجد مسؤولين، أرسل للمستخدم المنشئ نفسه
        if (empty($admins)) {
            $admins = [['id' => $created_by]];
        }
        
        $success_count = 0;
        
        // إنشاء إشعار لكل مسؤول
        foreach ($admins as $admin) {
            $stmt = $pdo->prepare("
                INSERT INTO notifications (
                    user_id, 
                    title, 
                    message, 
                    type, 
                    requires_action,
                    related_module,
                    related_id,
                    created_by,
                    created_at,
                    is_read
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), 0)
            ");
            
            $result = $stmt->execute([
                $admin['id'],
                $title,
                $message,
                'success',
                0,          // لا يتطلب إجراء
                'backup',   // الوحدة المرتبطة
                null,       // معرف مرتبط
                $created_by
            ]);
            
            if ($result) {
                $success_count++;
                
                // التحقق من وجود جدول notification_tracking
                $stmt_check = $pdo->query("SHOW TABLES LIKE 'notification_tracking'");
                if ($stmt_check->rowCount() > 0) {
                    // تسجيل تتبع الإشعار
                    $track = $pdo->prepare("
                        INSERT INTO notification_tracking (notification_id, user_id, action_type, action_date) 
                        VALUES (?, ?, 'SENT', NOW())
                    ");
                    $track->execute([$pdo->lastInsertId(), $admin['id']]);
                }
            }
        }
        
        // تسجيل في سجل التدقيق
        logAudit($pdo, 'BACKUP_NOTIFICATION', 'notifications', 0, null, [
            'filename' => $filename,
            'type' => $type,
            'recipients' => $success_count,
            'created_by' => $created_by
        ]);
        
        return $success_count > 0;
        
    } catch (Exception $e) {
        error_log("خطأ في إنشاء إشعار النسخة الاحتياطية: " . $e->getMessage());
        return false;
    }
}

/**
 * إنشاء إشعار عند استعادة نسخة احتياطية
 */
function createRestoreNotification($pdo, $filename, $restored_by, $success_count, $error_count = 0) {
    try {
        // التحقق من وجود جدول الإشعارات
        $stmt = $pdo->query("SHOW TABLES LIKE 'notifications'");
        if ($stmt->rowCount() == 0) {
            return true;
        }
        
        // الحصول على معلومات المستخدم
        $stmt = $pdo->prepare("SELECT full_name, username FROM users WHERE id = ?");
        $stmt->execute([$restored_by]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        $user_name = $user['full_name'] ?? $user['username'] ?? 'مستخدم غير معروف';
        
        $title = "تمت استعادة نسخة احتياطية";
        
        $status_icon = $error_count > 0 ? '⚠️' : '✅';
        $status_text = $error_count > 0 ? 'مع بعض الأخطاء' : 'بنجاح';
        
        $message = sprintf(
            "%s تم استعادة النسخة الاحتياطية %s\n\n" .
            "📁 اسم الملف: %s\n" .
            "📊 عدد الاستعلامات المنفذة: %s\n" .
            "❌ عدد الأخطاء: %s\n" .
            "👤 تم الاستعادة بواسطة: %s\n" .
            "⏰ وقت الاستعادة: %s",
            $status_icon,
            $status_text,
            $filename,
            number_format($success_count),
            number_format($error_count),
            $user_name,
            date('Y-m-d H:i:s')
        );
        
        // الحصول على جميع المسؤولين
        $stmt = $pdo->prepare("
            SELECT DISTINCT u.id 
            FROM users u
            LEFT JOIN roles r ON u.role_id = r.id
            WHERE u.is_active = 1 
            AND (r.role_key IN ('ADMIN', 'SUPER_ADMIN') OR u.role_id = 1 OR u.is_admin = 1)
        ");
        $stmt->execute();
        $admins = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        if (empty($admins)) {
            $admins = [['id' => $restored_by]];
        }
        
        $success_count_notif = 0;
        
        foreach ($admins as $admin) {
            $stmt = $pdo->prepare("
                INSERT INTO notifications (
                    user_id, title, message, type, requires_action,
                    related_module, created_by, created_at, is_read
                ) VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), 0)
            ");
            
            $result = $stmt->execute([
                $admin['id'],
                $title,
                $message,
                $error_count > 0 ? 'warning' : 'info',
                0,
                'backup',
                $restored_by
            ]);
            
            if ($result) {
                $success_count_notif++;
            }
        }
        
        logAudit($pdo, 'RESTORE_NOTIFICATION', 'notifications', 0, null, [
            'filename' => $filename,
            'recipients' => $success_count_notif,
            'restored_by' => $restored_by
        ]);
        
        return $success_count_notif > 0;
        
    } catch (Exception $e) {
        error_log("خطأ في إنشاء إشعار الاستعادة: " . $e->getMessage());
        return false;
    }
}

/**
 * إنشاء إشعار عند حذف نسخة احتياطية
 */
function createDeleteNotification($pdo, $filename, $deleted_by) {
    try {
        $stmt = $pdo->query("SHOW TABLES LIKE 'notifications'");
        if ($stmt->rowCount() == 0) {
            return true;
        }
        
        $stmt = $pdo->prepare("SELECT full_name, username FROM users WHERE id = ?");
        $stmt->execute([$deleted_by]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        $user_name = $user['full_name'] ?? $user['username'] ?? 'مستخدم غير معروف';
        
        $title = "تم حذف نسخة احتياطية";
        $message = sprintf(
            "🗑️ تم حذف النسخة الاحتياطية\n\n" .
            "📁 اسم الملف: %s\n" .
            "👤 تم الحذف بواسطة: %s\n" .
            "⏰ وقت الحذف: %s",
            $filename,
            $user_name,
            date('Y-m-d H:i:s')
        );
        
        $stmt = $pdo->prepare("
            SELECT DISTINCT u.id 
            FROM users u
            LEFT JOIN roles r ON u.role_id = r.id
            WHERE u.is_active = 1 
            AND (r.role_key IN ('ADMIN', 'SUPER_ADMIN') OR u.role_id = 1 OR u.is_admin = 1)
        ");
        $stmt->execute();
        $admins = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        if (empty($admins)) {
            $admins = [['id' => $deleted_by]];
        }
        
        foreach ($admins as $admin) {
            $stmt = $pdo->prepare("
                INSERT INTO notifications (user_id, title, message, type, requires_action, related_module, created_by, created_at, is_read)
                VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), 0)
            ");
            $stmt->execute([$admin['id'], $title, $message, 'warning', 0, 'backup', $deleted_by]);
        }
        
        return true;
    } catch (Exception $e) {
        error_log("خطأ في إنشاء إشعار الحذف: " . $e->getMessage());
        return false;
    }
}

// دالة الحصول على قائمة النسخ الاحتياطية
function getBackupFiles() {
    $backups = [];
    // glob يعيد false عند قيود open_basedir؛ نُحوّله لمصفوفة لتجنّب fatal في array_merge
    $files = (array)glob(BACKUP_PATH . '*.sql');
    $zipFiles = (array)glob(BACKUP_PATH . '*.zip');
    $files = array_merge($files, $zipFiles);
    
    foreach ($files as $file) {
        $filename = basename($file);
        $backups[] = [
            'name' => $filename,
            'path' => $file,
            'size' => filesize($file),
            'size_formatted' => formatFileSize(filesize($file)),
            'created_at' => date('Y-m-d H:i:s', filectime($file)),
            'created_date' => date('Y-m-d', filectime($file)),
            'created_time' => date('H:i:s', filectime($file)),
            'type' => strpos($filename, 'auto_') === 0 ? 'auto' : 'manual',
            'type_text' => strpos($filename, 'auto_') === 0 ? 'تلقائي' : 'يدوي',
            'extension' => pathinfo($file, PATHINFO_EXTENSION)
        ];
    }
    
    // ترتيب حسب التاريخ (الأحدث أولاً)
    usort($backups, function($a, $b) {
        return strtotime($b['created_at']) - strtotime($a['created_at']);
    });
    
    return $backups;
}

// دالة إنشاء نسخة احتياطية كاملة
function createFullBackup($pdo, $type = 'manual') {
    try {
        $timestamp = date('Y-m-d_H-i-s');
        $filename = ($type == 'auto' ? 'auto_' : 'backup_') . $timestamp . '.sql';
        $filepath = BACKUP_PATH . $filename;
        
        // الحصول على اسم قاعدة البيانات من اتصال PDO
        $stmt = $pdo->query("SELECT DATABASE()");
        $db_name = $stmt->fetchColumn();
        
        // الحصول على جميع الجداول
        $stmt = $pdo->query("SHOW TABLES");
        $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);
        
        if (empty($tables)) {
            throw new Exception('لا توجد جداول في قاعدة البيانات');
        }
        
        // فتح الملف للكتابة
        $handle = fopen($filepath, 'w');
        
        if (!$handle) {
            throw new Exception('لا يمكن إنشاء ملف النسخ الاحتياطي');
        }
        
        // كتابة رأس الملف
        fwrite($handle, "-- ============================================\n");
        fwrite($handle, "-- Backup created at: " . date('Y-m-d H:i:s') . "\n");
        fwrite($handle, "-- Database: " . $db_name . "\n");
        fwrite($handle, "-- Type: " . ($type == 'auto' ? 'Auto' : 'Manual') . "\n");
        fwrite($handle, "-- ============================================\n\n");
        fwrite($handle, "SET FOREIGN_KEY_CHECKS=0;\n");
        fwrite($handle, "SET SQL_MODE = \"NO_AUTO_VALUE_ON_ZERO\";\n");
        fwrite($handle, "SET time_zone = \"+00:00\";\n\n");
        
        $totalTables = count($tables);
        $currentTable = 0;
        $totalRows = 0;
        
        // تصدير كل جدول
        foreach ($tables as $table) {
            $currentTable++;
            
            // الحصول على هيكل الجدول
            $stmt = $pdo->query("SHOW CREATE TABLE `$table`");
            $createTable = $stmt->fetch(PDO::FETCH_ASSOC);
            
            fwrite($handle, "\n-- --------------------------------------------------------\n");
            fwrite($handle, "-- Table structure for table `$table` ($currentTable/$totalTables)\n");
            fwrite($handle, "-- --------------------------------------------------------\n\n");
            fwrite($handle, "DROP TABLE IF EXISTS `$table`;\n");
            fwrite($handle, $createTable['Create Table'] . ";\n\n");
            
            // تصدير البيانات
            $stmt = $pdo->query("SELECT * FROM `$table`");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $rowCount = count($rows);
            $totalRows += $rowCount;
            
            if ($rowCount > 0) {
                fwrite($handle, "-- --------------------------------------------------------\n");
                fwrite($handle, "-- Dumping data for table `$table` ($rowCount rows)\n");
                fwrite($handle, "-- --------------------------------------------------------\n\n");
                
                // تصدير البيانات
                foreach ($rows as $row) {
                    $columns = array_keys($row);
                    $values = [];
                    
                    foreach ($row as $value) {
                        if ($value === null) {
                            $values[] = 'NULL';
                        } else {
                            $value = addslashes($value);
                            $value = str_replace(array("\r", "\n"), array('\r', '\n'), $value);
                            $values[] = "'" . $value . "'";
                        }
                    }
                    
                    $sql = "INSERT INTO `$table` (`" . implode('`, `', $columns) . "`) VALUES (" . implode(', ', $values) . ");\n";
                    fwrite($handle, $sql);
                }
                fwrite($handle, "\n");
            }
        }
        
        fwrite($handle, "\nSET FOREIGN_KEY_CHECKS=1;\n");
        fclose($handle);
        
        // ضغط الملف إذا كانت ZipArchive متاحة
        $zipFile = str_replace('.sql', '.zip', $filepath);
        $final_filename = $filename;
        $final_filepath = $filepath;
        
        if (class_exists('ZipArchive')) {
            $zip = new ZipArchive();
            if ($zip->open($zipFile, ZipArchive::CREATE) === TRUE) {
                $zip->addFile($filepath, $filename);
                $zip->close();
                unlink($filepath);
                $final_filepath = $zipFile;
                $final_filename = basename($zipFile);
            }
        }
        
        $file_size = filesize($final_filepath);
        
        // تسجيل النشاط
        logAudit($pdo, 'CREATE_BACKUP', 'database', 0, null, [
            'filename' => $final_filename, 
            'type' => $type, 
            'tables' => $totalTables,
            'rows' => $totalRows,
            'size' => $file_size
        ]);
        
        // إنشاء إشعار للمسؤولين
        createBackupNotification($pdo, $final_filename, $type, $file_size, $_SESSION['user_id'], $totalTables);
        
        return [
            'success' => true,
            'filename' => $final_filename,
            'filepath' => $final_filepath,
            'message' => 'تم إنشاء النسخة الاحتياطية بنجاح',
            'tables' => $totalTables,
            'rows' => $totalRows,
            'size' => $file_size
        ];
        
    } catch (Exception $e) {
        error_log("خطأ في إنشاء النسخة الاحتياطية: " . $e->getMessage());
        return [
            'success' => false,
            'message' => 'حدث خطأ أثناء إنشاء النسخة الاحتياطية'
        ];
    }
}

// دالة استعادة نسخة احتياطية
function restoreBackup($pdo, $filename) {
    try {
        $filepath = BACKUP_PATH . $filename;
        
        if (!file_exists($filepath)) {
            throw new Exception('الملف غير موجود');
        }
        
        $tempDir = null;
        
        // إذا كان الملف مضغوطاً
        if (pathinfo($filepath, PATHINFO_EXTENSION) == 'zip') {
            if (!class_exists('ZipArchive')) {
                throw new Exception('مكتبة ZipArchive غير متوفرة');
            }
            
            $zip = new ZipArchive();
            if ($zip->open($filepath) === TRUE) {
                $tempDir = BACKUP_PATH . 'temp_' . time() . '_' . uniqid();
                mkdir($tempDir, 0755, true);
                $zip->extractTo($tempDir);
                $zip->close();
                
                $sqlFiles = glob($tempDir . '/*.sql');
                if (count($sqlFiles) > 0) {
                    $filepath = $sqlFiles[0];
                } else {
                    throw new Exception('لا يوجد ملف SQL في الأرشيف');
                }
            } else {
                throw new Exception('لا يمكن فتح الملف المضغوط');
            }
        }
        
        // قراءة محتوى ملف SQL
        $sql = file_get_contents($filepath);
        
        if (empty($sql)) {
            throw new Exception('ملف النسخ الاحتياطي فارغ');
        }
        
        // بدء المعاملة
        $pdo->beginTransaction();
        
        // تعطيل فحص المفاتيح الخارجية مؤقتاً
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
        
        // تنفيذ الاستعلامات
        $successCount = 0;
        $errorCount = 0;
        
        // تقسيم الاستعلامات بشكل أفضل
        $queries = [];
        $currentQuery = '';
        $inString = false;
        $stringChar = '';
        
        for ($i = 0; $i < strlen($sql); $i++) {
            $char = $sql[$i];
            
            // التحقق من بداية أو نهاية النص
            if ($char == "'" || $char == '"') {
                if (!$inString) {
                    $inString = true;
                    $stringChar = $char;
                } elseif ($stringChar == $char && ($i == 0 || $sql[$i-1] != '\\')) {
                    $inString = false;
                }
            }
            
            $currentQuery .= $char;
            
            // إذا وصلنا إلى نهاية الاستعلام ولسنا داخل نص
            if ($char == ';' && !$inString) {
                $query = trim($currentQuery);
                if (!empty($query) && strpos($query, '--') !== 0) {
                    $queries[] = $query;
                }
                $currentQuery = '';
            }
        }
        
        foreach ($queries as $query) {
            try {
                $pdo->exec($query);
                $successCount++;
            } catch (PDOException $e) {
                $errorCount++;
                error_log("خطأ في استعلام: " . $e->getMessage() . "\nالاستعلام: " . substr($query, 0, 200));
            }
        }
        
        // إعادة تفعيل فحص المفاتيح الخارجية
        $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
        
        // إنهاء المعاملة
        $pdo->commit();
        
        // حذف المجلد المؤقت إذا وجد
        if ($tempDir && file_exists($tempDir)) {
            deleteDirectory($tempDir);
        }
        
        // تسجيل النشاط
        logAudit($pdo, 'RESTORE_BACKUP', 'database', 0, null, [
            'filename' => $filename, 
            'success' => $successCount, 
            'errors' => $errorCount
        ]);
        
        // إنشاء إشعار للمسؤولين
        createRestoreNotification($pdo, $filename, $_SESSION['user_id'], $successCount, $errorCount);
        
        $message = "تم استعادة النسخة الاحتياطية بنجاح. تم تنفيذ $successCount استعلام.";
        if ($errorCount > 0) {
            $message .= " حدث $errorCount خطأ (تم تخطيها).";
        }
        
        return [
            'success' => true,
            'message' => $message
        ];
        
    } catch (Exception $e) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("خطأ في استعادة النسخة الاحتياطية: " . $e->getMessage());
        return [
            'success' => false,
            'message' => 'حدث خطأ أثناء استعادة النسخة الاحتياطية'
        ];
    }
}

// دالة مساعدة لحذف المجلدات
function deleteDirectory($dir) {
    if (!file_exists($dir)) {
        return true;
    }
    
    if (!is_dir($dir)) {
        return unlink($dir);
    }
    
    foreach (scandir($dir) as $item) {
        if ($item == '.' || $item == '..') {
            continue;
        }
        
        if (!deleteDirectory($dir . DIRECTORY_SEPARATOR . $item)) {
            return false;
        }
    }
    
    return rmdir($dir);
}

// دالة حذف نسخة احتياطية
function deleteBackup($filename) {
    try {
        $filepath = BACKUP_PATH . $filename;
        
        if (!file_exists($filepath)) {
            throw new Exception('الملف غير موجود');
        }
        
        if (unlink($filepath)) {
            logAudit($GLOBALS['pdo'], 'DELETE_BACKUP', 'database', 0, null, ['filename' => $filename]);
            
            // إنشاء إشعار للمسؤولين
            createDeleteNotification($GLOBALS['pdo'], $filename, $_SESSION['user_id']);
            
            return [
                'success' => true,
                'message' => 'تم حذف النسخة الاحتياطية بنجاح'
            ];
        } else {
            throw new Exception('لا يمكن حذف الملف');
        }
        
    } catch (Exception $e) {
        error_log("خطأ في حذف النسخة الاحتياطية: " . $e->getMessage());
        return [
            'success' => false,
            'message' => 'حدث خطأ أثناء حذف النسخة الاحتياطية'
        ];
    }
}

// دالة تنظيف النسخ الاحتياطية القديمة
function cleanupOldBackups() {
    $backups = getBackupFiles();
    $manualBackups = array_filter($backups, function($b) {
        return $b['type'] == 'manual';
    });
    
    $autoBackups = array_filter($backups, function($b) {
        return $b['type'] == 'auto';
    });
    
    $deletedCount = 0;
    $deletedFiles = [];
    
    // حذف النسخ التلقائية القديمة (احتفاظ بآخر 5)
    if (count($autoBackups) > 5) {
        $toDelete = array_slice($autoBackups, 5);
        foreach ($toDelete as $backup) {
            $result = deleteBackup($backup['name']);
            if ($result['success']) {
                $deletedCount++;
                $deletedFiles[] = $backup['name'];
            }
        }
    }
    
    // حذف النسخ اليدوية القديمة (احتفاظ بآخر 10)
    if (count($manualBackups) > 10) {
        $toDelete = array_slice($manualBackups, 10);
        foreach ($toDelete as $backup) {
            $result = deleteBackup($backup['name']);
            if ($result['success']) {
                $deletedCount++;
                $deletedFiles[] = $backup['name'];
            }
        }
    }
    
    if ($deletedCount > 0) {
        logAudit($GLOBALS['pdo'], 'CLEANUP_BACKUPS', 'database', 0, null, [
            'deleted' => $deletedCount,
            'files' => $deletedFiles
        ]);
        
        // إنشاء إشعار التنظيف للمسؤولين
        if (!empty($deletedFiles)) {
            try {
                $title = "تنظيف النسخ الاحتياطية القديمة";
                $message = sprintf(
                    "🧹 تم تنظيف %s نسخة احتياطية قديمة\n\n" .
                    "📁 الملفات المحذوفة:\n%s\n\n" .
                    "⏰ وقت التنظيف: %s",
                    $deletedCount,
                    implode("\n", array_slice($deletedFiles, 0, 10)),
                    date('Y-m-d H:i:s')
                );
                
                $stmt = $GLOBALS['pdo']->prepare("
                    SELECT DISTINCT u.id FROM users u
                    LEFT JOIN roles r ON u.role_id = r.id
                    WHERE u.is_active = 1 
                    AND (r.role_key IN ('ADMIN', 'SUPER_ADMIN') OR u.role_id = 1)
                ");
                $stmt->execute();
                $admins = $stmt->fetchAll(PDO::FETCH_ASSOC);
                
                foreach ($admins as $admin) {
                    $notif = $GLOBALS['pdo']->prepare("
                        INSERT INTO notifications (user_id, title, message, type, requires_action, related_module, created_by, created_at, is_read)
                        VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), 0)
                    ");
                    $notif->execute([$admin['id'], $title, $message, 'info', 0, 'backup', $_SESSION['user_id']]);
                }
            } catch (Exception $e) {
                error_log("خطأ في إنشاء إشعار التنظيف: " . $e->getMessage());
            }
        }
    }
    
    return $deletedCount;
}

// معالجة الإجراءات
$action = $_GET['action'] ?? 'list';
$filename = isset($_GET['file']) ? $_GET['file'] : '';

$userPermissions = $_SESSION['user_permissions'] ?? [];

// معالجة إنشاء نسخة احتياطية
if ($action === 'create' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$permissions_obj->canAdd('backup', $userPermissions)) {
        showMessage('error', 'ليس لديك صلاحية لإنشاء نسخ احتياطية');
        header('Location: backup.php');
        exit;
    }
    
    $type = $_POST['backup_type'] ?? 'manual';
    $result = createFullBackup($pdo, $type);
    
    if ($result['success']) {
        showMessage('success', $result['message']);
        if (isset($_POST['download']) && $_POST['download'] == '1') {
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . $result['filename'] . '"');
            header('Content-Length: ' . filesize($result['filepath']));
            readfile($result['filepath']);
            exit;
        }
    } else {
        showMessage('error', $result['message']);
    }
    
    header('Location: backup.php');
    exit;
}

// معالجة استعادة نسخة احتياطية
if ($action === 'restore' && $filename) {
    if (!$permissions_obj->canEdit('backup', $userPermissions)) {
        showMessage('error', 'ليس لديك صلاحية لاستعادة النسخ الاحتياطية');
        header('Location: backup.php');
        exit;
    }
    
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['confirm'])) {
        $result = restoreBackup($pdo, $filename);
        showMessage($result['success'] ? 'success' : 'error', $result['message']);
        header('Location: backup.php');
        exit;
    }
}

// معالجة تحميل نسخة احتياطية
if ($action === 'download' && $filename) {
    if (!$permissions_obj->canView('backup', $userPermissions)) {
        showMessage('error', 'ليس لديك صلاحية لتحميل النسخ الاحتياطية');
        header('Location: backup.php');
        exit;
    }
    
    $filepath = BACKUP_PATH . $filename;
    
    if (file_exists($filepath)) {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . filesize($filepath));
        header('Cache-Control: no-cache, must-revalidate');
        readfile($filepath);
        exit;
    } else {
        showMessage('error', 'الملف غير موجود');
        header('Location: backup.php');
        exit;
    }
}

// معالجة حذف نسخة احتياطية
if ($action === 'delete' && $filename) {
    if (!$permissions_obj->canDelete('backup', $userPermissions)) {
        showMessage('error', 'ليس لديك صلاحية لحذف النسخ الاحتياطية');
        header('Location: backup.php');
        exit;
    }
    
    $result = deleteBackup($filename);
    showMessage($result['success'] ? 'success' : 'error', $result['message']);
    header('Location: backup.php');
    exit;
}

// تنظيف النسخ القديمة
if ($action === 'cleanup') {
    if (!$permissions_obj->canManage('backup', $userPermissions)) {
        showMessage('error', 'ليس لديك صلاحية لتنظيف النسخ الاحتياطية');
        header('Location: backup.php');
        exit;
    }
    
    $deletedCount = cleanupOldBackups();
    showMessage('success', "تم تنظيف $deletedCount نسخة احتياطية قديمة");
    header('Location: backup.php');
    exit;
}

// الحصول على قائمة النسخ الاحتياطية
$backups = getBackupFiles();
$stats = [
    'total' => count($backups),
    'total_size' => array_sum(array_column($backups, 'size')),
    'total_size_formatted' => formatFileSize(array_sum(array_column($backups, 'size'))),
    'manual_count' => count(array_filter($backups, function($b) { return $b['type'] == 'manual'; })),
    'auto_count' => count(array_filter($backups, function($b) { return $b['type'] == 'auto'; }))
];

?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>إدارة النسخ الاحتياطي - مركز بي للتجميل و طب الاسنان</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.rtl.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        .dashboard-wrapper {
            padding: 30px 20px;
        }

        .content-card {
            background: var(--card-bg);
            border-radius: 20px;
            box-shadow: 0 20px 40px rgba(0, 0, 0, 0.1);
            overflow: hidden;
            animation: fadeInUp 0.5s ease;
        }

        @keyframes fadeInUp {
            from {
                opacity: 0;
                transform: translateY(30px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        .page-header {
            background: var(--primary-gradient);
            padding: 30px;
            color: white;
        }

        .page-header h1 {
            font-size: 28px;
            font-weight: 700;
            margin: 0;
        }

        .page-header p {
            margin: 10px 0 0;
            opacity: 0.9;
        }

        .stat-card {
            background: var(--card-bg);
            border-radius: 15px;
            padding: 20px;
            box-shadow: 0 5px 15px rgba(0, 0, 0, 0.08);
            transition: transform 0.3s;
        }

        .stat-card:hover {
            transform: translateY(-5px);
        }

        .stat-icon {
            width: 50px;
            height: 50px;
            border-radius: 12px;
            background: var(--primary-gradient);
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-size: 20px;
        }

        .stat-number {
            font-size: 28px;
            font-weight: 700;
            color: var(--dark);
        }

        .stat-label {
            color: var(--text-muted);
            font-size: 14px;
        }

        .table-container {
            background: var(--card-bg);
            border-radius: 15px;
            overflow-x: auto;
        }

        .backup-item {
            transition: background 0.3s;
        }

        .backup-item:hover {
            background: var(--light);
        }

        .backup-icon {
            width: 45px;
            height: 45px;
            border-radius: 12px;
            background: var(--primary-gradient);
            display: flex;
            align-items: center;
            justify-content: center;
            color: white;
            font-size: 18px;
        }

        .type-badge {
            padding: 5px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }

        .type-manual {
            background: var(--info);
            color: white;
        }

        .type-auto {
            background: var(--success);
            color: white;
        }

        .action-btn {
            width: 32px;
            height: 32px;
            border-radius: 8px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            color: white;
            transition: all 0.3s;
            text-decoration: none;
            border: none;
            cursor: pointer;
        }

        .action-btn:hover {
            transform: translateY(-2px);
            color: white;
        }

        .btn-download { background: var(--info); }
        .btn-restore { background: var(--warning); }
        .btn-delete { background: var(--danger); }

        .info-box {
            background: var(--light);
            border-radius: 12px;
            padding: 15px;
            margin-top: 25px;
        }

        .breadcrumb {
            background: transparent;
            padding: 0;
            margin-bottom: 25px;
        }

        .breadcrumb-item a {
            color: var(--primary);
            text-decoration: none;
            opacity: 0.8;
        }

        .breadcrumb-item a:hover {
            opacity: 1;
        }

        .breadcrumb-item.active {
            color: var(--secondary);
        }

        .breadcrumb-item + .breadcrumb-item::before {
            color: var(--text-muted);
        }

        @media (max-width: 768px) {
            .dashboard-wrapper {
                padding: 15px 10px;
            }
            
            .page-header {
                padding: 20px;
            }
            
            .page-header h1 {
                font-size: 22px;
            }
        }
    </style>
</head>
<body>
    <?php include '../../includes/header.php'; ?>
    
    <div class="dashboard-wrapper">
        <div class="container">
            <!-- Breadcrumb -->
            <nav aria-label="breadcrumb">
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="../../index.php"><i class="fas fa-home me-1"></i>الرئيسية</a></li>
                    <li class="breadcrumb-item active"><i class="fas fa-database me-1"></i>النسخ الاحتياطي</li>
                </ol>
            </nav>

            <!-- Main Card -->
            <div class="content-card">

                <div class="p-4">
                    <!-- Statistics -->
                    <div class="row g-4 mb-4">
                        <div class="col-md-3">
                            <div class="stat-card d-flex align-items-center">
                                <div class="stat-icon me-3">
                                    <i class="fas fa-file-archive"></i>
                                </div>
                                <div>
                                    <div class="stat-number"><?php echo $stats['total']; ?></div>
                                    <div class="stat-label">إجمالي النسخ</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="stat-card d-flex align-items-center">
                                <div class="stat-icon me-3" style="background: var(--info);">
                                    <i class="fas fa-user-plus"></i>
                                </div>
                                <div>
                                    <div class="stat-number"><?php echo $stats['manual_count']; ?></div>
                                    <div class="stat-label">نسخ يدوية</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="stat-card d-flex align-items-center">
                                <div class="stat-icon me-3" style="background: var(--success);">
                                    <i class="fas fa-clock"></i>
                                </div>
                                <div>
                                    <div class="stat-number"><?php echo $stats['auto_count']; ?></div>
                                    <div class="stat-label">نسخ تلقائية</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="stat-card d-flex align-items-center">
                                <div class="stat-icon me-3" style="background: var(--warning);">
                                    <i class="fas fa-hdd"></i>
                                </div>
                                <div>
                                    <div class="stat-number"><?php echo $stats['total_size_formatted']; ?></div>
                                    <div class="stat-label">الحجم الإجمالي</div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Backup List -->
                    <div class="table-container">
                        <div class="d-flex justify-content-between align-items-center mb-3 px-3 pt-3">
                            <h5 class="mb-0"><i class="fas fa-list text-primary me-2"></i>قائمة النسخ الاحتياطية</h5>
                            <?php if ($permissions_obj->canManage('backup', $userPermissions) && $stats['total'] > 10): ?>
                            <a href="backup.php?action=cleanup" class="btn btn-sm btn-outline-warning" onclick="return confirm('هل أنت متأكد من تنظيف النسخ القديمة؟')">
                                <i class="fas fa-broom me-1"></i>تنظيف القديم
                            </a>
                            <?php endif; ?>
                        </div>
                        
                        <?php if (empty($backups)): ?>
                        <div class="text-center py-5">
                            <i class="fas fa-database fa-4x text-muted mb-3"></i>
                            <h5 class="text-muted">لا توجد نسخ احتياطية</h5>
                            <p class="text-muted">قم بإنشاء أول نسخة احتياطية الآن</p>
                            <?php if ($permissions_obj->canAdd('backup', $userPermissions)): ?>
                            <button class="btn btn-primary mt-2" data-bs-toggle="modal" data-bs-target="#createBackupModal">
                                <i class="fas fa-plus me-2"></i>إنشاء نسخة
                            </button>
                            <?php endif; ?>
                        </div>
                        <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover">
                                <thead>
                                    <tr>
                                        <th>الملف</th>
                                        <th>النوع</th>
                                        <th>الحجم</th>
                                        <th>تاريخ الإنشاء</th>
                                        <th>الوقت</th>
                                        <th>الإجراءات</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($backups as $backup): ?>
                                    <tr class="backup-item">
                                        <td>
                                            <div class="d-flex align-items-center">
                                                <div class="backup-icon me-3">
                                                    <i class="fas <?php echo $backup['extension'] == 'zip' ? 'fa-file-archive' : 'fa-database'; ?>"></i>
                                                </div>
                                                <div>
                                                    <strong><?php echo htmlspecialchars($backup['name']); ?></strong>
                                                </div>
                                            </div>
                                        </td>
                                        <td>
                                            <span class="type-badge <?php echo $backup['type'] == 'manual' ? 'type-manual' : 'type-auto'; ?>">
                                                <i class="fas <?php echo $backup['type'] == 'manual' ? 'fa-user' : 'fa-clock'; ?>"></i>
                                                <?php echo $backup['type_text']; ?>
                                            </span>
                                        </td>
                                        <td><?php echo $backup['size_formatted']; ?></td>
                                        <td><?php echo $backup['created_date']; ?></td>
                                        <td><?php echo $backup['created_time']; ?></td>
                                        <td>
                                            <div class="d-flex gap-1">
                                                <a href="backup.php?action=download&file=<?php echo urlencode($backup['name']); ?>" 
                                                   class="action-btn btn-download" title="تحميل">
                                                    <i class="fas fa-download"></i>
                                                </a>
                                                
                                                <?php if ($permissions_obj->canEdit('backup', $userPermissions)): ?>
                                                <button onclick="showRestoreConfirm('<?php echo addslashes($backup['name']); ?>')" 
                                                        class="action-btn btn-restore" title="استعادة">
                                                    <i class="fas fa-undo-alt"></i>
                                                </button>
                                                <?php endif; ?>
                                                
                                                <?php if ($permissions_obj->canDelete('backup', $userPermissions)): ?>
                                                <a href="backup.php?action=delete&file=<?php echo urlencode($backup['name']); ?>" 
                                                   class="action-btn btn-delete" title="حذف"
                                                   onclick="return confirm('هل أنت متأكد من حذف هذه النسخة؟')">
                                                    <i class="fas fa-trash"></i>
                                                </a>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php endif; ?>
                    </div>
                    
                    <!-- Information Box -->
                    <div class="info-box">
                        <div class="d-flex">
                            <div class="me-3">
                                <i class="fas fa-info-circle fa-2x text-primary"></i>
                            </div>
                            <div>
                                <strong>معلومات مهمة:</strong><br>
                                <small>
                                    • يتم حفظ النسخ الاحتياطية في مجلد <code>backups/</code><br>
                                    • يوصى بتحميل النسخ المهمة وحفظها في مكان آمن<br>
                                    • استعادة النسخة ستؤدي إلى استبدال البيانات الحالية<br>
                                    • يتم الاحتفاظ بآخر 5 نسخ تلقائية و10 نسخ يدوية عند التنظيف<br>
                                    • يتم إرسال إشعارات للمسؤولين عند إنشاء أو استعادة أو حذف النسخ
                                </small>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Create Backup Modal -->
    <div class="modal fade" id="createBackupModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title"><i class="fas fa-plus-circle me-2"></i>إنشاء نسخة احتياطية</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" action="backup.php?action=create">
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">نوع النسخة</label>
                            <select name="backup_type" class="form-select">
                                <option value="manual">يدوي</option>
                                <option value="auto">تلقائي</option>
                            </select>
                            <small class="text-muted">النسخ التلقائية سيتم تنظيفها عند تجاوز 5 نسخ</small>
                        </div>
                        <div class="form-check mb-3">
                            <input type="checkbox" class="form-check-input" id="download" name="download" value="1">
                            <label class="form-check-label" for="download">تحميل النسخة بعد الإنشاء</label>
                        </div>
                        <div class="alert alert-warning">
                            <i class="fas fa-exclamation-triangle me-2"></i>
                            قد تستغرق العملية بعض الوقت حسب حجم قاعدة البيانات
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                        <button type="submit" class="btn btn-primary">إنشاء</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Restore Confirm Modal -->
    <div class="modal fade" id="restoreConfirmModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header bg-warning">
                    <h5 class="modal-title"><i class="fas fa-exclamation-triangle me-2"></i>تأكيد الاستعادة</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <form method="POST" id="restoreForm">
                    <div class="modal-body">
                        <div class="alert alert-danger">
                            <i class="fas fa-exclamation-circle me-2"></i>
                            <strong>تحذير!</strong> استعادة النسخة ستؤدي إلى استبدال البيانات الحالية
                        </div>
                        <p>هل أنت متأكد من استعادة: <strong id="backupFileName"></strong>؟</p>
                        <div class="form-check">
                            <input type="checkbox" class="form-check-input" id="confirmRestore" name="confirm" value="1" required>
                            <label class="form-check-label" for="confirmRestore">نعم، أنا متأكد</label>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                        <button type="submit" class="btn btn-warning" id="restoreBtn" disabled>استعادة</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    
    
    <script>
    $(document).ready(function() {
        $('#confirmRestore').change(function() {
            $('#restoreBtn').prop('disabled', !this.checked);
        });
        
        $('[data-bs-toggle="tooltip"]').tooltip();
    });
    
    let restoreModal;
    
    function showRestoreConfirm(filename) {
        $('#backupFileName').text(filename);
        $('#restoreForm').attr('action', 'backup.php?action=restore&file=' + encodeURIComponent(filename));
        $('#confirmRestore').prop('checked', false);
        $('#restoreBtn').prop('disabled', true);
        
        if (!restoreModal) {
            restoreModal = new bootstrap.Modal(document.getElementById('restoreConfirmModal'));
        }
        restoreModal.show();
    }

    </script>
    
    <?php include '../../includes/footer.php'; ?>
</body>
</html>