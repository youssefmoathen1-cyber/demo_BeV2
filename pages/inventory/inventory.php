<?php
// pages/inventory/inventory.php - إدارة المخزون والموردين

// بدء الجلسة إذا لم تكن مبدوءة
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once '../../config/config.php';

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    echo "<script>window.location.href = '../../auth/login.php';</script>";
    exit;
}

// التحقق من الصلاحية
if (!hasPermission('inventory', 'allow_view')) {
    echo "<script>window.location.href = '../../unauthorized.php';</script>";
    exit;
}

// تضمين دوال مساعدة إضافية إذا كانت موجودة
if (file_exists('../../includes/functions.php')) {
    require_once '../../includes/functions.php';
}

// دوال جلب البيانات
function getInventoryStats($pdo) {
    try {
        $stats = [];
        
        // إجمالي الأصناف النشطة
        $stmt = $pdo->query("SELECT COUNT(*) as count FROM inventory_items WHERE is_active = 1");
        $stats['total_items'] = $stmt->fetch(PDO::FETCH_ASSOC)['count'] ?? 0;
        
        // إجمالي الموردين النشطين
        $stmt = $pdo->query("SELECT COUNT(*) as count FROM suppliers WHERE is_active = 1");
        $stats['total_suppliers'] = $stmt->fetch(PDO::FETCH_ASSOC)['count'] ?? 0;
        
        // الأصناف منخفضة المخزون
        $stmt = $pdo->query("SELECT COUNT(*) as count FROM inventory_items WHERE current_stock <= reorder_level AND is_active = 1");
        $stats['low_stock_count'] = $stmt->fetch(PDO::FETCH_ASSOC)['count'] ?? 0;
        
        // الأصناف النافدة
        $stmt = $pdo->query("SELECT COUNT(*) as count FROM inventory_items WHERE current_stock <= 0 AND is_active = 1");
        $stats['out_of_stock'] = $stmt->fetch(PDO::FETCH_ASSOC)['count'] ?? 0;
        
        // مشتريات هذا الشهر
        $first_day = date('Y-m-01');
        $last_day = date('Y-m-t');
        $stmt = $pdo->prepare("
            SELECT COUNT(*) as count, COALESCE(SUM(total_amount), 0) as total 
            FROM purchase_invoices 
            WHERE purchase_date BETWEEN ? AND ?
        ");
        $stmt->execute([$first_day, $last_day]);
        $month_stats = $stmt->fetch(PDO::FETCH_ASSOC);
        $stats['total_purchases_month'] = $month_stats['count'] ?? 0;
        $stats['purchases_value_month'] = $month_stats['total'] ?? 0;
        
        return $stats;
    } catch (PDOException $e) {
        error_log("Error getting inventory stats: " . $e->getMessage());
        return [
            'total_items' => 0, 'total_suppliers' => 0, 'low_stock_count' => 0,
            'out_of_stock' => 0, 'total_purchases_month' => 0, 'purchases_value_month' => 0
        ];
    }
}

function getAllItems($pdo, $categoryId = null, $supplierId = null, $filter = null, $search = null) {
    try {
        $sql = "
            SELECT i.*, 
                   c.category_name_ar as category_name,
                   s.supplier_name as default_supplier_name
            FROM inventory_items i
            LEFT JOIN inventory_categories c ON i.category_id = c.id
            LEFT JOIN suppliers s ON i.default_supplier_id = s.id
            WHERE 1=1
        ";
        $params = [];
        
        if ($categoryId) {
            $sql .= " AND i.category_id = ?";
            $params[] = $categoryId;
        }
        
        if ($supplierId) {
            $sql .= " AND i.default_supplier_id = ?";
            $params[] = $supplierId;
        }
        
        if ($filter == 'low_stock') {
            $sql .= " AND i.current_stock <= i.reorder_level";
        } elseif ($filter == 'out_of_stock') {
            $sql .= " AND i.current_stock <= 0";
        } elseif ($filter == 'active') {
            $sql .= " AND i.is_active = 1";
        } elseif ($filter == 'inactive') {
            $sql .= " AND i.is_active = 0";
        }
        
        if (!empty($search)) {
            $sql .= " AND (i.item_code LIKE :search OR i.item_name_ar LIKE :search OR i.item_name LIKE :search)";
            $params[':search'] = "%$search%";
        }
        
        $sql .= " ORDER BY i.item_name_ar ASC";
        
        $stmt = $pdo->prepare($sql);
        foreach ($params as $key => $value) {
            if (is_int($key)) {
                $stmt->bindValue($key + 1, $value);
            } else {
                $stmt->bindValue($key, $value);
            }
        }
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error getting items: " . $e->getMessage());
        return [];
    }
}

function getItemById($pdo, $id) {
    try {
        $stmt = $pdo->prepare("
            SELECT i.*, 
                   c.category_name_ar as category_name,
                   s.supplier_name as default_supplier_name
            FROM inventory_items i
            LEFT JOIN inventory_categories c ON i.category_id = c.id
            LEFT JOIN suppliers s ON i.default_supplier_id = s.id
            WHERE i.id = ?
        ");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error getting item: " . $e->getMessage());
        return null;
    }
}

function getItemTransactions($pdo, $itemId, $limit = 50) {
    try {
        $stmt = $pdo->prepare("
            SELECT t.*, u.username
            FROM inventory_transactions t
            LEFT JOIN users u ON t.created_by = u.id
            WHERE t.item_id = ?
            ORDER BY t.created_at DESC
            LIMIT ?
        ");
        $stmt->execute([$itemId, $limit]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error getting item transactions: " . $e->getMessage());
        return [];
    }
}

function getAllSuppliers($pdo) {
    try {
        $stmt = $pdo->query("SELECT * FROM suppliers WHERE is_active = 1 ORDER BY supplier_name_ar, supplier_name");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error getting suppliers: " . $e->getMessage());
        return [];
    }
}

function getSupplierById($pdo, $id) {
    try {
        $stmt = $pdo->prepare("SELECT * FROM suppliers WHERE id = ?");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error getting supplier: " . $e->getMessage());
        return null;
    }
}

function getSupplierStats($pdo, $supplierId) {
    try {
        $stats = [];
        
        $stmt = $pdo->prepare("
            SELECT COUNT(*) as purchase_count, COALESCE(SUM(total_amount), 0) as total_purchases
            FROM purchase_invoices 
            WHERE supplier_id = ?
        ");
        $stmt->execute([$supplierId]);
        $stats = $stmt->fetch(PDO::FETCH_ASSOC);
        
        $stmt = $pdo->prepare("
            SELECT COUNT(*) as item_count 
            FROM inventory_items 
            WHERE default_supplier_id = ?
        ");
        $stmt->execute([$supplierId]);
        $item_stats = $stmt->fetch(PDO::FETCH_ASSOC);
        $stats['item_count'] = $item_stats['item_count'] ?? 0;
        
        return $stats;
    } catch (PDOException $e) {
        error_log("Error getting supplier stats: " . $e->getMessage());
        return ['purchase_count' => 0, 'total_purchases' => 0, 'item_count' => 0];
    }
}

function getSupplierPurchases($pdo, $supplierId, $limit = 20) {
    try {
        $stmt = $pdo->prepare("
            SELECT p.*, COUNT(pi.id) as items_count
            FROM purchase_invoices p
            LEFT JOIN purchase_invoice_items pi ON p.id = pi.purchase_id
            WHERE p.supplier_id = ?
            GROUP BY p.id
            ORDER BY p.purchase_date DESC
            LIMIT ?
        ");
        $stmt->execute([$supplierId, $limit]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error getting supplier purchases: " . $e->getMessage());
        return [];
    }
}

function getSupplierItems($pdo, $supplierId) {
    try {
        $stmt = $pdo->prepare("
            SELECT i.*, c.category_name_ar as category_name
            FROM inventory_items i
            LEFT JOIN inventory_categories c ON i.category_id = c.id
            WHERE i.default_supplier_id = ? OR i.id IN (
                SELECT DISTINCT item_id FROM purchase_invoice_items 
                WHERE purchase_id IN (SELECT id FROM purchase_invoices WHERE supplier_id = ?)
            )
            ORDER BY i.item_name_ar
        ");
        $stmt->execute([$supplierId, $supplierId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error getting supplier items: " . $e->getMessage());
        return [];
    }
}

function getAllCategories($pdo) {
    try {
        $stmt = $pdo->query("SELECT * FROM inventory_categories WHERE is_active = 1 ORDER BY category_name_ar");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error getting categories: " . $e->getMessage());
        return [];
    }
}

function getRecentTransactions($pdo, $limit = 50) {
    try {
        $stmt = $pdo->prepare("
            SELECT t.*, i.item_name_ar, u.username
            FROM inventory_transactions t
            JOIN inventory_items i ON t.item_id = i.id
            LEFT JOIN users u ON t.created_by = u.id
            ORDER BY t.created_at DESC
            LIMIT ?
        ");
        $stmt->execute([$limit]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error getting recent transactions: " . $e->getMessage());
        return [];
    }
}

function getRecentPurchases($pdo, $supplierId = null) {
    try {
        $sql = "
            SELECT p.*, s.supplier_name, s.supplier_name_ar,
                   COUNT(pi.id) as items_count
            FROM purchase_invoices p
            JOIN suppliers s ON p.supplier_id = s.id
            LEFT JOIN purchase_invoice_items pi ON p.id = pi.purchase_id
        ";
        $params = [];
        
        if ($supplierId) {
            $sql .= " WHERE p.supplier_id = ?";
            $params[] = $supplierId;
        }
        
        $sql .= " GROUP BY p.id ORDER BY p.purchase_date DESC, p.created_at DESC";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error getting recent purchases: " . $e->getMessage());
        return [];
    }
}

function getPurchaseById($pdo, $id) {
    try {
        $stmt = $pdo->prepare("
            SELECT p.*, s.supplier_name, s.supplier_name_ar, s.tax_number
            FROM purchase_invoices p
            JOIN suppliers s ON p.supplier_id = s.id
            WHERE p.id = ?
        ");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error getting purchase: " . $e->getMessage());
        return null;
    }
}

function getPurchaseItems($pdo, $purchaseId) {
    try {
        $stmt = $pdo->prepare("
            SELECT pi.*, i.item_name_ar, i.item_code, i.unit_of_measure
            FROM purchase_invoice_items pi
            JOIN inventory_items i ON pi.item_id = i.id
            WHERE pi.purchase_id = ?
        ");
        $stmt->execute([$purchaseId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error getting purchase items: " . $e->getMessage());
        return [];
    }
}

function getAvailableItemsForPurchase($pdo) {
    try {
        $stmt = $pdo->query("
            SELECT i.*, c.category_name_ar 
            FROM inventory_items i
            LEFT JOIN inventory_categories c ON i.category_id = c.id
            WHERE i.is_active = 1
            ORDER BY i.item_name_ar
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error getting available items: " . $e->getMessage());
        return [];
    }
}

function getUnitsOfMeasure() {
    return [
        'قطعة' => 'قطعة',
        'حبة' => 'حبة',
        'علبة' => 'علبة',
        'كرتونة' => 'كرتونة',
        'زجاجة' => 'زجاجة',
        'أمبولة' => 'أمبولة',
        'مليلتر' => 'مليلتر',
        'لتر' => 'لتر',
        'غرام' => 'غرام',
        'كيلوغرام' => 'كيلوغرام',
        'متر' => 'متر',
        'زوج' => 'زوج'
    ];
}

function logInventoryAudit($pdo, $action, $table, $recordId, $oldData = null, $newData = null) {
    try {
        $stmt = $pdo->prepare("
            INSERT INTO audit_logs (user_id, action, table_name, record_id, old_values, new_values, ip_address, user_agent)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $_SESSION['user_id'] ?? null,
            $action,
            $table,
            $recordId,
            $oldData ? json_encode($oldData, JSON_UNESCAPED_UNICODE) : null,
            $newData ? json_encode($newData, JSON_UNESCAPED_UNICODE) : null,
            $_SERVER['REMOTE_ADDR'] ?? null,
            $_SERVER['HTTP_USER_AGENT'] ?? null
        ]);
    } catch (Exception $e) {
        error_log("Error logging audit: " . $e->getMessage());
    }
}

// دوال المعالجة
function handleAddItem($pdo, $data) {
    try {
        $pdo->beginTransaction();
        
        $item_code = trim($data['item_code'] ?? '');
        $item_name = trim($data['item_name'] ?? '');
        $item_name_ar = trim($data['item_name_ar'] ?? '');
        $category_id = !empty($data['category_id']) ? intval($data['category_id']) : null;
        $unit_of_measure = $data['unit_of_measure'] ?? 'قطعة';
        $reorder_level = intval($data['reorder_level'] ?? 5);
        $default_supplier_id = !empty($data['default_supplier_id']) ? intval($data['default_supplier_id']) : null;
        $description = trim($data['description'] ?? '');
        $description_ar = trim($data['description_ar'] ?? '');
        $location = trim($data['location'] ?? '');
        $min_stock = intval($data['min_stock'] ?? 0);
        $max_stock = intval($data['max_stock'] ?? 0);
        $has_expiry = isset($data['has_expiry']) ? 1 : 0;
        $requires_prescription = isset($data['requires_prescription']) ? 1 : 0;
        
        if (empty($item_code) || empty($item_name) || empty($item_name_ar)) {
            showMessage('error', 'جميع الحقول المطلوبة يجب ملؤها');
            return false;
        }
        
        $check_stmt = $pdo->prepare("SELECT COUNT(*) FROM inventory_items WHERE item_code = ?");
        $check_stmt->execute([$item_code]);
        if ($check_stmt->fetchColumn() > 0) {
            showMessage('error', 'كود الصنف موجود مسبقاً');
            return false;
        }
        
        $stmt = $pdo->prepare("
            INSERT INTO inventory_items (
                item_code, item_name, item_name_ar, description, description_ar,
                category_id, unit_of_measure, reorder_level, current_stock,
                supplier_id, location, min_stock, max_stock,
                has_expiry, requires_prescription, created_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?, ?, ?, ?, ?, ?)
        ");
        
        $stmt->execute([
            $item_code, $item_name, $item_name_ar, $description, $description_ar,
            $category_id, $unit_of_measure, $reorder_level,
            $supplier_id, $location, $min_stock, $max_stock,
            $has_expiry, $requires_prescription, $_SESSION['user_id']
        ]);
        
        logInventoryAudit($pdo, 'INSERT', 'inventory_items', $pdo->lastInsertId(), null, [
            'item_code' => $item_code,
            'item_name' => $item_name_ar
        ]);
        
        $pdo->commit();
        showMessage('success', 'تم إضافة الصنف بنجاح');
        return true;
        
    } catch (PDOException $e) {
        $pdo->rollBack();
        error_log("Error adding item: " . $e->getMessage());
        showMessage('error', 'حدث خطأ أثناء إضافة الصنف: ');
        return false;
    }
}

function handleEditItem($pdo, $data, $itemId) {
    try {
        $pdo->beginTransaction();
        
        $item_code = trim($data['item_code'] ?? '');
        $item_name = trim($data['item_name'] ?? '');
        $item_name_ar = trim($data['item_name_ar'] ?? '');
        $category_id = !empty($data['category_id']) ? intval($data['category_id']) : null;
        $unit_of_measure = $data['unit_of_measure'] ?? 'قطعة';
        $reorder_level = intval($data['reorder_level'] ?? 5);
        $default_supplier_id = !empty($data['default_supplier_id']) ? intval($data['default_supplier_id']) : null;
        $description = trim($data['description'] ?? '');
        $description_ar = trim($data['description_ar'] ?? '');
        $location = trim($data['location'] ?? '');
        $min_stock = intval($data['min_stock'] ?? 0);
        $max_stock = intval($data['max_stock'] ?? 0);
        $has_expiry = isset($data['has_expiry']) ? 1 : 0;
        $requires_prescription = isset($data['requires_prescription']) ? 1 : 0;
        $is_active = isset($data['is_active']) ? 1 : 0;
        
        if (empty($item_code) || empty($item_name) || empty($item_name_ar)) {
            showMessage('error', 'جميع الحقول المطلوبة يجب ملؤها');
            return false;
        }
        
        $check_stmt = $pdo->prepare("SELECT COUNT(*) FROM inventory_items WHERE item_code = ? AND id != ?");
        $check_stmt->execute([$item_code, $itemId]);
        if ($check_stmt->fetchColumn() > 0) {
            showMessage('error', 'كود الصنف موجود مسبقاً');
            return false;
        }
        
        $old_data = getItemById($pdo, $itemId);
        
        $stmt = $pdo->prepare("
            UPDATE inventory_items SET
                item_code = ?, item_name = ?, item_name_ar = ?,
                description = ?, description_ar = ?, category_id = ?,
                unit_of_measure = ?, reorder_level = ?,
                default_supplier_id = ?, location = ?, 
                min_stock = ?, max_stock = ?,
                has_expiry = ?, requires_prescription = ?, is_active = ?
            WHERE id = ?
        ");
        
        $stmt->execute([
            $item_code, $item_name, $item_name_ar,
            $description, $description_ar, $category_id,
            $unit_of_measure, $reorder_level,
            $default_supplier_id, $location, $min_stock, $max_stock,
            $has_expiry, $requires_prescription, $is_active, $itemId
        ]);
        
        logInventoryAudit($pdo, 'UPDATE', 'inventory_items', $itemId, $old_data, [
            'item_code' => $item_code,
            'item_name' => $item_name_ar
        ]);
        
        $pdo->commit();
        showMessage('success', 'تم تحديث الصنف بنجاح');
        return true;
        
    } catch (PDOException $e) {
        $pdo->rollBack();
        error_log("Error editing item: " . $e->getMessage());
        showMessage('error', 'حدث خطأ أثناء تحديث الصنف: ');
        return false;
    }
}

function handleAddSupplier($pdo, $data) {
    try {
        $supplier_name = trim($data['supplier_name'] ?? '');
        $supplier_name_ar = trim($data['supplier_name_ar'] ?? '');
        $contact_person = trim($data['contact_person'] ?? '');
        $phone = trim($data['phone'] ?? '');
        $mobile = trim($data['mobile'] ?? '');
        $email = trim($data['email'] ?? '');
        $address = trim($data['address'] ?? '');
        $tax_number = trim($data['tax_number'] ?? '');
        $payment_terms = isset($data['payment_terms']) && $data['payment_terms'] !== ''
            ? (int)$data['payment_terms'] : 30;
        $notes = trim($data['notes'] ?? '');
        
        if (empty($supplier_name)) {
            showMessage('error', 'اسم المورد مطلوب');
            return false;
        }
        
        $supplier_code = generateSerialNumber($pdo, 'suppliers', 'supplier_code', 'SUP', 4);

        $stmt = $pdo->prepare("
            INSERT INTO suppliers (
                supplier_code, supplier_name, supplier_name_ar, contact_person,
                phone, mobile, email, address, tax_number,
                payment_terms, notes, created_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");

        $stmt->execute([
            $supplier_code, $supplier_name, $supplier_name_ar, $contact_person,
            $phone, $mobile, $email, $address, $tax_number,
            $payment_terms, $notes, $_SESSION['user_id']
        ]);
        
        showMessage('success', 'تم إضافة المورد بنجاح');
        return true;
        
    } catch (PDOException $e) {
        error_log("Error adding supplier: " . $e->getMessage());
        showMessage('error', 'حدث خطأ أثناء إضافة المورد: ');
        return false;
    }
}

function handleAddPurchase($pdo, $data) {
    try {
        $pdo->beginTransaction();
        
        $supplier_id = intval($data['supplier_id'] ?? 0);
        $purchase_date = $data['purchase_date'] ?? date('Y-m-d');
        $invoice_number = trim($data['invoice_number'] ?? '');
        $payment_method = $data['payment_method'] ?? 'CASH';
        $payment_status = $data['payment_status'] ?? 'PENDING';
        $notes = trim($data['notes'] ?? '');
        $items = json_decode($data['items_data'] ?? '[]', true);
        
        if ($supplier_id <= 0) {
            throw new Exception('يرجى اختيار المورد');
        }
        
        if (empty($items)) {
            throw new Exception('يرجى إضافة أصناف إلى الفاتورة');
        }
        
        $subtotal = 0;
        foreach ($items as $item) {
            $subtotal += floatval($item['total']);
        }
        $tax_amount = floatval($data['tax_amount'] ?? 0);
        $discount_amount = floatval($data['discount_amount'] ?? 0);
        $total_amount = $subtotal + $tax_amount - $discount_amount;
        
        if (empty($invoice_number)) {
            $year = date('Y');
            $month = date('m');
            $stmt = $pdo->query("SELECT COUNT(*) as count FROM purchase_invoices WHERE YEAR(purchase_date) = $year AND MONTH(purchase_date) = $month");
            $count = $stmt->fetch(PDO::FETCH_ASSOC)['count'] + 1;
            $invoice_number = "PO-$year$month-" . str_pad($count, 4, '0', STR_PAD_LEFT);
        }
        
        $stmt = $pdo->prepare("
            INSERT INTO purchase_invoices (
                invoice_number, supplier_id, purchase_date, 
                subtotal, tax_amount, discount_amount, total_amount,
                payment_method, payment_status, notes, created_by
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        
        $stmt->execute([
            $invoice_number, $supplier_id, $purchase_date,
            $subtotal, $tax_amount, $discount_amount, $total_amount,
            $payment_method, $payment_status, $notes, $_SESSION['user_id']
        ]);
        
        $purchase_id = $pdo->lastInsertId();
        
        foreach ($items as $item) {
            $item_id = intval($item['id']);
            $quantity = intval($item['quantity']);
            $unit_cost = floatval($item['unit_cost']);
            $total = floatval($item['total']);
            
            $stmt = $pdo->prepare("
                INSERT INTO purchase_invoice_items (
                    purchase_id, item_id, quantity, unit_cost, total_cost
                ) VALUES (?, ?, ?, ?, ?)
            ");
            $stmt->execute([$purchase_id, $item_id, $quantity, $unit_cost, $total]);
            
            $stmt = $pdo->prepare("
                INSERT INTO inventory_transactions (
                    transaction_type, item_id, quantity, unit_cost, total_cost,
                    reference_id, reference_type, transaction_date, created_by
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            
            $stmt->execute([
                'PURCHASE', $item_id, $quantity, $unit_cost, $total,
                $purchase_id, 'PURCHASE_INVOICE', $purchase_date, $_SESSION['user_id']
            ]);
            
            $stmt = $pdo->prepare("
                UPDATE inventory_items 
                SET current_stock = current_stock + ? 
                WHERE id = ?
            ");
            $stmt->execute([$quantity, $item_id]);
        }
        
        $pdo->commit();
        showMessage('success', 'تم إضافة فاتورة الشراء بنجاح');
        return $purchase_id;
        
    } catch (Exception $e) {
        $pdo->rollBack();
        error_log("Error adding purchase: " . $e->getMessage());
        showMessage('error', 'حدث خطأ أثناء إضافة فاتورة الشراء: ');
        return false;
    }
}

// =====================================================
// المعالجة الرئيسية
// =====================================================

$action = $_GET['action'] ?? 'dashboard';
$item_id = isset($_GET['id']) ? intval($_GET['id']) : null;
$category_id = isset($_GET['category_id']) ? intval($_GET['category_id']) : null;
$supplier_id = isset($_GET['supplier_id']) ? intval($_GET['supplier_id']) : null;
$purchase_id = isset($_GET['purchase_id']) ? intval($_GET['purchase_id']) : null;

// جلب البيانات الأساسية
$categories = getAllCategories($pdo);
$suppliers = getAllSuppliers($pdo);

// معالجة POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = cleanInput($_POST);
    
    if (isset($_POST['add_item']) && hasPermission('inventory', 'allow_add')) {
        handleAddItem($pdo, $data);
        echo "<script>window.location.href = 'inventory.php?action=items';</script>";
        exit;
    } elseif (isset($_POST['edit_item']) && hasPermission('inventory', 'allow_edit')) {
        if ($item_id) {
            handleEditItem($pdo, $data, $item_id);
            echo "<script>window.location.href = 'inventory.php?action=view&id={$item_id}';</script>";
            exit;
        }
    } elseif (isset($_POST['add_supplier']) && hasPermission('inventory', 'allow_add')) {
        handleAddSupplier($pdo, $data);
        echo "<script>window.location.href = 'inventory.php?action=suppliers';</script>";
        exit;
    } elseif (isset($_POST['add_purchase']) && hasPermission('inventory', 'allow_add')) {
        $result = handleAddPurchase($pdo, $data);
        if ($result) {
            echo "<script>window.location.href = 'inventory.php?action=view_purchase&id={$result}';</script>";
        } else {
            echo "<script>window.location.href = 'inventory.php?action=add_purchase';</script>";
        }
        exit;
    }
}

// عرض الرسائل المخزنة
if (isset($_SESSION['message'])) {
    $message = $_SESSION['message'];
    unset($_SESSION['message']);
}

// جلب البيانات حسب الإجراء
$items = [];
$low_stock_items = [];
$recent_transactions = [];
$recent_purchases = [];
$stats = [];

switch ($action) {
    case 'dashboard':
        $stats = getInventoryStats($pdo);
        $recent_transactions = getRecentTransactions($pdo, 10);
        break;
        
    case 'items':
        $filter = $_GET['filter'] ?? null;
        $search = $_GET['search'] ?? null;
        $items = getAllItems($pdo, $category_id, $supplier_id, $filter, $search);
        $low_stock_items = getAllItems($pdo, null, null, 'low_stock');
        break;
        
    case 'purchases':
        $recent_purchases = getRecentPurchases($pdo, $supplier_id);
        break;
        
    case 'suppliers':
        foreach ($suppliers as &$supplier) {
            $stats = getSupplierStats($pdo, $supplier['id']);
            $supplier['purchase_count'] = $stats['purchase_count'];
            $supplier['total_purchases'] = $stats['total_purchases'];
            $supplier['item_count'] = $stats['item_count'];
        }
        break;
        
    case 'transactions':
        $recent_transactions = getRecentTransactions($pdo, 100);
        break;
        
    case 'edit':
        if ($item_id && hasPermission('inventory', 'allow_edit')) {
            $item = getItemById($pdo, $item_id);
            if (!$item) {
                showMessage('error', 'الصنف غير موجود');
                echo "<script>window.location.href = 'inventory.php?action=items';</script>";
                exit;
            }
        } else {
            echo "<script>window.location.href = 'inventory.php?action=items';</script>";
            exit;
        }
        break;
        
    case 'view':
        if ($item_id) {
            $item = getItemById($pdo, $item_id);
            if ($item) {
                $item_transactions = getItemTransactions($pdo, $item_id);
            } else {
                showMessage('error', 'الصنف غير موجود');
                echo "<script>window.location.href = 'inventory.php?action=items';</script>";
                exit;
            }
        }
        break;
        
    case 'view_supplier':
        if ($supplier_id) {
            $supplier = getSupplierById($pdo, $supplier_id);
            if ($supplier) {
                $supplier_purchases = getSupplierPurchases($pdo, $supplier_id);
                $supplier_items = getSupplierItems($pdo, $supplier_id);
            } else {
                showMessage('error', 'المورد غير موجود');
                echo "<script>window.location.href = 'inventory.php?action=suppliers';</script>";
                exit;
            }
        }
        break;
        
    case 'view_purchase':
        if ($purchase_id) {
            $purchase = getPurchaseById($pdo, $purchase_id);
            if ($purchase) {
                $purchase_items = getPurchaseItems($pdo, $purchase_id);
            } else {
                showMessage('error', 'الفاتورة غير موجودة');
                echo "<script>window.location.href = 'inventory.php?action=purchases';</script>";
                exit;
            }
        }
        break;
        
    case 'add_purchase':
        if (hasPermission('inventory', 'allow_add')) {
            $available_items = getAvailableItemsForPurchase($pdo);
        } else {
            echo "<script>window.location.href = 'inventory.php';</script>";
            exit;
        }
        break;
}

// تضمين الهيدر
include '../../includes/header.php';
?>

<div class="container-fluid" dir="rtl">
    <div class="row">
        <div class="mt-4">
            <div class="container-fluid">

                <div class="page-header fade-in-up">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
                        <div>
                            <h2><i class="fas fa-boxes me-2"></i>إدارة المخزون</h2>
                            <p class="mb-0 small">إدارة الأصناف والمخزون والمشتريات</p>
                        </div>
                        <div class="d-flex gap-2">
                            <?php if (hasPermission('inventory', 'allow_add')): ?>
                            <button type="button" class="btn btn-light" data-bs-toggle="modal" data-bs-target="#addItemModal"><i class="fas fa-plus ms-2"></i>إضافة صنف</button>
                            <button type="button" class="btn btn-light" data-bs-toggle="modal" data-bs-target="#addSupplierModal"><i class="fas fa-plus ms-2"></i>إضافة مورد</button>
                            <a href="inventory.php?action=add_purchase" class="btn btn-light"><i class="fas fa-plus ms-2"></i>فاتورة شراء</a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                
                <?php if (isset($message)): ?>
                <div class="alert alert-<?php echo $message['type'] === 'success' ? 'success' : 'danger'; ?> alert-dismissible fade show" role="alert">
                    <i class="fas fa-<?php echo $message['type'] === 'success' ? 'check-circle' : 'exclamation-circle'; ?> me-2"></i>
                    <?php echo htmlspecialchars($message['text']); ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
                <?php endif; ?>
                
                <!-- عرض المحتوى حسب الإجراء -->
                <?php include 'template/inventory_views.php'; ?>
            </div>
        </div>
    </div>
</div>



<?php include '../../includes/footer.php'; ?>