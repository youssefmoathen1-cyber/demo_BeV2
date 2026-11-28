<?php
// pages/invoices/edit_invoice.php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

// التحقق من الصلاحية
if (!hasPermission('invoices', 'allow_edit')) {
    showMessage('danger', 'ليس لديك صلاحية لتعديل الفواتير');
    header('Location: invoices.php');
    exit;
}

$invoice_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($invoice_id <= 0) {
    showMessage('danger', 'معرف الفاتورة غير صالح');
    header('Location: invoices.php');
    exit;
}

// جلب بيانات الفاتورة
$invoice = null;
$items = [];

try {
    // جلب الفاتورة
    $stmt = $pdo->prepare("SELECT * FROM invoices WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$invoice_id]);
    $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$invoice) {
        showMessage('danger', 'الفاتورة غير موجودة');
        header('Location: invoices.php');
        exit;
    }
    
    // جلب المواد المستهلكة في الفاتورة (للتعديل)
    $invoiceMaterials = [];
    try {
        $matStmt = $pdo->prepare("SELECT * FROM material_sales WHERE invoice_id = ? ORDER BY id");
        $matStmt->execute([$invoice_id]);
        $invoiceMaterials = $matStmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error fetching invoice materials: " . $e->getMessage());
    }
    
    // التحقق من إمكانية التعديل (Admin مسموح له تعديل الفاتورة المسددة بالكامل)
    if ($invoice['status'] == 'PAID' && !isAdminUser()) {
        showMessage('warning', 'لا يمكن تعديل فاتورة مدفوعة بالكامل');
        header('Location: view_invoice.php?id=' . $invoice_id);
        exit;
    }
    
    if ($invoice['status'] == 'CANCELLED') {
        showMessage('warning', 'لا يمكن تعديل فاتورة ملغاة');
        header('Location: view_invoice.php?id=' . $invoice_id);
        exit;
    }
    
    if (!empty($invoice['is_locked'])) {
        showMessage('warning', 'لا يمكن تعديل فاتورة تمت طباعتها');
        header('Location: view_invoice.php?id=' . $invoice_id);
        exit;
    }
    
    // جلب عناصر الفاتورة
    $stmt = $pdo->prepare("
        SELECT ii.*, s.service_name, s.service_name_ar, s.price as service_price
        FROM invoice_items ii
        LEFT JOIN services s ON ii.service_id = s.id AND s.deleted_at IS NULL
        WHERE ii.invoice_id = ? AND ii.deleted_at IS NULL
        ORDER BY ii.id
    ");
    $stmt->execute([$invoice_id]);
    $items = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // تأكيد وجود عناصر
    if (empty($items)) {
        error_log("No items found for invoice ID: " . $invoice_id);
    }
    
    // تحديد الطبيب والعيادة (القسم) للزيارة المرتبطة بالفاتورة لتصفية الإجراءات المعروضة
    $visitDoctorId = null;
    $visitDeptId = null;
    if (!empty($invoice['visit_id'])) {
        $vStmt = $pdo->prepare("SELECT doctor_id, department_id FROM patient_visits WHERE id = ? AND deleted_at IS NULL");
        $vStmt->execute([$invoice['visit_id']]);
        $visitRow = $vStmt->fetch(PDO::FETCH_ASSOC);
        if ($visitRow) {
            $visitDoctorId = $visitRow['doctor_id'];
            $visitDeptId = $visitRow['department_id'];
        }
    }

    // أقسام الأسنان: إظهار حقل السن لبنود الفاتورة إذا كانت زيارة الفاتورة من قسم سني
    $showTeethButton = isDentalDepartment($visitDeptId ?? null);
    $allTeeth = $showTeethButton ? getAllTeethForVisit() : [];
    // الطبيب المعالج: يُفضّل طبيب الزيارة، وإلا طبيب الفاتورة
    $filterDoctorId = !empty($visitDoctorId) ? $visitDoctorId : ($invoice['doctor_id'] ?? null);

    // أقسام/عيادات الطبيب المعالج (عبر employee_departments)
    $doctorDeptIds = [];
    if (!empty($filterDoctorId)) {
        $dStmt = $pdo->prepare("SELECT department_id FROM employee_departments WHERE employee_id = ? AND is_active = 1");
        $dStmt->execute([$filterDoctorId]);
        $doctorDeptIds = array_column($dStmt->fetchAll(PDO::FETCH_ASSOC), 'department_id');
    }

    // الإجراءات المحددة حالياً تُبقى متاحة حتى لو خارج نطاق التصفية (لتفادي كسر التعديل)
    $selectedServiceIds = [];
    foreach ($items as $it) {
        if (!empty($it['service_id'])) {
            $selectedServiceIds[] = (int)$it['service_id'];
        }
    }

    $hasDeptFilter = !empty($doctorDeptIds) || !empty($visitDeptId);

    // نص توضيحي للمستخدم عن نطاق التصفية
    $servicesFilterText = '';
    if ($hasDeptFilter) {
        $parts = [];
        if (!empty($filterDoctorId)) {
            $dn = $pdo->prepare("SELECT CONCAT(first_name,' ',last_name) FROM employees WHERE id = ?");
            $dn->execute([$filterDoctorId]);
            $docName = $dn->fetchColumn();
            if ($docName) $parts[] = 'الطبيب: ' . $docName;
        }
        if (!empty($visitDeptId)) {
            $dn = $pdo->prepare("SELECT department_name FROM departments WHERE id = ? AND deleted_at IS NULL");
            $dn->execute([$visitDeptId]);
            $visitDeptName = $dn->fetchColumn();
            if ($visitDeptName) $parts[] = 'العيادة: ' . $visitDeptName;
        }
        if (!empty($parts)) {
            $servicesFilterText = 'يتم عرض إجراءات ' . implode(' / ', $parts) . ' فقط';
        }
    }
    
} catch (PDOException $e) {
    error_log("Error fetching invoice: " . $e->getMessage());
    showMessage('danger', 'حدث خطأ في جلب بيانات الفاتورة و بياناتها المرتبطة: ' . $e->getMessage());
    header('Location: invoices.php');
    exit;
}

// جلب المرضى
$patients = [];
try {
    $stmt = $pdo->prepare("
        SELECT id, first_name, father_name, last_name, patient_number 
        FROM patients 
        WHERE status = 'ACTIVE' AND deleted_at IS NULL 
        ORDER BY first_name
    ");
    $stmt->execute();
    $patients = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching patients: " . $e->getMessage());
}

// جلب الخدمات المصفاة حسب الطبيب المعالج في الزيارة أو عيادة الزيارة
$services = [];
try {
    $svcWhere = "s.is_active = 1 AND s.deleted_at IS NULL";
    $svcParams = [];

    if ($hasDeptFilter) {
        $deptParts = [];
        if (!empty($doctorDeptIds)) {
            $ph = implode(',', array_fill(0, count($doctorDeptIds), '?'));
            $deptParts[] = "s.department_id IN ($ph)";
            $svcParams = array_merge($svcParams, $doctorDeptIds);
        }
        if (!empty($visitDeptId)) {
            $deptParts[] = "s.department_id = ?";
            $svcParams[] = $visitDeptId;
        }
        $clause = "(" . implode(' OR ', $deptParts) . ")";
        // إبقاء الإجراءات المحددة حالياً متاحة حتى لو خارج نطاق التصفية
        if (!empty($selectedServiceIds)) {
            $ph = implode(',', array_fill(0, count($selectedServiceIds), '?'));
            $clause .= " OR s.id IN ($ph)";
            $svcParams = array_merge($svcParams, $selectedServiceIds);
        }
        $svcWhere .= " AND ($clause)";
    }

    $stmt = $pdo->prepare("
        SELECT s.*, d.department_name 
        FROM services s 
        LEFT JOIN departments d ON s.department_id = d.id AND d.deleted_at IS NULL
        WHERE $svcWhere
        ORDER BY d.department_name, s.service_name_ar
    ");
    $stmt->execute($svcParams);
    $services = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // للتأكد من وجود خدمات
    if (empty($services)) {
        error_log("No services found for invoice ID: " . $invoice_id . " (filter doctor=" . ($filterDoctorId ?? 'null') . ", dept=" . ($visitDeptId ?? 'null') . ")");
    }
    
} catch (PDOException $e) {
    error_log("Error fetching services: " . $e->getMessage());
}

// جلب إعدادات النظام
$tax_rate = getSystemSetting('tax_rate', 'financial', 0);
$default_currency = getSystemSetting('default_currency', 'financial', 'USD');
$currency_symbol = getSystemSetting('currency_symbol', 'financial', '$');

// جلب الموظفين المؤهلين كأطباء معالجين (طبيب/فني/ممرض)
$treatingEmployees = [];
$employeeTypeAr = [
    'DOCTOR' => 'طبيب',
    'TECHNICIAN' => 'فني',
    'NURSE' => 'ممرض'
];
try {
    $stmt = $pdo->prepare("
        SELECT id, first_name, father_name, last_name, employee_number, employee_type
        FROM employees
        WHERE UPPER(employee_type) IN ('DOCTOR','TECHNICIAN','NURSE')
          AND employment_status = 'ACTIVE'
          AND deleted_at IS NULL
        ORDER BY first_name
    ");
    $stmt->execute();
    $treatingEmployees = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching treating employees: " . $e->getMessage());
}

// نص حالة الفاتورة
$status_text = [
    'DRAFT' => 'مسودة',
    'ISSUED' => 'صادرة',
    'PARTIAL' => 'مدفوعة جزئياً',
    'PAID' => 'مدفوعة',
    'CANCELLED' => 'ملغاة'
];

include '../../includes/header.php';
?>

<div class="container-fluid">
    <div class="page-header">
        <div class="row align-items-center">
            <div class="col">
                <h2 class="mb-0">
                    <i class="fas fa-edit me-2"></i> تعديل الفاتورة
                </h2>
                <nav aria-label="breadcrumb">
                    <ol class="breadcrumb mb-0 mt-2">
                        <li class="breadcrumb-item"><a href="../dashboard/dashboard.php">الرئيسية</a></li>
                        <li class="breadcrumb-item"><a href="invoices.php">الفواتير</a></li>
                        <li class="breadcrumb-item"><a href="view_invoice.php?id=<?php echo $invoice_id; ?>"><?php echo htmlspecialchars($invoice['invoice_number']); ?></a></li>
                        <li class="breadcrumb-item active">تعديل</li>
                    </ol>
                </nav>
            </div>
        </div>
    </div>
    
    <div class="alert alert-info">
        <i class="fas fa-info-circle me-2"></i>
        ملاحظة: الفاتورة في حالة "<?php echo $status_text[$invoice['status']] ?? $invoice['status']; ?>". يمكن تعديل البيانات مع الحفاظ على سجل المدفوعات السابقة.
    </div>
    
    <div class="row">
        <div class="col-lg-8">
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0"><i class="fas fa-edit me-2"></i> تعديل الفاتورة</h5>
                </div>
                <div class="card-body">
                    <form id="invoiceForm" method="POST" action="update_invoice.php">
                        <input type="hidden" name="invoice_id" value="<?php echo $invoice_id; ?>">
                        <input type="hidden" name="csrf_token" value="<?php echo generateCSRFToken(); ?>">
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label required">المريض</label>
                                <select name="patient_id" class="form-select select2" required>
                                    <option value="">اختر المريض</option>
                                    <?php foreach ($patients as $patient): ?>
                                    <option value="<?php echo $patient['id']; ?>" <?php echo $invoice['patient_id'] == $patient['id'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($patient['first_name'] . ' ' . $patient['last_name'] . ' (' . $patient['patient_number'] . ')'); ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">الطبيب المعالج</label>
                                <select name="doctor_id" class="form-select select2">
                                    <option value="">بدون</option>
                                    <?php foreach ($treatingEmployees as $emp): ?>
                                    <option value="<?php echo $emp['id']; ?>" <?php echo (!empty($invoice['doctor_id']) && $invoice['doctor_id'] == $emp['id']) ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($emp['first_name'] . ' ' . $emp['last_name'] . ' - ' . ($employeeTypeAr[$emp['employee_type']] ?? $emp['employee_type']) . ' (' . $emp['employee_number'] . ')'); ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label required">تاريخ الفاتورة</label>
                                <input type="date" name="invoice_date" class="form-control" value="<?php echo $invoice['invoice_date']; ?>" required>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label">تاريخ الاستحقاق</label>
                                <input type="date" name="due_date" class="form-control" value="<?php echo $invoice['due_date']; ?>">
                            </div>
                            <div class="col-md-12 mb-3">
                                <label class="form-label">الملاحظات</label>
                                <textarea name="notes" class="form-control" rows="2"><?php echo htmlspecialchars($invoice['notes'] ?? ''); ?></textarea>
                            </div>
                            <?php
                            $disc_has_pct = (float)($invoice['discount_percentage'] ?? 0) > 0;
                            $disc_has_fixed = !$disc_has_pct && (float)($invoice['discount_amount'] ?? 0) > 0;
                            $disc_apply = $disc_has_pct || $disc_has_fixed;
                            ?>
                            <div class="col-md-12 mb-2">
                                <div class="form-check form-check-inline">
                                    <input type="radio" class="form-check-input" name="discount_type" id="discount_type_percentage" value="percentage" <?php echo $disc_has_fixed ? '' : 'checked'; ?> onchange="toggleDiscountInputs()">
                                    <label class="form-check-label" for="discount_type_percentage"><i class="bi bi-percent"></i> نسبة الخصم (%)</label>
                                </div>
                                <div class="form-check form-check-inline">
                                    <input type="radio" class="form-check-input" name="discount_type" id="discount_type_fixed" value="fixed" <?php echo $disc_has_fixed ? 'checked' : ''; ?> onchange="toggleDiscountInputs()">
                                    <label class="form-check-label" for="discount_type_fixed"><i class="bi bi-cash"></i> خصم ثابت</label>
                                </div>
                                <div class="form-check form-check-inline ms-3">
                                    <input type="checkbox" class="form-check-input" id="apply_discount" name="apply_discount" value="1" <?php echo $disc_apply ? 'checked' : ''; ?> onchange="toggleDiscountInputs()">
                                    <label class="form-check-label" for="apply_discount"><i class="bi bi-check2-all"></i> تطبيق الخصم</label>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label"><i class="bi bi-percent"></i> نسبة الخصم</label>
                                <input type="number" name="discount_percentage" id="discount_percentage" class="form-control discount-input" step="0.01" min="0" max="100" value="<?php echo (float)($invoice['discount_percentage'] ?? 0); ?>" onchange="updateDiscountFromPercentage()" <?php echo $disc_has_fixed ? 'disabled' : ''; ?>>
                                <small class="text-muted">اكتب النسبة المئوية (0-100)</small>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label"><i class="bi bi-cash"></i> خصم ثابت</label>
                                <input type="number" id="discount_amount" name="discount_amount" class="form-control discount-input" step="0.01" min="0" value="<?php echo number_format((float)($invoice['discount_amount'] ?? 0), 2); ?>" onchange="calculateTotals()" <?php echo $disc_has_pct ? 'disabled' : ''; ?>>
                                <small class="text-muted">اكتب المبلغ الثابت</small>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label"><i class="bi bi-file-text"></i> سبب الخصم</label>
                                <input type="text" name="discount_reason" class="form-control" value="<?php echo htmlspecialchars($invoice['discount_reason'] ?? ''); ?>" <?php echo $disc_apply ? '' : 'disabled'; ?>>
                                <small class="text-muted">اكتب سبب الخصم</small>
                            </div>
                        </div>
                        
                        <hr>
                        
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h5 class="mb-0"><i class="fas fa-procedures me-2"></i> الخدمات والإجراءات</h5>
                            <button type="button" class="btn btn-sm btn-primary" onclick="addServiceRow()">
                                <i class="fas fa-plus me-1"></i> إضافة خدمة
                            </button>
                        </div>
                        <?php if (!empty($servicesFilterText)): ?>
                        <div class="alert alert-warning py-2 mb-3">
                            <i class="fas fa-filter me-1"></i> <?php echo htmlspecialchars($servicesFilterText); ?>
                        </div>
                        <?php endif; ?>
                        
                        <div class="table-responsive">
                            <table class="table table-bordered" id="servicesTable">
                                <thead class="table-light">
                                    <tr>
                                        <th style="width: 40px;">#</th>
                                        <th>الخدمة</th>
                                        <th style="width: 100px;">الكمية</th>
                                        <th style="width: 120px;">سعر الوحدة</th>
                                        <th style="width: 120px;">الإجمالي</th>
                                        <?php if ($showTeethButton): ?>
                                        <th style="width: 140px;">الأسنان</th>
                                        <?php endif; ?>
                                        <th style="width: 50px;"></th>
                                    </tr>
                                </thead>
                                <tbody id="servicesBody">
                                    <?php if (!empty($items)): ?>
                                        <?php foreach ($items as $index => $item): ?>
                                        <tr class="service-row" data-service-id="<?php echo $item['service_id']; ?>">
                                            <td><?php echo $index + 1; ?></td>
                                            <td>
                                                <select name="service_id[]" class="form-select service-select" onchange="updateServicePrice(this)" required>
                                                    <option value="">اختر خدمة</option>
                                                    <?php 
                                                    $serviceMatched = false;
                                                    foreach ($services as $service): 
                                                        $isSelected = ($item['service_id'] == $service['id']);
                                                        if ($isSelected) $serviceMatched = true;
                                                    ?>
                                                    <option value="<?php echo $service['id']; ?>" 
                                                            data-price="<?php echo $service['price']; ?>" 
                                                            data-name="<?php echo htmlspecialchars($service['service_name_ar']); ?>"
                                                            <?php echo $isSelected ? 'selected' : ''; ?>>
                                                        <?php echo htmlspecialchars($service['service_name_ar'] . ' - ' . ($service['department_name'] ?? 'بدون قسم') . ' (' . number_format($service['price'], 2) . ' ' . $default_currency . ')'); ?>
                                                    </option>
                                                    <?php endforeach; ?>
                                                    <?php if (!$serviceMatched && !empty($item['item_description_ar'])): ?>
                                                    <option value="<?php echo $item['service_id']; ?>" selected>
                                                        <?php echo htmlspecialchars($item['item_description_ar'] . ' (غير متوفر حالياً)'); ?>
                                                    </option>
                                                    <?php endif; ?>
                                                </select>
                                                <input type="hidden" name="item_description[]" value="<?php echo htmlspecialchars($item['item_description'] ?? ''); ?>">
                                                <input type="hidden" name="item_description_ar[]" value="<?php echo htmlspecialchars($item['item_description_ar'] ?? ''); ?>">
                                            </td>
                                            <td>
                                                <input type="number" name="quantity[]" class="form-control quantity" value="<?php echo $item['quantity']; ?>" min="1" step="1" onchange="calculateRowTotal(this)" required>
                                            </td>
                                            <td>
                                                <input type="number" name="unit_price[]" class="form-control unit-price" value="<?php echo $item['unit_price']; ?>" step="0.01" min="0" onchange="calculateRowTotal(this)" required>
                                            </td>
                                            <td>
                                                <input type="number" name="total_price[]" class="form-control row-total" value="<?php echo $item['total_price']; ?>" step="0.01" readonly>
                                            </td>
                                            <?php if ($showTeethButton): ?>
                                            <td>
                                                <div class="input-group input-group-sm flex-nowrap">
                                                    <input type="text" name="js_tooth[]" class="form-control js-tooth-input text-center" value="<?php echo htmlspecialchars($item['js_tooth'] ?? ''); ?>" placeholder="الأسنان" readonly>
                                                    <button type="button" class="btn btn-outline-secondary" onclick="openTeethChartForRow(this)" title="اختر الأسنان">
                                                        <i class="fas fa-tooth"></i>
                                                    </button>
                                                </div>
                                            </td>
                                            <?php endif; ?>
                                            <td class="text-center">
                                                <button type="button" class="btn btn-sm btn-danger remove-row" onclick="removeServiceRow(this)">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                             </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr class="service-row">
                                            <td>1</td>
                                            <td>
                                                <select name="service_id[]" class="form-select service-select" onchange="updateServicePrice(this)" required>
                                                    <option value="">اختر خدمة</option>
                                                    <?php foreach ($services as $service): ?>
                                                    <option value="<?php echo $service['id']; ?>" 
                                                            data-price="<?php echo $service['price']; ?>" 
                                                            data-name="<?php echo htmlspecialchars($service['service_name_ar']); ?>">
                                                        <?php echo htmlspecialchars($service['service_name_ar'] . ' - ' . ($service['department_name'] ?? 'بدون قسم') . ' (' . number_format($service['price'], 2) . ' ' . $default_currency . ')'); ?>
                                                    </option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <input type="hidden" name="item_description[]" value="">
                                                <input type="hidden" name="item_description_ar[]" value="">
                                             </td>
                                            <td>
                                                <input type="number" name="quantity[]" class="form-control quantity" value="1" min="1" step="1" onchange="calculateRowTotal(this)" required>
                                             </td>
                                            <td>
                                                <input type="number" name="unit_price[]" class="form-control unit-price" step="0.01" min="0" onchange="calculateRowTotal(this)" required>
                                             </td>
                                            <td>
                                                <input type="number" name="total_price[]" class="form-control row-total" step="0.01" readonly>
                                             </td>
                                            <?php if ($showTeethButton): ?>
                                            <td>
                                                <div class="input-group input-group-sm flex-nowrap">
                                                    <input type="text" name="js_tooth[]" class="form-control js-tooth-input text-center" value="" placeholder="الأسنان" readonly>
                                                    <button type="button" class="btn btn-outline-secondary" onclick="openTeethChartForRow(this)" title="اختر الأسنان">
                                                        <i class="fas fa-tooth"></i>
                                                    </button>
                                                </div>
                                            </td>
                                            <?php endif; ?>
                                            <td class="text-center">
                                                <button type="button" class="btn btn-sm btn-danger remove-row" onclick="removeServiceRow(this)">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                             </td>
                                        </tr>
                                    <?php endif; ?>
                                </tbody>
                                <tfoot>
                                    <tr class="table-light">
                                        <td colspan="4" class="text-end fw-bold">المجموع الفرعي:</td>
                                        <td><input type="text" id="subtotal" class="form-control bg-light" readonly value="<?php echo number_format($invoice['subtotal'], 2); ?>"></td>
<td></td>
                                        <?php if ($showTeethButton): ?><td></td><?php endif; ?>
                                        </tr>
                                    <tr class="table-light">
                                        <td colspan="4" class="text-end fw-bold">الضريبة (<?php echo $tax_rate; ?>%):</td>
                                        <td><input type="number" id="tax_amount" name="tax_amount" class="form-control" step="0.01" min="0" value="<?php echo number_format($invoice['tax_amount'], 2); ?>" onchange="calculateTotals()"></td>
<td></td>
                                        <?php if ($showTeethButton): ?><td></td><?php endif; ?>
                                        </tr>
                                    <tr class="table-light">
                                        <td colspan="4" class="text-end fw-bold">الخصم:</td>
                                        <td><input type="text" id="discount_display" class="form-control bg-light" readonly value="<?php echo number_format((float)($invoice['discount_amount'] ?? 0), 2); ?>"></td>
<td></td>
                                        <?php if ($showTeethButton): ?><td></td><?php endif; ?>
                                        </tr>
                                    <tr class="table-primary">
                                        <td colspan="4" class="text-end fw-bold">الإجمالي النهائي:</td>
                                        <td><input type="text" id="total_amount" class="form-control bg-light fw-bold" readonly value="<?php echo number_format($invoice['total_amount'], 2); ?>"></td>
<td></td>
                                        <?php if ($showTeethButton): ?><td></td><?php endif; ?>
                                        </tr>
                                </tfoot>
                            </table>
                        </div>
                        
                        <?php if (!empty($invoiceMaterials)): ?>
                        <div class="card border-0 bg-light rounded-4 mt-4">
                            <div class="card-body">
                                <h6 class="fw-bold text-muted mb-3">
                                    <i class="fas fa-boxes me-2 text-primary"></i>المواد المستهلكة في هذا الإجراء
                                </h6>
                                <p class="text-muted small mb-3">تعديل <strong>السعر</strong> لا يؤثر على سعر المادة في المستودع. تعديل <strong>الكمية</strong> يخصم من/يُرجِع للمخزون ويُسجَّل بحركة محدّثة مرجعها رقم الفاتورة واسم المادة.</p>
                                <div class="table-responsive">
                                    <table class="table table-sm table-bordered align-middle mb-0">
                                        <thead class="table-light">
                                            <tr>
                                                <th>المادة</th>
                                                <th class="text-center" style="width:14%">الكمية</th>
                                                <th class="text-end" style="width:18%">سعر الوحدة</th>
                                                <th class="text-end" style="width:18%">الإجمالي</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($invoiceMaterials as $im): ?>
                                            <tr>
                                                <td><?php echo htmlspecialchars($im['material_name']); ?></td>
                                                <td class="text-center">
                                                    <input type="number" step="0.01" min="0.01" class="form-control form-control-sm text-center"
                                                           name="mat_qty[<?php echo $im['id']; ?>]" value="<?php echo htmlspecialchars($im['quantity']); ?>">
                                                </td>
                                                <td class="text-end">
                                                    <input type="number" step="0.01" min="0" class="form-control form-control-sm text-end"
                                                           name="mat_price[<?php echo $im['id']; ?>]" value="<?php echo htmlspecialchars($im['unit_price']); ?>">
                                                </td>
                                                <td class="text-end"><?php echo number_format($im['quantity'] * $im['unit_price'], 2); ?></td>
                                            </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>
                        
                        <div class="text-center mt-4">
                            <button type="submit" name="action" value="update" class="btn btn-primary">
                                <i class="fas fa-save me-2"></i> تحديث الفاتورة
                            </button>
                            <a href="view_invoice.php?id=<?php echo $invoice_id; ?>" class="btn btn-outline-secondary">
                                <i class="fas fa-times me-2"></i> إلغاء
                            </a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        
        <div class="col-lg-4">
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0"><i class="fas fa-chart-line me-2"></i> معلومات الدفع</h5>
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <label class="form-label"><i class="fas fa-hand-holding-usd text-success me-1"></i> المبلغ المدفوع</label>
                        <input type="number" name="paid_amount" id="paid_amount" class="form-control" step="0.01" min="0" value="0" onchange="updateRemaining()">
                        <small class="text-muted">إدخال مبلغ هنا سيُنشئ سند قبض تلقائياً</small>
                    </div>
                    <table class="table table-sm">
                        <tr class="text-success">
                            <th class="ps-0">المدفوع سابقاً:</th>
                            <td class="text-end"><?php echo $currency_symbol . ' ' . number_format($invoice['paid_amount'] ?? 0, 2); ?></td>
                        </tr>
                        <tr class="text-danger" id="remaining_row">
                            <th class="ps-0">المبلغ المتبقي:</th>
                            <td class="text-end" id="remaining_display"><?php echo $currency_symbol . ' ' . number_format($invoice['remaining_amount'] ?? 0, 2); ?></td>
                        </tr>
                    </table>
                    <div class="alert alert-warning">
                        <i class="fas fa-exclamation-triangle me-2"></i>
                        تنبيه: تعديل المبالغ قد يؤثر على المبلغ المتبقي. الرجاء التأكد من صحة البيانات.
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- تضمين المكتبات المطلوبة -->
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<?php if (file_exists('../../assets/js/select2.min.js')): ?>
<script src="../../assets/js/select2.min.js"></script>
<link href="../../assets/css/select2.min.css" rel="stylesheet" />
<?php endif; ?>

<script>
// بيانات الخدمات والضريبة
const servicesData = <?php echo json_encode($services); ?>;
const taxRate = <?php echo $tax_rate; ?>;
const defaultCurrency = '<?php echo $default_currency; ?>';
const currencySymbol = '<?php echo $currency_symbol; ?>';
let rowCounter = <?php echo max(1, count($items)); ?>;

// بيانات خريطة الأسنان (تُحمّل فقط إذا كانت الزيارة من قسم سني)
const allTeethData = <?php echo json_encode($allTeeth); ?>;
let showTeethButton = <?php echo $showTeethButton ? 'true' : 'false'; ?>;
let activeTeethRow = null;
let currentSelectedTeeth = [];

// للتأكد من تحميل jQuery
if (typeof jQuery === 'undefined') {
    console.error('jQuery is not loaded!');
}

$(document).ready(function() {
    console.log('Document ready, services count:', servicesData.length);
    console.log('Items count:', <?php echo count($items); ?>);
    
    // تهيئة Select2 إذا كانت موجودة
    if (typeof $.fn.select2 !== 'undefined') {
        $('.select2').select2({
            theme: 'bootstrap-5',
            language: 'ar',
            dir: 'rtl',
            width: '100%'
        });
    } else {
        console.log('Select2 library not loaded, using standard selects');
    }
    
    // حساب المجاميع عند تحميل الصفحة
    setTimeout(function() {
        calculateTotals();
        toggleDiscountInputs();
    }, 100);
});

function addServiceRow() {
    rowCounter++;
    const teethCell = <?php echo $showTeethButton ? 'true' : 'false'; ?> ? `
        <td>
            <div class="input-group input-group-sm flex-nowrap">
                <input type="text" name="js_tooth[]" class="form-control js-tooth-input text-center" value="" placeholder="الأسنان" readonly>
                <button type="button" class="btn btn-outline-secondary" onclick="openTeethChartForRow(this)" title="اختر الأسنان">
                    <i class="fas fa-tooth"></i>
                </button>
            </div>
        </td>` : '';
    const newRow = `
        <tr class="service-row">
            <td>${rowCounter}</td>
            <td>
                <select name="service_id[]" class="form-select service-select" onchange="updateServicePrice(this)" required>
                    <option value="">اختر خدمة</option>
                    ${generateServiceOptions()}
                </select>
                <input type="hidden" name="item_description[]" value="">
                <input type="hidden" name="item_description_ar[]" value="">
            </td>
            <td>
                <input type="number" name="quantity[]" class="form-control quantity" value="1" min="1" step="1" onchange="calculateRowTotal(this)" required>
            </td>
            <td>
                <input type="number" name="unit_price[]" class="form-control unit-price" step="0.01" min="0" onchange="calculateRowTotal(this)" required>
            </td>
            <td>
                <input type="number" name="total_price[]" class="form-control row-total" step="0.01" readonly>
            </td>
            ${teethCell}
            <td class="text-center">
                <button type="button" class="btn btn-sm btn-danger remove-row" onclick="removeServiceRow(this)">
                    <i class="fas fa-trash"></i>
                </button>
            </td>
        </tr>
    `;
    $('#servicesBody').append(newRow);
    calculateTotals();
}

function generateServiceOptions() {
    if (!servicesData || servicesData.length === 0) {
        return '<option value="">لا توجد خدمات متاحة</option>';
    }
    
    let options = '<option value="">اختر خدمة</option>';
    servicesData.forEach(service => {
        options += `<option value="${service.id}" data-price="${service.price}" data-name="${service.service_name_ar}">
            ${service.service_name_ar} - ${service.department_name || 'بدون قسم'} (${parseFloat(service.price).toFixed(2)} ${defaultCurrency})
        </option>`;
    });
    return options;
}

function updateServicePrice(select) {
    const selectedOption = select.options[select.selectedIndex];
    const price = selectedOption.getAttribute('data-price');
    const row = $(select).closest('tr');
    if (price) {
        row.find('.unit-price').val(price);
        calculateRowTotal(row.find('.quantity')[0]);
    } else {
        row.find('.unit-price').val('');
        row.find('.row-total').val('');
    }
}

function calculateRowTotal(input) {
    const row = $(input).closest('tr');
    const quantity = parseFloat(row.find('.quantity').val()) || 0;
    const unitPrice = parseFloat(row.find('.unit-price').val()) || 0;
    const total = quantity * unitPrice;
    row.find('.row-total').val(total.toFixed(2));
    calculateTotals();
}

function calculateTotals() {
    let subtotal = 0;
    $('.row-total').each(function() {
        const val = parseFloat($(this).val());
        if (!isNaN(val) && val > 0) {
            subtotal += val;
        }
    });
    
    const discountAmount = parseFloat($('#discount_amount').val()) || 0;
    const taxAmount = parseFloat($('#tax_amount').val()) || 0;
    const totalAmount = subtotal - discountAmount + taxAmount;
    
    $('#subtotal').val(subtotal.toFixed(2));
    $('#discount_display').val(discountAmount.toFixed(2));
    $('#total_amount').val(totalAmount.toFixed(2));
    updateRemaining();
}

function updateDiscountFromPercentage() {
    let subtotal = parseFloat($('#subtotal').val()) || 0;
    const discountPercentage = parseFloat($('#discount_percentage').val()) || 0;
    const discountAmount = subtotal * (discountPercentage / 100);
    $('#discount_amount').val(discountAmount.toFixed(2));
    calculateTotals();
}

function toggleDiscountInputs() {
    const apply = $('#apply_discount').is(':checked');
    const isFixed = $('#discount_type_fixed').is(':checked');
    const isPercentage = $('#discount_type_percentage').is(':checked');

    $('#discount_percentage').prop('disabled', !(apply && isPercentage));
    $('#discount_amount').prop('disabled', !(apply && isFixed));
    $('#discount_reason').prop('disabled', !apply);

    if (apply && isPercentage) {
        updateDiscountFromPercentage();
    } else {
        calculateTotals();
    }
}

function removeServiceRow(button) {
    if ($('.service-row').length > 1) {
        $(button).closest('tr').remove();
        // إعادة ترقيم الصفوف
        $('.service-row').each(function(index) {
            $(this).find('td:first').text(index + 1);
        });
        rowCounter = $('.service-row').length;
        calculateTotals();
    } else {
        Swal.fire({
            title: 'تنبيه',
            text: 'لا يمكن حذف جميع الخدمات. يجب أن تحتوي الفاتورة على خدمة واحدة على الأقل.',
            icon: 'warning'
        });
    }
}

// التحقق من صحة النموذج قبل الإرسال
$('#invoiceForm').on('submit', function(e) {
    let hasServices = false;
    $('.service-select').each(function() {
        if ($(this).val()) {
            hasServices = true;
        }
    });
    
    if (!hasServices) {
        e.preventDefault();
        Swal.fire({
            title: 'خطأ',
            text: 'يجب إضافة خدمة واحدة على الأقل للفاتورة',
            icon: 'error'
        });
        return false;
    }
    
    // التحقق من صحة الخصم
    if ($('#apply_discount').is(':checked')) {
        const isFixed = $('#discount_type_fixed').is(':checked');
        const isPercentage = $('#discount_type_percentage').is(':checked');
        
        if (isFixed) {
            const amount = parseFloat($('#discount_amount').val()) || 0;
            if (amount <= 0) {
                e.preventDefault();
                Swal.fire({
                    title: 'تنبيه',
                    text: 'الخصم المحدد أكبر من 0 - يجب إدخال مبلغ خصم صحيح.',
                    icon: 'warning'
                });
                return false;
            }
        } else if (isPercentage) {
            const percentage = parseFloat($('#discount_percentage').val()) || 0;
            if (percentage <= 0) {
                e.preventDefault();
                Swal.fire({
                    title: 'تنبيه',
                    text: 'الخصم المحدد أكبر من 0 - يجب إدخال نسبة خصم صحيحة.',
                    icon: 'warning'
                });
                return false;
            }
        }
    }
    return true;
});

function updateRemaining() {
    const total = parseFloat($('#total_amount').val()) || 0;
    const newPaid = parseFloat($('#paid_amount').val()) || 0;
    const existingPaid = <?php echo $invoice['paid_amount'] ?? 0; ?>;
    const remaining = total - (existingPaid + newPaid);
    $('#remaining_display').text('<?php echo $currency_symbol; ?> ' + (remaining >= 0 ? remaining.toFixed(2) : '0.00'));
}

// دوال خريطة الأسنان (تعمل فقط عندما تكون زيارة الفاتورة من قسم سني)
function renderToothChartByType(toothType = 'permanent') {
    if (!showTeethButton) return;
    
    if (allTeethData.length === 0) {
        document.getElementById('toothChart').innerHTML = '<div class="alert alert-danger text-center">لا توجد بيانات للأسنان.</div>';
        return;
    }
    
    const filteredTeeth = allTeethData.filter(t => t.tooth_type === toothType.toUpperCase());
    const upperTeeth = filteredTeeth.filter(t => t.arch === 'UPPER').sort((a, b) => a.display_order - b.display_order);
    const lowerTeeth = filteredTeeth.filter(t => t.arch === 'LOWER').sort((a, b) => a.display_order - b.display_order);
    
    let html = '';
    
    html += `<div class="arch"><div class="arch-title">🦷 الفك العلوي</div><div class="teeth-row">`;
    upperTeeth.forEach(tooth => {
        const isSelected = currentSelectedTeeth.includes(tooth.fdi_code);
        html += `<div class="tooth ${isSelected ? 'selected' : ''}" data-tooth-code="${tooth.fdi_code}" onclick="toggleTeethInChart('${tooth.fdi_code}')">
                    <div class="tooth-code">${tooth.fdi_code}</div>
                    <div class="tooth-name">${tooth.short_name_ar ? tooth.short_name_ar.substring(0, 6) : ''}</div>
                </div>`;
    });
    html += `</div></div>`;
    
    html += `<div class="arch"><div class="arch-title">🦷 الفك السفلي</div><div class="teeth-row">`;
    lowerTeeth.forEach(tooth => {
        const isSelected = currentSelectedTeeth.includes(tooth.fdi_code);
        html += `<div class="tooth ${isSelected ? 'selected' : ''}" data-tooth-code="${tooth.fdi_code}" onclick="toggleTeethInChart('${tooth.fdi_code}')">
                    <div class="tooth-code">${tooth.fdi_code}</div>
                    <div class="tooth-name">${tooth.short_name_ar ? tooth.short_name_ar.substring(0, 6) : ''}</div>
                </div>`;
    });
    html += `</div></div>`;
    
    document.getElementById('toothChart').innerHTML = html;
}

function toggleTeethInChart(toothCode) {
    if (!showTeethButton) return;
    
    const index = currentSelectedTeeth.indexOf(toothCode);
    if (index === -1) {
        currentSelectedTeeth.push(toothCode);
    } else {
        currentSelectedTeeth.splice(index, 1);
    }
    
    document.querySelectorAll('.tooth').forEach(tooth => {
        const code = tooth.getAttribute('data-tooth-code');
        if (currentSelectedTeeth.includes(code)) {
            tooth.classList.add('selected');
        } else {
            tooth.classList.remove('selected');
        }
    });
}

function openTeethChartForRow(button) {
    if (!showTeethButton) return;
    
    activeTeethRow = $(button).closest('tr');
    const currentVal = activeTeethRow.find('.js-tooth-input').val();
    currentSelectedTeeth = currentVal ? currentVal.split(';').map(t => t.trim()).filter(t => t) : [];
    renderToothChartByType('permanent');
    
    document.querySelectorAll('.tooth-type-btn').forEach(btn => {
        btn.classList.remove('active');
        if (btn.getAttribute('data-type') === 'permanent') btn.classList.add('active');
    });
    
    $('#teethChartModal').modal('show');
}

$(document).ready(function() {
    if (document.getElementById('confirmTeethSelection')) {
        document.getElementById('confirmTeethSelection').addEventListener('click', function() {
            if (!showTeethButton) return;
            let toothString = currentSelectedTeeth.filter(t => t && t.trim()).join('; ');
            if (toothString) toothString += ';';
            if (activeTeethRow) {
                activeTeethRow.find('.js-tooth-input').val(toothString);
            }
            $('#teethChartModal').modal('hide');
        });
    }
    
    document.querySelectorAll('.tooth-type-btn').forEach(btn => {
        btn.addEventListener('click', function() {
            if (!showTeethButton) return;
            document.querySelectorAll('.tooth-type-btn').forEach(b => b.classList.remove('active'));
            this.classList.add('active');
            renderToothChartByType(this.getAttribute('data-type'));
        });
    });
});
</script>

<?php if ($showTeethButton): ?>
<!-- مودال خريطة الأسنان -->
<div class="modal fade" id="teethChartModal" tabindex="-1" aria-labelledby="teethChartModalLabel" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable modal-fullscreen-sm-down">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title" id="teethChartModalLabel">
                    <i class="fas fa-tooth me-2"></i>خريطة الأسنان
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="tooth-type-toggle">
                    <button type="button" class="tooth-type-btn active" data-type="permanent">
                        <i class="fas fa-tooth"></i> الأسنان الدائمة
                    </button>
                    <button type="button" class="tooth-type-btn" data-type="deciduous">
                        <i class="fas fa-baby-carriage"></i> الأسنان اللبنية
                    </button>
                </div>
                
                <div class="tooth-chart" id="toothChart"></div>
                
                <div class="legend">
                    <div class="legend-item">
                        <div class="legend-color selected"></div>
                        <span>🟢 السن محدد</span>
                    </div>
                    <div class="legend-item">
                        <div class="legend-color unselected"></div>
                        <span>🔴 السن غير محدد</span>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إغلاق</button>
                <button type="button" class="btn btn-primary" id="confirmTeethSelection">
                    <i class="fas fa-check me-1"></i>تأكيد اختيار الأسنان
                </button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<style>
.required:after {
    content: " *";
    color: red;
}
.table tfoot input.form-control {
    background-color: var(--light);
    font-weight: bold;
}
.service-row .form-control {
    background-color: var(--card-bg);
}
.table-responsive {
    overflow-x: auto;
}
.tooth-chart { display:flex; flex-direction:column; gap:25px; }
.arch { background:var(--card-bg); border-radius:12px; padding:15px; box-shadow:var(--shadow-sm); }
.arch-title { text-align:center; font-weight:bold; margin-bottom:15px; color:var(--dark); }
.teeth-row { display:flex; justify-content:center; flex-wrap:wrap; gap:6px; }
.tooth { width:55px; height:55px; border-radius:8px; display:flex; flex-direction:column; align-items:center; justify-content:center; cursor:pointer; transition:all .2s ease; border:2px solid var(--border-color); }
.tooth:hover { transform:scale(1.05); box-shadow:0 4px 12px rgba(0,0,0,0.15); }
.tooth.selected { background:var(--success); border-color:color-mix(in srgb,var(--success) 70%,#000); color:white; }
.tooth:not(.selected) { background:var(--danger); border-color:color-mix(in srgb,var(--danger) 70%,#000); color:white; }
.tooth-code { font-size:16px; font-weight:bold; }
.tooth-name { font-size:8px; text-align:center; margin-top:3px; }
.tooth-type-toggle { display:flex; justify-content:center; gap:15px; margin-bottom:15px; flex-wrap:wrap; }
.tooth-type-btn { padding:5px 15px; border-radius:20px; border:1px solid var(--border-color); background:var(--card-bg); cursor:pointer; transition:all .2s; font-size:14px; }
.tooth-type-btn.active { background:var(--info); color:white; border-color:var(--info); }
.legend { display:flex; justify-content:center; gap:20px; margin-top:15px; padding:10px; background:var(--card-bg); border-radius:8px; }
.legend-item { display:flex; align-items:center; gap:6px; }
.legend-color { width:20px; height:20px; border-radius:4px; }
.legend-color.selected { background:var(--success); }
.legend-color.unselected { background:var(--danger); }
@media (max-width: 768px) {
    .tooth { width:38px; height:38px; border-radius:6px; }
    .tooth-code { font-size:12px; }
    .tooth-name { font-size:6px; margin-top:1px; }
    .teeth-row { gap:3px; }
    .arch { padding:8px; }
    .tooth-chart { gap:15px; }
    .tooth-type-btn { padding:4px 10px; font-size:12px; }
    .legend { font-size:12px; gap:10px; }
}
@media (max-width: 480px) {
    .tooth { width:32px; height:32px; border-radius:5px; }
    .tooth-code { font-size:10px; }
    .tooth-name { font-size:5px; }
    .teeth-row { gap:2px; }
    .arch { padding:5px; border-radius:8px; }
    .arch-title { font-size:13px; margin-bottom:8px; }
    .tooth-type-toggle { gap:8px; }
    .legend { gap:10px; }
}
.js-tooth-input { min-width:90px; }
</style>

<?php include '../../includes/footer.php'; ?>