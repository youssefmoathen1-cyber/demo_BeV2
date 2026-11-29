<?php
session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/permissions.php';

// التحقق من وجود اتصال بقاعدة البيانات
if (!isset($pdo)) {
    die("خطأ في الاتصال بقاعدة البيانات");
}


// ====== تحديد المعدل حسب IP (حماية من القوة الغاشمة الموزعة) ======
define('LOGIN_MAX_ATTEMPTS', 10);      // عدد المحاولات المسموحة لكل نافذة
define('LOGIN_WINDOW_SEC', 900);        // النافذة الزمنية: 15 دقيقة
define('LOGIN_BLOCK_SEC', 900);         // مدة الحظر عند تجاوز الحد: 15 دقيقة

/**
 * يتحقق من حالة حظر عنوان IP.
 * @return array ['blocked'=>bool, 'wait'=>int ثوانٍ متبقية]
 */
function getIpThrottle(PDO $pdo, string $ip): array
{
    $stmt = $pdo->prepare("SELECT attempts, first_attempt, blocked_until FROM login_throttles WHERE ip_address = ?");
    $stmt->execute([$ip]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['blocked' => false, 'wait' => 0];
    }
    if (!empty($row['blocked_until']) && strtotime($row['blocked_until']) > time()) {
        return ['blocked' => true, 'wait' => max(0, strtotime($row['blocked_until']) - time())];
    }
    // إعادة تعيين إن انتهت النافذة
    if ($row['first_attempt'] && (time() - strtotime($row['first_attempt'])) >= LOGIN_WINDOW_SEC) {
        $pdo->prepare("DELETE FROM login_throttles WHERE ip_address = ?")->execute([$ip]);
        return ['blocked' => false, 'wait' => 0];
    }
    return ['blocked' => false, 'wait' => 0];
}

/**
 * يسجّل محاولة فاشلة لعنوان IP ويفعل الحظر عند تجاوز الحد.
 */
function registerFailedIp(PDO $pdo, string $ip): void
{
    $stmt = $pdo->prepare("SELECT attempts, first_attempt FROM login_throttles WHERE ip_address = ?");
    $stmt->execute([$ip]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $now = date('Y-m-d H:i:s');

    if (!$row) {
        $pdo->prepare("INSERT INTO login_throttles (ip_address, attempts, first_attempt, blocked_until) VALUES (?, 1, ?, NULL)")
            ->execute([$ip, $now]);
        return;
    }
    // نافذة جديدة؟
    if ($row['first_attempt'] && (time() - strtotime($row['first_attempt'])) >= LOGIN_WINDOW_SEC) {
        $pdo->prepare("UPDATE login_throttles SET attempts = 1, first_attempt = ?, blocked_until = NULL WHERE ip_address = ?")
            ->execute([$now, $ip]);
        return;
    }
    $attempts = (int)$row['attempts'] + 1;
    $blockedUntil = ($attempts >= LOGIN_MAX_ATTEMPTS) ? date('Y-m-d H:i:s', time() + LOGIN_BLOCK_SEC) : null;
    $pdo->prepare("UPDATE login_throttles SET attempts = ?, blocked_until = ? WHERE ip_address = ?")
        ->execute([$attempts, $blockedUntil, $ip]);
}

/**
 * يعيد تعيين عدّاد المحاولات الفاشلة لعنوان IP عند النجاح.
 */
function resetIpThrottle(PDO $pdo, string $ip): void
{
    $pdo->prepare("DELETE FROM login_throttles WHERE ip_address = ?")->execute([$ip]);
}

// إذا كان المستخدم مسجل الدخول بالفعل، توجيهه للوحة التحكم
if (isset($_SESSION['user_id'])) {
    header("Location: ../pages/dashboard/dashboard.php");
    exit;
}

$error = '';
$username = '';

// CSRF protection for login
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    // Validate CSRF token
    $submittedToken = $_POST['csrf_token'] ?? '';
    if (empty($submittedToken) || !hash_equals($_SESSION['csrf_token'], $submittedToken)) {
        $logLine = json_encode([
            't'      => date('Y-m-d H:i:s'),
            'ip'     => $_SERVER['REMOTE_ADDR'] ?? '',
            'ua'     => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 120),
            'sid'    => session_id(),
            'cookie' => !empty($_COOKIE[session_name()]),
            'post_token_len' => strlen($submittedToken),
            'sess_token_set' => isset($_SESSION['csrf_token']),
        ], JSON_UNESCAPED_UNICODE) . PHP_EOL;
        @file_put_contents(__DIR__ . '/../logs/login_csrf_fail.log', $logLine, FILE_APPEND);
        $error = 'فشل التحقق من صحة الطلب. يرجى تحديث الصفحة.';
    } else {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $clientIp = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';

    // تحديد المعدل حسب IP (القوة الغاشمة الموزعة)
    $throttle = getIpThrottle($pdo, $clientIp);
    if ($throttle['blocked']) {
        $error = "محاولات دخول كثيرة من هذا العنوان. يرجى المحاولة بعد " . ceil($throttle['wait'] / 60) . " دقيقة";
    } else {
    if (empty($username) || empty($password)) {
        $error = "يرجى إدخال اسم المستخدم وكلمة المرور";
    } else {
        try {
            $stmt = $pdo->prepare("
                SELECT u.*, e.first_name, e.last_name 
                FROM users u 
                LEFT JOIN employees e ON u.employee_id = e.id 
                WHERE u.username = ? AND u.is_active = 1
            ");
            $stmt->execute([$username]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($user) {
                $now = time();
                $lockedUntil = !empty($user['locked_until']) ? strtotime($user['locked_until']) : 0;

                // الحساب محظور حالياً؟
                if ($lockedUntil > $now) {
                    $waitMin = ceil(($lockedUntil - $now) / 60);
                    $error = "تم حظر الحساب مؤقتاً بسبب كثرة المحاولات الخاطئة. يرجى المحاولة بعد $waitMin دقيقة";

                } else {
                    // انتهت مدة الحظر (أو لم تُسجَّل من قبل) => تصفير العداد والسماح بالمحاولة
                    if ($lockedUntil > 0) {
                        $pdo->prepare("UPDATE users SET login_attempts = 0, locked_until = NULL WHERE id = ?")
                            ->execute([$user['id']]);
                        $user['login_attempts'] = 0; // تحديث القيمة بعد التصفير لئلا تُحسب من العداد القديم
                    }

                    $login_success = password_verify($password, $user['password']);

                    if ($login_success) {
                        // Check if 2FA is enabled for this user
                        if (!empty($user['two_factor_enabled']) && !empty($user['two_factor_secret'])) {
                            // Store partial session for 2FA verification
                            $_SESSION['pending_2fa_user_id'] = $user['id'];
                            $_SESSION['pending_2fa_username'] = $user['username'];
                            $_SESSION['pending_2fa_role_id'] = $user['role_id'];
                            $_SESSION['pending_2fa_language'] = $user['language'] ?? 'ar';
                            $_SESSION['pending_2fa_first_name'] = $user['first_name'] ?? '';
                            $_SESSION['pending_2fa_last_name'] = $user['last_name'] ?? '';
                            $_SESSION['pending_2fa_employee_id'] = $user['employee_id'] ?? null;
                            $_SESSION['pending_2fa_style_name'] = $user['style_name'] ?? 'hospital';
                            $_SESSION['pending_2fa_ip'] = $_SERVER['REMOTE_ADDR'];
                            $_SESSION['pending_2fa_ua'] = $_SERVER['HTTP_USER_AGENT'];
                            $_SESSION['pending_2fa_must_change'] = (int)($user['must_change_password'] ?? 0);
                            $_SESSION['pending_2fa_redirect'] = $_GET['redirect'] ?? '';
                            
                            resetIpThrottle($pdo, $clientIp);
                            
                            header('Location: verify_2fa.php');
                            exit;
                        }
                        
                        $updateStmt = $pdo->prepare("
                            UPDATE users SET
                            last_login = NOW(),
                            login_attempts = 0,
                            locked_until = NULL
                            WHERE id = ?
                        ");
                        $updateStmt->execute([$user['id']]);
                        resetIpThrottle($pdo, $clientIp);

                        $_SESSION['user_id'] = $user['id'];
                        $_SESSION['username'] = $user['username'];
                        $_SESSION['role_id'] = $user['role_id'];
                        $_SESSION['language'] = $user['language'] ?? 'ar';
                        $_SESSION['first_name'] = $user['first_name'] ?? '';
                        $_SESSION['last_name'] = $user['last_name'] ?? '';
                        $_SESSION['employee_id'] = $user['employee_id'] ?? null;
                        $_SESSION['style_name'] = $user['style_name'] ?? 'hospital';
                        $_SESSION['ip_address'] = $_SERVER['REMOTE_ADDR'];
                        $_SESSION['user_agent'] = $_SERVER['HTTP_USER_AGENT'];
                        $_SESSION['login_time'] = time();
                        $_SESSION['must_change_password'] = (int)($user['must_change_password'] ?? 0);

                        // إجبار المستخدم على تغيير كلمة المرور المؤقتة قبل أي شيء آخر
                        if (!empty($_SESSION['must_change_password'])) {
                            header('Location: change_password.php');
                            exit;
                        }

                        // إعادة التوجيه لوجهة الأصل إن وُجدت (بعد انتهاء الجلسة) — مع منع إعادة التوجيه المفتوح
                        $redirect = $_GET['redirect'] ?? '';
                        if ($redirect !== '' && strpos($redirect, '/') === 0 && strpos($redirect, '//') === false && !preg_match('#^[a-z]+://#i', $redirect)) {
                            header('Location: ' . $redirect);
                        } else {
                            header('Location: ../pages/dashboard/dashboard.php');
                        }
                        exit;

                    } else {
                        $attempts = $user['login_attempts'] + 1;
                        if ($attempts >= 5) {
                            // تجاوز الحد => حظر لمدة 15 دقيقة (يُعاد تفعيله تلقائياً بعد انتهاء المدة)
                            $blockUntil = date('Y-m-d H:i:s', $now + 900);
                            $pdo->prepare("UPDATE users SET login_attempts = ?, locked_until = ?, last_failed_login = NOW() WHERE id = ?")
                                ->execute([$attempts, $blockUntil, $user['id']]);
                            $error = "تم حظر الحساب لمدة 15 دقيقة بسبب تجاوز عدد المحاولات المسموح بها.";
                        } else {
                            $pdo->prepare("UPDATE users SET login_attempts = ?, last_failed_login = NOW() WHERE id = ?")
                                ->execute([$attempts, $user['id']]);
                            registerFailedIp($pdo, $clientIp);

                            $remainingAttempts = 5 - $attempts;
                            $error = "اسم المستخدم أو كلمة المرور غير صحيحة. لديك " . $remainingAttempts . " محاولات متبقية";
                        }
                    }
                }
            } else {
                $error = "اسم المستخدم أو كلمة المرور غير صحيحة";
                registerFailedIp($pdo, $clientIp);
            }
            
        } catch (PDOException $e) {
            error_log("Login error: " . $e->getMessage());
            $error = "حدث خطأ في النظام. يرجى المحاولة لاحقاً.";
        }
        }
    }
    }
}
?>

<!DOCTYPE html>
<html lang="ar" dir="ltr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="تسجيل الدخول إلى نظام إدارة العيادة الطبية MMC ClinicFlow لمتابعة المواعيد والمرضى والفواتير والتقارير من مكان واحد.">
    <title>تسجيل الدخول</title>
    <link href="../assets/css/bootstrap.rtl.min.css" rel="stylesheet" media="print" onload="this.media='all'">
    <link href="../assets/css/all.min.css" rel="stylesheet" media="print" onload="this.media='all'">
    <link href="../assets/css/custom.css" rel="stylesheet">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700&display=swap" rel="stylesheet" media="print" onload="this.media='all'">
    <style>body { font-family: var(--font-family-primary); }</style>
    <style>
        /* =========================================
           المتغيرات الأساسية والألوان
           ========================================= */
        :root {
            --primary-start: #667eea;
            --primary-end: #764ba2;
            --accent-cyan: #00d4ff;
            --sky-blue: #38bdf8;
            --accent-pink: #ff6b9d;
            --dental-blue: #2c7da0;
            --dental-light: #61a5c2;
            --dental-white: #e9f5ff;
            --glass-bg: rgba(255, 255, 255, 0.12);
            --glass-border: rgba(255, 255, 255, 0.25);
            --glass-shadow: 0 8px 32px rgba(0, 0, 0, 0.2);
            --text-primary: #ffffff;
            --text-secondary: rgba(255, 255, 255, 0.85);
            --input-bg: rgba(255, 255, 255, 0.15);
            --input-focus: rgba(255, 255, 255, 0.25);
            --transition-smooth: cubic-bezier(0.4, 0, 0.2, 1);
        }

        /* =========================================
           إعدادات الصفحة الأساسية
           ========================================= */
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: var(--font-family-primary);
            background: linear-gradient(135deg, #1a1a2e 0%, #16213e 50%, #0f3460 100%);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
            overflow: hidden;
            position: relative;
            opacity: 0;
            animation: pageEntrance 0.8s var(--transition-smooth) forwards;
        }

        @keyframes pageEntrance {
            to { opacity: 1; }
        }

        @keyframes pageExit {
            to { 
                opacity: 0; 
                transform: scale(0.95) translateY(20px);
                filter: blur(4px);
            }
        }

        .page-exiting {
            animation: pageExit 0.7s var(--transition-smooth) forwards;
            pointer-events: none;
        }

        /* =========================================
           خلفية Canvas للجزيئات
           ========================================= */
        #particles-canvas {
            position: fixed;
            top: 0;
            right: 0;
            width: 100%;
            height: 100%;
            z-index: 0;
            pointer-events: none;
        }

        /* =========================================
           🦷 رموز الأسنان المتطايرة
           ========================================= */
        .floating-dental-icons {
            position: fixed;
            top: 0;
            right: 0;
            width: 100%;
            height: 100%;
            z-index: 1;
            pointer-events: none;
            overflow: hidden;
        }

        .dental-icon {
            position: absolute;
            font-size: var(--font-size-xxl);
            opacity: 0;
            animation: floatDentalIcon 12s infinite ease-in-out;
            filter: drop-shadow(0 0 5px rgba(102, 126, 234, 0.5));
            z-index: 1;
        }

        /* ألوان متنوعة للأسنان */
        .dental-icon-1 { color: rgba(102, 126, 234, 0.7); }
        .dental-icon-2 { color: rgba(79, 172, 254, 0.7); }
        .dental-icon-3 { color: rgba(0, 212, 255, 0.7); }
        .dental-icon-4 { color: rgba(255, 107, 157, 0.6); }
        .dental-icon-5 { color: rgba(118, 75, 162, 0.7); }

        @keyframes floatDentalIcon {
            0% {
                transform: translateY(100vh) rotate(0deg) scale(0.8);
                opacity: 0;
            }
            10% {
                opacity: 0.6;
            }
            50% {
                opacity: 0.8;
                transform: translateY(50vh) rotate(180deg) scale(1);
            }
            90% {
                opacity: 0.4;
            }
            100% {
                transform: translateY(-20vh) rotate(360deg) scale(0.6);
                opacity: 0;
            }
        }

        /* رموز أسنان إضافية مع حركات مختلفة */
        .dental-icon-slow {
            animation-duration: 18s;
        }

        .dental-icon-fast {
            animation-duration: 8s;
        }

        .dental-icon-rotate-reverse {
            animation: floatDentalIconReverse 14s infinite ease-in-out;
        }

        @keyframes floatDentalIconReverse {
            0% {
                transform: translateY(100vh) rotate(0deg) scale(0.8);
                opacity: 0;
            }
            10% {
                opacity: 0.6;
            }
            50% {
                opacity: 0.8;
                transform: translateY(50vh) rotate(-180deg) scale(1);
            }
            90% {
                opacity: 0.4;
            }
            100% {
                transform: translateY(-20vh) rotate(-360deg) scale(0.6);
                opacity: 0;
            }
        }

        /* رموز أسنان تتحرك بشكل جانبي */
        .dental-icon-swirl {
            animation: floatDentalSwirl 15s infinite ease-in-out;
        }

        @keyframes floatDentalSwirl {
            0% {
                transform: translateY(100vh) translateX(0) rotate(0deg);
                opacity: 0;
            }
            20% {
                opacity: 0.5;
            }
            50% {
                transform: translateY(50vh) translateX(50px) rotate(180deg);
                opacity: 0.8;
            }
            80% {
                transform: translateY(20vh) translateX(-30px) rotate(270deg);
                opacity: 0.5;
            }
            100% {
                transform: translateY(-20vh) translateX(0) rotate(360deg);
                opacity: 0;
            }
        }

        /* رموز أسنان متأرجحة */
        .dental-icon-swing {
            animation: floatDentalSwing 20s infinite ease-in-out;
        }

        @keyframes floatDentalSwing {
            0% {
                transform: translateY(100vh) rotate(0deg);
                opacity: 0;
            }
            15% {
                opacity: 0.5;
            }
            40% {
                transform: translateY(60vh) rotate(15deg);
                opacity: 0.7;
            }
            70% {
                transform: translateY(30vh) rotate(-15deg);
                opacity: 0.6;
            }
            100% {
                transform: translateY(-20vh) rotate(0deg);
                opacity: 0;
            }
        }

        /* =========================================
           رموز طبية إضافية (أدوات الأسنان)
           ========================================= */
        .dental-tools {
            position: fixed;
            top: 0;
            right: 0;
            width: 100%;
            height: 100%;
            z-index: 1;
            pointer-events: none;
        }

        .dental-tool {
            position: absolute;
            font-size: var(--font-size-xxl);
            opacity: 0;
            animation: floatDentalTool 10s infinite linear;
            filter: drop-shadow(0 0 3px rgba(0, 212, 255, 0.4));
        }

        .tool-1 { color: rgba(0, 212, 255, 0.6); }
        .tool-2 { color: rgba(102, 126, 234, 0.6); }
        .tool-3 { color: rgba(255, 107, 157, 0.6); }

        @keyframes floatDentalTool {
            0% {
                transform: translateX(-100px) rotate(0deg);
                opacity: 0;
            }
            20% {
                opacity: 0.5;
            }
            50% {
                transform: translateX(50vw) rotate(90deg);
                opacity: 0.7;
            }
            80% {
                opacity: 0.3;
            }
            100% {
                transform: translateX(100vw) rotate(180deg);
                opacity: 0;
            }
        }

        /* =========================================
           العناصر العائمة الخلفية (الرموز الطبية)
           ========================================= */
        .floating-shapes {
            position: fixed;
            top: 0;
            right: 0;
            width: 100%;
            height: 100%;
            z-index: 1;
            pointer-events: none;
            overflow: hidden;
        }

        .floating-shape {
            position: absolute;
            font-size: var(--font-size-xxl);
            color: rgba(255, 255, 255, 0.08);
            animation: floatShape 20s infinite ease-in-out;
            filter: blur(0.5px);
        }

        .floating-shape:nth-child(1) { top: 10%; right: 10%; animation-delay: 0s; font-size: var(--font-size-xxl); }
        .floating-shape:nth-child(2) { top: 20%; left: 15%; animation-delay: -5s; font-size: var(--font-size-xxl); }
        .floating-shape:nth-child(3) { bottom: 15%; right: 20%; animation-delay: -10s; font-size: var(--font-size-xxl); }
        .floating-shape:nth-child(4) { bottom: 25%; left: 10%; animation-delay: -15s; font-size: var(--font-size-xxl); }
        .floating-shape:nth-child(5) { top: 50%; right: 5%; animation-delay: -7s; font-size: var(--font-size-xxl); }
        .floating-shape:nth-child(6) { top: 70%; left: 25%; animation-delay: -12s; font-size: var(--font-size-xxl); }

        @keyframes floatShape {
            0%, 100% { 
                transform: translateY(0) rotate(0deg) scale(1); 
                opacity: 0.1;
            }
            25% { 
                transform: translateY(-30px) rotate(90deg) scale(1.1); 
                opacity: 0.2;
            }
            50% { 
                transform: translateY(-60px) rotate(180deg) scale(1); 
                opacity: 0.15;
            }
            75% { 
                transform: translateY(-30px) rotate(270deg) scale(0.95); 
                opacity: 0.2;
            }
        }

        /* توهج خلفي إضافي */
        .glow-orb {
            position: fixed;
            border-radius: 50%;
            filter: blur(80px);
            z-index: 0;
            animation: pulseGlow 8s infinite alternate;
        }

        .glow-orb-1 {
            width: 400px;
            height: 400px;
            background: radial-gradient(circle, rgba(102, 126, 234, 0.4), transparent 70%);
            top: -100px;
            left: -100px;
        }

        .glow-orb-2 {
            width: 350px;
            height: 350px;
            background: radial-gradient(circle, rgba(118, 75, 162, 0.35), transparent 70%);
            bottom: -80px;
            right: -80px;
            animation-delay: -4s;
        }

        .glow-orb-3 {
            width: 250px;
            height: 250px;
            background: radial-gradient(circle, rgba(0, 212, 255, 0.25), transparent 70%);
            top: 50%;
            right: 10%;
            animation-delay: -2s;
        }

        @keyframes pulseGlow {
            from { 
                opacity: 0.5; 
                transform: scale(1);
            }
            to { 
                opacity: 0.8; 
                transform: scale(1.1);
            }
        }

        /* =========================================
           حاوية تسجيل الدخول - تأثير الزجاج
           ========================================= */
        .login-container {
            position: relative;
            z-index: 10;
            width: 100%;
            max-width: 1000px;
            padding: 10px;
            display: flex;
            flex-direction: row;
            gap: 24px;
            align-items: center;
            justify-content: center;
            flex-wrap: wrap;
        }

        .login-card {
            background: var(--glass-bg);
            backdrop-filter: blur(20px);
            -webkit-backdrop-filter: blur(20px);
            border: 1px solid var(--glass-border);
            border-radius: 28px;
            box-shadow: var(--glass-shadow), 
                        0 0 0 1px rgba(255, 255, 255, 0.1) inset,
                        0 0 60px rgba(102, 126, 234, 0.15);
            padding: 2.8rem 2.2rem;
            width: 440px;
            max-width: 100%;
            position: relative;
            overflow: hidden;
            opacity: 0;
            transform: translateY(50px) scale(0.98);
            animation: cardEntrance 0.9s var(--transition-smooth) 0.3s forwards;
        }

        .login-card::before {
            content: '';
            position: absolute;
            top: 0;
            right: 0;
            left: 0;
            height: 1px;
            background: linear-gradient(90deg, 
                transparent, 
                rgba(255, 255, 255, 0.4), 
                rgba(102, 126, 234, 0.6), 
                rgba(255, 255, 255, 0.4), 
                transparent);
        }

        .login-card::after {
            content: '';
            position: absolute;
            top: -50%;
            right: -50%;
            width: 200%;
            height: 200%;
            background: radial-gradient(circle at center, 
                rgba(255, 255, 255, 0.08) 0%, 
                transparent 60%);
            pointer-events: none;
            animation: shimmerGlow 10s linear infinite;
        }

        @keyframes shimmerGlow {
            from { transform: rotate(0deg); }
            to { transform: rotate(360deg); }
        }

        @keyframes cardEntrance {
            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        .login-card:focus-within {
            box-shadow: var(--glass-shadow),
                        0 0 0 1px rgba(255, 255, 255, 0.2) inset,
                        0 0 80px rgba(102, 126, 234, 0.35);
        }

        /* =========================================
           رأس الصفحة والشعار
           ========================================= */
        .login-header {
            text-align: center;
            margin-bottom: 2.2rem;
            position: relative;
            padding-bottom: 1.5rem;
        }

        .login-header::after {
            content: '';
            position: absolute;
            bottom: 0;
            right: 50%;
            transform: translateX(50%);
            width: 60px;
            height: 3px;
            background: linear-gradient(90deg, var(--primary-start), var(--accent-cyan), var(--primary-end));
            border-radius: 3px;
            animation: expandLine 0.8s var(--transition-smooth) 0.6s forwards;
            opacity: 0;
        }

        @keyframes expandLine {
            to { 
                opacity: 1; 
                width: 100px; 
            }
        }

        .logo-wrapper {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.75rem;
            margin-bottom: 1rem;
            opacity: 0;
            animation: elementFadeUp 0.6s var(--transition-smooth) 0.5s forwards;
        }

        .logo-icon {
            width: 60px;
            height: 60px;
            background: linear-gradient(135deg, var(--primary-start), var(--primary-end));
            border-radius: 18px;
            display: flex;
            align-items: center;
            justify-content: center;
            box-shadow: 0 10px 30px rgba(102, 126, 234, 0.4);
            position: relative;
            animation: iconFloat 3s ease-in-out infinite;
        }

        .logo-icon::after {
            content: '';
            position: absolute;
            inset: -3px;
            border-radius: 21px;
            background: linear-gradient(135deg, var(--primary-start), var(--accent-cyan), var(--primary-end), var(--accent-pink));
            z-index: -1;
            animation: borderRotate 4s linear infinite;
            opacity: 0.6;
        }

        @keyframes borderRotate {
            from { transform: rotate(0deg); }
            to { transform: rotate(360deg); }
        }

        @keyframes iconFloat {
            0%, 100% { transform: translateY(0); }
            50% { transform: translateY(-6px); }
        }

        .logo-icon i {
            font-size: var(--font-size-xxl);
            color: white;
            filter: drop-shadow(0 2px 4px rgba(0,0,0,0.2));
        }

        .login-header h2 {
            color: var(--text-primary);
            font-weight: 800;
            font-size: var(--font-size-xxl);
            margin: 0;
            letter-spacing: -0.5px;
            text-shadow: 0 2px 10px rgba(0,0,0,0.2);
        }

        .login-header p {
            color: var(--text-secondary);
            margin-top: 0.4rem;
            font-size: var(--font-size-base);
            font-weight: 300;
        }

        @keyframes elementFadeUp {
            from {
                opacity: 0;
                transform: translateY(15px);
            }
            to {
                opacity: 1;
                transform: translateY(0);
            }
        }

        /* =========================================
           حقول الإدخال - تصميم زجاجي
           ========================================= */
        .form-element {
            opacity: 0;
            transform: translateY(25px);
            animation: elementFadeUp 0.5s var(--transition-smooth) forwards;
        }

        .form-element:nth-of-type(1) { animation-delay: 0.7s; }
        .form-element:nth-of-type(2) { animation-delay: 0.8s; }
        .form-element:nth-of-type(3) { animation-delay: 0.9s; }
        .form-element:nth-of-type(4) { animation-delay: 1s; }
        .form-element:nth-of-type(5) { animation-delay: 1.1s; }

        .form-label {
            color: var(--text-secondary);
            font-weight: 500;
            font-size: var(--font-size-base);
            margin-bottom: 0.6rem;
            display: block;
            transition: color 0.3s ease;
        }

        .input-group {
            position: relative;
        }

        .input-group-text {
            background: var(--input-bg);
            border: 1px solid var(--glass-border);
            border-left: none;
            border-radius: 0 14px 14px 0 !important;
            color: var(--sky-blue);
            transition: all 0.3s ease;
            padding: 0.75rem 1rem;
        }
        .login-card .input-group-text i,
        .login-card #togglePassword i,
        .login-card .form-label i {
            color: var(--sky-blue) !important;
        }

        .form-control {
            background: var(--input-bg);
            border: 1px solid var(--glass-border);
            border-right: none;
            border-left: none !important;
            color: var(--text-primary);
            padding: 0.85rem 1rem;
            font-size: var(--font-size-base);
            transition: all 0.3s ease;
        }

        .form-control::placeholder {
            color: rgba(255, 255, 255, 0.5);
            transition: color 0.3s ease;
        }

        .input-group:focus-within,
        .form-control:focus {
            background: var(--input-focus);
            border-color: rgba(102, 126, 234, 0.6) !important;
            box-shadow: 0 0 0 4px rgba(102, 126, 234, 0.15);
        }

        .input-group:focus-within .input-group-text {
            border-color: rgba(56, 189, 248, 0.7);
            color: var(--sky-blue);
            background: rgba(56, 189, 248, 0.12);
        }

        .form-control:focus::placeholder {
            color: transparent;
        }

        #togglePassword {
            background: var(--input-bg);
            border: 1px solid var(--glass-border);
            border-left: none !important;
            border-radius: 14px 0 0 14px !important;
            color: var(--sky-blue);
            transition: all 0.3s ease;
            padding: 0.75rem 1rem;
        }

        #togglePassword:hover {
            background: rgba(255, 255, 255, 0.2);
            color: var(--sky-blue);
            border-color: rgba(56, 189, 248, 0.7);
        }

        .form-check {
            display: flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0.3rem 0;
        }

        .form-check-input {
            width: 1.2rem;
            height: 1.2rem;
            border: 2px solid var(--glass-border);
            background: var(--input-bg);
            border-radius: 4px;
            cursor: pointer;
            transition: all 0.3s ease;
        }

        .form-check-input:checked {
            background: linear-gradient(135deg, var(--primary-start), var(--primary-end));
            border-color: transparent;
            box-shadow: 0 0 0 4px rgba(102, 126, 234, 0.2);
        }

        .form-check-label {
            color: var(--text-secondary);
            font-size: var(--font-size-base);
            cursor: pointer;
            user-select: none;
            transition: color 0.3s ease;
        }

        .form-check-label:hover {
            color: var(--text-primary);
        }

        btn-seepass {
            color: var(--text-secondary);
            transition: color 0.3s ease;
            height: 100%;
        }
        .btn-seepass:hover {
            color: var(--accent-cyan);
        }

        .btn-login {
            background: linear-gradient(135deg, var(--primary-start), var(--primary-end));
            border: none;
            border-radius: 14px;
            padding: 1rem;
            font-weight: 700;
            font-size: 1.05rem;
            color: white;
            width: 100%;
            position: relative;
            overflow: hidden;
            transition: all 0.4s var(--transition-smooth);
            box-shadow: 0 10px 30px rgba(102, 126, 234, 0.35);
            text-shadow: 0 1px 2px rgba(0,0,0,0.2);
        }

        .btn-login::before {
            content: '';
            position: absolute;
            top: 0;
            right: -100%;
            width: 100%;
            height: 100%;
            background: linear-gradient(90deg, 
                transparent, 
                rgba(255,255,255,0.25), 
                transparent);
            transition: right 0.6s ease;
        }

        .btn-login:hover::before {
            right: 100%;
        }

        .btn-login:hover {
            transform: translateY(-4px);
            box-shadow: 0 20px 50px rgba(102, 126, 234, 0.55),
                        0 0 0 1px rgba(255,255,255,0.1) inset;
        }

        .btn-login:active {
            transform: translateY(-1px);
            transition-duration: 0.1s;
        }

        .btn-login:disabled {
            opacity: 0.7;
            cursor: not-allowed;
            transform: none !important;
        }

        .btn-loading {
            color: transparent !important;
            pointer-events: none;
        }

        .btn-loading::after {
            content: '';
            position: absolute;
            top: 50%;
            right: 50%;
            transform: translate(50%, -50%);
            width: 22px;
            height: 22px;
            border: 2.5px solid rgba(255,255,255,0.3);
            border-top-color: white;
            border-radius: 50%;
            animation: spin 0.7s linear infinite;
        }

        @keyframes spin {
            to { transform: translate(50%, -50%) rotate(360deg); }
        }

        .alert {
            background: linear-gradient(135deg, rgba(239, 68, 68, 0.2), rgba(220, 38, 38, 0.15));
            border: 1px solid rgba(239, 68, 68, 0.4);
            border-radius: 14px;
            color: #fff;
            font-size: var(--font-size-base);
            padding: 0.9rem 1.2rem;
            margin-bottom: 1.5rem;
            animation: alertEntrance 0.5s var(--transition-smooth);
            box-shadow: 0 10px 30px rgba(220, 38, 38, 0.2);
        }

        .alert i {
            margin-left: 0.4rem;
            animation: pulseAlert 2s infinite;
        }

        @keyframes alertEntrance {
            from {
                opacity: 0;
                transform: translateY(-15px) scale(0.98);
            }
            to {
                opacity: 1;
                transform: translateY(0) scale(1);
            }
        }

        @keyframes pulseAlert {
            0%, 100% { opacity: 1; }
            50% { opacity: 0.7; }
        }

        .btn-close {
            filter: brightness(0) invert(1);
            opacity: 0.7;
            transition: opacity 0.3s ease;
        }

        .btn-close:hover {
            opacity: 1;
        }

        .demo-credentials {
            background: linear-gradient(135deg, rgba(255,255,255,0.08), rgba(255,255,255,0.03));
            border: 1px solid var(--glass-border);
            border-radius: 14px;
            padding: 1rem 1.2rem;
            margin-top: 1rem;
            font-size: var(--font-size-base);
            text-align: center;
            animation: elementFadeUp 0.6s var(--transition-smooth) 1.2s forwards;
            opacity: 0;
        }

        .demo-credentials small {
            color: var(--text-secondary);
        }

        .demo-credentials strong {
            color: var(--accent-cyan);
            font-weight: 600;
        }

        .demo-credentials i {
            color: var(--accent-cyan);
            margin-left: 0.3rem;
        }

        .shake {
            animation: shake 0.5s var(--transition-smooth);
        }

        @keyframes shake {
            0%, 100% { transform: translateX(0); }
            20%, 60% { transform: translateX(-8px); }
            40%, 80% { transform: translateX(8px); }
        }

        @media (max-width: 480px) {
            .login-card {
                padding: 2rem 1.5rem;
                border-radius: 24px;
            }
            
            .login-header h2 {
                font-size: var(--font-size-xl);
            }
            
            .logo-icon {
                width: 50px;
                height: 50px;
            }
            
            .logo-icon i {
                font-size: var(--font-size-lg);
            }
            
            .form-control,
            .input-group-text {
                padding: 0.7rem 0.9rem;
                font-size: var(--font-size-base);
            }
            
            .btn-login {
                padding: 0.9rem;
                font-size: var(--font-size-md);
            }
        }

        /* على الشاشات الصغيرة: تكديس البطاقتين والسماح بالتمرير لإظهار لوحة الموظفين (أسماء المستخدمين الافتراضية) */
        @media (max-width: 991px) {
            body {
                overflow-y: auto;
                overflow-x: hidden;
                align-items: flex-start;
                min-height: 100vh;
            }

            .login-container {
                flex-direction: column;
                align-items: center;
                gap: 16px;
                padding: 28px 12px;
            }

            .login-card {
                width: 100%;
                max-width: 480px;
            }
        }

        @media (prefers-reduced-motion: reduce) {
            *, *::before, *::after {
                animation-duration: 0.01ms !important;
                animation-iteration-count: 1 !important;
                transition-duration: 0.01ms !important;
            }
        }

        .form-control:focus-visible,
        .btn-login:focus-visible,
        .form-check-input:focus-visible {
            outline: 2px solid var(--accent-cyan);
            outline-offset: 2px;
        }
    </style>
</head>
<body>
    <!-- خلفية الجزيئات التفاعلية -->
    <canvas id="particles-canvas"></canvas>
    
    <!-- 🦷 رموز الأسنان المتطايرة -->
    <div class="floating-dental-icons" id="dentalIcons">
        <!-- سيتم إنشاء الرموز بواسطة JavaScript -->
    </div>
    
    <!-- أدوات الأسنان المتطايرة -->
    <div class="dental-tools" id="dentalTools">
        <!-- سيتم إنشاء الأدوات بواسطة JavaScript -->
    </div>
    
    <!-- الأشكال العائمة الطبية -->
    <div class="floating-shapes">
        <div class="floating-shape"><i class="fas fa-heartbeat"></i></div>
        <div class="floating-shape"><i class="fas fa-stethoscope"></i></div>
        <div class="floating-shape"><i class="fas fa-pills"></i></div>
        <div class="floating-shape"><i class="fas fa-user-md"></i></div>
        <div class="floating-shape"><i class="fas fa-syringe"></i></div>
        <div class="floating-shape"><i class="fas fa-procedures"></i></div>
    </div>
    
    <!-- الكرات المتوهجة الخلفية -->
    <div class="glow-orb glow-orb-1"></div>
    <div class="glow-orb glow-orb-2"></div>
    <div class="glow-orb glow-orb-3"></div>

    <div class="login-container">
        <div class="login-card">
            <div class="login-header">
                <div class="logo-wrapper">
        <div class="logo-icon">
            <i class="fas fa-hospital"></i>
                    </div>
                </div>
                <h2>MMC التجريبي</h2>
                <p class="text-muted">نظام إدارة العيادة الطبية المتكامل</p>
            </div>
            
            <?php if ($error): ?>
            <div class="alert alert-danger alert-dismissible fade show" role_id="alert">
                <i class="fas fa-circle-exclamation"></i>
                <?php echo htmlspecialchars($error); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            </div>
            <?php endif; ?>
            
            <form method="POST" action="" id="loginForm" autocomplete="off">
                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                <div class="mb-4 form-element">
                    <label for="username" class="form-label">
                        <i class="fas fa-user-circle ms-1"></i> اسم المستخدم
                    </label>
                    <div class="input-group">
                        <span class="input-group-text">
                            <i class="fas fa-id-badge"></i>
                        </span>
                        <input type="text" class="form-control" id="username" name="username" 
                               value="<?php echo htmlspecialchars($username); ?>" required 
                               placeholder="أدخل اسم المستخدم"
                               autocomplete="username"
                               pattern="[\S\s]+"
                               title="يرجى إدخال اسم المستخدم"
                               aria-label="اسم المستخدم">
                    </div>
                </div>
                
                <div class="mb-3 form-element">
                    <label for="password" class="form-label">
                        <i class="fas fa-key ms-1"></i> كلمة المرور
                    </label>
                    <div class="input-group">
                        <span class="input-group-text">
                            <i class="fas fa-lock"></i>
                        </span>
                        <input type="password" class="form-control" id="password" name="password" 
                               required placeholder="أدخل كلمة المرور"
                               autocomplete="current-password"
                               minlength="3"
                               aria-label="كلمة المرور">
                        <button type="button" class="btn-seepass" id="togglePassword" 
                                aria-label="إظهار/إخفاء كلمة المرور">
                            <i class="fas fa-eye" id="toggleIcon"></i>
                        </button>
                    </div>
                </div>
                
                <div class="mb-4 form-check form-element">
                    <input type="checkbox" class="form-check-input" id="remember" name="remember">
                    <label class="form-check-label" for="remember">
                        <i class="fas fa-memory ms-1"></i> تذكرني في هذا الجهاز
                    </label>
                </div>
                
                <button type="submit" class="btn btn-login mb-3 form-element" id="loginBtn">
                    <i class="fas fa-right-to-bracket ms-2"></i> تسجيل الدخول الآمن
                </button>
                
                <div class="text-center mt-2">
                    <small>
                        <a href="../pages/patient_portal/login.php" class="text-decoration-none" style="color:#667eea;">
                            <i class="fas fa-user-circle"></i> بوابة المريض
                        </a>
                        <span class="text-muted mx-2">|</span>
                        <a href="../pages/online_booking/index.php" class="text-decoration-none" style="color:#48bb78;">
                            <i class="fas fa-calendar-plus"></i> اطلب موعداً أونلاين
                        </a>
                    </small>
                </div>
                <div class="demo-credentials">
                    <small>
                        <i class="fas fa-code"></i> 
                        تطوير وتصميم: المهندس <strong>يوسف أحمد مؤذن</strong><br>
                        <i class="fas fa-building ms-1"></i> المؤذن للبرمجيات: <strong>00352681571008</strong><br>
                        <i class="fas fa-envelope ms-1"></i> <strong>mirage4pv@gmail.com</strong><br>
                        <i class="fab fa-whatsapp ms-1"></i> <strong>+963939825865</strong>
                    </small>
                </div>
            </form>
        </div>

    <script src="../assets/js/jquery-3.7.1.min.js"></script>
    <script src="../assets/js/bootstrap.bundle.min.js"></script>
    <script>
        $(document).ready(function() {
            
            // =========================================
            // 🦷 إنشاء رموز الأسنان المتطايرة
            // =========================================
            const hospitalIconsList = [
                'fa-hospital', 'fa-clinic-medical', 'fa-ambulance', 'fa-truck-medical',
                'fa-stethoscope', 'fa-user-doctor', 'fa-heart-pulse', 'fa-kit-medical',
                'fa-bed', 'fa-notes-medical', 'fa-prescription-bottle', 'fa-suitcase-medical'
            ];
            
            const dentalColors = ['dental-icon-1', 'dental-icon-2', 'dental-icon-3', 'dental-icon-4', 'dental-icon-5'];
            const animationTypes = ['', 'dental-icon-slow', 'dental-icon-fast', 'dental-icon-rotate-reverse', 'dental-icon-swirl', 'dental-icon-swing'];
            
            // إنشاء 12 رمز مشفى متطاير (مُحسَّن للأداء)
            for (let i = 0; i < 12; i++) {
                const icon = $('<i>', {
                    class: `fas ${hospitalIconsList[Math.floor(Math.random() * hospitalIconsList.length)]} dental-icon ${dentalColors[Math.floor(Math.random() * dentalColors.length)]} ${animationTypes[Math.floor(Math.random() * animationTypes.length)]}`,
                    style: `
                        left: ${Math.random() * 100}%;
                        animation-delay: ${Math.random() * 15}s;
                        font-size: ${1 + Math.random() * 1.5}rem;
                        opacity: ${0.3 + Math.random() * 0.4};
                    `
                });
                $('#dentalIcons').append(icon);
            }
            
            // =========================================
            // 🛠️ إنشاء أدوات الأسنان المتطايرة
            // =========================================
            const hospitalToolsList = [
                'fa-syringe', 'fa-scalpel', 'fa-microscope',
                'fa-magnifying-glass', 'fa-stethoscope', 'fa-flask', 'fa-capsules',
                'fa-bandage', 'fa-eye-dropper', 'fa-x-ray', 'fa-thermometer'
            ];
            
            const toolColors = ['tool-1', 'tool-2', 'tool-3'];
            
            // إنشاء 8 أدوات متطايرة (مُحسَّن للأداء)
            for (let i = 0; i < 8; i++) {
                const tool = $('<i>', {
                    class: `fas ${hospitalToolsList[Math.floor(Math.random() * hospitalToolsList.length)]} dental-tool ${toolColors[Math.floor(Math.random() * toolColors.length)]}`,
                    style: `
                        top: ${Math.random() * 100}%;
                        animation-delay: ${Math.random() * 12}s;
                        animation-duration: ${8 + Math.random() * 8}s;
                        font-size: ${1 + Math.random() * 1.2}rem;
                    `
                });
                $('#dentalTools').append(tool);
            }
            
            // =========================================
            // 🎨 نظام الجزيئات التفاعلي (Canvas Particles)
            // =========================================
            const initParticles = () => {
                const canvas = document.getElementById('particles-canvas');
                if (!canvas) return;
                
                const ctx = canvas.getContext('2d');
                let particles = [];
                let animationId;
                
                const resize = () => {
                    canvas.width = window.innerWidth;
                    canvas.height = window.innerHeight;
                };
                
                const createParticle = () => ({
                    x: Math.random() * canvas.width,
                    y: Math.random() * canvas.height,
                    radius: Math.random() * 2 + 0.5,
                    color: `rgba(255, 255, 255, ${Math.random() * 0.4 + 0.1})`,
                    vx: (Math.random() - 0.5) * 0.4,
                    vy: (Math.random() - 0.5) * 0.4,
                    pulse: Math.random() * Math.PI * 2
                });
                
                const init = () => {
                    resize();
                    particles = Array.from({length: 25}, createParticle);
                    animate();
                };
                
                const animate = () => {
                    ctx.clearRect(0, 0, canvas.width, canvas.height);
                    
                    particles.forEach((p, i) => {
                        p.x += p.vx;
                        p.y += p.vy;
                        p.pulse += 0.02;
                        
                        if (p.x < 0 || p.x > canvas.width) p.vx *= -1;
                        if (p.y < 0 || p.y > canvas.height) p.vy *= -1;
                        
                        const pulseRadius = p.radius + Math.sin(p.pulse) * 0.5;
                        ctx.beginPath();
                        ctx.arc(p.x, p.y, pulseRadius, 0, Math.PI * 2);
                        ctx.fillStyle = p.color;
                        ctx.fill();
                        
                        particles.slice(i + 1).forEach(p2 => {
                            const dx = p.x - p2.x;
                            const dy = p.y - p2.y;
                            const dist = Math.sqrt(dx * dx + dy * dy);
                            
                            if (dist < 120) {
                                ctx.beginPath();
                                ctx.moveTo(p.x, p.y);
                                ctx.lineTo(p2.x, p2.y);
                                ctx.strokeStyle = `rgba(102, 126, 234, ${0.15 * (1 - dist/120)})`;
                                ctx.lineWidth = 0.5;
                                ctx.stroke();
                            }
                        });
                    });
                    
                    animationId = requestAnimationFrame(animate);
                };
                
                window.addEventListener('resize', () => {
                    resize();
                });
                
                window.addEventListener('beforeunload', () => {
                    cancelAnimationFrame(animationId);
                });
                
                init();
            };
            
            setTimeout(initParticles, 500);
            
            // =========================================
            // 👁️ إظهار/إخفاء كلمة المرور
            // =========================================
            $('#togglePassword').on('click', function() {
                const passwordField = $('#password');
                const toggleIcon = $('#toggleIcon');
                const isPassword = passwordField.attr('type') === 'password';
                
                passwordField.attr('type', isPassword ? 'text' : 'password');
                toggleIcon.toggleClass('fa-eye fa-eye-slash');
                
                $(this).addClass('active');
                setTimeout(() => $(this).removeClass('active'), 200);
            });
            
            // =========================================
            // 🚀 معالجة إرسال النموذج مع الأنيميشن
            // =========================================
            $('#loginForm').on('submit', function(e) {
                e.preventDefault();
                
                const $btn = $('#loginBtn');
                const $card = $('.login-card');
                
                const username = $('#username').val().trim();
                const password = $('#password').val();
                
                if (!username || !password) {
                    $card.addClass('shake');
                    setTimeout(() => $card.removeClass('shake'), 500);
                    return;
                }
                
                $btn.addClass('btn-loading').prop('disabled', true);
                
                setTimeout(() => {
                    this.submit();
                }, 500);
            });
            
            // =========================================
            // ♻️ إعادة تمكين الزر عند التعديل
            // =========================================
            $('#loginForm input').on('input change', function() {
                const $btn = $('#loginBtn');
                if ($btn.prop('disabled')) {
                    $btn.removeClass('btn-loading').prop('disabled', false);
                }
            });
            
            // =========================================
            // 🎯 التركيز التلقائي الذكي
            // =========================================
            setTimeout(() => {
                const usernameField = $('#username');
                if (!usernameField.val()) {
                    usernameField.focus();
                }
            }, 1000);
            
            // =========================================
            // ✨ تأثيرات تفاعلية إضافية
            // =========================================
            $('.input-group').on('mouseenter', function() {
                $(this).css('transform', 'translateY(-2px)');
            }).on('mouseleave', function() {
                $(this).css('transform', 'translateY(0)');
            });
            
            $('.logo-icon').on('mouseenter', function() {
                $(this).css('animation', 'iconFloat 0.5s ease-in-out');
            }).on('mouseleave', function() {
                $(this).css('animation', 'iconFloat 3s ease-in-out infinite');
            });
            
            window.addEventListener('beforeunload', function() {
                document.body.classList.remove('page-exiting');
            });
        });
    </script>
    <?php if (isset($_GET['logout'])): ?>
    <script>localStorage.removeItem('mmc_accessible_modules');localStorage.removeItem('mmc_active_module_key');localStorage.removeItem('mmc_expanded_parent');localStorage.removeItem('mmc_sidebar_keep_open');</script>
    <?php endif; ?>
</body>
</html>