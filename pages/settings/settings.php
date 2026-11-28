<?php
// pages/settings/settings.php
require_once '../../config/config.php';

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    echo "<script>window.location.href = '../../auth/login.php';</script>";
    exit;
}

// التحقق من صلاحية الإعدادات - فقط SUPER_ADMIN و ADMIN يمكنهم الوصول
if (!hasPermission('settings', 'manage') && !hasPermission('settings', 'allow_view')) {
    echo "<script>window.location.href = '../../unauthorized.php';</script>";
    exit;
}

// الحصول على إجراء الطلب
$action = $_GET['action'] ?? 'general';
$settingId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($action === 'download_backup') {
    $file = basename((string)($_GET['file'] ?? ''));
    $found = null;
    foreach (listDatabaseBackups() as $candidate) {
        if ($candidate['name'] === $file) {
            $found = $candidate;
            break;
        }
    }
    if ($found === null || !is_file($found['path'])) {
        http_response_code(404);
        exit('Not found');
    }
    $mimeTypes = ['sql' => 'application/sql', 'zip' => 'application/zip', 'gz' => 'application/gzip'];
    header('Content-Type: ' . $mimeTypes[$found['ext']]);
    header('Content-Disposition: attachment; filename="' . $file . '"');
    header('Content-Length: ' . filesize($found['path']));
    readfile($found['path']);
    exit;
}

if ($action === 'delete_backup' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if (!hasPermission('settings', 'manage')) {
        echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية الحذف']);
        exit;
    }
    $file = basename((string)($_POST['filename'] ?? ''));
    $target = null;
    foreach (listDatabaseBackups() as $candidate) {
        if ($candidate['name'] === $file && $candidate['local']) {
            $target = $candidate;
            break;
        }
    }
    if ($target === null || !@unlink($target['path'])) {
        echo json_encode(['success' => false, 'message' => 'الملف غير موجود أو تعذّر حذفه']);
        exit;
    }
    echo json_encode(['success' => true]);
    exit;
}

// معالجة النماذج
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // التحقق من صلاحية التعديل
    if (!hasPermission('settings', 'manage')) {
        showMessage('error', 'ليس لديك صلاحية لتعديل الإعدادات');
        echo "<script>window.location.href = 'settings.php';</script>";
        exit;
    }
    
    $data = cleanInput($_POST);
    
    try {
        switch ($action) {
            case 'general':
                handleGeneralSettings($pdo, $data);
                break;
            case 'financial':
                handleFinancialSettings($pdo, $data);
                break;
            case 'system':
                handleSystemSettings($pdo, $data);
                break;
            case 'email':
                handleEmailSettings($pdo, $data);
                break;
            case 'backup':
                handleBackupSettings($pdo, $data);
                break;
            default:
                showMessage('error', 'إجراء غير معروف');
                echo "<script>window.location.href = 'settings.php';</script>";
                exit;
        }
    } catch (Exception $e) {
        showMessage('error', 'حدث خطأ: ');
        echo "<script>window.location.href = 'settings.php?action={$action}';</script>";
        exit;
    }
}

// =====================================================
// دوال المعالجة
// =====================================================

function handleGeneralSettings($pdo, $data) {
    try {
        $pdo->beginTransaction();
        
        $settings = [
            'system_name_ar' => $data['system_name_ar'] ?? '',
            'clinic_name' => $data['clinic_name'] ?? '',
            'clinic_name_ar' => $data['clinic_name_ar'] ?? '',
            'clinic_address' => $data['clinic_address'] ?? '',
            'clinic_phone' => $data['clinic_phone'] ?? '',
            'clinic_email' => $data['clinic_email'] ?? '',
            'clinic_logo' => $data['clinic_logo'] ?? '',
            'working_hours' => $data['working_hours'] ?? '',
            'working_days' => $data['working_days'] ?? '',
            'week_start_day' => $data['week_start_day'] ?? 'Saturday',
            'currency' => $data['currency'] ?? 'USD',
            'currency_symbol' => $data['currency_symbol'] ?? '$',
            'decimal_places' => $data['decimal_places'] ?? '2',
            'date_format' => $data['date_format'] ?? 'Y-m-d',
            'time_format' => $data['time_format'] ?? 'H:i',
            'language' => $data['language'] ?? 'ar',
            'timezone' => $data['timezone'] ?? 'Asia/Damascus'
        ];
        
        foreach ($settings as $key => $value) {
            $stmt = $pdo->prepare("
                INSERT INTO system_settings (setting_key, setting_value, updated_by, updated_at) 
                VALUES (?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE 
                setting_value = VALUES(setting_value), 
                updated_by = VALUES(updated_by), 
                is_active = 1,
                updated_at = NOW()
            ");
            $stmt->execute([$key, $value, $_SESSION['user_id']]);
        }
        
        // مزامنة العملة الافتراضية مع جدول currency_settings
        $code = $settings['currency'];
        $stmt = $pdo->prepare("
            INSERT INTO currency_settings (setting_key, setting_value, description, updated_at) 
            VALUES ('default_currency', ?, 'العملة الافتراضية للنظام', NOW())
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()
        ");
        $stmt->execute([$code]);
        
        // تحديث is_primary في جدول currencies
        $pdo->exec("UPDATE currencies SET is_primary = 0");
        $pdo->prepare("UPDATE currencies SET is_primary = 1 WHERE currency_code = ?")->execute([$code]);
        
        // مزامنة عدد الخانات العشرية مع جدول currency_settings
        $stmt = $pdo->prepare("
            INSERT INTO currency_settings (setting_key, setting_value, description, updated_at)
            VALUES ('decimal_places', ?, 'عدد الخانات العشرية للأرقام المالية', NOW())
            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()
        ");
        $stmt->execute([$settings['decimal_places']]);

        // تحديث currency_symbol في system_settings إذا كان موجوداً
        if (!empty($data['currency_symbol'])) {
            $stmt = $pdo->prepare("
                INSERT INTO currency_settings (setting_key, setting_value, description, updated_at)
                VALUES ('currency_symbol', ?, 'رمز العملة', NOW())
                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()
            ");
            $stmt->execute([$data['currency_symbol']]);
        }
        
        $pdo->commit();
        QueryCache::forget('clinic_info');
        clearSystemSettingsCache();
        showMessage('success', 'تم حفظ الإعدادات العامة بنجاح');
        echo "<script>window.location.href = 'settings.php?action=general';</script>";
        exit;
        
    } catch (PDOException $e) {
        $pdo->rollBack();
        error_log("Error saving general settings: " . $e->getMessage());
        showMessage('error', 'حدث خطأ في حفظ الإعدادات: ');
    }
}

/**
 * أنواع الترقيم التي يمكن ضبطها من الإعدادات المالية
 */
function getNumberingTypes() {
    return [
        'INV'   => ['label' => 'الفواتير',              'table' => 'invoices'],
        'RCP'   => ['label' => 'سندات القبض',            'table' => 'receipts'],
        'ADV'   => ['label' => 'الدفعات تحت الحساب',      'table' => 'receipts'],
        'ExADV' => ['label' => 'توزيع الدفعات (ExADV)',  'table' => 'receipts'],
        'EXC'   => ['label' => 'صرف الفائض',             'table' => 'receipts'],
        'REF'   => ['label' => 'سندات الرد',             'table' => 'receipts'],
    ];
}

function handleFinancialSettings($pdo, $data) {
    try {
        $pdo->beginTransaction();
        foreach (getNumberingTypes() as $prefix => $meta) {
            $segment = trim((string)($data['segment_' . $prefix] ?? date('Y')));
            $segment = preg_replace('/[^A-Za-z0-9_-]/', '', $segment);
            if ($segment === '') $segment = date('Y');
            $start = max(1, (int)($data['start_' . $prefix] ?? 1));
            $pad = (int)($data['pad_' . $prefix] ?? 6);
            if ($pad < 1 || $pad > 12) $pad = 6;

            $values = [
                'numbering_segment_' . $prefix => $segment,
                'numbering_start_' . $prefix   => (string)$start,
                'numbering_pad_' . $prefix     => (string)$pad,
            ];
            foreach ($values as $key => $value) {
                $stmt = $pdo->prepare("
                    INSERT INTO system_settings (setting_key, setting_value, updated_by, updated_at)
                    VALUES (?, ?, ?, NOW())
                    ON DUPLICATE KEY UPDATE
                        setting_value = VALUES(setting_value), is_active = 1,
                        updated_by = VALUES(updated_by), updated_at = NOW()
                ");
                $stmt->execute([$key, $value, $_SESSION['user_id']]);
            }
        }
        $pdo->commit();
        clearSystemSettingsCache();
        showMessage('success', 'تم حفظ الإعدادات المالية بنجاح');
        echo "<script>window.location.href = 'settings.php?action=financial';</script>";
        exit;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        showMessage('error', 'حدث خطأ في حفظ الإعدادات المالية: ');
    }
}

function handleSystemSettings($pdo, $data) {
    try {
        $pdo->beginTransaction();
        
        $settings = [
            'system_name' => $data['system_name'] ?? 'Be Center',
            'system_version' => $data['system_version'] ?? '1.0.0',
            'maintenance_mode' => isset($data['maintenance_mode']) ? '1' : '0',
            'maintenance_message' => $data['maintenance_message'] ?? '',
            'debug_mode' => isset($data['debug_mode']) ? '1' : '0',
            'session_timeout' => $data['session_timeout'] ?? '60',
            'max_login_attempts' => $data['max_login_attempts'] ?? '5',
            'password_expiry_days' => $data['password_expiry_days'] ?? '90',
            'enable_audit_log' => isset($data['enable_audit_log']) ? '1' : '0',
            'log_retention_days' => $data['log_retention_days'] ?? '30',
            'ai_widget_enabled' => isset($data['ai_widget_enabled']) ? '1' : '0'
        ];
        
        foreach ($settings as $key => $value) {
            $stmt = $pdo->prepare("
                INSERT INTO system_settings (setting_key, setting_value, updated_by, updated_at) 
                VALUES (?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE 
                setting_value = VALUES(setting_value), 
                updated_by = VALUES(updated_by), 
                is_active = 1,
                updated_at = NOW()
            ");
            $stmt->execute([$key, $value, $_SESSION['user_id']]);
        }
        
        $pdo->commit();
        clearSystemSettingsCache();
        showMessage('success', 'تم حفظ إعدادات النظام بنجاح');
        echo "<script>window.location.href = 'settings.php?action=system';</script>";
        exit;
        
    } catch (PDOException $e) {
        $pdo->rollBack();
        error_log("Error saving system settings: " . $e->getMessage());
        showMessage('error', 'حدث خطأ في حفظ الإعدادات: ');
    }
}

function handleEmailSettings($pdo, $data) {
    try {
        $pdo->beginTransaction();
        
        $settings = [
            'smtp_host' => $data['smtp_host'] ?? '',
            'smtp_port' => $data['smtp_port'] ?? '587',
            'smtp_username' => $data['smtp_username'] ?? '',
            'smtp_password' => $data['smtp_password'] ?? '',
            'smtp_encryption' => $data['smtp_encryption'] ?? 'tls',
            'email_from' => $data['email_from'] ?? '',
            'email_from_name' => $data['email_from_name'] ?? '',
            'enable_email_notifications' => isset($data['enable_email_notifications']) ? '1' : '0'
        ];
        
        foreach ($settings as $key => $value) {
            $stmt = $pdo->prepare("
                INSERT INTO system_settings (setting_key, setting_value, updated_by, updated_at) 
                VALUES (?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE 
                setting_value = VALUES(setting_value), 
                updated_by = VALUES(updated_by), 
                is_active = 1,
                updated_at = NOW()
            ");
            $stmt->execute([$key, $value, $_SESSION['user_id']]);
        }
        
        $pdo->commit();
        clearSystemSettingsCache();
        showMessage('success', 'تم حفظ إعدادات البريد الإلكتروني بنجاح');
        echo "<script>window.location.href = 'settings.php?action=email';</script>";
        exit;
        
    } catch (PDOException $e) {
        $pdo->rollBack();
        error_log("Error saving email settings: " . $e->getMessage());
        showMessage('error', 'حدث خطأ في حفظ الإعدادات: ');
    }
}

function handleBackupSettings($pdo, $data) {
    try {
        $pdo->beginTransaction();
        
        $settings = [
            'auto_backup' => isset($data['auto_backup']) ? '1' : '0',
            'backup_frequency' => $data['backup_frequency'] ?? 'daily',
            'backup_time' => $data['backup_time'] ?? '00:00',
            'backup_retention' => $data['backup_retention'] ?? '30',
            'backup_path' => $data['backup_path'] ?? '../backups/'
        ];
        
        foreach ($settings as $key => $value) {
            $stmt = $pdo->prepare("
                INSERT INTO system_settings (setting_key, setting_value, updated_by, updated_at) 
                VALUES (?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE 
                setting_value = VALUES(setting_value), 
                updated_by = VALUES(updated_by), 
                is_active = 1,
                updated_at = NOW()
            ");
            $stmt->execute([$key, $value, $_SESSION['user_id']]);
        }
        
        $pdo->commit();
        clearSystemSettingsCache();

        // إذا تم طلب نسخة احتياطية فورية — تُعرض رسالتها الخاصة ولا تُرمى استثناءات للخارج
        if (isset($data['create_backup_now']) && $data['create_backup_now'] == '1') {
            createDatabaseBackup($pdo);
            echo "<script>window.location.href = 'settings.php?action=backup';</script>";
            exit;
        }
        
        showMessage('success', 'تم حفظ إعدادات النسخ الاحتياطي بنجاح');
        echo "<script>window.location.href = 'settings.php?action=backup';</script>";
        exit;
        
    } catch (PDOException $e) {
        $pdo->rollBack();
        error_log("Error saving backup settings: " . $e->getMessage());
        showMessage('error', 'حدث خطأ في حفظ الإعدادات: ');
    }
}

/**
 * إنشاء نسخة احتياطية لقاعدة البيانات دون تخزينها كاملةً في الذاكرة.
 * يُستبعد جدول الجلسات (بيانات مؤقتة حساسة تمثل وحدها أكثر من 100MB) ويُكتب الملف تدريجياً.
 */
function createDatabaseBackup($pdo) {
    $filename = null;
    $handle = null;
    try {
        $backupDir = privateBackupDir();
        if (!is_dir($backupDir) && !@mkdir($backupDir, 0750, true)) {
            throw new RuntimeException('تعذّر إنشاء مجلد النسخ الاحتياطية');
        }
        $htaccess = $backupDir . '/.htaccess';
        if (!file_exists($htaccess)) {
            @file_put_contents($htaccess, "Require all denied\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n");
        }

        $filename = $backupDir . '/backup_' . date('Y-m-d_H-i-s') . '.sql';
        $handle = @fopen($filename, 'wb');
        if (!$handle) {
            throw new RuntimeException('تعذّر فتح ملف النسخة الاحتياطية للكتابة');
        }

        // اتصال منفصل غير مخزّن مؤقتاً (unbuffered) لقراءة الصفوف واحداً تلو الآخر
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
        $backupPdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE             => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE  => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES    => false,
            PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false,
        ]);

        fwrite($handle, "-- Backup created on " . date('Y-m-d H:i:s') . "\n\n");

        // الجداول الفعلية فقط (بدون المشاهدات) مع استبعاد البيانات المؤقتة
        $stmt = $backupPdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'");
        $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $stmt->closeCursor();
        $excluded = ['sessions'];

        foreach ($tables as $table) {
            if (in_array($table, $excluded, true)) {
                continue;
            }

            fwrite($handle, "-- Table: `$table`\nDROP TABLE IF EXISTS `$table`;\n");

            $stmt = $backupPdo->query("SHOW CREATE TABLE `$table`");
            $createTable = $stmt->fetch(PDO::FETCH_NUM);
            $stmt->closeCursor();
            fwrite($handle, ($createTable[1] ?? '') . ";\n\n");

            $stmt = $backupPdo->query("SELECT * FROM `$table`");
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $columns = array_keys($row);
                $values = [];
                foreach ($row as $value) {
                    $values[] = ($value === null) ? 'NULL' : $backupPdo->quote((string)$value);
                }
                fwrite($handle, "INSERT INTO `$table` (`" . implode('`, `', $columns) . "`) VALUES (" . implode(', ', $values) . ");\n");
            }
            $stmt->closeCursor();
            fwrite($handle, "\n\n");
        }

        fwrite($handle, "-- Backup completed on " . date('Y-m-d H:i:s') . "\n");
        fclose($handle);
        $handle = null;

        showMessage('success', 'تم إنشاء النسخة الاحتياطية بنجاح: ' . basename($filename));

    } catch (Throwable $e) {
        if ($handle !== null) {
            fclose($handle);
        }
        if ($filename !== null && is_file($filename)) {
            @unlink($filename);
        }
        error_log("Error creating backup: " . $e->getMessage());
        showMessage('error', 'حدث خطأ في إنشاء النسخة الاحتياطية: ' . $e->getMessage());
    }
}

/**
 * مجلد النسخ الاحتياطية داخل جذر التطبيق (ضمن open_basedir) ومحمي بعدم السماح بالوصول المباشر
 */
function privateBackupDir() {
    return APP_ROOT . '/private_backups';
}

/**
 * قائمة النسخ الاحتياطية من مصدرين:
 *  - المجلد الخاص (نسخ الواجهة اليدوية والتلقائية المحلية: .sql و .zip) — قابل للحذف من الواجهة
 *  - مجلد نسخ الكرون /backup/becenter/ (الساعة 2 صباحاً: .sql.gz) — للقراءة فقط
 */
function listDatabaseBackups() {
    $sources = [
        ['dir' => privateBackupDir(), 'pattern' => '/^[A-Za-z0-9_.\-]+\.(sql|zip)$/', 'local' => true, 'label' => 'محلي'],
        ['dir' => '/backup/becenter', 'pattern' => '/^mmc_db_\d{4}-\d{2}-\d{2}_\d{2}-\d{2}\.sql\.gz$/', 'local' => false, 'label' => 'تلقائي 2:00 ص'],
    ];
    $backups = [];
    foreach ($sources as $source) {
        // قد يكون المسار خارج open_basedir على الاستضافة — نتجاهله بصمت
        if (!@is_dir($source['dir'])) {
            continue;
        }
        $files = @scandir($source['dir']);
        if ($files === false) {
            continue;
        }
        foreach ($files as $file) {
            if (!preg_match($source['pattern'], $file)) {
                continue;
            }
            $path = rtrim($source['dir'], '/') . '/' . $file;
            if (!@is_file($path)) {
                continue;
            }
            $backups[] = [
                'name' => $file,
                'path' => $path,
                'ext' => pathinfo($file, PATHINFO_EXTENSION),
                'size' => (int)@filesize($path),
                'date' => date('Y-m-d H:i:s', @filemtime($path) ?: time()),
                'local' => $source['local'],
                'label' => $source['label'],
            ];
        }
    }
    usort($backups, function ($a, $b) {
        return strtotime($b['date']) - strtotime($a['date']);
    });
    return $backups;
}

function getDbSettingValue($pdo, $key, $default = '') {
    try {
        $stmt = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
        $stmt->execute([$key]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ? $result['setting_value'] : $default;
    } catch (Exception $e) {
        return $default;
    }
}

// تضمين الهيدر
include '../../includes/header.php';
?>

<div class="container-fluid" dir="rtl">
    <div class="row">
        <div class="dashboard-content mt-4">
            <div class="container-fluid">
                <?php displayFlashMessage(); ?>
                
                
                <!-- تبويبات الإعدادات -->
                <ul class="nav nav-tabs mb-4">
                    <li class="nav-item">
                        <a class="nav-link <?php echo $action == 'general' ? 'active' : ''; ?>" href="settings.php?action=general">
                            <i class="fas fa-building ms-2"></i>إعدادات عامة
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?php echo $action == 'financial' ? 'active' : ''; ?>" href="settings.php?action=financial">
                            <i class="fas fa-money-bill-wave ms-2"></i>الإعدادات المالية
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?php echo $action == 'system' ? 'active' : ''; ?>" href="settings.php?action=system">
                            <i class="fas fa-server ms-2"></i>إعدادات النظام
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?php echo $action == 'email' ? 'active' : ''; ?>" href="settings.php?action=email">
                            <i class="fas fa-envelope ms-2"></i>إعدادات البريد
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?php echo $action == 'backup' ? 'active' : ''; ?>" href="settings.php?action=backup">
                            <i class="fas fa-database ms-2"></i>النسخ الاحتياطي
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?php echo $action == 'telegram' ? 'active' : ''; ?>" href="settings.php?action=telegram">
                            <i class="fab fa-telegram ms-2"></i>بوت التليغرام
                        </a>
                    </li>
                </ul>
                
                <?php
                // عرض المحتوى حسب التبويب
                switch ($action) {
                    case 'general':
                        showGeneralSettingsForm($pdo);
                        break;
                    case 'financial':
                        showFinancialSettingsForm($pdo);
                        break;
                    case 'system':
                        showSystemSettingsForm($pdo);
                        break;
                    case 'email':
                        showEmailSettingsForm($pdo);
                        break;
                    case 'backup':
                        showBackupSettingsForm($pdo);
                        break;
                    case 'telegram':
                        showTelegramBotSettings($pdo);
                        break;
                    default:
                        showGeneralSettingsForm($pdo);
                        break;
                }
                ?>
            </div>
        </div>
    </div>
</div>



<?php
// =====================================================
// دوال العرض
// =====================================================

function showFinancialSettingsForm($pdo) {
    $types = getNumberingTypes();
    $year = date('Y');
    $rows = [];
    foreach ($types as $prefix => $meta) {
        $segment = getDbSettingValue($pdo, 'numbering_segment_' . $prefix, $year);
        $start   = getDbSettingValue($pdo, 'numbering_start_' . $prefix, '1');
        $pad     = getDbSettingValue($pdo, 'numbering_pad_' . $prefix, '6');
        $last = 0;
        try {
            $stmt = $pdo->prepare("SELECT last_number FROM invoice_number_sequence WHERE table_name = ? AND year = ? LIMIT 1");
            $stmt->execute([$prefix . '_' . $meta['table'], $year]);
            $last = (int)($stmt->fetchColumn() ?: 0);
        } catch (Throwable $e) {}
        $rows[] = [
            'prefix'  => $prefix,
            'label'   => $meta['label'],
            'segment' => $segment,
            'start'   => $start,
            'pad'     => $pad,
            'last'    => $last,
            'example' => $prefix . '-' . $segment . '-' . str_pad((string)max($last + 1, (int)$start), (int)$pad, '0', STR_PAD_LEFT),
        ];
    }
    ?>
    <div class="row">
        <div class="col-lg-12">
            <div class="card settings-card">
                <div class="card-body">
                    <form method="POST" action="settings.php?action=financial">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'] ?? '') ?>">
                        <div class="section-title"><i class="fas fa-hashtag ms-2"></i>إعدادات الترقيم</div>
                        <p class="text-muted small">
                            شكل الرقم: <strong>البادئة - لاحقة البادئة - التسلسل</strong>. البادئة ثابتة ولا تُغيَّر.
                            "<strong>لاحقة البادئة</strong>" كانت السنة افتراضياً ويمكن تغييرها (مثال: <code>001</code>)،
                            و"<strong>المتابعة من الرقم</strong>" تحدّد أول رقم يُصرف (مثال: <code>11765</code>).
                            لا يعود العدّاد إلى الخلف إذا كان قد تجاوز الرقم المحدد.
                        </p>

                        <div class="table-responsive">
                            <table class="table table-sm table-bordered align-middle">
                                <thead class="table-light">
                                    <tr>
                                        <th>النوع</th>
                                        <th>البادئة (ثابتة)</th>
                                        <th>لاحقة البادئة</th>
                                        <th>المتابعة من الرقم</th>
                                        <th>عدد الخانات</th>
                                        <th>الرقم القادم</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($rows as $r): ?>
                                    <tr>
                                        <td><?php echo htmlspecialchars($r['label']); ?></td>
                                        <td><span class="badge bg-secondary"><?php echo htmlspecialchars($r['prefix']); ?>-</span></td>
                                        <td>
                                            <input type="text" class="form-control form-control-sm" name="segment_<?php echo $r['prefix']; ?>"
                                                   value="<?php echo htmlspecialchars($r['segment']); ?>" placeholder="<?php echo $year; ?>">
                                        </td>
                                        <td>
                                            <input type="number" class="form-control form-control-sm" min="1" name="start_<?php echo $r['prefix']; ?>"
                                                   value="<?php echo htmlspecialchars($r['start']); ?>">
                                        </td>
                                        <td>
                                            <select class="form-select form-select-sm" name="pad_<?php echo $r['prefix']; ?>">
                                                <?php for ($p = 4; $p <= 8; $p++): ?>
                                                    <option value="<?php echo $p; ?>" <?php echo (int)$r['pad'] === $p ? 'selected' : ''; ?>><?php echo $p; ?></option>
                                                <?php endfor; ?>
                                            </select>
                                        </td>
                                        <td><code><?php echo htmlspecialchars($r['example']); ?></code></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>

                        <div class="mt-3">
                            <button type="submit" class="btn btn-primary-custom"><i class="fas fa-save me-1"></i> حفظ الإعدادات المالية</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <?php
}

function showGeneralSettingsForm($pdo) {
    $decPlaces = getDbSettingValue($pdo, 'decimal_places', '2');
    $settings = [
        'system_name_ar' => getDbSettingValue($pdo, 'system_name_ar', ''),
        'clinic_name' => getDbSettingValue($pdo, 'clinic_name', 'Be Center'),
        'clinic_name_ar' => getDbSettingValue($pdo, 'clinic_name_ar', 'مركز بي للتجميل و طب الاسنان'),
        'clinic_address' => getDbSettingValue($pdo, 'clinic_address', ''),
        'clinic_phone' => getDbSettingValue($pdo, 'clinic_phone', ''),
        'clinic_email' => getDbSettingValue($pdo, 'clinic_email', ''),
        'working_hours' => getDbSettingValue($pdo, 'working_hours', '09:00 - 17:00'),
        'working_days' => getDbSettingValue($pdo, 'working_days', 'السبت - الخميس'),
        'week_start_day' => getDbSettingValue($pdo, 'week_start_day', 'Saturday'),
        'currency' => getDbSettingValue($pdo, 'currency', getDefaultCurrency($pdo)['currency_code'] ?? 'USD'),
        'currency_symbol' => getDbSettingValue($pdo, 'currency_symbol', '$'),
        'decimal_places' => $decPlaces,
        'date_format' => getDbSettingValue($pdo, 'date_format', 'Y-m-d'),
        'time_format' => getDbSettingValue($pdo, 'time_format', 'H:i'),
        'language' => getDbSettingValue($pdo, 'language', 'ar'),
        'timezone' => getDbSettingValue($pdo, 'timezone', 'Asia/Damascus')
    ];
    $currencies = getCurrencies($pdo);
    ?>
    
    <div class="row">
        <div class="col-lg-8">
            <div class="card settings-card">
                <div class="card-body">
                    <form method="POST" action="settings.php?action=general">
                        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?? '' ?>">
                        <div class="section-title"><i class="fas fa-building ms-2"></i>معلومات العيادة</div>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">اسم العيادة (English)</label>
                                <input type="text" class="form-control" name="clinic_name" value="<?php echo htmlspecialchars($settings['clinic_name']); ?>">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">اسم العيادة (عربي)</label>
                                <input type="text" class="form-control" name="clinic_name_ar" value="<?php echo htmlspecialchars($settings['clinic_name_ar']); ?>">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">اسم النظام (عربي) <small class="text-muted">يظهر في رأس الصفحة</small></label>
                                <input type="text" class="form-control" name="system_name_ar" value="<?php echo htmlspecialchars(getDbSettingValue($pdo, 'system_name_ar', '')); ?>">
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-12 mb-3">
                                <label class="form-label">العنوان</label>
                                <textarea class="form-control" name="clinic_address" rows="2"><?php echo htmlspecialchars($settings['clinic_address']); ?></textarea>
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">رقم الهاتف</label>
                                <input type="text" class="form-control" name="clinic_phone" value="<?php echo htmlspecialchars($settings['clinic_phone']); ?>">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">البريد الإلكتروني</label>
                                <input type="email" class="form-control" name="clinic_email" value="<?php echo htmlspecialchars($settings['clinic_email']); ?>">
                            </div>
                        </div>
                        
                        <div class="section-title mt-4"><i class="fas fa-clock ms-2"></i>مواعيد العمل</div>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">ساعات العمل</label>
                                <input type="text" class="form-control" name="working_hours" value="<?php echo htmlspecialchars($settings['working_hours']); ?>" placeholder="09:00 - 17:00">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">أيام العمل</label>
                                <input type="text" class="form-control" name="working_days" value="<?php echo htmlspecialchars($settings['working_days']); ?>" placeholder="السبت - الخميس">
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">بداية الأسبوع</label>
                                <select class="form-select" name="week_start_day">
                                    <?php foreach (getArabicDays() as $enDay => $arDay): ?>
                                        <option value="<?php echo $enDay; ?>" <?php echo $settings['week_start_day'] === $enDay ? 'selected' : ''; ?>><?php echo htmlspecialchars($arDay); ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <small class="text-muted">تُستخدم في فلترة المواعيد والزيارات أسبوعياً</small>
                            </div>
                        </div>
                        
                        <div class="section-title mt-4"><i class="fas fa-globe ms-2"></i>إعدادات العرض</div>
                        
                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <label class="form-label">العملة</label>
                                <select class="form-select" name="currency">
                                    <?php foreach ($currencies as $cur): ?>
                                        <option value="<?php echo $cur['currency_code']; ?>" <?php echo $settings['currency'] == $cur['currency_code'] ? 'selected' : ''; ?>><?php echo $cur['currency_name_ar'] . ' (' . $cur['currency_code'] . ')'; ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">رمز العملة</label>
                                <input type="text" class="form-control" name="currency_symbol" value="<?php echo htmlspecialchars($settings['currency_symbol']); ?>" placeholder="ر.س">
                            </div>
                            <div class="col-md-4 mb-3">
                                <label class="form-label">اللغة</label>
                                <select class="form-select" name="language">
                                    <option value="ar" <?php echo $settings['language'] == 'ar' ? 'selected' : ''; ?>>العربية</option>
                                    <option value="en" <?php echo $settings['language'] == 'en' ? 'selected' : ''; ?>>English</option>
                                </select>
                            </div>
                        </div>

                        <div class="alert alert-warning py-2 small mt-2">
                            <i class="fas fa-lightbulb ms-1"></i>
                            <strong>توصية للقرار لاحقًا (غير مُنفَّذة الآن):</strong>
                            <ol class="mb-0 mt-1">
                                <li>تثبيت <strong>USD</strong> رسميًا كعملة أساسية للتقارير.</li>
                                <li>إلزام <code>base_currency = 'USD'</code> في كل أسعار الصرف.</li>
                                <li>اشتقاق <code>amount_in_usd</code> على الخادم من السعر المعتمد بدل الثقة بالإدخال اليدوي.</li>
                                <li>جعل <code>oeCurrencyRate()</code> يقرأ من <code>exchange_rates</code> بسعر اعتماد لكل يوم (<code>effective_date</code>) يُستخدم عند الإدخال فقط، لا للتعديل بأثر رجعي.</li>
                            </ol>
                            <div class="mt-1 text-muted">
                                أُصلح الخطأ العاجل فقط: كانت الدالة تقرأ <code>currencies.rate_to_base</code> غير الموجود فتُرجع 1.0 دائمًا؛
                                أصبحت تقرأ آخر سعر نشط من <code>exchange_rates</code> باتجاه «1 دولار = X وحدة»، ويُقسم عليه المبلغ
                                (كما في <code>receivables/add.php</code>) — لا ضرب. لم يُمسّ <code>receivables/add.php</code>
                                ولا السعر المعكوس القديم <code>SYP→USD</code> (معطّل).
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-4 mb-3">
                                <label class="form-label">عدد الخانات العشرية</label>
                                <select class="form-select" name="decimal_places">
                                    <?php for ($d = 0; $d <= 6; $d++): ?>
                                        <option value="<?php echo $d; ?>" <?php echo $settings['decimal_places'] == $d ? 'selected' : ''; ?>><?php echo $d; ?> <?php echo $d == 0 ? '(دون فواصل)' : ($d == 2 ? '(مثال: 15.76)' : ''); ?></option>
                                    <?php endfor; ?>
                                </select>
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">تنسيق التاريخ</label>
                                <select class="form-select" name="date_format">
                                    <option value="Y-m-d" <?php echo $settings['date_format'] == 'Y-m-d' ? 'selected' : ''; ?>>YYYY-MM-DD</option>
                                    <option value="d-m-Y" <?php echo $settings['date_format'] == 'd-m-Y' ? 'selected' : ''; ?>>DD-MM-YYYY</option>
                                    <option value="m-d-Y" <?php echo $settings['date_format'] == 'm-d-Y' ? 'selected' : ''; ?>>MM-DD-YYYY</option>
                                </select>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">تنسيق الوقت</label>
                                <select class="form-select" name="time_format">
                                    <option value="H:i" <?php echo $settings['time_format'] == 'H:i' ? 'selected' : ''; ?>>24 ساعة (14:30)</option>
                                    <option value="h:i A" <?php echo $settings['time_format'] == 'h:i A' ? 'selected' : ''; ?>>12 ساعة (02:30 PM)</option>
                                </select>
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-12 mb-3">
                                <label class="form-label">المنطقة الزمنية</label>
                                <select class="form-select" name="timezone">
                                    <option value="Asia/Damascus" <?php echo $settings['timezone'] == 'Asia/Damascus' ? 'selected' : ''; ?>>دمشق (GMT+3)</option>
                                    <option value="Asia/Riyadh" <?php echo $settings['timezone'] == 'Asia/Riyadh' ? 'selected' : ''; ?>>الرياض (GMT+3)</option>
                                    <option value="Asia/Dubai" <?php echo $settings['timezone'] == 'Asia/Dubai' ? 'selected' : ''; ?>>دبي (GMT+4)</option>
                                    <option value="Asia/Amman" <?php echo $settings['timezone'] == 'Asia/Amman' ? 'selected' : ''; ?>>عمان (GMT+3)</option>
                                    <option value="Asia/Cairo" <?php echo $settings['timezone'] == 'Asia/Cairo' ? 'selected' : ''; ?>>القاهرة (GMT+2)</option>
                                </select>
                            </div>
                        </div>
                        
                        <hr class="my-4">
                        
                        <div class="d-flex justify-content-end gap-2">
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-save ms-2"></i>حفظ الإعدادات
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        
        <div class="col-lg-4">
            <div class="card settings-card">
                <div class="card-body">
                    <div class="section-title"><i class="fas fa-info-circle ms-2"></i>معلومات</div>
                    <p>هذه الإعدادات تؤثر على طريقة عرض المعلومات في النظام.</p>
                    <hr>
                    <div class="text-center">
                        <i class="fas fa-building fa-3x text-muted mb-3"></i>
                        <h5><?php echo htmlspecialchars($settings['clinic_name_ar']); ?></h5>
                        <p class="text-muted small"><?php echo htmlspecialchars($settings['clinic_address']); ?></p>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php
}

function showSystemSettingsForm($pdo) {
    $settings = [
        'system_name' => getDbSettingValue($pdo, 'system_name', 'Be Center'),
        'system_version' => getDbSettingValue($pdo, 'system_version', '1.0.0'),
        'maintenance_mode' => getDbSettingValue($pdo, 'maintenance_mode', '0'),
        'maintenance_message' => getDbSettingValue($pdo, 'maintenance_message', 'النظام تحت الصيانة، يرجى المحاولة لاحقاً'),
        'debug_mode' => getDbSettingValue($pdo, 'debug_mode', '0'),
        'session_timeout' => getDbSettingValue($pdo, 'session_timeout', '60'),
        'max_login_attempts' => getDbSettingValue($pdo, 'max_login_attempts', '5'),
        'password_expiry_days' => getDbSettingValue($pdo, 'password_expiry_days', '90'),
        'enable_audit_log' => getDbSettingValue($pdo, 'enable_audit_log', '1'),
        'log_retention_days' => getDbSettingValue($pdo, 'log_retention_days', '30'),
        'ai_widget_enabled' => getDbSettingValue($pdo, 'ai_widget_enabled', '0')
    ];
    ?>
    
    <div class="row">
        <div class="col-lg-8">
            <div class="card settings-card">
                <div class="card-body">
                    <form method="POST" action="settings.php?action=system">
                        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?? '' ?>">
                        <div class="section-title"><i class="fas fa-server ms-2"></i>معلومات النظام</div>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">اسم النظام</label>
                                <input type="text" class="form-control" name="system_name" value="<?php echo htmlspecialchars($settings['system_name']); ?>">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">إصدار النظام</label>
                                <input type="text" class="form-control" name="system_version" value="<?php echo htmlspecialchars($settings['system_version']); ?>">
                            </div>
                        </div>
                        
                        <div class="section-title mt-4"><i class="fas fa-wrench ms-2"></i>إعدادات الصيانة</div>
                        
                        <div class="mb-3">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="maintenance_mode" id="maintenance_mode" value="1" <?php echo $settings['maintenance_mode'] == '1' ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="maintenance_mode">وضع الصيانة</label>
                            </div>
                            <small class="text-muted">عند التفعيل، سيتم عرض رسالة الصيانة للمستخدمين العاديين</small>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">رسالة الصيانة</label>
                            <textarea class="form-control" name="maintenance_message" rows="3"><?php echo htmlspecialchars($settings['maintenance_message']); ?></textarea>
                        </div>
                        
                        <div class="mb-3">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="debug_mode" id="debug_mode" value="1" <?php echo $settings['debug_mode'] == '1' ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="debug_mode">وضع التصحيح (Debug Mode)</label>
                            </div>
                            <small class="text-muted text-danger">تحذير: تفعيل هذا الخيار يعرض معلومات حساسة، استخدم فقط للتطوير</small>
                        </div>
                        
                        <div class="section-title mt-4"><i class="fas fa-shield-alt ms-2"></i>إعدادات الأمان</div>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">مدة الجلسة (دقائق)</label>
                                <input type="number" class="form-control" name="session_timeout" value="<?php echo $settings['session_timeout']; ?>" min="5" max="480">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">عدد محاولات تسجيل الدخول المسموحة</label>
                                <input type="number" class="form-control" name="max_login_attempts" value="<?php echo $settings['max_login_attempts']; ?>" min="1" max="20">
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">انتهاء صلاحية كلمة المرور (أيام)</label>
                                <input type="number" class="form-control" name="password_expiry_days" value="<?php echo $settings['password_expiry_days']; ?>" min="0" max="365">
                                <small class="text-muted">0 = لا تنتهي</small>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">الاحتفاظ بسجلات التدقيق (أيام)</label>
                                <input type="number" class="form-control" name="log_retention_days" value="<?php echo $settings['log_retention_days']; ?>" min="1" max="365">
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="enable_audit_log" id="enable_audit_log" value="1" <?php echo $settings['enable_audit_log'] == '1' ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="enable_audit_log">تفعيل سجلات التدقيق</label>
                            </div>
                            <small class="text-muted">تسجيل جميع العمليات التي يقوم بها المستخدمون</small>
                        </div>

                        <div class="section-title mt-4"><i class="fas fa-robot ms-2"></i>المساعد الذكي</div>

                        <div class="mb-3">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="ai_widget_enabled" id="ai_widget_enabled" value="1" <?php echo $settings['ai_widget_enabled'] == '1' ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="ai_widget_enabled">إظهار المساعد الذكي (الزر العائم للمحادثة)</label>
                            </div>
                            <small class="text-muted">عند التفعيل يظهر زر المحادثة الذكية في زاوية الشاشة لجميع الصفحات</small>
                        </div>
                        
                        <hr class="my-4">
                        
                        <div class="d-flex justify-content-end gap-2">
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-save ms-2"></i>حفظ الإعدادات
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        
        <div class="col-lg-4">
            <div class="card settings-card">
                <div class="card-body">
                    <div class="section-title"><i class="fas fa-info-circle ms-2"></i>معلومات النظام</div>
                    <p><strong>PHP Version:</strong> <?php echo phpversion(); ?></p>
                    <p><strong>Database:</strong> MySQL</p>
                    <p><strong>Session Save Path:</strong> <?php echo session_save_path() ?: 'default'; ?></p>
                    <hr>
                    <div class="alert alert-warning">
                        <i class="fas fa-exclamation-triangle me-2"></i>
                        <strong>تحذير:</strong> تغيير إعدادات الأمان قد يؤثر على أداء النظام.
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php
}

function showEmailSettingsForm($pdo) {
    $settings = [
        'smtp_host' => getDbSettingValue($pdo, 'smtp_host', ''),
        'smtp_port' => getDbSettingValue($pdo, 'smtp_port', '587'),
        'smtp_username' => getDbSettingValue($pdo, 'smtp_username', ''),
        'smtp_password' => getDbSettingValue($pdo, 'smtp_password', ''),
        'smtp_encryption' => getDbSettingValue($pdo, 'smtp_encryption', 'tls'),
        'email_from' => getDbSettingValue($pdo, 'email_from', ''),
        'email_from_name' => getDbSettingValue($pdo, 'email_from_name', ''),
        'enable_email_notifications' => getDbSettingValue($pdo, 'enable_email_notifications', '1')
    ];
    ?>
    
    <div class="row">
        <div class="col-lg-8">
            <div class="card settings-card">
                <div class="card-body">
                    <form method="POST" action="settings.php?action=email">
                        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?? '' ?>">
                        <div class="section-title"><i class="fas fa-envelope ms-2"></i>إعدادات SMTP</div>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">خادم SMTP</label>
                                <input type="text" class="form-control" name="smtp_host" value="<?php echo htmlspecialchars($settings['smtp_host']); ?>" placeholder="smtp.gmail.com">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">المنفذ</label>
                                <input type="number" class="form-control" name="smtp_port" value="<?php echo $settings['smtp_port']; ?>">
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">اسم المستخدم</label>
                                <input type="text" class="form-control" name="smtp_username" value="<?php echo htmlspecialchars($settings['smtp_username']); ?>">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">كلمة المرور</label>
                                <input type="password" class="form-control" name="smtp_password" value="<?php echo htmlspecialchars($settings['smtp_password']); ?>">
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">نوع التشفير</label>
                                <select class="form-select" name="smtp_encryption">
                                    <option value="tls" <?php echo $settings['smtp_encryption'] == 'tls' ? 'selected' : ''; ?>>TLS</option>
                                    <option value="ssl" <?php echo $settings['smtp_encryption'] == 'ssl' ? 'selected' : ''; ?>>SSL</option>
                                    <option value="none" <?php echo $settings['smtp_encryption'] == 'none' ? 'selected' : ''; ?>>بدون تشفير</option>
                                </select>
                            </div>
                        </div>
                        
                        <div class="section-title mt-4"><i class="fas fa-paper-plane ms-2"></i>إعدادات البريد الصادر</div>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">البريد الإلكتروني للمرسل</label>
                                <input type="email" class="form-control" name="email_from" value="<?php echo htmlspecialchars($settings['email_from']); ?>" placeholder="noreply@example.com">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">اسم المرسل</label>
                                <input type="text" class="form-control" name="email_from_name" value="<?php echo htmlspecialchars($settings['email_from_name']); ?>" placeholder="Be Center">
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="enable_email_notifications" id="enable_email_notifications" value="1" <?php echo $settings['enable_email_notifications'] == '1' ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="enable_email_notifications">تفعيل الإشعارات البريدية</label>
                            </div>
                            <small class="text-muted">إرسال إشعارات عبر البريد الإلكتروني للمستخدمين</small>
                        </div>
                        
                        <hr class="my-4">
                        
                        <div class="d-flex justify-content-end gap-2">
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-save ms-2"></i>حفظ الإعدادات
                            </button>
                            <button type="button" class="btn btn-secondary" id="testEmailBtn">
                                <i class="fas fa-paper-plane ms-2"></i>اختبار الإعدادات
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        
        <div class="col-lg-4">
            <div class="card settings-card">
                <div class="card-body">
                    <div class="section-title"><i class="fas fa-info-circle ms-2"></i>معلومات</div>
                    <p>قم بإعداد خادم البريد الإلكتروني لإرسال الإشعارات والتقارير.</p>
                    <hr>
                    <div class="alert alert-info">
                        <i class="fas fa-lightbulb me-2"></i>
                        <strong>نصيحة:</strong> استخدم SMTP من Gmail أو خدمات البريد الإلكتروني الأخرى.
                    </div>
                </div>
            </div>
        </div>
    </div>
    
    <script>
    $('#testEmailBtn').click(function() {
        var smtpHost = $('input[name="smtp_host"]').val();
        var smtpPort = $('input[name="smtp_port"]').val();
        var emailFrom = $('input[name="email_from"]').val();
        
        if (!smtpHost || !emailFrom) {
            alert('يرجى إدخال خادم SMTP والبريد الإلكتروني للمرسل أولاً');
            return;
        }
        
        var testEmail = prompt('أدخل البريد الإلكتروني لاختبار الإرسال:', '<?php echo $_SESSION['email'] ?? ""; ?>');
        
        if (testEmail) {
            $.ajax({
                url: 'test_email.php',
                method: 'POST',
                data: {
                    smtp_host: smtpHost,
                    smtp_port: smtpPort,
                    smtp_username: $('input[name="smtp_username"]').val(),
                    smtp_password: $('input[name="smtp_password"]').val(),
                    smtp_encryption: $('select[name="smtp_encryption"]').val(),
                    email_from: emailFrom,
                    email_from_name: $('input[name="email_from_name"]').val(),
                    test_email: testEmail
                },
                dataType: 'json',
                success: function(response) {
                    if (response.success) {
                        alert('تم إرسال البريد الاختباري بنجاح!');
                    } else {
                        alert('فشل إرسال البريد: ' + (response.message || 'خطأ غير معروف'));
                    }
                },
                error: function() {
                    alert('حدث خطأ في الاتصال بالخادم');
                }
            });
        }
    });
    </script>
    <?php
}

function showBackupSettingsForm($pdo) {
    $settings = [
        'auto_backup' => getDbSettingValue($pdo, 'auto_backup', '0'),
        'backup_frequency' => getDbSettingValue($pdo, 'backup_frequency', 'daily'),
        'backup_time' => getDbSettingValue($pdo, 'backup_time', '00:00'),
        'backup_retention' => getDbSettingValue($pdo, 'backup_retention', '30'),
        'backup_path' => getDbSettingValue($pdo, 'backup_path', '../backups/')
    ];
    
    $backups = listDatabaseBackups();
    ?>
    
    <div class="row">
        <div class="col-lg-8">
            <div class="card settings-card mb-4">
                <div class="card-body">
                    <form method="POST" action="settings.php?action=backup">
                        <input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?? '' ?>">
                        <div class="section-title"><i class="fas fa-database ms-2"></i>إعدادات النسخ الاحتياطي</div>
                        
                        <div class="mb-3">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="auto_backup" id="auto_backup" value="1" <?php echo $settings['auto_backup'] == '1' ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="auto_backup">تفعيل النسخ الاحتياطي التلقائي</label>
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">تكرار النسخ الاحتياطي</label>
                                <select class="form-select" name="backup_frequency">
                                    <option value="daily" <?php echo $settings['backup_frequency'] == 'daily' ? 'selected' : ''; ?>>يومي</option>
                                    <option value="weekly" <?php echo $settings['backup_frequency'] == 'weekly' ? 'selected' : ''; ?>>أسبوعي</option>
                                    <option value="monthly" <?php echo $settings['backup_frequency'] == 'monthly' ? 'selected' : ''; ?>>شهري</option>
                                </select>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">وقت النسخ الاحتياطي</label>
                                <input type="time" class="form-control" name="backup_time" value="<?php echo $settings['backup_time']; ?>">
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">الاحتفاظ بالنسخ (أيام)</label>
                                <input type="number" class="form-control" name="backup_retention" value="<?php echo $settings['backup_retention']; ?>" min="1" max="365">
                                <small class="text-muted">سيتم حذف النسخ الأقدم من هذا العدد</small>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">مسار حفظ النسخ</label>
                                <input type="text" class="form-control" name="backup_path" value="<?php echo htmlspecialchars($settings['backup_path']); ?>">
                            </div>
                        </div>
                        
                        <hr class="my-4">
                        
                        <div class="d-flex justify-content-end gap-2">
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-save ms-2"></i>حفظ الإعدادات
                            </button>
                            <button type="submit" name="create_backup_now" value="1" class="btn btn-success">
                                <i class="fas fa-database ms-2"></i>إنشاء نسخة احتياطية الآن
                            </button>
                        </div>
                    </form>
                </div>
            </div>
            
            <?php if (!empty($backups)): ?>
            <div class="card settings-card">
                <div class="card-body">
                    <div class="section-title"><i class="fas fa-history ms-2"></i>النسخ الاحتياطية السابقة</div>
                    <div class="table-responsive">
                        <table class="table table-hover">
                            <thead>
                                <tr>
                                    <th>اسم الملف</th>
                                    <th>الحجم</th>
                                    <th>تاريخ الإنشاء</th>
                                    <th>الإجراءات</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($backups as $backup): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($backup['name']); ?> <small class="text-muted">(<?php echo htmlspecialchars($backup['label']); ?>)</small></td>
                                    <td><?php echo round($backup['size'] / 1024, 2); ?> KB</td>
                                    <td><?php echo $backup['date']; ?></td>
                                    <td>
                                        <a href="settings.php?action=download_backup&file=<?php echo urlencode($backup['name']); ?>" class="btn btn-sm btn-info" download>
                                            <i class="fas fa-download"></i>
                                        </a>
                                        <?php if ($backup['local']): ?>
                                        <button onclick="deleteBackup('<?php echo $backup['name']; ?>')" class="btn btn-sm btn-danger">
                                            <i class="fas fa-trash"></i>
                                        </button>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>
        
        <div class="col-lg-4">
            <div class="card settings-card">
                <div class="card-body">
                    <div class="section-title"><i class="fas fa-info-circle ms-2"></i>معلومات</div>
                    <p>النسخ الاحتياطي المنتظم يحمي بياناتك من الفقدان.</p>
                    <hr>
                    <div class="alert alert-warning">
                        <i class="fas fa-exclamation-triangle me-2"></i>
                        <strong>تنبيه:</strong> تأكد من وجود مساحة كافية على الخادم لحفظ النسخ الاحتياطية.
                    </div>
                    <div class="alert alert-info">
                        <i class="fas fa-lightbulb me-2"></i>
                        <strong>نصيحة:</strong> قم بتحميل النسخ الاحتياطية وحفظها في مكان آمن خارج الخادم.
                    </div>
                </div>
            </div>
        </div>
    </div>
    
    <script>
    function deleteBackup(filename) {
        if (confirm('هل أنت متأكد من حذف النسخة الاحتياطية "' + filename + '"؟')) {
            $.ajax({
                url: 'settings.php?action=delete_backup',
                method: 'POST',
                data: { filename: filename },
                dataType: 'json',
                success: function(response) {
                    if (response.success) {
                        location.reload();
                    } else {
                        alert('فشل حذف الملف: ' + (response.message || 'خطأ غير معروف'));
                    }
                },
                error: function() {
                    alert('حدث خطأ في الاتصال بالخادم');
                }
            });
        }
    }
    </script>
    <?php
}

function showTelegramBotSettings($pdo) {
    $pidFile = dirname(__DIR__) . '/ai_reminder/polling_bot.pid';
    $botRunning = false;
    $botPid = null;
    
    // Handle start/stop actions via GET
    $isWin = stripos(PHP_OS, 'WIN') === 0;
    $botAction = $_GET['bot_action'] ?? '';
    if ($botAction === 'start') {
        if ($isWin) {
            $phpPath = PHP_BINARY;
            $botScript = realpath(dirname(__DIR__) . '/ai_reminder/polling_bot.php');
            $vbsScript = dirname(__DIR__) . '/ai_reminder/run_bot_bg.vbs';
            if (file_exists($botScript) && file_exists($vbsScript)) {
                @unlink($pidFile);
                exec("cscript //nologo \"{$vbsScript}\" \"{$phpPath}\" \"{$botScript}\" 2>nul");
                sleep(2);
                showMessage('success', '✅ تم تشغيل بوت التليغرام بنجاح');
            } else {
                showMessage('error', '❌ ملفات البوت غير موجودة');
            }
        } else {
            showMessage('info', 'ℹ️ السيرفر يعمل بنظام Webhook — لا يحتاج تشغيل يدوي');
        }
        echo "<script>window.location.href = 'settings.php?action=telegram';</script>";
        exit;
    }
    if ($botAction === 'stop') {
        if ($isWin) {
            if (file_exists($pidFile)) {
                $pidVal = trim(file_get_contents($pidFile));
                if ($pidVal) {
                    exec("taskkill /F /PID {$pidVal} 2>nul");
                    sleep(2);
                    if (file_exists($pidFile)) @unlink($pidFile);
                    showMessage('success', '✅ تم إيقاف بوت التليغرام بنجاح');
                }
            } else {
                showMessage('error', '⚠️ البوت غير قيد التشغيل');
            }
        } else {
            showMessage('info', 'ℹ️ البوت يعمل عبر Webhook — لا يحتاج إيقاف');
        }
        echo "<script>window.location.href = 'settings.php?action=telegram';</script>";
        exit;
    }
    
    // Check bot status (Windows polling only)
    if ($isWin && file_exists($pidFile)) {
        $pidVal = trim(file_get_contents($pidFile));
        if ($pidVal) {
            $output = [];
            exec("tasklist /fi \"PID eq {$pidVal}\" /fo csv 2>nul", $output);
            $botRunning = count($output) > 1 && strpos(implode(' ', $output), 'No tasks') === false;
            $botPid = $botRunning ? $pidVal : null;
            if (!$botRunning) {
                @unlink($pidFile);
            }
        }
    }
    // On Linux, check the polling daemon (cron + flock)
    if (!$isWin && !$botRunning) {
        $pidVal = file_exists($pidFile) ? trim((string)file_get_contents($pidFile)) : '';
        if ($pidVal !== '') {
            $alive = 0;
            @exec('kill -0 ' . (int)$pidVal . ' 2>/dev/null', $o, $alive);
            $botRunning = ($alive === 0);
            $botPid = $botRunning ? $pidVal : null;
        }
    }
    ?>
    <div class="row">
        <div class="col-lg-8">
            <div class="card settings-card">
                <div class="card-body">
                    <div class="section-title"><i class="fab fa-telegram ms-2"></i>بوت التليغرام</div>
                    <p class="text-muted">تحكم في تشغيل وإيقاف بوت التليغرام الخاص بالنظام.</p>
                    
                    <div class="row mb-4">
                        <div class="col-md-6">
                            <div class="card border-<?php echo $botRunning ? 'success' : 'danger'; ?>">
                                <div class="card-body text-center py-4">
                                    <i class="fab fa-telegram fa-4x mb-3 text-<?php echo $botRunning ? 'success' : 'secondary'; ?>"></i>
                                    <h4 class="mb-1"><?php echo $botRunning ? '🟢 البوت شغال' : '🔴 البوت متوقف'; ?></h4>
                                    <?php if ($botRunning && $botPid): ?>
                                    <p class="text-muted small mb-0">PID: <?php echo $botPid; ?></p>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="d-flex flex-column gap-3 h-100 justify-content-center">
                                <a href="settings.php?action=telegram&bot_action=start" class="btn btn-success btn-lg <?php echo $botRunning ? 'disabled' : ''; ?>">
                                    <i class="fas fa-play ms-2"></i> تشغيل البوت
                                </a>
                                <a href="settings.php?action=telegram&bot_action=stop" class="btn btn-danger btn-lg <?php echo !$botRunning ? 'disabled' : ''; ?>">
                                    <i class="fas fa-stop ms-2"></i> إيقاف البوت
                                </a>
                            </div>
                        </div>
                    </div>
                    
                    <div class="alert alert-info">
                        <i class="fas fa-info-circle ms-2"></i>
                        <strong>بوت التليغرام</strong> يتيح للمرضى والأطباء والموظفين التفاعل مع النظام عبر التليغرام.
                        <br>يمكنهم حجز مواعيد، استعراض الفواتير، ومعرفة ساعات العمل.
                        <?php if (!$isWin && $botRunning): ?>
                        <br><i class="fas fa-globe ms-1"></i> يعمل عبر Polling (كرون كل دقيقة) — لا يحتاج نطاقًا عامًا.
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-lg-4">
            <div class="card settings-card">
                <div class="card-body">
                    <div class="section-title"><i class="fas fa-info-circle ms-2"></i>معلومات</div>
                    <p>تأكد من إضافة <code>TELEGRAM_BOT_TOKEN</code> في ملف <code>.env</code> قبل تشغيل البوت.</p>
                    <hr>
                    <div class="small text-muted">
                        <p><strong>ملفات البوت:</strong></p>
                        <ul class="mb-0">
                            <li><code>polling_bot.php</code> - المشغل</li>
                            <li><code>bot_functions.php</code> - الوظائف</li>
                            <li><code>telegram_api.php</code> - API</li>
                            <li><code>booking.php</code> - الحجز</li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php
}

include '../../includes/footer.php';
?>