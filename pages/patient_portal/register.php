<?php
require_once __DIR__ . '/config.php';

if (isPatientLoggedIn()) {
    header('Location: dashboard.php');
    exit;
}

$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';
    if (empty($submittedToken) || !hash_equals($_SESSION['csrf_token'], $submittedToken)) {
        $error = 'فشل التحقق من صحة الطلب. يرجى تحديث الصفحة.';
    } else {
    $phone = trim($_POST['phone'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if (empty($phone) || empty($password)) {
        $error = 'رقم الهاتف وكلمة المرور إلزاميان';
    } elseif ($password !== $confirmPassword) {
        $error = 'كلمة المرور وتأكيدها غير متطابقين';
    } elseif (strlen($password) < 6) {
        $error = 'كلمة المرور يجب أن تكون 6 أحرف على الأقل';
    } else {
        try {
            $stmt = $pdo->prepare("SELECT id, first_name, last_name FROM patients WHERE (phone = ? OR mobile = ?) AND is_active = 1 LIMIT 1");
            $stmt->execute([$phone, $phone]);
            $patient = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$patient) {
                $error = 'لا يوجد مريض مسجل بهذا الرقم في العيادة. يرجى حجز موعد أولاً';
            } else {
                $existing = getPortalAccount($pdo, $patient['id']);
                if ($existing) {
                    $error = 'يوجد حساب مسبق لهذا الرقم. يمكنك تسجيل الدخول مباشرة';
                } else {
                    $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
                    $stmt = $pdo->prepare("INSERT INTO patient_portal_accounts (patient_id, email, phone, password) VALUES (?, ?, ?, ?)");
                    $stmt->execute([$patient['id'], $email ?: null, $phone, $hashedPassword]);
                    $success = 'تم إنشاء الحساب بنجاح! يمكنك تسجيل الدخول الآن';
                }
            }
        } catch (Exception $e) {
            error_log("Patient register error: " . $e->getMessage());
            $error = 'حدث خطأ في النظام';
        }
    }
    }
}

$clinicInfo = getClinicInfo($pdo);
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>إنشاء حساب | بوابة المريض | <?php echo htmlspecialchars($clinicInfo['name_ar'] ?? 'MMC'); ?></title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/all.min.css">
    <style>
        body { background: linear-gradient(135deg, #f5f7fa 0%, #c3cfe2 100%); min-height: 100vh; display: flex; align-items: center; }
        .register-card { background: #fff; border-radius: 24px; box-shadow: 0 20px 60px rgba(0,0,0,0.1); padding: 40px; max-width: 500px; margin: 30px auto; width: 100%; }
        .register-card .icon-wrapper { width: 70px; height: 70px; border-radius: 50%; background: linear-gradient(135deg, #48bb78, #38a169); color: #fff; display: flex; align-items: center; justify-content: center; font-size: 1.8rem; margin: 0 auto 20px; }
        .register-card h3 { font-weight: 700; color: #2d3748; text-align: center; }
        .register-card p { color: #718096; text-align: center; font-size: 0.9rem; margin-bottom: 25px; }
        .form-control { border-radius: 12px; border: 2px solid #e2e8f0; padding: 12px 16px; }
        .form-control:focus { border-color: #48bb78; box-shadow: 0 0 0 3px rgba(72,187,120,0.15); }
        .btn-register { background: linear-gradient(135deg, #48bb78, #38a169); color: #fff; border: none; border-radius: 12px; padding: 12px; font-weight: 600; width: 100%; }
        .btn-register:hover { transform: translateY(-2px); box-shadow: 0 6px 20px rgba(72,187,120,0.4); color: #fff; }
        .alert { border-radius: 12px; }
        .portal-link { text-align: center; margin-top: 15px; }
        .portal-link a { color: #48bb78; text-decoration: none; font-weight: 500; }
    </style>
</head>
<body>
    <div class="container">
        <div class="register-card">
            <div class="icon-wrapper"><i class="fas fa-user-plus"></i></div>
            <h3>إنشاء حساب جديد</h3>
            <p>لإنشاء حساب يجب أن يكون لديك ملف في العيادة مسبقاً</p>

            <?php if ($error): ?>
                <div class="alert alert-danger py-2"><?php echo htmlspecialchars($error); ?></div>
            <?php endif; ?>
            <?php if ($success): ?>
                <div class="alert alert-success py-2"><?php echo htmlspecialchars($success); ?></div>
            <?php endif; ?>

            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                <div class="mb-3">
                    <label class="form-label fw-bold">رقم الهاتف *</label>
                    <input type="tel" class="form-control" name="phone" value="<?php echo htmlspecialchars($_POST['phone'] ?? ''); ?>" required placeholder="رقم الهاتف المسجل في العيادة">
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold">البريد الإلكتروني</label>
                    <input type="email" class="form-control" name="email" value="<?php echo htmlspecialchars($_POST['email'] ?? ''); ?>" placeholder="example@email.com">
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold">كلمة المرور *</label>
                    <input type="password" class="form-control" name="password" required minlength="6" placeholder="6 أحرف على الأقل">
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold">تأكيد كلمة المرور *</label>
                    <input type="password" class="form-control" name="confirm_password" required minlength="6" placeholder="أعد إدخال كلمة المرور">
                </div>
                <button type="submit" class="btn-register"><i class="fas fa-check me-2"></i> إنشاء الحساب</button>
            </form>

            <div class="portal-link">
                <a href="login.php"><i class="fas fa-sign-in-alt me-1"></i> لديك حساب؟ سجل دخول</a>
            </div>
            <div class="portal-link">
                <a href="../online_booking/index.php"><i class="fas fa-calendar-plus me-1"></i> مريض جديد دون زيارات سابقة</a>
            </div>
        </div>
    </div>
</body>
</html>