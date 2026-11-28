<?php
// pages/roles/roles.php - إدارة الأدوار
require_once '../../config/config.php';

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    echo "<script>window.location.href = '../../auth/login.php';</script>";
    exit;
}

// التحقق من الصلاحيات
if (!hasPermission('roles', 'allow_view')) {
    echo "<script>window.location.href = '../../unauthorized.php';</script>";
    exit;
}

// معالجة الإجراءات
$action = $_GET['action'] ?? 'list';
$roleId = $_GET['id'] ?? 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    handleRoleSubmission($pdo, $action, $roleId);
}

function handleRoleSubmission($pdo, $action, $roleId) {
    switch ($action) {
        case 'add':
            if (!hasPermission('roles', 'allow_add')) {
                showMessage('danger', 'ليس لديك صلاحية لإضافة أدوار جديدة');
                header('Location: roles.php');
                exit;
            }
            
            $role_name = trim($_POST['role_name'] ?? '');
            $role_name_ar = trim($_POST['role_name_ar'] ?? '');
            $role_key = trim($_POST['role_key'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $description_ar = trim($_POST['description_ar'] ?? '');
            $priority_level = intval($_POST['priority_level'] ?? 0);
            $is_system = isset($_POST['is_system']) ? 1 : 0;
            
            // التحقق من صحة البيانات
            if (empty($role_name) || empty($role_name_ar) || empty($role_key)) {
                showMessage('danger', 'الرجاء إدخال جميع البيانات المطلوبة');
                header('Location: roles.php?action=add');
                exit;
            }
            
            // التحقق من عدم وجود نفس المفتاح
            $checkStmt = $pdo->prepare("SELECT id FROM roles WHERE role_key = ?");
            $checkStmt->execute([$role_key]);
            if ($checkStmt->fetch()) {
                showMessage('danger', 'المفتاح البرمجي موجود بالفعل');
                header('Location: roles.php?action=add');
                exit;
            }
            
            try {
                $stmt = $pdo->prepare("
                    INSERT INTO roles (
                        role_name, role_name_ar, role_key, description, description_ar,
                        priority_level, is_system, created_at, created_by
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?)
                ");
                $stmt->execute([
                    $role_name,
                    $role_name_ar,
                    $role_key,
                    $description,
                    $description_ar,
                    $priority_level,
                    $is_system,
                    $_SESSION['user_id']
                ]);
                
                $newRoleId = $pdo->lastInsertId();
                
                // تسجيل العملية في سجل التدقيق
                logAudit($pdo, 'INSERT', 'roles', $newRoleId, null, [
                    'role_name' => $role_name,
                    'role_name_ar' => $role_name_ar,
                    'role_key' => $role_key
                ]);
                
                showMessage('success', 'تم إضافة الدور بنجاح');
                header('Location: roles.php');
                exit;
                
            } catch (Exception $e) {
                showMessage('danger', 'حدث خطأ: ');
                header('Location: roles.php?action=add');
                exit;
            }
            break;
            
        case 'edit':
            if (!hasPermission('roles', 'allow_edit')) {
                showMessage('danger', 'ليس لديك صلاحية لتعديل الأدوار');
                header('Location: roles.php');
                exit;
            }
            
            $role_name = trim($_POST['role_name'] ?? '');
            $role_name_ar = trim($_POST['role_name_ar'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $description_ar = trim($_POST['description_ar'] ?? '');
            $priority_level = intval($_POST['priority_level'] ?? 0);
            $is_system = isset($_POST['is_system']) ? 1 : 0;
            
            if (empty($role_name) || empty($role_name_ar)) {
                showMessage('danger', 'الرجاء إدخال جميع البيانات المطلوبة');
                header('Location: roles.php?action=edit&id=' . $roleId);
                exit;
            }
            
            try {
                // الحصول على البيانات القديمة للتسجيل
                $oldStmt = $pdo->prepare("SELECT * FROM roles WHERE id = ?");
                $oldStmt->execute([$roleId]);
                $oldData = $oldStmt->fetch(PDO::FETCH_ASSOC);
                
                $stmt = $pdo->prepare("
                    UPDATE roles SET
                        role_name = ?,
                        role_name_ar = ?,
                        description = ?,
                        description_ar = ?,
                        priority_level = ?,
                        is_system = ?,
                        updated_at = NOW(),
                        updated_by = ?
                    WHERE id = ? AND is_system = 0
                ");
                $result = $stmt->execute([
                    $role_name,
                    $role_name_ar,
                    $description,
                    $description_ar,
                    $priority_level,
                    $is_system,
                    $_SESSION['user_id'],
                    $roleId
                ]);
                
                if ($result) {
                    // تسجيل العملية في سجل التدقيق
                    logAudit($pdo, 'UPDATE', 'roles', $roleId, $oldData, [
                        'role_name' => $role_name,
                        'role_name_ar' => $role_name_ar,
                        'description' => $description,
                        'description_ar' => $description_ar,
                        'priority_level' => $priority_level,
                        'is_system' => $is_system
                    ]);
                    
                    showMessage('success', 'تم تحديث الدور بنجاح');
                } else {
                    showMessage('warning', 'لا يمكن تعديل الأدوار النظامية');
                }
                
                header('Location: roles.php');
                exit;
                
            } catch (Exception $e) {
                showMessage('danger', 'حدث خطأ: ');
                header('Location: roles.php?action=edit&id=' . $roleId);
                exit;
            }
            break;
            
        case 'delete':
            if (!hasPermission('roles', 'allow_delete')) {
                showMessage('danger', 'ليس لديك صلاحية لحذف الأدوار');
                header('Location: roles.php');
                exit;
            }
            
            try {
                // التحقق من أن الدور ليس نظامي
                $checkStmt = $pdo->prepare("SELECT is_system FROM roles WHERE id = ?");
                $checkStmt->execute([$roleId]);
                $role = $checkStmt->fetch();
                
                if ($role && $role['is_system'] == 1) {
                    showMessage('warning', 'لا يمكن حذف الأدوار النظامية');
                    header('Location: roles.php');
                    exit;
                }
                
                // التحقق من عدم وجود مستخدمين مرتبطين بهذا الدور
                $userStmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role_id = ?");
                $userStmt->execute([$roleId]);
                $userCount = $userStmt->fetchColumn();
                
                if ($userCount > 0) {
                    showMessage('warning', 'لا يمكن حذف الدور لأنه مرتبط بـ ' . $userCount . ' مستخدم');
                    header('Location: roles.php');
                    exit;
                }
                
                // الحصول على البيانات القديمة للتسجيل
                $oldStmt = $pdo->prepare("SELECT * FROM roles WHERE id = ?");
                $oldStmt->execute([$roleId]);
                $oldData = $oldStmt->fetch(PDO::FETCH_ASSOC);
                
                // حذف صلاحيات الدور أولاً
                $permStmt = $pdo->prepare("DELETE FROM role_permissions WHERE role_id = ?");
                $permStmt->execute([$roleId]);
                
                // حذف الدور
                $stmt = $pdo->prepare("DELETE FROM roles WHERE id = ? AND is_system = 0");
                $result = $stmt->execute([$roleId]);
                
                if ($result) {
                    // تسجيل العملية في سجل التدقيق
                    logAudit($pdo, 'DELETE', 'roles', $roleId, $oldData, null);
                    showMessage('success', 'تم حذف الدور بنجاح');
                } else {
                    showMessage('warning', 'لا يمكن حذف الأدوار النظامية');
                }
                
                header('Location: roles.php');
                exit;
                
            } catch (Exception $e) {
                showMessage('danger', 'حدث خطأ: ');
                header('Location: roles.php');
                exit;
            }
            break;
    }
}

// عرض قائمة الأدوار
function showRolesList() {
    global $pdo;
    ?>
    <!DOCTYPE html>
    <html lang="ar" dir="rtl">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>إدارة الأدوار</title>
        <link href="../../assets/css/bootstrap.min.css" rel="stylesheet">
        <link href="../../assets/css/all.min.css" rel="stylesheet">
        <link href="../../assets/css/custom.css" rel="stylesheet">
        
        <style>
            
            .main-wrapper {
                display: flex;
                min-height: 100vh;
            }
            
            .content-wrapper {
                flex: 1;
                padding: 20px;
            }
            
            .dashboard-card {
                border: none;
                border-radius: 15px;
                box-shadow: 0 4px 15px rgba(0, 0, 0, 0.1);
                transition: all 0.3s ease;
                margin-bottom: 20px;
            }
            
            .card-header-custom {
                background: linear-gradient(135deg, var(--primary-color), #2980b9);
                color: white;
                border-radius: 15px 15px 0 0 !important;
                padding: 15px 20px;
                border: none;
            }
            
            .card-header-custom h5 {
                margin: 0;
                font-weight: 600;
            }
            
            .role-card {
                background: var(--card-bg);
                border-radius: 12px;
                padding: 20px;
                margin-bottom: 20px;
                transition: all 0.3s ease;
                border: 1px solid var(--border);
                position: relative;
                overflow: hidden;
            }
            
            .role-card:hover {
                transform: translateY(-5px);
                box-shadow: 0 8px 25px rgba(0,0,0,0.1);
            }
            
            .role-card.system-role {
                border-right: 4px solid var(--warning-color);
            }
            
            .role-icon {
                width: 60px;
                height: 60px;
                border-radius: 12px;
                background: linear-gradient(135deg, var(--primary-color), #2980b9);
                display: flex;
                align-items: center;
                justify-content: center;
                color: white;
                font-size: 1.8rem;
            }
            
            .role-name {
                font-size: 1.2rem;
                font-weight: 600;
                color: var(--dark-color);
                margin-bottom: 5px;
            }
            
            .role-key {
                font-size: 0.85rem;
                color: #6c757d;
                font-family: monospace;
            }
            
            .role-description {
                font-size: 0.9rem;
                color: #6c757d;
                margin-top: 10px;
            }
            
            .role-stats {
                display: flex;
                gap: 15px;
                margin-top: 15px;
                padding-top: 15px;
                border-top: 1px solid #e9ecef;
                font-size: 0.8rem;
            }
            
            .role-stats span {
                color: #6c757d;
            }
            
            .role-stats i {
                margin-left: 5px;
                color: var(--primary-color);
            }
            
            .system-badge {
                font-size: 0.7rem;
                padding: 3px 8px;
                border-radius: 20px;
                background: linear-gradient(135deg, #f39c12, #e67e22);
                color: white;
            }
            
            .btn-primary {
                background: linear-gradient(135deg, var(--primary-color), #2980b9);
                border: none;
                padding: 8px 20px;
                border-radius: 10px;
                font-weight: 600;
            }
            
            .btn-primary:hover {
                transform: translateY(-2px);
                box-shadow: 0 5px 15px rgba(52, 152, 219, 0.3);
            }
            
            .btn-outline-secondary {
                border: 2px solid #e9ecef;
                color: var(--dark-color);
                padding: 8px 20px;
                border-radius: 10px;
            }
            
            .btn-outline-secondary:hover {
                background-color: #e9ecef;
                border-color: #e9ecef;
            }
            
            .btn-outline-danger {
                border: 2px solid #e9ecef;
                color: var(--danger-color);
                padding: 5px 15px;
                border-radius: 8px;
                font-size: 0.85rem;
            }
            
            .btn-outline-danger:hover {
                background-color: var(--danger-color);
                border-color: var(--danger-color);
                color: white;
            }
            
            .btn-sm {
                padding: 5px 15px;
                font-size: 0.85rem;
            }
            
            .action-buttons {
                display: flex;
                gap: 8px;
            }
            
            .empty-state {
                text-align: center;
                padding: 60px 20px;
                color: #6c757d;
            }
            
            .empty-state i {
                font-size: 5rem;
                margin-bottom: 20px;
                opacity: 0.3;
            }
            
            .empty-state h4 {
                margin-bottom: 10px;
                color: var(--dark-color);
            }
            
            @media (max-width: 768px) {
                .role-card {
                    text-align: center;
                }
                
                .role-icon {
                    margin: 0 auto 15px auto;
                }
                
                .action-buttons {
                    justify-content: center;
                    margin-top: 15px;
                }
                
                .role-stats {
                    justify-content: center;
                }
            }
        </style>
    </head>
    <body>
        <?php include '../../includes/header.php'; ?>

            <div class="content-wrapper">
                <!-- عنوان الصفحة -->
                <div class="d-flex justify-content-between align-items-center mb-4">
                    <div>
                        <h2 class="mb-2">
                            <i class="fas fa-users-cog text-primary me-2"></i>إدارة الأدوار
                        </h2>
                        <p class="text-muted mb-0">
                            إدارة أدوار المستخدمين وصلاحياتهم في النظام
                        </p>
                    </div>
                    <?php if (hasPermission('roles', 'allow_add')): ?>
                    <a href="roles.php?action=add" class="btn btn-primary btn-lg">
                        <i class="fas fa-plus me-2"></i>إضافة دور جديد
                    </a>
                    <?php endif; ?>
                </div>

                <?php echo displaySessionMessages(); ?>

                <!-- قائمة الأدوار -->
                <div class="dashboard-card card-item">
                    <div class="card-header-custom card-item-header">
                        <h5 class="mb-0">
                            <i class="fas fa-list me-2"></i>الأدوار المتاحة
                        </h5>
                    </div>
                    <div class="card-body">
                        <?php
                        $stmt = $pdo->prepare("
                            SELECT r.*, 
                                   COUNT(DISTINCT u.id) as user_count,
                                   COUNT(DISTINCT rp.id) as permissions_count
                            FROM roles r
                            LEFT JOIN users u ON r.id = u.role_id
                            LEFT JOIN role_permissions rp ON r.id = rp.role_id
                            GROUP BY r.id
                            ORDER BY r.priority_level DESC, r.role_name
                        ");
                        $stmt->execute();
                        $roles = $stmt->fetchAll();
                        ?>
                        
                        <?php if (empty($roles)): ?>
                        <div class="empty-state">
                            <i class="fas fa-users-slash"></i>
                            <h4>لا توجد أدوار</h4>
                            <p class="text-muted">لم يتم إضافة أي أدوار في النظام بعد.</p>
                            <?php if (hasPermission('roles', 'allow_add')): ?>
                            <a href="roles.php?action=add" class="btn btn-primary">
                                <i class="fas fa-plus me-2"></i>إضافة أول دور
                            </a>
                            <?php endif; ?>
                        </div>
                        <?php else: ?>
                        <div class="row">
                            <?php foreach ($roles as $role): ?>
                            <div class="col-md-6 col-lg-4">
                                <div class="role-card card-item <?php echo $role['is_system'] ? 'system-role' : ''; ?>">
                                    <div class="d-flex align-items-start justify-content-between">
                                        <div class="d-flex align-items-start">
                                            <div class="role-icon">
                                                <i class="fas <?php echo getRoleIcon($role['role_key']); ?>"></i>
                                            </div>
                                            <div class="ms-3">
                                                <div class="role-name">
                                                    <?php echo htmlspecialchars($role['role_name_ar']); ?>
                                                    <?php if ($role['is_system']): ?>
                                                    <span class="system-badge ms-2">نظامي</span>
                                                    <?php endif; ?>
                                                </div>
                                                <div class="role-key">
                                                    <i class="fas fa-tag me-1"></i>
                                                    <?php echo htmlspecialchars($role['role_key']); ?>
                                                </div>
                                                <div class="role-description">
                                                    <?php echo htmlspecialchars($role['description_ar'] ?? $role['description'] ?? 'لا يوجد وصف'); ?>
                                                </div>
                                                <div class="role-stats">
                                                    <span>
                                                        <i class="fas fa-users"></i>
                                                        <?php echo $role['user_count']; ?> مستخدم
                                                    </span>
                                                    <span>
                                                        <i class="fas fa-key"></i>
                                                        <?php echo $role['permissions_count']; ?> صلاحية
                                                    </span>
                                                    <span>
                                                        <i class="fas fa-chart-line"></i>
                                                        الأولوية: <?php echo $role['priority_level']; ?>
                                                    </span>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="action-buttons">
                                            <?php if (hasPermission('roles', 'allow_edit')): ?>
                                            <a href="roles.php?action=edit&id=<?php echo $role['id']; ?>" 
                                               class="btn btn-sm btn-outline-primary" title="تعديل">
                                                <i class="fas fa-edit"></i>
                                            </a>
                                            <?php endif; ?>
                                            
                                            <a href="../role_permissions/role_permissions.php?action=edit&id=<?php echo $role['id']; ?>" 
                                               class="btn btn-sm btn-outline-info" title="صلاحيات الدور">
                                                <i class="fas fa-shield-alt"></i>
                                            </a>
                                            
                                            <?php if (hasPermission('roles', 'allow_delete') && !$role['is_system'] && $role['user_count'] == 0): ?>
                                            <button type="button" class="btn btn-sm btn-outline-danger" 
                                                    onclick="confirmDelete(<?php echo $role['id']; ?>, '<?php echo htmlspecialchars($role['role_name_ar']); ?>')"
                                                    title="حذف">
                                                <i class="fas fa-trash"></i>
                                            </button>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>


        <script>
        function confirmDelete(roleId, roleName) {
            if (confirm('هل أنت متأكد من حذف الدور "' + roleName + '"؟\n\nملاحظة: لا يمكن حذف الأدوار التي تحتوي على مستخدمين مرتبطين بها.')) {
                window.location.href = 'roles.php?action=delete&id=' + roleId;
            }
        }
        </script>
    </body>
    </html>
    <?php
}

// دالة للحصول على أيقونة الدور
function getRoleIcon($roleKey) {
    $icons = [
        'super_admin' => 'fa-crown',
        'admin' => 'fa-user-shield',
        'doctor' => 'fa-user-md',
        'nurse' => 'fa-user-nurse',
        'receptionist' => 'fa-user-tie',
        'accountant' => 'fa-calculator',
        'lab_manager' => 'fa-microscope',
        'lab_tech' => 'fa-flask',
        'inventory_manager' => 'fa-boxes',
        'patient_coordinator' => 'fa-handshake'
    ];
    
    return $icons[$roleKey] ?? 'fa-user';
}

// عرض نموذج إضافة دور جديد
function showAddForm() {
    global $pdo;
    
    if (!hasPermission('roles', 'allow_add')) {
        echo '<div class="alert alert-danger">ليس لديك صلاحية لإضافة أدوار جديدة</div>';
        return;
    }
    ?>
    <!DOCTYPE html>
    <html lang="ar" dir="rtl">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>إضافة دور جديد - مركز بي للتجميل و طب الاسنان</title>
        <link href="../../assets/css/bootstrap.min.css" rel="stylesheet">
        <link href="../../assets/css/all.min.css" rel="stylesheet">
        <link href="../../assets/css/custom.css" rel="stylesheet">
        <style>
            
            .main-wrapper {
                display: flex;
                min-height: 100vh;
            }
            
            .content-wrapper {
                flex: 1;
                padding: 20px;
            }
            
            .page-header {
                background: var(--card-bg);
                border-radius: 20px;
                padding: 25px;
                margin-bottom: 25px;
                box-shadow: 0 2px 10px rgba(0,0,0,0.05);
            }
            
            .form-card {
                background: var(--card-bg);
                border-radius: 20px;
                border: none;
                box-shadow: 0 4px 20px rgba(0,0,0,0.08);
                overflow: hidden;
                margin-bottom: 25px;
            }
            
            .form-card .card-header {
                background: linear-gradient(135deg, var(--primary-color), #2980b9);
                color: white;
                border: none;
                padding: 18px 25px;
                font-weight: 600;
            }
            
            .form-card .card-header i {
                margin-left: 10px;
                font-size: 1.2rem;
            }
            
            .form-card .card-body {
                padding: 25px;
            }
            
            .form-label {
                font-weight: 600;
                color: var(--dark-color);
                margin-bottom: 8px;
            }
            
            .form-control, .form-select {
                border: 2px solid #e9ecef;
                border-radius: 12px;
                padding: 10px 15px;
                transition: all 0.3s;
            }
            
            .form-control:focus, .form-select:focus {
                border-color: var(--primary-color);
                box-shadow: 0 0 0 0.2rem rgba(52, 152, 219, 0.15);
            }
            
            .btn-primary {
                background: linear-gradient(135deg, var(--primary-color), #2980b9);
                border: none;
                padding: 12px 30px;
                border-radius: 10px;
                font-weight: 600;
            }
            
            .btn-primary:hover {
                transform: translateY(-2px);
                box-shadow: 0 5px 15px rgba(52, 152, 219, 0.3);
            }
            
            .btn-outline-secondary {
                border: 2px solid #e9ecef;
                color: var(--dark-color);
                padding: 10px 25px;
                border-radius: 10px;
            }
            
            .btn-outline-secondary:hover {
                background-color: #e9ecef;
                border-color: #e9ecef;
            }
            
            .help-text {
                font-size: 0.8rem;
                color: #6c757d;
                margin-top: 5px;
            }
            
            @media (max-width: 768px) {
                .content-wrapper {
                    padding: 10px;
                }
                
                .form-card .card-body {
                    padding: 15px;
                }
            }
        </style>
    </head>
    <body>
        <?php include '../../includes/header.php'; ?>

            <div class="content-wrapper">
                <!-- رسائل التنبيه -->
                <?php echo displaySessionMessages(); ?>

                <!-- عنوان الصفحة -->
                <div class="page-header">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h2 class="mb-2">
                                <i class="fas fa-plus-circle text-primary me-2"></i>إضافة دور جديد
                            </h2>
                            <p class="text-muted mb-0">
                                إنشاء دور جديد في النظام وتحديد صلاحياته لاحقاً
                            </p>
                        </div>
                        <a href="roles.php" class="btn btn-outline-secondary">
                            <i class="fas fa-arrow-right me-2"></i>
                            العودة للقائمة
                        </a>
                    </div>
                </div>

                <!-- نموذج إضافة دور -->
                <div class="form-card role-card card-item">
                    <div class="card-item-header">
                        <i class="fas fa-info-circle ms-2"></i>
                        معلومات الدور الأساسية
                    </div>
                    <div class="card-item-body">
                        <form method="POST" action="roles.php?action=add">
                            <div class="row">
                                <div class="col-md-6 mb-4">
                                    <label for="role_name" class="form-label">
                                        <i class="fas fa-tag text-primary me-2"></i>
                                        اسم الدور (بالإنجليزية) <span class="text-danger">*</span>
                                    </label>
                                    <input type="text" class="form-control" id="role_name" name="role_name" 
                                           placeholder="مثال: Doctor" required>
                                    <div class="help-text">يستخدم للعرض في الواجهات الإنجليزية</div>
                                </div>
                                
                                <div class="col-md-6 mb-4">
                                    <label for="role_name_ar" class="form-label">
                                        <i class="fas fa-tag text-primary me-2"></i>
                                        اسم الدور (بالعربية) <span class="text-danger">*</span>
                                    </label>
                                    <input type="text" class="form-control" id="role_name_ar" name="role_name_ar" 
                                           placeholder="مثال: طبيب" required>
                                    <div class="help-text">يستخدم للعرض في الواجهات العربية</div>
                                </div>
                                
                                <div class="col-md-6 mb-4">
                                    <label for="role_key" class="form-label">
                                        <i class="fas fa-key text-primary me-2"></i>
                                        المفتاح البرمجي <span class="text-danger">*</span>
                                    </label>
                                    <input type="text" class="form-control" id="role_key" name="role_key" 
                                           placeholder="مثال: doctor" required>
                                    <div class="help-text">مفتاح فريد يستخدم في الكود (أحرف إنجليزية صغيرة وشرطة سفلية فقط)</div>
                                </div>
                                
                                <div class="col-md-6 mb-4">
                                    <label for="priority_level" class="form-label">
                                        <i class="fas fa-chart-line text-primary me-2"></i>
                                        مستوى الأولوية
                                    </label>
                                    <input type="number" class="form-control" id="priority_level" name="priority_level" 
                                           value="0" min="0" max="100">
                                    <div class="help-text">كلما زاد الرقم، زادت الأولوية (يؤثر على ترتيب العرض)</div>
                                </div>
                                
                                <div class="col-md-12 mb-4">
                                    <div class="form-check">
                                        <input type="checkbox" class="form-check-input" id="is_system" name="is_system" value="1">
                                        <label class="form-check-label" for="is_system">
                                            <i class="fas fa-shield-alt text-warning me-2"></i>
                                            دور نظامي (لا يمكن حذفه)
                                        </label>
                                        <div class="help-text">الأدوار النظامية لا يمكن حذفها أو تعديل مفتاحها البرمجي</div>
                                    </div>
                                </div>
                                
                                <div class="col-md-6 mb-4">
                                    <label for="description" class="form-label">
                                        <i class="fas fa-align-left text-primary me-2"></i>
                                        وصف الدور (بالإنجليزية)
                                    </label>
                                    <textarea class="form-control" id="description" name="description" rows="3" 
                                              placeholder="وصف مختصر للدور بالإنجليزية"></textarea>
                                </div>
                                
                                <div class="col-md-6 mb-4">
                                    <label for="description_ar" class="form-label">
                                        <i class="fas fa-align-right text-primary me-2"></i>
                                        وصف الدور (بالعربية)
                                    </label>
                                    <textarea class="form-control" id="description_ar" name="description_ar" rows="3" 
                                              placeholder="وصف مختصر للدور بالعربية"></textarea>
                                </div>
                            </div>
                            
                            <div class="d-flex justify-content-end">
                                <button type="submit" class="btn btn-primary btn-lg px-5">
                                    <i class="fas fa-save me-2"></i>
                                    إضافة الدور
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        <script src="../../assets/js/jquery-3.7.1.min.js"></script>
        <script src="../../assets/js/bootstrap.bundle.min.js"></script>
        <script>
        // تحويل النص إلى مفتاح برمجي تلقائياً
        $('#role_name_ar').on('input', function() {
            if ($('#role_key').val() === '') {
                var val = $(this).val();
                var key = val.toLowerCase()
                    .replace(/[^\u0621-\u064A\u0660-\u0669a-zA-Z0-9\s]/g, '')
                    .replace(/\s+/g, '_')
                    .replace(/[_\s]+$/, '');
                $('#role_key').val(key);
            }
        });
        </script>
    </body>
    </html>
    <?php
}

// عرض نموذج تعديل دور
function showEditForm($roleId) {
    global $pdo;
    
    if (!hasPermission('roles', 'allow_edit')) {
        echo '<div class="alert alert-danger">ليس لديك صلاحية لتعديل الأدوار</div>';
        return;
    }
    
    // الحصول على بيانات الدور
    $stmt = $pdo->prepare("SELECT * FROM roles WHERE id = ?");
    $stmt->execute([$roleId]);
    $role = $stmt->fetch();
    
    if (!$role) {
        echo '';//'<div class="alert alert-danger">الدور غير موجود</div>';
        return;
    }
    ?>
    <!DOCTYPE html>
    <html lang="ar" dir="rtl">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>تعديل دور - <?php echo htmlspecialchars($role['role_name_ar']); ?> - مركز بي للتجميل و طب الاسنان</title>
        <link href="../../assets/css/bootstrap.min.css" rel="stylesheet">
        <link href="../../assets/css/all.min.css" rel="stylesheet">
        <link href="../../assets/css/custom.css" rel="stylesheet">
        <style>
            
            .main-wrapper {
                display: flex;
                min-height: 100vh;
            }
            
            .content-wrapper {
                flex: 1;
                padding: 20px;
            }
            
            .page-header {
                background: var(--card-bg);
                border-radius: 20px;
                padding: 25px;
                margin-bottom: 25px;
                box-shadow: 0 2px 10px rgba(10, 3, 3, 0.62);
            }
            
            .form-card {
                background: var(--card-bg);
                border-radius: 20px;
                border: none;
                box-shadow: 0 4px 20px rgba(0,0,0,0.08);
                overflow: hidden;
                margin-bottom: 25px;
            }
            
            .form-card .card-header {
                background: linear-gradient(135deg, var(--primary-color), #2980b9);
                color: white;
                border: none;
                padding: 18px 25px;
                font-weight: 600;
            }
            
            .form-card .card-header i {
                margin-left: 10px;
                font-size: 1.2rem;
            }
            
            .form-card .card-body {
                padding: 25px;
            }
            
            .form-label {
                font-weight: 600;
                color: var(--dark-color);
                margin-bottom: 8px;
            }
            
            .form-control, .form-select {
                border: 2px solid #e9ecef;
                border-radius: 12px;
                padding: 10px 15px;
                transition: all 0.3s;
            }
            
            .form-control:focus, .form-select:focus {
                border-color: var(--primary-color);
                box-shadow: 0 0 0 0.2rem rgba(52, 152, 219, 0.15);
            }
            
            .btn-primary {
                background: linear-gradient(135deg, var(--primary-color), #2980b9);
                border: none;
                padding: 12px 30px;
                border-radius: 10px;
                font-weight: 600;
            }
            
            .btn-primary:hover {
                transform: translateY(-2px);
                box-shadow: 0 5px 15px rgba(52, 152, 219, 0.3);
            }
            
            .btn-outline-secondary {
                border: 2px solid #e9ecef;
                color: var(--dark-color);
                padding: 10px 25px;
                border-radius: 10px;
            }
            
            .btn-outline-secondary:hover {
                background-color: #e9ecef;
                border-color: #e9ecef;
            }
            
            .help-text {
                font-size: 0.8rem;
                color: #6c757d;
                margin-top: 5px;
            }
            
            .info-badge {
                background: #e9ecef;
                padding: 3px 10px;
                border-radius: 20px;
                font-size: 0.8rem;
                color: var(--dark-color);
            }
            
            @media (max-width: 768px) {
                .content-wrapper {
                    padding: 10px;
                }
                
                .form-card .card-body {
                    padding: 15px;
                }
            }
        </style>
    </head>
    <body>
        <?php include '../../includes/header.php'; ?>

            <div class="content-wrapper">
                <!-- رسائل التنبيه -->
                <?php echo displaySessionMessages(); ?>

                <!-- عنوان الصفحة -->
                <div class="page-headerss">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h2 class="mb-2">
                                <i class="fas fa-edit text-primary me-2"></i>
                                تعديل الدور: <?php echo htmlspecialchars($role['role_name_ar']); ?>
                            </h2>
                            <p class="text-muted mb-0">
                                <i class="fas fa-tag me-1"></i>
                                المفتاح: <code><?php echo htmlspecialchars($role['role_key']); ?></code>
                                <?php if ($role['is_system']): ?>
                                <span class="info-badge ms-2">
                                    <i class="fas fa-shield-alt me-1"></i>دور نظامي
                                </span>
                                <?php endif; ?>
                            </p>
                        </div>
                        <div>
                            <a href="roles.php" class="btn btn-outline-secondary me-2">
                                <i class="fas fa-arrow-right me-2"></i>
                                العودة للقائمة
                            </a>
                            <a href="../role_permissions/role_permissions.php?action=edit&id=<?php echo $roleId; ?>" class="btn btn-outline-primary">
                                <i class="fas fa-shield-alt me-2"></i>
                                إدارة صلاحيات الدور
                            </a>
                        </div>
                    </div>
                </div>

                <!-- نموذج تعديل دور -->
                <div class="form-card role-card card-item">
                    <div class="card-item-header">
                        <i class="fas fa-edit ms-2"></i>
                        معلومات الدور الأساسية
                    </div>
                    <div class="card-item-body">
                        <form method="POST" action="roles.php?action=edit&id=<?php echo $roleId; ?>">
                            <div class="row">
                                <div class="col-md-6 mb-4">
                                    <label for="role_name" class="form-label">
                                        <i class="fas fa-tag text-primary me-2"></i>
                                        اسم الدور (بالإنجليزية) <span class="text-danger">*</span>
                                    </label>
                                    <input type="text" class="form-control" id="role_name" name="role_name" 
                                           value="<?php echo htmlspecialchars($role['role_name']); ?>" required>
                                </div>
                                
                                <div class="col-md-6 mb-4">
                                    <label for="role_name_ar" class="form-label">
                                        <i class="fas fa-tag text-primary me-2"></i>
                                        اسم الدور (بالعربية) <span class="text-danger">*</span>
                                    </label>
                                    <input type="text" class="form-control" id="role_name_ar" name="role_name_ar" 
                                           value="<?php echo htmlspecialchars($role['role_name_ar']); ?>" required>
                                </div>
                                
                                <?php if (!$role['is_system']): ?>
                                <div class="col-md-6 mb-4">
                                    <label for="priority_level" class="form-label">
                                        <i class="fas fa-chart-line text-primary me-2"></i>
                                        مستوى الأولوية
                                    </label>
                                    <input type="number" class="form-control" id="priority_level" name="priority_level" 
                                           value="<?php echo $role['priority_level']; ?>" min="0" max="100">
                                </div>
                                <?php else: ?>
                                <input type="hidden" name="priority_level" value="<?php echo $role['priority_level']; ?>">
                                <div class="col-md-6 mb-4">
                                    <label class="form-label">
                                        <i class="fas fa-chart-line text-primary me-2"></i>
                                        مستوى الأولوية
                                    </label>
                                    <div class="form-control-plaintext">
                                        <?php echo $role['priority_level']; ?>
                                        <span class="help-text d-block">لا يمكن تعديل مستوى أولوية الدور النظامي</span>
                                    </div>
                                </div>
                                <?php endif; ?>
                                
                                <div class="col-md-12 mb-4">
                                    <div class="form-check">
                                        <input type="checkbox" class="form-check-input" id="is_system" name="is_system" value="1"
                                               <?php echo $role['is_system'] ? 'checked disabled' : ''; ?>>
                                        <label class="form-check-label" for="is_system">
                                            <i class="fas fa-shield-alt text-warning me-2"></i>
                                            دور نظامي (لا يمكن حذفه)
                                        </label>
                                        <?php if ($role['is_system']): ?>
                                        <div class="help-text">هذا دور نظامي ولا يمكن تغيير هذه الخاصية</div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                
                                <div class="col-md-6 mb-4">
                                    <label for="description" class="form-label">
                                        <i class="fas fa-align-left text-primary me-2"></i>
                                        وصف الدور (بالإنجليزية)
                                    </label>
                                    <textarea class="form-control" id="description" name="description" rows="3"><?php echo htmlspecialchars($role['description'] ?? ''); ?></textarea>
                                </div>
                                
                                <div class="col-md-6 mb-4">
                                    <label for="description_ar" class="form-label">
                                        <i class="fas fa-align-right text-primary me-2"></i>
                                        وصف الدور (بالعربية)
                                    </label>
                                    <textarea class="form-control" id="description_ar" name="description_ar" rows="3"><?php echo htmlspecialchars($role['description_ar'] ?? ''); ?></textarea>
                                </div>
                            </div>
                            
                            <div class="d-flex justify-content-end">
                                <button type="submit" class="btn btn-primary btn-lg px-5">
                                    <i class="fas fa-save me-2"></i>
                                    حفظ التغييرات
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>


    </body>
    </html>
    <?php
}

// تنفيذ الدالة المناسبة حسب الإجراء
switch ($action) {
    case 'add':
        showAddForm();
        break;
    case 'edit':
        showEditForm($roleId);
        break;
    default:
        showRolesList();
        break;
}
?>

<?php 
include '../../includes/footer.php'; ?>