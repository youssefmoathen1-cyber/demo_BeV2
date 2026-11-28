<?php
ob_start();
require_once '../../config/config.php';

if (!hasPermission('data_previous', 'allow_view')) {
    header('Location: ../../unauthorized.php');
    exit;
}

$csrf_token = generateCSRFToken();

function generatePrevReceiptNumber($pdo) {
    if (function_exists('generateInvoiceNumber')) {
        return generateInvoiceNumber($pdo, 'receipts', 'RCP');
    }
    $year = date('Y');
    $stmt = $pdo->prepare("SELECT receipt_number FROM receivables WHERE receipt_number LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute(["RCP-{$year}-%"]);
    $row = $stmt->fetch();
    if ($row) {
        $suffix = substr(strrchr($row['receipt_number'], '-'), 1);
        $next = intval($suffix) + 1;
    } else {
        $next = 1;
    }
    return "RCP-{$year}-" . str_pad($next, 6, '0', STR_PAD_LEFT);
}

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

// جلب الفواتير غير المسددة
$stmt = $pdo->prepare("
    SELECT i.id, i.invoice_number, i.total_amount, i.remaining_amount, i.currency, i.patient_id,
           CONCAT(p.first_name, ' ', IFNULL(p.father_name, ''), ' ', p.last_name) as patient_name,
           p.patient_number
    FROM invoices i
    JOIN patients p ON i.patient_id = p.id
    WHERE i.status != 'PAID' AND i.status != 'CANCELLED' AND i.remaining_amount > 0 AND i.deleted_at IS NULL
    ORDER BY i.invoice_date DESC LIMIT 200
");
$stmt->execute();
$invoices = $stmt->fetchAll();

// جلب طرق الدفع
$stmt = $pdo->query("SELECT id, method_code, method_name_ar, method_icon, method_color FROM payment_methods WHERE is_active = 1 ORDER BY sort_order");
$payment_methods = $stmt->fetchAll();

$errors = [];
$form_data = [
    'patient_id' => 0,
    'patient_name' => '',
    'patient_number' => '',
    'invoice_id' => 0,
    'method_id' => '',
    'payment_date' => date('Y-m-d'),
    'amount_paid' => '',
    'paid_currency' => 'USD',
    'amount_in_usd' => '',
    'reference_number' => '',
    'notes' => '',
    'is_fully_paid' => false,
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['form_action']) && $_POST['form_action'] === 'add_payment') {
    if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
        $errors[] = "طلب غير صالح. يرجى تحديث الصفحة والمحاولة مرة أخرى.";
    } else {
        $form_data['patient_id'] = intval($_POST['patient_id'] ?? 0);
        $form_data['patient_name'] = trim($_POST['patient_name'] ?? '');
        $form_data['patient_number'] = trim($_POST['patient_number'] ?? '');
        $form_data['invoice_id'] = intval($_POST['invoice_id'] ?? 0);
        $form_data['method_id'] = $_POST['method_id'] ?? '';
        $form_data['payment_date'] = $_POST['payment_date'] ?? date('Y-m-d');
        $form_data['amount_paid'] = str_replace(',', '', $_POST['amount_paid'] ?? '');
        $form_data['paid_currency'] = $_POST['paid_currency'] ?? 'USD';
        $form_data['amount_in_usd'] = str_replace(',', '', $_POST['amount_in_usd'] ?? '');
        $form_data['reference_number'] = trim($_POST['reference_number'] ?? '');
        $form_data['notes'] = trim($_POST['notes'] ?? '');
        $form_data['is_fully_paid'] = isset($_POST['is_fully_paid']);

        $amount_paid = floatval($form_data['amount_paid']);
        $amount_in_usd = floatval($form_data['amount_in_usd']);

        if ($form_data['patient_id'] <= 0 && empty($form_data['patient_name'])) {
            $errors[] = "يرجى اختيار مريض أو إدخال اسم المريض.";
        }
        if ($amount_paid <= 0) {
            $errors[] = "المبلغ المدفوع يجب أن يكون أكبر من صفر.";
        }
        if ($amount_in_usd <= 0) {
            $errors[] = "المعادل بالدولار يجب أن يكون أكبر من صفر.";
        }
        if (empty($form_data['method_id'])) {
            $errors[] = "يرجى اختيار طريقة الدفع.";
        }

        if (empty($errors)) {
            $exchange_rate = $amount_paid / $amount_in_usd;
            $receiptNumber = generatePrevReceiptNumber($pdo);
            $batch_id = 'B' . date('YmdHis') . '-' . substr(bin2hex(random_bytes(4)), 0, 6);

            try {
                $pdo->beginTransaction();

                $invoiceNumber = null;
                $invoiceCurrency = 'USD';
                if ($form_data['invoice_id'] > 0) {
                    $stmt = $pdo->prepare("SELECT invoice_number, total_amount, paid_amount, remaining_amount, currency FROM invoices WHERE id = ?");
                    $stmt->execute([$form_data['invoice_id']]);
                    $inv = $stmt->fetch();
                    if ($inv) {
                        $invoiceNumber = $inv['invoice_number'];
                        $invoiceCurrency = $inv['currency'];
                    }
                }

                $row_doctor_id = ($form_data['invoice_id'] > 0 && function_exists('getInvoiceDoctorId')) ? getInvoiceDoctorId($pdo, $form_data['invoice_id']) : null;
                $stmt = $pdo->prepare("INSERT INTO receivables (receipt_number, batch_id, invoice_id, invoice_number, invoice_currency, patient_id, doctor_id, amount_paid, paid_currency, exchange_rate, amount_in_usd, amount_in_invoice_currency, method_id, payment_date, reference_number, notes, status, transaction_type, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'COMPLETED', 'PAYMENT', ?, NOW())");
                $stmt->execute([$receiptNumber, $batch_id, $form_data['invoice_id'] > 0 ? $form_data['invoice_id'] : null, $invoiceNumber, $invoiceCurrency, $form_data['patient_id'], $row_doctor_id, $amount_paid, $form_data['paid_currency'], $exchange_rate, $amount_in_usd, $amount_in_usd, $form_data['method_id'], $form_data['payment_date'], $form_data['reference_number'] ?: null, $form_data['notes'] ?: null, $_SESSION['user_id']]);
                $receivableId = $pdo->lastInsertId();

                // تحديث الفاتورة
                if ($form_data['invoice_id'] > 0 && isset($inv)) {
                    $newPaid = $inv['paid_amount'] + $amount_in_usd;
                    $newRemaining = max(0, $inv['total_amount'] - $newPaid);
                    $newStatus = $newRemaining <= 0 ? 'PAID' : ($newPaid > 0 ? 'PARTIAL' : $inv['status']);
                    $stmt = $pdo->prepare("UPDATE invoices SET paid_amount = ?, remaining_amount = ?, is_paid = ?, status = ? WHERE id = ?");
                    $stmt->execute([$newPaid, $newRemaining, $newRemaining <= 0 ? 1 : 0, $newStatus, $form_data['invoice_id']]);
                    clampInvoiceAmounts($pdo, $form_data['invoice_id']);
                }

                // إنشاء سجل في payments للمزامنة
                $paymentNumber = 'PAY-IN-' . date('Ym') . '-' . str_pad($receivableId, 5, '0', STR_PAD_LEFT);
                $stmt = $pdo->prepare("SELECT id FROM payment_types WHERE type_code = 'PATIENT_PAYMENT' LIMIT 1");
                $stmt->execute();
                $pt = $stmt->fetch();
                $paymentTypeId = $pt ? $pt['id'] : 1;

                $stmt = $pdo->prepare("INSERT INTO payments (payment_number, payment_type_id, direction, source_type, source_id, amount, currency, exchange_rate, amount_in_base_currency, amount_in_invoice_currency, invoice_id, invoice_number, payment_method, payment_date, reference_number, status, notes, created_by, created_at, receivable_id) VALUES (?, ?, 'INCOMING', 'PATIENT', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'COMPLETED', ?, ?, NOW(), ?)");
                $stmt->execute([$paymentNumber, $paymentTypeId, $form_data['patient_id'], $amount_paid, $form_data['paid_currency'], $exchange_rate, $amount_in_usd, $amount_in_usd, $form_data['invoice_id'] > 0 ? $form_data['invoice_id'] : null, $invoiceNumber, $form_data['method_id'], $form_data['payment_date'], $form_data['reference_number'] ?: null, $form_data['notes'] ?: null, $_SESSION['user_id'], $receivableId]);
                $paymentId = $pdo->lastInsertId();

                $stmt = $pdo->prepare("UPDATE receivables SET payment_id = ? WHERE id = ?");
                $stmt->execute([$paymentId, $receivableId]);

                $pdo->commit();

                logAudit($pdo, 'CREATE', 'receivables', $receivableId, null, ['receipt_number' => $receiptNumber, 'patient_id' => $form_data['patient_id'], 'amount' => $amount_in_usd, 'date' => $form_data['payment_date'], 'via' => 'data_previous']);
                showMessage('success', "تم إضافة المقبوض السابق رقم {$receiptNumber} بنجاح");
                $form_data = [
                    'patient_id' => 0, 'patient_name' => '', 'patient_number' => '',
                    'invoice_id' => 0, 'method_id' => '', 'payment_date' => date('Y-m-d'),
                    'amount_paid' => '', 'paid_currency' => 'USD', 'amount_in_usd' => '',
                    'reference_number' => '', 'notes' => '', 'is_fully_paid' => false,
                ];
            } catch (Exception $e) {
                $pdo->rollBack();
                $errors[] = 'حدث خطأ أثناء حفظ البيانات: ' . $e->getMessage();
                error_log("Error adding prev payment: " . $e->getMessage());
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, user-scalable=yes">
    <meta name="theme-color" content="#28a745">
    <title>إضافة مقبوض سابق | <?php echo htmlspecialchars($clinic_info['name_ar'] ?? 'ClinicFlow'); ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@300;400;500;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    <style>
        .form-container { max-width: 850px; margin: 0 auto; }
        /* Patient autocomplete styles */
        .patient-search-wrapper { position: relative; }
        .patient-search-results {
            position: absolute; top: 100%; left: 0; right: 0;
            background: #fff; border: 1px solid #dee2e6; border-radius: 8px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.1); z-index: 1000;
            max-height: 300px; overflow-y: auto; display: none;
        }
        .patient-search-results.show { display: block; }
        .patient-search-item {
            padding: 10px 14px; cursor: pointer; border-bottom: 1px solid #f0f0f0;
            transition: background 0.15s;
        }
        .patient-search-item:last-child { border-bottom: none; }
        .patient-search-item:hover, .patient-search-item.active { background: #f8f9fa; }
        .patient-search-item .psi-name { font-weight: 500; color: #212529; }
        .patient-search-item .psi-num { font-size: 0.8rem; color: #6c757d; }
        .patient-search-empty { padding: 12px 14px; color: #6c757d; text-align: center; font-size: 0.9rem; }
    </style>
</head>
<body>

<?php include '../../includes/header.php'; ?>

<div class="container-fluid py-3">
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-plus-circle me-2"></i> إضافة مقبوض سابق</h2>
                <p class="mb-0 small">يمكنك تعديل المبلغ أو المعادل بالدولار - سيتم حساب سعر الصرف تلقائياً</p>
            </div>
            <a href="data_previous.php" class="btn btn-light"><i class="bi bi-arrow-right me-2"></i>عودة</a>
        </div>
    </div>

    <div class="form-container">
        <div class="form-card role-card card-item">
            <div class="card-item-body">
                <?php if (!empty($errors)): ?>
                <div class="alert alert-danger">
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
                    <input type="hidden" name="form_action" value="add_payment">
                    <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                    <input type="hidden" name="patient_id" id="patientId" value="<?php echo $form_data['patient_id']; ?>">

                    <div class="mb-4">
                        <h5 class="fw-bold mb-3"><i class="bi bi-receipt text-success me-2"></i>معلومات الفاتورة</h5>

                        <div class="form-group">
                            <label class="form-label"><i class="bi bi-file-text"></i> الفاتورة (اختياري)</label>
                            <select class="form-select" name="invoice_id" id="invoiceSelect">
                                <option value="0">-- بدون فاتورة --</option>
                                <?php foreach ($invoices as $inv): ?>
                                <option value="<?php echo $inv['id']; ?>"
                                        data-patient-id="<?php echo $inv['patient_id']; ?>"
                                        data-patient-name="<?php echo htmlspecialchars($inv['patient_name']); ?>"
                                        data-patient-number="<?php echo htmlspecialchars($inv['patient_number']); ?>"
                                        data-remaining="<?php echo $inv['remaining_amount']; ?>"
                                        <?php echo $form_data['invoice_id'] == $inv['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($inv['invoice_number']); ?> -
                                    <?php echo htmlspecialchars($inv['patient_name']); ?> -
                                    المتبقي: <?php echo number_format($inv['remaining_amount'], 2); ?> <?php echo htmlspecialchars($inv['currency']); ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="mb-4">
                        <h5 class="fw-bold mb-3"><i class="bi bi-person-circle text-success me-2"></i>معلومات المريض</h5>

                        <div class="d-flex gap-3 flex-wrap">
                            <div class="flex-fill" style="min-width:200px">
                                <label class="form-label required"><i class="bi bi-person-badge"></i> اسم المريض</label>
                                <div class="position-relative patient-search-wrapper">
                                    <input type="text" class="form-control" name="patient_name" id="patientName"
                                           value="<?php echo htmlspecialchars($form_data['patient_name']); ?>"
                                           placeholder="اكتب للبحث عن مريض (الاسم أو رقم الملف)..." autocomplete="off" required>
                                    <div id="patientSearchResults" class="patient-search-results"></div>
                                </div>
                                <input type="hidden" name="patient_id" id="patientId" value="<?php echo $form_data['patient_id']; ?>">
                            </div>
                            <div class="flex-fill" style="min-width:200px">
                                <label class="form-label"><i class="bi bi-folder"></i> رقم الملف</label>
                                <input type="text" class="form-control" name="patient_number" id="patientNumber"
                                       value="<?php echo htmlspecialchars($form_data['patient_number']); ?>"
                                       placeholder="رقم الملف (اختياري)">
                            </div>
                        </div>
                    </div>

                    <div class="mb-4">
                        <h5 class="fw-bold mb-3"><i class="bi bi-cash-stack text-success me-2"></i>معلومات الدفع</h5>

                        <div class="d-flex gap-3 flex-wrap">
                            <div class="flex-fill" style="min-width:200px">
                                <label class="form-label required"><i class="bi bi-credit-card"></i> طريقة الدفع</label>
                                <select class="form-select" name="method_id" id="methodSelect" required>
                                    <option value="">اختر طريقة الدفع</option>
                                    <?php foreach ($payment_methods as $pm): ?>
                                    <option value="<?php echo $pm['method_code']; ?>" <?php echo $form_data['method_id'] == $pm['method_code'] ? 'selected' : ''; ?>>
                                        <i class="<?php echo $pm['method_icon'] ?? 'bi-cash'; ?>"></i>
                                        <?php echo htmlspecialchars($pm['method_name_ar']); ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="flex-fill" style="min-width:200px">
                                <label class="form-label"><i class="bi bi-calendar"></i> تاريخ الدفع</label>
                                <input type="date" class="form-control" name="payment_date"
                                       value="<?php echo htmlspecialchars($form_data['payment_date']); ?>">
                            </div>
                        </div>

                        <div class="card border-0 bg-light mb-3">
                            <div class="card-body">
                                <div class="fw-bold mb-3">
                                    <i class="bi bi-arrow-left-right text-warning"></i>
                                    <span> تحويل العملة - تعديل متزامن</span>
                                </div>

                                <div class="d-flex align-items-end gap-3 flex-wrap">
                                    <div class="flex-fill" style="min-width:200px">
                                        <label class="form-label required"><i class="bi bi-cash"></i> المبلغ المدفوع</label>
                                        <input type="text" class="form-control" name="amount_paid" id="amountPaid"
                                               value="<?php echo $form_data['amount_paid'] ? number_format($form_data['amount_paid'], 2, '.', '') : ''; ?>"
                                               placeholder="0.00" pattern="[0-9]+(\.[0-9]{1,2})?" title="أدخل مبلغاً صحيحاً أو عشرياً (مثال: 100 أو 100.50)">
                                        <select class="form-select mt-2" name="paid_currency" id="paidCurrency">
                                            <?php foreach ($currencies as $curr): ?>
                                            <option value="<?php echo $curr; ?>" <?php echo $form_data['paid_currency'] == $curr ? 'selected' : ''; ?>>
                                                <?php
                                                $symbols = ['USD' => '🇺🇸 $', 'EUR' => '🇪🇺 €', 'TRY' => '🇹🇷 ₺', 'SYP' => '🇸🇾 £S', 'GBP' => '🇬🇧 £'];
                                                echo ($symbols[$curr] ?? $curr) . ' - ' . $curr;
                                                ?>
                                            </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>

                                    <div class="text-center py-2">
                                        <i class="bi bi-arrow-left-right fs-4 text-warning"></i>
                                    </div>

                                    <div class="flex-fill" style="min-width:200px">
                                        <label class="form-label required"><i class="bi bi-currency-dollar"></i> المعادل بالدولار (USD)</label>
                                        <input type="text" class="form-control" name="amount_in_usd" id="amountInUsd"
                                               value="<?php echo $form_data['amount_in_usd'] ? number_format($form_data['amount_in_usd'], 2, '.', '') : ''; ?>"
                                               placeholder="0.00" pattern="[0-9]+(\.[0-9]{1,2})?" title="أدخل مبلغاً صحيحاً أو عشرياً (مثال: 100 أو 100.50)">
                                        <div class="small text-muted mt-2">
                                            <i class="bi bi-info-circle"></i> سعر الصرف الافتراضي:
                                            <strong><span id="defaultRateDisplay">-</span></strong>
                                        </div>
                                    </div>
                                </div>

                                <div class="mt-3 p-3 bg-white rounded-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                                    <span><i class="bi bi-calculator-fill"></i> سعر الصرف المحسوب:</span>
                                    <span class="fw-bold font-monospace text-warning" id="calculatedRate">-</span>
                                </div>

                                <div id="rateWarning" class="mt-2 p-2 small bg-danger bg-opacity-10 text-danger rounded-3 d-none" style="border-right:3px solid var(--danger)">
                                    <i class="bi bi-exclamation-triangle-fill me-1"></i>
                                    <span id="warningMessage"></span>
                                </div>
                            </div>
                        </div>

                        <div class="form-group">
                            <label class="form-label"><i class="bi bi-upc-scan"></i> رقم مرجعي</label>
                            <input type="text" class="form-control" name="reference_number"
                                   value="<?php echo htmlspecialchars($form_data['reference_number']); ?>"
                                   placeholder="رقم الحوالة / الشيك (اختياري)">
                        </div>

                        <div class="form-group">
                            <label class="form-label"><i class="bi bi-chat-text"></i> ملاحظات</label>
                            <textarea class="form-control" name="notes" rows="2"
                                      placeholder="ملاحظات إضافية (اختياري)"><?php echo htmlspecialchars($form_data['notes']); ?></textarea>
                        </div>

                        <div class="form-group">
                            <label class="form-check">
                                <input type="checkbox" class="form-check-input" name="is_fully_paid" value="1"
                                       <?php echo $form_data['is_fully_paid'] ? 'checked' : ''; ?>>
                                <span class="form-check-label">
                                    <i class="bi bi-check-circle-fill text-success"></i>
                                    تم سداد الفاتورة بالكامل
                                </span>
                            </label>
                        </div>
                    </div>

                    <div class="d-flex gap-2 mt-4 pt-3 border-top">
                        <button type="button" class="btn btn-light" onclick="window.location.href='data_previous.php'">
                            <i class="bi bi-x-lg"></i> إلغاء
                        </button>
                        <button type="submit" class="btn btn-primary-custom" id="submitBtn">
                            <i class="bi bi-save"></i> حفظ المقبوض السابق
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<script>
const defaultRates = <?php echo json_encode($default_rates); ?>;
let updating = false;
let currentExchangeRate = <?php echo isset($default_rates['USD']) ? $default_rates['USD'] : 1; ?>;

const amountPaidInput = document.getElementById('amountPaid');
const amountInUsdInput = document.getElementById('amountInUsd');
const paidCurrencySelect = document.getElementById('paidCurrency');
const invoiceSelect = document.getElementById('invoiceSelect');
const patientNameInput = document.getElementById('patientName');
const patientNumberInput = document.getElementById('patientNumber');
const patientIdInput = document.getElementById('patientId');
const methodSelect = document.getElementById('methodSelect');
const calculatedRateSpan = document.getElementById('calculatedRate');
const defaultRateDisplaySpan = document.getElementById('defaultRateDisplay');
const rateWarningDiv = document.getElementById('rateWarning');
const warningMessageSpan = document.getElementById('warningMessage');

function formatRate(rate, currency) {
    return currency === 'SYP' ? rate.toFixed(2) : rate.toFixed(4);
}

function displayExchangeRate(rate) {
    const currency = paidCurrencySelect.value;
    const defaultRate = defaultRates[currency] || 1;

    if (calculatedRateSpan) {
        const formattedRate = formatRate(rate, currency);
        calculatedRateSpan.innerHTML = `1 ${currency} = ${formattedRate} USD`;

        const diffPercent = Math.abs((rate - defaultRate) / defaultRate * 100);
        if (diffPercent > 5 && rateWarningDiv) {
            rateWarningDiv.style.display = 'block';
            warningMessageSpan.innerHTML = `⚠️ سعر الصرف الحالي (${formattedRate}) يختلف عن السعر الافتراضي (${formatRate(defaultRate, currency)}) بنسبة ${diffPercent.toFixed(1)}%`;
            calculatedRateSpan.style.color = '#ffc107';
        } else if (rateWarningDiv) {
            rateWarningDiv.style.display = 'none';
            calculatedRateSpan.style.color = '#28a745';
        }
    }
}

function updateDefaultRateDisplay() {
    const currency = paidCurrencySelect.value;
    const defaultRate = defaultRates[currency] || 1;
    if (defaultRateDisplaySpan) {
        const formattedRate = formatRate(defaultRate, currency);
        defaultRateDisplaySpan.innerHTML = `1 ${currency} = ${formattedRate} USD`;
    }
}

function updateExchangeRateFromFields() {
    const amountPaid = parseFloat(amountPaidInput.value);
    const amountInUsd = parseFloat(amountInUsdInput.value);

    if (!isNaN(amountPaid) && amountPaid > 0 && !isNaN(amountInUsd) && amountInUsd > 0) {
        const newRate = amountPaid / amountInUsd;
        if (newRate > 0 && Math.abs(newRate - currentExchangeRate) > 0.0001) {
            currentExchangeRate = newRate;
            displayExchangeRate(currentExchangeRate);
            return true;
        }
    }
    return false;
}

function calculateUsdFromAmount() {
    const amountPaid = parseFloat(amountPaidInput.value);
    if (!isNaN(amountPaid) && amountPaid > 0 && currentExchangeRate > 0) {
        const usdValue = amountPaid / currentExchangeRate;
        amountInUsdInput.value = usdValue.toFixed(2);
    } else if (amountPaid === 0 || isNaN(amountPaid)) {
        amountInUsdInput.value = '';
    }
}

function calculateAmountFromUsd() {
    const amountInUsd = parseFloat(amountInUsdInput.value);
    if (!isNaN(amountInUsd) && amountInUsd > 0 && currentExchangeRate > 0) {
        const amountValue = amountInUsd * currentExchangeRate;
        amountPaidInput.value = amountValue.toFixed(2);
    } else if (amountInUsd === 0 || isNaN(amountInUsd)) {
        amountPaidInput.value = '';
    }
}

function onAmountChange() {
    if (updating) return;
    updating = true;

    const amountPaid = parseFloat(amountPaidInput.value);
    if (!isNaN(amountPaid) && amountPaid > 0) {
        calculateUsdFromAmount();
        updateExchangeRateFromFields();
    }

    updating = false;
}

function onUsdChange() {
    if (updating) return;
    updating = true;

    const amountInUsd = parseFloat(amountInUsdInput.value);
    if (!isNaN(amountInUsd) && amountInUsd > 0) {
        const rateUpdated = updateExchangeRateFromFields();
        if (rateUpdated) {
            calculateAmountFromUsd();
        }
    }

    updating = false;
}

function onCurrencyChange() {
    if (updating) return;
    updating = true;

    const currency = paidCurrencySelect.value;
    const defaultRate = defaultRates[currency] || 1;

    currentExchangeRate = defaultRate;
    displayExchangeRate(currentExchangeRate);
    updateDefaultRateDisplay();

    updating = false;
}

function updateInvoiceInfo() {
    const selectedOption = invoiceSelect.options[invoiceSelect.selectedIndex];

    if (invoiceSelect.value != '0') {
        const patientFullName = selectedOption.getAttribute('data-patient-name');
        const patientNum = selectedOption.getAttribute('data-patient-number');
        const pId = selectedOption.getAttribute('data-patient-id');
        const remaining = parseFloat(selectedOption.getAttribute('data-remaining'));

        if (patientFullName) {
            patientNameInput.value = patientFullName;
            patientNameInput.readOnly = true;
        } else {
            patientNameInput.readOnly = false;
        }

        if (patientNum) patientNumberInput.value = patientNum;
        if (pId) patientIdInput.value = pId;

        amountInUsdInput.placeholder = `المتبقي ${remaining.toFixed(2)} USD`;
    } else {
        patientNameInput.readOnly = false;
        patientIdInput.value = 0;
        amountInUsdInput.placeholder = '0.00';
    }
}

if (amountPaidInput) amountPaidInput.addEventListener('input', onAmountChange);
if (amountInUsdInput) amountInUsdInput.addEventListener('input', onUsdChange);
if (paidCurrencySelect) paidCurrencySelect.addEventListener('change', onCurrencyChange);
if (invoiceSelect) invoiceSelect.addEventListener('change', updateInvoiceInfo);

document.getElementById('receiptForm')?.addEventListener('submit', function(e) {
    const amountPaid = parseFloat(amountPaidInput?.value);
    const amountInUsd = parseFloat(amountInUsdInput?.value);
    const methodId = methodSelect?.value;
    const patientName = patientNameInput?.value.trim();

    if (isNaN(amountPaid) || amountPaid <= 0) {
        e.preventDefault();
        Swal.fire({ icon: 'error', title: 'خطأ', text: 'يرجى إدخال مبلغ صحيح أكبر من صفر', confirmButtonColor: '#28a745' });
        return false;
    }

    if (isNaN(amountInUsd) || amountInUsd <= 0) {
        e.preventDefault();
        Swal.fire({ icon: 'error', title: 'خطأ', text: 'يرجى إدخال المعادل بالدولار', confirmButtonColor: '#28a745' });
        return false;
    }

    if (!methodId) {
        e.preventDefault();
        Swal.fire({ icon: 'error', title: 'خطأ', text: 'يرجى اختيار طريقة الدفع', confirmButtonColor: '#28a745' });
        return false;
    }

    if (!patientName) {
        e.preventDefault();
        Swal.fire({ icon: 'error', title: 'خطأ', text: 'يرجى إدخال اسم المريض', confirmButtonColor: '#28a745' });
        return false;
    }

    const submitBtn = document.getElementById('submitBtn');
    submitBtn.disabled = true;
    submitBtn.innerHTML = '<span class="loading-spinner"></span> جاري الحفظ...';
});

document.addEventListener('DOMContentLoaded', function() {
    updateDefaultRateDisplay();
    displayExchangeRate(currentExchangeRate);
    updateInvoiceInfo();

    const amountPaidVal = parseFloat(amountPaidInput?.value);
    const amountInUsdVal = parseFloat(amountInUsdInput?.value);

    if (!isNaN(amountPaidVal) && amountPaidVal > 0) {
        onAmountChange();
    } else if (!isNaN(amountInUsdVal) && amountInUsdVal > 0) {
        onUsdChange();
    }

    // ==== Patient Autocomplete ====
    const $patientNameInput = document.getElementById('patientName');
    const $resultsBox = document.getElementById('patientSearchResults');
    const $patientIdInput = document.getElementById('patientId');
    const $patientNumberInput = document.getElementById('patientNumber');
    const $invoiceSelect = document.getElementById('invoiceSelect');

    if ($patientNameInput && $resultsBox) {
        let searchTimer = null;

        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        }

        function renderResults(patients) {
            $resultsBox.innerHTML = '';
            if (!patients.length) {
                $resultsBox.innerHTML = '<div class="patient-search-empty">لا توجد نتائج مطابقة</div>';
                $resultsBox.classList.add('show');
                return;
            }
            patients.forEach(function(p) {
                const $item = document.createElement('div');
                $item.className = 'patient-search-item';
                $item.innerHTML = '<div class="psi-name">' + escapeHtml(p.label) + '</div>' +
                                  '<div class="psi-num"><i class="fas fa-id-card me-1"></i>' + escapeHtml(p.patient_number) + '</div>';
                $item.addEventListener('click', function() {
                    selectPatient(p);
                });
                $resultsBox.appendChild($item);
            });
            $resultsBox.classList.add('show');
        }

        function selectPatient(patient) {
            // Fill patient info
            $patientIdInput.value = patient.id;
            $patientNameInput.value = patient.value;
            $patientNumberInput.value = patient.patient_number;

            // Filter invoices for this patient
            filterInvoicesByPatient(patient.id);

            // Hide results
            $resultsBox.classList.remove('show');
            $resultsBox.innerHTML = '';
        }

        function filterInvoicesByPatient(patientId) {
            if (!$invoiceSelect) return;

            const originalOptions = Array.from($invoiceSelect.options);
            // Keep the first option (-- بدون فاتورة --)
            $invoiceSelect.innerHTML = '';
            const firstOption = originalOptions[0];
            $invoiceSelect.appendChild(firstOption.cloneNode(true));

            originalOptions.slice(1).forEach(function(opt) {
                const optPatientId = opt.getAttribute('data-patient-id');
                if (optPatientId && parseInt(optPatientId) === parseInt(patientId)) {
                    $invoiceSelect.appendChild(opt.cloneNode(true));
                }
            });
        }

        $patientNameInput.addEventListener('input', function() {
            clearTimeout(searchTimer);
            const query = this.value.trim();
            if (query.length < 2) {
                $resultsBox.classList.remove('show');
                $resultsBox.innerHTML = '';
                return;
            }

            searchTimer = setTimeout(function() {
                fetch(BASE_URL + '/pages/appointments/appointments.php?action=search_patients&term=' + encodeURIComponent(query), {
                    headers: { 'X-CSRF-Token': window.csrfToken || '' }
                })
                .then(function(r) { return r.json(); })
                .then(function(data) {
                    if (data && data.error) {
                        $resultsBox.classList.remove('show');
                        $resultsBox.innerHTML = '';
                        return;
                    }
                    renderResults(Array.isArray(data) ? data : []);
                })
                .catch(function() {
                    $resultsBox.classList.remove('show');
                    $resultsBox.innerHTML = '';
                });
            }, 250);
        });

        // Hide results when clicking outside
        document.addEventListener('click', function(e) {
            if (!$patientNameInput.contains(e.target) && !$resultsBox.contains(e.target)) {
                $resultsBox.classList.remove('show');
            }
        });

        // Escape key hides results
        $patientNameInput.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') {
                $resultsBox.classList.remove('show');
                $patientNameInput.blur();
            }
        });

        // Reset invoices when patient field is cleared
        $patientNameInput.addEventListener('input', function() {
            if (!this.value.trim()) {
                resetInvoicesToAll();
            }
        });

        function resetInvoicesToAll() {
            if (!$invoiceSelect) return;
            const originalOptions = Array.from($invoiceSelect.options);
            $invoiceSelect.innerHTML = '';
            originalOptions.forEach(function(opt) {
                $invoiceSelect.appendChild(opt.cloneNode(true));
            });
            // Clear hidden patient_id
            $patientIdInput.value = 0;
            $patientNumberInput.value = '';
            $patientNameInput.readOnly = false;
        }
    }
});
</script>

<?php include '../../includes/footer.php'; ob_end_flush(); ?>
</body>
</html>
