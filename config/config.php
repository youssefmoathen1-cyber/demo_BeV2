<?php
/**
 * MMC - Medical Management Center
 * الإصدار: 1.0.0 (نظام متكامل لإدارة العيادات والمستشفيات)
 */

declare(strict_types=1);

// ==========================================
// 1. إعدادات المسارات والبيئة
// ==========================================
if (!defined('APP_ROOT')) {
    // تعديل المسار حسب موقع الملف في مجلد config
    define('APP_ROOT', dirname(__DIR__));
}

if (!defined('BASE_URL')) {
    $scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
    $scriptLower = strtolower($scriptName);
    if (strpos($scriptLower, '/mmc/') === 0) {
        define('BASE_URL', '/MMC');
    } else {
        // Auto-detect from doc root if available
        $docRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
        $appDir = dirname(__DIR__);
        if ($docRoot && strpos($appDir, $docRoot) === 0) {
            $relPath = str_replace('\\', '/', substr($appDir, strlen($docRoot)));
            define('BASE_URL', $relPath ?: '');
        } else {
            define('BASE_URL', '');
        }
    }
}

// ==========================================
// توحيد مسار الطلب: إزالة الشرطات المكررة (//) من رابط الدخول
// يحوّل 301 إلى الرابط النظيف ويحافظ على معاملات الاستعلام
// ==========================================
if (!empty($_SERVER['REQUEST_URI'])
    && in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    $reqPath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
    $cleanPath = preg_replace('#/{2,}#', '/', $reqPath);
    if ($cleanPath !== $reqPath && $cleanPath !== '') {
        $qs = $_SERVER['QUERY_STRING'] ?? '';
        header('Location: ' . $cleanPath . ($qs !== '' ? '?' . $qs : ''), true, 301);
        exit;
    }
}

// ==========================================
// 2. تحميل متغيرات البيئة (.env) أولاً لتتمكن من تخصيص الإعدادات
// ==========================================
require_once __DIR__ . '/env.php';

// هل يتم التحقق من شهادة SSL عند استدعاء واجهة تليجرام؟
// افتراضيًا true (آمن). اضبط TELEGRAM_SSL_VERIFY=false في .env لبيئات التطوير خلف شهادة موقعة ذاتيًا.
if (!function_exists('mmc_ssl_verify')) {
    function mmc_ssl_verify() {
        $v = strtolower((string)(defined('TELEGRAM_SSL_VERIFY') ? TELEGRAM_SSL_VERIFY : (getenv('TELEGRAM_SSL_VERIFY') ?: 'true')));
        return !in_array($v, ['0', 'false', 'off', 'no'], true);
    }
}

// تحميل الأسرار من بيئة معزولة (.env.php) عند وجودها — غير مُدرَجة في المستودع
// يتيح تدوير الأسرار (كلمة قاعدة البيانات وتوكن البوت) دون تعديل الكود المصدري
if (file_exists(__DIR__ . '/.env.php')) {
    require_once __DIR__ . '/.env.php';
}

// ثوابت قاعدة البيانات (قابلة للتخصيص عبر .env)
if (!defined('DB_HOST')) define('DB_HOST', 'localhost');
if (!defined('DB_NAME')) define('DB_NAME', 'be_data');
if (!defined('DB_USER')) define('DB_USER', 'root');
if (!defined('DB_PASS')) define('DB_PASS', '');
if (!defined('DB_CHARSET')) define('DB_CHARSET', 'utf8mb4');

// ==========================================
// 3. الاتصال بقاعدة البيانات أولاً (لتقليل عدد الاتصالات)
// ==========================================
$dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
$options = [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES   => false,
    PDO::ATTR_PERSISTENT         => false,
];

try {
    $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
    $pdo->exec("SET NAMES " . DB_CHARSET . " COLLATE " . DB_CHARSET . "_unicode_ci");
} catch (PDOException $e) {
    error_log("Database Connection Failed: " . $e->getMessage());
    http_response_code(503);
    die("عذراً، حدث خطأ في الاتصال بقاعدة البيانات. يرجى المحاولة لاحقاً.");
}
// ضبط المنطقة الزمنية غير حرج — قد لا يُسمح به على الاستضافة المشتركة فلا نوقف العمل
try {
    $pdo->exec("SET time_zone = '+03:00'");
} catch (Throwable $e) {
    error_log("Timezone set skipped: " . $e->getMessage());
}

// ==========================================
// 4. إعدادات الجلسة (باستخدام الاتصال الرئيسي بدل اتصال مؤقت)
// ==========================================
if (session_status() === PHP_SESSION_NONE) {
    $session_timeout_minutes = 480;
    try {
        $st = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'session_timeout' LIMIT 1");
        $st->execute();
        $v = $st->fetchColumn();
        if ($v !== false && (int)$v > 0) {
            $session_timeout_minutes = (int)$v;
        }
    } catch (Throwable $e) {
        // الاحتفاظ بالقيمة الافتراضية عند أي خطأ
    }
    $session_lifetime = $session_timeout_minutes * 60;

    ini_set('session.cookie_httponly', 1);
    $isHttps = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
        || (($_SERVER['REQUEST_SCHEME'] ?? '') === 'https');
    ini_set('session.cookie_secure', $isHttps ? 1 : 0);
    ini_set('session.cookie_samesite', 'Lax');
    ini_set('session.use_strict_mode', 1);
    ini_set('session.gc_maxlifetime', $session_lifetime);
    ini_set('session.use_only_cookies', 1);

    session_start();
}

// ==========================================
// 5. تحميل الملفات الأساسية للنظام
// ==========================================
require_once APP_ROOT . '/includes/cache.php';
require_once APP_ROOT . '/includes/helpers.php';
require_once APP_ROOT . '/includes/functions.php';
require_once APP_ROOT . '/config/security.php';
require_once APP_ROOT . '/config/permissions.php';
require_once APP_ROOT . '/config/resource_permissions.php';

// ==========================================
// 5. تهيئة مدير الصلاحيات
// ==========================================
if (class_exists('Permissions')) {
    $permissionsManager = new Permissions($pdo);
}
if (class_exists('ResourcePermissions')) {
    $resourcePermissionsManager = new ResourcePermissions($pdo);
}

// ==========================================
// 6. التحقق من تسجيل الدخول وصلاحية الجلسة
// ==========================================
$current_page = basename($_SERVER['PHP_SELF']);
$public_pages = ['login.php', 'logout.php', 'unauthorized.php', '403.php', '404.php', 'install.php'];

// نقطة دخول API عامة (مثل auth/login) تدير مصادقتها بنفسها عبر النواة — لا إعادة توجيه HTML
$isPublicApiEntry = defined('MMC_API_PUBLIC_ENTRY') && MMC_API_PUBLIC_ENTRY;

// صفحة تعريفية عامة (مثل index.php و help.php) — لا تتطلب جلسة، ويُعرَّف العلم قبل استدعاء config
$isPublicLanding = defined('PUBLIC_LANDING_PAGE') && PUBLIC_LANDING_PAGE;

if (!isset($_SESSION['user_id']) && !in_array($current_page, $public_pages) && !$isPublicApiEntry && !$isPublicLanding) {
    // طلبات AJAX/JSON غير المصادقة تُجيب 401 JSON بدل إعادة التوجيه المتكررة لصفحة الدخول
    $wantsJson = (stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false)
        || (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest');
    if ($wantsJson) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['state' => 'unauthorized']);
        exit;
    }
    header('Location: ' . BASE_URL . '/auth/login.php');
    exit;
}

// تحديث بيانات المستخدم في الجلسة مع حماية من انتهاء الصلاحية
if (isset($_SESSION['user_id'])) {
    try {
        $session_timeout = isset($session_lifetime) ? $session_lifetime : 1800;
        if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $session_timeout) {
            session_destroy();
            header('Location: ' . BASE_URL . '/auth/login.php?timeout=1&redirect=' . urlencode($_SERVER['REQUEST_URI'] ?? ''));
            exit;
        }

        // تجنب استعلام DB في كل طلب - نحدث الجلسة كل 60 ثانية فقط
        $lastRefresh = $_SESSION['_user_refresh'] ?? 0;
        if (time() - $lastRefresh > 60) {
            $stmt = $pdo->prepare("
                SELECT u.id, u.username, u.full_name, u.email, u.role_id, u.employee_id, u.style_name,
                       r.role_key, r.role_name_ar
                FROM users u
                LEFT JOIN roles r ON u.role_id = r.id
                WHERE u.id = ? AND u.is_active = 1
            ");
            $stmt->execute([$_SESSION['user_id']]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($user) {
                $_SESSION['username']     = $user['username'];
                $_SESSION['full_name']    = $user['full_name'];
                $_SESSION['email']        = $user['email'];
                $_SESSION['role_id']      = $user['role_id'];
                $_SESSION['role_key']     = $user['role_key'] ?? 'USER';
                $_SESSION['role_name_ar'] = $user['role_name_ar'] ?? 'مستخدم';
                $_SESSION['employee_id']  = $user['employee_id'] ?? null;
                $_SESSION['style_name']   = $user['style_name'] ?? 'hospital';
                $_SESSION['_user_refresh'] = time();
            } else {
                session_destroy();
                header('Location: ' . BASE_URL . '/logout.php?invalid=1');
                exit;
            }
        }
        $_SESSION['last_activity'] = time();

        // تحميل الصلاحيات، مع إعادة التحميل كل 60 ثانية لضمان تفعيل التغييرات
        $permsLoadedAt = $_SESSION['_perms_loaded_at'] ?? 0;
        if (!isset($_SESSION['user_permissions']) || empty($_SESSION['user_permissions']) || (time() - $permsLoadedAt) > 60) {
            if (isset($permissionsManager)) {
                $_SESSION['user_permissions'] = $permissionsManager->getUserEffectivePermissions($_SESSION['user_id']);
                $_SESSION['_perms_loaded_at'] = time();
            }
        }
    } catch (Exception $e) {
        error_log("Session Update Error: " . $e->getMessage());
    }
}

// ==========================================
// 7. تسجيل الجلسة في قاعدة البيانات (كل 120 ثانية فقط)
// ==========================================
if (isset($_SESSION['user_id']) && (!isset($_SESSION['_session_db_write']) || time() - $_SESSION['_session_db_write'] > 120)) {
    try {
        $sid = session_id();
        $uid = (int)$_SESSION['user_id'];
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        $payload = session_encode() ?: '';
        $stmt = $pdo->prepare("REPLACE INTO sessions (id, user_id, ip_address, user_agent, payload, last_activity) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->execute([$sid, $uid, $ip, $ua, $payload, time()]);
        $_SESSION['_session_db_write'] = time();
    } catch (Exception $e) {
        error_log("Session DB Write Error: " . $e->getMessage());
    }
}

// ==========================================
// 7.5 إجبار تغيير كلمة المرور المؤقتة
// ==========================================
if (!empty($_SESSION['must_change_password'])) {
    $allowedDuringForcedChange = [
        'change_password.php', 'logout.php', 'login.php',
        'keepalive.php', 'check_session.php', 'refresh_session.php',
    ];
    if (!in_array($current_page, $allowedDuringForcedChange, true)) {
        header('Location: ' . BASE_URL . '/auth/change_password.php');
        exit;
    }
}

// ==========================================
// 8. CSRF Middleware - حماية جميع نقاط POST
// ==========================================
function enforceCsrfToken() {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return true;

    $public_pages = ['login.php', 'logout.php', 'unauthorized.php', '403.php', '404.php', 'install.php'];
    if (in_array(basename($_SERVER['PHP_SELF']), $public_pages)) return true;

    $token = $_POST['csrf_token'] ?? '';
    if (empty($token)) {
        $headers = function_exists('getallheaders') ? getallheaders() : [];
        foreach ($headers as $headerName => $headerValue) {
            if (strtolower($headerName) === 'x-csrf-token') {
                $token = $headerValue;
                break;
            }
        }
        if (empty($token)) {
            $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        }
    }

    $csrfValid = false;
    if (!empty($token) && isset($_SESSION['csrf_token'])) {
        foreach (explode(',', $token) as $part) {
            if (hash_equals($_SESSION['csrf_token'], trim($part))) {
                $csrfValid = true;
                break;
            }
        }
    }
    if (!$csrfValid) {
        http_response_code(403);
        $errorMsg = 'فشل التحقق من صحة الطلب. يرجى تحديث الصفحة والمحاولة مرة أخرى.';
        if (strpos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false) {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'message' => $errorMsg]);
        } else {
            die($errorMsg);
        }
        exit;
    }
    return true;
}

// تهيئة CSRF token إن لم يكن موجوداً
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// تفعيل حماية CSRF لجميع طلبات POST
// استثناء نقطة دخول API: جلسة الـAPI قراءة فقط، والكتابة عبر توكن Bearer محصّنة
// ضد CSRF بطبيعتها (لا كوكي يُرفَق تلقائياً) — فالحماية النموذجية هنا لا معنى لها
if (!defined('MMC_API_ENTRY')) {
    enforceCsrfToken();
}

// ==========================================
// 9. دوال أمنية ومساعدة (متوافقة مع النظام القديم)
// ==========================================


/** تنظيف المدخلات لمنع XSS */
function sanitizeInput($data, $allowHTML = false) { 
    if (is_array($data)) {
        return array_map(fn($item) => sanitizeInput($item, $allowHTML), $data);
    }
    
    $data = trim($data);
    $data = stripslashes($data);
    
    if ($allowHTML) {
        return htmlspecialchars($data, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    
    return htmlspecialchars(strip_tags($data), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// ==========================================
// 10. إعدادات عامة للنظام
// ==========================================
date_default_timezone_set('Asia/Damascus');
mb_internal_encoding('UTF-8');
ini_set('default_charset', 'UTF-8');
error_reporting(E_ALL);
// إخفاء الأخطاء في الإنتاج مع سجل يتحمّل عدم قابلية الكتابة على الاستضافة المشتركة
ini_set('display_errors', 0);
ini_set('log_errors', 1);

// اختيار مسار سجل قابل للكتابة — محاولة إنشاء logs/ وإلا السقوط لسجل PHP الافتراضي
$logDir = APP_ROOT . '/logs';
if (is_dir($logDir) && is_writable($logDir)) {
    ini_set('error_log', $logDir . '/php_errors.log');
} elseif (@mkdir($logDir, 0755, true) && is_writable($logDir)) {
    ini_set('error_log', $logDir . '/php_errors.log');
} else {
    ini_set('error_log', '/tmp/php_errors.log');
    error_log('MMC: logs directory not writable, using default PHP error log at /tmp/php_errors.log');
}
