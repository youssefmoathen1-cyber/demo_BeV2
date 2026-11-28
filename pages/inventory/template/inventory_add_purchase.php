<?php
// pages/inventory/inventory_add_purchase.php - نموذج إضافة فاتورة شراء
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h2 class="mb-1"><i class="fas fa-plus-circle text-success me-2"></i>فاتورة شراء جديدة</h2>
        <p class="text-muted mb-0">إضافة فاتورة شراء جديدة للمخزون</p>
    </div>
    <div>
        <a href="inventory.php?action=purchases" class="btn btn-outline-secondary">
            <i class="fas fa-arrow-right ms-2"></i>رجوع للقائمة
        </a>
    </div>
</div>

<div class="form-card role-card card-item">
    <div class="card-item-header">
        <h5 class="mb-0"><i class="fas fa-plus-circle text-success ms-2"></i>فاتورة شراء جديدة</h5>
    </div>
    <div class="card-item-body">
        <form method="POST" id="purchaseForm">
            <!-- معلومات الفاتورة -->
            <div class="row mb-4">
                <div class="col-md-4">
                    <label for="supplier_id" class="form-label">المورد <span class="text-danger">*</span></label>
                    <select class="form-select select2" id="supplier_id" name="supplier_id" required>
                        <option value="">اختر المورد</option>
                        <?php foreach ($suppliers as $sup): ?>
                        <option value="<?php echo $sup['id']; ?>" <?php echo (isset($_GET['supplier_id']) && $_GET['supplier_id'] == $sup['id']) ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($sup['supplier_name_ar'] ?: $sup['supplier_name']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="invalid-feedback">يرجى اختيار المورد</div>
                </div>
                
                <div class="col-md-3">
                    <label for="purchase_date" class="form-label">تاريخ الشراء</label>
                    <input type="date" class="form-control" id="purchase_date" name="purchase_date" value="<?php echo date('Y-m-d'); ?>">
                </div>
                
                <div class="col-md-3">
                    <label for="invoice_number" class="form-label">رقم الفاتورة</label>
                    <input type="text" class="form-control" id="invoice_number" name="invoice_number" placeholder="اختياري - سيتم إنشاؤه تلقائياً">
                </div>
            </div>
            
            <div class="row mb-4">
                <div class="col-md-3">
                    <label for="payment_method" class="form-label">طريقة الدفع</label>
                    <select class="form-select" id="payment_method" name="payment_method">
                        <option value="CASH">نقدي</option>
                        <option value="BANK_TRANSFER">تحويل بنكي</option>
                        <option value="CHECK">شيك</option>
                        <option value="CREDIT">آجل</option>
                    </select>
                </div>
                
                <div class="col-md-3">
                    <label for="payment_status" class="form-label">حالة الدفع</label>
                    <select class="form-select" id="payment_status" name="payment_status">
                        <option value="PENDING">قيد الانتظار</option>
                        <option value="PAID">مدفوع</option>
                        <option value="PARTIAL">مدفوع جزئياً</option>
                    </select>
                </div>
                
                <div class="col-md-6">
                    <label for="notes" class="form-label">ملاحظات</label>
                    <input type="text" class="form-control" id="notes" name="notes" placeholder="ملاحظات إضافية">
                </div>
            </div>
            
            <!-- إضافة أصناف -->
            <div class="form-card role-card card-item mb-4">
                <div class="card-item-header">
                    <h6 class="mb-0"><i class="fas fa-plus-circle ms-2"></i>إضافة أصناف</h6>
                </div>
                <div class="card-item-body">
                    <div class="row mb-3">
                        <div class="col-md-5">
                            <label class="form-label">الصنف</label>
                            <select class="form-select select2" id="item_selector">
                                <option value="">اختر صنفاً</option>
                                <?php foreach ($available_items as $item): ?>
                                <option value="<?php echo $item['id']; ?>" 
                                        data-name="<?php echo htmlspecialchars($item['item_name_ar']); ?>"
                                        data-code="<?php echo htmlspecialchars($item['item_code']); ?>"
                                        data-unit="<?php echo $item['unit_of_measure']; ?>">
                                    <?php echo $item['item_code'] . ' - ' . $item['item_name_ar']; ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">الكمية</label>
                            <input type="number" class="form-control" id="item_quantity" min="1" value="1">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">سعر الوحدة</label>
                            <input type="number" class="form-control" id="item_unit_cost" min="0" step="0.001" value="0">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">الإجمالي</label>
                            <input type="number" class="form-control" id="item_total" readonly value="0">
                        </div>
                        <div class="col-md-1 align-self-end">
                            <button type="button" class="btn btn-success w-100" onclick="addItemToList()">
                                <i class="fas fa-plus"></i>
                            </button>
                        </div>
                    </div>
                    
                    <!-- قائمة الأصناف المضافة -->
                    <div id="items_list" class="mt-3">
                        <!-- سيتم إضافة الأصناف هنا ديناميكياً -->
                    </div>
                    
                    <!-- حقل مخفي لتخزين بيانات الأصناف -->
                    <input type="hidden" name="items_data" id="items_data" value="[]">
                </div>
            </div>
            
            <!-- ملخص الفاتورة -->
            <div class="row">
                <div class="col-md-6 offset-md-6">
                    <table class="table table-bordered">
                        <tr>
                            <th>المجموع الفرعي</th>
                            <td id="subtotal_display" class="text-end">0.00 $</td>
                        </tr>
                        <tr>
                            <th>الضريبة</th>
                            <td class="text-end">
                                <input type="number" class="form-control form-control-sm text-end" id="tax_amount" name="tax_amount" value="0" step="0.001" onchange="updateTotals()" style="width: 120px; display: inline-block;">
                                $
                            </td>
                        </tr>
                        <tr>
                            <th>الخصم</th>
                            <td class="text-end">
                                <input type="number" class="form-control form-control-sm text-end" id="discount_amount" name="discount_amount" value="0" step="0.001" onchange="updateTotals()" style="width: 120px; display: inline-block;">
                                $
                            </td>
                        </tr>
                        <tr class="table-primary">
                            <th>الإجمالي</th>
                            <td id="total_display" class="text-end fw-bold">0.00 $</td>
                        </tr>
                    </table>
                </div>
            </div>
            
            <div class="text-center mt-4">
                <button type="submit" name="add_purchase" class="btn btn-primary btn-lg px-5">
                    <i class="fas fa-save ms-2"></i>حفظ فاتورة الشراء
                </button>
                <a href="inventory.php?action=purchases" class="btn btn-secondary btn-lg px-5 ms-2">
                    <i class="fas fa-times ms-2"></i>إلغاء
                </a>
            </div>
        </form>
    </div>
</div>

<script>
// مصفوفة لتخزين الأصناف المضافة
let purchaseItems = [];
let itemIndex = 0;

// تحديث الإجمالي عند تغيير الكمية أو السعر
document.getElementById('item_quantity').addEventListener('input', updateItemTotal);
document.getElementById('item_unit_cost').addEventListener('input', updateItemTotal);

function updateItemTotal() {
    const quantity = parseFloat(document.getElementById('item_quantity').value) || 0;
    const unitCost = parseFloat(document.getElementById('item_unit_cost').value) || 0;
    const total = quantity * unitCost;
    document.getElementById('item_total').value = total.toFixed(3);
}

// إضافة صنف إلى القائمة
function addItemToList() {
    const selector = document.getElementById('item_selector');
    const selectedOption = selector.options[selector.selectedIndex];
    
    if (!selector.value) {
        alert('يرجى اختيار صنف');
        return;
    }
    
    const itemId = selector.value;
    const itemName = selectedOption.dataset.name;
    const itemCode = selectedOption.dataset.code;
    const unit = selectedOption.dataset.unit;
    const quantity = parseFloat(document.getElementById('item_quantity').value) || 1;
    const unitCost = parseFloat(document.getElementById('item_unit_cost').value) || 0;
    const total = quantity * unitCost;
    
    if (quantity <= 0) {
        alert('الكمية يجب أن تكون أكبر من صفر');
        return;
    }
    
    if (unitCost <= 0) {
        alert('سعر الوحدة يجب أن يكون أكبر من صفر');
        return;
    }
    
    // التحقق من عدم تكرار الصنف
    if (purchaseItems.some(item => item.id == itemId)) {
        if (!confirm('هذا الصنف موجود مسبقاً. هل تريد إضافته مرة أخرى؟')) {
            return;
        }
    }
    
    const item = {
        id: itemId,
        name: itemName,
        code: itemCode,
        unit: unit,
        quantity: quantity,
        unit_cost: unitCost,
        total: total,
        index: itemIndex++
    };
    
    purchaseItems.push(item);
    renderItemsList();
    updateTotals();
    
    // إعادة تعيين حقول الإدخال
    document.getElementById('item_quantity').value = 1;
    document.getElementById('item_unit_cost').value = 0;
    document.getElementById('item_total').value = 0;
    selector.value = '';
    
    // تفعيل Select2 مرة أخرى
    $('#item_selector').trigger('change');
}

// عرض قائمة الأصناف
function renderItemsList() {
    const container = document.getElementById('items_list');
    if (purchaseItems.length === 0) {
        container.innerHTML = '<div class="alert alert-info text-center">لا توجد أصناف مضافة. قم بإضافة الأصناف أعلاه.</div>';
        return;
    }
    
    let html = '<div class="table-responsive"><table class="table table-sm table-hover">';
    html += '<thead class="table-light"><tr>' +
            '<th>#</th><th>كود الصنف</th><th>اسم الصنف</th><th>الكمية</th><th>الوحدة</th><th>سعر الوحدة</th><th>الإجمالي</th><th></th>' +
            '</tr></thead><tbody>';
    
    purchaseItems.forEach((item, index) => {
        html += `<tr>
            <td>${index + 1}</td>
            <td><code>${item.code}</code></td>
            <td>${item.name}</td>
            <td class="text-center">${item.quantity}</td>
            <td>${item.unit}</td>
            <td class="text-end">${item.unit_cost.toFixed(3)} $</td>
            <td class="text-end fw-bold">${item.total.toFixed(3)} $</td>
            <td class="text-center">
                <span class="remove-item text-danger" style="cursor: pointer;" onclick="removeItem(${item.index})">
                    <i class="fas fa-trash-alt"></i>
                </span>
            </td>
        </tr>`;
    });
    
    html += '</tbody></table></div>';
    container.innerHTML = html;
    
    // تحديث الحقل المخفي
    document.getElementById('items_data').value = JSON.stringify(purchaseItems.map(item => ({
        id: item.id,
        quantity: item.quantity,
        unit_cost: item.unit_cost,
        total: item.total
    })));
}

// حذف صنف من القائمة
function removeItem(index) {
    purchaseItems = purchaseItems.filter(item => item.index != index);
    renderItemsList();
    updateTotals();
}

// تحديث الإجماليات
function updateTotals() {
    const subtotal = purchaseItems.reduce((sum, item) => sum + item.total, 0);
    const tax = parseFloat(document.getElementById('tax_amount').value) || 0;
    const discount = parseFloat(document.getElementById('discount_amount').value) || 0;
    const total = subtotal + tax - discount;
    
    document.getElementById('subtotal_display').innerHTML = subtotal.toFixed(3) + ' $';
    document.getElementById('total_display').innerHTML = total.toFixed(3) + ' $';
}

// تفعيل Select2
$(document).ready(function() {
    $('.select2').select2({
        theme: 'bootstrap-5',
        width: '100%',
        placeholder: 'اختر...'
    });
    
    // إذا كان هناك item_id محدد في URL، قم بإضافته تلقائياً
    <?php if (isset($_GET['item_id']) && $_GET['item_id'] > 0): ?>
    setTimeout(function() {
        const itemId = <?php echo intval($_GET['item_id']); ?>;
        $('#item_selector').val(itemId).trigger('change');
        document.getElementById('item_quantity').focus();
    }, 500);
    <?php endif; ?>
});
</script>