<?php
/**
 * صفحة طباعة الإيصال - ClinicFlow System
 * الإصدار: 1.2.0
 * الميزة: دعم مزدوج لطابعات الكاشير الحرارية (80mm) والطابعات العادية (A4)
 */
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

checkPermission('Receivables', 'allow_print');

$receipt_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$layout     = isset($_GET['layout']) && $_GET['layout'] === 'a4' ? 'a4' : 'thermal';

if ($receipt_id <= 0) {
    showMessage('danger', 'معرف الإيصال غير صحيح.', 'receivables.php');
    exit;
}

// ==================== جلب بيانات الإيصال ====================
$receipt = null;
$receipts = [];
$SELECT_COLS = "
    r.*, 
    i.invoice_number, i.total_amount, i.remaining_amount as invoice_remaining, i.currency as invoice_currency,
    p.first_name, p.father_name, p.last_name, p.patient_number, p.phone, p.mobile,
    pm.method_name_ar, pm.method_code, pm.method_icon, pm.method_color,
    u.full_name as created_by_name
    FROM receivables r
    LEFT JOIN invoices i ON r.invoice_id = i.id
    LEFT JOIN patients p ON r.patient_id = p.id
    LEFT JOIN payment_methods pm ON r.method_id = pm.id
    LEFT JOIN users u ON r.created_by = u.id";
try {
    $stmt = $pdo->prepare("SELECT {$SELECT_COLS} WHERE r.id = ?");
    $stmt->execute([$receipt_id]);
    $receipt = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$receipt) {
        showMessage('danger', 'الإيصال غير موجود أو تم حذفه.', 'receivables.php');
        exit;
    }
    
    // جلب جميع سندات نفس الحركة (نفس عملية التوزيع)
    if (!empty($receipt['batch_id'])) {
        $gstmt = $pdo->prepare("SELECT {$SELECT_COLS} WHERE r.batch_id = ? AND r.deleted_at IS NULL ORDER BY r.transaction_type = 'PAYMENT' DESC, r.id ASC");
        $gstmt->execute([$receipt['batch_id']]);
        $receipts = $gstmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        // سندات قديمة بلا batch_id: نجمع بنفس المريض والمُنشئ خلال نافذة زمنية قصيرة
        $gstmt = $pdo->prepare("SELECT {$SELECT_COLS}
            WHERE r.batch_id IS NULL AND r.deleted_at IS NULL
              AND r.patient_id = ?
              AND r.created_by <=> ?
              AND ABS(TIMESTAMPDIFF(SECOND, r.created_at, ?)) <= 5
            ORDER BY r.transaction_type = 'PAYMENT' DESC, r.id ASC");
        $gstmt->execute([$receipt['patient_id'], $receipt['created_by'], $receipt['created_at']]);
        $receipts = $gstmt->fetchAll(PDO::FETCH_ASSOC);
    }
    
    if (empty($receipts)) {
        $receipts = [$receipt];
    }
} catch (PDOException $e) {
    error_log("Print Error: " . $e->getMessage());
    showMessage('danger', 'حدث خطأ في جلب بيانات الإيصال.', 'receivables.php');
    exit;
}

// ==================== تسجيل أول طباعة للسند (يمنع التعديل لاحقاً) ====================
try {
    foreach ($receipts as $pr) {
        if (!empty($pr['printed_at'])) continue;
        $pid = (int)$pr['id'];
        $pstmt = $pdo->prepare("UPDATE receivables SET printed_at = NOW(), printed_by = ? WHERE id = ? AND printed_at IS NULL");
        $pstmt->execute([$_SESSION['user_id'] ?? null, $pid]);
        if ($pstmt->rowCount() > 0) {
            logAudit($pdo, 'PRINT', 'receivables', $pid, null, [
                'receipt_number' => $pr['receipt_number'],
                'printed_by' => $_SESSION['user_id'] ?? null,
            ]);
        }
    }
} catch (Throwable $e) {
    error_log('Mark receipt printed: ' . $e->getMessage());
}

$clinic_info  = getClinicInfo($pdo);
$batch_count  = count($receipts);
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title>طباعة الإيصال | <?php echo htmlspecialchars($clinic_info['name_ar'] ?? 'ClinicFlow'); ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700;800&display=swap" rel="stylesheet">
    <style>
        /* ==================== الأساسيات ==================== */
        :root {
            --text-primary: #000000;
            --text-secondary: #000000;
            --accent-color: #000000;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            color: #000000;
            font-weight: 700;
            line-height: 1.5;
            -webkit-font-smoothing: antialiased;
        }

        /* ==================== الحاوية الرئيسية ==================== */
        .print-wrapper {
            background: #ffffff;
            margin: 20px auto;
            padding: 20px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.08);
        }

        /* ==================== تخطيط A4 ==================== */
        body.layout-a4 .print-wrapper {
            max-width: 210mm;
            min-height: 297mm;
            padding: 25mm 20mm;
        }
        body.layout-a4 .clinic-name { font-size: 1.8rem; }
        body.layout-a4 .receipt-title { font-size: 1.4rem; margin: 10px 0; }
        body.layout-a4 .info-row { padding: 12px 0; font-size: 0.95rem; }
        body.layout-a4 .amount-val { font-size: 1.3rem; }

        /* ==================== تخطيط الكاشير (Thermal 80mm) ==================== */
        body.layout-thermal .print-wrapper {
            max-width: 80mm;
            margin: 0;
            padding: 4mm 5mm;
            box-shadow: none;
        }
        body.layout-thermal .clinic-name { font-size: 1.2rem; }
        body.layout-thermal .receipt-title { font-size: 1rem; margin: 6px 0; }
        body.layout-thermal .info-row { padding: 5px 0; font-size: 0.85rem; }
        body.layout-thermal .amount-val { font-size: 1.05rem; }
        body.layout-thermal .divider { margin: 10px 0; }

        /* ==================== العناصر المشتركة ==================== */
        .receipt-header { text-align: center; border-bottom: 2px dashed var(--border-color); padding-bottom: 12px; margin-bottom: 12px; }
        .clinic-name { font-weight: 800; letter-spacing: -0.5px; }
        .clinic-address { font-size: 0.8em; color: #000000; font-weight: 700; margin-top: 4px; }
        .receipt-title { font-weight: 700; text-transform: uppercase; }
        .receipt-meta { font-family: monospace; color: #000000; font-weight: 700; font-size: 0.85em; margin-top: 4px; }

        .info-section { margin-bottom: 14px; }
        .info-row { display: flex; justify-content: space-between; align-items: baseline; border-bottom: 1px dotted var(--border-color); }
        .info-label { color: #000000; font-weight: 700; }
        .info-value { color: #000000; font-weight: 600; text-align: left; }
        .amount-val { color: #000000; font-weight: 800; }

        .divider { border-top: 2px dashed var(--border-color); margin: 14px 0; }
        .notes { font-size: 0.85em; color: #000000; font-weight: 700; background: #f9fafb; padding: 8px; border-radius: 4px; margin-top: 8px; border: 1px solid var(--border-color); }
        
        .receipt-footer { text-align: center; padding-top: 14px; border-top: 2px dashed var(--border-color); margin-top: 14px; }
        .thank-msg { font-weight: 700; font-size: 0.95em; margin-bottom: 4px; }
        .system-info { font-size: 0.75em; color: #000000; font-weight: 700; margin-bottom: 12px; }
        .signature { text-align: right; font-size: 0.9em; margin-top: 20px; }

        /* ==================== أزرار التحكم (تختفي عند الطباعة) ==================== */
        .print-controls {
            position: fixed; bottom: 20px; left: 50%; transform: translateX(-50%);
            background: #ffffff; padding: 10px 16px; border-radius: 30px;
            box-shadow: 0 6px 20px rgba(0,0,0,0.15); display: flex; gap: 10px;
            align-items: center; z-index: 9999; border: 1px solid var(--border-color);
        }
        .ctrl-btn {
            padding: 8px 14px; border: none; border-radius: 20px; cursor: pointer;
            font-weight: 600; font-family: inherit; font-size: 0.85rem; transition: all 0.2s;
        }
        .btn-thermal { background: #f3f4f6; color: #111827; }
        .btn-a4 { background: #f3f4f6; color: #111827; }
        .btn-print { background: #16a34a; color: white; }
        .btn-close { background: #ef4444; color: white; }
        .ctrl-btn:hover { opacity: 0.85; transform: translateY(-1px); }
        .ctrl-btn.active { background: #111827; color: white; }

        /* ==================== قواعد الطباعة ==================== */
        @media print {
            body { background: white; }
            .print-controls { display: none !important; }
            .print-wrapper { 
                box-shadow: none; margin: 0; width: 100%; 
                padding: 0 !important; border: none;
            }
            @page { margin: 0; size: auto; }
            /* ضبط هوامش الطابعة الحرارية */
            body.layout-thermal .print-wrapper { max-width: 76mm !important; padding: 2mm 3mm !important; }
            body.layout-a4 .print-wrapper { max-width: 210mm !important; padding: 10mm 15mm !important; }
            /* منع قطع المحتوى */
            .info-row, .divider, .receipt-footer { break-inside: avoid; page-break-inside: avoid; }
            /* كل سند على صفحة/قصاصة مستقلة عند تعدد السندات */
            .print-wrapper { break-inside: avoid; page-break-inside: avoid; }
            .print-wrapper + .print-wrapper { page-break-before: always; break-before: page; }
        }
        /* فاصل بصري بين السندات على الشاشة */
        .print-wrapper + .print-wrapper { margin-top: 30px; border-top: 2px dashed #cbd5e1; }
    </style>
</head>
<body class="layout-<?php echo $layout; ?>">

<?php foreach ($receipts as $rIndex => $receipt):
    $patient_name = trim(($receipt['first_name'] ?? '') . ' ' . ($receipt['father_name'] ?? '') . ' ' . ($receipt['last_name'] ?? ''));
    $txType = $receipt['transaction_type'] ?? 'PAYMENT';
    $isExAdv = ($txType === 'ExADV') || str_starts_with($receipt['receipt_number'] ?? '', 'ExADV-');
    $titleTxt = $isExAdv ? 'سند توزيع دفعة مقدمة' : ($txType === 'EXCHANGE_OUT' ? 'إيصال صرف رسمي' : ($txType === 'ADVANCE' ? 'إيصال دفعة تحت الحساب' : 'إيصال قبض رسمي'));
    $typeTxt  = $isExAdv ? 'توزيع' : ($txType === 'EXCHANGE_OUT' ? 'صرف' : ($txType === 'ADVANCE' ? 'دفعة تحت الحساب' : 'قبض'));
?>
<div class="print-wrapper">
    <!-- رأس الإيصال -->
    <div class="receipt-header">
        <div class="clinic-name"><?php echo htmlspecialchars($clinic_info['name_ar'] ?? 'ClinicFlow Clinic'); ?></div>
        <?php if (!empty($clinic_info['address'])): ?>
        <div class="clinic-address"><?php echo htmlspecialchars($clinic_info['address']); ?></div>
        <?php endif; ?>
        <div class="receipt-title"><?php echo $titleTxt; ?></div>
        <?php if ($batch_count > 1): ?>
        <div class="receipt-meta" style="font-weight:700; color: var(--accent-color);">سند <?php echo ($rIndex + 1) . ' من ' . $batch_count; ?></div>
        <?php endif; ?>
        <div class="receipt-meta">
            رقم: <strong><?php echo htmlspecialchars($receipt['receipt_number']); ?></strong>  <br>
            <?php if (in_array($txType, ['ADVANCE', 'ExADV'], true) && !empty($receipt['advance_number']) && $receipt['advance_number'] !== $receipt['receipt_number']): ?>
            رقم قبضة: <strong><?php echo htmlspecialchars($receipt['advance_number']); ?></strong><br>
            <?php endif; ?>
            التاريخ: <?php echo date('Y-m-d H:i', strtotime($receipt['receivables_date'])); ?>
        </div>
    </div>

    <!-- معلومات المريض والفاتورة -->
    <div class="info-section">
        <div class="info-row">
            <span class="info-label">المريض</span>
            <span class="info-value"><?php echo htmlspecialchars($patient_name ?: '—'); ?></span>
        </div>
        <?php if ($receipt['patient_number']): ?>
        <div class="info-row">
            <span class="info-label">رقم الملف</span>
            <span class="info-value"><?php echo htmlspecialchars($receipt['patient_number']); ?></span>
        </div>
        <?php endif; ?>
        <?php if ($receipt['invoice_id'] && $receipt['invoice_number']): ?>
        <div class="info-row">
            <span class="info-label">الفاتورة المرتبطة</span>
            <span class="info-value"><?php echo htmlspecialchars($receipt['invoice_number']); ?></span>
        </div>
        <?php endif; ?>
    </div>

    <div class="divider"></div>

    <!-- تفاصيل قبض -->
    <div class="info-section">
        <div class="info-row">
            <span class="info-label">طريقة قبض</span>
            <span class="info-value"><?php echo htmlspecialchars($receipt['method_name_ar'] ?? 'نقدي'); ?></span>
        </div>
        <div class="info-row">
            <span class="info-label">المبلغ المدفوع</span>
            <span class="info-value amount-val"><?php echo number_format($receipt['amount_paid'], 2); ?> <?php echo htmlspecialchars($receipt['paid_currency']); ?></span>
        </div>
        <div class="info-row">
            <span class="info-label">المعادل بالدولار</span>
            <span class="info-value"><?php echo number_format($receipt['amount_in_usd'], 2); ?> USD</span>
        </div>
        <?php if ($receipt['exchange_rate'] > 0): ?>
        <div class="info-row">
            <span class="info-label">سعر الصرف</span>
            <span class="info-value" style="font-family: monospace;">1 <?php echo htmlspecialchars($receipt['paid_currency']); ?> = <?php echo number_format($receipt['exchange_rate'], 4); ?> USD</span>
        </div>
        <?php endif; ?>
        <?php if ($receipt['reference_number']): ?>
        <div class="info-row">
            <span class="info-label">الرقم المرجعي</span>
            <span class="info-value" style="font-family: monospace;"><?php echo htmlspecialchars($receipt['reference_number']); ?></span>
        </div>
        <?php endif; ?>
        <div class="info-row">
            <span class="info-label">نوع المعاملة</span>
            <span class="info-value"><?php echo $typeTxt; ?></span>
        </div>
        <?php if (($receipt['transaction_type'] ?? 'PAYMENT') === 'EXCHANGE_OUT' && !empty($receipt['target_currency'])): ?>
        <div class="info-row">
            <span class="info-label">العملة المستهدفة</span>
            <span class="info-value"><?php echo htmlspecialchars($receipt['target_currency']); ?></span>
        </div>
        <?php endif; ?>
    </div>

    <!-- الملاحظات -->
    <?php if (!empty($receipt['notes'])): ?>
    <div class="divider"></div>
    <div class="notes">ملاحظات: <?php echo nl2br(htmlspecialchars($receipt['notes'])); ?></div>
    <?php endif; ?>

    <!-- التذييل -->
    <div class="receipt-footer">
        <div class="thank-msg">شكراً لثقتكم بنا</div>
        <div class="system-info">تم الإنشاء بواسطة: <?php echo htmlspecialchars($receipt['created_by_name'] ?? 'النظام'); ?></div>
        <div class="signature">التوقيع: __________________________</div>
    </div>
</div>
<?php endforeach; ?>

<!-- أدوات التحكم (تظهر فقط على الشاشة) -->
<div class="print-controls no-print">
    <button class="ctrl-btn btn-thermal <?php echo $layout === 'thermal' ? 'active' : ''; ?>" onclick="switchLayout('thermal')">طابعة كاشير</button>
    <button class="ctrl-btn btn-a4 <?php echo $layout === 'a4' ? 'active' : ''; ?>" onclick="switchLayout('a4')">طابعة عادية</button>
    <button class="ctrl-btn btn-print" onclick="window.print()">🖨️ طباعة</button>
    <button class="ctrl-btn btn-close" onclick="window.close()">✕ إغلاق</button>
</div>

<script>
/**
 * تبديل تخطيط الطباعة
 * @param {string} type - 'thermal' أو 'a4'
 */
function switchLayout(type) {
    const url = new URL(window.location.href);
    url.searchParams.set('layout', type);
    // إعادة تحميل الصفحة لتطبيق الأنماط بدقة قبل الطباعة
    window.location.href = url.toString();
}

/**
 * تنفيذ الطباعة التلقائية بعد تحميل الخطوط والمحتوى
 */
window.addEventListener('load', function() {
    // تأخير بسيط لضمان رسم الخطوط والأنماط بالكامل
    setTimeout(() => {
        // يمكنك تعطيل السطر التالي إذا كنت تفضل الطباعة اليدوية دائماً
        // window.print();
    }, 600);
});
</script>

</body>
</html>