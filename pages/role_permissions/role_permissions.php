<?php
// pages/roles/role_permissions.php - إدارة صلاحيات الأدوار
require_once '../../config/config.php';

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    header('Location: ../../auth/login.php');
    exit;
}

// التحقق من صلاحية إدارة الأدوار (يحتاج صلاحية manage أو allow_edit على module 'roles')
if (!hasPermission('roles', 'manage') && !hasPermission('roles', 'allow_edit')) {
    header('Location: ../../unauthorized.php');
    exit;
}

// =============================================
// دوال جلب البيانات
// =============================================

/**
 * جلب قائمة الأدوار النشطة
 */
if (!function_exists('getRolesList')) { function getRolesList($pdo) {
    try {
        $stmt = $pdo->prepare("
            SELECT id, role_name, role_name_ar, role_key, description, description_ar, 
                   is_system, priority_level, created_at
            FROM roles 
            WHERE is_active = 1
            ORDER BY priority_level DESC, role_name
        ");
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error getting roles: " . $e->getMessage());
        return [];
    }
} }

/**
 * جلب وحدات النظام النشطة
 */
function getModulesList($pdo, $parentId = null) {
    try {
        $sql = "SELECT id, module_name, module_name_ar, module_key, description, description_ar, 
                       icon, route, parent_id, sort_order, is_active
                FROM modules 
                WHERE is_active = 1";
        if ($parentId !== null) {
            $sql .= " AND parent_id = " . ($parentId === 0 ? "0 OR parent_id IS NULL" : (int)$parentId);
        }
        $sql .= " ORDER BY sort_order, module_name";
        $stmt = $pdo->query($sql);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error getting modules: " . $e->getMessage());
        return [];
    }
}

/**
 * جلب صلاحيات الدور من جدول role_permissions
 */
function getRolePermissionsData($pdo, $roleId) {
    try {
        $stmt = $pdo->prepare("
            SELECT module_id, allow_view, allow_add, allow_edit, allow_delete, 
                   allow_export, allow_print, statistics, manage, cancel,
                   allow_approve, allow_verify
            FROM role_permissions
            WHERE role_id = ? AND is_active = 1
        ");
        $stmt->execute([$roleId]);
        $permissions = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $permissions[$row['module_id']] = $row;
        }
        return $permissions;
    } catch (PDOException $e) {
        error_log("Error getting role permissions: " . $e->getMessage());
        return [];
    }
}

/**
 * جلب صلاحيات الدور لكل الوحدات (مع تضمين الوحدات التي ليس لها صلاحيات)
 */
function getRolePermissionsWithAllModules($pdo, $roleId) {
    $modules = getModulesList($pdo);
    $rolePerms = getRolePermissionsData($pdo, $roleId);
    $allPermissions = [];
    
    foreach ($modules as $module) {
        $allPermissions[$module['id']] = [
            'module' => $module,
            'permissions' => $rolePerms[$module['id']] ?? [
                'allow_view' => 0,
                'allow_add' => 0,
                'allow_edit' => 0,
                'allow_delete' => 0,
                'allow_export' => 0,
                'allow_print' => 0,
                'statistics' => 0,
                'manage' => 0,
                'cancel' => 0,
                'allow_approve' => 0,
                'allow_verify' => 0
            ]
        ];
    }
    
    return $allPermissions;
}

/**
 * تحديث صلاحيات الدور في جدول role_permissions
 */
function updateRolePermissions($pdo, $roleId, $permissionsData) {
    try {
        $pdo->beginTransaction();
        
        // 1. حذف الصلاحيات القديمة للدور
        $deleteStmt = $pdo->prepare("DELETE FROM role_permissions WHERE role_id = ?");
        $deleteStmt->execute([$roleId]);
        
        // 2. إضافة الصلاحيات الجديدة
        if (!empty($permissionsData) && is_array($permissionsData)) {
            $insertStmt = $pdo->prepare("
                INSERT INTO role_permissions 
                (role_id, module_id, allow_view, allow_add, allow_edit, allow_delete, 
                 allow_export, allow_print, statistics, manage, cancel, 
                 allow_approve, allow_verify, created_by, is_active) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
            ");
            
            foreach ($permissionsData as $moduleId => $permission) {
                $insertStmt->execute([
                    $roleId,
                    $moduleId,
                    isset($permission['allow_view']) ? 1 : 0,
                    isset($permission['allow_add']) ? 1 : 0,
                    isset($permission['allow_edit']) ? 1 : 0,
                    isset($permission['allow_delete']) ? 1 : 0,
                    isset($permission['allow_export']) ? 1 : 0,
                    isset($permission['allow_print']) ? 1 : 0,
                    isset($permission['statistics']) ? 1 : 0,
                    isset($permission['manage']) ? 1 : 0,
                    isset($permission['cancel']) ? 1 : 0,
                    isset($permission['allow_approve']) ? 1 : 0,
                    isset($permission['allow_verify']) ? 1 : 0,
                    $_SESSION['user_id']
                ]);
            }
        }
        
        // 3. تحديث صلاحيات جميع المستخدمين الذين لديهم هذا الدور
        // (سيتم تحديثها عند تسجيل الدخول التالي أو يمكن تحديثها مباشرة)
        $updateUsersStmt = $pdo->prepare("
            UPDATE users u
            SET u.effective_permissions = NULL
            WHERE u.role_id = ? AND u.is_active = 1
        ");
        $updateUsersStmt->execute([$roleId]);
        
        // 4. تحديث جلسات المستخدمين النشطين (اختياري - يمكن تنفيذها في الخلفية)
        
        $pdo->commit();
        return true;
        
    } catch (PDOException $e) {
        $pdo->rollBack();
        error_log("Error updating role permissions: " . $e->getMessage());
        return false;
    }
}

/**
 * نسخ صلاحيات من دور إلى آخر
 */
function copyRolePermissions($pdo, $fromRoleId, $toRoleId) {
    try {
        $pdo->beginTransaction();
        
        // حذف الصلاحيات القديمة للدور الهدف
        $deleteStmt = $pdo->prepare("DELETE FROM role_permissions WHERE role_id = ?");
        $deleteStmt->execute([$toRoleId]);
        
        // نسخ الصلاحيات من الدور المصدر
        $copyStmt = $pdo->prepare("
            INSERT INTO role_permissions 
            (role_id, module_id, allow_view, allow_add, allow_edit, allow_delete, 
             allow_export, allow_print, statistics, manage, cancel, 
             allow_approve, allow_verify, created_by, is_active)
            SELECT ?, module_id, allow_view, allow_add, allow_edit, allow_delete,
                   allow_export, allow_print, statistics, manage, cancel,
                   allow_approve, allow_verify, ?, 1
            FROM role_permissions
            WHERE role_id = ? AND is_active = 1
        ");
        $copyStmt->execute([$toRoleId, $_SESSION['user_id'], $fromRoleId]);
        
        $pdo->commit();
        return true;
        
    } catch (PDOException $e) {
        $pdo->rollBack();
        error_log("Error copying role permissions: " . $e->getMessage());
        return false;
    }
}

// =============================================
// معالجة POST (الإجراءات)
// =============================================

$action = $_GET['action'] ?? 'list';
$roleId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = cleanInput($_POST);
    
    try {
        switch ($action) {
            case 'update_permissions':
                if (isset($data['permissions']) && is_array($data['permissions'])) {
                    if (updateRolePermissions($pdo, $roleId, $data['permissions'])) {
                        showMessage('success', 'تم تحديث صلاحيات الدور بنجاح');
                    } else {
                        showMessage('error', 'حدث خطأ أثناء تحديث الصلاحيات');
                    }
                }
                break;
                
            case 'copy_permissions':
                $fromRoleId = isset($data['from_role_id']) ? (int)$data['from_role_id'] : 0;
                if ($fromRoleId > 0 && $fromRoleId != $roleId) {
                    if (copyRolePermissions($pdo, $fromRoleId, $roleId)) {
                        showMessage('success', 'تم نسخ الصلاحيات بنجاح');
                    } else {
                        showMessage('error', 'حدث خطأ أثناء نسخ الصلاحيات');
                    }
                }
                break;
        }
        
        header("Location: role_permissions.php?id=$roleId");
        exit;
        
    } catch (Exception $e) {
        showMessage('error', 'حدث خطأ: ');
        header("Location: role_permissions.php?id=$roleId");
        exit;
    }
}

// =============================================
// جلب بيانات الدور
// =============================================

// جلب بيانات الدور
$roleStmt = $pdo->prepare("SELECT * FROM roles WHERE id = ? AND is_active = 1");
$roleStmt->execute([$roleId]);
$role = $roleStmt->fetch(PDO::FETCH_ASSOC);

if (!$role) {
    showMessage('error', 'الدور غير موجود');
    header('Location: roles.php');
    exit;
}

// جلب قائمة الأدوار للنسخ
$allRoles = getRolesList($pdo);

// جلب الصلاحيات مع الوحدات
$rolePermissions = getRolePermissionsWithAllModules($pdo, $roleId);

// تجميع الوحدات حسب المجموعات (الأقسام الرئيسية)
$parentModules = [];
$childModules = [];

$allModules = getModulesList($pdo);

foreach ($allModules as $module) {
    if (empty($module['parent_id']) || $module['parent_id'] == 0) {
        $parentModules[] = $module;
    } else {
        $childModules[$module['parent_id']][] = $module;
    }
}

// تضمين الهيدر
include '../../includes/header.php';
?>

<div class="container-fluid" dir="rtl">
    <div class="dashboard-content mt-4">
        <div class="container-fluid">
            <?php echo displaySessionMessages(); ?>
            
            <!-- عنوان الصفحة -->
            
            <!-- خيارات إضافية -->
            <div class="row mb-4">
                <div class="col-md-6">
                    <div class="card">
                        <div class="card-body">
                            <h6 class="card-title"><i class="fas fa-copy me-2"></i>نسخ الصلاحيات من دور آخر</h6>
                            <form method="POST" action="role_permissions.php?action=copy_permissions&id=<?php echo $roleId; ?>" class="row g-2">
                                <div class="col-md-8">
                                    <select name="from_role_id" class="form-select" required>
                                        <option value="">اختر دوراً لنسخ صلاحياته...</option>
                                        <?php foreach ($allRoles as $r): ?>
                                            <?php if ($r['id'] != $roleId): ?>
                                                <option value="<?php echo $r['id']; ?>">
                                                    <?php echo htmlspecialchars($r['role_name_ar'] ?? $r['role_name']); ?>
                                                </option>
                                            <?php endif; ?>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-4">
                                    <button type="submit" class="btn btn-outline-primary w-100">
                                        <i class="fas fa-copy me-2"></i>نسخ الصلاحيات
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
                <div class="col-md-6">
                    <div class="card">
                        <div class="card-body">
                            <h6 class="card-title"><i class="fas fa-info-circle me-2"></i>معلومات الدور</h6>
                            <div class="row">
                                <div class="col-md-6">
                                    <small class="text-muted">الاسم بالإنجليزية:</small>
                                    <p><?php echo htmlspecialchars($role['role_name']); ?></p>
                                </div>
                                <div class="col-md-6">
                                    <small class="text-muted">الاسم بالعربية:</small>
                                    <p><?php echo htmlspecialchars($role['role_name_ar']); ?></p>
                                </div>
                                <div class="col-12">
                                    <small class="text-muted">الوصف:</small>
                                    <p class="mb-0"><?php echo htmlspecialchars($role['description_ar'] ?? $role['description'] ?? 'لا يوجد وصف'); ?></p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            
            <!-- نموذج إدارة الصلاحيات -->
            <div class="card">
                <div class="card-header bg-light">
                    <div class="d-flex justify-content-between align-items-center">
                        <h5 class="mb-0">
                            <i class="fas fa-lock me-2"></i>
                            صلاحيات الوصول للدور
                        </h5>
                        <div class="btn-group">
                            <button type="button" onclick="selectAllPermissions()" class="btn btn-success btn-sm">
                                <i class="fas fa-check-square me-2"></i>تحديد الكل
                            </button>
                            <button type="button" onclick="deselectAllPermissions()" class="btn btn-danger btn-sm">
                                <i class="fas fa-times-circle me-2"></i>إلغاء الكل
                            </button>
                        </div>
                    </div>
                </div>
                <div class="card-body">
                    <form method="POST" action="role_permissions.php?action=update_permissions&id=<?php echo $roleId; ?>">
                        <?php foreach ($parentModules as $parent): ?>
                            <?php $groupModules = $childModules[$parent['id']] ?? []; ?>
                            <?php if (empty($groupModules)) continue; ?>
                            
                            <div class="card module-group-card mb-4">
                                <div class="card-header bg-light">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" 
                                               id="group-<?php echo $parent['id']; ?>-all" 
                                               onchange="toggleAllGroupPermissions(this, 'group-<?php echo $parent['id']; ?>')">
                                        <label class="form-check-label fw-bold" for="group-<?php echo $parent['id']; ?>-all">
                                            <i class="<?php echo htmlspecialchars($parent['icon'] ?? 'fas fa-folder'); ?> me-2"></i>
                                            <?php echo htmlspecialchars($parent['module_name_ar'] ?? $parent['module_name']); ?>
                                        </label>
                                    </div>
                                </div>
                                <div class="card-body">
                                    <div class="table-responsive">
                                        <table class="table table-bordered table-hover">
                                            <thead class="table-light">
                                                <tr class="text-center">
                                                    <th width="25%" class="text-start">الوحدة النمطية</th>
                                                    <th width="6%"><small>عرض</small><br><span class="text-muted">View</span></th>
                                                    <th width="6%"><small>إضافة</small><br><span class="text-muted">Add</span></th>
                                                    <th width="6%"><small>تعديل</small><br><span class="text-muted">Edit</span></th>
                                                    <th width="6%"><small>حذف</small><br><span class="text-muted">Delete</span></th>
                                                    <th width="6%"><small>تصدير</small><br><span class="text-muted">Export</span></th>
                                                    <th width="6%"><small>طباعة</small><br><span class="text-muted">Print</span></th>
                                                    <th width="6%"><small>إحصائيات</small><br><span class="text-muted">Stats</span></th>
                                                    <th width="6%"><small>إدارة</small><br><span class="text-muted">Manage</span></th>
                                                    <th width="6%"><small>إلغاء</small><br><span class="text-muted">Cancel</span></th>
                                                    <th width="6%"><small>موافقة</small><br><span class="text-muted">Approve</span></th>
                                                    <th width="6%"><small>تحقق</small><br><span class="text-muted">Verify</span></th>
                                                    <th width="6%"><small>الكل</small></th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($groupModules as $module): 
                                                    $perm = $rolePermissions[$module['id']]['permissions'] ?? [];
                                                    $moduleId = $module['id'];
                                                ?>
                                                    <tr>
                                                        <td class="text-start">
                                                            <strong><?php echo htmlspecialchars($module['module_name_ar'] ?? $module['module_name']); ?></strong>
                                                            <?php if (!empty($module['description_ar'])): ?>
                                                                <br><small class="text-muted"><?php echo htmlspecialchars($module['description_ar']); ?></small>
                                                            <?php endif; ?>
                                                            <br><small class="text-muted"><?php echo htmlspecialchars($module['module_key']); ?></small>
                                                        </td>
                                                        <td class="text-center">
                                                            <input type="checkbox" name="permissions[<?php echo $moduleId; ?>][allow_view]" 
                                                                   value="1" class="module-<?php echo $moduleId; ?>-permission"
                                                                   onchange="togglePermission(<?php echo $moduleId; ?>, 'allow_view')"
                                                                   <?php echo !empty($perm['allow_view']) ? 'checked' : ''; ?>>
                                                        </td>
                                                        <td class="text-center">
                                                            <input type="checkbox" name="permissions[<?php echo $moduleId; ?>][allow_add]" 
                                                                   value="1" class="module-<?php echo $moduleId; ?>-permission"
                                                                   onchange="togglePermission(<?php echo $moduleId; ?>, 'allow_add')"
                                                                   <?php echo !empty($perm['allow_add']) ? 'checked' : ''; ?>>
                                                        </td>
                                                        <td class="text-center">
                                                            <input type="checkbox" name="permissions[<?php echo $moduleId; ?>][allow_edit]" 
                                                                   value="1" class="module-<?php echo $moduleId; ?>-permission"
                                                                   onchange="togglePermission(<?php echo $moduleId; ?>, 'allow_edit')"
                                                                   <?php echo !empty($perm['allow_edit']) ? 'checked' : ''; ?>>
                                                        </td>
                                                        <td class="text-center">
                                                            <input type="checkbox" name="permissions[<?php echo $moduleId; ?>][allow_delete]" 
                                                                   value="1" class="module-<?php echo $moduleId; ?>-permission"
                                                                   onchange="togglePermission(<?php echo $moduleId; ?>, 'allow_delete')"
                                                                   <?php echo !empty($perm['allow_delete']) ? 'checked' : ''; ?>>
                                                        </td>
                                                        <td class="text-center">
                                                            <input type="checkbox" name="permissions[<?php echo $moduleId; ?>][allow_export]" 
                                                                   value="1" class="module-<?php echo $moduleId; ?>-permission"
                                                                   onchange="togglePermission(<?php echo $moduleId; ?>, 'allow_export')"
                                                                   <?php echo !empty($perm['allow_export']) ? 'checked' : ''; ?>>
                                                        </td>
                                                        <td class="text-center">
                                                            <input type="checkbox" name="permissions[<?php echo $moduleId; ?>][allow_print]" 
                                                                   value="1" class="module-<?php echo $moduleId; ?>-permission"
                                                                   onchange="togglePermission(<?php echo $moduleId; ?>, 'allow_print')"
                                                                   <?php echo !empty($perm['allow_print']) ? 'checked' : ''; ?>>
                                                        </td>
                                                        <td class="text-center">
                                                            <input type="checkbox" name="permissions[<?php echo $moduleId; ?>][statistics]" 
                                                                   value="1" class="module-<?php echo $moduleId; ?>-permission"
                                                                   onchange="togglePermission(<?php echo $moduleId; ?>, 'statistics')"
                                                                   <?php echo !empty($perm['statistics']) ? 'checked' : ''; ?>>
                                                        </td>
                                                        <td class="text-center">
                                                            <input type="checkbox" name="permissions[<?php echo $moduleId; ?>][manage]" 
                                                                   value="1" class="module-<?php echo $moduleId; ?>-permission"
                                                                   onchange="togglePermission(<?php echo $moduleId; ?>, 'manage')"
                                                                   <?php echo !empty($perm['manage']) ? 'checked' : ''; ?>>
                                                        </td>
                                                        <td class="text-center">
                                                            <input type="checkbox" name="permissions[<?php echo $moduleId; ?>][cancel]" 
                                                                   value="1" class="module-<?php echo $moduleId; ?>-permission"
                                                                   onchange="togglePermission(<?php echo $moduleId; ?>, 'cancel')"
                                                                   <?php echo !empty($perm['cancel']) ? 'checked' : ''; ?>>
                                                        </td>
                                                        <td class="text-center">
                                                            <input type="checkbox" name="permissions[<?php echo $moduleId; ?>][allow_approve]" 
                                                                   value="1" class="module-<?php echo $moduleId; ?>-permission"
                                                                   onchange="togglePermission(<?php echo $moduleId; ?>, 'allow_approve')"
                                                                   <?php echo !empty($perm['allow_approve']) ? 'checked' : ''; ?>>
                                                        </td>
                                                        <td class="text-center">
                                                            <input type="checkbox" name="permissions[<?php echo $moduleId; ?>][allow_verify]" 
                                                                   value="1" class="module-<?php echo $moduleId; ?>-permission"
                                                                   onchange="togglePermission(<?php echo $moduleId; ?>, 'allow_verify')"
                                                                   <?php echo !empty($perm['allow_verify']) ? 'checked' : ''; ?>>
                                                        </td>
                                                        <td class="text-center">
                                                            <input type="checkbox" class="module-<?php echo $moduleId; ?>-all"
                                                                   onchange="toggleAllPermissions(<?php echo $moduleId; ?>, this.checked)">
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                        
                        <!-- ملاحظات مهمة -->
                        <div class="alert alert-warning">
                            <i class="fas fa-exclamation-triangle me-2"></i>
                            <strong>ملاحظات مهمة:</strong>
                            <ul class="mb-0 mt-2">
                                <li>صلاحية <strong>العرض (View)</strong> هي الأساس - يجب تفعيلها لتتمكن من رؤية الوحدة في القائمة الجانبية.</li>
                                <li>صلاحية <strong>الإدارة (Manage)</strong> تمنح صلاحيات إدارة متقدمة على الوحدة.</li>
                                <li>صلاحية <strong>الإلغاء (Cancel)</strong> تسمح بإلغاء العمليات (مثل إلغاء المواعيد).</li>
                                <li>صلاحية <strong>الموافقة (Approve)</strong> تسمح بالموافقة على العمليات التي تحتاج موافقة.</li>
                                <li>صلاحية <strong>التحقق (Verify)</strong> تسمح بالتحقق من صحة البيانات.</li>
                                <li>تغيير صلاحيات الدور سيؤثر على جميع المستخدمين الذين لديهم هذا الدور.</li>
                                <li>يمكن تخصيص صلاحيات فردية لكل مستخدم من صفحة "صلاحيات المستخدم".</li>
                            </ul>
                        </div>
                        
                        <div class="d-flex justify-content-between mt-4">
                            <a href="roles.php" class="btn btn-secondary">
                                <i class="fas fa-times me-2"></i>إلغاء
                            </a>
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-save me-2"></i>حفظ صلاحيات الدور
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- JavaScript للتعامل مع الصلاحيات -->
<script>
// دالة لتحديد/إلغاء جميع الصلاحيات لوحدة معينة
function toggleAllPermissions(moduleId, checked) {
    const checkboxes = document.querySelectorAll(`.module-${moduleId}-permission`);
    checkboxes.forEach(checkbox => {
        checkbox.checked = checked;
    });
}

// دالة لتحديث حالة زر "الكل" عند تغيير أي صلاحية
function togglePermission(moduleId, permissionType) {
    const checkbox = document.querySelector(`.module-${moduleId}-${permissionType}`);
    const allCheckbox = document.querySelector(`.module-${moduleId}-all`);
    
    if (!checkbox.checked) {
        if (allCheckbox) allCheckbox.checked = false;
    } else {
        // التحقق من تحديد جميع الصلاحيات
        const allPermissions = document.querySelectorAll(`.module-${moduleId}-permission`);
        const allChecked = Array.from(allPermissions).every(cb => cb.checked);
        if (allCheckbox) allCheckbox.checked = allChecked;
    }
}

// دالة لتحديد/إلغاء جميع الصلاحيات لمجموعة كاملة (القسم الرئيسي)
function toggleAllGroupPermissions(checkbox, groupId) {
    const groupCard = checkbox.closest('.module-group-card');
    if (!groupCard) return;
    
    const checkboxes = groupCard.querySelectorAll('input[type="checkbox"]');
    checkboxes.forEach(cb => {
        // لا نقوم بتغيير حالة checkbox الرئيسي نفسه
        if (cb !== checkbox) {
            cb.checked = checkbox.checked;
        }
    });
}

// دالة لتحديد جميع الصلاحيات في الصفحة
function selectAllPermissions() {
    if (confirm('هل تريد تحديد جميع الصلاحيات؟')) {
        const checkboxes = document.querySelectorAll('input[type="checkbox"]');
        checkboxes.forEach(cb => cb.checked = true);
    }
}

// دالة لإلغاء تحديد جميع الصلاحيات في الصفحة
function deselectAllPermissions() {
    if (confirm('هل تريد إلغاء تحديد جميع الصلاحيات؟')) {
        const checkboxes = document.querySelectorAll('input[type="checkbox"]');
        checkboxes.forEach(cb => cb.checked = false);
    }
}

// تحديث حالة أزرار "الكل" عند تحميل الصفحة
document.addEventListener('DOMContentLoaded', function() {
    // لكل وحدة، نتحقق من حالة الصلاحيات
    const allModules = document.querySelectorAll('[class*="module-"]');
    const moduleIds = new Set();
    
    allModules.forEach(el => {
        const match = el.className.match(/module-(\d+)-/);
        if (match) {
            moduleIds.add(match[1]);
        }
    });
    
    moduleIds.forEach(moduleId => {
        const allPermissions = document.querySelectorAll(`.module-${moduleId}-permission`);
        const allCheckbox = document.querySelector(`.module-${moduleId}-all`);
        if (allCheckbox && allPermissions.length > 0) {
            const allChecked = Array.from(allPermissions).every(cb => cb.checked);
            allCheckbox.checked = allChecked;
        }
    });
    
    // لكل مجموعة رئيسية، نتحقق من حالة الصلاحيات
    const groupCards = document.querySelectorAll('.module-group-card');
    groupCards.forEach(card => {
        const groupCheckbox = card.querySelector('.form-check-input');
        if (groupCheckbox) {
            const allCheckboxes = card.querySelectorAll('input[type="checkbox"]');
            // استبعاد checkbox الرئيسي نفسه
            const otherCheckboxes = Array.from(allCheckboxes).filter(cb => cb !== groupCheckbox);
            const allChecked = otherCheckboxes.length > 0 && otherCheckboxes.every(cb => cb.checked);
            groupCheckbox.checked = allChecked;
        }
    });
});
</script>

<?php
include '../../includes/footer.php';
?>