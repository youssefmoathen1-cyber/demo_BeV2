<?php
// pages/inventory/inventory_edit_form.php - نموذج تعديل الصنف
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h2 class="mb-1"><i class="fas fa-edit text-warning me-2"></i>تعديل بيانات الصنف</h2>
        <p class="text-muted mb-0">تعديل بيانات الصنف: <strong><?php echo htmlspecialchars($item['item_name_ar']); ?></strong></p>
    </div>
    <div>
        <a href="inventory.php?action=items" class="btn btn-outline-secondary me-2">
            <i class="fas fa-arrow-right ms-2"></i>رجوع للقائمة
        </a>
        <a href="inventory.php?action=view&id=<?php echo $item['id']; ?>" class="btn btn-info">
            <i class="fas fa-eye ms-2"></i>عرض
        </a>
    </div>
</div>

<div class="form-card role-card card-item">
    <div class="card-item-header">
        <h5 class="mb-0"><i class="fas fa-edit text-warning ms-2"></i>تعديل بيانات الصنف</h5>
    </div>
    <div class="card-item-body">
        <form method="POST" class="needs-validation" novalidate>
            <input type="hidden" name="edit_item" value="1">
            
            <div class="row mb-3">
                <div class="col-md-6">
                    <label for="item_code" class="form-label">كود الصنف <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="item_code" name="item_code" 
                           value="<?php echo htmlspecialchars($item['item_code']); ?>" required>
                    <div class="invalid-feedback">يرجى إدخال كود الصنف</div>
                </div>
                <div class="col-md-6">
                    <label for="unit_of_measure" class="form-label">وحدة القياس <span class="text-danger">*</span></label>
                    <select class="form-select" id="unit_of_measure" name="unit_of_measure" required>
                        <option value="">اختر...</option>
                        <?php foreach (getUnitsOfMeasure() as $key => $value): ?>
                        <option value="<?php echo $key; ?>" <?php echo $item['unit_of_measure'] == $key ? 'selected' : ''; ?>>
                            <?php echo $value; ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <div class="invalid-feedback">يرجى اختيار وحدة القياس</div>
                </div>
            </div>
            
            <div class="row mb-3">
                <div class="col-md-6">
                    <label for="item_name_ar" class="form-label">اسم الصنف (عربي) <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="item_name_ar" name="item_name_ar" 
                           value="<?php echo htmlspecialchars($item['item_name_ar']); ?>" required>
                    <div class="invalid-feedback">يرجى إدخال اسم الصنف بالعربية</div>
                </div>
                <div class="col-md-6">
                    <label for="item_name" class="form-label">اسم الصنف (إنجليزي) <span class="text-danger">*</span></label>
                    <input type="text" class="form-control" id="item_name" name="item_name" 
                           value="<?php echo htmlspecialchars($item['item_name']); ?>" required>
                    <div class="invalid-feedback">يرجى إدخال اسم الصنف بالإنجليزية</div>
                </div>
            </div>
            
            <div class="row mb-3">
                <div class="col-md-6">
                    <label for="category_id" class="form-label">القسم</label>
                    <select class="form-select" id="category_id" name="category_id">
                        <option value="">-- اختر القسم --</option>
                        <?php foreach ($categories as $cat): ?>
                        <option value="<?php echo $cat['id']; ?>" <?php echo $item['category_id'] == $cat['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($cat['category_name_ar']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6">
                    <label for="default_supplier_id" class="form-label">المورد الرئيسي</label>
                    <select class="form-select" id="default_supplier_id" name="default_supplier_id">
                        <option value="">-- اختر المورد --</option>
                        <?php foreach ($suppliers as $sup): ?>
                        <option value="<?php echo $sup['id']; ?>" <?php echo $item['default_supplier_id'] == $sup['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($sup['supplier_name_ar'] ?: $sup['supplier_name']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            
            <div class="row mb-3">
                <div class="col-md-4">
                    <label for="reorder_level" class="form-label">حد إعادة الطلب</label>
                    <input type="number" class="form-control" id="reorder_level" name="reorder_level" 
                           value="<?php echo $item['reorder_level']; ?>">
                </div>
                <div class="col-md-4">
                    <label for="min_stock" class="form-label">الحد الأدنى</label>
                    <input type="number" class="form-control" id="min_stock" name="min_stock" 
                           value="<?php echo $item['min_stock']; ?>">
                </div>
                <div class="col-md-4">
                    <label for="max_stock" class="form-label">الحد الأقصى</label>
                    <input type="number" class="form-control" id="max_stock" name="max_stock" 
                           value="<?php echo $item['max_stock']; ?>">
                </div>
            </div>
            
            <div class="row mb-3">
                <div class="col-md-6">
                    <label for="location" class="form-label">موقع التخزين</label>
                    <input type="text" class="form-control" id="location" name="location" 
                           value="<?php echo htmlspecialchars($item['location'] ?? ''); ?>" 
                           placeholder="رف - خزانة - غرفة">
                </div>
                <div class="col-md-6">
                    <div class="form-check mt-4">
                        <input class="form-check-input" type="checkbox" id="has_expiry" name="has_expiry" 
                               <?php echo ($item['has_expiry'] ?? 0) ? 'checked' : ''; ?>>
                        <label class="form-check-label" for="has_expiry">
                            له تاريخ انتهاء صلاحية
                        </label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="requires_prescription" name="requires_prescription" 
                               <?php echo ($item['requires_prescription'] ?? 0) ? 'checked' : ''; ?>>
                        <label class="form-check-label" for="requires_prescription">
                            يحتاج وصفة طبية
                        </label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="is_active" name="is_active" 
                               <?php echo ($item['is_active'] ?? 1) ? 'checked' : ''; ?>>
                        <label class="form-check-label" for="is_active">
                            نشط
                        </label>
                    </div>
                </div>
            </div>
            
            <div class="mb-3">
                <label for="description_ar" class="form-label">الوصف (عربي)</label>
                <textarea class="form-control" id="description_ar" name="description_ar" rows="2"><?php echo htmlspecialchars($item['description_ar'] ?? ''); ?></textarea>
            </div>
            
            <div class="mb-3">
                <label for="description" class="form-label">الوصف (إنجليزي)</label>
                <textarea class="form-control" id="description" name="description" rows="2"><?php echo htmlspecialchars($item['description'] ?? ''); ?></textarea>
            </div>
            
            <hr class="my-4">
            
            <div class="alert alert-info">
                <i class="fas fa-info-circle me-2"></i>
                <strong>معلومات إضافية:</strong>
                <ul class="mb-0 mt-2">
                    <li>المخزون الحالي: <strong><?php echo number_format($item['current_stock'] ?? 0); ?></strong> <?php echo htmlspecialchars($item['unit_of_measure'] ?? ''); ?></li>
                    <li>تاريخ الإنشاء: <?php echo formatDateTime($item['created_at'] ?? ''); ?></li>
                    <li>آخر تحديث: <?php echo formatDateTime($item['updated_at'] ?? ''); ?></li>
                </ul>
            </div>
            
            <div class="d-flex justify-content-end gap-2">
                <a href="inventory.php?action=items" class="btn btn-secondary">إلغاء</a>
                <button type="submit" class="btn btn-primary">
                    <i class="fas fa-save ms-2"></i>حفظ التعديلات
                </button>
            </div>
        </form>
    </div>
</div>