<?php
// pages/prescriptions/prescriptions.php
require_once '../../config/config.php';

if (!isset($_SESSION['user_id'])) {
    echo "<script>window.location.href = '../../auth/login.php';</script>";
    exit;
}

if (!hasPermission('prescriptions', 'allow_view') && !hasPermission('medical_records', 'allow_view')) {
    echo "<script>window.location.href = '../../unauthorized.php';</script>";
    exit;
}

function getMedicationsList($pdo) {
    try {
        $stmt = $pdo->query("SELECT id, medication_code, medication_name_ar, medication_name, dosage_form, strength, unit, instructions_ar FROM medications WHERE is_active = 1 ORDER BY medication_name_ar");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }
}

function generatePrescriptionNumber($pdo) {
    $year = date('Y');
    $stmt = $pdo->prepare("SELECT prescription_number FROM prescriptions WHERE prescription_number LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute(["RX-{$year}-%"]);
    $lastPrescription = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($lastPrescription) {
        $lastNumber = intval(substr($lastPrescription['prescription_number'], -4));
        $newNumber = str_pad($lastNumber + 1, 4, '0', STR_PAD_LEFT);
    } else {
        $newNumber = '0001';
    }
    return "RX-{$year}-{$newNumber}";
}

$action = $_GET['action'] ?? 'list';
$prescriptionId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$recordId = isset($_GET['record_id']) ? (int)$_GET['record_id'] : 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = cleanInput($_POST);
    $action = $data['action'] ?? $action;
    try {
        switch ($action) {
            case 'add_prescription':
                handleAddPrescription($pdo, $data, $recordId);
                break;
            case 'edit_prescription':
                handleEditPrescription($pdo, $data, isset($_POST['prescription_id']) ? (int)$_POST['prescription_id'] : $prescriptionId);
                break;
        }
    } catch (Exception $e) {
        showMessage('error', 'حدث خطأ: ');
        echo "<script>window.location.href = 'prescriptions.php';</script>";
        exit;
    }
}

function handleAddPrescription($pdo, $data, $recordId) {
    try {
        $pdo->beginTransaction();

        $recordStmt = $pdo->prepare("SELECT patient_id, doctor_id FROM medical_records WHERE id = ?");
        $recordStmt->execute([$recordId]);
        $record = $recordStmt->fetch(PDO::FETCH_ASSOC);

        if (!$record) {
            showMessage('error', 'السجل الطبي غير موجود');
            echo "<script>window.location.href = 'prescriptions.php';</script>";
            exit;
        }

        if (!canEditResource('medical_record', (int)$recordId)) {
            $pdo->rollBack();
            showMessage('error', 'لا تملك صلاحية التعديل على هذا السجل الطبي');
            echo "<script>window.location.href = 'prescriptions.php';</script>";
            exit;
        }

        $prescriptionNumber = generatePrescriptionNumber($pdo);

        $prescStmt = $pdo->prepare("
            INSERT INTO prescriptions (
                prescription_number, medical_record_id, patient_id, doctor_id,
                prescription_date, diagnosis, notes, status, expiry_date, created_by
            ) VALUES (
                :prescription_number, :medical_record_id, :patient_id, :doctor_id,
                :prescription_date, :diagnosis, :notes, :status, :expiry_date, :created_by
            )
        ");

        $result = $prescStmt->execute([
            ':prescription_number' => $prescriptionNumber,
            ':medical_record_id' => $recordId,
            ':patient_id' => $record['patient_id'],
            ':doctor_id' => $record['doctor_id'],
            ':prescription_date' => $data['prescription_date'] ?? date('Y-m-d'),
            ':diagnosis' => $data['diagnosis'] ?? null,
            ':notes' => $data['notes'] ?? null,
            ':status' => 'ACTIVE',
            ':expiry_date' => $data['expiry_date'] ?? date('Y-m-d', strtotime('+6 months')),
            ':created_by' => $_SESSION['user_id']
        ]);

        if ($result) {
            $prescriptionId = $pdo->lastInsertId();

            if (!empty($data['items']) && is_array($data['items'])) {
                $itemStmt = $pdo->prepare("
                    INSERT INTO prescription_items (
                        prescription_id, medication_id, medication_name, dosage,
                        frequency, duration, route, quantity, instructions, refills, substitution_allowed
                    ) VALUES (
                        :prescription_id, :medication_id, :medication_name, :dosage,
                        :frequency, :duration, :route, :quantity, :instructions, :refills, :substitution_allowed
                    )
                ");

                foreach ($data['items'] as $item) {
                    $medicationName = '';
                    $medicationId = null;

                    if (!empty($item['medication_id']) && $item['medication_id'] != 'other') {
                        $medicationId = $item['medication_id'];
                        $medStmt = $pdo->prepare("SELECT medication_name_ar FROM medications WHERE id = ?");
                        $medStmt->execute([$medicationId]);
                        $med = $medStmt->fetch(PDO::FETCH_ASSOC);
                        $medicationName = $med['medication_name_ar'] ?? '';
                    } else if (!empty($item['medication_name'])) {
                        $medicationName = $item['medication_name'];
                    }

                    if (empty($medicationName)) continue;

                    $itemStmt->execute([
                        ':prescription_id' => $prescriptionId,
                        ':medication_id' => $medicationId,
                        ':medication_name' => $medicationName,
                        ':dosage' => $item['dosage'] ?? '',
                        ':frequency' => $item['frequency'] ?? '',
                        ':duration' => !empty($item['duration']) ? $item['duration'] : null,
                        ':route' => $item['route'] ?? 'PO',
                        ':quantity' => isset($item['quantity']) ? (int)$item['quantity'] : 1,
                        ':instructions' => !empty($item['instructions']) ? $item['instructions'] : null,
                        ':refills' => isset($item['refills']) ? (int)$item['refills'] : 0,
                        ':substitution_allowed' => isset($item['substitution_allowed']) ? (int)$item['substitution_allowed'] : 1
                    ]);
                }
            }

            $pdo->commit();
            showMessage('success', 'تم إضافة الوصفة الطبية بنجاح');
            echo "<script>window.location.href = 'prescriptions.php?action=view&id=" . $prescriptionId . "';</script>";
            exit;
        }
    } catch (PDOException $e) {
        $pdo->rollBack();
        error_log("Error in handleAddPrescription: " . $e->getMessage());
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        echo "<script>window.location.href = 'prescriptions.php?action=add&record_id=" . $recordId . "';</script>";
        exit;
    }
}

function handleEditPrescription($pdo, $data, $prescriptionId) {
    if (!canEditResource('prescription', (int)$prescriptionId)) {
        showMessage('error', 'لا تملك صلاحية تعديل هذه الوصفة الطبية');
        echo "<script>window.location.href = 'prescriptions.php';</script>";
        exit;
    }

    try {
        $pdo->beginTransaction();

        $prescStmt = $pdo->prepare("
            UPDATE prescriptions SET
                prescription_date = :prescription_date,
                expiry_date = :expiry_date,
                status = :status,
                diagnosis = :diagnosis,
                notes = :notes,
                refills_allowed = :refills_allowed,
                updated_by = :updated_by,
                updated_at = NOW()
            WHERE id = :id
        ");

        $result = $prescStmt->execute([
            ':prescription_date' => $data['prescription_date'] ?? date('Y-m-d'),
            ':expiry_date' => $data['expiry_date'] ?? null,
            ':status' => $data['status'] ?? 'ACTIVE',
            ':diagnosis' => $data['diagnosis'] ?? null,
            ':notes' => $data['notes'] ?? null,
            ':refills_allowed' => $data['refills_allowed'] ?? 0,
            ':updated_by' => $_SESSION['user_id'],
            ':id' => $prescriptionId
        ]);

        if ($result) {
            $deleteStmt = $pdo->prepare("DELETE FROM prescription_items WHERE prescription_id = ?");
            $deleteStmt->execute([$prescriptionId]);

            if (!empty($data['items']) && is_array($data['items'])) {
                $itemStmt = $pdo->prepare("
                    INSERT INTO prescription_items (
                        prescription_id, medication_id, medication_name, dosage,
                        frequency, duration, route, quantity, instructions, refills, substitution_allowed
                    ) VALUES (
                        :prescription_id, :medication_id, :medication_name, :dosage,
                        :frequency, :duration, :route, :quantity, :instructions, :refills, :substitution_allowed
                    )
                ");

                foreach ($data['items'] as $item) {
                    $medicationName = '';
                    $medicationId = null;

                    if (!empty($item['medication_id']) && $item['medication_id'] != 'other') {
                        $medicationId = $item['medication_id'];
                        $medStmt = $pdo->prepare("SELECT medication_name_ar FROM medications WHERE id = ?");
                        $medStmt->execute([$medicationId]);
                        $med = $medStmt->fetch(PDO::FETCH_ASSOC);
                        $medicationName = $med['medication_name_ar'] ?? '';
                    } else if (!empty($item['medication_name'])) {
                        $medicationName = $item['medication_name'];
                    }

                    if (empty($medicationName)) continue;

                    $itemStmt->execute([
                        ':prescription_id' => $prescriptionId,
                        ':medication_id' => $medicationId,
                        ':medication_name' => $medicationName,
                        ':dosage' => $item['dosage'] ?? '',
                        ':frequency' => $item['frequency'] ?? '',
                        ':duration' => !empty($item['duration']) ? $item['duration'] : null,
                        ':route' => $item['route'] ?? 'PO',
                        ':quantity' => isset($item['quantity']) ? (int)$item['quantity'] : 1,
                        ':instructions' => !empty($item['instructions']) ? $item['instructions'] : null,
                        ':refills' => isset($item['refills']) ? (int)$item['refills'] : 0,
                        ':substitution_allowed' => isset($item['substitution_allowed']) ? (int)$item['substitution_allowed'] : 1
                    ]);
                }
            }

            $recordStmt = $pdo->prepare("SELECT medical_record_id FROM prescriptions WHERE id = ?");
            $recordStmt->execute([$prescriptionId]);
            $record = $recordStmt->fetch(PDO::FETCH_ASSOC);
            $recordId = $record['medical_record_id'] ?? 0;

            $pdo->commit();
            showMessage('success', 'تم تحديث الوصفة الطبية بنجاح');
            echo "<script>window.location.href = 'prescriptions.php?action=view&id=" . $prescriptionId . "';</script>";
            exit;
        }
    } catch (PDOException $e) {
        $pdo->rollBack();
        error_log("Error in handleEditPrescription: " . $e->getMessage());
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        echo "<script>window.location.href = 'prescriptions.php?action=edit&id=" . $prescriptionId . "';</script>";
        exit;
    }
}

include '../../includes/header.php';
?>

<div class="container-fluid" dir="rtl">

<?php
switch ($action) {
    case 'add':
    case 'add_prescription':
        showAddPrescriptionForm($pdo, $recordId);
        break;
    case 'edit':
    case 'edit_prescription':
        showEditPrescriptionForm($pdo, $prescriptionId);
        break;
    case 'view':
    case 'view_prescription':
        showPrescriptionDetails($pdo, $prescriptionId);
        break;
    case 'prescriptions':
    default:
        showPrescriptionsList($pdo);
        break;
}
?>



<?php
function showAddPrescriptionForm($pdo, $recordId) {
    if (!$recordId) {
        ?>
        <div class="container mt-5">
            <div class="alert alert-danger text-center shadow-sm" style="max-width: 500px; margin: 0 auto;">
                <i class="fas fa-exclamation-triangle fa-3x mb-3"></i>
                <h4 class="alert-heading">خطأ</h4>
                <p>معرف السجل الطبي غير صالح</p>
                <hr>
                <a href="prescriptions.php" class="btn btn-primary">
                    <i class="fas fa-arrow-right ms-2"></i>العودة إلى القائمة
                </a>
            </div>
        </div>
        <?php
        return;
    }

    $stmt = $pdo->prepare("
        SELECT mr.*, 
               p.first_name, p.last_name, p.patient_number,
               CONCAT(d.first_name, ' ', d.last_name) as doctor_name
        FROM medical_records mr
        LEFT JOIN patients p ON mr.patient_id = p.id
        LEFT JOIN employees d ON mr.doctor_id = d.id
        WHERE mr.id = ?
    ");
    $stmt->execute([$recordId]);
    $record = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$record) {
        ?>
        <div class="container mt-5">
            <div class="alert alert-danger text-center shadow-sm" style="max-width: 500px; margin: 0 auto;">
                <i class="fas fa-exclamation-triangle fa-3x mb-3"></i>
                <h4 class="alert-heading">خطأ</h4>
                <p>السجل الطبي غير موجود</p>
                <hr>
                <a href="prescriptions.php" class="btn btn-primary">
                    <i class="fas fa-arrow-right ms-2"></i>العودة إلى القائمة
                </a>
            </div>
        </div>
        <?php
        return;
    }

    $medicationsStmt = $pdo->prepare("
        SELECT id, medication_code, medication_name_ar, medication_name, 
               dosage_form, strength, unit, instructions_ar
        FROM medications 
        WHERE is_active = 1 
        ORDER BY medication_name_ar
    ");
    $medicationsStmt->execute();
    $medications = $medicationsStmt->fetchAll(PDO::FETCH_ASSOC);

    $medicationsJson = json_encode($medications, JSON_UNESCAPED_UNICODE);
    ?>


    <div class="alert alert-info mb-4">
        <div class="d-flex align-items-center">
            <i class="fas fa-user-circle fa-3x ms-3"></i>
            <div>
                <h6 class="mb-1">معلومات المريض</h6>
                <div class="row">
                    <div class="col-md-4">
                        <strong>الاسم:</strong> <?php echo htmlspecialchars($record['first_name'] . ' ' . $record['last_name']); ?>
                    </div>
                    <div class="col-md-4">
                        <strong>رقم المريض:</strong> <?php echo htmlspecialchars($record['patient_number']); ?>
                    </div>
                    <div class="col-md-4">
                        <strong>الطبيب:</strong> <?php echo htmlspecialchars($record['doctor_name']); ?>
                    </div>
                    <div class="col-md-4 mt-2">
                        <strong>رقم السجل:</strong> <?php echo htmlspecialchars($record['record_number']); ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="medical-record-card">
        <div class="card-body">
            <form method="POST" id="prescriptionForm">
                <input type="hidden" name="action" value="add_prescription">
                <input type="hidden" name="record_id" value="<?php echo $recordId; ?>">

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">تاريخ الوصفة</label>
                        <input type="date" class="form-control" name="prescription_date" value="<?php echo date('Y-m-d'); ?>" required>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">تاريخ الانتهاء</label>
                        <input type="date" class="form-control" name="expiry_date" value="<?php echo date('Y-m-d', strtotime('+6 months')); ?>">
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label">التشخيص</label>
                    <textarea class="form-control" name="diagnosis" rows="2" placeholder="التشخيص المرتبط بالوصفة..."></textarea>
                </div>

                <div class="mb-3">
                    <label class="form-label">ملاحظات عامة</label>
                    <textarea class="form-control" name="notes" rows="2" placeholder="ملاحظات إضافية للوصفة..."></textarea>
                </div>

                <div class="section-title mt-4 mb-3">
                    <i class="fas fa-pills ms-2"></i>
                    عناصر الوصفة
                    <button type="button" class="btn btn-sm btn-primary ms-2" onclick="addMedicationItem()">
                        <i class="fas fa-plus"></i> إضافة دواء
                    </button>
                </div>

                <div id="medicationsContainer">
                    <div class="alert alert-info text-center" id="emptyAlert">
                        <i class="fas fa-info-circle"></i> لا توجد أدوية مضافة. اضغط على "إضافة دواء" لإضافة الأدوية.
                    </div>
                </div>

                <hr class="my-4">

                <div class="d-flex justify-content-end gap-2">
                    <a href="prescriptions.php" class="btn btn-secondary">إلغاء</a>
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-save ms-2"></i>حفظ الوصفة
                    </button>
                </div>
            </form>
        </div>
    </div>



    <script>
    var medicationsList = <?php echo $medicationsJson; ?>;
    var medicationIndex = 0;

    function escapeHtml(text) {
        if (!text) return '';
        var div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }

    function addMedicationItem() {
        var container = document.getElementById('medicationsContainer');
        var emptyAlert = document.getElementById('emptyAlert');
        if (emptyAlert) emptyAlert.style.display = 'none';

        var index = medicationIndex++;

        var options = '<option value="">-- اختر دواء من القائمة --</option>';

        for (var i = 0; i < medicationsList.length; i++) {
            var med = medicationsList[i];
            var displayName = med.medication_name_ar || med.medication_name;
            if (med.strength) {
                displayName += ' (' + med.strength + ' ' + (med.unit || '') + ')';
            }

            options += '<option value="' + med.id + '" ' +
                'data-name="' + escapeHtml(med.medication_name_ar || med.medication_name) + '" ' +
                'data-strength="' + escapeHtml(med.strength || '') + '" ' +
                'data-unit="' + escapeHtml(med.unit || '') + '" ' +
                'data-instructions="' + escapeHtml(med.instructions_ar || '') + '">' +
                escapeHtml(displayName) + '</option>';
        }

        options += '<option value="other">+ إضافة دواء جديد (يدوياً)</option>';

        var html = `
            <div class="medication-item" id="med-item-${index}">
                <div class="row">
                    <div class="col-md-10">
                        <label class="form-label small fw-bold">الدواء</label>
                        <select class="form-select" id="med-select-${index}" onchange="toggleMedicationInput(${index})">
                            ${options}
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small">&nbsp;</label>
                        <button type="button" class="btn btn-danger btn-sm w-100" onclick="removeMedicationItem(${index})">
                            <i class="fas fa-trash"></i> حذف
                        </button>
                    </div>
                </div>

                <div id="manual-input-${index}" class="manual-input" style="display: none;">
                    <div class="row">
                        <div class="col-12">
                            <label class="form-label small">اسم الدواء <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="items[${index}][medication_name]" placeholder="أدخل اسم الدواء">
                        </div>
                    </div>
                </div>

                <div class="row mt-2">
                    <div class="col-md-3">
                        <label class="form-label small">الجرعة</label>
                        <input type="text" class="form-control" name="items[${index}][dosage]" placeholder="مثال: 500مغ">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small">التكرار</label>
                        <input type="text" class="form-control" name="items[${index}][frequency]" placeholder="مثال: كل 8 ساعات">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small">المدة</label>
                        <input type="text" class="form-control" name="items[${index}][duration]" placeholder="مثال: 7 أيام">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small">الكمية</label>
                        <input type="number" class="form-control" name="items[${index}][quantity]" value="1" min="1">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small">طريقة الاستخدام</label>
                        <select class="form-select" name="items[${index}][route]">
                            <option value="PO">فموي</option>
                            <option value="TOP">موضعي</option>
                            <option value="IV">وريدي</option>
                            <option value="IM">عضلي</option>
                            <option value="SC">تحت الجلد</option>
                        </select>
                    </div>
                </div>

                <div class="row mt-2">
                    <div class="col-12">
                        <label class="form-label small">تعليمات إضافية</label>
                        <input type="text" class="form-control" name="items[${index}][instructions]" placeholder="تعليمات خاصة للمريض...">
                    </div>
                </div>

                <div id="med-info-${index}" class="medication-info" style="display: none;">
                    <i class="fas fa-info-circle"></i> <span id="med-info-text-${index}"></span>
                </div>

                <input type="hidden" name="items[${index}][medication_id]" id="med-id-${index}" value="">
            </div>
        `;

        container.insertAdjacentHTML('beforeend', html);
    }

    function toggleMedicationInput(index) {
        var select = document.getElementById('med-select-' + index);
        if (!select) return;

        var manualDiv = document.getElementById('manual-input-' + index);
        var medInfo = document.getElementById('med-info-' + index);
        var medInfoText = document.getElementById('med-info-text-' + index);
        var medIdInput = document.getElementById('med-id-' + index);
        var dosageInput = document.querySelector(`input[name="items[${index}][dosage]"]`);

        if (select.value === 'other') {
            if (manualDiv) manualDiv.style.display = 'block';
            if (medInfo) medInfo.style.display = 'none';
            if (medIdInput) medIdInput.value = 'other';
            if (dosageInput) { dosageInput.disabled = false; dosageInput.value = ''; }
        } else if (select.value && select.value !== '') {
            if (manualDiv) manualDiv.style.display = 'none';

            var selectedOption = select.options[select.selectedIndex];
            var medName = selectedOption.dataset.name || '';
            var strength = selectedOption.dataset.strength || '';
            var unit = selectedOption.dataset.unit || '';
            var instructions = selectedOption.dataset.instructions || '';

            if (medIdInput) medIdInput.value = select.value;

            var infoText = medName;
            if (strength) infoText += ' - ' + strength + ' ' + unit;
            if (instructions) infoText += '<br>📋 ' + instructions;

            if (medInfoText) medInfoText.innerHTML = infoText;
            if (medInfo) medInfo.style.display = 'block';

            if (dosageInput && strength) {
                dosageInput.value = strength + ' ' + unit;
                dosageInput.disabled = true;
            } else if (dosageInput) {
                dosageInput.disabled = false;
            }
        } else {
            if (manualDiv) manualDiv.style.display = 'none';
            if (medInfo) medInfo.style.display = 'none';
            if (medIdInput) medIdInput.value = '';
            if (dosageInput) dosageInput.disabled = false;
        }
    }

    function removeMedicationItem(index) {
        var item = document.getElementById('med-item-' + index);
        if (item) item.remove();

        var container = document.getElementById('medicationsContainer');
        var items = container.querySelectorAll('.medication-item');
        if (items.length === 0) {
            var emptyAlert = document.getElementById('emptyAlert');
            if (emptyAlert) emptyAlert.style.display = 'block';
        }
    }

    document.getElementById('prescriptionForm').addEventListener('submit', function(e) {
        var items = document.querySelectorAll('.medication-item');
        var hasValidItems = false;

        for (var i = 0; i < items.length; i++) {
            var select = items[i].querySelector('select[id^="med-select-"]');
            var manualDiv = items[i].querySelector('.manual-input');
            var manualInput = null;

            if (manualDiv && manualDiv.style.display !== 'none') {
                manualInput = manualDiv.querySelector('input[name*="[medication_name]"]');
                if (manualInput && manualInput.value.trim() !== '') {
                    hasValidItems = true;
                    break;
                }
            } else if (select && select.value && select.value !== 'other' && select.value !== '') {
                hasValidItems = true;
                break;
            }
        }

        if (!hasValidItems) {
            alert('يرجى إضافة دواء واحد على الأقل');
            e.preventDefault();
            return false;
        }

        return true;
    });

    document.addEventListener('DOMContentLoaded', function() {
        addMedicationItem();
    });
    </script>
    <?php
}

function showEditPrescriptionForm($pdo, $prescriptionId) {
    if (empty($prescriptionId) || !is_numeric($prescriptionId) || $prescriptionId <= 0) {
        ?>
        <div class="container mt-5">
            <div class="alert alert-warning text-center shadow-sm" style="max-width: 600px; margin: 50px auto;">
                <div class="mb-3"><i class="fas fa-prescription-bottle fa-4x text-warning"></i></div>
                <h4 class="alert-heading">معرف الوصفة غير صالح</h4>
                <p>الرجاء التأكد من رقم الوصفة</p>
                <hr>
                <div class="mt-3">
                    <a href="prescriptions.php" class="btn btn-primary me-2"><i class="fas fa-arrow-right ms-2"></i>الرئيسية</a>
                    <a href="prescriptions.php?action=prescriptions" class="btn btn-success"><i class="fas fa-prescription ms-2"></i>عرض جميع الوصفات</a>
                </div>
            </div>
        </div>
        <?php
        return;
    }

    try {
        $stmt = $pdo->prepare("
            SELECT p.*, 
                   mr.record_number,
                   p2.first_name, p2.last_name, p2.patient_number,
                   CONCAT(d.first_name, ' ', d.last_name) as doctor_name
            FROM prescriptions p
            LEFT JOIN medical_records mr ON p.medical_record_id = mr.id
            LEFT JOIN patients p2 ON p.patient_id = p2.id
            LEFT JOIN employees d ON p.doctor_id = d.id
            WHERE p.id = ?
        ");
        $stmt->execute([$prescriptionId]);
        $prescription = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$prescription) {
            ?>
            <div class="container mt-5">
                <div class="alert alert-warning text-center shadow-sm" style="max-width: 600px; margin: 50px auto;">
                    <div class="mb-3"><i class="fas fa-search fa-4x text-warning"></i></div>
                    <h4 class="alert-heading">الوصفة غير موجودة</h4>
                    <p>لا توجد وصفة طبية بالرقم <strong class="text-danger"><?php echo htmlspecialchars($prescriptionId); ?></strong></p>
                    <hr>
                    <div class="mt-3">
                        <a href="prescriptions.php" class="btn btn-primary me-2"><i class="fas fa-arrow-right ms-2"></i>الرئيسية</a>
                        <a href="prescriptions.php?action=prescriptions" class="btn btn-success"><i class="fas fa-prescription ms-2"></i>عرض جميع الوصفات</a>
                    </div>
                </div>
            </div>
            <?php
            return;
        }

        $itemsStmt = $pdo->prepare("SELECT * FROM prescription_items WHERE prescription_id = ?");
        $itemsStmt->execute([$prescriptionId]);
        $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

        $medications = getMedicationsList($pdo);
        ?>


        <div class="medical-record-card">
            <div class="card-body">
                <div class="alert alert-info mb-4">
                    <div class="d-flex align-items-center">
                        <i class="fas fa-user-circle fa-3x ms-3"></i>
                        <div>
                            <h6 class="mb-1">معلومات المريض</h6>
                            <div class="row">
                                <div class="col-md-4"><strong>الاسم:</strong> <?php echo htmlspecialchars($prescription['first_name'] . ' ' . $prescription['last_name']); ?></div>
                                <div class="col-md-4"><strong>رقم المريض:</strong> <?php echo htmlspecialchars($prescription['patient_number']); ?></div>
                                <div class="col-md-4"><strong>الطبيب:</strong> <?php echo htmlspecialchars($prescription['doctor_name']); ?></div>
                            </div>
                        </div>
                    </div>
                </div>

                <form method="POST" onsubmit="return validateForm()">
                    <input type="hidden" name="action" value="edit_prescription">
                    <input type="hidden" name="prescription_id" value="<?php echo $prescriptionId; ?>">

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">تاريخ الوصفة</label>
                            <input type="date" class="form-control" name="prescription_date" value="<?php echo $prescription['prescription_date']; ?>" required>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">تاريخ الانتهاء</label>
                            <input type="date" class="form-control" name="expiry_date" value="<?php echo $prescription['expiry_date']; ?>">
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">الحالة</label>
                            <select class="form-select" name="status">
                                <option value="ACTIVE" <?php echo $prescription['status'] == 'ACTIVE' ? 'selected' : ''; ?>>نشطة</option>
                                <option value="COMPLETED" <?php echo $prescription['status'] == 'COMPLETED' ? 'selected' : ''; ?>>مكتملة</option>
                                <option value="CANCELLED" <?php echo $prescription['status'] == 'CANCELLED' ? 'selected' : ''; ?>>ملغية</option>
                                <option value="EXPIRED" <?php echo $prescription['status'] == 'EXPIRED' ? 'selected' : ''; ?>>منتهية</option>
                            </select>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">عدد مرات التجديد المسموح</label>
                            <input type="number" class="form-control" name="refills_allowed" value="<?php echo $prescription['refills_allowed']; ?>" min="0">
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">التشخيص</label>
                        <textarea class="form-control" name="diagnosis" rows="2"><?php echo htmlspecialchars($prescription['diagnosis'] ?? ''); ?></textarea>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">ملاحظات</label>
                        <textarea class="form-control" name="notes" rows="2"><?php echo htmlspecialchars($prescription['notes'] ?? ''); ?></textarea>
                    </div>

                    <div class="section-title mt-4 mb-3">
                        <i class="fas fa-pills ms-2"></i>
                        عناصر الوصفة
                        <button type="button" class="btn btn-sm btn-primary ms-2" onclick="addPrescriptionItem()">
                            <i class="fas fa-plus"></i> إضافة دواء
                        </button>
                    </div>

                    <div id="prescriptionItems">
                        <?php if (empty($items)): ?>
                        <div class="alert alert-info text-center">
                            <i class="fas fa-info-circle"></i> لا توجد أدوية مضافة.
                        </div>
                        <?php else: ?>
                            <?php foreach ($items as $index => $item): ?>
                            <div class="prescription-item-row border rounded p-3 mb-3 bg-light" id="item-<?php echo $index; ?>">
                                <div class="row">
                                    <div class="col-md-3 mb-2">
                                        <label class="form-label">الدواء</label>
                                        <select class="form-select medication-select" name="items[<?php echo $index; ?>][medication_id]" onchange="fillMedicationDetails(this, <?php echo $index; ?>)">
                                            <option value="">اختر دواء</option>
                                            <?php foreach ($medications as $med): ?>
                                            <option value="<?php echo $med['id']; ?>" 
                                                    data-name="<?php echo htmlspecialchars($med['medication_name'] ?? $med['medication_name']); ?>"
                                                    data-dosage="<?php echo htmlspecialchars($med['strength'] ?? ''); ?>"
                                                    data-instructions="<?php echo htmlspecialchars($med['instructions_ar'] ?? $med['instructions'] ?? ''); ?>"
                                                    <?php echo ($item['medication_id'] == $med['id']) ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($med['medication_name'] ?? $med['medication_name']); ?>
                                            </option>
                                            <?php endforeach; ?>
                                            <option value="other">أخرى (إدخال يدوي)</option>
                                        </select>
                                    </div>
                                    <div class="col-md-2 mb-2">
                                        <label class="form-label">اسم الدواء</label>
                                        <input type="text" class="form-control" name="items[<?php echo $index; ?>][medication_name]" 
                                               value="<?php echo htmlspecialchars($item['medication_name']); ?>" placeholder="اسم الدواء">
                                    </div>
                                    <div class="col-md-2 mb-2">
                                        <label class="form-label">الجرعة</label>
                                        <input type="text" class="form-control" name="items[<?php echo $index; ?>][dosage]" 
                                               value="<?php echo htmlspecialchars($item['dosage']); ?>" placeholder="مثال: 500مغ">
                                    </div>
                                    <div class="col-md-2 mb-2">
                                        <label class="form-label">التكرار</label>
                                        <input type="text" class="form-control" name="items[<?php echo $index; ?>][frequency]" 
                                               value="<?php echo htmlspecialchars($item['frequency']); ?>" placeholder="مثال: كل 8 ساعات">
                                    </div>
                                    <div class="col-md-2 mb-2">
                                        <label class="form-label">المدة</label>
                                        <input type="text" class="form-control" name="items[<?php echo $index; ?>][duration]" 
                                               value="<?php echo htmlspecialchars($item['duration'] ?? ''); ?>" placeholder="مثال: 7 أيام">
                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-md-2 mb-2">
                                        <label class="form-label">الكمية</label>
                                        <input type="number" class="form-control" name="items[<?php echo $index; ?>][quantity]" value="<?php echo $item['quantity']; ?>" min="1">
                                    </div>
                                    <div class="col-md-2 mb-2">
                                        <label class="form-label">طريقة الاستخدام</label>
                                        <select class="form-select" name="items[<?php echo $index; ?>][route]">
                                            <option value="PO" <?php echo ($item['route'] ?? 'PO') == 'PO' ? 'selected' : ''; ?>>فموي</option>
                                            <option value="TOP" <?php echo ($item['route'] ?? '') == 'TOP' ? 'selected' : ''; ?>>موضعي</option>
                                            <option value="IV" <?php echo ($item['route'] ?? '') == 'IV' ? 'selected' : ''; ?>>وريدي</option>
                                            <option value="IM" <?php echo ($item['route'] ?? '') == 'IM' ? 'selected' : ''; ?>>عضلي</option>
                                            <option value="SC" <?php echo ($item['route'] ?? '') == 'SC' ? 'selected' : ''; ?>>تحت الجلد</option>
                                        </select>
                                    </div>
                                    <div class="col-md-2 mb-2">
                                        <label class="form-label">إعادة الصرف</label>
                                        <input type="number" class="form-control" name="items[<?php echo $index; ?>][refills]" value="<?php echo $item['refills']; ?>" min="0">
                                    </div>
                                    <div class="col-md-4 mb-2">
                                        <label class="form-label">تعليمات</label>
                                        <input type="text" class="form-control" name="items[<?php echo $index; ?>][instructions]" 
                                               value="<?php echo htmlspecialchars($item['instructions'] ?? ''); ?>" placeholder="تعليمات إضافية">
                                    </div>
                                    <div class="col-md-2 mb-2 d-flex align-items-end">
                                        <button type="button" class="btn btn-danger" onclick="removePrescriptionItem(<?php echo $index; ?>)">
                                            <i class="fas fa-trash"></i>
                                        </button>
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>

                    <hr class="my-4">

                    <div class="d-flex justify-content-end gap-2">
                        <a href="prescriptions.php" class="btn btn-secondary">إلغاء</a>
                        <button type="submit" class="btn btn-primary">
                            <i class="fas fa-save ms-2"></i>حفظ التعديلات
                        </button>
                    </div>
                </form>
            </div>
        </div>

        <script>
        var itemCount = <?php echo count($items); ?>;

        function addPrescriptionItem() {
            var container = document.getElementById('prescriptionItems');
            var index = itemCount++;
            var html = `
                <div class="prescription-item-row border rounded p-3 mb-3 bg-light" id="item-\${index}">
                    <div class="row">
                        <div class="col-md-3 mb-2">
                            <label class="form-label">الدواء</label>
                            <select class="form-select medication-select" name="items[\${index}][medication_id]" onchange="fillMedicationDetails(this, \${index})">
                                <option value="">اختر دواء</option>
                                <?php foreach ($medications as $med): ?>
                                <option value="<?php echo $med['id']; ?>" 
                                        data-name="<?php echo htmlspecialchars($med['medication_name'] ?? $med['medication_name']); ?>"
                                        data-dosage="<?php echo htmlspecialchars($med['strength'] ?? ''); ?>"
                                        data-instructions="<?php echo htmlspecialchars($med['instructions_ar'] ?? $med['instructions'] ?? ''); ?>">
                                    <?php echo htmlspecialchars($med['medication_name'] ?? $med['medication_name']); ?>
                                </option>
                                <?php endforeach; ?>
                                <option value="other">أخرى (إدخال يدوي)</option>
                            </select>
                        </div>
                        <div class="col-md-2 mb-2">
                            <label class="form-label">اسم الدواء</label>
                            <input type="text" class="form-control" name="items[\${index}][medication_name]" placeholder="اسم الدواء">
                        </div>
                        <div class="col-md-2 mb-2">
                            <label class="form-label">الجرعة</label>
                            <input type="text" class="form-control" name="items[\${index}][dosage]" placeholder="مثال: 500مغ">
                        </div>
                        <div class="col-md-2 mb-2">
                            <label class="form-label">التكرار</label>
                            <input type="text" class="form-control" name="items[\${index}][frequency]" placeholder="مثال: كل 8 ساعات">
                        </div>
                        <div class="col-md-2 mb-2">
                            <label class="form-label">المدة</label>
                            <input type="text" class="form-control" name="items[\${index}][duration]" placeholder="مثال: 7 أيام">
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-2 mb-2">
                            <label class="form-label">الكمية</label>
                            <input type="number" class="form-control" name="items[\${index}][quantity]" value="1" min="1">
                        </div>
                        <div class="col-md-2 mb-2">
                            <label class="form-label">طريقة الاستخدام</label>
                            <select class="form-select" name="items[\${index}][route]">
                                <option value="PO">فموي</option>
                                <option value="TOP">موضعي</option>
                                <option value="IV">وريدي</option>
                                <option value="IM">عضلي</option>
                                <option value="SC">تحت الجلد</option>
                            </select>
                        </div>
                        <div class="col-md-2 mb-2">
                            <label class="form-label">إعادة الصرف</label>
                            <input type="number" class="form-control" name="items[\${index}][refills]" value="0" min="0">
                        </div>
                        <div class="col-md-4 mb-2">
                            <label class="form-label">تعليمات</label>
                            <input type="text" class="form-control" name="items[\${index}][instructions]" placeholder="تعليمات إضافية">
                        </div>
                        <div class="col-md-2 mb-2 d-flex align-items-end">
                            <button type="button" class="btn btn-danger" onclick="removePrescriptionItem(\${index})">
                                <i class="fas fa-trash"></i>
                            </button>
                        </div>
                    </div>
                </div>
            `;
            container.insertAdjacentHTML('beforeend', html);
        }

        function removePrescriptionItem(index) {
            var item = document.getElementById('item-' + index);
            if (item) item.remove();
        }

        function fillMedicationDetails(select, index) {
            var selected = select.options[select.selectedIndex];
            var row = document.getElementById('item-' + index);
            if (!row) return;

            var medicationNameInput = row.querySelector('input[name="items[' + index + '][medication_name]"]');
            var dosageInput = row.querySelector('input[name="items[' + index + '][dosage]"]');
            var instructionsInput = row.querySelector('input[name="items[' + index + '][instructions]"]');

            if (select.value === 'other') {
                medicationNameInput.disabled = false;
                dosageInput.disabled = false;
                instructionsInput.disabled = false;
                medicationNameInput.value = '';
                dosageInput.value = '';
                instructionsInput.value = '';
            } else if (selected.value) {
                var name = selected.dataset.name || '';
                var dosage = selected.dataset.dosage || '';
                var instructions = selected.dataset.instructions || '';
                medicationNameInput.value = name;
                dosageInput.value = dosage;
                instructionsInput.value = instructions;
                medicationNameInput.disabled = true;
                dosageInput.disabled = true;
                instructionsInput.disabled = true;
            }
        }

        function validateForm() {
            var items = document.querySelectorAll('.prescription-item-row');
            var hasValidItems = false;
            for (var i = 0; i < items.length; i++) {
                var medicationName = items[i].querySelector('input[name*="[medication_name]"]');
                var medicationSelect = items[i].querySelector('select[name*="[medication_id]"]');
                if (medicationSelect && medicationSelect.value && medicationSelect.value !== 'other') {
                    hasValidItems = true; break;
                } else if (medicationName && medicationName.value.trim() !== '') {
                    hasValidItems = true; break;
                }
            }
            if (!hasValidItems) {
                alert('يرجى إضافة دواء واحد على الأقل');
                return false;
            }
            return true;
        }
        </script>
        <?php
    } catch (PDOException $e) {
        error_log("Error in showEditPrescriptionForm: " . $e->getMessage());
        ?>
        <div class="container mt-5">
            <div class="alert alert-danger text-center" style="max-width: 500px; margin: 0 auto;">
                <i class="fas fa-database fa-3x mb-3"></i>
                <h4 class="alert-heading">خطأ في قاعدة البيانات</h4>
                <hr>
                <a href="prescriptions.php" class="btn btn-primary"><i class="fas fa-arrow-right ms-2"></i>العودة</a>
            </div>
        </div>
        <?php
    }
}

function showPrescriptionDetails($pdo, $prescriptionId) {
    if (empty($prescriptionId) || !is_numeric($prescriptionId) || $prescriptionId <= 0) {
        ?>
        <div class="container mt-5">
            <div class="alert alert-warning text-center shadow-sm" style="max-width: 600px; margin: 50px auto;">
                <div class="mb-3"><i class="fas fa-prescription-bottle fa-4x text-warning"></i></div>
                <h4 class="alert-heading">لم يتم تحديد وصفة صالحة</h4>
                <hr>
                <div class="mt-3">
                    <a href="prescriptions.php" class="btn btn-primary me-2"><i class="fas fa-arrow-right ms-2"></i>الرئيسية</a>
                    <a href="prescriptions.php?action=prescriptions" class="btn btn-success"><i class="fas fa-prescription ms-2"></i>عرض جميع الوصفات</a>
                </div>
            </div>
        </div>
        <?php
        return;
    }

    try {
        $stmt = $pdo->prepare("
            SELECT p.*, 
                   mr.record_number,
                   p2.first_name, p2.last_name, p2.patient_number,
                   CONCAT(d.first_name, ' ', d.last_name) as doctor_name
            FROM prescriptions p
            LEFT JOIN medical_records mr ON p.medical_record_id = mr.id
            LEFT JOIN patients p2 ON p.patient_id = p2.id
            LEFT JOIN employees d ON p.doctor_id = d.id
            WHERE p.id = ?
        ");
        $stmt->execute([$prescriptionId]);
        $prescription = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$prescription) {
            ?>
            <div class="container mt-5">
                <div class="alert alert-warning text-center shadow-sm" style="max-width: 600px; margin: 50px auto;">
                    <div class="mb-3"><i class="fas fa-search fa-4x text-warning"></i></div>
                    <h4 class="alert-heading">الوصفة غير موجودة</h4>
                    <p>لا توجد وصفة طبية بالرقم <strong class="text-danger"><?php echo htmlspecialchars((string)$prescriptionId); ?></strong></p>
                    <hr>
                    <div class="mt-3">
                        <a href="prescriptions.php" class="btn btn-primary me-2"><i class="fas fa-arrow-right ms-2"></i>الرئيسية</a>
                        <a href="prescriptions.php?action=prescriptions" class="btn btn-success"><i class="fas fa-prescription ms-2"></i>جميع الوصفات</a>
                    </div>
                </div>
            </div>
            <?php
            return;
        }

        $itemsStmt = $pdo->prepare("SELECT * FROM prescription_items WHERE prescription_id = ? ORDER BY id");
        $itemsStmt->execute([$prescriptionId]);
        $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);
        ?>


        <div class="row">
            <div class="col-md-8">
                <div class="medical-record-card mb-4">
                    <div class="card-body">
                        <div class="alert alert-info mb-4">
                            <div class="d-flex align-items-center">
                                <i class="fas fa-user-circle fa-3x ms-3"></i>
                                <div>
                                    <h6 class="mb-1">معلومات المريض</h6>
                                    <div class="row">
                                        <div class="col-md-4"><strong>الاسم:</strong> <?php echo htmlspecialchars(($prescription['first_name'] ?? '') . ' ' . ($prescription['last_name'] ?? '')); ?></div>
                                        <div class="col-md-4"><strong>رقم المريض:</strong> <?php echo htmlspecialchars($prescription['patient_number'] ?? ''); ?></div>
                                        <div class="col-md-4"><strong>رقم السجل:</strong> <?php echo htmlspecialchars($prescription['record_number'] ?? ''); ?></div>
                                        <div class="col-md-4 mt-2"><strong>الطبيب:</strong> <?php echo htmlspecialchars($prescription['doctor_name'] ?? ''); ?></div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="row mb-4">
                            <div class="col-md-6"><strong>تاريخ الوصفة:</strong><div><?php echo formatDate($prescription['prescription_date'] ?? ''); ?></div></div>
                            <div class="col-md-6"><strong>تاريخ الانتهاء:</strong><div><?php echo formatDate($prescription['expiry_date'] ?? ''); ?></div></div>
                        </div>

                        <?php if (!empty($prescription['diagnosis'])): ?>
                        <div class="section-title"><i class="fas fa-stethoscope ms-2"></i>التشخيص</div>
                        <div class="mb-4 p-3 bg-light rounded"><?php echo nl2br(htmlspecialchars($prescription['diagnosis'] ?? '')); ?></div>
                        <?php endif; ?>

                        <div class="section-title"><i class="fas fa-pills ms-2"></i>الأدوية الموصوفة (<?php echo count($items); ?>)</div>

                        <?php if (empty($items)): ?>
                        <div class="alert alert-warning text-center"><i class="fas fa-exclamation-triangle"></i> لا توجد أدوية مضافة</div>
                        <?php else: ?>
                            <?php foreach ($items as $item): ?>
                            <div class="prescription-item">
                                <div class="d-flex justify-content-between align-items-start">
                                    <div class="flex-grow-1">
                                        <div class="d-flex align-items-center mb-2">
                                            <i class="fas fa-capsules text-primary me-2"></i>
                                            <span class="medication-name fw-bold fs-5"><?php echo htmlspecialchars($item['medication_name'] ?? 'دواء غير محدد'); ?></span>
                                            <span class="system-badge info ms-2"><?php echo htmlspecialchars($item['dosage'] ?? ''); ?></span>
                                        </div>
                                        <div class="row mt-2">
                                            <div class="col-md-6"><small class="text-muted"><i class="fas fa-clock me-1"></i><?php echo htmlspecialchars($item['frequency'] ?? ''); ?><?php if (!empty($item['duration'])): ?> - لمدة <?php echo htmlspecialchars($item['duration']); ?><?php endif; ?></small></div>
                                            <div class="col-md-6"><small class="text-muted"><i class="fas fa-pills me-1"></i>الكمية: <?php echo (int)($item['quantity'] ?? 0); ?><?php if (($item['refills'] ?? 0) > 0): ?> | إعادة صرف: <?php echo (int)($item['refills']); ?> مرة<?php endif; ?></small></div>
                                        </div>
                                        <?php if (!empty($item['instructions'])): ?>
                                        <div class="medication-instructions mt-2"><i class="fas fa-info-circle text-info me-1"></i><small><?php echo htmlspecialchars($item['instructions']); ?></small></div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        <?php endif; ?>

                        <?php if (!empty($prescription['notes'])): ?>
                        <div class="section-title mt-4"><i class="fas fa-comment ms-2"></i>ملاحظات إضافية</div>
                        <div class="mb-4 p-3 bg-light rounded"><?php echo nl2br(htmlspecialchars($prescription['notes'] ?? '')); ?></div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="col-md-4">
                <div class="medical-record-card mb-4">
                    <div class="card-body">
                        <div class="section-title"><i class="fas fa-info-circle ms-2"></i>معلومات إضافية</div>
                        <div class="mb-2">
                            <strong>الحالة:</strong>
                            <div><?php $statusBadges = ['ACTIVE' => 'system-badge active', 'COMPLETED' => 'system-badge disabled', 'CANCELLED' => 'system-badge inactive', 'EXPIRED' => 'system-badge pending']; $statusTexts = ['ACTIVE' => 'نشطة', 'COMPLETED' => 'مكتملة', 'CANCELLED' => 'ملغية', 'EXPIRED' => 'منتهية']; $status = $prescription['status'] ?? 'ACTIVE'; ?><span class="<?php echo $statusBadges[$status] ?? 'system-badge disabled'; ?>"><?php echo $statusTexts[$status] ?? $status; ?></span></div>
                        </div>
                        <div class="mb-2"><strong>عدد الأدوية:</strong><div><?php echo count($items); ?> دواء</div></div>
                        <div class="mb-2"><strong>التجديد المسموح:</strong><div><?php echo (int)($prescription['refills_allowed'] ?? 0); ?> مرة</div></div>
                        <div class="mb-2"><strong>التجديد المستخدم:</strong><div><?php echo (int)($prescription['refills_used'] ?? 0); ?> مرة</div></div>
                        <div class="mb-2"><strong>تاريخ الإنشاء:</strong><div><?php echo formatDateTime($prescription['created_at'] ?? ''); ?></div></div>
                        <?php if (($prescription['updated_at'] ?? '') != ($prescription['created_at'] ?? '')): ?>
                        <div class="mb-2"><strong>آخر تحديث:</strong><div><?php echo formatDateTime($prescription['updated_at'] ?? ''); ?></div></div>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="medical-record-card">
                    <div class="card-body">
                        <div class="section-title"><i class="fas fa-print ms-2"></i>إجراءات</div>
                        <div class="d-grid gap-2">
                            <button onclick="window.print()" class="btn btn-secondary"><i class="fas fa-print ms-2"></i>طباعة الوصفة</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <?php
    } catch (PDOException $e) {
        error_log("Error in showPrescriptionDetails: " . $e->getMessage());
        ?>
        <div class="container mt-5">
            <div class="alert alert-danger text-center" style="max-width: 500px; margin: 0 auto;">
                <i class="fas fa-database fa-3x mb-3"></i>
                <h4 class="alert-heading">خطأ في قاعدة البيانات</h4>
                <hr>
                <a href="prescriptions.php" class="btn btn-primary"><i class="fas fa-arrow-right ms-2"></i>العودة</a>
            </div>
        </div>
        <?php
    }
}

function showPrescriptionsList($pdo) {
    $search = $_GET['search'] ?? '';
    $patient = isset($_GET['patient']) ? (int)$_GET['patient'] : 0;
    $status = $_GET['status'] ?? '';
    $dateFrom = $_GET['date_from'] ?? '';
    $dateTo = $_GET['date_to'] ?? '';

    $whereConditions = ["1=1"];
    $params = [];

    // تصفية حسب الملكية: غير المعفاين يرون وصفاتهم فقط (+ التراثية بلا مالك)
    $scope = resourcePermissions()->scopeWhereSql('prescription', 'p');
    if ($scope !== null && $scope['sql'] !== '1=1') {
        $whereConditions[] = $scope['sql'];
        $params = array_merge($params, $scope['params']);
    }

    if (!empty($search)) {
        $whereConditions[] = "(p.prescription_number LIKE :search OR pat.first_name LIKE :search OR pat.last_name LIKE :search OR pat.patient_number LIKE :search)";
        $params[':search'] = "%$search%";
    }

    if (!empty($patient)) {
        $whereConditions[] = "p.patient_id = :patient";
        $params[':patient'] = $patient;
    }

    if (!empty($status)) {
        $whereConditions[] = "p.status = :status";
        $params[':status'] = $status;
    }

    if (!empty($dateFrom)) {
        $whereConditions[] = "p.prescription_date >= :date_from";
        $params[':date_from'] = $dateFrom;
    }

    if (!empty($dateTo)) {
        $whereConditions[] = "p.prescription_date <= :date_to";
        $params[':date_to'] = $dateTo;
    }

    $whereClause = implode(' AND ', $whereConditions);

    $sql = "
        SELECT p.*, 
               pat.first_name, pat.last_name, pat.patient_number,
               CONCAT(d.first_name, ' ', d.last_name) as doctor_name,
               (SELECT COUNT(*) FROM prescription_items WHERE prescription_id = p.id) as items_count
        FROM prescriptions p
        LEFT JOIN patients pat ON p.patient_id = pat.id
        LEFT JOIN employees d ON p.doctor_id = d.id
        WHERE $whereClause
        ORDER BY p.prescription_date DESC, p.id DESC
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $prescriptions = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $patientsStmt = $pdo->query("SELECT id, first_name, last_name, patient_number FROM patients ORDER BY first_name, last_name");
    $patients = $patientsStmt->fetchAll(PDO::FETCH_ASSOC);
    ?>


    <div class="form-card mb-4">
        <div class="card-item-body">
            <form method="GET" action="?" class="row g-3">
                <input type="hidden" name="action" value="prescriptions">
                <div class="col-md-3">
                    <div class="search-box">
                        <input type="text" class="form-control" name="search" placeholder="بحث برقم الوصفة أو اسم المريض..." value="<?php echo htmlspecialchars($search); ?>">
                        <i class="fas fa-search search-icon"></i>
                    </div>
                </div>
                <div class="col-md-2">
                    <select class="form-select" name="patient">
                        <option value="">جميع المرضى</option>
                        <?php foreach ($patients as $pat): ?>
                        <option value="<?php echo $pat['id']; ?>" <?php echo $patient == $pat['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($pat['first_name'] . ' ' . $pat['last_name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <select class="form-select" name="status">
                        <option value="">جميع الحالات</option>
                        <option value="ACTIVE" <?php echo $status === 'ACTIVE' ? 'selected' : ''; ?>>نشطة</option>
                        <option value="COMPLETED" <?php echo $status === 'COMPLETED' ? 'selected' : ''; ?>>مكتملة</option>
                        <option value="CANCELLED" <?php echo $status === 'CANCELLED' ? 'selected' : ''; ?>>ملغية</option>
                        <option value="EXPIRED" <?php echo $status === 'EXPIRED' ? 'selected' : ''; ?>>منتهية</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <input type="date" class="form-control" name="date_from" placeholder="من تاريخ" value="<?php echo $dateFrom; ?>">
                </div>
                <div class="col-md-2">
                    <input type="date" class="form-control" name="date_to" placeholder="إلى تاريخ" value="<?php echo $dateTo; ?>">
                </div>
                <div class="col-md-1">
                    <button type="submit" class="btn btn-outline-primary w-100"><i class="fas fa-filter"></i></button>
                </div>
            </form>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-hover">
                    <thead class="table-light">
                        <tr>
                            <th>رقم الوصفة</th>
                            <th>المريض</th>
                            <th>الطبيب</th>
                            <th>التاريخ</th>
                            <th>عدد الأدوية</th>
                            <th>الحالة</th>
                            <th>الإجراءات</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($prescriptions)): ?>
                        <tr>
                            <td colspan="7" class="text-center text-muted py-4">
                                <i class="fas fa-prescription fa-3x mb-3"></i><br>لا توجد وصفات طبية
                            </td>
                        </tr>
                        <?php else: ?>
                            <?php foreach ($prescriptions as $presc): ?>
                            <tr>
                                <td><strong><?php echo htmlspecialchars($presc['prescription_number']); ?></strong></td>
                                <td><?php echo htmlspecialchars($presc['first_name'] . ' ' . $presc['last_name']); ?><br><small class="text-muted"><?php echo htmlspecialchars($presc['patient_number']); ?></small></td>
                                <td><?php echo htmlspecialchars($presc['doctor_name']); ?></td>
                                <td><?php echo formatDate($presc['prescription_date']); ?></td>
                                <td><span class="system-badge info"><?php echo $presc['items_count']; ?> دواء</span></td>
                                <td><?php $statusBadges = ['ACTIVE' => 'system-badge active', 'COMPLETED' => 'system-badge disabled', 'CANCELLED' => 'system-badge inactive', 'EXPIRED' => 'system-badge pending']; $statusTexts = ['ACTIVE' => 'نشطة', 'COMPLETED' => 'مكتملة', 'CANCELLED' => 'ملغية', 'EXPIRED' => 'منتهية']; ?><span class="<?php echo $statusBadges[$presc['status']] ?? 'system-badge disabled'; ?>"><?php echo $statusTexts[$presc['status']] ?? $presc['status']; ?></span></td>
                                <td>
                                    <div class="action-buttons">
                                        <a href="prescriptions.php?action=view&id=<?php echo $presc['id']; ?>" class="action-btn view-btn" title="عرض"><i class="fas fa-eye"></i></a>
                                        <?php if (hasPermission('prescriptions', 'allow_edit') && (resourceBypassesAll('prescription') || canEditResource('prescription', (int)$presc['id']))): ?>
                                        <a href="prescriptions.php?action=edit&id=<?php echo $presc['id']; ?>" class="action-btn edit-btn" title="تعديل"><i class="fas fa-edit"></i></a>
                                        <?php endif; ?>
                                        <button onclick="window.print()" class="action-btn" title="طباعة"><i class="fas fa-print"></i></button>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php
}
?>

</div>

<?php include '../../includes/footer.php'; ?>
