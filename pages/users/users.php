<?php
// pages/users/users.php - إدارة المستخدمين والصلاحيات
require_once '../../config/config.php';

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    echo "<script>window.location.href = '../../auth/login.php';</script>";
    exit;
}

// التحقق من الصلاحيات
if (!hasPermission('users', 'allow_view')) {
    echo "<script>window.location.href = '../../unauthorized.php';</script>";
    exit;
}

// =============================================
// دوال جلب البيانات
// =============================================

/**
 * جلب وحدات النظام النشطة
 */
function getModulesList($pdo, $parentId = null) {
    try {
        $sql = "SELECT id, module_name, module_name_ar, module_key, description, description_ar, icon, route, parent_id, sort_order 
                FROM modules 
                WHERE is_active = 1";
        if ($parentId !== null) {
            $sql .= " AND parent_id = " . ($parentId === 0 ? "0 OR parent_id IS NULL" : $parentId);
        }
        $sql .= " ORDER BY sort_order, module_name";
        $stmt = $pdo->query($sql);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }
}

/**
 * جلب صلاحيات المستخدم الفردية من جدول user_permissions
 */
function getUserPermissionsData($pdo, $userId) {
    try {
        $stmt = $pdo->prepare("
            SELECT module_id, allow_view, allow_add, allow_edit, allow_delete, 
                   allow_export, allow_print, statistics, manage, cancel,
                   allow_approve, allow_verify
            FROM user_permissions
            WHERE user_id = ? AND is_active = 1
        ");
        $stmt->execute([$userId]);
        $permissions = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $permissions[$row['module_id']] = $row;
        }
        return $permissions;
    } catch (PDOException $e) {
        return [];
    }
}

/**
 * جلب صلاحيات الدور الأساسية من جدول role_permissions
 * (تُستخدم كقالب عند إنشاء مستخدم جديد)
 */
function getRolePermissionsFromRolesTable($pdo, $roleId) {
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
        return [];
    }
}

/**
 * الحصول على صلاحيات الدور (للتوافق مع الكود القديم)
 */
function getRolePermissionsData($pdo, $roleId) {
    return getRolePermissionsFromRolesTable($pdo, $roleId);
}

/**
 * ⭐ الدالة الأساسية: تهيئة صلاحيات المستخدم عند الإنشاء
 * تقوم بنسخ الصلاحيات من جدول role_permissions إلى جدول user_permissions
 * 
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param int $userId معرف المستخدم الجديد
 * @param int $roleId معرف الدور المختار للمستخدم
 * @return bool نجاح أو فشل العملية
 */
function initializeUserPermissions($pdo, $userId, $roleId) {
    try {
        // 1. جلب صلاحيات الدور من جدول role_permissions (القيم الافتراضية)
        $rolePermissions = getRolePermissionsFromRolesTable($pdo, $roleId);
        
        // 2. إذا لم توجد صلاحيات للدور، نضيف صلاحيات عرض أساسية لجميع الوحدات النشطة
        if (empty($rolePermissions)) {
            $modules = getModulesList($pdo);
            $insertStmt = $pdo->prepare("
                INSERT INTO user_permissions 
                (user_id, module_id, allow_view, allow_add, allow_edit, allow_delete, 
                 allow_export, allow_print, statistics, manage, cancel, allow_approve, allow_verify, 
                 created_by, is_active) 
                VALUES (?, ?, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, ?, 1)
            ");
            
            foreach ($modules as $module) {
                $insertStmt->execute([$userId, $module['id'], $_SESSION['user_id']]);
            }
        } else {
            // 3. نسخ الصلاحيات من role_permissions إلى user_permissions
            $insertStmt = $pdo->prepare("
                INSERT INTO user_permissions 
                (user_id, module_id, allow_view, allow_add, allow_edit, allow_delete, 
                 allow_export, allow_print, statistics, manage, cancel, allow_approve, allow_verify, 
                 created_by, is_active) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
            ");
            
            foreach ($rolePermissions as $moduleId => $perms) {
                $insertStmt->execute([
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
        }
        
        // 4. تحديث الصلاحيات الفعلية للمستخدم في جدول users (حقل effective_permissions)
        if (isset($GLOBALS['permissions_obj'])) {
            $GLOBALS['permissions_obj']->refreshUserPermissions($userId);
        }
        
        return true;
    } catch (PDOException $e) {
        error_log("Error initializing user permissions: " . $e->getMessage());
        return false;
    }
}

/**
 * تحديث صلاحيات المستخدم الفردية (يتم استدعاؤها عند حفظ الصلاحيات من النموذج)
 */
function updateUserIndividualPermissions($pdo, $userId, $permissionsData) {
    try {
        $pdo->beginTransaction();
        
        // 1. حذف الصلاحيات القديمة للمستخدم من جدول user_permissions
        $deleteStmt = $pdo->prepare("DELETE FROM user_permissions WHERE user_id = ?");
        $deleteStmt->execute([$userId]);
        
        // 2. إضافة الصلاحيات الجديدة
        if (!empty($permissionsData) && is_array($permissionsData)) {
            $insertStmt = $pdo->prepare("
                INSERT INTO user_permissions 
                (user_id, module_id, allow_view, allow_add, allow_edit, allow_delete, 
                 allow_export, allow_print, statistics, manage, cancel, allow_approve, allow_verify, 
                 created_by, is_active) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
            ");
            
            foreach ($permissionsData as $moduleId => $permission) {
                $insertStmt->execute([
                    $userId,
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
        
        // 3. تحديث الصلاحيات الفعلية في جدول users (حقل effective_permissions)
        if (isset($GLOBALS['permissions_obj'])) {
            $GLOBALS['permissions_obj']->refreshUserPermissions($userId);
        }
        
        // 4. إذا كان المستخدم الحالي هو من تم تعديل صلاحياته، قم بتحديث الجلسة
        if ($userId == $_SESSION['user_id']) {
            $_SESSION['user_permissions'] = null; // سيتم إعادة تحميلها في الصفحة التالية
        }
        
        $pdo->commit();
        return true;
        
    } catch (PDOException $e) {
        $pdo->rollBack();
        error_log("Error updating user permissions: " . $e->getMessage());
        return false;
    }
}

// دالة الحصول على قائمة الموظفين - تصحيح: إضافة $pdo كمعامل
function getEmployeesList($pdo, $search = '', $status = '', $department = '', $employeeType = '') {
    try {
        $sql = "SELECT e.*, d.department_name 
                FROM employees e 
                LEFT JOIN departments d ON e.department_id = d.id 
                WHERE 1=1";
        $params = [];
        
        if (!empty($search)) {
            $sql .= " AND (e.first_name LIKE ? OR e.last_name LIKE ? OR e.employee_number LIKE ? OR e.national_id LIKE ? OR e.mobile LIKE ?)";
            $searchTerm = "%$search%";
            $params = array_merge($params, [$searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm]);
        }
        
        if (!empty($status)) {
            $sql .= " AND e.employment_status = ?";
            $params[] = $status;
        }
        
        if (!empty($department)) {
            $sql .= " AND e.department_id = ?";
            $params[] = $department;
        }
        
        if (!empty($employeeType)) {
            $sql .= " AND e.employee_type = ?";
            $params[] = $employeeType;
        }
        
        $sql .= " ORDER BY e.id DESC";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $employees = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        error_log("عدد الموظفين المسترجعين: " . count($employees));
        
        return $employees;
    } catch (Exception $e) {
        error_log("خطأ في استرجاع الموظفين: " . $e->getMessage());
        return [];
    }
}

// =============================================
// معالجة POST (الإجراءات)
// =============================================

$action = $_GET['action'] ?? 'list';
$userId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = cleanInput($_POST);
    
    try {
        switch ($action) {
            case 'add':
                handleAddUser($pdo, $data);
                break;
            case 'edit':
                handleEditUser($pdo, $data, $userId);
                break;
            case 'update_status':
                handleUpdateStatus($pdo, $data, $userId);
                break;
            case 'update_permissions':
                handleUpdatePermissions($pdo, $data, $userId);
                break;
            case 'reset_password':
                handleResetPassword($pdo, $userId);
                break;
            case 'change_password':
                handleChangePassword($pdo, $data, $userId);
                break;
        }
    } catch (Exception $e) {
        showMessage('error', 'حدث خطأ: ');
        echo "<script>window.location.href = 'users.php';</script>";
        exit;
    }
}

// =============================================
// دوال معالجة الإجراءات
// =============================================

/**
 * إضافة مستخدم جديد
 * - ينشئ المستخدم في جدول users
 * - يستدعي initializeUserPermissions لنسخ صلاحيات الدور إلى user_permissions
 */
function handleAddUser($pdo, $data) {
    try {
        $pdo->beginTransaction();
        
        // التحقق من البيانات المطلوبة
        if (empty($data['username'])) {
            showMessage('error', 'يرجى إدخال اسم المستخدم');
            echo "<script>window.location.href = 'users.php?action=add';</script>";
            exit;
        }
        
        if (empty($data['email'])) {
            showMessage('error', 'يرجى إدخال البريد الإلكتروني');
            echo "<script>window.location.href = 'users.php?action=add';</script>";
            exit;
        }
        
        if (empty($data['role_id'])) {
            showMessage('error', 'يرجى اختيار الدور الوظيفي');
            echo "<script>window.location.href = 'users.php?action=add';</script>";
            exit;
        }
        
        if (empty($data['full_name'])) {
            showMessage('error', 'يرجى إدخال الاسم الكامل');
            echo "<script>window.location.href = 'users.php?action=add';</script>";
            exit;
        }
        
        // التحقق من عدم تكرار اسم المستخدم
        $checkStmt = $pdo->prepare("SELECT id FROM users WHERE username = ? AND deleted_at IS NULL");
        $checkStmt->execute([$data['username']]);
        if ($checkStmt->fetch()) {
            showMessage('error', 'اسم المستخدم موجود مسبقاً');
            echo "<script>window.location.href = 'users.php?action=add';</script>";
            exit;
        }
        
        // التحقق من عدم تكرار البريد الإلكتروني
        $checkStmt = $pdo->prepare("SELECT id FROM users WHERE email = ? AND deleted_at IS NULL");
        $checkStmt->execute([$data['email']]);
        if ($checkStmt->fetch()) {
            showMessage('error', 'البريد الإلكتروني موجود مسبقاً');
            echo "<script>window.location.href = 'users.php?action=add';</script>";
            exit;
        }
        
        // كلمة مرور مؤقتة عشوائية قوية (تُعرض مرة واحدة، ويُجبر المستخدم على تغييرها)
        $plainTempPassword = generateTempPassword(10);
        $defaultPassword = password_hash($plainTempPassword, PASSWORD_DEFAULT);
        
        // معالجة ربط الموظف
        $employeeId = !empty($data['employee_id']) ? (int)$data['employee_id'] : null;
        
        // إضافة المستخدم
        $stmt = $pdo->prepare("
            INSERT INTO users 
            (username, password, email, employee_id, role_id, language, timezone, 
             full_name, phone, notes, two_factor_enabled, must_change_password, 
             created_by, updated_by) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)
        ");
        
        $result = $stmt->execute([
            $data['username'],
            $defaultPassword,
            $data['email'],
            $employeeId,
            $data['role_id'],
            $data['language'] ?? 'ar',
            $data['timezone'] ?? 'Asia/Damascus',
            $data['full_name'],
            $data['phone'] ?? null,
            $data['notes'] ?? null,
            isset($data['two_factor_enabled']) ? 1 : 0,
            $_SESSION['user_id'],
            $_SESSION['user_id']
        ]);
        
        if ($result) {
            $newUserId = $pdo->lastInsertId();
            
            // ⭐ الخطوة الأهم: تهيئة صلاحيات المستخدم من جدول role_permissions
            // تقوم بنسخ صلاحيات الدور إلى جدول user_permissions
            initializeUserPermissions($pdo, $newUserId, $data['role_id']);
            
            // تحديث حقل employee_id في جدول الموظفين إذا كان هناك ربط
            if ($employeeId) {
                $updateEmployee = $pdo->prepare("UPDATE employees SET user_id = ? WHERE id = ?");
                $updateEmployee->execute([$newUserId, $employeeId]);
            }
            
            $pdo->commit();
            showMessage('success', 'تم إضافة المستخدم بنجاح - كلمة المرور المؤقتة (انسخها الآن): ' . $plainTempPassword);
            echo "<script>window.location.href = 'users.php';</script>";
            exit;
        }
    } catch (PDOException $e) {
        $pdo->rollBack();
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        echo "<script>window.location.href = 'users.php?action=add';</script>";
        exit;
    }
}

/**
 * تعديل بيانات المستخدم (بدون تعديل الصلاحيات)
 */
function handleEditUser($pdo, $data, $userId) {
    try {
        $pdo->beginTransaction();
        
        // التحقق من وجود المستخدم
        $checkStmt = $pdo->prepare("SELECT id, employee_id, role_id FROM users WHERE id = ? AND deleted_at IS NULL");
        $checkStmt->execute([$userId]);
        $oldUser = $checkStmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$oldUser) {
            showMessage('error', 'المستخدم غير موجود');
            echo "<script>window.location.href = 'users.php';</script>";
            exit;
        }
        
        // التحقق من البيانات المطلوبة
        if (empty($data['username']) || empty($data['email']) || empty($data['role_id']) || empty($data['full_name'])) {
            showMessage('error', 'يرجى ملء جميع الحقول المطلوبة');
            echo "<script>window.location.href = 'users.php?action=edit&id=" . $userId . "';</script>";
            exit;
        }
        
        // التحقق من عدم تكرار اسم المستخدم
        $checkStmt = $pdo->prepare("SELECT id FROM users WHERE username = ? AND id != ? AND deleted_at IS NULL");
        $checkStmt->execute([$data['username'], $userId]);
        if ($checkStmt->fetch()) {
            showMessage('error', 'اسم المستخدم موجود مسبقاً');
            echo "<script>window.location.href = 'users.php?action=edit&id=" . $userId . "';</script>";
            exit;
        }
        
        // التحقق من عدم تكرار البريد الإلكتروني
        $checkStmt = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ? AND deleted_at IS NULL");
        $checkStmt->execute([$data['email'], $userId]);
        if ($checkStmt->fetch()) {
            showMessage('error', 'البريد الإلكتروني موجود مسبقاً');
            echo "<script>window.location.href = 'users.php?action=edit&id=" . $userId . "';</script>";
            exit;
        }
        
        $oldRoleId = $oldUser['role_id'];
        $newRoleId = (int)$data['role_id'];
        
        // معالجة ربط الموظف
        $employeeId = !empty($data['employee_id']) ? (int)$data['employee_id'] : null;
        
        // تحديث بيانات المستخدم
        $stmt = $pdo->prepare("
            UPDATE users SET 
                username = ?, email = ?, employee_id = ?, role_id = ?, 
                language = ?, timezone = ?, full_name = ?, phone = ?, 
                notes = ?, two_factor_enabled = ?, updated_by = ?,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = ?
        ");
        
        $result = $stmt->execute([
            $data['username'],
            $data['email'],
            $employeeId,
            $newRoleId,
            $data['language'] ?? 'ar',
            $data['timezone'] ?? 'Asia/Damascus',
            $data['full_name'],
            $data['phone'] ?? null,
            $data['notes'] ?? null,
            isset($data['two_factor_enabled']) ? 1 : 0,
            $_SESSION['user_id'],
            $userId
        ]);
        
        if ($result) {
            // ⭐ إذا تغير دور المستخدم، نحتاج إلى تحديث صلاحياته
            // نقوم بنسخ صلاحيات الدور الجديد إلى جدول user_permissions
            if ($oldRoleId != $newRoleId) {
                // حذف الصلاحيات القديمة
                $pdo->prepare("DELETE FROM user_permissions WHERE user_id = ?")->execute([$userId]);
                // نسخ الصلاحيات من الدور الجديد
                initializeUserPermissions($pdo, $userId, $newRoleId);
            }
            
            // تحديث ربط الموظف
            if ($oldUser['employee_id'] != $employeeId) {
                if ($oldUser['employee_id']) {
                    $pdo->prepare("UPDATE employees SET user_id = NULL WHERE id = ?")->execute([$oldUser['employee_id']]);
                }
                if ($employeeId) {
                    $pdo->prepare("UPDATE employees SET user_id = ? WHERE id = ?")->execute([$userId, $employeeId]);
                }
            }
            
            // تحديث الصلاحيات الفعلية
            if (isset($GLOBALS['permissions_obj'])) {
                $GLOBALS['permissions_obj']->refreshUserPermissions($userId);
            }
            
            $pdo->commit();
            showMessage('success', 'تم تحديث بيانات المستخدم بنجاح');
            echo "<script>window.location.href = 'users.php';</script>";
            exit;
        }
    } catch (PDOException $e) {
        $pdo->rollBack();
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        echo "<script>window.location.href = 'users.php?action=edit&id=" . $userId . "';</script>";
        exit;
    }
}

/**
 * تحديث حالة المستخدم (تفعيل/تعطيل)
 */
function handleUpdateStatus($pdo, $data, $userId) {
    try {
        $checkStmt = $pdo->prepare("SELECT id FROM users WHERE id = ? AND deleted_at IS NULL");
        $checkStmt->execute([$userId]);
        if (!$checkStmt->fetch()) {
            showMessage('error', 'المستخدم غير موجود');
            echo "<script>window.location.href = 'users.php';</script>";
            exit;
        }
        
        // منع تعطيل المستخدم الحالي
        if ($userId == $_SESSION['user_id']) {
            showMessage('error', 'لا يمكنك تغيير حالة حسابك الخاص');
            echo "<script>window.location.href = 'users.php';</script>";
            exit;
        }
        
        $isActive = isset($_GET['is_active']) ? (int)$_GET['is_active'] : (isset($data['is_active']) ? (int)$data['is_active'] : 0);
        
        $stmt = $pdo->prepare("UPDATE users SET is_active = ?, updated_by = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
        $result = $stmt->execute([$isActive, $_SESSION['user_id'], $userId]);
        
        if ($result) {
            $statusText = $isActive ? 'تفعيل' : 'تعطيل';
            showMessage('success', "تم $statusText المستخدم بنجاح");
        } else {
            showMessage('error', 'حدث خطأ أثناء تحديث حالة المستخدم');
        }
        
        echo "<script>window.location.href = 'users.php';</script>";
        exit;
        
    } catch (PDOException $e) {
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        echo "<script>window.location.href = 'users.php';</script>";
        exit;
    }
}

/**
 * ⭐ تحديث صلاحيات المستخدم الفردية
 * يتم استدعاؤها عند حفظ الصلاحيات من صفحة "صلاحيات المستخدم"
 * تخزن القيم مباشرة في جدول user_permissions
 */
function handleUpdatePermissions($pdo, $data, $userId) {
    try {
        // التحقق من وجود المستخدم
        $checkStmt = $pdo->prepare("SELECT id FROM users WHERE id = ? AND deleted_at IS NULL");
        $checkStmt->execute([$userId]);
        if (!$checkStmt->fetch()) {
            showMessage('error', 'المستخدم غير موجود');
            echo "<script>window.location.href = 'users.php';</script>";
            exit;
        }
        
        // تحديث الصلاحيات الفردية في جدول user_permissions
        $permissionsData = isset($data['permissions']) && is_array($data['permissions']) ? $data['permissions'] : [];
        
        if (updateUserIndividualPermissions($pdo, $userId, $permissionsData)) {
            showMessage('success', 'تم تحديث صلاحيات المستخدم بنجاح');
        } else {
            showMessage('error', 'حدث خطأ أثناء تحديث الصلاحيات');
        }
        
        echo "<script>window.location.href = 'users.php?action=view&id=" . $userId . "';</script>";
        exit;
        
    } catch (PDOException $e) {
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        echo "<script>window.location.href = 'users.php?action=permissions&id=" . $userId . "';</script>";
        exit;
    }
}

/**
 * إعادة تعيين كلمة المرور
 */
function handleResetPassword($pdo, $userId) {
    try {
        $checkStmt = $pdo->prepare("SELECT id, full_name, username FROM users WHERE id = ? AND deleted_at IS NULL");
        $checkStmt->execute([$userId]);
        $user = $checkStmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$user) {
            showMessage('error', 'المستخدم غير موجود');
            echo "<script>window.location.href = 'users.php';</script>";
            exit;
        }
        
        $plainTempPassword = generateTempPassword(10);
        $defaultPassword = password_hash($plainTempPassword, PASSWORD_DEFAULT);
        
        $stmt = $pdo->prepare("UPDATE users SET password = ?, must_change_password = 1, last_password_change = CURRENT_TIMESTAMP, updated_by = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
        $result = $stmt->execute([$defaultPassword, $_SESSION['user_id'], $userId]);
        
        if ($result) {
            showMessage('success', 'تم إعادة تعيين كلمة المرور بنجاح - كلمة المرور المؤقتة (انسخها الآن): ' . $plainTempPassword);
        } else {
            showMessage('error', 'حدث خطأ أثناء إعادة تعيين كلمة المرور');
        }
        
        echo "<script>window.location.href = 'users.php?action=view&id=" . $userId . "';</script>";
        exit;
        
    } catch (PDOException $e) {
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        echo "<script>window.location.href = 'users.php?action=view&id=" . $userId . "';</script>";
        exit;
    }
}

/**
 * تغيير كلمة المرور يدويًا (إدخال المستخدم)
 */
function handleChangePassword($pdo, $data, $userId) {
    try {
        if (empty($data['password']) || empty($data['password_confirm'])) {
            showMessage('error', 'يرجى إدخال كلمة المرور وتأكيدها');
            echo "<script>window.location.href = 'users.php?action=view&id=" . $userId . "';</script>";
            exit;
        }
        if ($data['password'] !== $data['password_confirm']) {
            showMessage('error', 'كلمة المرور غير متطابقة');
            echo "<script>window.location.href = 'users.php?action=view&id=" . $userId . "';</script>";
            exit;
        }
        if (strlen($data['password']) < 6) {
            showMessage('error', 'كلمة المرور يجب أن تكون 6 أحرف على الأقل');
            echo "<script>window.location.href = 'users.php?action=view&id=" . $userId . "';</script>";
            exit;
        }
        
        $hashedPassword = password_hash($data['password'], PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("UPDATE users SET password = ?, updated_by = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND deleted_at IS NULL");
        $result = $stmt->execute([$hashedPassword, $_SESSION['user_id'], $userId]);
        
        if ($result) {
            showMessage('success', 'تم تغيير كلمة المرور بنجاح');
        } else {
            showMessage('error', 'حدث خطأ أثناء تغيير كلمة المرور');
        }
        echo "<script>window.location.href = 'users.php?action=view&id=" . $userId . "';</script>";
        exit;
        
    } catch (PDOException $e) {
        showMessage('error', 'حدث خطأ في قاعدة البيانات');
        echo "<script>window.location.href = 'users.php?action=view&id=" . $userId . "';</script>";
        exit;
    }
}

// =============================================
// تضمين الهيدر
// =============================================
include '../../includes/header.php';
?>
<div class="container-fluid py-3 px-3 px-md-4">
    <?php echo displaySessionMessages(); ?>

    <?php
    if ($action == 'add') {
        showAddUserForm($pdo);
    } elseif ($action == 'edit') {
        showEditUserForm($pdo, $userId);
    } elseif ($action == 'view') {
        showUserDetails($pdo, $userId);
    } elseif ($action == 'permissions') {
        showPermissionsForm($pdo, $userId);
    } else {
        showUsersList($pdo);
    }
    ?>
</div>

<script>
$(document).ready(function() {
    if ($('#employee_id').length) {
        $('#employee_id').select2({
            placeholder: "اختر موظف...",
            allowClear: true,
            width: '100%'
        });
    }
    
    var tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
    tooltipTriggerList.map(function(tooltipTriggerEl) {
        return new bootstrap.Tooltip(tooltipTriggerEl);
    });
});

function confirmDeactivate(userId, username) {
    if (confirm('هل أنت متأكد من تعطيل المستخدم "' + username + '"؟')) {
        window.location.href = 'users.php?action=update_status&id=' + userId + '&is_active=0';
    }
}

function confirmActivate(userId, username) {
    if (confirm('هل أنت متأكد من تفعيل المستخدم "' + username + '"؟')) {
        window.location.href = 'users.php?action=update_status&id=' + userId + '&is_active=1';
    }
}

function deleteEntity(type, id, name) {
    if (!confirm('هل أنت متأكد من حذف (' + name + ') نهائياً؟\n\nسيتم حذف صلاحياته وحسابه.\nلا يمكن التراجع عن هذا الإجراء!')) return;
    var form = document.createElement('form');
    form.method = 'POST'; form.action = '../data_previous/delete_handler.php';
    var f = {csrf_token:'<?php echo generateCSRFToken(); ?>', entity_type:type, entity_id:id};
    for (var k in f) { var i = document.createElement('input'); i.type = 'hidden'; i.name = k; i.value = f[k]; form.appendChild(i); }
    document.body.appendChild(form); form.submit();
}

function resetPassword(userId, username) {
    if (confirm('هل أنت متأكد من إعادة تعيين كلمة المرور للمستخدم "' + username + '"؟ سيتم توليد كلمة مرور مؤقتة تظهر لك مرة واحدة')) {
        window.location.href = 'users.php?action=reset_password&id=' + userId;
    }
}

// دوال إدارة الصلاحيات
function toggleAllPermissions(moduleId, checked) {
    const checkboxes = document.querySelectorAll(`.module-${moduleId}-permission`);
    checkboxes.forEach(checkbox => {
        checkbox.checked = checked;
    });
}

function togglePermission(moduleId, permissionType) {
    const checkbox = document.querySelector(`.module-${moduleId}-${permissionType}`);
    const allCheckbox = document.querySelector(`.module-${moduleId}-all`);
    
    if (!checkbox.checked) {
        if (allCheckbox) allCheckbox.checked = false;
    } else {
        const allPermissions = document.querySelectorAll(`.module-${moduleId}-permission`);
        const allChecked = Array.from(allPermissions).every(cb => cb.checked);
        if (allCheckbox) allCheckbox.checked = allChecked;
    }
}

function toggleAllGroupPermissions(checkbox, groupId) {
    const groupCard = checkbox.closest('.module-group-card');
    if (!groupCard) return;
    const checkboxes = groupCard.querySelectorAll('input[type="checkbox"]');
    checkboxes.forEach(cb => {
        if (cb !== checkbox) {
            cb.checked = checkbox.checked;
        }
    });
}

function selectAllPermissions() {
    if (confirm('هل تريد تحديد جميع الصلاحيات؟')) {
        const checkboxes = document.querySelectorAll('input[type="checkbox"]');
        checkboxes.forEach(cb => cb.checked = true);
    }
}

function deselectAllPermissions() {
    if (confirm('هل تريد إلغاء تحديد جميع الصلاحيات؟')) {
        const checkboxes = document.querySelectorAll('input[type="checkbox"]');
        checkboxes.forEach(cb => cb.checked = false);
    }
}
</script>

<?php
// =============================================
// دوال العرض الرئيسية
// =============================================

/**
 * عرض قائمة المستخدمين
 */
function showUsersList($pdo) {
    $search = $_GET['search'] ?? '';
    $status = $_GET['status'] ?? '';
    $role = $_GET['role'] ?? '';
    
    $sql = "
        SELECT u.*, 
               r.role_name, r.role_name_ar,
               e.first_name as emp_first_name, e.last_name as emp_last_name, e.employee_number,
               e.profile_photo as emp_photo,
               creator.username as created_by_name
        FROM users u
        LEFT JOIN roles r ON u.role_id = r.id
        LEFT JOIN employees e ON u.employee_id = e.id
        LEFT JOIN users creator ON u.created_by = creator.id
        WHERE u.deleted_at IS NULL
    ";
    
    $params = [];
    
    if (!empty($search)) {
        $sql .= " AND (u.username LIKE :search OR u.full_name LIKE :search OR u.email LIKE :search OR u.phone LIKE :search)";
        $params[':search'] = "%$search%";
    }
    
    if ($status !== '') {
        $sql .= " AND u.is_active = :status";
        $params[':status'] = $status;
    }
    
    if (!empty($role)) {
        $sql .= " AND u.role_id = :role";
        $params[':role'] = $role;
    }
    
    $sql .= " ORDER BY COALESCE(NULLIF(TRIM(u.full_name), ''), u.username) COLLATE utf8mb4_general_ci ASC, u.username ASC";
    
    $stmt = $pdo->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->execute();
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $roles = getRolesList($pdo);
    ?>
    
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-people-fill me-2"></i>إدارة المستخدمين</h2>
                <p class="mb-0 small">إدارة المستخدمين وصلاحياتهم في النظام</p>
            </div>
            <?php if (hasPermission('users', 'allow_add')): ?>
            <a href="users.php?action=add" class="btn btn-light"><i class="bi bi-plus-lg me-2"></i>إضافة مستخدم</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="filter-card fade-in-up no-print">
        <form method="GET" class="filter-group">
            <div class="filter-item">
                <label class="filter-label"><i class="bi bi-search"></i> بحث</label>
                <input type="text" class="filter-input" name="search" placeholder="اسم، بريد، هاتف..." value="<?php echo htmlspecialchars($search); ?>">
            </div>
            <div class="filter-item">
                <label class="filter-label"><i class="bi bi-toggle-on"></i> الحالة</label>
                <select class="filter-input" name="status">
                    <option value="">الكل</option>
                    <option value="1" <?php echo $status === '1' ? 'selected' : ''; ?>>مفعل</option>
                    <option value="0" <?php echo $status === '0' ? 'selected' : ''; ?>>معطل</option>
                </select>
            </div>
            <div class="filter-item">
                <label class="filter-label"><i class="bi bi-shield-check"></i> الدور</label>
                <select class="filter-input" name="role">
                    <option value="">الكل</option>
                    <?php foreach ($roles as $roleItem): ?>
                        <option value="<?php echo $roleItem['id']; ?>" <?php echo $role == $roleItem['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($roleItem['role_name_ar']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-item" style="min-width:auto">
                <label class="filter-label">&nbsp;</label>
                <button type="submit" class="btn btn-primary-custom"><i class="bi bi-search me-1"></i>بحث</button>
            </div>
        </form>
    </div>

    <div class="role-grid">
        <?php if (empty($users)): ?>
        <div class="empty-state fade-in-up">
            <i class="bi bi-people-slash"></i>
            <h4>لا توجد نتائج</h4>
            <p class="text-muted small">لم يتم العثور على مستخدمين مطابقين لمعايير البحث</p>
        </div>
        <?php else: ?>
        <?php $loopIdx = 0; foreach ($users as $user): $loopIdx++; ?>
        <div class="role-card fade-in-up" style="animation-delay:<?php echo $loopIdx*0.04; ?>s">
            <div class="role-card-header">
                <div class="d-flex align-items-center gap-3">
                    <?php $uPhotoUrl = (!empty($user['emp_photo']) && file_exists(__DIR__ . '/../../uploads/employees/' . $user['emp_photo'])) ? BASE_URL . '/uploads/employees/' . rawurlencode($user['emp_photo']) : null; ?>
                    <div class="role-icon-box" <?php echo $uPhotoUrl ? 'style="border-radius:50%;overflow:hidden;padding:0;"' : ''; ?>>
                        <?php if ($uPhotoUrl): ?>
                            <img src="<?php echo $uPhotoUrl; ?>" style="width:100%;height:100%;object-fit:cover;" alt="<?php echo htmlspecialchars($user['full_name'] ?? $user['username']); ?>">
                        <?php else: ?>
                            <i class="fas fa-user"></i>
                        <?php endif; ?>
                    </div>
                    <div>
                        <div class="role-name-text"><?php echo htmlspecialchars($user['full_name'] ?? $user['username']); ?></div>
                        <div class="role-key-text"><i class="bi bi-at me-1"></i><?php echo htmlspecialchars($user['username']); ?></div>
                    </div>
                </div>
                <span class="system-badge" style="background:<?php echo $user['is_active'] ? 'rgba(40,167,69,0.15)' : 'rgba(220,53,69,0.15)'; ?>;color:<?php echo $user['is_active'] ? '#28a745' : '#dc3545'; ?>">
                    <i class="bi bi-circle-fill" style="font-size:0.4rem"></i> <?php echo $user['is_active'] ? 'مفعل' : 'معطل'; ?>
                </span>
            </div>
            <div class="role-card-body">
                <div class="role-desc"><?php echo htmlspecialchars($user['email'] ?? '---'); ?></div>
                <div class="role-stats">
                    <span class="role-stat-item"><i class="bi bi-shield-check text-primary"></i><?php echo htmlspecialchars($user['role_name_ar'] ?? $user['role_name'] ?? '---'); ?></span>
                    <span class="role-stat-item"><i class="bi bi-envelope text-success"></i><?php echo htmlspecialchars($user['email'] ?? '---'); ?></span>
                    <?php if ($user['employee_id']): ?>
                    <span class="role-stat-item"><i class="bi bi-person-badge text-info"></i><?php echo htmlspecialchars($user['emp_first_name'] . ' ' . $user['emp_last_name']); ?></span>
                    <?php endif; ?>
                    <span class="role-stat-item"><i class="bi bi-clock text-secondary"></i><?php echo !empty($user['last_login']) ? formatDateTime($user['last_login']) : '---'; ?></span>
                </div>
            </div>
            <div class="role-actions">
                <a href="users.php?action=view&id=<?php echo $user['id']; ?>" class="action-btn view-btn" title="عرض"><i class="bi bi-eye"></i><span>عرض</span></a>
                <?php if (hasPermission('users', 'allow_edit')): ?>
                <a href="users.php?action=edit&id=<?php echo $user['id']; ?>" class="action-btn edit-btn" title="تعديل"><i class="bi bi-pencil"></i><span>تعديل</span></a>
                <a href="users.php?action=permissions&id=<?php echo $user['id']; ?>" class="action-btn perm-btn" title="الصلاحيات"><i class="bi bi-shield-check"></i><span>صلاحيات</span></a>
                <?php if ($user['is_active'] && $user['id'] != $_SESSION['user_id']): ?>
                <button onclick="confirmDeactivate(<?php echo $user['id']; ?>, '<?php echo addslashes($user['full_name'] ?? $user['username']); ?>')" class="action-btn delete-btn" title="تعطيل"><i class="bi bi-person-x"></i><span>تعطيل</span></button>
                <?php endif; ?>
                <?php if (!$user['is_active']): ?>
                <button onclick="confirmActivate(<?php echo $user['id']; ?>, '<?php echo addslashes($user['full_name'] ?? $user['username']); ?>')" class="action-btn" style="border-color:#28a745;color:#28a745" title="تفعيل"><i class="bi bi-person-check"></i><span>تفعيل</span></button>
                <?php endif; ?>
                <?php if (isAdminUser() || hasPermission('users', 'allow_delete')): ?>
                <button onclick="deleteEntity('user', <?php echo $user['id']; ?>, '<?php echo addslashes($user['full_name'] ?? $user['username']); ?>')" class="action-btn delete-btn" title="حذف"><i class="bi bi-trash"></i><span>حذف</span></button>
                <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>
    <?php
}

/**
 * عرض نموذج إضافة مستخدم جديد
 */
function showAddUserForm($pdo) {
    if (!hasPermission('users', 'allow_add')) {
        showMessage('error', 'ليس لديك صلاحية لإضافة مستخدمين');
        echo "<script>window.location.href = 'users.php';</script>";
        exit;
    }
    
    $roles = getRolesList($pdo);
    $employees = getEmployeesList($pdo);
    ?>
    
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-person-plus me-2"></i>إضافة مستخدم جديد</h2>
                <p class="mb-0 small">إضافة حساب جديد للوصول إلى النظام</p>
            </div>
            <a href="users.php" class="btn btn-light"><i class="bi bi-arrow-right me-2"></i>العودة</a>
        </div>
    </div>
    
    <div class="form-card role-card card-item fade-in-up">
        <div class="card-item-header">
            <h5 class="mb-0">إضافة مستخدم جديد</h5>
        </div>
        <div class="card-item-body">
            <form method="POST">
                <input type="hidden" name="action" value="add">
                
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الاسم الكامل <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="full_name" required>
                        <small class="text-muted">الاسم الذي سيظهر في النظام</small>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">اسم المستخدم <span class="text-danger">*</span></label>
                        <div class="input-group">
                            <span class="input-group-text bg-white">@</span>
                            <input type="text" class="form-control" name="username" required>
                        </div>
                    </div>
                </div>
                
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">البريد الإلكتروني <span class="text-danger">*</span></label>
                        <input type="email" class="form-control" name="email" required>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">رقم الهاتف</label>
                        <input type="tel" class="form-control" name="phone">
                    </div>
                </div>
                
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الدور الوظيفي <span class="text-danger">*</span></label>
                        <select class="form-select" name="role_id" required>
                            <option value="">اختر الدور...</option>
                            <?php foreach ($roles as $role): ?>
                                <option value="<?php echo $role['id']; ?>"><?php echo htmlspecialchars($role['role_name_ar']); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <small class="text-muted">سيتم منح المستخدم صلاحيات الدور الأساسية (قابلة للتعديل لاحقاً)</small>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">ربط بموظف</label>
                        <select class="form-select" id="employee_id" name="employee_id">
                            <option value="">بدون ربط بموظف</option>
                            <?php foreach ($employees as $employee): ?>
                                <option value="<?php echo $employee['id']; ?>">
                                    <?php echo htmlspecialchars($employee['employee_number'] . ' - ' . $employee['first_name'] . ' ' . $employee['last_name']); ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">اللغة الافتراضية</label>
                        <select class="form-select" name="language">
                            <option value="ar">العربية</option>
                            <option value="en">English</option>
                        </select>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">المنطقة الزمنية</label>
                        <select class="form-select" name="timezone">
                            <option value="Asia/Damascus">دمشق (+03:00)</option>
                            <option value="Asia/Riyadh">الرياض (+03:00)</option>
                            <option value="Asia/Dubai">دبي (+04:00)</option>
                        </select>
                    </div>
                </div>
                
                <div class="mb-3">
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" id="two_factor_enabled" name="two_factor_enabled">
                        <label class="form-check-label" for="two_factor_enabled">
                            <i class="fas fa-shield-alt text-success me-1"></i>
                            تفعيل المصادقة الثنائية
                        </label>
                    </div>
                </div>
                
                <div class="mb-3">
                    <label class="form-label">ملاحظات</label>
                    <textarea class="form-control" name="notes" rows="3"></textarea>
                </div>
                
                <div class="alert alert-info">
                    <i class="fas fa-info-circle me-2"></i>
                            <strong>ملاحظة:</strong> سيتم توليد كلمة مرور مؤقتة عشوائية تظهر لك مرة واحدة بعد الحفظ، وسيُطلب من المستخدم تغييرها عند أول تسجيل دخول.
                    <br>
                    <strong>الصلاحيات:</strong> سيتم منح المستخدم الصلاحيات الافتراضية لدوره المختار، ويمكن تعديلها لاحقاً من صفحة "إدارة الصلاحيات".
                </div>
                
                <hr>
                <div class="d-flex justify-content-end gap-2">
                    <a href="users.php" class="btn btn-secondary">إلغاء</a>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save ms-2"></i>حفظ المستخدم</button>
                </div>
            </form>
        </div>
    </div>
    <?php
}

/**
 * عرض نموذج تعديل بيانات المستخدم
 */
function showEditUserForm($pdo, $userId) {
    if (!hasPermission('users', 'allow_edit')) {
        showMessage('error', 'ليس لديك صلاحية لتعديل بيانات المستخدمين');
        echo "<script>window.location.href = 'users.php';</script>";
        exit;
    }
    
    $stmt = $pdo->prepare("
        SELECT u.*, e.first_name as emp_first_name, e.last_name as emp_last_name, e.employee_number, e.profile_photo as emp_photo
        FROM users u
        LEFT JOIN employees e ON u.employee_id = e.id
        WHERE u.id = ? AND u.deleted_at IS NULL
    ");
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$user) {
        showMessage('error', 'المستخدم غير موجود');
        echo "<script>window.location.href = 'users.php';</script>";
        exit;
    }
    
    $roles = getRolesList($pdo);
    $employees = getEmployeesList($pdo);
    ?>
    
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-pencil-square me-2"></i>تعديل: <?php echo htmlspecialchars($user['full_name'] ?? $user['username']); ?></h2>
                <p class="mb-0 small">تعديل بيانات المستخدم: <strong><?php echo htmlspecialchars($user['full_name'] ?? $user['username']); ?></strong></p>
            </div>
            <div class="d-flex gap-2">
                <a href="users.php?action=view&id=<?php echo $user['id']; ?>" class="btn btn-light"><i class="bi bi-eye me-2"></i>عرض</a>
                <a href="users.php" class="btn btn-light"><i class="bi bi-arrow-right me-2"></i>العودة</a>
            </div>
        </div>
    </div>
    
    <div class="row">
        <div class="col-md-4">
            <div class="card text-center">
                <div class="card-body">
                    <div class="rounded-circle bg-primary text-white d-flex align-items-center justify-content-center mx-auto mb-3" style="width: 80px; height: 80px; font-size: 2rem;">
                        <?php echo strtoupper(mb_substr($user['full_name'] ?? $user['username'], 0, 1)); ?>
                    </div>
                    <h4><?php echo htmlspecialchars($user['full_name'] ?? $user['username']); ?></h4>
                    <p class="text-muted">@<?php echo htmlspecialchars($user['username']); ?></p>
                    <span class="badge bg-primary"><?php echo htmlspecialchars($user['role_name_ar'] ?? '---'); ?></span>
                    <hr>
                    <button onclick="resetPassword(<?php echo $userId; ?>, '<?php echo addslashes($user['full_name'] ?? $user['username']); ?>')" class="btn btn-outline-warning w-100">
                        <i class="fas fa-key me-2"></i>إعادة تعيين كلمة المرور
                    </button>
                </div>
            </div>
        </div>
        
        <div class="col-md-8">
            <div class="card">
                <div class="card-body">
                    <form method="POST">
                        <input type="hidden" name="action" value="edit">
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">الاسم الكامل <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="full_name" value="<?php echo htmlspecialchars($user['full_name'] ?? ''); ?>" required>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">اسم المستخدم <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="username" value="<?php echo htmlspecialchars($user['username']); ?>" required>
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">البريد الإلكتروني <span class="text-danger">*</span></label>
                                <input type="email" class="form-control" name="email" value="<?php echo htmlspecialchars($user['email'] ?? ''); ?>" required>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">رقم الهاتف</label>
                                <input type="tel" class="form-control" name="phone" value="<?php echo htmlspecialchars($user['phone'] ?? ''); ?>">
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">الدور الوظيفي <span class="text-danger">*</span></label>
                                <select class="form-select" name="role_id" required>
                                    <?php foreach ($roles as $role): ?>
                                        <option value="<?php echo $role['id']; ?>" <?php echo $user['role_id'] == $role['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($role['role_name_ar']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <small class="text-muted">تغيير الدور سيؤدي إلى تحديث صلاحيات المستخدم إلى صلاحيات الدور الجديد</small>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">ربط بموظف</label>
                                <select class="form-select" id="employee_id" name="employee_id">
                                    <option value="">بدون ربط بموظف</option>
                                    <?php foreach ($employees as $employee): ?>
                                        <option value="<?php echo $employee['id']; ?>" <?php echo $user['employee_id'] == $employee['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($employee['employee_number'] . ' - ' . $employee['first_name'] . ' ' . $employee['last_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">اللغة الافتراضية</label>
                                <select class="form-select" name="language">
                                    <option value="ar" <?php echo ($user['language'] ?? 'ar') == 'ar' ? 'selected' : ''; ?>>العربية</option>
                                    <option value="en" <?php echo ($user['language'] ?? '') == 'en' ? 'selected' : ''; ?>>English</option>
                                </select>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">المنطقة الزمنية</label>
                                <select class="form-select" name="timezone">
                                    <option value="Asia/Damascus" <?php echo ($user['timezone'] ?? '') == 'Asia/Damascus' ? 'selected' : ''; ?>>دمشق (+03:00)</option>
                                    <option value="Asia/Riyadh" <?php echo ($user['timezone'] ?? '') == 'Asia/Riyadh' ? 'selected' : ''; ?>>الرياض (+03:00)</option>
                                </select>
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" id="two_factor_enabled" name="two_factor_enabled" <?php echo !empty($user['two_factor_enabled']) ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="two_factor_enabled">تفعيل المصادقة الثنائية</label>
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">ملاحظات</label>
                            <textarea class="form-control" name="notes" rows="3"><?php echo htmlspecialchars($user['notes'] ?? ''); ?></textarea>
                        </div>
                        
                        <div class="mb-3 form-check">
                            <input class="form-check-input" type="checkbox" name="is_active" id="is_active" <?php echo $user['is_active'] ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="is_active">نشط</label>
                        </div>
                        
                        <hr>
                        <div class="d-flex justify-content-end gap-2">
                            <a href="users.php" class="btn btn-secondary">إلغاء</a>
                            <button type="submit" class="btn btn-primary"><i class="fas fa-save ms-2"></i>حفظ التعديلات</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <?php
}

/**
 * عرض تفاصيل المستخدم
 */
function showUserDetails($pdo, $userId) {
    $stmt = $pdo->prepare("
        SELECT u.*, 
               r.role_name, r.role_name_ar,
               e.first_name as emp_first_name, e.last_name as emp_last_name, e.employee_number, e.job_title, e.job_title_ar,
               e.profile_photo as emp_photo,
               creator.username as created_by_name,
               updater.username as updated_by_name
        FROM users u
        LEFT JOIN roles r ON u.role_id = r.id
        LEFT JOIN employees e ON u.employee_id = e.id
        LEFT JOIN users creator ON u.created_by = creator.id
        LEFT JOIN users updater ON u.updated_by = updater.id
        WHERE u.id = ? AND u.deleted_at IS NULL
    ");
    $stmt->execute([$userId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$user) {
        showMessage('error', 'المستخدم غير موجود');
        echo "<script>window.location.href = 'users.php';</script>";
        exit;
    }
    ?>
    
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-person me-2"></i>تفاصيل المستخدم</h2>
                <p class="mb-0 small">عرض جميع معلومات المستخدم: <strong><?php echo htmlspecialchars($user['full_name'] ?? $user['username']); ?></strong></p>
            </div>
            <div class="d-flex gap-2">
                <?php if (hasPermission('users', 'allow_edit')): ?>
                <a href="users.php?action=edit&id=<?php echo $userId; ?>" class="btn btn-light"><i class="bi bi-pencil me-2"></i>تعديل</a>
                <a href="users.php?action=permissions&id=<?php echo $userId; ?>" class="btn btn-light"><i class="bi bi-shield-check me-2"></i>الصلاحيات</a>
                <button class="btn btn-light" data-bs-toggle="modal" data-bs-target="#changePasswordModal"><i class="bi bi-key me-2"></i>تغيير كلمة المرور</button>
                <?php endif; ?>
                <a href="users.php" class="btn btn-light"><i class="bi bi-arrow-right me-2"></i>العودة</a>
            </div>
        </div>
    </div>
    
    <div class="row">
        <div class="col-md-4">
            <div class="role-card fade-in-up text-center">
                <div class="role-card-header" style="display:block;text-align:center">
                    <?php $uPhotoUrl = (!empty($user['emp_photo']) && file_exists(__DIR__ . '/../../uploads/employees/' . $user['emp_photo'])) ? BASE_URL . '/uploads/employees/' . rawurlencode($user['emp_photo']) : null; ?>
                    <div class="role-icon-box mx-auto" style="width:72px;height:72px;font-size:2rem;border-radius:50%;<?php echo $uPhotoUrl ? 'overflow:hidden;padding:0;' : ''; ?>">
                        <?php if ($uPhotoUrl): ?>
                            <img src="<?php echo $uPhotoUrl; ?>" style="width:100%;height:100%;object-fit:cover;" alt="<?php echo htmlspecialchars($user['full_name'] ?? $user['username']); ?>">
                        <?php else: ?>
                            <?php echo strtoupper(mb_substr($user['full_name'] ?? $user['username'], 0, 1)); ?>
                        <?php endif; ?>
                    </div>
                    <div class="role-name-text mt-2" style="font-size:1.1rem"><?php echo htmlspecialchars($user['full_name'] ?? $user['username']); ?></div>
                    <div class="role-key-text">@<?php echo htmlspecialchars($user['username']); ?></div>
                </div>
                <div class="role-card-body">
                    <span class="system-badge" style="background:<?php echo $user['is_active'] ? 'rgba(40,167,69,0.15)' : 'rgba(220,53,69,0.15)'; ?>;color:<?php echo $user['is_active'] ? '#28a745' : '#dc3545'; ?>;font-size:0.75rem">
                        <i class="bi bi-circle-fill" style="font-size:0.4rem"></i> <?php echo $user['is_active'] ? 'مفعل' : 'معطل'; ?>
                    </span>
                    <?php if ($user['two_factor_enabled']): ?>
                    <span class="system-badge me-1" style="background:rgba(23,162,184,0.15);color:#17a2b8;font-size:0.75rem"><i class="bi bi-shield-check"></i> مصادقة ثنائية</span>
                    <?php endif; ?>
                    <div class="role-stats justify-content-center mt-3">
                        <span class="role-stat-item"><i class="bi bi-shield-check text-primary"></i><?php echo htmlspecialchars($user['role_name_ar'] ?? $user['role_name'] ?? '---'); ?></span>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="col-md-8">
            <div class="form-card role-card card-item fade-in-up">
                <div class="card-item-body">
                    <div class="row">
                        <div class="col-md-6">
                            <h5 class="fw-bold mb-3"><i class="bi bi-info-circle text-success me-2"></i>المعلومات الأساسية</h5>
                            <div class="role-stat-item d-flex justify-content-between mb-2" style="border-radius:8px;padding:0.5rem 0.75rem;background:var(--light);border:none;width:100%">
                                <span class="fw-bold" style="font-size:0.75rem;color:var(--secondary)">الاسم الكامل</span>
                                <span><?php echo htmlspecialchars($user['full_name'] ?? '---'); ?></span>
                            </div>
                            <div class="role-stat-item d-flex justify-content-between mb-2" style="border-radius:8px;padding:0.5rem 0.75rem;background:var(--light);border:none;width:100%">
                                <span class="fw-bold" style="font-size:0.75rem;color:var(--secondary)">اسم المستخدم</span>
                                <span>@<?php echo htmlspecialchars($user['username']); ?></span>
                            </div>
                            <div class="role-stat-item d-flex justify-content-between mb-2" style="border-radius:8px;padding:0.5rem 0.75rem;background:var(--light);border:none;width:100%">
                                <span class="fw-bold" style="font-size:0.75rem;color:var(--secondary)">البريد الإلكتروني</span>
                                <span><?php echo htmlspecialchars($user['email'] ?? '---'); ?></span>
                            </div>
                            <div class="role-stat-item d-flex justify-content-between mb-2" style="border-radius:8px;padding:0.5rem 0.75rem;background:var(--light);border:none;width:100%">
                                <span class="fw-bold" style="font-size:0.75rem;color:var(--secondary)">رقم الهاتف</span>
                                <span><?php echo htmlspecialchars($user['phone'] ?? '---'); ?></span>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <h5 class="fw-bold mb-3"><i class="bi bi-briefcase text-warning me-2"></i>معلومات الوظيفة</h5>
                            <div class="role-stat-item d-flex justify-content-between mb-2" style="border-radius:8px;padding:0.5rem 0.75rem;background:var(--light);border:none;width:100%">
                                <span class="fw-bold" style="font-size:0.75rem;color:var(--secondary)">الدور الوظيفي</span>
                                <span><?php echo htmlspecialchars($user['role_name_ar'] ?? $user['role_name'] ?? '---'); ?></span>
                            </div>
                            <?php if ($user['employee_id']): ?>
                            <div class="role-stat-item d-flex justify-content-between mb-2" style="border-radius:8px;padding:0.5rem 0.75rem;background:var(--light);border:none;width:100%">
                                <span class="fw-bold" style="font-size:0.75rem;color:var(--secondary)">الموظف المرتبط</span>
                                <span><?php echo htmlspecialchars($user['emp_first_name'] . ' ' . $user['emp_last_name']); ?></span>
                            </div>
                            <div class="role-stat-item d-flex justify-content-between mb-2" style="border-radius:8px;padding:0.5rem 0.75rem;background:var(--light);border:none;width:100%">
                                <span class="fw-bold" style="font-size:0.75rem;color:var(--secondary)">الرقم الوظيفي</span>
                                <span><?php echo htmlspecialchars($user['employee_number'] ?? ''); ?></span>
                            </div>
                            <?php else: ?>
                            <div class="role-stat-item d-flex justify-content-between mb-2" style="border-radius:8px;padding:0.5rem 0.75rem;background:var(--light);border:none;width:100%">
                                <span class="fw-bold" style="font-size:0.75rem;color:var(--secondary)">الموظف المرتبط</span>
                                <span class="text-muted">غير مرتبط</span>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                    
                    <hr class="my-4">
                    
                    <div class="row">
                        <div class="col-md-6">
                            <h5 class="fw-bold mb-3"><i class="bi bi-gear text-info me-2"></i>الإعدادات</h5>
                            <div class="role-stat-item d-flex justify-content-between mb-2" style="border-radius:8px;padding:0.5rem 0.75rem;background:var(--light);border:none;width:100%">
                                <span class="fw-bold" style="font-size:0.75rem;color:var(--secondary)">اللغة</span>
                                <span><?php echo $user['language'] == 'ar' ? 'العربية' : ($user['language'] == 'en' ? 'English' : 'العربية'); ?></span>
                            </div>
                            <div class="role-stat-item d-flex justify-content-between mb-2" style="border-radius:8px;padding:0.5rem 0.75rem;background:var(--light);border:none;width:100%">
                                <span class="fw-bold" style="font-size:0.75rem;color:var(--secondary)">المنطقة الزمنية</span>
                                <span><?php echo htmlspecialchars($user['timezone'] ?? 'Asia/Damascus'); ?></span>
                            </div>
                            <div class="role-stat-item d-flex justify-content-between mb-2" style="border-radius:8px;padding:0.5rem 0.75rem;background:var(--light);border:none;width:100%">
                                <span class="fw-bold" style="font-size:0.75rem;color:var(--secondary)">المصادقة الثنائية</span>
                                <span><?php echo $user['two_factor_enabled'] ? 'مفعلة' : 'غير مفعلة'; ?></span>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <h5 class="fw-bold mb-3"><i class="bi bi-clock-history text-secondary me-2"></i>معلومات النظام</h5>
                            <div class="role-stat-item d-flex justify-content-between mb-2" style="border-radius:8px;padding:0.5rem 0.75rem;background:var(--light);border:none;width:100%">
                                <span class="fw-bold" style="font-size:0.75rem;color:var(--secondary)">آخر دخول</span>
                                <span><?php echo formatDateTime($user['last_login']); ?></span>
                            </div>
                            <div class="role-stat-item d-flex justify-content-between mb-2" style="border-radius:8px;padding:0.5rem 0.75rem;background:var(--light);border:none;width:100%">
                                <span class="fw-bold" style="font-size:0.75rem;color:var(--secondary)">تاريخ الإنشاء</span>
                                <span><?php echo formatDateTime($user['created_at']); ?></span>
                            </div>
                            <div class="role-stat-item d-flex justify-content-between mb-2" style="border-radius:8px;padding:0.5rem 0.75rem;background:var(--light);border:none;width:100%">
                                <span class="fw-bold" style="font-size:0.75rem;color:var(--secondary)">تم الإنشاء بواسطة</span>
                                <span><?php echo htmlspecialchars($user['created_by_name'] ?? '---'); ?></span>
                            </div>
                            <div class="role-stat-item d-flex justify-content-between mb-2" style="border-radius:8px;padding:0.5rem 0.75rem;background:var(--light);border:none;width:100%">
                                <span class="fw-bold" style="font-size:0.75rem;color:var(--secondary)">آخر تحديث</span>
                                <span><?php echo formatDateTime($user['updated_at']); ?></span>
                            </div>
                        </div>
                    </div>
                    
                    <?php if (!empty($user['notes'])): ?>
                    <hr class="my-4">
                    <h5 class="fw-bold"><i class="bi bi-sticky text-secondary me-2"></i>ملاحظات</h5>
                    <div class="role-stat-item mt-2" style="border-radius:8px;padding:0.75rem;background:var(--light);border:none;width:100%">
                        <?php echo nl2br(htmlspecialchars($user['notes'])); ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Change Password Modal -->
    <?php if (hasPermission('users', 'allow_edit')): ?>
    <div class="modal fade" id="changePasswordModal" tabindex="-1">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="POST" action="users.php?action=change_password&id=<?php echo $userId; ?>">
                    <div class="modal-header">
                        <h5 class="modal-title"><i class="bi bi-key me-2"></i>تغيير كلمة المرور</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label">كلمة المرور الجديدة</label>
                            <input type="password" class="form-control" name="password" id="newPassword" required minlength="6">
                        </div>
                        <div class="mb-3">
                            <label class="form-label">تأكيد كلمة المرور</label>
                            <input type="password" class="form-control" name="password_confirm" id="passwordConfirm" required minlength="6">
                            <div class="invalid-feedback" id="passwordMismatch">كلمة المرور غير متطابقة</div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                        <button type="submit" class="btn btn-primary" id="submitPassword">حفظ</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <script>
    document.getElementById('changePasswordModal')?.addEventListener('submit', function(e) {
        const pwd = document.getElementById('newPassword').value;
        const confirm = document.getElementById('passwordConfirm').value;
        if (pwd !== confirm) {
            e.preventDefault();
            document.getElementById('passwordConfirm').classList.add('is-invalid');
            document.getElementById('passwordMismatch').style.display = 'block';
        }
    });
    document.getElementById('passwordConfirm')?.addEventListener('input', function() {
        this.classList.remove('is-invalid');
        document.getElementById('passwordMismatch').style.display = 'none';
    });
    </script>
    <?php endif; ?>
    <?php
}

/**
 * ⭐ عرض نموذج إدارة صلاحيات المستخدم
 * يعرض:
 * 1. صلاحيات المستخدم الفردية (المخزنة في user_permissions)
 * 2. صلاحيات الدور الأساسية (من role_permissions) كمرجع
 */
function showPermissionsForm($pdo, $userId) {
    if (!hasPermission('users', 'allow_edit')) {
        showMessage('error', 'ليس لديك صلاحية لإدارة صلاحيات المستخدمين');
        echo "<script>window.location.href = 'users.php';</script>";
        exit;
    }
    
    // جلب بيانات المستخدم
    $userStmt = $pdo->prepare("
        SELECT u.id, u.full_name, u.username, r.role_name_ar, u.role_id 
        FROM users u 
        LEFT JOIN roles r ON u.role_id = r.id 
        WHERE u.id = ? AND u.deleted_at IS NULL
    ");
    $userStmt->execute([$userId]);
    $user = $userStmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$user) {
        showMessage('error', 'المستخدم غير موجود');
        echo "<script>window.location.href = 'users.php';</script>";
        exit;
    }
    
    // جلب الوحدات النمطية
    $modules = getModulesList($pdo);
    
    // جلب صلاحيات المستخدم الفردية (من user_permissions)
    $userPermissions = getUserPermissionsData($pdo, $userId);
    
    // جلب صلاحيات الدور الأساسية (من role_permissions) لعرضها كمرجع
    $rolePermissions = getRolePermissionsFromRolesTable($pdo, $user['role_id']);
    
    // تجميع الوحدات حسب المجموعات
    $parentModules = [];
    $childModules = [];
    
    foreach ($modules as $module) {
        if (empty($module['parent_id']) || $module['parent_id'] == 0) {
            $parentModules[] = $module;
        } else {
            $childModules[$module['parent_id']][] = $module;
        }
    }
    ?>
    
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h2 class="mb-1"><i class="fas fa-key text-warning ms-2"></i>إدارة صلاحيات المستخدم</h2>
            <p class="text-muted mb-0">
                تعيين صلاحيات الوصول للمستخدم: <strong><?php echo htmlspecialchars($user['full_name'] ?? $user['username']); ?></strong>
                (الدور: <?php echo htmlspecialchars($user['role_name_ar'] ?? '---'); ?>)
            </p>
        </div>
        <div>
            <a href="users.php?action=view&id=<?php echo $userId; ?>" class="btn btn-outline-secondary"><i class="fas fa-arrow-right ms-2"></i>العودة للتفاصيل</a>
        </div>
    </div>
    
    <!-- تبويبين: صلاحيات المستخدم الفردية + صلاحيات الدور كمرجع -->
    <ul class="nav nav-tabs mb-4" id="permissionsTab" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active" id="user-permissions-tab" data-bs-toggle="tab" data-bs-target="#user-permissions" type="button" role="tab">
                <i class="fas fa-user me-2"></i>صلاحيات المستخدم (الفردية)
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="role-permissions-tab" data-bs-toggle="tab" data-bs-target="#role-permissions" type="button" role="tab">
                <i class="fas fa-users me-2"></i>صلاحيات الدور (المرجع)
            </button>
        </li>
    </ul>
    
    <div class="tab-content">
        <!-- التبويب 1: صلاحيات المستخدم الفردية (قابلة للتعديل) -->
        <div class="tab-pane fade show active" id="user-permissions" role="tabpanel">
            <div class="card">
                <div class="card-body">
                    <div class="alert alert-info">
                        <i class="fas fa-info-circle me-2"></i>
                        <strong>ملاحظة:</strong> هذه الصلاحيات خاصة بهذا المستخدم فقط. التعديلات هنا لا تؤثر على صلاحيات الدور الأساسية.
                        يمكنك تعديل الصلاحيات الفردية حسب احتياجات المستخدم.
                    </div>
                    
                    <form method="POST" action="users.php?action=update_permissions&id=<?php echo $userId; ?>">
                        <div class="d-flex justify-content-between align-items-center mb-4">
                            <div class="btn-group">
                                <button type="button" onclick="selectAllPermissions()" class="btn btn-success btn-sm">
                                    <i class="fas fa-check-square me-2"></i>تحديد الكل
                                </button>
                                <button type="button" onclick="deselectAllPermissions()" class="btn btn-danger btn-sm">
                                    <i class="fas fa-times-circle me-2"></i>إلغاء الكل
                                </button>
                            </div>
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-save me-2"></i>حفظ صلاحيات المستخدم
                            </button>
                        </div>
                        
                        <?php foreach ($parentModules as $parent): ?>
                            <?php $groupModules = $childModules[$parent['id']] ?? []; ?>
                            <?php if (empty($groupModules)) continue; ?>
                            
                            <div class="card module-group-card mb-3">
                                <div class="card-header bg-light">
                                    <div class="form-check">
                                        <input class="form-check-input" type="checkbox" onchange="toggleAllGroupPermissions(this, 'group-<?php echo $parent['id']; ?>')">
                                        <label class="form-check-label fw-bold">
                                            <i class="<?php echo htmlspecialchars($parent['icon'] ?? 'fas fa-folder'); ?> me-2"></i>
                                            <?php echo htmlspecialchars($parent['module_name_ar'] ?? $parent['module_name']); ?>
                                        </label>
                                    </div>
                                </div>
                                <div class="card-body">
                                    <div class="table-responsive">
                                        <table class="table table-bordered table-hover">
                                            <thead class="table-light">
                                                <tr>
                                                    <th width="25%">الوحدة النمطية</th>
                                                    <th width="7%"><small>عرض</small></th>
                                                    <th width="7%"><small>إضافة</small></th>
                                                    <th width="7%"><small>تعديل</small></th>
                                                    <th width="7%"><small>حذف</small></th>
                                                    <th width="7%"><small>تصدير</small></th>
                                                    <th width="7%"><small>طباعة</small></th>
                                                    <th width="7%"><small>إعتماد</small></th>
                                                    <th width="7%"><small>تحقق</small></th>
                                                    <th width="7%"><small>إحصائيات</small></th>
                                                    <th width="7%"><small>إدارة</small></th>
                                                    <th width="7%"><small>إلغاء</small></th>
                                                    <th width="7%"><small>الكل</small></th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php foreach ($groupModules as $module): 
                                                    $perm = $userPermissions[$module['id']] ?? [];
                                                ?>
                                                    <tr>
                                                        <td class="text-start">
                                                            <strong><?php echo htmlspecialchars($module['module_name_ar'] ?? $module['module_name']); ?></strong>
                                                            <?php if (!empty($module['description_ar'])): ?>
                                                                <br><small class="text-muted"><?php echo htmlspecialchars($module['description_ar']); ?></small>
                                                            <?php endif; ?>
                                                        </td>
                                                        <td class="text-center">
                                                            <input type="checkbox" name="permissions[<?php echo $module['id']; ?>][allow_view]" 
                                                                   value="1" class="module-<?php echo $module['id']; ?>-permission"
                                                                   onchange="togglePermission(<?php echo $module['id']; ?>, 'allow_view')"
                                                                   <?php echo !empty($perm['allow_view']) ? 'checked' : ''; ?>>
                                                        </td>
                                                        <td class="text-center">
                                                            <input type="checkbox" name="permissions[<?php echo $module['id']; ?>][allow_add]" 
                                                                   value="1" class="module-<?php echo $module['id']; ?>-permission"
                                                                   onchange="togglePermission(<?php echo $module['id']; ?>, 'allow_add')"
                                                                   <?php echo !empty($perm['allow_add']) ? 'checked' : ''; ?>>
                                                        </td>
                                                        <td class="text-center">
                                                            <input type="checkbox" name="permissions[<?php echo $module['id']; ?>][allow_edit]" 
                                                                   value="1" class="module-<?php echo $module['id']; ?>-permission"
                                                                   onchange="togglePermission(<?php echo $module['id']; ?>, 'allow_edit')"
                                                                   <?php echo !empty($perm['allow_edit']) ? 'checked' : ''; ?>>
                                                        </td>
                                                        <td class="text-center">
                                                            <input type="checkbox" name="permissions[<?php echo $module['id']; ?>][allow_delete]" 
                                                                   value="1" class="module-<?php echo $module['id']; ?>-permission"
                                                                   onchange="togglePermission(<?php echo $module['id']; ?>, 'allow_delete')"
                                                                   <?php echo !empty($perm['allow_delete']) ? 'checked' : ''; ?>>
                                                        </td>
                                                        <td class="text-center">
                                                            <input type="checkbox" name="permissions[<?php echo $module['id']; ?>][allow_export]" 
                                                                   value="1" class="module-<?php echo $module['id']; ?>-permission"
                                                                   onchange="togglePermission(<?php echo $module['id']; ?>, 'allow_export')"
                                                                   <?php echo !empty($perm['allow_export']) ? 'checked' : ''; ?>>
                                                        </td>
                                                        <td class="text-center">
                                                            <input type="checkbox" name="permissions[<?php echo $module['id']; ?>][allow_print]" 
                                                                   value="1" class="module-<?php echo $module['id']; ?>-permission"
                                                                   onchange="togglePermission(<?php echo $module['id']; ?>, 'allow_print')"
                                                                   <?php echo !empty($perm['allow_print']) ? 'checked' : ''; ?>>
                                                        </td>
                                                        <td class="text-center">
                                                            <input type="checkbox" name="permissions[<?php echo $module['id']; ?>][allow_approve]" 
                                                                   value="1" class="module-<?php echo $module['id']; ?>-permission"
                                                                   onchange="togglePermission(<?php echo $module['id']; ?>, 'allow_approve')"
                                                                   <?php echo !empty($perm['allow_approve']) ? 'checked' : ''; ?>>
                                                        </td>
                                                        <td class="text-center">
                                                            <input type="checkbox" name="permissions[<?php echo $module['id']; ?>][allow_verify]" 
                                                                   value="1" class="module-<?php echo $module['id']; ?>-permission"
                                                                   onchange="togglePermission(<?php echo $module['id']; ?>, 'allow_verify')"
                                                                   <?php echo !empty($perm['allow_verify']) ? 'checked' : ''; ?>>
                                                        </td>
                                                        <td class="text-center">
                                                            <input type="checkbox" name="permissions[<?php echo $module['id']; ?>][statistics]" 
                                                                   value="1" class="module-<?php echo $module['id']; ?>-permission"
                                                                   onchange="togglePermission(<?php echo $module['id']; ?>, 'statistics')"
                                                                   <?php echo !empty($perm['statistics']) ? 'checked' : ''; ?>>
                                                        </td>
                                                        <td class="text-center">
                                                            <input type="checkbox" name="permissions[<?php echo $module['id']; ?>][manage]" 
                                                                   value="1" class="module-<?php echo $module['id']; ?>-permission"
                                                                   onchange="togglePermission(<?php echo $module['id']; ?>, 'manage')"
                                                                   <?php echo !empty($perm['manage']) ? 'checked' : ''; ?>>
                                                        </td>
                                                        <td class="text-center">
                                                            <input type="checkbox" name="permissions[<?php echo $module['id']; ?>][cancel]" 
                                                                   value="1" class="module-<?php echo $module['id']; ?>-permission"
                                                                   onchange="togglePermission(<?php echo $module['id']; ?>, 'cancel')"
                                                                   <?php echo !empty($perm['cancel']) ? 'checked' : ''; ?>>
                                                        </td>
                                                        <td class="text-center">
                                                            <input type="checkbox" class="module-<?php echo $module['id']; ?>-all"
                                                                   onchange="toggleAllPermissions(<?php echo $module['id']; ?>, this.checked)">
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                        
                        <div class="d-flex justify-content-between mt-4">
                            <a href="users.php?action=view&id=<?php echo $userId; ?>" class="btn btn-secondary">
                                <i class="fas fa-times me-2"></i>إلغاء
                            </a>
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-save me-2"></i>حفظ صلاحيات المستخدم
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        
        <!-- التبويب 2: صلاحيات الدور الأساسية (عرض فقط - غير قابلة للتعديل هنا) -->
        <div class="tab-pane fade" id="role-permissions" role="tabpanel">
            <div class="card">
                <div class="card-body">
                    <div class="alert alert-secondary">
                        <i class="fas fa-info-circle me-2"></i>
                        <strong>صلاحيات الدور الأساسية:</strong> هذه هي الصلاحيات الافتراضية لدور 
                        <strong><?php echo htmlspecialchars($user['role_name_ar']); ?></strong>.
                        <br>
                        <small>يمكن تعديل هذه الصلاحيات من <a href="../roles/role_permissions.php?id=<?php echo $user['role_id']; ?>" target="_blank">إدارة صلاحيات الأدوار</a>.</small>
                    </div>
                    
                    <div class="table-responsive">
                        <table class="table table-bordered">
                            <thead class="table-light">
                                <tr>
                                    <th>الوحدة النمطية</th>
                                    <th class="text-center">عرض</th>
                                    <th class="text-center">إضافة</th>
                                    <th class="text-center">تعديل</th>
                                    <th class="text-center">حذف</th>
                                    <th class="text-center">تصدير</th>
                                    <th class="text-center">طباعة</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($modules as $module): 
                                    $rolePerm = $rolePermissions[$module['id']] ?? [];
                                ?>
                                <tr>
                                    <td>
                                        <strong><?php echo htmlspecialchars($module['module_name_ar'] ?? $module['module_name']); ?></strong>
                                    </td>
                                    <td class="text-center">
                                        <?php if (!empty($rolePerm['allow_view'])): ?>
                                            <i class="fas fa-check-circle text-success fa-lg"></i>
                                        <?php else: ?>
                                            <i class="fas fa-times-circle text-danger fa-lg"></i>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if (!empty($rolePerm['allow_add'])): ?>
                                            <i class="fas fa-check-circle text-success fa-lg"></i>
                                        <?php else: ?>
                                            <i class="fas fa-times-circle text-danger fa-lg"></i>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if (!empty($rolePerm['allow_edit'])): ?>
                                            <i class="fas fa-check-circle text-success fa-lg"></i>
                                        <?php else: ?>
                                            <i class="fas fa-times-circle text-danger fa-lg"></i>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if (!empty($rolePerm['allow_delete'])): ?>
                                            <i class="fas fa-check-circle text-success fa-lg"></i>
                                        <?php else: ?>
                                            <i class="fas fa-times-circle text-danger fa-lg"></i>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if (!empty($rolePerm['allow_export'])): ?>
                                            <i class="fas fa-check-circle text-success fa-lg"></i>
                                        <?php else: ?>
                                            <i class="fas fa-times-circle text-danger fa-lg"></i>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if (!empty($rolePerm['allow_print'])): ?>
                                            <i class="fas fa-check-circle text-success fa-lg"></i>
                                        <?php else: ?>
                                            <i class="fas fa-times-circle text-danger fa-lg"></i>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php
}

include '../../includes/footer.php';
?>