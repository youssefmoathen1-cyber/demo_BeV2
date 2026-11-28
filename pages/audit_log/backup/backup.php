<?php
// pages/backup/backup.php

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once '../../config/config.php';

// التحقق من الصلاحية
checkPermission('backup', 'allow_view');

// جلب معلومات العيادة
$clinic_info = getClinicInfo($pdo);

$userId = $_SESSION['user_id'];
$message = '';
$messageType = '';

// --- Handle Actions (Create, Download, Delete) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];

    // 1. إنشاء نسخة احتياطية يدوية
    if ($action === 'create_backup') {
        $backupName = 'backup_manual_' . date('Y-m-d_H-i-s') . '.sql';
        $backupPath = dirname(__DIR__, 4) . '/becenter_private_backups/' . $backupName;

        // التحقق من وجود مجلد النسخ الاحتياطية
        if (!file_exists(dirname($backupPath))) {
            mkdir(dirname($backupPath), 0777, true);
        }

        // الحصول على إعدادات الاتصال من PDO
        try {
            // محاولة استخراج معلومات الاتصال من كائن PDO
            $dbInfo = [
                'host' => 'localhost',
                'dbname' => 'clinik_database',
                'user' => 'root',
                'pass' => ''
            ];
            
            // إذا كان هناك طريقة للحصول على اسم قاعدة البيانات من PDO
            $dbName = 'clinik_database'; // اسم قاعدة البيانات من ملف SQL
            
            // استخدام mysqldump مع القيم الافتراضية لـ WAMP
            $command = sprintf(
                'C:\\wamp64\\bin\\mysql\\mysql9.1.0\\bin\\mysqldump --user=%s --password=%s --host=%s %s > "%s" 2>&1',
                'root',      // مستخدم قاعدة البيانات الافتراضي لـ WAMP
                '',          // كلمة المرور الافتراضية فارغة في WAMP
                'localhost', // المضيف المحلي
                $dbName,
                $backupPath
            );

            $output = [];
            $returnCode = 0;
            exec($command, $output, $returnCode);

            if ($returnCode === 0 && file_exists($backupPath) && filesize($backupPath) > 0) {
                // تسجيل العملية في جدول backup_logs
                $fileSize = filesize($backupPath);
                
                try {
                    $insertQuery = "INSERT INTO backup_logs (backup_type, backup_name, backup_date, status, file_path, file_size, notes, created_by) 
                                    VALUES ('MANUAL', ?, NOW(), 'SUCCESS', ?, ?, 'تم إنشاء النسخة الاحتياطية بنجاح', ?)";
                    $stmt = $pdo->prepare($insertQuery);
                    $stmt->execute([$backupName, $backupPath, $fileSize, $userId]);

                    $message = "✅ تم إنشاء النسخة الاحتياطية بنجاح: " . $backupName;
                    $messageType = 'success';
                } catch (PDOException $e) {
                    $message = "⚠️ تم إنشاء النسخة ولكن فشل في تسجيل السجل: ";
                    $messageType = 'warning';
                }
            } else {
                // إذا فشل mysqldump، نستخدم طريقة PHP البديلة
                $message = "محاولة استخدام طريقة PHP البديلة للنسخ الاحتياطي...";
                $messageType = 'info';
                
                // محاولة النسخ باستخدام PHP
                $tables = [];
                $result = $pdo->query("SHOW TABLES");
                while ($row = $result->fetch(PDO::FETCH_NUM)) {
                    $tables[] = $row[0];
                }

                $sql = "-- النسخ الاحتياطي لقاعدة البيانات: clinik_database\n";
                $sql .= "-- تاريخ النسخ: " . date('Y-m-d H:i:s') . "\n";
                $sql .= "-- --------------------------------------------------------\n\n";

                foreach ($tables as $table) {
                    // هيكل الجدول
                    $createTable = $pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM);
                    $sql .= "\n\n-- --------------------------------------------------------\n";
                    $sql .= "-- هيكل الجدول: `$table`\n";
                    $sql .= "-- --------------------------------------------------------\n\n";
                    $sql .= "DROP TABLE IF EXISTS `$table`;\n";
                    $sql .= $createTable[1] . ";\n\n";

                    // بيانات الجدول
                    $rows = $pdo->query("SELECT * FROM `$table`");
                    $rows->setFetchMode(PDO::FETCH_ASSOC);
                    $numRows = $rows->rowCount();

                    if ($numRows > 0) {
                        $sql .= "-- --------------------------------------------------------\n";
                        $sql .= "-- بيانات الجدول: `$table`\n";
                        $sql .= "-- --------------------------------------------------------\n\n";

                        while ($row = $rows->fetch()) {
                            $values = array_map(function($value) use ($pdo) {
                                if ($value === null) return 'NULL';
                                return "'" . addslashes($value) . "'";
                            }, array_values($row));
                            
                            $sql .= "INSERT INTO `$table` VALUES (" . implode(', ', $values) . ");\n";
                        }
                        $sql .= "\n";
                    }
                }

                // حفظ الملف
                if (file_put_contents($backupPath, $sql)) {
                    $fileSize = filesize($backupPath);
                    
                    try {
                        $insertQuery = "INSERT INTO backup_logs (backup_type, backup_name, backup_date, status, file_path, file_size, notes, created_by) 
                                        VALUES ('MANUAL', ?, NOW(), 'SUCCESS', ?, ?, 'تم إنشاء النسخة الاحتياطية باستخدام PHP', ?)";
                        $stmt = $pdo->prepare($insertQuery);
                        $stmt->execute([$backupName, $backupPath, $fileSize, $userId]);

                        $message = "✅ تم إنشاء النسخة الاحتياطية بنجاح باستخدام PHP: " . $backupName;
                        $messageType = 'success';
                    } catch (PDOException $e) {
                        $message = "⚠️ تم إنشاء النسخة ولكن فشل في تسجيل السجل: ";
                        $messageType = 'warning';
                    }
                } else {
                    throw new Exception("فشل في كتابة ملف النسخ الاحتياطي");
                }
            }
        } catch (Exception $e) {
            $message = "❌ فشل في إنشاء النسخة الاحتياطية: ";
            $messageType = 'danger';
            
            // تسجيل الفشل
            try {
                $insertQuery = "INSERT INTO backup_logs (backup_type, backup_name, backup_date, status, file_path, notes, created_by) 
                                VALUES ('MANUAL', ?, NOW(), 'FAILED', ?, 'فشل في إنشاء النسخة: " . addslashes($e->getMessage()) . "', ?)";
                $stmt = $pdo->prepare($insertQuery);
                $stmt->execute([$backupName, $backupPath ?? '', $userId]);
            } catch (PDOException $e) {
                // تجاهل خطأ التسجيل
            }
        }
    }

    // 2. حذف نسخة احتياطية
    if ($action === 'delete_backup' && isset($_POST['backup_id'])) {
        $backupId = intval($_POST['backup_id']);

        try {
            // جلب مسار الملف لحذفه من السيرفر
            $selectQuery = "SELECT file_path FROM backup_logs WHERE id = ?";
            $stmt = $pdo->prepare($selectQuery);
            $stmt->execute([$backupId]);
            $backup = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($backup && !empty($backup['file_path']) && file_exists($backup['file_path'])) {
                unlink($backup['file_path']); // حذف الملف
            }

            // حذف السجل من قاعدة البيانات
            $deleteQuery = "DELETE FROM backup_logs WHERE id = ?";
            $stmt = $pdo->prepare($deleteQuery);
            if ($stmt->execute([$backupId])) {
                $message = "✅ تم حذف النسخة الاحتياطية بنجاح.";
                $messageType = 'success';
            } else {
                $message = "❌ فشل في حذف السجل.";
                $messageType = 'danger';
            }
        } catch (PDOException $e) {
            $message = "❌ حدث خطأ في قاعدة البيانات: ";
            $messageType = 'danger';
        }
    }
}

// --- Fetch Backup Logs ---
try {
    $logsQuery = "SELECT bl.*, u.full_name as creator_name 
                  FROM backup_logs bl 
                  LEFT JOIN users u ON bl.created_by = u.id 
                  ORDER BY bl.backup_date DESC";
    $logsStmt = $pdo->query($logsQuery);
    $logs = $logsStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $logs = [];
    $message = "خطأ في جلب سجل النسخ: ";
    $messageType = 'danger';
}

// --- Fetch Settings (للإعدادات التلقائية) ---
$backupSettings = [];
try {
    // التحقق من وجود جدول system_settings
    $checkTable = $pdo->query("SHOW TABLES LIKE 'system_settings'");
    if ($checkTable->rowCount() > 0) {
        $settingsQuery = "SELECT setting_key, setting_value FROM system_settings WHERE setting_group = 'backup'";
        $settingsStmt = $pdo->query($settingsQuery);
        while ($row = $settingsStmt->fetch(PDO::FETCH_ASSOC)) {
            $backupSettings[$row['setting_key']] = $row['setting_value'];
        }
    }
} catch (PDOException $e) {
    // تجاهل الخطأ إذا لم يكن الجدول موجوداً
}

// حساب الإحصائيات
$totalBackups = count($logs);
$successCount = 0;
$failedCount = 0;
$inProgressCount = 0;
$totalSize = 0;

foreach ($logs as $log) {
    if ($log['status'] === 'SUCCESS') $successCount++;
    elseif ($log['status'] === 'FAILED') $failedCount++;
    elseif ($log['status'] === 'IN_PROGRESS') $inProgressCount++;
    
    if ($log['file_size']) {
        $totalSize += $log['file_size'];
    }
}

// الحصول على آخر نسخة
$lastBackup = !empty($logs) ? $logs[0] : null;
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>إدارة النسخ الاحتياطية - <?php echo $clinic_info['name_ar'] ?? 'المركز الطبي'; ?></title>
    
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap 5 CSS RTL -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.rtl.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.10.0/font/bootstrap-icons.css">
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <!-- DataTables -->
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.4/css/dataTables.bootstrap5.min.css">
    
    <style>

        
        .stat-card {
            border-radius: 10px;
            box-shadow: 0 4px 6px rgba(0,0,0,0.1);
            transition: transform 0.3s ease;
            border: none;
            height: 100%;
        }
        
        .stat-card:hover {
            transform: translateY(-5px);
        }
        
        .backup-card {
            border-radius: 15px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.1);
            border: none;
            margin-bottom: 30px;
        }
        
        .btn-action {
            margin: 0 2px;
            border-radius: 8px;
            padding: 0.375rem 0.75rem;
        }
        
        .table th, .table td {
            vertical-align: middle;
        }
        
        .file-path {
            max-width: 200px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        
        .navbar-brand {
            font-weight: 700;
        }
        
        /* تخصيص DataTables */
        .dataTables_wrapper .dataTables_length,
        .dataTables_wrapper .dataTables_filter,
        .dataTables_wrapper .dataTables_info,
        .dataTables_wrapper .dataTables_paginate {
            margin-bottom: 1rem;
        }
        
        .dataTables_paginate .paginate_button.current {
            background: var(--primary-color) !important;
            color: white !important;
            border: none !important;
        }
    </style>
</head>
<body>
    <?php include '../../includes/header.php'; ?>
    
    <div class="container-fluid mt-4">
        <!-- عنوان الصفحة مع breadcrumb -->
        <nav aria-label="breadcrumb" class="mb-4">
            <ol class="breadcrumb">
                <li class="breadcrumb-item"><a href="../dashboard/dashboard.php">لوحة التحكم</a></li>
                <li class="breadcrumb-item"><a href="../settings/settings.php">الإعدادات</a></li>
                <li class="breadcrumb-item active" aria-current="page">النسخ الاحتياطية</li>
            </ol>
        </nav>


        <!-- رسائل التنبيه -->
        <?php if ($message): ?>
            <div class="alert alert-<?php echo $messageType; ?> alert-dismissible fade show" role="alert">
                <i class="fas fa-<?php echo $messageType === 'success' ? 'check-circle' : ($messageType === 'danger' ? 'exclamation-circle' : 'info-circle'); ?> me-2"></i>
                <?php echo $message; ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <!-- بطاقات الإحصائيات السريعة -->
        <div class="row g-4 mb-4">
            <div class="col-md-3 col-sm-6">
                <div class="card stat-card border-primary">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <h5 class="card-title text-primary">إجمالي النسخ</h5>
                                <h2 class="fw-bold"><?php echo number_format($totalBackups); ?></h2>
                                <?php if ($lastBackup): ?>
                                    <small class="text-muted">آخر نسخة: <?php echo date('Y-m-d', strtotime($lastBackup['backup_date'])); ?></small>
                                <?php endif; ?>
                            </div>
                            <div class="card-icon text-primary">
                                <i class="fas fa-copy fa-2x opacity-50"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="col-md-3 col-sm-6">
                <div class="card stat-card border-success">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <h5 class="card-title text-success">ناجحة</h5>
                                <h2 class="fw-bold"><?php echo $successCount; ?></h2>
                                <small class="text-muted">من أصل <?php echo $totalBackups; ?> نسخة</small>
                            </div>
                            <div class="card-icon text-success">
                                <i class="fas fa-check-circle fa-2x opacity-50"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="col-md-3 col-sm-6">
                <div class="card stat-card border-danger">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <h5 class="card-title text-danger">فاشلة</h5>
                                <h2 class="fw-bold"><?php echo $failedCount; ?></h2>
                                <small class="text-muted">نسبة الفشل: <?php echo $totalBackups > 0 ? round(($failedCount / $totalBackups) * 100, 1) : 0; ?>%</small>
                            </div>
                            <div class="card-icon text-danger">
                                <i class="fas fa-exclamation-triangle fa-2x opacity-50"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="col-md-3 col-sm-6">
                <div class="card stat-card border-info">
                    <div class="card-body">
                        <div class="d-flex justify-content-between align-items-center">
                            <div>
                                <h5 class="card-title text-info">الحجم الإجمالي</h5>
                                <h2 class="fw-bold"><?php echo $totalSize > 0 ? number_format($totalSize / 1024 / 1024, 2) : 0; ?> MB</h2>
                                <small class="text-muted"><?php echo $totalSize > 0 ? number_format($totalSize / 1024 / 1024 / 1024, 2) : 0; ?> GB</small>
                            </div>
                            <div class="card-icon text-info">
                                <i class="fas fa-hdd fa-2x opacity-50"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- صف الإجراءات والإعدادات -->
        <div class="row g-4 mb-4">
            <div class="col-lg-4">
                <div class="card backup-card">
                    <div class="card-header bg-white py-3 border-bottom">
                        <h5 class="mb-0 fw-bold">
                            <i class="fas fa-plus-circle me-2 text-primary"></i>
                            إنشاء نسخة احتياطية
                        </h5>
                    </div>
                    <div class="card-body">
                        <form method="POST">
                            <input type="hidden" name="action" value="create_backup">
                            <button type="submit" class="btn btn-primary btn-lg w-100 mb-3" onclick="return confirm('سيتم إنشاء نسخة احتياطية جديدة. هل أنت متأكد؟')">
                                <i class="fas fa-save me-2"></i>
                                إنشاء نسخة احتياطية يدوية
                            </button>
                        </form>
                        
                        <hr>
                        
                        <div class="d-flex align-items-center mb-3">
                            <i class="fas fa-info-circle text-primary me-2"></i>
                            <small class="text-muted">
                                سيتم حفظ النسخة في مجلد backups/ على السيرفر
                            </small>
                        </div>
                        
                        <?php if ($lastBackup && $lastBackup['status'] === 'SUCCESS'): ?>
                        <div class="alert alert-success mb-0">
                            <i class="fas fa-clock me-2"></i>
                            <strong>آخر نسخة ناجحة:</strong><br>
                            <small><?php echo date('Y-m-d H:i:s', strtotime($lastBackup['backup_date'])); ?></small>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            
            <div class="col-lg-4">
                <div class="card backup-card">
                    <div class="card-header bg-white py-3 border-bottom">
                        <h5 class="mb-0 fw-bold">
                            <i class="fas fa-clock me-2 text-warning"></i>
                            إعدادات النسخ التلقائي
                        </h5>
                    </div>
                    <div class="card-body">
                        <form method="POST" action="update_backup_settings.php">
                            <div class="mb-4">
                                <div class="form-check form-switch">
                                    <input class="form-check-input" type="checkbox" name="auto_backup" id="autoBackup" 
                                           <?php echo ($backupSettings['auto_backup'] ?? 0) ? 'checked' : ''; ?>>
                                    <label class="form-check-label fw-bold" for="autoBackup">
                                        تفعيل النسخ التلقائي
                                    </label>
                                </div>
                                <small class="text-muted d-block mt-1">سيتم إنشاء نسخ احتياطية تلقائياً وفق الجدول المحدد</small>
                            </div>
                            
                            <div class="mb-3">
                                <label class="form-label fw-bold">تكرار النسخ</label>
                                <select class="form-select" name="backup_frequency">
                                    <option value="DAILY" <?php echo ($backupSettings['backup_frequency'] ?? '') === 'DAILY' ? 'selected' : ''; ?>>يومي</option>
                                    <option value="WEEKLY" <?php echo ($backupSettings['backup_frequency'] ?? '') === 'WEEKLY' ? 'selected' : ''; ?>>أسبوعي</option>
                                    <option value="MONTHLY" <?php echo ($backupSettings['backup_frequency'] ?? '') === 'MONTHLY' ? 'selected' : ''; ?>>شهري</option>
                                </select>
                            </div>
                            
                            <div class="mb-3">
                                <label class="form-label fw-bold">وقت النسخ</label>
                                <input type="time" class="form-control" name="backup_time" 
                                       value="<?php echo htmlspecialchars($backupSettings['backup_time'] ?? '02:00'); ?>">
                                <small class="text-muted">يفضل اختيار وقت متأخر لتقليل التأثير على الأداء</small>
                            </div>
                            
                            <div class="mb-4">
                                <label class="form-label fw-bold">الاحتفاظ بالنسخ لمدة (أيام)</label>
                                <input type="number" class="form-control" name="keep_backups_days" 
                                       value="<?php echo htmlspecialchars($backupSettings['keep_backups_days'] ?? 30); ?>" min="1" max="365">
                            </div>
                            
                            <button type="submit" class="btn btn-outline-warning w-100">
                                <i class="fas fa-save me-2"></i>
                                حفظ الإعدادات
                            </button>
                        </form>
                    </div>
                </div>
            </div>
            
            <div class="col-lg-4">
                <div class="card backup-card">
                    <div class="card-header bg-white py-3 border-bottom">
                        <h5 class="mb-0 fw-bold">
                            <i class="fas fa-shield-alt me-2 text-success"></i>
                            معلومات وأدوات
                        </h5>
                    </div>
                    <div class="card-body">
                        <ul class="list-group list-group-flush">
                            <li class="list-group-item d-flex align-items-center px-0">
                                <i class="fas fa-database text-primary me-3"></i>
                                <div>
                                    <strong>حجم قاعدة البيانات:</strong><br>
                                    <small class="text-muted">تقريبي: <?php echo $totalSize > 0 ? number_format($totalSize / 1024 / 1024, 2) : 'غير معروف'; ?> MB</small>
                                </div>
                            </li>
                            <li class="list-group-item d-flex align-items-center px-0">
                                <i class="fas fa-hard-drive text-info me-3"></i>
                                <div>
                                    <strong>المساحة المتوفرة:</strong><br>
                                    <small class="text-muted"><?php 
                                        $freeSpace = @disk_free_space(__DIR__ . '/../../');
                                        $totalSpace = @disk_total_space(__DIR__ . '/../../');
                                        if ($freeSpace !== false) {
                                            echo number_format($freeSpace / 1024 / 1024 / 1024, 2) . ' GB من أصل ' . 
                                                 number_format($totalSpace / 1024 / 1024 / 1024, 2) . ' GB';
                                        } else {
                                            echo 'غير متاح';
                                        }
                                    ?></small>
                                </div>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>

        <!-- جدول سجل النسخ الاحتياطية -->
        <div class="card backup-card">
            <div class="card-header bg-white py-3 border-bottom">
                <h5 class="mb-0 fw-bold">
                    <i class="fas fa-history me-2 text-primary"></i>
                    سجل النسخ الاحتياطية
                </h5>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table id="backupTable" class="table table-hover">
                        <thead>
                            <tr>
                                <th>#</th>
                                <th>الاسم</th>
                                <th>النوع</th>
                                <th>التاريخ</th>
                                <th>الحالة</th>
                                <th>الحجم</th>
                                <th>المسار</th>
                                <th>تم بواسطة</th>
                                <th>الإجراءات</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($logs)): ?>
                                <tr>
                                    <td colspan="9" class="text-center py-4">
                                        <i class="fas fa-database fa-3x text-muted mb-3"></i>
                                        <p class="text-muted">لا توجد نسخ احتياطية بعد</p>
                                    </td>
                                </tr>
                            <?php else: ?>
                                <?php foreach ($logs as $index => $log): 
                                    $badgeClass = '';
                                    $statusText = '';
                                    
                                    if ($log['status'] === 'SUCCESS') {
                                        $badgeClass = 'active';
                                        $statusText = 'ناجحة';
                                    } elseif ($log['status'] === 'FAILED') {
                                        $badgeClass = 'inactive';
                                        $statusText = 'فاشلة';
                                    } elseif ($log['status'] === 'IN_PROGRESS') {
                                        $badgeClass = 'pending';
                                        $statusText = 'قيد التنفيذ';
                                    }
                                ?>
                                <tr>
                                    <td><?php echo $index + 1; ?></td>
                                    <td>
                                        <span class="fw-bold"><?php echo htmlspecialchars($log['backup_name']); ?></span>
                                    </td>
                                    <td>
                                        <?php if ($log['backup_type'] === 'AUTO'): ?>
                                            <span class="system-badge info"><i class="fas fa-clock me-1"></i> تلقائي</span>
                                        <?php else: ?>
                                            <span class="system-badge disabled"><i class="fas fa-user me-1"></i> يدوي</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <i class="fas fa-calendar-alt text-muted me-1"></i>
                                        <?php echo date('Y-m-d', strtotime($log['backup_date'])); ?><br>
                                        <small class="text-muted"><?php echo date('H:i:s', strtotime($log['backup_date'])); ?></small>
                                    </td>
                                    <td>
                                        <span class="system-badge <?php echo $badgeClass; ?>">
                                            <i class="fas fa-<?php 
                                                echo $badgeClass === 'active' ? 'check-circle' : 
                                                    ($badgeClass === 'inactive' ? 'exclamation-circle' : 'spinner'); 
                                            ?> me-1"></i>
                                            <?php echo $statusText; ?>
                                        </span>
                                    </td>
                                    <td>
                                        <?php if ($log['file_size']): ?>
                                            <span class="system-badge disabled">
                                                <?php echo number_format($log['file_size'] / 1024, 2); ?> KB
                                            </span>
                                        <?php else: ?>
                                            <span class="text-muted">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="file-path" title="<?php echo htmlspecialchars($log['file_path'] ?? ''); ?>">
                                            <i class="fas fa-folder-open text-muted me-1"></i>
                                            <small><?php echo htmlspecialchars(basename($log['file_path'] ?? '-')); ?></small>
                                        </div>
                                    </td>
                                    <td>
                                        <?php if (!empty($log['creator_name'])): ?>
                                            <i class="fas fa-user-circle text-muted me-1"></i>
                                            <?php echo htmlspecialchars($log['creator_name']); ?>
                                        <?php else: ?>
                                            <span class="text-muted"><i class="fas fa-robot me-1"></i> النظام</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="btn-group" role="group">
                                            <?php if ($log['status'] === 'SUCCESS' && !empty($log['file_path']) && file_exists($log['file_path'])): ?>
                                                <a href="download_backup.php?id=<?php echo $log['id']; ?>" 
                                                   class="btn btn-sm btn-success btn-action" 
                                                   title="تحميل">
                                                    <i class="fas fa-download"></i>
                                                </a>
                                            <?php endif; ?>
                                            
                                            <form method="POST" style="display:inline;" 
                                                  onsubmit="return confirm('هل أنت متأكد من حذف هذه النسخة؟\nلا يمكن التراجع عن هذا الإجراء.');">
                                                <input type="hidden" name="action" value="delete_backup">
                                                <input type="hidden" name="backup_id" value="<?php echo $log['id']; ?>">
                                                <button type="submit" class="btn btn-sm btn-danger btn-action" title="حذف">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <!-- Scripts -->
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.4/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.4/js/dataTables.bootstrap5.min.js"></script>
    
    <script>
        $(document).ready(function() {
            <?php if (!empty($logs)): ?>
            $('#backupTable').DataTable({
                language: {
                    url: '//cdn.datatables.net/plug-ins/1.13.4/i18n/ar.json'
                },
                order: [[3, 'desc']],
                pageLength: 10,
                lengthMenu: [[5, 10, 25, 50, -1], [5, 10, 25, 50, "الكل"]],
                columnDefs: [
                    { orderable: false, targets: [7, 8] }
                ]
            });
            <?php endif; ?>
        });
    </script>
</body>
</html>