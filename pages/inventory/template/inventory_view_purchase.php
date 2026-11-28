<?php
// pages/inventory/inventory_view_purchase.php - عرض تفاصيل فاتورة الشراء
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h2 class="mb-1"><i class="fas fa-file-invoice text-warning me-2"></i>تفاصيل فاتورة الشراء</h2>
        <p class="text-muted mb-0">فاتورة رقم: <strong><?php echo htmlspecialchars($purchase['invoice_number']); ?></strong></p>
    </div>
    <div>
        <button class="btn btn-outline-secondary me-2" onclick="window.print()">
            <i class="fas fa-print ms-2"></i>طباعة
        </button>
        <a href="inventory.php?action=purchases" class="btn btn-outline-secondary">
            <i class="fas fa-arrow-right ms-2"></i>رجوع للقائمة
        </a>
    </div>
</div>

<div class="card" id="print-area">
    <div class="card-body">
        <!-- رأس الفاتورة -->
        <div class="text-center mb-4">
            <h3><?php echo $clinic_info['name_ar'] ?? 'عيادة'; ?></h3>
            <p class="text-muted">فاتورة شراء</p>
        </div>
        
        <!-- معلومات الفاتورة -->
        <div class="row mb-4">
            <div class="col-md-6">
                <div class="border p-3 rounded">
                    <h6><i class="fas fa-truck me-2"></i>معلومات المورد</h6>
                    <hr>
                    <p class="mb-1"><strong>اسم المورد:</strong> <?php echo htmlspecialchars($purchase['supplier_name_ar'] ?: $purchase['supplier_name']); ?></p>
                    <?php if (!empty($purchase['tax_number'])): ?>
                    <p class="mb-1"><strong>الرقم الضريبي:</strong> <?php echo htmlspecialchars($purchase['tax_number']); ?></p>
                    <?php endif; ?>
                </div>
            </div>
            <div class="col-md-6">
                <div class="border p-3 rounded">
                    <h6><i class="fas fa-file-invoice me-2"></i>معلومات الفاتورة</h6>
                    <hr>
                    <p class="mb-1"><strong>رقم الفاتورة:</strong> <?php echo htmlspecialchars($purchase['invoice_number']); ?></p>
                    <p class="mb-1"><strong>تاريخ الفاتورة:</strong> <?php echo date('Y-m-d', strtotime($purchase['purchase_date'])); ?></p>
                    <p class="mb-1"><strong>طريقة الدفع:</strong> 
                        <?php
                        $payment_methods = [
                            'CASH' => 'نقدي',
                            'BANK_TRANSFER' => 'تحويل بنكي',
                            'CHECK' => 'شيك',
                            'CREDIT' => 'آجل'
                        ];
                        echo $payment_methods[$purchase['payment_method']] ?? $purchase['payment_method'];
                        ?>
                    </p>
                    <p class="mb-1"><strong>حالة الدفع:</strong>
                        <?php
                        $status_class = 'badge bg-warning';
                        $status_text = 'قيد الانتظار';
                        if ($purchase['payment_status'] == 'PAID') {
                            $status_class = 'badge bg-success';
                            $status_text = 'مدفوع';
                        } elseif ($purchase['payment_status'] == 'CANCELLED') {
                            $status_class = 'badge bg-danger';
                            $status_text = 'ملغي';
                        }
                        ?>
                        <span class="<?php echo $status_class; ?>"><?php echo $status_text; ?></span>
                    </p>
                </div>
            </div>
        </div>
        
        <!-- أصناف الفاتورة -->
        <h6 class="mb-3"><i class="fas fa-boxes me-2"></i>أصناف الفاتورة</h6>
        <div class="table-responsive">
            <table class="table table-bordered">
                <thead class="table-light">
                    <tr>
                        <th>#</th>
                        <th>كود الصنف</th>
                        <th>اسم الصنف</th>
                        <th>الكمية</th>
                        <th>الوحدة</th>
                        <th>سعر الوحدة</th>
                        <th>الإجمالي</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($purchase_items as $index => $item): ?>
                    <tr>
                        <td><?php echo $index + 1; ?></td>
                        <td><code><?php echo htmlspecialchars($item['item_code']); ?></code></td>
                        <td>
                            <a href="inventory.php?action=view&id=<?php echo $item['item_id']; ?>">
                                <?php echo htmlspecialchars($item['item_name_ar']); ?>
                            </a>
                        </td>
                        <td class="text-center"><?php echo number_format($item['quantity']); ?></td>
                        <td><?php echo htmlspecialchars($item['unit_of_measure']); ?></td>
                        <td class="text-end"><?php echo number_format($item['unit_cost'], 2); ?> $</td>
                        <td class="text-end fw-bold"><?php echo number_format($item['total_cost'], 2); ?> $</td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot class="table-light">
                    <tr>
                        <th colspan="6" class="text-start">المجموع الفرعي</th>
                        <th class="text-end"><?php echo number_format($purchase['subtotal'], 2); ?> $</th>
                    </tr>
                    <?php if ($purchase['tax_amount'] > 0): ?>
                    <tr>
                        <th colspan="6" class="text-start">الضريبة</th>
                        <th class="text-end"><?php echo number_format($purchase['tax_amount'], 2); ?> $</th>
                    </tr>
                    <?php endif; ?>
                    <?php if ($purchase['discount_amount'] > 0): ?>
                    <tr>
                        <th colspan="6" class="text-start">الخصم</th>
                        <th class="text-end text-danger">- <?php echo number_format($purchase['discount_amount'], 2); ?> $</th>
                    </tr>
                    <?php endif; ?>
                    <tr class="table-primary">
                        <th colspan="6" class="text-start">الإجمالي</th>
                        <th class="text-end fw-bold"><?php echo number_format($purchase['total_amount'], 2); ?> $</th>
                    </tr>
                </tfoot>
            </table>
        </div>
        
        <!-- ملاحظات -->
        <?php if (!empty($purchase['notes'])): ?>
        <div class="mt-4">
            <h6><i class="fas fa-sticky-note me-2"></i>ملاحظات</h6>
            <div class="border p-3 rounded bg-light">
                <?php echo nl2br(htmlspecialchars($purchase['notes'])); ?>
            </div>
        </div>
        <?php endif; ?>
        
        <!-- تذييل الفاتورة -->
        <div class="mt-5 pt-3 text-center text-muted">
            <hr>
            <small>تم إنشاء هذه الفاتورة بواسطة نظام إدارة العيادة</small>
        </div>
    </div>
</div>

<style>
@media print {
    .no-print, .btn, .main-sidebar, .main-header, .sidebar-toggle {
        display: none !important;
    }
    #print-area {
        margin: 0 !important;
        padding: 0 !important;
    }
    .card {
        border: none !important;
        box-shadow: none !important;
    }
}
</style>