<?php
// pages/departments/departments.php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once '../../config/config.php';

// التحقق من الصلاحية
checkPermission('departments', 'allow_view');

// إنشاء كائن Permissions للتحقق من الصلاحيات الإضافية
$permissions_obj = new Permissions($pdo);
$user_permissions = $_SESSION['user_permissions'] ?? [];

// التحقق من صلاحيات إضافية
$can_add = $permissions_obj->canAdd('departments', $user_permissions);
$can_edit = $permissions_obj->canEdit('departments', $user_permissions);
$can_delete = $permissions_obj->canDelete('departments', $user_permissions);

// جلب معلومات العيادة
$clinic_info = getClinicInfo($pdo);

// معالجة الإجراءات
$action = $_GET['action'] ?? 'list';
$department_id = (int)($_GET['id'] ?? 0);
$message = '';
$message_type = '';

// ============================================
// دوال مساعدة موحدة للأيقونات والألوان والأنواع
// ============================================

/**
 * الحصول على اسم نوع القسم بالعربية
 */
function getDepartmentTypeName($type) {
    $types = [
        'DENTAL' => 'عيادة أسنان',
        'DERMATOLOGY' => 'عيادة جلدية',
        'NUTRITION' => 'تغذية',
        'LAB' => 'مختبر',
        'PHYSIOTHERAPY' => 'معالجة فيزيائية',
        'COSMETIC' => 'تجميل',
        'ADMIN' => 'إدارة',
        'GYNECOLOGY' => 'عيادة نسائية'
    ];
    return $types[$type] ?? $type;
}

/**
 * الحصول على اللون الافتراضي لنوع القسم
 */
function getDepartmentTypeColor($type) {
    $colors = [
        'DENTAL' => '#3498db',
        'DERMATOLOGY' => '#4adee0',
        'NUTRITION' => '#6f2e9e',
        'LAB' => '#6033db',
        'PHYSIOTHERAPY' => '#ff00ff',
        'COSMETIC' => '#3f44d4',
        'ADMIN' => '#95a5a6',
        'GYNECOLOGY' => '#e83e8c'
    ];
    return $colors[$type] ?? '#3498db';
}

/**
 * الحصول على أيقونة القسم مع أولويات متعددة
 * @param string $type نوع القسم
 * @param string|null $db_icon الأيقونة من قاعدة البيانات (department_icon)
 * @return string اسم كلاس الأيقونة (Font Awesome)
 */
function getDepartmentIcon($type, $db_icon = null) {
    // الأولوية 1: أيقونة مخزنة في قاعدة البيانات (department_icon)
    if (!empty($db_icon) && strpos(trim($db_icon), 'fa-') === 0) {
        return trim($db_icon);
    }
    
    // الأولوية 2: أيقونة افتراضية حسب نوع القسم (Font Awesome)
    $icons = [
        'DENTAL' => 'fa-tooth',
        'DERMATOLOGY' => 'fa-user-doctor',
        'NUTRITION' => 'fa-apple-whole',
        'LAB' => 'fa-flask',
        'PHYSIOTHERAPY' => 'fa-heart-pulse',
        'COSMETIC' => 'fa-syringe',
        'ADMIN' => 'fa-users-gear',
        'GYNECOLOGY' => 'fa-person-pregnant'
    ];
    
    return $icons[$type] ?? 'fa-building-medical';
}

// ============================================
// معالجة النماذج (POST Requests)
// ============================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    
    // ========================================
    // إضافة قسم جديد
    // ========================================
    if ($action === 'add' && $can_add) {
        $department_name = trim($_POST['department_name'] ?? '');
        $department_type = $_POST['department_type'] ?? '';
        $department_icon = trim($_POST['department_icon'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $phone_extension = trim($_POST['phone_extension'] ?? '');
        $location = trim($_POST['location'] ?? '');
        $color_code = preg_match('/^#[0-9A-Fa-f]{6}$/', $_POST['color_code'] ?? '') ? $_POST['color_code'] : '#3498db';
        $appointment_duration = max(5, min(180, (int)($_POST['appointment_duration'] ?? 30)));
        $is_dental = (int)($_POST['is_dental'] ?? 0);
        $parent_name = trim($_POST['parent_name'] ?? '');
        $parent_id = null;
        if ($parent_name !== '') {
            $ps = $pdo->prepare("SELECT id FROM departments WHERE department_name = ? AND deleted_at IS NULL LIMIT 1");
            $ps->execute([$parent_name]);
            $parent_id = $ps->fetchColumn() ?: null;
        }
        
        // التحقق من صيغة الأيقونة (Font Awesome)
        if (!empty($department_icon) && !preg_match('/^fa-[a-z0-9\-]+$/', $department_icon)) {
            $department_icon = '';
        }
        
        if (empty($department_name)) {
            $message = 'يرجى ملء جميع الحقول المطلوبة';
            $message_type = 'danger';
        } else {
            try {
                $pdo->beginTransaction();
                
                try {
                    $stmt = $pdo->prepare("
                        INSERT INTO departments 
                         (department_name, department_type, parent_id, parent_name, department_icon, description, phone_extension, 
                          location, color_code, appointment_duration, is_dental, is_active, created_at) 
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, NOW())
                    ");
                    $stmt->execute([
                        $department_name, $department_type, $parent_id, $parent_name, $department_icon, $description,
                        $phone_extension, $location, $color_code, $appointment_duration, $is_dental
                    ]);
                } catch (PDOException $e) {
                    $stmt = $pdo->prepare("
                        INSERT INTO departments 
                         (department_name, department_type, parent_id, parent_name, department_icon, description, phone_extension, 
                          location, color_code, appointment_duration, is_active, created_at) 
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, NOW())
                    ");
                    $stmt->execute([
                        $department_name, $department_type, $parent_id, $parent_name, $department_icon, $description,
                        $phone_extension, $location, $color_code, $appointment_duration
                    ]);
                }
                $new_id = $pdo->lastInsertId();
                
                // تسجيل في سجل التدقيق
                $audit_stmt = $pdo->prepare("
                    INSERT INTO audit_logs (user_id, action, table_name, record_id, new_values, ip_address) 
                    VALUES (?, 'INSERT', 'departments', ?, ?, ?)
                ");
                $audit_stmt->execute([
                    $_SESSION['user_id'] ?? 0,
                    $new_id,
                    json_encode(['name' => $department_name, 'type' => $department_type], JSON_UNESCAPED_UNICODE),
                    $_SERVER['REMOTE_ADDR'] ?? ''
                ]);
                
                $pdo->commit();
                $message = '✅ تم إضافة القسم بنجاح';
                $message_type = 'success';
                header("Location: departments.php?msg=success&type=added");
                exit;
                
            } catch (PDOException $e) {
                $pdo->rollBack();
                error_log("Department Add Error: " . $e->getMessage());
                $message = '❌ خطأ في إضافة القسم: ' . ($e->getCode() == 1062 ? 'اسم القسم موجود مسبقاً' : 'يرجى المحاولة لاحقاً');
                $message_type = 'danger';
            }
        }
    }
    
    // ========================================
    // تعديل قسم موجود
    // ========================================
    elseif ($action === 'edit' && $can_edit && $department_id > 0) {
        $department_name = trim($_POST['department_name'] ?? '');
        $department_type = $_POST['department_type'] ?? '';
        $department_icon = trim($_POST['department_icon'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $phone_extension = trim($_POST['phone_extension'] ?? '');
        $location = trim($_POST['location'] ?? '');
        $color_code = preg_match('/^#[0-9A-Fa-f]{6}$/', $_POST['color_code'] ?? '') ? $_POST['color_code'] : '#3498db';
        $appointment_duration = max(5, min(180, (int)($_POST['appointment_duration'] ?? 30)));
        $is_active = isset($_POST['is_active']) ? 1 : 0;
        $is_dental = (int)($_POST['is_dental'] ?? 0);
        $parent_name = trim($_POST['parent_name'] ?? '');
        $parent_id = null;
        if ($parent_name !== '') {
            $ps = $pdo->prepare("SELECT id FROM departments WHERE department_name = ? AND deleted_at IS NULL LIMIT 1");
            $ps->execute([$parent_name]);
            $parent_id = $ps->fetchColumn() ?: null;
        }
        
        // التحقق من صيغة الأيقونة
        if (!empty($department_icon) && !preg_match('/^fa-[a-z0-9\-]+$/', $department_icon)) {
            $department_icon = '';
        }
        
        if (empty($department_name)) {
            $message = 'يرجى ملء جميع الحقول المطلوبة';
            $message_type = 'danger';
        } else {
            try {
                $pdo->beginTransaction();
                
                // جلب البيانات القديمة للتسجيل
                $old_stmt = $pdo->prepare("SELECT * FROM departments WHERE id = ?");
                $old_stmt->execute([$department_id]);
                $old_data = $old_stmt->fetch(PDO::FETCH_ASSOC);
                
                if (!$old_data) {
                    throw new Exception('القسم غير موجود');
                }
                
                try {
                    $stmt = $pdo->prepare("
                        UPDATE departments 
                        SET department_name = ?, department_type = ?, parent_id = ?, parent_name = ?, department_icon = ?, 
                            description = ?, phone_extension = ?, location = ?, 
                            color_code = ?, appointment_duration = ?, is_active = ?, is_dental = ?, updated_at = NOW()
                        WHERE id = ?
                    ");
                    $stmt->execute([
                        $department_name, $department_type, $parent_id, $parent_name, $department_icon, $description,
                        $phone_extension, $location, $color_code, $appointment_duration, $is_active, $is_dental, $department_id
                    ]);
                } catch (PDOException $e) {
                    // Fallback if is_dental column doesn't exist
                    $stmt = $pdo->prepare("
                        UPDATE departments 
                        SET department_name = ?, department_type = ?, parent_id = ?, parent_name = ?, department_icon = ?, 
                            description = ?, phone_extension = ?, location = ?, 
                            color_code = ?, appointment_duration = ?, is_active = ?, updated_at = NOW()
                        WHERE id = ?
                    ");
                    $stmt->execute([
                        $department_name, $department_type, $parent_id, $parent_name, $department_icon, $description,
                        $phone_extension, $location, $color_code, $appointment_duration, $is_active, $department_id
                    ]);
                }
                
                // تسجيل في سجل التدقيق
                $audit_stmt = $pdo->prepare("
                    INSERT INTO audit_logs (user_id, action, table_name, record_id, old_values, new_values, ip_address) 
                    VALUES (?, 'UPDATE', 'departments', ?, ?, ?, ?)
                ");
                $audit_stmt->execute([
                    $_SESSION['user_id'] ?? 0,
                    $department_id,
                    json_encode($old_data, JSON_UNESCAPED_UNICODE),
                    json_encode(['name' => $department_name, 'type' => $department_type, 'active' => $is_active], JSON_UNESCAPED_UNICODE),
                    $_SERVER['REMOTE_ADDR'] ?? ''
                ]);
                
                $pdo->commit();
                $message = '✅ تم تحديث بيانات القسم بنجاح';
                $message_type = 'success';
                header("Location: departments.php?msg=success&type=updated");
                exit;
                
            } catch (PDOException $e) {
                $pdo->rollBack();
                error_log("Department Update Error: " . $e->getMessage());
                $message = '❌ خطأ في تحديث القسم';
                $message_type = 'danger';
            }
        }
    }
}

// ============================================
// معالجة الحذف وتبديل الحالة (GET Actions)
// ============================================

// حذف قسم
if ($action === 'delete' && $can_delete && $department_id > 0) {
    try {
        // التحقق من العلاقات قبل الحذف
        $checks = [
            'employees' => 'موظفين',
            'services' => 'خدمات',
            'appointments' => 'مواعيد مستقبلية'
        ];
        
        foreach ($checks as $table => $label) {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE department_id = ?" . 
                ($table === 'appointments' ? " AND appointment_date >= CURDATE()" : ""));
            $stmt->execute([$department_id]);
            if ($stmt->fetchColumn() > 0) {
                throw new Exception("لا يمكن الحذف لوجود {$label} مرتبطة");
            }
        }
        
        $pdo->beginTransaction();
        
        // جلب البيانات للتسجيل في التدقيق
        $old_stmt = $pdo->prepare("SELECT * FROM departments WHERE id = ?");
        $old_stmt->execute([$department_id]);
        $old_data = $old_stmt->fetch(PDO::FETCH_ASSOC);
        
        $stmt = $pdo->prepare("DELETE FROM departments WHERE id = ?");
        $stmt->execute([$department_id]);
        
        $audit_stmt = $pdo->prepare("
            INSERT INTO audit_logs (user_id, action, table_name, record_id, old_values, ip_address) 
            VALUES (?, 'DELETE', 'departments', ?, ?, ?)
        ");
        $audit_stmt->execute([
            $_SESSION['user_id'] ?? 0,
            $department_id,
            json_encode($old_data, JSON_UNESCAPED_UNICODE),
            $_SERVER['REMOTE_ADDR'] ?? ''
        ]);
        
        $pdo->commit();
        $message = '✅ تم حذف القسم بنجاح';
        $message_type = 'success';
        
    } catch (Exception $e) {
        $message = '❌ ';
        $message_type = 'warning';
    }
    header("Location: departments.php?msg=" . urlencode($message_type) . "&text=" . urlencode($message));
    exit;
}

// تبديل حالة القسم (نشط/غير نشط)
if ($action === 'toggle' && $can_edit && $department_id > 0) {
    try {
        $stmt = $pdo->prepare("UPDATE departments SET is_active = NOT is_active, updated_at = NOW() WHERE id = ?");
        $stmt->execute([$department_id]);
        $message = '✅ تم تحديث حالة القسم';
        $message_type = 'success';
    } catch (PDOException $e) {
        $message = '❌ خطأ في تحديث الحالة';
        $message_type = 'danger';
    }
    header("Location: departments.php?msg=" . urlencode($message_type) . "&text=" . urlencode($message));
    exit;
}

// ============================================
// جلب البيانات للعرض
// ============================================

// فلاتر البحث من البارامترات
$search = trim($_GET['search'] ?? '');
$type_filter = $_GET['type'] ?? '';
$status_filter = $_GET['status'] ?? '';

// بناء جملة البحث الديناميكي
$where = [];
$params = [];

if ($search !== '') {
    $where[] = "(d.department_name LIKE ? OR d.description LIKE ? OR d.location LIKE ?)";
    $params[] = "%{$search}%";
    $params[] = "%{$search}%";
    $params[] = "%{$search}%";
}
if ($type_filter !== '') {
    $where[] = "d.department_type = ?";
    $params[] = $type_filter;
}
if ($status_filter !== '') {
    $where[] = "d.is_active = ?";
    $params[] = (int)$status_filter;
}

$whereSQL = $where ? "WHERE " . implode(" AND ", $where) : "";

// جلب قائمة الأقسام مع الإحصائيات والأيقونات
try {
    $stmt = $pdo->prepare("
        SELECT d.*, 
               d.department_icon,
               COALESCE(NULLIF(d.parent_name, ''), pd.department_name) AS parent_name,
               COALESCE((SELECT COUNT(*) FROM employees e WHERE e.department_id = d.id AND e.is_active = 1), 0) as employee_count,
               COALESCE((SELECT COUNT(*) FROM appointments a WHERE a.department_id = d.id AND a.appointment_date >= CURDATE()), 0) as upcoming_appointments,
               COALESCE((SELECT COUNT(*) FROM services s WHERE s.department_id = d.id AND s.is_active = 1), 0) as active_services
        FROM departments d
        LEFT JOIN departments pd ON d.parent_id = pd.id
        {$whereSQL}
        ORDER BY d.department_name ASC
    ");
    $stmt->execute($params);
    $departments = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $departments = [];
    error_log("Departments Fetch Error: " . $e->getMessage());
}

// جلب بيانات قسم معين للتعديل/العرض
$department = null;
if (($action === 'edit' || $action === 'view') && $department_id > 0) {
    $stmt = $pdo->prepare("
        SELECT d.*, 
               d.department_icon,
               pd.department_name AS parent_name,
               (SELECT COUNT(*) FROM employees WHERE department_id = d.id) as total_employees,
               (SELECT COUNT(*) FROM appointments WHERE department_id = d.id) as total_appointments,
               (SELECT COUNT(*) FROM services WHERE department_id = d.id) as total_services
        FROM departments d LEFT JOIN departments pd ON d.parent_id = pd.id WHERE d.id = ?
    ");
    $stmt->execute([$department_id]);
    $department = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$department) {
        $message = 'القسم المطلوب غير موجود';
        $message_type = 'danger';
        $action = 'list';
    }
}

// تضمين الهيدر
include '../../includes/header.php';
?>

<style>
/* Unique to departments page (card system classes are in custom.css) */
.dept-type-badge {
    display:inline-flex; align-items:center; gap:.4rem;
    padding:.35rem .9rem; border-radius:30px;
    font-size:.72rem; font-weight:600;
}
.dept-stat {
    display:inline-flex; align-items:center; gap:.4rem;
    padding:.35rem .7rem; border-radius:20px;
    font-size:.78rem; color:var(--secondary);
    background:var(--light); transition:var(--transition);
    cursor:default;
}
.dept-stat:hover { background:var(--primary-light); }
.dept-stat i { font-size:.8rem; }
.line-clamp-2 {
    display:-webkit-box;
    -webkit-line-clamp:2;
    -webkit-box-orient:vertical;
    overflow:hidden;
    line-height:1.6;
}
.form-control-color { width:60px; height:44px; padding:4px; border-radius:10px; cursor:pointer; }
.detail-section {
    background:var(--card-bg);
    border-radius:var(--radius-sm);
    box-shadow:var(--shadow);
    overflow:hidden;
}
.detail-stat-box {
    text-align:center;
    padding:1rem .5rem;
    background:var(--light);
    border-radius:12px;
}
.detail-stat-box i { font-size:1.5rem; margin-bottom:.5rem; display:block; }
.detail-stat-box h5 { font-weight:800; margin:0; }
.detail-stat-box small { font-size:.72rem; color:var(--secondary); }
@media (max-width:768px){
    .card-item-header { flex-direction:column; text-align:center; }
    .card-item-footer { flex-wrap:wrap; }
}
@media (max-width:480px){
    .card-action span { display:none; }
}
</style>

<!-- Loading Overlay -->
<div id="loadingOverlay" class="loading-overlay"><div class="loading-spinner"></div></div>
<!-- Toast -->
<div id="toastNotification" class="toast-notification">
    <span id="toastIcon"></span><span id="toastMessage"></span>
    <span style="cursor:pointer;margin-right:auto;" onclick="hideToast()">✕</span>
</div>

<div class="container-fluid py-3 px-3 px-md-4">

    <!-- رسائل التنبيه -->
    <?php
    $alert_msg = $_GET['text'] ?? $message;
    $alert_type = $_GET['msg'] ?? $message_type;
    if ($alert_msg):
    ?>
    <div class="alert alert-<?php echo htmlspecialchars($alert_type); ?> alert-dismissible fade show shadow-sm border-0" role="alert" style="border-radius:12px;">
        <i class="bi bi-<?php echo $alert_type==='success'?'check-circle':'exclamation-triangle'; ?> me-2"></i>
        <?php echo htmlspecialchars($alert_msg); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <?php endif; ?>

    <!-- Page Header -->
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-diagram-3 me-2"></i>إدارة الأقسام</h2>
                <p class="mb-0 small">عرض وتحديث أقسام المركز الطبي والخدمات المرتبطة</p>
            </div>
            <div class="d-flex gap-2">
                <?php if ($action !== 'list'): ?>
                    <a href="departments.php" class="btn btn-light"><i class="bi bi-arrow-right me-2"></i>العودة</a>
                <?php endif; ?>
                <?php if ($can_add && $action === 'list'): ?>
                    <a href="?action=add" class="btn btn-light"><i class="bi bi-plus-lg me-2"></i>قسم جديد</a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- ========================================== -->
    <!-- List View -->
    <!-- ========================================== -->
    <?php if ($action === 'list'): ?>

        <!-- Filter -->
        <div class="filter-card fade-in-up no-print">
            <form method="GET" action="?">
                <input type="hidden" name="action" value="list">
                <div class="filter-group">
                    <div class="filter-item">
                        <label class="filter-label"><i class="bi bi-search"></i> بحث</label>
                        <input type="text" class="filter-input" name="search" placeholder="اسم القسم، الموقع، الوصف..." value="<?php echo htmlspecialchars($search); ?>">
                    </div>
                    <div class="filter-item">
                        <label class="filter-label"><i class="bi bi-tag"></i> النوع</label>
                        <select name="type" class="filter-input">
                            <option value="">جميع الأنواع</option>
                            <?php $types = ['DENTAL'=>'عيادة أسنان','DERMATOLOGY'=>'عيادة جلدية','NUTRITION'=>'تغذية','LAB'=>'مختبر','PHYSIOTHERAPY'=>'معالجة فيزيائية','COSMETIC'=>'تجميل','ADMIN'=>'إدارة','GYNECOLOGY'=>'عيادة نسائية']; ?>
                            <?php foreach ($types as $k=>$v): ?>
                                <option value="<?php echo $k; ?>" <?php echo $type_filter===$k?'selected':''; ?>><?php echo $v; ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="filter-item">
                        <label class="filter-label"><i class="bi bi-toggle-on"></i> الحالة</label>
                        <select name="status" class="filter-input">
                            <option value="">الجميع</option>
                            <option value="1" <?php echo $status_filter==='1'?'selected':''; ?>>نشط</option>
                            <option value="0" <?php echo $status_filter==='0'?'selected':''; ?>>غير نشط</option>
                        </select>
                    </div>
                    <div class="filter-item" style="flex:0 0 auto;align-self:end;">
                        <button type="submit" class="btn btn-primary-custom" style="width:100%;padding:.5rem 1rem;">
                            <i class="bi bi-search"></i> بحث
                        </button>
                        <a href="departments.php" class="quick-filter-btn" style="display:inline-block;text-align:center;margin-top:4px;">إعادة ضبط</a>
                    </div>
                </div>
            </form>
        </div>

        <!-- Department Grid -->
        <?php if (empty($departments)): ?>
            <div class="empty-state fade-in-up">
                <i class="bi bi-diagram-3"></i>
                <h5 class="text-muted mb-2">لا توجد أقسام مطابقة</h5>
                <p class="text-muted small mb-3">جرب تعديل معايير البحث أو أضف قسماً جديداً</p>
                <?php if ($can_add): ?>
                    <a href="?action=add" class="btn btn-primary-custom"><i class="bi bi-plus-lg me-2"></i>إضافة قسم جديد</a>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <div class="dept-grid card-grid">
                <?php foreach ($departments as $dept):
                    $icon = getDepartmentIcon($dept['department_type'], $dept['department_icon'] ?? null);
                    $color = !empty($dept['color_code']) ? $dept['color_code'] : getDepartmentTypeColor($dept['department_type']);
                ?>
                    <div class="dept-card card-item fade-in-up">
                        <div class="dept-card-header card-item-header">
                            <div class="d-flex align-items-center gap-2">
                                <div class="dept-icon-box card-icon-box" style="background:<?php echo htmlspecialchars($color); ?>15;">
                                    <i class="fas <?php echo htmlspecialchars($icon); ?>" style="color:<?php echo htmlspecialchars($color); ?>;"></i>
                                </div>
                                <div>
                                    <h6 class="fw-bold mb-0 card-title" style="font-size:.95rem;"><?php echo htmlspecialchars(mb_strimwidth($dept['department_name'], 0, 30, '...')); ?></h6>
                                    <?php if (!empty($dept['parent_name'])): ?>
                                        <small class="text-muted d-block">تابعاً لـ: <?php echo htmlspecialchars($dept['parent_name']); ?></small>
                                    <?php endif; ?>
                                    <span class="dept-type-badge" style="background:<?php echo htmlspecialchars($color); ?>15;color:<?php echo htmlspecialchars($color); ?>;font-size:.65rem;">
                                        <i class="fas <?php echo htmlspecialchars($icon); ?>"></i> <?php echo getDepartmentTypeName($dept['department_type']); ?>
                                    </span>
                                </div>
                            </div>
                            <span class="card-badge <?php echo $dept['is_active']?'success':'danger'; ?>">
                                <i class="bi bi-<?php echo $dept['is_active']?'check-circle':'pause-circle'; ?> me-1"></i>
                                <?php echo $dept['is_active'] ? 'نشط' : 'غير نشط'; ?>
                            </span>
                        </div>
                        <div class="dept-card-body card-item-body">
                            <?php if (!empty($dept['description'])): ?>
                                <p class="text-muted small mb-3 line-clamp-2" title="<?php echo htmlspecialchars($dept['description']); ?>">
                                    <i class="bi bi-info-circle me-1 opacity-50"></i>
                                    <?php echo htmlspecialchars(mb_strimwidth($dept['description'], 0, 90, '...')); ?>
                                </p>
                            <?php endif; ?>
                            <div class="d-flex flex-wrap gap-2 mb-3">
                                <span class="dept-stat card-stat"><i class="bi bi-people text-primary"></i><?php echo (int)$dept['employee_count']; ?> موظف</span>
                                <span class="dept-stat card-stat"><i class="bi bi-gear text-success"></i><?php echo (int)$dept['active_services']; ?> خدمة</span>
                                <span class="dept-stat card-stat"><i class="bi bi-calendar-check text-info"></i><?php echo (int)$dept['upcoming_appointments']; ?> موعد</span>
                            </div>
                            <div class="small text-muted">
                                <?php if (!empty($dept['location'])): ?>
                                    <div class="mb-1"><i class="bi bi-geo-alt me-1"></i><?php echo htmlspecialchars($dept['location']); ?></div>
                                <?php endif; ?>
                                <?php if (!empty($dept['phone_extension'])): ?>
                                    <div><i class="bi bi-telephone me-1"></i>داخلي: <?php echo htmlspecialchars($dept['phone_extension']); ?></div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="dept-actions card-item-footer">
                            <a href="?action=view&id=<?php echo (int)$dept['id']; ?>" class="action-btn card-action view-btn info" title="عرض"><i class="bi bi-eye"></i><span>عرض</span></a>
                            <?php if ($can_edit): ?>
                                <a href="?action=edit&id=<?php echo (int)$dept['id']; ?>" class="action-btn card-action edit-btn warning" title="تعديل"><i class="bi bi-pencil"></i><span>تعديل</span></a>
                                <a href="?action=toggle&id=<?php echo (int)$dept['id']; ?>" class="action-btn card-action <?php echo $dept['is_active']?'secondary':'success'; ?>" title="<?php echo $dept['is_active']?'تعطيل':'تفعيل'; ?>" onclick="return confirm('هل تريد <?php echo $dept['is_active']?'تعطيل':'تفعيل'; ?> هذا القسم؟')">
                                    <i class="bi bi-<?php echo $dept['is_active']?'pause-fill':'play-fill'; ?>"></i><span><?php echo $dept['is_active']?'تعطيل':'تفعيل'; ?></span>
                                </a>
                            <?php endif; ?>
                            <?php if ($can_delete): ?>
                                <button onclick="deleteEntity('department', <?php echo (int)$dept['id']; ?>, '<?php echo addslashes(htmlspecialchars($dept['department_name'])); ?>')" class="action-btn card-action delete-btn danger" title="حذف">
                                    <i class="bi bi-trash"></i><span>حذف</span>
                                </button>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

    <!-- ========================================== -->
    <!-- Add Form -->
    <!-- ========================================== -->
    <?php elseif ($action === 'add' && $can_add): ?>
        <?php $types = ['DENTAL'=>'عيادة أسنان','DERMATOLOGY'=>'عيادة جلدية','NUTRITION'=>'تغذية','LAB'=>'مختبر','PHYSIOTHERAPY'=>'معالجة فيزيائية','COSMETIC'=>'تجميل','ADMIN'=>'إدارة','GYNECOLOGY'=>'عيادة نسائية']; ?>
        <div class="row justify-content-center fade-in-up">
            <div class="col-lg-8 col-xl-7">
                <div class="form-card role-card card-item">
                    <div class="card-item-header">
                        <h5 class="mb-0"><i class="bi bi-plus-circle text-success ms-2"></i>إضافة قسم جديد</h5>
                    </div>
                    <div class="card-item-body">
                        <form method="POST" action="?action=add" class="needs-validation" novalidate>
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="form-label">اسم القسم</label>
                                    <input type="text" class="form-control" name="department_name" required placeholder="مثال: عيادة الأسنان العامة" value="<?php echo htmlspecialchars($_POST['department_name'] ?? ''); ?>">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">نوع القسم</label>
                                    <input type="text" class="form-control" name="department_type" placeholder="مثال: DENTAL / عيادة أسنان" value="<?php echo htmlspecialchars($_POST['department_type'] ?? ''); ?>">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">القسم الأب (اختياري)</label>
                                    <input type="text" class="form-control" name="parent_name" placeholder="اسم القسم الأب (اختياري)" value="<?php echo htmlspecialchars($_POST['parent_name'] ?? $department['parent_name'] ?? ''); ?>">
                                    <small class="text-muted">اجعله تابعاً لقسم آخر (اختياري)</small>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">أيقونة القسم</label>
                                    <div class="input-group">
                                        <span class="input-group-text bg-light"><i class="fas <?php echo htmlspecialchars(getDepartmentIcon($_POST['department_type']??'', $_POST['department_icon']??null)); ?>"></i></span>
                                        <input type="text" class="form-control" name="department_icon" placeholder="fa-tooth" value="<?php echo htmlspecialchars($_POST['department_icon']??''); ?>" pattern="fa-[a-z0-9\-]+">
                                    </div>
                                    <small class="text-muted">Font Awesome <a href="https://fontawesome.com/v5/search?o=r&m=free" target="_blank">fa-*</a></small>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">اللون المميز</label>
                                    <div class="d-flex align-items-center gap-3">
                                        <input type="color" class="form-control form-control-color" name="color_code" value="<?php echo htmlspecialchars($_POST['color_code']??'#28a745'); ?>">
                                        <span class="text-muted small" id="colorValue"><?php echo htmlspecialchars($_POST['color_code']??'#28a745'); ?></span>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">رقم داخلي</label>
                                    <input type="text" class="form-control" name="phone_extension" placeholder="مثال: 205" value="<?php echo htmlspecialchars($_POST['phone_extension']??''); ?>">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">الموقع</label>
                                    <input type="text" class="form-control" name="location" placeholder="مثال: الطابق الثاني، جناح أ" value="<?php echo htmlspecialchars($_POST['location']??''); ?>">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">مدة الموعد (دقيقة)</label>
                                    <input type="number" class="form-control" name="appointment_duration" value="<?php echo (int)($_POST['appointment_duration']??30); ?>" min="5" max="180">
                                </div>
                                <div class="col-12">
                                    <label class="form-label">الوصف</label>
                                    <textarea class="form-control" name="description" rows="3" placeholder="وصف مختصر لمهام وخدمات القسم..."><?php echo htmlspecialchars($_POST['description']??''); ?></textarea>
                                </div>
                            </div>
                            <div class="d-flex gap-2 mt-4 pt-3 border-top">
                                <button type="submit" class="btn btn-primary-custom"><i class="bi bi-save"></i> حفظ القسم</button>
                                <a href="departments.php" class="btn btn-outline-custom"><i class="bi bi-x-lg"></i> إلغاء</a>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>

    <!-- ========================================== -->
    <!-- Edit Form -->
    <!-- ========================================== -->
    <?php elseif ($action === 'edit' && $can_edit && $department): ?>
        <?php $types = ['DENTAL'=>'عيادة أسنان','DERMATOLOGY'=>'عيادة جلدية','NUTRITION'=>'تغذية','LAB'=>'مختبر','PHYSIOTHERAPY'=>'معالجة فيزيائية','COSMETIC'=>'تجميل','ADMIN'=>'إدارة','GYNECOLOGY'=>'عيادة نسائية']; ?>
        <div class="row justify-content-center fade-in-up">
            <div class="col-lg-8 col-xl-7">
                <div class="form-card role-card card-item">
                    <div class="card-item-header">
                        <h5 class="mb-0"><i class="bi bi-pencil-square text-warning ms-2"></i>تعديل: <?php echo htmlspecialchars($department['department_name']); ?></h5>
                    </div>
                    <div class="card-item-body">
                        <form method="POST" action="?action=edit&id=<?php echo $department_id; ?>" class="needs-validation" novalidate>
                            <div class="row g-3">
                                <div class="col-md-6">
                                    <label class="form-label">اسم القسم</label>
                                    <input type="text" class="form-control" name="department_name" required value="<?php echo htmlspecialchars($department['department_name']); ?>">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">نوع القسم</label>
                                    <input type="text" class="form-control" name="department_type" value="<?php echo htmlspecialchars($department['department_type'] ?? ''); ?>">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">القسم الأب (اختياري)</label>
                                    <input type="text" class="form-control" name="parent_name" placeholder="اسم القسم الأب (اختياري)" value="<?php echo htmlspecialchars($_POST['parent_name'] ?? $department['parent_name'] ?? ''); ?>">
                                    <small class="text-muted">اجعله تابعاً لقسم آخر (اختياري)</small>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">أيقونة القسم</label>
                                    <div class="input-group">
                                        <span class="input-group-text bg-light"><i class="fas <?php echo htmlspecialchars(getDepartmentIcon($department['department_type'], $department['department_icon']??null)); ?>"></i></span>
                                        <input type="text" class="form-control" name="department_icon" placeholder="fa-tooth" value="<?php echo htmlspecialchars($department['department_icon']??''); ?>">
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">اللون المميز</label>
                                    <div class="d-flex align-items-center gap-3">
                                        <input type="color" class="form-control form-control-color" name="color_code" value="<?php echo htmlspecialchars($department['color_code']??'#28a745'); ?>">
                                        <span class="text-muted small" id="colorValue"><?php echo htmlspecialchars($department['color_code']??'#28a745'); ?></span>
                                    </div>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">رقم داخلي</label>
                                    <input type="text" class="form-control" name="phone_extension" value="<?php echo htmlspecialchars($department['phone_extension']??''); ?>">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">عيادة سنية</label>
                                    <select class="form-select" name="is_dental">
                                        <option value="0" <?php echo ($department['is_dental']??0)==0?'selected':''; ?>>لا</option>
                                        <option value="1" <?php echo ($department['is_dental']??0)==1?'selected':''; ?>>نعم</option>
                                    </select>
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">الموقع</label>
                                    <input type="text" class="form-control" name="location" value="<?php echo htmlspecialchars($department['location']??''); ?>">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label">مدة الموعد (دقيقة)</label>
                                    <input type="number" class="form-control" name="appointment_duration" value="<?php echo (int)($department['appointment_duration']??30); ?>" min="5" max="180">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label mt-2">حالة القسم</label>
                                    <div class="form-check form-switch">
                                        <input class="form-check-input" type="checkbox" name="is_active" id="is_active" value="1" <?php echo $department['is_active']?'checked':''; ?> style="width:2.5rem;height:1.25rem;">
                                        <label class="form-check-label" for="is_active"><?php echo $department['is_active']?'نشط':'غير نشط'; ?></label>
                                    </div>
                                </div>
                                <div class="col-12">
                                    <label class="form-label">الوصف</label>
                                    <textarea class="form-control" name="description" rows="3"><?php echo htmlspecialchars($department['description']??''); ?></textarea>
                                </div>
                            </div>
                            <div class="d-flex gap-2 mt-4 pt-3 border-top">
                                <button type="submit" class="btn btn-primary-custom"><i class="bi bi-save"></i> تحديث البيانات</button>
                                <a href="departments.php" class="btn btn-outline-custom"><i class="bi bi-x-lg"></i> إلغاء</a>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>

    <!-- ========================================== -->
    <!-- View Details -->
    <!-- ========================================== -->
    <?php elseif ($action === 'view' && $department): ?>
        <div class="row justify-content-center fade-in-up">
            <div class="col-lg-8 col-xl-7">
                <div class="detail-section">
                    <div class="card-body">
                        <!-- Header -->
                        <div class="text-center mb-4 pb-3 border-bottom">
                            <div class="dept-icon-box mx-auto mb-3" style="width:80px;height:80px;font-size:2rem;border-radius:20px;background:<?php echo htmlspecialchars($department['color_code']??'#28a745'); ?>15;">
                                <i class="fas <?php echo htmlspecialchars(getDepartmentIcon($department['department_type'], $department['department_icon']??null)); ?>" style="color:<?php echo htmlspecialchars($department['color_code']??'#28a745'); ?>;"></i>
                            </div>
                            <h3 class="fw-bold mb-2"><?php echo htmlspecialchars($department['department_name']); ?></h3>
                            <span class="dept-type-badge mb-2" style="background:<?php echo htmlspecialchars($department['color_code']??'#28a745'); ?>15;color:<?php echo htmlspecialchars($department['color_code']??'#28a745'); ?>;">
                                <i class="fas <?php echo htmlspecialchars(getDepartmentIcon($department['department_type'], $department['department_icon']??null)); ?>"></i>
                                <?php echo getDepartmentTypeName($department['department_type']); ?>
                            </span>
                            <div class="mt-2">
                                <span class="system-badge <?php echo $department['is_active']?'active':'inactive'; ?>">
                                    <i class="bi bi-<?php echo $department['is_active']?'check-circle':'pause-circle'; ?> me-1"></i>
                                    <?php echo $department['is_active']?'نشط':'غير نشط'; ?>
                                </span>
                            </div>
                        </div>

                        <!-- Stats -->
                        <div class="row g-3 mb-4">
                            <div class="col-4"><div class="detail-stat-box"><i class="bi bi-people text-primary"></i><h5><?php echo (int)$department['total_employees']; ?></h5><small>موظف</small></div></div>
                            <div class="col-4"><div class="detail-stat-box"><i class="bi bi-gear text-success"></i><h5><?php echo (int)$department['total_services']; ?></h5><small>خدمة</small></div></div>
                            <div class="col-4"><div class="detail-stat-box"><i class="bi bi-calendar-check text-info"></i><h5><?php echo (int)$department['total_appointments']; ?></h5><small>موعد</small></div></div>
                        </div>

                        <!-- Details -->
                        <div class="row g-3">
                            <?php if (!empty($department['description'])): ?>
                            <div class="col-12">
                                <h6 class="fw-bold text-muted mb-2" style="font-size:.8rem;"><i class="bi bi-info-circle me-2"></i>الوصف</h6>
                                <p class="mb-0 small"><?php echo nl2br(htmlspecialchars($department['description'])); ?></p>
                            </div>
                            <?php endif; ?>
                            <div class="col-md-6">
                                <h6 class="fw-bold text-muted mb-2" style="font-size:.8rem;"><i class="bi bi-diagram-3 me-2"></i>القسم الأب</h6>
                                <p class="mb-0 small"><?php echo htmlspecialchars($department['parent_name'] ?? 'مستقل (بدون قسم أب)'); ?></p>
                            </div>
                            <div class="col-md-6">
                                <h6 class="fw-bold text-muted mb-2" style="font-size:.8rem;"><i class="bi bi-geo-alt me-2"></i>الموقع</h6>
                                <p class="mb-0 small"><?php echo htmlspecialchars($department['location']??'غير محدد'); ?></p>
                            </div>
                            <div class="col-md-6">
                                <h6 class="fw-bold text-muted mb-2" style="font-size:.8rem;"><i class="bi bi-telephone me-2"></i>رقم داخلي</h6>
                                <p class="mb-0 small"><?php echo htmlspecialchars($department['phone_extension']??'غير متاح'); ?></p>
                            </div>
                            <div class="col-md-6">
                                <h6 class="fw-bold text-muted mb-2" style="font-size:.8rem;"><i class="bi bi-clock me-2"></i>مدة الموعد</h6>
                                <p class="mb-0 small"><?php echo (int)($department['appointment_duration']??30); ?> دقيقة</p>
                            </div>
                            <div class="col-md-6">
                                <h6 class="fw-bold text-muted mb-2" style="font-size:.8rem;"><i class="bi bi-calendar-plus me-2"></i>تاريخ الإضافة</h6>
                                <p class="mb-0 small"><?php echo date('Y-m-d', strtotime($department['created_at'])); ?></p>
                            </div>
                        </div>

                        <!-- Actions -->
                        <div class="d-flex gap-2 mt-4 pt-3 border-top justify-content-center">
                            <?php if ($can_edit): ?>
                                <a href="?action=edit&id=<?php echo $department_id; ?>" class="btn btn-primary-custom"><i class="bi bi-pencil"></i> تعديل</a>
                            <?php endif; ?>
                            <a href="departments.php" class="btn btn-outline-custom"><i class="bi bi-arrow-right"></i> العودة</a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>

<script>
function hideToast() {
    var t = document.getElementById('toastNotification');
    if (t) t.style.display = 'none';
}
document.addEventListener('DOMContentLoaded', function() {
    // Color preview
    var colorInput = document.querySelector('input[name="color_code"]');
    var colorValue = document.getElementById('colorValue');
    if (colorInput && colorValue) {
        colorInput.addEventListener('input', function() { colorValue.textContent = this.value; });
    }
    // Icon preview on type
    var iconInput = document.querySelector('input[name="department_icon"]');
    var iconPreview = iconInput ? iconInput.closest('.input-group')?.querySelector('.input-group-text i') : null;
    if (iconInput && iconPreview) {
        iconInput.addEventListener('input', function() {
            var val = this.value.trim();
            if (val && /^fa-[a-z0-9\-]+$/.test(val)) { iconPreview.className = 'fas ' + val; }
            else { iconPreview.className = 'fas fa-icons'; }
        });
    }
    // Icon preview on type select change
    var typeSelect = document.querySelector('select[name="department_type"]');
    if (typeSelect && iconPreview) {
        typeSelect.addEventListener('change', function() {
            var icons = {'DENTAL':'fa-tooth','DERMATOLOGY':'fa-user-doctor','NUTRITION':'fa-apple-whole','LAB':'fa-flask','PHYSIOTHERAPY':'fa-heart-pulse','COSMETIC':'fa-syringe','ADMIN':'fa-users-gear'};
            if (icons[this.value]) iconPreview.className = 'fas ' + icons[this.value];
        });
    }
    // Form validation
    document.querySelectorAll('.needs-validation').forEach(function(form) {
        form.addEventListener('submit', function(e) {
            if (!form.checkValidity()) { e.preventDefault(); e.stopPropagation(); }
            form.classList.add('was-validated');
        });
    });
    // Intersection observer for animations
    if (window.IntersectionObserver) {
        var observer = new IntersectionObserver(function(entries) {
            entries.forEach(function(entry) {
                if (entry.isIntersecting) { entry.target.style.opacity = '1'; entry.target.style.transform = 'translateY(0)'; }
            });
        }, { threshold: 0.1 });
        document.querySelectorAll('.fade-in-up').forEach(function(el) {
            el.style.opacity = '0';
            el.style.transform = 'translateY(15px)';
            el.style.transition = 'opacity 0.4s ease, transform 0.4s ease';
            observer.observe(el);
        });
    }
});

function deleteEntity(type, id, name) {
    if (!confirm('هل أنت متأكد من حذف (' + name + ') نهائياً؟\n\nسيتم حذف جميع السجلات المرتبطة.\nلا يمكن التراجع عن هذا الإجراء!')) return;
    var fd = new FormData();
    fd.append('csrf_token', '<?php echo generateCSRFToken(); ?>');
    fd.append('entity_type', type);
    fd.append('entity_id', id);
    var form = document.createElement('form');
    form.method = 'POST'; form.action = '../data_previous/delete_handler.php';
    var f = {csrf_token: fd.get('csrf_token'), entity_type: fd.get('entity_type'), entity_id: fd.get('entity_id')};
    for (var k in f) { var i = document.createElement('input'); i.type = 'hidden'; i.name = k; i.value = f[k]; form.appendChild(i); }
    document.body.appendChild(form); form.submit();
}
</script>

<?php include '../../includes/footer.php'; ?>
</body>
</html>