<?php
// api/v1/resources/auth.php
/**
 * مصادقة API: إصدار توكنات JWT ببيانات الدخول نفسها المستخدمة في الواجهة،
 * مع إعادة استخدام آليتي الحماية ذاتهما: قفل الحساب بعد المحاولات الفاشلة
 * وخنق IP عبر جدول login_throttles (منطق مطابق لـ auth/login.php).
 */

// ثوابت الخنق ذاتها المعرفة في auth/login.php — بحراس لتفادي التعارض إن تضمن الملفان معاً
if (!defined('LOGIN_MAX_ATTEMPTS')) define('LOGIN_MAX_ATTEMPTS', 10);
if (!defined('LOGIN_WINDOW_SEC'))   define('LOGIN_WINDOW_SEC', 900);
if (!defined('LOGIN_BLOCK_SEC'))    define('LOGIN_BLOCK_SEC', 900);

/** هل عنوان IP محظور حالياً؟ (نسخة مطابقة لمنطق getIpThrottle) */
function api_ip_throttle_blocked($pdo, string $ip): bool
{
    try {
        $stmt = $pdo->prepare("SELECT blocked_until FROM login_throttles WHERE ip_address = ?");
        $stmt->execute([$ip]);
        $until = $stmt->fetchColumn();
        return $until !== false && $until !== null && strtotime((string)$until) > time();
    } catch (PDOException $e) {
        error_log('API throttle check: ' . $e->getMessage());
        return false; // عطل البنية لا يقفل المستخدمين الشرعيين
    }
}

/** تسجيل محاولة فاشلة لعنوان IP مع تفعيل الحظر عند تجاوز الحد */
function api_ip_register_failure($pdo, string $ip): void
{
    try {
        $now  = date('Y-m-d H:i:s');
        $stmt = $pdo->prepare("SELECT attempts, first_attempt FROM login_throttles WHERE ip_address = ?");
        $stmt->execute([$ip]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            $pdo->prepare("INSERT INTO login_throttles (ip_address, attempts, first_attempt, blocked_until) VALUES (?, 1, ?, NULL)")
                ->execute([$ip, $now]);
            return;
        }
        if ($row['first_attempt'] && (time() - strtotime($row['first_attempt'])) >= LOGIN_WINDOW_SEC) {
            $pdo->prepare("UPDATE login_throttles SET attempts = 1, first_attempt = ?, blocked_until = NULL WHERE ip_address = ?")
                ->execute([$now, $ip]);
            return;
        }
        $attempts     = (int)$row['attempts'] + 1;
        $blockedUntil = ($attempts >= LOGIN_MAX_ATTEMPTS) ? date('Y-m-d H:i:s', time() + LOGIN_BLOCK_SEC) : null;
        $pdo->prepare("UPDATE login_throttles SET attempts = ?, blocked_until = ? WHERE ip_address = ?")
            ->execute([$attempts, $blockedUntil, $ip]);
    } catch (PDOException $e) {
        error_log('API throttle register: ' . $e->getMessage());
    }
}

/** تصفير عدّاد العنوان بعد نجاح الدخول */
function api_ip_reset($pdo, string $ip): void
{
    try {
        $pdo->prepare("DELETE FROM login_throttles WHERE ip_address = ?")->execute([$ip]);
    } catch (PDOException $e) {
        error_log('API throttle reset: ' . $e->getMessage());
    }
}

/**
 * POST auth/login — يصدر توكن Bearer صالحاً 24 ساعة
 * توقيع الموحد: fn($pdo, array $routeParams, array $input, array $ctx): [code, envelope]
 * @param JwtService|null $jwt يُحقن من النواة (وقت التشغيل والاختبارات)
 */
function api_auth_login($pdo, array $routeParams, array $input, array $ctx, ?JwtService $jwt = null): array
{
    if ($jwt === null) {
        $jwt = JwtService::fromEnv();
    }
    if ($jwt === null) {
        return [503, ApiResponse::error(503, 'لم يتم ضبط JWT_SECRET في البيئة — خدمة التوكنات معطلة')];
    }

    $username = trim((string)($input['username'] ?? ''));
    $password = (string)($input['password'] ?? '');
    if ($username === '' || $password === '') {
        return [400, ApiResponse::error(400, 'اسم المستخدم وكلمة المرور مطلوبان', [
            'username' => $username === '' ? 'مطلوب' : null,
            'password' => $password === '' ? 'مطلوب' : null,
        ])];
    }

    // خنق IP كما في الواجهة تماماً
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    if (api_ip_throttle_blocked($pdo, $ip)) {
        return [429, ApiResponse::error(429, 'محاولات دخول كثيرة من هذا العنوان. أعد المحاولة لاحقاً')];
    }

    // نفس استعلام الواجهة: حساب نشط فقط
    $stmt = $pdo->prepare("
        SELECT id, username, password, full_name, role_id,
               login_attempts, must_change_password
        FROM users WHERE username = ? AND is_active = 1 LIMIT 1
    ");
    $stmt->execute([$username]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    // رسالة موحدة لعدم كشف وجود الحساب أو سبب الرفض
    $genericFail = [401, ApiResponse::error(401, 'بيانات الدخول غير صحيحة')];

    if (!$user) {
        api_ip_register_failure($pdo, $ip);
        usleep(300000); // تعمية طفيفة ضد هجمات التوقيت والتخمين
        return $genericFail;
    }

    // قفل الحساب بعد تجاوز المحاولات (كما في الواجهة)
    if ((int)($user['login_attempts'] ?? 0) >= 5) {
        return $genericFail;
    }

    if (!password_verify($password, (string)$user['password'])) {
        $upd = $pdo->prepare("UPDATE users SET login_attempts = login_attempts + 1 WHERE id = ?");
        $upd->execute([$user['id']]);
        api_ip_register_failure($pdo, $ip);
        return $genericFail;
    }

    if ((int)($user['must_change_password'] ?? 0) === 1) {
        return [403, ApiResponse::error(403, 'يجب تغيير كلمة المرور المؤقتة عبر الواجهة قبل استخدام الـ API')];
    }

    $upd = $pdo->prepare("UPDATE users SET last_login = NOW(), login_attempts = 0 WHERE id = ?");
    $upd->execute([$user['id']]);
    api_ip_reset($pdo, $ip);

    $token = $jwt->issue((int)$user['id'], (string)$user['username']);

    return [200, ApiResponse::success([
        'token_type' => 'Bearer',
        'token'      => $token['token'],
        'expires_in' => $token['expires_in'],
        'expires_at' => $token['expires_at'],
        'user'       => [
            'id'        => (int)$user['id'],
            'username'  => $user['username'],
            'full_name' => $user['full_name'],
            'role_id'   => isset($user['role_id']) && $user['role_id'] !== null ? (int)$user['role_id'] : null,
        ],
    ], 'تم تسجيل الدخول')];
}

/** GET auth/me — بطاقة الهوية للمصادق حالياً (جلسة أو توكن) */
function api_auth_me($pdo, array $routeParams, array $input, array $ctx): array
{
    $u = is_array($ctx['user'] ?? null) ? $ctx['user'] : [];
    $fallbackId = isset($ctx['user_id']) && $ctx['user_id'] !== null ? (int)$ctx['user_id'] : (isset($u['id']) ? (int)$u['id'] : null);

    return [200, ApiResponse::success([
        'id'          => $fallbackId,
        'username'    => $u['username'] ?? ($_SESSION['username'] ?? null),
        'full_name'   => $u['full_name'] ?? ($_SESSION['full_name'] ?? null),
        'role_key'    => $u['role_key'] ?? ($ctx['role_key'] ?? ($_SESSION['role_key'] ?? null)),
        'employee_id' => $u['employee_id'] ?? ($ctx['employee_id'] ?? null),
        'auth_via'    => $ctx['auth_via'] ?? 'unknown',
    ])];
}
