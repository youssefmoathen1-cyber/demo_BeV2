<?php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

checkPermission('receivables', 'allow_add');

/** حاجز أمان: يتم استدعاؤه عند أي خطأ غير متوقّع لإظهار رسالة بدلاً من صفحة بيضاء */
function handleFatalErrorFallback() {
    $error = error_get_last();
    if ($error && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_RECOVERABLE_ERROR])) {
        while (ob_get_level()) ob_end_clean();
        http_response_code(500);
        echo '<!DOCTYPE html><html dir="rtl" lang="ar"><head><meta charset="UTF-8"><title>خطأ داخلي</title>';
        echo '<style>body{background:#f8f9fa;display:flex;align-items:center;justify-content:center;min-height:100vh;font-family:Tajawal,sans-serif;margin:0}';
        echo '.card{background:#fff;border-radius:12px;padding:40px;max-width:500px;text-align:center;box-shadow:0 4px 20px rgba(0,0,0,0.1)}';
        echo 'h2{color:#dc3545;margin:0 0 8px}';
        echo 'p{color:#6c757d;margin:0 0 16px;line-height:1.6}';
        echo '.btn{display:inline-block;padding:8px 24px;background:#28a745;color:#fff;text-decoration:none;border-radius:6px}</style></head>';
        echo '<body><div class="card"><h2>⚠️ حدث خطأ غير متوقع</h2>';
        echo '<p>نأسف للإزعاج، يرجى المحاولة مرة أخرى. إذا استمرت المشكلة، اتصل بالدعم الفني.</p>';
        echo '<a href="javascript:history.back()" class="btn">العودة للصفحة السابقة</a></div></body></html>';
    }
}
register_shutdown_function('handleFatalErrorFallback');

function getDefaultExchangeRates($pdo) {
    // قيم افتراضية للعملات التي قد لا تكون مُدخلة في الجدول
    $rates = ['USD' => 1, 'EUR' => 0.92, 'TRY' => 46.42, 'SYP' => 113.57, 'GBP' => 0.748, 'SAR' => 3.75];
    try {
        // جلب آخر سعر مُسجَّل (آخر صف أُدخل = أعلى id) لكل عملة نشطة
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
        $methods = [
            ['id' => 1, 'method_code' => 'CASH', 'method_name_ar' => 'نقدي', 'method_icon' => 'bi-cash', 'method_color' => '#28a745'],
            ['id' => 2, 'method_code' => 'BANK_TRANSFER', 'method_name_ar' => 'تحويل بنكي', 'method_icon' => 'bi-building', 'method_color' => '#17a2b8'],
        ];
    }
    return $methods;
}

function getUnpaidInvoices($pdo, $patient_id = 0) {
    $invoices = [];
    try {
        $sql = "
            SELECT i.id, i.invoice_number, i.total_amount, 
                   i.remaining_amount, i.currency, i.patient_id,
                   CONCAT(p.first_name, ' ', IFNULL(p.father_name, ''), ' ', p.last_name) as patient_name,
                   p.patient_number
            FROM invoices i
            JOIN patients p ON i.patient_id = p.id
            WHERE i.status != 'CANCELLED'
              AND i.remaining_amount > 0
              AND i.deleted_at IS NULL
        ";
        $params = [];
        if ($patient_id > 0) {
            $sql .= " AND i.patient_id = ?";
            $params[] = $patient_id;
        }
        $sql .= " ORDER BY i.invoice_date DESC LIMIT 200";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("خطأ في جلب الفواتير: " . $e->getMessage());
    }
    return $invoices;
}

function getCurrenciesWithSymbol($pdo) {
    $currencies = [];
    try {
        $stmt = $pdo->query("
            SELECT currency_code, currency_name_ar, currency_symbol 
            FROM currencies 
            WHERE is_active = 1 
            ORDER BY is_primary DESC, currency_code
        ");
        $currencies = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("خطأ في جلب العملات: " . $e->getMessage());
        $currencies = [
            ['currency_code' => 'USD', 'currency_name_ar' => 'الدولار الأمريكي', 'currency_symbol' => '$'],
            ['currency_code' => 'TRY', 'currency_name_ar' => 'الليرة التركية', 'currency_symbol' => '₺'],
            ['currency_code' => 'SYP', 'currency_name_ar' => 'الليرة السورية', 'currency_symbol' => '£S'],
        ];
    }
    return $currencies;
}

// ============================================
// نقاط AJAX (بحث المريض + فواتيره غير المسددة)
// ============================================
if (isset($_GET['action']) && $_GET['action'] === 'search_patients') {
    header('Content-Type: application/json; charset=utf-8');
    $term = trim($_GET['term'] ?? '');
    if (strlen($term) < 2) { echo json_encode([]); exit; }
    try {
        $nameSearch = buildWordSearchConditions($term, ['first_name', 'father_name', 'last_name']);
        $sql = "SELECT id, first_name, father_name, last_name, patient_number
                FROM patients
                WHERE deleted_at IS NULL
                AND ({$nameSearch['conditions']} OR patient_number LIKE :search)
                ORDER BY first_name, last_name
                LIMIT 20";
        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':search', '%' . $term . '%', PDO::PARAM_STR);
        foreach ($nameSearch['params'] as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->execute();
        $results = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $fullName = trim($p['first_name'] . ' ' . ($p['father_name'] ?? '') . ' ' . $p['last_name']);
            $results[] = [
                'id' => (int)$p['id'],
                'label' => $fullName . ' - ' . $p['patient_number'],
                'value' => $fullName,
                'patient_number' => $p['patient_number']
            ];
        }
        echo json_encode($results);
    } catch (Exception $e) {
        error_log("Error searching patients (receivables): " . $e->getMessage());
        echo json_encode(['error' => 'حدث خطأ أثناء البحث']);
    }
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'patient_invoices') {
    header('Content-Type: application/json; charset=utf-8');
    $pid = (int)($_GET['patient_id'] ?? 0);
    if ($pid <= 0) { echo json_encode(['invoices' => [], 'advance_credit' => 0]); exit; }
    try {
        $stmt = $pdo->prepare("
            SELECT id, invoice_number, invoice_date, total_amount, remaining_amount, currency
            FROM invoices
            WHERE patient_id = ?
              AND status != 'CANCELLED'
              AND remaining_amount > 0
              AND deleted_at IS NULL
            ORDER BY invoice_date ASC, id ASC
        ");
        $stmt->execute([$pid]);
        $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // جلب رصيد قبضات تحت الحساب (advance credit)
        $advanceCredit = 0;
        $stmt = $pdo->prepare("
            SELECT COALESCE(SUM(remaining_usd), 0) as total_credit
            FROM patient_credits
            WHERE patient_id = ? AND deleted_at IS NULL AND status IN ('ACTIVE', 'PARTIAL')
        ");
        $stmt->execute([$pid]);
        $creditRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($creditRow) $advanceCredit = (float)$creditRow['total_credit'];

        echo json_encode(['invoices' => $invoices, 'advance_credit' => $advanceCredit]);
    } catch (Exception $e) {
        error_log("Error fetching patient invoices (receivables): " . $e->getMessage());
        echo json_encode(['error' => 'حدث خطأ أثناء جلب الفواتير']);
    }
    exit;
}

$selected_invoice_id = isset($_GET['invoice_id']) ? (int)$_GET['invoice_id'] : 0;
$get_invoice_data = null;

if ($selected_invoice_id > 0) {
    try {
        $stmt = $pdo->prepare("
            SELECT i.*, p.first_name, p.father_name, p.last_name, p.patient_number
            FROM invoices i
            JOIN patients p ON i.patient_id = p.id
            WHERE i.id = ?
        ");
        $stmt->execute([$selected_invoice_id]);
        $get_invoice_data = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error fetching invoice from GET: " . $e->getMessage());
    }
}

$invoice_patient_id = $get_invoice_data ? (int)$get_invoice_data['patient_id'] : 0;

$get_patient_data = null;
$get_patient_id = isset($_GET['patient_id']) ? (int)$_GET['patient_id'] : 0;
if ($get_patient_id > 0 && !$get_invoice_data) {
    try {
        $stmt = $pdo->prepare("
            SELECT id, first_name, father_name, last_name, patient_number
            FROM patients
            WHERE id = ? AND deleted_at IS NULL
        ");
        $stmt->execute([$get_patient_id]);
        $get_patient_data = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error fetching patient from GET: " . $e->getMessage());
    }
}
if ($get_patient_data) {
    $invoice_patient_id = (int)$get_patient_data['id'];
}

$default_rates = getDefaultExchangeRates($pdo);
$currencies = getCurrenciesWithSymbol($pdo);
$currency_codes = array_column($currencies, 'currency_code');
$payment_methods = getPaymentMethods($pdo);
$invoices = getUnpaidInvoices($pdo, $invoice_patient_id);
$clinic_info = getClinicInfo($pdo);
$default_currency = getSystemSetting('default_currency', 'financial', 'USD');

$errors = [];
$form_data = [
    'invoice_id' => $selected_invoice_id,
    'patient_id' => 0,
    'patient_name' => '',
    'patient_number' => '',
    'amount_paid' => '',
    'paid_currency' => 'USD',
    'amount_in_usd' => '',
    'method_id' => 0,
    'payment_date' => date('Y-m-d'),
    'reference_number' => '',
    'notes' => '',
    'is_fully_paid' => 0,
    'transaction_type' => 'PAYMENT',
    'receipt_usd' => 0,
    'surplus_usd' => 0
];

if ($get_invoice_data) {
    $form_data['patient_id'] = (int)$get_invoice_data['patient_id'];
    $form_data['patient_name'] = trim($get_invoice_data['first_name'] . ' ' . ($get_invoice_data['father_name'] ?? '') . ' ' . $get_invoice_data['last_name']);
    $form_data['patient_number'] = $get_invoice_data['patient_number'];
    $form_data['payment_date'] = $get_invoice_data['invoice_date'];
}

if ($get_patient_data && $form_data['patient_id'] == 0) {
    $form_data['patient_id'] = (int)$get_patient_data['id'];
    $form_data['patient_name'] = trim($get_patient_data['first_name'] . ' ' . ($get_patient_data['father_name'] ?? '') . ' ' . $get_patient_data['last_name']);
    $form_data['patient_number'] = $get_patient_data['patient_number'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !verifyCSRFToken($_POST['csrf_token'])) {
        $errors[] = "طلب غير صالح. يرجى تحديث الصفحة والمحاولة مرة أخرى.";
    } else {
        $form_data['patient_id'] = isset($_POST['patient_id']) ? (int)$_POST['patient_id'] : 0;
        $form_data['patient_name'] = isset($_POST['patient_name']) ? trim($_POST['patient_name']) : '';
        $form_data['patient_number'] = isset($_POST['patient_number']) ? trim($_POST['patient_number']) : '';
        $form_data['amount_paid'] = isset($_POST['amount_paid']) ? round((float)$_POST['amount_paid'], 2) : 0;
        $form_data['paid_currency'] = isset($_POST['paid_currency']) ? $_POST['paid_currency'] : 'USD';
        $form_data['amount_in_usd'] = isset($_POST['amount_in_usd']) ? round((float)$_POST['amount_in_usd'], 2) : 0;
        $form_data['method_id'] = isset($_POST['method_id']) ? (int)$_POST['method_id'] : 0;
        $form_data['payment_date'] = isset($_POST['payment_date']) ? $_POST['payment_date'] : date('Y-m-d');
        $form_data['reference_number'] = isset($_POST['reference_number']) ? trim($_POST['reference_number']) : '';
        $form_data['notes'] = isset($_POST['notes']) ? trim($_POST['notes']) : '';
        
        $exchange_rate = null;
        if ($form_data['amount_paid'] > 0 && $form_data['amount_in_usd'] > 0) {
            $exchange_rate = round($form_data['amount_paid'] / $form_data['amount_in_usd'], 6);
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
        
        // ============================================
        // توزيع المبلغ: يدوي (من JS) أو تلقائي FIFO
        // ============================================
        $allocations = [];      // invoice_id => usd
        $allocated_total = 0;
        $is_advance_credit = isset($_POST['is_advance_credit']) && $_POST['is_advance_credit'] === '1';
        
        // التحقق من وجود المريض عند إنشاء دفعة تحت الحساب (ADVANCE)
        if ($is_advance_credit && $form_data['patient_id'] <= 0) {
            $errors[] = "يجب اختيار مريض عند إنشاء دفعة تحت الحساب (ADVANCE)";
        }
        
        if (empty($errors) && $form_data['patient_id'] > 0) {
            // قراءة التوزيعات المرسلة من الواجهة (invoice_alloc[invoice_id] = amount)
            $postedAllocs = $_POST['invoice_alloc'] ?? [];
            $selectedIds = $_POST['selected_invoice_ids'] ?? [];
            
            if (!empty($postedAllocs) && !empty($selectedIds)) {
                // الوضع اليدوي: استخدام التوزيعات المحددة من المستخدم
                foreach ($selectedIds as $invId) {
                    $invId = (int)$invId;
                    $alloc = isset($postedAllocs[$invId]) ? round((float)$postedAllocs[$invId], 2) : 0;
                    if ($alloc > 0) {
                        // التحقق من أن الفاتورة تخص المريض ولها متبقي
                        $stmt = $pdo->prepare("SELECT id, remaining_amount FROM invoices WHERE id = ? AND patient_id = ? AND status != 'CANCELLED' AND deleted_at IS NULL");
                        $stmt->execute([$invId, $form_data['patient_id']]);
                        $inv = $stmt->fetch(PDO::FETCH_ASSOC);
                        if ($inv) {
                            $inv_remaining = round((float)$inv['remaining_amount'], 2);
                            $alloc = min($alloc, $inv_remaining);
                            if ($alloc > 0) {
                                $allocations[$invId] = $alloc;
                                $allocated_total += $alloc;
                            }
                        }
                    }
                }
                $allocated_total = round($allocated_total, 2);
            } elseif ($is_advance_credit) {
                // لم تُحدَّد أي فاتورة → الكل يذهب دفعة تحت الحساب
                $allocations = [];
                $allocated_total = 0;
            } else {
                // الوضع التلقائي FIFO (للخلف متوافق)
                $stmt = $pdo->prepare("
                    SELECT id, invoice_number, remaining_amount
                    FROM invoices
                    WHERE patient_id = ?
                      AND status != 'CANCELLED'
                      AND remaining_amount > 0 AND deleted_at IS NULL
                    ORDER BY invoice_date ASC, id ASC
                ");
                $stmt->execute([$form_data['patient_id']]);
                $patient_invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);
                
                $remaining_to_distribute = $form_data['amount_in_usd'];
                foreach ($patient_invoices as $inv) {
                    if ($remaining_to_distribute <= 0.005) break;
                    $inv_remaining = round((float)$inv['remaining_amount'], 2);
                    if ($inv_remaining <= 0) continue;
                    $alloc = min($remaining_to_distribute, $inv_remaining);
                    $alloc = round($alloc, 2);
                    if ($alloc <= 0) continue;
                    $allocations[(int)$inv['id']] = $alloc;
                    $allocated_total += $alloc;
                    $remaining_to_distribute = round($remaining_to_distribute - $alloc, 2);
                }
                $allocated_total = round($allocated_total, 2);
            }
        }
        
        $surplus_usd = round($form_data['amount_in_usd'] - $allocated_total, 2);
        if ($surplus_usd < 0.005) $surplus_usd = 0;
        $form_data['surplus_usd'] = $surplus_usd;
        
        // إعداد بيانات الفائض
        $surplusAction = $_POST['surplus_action'] ?? 'refund';
        if ($surplus_usd > 0 && !in_array($surplusAction, ['refund', 'advance'], true)) {
            $errors[] = "يرجى تحديد طريقة معالجة الفائض";
        }
        
        // معرّف الحركة الواحدة (يربط كل السندات الناتجة عن نفس عملية التوزيع)
        $batch_id = generateBatchId();

        // توليد أرقام السندات قبل بدء المعاملة (generateInvoiceNumber يستخدم DDL)
        $receipt_numbers = [];
        $surplus_number = null;
        $surplus_adv_number = null;
        if (empty($errors)) {
            try {
                foreach (array_keys($allocations) as $invId) {
                    $receipt_numbers[$invId] = generateInvoiceNumber($pdo, 'receipts', 'RCP');
                }
                if ($surplus_usd > 0) {
                    if ($surplusAction === 'advance') {
                        // قبضة تحت الحساب: سند قبض (RCP) + رقم دفعة (ADV)
                        $surplus_number = generateInvoiceNumber($pdo, 'receipts', 'RCP');
                        $surplus_adv_number = generateInvoiceNumber($pdo, 'receipts', 'ADV');
                    } else {
                        $surplus_number = generateInvoiceNumber($pdo, 'receipts', 'EXC');
                    }
                }
            } catch (PDOException $e) {
                $errors[] = "حدث خطأ في توليد رقم الإيصال: " . $e->getMessage();
            }
        }
        
        if (empty($errors)) {
            try {
                $pdo->beginTransaction();
                
                $created_receipt_ids = [];
                $notify_invoices = [];
                
                $insPayment = $pdo->prepare("
                    INSERT INTO receivables (
                        receipt_number, batch_id, invoice_id, patient_id, doctor_id,
                        amount_paid, paid_currency,
                        amount_in_usd, exchange_rate,
                        transaction_type, target_currency,
                        method_id, payment_date,
                        reference_number, notes, is_fully_paid,
                        status, created_by, updated_by, created_at
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'PAYMENT', NULL, ?, ?, ?, ?, ?, 'COMPLETED', ?, ?, NOW())
                ");
                
                // سند PAYMENT مرتبط لكل فاتورة مخصّص لها مبلغ (الطبيب من فاتورة كل حصة)
                foreach ($allocations as $invId => $alloc_usd) {
                    $rcpNum = $receipt_numbers[$invId];
                    $alloc_paid = round($alloc_usd * ($exchange_rate ?: 1), 2);
                    $row_doctor_id = function_exists('getInvoiceDoctorId') ? getInvoiceDoctorId($pdo, $invId) : null;
                    
                    $stmt = $pdo->prepare("SELECT remaining_amount FROM invoices WHERE id = ? FOR UPDATE");
                    $stmt->execute([$invId]);
                    $inv_row = $stmt->fetch(PDO::FETCH_ASSOC);
                    if (!$inv_row) continue;
                    $inv_remaining = (float)$inv_row['remaining_amount'];
                    $applied = min($alloc_usd, $inv_remaining);
                    
                    $new_remaining = $inv_remaining - $applied;
                    $is_full = $new_remaining <= 0 ? 1 : 0;
                    
                    $insPayment->execute([
                        $rcpNum,
                        $batch_id,
                        $invId,
                        $form_data['patient_id'],
                        $row_doctor_id,
                        $alloc_paid,
                        $form_data['paid_currency'],
                        $applied,
                        $exchange_rate,
                        $form_data['method_id'],
                        $form_data['payment_date'],
                        $form_data['reference_number'] ?: null,
                        $form_data['notes'] ?: null,
                        $is_full,
                        $_SESSION['user_id'],
                        $_SESSION['user_id']
                    ]);
                    $rcpId = $pdo->lastInsertId();
                    $created_receipt_ids[] = $rcpId;
                    
                    $new_status = $new_remaining <= 0 ? 'PAID' : 'PARTIAL';
                    $upd = $pdo->prepare("
                        UPDATE invoices
                        SET remaining_amount = ?, paid_amount = paid_amount + ?, status = ?, updated_at = NOW()
                        WHERE id = ?
                    ");
                    $upd->execute([max(0, $new_remaining), $applied, $new_status, $invId]);
                    clampInvoiceAmounts($pdo, $invId);
                    syncReceivableToPayments($pdo, $rcpId);
                    $notify_invoices[$invId] = $rcpNum;
                }
                
                // سند الفائض: صرف (EXCHANGE_OUT) أو دفعة تحت الحساب (ADVANCE)
                if ($surplus_usd > 0) {
                    // التحقق من وجود المريض عند إنشاء دفعة تحت الحساب من الفائض
                    if ($surplusAction === 'advance' && $form_data['patient_id'] <= 0) {
                        $errors[] = "يجب اختيار مريض عند إنشاء دفعة تحت الحساب من الفائض";
                    }
                    
                    $surplusType = ($surplusAction === 'advance') ? 'ADVANCE' : 'EXCHANGE_OUT';
                    $sAmt = floatval($_POST['surplus_amount'] ?? 0);
                    $sCurr = $_POST['surplus_currency'] ?? $form_data['paid_currency'];
                    $sRate = floatval($_POST['surplus_rate'] ?? $exchange_rate);
                    if ($sRate <= 0) $sRate = $exchange_rate ?: 1;
                    if ($sAmt <= 0) $sAmt = round($surplus_usd * $sRate, 2);
                    
                    $insSurplus = $pdo->prepare("
                        INSERT INTO receivables (
                            receipt_number, advance_number, batch_id, invoice_id, patient_id,
                            amount_paid, paid_currency,
                            amount_in_usd, exchange_rate,
                            transaction_type, target_currency,
                            method_id, payment_date,
                            reference_number, notes,
                            status, created_by, updated_by, created_at
                        ) VALUES (?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), ?, ?, 'COMPLETED', ?, ?, NOW())
                    ");
                    $insSurplus->execute([
                        $surplus_number,
                        ($surplusAction === 'advance') ? $surplus_adv_number : null,
                        $batch_id,
                        $form_data['patient_id'],
                        $sAmt,
                        $sCurr,
                        $surplus_usd,
                        $sRate,
                        $surplusType,
                        $sCurr,
                        $form_data['method_id'],
                        $form_data['reference_number'] ?: null,
                        ($surplusAction === 'advance')
                            ? "دفعة تحت الحساب من فائض المبلغ المستلم (قيمة: {$surplus_usd} USD) / سند {$surplus_number} / رقم دفعة {$surplus_adv_number}"
                            : "صرف فائض للمريض (قيمة: {$surplus_usd} USD) / سند صرف {$surplus_number}",
                        $_SESSION['user_id'],
                        $_SESSION['user_id']
                    ]);
                    $surplusReceiptId = $pdo->lastInsertId();
                    $created_receipt_ids[] = $surplusReceiptId;
                    
                    if ($surplusAction === 'advance') {
                        $insCredit = $pdo->prepare("
                            INSERT INTO patient_credits (
                                patient_id, credit_usd, original_currency, original_amount, original_rate,
                                source_receipt_id, source_invoice_id, status, remaining_usd, created_by, updated_by, created_at
                            ) VALUES (?, ?, ?, ?, ?, ?, NULL, 'ACTIVE', ?, ?, ?, NOW())
                        ");
                        $insCredit->execute([
                            $form_data['patient_id'],
                            $surplus_usd,
                            $sCurr,
                            $sAmt,
                            $sRate,
                            $surplusReceiptId,
                            $surplus_usd,
                            $_SESSION['user_id'],
                            $_SESSION['user_id']
                        ]);
                    }
                }
                
                if (empty($created_receipt_ids)) {
                    throw new PDOException("لم يتم إنشاء أي سند. تأكد من وجود فواتير للمريض أو تحديد معالجة الفائض.");
                }
                
                $primary_receipt_id = $created_receipt_ids[0];
                logAudit($pdo, 'INSERT', 'receivables', $primary_receipt_id, null, [
                    'patient_id' => $form_data['patient_id'],
                    'amount_in_usd' => $form_data['amount_in_usd'],
                    'allocated' => $allocated_total,
                    'surplus' => $surplus_usd,
                    'invoices' => array_keys($allocations)
                ]);
                
                $pdo->commit();
                
                foreach ($notify_invoices as $invId => $rcpNum) {
                    notifyDoctorReceivable($pdo, $invId, $rcpNum, 'add', $form_data);
                }
                
                $cnt = count($allocations);
                $msg = "تم تسجيل قبضة بنجاح";
                if ($cnt > 0) $msg .= " (وُزّعت على {$cnt} فاتورة)";
                if ($surplus_usd > 0) {
                    $msg .= ($surplusAction === 'advance')
                        ? " مع دفعة تحت الحساب {$surplus_usd} USD"
                        : " مع صرف فائض {$surplus_usd} USD";
                }
                $_SESSION['success'] = $msg;
                header("Location: view.php?id=" . $primary_receipt_id);
                exit;
                
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $errors[] = "حدث خطأ في حفظ البيانات: " . $e->getMessage();
                error_log("Error adding receipt: " . $e->getMessage());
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
    <meta name="theme-color" content="#28a745">
    <title>إضافة إيصال قبض جديد | <?php echo htmlspecialchars($clinic_info['name_ar'] ?? 'ClinicFlow'); ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@300;400;500;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    <!-- jQuery & jQuery UI (required for autocomplete) -->
    <script src="../assets/js/jquery-3.7.1.min.js"></script>
    <link rel="stylesheet" href="../assets/js/jquery-ui.min.css">
    <script src="../assets/js/jquery-ui.min.js"></script>
    
    <style>
        .form-container { max-width: 850px; margin: 0 auto; }
        .refund-section {
            display: none;
            margin-top: 1rem;
            padding: 1rem;
            background: #fff3cd;
            border-radius: 8px;
            border-right: 4px solid #ffc107;
        }
        .refund-section.visible { display: block; }
        .rate-warning {
            display: none;
            padding: 0.5rem;
            background: #f8d7da;
            color: #721c24;
            border-radius: 4px;
            font-size: 0.85rem;
            margin-top: 0.5rem;
        }
        .rate-warning.visible { display: block; }
        .patient-autocomplete-container { position: relative; }
        .ui-autocomplete {
            max-height: 250px;
            overflow-y: auto;
            z-index: 1060;
            background: #fff;
            border: 1px solid #dee2e6;
            border-radius: 4px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.1);
            position: absolute;
            list-style: none;
            padding: 0;
            margin: 0;
        }
        .ui-menu-item { padding: 8px 12px; cursor: pointer; }
        .ui-menu-item:hover, .ui-menu-item.ui-state-focus { background: #f1f3f5; }
    </style>
</head>
<body>

<?php include '../../includes/header.php'; ?>

<div class="container-fluid py-3">
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-plus-circle me-2"></i> إضافة إيصال قبض جديد</h2>
                <p class="mb-0 small">نظام متعدد العملات - يمكنك إدخال المبلغ بالعملة المحلية وسيتم احتساب المعادل بالدولار تلقائياً</p>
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
                
                <form method="POST" id="receiptForm">
                    <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                    <input type="hidden" name="patient_id" id="patientId" value="<?php echo $form_data['patient_id']; ?>">
                    <input type="hidden" name="transaction_type" id="transactionType" value="PAYMENT">
                    
                    <div class="mb-4">
                        <h5 class="fw-bold mb-3"><i class="bi bi-person-circle text-success me-2"></i>معلومات المريض</h5>
                        
                        <div class="patient-autocomplete-container">
                            <label class="form-label required"><i class="bi bi-search"></i> اسم المريض</label>
                            <input type="text" class="form-control" id="patientName" name="patient_name"
                                   value="<?php echo htmlspecialchars($form_data['patient_name']); ?>"
                                   placeholder="ابحث باسم المريض (حرفين على الأقل)"
                                   autocomplete="off" aria-autocomplete="list">
                            <input type="hidden" name="patient_number" id="patientNumber" value="<?php echo htmlspecialchars($form_data['patient_number']); ?>">
                        </div>
                        <div id="patientSearchResult" class="mt-2"></div>
                        <div class="form-text text-muted">
                            <i class="bi bi-info-circle"></i> ابدأ بكتابة اسم المريض للبحث، ثم اختره من القائمة
                        </div>
                    </div>
                    
                    <div class="mb-4" id="invoicesBlock" style="display:none;">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <h5 class="fw-bold mb-0"><i class="bi bi-receipt text-success me-2"></i>فواتير المريض غير المسددة</h5>
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" id="selectAllInvoices" checked title="تحديد/إلغاء تحديد جميع الفواتير">
                                <label class="form-check-label small ms-1" for="selectAllInvoices">تحديد الكل</label>
                            </div>
                        </div>
                        <div id="invoicesTableWrap" class="table-responsive">
                            <table class="table table-sm table-hover align-middle mb-0" id="invoicesTable">
                                <thead class="table-light">
                                    <tr>
                                        <th style="width:40px;"><input class="form-check-input" type="checkbox" id="thSelectAll" aria-label="تحديد الكل"></th>
                                        <th>رقم الفاتورة</th>
                                        <th>التاريخ</th>
                                        <th>المتبقي (USD)</th>
                                        <th>المخصّص (USD)</th>
                                    </tr>
                                </thead>
                                <tbody id="invoicesTableBody"></tbody>
                            </table>
                        </div>
                        <div id="noInvoicesMsg" class="alert alert-info py-2 mb-0" style="display:none;">
                            <i class="bi bi-info-circle"></i> لا توجد فواتير غير مسددة لهذا المريض — سيُسجّل كامل المبلغ حسب اختيار معالجة الفائض.
                        </div>
                        <div id="noSelectionMsg" class="alert alert-warning py-2 mb-0 d-none">
                            <i class="bi bi-exclamation-triangle"></i> <strong>لم تُحدَّد أي فاتورة</strong> — سيتم تسجيل المبلغ كـ <strong>دفعة تحت الحساب (Advance)</strong>.
                        </div>
                    </div>
                    
                    <div class="mb-4">
                        <h5 class="fw-bold mb-3"><i class="bi bi-cash-stack text-success me-2"></i>معلومات قبض</h5>
                        
                        <div class="d-flex gap-3 flex-wrap">
                            <div class="flex-fill" style="min-width:200px">
                                <label class="form-label required"><i class="bi bi-credit-card"></i> طريقة قبض</label>
                                <select class="form-select" name="method_id" id="methodSelect" required>
                                    <option value="">اختر طريقة قبض</option>
                                    <?php foreach ($payment_methods as $pm): ?>
                                    <option value="<?php echo $pm['id']; ?>" <?php echo $form_data['method_id'] == $pm['id'] ? 'selected' : ''; ?>>
                                        <i class="<?php echo $pm['method_icon'] ?? 'bi-cash'; ?>"></i>
                                        <?php echo htmlspecialchars($pm['method_name_ar']); ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="flex-fill" style="min-width:200px">
                                <label class="form-label"><i class="bi bi-calendar"></i> تاريخ قبض</label>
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
                                            <option value="<?php echo $curr['currency_code']; ?>" <?php echo $form_data['paid_currency'] == $curr['currency_code'] ? 'selected' : ''; ?>>
                                                <?php echo ($curr['currency_symbol'] ?? '') . ' ' . htmlspecialchars($curr['currency_name_ar']); ?>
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
                                
                                <div id="rateWarning" class="rate-warning">
                                    <i class="bi bi-exclamation-triangle-fill me-1"></i>
                                    <span id="warningMessage"></span>
                                </div>
                            </div>
                        </div>
                        
                        <div class="mt-3 p-2 bg-white rounded-3 d-flex justify-content-between align-items-center flex-wrap gap-2 border" id="distributionSummary" style="display:none;">
                            <span class="small"><i class="bi bi-diagram-3"></i> الموزّع على الفواتير: <strong class="text-success" id="allocatedDisplay">0.00</strong> USD</span>
                            <span class="small"><i class="bi bi-wallet2"></i> الفائض: <strong class="text-warning" id="surplusDisplay">0.00</strong> USD</span>
                        </div>
                        
                        <div id="refundSection" class="refund-section">
                            <div class="d-flex align-items-center gap-3 mb-2 flex-wrap">
                                <h6 class="text-warning mb-0"><i class="bi bi-arrow-repeat"></i> معالجة الفائض</h6>
                                <div class="d-flex gap-2">
                                    <div class="form-check">
                                        <input class="form-check-input" type="radio" name="surplus_action" id="surplus_refund" value="refund" checked>
                                        <label class="form-check-label small" for="surplus_refund">صرف للمريض</label>
                                    </div>
                                    <div class="form-check">
                                        <input class="form-check-input" type="radio" name="surplus_action" id="surplus_advance" value="advance">
                                        <label class="form-check-label small" for="surplus_advance">دفعة تحت الحساب</label>
                                    </div>
                                </div>
                            </div>
                            <div class="row g-2">
                                <div class="col-md-4">
                                    <label class="form-label small" id="surplusAmountLabel">مبلغ الإرجاع</label>
                                    <input type="number" class="form-control form-control-sm" id="surplus_amount" name="surplus_amount" step="0.01" min="0" oninput="onSurplusAmountInput()">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label small">العملة</label>
                                    <select class="form-select form-select-sm" id="surplus_currency" name="surplus_currency" onchange="onSurplusCurrencyChange()">
                                        <?php foreach ($currencies as $c): ?>
                                        <option value="<?php echo $c['currency_code']; ?>"><?php echo $c['currency_code']; ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-2">
                                    <label class="form-label small">سعر الصرف</label>
                                    <input type="number" class="form-control form-control-sm" id="surplus_rate" name="surplus_rate" step="0.0001" min="0.0001" value="1.0000" oninput="onSurplusRateInput()">
                                </div>
                                <div class="col-md-3">
                                    <label class="form-label small">المعادل USD</label>
                                    <span class="fw-bold d-block pt-1" id="surplus_usd_display">0.00</span>
                                </div>
                            </div>
                            <div class="mt-2 small" id="surplusInfo">
                                <i class="bi bi-info-circle"></i> سيتم تسجيل الحركة كـ <strong>EXCHANGE_OUT</strong> (صرف فائض للمريض)
                            </div>
                        </div>
                        
                        <div class="form-group mt-3">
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
                        
                    </div>
                    
                    <div class="d-flex gap-2 mt-4 pt-3 border-top">
                        <button type="button" class="btn btn-light" onclick="window.history.back()">
                            <i class="bi bi-x-lg"></i> إلغاء
                        </button>
                        <button type="submit" class="btn btn-primary-custom" id="submitBtn">
                            <i class="bi bi-save"></i> حفظ الإيصال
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
const currencies = <?php echo json_encode($currencies); ?>;
const defaultCurrency = <?php echo json_encode($default_currency); ?>;
let updating = false;
let currentExchangeRate = <?php echo isset($default_rates['USD']) ? $default_rates['USD'] : 1; ?>;
let patientInvoices = [];
let allocations = {};
let surplusUsd = 0;

const amountPaidInput = document.getElementById('amountPaid');
const amountInUsdInput = document.getElementById('amountInUsd');
const paidCurrencySelect = document.getElementById('paidCurrency');
const patientNameInput = document.getElementById('patientName');
const patientNumberInput = document.getElementById('patientNumber');
const patientIdInput = document.getElementById('patientId');
const methodSelect = document.getElementById('methodSelect');
const calculatedRateSpan = document.getElementById('calculatedRate');
const defaultRateDisplaySpan = document.getElementById('defaultRateDisplay');
const rateWarningDiv = document.getElementById('rateWarning');
const warningMessageSpan = document.getElementById('warningMessage');
const refundSection = document.getElementById('refundSection');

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
            rateWarningDiv.classList.add('visible');
            warningMessageSpan.innerHTML = `⚠️ سعر الصرف الحالي (${formattedRate}) يختلف عن السعر الافتراضي (${formatRate(defaultRate, currency)}) بنسبة ${diffPercent.toFixed(1)}%`;
            calculatedRateSpan.style.color = '#dc3545';
        } else if (rateWarningDiv) {
            rateWarningDiv.classList.remove('visible');
            calculatedRateSpan.style.color = '#856404';
        }
    }
}

function updateDefaultRateDisplay() {
    const currency = paidCurrencySelect.value;
    const defaultRate = defaultRates[currency] || 1;
    if (defaultRateDisplaySpan) {
        defaultRateDisplaySpan.innerHTML = `1 ${currency} = ${formatRate(defaultRate, currency)} USD`;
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
        amountInUsdInput.value = (amountPaid / currentExchangeRate).toFixed(2);
    } else if (amountPaid === 0 || isNaN(amountPaid)) {
        amountInUsdInput.value = '';
    }
}

function calculateAmountFromUsd() {
    const amountInUsd = parseFloat(amountInUsdInput.value);
    if (!isNaN(amountInUsd) && amountInUsd > 0 && currentExchangeRate > 0) {
        amountPaidInput.value = (amountInUsd * currentExchangeRate).toFixed(2);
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
    recalcDistribution();
}

function onUsdChange() {
    if (updating) return;
    updating = true;
    const amountInUsd = parseFloat(amountInUsdInput.value);
    if (!isNaN(amountInUsd) && amountInUsd > 0) {
        if (updateExchangeRateFromFields()) calculateAmountFromUsd();
    }
    updating = false;
    recalcDistribution();
}

function onCurrencyChange() {
    if (updating) return;
    updating = true;
    const currency = paidCurrencySelect.value;
    currentExchangeRate = defaultRates[currency] || 1;
    displayExchangeRate(currentExchangeRate);
    updateDefaultRateDisplay();
    calculateUsdFromAmount();
    updating = false;
    recalcDistribution();
}

// ============================================
// بحث المريض (jQuery UI autocomplete)
// ============================================
function showSelectedPatient(label) {
    $("#patientSearchResult").html('<div class="alert alert-success py-2 mb-0"><i class="bi bi-check-circle text-success me-1"></i><strong>المريض:</strong> ' + label + ' <button type="button" class="btn btn-sm btn-link float-end p-0" onclick="clearPatient()">تغيير</button></div>');
}

window.clearPatient = function() {
    patientIdInput.value = '';
    patientNumberInput.value = '';
    $("#patientName").val('');
    $("#patientSearchResult").html('');
    patientInvoices = [];
    $("#invoicesBlock").hide();
    renderInvoices();
    recalcDistribution();
    $("#patientName").focus();
};

function loadPatientInvoices(pid) {
    $.ajax({
        url: "add.php?action=patient_invoices",
        dataType: "json",
        data: { patient_id: pid },
        success: function(data) {
            var invoices = [];
            var advanceCredit = 0;
            if (data && !data.error) {
                if (Array.isArray(data)) {
                    // التوافق مع الاستجابة القديمة (مصفوفة مباشرة)
                    invoices = data;
                } else {
                    // الاستجابة الجديدة (كائن فيه invoices و advance_credit)
                    invoices = data.invoices || [];
                    advanceCredit = parseFloat(data.advance_credit) || 0;
                }
            }
            patientInvoices = invoices;
            window.patientAdvanceCredit = advanceCredit;
            $("#invoicesBlock").show();
            renderInvoices();
            recalcDistribution();
        },
        error: function() {
            patientInvoices = [];
            window.patientAdvanceCredit = 0;
            renderInvoices();
            recalcDistribution();
        }
    });
}

// متغير لتخزين الفواتير المحددة
var selectedInvoiceIds = new Set();

function renderInvoices() {
    var tbody = document.getElementById('invoicesTableBody');
    if (!tbody) return;
    tbody.innerHTML = '';
    var table = document.getElementById('invoicesTable');
    var noMsg = document.getElementById('noInvoicesMsg');
    var noSelMsg = document.getElementById('noSelectionMsg');
    var thSelectAll = document.getElementById('thSelectAll');
    var selectAllInput = document.getElementById('selectAllInvoices');
    
    if (!patientInvoices.length) {
        if (table) table.style.display = 'none';
        if (noMsg) {
            var credit = window.patientAdvanceCredit || 0;
            if (credit > 0) {
                noMsg.innerHTML = '<i class="bi bi-info-circle"></i> لا توجد فواتير غير مسددة لهذا المريض. <strong>الرصيد المتاح تحت الحساب: ' + credit.toFixed(2) + ' USD</strong> — سيُسجّل المبلغ حسب اختيار معالجة الفائض.';
            } else {
                noMsg.innerHTML = '<i class="bi bi-info-circle"></i> لا توجد فواتير غير مسددة لهذا المريض — سيُسجّل كامل المبلغ حسب اختيار معالجة الفائض.';
            }
            noMsg.style.display = 'block';
        }
        if (noSelMsg) noSelMsg.classList.add('d-none');
        if (thSelectAll) thSelectAll.checked = false;
        if (selectAllInput) selectAllInput.checked = false;
        selectedInvoiceIds.clear();
        return;
    }
    if (table) table.style.display = '';
    if (noMsg) noMsg.style.display = 'none';
    if (noSelMsg) noSelMsg.classList.add('d-none');
    
    // إذا كان selectAllInput مُحدَّد، نعتبر جميع الفواتير محددة افتراضياً
    var allInitiallySelected = selectAllInput && selectAllInput.checked;
    
    patientInvoices.forEach(function(inv) {
        var tr = document.createElement('tr');
        var isSelected = allInitiallySelected || selectedInvoiceIds.has(inv.id);
        if (isSelected) selectedInvoiceIds.add(inv.id);
        
        var rem = parseFloat(inv.remaining_amount).toFixed(2);
        tr.innerHTML = '<td class="text-center">' +
            '<input class="form-check-input invoice-checkbox" type="checkbox" value="' + inv.id + '"' + (isSelected ? ' checked' : '') + ' data-remaining="' + rem + '">' +
            '</td>' +
            '<td><strong>' + inv.invoice_number + '</strong></td>' +
            '<td>' + (inv.invoice_date || '') + '</td>' +
            '<td>' + rem + '</td>' +
            '<td><input type="number" step="0.01" min="0" max="' + rem + '" class="form-control form-control-sm alloc-input" id="alloc_' + inv.id + '" value="0.00" ' + (isSelected ? '' : 'disabled') + '></td>';
        tbody.appendChild(tr);
    });
    
    // تحديث حالة "تحديد الكل" في الهيدر
    if (thSelectAll) thSelectAll.checked = selectedInvoiceIds.size === patientInvoices.length;
    
    // إضافة event listeners للـ checkboxes
    tbody.querySelectorAll('.invoice-checkbox').forEach(function(cb) {
        cb.addEventListener('change', function() {
            var id = parseInt(this.value);
            var allocInput = document.getElementById('alloc_' + id);
            if (this.checked) {
                selectedInvoiceIds.add(id);
                if (allocInput) allocInput.disabled = false;
            } else {
                selectedInvoiceIds.delete(id);
                if (allocInput) {
                    allocInput.disabled = true;
                    allocInput.value = '0.00';
                }
            }
            // تحديث "تحديد الكل" في الهيدر
            if (thSelectAll) thSelectAll.checked = selectedInvoiceIds.size === patientInvoices.length;
            if (selectAllInput) selectAllInput.checked = thSelectAll.checked;
            // إظهار/إخفاء رسالة "لا توجد فواتير محددة"
            if (noSelMsg) {
                if (selectedInvoiceIds.size === 0) {
                    noSelMsg.classList.remove('d-none');
                } else {
                    noSelMsg.classList.add('d-none');
                }
            }
            recalcDistribution();
        });
    });
    
    // إضافة event listeners لحقول التخصيص
    tbody.querySelectorAll('.alloc-input').forEach(function(input) {
        input.addEventListener('input', function() {
            var max = parseFloat(this.max) || 0;
            var val = parseFloat(this.value) || 0;
            if (val > max) this.value = max.toFixed(2);
            if (val < 0) this.value = '0.00';
            recalcDistribution();
        });
        input.addEventListener('blur', function() {
            // تنسيق الرقم عند الخروج من الحقل
            var val = parseFloat(this.value) || 0;
            this.value = val.toFixed(2);
        });
    });
    
    // Event listener لـ "تحديد الكل" في الهيدر
    if (thSelectAll) {
        thSelectAll.onchange = function() {
            var checked = this.checked;
            tbody.querySelectorAll('.invoice-checkbox').forEach(function(cb) {
                cb.checked = checked;
                var id = parseInt(cb.value);
                if (checked) selectedInvoiceIds.add(id);
                else selectedInvoiceIds.delete(id);
                var allocInput = document.getElementById('alloc_' + id);
                if (allocInput) {
                    allocInput.disabled = !checked;
                    if (!checked) allocInput.value = '0.00';
                }
            });
            if (selectAllInput) selectAllInput.checked = checked;
            if (noSelMsg) {
                if (checked) noSelMsg.classList.add('d-none');
                else noSelMsg.classList.remove('d-none');
            }
            recalcDistribution();
        };
    }
    
    // Event listener لـ "تحديد الكل" خارج الجدول
    if (selectAllInput) {
        selectAllInput.onchange = function() {
            var checked = this.checked;
            if (thSelectAll) thSelectAll.checked = checked;
            tbody.querySelectorAll('.invoice-checkbox').forEach(function(cb) {
                cb.checked = checked;
                var id = parseInt(cb.value);
                if (checked) selectedInvoiceIds.add(id);
                else selectedInvoiceIds.delete(id);
                var allocInput = document.getElementById('alloc_' + id);
                if (allocInput) {
                    allocInput.disabled = !checked;
                    if (!checked) allocInput.value = '0.00';
                }
            });
            if (noSelMsg) {
                if (checked) noSelMsg.classList.add('d-none');
                else noSelMsg.classList.remove('d-none');
            }
            recalcDistribution();
        };
    }
}

// ============================================
// التوزيع: يدوي من حقول الإدخال للفواتير المحددة
// ============================================
function recalcDistribution() {
    var usd = parseFloat(amountInUsdInput.value) || 0;
    allocations = {};
    var allocatedTotal = 0;
    var noSelMsg = document.getElementById('noSelectionMsg');
    
    // قراءة التوزيعات من حقول الإدخال
    patientInvoices.forEach(function(inv) {
        var input = document.getElementById('alloc_' + inv.id);
        if (!input) return;
        var alloc = parseFloat(input.value) || 0;
        var max = parseFloat(input.max) || 0;
        // تقييد القيمة بالحد الأقصى
        if (alloc > max) {
            alloc = max;
            input.value = alloc.toFixed(2);
        }
        if (alloc < 0) {
            alloc = 0;
            input.value = '0.00';
        }
        if (alloc > 0) {
            allocations[inv.id] = alloc;
            allocatedTotal += alloc;
        }
    });
    allocatedTotal = Math.round(allocatedTotal * 100) / 100;
    surplusUsd = Math.round((usd - allocatedTotal) * 100) / 100;
    if (surplusUsd < 0.005) surplusUsd = 0;
    
    // إظهار/إخفاء رسالة "لا توجد فواتير محددة"
    if (Object.keys(allocations).length === 0 && usd > 0) {
        if (noSelMsg) noSelMsg.classList.remove('d-none');
    } else {
        if (noSelMsg) noSelMsg.classList.add('d-none');
    }
    
    var summ = document.getElementById('distributionSummary');
    if (usd > 0 && (allocatedTotal > 0 || surplusUsd > 0)) {
        summ.style.display = 'flex';
        document.getElementById('allocatedDisplay').innerText = allocatedTotal.toFixed(2);
        document.getElementById('surplusDisplay').innerText = surplusUsd.toFixed(2);
    } else {
        summ.style.display = 'none';
    }
    
    if (surplusUsd > 0) {
        refundSection.classList.add('visible');
        applySurplusDefaults();
    } else {
        refundSection.classList.remove('visible');
    }
}

// ============================================
// معالجة الفائض
// ============================================
function currentSurplusAction() {
    var el = document.querySelector('input[name="surplus_action"]:checked');
    return el ? el.value : 'refund';
}

function applySurplusDefaults() {
    var action = currentSurplusAction();
    var curSel = document.getElementById('surplus_currency');
    var rateInp = document.getElementById('surplus_rate');
    var amtInp = document.getElementById('surplus_amount');
    var currency;
    if (action === 'advance') {
        currency = defaultCurrency;
        curSel.value = currency;
        curSel.disabled = true;
    } else {
        curSel.disabled = false;
        currency = curSel.value;
    }
    var rate = (currency === 'USD') ? 1 : (defaultRates[currency] || 1);
    rateInp.value = (currency === 'SYP') ? rate.toFixed(2) : rate.toFixed(4);
    amtInp.value = (surplusUsd * rate).toFixed(2);
    document.getElementById('surplus_usd_display').innerText = surplusUsd.toFixed(2);
}

function onSurplusAmountInput() {
    var amt = parseFloat(document.getElementById('surplus_amount').value) || 0;
    if (surplusUsd > 0) {
        var rate = amt / surplusUsd;
        var currency = document.getElementById('surplus_currency').value;
        document.getElementById('surplus_rate').value = (currency === 'SYP') ? rate.toFixed(2) : rate.toFixed(4);
    }
    document.getElementById('surplus_usd_display').innerText = surplusUsd.toFixed(2);
}

function onSurplusRateInput() {
    var rate = parseFloat(document.getElementById('surplus_rate').value) || 0;
    document.getElementById('surplus_amount').value = (surplusUsd * rate).toFixed(2);
    document.getElementById('surplus_usd_display').innerText = surplusUsd.toFixed(2);
}

function onSurplusCurrencyChange() { applySurplusDefaults(); }

document.querySelectorAll('input[name="surplus_action"]').forEach(function(el) {
    el.addEventListener('change', function() {
        var info = document.getElementById('surplusInfo');
        var lbl = document.getElementById('surplusAmountLabel');
        if (this.value === 'advance') {
            info.innerHTML = '<i class="bi bi-info-circle"></i> سيتم تسجيل الحركة كـ <strong>ADVANCE</strong> (دفعة تحت الحساب بالعملة الافتراضية ' + defaultCurrency + ')';
            lbl.innerText = 'مبلغ قبضة (' + defaultCurrency + ')';
        } else {
            info.innerHTML = '<i class="bi bi-info-circle"></i> سيتم تسجيل الحركة كـ <strong>EXCHANGE_OUT</strong> (صرف فائض للمريض)';
            lbl.innerText = 'مبلغ الإرجاع';
        }
        applySurplusDefaults();
    });
});

if (amountPaidInput) amountPaidInput.addEventListener('input', onAmountChange);
if (amountInUsdInput) amountInUsdInput.addEventListener('change', onUsdChange);
if (paidCurrencySelect) paidCurrencySelect.addEventListener('change', onCurrencyChange);

document.getElementById('receiptForm')?.addEventListener('submit', function(e) {
    const amountInUsd = parseFloat(amountInUsdInput?.value);
    const methodId = methodSelect?.value;
    const pid = parseInt(patientIdInput?.value) || 0;

    if (!pid) {
        e.preventDefault();
        Swal.fire({ icon: 'error', title: 'خطأ', text: 'يرجى اختيار المريض من البحث', confirmButtonColor: '#28a745' });
        return false;
    }
    if (isNaN(amountInUsd) || amountInUsd <= 0) {
        e.preventDefault();
        Swal.fire({ icon: 'error', title: 'خطأ', text: 'يرجى إدخال مبلغ صحيح أكبر من صفر', confirmButtonColor: '#28a745' });
        return false;
    }
    if (!methodId) {
        e.preventDefault();
        Swal.fire({ icon: 'error', title: 'خطأ', text: 'يرجى اختيار طريقة قبض', confirmButtonColor: '#28a745' });
        return false;
    }
    // تفعيل قائمة عملة الفائض حتى تُرسَل مع النموذج
    var sc = document.getElementById('surplus_currency');
    if (sc) sc.disabled = false;

    // إضافة حقول مخفية للفواتير المحددة وتوزيعاتها
    var form = this;
    // إزالة حقول سابقة إن وجدت
    form.querySelectorAll('input[name^="invoice_alloc_"]').forEach(function(el) { el.remove(); });
    form.querySelectorAll('input[name="selected_invoice_ids[]"]').forEach(function(el) { el.remove(); });
    
    selectedInvoiceIds.forEach(function(invId) {
        var alloc = allocations[invId] || 0;
        if (alloc > 0) {
            var h1 = document.createElement('input');
            h1.type = 'hidden';
            h1.name = 'invoice_alloc[' + invId + ']';
            h1.value = alloc.toFixed(2);
            form.appendChild(h1);
        }
        var h2 = document.createElement('input');
        h2.type = 'hidden';
        h2.name = 'selected_invoice_ids[]';
        h2.value = invId;
        form.appendChild(h2);
    });
    
    // إضافة حقل لتحديد ما إذا كانت دفعة تحت الحساب (لا فواتير محددة)
    var h3 = document.createElement('input');
    h3.type = 'hidden';
    h3.name = 'is_advance_credit';
    h3.value = selectedInvoiceIds.size === 0 ? '1' : '0';
    form.appendChild(h3);

    const submitBtn = document.getElementById('submitBtn');
    submitBtn.disabled = true;
    submitBtn.innerHTML = '<span class="loading-spinner"></span> جاري الحفظ...';
});

$(function() {
    $("#patientName").autocomplete({
        appendTo: ".patient-autocomplete-container",
        minLength: 2,
        source: function(request, response) {
            $.ajax({
                url: "add.php?action=search_patients",
                dataType: "json",
                data: { term: request.term },
                success: function(data) {
                    response((data && data.length && !data.error) ? data : [{ label: "لا توجد نتائج", value: "", id: null }]);
                },
                error: function() {
                    response([{ label: "خطأ في الاتصال", value: "", id: null }]);
                }
            });
        },
        select: function(event, ui) {
            if (ui.item && ui.item.id) {
                patientIdInput.value = ui.item.id;
                patientNumberInput.value = ui.item.patient_number || '';
                $("#patientName").val(ui.item.value);
                showSelectedPatient(ui.item.label);
                loadPatientInvoices(ui.item.id);
            } else {
                clearPatient();
            }
            return false;
        }
    });

    // مريض محدّد مسبقاً من URL
    if (patientIdInput.value && parseInt(patientIdInput.value) > 0) {
        showSelectedPatient(patientNameInput.value);
        loadPatientInvoices(patientIdInput.value);
    }
});

document.addEventListener('DOMContentLoaded', function() {
    updateDefaultRateDisplay();
    displayExchangeRate(currentExchangeRate);
    recalcDistribution();
});
</script>

<?php include '../../includes/footer.php'; ?>
</body>
</html>
