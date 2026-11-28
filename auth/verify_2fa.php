<?php
session_start();
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/permissions.php';

if (!isset($pdo)) die("خطأ في الاتصال بقاعدة البيانات");

// التحقق من وجود جلسة 2FA معلقة
if (!isset($_SESSION['pending_2fa_user_id'])) {
    header('Location: login.php');
    exit;
}

$error = '';
$success = '';

// التحقق من CSRF
if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';
    if (empty($submittedToken) || !hash_equals($_SESSION['csrf_token'], $submittedToken)) {
        $error = 'فشل التحقق من صحة الطلب. يرجى تحديث الصفحة.';
    } else {
        $totpCode = trim($_POST['totp_code'] ?? '');
        $backupCode = trim($_POST['backup_code'] ?? '');
        
        if (empty($totpCode) && empty($backupCode)) {
            $error = 'يرجى إدخال رمز التحقق أو رمز احتياطي';
        } else {
            $userId = $_SESSION['pending_2fa_user_id'];
            $stmt = $pdo->prepare("SELECT two_factor_secret, two_factor_backup_codes, two_factor_enabled FROM users WHERE id = ?");
            $stmt->execute([$userId]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($user && $user['two_factor_enabled']) {
                $verified = false;
                
                // التحقق من رمز TOTP
                if (!empty($totpCode)) {
                    require_once __DIR__ . '/../includes/totp.php';
                    $totp = new TOTP();
                    if ($totp->verify($user['two_factor_secret'], $totpCode)) {
                        $verified = true;
                    }
                }
                
                // التحقق من رمز احتياطي
                if (!$verified && !empty($backupCode)) {
                    $backupCodes = json_decode($user['two_factor_backup_codes'], true) ?? [];
                    if (in_array($backupCode, $backupCodes)) {
                        // إزالة الرمز المستخدم
                        $newCodes = array_diff($backupCodes, [$backupCode]);
                        $pdo->prepare("UPDATE users SET two_factor_backup_codes = ? WHERE id = ?")
                            ->execute([json_encode(array_values($newCodes)), $userId]);
                        $verified = true;
                    }
                }
                
                if ($verified) {
                    // إكمال تسجيل الدخول
                    $stmt = $pdo->prepare("
                        UPDATE users SET
                        last_login = NOW(),
                        login_attempts = 0,
                        locked_until = NULL
                        WHERE id = ?
                    ");
                    $stmt->execute([$userId]);
                    
                    // تحويل الجلسة المؤقتة إلى جلسة كاملة
                    $_SESSION['user_id'] = $_SESSION['pending_2fa_user_id'];
                    $_SESSION['username'] = $_SESSION['pending_2fa_username'];
                    $_SESSION['role_id'] = $_SESSION['pending_2fa_role_id'];
                    $_SESSION['language'] = $_SESSION['pending_2fa_language'];
                    $_SESSION['first_name'] = $_SESSION['pending_2fa_first_name'];
                    $_SESSION['last_name'] = $_SESSION['pending_2fa_last_name'];
                    $_SESSION['employee_id'] = $_SESSION['pending_2fa_employee_id'];
                    $_SESSION['style_name'] = $_SESSION['pending_2fa_style_name'];
                    $_SESSION['ip_address'] = $_SESSION['pending_2fa_ip'];
                    $_SESSION['user_agent'] = $_SESSION['pending_2fa_ua'];
                    $_SESSION['login_time'] = time();
                    $_SESSION['must_change_password'] = $_SESSION['pending_2fa_must_change'];
                    
                    // تنظيف الجلسة المؤقتة
                    $keys = array_keys($_SESSION);
                    foreach ($keys as $key) {
                        if (strpos($key, 'pending_2fa_') === 0) unset($_SESSION[$key]);
                    }
                    
                    // إعادة التوجيه
                    $redirect = $_SESSION['pending_2fa_redirect'] ?? '';
                    if ($redirect !== '' && strpos($redirect, '/') === 0 && strpos($redirect, '//') === false && !preg_match('#^[a-z]+://#i', $redirect)) {
                        header('Location: ' . $redirect);
                    } else {
                        header('Location: ../pages/dashboard/dashboard.php');
                    }
                    exit;
                } else {
                    $error = 'رمز التحقق غير صحيح. يرجى المحاولة مرة أخرى.';
                }
            } else {
                $error = 'المصادقة الثنائية غير مفعلة لهذا الحساب';
                // تنظيف الجلسة
                $keys = array_keys($_SESSION);
                foreach ($keys as $key) {
                    if (strpos($key, 'pending_2fa_') === 0) unset($_SESSION[$key]);
                }
                header('Location: login.php');
                exit;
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
    <title>التحقق من المصادقة الثنائية</title>
    <link href="../assets/css/bootstrap.rtl.min.css" rel="stylesheet" media="print" onload="this.media='all'">
    <link href="../assets/css/all.min.css" rel="stylesheet" media="print" onload="this.media='all'">
    <link href="../assets/css/custom.css" rel="stylesheet">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700&display=swap" rel="stylesheet" media="print" onload="this.media='all'">
    <style>
        body { font-family: var(--font-family-primary); background: linear-gradient(135deg, #1a1a2e 0%, #16213e 50%, #0f3460 100%); min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 20px; }
        .card { background: rgba(255,255,255,0.1); backdrop-filter: blur(20px); border: 1px solid rgba(255,255,255,0.2); border-radius: 20px; padding: 2.5rem; width: 100%; max-width: 400px; box-shadow: 0 8px 32px rgba(0,0,0,0.2); }
        .form-control { background: rgba(255,255,255,0.15); border: 1px solid rgba(255,255,255,0.2); color: #fff; border-radius: 12px; padding: 0.85rem 1rem; }
        .form-control:focus { background: rgba(255,255,255,0.25); border-color: #667eea; box-shadow: 0 0 0 4px rgba(102,110,253,0.15); color: #fff; }
        .form-control::placeholder { color: rgba(255,255,255,0.5); }
        .btn { border-radius: 12px; padding: 0.85rem; font-weight: 600; }
        .btn-primary { background: linear-gradient(135deg, #667eea, #764ba2); border: none; }
        .alert { border-radius: 12px; }
        .code-input { letter-spacing: 0.5em; text-align: center; font-size: 1.2rem; font-weight: 600; }
    </style>
</head>
<body>
    <div class="card">
        <div class="text-center mb-4">
            <div class="bg-primary bg-opacity-10 text-primary rounded-circle d-inline-flex align-items-center justify-content-center mb-3" style="width:80px;height:80px;">
                <i class="fas fa-shield-alt fa-2x"></i>
            </div>
            <h4 class="text-white mb-1">المصادقة الثنائية</h4>
            <p class="text-muted small">أدخل رمز التحقق من تطبيق المصادقة</p>
        </div>
        
        <?php if ($error): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="fas fa-circle-exclamation"></i> <?php echo htmlspecialchars($error); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php endif; ?>
        
        <form method="POST" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
            
            <div class="mb-3">
                <label class="form-label text-white">رمز التحقق (6 أرقام)</label>
                <input type="text" name="totp_code" class="form-control code-input" maxlength="6" pattern="\d{6}" inputmode="numeric" placeholder="000000" autocomplete="one-time-code" required>
            </div>
            
            <div class="mb-3">
                <label class="form-label text-white">أو رمز احتياطي</label>
                <input type="text" name="backup_code" class="form-control" placeholder="أدخل رمز احتياطي" autocomplete="off">
            </div>
            
            <button type="submit" class="btn btn-primary w-100 mb-3">
                <i class="fas fa-verify ms-2"></i> التحقق والدخول
            </button>
            
            <div class="text-center">
                <small class="text-muted">استخدم تطبيق Google Authenticator أو Authy أو Microsoft Authenticator</small>
            </div>
        </form>
        
        <div class="text-center mt-3">
            <a href="login.php" class="text-decoration-none small text-primary">
                <i class="fas fa-arrow-right ms-1"></i> العودة لتسجيل الدخول
            </a>
        </div>
    </div>
</body>
</html>