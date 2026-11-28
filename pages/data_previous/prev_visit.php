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
    $month = date('m');
    
    // استخدام دالة generateInvoiceNumber إذا متاحة
    if (function_exists('generateInvoiceNumber')) {
        return generateInvoiceNumber($pdo, 'invoices', 'INV');
    }
    
    // Fallback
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
            $results[] = ['id' => $row['id'], 'label' => $fullName . ' (' . $row['patient_number'] . ')', 'value' => $row['patient_number'], 'phone' => $row['phone']];
        }
        echo json_encode($results);
    } catch (Exception $e) { error_log("search_patients: " . $e->getMessage()); echo json_encode([]); }
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'search_entities') {
    header('Content-Type: application/json');
    $type = $_GET['entity_type'] ?? '';
    $term = cleanInput($_GET['term'] ?? '');
    if (strlen($term) < 2) { echo json_encode([]); exit; }
    try {
        $results = [];
        switch ($type) {
            case 'appointment':
                $stmt = $pdo->prepare("SELECT a.id, a.appointment_number, a.appointment_date, a.appointment_time, a.status, CONCAT(p.first_name,' ',COALESCE(p.father_name,''),' ',p.last_name) as patient_name FROM appointments a JOIN patients p ON a.patient_id = p.id WHERE a.appointment_number LIKE ? OR CONCAT(p.first_name,' ',p.last_name) LIKE ? ORDER BY a.appointment_date DESC LIMIT 20");
                $stmt->execute(["%{$term}%", "%{$term}%"]);
                while ($r = $stmt->fetch()) $results[] = ['id' => $r['id'], 'label' => "{$r['appointment_number']} - {$r['patient_name']} ({$r['appointment_date']})", 'detail' => "الموعد: {$r['appointment_date']} - الحالة: {$r['status']}"];
                break;
            case 'visit':
                $stmt = $pdo->prepare("SELECT v.id, v.visit_number, v.visit_date, v.status, CONCAT(p.first_name,' ',COALESCE(p.father_name,''),' ',p.last_name) as patient_name FROM patient_visits v JOIN patients p ON v.patient_id = p.id WHERE v.visit_number LIKE ? OR CONCAT(p.first_name,' ',p.last_name) LIKE ? ORDER BY v.visit_date DESC LIMIT 20");
                $stmt->execute(["%{$term}%", "%{$term}%"]);
                while ($r = $stmt->fetch()) $results[] = ['id' => $r['id'], 'label' => "{$r['visit_number']} - {$r['patient_name']} ({$r['visit_date']})", 'detail' => "التاريخ: {$r['visit_date']} - الحالة: {$r['status']}"];
                break;
            case 'patient':
                $stmt = $pdo->prepare("SELECT id, patient_number, CONCAT(first_name,' ',COALESCE(father_name,''),' ',last_name) as name, phone FROM patients WHERE patient_number LIKE ? OR CONCAT(first_name,' ',last_name) LIKE ? OR phone LIKE ? ORDER BY first_name LIMIT 20");
                $stmt->execute(["%{$term}%", "%{$term}%", "%{$term}%"]);
                while ($r = $stmt->fetch()) $results[] = ['id' => $r['id'], 'label' => "{$r['patient_number']} - {$r['name']}", 'detail' => "رقم الملف: {$r['patient_number']}"];
                break;
            case 'invoice':
                $stmt = $pdo->prepare("SELECT i.id, i.invoice_number, i.invoice_date, i.total_amount, i.status, CONCAT(p.first_name,' ',COALESCE(p.father_name,''),' ',p.last_name) as patient_name FROM invoices i JOIN patients p ON i.patient_id = p.id WHERE i.invoice_number LIKE ? OR CONCAT(p.first_name,' ',p.last_name) LIKE ? ORDER BY i.invoice_date DESC LIMIT 20");
                $stmt->execute(["%{$term}%", "%{$term}%"]);
                while ($r = $stmt->fetch()) $results[] = ['id' => $r['id'], 'label' => "{$r['invoice_number']} - {$r['patient_name']} ({$r['total_amount']}$)", 'detail' => "التاريخ: {$r['invoice_date']} - الحالة: {$r['status']} - المبلغ: {$r['total_amount']}"];
                break;
            case 'receivable':
                $stmt = $pdo->prepare("SELECT r.id, r.receipt_number, r.payment_date, r.amount_paid, r.invoice_id, i.invoice_number, CONCAT(p.first_name,' ',COALESCE(p.father_name,''),' ',p.last_name) as patient_name FROM receivables r LEFT JOIN invoices i ON r.invoice_id = i.id JOIN patients p ON r.patient_id = p.id WHERE r.receipt_number LIKE ? OR CONCAT(p.first_name,' ',p.last_name) LIKE ? ORDER BY r.payment_date DESC LIMIT 20");
                $stmt->execute(["%{$term}%", "%{$term}%"]);
                while ($r = $stmt->fetch()) $results[] = ['id' => $r['id'], 'label' => "{$r['receipt_number']} - {$r['patient_name']} ({$r['amount_paid']}$)", 'detail' => "التاريخ: {$r['payment_date']} - المبلغ: {$r['amount_paid']} - الفاتورة: {$r['invoice_number']}"];
                break;
        }
        echo json_encode($results);
    } catch (Exception $e) { error_log("search_entities: " . $e->getMessage()); echo json_encode([]); }
    exit;
}

function handlePrevVisit($pdo, $data, $userId) {
    $required = ['patient_id', 'doctor_id', 'department_id', 'visit_date'];
    foreach ($required as $f) {
        if (empty($data[$f])) { showMessage('danger', 'جميع الحقول المطلوبة يجب أن لا تكون فارغة.'); return false; }
    }

    $visitNumber = generatePrevVisitNumber($pdo);
    $visitDate = $data['visit_date'];

    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare("INSERT INTO patient_visits (visit_number, patient_id, doctor_id, department_id, visit_date, checkin_time, visit_type, status, chief_complaint, notes, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
        $stmt->execute([
            $visitNumber,
            $data['patient_id'],
            $data['doctor_id'],
            $data['department_id'],
            $visitDate,
            $visitDate . ' 00:00:00',
            $data['visit_type'] ?? 'WALK_IN',
            $data['status'] ?? 'CHECKED_IN',
            $data['chief_complaint'] ?? null,
            $data['notes'] ?? null,
            $userId,
        ]);
        $visitId = $pdo->lastInsertId();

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
                $nameAr = $s ? $s['service_name_ar'] : '';

                $stmt2 = $pdo->prepare("INSERT INTO visit_services (visit_id, service_id, quantity, unit_price, total_price, discount_percentage, discount_amount, final_price, currency, notes, created_by, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 0, 0, ?, 'USD', ?, ?, NOW(), NOW())");
                $stmt2->execute([$visitId, $svc['service_id'], $qty, $price, $total, $total, $svc['notes'] ?? null, $userId]);
                $hasServices = true;
                $invoiceTotal += $total;
            }
        }

        if (!empty($data['create_invoice']) && $hasServices && $invoiceTotal > 0) {
            $invNumber = generatePrevInvoiceNumber($pdo);
            $stmt3 = $pdo->prepare("INSERT INTO invoices (invoice_number, patient_id, visit_id, invoice_date, due_date, subtotal, tax_amount, discount_amount, total_amount, paid_amount, remaining_amount, status, direction, created_by, updated_by, created_at) VALUES (?, ?, ?, ?, DATE_ADD(?, INTERVAL 30 DAY), ?, 0, 0, ?, 0, ?, 'ISSUED', 'INCOMING', ?, ?, NOW())");
            $stmt3->execute([$invNumber, $data['patient_id'], $visitId, $visitDate, $visitDate, $invoiceTotal, $invoiceTotal, $invoiceTotal, $userId, $userId]);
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
        $msg = "تم إضافة الزيارة السابقة رقم {$visitNumber} بنجاح";
        if (!empty($data['create_invoice']) && $hasServices && $invoiceTotal > 0) {
            $msg .= " والفاتورة رقم {$invNumber}";
        } elseif (!empty($data['create_invoice']) && !$hasServices) {
            $msg .= ' (لم يتم إنشاء فاتورة لعدم وجود خدمات)';
        }
        showMessage('success', $msg);

        logAudit($pdo, 'CREATE', 'patient_visits', $visitId, null, ['visit_number' => $visitNumber, 'patient_id' => $data['patient_id'], 'date' => $visitDate, 'via' => 'data_previous']);
        return true;
    } catch (Exception $e) {
        $pdo->rollBack();
        showMessage('danger', 'حدث خطأ أثناء إضافة الزيارة: ' . $e->getMessage());
        return false;
    }
}

$is_super_admin = ($_SESSION['role_key'] ?? null) === 'SUPER_ADMIN';
$formAction = $_POST['form_action'] ?? '';
if ($formAction && verifyCSRFToken($_POST['csrf_token'] ?? '')) {
    if ($formAction === 'add_visit') {
        handlePrevVisit($pdo, $_POST, $_SESSION['user_id']);
    } elseif ($formAction === 'delete_entity' && $is_super_admin) {
        $entityType = $_POST['entity_type'] ?? '';
        $entityId = (int)($_POST['entity_id'] ?? 0);
        if ($entityId > 0) {
            $deleteOk = true;
            try { $pdo->beginTransaction();
                switch ($entityType) {
                    case 'appointment':
                        $del = $pdo->prepare("DELETE FROM appointments WHERE id = ?"); $del->execute([$entityId]);
                        logAudit($pdo, 'DELETE', 'appointments', $entityId, null, ['via' => 'data_previous']);
                        showMessage('success', 'تم حذف الموعد بنجاح');
                        break;
                    case 'visit':
                        $vi = $pdo->prepare("SELECT visit_number FROM patient_visits WHERE id = ?"); $vi->execute([$entityId]); $vn = $vi->fetchColumn();
                        $pdo->prepare("DELETE FROM visit_procedures WHERE visit_id = ?")->execute([$entityId]);
                        $stmt = $pdo->prepare("SELECT id FROM invoices WHERE visit_id = ?"); $stmt->execute([$entityId]);
                        while ($inv = $stmt->fetch()) {
                            $pdo->prepare("DELETE FROM payments WHERE receivable_id IN (SELECT id FROM receivables WHERE invoice_id = ?)")->execute([$inv['id']]);
                            $pdo->prepare("DELETE FROM payments WHERE invoice_id = ?")->execute([$inv['id']]);
                            $pdo->prepare("UPDATE receivables SET deleted_at = NOW(), deleted_by = ? WHERE invoice_id = ? AND deleted_at IS NULL")->execute([$_SESSION['user_id'] ?? null, $inv['id']]);
                            $pdo->prepare("DELETE FROM invoice_items WHERE invoice_id = ?")->execute([$inv['id']]);
                            $pdo->prepare("UPDATE invoices SET deleted_at = NOW(), deleted_by = ?, status = 'CANCELLED' WHERE id = ? AND deleted_at IS NULL")->execute([$_SESSION['user_id'] ?? null, $inv['id']]);
                        }
                        $pdo->prepare("DELETE FROM visit_services WHERE visit_id = ?")->execute([$entityId]);
                        $pdo->prepare("DELETE FROM patient_files WHERE visit_id = ?")->execute([$entityId]);
                        $pdo->prepare("DELETE FROM patient_visits WHERE id = ?")->execute([$entityId]);
                        logAudit($pdo, 'DELETE', 'patient_visits', $entityId, $vn, ['via' => 'data_previous']);
                        showMessage('success', 'تم حذف الزيارة وكل ما يتعلق بها بنجاح');
                        break;
                    case 'patient':
                        $pi = $pdo->prepare("SELECT patient_number FROM patients WHERE id = ?"); $pi->execute([$entityId]); $pn = $pi->fetchColumn();
                        $stmtV = $pdo->prepare("SELECT id FROM patient_visits WHERE patient_id = ?"); $stmtV->execute([$entityId]);
                        while ($v = $stmtV->fetch()) {
                            $stmtI = $pdo->prepare("SELECT id FROM invoices WHERE visit_id = ?"); $stmtI->execute([$v['id']]);
                            while ($inv = $stmtI->fetch()) {
                                $pdo->prepare("DELETE FROM payments WHERE receivable_id IN (SELECT id FROM receivables WHERE invoice_id = ?)")->execute([$inv['id']]);
                                $pdo->prepare("DELETE FROM payments WHERE invoice_id = ?")->execute([$inv['id']]);
                                $pdo->prepare("UPDATE receivables SET deleted_at = NOW(), deleted_by = ? WHERE invoice_id = ? AND deleted_at IS NULL")->execute([$_SESSION['user_id'] ?? null, $inv['id']]);
                                $pdo->prepare("DELETE FROM invoice_items WHERE invoice_id = ?")->execute([$inv['id']]);
                                $pdo->prepare("UPDATE invoices SET deleted_at = NOW(), deleted_by = ?, status = 'CANCELLED' WHERE id = ? AND deleted_at IS NULL")->execute([$_SESSION['user_id'] ?? null, $inv['id']]);
                            }
                            $pdo->prepare("DELETE FROM visit_services WHERE visit_id = ?")->execute([$v['id']]);
                            $pdo->prepare("DELETE FROM visit_procedures WHERE visit_id = ?")->execute([$v['id']]);
                            $pdo->prepare("DELETE FROM patient_files WHERE visit_id = ?")->execute([$v['id']]);
                            $pdo->prepare("DELETE FROM patient_visits WHERE id = ?")->execute([$v['id']]);
                        }
                        $pdo->prepare("DELETE FROM payments WHERE receivable_id IN (SELECT id FROM receivables WHERE patient_id = ?)")->execute([$entityId]);
                        $pdo->prepare("UPDATE receivables SET deleted_at = NOW(), deleted_by = ? WHERE patient_id = ? AND deleted_at IS NULL")->execute([$_SESSION['user_id'] ?? null, $entityId]);
                        $stmtI2 = $pdo->prepare("SELECT id FROM invoices WHERE patient_id = ? AND visit_id IS NULL"); $stmtI2->execute([$entityId]);
                        while ($inv2 = $stmtI2->fetch()) {
                            $pdo->prepare("DELETE FROM payments WHERE receivable_id IN (SELECT id FROM receivables WHERE invoice_id = ?)")->execute([$inv2['id']]);
                            $pdo->prepare("DELETE FROM payments WHERE invoice_id = ?")->execute([$inv2['id']]);
                            $pdo->prepare("UPDATE receivables SET deleted_at = NOW(), deleted_by = ? WHERE invoice_id = ? AND deleted_at IS NULL")->execute([$_SESSION['user_id'] ?? null, $inv2['id']]);
                            $pdo->prepare("DELETE FROM invoice_items WHERE invoice_id = ?")->execute([$inv2['id']]);
                            $pdo->prepare("UPDATE invoices SET deleted_at = NOW(), deleted_by = ?, status = 'CANCELLED' WHERE id = ? AND deleted_at IS NULL")->execute([$_SESSION['user_id'] ?? null, $inv2['id']]);
                        }
                        $pdo->prepare("DELETE FROM appointments WHERE patient_id = ?")->execute([$entityId]);
                        $pdo->prepare("DELETE FROM patient_files WHERE patient_id = ?")->execute([$entityId]);
                        $pdo->prepare("DELETE FROM payments WHERE source_id = ? AND source_type = 'PATIENT'")->execute([$entityId]);
                        $pdo->prepare("DELETE FROM patients WHERE id = ?")->execute([$entityId]);
                        logAudit($pdo, 'DELETE', 'patients', $entityId, $pn, ['via' => 'data_previous']);
                        showMessage('success', 'تم حذف المريض وكل ما يتعلق به بنجاح');
                        break;
                    case 'invoice':
                        $ii = $pdo->prepare("SELECT invoice_number FROM invoices WHERE id = ?"); $ii->execute([$entityId]); $in = $ii->fetchColumn();
                        $pdo->prepare("DELETE FROM payments WHERE receivable_id IN (SELECT id FROM receivables WHERE invoice_id = ?)")->execute([$entityId]);
                        $pdo->prepare("DELETE FROM payments WHERE invoice_id = ?")->execute([$entityId]);
                        $pdo->prepare("UPDATE receivables SET deleted_at = NOW(), deleted_by = ? WHERE invoice_id = ? AND deleted_at IS NULL")->execute([$_SESSION['user_id'] ?? null, $entityId]);
                        $pdo->prepare("DELETE FROM invoice_items WHERE invoice_id = ?")->execute([$entityId]);
                        $pdo->prepare("UPDATE invoices SET deleted_at = NOW(), deleted_by = ?, status = 'CANCELLED' WHERE id = ? AND deleted_at IS NULL")->execute([$_SESSION['user_id'] ?? null, $entityId]);
                        logAudit($pdo, 'DELETE', 'invoices', $entityId, $in, ['via' => 'data_previous']);
                        showMessage('success', 'تم حذف الفاتورة وكل ما يتعلق بها بنجاح');
                        break;
                    case 'receivable':
                        $ri = $pdo->prepare("SELECT receipt_number, invoice_id, amount_paid FROM receivables WHERE id = ?"); $ri->execute([$entityId]); $rd = $ri->fetch();
                        if ($rd && $rd['invoice_id']) {
                            $pdo->prepare("UPDATE invoices SET paid_amount = paid_amount - ?, remaining_amount = remaining_amount + ?, status = CASE WHEN status = 'PAID' THEN 'PARTIAL' ELSE status END, updated_at = NOW() WHERE id = ?")->execute([$rd['amount_paid'], $rd['amount_paid'], $rd['invoice_id']]);
                        }
                        $pdo->prepare("DELETE FROM payments WHERE receivable_id = ?")->execute([$entityId]);
                        $pdo->prepare("UPDATE receivables SET deleted_at = NOW(), deleted_by = ? WHERE id = ? AND deleted_at IS NULL")->execute([$_SESSION['user_id'] ?? null, $entityId]);
                        logAudit($pdo, 'DELETE', 'receivables', $entityId, $rd['receipt_number'] ?? '', ['via' => 'data_previous']);
                        showMessage('success', 'تم حذف سند القبض بنجاح');
                        break;
                    default:
                        showMessage('danger', 'نوع غير معروف');
                        $deleteOk = false;
                        break;
                }
                if ($deleteOk) { $pdo->commit(); } else { $pdo->rollBack(); }
            } catch (Exception $e) { $pdo->rollBack(); showMessage('danger', 'حدث خطأ أثناء الحذف: ' . $e->getMessage()); }
        }
    }
}

$doctors = $pdo->query("SELECT e.id, e.first_name, e.father_name, e.last_name, e.department_id, d.department_name FROM employees e LEFT JOIN departments d ON e.department_id = d.id WHERE (e.employee_type = 'DOCTOR' OR e.employee_type = 'technician' OR e.employee_type = 'nurse') AND e.employment_status = 'ACTIVE' ORDER BY e.first_name, e.last_name")->fetchAll();
$departments = getDepartments($pdo, true);
$services = $pdo->query("SELECT id, service_name_ar, service_name, price, department_id FROM services WHERE is_active = 1 ORDER BY service_name_ar")->fetchAll();
?>
<?php include '../../includes/header.php'; ?>

<style>
    .selected-patient-info {
        background: rgba(var(--success-rgb), 0.15);
        border: 1px solid rgba(var(--success-rgb), 0.3);
        border-radius: 8px;
        padding: 10px;
        margin-top: 10px;
    }
    /* Patient autocomplete styles (matching header/sidebar) */
    .patient-search-wrapper { position: relative; z-index: 9999; }
    .patient-search-results {
        position: absolute; top: 100%; left: 0; right: 0;
        background: #fff; border: 1px solid #dee2e6; border-radius: 8px;
        box-shadow: 0 8px 24px rgba(0,0,0,0.15); z-index: 9999;
        max-height: 300px; overflow-y: auto; display: none;
    }
    .patient-search-results.show { display: block; }
    .patient-search-item {
        padding: 10px 14px; cursor: pointer; border-bottom: 1px solid #f0f0f0;
        transition: background 0.15s;
    }
    .patient-search-item:last-child { border-bottom: none; }
    .patient-search-item:hover, .patient-search-item.active { background: #f8f9fa; }
    .patient-search-item .psi-name { font-weight: 500; color: #212529; }
    .patient-search-item .psi-num { font-size: 0.8rem; color: #6c757d; }
    .patient-search-empty { padding: 12px 14px; color: #6c757d; text-align: center; font-size: 0.9rem; }
    .selected-patient-info {
        background: rgba(var(--success-rgb), 0.15);
        border: 1px solid rgba(var(--success-rgb), 0.3);
        border-radius: 8px;
        padding: 10px;
        margin-top: 10px;
    }
</style>

<div class="container-fluid py-3">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h2 class="mb-0"><i class="fas fa-plus me-2"></i>إضافة زيارة سابقة</h2>
        <a href="data_previous.php" class="btn btn-secondary"><i class="fas fa-arrow-right me-2"></i>العودة للقائمة</a>
    </div>

    <div class="row">
        <div class="col-md-8">
            <div class="form-card role-card card-item">
                <div class="card-item-header">
                    <h5 class="mb-0"><i class="fas fa-plus-circle text-primary ms-2"></i>بيانات الزيارة السابقة</h5>
                </div>
                <div class="card-item-body">
                    <form method="POST" id="visitForm" enctype="multipart/form-data">
                        <input type="hidden" name="form_action" value="add_visit">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">

                        <div class="mb-3">
                            <label class="form-label required"><i class="bi bi-person-badge"></i> اسم المريض *</label>
                            <div class="position-relative patient-search-wrapper">
                                <input type="text" class="form-control" name="patient_name" id="patientName"
                                       value="" placeholder="اكتب للبحث عن مريض (الاسم أو رقم الملف)..." autocomplete="off" required>
                                <div id="patientSearchResults" class="patient-search-results"></div>
                            </div>
                            <input type="hidden" name="patient_id" id="patientId" value="">
                        </div>

                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="doctor_id" class="form-label">الطبيب *</label>
                                <select class="form-select" id="doctor_id" name="doctor_id" required>
                                    <option value="">اختر الطبيب</option>
                                    <?php if (!empty($doctors)): ?>
                                        <?php foreach ($doctors as $doctor): ?>
                                            <option value="<?php echo $doctor['id']; ?>" data-department-id="<?php echo $doctor['department_id']; ?>">
                                                د. <?php echo htmlspecialchars($doctor['first_name'] . ' ' . $doctor['last_name']); ?>
                                                <?php if (!empty($doctor['specialization_ar'])): ?>
                                                    (<?php echo htmlspecialchars($doctor['specialization_ar']); ?>)
                                                <?php endif; ?>
                                            </option>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <option value="" disabled>لا يوجد أطباء متاحون</option>
                                    <?php endif; ?>
                                </select>
                            </div>

                            <div class="col-md-6 mb-3">
                                <label for="department_id" class="form-label">القسم *</label>
                                <select class="form-select" id="department_id" name="department_id" required>
                                    <option value="">اختر القسم</option>
                                    <?php if (!empty($departments)): ?>
                                        <?php foreach ($departments as $department): ?>
                                            <option value="<?php echo $department['id']; ?>">
                                                <?php echo htmlspecialchars($department['department_name'] ?? $department['department_name_ar']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <option value="" disabled>لا توجد أقسام متاحة</option>
                                    <?php endif; ?>
                                </select>
                            </div>

                            <div class="col-md-6 mb-3">
                                <label for="visit_date" class="form-label">تاريخ الزيارة *</label>
                                <input type="date" class="form-control" id="visit_date" name="visit_date" required>
                            </div>

                            <div class="col-md-6 mb-3">
                                <label for="visit_type" class="form-label">نوع الزيارة</label>
                                <select class="form-select" id="visit_type" name="visit_type">
                                    <option value="APPOINTMENT">موعد</option>
                                    <option value="WALK_IN">بدون موعد</option>
                                    <option value="FOLLOW_UP">متابعة</option>
                                </select>
                            </div>

                            <div class="col-md-6 mb-3">
                                <label for="status" class="form-label">الحالة</label>
                                <select class="form-select" id="status" name="status">
                                    <option value="CHECKED_IN">مسجلة الدخول</option>
                                    <option value="IN_PROGRESS">قيد التنفيذ</option>
                                </select>
                            </div>

                            <div class="col-12 mb-3">
                                <label for="chief_complaint" class="form-label">الشكوى الرئيسية</label>
                                <textarea class="form-control" id="chief_complaint" name="chief_complaint" rows="2"></textarea>
                            </div>

                            <div class="col-12 mb-3">
                                <label for="notes" class="form-label">ملاحظات</label>
                                <textarea class="form-control" id="notes" name="notes" rows="2"></textarea>
                            </div>

                            <div class="col-12 mb-3">
                                <label class="form-label">الخدمات المقدمة</label>
                                <div id="services-container">
                                    <div class="service-row">
                                        <select name="services[0][service_id]" class="form-select" style="flex:2;min-width:150px;">
                                            <option value="">اختر خدمة</option>
                                            <?php foreach ($services as $s): ?>
                                            <option value="<?php echo $s['id']; ?>" data-price="<?php echo $s['price'] ?? 0; ?>" data-department-id="<?php echo $s['department_id']; ?>"><?php echo htmlspecialchars($s['service_name_ar'] ?: $s['service_name']); ?></option>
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
                                    <label class="form-check-label" for="create_invoice">إنشاء فاتورة تلقائياً</label>
                                </div>
                                <small class="text-muted d-block mt-1">يتم إنشاء فاتورة بحالة "صادر" مرتبطة بالزيارة (يتطلب وجود خدمات)</small>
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

                        <div class="d-flex gap-2">
                            <button type="submit" class="btn btn-primary"><i class="fas fa-save me-2"></i>حفظ الزيارة السابقة</button>
                            <a href="data_previous.php" class="btn btn-secondary">إلغاء</a>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="form-card role-card card-item">
                <div class="card-item-header">
                    <h6 class="mb-0"><i class="fas fa-info-circle text-info ms-2"></i>معلومات مهمة</h6>
                </div>
                <div class="card-item-body">
                    <div class="alert alert-info">
                        <h6><i class="fas fa-info-circle me-2"></i>تعليمات:</h6>
                        <ul class="mb-0 ps-3">
                            <li>الحقول المميزة بـ * إجبارية</li>
                            <li>يمكن إضافة الخدمات وتحديد الأسعار قبل إنشاء الفاتورة</li>
                            <li>عند تفعيل "إنشاء فاتورة تلقائياً" سيتم إنشاء فاتورة مرتبطة بالزيارة</li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php if ($is_super_admin): ?>
<div class="container-fluid py-3">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <h2 class="mb-0"><i class="fas fa-trash text-danger me-2"></i>حذف البيانات (مشرف النظام فقط)</h2>
    </div>
    <div class="row">
        <?php
        $entities = [
            ['type' => 'appointment', 'icon' => 'fa-calendar-times', 'title' => 'حذف موعد', 'desc' => 'حذف الموعد نهائياً من النظام', 'placeholder' => 'ابحث برقم الموعد أو اسم المريض'],
            ['type' => 'visit', 'icon' => 'fa-clipboard-list', 'title' => 'حذف زيارة', 'desc' => 'حذف الزيارة وخدماتها وفواتيرها وسنداتها', 'placeholder' => 'ابحث برقم الزيارة أو اسم المريض'],
            ['type' => 'patient', 'icon' => 'fa-user-times', 'title' => 'حذف مريض', 'desc' => 'حذف المريض وجميع زياراته وفواتيره وسنداته', 'placeholder' => 'ابحث برقم الملف أو الاسم أو الهاتف'],
            ['type' => 'invoice', 'icon' => 'fa-file-invoice', 'title' => 'حذف فاتورة', 'desc' => 'حذف الفاتورة وبنودها وسندات القبض المرتبطة', 'placeholder' => 'ابحث برقم الفاتورة أو اسم المريض'],
            ['type' => 'receivable', 'icon' => 'fa-receipt', 'title' => 'حذف سند قبض', 'desc' => 'حذف سند القبض وإعادة المبلغ للفاتورة', 'placeholder' => 'ابحث برقم السند أو اسم المريض'],
        ];
        foreach ($entities as $e): ?>
        <div class="col-lg-4 col-md-6 mb-4">
            <div class="form-card role-card card-item border-danger">
                <div class="card-item-header bg-danger bg-opacity-10">
                    <h6 class="mb-0"><i class="fas <?php echo $e['icon']; ?> text-danger ms-2"></i><?php echo $e['title']; ?></h6>
                </div>
                <div class="card-item-body">
                    <p class="small text-muted mb-3"><?php echo $e['desc']; ?></p>
                    <form method="POST" class="delete-entity-form">
                        <input type="hidden" name="form_action" value="delete_entity">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                        <input type="hidden" name="entity_type" value="<?php echo $e['type']; ?>">
                        <input type="hidden" name="entity_id" class="entity-id-input" value="">
                        <div class="mb-3">
                            <label class="form-label">بحث عن <?php echo $e['title']; ?></label>
                            <input type="text" class="form-control entity-search" 
                                   placeholder="<?php echo $e['placeholder']; ?>"
                                   data-entity-type="<?php echo $e['type']; ?>" autocomplete="off">
                        </div>
                        <div class="entity-detail mb-3" style="display:none;"></div>
                        <button type="submit" class="btn btn-danger w-100 entity-delete-btn" disabled>
                            <i class="fas fa-trash me-1"></i> <?php echo $e['title']; ?>
                        </button>
                    </form>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<script>
// Patient autocomplete (matching prev_payment.php / header / sidebar pattern)
document.addEventListener('DOMContentLoaded', function() {
    const $patientNameInput = document.getElementById('patientName');
    const $resultsBox = document.getElementById('patientSearchResults');
    const $patientIdInput = document.getElementById('patientId');
    let searchTimer = null;

    if (!$patientNameInput || !$resultsBox) return;

    function escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }

    function renderResults(patients) {
        $resultsBox.innerHTML = '';
        if (!patients.length) {
            $resultsBox.innerHTML = '<div class="patient-search-empty">لا توجد نتائج مطابقة</div>';
            $resultsBox.classList.add('show');
            return;
        }
        patients.forEach(function(p) {
            const $item = document.createElement('div');
            $item.className = 'patient-search-item';
            $item.innerHTML = '<div class="psi-name">' + escapeHtml(p.label) + '</div>' +
                              '<div class="psi-num"><i class="fas fa-id-card me-1"></i>' + escapeHtml(p.patient_number) + '</div>';
            $item.addEventListener('click', function() {
                selectPatient(p);
            });
            $resultsBox.appendChild($item);
        });
        $resultsBox.classList.add('show');
    }

    function selectPatient(patient) {
        $patientIdInput.value = patient.id;
        $patientNameInput.value = patient.value; // full name from API
        $resultsBox.classList.remove('show');
        $resultsBox.innerHTML = '';
    }

    $patientNameInput.addEventListener('input', function() {
        clearTimeout(searchTimer);
        const query = this.value.trim();
        if (query.length < 2) {
            $resultsBox.classList.remove('show');
            $resultsBox.innerHTML = '';
            return;
        }
        searchTimer = setTimeout(function() {
            fetch(BASE_URL + '/pages/appointments/appointments.php?action=search_patients&term=' + encodeURIComponent(query), {
                headers: { 'X-CSRF-Token': window.csrfToken || '' }
            })
            .then(function(r) { return r.json(); })
            .then(function(data) {
                if (data && data.error) {
                    $resultsBox.classList.remove('show');
                    $resultsBox.innerHTML = '';
                    return;
                }
                renderResults(Array.isArray(data) ? data : []);
            })
            .catch(function() {
                $resultsBox.classList.remove('show');
                $resultsBox.innerHTML = '';
            });
        }, 250);
    });

    // Hide results when clicking outside
    document.addEventListener('click', function(e) {
        if (!$patientNameInput.contains(e.target) && !$resultsBox.contains(e.target)) {
            $resultsBox.classList.remove('show');
        }
    });

    // Escape key hides results
    $patientNameInput.addEventListener('keydown', function(e) {
        if (e.key === 'Escape') {
            $resultsBox.classList.remove('show');
            $patientNameInput.blur();
        }
    });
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

    // ---- حذف البيانات (مشرف النظام) ----
    $('.entity-search').each(function() {
        var $input = $(this);
        $input.autocomplete({
            source: function(request, response) {
                if (request.term.length < 2) { response([]); return; }
                $.ajax({
                    url: '?action=search_entities',
                    type: 'GET',
                    dataType: 'json',
                    data: { term: request.term, entity_type: $input.data('entity-type') },
                    success: function(data) { response(data || []); },
                    error: function() { response([]); }
                });
            },
            minLength: 2,
            open: function() {
                var $w = $input.autocomplete("widget");
                var pos = $input.offset();
                $w.css({ width: $input.outerWidth() + "px", top: (pos.top + $input.outerHeight()) + "px", left: pos.left + "px" });
            },
            select: function(event, ui) {
                if (ui.item && ui.item.id) {
                    var $form = $input.closest('form');
                    $form.find('.entity-id-input').val(ui.item.id);
                    $form.find('.entity-detail').show().html('<div class="alert alert-warning mb-0"><i class="fas fa-exclamation-triangle me-2"></i><strong>سيتم حذف:</strong><br>' + ui.item.label + '<br><small class="text-muted">' + (ui.item.detail || '') + '</small></div>');
                    $form.find('.entity-delete-btn').prop('disabled', false);
                    $input.val(ui.item.label);
                }
                return false;
            }
        });
    });

    $('.delete-entity-form').on('submit', function(e) {
        e.preventDefault();
        var $form = $(this);
        var entityId = $form.find('.entity-id-input').val();
        if (!entityId) return;
        var label = $form.find('.entity-detail').text().trim();
        if (!confirm('هل أنت متأكد من حذف هذا العنصر نهائياً؟\n\n' + label + '\n\nلا يمكن التراجع عن هذا الإجراء!')) return;
        $form.off('submit').submit();
    });
});
</script>

<?php include '../../includes/footer.php'; ob_end_flush(); ?>
