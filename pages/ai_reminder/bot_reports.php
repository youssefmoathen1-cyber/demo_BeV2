<?php
function loadSpreadsheet() {
    if (class_exists('PhpOffice\\PhpSpreadsheet\\Spreadsheet')) return true;
    $autoload = (defined('APP_ROOT') ? APP_ROOT : dirname(__DIR__, 2)) . '/vendor/autoload.php';
    if (!is_readable($autoload)) return false;
    require_once $autoload;
    return class_exists('PhpOffice\\PhpSpreadsheet\\Spreadsheet');
}

function generateKashfExcel($pdfData) {
    if (!loadSpreadsheet()) return null;

    $ss = new PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $ss->getActiveSheet();
    $sheet->setRightToLeft(true);
    $sheet->setTitle('كشف حساب');

    $money = function ($v) { return is_numeric($v) ? (float)$v : 0; };
    $hdrFill = 'DDEBF7';
    $totFill = 'FCE4D6';

    $row = 1;
    $sheet->setCellValue("A{$row}", ($pdfData['icon'] ?? '') . ' ' . ($pdfData['title'] ?? 'كشف حساب'));
    $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(16);
    $row++;
    $sheet->setCellValue("A{$row}", 'الموظف: ' . ($pdfData['employee'] ?? ''));
    $row++;
    $sheet->setCellValue("A{$row}", 'الفترة: ' . ($pdfData['period'] ?? ''));
    $row += 2;

    $colDefs = $pdfData['columns'] ?? [
        ['key' => 'patient', 'label' => 'المريض'],
        ['key' => 'number', 'label' => 'رقم الملف'],
        ['key' => 'date',   'label' => 'تاريخ الإجراء'],
        ['key' => 'service','label' => 'الخدمة'],
        ['key' => 'due',    'label' => 'الفاتورة'],
        ['key' => 'collected', 'label' => 'المدفوع'],
        ['key' => 'remaining', 'label' => 'الباقي'],
        ['key' => 'share',  'label' => 'حصتك'],
    ];
    $colCount = count($colDefs);
    $lastColLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($colCount);

    // تحديد أعمدة الملخص حسب الترتيب الفعلي
    $sumDueCol = ''; $sumCollectedCol = ''; $sumRemainingCol = '';
    foreach ($colDefs as $i => $cd) {
        $letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($i + 1);
        match ($cd['key']) {
            'due' => $sumDueCol = $letter,
            'collected' => $sumCollectedCol = $letter,
            'remaining' => $sumRemainingCol = $letter,
            default => null,
        };
    }
    if (!$sumDueCol) $sumDueCol = 'E';
    if (!$sumCollectedCol) $sumCollectedCol = 'F';
    if (!$sumRemainingCol) $sumRemainingCol = 'G';

    foreach (($pdfData['departments'] ?? []) as $d) {
        $rateLabel = $d['rateText'] ?? '';
        $sheet->setCellValue("A{$row}", $d['name'] . ($rateLabel ? "  ($rateLabel)" : ''));
        $sheet->getStyle("A{$row}")->getFont()->setBold(true);
        $row++;
        foreach ($colDefs as $ci => $cd) {
            $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($ci + 1);
            $sheet->setCellValue("{$col}{$row}", $cd['label']);
        }
        $sheet->getStyle("A{$row}:{$lastColLetter}{$row}")->getFont()->setBold(true);
        $sheet->getStyle("A{$row}:{$lastColLetter}{$row}")->getFill()->setFillType(PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB($hdrFill);
        $row++;

        $isMoneyKey = function($k) { return in_array($k, ['due','collected','remaining','share'], true); };

        foreach (($d['items'] ?? []) as $it) {
            foreach ($colDefs as $ci => $cd) {
                $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($ci + 1);
                $key = $cd['key'];
                if ($key === 'date') {
                    $val = isset($it['date']) && $it['date'] ? formatDateAr($it['date']) : '';
                } elseif ($isMoneyKey($key)) {
                    $val = $money($it[$key] ?? 0);
                } else {
                    $val = $it[$key] ?? '';
                }
                $sheet->setCellValue("{$col}{$row}", $val);
            }
            $row++;
        }

        if (!empty($d['hourly'])) {
            $sheet->setCellValue("A{$row}", '⏰ أجر الساعة');
            $sheet->setCellValue("{$lastColLetter}{$row}", $money($d['hourly']['amount']));
            $row++;
        }

        $sheet->setCellValue("A{$row}", 'إجمالي ' . $d['name']);
        $sheet->setCellValue("{$lastColLetter}{$row}", $money($d['shareTotal']));
        // ملخص مالي للأعمدة الرقمية
        $sheet->setCellValue("{$sumDueCol}{$row}", $money($d['total']));
        $sheet->setCellValue("{$sumCollectedCol}{$row}", $money($d['collected']));
        $sheet->setCellValue("{$sumRemainingCol}{$row}", $money($d['remaining']));
        $sheet->getStyle("A{$row}:{$lastColLetter}{$row}")->getFont()->setBold(true);
        $row += 2;
    }

    $g = $pdfData['grand'] ?? ['due' => 0, 'collected' => 0, 'remaining' => 0, 'share' => 0];
    $sheet->setCellValue("A{$row}", 'الإجمالي العام');
    $sheet->setCellValue("{$sumDueCol}{$row}", $money($g['due']));
    $sheet->setCellValue("{$sumCollectedCol}{$row}", $money($g['collected']));
    $sheet->setCellValue("{$sumRemainingCol}{$row}", $money($g['remaining']));
    $sheet->setCellValue("{$lastColLetter}{$row}", $money($g['share']));
    $sheet->getStyle("A{$row}:{$lastColLetter}{$row}")->getFont()->setBold(true);
    $sheet->getStyle("A{$row}:{$lastColLetter}{$row}")->getFill()->setFillType(PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB($totFill);
    $row++;

    // ===== جدول الايصالات =====
    $receipts = $pdfData['receipts'] ?? [];
    $recCols = $pdfData['receiptColumns'] ?? [];
    if (!empty($receipts) && !empty($recCols)) {
        $recColCount = count($recCols);
        $recLastCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($recColCount);
        $row++;
        $sheet->setCellValue("A{$row}", '🧾 جدول الايصالات');
        $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(14);
        $row++;
        foreach ($recCols as $ci => $cd) {
            $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($ci + 1);
            $sheet->setCellValue("{$col}{$row}", $cd['label']);
        }
        $sheet->getStyle("A{$row}:{$recLastCol}{$row}")->getFont()->setBold(true);
        $sheet->getStyle("A{$row}:{$recLastCol}{$row}")->getFill()->setFillType(PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB($hdrFill);
        $row++;

        $isMoneyRec = function($k) { return in_array($k, ['amount_paid','center_share','doctor_share'], true); };
        $recGrandPaid = 0; $recGrandCenter = 0; $recGrandDoctor = 0;

        foreach ($receipts as $rt) {
            foreach ($recCols as $ci => $cd) {
                $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($ci + 1);
                $key = $cd['key'];
                if ($isMoneyRec($key)) {
                    $sheet->setCellValue("{$col}{$row}", $money($rt[$key] ?? 0));
                } else {
                    $sheet->setCellValue("{$col}{$row}", $rt[$key] ?? '');
                }
            }
            $recGrandPaid += $money($rt['amount_paid'] ?? 0);
            $recGrandCenter += $money($rt['center_share'] ?? 0);
            $recGrandDoctor += $money($rt['doctor_share'] ?? 0);
            $row++;
        }

        $sheet->setCellValue("A{$row}", 'إجمالي الايصالات');
        $sheet->setCellValue("{$recLastCol}{$row}", $money($recGrandDoctor));
        $sheet->setCellValue("D{$row}", $money($recGrandPaid));
        $sheet->setCellValue("E{$row}", $money($recGrandCenter));
        $sheet->getStyle("A{$row}:{$recLastCol}{$row}")->getFont()->setBold(true);
        $sheet->getStyle("A{$row}:{$recLastCol}{$row}")->getFill()->setFillType(PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB($totFill);
        $row++;
    }

    if (!empty($pdfData['salary'])) {
        $sheet->setCellValue("A{$row}", '💼 نظام الراتب: ' . ($pdfData['salary']['system'] ?? ''));
        $row++;
    }
    $sheet->setCellValue("A{$row}", getClinicDisplayName());
    $sheet->getStyle("A{$row}")->getFont()->setBold(true);

    foreach (range('A', $lastColLetter) as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }
    $sheet->getStyle("B2:{$lastColLetter}{$row}")->getNumberFormat()->setFormatCode('#,##0.00');

    $path = sys_get_temp_dir() . '/kashf_' . uniqid('', true) . '.xlsx';
    $writer = new PhpOffice\PhpSpreadsheet\Writer\Xlsx($ss);
    try {
        $writer->save($path);
    } catch (Throwable $e) {
        return null;
    }
    return $path;
}

function kashfRangeFromPreset($preset) {
    $today = date('Y-m-d');
    switch ($preset) {
        case 'kashf_today':      return ['from' => $today, 'to' => $today];
        case 'kashf_yesterday':  $y = date('Y-m-d', strtotime('yesterday')); return ['from' => $y, 'to' => $y];
        case 'kashf_week':
            // أسبوع السبت-الجمعة (النظام العربي)
            $dayOfWeek = (int)date('N'); // 1=Mon...6=Sat, 7=Sun
            if ($dayOfWeek == 6) {            // اليوم سبت
                $weekStart = date('Y-m-d');
            } elseif ($dayOfWeek == 7) {      // اليوم أحد
                $weekStart = date('Y-m-d', strtotime('yesterday'));
            } else {                          // اثنين-جمعة
                $weekStart = date('Y-m-d', strtotime('last saturday'));
            }
            $weekEnd = date('Y-m-d'); // إلى اليوم (لا أيام مستقبلية)
            return ['from' => $weekStart, 'to' => $weekEnd];
        case 'kashf_month':      $m = date('Y-m'); return ['from' => "{$m}-01", 'to' => date('Y-m-t', strtotime("{$m}-01"))];
        case 'kashf_lastmonth':  $lm = date('Y-m', strtotime('first day of last month')); return ['from' => "{$lm}-01", 'to' => date('Y-m-t', strtotime("{$lm}-01"))];
        case 'appt_today':       return ['from' => $today, 'to' => $today];
        case 'appt_yesterday':   $y = date('Y-m-d', strtotime('yesterday')); return ['from' => $y, 'to' => $y];
        case 'appt_week':
            // أسبوع السبت-الجمعة (النظام العربي)
            $dayOfWeek = (int)date('N');
            if ($dayOfWeek == 6) {            // اليوم سبت
                $weekStart = date('Y-m-d');
            } elseif ($dayOfWeek == 7) {      // اليوم أحد
                $weekStart = date('Y-m-d', strtotime('yesterday'));
            } else {                          // اثنين-جمعة
                $weekStart = date('Y-m-d', strtotime('last saturday'));
            }
            $weekEnd = date('Y-m-d', strtotime($weekStart . ' +6 days'));
            return ['from' => $weekStart, 'to' => $weekEnd];
        case 'appt_month':       $m = date('Y-m'); return ['from' => "{$m}-01", 'to' => date('Y-m-t', strtotime("{$m}-01"))];
        case 'appt_lastmonth':   $lm = date('Y-m', strtotime('first day of last month')); return ['from' => "{$lm}-01", 'to' => date('Y-m-t', strtotime("{$lm}-01"))];
        case 'appt_tomorrow':    $t = date('Y-m-d', strtotime('tomorrow')); return ['from' => $t, 'to' => $t];
        default:                 return null;
    }
}

function kashfLabel($preset) {
    return match ($preset) {
        'kashf_today'     => 'اليوم',
        'kashf_yesterday' => 'أمس',
        'kashf_week'      => 'هذا الأسبوع',
        'kashf_month'     => 'هذا الشهر',
        'kashf_lastmonth' => 'الشهر الماضي',
        'appt_today'      => 'اليوم',
        'appt_yesterday'  => 'أمس',
        'appt_week'       => 'هذا الأسبوع',
        'appt_month'      => 'هذا الشهر',
        'appt_lastmonth'  => 'الشهر الماضي',
        'appt_tomorrow'   => 'غداً',
        default           => 'مخصص',
    };
}

function kashfIncludesSalary($from, $to) {
    $d = new DateTime($from);
    return $d->format('Y-m-01') === $from && $d->format('Y-m-t') === $to;
}

function sendKashfPeriod($pdo, $chatId, $user, $dateFrom, $dateTo, $periodName, $icon, $includeSalary = false) {
    $isAccountant = ($user['employee_type'] ?? '') === 'ACCOUNTANT';
    $salaryInfo = null;

    if (!$isAccountant) {
        $stmtSal = $pdo->prepare("
            SELECT es.base_salary, es.hourly_rate, es.commission_rate, es.commission_type,
                   es.performance_bonus, ss.system_name_ar, ss.system_type
            FROM employee_salaries es
            LEFT JOIN salary_systems ss ON es.salary_system_id = ss.id
            WHERE es.employee_id = ? AND es.is_active = 1
            ORDER BY es.created_at DESC LIMIT 1
        ");
        $stmtSal->execute([$user['id']]);
        $salaryInfo = $stmtSal->fetch();
    }

    $isDoctor = ($user['employee_type'] ?? '') === 'DOCTOR';
    $prefix = $isDoctor ? 'د.' : '';

    // المحاسب/الإدارة يرون جميع الإجراءات؛ الطبيب/الفني يرون فقط ما يخصهم
    $seeAll = in_array($user['employee_type'] ?? '', ['ACCOUNTANT', 'ADMIN', 'SUPER_ADMIN'], true);
    $employeeLabel = "{$prefix}{$user['first_name']} {$user['last_name']}";

    $pdfData = [
        'title'    => "كشف حساب {$periodName}",
        'employee' => $employeeLabel,
        'period'   => formatDateAr($dateFrom) . ' إلى ' . formatDateAr($dateTo),
        'icon'     => $icon,
        'departments' => [],
    ];

    // ===== تقرير موحّد =====

    $hasHourly = false; $hourlyRate = 0; $totalHours = 0;
    if (!$isAccountant && $salaryInfo && (float)$salaryInfo['hourly_rate'] > 0) {
        $hasHourly = true;
        $hourlyRate = (float)$salaryInfo['hourly_rate'];
        $stmtH = $pdo->prepare("SELECT COUNT(*) as days, COALESCE(SUM(TIMESTAMPDIFF(HOUR, check_in, check_out)), 0) as hours FROM attendance WHERE employee_id = ? AND work_date BETWEEN ? AND ? AND status = 'present'");
        $stmtH->execute([$user['id'], $dateFrom, $dateTo]);
        $att = $stmtH->fetch();
        $totalHours = (int)$att['hours'];
        if ($totalHours <= 0) $totalHours = 160;
    }

    // ===== للمحاسب/الإدارة: كشف على مستوى الفاتورة (بدون إجراءات) =====
    if ($seeAll) {
        $stmt = $pdo->prepare("
            SELECT i.id, i.invoice_number, i.invoice_date, i.total_amount, i.paid_amount, i.remaining_amount, i.status,
                   CONCAT(p.first_name, ' ', p.last_name) AS patient_name, p.patient_number,
                   CONCAT(e.first_name, ' ', e.last_name) AS doctor_name,
                   (SELECT GROUP_CONCAT(r.receipt_number SEPARATOR ', ') FROM receivables r WHERE r.invoice_id = i.id AND r.deleted_at IS NULL) AS receipts
            FROM invoices i
            LEFT JOIN patients p ON p.id = i.patient_id AND p.deleted_at IS NULL
            LEFT JOIN patient_visits pv ON pv.id = i.visit_id
            LEFT JOIN employees e ON e.id = pv.doctor_id
            WHERE i.deleted_at IS NULL AND i.status != 'CANCELLED'
              AND i.invoice_date BETWEEN ? AND ?
            ORDER BY i.invoice_date, i.id
        ");
        $stmt->execute([$dateFrom, $dateTo]);
        $invRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $msg = "{$icon} *كشف حساب {$periodName}* 💰\n\n";
        $msg .= "👤 {$employeeLabel}\n";
        $msg .= "📅 الفترة: " . formatDateAr($dateFrom) . " إلى " . formatDateAr($dateTo) . "\n\n";

        if (empty($invRows)) {
            $msg .= "✅ لا توجد حركات لهذه الفترة.\n\n";
            $msg .= "━━━━━━━━━━━━━━━━\n*مركز بي للتجميل و طب الاسنان* 🏥";
            sendTelegramLong($chatId, $msg, 'Markdown');
            return;
        }

        $grandTotal = 0; $grandPaid = 0; $grandRem = 0;
        foreach ($invRows as $inv) {
            $due = (float)$inv['total_amount'];
            $paid = (float)$inv['paid_amount'];
            $rem = (float)$inv['remaining_amount'];
            $grandTotal += $due; $grandPaid += $paid; $grandRem += $rem;
            $msg .= "📄 {$inv['invoice_number']} | 👤 " . ($inv['patient_name'] ?: '—') . "\n";
            $msg .= "👨‍⚕️ " . ($inv['doctor_name'] ?: '—') . " | " . formatDateAr($inv['invoice_date']) . "\n";
            $msg .= "💵 $" . number_format($due, 2) . " | ✅ $" . number_format($paid, 2) . " | ⏳ $" . number_format($rem, 2) . "\n";
            if (!empty($inv['receipts'])) {
                $msg .= "🧾 " . $inv['receipts'] . "\n";
            }
            $msg .= "\n";
        }
        $msg .= "━━━━━━━━━━━━━━━━\n";
        $msg .= "📊 الإجمالي: 💵 $" . number_format($grandTotal, 2) . " | ✅ $" . number_format($grandPaid, 2) . " | ⏳ $" . number_format($grandRem, 2) . "\n";
        $msg .= "*مركز بي للتجميل و طب الاسنان* 🏥";

        // Excel
        $rows = [];
        foreach ($invRows as $inv) {
            $rows[] = [
                $inv['invoice_number'],
                $inv['patient_name'] ?: '—',
                $inv['doctor_name'] ?: '—',
                $inv['invoice_date'],
                (float)$inv['total_amount'],
                (float)$inv['paid_amount'],
                (float)$inv['remaining_amount'],
                $inv['receipts'] ?: '—',
            ];
        }
        $xlsx = generateKashfExcelFile('كشف حساب ' . $periodName, ['رقم الفاتورة','المريض','الطبيب','التاريخ','المبلغ','المدفوع','الباقي','الإيصالات'], $rows);
        $caption = "📊 كشف حساب — {$periodName} ({$dateFrom}" . ($dateFrom !== $dateTo ? " ← {$dateTo}" : "") . ")";

        $short = (strtotime($dateTo) - strtotime($dateFrom)) <= 86400;
        if ($short) {
            sendTelegramLong($chatId, $msg, 'Markdown');
        }
        if ($xlsx) {
            sendTelegramDocument((int)$chatId, $xlsx, $caption);
            @unlink($xlsx);
        } elseif (!$short) {
            sendTelegramLong($chatId, $msg, 'Markdown');
        }
        return;
    }

    // غير المحاسب: يرى فقط ما يخصه
    $procJoin = 'pv.doctor_id = ?';
    $doctorSelect = ', em.first_name as doc_first, em.last_name as doc_last, pv.doctor_id';
    $doctorJoin = 'LEFT JOIN employees em ON pv.doctor_id = em.id';

    $stmt = $pdo->prepare("
        SELECT d.id as dept_id, d.department_name,
               ii.id as item_id, ii.total_price, ii.quantity,
               s.service_name_ar, s.id as service_id,
               i.invoice_date as visit_date,
               CONCAT(pt.first_name, ' ', pt.last_name) as patient_name,
               pt.patient_number,
               i.invoice_number,
               ii.total_price as amount_due,
               ROUND(LEAST(ii.total_price,
                    COALESCE(SUM(r.amount_in_usd * (ii.total_price / NULLIF(i.total_amount, 0))), 0)), 2) as amount_collected,
               ROUND(ii.total_price - LEAST(ii.total_price,
                    COALESCE(SUM(r.amount_in_usd * (ii.total_price / NULLIF(i.total_amount, 0))), 0)), 2) as amount_remaining
               {$doctorSelect}
        FROM invoices i
        JOIN patient_visits pv ON i.visit_id = pv.id AND pv.deleted_at IS NULL
        JOIN patients pt ON i.patient_id = pt.id AND pt.deleted_at IS NULL
        JOIN invoice_items ii ON ii.invoice_id = i.id AND ii.deleted_at IS NULL
        JOIN services s ON ii.service_id = s.id AND s.deleted_at IS NULL
        JOIN departments d ON s.department_id = d.id AND d.deleted_at IS NULL
        {$doctorJoin}
        LEFT JOIN receivables r ON r.invoice_id = i.id AND r.status = 'COMPLETED' AND r.deleted_at IS NULL
           AND r.transaction_type NOT IN ('REFUND', 'EXCHANGE_OUT')
           AND r.payment_date BETWEEN ? AND ?
        WHERE i.deleted_at IS NULL AND i.status != 'CANCELLED'
          AND ({$procJoin})
          AND i.invoice_date BETWEEN ? AND ?
        GROUP BY ii.id
        ORDER BY d.department_name, i.invoice_date, ii.id
    ");
    $params = $seeAll
        ? [$dateFrom, $dateTo, $dateFrom, $dateTo]
        : [$dateFrom, $dateTo, $user['id'], $dateFrom, $dateTo];
    $stmt->execute($params);
    $procedures = $stmt->fetchAll();

    // ===== بناء خريطة نسب العمولة لجميع الأطباء (لجميع الأدوار) =====
    $doctorRateMap = [];
    if (!empty($procedures)) {
        $docIds = [];
        foreach ($procedures as $p) {
            $did = (int)$p['doctor_id'];
            if ($did > 0) $docIds[$did] = true;
        }
        if (!empty($docIds)) {
            $ids = implode(',', array_keys($docIds));
            $stmtR = $pdo->query("
                SELECT employee_id, department_id, commission_rate, commission_type
                FROM employee_departments
                WHERE employee_id IN ($ids) AND is_active = 1
            ");
            while ($r = $stmtR->fetch()) {
                $eid = (int)$r['employee_id'];
                $dept = (int)$r['department_id'];
                if (!isset($doctorRateMap[$eid])) $doctorRateMap[$eid] = [];
                $doctorRateMap[$eid][$dept] = [
                    'rate' => (float)$r['commission_rate'],
                    'type' => $r['commission_type'] ?? 'COLLECTED'
                ];
            }
        }
    }

    if (empty($procedures)) {
        $msg = "{$icon} *كشف حساب {$periodName}* 💰\n\n";
        $msg .= "👤 {$employeeLabel}\n";
        $msg .= "📅 الفترة: " . formatDateAr($dateFrom) . " إلى " . formatDateAr($dateTo) . "\n\n";
        $msg .= "✅ لا توجد حركات لهذه الفترة.\n\n";
        $msg .= "━━━━━━━━━━━━━━━━\n*مركز بي للتجميل و طب الاسنان* 🏥";
        sendTelegramLong($chatId, $msg, 'Markdown');
        return;
    }

    $deptData = [];
    foreach ($procedures as $p) {
        $deptId = (int)$p['dept_id'];
        if (!isset($deptData[$deptId])) {
            $deptData[$deptId] = ['name' => $p['department_name'], 'items' => []];
        }
        $deptData[$deptId]['items'][] = $p;
    }

    $msg = "{$icon} *كشف حساب {$periodName}* 💰\n\n";
    $msg .= "👤 {$employeeLabel}\n";
    $msg .= "📅 الفترة: " . formatDateAr($dateFrom) . " إلى " . formatDateAr($dateTo) . "\n\n";

    $grandTotalCollected = 0; $grandTotalShare = 0; $grandHourlyShare = 0;

    foreach ($deptData as $deptId => $dd) {
        // نص العمولة للموظف غير المحاسب
        $rateTxt = '';
        if (!$isAccountant) {
            $userRateInfo = $doctorRateMap[$user['id']][$deptId] ?? null;
            if ($userRateInfo && $userRateInfo['rate'] > 0) {
                $utl = match($userRateInfo['type']) { 'REVENUE' => 'إيرادات', 'COLLECTED' => 'محصل', 'PROCEDURE' => 'إجراءات', 'PROFIT' => 'ربح', default => $userRateInfo['type'] };
                $rateTxt = " ({$userRateInfo['rate']}% على {$utl})";
            }
            $hasComm = $hasHourly ? 'ساعات + عمولة' : 'عمولة';
        }

        $msg .= "━━━━━━━━━━━━━━━━\n";
        if ($isAccountant) {
            $msg .= "🏥 *{$dd['name']}*\n\n";
            $msg .= "📄 `الفاتورة` | 👤 `المريض` | 👨‍⚕️ `الطبيب` | 💵 `المبلغ` | ✅ `المدفوع` | ⏳ `الباقي` | 💰 `الحصة`\n";
        } else {
            $msg .= "🏥 *{$dd['name']}* — {$hasComm}{$rateTxt}\n\n";
            $msg .= "💵 `المبلغ` | ✅ `المدفوع` | ⏳ `الباقي` | 💰 `حصتك`\n";
        }

        $deptTotal = 0; $deptCollected = 0; $deptShare = 0;
        $pdfItems = [];

        foreach ($dd['items'] as $p) {
            $due = (float)$p['amount_due'];
            $collected = (float)$p['amount_collected'];
            $remaining = (float)$p['amount_remaining'];
            $docId = (int)$p['doctor_id'];

            // حساب الحصة لجميع الأدوار
            $docRateInfo = $doctorRateMap[$docId][$deptId] ?? ['rate' => 0, 'type' => 'COLLECTED'];
            $docRate = $docRateInfo['rate'];
            $docCommType = $docRateInfo['type'];
            $docBase = match($docCommType) {
                'REVENUE' => $due, 'COLLECTED' => $collected,
                'PROCEDURE' => $due, 'PROFIT' => $collected * 0.7,
                default => $collected,
            };
            $share = $docRate > 0 ? round($docBase * $docRate / 100, 2) : 0;

            // الفني/الممرض: الحصة تُحسب بنسبته الخاصة على حركات قسمه
            if (!$isAccountant && !$isDoctor) {
                $myRateInfo = $doctorRateMap[$user['id']][$deptId] ?? ['rate' => 0, 'type' => 'COLLECTED'];
                $myBase = match($myRateInfo['type'] ?? 'COLLECTED') {
                    'REVENUE', 'PROCEDURE' => $due,
                    'PROFIT' => $collected * 0.7,
                    default => $collected,
                };
                $share = ($myRateInfo['rate'] > 0) ? round($myBase * $myRateInfo['rate'] / 100, 2) : 0;
            }
            $docName = $p['doc_first'] && $p['doc_last'] ? "{$p['doc_first']} {$p['doc_last']}" : '—';

            $deptTotal += $due;
            $deptCollected += $collected;
            $deptShare += $share;

            if ($isAccountant) {
                $msg .= "📄 {$p['invoice_number']} | 👤 {$p['patient_name']} | 👨‍⚕️ {$docName}\n";
                $msg .= "💵 \$" . number_format($due, 2) . " | ✅ \$" . number_format($collected, 2) . " | ⏳ \$" . number_format($remaining, 2) . " | 💰 \$" . number_format($share, 2) . "\n\n";
            } else {
                $msg .= "👤 {$p['patient_name']} 📁 #{$p['patient_number']}\n";
                $msg .= "• {$p['service_name_ar']}\n";
                $msg .= "💵 \$" . number_format($due, 2) . " | ✅ \$" . number_format($collected, 2) . " | ⏳ \$" . number_format($remaining, 2) . " | 💰 \$" . number_format($share, 2) . "\n\n";
            }

            $pdfItem = [
                'patient' => $p['patient_name'], 'number' => $p['patient_number'],
                'date' => $p['visit_date'], 'service' => $p['service_name_ar'],
                'due' => $due, 'collected' => $collected,
                'remaining' => $remaining, 'share' => $share,
            ];
            if ($isAccountant) {
                $pdfItem['doctor'] = $docName;
                $pdfItem['invoice'] = $p['invoice_number'];
            }
            $pdfItems[] = $pdfItem;
        }

        $hourlyAmount = 0;
        if (!$isAccountant && $hasHourly && $totalHours > 0) {
            $hourlyAmount = $hourlyRate * $totalHours;
            $msg .= "⏰ أجر الساعة (\$" . number_format($hourlyRate, 2) . " × {$totalHours} ساعة)\n";
            $msg .= "💵 \$" . number_format($hourlyAmount, 2) . " | ✅ \$" . number_format($hourlyAmount, 2) . " | ⏳ \$0.00 | 💰 \$" . number_format($hourlyAmount, 2) . "\n\n";
        }

        $deptShareTotal = $deptShare + $hourlyAmount;
        $grandTotalCollected += $deptCollected;
        $grandTotalShare += $deptShare;
        $grandHourlyShare += $hourlyAmount;

        $deptRemaining = $deptTotal - $deptCollected;
        if ($isAccountant) {
            $msg .= "📊 *إجمالي {$dd['name']}*\t💰 \$" . number_format($deptTotal, 2) . " | ✅ \$" . number_format($deptCollected, 2) . " | ⏳ \$" . number_format($deptRemaining, 2) . " | 💰 \$" . number_format($deptShare, 2) . "\n";
        } else {
            $msg .= "📊 *إجمالي {$dd['name']}*\t\$" . number_format($deptTotal, 2) . " | \$" . number_format($deptCollected, 2) . " | \$" . number_format($deptRemaining, 2) . " | \$" . number_format($deptShareTotal, 2) . "\n";
        }

        $pdfData['departments'][] = [
            'name' => $dd['name'],
            'rateText' => $isAccountant ? '' : "{$hasComm}{$rateTxt}",
            'items' => $pdfItems,
            'hourly' => (!$isAccountant && $hasHourly && $hourlyAmount > 0) ? ['amount' => $hourlyAmount] : null,
            'total' => $deptTotal, 'collected' => $deptCollected,
            'remaining' => $deptRemaining, 'shareTotal' => $deptShareTotal,
        ];
    }

    $grandTotalDue = 0;
    foreach ($procedures as $p) { $grandTotalDue += (float)$p['amount_due']; }
    $grandRemaining = $grandTotalDue - $grandTotalCollected;
    $grandAll = $grandTotalShare + $grandHourlyShare;

    $msg .= "━━━━━━━━━━━━━━━━\n";
    $msg .= "📊 *الإجمالي العام:*\n";
    $msg .= "💵 \$" . number_format($grandTotalDue, 2) . " | ✅ \$" . number_format($grandTotalCollected, 2) . " | ⏳ \$" . number_format($grandRemaining, 2) . " | 💰 *\$" . number_format($grandAll, 2) . "*\n";

    if (!$isAccountant && $includeSalary && $salaryInfo) {
        $msg .= "\n━━━━━━━━━━━━━━━━\n";
        $msg .= "💼 *نظام الراتب:* {$salaryInfo['system_name_ar']}\n";
        $bs = (float)$salaryInfo['base_salary']; $hr = (float)$salaryInfo['hourly_rate']; $pb = (float)$salaryInfo['performance_bonus'];
        if ($bs > 0) $msg .= "   💰 أساسي: \$" . number_format($bs, 2) . "\n";
        if ($hr > 0) $msg .= "   ⏰ ساعة: \$" . number_format($hr, 2) . "\n";
        if ($pb > 0) $msg .= "   🎁 مكافأة: \$" . number_format($pb, 2) . "\n";
        $sc = (float)$salaryInfo['commission_rate']; $st = $salaryInfo['commission_type'] ?? 'COLLECTED';
        if ($sc > 0) {
            $tl = match($st) { 'REVENUE' => 'إيرادات', 'COLLECTED' => 'محصل', 'PROCEDURE' => 'إجراءات', 'PROFIT' => 'ربح', default => $st };
            $msg .= "   📊 عمولة نظام: {$sc}% على {$tl}\n";
        }
        $ms = date('Y-m-01', strtotime($dateFrom));
        $ss = $pdo->prepare("SELECT status, net_salary, COALESCE(paid_amount,0) AS paid_amount FROM salary_payments WHERE employee_id=? AND salary_month=? AND deleted_at IS NULL ORDER BY id DESC LIMIT 1");
        $ss->execute([$user['id'], $ms]);
        $sr = $ss->fetch();
        if ($sr) {
            $ns = (float)$sr['net_salary']; $ps = (float)$sr['paid_amount'];
            $msg .= "\n💼 *الراتب الشهري:*\n";
            $msg .= "   💰 صافي: \$" . number_format($ns, 2) . "\n";
            if ($sr['status'] === 'PAID' || ($ns > 0 && $ps >= $ns)) $msg .= "   ✅ *مدفوع كلياً* 💰\n";
            elseif ($ps > 0) $msg .= "   ⚠️ *مدفوع جزئياً* (\$" . number_format($ps, 2) . " من \$" . number_format($ns, 2) . ")\n";
            else $msg .= "   ⏳ *لم يصرف بعد*\n";
        }
    }

    $msg .= "━━━━━━━━━━━━━━━━\n\n*مركز بي للتجميل و طب الاسنان* 🏥";
    $pdfData['grand'] = ['due' => $grandTotalDue, 'collected' => $grandTotalCollected, 'remaining' => $grandRemaining, 'share' => $grandAll];

    // ===== جدول الايصالات (للمحاسب فقط) =====
    $receiptData = [];
    if ($isAccountant) {
        $stmtRec = $pdo->prepare("
            SELECT r.id, r.receipt_number, r.payment_date, r.amount_in_usd,
                   CONCAT(pt.first_name, ' ', pt.last_name) AS patient_name, pt.patient_number,
                   pv.doctor_id, em.first_name AS doc_first, em.last_name AS doc_last,
                   i.id AS invoice_id, i.total_amount,
                   ii.total_price AS item_price, s.department_id
            FROM receivables r
            JOIN invoices i ON r.invoice_id = i.id AND i.deleted_at IS NULL AND i.status != 'CANCELLED'
            JOIN patients pt ON i.patient_id = pt.id AND pt.deleted_at IS NULL
            JOIN patient_visits pv ON i.visit_id = pv.id AND pv.deleted_at IS NULL
            LEFT JOIN employees em ON pv.doctor_id = em.id
            JOIN invoice_items ii ON ii.invoice_id = i.id AND ii.deleted_at IS NULL
            JOIN services s ON ii.service_id = s.id AND s.deleted_at IS NULL
            WHERE r.status = 'COMPLETED' AND r.deleted_at IS NULL
              AND pv.doctor_id = ?
              AND r.payment_date BETWEEN ? AND ?
            ORDER BY r.payment_date, r.id, ii.id
        ");
        $stmtRec->execute([$user['id'], $dateFrom, $dateTo]);
        $rows = $stmtRec->fetchAll();

        // تجميع الايصالات وحساب الحصص
        $receiptGroups = [];
        foreach ($rows as $rec) {
            $rid = (int)$rec['id'];
            if (!isset($receiptGroups[$rid])) {
                $receiptGroups[$rid] = [
                    'receipt_number' => $rec['receipt_number'],
                    'payment_date'   => $rec['payment_date'],
                    'amount_paid'    => (float)$rec['amount_in_usd'],
                    'patient_name'   => $rec['patient_name'],
                    'patient_number' => $rec['patient_number'],
                    'doctor_id'      => (int)$rec['doctor_id'],
                    'doc_name'       => $rec['doc_first'] && $rec['doc_last'] ? "{$rec['doc_first']} {$rec['doc_last']}" : '—',
                    'invoice_id'     => (int)$rec['invoice_id'],
                    'invoice_total'  => (float)$rec['total_amount'],
                    'items'          => [],
                ];
            }
            $receiptGroups[$rid]['items'][] = [
                'dept_id'    => (int)$rec['department_id'],
                'item_price' => (float)$rec['item_price'],
            ];
        }

        if (!empty($receiptGroups)) {
            $msg .= "\n━━━━━━━━━━━━━━━━\n";
            $msg .= "🧾 *جدول الايصالات*\n\n";
            $msg .= "📅 `التاريخ` | 🆔 `رقم الايصال` | 👤 `المريض` | 💵 `المبلغ` | 🏥 `حصة المركز` | 👨‍⚕️ `الطبيب` | 💰 `حصة الطبيب`\n";

            $grandReceiptPaid = 0; $grandReceiptCenter = 0; $grandReceiptDoctor = 0;

            foreach ($receiptGroups as $rg) {
                $docShare = 0;
                $invTotal = $rg['invoice_total'];

                foreach ($rg['items'] as $item) {
                    $ratio = $invTotal > 0 ? $item['item_price'] / $invTotal : 0;
                    $itemCollected = $rg['amount_paid'] * $ratio;

                    $rateInfo = $doctorRateMap[$rg['doctor_id']][$item['dept_id']] ?? ['rate' => 0, 'type' => 'COLLECTED'];
                    $base = match($rateInfo['type']) {
                        'REVENUE' => $itemCollected, 'COLLECTED' => $itemCollected,
                        'PROCEDURE' => $item['item_price'], 'PROFIT' => $itemCollected * 0.7,
                        default => $itemCollected,
                    };
                    $docShare += $rateInfo['rate'] > 0 ? round($base * $rateInfo['rate'] / 100, 2) : 0;
                }

                $centerShare = round($rg['amount_paid'] - $docShare, 2);
                $grandReceiptPaid += $rg['amount_paid'];
                $grandReceiptCenter += $centerShare;
                $grandReceiptDoctor += $docShare;

                $msg .= "📅 {$rg['payment_date']} | 🆔 {$rg['receipt_number']} | 👤 {$rg['patient_name']}\n";
                $msg .= "💵 \$" . number_format($rg['amount_paid'], 2) . " | 🏥 \$" . number_format($centerShare, 2) . " | 👨‍⚕️ {$rg['doc_name']} | 💰 \$" . number_format($docShare, 2) . "\n\n";

                $receiptData[] = [
                    'date'          => $rg['payment_date'],
                    'receipt'       => $rg['receipt_number'],
                    'patient'       => $rg['patient_name'],
                    'amount_paid'   => $rg['amount_paid'],
                    'center_share'  => $centerShare,
                    'doctor'        => $rg['doc_name'],
                    'doctor_share'  => $docShare,
                ];
            }

            $msg .= "📊 *إجمالي الايصالات:* " . count($receiptGroups) . " ايصال\n";
            $msg .= "💵 \$" . number_format($grandReceiptPaid, 2) . " | 🏥 \$" . number_format($grandReceiptCenter, 2) . " | 👨‍⚕️ \$" . number_format($grandReceiptDoctor, 2) . "\n";
        }
    }
    $pdfData['receipts'] = $receiptData;
    if ($isAccountant) {
        $pdfData['columns'] = [
            ['key' => 'patient', 'label' => 'المريض'],
            ['key' => 'number', 'label' => 'رقم الملف'],
            ['key' => 'doctor', 'label' => 'الطبيب'],
            ['key' => 'date', 'label' => 'تاريخ الإجراء'],
            ['key' => 'service', 'label' => 'الخدمة'],
            ['key' => 'invoice', 'label' => 'رقم الفاتورة'],
            ['key' => 'due', 'label' => 'المبلغ'],
            ['key' => 'collected', 'label' => 'المدفوع'],
            ['key' => 'remaining', 'label' => 'الباقي'],
            ['key' => 'share', 'label' => 'حصة الطبيب'],
        ];
        $pdfData['receiptColumns'] = [
            ['key' => 'date', 'label' => 'التاريخ'],
            ['key' => 'receipt', 'label' => 'رقم الايصال'],
            ['key' => 'patient', 'label' => 'المريض'],
            ['key' => 'amount_paid', 'label' => 'المبلغ'],
            ['key' => 'center_share', 'label' => 'حصة المركز'],
            ['key' => 'doctor', 'label' => 'الطبيب'],
            ['key' => 'doctor_share', 'label' => 'حصة الطبيب'],
        ];
    } else {
        $pdfData['columns'] = [
            ['key' => 'patient', 'label' => 'المريض'],
            ['key' => 'number', 'label' => 'رقم الملف'],
            ['key' => 'date', 'label' => 'تاريخ الإجراء'],
            ['key' => 'service', 'label' => 'الخدمة'],
            ['key' => 'due', 'label' => 'المبلغ'],
            ['key' => 'collected', 'label' => 'المدفوع'],
            ['key' => 'remaining', 'label' => 'الباقي'],
            ['key' => 'share', 'label' => 'حصتك'],
        ];
        $pdfData['receiptColumns'] = [];
    }
    if (!$isAccountant && $includeSalary && $salaryInfo) {
        $pdfData['salary'] = ['system' => $salaryInfo['system_name_ar']];
    }
    $excelFile = generateKashfExcel($pdfData);
    if ($excelFile) {
        sendTelegramDocument($chatId, $excelFile, "{$icon} {$pdfData['title']} — {$employeeLabel}");
        @unlink($excelFile);
    } else {
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
    }
}

// ===== تقارير المواعيد الموحّدة (XLSX) =====

function generateAppointmentsExcel($data) {
    if (!loadSpreadsheet()) return null;

    $ss = new PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $ss->getActiveSheet();
    $sheet->setRightToLeft(true);
    $sheet->setTitle(' المواعيد');

    $statusMap = [
        'SCHEDULED' => 'مجدول', 'CONFIRMED' => 'مؤكد', 'IN_PROGRESS' => 'قيد التنفيذ',
        'COMPLETED' => 'مكتمل', 'CANCELLED' => 'ملغي', 'NO_SHOW' => 'لم يحضر',
    ];
    $typeMap = ['NEW' => 'جديد', 'FOLLOW_UP' => 'متابعة', 'CHECKUP' => 'فحص', 'EMERGENCY' => 'طوارئ'];
    $hdrFill = 'D6E4F0';
    $totFill = 'FCE4D6';

    $row = 1;
    $sheet->setCellValue("A{$row}", ($data['icon'] ?? '') . ' ' . ($data['title'] ?? ' المواعيد'));
    $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(16);
    $row++;
    $sheet->setCellValue("A{$row}", 'الموظف: ' . ($data['employee'] ?? ''));
    $row++;
    $sheet->setCellValue("A{$row}", 'الفترة: ' . ($data['period'] ?? ''));
    $row += 2;

    $cols = ['رقم الموعد', 'التاريخ', 'الوقت', 'المدة', 'المريض', 'الهاتف', 'الطبيب', 'الخدمة', 'القسم', 'الحالة', 'النوع'];
    $c = 0;
    foreach ($cols as $h) {
        $col = chr(ord('A') + $c);
        $sheet->setCellValue("{$col}{$row}", $h);
        $c++;
    }
    $sheet->getStyle("A{$row}:K{$row}")->getFont()->setBold(true);
    $sheet->getStyle("A{$row}:K{$row}")->getFill()->setFillType(PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB($hdrFill);
    $row++;

    foreach (($data['appointments'] ?? []) as $a) {
        $sheet->setCellValue("A{$row}", $a['number'] ?? '');
        $sheet->setCellValue("B{$row}", !empty($a['date']) ? formatDateAr($a['date']) : '');
        $sheet->setCellValue("C{$row}", !empty($a['time']) ? formatTimeAr($a['time']) : '');
        $sheet->setCellValue("D{$row}", ($a['duration'] ?? 30) . ' د');
        $sheet->setCellValue("E{$row}", $a['patient'] ?? '');
        $sheet->setCellValue("F{$row}", $a['phone'] ?? '');
        $sheet->setCellValue("G{$row}", $a['doctor'] ?? '');
        $sheet->setCellValue("H{$row}", $a['service'] ?? '');
        $sheet->setCellValue("I{$row}", $a['department'] ?? '');
        $sheet->setCellValue("J{$row}", $statusMap[$a['status']] ?? ($a['status'] ?? ''));
        $sheet->setCellValue("K{$row}", $typeMap[$a['type']] ?? ($a['type'] ?? ''));
        $row++;
    }

    $total = count($data['appointments'] ?? []);
    $sheet->setCellValue("A{$row}", 'إجمالي المواعيد: ' . $total);
    $sheet->getStyle("A{$row}:K{$row}")->getFont()->setBold(true);
    $sheet->getStyle("A{$row}:K{$row}")->getFill()->setFillType(PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB($totFill);
    $row++;
    $sheet->setCellValue("A{$row}", getClinicDisplayName());
    $sheet->getStyle("A{$row}")->getFont()->setBold(true);

    foreach (range('A', 'K') as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }

    $path = sys_get_temp_dir() . '/appt_' . uniqid('', true) . '.xlsx';
    $writer = new PhpOffice\PhpSpreadsheet\Writer\Xlsx($ss);
    try { $writer->save($path); } catch (Throwable $e) { return null; }
    return $path;
}

function sendAppointmentsPeriod($pdo, $chatId, $user, $dateFrom, $dateTo, $label) {
    $isMedical = in_array($user['employee_type'] ?? '', ['DOCTOR', 'NURSE', 'TECHNICIAN', 'LAB_TECH']);
    $prefix = $isMedical ? 'د.' : '';
    $employeeName = "{$prefix}{$user['first_name']} {$user['last_name']}";

    if ($isMedical) {
        $doctorFilter = "a.doctor_id = ?";
        $params = [$user['id'], $dateFrom, $dateTo];
    } else {
        $doctorFilter = "1=1";
        $params = [$dateFrom, $dateTo];
    }

    $stmt = $pdo->prepare("
        SELECT a.appointment_number, a.appointment_date, a.appointment_time, a.duration,
               a.status, a.appointment_type, a.notes,
               CONCAT(p.first_name, ' ', p.last_name) as patient_name, p.phone as patient_phone,
               CONCAT(e.first_name, ' ', e.last_name) as doctor_name,
               s.service_name_ar, d.department_name
        FROM appointments a
        JOIN patients p ON a.patient_id = p.id AND p.deleted_at IS NULL
        JOIN employees e ON a.doctor_id = e.id
        JOIN departments d ON a.department_id = d.id AND d.deleted_at IS NULL
        LEFT JOIN services s ON a.service_id = s.id
        WHERE a.deleted_at IS NULL
          AND {$doctorFilter}
          AND a.appointment_date BETWEEN ? AND ?
        ORDER BY a.appointment_date, a.appointment_time
    ");
    $stmt->execute($params);
    $appointments = $stmt->fetchAll();

    if (empty($appointments)) {
        $msg = "📅 *{$label}* — المواعيد\n\n";
        $msg .= "👨‍⚕️ {$employeeName}\n";
        $msg .= "📅 الفترة: " . formatDateAr($dateFrom) . " إلى " . formatDateAr($dateTo) . "\n\n";
        $msg .= "✅ لا توجد مواعيد لهذه الفترة.\n\n";
        $msg .= "━━━━━━━━━━━━━━━━\n*مركز بي للتجميل و طب الاسنان* 🏥";
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
        return;
    }

    $data = [
        'icon' => '📅',
        'title' => " المواعيد — {$label}",
        'employee' => $employeeName,
        'period' => formatDateAr($dateFrom) . ' إلى ' . formatDateAr($dateTo),
        'appointments' => [],
    ];

    foreach ($appointments as $a) {
        $data['appointments'][] = [
            'number'     => $a['appointment_number'],
            'date'       => $a['appointment_date'],
            'time'       => $a['appointment_time'],
            'duration'   => $a['duration'] ?? 30,
            'patient'    => $a['patient_name'],
            'phone'      => $a['patient_phone'] ?? '',
            'doctor'     => $a['doctor_name'],
            'service'    => $a['service_name_ar'] ?? '',
            'department' => $a['department_name'] ?? '',
            'status'     => $a['status'],
            'type'       => $a['appointment_type'],
        ];
    }

    $excelFile = generateAppointmentsExcel($data);
    if ($excelFile) {
        sendTelegramDocument($chatId, $excelFile, "📅 {$label} — {$employeeName}");
        @unlink($excelFile);
    } else {
        $fb = "📅 *{$label}* — المواعيد\n\n👨‍⚕️ {$employeeName}\n📅 الفترة: " . formatDateAr($dateFrom) . " إلى " . formatDateAr($dateTo) . "\n\n";
        $i = 1;
        foreach (($data['appointments'] ?? []) as $a) {
            $fb .= "{$i}. " . formatDateAr($a['date']) . " " . formatTimeAr($a['time']) . " — {$a['patient']} ({$a['doctor']})\n";
            $i++;
        }
        $fb .= "\n━━━━━━━━━━━━━━━━\n*مركز بي للتجميل و طب الاسنان* 🏥";
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $fb, 'parse_mode' => 'Markdown']);
    }
}

// ===== التقرير المالي / الإيرادات للمحاسب (نموذج موحّد: 3 أقسام) =====

// ترتيب العملات حسب الأولوية: دولار، تركي، سوري، ثم الباقي
function mmcOrderCurrencies($codes) {
    $priority = ['USD', 'TRY', 'SYP'];
    $codes = array_values(array_unique($codes));
    usort($codes, function ($a, $b) use ($priority) {
        $ia = array_search($a, $priority, true);
        $ib = array_search($b, $priority, true);
        if ($ia === false && $ib === false) return strcmp($a, $b);
        if ($ia === false) return 1;
        if ($ib === false) return -1;
        return $ia - $ib;
    });
    return $codes;
}

// رقم عمود إكسل من فهرس صفري
function mmcColLetter($idx) {
    $s = '';
    $idx++;
    while ($idx > 0) {
        $r = ($idx - 1) % 26;
        $s = chr(65 + $r) . $s;
        $idx = intval(($idx - 1) / 26);
    }
    return $s;
}

// ترجمة طريقة الدفع إلى العربية (للترتيب والعرض)
function mmcPaymentMethodAr($m) {
    return match ($m) {
        'CASH' => 'نقدي',
        'CREDIT_CARD' => 'بطاقة ائتمان',
        'BANK_TRANSFER' => 'حوالة بنكية',
        'CHECK' => 'شيك',
        'MOBILE_WALLET' => 'محفظة إلكترونية',
        'INSTALLMENT' => 'تقسيط',
        default => ($m ?: '—'),
    };
}

// مولّد Excel موحّد للتقارير ثلاثية الأقسام (مالي / مصروفات)
function mmcGenerateReportExcel($opts) {
    if (!loadSpreadsheet()) return null;
    $ss = new PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $ss->getActiveSheet();
    $sheet->setRightToLeft(true);
    $sheet->setTitle($opts['sheet'] ?? 'تقرير');
    $money = function ($v) { return is_numeric($v) ? (float)$v : 0; };
    $red = 'FFFF0000';
    $row = 1;

    // العنوان
    $sheet->setCellValue("A{$row}", ($opts['icon'] ?? '📊') . ' ' . ($opts['title'] ?? 'تقرير'));
    $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(16);
    $row++;
    $sheet->setCellValue("A{$row}", 'الفترة: ' . ($opts['period'] ?? ''));
    $row += 2;

    // القسم الأول: ملخص حسب القسم/التصنيف
    $sheet->setCellValue("A{$row}", 'أولاً: ' . ($opts['sectionA']['title'] ?? 'الملخص'));
    $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(13);
    $row++;
    $aHead = $opts['sectionA']['header'] ?? ['البند', 'الإجمالي بالعملة الافتراضية (USD)'];
    foreach ($aHead as $i => $h) { $sheet->setCellValue(mmcColLetter($i) . "{$row}", $h); }
    $sheet->getStyle("A{$row}:" . mmcColLetter(count($aHead) - 1) . "{$row}")->getFont()->setBold(true);
    $row++;
    foreach (($opts['sectionA']['rows'] ?? []) as $r) {
        $sheet->setCellValue("A{$row}", $r['name']);
        $sheet->setCellValue("B{$row}", $money($r['usd']));
        $row++;
    }
    if (!empty($opts['sectionA']['rows'])) {
        $sheet->setCellValue("A{$row}", 'الإجمالي');
        $sheet->setCellValue("B{$row}", $money($opts['sectionA']['totalUsd'] ?? 0));
        $sheet->getStyle("A{$row}:B{$row}")->getFont()->setBold(true);
        $row++;
    }
    $row++;

    // القسم الثاني: جدول الإيصالات المبسّط
    $sheet->setCellValue("A{$row}", 'ثانيًا: ' . ($opts['sectionB']['title'] ?? 'جدول الإيصالات'));
    $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(13);
    $row++;
    $bHead = $opts['sectionB']['header'];
    foreach ($bHead as $i => $h) { $sheet->setCellValue(mmcColLetter($i) . "{$row}", $h); }
    $lastB = mmcColLetter(count($bHead) - 1);
    $sheet->getStyle("A{$row}:{$lastB}{$row}")->getFont()->setBold(true);
    $row++;
    foreach (($opts['sectionB']['rows'] ?? []) as $r) {
        foreach ($r as $i => $v) { $sheet->setCellValue(mmcColLetter($i) . "{$row}", $v); }
        $row++;
    }
    if (!empty($opts['sectionB']['footer'])) {
        foreach ($opts['sectionB']['footer'] as $i => $v) { $sheet->setCellValue(mmcColLetter($i) . "{$row}", $v); }
        $sheet->getStyle("A{$row}:{$lastB}{$row}")->getFont()->setBold(true);
        $row++;
    }
    $row++;

    // القسم الثالث: التحليل حسب العملة
    $sheet->setCellValue("A{$row}", 'ثالثًا: ' . ($opts['sectionC']['title'] ?? 'التحليل حسب العملة'));
    $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(13);
    $row++;
    $curCols = $opts['sectionC']['curCols'];
    $curNames = $opts['sectionC']['curNames'];
    $showExec = !empty($opts['sectionC']['showExecutor']);
    $cHead = ['التاريخ', 'رقم الإيصال/المرجع', 'طريقة الدفع'];
    if ($showExec) { $cHead[] = 'اسم منفذ الإجراء'; }
    foreach ($curCols as $cc) { $cHead[] = ($curNames[$cc] ?? $cc); }
    $cHead[] = 'المدفوع';
    $cHead[] = 'المعادل (USD)';
    foreach ($cHead as $i => $h) { $sheet->setCellValue(mmcColLetter($i) . "{$row}", $h); }
    $lastC = mmcColLetter(count($cHead) - 1);
    $sheet->getStyle("A{$row}:{$lastC}{$row}")->getFont()->setBold(true);
    $row++;
    foreach (($opts['sectionC']['rows'] ?? []) as $r) {
        $ci = 0;
        $sheet->setCellValue(mmcColLetter($ci++) . "{$row}", $r['date']);
        $sheet->setCellValue(mmcColLetter($ci++) . "{$row}", $r['ref']);
        $sheet->setCellValue(mmcColLetter($ci++) . "{$row}", $r['pm'] ?? '—');
        if ($showExec) { $sheet->setCellValue(mmcColLetter($ci++) . "{$row}", $r['executor'] ?? '—'); }
        foreach ($curCols as $cc) {
            $sheet->setCellValue(mmcColLetter($ci++) . "{$row}", $money($r['curvals'][$cc] ?? 0));
        }
        $sheet->setCellValue(mmcColLetter($ci++) . "{$row}", $money($r['paid']));
        $sheet->setCellValue(mmcColLetter($ci++) . "{$row}", $money($r['usd']));
        if (!empty($r['exchange'])) {
            $sheet->getStyle("A{$row}:{$lastC}{$row}")->getFont()->getColor()->setARGB($red);
        }
        $row++;
    }
    // مجاميع القسم الثالث
    $ci = 0;
    $sheet->setCellValue(mmcColLetter($ci++) . "{$row}", 'إجمالي حسب العملة');
    $ci++; // عمود رقم الإيصال/المرجع
    $ci++; // عمود طريقة الدفع
    if ($showExec) { $ci++; } // عمود منفذ الإجراء
    foreach ($curCols as $cc) {
        $sheet->setCellValue(mmcColLetter($ci++) . "{$row}", $money($opts['sectionC']['totalsCur'][$cc] ?? 0));
    }
    $sheet->setCellValue(mmcColLetter($ci++) . "{$row}", $money($opts['sectionC']['totalPaid'] ?? 0));
    $sheet->setCellValue(mmcColLetter($ci++) . "{$row}", $money($opts['sectionC']['grandUsd'] ?? 0));
    $sheet->getStyle("A{$row}:{$lastC}{$row}")->getFont()->setBold(true);
    // القسم الرابع: حصة الطبيب/منفذ الإجراء لكل سند قبض
    $maxLast = $lastC;
    if (!empty($opts['sectionD'])) {
        $row++;
        $sheet->setCellValue("A{$row}", 'رابعًا: ' . ($opts['sectionD']['title'] ?? 'حصة الطبيب/منفذ الإجراء'));
        $sheet->getStyle("A{$row}")->getFont()->setBold(true)->setSize(13);
        $row++;
        $dHead = $opts['sectionD']['header'];
        foreach ($dHead as $i => $h) { $sheet->setCellValue(mmcColLetter($i) . "{$row}", $h); }
        $lastD = mmcColLetter(count($dHead) - 1);
        $sheet->getStyle("A{$row}:{$lastD}{$row}")->getFont()->setBold(true);
        $maxLast = $lastD;
        $row++;
        foreach (($opts['sectionD']['rows'] ?? []) as $r) {
            foreach ($r as $i => $v) { $sheet->setCellValue(mmcColLetter($i) . "{$row}", $v); }
            $row++;
        }
        if (!empty($opts['sectionD']['footer'])) {
            foreach ($opts['sectionD']['footer'] as $i => $v) { $sheet->setCellValue(mmcColLetter($i) . "{$row}", $v); }
            $sheet->getStyle("A{$row}:{$lastD}{$row}")->getFont()->setBold(true);
            $row++;
        }
    }

    $row++;
    $sheet->setCellValue("A{$row}", getClinicDisplayName());
    $sheet->getStyle("A{$row}")->getFont()->setBold(true);

    foreach (range('A', $maxLast) as $col) { $sheet->getColumnDimension($col)->setAutoSize(true); }

    $path = sys_get_temp_dir() . '/' . ($opts['tmp'] ?? 'rep_') . uniqid('', true) . '.xlsx';
    $writer = new PhpOffice\PhpSpreadsheet\Writer\Xlsx($ss);
    try { $writer->save($path); } catch (Throwable $e) { return null; }
    return $path;
}

function sendFinancialReport($pdo, $chatId, $dateFrom, $dateTo, $periodLabel, $title = 'التقرير المالي') {
    $stmtCur = $pdo->prepare("SELECT currency_code, currency_name_ar FROM currencies WHERE is_active = 1");
    $stmtCur->execute();
    $curNames = [];
    foreach ($stmtCur->fetchAll() as $c) { $curNames[$c['currency_code']] = $c['currency_name_ar']; }

    $stmt = $pdo->prepare("
        SELECT r.receipt_number, r.receivables_date, r.amount_paid, r.paid_currency, r.amount_in_usd, r.transaction_type,
               r.payment_method, r.deleted_at,
                i.invoice_number, i.total_amount,
               pv.department_id, d.department_name,
               e.first_name AS exec_first, e.last_name AS exec_last,
               CONCAT(p.first_name, ' ', p.last_name) AS patient_name
        FROM receivables r
        LEFT JOIN invoices i ON i.id = r.invoice_id
        LEFT JOIN patient_visits pv ON pv.id = i.visit_id
        LEFT JOIN departments d ON d.id = pv.department_id
        LEFT JOIN employees e ON e.id = pv.doctor_id
        LEFT JOIN patients p ON p.id = r.patient_id
        WHERE r.status = 'COMPLETED'
          AND r.transaction_type IN ('PAYMENT', 'ADVANCE', 'EXCHANGE_OUT', 'REFUND')
          AND r.id NOT IN (SELECT receivable_id FROM patient_credit_consumptions WHERE receivable_id IS NOT NULL)
          AND DATE(r.receivables_date) BETWEEN ? AND ?
        ORDER BY r.payment_method, r.receivables_date, r.receipt_number
    ");
    $stmt->execute([$dateFrom, $dateTo]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($rows)) {
        $msg = "📊 *{$title} — {$periodLabel}*\n\n📅 الفترة: " . formatDateAr($dateFrom) . ' إلى ' . formatDateAr($dateTo) . "\n\n✅ لا توجد حركات لهذه الفترة.\n\n━━━━━━━━━━━━━━━━\n*مركز بي للتجميل و طب الاسنان* 🏥";
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
        return;
    }

    $deptSummary = [];
    $receipts = [];
    $breakdown = [];
    $totalsCur = [];
    $grandUsd = 0;
    $presentCur = [];

    foreach ($rows as $r) {
        $isEx = in_array($r['transaction_type'], ['EXCHANGE_OUT', 'REFUND']);
        $cancelled = !empty($r['deleted_at']);
        if ($cancelled) { $isEx = false; }
        $sign = $isEx ? -1 : 1;
        $usd = $cancelled ? 0 : (float)$r['amount_in_usd'] * $sign;
        $native = $cancelled ? 0 : (float)$r['amount_paid'] * $sign;
        $cc = $r['paid_currency'];
        $presentCur[$cc] = true;
        $deptName = $r['department_name'] ?: 'عام';
        $execName = trim(($r['exec_first'] ?? '') . ' ' . ($r['exec_last'] ?? ''));
        if ($execName === '') $execName = '—';
        $pmLabel = mmcPaymentMethodAr($r['payment_method']);

        if (!isset($deptSummary[$deptName])) $deptSummary[$deptName] = 0;
        $deptSummary[$deptName] += $usd;

        $dateStr = substr($r['receivables_date'], 0, 10);

        if (!$isEx) {
            $receipts[] = [
                $dateStr,
                ($cancelled ? '🔴 ' : '') . $r['receipt_number'],
                $pmLabel,
                $r['patient_name'] ?: '—',
                (float)$r['total_amount'],
                number_format($native, 2) . ' ' . $cc,
            ];
        }

        $curvals = [$cc => $native];
        if (!isset($totalsCur[$cc])) $totalsCur[$cc] = 0;
        $totalsCur[$cc] += $native;
        $grandUsd += $usd;
        $breakdown[] = [
            'date' => $dateStr,
            'ref' => $r['receipt_number'],
            'pm' => $pmLabel,
            'executor' => $execName,
            'curvals' => $curvals,
            'paid' => $native,
            'usd' => $usd,
            'exchange' => $isEx,
        ];
    }

    // ===== القسم الرابع: حصة الطبيب/منفذ الإجراء لكل سند قبض (حسب نوع العمولة) =====
    $stmtD = $pdo->prepare("
        SELECT r.receipt_number, r.receivables_date, r.amount_in_usd, r.payment_method,
               i.total_amount,
               ii.total_price,
               s.department_id AS proc_dept_id, d.department_name AS proc_dept_name,
               pv.doctor_id AS executor_id,
               CONCAT(em.first_name, ' ', em.last_name) AS executor_name,
               ed.commission_rate, ed.commission_type
        FROM receivables r
        JOIN invoices i ON i.id = r.invoice_id AND i.deleted_at IS NULL
        JOIN patient_visits pv ON pv.id = i.visit_id AND pv.deleted_at IS NULL
        JOIN invoice_items ii ON ii.invoice_id = i.id AND ii.deleted_at IS NULL
        JOIN services s ON s.id = ii.service_id AND s.deleted_at IS NULL
        JOIN departments d ON d.id = s.department_id AND d.deleted_at IS NULL
        LEFT JOIN employees em ON em.id = pv.doctor_id
        LEFT JOIN employee_departments ed ON ed.employee_id = pv.doctor_id AND ed.department_id = s.department_id AND ed.is_active = 1
        WHERE r.status = 'COMPLETED'
          AND r.transaction_type = 'PAYMENT'
          AND DATE(r.receivables_date) BETWEEN ? AND ?
        ORDER BY r.payment_method, r.receivables_date, r.receipt_number, d.department_name, ii.id
    ");
    $stmtD->execute([$dateFrom, $dateTo]);
    $dRows = $stmtD->fetchAll(PDO::FETCH_ASSOC);

    $dAgg = [];
    foreach ($dRows as $dr) {
        $receipt = $dr['receipt_number'];
        $deptId = (int)$dr['proc_dept_id'];
        $key = $receipt . '|' . $deptId;
        $totalAmt = (float)$dr['total_amount'];
        $ratio = $totalAmt > 0 ? ((float)$dr['total_price'] / $totalAmt) : 0;
        $collected = (float)$dr['amount_in_usd'] * $ratio;
        $due = (float)$dr['total_price'];
        if ($collected > $due) $collected = $due;
        $rate = (float)$dr['commission_rate'];
        $type = $dr['commission_type'] ?: 'COLLECTED';

        switch ($type) {
            case 'REVENUE':   $base = $due; break;
            case 'PROCEDURE': $base = $due; break;
            case 'COLLECTED': $base = $collected; break;
            case 'PROFIT':    $base = $collected * 0.7; break;
            default:          $base = $collected;
        }
        $share = $rate > 0 ? round($base * $rate / 100, 2) : 0;

        if (!isset($dAgg[$key])) {
            $dAgg[$key] = [
                'date' => substr($dr['receivables_date'], 0, 10),
                'receipt' => $receipt,
                'pm' => mmcPaymentMethodAr($dr['payment_method']),
                'dept' => $dr['proc_dept_name'] ?: 'عام',
                'executor' => trim($dr['executor_name'] ?? '') ?: '—',
                'type' => $type,
                'base' => 0,
                'rate' => $rate,
                'share' => 0,
            ];
        }
        $dAgg[$key]['base'] += $base;
        $dAgg[$key]['share'] += $share;
    }

    $dTypeLabel = function ($t) {
        return match ($t) {
            'REVENUE' => 'قيمة الفاتورة',
            'PROCEDURE' => 'قيمة الفاتورة',
            'COLLECTED' => 'المحصل',
            'PROFIT' => 'الربح (70% من المحصل)',
            default => $t,
        };
    };

    $dSectionRows = [];
    $dTotalShare = 0;
    foreach ($dAgg as $rowD) {
        $dSectionRows[] = [
            $rowD['date'],
            $rowD['receipt'],
            $rowD['pm'],
            $rowD['dept'],
            $rowD['executor'],
            $dTypeLabel($rowD['type']),
            number_format($rowD['base'], 2),
            ($rowD['rate'] > 0 ? number_format($rowD['rate'], 2) . '%' : '—'),
            number_format($rowD['share'], 2) . ' USD',
        ];
        $dTotalShare += $rowD['share'];
    }

    $curCols = mmcOrderCurrencies(array_keys($presentCur));

    $aRows = []; $aTotal = 0;
    foreach ($deptSummary as $name => $usd) { $aRows[] = ['name' => $name, 'usd' => $usd]; $aTotal += $usd; }

    $invTotal = 0; $usdBTotal = 0;
    foreach ($rows as $r) {
        if ($r['transaction_type'] !== 'EXCHANGE_OUT') {
            $invTotal += (float)$r['total_amount'];
            $usdBTotal += (float)$r['amount_in_usd'];
        }
    }
    $bFooter = ['الإجمالي', '', '', '', number_format($invTotal, 2), number_format($usdBTotal, 2) . ' USD'];

    $opts = [
        'icon' => '📊',
        'title' => "{$title} — {$periodLabel}",
        'period' => formatDateAr($dateFrom) . ' إلى ' . formatDateAr($dateTo),
        'sheet' => 'التقرير المالي',
        'tmp' => 'fin_',
        'sectionA' => [
            'title' => 'ملخص الإيرادات حسب الأقسام',
            'header' => ['القسم', 'الإيراد بالعملة الافتراضية (USD)'],
            'rows' => $aRows,
            'totalUsd' => $aTotal,
        ],
        'sectionB' => [
            'title' => 'جدول الإيصالات (سندات القبض)',
            'header' => ['التاريخ', 'رقم الإيصال', 'طريقة الدفع', 'اسم المريض', 'قيمة الفاتورة', 'المدفوع حسب العملة'],
            'rows' => $receipts,
            'footer' => $bFooter,
        ],
        'sectionC' => [
            'title' => 'التحليل حسب العملة',
            'curCols' => $curCols,
            'curNames' => $curNames,
            'showExecutor' => true,
            'rows' => $breakdown,
            'totalsCur' => $totalsCur,
            'totalPaid' => '',
            'grandUsd' => $grandUsd,
        ],
        'sectionD' => [
            'title' => 'حصة الطبيب/منفذ الإجراء لكل سند قبض',
            'header' => ['التاريخ', 'رقم الإيصال', 'طريقة الدفع', 'القسم', 'المنفذ', 'نوع العمولة', 'الأساس', 'النسبة', 'الحصة (USD)'],
            'rows' => $dSectionRows,
            'footer' => ['الإجمالي', '', '', '', '', '', '', '', number_format($dTotalShare, 2) . ' USD'],
        ],
    ];

    $excelFile = mmcGenerateReportExcel($opts);
    if ($excelFile) {
        sendTelegramDocument($chatId, $excelFile, "📊 {$title} — {$periodLabel}");
        @unlink($excelFile);
    } else {
        $fb = "📊 *{$title} — {$periodLabel}*\n\n📅 الفترة: " . formatDateAr($dateFrom) . ' إلى ' . formatDateAr($dateTo) . "\n\n";
        $fb .= "أولاً: ملخص الأقسام (USD)\n";
        foreach ($aRows as $ar) { $fb .= "• {$ar['name']}: " . number_format($ar['usd'], 2) . "\n"; }
        $fb .= "الإجمالي: " . number_format($aTotal, 2) . " USD\n\n";
        $fb .= "ثالثًا: التحليل حسب العملة\n";
        foreach ($curCols as $cc) { $fb .= "• {$curNames[$cc]}: " . number_format($totalsCur[$cc] ?? 0, 2) . " {$cc}\n"; }
        $fb .= "المجموع الكلي: " . number_format($grandUsd, 2) . " USD\n";
        $fb .= "\nرابعًا: إجمالي حصة الطبيب/المنفذ: " . number_format($dTotalShare, 2) . " USD\n";
        $fb .= "\n━━━━━━━━━━━━━━\n*مركز بي للتجميل و طب الاسنان* 🏥";
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $fb, 'parse_mode' => 'Markdown']);
    }
}

function sendRevenueReport($pdo, $chatId, $dateFrom, $dateTo, $periodLabel) {
    sendFinancialReport($pdo, $chatId, $dateFrom, $dateTo, $periodLabel, 'التقرير المالي');
}

function sendReceiptsReport($pdo, $chatId, $dateFrom, $dateTo, $label) {
    sendFinancialReport($pdo, $chatId, $dateFrom, $dateTo, $label, 'الإيرادات');
}

// ===== تقرير المصروفات (سندات الصرف) للمحاسب =====

function sendExpensesReport($pdo, $chatId, $dateFrom, $dateTo, $label) {
    $stmtCur = $pdo->prepare("SELECT currency_code, currency_name_ar FROM currencies WHERE is_active = 1");
    $stmtCur->execute();
    $curNames = [];
    foreach ($stmtCur->fetchAll() as $c) { $curNames[$c['currency_code']] = $c['currency_name_ar']; }

    $stmt = $pdo->prepare("
        SELECT e.expense_number, e.reference_number, e.expense_date, e.amount, e.currency, e.description, e.description_ar,
               e.amount_in_base_currency, c.category_name_ar
        FROM operating_expenses e
        LEFT JOIN expense_categories c ON c.id = e.expense_category_id AND c.deleted_at IS NULL
        WHERE e.deleted_at IS NULL AND e.approval_status = 'APPROVED'
          AND e.expense_date BETWEEN ? AND ?
        ORDER BY e.expense_date, e.expense_number
    ");
    $stmt->execute([$dateFrom, $dateTo]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($rows)) {
        $msg = "🧾 *المصروفات — {$label}*\n\n📅 الفترة: " . formatDateAr($dateFrom) . ' إلى ' . formatDateAr($dateTo) . "\n\n✅ لا توجد مصروفات لهذه الفترة.\n\n━━━━━━━━━━━━━━\n*مركز بي للتجميل و طب الاسنان* 🏥";
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $msg, 'parse_mode' => 'Markdown']);
        return;
    }

    // توحيد التقارير: استخدام المعادل المخزَّن بدل إعادة التحويل

    $catSummary = [];
    $receipts = [];
    $breakdown = [];
    $totalsCur = [];
    $grandUsd = 0;
    $presentCur = [];

    foreach ($rows as $r) {
        $cc = $r['currency'] ?: 'USD';
        $amount = (float)$r['amount'];
        $usd = (float)$r['amount_in_base_currency'];

        $presentCur[$cc] = true;
        $catName = $r['category_name_ar'] ?: 'أخرى';
        if (!isset($catSummary[$catName])) $catSummary[$catName] = 0;
        $catSummary[$catName] += $usd;

        $ref = $r['reference_number'] ?: $r['expense_number'];
        $dateStr = $r['expense_date'];

        $receipts[] = [
            $dateStr,
            $ref,
            $catName,
            $amount,
            number_format($amount, 2) . ' ' . $cc,
        ];

        $curvals = [$cc => $amount];
        if (!isset($totalsCur[$cc])) $totalsCur[$cc] = 0;
        $totalsCur[$cc] += $amount;
        $grandUsd += $usd;
        $breakdown[] = [
            'date' => $dateStr,
            'ref' => $ref,
            'curvals' => $curvals,
            'paid' => $amount,
            'usd' => $usd,
            'exchange' => false,
        ];
    }

    $curCols = mmcOrderCurrencies(array_keys($presentCur));
    $aRows = []; $aTotal = 0;
    foreach ($catSummary as $name => $usd) { $aRows[] = ['name' => $name, 'usd' => $usd]; $aTotal += $usd; }

    $amtTotal = 0;
    foreach ($rows as $r) { $amtTotal += (float)$r['amount']; }
    $bFooter = ['الإجمالي', '', '', number_format($amtTotal, 2), number_format($grandUsd, 2) . ' USD'];

    $opts = [
        'icon' => '🧾',
        'title' => "المصروفات — {$label}",
        'period' => formatDateAr($dateFrom) . ' إلى ' . formatDateAr($dateTo),
        'sheet' => 'المصروفات',
        'tmp' => 'exp_',
        'sectionA' => [
            'title' => 'ملخص المصروفات حسب التصنيف',
            'header' => ['التصنيف', 'الإجمالي بالعملة الافتراضية (USD)'],
            'rows' => $aRows,
            'totalUsd' => $aTotal,
        ],
        'sectionB' => [
            'title' => 'جدول المصروفات',
            'header' => ['التاريخ', 'رقم المرجع', 'التصنيف', 'قيمة المصروف', 'المدفوع حسب العملة'],
            'rows' => $receipts,
            'footer' => $bFooter,
        ],
        'sectionC' => [
            'title' => 'التحليل حسب العملة',
            'curCols' => $curCols,
            'curNames' => $curNames,
            'rows' => $breakdown,
            'totalsCur' => $totalsCur,
            'totalPaid' => '',
            'grandUsd' => $grandUsd,
        ],
    ];

    $excelFile = mmcGenerateReportExcel($opts);
    if ($excelFile) {
        sendTelegramDocument($chatId, $excelFile, "🧾 المصروفات — {$label}");
        @unlink($excelFile);
    } else {
        $fb = "🧾 *المصروفات — {$label}*\n\n📅 الفترة: " . formatDateAr($dateFrom) . ' إلى ' . formatDateAr($dateTo) . "\n\n";
        $fb .= "أولاً: ملخص التصنيفات (USD)\n";
        foreach ($aRows as $ar) { $fb .= "• {$ar['name']}: " . number_format($ar['usd'], 2) . "\n"; }
        $fb .= "الإجمالي: " . number_format($aTotal, 2) . " USD\n\n";
        $fb .= "ثالثًا: التحليل حسب العملة\n";
        foreach ($curCols as $cc) { $fb .= "• {$curNames[$cc]}: " . number_format($totalsCur[$cc] ?? 0, 2) . " {$cc}\n"; }
        $fb .= "المجموع الكلي: " . number_format($grandUsd, 2) . " USD\n";
        $fb .= "\n━━━━━━━━━━━━━━\n*مركز بي للتجميل و طب الاسنان* 🏥";
        sendTelegram('sendMessage', ['chat_id' => $chatId, 'text' => $fb, 'parse_mode' => 'Markdown']);
    }
}



// ===== نهاية تقارير المواعيد =====

/**
 * إرسال رسالة في المحادثة الداخلية للأطباء عند رفع مريض ملفاً
 */
function notifyDoctorsAboutFile($pdo, $patientId, $patientName, $fileUrl, $fileName) {
    // جلب الأطباء الذين لديهم مواعيد مع هذا المريض
    $stmt = $pdo->prepare("
        SELECT DISTINCT e.id as employee_id
        FROM appointments a
        JOIN employees e ON a.doctor_id = e.id
        WHERE a.patient_id = ? AND a.deleted_at IS NULL
    ");
    $stmt->execute([$patientId]);
    $doctors = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($doctors)) return;

    // جلب user_id لكل طبيب
    foreach ($doctors as $doc) {
        $userStmt = $pdo->prepare("SELECT id FROM users WHERE employee_id = ? AND is_active = 1 AND deleted_at IS NULL");
        $userStmt->execute([$doc['employee_id']]);
        $userIds = $userStmt->fetchAll(PDO::FETCH_COLUMN);
        if (empty($userIds)) continue;

        $senderUserId = 1; // مستخدم النظام الافتراضي
        foreach ($userIds as $doctorUserId) {
            // البحث عن محادثة مباشرة موجودة
            $convStmt = $pdo->prepare("
                SELECT c.id FROM conversations c
                INNER JOIN conversation_participants cp1 ON c.id = cp1.conversation_id AND cp1.user_id = ? AND cp1.left_at IS NULL
                INNER JOIN conversation_participants cp2 ON c.id = cp2.conversation_id AND cp2.user_id = ? AND cp2.left_at IS NULL
                WHERE c.type = 'direct' AND c.status = 'active'
                ORDER BY c.id DESC LIMIT 1
            ");
            $convStmt->execute([$senderUserId, $doctorUserId]);
            $conv = $convStmt->fetch(PDO::FETCH_ASSOC);

            if ($conv) {
                $convId = $conv['id'];
            } else {
                $stmt2 = $pdo->prepare("INSERT INTO conversations (type, created_by) VALUES ('direct', ?)");
                $stmt2->execute([$senderUserId]);
                $convId = $pdo->lastInsertId();
                $stmt2 = $pdo->prepare("INSERT INTO conversation_participants (conversation_id, user_id) VALUES (?, ?)");
                $stmt2->execute([$convId, $senderUserId]);
                $stmt2->execute([$convId, $doctorUserId]);
            }

            $msg = "ملف جديد من مريض\n";
            $msg .= "المريض: {$patientName}\n";
            $msg .= "المحتوى: {$fileName}\n\n";
            $msg .= "رابط الملف: {$fileUrl}";

            $stmt3 = $pdo->prepare("INSERT INTO messages (conversation_id, sender_id, type, content, status, created_at) VALUES (?, ?, 'text', ?, 'sent', NOW())");
            $stmt3->execute([$convId, $senderUserId, $msg]);

            $pdo->prepare("UPDATE conversations SET updated_at = NOW() WHERE id = ?")->execute([$convId]);
        }
    }
}
