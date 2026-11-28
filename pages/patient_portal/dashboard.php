<?php
require_once __DIR__ . '/config.php';
requirePatientLogin();

$patient = getPatientData($pdo, $_SESSION['patient_id']);
$appointments = getPatientAppointments($pdo, $_SESSION['patient_id'], 5);
$visits = getPatientVisits($pdo, $_SESSION['patient_id'], 5);
$clinicInfo = getClinicInfo($pdo);
$portalAccount = getPortalAccount($pdo, $_SESSION['patient_id']);

$upcomingCount = 0;
$completedCount = 0;
foreach ($appointments as $a) {
    if (in_array($a['status'], ['SCHEDULED', 'CONFIRMED'])) $upcomingCount++;
    if ($a['status'] === 'COMPLETED') $completedCount++;
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>لوحة التحكم | بوابة المريض</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/all.min.css">
    <style>
        :root { --primary: #667eea; --secondary: #764ba2; }
        body { background: #f8fafc; font-family: 'Segoe UI', Tahoma, sans-serif; }
        .portal-header { background: linear-gradient(135deg, var(--primary), var(--secondary)); color: #fff; padding: 20px 0; }
        .portal-header h5 { font-weight: 700; margin: 0; }
        .portal-header .patient-name { font-size: 1.1rem; opacity: 0.9; }
        .stats-card { background: #fff; border-radius: 16px; padding: 20px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); text-align: center; height: 100%; }
        .stats-card .num { font-size: 2rem; font-weight: 700; color: var(--primary); }
        .stats-card .label { color: #718096; font-size: 0.85rem; font-weight: 500; }
        .stats-card .icon { font-size: 1.5rem; color: var(--primary); opacity: 0.5; }
        .section-card { background: #fff; border-radius: 16px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); padding: 20px; margin-bottom: 20px; }
        .section-card h6 { font-weight: 700; color: #2d3748; margin-bottom: 15px; display: flex; align-items: center; gap: 8px; }
        .badge-status { font-size: 0.75rem; padding: 4px 12px; border-radius: 20px; }
        .nav-link { border-radius: 12px; padding: 10px 16px; color: #4a5568; font-weight: 500; transition: all 0.3s; }
        .nav-link:hover { background: rgba(102,126,234,0.05); color: var(--primary); }
        .nav-link.active { background: rgba(102,126,234,0.1); color: var(--primary); font-weight: 600; }
        .appointment-item { padding: 12px 0; border-bottom: 1px solid #f0f0f0; }
        .appointment-item:last-child { border-bottom: none; }
        .btn-primary-custom { background: linear-gradient(135deg, var(--primary), var(--secondary)); color: #fff; border: none; border-radius: 12px; padding: 10px 24px; font-weight: 500; }
        .btn-primary-custom:hover { transform: translateY(-2px); box-shadow: 0 4px 15px rgba(102,126,234,0.3); color: #fff; }
        .patient-info-item { display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid #f5f5f5; font-size: 0.9rem; }
        .patient-info-item:last-child { border-bottom: none; }
        .patient-info-item .label { color: #718096; }
        .patient-info-item .value { color: #2d3748; font-weight: 500; }
        .empty-state { text-align: center; padding: 30px; color: #a0aec0; }
        .empty-state i { font-size: 2.5rem; margin-bottom: 10px; }
    </style>
</head>
<body>
    <div class="portal-header">
        <div class="container">
            <div class="d-flex justify-content-between align-items-center">
                <div>
                    <h5><i class="fas fa-user-circle me-2"></i> بوابة المريض</h5>
                    <div class="patient-name">مرحباً، <?php echo htmlspecialchars($patient['first_name'] . ' ' . $patient['last_name']); ?></div>
                </div>
                <a href="logout.php" class="btn btn-outline-light btn-sm"><i class="fas fa-sign-out-alt"></i> تسجيل خروج</a>
            </div>
        </div>
    </div>

    <div class="container mt-4">
        <div class="row">
            <div class="col-lg-3 mb-4">
                <div class="section-card p-0">
                    <div class="p-3 border-bottom">
                        <div class="text-center mb-3">
                            <div style="width:60px;height:60px;border-radius:50%;background:linear-gradient(135deg,var(--primary),var(--secondary));color:#fff;display:flex;align-items:center;justify-content:center;font-size:1.5rem;margin:10px auto;">
                                <i class="fas fa-user"></i>
                            </div>
                            <h6 class="mb-0"><?php echo htmlspecialchars($patient['first_name'] . ' ' . $patient['father_name'] . ' ' . $patient['last_name']); ?></h6>
                            <small class="text-muted">رقم الملف: <?php echo htmlspecialchars($patient['patient_number']); ?></small>
                        </div>
                    </div>
                    <div class="p-2">
                        <a href="dashboard.php" class="nav-link active"><i class="fas fa-chart-pie me-2"></i> لوحة التحكم</a>
                        <a href="appointments.php" class="nav-link"><i class="fas fa-calendar-check me-2"></i> المواعيد</a>
                        <a href="medical_records.php" class="nav-link"><i class="fas fa-notes-medical me-2"></i> السجلات الطبية</a>
                        <a href="prescriptions.php" class="nav-link"><i class="fas fa-prescription me-2"></i> الوصفات الطبية</a>
                        <a href="invoices.php" class="nav-link"><i class="fas fa-file-invoice me-2"></i> الفواتير</a>
                        <a href="profile.php" class="nav-link"><i class="fas fa-user-cog me-2"></i> الملف الشخصي</a>
                        <a href="../online_booking/index.php" class="nav-link"><i class="fas fa-calendar-plus me-2"></i> اطلب موعداً</a>
                    </div>
                </div>
            </div>

            <div class="col-lg-9">
                <div class="row mb-4">
                    <div class="col-md-3 col-6 mb-3">
                        <div class="stats-card"><div class="num"><?php echo $upcomingCount; ?></div><div class="label"><i class="fas fa-calendar-alt icon me-1"></i> مواعيد قادمة</div></div>
                    </div>
                    <div class="col-md-3 col-6 mb-3">
                        <div class="stats-card"><div class="num"><?php echo $completedCount; ?></div><div class="label"><i class="fas fa-check-circle icon me-1"></i> مواعيد منجزة</div></div>
                    </div>
                    <div class="col-md-3 col-6 mb-3">
                        <div class="stats-card"><div class="num"><?php echo count($visits); ?></div><div class="label"><i class="fas fa-clinic-medical icon me-1"></i> زيارات سابقة</div></div>
                    </div>
                    <div class="col-md-3 col-6 mb-3">
                        <div class="stats-card"><div class="num"><?php echo $portalAccount ? 'نعم' : 'لا'; ?></div><div class="label"><i class="fas fa-shield-alt icon me-1"></i> حساب مفعل</div></div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-7">
                        <div class="section-card">
                            <h6><i class="fas fa-calendar-alt text-primary"></i> المواعيد القادمة</h6>
                            <?php if (empty($appointments)): ?>
                                <div class="empty-state"><i class="fas fa-calendar-times"></i><p>لا توجد مواعيد مسجلة</p><a href="../online_booking/index.php" class="btn btn-primary-custom btn-sm"><i class="fas fa-plus"></i> اطلب موعداً</a></div>
                            <?php else: ?>
                                <?php foreach ($appointments as $a): ?>
                                    <div class="appointment-item d-flex justify-content-between align-items-center">
                                        <div>
                                            <div class="fw-bold"><?php echo htmlspecialchars($a['service_name_ar'] ?? 'استشارة'); ?></div>
                                            <small class="text-muted">د. <?php echo htmlspecialchars($a['doc_first'] . ' ' . $a['doc_last']); ?></small>
                                        </div>
                                        <div class="text-start">
                                            <div class="fw-bold" style="font-size:0.9rem"><?php echo date('Y-m-d', strtotime($a['appointment_date'])); ?></div>
                                            <small class="text-muted"><?php echo formatTime($a['appointment_time']); ?></small>
                                        </div>
                                        <div>
                                            <?php
                                            $badgeMap = ['SCHEDULED' => 'bg-warning', 'CONFIRMED' => 'bg-info', 'IN_PROGRESS' => 'bg-primary', 'COMPLETED' => 'bg-success', 'CANCELLED' => 'bg-danger', 'NO_SHOW' => 'bg-secondary'];
                                            $labelMap = ['SCHEDULED' => 'مجدول', 'CONFIRMED' => 'مؤكد', 'IN_PROGRESS' => 'قيد التنفيذ', 'COMPLETED' => 'منجز', 'CANCELLED' => 'ملغي', 'NO_SHOW' => 'لم يحضر'];
                                            ?>
                                            <span class="badge <?php echo $badgeMap[$a['status']] ?? 'bg-secondary'; ?> badge-status"><?php echo $labelMap[$a['status']] ?? $a['status']; ?></span>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>

                        <div class="section-card">
                            <h6><i class="fas fa-clinic-medical text-success"></i> آخر الزيارات</h6>
                            <?php if (empty($visits)): ?>
                                <div class="empty-state"><i class="fas fa-history"></i><p>لا توجد زيارات سابقة</p></div>
                            <?php else: ?>
                                <?php foreach ($visits as $v): ?>
                                    <div class="appointment-item d-flex justify-content-between">
                                        <div>
                                            <div class="fw-bold"><?php echo date('Y-m-d', strtotime($v['visit_date'])); ?></div>
                                            <small class="text-muted">د. <?php echo htmlspecialchars($v['doc_first'] . ' ' . $v['doc_last']); ?></small>
                                        </div>
                                        <div>
                                            <?php
                                            $vBadgeMap = ['CHECKED_IN' => 'bg-info', 'IN_PROGRESS' => 'bg-primary', 'COMPLETED' => 'bg-success', 'CANCELLED' => 'bg-danger'];
                                            $vLabelMap = ['CHECKED_IN' => 'تم التسجيل', 'IN_PROGRESS' => 'قيد العلاج', 'COMPLETED' => 'منجزة', 'CANCELLED' => 'ملغية'];
                                            ?>
                                            <span class="badge <?php echo $vBadgeMap[$v['status']] ?? 'bg-secondary'; ?> badge-status"><?php echo $vLabelMap[$v['status']] ?? $v['status']; ?></span>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="col-md-5">
                        <div class="section-card">
                            <h6><i class="fas fa-id-card text-info"></i> معلوماتي الشخصية</h6>
                            <div class="patient-info-item"><span class="label">الاسم</span><span class="value"><?php echo htmlspecialchars($patient['first_name'] . ' ' . $patient['father_name'] . ' ' . $patient['last_name']); ?></span></div>
                            <div class="patient-info-item"><span class="label">رقم الملف</span><span class="value"><?php echo htmlspecialchars($patient['patient_number']); ?></span></div>
                            <div class="patient-info-item"><span class="label">الهاتف</span><span class="value" dir="ltr"><?php echo htmlspecialchars($patient['phone'] ?: $patient['mobile']); ?></span></div>
                            <div class="patient-info-item"><span class="label">البريد</span><span class="value"><?php echo htmlspecialchars($patient['email'] ?: '---'); ?></span></div>
                            <div class="patient-info-item"><span class="label">تاريخ الميلاد</span><span class="value"><?php echo $patient['date_of_birth'] ? date('Y-m-d', strtotime($patient['date_of_birth'])) : '---'; ?></span></div>
                            <div class="patient-info-item"><span class="label">الجنس</span><span class="value"><?php echo $patient['gender'] === 'FEMALE' ? 'أنثى' : 'ذكر'; ?></span></div>
                            <div class="mt-3"><a href="profile.php" class="btn btn-outline-primary btn-sm w-100"><i class="fas fa-edit"></i> تعديل المعلومات</a></div>
                        </div>

                        <div class="section-card">
                            <h6><i class="fas fa-link text-warning"></i> روابط سريعة</h6>
                            <a href="../online_booking/index.php" class="btn btn-primary-custom w-100 mb-2"><i class="fas fa-calendar-plus me-2"></i> اطلب موعداً جديداً</a>
                            <a href="appointments.php" class="btn btn-outline-primary w-100 mb-2"><i class="fas fa-list me-2"></i> عرض كل المواعيد</a>
                            <a href="medical_records.php" class="btn btn-outline-success w-100 mb-2"><i class="fas fa-notes-medical me-2"></i> سجلي الطبي</a>
                            <a href="prescriptions.php" class="btn btn-outline-info w-100"><i class="fas fa-prescription me-2"></i> وصفاتي الطبية</a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="text-center py-3 text-muted" style="font-size:0.85rem">
        <?php echo htmlspecialchars($clinicInfo['name_ar'] ?? 'MMC'); ?> &copy; <?php echo date('Y'); ?> | بوابة المريض
    </div>

    <script src="<?php echo BASE_URL; ?>/assets/js/jquery.min.js"></script>
    <script src="<?php echo BASE_URL; ?>/assets/js/bootstrap.bundle.min.js"></script>
</body>
</html>