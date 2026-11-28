<?php
/**
 * توليد ملف Excel (XLSX) للتقارير المالية — يُستخدم للتنزيل وإرسال تليجرام
 * يعتمد على PhpSpreadsheet (يُحمّل عبر loadSpreadsheet من bot_functions.php)
 */

if (!function_exists('getReportTypeName')) {
    function getReportTypeName($type) {
        $names = [
            'income_statement' => 'قائمة الدخل (الإيرادات والمصروفات)',
            'balance_sheet' => 'الميزانية العمومية',
            'cash_flow' => 'قائمة التدفقات النقدية',
            'invoices' => 'تقرير الفواتير',
            'tax_report' => 'تقرير الضرائب',
            'comparative' => 'تقرير المقارنة السنوية',
            'profit_loss' => 'تقرير الأرباح والخسائر',
            'payment_methods' => 'تقرير طرق الدفع'
        ];
        return $names[$type] ?? 'تقرير مالي';
    }
}

if (!function_exists('generateFinancialExcelFile')) {

    function generateFinancialExcelFile($report_type, $date_from, $date_to, $common_data, $revenue_by_method, $expenses_by_category, $invoices_report, $supplier_invoices_report) {
        if (!function_exists('loadSpreadsheet') || !loadSpreadsheet()) {
            return false;
        }

        $ss = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $ss->getActiveSheet();
        $sheet->setRightToLeft(true);
        $sheet->setTitle('الخلاصة اليومية');

        $money = function ($v) { return is_numeric($v) ? (float)$v : 0; };
        $hdrFill = 'DDEBF7';

        $row = 1;
        $sheet->setCellValue("A{$row}", '📊 ' . getReportTypeName($report_type));
        $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(15);
        $row++;
        $sheet->setCellValue("A{$row}", 'الفترة: ' . date('Y-m-d', strtotime($date_from)) . ' ← ' . date('Y-m-d', strtotime($date_to)));
        $row++;
        $sheet->setCellValue("A{$row}", 'مركز بي للتجميل و طب الاسنان 🏥');
        $row += 2;

        $addRow = function($label, $value, $bold = false, $isMoney = true) use ($sheet, &$row, $money) {
            $sheet->setCellValue("A{$row}", $label);
            $sheet->setCellValue("B{$row}", $isMoney ? $money($value) : $value);
            if ($bold) {
                $sheet->getStyle("A{$row}:B{$row}")->getFont()->setBold(true);
            }
            $row++;
        };

        $addTable = function($title, $headers, $rows) use ($sheet, &$row, $hdrFill) {
            $sheet->setCellValue("A{$row}", $title);
            $sheet->getStyle("A{$row}")->getFont()->setBold(true);
            $row++;
            $lastCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($headers));
            foreach ($headers as $idx => $h) {
                $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($idx + 1);
                $sheet->setCellValue("{$col}{$row}", $h);
            }
            $sheet->getStyle("A{$row}:{$lastCol}{$row}")->getFont()->setBold(true);
            $sheet->getStyle("A{$row}:{$lastCol}{$row}")->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB($hdrFill);
            $row++;
            return $lastCol;
        };

        if ($report_type == 'income_statement') {
            $addRow('إجمالي الإيرادات', $common_data['revenue']['total'] ?? 0);
            $addRow('عدد عمليات الإيراد', ($common_data['revenue']['count'] ?? 0), false, false);
            $addRow('إجمالي المصروفات', $common_data['expenses']['total'] ?? 0);
            $addRow('عدد عمليات المصروف', ($common_data['expenses']['count'] ?? 0), false, false);
            $addRow('صافي الدخل (الربح)', $common_data['net_profit'] ?? 0, true);
            $addRow('هامش الربح %', ($common_data['profit_margin'] ?? 0), true, false);
            $row++;
            $addTable('تفاصيل الإيرادات حسب طريقة الدفع', ['طريقة الدفع', 'العدد', 'المبلغ', 'النسبة %'], $revenue_by_method);
            $revTotal = (float)($common_data['revenue']['total'] ?? 0);
            foreach ($revenue_by_method as $m) {
                $pct = $revTotal > 0 ? ((float)($m['total'] ?? 0) / $revTotal * 100) : 0;
                $sheet->setCellValue("A{$row}", $m['method_name'] ?? 'غير محدد');
                $sheet->setCellValue("B{$row}", (int)($m['count'] ?? 0));
                $sheet->setCellValue("C{$row}", $money($m['total'] ?? 0));
                $sheet->setCellValue("D{$row}", round($pct, 1));
                $row++;
            }
            $row++;
            $addTable('تفاصيل المصروفات حسب الفئة', ['فئة المصروف', 'العدد', 'المبلغ', 'النسبة %'], $expenses_by_category);
            $expTotal = (float)($common_data['expenses']['total'] ?? 0);
            foreach ($expenses_by_category as $cat) {
                $pct = $expTotal > 0 ? ((float)($cat['total'] ?? 0) / $expTotal * 100) : 0;
                $sheet->setCellValue("A{$row}", $cat['category_name'] ?? 'أخرى');
                $sheet->setCellValue("B{$row}", (int)($cat['count'] ?? 0));
                $sheet->setCellValue("C{$row}", $money($cat['total'] ?? 0));
                $sheet->setCellValue("D{$row}", round($pct, 1));
                $row++;
            }
        } else {
            $addRow('إجمالي الإيرادات', $common_data['revenue']['total'] ?? 0);
            $addRow('إجمالي المصروفات', $common_data['expenses']['total'] ?? 0);
            $addRow('صافي الدخل (الربح)', $common_data['net_profit'] ?? 0, true);
            $row++;
            $addTable('ملخص الفواتير', ['البيان', 'القيمة'], [
                ['إجمالي الفواتير', (int)($invoices_report['total_invoices'] ?? 0)],
                ['المبلغ الإجمالي', $money($invoices_report['total_amount'] ?? 0)],
                ['المبلغ المحصل', $money($invoices_report['paid_amount'] ?? 0)],
                ['المبلغ المتبقي', $money($invoices_report['remaining_amount'] ?? 0)],
            ]);
            $row++;
            $addTable('ملخص فواتير الموردين', ['البيان', 'القيمة'], [
                ['إجمالي الفواتير', (int)($supplier_invoices_report['total_invoices'] ?? 0)],
                ['المبلغ الإجمالي', $money($supplier_invoices_report['total_amount'] ?? 0)],
                ['المبلغ المتبقي', $money($supplier_invoices_report['remaining_amount'] ?? 0)],
            ]);
        }

        foreach (range('A', 'D') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
        $sheet->getStyle("B2:D{$row}")->getNumberFormat()->setFormatCode('#,##0.00');

        $path = sys_get_temp_dir() . '/financial_' . date('Ymd') . '_' . uniqid('', true) . '.xlsx';
        $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($ss);
        $writer->save($path);
        return $path;
    }

}

// ==================== بناء بيانات قائمة الدخل من قاعدة البيانات ====================
// تُستخدم من المهمة التلقائية (cron) ومن أوامر البوت (لا تحتاج جلسة مستخدم)
if (!function_exists('buildFinancialIncomeStatementData')) {

    function buildFinancialIncomeStatementData($pdo, $date_from, $date_to, $scopes = []) {
        // 1. الملخص المالي الموحّد
        $fin = getFinancialSummary($pdo, $date_from, $date_to, $scopes);
        $common_data = [
            'revenue' => ['total' => $fin['revenue'], 'count' => $fin['revenue_count']],
            'expenses' => ['total' => $fin['expenses'], 'count' => 0],
            'net_profit' => $fin['net_profit'],
            'profit_margin' => $fin['profit_margin'],
            'collections' => $fin['collections'],
            'commission' => $fin['commission'],
        ];

        // 2. الإيرادات حسب طريقة الدفع
        $stmt = $pdo->prepare("
            SELECT 
                COALESCE(pm.method_name_ar, 'غير محدد') as method_name,
                COUNT(*) as count,
                COALESCE(SUM(combined.amount), 0) as total
            FROM (
                SELECT p.payment_method as method_code, p.amount_in_base_currency as amount
                FROM payments p
                WHERE p.direction='INCOMING' AND p.status='COMPLETED' AND p.deleted_at IS NULL
                  AND p.receivable_id NOT IN (SELECT receivable_id FROM patient_credit_consumptions WHERE receivable_id IS NOT NULL)
                  AND DATE(p.payment_date) BETWEEN ? AND ?
                UNION ALL
                SELECT pm2.method_code, r.amount_in_usd as amount
                FROM receivables r
                LEFT JOIN payment_methods pm2 ON r.method_id = pm2.id
                WHERE r.status='COMPLETED' AND r.deleted_at IS NULL
                  AND r.payment_id IS NULL AND r.transaction_type IN ('PAYMENT','ADVANCE')
                  AND r.id NOT IN (SELECT receivable_id FROM patient_credit_consumptions WHERE receivable_id IS NOT NULL)
                  AND DATE(r.payment_date) BETWEEN ? AND ?
            ) combined
            LEFT JOIN payment_methods pm ON combined.method_code = pm.method_code
            GROUP BY pm.method_name_ar
            ORDER BY total DESC
        ");
        $stmt->execute([$date_from, $date_to, $date_from, $date_to]);
        $revenue_by_method = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // 3. المصروفات حسب الفئة
        try {
            $stmt = $pdo->prepare("
                SELECT 
                    combined.category_name,
                    COUNT(*) as count,
                    COALESCE(SUM(combined.amount), 0) as total
                FROM (
                    SELECT ec.category_name_ar as category_name, oe.amount_in_base_currency as amount
                    FROM operating_expenses oe
                    LEFT JOIN expense_categories ec ON oe.expense_category_id = ec.id
                    WHERE oe.deleted_at IS NULL AND oe.approval_status = 'APPROVED'
                      AND oe.expense_date BETWEEN ? AND ?
                    UNION ALL
                    SELECT 'موردون' as category_name, p.amount_in_base_currency as amount
                    FROM payments p
                    WHERE p.direction = 'OUTGOING' AND p.status = 'COMPLETED' AND p.deleted_at IS NULL
                    AND p.source_type = 'SUPPLIER'
                    AND p.payment_date BETWEEN ? AND ?
                    UNION ALL
                    SELECT 
                        CASE p.source_type
                            WHEN 'EMPLOYEE' THEN 'رواتب'
                            WHEN 'INSURANCE' THEN 'تأمين'
                            WHEN 'LAB' THEN 'مخابر'
                            WHEN 'OTHER' THEN 'أخرى'
                            ELSE p.source_type
                        END as category_name,
                        p.amount_in_base_currency as amount
                    FROM payments p
                    WHERE p.direction = 'OUTGOING' AND p.status = 'COMPLETED' AND p.deleted_at IS NULL
                    AND (p.source_type NOT IN ('EXPENSE', 'SUPPLIER') OR p.source_type IS NULL)
                    AND p.payment_date BETWEEN ? AND ?
                ) combined
                GROUP BY combined.category_name
                ORDER BY total DESC
            ");
            $stmt->execute([$date_from, $date_to, $date_from, $date_to, $date_from, $date_to]);
            $expenses_by_category = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            $expenses_by_category = [];
        }

        // 4. ملخص الفواتير
        $stmt = $pdo->prepare("
            SELECT 
                COUNT(*) as total_invoices,
                COALESCE(SUM(total_amount), 0) as total_amount,
                COALESCE(SUM(paid_amount), 0) as paid_amount,
                COALESCE(SUM(remaining_amount), 0) as remaining_amount,
                COUNT(CASE WHEN status = 'PAID' THEN 1 END) as paid_count,
                COUNT(CASE WHEN status = 'PARTIAL' THEN 1 END) as partial_count,
                COUNT(CASE WHEN status = 'OVERDUE' THEN 1 END) as overdue_count
            FROM invoices
            WHERE deleted_at IS NULL
                AND status != 'CANCELLED'
                AND invoice_date BETWEEN ? AND ?
        ");
        $stmt->execute([$date_from, $date_to]);
        $invoices_report = $stmt->fetch(PDO::FETCH_ASSOC);

        // 5. ملخص فواتير الموردين
        $stmt = $pdo->prepare("
            SELECT 
                COUNT(*) as total_invoices,
                COALESCE(SUM(total_amount), 0) as total_amount,
                COALESCE(SUM(paid_amount), 0) as paid_amount,
                COALESCE(SUM(remaining_amount), 0) as remaining_amount
            FROM supplier_invoices
            WHERE deleted_at IS NULL
                AND invoice_date BETWEEN ? AND ?
        ");
        $stmt->execute([$date_from, $date_to]);
        $supplier_invoices_report = $stmt->fetch(PDO::FETCH_ASSOC);

        return [$common_data, $revenue_by_method, $expenses_by_category, $invoices_report, $supplier_invoices_report];
    }

}
