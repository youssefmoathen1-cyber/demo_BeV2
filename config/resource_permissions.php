<?php
// config/resource_permissions.php
/**
 * كلاس الصلاحيات المتقدمة - على مستوى المورد (Resource-Based Permissions)
 * يُطبَّق فوق نظام RBAC الحالي: بعد التحقق من صلاحية الموديول العامة،
 * يُقيِّد الإجراءات الكتابية (تعديل/حذف/إلغاء) بمالك المورد
 * ما لم يكن الدور من الأدوار المعفاة المعرّفة في السياسة.
 *
 * الاستخدام:
 *   canEditResource('invoice', 123)
 *   canCancelResource('invoice', 123)
 *   resourcePermissions()->scopeWhereSql('visit', 'v')  // لقوائم التصفية
 */
class ResourcePermissions {
    /** خريطة أعمدة الصلاحية لكل إجراء (متوافقة مع جداول user_permissions/role_permissions) */
    private const ACTION_PERM_COLUMN = [
        'view'    => 'allow_view',
        'edit'    => 'allow_edit',
        'delete'  => 'allow_delete',
        'cancel'  => 'cancel',
        'approve' => 'allow_approve',
        'verify'  => 'allow_verify',
    ];

    /**
     * خريطة سياسات الملكية: نوع المورد => تعريفه
     * owners: عمود قاعدة البيانات => نوع المرجع ('user' = users.id مباشرة، 'employee' = employees.id)
     * bypass_all: أدوار تتجاوز قيد الملكية لجميع الإجراءات
     * bypass_view: أدوار مسموح لها العرض الكامل فقط (مثل استقبال/مختبر)
     */
    private static array $policies = [
        'invoice' => [
            'table'       => 'invoices',
            'pk'          => 'id',
            'module'      => 'invoices',
            'owners'      => ['created_by' => 'user'],
            'bypass_all'  => ['super_admin', 'admin', 'accountant'],
            'bypass_view' => ['receptionist', 'lab_manager'],
        ],
        'visit' => [
            'table'       => 'patient_visits',
            'pk'          => 'id',
            'module'      => 'visits',
            'owners'      => ['doctor_id' => 'employee', 'created_by' => 'user'],
            'bypass_all'  => ['super_admin', 'admin', 'accountant'],
            'bypass_view' => ['receptionist', 'lab_manager'],
        ],
        'patient_file' => [
            'table'       => 'patient_files',
            'pk'          => 'id',
            'module'      => 'patients',
            'owners'      => ['uploaded_by' => 'user', 'created_by' => 'user'],
            'bypass_all'  => ['super_admin', 'admin', 'doctor'],
            'bypass_view' => ['receptionist', 'lab_manager', 'accountant'],
        ],
        'appointment' => [
            'table'       => 'appointments',
            'pk'          => 'id',
            'module'      => 'appointments',
            'owners'      => ['doctor_id' => 'employee', 'created_by' => 'user'],
            'bypass_all'  => ['super_admin', 'admin', 'receptionist'],
            'bypass_view' => ['accountant'],
        ],
        'prescription' => [
            'table'       => 'prescriptions',
            'pk'          => 'id',
            'module'      => 'prescriptions',
            'owners'      => ['doctor_id' => 'employee', 'created_by' => 'user'],
            'bypass_all'  => ['super_admin', 'admin'],
            'bypass_view' => ['receptionist'],
        ],
        'medical_record' => [
            'table'       => 'medical_records',
            'pk'          => 'id',
            'module'      => 'medical_records',
            'owners'      => ['doctor_id' => 'employee', 'created_by' => 'user'],
            'bypass_all'  => ['super_admin', 'admin'],
            'bypass_view' => ['receptionist', 'accountant'],
        ],
        'lab_request' => [
            'table'       => 'lab_requests',
            'pk'          => 'id',
            'module'      => 'lab',
            'owners'      => ['doctor_id' => 'employee', 'created_by' => 'user'],
            'bypass_all'  => ['super_admin', 'admin', 'receptionist', 'lab_manager'],
            'bypass_view' => ['accountant'],
        ],
        'payment' => [
            'table'       => 'payments',
            'pk'          => 'id',
            'module'      => 'payments',
            'owners'      => ['created_by' => 'user'],
            'bypass_all'  => ['super_admin', 'admin', 'accountant'],
            'bypass_view' => ['receptionist'],
        ],
        'receipt' => [
            'table'       => 'receipts',
            'pk'          => 'id',
            'module'      => 'receivables',
            'owners'      => ['created_by' => 'user'],
            'bypass_all'  => ['super_admin', 'admin', 'accountant'],
            'bypass_view' => ['receptionist'],
        ],
        'operating_expense' => [
            'table'       => 'operating_expenses',
            'pk'          => 'id',
            'module'      => 'operating_expenses',
            'owners'      => ['created_by' => 'user'],
            'bypass_all'  => ['super_admin', 'admin', 'accountant'],
            'bypass_view' => [],
        ],
    ];

    private $pdo;
    private array $cache = [];

    public function __construct($pdo) {
        $this->pdo = $pdo;
    }

    /**
     * جلب تعريف سياسة مورد معين (للاختبار والقراءة)
     */
    public function policyFor(string $resourceType): ?array {
        return self::$policies[$resourceType] ?? null;
    }

    /**
     * بناء سياق المستخدم الحالي من الجلسة
     */
    public function buildContext(): array {
        return [
            'user_id'     => isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null,
            'employee_id' => isset($_SESSION['employee_id']) && $_SESSION['employee_id'] !== null ? (int)$_SESSION['employee_id'] : null,
            'role_key'    => strtolower((string)($_SESSION['role_key'] ?? '')),
        ];
    }

    /**
     * الفحص الشامل: صلاحية الموديول (RBAC) ثم قيد الملكية
     * @param string $action view|edit|delete|cancel|approve|verify
     * @param string $resourceType مفتاح السياسة (invoice|visit|patient_file)
     * @param int $resourceId معرف السجل
     * @param array|null $ctx سياق اختياري [user_id, employee_id, role_key] — يُبنى من الجلسة افتراضياً
     */
    public function can(string $action, string $resourceType, int $resourceId, ?array $ctx = null): bool {
        if (!isset(self::ACTION_PERM_COLUMN[$action])) return false;

        if ($ctx === null) {
            if (empty($_SESSION['user_id'])) return false;
            $ctx = $this->buildContext();
        }

        $policy = self::$policies[$resourceType] ?? null;
        if ($policy === null || $resourceId <= 0) return false;

        // 1) بوابة RBAC: صلاحية الموديول العامة أولاً
        if (!function_exists('hasPermission') || !hasPermission($policy['module'], self::ACTION_PERM_COLUMN[$action])) {
            return false;
        }

        // 2) قيد الملكية
        try {
            return $this->evaluateOwnership($action, $policy, $resourceId, $ctx);
        } catch (Exception $e) {
            logException('ResourcePermissions:can', $e, ['action' => $action, 'type' => $resourceType, 'id' => $resourceId]);
            return false;
        }
    }

    /**
     * منطق قيد الملكية: الأدوار المعفاة تتجاوز، وإلا يجب أن يكون المستخدم مالك المورد
     */
    public function evaluateOwnership(string $action, array $policy, int $resourceId, array $ctx): bool {
        $role = strtolower((string)($ctx['role_key'] ?? ''));

        // دور يتجاوز جميع القيود
        if (in_array($role, $policy['bypass_all'], true)) {
            return true;
        }

        // عرض شامل لأدوار الاستعلام فقط
        if ($action === 'view' && in_array($role, $policy['bypass_view'], true)) {
            return true;
        }

        // جلب قيم أعمدة الملكية للسجل
        $ownerCols = array_keys($policy['owners']);
        $cacheKey = $policy['table'] . ':' . $resourceId;
        if (!isset($this->cache[$cacheKey])) {
            $cols = implode(', ', $ownerCols);
            $stmt = $this->pdo->prepare("SELECT {$cols} FROM {$policy['table']} WHERE {$policy['pk']} = ? LIMIT 1");
            $stmt->execute([$resourceId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $this->cache[$cacheKey] = $row ?: false;
        }
        $row = $this->cache[$cacheKey];

        // سجل غير موجود → رفض
        if ($row === false) return false;

        // مطابقة أي عمود ملكية بهوية المستخدم الحالي
        foreach ($policy['owners'] as $col => $refType) {
            $ownerValue = $row[$col] ?? null;
            if ($ownerValue === null || $ownerValue === '') {
                continue; // بيانات قديمة بدون مالك → تُدار بالعمود التالي إن وجد
            }
            if ($refType === 'user') {
                if ((int)$ownerValue === (int)($ctx['user_id'] ?? -1)) return true;
            } elseif ($refType === 'employee') {
                $myEmployeeId = $ctx['employee_id'] ?? $this->resolveEmployeeIdForUser((int)$ctx['user_id']);
                if ($myEmployeeId !== null && (int)$ownerValue === (int)$myEmployeeId) return true;
            }
        }

        // لا يوجد أي عمود ملكية مضبوط على الإطلاق → بيانات تراثية، نسمح للتوافق الخلفي
        $hasAnyOwner = false;
        foreach ($ownerCols as $col) {
            if (($row[$col] ?? null) !== null && ($row[$col] ?? null) !== '') { $hasAnyOwner = true; break; }
        }
        return !$hasAnyOwner;
    }

    /**
     * تحويل مستخدم إلى معرف موظفه (لمطابقة أعمدة النوع employee)
     */
    private function resolveEmployeeIdForUser(int $userId): ?int {
        $key = 'emp_for_user_' . $userId;
        if (array_key_exists($key, $this->cache)) return $this->cache[$key];
        try {
            $stmt = $this->pdo->prepare("SELECT employee_id FROM users WHERE id = ? LIMIT 1");
            $stmt->execute([$userId]);
            $empId = $stmt->fetchColumn();
            $result = ($empId !== false && $empId !== null) ? (int)$empId : null;
        } catch (Exception $e) {
            $result = null;
        }
        $this->cache[$key] = $result;
        return $result;
    }

    /**
     * شرط SQL لتصفية القوائم حسب ملكية المستخدم الحالي
     * يشمل: سجلاته + السجلات التراثية بدون مالك
     * @return array{sql: string, params: array}|null null إذا كان النوع غير معروف
     */
    public function scopeWhereSql(string $resourceType, string $alias = '', ?array $ctx = null): ?array {
        $policy = self::$policies[$resourceType] ?? null;
        if ($policy === null) return null;

        if ($ctx === null) $ctx = $this->buildContext();
        $prefix = $alias !== '' ? $alias . '.' : '';

        // الأدوار المعفاة لا تحتاج تصفية
        $role = strtolower((string)($ctx['role_key'] ?? ''));
        if (in_array($role, $policy['bypass_all'], true) || in_array($role, $policy['bypass_view'], true)) {
            return ['sql' => '1=1', 'params' => []];
        }

        $parts = [];
        $params = [];
        $i = 0;
        foreach ($policy['owners'] as $col => $refType) {
            if ($refType === 'user' && !empty($ctx['user_id'])) {
                $key = "rp_u{$i}";
                $parts[] = "({$prefix}{$col} = :{$key} OR {$prefix}{$col} IS NULL)";
                $params[$key] = (int)$ctx['user_id'];
                $i++;
            } elseif ($refType === 'employee') {
                $empId = $ctx['employee_id'] ?? $this->resolveEmployeeIdForUser((int)$ctx['user_id']);
                if ($empId !== null) {
                    $key = "rp_e{$i}";
                    $parts[] = "({$prefix}{$col} = :{$key})";
                    $params[$key] = (int)$empId;
                    $i++;
                }
            }
        }

        if (empty($parts)) return ['sql' => '1=0', 'params' => []];
        return ['sql' => '(' . implode(' OR ', $parts) . ')', 'params' => $params];
    }
}

// ==================== دوال مساعدة عامة ====================

/**
 * الوصول لمدير صلاحيات الموارد (Singleton على اتصال PDO العام)
 */
function resourcePermissions(): ResourcePermissions {
    static $manager = null;
    global $pdo;
    if ($manager === null) {
        $manager = new ResourcePermissions($pdo);
    }
    return $manager;
}

/** عرض مورد معين (يشمل قيد الملكية) */
function canViewResource(string $type, int $id): bool {
    return resourcePermissions()->can('view', $type, $id);
}

/** تعديل مورد معين (مالك المورد أو دور معفى) */
function canEditResource(string $type, int $id): bool {
    return resourcePermissions()->can('edit', $type, $id);
}

/** حذف مورد معين */
function canDeleteResource(string $type, int $id): bool {
    return resourcePermissions()->can('delete', $type, $id);
}

/** إلغاء مورد معين (فاتورة مثلاً) */
function canCancelResource(string $type, int $id): bool {
    return resourcePermissions()->can('cancel', $type, $id);
}

/**
 * هل يتجاوز المستخدم الحالي قيد الملكية لهذا النوع؟
 * تُستخدم في القوائم لإخفاء أزرار التعديل/الحذف دون فحص صف-بصف (بلا استعلامات إضافية)
 */
function resourceBypassesAll(string $type): bool {
    static $cache = [];
    if (!isset($cache[$type])) {
        $policy = resourcePermissions()->policyFor($type);
        if ($policy === null) return false;
        $role = strtolower((string)($_SESSION['role_key'] ?? ''));
        $cache[$type] = in_array($role, $policy['bypass_all'], true);
    }
    return $cache[$type];
}
?>
