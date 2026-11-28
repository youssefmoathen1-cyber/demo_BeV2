<?php
require_once '../../config/config.php';
require_once '../../config/permissions.php';

// بداية الجلسة إذا لم تكن بدأت
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user_id'])) {
    header("Location: ../../auth/login.php");
    exit;
}

// التحقق من وجود اتصال قاعدة البيانات
if (!isset($pdo)) {
    die("خطأ في الاتصال بقاعدة البيانات.");
}

// التحقق من الصلاحيات
if (!hasPermission('dental_labs', 'allow_view')) {
    echo "<script>window.location.href = '../../unauthorized.php';</script>";
    exit;
}

// إحصائيات الداشبورد
try {
    // عدد المرضى
    $stmt = $pdo->query("SELECT COUNT(*) as total_patients FROM patients WHERE status = 'ACTIVE'");
    $totalPatients = $stmt->fetch()['total_patients'];
    
    // عدد المواعيد اليوم
    $stmt = $pdo->query("SELECT COUNT(*) as today_appointments FROM appointments WHERE appointment_date = CURDATE()");
    $todayAppointments = $stmt->fetch()['today_appointments'];
    
    // عدد الزيارات النشطة
    $stmt = $pdo->query("SELECT COUNT(*) as active_visits FROM patient_visits WHERE status = 'IN_PROGRESS'");
    $activeVisits = $stmt->fetch()['active_visits'];
    
    // إجمالي الإيرادات اليوم
    $payParams = [];
    $payWhere = "payment_date = CURDATE() AND status = 'COMPLETED'";
    if (!isAdminOrAccountant()) {
        $payWhere .= " AND created_by = ?";
        $payParams[] = $_SESSION['user_id'];
    }
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount_in_usd),0) as today_revenue FROM payments WHERE " . $payWhere);
    $stmt->execute($payParams);
    $todayRevenue = $stmt->fetch()['today_revenue'] ?: 0;
    
} catch (PDOException $e) {
    error_log("خطأ في جلب الإحصائيات: " . $e->getMessage());
    $totalPatients = $todayAppointments = $activeVisits = $todayRevenue = 0;
}
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>لوحة التحكم - مركز بي للتجميل و طب الاسنان</title>
    <link href="../../assets/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/css/all.min.css" rel="stylesheet">
    <link href="../../assets/css/custom.css" rel="stylesheet">
</head>
<body>

    <div class="container-fluid">
        <div class="row">

                <div class="container-fluid">
<?php include '../../includes/header.php'; ?>

                    <div class="page-header fade-in-up">
                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
                            <div>
                                <h2><i class="fas fa-chart-bar me-2"></i>التقارير والإحصائيات</h2>
                                <p class="mb-0 small">تقارير وإحصائيات شاملة للمركز الطبي</p>
                            </div>
                            <button class="btn btn-light" onclick="location.reload()"><i class="fas fa-sync-alt me-2"></i>تحديث</button>
                        </div>
                    </div>

                    <!-- بطاقات الإحصائيات -->
                    <div class="stats-grid mb-4">
                        <div class="stat-card">
                            <div class="stat-value"><?php echo $totalPatients; ?></div>
                            <div class="stat-label">إجمالي المرضى</div>
                        </div>
                        <div class="stat-card">
                            <div class="stat-value"><?php echo $todayAppointments; ?></div>
                            <div class="stat-label">مواعيد اليوم</div>
                        </div>
                        <div class="stat-card">
                            <div class="stat-value"><?php echo $activeVisits; ?></div>
                            <div class="stat-label">زيارات نشطة</div>
                        </div>
                        <div class="stat-card">
                            <div class="stat-value">$<?php echo number_format($todayRevenue, 2); ?></div>
                            <div class="stat-label">إيرادات اليوم (USD)</div>
                        </div>
                    </div>
                    
                    <!-- الرسوم البيانية والإحصائيات -->
                    <div class="row">
                        <div class="col-lg-8">
                            <div class="card shadow mb-4">
                                <div class="card-header py-3 d-flex justify-content-between align-items-center">
                                    <h6 class="m-0 fw-bold text-primary">المواعيد القادمة</h6>
                                </div>
                                <div class="card-body">
                                    <?php
                                    try {
                                        $stmt = $pdo->prepare("
                                            SELECT a.*, p.first_name, p.last_name, p.patient_number,
                                                   e.first_name as doctor_first_name, e.last_name as doctor_last_name,
                                                   d.department_name
                                            FROM appointments a
                                            JOIN patients p ON a.patient_id = p.id
                                            JOIN employees e ON a.doctor_id = e.id
                                            JOIN departments d ON a.department_id = d.id
                                            WHERE a.appointment_date >= CURDATE()
                                            AND a.status IN ('SCHEDULED', 'CONFIRMED')
                                            ORDER BY a.appointment_datetime ASC
                                            LIMIT 10
                                        ");
                                        $stmt->execute();
                                        $upcomingAppointments = $stmt->fetchAll();
                                    } catch (PDOException $e) {
                                        error_log("خطأ في جلب المواعيد القادمة: " . $e->getMessage());
                                        $upcomingAppointments = [];
                                    }
                                    
                                    if (count($upcomingAppointments) > 0) {
                                    ?>
                                    <div class="role-grid">
                                        <?php foreach ($upcomingAppointments as $appointment): ?>
                                        <div class="role-card card-item fade-in-up">
                                            <div class="role-card-header card-item-header">
                                                <div class="d-flex align-items-center gap-3">
                                                    <div class="role-icon-box card-icon-box"><i class="fas fa-user-injured"></i></div>
                                                    <div>
                                                        <div class="role-name-text card-title"><?php echo $appointment['first_name'] . ' ' . $appointment['last_name']; ?></div>
                                                        <div class="role-key-text card-subtitle"><?php echo $appointment['patient_number']; ?></div>
                                                    </div>
                                                </div>
                                                <span class="badge bg-<?php echo $appointment['status'] == 'CONFIRMED' ? 'success' : 'warning'; ?>">
                                                    <?php 
                                                    $statuses = [
                                                        'SCHEDULED' => 'مجدول',
                                                        'CONFIRMED' => 'مؤكد',
                                                        'IN_PROGRESS' => 'قيد التنفيذ',
                                                        'COMPLETED' => 'مكتمل',
                                                        'CANCELLED' => 'ملغى',
                                                        'NO_SHOW' => 'لم يحضر'
                                                    ];
                                                    echo $statuses[$appointment['status']] ?? $appointment['status'];
                                                    ?>
                                                </span>
                                            </div>
                                            <div class="role-card-body card-item-body">
                                                <div class="role-desc card-desc">
                                                    <i class="fas fa-user-md me-1"></i><?php echo $appointment['doctor_first_name'] . ' ' . $appointment['doctor_last_name']; ?>
                                                    <br>
                                                    <i class="fas fa-building me-1"></i><?php echo $appointment['department_name']; ?>
                                                </div>
                                                <div class="role-stats card-stats">
                                                    <span class="role-stat-item card-stat"><i class="fas fa-calendar text-primary"></i><?php echo date('Y/m/d', strtotime($appointment['appointment_date'])); ?></span>
                                                    <span class="role-stat-item card-stat"><i class="fas fa-clock text-success"></i><?php echo formatTime($appointment['appointment_time']); ?></span>
                                                </div>
                                            </div>
                                        </div>
                                        <?php endforeach; ?>
                                    </div>
                                    <?php } else { ?>
                                    <div class="empty-state">
                                        <i class="fas fa-calendar-times"></i>
                                        <h4>لا توجد مواعيد قادمة</h4>
                                    </div>
                                    <?php } ?>
                                    
                                </div>
                            </div>
                        </div>
                        
                        <div class="col-lg-4">
                            <div class="card shadow mb-4">
                                <div class="card-header py-3">
                                    <h6 class="m-0 fw-bold text-primary">إحصائيات سريعة</h6>
                                </div>
                                <div class="card-body">
                                    <div class="list-group list-group-flush">
                                        <div class="list-group-item d-flex justify-content-between align-items-center">
                                            <span>المرضى الجدد هذا الشهر</span>
                                            <span class="badge bg-primary rounded-pill">
                                                <?php
                                                try {
                                                    $stmt = $pdo->query("SELECT COUNT(*) as new_patients FROM patients WHERE MONTH(created_at) = MONTH(CURDATE()) AND YEAR(created_at) = YEAR(CURDATE())");
                                                    echo $stmt->fetch()['new_patients'];
                                                } catch (Exception $e) {
                                                    echo '0';
                                                }
                                                ?>
                                            </span>
                                        </div>
                                        <div class="list-group-item d-flex justify-content-between align-items-center">
                                            <span>المواعيد المكتملة</span>
                                            <span class="badge bg-success rounded-pill">
                                                <?php
                                                try {
                                                    $stmt = $pdo->query("SELECT COUNT(*) as completed FROM appointments WHERE status = 'COMPLETED' AND MONTH(appointment_date) = MONTH(CURDATE()) AND YEAR(appointment_date) = YEAR(CURDATE())");
                                                    echo $stmt->fetch()['completed'];
                                                } catch (Exception $e) {
                                                    echo '0';
                                                }
                                                ?>
                                            </span>
                                        </div>
                                        <div class="list-group-item d-flex justify-content-between align-items-center">
                                            <span>الفواتير المعلقة</span>
                                            <span class="badge bg-warning rounded-pill">
                                                <?php
                                                try {
                                                    $stmt = $pdo->query("SELECT COUNT(*) as pending_invoices FROM invoices WHERE status IN ('DRAFT', 'ISSUED', 'PARTIAL')");
                                                    echo $stmt->fetch()['pending_invoices'];
                                                } catch (Exception $e) {
                                                    echo '0';
                                                }
                                                ?>
                                            </span>
                                        </div>
                                        <div class="list-group-item d-flex justify-content-between align-items-center">
                                            <span>طلبات المختبر</span>
                                            <span class="badge bg-info rounded-pill">
                                                <?php
                                                try {
                                                    $stmt = $pdo->query("SELECT COUNT(*) as lab_orders FROM medical_lab_orders WHERE status = 'PENDING'");
                                                    echo $stmt->fetch()['lab_orders'];
                                                } catch (Exception $e) {
                                                    echo '0';
                                                }
                                                ?>
                                            </span>
                                        </div>
                                        <div class="list-group-item d-flex justify-content-between align-items-center">
                                            <span>طلبات التعويضات</span>
                                            <span class="badge bg-secondary rounded-pill">
                                                <?php
                                                try {
                                                    refreshProstheticOrders($pdo);
                                                    $stmt = $pdo->query("SELECT COUNT(*) as prosthetic_orders FROM prosthetic_orders WHERE status IN ('REQUESTED', 'IN_LAB', 'IN_PROGRESS')");
                                                    echo $stmt->fetch()['prosthetic_orders'];
                                                    clearProstheticOrders($pdo);
                                                } catch (Exception $e) {
                                                    echo '0';
                                                }
                                                ?>
                                            </span>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- أحدث المرضى المسجلين -->
                            <div class="card shadow mb-4">
                                <div class="card-header py-3">
                                    <h6 class="m-0 fw-bold text-primary">أحدث المرضى</h6>
                                </div>
                                <div class="card-body">
                                    <?php
                                    try {
                                        $stmt = $pdo->query("
                                            SELECT patient_number, first_name, last_name, created_at 
                                            FROM patients 
                                            ORDER BY created_at DESC 
                                            LIMIT 5
                                        ");
                                        $recentPatients = $stmt->fetchAll();
                                    } catch (Exception $e) {
                                        $recentPatients = [];
                                    }
                                    
                                    if (count($recentPatients) > 0) {
                                        foreach ($recentPatients as $patient) {
                                            echo '
                                            <div class="d-flex align-items-center mb-3">
                                                <div class="flex-shrink-0">
                                                    <i class="fas fa-user-circle fa-2x text-gray-300"></i>
                                                </div>
                                                <div class="flex-grow-1 ms-3">
                                                    <div class="fw-bold">' . $patient['first_name'] . ' ' . $patient['last_name'] . '</div>
                                                    <small class="text-muted">' . $patient['patient_number'] . '</small>
                                                    <br>
                                                    <small class="text-muted">' . date('Y/m/d', strtotime($patient['created_at'])) . '</small>
                                                </div>
                                            </div>
                                            ';
                                        }
                                    } else {
                                        echo '<p class="text-muted text-center">لا توجد بيانات</p>';
                                    }
                                    ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </main>
        </div>
    </div>



<?php include '../../includes/footer.php'; ?>

    <script>
    // تحديث البيانات تلقائياً كل 5 دقائق
    setInterval(function() {
        location.reload();
    }, 300000); // 300000 ميلي ثانية = 5 دقائق
    </script>
</body>
</html>