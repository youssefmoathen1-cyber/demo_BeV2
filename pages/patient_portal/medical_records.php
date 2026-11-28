<?php
require_once __DIR__ . '/config.php';
requirePatientLogin();

$records = getPatientMedicalRecords($pdo, $_SESSION['patient_id'], 30);
$clinicInfo = getClinicInfo($pdo);
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>السجلات الطبية | بوابة المريض</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/all.min.css">
    <style>
        body { background: #f8fafc; font-family: 'Segoe UI', Tahoma, sans-serif; }
        .page-header { background: linear-gradient(135deg, #48bb78, #38a169); color: #fff; padding: 20px 0; }
        .section-card { background: #fff; border-radius: 16px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); padding: 20px; margin-bottom: 20px; }
        .nav-link { border-radius: 12px; padding: 10px 16px; color: #4a5568; font-weight: 500; }
        .nav-link:hover { background: rgba(72,187,120,0.05); color: #48bb78; }
        .nav-link.active { background: rgba(72,187,120,0.1); color: #48bb78; font-weight: 600; }
        .record-item { padding: 15px 0; border-bottom: 1px solid #f0f0f0; }
        .record-item:last-child { border-bottom: none; }
        .badge-status { font-size: 0.75rem; padding: 4px 12px; border-radius: 20px; }
        .empty-state { text-align: center; padding: 40px; color: #a0aec0; }
        .empty-state i { font-size: 3rem; margin-bottom: 15px; }
        .record-detail { background: #f8fafc; border-radius: 12px; padding: 15px; margin-top: 10px; font-size: 0.9rem; }
        .record-detail p { margin-bottom: 8px; }
    </style>
</head>
<body>
    <div class="page-header">
        <div class="container d-flex justify-content-between align-items-center">
            <h5 class="mb-0"><i class="fas fa-notes-medical me-2"></i> السجلات الطبية</h5>
            <a href="dashboard.php" class="btn btn-outline-light btn-sm"><i class="fas fa-arrow-right"></i> العودة</a>
        </div>
    </div>
    <div class="container mt-4">
        <div class="row">
            <div class="col-lg-3 mb-4">
                <div class="section-card p-3">
                    <a href="dashboard.php" class="nav-link d-block"><i class="fas fa-chart-pie me-2"></i> لوحة التحكم</a>
                    <a href="appointments.php" class="nav-link d-block"><i class="fas fa-calendar-check me-2"></i> المواعيد</a>
                    <a href="medical_records.php" class="nav-link d-block active"><i class="fas fa-notes-medical me-2"></i> السجلات الطبية</a>
                    <a href="prescriptions.php" class="nav-link d-block"><i class="fas fa-prescription me-2"></i> الوصفات الطبية</a>
                    <a href="invoices.php" class="nav-link d-block"><i class="fas fa-file-invoice me-2"></i> الفواتير</a>
                    <a href="profile.php" class="nav-link d-block"><i class="fas fa-user-cog me-2"></i> الملف الشخصي</a>
                </div>
            </div>
            <div class="col-lg-9">
                <div class="section-card">
                    <h6><i class="fas fa-list text-success me-2"></i> السجل الطبي</h6>
                    <?php if (empty($records)): ?>
                        <div class="empty-state"><i class="fas fa-notes-medical"></i><p>لا توجد سجلات طبية بعد</p></div>
                    <?php else: ?>
                        <?php foreach ($records as $r): ?>
                            <div class="record-item">
                                <div class="d-flex justify-content-between align-items-start">
                                    <div>
                                        <strong>تاريخ الزيارة:</strong> <?php echo date('Y-m-d', strtotime($r['record_date'])); ?>
                                        <br><small class="text-muted">د. <?php echo htmlspecialchars($r['doc_first'] . ' ' . $r['doc_last']); ?></small>
                                    </div>
                                    <div>
                                        <?php
                                        $statusMap = ['ACTIVE' => 'bg-primary', 'COMPLETED' => 'bg-success', 'FOLLOW_UP' => 'bg-warning', 'CANCELLED' => 'bg-danger'];
                                        $statusLabel = ['ACTIVE' => 'نشط', 'COMPLETED' => 'مكتمل', 'FOLLOW_UP' => 'متابعة', 'CANCELLED' => 'ملغي'];
                                        ?>
                                        <span class="badge <?php echo $statusMap[$r['status']] ?? 'bg-secondary'; ?> badge-status"><?php echo $statusLabel[$r['status']] ?? $r['status']; ?></span>
                                    </div>
                                </div>
                                <?php if ($r['diagnosis'] || $r['treatment_plan'] || $r['recommendations']): ?>
                                    <div class="record-detail">
                                        <?php if ($r['diagnosis']): ?><p><strong>التشخيص:</strong> <?php echo nl2br(htmlspecialchars($r['diagnosis'])); ?></p><?php endif; ?>
                                        <?php if ($r['treatment_plan']): ?><p><strong>خطة العلاج:</strong> <?php echo nl2br(htmlspecialchars($r['treatment_plan'])); ?></p><?php endif; ?>
                                        <?php if ($r['recommendations']): ?><p><strong>التوصيات:</strong> <?php echo nl2br(htmlspecialchars($r['recommendations'])); ?></p><?php endif; ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <div class="text-center py-3 text-muted" style="font-size:0.85rem"><?php echo htmlspecialchars($clinicInfo['name_ar'] ?? 'MMC'); ?> &copy; <?php echo date('Y'); ?></div>
</body>
</html>