<?php
require_once __DIR__ . '/config.php';
$pageTitle = 'طلب موعد';
$clinicInfo = getClinicInfo($pdo);
$departments = getPublicDepartments($pdo);

$success = null;
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
        $error = 'انتهت صلاحية الجلسة. يرجى إعادة المحاولة';
    } elseif (isset($_SESSION['last_request_time']) && (time() - (int)$_SESSION['last_request_time']) < 60) {
        $error = 'تم إرسال طلب مؤخراً. يرجى الانتظار دقيقة قبل إرسال طلب جديد';
    } else {
        $data = [
            'first_name' => trim($_POST['first_name'] ?? ''),
            'father_name' => trim($_POST['father_name'] ?? ''),
            'last_name' => trim($_POST['last_name'] ?? ''),
            'phone' => trim($_POST['phone'] ?? ''),
            'email' => trim($_POST['email'] ?? ''),
            'gender' => $_POST['gender'] ?? 'MALE',
            'dob' => $_POST['dob'] ?? null,
            'department_id' => (int)($_POST['department_id'] ?? 0),
            'complaint' => trim($_POST['complaint'] ?? ''),
        ];

        if (empty($data['first_name']) || empty($data['last_name']) || empty($data['phone']) || empty($data['complaint'])) {
            $error = 'يرجى ملء الحقول الإلزامية (الاسم، الهاتف، الشكاية)';
        } elseif (!$data['department_id']) {
            $error = 'يرجى اختيار العيادة';
        } elseif (!preg_match('/^[0-9+\-\s]{8,20}$/', $data['phone'])) {
            $error = 'رقم الهاتف غير صحيح';
        } else {
            try {
                $result = createWaitingRequest($pdo, $data);
                $dept = null;
                foreach ($departments as $d) {
                    if ((int)$d['id'] === $data['department_id']) { $dept = $d['department_name']; break; }
                }
                notifyAppointmentRequestReceived($pdo, $result['patient_id'], $dept ?: 'العيادة', $result['request_number']);
                $_SESSION['last_request_time'] = time();
                $success = [
                    'request_number' => $result['request_number'],
                    'department_name' => $dept ?: '',
                    'existing' => $result['existing'],
                ];
            } catch (Exception $e) {
                error_log("Online request error: " . $e->getMessage());
                $error = 'حدث خطأ في النظام. يرجى المحاولة لاحقاً';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $pageTitle; ?> | <?php echo htmlspecialchars($clinicInfo['name_ar'] ?? 'MMC'); ?></title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/all.min.css">
    <style>
        @font-face { font-family: 'MF SADU'; src: url('<?php echo BASE_URL; ?>/assets/fonts/MF_SADU/MF_SADU_Regular.ttf') format('truetype'); font-weight: 400; font-style: normal; font-display: swap; }
        @font-face { font-family: 'MF SADU'; src: url('<?php echo BASE_URL; ?>/assets/fonts/MF_SADU/MF_SADU_Medium.ttf') format('truetype'); font-weight: 500; font-style: normal; font-display: swap; }
        @font-face { font-family: 'MF SADU'; src: url('<?php echo BASE_URL; ?>/assets/fonts/MF_SADU/MF_SADU_Thin.ttf') format('truetype'); font-weight: 300; font-style: normal; font-display: swap; }
        :root { --be-bg: #E3CAA5; --be-primary: #6E4B2A; --be-primary-dark: #4A331C; --be-accent: #D4AF37; --be-text: #3E2A1A; --be-text-muted: #7A5A3A; --be-white: #FFFFFF; }
        body { background: linear-gradient(135deg, #E3CAA5 0%, #D4AF37 100%); min-height: 100vh; font-family: 'MF SADU', 'Tajawal', 'Segoe UI', Tahoma, sans-serif; color: #3E2A1A; }
        .booking-container { max-width: 760px; margin: 40px auto; padding: 0 15px; }
        .clinic-brand { text-align: center; margin-bottom: 10px; }
        .clinic-brand h2 { color: #6E4B2A; font-weight: 700; font-size: 2.25rem; font-family: 'MF SADU', 'Tajawal', sans-serif; }
        .clinic-brand p { color: #7A5A3A; }
        .booking-header { text-align: center; margin-bottom: 30px; }
        .booking-header h1 { color: #6E4B2A; font-weight: 700; font-size: 2.85rem; font-family: 'MF SADU', 'Tajawal', sans-serif; }
        .booking-header p { color: #7A5A3A; font-size: 1.53rem; }
        .booking-card { background: #D4AF37; border-radius: 20px; box-shadow: 0 10px 40px rgba(62,42,26,0.12); padding: 35px; margin-bottom: 25px; border: 1px solid #D4AF37; }
        .booking-card h4 { color: #6E4B2A; font-weight: 600; margin-bottom: 20px; display: flex; align-items: center; gap: 10px; font-family: 'MF SADU', 'Tajawal', sans-serif; font-size: 1.8rem; }
        .form-label { font-weight: 600; color: #4A331C; font-size: 1.35rem; }
        .form-control, .form-select { border-radius: 12px; border: 2px solid #E3CAA5; padding: 12px 16px; font-size: 1.425rem; transition: all 0.3s; background: #E3CAA5; color: #3E2A1A; }
        .form-control:focus, .form-select:focus { border-color: #6E4B2A; box-shadow: 0 0 0 3px rgba(110,75,42,0.15); background: #D4AF37; }
        textarea.form-control { min-height: 110px; resize: vertical; }
        .btn-submit { background: linear-gradient(135deg, #6E4B2A, #4A331C); color: #FFFFFF; border: none; border-radius: 12px; padding: 14px 40px; font-weight: 600; font-size: 1.5rem; transition: all 0.3s; width: 100%; font-family: 'MF SADU', 'Tajawal', sans-serif; }
        .btn-submit:hover { transform: translateY(-2px); box-shadow: 0 6px 20px rgba(110,75,42,0.4); color: #FFFFFF; }
        .btn-submit:disabled { opacity: 0.6; cursor: not-allowed; transform: none; }
        .success-icon { width: 80px; height: 80px; border-radius: 50%; background: linear-gradient(135deg, #D4AF37, #6E4B2A); color: #fff; display: flex; align-items: center; justify-content: center; font-size: 2.5rem; margin: 0 auto 20px; }
        .info-banner { background: #E3CAA5; border: 1px solid #D4AF37; color: #4A331C; border-radius: 14px; padding: 14px 18px; font-size: 1.35rem; margin-bottom: 25px; display: flex; align-items: flex-start; gap: 10px; }
        .clinic-footer-bar { text-align: center; padding: 20px; color: #7A5A3A; font-size: 1.275rem; }
        .summary-item { display: flex; justify-content: space-between; padding: 12px 0; border-bottom: 1px solid #E3CAA5; }
        .summary-item:last-child { border-bottom: none; }
        .summary-label { color: #7A5A3A; font-weight: 500; }
        .summary-value { color: #3E2A1A; font-weight: 600; }
        .hidden { display: none; }
        .spinner { display: inline-block; width: 20px; height: 20px; border: 3px solid rgba(255,255,255,0.3); border-radius: 50%; border-top-color: #fff; animation: spin 0.6s linear infinite; vertical-align: middle; margin-left: 8px; }
        @keyframes spin { to { transform: rotate(360deg); } }
        @media (max-width: 768px) { .booking-card { padding: 20px; } }
    </style>
</head>
<body>
    <div class="text-center py-3" style="background:rgba(212,175,55,0.6);backdrop-filter:blur(6px);border-bottom:1px solid #D4AF37;margin-bottom:10px;">
        <a href="https://becenter.co/" style="color:#6E4B2A;font-weight:700;text-decoration:none;font-family:'MF SADU','Tajawal',sans-serif;font-size:1.1rem;"><i class="fas fa-arrow-right me-2"></i>العودة للصفحة الرئيسية</a>
    </div>
    <div class="booking-container">
        <div class="clinic-brand">
            <h2><img src="<?php echo BASE_URL; ?>/assets/images/be_logo.jpg" alt="Be" style="height:46px;width:auto;vertical-align:middle;margin-left:8px;border-radius:8px;"> <?php echo htmlspecialchars($clinicInfo['name_ar'] ?? 'المركز الطبي'); ?></h2>
            <p class="text-muted"><?php echo htmlspecialchars($clinicInfo['address'] ?? ''); ?></p>
        </div>

        <div class="booking-header">
            <h1>طلب موعد</h1>
            <p>أخبرنا بالعيادة والشكاية، وسيقوم فريق الاستقبال بتحديد موعد مناسب لك</p>
        </div>

        <div class="info-banner">
            <i class="fas fa-info-circle mt-1"></i>
            <div>بعد تسجيل الطلب سيقوم موظف الاستقبال بتحديد موعدك والتواصل معك عبر <strong>واتساب</strong> لتأكيده.</div>
        </div>

        <?php if ($success): ?>
            <div class="booking-card text-center">
                <div class="success-icon"><i class="fas fa-check"></i></div>
                <h3 class="text-success">تم تسجيل طلبكم بنجاح!</h3>
                <p class="text-muted">سيتواصل معكم فريق الاستقبال لتحديد الموعد وتأكيده عبر واتساب</p>
                <div class="row justify-content-center mt-4">
                    <div class="col-md-6 text-start">
                        <div class="summary-item"><span class="summary-label">رقم الطلب</span><span class="summary-value" dir="ltr">#<?php echo $success['request_number']; ?></span></div>
                        <div class="summary-item"><span class="summary-label">العيادة</span><span class="summary-value"><?php echo htmlspecialchars($success['department_name']); ?></span></div>
                    </div>
                </div>
                <?php if (!empty($success['existing'])): ?>
                    <div class="alert alert-info mt-3 mb-0"><i class="fas fa-info-circle"></i> يوجد طلب سابق لك في هذه العيادة بانتظار الحجز — سيتم استكماله.</div>
                <?php endif; ?>
                <a href="<?php echo BASE_URL; ?>/pages/online_booking/index.php" class="btn btn-primary mt-4 px-5"><i class="fas fa-plus"></i> طلب موعد جديد</a>
            </div>
        <?php else: ?>
            <div class="booking-card">
                <h4><i class="fas fa-notes-medical" style="color:#E3CAA5;"></i> معلومات الطلب</h4>

                <?php if ($error): ?>
                    <div class="alert alert-danger"><i class="fas fa-exclamation-triangle me-1"></i> <?php echo htmlspecialchars($error); ?></div>
                <?php endif; ?>

                <form method="post" action="<?php echo BASE_URL; ?>/pages/online_booking/index.php" id="requestForm">
                    <input type="hidden" name="csrf_token" value="<?php echo $_SESSION['csrf_token'] ?? ''; ?>">

                    <div class="row">
                        <div class="col-md-4 mb-3">
                            <label class="form-label">الاسم الأول *</label>
                            <input type="text" class="form-control" name="first_name" id="firstName" required autocomplete="given-name">
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label">اسم الأب</label>
                            <input type="text" class="form-control" name="father_name" autocomplete="additional-name">
                        </div>
                        <div class="col-md-4 mb-3">
                            <label class="form-label">اسم العائلة *</label>
                            <input type="text" class="form-control" name="last_name" id="lastName" required autocomplete="family-name">
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">رقم الهاتف * <small class="text-muted">(سنوافيك عبر واتساب)</small></label>
                            <input type="tel" class="form-control" name="phone" id="phone" required autocomplete="tel" placeholder="09XXXXXXXX">
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">العيادة *</label>
                            <select class="form-select" name="department_id" id="department" required>
                                <option value="">اختر العيادة</option>
                                <?php foreach ($departments as $d): ?>
                                    <option value="<?php echo (int)$d['id']; ?>"><?php echo htmlspecialchars($d['department_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">الجنس</label>
                            <select class="form-select" name="gender">
                                <option value="MALE">ذكر</option>
                                <option value="FEMALE">أنثى</option>
                            </select>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">تاريخ الميلاد</label>
                            <input type="date" class="form-control" name="dob">
                        </div>
                        <div class="col-12 mb-3">
                            <label class="form-label">الشكاية / سبب الزيارة *</label>
                            <textarea class="form-control" name="complaint" id="complaint" required placeholder="صف لنا الشكاية أو سبب الزيارة باختصار..."></textarea>
                        </div>
                    </div>

                    <button type="submit" class="btn-submit mt-2" id="submitBtn"><i class="fas fa-paper-plane me-2"></i>إرسال الطلب</button>
                </form>
            </div>
        <?php endif; ?>
    </div>

    <div class="clinic-footer-bar">
        <?php echo htmlspecialchars($clinicInfo['name_ar'] ?? 'MMC'); ?> &copy; <?php echo date('Y'); ?> | جميع الحقوق محفوظة
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/jquery-3.7.1.min.js"></script>
    <script src="<?php echo BASE_URL; ?>/assets/js/bootstrap.bundle.min.js"></script>
    <script>
        document.getElementById('requestForm')?.addEventListener('submit', function(e) {
            const fn = document.getElementById('firstName').value.trim();
            const ln = document.getElementById('lastName').value.trim();
            const ph = document.getElementById('phone').value.trim();
            const dp = document.getElementById('department').value;
            const comp = document.getElementById('complaint').value.trim();
            if (!fn || !ln || !ph || !dp || !comp) {
                e.preventDefault();
                alert('يرجى ملء الحقول الإلزامية');
                return;
            }
            const btn = document.getElementById('submitBtn');
            btn.disabled = true;
            btn.innerHTML = 'جاري إرسال الطلب <span class="spinner"></span>';
        });
    </script>
</body>
</html>