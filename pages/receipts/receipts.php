<?php
// pages/Receivables/Receivables.php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

checkPermission('Receivables', 'allow_view');

// معالجة الفلترة والبحث
$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$status = isset($_GET['status']) ? $_GET['status'] : '';
$from_date = isset($_GET['from_date']) ? $_GET['from_date'] : '';
$to_date = isset($_GET['to_date']) ? $_GET['to_date'] : '';
$receipt_method = isset($_GET['receipt_method']) ? $_GET['receipt_method'] : '';

// إعداد الترحيل
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 20;
$offset = ($page - 1) * $limit;

// بناء استعلام SQL
$where_conditions = []; // عرض المقبوضات yما في ذلك المحذوفة (حذف ناعم)
$params = [];

if (!isAdminOrAccountant()) {
    $where_conditions[] = "(r.created_by = ? OR EXISTS (
        SELECT 1 FROM invoices i 
        JOIN patient_visits pv ON i.visit_id = pv.id 
        JOIN employees e ON pv.doctor_id = e.id 
        WHERE i.id = r.invoice_id AND e.user_id = ?
    ))";
    $params[] = $_SESSION['user_id'];
    $params[] = $_SESSION['user_id'];
}

if (!empty($search)) {
    $where_conditions[] = "(i.invoice_number LIKE ? OR p.first_name LIKE ? OR p.last_name LIKE ? OR p.patient_number LIKE ?)";
    $search_param = "%{$search}%";
    $params[] = $search_param;
    $params[] = $search_param;
    $params[] = $search_param;
    $params[] = $search_param;
}

if (!empty($receipt_method)) {
    $where_conditions[] = "r.receipt_method = ?";
    $params[] = $receipt_method;
}

if (!empty($from_date)) {
    $where_conditions[] = "DATE(r.payment_date) >= ?";
    $params[] = $from_date;
}

if (!empty($to_date)) {
    $where_conditions[] = "DATE(r.payment_date) <= ?";
    $params[] = $to_date;
}

$where_clause = implode(" AND ", $where_conditions);

// جلب إجمالي عدد السجلات
try {
    $count_sql = "SELECT COUNT(*) as total 
                   FROM Receivables r
                   LEFT JOIN invoices i ON r.invoice_id = i.id
                   LEFT JOIN patients p ON i.patient_id = p.id
                   WHERE {$where_clause}";
    $stmt = $pdo->prepare($count_sql);
    $stmt->execute($params);
    $total_records = $stmt->fetch(PDO::FETCH_ASSOC)['total'];
    $total_pages = ceil($total_records / $limit);
} catch (PDOException $e) {
    error_log("Error counting Receivables: " . $e->getMessage());
    $total_records = 0;
    $total_pages = 0;
}

// جلب بيانات المقبوضات
$Receivables = [];
try {
    $sql = "SELECT r.*, 
                   i.invoice_number, i.total_amount as invoice_total, i.status as invoice_status,
                   p.id as patient_id, p.first_name, p.father_name, p.last_name, p.patient_number
            FROM Receivables r
            LEFT JOIN invoices i ON r.invoice_id = i.id
            LEFT JOIN patients p ON i.patient_id = p.id
            WHERE {$where_clause}
            ORDER BY r.payment_date DESC, r.created_at DESC
            LIMIT {$limit} OFFSET {$offset}";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $Receivables = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching Receivables: " . $e->getMessage());
    showMessage('danger', 'حدث خطأ في جلب البيانات');
}

// جلب إجماليات المقبوضات
$totals = [];
try {
    $totals_sql = "SELECT 
                        COUNT(*) as total_Receivables,
                        SUM(r.amount) as total_amount,
                        AVG(r.amount) as average_amount
                   FROM Receivables r
                   WHERE {$where_clause} AND r.deleted_at IS NULL";
    $stmt = $pdo->prepare($totals_sql);
    $stmt->execute($params);
    $totals = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching totals: " . $e->getMessage());
    $totals = ['total_Receivables' => 0, 'total_amount' => 0, 'average_amount' => 0];
}

$currency_symbol = getSystemSetting('currency_symbol', 'financial', '$');
$default_currency = getSystemSetting('default_currency', 'financial', 'USD');

// تعريف طرق السداد
$receipt_methods = [
    'CASH' => 'نقدي',
    'BANK_TRANSFER' => 'تحويل بنكي',
    'CREDIT_CARD' => 'بطاقة ائتمان',
    'CHEQUE' => 'شيك',
    'INSURANCE' => 'تأمين'
];

$receipt_method_colors = [
    'CASH' => 'active',
    'BANK_TRANSFER' => 'info',
    'CREDIT_CARD' => 'info',
    'CHEQUE' => 'pending',
    'INSURANCE' => 'disabled'
];

include '../../includes/header.php';
?>

<div class="container-fluid">

    <!-- بطاقات الإحصائيات -->
    <div class="row mb-4">
        <div class="col-md-3">
            <div class="card bg-primary text-white">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="mb-0">إجمالي المقبوضات</h6>
                            <h3 class="mb-0"><?php echo number_format($totals['total_Receivables'] ?? 0); ?></h3>
                        </div>
                        <i class="fas fa-receipt fa-2x opacity-50"></i>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card bg-success text-white">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="mb-0">إجمالي المبلغ</h6>
                            <h3 class="mb-0"><?php echo $currency_symbol . ' ' . number_format($totals['total_amount'] ?? 0, 2); ?></h3>
                        </div>
                        <i class="fas fa-money-bill-wave fa-2x opacity-50"></i>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card bg-info text-white">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="mb-0">متوسط القبض</h6>
                            <h3 class="mb-0"><?php echo $currency_symbol . ' ' . number_format($totals['average_amount'] ?? 0, 2); ?></h3>
                        </div>
                        <i class="fas fa-chart-line fa-2x opacity-50"></i>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card bg-warning text-white">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h6 class="mb-0">هذا الشهر</h6>
                            <?php
                            $month_total = 0;
                            try {
                                $monthWhere = ["MONTH(r.receipt_date) = MONTH(CURDATE())", "YEAR(r.receipt_date) = YEAR(CURDATE())"];
                                $monthParams = [];
                                if (!isAdminOrAccountant()) {
                                    $monthWhere[] = "(r.created_by = ? OR EXISTS (
                                        SELECT 1 FROM invoices i 
                                        JOIN patient_visits pv ON i.visit_id = pv.id 
                                        JOIN employees e ON pv.doctor_id = e.id 
                                        WHERE i.id = r.invoice_id AND e.user_id = ?
                                    ))";
                                    $monthParams[] = $_SESSION['user_id'];
                                    $monthParams[] = $_SESSION['user_id'];
                                }
                                $monthClause = implode(' AND ', $monthWhere);
                                $stmt = $pdo->prepare("SELECT COALESCE(SUM(r.amount), 0) as total FROM Receivables r WHERE " . $monthClause . " AND r.deleted_at IS NULL");
                                $stmt->execute($monthParams);
                                $month_total = $stmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0;
                            } catch (PDOException $e) {
                                error_log("Error fetching monthly total: " . $e->getMessage());
                            }
                            ?>
                            <h3 class="mb-0"><?php echo $currency_symbol . ' ' . number_format($month_total, 2); ?></h3>
                        </div>
                        <i class="fas fa-calendar-alt fa-2x opacity-50"></i>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- فلترة البحث -->
    <div class="form-card role-card card-item mb-3">
        <div class="card-item-header">
            <h5 class="mb-0"><i class="fas fa-filter ms-2"></i> فلترة النتائج</h5>
        </div>
        <div class="card-item-body">
            <form method="GET" action="" class="row g-3">
                <div class="col-md-3">
                    <label class="form-label">بحث</label>
                    <input type="text" name="search" class="form-control" placeholder="رقم الفاتورة / اسم المريض / رقم المريض" value="<?php echo htmlspecialchars($search); ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label">طريقة السداد</label>
                    <select name="receipt_method" class="form-select">
                        <option value="">الكل</option>
                        <?php foreach ($receipt_methods as $key => $value): ?>
                        <option value="<?php echo $key; ?>" <?php echo $receipt_method == $key ? 'selected' : ''; ?>><?php echo $value; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">من تاريخ</label>
                    <input type="date" name="from_date" class="form-control" value="<?php echo htmlspecialchars($from_date); ?>">
                </div>
                <div class="col-md-2">
                    <label class="form-label">إلى تاريخ</label>
                    <input type="date" name="to_date" class="form-control" value="<?php echo htmlspecialchars($to_date); ?>">
                </div>
                <div class="col-md-3 d-flex align-items-end">
                    <button type="submit" class="btn btn-primary me-2">
                        <i class="fas fa-search me-1"></i> بحث
                    </button>
                    <a href="Receivables.php" class="btn btn-secondary">
                        <i class="fas fa-undo me-1"></i> إعادة تعيين
                    </a>
                </div>
            </form>
        </div>
    </div>

    <!-- جدول المقبوضات -->
    <div class="card">
        <div class="card-header">
            <h5 class="mb-0"><i class="fas fa-list me-2"></i> قائمة المقبوضات</h5>
        </div>
        <div class="card-body">
            <?php if (empty($Receivables)): ?>
            <div class="alert alert-info text-center">
                <i class="fas fa-info-circle me-2"></i>
                لا توجد مقبوضات مسجلة
            </div>
            <?php else: ?>
            <div class="table-responsive">
                <table class="table table-hover table-striped">
                    <thead class="table-light">
                        <tr>
                            <th>#</th>
                            <th>رقم الإيصال</th>
                            <th>رقم الفاتورة</th>
                            <th>المريض</th>
                            <th>تاريخ القبض</th>
                            <th>طريقة السداد</th>
                            <th>المبلغ</th>
                            <th>المرجع</th>
                            <th>الإجراءات</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($Receivables as $index => $receipt): ?>
                        <tr>
                            <td><?php echo $offset + $index + 1; ?></td>
                            <td>
                                <span class="system-badge disabled">RCP-<?php echo str_pad($receipt['id'], 6, '0', STR_PAD_LEFT); ?></span>
                                <?php if (!empty($receipt['deleted_at'])): ?><br><span class="system-badge inactive">محذوف</span><?php endif; ?>
                            </td>
                            <td>
                                <a href="../invoices/view_invoice.php?id=<?php echo $receipt['invoice_id']; ?>">
                                    <?php echo htmlspecialchars($receipt['invoice_number']); ?>
                                </a>
                            </td>
                            <td>
                                <?php echo htmlspecialchars($receipt['first_name'] . ' ' . $receipt['last_name']); ?>
                                <br>
                                <small class="text-muted"><?php echo htmlspecialchars($receipt['patient_number']); ?></small>
                            </td>
                            <td><?php echo date('Y-m-d', strtotime($receipt['receipt_date'])); ?></td>
                            <td>
                                <span class="system-badge <?php echo $receipt_method_colors[$receipt['receipt_method']] ?? 'disabled'; ?>">
                                    <?php echo $receipt_methods[$receipt['receipt_method']] ?? $receipt['receipt_method']; ?>
                                </span>
                            </td>
                            <td class="<?php echo !empty($receipt['deleted_at']) ? 'text-danger fw-bold' : 'text-success fw-bold'; ?>">
                                <?php echo $currency_symbol . ' ' . number_format(!empty($receipt['deleted_at']) ? 0 : $receipt['amount'], 2); ?>
                                <?php if (!empty($receipt['deleted_at'])): ?><br><small class="text-danger">محذوف</small><?php endif; ?>
                            </td>
                            <td>
                                <?php echo htmlspecialchars($receipt['reference_number'] ?? '—'); ?>
                            </td>
                            <td>
                                <div class="btn-group btn-group-sm">
                                    <a href="view_receipt.php?id=<?php echo $receipt['id']; ?>" class="action-btn view-btn" title="عرض">
                                        <i class="fas fa-eye"></i>
                                    </a>
                                    <button type="button" class="action-btn" onclick="printReceipt(<?php echo $receipt['id']; ?>)" title="طباعة">
                                        <i class="fas fa-print"></i>
                                    </button>
                                    <?php if (hasPermission('Receivables', 'allow_edit') && (resourceBypassesAll('receipt') || canEditResource('receipt', (int)$receipt['id']))): ?>
                                    <a href="edit_receipt.php?id=<?php echo $receipt['id']; ?>" class="action-btn edit-btn" title="تعديل">
                                        <i class="fas fa-edit"></i>
                                    </a>
                                    <?php endif; ?>
                                    <?php if (hasPermission('Receivables', 'allow_delete') && (resourceBypassesAll('receipt') || canDeleteResource('receipt', (int)$receipt['id']))): ?>
                                    <button type="button" class="action-btn delete-btn" onclick="deleteReceipt(<?php echo $receipt['id']; ?>)" title="حذف">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot class="table-light">
                        <tr class="fw-bold">
                            <td colspan="6" class="text-end">الإجمالي:</td>
                            <td class="text-success">
                                <?php 
                                $total_amount = array_sum(array_column($Receivables, 'amount'));
                                echo $currency_symbol . ' ' . number_format($total_amount, 2);
                                ?>
                            </td>
                            <td colspan="2"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>

            <!-- روابط الترحيل -->
            <?php if ($total_pages > 1): ?>
            <nav aria-label="Page navigation" class="mt-3">
                <ul class="pagination justify-content-center">
                    <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>">
                        <a class="page-link" href="?page=<?php echo $page - 1; ?>&search=<?php echo urlencode($search); ?>&receipt_method=<?php echo $receipt_method; ?>&from_date=<?php echo $from_date; ?>&to_date=<?php echo $to_date; ?>">
                            <i class="fas fa-chevron-right"></i> السابق
                        </a>
                    </li>
                    
                    <?php for ($i = 1; $i <= $total_pages; $i++): ?>
                        <?php if ($i == 1 || $i == $total_pages || ($i >= $page - 2 && $i <= $page + 2)): ?>
                            <li class="page-item <?php echo $page == $i ? 'active' : ''; ?>">
                                <a class="page-link" href="?page=<?php echo $i; ?>&search=<?php echo urlencode($search); ?>&receipt_method=<?php echo $receipt_method; ?>&from_date=<?php echo $from_date; ?>&to_date=<?php echo $to_date; ?>">
                                    <?php echo $i; ?>
                                </a>
                            </li>
                        <?php elseif ($i == $page - 3 || $i == $page + 3): ?>
                            <li class="page-item disabled"><span class="page-link">...</span></li>
                        <?php endif; ?>
                    <?php endfor; ?>
                    
                    <li class="page-item <?php echo $page >= $total_pages ? 'disabled' : ''; ?>">
                        <a class="page-link" href="?page=<?php echo $page + 1; ?>&search=<?php echo urlencode($search); ?>&receipt_method=<?php echo $receipt_method; ?>&from_date=<?php echo $from_date; ?>&to_date=<?php echo $to_date; ?>">
                            التالي <i class="fas fa-chevron-left"></i>
                        </a>
                    </li>
                </ul>
            </nav>
            <?php endif; ?>
            
            <div class="alert alert-info mt-3">
                <i class="fas fa-info-circle me-2"></i>
                إجمالي السجلات: <?php echo number_format($total_records); ?> | 
                الصفحة <?php echo $page; ?> من <?php echo $total_pages; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<script>
function printReceipt(receiptId) {
    // فتح نافذة طباعة الإيصال
    window.open('print_receipt.php?id=' + receiptId, '_blank', 'width=800,height=600');
}

function deleteReceipt(receiptId) {
    Swal.fire({
        title: 'هل أنت متأكد؟',
        text: "لا يمكنك التراجع عن هذا الإجراء! سيتم حذف سجل القبض نهائياً.",
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        cancelButtonColor: '#3085d6',
        confirmButtonText: 'نعم، احذف',
        cancelButtonText: 'إلغاء'
    }).then((result) => {
        if (result.isConfirmed) {
            window.location.href = 'delete_receipt.php?id=' + receiptId + '&csrf_token=<?php echo generateCSRFToken(); ?>';
        }
    });
}

// تحديث الصفحة كل 30 ثانية إذا كانت الفلترة نشطة
let autoRefresh = <?php echo !empty($search) || !empty($receipt_method) || !empty($from_date) || !empty($to_date) ? 'true' : 'false'; ?>;
if (autoRefresh) {
    setTimeout(function() {
        location.reload();
    }, 30000);
}
</script>



<?php include '../../includes/footer.php'; ?>