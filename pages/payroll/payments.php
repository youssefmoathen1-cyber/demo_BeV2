<?php
/**
 * صفحة إدارة الدفعات والتحويلات البنكية - مع دفع جزئي
 * الإصدار: 1.1.0
 */

require_once '../../config/config.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: ../../logout.php');
    exit;
}

if (!hasPermission('payroll', 'allow_edit')) {
    header('Location: ../../unauthorized.php');
    exit;
}

// ==================== معالجة الإجراءات ====================

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    try {
        if ($_POST['action'] === 'record_payment') {
            $salary_id = (int)$_POST['salary_id'];
            $payment_date = $_POST['payment_date'];
            $payment_method = $_POST['payment_method'];
            $bank_reference = $_POST['bank_reference'] ?? null;
            $notes = $_POST['notes'] ?? null;
            $amount_paid = (float)($_POST['amount_paid'] ?? 0);
            
            $pdo->beginTransaction();
            
            $stmt = $pdo->prepare("SELECT employee_id, salary_month, net_salary, COALESCE(paid_amount,0) as paid_amount FROM salary_payments WHERE id = ? AND status IN ('APPROVED','PARTIAL') FOR UPDATE");
            $stmt->execute([$salary_id]);
            $sal = $stmt->fetch();
            if (!$sal) throw new Exception('الراتب غير موجود أو تم دفعها مسبقاً');
            
            $currentPaid = (float)$sal['paid_amount'];
            if ($amount_paid <= 0) throw new Exception('المبلغ المدفوع يجب أن يكون أكبر من 0');
            if ($currentPaid + $amount_paid > (float)$sal['net_salary']) throw new Exception('المبلغ يتجاوز الراتب المستحق');
            
            // تسجيل الدفع
            $stmt = $pdo->prepare("
                INSERT INTO payment_tracking 
                (salary_payment_id, employee_id, salary_month, payment_method, amount, payment_date, bank_reference, notes, created_by)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $stmt->execute([$salary_id, $sal['employee_id'], $sal['salary_month'], $payment_method, $amount_paid, $payment_date, $bank_reference, $notes, $_SESSION['user_id']]);
            
            // تحديث المبلغ المدفوع
            $newPaid = $currentPaid + $amount_paid;
            $stmt = $pdo->prepare("UPDATE salary_payments SET paid_amount = ?, updated_at = NOW() WHERE id = ?");
            $stmt->execute([$newPaid, $salary_id]);
            
            // تحديد الحالة الجديدة
            if (abs($newPaid - (float)$sal['net_salary']) < 0.01) {
                $stmt = $pdo->prepare("UPDATE salary_payments SET status = 'PAID', payment_date = ?, payment_method = ?, bank_reference = ?, notes = ?, updated_at = NOW() WHERE id = ?");
                $stmt->execute([$payment_date, $payment_method, $bank_reference, $notes, $salary_id]);
                $_SESSION['success'] = '✅ تم دفع الراتب كاملاً';
            } else {
                $stmt = $pdo->prepare("UPDATE salary_payments SET status = 'PARTIAL', updated_at = NOW() WHERE id = ?");
                $stmt->execute([$salary_id]);
                $_SESSION['success'] = '✅ تم تسجيل دفعة جزئية بقيمة ' . number_format($amount_paid, 2) . ' USD';
            }
            
            $pdo->commit();
        }
    } catch (Exception $e) {
        $pdo->rollBack();
        $_SESSION['error'] = 'خطأ: ' . $e->getMessage();
    }
    
    header('Location: ' . $_SERVER['REQUEST_URI']);
    exit;
}

$page_title = 'إدارة الدفعات';
require_once '../../includes/header.php';

// ==================== المتغيرات ====================

$current_month = isset($_GET['month']) ? $_GET['month'] : date('Y-m');
$first_day = $current_month . '-01';

// التأكد من وجود عمود paid_amount
try {
    $pdo->exec("ALTER TABLE salary_payments ADD COLUMN IF NOT EXISTS paid_amount DECIMAL(12,2) DEFAULT 0 AFTER net_salary");
} catch (PDOException $e) {
    // العمود موجود مسبقاً
}

// التأكد من وجود PARTIAL في ENUM
try {
    $pdo->exec("ALTER TABLE salary_payments MODIFY COLUMN status ENUM('PENDING','APPROVED','PARTIAL','PAID','CANCELLED') DEFAULT 'PENDING'");
} catch (PDOException $e) {
    // Modifié mسبقاً
}

// الحصول على الرواتب الموافق عليها والمدفوعة والجزئية
try {
    $stmt = $pdo->prepare("
        SELECT 
            sp.*,
            CONCAT(e.first_name, ' ', e.last_name) as employee_name,
            COALESCE((SELECT SUM(amount) FROM payment_tracking WHERE salary_payment_id = sp.id), 0) as computed_paid,
            sp.net_salary - GREATEST(COALESCE(sp.paid_amount, 0), COALESCE((SELECT SUM(amount) FROM payment_tracking WHERE salary_payment_id = sp.id), 0)) as remaining
        FROM salary_payments sp
        INNER JOIN employees e ON sp.employee_id = e.id
        WHERE sp.salary_month = ?
        AND sp.deleted_at IS NULL
        AND sp.status IN ('APPROVED', 'PARTIAL', 'PAID')
        ORDER BY sp.status DESC, employee_name ASC
    ");
    $stmt->execute([$first_day]);
    $salaries = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    error_log($e->getMessage());
    $salaries = [];
}

// جلب عدد الإيصالات لكل راتب من commission_calculations
$receiptCounts = [];
if (!empty($salaries)) {
    try {
        $stmtRC = $pdo->prepare("SELECT employee_id, salary_month, details FROM commission_calculations WHERE (employee_id, salary_month) IN (SELECT employee_id, salary_month FROM salary_payments WHERE salary_month = ? AND deleted_at IS NULL AND status IN ('APPROVED','PARTIAL','PAID'))");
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

// الإحصائيات
$stats = ['approved' => 0, 'partial' => 0, 'paid' => 0, 'total_approved' => 0, 'total_partial' => 0, 'total_paid' => 0];
foreach ($salaries as $sal) {
    $remaining = (float)$sal['remaining'];
    $net = (float)$sal['net_salary'];
    if ($sal['status'] === 'PAID' || $remaining <= 0.01) {
        $stats['paid']++;
        $stats['total_paid'] += $net;
    } elseif ($sal['status'] === 'PARTIAL' || ((float)$sal['computed_paid'] > 0 && $remaining > 0.01)) {
        $stats['partial']++;
        $stats['total_partial'] += (float)$sal['computed_paid'];
    } else {
        $stats['approved']++;
        $stats['total_approved'] += $net;
    }
}

// formatCurrency is defined in helpers.php
?>
<style>
    .page-header-custom { background: white; padding: 20px; border-radius: 8px; margin-bottom: 20px; box-shadow: 0 2px 4px rgba(0,0,0,0.1); }
    .stat-card { background: white; padding: 15px; border-radius: 8px; margin-bottom: 15px; box-shadow: 0 2px 4px rgba(0,0,0,0.1); border-right: 4px solid #667eea; }
    .stat-value { font-size: 24px; font-weight: bold; color: #667eea; }
    .table-container { background: white; border-radius: 8px; overflow: hidden; box-shadow: 0 2px 4px rgba(0,0,0,0.1); }
    .table { margin: 0; }
</style>
<div class="container-fluid">
    <!-- Header -->
    <div class="page-header-custom">
        <div class="row">
            <div class="col-md-8">
                <h2><i class="fas fa-money-check"></i> إدارة الدفعات</h2>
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
            <i class="fas fa-check"></i> <?php echo $_SESSION['success']; unset($_SESSION['success']); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>
    <?php if (isset($_SESSION['error'])): ?>
        <div class="alert alert-danger alert-dismissible fade show">
            <i class="fas fa-times"></i> <?php echo $_SESSION['error']; unset($_SESSION['error']); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- Statistics -->
    <div class="row mb-4">
        <div class="col-md-3">
            <div class="stat-card" style="border-right-color: #ffc107;">
                <div style="color: #ffc107; font-weight: 600;"><i class="fas fa-hourglass"></i> معلق</div>
                <div class="stat-value" style="color: #ffc107;"><?php echo $stats['approved']; ?></div>
                <small class="text-muted"><?php echo formatCurrency($stats['total_approved']); ?></small>
            </div>
        </div>
        <div class="col-md-3">
            <div class="stat-card" style="border-right-color: #17a2b8;">
                <div style="color: #17a2b8; font-weight: 600;"><i class="fas fa-clock"></i> مدفوع جزئياً</div>
                <div class="stat-value" style="color: #17a2b8;"><?php echo $stats['partial']; ?></div>
                <small class="text-muted">مدفوع: <?php echo formatCurrency($stats['total_partial']); ?></small>
            </div>
        </div>
        <div class="col-md-3">
            <div class="stat-card" style="border-right-color: #28a745;">
                <div style="color: #28a745; font-weight: 600;"><i class="fas fa-check"></i> مدفوع كلياً</div>
                <div class="stat-value" style="color: #28a745;"><?php echo $stats['paid']; ?></div>
                <small class="text-muted"><?php echo formatCurrency($stats['total_paid']); ?></small>
            </div>
        </div>
    </div>

    <!-- Table -->
    <div class="table-container">
        <table class="table table-hover">
            <thead>
                <tr>
                    <th>الموظف</th>
                    <th class="text-end">صافي الراتب</th>
                    <th class="text-end">المدفوع</th>
                    <th class="text-end">المتبقي</th>
                    <th class="text-center">#إيصالات</th>
                    <th>الحالة</th>
                    <th>تاريخ الدفع</th>
                    <th>الإجراء</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($salaries)): ?>
                    <tr>
                        <td colspan="8" class="text-center text-muted py-4">لا توجد رواتب موافق عليها</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($salaries as $sal): 
                        $remaining = (float)$sal['remaining'];
                        $computedPaid = (float)$sal['computed_paid'];
                        $netSalary = (float)$sal['net_salary'];
                        $isPaid = ($sal['status'] === 'PAID' || $remaining <= 0.01);
                        $isPartial = ($sal['status'] === 'PARTIAL' || ($computedPaid > 0 && $remaining > 0.01));
                    ?>
                        <tr>
                            <td><strong><?php echo htmlspecialchars($sal['employee_name']); ?></strong></td>
                            <td class="text-end"><?php echo formatCurrency($netSalary); ?></td>
                            <td class="text-end text-success"><?php echo formatCurrency($computedPaid); ?></td>
                            <td class="text-end <?php echo $remaining > 0 ? 'text-danger' : 'text-muted'; ?>">
                                <?php echo formatCurrency($remaining); ?>
                            </td>
                            <td class="text-center">
                                <?php 
                                $rcKey = $sal['employee_id'] . '_' . $sal['salary_month'];
                                if (isset($receiptCounts[$rcKey]) && $receiptCounts[$rcKey] > 0): ?>
                                    <span class="badge bg-info"><?php echo $receiptCounts[$rcKey]; ?></span>
                                <?php else: ?>
                                    <span class="text-muted">-</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($isPaid): ?>
                                    <span class="badge bg-success">مدفوع كلياً</span>
                                <?php elseif ($isPartial): ?>
                                    <span class="badge bg-info">مدفوع جزئياً</span>
                                <?php else: ?>
                                    <span class="badge bg-warning">معلق</span>
                                <?php endif; ?>
                            </td>
                            <td><?php echo $sal['payment_date'] ? date('d/m/Y', strtotime($sal['payment_date'])) : '-'; ?></td>
                            <td>
                                <?php if (!$isPaid): ?>
                                    <button type="button" class="btn btn-sm btn-success" 
                                            data-bs-toggle="modal" data-bs-target="#paymentModal"
                                            data-salary-id="<?php echo $sal['id']; ?>"
                                            data-employee="<?php echo htmlspecialchars($sal['employee_name']); ?>"
                                            data-remaining="<?php echo $remaining; ?>"
                                            data-net="<?php echo $netSalary; ?>">
                                        <i class="fas fa-credit-card"></i> <?php echo $isPartial ? 'دفع الباقي' : 'دفع'; ?>
                                    </button>
                                <?php else: ?>
                                    <span class="badge bg-success">تم الدفع</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Payment Modal -->
<div class="modal fade" id="paymentModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST">
                <?php csrfField(); ?>
                <input type="hidden" name="action" value="record_payment">
                <input type="hidden" name="salary_id" id="salary_id_input" value="">
                
                <div class="modal-header">
                    <h5 class="modal-title">تسجيل دفع الراتب</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">الموظف</label>
                        <input type="text" class="form-control" id="employee_name" readonly>
                    </div>
                    
                    <div class="row mb-3">
                        <div class="col-md-4">
                            <label class="form-label">صافي الراتب</label>
                            <input type="text" class="form-control" id="net_salary_display" readonly>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">المتبقي</label>
                            <input type="text" class="form-control" id="remaining_display" readonly style="color:#dc3545;font-weight:bold;">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">المبلغ المدفوع <span class="text-danger">*</span></label>
                            <input type="number" step="0.01" name="amount_paid" id="amount_paid" class="form-control" required min="0.01">
                        </div>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label">تاريخ الدفع</label>
                        <input type="date" name="payment_date" class="form-control" required value="<?php echo date('Y-m-d'); ?>">
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label">طريقة الدفع</label>
                        <select name="payment_method" class="form-control" required>
                            <option value="BANK_TRANSFER">تحويل بنكي</option>
                            <option value="CASH">نقداً</option>
                            <option value="CHECK">شيك</option>
                        </select>
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label">المرجع البنكي (اختياري)</label>
                        <input type="text" name="bank_reference" class="form-control" placeholder="رقم التحويل أو الشيك">
                    </div>
                    
                    <div class="mb-3">
                        <label class="form-label">ملاحظات (اختياري)</label>
                        <textarea name="notes" class="form-control" rows="3"></textarea>
                    </div>
                </div>
                
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                    <button type="submit" class="btn btn-success"><i class="fas fa-check"></i> تسجيل الدفع</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
    document.getElementById('paymentModal').addEventListener('show.bs.modal', function (event) {
        const button = event.relatedTarget;
        document.getElementById('salary_id_input').value = button.getAttribute('data-salary-id');
        document.getElementById('employee_name').value = button.getAttribute('data-employee');
        document.getElementById('net_salary_display').value = parseFloat(button.getAttribute('data-net')).toFixed(2) + ' USD';
        document.getElementById('remaining_display').value = parseFloat(button.getAttribute('data-remaining')).toFixed(2) + ' USD';
        document.getElementById('amount_paid').value = parseFloat(button.getAttribute('data-remaining')).toFixed(2);
        document.getElementById('amount_paid').max = parseFloat(button.getAttribute('data-remaining')).toFixed(2);
    });
</script>
<?php require_once '../../includes/footer.php'; ?>
</html>
