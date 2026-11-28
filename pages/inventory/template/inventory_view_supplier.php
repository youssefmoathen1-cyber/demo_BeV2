<?php
// pages/inventory/inventory_view_supplier.php - عرض تفاصيل المورد
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h2 class="mb-1"><i class="fas fa-truck text-success me-2"></i>تفاصيل المورد</h2>
        <p class="text-muted mb-0">عرض جميع معلومات المورد والفواتير المرتبطة به</p>
    </div>
    <div>
        <?php if (hasPermission('inventory', 'allow_add')): ?>
        <a href="inventory.php?action=add_purchase&supplier_id=<?php echo $supplier['id']; ?>" class="btn btn-success me-2">
            <i class="fas fa-shopping-cart ms-2"></i>فاتورة شراء جديدة
        </a>
        <?php endif; ?>
        <a href="inventory.php?action=suppliers" class="btn btn-outline-secondary">
            <i class="fas fa-arrow-right ms-2"></i>رجوع للقائمة
        </a>
    </div>
</div>

<div class="row">
    <div class="col-md-6">
        <div class="card mb-4">
            <div class="card-header bg-success text-white">
                <h5 class="mb-0"><i class="fas fa-info-circle ms-2"></i>معلومات المورد</h5>
            </div>
            <div class="card-body">
                <table class="table table-bordered">
                    <tr>
                        <th width="150">اسم المورد (إنجليزي)</th>
                        <td><?php echo htmlspecialchars($supplier['supplier_name'] ?? '-'); ?></td>
                    </tr>
                    <tr>
                        <th>اسم المورد (عربي)</th>
                        <td><strong><?php echo htmlspecialchars($supplier['supplier_name_ar'] ?? '-'); ?></strong></td>
                    </tr>
                    <tr>
                        <th>الشخص المسؤول</th>
                        <td><?php echo htmlspecialchars($supplier['contact_person'] ?? '-'); ?></td>
                    </tr>
                    <tr>
                        <th>رقم الهاتف</th>
                        <td>
                            <?php if (!empty($supplier['phone'])): ?>
                            <a href="tel:<?php echo $supplier['phone']; ?>"><?php echo htmlspecialchars($supplier['phone']); ?></a>
                            <?php else: ?>
                            -
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th>الجوال</th>
                        <td>
                            <?php if (!empty($supplier['mobile'])): ?>
                            <a href="tel:<?php echo $supplier['mobile']; ?>"><?php echo htmlspecialchars($supplier['mobile']); ?></a>
                            <?php else: ?>
                            -
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th>البريد الإلكتروني</th>
                        <td>
                            <?php if (!empty($supplier['email'])): ?>
                            <a href="mailto:<?php echo $supplier['email']; ?>"><?php echo htmlspecialchars($supplier['email']); ?></a>
                            <?php else: ?>
                            -
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th>العنوان</th>
                        <td><?php echo nl2br(htmlspecialchars($supplier['address'] ?? '-')); ?></td>
                    </tr>
                </table>
            </div>
        </div>
    </div>
    
    <div class="col-md-6">
        <div class="card mb-4">
            <div class="card-header bg-secondary text-white">
                <h5 class="mb-0"><i class="fas fa-chart-pie ms-2"></i>معلومات إضافية</h5>
            </div>
            <div class="card-body">
                <table class="table table-bordered">
                    <tr>
                        <th width="150">الرقم الضريبي</th>
                        <td><?php echo htmlspecialchars($supplier['tax_number'] ?? '-'); ?></td>
                    </tr>
                    <tr>
                        <th>شروط الدفع</th>
                        <td><?php echo htmlspecialchars($supplier['payment_terms'] ?? '-'); ?></td>
                    </tr>
                    <tr>
                        <th>عدد الفواتير</th>
                        <td><span class="badge bg-info"><?php echo count($supplier_purchases); ?> فاتورة</span></td>
                    </tr>
                    <tr>
                        <th>إجمالي المشتريات</th>
                        <td class="fw-bold text-success"><?php 
                            $total = array_sum(array_column($supplier_purchases, 'total_amount'));
                            echo number_format($total, 2); 
                        ?> $</td>
                    </tr>
                    <tr>
                        <th>عدد الأصناف</th>
                        <td><span class="badge bg-primary"><?php echo count($supplier_items); ?> صنف</span></td>
                    </tr>
                    <tr>
                        <th>ملاحظات</th>
                        <td><?php echo nl2br(htmlspecialchars($supplier['notes'] ?? '-')); ?></td>
                    </tr>
                </table>
            </div>
        </div>
    </div>
</div>

<!-- فواتير الشراء من هذا المورد -->
<div class="card mb-4">
    <div class="card-header bg-warning">
        <h5 class="mb-0"><i class="fas fa-shopping-cart ms-2"></i>فواتير الشراء من هذا المورد</h5>
    </div>
    <div class="card-body">
        <?php if (empty($supplier_purchases)): ?>
        <div class="alert alert-info text-center">
            <i class="fas fa-info-circle fa-2x mb-2"></i>
            <p>لا توجد فواتير شراء من هذا المورد</p>
            <?php if (hasPermission('inventory', 'allow_add')): ?>
            <a href="inventory.php?action=add_purchase&supplier_id=<?php echo $supplier['id']; ?>" class="btn btn-sm btn-success">
                <i class="fas fa-plus me-1"></i>إنشاء فاتورة شراء
            </a>
            <?php endif; ?>
        </div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover">
                <thead>
                    <tr>
                        <th>رقم الفاتورة</th>
                        <th>التاريخ</th>
                        <th>عدد الأصناف</th>
                        <th>الإجمالي</th>
                        <th>حالة الدفع</th>
                        <th>الإجراءات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($supplier_purchases as $purchase): ?>
                    <tr>
                        <td><span class="fw-bold"><?php echo htmlspecialchars($purchase['invoice_number']); ?></span></td>
                        <td><?php echo date('Y-m-d', strtotime($purchase['purchase_date'])); ?></td>
                        <td><?php echo $purchase['items_count']; ?></td>
                        <td class="fw-bold"><?php echo number_format($purchase['total_amount'], 2); ?> $</td>
                        <td>
                            <?php
                            $status_class = 'status-pending';
                            $status_text = 'قيد الانتظار';
                            if ($purchase['payment_status'] == 'PAID') {
                                $status_class = 'status-paid';
                                $status_text = 'مدفوع';
                            } elseif ($purchase['payment_status'] == 'CANCELLED') {
                                $status_class = 'status-cancelled';
                                $status_text = 'ملغي';
                            }
                            ?>
                            <span class="status-badge <?php echo $status_class; ?>">
                                <?php echo $status_text; ?>
                            </span>
                        </td>
                        <td>
                            <a href="inventory.php?action=view_purchase&id=<?php echo $purchase['id']; ?>" class="btn btn-sm btn-info">
                                <i class="fas fa-eye"></i>
                            </a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- الأصناف التي يوفرها المورد -->
<div class="card">
    <div class="card-header bg-primary text-white">
        <h5 class="mb-0"><i class="fas fa-box ms-2"></i>الأصناف التي يوفرها المورد</h5>
    </div>
    <div class="card-body">
        <?php if (empty($supplier_items)): ?>
        <div class="alert alert-info text-center">
            <i class="fas fa-info-circle fa-2x mb-2"></i>
            <p>لا توجد أصناف مرتبطة بهذا المورد</p>
        </div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover">
                <thead>
                    <tr>
                        <th>كود الصنف</th>
                        <th>اسم الصنف</th>
                        <th>القسم</th>
                        <th>المخزون الحالي</th>
                        <th>الحد الأدنى</th>
                        <th>الإجراءات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($supplier_items as $item): ?>
                    <tr>
                        <td><code><?php echo htmlspecialchars($item['item_code']); ?></code></td>
                        <td>
                            <a href="inventory.php?action=view&id=<?php echo $item['id']; ?>">
                                <?php echo htmlspecialchars($item['item_name_ar']); ?>
                            </a>
                        </td>
                        <td><?php echo htmlspecialchars($item['category_name'] ?? '-'); ?></td>
                        <td class="<?php 
                            if ($item['current_stock'] <= 0) echo 'text-danger fw-bold';
                            elseif ($item['current_stock'] <= $item['reorder_level']) echo 'text-warning fw-bold';
                            else echo 'text-success';
                        ?>">
                            <?php echo number_format($item['current_stock']); ?> <?php echo htmlspecialchars($item['unit_of_measure']); ?>
                        </td>
                        <td><?php echo number_format($item['reorder_level']); ?></td>
                        <td>
                            <a href="inventory.php?action=view&id=<?php echo $item['id']; ?>" class="btn btn-sm btn-info">
                                <i class="fas fa-eye"></i>
                            </a>
                            <?php if (hasPermission('inventory', 'allow_add')): ?>
                            <a href="inventory.php?action=add_purchase&item_id=<?php echo $item['id']; ?>&supplier_id=<?php echo $supplier['id']; ?>" class="btn btn-sm btn-success">
                                <i class="fas fa-shopping-cart"></i>
                            </a>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>