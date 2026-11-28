<?php
require_once __DIR__ . '/config.php';
requirePatientLogin();

$patient = getPatientData($pdo, $_SESSION['patient_id']);
$clinicInfo = getClinicInfo($pdo);
$message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = trim($_POST['email'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $emergencyName = trim($_POST['emergency_contact_name'] ?? '');
    $emergencyPhone = trim($_POST['emergency_contact_phone'] ?? '');

    try {
        $stmt = $pdo->prepare("UPDATE patients SET email = ?, phone = ?, address = ?, emergency_contact_name = ?, emergency_contact_phone = ? WHERE id = ?");
        $stmt->execute([$email, $phone, $address, $emergencyName, $emergencyPhone, $_SESSION['patient_id']]);
        $message = 'تم تحديث المعلومات بنجاح';
        $patient = getPatientData($pdo, $_SESSION['patient_id']);

        // Update portal account email
        if ($email) {
            $stmt = $pdo->prepare("UPDATE patient_portal_accounts SET email = ? WHERE patient_id = ?");
            $stmt->execute([$email, $_SESSION['patient_id']]);
        }
    } catch (Exception $e) {
        $message = 'حدث خطأ أثناء تحديث المعلومات';
    }
}

// Password change
$passMessage = '';
if (isset($_POST['change_password'])) {
    $current = $_POST['current_password'] ?? '';
    $newPass = $_POST['new_password'] ?? '';
    $confirmPass = $_POST['confirm_password'] ?? '';

    $account = getPortalAccount($pdo, $_SESSION['patient_id']);
    if ($account && password_verify($current, $account['password'])) {
        if ($newPass === $confirmPass && strlen($newPass) >= 6) {
            $stmt = $pdo->prepare("UPDATE patient_portal_accounts SET password = ? WHERE patient_id = ?");
            $stmt->execute([password_hash($newPass, PASSWORD_DEFAULT), $_SESSION['patient_id']]);
            $passMessage = 'تم تغيير كلمة المرور بنجاح';
        } else {
            $passMessage = 'كلمة المرور الجديدة غير متطابقة أو أقل من 6 أحرف';
        }
    } else {
        $passMessage = 'كلمة المرور الحالية غير صحيحة';
    }
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>الملف الشخصي | بوابة المريض</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/all.min.css">
    <style>
        body { background: #f8fafc; font-family: 'Segoe UI', Tahoma, sans-serif; }
        .page-header { background: linear-gradient(135deg, #667eea, #764ba2); color: #fff; padding: 20px 0; }
        .section-card { background: #fff; border-radius: 16px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); padding: 20px; margin-bottom: 20px; }
        .nav-link { border-radius: 12px; padding: 10px 16px; color: #4a5568; font-weight: 500; }
        .nav-link:hover { background: rgba(102,126,234,0.05); color: #667eea; }
        .nav-link.active { background: rgba(102,126,234,0.1); color: #667eea; font-weight: 600; }
        .form-control { border-radius: 12px; border: 2px solid #e2e8f0; padding: 10px 14px; }
        .form-control:focus { border-color: #667eea; box-shadow: 0 0 0 3px rgba(102,126,234,0.15); }
        .btn-primary-custom { background: linear-gradient(135deg, #667eea, #764ba2); color: #fff; border: none; border-radius: 12px; padding: 10px 24px; }
        .btn-primary-custom:hover { color: #fff; box-shadow: 0 4px 15px rgba(102,126,234,0.3); }
        .alert { border-radius: 12px; }
    </style>
</head>
<body>
    <div class="page-header">
        <div class="container d-flex justify-content-between align-items-center">
            <h5 class="mb-0"><i class="fas fa-user-cog me-2"></i> الملف الشخصي</h5>
            <a href="dashboard.php" class="btn btn-outline-light btn-sm"><i class="fas fa-arrow-right"></i> العودة</a>
        </div>
    </div>
    <div class="container mt-4">
        <div class="row">
            <div class="col-lg-3 mb-4">
                <div class="section-card p-3">
                    <a href="dashboard.php" class="nav-link d-block"><i class="fas fa-chart-pie me-2"></i> لوحة التحكم</a>
                    <a href="appointments.php" class="nav-link d-block"><i class="fas fa-calendar-check me-2"></i> المواعيد</a>
                    <a href="medical_records.php" class="nav-link d-block"><i class="fas fa-notes-medical me-2"></i> السجلات الطبية</a>
                    <a href="prescriptions.php" class="nav-link d-block"><i class="fas fa-prescription me-2"></i> الوصفات الطبية</a>
                    <a href="invoices.php" class="nav-link d-block"><i class="fas fa-file-invoice me-2"></i> الفواتير</a>
                    <a href="profile.php" class="nav-link d-block active"><i class="fas fa-user-cog me-2"></i> الملف الشخصي</a>
                </div>
            </div>
            <div class="col-lg-9">
                <?php if ($message): ?><div class="alert alert-success py-2"><?php echo htmlspecialchars($message); ?></div><?php endif; ?>
                <?php if ($passMessage): ?><div class="alert alert-<?php echo strpos($passMessage, 'خطأ') !== false ? 'danger' : 'success'; ?> py-2"><?php echo htmlspecialchars($passMessage); ?></div><?php endif; ?>

                <div class="row">
                    <div class="col-md-6">
                        <div class="section-card">
                            <h6><i class="fas fa-edit text-primary me-2"></i> تعديل المعلومات الشخصية</h6>
                            <form method="post">
                                <div class="mb-3">
                                    <label class="form-label fw-bold">الاسم</label>
                                    <input type="text" class="form-control" value="<?php echo htmlspecialchars($patient['first_name'] . ' ' . $patient['father_name'] . ' ' . $patient['last_name']); ?>" disabled>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label fw-bold">رقم الملف</label>
                                    <input type="text" class="form-control" value="<?php echo htmlspecialchars($patient['patient_number']); ?>" disabled>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label fw-bold">رقم الهاتف</label>
                                    <input type="tel" class="form-control" name="phone" value="<?php echo htmlspecialchars($patient['phone'] ?? $patient['mobile']); ?>">
                                </div>
                                <div class="mb-3">
                                    <label class="form-label fw-bold">البريد الإلكتروني</label>
                                    <input type="email" class="form-control" name="email" value="<?php echo htmlspecialchars($patient['email'] ?? ''); ?>">
                                </div>
                                <div class="mb-3">
                                    <label class="form-label fw-bold">العنوان</label>
                                    <textarea class="form-control" name="address" rows="2"><?php echo htmlspecialchars($patient['address'] ?? ''); ?></textarea>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label fw-bold">جهة اتصال طارئة - الاسم</label>
                                    <input type="text" class="form-control" name="emergency_contact_name" value="<?php echo htmlspecialchars($patient['emergency_contact_name'] ?? ''); ?>">
                                </div>
                                <div class="mb-3">
                                    <label class="form-label fw-bold">جهة اتصال طارئة - الهاتف</label>
                                    <input type="tel" class="form-control" name="emergency_contact_phone" value="<?php echo htmlspecialchars($patient['emergency_contact_phone'] ?? ''); ?>">
                                </div>
                                <button type="submit" class="btn-primary-custom w-100"><i class="fas fa-save me-2"></i> حفظ التغييرات</button>
                            </form>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="section-card">
                            <h6><i class="fas fa-lock text-warning me-2"></i> تغيير كلمة المرور</h6>
                            <form method="post">
                                <div class="mb-3">
                                    <label class="form-label fw-bold">كلمة المرور الحالية</label>
                                    <input type="password" class="form-control" name="current_password" required>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label fw-bold">كلمة المرور الجديدة</label>
                                    <input type="password" class="form-control" name="new_password" required minlength="6">
                                </div>
                                <div class="mb-3">
                                    <label class="form-label fw-bold">تأكيد كلمة المرور الجديدة</label>
                                    <input type="password" class="form-control" name="confirm_password" required minlength="6">
                                </div>
                                <button type="submit" name="change_password" class="btn btn-warning w-100"><i class="fas fa-key me-2"></i> تغيير كلمة المرور</button>
                            </form>
                        </div>
                        <div class="section-card">
                            <h6><i class="fas fa-info-circle text-info me-2"></i> معلومات إضافية</h6>
                            <div class="d-flex justify-content-between py-2 border-bottom"><span class="text-muted">تاريخ الميلاد</span><span><?php echo $patient['date_of_birth'] ? date('Y-m-d', strtotime($patient['date_of_birth'])) : '---'; ?></span></div>
                            <div class="d-flex justify-content-between py-2 border-bottom"><span class="text-muted">الجنس</span><span><?php echo $patient['gender'] === 'FEMALE' ? 'أنثى' : ($patient['gender'] === 'MALE' ? 'ذكر' : '---'); ?></span></div>
                            <div class="d-flex justify-content-between py-2 border-bottom"><span class="text-muted">فصيلة الدم</span><span><?php echo htmlspecialchars($patient['blood_type'] ?? '---'); ?></span></div>
                            <div class="d-flex justify-content-between py-2 border-bottom"><span class="text-muted">الحالة الاجتماعية</span><span><?php echo ['SINGLE' => 'أعزب', 'MARRIED' => 'متزوج', 'DIVORCED' => 'مطلق', 'WIDOWED' => 'أرمل'][$patient['marital_status'] ?? ''] ?? '---'; ?></span></div>
                            <div class="d-flex justify-content-between py-2"><span class="text-muted">رقم التأمين</span><span><?php echo htmlspecialchars($patient['insurance_number'] ?? '---'); ?></span></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <div class="text-center py-3 text-muted" style="font-size:0.85rem"><?php echo htmlspecialchars($clinicInfo['name_ar'] ?? 'MMC'); ?> &copy; <?php echo date('Y'); ?></div>
</body>
</html>