<?php
require_once __DIR__ . '/config.php';

if (isPatientLoggedIn()) {
    header('Location: dashboard.php');
    exit;
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['csrf_token'] ?? '';
    if (empty($submittedToken) || !hash_equals($_SESSION['csrf_token'], $submittedToken)) {
        $error = 'فشل التحقق من صحة الطلب. يرجى تحديث الصفحة.';
    } else {
    $identifier = trim($_POST['identifier'] ?? '');
    $password = $_POST['password'] ?? '';

    if (empty($identifier) || empty($password)) {
        $error = 'يرجى إدخال رقم المريض أو البريد الإلكتروني أو رقم الهاتف وكلمة المرور';
    } else {
        try {
            $stmt = $pdo->prepare("SELECT ppa.*, p.first_name, p.last_name, p.phone, p.email, p.patient_number
                FROM patient_portal_accounts ppa 
                JOIN patients p ON ppa.patient_id = p.id 
                WHERE (ppa.email = ? OR ppa.phone = ? OR p.patient_number = ?) AND ppa.is_active = 1");
            $stmt->execute([$identifier, $identifier, $identifier]);
            $account = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($account) {
                if ($account['login_attempts'] >= 5) {
                    $error = 'تم تجاوز عدد المحاولات المسموح بها. يرجى التواصل مع العيادة';
                } elseif (password_verify($password, $account['password'])) {
                    $stmt = $pdo->prepare("UPDATE patient_portal_accounts SET last_login = NOW(), login_attempts = 0 WHERE id = ?");
                    $stmt->execute([$account['id']]);
                    $_SESSION['patient_id'] = $account['patient_id'];
                    $_SESSION['portal_logged_in'] = true;
                    $_SESSION['patient_name'] = $account['first_name'] . ' ' . $account['last_name'];
                    $_SESSION['patient_phone'] = $account['phone'];
                    header('Location: dashboard.php');
                    exit;
                } else {
                    $attempts = $account['login_attempts'] + 1;
                    $stmt = $pdo->prepare("UPDATE patient_portal_accounts SET login_attempts = ? WHERE id = ?");
                    $stmt->execute([$attempts, $account['id']]);
                    $remaining = 5 - $attempts;
                    $error = $remaining > 0 ? "كلمة المرور غير صحيحة. لديك {$remaining} محاولات متبقية" : 'تم تجاوز عدد المحاولات المسموح بها';
                }
            } else {
                $error = 'لا يوجد حساب مرتبط بهذه المعلومات';
            }
        } catch (Exception $e) {
            error_log("Patient login error: " . $e->getMessage());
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
    <title>بوابة المريض | <?php echo htmlspecialchars($clinicInfo['name_ar'] ?? 'MMC'); ?></title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/all.min.css">
    <style>
        @font-face { font-family: 'MF SADU'; src: url('<?php echo BASE_URL; ?>/assets/fonts/MF_SADU/MF_SADU_Regular.ttf') format('truetype'); font-weight: 400; font-style: normal; font-display: swap; }
        @font-face { font-family: 'MF SADU'; src: url('<?php echo BASE_URL; ?>/assets/fonts/MF_SADU/MF_SADU_Medium.ttf') format('truetype'); font-weight: 500; font-style: normal; font-display: swap; }
        @font-face { font-family: 'MF SADU'; src: url('<?php echo BASE_URL; ?>/assets/fonts/MF_SADU/MF_SADU_Thin.ttf') format('truetype'); font-weight: 300; font-style: normal; font-display: swap; }
        body { background: linear-gradient(135deg, #E3CAA5 0%, #D4AF37 100%); min-height: 100vh; display: flex; align-items: center; font-family: 'MF SADU', 'Tajawal', 'Segoe UI', Tahoma, sans-serif; color: #3E2A1A; }
        .login-card { background: #D4AF37; border-radius: 24px; box-shadow: 0 20px 60px rgba(62,42,26,0.15); padding: 40px; max-width: 450px; margin: 0 auto; width: 100%; border: 1px solid #D4AF37; }
        .login-card .icon-wrapper { width: 70px; height: 70px; border-radius: 50%; background: linear-gradient(135deg, #6E4B2A, #4A331C); color: #fff; display: flex; align-items: center; justify-content: center; font-size: 1.8rem; margin: 0 auto 20px; }
        .login-card h3 { font-weight: 700; color: #6E4B2A; text-align: center; font-family: 'MF SADU', 'Tajawal', sans-serif; font-size: 2.1rem; }
        .login-card p { color: #7A5A3A; text-align: center; font-size: 1.35rem; margin-bottom: 25px; }
        .form-control { border-radius: 12px; border: 2px solid #E3CAA5; padding: 12px 16px; background: #E3CAA5; color: #3E2A1A; font-size: 1.4rem; }
        .form-control:focus { border-color: #6E4B2A; box-shadow: 0 0 0 3px rgba(110,75,42,0.15); background: #D4AF37; }
        .btn-login { background: linear-gradient(135deg, #6E4B2A, #4A331C); color: #fff; border: none; border-radius: 12px; padding: 12px; font-weight: 600; width: 100%; font-family: 'MF SADU', 'Tajawal', sans-serif; font-size: 1.5rem; }
        .btn-login:hover { transform: translateY(-2px); box-shadow: 0 6px 20px rgba(110,75,42,0.4); color: #fff; }
        .alert { border-radius: 12px; }
        .portal-link { text-align: center; margin-top: 15px; font-size: 1.3rem; }
        .portal-link a { color: #6E4B2A; text-decoration: none; font-weight: 500; font-size: 1.3rem; }
        .portal-link a:hover { text-decoration: underline; color: #D4AF37; }
        .top-back { text-align: center; margin-bottom: 15px; }
        .top-back a { color: #6E4B2A; font-weight: 700; text-decoration: none; font-family: 'MF SADU', 'Tajawal', sans-serif; }
    </style>
</head>
<body>
    <div class="container">
        <div class="login-card">
            <div class="icon-wrapper" style="background:none;"><img src="<?php echo BASE_URL; ?>/assets/images/be_logo.jpg" alt="Be" style="width:70px;height:70px;border-radius:50%;object-fit:cover;"></div>
            <h3>بوابة المريض</h3>
            <p>تسجيل الدخول لمتابعة مواعيدك وسجلك الصحي</p>

            <?php if ($error): ?>
                <div class="alert alert-danger py-2"><?php echo htmlspecialchars($error); ?></div>
            <?php endif; ?>

            <form method="post">
                <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token']; ?>">
                <div class="mb-3">
                    <label class="form-label fw-bold">رقم المريض أو البريد الإلكتروني أو رقم الهاتف</label>
                    <input type="text" class="form-control" name="identifier" value="<?php echo htmlspecialchars($_POST['identifier'] ?? ''); ?>" required placeholder="رقم المريض أو example@email.com">
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold">كلمة المرور</label>
                    <input type="password" class="form-control" name="password" required placeholder="أدخل كلمة المرور">
                </div>
                <button type="submit" class="btn-login"><i class="fas fa-sign-in-alt me-2"></i> دخول</button>
            </form>

            <div class="portal-link">
                <a href="register.php"><i class="fas fa-user-plus me-1"></i> إنشاء حساب جديد</a>
            </div>
            <div class="portal-link">
                <a href="../online_booking/index.php"><i class="fas fa-calendar-plus me-1"></i> مريض جديد دون زيارات سابقة</a>
            </div>
            <div class="portal-link">
                <a href="https://becenter.co/"><i class="fas fa-arrow-right me-1"></i> العودة للصفحة الرئيسية becenter.co</a>
            </div>
        </div>
    </div>
</body>
</html>