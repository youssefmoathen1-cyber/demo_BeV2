<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/whatsapp_notifier.php';
require_once __DIR__ . '/telegram_api.php';

// --- Database Backup Handler ---
// يدعم: create / download / list + دعم Cron برمز سري + تجاوز إعادة التوجيه عند وجود مفتاح
$backupSecret = 'becenter_cron_2026';
$isCron = isset($_GET['backup_key']) && hash_equals($backupSecret, (string)$_GET['backup_key']);
$isUser = isset($_SESSION['user_id']);

// تعريف مسار النسخ الاحتياطية
if (!defined('AI_BACKUP_DIR')) {
    define('AI_BACKUP_DIR', defined('APP_ROOT') ? APP_ROOT . '/backups' : dirname(__DIR__, 2) . '/backups');
}
if (!is_dir(AI_BACKUP_DIR)) {
    @mkdir(AI_BACKUP_DIR, 0755, true);
}

// دالة مساعدة لتنظيف أسماء الملفات
function ai_sanitize_backup_file($name) {
    $name = basename((string)$name);
    if ($name === '' || $name === '.' || $name === '..') {
        return false;
    }
    // السماح فقط بـ .sql و .zip
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if (!in_array($ext, ['sql', 'zip'], true)) {
        return false;
    }
    if (preg_match('/^[A-Za-z0-9._-]+$/', $name) !== 1) {
        return false;
    }
    return $name;
}

// دالة العثور على mysqldump
function ai_find_mysqldump() {
    $cands = [
        '/www/server/mysql/bin/mysqldump',
        '/usr/bin/mysqldump',
        '/usr/local/mysql/bin/mysqldump',
        '/usr/local/bin/mysqldump',
        '/usr/bin/mariadb-dump'
    ];
    foreach ($cands as $c) {
        if (is_executable($c)) {
            return $c;
        }
    }
    // shell_exec قد يكون معطّلاً في بيئة الاستضافة — نتجاوزه بأمان
    if (function_exists('shell_exec')) {
        $found = trim((string)@shell_exec('command -v mysqldump 2>/dev/null'));
        if ($found !== '') return $found;
        $found = trim((string)@shell_exec('command -v mariadb-dump 2>/dev/null'));
        if ($found !== '') return $found;
    }
    return 'mysqldump';
}

// 1) تحميل ملف نسخة احتياطية
if (isset($_GET['download']) && $_GET['download'] === 'backup') {
    if (!$isUser && !$isCron) {
        http_response_code(403);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><title>غير مصرح</title></head><body style="font-family:Arial; text-align:center; padding:40px;"><h3>⚠️ يجب تسجيل الدخول أو استخدام مفتاح Cron</h3><p><a href="' . htmlspecialchars(BASE_URL ?? '/') . '/auth/login.php">تسجيل الدخول</a></p></body></html>';
        exit;
    }
    $fname = isset($_GET['file']) ? ai_sanitize_backup_file($_GET['file']) : false;
    if (!$fname) {
        http_response_code(400);
        exit('اسم ملف غير صالح');
    }
    $fpath = AI_BACKUP_DIR . '/' . $fname;
    if (!file_exists($fpath) || !is_readable($fpath)) {
        http_response_code(404);
        exit('الملف غير موجود');
    }
    $size = filesize($fpath);
    header('Content-Description: File Transfer');
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $fname . '"');
    header('Content-Transfer-Encoding: binary');
    header('Expires: 0');
    header('Cache-Control: must-revalidate, post-check=0, pre-check=0');
    header('Pragma: public');
    header('Content-Length: ' . $size);
    while (ob_get_level()) ob_end_clean();
    readfile($fpath);
    exit;
}

// 2) إنشاء نسخة احتياطية
if (isset($_GET['action']) && in_array($_GET['action'], ['backup', 'create_backup', 'db_backup'], true)) {
    if (!$isUser && !$isCron) {
        if ($isUser) {
            echo '<div class="alert alert-warning mt-3">⚠️ يجب استخدام الرابط مع مفتاح Cron: <code>?action=backup&backup_key=' . htmlspecialchars($backupSecret) . '</code></div>';
        } else {
            http_response_code(403);
            header('Content-Type: text/html; charset=utf-8');
            echo '<!DOCTYPE html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><title>غير مصرح</title></head><body style="font-family:Arial; text-align:center; padding:40px;"><h3>⚠️ يجب تسجيل الدخول أو استخدام مفتاح Cron</h3><p><a href="' . htmlspecialchars(BASE_URL ?? '/') . '/auth/login.php">تسجيل الدخول</a></p></body></html>';
        }
        exit;
    }

    $time = date('Y-m-d_H-i-s');
    $backupFile = AI_BACKUP_DIR . '/becenter_db_' . $time . '.sql';
    $errFile = $backupFile . '.err';

    // الحصول على إعدادات DB
    $dbHost = defined('DB_HOST') ? DB_HOST : 'localhost';
    $dbName = defined('DB_NAME') ? DB_NAME : 'be_data';
    $dbUser = defined('DB_USER') ? DB_USER : 'root';
    $dbPass = defined('DB_PASS') ? DB_PASS : '';

    $dumpBin = ai_find_mysqldump();
    putenv('MYSQL_PWD=' . $dbPass);
    $cmd = escapeshellcmd($dumpBin)
        . ' --single-transaction --quick --routines --triggers --events'
        . ' --hex-blob'
        . ' -h ' . escapeshellarg($dbHost)
        . ' -u ' . escapeshellarg($dbUser)
        . ' ' . escapeshellarg($dbName)
        . ' > ' . escapeshellarg($backupFile)
        . ' 2> ' . escapeshellarg($errFile);

    $output = array();
    $ret = 0;
    exec($cmd, $output, $ret);

    $fsize = file_exists($backupFile) ? filesize($backupFile) : 0;
    $ok = ($ret === 0 && $fsize > 0);

    if (!$ok && file_exists($backupFile)) {
        @unlink($backupFile);
    }

    // تسجيل في السجل
    @file_put_contents(AI_BACKUP_DIR . '/ai_backup.log', '[' . date('Y-m-d H:i:s') . '] user=' . ($isUser ? $_SESSION['user_id'] : 'cron') . ' ret=' . $ret . ' size=' . $fsize . ' ' . ($ok ? 'OK' : 'FAIL') . "\n", FILE_APPEND);

    if (!$ok) {
        $details = file_exists($errFile) ? trim(@file_get_contents($errFile)) : (empty($output) ? 'unknown error' : implode("\n", $output));
        if ($isCron) {
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
            echo "FAIL: " . $details . "\n";
            exit;
        }
        echo '<div class="alert alert-danger mt-3">❌ فشل إنشاء النسخة الاحتياطية<br><pre>' . htmlspecialchars($details) . '</pre><small>تحقق: ' . ($isUser ? 'مسجل دخول' : 'cron') . '</small></div>';
        exit;
    }

    @unlink($errFile);
    if ($isCron) {
        header('Content-Type: text/plain; charset=utf-8');
        echo 'OK ' . basename($backupFile) . ' ' . $fsize . "\n";
        exit;
    }

    $downloadUrl = (defined('BASE_URL') ? BASE_URL : '') . '/pages/ai_reminder/settings.php?download=backup&file=' . rawurlencode(basename($backupFile));
    $msg = '✅ تم إنشاء نسخة احتياطية لقاعدة البيانات بنجاح.<br><strong>الملف:</strong> ' . htmlspecialchars(basename($backupFile)) . '<br><strong>الحجم:</strong> ' . number_format($fsize) . ' بايت<br><a href="' . htmlspecialchars($downloadUrl) . '" class="btn btn-primary btn-sm mt-2"><i class="fas fa-download"></i> تحميل النسخة الاحتياطية</a>';
    echo '<div class="alert alert-success mt-3">' . $msg . '</div>';
    exit;
}

// 3) قائمة النسخ الاحتياطية
if (isset($_GET['action']) && $_GET['action'] === 'list_backups') {
    if (!$isUser && !$isCron) {
        http_response_code(403);
        exit('غير مصرح');
    }
    $files = array();
    foreach (glob(AI_BACKUP_DIR . '/becenter_db_*') as $f) {
        if (is_file($f)) {
            $files[] = array(
                'name' => basename($f),
                'size' => filesize($f),
                'mtime' => filemtime($f),
                'time' => date('Y-m-d H:i:s', filemtime($f))
            );
        }
    }
    usort($files, function($a,$b){ return $b['mtime'] <=> $a['mtime']; });
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array('ok'=>true,'dir'=>AI_BACKUP_DIR,'count'=>count($files),'files'=>$files), JSON_UNESCAPED_UNICODE);
    exit;
}

$pageTitle = 'إعدادات النظام - بوت التليجرام';
$activePage = 'ai_reminder';

$config = require __DIR__ . '/config.php';
$telegram = new TelegramAPI($config['messaging']['telegram']['token'] ?? '');
$botUsername = trim((string)($config['messaging']['telegram']['bot_username'] ?? ''));
$botIdentity = null;
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $telegram->isConfigured()) {
    $me = $telegram->getMe();
    if ($me['ok'] ?? false) {
        $botIdentity = $me['result'];
        if (!empty($me['result']['username'])) {
            $botUsername = (string)$me['result']['username'];
        }
    }
}
$saved = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $settings = [
        'bot_telegram_token' => trim($_POST['telegram_token'] ?? ''),
        'bot_webhook_secret' => trim($_POST['webhook_secret'] ?? ''),
        'bot_webhook_url' => trim($_POST['webhook_url'] ?? ''),
        'bot_telegram_admin_chat_id' => trim($_POST['telegram_admin_chat_id'] ?? ''),
        'bot_telegram_bot_username' => ltrim(trim($_POST['telegram_bot_username'] ?? ''), '@'),
        'bot_whatsapp_token' => trim($_POST['whatsapp_token'] ?? ''),
        'bot_whatsapp_phone_id' => trim($_POST['whatsapp_phone_id'] ?? ''),
        'bot_whatsapp_webhook_verify' => trim($_POST['whatsapp_webhook_verify'] ?? ''),
        'bot_whatsapp_number' => trim($_POST['whatsapp_number'] ?? ''),
        'bot_whatsapp_number_cloud' => trim($_POST['whatsapp_number_cloud'] ?? ''),
        'bot_whatsapp_number_baileys' => trim($_POST['whatsapp_number_baileys'] ?? ''),
        'bot_whatsapp_driver' => in_array(strtoupper($_POST['whatsapp_driver'] ?? 'OFF'), ['OFF', 'CLOUD', 'BAILEYS'], true) ? strtoupper($_POST['whatsapp_driver']) : 'OFF',
        'bot_gateway_url' => rtrim(trim($_POST['whatsapp_gateway_url'] ?? ''), '/'),
        'bot_gateway_token' => trim($_POST['gateway_token'] ?? ''),
        'bot_ai_provider' => trim($_POST['ai_provider'] ?? 'none'),
        'bot_ai_api_key' => trim($_POST['ai_api_key'] ?? ''),
        'bot_ai_model' => trim($_POST['ai_model'] ?? ''),
        'bot_ai_enabled' => !empty($_POST['ai_enabled']) ? '1' : '0',
        'ai_widget_enabled' => !empty($_POST['ai_widget_enabled']) ? '1' : '0',
        'bot_scheduling_doctor_time' => trim($_POST['doctor_reminder_time'] ?? '19:00'),
        'bot_scheduling_patient_time' => trim($_POST['patient_reminder_time'] ?? '10:00'),
        'bot_scheduling_day_offset' => trim($_POST['reminder_day_offset'] ?? '1'),
        'patient_reminder_footer' => trim($_POST['patient_reminder_footer'] ?? ''),
    ];

    // derive active whatsapp number from driver-specific field
    $driver = strtoupper($settings['bot_whatsapp_driver']);
    if ($driver === 'CLOUD' && $settings['bot_whatsapp_number_cloud'] !== '') {
        $settings['bot_whatsapp_number'] = $settings['bot_whatsapp_number_cloud'];
    } elseif ($driver === 'BAILEYS' && $settings['bot_whatsapp_number_baileys'] !== '') {
        $settings['bot_whatsapp_number'] = $settings['bot_whatsapp_number_baileys'];
    }

    // التحقق من التوكن وتسجيل اسم البوت الفعلي القادم من تيليجرام نفسه
    $botUsername = trim((string)($_POST['telegram_bot_username'] ?? ''));
    $botIdentity = null;
    if ($settings['bot_telegram_token'] !== '') {
        $me = (new TelegramAPI($settings['bot_telegram_token']))->getMe();
        if (($me['ok'] ?? false) && !empty($me['result']['username'])) {
            $botIdentity = $me['result'];
            $botUsername = (string)$me['result']['username'];
        }
    }
    if ($botUsername !== '') {
        $settings['bot_telegram_bot_username'] = $botUsername;
    }

    try {
        $stmtUpsert = $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value, updated_by, updated_at) VALUES (?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), is_active = 1, updated_at = NOW()");
        $userId = (int)($_SESSION['user_id'] ?? 1);
        foreach ($settings as $key => $value) {
            $stmtUpsert->execute([$key, $value, $userId]);
        }
        clearSystemSettingsCache();
        $saved = true;
        $telegram = new TelegramAPI($settings['bot_telegram_token']);

        // مزامنة بوابة Baileys مع الإعدادات: دفع الرقم + شات تيليجرام لإشعارات QR
        $gwUrl = $settings['bot_gateway_url'] ?: 'http://127.0.0.1:3456';
        if ($settings['bot_whatsapp_driver'] === 'BAILEYS' && $gwUrl && !empty($settings['bot_gateway_token'])) {
            $chats = array_values(array_filter(array_map('trim', explode(',', $settings['bot_telegram_admin_chat_id']))));
            waGatewayPushConfig($gwUrl, $settings['bot_gateway_token'], [
                'whatsappNumber' => $settings['bot_whatsapp_number'],
                'telegramToken' => $settings['bot_telegram_token'],
                'telegramChatIds' => $chats,
            ]);
            $oldNumber = trim((string)($config['messaging']['whatsapp']['number'] ?? ''));
            $newNumber = trim($settings['bot_whatsapp_number']);
            $norm = fn($p) => preg_replace('/[^0-9]/', '', $p);
            $needRebind = false;
            if ($newNumber !== '') {
                $st = waGatewayStatus($gwUrl, $settings['bot_gateway_token']);
                $connectedPhone = preg_replace('/[^0-9]/', '', trim((string)($st['phone'] ?? $st['number'] ?? '')));
                if ($connectedPhone !== '' && $connectedPhone === $norm($newNumber)) {
                    $needRebind = false;
                } elseif ($norm($newNumber) !== $norm($oldNumber)) {
                    $needRebind = true;
                }
            }
            if ($needRebind) {
                waGatewayRebind($gwUrl, $settings['bot_gateway_token']);
            }
        }
    } catch (Exception $e) {
        error_log("Settings save error: " . $e->getMessage());
    }
    // reload config after save so the form reflects saved values
    if ($saved) {
        $config = require __DIR__ . '/config.php';
    }
}

$rawHost = $_SERVER['HTTP_HOST'] ?? '';
$host = preg_match('/^[a-z0-9\.\-]+(?::\d+)?$/i', $rawHost) ? $rawHost : '';
$scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$base = $host ? $scheme . '://' . $host : '';
$tgWebhookDefault = $base . '/pages/ai_reminder/webhook.php';
$waWebhookUrl = $base . '/pages/ai_reminder/whatsapp_webhook.php';

$waDriver = $config['messaging']['whatsapp']['driver'] ?? 'OFF';
$waNumber = $config['messaging']['whatsapp']['number'] ?? '';
$adminChatId = $config['messaging']['telegram']['admin_chat_id'] ?? '';

// هل يوجد Chat ID لم يُسجّل بعد (أرسله المستخدم للبوت)؟
$pendingChatId = '';
try {
    $stP = $pdo->prepare("SELECT chat_id FROM pending_chat_ids ORDER BY created_at DESC LIMIT 1");
    $stP->execute();
    $rowP = $stP->fetch(PDO::FETCH_ASSOC);
    if ($rowP) {
        $pendingChatId = (string)$rowP['chat_id'];
    }
} catch (Throwable $e) {
    $pendingChatId = '';
}

// ضمان وجود تذيل رسائل تذكير المرضى في جدول الإعدادات (قابل للتعديل)
try {
    $stFoot = $pdo->prepare("SELECT 1 FROM system_settings WHERE setting_key = 'patient_reminder_footer' LIMIT 1");
    $stFoot->execute();
    if (!$stFoot->fetch()) {
        $defaultFooterSeed = "نرجو منك الالتزام بالموعد في الوقت المحدد.\nفي حال رغبت في تعديل أو إلغاء الموعد، يرجى الاتصال بنا مسبقاً.\n\nمع أطيب التمنيات بالشفاء العاجل 🕊️\n" . getClinicDisplayName() . " ☎️\n\nملاحظة: هذا الرقم هو مجيب آلي و ليس بشري.\nفي حال احتجت المساعدة أو الاستفسار يرجى التواصل على الأرقام التالية:\n+963 985 379 379\n+963 980 561 754\n+963 940 842 448";
        $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value, setting_group, data_type, description, updated_by, is_active) VALUES (?, ?, 'messaging', 'STRING', ?, ?, 1)")
            ->execute(['patient_reminder_footer', $defaultFooterSeed, 'تذيل رسائل تذكير المرضى', (int)($_SESSION['user_id'] ?? 1)]);
        if (function_exists('clearSystemSettingsCache')) clearSystemSettingsCache();
    }
} catch (Throwable $e) {
    error_log('seed patient_reminder_footer: ' . $e->getMessage());
}

include __DIR__ . '/../../includes/header.php';
?>

<div class="container-fluid py-4">
    <div class="page-header">
        <div class="d-flex justify-content-between align-items-center">
            <h1 class="mb-0"><i class="fas fa-cog me-2"></i>إعدادات النظام الموحدة</h1>
            <a href="index.php" class="btn btn-light"><i class="fas fa-arrow-right me-2"></i>العودة</a>
        </div>
        <p class="text-muted mt-1">جميع الإعدادات تُحفظ في قاعدة البيانات دون تعديل ملفات</p>
    </div>

    <?php if ($saved): ?>
    <div class="alert alert-success alert-dismissible fade show shadow-sm">✅ تم حفظ جميع الإعدادات بنجاح</div>
    <?php endif; ?>

    <?php $csrfToken = $_SESSION['csrf_token'] ?? bin2hex(random_bytes(32)); ?>
    <form method="post" class="row g-4">
        <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">

        <div class="col-12">
            <ul class="nav nav-tabs" id="cfgTabs" role="tablist">
                <li class="nav-item"><button type="button" class="nav-link active" data-tab="tab_wa">واتساب</button></li>
                <li class="nav-item"><button type="button" class="nav-link" data-tab="tab_tg">تليجرام</button></li>
                <li class="nav-item"><button type="button" class="nav-link" data-tab="tab_ai">الذكاء الاصطناعي</button></li>
                <li class="nav-item"><button type="button" class="nav-link" data-tab="tab_sched">الجدولة</button></li>
            </ul>
        </div>

        <div class="col-12">
            <div class="tab-content card p-4 shadow-sm border-0" style="border-top-left-radius:0!important;border-top-right-radius:0!important;">

                <!-- ============ واتساب ============ -->
                <div class="tab-pane active" id="tab_wa" role="tabpanel">
                    <div class="d-flex flex-wrap align-items-center gap-3 mb-4">
                        <h6 class="mb-0"><i class="fab fa-whatsapp me-2 text-success"></i>إعدادات واتساب</h6>
                        <span class="badge bg-<?= $waDriver === 'BAILEYS' ? 'success' : ($waDriver === 'CLOUD' ? 'primary' : 'secondary') ?> fs-6">
                            <?= waDriverLabel($waDriver) ?>
                        </span>
                        <?php if ($waDriver === 'BAILEYS' && $waNumber): ?>
                            <span class="badge bg-dark fs-6" dir="ltr"><?= htmlspecialchars($waNumber) ?></span>
                        <?php endif; ?>
                    </div>

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-medium">الناقل (Driver)</label>
                            <select name="whatsapp_driver" class="form-select" onchange="toggleWaHints()">
                                <option value="OFF" <?= $waDriver === 'OFF' ? 'selected' : '' ?>>معطّل — لا إرسال</option>
                                <option value="CLOUD" <?= $waDriver === 'CLOUD' ? 'selected' : '' ?>>Meta Cloud API الرسمي (مفاتيح توكن)</option>
                                <option value="BAILEYS" <?= $waDriver === 'BAILEYS' ? 'selected' : '' ?>>بوابة Mirage (ربط بالرقم عبر QR)</option>
                            </select>
                            <small class="text-muted d-block mt-1 wa-hint" data-hint="CLOUD">يتطلب توكن API و Phone Number ID من Meta Business.</small>
                            <small class="text-muted d-block mt-1 wa-hint d-none" data-hint="BAILEYS">يربط رقم واتساب حقيقي عبر QR يُمسح من الهاتف.</small>
                            <div class="wa-baileys d-none mt-2">
                                <a href="https://app.becenter.co/pages/ai_reminder/whatsapp_forward_manager.php" target="_blank" class="btn btn-sm btn-outline-success">
                                    <i class="fas fa-exchange-alt me-1"></i> إدارة توجيه الرسائل (Multi-Number → Primary)
                                </a>
                            </div>
                        </div>
                        <div class="col-md-6 wa-cloud d-none">
                            <label class="form-label fw-medium">رقم واتساب Meta (المُرسِل)</label>
                            <input type="text" name="whatsapp_number_cloud" class="form-control" dir="ltr"
                                   value="<?php echo htmlspecialchars($config['messaging']['whatsapp']['number_cloud'] ?? ''); ?>"
                                   placeholder="+9639XXXXXXXX">
                        </div>
                        <div class="col-md-6 wa-baileys d-none">
                            <label class="form-label fw-medium">رقم واتساب Baileys (المُرسِل / المربوط)</label>
                            <input type="text" name="whatsapp_number_baileys" class="form-control" dir="ltr"
                                   value="<?php echo htmlspecialchars($config['messaging']['whatsapp']['number_baileys'] ?? ''); ?>"
                                   placeholder="+9639XXXXXXXX">
                        </div>
                        <input type="hidden" name="whatsapp_number" value="<?php echo htmlspecialchars($waNumber); ?>">

                        <div class="col-md-6 wa-cloud d-none">
                            <label class="form-label fw-medium">توكن API (Meta)</label>
                            <div class="input-group">
                                <input type="password" name="whatsapp_token" class="form-control" dir="ltr"
                                       value="<?php echo htmlspecialchars($config['messaging']['whatsapp']['token'] ?? ''); ?>"
                                       placeholder="EYW...">
                                <button class="btn btn-outline-secondary" type="button" onclick="toggleKey(this, 'whatsapp_token')"><i class="fas fa-eye"></i></button>
                            </div>
                        </div>
                        <div class="col-md-6 wa-cloud d-none">
                            <label class="form-label fw-medium">Phone Number ID (Meta)</label>
                            <input type="text" name="whatsapp_phone_id" class="form-control" dir="ltr"
                                   value="<?php echo htmlspecialchars($config['messaging']['whatsapp']['phone_number_id'] ?? ''); ?>"
                                   placeholder="123456789">
                        </div>

                        <div class="col-md-6 wa-baileys d-none">
                            <label class="form-label fw-medium">عنوان بوابة Mirage</label>
                            <input type="text" name="whatsapp_gateway_url" class="form-control" dir="ltr"
                                   value="<?php echo htmlspecialchars($config['messaging']['whatsapp']['gateway_url'] ?? ''); ?>"
                                   placeholder="http://127.0.0.1:3456">
                            <small class="text-muted">يستجيب لـ /status و /qr و /send</small>
                        </div>
                        <div class="col-md-6 wa-baileys d-none">
                            <label class="form-label fw-medium">Gateway Token (من قاعدة البيانات)</label>
                            <div class="input-group">
                                <input type="password" name="gateway_token" class="form-control" dir="ltr"
                                       value="<?php echo htmlspecialchars($config['messaging']['whatsapp']['gateway_token'] ?? ''); ?>"
                                       placeholder="نفس GATEWAY_TOKEN في portal .env">
                                <button class="btn btn-outline-secondary" type="button" onclick="toggleKey(this, 'gateway_token')"><i class="fas fa-eye"></i></button>
                            </div>
                        </div>

                        <div class="col-12 wa-cloud d-none">
                            <hr class="my-1">
                            <div class="row g-3">
                                <div class="col-md-8">
                                    <label class="form-label fw-medium">رابط الـ Webhook (للاستقبال)</label>
                                    <input type="text" class="form-control" dir="ltr" readonly
                                           value="<?php echo htmlspecialchars($waWebhookUrl); ?>" style="font-size:.85rem">
                                    <small class="text-muted">يُدخل في Meta → WhatsApp → Webhook — اختياري للإرسال فقط</small>
                                </div>
                                <div class="col-md-4">
                                    <label class="form-label fw-medium">Verify Token (لـ Webhook)</label>
                                    <input type="text" name="whatsapp_webhook_verify" class="form-control" dir="ltr"
                                           value="<?php echo htmlspecialchars($config['messaging']['whatsapp']['webhook_verify'] ?? ''); ?>"
                                           placeholder="رمز سري من اختيارك">
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="d-flex flex-wrap gap-2 mt-4">
                        <button type="button" class="btn btn-outline-success" onclick="testWhatsApp(this)">
                            <i class="fab fa-whatsapp me-1"></i>اختبار الاتصال وفحص الأرقام
                        </button>
                        <button type="button" class="btn btn-outline-primary" onclick="sendWhatsAppQr(this)">
                            <i class="fas fa-qrcode me-1"></i>إرسال QR التحقق إلى تليجرام
                        </button>
                        <button type="button" class="btn btn-outline-warning" onclick="sendWhatsAppQrForce(this)" title="إعادة تحضير رمز جديد فورًا دون انتظار دوران الواتساب (60 ثانية)">
                            <i class="fas fa-sync-alt me-1"></i>QR جديد فورًا
                        </button>
                        <button type="button" class="btn btn-outline-secondary" onclick="waStatus(this)">
                            <i class="fas fa-heartbeat me-1"></i>حالة البوابة فقط
                        </button>
                    </div>

                    <hr class="my-4">
                    <h6 class="mb-3"><i class="fas fa-paper-plane me-2 text-primary"></i>إرسال رسالة تجريبية</h6>
                    <div class="row g-3 align-items-end">
                        <div class="col-md-6">
                            <label class="form-label fw-medium">رقم المستلم (بصيغة دولية، بدون +)</label>
                            <input type="text" id="waTestNumber" class="form-control" dir="ltr" placeholder="9639XXXXXXXX أو 3526XXXXXXXX">
                        </div>
                        <div class="col-md-6">
                            <button type="button" class="btn btn-primary" onclick="sendWhatsAppTest(this)">
                                <i class="fas fa-paper-plane me-1"></i>إرسال رسالة اختبار
                            </button>
                            <small class="text-muted d-block mt-1">يُرسل نص <code>campaign_message.txt</code> إلى الرقم المُدخل (يتطلب أن يكون الرقم في قائمة المستلمين المسموحين في Meta).</small>
                        </div>
                    </div>
                </div>

                <!-- ============ تليجرام ============ -->
                <div class="tab-pane" id="tab_tg" role="tabpanel">
                    <h6 class="mb-4"><i class="fab fa-telegram me-2 text-primary"></i>إعدادات تليجرام</h6>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-medium">توكن البوت (Bot Token)</label>
                            <div class="input-group">
                                <input type="password" name="telegram_token" class="form-control" dir="ltr"
                                       value="<?php echo htmlspecialchars($config['messaging']['telegram']['token']); ?>"
                                       placeholder="7234567890:AAHdqTcvSU1Nup3H9VwLhF0">
                                <button class="btn btn-outline-secondary" type="button" onclick="toggleKey(this, 'telegram_token')" title="إظهار / إخفاء"><i class="fas fa-eye"></i></button>
                            </div>
                            <small class="text-muted">من <a href="https://t.me/BotFather" target="_blank">@BotFather</a> — يُحفظ في قاعدة البيانات</small>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-medium">اسم البوت (Bot Username)</label>
                            <div class="input-group">
                                <input type="text" name="telegram_bot_username" class="form-control" dir="ltr" readonly
                                       value="<?php echo htmlspecialchars($botUsername); ?>"
                                       placeholder="يُقرأ تلقائياً من التوكن">
                                <span class="input-group-text">@</span>
                            </div>
                            <?php if (!empty($botIdentity)): ?>
                                <small class="text-success" dir="ltr">
                                    ✔ @<?php echo htmlspecialchars($botIdentity['username']); ?>
                                    (<?php echo htmlspecialchars($botIdentity['first_name']); ?>)
                                    — id <?php echo (int)$botIdentity['id']; ?>
                                </small>
                            <?php elseif ($botUsername !== ''): ?>
                                <small class="text-muted">مُسجَّل في قاعدة البيانات</small>
                            <?php else: ?>
                                <small class="text-danger">لم يتم التعرف على البوت — تحقق من التوكن</small>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-medium">شات ID الخاص بك (تصلك الإشعارات وQR)</label>
                            <div class="input-group">
                                <input type="text" name="telegram_admin_chat_id" class="form-control" dir="ltr"
                                       value="<?php echo htmlspecialchars($adminChatId); ?>"
                                       placeholder="-1001234567890 أو 123456789">
                                <button class="btn btn-outline-secondary" type="button" onclick="fetchChatId(this)" title="جلب آخر Chat ID مسجل">
                                    <i class="fas fa-magic"></i>
                                </button>
                            </div>
                            <small class="text-muted">أرسل /start للبوت من هاتفك ثم اضغط زر السحر لملء الحقل تلقائيًا.</small>
                            <?php if ($pendingChatId !== '' && $adminChatId === ''): ?>
                            <div class="alert alert-info py-2 mt-2 mb-0 small">
                                📥 يوجد Chat ID بانتظار التسجيل: <b dir="ltr"><?= htmlspecialchars($pendingChatId) ?></b> — اضغط زر السحر ثم «حفظ جميع الإعدادات».
                            </div>
                            <?php endif; ?>
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-medium">Secret Token (للـ Webhook)</label>
                            <input type="text" name="webhook_secret" class="form-control" dir="ltr"
                                   value="<?php echo htmlspecialchars($config['webhook']['secret'] ?? ''); ?>"
                                   placeholder="اختياري - يُولّد تلقائياً">
                        </div>
                        <div class="col-6">
                            <label class="form-label fw-medium">رابط Webhook</label>
                            <input type="text" name="webhook_url" class="form-control" dir="ltr"
                                   value="<?php echo htmlspecialchars($config['webhook']['url'] ?? ''); ?>"
                                   placeholder="<?php echo htmlspecialchars($tgWebhookDefault); ?>">
                        </div>
                        <div class="col-12 mt-3 d-flex align-items-center gap-3 flex-wrap">
                            <strong>حالة البوت:</strong>
                            <?php if ($telegram->isConfigured()): ?>
                                <span class="badge bg-success fs-6">✅ متصل (بالتهيئة)</span>
                                <button type="button" class="btn btn-sm btn-outline-primary" onclick="testBot()">
                                    <i class="fas fa-paper-plane me-1"></i>اختبار الإرسال
                                </button>
                                <button type="button" class="btn btn-sm btn-outline-warning" onclick="setupWebhook()">
                                    <i class="fas fa-plug me-1"></i>تسجيل Webhook
                                </button>
                            <?php else: ?>
                                <span class="badge bg-danger fs-6">❌ غير مهيأ</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- ============ الذكاء الاصطناعي ============ -->
                <div class="tab-pane" id="tab_ai" role="tabpanel">
                    <h6 class="mb-4"><i class="fas fa-brain me-2 text-info"></i>إعدادات الذكاء الاصطناعي</h6>
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" id="ai_enabled" name="ai_enabled" value="1"
                               <?php echo $config['ai']['enabled'] ? 'checked' : ''; ?>
                               onchange="document.getElementById('aiFields').classList.toggle('d-none', !this.checked)">
                        <label class="form-check-label" for="ai_enabled">تفعيل الذكاء الاصطناعي لتوليد النصوص</label>
                    </div>
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" id="ai_widget_enabled" name="ai_widget_enabled" value="1"
                               <?php echo $config['ai']['widget_enabled'] ? 'checked' : ''; ?>>
                        <label class="form-check-label" for="ai_widget_enabled">إظهار المساعد الذكي (الزر العائم للمحادثة)</label>
                    </div>
                    <div id="aiFields" class="<?php echo $config['ai']['enabled'] ? '' : 'd-none'; ?>">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label fw-medium">مزود الخدمة</label>
                                <select name="ai_provider" class="form-select" onchange="toggleAiFields()">
                                    <option value="deepseek" <?= $config['ai']['provider'] === 'deepseek' ? 'selected' : '' ?>>DeepSeek — رخيص جداً ✅</option>
                                    <option value="openai" <?= $config['ai']['provider'] === 'openai' ? 'selected' : '' ?>>OpenAI (ChatGPT) ✅</option>
                                    <option value="gemini" <?= $config['ai']['provider'] === 'gemini' ? 'selected' : '' ?>>Google Gemini ⚠️</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-medium">مفتاح API</label>
                                <div class="input-group">
                                    <input type="password" name="ai_api_key" id="ai_api_key" class="form-control" dir="ltr"
                                           value="<?php echo htmlspecialchars($config['ai']['api_key']); ?>" placeholder="sk-...">
                                    <button class="btn btn-outline-secondary" type="button" onclick="toggleKey(this, 'ai_api_key')"><i class="fas fa-eye"></i></button>
                                </div>
                                <small class="text-muted" id="apiKeyHelp"></small>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label fw-medium">الموديل <small class="text-muted">(اختياري)</small></label>
                                <input type="text" name="ai_model" class="form-control" dir="ltr"
                                       value="<?php echo htmlspecialchars($config['ai']['model'] ?? '') ?>"
                                       placeholder="يترك فارغاً للافتراضي">
                                <small class="text-muted" id="modelHint"></small>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ============ الجدولة ============ -->
                <div class="tab-pane" id="tab_sched" role="tabpanel">
                    <h6 class="mb-4"><i class="fas fa-clock me-2 text-warning"></i>إعدادات التذكيرات المجدولة</h6>
                    <p class="text-muted small mb-3">تُشغّل عبر cron / Task Scheduler يومياً</p>
                    <div class="row g-3">
                        <div class="col-4">
                            <label class="form-label fw-medium">تذكير الأطباء</label>
                            <input type="time" name="doctor_reminder_time" class="form-control"
                                   value="<?php echo htmlspecialchars($config['scheduling']['doctor_reminder_time'] ?? '19:00'); ?>">
                        </div>
                        <div class="col-4">
                            <label class="form-label fw-medium">تذكير المرضى</label>
                            <input type="time" name="patient_reminder_time" class="form-control"
                                   value="<?php echo htmlspecialchars($config['scheduling']['patient_reminder_time'] ?? '10:00'); ?>">
                        </div>
                        <div class="col-4">
                            <label class="form-label fw-medium">قبل الموعد بـ (أيام)</label>
                            <input type="number" name="reminder_day_offset" class="form-control" min="0" max="7"
                                   value="<?php echo $config['scheduling']['reminder_day_offset'] ?? 1; ?>">
                        </div>
                    </div>
                    <div class="row g-3 mt-2">
                        <div class="col-12">
                            <label class="form-label fw-medium">تذيل رسائل تذكير المرضى (قابل للتعديل)</label>
                            <textarea name="patient_reminder_footer" class="form-control" rows="8" dir="rtl"><?php
$footerVal = '';
if (function_exists('getSystemSetting')) { $footerVal = (string)getSystemSetting('patient_reminder_footer', null, ''); }
if ($footerVal === '') { $footerVal = "نرجو منك الالتزام بالموعد في الوقت المحدد.\nفي حال رغبت في تعديل أو إلغاء الموعد، يرجى الاتصال بنا مسبقاً.\n\nمع أطيب التمنيات بالشفاء العاجل 🕊️\n" . getClinicDisplayName() . " ☎️\n\nملاحظة: هذا الرقم هو مجيب آلي و ليس بشري.\nفي حال احتجت المساعدة أو الاستفسار يرجى التواصل على الأرقام التالية:\n+963 985 379 379\n+963 980 561 754\n+963 940 842 448"; }
echo htmlspecialchars($footerVal);
?></textarea>
                            <small class="text-muted">يُستخدم كتذيل في رسائل تذكير المواعيد للمرضى. يمكن تعديله بحرية.</small>
                        </div>
                    </div>
                </div>

            </div>
        </div>

        <div class="col-12">
            <div class="card shadow-sm border-0">
                <div class="card-body d-flex justify-content-between align-items-center">
                    <button type="submit" class="btn btn-primary btn-lg px-5">
                        <i class="fas fa-save me-2"></i>حفظ جميع الإعدادات
                    </button>
                    <small class="text-muted">تُحفظ في قاعدة البيانات مباشرة</small>
                </div>
            </div>
        </div>
    </form>
</div>

<script>
function switchTab(tabId) {
    document.querySelectorAll('#cfgTabs button').forEach(b => b.classList.toggle('active', b.dataset.tab === tabId));
    document.querySelectorAll('.tab-pane').forEach(p => p.classList.toggle('active', p.id === tabId));
}
document.querySelectorAll('#cfgTabs button').forEach(b => b.addEventListener('click', () => switchTab(b.dataset.tab)));

function toggleWaHints() {
    const d = document.querySelector('select[name="whatsapp_driver"]').value;
    document.querySelectorAll('.wa-hint').forEach(h => h.classList.toggle('d-none', h.dataset.hint !== d));
    document.querySelectorAll('.wa-cloud').forEach(e => e.classList.toggle('d-none', d !== 'CLOUD'));
    document.querySelectorAll('.wa-baileys').forEach(e => e.classList.toggle('d-none', d !== 'BAILEYS'));
}
toggleWaHints();

function toggleKey(btn, name) {
    const inp = document.getElementsByName(name)[0];
    inp.type = inp.type === 'password' ? 'text' : 'password';
    btn.querySelector('i').className = inp.type === 'password' ? 'fas fa-eye' : 'fas fa-eye-slash';
}
function bstate(btn, on) {
    const old = btn.innerHTML;
    btn.disabled = on;
    if (on) btn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>...';
    return () => { btn.disabled = false; btn.innerHTML = old; };
}
function testBot() {
    const btn = event.target; const done = bstate(btn, true);
    fetch('test_send.php').then(r => r.json()).then(d => {
        alert(d.success ? '✅ تم الإرسال! تحقق من التليجرام.' : '❌ ' + d.message);
    }).catch(e => alert('❌ ' + e.message)).finally(() => done());
}
function setupWebhook() {
    const btn = event.target; const done = bstate(btn, true);
    fetch('setup_webhook.php').then(r => r.text()).then(d => { alert(d); }).catch(e => alert('❌ ' + e.message)).finally(() => done());
}
function testWhatsApp(btn) {
    const done = bstate(btn, true);
    fetch('whatsapp_test.php').then(r => r.json()).then(d => {
        if (!d.api_ok && !d.keys_present) { alert('❌ ' + d.message); return; }
        let msg = d.api_ok
            ? '✅ ' + d.message
            + (d.phone ? '\nالجودة: ' + d.phone.quality_rating + ' | الحد: ' + d.phone.messaging_limit_tier + '/' + d.phone.status : '')
            + (d.gateway ? '\nالبوابة: ' + d.gateway : '')
            + (d.wa_number ? '\nالرقم المربوط: ' + d.wa_number : '')
            : '❌ ' + d.message;
        alert(msg);
    }).catch(e => alert('❌ ' + e.message)).finally(() => done());
}

function sendWhatsAppTest(btn) {
    const num = (document.getElementById('waTestNumber').value || '').trim();
    if (!num) { alert('❌ أدخل رقم المستلم'); return; }
    const driver = (document.querySelector('select[name="whatsapp_driver"]') || {}).value || 'OFF';
    const done = bstate(btn, true);
    let url = '';
    if (driver === 'BAILEYS') {
        url = 'whatsapp_test_send.php';
        fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ number: num }) })
            .then(r => r.json()).then(d => {
                alert((d.success ? '✅ ' : '❌ ') + (d.message || JSON.stringify(d)));
            }).catch(e => alert('❌ ' + e.message)).finally(() => done());
    } else if (driver === 'CLOUD') {
        url = 'campaign_send.php?test=' + encodeURIComponent(num);
        fetch(url).then(r => r.json()).then(d => {
            alert((d.success ? '✅ ' : '❌ ') + (d.message || JSON.stringify(d)));
        }).catch(e => alert('❌ ' + e.message)).finally(() => done());
    } else {
        alert('❌ الناقل معطّل — اختر Meta أو Baileys أولاً');
        done();
    }
}

function sendWhatsAppQr(btn) {
    waQrModal(btn, false);
}
function sendWhatsAppQrForce(btn) {
    waQrModal(btn, true);
}
function waQrModal(btn, force) {
    const done = bstate(btn, true);
    const m = document.getElementById('waQrModal');
    const img = document.getElementById('waQrImg');
    const msg = document.getElementById('waQrMsg');
    const sp = document.getElementById('waQrSpin');
    const url = 'whatsapp_qr.php?mode=image&t=' + Date.now() + (force ? '&force=1' : '');
    m.dataset.src = url;
    if (!window.bootstrap || !bootstrap.Modal) {
        alert('تعذّر تحميل مكتبة Bootstrap — لا يمكن عرض نافذة الرمز.');
        done();
        return;
    }
    new bootstrap.Modal(m).show();
    msg.className = 'text-secondary small mb-2';
    msg.textContent = force ? 'جارٍ توليد رمز جديد…' : 'جارٍ جلب الرمز…';
    img.style.display = 'none';
    sp.style.display = 'inline-block';
    const probe = new Image();
    probe.onload = function () {
        img.src = url;
        img.style.display = 'block';
        sp.style.display = 'none';
        msg.className = 'text-success small mb-2';
        msg.textContent = '✅ امسح الرمز فوراً — يتجدّد كل ~20 ثانية، فالرمز القديم يبطل صلاحيته.';
        done();
    };
    probe.onerror = function () {
        sp.style.display = 'none';
        msg.className = 'text-danger small mb-2';
        msg.textContent = '❌ لا يوجد رمز متاح. اضغط «رمز جديد» ثم أعد المحاولة.';
        done();
    };
    probe.src = url;
}
function waQrRefresh(force) {
    const m = document.getElementById('waQrModal');
    const img = document.getElementById('waQrImg');
    const msg = document.getElementById('waQrMsg');
    const sp = document.getElementById('waQrSpin');
    const url = 'whatsapp_qr.php?mode=image&t=' + Date.now() + (force ? '&force=1' : '');
    msg.className = 'text-secondary small mb-2';
    msg.textContent = force ? 'جارٍ توليد رمز جديد…' : 'جارٍ التحديث…';
    sp.style.display = 'inline-block';
    const probe = new Image();
    probe.onload = function () {
        img.src = url;
        sp.style.display = 'none';
        msg.className = 'text-success small mb-2';
        msg.textContent = '✅ تم التحديث — امسح الرمز فوراً.';
    };
    probe.onerror = function () {
        sp.style.display = 'none';
        msg.className = 'text-danger small mb-2';
        msg.textContent = '❌ تعذّر جلب الرمز.';
    };
    probe.src = url;
}
function waStatus(btn) {
    const done = bstate(btn, true);
    fetch('whatsapp_qr.php?mode=status').then(r => r.json()).then(d => {
        alert((d.success ? '✅ ' : '❌ ') + d.message);
    }).catch(e => alert('❌ ' + e.message)).finally(() => done());
}
function fetchChatId(btn) {
    const done = bstate(btn, true);
    fetch('get_chat_id.php').then(r => r.json()).then(d => {
        if (d.chat_id) {
            document.getElementsByName('telegram_admin_chat_id')[0].value = d.chat_id;
            alert('✅ ملأنا آخر Chat ID: ' + d.chat_id);
        } else {
            alert('❌ ' + (d.message || 'لا يوجد Chat ID. أرسل /start للبوت أولاً.'));
        }
    }).catch(e => alert('❌ ' + e.message)).finally(() => done());
}
function toggleAiFields() {
    const provider = document.querySelector('select[name="ai_provider"]').value;
    const links = {
        deepseek: 'من <a href="https://platform.deepseek.com/api_keys" target="_blank">platform.deepseek.com</a>',
        openai: 'من <a href="https://platform.openai.com/api-keys" target="_blank">platform.openai.com</a>',
        gemini: 'من <a href="https://aistudio.google.com/apikey" target="_blank">aistudio.google.com</a>'
    };
    const defaults = { deepseek: 'deepseek-chat', openai: 'gpt-4o-mini', gemini: 'gemini-2.0-flash' };
    document.getElementById('apiKeyHelp').innerHTML = links[provider] || '';
    document.getElementById('modelHint').textContent = 'افتراضي: ' + (defaults[provider] || '');
    const mi = document.querySelector('input[name="ai_model"]');
    if (!mi.value || Object.values(defaults).includes(mi.value)) { mi.value = ''; }
}
toggleAiFields();

document.addEventListener('DOMContentLoaded', function () {
    const m = document.getElementById('waQrModal');
    if (!m) return;
    m.addEventListener('hidden.bs.modal', function () {
        const img = document.getElementById('waQrImg');
        img.removeAttribute('src');
        img.style.display = 'none';
        document.getElementById('waQrSpin').style.display = 'none';
        document.getElementById('waQrMsg').textContent = '';
    });
});
</script>

<div class="modal fade" id="waQrModal" tabindex="-1" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered">
    <div class="modal-content">
      <div class="modal-header py-2">
        <h6 class="modal-title"><i class="fas fa-qrcode me-1"></i>ربط واتساب — امسح الرمز</h6>
        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="إغلاق"></button>
      </div>
      <div class="modal-body text-center">
        <div class="spinner-border text-primary mb-2" id="waQrSpin" role="status" style="display:none"></div>
        <img id="waQrImg" alt="WhatsApp QR" class="img-fluid rounded border"
             style="display:none; width:320px; max-width:100%; image-rendering:pixelated;">
        <div id="waQrMsg" class="small mt-2 mb-0"></div>
      </div>
      <div class="modal-footer py-2">
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="waQrRefresh(false)">
          <i class="fas fa-sync-alt me-1"></i>تحديث
        </button>
        <button type="button" class="btn btn-sm btn-outline-warning" onclick="waQrRefresh(true)">
          <i class="fas fa-redo me-1"></i>رمز جديد
        </button>
        <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">إغلاق</button>
      </div>
    </div>
  </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>