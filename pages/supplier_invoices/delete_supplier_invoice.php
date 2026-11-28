<?php
/**
 * حذف فاتورة مورد (AJAX / JSON) — ClinicFlow System
 * معالج حذف حقيقي (يحل محل صفحة القائمة السابقة التي كانت معطّلة وظيفيًا).
 */
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

header('Content-Type: application/json; charset=utf-8');

function supplierInvJson($success, $message, $code = 200) {
    http_response_code($code);
    echo json_encode(['success' => $success, 'message' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    supplierInvJson(false, 'طريقة الطلب غير مسموح بها', 405);
}

if (!isset($_POST['csrf_token']) || !verifyCSRFToken($_POST['csrf_token'])) {
    supplierInvJson(false, 'طلب غير صالح — تحقق من CSRF', 400);
}

if (!hasPermission('supplier_invoices', 'allow_delete')) {
    supplierInvJson(false, 'ليس لديك صلاحية لحذف فواتير الموردين', 403);
}

$invoice_id = isset($_POST['id']) ? (int)$_POST['id'] : 0;
if ($invoice_id <= 0) {
    supplierInvJson(false, 'معرف الفاتورة غير صحيح', 400);
}

try {
    $stmt = $pdo->prepare("
        SELECT id, invoice_number, status, paid_amount
        FROM supplier_invoices
        WHERE id = ? AND deleted_at IS NULL
    ");
    $stmt->execute([$invoice_id]);
    $inv = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$inv) {
        supplierInvJson(false, 'فاتورة المورد غير موجودة أو محذوفة', 404);
    }

    // لا يُسمح بحذف فاتورة لها مدفوعات أو صادرة/مدفوعة (لحماية سجل المدفوعات)
    if ($inv['status'] !== 'DRAFT') {
        supplierInvJson(false, 'لا يمكن حذف فاتورة في حالة «' . $inv['status'] . '» — يجب أن تكون مسودة', 400);
    }
    if ((float)$inv['paid_amount'] > 0) {
        supplierInvJson(false, 'لا يمكن حذف فاتورة لها مدفوعات', 400);
    }

    $pdo->beginTransaction();

    // بنود الفاتورة: حذف ناعم (deleted_at) للمحافظة على السجل المالي
    $pdo->prepare("
        UPDATE supplier_invoice_items
        SET deleted_at = NOW(), deleted_by = ?
        WHERE supplier_invoice_id = ? AND deleted_at IS NULL
    ")->execute([$_SESSION['user_id'] ?? null, $invoice_id]);

    // حذف الفاتورة نفسها (ناعم)
    $pdo->prepare("
        UPDATE supplier_invoices
        SET deleted_at = NOW(),
            deleted_by = ?,
            status = 'CANCELLED',
            notes = CONCAT(IFNULL(notes, ''), '\n[حُذفت في ', NOW(), ' بواسطة المستخدم #', ?, ']')
        WHERE id = ?
    ")->execute([$_SESSION['user_id'] ?? null, $_SESSION['user_id'] ?? 0, $invoice_id]);

    if (function_exists('logAudit')) {
        logAudit($pdo, 'DELETE', 'supplier_invoices', $invoice_id, $inv['invoice_number'], ['via' => 'delete_supplier_invoice.php']);
    }

    $pdo->commit();
    supplierInvJson(true, 'تم حذف فاتورة المورد بنجاح');

} catch (PDOException $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    error_log("Error deleting supplier invoice #{$invoice_id}: " . $e->getMessage());
    supplierInvJson(false, 'حدث خطأ أثناء حذف فاتورة المورد', 500);
}
