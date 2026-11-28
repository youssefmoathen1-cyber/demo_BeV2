<?php
/**
 * save_invoice.php
 * معالجة عمليات الفواتير
 * يدعم: إنشاء فاتورة جديدة، تعديل فاتورة، حذف فاتورة، إضافة بنود، إلخ
 */

require_once __DIR__ . '/../../../config/config.php';


// التحقق من تسجيل الدخول
if (!isLoggedIn()) {
    sendJsonResponse(false, 'يجب تسجيل الدخول أولاً');
    exit;
}

// تحديد نوع العملية
$action = $_POST['action'] ?? 'create';

switch ($action) {
    case 'create':
        // التحقق من صلاحية الإضافة
        if (!hasPermission('invoices', 'allow_add')) {
            sendJsonResponse(false, 'ليس لديك صلاحية لإضافة فواتير');
        }
        createInvoice();
        break;
    case 'edit':
        // التحقق من صلاحية التعديل
        if (!hasPermission('invoices', 'allow_edit')) {
            sendJsonResponse(false, 'ليس لديك صلاحية لتعديل الفواتير');
        }
        editInvoice();
        break;
    case 'delete':
        // التحقق من صلاحية الحذف
        if (!hasPermission('invoices', 'allow_delete')) {
            sendJsonResponse(false, 'ليس لديك صلاحية لحذف الفواتير');
        }
        deleteInvoice();
        break;
    case 'get_details':
        getInvoiceDetails();
        break;
    case 'add_item':
        addInvoiceItem();
        break;
    case 'remove_item':
        removeInvoiceItem();
        break;
    case 'update_status':
        updateInvoiceStatus();
        break;
    case 'get_payment_history':
        getPaymentHistory();
        break;
    case 'print':
        printInvoice();
        break;
    default:
        sendJsonResponse(false, 'إجراء غير معروف');
}

/**
 * إنشاء فاتورة جديدة
 */
function createInvoice() {
    global $pdo;
    
    $patient_id = intval($_POST['patient_id'] ?? 0);
    $invoice_date = $_POST['invoice_date'] ?? date('Y-m-d');
    $due_date = $_POST['due_date'] ?? date('Y-m-d', strtotime('+30 days'));
    $currency = $_POST['currency'] ?? 'USD';
    $direction = $_POST['direction'] ?? 'INCOMING';
    $discount_percentage = floatval($_POST['discount_percentage'] ?? 0);
    $notes = $_POST['notes'] ?? null;
    
    // بنود الفاتورة
    $service_ids = $_POST['service_id'] ?? [];
    $quantities = $_POST['quantity'] ?? [];
    $unit_prices = $_POST['unit_price'] ?? [];
    
    // التحقق من صحة البيانات
    if ($patient_id <= 0) {
        sendJsonResponse(false, 'معرف المريض غير صحيح');
        return;
    }
    
    $hasValidService = false;
    foreach ($service_ids as $sid) {
        if ($sid !== '' && $sid !== null) { $hasValidService = true; break; }
    }
    if (!$hasValidService) {
        sendJsonResponse(false, 'يجب إضافة بند واحد على الأقل للفاتورة');
        return;
    }
    
    // التحقق من وجود المريض
    $patientQuery = "SELECT id, first_name, father_name, last_name, patient_number FROM patients WHERE id = ? AND deleted_at IS NULL";
    $stmt = $pdo->prepare($patientQuery);
    $stmt->execute([$patient_id]);
    
    if ($stmt->rowCount() == 0) {
        sendJsonResponse(false, 'المريض غير موجود');
        return;
    }
    $patient = $stmt->fetch();
    
    // حساب إجمالي الفاتورة
    $subtotal = 0;
    $items = [];
    
    for ($i = 0; $i < count($service_ids); $i++) {
        if ($service_ids[$i] === '' || $service_ids[$i] === null) continue;
        
        $service_id = intval($service_ids[$i]);
        $quantity = floatval($quantities[$i] ?? 1);
        $unit_price = floatval($unit_prices[$i] ?? 0);
        
        // إذا كان سعر الوحدة غير محدد، نجلبه من قاعدة البيانات
        if ($unit_price == 0 && $service_id > 0) {
            $serviceQuery = "SELECT price, service_name_ar FROM services WHERE id = ?";
            $stmt = $pdo->prepare($serviceQuery);
            $stmt->execute([$service_id]);
            if ($stmt->rowCount() > 0) {
                $service = $stmt->fetch();
                $unit_price = floatval($service['price']);
                $service_name = $service['service_name_ar'];
            }
        }
        
        $total = $quantity * $unit_price;
        $subtotal += $total;
        
        $items[] = [
            'service_id' => $service_id,
            'service_name' => $service_name ?? null,
            'quantity' => $quantity,
            'unit_price' => $unit_price,
            'total_price' => $total
        ];
    }
    
    if ($subtotal <= 0) {
        sendJsonResponse(false, 'إجمالي الفاتورة يجب أن يكون أكبر من صفر');
        return;
    }
    
    // حساب الخصم والإجمالي النهائي
    $discount_amount = $subtotal * ($discount_percentage / 100);
    $total_amount = $subtotal - $discount_amount;
    $tax_amount = 0; // يمكن إضافة ضريبة لاحقاً
    
    // إنشاء رقم فاتورة فريد
    $invoice_number = generateInvoiceNumber($pdo, 'invoices', 'INV');
    
    // بدء المعاملة
    $conn->begin_transaction();
    
    try {
        // إدراج الفاتورة
        $insertQuery = "INSERT INTO invoices (
            invoice_number, patient_id, invoice_date, due_date,
            subtotal, tax_amount, discount_amount, total_amount,
            paid_amount, remaining_amount, currency, status,
            direction, discount_percentage, notes, created_by, updated_by, created_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, 'ISSUED', ?, ?, ?, ?, NOW())";
        
        $user_id = $_SESSION['user_id'] ?? 1;
        
        $stmt = $pdo->prepare($insertQuery);
        $stmt->bind_param(
            'sissddddsssssii',
            $invoice_number,
            $patient_id,
            $invoice_date,
            $due_date,
            $subtotal,
            $tax_amount,
            $discount_amount,
            $total_amount,
            $total_amount,
            $currency,
            $direction,
            $discount_percentage,
            $notes,
            $user_id,
            $user_id
        );
        
        if (!$stmt->execute()) {
            throw new Exception('خطأ في إنشاء الفاتورة: ' . $stmt->error);
        }
        
        $invoice_id = $pdo->lastInsertId();
        
        // إدراج بنود الفاتورة
        $itemQuery = "INSERT INTO invoice_items (
            invoice_id, service_id, item_description, item_description_ar,
            quantity, unit_price, total_price, currency, created_by, created_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())";
        
        $itemStmt = $pdo->prepare($itemQuery);
        
        foreach ($items as $item) {
            // جلب اسم الخدمة بالعربية إذا لم يكن موجوداً
            if (empty($item['service_name']) && $item['service_id'] > 0) {
                $serviceQuery = "SELECT service_name_ar FROM services WHERE id = ?";
                $stmt = $pdo->prepare($serviceQuery);
                $stmt->execute([$item['service_id']]);
                if ($stmt->rowCount() > 0) {
                    $service = $stmt->fetch();
                    $item['service_name'] = $service['service_name_ar'];
                }
            }
            
            $itemStmt->bind_param(
                'iissddds',
                $invoice_id,
                $item['service_id'],
                $item['service_name'],
                $item['service_name'],
                $item['quantity'],
                $item['unit_price'],
                $item['total_price'],
                $currency
            );
            
            if (!$itemStmt->execute()) {
                throw new Exception('خطأ في إضافة بنود الفاتورة: ' . $itemStmt->error);
            }
        }
        
        // تسجيل الحركة في audit_log
        logAudit($user_id, 'INSERT', 'invoices', $invoice_id, null, json_encode([
            'invoice_number' => $invoice_number,
            'patient_id' => $patient_id,
            'total_amount' => $total_amount,
            'items_count' => count($items)
        ]));
        
        $conn->commit();
        
        // لا يُقتطع رصيد تحت الحساب تلقائيًا — الاستقطاع يتم بطلب صريح من المحاسب
        // من صفحة عرض الفاتورة عبر زر «من الرصيد» فقط.

        // استهلاك مواد الخدمات عند تسجيل الفاتورة مباشرة (تسحب من المستودع/جدول المواد)
        $materialsTotal = 0.0;
        if (function_exists('consumeServiceMaterialsForDirectInvoice')) {
            $materialsTotal = consumeServiceMaterialsForDirectInvoice($pdo, $invoice_id, $user_id);
        }
        if ($materialsTotal > 0) {
            $upd = $pdo->prepare("UPDATE invoices SET total_amount = total_amount + ?, remaining_amount = remaining_amount + ? WHERE id = ?");
            $upd->execute([$materialsTotal, $materialsTotal, $invoice_id]);
            $total_amount += $materialsTotal;
        }
        
        sendJsonResponse(true, 'تم إنشاء الفاتورة بنجاح', [
            'invoice_id' => $invoice_id,
            'invoice_number' => $invoice_number,
            'patient_name' => $patient['first_name'] . ' ' . ($patient['father_name'] ?? '') . ' ' . $patient['last_name'],
            'total_amount' => $total_amount,
            'invoice_url' => "../invoices/invoices.php?action=view&id={$invoice_id}"
        ]);
        
    } catch (Exception $e) {
        $conn->rollback();
        sendJsonResponse(false, 'System error');
    }
}

/**
 * تعديل فاتورة موجودة
 */
function editInvoice() {
    global $pdo;
    
    $invoice_id = intval($_POST['invoice_id'] ?? 0);
    $invoice_date = $_POST['invoice_date'] ?? null;
    $due_date = $_POST['due_date'] ?? null;
    $currency = $_POST['currency'] ?? null;
    $discount_percentage = floatval($_POST['discount_percentage'] ?? 0);
    $notes = $_POST['notes'] ?? null;
    $status = $_POST['status'] ?? null;
    
    // بنود الفاتورة
    $item_ids = $_POST['item_id'] ?? [];
    $service_ids = $_POST['service_id'] ?? [];
    $quantities = $_POST['quantity'] ?? [];
    $unit_prices = $_POST['unit_price'] ?? [];
    
    if ($invoice_id <= 0) {
        sendJsonResponse(false, 'معرف الفاتورة غير صحيح');
        return;
    }
    
    // التحقق من وجود الفاتورة وإمكانية تعديلها
    $invoiceQuery = "SELECT * FROM invoices WHERE id = ? AND deleted_at IS NULL";
    $stmt = $pdo->prepare($invoiceQuery);
    $stmt->execute([$invoice_id]);
    
    if ($stmt->rowCount() == 0) {
        sendJsonResponse(false, 'الفاتورة غير موجودة');
        return;
    }
    
    $oldInvoice = $stmt->fetch();
    
    // لا يمكن تعديل فاتورة مدفوعة بالكامل أو ملغاة
    if ($oldInvoice['status'] == 'PAID') {
        sendJsonResponse(false, 'لا يمكن تعديل فاتورة مدفوعة بالكامل');
        return;
    }
    
    if ($oldInvoice['status'] == 'CANCELLED') {
        sendJsonResponse(false, 'لا يمكن تعديل فاتورة ملغاة');
        return;
    }
    
    // بدء المعاملة
    $conn->begin_transaction();
    
    try {
        // تحديث بيانات الفاتورة الأساسية
        $updateFields = [];
        $params = [];
        $types = '';
        
        if ($invoice_date) {
            $updateFields[] = "invoice_date = ?";
            $params[] = $invoice_date;
            $types .= 's';
        }
        if ($due_date) {
            $updateFields[] = "due_date = ?";
            $params[] = $due_date;
            $types .= 's';
        }
        if ($currency) {
            $updateFields[] = "currency = ?";
            $params[] = $currency;
            $types .= 's';
        }
        if ($notes !== null) {
            $updateFields[] = "notes = ?";
            $params[] = $notes;
            $types .= 's';
        }
        if ($status) {
            $updateFields[] = "status = ?";
            $params[] = $status;
            $types .= 's';
        }
        
        $updateFields[] = "discount_percentage = ?";
        $params[] = $discount_percentage;
        $types .= 'd';
        
        $updateFields[] = "updated_at = NOW()";
        $updateFields[] = "updated_by = ?";
        $params[] = $_SESSION['user_id'] ?? 1;
        $types .= 'i';
        
        $params[] = $invoice_id;
        $types .= 'i';
        
        if (!empty($updateFields)) {
            $updateQuery = "UPDATE invoices SET " . implode(', ', $updateFields) . " WHERE id = ?";
            $stmt = $pdo->prepare($updateQuery);
            $stmt->bind_param($types, ...$params);
            
            if (!$stmt->execute()) {
                throw new Exception('خطأ في تحديث الفاتورة: ' . $stmt->error);
            }
        }
        
        // تحديث بنود الفاتورة
        if (!empty($service_ids)) {
            // حذف البنود الحالية
            $deleteQuery = "DELETE FROM invoice_items WHERE invoice_id = ?";
            $stmt = $pdo->prepare($deleteQuery);
            $stmt->execute([$invoice_id]);
            
            // إعادة حساب الإجمالي
            $subtotal = 0;
            $items = [];
            
            for ($i = 0; $i < count($service_ids); $i++) {
                if ($service_ids[$i] === '' || $service_ids[$i] === null) continue;
                
                $service_id = intval($service_ids[$i]);
                $quantity = floatval($quantities[$i] ?? 1);
                $unit_price = floatval($unit_prices[$i] ?? 0);
                
                // إذا كان سعر الوحدة غير محدد، نجلبه من قاعدة البيانات
                if ($unit_price == 0 && $service_id > 0) {
                    $serviceQuery = "SELECT price, service_name_ar FROM services WHERE id = ?";
                    $stmt = $pdo->prepare($serviceQuery);
                    $stmt->execute([$service_id]);
                    if ($stmt->rowCount() > 0) {
                        $service = $stmt->fetch();
                        $unit_price = floatval($service['price']);
                        $service_name = $service['service_name_ar'];
                    }
                }
                
                $total = $quantity * $unit_price;
                $subtotal += $total;
                
                $items[] = [
                    'service_id' => $service_id,
                    'service_name' => $service_name ?? null,
                    'quantity' => $quantity,
                    'unit_price' => $unit_price,
                    'total_price' => $total
                ];
            }
            
            // إدراج البنود الجديدة
            $itemQuery = "INSERT INTO invoice_items (
                invoice_id, service_id, item_description, item_description_ar,
                quantity, unit_price, total_price, currency, created_by, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())";
            
            $itemStmt = $pdo->prepare($itemQuery);
            
            foreach ($items as $item) {
                if (empty($item['service_name']) && $item['service_id'] > 0) {
                    $serviceQuery = "SELECT service_name_ar FROM services WHERE id = ?";
                    $stmt = $pdo->prepare($serviceQuery);
                    $stmt->execute([$item['service_id']]);
                    if ($stmt->rowCount() > 0) {
                        $service = $stmt->fetch();
                        $item['service_name'] = $service['service_name_ar'];
                    }
                }
                
                $itemStmt->bind_param(
                    'iissddds',
                    $invoice_id,
                    $item['service_id'],
                    $item['service_name'],
                    $item['service_name'],
                    $item['quantity'],
                    $item['unit_price'],
                    $item['total_price'],
                    $currency ?? $oldInvoice['currency']
                );
                
                if (!$itemStmt->execute()) {
                    throw new Exception('خطأ في تحديث بنود الفاتورة: ' . $itemStmt->error);
                }
            }
            
            // تحديث إجمالي الفاتورة
            $discount_amount = $subtotal * ($discount_percentage / 100);
            $total_amount = $subtotal - $discount_amount;
            $remaining_amount = $total_amount - $oldInvoice['paid_amount'];
            
            if ($remaining_amount < 0) {
                $remaining_amount = 0;
            }
            
            $updateTotalQuery = "UPDATE invoices SET 
                subtotal = ?,
                discount_amount = ?,
                total_amount = ?,
                remaining_amount = ?
            WHERE id = ?";
            
            $stmt = $pdo->prepare($updateTotalQuery);
            $stmt->execute([$subtotal, $discount_amount, $total_amount, $remaining_amount, $invoice_id]);
        }
        
        // تسجيل الحركة
        logAudit($_SESSION['user_id'] ?? 1, 'UPDATE', 'invoices', $invoice_id, json_encode($oldInvoice), null);
        
        $conn->commit();
        
        sendJsonResponse(true, 'تم تحديث الفاتورة بنجاح', [
            'invoice_id' => $invoice_id,
            'invoice_number' => $oldInvoice['invoice_number']
        ]);
        
    } catch (Exception $e) {
        $conn->rollback();
        sendJsonResponse(false, 'System error');
    }
}

/**
 * حذف فاتورة (حذف ناعم)
 */
function deleteInvoice() {
    global $pdo;
    
    $invoice_id = intval($_POST['invoice_id'] ?? 0);
    
    if ($invoice_id <= 0) {
        sendJsonResponse(false, 'معرف الفاتورة غير صحيح');
        return;
    }
    
    // التحقق من وجود الفاتورة
    $invoiceQuery = "SELECT invoice_number, status, paid_amount FROM invoices WHERE id = ? AND deleted_at IS NULL";
    $stmt = $pdo->prepare($invoiceQuery);
    $stmt->execute([$invoice_id]);
    
    if ($stmt->rowCount() == 0) {
        sendJsonResponse(false, 'الفاتورة غير موجودة');
        return;
    }
    
    $invoice = $stmt->fetch();
    
    // لا يمكن حذف فاتورة مدفوعة جزئياً أو كلياً
    if ($invoice['paid_amount'] > 0) {
        sendJsonResponse(false, 'لا يمكن حذف فاتورة تم استلام مدفوعات عليها');
        return;
    }
    
    // بدء المعاملة
    $conn->begin_transaction();
    
    try {
        // حذف الفاتورة (حذف ناعم)
        $deleteQuery = "UPDATE invoices SET 
            deleted_at = NOW(), 
            deleted_by = ?,
            status = 'CANCELLED'
        WHERE id = ?";
        
        $user_id = $_SESSION['user_id'] ?? 1;
        $stmt = $pdo->prepare($deleteQuery);
        
        if (!$stmt->execute()) {
            throw new Exception('خطأ في حذف الفاتورة: ' . $stmt->error);
        }
        
        // حذف بنود الفاتورة (حذف ناعم أيضاً)
        $deleteItemsQuery = "UPDATE invoice_items SET deleted_by = ?, deleted_at = NOW() WHERE invoice_id = ?";
        $stmt = $pdo->prepare($deleteItemsQuery);
        $stmt->execute([$user_id, $invoice_id]);
        
        // تسجيل الحركة
        logAudit($user_id, 'DELETE', 'invoices', $invoice_id, json_encode($invoice), null);
        
        $conn->commit();
        
        sendJsonResponse(true, 'تم حذف الفاتورة بنجاح');
        
    } catch (Exception $e) {
        $conn->rollback();
        sendJsonResponse(false, 'System error');
    }
}

/**
 * الحصول على تفاصيل الفاتورة
 */
function getInvoiceDetails() {
    global $pdo;
    
    $invoice_id = intval($_GET['invoice_id'] ?? $_POST['invoice_id'] ?? 0);
    
    if ($invoice_id <= 0) {
        sendJsonResponse(false, 'معرف الفاتورة غير صحيح');
        return;
    }
    
    $query = "SELECT i.*, 
                     p.first_name, p.father_name, p.last_name, p.patient_number, p.phone, p.address,
                     CONCAT(p.first_name, ' ', p.father_name, ' ', p.last_name) as patient_name
              FROM invoices i
              JOIN patients p ON i.patient_id = p.id
              WHERE i.id = ? AND i.deleted_at IS NULL";
    
    $stmt = $pdo->prepare($query);
    $stmt->execute([$invoice_id]);
    
    if ($stmt->rowCount() == 0) {
        sendJsonResponse(false, 'الفاتورة غير موجودة');
        return;
    }
    
    $invoice = $stmt->fetch();
    
    // جلب بنود الفاتورة
    $itemsQuery = "SELECT ii.*, s.service_name_ar 
                   FROM invoice_items ii
                   LEFT JOIN services s ON ii.service_id = s.id
                   WHERE ii.invoice_id = ? AND ii.deleted_at IS NULL";
    $stmt = $pdo->prepare($itemsQuery);
    $stmt->execute([$invoice_id]);
    
    $items = [];
    while ($item = $stmt->fetch()) {
        $items[] = $item;
    }
    
    $invoice['items'] = $items;
    
    sendJsonResponse(true, 'تم جلب البيانات', $invoice);
}

/**
 * إضافة بند إلى فاتورة موجودة
 */
function addInvoiceItem() {
    global $pdo;
    
    $invoice_id = intval($_POST['invoice_id'] ?? 0);
    $service_id = intval($_POST['service_id'] ?? 0);
    $quantity = floatval($_POST['quantity'] ?? 1);
    $unit_price = floatval($_POST['unit_price'] ?? 0);
    $description = $_POST['description'] ?? null;
    
    if ($invoice_id <= 0) {
        sendJsonResponse(false, 'معرف الفاتورة غير صحيح');
        return;
    }
    
    // التحقق من الفاتورة
    $invoiceQuery = "SELECT status, paid_amount, currency FROM invoices WHERE id = ? AND deleted_at IS NULL";
    $stmt = $pdo->prepare($invoiceQuery);
    $stmt->execute([$invoice_id]);
    
    if ($stmt->rowCount() == 0) {
        sendJsonResponse(false, 'الفاتورة غير موجودة');
        return;
    }
    
    $invoice = $stmt->fetch();
    
    if ($invoice['status'] == 'PAID') {
        sendJsonResponse(false, 'لا يمكن إضافة بنود لفاتورة مدفوعة بالكامل');
        return;
    }
    
    // جلب سعر الخدمة إذا لم يتم تحديده
    if ($unit_price == 0 && $service_id > 0) {
        $serviceQuery = "SELECT price, service_name_ar FROM services WHERE id = ?";
        $stmt = $pdo->prepare($serviceQuery);
        $stmt->execute([$service_id]);
        if ($stmt->rowCount() > 0) {
            $service = $stmt->fetch();
            $unit_price = floatval($service['price']);
            $description = $description ?? $service['service_name_ar'];
        }
    }
    
    $total_price = $quantity * $unit_price;
    
    // بدء المعاملة
    $conn->begin_transaction();
    
    try {
        // إضافة البند
        $insertQuery = "INSERT INTO invoice_items (
            invoice_id, service_id, item_description, item_description_ar,
            quantity, unit_price, total_price, currency, created_by, created_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())";
        
        $user_id = $_SESSION['user_id'] ?? 1;
        
        $stmt = $pdo->prepare($insertQuery);
        $stmt->bind_param(
            'iissdddsi',
            $invoice_id,
            $service_id,
            $description,
            $description,
            $quantity,
            $unit_price,
            $total_price,
            $invoice['currency'],
            $user_id
        );
        
        if (!$stmt->execute()) {
            throw new Exception('خطأ في إضافة البند: ' . $stmt->error);
        }
        
        // تحديث إجمالي الفاتورة
        $updateQuery = "UPDATE invoices SET 
            subtotal = subtotal + ?,
            total_amount = total_amount + ?,
            remaining_amount = remaining_amount + ?
        WHERE id = ?";
        
        $stmt = $pdo->prepare($updateQuery);
        $stmt->execute([$total_price, $total_price, $total_price, $invoice_id]);
        
        $conn->commit();
        
        sendJsonResponse(true, 'تم إضافة البند بنجاح', [
            'item_total' => $total_price,
            'new_total' => $invoice['total_amount'] + $total_price
        ]);
        
    } catch (Exception $e) {
        $conn->rollback();
        sendJsonResponse(false, 'System error');
    }
}

/**
 * حذف بند من فاتورة
 */
function removeInvoiceItem() {
    global $pdo;
    
    $item_id = intval($_POST['item_id'] ?? 0);
    
    if ($item_id <= 0) {
        sendJsonResponse(false, 'معرف البند غير صحيح');
        return;
    }
    
    // جلب معلومات البند والفاتورة
    $itemQuery = "SELECT ii.*, i.status, i.paid_amount 
                  FROM invoice_items ii
                  JOIN invoices i ON ii.invoice_id = i.id
                  WHERE ii.id = ? AND ii.deleted_at IS NULL";
    $stmt = $pdo->prepare($itemQuery);
    $stmt->execute([$item_id]);
    
    if ($stmt->rowCount() == 0) {
        sendJsonResponse(false, 'البند غير موجود');
        return;
    }
    
    $item = $stmt->fetch();
    
    if ($item['status'] == 'PAID') {
        sendJsonResponse(false, 'لا يمكن حذف بند من فاتورة مدفوعة');
        return;
    }
    
    // بدء المعاملة
    $conn->begin_transaction();
    
    try {
        // حذف البند
        $deleteQuery = "UPDATE invoice_items SET deleted_at = NOW(), deleted_by = ? WHERE id = ?";
        $user_id = $_SESSION['user_id'] ?? 1;
        $stmt = $pdo->prepare($deleteQuery);
        $stmt->execute([$user_id, $item_id]);
        
        // تحديث إجمالي الفاتورة
        $updateQuery = "UPDATE invoices SET 
            subtotal = subtotal - ?,
            total_amount = total_amount - ?,
            remaining_amount = remaining_amount - ?
        WHERE id = ?";
        
        $stmt = $pdo->prepare($updateQuery);
        $stmt->execute([$item['total_price'], $item['total_price'], $item['total_price'], $item['invoice_id']]);
        
        $conn->commit();
        
        sendJsonResponse(true, 'تم حذف البند بنجاح');
        
    } catch (Exception $e) {
        $conn->rollback();
        sendJsonResponse(false, 'System error');
    }
}

/**
 * تحديث حالة الفاتورة
 */
function updateInvoiceStatus() {
    global $pdo;
    
    $invoice_id = intval($_POST['invoice_id'] ?? 0);
    $status = $_POST['status'] ?? null;
    $cancellation_reason = $_POST['cancellation_reason'] ?? null;
    
    $allowed_statuses = ['ISSUED', 'PAID', 'PARTIAL', 'OVERDUE', 'CANCELLED'];
    
    if (!in_array($status, $allowed_statuses)) {
        sendJsonResponse(false, 'حالة غير صالحة');
        return;
    }
    
    if ($invoice_id <= 0) {
        sendJsonResponse(false, 'معرف الفاتورة غير صحيح');
        return;
    }
    
    $updateQuery = "UPDATE invoices SET status = ?, updated_at = NOW()";
    $params = [$status];
    $types = 's';
    
    if ($status == 'CANCELLED') {
        $updateQuery .= ", cancellation_reason = ?";
        $params[] = $cancellation_reason;
        $types .= 's';
    }
    
    $updateQuery .= " WHERE id = ?";
    $params[] = $invoice_id;
    $types .= 'i';
    
    $stmt = $pdo->prepare($updateQuery);
    $stmt->bind_param($types, ...$params);
    
    if ($stmt->execute()) {
        sendJsonResponse(true, 'تم تحديث حالة الفاتورة بنجاح');
    } else {
        sendJsonResponse(false, 'خطأ في تحديث حالة الفاتورة: ' . $stmt->error);
    }
}

/**
 * الحصول على سجل المدفوعات لفاتورة
 */
function getPaymentHistory() {
    global $pdo;
    
    $invoice_id = intval($_GET['invoice_id'] ?? $_POST['invoice_id'] ?? 0);
    
    if ($invoice_id <= 0) {
        sendJsonResponse(false, 'معرف الفاتورة غير صحيح');
        return;
    }
    
    $query = "SELECT r.*, 
                     CONCAT(u.first_name, ' ', u.last_name) as created_by_name
              FROM receivables r
              LEFT JOIN users u ON r.created_by = u.id
              WHERE r.invoice_id = ? AND r.deleted_at IS NULL
              ORDER BY r.payment_date DESC";
    
    $stmt = $pdo->prepare($query);
    $stmt->execute([$invoice_id]);
    
    $payments = [];
    while ($payment = $stmt->fetch()) {
        $payments[] = $payment;
    }
    
    sendJsonResponse(true, 'تم جلب البيانات', $payments);
}

/**
 * طباعة الفاتورة (تسجيل عدد مرات الطباعة)
 */
function printInvoice() {
    global $pdo;
    
    $invoice_id = intval($_POST['invoice_id'] ?? $_GET['invoice_id'] ?? 0);
    
    if ($invoice_id <= 0) {
        sendJsonResponse(false, 'معرف الفاتورة غير صحيح');
        return;
    }
    
    // تحديث عدد مرات الطباعة وقفل الفاتورة بعد أول طباعة
    $updateQuery = "UPDATE invoices SET 
        printed_count = printed_count + 1,
        first_printed_at = COALESCE(first_printed_at, NOW()),
        is_locked = 1
    WHERE id = ?";
    
    $stmt = $pdo->prepare($updateQuery);
    $stmt->execute([$invoice_id]);
    
    sendJsonResponse(true, 'تم تسجيل الطباعة');
}

/**
 * إرسال استجابة JSON
 */
function sendJsonResponse($success, $message, $data = null) {
    header('Content-Type: application/json');
    $response = ['success' => $success, 'message' => $message];
    if ($data !== null) {
        $response['data'] = $data;
    }
    echo json_encode($response);
    exit;
}

/**
 * تسجيل في سجل التدقيق
 */
function logAudit($user_id, $action, $table_name, $record_id, $old_data, $new_data) {
    global $pdo;
    
    $ip_address = $_SERVER['REMOTE_ADDR'] ?? null;
    $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? null;
    
    $query = "INSERT INTO audit_logs (user_id, action, table_name, record_id, old_values, new_values, ip_address, user_agent, created_at) 
              VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())";
    
    $stmt = $pdo->prepare($query);
    $stmt->execute([$user_id, $action, $table_name, $record_id, $old_data, $new_data, $ip_address, $user_agent]);
}
?>