<?php
require_once __DIR__ . '/config.php';
requirePatientLogin();

$prescriptions = getPatientPrescriptions($pdo, $_SESSION['patient_id'], 30);
$clinicInfo = getClinicInfo($pdo);

$statusMap = ['ACTIVE' => 'bg-success', 'COMPLETED' => 'bg-info', 'CANCELLED' => 'bg-danger', 'EXPIRED' => 'bg-secondary'];
$statusLabel = ['ACTIVE' => 'نشطة', 'COMPLETED' => 'مكتملة', 'CANCELLED' => 'ملغية', 'EXPIRED' => 'منتهية'];
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>الوصفات الطبية | بوابة المريض</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/all.min.css">
    <style>
        body { background: #f8fafc; font-family: 'Segoe UI', Tahoma, sans-serif; }
        .page-header { background: linear-gradient(135deg, #4299e1, #3182ce); color: #fff; padding: 20px 0; }
        .section-card { background: #fff; border-radius: 16px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); padding: 20px; margin-bottom: 20px; }
        .nav-link { border-radius: 12px; padding: 10px 16px; color: #4a5568; font-weight: 500; }
        .nav-link:hover { background: rgba(66,153,225,0.05); color: #4299e1; }
        .nav-link.active { background: rgba(66,153,225,0.1); color: #4299e1; font-weight: 600; }
        .prescription-item { padding: 15px 0; border-bottom: 1px solid #f0f0f0; }
        .prescription-item:last-child { border-bottom: none; }
        .badge-status { font-size: 0.75rem; padding: 4px 12px; border-radius: 20px; }
        .empty-state { text-align: center; padding: 40px; color: #a0aec0; }
        .empty-state i { font-size: 3rem; margin-bottom: 15px; }
        .med-item { background: #f8fafc; border-radius: 8px; padding: 8px 12px; margin: 4px 0; font-size: 0.9rem; }
    </style>
</head>
<body>
    <div class="page-header">
        <div class="container d-flex justify-content-between align-items-center">
            <h5 class="mb-0"><i class="fas fa-prescription me-2"></i> الوصفات الطبية</h5>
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
                    <a href="prescriptions.php" class="nav-link d-block active"><i class="fas fa-prescription me-2"></i> الوصفات الطبية</a>
                    <a href="invoices.php" class="nav-link d-block"><i class="fas fa-file-invoice me-2"></i> الفواتير</a>
                    <a href="profile.php" class="nav-link d-block"><i class="fas fa-user-cog me-2"></i> الملف الشخصي</a>
                </div>
            </div>
            <div class="col-lg-9">
                <div class="section-card">
                    <h6><i class="fas fa-list text-info me-2"></i> الوصفات الطبية</h6>
                    <?php if (empty($prescriptions)): ?>
                        <div class="empty-state"><i class="fas fa-prescription"></i><p>لا توجد وصفات طبية</p></div>
                    <?php else: ?>
                        <?php foreach ($prescriptions as $p): ?>
                            <div class="prescription-item">
                                <div class="d-flex justify-content-between">
                                    <div>
                                        <strong>رقم الوصفة:</strong> <?php echo htmlspecialchars($p['prescription_number']); ?>
                                        <br><small class="text-muted">د. <?php echo htmlspecialchars($p['doc_first'] . ' ' . $p['doc_last']); ?> | <?php echo date('Y-m-d', strtotime($p['prescription_date'])); ?></small>
                                    </div>
                                    <div><span class="badge <?php echo $statusMap[$p['status']] ?? 'bg-secondary'; ?> badge-status"><?php echo $statusLabel[$p['status']] ?? $p['status']; ?></span></div>
                                </div>
                                <?php
                                $stmt = $pdo->prepare("SELECT * FROM prescription_items WHERE prescription_id = ?");
                                $stmt->execute([$p['id']]);
                                $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
                                if ($items): ?>
                                    <div class="mt-2">
                                        <?php foreach ($items as $item): ?>
                                            <div class="med-item">
                                                <strong><?php echo htmlspecialchars($item['medication_name']); ?></strong>
                                                <span class="text-muted me-2">| <?php echo htmlspecialchars($item['dosage']); ?> - <?php echo htmlspecialchars($item['frequency']); ?><?php echo $item['duration'] ? ' - ' . htmlspecialchars($item['duration']) : ''; ?></span>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                                <?php if ($p['notes']): ?>
                                    <div class="mt-1"><small class="text-muted"><i class="fas fa-sticky-note"></i> <?php echo nl2br(htmlspecialchars($p['notes'])); ?></small></div>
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