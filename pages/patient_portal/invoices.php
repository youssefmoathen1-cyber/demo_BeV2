<?php
require_once __DIR__ . '/config.php';
requirePatientLogin();

$invoices = getPatientInvoices($pdo, $_SESSION['patient_id'], 30);
$clinicInfo = getClinicInfo($pdo);

$statusMap = ['PAID' => 'bg-success', 'UNPAID' => 'bg-danger', 'PARTIAL' => 'bg-warning', 'CANCELLED' => 'bg-secondary'];
$statusLabel = ['PAID' => 'مدفوعة', 'UNPAID' => 'غير مدفوعة', 'PARTIAL' => 'مدفوعة جزئياً', 'CANCELLED' => 'ملغية'];
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>الفواتير | بوابة المريض</title>
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?php echo BASE_URL; ?>/assets/css/all.min.css">
    <style>
        body { background: #f8fafc; font-family: 'Segoe UI', Tahoma, sans-serif; }
        .page-header { background: linear-gradient(135deg, #ed8936, #dd6b20); color: #fff; padding: 20px 0; }
        .section-card { background: #fff; border-radius: 16px; box-shadow: 0 2px 10px rgba(0,0,0,0.05); padding: 20px; margin-bottom: 20px; }
        .nav-link { border-radius: 12px; padding: 10px 16px; color: #4a5568; font-weight: 500; }
        .nav-link:hover { background: rgba(237,137,54,0.05); color: #ed8936; }
        .nav-link.active { background: rgba(237,137,54,0.1); color: #ed8936; font-weight: 600; }
        .badge-status { font-size: 0.75rem; padding: 4px 12px; border-radius: 20px; }
        .empty-state { text-align: center; padding: 40px; color: #a0aec0; }
        .empty-state i { font-size: 3rem; margin-bottom: 15px; }
        .invoice-item { padding: 12px 0; border-bottom: 1px solid #f0f0f0; }
        .invoice-item:last-child { border-bottom: none; }
        .table th { font-weight: 600; color: #4a5568; font-size: 0.85rem; }
    </style>
</head>
<body>
    <div class="page-header">
        <div class="container d-flex justify-content-between align-items-center">
            <h5 class="mb-0"><i class="fas fa-file-invoice me-2"></i> الفواتير</h5>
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
                    <a href="invoices.php" class="nav-link d-block active"><i class="fas fa-file-invoice me-2"></i> الفواتير</a>
                    <a href="profile.php" class="nav-link d-block"><i class="fas fa-user-cog me-2"></i> الملف الشخصي</a>
                </div>
            </div>
            <div class="col-lg-9">
                <div class="section-card">
                    <h6><i class="fas fa-list text-warning me-2"></i> الفواتير</h6>
                    <?php if (empty($invoices)): ?>
                        <div class="empty-state"><i class="fas fa-file-invoice"></i><p>لا توجد فواتير مسجلة</p></div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle">
                                <thead><tr><th>رقم الفاتورة</th><th>التاريخ</th><th>المبلغ</th><th>الحالة</th></tr></thead>
                                <tbody>
                                    <?php foreach ($invoices as $inv): ?>
                                        <tr>
                                            <td><?php echo htmlspecialchars($inv['invoice_number'] ?? $inv['id']); ?></td>
                                            <td><?php echo date('Y-m-d', strtotime($inv['created_at'])); ?></td>
                                            <td><?php echo number_format((float)($inv['total'] ?? $inv['net_total'] ?? $inv['amount'] ?? 0), 2); ?> <?php echo htmlspecialchars($inv['currency'] ?? 'USD'); ?></td>
                                            <td><span class="badge <?php echo $statusMap[$inv['status']] ?? 'bg-secondary'; ?> badge-status"><?php echo $statusLabel[$inv['status']] ?? $inv['status']; ?></span></td>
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