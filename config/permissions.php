<?php
// config/permissions.php
/**
 * كلاس إدارة الصلاحيات - النسخة المتطورة
 * يعتمد بشكل كامل على جدول user_permissions للصلاحيات الفردية
 */
class Permissions {
    /** الأعمدة المسموح بها فقط في الشروط الديناميكية على جداول الصلاحيات */
    private const ALLOWED_PERMISSION_COLUMNS = [
        'allow_view', 'allow_add', 'allow_edit', 'allow_delete', 'allow_export',
        'allow_print', 'statistics', 'manage', 'cancel', 'allow_approve', 'allow_verify',
    ];

    private $pdo;
    private $cache = [];
    
    /**
     * Constructor
     * @param PDO $pdo اتصال قاعدة البيانات
     */
    public function __construct($pdo) {
        $this->pdo = $pdo;
    }
    
    /**
     * الحصول على الصلاحيات الفعلية للمستخدم (من جدول user_permissions فقط)
     * @param int $user_id معرف المستخدم
     * @return array مصفوفة الصلاحيات
     */
    public function getUserEffectivePermissions($user_id) {
        if (isset($this->cache['user_' . $user_id])) {
            return $this->cache['user_' . $user_id];
        }
        
        try {
            // التحقق من كون المستخدم SUPER_ADMIN
            if ($this->isUserSuperAdmin($user_id)) {
                $permissions = $this->buildSuperAdminPermissions();
                $this->cache['user_' . $user_id] = $permissions;
                return $permissions;
            }
            
            // صلاحيات المستخدم الفردية
            $stmt = $this->pdo->prepare("
                SELECT up.*, m.module_key, m.module_name_ar, m.id as module_id
                FROM user_permissions up
                JOIN modules m ON up.module_id = m.id
                WHERE up.user_id = ? AND up.is_active = 1 AND m.is_active = 1
                ORDER BY m.sort_order, m.id
            ");
            $stmt->execute([$user_id]);
            $userPerms = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // صلاحيات الدور (role_permissions) — الأساس، تُضاف إليها صلاحيات المستخدم
            $permCols = self::ALLOWED_PERMISSION_COLUMNS;
            $stmtRole = $this->pdo->prepare("
                SELECT rp." . implode(', rp.', $permCols) . ", m.module_key, m.module_name_ar, m.id as module_id
                FROM role_permissions rp
                JOIN modules m ON rp.module_id = m.id
                JOIN users u ON u.role_id = rp.role_id
                WHERE u.id = ? AND rp.is_active = 1 AND m.is_active = 1 AND u.is_active = 1
                ORDER BY m.sort_order, m.id
            ");
            $stmtRole->execute([$user_id]);
            $rolePerms = $stmtRole->fetchAll(PDO::FETCH_ASSOC);

            // دمج: صلاحيات الدور كأساس + صلاحيات المستخدم (OR) تضيف/تلغي
            $merged = [];
            foreach ($rolePerms as $rp) {
                $merged[$rp['module_key']] = $rp;
            }
            foreach ($userPerms as $up) {
                $key = $up['module_key'];
                if (!isset($merged[$key])) {
                    $merged[$key] = $up;
                } else {
                    foreach ($permCols as $col) {
                        $merged[$key][$col] = ((int)($up[$col] ?? 0) || (int)($merged[$key][$col] ?? 0)) ? 1 : 0;
                    }
                }
            }
            $permissions = array_values($merged);

            $this->cache['user_' . $user_id] = $permissions;
            return $permissions;
            
        } catch (PDOException $e) {
            error_log("خطأ في جلب الصلاحيات الفعلية: " . $e->getMessage());
            return [];
        }
    }
    
    /**
     * الحصول على صلاحيات المستخدم بالتنسيق القديم (للتوافق)
     * @param int $user_id معرف المستخدم
     * @return array مصفوفة الصلاحيات بالتنسيق القديم
     */
    public function getUserPermissions($user_id) {
        $permissions = $this->getUserEffectivePermissions($user_id);
        $old_format = [];
        
        foreach ($permissions as $perm) {
            $old_format[$perm['module_key']] = [
                'allow_view' => $perm['allow_view'] == 1,
                'allow_add' => $perm['allow_add'] == 1,
                'allow_edit' => $perm['allow_edit'] == 1,
                'allow_delete' => $perm['allow_delete'] == 1,
                'allow_export' => $perm['allow_export'] == 1,
                'allow_print' => $perm['allow_print'] == 1,
                'statistics' => $perm['statistics'] == 1,
                'manage' => $perm['manage'] == 1,
                'cancel' => $perm['cancel'] == 1,
                'allow_approve' => $perm['allow_approve'] == 1,
                'allow_verify' => $perm['allow_verify'] == 1
            ];
        }
        
        return $old_format;
    }
    
    /**
     * التحقق مما إذا كان المستخدم SUPER_ADMIN
     */
    public function isUserSuperAdmin($user_id) {
        // التحقق من الكاش
        if (isset($this->cache['is_super_admin_' . $user_id])) {
            return $this->cache['is_super_admin_' . $user_id];
        }
        
        try {
            $stmt = $this->pdo->prepare("
                SELECT u.role_id, r.role_key
                FROM users u
                LEFT JOIN roles r ON u.role_id = r.id
                WHERE u.id = ? AND u.is_active = 1
            ");
            $stmt->execute([$user_id]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
            
            $is_super = false;
            if ($user) {
                // التحقق من role_key
                if ($user['role_key'] === 'SUPER_ADMIN' || $user['role_key'] === 'super_admin') {
                    $is_super = true;
                }
                // للتوافق مع الإصدارات القديمة
                if ($user['role_id'] == 1) {
                    $is_super = true;
                }
            }
            
            $this->cache['is_super_admin_' . $user_id] = $is_super;
            return $is_super;
            
        } catch (PDOException $e) {
            error_log("خطأ في التحقق من SUPER_ADMIN: " . $e->getMessage());
            return false;
        }
    }
    
    /**
     * بناء صلاحيات كاملة لـ SUPER_ADMIN
     */
    private function buildSuperAdminPermissions() {
        try {
            $stmt = $this->pdo->prepare("
                SELECT id as module_id, module_key, module_name_ar 
                FROM modules 
                WHERE is_active = 1 
                ORDER BY sort_order, id
            ");
            $stmt->execute();
            $modules = $stmt->fetchAll(PDO::FETCH_ASSOC);
            
            $permissions = [];
            foreach ($modules as $module) {
                $permissions[] = [
                    'module_id' => $module['module_id'],
                    'module_key' => $module['module_key'],
                    'module_name_ar' => $module['module_name_ar'],
                    'allow_view' => 1,
                    'allow_add' => 1,
                    'allow_edit' => 1,
                    'allow_delete' => 1,
                    'allow_export' => 1,
                    'allow_print' => 1,
                    'statistics' => 1,
                    'manage' => 1,
                    'cancel' => 1,
                    'allow_approve' => 1,
                    'allow_verify' => 1
                ];
            }
            return $permissions;
            
        } catch (PDOException $e) {
            error_log("خطأ في بناء صلاحيات SUPER_ADMIN: " . $e->getMessage());
            return [];
        }
    }
    
    /**
     * التحقق من صلاحية محددة
     * @param string $module_key مفتاح الوحدة
     * @param string $permission اسم الصلاحية (allow_view, allow_add, etc.)
     * @param array $user_permissions صلاحيات المستخدم من الجلسة
     * @param int|null $user_id معرف المستخدم (اختياري)
     * @return bool
     */
    public function hasPermission($module_key, $permission = 'allow_view', $user_permissions = [], $user_id = null) {
        // إذا تم تمرير user_id، نحصل على الصلاحيات مباشرة
        if ($user_id !== null) {
            return $this->checkUserPermission($user_id, $module_key, $permission);
        }
        
        // التحقق من الصلاحيات الموجودة في الجلسة
        if (!empty($user_permissions)) {
            // حل معرف الموديول مرة واحدة فقط بدل استعلام لكل عنصر في المسار القديم
            $moduleId = $this->getModuleIdByKey($module_key);
            foreach ($user_permissions as $perm) {
                if (isset($perm['module_key']) && $perm['module_key'] === $module_key) {
                    return isset($perm[$permission]) && $perm[$permission] == 1;
                }
                // التوافق مع التنسيق القديم
                if ($moduleId !== null && isset($perm['module_id']) && $perm['module_id'] == $moduleId) {
                    return isset($perm[$permission]) && $perm[$permission] == 1;
                }
            }
        }
        
        return false;
    }
    
    /**
     * التحقق من صلاحية المستخدم مباشرة من قاعدة البيانات
     */
    private function checkUserPermission($user_id, $module_key, $permission) {
        // اسم العمود يُحقن في SQL مباشرة — يُقبل فقط من القائمة البيضاء
        if (!in_array($permission, self::ALLOWED_PERMISSION_COLUMNS, true)) {
            return false;
        }

        try {
            // التحقق من SUPER_ADMIN أولاً
            if ($this->isUserSuperAdmin($user_id)) {
                return true;
            }
            
            $module_id = $this->getModuleIdByKey($module_key);
            if (!$module_id) return false;
            
            $uid = (int)$user_id;
            $roleId = (int)($this->pdo->query("SELECT role_id FROM users WHERE id = $uid")->fetchColumn() ?: 0);
            $stmt = $this->pdo->prepare("
                SELECT COALESCE(
                    (SELECT $permission FROM user_permissions WHERE user_id = ? AND module_id = ? AND is_active = 1 LIMIT 1),
                    (SELECT $permission FROM role_permissions WHERE role_id = ? AND module_id = ? AND is_active = 1 LIMIT 1),
                    0
                ) AS allowed
            ");
            $stmt->execute([$user_id, $module_id, $roleId, $module_id]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);

            return $result && (int)$result['allowed'] === 1;
            
        } catch (PDOException $e) {
            error_log("خطأ في التحقق من صلاحية المستخدم: " . $e->getMessage());
            return false;
        }
    }
    
    // ========================================
    // دوال مساعدة للتحقق من الصلاحيات
    // ========================================
    
    public function canView($module_key, $user_permissions = [], $user_id = null) {
        return $this->hasPermission($module_key, 'allow_view', $user_permissions, $user_id);
    }
    
    public function canAdd($module_key, $user_permissions = [], $user_id = null) {
        return $this->hasPermission($module_key, 'allow_add', $user_permissions, $user_id);
    }
    
    public function canEdit($module_key, $user_permissions = [], $user_id = null) {
        return $this->hasPermission($module_key, 'allow_edit', $user_permissions, $user_id);
    }
    
    public function canDelete($module_key, $user_permissions = [], $user_id = null) {
        return $this->hasPermission($module_key, 'allow_delete', $user_permissions, $user_id);
    }
    
    public function canExport($module_key, $user_permissions = [], $user_id = null) {
        return $this->hasPermission($module_key, 'allow_export', $user_permissions, $user_id);
    }
    
    public function canPrint($module_key, $user_permissions = [], $user_id = null) {
        return $this->hasPermission($module_key, 'allow_print', $user_permissions, $user_id);
    }
    
    public function canViewStatistics($module_key, $user_permissions = [], $user_id = null) {
        return $this->hasPermission($module_key, 'statistics', $user_permissions, $user_id);
    }
    
    public function canManage($module_key, $user_permissions = [], $user_id = null) {
        return $this->hasPermission($module_key, 'manage', $user_permissions, $user_id);
    }
    
    public function canCancel($module_key, $user_permissions = [], $user_id = null) {
        return $this->hasPermission($module_key, 'cancel', $user_permissions, $user_id);
    }
    
    public function canApprove($module_key, $user_permissions = [], $user_id = null) {
        return $this->hasPermission($module_key, 'allow_approve', $user_permissions, $user_id);
    }
    
    public function canVerify($module_key, $user_permissions = [], $user_id = null) {
        return $this->hasPermission($module_key, 'allow_verify', $user_permissions, $user_id);
    }
    
    /**
     * الحصول على معرف الموديول من مفتاحه
     */
    /** كاش معرفات الموديولات على مستوى النموذج (لكل طلب) لا العملية، تفادياً لتلوث الحالة */
    private array $moduleIdsByKey = [];

    private function getModuleIdByKey($module_key) {
        // array_key_exists بدل isset لتخزين النتيجة السلبية (null) وتفادي الاستعلام المتكرر
        if (array_key_exists($module_key, $this->moduleIdsByKey)) {
            return $this->moduleIdsByKey[$module_key];
        }

        try {
            $stmt = $this->pdo->prepare("SELECT id FROM modules WHERE module_key = ? AND is_active = 1");
            $stmt->execute([$module_key]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($result) {
                $this->moduleIdsByKey[$module_key] = (int)$result['id'];
                return $this->moduleIdsByKey[$module_key];
            }
            $this->moduleIdsByKey[$module_key] = null;
            return null;

        } catch (PDOException $e) {
            error_log("خطأ في جلب معرف الموديول: " . $e->getMessage());
            return null;
        }
    }
    
    /**
     * تحديث صلاحيات المستخدم في الجلسة
     */
    public function refreshUserPermissions($user_id) {
        try {
            $permissions = $this->getUserEffectivePermissions($user_id);
            
            // تحديث الكاش
            $this->cache['user_' . $user_id] = $permissions;
            
            // تحديث الصلاحيات في جدول المستخدمين (اختياري)
            $permissions_json = json_encode($this->getUserPermissions($user_id), JSON_UNESCAPED_UNICODE);
            $stmt = $this->pdo->prepare("UPDATE users SET effective_permissions = ? WHERE id = ?");
            $stmt->execute([$permissions_json, $user_id]);
            
            return true;
            
        } catch (PDOException $e) {
            error_log("خطأ في تحديث صلاحيات المستخدم: " . $e->getMessage());
            return false;
        }
    }
    
    /**
     * الحصول على الموديولات المتاحة للقائمة الجانبية
     */
    public function getUserAccessibleModules($user_id) {
        try {
            $permissions = $this->getUserEffectivePermissions($user_id);

            // جمع معرفات الموديولات المرئية ثم استعلام واحد بدل استعلام لكل موديول
            $moduleIds = [];
            foreach ($permissions as $perm) {
                if ((int)($perm['allow_view'] ?? 0) === 1 && isset($perm['module_id'])) {
                    $moduleIds[] = (int)$perm['module_id'];
                }
            }
            $moduleIds = array_values(array_unique($moduleIds));
            if (empty($moduleIds)) {
                return [];
            }

            $placeholders = implode(',', array_fill(0, count($moduleIds), '?'));
            $stmt = $this->pdo->prepare("
                SELECT id, module_key, module_name_ar, icon, route, parent_id, sort_order
                FROM modules
                WHERE is_active = 1 AND id IN ($placeholders)
                ORDER BY sort_order, id
            ");
            $stmt->execute($moduleIds);

            return $stmt->fetchAll(PDO::FETCH_ASSOC);

        } catch (PDOException $e) {
            error_log("خطأ في جلب الموديولات المتاحة: " . $e->getMessage());
            return [];
        }
    }
    
    /**
     * الحصول على صلاحيات موديول معين ككائن
     */
    public function getModulePermissionsObject($module_key, $user_permissions = []) {
        foreach ($user_permissions as $perm) {
            if (isset($perm['module_key']) && $perm['module_key'] === $module_key) {
                return (object)[
                    'allow_view' => $perm['allow_view'] == 1,
                    'allow_add' => $perm['allow_add'] == 1,
                    'allow_edit' => $perm['allow_edit'] == 1,
                    'allow_delete' => $perm['allow_delete'] == 1,
                    'allow_export' => $perm['allow_export'] == 1,
                    'allow_print' => $perm['allow_print'] == 1,
                    'statistics' => $perm['statistics'] == 1,
                    'manage' => $perm['manage'] == 1,
                    'cancel' => $perm['cancel'] == 1,
                    'allow_approve' => $perm['allow_approve'] == 1,
                    'allow_verify' => $perm['allow_verify'] == 1
                ];
            }
        }
        return null;
    }
}
?>