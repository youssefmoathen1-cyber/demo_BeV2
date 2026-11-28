<?php
ob_start();
require_once '../../config/config.php';

if (!hasPermission('data_previous', 'allow_view')) {
    header('Location: ../../unauthorized.php');
    exit;
}

$csrf_token = generateCSRFToken();

function handlePrevExpense($pdo, $data, $userId) {
    $required = ['expense_category_id', 'amount', 'expense_date'];
    foreach ($required as $f) {
        if (empty($data[$f])) { showMessage('danger', 'جميع الحقول المطلوبة يجب أن لا تكون فارغة.'); return false; }
    }

    $amount = floatval($data['amount']);
    if ($amount <= 0) { showMessage('danger', 'المبلغ يجب أن يكون أكبر من صفر.'); return false; }

    $year = date('Y');
    $stmt = $pdo->prepare("SELECT expense_number FROM operating_expenses WHERE expense_number LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute(["EXP-{$year}-%"]);
    $row = $stmt->fetch();
    if ($row) {
        $parts = explode('-', $row['expense_number']);
        $num = isset($parts[2]) ? intval($parts[2]) + 1 : 1;
    } else {
        $num = 1;
    }
    $expenseNumber = "EXP-{$year}-" . str_pad($num, 4, '0', STR_PAD_LEFT);
    $amountInBase = floatval($data['amount_in_base_currency'] ?? $amount);

    try {
        $stmt = $pdo->prepare("INSERT INTO operating_expenses (expense_number, expense_category_id, expense_date, amount, currency, amount_in_base_currency, description, description_ar, payment_method, receipt_number, notes, created_by) VALUES (?, ?, ?, ?, 'USD', ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$expenseNumber, $data['expense_category_id'], $data['expense_date'], $amount, $amountInBase, $data['description'] ?? null, $data['description_ar'] ?? null, $data['payment_method'] ?? 'CASH', $data['receipt_number'] ?? null, $data['notes'] ?? null, $userId]);

        logAudit($pdo, 'CREATE', 'operating_expenses', $pdo->lastInsertId(), null, ['expense_number' => $expenseNumber, 'category' => $data['expense_category_id'], 'amount' => $amount, 'date' => $data['expense_date'], 'via' => 'data_previous']);
        showMessage('success', "تم إضافة المصروف السابق رقم {$expenseNumber} بقيمة {$amount} USD بنجاح");
        return true;
    } catch (Exception $e) {
        showMessage('danger', 'حدث خطأ أثناء إضافة المصروف: ' . $e->getMessage());
        return false;
    }
}

$formAction = $_POST['form_action'] ?? '';
if ($formAction && verifyCSRFToken($_POST['csrf_token'] ?? '')) {
    if ($formAction === 'add_expense') {
        handlePrevExpense($pdo, $_POST, $_SESSION['user_id']);
    }
}

$expenseCategories = $pdo->query("SELECT id, category_code, category_name_ar FROM expense_categories WHERE is_active = 1 ORDER BY category_name_ar")->fetchAll();
$paymentMethods = $pdo->query("SELECT id, method_code, method_name_ar FROM payment_methods WHERE is_active = 1 ORDER BY sort_order")->fetchAll();
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>إضافة مصروف سابق</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
</head>
<body>
<?php include '../../includes/header.php'; ?>

<div class="container-fluid py-3">
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-plus-circle me-2"></i> إضافة مصروف سابق</h2>
                <p class="mb-0 small">إضافة مصروف سابق لتعبئة السجل المالي</p>
            </div>
            <a href="data_previous.php" class="btn btn-light"><i class="bi bi-arrow-right me-2"></i>عودة</a>
        </div>
    </div>

    <div class="row mt-4">
        <div class="col-lg-8">
            <div class="form-card role-card card-item">
                <div class="card-item-header">
                    <h5 class="mb-0"><i class="fas fa-receipt text-primary ms-2"></i>بيانات المصروف السابق</h5>
                </div>
                <div class="card-item-body">
                    <form method="POST" class="needs-validation" novalidate>
                        <input type="hidden" name="form_action" value="add_expense">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">

                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="expense_category_id" class="form-label">التصنيف <span class="text-danger">*</span></label>
                                <select class="form-select" name="expense_category_id" required>
                                    <option value="">اختر التصنيف</option>
                                    <?php foreach ($expenseCategories as $cat): ?>
                                    <option value="<?php echo $cat['id']; ?>"><?php echo htmlspecialchars($cat['category_name_ar']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="expense_date" class="form-label">التاريخ <span class="text-danger">*</span></label>
                                <input type="date" class="form-control" name="expense_date" required>
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="amount" class="form-label">المبلغ <span class="text-danger">*</span></label>
                                <input type="number" class="form-control" name="amount" step="0.01" min="0.01" required placeholder="0.00">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label for="payment_method" class="form-label">طريقة الدفع</label>
                                <select class="form-select" name="payment_method">
                                    <option value="CASH">نقدي</option>
                                    <?php foreach ($paymentMethods as $pm): ?>
                                    <option value="<?php echo htmlspecialchars($pm['method_code']); ?>"><?php echo htmlspecialchars($pm['method_name_ar']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label for="receipt_number" class="form-label">رقم الإيصال</label>
                                <input type="text" class="form-control" name="receipt_number" placeholder="رقم الإيصال الضريبي">
                            </div>
                        </div>

                        <div class="mb-3">
                            <label for="description_ar" class="form-label">الوصف</label>
                            <textarea class="form-control" name="description_ar" rows="2" placeholder="وصف المصروف"></textarea>
                        </div>

                        <div class="d-flex justify-content-end gap-2">
                            <a href="data_previous.php" class="btn btn-outline-custom"><i class="fas fa-times ms-1"></i> إلغاء</a>
                            <button type="submit" class="btn btn-primary-custom"><i class="fas fa-save ms-1"></i>حفظ المصروف السابق</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        <div class="col-lg-4">
            <div class="card shadow-sm">
                <div class="card-header bg-info text-white">
                    <h6 class="card-title mb-0">تعليمات</h6>
                </div>
                <div class="card-body">
                    <ul class="mb-0 ps-3">
                        <li>الحقول المميزة بـ <span class="text-danger">*</span> إجبارية</li>
                        <li>يمكنك إضافة مصروف بأي تاريخ سابق</li>
                        <li>سيتم إنشاء رقم مصروف تلقائياً</li>
                        <li>يمكن إرفاق إيصال لاحقاً من صفحة المصاريف</li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
$(function() {
    $('.needs-validation').on('submit', function(e) {
        var valid = true;
        $(this).find('[required]').each(function() {
            if (!$(this).val()) { $(this).addClass('is-invalid'); valid = false; }
            else $(this).removeClass('is-invalid');
        });
        if (!valid) e.preventDefault();
    });
});
</script>

<?php include '../../includes/footer.php'; ob_end_flush(); ?>
</body>
</html>
