<?php
require_once '../../config/config.php';
require_once '../../includes/helpers.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!canView('payroll')) {
    showMessage('error', 'ليس لديك صلاحية');
    redirect('../dashboard/dashboard.php');
}

require_once '../../includes/PayrollCalculator.php';

$month = $_GET['month'] ?? date('Y-m');
$start_date = $month . '-01';

// حصر البيانات للمستخدمين غير المديرين
$_payrollUserScope = !isAdminOrAccountant() && !empty($_SESSION['employee_id']) ? " AND employee_id = " . (int)$_SESSION['employee_id'] : "";

// Handle calculate action
if (isset($_GET['action']) && $_GET['action'] === 'calculate' && hasPermission('payroll', 'allow_edit')) {
    $_empFilter = !isAdminOrAccountant() && !empty($_SESSION['employee_id']) ? " AND id = " . (int)$_SESSION['employee_id'] : "";
    $stmt = $pdo->prepare("SELECT id FROM employees WHERE deleted_at IS NULL AND employment_status = 'ACTIVE'" . $_empFilter);
    $stmt->execute();
    $emps = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $calc = 0;
    foreach ($emps as $eid) {
        try {
            $calcClass = new PayrollCalculator($pdo, $eid, $start_date);
            $calcClass->calculate();
            $calcClass->saveSalary($_SESSION['user_id']);
            $calc++;
        } catch (Exception $e) { error_log("Salary calc error for $eid: " . $e->getMessage()); }
    }
    $_SESSION['flash_message'] = ['type' => 'success', 'text' => "تم حساب $calc راتب بنجاح"];
    ob_clean();
    header("Location: payroll.php?month=$month");
    exit;
}

$sql = "SELECT p.*, 
               CONCAT(e.first_name, ' ', e.last_name) as full_name_ar,
               e.employee_code,
               ss.system_name_ar as salary_system_name
        FROM salary_payments p
        JOIN employees e ON p.employee_id = e.id
        LEFT JOIN salary_systems ss ON e.salary_system_id = ss.id
        WHERE p.salary_month = ? $_payrollUserScope
        ORDER BY e.employee_code";
$stmt = $pdo->prepare($sql);
$stmt->execute([$start_date]);
$payrolls = $stmt->fetchAll();

$total_net_pay = 0;
$total_gross_pay = 0;
$total_deductions = 0;
foreach ($payrolls as $row) {
    $total_net_pay += $row['net_salary'] ?? 0;
    $total_gross_pay += ($row['base_salary'] + $row['hourly_amount'] + $row['commission_amount'] + $row['overtime_amount'] + $row['bonus_amount']);
    $total_deductions += $row['deductions'] ?? 0;
}

$page_title = 'كشف الرواتب';
require_once '../../includes/header.php';
?>
<div class="container-fluid">
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="fas fa-money-bill-wave me-2"></i>كشف الرواتب</h2>
                <p class="mb-0 small">عرض وإدارة كشوف رواتب الموظفين</p>
            </div>
            <div class="d-flex gap-2">
                <a href="index.php" class="btn btn-light"><i class="fas fa-chart-pie me-2"></i>لوحة التحكم</a>
                <a href="monthly.php?month=<?php echo $month; ?>" class="btn btn-light"><i class="fas fa-list me-2"></i>الرواتب الشهرية</a>
            </div>
        </div>
    </div>

    <div class="stats-grid mb-4">
        <div class="stat-card">
            <div class="stat-value"><?php echo number_format($total_gross_pay, 2); ?></div>
            <div class="stat-label">إجمالي الراتب الإجمالي</div>
        </div>
        <div class="stat-card">
            <div class="stat-value text-danger"><?php echo number_format($total_deductions, 2); ?></div>
            <div class="stat-label">إجمالي الخصومات</div>
        </div>
        <div class="stat-card">
            <div class="stat-value text-success"><?php echo number_format($total_net_pay, 2); ?></div>
            <div class="stat-label">إجمالي صافي الرواتب</div>
        </div>
    </div>

    <div class="filter-card fade-in-up no-print">
        <form method="get">
            <div class="filter-group">
                <div class="filter-item">
                    <label class="filter-label"><i class="fas fa-calendar-alt"></i> الشهر</label>
                    <input type="month" name="month" class="filter-input" value="<?php echo $month; ?>">
                </div>
                <div class="filter-item" style="flex:0 0 auto;align-self:end;">
                    <button type="submit" class="btn btn-primary-custom" style="width:100%;padding:.5rem 1rem;">
                        <i class="fas fa-search"></i> عرض
                    </button>
                </div>
                <div class="filter-item" style="flex:0 0 auto;align-self:end;">
                    <a href="?month=<?php echo $month; ?>&action=calculate" class="btn btn-primary-custom" style="display:inline-block;padding:.5rem 1rem;text-decoration:none;text-align:center;" onclick="return confirm('سيتم حساب الرواتب لهذا الشهر. هل أنت متأكد؟')">
                        <i class="fas fa-calculator"></i> حساب الرواتب
                    </a>
                </div>
            </div>
        </form>
    </div>
        <?php if (empty($payrolls)): ?>
        <div class="empty-state fade-in-up">
            <i class="fas fa-info-circle"></i>
            <h4>لا توجد بيانات رواتب</h4>
            <p class="text-muted small">لا توجد بيانات رواتب لهذا الشهر.</p>
            <a href="calculate.php?month=<?php echo $month; ?>" class="btn btn-primary-custom"><i class="fas fa-calculator"></i> حساب الرواتب</a>
        </div>
        <?php else: ?>
        <div class="role-grid">
            <?php foreach ($payrolls as $row): 
            $gross = $row['base_salary'] + $row['hourly_amount'] + $row['commission_amount'] + $row['overtime_amount'] + $row['bonus_amount'];
            ?>
            <?php
            $status_badge = ['PENDING' => 'system-badge pending','APPROVED' => 'system-badge info','PAID' => 'system-badge active','CANCELLED' => 'system-badge inactive'];
            $status_text = ['PENDING' => 'معلق','APPROVED' => 'معتمد','PAID' => 'مدفوع','CANCELLED' => 'ملغي'];
            ?>
            <div class="role-card fade-in-up">
                <div class="role-card-header">
                    <div class="d-flex align-items-center gap-3">
                        <div class="role-icon-box"><i class="fas fa-user"></i></div>
                        <div>
                            <div class="role-name-text"><?php echo htmlspecialchars($row['full_name_ar']); ?></div>
                            <div class="role-key-text">#<?php echo htmlspecialchars($row['employee_code']); ?> | <?php echo htmlspecialchars($row['salary_system_name'] ?? ''); ?></div>
                        </div>
                    </div>
                    <span class="<?php echo $status_badge[$row['status']] ?? 'system-badge disabled'; ?> rounded-pill"><?php echo $status_text[$row['status']] ?? $row['status']; ?></span>
                </div>
                <div class="role-card-body">
                    <div class="role-stats">
                        <span class="role-stat-item"><i class="fas fa-money-bill"></i> <?php echo number_format($row['base_salary'], 2); ?></span>
                        <?php if ($row['hourly_amount'] > 0): ?><span class="role-stat-item"><i class="fas fa-clock"></i> س: <?php echo number_format($row['hourly_amount'], 2); ?></span><?php endif; ?>
                        <?php if ($row['commission_amount'] > 0): ?><span class="role-stat-item"><i class="fas fa-percent"></i> ع: <?php echo number_format($row['commission_amount'], 2); ?></span><?php endif; ?>
                        <?php if ($row['overtime_amount'] > 0): ?><span class="role-stat-item"><i class="fas fa-clock"></i> إض: <?php echo number_format($row['overtime_amount'], 2); ?></span><?php endif; ?>
                    </div>
                    <div class="d-flex justify-content-between mt-2 pt-2 border-top text-muted small">
                        <span><i class="fas fa-minus-circle text-danger"></i> خصم: <?php echo number_format($row['deductions'], 2); ?></span>
                        <span class="fw-bold text-success"><i class="fas fa-check-circle"></i> صافي: <?php echo number_format($row['net_salary'], 2); ?></span>
                    </div>
                </div>
            <div class="role-actions">
                <a href="view.php?payment_id=<?php echo $row['id']; ?>" class="action-btn view-btn"><i class="fas fa-eye"></i><span>عرض</span></a>
                <?php if ($row['status'] == 'PENDING' && hasPermission('payroll', 'allow_edit')): ?>
                <a href="approve.php?payment_id=<?php echo $row['id']; ?>&status=APPROVED" class="action-btn edit-btn" onclick="return confirm('اعتماد هذا الراتب؟')"><i class="fas fa-check"></i><span>اعتماد</span></a>
                <?php endif; ?>
                <?php if ($is_super_admin || hasPermission('payroll', 'allow_delete')): ?>
                <button onclick="deleteEntity('salary_payment', <?php echo $row['id']; ?>, 'دفعة #<?php echo $row['id']; ?>')" class="action-btn delete-btn"><i class="fas fa-trash"></i><span>حذف</span></button>
                <?php endif; ?>
            </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
</div>
</div>


<script>
function deleteEntity(type, id, name) {
    if (!confirm('هل أنت متأكد من حذف (' + name + ') ؟\nلا يمكن التراجع عن هذا الإجراء!')) return;
    var fd = new FormData();
    fd.append('csrf_token', '<?php echo generateCSRFToken(); ?>');
    fd.append('entity_type', type);
    fd.append('entity_id', id);
    fetch('../data_previous/delete_handler.php', { method: 'POST', body: fd })
    .then(r => r.json())
    .then(d => { if (d.success) { location.reload(); } else { alert(d.message); } })
    .catch(() => alert('حدث خطأ'));
}
</script>

<?php require_once '../../includes/footer.php'; ?>
