<?php
// pages/operating_expenses/operating_expenses.php
// الإصدار: 3.0 (محسن بالكامل)

// منع الوصول المباشر
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

// بدء الجلسة إذا لم تكن قد بدأت
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// التحقق من وجود جلسة نشطة
if (!isset($_SESSION['user_id'])) {
    header('Location: ../../auth/login.php');
    exit;
}

require_once '../../config/config.php';

// التحقق من صلاحية الوصول
checkPermission('operating_expenses', 'allow_view');

$clinic_info = getClinicInfo($pdo);

// ============================================
// دوال مساعدة (دون تغيير)
// ============================================

function generateExpenseNumber($pdo) {
    $year = date('Y');
    $stmt = $pdo->prepare("SELECT expense_number FROM operating_expenses WHERE expense_number LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute(["EXP-{$year}-%"]);
    $lastExpense = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($lastExpense) {
        $lastNumber = intval(substr($lastExpense['expense_number'], -4));
        $newNumber = str_pad($lastNumber + 1, 4, '0', STR_PAD_LEFT);
    } else {
        $newNumber = '0001';
    }
    return "EXP-{$year}-{$newNumber}";
}

function getExpenseCategories($pdo, $includeAll = false) {
    try {
        $sql = "SELECT id, category_code, category_name, category_name_ar, is_active FROM expense_categories WHERE is_active = 1";
        if (!$includeAll) {
            $sql .= " AND category_code NOT IN ('SALARIES', 'DOCTOR_COMMISSIONS', 'STAFF_BONUSES')";
        }
        $sql .= " ORDER BY category_name_ar";
        $stmt = $pdo->query($sql);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error getting expense categories: " . $e->getMessage());
        return [];
    }
}

function getAllExpenseCategories($pdo) {
    try {
        $stmt = $pdo->query("SELECT id, category_code, category_name, category_name_ar, is_active FROM expense_categories WHERE is_active = 1 ORDER BY category_name_ar");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error getting all expense categories: " . $e->getMessage());
        return [];
    }
}

function getExpenseById($pdo, $id) {
    try {
        $stmt = $pdo->prepare("SELECT e.*, ec.category_name_ar as category_name, ec.category_code FROM operating_expenses e LEFT JOIN expense_categories ec ON e.expense_category_id = ec.id WHERE e.id = ?");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error getting expense: " . $e->getMessage());
        return null;
    }
}

function getExpenseStatsFiltered($pdo, $start_date = null, $end_date = null, $category_id = null) {
    $stats = [
        'total_expenses' => 0, 'total_amount' => 0, 'total_amount_by_currency' => [],
        'current_month' => 0, 'last_month' => 0,
        'current_month_by_currency' => [], 'last_month_by_currency' => [],
        'categories_count' => 0, 'filter_applied' => !empty($start_date) || !empty($end_date) || !empty($category_id)
    ];
    try {
        $whereConditions = [];
        $params = [];
        if (!isAdminOrAccountant()) { $whereConditions[] = "created_by = ?"; $params[] = $_SESSION['user_id']; }
        if ($start_date) { $whereConditions[] = "expense_date >= ?"; $params[] = $start_date; }
        if ($end_date) { $whereConditions[] = "expense_date <= ?"; $params[] = $end_date; }
        if ($category_id) { $whereConditions[] = "expense_category_id = ?"; $params[] = $category_id; }
        $whereClause = empty($whereConditions) ? "" : "WHERE " . implode(" AND ", $whereConditions);

        $stmt = $pdo->prepare("SELECT COUNT(*) as total_expenses, COALESCE(SUM(amount_in_base_currency), 0) as total_amount FROM operating_expenses $whereClause");
        $stmt->execute($params);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $stats['total_expenses'] = (int)$result['total_expenses'];
        $stats['total_amount'] = round((float)$result['total_amount'], 2);

        $stmt = $pdo->prepare("SELECT currency, COUNT(*) as count, SUM(amount) as total_amount_original, SUM(amount_in_base_currency) as total_amount_base FROM operating_expenses $whereClause GROUP BY currency ORDER BY total_amount_base DESC");
        $stmt->execute($params);
        $stats['total_amount_by_currency'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $currentYear = date('Y');
        $currentMonth = date('m');
        $monthWhere = $whereConditions;
        $monthWhere[] = "YEAR(expense_date) = ?";
        $monthWhere[] = "MONTH(expense_date) = ?";
        $monthParams = array_merge($params, [$currentYear, $currentMonth]);
        $monthWhereClause = "WHERE " . implode(" AND ", $monthWhere);

        $stmt = $pdo->prepare("SELECT COUNT(*) as total_expenses, COALESCE(SUM(amount_in_base_currency), 0) as total_amount FROM operating_expenses $monthWhereClause");
        $stmt->execute($monthParams);
        $currentResult = $stmt->fetch(PDO::FETCH_ASSOC);
        $stats['current_month'] = round((float)$currentResult['total_amount'], 2);

        $stmt = $pdo->prepare("SELECT currency, COUNT(*) as count, SUM(amount) as total_amount_original, SUM(amount_in_base_currency) as total_amount_base FROM operating_expenses $monthWhereClause GROUP BY currency ORDER BY total_amount_base DESC");
        $stmt->execute($monthParams);
        $stats['current_month_by_currency'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $lastYear = date('Y', strtotime('-1 month'));
        $lastMonth = date('m', strtotime('-1 month'));
        $lastWhere = $whereConditions;
        $lastWhere[] = "YEAR(expense_date) = ?";
        $lastWhere[] = "MONTH(expense_date) = ?";
        $lastParams = array_merge($params, [$lastYear, $lastMonth]);
        $lastWhereClause = "WHERE " . implode(" AND ", $lastWhere);

        $stmt = $pdo->prepare("SELECT COUNT(*) as total_expenses, COALESCE(SUM(amount_in_base_currency), 0) as total_amount FROM operating_expenses $lastWhereClause");
        $stmt->execute($lastParams);
        $lastResult = $stmt->fetch(PDO::FETCH_ASSOC);
        $stats['last_month'] = round((float)$lastResult['total_amount'], 2);

        $stmt = $pdo->prepare("SELECT currency, COUNT(*) as count, SUM(amount) as total_amount_original, SUM(amount_in_base_currency) as total_amount_base FROM operating_expenses $lastWhereClause GROUP BY currency ORDER BY total_amount_base DESC");
        $stmt->execute($lastParams);
        $stats['last_month_by_currency'] = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $pdo->prepare("SELECT COUNT(DISTINCT expense_category_id) as categories_count FROM operating_expenses $whereClause");
        $stmt->execute($params);
        $stats['categories_count'] = (int)$stmt->fetchColumn();

        if ($stats['last_month'] > 0) {
            $change = (($stats['current_month'] - $stats['last_month']) / $stats['last_month']) * 100;
            $stats['change_percentage'] = round($change, 2);
            $stats['change_direction'] = $change >= 0 ? 'up' : 'down';
        } else {
            $stats['change_percentage'] = $stats['current_month'] > 0 ? 100 : 0;
            $stats['change_direction'] = $stats['current_month'] > 0 ? 'up' : 'stable';
        }
    } catch (PDOException $e) {
        error_log("Error getting expense stats filtered: " . $e->getMessage());
    }
    return $stats;
}

function getExpenseStatsByCategoryFiltered($pdo, $start_date = null, $end_date = null) {
    $result = ['categories' => [], 'total_amount' => 0];
    try {
        $whereConditions = [];
        $params = [];
        if (!isAdminOrAccountant()) { $whereConditions[] = "e.created_by = ?"; $params[] = $_SESSION['user_id']; }
        if ($start_date) { $whereConditions[] = "e.expense_date >= ?"; $params[] = $start_date; }
        if ($end_date) { $whereConditions[] = "e.expense_date <= ?"; $params[] = $end_date; }
        $whereClause = empty($whereConditions) ? "" : "WHERE " . implode(" AND ", $whereConditions);

        $totalStmt = $pdo->prepare("SELECT COALESCE(SUM(amount_in_base_currency), 0) as total FROM operating_expenses e $whereClause");
        $totalStmt->execute($params);
        $totalAmount = (float)$totalStmt->fetchColumn();
        $result['total_amount'] = $totalAmount;

        $stmt = $pdo->prepare("SELECT ec.id as category_id, ec.category_code, ec.category_name_ar as category_name, COUNT(e.id) as expenses_count, COALESCE(SUM(e.amount_in_base_currency), 0) as total_amount FROM expense_categories ec LEFT JOIN operating_expenses e ON ec.id = e.expense_category_id $whereClause GROUP BY ec.id, ec.category_code, ec.category_name_ar HAVING total_amount > 0 OR expenses_count > 0 ORDER BY total_amount DESC, expenses_count DESC");
        $stmt->execute($params);
        $categories = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($categories as &$cat) {
            $cat['percentage'] = $totalAmount > 0 ? round(($cat['total_amount'] / $totalAmount) * 100, 2) : 0;
        }
        $result['categories'] = $categories;
    } catch (PDOException $e) {
        error_log("Error getting expense stats by category filtered: " . $e->getMessage());
    }
    return $result;
}

function getExpensesByPeriod($pdo, $start_date = null, $end_date = null, $category_id = null, $limit = null, $offset = null, $approval_filter = '') {
    try {
        $where = [];
        $params = [];
        if (!isAdminOrAccountant()) { $where[] = "e.created_by = ?"; $params[] = $_SESSION['user_id']; }
        if ($start_date) { $where[] = "e.expense_date >= ?"; $params[] = $start_date; }
        if ($end_date) { $where[] = "e.expense_date <= ?"; $params[] = $end_date; }
        if ($category_id) { $where[] = "e.expense_category_id = ?"; $params[] = $category_id; }
        if ($approval_filter !== '' && in_array($approval_filter, ['DRAFT','PENDING_APPROVAL','APPROVED','REJECTED'], true)) {
            $where[] = "e.approval_status = ?"; $params[] = $approval_filter;
        }
        $whereClause = empty($where) ? "" : "WHERE " . implode(" AND ", $where);
        $sql = "SELECT e.*, ec.category_name_ar as category_name, ec.category_code FROM operating_expenses e LEFT JOIN expense_categories ec ON e.expense_category_id = ec.id $whereClause ORDER BY e.expense_date DESC, e.created_at DESC";
        if ($limit !== null) {
            $sql .= " LIMIT " . (int)$limit;
            if ($offset !== null) { $sql .= " OFFSET " . (int)$offset; }
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error getting expenses by period: " . $e->getMessage());
        return [];
    }
}

function countExpensesByPeriod($pdo, $start_date = null, $end_date = null, $category_id = null, $approval_filter = "") {
    try {
        $where = [];
        $params = [];
        if (!isAdminOrAccountant()) { $where[] = "created_by = ?"; $params[] = $_SESSION['user_id']; }
        if ($start_date) { $where[] = "expense_date >= ?"; $params[] = $start_date; }
        if ($end_date) { $where[] = "expense_date <= ?"; $params[] = $end_date; }
        if ($category_id) { $where[] = "expense_category_id = ?"; $params[] = $category_id; }
        if ($approval_filter !== "" && in_array($approval_filter, ["DRAFT","PENDING_APPROVAL","APPROVED","REJECTED"], true)) { $where[] = "approval_status = ?"; $params[] = $approval_filter; }
        $whereClause = empty($where) ? "" : "WHERE " . implode(" AND ", $where);
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM operating_expenses $whereClause");
        $stmt->execute($params);
        return (int)$stmt->fetchColumn();
    } catch (PDOException $e) {
        error_log("Error counting expenses by period: " . $e->getMessage());
        return 0;
    }
}

function getExpenseStatsByPaymentMethod($pdo, $start_date = null, $end_date = null) {
    $result = [];
    try {
        $where = [];
        $params = [];
        if (!isAdminOrAccountant()) { $where[] = "created_by = ?"; $params[] = $_SESSION['user_id']; }
        if ($start_date) { $where[] = "expense_date >= ?"; $params[] = $start_date; }
        if ($end_date) { $where[] = "expense_date <= ?"; $params[] = $end_date; }
        $whereClause = empty($where) ? "" : "WHERE " . implode(" AND ", $where);
        $stmt = $pdo->prepare("SELECT payment_method, COUNT(*) as count, COALESCE(SUM(amount_in_base_currency), 0) as total_in_base FROM operating_expenses $whereClause GROUP BY payment_method ORDER BY total_in_base DESC");
        $stmt->execute($params);
        $result = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error getting expense stats by payment method: " . $e->getMessage());
    }
    return $result;
}

function getMonthlyExpenseChartData($pdo, $year = null) {
    $year = $year ?? date('Y');
    $data = [];
    try {
        $stmt = $pdo->prepare("SELECT MONTH(expense_date) as m, COALESCE(SUM(amount_in_base_currency), 0) as total FROM operating_expenses WHERE YEAR(expense_date) = ? GROUP BY MONTH(expense_date) ORDER BY m");
        $stmt->execute([$year]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $monthly = [];
        foreach ($rows as $r) { $monthly[(int)$r['m']] = (float)$r['total']; }
        for ($i = 1; $i <= 12; $i++) {
            $data[] = $monthly[$i] ?? 0;
        }
    } catch (PDOException $e) {
        for ($i = 1; $i <= 12; $i++) { $data[] = 0; }
    }
    return $data;
}

// ============================================
// دوال العرض (نفس الكود الأصلي مع تحسين زر الحذف)
// ============================================

function showExpenseDetails($pdo, $expenseId) {
    $expense = getExpenseById($pdo, $expenseId);
    if (!$expense) {
        showMessage('error', 'المصروف غير موجود');
        header('Location: operating_expenses.php');
        exit;
    }
    $methods = ['CASH' => 'نقدي', 'CREDIT_CARD' => 'بطاقة ائتمان', 'BANK_TRANSFER' => 'تحويل بنكي', 'CHECK' => 'شيك', 'MOBILE_WALLET' => 'محفظة إلكترونية', 'SHAM_CASH' => 'شام كاش'];
    ?>
    <div class="container-fluid py-3 px-3 px-md-4">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
            <div>
                <h5 class="mb-1"><i class="bi bi-receipt text-warning me-2"></i> تفاصيل المصروف</h5>
                <small class="text-muted"><?php echo htmlspecialchars($expense['expense_number']); ?></small>
            </div>
            <div class="d-flex gap-2 no-print">
                <a href="operating_expenses.php" class="toolbar-btn-modern tb-ghost"><i class="bi bi-arrow-right"></i> عودة</a>
                <?php
                // أزرار الاعتماد السريع لسندات بانتظار الاعتماد
                if (($expense['approval_status'] ?? '') === 'PENDING_APPROVAL' && isAdminOrAccountant()):
                    $amountUsd = (float)$expense['amount_in_base_currency'];
                    $reqLvls = expense_required_levels($amountUsd);
                    $apprRows = expense_approvals_map($pdo, 'operating_expenses', [(int)$expenseId])[(int)$expenseId] ?? [];
                    $myLevels = isAdminUser() ? ['ACCOUNTANT','GENERAL_MANAGER'] : ['ACCOUNTANT'];
                    foreach ($reqLvls as $lv):
                        $done = ($apprRows[$lv]['action'] ?? '') === 'APPROVED';
                        if ($done || !in_array($lv, $myLevels, true)) continue;
                        $lvAr = ['SUPERVISOR'=>'المشرف','ACCOUNTANT'=>'اعتماد المحاسب','GENERAL_MANAGER'=>'اعتماد المدير العام'][$lv] ?? $lv;
                ?>
                <form method="post" class="d-inline" onsubmit="return confirm('تأكيد اعتماد المستوى: <?= htmlspecialchars($lvAr) ?>؟')">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'] ?? ''); ?>">
                    <input type="hidden" name="action" value="approve_expense">
                    <input type="hidden" name="id" value="<?php echo (int)$expense['id']; ?>">
                    <input type="hidden" name="level" value="<?= $lv ?>">
                    <button type="submit" class="toolbar-btn-modern tb-danger"><i class="bi bi-stamp"></i> <?= $lvAr ?></button>
                </form>
                <form method="post" class="d-inline" onsubmit="const n=prompt('سبب الرفض:'); if(!n) return false; this.querySelector('[name=approval_note]').value=n;">
                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'] ?? ''); ?>">
                    <input type="hidden" name="action" value="reject_expense">
                    <input type="hidden" name="id" value="<?php echo (int)$expense['id']; ?>">
                    <input type="hidden" name="level" value="<?= $lv ?>">
                    <input type="hidden" name="approval_note" value="">
                    <button type="submit" class="toolbar-btn-modern tb-delete"><i class="bi bi-x-octagon"></i> رفض</button>
                </form>
                <?php endforeach; endif; ?>
                <?php if (hasPermission('operating_expenses', 'allow_edit') && (resourceBypassesAll('operating_expense') || canEditResource('operating_expense', $expenseId))): ?>
                    <a href="operating_expenses.php?action=edit&id=<?php echo $expenseId; ?>" class="toolbar-btn-modern tb-danger"><i class="bi bi-pencil"></i> تعديل</a>
                <?php endif; ?>
<button onclick="window.print()" class="toolbar-btn-modern tb-ghost" title="طباعة"><i class="bi bi-printer"></i></button>
                <?php if (hasPermission('operating_expenses', 'allow_delete') && (resourceBypassesAll('operating_expense') || canDeleteResource('operating_expense', $expenseId))): ?>
                    <button onclick="deleteExpense(<?php echo $expense['id']; ?>, '<?php echo htmlspecialchars($expense['expense_number'], ENT_QUOTES); ?>')" class="toolbar-btn-modern tb-delete" title="حذف"><i class="bi bi-trash"></i></button>
                <?php endif; ?>
            </div>
        </div>
        <div class="row"><div class="col-lg-8 mx-auto">
            <div class="card border-0 shadow-sm rounded-4 p-4">
                <div class="row g-3">
                    <div class="col-md-6"><label class="text-muted small"><i class="bi bi-receipt-cutoff text-danger me-1"></i>رقم المصروف</label><div class="fw-bold fs-5"><?php echo htmlspecialchars($expense['expense_number']); ?></div></div>
                    <div class="col-md-6"><label class="text-muted small"><i class="bi bi-calendar3 text-primary me-1"></i>التاريخ</label><div class="fw-bold"><?php echo formatDate($expense['expense_date']); ?></div></div>
                    <div class="col-md-6"><label class="text-muted small"><i class="bi bi-tags text-warning me-1"></i>الفئة</label><div><span class="badge rounded-pill" style="background:rgba(var(--warning-rgb),0.15);color:var(--warning);padding:0.4rem 1rem;"><?php echo htmlspecialchars($expense['category_name'] ?? '---'); ?></span></div></div>
                    <div class="col-md-6"><label class="text-muted small"><i class="bi bi-cash-stack text-danger me-1"></i>المبلغ</label><div class="fw-bold text-danger fs-4"><?php echo formatCurrency($expense['amount'], $expense['currency']); ?></div><small class="text-muted">بالعملة الأساسية: <?php echo formatCurrency($expense['amount_in_base_currency']); ?></small></div>
                    <div class="col-md-6"><label class="text-muted small"><i class="bi bi-credit-card text-primary me-1"></i>طريقة الدفع</label><div><?php echo $methods[$expense['payment_method']] ?? $expense['payment_method']; ?></div></div>
                    <div class="col-md-6"><label class="text-muted small"><i class="bi bi-receipt text-info me-1"></i>رقم الإيصال</label><div><?php echo htmlspecialchars($expense['receipt_number'] ?? '---'); ?></div></div>
                    <?php if (!empty($expense['reference_number'])): ?>
                    <div class="col-md-6"><label class="text-muted small"><i class="bi bi-hash text-secondary me-1"></i>الرقم المرجعي</label><div><?php echo htmlspecialchars($expense['reference_number']); ?></div></div>
                    <?php endif; ?>
                    <?php
                    $ccId = !empty($expense['cost_center_id']) ? $expense['cost_center_id'] : ($expense['department_id'] ?? null);
                    $ccNameLocal = oeCostCenterName($pdo, $ccId);
                    $linkedPaymentNo = '';
                    if (!empty($expense['payment_id'])) {
                        try {
                            $lstmt = $pdo->prepare("SELECT payment_number FROM payments WHERE id = ?");
                            $lstmt->execute([(int)$expense['payment_id']]);
                            $linkedPaymentNo = (string)$lstmt->fetchColumn();
                        } catch (Throwable $e) {}
                    }
                    ?>
                    <div class="col-md-6"><label class="text-muted small"><i class="bi bi-building text-success me-1"></i>مركز التكلفة</label><div class="fw-bold"><?php echo htmlspecialchars($ccNameLocal ?: 'غير محدد'); ?></div></div>
                    <div class="col-md-6"><label class="text-muted small"><i class="bi bi-arrow-left-right text-info me-1"></i>سند الدفع المرتبط</label><div><?php echo $linkedPaymentNo !== '' ? '<a href="../payments/view.php?id=' . (int)$expense['payment_id'] . '" target="_blank">' . htmlspecialchars($linkedPaymentNo) . '</a>' : '—'; ?></div></div>
                    <div class="col-12"><label class="text-muted small"><i class="bi bi-card-text text-primary me-1"></i>الوصف (عربي)</label><div class="border rounded-3 p-3 bg-light"><?php echo nl2br(htmlspecialchars($expense['description_ar'] ?? '---')); ?></div></div>
                    <div class="col-12"><label class="text-muted small"><i class="bi bi-translate text-info me-1"></i>الوصف (إنجليزي)</label><div class="border rounded-3 p-3 bg-light"><?php echo nl2br(htmlspecialchars($expense['description'] ?? '---')); ?></div></div>
                    <div class="col-12"><label class="text-muted small"><i class="bi bi-sticky text-warning me-1"></i>ملاحظات</label><div class="border rounded-3 p-3 bg-light"><?php echo nl2br(htmlspecialchars($expense['notes'] ?? '---')); ?></div></div>
                    <?php if (!empty($expense['attachment_path'])): ?>
                    <div class="col-12"><label class="text-muted small"><i class="bi bi-paperclip text-primary me-1"></i>المرفق</label><div><a href="<?= BASE_URL ?>/<?= ltrim($expense['attachment_path'], '/') ?>" class="btn btn-sm btn-outline-primary rounded-pill" target="_blank"><i class="bi bi-paperclip"></i> عرض المرفق</a></div></div>
                    <?php endif; ?>
                    <div class="col-12"><hr><div class="row"><div class="col-md-6"><small class="text-muted"><i class="bi bi-clock text-primary me-1"></i>تاريخ الإضافة: <?php echo formatDateTime($expense['created_at']); ?></small></div><div class="col-md-6 text-md-end"><small class="text-muted"><i class="bi bi-arrow-clockwise text-warning me-1"></i>آخر تحديث: <?php echo formatDateTime($expense['updated_at']); ?></small></div></div></div>
                </div>
            </div>
        </div></div>
    </div>
    <?php
}

function showExpenseForm($pdo, $expenseId = null) {
    $isEdit  = !empty($expenseId);
    $expense = [];
    if ($isEdit) {
        $expense = getExpenseById($pdo, (int)$expenseId);
        if (!$expense) { showMessage('error','المصروف غير موجود'); header('Location: operating_expenses.php'); exit; }
    }
    $allCategories = getAllExpenseCategories($pdo);
    $costCenters   = $pdo->query("SELECT id, department_name FROM departments WHERE is_active=1 AND deleted_at IS NULL ORDER BY department_name")->fetchAll(PDO::FETCH_ASSOC);
    echo '<link rel="stylesheet" href="' . BASE_URL . '/assets/css/oe.css">';
    include __DIR__ . '/templates/form.php';
}

function showExpensesList($pdo, $expenses, $startDate, $endDate, $categoryFilter, $totalRecords, $page, $limit, $totalPages) {
    global $approval_filter;
    $stats         = getExpenseStatsFiltered($pdo, $startDate, $endDate, $categoryFilter);
    $categoryStats = getExpenseStatsByCategoryFiltered($pdo, $startDate, $endDate);
    $monthlyData   = getMonthlyExpenseChartData($pdo);
    $allCategories = getAllExpenseCategories($pdo);

    // شجرة الطرق×العملات من operating_expenses مباشرة (مطابقة للفلاتر، مستثنى منها المحذوف)
    $pmRows = getExpenseStatsByPaymentMethod($pdo, $startDate, $endDate, $approval_filter ?? '');
    $labels = ['CASH'=>'نقدي','CREDIT_CARD'=>'بطاقة ائتمان','BANK_TRANSFER'=>'تحويل بنكي','CHECK'=>'شيك','MOBILE_WALLET'=>'محفظة إلكترونية','SHAM_CASH'=>'شام كاش'];
    $icons  = ['CASH'=>'bi-cash','CREDIT_CARD'=>'bi-credit-card','BANK_TRANSFER'=>'bi-bank','CHECK'=>'bi-file-earmark-text','MOBILE_WALLET'=>'bi-phone','SHAM_CASH'=>'bi-wallet2'];
    $colors = ['CASH'=>'#198754','CREDIT_CARD'=>'#0d6efd','BANK_TRANSFER'=>'#6f42c1','CHECK'=>'#f59e0b','MOBILE_WALLET'=>'#20c997','SHAM_CASH'=>'#00aaff'];
    $totals_by_method = []; $grandTotalUsd = 0;

    foreach ($pmRows as $r) {
        $mk = $r['payment_method'];
        if (!isset($totals_by_method[$mk])) {
            $totals_by_method[$mk] = [
                'method_id' => $mk,
                'method_name_ar' => $labels[$mk] ?? $mk,
                'method_icon' => $icons[$mk] ?? 'bi-cash',
                'method_color' => $colors[$mk] ?? '#198754',
                'total_count' => 0, 'total_payments_usd' => 0, 'currencies' => [],
            ];
        }
        $totals_by_method[$mk]['total_count'] += (int)$r['count'];
        $totals_by_method[$mk]['total_payments_usd'] += (float)($r['total_in_base'] ?? 0);
        $grandTotalUsd += (float)($r['total_in_base'] ?? 0);
    }
    // المبالغ الأصلية الدقيقة من السندات المعروضة نفسها
    $expIds = array_column($expenses, 'id');
    if ($expIds) {
        $in = implode(',', array_map('intval', $expIds));
        try {
            foreach ($pdo->query("SELECT payment_method AS pmc, currency AS cur, COUNT(*) c, SUM(amount) native, SUM(amount_in_base_currency) usd
                                  FROM operating_expenses WHERE id IN ($in) AND deleted_at IS NULL
                                  GROUP BY payment_method, currency") as $r3) {
                $mk = $r3['pmc']; $ccy = strtoupper(trim((string)$r3['cur']));
                if (!isset($totals_by_method[$mk])) continue;
                $totals_by_method[$mk]['currencies'][$ccy] ??= [
                    'paid_currency'=>$ccy,'payments_count'=>0,'payments_amount'=>0,'payments_usd'=>0,'net_amount'=>0,'net_usd'=>0,
                ];
                $totals_by_method[$mk]['currencies'][$ccy]['payments_count']  = (int)$r3['c'];
                $totals_by_method[$mk]['currencies'][$ccy]['payments_amount'] = (float)$r3['native'];
                $totals_by_method[$mk]['currencies'][$ccy]['payments_usd']    = (float)$r3['usd'];
            }
        } catch (Exception $e) {}
    }

    $attCounts = [];
    $apprMap = expense_approvals_map($pdo, 'operating_expenses', $expIds);
    try { $currencies = $pdo->query("SELECT currency_code, currency_name_ar FROM currencies WHERE is_active = 1")->fetchAll(PDO::FETCH_ASSOC); }
    catch (Exception $e) { $currencies = []; }
    if ($expIds) {
        try {
            foreach ($pdo->query("SELECT parent_id, COUNT(*) c FROM expense_attachments
                                  WHERE parent_table='operating_expenses' AND parent_id IN ($in)
                                    AND deleted_at IS NULL GROUP BY parent_id") as $r4) {
                $attCounts[(int)$r4['parent_id']] = (int)$r4['c'];
            }
        } catch (Exception $e) {}
    }

    include __DIR__ . '/templates/list.php';
}

// إزالة معالجة GET للحذف (نعتمد فقط على POST)

// ============================================================
// دوال مساعدة للحفظ
// ============================================================
function oeCurrencyRate($pdo, $code) {
    // السعر بالمعنى المعتمد: 1 USD = X وحدة من العملة (مثال: 1 دولار = 50 ليرة تركية).
    // التحويل إلى USD يتم بالقسم في موضع الاستخدام: amount_in_base = amount / rate،
    // تمامًا كما في pages/receivables/add.php:303 — لا ضرب.
    $code = strtoupper(trim((string)$code)) ?: 'USD';
    if ($code === 'USD') return 1.0;

    // نفس قيم getDefaultExchangeRates() في receivables/add.php كاحتياط عند غياب السعر
    $rates = ['USD' => 1, 'EUR' => 0.92, 'TRY' => 46.42, 'SYP' => 113.57, 'GBP' => 0.748, 'SAR' => 3.75];
    try {
        // لاحقًا: السعر الساري بتاريخ المصروف (effective_date) — مؤجل لقرار لاحق.
        // الآن: آخر سعر مُدخَل (أعلى id) باتجاه USD→العملة، تمامًا كآلية السندات.
        $r = $pdo->prepare("
            SELECT er.exchange_rate
            FROM exchange_rates er
            INNER JOIN (
                SELECT target_currency, MAX(id) AS max_id
                FROM exchange_rates
                WHERE base_currency='USD' AND is_active=1
                GROUP BY target_currency
            ) latest ON latest.target_currency=er.target_currency AND latest.max_id=er.id
            WHERE er.base_currency='USD' AND er.is_active=1 AND er.target_currency=?");
        $r->execute([$code]);
        $v = $r->fetchColumn();
        if ($v !== false && (float)$v > 0) $rates[$code] = (float)$v;
    } catch (Throwable $e) { /* يُبقى على القيمة الاحتياطية */ }
    return $rates[$code] ?? 1.0;
}

function oeSaveAttachments($pdo, $id, $files, $docTypes) {
    if (empty($files['attachment_files']['name'])) return;
    $realDir = __DIR__ . '/../../uploads/expenses/';
    if (!is_dir($realDir)) mkdir($realDir, 0755, true);
    $names = $files['attachment_files']['name'];
    foreach ($names as $i => $nm) {
        if (empty($nm)) continue;
        $tmp = $files['attachment_files']['tmp_name'][$i];
        if (!is_uploaded_file($tmp)) continue;
        $safe = preg_replace('/[^A-Za-z0-9_.-]/u', '', basename($nm));
        $safe = $safe ?: ('file_' . time() . $i);
        $target = $realDir . $safe;
        if (move_uploaded_file($tmp, $target)) {
            $pdo->prepare("INSERT INTO expense_attachments (parent_table, parent_id, doc_type, file_path, original_name, uploaded_by, created_at) VALUES ('operating_expenses',?,?,?,?,?,NOW())")
                ->execute([$id, $docTypes[$i] ?? 'OTHER', 'uploads/expenses/' . $safe, $safe, $_SESSION['user_id'] ?? null]);
        }
    }
}

// ============================================================
// ربط المصروف بسند دفع صادر (مركز التكلفة = القسم)
// ============================================================
function oeCostCenterName($pdo, $costCenterId): string
{
    if (!$costCenterId) return '';
    try {
        $stmt = $pdo->prepare("SELECT department_name FROM departments WHERE id = ? LIMIT 1");
        $stmt->execute([(int)$costCenterId]);
        return (string)($stmt->fetchColumn() ?: '');
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * إنشاء/تحديث سند دفع صادر مقابل المصروف.
 * الحالة: PENDING قبل الاعتماد، COMPLETED بعده، CANCELLED عند الرفض/الحذف.
 */
function oeSyncExpensePayment($pdo, $expenseId, $forceStatus = null)
{
    try {
        $stmt = $pdo->prepare("SELECT * FROM operating_expenses WHERE id = ?");
        $stmt->execute([(int)$expenseId]);
        $expense = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$expense) return;

        $costCenterId = !empty($expense['cost_center_id']) ? (int)$expense['cost_center_id']
            : (!empty($expense['department_id']) ? (int)$expense['department_id'] : null);
        $ccName = oeCostCenterName($pdo, $costCenterId);
        $amount = (float)$expense['amount'];
        $base = (float)$expense['amount_in_base_currency'];
        $rate = $base > 0 ? round($amount / $base, 6) : 1.0;
        if ($forceStatus !== null) {
            $status = $forceStatus;
        } elseif (!empty($expense['deleted_at']) || $expense['approval_status'] === 'REJECTED') {
            $status = 'CANCELLED';
        } elseif ($expense['approval_status'] === 'APPROVED') {
            $status = 'COMPLETED';
        } else {
            $status = 'PENDING';
        }

        $notes = 'مصروف تشغيلي ' . $expense['expense_number'] . ' — ' . ($expense['description_ar'] ?? '');
        if ($ccName !== '') $notes .= ' | مركز التكلفة: ' . $ccName;

        $fields = [
            'amount' => $amount,
            'currency' => $expense['currency'] ?: 'USD',
            'exchange_rate' => $rate,
            'amount_in_base_currency' => $base,
            'amount_in_usd' => $base,
            'payment_method' => $expense['payment_method'] ?: 'CASH',
            'payment_date' => $expense['expense_date'],
            'due_date' => $expense['due_date'] ?: null,
            'reference_number' => $expense['reference_number'] ?: ($expense['expense_number'] ?? null),
            'notes' => $notes,
            'status' => $status,
            'cost_center_id' => $costCenterId,
            'beneficiary' => $expense['beneficiary'] ?: null,
            'tax_rate' => $expense['tax_rate'] ?? 0,
            'tax_amount' => $expense['tax_amount'] ?? 0,
            'bank_account' => $expense['bank_account'] ?: null,
            'approval_status' => $expense['approval_status'] ?? 'PENDING_APPROVAL',
        ];

        $paymentId = !empty($expense['payment_id']) ? (int)$expense['payment_id'] : 0;
        $exists = false;
        if ($paymentId > 0) {
            $chk = $pdo->prepare("SELECT COUNT(*) FROM payments WHERE id = ?");
            $chk->execute([$paymentId]);
            $exists = (bool)$chk->fetchColumn();
        }

        if ($exists) {
            $pdo->prepare("UPDATE payments SET
                amount=?, currency=?, exchange_rate=?, amount_in_base_currency=?, amount_in_usd=?,
                payment_method=?, payment_date=?, due_date=?, reference_number=?, notes=?, status=?,
                cost_center_id=?, beneficiary=?, tax_rate=?, tax_amount=?, bank_account=?,
                approval_status=?, updated_at=NOW(), updated_by=?
                WHERE id=?")->execute([
                $fields['amount'], $fields['currency'], $fields['exchange_rate'],
                $fields['amount_in_base_currency'], $fields['amount_in_usd'],
                $fields['payment_method'], $fields['payment_date'], $fields['due_date'],
                $fields['reference_number'], $fields['notes'], $fields['status'],
                $fields['cost_center_id'], $fields['beneficiary'], $fields['tax_rate'],
                $fields['tax_amount'], $fields['bank_account'], $fields['approval_status'],
                $_SESSION['user_id'] ?? null, $paymentId,
            ]);
            logAudit($pdo, 'UPDATE', 'payments', $paymentId, null, [
                'expense_id' => (int)$expenseId,
                'status' => $status,
                'cost_center_id' => $costCenterId,
                'amount_in_base_currency' => $base,
            ]);
        } else {
            $paymentNumber = 'PAY-OUT-' . date('Ym') . '-' . str_pad((string)$expenseId, 6, '0', STR_PAD_LEFT);
            $pdo->prepare("INSERT INTO payments (
                payment_number, payment_type_id, direction, source_type, source_id,
                amount, currency, exchange_rate, amount_in_base_currency, amount_in_usd,
                payment_method, payment_date, due_date, reference_number, notes, status,
                cost_center_id, beneficiary, tax_rate, tax_amount, bank_account,
                approval_status, created_by, created_at
                ) VALUES (?, 34, 'OUTGOING', 'EXPENSE', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())")
                ->execute([
                    $paymentNumber, (int)$expenseId,
                    $fields['amount'], $fields['currency'], $fields['exchange_rate'],
                    $fields['amount_in_base_currency'], $fields['amount_in_usd'],
                    $fields['payment_method'], $fields['payment_date'], $fields['due_date'],
                    $fields['reference_number'], $fields['notes'], $fields['status'],
                    $fields['cost_center_id'], $fields['beneficiary'], $fields['tax_rate'],
                    $fields['tax_amount'], $fields['bank_account'], $fields['approval_status'],
                    $_SESSION['user_id'] ?? $expense['created_by'],
                ]);
            $paymentId = (int)$pdo->lastInsertId();
            $pdo->prepare("UPDATE operating_expenses SET payment_id = ? WHERE id = ?")->execute([$paymentId, (int)$expenseId]);
            logAudit($pdo, 'INSERT', 'payments', $paymentId, null, [
                'payment_number' => $paymentNumber,
                'expense_id' => (int)$expenseId,
                'status' => $status,
                'cost_center_id' => $costCenterId,
                'amount_in_base_currency' => $base,
            ]);
        }
    } catch (Throwable $e) {
        error_log('oeSyncExpensePayment: ' . $e->getMessage());
    }
}

// ============================================================
// معالجة POST (إضافة / تعديل / حذف / اعتماد)
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($_POST['csrf_token']) || empty($_SESSION['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
        showMessage('error', 'رمز الحماية غير صحيح');
    } else {
        $act = $_POST['action'] ?? '';
        if ($act === 'add' || $act === 'edit') {
            $expense_category_id = (int)($_POST['expense_category_id'] ?? 0);
            $amount = (float)($_POST['amount'] ?? 0);
            $description_ar = trim($_POST['description_ar'] ?? '');
            $beneficiary = trim($_POST['beneficiary'] ?? '');
            if (!$expense_category_id || $amount <= 0 || $description_ar === '' || $beneficiary === '') {
                showMessage('error', 'يرجى تعبئة الحقول الإلزامية (التاريخ، الفئة، المبلغ، البيان، المستفيد)');
            } else {
                $currency = $_POST['currency'] ?? 'USD';
                $rate = oeCurrencyRate($pdo, $currency);
                $amount_in_base = round($amount / $rate, 2); // القسم: 1 USD = rate وحدة من العملة
                $taxRate = (float)($_POST['tax_rate'] ?? 0);
                $vat_amount = $taxRate > 0 ? round($amount * $taxRate / (100 + $taxRate), 2) : 0;
                $net_amount = round($amount - $vat_amount, 2);
                $payment_method = $_POST['payment_method'] ?? 'CASH';
                $note = $_POST['approval_note'] ?? '';
                $deptId = !empty($_POST['department_id']) ? (int)$_POST['department_id'] : null;
                $due = !empty($_POST['due_date']) ? $_POST['due_date'] : null;
                $pf = !empty($_POST['period_from']) ? $_POST['period_from'] : null;
                $pt = !empty($_POST['period_to']) ? $_POST['period_to'] : null;
                $bank = $_POST['bank_account'] ?? '';
                $accrual = $_POST['accrual_type'] ?? 'CURRENT';
                $receipt = $_POST['receipt_number'] ?? '';
                $ref = $_POST['reference_number'] ?? '';

                if ($act === 'add') {
                    $expense_number = generateExpenseNumber($pdo);
                    $stmt = $pdo->prepare("INSERT INTO operating_expenses
                        (expense_number, expense_category_id, expense_date, amount, currency, amount_in_base_currency,
                         description, description_ar, payment_method, receipt_number, reference_number, beneficiary,
                         department_id, cost_center_id, due_date, tax_rate, accrual_type, period_from, period_to, bank_account,
                         tax_amount, approval_status, requested_by, notes, created_by, created_at, updated_at)
                        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?, 'PENDING_APPROVAL', ?, ?, ?, NOW(), NOW())");
                    $stmt->execute([$expense_number, $expense_category_id, $_POST['expense_date'] ?? date('Y-m-d'), $amount, $currency, $amount_in_base,
                        $description_ar, $description_ar, $payment_method, $receipt, $ref, $beneficiary, $deptId, $deptId, $due, $taxRate, $accrual, $pf, $pt, $bank,
                        $vat_amount, $_SESSION['user_id'], $note, $_SESSION['user_id']]);
                    $id = $pdo->lastInsertId();
                    oeSyncExpensePayment($pdo, $id, 'PENDING');
                    showMessage('success', 'تم حفظ المصروف وإنشاء سند دفع صادر بانتظار الاعتماد');
                } else {
                    $id = (int)$_POST['id'];
                    $stmt = $pdo->prepare("UPDATE operating_expenses SET
                        expense_category_id=?, expense_date=?, amount=?, currency=?, amount_in_base_currency=?,
                        description=?, description_ar=?, payment_method=?, receipt_number=?, reference_number=?, beneficiary=?,
                        department_id=?, cost_center_id=?, due_date=?, tax_rate=?, accrual_type=?, period_from=?, period_to=?, bank_account=?,
                        tax_amount=?, notes=?, updated_at=NOW(), updated_by=? WHERE id=?");
                    $stmt->execute([$expense_category_id, $_POST['expense_date'] ?? date('Y-m-d'), $amount, $currency, $amount_in_base,
                        $description_ar, $description_ar, $payment_method, $receipt, $ref, $beneficiary, $deptId, $deptId, $due, $taxRate, $accrual, $pf, $pt, $bank,
                        $vat_amount, $note, $_SESSION['user_id'], $id]);
                    oeSyncExpensePayment($pdo, $id);
                    showMessage('success', 'تم تحديث المصروف وتحديث سند الدفع المرتبط به');
                }
                oeSaveAttachments($pdo, $id, $_FILES, $_POST['doc_type_files'] ?? []);
                header('Location: operating_expenses.php?action=view&id=' . $id);
                exit;
            }
        } elseif ($act === 'delete') {
            if (!empty($_POST['id'])) {
                $delId = (int)$_POST['id'];
                $pdo->prepare("UPDATE operating_expenses SET deleted_at = NOW(), deleted_by = ? WHERE id = ?")
                    ->execute([$_SESSION['user_id'] ?? null, $delId]);
                oeSyncExpensePayment($pdo, $delId, 'CANCELLED');
                showMessage('success', 'تم حذف المصروف وإلغاء سند الدفع المرتبط به');
            }
            header('Location: operating_expenses.php');
            exit;
        } elseif ($act === 'approve_expense' || $act === 'reject_expense') {
            $id = (int)($_POST['id'] ?? 0);
            $level = $_POST['level'] ?? '';
            $note = $_POST['approval_note'] ?? '';
            $action = $act === 'approve_expense' ? 'APPROVED' : 'REJECTED';
            $pdo->prepare("INSERT INTO expense_approvals (parent_table, parent_id, level, action, note, user_id, created_at) VALUES ('operating_expenses',?,?,?,?,?,NOW())")
                ->execute([$id, $level, $action, $note, $_SESSION['user_id'] ?? null]);
            $exp = $pdo->prepare("SELECT amount_in_base_currency FROM operating_expenses WHERE id = ?");
            $exp->execute([$id]); $row = $exp->fetch();
            $req = expense_required_levels((float)($row['amount_in_base_currency'] ?? 0));
            $approved = true; $rejected = false;
            foreach ($req as $lv) {
                $r = $pdo->prepare("SELECT action FROM expense_approvals WHERE parent_table='operating_expenses' AND parent_id = ? AND level = ? ORDER BY id DESC LIMIT 1");
                $r->execute([$id, $lv]); $a = $r->fetch();
                if (($a['action'] ?? '') === 'REJECTED') { $rejected = true; break; }
                if (($a['action'] ?? '') !== 'APPROVED') { $approved = false; }
            }
            $status = $rejected ? 'REJECTED' : ($approved ? 'APPROVED' : 'PENDING_APPROVAL');
            $pdo->prepare("UPDATE operating_expenses SET approval_status = ? WHERE id = ?")->execute([$status, $id]);
            oeSyncExpensePayment($pdo, $id, $status === 'APPROVED' ? 'COMPLETED' : ($status === 'REJECTED' ? 'CANCELLED' : 'PENDING'));
            showMessage('success', $action === 'APPROVED' ? 'تم اعتماد المستوى' : 'تم رفض المصروف');
            header('Location: operating_expenses.php?action=view&id=' . $id);
            exit;
        }
    }
    header('Location: operating_expenses.php');
    exit;
}

// ============================================
// عرض الصفحة
// ============================================
include '../../includes/header.php';
echo '<div class="alert alert-info py-2 small mx-3 mt-3"><i class="bi bi-info-circle me-1"></i>'
   . 'للصرفيات الجديدة يُفضَّل استخدام <a href="../disbursements/disbursements.php?action=create" class="alert-link">سند الصرف الموحّد</a>'
   . ' (اعتماد محاسب/مدير + قيد محاسبي آلي + عكس رسمي). هذه الصفحة للسجلات الإرثية.</div>';
$startDate = $_GET['start_date'] ?? date('Y-m-d');
$endDate = $_GET['end_date'] ?? date('Y-m-d');
$categoryFilter = isset($_GET['category_id']) ? (int)$_GET['category_id'] : null;
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 20;
$offset = ($page - 1) * $limit;
$action = isset($_GET['action']) ? $_GET['action'] : 'list';
$expenseId = isset($_GET['id']) ? (int)$_GET['id'] : null;

switch ($action) {
    case 'add': showExpenseForm($pdo); break;
    case 'edit': showExpenseForm($pdo, $expenseId); break;
    case 'view': showExpenseDetails($pdo, $expenseId); break;
    default:
        $approval_filter = $_GET["approval_status"] ?? "";
        $totalRecords = countExpensesByPeriod($pdo, $startDate, $endDate, $categoryFilter, $approval_filter);
        $totalPages = ceil($totalRecords / $limit);
        $expenses = getExpensesByPeriod($pdo, $startDate, $endDate, $categoryFilter, $limit, $offset, $approval_filter);
        showExpensesList($pdo, $expenses, $startDate, $endDate, $categoryFilter, $totalRecords, $page, $limit, $totalPages);
        break;
}
?>

<script>
function deleteExpense(id, num) {
    if (!confirm('هل تريد حذف المصروف ' + (num || id) + '؟')) return;
    const fd = new FormData();
    fd.append('action', 'delete');
    fd.append('id', id);
    fd.append('csrf_token', <?= json_encode($_SESSION['csrf_token'] ?? '') ?>);
    fetch('operating_expenses.php', { method: 'POST', body: fd })
        .then(() => { window.location.href = 'operating_expenses.php'; })
        .catch(() => alert('تعذر الاتصال بالخادم'));
}
</script>

<?php include '../../includes/footer.php'; ?>
