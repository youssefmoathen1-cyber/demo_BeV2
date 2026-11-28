<?php
// analytics_dashboard.php

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/analytics_report.php';

$pageTitle = 'تقارير التذكيرات';
$activePage = 'ai_reminder';

$analytics = new ReminderAnalytics($pdo);

// جلب نطاق التاريخ
$startDate = $_GET['start_date'] ?? date('Y-m-d', strtotime('-30 days'));
$endDate = $_GET['end_date'] ?? date('Y-m-d');
$report = $analytics->getEffectivenessReport($startDate, $endDate);

include __DIR__ . '/../../includes/header.php';
?>

<div class="container-fluid py-4">
    <h2 class="mb-4"><i class="fas fa-chart-line me-2"></i>تحليل فعالية التذكيرات</h2>
    
    <!-- Filter -->
    <div class="card shadow-sm mb-4">
        <div class="card-body">
            <form method="GET" class="row g-3">
                <div class="col-md-4">
                    <label class="form-label">من تاريخ</label>
                    <input type="date" name="start_date" class="form-control" value="<?= $startDate ?>">
                </div>
                <div class="col-md-4">
                    <label class="form-label">إلى تاريخ</label>
                    <input type="date" name="end_date" class="form-control" value="<?= $endDate ?>">
                </div>
                <div class="col-md-4 d-flex align-items-end">
                    <button type="submit" class="btn btn-primary w-100">
                        <i class="fas fa-filter me-2"></i>تصفية
                    </button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- Summary Cards -->
    <div class="row g-4 mb-4">
        <div class="col-md-3">
            <div class="card bg-primary text-white shadow">
                <div class="card-body">
                    <h6 class="mb-2">إجمالي التذكيرات</h6>
                    <h3><?= number_format($report['summary']['total'] ?? 0) ?></h3>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card bg-success text-white shadow">
                <div class="card-body">
                    <h6 class="mb-2">ناجحة</h6>
                    <h3><?= number_format($report['summary']['successful'] ?? 0) ?></h3>
                    <small>نسبة: <?= $report['summary']['success_rate'] ?? 0 ?>%</small>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card bg-danger text-white shadow">
                <div class="card-body">
                    <h6 class="mb-2">فاشلة</h6>
                    <h3><?= number_format($report['summary']['failed'] ?? 0) ?></h3>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card bg-info text-white shadow">
                <div class="card-body">
                    <h6 class="mb-2">معدل الاستجابة</h6>
                    <h3><?= $report['response_rate']['response_rate'] ?? 0 ?>%</h3>
                    <small><?= $report['response_rate']['responded'] ?? 0 ?> من <?= $report['response_rate']['unique_recipients'] ?? 0 ?></small>
                </div>
            </div>
        </div>
    </div>
    
    <!-- Daily Trend Chart -->
    <div class="card shadow-sm mb-4">
        <div class="card-header">
            <h5 class="mb-0"><i class="fas fa-chart-bar me-2"></i>الاتجاه اليومي</h5>
        </div>
        <div class="card-body">
            <canvas id="dailyTrendChart" height="300"></canvas>
        </div>
    </div>
    
    <!-- Recipient Stats -->
    <div class="card shadow-sm mb-4">
        <div class="card-header">
            <h5 class="mb-0"><i class="fas fa-users me-2"></i>إحصائيات حسب نوع المستلم</h5>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-hover">
                    <thead>
                        <tr>
                            <th>النوع</th>
                            <th>الإجمالي</th>
                            <th>ناجح</th>
                            <th>فاشل</th>
                            <th>نسبة النجاح</th>
                            <th>متوسط طول الرسالة</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($report['recipient_stats'] as $stat): ?>
                        <tr>
                            <td>
                                <?php
                                $labels = ['DOCTOR' => '👨‍⚕️ طبيب', 'PATIENT' => '👤 مريض', 'TECHNICIAN' => '🔧 فني'];
                                echo $labels[$stat['recipient_type']] ?? $stat['recipient_type'];
                                ?>
                            </td>
                            <td><?= $stat['total'] ?></td>
                            <td class="text-success"><?= $stat['successful'] ?></td>
                            <td class="text-danger"><?= $stat['failed'] ?></td>
                            <td>
                                <div class="progress" style="height:20px;width:100px;">
                                    <div class="progress-bar bg-<?= $stat['success_rate'] >= 80 ? 'success' : ($stat['success_rate'] >= 50 ? 'warning' : 'danger') ?>"
                                         style="width:<?= $stat['success_rate'] ?>%">
                                        <?= $stat['success_rate'] ?>%
                                    </div>
                                </div>
                            </td>
                            <td><?= $stat['avg_message_length'] ?? 0 ?> حرف</td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    
    <!-- Best Timing -->
    <div class="row g-4">
        <div class="col-md-6">
            <div class="card shadow-sm">
                <div class="card-header">
                    <h5 class="mb-0"><i class="fas fa-clock me-2"></i>أفضل أوقات الإرسال</h5>
                </div>
                <div class="card-body">
                    <table class="table table-sm">
                        <thead>
                            <tr><th>الساعة</th><th>الإجمالي</th><th>ناجح</th><th>نسبة النجاح</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($report['best_timing'] as $time): ?>
                            <tr>
                                <td><?= str_pad($time['hour'], 2, '0', STR_PAD_LEFT) ?>:00</td>
                                <td><?= $time['total'] ?></td>
                                <td><?= $time['successful'] ?></td>
                                <td>
                                    <span class="badge bg-<?= $time['success_rate'] >= 80 ? 'success' : 'warning' ?>">
                                        <?= $time['success_rate'] ?>%
                                    </span>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
        
        <div class="col-md-6">
            <div class="card shadow-sm">
                <div class="card-header">
                    <h5 class="mb-0"><i class="fas fa-exclamation-triangle me-2"></i>أكثر المشاكل شيوعاً</h5>
                </div>
                <div class="card-body">
                    <ul class="list-group">
                        <?php foreach ($report['top_issues'] as $issue): ?>
                        <li class="list-group-item d-flex justify-content-between align-items-center">
                            <?= htmlspecialchars($issue['error_message']) ?>
                            <span class="badge bg-danger rounded-pill"><?= $issue['count'] ?></span>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
<script>
// رسم البياني للاتجاه اليومي
const ctx = document.getElementById('dailyTrendChart').getContext('2d');
const dailyData = <?= json_encode($report['daily_trend']) ?>;

new Chart(ctx, {
    type: 'line',
    data: {
        labels: dailyData.map(d => d.date),
        datasets: [
            {
                label: 'ناجح',
                data: dailyData.map(d => d.successful),
                borderColor: '#28a745',
                backgroundColor: 'rgba(40,167,69,0.1)',
                fill: true
            },
            {
                label: 'فاشل',
                data: dailyData.map(d => d.failed),
                borderColor: '#dc3545',
                backgroundColor: 'rgba(220,53,69,0.1)',
                fill: true
            }
        ]
    },
    options: {
        responsive: true,
        plugins: {
            legend: {
                position: 'top'
            }
        },
        scales: {
            y: {
                beginAtZero: true
            }
        }
    }
});
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>