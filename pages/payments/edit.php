<?php
/**
 * صفحة تعديل دفعة (وارد/صادر) - ClinicFlow System
 * الإصدار: 1.0.0
 */

if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

checkPermission('payments', 'allow_edit');

$payment_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($payment_id <= 0) {
    showMessage('danger', 'معرف الدفعة غير صحيح.', 'payments.php');
    exit;
}

// ==================== جلب بيانات الدفعة ====================
$payment = null;
try {
    $stmt = $pdo->prepare("SELECT * FROM payments WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([$payment_id]);
    $payment = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$payment) {
        showMessage('danger', 'الدفعة غير موجودة أو تم حذفها.', 'payments.php');
        exit;
    }

    if (!canEditResource('payment', $payment_id)) {
        showMessage('danger', 'لا تملك صلاحية تعديل هذه الدفعة.', 'payments.php');
        exit;
    }
} catch (PDOException $e) {
    error_log("Error fetching payment: " . $e->getMessage());
    showMessage('danger', 'حدث خطأ في جلب بيانات الدفعة.', 'payments.php');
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

function getAllSuppliers($pdo) {
    $suppliers = [];
    try {
        $stmt = $pdo->query("SELECT id, supplier_name, supplier_code, phone, email FROM suppliers WHERE deleted_at IS NULL ORDER BY supplier_name");
        $suppliers = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("خطأ في جلب الموردين: " . $e->getMessage());
    }
    return $suppliers;
}

function getAllPatients($pdo) {
    $patients = [];
    try {
        $stmt = $pdo->query("SELECT id, first_name, father_name, last_name, patient_number, phone FROM patients WHERE deleted_at IS NULL ORDER BY first_name");
        $patients = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("خطأ في جلب المرضى: " . $e->getMessage());
    }
    return $patients;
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

// ==================== جلب البيانات ====================
$default_rates = getDefaultExchangeRates($pdo);
$currencies = array_keys($default_rates);
$payment_methods = getPaymentMethods($pdo);
$invoices = getUnpaidInvoices($pdo);
$supplier_invoices = getUnpaidSupplierInvoices($pdo);
$employees = getActiveEmployees($pdo);
$expense_types = getExpenseCategories($pdo);
$suppliers = getAllSuppliers($pdo);
$patients = getAllPatients($pdo);
$clinic_info = getClinicInfo($pdo);

// ==================== معالجة النموذج ====================
$errors = [];
$form_data = [
    'direction' => $payment['direction'],
    'payment_type_id' => $payment['payment_type_id'] ?? 0,
    'source_type' => $payment['source_type'] ?? 'PATIENT',
    'source_id' => $payment['source_id'] ?? 0,
    'source_name' => '',
    'amount' => (float)$payment['amount'],
    'currency' => $payment['currency'] ?? 'USD',
    'amount_in_usd' => (float)($payment['amount_in_base_currency'] ?? $payment['amount_in_usd'] ?? 0),
    'exchange_rate' => $payment['exchange_rate'] ?? 1,
    'payment_method' => $payment['payment_method'] ?? 'CASH',
    'payment_date' => $payment['payment_date'] ?? date('Y-m-d'),
    'reference_number' => $payment['reference_number'] ?? $payment['bank_reference'] ?? '',
    'bank_name' => $payment['bank_name'] ?? $payment['check_bank'] ?? '',
    'check_number' => $payment['check_number'] ?? '',
    'check_date' => $payment['check_date'] ?? '',
    'notes' => $payment['notes'] ?? '',
    'invoice_id' => $payment['invoice_id'] ?? 0,
    'supplier_invoice_id' => 0,
    'employee_id' => 0,
    'expense_category_id' => 0,
    'expense_description' => '',
    'receipt_number' => $payment['receipt_number'] ?? '',
    'status' => $payment['status'] ?? 'COMPLETED'
];

// محاولة تحديد اسم المصدر بناءً على source_type
if ($form_data['source_type'] == 'PATIENT' && $form_data['source_id'] > 0) {
    try {
        $stmt = $pdo->prepare("SELECT CONCAT(first_name, ' ', IFNULL(father_name, ''), ' ', last_name) as name FROM patients WHERE id = ?");
        $stmt->execute([$form_data['source_id']]);
        $name = $stmt->fetchColumn();
        if ($name) $form_data['source_name'] = $name;
    } catch (PDOException $e) { error_log("payments/edit.php source lookup: " . $e->getMessage()); }
} elseif ($form_data['source_type'] == 'SUPPLIER' && $form_data['source_id'] > 0) {
    try {
        $stmt = $pdo->prepare("SELECT supplier_name FROM suppliers WHERE id = ?");
        $stmt->execute([$form_data['source_id']]);
        $name = $stmt->fetchColumn();
        if ($name) $form_data['source_name'] = $name;
    } catch (PDOException $e) { error_log("payments/edit.php source lookup: " . $e->getMessage()); }
} elseif ($form_data['source_type'] == 'EMPLOYEE' && $form_data['source_id'] > 0) {
    try {
        $stmt = $pdo->prepare("SELECT CONCAT(first_name, ' ', IFNULL(father_name, ''), ' ', last_name) as name FROM employees WHERE id = ?");
        $stmt->execute([$form_data['source_id']]);
        $name = $stmt->fetchColumn();
        if ($name) $form_data['source_name'] = $name;
    } catch (PDOException $e) { error_log("payments/edit.php source lookup: " . $e->getMessage()); }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!isset($_POST['csrf_token']) || !verifyCSRFToken($_POST['csrf_token'])) {
        $errors[] = "طلب غير صالح. يرجى تحديث الصفحة والمحاولة مرة أخرى.";
    } else {
        $form_data['direction'] = isset($_POST['direction']) ? $_POST['direction'] : $payment['direction'];
        $form_data['source_type'] = isset($_POST['source_type']) ? $_POST['source_type'] : $payment['source_type'];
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
        $form_data['status'] = isset($_POST['status']) ? $_POST['status'] : 'COMPLETED';
        $form_data['receipt_number'] = isset($_POST['receipt_number']) ? trim($_POST['receipt_number']) : '';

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

        if (empty($form_data['source_name'])) {
            $errors[] = "يرجى إدخال اسم المصدر";
        }

        if ($form_data['amount_in_usd'] <= 0) {
            $errors[] = "يرجى إدخال مبلغ صحيح أكبر من صفر";
        }

        if (empty($form_data['payment_method'])) {
            $errors[] = "يرجى اختيار طريقة الدفع";
        }

        if (empty($errors)) {
            try {
                $pdo->beginTransaction();

                $stmt = $pdo->prepare("
                    UPDATE payments SET
                        payment_type_id = ?,
                        direction = ?,
                        source_type = ?,
                        source_id = ?,
                        amount = ?,
                        currency = ?,
                        exchange_rate = ?,
                        amount_in_base_currency = ?,
                        payment_method = ?,
                        payment_date = ?,
                        receipt_number = ?,
                        bank_reference = ?,
                        check_number = ?,
                        check_date = ?,
                        invoice_id = ?,
                        notes = ?,
                        status = ?,
                        updated_by = ?,
                        updated_at = NOW()
                    WHERE id = ?
                ");

                $stmt->execute([
                    $form_data['payment_type_id'] ?: 1,
                    $form_data['direction'],
                    $form_data['source_type'],
                    $form_data['source_id'] > 0 ? $form_data['source_id'] : null,
                    $form_data['amount'],
                    $form_data['currency'],
                    $exchange_rate ?: 1,
                    $form_data['amount_in_usd'],
                    $form_data['payment_method'],
                    $form_data['payment_date'],
                    $form_data['receipt_number'] ?: null,
                    $form_data['reference_number'] ?: null,
                    $form_data['check_number'] ?: null,
                    $form_data['check_date'] ?: null,
                    $form_data['invoice_id'] > 0 ? $form_data['invoice_id'] : null,
                    $form_data['notes'] ?: null,
                    $form_data['status'],
                    $_SESSION['user_id'],
                    $payment_id
                ]);

                logAudit($pdo, 'UPDATE', 'payments', $payment_id, [
                    'old_amount' => $payment['amount'],
                    'old_currency' => $payment['currency'],
                    'old_status' => $payment['status']
                ], [
                    'new_amount' => $form_data['amount'],
                    'new_currency' => $form_data['currency'],
                    'new_status' => $form_data['status']
                ]);

                $pdo->commit();

                $_SESSION['success'] = "تم تعديل الدفعة بنجاح. رقم الدفعة: {$payment['payment_number']}";
                header("Location: payments.php");
                exit;

            } catch (PDOException $e) {
                $pdo->rollBack();
                $errors[] = "حدث خطأ في حفظ التعديلات: ";
                error_log("Error updating payment: " . $e->getMessage());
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
    <title>تعديل دفعة | <?php echo htmlspecialchars($clinic_info['name_ar'] ?? 'ClinicFlow'); ?></title>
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
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-pencil-square me-2"></i> تعديل دفعة</h2>
                <p class="mb-0 small">رقم الدفعة: <?php echo htmlspecialchars($payment['payment_number']); ?> — تاريخ الإنشاء: <?php echo date('Y/m/d', strtotime($payment['created_at'])); ?></p>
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

                <div class="mb-4 p-3 bg-light rounded-3 border-start border-4 border-warning">
                    <div class="row g-3">
                        <div class="col">
                            <span class="small text-muted d-block"><i class="bi bi-hash"></i> رقم الدفعة:</span>
                            <span class="fw-bold"><?php echo htmlspecialchars($payment['payment_number']); ?></span>
                        </div>
                        <div class="col">
                            <span class="small text-muted d-block"><i class="bi bi-cash"></i> المبلغ الأصلي:</span>
                            <span class="fw-bold"><?php echo number_format($payment['amount'], 2); ?> <?php echo htmlspecialchars($payment['currency']); ?></span>
                        </div>
                        <div class="col">
                            <span class="small text-muted d-block"><i class="bi bi-currency-dollar"></i> المعادل بالدولار:</span>
                            <span class="fw-bold"><?php echo number_format($payment['amount_in_base_currency'], 2); ?> USD</span>
                        </div>
                        <div class="col">
                            <span class="small text-muted d-block"><i class="bi bi-calendar"></i> تاريخ الدفع الأصلي:</span>
                            <span class="fw-bold"><?php echo date('Y/m/d', strtotime($payment['payment_date'])); ?></span>
                        </div>
                    </div>
                </div>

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
                                    <?php if ($payment['invoice_id']): ?>
                                    <option value="<?php echo $payment['invoice_id']; ?>" selected
                                            data-patient-id="<?php echo $form_data['source_id']; ?>"
                                            data-patient-name="<?php echo htmlspecialchars($form_data['source_name']); ?>"
                                            data-remaining="0">
                                        الفاتورة الحالية (ID: <?php echo $payment['invoice_id']; ?>)
                                    </option>
                                    <?php endif; ?>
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
                                <div class="flex-fill" style="min-width:250px">
                                    <label class="form-label required"><i class="bi bi-person-badge"></i> اسم المريض</label>
                                    <input type="text" class="form-control" name="source_name" id="patientNameInput"
                                           value="<?php echo htmlspecialchars($form_data['source_name']); ?>"
                                           placeholder="ابحث عن المريض..." list="patientList"
                                           oninput="autoFillPatient(this.value)">
                                    <datalist id="patientList">
                                        <?php foreach ($patients as $p): ?>
                                        <option value="<?php echo htmlspecialchars($p['first_name'] . ' ' . ($p['father_name'] ?? '') . ' ' . $p['last_name'] . ' - ' . $p['patient_number']); ?>"
                                                data-id="<?php echo $p['id']; ?>"
                                                data-name="<?php echo htmlspecialchars($p['first_name'] . ' ' . ($p['father_name'] ?? '') . ' ' . $p['last_name']); ?>">
                                        <?php endforeach; ?>
                                    </datalist>
                                </div>
                                <div class="flex-fill" style="min-width:120px">
                                    <label class="form-label"><i class="bi bi-folder"></i> معرف المريض</label>
                                    <input type="number" class="form-control" name="source_id" id="patientIdInput"
                                           value="<?php echo $form_data['source_id']; ?>"
                                           placeholder="معرف المريض">
                                </div>
                            </div>
                            <div class="help-text mt-1">ابدأ بكتابة اسم المريض أو رقم الملف وسيتم اقتراح القائمة</div>
                        </div>
                    </div>

                    <!-- قسم الصادر -->
                    <div id="outgoingSection" class="dynamic-section <?php echo $form_data['direction'] == 'OUTGOING' ? 'active' : ''; ?>">
                        <div class="mb-4">
                            <h5 class="fw-bold mb-3"><i class="bi bi-tag text-success me-2"></i>نوع المصروف</h5>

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
                        <div id="supplierSection" class="dynamic-subsection" data-type="SUPPLIER" <?php echo $form_data['source_type'] == 'SUPPLIER' ? '' : 'style="display:none"'; ?>>
                            <div class="mb-4">
                                <h5 class="fw-bold mb-3"><i class="bi bi-building text-success me-2"></i>معلومات المورد</h5>

                                <div class="form-group">
                                    <label class="form-label"><i class="bi bi-receipt"></i> فاتورة المورد (اختياري)</label>
                                    <select class="form-select" name="supplier_invoice_id" id="supplierInvoiceSelect">
                                        <option value="0">-- بدون فاتورة --</option>
                                        <?php foreach ($supplier_invoices as $inv): ?>
                                        <option value="<?php echo $inv['id']; ?>" <?php echo ($form_data['supplier_invoice_id'] ?? 0) == $inv['id'] ? 'selected' : ''; ?>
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
                                    <div class="flex-fill" style="min-width:250px">
                                        <label class="form-label required"><i class="bi bi-building"></i> اسم المورد</label>
                                        <input type="text" class="form-control" name="source_name" id="supplierNameInput"
                                               value="<?php echo htmlspecialchars($form_data['source_name']); ?>"
                                               placeholder="ابحث عن المورد..." list="supplierList"
                                               oninput="autoFillSupplier(this.value)">
                                        <datalist id="supplierList">
                                            <?php foreach ($suppliers as $s): ?>
                                            <option value="<?php echo htmlspecialchars($s['supplier_name']); ?>" data-id="<?php echo $s['id']; ?>" data-code="<?php echo htmlspecialchars($s['supplier_code']); ?>">
                                            <?php endforeach; ?>
                                        </datalist>
                                    </div>
                                    <div class="flex-fill" style="min-width:150px">
                                        <label class="form-label"><i class="bi bi-hash"></i> كود المورد</label>
                                        <input type="text" class="form-control" id="supplierCodeDisplay" readonly
                                               value="<?php echo htmlspecialchars($payment['source_name'] ?? ''); ?>"
                                               placeholder="يظهر تلقائياً">
                                    </div>
                                    <div class="flex-fill" style="min-width:120px">
                                        <label class="form-label"><i class="bi bi-hash"></i> معرف المورد</label>
                                        <input type="number" class="form-control" name="source_id" id="supplierIdInput"
                                               value="<?php echo $form_data['source_id']; ?>"
                                               placeholder="معرف">
                                    </div>
                                </div>
                                <div class="help-text mt-1">ابدأ بكتابة اسم المورد وسيتم اقتراح القائمة تلقائياً</div>
                            </div>
                        </div>

                        <!-- قسم الموظف -->
                        <div id="employeeSection" class="dynamic-subsection" data-type="EMPLOYEE" <?php echo $form_data['source_type'] == 'EMPLOYEE' ? '' : 'style="display:none"'; ?>>
                            <div class="mb-4">
                                <h5 class="fw-bold mb-3"><i class="bi bi-person-badge text-success me-2"></i>معلومات الموظف</h5>

                                <div class="form-group">
                                    <label class="form-label required"><i class="bi bi-person"></i> الموظف</label>
                                    <select class="form-select" name="employee_id" id="employeeSelect">
                                        <option value="0">-- اختر الموظف --</option>
                                        <?php foreach ($employees as $emp): ?>
                                        <option value="<?php echo $emp['id']; ?>" <?php echo $form_data['source_id'] == $emp['id'] ? 'selected' : ''; ?>
                                                data-name="<?php echo htmlspecialchars($emp['first_name'] . ' ' . ($emp['father_name'] ?? '') . ' ' . $emp['last_name']); ?>"
                                                data-salary="<?php echo $emp['base_salary']; ?>">
                                            <?php echo htmlspecialchars($emp['first_name'] . ' ' . ($emp['father_name'] ?? '') . ' ' . $emp['last_name']); ?>
                                            (<?php echo htmlspecialchars($emp['employee_number']); ?>)
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <input type="hidden" name="source_name" id="employeeNameInput" value="<?php echo htmlspecialchars($form_data['source_name']); ?>">
                                <input type="hidden" name="source_id" id="employeeIdInput" value="<?php echo $form_data['source_id']; ?>">
                            </div>
                        </div>

                        <!-- قسم المصروف التشغيلي -->
                        <div id="expenseSection" class="dynamic-subsection" data-type="EXPENSE" <?php echo $form_data['source_type'] == 'EXPENSE' ? '' : 'style="display:none"'; ?>>
                            <div class="mb-4">
                                <h5 class="fw-bold mb-3"><i class="bi bi-receipt text-success me-2"></i>معلومات المصروف</h5>

                                <div class="d-flex gap-3 flex-wrap">
                                    <div class="flex-fill" style="min-width:200px">
                                        <label class="form-label required"><i class="bi bi-tag"></i> فئة المصروف</label>
                                        <select class="form-select" name="expense_category_id" id="expenseCategorySelect">
                                            <option value="0">-- اختر الفئة --</option>
                                            <?php foreach ($expense_types as $cat): ?>
                                            <option value="<?php echo $cat['id']; ?>" <?php echo ($form_data['expense_category_id'] ?? 0) == $cat['id'] ? 'selected' : ''; ?>>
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
                        <div id="labSection" class="dynamic-subsection" data-type="LAB" <?php echo $form_data['source_type'] == 'LAB' ? '' : 'style="display:none"'; ?>>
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
                        <div id="otherSection" class="dynamic-subsection" data-type="OTHER" <?php echo $form_data['source_type'] == 'OTHER' ? '' : 'style="display:none"'; ?>>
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

                        <!-- الحالة -->
                        <div class="form-group">
                            <label class="form-label"><i class="bi bi-flag"></i> حالة الدفعة</label>
                            <select class="form-select" name="status">
                                <option value="COMPLETED" <?php echo $form_data['status'] == 'COMPLETED' ? 'selected' : ''; ?>>مكتملة</option>
                                <option value="PENDING" <?php echo $form_data['status'] == 'PENDING' ? 'selected' : ''; ?>>معلقة</option>
                                <option value="FAILED" <?php echo $form_data['status'] == 'FAILED' ? 'selected' : ''; ?>>فاشلة</option>
                                <option value="REFUNDED" <?php echo $form_data['status'] == 'REFUNDED' ? 'selected' : ''; ?>>مسترجع</option>
                                <option value="CANCELLED" <?php echo $form_data['status'] == 'CANCELLED' ? 'selected' : ''; ?>>ملغاة</option>
                            </select>
                        </div>
                    </div>

                    <div class="d-flex gap-2 mt-4 pt-3 border-top">
                        <button type="button" class="btn btn-light" onclick="window.location.href='view.php?id=<?php echo $payment_id; ?>'">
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
let currentExchangeRate = <?php echo $form_data['exchange_rate'] ?: 1; ?>;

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

const invoiceSelect = document.getElementById('invoiceSelect');
const patientNameInput = document.getElementById('patientNameInput');
const patientIdInput = document.getElementById('patientIdInput');

const supplierInvoiceSelect = document.getElementById('supplierInvoiceSelect');
const supplierNameInput = document.getElementById('supplierNameInput');
const supplierIdInput = document.getElementById('supplierIdInput');
const employeeSelect = document.getElementById('employeeSelect');
const employeeNameInput = document.getElementById('employeeNameInput');
const employeeIdInput = document.getElementById('employeeIdInput');
const expenseCategorySelect = document.getElementById('expenseCategorySelect');
const expenseNameInput = document.getElementById('expenseNameInput');
const labNameInput = document.getElementById('labNameInput');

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

function updateInvoiceInfo() {
    const selectedOption = invoiceSelect.options[invoiceSelect.selectedIndex];

    if (invoiceSelect.value != '0') {
        const remaining = parseFloat(selectedOption.getAttribute('data-remaining'));
        const patientFullName = selectedOption.getAttribute('data-patient-name');
        const pId = selectedOption.getAttribute('data-patient-id');

        if (patientFullName && patientNameInput) {
            patientNameInput.value = patientFullName;
        }

        if (patientIdInput && pId) {
            patientIdInput.value = pId;
        }

        if (amountInUsdInput) {
            if (!isNaN(remaining) && remaining > 0) {
                amountInUsdInput.max = remaining;
                amountInUsdInput.placeholder = `الحد الأقصى ${remaining.toFixed(2)} USD`;

                const currentAmount = parseFloat(amountInUsdInput.value);
                if (!isNaN(currentAmount) && currentAmount > remaining) {
                    amountInUsdInput.value = remaining.toFixed(2);
                    onUsdChange();
                }
            }
        }
    } else {
        if (patientIdInput) patientIdInput.value = 0;
        if (amountInUsdInput) {
            amountInUsdInput.max = '';
            amountInUsdInput.placeholder = '0.00';
        }
    }
}

function autoFillSupplier(val) {
    const list = document.getElementById('supplierList');
    if (!list) return;
    for (const opt of list.options) {
        if (opt.value === val) {
            const id = opt.getAttribute('data-id');
            const code = opt.getAttribute('data-code');
            const idInput = document.getElementById('supplierIdInput');
            const codeDisplay = document.getElementById('supplierCodeDisplay');
            if (idInput && id) idInput.value = id;
            if (codeDisplay && code) codeDisplay.value = code;
            filterSupplierInvoices(id);
            return;
        }
    }
    const idInput = document.getElementById('supplierIdInput');
    if (idInput) idInput.value = '';
    filterSupplierInvoices(null);
}

function autoFillPatient(val) {
    const list = document.getElementById('patientList');
    if (!list) return;
    for (const opt of list.options) {
        if (opt.value === val) {
            const id = opt.getAttribute('data-id');
            const name = opt.getAttribute('data-name');
            const idInput = document.getElementById('patientIdInput');
            const nameInput = document.getElementById('patientNameInput');
            if (idInput && id) idInput.value = id;
            if (nameInput && name) nameInput.value = name;
            filterInvoicesByPatient(id);
            return;
        }
    }
    const idInput = document.getElementById('patientIdInput');
    if (idInput) idInput.value = '';
    filterInvoicesByPatient(null);
}

function filterInvoicesByPatient(patientId) {
    const invoiceSelect = document.getElementById('invoiceSelect');
    if (!invoiceSelect) return;
    for (const opt of invoiceSelect.options) {
        if (opt.value == '0') {
            opt.style.display = '';
            continue;
        }
        const optPatientId = opt.getAttribute('data-patient-id');
        if (!patientId || optPatientId == patientId) {
            opt.style.display = '';
        } else {
            opt.style.display = 'none';
        }
    }
    if (invoiceSelect.value != '0') {
        const selectedOpt = invoiceSelect.options[invoiceSelect.selectedIndex];
        if (selectedOpt && selectedOpt.style.display === 'none') {
            invoiceSelect.value = '0';
            updateInvoiceInfo();
        }
    }
}

function filterSupplierInvoices(supplierId) {
    const supplierInvoiceSelect = document.getElementById('supplierInvoiceSelect');
    if (!supplierInvoiceSelect) return;
    for (const opt of supplierInvoiceSelect.options) {
        if (opt.value == '0') {
            opt.style.display = '';
            continue;
        }
        const optSupplierId = opt.getAttribute('data-supplier-id');
        if (!supplierId || optSupplierId == supplierId) {
            opt.style.display = '';
        } else {
            opt.style.display = 'none';
        }
    }
    if (supplierInvoiceSelect.value != '0') {
        const selectedOpt = supplierInvoiceSelect.options[supplierInvoiceSelect.selectedIndex];
        if (selectedOpt && selectedOpt.style.display === 'none') {
            supplierInvoiceSelect.value = '0';
            updateSupplierInvoiceInfo();
        }
    }
}

function updateSupplierInvoiceInfo() {
    const selectedOption = supplierInvoiceSelect.options[supplierInvoiceSelect.selectedIndex];

    if (supplierInvoiceSelect.value != '0') {
        const remaining = parseFloat(selectedOption.getAttribute('data-remaining'));
        const supplierName = selectedOption.getAttribute('data-supplier-name');
        const sId = selectedOption.getAttribute('data-supplier-id');

        if (supplierName && supplierNameInput) {
            supplierNameInput.value = supplierName;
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
        if (supplierIdInput) supplierIdInput.value = 0;
        if (amountInUsdInput) {
            amountInUsdInput.max = '';
            amountInUsdInput.placeholder = '0.00';
        }
    }
}

function updateEmployeeInfo() {
    const selectedOption = employeeSelect.options[employeeSelect.selectedIndex];

    if (employeeSelect.value != '0') {
        const empName = selectedOption.getAttribute('data-name');
        const empId = employeeSelect.value;

        if (employeeNameInput) employeeNameInput.value = empName;
        if (employeeIdInput) employeeIdInput.value = empId;
    }
}

function updateExpenseInfo() {
    const selectedOption = expenseCategorySelect.options[expenseCategorySelect.selectedIndex];
    if (expenseNameInput && selectedOption && selectedOption.value != '0') {
        expenseNameInput.value = selectedOption.text;
    }
}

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

document.addEventListener('DOMContentLoaded', function() {
    updateDefaultRateDisplay();
    displayExchangeRate(currentExchangeRate);
    toggleDirection();
    updateSubsections();
    updatePaymentMethodFields();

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

