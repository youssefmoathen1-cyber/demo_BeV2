<?php
// api/v1/index.php
/**
 * نقطة الدخول الموحدة لـ API الإصدار الأول
 * المصادقة: جلسة النظام أو توكن Bearer — ومسار auth/login عام للجميع
 */
declare(strict_types=1);

require_once __DIR__ . '/lib/ApiResponse.php';

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

// 1) تحديد المسار أولاً: ?route= ثم PATH_INFO ثم REQUEST_URI بعد قاعدة السكربت
if (!empty($_GET['route'])) {
    $path = (string)$_GET['route'];
} elseif (!empty($_SERVER['PATH_INFO'])) {
    $path = $_SERVER['PATH_INFO'];
} else {
    $uri  = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $base = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
    if ($base !== '' && str_starts_with($uri, $base)) {
        $uri = substr($uri, strlen($base));
    }
    $path = $uri;
}

$path = trim(rawurldecode($path), "/ \t");

// تعريف نقطة دخول API مبكراً: يعفي من وسيط CSRF النموذجي في config
// (الجلسة هنا للقراءة فقط، والكتابة تتطلب توكن Bearer لا يُرفَق تلقائياً)
define('MMC_API_ENTRY', true);

// حماية من المحارف غير المتوقعة في المسار
if ($path !== '' && !preg_match('~^[A-Za-z0-9/_-]+$~', $path)) {
    ApiResponse::send(400, ApiResponse::error(400, 'مسار غير صالح'));
    exit;
}

// 2) الجلسة ثم بوابة الدخول — مسار auth/login وحده عام
if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.cookie_httponly', '1');
    ini_set('session.use_strict_mode', '1');
    session_start();
}

$isPublicRoute = ($path === 'auth/login');

if ($isPublicRoute) {
    // يسمح لـ config/config.php بمرور الضيوف دون إعادة توجيه — المصادقة بيد نواتنا
    define('MMC_API_PUBLIC_ENTRY', true);
}

if (!isset($_SESSION['user_id']) && !$isPublicRoute) {
    ApiResponse::send(401, ApiResponse::error(401, 'مطلوب تسجيل دخول أو توكن Bearer'));
    exit;
}

// 3) المستخدم مصادق أو المسار عام: تُضمَّن سلسلة الإعدادات بأمان
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/lib/JwtService.php';
require_once __DIR__ . '/lib/ApiAuthException.php';
require_once __DIR__ . '/lib/ApiRouter.php';
require_once __DIR__ . '/resources/auth.php';
require_once __DIR__ . '/resources/patients.php';
require_once __DIR__ . '/resources/invoices.php';
require_once __DIR__ . '/lib/ApiKernel.php';

// 4) الترويسات بمفاتيح صغيرة الحروف (مع دعم بروكسيات Apache)
$headers = [];
foreach ($_SERVER as $key => $val) {
    if (strpos($key, 'HTTP_') === 0) {
        $headers[str_replace('_', '-', strtolower(substr($key, 5)))] = $val;
    }
}
if (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
    $headers['authorization'] = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
}

// 5) حمولة JSON لطلبات الكتابة
$body = [];
if (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
    $raw = file_get_contents('php://input');
    if (is_string($raw) && trim($raw) !== '') {
        // تسامح مع BOM الذي تضيفه بعض الأدوات قبل UTF-8
        $decoded = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $raw), true);
        if (!is_array($decoded)) {
            ApiResponse::send(400, ApiResponse::error(400, 'جسم الطلب يجب أن يكون JSON صالحاً'));
            exit;
        }
        $body = $decoded;
    }
}

global $pdo;
$kernel = new ApiKernel($pdo);
[$code, $envelope] = $kernel->handle($method, $path, $_GET, null, $headers, $body);
ApiResponse::send($code, $envelope);
