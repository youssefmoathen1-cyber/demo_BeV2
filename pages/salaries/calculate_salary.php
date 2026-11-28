<?php
/**
 * صفحة احتساب الرواتب - ClinicFlow System
 * الإصدار: 1.1.0
 * آخر تحديث: 2026-03-26
 */

require_once '../../config/config.php';

canAdd('salaries') or die('ليس لديك صلاحية احتساب الرواتب');

// ==================== دوال مساعدة ====================

function formatCurrencySalary($amount) {
    return number_format((float)$amount, 2, '.', ',') . ' USD';
}

function formatNumberSalary($number) {
    return number_format((float)$number, 0, '.', ',');
}

/**
 * حساب العمولة المتوقعة بناءً على نظام الدفع ونوع العمولة
 * @param array $employee بيانات الموظف
 * @return float قيمة العمولة المتوقعة
 */
function calculateExpectedCommission($employee) {
    $commission_rate = floatval($employee['commission_rate'] ?? 0);
    $commission_type = $employee['commission_type'] ?? 'COLLECTED';
    $target_specialties = floatval($employee['target_specialties'] ?? 0);
    $employee_type = $employee['employee_type'] ?? '';
    
    if ($commission_rate <= 0) {
        return 0;
    }
    
    // تقدير الإيرادات الشهرية حسب نوع الموظف
    $estimated_revenue = 0;
    $estimated_collected = 0;
    $estimated_procedures = 20; // متوسط عدد الإجراءات الشهرية
    
    switch ($employee_type) {
        case 'DOCTOR':
            // تقدير إيرادات الطبيب: بين 3000-8000 دولار شهرياً
            $estimated_revenue = 5000;
            $estimated_collected = 4000;
            break;
        case 'NURSE':
            // تقدير إيرادات الممرض: بين 500-2000 دولار
            $estimated_revenue = 1000;
            $estimated_collected = 800;
            $estimated_procedures = 30;
            break;
        case 'LAB_TECH':
            // تقدير إيرادات فني المخبر: بين 500-1500 دولار
            $estimated_revenue = 800;
            $estimated_collected = 600;
            $estimated_procedures = 25;
            break;
        default:
            $estimated_revenue = 1000;
            $estimated_collected = 800;
    }
    
    // حساب العمولة حسب نوع العمولة
    switch ($commission_type) {
        case 'REVENUE':
            // نسبة من إجمالي الإيرادات
            return $estimated_revenue * ($commission_rate / 100);
        case 'PROCEDURE':
            // قيمة ثابتة لكل إجراء
            return $estimated_procedures * $commission_rate;
        case 'COLLECTED':
        default:
            // نسبة من المبلغ المحصل
            return $estimated_collected * ($commission_rate / 100);
    }
}

/**
 * الحصول على نص وصف العمولة المتوقعة
 * @param array $employee بيانات الموظف
 * @return string نص الوصف
 */
function getExpectedCommissionDescription($employee) {
    $commission_rate = floatval($employee['commission_rate'] ?? 0);
    $commission_type = $employee['commission_type'] ?? 'COLLECTED';
    $expected = calculateExpectedCommission($employee);
    
    if ($commission_rate <= 0) {
        return 'لا توجد عمولة (نسبة العمولة 0%)';
    }
    
    $rate_text = $commission_rate . '%';
    if ($commission_type == 'PROCEDURE') {
        $rate_text = $commission_rate . ' ' . ($commission_rate == 1 ? 'دولار' : 'دولار') . ' لكل إجراء';
    }
    
    $type_text = '';
    switch ($commission_type) {
        case 'REVENUE':
            $type_text = 'نسبة من إجمالي الإيرادات';
            break;
        case 'PROCEDURE':
            $type_text = 'قيمة ثابتة لكل إجراء';
            break;
        case 'COLLECTED':
        default:
            $type_text = 'نسبة من المبلغ المحصل';
    }
    
    return "{$rate_text} ({$type_text}) = تقدير {$expected} USD شهرياً";
}

// ==================== متغيرات الصفحة ====================
$year = isset($_GET['year']) ? (int)$_GET['year'] : date('Y');
$month = isset($_GET['month']) ? (int)$_GET['month'] : date('m');
$employee_id = isset($_GET['employee_id']) ? (int)$_GET['employee_id'] : 0;
$calculate_all = isset($_GET['calculate_all']) ? true : false;

$success_message = '';
$error_message = '';
$calculated_salaries = [];

// ==================== معالجة احتساب الرواتب ====================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $selected_employees = isset($_POST['employees']) ? $_POST['employees'] : [];
    $salary_month = $_POST['salary_month'] ?? date('Y-m-01');
    $calculate_type = $_POST['calculate_type'] ?? 'selected';
    
    if (empty($selected_employees) && $calculate_type == 'selected') {
        $error_message = 'الرجاء اختيار موظف واحد على الأقل';
    } else {
        try {
            $pdo->beginTransaction();
            
            $first_day = date('Y-m-01', strtotime($salary_month));
            $last_day = date('Y-m-t', strtotime($salary_month));
            
            // جلب الموظفين المختارين
            if ($calculate_type == 'all') {
                $employees_query = $pdo->prepare("
                    SELECT id, first_name, last_name, employee_number, employee_type, 
                           payment_type, base_salary, commission_rate, hourly_rate
                    FROM employees 
                    WHERE is_active = 1 AND employment_status = 'ACTIVE' AND deleted_at IS NULL
                    ORDER BY first_name
                ");
                $employees_query->execute();
            } else {
                $placeholders = implode(',', array_fill(0, count($selected_employees), '?'));
                $employees_query = $pdo->prepare("
                    SELECT id, first_name, last_name, employee_number, employee_type, 
                           payment_type, base_salary, commission_rate, hourly_rate
                    FROM employees 
                    WHERE id IN ({$placeholders}) 
                        AND is_active = 1 AND employment_status = 'ACTIVE' AND deleted_at IS NULL
                    ORDER BY first_name
                ");
                $employees_query->execute($selected_employees);
            }
            
            $employees = $employees_query->fetchAll(PDO::FETCH_ASSOC);
            $calculated_count = 0;
            
            foreach ($employees as $employee) {
                // التحقق من عدم وجود راتب مسبق لنفس الشهر
                $check_stmt = $pdo->prepare("
                    SELECT id FROM salary_payments 
                    WHERE employee_id = ? AND salary_month = ? AND deleted_at IS NULL
                ");
                $check_stmt->execute([$employee['id'], $last_day]);
                $existing = $check_stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($existing) {
                    continue; // تخطي إذا كان الراتب موجود بالفعل
                }
                
                // حساب الراتب
                $base_amount = 0;
                $commission_amount = 0;
                $bonus_amount = 0;
                $overtime_amount = 0;
                $deductions = 0;
                $total_hours = 0;
                $overtime_hours = 0;
                
                // حساب الراتب حسب نوع الدفع
                if ($employee['payment_type'] == 'HOURLY') {
                    // حساب ساعات العمل
                    $hours_stmt = $pdo->prepare("
                        SELECT 
                            COALESCE(SUM(total_hours), 0) as total_hours,
                            COALESCE(SUM(overtime_hours), 0) as overtime_hours
                        FROM attachments
                        WHERE employee_id = ? 
                            AND YEAR(work_date) = YEAR(?)
                            AND MONTH(work_date) = MONTH(?)
                            AND source_type = 'WORK_HOURS'
                    ");
                    $hours_stmt->execute([$employee['id'], $salary_month, $salary_month]);
                    $hours_data = $hours_stmt->fetch(PDO::FETCH_ASSOC);
                    
                    $total_hours = $hours_data['total_hours'] ?? 0;
                    $overtime_hours = $hours_data['overtime_hours'] ?? 0;
                    
                    $hourly_rate = $employee['hourly_rate'] ?? 10;
                    $base_amount = $total_hours * $hourly_rate;
                    $overtime_amount = $overtime_hours * $hourly_rate * 1.5;
                } else {
                    // راتب ثابت
                    $base_amount = $employee['base_salary'];
                }
                
                // حساب العمولة للأطباء
                if ($employee['employee_type'] == 'DOCTOR' && $employee['commission_rate'] > 0) {
                    $commission_stmt = $pdo->prepare("
                        SELECT 
                            COALESCE(SUM(commission_amount), 0) as total_commission,
                            COUNT(*) as procedures_count
                        FROM doctor_revenues
                        WHERE doctor_id = ? 
                            AND revenue_date BETWEEN ? AND ?
                            AND is_paid = 0
                    ");
                    $commission_stmt->execute([$employee['id'], $first_day, $last_day]);
                    $commission_data = $commission_stmt->fetch(PDO::FETCH_ASSOC);
                    $commission_amount = $commission_data['total_commission'] ?? 0;
                }
                
                // مكافأة (يمكن تعديلها حسب السياسة)
                $bonus_amount = 0;
                
                // خصومات (يمكن تعديلها حسب السياسة)
                $deductions = 0;
                
                // حساب صافي الراتب
                $net_salary = $base_amount + $commission_amount + $bonus_amount + $overtime_amount - $deductions;
                
                // إنشاء رقم فاتورة فريد
                $payment_number = 'SAL-' . date('Y', strtotime($salary_month)) . '-' . 
                    str_pad(date('m', strtotime($salary_month)), 2, '0', STR_PAD_LEFT) . '-' . 
                    str_pad($employee['id'], 4, '0', STR_PAD_LEFT);
                
                // إدراج الراتب
                $insert_stmt = $pdo->prepare("
                    INSERT INTO salary_payments (
                        payment_number, employee_id, salary_month,
                        base_salary, hourly_amount, total_hours,
                        commission_amount, bonus_amount, overtime_hours, overtime_amount,
                        deductions, net_salary, status,
                        created_by, created_at
                    ) VALUES (
                        ?, ?, ?,
                        ?, ?, ?,
                        ?, ?, ?, ?,
                        ?, ?, 'PENDING',
                        ?, NOW()
                    )
                ");
                
                $insert_stmt->execute([
                    $payment_number,
                    $employee['id'],
                    $last_day,
                    $base_amount,
                    $base_amount,
                    $total_hours,
                    $commission_amount,
                    $bonus_amount,
                    $overtime_hours,
                    $overtime_amount,
                    $deductions,
                    $net_salary,
                    $_SESSION['user_id']
                ]);
                
                $calculated_count++;
                $calculated_salaries[] = [
                    'name' => $employee['first_name'] . ' ' . $employee['last_name'],
                    'base' => $base_amount,
                    'commission' => $commission_amount,
                    'bonus' => $bonus_amount,
                    'overtime' => $overtime_amount,
                    'deductions' => $deductions,
                    'net' => $net_salary
                ];
            }
            
            $pdo->commit();
            
            if ($calculated_count > 0) {
                $success_message = "تم احتساب الرواتب بنجاح لـ {$calculated_count} موظف";
            } else {
                $error_message = "لا توجد رواتب جديدة للاحتساب (جميع الموظفين لديهم رواتب مسجلة مسبقاً)";
            }
            
        } catch (PDOException $e) {
            $pdo->rollBack();
            error_log("خطأ في احتساب الرواتب: " . $e->getMessage());
            $error_message = "حدث خطأ أثناء احتساب الرواتب: ";
        }
    }
}

// ==================== جلب قائمة الموظفين ====================
try {
    $employees_stmt = $pdo->prepare("
        SELECT 
            e.id,
            e.employee_number,
            e.first_name,
            e.last_name,
            e.employee_type,
            e.job_title_ar,
            e.payment_type,
            e.base_salary,
            e.commission_rate,
            e.hourly_rate,
            CASE 
                WHEN sp.id IS NOT NULL THEN 'موجود'
                ELSE 'غير محتسب'
            END as salary_status
        FROM employees e
        LEFT JOIN salary_payments sp ON e.id = sp.employee_id 
            AND YEAR(sp.salary_month) = ? 
            AND MONTH(sp.salary_month) = ?
            AND sp.deleted_at IS NULL
        WHERE e.is_active = 1 AND e.employment_status = 'ACTIVE' AND e.deleted_at IS NULL
        ORDER BY e.first_name
    ");
    $employees_stmt->execute([$year, $month]);
    $employees = $employees_stmt->fetchAll(PDO::FETCH_ASSOC);
    
} catch (PDOException $e) {
    error_log("خطأ في جلب قائمة الموظفين: " . $e->getMessage());
    $employees = [];
    $error_message = "حدث خطأ في تحميل البيانات: ";
}

$clinic_info = getClinicInfo($pdo);
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>احتساب الرواتب | <?php echo safeHtml($clinic_info['name_ar'] ?? 'ClinicFlow'); ?></title>
    
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.rtl.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@300;400;500;700&display=swap" rel="stylesheet">
    
<?php include '../../includes/header.php'; ?>

<div class="container-fluid py-4 px-3 px-md-4">
    
    <!-- عنوان الصفحة -->
    
    <!-- رسائل التنبيه -->
    <?php if ($success_message): ?>
        <div class="alert alert-success alert-dismissible fade show" role="alert">
            <i class="bi bi-check-circle-fill me-2"></i> <?php echo $success_message; ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>
    
    <?php if ($error_message): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2"></i> <?php echo $error_message; ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>
    
    <!-- نتائج الاحتساب -->
    <?php if (!empty($calculated_salaries)): ?>
    <div class="result-card">
        <h5 class="mb-3"><i class="bi bi-check-circle text-success me-2"></i> نتائج الاحتساب</h5>
        <div class="table-responsive">
            <table class="table table-bordered">
                <thead class="table-light">
                    <tr class="text-center">
                        <th>الموظف</th>
                        <th class="text-end">الراتب الأساسي</th>
                        <th class="text-end">العمولة</th>
                        <th class="text-end">المكافأة</th>
                        <th class="text-end">الساعات الإضافية</th>
                        <th class="text-end">الخصومات</th>
                        <th class="text-end">صافي الراتب</th>
                    </tr>
                </thead>
                <tbody>
                    <?php 
                    $total_net = 0;
                    foreach ($calculated_salaries as $salary): 
                        $total_net += $salary['net'];
                    ?>
                    <tr>
                        <td><?php echo safeHtml($salary['name']); ?></td>
                        <td class="text-end"><?php echo formatCurrencySalary($salary['base']); ?></td>
                        <td class="text-end text-warning"><?php echo formatCurrencySalary($salary['commission']); ?></td>
                        <td class="text-end text-success"><?php echo formatCurrencySalary($salary['bonus']); ?></td>
                        <td class="text-end"><?php echo formatCurrencySalary($salary['overtime']); ?></td>
                        <td class="text-end text-danger">- <?php echo formatCurrencySalary($salary['deductions']); ?></td>
                        <td class="text-end fw-bold"><?php echo formatCurrencySalary($salary['net']); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot class="table-light">
                    <tr class="fw-bold">
                        <td>الإجمالي</td>
                        <td class="text-end">-</td>
                        <td class="text-end">-</td>
                        <td class="text-end">-</td>
                        <td class="text-end">-</td>
                        <td class="text-end">-</td>
                        <td class="text-end"><?php echo formatCurrencySalary($total_net); ?></td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <div class="mt-3">
            <a href="salaries.php" class="btn btn-primary">
                <i class="bi bi-eye me-1"></i> عرض جميع الرواتب
            </a>
        </div>
    </div>
    <?php endif; ?>
    
    <!-- نموذج الاحتساب -->
    <div class="filter-card">
        <form method="POST" action="">
            <div class="row g-3 mb-4">
                <div class="col-md-4">
                    <label class="form-label fw-bold">شهر الراتب</label>
                    <select name="salary_month" class="form-select" required>
                        <?php for ($m = 1; $m <= 12; $m++): ?>
                            <option value="<?php echo date('Y-m-01', strtotime("{$year}-{$m}-01")); ?>" 
                                <?php echo ($month == $m) ? 'selected' : ''; ?>>
                                <?php echo getMonth($m) . ' ' . $year; ?>
                            </option>
                        <?php endfor; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-bold">نوع الاحتساب</label>
                    <select name="calculate_type" class="form-select" id="calculate_type" onchange="toggleEmployeeSelection()">
                        <option value="selected">موظفين محددين</option>
                        <option value="all">جميع الموظفين النشطين</option>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-bold">&nbsp;</label>
                    <button type="submit" class="btn btn-calculate btn-primary w-100">
                        <i class="bi bi-calculator me-2"></i> احتساب الرواتب
                    </button>
                </div>
            </div>
            
            <div id="employees_selection">
                <h6 class="mb-3"><i class="bi bi-people me-2"></i> اختيار الموظفين</h6>
                <?php if (empty($employees)): ?>
                    <div class="alert alert-warning">
                        <i class="bi bi-exclamation-triangle me-2"></i>
                        لا يوجد موظفون نشطون للاحتساب
                    </div>
                <?php else: ?>
                <div class="row">
                    <?php foreach ($employees as $employee): ?>
                    <div class="col-md-6 col-lg-4">
                        <div class="employee-checkbox">
                            <div class="form-check">
                                <input class="form-check-input employee-check" type="checkbox" 
                                       name="employees[]" value="<?php echo $employee['id']; ?>" 
                                       id="emp_<?php echo $employee['id']; ?>"
                                       <?php echo ($employee['salary_status'] == 'موجود') ? 'disabled' : ''; ?>>
                                <label class="form-check-label" for="emp_<?php echo $employee['id']; ?>">
                                    <strong><?php echo safeHtml($employee['first_name'] . ' ' . $employee['last_name']); ?></strong>
                                    <br>
                                    <small class="text-muted">
                                        <?php echo formatCurrencySalary($employee['base_salary']); ?>
                                        <?php echo $employee['hourly_rate']; ?> USD/ساعة | 
                                        رقم: <?php echo $employee['employee_number']; ?>
                                        <?php if ($employee['salary_status'] == 'موجود'): ?>
                                            <span class="system-badge disabled ms-2">تم احتساب مسبقاً</span>
                                        <?php endif; ?>
                                    </small>
                                </label>
                            </div>
                            <div class="row mt-2 small text-muted">
                                <div class="col-6">
                                    <i class="bi bi-cash"></i> <?php echo formatCurrencySalary($employee['base_salary']); ?>
                                </div>
                                <?php if ($employee['commission_rate'] > 0): ?>
                                <div class="col-6">
                                    <i class="bi bi-percent"></i> عمولة <?php echo $employee['commission_rate']; ?>%
                                </div>
                                <?php endif; ?>
                                <?php if ($employee['hourly_rate'] > 0): ?>
                                <div class="col-6">
                                    <i class="bi bi-clock"></i> <?php echo $employee['hourly_rate']; ?> USD/ساعة
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
                
                <div class="mt-3">
                    <button type="button" class="btn btn-sm btn-light" onclick="selectAll()">
                        <i class="bi bi-check-all"></i> تحديد الكل
                    </button>
                    <button type="button" class="btn btn-sm btn-light" onclick="deselectAll()">
                        <i class="bi bi-x-circle"></i> إلغاء التحديد
                    </button>
                    <span class="ms-3 text-muted small">
                        <i class="bi bi-info-circle"></i> 
                        الموظفون الذين تم احتساب رواتبهم مسبقاً غير قابلين للاختيار
                    </span>
                </div>
            </div>
        </form>
    </div>
    
    <!-- معلومات إضافية -->
    <div class="alert alert-info">
        <i class="bi bi-info-circle-fill me-2"></i>
        <strong>ملاحظات هامة:</strong>
        <ul class="mb-0 mt-2">
            <li>يتم احتساب الرواتب بناءً على نظام الدفع لكل موظف (راتب ثابت / بالساعة).</li>
            <li>للأطباء: يتم احتساب العمولة تلقائياً من إيرادات الشهر غير المدفوعة.</li>
            <li>للموظفين بالساعة: يتم احتساب الراتب بناءً على ساعات العمل المسجلة في جدول ساعات العمل.</li>
            <li>الرواتب المحتسبة تظهر بحالة "قيد الانتظار" حتى تتم الموافقة عليها وصرفها.</li>
        </ul>
    </div>
    
</div>

<script>
function toggleEmployeeSelection() {
    var calculateType = document.getElementById('calculate_type').value;
    var employeesDiv = document.getElementById('employees_selection');
    
    if (calculateType == 'all') {
        employeesDiv.style.display = 'none';
    } else {
        employeesDiv.style.display = 'block';
    }
}

function selectAll() {
    var checkboxes = document.querySelectorAll('.employee-check:not(:disabled)');
    checkboxes.forEach(function(checkbox) {
        checkbox.checked = true;
    });
}

function deselectAll() {
    var checkboxes = document.querySelectorAll('.employee-check');
    checkboxes.forEach(function(checkbox) {
        checkbox.checked = false;
    });
}

// تهيئة الحالة الأولية
toggleEmployeeSelection();
</script>



<?php include '../../includes/footer.php'; ?>
</body>
</html>