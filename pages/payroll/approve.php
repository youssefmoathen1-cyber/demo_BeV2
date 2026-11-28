<?php
/**
 * صفحة الموافقات على الرواتب الشهرية
 * الإصدار: 1.0.0
 * التاريخ: 2026-06-02
 */

require_once '../../config/config.php';

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    header('Location: ../../logout.php');
    exit;
}

// التحقق من الصلاحيات - يجب أن يكون مديراً
if (!hasPermission('payroll', 'allow_edit')) {
    header('Location: ../../unauthorized.php');
    exit;
}

function getStatusBadge($status) {
    $badges = [
        'PENDING' => '<span class="badge bg-warning">قيد الانتظار</span>',
        'APPROVED' => '<span class="badge bg-success">معتمد</span>',
        'PARTIAL' => '<span class="badge bg-info">مدفوع جزئياً</span>',
        'PAID' => '<span class="badge bg-primary">مدفوع كلياً</span>',
        'CANCELLED' => '<span class="badge bg-danger">ملغي</span>',
    ];
    return $badges[$status] ?? '<span class="badge bg-secondary">' . $status . '</span>';
}

// ==================== معالجة الإجراءات ====================

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    try {
        if ($_POST['action'] === 'approve_salary') {
            $salary_id = (int)$_POST['salary_id'];
            
            $pdo->beginTransaction();
            
            // جلب بيانات الراتب للتسجيل في salary_approvals
            $stmt = $pdo->prepare("SELECT employee_id, salary_month FROM salary_payments WHERE id = ?");
            $stmt->execute([$salary_id]);
            $sal = $stmt->fetch(PDO::FETCH_ASSOC);
            
            // تحديث حالة الراتب
            $stmt = $pdo->prepare("
                UPDATE salary_payments 
                SET status = 'APPROVED', approved_by = ?, approved_at = NOW()
                WHERE id = ? AND status = 'PENDING'
            ");
            $stmt->execute([$_SESSION['user_id'], $salary_id]);
            
            // تسجيل الموافقة في جدول salary_approvals
            if ($sal) {
                $stmt = $pdo->prepare("
                    INSERT INTO salary_approvals 
                    (salary_payment_id, employee_id, salary_month, status, approved_by, approved_at)
                    VALUES (?, ?, ?, 'APPROVED', ?, NOW())
                    ON DUPLICATE KEY UPDATE status = 'APPROVED', approved_by = VALUES(approved_by), approved_at = NOW()
                ");
                $stmt->execute([$salary_id, $sal['employee_id'], $sal['salary_month'], $_SESSION['user_id']]);
            }
            
            $pdo->commit();
            $_SESSION['success'] = 'تم الموافقة على الراتب بنجاح';
        }
    } catch (Exception $e) {
        $pdo->rollBack();
        $_SESSION['error'] = 'خطأ: ' . $e->getMessage();
    }
    
    header('Location: ' . $_SERVER['REQUEST_URI']);
    exit;
}

// ==================== المتغيرات ====================

$current_month = isset($_GET['month']) ? $_GET['month'] : date('Y-m');
$first_day = $current_month . '-01';

// الحصول على الرواتب
try {
    $stmt = $pdo->prepare("
        SELECT 
            sp.*,
            CONCAT(e.first_name, ' ', e.last_name) as employee_name
        FROM salary_payments sp
        INNER JOIN employees e ON sp.employee_id = e.id
        WHERE sp.salary_month = ? AND sp.deleted_at IS NULL
        ORDER BY sp.status DESC, employee_name ASC
    ");
    $stmt->execute([$first_day]);
    $salaries = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    error_log($e->getMessage());
    $salaries = [];
}

// حساب الإحصائيات
$stats = ['pending' => 0, 'approved' => 0, 'total_pending' => 0, 'total_approved' => 0];
foreach ($salaries as $sal) {
    if ($sal['status'] === 'PENDING') {
        $stats['pending']++;
        $stats['total_pending'] += (float)$sal['net_salary'];
    } elseif ($sal['status'] === 'APPROVED') {
        $stats['approved']++;
        $stats['total_approved'] += (float)$sal['net_salary'];
    }
}

$page_title = 'موافقات الرواتب';
require_once '../../includes/header.php';

?>
<style>
        .page-header-custom { background: white; padding: 20px; border-radius: 8px; margin-bottom: 20px; box-shadow: 0 2px 4px rgba(0,0,0,0.1); }
        .stat-card { background: white; padding: 15px; border-radius: 8px; margin-bottom: 15px; box-shadow: 0 2px 4px rgba(0,0,0,0.1); border-right: 4px solid #667eea; }
        .stat-value { font-size: 24px; font-weight: bold; color: #667eea; margin: 5px 0; }
        .table-container { background: white; border-radius: 8px; overflow: hidden; box-shadow: 0 2px 4px rgba(0,0,0,0.1); }
        .table { margin: 0; }
        .table th { background: #f8f9fa; font-weight: 600; }
    </style>
    <div class="container-fluid">
        <!-- Header -->
        <div class="page-header-custom">
            <div class="row">
                <div class="col-md-8">
                    <h2><i class="fas fa-check-circle"></i> موافقات الرواتب</h2>
                </div>
                <div class="col-md-4 text-end">
                    <form method="GET" class="d-inline">
                        <input type="month" name="month" value="<?php echo $current_month; ?>" class="form-control d-inline" style="width: 150px;">
                        <button type="submit" class="btn btn-sm btn-primary"><i class="fas fa-search"></i></button>
                    </form>
                </div>
            </div>
        </div>

        <!-- Messages -->
        <?php if (isset($_SESSION['success'])): ?>
            <div class="alert alert-success alert-dismissible fade show">
                <i class="fas fa-check-circle"></i> <?php echo $_SESSION['success']; unset($_SESSION['success']); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <!-- Statistics -->
        <div class="row mb-4">
            <div class="col-md-3">
                <div class="stat-card" style="border-right-color: #ffc107;">
                    <div style="color: #ffc107; font-weight: 600;"><i class="fas fa-clock"></i> قيد الانتظار</div>
                    <div class="stat-value" style="color: #ffc107;"><?php echo $stats['pending']; ?></div>
                    <small class="text-muted"><?php echo formatCurrency($stats['total_pending']); ?></small>
                </div>
            </div>
            <div class="col-md-3">
                <div class="stat-card" style="border-right-color: #28a745;">
                    <div style="color: #28a745; font-weight: 600;"><i class="fas fa-check"></i> موافق</div>
                    <div class="stat-value" style="color: #28a745;"><?php echo $stats['approved']; ?></div>
                    <small class="text-muted"><?php echo formatCurrency($stats['total_approved']); ?></small>
                </div>
            </div>
        </div>

        <!-- Table -->
        <div class="table-container">
            <table class="table table-hover">
                <thead>
                    <tr>
                        <th>الموظف</th>
                        <th class="text-end">الراتب</th>
                        <th>الحالة</th>
                        <th>الإجراء</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($salaries)): ?>
                        <tr>
                            <td colspan="4" class="text-center text-muted py-4">لا توجد رواتب</td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($salaries as $sal): ?>
                            <tr>
                                <td><strong><?php echo htmlspecialchars($sal['employee_name']); ?></strong></td>
                                <td class="text-end"><?php echo formatCurrency($sal['net_salary']); ?></td>
                                <td><?php echo getStatusBadge($sal['status']); ?></td>
                                <td>
                                    <?php if ($sal['status'] === 'PENDING'): ?>
                                        <form method="POST" style="display: inline;">
                                            <?php csrfField(); ?>
                                            <input type="hidden" name="action" value="approve_salary">
                                            <input type="hidden" name="salary_id" value="<?php echo $sal['id']; ?>">
                                            <button type="submit" class="btn btn-sm btn-success" onclick="return confirm('موافقة؟')">
                                                <i class="fas fa-check"></i> موافقة
                                            </button>
                                        </form>
                                    <?php else: ?>
                                        <span class="badge bg-success">موافق</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

<?php require_once '../../includes/footer.php'; ?>
