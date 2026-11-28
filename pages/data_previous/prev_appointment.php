<?php
ob_start();
require_once '../../config/config.php';
require_once '../../includes/functions.php';

if (!hasPermission('data_previous', 'allow_view')) {
    header('Location: ../../unauthorized.php');
    exit;
}

$csrf_token = generateCSRFToken();

function generatePrevVisitNumber($pdo) {
    $year = date('Y');
    $stmt = $pdo->prepare("SELECT visit_number FROM patient_visits WHERE visit_number LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute(["VISIT-{$year}-%"]);
    $row = $stmt->fetch();
    if ($row) {
        $parts = explode('-', $row['visit_number']);
        $num = isset($parts[2]) ? intval($parts[2]) + 1 : 1;
    } else {
        $num = 1;
    }
    return "VISIT-{$year}-" . str_pad($num, 4, '0', STR_PAD_LEFT);
}

function generatePrevInvoiceNumber($pdo) {
    $year = date('Y');
    
    if (function_exists('generateInvoiceNumber')) {
        return generateInvoiceNumber($pdo, 'invoices', 'INV');
    }
    
    $stmt = $pdo->prepare("SELECT invoice_number FROM invoices WHERE invoice_number LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute(["INV-{$year}-%"]);
    $row = $stmt->fetch();
    if ($row) {
        $num = intval(substr($row['invoice_number'], -6)) + 1;
    } else {
        $num = 1;
    }
    return "INV-{$year}-" . str_pad($num, 6, '0', STR_PAD_LEFT);
}

function generatePrevAppointmentNumber($pdo) {
    $year = date('Y');
    $stmt = $pdo->prepare("SELECT appointment_number FROM appointments WHERE appointment_number LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute(["APP-{$year}-%"]);
    $row = $stmt->fetch();
    if ($row) {
        $parts = explode('-', $row['appointment_number']);
        $num = isset($parts[2]) ? intval($parts[2]) + 1 : 1;
    } else {
        $num = 1;
    }
    return "APP-{$year}-" . str_pad($num, 4, '0', STR_PAD_LEFT);
}

if (isset($_GET['action']) && $_GET['action'] === 'search_patients') {
    header('Content-Type: application/json');
    try {
        $term = cleanInput($_GET['term'] ?? '');
        if (strlen($term) < 2) { echo json_encode([]); exit; }
        $search = "%{$term}%";
        $stmt = $pdo->prepare("SELECT id, patient_number, first_name, father_name, last_name, phone FROM patients WHERE (first_name LIKE ? OR father_name LIKE ? OR last_name LIKE ? OR CONCAT(first_name, ' ', COALESCE(father_name,''), ' ', last_name) LIKE ? OR patient_number LIKE ? OR phone LIKE ?) ORDER BY first_name, last_name LIMIT 20");
        $stmt->execute([$search, $search, $search, $search, $search, $search]);
        $results = [];
        while ($row = $stmt->fetch()) {
            $fullName = trim($row['first_name'] . ' ' . ($row['father_name'] ?? '') . ' ' . $row['last_name']);
            $results[] = [
                'id'    => $row['id'],
                'label' => $fullName . ' (' . $row['patient_number'] . ')',
                'value' => $row['patient_number'],
                'phone' => $row['phone'],
            ];
        }
        echo json_encode($results);
    } catch (Exception $e) {
        error_log("search_patients error in prev_appointment: " . $e->getMessage());
        echo json_encode(['error' => true, 'message' => $e->getMessage()]);
    }
    exit;
}

function handlePrevAppointment($pdo, $data, $userId) {
    $required = ['patient_id', 'doctor_id', 'department_id', 'appointment_date'];
    foreach ($required as $f) {
        if (empty($data[$f])) { showMessage('danger', 'جميع الحقول المطلوبة يجب أن لا تكون فارغة.'); return false; }
    }

    $appointmentNumber = generatePrevAppointmentNumber($pdo);
    $visitNumber = generatePrevVisitNumber($pdo);
    $appointmentDate = $data['appointment_date'];

    $pdo->beginTransaction();
    try {
        // Use first service_id from services or default 1
        $firstSvcId = 1;
        if (!empty($data['services']) && is_array($data['services'])) {
            foreach ($data['services'] as $svc) {
                if (!empty($svc['service_id'])) { $firstSvcId = intval($svc['service_id']); break; }
            }
        }
        // 1. Create appointment COMPLETED
        $stmt = $pdo->prepare("INSERT INTO appointments (appointment_number, patient_id, doctor_id, department_id, service_id, appointment_date, appointment_time, appointment_datetime, duration, status, appointment_type, booking_source, notes, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 30, 'COMPLETED', ?, 'APP', ?, ?, NOW())");
        $stmt->execute([
            $appointmentNumber,
            $data['patient_id'],
            $data['doctor_id'],
            $data['department_id'],
            $firstSvcId,
            $appointmentDate,
            '00:00:00',
            $appointmentDate . ' 00:00:00',
            $data['appointment_type'] ?? 'NEW',
            $data['notes'] ?? null,
            $userId,
        ]);
        $appointmentId = $pdo->lastInsertId();

        // 2. Create visit linked to appointment
        $stmt = $pdo->prepare("INSERT INTO patient_visits (visit_number, patient_id, doctor_id, department_id, appointment_id, visit_date, checkin_time, visit_type, status, chief_complaint, notes, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'COMPLETED', ?, ?, ?, NOW())");
        $stmt->execute([
            $visitNumber,
            $data['patient_id'],
            $data['doctor_id'],
            $data['department_id'],
            $appointmentId,
            $appointmentDate,
            $appointmentDate . ' 00:00:00',
            $data['visit_type'] ?? 'APPOINTMENT',
            $data['chief_complaint'] ?? null,
            $data['notes'] ?? null,
            $userId,
        ]);
        $visitId = $pdo->lastInsertId();

        // 3. Process services
        $hasServices = false;
        $invoiceTotal = 0;
        if (!empty($data['services']) && is_array($data['services'])) {
            foreach ($data['services'] as $svc) {
                if (empty($svc['service_id'])) continue;
                $qty = max(1, intval($svc['quantity'] ?? 1));
                $price = floatval($svc['unit_price'] ?? 0);
                $total = $qty * $price;

                $stmt2 = $pdo->prepare("SELECT service_name, service_name_ar FROM services WHERE id = ?");
                $stmt2->execute([$svc['service_id']]);
                $s = $stmt2->fetch();

                $stmt2 = $pdo->prepare("INSERT INTO visit_services (visit_id, service_id, quantity, unit_price, total_price, discount_percentage, discount_amount, final_price, currency, notes, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 0, 0, ?, 'USD', ?, ?, NOW(), NOW())");
                $stmt2->execute([$visitId, $svc['service_id'], $qty, $price, $total, $total, $svc['notes'] ?? null, $userId]);
                $hasServices = true;
                $invoiceTotal += $total;
            }
        }

        // 4. Auto-invoice
        if (!empty($data['create_invoice']) && $hasServices && $invoiceTotal > 0) {
            $invNumber = generatePrevInvoiceNumber($pdo);
            $stmt3 = $pdo->prepare("INSERT INTO invoices (invoice_number, patient_id, visit_id, invoice_date, due_date, subtotal, tax_amount, discount_amount, total_amount, paid_amount, remaining_amount, status, direction, created_by, updated_by, created_at) VALUES (?, ?, ?, ?, DATE_ADD(?, INTERVAL 30 DAY), ?, 0, 0, ?, 0, ?, 'ISSUED', 'INCOMING', ?, ?, NOW())");
            $stmt3->execute([$invNumber, $data['patient_id'], $visitId, $appointmentDate, $appointmentDate, $invoiceTotal, $invoiceTotal, $invoiceTotal, $userId, $userId]);
            $invoiceId = $pdo->lastInsertId();

            $stmt4 = $pdo->prepare("SELECT vs.service_id, vs.quantity, vs.unit_price, vs.total_price, s.service_name, s.service_name_ar FROM visit_services vs JOIN services s ON vs.service_id = s.id WHERE vs.visit_id = ?");
            $stmt4->execute([$visitId]);
            while ($ivs = $stmt4->fetch()) {
                $stmt5 = $pdo->prepare("INSERT INTO invoice_items (invoice_id, service_id, item_description, item_description_ar, quantity, unit_price, total_price, currency, created_by, updated_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, 'USD', ?, ?, NOW())");
                $stmt5->execute([$invoiceId, $ivs['service_id'], $ivs['service_name'], $ivs['service_name_ar'], $ivs['quantity'], $ivs['unit_price'], $ivs['total_price'], $userId, $userId]);
            }
            createDoctorRevenue($pdo, $invoiceId, $visitId);
        }

        // 5. Process uploaded files
        $allowedExts = ['jpg','jpeg','png','gif','pdf','doc','docx','xls','xlsx','txt','zip','rar','7z','dcm','dicom'];
        $uploadDir = dirname(__DIR__, 2) . '/uploads/files/';
        if (!empty($_FILES['visit_files']['name'][0][0])) {
            foreach ($_FILES['visit_files']['name'] as $i => $file) {
                if (empty($file['file'])) continue;
                $single = [
                    'name'     => $file['file'],
                    'tmp_name' => $_FILES['visit_files']['tmp_name'][$i]['file'] ?? '',
                    'size'     => $_FILES['visit_files']['size'][$i]['file'] ?? 0,
                    'type'     => $_FILES['visit_files']['type'][$i]['file'] ?? '',
                    'error'    => UPLOAD_ERR_OK,
                ];
                $v = validateUploadedFile($single, $allowedExts);
                if (!$v['ok']) continue;
                $ext = $v['ext'];
                $origName = basename($file['file']);
                $tmp = $single['tmp_name'];
                if (!$tmp || !file_exists($tmp)) continue;
                $storedName = $visitId . '_' . time() . '_' . $i . '.' . $ext;
                $destPath = $uploadDir . $storedName;
                if (!move_uploaded_file($tmp, $destPath)) continue;

                $relPath = 'uploads/files/' . $storedName;
                $category = $data['visit_files'][$i]['category'] ?? 'IMAGE';
                $desc = $data['visit_files'][$i]['description'] ?? null;
                $mime = $single['type'];
                $size = $single['size'];

                $st = $pdo->prepare("INSERT INTO patient_files (patient_id, visit_id, original_name, stored_name, file_path, file_size, file_type, mime_type, description, uploaded_by, created_by, deleted_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $st->execute([$data['patient_id'], $visitId, $origName, $storedName, $relPath, $size, $ext, $mime, $desc, $userId, $userId, 0]);
            }
        }

        $pdo->commit();

        logAudit($pdo, 'CREATE', 'appointments', $appointmentId, null, ['appointment_number' => $appointmentNumber, 'patient_id' => $data['patient_id'], 'date' => $appointmentDate, 'via' => 'data_previous']);
        $msg = "تم إضافة الموعد السابق رقم {$appointmentNumber} والزيارة رقم {$visitNumber} بنجاح";
        if (!empty($data['create_invoice']) && $hasServices) {
            $msg .= " والفاتورة رقم {$invNumber}";
        }
        showMessage('success', $msg);
        return true;
    } catch (Exception $e) {
        $pdo->rollBack();
        showMessage('danger', 'حدث خطأ: ' . $e->getMessage());
        return false;
    }
}

$formAction = $_POST['form_action'] ?? '';
if ($formAction && verifyCSRFToken($_POST['csrf_token'] ?? '')) {
    if ($formAction === 'add_appointment') {
        handlePrevAppointment($pdo, $_POST, $_SESSION['user_id']);
    }
}

$doctors = $pdo->query("SELECT e.id, e.first_name, e.father_name, e.last_name, e.department_id, d.department_name FROM employees e LEFT JOIN departments d ON e.department_id = d.id WHERE (e.employee_type = 'DOCTOR' OR e.employee_type = 'technician' OR e.employee_type = 'nurse') AND e.employment_status = 'ACTIVE' ORDER BY e.first_name, e.last_name")->fetchAll();
$departments = getDepartments($pdo);
$services = $pdo->query("SELECT id, service_name_ar, price, procedure_duration, department_id FROM services WHERE is_active = 1 ORDER BY service_name_ar")->fetchAll();
?>
<?php require_once '../../includes/header.php'; ?>

<link rel="stylesheet" href="../assets/js/jquery-ui.min.css">
<style>
    .ui-autocomplete {
        max-height: 250px;
        overflow-y: auto;
        z-index: 1050;
        background: #fff;
        border: 1px solid #dee2e6;
        border-radius: 6px;
        box-shadow: 0 4px 16px rgba(0,0,0,0.12);
    }
    .ui-menu-item {
        padding: 10px 14px;
        cursor: pointer;
        border-bottom: 1px solid var(--border-color, #f0f0f0);
        font-size: 14px;
    }
    .ui-menu-item:last-child {
        border-bottom: none;
    }
    .ui-menu-item:hover {
        background: rgba(var(--primary-rgb, 0,102,204), 0.08);
    }
    .ui-menu-item .ui-menu-item-wrapper {
        padding: 0;
    }
    .ui-state-active, .ui-widget-content .ui-state-active {
        background: rgba(var(--primary-rgb, 0,102,204), 0.15) !important;
        border: none !important;
        color: var(--primary, #1a73e8) !important;
        margin: 0;
    }
    .patient-search-result {
        background: var(--card-bg, #f8f9fa);
        border-radius: 5px;
        padding: 10px;
        margin-top: 10px;
    }
    .selected-patient-info {
        background: rgba(var(--success-rgb, 76,175,80), 0.15);
        border: 1px solid rgba(var(--success-rgb, 76,175,80), 0.3);
        border-radius: 5px;
        padding: 10px;
        margin-top: 10px;
    }
    .service-row, .file-row { display:flex; gap:.5rem; align-items:center; margin-bottom:.5rem; flex-wrap:wrap; }
    .service-row select { flex:2; min-width:150px; }
    .service-row input[type="number"] { flex:0 0 90px; }
    .btn-remove-service, .btn-remove-file { flex-shrink:0; }
    @media(max-width:768px) {
        .service-row, .file-row { flex-direction:column; align-items:stretch; }
        .service-row select { min-width:100%; }
        .service-row input[type="number"] { flex:1; }
        .file-row input, .file-row select { width:100%; }
    }
</style>

<div class="dashboard-content mt-4">
    <div class="container-fluid">

        <div class="row">
            <div class="col-md-8">
                <div class="form-card role-card card-item">
                    <div class="card-item-header">
                        <h5 class="mb-0"><i class="fas fa-calendar-plus text-primary ms-2"></i>بيانات الموعد السابق</h5>
                    </div>
                    <div class="card-item-body">
                        <form method="POST" id="appointmentForm" enctype="multipart/form-data">
                            <input type="hidden" name="form_action" value="add_appointment">
                            <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">

                            <div class="mb-3">
                                <label for="patient_name" class="form-label">المريض *</label>
                                <input type="text" class="form-control" id="patient_name"
                                       placeholder="ابحث باسم المريض" autocomplete="off" required>
                                <input type="hidden" id="patient_id" name="patient_id" required>
                                <div id="patient_search_result" class="mt-2"></div>
                                <div class="form-text text-muted">
                                    <i class="fas fa-info-circle"></i> ابدأ بكتابة اسم المريض (حرفين على الأقل) للبحث
                                </div>
                            </div>

                            <div class="row">
                                <div class="col-md-6 mb-3">
                                    <label for="doctor_id" class="form-label">الطبيب *</label>
                                    <select class="form-select" id="doctor_id" name="doctor_id" required>
                                        <option value="">اختر الطبيب</option>
                                        <?php foreach ($doctors as $doctor): ?>
                                            <option value="<?php echo $doctor['id']; ?>" data-department-id="<?php echo $doctor['department_id']; ?>">
                                                <?php echo htmlspecialchars($doctor['first_name']) . ' ' . htmlspecialchars($doctor['father_name']) . ' ' . htmlspecialchars($doctor['last_name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="col-md-6 mb-3">
                                    <label for="department_id" class="form-label">القسم *</label>
                                    <select class="form-select" id="department_id" name="department_id" required>
                                        <option value="">اختر القسم</option>
                                        <?php foreach ($departments as $department): ?>
                                            <option value="<?php echo $department['id']; ?>">
                                                <?php echo htmlspecialchars($department['department_name']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div class="col-md-6 mb-3">
                                    <label for="appointment_date" class="form-label">تاريخ الموعد *</label>
                                    <input type="date" class="form-control" id="appointment_date" name="appointment_date" required>
                                </div>

                                <div class="col-md-6 mb-3">
                                    <label for="appointment_type" class="form-label">نوع الموعد</label>
                                    <select class="form-select" id="appointment_type" name="appointment_type">
                                        <option value="NEW">جديد</option>
                                        <option value="FOLLOW_UP">متابعة</option>
                                        <option value="CHECKUP">فحص</option>
                                        <option value="EMERGENCY">طوارئ</option>
                                    </select>
                                </div>

                                <div class="col-md-6 mb-3">
                                    <label for="chief_complaint" class="form-label">الشكوى الرئيسية</label>
                                    <textarea class="form-control" id="chief_complaint" name="chief_complaint" rows="2"></textarea>
                                </div>

                                <div class="col-md-6 mb-3">
                                    <label for="notes" class="form-label">ملاحظات</label>
                                    <textarea class="form-control" id="notes" name="notes" rows="2"></textarea>
                                </div>

                                <div class="col-12 mb-3">
                                    <label class="form-label">الخدمات المنفذة</label>
                                    <div id="services-container">
                                        <div class="service-row">
                                            <select name="services[0][service_id]" class="form-select" style="flex:2;min-width:150px;">
                                                <option value="">اختر خدمة</option>
                                                <?php foreach ($services as $s): ?>
                                                <option value="<?php echo $s['id']; ?>" data-price="<?php echo $s['price'] ?? 0; ?>" data-department-id="<?php echo $s['department_id']; ?>"><?php echo htmlspecialchars($s['service_name_ar']); ?> (<?php echo $s['procedure_duration']; ?> دقيقة)</option>
                                                <?php endforeach; ?>
                                            </select>
                                            <input type="number" name="services[0][quantity]" class="form-control" placeholder="الكمية" value="1" min="1" style="width:80px">
                                            <input type="number" name="services[0][unit_price]" class="form-control svc-price" placeholder="السعر" step="0.01" min="0" style="width:110px">
                                            <button type="button" class="btn btn-outline-danger btn-sm btn-remove-service" title="حذف"><i class="fas fa-times"></i></button>
                                        </div>
                                    </div>
                                    <button type="button" id="add-service-row" class="btn btn-outline-primary btn-sm mt-2"><i class="fas fa-plus me-1"></i>إضافة خدمة</button>
                                </div>

                                    <div class="col-12 mb-3">
                                        <div class="form-check">
                                            <input type="checkbox" name="create_invoice" id="create_invoice" class="form-check-input" value="1">
                                            <label class="form-check-label" for="create_invoice">إنشاء فاتورة مرتبطة بالزيارة (يتطلب وجود خدمات)</label>
                                        </div>
                                        <small class="text-muted d-block mt-1">يتم إنشاء فاتورة مرتبطة بالزيارة (يتطلب وجود خدمات)</small>
                                    </div>

                                    <div class="col-12 mb-3">
                                        <label class="form-label">الملفات المرفقة <small class="text-muted">(اختياري)</small></label>
                                        <div id="files-container">
                                            <div class="file-row d-flex gap-2 mb-2 align-items-start">
                                                <input type="file" name="visit_files[0][file]" class="form-control" style="flex:2;min-width:120px" accept="image/*,.dcm,.dicom,.pdf,.doc,.docx,.xls,.xlsx,.zip,.rar,.7z">
                                                <select name="visit_files[0][category]" class="form-select" style="flex:0 0 120px">
                                                    <option value="IMAGE">صورة</option>
                                                    <option value="DICOM">DICOM</option>
                                                    <option value="SCAN">Scan</option>
                                                    <option value="DOCUMENT">مستند</option>
                                                    <option value="OTHER">أخرى</option>
                                                </select>
                                                <input type="text" name="visit_files[0][description]" class="form-control" placeholder="وصف" style="flex:1;min-width:80px">
                                                <button type="button" class="btn btn-outline-danger btn-sm btn-remove-file" title="حذف"><i class="fas fa-times"></i></button>
                                            </div>
                                        </div>
                                        <button type="button" id="add-file-row" class="btn btn-outline-primary btn-sm mt-1"><i class="fas fa-plus me-1"></i>إضافة ملف</button>
                                    </div>
                            </div>

                            <div class="d-flex gap-2 mt-3">
                                <button type="submit" class="btn btn-primary"><i class="fas fa-save me-2"></i>حفظ الموعد والزيارة</button>
                                <a href="<?php echo BASE_URL; ?>/pages/data_previous/data_previous.php" class="btn btn-light">إلغاء</a>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <div class="col-md-4">
                <div class="card shadow-sm">
                    <div class="card-header bg-info text-white">
                        <h6 class="card-title mb-0">معلومات مهمة</h6>
                    </div>
                    <div class="card-body">
                        <div class="alert alert-info">
                            <h6><i class="fas fa-info-circle me-2"></i>تعليمات:</h6>
                            <ul class="mb-0 ps-3">
                                <li>الحقول المميزة بـ * إجبارية</li>
                                <li>سيتم إنشاء الموعد بحالة مكتمل وزيارة مرتبطة تلقائياً</li>
                                <li>يمكن إضافة الخدمات المنفذة مع الكمية والسعر</li>
                                <li>عند تفعيل "إنشاء فاتورة" سيتم إنشاء فاتورة تلقائياً</li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
$(document).ready(function() {
    $("#patient_name").autocomplete({
        source: function(request, response) {
            if (request.term.length < 2) {
                response([]);
                return;
            }
            $.ajax({
                url: "?action=search_patients",
                type: "GET",
                dataType: "json",
                data: { term: request.term },
                success: function(data) {
                    if (data && data.length > 0 && !data.error) {
                        response(data);
                    } else {
                        response([{ label: "لا توجد نتائج", value: "", id: null }]);
                    }
                },
                error: function(jqXHR, status, error) {
                    console.error("AJAX Error:", status, error, jqXHR.responseText);
                    response([{ label: "خطأ: " + (jqXHR.responseText || "اتصال"), value: "", id: null }]);
                }
            });
        },
        minLength: 2,
        open: function() {
            var $input = $(this);
            var $widget = $input.autocomplete("widget");
            var pos = $input.offset();
            var h = $input.outerHeight();
            $widget.css({
                width: $input.outerWidth() + "px",
                top: (pos.top + h) + "px",
                left: pos.left + "px",
                right: "auto"
            });
        },
        select: function(event, ui) {
            if (ui.item.id) {
                $("#patient_id").val(ui.item.id);
                $("#patient_search_result").html(`
                    <div class="selected-patient-info">
                        <i class="fas fa-check-circle text-success me-2"></i>
                        <strong>تم اختيار المريض:</strong> ${ui.item.label}
                        <button type="button" class="btn btn-sm btn-link float-end" onclick="clearPatientSelection()">
                            <i class="fas fa-times"></i> تغيير
                        </button>
                    </div>
                `);
                $("#patient_name").val(ui.item.label);
            } else {
                $("#patient_id").val('');
                $("#patient_search_result").html('');
            }
            return false;
        }
    });

    window.clearPatientSelection = function() {
        $("#patient_id").val('');
        $("#patient_name").val('');
        $("#patient_search_result").html('');
        $("#patient_name").focus();
    };

    function filterAllServiceRows(deptId) {
        $('.service-row select').each(function() {
            var $select = $(this);
            var currentVal = $select.val();
            $select.find('option').each(function() {
                if ($(this).val() === '') return;
                if (!deptId || $(this).data('department-id') == deptId) {
                    $(this).show();
                } else {
                    $(this).hide();
                }
            });
            if (currentVal) {
                var $selected = $select.find('option[value="' + currentVal + '"]');
                if ($selected.length && $selected.css('display') === 'none') {
                    $select.val('');
                }
            }
        });
    }

    $('#doctor_id').on('change', function() {
        var deptId = $(this).find('option:selected').data('department-id');
        if (deptId) {
            $('#department_id').val(deptId);
        } else {
            $('#department_id').val('');
        }
        filterAllServiceRows(deptId);
    });

    $('#department_id').on('change', function() {
        filterAllServiceRows($(this).val());
    });

    var svcIndex = 1;
    $('#add-service-row').on('click', function() {
        var row = $('.service-row').first().clone();
        row.find('select, input').each(function() {
            var name = $(this).attr('name');
            if (name) $(this).attr('name', name.replace(/\[\d+\]/, '[' + svcIndex + ']'));
            if ($(this).is('select')) $(this).val('');
            else $(this).val($(this).attr('placeholder') === 'الكمية' ? '1' : '');
        });
        svcIndex++;
        row.appendTo('#services-container');
        var deptId = $('#department_id').val();
        if (deptId) {
            row.find('select option').each(function() {
                if ($(this).val() === '') return;
                $(this).toggle($(this).data('department-id') == deptId);
            });
        }
    });

    $(document).on('click', '.btn-remove-service', function() {
        if ($('.service-row').length > 1) $(this).closest('.service-row').remove();
    });

    $(document).on('change', '.service-row select', function() {
        var $opt = $(this).find('option:selected');
        var price = $opt.data('price');
        if (price) $(this).closest('.service-row').find('.svc-price').val(price);
    });

    var fileIndex = 1;
    $('#add-file-row').on('click', function() {
        var row = $('.file-row').first().clone();
        row.find('input, select, textarea').each(function() {
            var name = $(this).attr('name');
            if (name) $(this).attr('name', name.replace(/\[\d+\]/, '[' + fileIndex + ']'));
            if ($(this).is('input[type="file"]')) $(this).val('');
            else if ($(this).is('select')) $(this).val('IMAGE');
            else $(this).val('');
        });
        fileIndex++;
        row.appendTo('#files-container');
    });

    $(document).on('click', '.btn-remove-file', function() {
        if ($('.file-row').length > 1) $(this).closest('.file-row').remove();
    });
});
</script>

<?php include '../../includes/footer.php'; ob_end_flush(); ?>