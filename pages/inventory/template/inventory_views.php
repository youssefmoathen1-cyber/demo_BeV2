<?php
// pages/inventory/inventory_views.php - ملف عرض المحتوى

// ========== لوحة التحكم (Dashboard) ==========
if ($action == 'dashboard'): ?>
<div class="stats-grid mb-4">
    <a href="inventory.php?action=items" class="stat-card text-decoration-none">
        <div class="stat-icon"><i class="fas fa-box"></i></div>
        <div class="stat-value"><?php echo number_format($stats['total_items']); ?></div>
        <div class="stat-label">إجمالي الأصناف</div>
    </a>
    <a href="inventory.php?action=suppliers" class="stat-card text-decoration-none">
        <div class="stat-icon"><i class="fas fa-truck"></i></div>
        <div class="stat-value"><?php echo number_format($stats['total_suppliers']); ?></div>
        <div class="stat-label">الموردين</div>
    </a>
    <a href="inventory.php?action=items&filter=low_stock" class="stat-card text-decoration-none">
        <div class="stat-icon"><i class="fas fa-exclamation-triangle"></i></div>
        <div class="stat-value"><?php echo number_format($stats['low_stock_count']); ?></div>
        <div class="stat-label">مخزون منخفض</div>
    </a>
    <a href="inventory.php?action=items&filter=out_of_stock" class="stat-card text-decoration-none">
        <div class="stat-icon"><i class="fas fa-times-circle"></i></div>
        <div class="stat-value"><?php echo number_format($stats['out_of_stock']); ?></div>
        <div class="stat-label">أصناف نافدة</div>
    </a>
</div>

<div class="row g-4">
    <div class="col-md-6">
        <div class="card dashboard-card">
            <div class="card-header bg-light">
                <h5 class="mb-0">
                    <i class="fas fa-exclamation-triangle text-warning me-2"></i>
                    الأصناف منخفضة المخزون
                </h5>
            </div>
            <div class="card-body">
                <?php
                $stmt = $pdo->prepare("
                    SELECT i.*, c.category_name_ar as category_name
                    FROM inventory_items i
                    LEFT JOIN inventory_categories c ON i.category_id = c.id
                    WHERE i.current_stock <= i.reorder_level AND i.is_active = 1
                    ORDER BY (i.current_stock / i.reorder_level) ASC
                    LIMIT 10
                ");
                $stmt->execute();
                $low_stock_list = $stmt->fetchAll(PDO::FETCH_ASSOC);
                
                if (empty($low_stock_list)): ?>
                <div class="alert alert-success">
                    <i class="fas fa-check-circle me-2"></i>
                    لا توجد أصناف منخفضة المخزون
                </div>
                <?php else: ?>
                <div class="role-grid">
                    <?php foreach ($low_stock_list as $item): 
                    $percentage = $item['reorder_level'] > 0 ? ($item['current_stock'] / $item['reorder_level']) * 100 : 0;
                    if ($percentage <= 25) {
                        $status_badge = '<span class="badge bg-danger">حرج</span>';
                    } elseif ($percentage <= 50) {
                        $status_badge = '<span class="badge bg-warning">منخفض</span>';
                    } else {
                        $status_badge = '<span class="badge bg-info">تحت المراقبة</span>';
                    }
                    ?>
                    <div class="role-card card-item fade-in-up">
                        <div class="role-card-header card-item-header">
                            <div class="d-flex align-items-center gap-3">
                                <div class="role-icon-box card-icon-box"><i class="fas fa-exclamation-triangle"></i></div>
                                <div>
                                    <div class="role-name-text card-title">
                                        <a href="inventory.php?action=view&id=<?php echo $item['id']; ?>" class="text-decoration-none">
                                            <?php echo htmlspecialchars($item['item_name_ar']); ?>
                                        </a>
                                    </div>
                                    <div class="role-key-text card-subtitle"><?php echo htmlspecialchars($item['category_name'] ?? '-'); ?></div>
                                </div>
                            </div>
                            <?php echo $status_badge; ?>
                        </div>
                        <div class="role-card-body card-item-body">
                            <div class="role-stats card-stats">
                                <span class="role-stat-item card-stat"><i class="fas fa-cubes"></i> المخزون: <?php echo number_format($item['current_stock']); ?></span>
                                <span class="role-stat-item card-stat"><i class="fas fa-arrow-down"></i> الحد الأدنى: <?php echo number_format($item['reorder_level']); ?></span>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <div class="text-center mt-3">
                    <a href="inventory.php?action=items&filter=low_stock" class="btn btn-sm btn-outline-primary">عرض الكل</a>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    
    <div class="col-md-6">
        <div class="card dashboard-card">
            <div class="card-header bg-light">
                <h5 class="mb-0">
                    <i class="fas fa-history text-info me-2"></i>
                    آخر الحركات
                </h5>
            </div>
            <div class="card-body">
                <?php if (empty($recent_transactions)): ?>
                <div class="alert alert-info">
                    <i class="fas fa-info-circle me-2"></i>
                    لا توجد حركات حتى الآن
                </div>
                <?php else: ?>
                <div class="list-group">
                    <?php foreach ($recent_transactions as $trans): ?>
                    <div class="list-group-item">
                        <div class="d-flex justify-content-between">
                            <div>
                                <strong><?php echo htmlspecialchars($trans['item_name_ar']); ?></strong>
                                <span class="badge bg-<?php echo $trans['transaction_type'] == 'PURCHASE' ? 'success' : 'danger'; ?> me-2">
                                    <?php echo $trans['transaction_type'] == 'PURCHASE' ? 'شراء' : 'صرف'; ?>
                                </span>
                            </div>
                            <small class="text-muted"><?php echo timeAgo($trans['created_at']); ?></small>
                        </div>
                        <div class="mt-2">
                            <span class="<?php echo $trans['quantity'] > 0 ? 'transaction-positive' : 'transaction-negative'; ?>">
                                <?php echo number_format($trans['quantity']); ?>
                            </span>
                            <small class="text-muted me-3">بواسطة: <?php echo htmlspecialchars($trans['username'] ?? 'نظام'); ?></small>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- ========== قائمة الأصناف ========== -->
<?php elseif ($action == 'items'): ?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h2 class="mb-1"><i class="fas fa-box text-primary me-2"></i>إدارة الأصناف</h2>
        <p class="text-muted mb-0">إدارة أصناف المخزون والأدوية والمستلزمات الطبية</p>
    </div>
    <div>
        <?php if (hasPermission('inventory', 'allow_add')): ?>
        <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addItemModal">
            <i class="fas fa-plus ms-2"></i>إضافة صنف جديد
        </button>
        <?php endif; ?>
    </div>
</div>

<!-- فلترة -->
<div class="card mb-4">
    <div class="card-body">
        <form method="GET" class="row g-3">
            <input type="hidden" name="action" value="items">
            <div class="col-md-3">
                <label class="form-label">القسم</label>
                <select name="category_id" class="form-select" onchange="this.form.submit()">
                    <option value="">جميع الأقسام</option>
                    <?php foreach ($categories as $cat): ?>
                    <option value="<?php echo $cat['id']; ?>" <?php echo $category_id == $cat['id'] ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($cat['category_name_ar']); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label">المورد</label>
                <select name="supplier_id" class="form-select" onchange="this.form.submit()">
                    <option value="">جميع الموردين</option>
                    <?php foreach ($suppliers as $sup): ?>
                    <option value="<?php echo $sup['id']; ?>" <?php echo $supplier_id == $sup['id'] ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($sup['supplier_name_ar'] ?: $sup['supplier_name']); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">تصفية</label>
                <select name="filter" class="form-select" onchange="this.form.submit()">
                    <option value="">الكل</option>
                    <option value="low_stock" <?php echo ($_GET['filter'] ?? '') == 'low_stock' ? 'selected' : ''; ?>>منخفض المخزون</option>
                    <option value="out_of_stock" <?php echo ($_GET['filter'] ?? '') == 'out_of_stock' ? 'selected' : ''; ?>>نافد</option>
                    <option value="active" <?php echo ($_GET['filter'] ?? '') == 'active' ? 'selected' : ''; ?>>نشط فقط</option>
                    <option value="inactive" <?php echo ($_GET['filter'] ?? '') == 'inactive' ? 'selected' : ''; ?>>غير نشط</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label">بحث</label>
                <input type="text" name="search" class="form-control" placeholder="كود أو اسم..." value="<?php echo htmlspecialchars($_GET['search'] ?? ''); ?>" onchange="this.form.submit()">
            </div>
            <div class="col-md-2 align-self-end">
                <a href="inventory.php?action=items" class="btn btn-secondary w-100">
                    <i class="fas fa-undo ms-2"></i>إعادة تعيين
                </a>
            </div>
        </form>
    </div>
</div>

<!-- كروت الأصناف -->
<?php if (empty($items)): ?>
<div class="empty-state fade-in-up">
    <i class="fas fa-box-open"></i>
    <h4>لا توجد أصناف</h4>
    <p class="text-muted small">قم بإضافة صنف جديد لبدء إدارة المخزون</p>
    <?php if (hasPermission('inventory', 'allow_add')): ?>
    <button type="button" class="btn btn-primary-custom mt-2" data-bs-toggle="modal" data-bs-target="#addItemModal">
        <i class="fas fa-plus me-2"></i>إضافة صنف جديد
    </button>
    <?php endif; ?>
</div>
<?php else: ?>
<div class="role-grid">
    <?php foreach ($items as $item): 
        $stock_class = '';
        if (($item['current_stock'] ?? 0) <= 0) {
            $stock_class = 'stock-critical';
        } elseif (($item['current_stock'] ?? 0) <= ($item['reorder_level'] ?? 0)) {
            $stock_class = 'stock-low';
        }
    ?>
    <div class="role-card card-item fade-in-up">
        <div class="role-card-header card-item-header">
            <div class="d-flex align-items-center gap-3">
                <div class="role-icon-box card-icon-box"><i class="fas fa-box"></i></div>
                <div>
                    <div class="role-name-text card-title">
                        <a href="inventory.php?action=view&id=<?php echo $item['id']; ?>" class="text-decoration-none">
                            <?php echo htmlspecialchars($item['item_name_ar'] ?? '-'); ?>
                        </a>
                    </div>
                    <div class="role-key-text card-subtitle"><?php echo htmlspecialchars($item['item_code'] ?? '-'); ?></div>
                </div>
            </div>
            <?php if (isset($item['is_active']) && $item['is_active']): ?>
            <span class="badge bg-success">نشط</span>
            <?php else: ?>
            <span class="badge bg-danger">غير نشط</span>
            <?php endif; ?>
        </div>
        <div class="role-card-body card-item-body">
            <div class="role-desc card-desc">
                <?php echo htmlspecialchars($item['category_name'] ?? '-'); ?>
                <?php if (!empty($item['default_supplier_name'])): ?>
                <span class="supplier-badge me-2">
                    <i class="fas fa-truck me-1"></i><?php echo htmlspecialchars($item['default_supplier_name']); ?>
                </span>
                <?php endif; ?>
            </div>
            <div class="role-stats card-stats">
                <span class="role-stat-item card-stat"><i class="fas fa-balance-scale"></i> <?php echo htmlspecialchars($item['unit_of_measure'] ?? '-'); ?></span>
                <span class="role-stat-item card-stat <?php echo $stock_class; ?>"><i class="fas fa-cubes"></i> المخزون: <?php echo number_format($item['current_stock'] ?? 0); ?></span>
                <span class="role-stat-item card-stat"><i class="fas fa-arrow-down"></i> الحد: <?php echo number_format($item['reorder_level'] ?? 0); ?></span>
            </div>
        </div>
        <div class="role-actions card-item-footer">
            <a href="inventory.php?action=view&id=<?php echo $item['id']; ?>" class="action-btn card-action view-btn info"><i class="fas fa-eye"></i><span>عرض</span></a>
            <?php if (hasPermission('inventory', 'allow_edit')): ?>
            <a href="inventory.php?action=edit&id=<?php echo $item['id']; ?>" class="action-btn card-action edit-btn warning"><i class="fas fa-edit"></i><span>تعديل</span></a>
            <?php endif; ?>
            <?php if (hasPermission('inventory', 'allow_add')): ?>
            <a href="inventory.php?action=add_purchase&item_id=<?php echo $item['id']; ?>" class="action-btn card-action view-btn info"><i class="fas fa-shopping-cart"></i><span>شراء</span></a>
            <?php endif; ?>
        </div>
    </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- ========== فواتير الشراء ========== -->
<?php elseif ($action == 'purchases'): ?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h2 class="mb-1"><i class="fas fa-shopping-cart text-warning me-2"></i>فواتير الشراء</h2>
        <p class="text-muted mb-0">إدارة فواتير شراء الأصناف من الموردين</p>
    </div>
    <div>
        <?php if (hasPermission('inventory', 'allow_add')): ?>
        <a href="inventory.php?action=add_purchase" class="btn btn-warning">
            <i class="fas fa-plus ms-2"></i>فاتورة شراء جديدة
        </a>
        <?php endif; ?>
    </div>
</div>

<?php if (empty($recent_purchases)): ?>
<div class="empty-state fade-in-up">
    <i class="fas fa-receipt"></i>
    <h4>لا توجد فواتير شراء</h4>
    <p class="text-muted small">قم بإنشاء فاتورة شراء جديدة</p>
    <?php if (hasPermission('inventory', 'allow_add')): ?>
    <a href="inventory.php?action=add_purchase" class="btn btn-primary-custom mt-2"><i class="fas fa-plus me-2"></i>إنشاء فاتورة شراء</a>
    <?php endif; ?>
</div>
<?php else: ?>
<div class="role-grid">
    <?php foreach ($recent_purchases as $purchase): 
    $status_pay_class = 'pending';
    $status_text = 'قيد الانتظار';
    if ($purchase['payment_status'] == 'PAID') {
        $status_pay_class = 'paid';
        $status_text = 'مدفوع';
    } elseif ($purchase['payment_status'] == 'CANCELLED') {
        $status_pay_class = 'cancelled';
        $status_text = 'ملغي';
    }
    $payment_methods = [
        'CASH' => 'نقدي', 'BANK_TRANSFER' => 'تحويل بنكي', 'CHECK' => 'شيك', 'CREDIT' => 'آجل'
    ];
    ?>
    <div class="role-card card-item fade-in-up">
        <div class="role-card-header card-item-header">
            <div class="d-flex align-items-center gap-3">
                <div class="role-icon-box card-icon-box"><i class="fas fa-file-invoice"></i></div>
                <div>
                    <div class="role-name-text card-title"><?php echo htmlspecialchars($purchase['invoice_number']); ?></div>
                    <div class="role-key-text card-subtitle">
                        <a href="inventory.php?action=view_supplier&id=<?php echo $purchase['supplier_id']; ?>" class="text-decoration-none">
                            <?php echo htmlspecialchars($purchase['supplier_name_ar'] ?: $purchase['supplier_name']); ?>
                        </a>
                    </div>
                </div>
            </div>
            <span class="status-badge status-<?php echo $status_pay_class; ?>"><?php echo $status_text; ?></span>
        </div>
        <div class="role-card-body card-item-body">
            <div class="role-desc card-desc"><?php echo date('Y-m-d', strtotime($purchase['purchase_date'])); ?></div>
            <div class="role-stats card-stats">
                <span class="role-stat-item card-stat"><i class="fas fa-cubes"></i> <?php echo $purchase['items_count']; ?> صنف</span>
                <span class="role-stat-item card-stat"><i class="fas fa-dollar-sign"></i> <?php echo number_format($purchase['total_amount'], 2); ?></span>
                <span class="role-stat-item card-stat"><i class="fas fa-credit-card"></i> <?php echo $payment_methods[$purchase['payment_method']] ?? $purchase['payment_method']; ?></span>
            </div>
        </div>
        <div class="role-actions card-item-footer">
            <a href="inventory.php?action=view_purchase&id=<?php echo $purchase['id']; ?>" class="action-btn card-action view-btn info"><i class="fas fa-eye"></i><span>عرض</span></a>
            <button class="action-btn card-action view-btn info" onclick="window.print()"><i class="fas fa-print"></i><span>طباعة</span></button>
        </div>
    </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- ========== الموردين ========== -->
<?php elseif ($action == 'suppliers'): ?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h2 class="mb-1"><i class="fas fa-truck text-success me-2"></i>إدارة الموردين</h2>
        <p class="text-muted mb-0">إدارة موردي الأصناف والمستلزمات الطبية</p>
    </div>
    <div>
        <?php if (hasPermission('inventory', 'allow_add')): ?>
        <button type="button" class="btn btn-success" data-bs-toggle="modal" data-bs-target="#addSupplierModal">
            <i class="fas fa-plus ms-2"></i>إضافة مورد جديد
        </button>
        <?php endif; ?>
    </div>
</div>

<div class="row">
    <?php foreach ($suppliers as $supplier): ?>
    <div class="col-md-4 mb-4">
        <div class="card h-100 dashboard-card">
            <div class="card-body">
                <div class="d-flex justify-content-between align-items-start">
                    <div>
                        <h5 class="card-title">
                            <i class="fas fa-truck text-success me-2"></i>
                            <?php echo htmlspecialchars($supplier['supplier_name_ar'] ?: $supplier['supplier_name']); ?>
                        </h5>
                        <?php if (!empty($supplier['supplier_name']) && $supplier['supplier_name_ar'] != $supplier['supplier_name']): ?>
                        <h6 class="card-subtitle mb-2 text-muted"><?php echo htmlspecialchars($supplier['supplier_name']); ?></h6>
                        <?php endif; ?>
                    </div>
                    <span class="badge bg-info"><?php echo $supplier['purchase_count'] ?? 0; ?> فاتورة</span>
                </div>
                
                <div class="mt-3">
                    <?php if (!empty($supplier['contact_person'])): ?>
                    <p class="mb-1">
                        <i class="fas fa-user me-2 text-muted"></i>
                        <?php echo htmlspecialchars($supplier['contact_person']); ?>
                    </p>
                    <?php endif; ?>
                    
                    <?php if (!empty($supplier['phone'])): ?>
                    <p class="mb-1">
                        <i class="fas fa-phone me-2 text-muted"></i>
                        <?php echo htmlspecialchars($supplier['phone']); ?>
                    </p>
                    <?php endif; ?>
                    
                    <?php if (!empty($supplier['mobile'])): ?>
                    <p class="mb-1">
                        <i class="fas fa-mobile-alt me-2 text-muted"></i>
                        <?php echo htmlspecialchars($supplier['mobile']); ?>
                    </p>
                    <?php endif; ?>
                    
                    <?php if (!empty($supplier['email'])): ?>
                    <p class="mb-1">
                        <i class="fas fa-envelope me-2 text-muted"></i>
                        <?php echo htmlspecialchars($supplier['email']); ?>
                    </p>
                    <?php endif; ?>
                </div>
                
                <div class="mt-3 d-flex justify-content-between">
                    <div>
                        <small class="text-muted d-block">إجمالي المشتريات</small>
                        <span class="fw-bold"><?php echo number_format($supplier['total_purchases'] ?? 0, 2); ?> $</span>
                    </div>
                    <div>
                        <small class="text-muted d-block">عدد الأصناف</small>
                        <span class="fw-bold"><?php echo $supplier['item_count'] ?? 0; ?></span>
                    </div>
                </div>
                
                <div class="mt-3">
                    <a href="inventory.php?action=view_supplier&id=<?php echo $supplier['id']; ?>" class="btn btn-sm btn-primary">
                        <i class="fas fa-info-circle me-1"></i>عرض التفاصيل
                    </a>
                    <a href="inventory.php?action=purchases&supplier_id=<?php echo $supplier['id']; ?>" class="btn btn-sm btn-outline-secondary">
                        <i class="fas fa-shopping-cart me-1"></i>فواتير الشراء
                    </a>
                </div>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<!-- ========== الحركات ========== -->
<?php elseif ($action == 'transactions'): ?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h2 class="mb-1"><i class="fas fa-history text-info me-2"></i>سجل الحركات المخزنية</h2>
        <p class="text-muted mb-0">تتبع جميع حركات الدخول والخروج للمخزون</p>
    </div>
</div>

<?php if (empty($recent_transactions)): ?>
<div class="empty-state fade-in-up">
    <i class="fas fa-history"></i>
    <h4>لا توجد حركات</h4>
    <p class="text-muted small">لا توجد حركات مخزنية حتى الآن</p>
</div>
<?php else: ?>
<div class="role-grid">
    <?php foreach ($recent_transactions as $transaction): 
    $type_class = '';
    $type_text = '';
    switch ($transaction['transaction_type'] ?? '') {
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
            $type_text = $transaction['transaction_type'] ?? '-';
    }
    ?>
    <div class="role-card card-item fade-in-up">
        <div class="role-card-header card-item-header">
            <div class="d-flex align-items-center gap-3">
                <div class="role-icon-box card-icon-box"><i class="fas fa-exchange-alt"></i></div>
                <div>
                    <div class="role-name-text card-title">
                        <a href="inventory.php?action=view&id=<?php echo $transaction['item_id']; ?>" class="text-decoration-none">
                            <?php echo htmlspecialchars($transaction['item_name_ar'] ?? '-'); ?>
                        </a>
                    </div>
                    <div class="role-key-text card-subtitle"><?php echo date('Y-m-d H:i', strtotime($transaction['created_at'])); ?></div>
                </div>
            </div>
            <span class="badge bg-<?php echo $type_class; ?>"><?php echo $type_text; ?></span>
        </div>
        <div class="role-card-body card-item-body">
            <div class="role-stats card-stats">
                <span class="role-stat-item card-stat <?php echo ($transaction['quantity'] ?? 0) > 0 ? 'transaction-positive' : 'transaction-negative'; ?>">
                    <i class="fas fa-arrows-alt-v"></i> <?php echo number_format($transaction['quantity'] ?? 0); ?>
                </span>
                <span class="role-stat-item card-stat"><i class="fas fa-dollar-sign"></i> <?php echo number_format($transaction['total_cost'] ?? 0, 2); ?></span>
                <span class="role-stat-item card-stat"><i class="fas fa-user"></i> <?php echo htmlspecialchars($transaction['username'] ?? 'نظام'); ?></span>
            </div>
            <?php if (!empty($transaction['reference_id'])): ?>
            <div class="role-desc card-desc mt-2">
                <small>
                    <?php 
                    if ($transaction['reference_type'] == 'PURCHASE_INVOICE') {
                        echo 'فاتورة شراء #' . $transaction['reference_id'];
                    } else {
                        echo $transaction['reference_type'] ?? '' . ' #' . $transaction['reference_id'];
                    }
                    ?>
                </small>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- ========== باقي الإجراءات ========== -->
<?php elseif ($action == 'edit' && isset($item)): ?>

<?php include 'inventory_edit_form.php'; ?>

<?php elseif ($action == 'view' && isset($item)): ?>

<?php include 'inventory_view_item.php'; ?>

<?php elseif ($action == 'view_supplier' && isset($supplier)): ?>

<?php include 'inventory_view_supplier.php'; ?>

<?php elseif ($action == 'view_purchase' && isset($purchase)): ?>

<?php include 'inventory_view_purchase.php'; ?>

<?php elseif ($action == 'add_purchase'): ?>

<?php include 'inventory_add_purchase.php'; ?>

<?php endif; ?>