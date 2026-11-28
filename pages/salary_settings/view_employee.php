<?php
/**
 * صفحة عرض تفاصيل الراتب - ClinicFlow System
 * الإصدار: 1.0.0
 * آخر تحديث: 2026-03-26
 */

require_once '../../config/config.php';

// التحقق من صلاحية العرض
checkPermission('salaries', 'allow_view');

$salary_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($salary_id <= 0) {
    $_SESSION['error'] = 'رقم الراتب غير صحيح';
    header('Location: salaries.php');
    exit;
}

// ==================== دوال مساعدة ====================


function formatNumber($number) {
    return number_format((float)$number, 0, '.', ',');
}

function formatDateArSalary($date) {
    if (empty($date) || $date === '0000-00-00') return '-';
    $arabicMonths = ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 
                     'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'];
    $timestamp = strtotime($date);
    if (!$timestamp) return '-';
    $day = date('j', $timestamp);
    $month = $arabicMonths[date('n', $timestamp) - 1];
    $year = date('Y', $timestamp);
    return $day . ' ' . $month . ' ' . $year;
}

function getMonthName($month) {
    $months = [
        1 => 'يناير', 2 => 'فبراير', 3 => 'مارس', 4 => 'أبريل',
        5 => 'مايو', 6 => 'يونيو', 7 => 'يوليو', 8 => 'أغسطس',
        9 => 'سبتمبر', 10 => 'أكتوبر', 11 => 'نوفمبر', 12 => 'ديسمبر'
    ];
    return $months[(int)$month] ?? '';
}

function getPaymentTypeText($type) {
    $texts = [
        'FIXED' => 'راتب ثابت',
        'HOURLY' => 'بالساعة',
        'PERCENTAGE' => 'نسبة مئوية',
        'FIXED_PERCENTAGE' => 'ثابت + نسبة',
        'PERFORMANCE' => 'على أساس الأداء'
    ];
    return $texts[$type] ?? $type;
}

function getSalaryStatusBadgeClass($status) {
    $classes = [
        'PENDING' => 'bg-warning',
        'APPROVED' => 'bg-info',
        'PAID' => 'bg-success',
        'CANCELLED' => 'bg-secondary'
    ];
    return $classes[$status] ?? 'bg-light';
}

function getSalaryStatusText($status) {
    $texts = [
        'PENDING' => 'قيد الانتظار',
        'APPROVED' => 'تمت الموافقة',
        'PAID' => 'تم الدفع',
        'CANCELLED' => 'ملغي'
    ];
    return $texts[$status] ?? $status;
}

function safeGet($array, $key, $default = 0) {
    return isset($array[$key]) ? $array[$key] : $default;
}

// ==================== جلب بيانات الراتب ====================
try {
    $stmt = $pdo->prepare("
        SELECT 
            sp.*,
            e.id as employee_id,
            e.employee_number,
            e.first_name,
            e.father_name,
            e.last_name,
            e.employee_type,
            e.job_title_ar,
            e.payment_type,
            e.base_salary as employee_base_salary,
            e.commission_rate,
            e.hourly_rate,
            e.hire_date,
            d.department_name as department_name,
            u.username as created_by_name,
            ap.username as approved_by_name,
            pay.payment_number as payment_number,
            pay.payment_date as payment_date,
            pay.payment_method as payment_method,
            pay.amount as paid_amount
        FROM salary_payments sp
        INNER JOIN employees e ON sp.employee_id = e.id
        LEFT JOIN departments d ON e.department_id = d.id
        LEFT JOIN users u ON sp.created_by = u.id
        LEFT JOIN users ap ON sp.approved_by = ap.id
        LEFT JOIN payments pay ON pay.source_type = 'EMPLOYEE' 
            AND pay.source_id = sp.employee_id 
            AND pay.invoice_number = sp.payment_number
        WHERE sp.id = ? AND sp.deleted_at IS NULL
    ");
    $stmt->execute([$salary_id]);
    $salary = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$salary) {
        $_SESSION['error'] = 'الراتب غير موجود';
        header('Location: salaries.php');
        exit;
    }
    
    // جلب تفاصيل العمولات إذا كان الموظف طبيباً
    $commissions = [];
    if ($salary['employee_type'] == 'DOCTOR' && safeGet($salary, 'commission_amount', 0) > 0) {
        $comm_stmt = $pdo->prepare("
            SELECT 
                dr.*,
                p.first_name as patient_first_name,
                p.last_name as patient_last_name,
                p.patient_number
            FROM doctor_revenues dr
            INNER JOIN patients p ON dr.patient_id = p.id
            WHERE dr.doctor_id = ? 
                AND YEAR(dr.revenue_date) = YEAR(?)
                AND MONTH(dr.revenue_date) = MONTH(?)
                AND dr.is_paid = 0
            ORDER BY dr.revenue_date DESC
        ");
        $comm_stmt->execute([$salary['employee_id'], $salary['salary_month'], $salary['salary_month']]);
        $commissions = $comm_stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    // جلب ساعات العمل للموظفين بالساعة
    $work_hours = [];
    if ($salary['payment_type'] == 'HOURLY') {
        $hours_stmt = $pdo->prepare("
            SELECT 
                work_date,
                check_in,
                check_out,
                total_hours,
                overtime_hours,
                status
            FROM attachments
            WHERE employee_id = ? 
                AND YEAR(work_date) = YEAR(?)
                AND MONTH(work_date) = MONTH(?)
                AND source_type = 'WORK_HOURS'
            ORDER BY work_date
        ");
        $hours_stmt->execute([$salary['employee_id'], $salary['salary_month'], $salary['salary_month']]);
        $work_hours = $hours_stmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
} catch (PDOException $e) {
    error_log("خطأ في جلب بيانات الراتب: " . $e->getMessage());
    $_SESSION['error'] = 'حدث خطأ في تحميل البيانات';
    header('Location: salaries.php');
    exit;
}

$clinic_info = getClinicInfo($pdo);
$salary_month_name = getMonthName(date('m', strtotime($salary['salary_month']))) . ' ' . date('Y', strtotime($salary['salary_month']));
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>عرض تفاصيل الراتب | <?php echo safeHtml($clinic_info['name_ar'] ?? 'ClinicFlow'); ?></title>
    
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.rtl.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@300;400;500;700&display=swap" rel="stylesheet">
    
    <style>
        .salary-card {
            background: white;
            border-radius: 20px;
            box-shadow: 0 20px 60px rgba(0,0,0,0.1);
            overflow: hidden;
            margin-bottom: 2rem;
        }
        
        .salary-header {
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            padding: 1.5rem;
            color: white;
        }
        
        .info-section {
            background: #f8f9fa;
            border-radius: 12px;
            padding: 1rem;
            margin-bottom: 1rem;
        }
        
        .amount-box {
            background: white;
            border-radius: 12px;
            padding: 1rem;
            text-align: center;
            box-shadow: 0 2px 4px rgba(0,0,0,0.05);
        }
        
        .amount-label {
            font-size: 0.85rem;
            color: #6c757d;
        }
        
        .amount-value {
            font-size: 1.5rem;
            font-weight: bold;
        }
        
        .commission-row {
            background: #fff3cd;
            border-right: 4px solid #ffc107;
            padding: 0.75rem;
            margin-bottom: 0.5rem;
            border-radius: 8px;
        }
        
        .work-hour-row {
            background: #e9ecef;
            padding: 0.5rem;
            margin-bottom: 0.25rem;
            border-radius: 6px;
            font-size: 0.85rem;
        }
        
        .badge-custom {
            padding: 0.5rem 1rem;
            font-size: 0.85rem;
        }
        
        .signature-box {
            border-top: 1px dashed #dee2e6;
            margin-top: 2rem;
            padding-top: 1rem;
        }
        
        @media print {
            body {
                background: white;
                padding: 0;
                margin: 0;
            }
            .no-print {
                display: none;
            }
            .salary-card {
                box-shadow: none;
                margin: 0;
                border-radius: 0;
            }
            .salary-header {
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
        }
    </style>
</head>
<body>

<?php include '../../includes/header.php'; ?>

<div class="container-fluid py-4 px-3 px-md-4">
    
    <!-- أزرار الإجراءات -->
    <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3 no-print">
        <div>
            <h4 class="mb-1"><i class="bi bi-receipt me-2"></i> تفاصيل الراتب</h4>
            <p class="text-muted mb-0">رقم السداد: <?php echo safeHtml($salary['payment_number']); ?></p>
        </div>
        <div class="d-flex gap-2">
            <button onclick="window.print()" class="btn btn-outline-secondary">
                <i class="bi bi-printer me-1"></i> طباعة
            </button>
            <a href="salaries.php" class="btn btn-secondary">
                <i class="bi bi-arrow-right me-1"></i> العودة للقائمة
            </a>
        </div>
    </div>
    
    <div class="salary-card">
        <div class="salary-header">
            <div class="row align-items-center">
                <div class="col-md-8">
                    <h3 class="mb-1">إشعار راتب</h3>
                    <p class="mb-0 opacity-75">
                        <?php echo safeHtml($salary['first_name'] . ' ' . $salary['last_name']); ?> | 
                        <?php echo $salary_month_name; ?>
                    </p>
                </div>
                <div class="col-md-4 text-md-start">
                    <span class="badge-custom badge <?php echo getSalaryStatusBadgeClass($salary['status']); ?> text-white">
                        <?php echo getSalaryStatusText($salary['status']); ?>
                    </span>
                </div>
            </div>
        </div>
        
        <div class="p-4">
            <!-- معلومات الموظف -->
            <div class="row mb-4">
                <div class="col-md-6">
                    <div class="info-section">
                        <h6 class="mb-3"><i class="bi bi-person me-2"></i> بيانات الموظف</h6>
                        <div class="row">
                            <div class="col-6 mb-2">
                                <small class="text-muted d-block">الاسم</small>
                                <strong><?php echo safeHtml($salary['first_name'] . ' ' . $salary['father_name'] . ' ' . $salary['last_name']); ?></strong>
                            </div>
                            <div class="col-6 mb-2">
                                <small class="text-muted d-block">الرقم الوظيفي</small>
                                <strong><?php echo safeHtml($salary['employee_number']); ?></strong>
                            </div>
                            <div class="col-6 mb-2">
                                <small class="text-muted d-block">نوع الموظف</small>
                                <strong><?php echo getEmployeeTypeText($salary['employee_type']); ?></strong>
                            </div>
                            <div class="col-6 mb-2">
                                <small class="text-muted d-block">المسمى الوظيفي</small>
                                <strong><?php echo safeHtml($salary['job_title_ar']); ?></strong>
                            </div>
                            <div class="col-6 mb-2">
                                <small class="text-muted d-block">القسم</small>
                                <strong><?php echo safeHtml($salary['department_name'] ?: '-'); ?></strong>
                            </div>
                            <div class="col-6 mb-2">
                                <small class="text-muted d-block">تاريخ التعيين</small>
                                <strong><?php echo formatDateArSalary($salary['hire_date']); ?></strong>
                            </div>
                            <div class="col-12">
                                <small class="text-muted d-block">نظام الراتب</small>
                                <strong><?php echo getPaymentTypeText($salary['payment_type']); ?></strong>
                                <?php if ($salary['payment_type'] == 'HOURLY'): ?>
                                    <br><small class="text-muted">(<?php echo $salary['hourly_rate']; ?> USD/ساعة)</small>
                                <?php endif; ?>
                                <?php if ($salary['commission_rate'] > 0): ?>
                                    <br><small class="text-muted">(نسبة العمولة: <?php echo $salary['commission_rate']; ?>%)</small>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
                
                <div class="col-md-6">
                    <div class="info-section">
                        <h6 class="mb-3"><i class="bi bi-calendar me-2"></i> معلومات الراتب</h6>
                        <div class="row">
                            <div class="col-6 mb-2">
                                <small class="text-muted d-block">شهر الراتب</small>
                                <strong><?php echo $salary_month_name; ?></strong>
                            </div>
                            <div class="col-6 mb-2">
                                <small class="text-muted d-block">تاريخ الإنشاء</small>
                                <strong><?php echo formatDateArSalary($salary['created_at']); ?></strong>
                            </div>
                            <div class="col-6 mb-2">
                                <small class="text-muted d-block">تمت الإضافة بواسطة</small>
                                <strong><?php echo safeHtml($salary['created_by_name'] ?: '-'); ?></strong>
                            </div>
                            <div class="col-6 mb-2">
                                <small class="text-muted d-block">تاريخ الموافقة</small>
                                <strong><?php echo $salary['approved_at'] ? formatDateArSalary($salary['approved_at']) : '-'; ?></strong>
                            </div>
                            <div class="col-6 mb-2">
                                <small class="text-muted d-block">وافق عليها</small>
                                <strong><?php echo safeHtml($salary['approved_by_name'] ?: '-'); ?></strong>
                            </div>
                            <div class="col-6 mb-2">
                                <small class="text-muted d-block">تاريخ الدفع</small>
                                <strong><?php echo $salary['payment_date'] ? formatDateArSalary($salary['payment_date']) : '-'; ?></strong>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            
            <!-- تفاصيل الراتب -->
            <div class="row g-3 mb-4">
                <div class="col-md-3">
                    <div class="amount-box">
                        <div class="amount-label">الراتب الأساسي</div>
                        <div class="amount-value text-primary"><?php echo formatCurrency(safeGet($salary, 'base_salary', 0)); ?></div>
                        <?php if ($salary['total_hours'] > 0): ?>
                            <small class="text-muted">(<?php echo $salary['total_hours']; ?> ساعة)</small>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="amount-box">
                        <div class="amount-label">العمولة</div>
                        <div class="amount-value text-warning"><?php echo formatCurrency(safeGet($salary, 'commission_amount', 0)); ?></div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="amount-box">
                        <div class="amount-label">المكافأة</div>
                        <div class="amount-value text-success"><?php echo formatCurrency(safeGet($salary, 'bonus_amount', 0)); ?></div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="amount-box">
                        <div class="amount-label">الساعات الإضافية</div>
                        <div class="amount-value"><?php echo formatCurrency(safeGet($salary, 'overtime_amount', 0)); ?></div>
                        <?php if (safeGet($salary, 'overtime_hours', 0) > 0): ?>
                            <small class="text-muted">(<?php echo $salary['overtime_hours']; ?> ساعة)</small>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            
            <div class="row g-3 mb-4">
                <div class="col-md-4">
                    <div class="amount-box">
                        <div class="amount-label">الخصومات</div>
                        <div class="amount-value text-danger">- <?php echo formatCurrency(safeGet($salary, 'deductions', 0)); ?></div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="amount-box bg-primary text-white">
                        <div class="amount-label text-white-50">صافي الراتب</div>
                        <div class="amount-value"><?php echo formatCurrency(safeGet($salary, 'net_salary', 0)); ?></div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="amount-box">
                        <div class="amount-label">المبلغ المدفوع</div>
                        <div class="amount-value <?php echo safeGet($salary, 'paid_amount', 0) > 0 ? 'text-success' : 'text-muted'; ?>">
                            <?php echo formatCurrency(safeGet($salary, 'paid_amount', 0)); ?>
                        </div>
                        <?php if (safeGet($salary, 'paid_amount', 0) > 0): ?>
                            <small class="text-muted">طريقة الدفع: <?php echo $salary['payment_method'] == 'BANK_TRANSFER' ? 'تحويل بنكي' : 'نقدي'; ?></small>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            
            <!-- تفاصيل العمولات (للأطباء) -->
            <?php if (!empty($commissions)): ?>
            <div class="mb-4">
                <h6 class="mb-3"><i class="bi bi-percent me-2 text-warning"></i> تفاصيل العمولات</h6>
                <div class="table-responsive">
                    <table class="table table-bordered">
                        <thead class="table-light">
                            <tr>
                                <th>التاريخ</th>
                                <th>المريض</th>
                                <th>رقم الملف</th>
                                <th class="text-end">إجمالي الإيرادات</th>
                                <th class="text-end">المبلغ المحصل</th>
                                <th class="text-end">قيمة العمولة</th>
                            </thead>
                        <tbody>
                            <?php foreach ($commissions as $comm): ?>
                             <tr>
                                <td><?php echo formatDateArSalary($comm['revenue_date']); ?></td>
                                <td><?php echo safeHtml($comm['patient_first_name'] . ' ' . $comm['patient_last_name']); ?></td>
                                <td><?php echo safeHtml($comm['patient_number']); ?></td>
                                <td class="text-end"><?php echo formatCurrency($comm['total_amount']); ?></td>
                                <td class="text-end text-success"><?php echo formatCurrency($comm['collected_amount']); ?></td>
                                <td class="text-end text-warning"><?php echo formatCurrency($comm['commission_amount']); ?></td>
                             </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot class="table-light">
                             <tr class="fw-bold">
                                <td colspan="5" class="text-start">إجمالي العمولات</td>
                                <td class="text-end"><?php echo formatCurrency(safeGet($salary, 'commission_amount', 0)); ?></td>
                             </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
            <?php endif; ?>
            
            <!-- ساعات العمل (للموظفين بالساعة) -->
            <?php if (!empty($work_hours)): ?>
            <div class="mb-4">
                <h6 class="mb-3"><i class="bi bi-clock me-2 text-info"></i> ساعات العمل</h6>
                <div class="table-responsive">
                    <table class="table table-bordered table-sm">
                        <thead class="table-light">
                             <tr>
                                <th>التاريخ</th>
                                <th>وقت الحضور</th>
                                <th>وقت الانصراف</th>
                                <th class="text-end">عدد الساعات</th>
                                <th class="text-end">ساعات إضافية</th>
                                <th>الحالة</th>
                             </tr>
                        </thead>
                        <tbody>
                            <?php 
                            $total_hours = 0;
                            $total_overtime = 0;
                            foreach ($work_hours as $hour): 
                                $total_hours += $hour['total_hours'];
                                $total_overtime += $hour['overtime_hours'];
                            ?>
                             <tr>
                                <td><?php echo formatDateArSalary($hour['work_date']); ?></td>
                                <td><?php echo date('H:i', strtotime($hour['check_in'])); ?></td>
                                <td><?php echo date('H:i', strtotime($hour['check_out'])); ?></td>
                                <td class="text-end"><?php echo number_format($hour['total_hours'], 2); ?></td>
                                <td class="text-end"><?php echo number_format($hour['overtime_hours'], 2); ?></td>
                                <td>
                                    <?php
                                    $status_text = [
                                        'PRESENT' => 'حاضر',
                                        'ABSENT' => 'غائب',
                                        'LATE' => 'متأخر',
                                        'HALF_DAY' => 'نصف يوم',
                                        'VACATION' => 'إجازة',
                                        'SICK_LEAVE' => 'إجازة مرضية'
                                    ];
                                    echo $status_text[$hour['status']] ?? $hour['status'];
                                    ?>
                                </td>
                             </tr>
                            <?php endforeach; ?>
                        </tbody>
                        <tfoot class="table-light">
                             <tr class="fw-bold">
                                <td colspan="3" class="text-start">الإجمالي</td>
                                <td class="text-end"><?php echo number_format($total_hours, 2); ?></td>
                                <td class="text-end"><?php echo number_format($total_overtime, 2); ?></td>
                                <td></td>
                             </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
            <?php endif; ?>
            
            <!-- الملاحظات -->
            <?php if (!empty($salary['notes'])): ?>
            <div class="info-section">
                <h6 class="mb-2"><i class="bi bi-pencil-square me-2"></i> ملاحظات</h6>
                <p class="mb-0"><?php echo nl2br(safeHtml($salary['notes'])); ?></p>
            </div>
            <?php endif; ?>
            
            <!-- التوقيعات -->
            <div class="signature-box">
                <div class="row">
                    <div class="col-6 text-center">
                        <div class="mb-2">_________________</div>
                        <small class="text-muted">توقيع الموظف</small>
                    </div>
                    <div class="col-6 text-center">
                        <div class="mb-2">_________________</div>
                        <small class="text-muted">توقيع المحاسب / المدير</small>
                    </div>
                </div>
                <div class="text-center mt-3">
                    <small class="text-muted">تم إصدار هذا الإشعار بواسطة نظام ClinicFlow - <?php echo date('Y-m-d'); ?></small>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script>
// تحسين الطباعة
window.onbeforeprint = function() {
    document.querySelectorAll('.no-print').forEach(el => el.style.display = 'none');
};

window.onafterprint = function() {
    document.querySelectorAll('.no-print').forEach(el => el.style.display = '');
};
</script>

<?php include '../../includes/footer.php'; ?>
</body>
</html>