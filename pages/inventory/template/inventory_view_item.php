<?php
// pages/inventory/inventory_view_item.php - عرض تفاصيل الصنف
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h2 class="mb-1"><i class="fas fa-box text-info me-2"></i>تفاصيل الصنف</h2>
        <p class="text-muted mb-0">عرض جميع معلومات الصنف والحركات المرتبطة به</p>
    </div>
    <div>
        <?php if (hasPermission('inventory', 'allow_edit')): ?>
        <a href="inventory.php?action=edit&id=<?php echo $item['id']; ?>" class="btn btn-warning me-2">
            <i class="fas fa-edit ms-2"></i>تعديل
        </a>
        <?php endif; ?>
        <?php if (hasPermission('inventory', 'allow_add')): ?>
        <a href="inventory.php?action=add_purchase&item_id=<?php echo $item['id']; ?>" class="btn btn-success me-2">
            <i class="fas fa-shopping-cart ms-2"></i>إضافة فاتورة شراء
        </a>
        <?php endif; ?>
        <a href="inventory.php?action=items" class="btn btn-outline-secondary">
            <i class="fas fa-arrow-right ms-2"></i>رجوع للقائمة
        </a>
    </div>
</div>

<div class="row">
    <div class="col-md-8">
        <div class="card mb-4">
            <div class="card-header bg-primary text-white">
                <h5 class="mb-0"><i class="fas fa-info-circle ms-2"></i>المعلومات الأساسية</h5>
            </div>
            <div class="card-body">
                <div class="row">
                    <div class="col-md-6">
                        <table class="table table-bordered">
                            <tr>
                                <th width="150">كود الصنف</th>
                                <td><code><?php echo htmlspecialchars($item['item_code'] ?? '-'); ?></code></td>
                            </tr>
                            <tr>
                                <th>اسم الصنف (عربي)</th>
                                <td><strong><?php echo htmlspecialchars($item['item_name_ar'] ?? '-'); ?></strong></td>
                            </tr>
                            <tr>
                                <th>اسم الصنف (إنجليزي)</th>
                                <td><?php echo htmlspecialchars($item['item_name'] ?? '-'); ?></td>
                            </tr>
                            <tr>
                                <th>القسم</th>
                                <td><?php echo htmlspecialchars($item['category_name'] ?? '-'); ?></td>
                            </tr>
                            <tr>
                                <th>وحدة القياس</th>
                                <td><?php echo htmlspecialchars($item['unit_of_measure'] ?? '-'); ?></td>
                            </tr>
                        </table>
                    </div>
                    <div class="col-md-6">
                        <table class="table table-bordered">
                            <tr>
                                <th width="150">المورد الرئيسي</th>
                                <td>
                                    <?php if (!empty($item['default_supplier_name'])): ?>
                                    <a href="inventory.php?action=view_supplier&id=<?php echo $item['default_supplier_id']; ?>">
                                        <i class="fas fa-truck me-1"></i>
                                        <?php echo htmlspecialchars($item['default_supplier_name']); ?>
                                    </a>
                                    <?php else: ?>
                                    -
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <tr>
                                <th>موقع التخزين</th>
                                <td><?php echo htmlspecialchars($item['location'] ?? '-'); ?></td>
                            </tr>
                            <tr>
                                <th>تاريخ الانتهاء</th>
                                <td>
                                    <?php if ($item['has_expiry'] ?? 0): ?>
                                    <span class="badge bg-warning">يتطلب متابعة</span>
                                    <?php else: ?>
                                    <span class="badge bg-secondary">لا يوجد</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <tr>
                                <th>يحتاج وصفة طبية</th>
                                <td>
                                    <?php if ($item['requires_prescription'] ?? 0): ?>
                                    <span class="badge bg-danger">نعم</span>
                                    <?php else: ?>
                                    <span class="badge bg-success">لا</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <tr>
                                <th>الحالة</th>
                                <td>
                                    <?php if (isset($item['is_active']) && $item['is_active']): ?>
                                    <span class="badge bg-success">نشط</span>
                                    <?php else: ?>
                                    <span class="badge bg-danger">غير نشط</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        </table>
                    </div>
                </div>
                
                <?php if (!empty($item['description_ar']) || !empty($item['description'])): ?>
                <div class="row mt-3">
                    <div class="col-12">
                        <h6 class="border-bottom pb-2"><i class="fas fa-align-left me-2"></i>الوصف</h6>
                        <p><strong>العربية:</strong> <?php echo nl2br(htmlspecialchars($item['description_ar'] ?? '-')); ?></p>
                        <p><strong>English:</strong> <?php echo nl2br(htmlspecialchars($item['description'] ?? '-')); ?></p>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    
    <div class="col-md-4">
        <div class="card mb-4">
            <div class="card-header bg-<?php 
                $current_stock = $item['current_stock'] ?? 0;
                $reorder_level = $item['reorder_level'] ?? 0;
                if ($current_stock <= 0) echo 'danger';
                elseif ($current_stock <= $reorder_level) echo 'warning';
                else echo 'success';
            ?> text-white">
                <h5 class="mb-0"><i class="fas fa-chart-line ms-2"></i>حالة المخزون</h5>
            </div>
            <div class="card-body text-center">
                <div class="display-1 fw-bold mb-2"><?php echo number_format($current_stock); ?></div>
                <div class="text-muted"><?php echo htmlspecialchars($item['unit_of_measure'] ?? ''); ?></div>
                <hr>
                <div class="row">
                    <div class="col-6">
                        <small class="text-muted d-block">الحد الأدنى</small>
                        <strong><?php echo number_format($reorder_level); ?></strong>
                    </div>
                    <div class="col-6">
                        <small class="text-muted d-block">الحد الأقصى</small>
                        <strong><?php echo number_format($item['max_stock'] ?? 0); ?></strong>
                    </div>
                </div>
                <div class="progress mt-3" style="height: 10px;">
                    <?php
                    $percentage = $item['max_stock'] > 0 ? ($current_stock / $item['max_stock']) * 100 : 0;
                    $percentage = min(100, max(0, $percentage));
                    ?>
                    <div class="progress-bar bg-<?php 
                        if ($current_stock <= 0) echo 'danger';
                        elseif ($current_stock <= $reorder_level) echo 'warning';
                        else echo 'success';
                    ?>" style="width: <?php echo $percentage; ?>%"></div>
                </div>
                <div class="mt-3">
                    <?php if ($current_stock <= 0): ?>
                    <span class="badge bg-danger">نافد</span>
                    <?php elseif ($current_stock <= $reorder_level): ?>
                    <span class="badge bg-warning text-dark">مخزون منخفض</span>
                    <?php else: ?>
                    <span class="badge bg-success">مخزون جيد</span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
        
        <div class="card">
            <div class="card-header bg-secondary text-white">
                <h5 class="mb-0"><i class="fas fa-calendar-alt ms-2"></i>معلومات إضافية</h5>
            </div>
            <div class="card-body">
                <table class="table table-sm">
                    <tr>
                        <th>تاريخ الإنشاء:</th>
                        <td><?php echo formatDateTime($item['created_at'] ?? ''); ?></td>
                    </tr>
                    <tr>
                        <th>آخر تحديث:</th>
                        <td><?php echo formatDateTime($item['updated_at'] ?? ''); ?></td>
                    </tr>
                    <tr>
                        <th>المنشئ:</th>
                        <td><?php echo htmlspecialchars($item['created_by_name'] ?? 'نظام'); ?></td>
                    </tr>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- حركات الصنف -->
<div class="card mt-4">
    <div class="card-header bg-info text-white">
        <h5 class="mb-0"><i class="fas fa-history ms-2"></i>حركات الصنف</h5>
    </div>
    <div class="card-body">
        <?php if (empty($item_transactions)): ?>
        <div class="alert alert-info text-center">
            <i class="fas fa-info-circle fa-2x mb-2"></i>
            <p>لا توجد حركات لهذا الصنف</p>
        </div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover">
                <thead>
                    <tr>
                        <th>التاريخ</th>
                        <th>نوع الحركة</th>
                        <th>الكمية</th>
                        <th>سعر الوحدة</th>
                        <th>التكلفة الإجمالية</th>
                        <th>المرجع</th>
                        <th>المنشئ</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($item_transactions as $trans): ?>
                    <tr>
                        <td><?php echo formatDateTime($trans['created_at']); ?></td>
                        <td>
                            <?php
                            $type_class = '';
                            $type_text = '';
                            switch ($trans['transaction_type'] ?? '') {
                                case 'PURCHASE':
                                    $type_class = 'success';
                                    $type_text = 'شراء';
                                    break;
                                case 'SALE':
                                    $type_class = 'danger';
                                    $type_text = 'صرف';
                                    break;
                                case 'ADJUSTMENT':
                                    $type_class = 'warning';
                                    $type_text = 'تسوية';
                                    break;
                                case 'RETURN':
                                    $type_class = 'info';
                                    $type_text = 'مرتجع';
                                    break;
                                default:
                                    $type_class = 'secondary';
                                    $type_text = $trans['transaction_type'] ?? '-';
                            }
                            ?>
                            <span class="badge bg-<?php echo $type_class; ?>"><?php echo $type_text; ?></span>
                        </td>
                        <td class="<?php echo ($trans['quantity'] ?? 0) > 0 ? 'transaction-positive' : 'transaction-negative'; ?>">
                            <?php echo number_format($trans['quantity'] ?? 0); ?>
                        </td>
                        <td><?php echo number_format($trans['unit_cost'] ?? 0, 2); ?> $</td>
                        <td><?php echo number_format($trans['total_cost'] ?? 0, 2); ?> $</td>
                        <td>
                            <?php if (!empty($trans['reference_id'])): ?>
                            <small>
                                <?php 
                                if ($trans['reference_type'] == 'PURCHASE_INVOICE') {
                                    echo '<a href="inventory.php?action=view_purchase&id=' . $trans['reference_id'] . '">';
                                    echo 'فاتورة شراء #' . $trans['reference_id'];
                                    echo '</a>';
                                } else {
                                    echo $trans['reference_type'] ?? '' . ' #' . $trans['reference_id'];
                                }
                                ?>
                            </small>
                            <?php else: ?>
                            -
                            <?php endif; ?>
                        </td>
                        <td><?php echo htmlspecialchars($trans['username'] ?? 'نظام'); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>