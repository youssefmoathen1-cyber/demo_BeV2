<?php
require_once '../../config/config.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: ../../logout.php');
    exit;
}

if (!hasPermission('payroll', 'allow_view')) {
    header('Location: ../../unauthorized.php');
    exit;
}

$salary_id = isset($_GET['payment_id']) ? (int)$_GET['payment_id'] : 0;
$month = isset($_GET['month']) ? $_GET['month'] : date('Y-m');

if (!$salary_id) {
    $_SESSION['error'] = 'رقم الراتب غير صحيح';
    header('Location: monthly.php?month=' . $month);
    exit;
}

try {
    $stmt = $pdo->prepare("
        SELECT 
            sp.*,
            e.id as employee_id,
            CONCAT(e.first_name, ' ', e.last_name) as employee_name,
            e.employee_code,
            e.employee_type,
            e.department_id,
            d.department_name,
            es.base_salary as salary_base,
            es.hourly_rate,
            es.commission_rate,
            es.commission_type,
            ss.system_name_ar as salary_system_name
        FROM salary_payments sp
        INNER JOIN employees e ON sp.employee_id = e.id
        LEFT JOIN departments d ON e.department_id = d.id
        LEFT JOIN employee_salaries es ON e.id = es.employee_id AND es.is_active = 1
        LEFT JOIN salary_systems ss ON e.salary_system_id = ss.id
        WHERE sp.id = ? AND sp.deleted_at IS NULL
    ");
    $stmt->execute([$salary_id]);
    $salary = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$salary) {
        $_SESSION['error'] = 'الراتب غير موجود';
        header('Location: monthly.php?month=' . $month);
        exit;
    }
    
    // جلب سجل المدفوعات
    $stmtP = $pdo->prepare("SELECT * FROM payment_tracking WHERE salary_payment_id = ? ORDER BY created_at DESC");
    $stmtP->execute([$salary_id]);
    $payments = $stmtP->fetchAll();
    
    $totalPaid = array_sum(array_column($payments, 'amount'));
    $remaining = (float)$salary['net_salary'] - $totalPaid;
    
    // جلب العمولات حسب القسم (إذا كان دكتور أو فني)
    $commissionByDept = [];
    if (in_array($salary['employee_type'], ['DOCTOR', 'LAB_TECH', 'TECHNICIAN'])) {
        $stmtD = $pdo->prepare("
            SELECT d.department_name, ed.commission_rate,
                   COALESCE(SUM(ii.total_price * (i.paid_amount / NULLIF(i.total_amount, 0))), 0) as dept_paid
            FROM invoices i
            JOIN patient_visits pv ON i.visit_id = pv.id
            JOIN invoice_items ii ON ii.invoice_id = i.id
            JOIN services s ON ii.service_id = s.id
            JOIN departments d ON s.department_id = d.id
            LEFT JOIN employee_departments ed ON ed.employee_id = ? AND ed.department_id = d.id AND ed.is_active = 1
            WHERE pv.doctor_id = ? AND YEAR(i.invoice_date) = ? AND MONTH(i.invoice_date) = ?
            AND i.status != 'CANCELLED' AND i.deleted_at IS NULL
            GROUP BY d.id, d.department_name, ed.commission_rate
        ");
        $sMonth = date('n', strtotime($salary['salary_month']));
        $sYear = date('Y', strtotime($salary['salary_month']));
        $stmtD->execute([$salary['employee_id'], $salary['employee_id'], $sYear, $sMonth]);
        $commissionByDept = $stmtD->fetchAll();
    }

    // جلب تفاصيل العمولة المسجلة (commission_calculations)
    $commissionDetails = null;
    $commissionDepts = [];
    $stmtCC = $pdo->prepare("
        SELECT *
        FROM commission_calculations
        WHERE employee_id = ? AND salary_month = ?
        ORDER BY id DESC
        LIMIT 1
    ");
    $stmtCC->execute([$salary['employee_id'], $salary['salary_month']]);
    $commissionDetails = $stmtCC->fetch(PDO::FETCH_ASSOC);
    if ($commissionDetails && !empty($commissionDetails['details'])) {
        $det = json_decode($commissionDetails['details'], true);
        if ($det && isset($det['departments'])) {
            $deptIds = array_column($det['departments'], 'department_id');
            if (!empty($deptIds)) {
                $placeholders = implode(',', array_fill(0, count($deptIds), '?'));
                $stmtDn = $pdo->prepare("SELECT id, department_name FROM departments WHERE id IN ($placeholders)");
                $stmtDn->execute($deptIds);
                $deptNames = [];
                foreach ($stmtDn->fetchAll(PDO::FETCH_ASSOC) as $d) {
                    $deptNames[$d['id']] = $d['department_name'];
                }
                foreach ($det['departments'] as &$dept) {
                    $dept['department_name'] = $deptNames[$dept['department_id']] ?? ('قسم ' . $dept['department_id']);
                }
                $commissionDepts = $det['departments'];
            }
        }
    }

} catch (Exception $e) {
    $_SESSION['error'] = 'خطأ في الحصول على بيانات الراتب: ' . $e->getMessage();
    header('Location: monthly.php?month=' . $month);
    exit;
}

$employee_types = [
    'DOCTOR' => 'طبيب', 'NURSE' => 'ممرض', 'LAB_TECH' => 'فني مختبر',
    'RECEPTIONIST' => 'موظف استقبال', 'ACCOUNTANT' => 'محاسب',
    'ADMIN' => 'إداري', 'MANAGER' => 'مدير', 'PHARMACIST' => 'صيدلي'
];
$commission_type_labels = [
    'REVENUE' => 'نسبة من الإيرادات', 'PROFIT' => 'نسبة من الأرباح',
    'COLLECTED' => 'نسبة من المحصل', 'PROCEDURE' => 'عدد الإجراءات'
];
$payment_methods = [
    'CASH' => 'نقداً', 'BANK_TRANSFER' => 'تحويل بنكي', 'CHECK' => 'شيك'
];
$status_badges = [
    'PENDING' => ['label' => 'قيد الانتظار', 'class' => 'warning'],
    'APPROVED' => ['label' => 'معتمد', 'class' => 'success'],
    'PARTIAL' => ['label' => 'مدفوع جزئياً', 'class' => 'info'],
    'PAID' => ['label' => 'مدفوع كلياً', 'class' => 'primary'],
    'CANCELLED' => ['label' => 'ملغي', 'class' => 'danger']
];
$sb = $status_badges[$salary['status']] ?? ['label' => $salary['status'], 'class' => 'secondary'];

$gross = (float)$salary['base_salary'] + (float)$salary['hourly_amount']
       + (float)$salary['commission_amount'] + (float)$salary['bonus_amount']
       + (float)$salary['overtime_amount'];

$page_title = 'كشف راتب - ' . $salary['employee_name'];
require_once '../../includes/header.php';
?>
<style>
.salary-card { background: var(--card-bg); border: 1px solid var(--card-border); border-radius: var(--radius-lg); overflow: hidden; margin-bottom: 24px; backdrop-filter: blur(var(--card-blur)); }
.salary-card .card-title { padding: 20px 24px 0; font-size: 15px; font-weight: 700; color: var(--primary); margin-bottom: 4px; }
.salary-card .card-subtitle { padding: 0 24px; font-size: 12px; color: var(--text-muted); }
.salary-card .card-body { padding: 16px 24px 20px; }
.fin-row { display: flex; justify-content: space-between; align-items: center; padding: 10px 0; border-bottom: 1px solid var(--border-color); }
.fin-row:last-child { border-bottom: none; }
.fin-label { color: var(--text-muted); font-size: 14px; }
.fin-label i { width: 18px; margin-left: 6px; }
.fin-value { font-weight: 600; font-size: 14px; color: var(--text-color); direction: ltr; text-align: left; }
.fin-value.positive { color: var(--success); }
.fin-value.negative { color: var(--danger); }
.fin-value.muted { color: var(--text-muted); }
.total-gross { background: rgba(var(--primary-rgb), 0.08); border-radius: var(--radius-md); padding: 12px 16px; margin-top: 8px; }
.total-gross .fin-label { color: var(--primary); font-weight: 600; }
.total-gross .fin-value { color: var(--primary); font-size: 16px; }
.net-box { background: linear-gradient(135deg, #059669 0%, #10b981 50%, #34d399 100%); border-radius: var(--radius-md); padding: 28px; text-align: center; }
.net-box .net-label { color: rgba(255,255,255,0.85); font-size: 13px; font-weight: 500; letter-spacing: 0.5px; }
.net-box .net-amount { color: #fff; font-size: 42px; font-weight: 800; line-height: 1.2; margin-top: 4px; direction: ltr; }
.info-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 16px; padding: 0; }
.info-item { background: var(--hover-bg); border-radius: var(--radius-sm); padding: 12px 16px; }
.info-item .info-label { font-size: 11px; color: var(--text-muted); text-transform: uppercase; letter-spacing: 0.3px; }
.info-item .info-value { font-size: 14px; font-weight: 600; color: var(--text-color); margin-top: 2px; }
.payment-row { display: flex; justify-content: space-between; align-items: center; padding: 8px 0; border-bottom: 1px dashed var(--border-color); font-size: 13px; }
.payment-row:last-child { border-bottom: none; }
@media print {
    .main-sidebar, .main-header, .page-header, .no-print { display: none !important; }
    body { background: #fff !important; }
    .salary-card { break-inside: avoid; box-shadow: none !important; border: 1px solid #ddd !important; }
    .net-box { background: #059669 !important; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    .container-fluid { max-width: 100% !important; padding: 0 !important; }
}
</style>

<div class="container-fluid">
    <div class="page-header fade-in-up no-print">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="fas fa-file-invoice-dollar"></i> الحركة المالية الكاملة</h2>
                <p class="mb-0 small">رقم الدفع: <?php echo $salary['payment_number']; ?></p>
            </div>
            <div class="d-flex gap-2">
                <button onclick="window.print()" class="btn btn-primary-custom">
                    <i class="fas fa-print"></i> طباعة
                </button>
                <a href="payments.php?month=<?php echo $month; ?>" class="btn btn-light">
                    <i class="fas fa-arrow-right"></i> الدفعات
                </a>
            </div>
        </div>
    </div>

    <!-- Employee Info + Status -->
    <div class="salary-card fade-in-up">
        <div class="card-title"><i class="fas fa-user-circle"></i> بيانات الموظف والحالة</div>
        <div class="card-body">
            <div class="info-grid">
                <div class="info-item">
                    <div class="info-label">الاسم</div>
                    <div class="info-value"><?php echo htmlspecialchars($salary['employee_name']); ?></div>
                </div>
                <div class="info-item">
                    <div class="info-label">الكود</div>
                    <div class="info-value"><?php echo htmlspecialchars($salary['employee_code'] ?? '---'); ?></div>
                </div>
                <div class="info-item">
                    <div class="info-label">القسم</div>
                    <div class="info-value"><?php echo htmlspecialchars($salary['department_name'] ?? '---'); ?></div>
                </div>
                <div class="info-item">
                    <div class="info-label">نظام الراتب</div>
                    <div class="info-value"><?php echo htmlspecialchars($salary['salary_system_name'] ?? '---'); ?></div>
                </div>
                <div class="info-item">
                    <div class="info-label">نوع الموظف</div>
                    <div class="info-value"><?php echo $employee_types[$salary['employee_type']] ?? $salary['employee_type']; ?></div>
                </div>
                <div class="info-item">
                    <div class="info-label">الحالة المالية</div>
                    <div class="info-value"><span class="badge bg-<?php echo $sb['class']; ?>"><?php echo $sb['label']; ?></span></div>
                </div>
            </div>
        </div>
    </div>

    <!-- Commission by Department (for doctors/technicians) -->
    <?php if (!empty($commissionByDept)): ?>
    <div class="salary-card fade-in-up">
        <div class="card-title"><i class="fas fa-percent text-primary"></i> العمولات حسب القسم</div>
        <div class="card-subtitle">شهر <?php echo date('m/Y', strtotime($salary['salary_month'])); ?></div>
        <div class="card-body">
            <?php foreach ($commissionByDept as $cd):
                $comm = (float)$cd['dept_paid'] * ((float)$cd['commission_rate'] / 100);
            ?>
            <div class="fin-row">
                <span class="fin-label"><i class="fas fa-building"></i> <?php echo htmlspecialchars($cd['department_name']); ?></span>
                <span class="fin-value positive">
                    <?php echo formatCurrency($comm); ?>
                    <small class="muted">(مبلغ محصل: <?php echo formatCurrency($cd['dept_paid']); ?> × <?php echo $cd['commission_rate']; ?>%)</small>
                </span>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- Commission Calculations Details (from commission_calculations) -->
    <?php if ($commissionDetails && !empty($commissionDepts)): ?>
    <div class="salary-card fade-in-up">
        <div class="card-title"><i class="fas fa-receipt text-info"></i> تفاصيل العمولة — الإيصالات المشمولة</div>
        <div class="card-subtitle"><?php echo $commissionDetails['commission_type'] === 'COLLECTED' ? 'نسبة من المحصل' : $commissionDetails['commission_type']; ?>
            | القاعدة: <?php echo formatCurrency($commissionDetails['base_amount']); ?>
            | العمولة: <?php echo formatCurrency($commissionDetails['commission_amount']); ?></div>
        <div class="card-body">
            <?php foreach ($commissionDepts as $dept): ?>
            <div style="margin-bottom: 16px; padding: 12px; background: var(--hover-bg); border-radius: var(--radius-sm);">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
                    <strong><i class="fas fa-building"></i> <?php echo htmlspecialchars($dept['department_name']); ?></strong>
                    <span class="text-success fw-bold">
                        <?php echo formatCurrency($dept['commission_amount']); ?>
                        <small class="text-muted">
                            (<?php echo isset($dept['base_amount']) ? 'محصل: ' . formatCurrency($dept['base_amount']) : 'قيمة: ' . formatCurrency($dept['dept_value'] ?? 0); ?>
                            × <?php echo $dept['commission_rate']; ?>%)
                        </small>
                    </span>
                </div>
                <?php if (!empty($dept['items'])): ?>
                <div style="font-size: 12px; color: var(--text-muted);">
                    <table style="width: 100%; border-collapse: collapse;">
                        <thead>
                            <tr style="border-bottom: 1px solid var(--border-color);">
                                <th style="padding: 4px 8px; text-align: right;">#</th>
                                <th style="padding: 4px 8px; text-align: right;">المريض</th>
                                <th style="padding: 4px 8px; text-align: left;">المبلغ</th>
                                <th style="padding: 4px 8px; text-align: center;">التاريخ</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($dept['items'] as $ix => $item): ?>
                            <tr style="border-bottom: 1px dashed var(--border-color);">
                                <td style="padding: 4px 8px;"><?php echo $ix + 1; ?></td>
                                <td style="padding: 4px 8px;"><?php echo htmlspecialchars($item['patient'] ?? ''); ?></td>
                                <td style="padding: 4px 8px; text-align: left; direction: ltr;">
                                    <?php echo formatCurrency($item['amount'] ?? $item['price'] ?? 0); ?>
                                </td>
                                <td style="padding: 4px 8px; text-align: center;">
                                    <?php echo isset($item['date']) && $item['date'] ? date('d/m/Y', strtotime($item['date'])) : '-'; ?>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php else: ?>
                <div class="text-muted small">لا توجد إيصالات مفصلة</div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
            <div style="display: flex; justify-content: space-between; padding: 8px 12px; background: rgba(var(--primary-rgb), 0.08); border-radius: var(--radius-sm);">
                <span class="fw-bold">إجمالي العمولة</span>
                <span class="fw-bold text-success"><?php echo formatCurrency($commissionDetails['commission_amount']); ?></span>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Salary Details -->
    <div class="row g-3">
        <div class="col-md-7">
            <div class="salary-card fade-in-up h-100">
                <div class="card-title"><i class="fas fa-plus-circle text-success"></i> الإضافات والاستحقاقات</div>
                <div class="card-subtitle">شهر <?php echo date('m/Y', strtotime($salary['salary_month'])); ?></div>
                <div class="card-body">
                    <div class="fin-row">
                        <span class="fin-label"><i class="fas fa-money-bill-wave"></i> الراتب الأساسي</span>
                        <span class="fin-value positive"><?php echo formatCurrency($salary['base_salary']); ?></span>
                    </div>
                    <?php if ((float)$salary['hourly_amount'] > 0): ?>
                    <div class="fin-row">
                        <span class="fin-label"><i class="fas fa-clock"></i> أجور الساعات</span>
                        <span class="fin-value positive"><?php echo formatCurrency($salary['hourly_amount']); ?> <small class="muted">(<?php echo $salary['total_hours']; ?> س × <?php echo formatCurrency($salary['hourly_rate']); ?>)</small></span>
                    </div>
                    <?php endif; ?>
                    <?php if ((float)$salary['commission_amount'] > 0): ?>
                    <div class="fin-row">
                        <span class="fin-label"><i class="fas fa-percent"></i> العمولات</span>
                        <span class="fin-value positive"><?php echo formatCurrency($salary['commission_amount']); ?> <small class="muted">(<?php echo $commission_type_labels[$salary['commission_type']] ?? $salary['commission_type']; ?>)</small></span>
                    </div>
                    <?php endif; ?>
                    <?php if ((float)$salary['overtime_amount'] > 0): ?>
                    <div class="fin-row">
                        <span class="fin-label"><i class="fas fa-hourglass-half"></i> الساعات الإضافية</span>
                        <span class="fin-value positive"><?php echo formatCurrency($salary['overtime_amount']); ?> <small class="muted">(<?php echo $salary['overtime_hours']; ?> س)</small></span>
                    </div>
                    <?php endif; ?>
                    <?php if ((float)$salary['bonus_amount'] > 0): ?>
                    <div class="fin-row">
                        <span class="fin-label"><i class="fas fa-gift"></i> المكافآت</span>
                        <span class="fin-value positive"><?php echo formatCurrency($salary['bonus_amount']); ?></span>
                    </div>
                    <?php endif; ?>
                    <div class="total-gross">
                        <div class="fin-row" style="border: none; padding: 0;">
                            <span class="fin-label"><i class="fas fa-calculator"></i> الإجمالي قبل الاستقطاعات</span>
                            <span class="fin-value"><?php echo formatCurrency($gross); ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-5">
            <div class="salary-card fade-in-up h-100">
                <div class="card-title"><i class="fas fa-minus-circle text-danger"></i> الاستقطاعات</div>
                <div class="card-body">
                    <?php if ((float)$salary['deductions'] > 0): ?>
                    <div class="fin-row">
                        <span class="fin-label"><i class="fas fa-file-invoice"></i> إجمالي الاستقطاعات</span>
                        <span class="fin-value negative">- <?php echo formatCurrency($salary['deductions']); ?></span>
                    </div>
                    <?php else: ?>
                    <div class="fin-row">
                        <span class="fin-label"><i class="fas fa-check-circle text-success"></i> لا توجد استقطاعات</span>
                        <span class="fin-value muted">0.00</span>
                    </div>
                    <?php endif; ?>
                    <hr>
                    <div class="net-box">
                        <div class="net-label">الراتب الصافي</div>
                        <div class="net-amount"><?php echo formatCurrency($salary['net_salary']); ?></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Payment History / Tracking -->
    <div class="salary-card fade-in-up">
        <div class="card-title"><i class="fas fa-credit-card"></i> سجل المدفوعات</div>
        <div class="card-subtitle">إجمالي المدفوع: <?php echo formatCurrency($totalPaid); ?> | المتبقي: <?php echo formatCurrency($remaining); ?></div>
        <div class="card-body">
            <?php if (empty($payments)): ?>
            <div class="fin-row">
                <span class="fin-label"><i class="fas fa-info-circle"></i> لا توجد دفعات مسجلة بعد</span>
                <span class="fin-value muted">---</span>
            </div>
            <?php else: ?>
                <?php foreach ($payments as $i => $pm): 
                    $pmNum = count($payments) - $i;
                ?>
                <div class="payment-row">
                    <div>
                        <strong>#<?php echo $pmNum; ?></strong>
                        <span class="text-muted ms-2"><?php echo date('d/m/Y', strtotime($pm['payment_date'])); ?></span>
                        <span class="badge bg-<?php echo $pm['payment_method'] === 'CASH' ? 'success' : ($pm['payment_method'] === 'BANK_TRANSFER' ? 'info' : 'secondary'); ?> ms-2">
                            <?php echo $payment_methods[$pm['payment_method']] ?? $pm['payment_method']; ?>
                        </span>
                    </div>
                    <div>
                        <strong class="text-success"><?php echo formatCurrency($pm['amount']); ?></strong>
                        <?php if ($pm['bank_reference']): ?>
                        <small class="text-muted ms-2">📎 <?php echo htmlspecialchars($pm['bank_reference']); ?></small>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
                <hr>
                <div class="row g-2">
                    <div class="col-md-4">
                        <div class="p-2 border rounded text-center">
                            <small class="text-muted">صافي الراتب</small>
                            <div class="fw-bold"><?php echo formatCurrency($salary['net_salary']); ?></div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="p-2 border rounded text-center">
                            <small class="text-muted">المدفوع</small>
                            <div class="fw-bold text-success"><?php echo formatCurrency($totalPaid); ?></div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="p-2 border rounded text-center">
                            <small class="text-muted">المتبقي</small>
                            <div class="fw-bold <?php echo $remaining > 0 ? 'text-danger' : 'text-muted'; ?>">
                                <?php echo formatCurrency($remaining); ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- System Info -->
    <div class="salary-card fade-in-up no-print">
        <div class="card-title"><i class="fas fa-history"></i> معلومات النظام</div>
        <div class="card-body">
            <div class="info-grid">
                <div class="info-item">
                    <div class="info-label">تاريخ الإنشاء</div>
                    <div class="info-value"><?php echo date('d/m/Y H:i', strtotime($salary['created_at'])); ?></div>
                </div>
                <div class="info-item">
                    <div class="info-label">آخر تحديث</div>
                    <div class="info-value"><?php echo date('d/m/Y H:i', strtotime($salary['updated_at'])); ?></div>
                </div>
                <div class="info-item">
                    <div class="info-label">شهر الراتب</div>
                    <div class="info-value"><?php echo date('m/Y', strtotime($salary['salary_month'])); ?></div>
                </div>
                <?php if ($salary['notes']): ?>
                <div class="info-item" style="grid-column: 1 / -1;">
                    <div class="info-label">ملاحظات</div>
                    <div class="info-value"><?php echo nl2br(htmlspecialchars($salary['notes'])); ?></div>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
<?php require_once '../../includes/footer.php'; ?>
