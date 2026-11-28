<?php
/**
 * صفحة إضافة إيصال قبض جديد - ClinicFlow System
 * الإصدار: 3.2.0
 * الميزة: تعديل متزامن للمبلغ والمعادل بالدولار مع حساب سعر الصرف
 */

require_once '../../config/config.php';
checkPermission('Receivables', 'allow_add');

// ==================== جلب أسعار الصرف الافتراضية ====================
function getDefaultExchangeRates($pdo) {
    $rates = ['USD' => 1, 'EUR' => 0.92, 'TRY' => 44.5, 'SYP' => 125, 'GBP' => 0.79, 'SAR' => 3.75];
    try {
        $stmt = $pdo->prepare("
            SELECT er.target_currency, er.exchange_rate
            FROM exchange_rates er
            INNER JOIN (
                SELECT target_currency, MAX(id) AS max_id
                FROM exchange_rates
                WHERE base_currency = 'USD' AND is_active = 1
                GROUP BY target_currency
            ) latest
                ON latest.target_currency = er.target_currency
               AND latest.max_id = er.id
            WHERE er.base_currency = 'USD' AND er.is_active = 1
            ORDER BY er.target_currency
        ");
        $stmt->execute();
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $rates[$row['target_currency']] = (float)$row['exchange_rate'];
        }
    } catch (PDOException $e) {
        error_log("خطأ في جلب أسعار الصرف: " . $e->getMessage());
    }
    return $rates;
}

$default_rates = getDefaultExchangeRates($pdo);
$currencies = array_keys($default_rates);

// ==================== جلب البيانات الأخرى ====================
$payment_methods = [];
try {
    $stmt = $pdo->query("
        SELECT id, method_name_ar, method_icon, method_color 
        FROM payment_methods 
        WHERE is_active = 1 
        ORDER BY sort_order
    ");
    $payment_methods = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("خطأ في جلب طرق الدفع: " . $e->getMessage());
}

// جلب الفواتير غير المسددة
$invoices = [];
try {
    $stmt = $pdo->query("
        SELECT i.id, i.invoice_number, i.total_amount, 
               i.remaining_amount, i.currency, i.patient_id,
               CONCAT(p.first_name, ' ', IFNULL(p.father_name, ''), ' ', p.last_name) as patient_name,
               CONCAT('#', i.invoice_number, ' - ', 
                      p.first_name, ' ', IFNULL(p.father_name, ''), ' ', p.last_name, 
                      ' (', i.remaining_amount, ' ', i.currency, ')') as display_text
        FROM invoices i
        JOIN patients p ON i.patient_id = p.id
        WHERE i.status != 'PAID' AND i.remaining_amount > 0 AND i.deleted_at IS NULL
        ORDER BY i.invoice_date DESC
        LIMIT 200
    ");
    $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("خطأ في جلب الفواتير: " . $e->getMessage());
}

// ==================== معالجة النموذج ====================
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $invoice_id = isset($_POST['invoice_id']) ? (int)$_POST['invoice_id'] : 0;
    $patient_id = isset($_POST['patient_id']) ? (int)$_POST['patient_id'] : 0;
    $patient_name = isset($_POST['patient_name']) ? trim($_POST['patient_name']) : '';
    $patient_number = isset($_POST['patient_number']) ? trim($_POST['patient_number']) : '';
    $amount_paid = isset($_POST['amount_paid']) ? (float)$_POST['amount_paid'] : 0;
    $paid_currency = isset($_POST['paid_currency']) ? $_POST['paid_currency'] : 'USD';
    $amount_in_usd = isset($_POST['amount_in_usd']) ? (float)$_POST['amount_in_usd'] : 0;
    $method_id = isset($_POST['method_id']) ? (int)$_POST['method_id'] : 0;
    $payment_date = isset($_POST['payment_date']) ? $_POST['payment_date'] : date('Y-m-d');
    $reference_number = isset($_POST['reference_number']) ? trim($_POST['reference_number']) : '';
    $notes = isset($_POST['notes']) ? trim($_POST['notes']) : '';
    $is_fully_paid = isset($_POST['is_fully_paid']) ? 1 : 0;
    
    // حساب سعر الصرف بناءً على القيم المدخلة
    $exchange_rate = null;
    if ($amount_paid > 0 && $amount_in_usd > 0) {
        $exchange_rate = $amount_paid / $amount_in_usd;
    } elseif ($amount_paid > 0) {
        $default_rate = isset($default_rates[$paid_currency]) ? $default_rates[$paid_currency] : 1;
        $amount_in_usd = $amount_paid / $default_rate;
        $exchange_rate = $default_rate;
    }
    
    // التحقق من صحة البيانات
    if ($invoice_id > 0) {
        $stmt = $pdo->prepare("
            SELECT i.*, p.first_name, p.father_name, p.last_name 
            FROM invoices i
            JOIN patients p ON i.patient_id = p.id
            WHERE i.id = ?
        ");
        $stmt->execute([$invoice_id]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($invoice) {
            $patient_id = $invoice['patient_id'];
            $patient_name = trim($invoice['first_name'] . ' ' . ($invoice['father_name'] ?? '') . ' ' . $invoice['last_name']);
            
            if ($amount_in_usd > $invoice['remaining_amount']) {
                $errors[] = "المبلغ المدفوع ($amount_in_usd) أكبر من المبلغ المتبقي للفاتورة ({$invoice['remaining_amount']})";
            }
        } else {
            $errors[] = "الفاتورة غير موجودة";
        }
    }
    
    if ($patient_id == 0 && empty($patient_name)) {
        $errors[] = "يرجى إدخال اسم المريض أو اختيار مريض";
    }
    
    if ($amount_in_usd <= 0) {
        $errors[] = "يرجى إدخال مبلغ صحيح أكبر من صفر";
    }
    
    if ($method_id == 0) {
        $errors[] = "يرجى اختيار طريقة الدفع";
    }
    
    if (empty($errors)) {
        // توليد رقم السند قبل بدء المعاملة (generateInvoiceNumber يستخدم DDL)
        $receipt_number = generateInvoiceNumber($pdo, 'receipts', 'RCP');
        // الطبيب/منفذ الإجراء من الفاتورة (NULL إن لم توجد فاتورة)
        $row_doctor_id = ($invoice_id > 0 && function_exists('getInvoiceDoctorId')) ? getInvoiceDoctorId($pdo, $invoice_id) : null;
        try {
            $pdo->beginTransaction();
            
            $stmt = $pdo->prepare("
                INSERT INTO receivables (
                    receipt_number, batch_id, invoice_id, patient_id, doctor_id, amount_paid, paid_currency, 
                    amount_in_usd, exchange_rate, method_id, payment_date, 
                    reference_number, notes, is_fully_paid, transaction_type, created_by, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'PAYMENT', ?, NOW())
            ");
            
            $stmt->execute([
                $receipt_number, generateBatchId(), $invoice_id, $patient_id, $row_doctor_id, $amount_paid, $paid_currency,
                $amount_in_usd, $exchange_rate, $method_id, $payment_date, 
                $reference_number, $notes, $is_fully_paid, $_SESSION['user_id']
            ]);
            
            $receipt_id = $pdo->lastInsertId();
            
            if ($invoice_id > 0) {
                $new_remaining = $invoice['remaining_amount'] - $amount_in_usd;
                $status = $new_remaining <= 0 ? 'PAID' : 'PARTIAL';
                
                $stmt = $pdo->prepare("
                    UPDATE invoices 
                    SET remaining_amount = ?, 
                        paid_amount = paid_amount + ?,
                        status = ?, 
                        updated_at = NOW()
                    WHERE id = ?
                ");
                $stmt->execute([$new_remaining, $amount_in_usd, $status, $invoice_id]);
                clampInvoiceAmounts($pdo, $invoice_id);
            }
            
            $pdo->commit();
            
            header("Location: view.php?id=$receipt_id&success=1");
            exit;
            
        } catch (PDOException $e) {
            $pdo->rollBack();
            $errors[] = "حدث خطأ في حفظ البيانات: ";
            error_log("خطأ في إضافة إيصال: " . $e->getMessage());
        }
    }
}

$clinic_info = getClinicInfo($pdo);
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, user-scalable=yes">
    <title>إضافة إيصال قبض جديد | <?php echo htmlspecialchars($clinic_info['name_ar'] ?? 'ClinicFlow'); ?></title>
    
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        .form-container { max-width: 800px; margin: 1.5rem auto; }
        .form-card { background: var(--card-bg); border-radius: var(--radius); box-shadow: var(--shadow); overflow: hidden; }
        .form-header { background: linear-gradient(135deg, var(--primary) 0%, var(--success) 100%); padding: 1.5rem; color: white; }
        .form-header h4 { margin: 0; font-weight: 700; }
        .form-header p { margin: 0.25rem 0 0; opacity: 0.9; font-size: 0.85rem; }
        .form-body { padding: 1.75rem; }
        .form-section { margin-bottom: 1.75rem; }
        .form-section-title { font-size: 0.9rem; font-weight: 700; color: var(--secondary); margin-bottom: 1rem; padding-bottom: 0.5rem; border-bottom: 2px solid var(--border); display: flex; align-items: center; gap: 0.5rem; }
        .form-section-title i { color: var(--primary); }
        .form-group { margin-bottom: 1.25rem; }
        .form-label { font-size: 0.8rem; font-weight: 600; color: var(--secondary); margin-bottom: 0.4rem; display: flex; align-items: center; gap: 0.35rem; }
        .required::after { content: '*'; color: var(--danger); margin-right: 0.25rem; }
        .form-control, .form-select { width: 100%; padding: 0.65rem 0.85rem; border: 1px solid var(--border); border-radius: var(--radius-sm); font-size: 0.9rem; transition: all 0.2s; background: var(--card-bg); }
        .form-control:focus, .form-select:focus { outline: none; border-color: var(--primary); box-shadow: 0 0 0 3px rgba(40,167,69,0.1); }
        .row { display: grid; grid-template-columns: repeat(2, 1fr); gap: 1rem; }
        
        .exchange-card {
            background: linear-gradient(135deg, var(--light) 0%, var(--card-bg) 100%);
            border-radius: var(--radius-sm);
            padding: 1.25rem;
            margin: 1rem 0;
            border: 1px solid var(--border);
            position: relative;
        }
        
        .exchange-title {
            font-size: 0.85rem;
            font-weight: 700;
            color: var(--secondary);
            margin-bottom: 1rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
        }
        
        .exchange-title i { color: var(--primary); }
        
        .exchange-fields {
            display: grid;
            grid-template-columns: 1fr auto 1fr;
            gap: 1rem;
            align-items: end;
        }
        
        .exchange-arrow {
            font-size: 1.5rem;
            color: var(--primary);
            padding-bottom: 0.5rem;
            text-align: center;
        }
        
        .exchange-rate-result {
            background: var(--primary-light);
            border-radius: var(--radius-sm);
            padding: 0.75rem;
            margin-top: 1rem;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        
        .rate-value {
            font-size: 1rem;
            font-weight: 700;
            color: var(--primary);
            font-family: monospace;
        }
        
        .rate-warning {
            background: rgba(245,158,11,0.12);
            color: var(--warning);
            padding: 0.5rem;
            border-radius: var(--radius-sm);
            font-size: 0.7rem;
            margin-top: 0.5rem;
            display: none;
        }
        
        .alert-danger {
            background: rgba(220,38,38,0.12);
            color: var(--danger);
            padding: 0.75rem 1rem;
            border-radius: var(--radius-sm);
            margin-bottom: 1.25rem;
            border-right: 3px solid var(--danger);
        }
        
        .btn { padding: 0.6rem 1.5rem; border-radius: 10px; font-weight: 600; transition: all 0.2s; cursor: pointer; border: none; font-size: 0.9rem; }
        .btn-primary { background: linear-gradient(135deg, var(--primary), var(--success)); color: white; }
        .btn-primary:hover { transform: translateY(-2px); box-shadow: 0 4px 12px rgba(22,163,74,0.3); }
        .btn-secondary { background: var(--secondary); color: white; }
        .form-actions { display: flex; gap: 1rem; justify-content: flex-end; margin-top: 1.5rem; padding-top: 1.5rem; border-top: 1px solid var(--border); }
        .default-rate-info { font-size: 0.7rem; color: var(--secondary); margin-top: 0.5rem; text-align: left; }
        
        @media (max-width: 768px) {
            .form-container { margin: 0.75rem; }
            .form-body { padding: 1.25rem; }
            .row { grid-template-columns: 1fr; gap: 0; }
            .exchange-fields { grid-template-columns: 1fr; gap: 0.5rem; }
            .exchange-arrow { transform: rotate(90deg); padding: 0.5rem 0; }
            .form-actions { flex-direction: column; }
            .btn { width: 100%; }
        }
        
        .loading-spinner { display: inline-block; width: 1rem; height: 1rem; border: 2px solid rgba(255,255,255,0.3); border-top-color: white; border-radius: 50%; animation: spin 0.6s linear infinite; }
        @keyframes spin { to { transform: rotate(360deg); } }
        
        input[type="number"]::-webkit-inner-spin-button,
        input[type="number"]::-webkit-outer-spin-button { opacity: 0.5; }
    </style>
</head>
<body>

<?php include '../../includes/header.php'; ?>

<div class="container-fluid py-3">
    <div class="form-container animate-in">
        <div class="form-card">
            <div class="form-header">
                <h4><i class="bi bi-plus-circle me-2"></i> إضافة إيصال قبض جديد</h4>
                <p>يمكنك تعديل المبلغ أو المعادل بالدولار - سيتم حساب سعر الصرف تلقائياً</p>
            </div>
            
            <div class="form-body">
                <?php if (!empty($errors)): ?>
                <div class="alert-danger">
                    <i class="bi bi-exclamation-triangle-fill me-2"></i>
                    <strong>حدثت الأخطاء التالية:</strong>
                    <ul class="mb-0 mt-2">
                        <?php foreach ($errors as $error): ?>
                        <li><?php echo htmlspecialchars($error); ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>
                
                <form method="POST" id="receiptForm">
                    <input type="hidden" name="patient_id" id="patientId" value="0">
                    
                    <div class="form-section">
                        <div class="form-section-title">
                            <i class="bi bi-file-text"></i>
                            <span>معلومات الفاتورة</span>
                        </div>
                        
                        <div class="form-group">
                            <label class="form-label"><i class="bi bi-receipt"></i> الفاتورة (اختياري)</label>
                            <select class="form-select" name="invoice_id" id="invoiceSelect">
                                <option value="0">-- بدون فاتورة --</option>
                                <?php foreach ($invoices as $inv): ?>
                                <option value="<?php echo $inv['id']; ?>" 
                                        data-patient-id="<?php echo $inv['patient_id']; ?>"
                                        data-patient-name="<?php echo htmlspecialchars($inv['patient_name']); ?>"
                                        data-remaining="<?php echo $inv['remaining_amount']; ?>"
                                        data-currency="<?php echo $inv['currency']; ?>">
                                    <?php echo htmlspecialchars($inv['display_text']); ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    
                    <div class="form-section">
                        <div class="form-section-title">
                            <i class="bi bi-person"></i>
                            <span>معلومات المريض</span>
                        </div>
                        
                        <div class="row">
                            <div class="form-group">
                                <label class="form-label required"><i class="bi bi-person-badge"></i> اسم المريض</label>
                                <input type="text" class="form-control" name="patient_name" id="patientName" 
                                       value="<?php echo htmlspecialchars($_POST['patient_name'] ?? ''); ?>"
                                       placeholder="أدخل اسم المريض" required>
                            </div>
                            <div class="form-group">
                                <label class="form-label"><i class="bi bi-folder"></i> رقم الملف</label>
                                <input type="text" class="form-control" name="patient_number" id="patientNumber"
                                       value="<?php echo htmlspecialchars($_POST['patient_number'] ?? ''); ?>"
                                       placeholder="رقم الملف (اختياري)">
                            </div>
                        </div>
                    </div>
                    
                    <div class="form-section">
                        <div class="form-section-title">
                            <i class="bi bi-cash-stack"></i>
                            <span>معلومات الدفع</span>
                        </div>
                        
                        <div class="row">
                            <div class="form-group">
                                <label class="form-label"><i class="bi bi-credit-card"></i> طريقة الدفع</label>
                                <select class="form-select" name="method_id" required>
                                    <option value="">اختر طريقة الدفع</option>
                                    <?php foreach ($payment_methods as $pm): ?>
                                    <option value="<?php echo $pm['id']; ?>">
                                        <?php echo htmlspecialchars($pm['method_name_ar']); ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label"><i class="bi bi-calendar"></i> تاريخ الدفع</label>
                                <input type="date" class="form-control" name="payment_date"
                                       value="<?php echo htmlspecialchars($_POST['payment_date'] ?? date('Y-m-d')); ?>">
                            </div>
                        </div>
                        
                        <div class="exchange-card">
                            <div class="exchange-title">
                                <i class="bi bi-arrow-left-right"></i>
                                <span>تحويل العملة - تعديل متزامن</span>
                            </div>
                            
                            <div class="exchange-fields">
                                <div class="exchange-field">
                                    <label class="form-label required"><i class="bi bi-cash"></i> المبلغ المدفوع</label>
                                    <input type="number" step="0.01" class="form-control" name="amount_paid" id="amountpaid"
                                           value="<?php echo htmlspecialchars($_POST['amount_paid'] ?? ''); ?>"
                                           placeholder="0.00" required>
                                    <select class="form-select mt-2" name="paid_currency" id="paidCurrency" style="margin-top: 0.5rem;">
                                        <?php foreach ($currencies as $curr): ?>
                                        <option value="<?php echo $curr; ?>" <?php echo ($_POST['paid_currency'] ?? 'USD') == $curr ? 'selected' : ''; ?>>
                                            <?php echo $curr; ?>
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                
                                <div class="exchange-arrow">
                                    <i class="bi bi-arrow-left-right"></i>
                                </div>
                                
                                <div class="exchange-field">
                                    <label class="form-label required"><i class="bi bi-currency-dollar"></i> المعادل بالدولار (USD)</label>
                                    <input type="number" step="0.01" class="form-control" name="amount_in_usd" id="amountInUsd"
                                           value="<?php echo htmlspecialchars($_POST['amount_in_usd'] ?? ''); ?>"
                                           placeholder="0.00" required>
                                    <div class="default-rate-info mt-2">
                                        <i class="bi bi-info-circle"></i> سعر الصرف الافتراضي: 
                                        <strong><span id="defaultRateDisplay">-</span></strong>
                                    </div>
                                </div>
                            </div>
                            
                            <div class="exchange-rate-result">
                                <span><i class="bi bi-calculator-fill"></i> سعر الصرف المحسوب:</span>
                                <span class="rate-value" id="calculatedRate">-</span>
                            </div>
                            
                            <div id="rateWarning" class="rate-warning">
                                <i class="bi bi-exclamation-triangle-fill"></i>
                                <span id="warningMessage"></span>
                            </div>
                        </div>
                        
                        <div class="form-group">
                            <label class="form-label"><i class="bi bi-upc-scan"></i> رقم مرجعي</label>
                            <input type="text" class="form-control" name="reference_number"
                                   value="<?php echo htmlspecialchars($_POST['reference_number'] ?? ''); ?>"
                                   placeholder="رقم الحوالة / الشيك (اختياري)">
                        </div>
                        
                        <div class="form-group">
                            <label class="form-label"><i class="bi bi-chat-text"></i> ملاحظات</label>
                            <textarea class="form-control" name="notes" rows="2" 
                                      placeholder="ملاحظات إضافية (اختياري)"><?php echo htmlspecialchars($_POST['notes'] ?? ''); ?></textarea>
                        </div>
                        
                        <div class="form-group">
                            <div class="form-check">
                                <input type="checkbox" class="form-check-input" name="is_fully_paid" id="isFullyPaid" value="1"
                                       <?php echo isset($_POST['is_fully_paid']) ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="isFullyPaid">
                                    <i class="bi bi-check-circle"></i> تم سداد الفاتورة بالكامل
                                </label>
                            </div>
                        </div>
                    </div>
                    
                    <div class="form-actions">
                        <button type="button" class="btn btn-secondary" onclick="window.history.back()">
                            <i class="bi bi-x-lg"></i> إلغاء
                        </button>
                        <button type="submit" class="btn btn-primary" id="submitBtn">
                            <i class="bi bi-save"></i> حفظ الإيصال
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
// أسعار الصرف الافتراضية
const defaultRates = <?php echo json_encode($default_rates); ?>;
let updating = false;
let currentExchangeRate = 1;

// دالة لحساب المعادل بالدولار بناءً على المبلغ وسعر الصرف الحالي
function calculateUsdFromAmount() {
    const amount = parseFloat(document.getElementById('amountinusd').value);
    if (!isNaN(amount) && amount > 0 && currentExchangeRate > 0) {
        const usdValue = amount / currentExchangeRate;
        document.getElementById('amountInUsd').value = usdValue.toFixed(2);
    }
}

// دالة لحساب المبلغ بناءً على المعادل وسعر الصرف الحالي
function calculateAmountFromUsd() {
    const usdAmount = parseFloat(document.getElementById('amountInUsd').value);
    if (!isNaN(usdAmount) && usdAmount > 0 && currentExchangeRate > 0) {
        const amountValue = usdAmount * currentExchangeRate;
        document.getElementById('amountinusd').value = amountValue.toFixed(2);
    }
}

// دالة لحساب وتحديث سعر الصرف بناءً على المبلغ والمعادل
function updateExchangeRateFromFields() {
    const amount = parseFloat(document.getElementById('amountinusd').value);
    const usdAmount = parseFloat(document.getElementById('amountInUsd').value);
    
    if (!isNaN(amount) && amount > 0 && !isNaN(usdAmount) && usdAmount > 0) {
        const newRate = amount / usdAmount;
        if (newRate > 0 && Math.abs(newRate - currentExchangeRate) > 0.0001) {
            currentExchangeRate = newRate;
            displayExchangeRate(currentExchangeRate);
            return true;
        }
    }
    return false;
}

// دالة لعرض سعر الصرف
function displayExchangeRate(rate) {
    const currency = document.getElementById('paidCurrency').value;
    const rateSpan = document.getElementById('calculatedRate');
    const defaultRate = defaultRates[currency] || 1;
    const rateWarning = document.getElementById('rateWarning');
    const warningMessage = document.getElementById('warningMessage');
    
    if (rateSpan) {
        const formattedRate = currency === 'SYP' ? rate.toFixed(2) : rate.toFixed(4);
        rateSpan.innerHTML = `1 ${currency} = ${formattedRate} USD`;
        
        const diffPercent = Math.abs((rate - defaultRate) / defaultRate * 100);
        if (diffPercent > 5) {
            rateWarning.style.display = 'block';
            warningMessage.innerHTML = `⚠️ سعر الصرف الحالي (${rate.toFixed(4)}) يختلف عن السعر الافتراضي (${defaultRate.toFixed(4)}) بنسبة ${diffPercent.toFixed(1)}%`;
            rateSpan.style.color = '#ffc107';
        } else {
            rateWarning.style.display = 'none';
            rateSpan.style.color = '#28a745';
        }
    }
}

// تحديث عرض سعر الصرف الافتراضي
function updateDefaultRateDisplay() {
    const currency = document.getElementById('paidCurrency').value;
    const defaultRate = defaultRates[currency] || 1;
    const defaultRateDisplay = document.getElementById('defaultRateDisplay');
    if (defaultRateDisplay) {
        const formattedRate = currency === 'SYP' ? defaultRate.toFixed(2) : defaultRate.toFixed(4);
        defaultRateDisplay.innerHTML = `1 ${currency} = ${formattedRate} USD`;
    }
}

// عند تغيير المبلغ
function onAmountChange() {
    if (updating) return;
    updating = true;
    
    const amount = parseFloat(document.getElementById('amountinusd').value);
    
    if (!isNaN(amount) && amount > 0) {
        // حساب المعادل بناءً على سعر الصرف الحالي
        calculateUsdFromAmount();
        // تحديث سعر الصرف من القيم الجديدة
        updateExchangeRateFromFields();
    } else if (amount === 0 || isNaN(amount)) {
        document.getElementById('amountInUsd').value = '';
    }
    
    updating = false;
}

// عند تغيير المعادل بالدولار
function onUsdChange() {
    if (updating) return;
    updating = true;
    
    const usdAmount = parseFloat(document.getElementById('amountInUsd').value);
    
    if (!isNaN(usdAmount) && usdAmount > 0) {
        // تحديث سعر الصرف أولاً
        const rateUpdated = updateExchangeRateFromFields();
        // ثم إعادة حساب المبلغ بناءً على السعر الجديد
        if (rateUpdated) {
            calculateAmountFromUsd();
        }
    } else if (usdAmount === 0 || isNaN(usdAmount)) {
        document.getElementById('amountinusd').value = '';
    }
    
    updating = false;
}

// عند تغيير العملة
function onCurrencyChange() {
    if (updating) return;
    updating = true;
    
    const currency = document.getElementById('paidCurrency').value;
    const defaultRate = defaultRates[currency] || 1;
    const amount = parseFloat(document.getElementById('amountinusd').value);
    const usdAmount = parseFloat(document.getElementById('amountInUsd').value);
    
    // تعيين سعر الصرف الحالي إلى السعر الافتراضي
    currentExchangeRate = defaultRate;
    displayExchangeRate(currentExchangeRate);
    updateDefaultRateDisplay();
    
    // إعادة حساب الحقول بناءً على القيمة الموجودة
    if (!isNaN(amount) && amount > 0) {
        calculateUsdFromAmount();
    } else if (!isNaN(usdAmount) && usdAmount > 0) {
        calculateAmountFromUsd();
    }
    
    updating = false;
}

// تحديث معلومات الفاتورة
function updateInvoiceInfo() {
    const select = document.getElementById('invoiceSelect');
    const selectedOption = select.options[select.selectedIndex];
    const patientName = document.getElementById('patientName');
    const patientId = document.getElementById('patientId');
    const amountinusd = document.getElementById('amountinusd');
    
    if (select.value != '0') {
        const remaining = parseFloat(selectedOption.getAttribute('data-remaining'));
        const patientFullName = selectedOption.getAttribute('data-patient-name');
        const pId = selectedOption.getAttribute('data-patient-id');
        
        if (patientFullName) {
            patientName.value = patientFullName;
            patientName.readOnly = true;
        }
        
        if (pId) {
            patientId.value = pId;
        }
        
        amountinusd.max = remaining;
        amountinusd.placeholder = `الحد الأقصى ${remaining}`;
        
        const currentAmount = parseFloat(amount_in_usd.value);
        if (!isNaN(currentAmount) && currentAmount > remaining) {
            amountinusd.value = remaining;
            onAmountChange();
        }
    } else {
        patientName.readOnly = false;
        patientId.value = 0;
        amountinusd.max = '';
        amountinusd.placeholder = '0.00';
    }
}

// ربط الأحداث
document.getElementById('amountinusd').addEventListener('input', onAmountChange);
document.getElementById('amountInUsd').addEventListener('input', onUsdChange);
document.getElementById('paidCurrency').addEventListener('change', onCurrencyChange);
document.getElementById('invoiceSelect').addEventListener('change', updateInvoiceInfo);

// التحقق من صحة النموذج
document.getElementById('receiptForm').addEventListener('submit', function(e) {
    const amount = parseFloat(document.getElementById('amountinusd').value);
    const usdAmount = parseFloat(document.getElementById('amountInUsd').value);
    const method = document.querySelector('select[name="method_id"]').value;
    const patientName = document.getElementById('patientName').value.trim();
    
    if (isNaN(amount) || amount <= 0) {
        e.preventDefault();
        alert('يرجى إدخال مبلغ صحيح أكبر من صفر');
        return false;
    }
    
    if (isNaN(usdAmount) || usdAmount <= 0) {
        e.preventDefault();
        alert('يرجى إدخال المعادل بالدولار');
        return false;
    }
    
    if (!method) {
        e.preventDefault();
        alert('يرجى اختيار طريقة الدفع');
        return false;
    }
    
    if (!patientName) {
        e.preventDefault();
        alert('يرجى إدخال اسم المريض');
        return false;
    }
    
    const submitBtn = document.getElementById('submitBtn');
    submitBtn.disabled = true;
    submitBtn.innerHTML = '<span class="loading-spinner"></span> جاري الحفظ...';
});

// تهيئة الصفحة
document.addEventListener('DOMContentLoaded', function() {
    const initialCurrency = document.getElementById('paidCurrency').value;
    currentExchangeRate = defaultRates[initialCurrency] || 1;
    updateDefaultRateDisplay();
    displayExchangeRate(currentExchangeRate);
    updateInvoiceInfo();
    
    const amountInput = document.getElementById('amountinusd');
    if (amountInput.value && parseFloat(amountInput.value) > 0) {
        onAmountChange();
    }
});
</script>

<?php include '../../includes/footer.php'; ?>
</body>
</html>