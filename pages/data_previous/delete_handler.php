<?php
/**
 * Shared delete handler — permission-based cascade deletes
 * Submits via traditional POST form, redirects back via JS
 */
$started = session_status() === PHP_SESSION_NONE ? session_start() : true;
require_once '../../config/config.php';
require_once '../../includes/functions.php';

function done($msg, $type = 'success') {
    global $pdo;
    if (isset($pdo) && $pdo->inTransaction()) {
        $type === 'success' ? $pdo->commit() : $pdo->rollBack();
    }
    $_SESSION['flash_message'] = ['type' => $type, 'text' => $msg];
    $ref = $_SERVER['HTTP_REFERER'] ?? '../../index.php';
    echo '<!DOCTYPE html><html><head><meta charset="utf-8"><script>location.href="' . addslashes($ref) . '";</script></head><body></body></html>';
    exit;
}

if (!isset($_SESSION['user_id'])) { done('غير مصرح', 'danger'); }
if (!isset($_POST['csrf_token']) || !verifyCSRFToken($_POST['csrf_token'])) { done('طلب غير صالح', 'danger'); }

$entityType = $_POST['entity_type'] ?? '';
$entityId = (int)($_POST['entity_id'] ?? 0);
if ($entityId <= 0) { done('معرف غير صحيح', 'danger'); }

$moduleMap = [
    'appointment' => 'appointments', 'visit' => 'visits', 'patient' => 'patients',
    'invoice' => 'invoices', 'receivable' => 'Receivables', 'payment' => 'payments',
    'service' => 'services', 'employee' => 'employees', 'department' => 'departments',
    'attendance' => 'attendance', 'expense' => 'operating_expenses',
    'lab_request' => 'lab', 'medical_record' => 'medical_records',
    'medication' => 'medications', 'diagnosis' => 'diagnoses',
    'module' => 'modules', 'role' => 'roles', 'user' => 'users',
    'salary_payment' => 'payroll', 'doctor' => 'employees',
];
$moduleKey = $moduleMap[$entityType] ?? '';
if (!$moduleKey || !hasPermission($moduleKey, 'allow_delete')) { done('ليس لديك صلاحية', 'danger'); }

function q($pdo, $sql, $params) { $s = $pdo->prepare($sql); $s->execute((array)$params); return $s; }

try {
    $pdo->beginTransaction();
    switch ($entityType) {
        case 'appointment':
            $an = q($pdo, "SELECT appointment_number, status FROM appointments WHERE id = ?", [$entityId])->fetch(PDO::FETCH_ASSOC);
            if (!$an) { $pdo->rollBack(); done('الموعد غير موجود', 'danger'); }

            $ap = q($pdo, "SELECT patient_id, department_id, doctor_id, service_id FROM appointments WHERE id = ?", [$entityId])->fetch(PDO::FETCH_ASSOC);
            if (!empty($_POST['move_to_waiting']) && $ap) {
                $existsW = q($pdo, "SELECT id FROM appointment_waiting_list WHERE patient_id = ? AND department_id = ? AND service_id = ? AND status = 'WAITING'",
                    [$ap['patient_id'], $ap['department_id'], $ap['service_id']])->fetchColumn();
                if (!$existsW) {
                    q($pdo, "INSERT INTO appointment_waiting_list (patient_id, department_id, doctor_id, service_id, status, requested_by, created_at)
                            VALUES (?, ?, ?, ?, 'WAITING', ?, NOW())",
                        [$ap['patient_id'], $ap['department_id'], $ap['doctor_id'], $ap['service_id'], $_SESSION['user_id'] ?? null]);
                }
            }

            $visits = q($pdo, "SELECT id FROM patient_visits WHERE appointment_id = ?", [$entityId])->fetchAll(PDO::FETCH_ASSOC);

            foreach ($visits as $v) {
                $invs = q($pdo, "SELECT id FROM invoices WHERE visit_id = ?", [$v['id']])->fetchAll(PDO::FETCH_ASSOC);
                foreach ($invs as $inv) {
                    $recs = q($pdo, "SELECT id FROM receivables WHERE invoice_id = ?", [$inv['id']])->fetchAll(PDO::FETCH_ASSOC);
                    foreach ($recs as $r) { q($pdo, "DELETE FROM payments WHERE receivable_id = ?", [$r['id']]); }
                    q($pdo, "DELETE FROM payments WHERE invoice_id = ?", [$inv['id']]);
                    foreach ($recs as $r) { $pdo->prepare("UPDATE receivables SET deleted_at = NOW(), deleted_by = ? WHERE id = ? AND deleted_at IS NULL")->execute([$_SESSION['user_id'] ?? null, $r['id']]); }
                    @q($pdo, "DELETE FROM receipts WHERE invoice_id = ?", [$inv['id']]);
                    @q($pdo, "DELETE FROM doctor_revenues WHERE source_type = 'INVOICE' AND source_id = ?", [$inv['id']]);
                    @q($pdo, "DELETE FROM billable_items WHERE invoice_id = ?", [$inv['id']]);
                    q($pdo, "DELETE FROM invoice_items WHERE invoice_id = ?", [$inv['id']]);
                }
                foreach ($invs as $inv) { $pdo->prepare("UPDATE invoices SET deleted_at = NOW(), deleted_by = ?, status = 'CANCELLED' WHERE id = ? AND deleted_at IS NULL")->execute([$_SESSION['user_id'] ?? null, $inv['id']]); }

                @q($pdo, "UPDATE treatment_plan_items SET completed_procedure_id = NULL WHERE completed_procedure_id IN (SELECT id FROM visit_procedures WHERE visit_id = ?)", [$v['id']]);
                @q($pdo, "DELETE FROM vital_signs WHERE source_type = 'VISIT_PROCEDURE' AND source_id IN (SELECT id FROM visit_procedures WHERE visit_id = ?)", [$v['id']]);
                @q($pdo, "DELETE FROM visit_procedures WHERE visit_id = ?", [$v['id']]);
                @q($pdo, "DELETE FROM visit_services WHERE visit_id = ?", [$v['id']]);
                @q($pdo, "DELETE FROM patient_files WHERE visit_id = ?", [$v['id']]);
                @q($pdo, "DELETE FROM lab_requests WHERE visit_id = ?", [$v['id']]);
                @q($pdo, "DELETE FROM medical_records WHERE visit_id = ?", [$v['id']]);
                q($pdo, "DELETE FROM patient_visits WHERE id = ?", [$v['id']]);
            }

            @q($pdo, "UPDATE visit_procedures SET followup_appointment_id = NULL WHERE followup_appointment_id = ?", [$entityId]);
            @q($pdo, "UPDATE followup_notifications SET appointment_id = NULL WHERE appointment_id = ?", [$entityId]);
            @q($pdo, "DELETE FROM reminder_logs WHERE appointment_id = ?", [$entityId]);
            @q($pdo, "DELETE FROM appointment_instructions WHERE appointment_id = ?", [$entityId]);
            @q($pdo, "DELETE FROM appointment_services WHERE appointment_id = ?", [$entityId]);
            @q($pdo, "DELETE FROM doctor_notifications WHERE appointment_id = ?", [$entityId]);
            q($pdo, "DELETE FROM appointments WHERE id = ?", [$entityId]);

            @logAudit($pdo, 'DELETE', 'appointments', $entityId, $an['appointment_number'], ['visits_cascade' => count($visits)]);
            done(!empty($visits) ? 'تم حذف الموعد والزيارة وجميع ما يتعلق بها من فواتير ومدفوعات' : 'تم حذف الموعد');
            break;
        case 'visit':
            $vn = q($pdo, "SELECT visit_number FROM patient_visits WHERE id = ?", [$entityId])->fetchColumn();
            @q($pdo, "DELETE FROM visit_procedures WHERE visit_id = ?", [$entityId]);
            $invs = q($pdo, "SELECT id FROM invoices WHERE visit_id = ?", [$entityId])->fetchAll(PDO::FETCH_ASSOC);
            foreach ($invs as $inv) {
                q($pdo, "DELETE FROM invoice_items WHERE invoice_id = ?", [$inv['id']]);
                $recs = q($pdo, "SELECT id FROM receivables WHERE invoice_id = ?", [$inv['id']])->fetchAll(PDO::FETCH_ASSOC);
                foreach ($recs as $r) { q($pdo, "DELETE FROM payments WHERE receivable_id = ?", [$r['id']]); $pdo->prepare("UPDATE receivables SET deleted_at = NOW(), deleted_by = ? WHERE id = ? AND deleted_at IS NULL")->execute([$_SESSION['user_id'] ?? null, $r['id']]); }
                q($pdo, "DELETE FROM payments WHERE invoice_id = ?", [$inv['id']]);
                $pdo->prepare("UPDATE invoices SET deleted_at = NOW(), deleted_by = ?, status = 'CANCELLED' WHERE id = ? AND deleted_at IS NULL")->execute([$_SESSION['user_id'] ?? null, $inv['id']]);
            }
            q($pdo, "DELETE FROM visit_services WHERE visit_id = ?", [$entityId]);
            @q($pdo, "DELETE FROM patient_files WHERE visit_id = ?", [$entityId]);
            @q($pdo, "DELETE FROM lab_requests WHERE visit_id = ?", [$entityId]);
            @q($pdo, "DELETE FROM medical_records WHERE visit_id = ?", [$entityId]);
            q($pdo, "DELETE FROM patient_visits WHERE id = ?", [$entityId]);
            @logAudit($pdo, 'DELETE', 'patient_visits', $entityId, $vn, ['via' => 'delete_handler']);
            done('تم حذف الزيارة وكل ما يتعلق بها');
            break;
        case 'patient':
            $pn = q($pdo, "SELECT patient_number FROM patients WHERE id = ?", [$entityId])->fetchColumn();
            $visits = q($pdo, "SELECT id FROM patient_visits WHERE patient_id = ?", [$entityId])->fetchAll(PDO::FETCH_ASSOC);
            foreach ($visits as $v) {
                @q($pdo, "DELETE FROM visit_procedures WHERE visit_id = ?", [$v['id']]);
                $invs = q($pdo, "SELECT id FROM invoices WHERE visit_id = ?", [$v['id']])->fetchAll(PDO::FETCH_ASSOC);
                foreach ($invs as $inv) {
                    q($pdo, "DELETE FROM invoice_items WHERE invoice_id = ?", [$inv['id']]);
                    $recs = q($pdo, "SELECT id FROM receivables WHERE invoice_id = ?", [$inv['id']])->fetchAll(PDO::FETCH_ASSOC);
                    foreach ($recs as $r) { q($pdo, "DELETE FROM payments WHERE receivable_id = ?", [$r['id']]); $pdo->prepare("UPDATE receivables SET deleted_at = NOW(), deleted_by = ? WHERE id = ? AND deleted_at IS NULL")->execute([$_SESSION['user_id'] ?? null, $r['id']]); }
                    q($pdo, "DELETE FROM payments WHERE invoice_id = ?", [$inv['id']]);
                    $pdo->prepare("UPDATE invoices SET deleted_at = NOW(), deleted_by = ?, status = 'CANCELLED' WHERE id = ? AND deleted_at IS NULL")->execute([$_SESSION['user_id'] ?? null, $inv['id']]);
                }
                q($pdo, "DELETE FROM visit_services WHERE visit_id = ?", [$v['id']]);
                @q($pdo, "DELETE FROM patient_files WHERE visit_id = ?", [$v['id']]);
                @q($pdo, "DELETE FROM lab_requests WHERE visit_id = ?", [$v['id']]);
                @q($pdo, "DELETE FROM medical_records WHERE visit_id = ?", [$v['id']]);
                q($pdo, "DELETE FROM patient_visits WHERE id = ?", [$v['id']]);
            }
            $recs2 = q($pdo, "SELECT id, invoice_id, amount_paid FROM receivables WHERE patient_id = ?", [$entityId])->fetchAll(PDO::FETCH_ASSOC);
            foreach ($recs2 as $r) {
                if ($r['invoice_id']) q($pdo, "UPDATE invoices SET paid_amount = GREATEST(0, paid_amount - ?), remaining_amount = remaining_amount + ?, status = CASE WHEN status = 'PAID' THEN 'PARTIAL' ELSE status END WHERE id = ?", [$r['amount_paid'], $r['amount_paid'], $r['invoice_id']]);
                q($pdo, "DELETE FROM payments WHERE receivable_id = ?", [$r['id']]);
                $pdo->prepare("UPDATE receivables SET deleted_at = NOW(), deleted_by = ? WHERE id = ? AND deleted_at IS NULL")->execute([$_SESSION['user_id'] ?? null, $r['id']]);
            }
            $inv3 = q($pdo, "SELECT id FROM invoices WHERE patient_id = ? AND visit_id IS NULL", [$entityId])->fetchAll(PDO::FETCH_ASSOC);
            foreach ($inv3 as $inv) {
                q($pdo, "DELETE FROM invoice_items WHERE invoice_id = ?", [$inv['id']]);
                $recs3 = q($pdo, "SELECT id FROM receivables WHERE invoice_id = ?", [$inv['id']])->fetchAll(PDO::FETCH_ASSOC);
                foreach ($recs3 as $r) { q($pdo, "DELETE FROM payments WHERE receivable_id = ?", [$r['id']]); $pdo->prepare("UPDATE receivables SET deleted_at = NOW(), deleted_by = ? WHERE id = ? AND deleted_at IS NULL")->execute([$_SESSION['user_id'] ?? null, $r['id']]); }
                q($pdo, "DELETE FROM payments WHERE invoice_id = ?", [$inv['id']]);
                $pdo->prepare("UPDATE invoices SET deleted_at = NOW(), deleted_by = ?, status = 'CANCELLED' WHERE id = ? AND deleted_at IS NULL")->execute([$_SESSION['user_id'] ?? null, $inv['id']]);
            }
            $appts = q($pdo, "SELECT id FROM appointments WHERE patient_id = ?", [$entityId])->fetchAll(PDO::FETCH_ASSOC);
            foreach ($appts as $a) {
                @q($pdo, "DELETE FROM reminder_logs WHERE appointment_id = ?", [$a['id']]);
                @q($pdo, "DELETE FROM appointment_instructions WHERE appointment_id = ?", [$a['id']]);
                q($pdo, "DELETE FROM appointments WHERE id = ?", [$a['id']]);
            }
            @q($pdo, "DELETE FROM patient_files WHERE patient_id = ?", [$entityId]);
            q($pdo, "DELETE FROM payments WHERE source_id = ? AND source_type = 'PATIENT'", [$entityId]);
            @q($pdo, "DELETE FROM patient_teeth WHERE patient_id = ?", [$entityId]);
            @q($pdo, "DELETE FROM medical_records WHERE patient_id = ?", [$entityId]);
            @q($pdo, "DELETE FROM prescriptions WHERE patient_id = ?", [$entityId]);
            @q($pdo, "DELETE FROM lab_requests WHERE patient_id = ?", [$entityId]);
            try { clearProstheticOrders($pdo); } catch (Exception $e) {}
            @q($pdo, "DELETE FROM doctor_revenues WHERE patient_id = ?", [$entityId]);
            @q($pdo, "DELETE FROM patient_portal_accounts WHERE patient_id = ?", [$entityId]);
            @q($pdo, "DELETE FROM booking_sessions WHERE patient_id = ?", [$entityId]);
            q($pdo, "DELETE FROM patients WHERE id = ?", [$entityId]);
            @logAudit($pdo, 'DELETE', 'patients', $entityId, $pn, ['via' => 'delete_handler']);
            done('تم حذف المريض وجميع سجلاته');
        case 'invoice':
            $in = q($pdo, "SELECT invoice_number FROM invoices WHERE id = ?", [$entityId])->fetchColumn();
            $recs4 = q($pdo, "SELECT id FROM receivables WHERE invoice_id = ?", [$entityId])->fetchAll(PDO::FETCH_ASSOC);
            foreach ($recs4 as $r) { q($pdo, "DELETE FROM payments WHERE receivable_id = ?", [$r['id']]); $pdo->prepare("UPDATE receivables SET deleted_at = NOW(), deleted_by = ? WHERE id = ? AND deleted_at IS NULL")->execute([$_SESSION['user_id'] ?? null, $r['id']]); }
            q($pdo, "DELETE FROM invoice_items WHERE invoice_id = ?", [$entityId]);
            q($pdo, "DELETE FROM payments WHERE invoice_id = ?", [$entityId]);
            $pdo->prepare("UPDATE invoices SET deleted_at = NOW(), deleted_by = ?, status = 'CANCELLED' WHERE id = ? AND deleted_at IS NULL")->execute([$_SESSION['user_id'] ?? null, $entityId]);
            @logAudit($pdo, 'DELETE', 'invoices', $entityId, $in, ['via' => 'delete_handler']);
            done('تم حذف الفاتورة');
        case 'receivable':
            $rd = q($pdo, "SELECT receipt_number, invoice_id, amount_paid FROM receivables WHERE id = ?", [$entityId])->fetch(PDO::FETCH_ASSOC);
            if ($rd && $rd['invoice_id']) q($pdo, "UPDATE invoices SET paid_amount = GREATEST(0, paid_amount - ?), remaining_amount = remaining_amount + ?, status = CASE WHEN status = 'PAID' THEN 'PARTIAL' ELSE status END WHERE id = ?", [$rd['amount_paid'], $rd['amount_paid'], $rd['invoice_id']]);
            q($pdo, "DELETE FROM payments WHERE receivable_id = ?", [$entityId]);
            $pdo->prepare("UPDATE receivables SET deleted_at = NOW(), deleted_by = ? WHERE id = ? AND deleted_at IS NULL")->execute([$_SESSION['user_id'] ?? null, $entityId]);
            done('تم حذف سند القبض');
        case 'payment':
            $pd = q($pdo, "SELECT id, payment_number, direction, source_type, invoice_id, amount, amount_in_usd, receivable_id, supplier_invoice_id
                          FROM payments WHERE id = ?", [$entityId])->fetch(PDO::FETCH_ASSOC);
            if (!$pd) { $pdo->rollBack(); done('الدفعة غير موجودة', 'danger'); }

            $usd = (float)$pd['amount_in_usd'] > 0 ? (float)$pd['amount_in_usd'] : (float)$pd['amount'];

            // 1) دفعة واردة على فاتورة مريض
            if ($pd['source_type'] === 'PATIENT') {
                if ($pd['receivable_id']) {
                    $ri = q($pdo, "SELECT invoice_id, amount_paid FROM receivables WHERE id = ?", [$pd['receivable_id']])->fetch(PDO::FETCH_ASSOC);
                    if ($ri && $ri['invoice_id']) {
                        q($pdo, "UPDATE invoices SET paid_amount = GREATEST(0, paid_amount - ?), remaining_amount = remaining_amount + ?, status = CASE WHEN status = 'PAID' THEN 'PARTIAL' ELSE status END WHERE id = ?",
                            [$ri['amount_paid'], $ri['amount_paid'], $ri['invoice_id']]);
                    }
                    $pdo->prepare("UPDATE receivables SET deleted_at = NOW(), deleted_by = ? WHERE id = ? AND deleted_at IS NULL")->execute([$_SESSION['user_id'] ?? null, $pd['receivable_id']]);
                } elseif ($pd['invoice_id'] && $usd > 0) {
                    q($pdo, "UPDATE invoices SET paid_amount = GREATEST(0, paid_amount - ?), remaining_amount = remaining_amount + ?, status = CASE WHEN status = 'PAID' THEN 'PARTIAL' ELSE status END WHERE id = ?",
                        [$usd, $usd, $pd['invoice_id']]);
                }
            }
            // 2) دفعة صادر لمورد — عكس أثرها على فاتورة المورد
            elseif ($pd['source_type'] === 'SUPPLIER' && $pd['supplier_invoice_id']) {
                $si = q($pdo, "SELECT total_amount, paid_amount FROM supplier_invoices WHERE id = ? AND deleted_at IS NULL", [$pd['supplier_invoice_id']])->fetch(PDO::FETCH_ASSOC);
                if ($si) {
                    $newPaid = max(0, (float)$si['paid_amount'] - $usd);
                    $newRem  = max(0, (float)$si['total_amount'] - $newPaid);
                    $newSt   = $newPaid >= ((float)$si['total_amount'] - 0.001) ? 'PAID' : ($newPaid > 0 ? 'PARTIAL' : 'ISSUED');
                    q($pdo, "UPDATE supplier_invoices SET paid_amount = ?, remaining_amount = ?, status = ? WHERE id = ?",
                        [$newPaid, $newRem, $newSt, $pd['supplier_invoice_id']]);
                }
            }
            // 3) مصروف تشغيلي — تعليم المصروف المرافق محذوفًا
            elseif ($pd['source_type'] === 'EXPENSE') {
                @q($pdo, "UPDATE operating_expenses SET deleted_at = NOW(), deleted_by = ?, notes = CONCAT(IFNULL(notes,''), ' | حذف دفعة الصرف ', ?) WHERE payment_id = ?",
                    [$_SESSION['user_id'] ?? null, $pd['payment_number'], $entityId]);
            }

            q($pdo, "DELETE FROM payments WHERE id = ?", [$entityId]);
            @logAudit($pdo, 'DELETE', 'payments', $entityId, $pd['payment_number'], ['via' => 'delete_handler', 'source_type' => $pd['source_type']]);
            done('تم حذف سند الصرف');
        case 'service':
            $sc = q($pdo, "SELECT COUNT(*) FROM visit_services WHERE service_id = ?", [$entityId])->fetchColumn() + q($pdo, "SELECT COUNT(*) FROM invoice_items WHERE service_id = ?", [$entityId])->fetchColumn();
            if ($sc > 0) { $pdo->rollBack(); done('لا يمكن حذف الخدمة — مستخدمة في ' . $sc . ' سجل', 'danger'); }
            q($pdo, "DELETE FROM services WHERE id = ?", [$entityId]);
            done('تم حذف الخدمة');
        case 'employee':
            @q($pdo, "UPDATE appointments SET doctor_id = NULL WHERE doctor_id = ?", [$entityId]);
            @q($pdo, "UPDATE patient_visits SET doctor_id = NULL WHERE doctor_id = ?", [$entityId]);
            @q($pdo, "DELETE FROM employee_departments WHERE employee_id = ?", [$entityId]);
            @q($pdo, "DELETE FROM employee_salaries WHERE employee_id = ?", [$entityId]);
            @q($pdo, "DELETE FROM salary_payments WHERE employee_id = ?", [$entityId]);
            @q($pdo, "DELETE FROM payment_tracking WHERE employee_id = ?", [$entityId]);
            q($pdo, "DELETE FROM employees WHERE id = ?", [$entityId]);
            done('تم حذف الموظف');
        case 'department':
            @q($pdo, "UPDATE employees SET department_id = NULL WHERE department_id = ?", [$entityId]);
            @q($pdo, "UPDATE patient_visits SET department_id = NULL WHERE department_id = ?", [$entityId]);
            @q($pdo, "UPDATE services SET department_id = NULL WHERE department_id = ?", [$entityId]);
            q($pdo, "DELETE FROM departments WHERE id = ?", [$entityId]);
            done('تم حذف القسم');
            break;
        case 'attendance':
            q($pdo, "DELETE FROM attendance WHERE id = ?", [$entityId]);
            done('تم حذف سجل الحضور');
            break;
        case 'expense':
            q($pdo, "DELETE FROM operating_expenses WHERE id = ?", [$entityId]);
            done('تم حذف المصروف');
            break;
        case 'lab_request':
            @q($pdo, "DELETE FROM lab_requests WHERE id = ?", [$entityId]);
            done('تم حذف طلب المختبر');
            break;
        case 'medical_record':
            @q($pdo, "DELETE FROM medical_record_diagnoses WHERE medical_record_id = ?", [$entityId]);
            @q($pdo, "DELETE FROM prescriptions WHERE medical_record_id = ?", [$entityId]);
            @q($pdo, "DELETE FROM medical_records WHERE id = ?", [$entityId]);
            done('تم حذف السجل الطبي');
            break;
        case 'medication':
            $mu = q($pdo, "SELECT COUNT(*) FROM prescription_items WHERE medication_id = ?", [$entityId])->fetchColumn();
            if ($mu > 0) { $pdo->rollBack(); done('لا يمكن حذف الدواء — مستخدم في ' . $mu . ' وصفة', 'danger'); }
            @q($pdo, "DELETE FROM medications WHERE id = ?", [$entityId]);
            done('تم حذف الدواء');
            break;
        case 'diagnosis':
            $du = q($pdo, "SELECT COUNT(*) FROM medical_record_diagnoses WHERE diagnosis_id = ?", [$entityId])->fetchColumn();
            if ($du > 0) { $pdo->rollBack(); done('لا يمكن حذف التشخيص — مستخدم في ' . $du . ' سجل', 'danger'); }
            @q($pdo, "DELETE FROM diagnoses WHERE id = ?", [$entityId]);
            done('تم حذف التشخيص');
            break;
        case 'module':
            q($pdo, "DELETE FROM user_permissions WHERE module_id = ?", [$entityId]);
            q($pdo, "DELETE FROM role_permissions WHERE module_id = ?", [$entityId]);
            q($pdo, "DELETE FROM modules WHERE parent_id = ?", [$entityId]);
            q($pdo, "DELETE FROM modules WHERE id = ?", [$entityId]);
            done('تم حذف الوحدة');
            break;
        case 'role':
            $ru = q($pdo, "SELECT COUNT(*) FROM users WHERE role_id = ?", [$entityId])->fetchColumn();
            if ($ru > 0) { $pdo->rollBack(); done('لا يمكن حذف الدور — مرتبط بـ ' . $ru . ' مستخدم', 'danger'); }
            q($pdo, "DELETE FROM role_permissions WHERE role_id = ?", [$entityId]);
            q($pdo, "DELETE FROM roles WHERE id = ?", [$entityId]);
            done('تم حذف الدور');
            break;
        case 'user':
            q($pdo, "DELETE FROM user_permissions WHERE user_id = ?", [$entityId]);
            q($pdo, "DELETE FROM users WHERE id = ?", [$entityId]);
            done('تم حذف المستخدم');
            break;
        case 'salary_payment':
            q($pdo, "DELETE FROM payment_tracking WHERE salary_payment_id = ?", [$entityId]);
            @q($pdo, "DELETE FROM salary_payments WHERE id = ?", [$entityId]);
            done('تم حذف دفعة الراتب');
            break;
        case 'doctor':
            @q($pdo, "UPDATE appointments SET doctor_id = NULL WHERE doctor_id = ?", [$entityId]);
            @q($pdo, "UPDATE patient_visits SET doctor_id = NULL WHERE doctor_id = ?", [$entityId]);
            @q($pdo, "DELETE FROM employee_departments WHERE employee_id = ?", [$entityId]);
            @q($pdo, "DELETE FROM employee_salaries WHERE employee_id = ?", [$entityId]);
            @q($pdo, "DELETE FROM salary_payments WHERE employee_id = ?", [$entityId]);
            @q($pdo, "DELETE FROM payment_tracking WHERE employee_id = ?", [$entityId]);
            q($pdo, "DELETE FROM employees WHERE id = ?", [$entityId]);
            done('تم حذف الطبيب');
            break;
        default:
            done('نوع غير معروف', 'danger');
    }
    $pdo->commit();
} catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    done('حدث خطأ: ' . $e->getMessage(), 'danger');
}
done('تم بنجاح');
