<?php
/**
 * صفحة تعديل الإيصال - ClinicFlow System
 * الإصدار: 2.2.0
 * التعديل: إلغاء التعديل التلقائي للمبالغ مع الاحتفاظ بالتحقق من المبلغ المتبقي
 */

if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

checkPermission('Receivables', 'allow_edit');

$receipt_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($receipt_id <= 0) {
    showMessage('danger', 'معرف الإيصال غير صحيح.', 'receivables.php');
    exit;
}

// ==================== دوال مساعدة ====================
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

function getPaymentMethods($pdo) {
    $methods = [];
    try {
        $stmt = $pdo->query("
            SELECT id, method_code, method_name_ar, method_icon, method_color 
            FROM payment_methods 
            WHERE is_active = 1 
            ORDER BY sort_order
        ");
        $methods = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("خطأ في جلب طرق قبض: " . $e->getMessage());
    }
    return $methods;
}

// ==================== جلب بيانات الإيصال ====================
$receipt = null;
$original_receipt = null;

try {
    $stmt = $pdo->prepare("
        SELECT 
            r.*,
            i.id as invoice_id, i.invoice_number, i.total_amount, 
            i.paid_amount as invoice_paid, i.remaining_amount as invoice_remaining,
            i.currency as invoice_currency, i.status as invoice_status,
            p.id as patient_id, p.first_name, p.father_name, p.last_name, 
            p.patient_number, p.phone, p.mobile,
            pm.method_name_ar, pm.method_code, pm.method_icon, pm.method_color
        FROM receivables r
        LEFT JOIN invoices i ON r.invoice_id = i.id
        LEFT JOIN patients p ON r.patient_id = p.id
        LEFT JOIN payment_methods pm ON r.method_id = pm.id
        WHERE r.id = ? AND r.deleted_at IS NULL
    ");
    $stmt->execute([$receipt_id]);
    $receipt = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$receipt) {
        showMessage('danger', 'الإيصال غير موجود أو تم حذفه.', 'receivables.php');
        exit;
    }
    
    $original_receipt = $receipt;
    
} catch (PDOException $e) {
    error_log("Error fetching receipt: " . $e->getMessage());
    showMessage('danger', 'حدث خطأ في جلب بيانات الإيصال.', 'receivables.php');
    exit;
}

// منع تعديل الإيصالات الملغاة أو المستردة
if ($receipt['status'] != 'COMPLETED' || ($receipt['transaction_type'] ?? '') === 'EXCHANGE_OUT') {
    showMessage('warning', 'لا يمكن تعديل الإيصالات الملغاة أو المستردة.', 'view.php?id=' . $receipt_id);
    exit;
}

// منع التعديل بعد الطباعة — مدير النظام فقط (ADMIN / SUPER_ADMIN) يستطيع التعديل
if (receiptLockedByPrint($receipt)) {
    showMessage('warning', 'لا يمكن تعديل الإيصال بعد طباعته — مدير النظام فقط يمكنه التعديل.', 'view.php?id=' . $receipt_id);
    exit;
}

// ==================== جلب البيانات الأخرى ====================
$default_rates = getDefaultExchangeRates($pdo);
$currencies = array_keys($default_rates);
$payment_methods = getPaymentMethods($pdo);

// جلب الفواتير غير المسددة (باستثناء الفاتورة الحالية إن وجدت)
$invoices = [];
try {
    $sql = "
        SELECT i.id, i.invoice_number, i.total_amount, 
               i.remaining_amount, i.currency, i.patient_id,
               CONCAT(p.first_name, ' ', IFNULL(p.father_name, ''), ' ', p.last_name) as patient_name,
               p.patient_number
        FROM invoices i
        JOIN patients p ON i.patient_id = p.id
        WHERE i.status != 'PAID' AND i.status != 'CANCELLED' AND i.deleted_at IS NULL
    ";
    if ($receipt['invoice_id']) {
        $sql .= " AND i.id != " . (int)$receipt['invoice_id'];
    }
    $sql .= " ORDER BY i.invoice_date DESC LIMIT 200";
    
    $stmt = $pdo->query($sql);
    $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    error_log("Error fetching invoices: " . $e->getMessage());
}

$clinic_info = getClinicInfo($pdo);

// ==================== معالجة النموذج ====================
$errors = [];
$form_data = [
    'invoice_id' => $receipt['invoice_id'] ?? 0,
    'patient_id' => $receipt['patient_id'],
    'patient_name' => trim(($receipt['first_name'] ?? '') . ' ' . ($receipt['father_name'] ?? '') . ' ' . ($receipt['last_name'] ?? '')),
    'patient_number' => $receipt['patient_number'] ?? '',
    'amount_paid' => $receipt['amount_paid'],
    'paid_currency' => $receipt['paid_currency'],
    'amount_in_usd' => $receipt['amount_in_usd'],
    'method_id' => $receipt['method_id'],
    'payment_date' => $receipt['payment_date'],
    'reference_number' => $receipt['reference_number'] ?? '',
    'notes' => $receipt['notes'] ?? '',
    'is_fully_paid' => $receipt['is_fully_paid']
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !verifyCSRFToken($_POST['csrf_token'])) {
        $errors[] = "طلب غير صالح. يرجى تحديث الصفحة والمحاولة مرة أخرى.";
    } else {
        // جلب البيانات
        $form_data['invoice_id'] = isset($_POST['invoice_id']) ? (int)$_POST['invoice_id'] : 0;
        $form_data['patient_id'] = isset($_POST['patient_id']) ? (int)$_POST['patient_id'] : 0;
        $form_data['patient_name'] = isset($_POST['patient_name']) ? trim($_POST['patient_name']) : '';
        $form_data['patient_number'] = isset($_POST['patient_number']) ? trim($_POST['patient_number']) : '';
        
        // معالجة المبالغ كأعداد عشرية مع التقريب لمنزلتين
        $form_data['amount_paid'] = isset($_POST['amount_paid']) ? round((float)$_POST['amount_paid'], 2) : 0;
        $form_data['paid_currency'] = isset($_POST['paid_currency']) ? $_POST['paid_currency'] : 'USD';
        $form_data['amount_in_usd'] = isset($_POST['amount_in_usd']) ? round((float)$_POST['amount_in_usd'], 2) : 0;
        $form_data['method_id'] = isset($_POST['method_id']) ? (int)$_POST['method_id'] : 0;
        $form_data['payment_date'] = isset($_POST['payment_date']) ? $_POST['payment_date'] : date('Y-m-d');
        $form_data['reference_number'] = isset($_POST['reference_number']) ? trim($_POST['reference_number']) : '';
        $form_data['notes'] = isset($_POST['notes']) ? trim($_POST['notes']) : '';
        $form_data['is_fully_paid'] = isset($_POST['is_fully_paid']) ? 1 : 0;
        
        // حساب سعر الصرف
        $exchange_rate = null;
        if ($form_data['amount_paid'] > 0 && $form_data['amount_in_usd'] > 0) {
            $exchange_rate = $form_data['amount_paid'] / $form_data['amount_in_usd'];
            $exchange_rate = round($exchange_rate, 6);
        } elseif ($form_data['amount_paid'] > 0 && $form_data['amount_in_usd'] == 0) {
            $default_rate = isset($default_rates[$form_data['paid_currency']]) ? $default_rates[$form_data['paid_currency']] : 1;
            $form_data['amount_in_usd'] = round($form_data['amount_paid'] / $default_rate, 2);
            $exchange_rate = $default_rate;
        } elseif ($form_data['amount_in_usd'] > 0 && $form_data['amount_paid'] == 0) {
            $default_rate = isset($default_rates[$form_data['paid_currency']]) ? $default_rates[$form_data['paid_currency']] : 1;
            $form_data['amount_paid'] = round($form_data['amount_in_usd'] * $default_rate, 2);
            $exchange_rate = $default_rate;
        } else {
            $errors[] = "يرجى إدخال المبلغ المدفوع أو المعادل بالدولار.";
        }
        
        $invoice_data = null;
        $old_invoice_id = $receipt['invoice_id'];
        $invoice_changed = ($form_data['invoice_id'] != $old_invoice_id);
        
        if ($form_data['invoice_id'] > 0) {
            try {
                $stmt = $pdo->prepare("
                    SELECT i.*, p.first_name, p.father_name, p.last_name, p.patient_number
                    FROM invoices i
                    JOIN patients p ON i.patient_id = p.id
                    WHERE i.id = ?
                ");
                $stmt->execute([$form_data['invoice_id']]);
                $invoice_data = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($invoice_data) {
                    $form_data['patient_id'] = $invoice_data['patient_id'];
                    $form_data['patient_name'] = trim($invoice_data['first_name'] . ' ' . ($invoice_data['father_name'] ?? '') . ' ' . $invoice_data['last_name']);
                    $form_data['patient_number'] = $invoice_data['patient_number'];
                    
                    // حساب المبلغ المتبقي بعد قبضات الأخرى (باستثناء هذا الإيصال)
                    $stmt = $pdo->prepare("
                        SELECT COALESCE(SUM(amount_in_usd), 0) as other_payments
                        FROM receivables
                        WHERE invoice_id = ? AND id != ? AND deleted_at IS NULL AND status = 'COMPLETED'
                    ");
                    $stmt->execute([$form_data['invoice_id'], $receipt_id]);
                    $other_payments = $stmt->fetch(PDO::FETCH_ASSOC)['other_payments'];
                    
                    $max_allowed = $invoice_data['total_amount'] - $other_payments;
                    
                    // السماح بقبض الزائد: يقتطع للفاتورة والفائض يسجل كمرتجع
                    $form_data['surplus_usd'] = 0;
                    $form_data['receipt_usd'] = $form_data['amount_in_usd'];
                    if ($form_data['amount_in_usd'] > $max_allowed && $max_allowed > 0) {
                        $form_data['receipt_usd'] = $max_allowed;
                        $form_data['surplus_usd'] = $form_data['amount_in_usd'] - $max_allowed;
                    }
                } else {
                    $errors[] = "الفاتورة غير موجودة";
                }
            } catch (PDOException $e) {
                $errors[] = "حدث خطأ في جلب بيانات الفاتورة";
                error_log("Error fetching invoice: " . $e->getMessage());
            }
        }
        
        if (empty($form_data['patient_name'])) {
            $errors[] = "يرجى إدخال اسم المريض";
        }
        
        if ($form_data['amount_in_usd'] <= 0) {
            $errors[] = "يرجى إدخال مبلغ صحيح أكبر من صفر";
        }
        
        if ($form_data['method_id'] == 0) {
            $errors[] = "يرجى اختيار طريقة قبض";
        }
        
        if (empty($errors)) {
            // توليد رقم سند المرتجع و batch_id قبل بدء المعاملة (generateInvoiceNumber يستخدم DDL)
            $preGenSurplusNumber = ($form_data['surplus_usd'] ?? 0) > 0 ? generateInvoiceNumber($pdo, 'receipts', 'EXC') : null;
            $batch_id = generateBatchId();
            try {
                $pdo->beginTransaction();
                
                // تحديث سجل المقبوضات
                $stmt = $pdo->prepare("
                    UPDATE receivables 
                    SET invoice_id = ?,
                        patient_id = ?,
                        amount_paid = ?,
                        paid_currency = ?,
                        amount_in_usd = ?,
                        exchange_rate = ?,
                        method_id = ?,
                        payment_date = ?,
                        reference_number = ?,
                        notes = ?,
                        is_fully_paid = ?,
                        updated_by = ?,
                        updated_at = NOW()
                    WHERE id = ?
                ");
                
                $stmt->execute([
                    $form_data['invoice_id'] > 0 ? $form_data['invoice_id'] : null,
                    $form_data['patient_id'],
                    $form_data['amount_paid'],
                    $form_data['paid_currency'],
                    $form_data['receipt_usd'],
                    $exchange_rate,
                    $form_data['method_id'],
                    $form_data['payment_date'],
                    $form_data['reference_number'] ?: null,
                    $form_data['notes'] ?: null,
                    $form_data['is_fully_paid'],
                    $_SESSION['user_id'],
                    $receipt_id
                ]);
                
                // تحديث الفاتورة القديمة (إن وجدت)
                if ($old_invoice_id) {
                    // جلب total_amount للفاتورة القديمة
                    $stmt = $pdo->prepare("SELECT total_amount FROM invoices WHERE id = ?");
                    $stmt->execute([$old_invoice_id]);
                    $old_invoice_total = $stmt->fetchColumn();
                    
                    if ($old_invoice_total !== false) {
                        $stmt = $pdo->prepare("
                            SELECT COALESCE(SUM(amount_in_usd), 0) as total_paid
                            FROM receivables
                            WHERE invoice_id = ? AND id != ? AND deleted_at IS NULL AND status = 'COMPLETED' AND transaction_type = 'PAYMENT'
                        ");
                        $stmt->execute([$old_invoice_id, $receipt_id]);
                        $new_total_paid = $stmt->fetch(PDO::FETCH_ASSOC)['total_paid'];
                        
                        $new_remaining = $old_invoice_total - $new_total_paid;
                        $new_status = $new_remaining <= 0 ? 'PAID' : ($new_total_paid > 0 ? 'PARTIAL' : 'ISSUED');
                        
                        $stmt = $pdo->prepare("
                            UPDATE invoices 
                            SET paid_amount = ?,
                                remaining_amount = ?,
                                status = ?,
                                updated_at = NOW()
                            WHERE id = ?
                        ");
                        $stmt->execute([$new_total_paid, max(0, $new_remaining), $new_status, $old_invoice_id]);
                        clampInvoiceAmounts($pdo, $old_invoice_id);
                    }
                }
                
                // تحديث الفاتورة الجديدة (إن وجدت ومختلفة)
                if ($form_data['invoice_id'] > 0 && $invoice_data) {
                    $stmt = $pdo->prepare("
                        SELECT COALESCE(SUM(amount_in_usd), 0) as total_paid
                        FROM receivables
                        WHERE invoice_id = ? AND deleted_at IS NULL AND status = 'COMPLETED' AND transaction_type = 'PAYMENT'
                    ");
                    $stmt->execute([$form_data['invoice_id']]);
                    $new_total_paid = $stmt->fetch(PDO::FETCH_ASSOC)['total_paid'];
                    
                    $new_remaining = $invoice_data['total_amount'] - $new_total_paid;
                    $new_status = $new_remaining <= 0 ? 'PAID' : ($new_total_paid > 0 ? 'PARTIAL' : 'ISSUED');
                    
                    $stmt = $pdo->prepare("
                        UPDATE invoices 
                        SET paid_amount = ?,
                            remaining_amount = ?,
                            status = ?,
                            updated_at = NOW()
                        WHERE id = ?
                    ");
                        $stmt->execute([$new_total_paid, max(0, $new_remaining), $new_status, $form_data['invoice_id']]);
                        clampInvoiceAmounts($pdo, $form_data['invoice_id']);
                }
                
                // إنشاء سند مرتجع إذا كان هناك فائض
                if ($form_data['surplus_usd'] > 0) {
                    $refNumber = $preGenSurplusNumber;
                    $refAmt = floatval($_POST['refund_amount'] ?? 0);
                    $refCurrency = $_POST['refund_currency'] ?? $form_data['paid_currency'];
                    $refRate = floatval($_POST['refund_rate'] ?? $exchange_rate);
                    if ($refAmt <= 0) $refAmt = $form_data['surplus_usd'];
                    
$stmt = $pdo->prepare("
                        INSERT INTO receivables (
                            receipt_number, batch_id, invoice_id, patient_id, amount_paid, paid_currency, 
                            amount_in_usd, exchange_rate, method_id, payment_date, 
                            reference_number, notes, status, transaction_type, target_currency, created_by, updated_by, created_at
                        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), ?, ?, 'COMPLETED', 'EXCHANGE_OUT', ?, ?, ?, NOW())
                    ");
                    $stmt->execute([
                        $refNumber,
                        $batch_id,
                        $form_data['invoice_id'] > 0 ? $form_data['invoice_id'] : null,
                        $form_data['patient_id'],
                        $refAmt,
                        $refCurrency,
                        $form_data['surplus_usd'],
                        $refRate,
                        $form_data['method_id'],
                        null,
                        "مرتجع من فائض سند القبض " . $original_receipt['receipt_number'],
                        $refCurrency,
                        $_SESSION['user_id'],
                        $_SESSION['user_id']
                    ]);
                }
                
                // تسجيل عملية التدقيق مع كل حقل تغيّر (القيمة القديمة والجديدة)
                $auditOld = [
                    'invoice_id' => $original_receipt['invoice_id'],
                    'patient_id' => $original_receipt['patient_id'],
                    'amount_paid' => round((float)$original_receipt['amount_paid'], 2),
                    'paid_currency' => $original_receipt['paid_currency'],
                    'amount_in_usd' => round((float)$original_receipt['amount_in_usd'], 2),
                    'exchange_rate' => round((float)$original_receipt['exchange_rate'], 6),
                    'method_id' => $original_receipt['method_id'],
                    'payment_date' => $original_receipt['payment_date'],
                    'reference_number' => $original_receipt['reference_number'],
                    'notes' => $original_receipt['notes'],
                    'is_fully_paid' => $original_receipt['is_fully_paid'],
                ];
                $auditNew = [
                    'invoice_id' => $form_data['invoice_id'] > 0 ? $form_data['invoice_id'] : null,
                    'patient_id' => $form_data['patient_id'],
                    'amount_paid' => $form_data['amount_paid'],
                    'paid_currency' => $form_data['paid_currency'],
                    'amount_in_usd' => $form_data['receipt_usd'],
                    'exchange_rate' => $exchange_rate,
                    'method_id' => $form_data['method_id'],
                    'payment_date' => $form_data['payment_date'],
                    'reference_number' => $form_data['reference_number'] ?: null,
                    'notes' => $form_data['notes'] ?: null,
                    'is_fully_paid' => $form_data['is_fully_paid'],
                ];
                list($auditOld, $auditNew) = receiptChangedFields($auditOld, $auditNew);
                logAudit($pdo, 'UPDATE', 'receivables', $receipt_id, $auditOld, $auditNew);
                
                $pdo->commit();
                
                // إشعار الطبيب
                if ($form_data['invoice_id'] > 0) {
                    notifyDoctorReceivable($pdo, $form_data['invoice_id'], $receipt['receipt_number'], 'edit', $form_data);
                }
                
                $_SESSION['success'] = "تم تعديل الإيصال بنجاح.";
                header("Location: view.php?id=" . $receipt_id . "&success=1");
                exit;
                
            } catch (PDOException $e) {
                $pdo->rollBack();
                $errors[] = "حدث خطأ في حفظ التعديلات: ";
                error_log("Error updating receipt: " . $e->getMessage());
            }
        }
    }
}

$csrf_token = generateCSRFToken();
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, user-scalable=yes">
    <meta name="theme-color" content="#ffc107">
    <title>تعديل الإيصال | <?php echo htmlspecialchars($clinic_info['name_ar'] ?? 'ClinicFlow'); ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@300;400;500;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    
    <style>
        .form-container { max-width: 880px; margin: 0 auto; }

        .form-card.role-card.card-item {
            border: none;
            border-radius: 16px;
            box-shadow: 0 10px 35px rgba(31, 41, 55, .10);
            overflow: hidden;
        }
        .card-item-body { padding: 1.85rem; }

        .section-title {
            display: flex;
            align-items: center;
            gap: .4rem;
            padding: .55rem .8rem;
            margin-bottom: 1.1rem;
            background: linear-gradient(90deg, rgba(139, 92, 246, .12), rgba(139, 92, 246, 0));
            border-right: 4px solid var(--primary, #8b5cf6);
            border-radius: 8px;
            font-size: 1.05rem;
        }
        .section-title i { color: var(--primary, #8b5cf6); }

        .orig-info {
            background: linear-gradient(90deg, #fff8e6, #fffdf6);
            border: 1px solid #ffe08a;
            border-right: 4px solid #ffc107;
            border-radius: 12px;
        }
        .orig-info strong { font-size: 1.05rem; }

        .form-card .form-control,
        .form-card .form-select {
            border-radius: 10px;
            padding: .55rem .8rem;
            border-color: #e3e6ef;
            transition: border-color .15s, box-shadow .15s;
        }
        .form-card .form-control:focus,
        .form-card .form-select:focus {
            border-color: var(--primary, #8b5cf6);
            box-shadow: 0 0 0 .2rem rgba(139, 92, 246, .15);
        }
        .form-card label.form-label { font-weight: 600; color: #495057; margin-bottom: .35rem; }

        .form-card .card.bg-light {
            border-radius: 14px !important;
            box-shadow: inset 0 0 0 1px rgba(0, 0, 0, .04);
        }
    </style>
</head>
<body>

<?php include '../../includes/header.php'; ?>

<div class="container-fluid py-3">
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-pencil-square me-2"></i> تعديل الإيصال</h2>
                <p class="mb-0 small">رقم الإيصال: <?php echo htmlspecialchars($receipt['receipt_number']); ?></p>
            </div>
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
                
                <!-- المبلغ الأصلي (للعرض فقط) -->
                <div class="orig-info p-3 mb-4 d-flex flex-wrap gap-4">
                    <div>
                        <span class="d-block text-muted small"><i class="bi bi-cash"></i> المبلغ الأصلي</span>
                        <strong><?php echo number_format($receipt['amount_paid'], 2); ?> <?php echo htmlspecialchars($receipt['paid_currency']); ?></strong>
                    </div>
                    <div>
                        <span class="d-block text-muted small"><i class="bi bi-currency-dollar"></i> المعادل الأصلي</span>
                        <strong><?php echo number_format($receipt['amount_in_usd'], 2); ?> USD</strong>
                    </div>
                    <div>
                        <span class="d-block text-muted small"><i class="bi bi-calendar"></i> تاريخ قبض الأصلي</span>
                        <strong><?php echo date('Y/m/d', strtotime($receipt['payment_date'])); ?></strong>
                    </div>
                </div>
                
                <form method="POST" id="receiptForm">
                    <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                    <input type="hidden" name="patient_id" id="patientId" value="<?php echo $form_data['patient_id']; ?>">
                    
                    <h5 class="fw-bold mb-3 section-title"><i class="bi bi-receipt text-success me-2"></i>معلومات الفاتورة</h5>
                    <div class="row g-3 mb-4">
                        <div class="col-12">
                            <label class="form-label"><i class="bi bi-file-text"></i> الفاتورة (اختياري)</label>
                            <select class="form-select" name="invoice_id" id="invoiceSelect">
                                <option value="0">-- بدون فاتورة --</option>
                                <?php if ($receipt['invoice_id']): ?>
                                <option value="<?php echo $receipt['invoice_id']; ?>" 
                                        data-patient-id="<?php echo $receipt['patient_id']; ?>"
                                        data-patient-name="<?php echo htmlspecialchars($form_data['patient_name']); ?>"
                                        data-patient-number="<?php echo htmlspecialchars($receipt['patient_number']); ?>"
                                        data-remaining="<?php echo $receipt['invoice_remaining']; ?>"
                                        data-total="<?php echo $receipt['total_amount']; ?>"
                                        selected>
                                    <?php echo htmlspecialchars($receipt['invoice_number']); ?> - 
                                    <?php echo htmlspecialchars($form_data['patient_name']); ?> - 
                                    المتبقي: <?php echo number_format($receipt['invoice_remaining'], 2); ?> <?php echo htmlspecialchars($receipt['invoice_currency']); ?>
                                </option>
                                <?php endif; ?>
                                <?php foreach ($invoices as $inv): ?>
                                <option value="<?php echo $inv['id']; ?>" 
                                        data-patient-id="<?php echo $inv['patient_id']; ?>"
                                        data-patient-name="<?php echo htmlspecialchars($inv['patient_name']); ?>"
                                        data-patient-number="<?php echo htmlspecialchars($inv['patient_number']); ?>"
                                        data-remaining="<?php echo $inv['remaining_amount']; ?>"
                                        data-total="<?php echo $inv['total_amount']; ?>"
                                        <?php echo $form_data['invoice_id'] == $inv['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($inv['invoice_number']); ?> - 
                                    <?php echo htmlspecialchars($inv['patient_name']); ?> - 
                                    المتبقي: <?php echo number_format($inv['remaining_amount'], 2); ?> <?php echo htmlspecialchars($inv['currency']); ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    
                    <h5 class="fw-bold mb-3 section-title"><i class="bi bi-person-circle text-success me-2"></i>معلومات المريض</h5>
                    <div class="row g-3 mb-4">
                        <div class="col-md-6">
                            <label class="form-label required"><i class="bi bi-person-badge"></i> اسم المريض</label>
                            <input type="text" class="form-control" name="patient_name" id="patientName"
                                   value="<?php echo htmlspecialchars($form_data['patient_name']); ?>"
                                   placeholder="أدخل اسم المريض" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label"><i class="bi bi-folder"></i> رقم الملف</label>
                            <input type="text" class="form-control" name="patient_number" id="patientNumber"
                                   value="<?php echo htmlspecialchars($form_data['patient_number']); ?>"
                                   placeholder="رقم الملف (اختياري)">
                        </div>
                    </div>
                    
                    <h5 class="fw-bold mb-3 section-title"><i class="bi bi-cash-stack text-success me-2"></i>معلومات قبض</h5>
                    <div class="row g-3 mb-4">
                        <div class="col-md-6">
                            <label class="form-label required"><i class="bi bi-credit-card"></i> طريقة قبض</label>
                            <select class="form-select" name="method_id" id="methodSelect" required>
                                <option value="">اختر طريقة قبض</option>
                                <?php foreach ($payment_methods as $pm): ?>
                                <option value="<?php echo $pm['id']; ?>" 
                                        <?php echo $form_data['method_id'] == $pm['id'] ? 'selected' : ''; ?>>
                                    <i class="<?php echo $pm['method_icon'] ?? 'bi-cash'; ?>"></i>
                                    <?php echo htmlspecialchars($pm['method_name_ar']); ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label"><i class="bi bi-calendar"></i> تاريخ قبض</label>
                            <input type="date" class="form-control" name="payment_date"
                                   value="<?php echo htmlspecialchars($form_data['payment_date']); ?>">
                        </div>
                    </div>
                    
                    <!-- تحويل العملة -->
                    <div class="card border-0 bg-light mb-4">
                        <div class="card-body">
                            <div class="fw-bold mb-3">
                                <i class="bi bi-arrow-left-right text-warning"></i>
                                <span> تحويل العملة - تعديل متزامن</span>
                            </div>
                            
                            <div class="row g-3 align-items-end">
                                <div class="col-md-5">
                                    <label class="form-label required"><i class="bi bi-cash"></i> المبلغ المدفوع</label>
                                    <input type="text" class="form-control" name="amount_paid" id="amountPaid"
                                           value="<?php echo $form_data['amount_paid'] ? number_format($form_data['amount_paid'], 2, '.', '') : ''; ?>"
                                           placeholder="0.00" pattern="[0-9]+(\.[0-9]{1,2})?" title="أدخل مبلغاً صحيحاً أو عشرياً (مثال: 100 أو 100.50)">
                                    <select class="form-select mt-2" name="paid_currency" id="paidCurrency">
                                        <?php foreach ($currencies as $curr): ?>
                                        <option value="<?php echo $curr; ?>" 
                                                <?php echo $form_data['paid_currency'] == $curr ? 'selected' : ''; ?>>
                                            <?php
                                            $symbols = ['USD' => '🇺🇸 $', 'EUR' => '🇪🇺 €', 'TRY' => '🇹🇷 ₺', 'SYP' => '🇸🇾 £S', 'GBP' => '🇬🇧 £'];
                                            echo ($symbols[$curr] ?? $curr) . ' - ' . $curr;
                                            ?>
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                
                                <div class="col-md-2 text-center py-2">
                                    <i class="bi bi-arrow-left-right fs-4 text-warning"></i>
                                </div>
                                
                                <div class="col-md-5">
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
                    
                    <!-- قسم المرتجع -->
                    <div id="refundSection" class="mb-4 p-3 bg-warning bg-opacity-10 rounded-3 border border-warning" style="display:none;">
                        <h6 class="text-warning mb-2"><i class="bi bi-arrow-repeat"></i> فائض - سيتم إرجاعه</h6>
                        <div class="row g-2">
                            <div class="col-md-4">
                                <label class="form-label small">مبلغ الإرجاع</label>
                                <input type="number" class="form-control form-control-sm" id="refund_amount" name="refund_amount" step="0.01" min="0" oninput="calcRefundFields()">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small">العملة</label>
                                <select class="form-select form-select-sm" id="refund_currency" name="refund_currency" onchange="onRefundCurrencyChange()">
                                    <?php foreach ($currencies as $c): ?>
                                    <option value="<?= $c ?>"><?= $c ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label small">سعر الصرف</label>
                                <input type="number" class="form-control form-control-sm" id="refund_rate" name="refund_rate" step="0.0001" min="0.0001" value="1.0000" oninput="calcRefundFields()">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small">المعادل USD</label>
                                <span class="fw-bold" id="refund_usd_display">0.00</span>
                            </div>
                        </div>
                    </div>
                    
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label"><i class="bi bi-upc-scan"></i> رقم مرجعي</label>
                            <input type="text" class="form-control" name="reference_number"
                                   value="<?php echo htmlspecialchars($form_data['reference_number']); ?>"
                                   placeholder="رقم الحوالة / الشيك (اختياري)">
                        </div>
                        <div class="col-12">
                            <label class="form-label"><i class="bi bi-chat-text"></i> ملاحظات</label>
                            <textarea class="form-control" name="notes" rows="2"
                                      placeholder="ملاحظات إضافية (اختياري)"><?php echo htmlspecialchars($form_data['notes']); ?></textarea>
                        </div>
                    </div>
                    
                    <div class="form-check mb-4">
                        <input type="checkbox" class="form-check-input" name="is_fully_paid" id="isFullyPaid" value="1"
                               <?php echo $form_data['is_fully_paid'] ? 'checked' : ''; ?>>
                        <label class="form-check-label" for="isFullyPaid">
                            <i class="bi bi-check-circle-fill text-success"></i>
                            تم سداد الفاتورة بالكامل
                        </label>
                    </div>
                    
                    <div class="d-flex gap-2 mt-4 pt-3 border-top">
                        <button type="button" class="btn btn-light" onclick="window.history.back()">
                            <i class="bi bi-x-lg"></i> إلغاء
                        </button>
                        <button type="submit" class="btn btn-primary-custom" id="submitBtn">
                            <i class="bi bi-save"></i> حفظ التعديلات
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
let currentExchangeRate = <?php echo $receipt['exchange_rate'] ?? 1; ?>;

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
            calculatedRateSpan.style.color = '#dc3545';
        } else if (rateWarningDiv) {
            rateWarningDiv.style.display = 'none';
            calculatedRateSpan.style.color = '#856404';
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
    checkRefundSection();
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
    checkRefundSection();
}

function onCurrencyChange() {
    if (updating) return;
    updating = true;
    
    const currency = paidCurrencySelect.value;
    const defaultRate = defaultRates[currency] || 1;
    
    currentExchangeRate = defaultRate;
    displayExchangeRate(currentExchangeRate);
    updateDefaultRateDisplay();
    
    // لا نقوم بإعادة حساب المبالغ تلقائياً عند تغيير العملة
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
        
        if (patientNum) {
            patientNumberInput.value = patientNum;
        }
        
        if (pId) {
            patientIdInput.value = pId;
        }
        
        // عرض المبلغ المتبقي للمستخدم كتذكير (ولكن لا نمنع الإدخال)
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
        Swal.fire({
            icon: 'error',
            title: 'خطأ',
            text: 'يرجى إدخال مبلغ صحيح أكبر من صفر',
            confirmButtonColor: '#ffc107'
        });
        return false;
    }
    
    if (isNaN(amountInUsd) || amountInUsd <= 0) {
        e.preventDefault();
        Swal.fire({
            icon: 'error',
            title: 'خطأ',
            text: 'يرجى إدخال المعادل بالدولار',
            confirmButtonColor: '#ffc107'
        });
        return false;
    }
    
    if (!methodId) {
        e.preventDefault();
        Swal.fire({
            icon: 'error',
            title: 'خطأ',
            text: 'يرجى اختيار طريقة قبض',
            confirmButtonColor: '#ffc107'
        });
        return false;
    }
    
    if (!patientName) {
        e.preventDefault();
        Swal.fire({
            icon: 'error',
            title: 'خطأ',
            text: 'يرجى إدخال اسم المريض',
            confirmButtonColor: '#ffc107'
        });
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
    checkRefundSection();
});

// دوال المرتجع
function getInvoiceRemaining() {
    var selected = invoiceSelect.options[invoiceSelect.selectedIndex];
    if (selected && selected.getAttribute('data-remaining')) {
        return parseFloat(selected.getAttribute('data-remaining')) || 0;
    }
    return 0;
}

function checkRefundSection() {
    var usd = parseFloat(amountInUsdInput.value) || 0;
    var remaining = getInvoiceRemaining();
    var section = document.getElementById('refundSection');
    var surplusSpan = document.getElementById('refund_usd_display');
    
    if (usd > remaining && remaining > 0) {
        var surplus = usd - remaining;
        section.style.display = 'block';
        surplusSpan.innerText = surplus.toFixed(2);
        document.getElementById('refund_amount').value = surplus.toFixed(2);
        onRefundCurrencyChange();
    } else {
        section.style.display = 'none';
    }
}

function calcRefundFields() {
    var refAmt = parseFloat(document.getElementById('refund_amount').value) || 0;
    var refRate = parseFloat(document.getElementById('refund_rate').value) || 1;
    if (refRate > 0) {
        document.getElementById('refund_usd_display').innerText = (refAmt / refRate).toFixed(2);
    }
}

function onRefundCurrencyChange() {
    var currency = document.getElementById('refund_currency').value;
    var surplus = parseFloat(document.getElementById('refund_usd_display').innerText) || 0;
    if (currency === 'USD') {
        document.getElementById('refund_rate').value = '1.0000';
        document.getElementById('refund_amount').value = surplus.toFixed(2);
        return;
    }
    var rate = defaultRates[currency] || 1;
    document.getElementById('refund_rate').value = parseFloat(rate).toFixed(4);
    document.getElementById('refund_amount').value = (surplus * rate).toFixed(2);
}
</script>

<?php include '../../includes/footer.php'; ?>
</body>
</html>