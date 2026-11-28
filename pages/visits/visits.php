<?php
// pages/visits/visits.php - إدارة الزيارات مع دعم خريطة الأسنان
ob_start();
require_once '../../config/config.php';
require_once '../../includes/functions.php';

// بداية الجلسة إذا لم تكن بدأت
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// تعريف is_super_admin لاستخدامه في معالجة طلبات AJAX قبل تحميل header
$is_super_admin = (($_SESSION['role_key'] ?? '') === 'SUPER_ADMIN' || 
                   ($_SESSION['role_key'] ?? '') === 'admin' ||
                   ($_SESSION['user_id'] ?? 0) == 1 ||
                   (isset($permissionsManager) && $permissionsManager->isUserSuperAdmin($_SESSION['user_id'] ?? 0)));

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    header('Location: ../../auth/login.php');
    exit;
}

canView('visits') or die('ليس لديك صلاحية لعرض الزيارات');

// الحصول على إجراء الطلب
$action = $_GET['action'] ?? 'list';
$visitId = $_GET['id'] ?? 0;
$patientId = $_GET['patient_id'] ?? 0;


/**
 * التحقق من قدرة المستخدم على عرض جميع بيانات الزيارات
 */
function canViewAllVisitsData($userId, $permissionsManager) {
    if ($permissionsManager->isUserSuperAdmin($userId)) {
        return true;
    }
    
    try {
        global $pdo;
        $stmt = $pdo->prepare("SELECT r.role_key FROM users u LEFT JOIN roles r ON u.role_id = r.id WHERE u.id = ?");
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $role = strtolower($row['role_key'] ?? '');
            if (in_array($role, ['super_admin', 'admin', 'accountant', 'receptionist', 'lab_manager'])) {
                return true;
            }
        }
    } catch (Exception $e) {
        logException('visits:canUserManageVisits', $e);
    }

    return false;
}

/**
 * تحويل صيغة الأسنان من قاعدة البيانات إلى مصفوفة
 */
function parseToothStringVisit($toothString) {
    if (empty($toothString)) {
        return [];
    }
    $teeth = explode(';', trim($toothString));
    $teeth = array_map('trim', $teeth);
    return array_filter($teeth);
}

/**
 * دمج مصفوفة الأسنان إلى نص للتخزين
 */
function buildToothStringVisit($teethArray) {
    if (empty($teethArray)) {
        return '';
    }
    return implode('; ', $teethArray) . ';';
}

/**
 * عرض الأسنان كـ badges في الجدول
 */
function renderTeethBadgesVisit($toothString) {
    global $pdo;
    
    if (empty($toothString)) {
        return '<span class="text-muted">—</span>';
    }
    
    $teethCodes = parseToothStringVisit($toothString);
    if (empty($teethCodes)) {
        return '<span class="text-muted">—</span>';
    }
    
    $placeholders = implode(',', array_fill(0, count($teethCodes), '?'));
    $stmt = $pdo->prepare("SELECT fdi_code, short_name_ar FROM teeth WHERE fdi_code IN ({$placeholders})");
    $stmt->execute($teethCodes);
    $teethNames = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    
    $badges = [];
    foreach ($teethCodes as $code) {
        $name = isset($teethNames[$code]) ? $teethNames[$code] : $code;
        $badges[] = '<span class="badge bg-info tooth-badge" title="' . htmlspecialchars($name) . '">' . htmlspecialchars($code) . '</span>';
    }
    
    return implode(' ', $badges);
}

/**
 * الحصول على قائمة الأطباء
 */
function getDoctorsForVisit() {
    global $pdo;
    
    try {
        $stmt = $pdo->prepare("
            SELECT id, first_name, father_name, last_name 
            FROM employees 
            WHERE (employee_type = 'DOCTOR' OR employee_type = 'TECHNICIAN' OR employee_type = 'NURSE') AND employment_status = 'ACTIVE'
            ORDER BY first_name, last_name
        ");
        $stmt->execute();
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Error getting doctors: " . $e->getMessage());
        return [];
    }
}

/**
 * الحصول على قائمة الأقسام
 */
function getDepartmentsForVisit() {
    global $pdo;
    
    try {
        $stmt = $pdo->prepare("
            SELECT id, department_name 
            FROM departments 
            WHERE is_active = 1
            ORDER BY department_name
        ");
        $stmt->execute();
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Error getting departments: " . $e->getMessage());
        return [];
    }
}

/**
 * الحصول على قائمة الخدمات
 */
function getServicesForVisit() {
    global $pdo;
    
    try {
        $stmt = $pdo->prepare("
            SELECT id, service_name_ar, price, procedure_duration 
            FROM services 
            WHERE is_active = 1
            ORDER BY service_name_ar
        ");
        $stmt->execute();
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Error getting services: " . $e->getMessage());
        return [];
    }
}

/**
 * إنشاء رقم زيارة
 */
function generateVisitNumberVisits() {
    global $pdo;
    
    try {
        $year = date('Y');
        
        $stmt = $pdo->prepare("SELECT visit_number FROM patient_visits WHERE visit_number LIKE ? ORDER BY id DESC LIMIT 1");
        $pattern = "VISIT-{$year}-%";
        $stmt->execute([$pattern]);
        $lastVisit = $stmt->fetch();
        
        if ($lastVisit && isset($lastVisit['visit_number'])) {
            $parts = explode('-', $lastVisit['visit_number']);
            $lastNumber = isset($parts[2]) ? intval($parts[2]) : 0;
            $newNumber = str_pad($lastNumber + 1, 4, '0', STR_PAD_LEFT);
        } else {
            $newNumber = '0001';
        }
        
        return "VISIT-{$year}-{$newNumber}";
        
    } catch (Exception $e) {
        error_log("Error generating visit number: " . $e->getMessage());
        return "VISIT-" . date('Y') . "-" . rand(1000, 9999);
    }
}

/**
 * إضافة خدمة للزيارة مع دعم الأسنان
 */
function addServiceToVisitVisits($visitId, $serviceId, $quantity = 1, $js_tooth = '') {
    global $pdo, $_SESSION;
    
    try {
        $serviceStmt = $pdo->prepare("SELECT price, service_name_ar FROM services WHERE id = ? AND is_active = 1");
        $serviceStmt->execute([$serviceId]);
        $service = $serviceStmt->fetch();
        
        if (!$service) {
            return false;
        }
        
        if (!empty($js_tooth)) {
            $js_tooth = preg_replace('/\s*;\s*/', ';', $js_tooth);
            $js_tooth = preg_replace('/;+/', ';', $js_tooth);
            $js_tooth = trim($js_tooth, '; ');
            if (!empty($js_tooth)) {
                $js_tooth .= ';';
            }
        }
        
        $unitPrice = floatval($service['price']);
        $totalPrice = $unitPrice * $quantity;
        
        $stmt = $pdo->prepare("
            INSERT INTO visit_services (
                visit_id, service_id, quantity, js_tooth, unit_price, total_price,
                discount_percentage, discount_amount, final_price, currency,
                notes, created_by, created_at, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, 0, 0, ?, 'USD', ?, ?, NOW(), NOW())
        ");
        
        return $stmt->execute([
            $visitId,
            $serviceId,
            $quantity,
            $js_tooth,
            $unitPrice,
            $totalPrice,
            $totalPrice,
            $service['service_name_ar'] ?? 'خدمة طبية',
            $_SESSION['user_id']
        ]);
        
    } catch (Exception $e) {
        error_log("Error adding service to visit: " . $e->getMessage());
        return false;
    }
}

/**
 * إنشاء رقم فاتورة للزيارة بالتنسيق الجديد INV-YYYY-MM-NNNN
 */
function generateInvoiceNumberForVisit() {
    global $pdo;
    
    try {
        // استخدام دالة generateInvoiceNumber من helpers
        if (function_exists('generateInvoiceNumber')) {
            return generateInvoiceNumber($pdo, 'invoices', 'INV');
        }
        
        // Fallback إذا لم تكن الدالة متاحة
        $year = date('Y');
        $stmt = $pdo->prepare("SELECT invoice_number FROM invoices WHERE invoice_number LIKE ? ORDER BY id DESC LIMIT 1");
        $stmt->execute(["INV-{$year}-%"]);
        $lastInvoice = $stmt->fetch();
        
        if ($lastInvoice) {
            $lastNumber = intval(substr($lastInvoice['invoice_number'], -6));
            $newNumber = str_pad($lastNumber + 1, 6, '0', STR_PAD_LEFT);
        } else {
            $newNumber = '000001';
        }
        
        return "INV-{$year}-{$newNumber}";
    } catch (Exception $e) {
        error_log("Error generating invoice number: " . $e->getMessage());
        throw new RuntimeException("تعذّر توليد رقم الفاتورة: " . $e->getMessage());
    }
}

/**
 * الحصول على الزيارات المصفاة مع فلترة تلقائية حسب المستخدم
 */
function getFilteredVisits($filters = []) {
    global $pdo, $_SESSION, $permissionsManager;
    
    try {
        $whereConditions = [];
        $params = [];
        
        // التحقق من صلاحية عرض جميع البيانات
        $userCanViewAll = canViewAllVisitsData($_SESSION['user_id'], $permissionsManager);
        
        // الحصول على معلومات المستخدم والموظف المرتبط به
        $userStmt = $pdo->prepare("
            SELECT u.id as user_id, u.role_id, e.id as employee_id, e.employee_type
            FROM users u
            LEFT JOIN employees e ON u.employee_id = e.id
            WHERE u.id = ?
        ");
        $userStmt->execute([$_SESSION['user_id']]);
        $currentUser = $userStmt->fetch(PDO::FETCH_ASSOC);
        
        // إذا كان المستخدم ليس لديه صلاحية عرض الكل، فقم بتصفية الزيارات
        if (!$userCanViewAll) {
            if (!empty($currentUser['employee_id'])) {
                $whereConditions[] = "v.doctor_id = ?";
                $params[] = $currentUser['employee_id'];
            } else {
                // fallback: filter by created_by if no employee_id
                $whereConditions[] = "v.created_by = ?";
                $params[] = $_SESSION['user_id'];
            }
        }
        
        // البحث النصي
        if (!empty($filters['search'])) {
            $whereConditions[] = "(p.first_name LIKE ? OR p.last_name LIKE ? OR p.patient_number LIKE ? OR v.visit_number LIKE ?)";
            $searchTerm = "%{$filters['search']}%";
            $params = array_merge($params, [$searchTerm, $searchTerm, $searchTerm, $searchTerm]);
        }
        
        // فلترة حسب الحالة
        if (!empty($filters['status'])) {
            $whereConditions[] = "v.status = ?";
            $params[] = $filters['status'];
        }
        
        // فلترة حسب التاريخ
        if (!empty($filters['date'])) {
            $whereConditions[] = "v.visit_date = ?";
            $params[] = $filters['date'];
        }
        
        // فلترة حسب الطبيب (للمستخدمين الذين لديهم صلاحية عرض الكل)
        if ($userCanViewAll && !empty($filters['doctor_id'])) {
            $whereConditions[] = "v.doctor_id = ?";
            $params[] = $filters['doctor_id'];
        }
        
        // فلترة حسب القسم
        if (!empty($filters['department_id'])) {
            $whereConditions[] = "v.department_id = ?";
            $params[] = $filters['department_id'];
        }
        
        // فلترة حسب نطاق تاريخ محدد (من - إلى)
        $hasDateFrom = !empty($filters['date_from']);
        $hasDateTo = !empty($filters['date_to']);
        if ($hasDateFrom || $hasDateTo) {
            if ($hasDateFrom && $hasDateTo) {
                $whereConditions[] = "v.visit_date BETWEEN ? AND ?";
                $params[] = $filters['date_from'];
                $params[] = $filters['date_to'];
            } elseif ($hasDateFrom) {
                $whereConditions[] = "v.visit_date >= ?";
                $params[] = $filters['date_from'];
            } else {
                $whereConditions[] = "v.visit_date <= ?";
                $params[] = $filters['date_to'];
            }
        } elseif (!empty($filters['time_range'])) {
            // فلترة حسب النطاق الزمني المحدد مسبقاً
            switch ($filters['time_range']) {
                case 'today':
                    $whereConditions[] = "v.visit_date = CURDATE()";
                    break;
                case 'yesterday':
                    $whereConditions[] = "v.visit_date = DATE_SUB(CURDATE(), INTERVAL 1 DAY)";
                    break;
                case 'tomorrow':
                    $whereConditions[] = "v.visit_date = DATE_ADD(CURDATE(), INTERVAL 1 DAY)";
                    break;
                case 'this_week':
                    $week = getWeekRange(0);
                    $whereConditions[] = "v.visit_date BETWEEN ? AND ?";
                    $params[] = $week['from'];
                    $params[] = $week['to'];
                    break;
                case 'last_week':
                    $week = getWeekRange(-1);
                    $whereConditions[] = "v.visit_date BETWEEN ? AND ?";
                    $params[] = $week['from'];
                    $params[] = $week['to'];
                    break;
                case 'next_week':
                    $week = getWeekRange(1);
                    $whereConditions[] = "v.visit_date BETWEEN ? AND ?";
                    $params[] = $week['from'];
                    $params[] = $week['to'];
                    break;
                case 'this_month':
                    $whereConditions[] = "MONTH(v.visit_date) = MONTH(CURDATE()) AND YEAR(v.visit_date) = YEAR(CURDATE())";
                    break;
                case 'last_month':
                    $whereConditions[] = "MONTH(v.visit_date) = MONTH(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)) AND YEAR(v.visit_date) = YEAR(DATE_SUB(CURDATE(), INTERVAL 1 MONTH))";
                    break;
                case 'all':
                    // لا نضيف شرط زمني
                    break;
            }
        } else {
            // الوضع الافتراضي: عرض زيارات اليوم فقط
            $whereConditions[] = "v.visit_date = CURDATE()";
        }
        
        $whereClause = '';
        if (!empty($whereConditions)) {
            $whereClause = 'WHERE ' . implode(' AND ', $whereConditions);
        }
        
        $sql = "
            SELECT v.*, 
                   p.first_name as patient_first_name, p.last_name as patient_last_name,
                   p.patient_number, p.phone, p.mobile,
                   e.first_name as doctor_first_name,
                   e.father_name as doctor_father_name,
                   e.last_name as doctor_last_name,
                   d.department_name,
                   (SELECT COALESCE(SUM(final_price), 0) FROM visit_services WHERE visit_id = v.id) as total_amount
            FROM patient_visits v
            JOIN patients p ON v.patient_id = p.id
            JOIN employees e ON v.doctor_id = e.id
            JOIN departments d ON v.department_id = d.id
            {$whereClause} 
            ORDER BY v.visit_date DESC, v.checkin_time DESC, v.id DESC
        ";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
        
    } catch (Exception $e) {
        error_log("Error getting filtered visits: " . $e->getMessage());
        return [];
    }
}

/**
 * معالجة تحديث خدمة كاملة (الكمية، السعر، الأسنان)
 */
function handleUpdateServiceFull($data) {
    global $pdo, $_SESSION;
    
    if (empty($data['visit_id']) || empty($data['service_id']) || !isset($data['quantity']) || !isset($data['unit_price'])) {
        echo json_encode(['success' => false, 'message' => 'بيانات غير مكتملة']);
        return;
    }
    
    $quantity = max(1, (int)$data['quantity']);
    $unitPrice = floatval($data['unit_price']);
    $totalPrice = $unitPrice * $quantity;
    $js_tooth = isset($data['js_tooth']) ? trim($data['js_tooth']) : '';
    
    if (!empty($js_tooth)) {
        // تنظيف الفراغات والفواصل المكررة
        $js_tooth = preg_replace('/\s*;\s*/', ';', $js_tooth);
        $js_tooth = preg_replace('/;+/', ';', $js_tooth);
        $js_tooth = trim($js_tooth, '; ');
        if (!empty($js_tooth)) {
            $js_tooth .= ';';
        }
    }
    
    try {
        $stmt = $pdo->prepare("
            UPDATE visit_services 
            SET quantity = ?, 
                unit_price = ?,
                total_price = ?,
                final_price = ?,
                js_tooth = ?,
                updated_at = NOW()
            WHERE id = ? AND visit_id = ?
        ");
        $result = $stmt->execute([$quantity, $unitPrice, $totalPrice, $totalPrice, $js_tooth, $data['service_id'], $data['visit_id']]);
        
        header('Content-Type: application/json');
        
        if ($result) {
            $services = getVisitServicesWithTeeth($data['visit_id']);
            $total = getVisitTotal($pdo, $data['visit_id']);
            
            echo json_encode([
                'success' => true,
                'message' => 'تم تحديث الخدمة بنجاح',
                'services' => $services,
                'total' => $total
            ]);
        } else {
            echo json_encode(['success' => false, 'message' => 'فشل في تحديث الخدمة']);
        }
    } catch (Exception $e) {
        error_log("Error updating service full: " . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'حدث خطأ أثناء تحديث الخدمة']);
    }
    exit;
}

/**
 * معالجة تحديث أسنان الخدمة فقط
 */
function handleUpdateServiceTeeth($data) {
    global $pdo, $_SESSION;
    
    if (empty($data['visit_id']) || empty($data['service_id'])) {
        echo json_encode(['success' => false, 'message' => 'بيانات غير مكتملة']);
        return;
    }
    
    $js_tooth = isset($data['js_tooth']) ? trim($data['js_tooth']) : '';
    
    if (!empty($js_tooth)) {
        // تنظيف الفراغات والفواصل المكررة
        $js_tooth = preg_replace('/\s*;\s*/', ';', $js_tooth);
        $js_tooth = preg_replace('/;+/', ';', $js_tooth);
        $js_tooth = trim($js_tooth, '; ');
        if (!empty($js_tooth)) {
            $js_tooth .= ';';
        }
    }
    
    try {
        $stmt = $pdo->prepare("
            UPDATE visit_services 
            SET js_tooth = ?,
                updated_at = NOW()
            WHERE id = ? AND visit_id = ?
        ");
        $result = $stmt->execute([$js_tooth, $data['service_id'], $data['visit_id']]);
        
        header('Content-Type: application/json');
        
        if ($result) {
            $services = getVisitServicesWithTeeth($data['visit_id']);
            $total = getVisitTotal($pdo, $data['visit_id']);
            
            echo json_encode([
                'success' => true,
                'message' => 'تم تحديث الأسنان بنجاح',
                'services' => $services,
                'total' => $total
            ]);
        } else {
            echo json_encode(['success' => false, 'message' => 'فشل في تحديث الأسنان']);
        }
    } catch (Exception $e) {
        error_log("Error updating service teeth: " . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'حدث خطأ أثناء تحديث الأسنان']);
    }
    exit;
}

/**
 * معالجة حذف خدمة
 */
function handleDeleteService($data) {
    global $pdo, $_SESSION;
    
    if (empty($data['visit_id']) || empty($data['service_id'])) {
        echo json_encode(['success' => false, 'message' => 'بيانات غير مكتملة']);
        return;
    }
    
    try {
        $stmt = $pdo->prepare("DELETE FROM visit_services WHERE id = ? AND visit_id = ?");
        $result = $stmt->execute([$data['service_id'], $data['visit_id']]);
        
        header('Content-Type: application/json');
        
        if ($result) {
            $services = getVisitServicesWithTeeth($data['visit_id']);
            $total = getVisitTotal($pdo, $data['visit_id']);
            
            echo json_encode([
                'success' => true,
                'message' => 'تم حذف الخدمة بنجاح',
                'services' => $services,
                'total' => $total
            ]);
        } else {
            echo json_encode(['success' => false, 'message' => 'فشل في حذف الخدمة']);
        }
    } catch (Exception $e) {
        error_log("Error deleting service: " . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'حدث خطأ أثناء حذف الخدمة']);
    }
    exit;
}

/**
 * معالجة إضافة زيارة جديدة
 */
function handleAddVisit($data) {
    global $pdo, $_SESSION;
    
    if (!hasPermission('visits', 'allow_add')) {
        showMessage('error', 'ليس لديك صلاحية لإضافة زيارات');
        return;
    }
    
    try {
        $requiredFields = ['patient_id', 'doctor_id', 'department_id', 'visit_date', 'checkin_time'];
        $missingFields = [];
        
        foreach ($requiredFields as $field) {
            if (empty($data[$field])) {
                $missingFields[] = $field;
            }
        }
        
        if (!empty($missingFields)) {
            showMessage('error', 'الحقول التالية مطلوبة: ' . implode(', ', $missingFields));
            return;
        }
        
        $visitNumber = generateVisitNumberVisits();
        $checkinDatetime = $data['visit_date'] . ' ' . $data['checkin_time'];
        
        $stmt = $pdo->prepare("
            INSERT INTO patient_visits (
                visit_number, patient_id, doctor_id, department_id, appointment_id,
                visit_date, checkin_time, checkout_time, visit_type, status,
                chief_complaint, notes, created_by, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, NULL, ?, 'CHECKED_IN', ?, ?, ?, NOW())
        ");
        
        $result = $stmt->execute([
            $visitNumber,
            $data['patient_id'],
            $data['doctor_id'],
            $data['department_id'],
            !empty($data['appointment_id']) ? $data['appointment_id'] : null,
            $data['visit_date'],
            $checkinDatetime,
            $data['visit_type'] ?? 'WALK_IN',
            $data['chief_complaint'] ?? null,
            $data['notes'] ?? null,
            $_SESSION['user_id']
        ]);
        
        if ($result) {
            $newId = $pdo->lastInsertId();
            notifyDoctorVisit($pdo, $data['doctor_id'], 'add', $data, (int)$_SESSION['user_id']);
            showMessage('success', 'تم إضافة الزيارة بنجاح');
            header('Location: visits.php?action=view&id=' . $newId);
            exit;
        } else {
            showMessage('error', 'فشل في إضافة الزيارة');
        }
        
    } catch (Exception $e) {
        error_log("Error adding visit: " . $e->getMessage());
        showMessage('error', 'حدث خطأ أثناء إضافة الزيارة: ');
    }
}

/**
 * فحص ملكية الزيارة لطلبات AJAX — يطبع خطأ JSON ويوقف التنفيذ عند الفشل
 */
function requireVisitOwnershipAjax($visitId): void {
    if (!canEditResource('visit', (int)$visitId)) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية لتعديل هذه الزيارة']);
        exit;
    }
}

/**
 * معالجة تعديل الزيارة
 */
function handleEditVisit($data, $visitId) {
    global $pdo, $permissionsManager, $userPermissions;

    if (!$permissionsManager->canEdit('visits', $userPermissions, $_SESSION['user_id'])) {
        showMessage('error', 'ليس لديك صلاحية لتعديل الزيارات');
        return;
    }

    // الصلاحيات المتقدمة: مالك الزيارة أو دور معفى فقط
    if (!canEditResource('visit', (int)$visitId)) {
        error_log("EDIT_VISIT: Ownership denied - visit_id=$visitId, user_id=" . ($_SESSION['user_id'] ?? 'none'));
        showMessage('error', 'لا تملك صلاحية تعديل هذه الزيارة — تخصّ لطبيبها أو منشئها');
        return;
    }
    
    try {
        if (empty($data['patient_id']) || empty($data['doctor_id']) || empty($data['department_id']) || empty($data['visit_date']) || empty($data['checkin_time'])) {
            showMessage('error', 'يرجى ملء جميع الحقول المطلوبة');
            return;
        }
        
        $checkinDatetime = $data['visit_date'] . ' ' . $data['checkin_time'];

        // قيمة الزيارة قبل التعديل — تُستخدم لتوثيق الحركة في سجل التدقيق
        $oldStmt = $pdo->prepare("SELECT patient_id, doctor_id, department_id, visit_date, checkin_time, chief_complaint, notes, status FROM patient_visits WHERE id = ?");
        $oldStmt->execute([$visitId]);
        $oldVisit = $oldStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        
        $stmt = $pdo->prepare("
            UPDATE patient_visits SET 
            patient_id = ?, doctor_id = ?, department_id = ?, visit_date = ?, 
            checkin_time = ?, chief_complaint = ?, notes = ?, status = ?,
            updated_at = CURRENT_TIMESTAMP 
            WHERE id = ?
        ");
        
        $result = $stmt->execute([
            $data['patient_id'],
            $data['doctor_id'],
            $data['department_id'],
            $data['visit_date'],
            $checkinDatetime,
            $data['chief_complaint'] ?? null,
            $data['notes'] ?? null,
            $data['status'] ?? 'CHECKED_IN',
            $visitId
        ]);
        
        if ($result) {
            $newStatus = $data['status'] ?? 'CHECKED_IN';

            // توثيق تعديل الزيارة نفسها (الحقول التي تغيّرت فقط)
            $visitNewValues = [
                'patient_id' => $data['patient_id'],
                'doctor_id' => $data['doctor_id'],
                'department_id' => $data['department_id'],
                'visit_date' => $data['visit_date'],
                'checkin_time' => $checkinDatetime,
                'chief_complaint' => $data['chief_complaint'] ?? null,
                'notes' => $data['notes'] ?? null,
                'status' => $newStatus,
            ];
            $visitOldAudit = [];
            $visitNewAudit = [];
            foreach ($visitNewValues as $field => $newValue) {
                $oldValue = $oldVisit[$field] ?? null;
                if ($field === 'visit_date') {
                    $oldValue = $oldValue ? substr((string)$oldValue, 0, 10) : null;
                }
                if ((string)$oldValue === (string)$newValue) continue;
                $visitOldAudit[$field] = $oldValue;
                $visitNewAudit[$field] = $newValue;
            }
            if (!empty($visitOldAudit)) {
                logAudit($pdo, 'UPDATE', 'patient_visits', $visitId, $visitOldAudit, $visitNewAudit);
            }
            
            if ($newStatus === 'COMPLETED') {
                syncVisitInvoice($pdo, $visitId);
            } else {
                cancelVisitInvoice($pdo, $visitId);
            }
            
            notifyDoctorVisit($pdo, $data['doctor_id'], 'edit', $data, (int)$_SESSION['user_id']);
            
            // إرسال إشعار تفصيلي عن تعديل الزيارة والفاتورة
            notifyVisitInvoiceUpdate($pdo, $visitId, $data, (int)$_SESSION['user_id']);
            
            showMessage('success', 'تم تحديث الزيارة بنجاح');
            header('Location: visits.php');
            exit;
        }
    } catch (Exception $e) {
        error_log("Error editing visit: " . $e->getMessage());
        showMessage('error', 'حدث خطأ أثناء تحديث الزيارة');
    }
}

/**
 * إرسال إشعار للطبيب بتفاصيل تعديل الزيارة والفاتورة
 */
function notifyVisitInvoiceUpdate($pdo, $visitId, $visitData, $userId) {
    try {
        // جلب اسم المريض
        $stmt = $pdo->prepare("SELECT CONCAT_WS(' ', first_name, NULLIF(father_name,''), last_name) as name FROM patients WHERE id = ?");
        $stmt->execute([$visitData['patient_id'] ?? 0]);
        $patientName = $stmt->fetchColumn() ?: 'مريض';
        
        // جلب الفاتورة المرتبطة
        $stmt = $pdo->prepare("SELECT id, invoice_number, total_amount FROM invoices WHERE visit_id = ? AND deleted_at IS NULL LIMIT 1");
        $stmt->execute([$visitId]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
        
        // جلب اسم المستخدم الذي قام بالتعديل
        $stmt = $pdo->prepare("SELECT COALESCE(CONCAT_WS(' ', e.first_name, NULLIF(e.father_name,''), e.last_name), u.full_name, u.username) as name FROM users u LEFT JOIN employees e ON u.employee_id = e.id WHERE u.id = ?");
        $stmt->execute([$userId]);
        $editorName = $stmt->fetchColumn() ?: 'النظام';
        
        // جلب الطبيب المسؤول
        $stmt = $pdo->prepare("SELECT id FROM users WHERE employee_id = ? LIMIT 1");
        $stmt->execute([$visitData['doctor_id'] ?? 0]);
        $doctorUser = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$doctorUser) return;
        
        $subject = "تعديل زيارة وفاتورة";
        $message = "تم تعديل الزيارة والفاتورة للمريض: {$patientName}\n";
        if ($invoice) {
            $message .= "رقم الفاتورة: {$invoice['invoice_number']}\n";
            $message .= "إجمالي الفاتورة: " . number_format($invoice['total_amount'], 2) . " USD\n";
        }
        $message .= "تم التعديل بواسطة: {$editorName}\n";
        $message .= "التاريخ: " . date('Y-m-d H:i:s');
        
        notifyDoctor($pdo, $userId, $doctorUser['id'], $subject, $message);
        
    } catch (Exception $e) {
        error_log("Error notifying visit-invoice update: " . $e->getMessage());
    }
}

/**
 * إرسال إشعار للطبيب والاستقبال والمحاسبة بأن الزيارة اكتملت بدون فاتورة
 */
function notifyVisitCompletedWithoutInvoice($pdo, $visitId) {
    try {
        $stmt = $pdo->prepare("
            SELECT v.visit_number, v.doctor_id, v.patient_id,
                   CONCAT(p.first_name, ' ', IFNULL(p.father_name,''), ' ', p.last_name) as patient_name
            FROM patient_visits v
            JOIN patients p ON v.patient_id = p.id
            WHERE v.id = ?
        ");
        $stmt->execute([$visitId]);
        $visit = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$visit) return;

        $visitNumber = $visit['visit_number'];
        $patientName = $visit['patient_name'];
        $subject = "زيارة مكتملة بدون فاتورة";
        $message = "الزيارة رقم: {$visitNumber}\nالمريض: {$patientName}\nتم إكمالها بدون تسجيل فاتورة.\nيرجى متابعة إنشاء الفاتورة.";

        // إشعار الطبيب المسؤول
        $doctorUserIds = [];
        $stmt = $pdo->prepare("SELECT id FROM users WHERE employee_id = ? AND is_active = 1 AND deleted_at IS NULL");
        $stmt->execute([$visit['doctor_id']]);
        $doctorUserIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $senderUserId = (int)($_SESSION['user_id'] ?? 1);
        foreach ($doctorUserIds as $uid) {
            notifyDoctor($pdo, $senderUserId, $uid, $subject, $message);
        }

        // إشعار مستخدمي الاستقبال والمحاسبة
        $stmt = $pdo->prepare("
            SELECT DISTINCT u.id
            FROM users u
            JOIN roles r ON u.role_id = r.id
            WHERE r.role_key IN ('receptionist', 'RECEPTIONIST', 'accountant', 'ACCOUNTANT', 'admin', 'ADMIN')
            AND u.is_active = 1 AND u.deleted_at IS NULL
        ");
        $stmt->execute();
        $notifyUserIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

        foreach ($notifyUserIds as $uid) {
            if ((int)$uid === $senderUserId) continue;
            notifyDoctor($pdo, $senderUserId, (int)$uid, $subject, $message);
        }

    } catch (Exception $e) {
        error_log("notifyVisitCompletedWithoutInvoice error: " . $e->getMessage());
    }
}

/**
 * تسجيل زيارة مكتملة بدون فاتورة للتذكير اليومي
 */
function registerVisitReminder($pdo, $visitId) {
    try {
        $stmt = $pdo->prepare("
            SELECT v.visit_number,
                   CONCAT(p.first_name, ' ', IFNULL(p.father_name,''), ' ', p.last_name) as patient_name
            FROM patient_visits v
            JOIN patients p ON v.patient_id = p.id
            WHERE v.id = ?
        ");
        $stmt->execute([$visitId]);
        $visit = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$visit) return;

        $stmt = $pdo->prepare("
            INSERT INTO visit_invoice_reminders (visit_id, visit_number, patient_name, last_reminded_at, reminder_count)
            VALUES (?, ?, ?, NOW(), 1)
            ON DUPLICATE KEY UPDATE last_reminded_at = NOW(), reminder_count = reminder_count + 1, is_resolved = 0, resolved_at = NULL
        ");
        $stmt->execute([$visitId, $visit['visit_number'], $visit['patient_name']]);

    } catch (Exception $e) {
        error_log("registerVisitReminder error: " . $e->getMessage());
    }
}

/**
 * إزالة تذكير الزيارة (عند إنشاء فاتورة أو تحويلها لمجانية)
 */
function clearVisitReminder($pdo, $visitId) {
    try {
        $stmt = $pdo->prepare("UPDATE visit_invoice_reminders SET is_resolved = 1, resolved_at = NOW() WHERE visit_id = ?");
        $stmt->execute([$visitId]);

    } catch (Exception $e) {
        error_log("clearVisitReminder error: " . $e->getMessage());
    }
}

/**
 * حذف الفاتورة المرتبطة بالزيارة وكل ما يتبعها (hard delete مع CASCADE)
 */
function deleteVisitInvoice($pdo, $visitId) {
    try {
        $stmt = $pdo->prepare("SELECT id, invoice_number FROM invoices WHERE visit_id = ? AND deleted_at IS NULL LIMIT 1");
        $stmt->execute([$visitId]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$invoice) {
            return;
        }
        
        $invoiceId = $invoice['id'];
        
        // تسجيل العملية قبل الحذف
        logAudit($pdo, 'DELETE', 'invoices', $invoiceId, null, [
            'invoice_number' => $invoice['invoice_number'],
            'reason' => 'تغيير حالة الزيارة إلى غير مكتملة - حذف الفاتورة وجميع متعلقاتها'
        ]);
        
        // الحذف الفعلي - CASCADE FK يحذف تلقائياً:
        // invoice_items, receivables, billable_items, doctor_revenues, invoice_payments
        $stmt = $pdo->prepare("UPDATE invoices SET deleted_at = NOW(), status = 'CANCELLED' WHERE id = ? AND deleted_at IS NULL");
        $stmt->execute([$invoiceId]);
        
    } catch (Exception $e) {
        error_log("Error deleting invoice for visit $visitId: " . $e->getMessage());
    }
}

/**
 * إلغاء ناعم للفاتورة المرتبطة بالزيارة (يبقي السجلات المالية)
 */
function cancelVisitInvoice($pdo, $visitId) {
    try {
        $stmt = $pdo->prepare("SELECT id, invoice_number, status FROM invoices WHERE visit_id = ? AND deleted_at IS NULL AND status != 'CANCELLED' ORDER BY id DESC LIMIT 1");
        $stmt->execute([$visitId]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$invoice || $invoice['status'] === 'CANCELLED') {
            return;
        }
        
        $invoiceId = $invoice['id'];
        $userId = $_SESSION['user_id'] ?? 1;
        
        // جلب اسم الموظف أو المستخدم
        $userStmt = $pdo->prepare("SELECT COALESCE(CONCAT_WS(' ', e.first_name, NULLIF(e.father_name,''), e.last_name), u.full_name, u.username) as name FROM users u LEFT JOIN employees e ON u.employee_id = e.id WHERE u.id = ?");
        $userStmt->execute([$userId]);
        $userName = $userStmt->fetchColumn() ?: 'النظام';
        $userStmt->closeCursor();
        
        $cancelNote = "[تم الإلغاء في " . date('Y-m-d') . " الساعة " . date('H:i') . "] بواسطة: {$userName} | سبب: تغيير حالة الزيارة إلى غير مكتملة";
        
        $updStmt = $pdo->prepare("
            UPDATE invoices SET 
                status = 'CANCELLED',
                notes = CONCAT(IFNULL(notes, ''), '\n\n', ?),
                updated_at = NOW(),
                updated_by = ?
            WHERE id = ?
        ");
        $updStmt->execute([$cancelNote, $userId, $invoiceId]);
        
        logAudit($pdo, 'CANCEL', 'invoices', $invoiceId, null, [
            'invoice_number' => $invoice['invoice_number'],
            'reason' => 'تغيير حالة الزيارة إلى غير مكتملة'
        ]);
        
    } catch (Exception $e) {
        error_log("Error cancelling invoice for visit $visitId: " . $e->getMessage());
    }
}

/**
 * اسم المستخدم/الموظف الذي أجرى التعديل — يُستخدم في ملاحظات الفاتورة واللوج
 */
function visitInvoiceEditorName($pdo, $userId): string
{
    try {
        $stmt = $pdo->prepare("SELECT COALESCE(CONCAT_WS(' ', e.first_name, NULLIF(e.father_name,''), e.last_name), u.full_name, u.username) FROM users u LEFT JOIN employees e ON u.employee_id = e.id WHERE u.id = ? LIMIT 1");
        $stmt->execute([(int)$userId]);
        return (string)($stmt->fetchColumn() ?: 'النظام');
    } catch (Throwable $e) {
        return 'النظام';
    }
}

/**
 * مزامنة الفاتورة المرتبطة بالزيارة: تحديث أو إنشاء
 */
function syncVisitInvoice($pdo, $visitId) {
    try {
        // حساب إجمالي الخدمات من قاعدة البيانات
        $totalStmt = $pdo->prepare("SELECT COALESCE(SUM(final_price), 0) as total FROM visit_services WHERE visit_id = ?");
        $totalStmt->execute([$visitId]);
        $totalAmount = (float)($totalStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);
        
        if ($totalAmount <= 0) {
            // القيمة 0 - لا نبني فاتورة، نرسل إشعار ونسجل تذكيراً
            // لكن فقط إذا كانت الزيارة مكتملة (قد نكون في منتصف التحرير)
            $stmt = $pdo->prepare("SELECT status FROM patient_visits WHERE id = ?");
            $stmt->execute([$visitId]);
            $visitStatus = $stmt->fetchColumn();
            if ($visitStatus === 'COMPLETED') {
                // الزيارات المجانية لا تحتاج إشعار للمحاسبين
            }
            return;
        }
        
        // جلب خدمات الزيارة مع بيانات الأسنان
        $services = getVisitServicesWithTeeth($visitId);
        
        // التحقق من وجود فاتورة مرتبطة
        $stmt = $pdo->prepare("SELECT id, invoice_number, paid_amount, subtotal, total_amount, remaining_amount, status FROM invoices WHERE visit_id = ? AND deleted_at IS NULL AND status != 'CANCELLED' ORDER BY id DESC LIMIT 1");
        $stmt->execute([$visitId]);
        $invoice = $stmt->fetch(PDO::FETCH_ASSOC);
        
        $currency = getSystemSetting('default_currency', 'financial', 'USD');
        $editorId = (int)($_SESSION['user_id'] ?? 0);
        $editorName = visitInvoiceEditorName($pdo, $editorId);
        
        if ($invoice) {
            // تحديث الفاتورة الموجودة
            $invoiceId = $invoice['id'];
            $paidAmount = (float)($invoice['paid_amount'] ?? 0);
            $oldTotal = (float)($invoice['total_amount'] ?? 0);
            $oldRemaining = (float)($invoice['remaining_amount'] ?? 0);
            $oldStatus = (string)($invoice['status'] ?? '');
            $oldItemsStmt = $pdo->prepare("SELECT COUNT(*) FROM invoice_items WHERE invoice_id = ?");
            $oldItemsStmt->execute([$invoiceId]);
            $oldItemsCount = (int)$oldItemsStmt->fetchColumn();
            // إبقاء إجمالي المواد المستهلكة إن وُجدت (لا تحذف بنودها)
            $matStmt = $pdo->prepare("SELECT COALESCE(SUM(total_price), 0) as m FROM material_sales WHERE invoice_id = ?");
            $matStmt->execute([$invoiceId]);
            $materialsTotal = (float)($matStmt->fetchColumn());
            $totalAmount += $materialsTotal;
            $remainingAmount = max(0, $totalAmount - $paidAmount);
            $newStatus = $remainingAmount <= 0 ? 'PAID' : ($paidAmount > 0 ? 'PARTIAL' : 'ISSUED');
            
            $newItemsCount = count($services);
            $changeNote = sprintf(
                "[%s] تحديث تلقائي بسبب تعديل الزيارة بواسطة: %s | الإجمالي: %s ← %s USD | المتبقي: %s ← %s USD | الحالة: %s ← %s | البنود: %d ← %d",
                date('Y-m-d H:i:s'), $editorName,
                number_format($oldTotal, 2), number_format($totalAmount, 2),
                number_format($oldRemaining, 2), number_format($remainingAmount, 2),
                $oldStatus, $newStatus, $oldItemsCount, $newItemsCount
            );

            $stmt = $pdo->prepare("
                UPDATE invoices SET 
                subtotal = ?, total_amount = ?, remaining_amount = ?,
                tax_amount = 0, discount_amount = 0, status = ?,
                notes = CONCAT(IFNULL(notes, ''), '\\n\\n', ?),
                updated_at = NOW(), updated_by = ?
                WHERE id = ?
            ");
            $stmt->execute([$totalAmount, $totalAmount, $remainingAmount, $newStatus, $changeNote, $editorId, $invoiceId]);
            
            // حذف بنود الخدمة القديمة فقط (دون بنود المواد المستهلكة المرتبطة بـ material_sales)
            $pdo->exec("
                DELETE ii FROM invoice_items ii
                LEFT JOIN material_sales ms ON ms.invoice_item_id = ii.id
                WHERE ii.invoice_id = $invoiceId AND ms.id IS NULL
            ");
            
            $itemStmt = $pdo->prepare("
                INSERT INTO invoice_items (
                    invoice_id, service_id, item_description, item_description_ar,
                    quantity, unit_price, total_price, currency, created_by, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            
            foreach ($services as $service) {
                $teethText = !empty($service['js_tooth']) ? ' (الأسنان: ' . str_replace(';', ',', rtrim($service['js_tooth'], '; ')) . ')' : '';
                $itemStmt->execute([
                    $invoiceId,
                    $service['service_id_original'] ?? $service['service_id'],
                    $service['service_name'] ?? '',
                    ($service['service_name_ar'] ?? '') . $teethText,
                    $service['quantity'],
                    $service['unit_price'],
                    $service['total_price'],
                    $currency,
                    $_SESSION['user_id']
                ]);
            }

            // توثيق حركة تحديث الفاتورة في سجل التدقيق
            logAudit($pdo, 'UPDATE', 'invoices', $invoiceId, [
                'invoice_number' => $invoice['invoice_number'],
                'total_amount' => $oldTotal,
                'remaining_amount' => $oldRemaining,
                'status' => $oldStatus,
                'items_count' => $oldItemsCount,
                'reason' => 'تعديل الزيارة رقم ' . $visitId,
            ], [
                'invoice_number' => $invoice['invoice_number'],
                'total_amount' => $totalAmount,
                'remaining_amount' => $remainingAmount,
                'status' => $newStatus,
                'items_count' => $newItemsCount,
                'note' => $changeNote,
            ]);
            
            // إزالة أي تذكير سابق (تم إنشاء/تحديث فاتورة)
            clearVisitReminder($pdo, $visitId);
            
        } else {
            // إنشاء فاتورة جديدة
            $invoiceNumber = generateInvoiceNumberForVisit();
            $visitStmt = $pdo->prepare("SELECT v.* FROM patient_visits v WHERE v.id = ?");
            $visitStmt->execute([$visitId]);
            $visit = $visitStmt->fetch();
            
            if ($visit) {
                $createdNote = sprintf("[%s] تم إنشاء الفاتورة تلقائياً بسبب تعديل الزيارة بواسطة: %s | الإجمالي: %s USD",
                    date('Y-m-d H:i:s'), $editorName, number_format($totalAmount, 2));
                $stmt = $pdo->prepare("
                    INSERT INTO invoices (
                        invoice_number, patient_id, visit_id, invoice_date, due_date,
                        subtotal, tax_amount, discount_amount, total_amount, paid_amount,
                        remaining_amount, status, direction, notes, created_by, created_at
                    ) VALUES (?, ?, ?, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 30 DAY), ?, 0, 0, ?, 0, ?, 'ISSUED', 'INCOMING', ?, ?, NOW())
                ");
                $stmt->execute([
                    $invoiceNumber,
                    $visit['patient_id'],
                    $visitId,
                    $totalAmount,
                    $totalAmount,
                    $totalAmount,
                    $createdNote,
                    $editorId
                ]);
                
            $invoiceId = $pdo->lastInsertId();
            clampInvoiceAmounts($pdo, $invoiceId);
            
                $itemStmt = $pdo->prepare("
                    INSERT INTO invoice_items (
                        invoice_id, service_id, item_description, item_description_ar,
                        quantity, unit_price, total_price, currency, created_by, created_at
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                ");
                
                foreach ($services as $service) {
                    $teethText = !empty($service['js_tooth']) ? ' (الأسنان: ' . str_replace(';', ',', rtrim($service['js_tooth'], '; ')) . ')' : '';
                    $itemStmt->execute([
                        $invoiceId,
                        $service['service_id_original'] ?? $service['service_id'],
                        $service['service_name'] ?? '',
                        ($service['service_name_ar'] ?? '') . $teethText,
                        $service['quantity'],
                        $service['unit_price'],
                        $service['total_price'],
                        $currency,
                        $_SESSION['user_id']
                    ]);
                }
                
                // إنشاء سجل عمولة الطبيب
                createDoctorRevenue($pdo, $invoiceId, $visitId);

                // توثيق إنشاء الفاتورة من تعديل الزيارة في سجل التدقيق
                logAudit($pdo, 'INSERT', 'invoices', $invoiceId, null, [
                    'invoice_number' => $invoiceNumber,
                    'visit_id' => $visitId,
                    'total_amount' => $totalAmount,
                    'note' => $createdNote,
                ]);
                
                // إزالة أي تذكير سابق (تم إنشاء فاتورة جديدة)
                clearVisitReminder($pdo, $visitId);
            }
        }
        
    } catch (Exception $e) {
        error_log("Error syncing invoice for visit $visitId: " . $e->getMessage());
    }
}

/**
 * تسجيل المريض في قائمة انتظار مواعيد المتابعة (يُستدعى قبل إكمال الزيارة / تسجيل الدفعة)
 */
function registerVisitFollowUpWaiting($pdo, $visitId, $doctorId = 0) {
    $stmt = $pdo->prepare("SELECT patient_id, department_id, doctor_id FROM patient_visits WHERE id = ?");
    $stmt->execute([$visitId]);
    $v = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$v) return false;

    $patientId     = (int)$v['patient_id'];
    $departmentId  = (int)($v['department_id'] ?? 0);
    $finalDoctorId = $doctorId > 0 ? $doctorId : (int)($v['doctor_id'] ?? 0);
    $requestedBy   = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;

    // الخدمة الأساسية للزيارة (إن وُجدت)
    $serviceId = 0;
    $svcStmt = $pdo->prepare("SELECT service_id FROM visit_services WHERE visit_id = ? ORDER BY id ASC LIMIT 1");
    $svcStmt->execute([$visitId]);
    $svcRow = $svcStmt->fetch(PDO::FETCH_ASSOC);
    if ($svcRow) $serviceId = (int)$svcRow['service_id'];

    if ($serviceId > 0) {
        $chk = $pdo->prepare("SELECT id FROM appointment_waiting_list WHERE patient_id = ? AND doctor_id = ? AND service_id = ? AND status = 'WAITING'");
        $chk->execute([$patientId, $finalDoctorId, $serviceId]);
    } else {
        $chk = $pdo->prepare("SELECT id FROM appointment_waiting_list WHERE patient_id = ? AND doctor_id = ? AND service_id IS NULL AND status = 'WAITING'");
        $chk->execute([$patientId, $finalDoctorId]);
    }
    if ($chk->fetch()) return true;

    $ins = $pdo->prepare("INSERT INTO appointment_waiting_list (patient_id, department_id, doctor_id, service_id, status, requested_by, created_at) VALUES (?, ?, ?, ?, 'WAITING', ?, NOW())");
    $ins->execute([$patientId, $departmentId, $finalDoctorId, $serviceId > 0 ? $serviceId : null, $requestedBy]);
    if (function_exists('logAudit')) {
        logAudit($pdo, 'INSERT', 'appointment_waiting_list', $pdo->lastInsertId(), null, ['patient_id' => $patientId, 'doctor_id' => $finalDoctorId]);
    }
    return true;
}

/**
 * معالجة إكمال الزيارة
 */
function handleCompleteVisit($visitId) {
    global $pdo, $permissionsManager, $userPermissions;
    
    if (!$permissionsManager->canEdit('visits', $userPermissions, $_SESSION['user_id'])) {
        showMessage('error', 'ليس لديك صلاحية لإكمال الزيارات');
        return false;
    }
    
    // الصلاحيات المتقدمة: مالك الزيارة أو دور معفى فقط
    if (!canEditResource('visit', (int)$visitId)) {
        showMessage('error', 'لا تملك صلاحية إكمال هذه الزيارة — تخصّ لطبيبها أو منشئها');
        return false;
    }
    
    // === تسجيل موعد متابعة اختياري (قبل إكمال الزيارة) إن طُلب ===
    if (!empty($_GET['follow_up'])) {
        registerVisitFollowUpWaiting($pdo, (int)$visitId, (int)($_GET['follow_doctor_id'] ?? 0));
    }

    try {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        $pdo->beginTransaction();
        
        $stmt = $pdo->prepare("UPDATE patient_visits SET status = 'COMPLETED', checkout_time = NOW(), updated_at = CURRENT_TIMESTAMP WHERE id = ?");
        $result = $stmt->execute([$visitId]);
        
        if ($result) {
            $visitStmt = $pdo->prepare("
                SELECT v.*, p.patient_number 
                FROM patient_visits v 
                JOIN patients p ON v.patient_id = p.id 
                WHERE v.id = ?
            ");
            $visitStmt->execute([$visitId]);
            $visit = $visitStmt->fetch();
            
            if ($visit) {
                $totalStmt = $pdo->prepare("SELECT COALESCE(SUM(final_price), 0) as total FROM visit_services WHERE visit_id = ?");
                $totalStmt->execute([$visitId]);
                $total = $totalStmt->fetch();
                $totalAmount = $total['total'] ?? 0;
                
                $invoiceId = 0;
                $newInvoice = false;

                if ($totalAmount > 0) {
                    // فحص وجود فاتورة مسبقة مرتبطة بالزيارة
                    $invChk = $pdo->prepare("SELECT * FROM invoices WHERE visit_id = ? AND deleted_at IS NULL AND status != 'CANCELLED' ORDER BY id DESC LIMIT 1");
                    $invChk->execute([$visitId]);
                    $existingInvoice = $invChk->fetch(PDO::FETCH_ASSOC);

                    if ($existingInvoice) {
                        $paidAmount = (float)($existingInvoice['paid_amount'] ?? 0);
                        $invTotal   = (float)($existingInvoice['total_amount'] ?? 0);
                        $remaining  = (float)($existingInvoice['remaining_amount'] ?? 0);
                        $fullyPaid  = ($invTotal > 0 && ($paidAmount >= $invTotal || $remaining <= 0));

                        if ($fullyPaid) {
                            // مدفوعة بالكامل: لا نحدّث، نُعلِم المستخدم بحذفها
                            if ($pdo->inTransaction()) { $pdo->commit(); }
                            showMessage('warning', 'الفاتورة المرتبطة بالزيارة مدفوعة بالكامل. يجب حذف الفاتورة المرتبطة بالزيارة لتتمكن من تعديل بياناتها.');
                            try {
                                notifyDoctorVisit($pdo, $visit['doctor_id'], 'complete', $visit, (int)$_SESSION['user_id']);
                            } catch (Exception $e) {
                                error_log("notifyDoctorVisit failed (visit $visitId): " . $e->getMessage());
                            }
                            return true;
                        }

                        // غير مدفوعة بالكامل: تحديث بيانات الفاتورة القائمة
                        $invoiceId = (int)$existingInvoice['id'];
                        $newInvoice = false;

                        // حذف بنود الفاتورة القديمة وإعادة بنائها من الخدمات الحالية
                        $pdo->prepare("DELETE FROM invoice_items WHERE invoice_id = ?")->execute([$invoiceId]);

                        $services = getVisitServicesWithTeeth($visitId);
                        $itemStmt = $pdo->prepare("
                            INSERT INTO invoice_items (
                                invoice_id, service_id, item_description, item_description_ar,
                                quantity, unit_price, total_price, currency, created_by, created_at
                            ) VALUES (?, ?, ?, ?, ?, ?, ?, 'USD', ?, NOW())
                        ");
                        foreach ($services as $service) {
                            $teethText = !empty($service['js_tooth']) ? ' (الأسنان: ' . str_replace(';', ',', rtrim($service['js_tooth'], '; ')) . ')' : '';
                            $itemStmt->execute([
                                $invoiceId,
                                $service['service_id_original'] ?? $service['service_id'],
                                $service['service_name'] ?? '',
                                ($service['service_name_ar'] ?? '') . $teethText,
                                $service['quantity'],
                                $service['unit_price'],
                                $service['total_price'],
                                $_SESSION['user_id']
                            ]);
                        }

                        // تحديث إجماليات الفاتورة مع الحفاظ على المبلغ المحصل سابقًا
                        $newRemaining = max(0, $totalAmount - $paidAmount);
                        $pdo->prepare("UPDATE invoices SET subtotal=?, total_amount=?, remaining_amount=?, updated_at=CURRENT_TIMESTAMP WHERE id=?")
                            ->execute([$totalAmount, $totalAmount, $newRemaining, $invoiceId]);

                        // المواد: إن وُجد استهلاك سابق يُتجاهل تلقائيًا (يمنع التكرار والخصم المزدوج)
                        if (function_exists('consumeServiceMaterialsForInvoice')) {
                            consumeServiceMaterialsForInvoice($pdo, $invoiceId, $visitId, $_SESSION['user_id']);
                        }

                        clearVisitReminder($pdo, $visitId);
                    } else {
                        // لا توجد فاتورة مسبقة: إنشاء فاتورة جديدة
                        $newInvoice = true;
                        $invoiceNumber = generateInvoiceNumberForVisit();
                        $invoiceStmt = $pdo->prepare("
                            INSERT INTO invoices (
                                invoice_number, patient_id, visit_id, invoice_date, due_date,
                                subtotal, tax_amount, discount_amount, total_amount, paid_amount,
                                remaining_amount, status, direction, created_by, created_at
                            ) VALUES (?, ?, ?, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 30 DAY), ?, 0, 0, ?, 0, ?, 'ISSUED', 'INCOMING', ?, NOW())
                        ");

                        $invoiceStmt->execute([
                            $invoiceNumber,
                            $visit['patient_id'],
                            $visitId,
                            $totalAmount,
                            $totalAmount,
                            $totalAmount,
                            $_SESSION['user_id']
                        ]);

                        $invoiceId = $pdo->lastInsertId();

                        $services = getVisitServicesWithTeeth($visitId);
                        $itemStmt = $pdo->prepare("
                            INSERT INTO invoice_items (
                                invoice_id, service_id, item_description, item_description_ar,
                                quantity, unit_price, total_price, currency, created_by, created_at
                            ) VALUES (?, ?, ?, ?, ?, ?, ?, 'USD', ?, NOW())
                        ");

                        foreach ($services as $service) {
                            $teethText = !empty($service['js_tooth']) ? ' (الأسنان: ' . str_replace(';', ',', rtrim($service['js_tooth'], '; ')) . ')' : '';
                            $itemStmt->execute([
                                $invoiceId,
                                $service['service_id_original'] ?? $service['service_id'],
                                $service['service_name'] ?? '',
                                ($service['service_name_ar'] ?? '') . $teethText,
                                $service['quantity'],
                                $service['unit_price'],
                                $service['total_price'],
                                $_SESSION['user_id']
                            ]);
                        }

                        // استهلاك مواد الخدمة وربطها بالفاتورة وخصمها من المستودع
                        if (function_exists('consumeServiceMaterialsForInvoice')) {
                            $materialsTotal = consumeServiceMaterialsForInvoice($pdo, $invoiceId, $visitId, $_SESSION['user_id']);
                            if ($materialsTotal > 0) {
                                $totalAmount += $materialsTotal;
                                $pdo->prepare("UPDATE invoices SET subtotal=?, total_amount=?, remaining_amount=? WHERE id=?")
                                    ->execute([$totalAmount, $totalAmount, $totalAmount, $invoiceId]);
                            }
                        }

                        clearVisitReminder($pdo, $visitId);
                    }
                } else {
                    // القيمة 0 - لا نبني فاتورة، نرسل إشعار ونسجل تذكيراً
                    // الزيارات المجانية لا تحتاج إشعار للمحاسبين
                }
            }
            
            if ($pdo->inTransaction()) { $pdo->commit(); }

            // إنشاء سجل عمولة الطبيب (خارج المعاملة: لا يبطل إكمال الزيارة عند فشله)
            try {
                if (!empty($newInvoice) && $invoiceId > 0) {
                    createDoctorRevenue($pdo, $invoiceId, $visitId);
                }
            } catch (Exception $e) {
                error_log("createDoctorRevenue failed (visit $visitId): " . $e->getMessage());
            }

            // إشعار الطبيب بإكمال الزيارة
            try {
                if ($visit) {
                    notifyDoctorVisit($pdo, $visit['doctor_id'], 'complete', $visit, (int)$_SESSION['user_id']);
                }
            } catch (Exception $e) {
                error_log("notifyDoctorVisit failed (visit $visitId): " . $e->getMessage());
            }

            $msg = ($totalAmount > 0)
                ? (empty($newInvoice) ? 'تم إكمال الزيارة وتحديث الفاتورة المرتبطة' : 'تم إكمال الزيارة وإنشاء فاتورة تلقائياً')
                : 'تم إكمال الزيارة (بدون فاتورة - قيمة الخدمات 0)';
            showMessage('success', $msg);
            return true;
        } else {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            showMessage('error', 'فشل في إكمال الزيارة');
            return false;
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log("Error completing visit: " . $e->getMessage() . "\n" . $e->getTraceAsString());
        showMessage('error', 'حدث خطأ أثناء إكمال الزيارة: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES));
        return false;
    }
}

/**
 * معالجة إكمال الزيارة مع دفعة (يُنشئ فاتورة + سند قبض + مرتجع / تصريف)
 */
function handleCompleteVisitWithPayment($visitId, $paymentData = []) {
    global $pdo, $_SESSION;
    
    if ($visitId <= 0) {
        echo json_encode(['success' => false, 'message' => 'معرف الزيارة غير صالح']);
        return;
    }
    
    // الصلاحيات المتقدمة: مالك الزيارة أو دور معفى فقط
    if (!canEditResource('visit', (int)$visitId)) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية لإكمال هذه الزيارة']);
        exit;
    }
    
    $paidAmount = (float)($paymentData['paid_amount'] ?? 0);
    $paidCurrency = $paymentData['paid_currency'] ?? 'USD';
    $exchangeRate = (float)($paymentData['exchange_rate'] ?? 1);
    $equivalentUsd = (float)($paymentData['equivalent_usd'] ?? 0);
    $methodId = (int)($paymentData['payment_method_id'] ?? 0);
    $discPct = (float)($paymentData['discount_percentage'] ?? 0);
    $discFixed = (float)($paymentData['discount_fixed'] ?? 0);
    $discReason = $paymentData['discount_reason'] ?? '';
    $taxPct = (float)($paymentData['tax_percentage'] ?? 0);
    $notes = $paymentData['notes'] ?? '';
    $refAmt = (float)($paymentData['refund_amount'] ?? 0);
    $refCurrency = $paymentData['refund_currency'] ?? '';
    $refRate = (float)($paymentData['refund_rate'] ?? 1);
    $refUsd = (float)($paymentData['refund_usd'] ?? 0);
    $underAccount = !empty($paymentData['under_account']);
    $followUp = !empty($paymentData['follow_up']);
    $followDoctorId = (int)($paymentData['follow_doctor_id'] ?? 0);
    
    // تسجيل موعد المتابعة في قائمة الانتظار (قبل تسجيل الدفعة)
    if ($followUp) {
        registerVisitFollowUpWaiting($pdo, $visitId, $followDoctorId);
    }
    
    // توليد أرقام الفواتير والسندات قبل بدء المعاملة
    // (لأن generateInvoiceNumber يستخدم CREATE TABLE وهو DDL يغلق المعاملة)
    $preGenInvoiceNumber = generateInvoiceNumberForVisit();
    // LAZY: الأرقام تُولَّد داخل المعاملة (بعد معرفة subtotal/الفائض) لتجنب حجز أرقام غير مستخدمة
    $preGenReceiptNumber = null;
    $preGenRefReceiptNumber = null;
    $preGenAdvRcpReceiptNumber = null;
    $preGenAdvReceiptNumber = null;
    
    try {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        $pdo->beginTransaction();
        
        // 1. تحديث حالة الزيارة
        $stmt = $pdo->prepare("UPDATE patient_visits SET status = 'COMPLETED', checkout_time = NOW(), updated_at = CURRENT_TIMESTAMP WHERE id = ?");
        $stmt->execute([$visitId]);
        
        // 2. جلب بيانات الزيارة
        $stmt = $pdo->prepare("SELECT v.*, p.patient_number FROM patient_visits v JOIN patients p ON v.patient_id = p.id WHERE v.id = ?");
        $stmt->execute([$visitId]);
        $visit = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$visit) { $pdo->rollBack(); echo json_encode(['success'=>false,'message'=>'الزيارة غير موجودة']); return; }
        
        // 3. حساب إجمالي الخدمات
        $totalStmt = $pdo->prepare("SELECT COALESCE(SUM(final_price), 0) as total FROM visit_services WHERE visit_id = ?");
        $totalStmt->execute([$visitId]);
        $subtotal = (float)($totalStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);
        
        $invoiceId = null;
        $reusedInvoice = false;
        
        if ($subtotal > 0) {
            // 4. حسابات الخصم والضريبة والصافي
            $discountAmount = ($subtotal * $discPct / 100) + $discFixed;
            $taxableAmount = $subtotal - $discountAmount;
            $taxAmount = $taxableAmount * $taxPct / 100;
            $totalAmount = $taxableAmount + $taxAmount;
            $invoicePaid = min($equivalentUsd, $totalAmount);
            $remaining = max(0, $totalAmount - $invoicePaid);
            $invStatus = $remaining <= 0 ? 'PAID' : ($invoicePaid > 0 ? 'PARTIAL' : 'ISSUED');
            
            // 5. ضابط منع تكرار الفواتير: إعادة استخدام فاتورة نشطة للزيارة إن وُجدت
            $existingStmt = $pdo->prepare("SELECT * FROM invoices WHERE visit_id = ? AND deleted_at IS NULL AND status != 'CANCELLED' ORDER BY id DESC LIMIT 1 FOR UPDATE");
            $existingStmt->execute([$visitId]);
            $existingInvoice = $existingStmt->fetch(PDO::FETCH_ASSOC);
            $reusedInvoice = (bool)$existingInvoice;

            if ($reusedInvoice) {
                $existingPaid = (float)($existingInvoice['paid_amount'] ?? 0);
                if ($existingPaid >= (float)$existingInvoice['total_amount'] - 0.001 && $invoicePaid > 0) {
                    $pdo->rollBack();
                    header('Content-Type: application/json; charset=utf-8');
                    echo json_encode(['success' => false, 'message' => 'الفاتورة المرتبطة بالزيارة مدفوعة بالكامل بالفعل — لا يمكن إنشاء قبضة جديدة.']);
                    return;
                }
                $invoiceId = (int)$existingInvoice['id'];
                $invoiceNumber = $existingInvoice['invoice_number'];
                $paidTotal = min($totalAmount, $existingPaid + $invoicePaid);
                $remaining = max(0, $totalAmount - $paidTotal);
                $invStatus = $remaining <= 0 ? 'PAID' : ($paidTotal > 0 ? 'PARTIAL' : 'ISSUED');
                $reuseNote = sprintf('[%s] تحديث الفاتورة بدل إنشاء فاتورة مكررة للزيارة بواسطة: %s', date('Y-m-d H:i:s'), visitInvoiceEditorName($pdo, $_SESSION['user_id'] ?? 0));
                $stmt = $pdo->prepare("UPDATE invoices SET
                    subtotal=?, tax_amount=?, discount_amount=?, discount_percentage=?, discount_reason=?,
                    total_amount=?, paid_amount=?, remaining_amount=?, status=?,
                    notes=CONCAT(IFNULL(notes,''), '\\n\\n', ?), updated_at=NOW(), updated_by=? WHERE id=?");
                $stmt->execute([
                    $subtotal, $taxAmount, $discountAmount, $discPct, $discReason,
                    $totalAmount, $paidTotal, $remaining, $invStatus, $reuseNote,
                    $_SESSION['user_id'] ?? null, $invoiceId,
                ]);
                logAudit($pdo, 'UPDATE', 'invoices', $invoiceId, [
                    'invoice_number' => $invoiceNumber,
                    'total_amount' => (float)$existingInvoice['total_amount'],
                    'paid_amount' => $existingPaid,
                    'status' => $existingInvoice['status'],
                ], [
                    'invoice_number' => $invoiceNumber,
                    'total_amount' => $totalAmount,
                    'paid_amount' => $paidTotal,
                    'status' => $invStatus,
                    'note' => $reuseNote,
                    'duplicate_prevented' => true,
                ]);
            } else {
                // لا توجد فاتورة نشطة — إنشاء واحدة فقط
                if (empty($invoiceNumber)) $invoiceNumber = $preGenInvoiceNumber;
                $stmt = $pdo->prepare("
                    INSERT INTO invoices (
                        invoice_number, patient_id, visit_id, invoice_date, due_date,
                        subtotal, tax_amount, discount_amount, discount_percentage, discount_reason,
                        total_amount, paid_amount, remaining_amount,
                        status, direction, notes, created_by, created_at
                    ) VALUES (?, ?, ?, CURDATE(), DATE_ADD(CURDATE(), INTERVAL 30 DAY), ?, ?, ?, ?, ?, ?, ?, ?, ?, 'INCOMING', ?, ?, NOW())
                ");
                $stmt->execute([
                    $invoiceNumber, $visit['patient_id'], $visitId,
                    $subtotal, $taxAmount, $discountAmount, $discPct, $discReason,
                    $totalAmount, $invoicePaid, $remaining, $invStatus,
                    $notes, $_SESSION['user_id']
                ]);
                $invoiceId = $pdo->lastInsertId();
                logAudit($pdo, 'INSERT', 'invoices', $invoiceId, null, [
                    'invoice_number' => $invoiceNumber,
                    'visit_id' => $visitId,
                    'total_amount' => $totalAmount,
                ]);
            }

            // 6. إدراج بنود الفاتورة (إعادة بناء بنود الخدمة فقط مع الحفاظ على بنود المواد)
            $services = getVisitServicesWithTeeth($visitId);
            $pdo->prepare("DELETE ii FROM invoice_items ii LEFT JOIN material_sales ms ON ms.invoice_item_id = ii.id WHERE ii.invoice_id = ? AND ms.id IS NULL")->execute([$invoiceId]);
            $itemStmt = $pdo->prepare("INSERT INTO invoice_items (invoice_id, service_id, item_description, item_description_ar, quantity, unit_price, total_price, currency, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, 'USD', ?, NOW())");
            foreach ($services as $service) {
                $teethText = !empty($service['js_tooth']) ? ' (الأسنان: ' . str_replace(';', ',', rtrim($service['js_tooth'], '; ')) . ')' : '';
                $itemStmt->execute([$invoiceId, $service['service_id_original'] ?? $service['service_id'], $service['service_name'] ?? '', ($service['service_name_ar'] ?? '') . $teethText, $service['quantity'], $service['unit_price'], $service['total_price'], $_SESSION['user_id']]);
            }
            
            // 6.1 استهلاك مواد الخدمة (تُربط بالفاتورة وتُخصم من المستودع) — مرة واحدة فقط
            $matChk = $pdo->prepare("SELECT COUNT(*) FROM material_sales WHERE invoice_id = ?");
            $matChk->execute([$invoiceId]);
            if ((int)$matChk->fetchColumn() === 0 && function_exists('consumeServiceMaterialsForInvoice')) {
                $materialsTotal = consumeServiceMaterialsForInvoice($pdo, $invoiceId, $visitId, $_SESSION['user_id']);
                if ($materialsTotal > 0) {
                    $subtotal += $materialsTotal;
                    $discountAmount = ($subtotal * $discPct / 100) + $discFixed;
                    $taxableAmount = $subtotal - $discountAmount;
                    $taxAmount = $taxableAmount * $taxPct / 100;
                    $totalAmount = $taxableAmount + $taxAmount;
                    $invoicePaid = min($equivalentUsd, $totalAmount);
                    $remaining = max(0, $totalAmount - $invoicePaid);
                    $invStatus = $remaining <= 0 ? 'PAID' : ($invoicePaid > 0 ? 'PARTIAL' : 'ISSUED');
                    $stmt = $pdo->prepare("UPDATE invoices SET subtotal=?, tax_amount=?, discount_amount=?, total_amount=?, paid_amount=?, remaining_amount=?, status=? WHERE id=?");
                    $stmt->execute([$subtotal, $taxAmount, $discountAmount, $totalAmount, $invoicePaid, $remaining, $invStatus, $invoiceId]);
                    clampInvoiceAmounts($pdo, $invoiceId);
                }
            }
            
            // 7. سند قبض (بالمبلغ المخصص للفاتورة فقط)
            $visitBatchId = generateBatchId();
            if ($paidAmount > 0) {
                if (!$methodId) { $m = $pdo->query("SELECT id FROM payment_methods WHERE is_active = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC); $methodId = $m['id'] ?? 1; }
                $receiptNumber = generateInvoiceNumber($pdo, 'receipts', 'RCP');
                // المبلغ المدفوع للفاتورة = المبلغ الأصلي ولكن المكافئ بالدولار لا يتجاوز الصافي
                $receiptUsd = min($equivalentUsd, $totalAmount);
                $stmt = $pdo->prepare("INSERT INTO receivables (receipt_number, batch_id, invoice_id, patient_id, doctor_id, amount_paid, paid_currency, amount_in_usd, exchange_rate, payment_date, method_id, notes, status, transaction_type, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), ?, ?, 'COMPLETED', 'PAYMENT', ?, NOW())");
                $stmt->execute([$receiptNumber, $visitBatchId, $invoiceId, $visit['patient_id'], $visit['doctor_id'] ?? null, $paidAmount, $paidCurrency, $receiptUsd, $exchangeRate, $methodId, 'دفعة عند إكمال الزيارة', $_SESSION['user_id']]);
                
                // 8. التعامل مع الفائض: إما مرتجع (EXCHANGE_OUT) أو دفعة تحت الحساب (ADVANCE)
                if ($equivalentUsd > $totalAmount && $totalAmount > 0) {
                    $surplusUsd = $equivalentUsd - $totalAmount;
                    if ($underAccount) {
                        // تحويل الفائض إلى رصيد دائن (دفعة تحت الحساب): سند قبض (RCP) + رقم دفعة (ADV)
                        $advRcpNumber = generateInvoiceNumber($pdo, 'receipts', 'RCP');
                        $advReceiptNumber = generateInvoiceNumber($pdo, 'receipts', 'ADV');
                        $surplusPaid = $surplusUsd / ($exchangeRate > 0 ? $exchangeRate : 1);
                        $stmt = $pdo->prepare("INSERT INTO receivables (receipt_number, batch_id, advance_number, patient_id, amount_paid, paid_currency, amount_in_usd, exchange_rate, payment_date, method_id, notes, status, transaction_type, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), ?, ?, 'COMPLETED', 'ADVANCE', ?, NOW())");
                        $stmt->execute([$advRcpNumber, $visitBatchId, $advReceiptNumber, $visit['patient_id'], $surplusPaid, $paidCurrency, $surplusUsd, $exchangeRate, $methodId, "دفعة تحت الحساب من فائض الفاتورة {$invoiceNumber} / سند {$advRcpNumber} / رقم دفعة {$advReceiptNumber}", $_SESSION['user_id']]);
                        $advReceiptId = $pdo->lastInsertId();
                        $stmt = $pdo->prepare("INSERT INTO patient_credits (patient_id, credit_usd, original_currency, original_amount, original_rate, source_receipt_id, source_invoice_id, status, remaining_usd, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, 'ACTIVE', ?, ?, NOW())");
                        $stmt->execute([$visit['patient_id'], $surplusUsd, $paidCurrency, $surplusPaid, $exchangeRate, $advReceiptId, $invoiceId, $surplusUsd, $_SESSION['user_id']]);
                    } else {
                        // مرتجع بعملة (قد تختلف عن عملة الدفع)
                        $refReceiptNumber = generateInvoiceNumber($pdo, 'receipts', 'EXC');
                        $stmt = $pdo->prepare("INSERT INTO receivables (receipt_number, batch_id, invoice_id, patient_id, amount_paid, paid_currency, amount_in_usd, exchange_rate, payment_date, method_id, notes, status, transaction_type, target_currency, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), ?, ?, 'COMPLETED', 'EXCHANGE_OUT', ?, ?, NOW())");
                        $stmt->execute([$refReceiptNumber, $visitBatchId, $invoiceId, $visit['patient_id'], $refAmt, $refCurrency ?: $paidCurrency, $surplusUsd, $refRate ?: $exchangeRate, $methodId, "صرف من فائض الفاتورة {$invoiceNumber} / سند صرف {$refReceiptNumber}", $refCurrency ?: $paidCurrency, $_SESSION['user_id']]);
                    }
                }
            }
            
            // 9. عمولة الطبيب
            createDoctorRevenue($pdo, $invoiceId, $visitId);
            
            // إزالة أي تذكير سابق (تم إنشاء فاتورة)
            clearVisitReminder($pdo, $visitId);
        } else {
            // القيمة 0 - لا نبني فاتورة، نرسل إشعار ونسجل تذكيراً
            // الزيارات المجانية لا تحتاج إشعار للمحاسبين
        }
        
        if ($pdo->inTransaction()) { $pdo->commit(); }
        
        // لا استقطاع تلقائي لرصيد تحت الحساب — المحاسب وحده يطلبه من صفحة الفاتورة

        // إشعار الطبيب بإكمال الزيارة
        try {
            notifyDoctorVisit($pdo, $visit['doctor_id'], 'complete', $visit, (int)$_SESSION['user_id']);
        } catch (Exception $Exception) {
            error_log("notifyDoctorVisit failed (visit $visitId): " . $Exception->getMessage());
        }
        
        $msg = $subtotal > 0
            ? ($reusedInvoice ? 'تم إكمال الزيارة وتحديث الفاتورة المرتبطة ' : 'تم إكمال الزيارة وإنشاء فاتورة ') . ($invoiceNumber ?? '')
            : 'تم إكمال الزيارة (بدون فاتورة - قيمة الخدمات 0)';
        if ($paidAmount > 0) $msg .= ' مع تسجيل دفعة ' . number_format($paidAmount, 2) . ' ' . $paidCurrency;
        if ($underAccount && $equivalentUsd > $totalAmount && $totalAmount > 0) $msg .= ' ودفعة تحت الحساب ' . number_format($equivalentUsd - $totalAmount, 2) . ' USD';
        elseif ($refAmt > 0) $msg .= ' وسند تصريف ' . number_format($refAmt, 2) . ' ' . $refCurrency;
        echo json_encode(['success' => true, 'message' => $msg, 'invoice_id' => $invoiceId]);
        
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("Error completing visit with payment (visitId=$visitId): " . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'خطأ: ' . $e->getMessage()]);
    }
}

/**
 * معالجة إكمال الزيارة كزيارة مجانية (بدون إنشاء فاتورة)
 */
function handleCompleteVisitFree($visitId) {
    global $pdo, $permissionsManager, $userPermissions;
    
    if (!$permissionsManager->canEdit('visits', $userPermissions, $_SESSION['user_id'])) {
        showMessage('error', 'ليس لديك صلاحية لإكمال الزيارات');
        return false;
    }
    
    // الصلاحيات المتقدمة: مالك الزيارة أو دور معفى فقط
    if (!canEditResource('visit', (int)$visitId)) {
        showMessage('error', 'لا تملك صلاحية إكمال هذه الزيارة — تخصّ لطبيبها أو منشئها');
        return false;
    }
    
    // === تسجيل موعد متابعة اختياري (قبل إكمال الزيارة المجانية) إن طُلب ===
    if (!empty($_GET['follow_up'])) {
        registerVisitFollowUpWaiting($pdo, (int)$visitId, (int)($_GET['follow_doctor_id'] ?? 0));
    }
    
    try {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        $pdo->beginTransaction();
        
        $stmt = $pdo->prepare("UPDATE patient_visits SET status = 'COMPLETED', checkout_time = NOW(), updated_at = CURRENT_TIMESTAMP WHERE id = ?");
        $result = $stmt->execute([$visitId]);
        
        if ($result) {
            // إلغاء ناعم لأي فاتورة مرتبطة بالزيارة (يحفظ سجلات الدفع والعمولة - لا حذف فعلي يضيع المدفوع)
            cancelVisitInvoice($pdo, $visitId);
            // إزالة أي تذكير (تم تحويل الزيارة لمجانية)
            clearVisitReminder($pdo, $visitId);
            
            if ($pdo->inTransaction()) { $pdo->commit(); }

            // إشعار الطبيب (خارج المعاملة: لا يبطل إكمال الزيارة عند فشله)
            try {
                $visitStmt = $pdo->prepare("SELECT * FROM patient_visits WHERE id = ?");
                $visitStmt->execute([$visitId]);
                $visit = $visitStmt->fetch();
                if ($visit) {
                    notifyDoctorVisit($pdo, $visit['doctor_id'], 'complete', $visit, (int)$_SESSION['user_id']);
                }
            } catch (Exception $e) {
                error_log("notifyDoctorVisit failed (free visit $visitId): " . $e->getMessage());
            }

            showMessage('success', 'تم إكمال الزيارة كزيارة مجانية بدون إنشاء فاتورة');
            return true;
        } else {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            showMessage('error', 'فشل في إكمال الزيارة');
            return false;
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log("Error completing free visit: " . $e->getMessage() . "\n" . $e->getTraceAsString());
        showMessage('error', 'حدث خطأ أثناء إكمال الزيارة المجانية: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES));
        return false;
    }
}

/**
 * معالجة إلغاء الزيارة
 */
function handleCancelVisit($visitId) {
    global $pdo, $permissionsManager, $userPermissions;
    
    if (!$permissionsManager->canEdit('visits', $userPermissions, $_SESSION['user_id'])) {
        showMessage('error', 'ليس لديك صلاحية لإلغاء الزيارات');
        return false;
    }
    
    // الصلاحيات المتقدمة: مالك الزيارة أو دور معفى فقط
    if (!canCancelResource('visit', (int)$visitId)) {
        showMessage('error', 'لا تملك صلاحية إلغاء هذه الزيارة — تخصّ لطبيبها أو منشئها');
        return false;
    }
    
    try {
        // جلب بيانات الزيارة قبل الإلغاء
        $stmt = $pdo->prepare("SELECT * FROM patient_visits WHERE id = ?");
        $stmt->execute([$visitId]);
        $visitData = $stmt->fetch(PDO::FETCH_ASSOC);
        
        $stmt = $pdo->prepare("UPDATE patient_visits SET status = 'CANCELLED', updated_at = CURRENT_TIMESTAMP WHERE id = ?");
        $result = $stmt->execute([$visitId]);
        
        if ($result) {
            if ($visitData) {
                notifyDoctorVisit($pdo, $visitData['doctor_id'], 'cancel', $visitData, (int)$_SESSION['user_id']);
                
                // إلغاء الفاتورة المرتبطة وإرسال إشعار للطبيب
                $stmt = $pdo->prepare("SELECT id FROM invoices WHERE visit_id = ? AND deleted_at IS NULL LIMIT 1");
                $stmt->execute([$visitId]);
                $inv = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($inv) {
                    $cancelMsg = 'إلغاء تلقائي بسبب إلغاء الزيارة';
                    $stmt = $pdo->prepare("UPDATE invoices SET status = 'CANCELLED', notes = CONCAT(IFNULL(notes, ''), '\n\n[تم الإلغاء في ', NOW(), '] سبب الإلغاء: ', ?), updated_at = NOW(), updated_by = ? WHERE id = ?");
                    $stmt->execute([$cancelMsg, $_SESSION['user_id'], $inv['id']]);

                    // إرجاع المواد المستهلكة إلى المستودع عند إلغاء الفاتورة
                    if (function_exists('returnInvoiceMaterialsToStock')) {
                        returnInvoiceMaterialsToStock($pdo, $inv['id'], $_SESSION['user_id']);
                    }

                    // جلب اسم المستخدم
                    // جلب اسم المستخدم (الاسم الثلاثي)
                    $userStmt = $pdo->prepare("SELECT COALESCE(CONCAT_WS(' ', e.first_name, NULLIF(e.father_name,''), e.last_name), u.full_name, u.username) as display_name FROM users u LEFT JOIN employees e ON u.employee_id = e.id WHERE u.id = ?");
                    $userStmt->execute([$_SESSION['user_id']]);
                    $u = $userStmt->fetch(PDO::FETCH_ASSOC);
                    
                    notifyDoctorInvoiceCancelled($pdo, $inv['id'], $cancelMsg, $u['display_name'] ?? 'نظام');
                }
            }
            showMessage('success', 'تم إلغاء الزيارة بنجاح');
            return true;
        } else {
            showMessage('error', 'فشل في إلغاء الزيارة');
            return false;
        }
    } catch (Exception $e) {
        error_log("Error canceling visit: " . $e->getMessage());
        showMessage('error', 'حدث خطأ أثناء إلغاء الزيارة');
        return false;
    }
}

/**
 * معالجة إضافة خدمة للزيارة مع الأسنان (AJAX)
 */
function handleAddServiceToVisitWithTeeth($data) {
    global $pdo, $_SESSION;
    
    if (empty($data['visit_id']) || empty($data['service_id'])) {
        echo json_encode(['success' => false, 'message' => 'بيانات غير مكتملة']);
        return;
    }
    
    $quantity = isset($data['quantity']) ? (int)$data['quantity'] : 1;
    $js_tooth = isset($data['js_tooth']) ? trim($data['js_tooth']) : '';
    
    $result = addServiceToVisitVisits($data['visit_id'], $data['service_id'], $quantity, $js_tooth);
    
    header('Content-Type: application/json');
    
    if ($result) {
        $services = getVisitServicesWithTeeth($data['visit_id']);
        $total = getVisitTotal($pdo, $data['visit_id']);
        
        echo json_encode([
            'success' => true,
            'message' => 'تم إضافة الخدمة بنجاح',
            'services' => $services,
            'total' => $total
        ]);
    } else {
        echo json_encode(['success' => false, 'message' => 'فشل في إضافة الخدمة']);
    }
    exit;
}

/**
 * معالجة إزالة خدمة من الزيارة (AJAX)
 */
function handleRemoveServiceFromVisit($data) {
    global $pdo, $_SESSION;
    
    if (!canDelete('visits')) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية لحذف الخدمات']);
        return;
    }
    
    if (empty($data['visit_id']) || empty($data['service_id'])) {
        echo json_encode(['success' => false, 'message' => 'بيانات غير مكتملة']);
        return;
    }
    
    try {
        $stmt = $pdo->prepare("DELETE FROM visit_services WHERE id = ? AND visit_id = ?");
        $result = $stmt->execute([$data['service_id'], $data['visit_id']]);
        
        header('Content-Type: application/json');
        
        if ($result) {
            $services = getVisitServicesWithTeeth($data['visit_id']);
            $total = getVisitTotal($pdo, $data['visit_id']);
            
            echo json_encode([
                'success' => true,
                'message' => 'تم إزالة الخدمة بنجاح',
                'services' => $services,
                'total' => $total
            ]);
        } else {
            echo json_encode(['success' => false, 'message' => 'فشل في إزالة الخدمة']);
        }
    } catch (Exception $e) {
        error_log("Error removing service: " . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'حدث خطأ أثناء إزالة الخدمة']);
    }
    exit;
}

/**
 * معالجة تحديث كمية الخدمة (AJAX)
 */
function handleUpdateServiceQuantity($data) {
    global $pdo, $_SESSION;
    
    if (empty($data['visit_id']) || empty($data['service_id']) || !isset($data['quantity'])) {
        echo json_encode(['success' => false, 'message' => 'بيانات غير مكتملة']);
        return;
    }
    
    $quantity = max(1, (int)$data['quantity']);
    
    try {
        $stmt = $pdo->prepare("
            UPDATE visit_services 
            SET quantity = ?, 
                total_price = unit_price * ?,
                final_price = unit_price * ? - discount_amount,
                updated_at = NOW()
            WHERE id = ? AND visit_id = ?
        ");
        $result = $stmt->execute([$quantity, $quantity, $quantity, $data['service_id'], $data['visit_id']]);
        
        header('Content-Type: application/json');
        
        if ($result) {
            $services = getVisitServicesWithTeeth($data['visit_id']);
            $total = getVisitTotal($pdo, $data['visit_id']);
            
            echo json_encode([
                'success' => true,
                'message' => 'تم تحديث الكمية بنجاح',
                'services' => $services,
                'total' => $total
            ]);
        } else {
            echo json_encode(['success' => false, 'message' => 'فشل في تحديث الكمية']);
        }
    } catch (Exception $e) {
        error_log("Error updating quantity: " . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'حدث خطأ أثناء تحديث الكمية']);
    }
    exit;
}

/**
 * معالجة البحث عن المرضى (AutoComplete)
 */
function handleSearchPatientsForVisit() {
    global $pdo;
    
    if (!isset($_GET['term']) || strlen(trim($_GET['term'])) < 2) {
        echo json_encode([]);
        return;
    }
    
    $term = trim($_GET['term']);
    $nameSearch = buildWordSearchConditions($term, ['first_name', 'father_name', 'last_name']);
    
    try {
        $sql = "SELECT id, first_name, father_name, last_name, patient_number 
                FROM patients 
                WHERE status = 'ACTIVE' 
                AND ({$nameSearch['conditions']} OR patient_number LIKE :search)
                ORDER BY first_name, last_name
                LIMIT 20";
        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(':search', '%' . $term . '%', PDO::PARAM_STR);
        foreach ($nameSearch['params'] as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->execute();
        $patients = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $results = [];
        foreach ($patients as $patient) {
            $fullName = trim($patient['first_name'] . ' ' . ($patient['father_name'] ?? '') . ' ' . $patient['last_name']);
            $results[] = [
                'id' => $patient['id'],
                'label' => $fullName . ' - ' . $patient['patient_number'],
                'value' => $fullName,
                'first_name' => $patient['first_name'],
                'father_name' => $patient['father_name'],
                'last_name' => $patient['last_name'],
                'patient_number' => $patient['patient_number']
            ];
        }
        
        echo json_encode($results);
    } catch (Exception $e) {
        error_log("Error searching patients: " . $e->getMessage());
        echo json_encode(['error' => 'حدث خطأ أثناء البحث']);
    }
    exit;
}

function handlePatientBalanceForVisit() {
    global $pdo;

    header('Content-Type: application/json; charset=utf-8');
    $patientId = (int)($_GET['patient_id'] ?? 0);
    if ($patientId <= 0) {
        echo json_encode(['error' => 'معرف مريض غير صالح']);
        exit;
    }

    try {
        $stmt = $pdo->prepare("
            SELECT COALESCE(SUM(remaining_amount), 0) AS remaining_invoices
            FROM invoices
            WHERE patient_id = ? AND deleted_at IS NULL AND status NOT IN ('CANCELLED')
        ");
        $stmt->execute([$patientId]);
        $remainingInvoices = (float)$stmt->fetchColumn();

        $stmt2 = $pdo->prepare("
            SELECT COALESCE(SUM(remaining_usd), 0) AS advance_credit
            FROM patient_credits
            WHERE patient_id = ? AND deleted_at IS NULL AND status <> 'CANCELLED'
        ");
        $stmt2->execute([$patientId]);
        $advanceCredit = (float)$stmt2->fetchColumn();

        $netDue = round($remainingInvoices - $advanceCredit, 2);
        $curr = 'USD';
        $fmt = function ($v) use ($curr) {
            return function_exists('formatCurrency') ? formatCurrency($v, $curr) : (number_format($v, 2) . ' $');
        };

        echo json_encode([
            'remaining_invoices' => round($remainingInvoices, 2),
            'advance_credit'     => round($advanceCredit, 2),
            'net_due'            => $netDue,
            'currency'           => $curr,
            'remaining_invoices_fmt' => $fmt($remainingInvoices),
            'advance_credit_fmt'     => $fmt($advanceCredit),
            'net_due_fmt'            => $fmt(abs($netDue)),
        ]);
    } catch (Exception $e) {
        error_log("Error fetching patient balance: " . $e->getMessage());
        echo json_encode(['error' => 'حدث خطأ أثناء جلب الرصيد']);
    }
    exit;
}

// معالجة النماذج
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = cleanInput($_POST);
    
    switch ($action) {
        case 'add':
            handleAddVisit($data);
            break;
        case 'edit':
            // التحقق: الزيارات المكتملة لا تُعدل إلا من SUPER_ADMIN
            if ($visitId) {
                $editCheckStmt = $pdo->prepare("SELECT status FROM patient_visits WHERE id = ?");
                $editCheckStmt->execute([$visitId]);
                $editCheckVisit = $editCheckStmt->fetch(PDO::FETCH_ASSOC);
                if ($editCheckVisit && $editCheckVisit['status'] === 'COMPLETED' && !$is_super_admin) {
                    $_SESSION['message'] = ['type' => 'error', 'text' => 'لا يمكن تعديل زيارة مكتملة إلا من قبل مشرف النظام.'];
                    header('Location: visits.php?action=view&id=' . $visitId);
                    exit;
                }
            }
            handleEditVisit($data, $visitId);
            break;
        case 'add_service':
            requireVisitOwnershipAjax($data['visit_id'] ?? 0);
            handleAddServiceToVisitWithTeeth($data);
            break;
        case 'remove_service':
            if (!canDelete('visits')) {
                header('Content-Type: application/json');
                echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية لحذف الخدمات']);
                exit;
            }
            requireVisitOwnershipAjax($data['visit_id'] ?? 0);
            handleRemoveServiceFromVisit($data);
            break;
        case 'update_service_quantity':
            requireVisitOwnershipAjax($data['visit_id'] ?? 0);
            handleUpdateServiceQuantity($data);
            break;
        case 'update_service_full':
            requireVisitOwnershipAjax($data['visit_id'] ?? 0);
            handleUpdateServiceFull($data);
            break;
        case 'update_service_teeth':
            requireVisitOwnershipAjax($data['visit_id'] ?? 0);
            handleUpdateServiceTeeth($data);
            break;
        case 'complete_ajax':
            header('Content-Type: application/json; charset=utf-8');
            if (!isset($permissionsManager) || !$permissionsManager->canEdit('visits', $_SESSION['user_permissions'] ?? [], $_SESSION['user_id'])) {
                echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية']);
                exit;
            }
            $completeId = (int)($data['id'] ?? $_POST['id'] ?? 0);
            $completePaid = (float)($data['paid_amount'] ?? $_POST['paid_amount'] ?? 0);
            $completeCurrency = $data['paid_currency'] ?? $_POST['paid_currency'] ?? 'USD';
            $completeRate = (float)($data['exchange_rate'] ?? $_POST['exchange_rate'] ?? 1);
            $completeEquiv = (float)($data['equivalent_usd'] ?? $_POST['equivalent_usd'] ?? 0);
            $completeMethod = (int)($data['payment_method_id'] ?? $_POST['payment_method_id'] ?? 0);
            $completeDiscPct = (float)($data['discount_percentage'] ?? $_POST['discount_percentage'] ?? 0);
            $completeDiscFixed = (float)($data['discount_fixed'] ?? $_POST['discount_fixed'] ?? 0);
            $completeDiscReason = $data['discount_reason'] ?? $_POST['discount_reason'] ?? '';
            $completeTaxPct = (float)($data['tax_percentage'] ?? $_POST['tax_percentage'] ?? 0);
            $completeNotes = $data['notes'] ?? $_POST['notes'] ?? '';
            $completeRefAmt = (float)($data['refund_amount'] ?? $_POST['refund_amount'] ?? 0);
            $completeRefCurrency = $data['refund_currency'] ?? $_POST['refund_currency'] ?? '';
            $completeRefRate = (float)($data['refund_rate'] ?? $_POST['refund_rate'] ?? 1);
            $completeUnderAccount = !empty($data['under_account'] ?? $_POST['under_account'] ?? 0);
            $completeFollowUp = !empty($data['follow_up'] ?? $_POST['follow_up'] ?? 0);
            $completeFollowDoctorId = (int)($data['follow_doctor_id'] ?? $_POST['follow_doctor_id'] ?? 0);
            
            $paymentData = [
                'paid_amount' => $completePaid,
                'paid_currency' => $completeCurrency,
                'exchange_rate' => $completeRate,
                'equivalent_usd' => $completeEquiv,
                'payment_method_id' => $completeMethod,
                'discount_percentage' => $completeDiscPct,
                'discount_fixed' => $completeDiscFixed,
                'discount_reason' => $completeDiscReason,
                'tax_percentage' => $completeTaxPct,
                'notes' => $completeNotes,
                'refund_amount' => $completeRefAmt,
                'refund_currency' => $completeRefCurrency,
                'refund_rate' => $completeRefRate,
                'under_account' => $completeUnderAccount,
                'follow_up' => $completeFollowUp ? 1 : 0,
                'follow_doctor_id' => $completeFollowDoctorId,
            ];
            handleCompleteVisitWithPayment($completeId, $paymentData);
            exit;
    }
}

// معالجة طلبات GET
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['action'])) {
    if ($_GET['action'] === 'cancel' && isset($_GET['id'])) {
        handleCancelVisit($_GET['id']);
        header('Location: visits.php');
        exit;
    } elseif ($_GET['action'] === 'complete' && isset($_GET['id'])) {
        handleCompleteVisit($_GET['id']);
        header('Location: visits.php');
        exit;
    } elseif ($_GET['action'] === 'complete_free' && isset($_GET['id'])) {
        handleCompleteVisitFree($_GET['id']);
        header('Location: visits.php');
        exit;
    } elseif ($_GET['action'] === 'add_waiting_list' && isset($_GET['id'])) {
        header('Content-Type: application/json; charset=utf-8');
        $ok = registerVisitFollowUpWaiting($pdo, (int)$_GET['id'], (int)($_GET['doctor_id'] ?? 0));
        echo json_encode($ok
            ? ['success' => true, 'message' => 'تم تسجيل المريض في قائمة انتظار مواعيد المتابعة']
            : ['success' => false, 'message' => 'تعذر تسجيل المريض في قائمة الانتظار']);
        exit;
    } elseif ($_GET['action'] === 'search_patients') {
        handleSearchPatientsForVisit();
    } elseif ($_GET['action'] === 'patient_balance') {
        handlePatientBalanceForVisit();
    }
}




?>

<?php include '../../includes/header.php'; ?>

<style>
    .tooth-chart-container { background:linear-gradient(135deg,var(--light) 0%,var(--border-color) 100%); border-radius:16px; padding:20px; }
    .tooth-chart { display:flex; flex-direction:column; gap:25px; }
    .arch { background:var(--card-bg); border-radius:12px; padding:15px; box-shadow:var(--shadow-sm); }
    .arch-title { text-align:center; font-weight:bold; margin-bottom:15px; color:var(--dark); }
    .teeth-row { display:flex; justify-content:center; flex-wrap:wrap; gap:6px; }
    .tooth { width:55px; height:55px; border-radius:8px; display:flex; flex-direction:column; align-items:center; justify-content:center; cursor:pointer; transition:all .2s ease; border:2px solid var(--border-color); }
    .tooth:hover { transform:scale(1.05); box-shadow:0 4px 12px rgba(0,0,0,0.15); }
    .tooth.selected { background:var(--success); border-color:color-mix(in srgb,var(--success) 70%,#000); color:white; }
    .tooth:not(.selected) { background:var(--danger); border-color:color-mix(in srgb,var(--danger) 70%,#000); color:white; }
    .tooth-code { font-size:16px; font-weight:bold; }
    .tooth-name { font-size:8px; text-align:center; margin-top:3px; }
    .tooth-type-toggle { display:flex; justify-content:center; gap:15px; margin-bottom:15px; flex-wrap:wrap; }
    .tooth-type-btn { padding:5px 15px; border-radius:20px; border:1px solid var(--border-color); background:var(--card-bg); cursor:pointer; transition:all .2s; font-size:14px; }
    .tooth-type-btn.active { background:var(--info); color:white; border-color:var(--info); }
    @media (max-width: 768px) {
        .tooth { width:38px; height:38px; border-radius:6px; }
        .tooth-code { font-size:12px; }
        .tooth-name { font-size:6px; margin-top:1px; }
        .teeth-row { gap:3px; }
        .arch { padding:8px; }
        .tooth-chart { gap:15px; }
        .tooth-type-btn { padding:4px 10px; font-size:12px; }
    }
    @media (max-width: 480px) {
        .tooth { width:32px; height:32px; border-radius:5px; }
        .tooth-code { font-size:10px; }
        .tooth-name { font-size:5px; }
        .teeth-row { gap:2px; }
        .arch { padding:5px; border-radius:8px; }
        .arch-title { font-size:13px; margin-bottom:8px; }
        .tooth-type-toggle { gap:8px; }
        .legend { font-size:12px; gap:10px; }
    }
    .legend { display:flex; justify-content:center; gap:20px; margin-top:15px; padding:10px; background:var(--card-bg); border-radius:8px; }
    .legend-color { width:20px; height:20px; border-radius:4px; }
    .legend-color.selected { background:var(--success); }
    .legend-color.unselected { background:var(--danger); }
    .selected-patient-info { background:rgba(var(--success-rgb),0.15); border:1px solid rgba(var(--success-rgb),0.3); border-radius:5px; padding:10px; margin-top:10px; }
    .status-badge { padding:5px 10px; border-radius:20px; font-size:.8rem; }
    .services-table th, .services-table td { vertical-align:middle; }
    .visit-total { font-size:1.2rem; font-weight:bold; color:var(--primary); }
    .tooth-badge { margin:2px; font-size:11px; padding:4px 8px; cursor:pointer; transition:all .2s; }
    .tooth-badge:hover { transform:scale(1.05); opacity:.8; }
    .ui-autocomplete { max-height:200px; overflow-y:auto; z-index:1050; }
    @media print { .no-print,.filter-card,.pagination-wrapper,.card-actions-enhanced { display:none!important; } }
</style>


<!-- Loading Overlay -->
<div id="loadingOverlay" class="loading-overlay">
    <div class="loading-spinner"></div>
</div>

<!-- Toast Notification -->
<div id="toastNotification" class="toast-notification">
    <span id="toastIcon"></span>
    <span id="toastMessage"></span>
    <span style="cursor:pointer; margin-right: auto;" onclick="hideToast()">✕</span>
</div>

<div class="container-fluid py-3 px-3 px-md-4">
    <!-- Gradient Header -->
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="fas fa-calendar-check me-2"></i> إدارة الزيارات</h2>
                <p class="mb-0 small"><i class="fas fa-calendar-alt me-1"></i> عرض وإدارة زيارات المرضى</p>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <?php if (hasPermission('visits', 'allow_add')): ?>
                <a href="visits.php?action=add" class="btn btn-light">
                    <i class="fas fa-plus"></i> زيارة جديدة
                </a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if ($action === 'list'): ?>
    <?php
    try {
        $df = $_GET['date_from'] ?? '';
        $dt = $_GET['date_to'] ?? '';
        $tr = $_GET['time_range'] ?? 'today';

        $statsWhere = '';
        $statsParams = [];
        if (!empty($df) && !empty($dt)) {
            $statsWhere = "v.visit_date BETWEEN ? AND ?";
            $statsParams = [$df, $dt];
        } elseif (!empty($df)) {
            $statsWhere = "v.visit_date >= ?";
            $statsParams = [$df];
        } elseif (!empty($dt)) {
            $statsWhere = "v.visit_date <= ?";
            $statsParams = [$dt];
        } else {
            switch ($tr) {
                case 'today': $statsWhere = "v.visit_date = CURDATE()"; break;
                case 'yesterday': $statsWhere = "v.visit_date = DATE_SUB(CURDATE(), INTERVAL 1 DAY)"; break;
                case 'tomorrow': $statsWhere = "v.visit_date = DATE_ADD(CURDATE(), INTERVAL 1 DAY)"; break;
                case 'this_week':
                    $week = getWeekRange(0);
                    $statsWhere = "v.visit_date BETWEEN ? AND ?";
                    $statsParams = [$week['from'], $week['to']];
                    break;
                case 'last_week':
                    $week = getWeekRange(-1);
                    $statsWhere = "v.visit_date BETWEEN ? AND ?";
                    $statsParams = [$week['from'], $week['to']];
                    break;
                case 'next_week':
                    $week = getWeekRange(1);
                    $statsWhere = "v.visit_date BETWEEN ? AND ?";
                    $statsParams = [$week['from'], $week['to']];
                    break;
                case 'this_month': $statsWhere = "MONTH(v.visit_date) = MONTH(CURDATE()) AND YEAR(v.visit_date) = YEAR(CURDATE())"; break;
                case 'last_month': $statsWhere = "MONTH(v.visit_date) = MONTH(DATE_SUB(CURDATE(), INTERVAL 1 MONTH)) AND YEAR(v.visit_date) = YEAR(DATE_SUB(CURDATE(), INTERVAL 1 MONTH))"; break;
                case 'all': $statsWhere = "1=1"; break;
                default: $statsWhere = "v.visit_date = CURDATE()"; break;
            }
        }
        if (!canViewAllVisitsData($_SESSION['user_id'], $permissionsManager)) {
            $uStmt = $pdo->prepare("SELECT e.id FROM users u LEFT JOIN employees e ON u.employee_id = e.id WHERE u.id = ?");
            $uStmt->execute([$_SESSION['user_id']]);
            $emp = $uStmt->fetch(PDO::FETCH_ASSOC);
            if (!empty($emp['id'])) {
                $statsWhere .= " AND v.doctor_id = ?";
                $statsParams[] = (int)$emp['id'];
            } else {
                $statsWhere .= " AND v.created_by = ?";
                $statsParams[] = (int)$_SESSION['user_id'];
            }
        }
        $statsSql = "SELECT COUNT(*) as total,
                            SUM(CASE WHEN v.status = 'CHECKED_IN' THEN 1 ELSE 0 END) as checked_in,
                            SUM(CASE WHEN v.status = 'IN_PROGRESS' THEN 1 ELSE 0 END) as in_progress,
                            SUM(CASE WHEN v.status = 'COMPLETED' THEN 1 ELSE 0 END) as completed
                     FROM patient_visits v WHERE {$statsWhere}";
        $sStmt = $pdo->prepare($statsSql);
        $sStmt->execute($statsParams);
        $sRow = $sStmt->fetch(PDO::FETCH_ASSOC);
        $todayVisits = (int)($sRow['total'] ?? 0);
        $checkedIn = (int)($sRow['checked_in'] ?? 0);
        $inProgress = (int)($sRow['in_progress'] ?? 0);
        $completed = (int)($sRow['completed'] ?? 0);
    } catch (Exception $e) {
        $todayVisits = $checkedIn = $inProgress = $completed = 0;
    }
    ?>
    <div class="stats-grid">
        <div class="stat-card">
            <div class="stat-icon-abs"><i class="fas fa-calendar-day"></i></div>
            <div class="stat-value"><?php echo $todayVisits; ?></div>
            <div class="stat-label">زيارات اليوم</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon-abs"><i class="fas fa-sign-in-alt"></i></div>
            <div class="stat-value"><?php echo $checkedIn; ?></div>
            <div class="stat-label">مسجلة الدخول</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon-abs"><i class="fas fa-spinner"></i></div>
            <div class="stat-value"><?php echo $inProgress; ?></div>
            <div class="stat-label">قيد التنفيذ</div>
        </div>
        <div class="stat-card">
            <div class="stat-icon-abs"><i class="fas fa-check-circle"></i></div>
            <div class="stat-value"><?php echo $completed; ?></div>
            <div class="stat-label">مكتملة اليوم</div>
        </div>
    </div>
    <?php endif; ?>

    <div class="dashboard-content">
        <div class="container-fluid">
            <?php
            if (isset($_SESSION['message'])) {
                $message = $_SESSION['message'];
                $alertClass = $message['type'] === 'success' ? 'alert-success' : 'alert-danger';
                echo "<div class='alert {$alertClass} alert-dismissible fade show' role='alert'>
                        {$message['text']}
                        <button type='button' class='btn-close' data-bs-dismiss='alert'></button>
                      </div>";
                unset($_SESSION['message']);
            }

            switch ($action) {
            case 'add':
                include 'visits_add_form.php';
                break;
            case 'edit':
                // التحقق: الزيارات المكتملة لا تُعدل إلا من SUPER_ADMIN
                if ($visitId) {
                    $checkStmt = $pdo->prepare("SELECT status FROM patient_visits WHERE id = ?");
                    $checkStmt->execute([$visitId]);
                    $checkVisit = $checkStmt->fetch(PDO::FETCH_ASSOC);
                    if ($checkVisit && $checkVisit['status'] === 'COMPLETED' && !$is_super_admin) {
                        $_SESSION['message'] = ['type' => 'error', 'text' => 'لا يمكن تعديل زيارة مكتملة إلا من قبل مشرف النظام.'];
                        header('Location: visits.php?action=view&id=' . $visitId);
                        exit;
                    }
                }
                include 'visits_edit_form.php';
                break;
            case 'view':
                include 'visits_view_details.php';
                break;
            default:
                include 'visits_list.php';
                break;
        }
        ?>
    </div>


<?php
include '../../includes/footer.php';
ob_end_flush();
?>


