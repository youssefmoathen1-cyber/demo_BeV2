<?php
// api/v1/resources/invoices.php
/**
 * موارد الفواتير لـ API v1 — قراءة فقط
 * بوابة RBAC (موديول invoices) تُفحص في النواة، وصلاحيات مستوى المورد
 * تُطبَّق هنا عبر scopeWhereSql بنفس سياسة الواجهات (invoice).
 * ملاحظة: معاملات scope مسماة (rp_*) لذا كل معاملات هذا المورد مسماة.
 */

function api_invoices_list($pdo, array $routeParams, array $query, array $ctx): array
{
    [$page, $perPage, $offset] = api_pagination($query);

    $scope = (new ResourcePermissions($pdo))->scopeWhereSql('invoice', 'i', $ctx);

    try {
        $patientId = api_int_param($query, 'patient_id');
        $status    = api_status_filter($query, 'status', ['DRAFT', 'ISSUED', 'PARTIAL', 'PAID', 'OVERDUE', 'CANCELLED']);
    } catch (InvalidArgumentException $e) {
        return [400, ApiResponse::error(400, $e->getMessage())];
    }

    $where  = [$scope['sql'], 'i.deleted_at IS NULL'];
    $params = $scope['params'];

    if ($patientId !== null) {
        $where[]            = 'i.patient_id = :patient_id';
        $params['patient_id'] = $patientId;
    }
    if ($status !== '') {
        $where[]         = 'i.status = :status';
        $params['status'] = $status;
    }

    $whereSql = implode(' AND ', $where);

    $countStmt = $pdo->prepare("SELECT COUNT(*) FROM invoices i WHERE {$whereSql}");
    $countStmt->execute($params);
    $total = (int)$countStmt->fetchColumn();

    $stmt = $pdo->prepare("
        SELECT i.id, i.invoice_number, i.patient_id,
               CONCAT_WS(' ', p.first_name, p.father_name, p.last_name) AS patient_name,
               i.invoice_date, i.total_amount, i.paid_amount, i.remaining_amount,
               i.currency, i.status, i.created_by, i.created_at
        FROM invoices i
        LEFT JOIN patients p ON p.id = i.patient_id
        WHERE {$whereSql}
        ORDER BY i.id DESC
        LIMIT " . (int)$perPage . " OFFSET " . (int)$offset . "
    ");
    $stmt->execute($params);

    return [200, ApiResponse::success($stmt->fetchAll(PDO::FETCH_ASSOC), 'قائمة الفواتير', [
        'pagination' => [
            'page'        => $page,
            'per_page'    => $perPage,
            'total'       => $total,
            'total_pages' => (int)ceil($total / max($perPage, 1)),
        ],
    ])];
}

function api_invoices_show($pdo, array $routeParams, array $query, array $ctx): array
{
    $scope = (new ResourcePermissions($pdo))->scopeWhereSql('invoice', 'i', $ctx);

    $stmt = $pdo->prepare("
        SELECT i.id, i.invoice_number, i.patient_id,
               CONCAT_WS(' ', p.first_name, p.father_name, p.last_name) AS patient_name,
               i.visit_id, i.doctor_id, i.invoice_date, i.due_date,
               i.subtotal, i.tax_amount, i.discount_amount, i.total_amount,
               i.paid_amount, i.remaining_amount, i.currency, i.status,
               i.notes, i.created_by, i.created_at, i.updated_at
        FROM invoices i
        LEFT JOIN patients p ON p.id = i.patient_id
        WHERE i.id = :id AND i.deleted_at IS NULL AND {$scope['sql']}
    ");
    $stmt->execute($scope['params'] + ['id' => (int)$routeParams['id']]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($row === false) {
        // 404 بدل 403 كي لا يكشف الطرف الخارجي بوجود فواتير خارج نطاقه
        return [404, ApiResponse::error(404, 'الفاتورة غير موجودة')];
    }
    return [200, ApiResponse::success($row)];
}
