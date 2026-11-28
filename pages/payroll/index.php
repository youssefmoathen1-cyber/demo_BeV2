<?php
/**
 * payroll/index.php - لوحة تحكم نظام الرواتب والأجور والاستحقاقات
 * دليل متكامل: إعدادات → حسابات → موافقات → دفعات → تقارير
 */
require_once '../../config/config.php';

if (!isset($_SESSION['user_id'])) { header('Location: ../../logout.php'); exit; }
if (!hasPermission('payroll', 'allow_view')) { header('Location: ../../unauthorized.php'); exit; }

$page_title = 'نظام الرواتب والأجور';
require_once '../../includes/header.php';

$current_month = isset($_GET['month']) ? $_GET['month'] : date('Y-m');
$first_day = $current_month . '-01';

// إحصائيات الشهر
try {
    $stmt = $pdo->prepare("
        SELECT 
            COUNT(DISTINCT employee_id) as total_employees,
            COALESCE(SUM(net_salary), 0) as total_net,
            COALESCE(SUM(CASE WHEN status = 'PAID' THEN net_salary ELSE 0 END), 0) as total_paid,
            COALESCE(SUM(CASE WHEN status = 'PARTIAL' THEN paid_amount ELSE 0 END), 0) as total_partial,
            COALESCE(SUM(CASE WHEN status IN ('PENDING','APPROVED') THEN net_salary ELSE 0 END), 0) as total_pending,
            COALESCE(SUM(CASE WHEN status = 'PENDING' THEN 1 ELSE 0 END), 0) as pending,
            COALESCE(SUM(CASE WHEN status = 'APPROVED' THEN 1 ELSE 0 END), 0) as approved,
            COALESCE(SUM(CASE WHEN status = 'PARTIAL' THEN 1 ELSE 0 END), 0) as partial,
            COALESCE(SUM(CASE WHEN status = 'PAID' THEN 1 ELSE 0 END), 0) as paid
        FROM salary_payments
        WHERE salary_month = ? AND deleted_at IS NULL
    ");
    $stmt->execute([$first_day]);
    $s = $stmt->fetch();
} catch (Exception $e) { $s = []; }

// آخر 5 دفعات
try {
    $stmth = $pdo->prepare("SELECT pt.*, CONCAT(e.first_name,' ',e.last_name) as employee_name, sp.status FROM payment_tracking pt JOIN employees e ON pt.employee_id = e.id JOIN salary_payments sp ON pt.salary_payment_id = sp.id ORDER BY pt.created_at DESC LIMIT 5");
    $stmth->execute();
    $recentPayments = $stmth->fetchAll();
} catch (Exception $e) { $recentPayments = []; }
?>
<style>
.payroll-hero { background: linear-gradient(135deg, #1a5276 0%, #2e86c1 100%); color: white; padding: 25px; border-radius: 12px; margin-bottom: 25px; }
.payroll-hero h1 { font-size: 24px; margin: 0; }
.payroll-hero p { margin: 5px 0 0; opacity: 0.9; font-size: 14px; }
.steps { display: flex; gap: 8px; margin-bottom: 25px; flex-wrap: wrap; }
.step { flex: 1; min-width: 130px; background: white; border-radius: 10px; padding: 15px; text-align: center; box-shadow: 0 2px 8px rgba(0,0,0,0.08); border-top: 3px solid #dee2e6; transition: 0.2s; text-decoration: none; color: #333; }
.step:hover { transform: translateY(-3px); box-shadow: 0 4px 15px rgba(0,0,0,0.12); text-decoration: none; color: #333; }
.step .icon { font-size: 28px; margin-bottom: 6px; }
.step .label { font-size: 12px; font-weight: 600; }
.step .desc { font-size: 10px; color: #888; }
.step.active1 { border-top-color: #3498db; } .step.active2 { border-top-color: #f39c12; } .step.active3 { border-top-color: #2ecc71; } .step.active4 { border-top-color: #9b59b6; }
.stat-card { background: white; border-radius: 10px; padding: 18px; box-shadow: 0 2px 8px rgba(0,0,0,0.06); margin-bottom: 15px; }
.stat-card .num { font-size: 26px; font-weight: 700; }
.stat-card .lbl { font-size: 13px; color: #666; }
</style>
<div class="container-fluid">
    <div class="payroll-hero">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <h1><i class="fas fa-calculator ms-2"></i>الرواتب والأجور والاستحقاقات</h1>
                <p>إدارة متكاملة: إعدادات ← حسابات ← موافقات ← دفعات ← تقارير</p>
            </div>
            <div class="d-flex align-items-center gap-2">
                <span style="font-size:18px;font-weight:600;"><?php echo date('F Y', strtotime($first_day)); ?></span>
                <form method="GET" class="d-inline">
                    <input type="month" name="month" value="<?php echo $current_month; ?>" class="form-control form-control-sm d-inline" style="width:130px;">
                    <button class="btn btn-sm btn-light"><i class="fas fa-search"></i></button>
                </form>
            </div>
        </div>
    </div>

    <!-- Steps / Workflow -->
    <div class="steps">
        <a href="../salaries/salaries.php" class="step active1">
            <div class="icon">⚙️</div>
            <div class="label">إعدادات الرواتب</div>
            <div class="desc">أنظمة الدفع والأقسام</div>
        </a>
        <a href="calculate.php?month=<?php echo $current_month; ?>" class="step active2">
            <div class="icon">🧮</div>
            <div class="label">احتساب الرواتب</div>
            <div class="desc">حساب الاستحقاقات الشهرية</div>
        </a>
        <a href="approve.php?month=<?php echo $current_month; ?>" class="step active3">
            <div class="icon">✅</div>
            <div class="label">الموافقات</div>
            <div class="desc">مراجعة واعتماد</div>
        </a>
        <a href="payments.php?month=<?php echo $current_month; ?>" class="step active4">
            <div class="icon">💰</div>
            <div class="label">المدفوعات</div>
            <div class="desc">صرف كلي أو جزئي</div>
        </a>
    </div>

    <!-- Stats Cards -->
    <div class="row">
        <div class="col-md-3">
            <div class="stat-card text-center">
                <div class="lbl">👥 الموظفون</div>
                <div class="num"><?php echo $s['total_employees'] ?? 0; ?></div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="stat-card text-center">
                <div class="lbl">⏳ قيد الانتظار</div>
                <div class="num" style="color:#f39c12;"><?php echo ($s['pending']??0)+($s['approved']??0); ?></div>
                <div class="lbl"><?php echo $s['pending']??0; ?> pending / <?php echo $s['approved']??0; ?> approved</div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="stat-card text-center">
                <div class="lbl">🔄 مدفوع جزئياً</div>
                <div class="num" style="color:#3498db;"><?php echo $s['partial']??0; ?></div>
                <div class="lbl">مدفوع: <?php echo formatCurrency($s['total_partial']??0); ?></div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="stat-card text-center">
                <div class="lbl">✅ مدفوع كلياً</div>
                <div class="num" style="color:#2ecc71;"><?php echo $s['paid']??0; ?></div>
                <div class="lbl"><?php echo formatCurrency($s['total_paid']??0); ?></div>
            </div>
        </div>
    </div>

    <!-- Monthly Summary -->
    <div class="row mt-2">
        <div class="col-md-6">
            <div class="card">
                <div class="card-header"><h6 class="mb-0"><i class="fas fa-chart-pie ms-2"></i>ملخص الشهر</h6></div>
                <div class="card-body">
                    <table class="table table-sm table-borderless mb-0">
                        <tr><td>إجمالي الاستحقاقات</td><td class="text-start"><strong><?php echo formatCurrency($s['total_net']??0); ?></strong></td></tr>
                        <tr><td>المدفوع كلياً</td><td class="text-start text-success"><strong><?php echo formatCurrency($s['total_paid']??0); ?></strong></td></tr>
                        <tr><td>المدفوع جزئياً</td><td class="text-start text-info"><strong><?php echo formatCurrency($s['total_partial']??0); ?></strong></td></tr>
                        <tr><td>المتبقي (pending + approved)</td><td class="text-start text-danger"><strong><?php echo formatCurrency(($s['total_pending']??0)); ?></strong></td></tr>
                        <tr class="table-active"><td><strong>صافي المستحق للصرف</strong></td><td class="text-start"><strong><?php echo formatCurrency(($s['total_net']??0) - ($s['total_paid']??0) - ($s['total_partial']??0)); ?></strong></td></tr>
                    </table>
                </div>
            </div>
        </div>
        <div class="col-md-6">
            <div class="card">
                <div class="card-header"><h6 class="mb-0"><i class="fas fa-history ms-2"></i>آخر الدفعات المسجلة</h6></div>
                <div class="card-body p-0">
                    <?php if (empty($recentPayments)): ?>
                    <div class="p-3 text-muted text-center">لا توجد دفعات مسجلة</div>
                    <?php else: ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($recentPayments as $rp): ?>
                        <div class="list-group-item p-2 d-flex justify-content-between align-items-center">
                            <div>
                                <strong><?php echo htmlspecialchars($rp['employee_name']); ?></strong>
                                <small class="text-muted d-block"><?php echo date('d/m/Y', strtotime($rp['payment_date'])); ?></small>
                            </div>
                            <div class="text-start">
                                <strong class="<?php echo $rp['status']==='PAID'?'text-success':'text-info'; ?>"><?php echo formatCurrency($rp['amount']); ?></strong>
                                <small class="d-block text-muted"><?php echo $rp['payment_method']; ?></small>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Quick Links -->
    <div class="card mt-3">
        <div class="card-header"><h6 class="mb-0"><i class="fas fa-link ms-2"></i>روابط سريعة</h6></div>
        <div class="card-body">
            <div class="row g-2">
                <div class="col-md-3"><a href="../salaries/salaries.php" class="btn btn-outline-primary w-100"><i class="fas fa-users ms-1"></i>إدارة رواتب الموظفين</a></div>
                <div class="col-md-3"><a href="payroll.php?month=<?php echo $current_month; ?>" class="btn btn-outline-warning w-100"><i class="fas fa-list ms-1"></i>سندات الرواتب</a></div>
                <div class="col-md-3"><a href="approve.php?month=<?php echo $current_month; ?>" class="btn btn-outline-success w-100"><i class="fas fa-check ms-1"></i>الموافقات</a></div>
                <div class="col-md-3"><a href="payments.php?month=<?php echo $current_month; ?>" class="btn btn-outline-info w-100"><i class="fas fa-money-check ms-1"></i>إدارة الدفعات</a></div>
            </div>
        </div>
    </div>

    <!-- Guide -->
    <div class="card mt-3">
        <div class="card-header"><h6 class="mb-0"><i class="fas fa-info-circle ms-2"></i>دليل آلية العمل المالي</h6></div>
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-3">
                    <div class="p-3 border rounded text-center h-100">
                        <div class="h5 mb-2">1️⃣ إعدادات الرواتب</div>
                        <small class="text-muted">تحديد أنظمة الدفع لكل موظف حسب الأقسام: راتب ثابت، بالساعة، عمولة، أو مزيج.</small>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="p-3 border rounded text-center h-100">
                        <div class="h5 mb-2">2️⃣ احتساب الاستحقاقات</div>
                        <small class="text-muted">احتساب الرواتب تلقائياً: الأساسي + العمولات الفعلية + البدلات - الخصومات.</small>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="p-3 border rounded text-center h-100">
                        <div class="h5 mb-2">3️⃣ الموافقة على الصرف</div>
                        <small class="text-muted">مراجعة الاستحقاقات والموافقة عليها قبل الصرف.</small>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="p-3 border rounded text-center h-100">
                        <div class="h5 mb-2">4️⃣ صرف المستحقات</div>
                        <small class="text-muted">تسديد الرواتب كلياً أو جزئياً مع تتبع كل دفعة في سجل المدفوعات.</small>
                    </div>
                </div>
            </div>
            <div class="mt-3 p-3 bg-light rounded">
                <strong>💡 ملاحظة:</strong> العمولة تحسب تلقائياً من الإيرادات المحصلة لكل قسم حسب نسبة العمولة المحددة في إعدادات الموظف.
            </div>
        </div>
    </div>
</div>
<?php require_once '../../includes/footer.php'; ?>
