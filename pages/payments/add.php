<?php
/**
 * صفحة إضافة دفعة جديدة (وارد/صادر) - ClinicFlow System
 * الإصدار: 1.0.0
 * الميزة: نموذج ديناميكي يدعم جميع أنواع المدفوعات مع تحويل العملات
 */

if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

checkPermission('payments', 'allow_add');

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
        error_log("خطأ في جلب طرق الدفع: " . $e->getMessage());
        $methods = [
            ['id' => 1, 'method_code' => 'CASH', 'method_name_ar' => 'نقدي', 'method_icon' => 'bi-cash', 'method_color' => '#28a745'],
            ['id' => 2, 'method_code' => 'BANK_TRANSFER', 'method_name_ar' => 'تحويل بنكي', 'method_icon' => 'bi-building', 'method_color' => '#17a2b8'],
        ];
    }
    return $methods;
}

function getUnpaidInvoices($pdo) {
    $invoices = [];
    try {
        $stmt = $pdo->prepare("
            SELECT i.id, i.invoice_number, i.total_amount, 
                   i.remaining_amount, i.currency, i.patient_id,
                   CONCAT(p.first_name, ' ', IFNULL(p.father_name, ''), ' ', p.last_name) as patient_name,
                   p.patient_number
            FROM invoices i
            JOIN patients p ON i.patient_id = p.id
            WHERE i.status != 'PAID' 
              AND i.status != 'CANCELLED' 
              AND i.remaining_amount > 0 
              AND i.deleted_at IS NULL
            ORDER BY i.invoice_date DESC
            LIMIT 200
        ");
        $stmt->execute();
        $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("خطأ في جلب فواتير المرضى: " . $e->getMessage());
    }
    return $invoices;
}

function getUnpaidSupplierInvoices($pdo) {
    $invoices = [];
    try {
        $stmt = $pdo->prepare("
            SELECT si.id, si.invoice_number, si.total_amount, 
                   si.remaining_amount, si.currency, si.supplier_id,
                   s.supplier_name, s.supplier_code
            FROM supplier_invoices si
            JOIN suppliers s ON si.supplier_id = s.id
            WHERE si.status != 'PAID' 
              AND si.status != 'CANCELLED' 
              AND si.remaining_amount > 0 
              AND si.deleted_at IS NULL
            ORDER BY si.invoice_date DESC
            LIMIT 200
        ");
        $stmt->execute();
        $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("خطأ في جلب فواتير الموردين: " . $e->getMessage());
    }
    return $invoices;
}

function getActiveEmployees($pdo) {
    $employees = [];
    try {
        $stmt = $pdo->prepare("
            SELECT id, first_name, father_name, last_name, 
                   employee_number, job_title_ar, payment_type, base_salary
            FROM employees 
            WHERE is_active = 1 AND employment_status = 'ACTIVE'
            ORDER BY first_name
        ");
        $stmt->execute();
        $employees = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("خطأ في جلب الموظفين: " . $e->getMessage());
    }
    return $employees;
}

function getExpenseCategories($pdo) {
    $categories = [];
    try {
        $stmt = $pdo->prepare("
            SELECT id, category_code, category_name_ar 
            FROM expense_categories 
            WHERE is_active = 1
            ORDER BY category_name_ar
        ");
        $stmt->execute();
        $categories = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("خطأ في جلب فئات المصروفات: " . $e->getMessage());
    }
    return $categories;
}

function getPaymentTypes($pdo, $direction) {
    $types = [];
    try {
        $stmt = $pdo->prepare("
            SELECT id, type_name_ar, type_code
            FROM payment_types 
            WHERE category = ? AND is_active = 1
            ORDER BY type_name_ar
        ");
        $stmt->execute([$direction]);
        $types = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("خطأ في جلب أنواع الدفع: " . $e->getMessage());
    }
    return $types;
}

function generatePaymentNumber($pdo, $direction) {
    $prefix = $direction == 'INCOMING' ? 'PAY-IN' : 'PAY-OUT';
    $year = date('Y');
    $month = date('m');
    
    try {
        $stmt = $pdo->prepare("
            SELECT COUNT(*) as count 
            FROM payments 
            WHERE payment_number LIKE ? AND YEAR(created_at) = ?
        ");
        $stmt->execute([$prefix . '-%', $year]);
        $count = $stmt->fetch(PDO::FETCH_ASSOC)['count'] + 1;
        
        return $prefix . '-' . $year . $month . '-' . str_pad($count, 5, '0', STR_PAD_LEFT);
    } catch (PDOException $e) {
        error_log("خطأ في توليد رقم الدفعة: " . $e->getMessage());
        return $prefix . '-' . date('YmdHis') . '-' . rand(100, 999);
    }
}

// ==================== جلب البيانات ====================
$default_rates = getDefaultExchangeRates($pdo);
$currencies = array_keys($default_rates);
$payment_methods = getPaymentMethods($pdo);
$invoices = getUnpaidInvoices($pdo);
$supplier_invoices = getUnpaidSupplierInvoices($pdo);
$employees = getActiveEmployees($pdo);
$expense_types = getExpenseCategories($pdo);
$clinic_info = getClinicInfo($pdo);

// ==================== معالجة النموذج ====================
$errors = [];
$form_data = [
    'direction' => 'INCOMING',
    'payment_type_id' => 0,
    'source_type' => 'PATIENT',
    'source_id' => 0,
    'source_name' => '',
    'amount' => '',
    'currency' => 'USD',
    'amount_in_usd' => '',
    'payment_method' => 'CASH',
    'payment_date' => date('Y-m-d'),
    'reference_number' => '',
    'bank_name' => '',
    'check_number' => '',
    'check_date' => '',
    'notes' => '',
    'invoice_id' => 0,
    'supplier_invoice_id' => 0,
    'employee_id' => 0,
    'expense_category_id' => 0,
    'expense_description' => '',
    'receipt_number' => ''
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // التحقق من CSRF
    if (!isset($_POST['csrf_token']) || !verifyCSRFToken($_POST['csrf_token'])) {
        $errors[] = "طلب غير صالح. يرجى تحديث الصفحة والمحاولة مرة أخرى.";
    } else {
        // جلب البيانات الأساسية
        $form_data['direction'] = isset($_POST['direction']) ? $_POST['direction'] : 'INCOMING';
        $form_data['source_type'] = isset($_POST['source_type']) ? $_POST['source_type'] : 'PATIENT';
        $form_data['amount'] = isset($_POST['amount']) ? (float)$_POST['amount'] : 0;
        $form_data['currency'] = isset($_POST['currency']) ? $_POST['currency'] : 'USD';
        $form_data['amount_in_usd'] = isset($_POST['amount_in_usd']) ? (float)$_POST['amount_in_usd'] : 0;
        $form_data['payment_method'] = isset($_POST['payment_method']) ? $_POST['payment_method'] : 'CASH';
        $form_data['payment_date'] = isset($_POST['payment_date']) ? $_POST['payment_date'] : date('Y-m-d');
        $form_data['reference_number'] = isset($_POST['reference_number']) ? trim($_POST['reference_number']) : '';
        $form_data['bank_name'] = isset($_POST['bank_name']) ? trim($_POST['bank_name']) : '';
        $form_data['check_number'] = isset($_POST['check_number']) ? trim($_POST['check_number']) : '';
        $form_data['check_date'] = isset($_POST['check_date']) ? $_POST['check_date'] : null;
        $form_data['notes'] = isset($_POST['notes']) ? trim($_POST['notes']) : '';
        
        // حساب سعر الصرف
        $exchange_rate = null;
        if ($form_data['amount'] > 0 && $form_data['amount_in_usd'] > 0) {
            $exchange_rate = $form_data['amount'] / $form_data['amount_in_usd'];
        } elseif ($form_data['amount'] > 0) {
            $default_rate = isset($default_rates[$form_data['currency']]) ? $default_rates[$form_data['currency']] : 1;
            $form_data['amount_in_usd'] = $form_data['amount'] / $default_rate;
            $exchange_rate = $default_rate;
        } elseif ($form_data['amount_in_usd'] > 0) {
            $default_rate = isset($default_rates[$form_data['currency']]) ? $default_rates[$form_data['currency']] : 1;
            $form_data['amount'] = $form_data['amount_in_usd'] * $default_rate;
            $exchange_rate = $default_rate;
        }
        
        // جلب البيانات حسب نوع المصدر
        switch ($form_data['source_type']) {
            case 'PATIENT':
                $form_data['invoice_id'] = isset($_POST['invoice_id']) ? (int)$_POST['invoice_id'] : 0;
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
                            $form_data['source_id'] = $invoice_data['patient_id'];
                            $form_data['source_name'] = trim($invoice_data['first_name'] . ' ' . ($invoice_data['father_name'] ?? '') . ' ' . $invoice_data['last_name']);
                            
                            if ($form_data['amount_in_usd'] > $invoice_data['remaining_amount']) {
                                $errors[] = "المبلغ المدفوع (" . number_format($form_data['amount_in_usd'], 2) . " USD) أكبر من المبلغ المتبقي للفاتورة (" . number_format($invoice_data['remaining_amount'], 2) . " USD)";
                            }
                        } else {
                            $errors[] = "الفاتورة غير موجودة";
                        }
                    } catch (PDOException $e) {
                        $errors[] = "حدث خطأ في جلب بيانات الفاتورة";
                        error_log("Error fetching invoice: " . $e->getMessage());
                    }
                } else {
                    $form_data['source_name'] = isset($_POST['source_name']) ? trim($_POST['source_name']) : '';
                    $form_data['source_id'] = isset($_POST['source_id']) ? (int)$_POST['source_id'] : 0;
                }
                break;
                
            case 'SUPPLIER':
                $form_data['supplier_invoice_id'] = isset($_POST['supplier_invoice_id']) ? (int)$_POST['supplier_invoice_id'] : 0;
                if ($form_data['supplier_invoice_id'] > 0) {
                    try {
                        $stmt = $pdo->prepare("
                            SELECT si.*, s.supplier_name, s.id as supplier_id
                            FROM supplier_invoices si
                            JOIN suppliers s ON si.supplier_id = s.id
                            WHERE si.id = ?
                        ");
                        $stmt->execute([$form_data['supplier_invoice_id']]);
                        $invoice_data = $stmt->fetch(PDO::FETCH_ASSOC);
                        
                        if ($invoice_data) {
                            $form_data['source_id'] = $invoice_data['supplier_id'];
                            $form_data['source_name'] = $invoice_data['supplier_name'];
                            
                            if ($form_data['amount_in_usd'] > $invoice_data['remaining_amount']) {
                                $errors[] = "المبلغ المدفوع (" . number_format($form_data['amount_in_usd'], 2) . " USD) أكبر من المبلغ المتبقي للفاتورة (" . number_format($invoice_data['remaining_amount'], 2) . " USD)";
                            }
                        } else {
                            $errors[] = "فاتورة المورد غير موجودة";
                        }
                    } catch (PDOException $e) {
                        $errors[] = "حدث خطأ في جلب بيانات فاتورة المورد";
                        error_log("Error fetching supplier invoice: " . $e->getMessage());
                    }
                } else {
                    $form_data['source_name'] = isset($_POST['source_name']) ? trim($_POST['source_name']) : '';
                    $form_data['source_id'] = isset($_POST['source_id']) ? (int)$_POST['source_id'] : 0;
                }
                break;
                
            case 'EMPLOYEE':
                $form_data['employee_id'] = isset($_POST['employee_id']) ? (int)$_POST['employee_id'] : 0;
                if ($form_data['employee_id'] > 0) {
                    try {
                        $stmt = $pdo->prepare("
                            SELECT id, first_name, father_name, last_name, employee_number, base_salary
                            FROM employees 
                            WHERE id = ?
                        ");
                        $stmt->execute([$form_data['employee_id']]);
                        $emp_data = $stmt->fetch(PDO::FETCH_ASSOC);
                        
                        if ($emp_data) {
                            $form_data['source_id'] = $emp_data['id'];
                            $form_data['source_name'] = trim($emp_data['first_name'] . ' ' . ($emp_data['father_name'] ?? '') . ' ' . $emp_data['last_name']);
                        } else {
                            $errors[] = "الموظف غير موجود";
                        }
                    } catch (PDOException $e) {
                        $errors[] = "حدث خطأ في جلب بيانات الموظف";
                        error_log("Error fetching employee: " . $e->getMessage());
                    }
                } else {
                    $form_data['source_name'] = isset($_POST['source_name']) ? trim($_POST['source_name']) : '';
                    $form_data['source_id'] = isset($_POST['source_id']) ? (int)$_POST['source_id'] : 0;
                }
                break;
                
            case 'EXPENSE':
                $form_data['expense_category_id'] = isset($_POST['expense_category_id']) ? (int)$_POST['expense_category_id'] : 0;
                $form_data['expense_description'] = isset($_POST['expense_description']) ? trim($_POST['expense_description']) : '';
                $form_data['receipt_number'] = isset($_POST['receipt_number']) ? trim($_POST['receipt_number']) : '';
                $form_data['source_name'] = $form_data['expense_description'];
                break;
                
            case 'LAB':
                $form_data['source_name'] = isset($_POST['source_name']) ? trim($_POST['source_name']) : '';
                $form_data['source_id'] = isset($_POST['source_id']) ? (int)$_POST['source_id'] : 0;
                break;
                
            case 'INSURANCE':
                $form_data['source_name'] = isset($_POST['source_name']) ? trim($_POST['source_name']) : '';
                $form_data['source_id'] = isset($_POST['source_id']) ? (int)$_POST['source_id'] : 0;
                break;
                
            case 'OTHER':
                $form_data['source_name'] = isset($_POST['source_name']) ? trim($_POST['source_name']) : '';
                break;
        }
        
        // التحقق من صحة البيانات
        if (empty($form_data['source_name'])) {
            $errors[] = "يرجى إدخال اسم المصدر";
        }
        
        if ($form_data['amount_in_usd'] <= 0) {
            $errors[] = "يرجى إدخال مبلغ صحيح أكبر من صفر";
        }
        
        if (empty($form_data['payment_method'])) {
            $errors[] = "يرجى اختيار طريقة الدفع";
        }
        
        // حفظ البيانات
        if (empty($errors)) {
            try {
                $pdo->beginTransaction();
                
                // إنشاء رقم دفعة فريد
                $payment_number = generatePaymentNumber($pdo, $form_data['direction']);
                
                // جلب payment_type_id المناسب
                $payment_type_id = null;
                if ($form_data['direction'] == 'INCOMING') {
                    $payment_type_id = 1; // PATIENT_INVOICE
                } else {
                    $payment_type_id = 6; // LAB_INVOICE كمثال
                }
                
                // إدراج في جدول payments
                $stmt = $pdo->prepare("
                    INSERT INTO payments (
                        payment_number, payment_type_id, direction, source_type, source_id,
                        supplier_invoice_id,
                        amount, currency, exchange_rate, amount_in_base_currency,
                        payment_method, payment_date, reference_number, bank_name,
                        check_number, check_date, notes, status, created_by, created_at
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'COMPLETED', ?, NOW())
                ");
                
                $stmt->execute([
                    $payment_number,
                    $payment_type_id,
                    $form_data['direction'],
                    $form_data['source_type'],
                    $form_data['source_id'] > 0 ? $form_data['source_id'] : null,
                    $form_data['supplier_invoice_id'] > 0 ? $form_data['supplier_invoice_id'] : null,
                    $form_data['amount'],
                    $form_data['currency'],
                    $exchange_rate,
                    $form_data['amount_in_usd'],
                    $form_data['payment_method'],
                    $form_data['payment_date'],
                    $form_data['reference_number'] ?: null,
                    $form_data['bank_name'] ?: null,
                    $form_data['check_number'] ?: null,
                    $form_data['check_date'] ?: null,
                    $form_data['notes'] ?: null,
                    $_SESSION['user_id']
                ]);
                
                $payment_id = $pdo->lastInsertId();
                
                // ==================== تحديث الجداول المرتبطة ====================
                
                // 1. تحديث فاتورة المريض
                if ($form_data['source_type'] == 'PATIENT' && $form_data['invoice_id'] > 0) {
                    $stmt = $pdo->prepare("
                        SELECT remaining_amount, total_amount, paid_amount
                        FROM invoices WHERE id = ?
                    ");
                    $stmt->execute([$form_data['invoice_id']]);
                    $inv_data = $stmt->fetch(PDO::FETCH_ASSOC);
                    
                    if ($inv_data) {
                        $new_remaining = $inv_data['remaining_amount'] - $form_data['amount_in_usd'];
                        $new_paid = $inv_data['paid_amount'] + $form_data['amount_in_usd'];
                        $new_status = $new_remaining <= 0 ? 'PAID' : 'PARTIAL';
                        
                        $stmt = $pdo->prepare("
                            UPDATE invoices 
                            SET paid_amount = ?, remaining_amount = ?, status = ?, updated_at = NOW()
                            WHERE id = ?
                        ");
                        $stmt->execute([$new_paid, max(0, $new_remaining), $new_status, $form_data['invoice_id']]);
                        clampInvoiceAmounts($pdo, $form_data['invoice_id']);
                    }
                }
                
                // 2. تحديث فاتورة المورد
                if ($form_data['source_type'] == 'SUPPLIER' && $form_data['supplier_invoice_id'] > 0) {
                    $stmt = $pdo->prepare("
                        SELECT remaining_amount, total_amount, paid_amount
                        FROM supplier_invoices WHERE id = ?
                    ");
                    $stmt->execute([$form_data['supplier_invoice_id']]);
                    $inv_data = $stmt->fetch(PDO::FETCH_ASSOC);
                    
                    if ($inv_data) {
                        $new_remaining = $inv_data['remaining_amount'] - $form_data['amount_in_usd'];
                        $new_paid = $inv_data['paid_amount'] + $form_data['amount_in_usd'];
                        $new_status = $new_remaining <= 0 ? 'PAID' : ($new_paid > 0 ? 'PARTIAL' : 'ISSUED');
                        
                        $stmt = $pdo->prepare("
                            UPDATE supplier_invoices 
                            SET paid_amount = ?, remaining_amount = ?, status = ?, updated_at = NOW()
                            WHERE id = ?
                        ");
                        $stmt->execute([$new_paid, max(0, $new_remaining), $new_status, $form_data['supplier_invoice_id']]);
                    }
                }
                
                // 3. إضافة مصروف تشغيلي
                if ($form_data['source_type'] == 'EXPENSE' && $form_data['expense_category_id'] > 0) {
                    $expense_number = 'EXP-' . date('Ymd') . '-' . str_pad($payment_id, 5, '0', STR_PAD_LEFT);
                    
                    $stmt = $pdo->prepare("
                        INSERT INTO operating_expenses (
                            expense_number, payment_id, expense_category_id, expense_date, amount,
                            currency, amount_in_base_currency, description, receipt_number,
                            notes, created_by, created_at
                        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                    ");
                    $stmt->execute([
                        $expense_number,
                        $payment_id,
                        $form_data['expense_category_id'],
                        $form_data['payment_date'],
                        $form_data['amount'],
                        $form_data['currency'],
                        $form_data['amount_in_usd'],
                        $form_data['expense_description'],
                        $form_data['receipt_number'] ?: null,
                        $form_data['notes'] ?: null,
                        $_SESSION['user_id']
                    ]);
                }
                
                // 4. تسجيل راتب موظف (سيتم معالجته في نظام الرواتب المنفصل)
                if ($form_data['source_type'] == 'EMPLOYEE' && $form_data['employee_id'] > 0) {
                    // يمكن إضافة سجل في salary_payments هنا إذا لزم الأمر
                }
                
                // تسجيل عملية التدقيق
                logAudit($pdo, 'INSERT', 'payments', $payment_id, null, [
                    'payment_number' => $payment_number,
                    'direction' => $form_data['direction'],
                    'amount' => $form_data['amount'],
                    'amount_in_usd' => $form_data['amount_in_usd'],
                    'source_type' => $form_data['source_type']
                ]);
                
                // مزامنة مع جدول receivables (للمدفوعات الواردة من المرضى)
                if ($form_data['direction'] == 'INCOMING' && $form_data['source_type'] == 'PATIENT') {
                    syncPaymentToReceivables($pdo, $payment_id);
                }
                
                $pdo->commit();
                
                // إشعار الطبيب عند سداد مبلغ
                if ($form_data['source_type'] == 'PATIENT' && !empty($form_data['invoice_id'])) {
                    $form_data['payment_number'] = $payment_number;
                    notifyDoctorPayment($pdo, $form_data);
                }
                
                $_SESSION['success'] = "تم إضافة الدفعة بنجاح. رقم الدفعة: {$payment_number}";
                header("Location: view.php?id=" . $payment_id);
                exit;
                
            } catch (PDOException $e) {
                $pdo->rollBack();
                $errors[] = "حدث خطأ في حفظ البيانات: ";
                error_log("Error adding payment: " . $e->getMessage());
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
    <title>إضافة دفعة جديدة | <?php echo htmlspecialchars($clinic_info['name_ar'] ?? 'ClinicFlow'); ?></title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@300;400;500;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css" rel="stylesheet">
    
    <style>
        .form-container { max-width: 900px; margin: 0 auto; }
        .dynamic-section { display: none; }
        .dynamic-section.active { display: block; }
        .direction-btn-group { display: flex; gap: 0.5rem; margin-bottom: 1rem; }
        .direction-btn { flex: 1; padding: 0.75rem; border-radius: var(--radius-sm); text-align: center; cursor: pointer; transition: var(--transition); border: 2px solid var(--border); background: var(--card-bg); font-weight: 600; }
        .direction-btn.active { border-color: var(--primary); background: var(--primary-light); color: var(--primary); }
        .direction-btn.incoming.active { border-color: var(--success); background: rgba(22,163,74,0.12); color: var(--success); }
        .direction-btn.outgoing.active { border-color: var(--danger); background: rgba(220,38,38,0.12); color: var(--danger); }
        @media (max-width: 768px) { .direction-btn-group { flex-direction: column; } }
    </style>
</head>
<body>

<?php include '../../includes/header.php'; ?>

<div class="container-fluid py-3">
    <div class="alert alert-info py-2 small mb-3"><i class="bi bi-info-circle me-1"></i>
        للمدفوعات الصادرة الجديدة يُفضَّل <a href="../disbursements/disbursements.php?action=create" class="alert-link">سند الصرف الموحّد</a>
        — يمنحك سلسلة اعتماد وقيدًا محاسبيًا وإمكانية عكس رسمي دون تعديل السجل الأصلي.
    </div>
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-plus-circle me-2"></i> إضافة دفعة جديدة</h2>
                <p class="mb-0 small">يمكنك إضافة دفعة وارد (من مريض) أو دفعة صادر (لمورد/موظف/مصروف)</p>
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
                
                <form method="POST" id="paymentForm">
                    <input type="hidden" name="csrf_token" value="<?php echo $csrf_token; ?>">
                    
                    <!-- اختيار الاتجاه -->
                    <div class="mb-4">
                        <h5 class="fw-bold mb-3"><i class="bi bi-arrow-left-right text-success me-2"></i>اتجاه الدفعة</h5>
                        <div class="direction-btn-group">
                            <button type="button" class="direction-btn incoming <?php echo $form_data['direction'] == 'INCOMING' ? 'active' : ''; ?>" data-direction="INCOMING">
                                <i class="bi bi-arrow-down-circle"></i> وارد (قبض)
                            </button>
                            <button type="button" class="direction-btn outgoing <?php echo $form_data['direction'] == 'OUTGOING' ? 'active' : ''; ?>" data-direction="OUTGOING">
                                <i class="bi bi-arrow-up-circle"></i> صادر (دفع)
                            </button>
                        </div>
                        <input type="hidden" name="direction" id="directionInput" value="<?php echo $form_data['direction']; ?>">
                    </div>
                    
                    <!-- قسم الوارد (للمرضى) -->
                    <div id="incomingSection" class="dynamic-section <?php echo $form_data['direction'] == 'INCOMING' ? 'active' : ''; ?>">
                        <div class="mb-4">
                            <h5 class="fw-bold mb-3"><i class="bi bi-receipt text-success me-2"></i>معلومات الفاتورة</h5>
                            
                            <div class="form-group">
                                <label class="form-label"><i class="bi bi-file-text"></i> الفاتورة (اختياري)</label>
                                    <select class="form-select" name="invoice_id" id="invoiceSelect">
                                        <option value="0">-- بدون فاتورة --</option>
                                        <?php foreach ($invoices as $inv): ?>
                                        <option value="<?php echo $inv['id']; ?>" <?php echo $form_data['invoice_id'] == $inv['id'] ? 'selected' : ''; ?>
                                                data-patient-id="<?php echo $inv['patient_id']; ?>"
                                                data-patient-name="<?php echo htmlspecialchars($inv['patient_name']); ?>"
                                                data-patient-number="<?php echo htmlspecialchars($inv['patient_number']); ?>"
                                                data-remaining="<?php echo $inv['remaining_amount']; ?>"
                                                data-currency="<?php echo htmlspecialchars($inv['currency']); ?>">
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
                                    <input type="text" class="form-control" name="source_name" id="patientNameInput"
                                           value="<?php echo htmlspecialchars($form_data['source_name']); ?>"
                                           placeholder="أدخل اسم المريض">
                                </div>
                                <div class="flex-fill" style="min-width:200px">
                                    <label class="form-label"><i class="bi bi-folder"></i> معرف المريض</label>
                                    <input type="number" class="form-control" name="source_id" id="patientIdInput"
                                           value="<?php echo $form_data['source_id']; ?>"
                                           placeholder="معرف المريض (اختياري)">
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <!-- قسم الصادر -->
                    <div id="outgoingSection" class="dynamic-section <?php echo $form_data['direction'] == 'OUTGOING' ? 'active' : ''; ?>">
                        <div class="mb-4">
                            <h5 class="fw-bold mb-3"><i class="bi bi-tag text-success me-2"></i>نوع المصروف</h5>
                            </div>
                            
                            <div class="form-group">
                                <label class="form-label required"><i class="bi bi-box"></i> نوع المصدر</label>
                                <select class="form-select" name="source_type" id="sourceTypeSelect">
                                    <option value="SUPPLIER" <?php echo $form_data['source_type'] == 'SUPPLIER' ? 'selected' : ''; ?>>مورد</option>
                                    <option value="EMPLOYEE" <?php echo $form_data['source_type'] == 'EMPLOYEE' ? 'selected' : ''; ?>>موظف (راتب)</option>
                                    <option value="EXPENSE" <?php echo $form_data['source_type'] == 'EXPENSE' ? 'selected' : ''; ?>>مصروف تشغيلي</option>
                                    <option value="LAB" <?php echo $form_data['source_type'] == 'LAB' ? 'selected' : ''; ?>>مخبر</option>
                                    <option value="OTHER" <?php echo $form_data['source_type'] == 'OTHER' ? 'selected' : ''; ?>>أخرى</option>
                                </select>
                            </div>
                        </div>
                        
                        <!-- قسم المورد -->
                        <div id="supplierSection" class="dynamic-subsection" data-type="SUPPLIER">
                            <div class="mb-4">
                                <h5 class="fw-bold mb-3"><i class="bi bi-building text-success me-2"></i>معلومات المورد</h5>
                                
                                <div class="form-group">
                                    <label class="form-label"><i class="bi bi-receipt"></i> فاتورة المورد (اختياري)</label>
                                    <select class="form-select" name="supplier_invoice_id" id="supplierInvoiceSelect">
                                        <option value="0">-- بدون فاتورة --</option>
                                        <?php foreach ($supplier_invoices as $inv): ?>
                                        <option value="<?php echo $inv['id']; ?>" <?php echo $form_data['supplier_invoice_id'] == $inv['id'] ? 'selected' : ''; ?>
                                                data-supplier-id="<?php echo $inv['supplier_id']; ?>"
                                                data-supplier-name="<?php echo htmlspecialchars($inv['supplier_name']); ?>"
                                                data-remaining="<?php echo $inv['remaining_amount']; ?>"
                                                data-currency="<?php echo htmlspecialchars($inv['currency']); ?>">
                                            <?php echo htmlspecialchars($inv['invoice_number']); ?> - 
                                            <?php echo htmlspecialchars($inv['supplier_name']); ?> - 
                                            المتبقي: <?php echo number_format($inv['remaining_amount'], 2); ?> <?php echo htmlspecialchars($inv['currency']); ?>
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                
                                <div class="d-flex gap-3 flex-wrap">
                                    <div class="flex-fill" style="min-width:200px">
                                        <label class="form-label required"><i class="bi bi-building"></i> اسم المورد</label>
                                        <input type="text" class="form-control" name="source_name" id="supplierNameInput"
                                               value="<?php echo htmlspecialchars($form_data['source_name']); ?>"
                                               placeholder="أدخل اسم المورد">
                                    </div>
                                    <div class="flex-fill" style="min-width:200px">
                                        <label class="form-label"><i class="bi bi-hash"></i> معرف المورد</label>
                                        <input type="number" class="form-control" name="source_id" id="supplierIdInput"
                                               value="<?php echo $form_data['source_id']; ?>"
                                               placeholder="معرف المورد (اختياري)">
                                    </div>
                                </div>
                            </div>
                        </div>
                        
                        <!-- قسم الموظف -->
                        <div id="employeeSection" class="dynamic-subsection" data-type="EMPLOYEE" style="display: none;">
                            <div class="mb-4">
                                <h5 class="fw-bold mb-3"><i class="bi bi-person-badge text-success me-2"></i>معلومات الموظف</h5>
                                
                                <div class="form-group">
                                    <label class="form-label required"><i class="bi bi-person"></i> الموظف</label>
                                    <select class="form-select" name="employee_id" id="employeeSelect">
                                        <option value="0">-- اختر الموظف --</option>
                                        <?php foreach ($employees as $emp): ?>
                                        <option value="<?php echo $emp['id']; ?>" <?php echo $form_data['employee_id'] == $emp['id'] ? 'selected' : ''; ?>
                                                data-name="<?php echo htmlspecialchars($emp['first_name'] . ' ' . ($emp['father_name'] ?? '') . ' ' . $emp['last_name']); ?>"
                                                data-salary="<?php echo $emp['base_salary']; ?>">
                                            <?php echo htmlspecialchars($emp['first_name'] . ' ' . ($emp['father_name'] ?? '') . ' ' . $emp['last_name']); ?>
                                            (<?php echo htmlspecialchars($emp['employee_number']); ?>)
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                
                                <input type="hidden" name="source_name" id="employeeNameInput">
                                <input type="hidden" name="source_id" id="employeeIdInput">
                            </div>
                        </div>
                        
                        <!-- قسم المصروف التشغيلي -->
                        <div id="expenseSection" class="dynamic-subsection" data-type="EXPENSE" style="display: none;">
                            <div class="mb-4">
                                <h5 class="fw-bold mb-3"><i class="bi bi-receipt text-success me-2"></i>معلومات المصروف</h5>
                                
                                <div class="d-flex gap-3 flex-wrap">
                                    <div class="flex-fill" style="min-width:200px">
                                        <label class="form-label required"><i class="bi bi-tag"></i> فئة المصروف</label>
                                        <select class="form-select" name="expense_category_id" id="expenseCategorySelect">
                                            <option value="0">-- اختر الفئة --</option>
                                            <?php foreach ($expense_types as $cat): ?>
                                            <option value="<?php echo $cat['id']; ?>" <?php echo $form_data['expense_category_id'] == $cat['id'] ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($cat['category_name_ar']); ?>
                                            </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="flex-fill" style="min-width:200px">
                                        <label class="form-label"><i class="bi bi-upc-scan"></i> رقم الإيصال</label>
                                        <input type="text" class="form-control" name="receipt_number"
                                               value="<?php echo htmlspecialchars($form_data['receipt_number']); ?>"
                                               placeholder="رقم الإيصال (اختياري)">
                                    </div>
                                </div>
                                
                                <div class="form-group">
                                    <label class="form-label required"><i class="bi bi-chat-text"></i> وصف المصروف</label>
                                    <textarea class="form-control" name="expense_description" rows="2"
                                              placeholder="وصف المصروف"><?php echo htmlspecialchars($form_data['expense_description']); ?></textarea>
                                </div>
                                
                                <input type="hidden" name="source_name" id="expenseNameInput">
                            </div>
                        </div>
                        
                        <!-- قسم مخبر -->
                        <div id="labSection" class="dynamic-subsection" data-type="LAB" style="display: none;">
                            <div class="mb-4">
                                <h5 class="fw-bold mb-3"><i class="bi bi-flask text-success me-2"></i>معلومات المخبر</h5>
                                
                                <div class="d-flex gap-3 flex-wrap">
                                    <div class="flex-fill" style="min-width:200px">
                                        <label class="form-label required"><i class="bi bi-building"></i> اسم المخبر</label>
                                        <input type="text" class="form-control" name="source_name" id="labNameInput"
                                               value="<?php echo htmlspecialchars($form_data['source_name']); ?>"
                                               placeholder="أدخل اسم المخبر">
                                    </div>
                                    <div class="flex-fill" style="min-width:200px">
                                        <label class="form-label"><i class="bi bi-hash"></i> معرف المخبر</label>
                                        <input type="number" class="form-control" name="source_id"
                                               value="<?php echo $form_data['source_id']; ?>"
                                               placeholder="معرف المخبر (اختياري)">
                                    </div>
                                </div>
                            </div>
                        </div>
                        
                        <!-- قسم أخرى -->
                        <div id="otherSection" class="dynamic-subsection" data-type="OTHER" style="display: none;">
                            <div class="mb-4">
                                <h5 class="fw-bold mb-3"><i class="bi bi-box text-success me-2"></i>معلومات عامة</h5>
                                
                                <div class="form-group">
                                    <label class="form-label required"><i class="bi bi-person"></i> اسم المستلم/الجهة</label>
                                    <input type="text" class="form-control" name="source_name"
                                           value="<?php echo htmlspecialchars($form_data['source_name']); ?>"
                                           placeholder="أدخل اسم المستلم أو الجهة">
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <!-- قسم معلومات الدفع (مشترك) -->
                    <div class="mb-4">
                        <h5 class="fw-bold mb-3"><i class="bi bi-cash-stack text-success me-2"></i>معلومات الدفع</h5>
                        
                        <div class="d-flex gap-3 flex-wrap">
                            <div class="flex-fill" style="min-width:200px">
                                <label class="form-label required"><i class="bi bi-credit-card"></i> طريقة الدفع</label>
                                <select class="form-select" name="payment_method" id="paymentMethodSelect" required>
                                    <option value="">اختر طريقة الدفع</option>
                                    <?php foreach ($payment_methods as $pm): ?>
                                    <option value="<?php echo $pm['method_code']; ?>" 
                                            <?php echo $form_data['payment_method'] == $pm['method_code'] ? 'selected' : ''; ?>>
                                        <i class="<?php echo $pm['method_icon']; ?>"></i>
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
                        
                        <!-- بطاقة تحويل العملة -->
                        <div class="card border-0 bg-light mb-3">
                            <div class="card-body">
                                <div class="fw-bold mb-3">
                                    <i class="bi bi-arrow-left-right text-warning"></i>
                                    <span> تحويل العملة</span>
                                </div>
                                
                                <div class="d-flex align-items-end gap-3 flex-wrap">
                                    <div class="flex-fill" style="min-width:200px">
                                        <label class="form-label required"><i class="bi bi-cash"></i> المبلغ</label>
                                        <input type="number" step="0.01" class="form-control" name="amount" id="amountInput"
                                               value="<?php echo $form_data['amount'] ? number_format($form_data['amount'], 2, '.', '') : ''; ?>"
                                               placeholder="0.00">
                                        <select class="form-select mt-2" name="currency" id="currencySelect">
                                            <?php foreach ($currencies as $curr): ?>
                                            <option value="<?php echo $curr; ?>" <?php echo $form_data['currency'] == $curr ? 'selected' : ''; ?>>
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
                                        <input type="number" step="0.01" class="form-control" name="amount_in_usd" id="amountInUsdInput"
                                               value="<?php echo $form_data['amount_in_usd'] ? number_format($form_data['amount_in_usd'], 2, '.', '') : ''; ?>"
                                               placeholder="0.00">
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
                        
                        <!-- حقول إضافية للتحويلات البنكية والشيكات -->
                        <div id="bankFields" style="display: none;">
                            <div class="d-flex gap-3 flex-wrap">
                                <div class="flex-fill" style="min-width:200px">
                                    <label class="form-label"><i class="bi bi-building"></i> اسم البنك</label>
                                    <input type="text" class="form-control" name="bank_name"
                                           value="<?php echo htmlspecialchars($form_data['bank_name']); ?>"
                                           placeholder="اسم البنك">
                                </div>
                                <div class="flex-fill" style="min-width:200px">
                                    <label class="form-label"><i class="bi bi-upc-scan"></i> رقم المرجع</label>
                                    <input type="text" class="form-control" name="reference_number"
                                           value="<?php echo htmlspecialchars($form_data['reference_number']); ?>"
                                           placeholder="رقم الحوالة / الشيك">
                                </div>
                            </div>
                        </div>
                        
                        <div id="checkFields" style="display: none;">
                            <div class="d-flex gap-3 flex-wrap">
                                <div class="flex-fill" style="min-width:200px">
                                    <label class="form-label"><i class="bi bi-upc-scan"></i> رقم الشيك</label>
                                    <input type="text" class="form-control" name="check_number"
                                           value="<?php echo htmlspecialchars($form_data['check_number']); ?>"
                                           placeholder="رقم الشيك">
                                </div>
                                <div class="flex-fill" style="min-width:200px">
                                    <label class="form-label"><i class="bi bi-calendar"></i> تاريخ الشيك</label>
                                    <input type="date" class="form-control" name="check_date"
                                           value="<?php echo htmlspecialchars($form_data['check_date']); ?>">
                                </div>
                            </div>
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
                            <i class="bi bi-save"></i> حفظ الدفعة
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>

<script>
// ==================== أسعار الصرف الافتراضية ====================
const defaultRates = <?php echo json_encode($default_rates); ?>;
let updating = false;
let currentExchangeRate = 1;

// ==================== عناصر DOM ====================
const directionBtns = document.querySelectorAll('.direction-btn');
const directionInput = document.getElementById('directionInput');
const incomingSection = document.getElementById('incomingSection');
const outgoingSection = document.getElementById('outgoingSection');
const sourceTypeSelect = document.getElementById('sourceTypeSelect');
const paymentMethodSelect = document.getElementById('paymentMethodSelect');
const amountInput = document.getElementById('amountInput');
const amountInUsdInput = document.getElementById('amountInUsdInput');
const currencySelect = document.getElementById('currencySelect');
const calculatedRateSpan = document.getElementById('calculatedRate');
const defaultRateDisplaySpan = document.getElementById('defaultRateDisplay');
const rateWarningDiv = document.getElementById('rateWarning');
const warningMessageSpan = document.getElementById('warningMessage');
const bankFields = document.getElementById('bankFields');
const checkFields = document.getElementById('checkFields');

// عناصر الوارد
const invoiceSelect = document.getElementById('invoiceSelect');
const patientNameInput = document.getElementById('patientNameInput');
const patientIdInput = document.getElementById('patientIdInput');

// عناصر الصادر
const supplierInvoiceSelect = document.getElementById('supplierInvoiceSelect');
const supplierNameInput = document.getElementById('supplierNameInput');
const supplierIdInput = document.getElementById('supplierIdInput');
const employeeSelect = document.getElementById('employeeSelect');
const employeeNameInput = document.getElementById('employeeNameInput');
const employeeIdInput = document.getElementById('employeeIdInput');
const expenseCategorySelect = document.getElementById('expenseCategorySelect');
const expenseNameInput = document.getElementById('expenseNameInput');
const labNameInput = document.getElementById('labNameInput');

// ==================== دوال تحويل العملة ====================
function formatRate(rate, currency) {
    return currency === 'SYP' ? rate.toFixed(2) : rate.toFixed(4);
}

function displayExchangeRate(rate) {
    const currency = currencySelect.value;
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
    const currency = currencySelect.value;
    const defaultRate = defaultRates[currency] || 1;
    if (defaultRateDisplaySpan) {
        const formattedRate = formatRate(defaultRate, currency);
        defaultRateDisplaySpan.innerHTML = `1 ${currency} = ${formattedRate} USD`;
    }
}

function updateExchangeRateFromFields() {
    const amount = parseFloat(amountInput.value);
    const amountInUsd = parseFloat(amountInUsdInput.value);
    
    if (!isNaN(amount) && amount > 0 && !isNaN(amountInUsd) && amountInUsd > 0) {
        const newRate = amount / amountInUsd;
        if (newRate > 0 && Math.abs(newRate - currentExchangeRate) > 0.0001) {
            currentExchangeRate = newRate;
            displayExchangeRate(currentExchangeRate);
            return true;
        }
    }
    return false;
}

function calculateUsdFromAmount() {
    const amount = parseFloat(amountInput.value);
    if (!isNaN(amount) && amount > 0 && currentExchangeRate > 0) {
        const usdValue = amount / currentExchangeRate;
        amountInUsdInput.value = usdValue.toFixed(2);
    } else if (amount === 0 || isNaN(amount)) {
        amountInUsdInput.value = '';
    }
}

function calculateAmountFromUsd() {
    const amountInUsd = parseFloat(amountInUsdInput.value);
    if (!isNaN(amountInUsd) && amountInUsd > 0 && currentExchangeRate > 0) {
        const amountValue = amountInUsd * currentExchangeRate;
        amountInput.value = amountValue.toFixed(2);
    } else if (amountInUsd === 0 || isNaN(amountInUsd)) {
        amountInput.value = '';
    }
}

function onAmountChange() {
    if (updating) return;
    updating = true;
    
    const amount = parseFloat(amountInput.value);
    if (!isNaN(amount) && amount > 0) {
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
    
    const currency = currencySelect.value;
    const defaultRate = defaultRates[currency] || 1;
    
    currentExchangeRate = defaultRate;
    displayExchangeRate(currentExchangeRate);
    updateDefaultRateDisplay();
    
    const amount = parseFloat(amountInput.value);
    const amountInUsd = parseFloat(amountInUsdInput.value);
    
    if (!isNaN(amount) && amount > 0) {
        calculateUsdFromAmount();
    } else if (!isNaN(amountInUsd) && amountInUsd > 0) {
        calculateAmountFromUsd();
    }
    
    updating = false;
}

// ==================== دوال عرض الأقسام ====================
function toggleDirection() {
    const direction = directionInput.value;
    
    if (direction === 'INCOMING') {
        incomingSection.classList.add('active');
        outgoingSection.classList.remove('active');
    } else {
        incomingSection.classList.remove('active');
        outgoingSection.classList.add('active');
        updateSubsections();
    }
}

function updateSubsections() {
    const sourceType = sourceTypeSelect.value;
    const subsections = document.querySelectorAll('.dynamic-subsection');
    
    subsections.forEach(section => {
        if (section.getAttribute('data-type') === sourceType) {
            section.style.display = 'block';
        } else {
            section.style.display = 'none';
        }
    });
}

// ==================== تحديث بيانات الفاتورة (وارد) ====================
function updateInvoiceInfo() {
    const selectedOption = invoiceSelect.options[invoiceSelect.selectedIndex];
    
    if (invoiceSelect.value != '0') {
        const remaining = parseFloat(selectedOption.getAttribute('data-remaining'));
        const patientFullName = selectedOption.getAttribute('data-patient-name');
        const patientNum = selectedOption.getAttribute('data-patient-number');
        const pId = selectedOption.getAttribute('data-patient-id');
        
        if (patientFullName && patientNameInput) {
            patientNameInput.value = patientFullName;
            patientNameInput.readOnly = true;
        } else if (patientNameInput) {
            patientNameInput.readOnly = false;
        }
        
        if (patientIdInput && pId) {
            patientIdInput.value = pId;
        }
        
        if (amountInUsdInput) {
            amountInUsdInput.max = remaining;
            amountInUsdInput.placeholder = `الحد الأقصى ${remaining.toFixed(2)} USD`;
            
            const currentAmount = parseFloat(amountInUsdInput.value);
            if (!isNaN(currentAmount) && currentAmount > remaining) {
                amountInUsdInput.value = remaining.toFixed(2);
                onUsdChange();
            }
        }
    } else {
        if (patientNameInput) patientNameInput.readOnly = false;
        if (patientIdInput) patientIdInput.value = 0;
        if (amountInUsdInput) {
            amountInUsdInput.max = '';
            amountInUsdInput.placeholder = '0.00';
        }
    }
}

// ==================== تحديث بيانات فاتورة المورد ====================
function updateSupplierInvoiceInfo() {
    const selectedOption = supplierInvoiceSelect.options[supplierInvoiceSelect.selectedIndex];
    
    if (supplierInvoiceSelect.value != '0') {
        const remaining = parseFloat(selectedOption.getAttribute('data-remaining'));
        const supplierName = selectedOption.getAttribute('data-supplier-name');
        const sId = selectedOption.getAttribute('data-supplier-id');
        
        if (supplierName && supplierNameInput) {
            supplierNameInput.value = supplierName;
            supplierNameInput.readOnly = true;
        } else if (supplierNameInput) {
            supplierNameInput.readOnly = false;
        }
        
        if (supplierIdInput && sId) {
            supplierIdInput.value = sId;
        }
        
        if (amountInUsdInput) {
            amountInUsdInput.max = remaining;
            amountInUsdInput.placeholder = `الحد الأقصى ${remaining.toFixed(2)} USD`;
            
            const currentAmount = parseFloat(amountInUsdInput.value);
            if (!isNaN(currentAmount) && currentAmount > remaining) {
                amountInUsdInput.value = remaining.toFixed(2);
                onUsdChange();
            }
        }
    } else {
        if (supplierNameInput) supplierNameInput.readOnly = false;
        if (supplierIdInput) supplierIdInput.value = 0;
        if (amountInUsdInput) {
            amountInUsdInput.max = '';
            amountInUsdInput.placeholder = '0.00';
        }
    }
}

// ==================== تحديث بيانات الموظف ====================
function updateEmployeeInfo() {
    const selectedOption = employeeSelect.options[employeeSelect.selectedIndex];
    
    if (employeeSelect.value != '0') {
        const empName = selectedOption.getAttribute('data-name');
        const empId = employeeSelect.value;
        
        if (employeeNameInput) employeeNameInput.value = empName;
        if (employeeIdInput) employeeIdInput.value = empId;
        
        // اقتراح الراتب الأساسي كقيمة افتراضية
        const baseSalary = parseFloat(selectedOption.getAttribute('data-salary'));
        if (baseSalary > 0 && amountInUsdInput && !amountInUsdInput.value) {
            amountInUsdInput.value = baseSalary.toFixed(2);
            onUsdChange();
        }
    }
}

// ==================== تحديث بيانات المصروف ====================
function updateExpenseInfo() {
    const selectedOption = expenseCategorySelect.options[expenseCategorySelect.selectedIndex];
    if (expenseNameInput && selectedOption && selectedOption.value != '0') {
        expenseNameInput.value = selectedOption.text;
    }
}

// ==================== عرض حقول البنك/شيك ====================
function updatePaymentMethodFields() {
    const method = paymentMethodSelect.value;
    
    if (method === 'BANK_TRANSFER') {
        if (bankFields) bankFields.style.display = 'block';
        if (checkFields) checkFields.style.display = 'none';
    } else if (method === 'CHECK') {
        if (bankFields) bankFields.style.display = 'block';
        if (checkFields) checkFields.style.display = 'block';
    } else {
        if (bankFields) bankFields.style.display = 'none';
        if (checkFields) checkFields.style.display = 'none';
    }
}

// ==================== ربط الأحداث ====================
directionBtns.forEach(btn => {
    btn.addEventListener('click', function() {
        directionBtns.forEach(b => b.classList.remove('active'));
        this.classList.add('active');
        directionInput.value = this.getAttribute('data-direction');
        toggleDirection();
    });
});

if (sourceTypeSelect) sourceTypeSelect.addEventListener('change', updateSubsections);
if (invoiceSelect) invoiceSelect.addEventListener('change', updateInvoiceInfo);
if (supplierInvoiceSelect) supplierInvoiceSelect.addEventListener('change', updateSupplierInvoiceInfo);
if (employeeSelect) employeeSelect.addEventListener('change', updateEmployeeInfo);
if (expenseCategorySelect) expenseCategorySelect.addEventListener('change', updateExpenseInfo);
if (paymentMethodSelect) paymentMethodSelect.addEventListener('change', updatePaymentMethodFields);
if (amountInput) amountInput.addEventListener('input', onAmountChange);
if (amountInUsdInput) amountInUsdInput.addEventListener('input', onUsdChange);
if (currencySelect) currencySelect.addEventListener('change', onCurrencyChange);

// ==================== التحقق من صحة النموذج ====================
document.getElementById('paymentForm')?.addEventListener('submit', function(e) {
    const amount = parseFloat(amountInput?.value);
    const amountInUsd = parseFloat(amountInUsdInput?.value);
    const paymentMethod = paymentMethodSelect?.value;
    const direction = directionInput?.value;
    const sourceName = direction === 'INCOMING' 
        ? patientNameInput?.value.trim() 
        : (sourceTypeSelect?.value === 'SUPPLIER' ? supplierNameInput?.value.trim() :
           (sourceTypeSelect?.value === 'EXPENSE' ? (document.querySelector('[name="expense_description"]')?.value.trim() || expenseNameInput?.value.trim()) :
            (sourceTypeSelect?.value === 'EMPLOYEE' ? employeeNameInput?.value.trim() :
             (sourceTypeSelect?.value === 'LAB' ? labNameInput?.value.trim() :
              document.querySelector('[name="source_name"]')?.value.trim()))));
    
    if (isNaN(amount) || amount <= 0) {
        e.preventDefault();
        Swal.fire({ icon: 'error', title: 'خطأ', text: 'يرجى إدخال مبلغ صحيح أكبر من صفر', confirmButtonColor: '#28a745' });
        return false;
    }
    
    if (isNaN(amountInUsd) || amountInUsd <= 0) {
        e.preventDefault();
        Swal.fire({ icon: 'error', title: 'خطأ', text: 'يرجى إدخال المعادل بالدولار', confirmButtonColor: '#28a745' });
        return false;
    }
    
    if (!paymentMethod) {
        e.preventDefault();
        Swal.fire({ icon: 'error', title: 'خطأ', text: 'يرجى اختيار طريقة الدفع', confirmButtonColor: '#28a745' });
        return false;
    }
    
    if (!sourceName) {
        e.preventDefault();
        Swal.fire({ icon: 'error', title: 'خطأ', text: 'يرجى إدخال اسم المصدر', confirmButtonColor: '#28a745' });
        return false;
    }
    
    const submitBtn = document.getElementById('submitBtn');
    submitBtn.disabled = true;
    submitBtn.innerHTML = '<span class="loading-spinner"></span> جاري الحفظ...';
});

// ==================== تهيئة الصفحة ====================
document.addEventListener('DOMContentLoaded', function() {
    updateDefaultRateDisplay();
    displayExchangeRate(currentExchangeRate);
    toggleDirection();
    updateSubsections();
    updatePaymentMethodFields();
    
    // تحديث الحقل المخفي عند تغيير وصف المصروف
    const expenseDesc = document.querySelector('[name="expense_description"]');
    if (expenseDesc) {
        expenseDesc.addEventListener('input', function() {
            if (expenseNameInput && this.value.trim()) {
                expenseNameInput.value = this.value.trim();
            }
        });
    }
    
    const amountVal = parseFloat(amountInput?.value);
    const amountInUsdVal = parseFloat(amountInUsdInput?.value);
    
    if (!isNaN(amountVal) && amountVal > 0) {
        onAmountChange();
    } else if (!isNaN(amountInUsdVal) && amountInUsdVal > 0) {
        onUsdChange();
    }
});
</script>

<?php include '../../includes/footer.php'; ?>
</body>
</html>