<?php
/**
 * صفحة إضافة فاتورة مورد جديدة - ClinicFlow System
 * الإصدار: 1.0.0
 * آخر تحديث: 2026-03-26
 */

require_once '../../config/config.php';

// التحقق من صلاحية الإضافة
checkPermission('supplier_invoices', 'allow_add');

// ==================== متغيرات الصفحة ====================
$errors = [];
$success = false;
$invoice_data = [
    'supplier_id' => 0,
    'invoice_number' => '',
    'invoice_date' => date('Y-m-d'),
    'due_date' => date('Y-m-d', strtotime('+30 days')),
    'subtotal' => 0,
    'tax_amount' => 0,
    'discount_amount' => 0,
    'total_amount' => 0,
    'currency' => 'USD',
    'notes' => '',
    'items' => []
];

// ==================== جلب قائمة الموردين ====================
$suppliers = [];
try {
    $stmt = $pdo->prepare("
        SELECT id, supplier_code, supplier_name, supplier_name_ar, supplier_type, 
               tax_number, payment_terms
        FROM suppliers 
        WHERE is_active = 1 AND deleted_at IS NULL
        ORDER BY supplier_name_ar
    ");
    $stmt->execute();
    $suppliers = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("خطأ في جلب قائمة الموردين: " . $e->getMessage());
}

// ==================== معالجة إرسال النموذج ====================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    // جلب بيانات الفاتورة
    $invoice_data['supplier_id'] = isset($_POST['supplier_id']) ? (int)$_POST['supplier_id'] : 0;
    $invoice_data['invoice_number'] = trim($_POST['invoice_number'] ?? '');
    $invoice_data['invoice_date'] = $_POST['invoice_date'] ?? date('Y-m-d');
    $invoice_data['due_date'] = $_POST['due_date'] ?? date('Y-m-d', strtotime('+30 days'));
    $invoice_data['subtotal'] = (float)($_POST['subtotal'] ?? 0);
    $invoice_data['tax_amount'] = (float)($_POST['tax_amount'] ?? 0);
    $invoice_data['discount_amount'] = (float)($_POST['discount_amount'] ?? 0);
    $invoice_data['notes'] = trim($_POST['notes'] ?? '');
    
    // حساب المجموع الإجمالي
    $invoice_data['total_amount'] = $invoice_data['subtotal'] + $invoice_data['tax_amount'] - $invoice_data['discount_amount'];
    
    // جلب بنود الفاتورة
    if (isset($_POST['items']) && is_array($_POST['items'])) {
        foreach ($_POST['items'] as $item) {
            if (!empty($item['description']) && !empty($item['quantity']) && !empty($item['unit_price'])) {
                $invoice_data['items'][] = [
                    'description' => trim($item['description']),
                    'description_ar' => trim($item['description_ar'] ?? ''),
                    'quantity' => (int)$item['quantity'],
                    'unit_price' => (float)$item['unit_price'],
                    'total_price' => (int)$item['quantity'] * (float)$item['unit_price']
                ];
            }
        }
    }
    
    // التحقق من صحة البيانات
    if ($invoice_data['supplier_id'] <= 0) {
        $errors[] = 'يرجى اختيار المورد';
    }
    
    if (empty($invoice_data['invoice_number'])) {
        $errors[] = 'يرجى إدخال رقم الفاتورة';
    }
    
    if (empty($invoice_data['invoice_date'])) {
        $errors[] = 'يرجى تحديد تاريخ الفاتورة';
    }
    
    if (empty($invoice_data['due_date'])) {
        $errors[] = 'يرجى تحديد تاريخ الاستحقاق';
    }
    
    if ($invoice_data['due_date'] < $invoice_data['invoice_date']) {
        $errors[] = 'تاريخ الاستحقاق لا يمكن أن يكون قبل تاريخ الفاتورة';
    }
    
    if ($invoice_data['subtotal'] <= 0) {
        $errors[] = 'المجموع الجزئي يجب أن يكون أكبر من صفر';
    }
    
    if (empty($invoice_data['items'])) {
        $errors[] = 'يرجى إضافة على الأقل بند واحد للفاتورة';
    }
    
    // التحقق من عدم تكرار رقم الفاتورة
    if (empty($errors)) {
        try {
            $check_stmt = $pdo->prepare("
                SELECT COUNT(*) as count FROM supplier_invoices 
                WHERE invoice_number = ? AND deleted_at IS NULL
            ");
            $check_stmt->execute([$invoice_data['invoice_number']]);
            $exists = $check_stmt->fetch(PDO::FETCH_ASSOC)['count'];
            
            if ($exists > 0) {
                $errors[] = 'رقم الفاتورة موجود مسبقاً';
            }
        } catch (PDOException $e) {
            error_log("خطأ في التحقق من رقم الفاتورة: " . $e->getMessage());
        }
    }
    
    // إدراج الفاتورة في قاعدة البيانات
    if (empty($errors)) {
        try {
            $pdo->beginTransaction();
            
            // إدراج الفاتورة الرئيسية
            $stmt = $pdo->prepare("
                INSERT INTO supplier_invoices (
                    invoice_number, supplier_id, supplier_type, invoice_date, due_date,
                    subtotal, tax_amount, discount_amount, total_amount, paid_amount,
                    remaining_amount, currency, status, notes, created_by, created_at
                ) VALUES (
                    ?, ?, (SELECT supplier_type FROM suppliers WHERE id = ?), 
                    ?, ?, ?, ?, ?, ?, 0, ?, ?, 'ISSUED', ?, ?, NOW()
                )
            ");
            
            $stmt->execute([
                $invoice_data['invoice_number'],
                $invoice_data['supplier_id'],
                $invoice_data['supplier_id'],
                $invoice_data['invoice_date'],
                $invoice_data['due_date'],
                $invoice_data['subtotal'],
                $invoice_data['tax_amount'],
                $invoice_data['discount_amount'],
                $invoice_data['total_amount'],
                $invoice_data['total_amount'], // remaining_amount = total_amount
                $invoice_data['currency'],
                $invoice_data['notes'],
                $_SESSION['user_id']
            ]);
            
            $invoice_id = $pdo->lastInsertId();
            
            // إدراج بنود الفاتورة
            $item_stmt = $pdo->prepare("
                INSERT INTO supplier_invoice_items (
                    supplier_invoice_id, item_description, item_description_ar,
                    quantity, unit_price, total_price, currency, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            
            foreach ($invoice_data['items'] as $item) {
                $item_stmt->execute([
                    $invoice_id,
                    $item['description'],
                    $item['description_ar'],
                    $item['quantity'],
                    $item['unit_price'],
                    $item['total_price'],
                    $invoice_data['currency']
                ]);
            }
            
            $pdo->commit();
            
            $_SESSION['success'] = 'تم إضافة الفاتورة بنجاح';
            header("Location: view_supplier_invoice.php?id={$invoice_id}");
            exit;
            
        } catch (PDOException $e) {
            $pdo->rollBack();
            error_log("خطأ في إضافة فاتورة المورد: " . $e->getMessage());
            $errors[] = 'حدث خطأ أثناء إضافة الفاتورة: ';
        }
    }
}

// ==================== دوال مساعدة ====================
function getSupplierTypeBadgeClass($type) {
    $classes = [
        'LAB' => 'bg-info',
        'MATERIAL' => 'bg-success',
        'EQUIPMENT' => 'bg-warning',
        'SERVICE' => 'bg-primary',
        'OTHER' => 'bg-secondary'
    ];
    return $classes[$type] ?? 'bg-secondary';
}

function getSupplierTypeText($type) {
    $texts = [
        'LAB' => 'مخبر',
        'MATERIAL' => 'مواد طبية',
        'EQUIPMENT' => 'معدات',
        'SERVICE' => 'خدمات',
        'OTHER' => 'أخرى'
    ];
    return $texts[$type] ?? $type;
}

// معلومات العيادة
$clinic_info = getClinicInfo($pdo);
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>إضافة فاتورة مورد جديدة | <?php echo htmlspecialchars($clinic_info['name_ar'] ?? 'ClinicFlow'); ?></title>
    
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.rtl.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css" rel="stylesheet">

</head>
<body>

<?php include '../../includes/header.php'; ?>

<div class="container-fluid py-4 px-3 px-md-4">
    
    <!-- عنوان الصفحة -->
    <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-3">
        <div>
            <h2 class="mb-1"><i class="bi bi-plus-circle me-2"></i> إضافة فاتورة مورد جديدة</h2>
            <p class="text-muted mb-0">تسجيل فاتورة مشتريات أو خدمات من الموردين</p>
        </div>
        <a href="supplier_invoices.php" class="btn btn-light">
            <i class="bi bi-arrow-right me-1"></i> العودة للقائمة
        </a>
    </div>
    
    <!-- عرض الأخطاء -->
    <?php if (!empty($errors)): ?>
        <div class="alert alert-danger alert-dismissible fade show mb-4" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2"></i>
            <strong>يرجى تصحيح الأخطاء التالية:</strong>
            <ul class="mb-0 mt-2">
                <?php foreach ($errors as $error): ?>
                    <li><?php echo htmlspecialchars($error); ?></li>
                <?php endforeach; ?>
            </ul>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>
    
    <!-- نموذج إضافة الفاتورة -->
    <div class="form-card">
        <div class="form-header">
            <h5 class="mb-0"><i class="bi bi-file-text me-2"></i> بيانات الفاتورة</h5>
        </div>
        
        <div class="p-4">
            <form method="POST" action="" id="invoiceForm">
                <div class="row g-4">
                    <!-- معلومات أساسية -->
                    <div class="col-md-6">
                        <label class="form-label fw-bold">المورد *</label>
                        <select name="supplier_id" class="form-select" required>
                            <option value="">اختر المورد</option>
                            <?php foreach ($suppliers as $supplier): ?>
                                <option value="<?php echo $supplier['id']; ?>" 
                                    data-type="<?php echo $supplier['supplier_type']; ?>"
                                    data-payment-terms="<?php echo $supplier['payment_terms']; ?>"
                                    <?php echo ($invoice_data['supplier_id'] == $supplier['id']) ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($supplier['supplier_name_ar'] ?: $supplier['supplier_name']); ?>
                                    (<?php echo getSupplierTypeText($supplier['supplier_type']); ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    
                    <div class="col-md-6">
                        <label class="form-label fw-bold">رقم الفاتورة *</label>
                        <input type="text" name="invoice_number" class="form-control" 
                               value="<?php echo htmlspecialchars($invoice_data['invoice_number']); ?>" required>
                    </div>
                    
                    <div class="col-md-6">
                        <label class="form-label fw-bold">تاريخ الفاتورة *</label>
                        <input type="date" name="invoice_date" class="form-control" 
                               value="<?php echo $invoice_data['invoice_date']; ?>" required>
                    </div>
                    
                    <div class="col-md-6">
                        <label class="form-label fw-bold">تاريخ الاستحقاق *</label>
                        <input type="date" name="due_date" class="form-control" 
                               value="<?php echo $invoice_data['due_date']; ?>" required>
                    </div>
                    
                    <div class="col-md-4">
                        <label class="form-label fw-bold">المجموع الجزئي *</label>
                        <div class="input-group">
                            <span class="input-group-text">USD</span>
                            <input type="number" step="0.01" name="subtotal" id="subtotal" 
                                   class="form-control" value="<?php echo $invoice_data['subtotal']; ?>" 
                                   onchange="calculateTotal()" required>
                        </div>
                    </div>
                    
                    <div class="col-md-4">
                        <label class="form-label fw-bold">الضريبة</label>
                        <div class="input-group">
                            <span class="input-group-text">USD</span>
                            <input type="number" step="0.01" name="tax_amount" id="tax_amount" 
                                   class="form-control" value="<?php echo $invoice_data['tax_amount']; ?>" 
                                   onchange="calculateTotal()">
                        </div>
                    </div>
                    
                    <div class="col-md-4">
                        <label class="form-label fw-bold">الخصم</label>
                        <div class="input-group">
                            <span class="input-group-text">USD</span>
                            <input type="number" step="0.01" name="discount_amount" id="discount_amount" 
                                   class="form-control" value="<?php echo $invoice_data['discount_amount']; ?>" 
                                   onchange="calculateTotal()">
                        </div>
                    </div>
                    
                    <div class="col-12">
                        <label class="form-label fw-bold">ملاحظات</label>
                        <textarea name="notes" class="form-control" rows="3"><?php echo htmlspecialchars($invoice_data['notes']); ?></textarea>
                    </div>
                    
                    <!-- بنود الفاتورة -->
                    <div class="col-12">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <label class="form-label fw-bold mb-0">بنود الفاتورة *</label>
                            <button type="button" class="btn btn-sm btn-primary" onclick="addItemRow()">
                                <i class="bi bi-plus-lg me-1"></i> إضافة بند
                            </button>
                        </div>
                        
                        <div id="itemsContainer" class="items-table">
                            <?php if (empty($invoice_data['items'])): ?>
                                <div class="item-row" data-index="0">
                                    <div class="row g-3 align-items-end">
                                        <div class="col-md-5">
                                            <label class="form-label small">وصف البند</label>
                                            <input type="text" name="items[0][description]" class="form-control form-control-sm" 
                                                   placeholder="وصف البند" required>
                                        </div>
                                        <div class="col-md-3">
                                            <label class="form-label small">الوصف بالعربية</label>
                                            <input type="text" name="items[0][description_ar]" class="form-control form-control-sm" 
                                                   placeholder="الوصف بالعربية">
                                        </div>
                                        <div class="col-md-2">
                                            <label class="form-label small">الكمية</label>
                                            <input type="number" name="items[0][quantity]" class="form-control form-control-sm quantity" 
                                                   value="1" min="1" onchange="calculateItemTotal(this)" required>
                                        </div>
                                        <div class="col-md-2">
                                            <label class="form-label small">سعر الوحدة</label>
                                            <input type="number" step="0.01" name="items[0][unit_price]" class="form-control form-control-sm unit-price" 
                                                   value="0" onchange="calculateItemTotal(this)" required>
                                        </div>
                                        <div class="col-md-2">
                                            <label class="form-label small">الإجمالي</label>
                                            <input type="text" class="form-control form-control-sm item-total" readonly>
                                        </div>
                                        <div class="col-md-1">
                                            <button type="button" class="btn btn-sm btn-outline-danger" onclick="removeItemRow(this)">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            <?php else: ?>
                                <?php foreach ($invoice_data['items'] as $index => $item): ?>
                                    <div class="item-row" data-index="<?php echo $index; ?>">
                                        <div class="row g-3 align-items-end">
                                            <div class="col-md-5">
                                                <label class="form-label small">وصف البند</label>
                                                <input type="text" name="items[<?php echo $index; ?>][description]" 
                                                       class="form-control form-control-sm" value="<?php echo htmlspecialchars($item['description']); ?>" required>
                                            </div>
                                            <div class="col-md-3">
                                                <label class="form-label small">الوصف بالعربية</label>
                                                <input type="text" name="items[<?php echo $index; ?>][description_ar]" 
                                                       class="form-control form-control-sm" value="<?php echo htmlspecialchars($item['description_ar']); ?>">
                                            </div>
                                            <div class="col-md-2">
                                                <label class="form-label small">الكمية</label>
                                                <input type="number" name="items[<?php echo $index; ?>][quantity]" 
                                                       class="form-control form-control-sm quantity" value="<?php echo $item['quantity']; ?>" 
                                                       min="1" onchange="calculateItemTotal(this)" required>
                                            </div>
                                            <div class="col-md-2">
                                                <label class="form-label small">سعر الوحدة</label>
                                                <input type="number" step="0.01" name="items[<?php echo $index; ?>][unit_price]" 
                                                       class="form-control form-control-sm unit-price" value="<?php echo $item['unit_price']; ?>" 
                                                       onchange="calculateItemTotal(this)" required>
                                            </div>
                                            <div class="col-md-2">
                                                <label class="form-label small">الإجمالي</label>
                                                <input type="text" class="form-control form-control-sm item-total" 
                                                       value="<?php echo $item['total_price']; ?>" readonly>
                                            </div>
                                            <div class="col-md-1">
                                                <button type="button" class="btn btn-sm btn-outline-danger" onclick="removeItemRow(this)">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                    
                    <!-- إجمالي الفاتورة -->
                    <div class="col-12">
                        <div class="bg-light p-3 rounded-3 text-end">
                            <div class="row">
                                <div class="col-md-6 offset-md-6">
                                    <table class="table table-sm table-borderless mb-0">
                                        <tr>
                                            <td class="text-start">المجموع الجزئي:</td>
                                            <td class="text-end fw-bold" id="display_subtotal"><?php echo number_format($invoice_data['subtotal'], 2); ?> USD</td>
                                        </tr>
                                        <tr>
                                            <td class="text-start">الضريبة:</td>
                                            <td class="text-end" id="display_tax"><?php echo number_format($invoice_data['tax_amount'], 2); ?> USD</td>
                                        </tr>
                                        <tr>
                                            <td class="text-start">الخصم:</td>
                                            <td class="text-end text-danger" id="display_discount">- <?php echo number_format($invoice_data['discount_amount'], 2); ?> USD</td>
                                        </tr>
                                        <tr class="border-top">
                                            <td class="text-start fw-bold">الإجمالي:</td>
                                            <td class="text-end total-amount" id="display_total"><?php echo number_format($invoice_data['total_amount'], 2); ?> USD</td>
                                        </tr>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <!-- أزرار الإجراء -->
                    <div class="col-12">
                        <hr>
                        <div class="d-flex gap-2 justify-content-end">
                            <button type="reset" class="btn btn-light">
                                <i class="bi bi-arrow-repeat me-1"></i> إعادة تعيين
                            </button>
                            <button type="submit" class="btn btn-primary px-4">
                                <i class="bi bi-save me-1"></i> حفظ الفاتورة
                            </button>
                        </div>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>

<script>
let itemIndex = <?php echo count($invoice_data['items']) > 0 ? count($invoice_data['items']) : 1; ?>;

function addItemRow() {
    const container = document.getElementById('itemsContainer');
    const newRow = document.createElement('div');
    newRow.className = 'item-row';
    newRow.setAttribute('data-index', itemIndex);
    
    newRow.innerHTML = `
        <div class="row g-3 align-items-end">
            <div class="col-md-5">
                <label class="form-label small">وصف البند</label>
                <input type="text" name="items[${itemIndex}][description]" class="form-control form-control-sm" placeholder="وصف البند" required>
            </div>
            <div class="col-md-3">
                <label class="form-label small">الوصف بالعربية</label>
                <input type="text" name="items[${itemIndex}][description_ar]" class="form-control form-control-sm" placeholder="الوصف بالعربية">
            </div>
            <div class="col-md-2">
                <label class="form-label small">الكمية</label>
                <input type="number" name="items[${itemIndex}][quantity]" class="form-control form-control-sm quantity" value="1" min="1" onchange="calculateItemTotal(this)" required>
            </div>
            <div class="col-md-2">
                <label class="form-label small">سعر الوحدة</label>
                <input type="number" step="0.01" name="items[${itemIndex}][unit_price]" class="form-control form-control-sm unit-price" value="0" onchange="calculateItemTotal(this)" required>
            </div>
            <div class="col-md-2">
                <label class="form-label small">الإجمالي</label>
                <input type="text" class="form-control form-control-sm item-total" readonly>
            </div>
            <div class="col-md-1">
                <button type="button" class="btn btn-sm btn-outline-danger" onclick="removeItemRow(this)">
                    <i class="bi bi-trash"></i>
                </button>
            </div>
        </div>
    `;
    
    container.appendChild(newRow);
    itemIndex++;
}

function removeItemRow(button) {
    const row = button.closest('.item-row');
    if (document.querySelectorAll('.item-row').length > 1) {
        row.remove();
        calculateTotal();
    } else {
        alert('يجب وجود بند واحد على الأقل');
    }
}

function calculateItemTotal(element) {
    const row = element.closest('.item-row');
    const quantity = parseFloat(row.querySelector('.quantity').value) || 0;
    const unitPrice = parseFloat(row.querySelector('.unit-price').value) || 0;
    const total = quantity * unitPrice;
    
    row.querySelector('.item-total').value = total.toFixed(2);
    calculateTotal();
}

function calculateTotal() {
    let subtotal = 0;
    document.querySelectorAll('.item-total').forEach(input => {
        subtotal += parseFloat(input.value) || 0;
    });
    
    const taxAmount = parseFloat(document.getElementById('tax_amount').value) || 0;
    const discountAmount = parseFloat(document.getElementById('discount_amount').value) || 0;
    const total = subtotal + taxAmount - discountAmount;
    
    document.getElementById('subtotal').value = subtotal.toFixed(2);
    document.getElementById('display_subtotal').innerHTML = subtotal.toFixed(2) + ' USD';
    document.getElementById('display_tax').innerHTML = taxAmount.toFixed(2) + ' USD';
    document.getElementById('display_discount').innerHTML = '- ' + discountAmount.toFixed(2) + ' USD';
    document.getElementById('display_total').innerHTML = total.toFixed(2) + ' USD';
}

// تحديث تاريخ الاستحقاق تلقائياً عند اختيار المورد
document.querySelector('[name="supplier_id"]').addEventListener('change', function() {
    const selectedOption = this.options[this.selectedIndex];
    const paymentTerms = selectedOption.dataset.paymentTerms;
    
    if (paymentTerms) {
        const invoiceDate = document.querySelector('[name="invoice_date"]').value;
        if (invoiceDate) {
            const dueDate = new Date(invoiceDate);
            dueDate.setDate(dueDate.getDate() + parseInt(paymentTerms));
            document.querySelector('[name="due_date"]').value = dueDate.toISOString().split('T')[0];
        }
    }
});

// تحديث تاريخ الاستحقاق عند تغيير تاريخ الفاتورة
document.querySelector('[name="invoice_date"]').addEventListener('change', function() {
    const paymentTerms = document.querySelector('[name="supplier_id"] option:checked').dataset.paymentTerms;
    if (paymentTerms && this.value) {
        const dueDate = new Date(this.value);
        dueDate.setDate(dueDate.getDate() + parseInt(paymentTerms));
        document.querySelector('[name="due_date"]').value = dueDate.toISOString().split('T')[0];
    }
});

// حساب الإجمالي عند تحميل الصفحة
document.addEventListener('DOMContentLoaded', function() {
    calculateTotal();
});
</script>

<?php include '../../includes/footer.php'; ?>
</body>
</html>