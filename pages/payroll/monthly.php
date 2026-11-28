<?php
/**
 * صفحة إدارة الرواتب الشهرية - عرض جميع موظفي الشهر
 * الإصدار: 1.0.0
 * التاريخ: 2026-06-02
 */

require_once '../../config/config.php';
require_once '../../includes/PayrollCalculator.php';

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    header('Location: ../../logout.php');
    exit;
}

// التحقق من الصلاحيات
if (!hasPermission('payroll', 'allow_view')) {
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

$page_title = 'الرواتب الشهرية';

// ==================== المتغيرات ====================

$current_month = isset($_GET['month']) ? $_GET['month'] : date('Y-m');
$first_day = $current_month . '-01';
$last_day = date('Y-m-t', strtotime($first_day));

// ==================== معالجة الإجراءات ====================

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!hasPermission('payroll', 'allow_edit')) {
        $_SESSION['error'] = 'ليس لديك صلاحية';
        header("Location: {$_SERVER['HTTP_REFERER']}");
        exit;
    }
    
    if ($_POST['action'] === 'calculate_all') {
        try {
            // الحصول على جميع الموظفين النشطين
            $stmt = $pdo->prepare("
                SELECT DISTINCT e.id
                FROM employees e
                WHERE e.employment_status = 'ACTIVE'
                AND e.deleted_at IS NULL
            ");
            $stmt->execute();
            $employees = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            $calculated = 0;
            $errors = 0;
            
            foreach ($employees as $emp) {
                try {
                    $calculator = new PayrollCalculator($pdo, $emp['id'], $first_day);
                    $calculator->calculate();
                    $calculator->saveSalary($_SESSION['user_id']);
                    $calculated++;
                } catch (Exception $e) {
                    error_log("خطأ في حساب راتب الموظف {$emp['id']}: " . $e->getMessage());
                    $errors++;
                }
            }
            
            $_SESSION['success'] = "تم حساب $calculated رواتب بنجاح" . ($errors > 0 ? " ($errors أخطاء)" : "");
        } catch (Exception $e) {
            $_SESSION['error'] = "خطأ: " . $e->getMessage();
        }
        
        header("Location: ?month=$current_month");
        exit;
    }
}

require_once '../../includes/header.php';

// الحصول على الرواتب الشهرية
try {
    $stmt = $pdo->prepare("
        SELECT 
            sp.*,
            CONCAT(e.first_name, ' ', e.last_name) as employee_name,
            e.employee_type,
            u.full_name as created_by_name
        FROM salary_payments sp
        INNER JOIN employees e ON sp.employee_id = e.id
        LEFT JOIN users u ON sp.created_by = u.id
        WHERE sp.salary_month = ?
        AND sp.deleted_at IS NULL
        ORDER BY employee_name ASC
    ");
    $stmt->execute([$first_day]);
    $salaries = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    error_log("خطأ في الحصول على الرواتب: " . $e->getMessage());
    $salaries = [];
}

// جلب عدد الإيصالات لكل موظف/شهر من commission_calculations
$receiptCounts = [];
if (!empty($salaries)) {
    $empMonths = [];
    foreach ($salaries as $sal) {
        $empMonths[] = ['eid' => $sal['employee_id'], 'sm' => $sal['salary_month']];
    }
    try {
        $stmtRC = $pdo->prepare("SELECT employee_id, salary_month, details FROM commission_calculations WHERE (employee_id, salary_month) IN (SELECT employee_id, salary_month FROM salary_payments WHERE salary_month = ? AND deleted_at IS NULL)");
        $stmtRC->execute([$first_day]);
        while ($row = $stmtRC->fetch(PDO::FETCH_ASSOC)) {
            $count = 0;
            if (!empty($row['details'])) {
                $det = json_decode($row['details'], true);
                if ($det && isset($det['departments'])) {
                    foreach ($det['departments'] as $dept) {
                        $count += count($dept['items'] ?? []);
                    }
                }
            }
            $receiptCounts[$row['employee_id'] . '_' . $row['salary_month']] = $count;
        }
    } catch (Exception $e) {
        // تجاهل الخطأ
    }
}

// حساب الإجمالي
$totals = [
    'count' => count($salaries),
    'base' => 0,
    'hourly' => 0,
    'commission' => 0,
    'bonus' => 0,
    'overtime' => 0,
    'deductions' => 0,
    'gross' => 0,
    'net' => 0
];

foreach ($salaries as $sal) {
    $totals['base'] += (float)$sal['base_salary'];
    $totals['hourly'] += (float)$sal['hourly_amount'];
    $totals['commission'] += (float)$sal['commission_amount'];
    $totals['bonus'] += (float)$sal['bonus_amount'];
    $totals['overtime'] += (float)$sal['overtime_amount'];
    $totals['deductions'] += (float)$sal['deductions'];
    $totals['gross'] += (float)($sal['base_salary'] + $sal['hourly_amount'] + $sal['commission_amount'] + $sal['bonus_amount'] + $sal['overtime_amount']);
    $totals['net'] += (float)$sal['net_salary'];
}

?>
<div class="container-fluid">
        <!-- Header -->
        <div class="page-header fade-in-up">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
                <div>
                    <h2><i class="fas fa-calculator"></i> الرواتب الشهرية</h2>
                    <p class="mb-0 small">عرض وإدارة كشوف رواتب الشهر</p>
                </div>
                <div>
                    <form method="GET" class="d-inline">
                        <input type="month" name="month" value="<?php echo $current_month; ?>" class="form-control d-inline" style="width: 150px;">
                        <button type="submit" class="btn btn-primary-custom"><i class="fas fa-search"></i></button>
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

        <?php if (isset($_SESSION['error'])): ?>
            <div class="alert alert-danger alert-dismissible fade show">
                <i class="fas fa-exclamation-circle"></i> <?php echo $_SESSION['error']; unset($_SESSION['error']); ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <!-- Actions -->
        <?php if (hasPermission('payroll', 'allow_edit')): ?>
            <div style="margin-bottom: 20px;">
                <form method="POST" style="display: inline;">
                    <?php csrfField(); ?>
                    <input type="hidden" name="action" value="calculate_all">
                    <button type="submit" class="btn btn-success" onclick="return confirm('هل تريد حساب جميع الرواتب لهذا الشهر؟')">
                        <i class="fas fa-sync"></i> حساب جميع الرواتب
                    </button>
                </form>
                <a href="view.php?month=<?php echo $current_month; ?>" class="btn btn-info">
                    <i class="fas fa-eye"></i> عرض التفاصيل
                </a>
            </div>
        <?php endif; ?>

        <!-- Table -->
        <div class="table-container">
            <table class="table table-hover">
                <thead>
                    <tr>
                        <th style="width: 16%;">الموظف</th>
                        <th class="amount" style="width: 8%;">الراتب الأساسي</th>
                        <th class="amount" style="width: 8%;">الساعات</th>
                        <th class="amount" style="width: 8%;">عمولات</th>
                        <th class="amount" style="width: 6%;">إيصالات</th>
                        <th class="amount" style="width: 8%;">مكافآت</th>
                        <th class="amount" style="width: 8%;">إضافي</th>
                        <th class="amount" style="width: 8%;">استقطاعات</th>
                        <th class="amount" style="width: 10%;">الصافي</th>
                        <th style="width: 10%;">الحالة</th>
                        <th style="width: 8%;">التفاصيل</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($salaries)): ?>
                        <tr>
                            <td colspan="11" class="text-center text-muted py-4">
                                <i class="fas fa-inbox"></i> لم يتم حساب رواتب لهذا الشهر
                            </td>
                        </tr>
                    <?php else: ?>
                        <?php foreach ($salaries as $sal): ?>
                            <tr>
<td>
                                <strong>
                                    <a href="view.php?payment_id=<?php echo $sal['id']; ?>&month=<?php echo $current_month; ?>" class="text-decoration-none text-dark">
                                        <?php echo htmlspecialchars($sal['employee_name']); ?>
                                    </a>
                                </strong><br>
                                <small class="text-muted"><?php echo $sal['payment_number']; ?></small>
                            </td>
                                <td class="amount"><?php echo formatCurrency($sal['base_salary']); ?></td>
                                <td class="amount"><?php echo formatCurrency($sal['hourly_amount']); ?></td>
                                <td class="amount"><?php echo formatCurrency($sal['commission_amount']); ?></td>
                                <td class="amount">
                                    <?php $rcKey = $sal['employee_id'] . '_' . $sal['salary_month']; ?>
                                    <?php if (isset($receiptCounts[$rcKey]) && $receiptCounts[$rcKey] > 0): ?>
                                        <span class="badge bg-info"><?php echo $receiptCounts[$rcKey]; ?></span>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td class="amount"><?php echo formatCurrency($sal['bonus_amount']); ?></td>
                                <td class="amount"><?php echo formatCurrency($sal['overtime_amount']); ?></td>
                                <td class="amount" style="color: #dc3545;"><?php echo formatCurrency($sal['deductions']); ?></td>
                                <td class="amount" style="color: #28a745; font-weight: 600;">
                                    <?php echo formatCurrency($sal['net_salary']); ?>
                                </td>
                                <td><?php echo getStatusBadge($sal['status']); ?></td>
                                <td>
                                    <a href="view.php?payment_id=<?php echo $sal['id']; ?>&month=<?php echo $current_month; ?>" class="btn btn-sm btn-outline-primary">
                                        <i class="fas fa-eye"></i>
                                    </a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        
                        <!-- Totals -->
                        <tr class="total-row">
                            <td><strong>الإجمالي</strong></td>
                            <td class="amount"><strong><?php echo formatCurrency($totals['base']); ?></strong></td>
                            <td class="amount"><strong><?php echo formatCurrency($totals['hourly']); ?></strong></td>
                            <td class="amount"><strong><?php echo formatCurrency($totals['commission']); ?></strong></td>
                            <td class="amount"><strong><?php echo array_sum($receiptCounts) ?: '-'; ?></strong></td>
                            <td class="amount"><strong><?php echo formatCurrency($totals['bonus']); ?></strong></td>
                            <td class="amount"><strong><?php echo formatCurrency($totals['overtime']); ?></strong></td>
                            <td class="amount"><strong><?php echo formatCurrency($totals['deductions']); ?></strong></td>
                            <td class="amount" style="color: #28a745;"><strong><?php echo formatCurrency($totals['net']); ?></strong></td>
                            <td><strong><?php echo $totals['count']; ?> موظف</strong></td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <!-- Summary -->
        <div class="row mt-4">
            <div class="col-md-12">
                <div style="background: white; padding: 20px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.1);">
                    <h5><i class="fas fa-chart-bar"></i> ملخص الشهر</h5>
                    <table class="table" style="margin-top: 15px;">
                        <tr>
                            <td>عدد الموظفين</td>
                            <td class="text-end"><strong><?php echo $totals['count']; ?></strong></td>
                        </tr>
                        <tr>
                            <td>إجمالي الرواتب</td>
                            <td class="text-end"><strong><?php echo formatCurrency($totals['gross']); ?></strong></td>
                        </tr>
                        <tr>
                            <td>إجمالي الاستقطاعات</td>
                            <td class="text-end"><strong style="color: #dc3545;"><?php echo formatCurrency($totals['deductions']); ?></strong></td>
                        </tr>
                        <tr style="background: #f8f9fa; font-weight: bold;">
                            <td>إجمالي الصافي</td>
                            <td class="text-end"><strong style="color: #28a745; font-size: 18px;"><?php echo formatCurrency($totals['net']); ?></strong></td>
                        </tr>
                    </table>
                </div>
            </div>
        </div>
    </div>

<?php require_once '../../includes/footer.php'; ?>
