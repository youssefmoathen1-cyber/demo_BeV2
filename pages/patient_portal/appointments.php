<?php
require_once __DIR__ . '/config.php';
requirePatientLogin();

$appointments = getPatientAppointments($pdo, $_SESSION['patient_id'], 50);
$clinicInfo = getClinicInfo($pdo);

$badgeMap = ['SCHEDULED' => 'bg-warning', 'CONFIRMED' => 'bg-info', 'IN_PROGRESS' => 'bg-primary', 'COMPLETED' => 'bg-success', 'CANCELLED' => 'bg-danger', 'NO_SHOW' => 'bg-secondary'];
$labelMap = ['SCHEDULED' => 'مجدول', 'CONFIRMED' => 'مؤكد', 'IN_PROGRESS' => 'قيد التنفيذ', 'COMPLETED' => 'منجز', 'CANCELLED' => 'ملغي', 'NO_SHOW' => 'لم يحضر'];
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>المواعيد | بوابة المريض</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/all.min.css">
    <style>
        body { background: #f8fafc; font-family: 'Segoe UI', Tahoma, sans-serif; }
        .page-header { background: linear-gradient(135deg, #667eea, #764ba2); color: #fff; padding: 20px 0; }
        .section-card { background: #fff; border-radius: 16px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); padding: 20px; margin-bottom: 20px; }
        .badge-status { font-size: 0.75rem; padding: 4px 12px; border-radius: 20px; }
        .table th { font-weight: 600; color: #4a5568; font-size: 0.85rem; }
        .nav-link { border-radius: 12px; padding: 10px 16px; color: #4a5568; font-weight: 500; }
        .nav-link:hover { background: rgba(102,126,234,0.05); color: #667eea; }
        .nav-link.active { background: rgba(102,126,234,0.1); color: #667eea; font-weight: 600; }
        .empty-state { text-align: center; padding: 40px; color: #a0aec0; }
        .empty-state i { font-size: 3rem; margin-bottom: 15px; }
        .btn-primary-custom { background: linear-gradient(135deg, #667eea, #764ba2); color: #fff; border: none; border-radius: 12px; padding: 10px 24px; }
        .btn-primary-custom:hover { color: #fff; box-shadow: 0 4px 15px rgba(102,126,234,0.3); }
    </style>
</head>
<body>
    <div class="page-header">
        <div class="container d-flex justify-content-between align-items-center">
            <h5 class="mb-0"><i class="fas fa-calendar-check me-2"></i> المواعيد</h5>
            <a href="dashboard.php" class="btn btn-outline-light btn-sm"><i class="fas fa-arrow-right"></i> العودة</a>
        </div>
    </div>
    <div class="container mt-4">
        <div class="row">
            <div class="col-lg-3 mb-4">
                <div class="section-card p-3">
                    <a href="dashboard.php" class="nav-link d-block"><i class="fas fa-chart-pie me-2"></i> لوحة التحكم</a>
                    <a href="appointments.php" class="nav-link d-block active"><i class="fas fa-calendar-check me-2"></i> المواعيد</a>
                    <a href="medical_records.php" class="nav-link d-block"><i class="fas fa-notes-medical me-2"></i> السجلات الطبية</a>
                    <a href="prescriptions.php" class="nav-link d-block"><i class="fas fa-prescription me-2"></i> الوصفات الطبية</a>
                    <a href="invoices.php" class="nav-link d-block"><i class="fas fa-file-invoice me-2"></i> الفواتير</a>
                    <a href="profile.php" class="nav-link d-block"><i class="fas fa-user-cog me-2"></i> الملف الشخصي</a>
                    <hr>
                    <a href="../online_booking/index.php" class="btn btn-primary-custom w-100"><i class="fas fa-plus me-2"></i> اطلب موعداً</a>
                </div>
            </div>
            <div class="col-lg-9">
                <div class="section-card">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="mb-0"><i class="fas fa-list text-primary me-2"></i> جميع المواعيد</h6>
                        <a href="../online_booking/index.php" class="btn btn-primary-custom btn-sm"><i class="fas fa-plus"></i> اطلب موعداً</a>
                    </div>
                    <?php if (empty($appointments)): ?>
                        <div class="empty-state"><i class="fas fa-calendar-times"></i><p>لا توجد مواعيد مسجلة</p><a href="../online_booking/index.php" class="btn btn-primary-custom"><i class="fas fa-plus"></i> اطلب موعداً الآن</a></div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle">
                                <thead><tr><th>#</th><th>التاريخ</th><th>الوقت</th><th>الطبيب</th><th>الخدمة</th><th>الحالة</th></tr></thead>
                                <tbody>
                                    <?php foreach ($appointments as $i => $a): ?>
                                        <tr>
                                            <td><?php echo $i + 1; ?></td>
                                            <td><?php echo date('Y-m-d', strtotime($a['appointment_date'])); ?></td>
                                            <td><?php echo formatTime($a['appointment_time']); ?></td>
                                            <td>د. <?php echo htmlspecialchars($a['doc_first'] . ' ' . $a['doc_last']); ?></td>
                                            <td><?php echo htmlspecialchars($a['service_name_ar'] ?? '---'); ?></td>
                                            <td><span class="badge <?php echo $badgeMap[$a['status']] ?? 'bg-secondary'; ?> badge-status"><?php echo $labelMap[$a['status']] ?? $a['status']; ?></span></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <div class="text-center py-3 text-muted" style="font-size:0.85rem"><?php echo htmlspecialchars($clinicInfo['name_ar'] ?? 'MMC'); ?> &copy; <?php echo date('Y'); ?></div>
</body>
</html>