<?php
// pages/patients/templates/patient_statement.php
/**
 * كشف حساب مريض - صفحة طباعة
 * يعرض ملخص مالي كامل للمريض
 */

$stmt = $pdo->prepare("SELECT COUNT(*) FROM invoices WHERE patient_id = ? AND status != 'CANCELLED' AND deleted_at IS NULL");
$stmt->execute([$patientId]);
$totalInvoices = (int)$stmt->fetchColumn();
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>كشف حساب - <?php echo htmlspecialchars($patient['first_name'] . ' ' . ($patient['father_name'] ?? '') . ' ' . $patient['last_name']); ?></title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Arial', sans-serif; font-size: 12px; color: #333; }
        .statement-container { max-width: 900px; margin: 0 auto; padding: 20px; }
        .statement-header { text-align: center; margin-bottom: 20px; padding-bottom: 15px; border-bottom: 2px solid #333; }
        .clinic-logo { max-height: 80px; margin-bottom: 10px; }
        .clinic-name { font-size: 18px; font-weight: bold; color: #2c3e50; margin-bottom: 5px; }
        .clinic-info { font-size: 11px; color: #666; }
        .statement-title { font-size: 20px; font-weight: bold; color: #2c3e50; margin: 15px 0; text-align: center; }
        .patient-info { background: #f8f9fa; padding: 15px; border-radius: 8px; margin-bottom: 20px; }
        .patient-info-table { width: 100%; border-collapse: collapse; }
        .patient-info-table td { padding: 4px 8px; border-bottom: 1px solid #e9ecef; }
        .patient-info-table td:first-child { font-weight: bold; color: #495057; width: 150px; }
        .financial-summary { display: flex; justify-content: space-between; margin-bottom: 20px; flex-wrap: wrap; gap: 10px; }
        .summary-card { flex: 1; min-width: 150px; background: #fff; border: 1px solid #dee2e6; border-radius: 8px; padding: 12px; text-align: center; box-shadow: 0 1px 3px rgba(0,0,0,0.1); }
        .summary-card .label { font-size: 11px; color: #6c757d; margin-bottom: 5px; text-transform: uppercase; }
        .summary-card .value { font-size: 16px; font-weight: bold; }
        .summary-card.total .value { color: #0d6efd; }
        .summary-card.paid .value { color: #28a745; }
        .summary-card.remaining .value { color: #dc3545; }
        .summary-card.credit .value { color: #17a2b8; }
        .table-section { margin-bottom: 25px; }
        .table-section h4 { font-size: 14px; color: #495057; margin-bottom: 10px; padding-bottom: 5px; border-bottom: 1px solid #dee2e6; }
        .data-table { width: 100%; border-collapse: collapse; margin-bottom: 15px; }
        .data-table th { background: #f8f9fa; padding: 6px 8px; text-align: right; font-size: 10px; font-weight: bold; color: #495057; border-bottom: 1px solid #dee2e6; }
        .data-table td { padding: 5px 8px; border-bottom: 1px solid #e9ecef; font-size: 11px; text-align: right; }
        .data-table tr:last-child td { border-bottom: none; }
        .data-table .text-center { text-align: center; }
        .data-table .text-success { color: #28a745; }
        .data-table .text-danger { color: #dc3545; }
        .data-table .text-primary { color: #0d6efd; }
        .text-center { text-align: center; }
        .mt-3 { margin-top: 10px; }
        .mb-3 { margin-bottom: 10px; }
        .fw-bold { font-weight: bold; }
        .balance-due { background: #fff3cd; padding: 15px; border-radius: 8px; border: 1px solid #ffc107; margin-top: 15px; }
        .balance-due .amount { font-size: 24px; font-weight: bold; color: #856404; }
        .balance-zero { background: #d4edda; padding: 15px; border-radius: 8px; border: 1px solid #28a745; margin-top: 15px; }
        .balance-zero .amount { font-size: 24px; font-weight: bold; color: #155724; }
        .statement-footer { text-align: center; margin-top: 25px; padding-top: 15px; border-top: 1px solid #6c757d; font-size: 10px; color: #6c757d; }
        .no-data { text-align: center; padding: 20px; color: #6c757d; font-style: italic; }
        @media print {
            body { font-size: 12px; }
            .no-print { display: none !important; }
            .statement-container { padding: 0; }
        }
    </style>
</head>
<body>
    <div class="statement-container">
        <!-- Header -->
        <div class="statement-header">
            <?php if (!empty($clinic_info['clinic_logo'])): ?>
                <img src="<?php echo BASE_URL . '/' . $clinic_info['clinic_logo']; ?>" alt="Logo" class="clinic-logo">
            <?php endif; ?>
            <div class="clinic-name"><?php echo htmlspecialchars($clinic_info['clinic_name'] ?? 'مركز بي للتجميل و طب الاسنان'); ?></div>
            <div class="clinic-info">
                <?php echo htmlspecialchars($clinic_info['address'] ?? ''); ?><br>
                <?php echo htmlspecialchars($clinic_info['phone'] ?? ''); ?> | <?php echo htmlspecialchars($clinic_info['email'] ?? ''); ?>
            </div>
        </div>

        <!-- Title -->
        <div class="statement-title">كشف حساب مالي للمريض</div>

        <!-- Patient Info -->
        <div class="patient-info">
            <table class="patient-info-table">
                <tr>
                    <td>رقم المريض:</td>
                    <td><?php echo htmlspecialchars($patient['patient_number']); ?></td>
                    <td>الاسم الكامل:</td>
                    <td><?php echo htmlspecialchars($patient['first_name'] . ' ' . ($patient['father_name'] ?? '') . ' ' . $patient['last_name']); ?></td>
                </tr>
                <tr>
                    <td>تاريخ الميلاد:</td>
                    <td><?php echo $patient['date_of_birth'] ? formatDate($patient['date_of_birth']) : '---'; ?></td>
                    <td>العمر:</td>
                    <td><?php echo ($patient['date_of_birth'] ? date_diff(date_create($patient['date_of_birth']), date_create('today'))->y : '---'); ?> سنة</td>
                </tr>
                <tr>
                    <td>رقم الهوية:</td>
                    <td><?php echo htmlspecialchars($patient['national_id'] ?? '---'); ?></td>
                    <td>الجنس:</td>
                    <td><?php echo $patient['gender'] == 'MALE' ? 'ذكر' : ($patient['gender'] == 'FEMALE' ? 'أنثى' : '---'); ?></td>
                </tr>
                <tr>
                    <td>الهاتف:</td>
                    <td><?php echo htmlspecialchars($patient['phone'] ?? '---'); ?></td>
                    <td>العنوان:</td>
                    <td><?php echo htmlspecialchars($patient['address'] ?? '---'); ?></td>
                </tr>
                <tr>
                    <td>مزود التأمين:</td>
                    <td><?php echo htmlspecialchars($patient['insurance_provider'] ?? '---'); ?></td>
                    <td>رقم التأمين:</td>
                    <td><?php echo htmlspecialchars($patient['insurance_number'] ?? '---'); ?></td>
                </tr>
                <tr>
                    <td>تاريخ الإصدار:</td>
                    <td><?php echo formatDate(date('Y-m-d')); ?></td>
                    <td>عدد الفواتير:</td>
                    <td><?php echo $totalInvoices; ?> فاتورة</td>
                </tr>
            </table>
        </div>

        <!-- Financial Summary -->
        <div class="financial-summary">
            <div class="summary-card total">
                <div class="label">إجمالي الفواتير</div>
                <div class="value"><?php echo formatCurrency($stats['total_amount']); ?></div>
            </div>
            <div class="summary-card paid">
                <div class="label">المدفوع</div>
                <div class="value"><?php echo formatCurrency($stats['total_paid']); ?></div>
            </div>
            <div class="summary-card remaining">
                <div class="label">المتبقي</div>
                <div class="value"><?php echo formatCurrency($stats['total_remaining']); ?></div>
            </div>
            <div class="summary-card credit">
                <div class="label">تحت الحساب</div>
                <div class="value"><?php echo formatCurrency($creditBalance); ?></div>
            </div>
        </div>

        <!-- Balance Due Section -->
        <?php
        $netBalance = $stats['total_remaining'] - $creditBalance;
        $hasBalance = $stats['total_remaining'] > 0 || $creditBalance > 0;
        ?>
        <?php if ($stats['total_remaining'] > 0 && $stats['total_remaining'] > $creditBalance): ?>
            <div class="balance-due">
                <div class="label">صافي المبلغ المستحق</div>
                <div class="amount"><?php echo formatCurrency($netBalance); ?></div>
            </div>
        <?php elseif ($stats['total_remaining'] <= 0): ?>
            <div class="balance-zero">
                <div class="label">الحساب مسدد بالكامل</div>
                <div class="amount"><?php echo formatCurrency(0); ?></div>
            </div>
        <?php elseif ($creditBalance > $stats['total_remaining']): ?>
            <div class="balance-zero">
                <div class="label">صافي المبلغ المستحق (مع أعتماد تحت الحساب)</div>
                <div class="amount"><?php echo formatCurrency(abs($netBalance)); ?> رصيد موفق</div>
            </div>
        <?php endif; ?>

        <!-- Invoices Table -->
        <div class="table-section">
            <h4><i class="bi bi-receipt"></i> قائمة الفواتير</h4>
            <?php if (empty($invoices)): ?>
                <div class="no-data">لا توجد فواتير مسجلة لهذا المريض</div>
            <?php else: ?>
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>رقم الفاتورة</th>
                            <th>تاريخ الفاتورة</th>
                            <th>المبلغ الإجمالي</th>
                            <th>المدفوع</th>
                            <th>المتبقي</th>
                            <th>الحالة</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($invoices as $i => $inv): ?>
                            <tr>
                                <td class="text-center"><?php echo $i + 1; ?></td>
                                <td><?php echo htmlspecialchars($inv['invoice_number']); ?></td>
                                <td><?php echo formatDate($inv['invoice_date']); ?></td>
                                <td><?php echo formatCurrency($inv['total_amount']); ?></td>
                                <td class="text-success"><?php echo formatCurrency($inv['paid_amount']); ?></td>
                                <td class="text-danger"><?php echo formatCurrency($inv['remaining_amount']); ?></td>
                                <td>
                                    <?php
                                    $invStatusText = ['PAID' => 'مسددة', 'PARTIAL' => 'مدفوع جزئي', 'ISSUED' => 'مصدرة', 'PENDING' => 'معلقة', 'CANCELLED' => 'ملغاة'];
                                    echo $invStatusText[$inv['status']] ?? $inv['status'];
                                    ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <tr style="border-top: 2px solid #dee2e6;">
                            <td colspan="3" class="fw-bold">الإجماليات:</td>
                            <td class="fw-bold"><?php echo formatCurrency($stats['total_amount']); ?></td>
                            <td class="fw-bold text-success"><?php echo formatCurrency($stats['total_paid']); ?></td>
                            <td class="fw-bold text-danger"><?php echo formatCurrency($stats['total_remaining']); ?></td>
                            <td></td>
                        </tr>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <!-- Payments Table -->
        <div class="table-section">
            <h4><i class="bi bi-cash-stack"></i> سندات القبض (المدفوعات المستلمة)</h4>
            <?php if (empty($receivables)): ?>
                <div class="no-data">لا توجد مدفوعات مسجلة لهذا المريض</div>
            <?php else: ?>
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>#</th>
                            <th>رقم السند</th>
                            <th>اسم المستخدم</th>
                            <th>تاريخ الدفع</th>
                            <th>المبلغ</th>
                            <th>طريقة الدفع</th>
                            <th>رقم الفاتورة</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($receivables as $i => $rec): ?>
                            <tr>
                                <td class="text-center"><?php echo $i + 1; ?></td>
                                <td>
                                    <?php echo htmlspecialchars($rec['receipt_number'] ?? '---'); ?>
                                    <?php if (!empty($rec['advance_number']) && $rec['advance_number'] !== ($rec['receipt_number'] ?? '')): ?>
                                    <br><small>رقم الدفعة: <?php echo htmlspecialchars($rec['advance_number']); ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php echo $rec['created_by_name'] ?? ($rec['created_by'] ? 'User #' . $rec['created_by'] : '---'); ?>
                                </td>
                                <td><?php echo formatDate($rec['payment_date']); ?></td>
                                <td class="text-success"><?php echo formatCurrency($rec['amount_in_usd']); ?></td>
                                <td><?php echo htmlspecialchars($rec['method_name_ar'] ?? '---'); ?></td>
                                <td><?php echo htmlspecialchars($rec['inv_no'] ?? '---'); ?></td>
                            </tr>
                        <?php endforeach; ?>
                        <tr style="border-top: 2px solid #dee2e6;">
                            <td colspan="4" class="fw-bold">إجمالي المدفوعات:</td>
                            <td class="fw-bold text-success"><?php echo formatCurrency($stats['total_paid']); ?></td>
                            <td colspan="2"></td>
                        </tr>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <!-- Credit Balance Table -->
        <?php if (!empty($patientCredits)): ?>
        <div class="table-section">
            <h4><i class="bi bi-gem"></i> دفعات تحت الحساب (Pre-payments)</h4>
            <table class="data-table">
                <thead>
<tr>
                         <th>#</th>
                         <th>رقم السند</th>
                         <th>تاريخ التسجيل</th>
                         <th>القيمة الأصلية</th>
                         <th>الرصيد المتبقي</th>
                         <th>الحالة</th>
                         <th>سبب الإلغاء</th>
                     </tr>
                </thead>
                <tbody>
                    <?php foreach ($patientCredits as $i => $credit): ?>
                        <tr>
                            <td class="text-center"><?php echo $i + 1; ?></td>
                            <td>
                                <?php echo htmlspecialchars($credit['receipt_number'] ?? '---'); ?>
                                <?php if (!empty($credit['advance_number']) && $credit['advance_number'] !== ($credit['receipt_number'] ?? '')): ?>
                                <br><small>رقم الدفعة: <?php echo htmlspecialchars($credit['advance_number']); ?></small>
                                <?php endif; ?>
                                <?php if (!empty($credit['created_by_name'])): ?>
                                <br><small>أضاف: <?php echo htmlspecialchars($credit['created_by_name']); ?></small>
                                <?php endif; ?>
                                <?php if (!empty($credit['updated_by_name']) && $credit['updated_by_name'] !== $credit['created_by_name']): ?>
                                <br><small>عدّل: <?php echo htmlspecialchars($credit['updated_by_name']); ?></small>
                                <?php endif; ?>
                            </td>
                            <td><?php echo formatDate($credit['created_at']); ?></td>
                            <td class="text-info"><?php echo formatCurrency($credit['credit_usd']); ?></td>
                            <td class="text-info fw-bold"><?php echo formatCurrency($credit['remaining_usd']); ?></td>
<td><?php echo $credit['status'] ?? '---'; ?></td>
                             <td><?php echo $credit['status'] === 'CANCELLED' ? htmlspecialchars($credit['cancellation_reason'] ?? '') : ''; ?></td>
                         </tr>
                    <?php endforeach; ?>
                    <tr style="border-top: 2px solid #dee2e6;">
                        <td colspan="5" class="fw-bold">إجمالي الرصيد المتاح:</td>
                        <td class="fw-bold text-info"><?php echo formatCurrency($creditBalance); ?></td>
                        <td></td>
                    </tr>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <!-- Footer -->
        <div class="statement-footer">
            <p>تم إصدار هذا الكشف بتاريخ <?php echo formatDate(date('Y-m-d')); ?> الساعة <?php echo date('h:i A'); ?></p>
            <p>هذا الكشف يعتبر ساريا فور إصداره. جميع الصلاحيات محفوظة لعيادة <?php echo htmlspecialchars($clinic_info['clinic_name'] ?? 'مركز بي للتجميل و طب الاسنان'); ?></p>
        </div>
    </div>

    <script>
        window.onload = function() {
            window.print();
        };
    </script>
</body>
</html>
