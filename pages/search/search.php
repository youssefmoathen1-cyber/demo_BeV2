<?php
// pages/search/search.php
session_start();

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    header('Location: ../../auth/login.php');
    exit();
}

require_once '../../config/config.php';
require_once '../../config/permissions.php';
require_once '../../includes/functions.php';
require_once '../../includes/header.php';

// إنشاء كائن Permissions
$permissions_obj = new Permissions($pdo);
$user_permissions = $_SESSION['user_permissions'] ?? [];

// استلام كلمة البحث
$search_term = isset($_GET['q']) ? trim($_GET['q']) : '';
$search_type = isset($_GET['type']) ? $_GET['type'] : 'all';
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = 20;
$offset = ($page - 1) * $limit;

/**
 * دالة البحث في المرضى - بحث بالكلمات المتعددة
 */
function searchPatients($pdo, $search_term, $limit, $offset) {
    try {
        $nameFields = ['p.first_name', 'p.father_name', 'p.last_name'];
        $nameSearch = buildWordSearchConditions($search_term, $nameFields);

        $sql = "SELECT 
                    p.id,
                    p.patient_number,
                    p.first_name,
                    p.father_name,
                    p.last_name,
                    p.national_id,
                    p.phone,
                    p.mobile,
                    p.email,
                    p.date_of_birth,
                    p.gender,
                    p.blood_type,
                    p.city,
                    p.emergency_contact_name,
                    p.emergency_contact_phone,
                    p.insurance_provider,
                    p.insurance_number,
                    p.status,
                    p.created_at
                FROM patients p
                WHERE 1=1
                AND (
                    {$nameSearch['conditions']}
                    OR p.patient_number LIKE :search
                    OR p.national_id LIKE :search
                    OR p.phone LIKE :search
                    OR p.mobile LIKE :search
                    OR p.email LIKE :search
                    OR p.city LIKE :search
                )
                ORDER BY p.first_name ASC, p.father_name ASC, p.last_name ASC
                LIMIT :limit OFFSET :offset";

        $stmt = $pdo->prepare($sql);
        $search_param = '%' . $search_term . '%';
        $stmt->bindParam(':search', $search_param, PDO::PARAM_STR);
        $stmt->bindParam(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindParam(':offset', $offset, PDO::PARAM_INT);
        foreach ($nameSearch['params'] as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("خطأ في البحث عن المرضى: " . $e->getMessage());
        return [];
    }
}

/**
 * دالة البحث في المواعيد - بحث بالكلمات المتعددة
 */
function searchAppointments($pdo, $search_term, $limit, $offset) {
    try {
        $patientNameSearch = buildWordSearchConditions($search_term, ['p.first_name', 'p.father_name', 'p.last_name']);
        $doctorNameSearch = buildWordSearchConditions($search_term, ['e.first_name', 'e.last_name']);

        $sql = "SELECT 
                    a.*,
                    CONCAT(p.first_name, ' ', COALESCE(p.father_name, ''), ' ', p.last_name) as patient_name,
                    p.patient_number,
                    CONCAT(e.first_name, ' ', e.last_name) as doctor_name,
                    d.department_name_ar as department_name
                FROM appointments a
                INNER JOIN patients p ON a.patient_id = p.id
                INNER JOIN employees e ON a.doctor_id = e.id
                INNER JOIN departments d ON a.department_id = d.id
                WHERE 1=1 
                AND (
                    {$patientNameSearch['conditions']}
                    OR {$doctorNameSearch['conditions']}
                    OR a.appointment_number LIKE :search
                    OR p.patient_number LIKE :search
                    OR d.department_name_ar LIKE :search
                )
                ORDER BY p.first_name ASC, p.father_name ASC, p.last_name ASC
                LIMIT :limit OFFSET :offset";
        
        $stmt = $pdo->prepare($sql);
        $search_param = '%' . $search_term . '%';
        $stmt->bindParam(':search', $search_param, PDO::PARAM_STR);
        $stmt->bindParam(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindParam(':offset', $offset, PDO::PARAM_INT);
        foreach ($patientNameSearch['params'] as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        foreach ($doctorNameSearch['params'] as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->execute();
        
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("خطأ في البحث عن المواعيد: " . $e->getMessage());
        return [];
    }
}

/**
 * دالة البحث في الزيارات - بحث بالكلمات المتعددة
 */
function searchVisits($pdo, $search_term, $limit, $offset) {
    try {
        $patientNameSearch = buildWordSearchConditions($search_term, ['p.first_name', 'p.father_name', 'p.last_name']);
        $doctorNameSearch = buildWordSearchConditions($search_term, ['e.first_name', 'e.last_name']);

        $sql = "SELECT 
                    v.*,
                    CONCAT(p.first_name, ' ', COALESCE(p.father_name, ''), ' ', p.last_name) as patient_name,
                    p.patient_number,
                    CONCAT(e.first_name, ' ', e.last_name) as doctor_name,
                    d.department_name_ar as department_name
                FROM patient_visits v
                INNER JOIN patients p ON v.patient_id = p.id
                INNER JOIN employees e ON v.doctor_id = e.id
                INNER JOIN departments d ON v.department_id = d.id
                WHERE 1=1 
                AND (
                    {$patientNameSearch['conditions']}
                    OR {$doctorNameSearch['conditions']}
                    OR v.visit_number LIKE :search
                    OR p.patient_number LIKE :search
                    OR d.department_name_ar LIKE :search
                    OR v.diagnosis LIKE :search
                    OR v.chief_complaint LIKE :search
                )
                ORDER BY p.first_name ASC, p.father_name ASC, p.last_name ASC
                LIMIT :limit OFFSET :offset";
        
        $stmt = $pdo->prepare($sql);
        $search_param = '%' . $search_term . '%';
        $stmt->bindParam(':search', $search_param, PDO::PARAM_STR);
        $stmt->bindParam(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindParam(':offset', $offset, PDO::PARAM_INT);
        foreach ($patientNameSearch['params'] as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        foreach ($doctorNameSearch['params'] as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->execute();
        
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("خطأ في البحث عن الزيارات: " . $e->getMessage());
        return [];
    }
}

/**
 * دالة البحث في الفواتير - بحث بالكلمات المتعددة
 */
function searchInvoices($pdo, $search_term, $limit, $offset) {
    try {
        $patientNameSearch = buildWordSearchConditions($search_term, ['p.first_name', 'p.father_name', 'p.last_name']);

        $sql = "SELECT 
                    i.*,
                    CONCAT(p.first_name, ' ', COALESCE(p.father_name, ''), ' ', p.last_name) as patient_name,
                    p.patient_number
                FROM invoices i
                INNER JOIN patients p ON i.patient_id = p.id
                WHERE 1=1 
                AND (
                    {$patientNameSearch['conditions']}
                    OR i.invoice_number LIKE :search
                    OR p.patient_number LIKE :search
                )
                ORDER BY p.first_name ASC, p.father_name ASC, p.last_name ASC
                LIMIT :limit OFFSET :offset";
        
        $stmt = $pdo->prepare($sql);
        $search_param = '%' . $search_term . '%';
        $stmt->bindParam(':search', $search_param, PDO::PARAM_STR);
        $stmt->bindParam(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindParam(':offset', $offset, PDO::PARAM_INT);
        foreach ($patientNameSearch['params'] as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->execute();
        
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("خطأ في البحث عن الفواتير: " . $e->getMessage());
        return [];
    }
}

/**
 * دالة البحث في الموظفين - بحث بالكلمات المتعددة
 */
function searchEmployees($pdo, $search_term, $limit, $offset) {
    try {
        $employeeNameSearch = buildWordSearchConditions($search_term, ['e.first_name', 'e.father_name', 'e.last_name']);

        $sql = "SELECT 
                    e.*,
                    d.department_name_ar as department_name
                FROM employees e
                LEFT JOIN departments d ON e.department_id = d.id
                WHERE e.is_active = 1 
                AND (
                    {$employeeNameSearch['conditions']}
                    OR e.employee_number LIKE :search
                    OR e.national_id LIKE :search
                    OR e.phone LIKE :search
                    OR e.mobile LIKE :search
                    OR e.email LIKE :search
                    OR e.job_title_ar LIKE :search
                )
                ORDER BY e.first_name ASC
                LIMIT :limit OFFSET :offset";
        
        $stmt = $pdo->prepare($sql);
        $search_param = '%' . $search_term . '%';
        $stmt->bindParam(':search', $search_param, PDO::PARAM_STR);
        $stmt->bindParam(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindParam(':offset', $offset, PDO::PARAM_INT);
        foreach ($employeeNameSearch['params'] as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->execute();
        
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("خطأ في البحث عن الموظفين: " . $e->getMessage());
        return [];
    }
}

/**
 * دالة البحث في المنتجات والمخزون
 */
function searchInventory($pdo, $search_term, $limit, $offset) {
    try {
        $sql = "SELECT 
                    i.*,
                    c.category_name_ar as category_name
                FROM inventory_items i
                LEFT JOIN inventory_categories c ON i.category_id = c.id
                WHERE i.is_active = 1 
                AND (
                    i.item_code LIKE :search
                    OR i.item_name LIKE :search
                    OR i.item_name_ar LIKE :search
                    OR i.description LIKE :search
                    OR i.description_ar LIKE :search
                )
                ORDER BY 
                    CASE 
                        WHEN i.item_name_ar LIKE :search_exact THEN 1
                        WHEN i.item_code LIKE :search_exact THEN 2
                        ELSE 3
                    END,
                    i.item_name_ar ASC
                LIMIT :limit OFFSET :offset";
        
        $stmt = $pdo->prepare($sql);
        $search_param = '%' . $search_term . '%';
        $search_exact = $search_term . '%';
        $stmt->bindParam(':search', $search_param, PDO::PARAM_STR);
        $stmt->bindParam(':search_exact', $search_exact, PDO::PARAM_STR);
        $stmt->bindParam(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindParam(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("خطأ في البحث عن المنتجات: " . $e->getMessage());
        return [];
    }
}

/**
 * دالة البحث في طلبات التعويضات السنية - بحث بالكلمات المتعددة
 */
function searchProsthetics($pdo, $search_term, $limit, $offset) {
    try {
        refreshProstheticOrders($pdo);
        $patientNameSearch = buildWordSearchConditions($search_term, ['p.first_name', 'p.father_name', 'p.last_name']);

        $sql = "SELECT 
                    po.*,
                    CONCAT(p.first_name, ' ', COALESCE(p.father_name, ''), ' ', p.last_name) as patient_name,
                    p.patient_number,
                    lst.type_name_ar as prosthetic_type,
                    l.lab_name_ar as lab_name
                FROM prosthetic_orders po
                INNER JOIN patients p ON po.patient_id = p.id
                LEFT JOIN lab_service_types lst ON po.service_type_id = lst.id
                LEFT JOIN laboratories l ON po.lab_id = l.id
                WHERE 1=1 
                AND (
                    {$patientNameSearch['conditions']}
                    OR po.order_number LIKE :search
                    OR p.patient_number LIKE :search
                    OR lst.type_name_ar LIKE :search
                    OR l.lab_name_ar LIKE :search
                )
                ORDER BY p.first_name ASC, p.father_name ASC, p.last_name ASC
                LIMIT :limit OFFSET :offset";
        
        $stmt = $pdo->prepare($sql);
        $search_param = '%' . $search_term . '%';
        $stmt->bindParam(':search', $search_param, PDO::PARAM_STR);
        $stmt->bindParam(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindParam(':offset', $offset, PDO::PARAM_INT);
        foreach ($patientNameSearch['params'] as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->execute();
        
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        clearProstheticOrders($pdo);
        return $rows;
    } catch (PDOException $e) {
        error_log("خطأ في البحث عن طلبات التعويضات: " . $e->getMessage());
        try { clearProstheticOrders($pdo); } catch (Exception $e2) {}
        return [];
    }
}

/**
 * الحصول على العدد الإجمالي للنتائج - بحث بالكلمات المتعددة
 */
function getTotalCount($pdo, $search_term, $search_type) {
    $total = 0;
    
    try {
        if ($search_type == 'all' || $search_type == 'patients') {
            $nameSearch = buildWordSearchConditions($search_term, ['first_name', 'father_name', 'last_name']);
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM patients WHERE {$nameSearch['conditions']} OR patient_number LIKE :search OR national_id LIKE :search");
            $stmt->bindValue(':search', '%' . $search_term . '%', PDO::PARAM_STR);
            foreach ($nameSearch['params'] as $k => $v) {
                $stmt->bindValue($k, $v, PDO::PARAM_STR);
            }
            $stmt->execute();
            $total += $stmt->fetchColumn();
        }
        
        if ($search_type == 'all' || $search_type == 'appointments') {
            $nameSearch = buildWordSearchConditions($search_term, ['p.first_name', 'p.father_name', 'p.last_name']);
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM appointments a INNER JOIN patients p ON a.patient_id = p.id WHERE {$nameSearch['conditions']} OR a.appointment_number LIKE :search OR p.patient_number LIKE :search");
            $stmt->bindValue(':search', '%' . $search_term . '%', PDO::PARAM_STR);
            foreach ($nameSearch['params'] as $k => $v) {
                $stmt->bindValue($k, $v, PDO::PARAM_STR);
            }
            $stmt->execute();
            $total += $stmt->fetchColumn();
        }
        
        if ($search_type == 'all' || $search_type == 'visits') {
            $nameSearch = buildWordSearchConditions($search_term, ['p.first_name', 'p.father_name', 'p.last_name']);
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM patient_visits v INNER JOIN patients p ON v.patient_id = p.id WHERE {$nameSearch['conditions']} OR v.visit_number LIKE :search OR p.patient_number LIKE :search");
            $stmt->bindValue(':search', '%' . $search_term . '%', PDO::PARAM_STR);
            foreach ($nameSearch['params'] as $k => $v) {
                $stmt->bindValue($k, $v, PDO::PARAM_STR);
            }
            $stmt->execute();
            $total += $stmt->fetchColumn();
        }
        
        if ($search_type == 'all' || $search_type == 'invoices') {
            $nameSearch = buildWordSearchConditions($search_term, ['p.first_name', 'p.father_name', 'p.last_name']);
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM invoices i INNER JOIN patients p ON i.patient_id = p.id WHERE {$nameSearch['conditions']} OR i.invoice_number LIKE :search OR p.patient_number LIKE :search");
            $stmt->bindValue(':search', '%' . $search_term . '%', PDO::PARAM_STR);
            foreach ($nameSearch['params'] as $k => $v) {
                $stmt->bindValue($k, $v, PDO::PARAM_STR);
            }
            $stmt->execute();
            $total += $stmt->fetchColumn();
        }
        
        if ($search_type == 'all' || $search_type == 'employees') {
            $nameSearch = buildWordSearchConditions($search_term, ['first_name', 'father_name', 'last_name']);
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM employees WHERE is_active = 1 AND ({$nameSearch['conditions']} OR employee_number LIKE :search)");
            $stmt->bindValue(':search', '%' . $search_term . '%', PDO::PARAM_STR);
            foreach ($nameSearch['params'] as $k => $v) {
                $stmt->bindValue($k, $v, PDO::PARAM_STR);
            }
            $stmt->execute();
            $total += $stmt->fetchColumn();
        }
        
        if ($search_type == 'all' || $search_type == 'inventory') {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM inventory_items WHERE is_active = 1 AND (item_code LIKE :search OR item_name LIKE :search OR item_name_ar LIKE :search)");
            $stmt->execute([':search' => '%' . $search_term . '%']);
            $total += $stmt->fetchColumn();
        }
        
        if ($search_type == 'all' || $search_type == 'prosthetics') {
            refreshProstheticOrders($pdo);
            $nameSearch = buildWordSearchConditions($search_term, ['p.first_name', 'p.father_name', 'p.last_name']);
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM prosthetic_orders po INNER JOIN patients p ON po.patient_id = p.id WHERE {$nameSearch['conditions']} OR po.order_number LIKE :search OR p.patient_number LIKE :search");
            $stmt->bindValue(':search', '%' . $search_term . '%', PDO::PARAM_STR);
            foreach ($nameSearch['params'] as $k => $v) {
                $stmt->bindValue($k, $v, PDO::PARAM_STR);
            }
            $stmt->execute();
            $total += $stmt->fetchColumn();
        }
        
    } catch (PDOException $e) {
        error_log("خطأ في حساب عدد النتائج: " . $e->getMessage());
        try { clearProstheticOrders($pdo); } catch (Exception $e2) {}
    }
    
    try { clearProstheticOrders($pdo); } catch (Exception $e) {}
    return $total;
}

// تنفيذ البحث إذا كان هناك كلمة بحث
$results = [];
$total_results = 0;

if (!empty($search_term) && strlen($search_term) >= 2) {
    switch ($search_type) {
        case 'patients':
            if ($permissions_obj->canView('patients', $user_permissions)) {
                $results['patients'] = searchPatients($pdo, $search_term, $limit, $offset);
            }
            break;
        case 'appointments':
            if ($permissions_obj->canView('appointments', $user_permissions)) {
                $results['appointments'] = searchAppointments($pdo, $search_term, $limit, $offset);
            }
            break;
        case 'visits':
            if ($permissions_obj->canView('visits', $user_permissions)) {
                $results['visits'] = searchVisits($pdo, $search_term, $limit, $offset);
            }
            break;
        case 'invoices':
            if ($permissions_obj->canView('invoices', $user_permissions)) {
                $results['invoices'] = searchInvoices($pdo, $search_term, $limit, $offset);
            }
            break;
        case 'employees':
            if ($permissions_obj->canView('employees', $user_permissions)) {
                $results['employees'] = searchEmployees($pdo, $search_term, $limit, $offset);
            }
            break;
        case 'inventory':
            if ($permissions_obj->canView('inventory', $user_permissions)) {
                $results['inventory'] = searchInventory($pdo, $search_term, $limit, $offset);
            }
            break;
        case 'prosthetics':
            if ($permissions_obj->canView('prosthetics', $user_permissions)) {
                $results['prosthetics'] = searchProsthetics($pdo, $search_term, $limit, $offset);
            }
            break;
        case 'all':
        default:
            // البحث في جميع الجداول حسب الصلاحيات
            if ($permissions_obj->canView('patients', $user_permissions)) {
                $results['patients'] = searchPatients($pdo, $search_term, 5, 0);
            }
            if ($permissions_obj->canView('appointments', $user_permissions)) {
                $results['appointments'] = searchAppointments($pdo, $search_term, 5, 0);
            }
            if ($permissions_obj->canView('visits', $user_permissions)) {
                $results['visits'] = searchVisits($pdo, $search_term, 5, 0);
            }
            if ($permissions_obj->canView('invoices', $user_permissions)) {
                $results['invoices'] = searchInvoices($pdo, $search_term, 5, 0);
            }
            if ($permissions_obj->canView('employees', $user_permissions)) {
                $results['employees'] = searchEmployees($pdo, $search_term, 5, 0);
            }
            if ($permissions_obj->canView('inventory', $user_permissions)) {
                $results['inventory'] = searchInventory($pdo, $search_term, 5, 0);
            }
            if ($permissions_obj->canView('prosthetics', $user_permissions)) {
                $results['prosthetics'] = searchProsthetics($pdo, $search_term, 5, 0);
            }
            break;
    }
    
    $total_results = getTotalCount($pdo, $search_term, $search_type);
}

// عناوين الأقسام
$section_titles = [
    'patients' => 'المرضى',
    'appointments' => 'المواعيد',
    'visits' => 'الزيارات',
    'invoices' => 'الفواتير',
    'employees' => 'الموظفين',
    'inventory' => 'المخزون',
    'prosthetics' => 'التعويضات السنية'
];
?>



<div class="search-container">
    <!-- رأس صفحة البحث -->
    <div class="page-header fade-in-up">
        <h2 class="mb-1"><i class="bi bi-search me-2"></i>بحث متقدم في النظام</h2>
        <p class="mb-0 small">ابحث في جميع أقسام النظام بكل سهولة وسرعة</p>
    </div>
    
    <!-- نموذج البحث -->
    <form method="GET" action="">
        <div class="d-flex gap-2 mb-3">
            <input type="text" class="form-control" name="q" value="<?php echo htmlspecialchars($search_term); ?>" placeholder="اكتب كلمة البحث... (على الأقل حرفين)" autofocus>
            <select name="type" class="form-select w-auto">
                <option value="all" <?php echo $search_type == 'all' ? 'selected' : ''; ?>>الكل</option>
                <?php if ($permissions_obj->canView('patients', $user_permissions)): ?>
                <option value="patients" <?php echo $search_type == 'patients' ? 'selected' : ''; ?>>المرضى</option>
                <?php endif; ?>
                <?php if ($permissions_obj->canView('appointments', $user_permissions)): ?>
                <option value="appointments" <?php echo $search_type == 'appointments' ? 'selected' : ''; ?>>المواعيد</option>
                <?php endif; ?>
                <?php if ($permissions_obj->canView('visits', $user_permissions)): ?>
                <option value="visits" <?php echo $search_type == 'visits' ? 'selected' : ''; ?>>الزيارات</option>
                <?php endif; ?>
                <?php if ($permissions_obj->canView('invoices', $user_permissions)): ?>
                <option value="invoices" <?php echo $search_type == 'invoices' ? 'selected' : ''; ?>>الفواتير</option>
                <?php endif; ?>
                <?php if ($permissions_obj->canView('employees', $user_permissions)): ?>
                <option value="employees" <?php echo $search_type == 'employees' ? 'selected' : ''; ?>>الموظفين</option>
                <?php endif; ?>
                <?php if ($permissions_obj->canView('inventory', $user_permissions)): ?>
                <option value="inventory" <?php echo $search_type == 'inventory' ? 'selected' : ''; ?>>المخزون</option>
                <?php endif; ?>
                <?php if ($permissions_obj->canView('prosthetics', $user_permissions)): ?>
                <option value="prosthetics" <?php echo $search_type == 'prosthetics' ? 'selected' : ''; ?>>التعويضات السنية</option>
                <?php endif; ?>
            </select>
            <button type="submit" class="btn btn-primary">
                <i class="bi bi-search me-1"></i>بحث
            </button>
        </div>
        
        <?php if (!empty($search_term)): ?>
        <div class="text-muted small mb-3">
            <i class="bi bi-info-circle me-1"></i>
            تم العثور على <?php echo $total_results; ?> نتيجة لـ "<?php echo htmlspecialchars($search_term); ?>"
        </div>
        <?php endif; ?>
    </form>

    <?php if (empty($search_term)): ?>
        <!-- رسالة عند عدم وجود بحث -->
        <div class="no-results">
            <i class="fas fa-search"></i>
            <h3>ابدأ بالبحث</h3>
            <p>اكتب كلمة البحث في الحقل أعلاه للبدء</p>
            
            <!-- اقتراحات البحث -->
            <div class="search-suggestions">
                <small>اقتراحات للبحث:</small>
                <div>
                    <span class="badge" onclick="document.querySelector('input[name=q]').value='محمد'; this.closest('form').submit();">محمد</span>
                    <span class="badge" onclick="document.querySelector('input[name=q]').value='يوسف'; this.closest('form').submit();">يوسف</span>
                    <span class="badge" onclick="document.querySelector('input[name=q]').value='مؤذن'; this.closest('form').submit();">مؤذن</span>
                    <span class="badge" onclick="document.querySelector('input[name=q]').value='احمد'; this.closest('form').submit();">احمد</span>
                    <span class="badge" onclick="document.querySelector('input[name=q]').value='123456'; this.closest('form').submit();">رقم وثيقة</span>
                    <span class="badge" onclick="document.querySelector('input[name=q]').value='تاج'; this.closest('form').submit();">تاج</span>
                    <span class="badge" onclick="document.querySelector('input[name=q]').value='زركونيا'; this.closest('form').submit();">زركونيا</span>
                </div>
            </div>
        </div>
    <?php elseif (strlen($search_term) < 2): ?>
        <!-- رسالة عند كتابة أقل من حرفين -->
        <div class="alert alert-warning">
            <i class="fas fa-exclamation-triangle ms-2"></i>
            يجب إدخال على الأقل حرفين للبحث
        </div>
    <?php else: ?>
        <!-- عرض نتائج البحث -->
        <?php 
        $has_results = false;
        foreach ($results as $section => $items): 
            if (!empty($items)): 
                $has_results = true;
        ?>
        <div class="search-results-section">
            <div class="section-header">
                <h3>
                    <i class="fas fa-<?php 
                        echo $section == 'patients' ? 'user-injured' : 
                            ($section == 'appointments' ? 'calendar-check' : 
                            ($section == 'visits' ? 'clipboard-list' : 
                            ($section == 'invoices' ? 'file-invoice' : 
                            ($section == 'employees' ? 'users' : 
                            ($section == 'inventory' ? 'box' : 
                            ($section == 'prosthetics' ? 'tooth' : 'circle')))))); 
                    ?>"></i>
                    <?php echo $section_titles[$section]; ?>
                </h3>
                <span class="badge"><?php echo count($items); ?> نتيجة</span>
                <?php if ($search_type == 'all' && count($items) > 5): ?>
                <a href="?q=<?php echo urlencode($search_term); ?>&type=<?php echo $section; ?>" class="view-all-link">
                    عرض الكل <i class="fas fa-arrow-left ms-1"></i>
                </a>
                <?php endif; ?>
            </div>
            
            <div class="section-results">
                <?php foreach ($items as $item): ?>
                <div class="search-result-item" onclick="window.location.href='<?php 
                    echo $section == 'patients' ? '../patients/patients.php?action=view&id=' . $item['id'] : 
                        ($section == 'appointments' ? '../appointments/appointments.php?action=view&id=' . $item['id'] : 
                        ($section == 'visits' ? '../visits/visits.php?action=view&id=' . $item['id'] : 
                        ($section == 'invoices' ? '../invoices/view_invoice.php?id=' . $item['id'] : 
                        ($section == 'employees' ? '../employees/employees.php?action=view&id=' . $item['id'] : 
                        ($section == 'inventory' ? '../inventory/inventory.php?action=view&id=' . $item['id'] : 
                        ($section == 'prosthetics' ? '../prosthetics/prosthetics.php?tab=requests&action=view_request&id=' . $item['id'] : '#'))))));
                ?>'">
                    <div class="result-icon">
                        <i class="fas fa-<?php 
                            echo $section == 'patients' ? 'user' : 
                                ($section == 'appointments' ? 'calendar' : 
                                ($section == 'visits' ? 'stethoscope' : 
                                ($section == 'invoices' ? 'file-invoice' : 
                                ($section == 'employees' ? 'user-tie' : 
                                ($section == 'inventory' ? 'box' : 
                                ($section == 'prosthetics' ? 'teeth' : 'circle')))))); 
                        ?>"></i>
                    </div>
                    <div class="result-details">
                        <div class="result-title">
                            <?php 
                            if ($section == 'patients') {
                                $full_name = trim($item['first_name'] . ' ' . ($item['father_name'] ?? '') . ' ' . $item['last_name']);
                                echo htmlspecialchars($full_name);
                            } elseif ($section == 'appointments') {
                                echo 'موعد رقم: ' . htmlspecialchars($item['appointment_number']);
                            } elseif ($section == 'visits') {
                                echo 'زيارة رقم: ' . htmlspecialchars($item['visit_number']);
                            } elseif ($section == 'invoices') {
                                echo 'فاتورة رقم: ' . htmlspecialchars($item['invoice_number']);
                            } elseif ($section == 'employees') {
                                $full_name = trim($item['first_name'] . ' ' . ($item['father_name'] ?? '') . ' ' . $item['last_name']);
                                echo htmlspecialchars($full_name);
                            } elseif ($section == 'inventory') {
                                echo htmlspecialchars($item['item_name_ar'] ?: $item['item_name']);
                            } elseif ($section == 'prosthetics') {
                                echo 'طلب رقم: ' . htmlspecialchars($item['order_number']);
                            }
                            ?>
                        </div>
                        <div class="result-subtitle">
                            <?php if ($section == 'patients'): ?>
                                <span><i class="fas fa-id-card"></i> رقم المريض: <?php echo htmlspecialchars($item['patient_number']); ?></span>
                                <span><i class="fas fa-phone"></i> <?php echo htmlspecialchars($item['phone'] ?: $item['mobile'] ?: 'لا يوجد'); ?></span>
                                <span><i class="fas fa-venus-mars"></i> <?php echo $item['gender'] == 'MALE' ? 'ذكر' : ($item['gender'] == 'FEMALE' ? 'أنثى' : 'غير محدد'); ?></span>
                            <?php elseif ($section == 'appointments'): ?>
                                <span><i class="fas fa-user"></i> <?php echo htmlspecialchars($item['patient_name']); ?></span>
                                <span><i class="fas fa-calendar"></i> <?php echo date('Y-m-d', strtotime($item['appointment_date'])); ?></span>
                                <span><i class="fas fa-clock"></i> <?php echo htmlspecialchars($item['appointment_time']); ?></span>
                                <span class="result-status status-<?php echo strtolower($item['status']); ?>">
                                    <?php 
                                    $status_map = [
                                        'SCHEDULED' => 'مجدول',
                                        'CONFIRMED' => 'مؤكد',
                                        'IN_PROGRESS' => 'قيد الإجراء',
                                        'COMPLETED' => 'مكتمل',
                                        'CANCELLED' => 'ملغي',
                                        'NO_SHOW' => 'لم يحضر'
                                    ];
                                    echo $status_map[$item['status']] ?? $item['status'];
                                    ?>
                                </span>
                            <?php elseif ($section == 'visits'): ?>
                                <span><i class="fas fa-user"></i> <?php echo htmlspecialchars($item['patient_name']); ?></span>
                                <span><i class="fas fa-calendar"></i> <?php echo date('Y-m-d', strtotime($item['visit_date'])); ?></span>
                                <span><i class="fas fa-stethoscope"></i> د. <?php echo htmlspecialchars($item['doctor_name']); ?></span>
                            <?php elseif ($section == 'invoices'): ?>
                                <span><i class="fas fa-user"></i> <?php echo htmlspecialchars($item['patient_name']); ?></span>
                                <span><i class="fas fa-calendar"></i> <?php echo date('Y-m-d', strtotime($item['invoice_date'])); ?></span>
                                <span><i class="fas fa-dollar-sign"></i> <?php echo number_format($item['total_amount'], 2); ?></span>
                                <span class="result-status status-<?php echo strtolower($item['status']); ?>">
                                    <?php 
                                    $status_map = [
                                        'DRAFT' => 'مسودة',
                                        'ISSUED' => 'صادرة',
                                        'PARTIAL' => 'مدفوع جزئياً',
                                        'PAID' => 'مدفوع',
                                        'OVERDUE' => 'متأخر',
                                        'CANCELLED' => 'ملغية'
                                    ];
                                    echo $status_map[$item['status']] ?? $item['status'];
                                    ?>
                                </span>
                            <?php elseif ($section == 'employees'): ?>
                                <span><i class="fas fa-id-card"></i> رقم الموظف: <?php echo htmlspecialchars($item['employee_number']); ?></span>
                                <span><i class="fas fa-phone"></i> <?php echo htmlspecialchars($item['phone'] ?: $item['mobile'] ?: 'لا يوجد'); ?></span>
                                <span><i class="fas fa-briefcase"></i> <?php echo htmlspecialchars($item['job_title_ar'] ?: 'غير محدد'); ?></span>
                                <span><i class="fas fa-building"></i> <?php echo htmlspecialchars($item['department_name'] ?: 'غير محدد'); ?></span>
                            <?php elseif ($section == 'inventory'): ?>
                                <span><i class="fas fa-barcode"></i> كود: <?php echo htmlspecialchars($item['item_code']); ?></span>
                                <span><i class="fas fa-tag"></i> <?php echo htmlspecialchars($item['category_name'] ?: 'غير مصنف'); ?></span>
                                <span><i class="fas fa-cubes"></i> المخزون: <?php echo htmlspecialchars($item['current_stock']); ?></span>
                                <span><i class="fas fa-dollar-sign"></i> السعر: <?php echo number_format($item['selling_price'], 2); ?></span>
                            <?php elseif ($section == 'prosthetics'): ?>
                                <span><i class="fas fa-user"></i> <?php echo htmlspecialchars($item['patient_name']); ?></span>
                                <span><i class="fas fa-calendar"></i> <?php echo date('Y-m-d', strtotime($item['order_date'])); ?></span>
                                <span><i class="fas fa-teeth"></i> <?php echo htmlspecialchars($item['prosthetic_type']); ?></span>
                                <span><i class="fas fa-flask"></i> <?php echo htmlspecialchars($item['lab_name'] ?: 'داخلي'); ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php 
            endif;
        endforeach; 
        
        if (!$has_results):
        ?>
        <!-- لا توجد نتائج -->
        <div class="no-results">
            <i class="fas fa-frown"></i>
            <h3>لا توجد نتائج</h3>
            <p>عذراً، لم نتمكن من العثور على نتائج مطابقة لـ "<?php echo htmlspecialchars($search_term); ?>"</p>
            
            <!-- اقتراحات للبحث -->
            <div class="search-suggestions">
                <small>اقتراحات للبحث:</small>
                <div>
                    <span class="badge" onclick="document.querySelector('input[name=q]').value='محمد'; this.closest('form').submit();">محمد</span>
                    <span class="badge" onclick="document.querySelector('input[name=q]').value='يوسف'; this.closest('form').submit();">يوسف</span>
                    <span class="badge" onclick="document.querySelector('input[name=q]').value='مؤذن'; this.closest('form').submit();">مؤذن</span>
                    <span class="badge" onclick="document.querySelector('input[name=q]').value='احمد'; this.closest('form').submit();">احمد</span>
                    <span class="badge" onclick="document.querySelector('input[name=q]').value='123456'; this.closest('form').submit();">رقم وثيقة</span>
                    <span class="badge" onclick="document.querySelector('input[name=q]').value='تاج'; this.closest('form').submit();">تاج</span>
                    <span class="badge" onclick="document.querySelector('input[name=q]').value='زركونيا'; this.closest('form').submit();">زركونيا</span>
                </div>
            </div>
        </div>
        <?php endif; ?>
        
        <!-- ترقيم الصفحات -->
        <?php if ($search_type != 'all' && $total_results > $limit): ?>
        <?php
        $total_pages = ceil($total_results / $limit);
        $start_page = max(1, $page - 2);
        $end_page = min($total_pages, $page + 2);
        ?>
        <nav aria-label="Page navigation">
            <ul class="pagination">
                <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>">
                    <a class="page-link" href="?q=<?php echo urlencode($search_term); ?>&type=<?php echo $search_type; ?>&page=<?php echo $page-1; ?>" aria-label="Previous">
                        <i class="fas fa-chevron-right"></i>
                    </a>
                </li>
                
                <?php if ($start_page > 1): ?>
                <li class="page-item">
                    <a class="page-link" href="?q=<?php echo urlencode($search_term); ?>&type=<?php echo $search_type; ?>&page=1">1</a>
                </li>
                <?php if ($start_page > 2): ?>
                <li class="page-item disabled"><span class="page-link">...</span></li>
                <?php endif; ?>
                <?php endif; ?>
                
                <?php for ($i = $start_page; $i <= $end_page; $i++): ?>
                <li class="page-item <?php echo $i == $page ? 'active' : ''; ?>">
                    <a class="page-link" href="?q=<?php echo urlencode($search_term); ?>&type=<?php echo $search_type; ?>&page=<?php echo $i; ?>"><?php echo $i; ?></a>
                </li>
                <?php endfor; ?>
                
                <?php if ($end_page < $total_pages): ?>
                <?php if ($end_page < $total_pages - 1): ?>
                <li class="page-item disabled"><span class="page-link">...</span></li>
                <?php endif; ?>
                <li class="page-item">
                    <a class="page-link" href="?q=<?php echo urlencode($search_term); ?>&type=<?php echo $search_type; ?>&page=<?php echo $total_pages; ?>"><?php echo $total_pages; ?></a>
                </li>
                <?php endif; ?>
                
                <li class="page-item <?php echo $page >= $total_pages ? 'disabled' : ''; ?>">
                    <a class="page-link" href="?q=<?php echo urlencode($search_term); ?>&type=<?php echo $search_type; ?>&page=<?php echo $page+1; ?>" aria-label="Next">
                        <i class="fas fa-chevron-left"></i>
                    </a>
                </li>
            </ul>
        </nav>
        <?php endif; ?>
    <?php endif; ?>
</div>

<script>
$(document).ready(function() {
    // تفعيل البحث عند الضغط على Enter
    $('input[name=q]').on('keypress', function(e) {
        if (e.which === 13) {
            $(this).closest('form').submit();
        }
    });
    
    // تأثيرات حركية لنتائج البحث
    $('.search-result-item').hover(
        function() {
            $(this).css('transform', 'translateX(-5px)');
        },
        function() {
            $(this).css('transform', 'translateX(0)');
        }
    );
});
</script>

<?php
require_once '../../includes/footer.php';
?>