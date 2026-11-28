<?php
// pages/invoices/create_invoice.php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

if (!hasPermission('invoices', 'allow_add')) {
    showMessage('danger', 'ليس لديك صلاحية لإضافة الفواتير');
    header('Location: invoices.php');
    exit;
}

$clinic_info = getClinicInfo($pdo);
$default_currency = getSystemSetting('default_currency', 'financial', 'USD');
$tax_rate = getSystemSetting('tax_rate', 'financial', 0);
$currency_symbol = getSystemSetting('currency_symbol', 'financial', '$');

// متغيرات الصفحة
$error = '';
$success = '';
$patient_id = isset($_GET['patient_id']) ? (int)$_GET['patient_id'] : 0;

// جلب المرضى
$patients = [];
try {
    $stmt = $pdo->prepare("SELECT id, first_name, father_name, last_name, patient_number, phone FROM patients WHERE status = 'ACTIVE' AND deleted_at IS NULL ORDER BY first_name");
    $stmt->execute();
    $patients = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching patients: " . $e->getMessage());
}

// جلب الخدمات
$services = [];
try {
    $stmt = $pdo->prepare("
        SELECT s.*, d.department_name 
        FROM services s 
        LEFT JOIN departments d ON s.department_id = d.id AND d.deleted_at IS NULL
        WHERE s.is_active = 1 AND s.deleted_at IS NULL
        ORDER BY d.department_name, s.service_name_ar
    ");
    $stmt->execute();
    $services = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching services: " . $e->getMessage());
}

// جلب الموظفين المعالجين (طبيب / فني / ممرض) من سجل الموظفين
$treatingEmployees = [];
try {
    $stmt = $pdo->prepare("
        SELECT e.id, e.first_name, e.father_name, e.last_name, e.employee_type, d.department_name
        FROM employees e
        LEFT JOIN departments d ON e.department_id = d.id
        WHERE UPPER(e.employee_type) IN ('DOCTOR','TECHNICIAN','NURSE') AND e.employment_status = 'ACTIVE' AND e.deleted_at IS NULL
        ORDER BY FIELD(UPPER(e.employee_type), 'DOCTOR','TECHNICIAN','NURSE'), e.first_name, e.last_name
    ");
    $stmt->execute();
    $treatingEmployees = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching treating employees: " . $e->getMessage());
}
$employeeTypeAr = [
    'DOCTOR' => 'طبيب',
    'TECHNICIAN' => 'فني',
    'NURSE' => 'ممرض',
];

// خريطة أقسام كل طبيب/معالج (عبر employee_departments) لتصفية الإجراءات ديناميكيًا حسب الطبيب المختار
$doctorDepartments = [];
try {
    $stmt = $pdo->prepare("
        SELECT ed.employee_id, ed.department_id
        FROM employee_departments ed
        WHERE ed.is_active = 1
    ");
    $stmt->execute();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $doctorDepartments[$row['employee_id']][] = (int)$row['department_id'];
    }
} catch (PDOException $e) {
    error_log("Error fetching doctor departments: " . $e->getMessage());
}

include '../../includes/header.php';
?>

<div class="container-fluid">
    <div class="page-header">
        <div class="row align-items-center">
            <div class="col">
                <h2 class="mb-0">
                    <i class="fas fa-plus-circle me-2"></i> فاتورة جديدة
                </h2>
                <nav aria-label="breadcrumb">
                    <ol class="breadcrumb mb-0 mt-2">
                        <li class="breadcrumb-item"><a href="../dashboard/dashboard.php">الرئيسية</a></li>
                        <li class="breadcrumb-item"><a href="invoices.php">الفواتير</a></li>
                        <li class="breadcrumb-item active">فاتورة جديدة</li>
                    </ol>
                </nav>
            </div>
        </div>
    </div>
    
    <?php if ($error): ?>
    <div class="alert alert-danger alert-dismissible fade show" role="alert">
        <i class="fas fa-exclamation-circle me-2"></i> <?php echo $error; ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <?php endif; ?>
    
    <div class="row">
        <!-- معلومات الفاتورة -->
        <div class="col-lg-8">
            <div class="form-card role-card card-item mb-4">
                <div class="card-item-header">
                    <h5 class="mb-0"><i class="fas fa-info-circle ms-2"></i> معلومات الفاتورة</h5>
                </div>
                <div class="card-item-body">
                    <form id="invoiceForm" method="POST" action="save_invoice.php">
                        <input type="hidden" name="csrf_token" value="<?php echo generateCSRFToken(); ?>">
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label required">المريض</label>
                                <select name="patient_id" id="patient_id" class="form-select select2" required>
                                    <option value="">اختر المريض</option>
                                    <?php foreach ($patients as $patient): ?>
                                    <option value="<?php echo $patient['id']; ?>" <?php echo $patient_id == $patient['id'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($patient['first_name'] . ' ' . $patient['last_name'] . ' (' . $patient['patient_number'] . ')'); ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label">الطبيب المعالج / المعالج</label>
                                <select name="doctor_id" id="doctor_id" class="form-select select2">
                                    <option value="">— بدون —</option>
                                    <?php foreach ($treatingEmployees as $emp): ?>
                                        <option value="<?php echo $emp['id']; ?>">
                                            <?php echo htmlspecialchars($emp['first_name'] . ' ' . ($emp['father_name'] ? $emp['father_name'] . ' ' : '') . $emp['last_name'] . ' (' . ($employeeTypeAr[strtoupper($emp['employee_type'] ?? '')] ?? $emp['employee_type']) . ')'); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label required">تاريخ الفاتورة</label>
                                <input type="date" name="invoice_date" class="form-control" value="<?php echo date('Y-m-d'); ?>" required>
                            </div>
                            <div class="col-md-3 mb-3">
                                <label class="form-label">تاريخ الاستحقاق</label>
                                <input type="date" name="due_date" class="form-control" value="<?php echo date('Y-m-d', strtotime('+30 days')); ?>">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">الملاحظات</label>
                                <textarea name="notes" class="form-control" rows="2" placeholder="ملاحظات على الفاتورة"></textarea>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">نسبة الخصم (%)</label>
                                <input type="number" name="discount_percentage" id="discount_percentage" class="form-control" step="0.01" min="0" max="100" value="0" onchange="calculateTotals()">
                            </div>
                        </div>
                        
                        <hr>
                        
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h5 class="mb-0"><i class="fas fa-procedures me-2"></i> الخدمات والإجراءات</h5>
                            <button type="button" class="btn btn-sm btn-primary" onclick="addServiceRow()">
                                <i class="fas fa-plus me-1"></i> إضافة خدمة
                            </button>
                        </div>
                        
                        <div class="table-responsive">
                            <table class="table table-bordered" id="servicesTable">
                                <thead class="table-light">
                                    <tr>
                                        <th style="width: 40px;">#</th>
                                        <th>الخدمة</th>
                                        <th style="width: 100px;">الكمية</th>
                                        <th style="width: 120px;">سعر الوحدة</th>
                                        <th style="width: 120px;">الإجمالي</th>
                                        <th style="width: 140px;">الأسنان</th>
                                        <th style="width: 50px;"></th>
                                    </tr>
                                </thead>
                                <tbody id="servicesBody">
                                    <tr class="service-row">
                                        <td>1</td>
                                        <td>
                                            <select name="service_id[]" class="form-select service-select" onchange="updateServicePrice(this)" required>
                                                <option value="">اختر خدمة</option>
                                                <?php foreach ($services as $service): ?>
                                                <option value="<?php echo $service['id']; ?>" data-price="<?php echo $service['price']; ?>" data-name="<?php echo htmlspecialchars($service['service_name_ar']); ?>">
                                                    <?php echo htmlspecialchars($service['service_name_ar'] . ' - ' . $service['department_name'] . ' (' . number_format($service['price'], 2) . ' ' . $default_currency . ')'); ?>
                                                </option>
                                                <?php endforeach; ?>
                                            </select>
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
                                        <td class="tooth-cell" style="display:none;">
                                            <div class="input-group input-group-sm flex-nowrap">
                                                <input type="text" name="js_tooth[]" class="form-control js-tooth-input text-center" value="" placeholder="الأسنان" readonly>
                                                <button type="button" class="btn btn-outline-secondary" onclick="openTeethChartForRow(this)" title="اختر الأسنان">
                                                    <i class="fas fa-tooth"></i>
                                                </button>
                                            </div>
                                        </td>
                                        <td class="text-center">
                                            <button type="button" class="btn btn-sm btn-danger remove-row" onclick="removeServiceRow(this)">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                        </td>
                                    </tr>
                                </tbody>
                                <tfoot>
                                    <tr class="table-light">
                                        <td colspan="4" class="text-end fw-bold">المجموع الفرعي:</td>
                                        <td><input type="text" id="subtotal" class="form-control bg-light" readonly value="0.00"></td>
                                        <td></td>
                                        <td></td>
                                    </tr>
                                    <tr class="table-light">
                                        <td colspan="4" class="text-end fw-bold">الضريبة (<?php echo $tax_rate; ?>%):</td>
                                        <td><input type="text" id="tax_amount" class="form-control bg-light" readonly value="0.00"></td>
                                        <td></td>
                                        <td></td>
                                    </tr>
                                    <tr class="table-light">
                                        <td colspan="4" class="text-end fw-bold">الخصم:</td>
                                        <td><input type="text" id="discount_amount" class="form-control bg-light" readonly value="0.00"></td>
                                        <td></td>
                                        <td></td>
                                    </tr>
                                    <tr class="table-primary">
                                        <td colspan="4" class="text-end fw-bold">الإجمالي النهائي:</td>
                                        <td><input type="text" id="total_amount" class="form-control bg-light fw-bold" readonly value="0.00"></td>
                                        <td></td>
                                        <td></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                        
                        <div class="text-center mt-4">
                            <button type="submit" name="action" value="draft" class="btn btn-secondary">
                                <i class="fas fa-save me-2"></i> حفظ كمسودة
                            </button>
                            <button type="submit" name="action" value="issue" class="btn btn-primary">
                                <i class="fas fa-check-circle me-2"></i> إصدار الفاتورة
                            </button>
                            <a href="invoices.php" class="btn btn-light">
                                <i class="fas fa-times me-2"></i> إلغاء
                            </a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        
        <!-- معلومات المريض -->
        <div class="col-lg-4">
            <div class="card mb-4" id="patientInfoCard" style="display: none;">
                <div class="card-header">
                    <h5 class="mb-0"><i class="fas fa-user me-2"></i> معلومات المريض</h5>
                </div>
                <div class="card-body">
                    <div class="text-center mb-3">
                        <i class="fas fa-user-circle fa-4x text-secondary"></i>
                    </div>
                    <table class="table table-sm">
                        <tr>
                            <th class="ps-0">الاسم:</th>
                            <td id="patient_name"></td>
                        </tr>
                        <tr>
                            <th class="ps-0">رقم الملف:</th>
                            <td id="patient_number"></td>
                        </tr>
                        <tr>
                            <th class="ps-0">الهاتف:</th>
                            <td id="patient_phone"></td>
                        </tr>
                    </table>
                </div>
            </div>
            
            <div class="card">
                <div class="card-header">
                    <h5 class="mb-0"><i class="fas fa-chart-line me-2"></i> إرشادات</h5>
                </div>
                <div class="card-body">
                    <ul class="list-unstyled mb-0">
                        <li class="mb-2"><i class="fas fa-check-circle text-success me-2"></i> اختر المريض أولاً</li>
                        <li class="mb-2"><i class="fas fa-check-circle text-success me-2"></i> أضف الخدمات المقدمة</li>
                        <li class="mb-2"><i class="fas fa-check-circle text-success me-2"></i> يمكن تعديل الأسعار يدوياً</li>
                        <li class="mb-2"><i class="fas fa-check-circle text-success me-2"></i> يمكن تطبيق خصم على الفاتورة</li>
                        <li class="mb-2"><i class="fas fa-check-circle text-success me-2"></i> احفظ كمسودة لإكمالها لاحقاً</li>
                        <li><i class="fas fa-check-circle text-success me-2"></i> إصدار الفاتورة لإتاحتها للدفع</li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
// بيانات الخدمات من PHP
const servicesData = <?php echo json_encode($services); ?>;
const doctorDepartments = <?php echo json_encode($doctorDepartments); ?>;
const taxRate = <?php echo $tax_rate; ?>;
const defaultCurrency = '<?php echo $default_currency; ?>';
const currencySymbol = '<?php echo $currency_symbol; ?>';

let rowCounter = 1;

// بيانات خريطة الأسنان (تُظهر العمود حسب قسم الخدمة المختارة)
const DENTAL_DEPTS = <?php echo json_encode(getDentalDepartmentIds()); ?>;
const allTeethData = <?php echo json_encode(getAllTeethForVisit()); ?>;
let activeTeethRow = null;
let currentSelectedTeeth = [];

// الإجراءات المسموح بها حسب الطبيب المعالج المختار (أقسامه عبر employee_departments)
function getFilteredServices() {
    const docId = parseInt($('#doctor_id').val()) || 0;
    if (!docId || !doctorDepartments[docId] || doctorDepartments[docId].length === 0) {
        return servicesData;
    }
    const deptIds = doctorDepartments[docId].map(Number);
    return servicesData.filter(s => deptIds.includes(parseInt(s.department_id)));
}

// بناء خيارات الخدمات مع الحفاظ على العنصر المحدد حتى لو خارج النطاق المصفى
function serviceOptionsMarkup(selectedId) {
    let opts = '<option value="">اختر خدمة</option>';
    const list = getFilteredServices().slice();
    if (selectedId && !list.some(s => String(s.id) === String(selectedId))) {
        const svc = servicesData.find(s => String(s.id) === String(selectedId));
        if (svc) list.push(svc);
    }
    list.forEach(service => {
        const sel = (String(service.id) === String(selectedId)) ? ' selected' : '';
        opts += `<option value="${service.id}" data-price="${service.price}" data-name="${service.service_name_ar}"${sel}>
            ${service.service_name_ar} - ${service.department_name || 'بدون قسم'} (${parseFloat(service.price).toFixed(2)} ${defaultCurrency})
        </option>`;
    });
    return opts;
}

// إعادة بناء قوائم الخدمات عند تغيير الطبيب مع الاحتفاظ بالمحدد
function refreshServiceOptions() {
    $('.service-select').each(function() {
        const sel = $(this);
        sel.html(serviceOptionsMarkup(sel.val()));
    });
}

$(document).ready(function() {
    // تهيئة Select2
    if (typeof $.fn.select2 !== 'undefined') {
        $('.select2').select2({
            theme: 'bootstrap-5',
            language: 'ar',
            dir: 'rtl'
        });
    }
    
    // عند اختيار المريض
    $('#patient_id').on('change', function() {
        const patientId = $(this).val();
        if (patientId) {
            $.ajax({
                url: 'get_patient_info.php',
                method: 'GET',
                data: { id: patientId },
                dataType: 'json',
                success: function(data) {
                    if (data.success) {
                        $('#patientInfoCard').show();
                        $('#patient_name').text(data.data.first_name + ' ' + data.data.last_name);
                        $('#patient_number').text(data.data.patient_number);
                        $('#patient_phone').text(data.data.phone || '-');
                    } else {
                        $('#patientInfoCard').hide();
                    }
                },
                error: function() {
                    $('#patientInfoCard').hide();
                }
            });
        } else {
            $('#patientInfoCard').hide();
        }
    });
    
    // تفعيل عند تحميل الصفحة إذا كان هناك مريض محدد
    if ($('#patient_id').val()) {
        $('#patient_id').trigger('change');
    }
    
    // إعادة تصفية الإجراءات عند تغيير الطبيب المعالج
    $('#doctor_id').on('change', refreshServiceOptions);
});

function addServiceRow() {
    rowCounter++;
    const newRow = `
        <tr class="service-row">
            <td>${rowCounter}</td>
            <td>
                <select name="service_id[]" class="form-select service-select" onchange="updateServicePrice(this)" required>
                    <option value="">اختر خدمة</option>
                    ${generateServiceOptions()}
                </select>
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
            <td class="tooth-cell" style="display:none;">
                <div class="input-group input-group-sm flex-nowrap">
                    <input type="text" name="js_tooth[]" class="form-control js-tooth-input text-center" value="" placeholder="الأسنان" readonly>
                    <button type="button" class="btn btn-outline-secondary" onclick="openTeethChartForRow(this)" title="اختر الأسنان">
                        <i class="fas fa-tooth"></i>
                    </button>
                </div>
            </td>
            <td class="text-center">
                <button type="button" class="btn btn-sm btn-danger remove-row" onclick="removeServiceRow(this)">
                    <i class="fas fa-trash"></i>
                </button>
            </td>
        </tr>
    `;
    $('#servicesBody').append(newRow);
}

function generateServiceOptions() {
    return serviceOptionsMarkup(null);
}

function updateServicePrice(select) {
    const selectedOption = select.options[select.selectedIndex];
    const price = selectedOption.getAttribute('data-price');
    const row = $(select).closest('tr');
    updateTeethVisibility(row);
    if (price) {
        row.find('.unit-price').val(price);
        calculateRowTotal(row.find('.quantity')[0]);
    } else {
        row.find('.unit-price').val('');
        row.find('.row-total').val('');
    }
}

// إظهار حقل السن في الصف فقط إذا كانت الخدمة المختارة من قسم سني
function updateTeethVisibility(row) {
    const sel = row.find('.service-select').val();
    const svc = servicesData.find(s => String(s.id) === String(sel));
    const isDental = !!svc && DENTAL_DEPTS.includes(parseInt(svc.department_id));
    row.find('.tooth-cell').toggle(isDental);
    if (!isDental) row.find('.js-tooth-input').val('');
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
        subtotal += parseFloat($(this).val()) || 0;
    });
    
    const discountPercentage = parseFloat($('#discount_percentage').val()) || 0;
    const discountAmount = subtotal * (discountPercentage / 100);
    const taxableAmount = subtotal - discountAmount;
    const taxAmount = taxableAmount * (taxRate / 100);
    const totalAmount = taxableAmount + taxAmount;
    
    $('#subtotal').val(subtotal.toFixed(2));
    $('#discount_amount').val(discountAmount.toFixed(2));
    $('#tax_amount').val(taxAmount.toFixed(2));
    $('#total_amount').val(totalAmount.toFixed(2));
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

// دوال خريطة الأسنان (تعمل فقط عند اختيار خدمة من قسم سني)
function renderToothChartByType(toothType = 'permanent') {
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
            document.querySelectorAll('.tooth-type-btn').forEach(b => b.classList.remove('active'));
            this.classList.add('active');
            renderToothChartByType(this.getAttribute('data-type'));
        });
    });
});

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
    return true;
});
</script>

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

<style>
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
.js-tooth-input { min-width:90px; }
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
</style>

<?php include '../../includes/footer.php'; ?>