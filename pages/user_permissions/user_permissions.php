<?php
// pages/user_permissions/user_permissions.php - إدارة صلاحيات المستخدمين
require_once '../../config/config.php';

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    echo "<script>window.location.href = '../../auth/login.php';</script>";
    exit;
}

// التحقق من الصلاحيات
if (!hasPermission('user_permissions', 'allow_view')) {
    echo "<script>window.location.href = '../../unauthorized.php';</script>";
    exit;
}

// معالجة الإجراءات
$action = $_GET['action'] ?? 'list';
$userId = $_GET['id'] ?? 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    handlePermissionSubmission($pdo, $action, $userId);
}

function handlePermissionSubmission($pdo, $action, $userId) {
    switch ($action) {
        case 'update':
            if (!hasPermission('user_permissions', 'allow_edit')) {
                showMessage('danger', 'ليس لديك صلاحية لتعديل صلاحيات المستخدمين');
                header('Location: user_permissions.php');
                exit;
            }
            
            $permissions = $_POST['permissions'] ?? [];
            
            try {
                $pdo->beginTransaction();
                
                // حذف الصلاحيات الحالية للمستخدم
                $deleteStmt = $pdo->prepare("DELETE FROM user_permissions WHERE user_id = ?");
                $deleteStmt->execute([$userId]);
                
                // إضافة الصلاحيات الجديدة
                foreach ($permissions as $moduleId => $perms) {
                    $stmt = $pdo->prepare("
                        INSERT INTO user_permissions (
                            user_id, module_id, allow_view, allow_add, allow_edit,
                            allow_delete, allow_export, allow_print, statistics,
                            manage, cancel, allow_approve, allow_verify,
                            created_at, created_by, is_active
                        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, 1)
                    ");
                    $stmt->execute([
                        $userId,
                        $moduleId,
                        $perms['allow_view'] ?? 0,
                        $perms['allow_add'] ?? 0,
                        $perms['allow_edit'] ?? 0,
                        $perms['allow_delete'] ?? 0,
                        $perms['allow_export'] ?? 0,
                        $perms['allow_print'] ?? 0,
                        $perms['statistics'] ?? 0,
                        $perms['manage'] ?? 0,
                        $perms['cancel'] ?? 0,
                        $perms['allow_approve'] ?? 0,
                        $perms['allow_verify'] ?? 0,
                        $_SESSION['user_id']
                    ]);
                }
                
                $pdo->commit();
                
                // تحديث الصلاحيات الفعلية للمستخدم
                if (class_exists('Permissions')) {
                    $permObj = new Permissions($pdo);
                    $permObj->refreshUserPermissions($userId);
                }
                
                showMessage('success', 'تم تحديث صلاحيات المستخدم بنجاح');
                
            } catch (Exception $e) {
                $pdo->rollBack();
                showMessage('danger', 'حدث خطأ: ');
            }
            
            header('Location: user_permissions.php?action=edit&id=' . $userId);
            exit;
            break;
            
        case 'copy_from_role':
            if (!hasPermission('user_permissions', 'allow_edit')) {
                showMessage('danger', 'ليس لديك صلاحية لتعديل صلاحيات المستخدمين');
                header('Location: user_permissions.php');
                exit;
            }
            
            $roleId = $_POST['role_id'] ?? 0;
            
            try {
                $pdo->beginTransaction();
                
                // حذف الصلاحيات الحالية للمستخدم
                $stmt = $pdo->prepare("DELETE FROM user_permissions WHERE user_id = ?");
                $stmt->execute([$userId]);
                
                // نسخ الصلاحيات من الدور
                $stmt = $pdo->prepare("
                    INSERT INTO user_permissions (
                        user_id, module_id, allow_view, allow_add, allow_edit,
                        allow_delete, allow_export, allow_print, statistics,
                        manage, cancel, allow_approve, allow_verify,
                        created_at, created_by, is_active
                    )
                    SELECT ?, module_id, allow_view, allow_add, allow_edit,
                           allow_delete, allow_export, allow_print, statistics,
                           manage, cancel, allow_approve, allow_verify,
                           NOW(), ?, 1
                    FROM role_permissions
                    WHERE role_id = ? AND is_active = 1
                ");
                $stmt->execute([$userId, $_SESSION['user_id'], $roleId]);
                
                $pdo->commit();
                
                // تحديث الصلاحيات الفعلية للمستخدم
                if (class_exists('Permissions')) {
                    $permObj = new Permissions($pdo);
                    $permObj->refreshUserPermissions($userId);
                }
                
                showMessage('success', 'تم نسخ صلاحيات الدور بنجاح للمستخدم');
                
            } catch (Exception $e) {
                $pdo->rollBack();
                showMessage('danger', 'حدث خطأ: ');
            }
            
            header('Location: user_permissions.php?action=edit&id=' . $userId);
            exit;
            break;
            
        case 'reset':
            if (!hasPermission('user_permissions', 'allow_delete')) {
                showMessage('danger', 'ليس لديك صلاحية لإعادة تعيين صلاحيات المستخدمين');
                header('Location: user_permissions.php');
                exit;
            }
            
            try {
                $pdo->beginTransaction();
                
                $stmt = $pdo->prepare("DELETE FROM user_permissions WHERE user_id = ?");
                $stmt->execute([$userId]);
                
                $pdo->commit();
                
                if (class_exists('Permissions')) {
                    $permObj = new Permissions($pdo);
                    $permObj->refreshUserPermissions($userId);
                }
                
                showMessage('success', 'تم إعادة تعيين صلاحيات المستخدم بنجاح');
                
            } catch (Exception $e) {
                $pdo->rollBack();
                showMessage('danger', 'حدث خطأ: ');
            }
            
            header('Location: user_permissions.php?action=edit&id=' . $userId);
            exit;
            break;
    }
}

// جلب الوحدات الرئيسية فقط (الآباء)
function getParentModulesOnly($pdo) {
    try {
        $stmt = $pdo->query("
            SELECT id, module_name, module_name_ar, sort_order, is_active, icon, module_key
            FROM modules 
            WHERE (parent_id IS NULL OR parent_id = 0) AND is_active = 1
            ORDER BY sort_order ASC
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }
}

// جلب الوحدات الفرعية لوحدة أب معينة
function getChildModulesByParent($pdo, $parentId) {
    try {
        $stmt = $pdo->prepare("
            SELECT id, module_name, module_name_ar, module_key, icon, route, sort_order, is_active
            FROM modules 
            WHERE parent_id = ? AND is_active = 1
            ORDER BY sort_order ASC
        ");
        $stmt->execute([$parentId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }
}

// الحصول على صلاحيات المستخدم لوحدة معينة
function getUserModulePermissions($pdo, $userId, $moduleId) {
    try {
        $stmt = $pdo->prepare("
            SELECT allow_view, allow_add, allow_edit, allow_delete,
                   allow_export, allow_print, statistics, manage,
                   cancel, allow_approve, allow_verify
            FROM user_permissions 
            WHERE user_id = ? AND module_id = ? AND is_active = 1
        ");
        $stmt->execute([$userId, $moduleId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($result) {
            return $result;
        }
        
        return [
            'allow_view' => 0, 'allow_add' => 0, 'allow_edit' => 0, 'allow_delete' => 0,
            'allow_export' => 0, 'allow_print' => 0, 'statistics' => 0, 'manage' => 0,
            'cancel' => 0, 'allow_approve' => 0, 'allow_verify' => 0
        ];
    } catch (PDOException $e) {
        return [
            'allow_view' => 0, 'allow_add' => 0, 'allow_edit' => 0, 'allow_delete' => 0,
            'allow_export' => 0, 'allow_print' => 0, 'statistics' => 0, 'manage' => 0,
            'cancel' => 0, 'allow_approve' => 0, 'allow_verify' => 0
        ];
    }
}

// عرض قائمة المستخدمين
function showUsersList() {
    global $pdo;
    
    $search = $_GET['search'] ?? '';
    $roleFilter = $_GET['role'] ?? '';
    
    $whereConditions = ["u.is_active = 1"];
    $params = [];
    
    if (!empty($search)) {
        $whereConditions[] = "(u.username LIKE ? OR u.full_name LIKE ? OR u.email LIKE ?)";
        $searchTerm = "%$search%";
        $params = array_merge($params, [$searchTerm, $searchTerm, $searchTerm]);
    }
    
    if (!empty($roleFilter)) {
        $whereConditions[] = "u.role_id = ?";
        $params[] = $roleFilter;
    }
    
    $whereClause = implode(' AND ', $whereConditions);
    
    $stmt = $pdo->prepare("
        SELECT u.id, u.username, u.full_name, u.email, u.role_id,
               r.role_name_ar, r.role_key,
               e.profile_photo as emp_photo,
               COUNT(up.id) as custom_permissions_count
        FROM users u
        LEFT JOIN roles r ON u.role_id = r.id
        LEFT JOIN employees e ON u.employee_id = e.id
        LEFT JOIN user_permissions up ON u.id = up.user_id
        WHERE $whereClause
        GROUP BY u.id, u.username, u.full_name, u.email, u.role_id, r.role_name_ar, r.role_key, e.profile_photo
        ORDER BY COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) COLLATE utf8mb4_general_ci ASC, u.username ASC
    ");
    $stmt->execute($params);
    $users = $stmt->fetchAll();
    
    $rolesStmt = $pdo->prepare("SELECT id, role_name_ar FROM roles ORDER BY role_name");
    $rolesStmt->execute();
    $roles = $rolesStmt->fetchAll();
    ?>

    <?php echo displaySessionMessages(); ?>

    <div class="filter-card fade-in-up no-print">
        <form method="GET" class="row g-3 align-items-end">
            <div class="col-md-6">
                <label class="filter-label">بحث</label>
                <input type="text" class="form-control" name="search"
                       placeholder="بحث باسم المستخدم أو البريد الإلكتروني..."
                       value="<?php echo htmlspecialchars($search); ?>">
            </div>
            <div class="col-md-4">
                <label class="filter-label">الدور</label>
                <select class="form-select" name="role">
                    <option value="">جميع الأدوار</option>
                    <?php foreach ($roles as $role): ?>
                    <option value="<?php echo $role['id']; ?>" <?php echo ($roleFilter == $role['id']) ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($role['role_name_ar']); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <button type="submit" class="btn btn-primary-custom w-100"><i class="fas fa-search me-1"></i>بحث</button>
            </div>
        </form>
    </div>

    <?php if (empty($users)): ?>
    <div class="empty-state">
        <i class="fas fa-users-slash"></i>
        <h5>لا توجد مستخدمين</h5>
        <p class="text-muted">لم يتم العثور على مستخدمين مطابقين لمعايير البحث.</p>
    </div>
    <?php else: ?>
    <div class="role-grid">
        <?php foreach ($users as $user): ?>
        <div class="role-card card-item">
            <div class="role-card-header card-item-header">
                <div class="d-flex align-items-center gap-2">
                    <?php $uPhotoUrl = (!empty($user['emp_photo']) && file_exists(__DIR__ . '/../../uploads/employees/' . $user['emp_photo'])) ? BASE_URL . '/uploads/employees/' . rawurlencode($user['emp_photo']) : null; ?>
                    <div class="role-icon-box card-icon-box" <?php echo $uPhotoUrl ? 'style="border-radius:50%;overflow:hidden;padding:0;"' : ''; ?>>
                        <?php if ($uPhotoUrl): ?>
                            <img src="<?php echo $uPhotoUrl; ?>" style="width:100%;height:100%;object-fit:cover;" alt="<?php echo htmlspecialchars($user['full_name'] ?? $user['username']); ?>">
                        <?php else: ?>
                            <i class="bi bi-person-fill"></i>
                        <?php endif; ?>
                    </div>
                    <div>
                        <div class="role-name-text card-title"><?php echo htmlspecialchars($user['full_name'] ?? $user['username']); ?></div>
                        <div class="role-key-text card-subtitle">@<?php echo htmlspecialchars($user['username']); ?></div>
                    </div>
                </div>
                <?php if ($user['custom_permissions_count'] > 0): ?>
                <span class="system-badge pending"><i class="bi bi-key me-1"></i><?php echo $user['custom_permissions_count']; ?></span>
                <?php endif; ?>
            </div>
            <div class="role-card-body card-item-body">
                <div class="role-desc card-desc">
                    <i class="bi bi-shield me-1"></i> <?php echo htmlspecialchars($user['role_name_ar'] ?? 'بدون دور'); ?>
                </div>
                <div class="role-stats card-stats">
                    <div class="role-stat-item card-stat"><i class="bi bi-envelope"></i> <?php echo htmlspecialchars($user['email'] ?? '---'); ?></div>
                </div>
            </div>
            <div class="role-actions card-item-footer">
                <a href="user_permissions.php?action=edit&id=<?php echo $user['id']; ?>" class="action-btn perm-btn card-action primary" title="تعديل الصلاحيات">
                    <i class="bi bi-shield-check"></i> صلاحيات
                </a>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php
}

// عرض نموذج تعديل صلاحيات المستخدم
function showEditForm($userId) {
    global $pdo;
    
    if (!hasPermission('user_permissions', 'allow_edit')) {
        echo '<div class="alert alert-danger">ليس لديك صلاحية لتعديل صلاحيات المستخدمين</div>';
        return;
    }
    
    // الحصول على بيانات المستخدم (مع صورة الموظف المرتبط)
    $stmt = $pdo->prepare("
        SELECT u.*, r.role_name_ar, r.role_key, r.id as role_id,
               e.profile_photo as emp_photo
        FROM users u
        LEFT JOIN roles r ON u.role_id = r.id
        LEFT JOIN employees e ON u.employee_id = e.id
        WHERE u.id = ? AND u.is_active = 1
    ");
    $stmt->execute([$userId]);
    $user = $stmt->fetch();
    
    if (!$user) {
        echo '<div class="alert alert-danger">المستخدم غير موجود</div>';
        return;
    }
    
    // منع تعديل صلاحيات المستخدم نفسه
    if ($userId == $_SESSION['user_id'] && !hasPermission('user_permissions', 'manage')) {
        echo '<div class="alert alert-warning">لا يمكنك تعديل صلاحيات حسابك الخاص</div>';
        return;
    }
    
    // جلب جميع الوحدات الرئيسية
    $parentModules = getParentModulesOnly($pdo);
    
    // الحصول على قائمة الأدوار للنسخ
    $rolesStmt = $pdo->prepare("SELECT id, role_name_ar, role_key FROM roles ORDER BY role_name");
    $rolesStmt->execute();
    $roles = $rolesStmt->fetchAll();
    ?>

    <?php echo displaySessionMessages(); ?>

    <!-- بطاقة المستخدم -->
    <div class="form-card mb-4 fade-in-up">
        <div class="card-body">
            <div class="d-flex align-items-center gap-3 flex-wrap">
                <?php $uPhotoUrl = (!empty($user['emp_photo']) && file_exists(__DIR__ . '/../../uploads/employees/' . $user['emp_photo'])) ? BASE_URL . '/uploads/employees/' . rawurlencode($user['emp_photo']) : null; ?>
                <div class="role-icon-box card-icon-box" <?php echo $uPhotoUrl ? 'style="border-radius:50%;overflow:hidden;padding:0;width:64px;height:64px;"' : ''; ?>>
                    <?php if ($uPhotoUrl): ?>
                        <img src="<?php echo $uPhotoUrl; ?>" style="width:100%;height:100%;object-fit:cover;" alt="<?php echo htmlspecialchars($user['full_name'] ?? $user['username']); ?>">
                    <?php else: ?>
                        <i class="bi bi-person-fill"></i>
                    <?php endif; ?>
                </div>
                <div class="flex-grow-1">
                    <h5 class="mb-1"><?php echo htmlspecialchars($user['full_name'] ?? $user['username']); ?></h5>
                    <div class="d-flex flex-wrap gap-3 small text-muted">
                        <span><i class="bi bi-envelope me-1"></i><?php echo htmlspecialchars($user['email'] ?? 'غير محدد'); ?></span>
                        <span><i class="bi bi-person-badge me-1"></i><?php echo htmlspecialchars($user['username']); ?></span>
                        <span><i class="bi bi-shield me-1"></i><?php echo htmlspecialchars($user['role_name_ar'] ?? 'بدون دور'); ?> (<code><?php echo htmlspecialchars($user['role_key'] ?? 'none'); ?></code>)</span>
                    </div>
                </div>
                <?php if ($userId == $_SESSION['user_id']): ?>
                <span class="system-badge info"><i class="bi bi-person-check me-1"></i>حسابي</span>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <!-- تنبيه -->
    <div class="alert alert-info d-flex align-items-center gap-2 fade-in-up no-print" role="alert">
        <i class="bi bi-info-circle-fill flex-shrink-0"></i>
        <div><strong>ملاحظة مهمة:</strong> الصلاحيات التي تحددها هنا تتجاوز صلاحيات الدور الأساسي للمستخدم.</div>
    </div>

    <!-- نسخ الصلاحيات من دور -->
    <div class="form-card mb-4">
        <div class="card-body">
                <h6 class="mb-3"><i class="bi bi-files me-2"></i>نسخ صلاحيات الدور إلى هذا المستخدم</h6>
            <form method="POST" action="user_permissions.php?action=copy_from_role&id=<?php echo $userId; ?>" class="row g-3">
                <div class="col-md-8">
                    <select class="form-select" name="role_id" required>
                        <option value="">اختر الدور لنسخ صلاحياته...</option>
                        <?php foreach ($roles as $role): ?>
                        <option value="<?php echo $role['id']; ?>"><?php echo htmlspecialchars($role['role_name_ar']); ?> (<?php echo htmlspecialchars($role['role_key']); ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <button type="submit" class="btn btn-primary-custom w-100" onclick="return confirm('هل أنت متأكد من نسخ صلاحيات الدور؟')"><i class="bi bi-files me-2"></i>نسخ الصلاحيات</button>
                </div>
            </form>
        </div>
    </div>

    <!-- إعادة تعيين الصلاحيات -->
    <div class="mb-3 text-end">
        <button type="button" class="btn btn-outline-custom" onclick="confirmReset(<?php echo $userId; ?>)"><i class="bi bi-arrow-counterclockwise me-2"></i>إعادة تعيين الصلاحيات</button>
    </div>

    <style>
    .parent-module { background:var(--card-bg); border:1px solid var(--border-color); border-radius:var(--radius-md); margin-bottom:1rem; overflow:hidden; }
    .parent-header { background:var(--light); padding:.75rem 1rem; display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:.5rem; border-bottom:1px solid var(--border-color); }
    .child-module { padding:.65rem .75rem; display:flex; align-items:center; flex-wrap:wrap; gap:.5rem; border-bottom:1px solid var(--border-color); transition:background .15s; }
    .child-module:last-child { border-bottom:none; }
    .child-module:hover { background:var(--hover-bg); }
    .children-container { border-top:1px solid var(--border-color); }
    .permissions-checkboxes { display:flex; flex-wrap:wrap; gap:4px; }
    .permission-checkbox { display:inline-flex; align-items:center; gap:4px; padding:3px 10px; border-radius:20px; border:1px solid var(--border-color); cursor:pointer; font-size:var(--font-size-xs); transition:var(--transition); background:var(--card-bg); }
    .permission-checkbox:hover { border-color:var(--primary); background:var(--primary-light); }
    .permission-checkbox input[type="checkbox"] { accent-color:var(--primary); margin:0; }
    .permission-checkbox:has(input:checked) { background:rgba(37,99,235,0.08); border-color:var(--primary); }
    .module-icon { width:36px; height:36px; display:flex; align-items:center; justify-content:center; border-radius:10px; background:var(--primary-light); color:var(--primary); flex-shrink:0; }
    .toggle-parent { cursor:pointer; width:26px; height:26px; display:flex; align-items:center; justify-content:center; border-radius:6px; transition:var(--transition); }
    .toggle-parent:hover { background:var(--hover-bg); }
    .badge-count { background:var(--light); padding:2px 8px; border-radius:10px; font-size:var(--font-size-xs); }
    </style>

    <!-- نموذج تعديل الصلاحيات -->
    <div class="form-card role-card card-item fade-in-up">
        <div class="card-item-header" style="background:linear-gradient(135deg, var(--primary), var(--primary-dark));color:var(--text-white);">
            <i class="bi bi-diagram-3 ms-2"></i>صلاحيات الوحدات
        </div>
        <div class="card-item-body">
            <form method="POST" action="user_permissions.php?action=update&id=<?php echo $userId; ?>" id="permissionsForm">
                <div class="module-tree">
                    <?php if (empty($parentModules)): ?>
                        <div class="text-center py-5">
                            <i class="fas fa-sitemap fa-4x text-muted mb-3"></i>
                            <h5>لا توجد وحدات</h5>
                            <p>لا توجد وحدات متاحة في النظام</p>
                        </div>
                    <?php else: ?>
                        <?php foreach ($parentModules as $parent): 
                            $children = getChildModulesByParent($pdo, $parent['id']);
                            $childId = 'children-' . $parent['id'];
                            $hasChildren = !empty($children);
                        ?>
                        <div class="parent-module" data-parent-id="<?php echo $parent['id']; ?>">
                            <div class="parent-header">
                                <div class="d-flex align-items-center flex-grow-1">
                                    <?php if ($hasChildren): ?>
                                    <span class="toggle-parent me-2" data-target="#<?php echo $childId; ?>">
                                        <i class="fas fa-chevron-down"></i>
                                    </span>
                                    <?php else: ?>
                                    <span class="me-4"></span>
                                    <?php endif; ?>
                                    <div class="module-icon me-3">
                                        <i class="<?php echo htmlspecialchars($parent['icon'] ?? 'fas fa-folder-open'); ?>"></i>
                                    </div>
                                    <div>
                                        <strong class="fs-5"><?php echo htmlspecialchars($parent['module_name_ar']); ?></strong>
                                        <span class="text-muted mx-2">|</span>
                                        <small><?php echo htmlspecialchars($parent['module_name']); ?></small>
                                        <div class="small text-muted"><span class="badge-count">ترتيب: <?php echo $parent['sort_order']; ?></span></div>
                                    </div>
                                </div>
                                <div class="d-flex gap-1">
                                    <button type="button" class="btn btn-sm btn-light select-all-parent" data-parent-id="<?php echo $parent['id']; ?>" title="تحديد كل الصلاحيات (الأب والأبناء)">
                                        <i class="bi bi-check2-square"></i> الكل
                                    </button>
                                    <button type="button" class="btn btn-sm btn-outline-custom unselect-all-parent" data-parent-id="<?php echo $parent['id']; ?>" title="إلغاء تحديد كل الصلاحيات (الأب والأبناء)">
                                        <i class="bi bi-x-square"></i> إلغاء
                                    </button>
                                </div>
                            </div>
                            
                            <div class="child-module parent-permissions-section" data-module-id="<?php echo $parent['id']; ?>" data-parent-id="<?php echo $parent['id']; ?>">
                                <div class="d-flex align-items-center flex-grow-1">
                                    <div class="module-icon me-3" style="width:32px;height:32px;">
                                        <i class="fas fa-cog"></i>
                                    </div>
                                    <div>
                                        <strong>صلاحيات الوحدة الرئيسية</strong>
                                        <div class="small text-muted"><code><?php echo htmlspecialchars($parent['module_key']); ?></code></div>
                                    </div>
                                </div>
                                <div class="permissions-checkboxes">
                                    <?php renderPermissionCheckboxes($pdo, $userId, $parent['id']); ?>
                                </div>
                            </div>
                            
                            <?php if ($hasChildren): ?>
                            <div id="<?php echo $childId; ?>" class="children-container">
                                <?php foreach ($children as $child): ?>
                                <div class="child-module child-permissions-section" data-module-id="<?php echo $child['id']; ?>" data-parent-id="<?php echo $parent['id']; ?>">
                                    <div class="d-flex align-items-center flex-grow-1">
                                        <div class="module-icon me-3" style="width:32px;height:32px;">
                                            <i class="<?php echo htmlspecialchars($child['icon'] ?? 'fas fa-puzzle-piece'); ?>"></i>
                                        </div>
                                        <div>
                                            <strong><?php echo htmlspecialchars($child['module_name_ar']); ?></strong>
                                            <span class="text-muted mx-2">|</span>
                                            <small><?php echo htmlspecialchars($child['module_name']); ?></small>
                                            <div class="small text-muted">
                                                <code><?php echo htmlspecialchars($child['module_key']); ?></code>
                                                <?php if ($child['route']): ?>
                                                <span class="mx-1">•</span>
                                                <i class="fas fa-link"></i> <?php echo htmlspecialchars($child['route']); ?>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="permissions-checkboxes">
                                        <?php renderPermissionCheckboxes($pdo, $userId, $child['id']); ?>
                                        <button type="button" class="btn btn-sm btn-light select-all-child" data-module-id="<?php echo $child['id']; ?>" title="تحديد كل صلاحيات هذه الوحدة">
                                            <i class="bi bi-check2-square"></i>
                                        </button>
                                        <button type="button" class="btn btn-sm btn-outline-custom unselect-all-child" data-module-id="<?php echo $child['id']; ?>" title="إلغاء تحديد كل صلاحيات هذه الوحدة">
                                            <i class="bi bi-x-square"></i>
                                        </button>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
                
                <div class="d-flex justify-content-end mt-4 pt-3 border-top">
                    <button type="submit" class="btn btn-primary-custom btn-lg px-5"><i class="bi bi-check-lg me-2"></i>حفظ التغييرات</button>
                </div>
            </form>
        </div>
    </div>

    <script>
    $(document).ready(function() {
        $('.toggle-parent').click(function(e) {
            e.preventDefault();
            e.stopPropagation();
            var target = $(this).data('target');
            var icon = $(this).find('i');
            $(target).slideToggle(300, function() {
                if ($(this).is(':visible')) {
                    icon.removeClass('fa-chevron-left').addClass('fa-chevron-down');
                    localStorage.setItem('user_perm_' + target, 'expanded');
                } else {
                    icon.removeClass('fa-chevron-down').addClass('fa-chevron-left');
                    localStorage.setItem('user_perm_' + target, 'collapsed');
                }
            });
        });
        
        $('.toggle-parent').each(function() {
            var target = $(this).data('target');
            var state = localStorage.getItem('user_perm_' + target);
            if (state === 'collapsed') {
                $(target).hide();
                $(this).find('i').removeClass('fa-chevron-down').addClass('fa-chevron-left');
            }
        });
        
        function toggleAllCheckboxes(container, checked) {
            container.find('.permission-checkbox input[type="checkbox"]').prop('checked', checked);
        }
        
        $('.select-all-parent').click(function() {
            var parentId = $(this).data('parent-id');
            var parentSection = $('.parent-permissions-section[data-parent-id="' + parentId + '"]');
            toggleAllCheckboxes(parentSection, true);
            $('.child-permissions-section[data-parent-id="' + parentId + '"]').each(function() {
                toggleAllCheckboxes($(this), true);
            });
        });
        
        $('.unselect-all-parent').click(function() {
            var parentId = $(this).data('parent-id');
            var parentSection = $('.parent-permissions-section[data-parent-id="' + parentId + '"]');
            toggleAllCheckboxes(parentSection, false);
            $('.child-permissions-section[data-parent-id="' + parentId + '"]').each(function() {
                toggleAllCheckboxes($(this), false);
            });
        });
        
        $('.select-all-child').click(function() {
            var moduleId = $(this).data('module-id');
            var childSection = $('.child-permissions-section[data-module-id="' + moduleId + '"]');
            toggleAllCheckboxes(childSection, true);
        });
        
        $('.unselect-all-child').click(function() {
            var moduleId = $(this).data('module-id');
            var childSection = $('.child-permissions-section[data-module-id="' + moduleId + '"]');
            toggleAllCheckboxes(childSection, false);
        });
    });
    
    function confirmReset(userId) {
        if (confirm('هل أنت متأكد من إعادة تعيين صلاحيات المستخدم؟\n\nسيتم حذف جميع الصلاحيات المخصصة.')) {
            window.location.href = 'user_permissions.php?action=reset&id=' + userId;
        }
    }
    </script>
    <?php
}

// دالة لعرض خانات الاختيار للصلاحيات
function renderPermissionCheckboxes($pdo, $userId, $moduleId) {
    $permissions = getUserModulePermissions($pdo, $userId, $moduleId);
    
    $permList = [
        'allow_view' => ['label' => 'عرض', 'icon' => 'bi-eye', 'color' => 'primary'],
        'allow_add' => ['label' => 'إضافة', 'icon' => 'bi-plus-lg', 'color' => 'success'],
        'allow_edit' => ['label' => 'تعديل', 'icon' => 'bi-pencil', 'color' => 'warning'],
        'allow_delete' => ['label' => 'حذف', 'icon' => 'bi-trash', 'color' => 'danger'],
        'allow_export' => ['label' => 'تصدير', 'icon' => 'bi-download', 'color' => 'info'],
        'allow_print' => ['label' => 'طباعة', 'icon' => 'bi-printer', 'color' => 'secondary'],
        'statistics' => ['label' => 'إحصائيات', 'icon' => 'bi-bar-chart', 'color' => 'primary'],
        'manage' => ['label' => 'إدارة', 'icon' => 'bi-gear', 'color' => 'dark'],
        'cancel' => ['label' => 'إلغاء', 'icon' => 'bi-x-circle', 'color' => 'danger'],
        'allow_approve' => ['label' => 'موافقة', 'icon' => 'bi-check-circle', 'color' => 'success'],
        'allow_verify' => ['label' => 'تحقق', 'icon' => 'bi-shield-check', 'color' => 'info']
    ];
    
    foreach ($permList as $key => $perm) {
        $checked = $permissions[$key] ?? 0;
        ?>
        <label class="permission-checkbox">
            <input type="checkbox" name="permissions[<?php echo $moduleId; ?>][<?php echo $key; ?>]" value="1" <?php echo $checked ? 'checked' : ''; ?>>
            <i class="<?php echo $perm['icon']; ?>"></i>
            <span><?php echo $perm['label']; ?></span>
        </label>
        <?php
    }
}

require_once '../../includes/header.php';
// تنفيذ الدالة المناسبة حسب الإجراء
switch ($action) {
    case 'edit':
        showEditForm($userId);
        break;
    default:
        showUsersList();
        break;
}
include_once '../../includes/footer.php';
?>