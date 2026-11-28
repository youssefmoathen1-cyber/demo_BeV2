<?php
// pages/financial_reports/Check_movments.php — لوحة تدقيق شاملة للحركة المالية والبيانات
// تتيح اختيار نوع تدقيق، تشغيله وعرض النتائج مع أزرار تصحيح.
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}
require_once '../../config/config.php';
require_once '../../includes/helpers.php';

// صلاحية الوصول: المدير أو المحاسب أو من يملك صلاحية check_movments
if (!isAdminOrAccountant()) {
    if (!hasPermission('check_movments', 'allow_view')) {
        echo "<script>window.location.href = '../../unauthorized.php';</script>";
        exit;
    }
}

// ---------- إعدادات ----------
$allowed_modules = [
    'invoices'    => '🧾 الفواتير المالية والاتساق الحسابي',
    'items'       => '🧩 تطابق بنود الفواتير بزياراتها',
    'payments'    => '💳 الدفعات والسندات (يتيمة/غير مطابقة)',
    'duplicates'  => '🔁 التكرارات (أرقام فواتير/مسمين/مواعيد)',
    'lookalikes'  => '🔁 حالات تُشبه التكرار (بنود متطابقة بالسن/الوصف / زيارة مفوترة مرتين)',
    'patients'    => '👤 بيانات المرضى والموظفين (اسم الأب "-")',
    'overdue'     => '🕒 الفواتير المتأخرة وISSUED القديمة',
];

$module = isset($_GET['module']) ? cleanInput($_GET['module']) : '';
$run    = isset($_GET['run']) ? cleanInput($_GET['run']) : '';

// ---------- عملية التصحيح (POST) ----------
$fix_msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['fix_action'])) {
    $fix = cleanInput($_POST['fix_action']);
    try {
        $pdo->beginTransaction();
        $fixed = 0;
        switch ($fix) {
            case 'status_paid_remaining': // إعادة ضبط حالة PAID التي تبقي رصيداً > 0 إلى PARTIAL
                $st = $pdo->prepare("UPDATE invoices SET status = 'PARTIAL', updated_by = ?, updated_at = NOW()
                                     WHERE status = 'PAID' AND remaining_amount > 0 AND deleted_at IS NULL");
                $st->execute([$_SESSION['user_id'] ?? 0]);
                $fixed = $st->rowCount();
                logAudit($pdo, 'FIX', 'invoices', null, null, ['fixed' => 'PAID->PARTIAL where remaining>0', 'rows' => $fixed]);
                break;
            case 'status_partial_overpaid': // إغلاق الفواتير PARTIAL التي صار paid>=total إلى PAID
                $st = $pdo->prepare("UPDATE invoices SET status = 'PAID', remaining_amount = 0, updated_by = ?, updated_at = NOW()
                                     WHERE status = 'PARTIAL' AND paid_amount >= total_amount AND deleted_at IS NULL");
                $st->execute([$_SESSION['user_id'] ?? 0]);
                $fixed = $st->rowCount();
                logAudit($pdo, 'FIX', 'invoices', null, null, ['fixed' => 'PARTIAL->PAID where paid>=total', 'rows' => $fixed]);
                break;
            case 'father_dash_to_null': // إزالة '-' من father_name في المرضى والموظفين
                $st1 = $pdo->prepare("UPDATE patients SET father_name = NULL, updated_at = NOW() WHERE father_name = '-' AND deleted_at IS NULL");
                $st1->execute();
                $st2 = $pdo->prepare("UPDATE employees SET father_name = NULL, updated_at = NOW() WHERE father_name = '-' AND deleted_at IS NULL");
                $st2->execute();
                $fixed = $st1->rowCount() + $st2->rowCount();
                logAudit($pdo, 'FIX', 'patients/employees', null, null, ['fixed' => "father_name '-' -> NULL", 'rows' => $fixed]);
                break;
            case 'orphan_payments_delete': // حذف دفعات يتيمة (تلك التي تشير إلى receivable غير موجود)
                $st = $pdo->prepare("DELETE p FROM payments p
                                     LEFT JOIN receivables r ON r.id = p.receivable_id
                                     WHERE p.receivable_id IS NOT NULL AND p.deleted_at IS NULL AND r.id IS NULL");
                $st->execute();
                $fixed = $st->rowCount();
                logAudit($pdo, 'FIX', 'payments', null, null, ['fixed' => 'orphan payments deleted', 'rows' => $fixed]);
                break;
            default:
                throw new Exception('إجراء غير معروف');
        }
        $pdo->commit();
        auditCountsClear();
        $fix_msg = "✅ تم تطبيق التصحيح: $fixed سجل/سطر.";
    } catch (Exception $e) {
        $pdo->rollBack();
        $fix_msg = "❌ خطأ في التصحيح: " . $e->getMessage();
    }
}

// ---------- دوال التدقيق ----------
function runInvoicesAudit($pdo) {
    $rows = [];
    // PAID لكن remaining > 0
    $r = $pdo->query("SELECT i.id, i.invoice_number, i.invoice_date, i.total_amount, i.paid_amount, i.remaining_amount, i.status, i.patient_id,
                           CONCAT(p.first_name, ' ', COALESCE(p.father_name,''), ' ', p.last_name) AS patient_name
                      FROM invoices i LEFT JOIN patients p ON p.id=i.patient_id
                      WHERE i.status='PAID' AND i.remaining_amount > 0 AND i.deleted_at IS NULL");
    while ($x = $r->fetch(PDO::FETCH_ASSOC)) {
        $rows[] = [
            'issue' => 'PAID برصيد متبقٍ',
            'invoice_id' => $x['id'],
            'invoice_number' => $x['invoice_number'],
            'invoice_date' => $x['invoice_date'],
            'patient_name' => $x['patient_name'],
            'amount' => $x['total_amount'],
            'paid' => $x['paid_amount'],
            'remaining' => $x['remaining_amount'],
            'status' => $x['status'],
            'fix' => 'status_paid_remaining',
            'fix_label' => 'إلغاء إلى PARTIAL',
        ];
    }
    // ISSUED لكن مدفوع > 0
    $r = $pdo->query("SELECT i.id, i.invoice_number, i.invoice_date, i.total_amount, i.paid_amount, i.remaining_amount, i.status, i.patient_id,
                           CONCAT(p.first_name, ' ', COALESCE(p.father_name,''), ' ', p.last_name) AS patient_name
                      FROM invoices i LEFT JOIN patients p ON p.id=i.patient_id
                      WHERE i.status='ISSUED' AND i.paid_amount > 0 AND i.deleted_at IS NULL");
    while ($x = $r->fetch(PDO::FETCH_ASSOC)) {
        $rows[] = [
            'issue' => 'ISSUED لكن مدفوع',
            'invoice_id' => $x['id'],
            'invoice_number' => $x['invoice_number'],
            'invoice_date' => $x['invoice_date'],
            'patient_name' => $x['patient_name'],
            'amount' => $x['total_amount'],
            'paid' => $x['paid_amount'],
            'remaining' => $x['remaining_amount'],
            'status' => $x['status'],
            'fix' => 'status_partial_overpaid',
            'fix_label' => 'إغلاق إلى PAID',
        ];
    }
    // Overpaid: paid > total
    $r = $pdo->query("SELECT i.id, i.invoice_number, i.invoice_date, i.total_amount, i.paid_amount, i.remaining_amount, i.status, i.patient_id,
                           CONCAT(p.first_name, ' ', COALESCE(p.father_name,''), ' ', p.last_name) AS patient_name
                      FROM invoices i LEFT JOIN patients p ON p.id=i.patient_id
                      WHERE i.status != 'CANCELLED' AND i.deleted_at IS NULL AND i.paid_amount > i.total_amount + 0.01");
    while ($x = $r->fetch(PDO::FETCH_ASSOC)) {
        $rows[] = [
            'issue' => 'مدفوع أكثر من المستحق (' . ($x['paid_amount'] - $x['total_amount']) . '$)',
            'invoice_id' => $x['id'],
            'invoice_number' => $x['invoice_number'],
            'invoice_date' => $x['invoice_date'],
            'patient_name' => $x['patient_name'],
            'amount' => $x['total_amount'],
            'paid' => $x['paid_amount'],
            'remaining' => $x['remaining_amount'],
            'status' => $x['status'],
            'fix' => 'status_partial_overpaid',
            'fix_label' => 'إغلاق إلى PAID',
        ];
    }
    // subtotal != مجموع البنود
    $r = $pdo->query("SELECT i.id, i.invoice_number, i.invoice_date, i.subtotal, i.patient_id,
                           CONCAT(p.first_name, ' ', COALESCE(p.father_name,''), ' ', p.last_name) AS patient_name,
                           COALESCE(SUM(ii.total_price),0) AS items_sum
                      FROM invoices i LEFT JOIN invoice_items ii ON ii.invoice_id=i.id AND ii.deleted_at IS NULL
                      LEFT JOIN patients p ON p.id=i.patient_id
                      WHERE i.deleted_at IS NULL GROUP BY i.id, i.invoice_number, i.invoice_date, i.subtotal, i.patient_id, p.first_name, p.father_name, p.last_name
                      HAVING ABS(i.subtotal - items_sum) > 0.01");
    while ($x = $r->fetch(PDO::FETCH_ASSOC)) {
        $rows[] = [
            'issue' => 'subtotal ≠ مجموع البنود',
            'invoice_id' => $x['id'],
            'invoice_number' => $x['invoice_number'],
            'invoice_date' => $x['invoice_date'],
            'patient_name' => $x['patient_name'],
            'amount' => $x['subtotal'],
            'paid' => 0, 'remaining' => 0,
            'status' => '—',
            'extra' => "subtotal={$x['subtotal']} vs items=" . $x['items_sum'],
            'fix' => null, 'fix_label' => 'مراجعة يدوية',
        ];
    }
    // total != subtotal - discount + tax
    $r = $pdo->query("SELECT i.id, i.invoice_number, i.invoice_date, i.subtotal, i.discount_amount, i.tax_amount, i.total_amount, i.patient_id,
                           CONCAT(p.first_name, ' ', COALESCE(p.father_name,''), ' ', p.last_name) AS patient_name
                      FROM invoices i LEFT JOIN patients p ON p.id=i.patient_id
                      WHERE i.deleted_at IS NULL AND ABS(i.total_amount - (i.subtotal - i.discount_amount + i.tax_amount)) > 0.01");
    while ($x = $r->fetch(PDO::FETCH_ASSOC)) {
        $rows[] = [
            'issue' => 'total != subtotal - خصم + ضريبة',
            'invoice_id' => $x['id'],
            'invoice_number' => $x['invoice_number'],
            'invoice_date' => $x['invoice_date'],
            'patient_name' => $x['patient_name'],
            'amount' => $x['total_amount'],
            'paid' => 0, 'remaining' => 0,
            'status' => '—',
            'extra' => "subtotal={$x['subtotal']}, discount={$x['discount_amount']}, tax={$x['tax_amount']}",
            'fix' => null, 'fix_label' => 'مراجعة يدوية',
        ];
    }
    return $rows;
}

function runItemsAudit($pdo) {
    $rows = [];
    $r = $pdo->query("SELECT i.id, i.invoice_number, i.invoice_date, i.visit_id, i.subtotal, i.patient_id,
                            CONCAT(p.first_name, ' ', COALESCE(p.father_name,''), ' ', p.last_name) AS patient_name,
                            (SELECT COALESCE(SUM(vs.final_price),0) FROM visit_services vs WHERE vs.visit_id=i.visit_id) AS visit_total
                      FROM invoices i
                      LEFT JOIN patients p ON p.id=i.patient_id
                      WHERE i.visit_id IS NOT NULL AND i.status != 'CANCELLED' AND i.deleted_at IS NULL
                        AND ABS(i.subtotal - (SELECT COALESCE(SUM(vs.final_price),0) FROM visit_services vs WHERE vs.visit_id=i.visit_id)) > 0.01
                      ORDER BY i.id");
    while ($x = $r->fetch(PDO::FETCH_ASSOC)) {
        $rows[] = [
            'issue' => 'subtotal ≠ خدمات الزيارة',
            'invoice_id' => $x['id'],
            'invoice_number' => $x['invoice_number'],
            'invoice_date' => $x['invoice_date'],
            'patient_name' => $x['patient_name'],
            'amount' => $x['subtotal'],
            'paid' => 0, 'remaining' => 0, 'status' => '-',
            'extra' => "subtotal={$x['subtotal']} visit_total={$x['visit_total']} visit={$x['visit_id']}",
            'fix' => null, 'fix_label' => 'مراجعة بنود الزيارة',
        ];
    }
    return $rows;
}

function runPaymentsAudit($pdo) {
    $rows = [];
    // دفعات يتيمة
    $r = $pdo->query("SELECT p.id AS pay_id, p.payment_number, p.receipt_number, p.invoice_id, i.invoice_number, i.invoice_date,
                            CONCAT(pt.first_name, ' ', COALESCE(pt.father_name,''), ' ', pt.last_name) AS patient_name,
                            p.amount, p.status, p.created_at, p.receivable_id
                      FROM payments p LEFT JOIN receivables r ON r.id = p.receivable_id
                      LEFT JOIN invoices i ON i.id=p.invoice_id
                      LEFT JOIN patients pt ON pt.id=i.patient_id
                      WHERE p.deleted_at IS NULL AND p.receivable_id IS NOT NULL AND r.id IS NULL");
    while ($x = $r->fetch(PDO::FETCH_ASSOC)) {
        $rows[] = [
            'issue' => 'دفعة يتيمة (سند غير موجود)',
            'invoice_id' => $x['invoice_id'],
            'invoice_number' => $x['invoice_number'],
            'invoice_date' => $x['invoice_date'],
            'patient_name' => $x['patient_name'],
            'amount' => $x['amount'],
            'paid' => 0, 'remaining' => 0,
            'status' => $x['status'],
            'extra' => "payment_id={$x['pay_id']} مرجع receivable_id={$x['receivable_id']}",
            'fix' => 'orphan_payments_delete',
            'fix_label' => 'حذف اليتيمة',
        ];
    }
    // تطابق الدفعات مع receivables
    $r = $pdo->query("SELECT i.id, i.invoice_number, i.invoice_date, i.paid_amount,
                            CONCAT(p.first_name, ' ', COALESCE(p.father_name,''), ' ', p.last_name) AS patient_name,
                            (SELECT COALESCE(SUM(r.amount_in_usd),0) FROM receivables r
                             WHERE r.invoice_id=i.id AND r.status='COMPLETED' AND r.deleted_at IS NULL) AS receipts_usd
                      FROM invoices i
                      LEFT JOIN patients p ON p.id=i.patient_id
                      WHERE i.deleted_at IS NULL AND i.status != 'CANCELLED' AND i.paid_amount > 0
                        AND ABS(i.paid_amount - (SELECT COALESCE(SUM(r.amount_in_usd),0) FROM receivables r
                                                  WHERE r.invoice_id=i.id AND r.transaction_type IN ('PAYMENT','ADVANCE') AND r.status='COMPLETED' AND r.deleted_at IS NULL)) > 0.01
                      ORDER BY i.id");
    while ($x = $r->fetch(PDO::FETCH_ASSOC)) {
        $rows[] = [
            'issue' => 'paid ≠ مجموع السندات',
            'invoice_id' => $x['id'],
            'invoice_number' => $x['invoice_number'],
            'invoice_date' => $x['invoice_date'],
            'patient_name' => $x['patient_name'],
            'amount' => 0,
            'paid' => $x['paid_amount'],
            'remaining' => 0,
            'status' => '—',
            'extra' => "receipts_usd={$x['receipts_usd']}",
            'fix' => null,
            'fix_label' => 'مراجعة يدوية',
        ];
    }
    return $rows;
}

function runDuplicatesAudit($pdo) {
    $rows = [];
    $r = $pdo->query("SELECT invoice_number, COUNT(*) cnt, GROUP_CONCAT(id ORDER BY id) ids
                      FROM invoices WHERE deleted_at IS NULL GROUP BY invoice_number HAVING cnt > 1");
    while ($x = $r->fetch(PDO::FETCH_ASSOC)) {
        $rows[] = [
            'issue' => "رقم فاتورة مكرر (×{$x['cnt']})",
            'invoice_id' => null,
            'invoice_number' => $x['invoice_number'],
            'invoice_date' => null,
            'patient_name' => null,
            'amount' => 0,
            'extra' => "ids={$x['ids']}",
            'fix' => null,
            'fix_label' => 'مراجعة يدوية (خطر عالي)',
        ];
    }
    // مرضين مكررين بنفس الاسم + رقم الهوية
    $r = $pdo->query("SELECT first_name, father_name, last_name, COUNT(*) cnt, GROUP_CONCAT(id) ids, GROUP_CONCAT(patient_number) pnums
                      FROM patients WHERE deleted_at IS NULL AND first_name IS NOT NULL AND last_name IS NOT NULL
                      GROUP BY first_name, father_name, last_name HAVING cnt > 1");
    while ($x = $r->fetch(PDO::FETCH_ASSOC)) {
        $rows[] = [
            'issue' => "اسم مريض مكرر (×{$x['cnt']})",
            'invoice_id' => null,
            'invoice_number' => $x['first_name'] . ' ' . $x['father_name'] . ' ' . $x['last_name'],
            'invoice_date' => null,
            'patient_name' => null,
            'amount' => 0,
            'extra' => "ids={$x['ids']} rqs={$x['pnums']}",
            'fix' => null,
            'fix_label' => 'مراجعة توحيد',
        ];
    }
    return $rows;
}

function runLookalikesAudit($pdo) {
    $rows = [];

    // أسماء الموظفين (للإفصاح عن مُدخل البنود)
    $empNames = [];
    foreach ($pdo->query("SELECT id, CONCAT(IFNULL(first_name,''), ' ', IFNULL(last_name,'')) nm FROM employees")->fetchAll(PDO::FETCH_ASSOC) as $e) {
        $empNames[(int)$e['id']] = trim($e['nm']);
    }

    // (أ) بنود متطابقة داخل نفس الفاتورة: نفس الخدمة + السعر + الكمية + الوصف + رقم السن (js_tooth)
    $r = $pdo->query("SELECT MIN(i.id) AS inv_id,
                             MIN(i.invoice_number) AS invoice_number,
                             MIN(i.invoice_date) AS invoice_date,
                             MIN(i.status) AS status,
                             MIN(i.visit_id) AS visit_id,
                             MIN(i.total_amount) AS total_amount,
                             MIN(CONCAT(p.first_name, ' ', COALESCE(p.father_name,''), ' ', p.last_name)) AS patient_name,
                             MIN(s.service_name_ar) AS service_name,
                             MIN(ii.item_description_ar) AS item_descr,
                             MIN(COALESCE(NULLIF(TRIM(ii.js_tooth),''),'—')) AS teeth,
                             MIN(ii.total_price) AS price,
                             COUNT(*) AS cnt,
                             GROUP_CONCAT(DISTINCT ii.created_by) AS creators
                      FROM invoice_items ii
                      JOIN invoices i ON ii.invoice_id = i.id
                      JOIN patients p ON p.id = i.patient_id
                      LEFT JOIN services s ON s.id = ii.service_id
                      WHERE ii.deleted_at IS NULL AND i.deleted_at IS NULL AND i.status != 'CANCELLED'
                      GROUP BY i.id, ii.service_id, ii.item_description_ar, ii.total_price, ii.quantity,
                               COALESCE(NULLIF(TRIM(ii.js_tooth),''),'')
                      HAVING COUNT(*) > 1
                      ORDER BY inv_id");
    while ($x = $r->fetch(PDO::FETCH_ASSOC)) {
        $extraRows = (int)$x['cnt'] - 1;
        $inflated  = $extraRows * (float)$x['price'];
        $names = [];
        foreach (array_filter(array_map('trim', explode(',', $x['creators']))) as $cid) {
            $names[] = ($empNames[(int)$cid] ?? ('#' . $cid));
        }
        $rows[] = [
            'issue' => "بنود متطابقة داخل الفاتورة (×{$x['cnt']})",
            'invoice_id' => $x['inv_id'],
            'invoice_number' => $x['invoice_number'],
            'invoice_date' => $x['invoice_date'],
            'patient_name' => $x['patient_name'],
            'amount' => $x['total_amount'],
            'paid' => 0, 'remaining' => 0,
            'status' => $x['status'],
            'extra' => "الخدمة: {$x['service_name']} — «{$x['item_descr']}» | رقم السن: {$x['teeth']} | " . number_format($x['price'],2) . '$ | وزن المكرر ' . $extraRows . ' صف (+' . number_format($inflated,2) . '$) | زيارة#' . $x['visit_id'] . ' | أدخلها: ' . (implode('، ', $names) ?: '-'),
            'fix' => null,
            'fix_label' => 'مراجعة يدوية',
        ];
    }

    // (ب) نفس الخدمة على أكثر من فاتورة لنفس الزيارة (فوترة مضاعفة للزيارة الواحدة)
    $r = $pdo->query("SELECT MIN(CONCAT(p.first_name, ' ', COALESCE(p.father_name,''), ' ', p.last_name)) AS patient_name,
                             MIN(p.patient_number) AS patient_number,
                             i.visit_id,
                             ii.service_id,
                             MIN(s.service_name_ar) AS service_name,
                             COUNT(DISTINCT i.id) AS invoices_cnt,
                             GROUP_CONCAT(DISTINCT CONCAT(i.invoice_number, ' (', DATE_FORMAT(i.invoice_date, '%Y-%m-%d'), ')') ORDER BY i.invoice_number) AS invs,
                             COUNT(*) AS item_rows,
                             MIN(ii.total_price) AS price
                      FROM invoice_items ii
                      JOIN invoices i ON ii.invoice_id = i.id
                      JOIN patients p ON p.id = i.patient_id
                      LEFT JOIN services s ON s.id = ii.service_id
                      WHERE ii.deleted_at IS NULL AND i.deleted_at IS NULL AND i.status != 'CANCELLED' AND i.visit_id IS NOT NULL
                      GROUP BY i.visit_id, ii.service_id, p.id
                      HAVING COUNT(DISTINCT i.id) > 1
                      ORDER BY i.visit_id");
    while ($x = $r->fetch(PDO::FETCH_ASSOC)) {
        $rows[] = [
            'issue' => $x['service_name'] . ' على ' . $x['invoices_cnt'] . ' فواتير لنفس الزيارة',
            'invoice_id' => null,
            'invoice_number' => $x['invs'],
            'invoice_date' => null,
            'patient_name' => $x['patient_name'] . ' (' . $x['patient_number'] . ')',
            'amount' => $x['price'] * $x['item_rows'],
            'paid' => 0, 'remaining' => 0,
            'status' => '—',
            'extra' => 'زيارة#' . $x['visit_id'] . ' | الخدمة: ' . $x['service_name'] . ' (' . number_format($x['price'],2) . '$) | إجمالي البنود عبر الفواتير: ' . $x['item_rows'],
            'fix' => null,
            'fix_label' => 'مراجعة توحيد الفاتورة',
        ];
    }

    return $rows;
}

function runPatientsAudit($pdo) {
    $rows = [];
    $r = $pdo->query("SELECT 'patients' AS tbl, id, first_name, father_name, last_name,
                           CONCAT(first_name, ' ', COALESCE(father_name,''), ' ', last_name) AS patient_name
                      FROM patients WHERE father_name = '-' AND deleted_at IS NULL
                      UNION ALL
                      SELECT 'employees', id, first_name, father_name, last_name,
                           CONCAT(first_name, ' ', COALESCE(father_name,''), ' ', last_name) AS patient_name
                      FROM employees WHERE father_name = '-' AND deleted_at IS NULL");
    while ($x = $r->fetch(PDO::FETCH_ASSOC)) {
        $rows[] = [
            'issue' => "اسم الأب = '-' في {$x['tbl']}",
            'invoice_id' => $x['id'],
            'invoice_number' => $x['patient_name'],
            'invoice_date' => null,
            'patient_name' => $x['patient_name'],
            'amount' => 0,
            'extra' => "table={$x['tbl']}",
            'fix' => 'father_dash_to_null',
            'fix_label' => 'تحويل إلى NULL',
        ];
    }
    return $rows;
}

function runOverdueAudit($pdo) {
    $rows = [];
    // المتأخرة فعلياً: أي فاتورة غير مدفوعة (ISSUED/PARTIAL/OVERDUE) تجاوزت تاريخ الاستحقاق
    // (أو 30 يوماً من الإنشاء إن غاب due_date) ولا يزال عليها رصيد
    $r = $pdo->query("SELECT i.id, i.invoice_number, i.invoice_date, i.patient_id,
                            i.total_amount, i.paid_amount, i.remaining_amount, i.status, i.due_date, i.created_at,
                            CONCAT(p.first_name, ' ', COALESCE(p.father_name,''), ' ', p.last_name) AS patient_name,
                            DATEDIFF(CURDATE(), COALESCE(i.due_date, DATE(i.created_at) + INTERVAL 30 DAY)) AS days_late
                      FROM invoices i LEFT JOIN patients p ON p.id=i.patient_id
                      WHERE i.deleted_at IS NULL
                        AND i.status IN ('ISSUED','PARTIAL','OVERDUE')
                        AND i.remaining_amount > 0.01
                        AND COALESCE(i.due_date, DATE(i.created_at) + INTERVAL 30 DAY) < CURDATE()
                      ORDER BY days_late DESC, i.id ASC");
    while ($x = $r->fetch(PDO::FETCH_ASSOC)) {
        $dueRef = !empty($x['due_date']) ? 'استحقاق ' . $x['due_date'] : 'بلا تاريخ استحقاق (30 يوماً من الإنشاء)';
        $rows[] = [
            'issue' => "متأخرة {$x['days_late']} يوماً ({$x['remaining_amount']}$ متبقي)",
            'invoice_id' => $x['id'],
            'invoice_number' => $x['invoice_number'],
            'invoice_date' => $x['invoice_date'],
            'patient_name' => $x['patient_name'],
            'amount' => $x['total_amount'],
            'paid' => $x['paid_amount'],
            'remaining' => $x['remaining_amount'],
            'status' => $x['status'],
            'extra' => "{$dueRef} | أُنشئت {$x['created_at']}",
            'fix' => null,
            'fix_label' => 'تذكير/تحصيل يدوي',
        ];
    }
    return $rows;
}

// ---------- تشغيل التدقيق المختار ----------
$audit_results = [];
$audit_total = 0;
if ($run && isset($allowed_modules[$module])) {
    // تعيين صحيح للدوال — نستخدم مصفوفة صريحة
    $map = [
        'invoices'   => 'runInvoicesAudit',
        'items'      => 'runItemsAudit',
        'payments'   => 'runPaymentsAudit',
        'duplicates' => 'runDuplicatesAudit',
        'lookalikes' => 'runLookalikesAudit',
        'patients'   => 'runPatientsAudit',
        'overdue'    => 'runOverdueAudit',
    ];
    $audit_results = $map[$module]($pdo);
    $audit_total = count($audit_results);
}

/**
 * عدّاد سريع لكل الفئات: استعلامات COUNT خفيفة بدل تشغيل التدقيقات كاملة،
 * مع كاش ملفات 5 دقائق (كان يُمسح الجداول ×6 في كل تحميل صفحة)
 */
function auditCountsAll($pdo): array {
    $cacheFile = __DIR__ . '/../../cache/audit_counts.json';
    if (is_file($cacheFile) && (time() - (int)filemtime($cacheFile)) < 300) {
        $c = json_decode((string)@file_get_contents($cacheFile), true);
        if (is_array($c)) return $c;
    }
    try {
        $row = $pdo->query("
            SELECT
              (SELECT COUNT(*) FROM invoices WHERE status='PAID' AND remaining_amount>0 AND deleted_at IS NULL)
            + (SELECT COUNT(*) FROM invoices WHERE status='ISSUED' AND paid_amount>0 AND deleted_at IS NULL)
            + (SELECT COUNT(*) FROM invoices WHERE status<>'CANCELLED' AND deleted_at IS NULL AND paid_amount>total_amount+0.01)
            + (SELECT COUNT(*) FROM (
                 SELECT i.id FROM invoices i
                 LEFT JOIN invoice_items ii ON ii.invoice_id=i.id AND ii.deleted_at IS NULL
                 WHERE i.deleted_at IS NULL GROUP BY i.id, i.subtotal
                 HAVING ABS(i.subtotal - COALESCE(SUM(ii.total_price),0)) > 0.01
               ) t1)
            + (SELECT COUNT(*) FROM invoices i WHERE i.deleted_at IS NULL
               AND ABS(i.total_amount - (i.subtotal - i.discount_amount + i.tax_amount)) > 0.01) AS invoices,
            (SELECT COUNT(*) FROM invoices i
             WHERE i.visit_id IS NOT NULL AND i.status<>'CANCELLED' AND i.deleted_at IS NULL
               AND ABS(i.subtotal - (SELECT COALESCE(SUM(vs.final_price),0) FROM visit_services vs WHERE vs.visit_id=i.visit_id)) > 0.01) AS items,
            (SELECT COUNT(*) FROM payments p LEFT JOIN receivables r ON r.id=p.receivable_id
             WHERE p.receivable_id IS NOT NULL AND p.deleted_at IS NULL AND r.id IS NULL)
            + (SELECT COUNT(*) FROM (
                 SELECT i.id FROM invoices i
                 LEFT JOIN patients pp ON pp.id=i.patient_id
                 WHERE i.deleted_at IS NULL AND i.status<>'CANCELLED' AND i.paid_amount>0
                   AND ABS(i.paid_amount - (SELECT COALESCE(SUM(r2.amount_in_usd),0) FROM receivables r2
                       WHERE r2.invoice_id=i.id AND r2.transaction_type IN ('PAYMENT','ADVANCE')
                         AND r2.status='COMPLETED' AND r2.deleted_at IS NULL)) > 0.01
               ) t2) AS payments,
            (SELECT COUNT(*) FROM (SELECT invoice_number FROM invoices WHERE deleted_at IS NULL GROUP BY invoice_number HAVING COUNT(*)>1) d1)
            + (SELECT COUNT(*) FROM (SELECT first_name, father_name, last_name FROM patients
               WHERE deleted_at IS NULL AND first_name IS NOT NULL AND last_name IS NOT NULL
               GROUP BY first_name, father_name, last_name HAVING COUNT(*)>1) d2) AS duplicates,
            (SELECT COUNT(*) FROM patients  WHERE father_name='-' AND deleted_at IS NULL)
            + (SELECT COUNT(*) FROM employees WHERE father_name='-' AND deleted_at IS NULL) AS patients,
            (SELECT COUNT(*) FROM invoices WHERE deleted_at IS NULL
               AND status IN ('ISSUED','PARTIAL','OVERDUE')
               AND remaining_amount > 0.01
               AND COALESCE(due_date, DATE(created_at) + INTERVAL 30 DAY) < CURDATE()) AS overdue,
            (SELECT COUNT(*) FROM (
                 SELECT i.id FROM invoice_items ii
                 JOIN invoices i ON ii.invoice_id = i.id
                 WHERE ii.deleted_at IS NULL AND i.deleted_at IS NULL AND i.status <> 'CANCELLED'
                 GROUP BY i.id, ii.service_id, ii.item_description_ar, ii.total_price, ii.quantity,
                          COALESCE(NULLIF(TRIM(ii.js_tooth),''),'')
                 HAVING COUNT(*) > 1
               ) t3)
            + (SELECT COUNT(*) FROM (
                 SELECT i.patient_id, i.visit_id, ii.service_id FROM invoice_items ii
                 JOIN invoices i ON ii.invoice_id = i.id
                 WHERE ii.deleted_at IS NULL AND i.deleted_at IS NULL AND i.status <> 'CANCELLED' AND i.visit_id IS NOT NULL
                 GROUP BY i.patient_id, i.visit_id, ii.service_id
                 HAVING COUNT(DISTINCT i.id) > 1
               ) t4) AS lookalikes
        ")->fetch(PDO::FETCH_ASSOC);
        $counts = array_map('intval', $row);
    } catch (Exception $e) {
        error_log('auditCountsAll: ' . $e->getMessage());
        $counts = ['invoices'=>0,'items'=>0,'payments'=>0,'duplicates'=>0,'lookalikes'=>0,'patients'=>0,'overdue'=>0];
    }
    @file_put_contents($cacheFile, json_encode($counts));
    return $counts;
}

/** تصفير كاش العدّادات بعد أي تصحيح */
function auditCountsClear(): void {
    $f = __DIR__ . '/../../cache/audit_counts.json';
    if (is_file($f)) @unlink($f);
}
    
// عزل متغيرات الصفحة قبل تضمين الهيدر:
// القائمة الجانبية تستخدم $module كمتغير حلقة عام فتبطّل قيمتنا (سبب عطل عرض النتائج)
$module_key   = $module;
$module_label = $allowed_modules[$module_key] ?? '';

include '../../includes/header.php';
?>
<style>
/* أزرار موحدة بنفس نظام الصفحات الأخرى */
.toolbar-btn-modern{display:inline-flex;align-items:center;justify-content:center;gap:.5rem;height:42px;padding:0 1.25rem;border-radius:12px;font-size:.85rem;font-weight:600;line-height:1;border:1px solid transparent;cursor:pointer;text-decoration:none;transition:all .2s ease;width:100%}
.toolbar-btn-modern i{font-size:1rem}
.toolbar-btn-modern:hover{text-decoration:none;transform:translateY(-2px)}
.toolbar-btn-modern:active{transform:translateY(0)}
.tb-danger{background:linear-gradient(135deg,var(--primary,#0d6efd),color-mix(in srgb,var(--primary,#0d6efd) 75%,#000));color:#fff;box-shadow:0 4px 14px color-mix(in srgb,var(--primary,#0d6efd) 35%,transparent)}
.tb-danger:hover{color:#fff;box-shadow:0 8px 22px color-mix(in srgb,var(--primary,#0d6efd) 45%,transparent)}
.tb-ghost{background:var(--card-bg,#fff);border-color:var(--border,#dee2e6);color:var(--text-color,#212529)}
.tb-ghost:hover{border-color:var(--primary,#0d6efd);color:var(--primary,#0d6efd);background:color-mix(in srgb,var(--primary,#0d6efd) 6%,transparent);box-shadow:none}
.btn-fix-modern{border-radius:10px;font-weight:600;font-size:.78rem;padding:.35rem .85rem;border:1px solid var(--success,#198754);color:var(--success,#198754);background:transparent;transition:all .2s ease}
.btn-fix-modern:hover{background:var(--success,#198754);color:#fff;transform:translateY(-1px)}
.audit-card{border-radius:14px;padding:.9rem .75rem;text-align:center;text-decoration:none;display:flex;align-items:center;justify-content:space-between;gap:.5rem;border:1px solid;transition:all .2s ease}
.audit-card:hover{transform:translateY(-2px);text-decoration:none}
.audit-card.ok{background:rgba(25,135,84,.08);border-color:rgba(25,135,84,.4);color:inherit}
.audit-card.bad{background:rgba(220,53,69,.08);border-color:rgba(220,53,69,.4);color:inherit}
</style>
<div class="container-fluid py-3 px-3 px-md-4">
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-clipboard-data me-2"></i> لوحة تدقيق الحركة المالية</h2>
                <p class="mb-0 small">فحص شامل لسلامة البيانات المحاسبية مع خيارات تصحيح فورية — طبّق التصحيحات بحذر.</p>
            </div>
            <a href="accounting_review.php" class="btn btn-light"><i class="bi bi-clipboard2-check me-1"></i>الحالات المحاسبية المعلّقة</a>
        </div>
    </div>

    <?php if ($fix_msg): ?>
        <div class="alert alert-dismissible fade show mt-3 <?= strpos($fix_msg,'✅')===0 ? 'alert-success' : 'alert-danger' ?>">
            <?= htmlspecialchars($fix_msg) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <!-- اختيار نوع التدقيق -->
    <div class="card mb-4 fade-in-up">
        <div class="card-header d-flex justify-content-between align-items-center">
            <span class="fw-bold">اختر نوع التدقيق</span>
        </div>
        <div class="card-body">
            <form method="get" class="row g-3">
                <div class="col-md-8">
                    <select name="module" class="form-select" required>
                        <option value="">-- اختر فئة التدقيق --</option>
                        <?php foreach ($allowed_modules as $key => $label): ?>
                            <option value="<?= $key ?>" <?= ($module == $key) ? 'selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2 d-grid">
                    <button type="submit" name="run" value="1" class="toolbar-btn-modern tb-danger">
                        <i class="bi bi-play-circle"></i> تشغيل التدقيق
                    </button>
                </div>
                <?php if ($module): ?>
                    <div class="col-md-2 d-grid">
                        <a href="Check_movments.php" class="toolbar-btn-modern tb-ghost">
                            <i class="bi bi-arrow-counterclockwise"></i> إعادة ضبط
                        </a>
                    </div>
                <?php endif; ?>
            </form>
        </div>
    </div>

    <?php if ($run && $audit_total > 0): ?>
        <!-- نتائج التدقيق -->
        <div class="card fade-in-up">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span class="fw-bold">نتائج التدقيق: <?= htmlspecialchars($module_label) ?></span>
                <span class="badge bg-danger"><?= $audit_total ?> مشكلة</span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover table-sm align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>#</th>
                                <th>المشكلة</th>
                                <th>التاريخ</th>
                                <th>رقم الفاتورة</th>
                                <th>معرف الفاتورة</th>
                                <th>المريض</th>
                                <th>المبلغ</th>
                                <th>المدفوع/المتبقي</th>
                                <th>الحالة</th>
                                <th>تفاصيل</th>
                                <th class="text-center">إجراء التصحيح</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($audit_results as $i => $row): ?>
                                <tr>
                                    <td><?= $i+1 ?></td>
                                    <td><span class="badge bg-warning text-dark"><?= htmlspecialchars($row['issue']) ?></span></td>
                                    <td><?= $row['invoice_date'] ? htmlspecialchars($row['invoice_date']) : '-' ?></td>
                                    <td><?= htmlspecialchars($row['invoice_number']) ?></td>
                                    <td><?= $row['invoice_id'] ?? '-' ?></td>
                                    <td><?= htmlspecialchars($row['patient_name'] ?? '-') ?></td>
                                    <td><?= ($row['amount'] > 0) ? number_format($row['amount'],2) : '-' ?></td>
                                    <td>
                                        <?php if ($row['paid'] || $row['remaining']): ?>
                                            <?= number_format($row['paid'],2) ?> / <?= number_format($row['remaining'],2) ?>
                                        <?php else: ?>—<?php endif; ?>
                                    </td>
                                    <td><?= $row['status'] ?? '-' ?></td>
                                    <td><small class="text-muted"><?= htmlspecialchars($row['extra'] ?? '') ?></small></td>
                                    <td class="text-center">
                                        <?php if ($row['fix']): ?>
                                            <form method="post" onsubmit="return confirm('تأكيد تطبيق تصحيح: <?= htmlspecialchars(addslashes($row['fix_label']), ENT_QUOTES) ?>؟')">
                                                <input type="hidden" name="csrf_token" value="<?= function_exists('csrf_token') ? csrf_token() : '' ?>">
                                                <input type="hidden" name="fix_action" value="<?= $row['fix'] ?>">
                                                <button type="submit" class="btn-fix-modern"><?= $row['fix_label'] ?></button>
                                            </form>
                                        <?php else: ?>
                                            <span class="text-muted small">يدوي</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    <?php elseif ($run && $audit_total == 0): ?>
        <div class="alert alert-success fade-in-up">✅ لا توجد مشكلات في هذه الفئة. النظام نظيف.</div>
    <?php endif; ?>

    <!-- خلاصة سريعة لكل الفئات (عدّادات خفيفة مُخزَّنة مؤقتاً) -->
    <div class="card mt-4 fade-in-up">
        <div class="card-header fw-bold d-flex justify-content-between align-items-center">
            <span>ملخص التدقيق السريع</span>
            <small class="text-muted"><i class="bi bi-arrow-clockwise me-1"></i>يُحدَّث تلقائياً كل 5 دقائق</small>
        </div>
        <div class="card-body">
            <div class="row g-3">
                <?php
                $counts = auditCountsAll($pdo);
                foreach ($allowed_modules as $key => $label):
                    $cnt = (int)($counts[$key] ?? 0);
                ?>
                    <div class="col-md-4">
                        <a href="?module=<?= $key ?>&run=1" class="audit-card <?= ($cnt == 0) ? 'ok' : 'bad' ?>">
                            <strong class="small"><?= $label ?></strong>
                            <span class="badge <?= ($cnt == 0) ? 'bg-success' : 'bg-danger' ?>"><?= $cnt ?></span>
                        </a>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>

<?php include '../../includes/footer.php'; ?>
