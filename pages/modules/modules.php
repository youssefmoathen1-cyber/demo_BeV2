<?php
// pages/modules/modules.php - إدارة وحدات النظام
require_once '../../config/config.php';

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    echo "<script>window.location.href = '../../auth/login.php';</script>";
    exit;
}

// التحقق من الصلاحيات
if (!hasPermission('modules', 'manage') && !hasPermission('modules', 'allow_edit')) {
    echo "<script>window.location.href = '../../unauthorized.php';</script>";
    exit;
}

// جلب جميع الوحدات مرتبة حسب sort_order
function getAllModulesSorted($pdo, $includeInactive = false) {
    try {
        $sql = "SELECT m.*, 
                       p.module_name as parent_name,
                       p.module_name_ar as parent_name_ar,
                       p.is_active as parent_is_active
                FROM modules m
                LEFT JOIN modules p ON m.parent_id = p.id
                WHERE 1=1";
        
        if (!$includeInactive) {
            $sql .= " AND m.is_active = 1";
        }
        
        $sql .= " ORDER BY 
                    COALESCE(m.parent_id, 0),
                    m.sort_order ASC,
                    m.id";
        
        $stmt = $pdo->query($sql);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error getting modules: " . $e->getMessage());
        return [];
    }
}

// جلب الوحدات الرئيسية فقط (الآباء)
function getParentModulesOnly($pdo) {
    try {
        $stmt = $pdo->query("
            SELECT id, module_name, module_name_ar, sort_order, is_active, icon
            FROM modules 
            WHERE (parent_id IS NULL OR parent_id = 0)
            ORDER BY sort_order ASC
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }
}

// جلب الوحدات الفرعية لوحدة أب معينة (جميعها بدون فلتر is_active للعرض)
function getChildModulesByParent($pdo, $parentId, $includeInactive = true) {
    try {
        $sql = "SELECT id, module_name, module_name_ar, module_key, icon, route, sort_order, is_active
                FROM modules 
                WHERE parent_id = ?";
        
        if (!$includeInactive) {
            $sql .= " AND is_active = 1";
        }
        
        $sql .= " ORDER BY sort_order ASC";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$parentId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }
}

// إحصائيات الوحدات
function getModulesStats($pdo) {
    try {
        $stmt = $pdo->query("
            SELECT 
                COUNT(*) as total,
                SUM(CASE WHEN parent_id IS NULL OR parent_id = 0 THEN 1 ELSE 0 END) as parent_count,
                SUM(CASE WHEN parent_id IS NOT NULL AND parent_id != 0 THEN 1 ELSE 0 END) as child_count,
                SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active_count
            FROM modules
        ");
        return $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return ['total' => 0, 'parent_count' => 0, 'child_count' => 0, 'active_count' => 0];
    }
}

// عدد الصلاحيات المرتبطة
function getModulePermissionsCount($pdo, $moduleId) {
    try {
        $stmt = $pdo->prepare("
            SELECT 
                COUNT(DISTINCT role_id) as role_count,
                COUNT(DISTINCT user_id) as user_count
            FROM role_permissions 
            WHERE module_id = ? AND is_active = 1
        ");
        $stmt->execute([$moduleId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return ['role_count' => 0, 'user_count' => 0];
    }
}

// معالجة POST
$action = $_GET['action'] ?? 'list';
$moduleId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = cleanInput($_POST);
    
    try {
        switch ($action) {
            case 'add':
                handleAddModule($pdo, $data);
                break;
            case 'edit':
                handleEditModule($pdo, $data, $moduleId);
                break;
            case 'delete':
                handleDeleteModule($pdo, $moduleId);
                break;
            case 'toggle_status':
                handleToggleStatus($pdo, $moduleId);
                break;
            case 'reorder_parents':
                handleReorderParents($pdo, $data);
                break;
            case 'reorder_children':
                handleReorderChildren($pdo, $data);
                break;
        }
    } catch (Exception $e) {
        showMessage('error', 'حدث خطأ: ' . $e->getMessage());
        echo "<script>window.location.href = 'modules.php';</script>";
        exit;
    }
}

// =====================================================
// دوال المعالجة
// =====================================================

function handleAddModule($pdo, $data) {
    try {
        $pdo->beginTransaction();
        
        if (empty($data['module_name']) || empty($data['module_name_ar']) || empty($data['module_key'])) {
            showMessage('error', 'يرجى ملء جميع الحقول المطلوبة');
            echo "<script>window.location.href = 'modules.php?action=add';</script>";
            exit;
        }
        
        // التحقق من تكرار المفتاح
        $check = $pdo->prepare("SELECT id FROM modules WHERE module_key = ?");
        $check->execute([$data['module_key']]);
        if ($check->fetch()) {
            showMessage('error', 'مفتاح الوحدة موجود مسبقاً');
            echo "<script>window.location.href = 'modules.php?action=add';</script>";
            exit;
        }
        
        $parentId = !empty($data['parent_id']) ? (int)$data['parent_id'] : null;
        
        // حساب الترتيب
        if ($parentId) {
            $orderStmt = $pdo->prepare("SELECT MAX(sort_order) as max_order FROM modules WHERE parent_id = ?");
            $orderStmt->execute([$parentId]);
        } else {
            $orderStmt = $pdo->prepare("SELECT MAX(sort_order) as max_order FROM modules WHERE (parent_id IS NULL OR parent_id = 0)");
            $orderStmt->execute();
        }
        $maxOrder = $orderStmt->fetch(PDO::FETCH_ASSOC)['max_order'] ?? 0;
        $sortOrder = $maxOrder + 1;
        
        $stmt = $pdo->prepare("
            INSERT INTO modules (parent_id, sort_order, module_name, module_name_ar, module_key,
                                description, description_ar, icon, route, is_active)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        
        $result = $stmt->execute([
            $parentId, $sortOrder, $data['module_name'], $data['module_name_ar'], $data['module_key'],
            $data['description'] ?? null, $data['description_ar'] ?? null,
            $data['icon'] ?? null, $data['route'] ?? null,
            isset($data['is_active']) ? 1 : 1
        ]);
        
        if ($result) {
            $pdo->commit();
            QueryCache::flush();
            showMessage('success', 'تم إضافة الوحدة بنجاح');
        }
        
        echo "<script>window.location.href = 'modules.php';</script>";
        exit;
        
    } catch (PDOException $e) {
        $pdo->rollBack();
        showMessage('error', 'حدث خطأ: ' . $e->getMessage());
        echo "<script>window.location.href = 'modules.php?action=add';</script>";
        exit;
    }
}

function handleEditModule($pdo, $data, $moduleId) {
    try {
        $pdo->beginTransaction();
        
        $check = $pdo->prepare("SELECT id, parent_id FROM modules WHERE id = ?");
        $check->execute([$moduleId]);
        $old = $check->fetch();
        
        if (!$old) {
            showMessage('error', 'الوحدة غير موجودة');
            echo "<script>window.location.href = 'modules.php';</script>";
            exit;
        }
        
        if (empty($data['module_name']) || empty($data['module_name_ar']) || empty($data['module_key'])) {
            showMessage('error', 'يرجى ملء جميع الحقول المطلوبة');
            echo "<script>window.location.href = 'modules.php?action=edit&id=" . $moduleId . "';</script>";
            exit;
        }
        
        // التحقق من تكرار المفتاح
        $check = $pdo->prepare("SELECT id FROM modules WHERE module_key = ? AND id != ?");
        $check->execute([$data['module_key'], $moduleId]);
        if ($check->fetch()) {
            showMessage('error', 'مفتاح الوحدة موجود مسبقاً');
            echo "<script>window.location.href = 'modules.php?action=edit&id=" . $moduleId . "';</script>";
            exit;
        }
        
        $parentId = !empty($data['parent_id']) ? (int)$data['parent_id'] : null;
        
        if ($parentId == $moduleId) {
            showMessage('error', 'لا يمكن جعل الوحدة أباً لنفسها');
            echo "<script>window.location.href = 'modules.php?action=edit&id=" . $moduleId . "';</script>";
            exit;
        }
        
        $stmt = $pdo->prepare("
            UPDATE modules SET
                parent_id = ?, module_name = ?, module_name_ar = ?, module_key = ?,
                description = ?, description_ar = ?, icon = ?, route = ?, is_active = ?,
                updated_at = CURRENT_TIMESTAMP
            WHERE id = ?
        ");
        
        $result = $stmt->execute([
            $parentId, $data['module_name'], $data['module_name_ar'], $data['module_key'],
            $data['description'] ?? null, $data['description_ar'] ?? null,
            $data['icon'] ?? null, $data['route'] ?? null,
            isset($data['is_active']) ? 1 : 0, $moduleId
        ]);
        
        if ($result && $old['parent_id'] != $parentId) {
            reorderModules($pdo, $old['parent_id']);
            reorderModules($pdo, $parentId);
        }
        
        $pdo->commit();
        QueryCache::flush();
        showMessage('success', 'تم تحديث الوحدة بنجاح');
        echo "<script>window.location.href = 'modules.php';</script>";
        exit;
        
    } catch (PDOException $e) {
        $pdo->rollBack();
        showMessage('error', 'حدث خطأ: ' . $e->getMessage());
        echo "<script>window.location.href = 'modules.php?action=edit&id=" . $moduleId . "';</script>";
        exit;
    }
}

function handleDeleteModule($pdo, $moduleId) {
    try {
        $check = $pdo->prepare("SELECT id, parent_id, module_name_ar FROM modules WHERE id = ?");
        $check->execute([$moduleId]);
        $module = $check->fetch();
        
        if (!$module) {
            showMessage('error', 'الوحدة غير موجودة');
            echo "<script>window.location.href = 'modules.php';</script>";
            exit;
        }
        
        $childCheck = $pdo->prepare("SELECT id FROM modules WHERE parent_id = ?");
        $childCheck->execute([$moduleId]);
        if ($childCheck->fetch()) {
            showMessage('error', 'لا يمكن حذف الوحدة لأنها تحتوي على وحدات فرعية');
            echo "<script>window.location.href = 'modules.php';</script>";
            exit;
        }
        
        $permCheck = $pdo->prepare("SELECT id FROM role_permissions WHERE module_id = ? LIMIT 1");
        $permCheck->execute([$moduleId]);
        if ($permCheck->fetch()) {
            showMessage('error', 'لا يمكن حذف الوحدة لأنها مرتبطة بصلاحيات أدوار');
            echo "<script>window.location.href = 'modules.php';</script>";
            exit;
        }
        
        $permCheck2 = $pdo->prepare("SELECT id FROM user_permissions WHERE module_id = ? LIMIT 1");
        $permCheck2->execute([$moduleId]);
        if ($permCheck2->fetch()) {
            showMessage('error', 'لا يمكن حذف الوحدة لأنها مرتبطة بصلاحيات مستخدمين');
            echo "<script>window.location.href = 'modules.php';</script>";
            exit;
        }
        
        $stmt = $pdo->prepare("DELETE FROM modules WHERE id = ?");
        $stmt->execute([$moduleId]);
        
        reorderModules($pdo, $module['parent_id']);
        QueryCache::flush();
        showMessage('success', 'تم حذف الوحدة بنجاح');
        echo "<script>window.location.href = 'modules.php';</script>";
        exit;
        
    } catch (PDOException $e) {
        showMessage('error', 'حدث خطأ: ' . $e->getMessage());
        echo "<script>window.location.href = 'modules.php';</script>";
        exit;
    }
}

function handleToggleStatus($pdo, $moduleId) {
    try {
        $check = $pdo->prepare("SELECT id, is_active FROM modules WHERE id = ?");
        $check->execute([$moduleId]);
        $module = $check->fetch();
        
        if (!$module) {
            if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] == 'XMLHttpRequest') {
                echo json_encode(['success' => false, 'message' => 'الوحدة غير موجودة']);
                exit;
            }
            showMessage('error', 'الوحدة غير موجودة');
            echo "<script>window.location.href = 'modules.php';</script>";
            exit;
        }
        
        $newStatus = $module['is_active'] ? 0 : 1;
        $stmt = $pdo->prepare("UPDATE modules SET is_active = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?");
        $result = $stmt->execute([$newStatus, $moduleId]);
        
        if ($result) {
            QueryCache::flush();
            if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] == 'XMLHttpRequest') {
                echo json_encode(['success' => true, 'new_status' => $newStatus]);
                exit;
            }
            $statusText = $newStatus ? 'تفعيل' : 'تعطيل';
            showMessage('success', "تم $statusText الوحدة بنجاح");
            echo "<script>window.location.href = 'modules.php';</script>";
            exit;
        } else {
            if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] == 'XMLHttpRequest') {
                echo json_encode(['success' => false, 'message' => 'حدث خطأ في تغيير الحالة']);
                exit;
            }
            showMessage('error', 'حدث خطأ في تغيير الحالة');
            echo "<script>window.location.href = 'modules.php';</script>";
            exit;
        }
        
    } catch (PDOException $e) {
        if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && $_SERVER['HTTP_X_REQUESTED_WITH'] == 'XMLHttpRequest') {
            echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            exit;
        }
        showMessage('error', 'حدث خطأ: ' . $e->getMessage());
        echo "<script>window.location.href = 'modules.php';</script>";
        exit;
    }
}

function handleReorderParents($pdo, $data) {
    try {
        if (isset($data['order']) && is_array($data['order'])) {
            foreach ($data['order'] as $index => $id) {
                $stmt = $pdo->prepare("UPDATE modules SET sort_order = ? WHERE id = ? AND (parent_id IS NULL OR parent_id = 0)");
                $stmt->execute([$index + 1, $id]);
            }
            QueryCache::flush();
            echo json_encode(['success' => true]);
            exit;
        }
        echo json_encode(['success' => false]);
        exit;
    } catch (PDOException $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    }
}

function handleReorderChildren($pdo, $data) {
    try {
        if (isset($data['parent_id']) && isset($data['order']) && is_array($data['order'])) {
            foreach ($data['order'] as $index => $id) {
                $stmt = $pdo->prepare("UPDATE modules SET sort_order = ? WHERE id = ? AND parent_id = ?");
                $stmt->execute([$index + 1, $id, $data['parent_id']]);
            }
            QueryCache::flush();
            echo json_encode(['success' => true]);
            exit;
        }
        echo json_encode(['success' => false]);
        exit;
    } catch (PDOException $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    }
}

function reorderModules($pdo, $parentId = null) {
    try {
        if ($parentId) {
            $stmt = $pdo->prepare("SELECT id FROM modules WHERE parent_id = ? ORDER BY sort_order");
            $stmt->execute([$parentId]);
        } else {
            $stmt = $pdo->prepare("SELECT id FROM modules WHERE (parent_id IS NULL OR parent_id = 0) ORDER BY sort_order");
            $stmt->execute();
        }
        
        $order = 1;
        while ($row = $stmt->fetch()) {
            $update = $pdo->prepare("UPDATE modules SET sort_order = ? WHERE id = ?");
            $update->execute([$order, $row['id']]);
            $order++;
        }
        return true;
    } catch (PDOException $e) {
        return false;
    }
}

// تضمين الهيدر
include '../../includes/header.php';
?>

<div class="container-fluid" dir="rtl">
    <div class="dashboard-content mt-4">
        <div class="container-fluid">
            <?php
            if (isset($_SESSION['message'])) {
                $msg = $_SESSION['message'];
                $alertClass = $msg['type'] === 'success' ? 'alert-success' : 'alert-danger';
                echo "<div class='alert {$alertClass} alert-dismissible fade show'>
                        <i class='bi bi-info-circle ms-2'></i> {$msg['text']}
                        <button type='button' class='btn-close' data-bs-dismiss='alert'></button>
                      </div>";
                unset($_SESSION['message']);
            }
            
            if ($action == 'add') {
                showAddForm($pdo);
            } elseif ($action == 'edit') {
                showEditForm($pdo, $moduleId);
            } elseif ($action == 'view') {
                showDetails($pdo, $moduleId);
            } else {
                showList($pdo);
            }
            ?>
        </div>
    </div>
</div>

<style>
.icon-option {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: 36px;
    height: 36px;
    border-radius: 8px;
    border: 1px solid #e9ecef;
    cursor: pointer;
    transition: all 0.15s ease;
    font-size: 16px;
    background: #fff;
}
.icon-option:hover {
    background: #e8f4fd;
    border-color: #0d6efd;
    transform: scale(1.15);
    box-shadow: 0 2px 8px rgba(13,110,253,0.2);
}
.icon-option:active {
    transform: scale(0.95);
}
</style>

<script>
$(document).ready(function() {
    // تفعيل السحب والإفلات للوحدات الرئيسية
    if ($('#parent-sortable').length) {
        $('#parent-sortable').sortable({
            handle: '.sort-handle',
            placeholder: 'sort-placeholder',
            update: function() {
                var order = [];
                $('#parent-sortable > .role-card').each(function(i) {
                    order.push($(this).data('id'));
                });
                $.post('modules.php?action=reorder_parents', { order: order }, function(response) {
                    var data = JSON.parse(response);
                    if (data.success) {
                        location.reload();
                    } else {
                        alert('حدث خطأ في تحديث الترتيب');
                    }
                });
            }
        });
    }
    
    // تفعيل السحب والإفلات للوحدات الفرعية لكل أب
    $('.child-sortable').each(function() {
        var parentId = $(this).data('parent');
        $(this).sortable({
            handle: '.sort-handle',
            placeholder: 'sort-placeholder',
            update: function() {
                var order = [];
                $(this).children('.role-card').each(function(i) {
                    order.push($(this).data('id'));
                });
                $.post('modules.php?action=reorder_children', { parent_id: parentId, order: order }, function(response) {
                    var data = JSON.parse(response);
                    if (data.success) {
                        location.reload();
                    } else {
                        alert('حدث خطأ في تحديث ترتيب الوحدات الفرعية');
                    }
                });
            }
        });
    });
    
    // طي/توسيع الوحدات الرئيسية
    $('.toggle-parent').click(function(e) {
        e.preventDefault();
        e.stopPropagation();
        var target = $(this).data('target');
        var icon = $(this).find('i');
        $(target).slideToggle(300, function() {
            if ($(this).is(':visible')) {
                icon.removeClass('bi-chevron-left').addClass('bi-chevron-down');
                localStorage.setItem('module_' + target, 'expanded');
            } else {
                icon.removeClass('bi-chevron-down').addClass('bi-chevron-left');
                localStorage.setItem('module_' + target, 'collapsed');
            }
        });
    });
    
    // استعادة حالة الطي
    $('.toggle-parent').each(function() {
        var target = $(this).data('target');
        var state = localStorage.getItem('module_' + target);
        if (state === 'collapsed') {
            $(target).hide();
            $(this).find('i').removeClass('bi-chevron-down').addClass('bi-chevron-left');
        }
    });
});

function confirmDelete(name) {
    return confirm('هل أنت متأكد من حذف الوحدة "' + name + '"؟');
}

function previewIcon(inputId, previewId) {
    var val = document.getElementById(inputId).value || 'bi bi-dashboard';
    document.getElementById(previewId).innerHTML = '<i class="' + val + '"></i>';
}

function pickIcon(inputId, previewId, iconClass) {
    document.getElementById(inputId).value = iconClass;
    document.getElementById(previewId).innerHTML = '<i class="' + iconClass + '"></i>';
}

function toggleStatus(id, name) {
    if (confirm('هل أنت متأكد من تغيير حالة الوحدة "' + name + '"؟')) {
        // تعطيل الزر مؤقتاً لمنع الضغط المتكرر
        const btn = event.currentTarget;
        const originalHtml = btn.innerHTML;
        btn.innerHTML = '<i class="bi bi-arrow-repeat bi-spin"></i>';
        btn.disabled = true;
        
        fetch('modules.php?action=toggle_status&id=' + id, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
                'X-Requested-With': 'XMLHttpRequest'
            }
        })
        .then(response => response.json())
        .then(data => {
            if (data.success) {
                // إعادة تحميل الصفحة لعرض الحالة الجديدة
                location.reload();
            } else {
                alert(data.message || 'حدث خطأ في تغيير الحالة');
                btn.innerHTML = originalHtml;
                btn.disabled = false;
            }
        })
        .catch(error => {
            console.error('Error:', error);
            alert('حدث خطأ في تغيير الحالة');
            btn.innerHTML = originalHtml;
            btn.disabled = false;
        });
    }
}
</script>

<?php
include '../../includes/footer.php';
?>

<?php
// =====================================================
// دوال العرض
// =====================================================

function showList($pdo) {
    $search = $_GET['search'] ?? '';
    $showInactive = isset($_GET['show_inactive']);
    
    if ($showInactive) {
        try {
            $stmt = $pdo->query("
                SELECT id, module_name, module_name_ar, sort_order, is_active, icon
                FROM modules 
                WHERE (parent_id IS NULL OR parent_id = 0)
                ORDER BY sort_order ASC
            ");
            $parentModules = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            $parentModules = [];
        }
    } else {
        $parentModules = getParentModulesOnly($pdo);
    }
    
    $stats = getModulesStats($pdo);
    ?>
    
    <div class="role-grid mb-4" style="grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));">
        <div class="role-stat-item card-stat"><i class="bi bi-boxes"></i> إجمالي الوحدات: <strong><?php echo $stats['total']; ?></strong></div>
        <div class="role-stat-item card-stat"><i class="bi bi-diagram-3"></i> وحدات رئيسية: <strong><?php echo $stats['parent_count']; ?></strong></div>
        <div class="role-stat-item card-stat"><i class="bi bi-diagram-2"></i> وحدات فرعية: <strong><?php echo $stats['child_count']; ?></strong></div>
        <div class="role-stat-item card-stat"><i class="bi bi-check-circle"></i> وحدات نشطة: <strong><?php echo $stats['active_count']; ?></strong></div>
    </div>
    
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-grid me-2"></i>وحدات النظام</h2>
                <p class="mb-0 small">إدارة وحدات النظام وترتيبها بشكل هرمي</p>
            </div>
            <?php if (hasPermission('modules', 'allow_add')): ?>
            <a href="modules.php?action=add" class="btn btn-light"><i class="bi bi-plus-lg me-2"></i>وحدة جديدة</a>
            <?php endif; ?>
        </div>
    </div>
    
    <div class="filter-card fade-in-up">
        <form method="GET" class="row g-3">
            <div class="col-md-5">
                <input type="text" name="search" class="form-control" placeholder="بحث باسم الوحدة أو المفتاح..." value="<?php echo htmlspecialchars($search); ?>">
            </div>
            <div class="col-md-3">
                <div class="form-check mt-2">
                    <input type="checkbox" name="show_inactive" id="show_inactive" value="1" <?php echo $showInactive ? 'checked' : ''; ?> onchange="this.form.submit()">
                    <label for="show_inactive">عرض الوحدات غير النشطة</label>
                </div>
            </div>
            <div class="col-md-4">
                <button type="submit" class="btn btn-primary"><i class="bi bi-search me-2"></i>بحث</button>
                <a href="modules.php" class="btn btn-secondary"><i class="bi bi-arrow-counterclockwise me-2"></i>إعادة</a>
            </div>
        </form>
    </div>
    
    <?php if (empty($parentModules)): ?>
        <div class="empty-state fade-in-up">
            <i class="bi bi-diagram-3"></i>
            <h5>لا توجد وحدات</h5>
            <p class="text-muted small">قم بإضافة وحدة جديدة لبدء بناء هيكل النظام</p>
            <?php if (hasPermission('modules', 'allow_add')): ?>
            <a href="modules.php?action=add" class="btn btn-primary-custom mt-2"><i class="bi bi-plus-lg me-2"></i>إضافة وحدة جديدة</a>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div id="parent-sortable">
            <?php foreach ($parentModules as $parent): 
                $children = getChildModulesByParent($pdo, $parent['id'], $showInactive);
                $childId = 'children-' . $parent['id'];
                $hasChildren = !empty($children);
                $permCount = getModulePermissionsCount($pdo, $parent['id']);
            ?>
            <div class="role-card card-item mb-3" data-id="<?php echo $parent['id']; ?>">
                <div class="role-card-header card-item-header parent-header d-flex align-items-center gap-2">
                    <div class="d-flex align-items-center flex-grow-1 gap-2">
                        <i class="bi bi-grip-vertical sort-handle"></i>
                        <?php if ($hasChildren): ?>
                        <span class="toggle-parent" data-target="#<?php echo $childId; ?>">
                            <i class="bi bi-chevron-down"></i>
                        </span>
                        <?php else: ?>
                        <span style="width:1rem;"></span>
                        <?php endif; ?>
                        <div class="role-icon-box card-icon-box">
                            <?php $pIcon = $parent['icon'] ?? 'bi bi-folder'; if (str_starts_with($pIcon, 'fa-') && !str_contains($pIcon, ' ')) $pIcon = 'fas ' . $pIcon; ?>
                            <i class="<?php echo htmlspecialchars($pIcon); ?>"></i>
                        </div>
                        <div>
                            <strong><?php echo htmlspecialchars($parent['module_name_ar']); ?></strong>
                            <span class="text-muted mx-1">|</span>
                            <small><?php echo htmlspecialchars($parent['module_name']); ?></small>
                            <span class="order-badge me-2">ترتيب: <?php echo $parent['sort_order']; ?></span>
                        </div>
                    </div>
                    <div class="d-flex align-items-center gap-2 flex-shrink-0">
                        <?php if ($hasChildren): ?>
                        <span class="system-badge info"><i class="bi bi-diagram-3 me-1"></i><?php echo count($children); ?></span>
                        <?php endif; ?>
                        <?php if (isset($parent['is_active']) && $parent['is_active']): ?>
                            <span class="system-badge active">نشط</span>
                        <?php else: ?>
                            <span class="system-badge inactive">غير نشط</span>
                        <?php endif; ?>
                        <div class="d-flex align-items-center gap-1 ms-auto role-actions card-item-footer">
                            <a href="modules.php?action=view&id=<?php echo $parent['id']; ?>" class="action-btn view-btn card-action info" title="عرض"><i class="bi bi-eye"></i></a>
                            <?php if (hasPermission('modules', 'allow_edit')): ?>
                                <a href="modules.php?action=edit&id=<?php echo $parent['id']; ?>" class="action-btn edit-btn card-action warning" title="تعديل"><i class="bi bi-pencil"></i></a>
                                <button onclick="toggleStatus(<?php echo $parent['id']; ?>, '<?php echo addslashes($parent['module_name_ar']); ?>')" 
                                        class="action-btn status-btn" 
                                        title="<?php echo isset($parent['is_active']) && $parent['is_active'] ? 'تعطيل' : 'تفعيل'; ?>">
                                    <i class="bi bi-<?php echo isset($parent['is_active']) && $parent['is_active'] ? 'toggle-off' : 'toggle-on'; ?>"></i>
                                </button>
                            <?php endif; ?>
                            <?php if (hasPermission('modules', 'allow_delete') && !$hasChildren): ?>
                            <a href="modules.php?action=delete&id=<?php echo $parent['id']; ?>" class="action-btn delete-btn card-action danger" title="حذف" onclick="return confirmDelete('<?php echo addslashes($parent['module_name_ar']); ?>')">
                                <i class="bi bi-trash"></i>
                            </a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php if ($hasChildren): ?>
                <div id="<?php echo $childId; ?>" class="children-container" style="padding-right: 2rem;">
                    <div class="child-sortable" data-parent="<?php echo $parent['id']; ?>">
                        <?php foreach ($children as $child): 
                            $childPerm = getModulePermissionsCount($pdo, $child['id']);
                        ?>
                        <div class="role-card card-item mb-2" data-id="<?php echo $child['id']; ?>" style="border-width:0; box-shadow:none; border:1px solid #e9ecef;">
                            <div class="role-card-header card-item-header parent-header d-flex align-items-center gap-2" style="padding:0.6rem 1rem;">
                                <div class="d-flex align-items-center flex-grow-1 gap-2">
                                    <i class="bi bi-grip-vertical sort-handle"></i>
                                    <div class="role-icon-box card-icon-box" style="width:28px; height:28px;">
                                        <?php $cIcon = $child['icon'] ?? 'bi bi-puzzle'; if (str_starts_with($cIcon, 'fa-') && !str_contains($cIcon, ' ')) $cIcon = 'fas ' . $cIcon; ?>
                                        <i class="<?php echo htmlspecialchars($cIcon); ?>"></i>
                                    </div>
                                    <div>
                                        <strong><?php echo htmlspecialchars($child['module_name_ar']); ?></strong>
                                        <span class="text-muted mx-1">|</span>
                                        <small><?php echo htmlspecialchars($child['module_name']); ?></small>
                                        <div class="small text-muted">
                                            <code><?php echo htmlspecialchars($child['module_key']); ?></code>
                                            <?php if ($child['route']): ?>
                                            <span class="mx-1">•</span>
                                            <i class="bi bi-link-45deg"></i> <?php echo htmlspecialchars($child['route']); ?>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                                <div class="d-flex align-items-center gap-2 flex-shrink-0">
                                    <span class="order-badge">ترتيب: <?php echo $child['sort_order']; ?></span>
                                    <?php if (isset($child['is_active']) && $child['is_active']): ?>
                                        <span class="system-badge active">نشط</span>
                                    <?php else: ?>
                                        <span class="system-badge inactive">غير نشط</span>
                                    <?php endif; ?>
                                    <div class="d-flex align-items-center gap-1 ms-auto role-actions card-item-footer">
                                        <a href="modules.php?action=view&id=<?php echo $child['id']; ?>" class="action-btn view-btn card-action info" title="عرض"><i class="bi bi-eye"></i></a>
                                        <?php if (hasPermission('modules', 'allow_edit')): ?>
                                            <a href="modules.php?action=edit&id=<?php echo $child['id']; ?>" class="action-btn edit-btn card-action warning" title="تعديل"><i class="bi bi-pencil"></i></a>
                                            <button onclick="toggleStatus(<?php echo $child['id']; ?>, '<?php echo addslashes($child['module_name_ar']); ?>')" 
                                                    class="action-btn status-btn"
                                                    title="<?php echo isset($child['is_active']) && $child['is_active'] ? 'تعطيل' : 'تفعيل'; ?>">
                                                <i class="bi bi-<?php echo isset($child['is_active']) && $child['is_active'] ? 'toggle-off' : 'toggle-on'; ?>"></i>
                                            </button>
                                        <?php endif; ?>
                                        <?php if (hasPermission('modules', 'allow_delete')): ?>
                                        <a href="modules.php?action=delete&id=<?php echo $child['id']; ?>" class="action-btn delete-btn card-action danger" title="حذف" onclick="return confirmDelete('<?php echo addslashes($child['module_name_ar']); ?>')">
                                            <i class="bi bi-trash"></i>
                                        </a>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>
        </div>
        <div class="alert alert-info mt-3">
            <i class="bi bi-arrows-move me-2"></i> يمكنك سحب الوحدات الرئيسية والفرعية لإعادة ترتيبها حسب الأفضلية
        </div>
    <?php endif; ?>
    <?php
}

function showAddForm($pdo) {
    if (!hasPermission('modules', 'allow_add')) {
        showMessage('error', 'ليس لديك صلاحية لإضافة وحدات');
        echo "<script>window.location.href = 'modules.php';</script>";
        exit;
    }
    
    $parents = getParentModulesOnly($pdo);
    ?>
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-plus-circle me-2"></i>إضافة وحدة جديدة</h2>
                <p class="mb-0 small">إضافة وحدة نمطية جديدة إلى النظام</p>
            </div>
            <a href="modules.php" class="btn btn-secondary"><i class="bi bi-arrow-right me-2"></i>رجوع</a>
        </div>
    </div>
    
    <div class="form-card role-card card-item fade-in-up">
        <div class="card-item-body">
            <form method="POST">
                <input type="hidden" name="action" value="add">
                
                <div class="role-card-header card-item-header"><i class="bi bi-info-circle me-2"></i>المعلومات الأساسية</div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">اسم الوحدة (عربي) <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="module_name_ar" required>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">اسم الوحدة (English) <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="module_name" required>
                    </div>
                </div>
                
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">مفتاح الوحدة <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="module_key" required placeholder="مثال: dashboard, patients">
                        <small class="text-muted">مفتاح برمجي فريد يستخدم في الصلاحيات</small>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الوحدة الأب</label>
                        <select class="form-select" name="parent_id">
                            <option value="">لا يوجد (وحدة رئيسية)</option>
                            <?php foreach ($parents as $p): ?>
                            <option value="<?php echo $p['id']; ?>"><?php echo htmlspecialchars($p['module_name_ar']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                
                <div class="role-card-header card-item-header mt-4"><i class="bi bi-text-paragraph me-2"></i>الوصف</div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الوصف (عربي)</label>
                        <textarea class="form-control" name="description_ar" rows="3"></textarea>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الوصف (English)</label>
                        <textarea class="form-control" name="description" rows="3"></textarea>
                    </div>
                </div>
                
                <div class="role-card-header card-item-header mt-4"><i class="bi bi-gear me-2"></i>الإعدادات</div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">أيقونة الوحدة</label>
                        <div class="input-group">
                            <input type="text" class="form-control" name="icon" id="icon_add" placeholder="bi bi-dashboard" oninput="previewIcon('icon_add', 'icon_preview_add')">
                            <span class="input-group-text" id="icon_preview_add"><i class="bi bi-dashboard"></i></span>
                        </div>
                        <small class="text-muted">اختر من الأيقونات أدناه أو اكتب اسم الأيقونة يدوياً</small>
                        <div class="icon-picker mt-2" style="max-height:120px;overflow-y:auto;display:flex;flex-wrap:wrap;gap:4px;padding:6px;border:1px solid #e9ecef;border-radius:8px;">
                            <span class="icon-option" onclick="pickIcon('icon_add', 'icon_preview_add', 'bi bi-dashboard')"><i class="bi bi-dashboard"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_add', 'icon_preview_add', 'bi bi-people')"><i class="bi bi-people"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_add', 'icon_preview_add', 'bi bi-calendar-check')"><i class="bi bi-calendar-check"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_add', 'icon_preview_add', 'bi bi-clipboard-pulse')"><i class="bi bi-clipboard-pulse"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_add', 'icon_preview_add', 'bi bi-cash-stack')"><i class="bi bi-cash-stack"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_add', 'icon_preview_add', 'bi bi-graph-up')"><i class="bi bi-graph-up"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_add', 'icon_preview_add', 'bi bi-gear')"><i class="bi bi-gear"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_add', 'icon_preview_add', 'bi bi-person-badge')"><i class="bi bi-person-badge"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_add', 'icon_preview_add', 'bi bi-box-seam')"><i class="bi bi-box-seam"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_add', 'icon_preview_add', 'bi bi-truck')"><i class="bi bi-truck"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_add', 'icon_preview_add', 'bi bi-building')"><i class="bi bi-building"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_add', 'icon_preview_add', 'bi bi-clock')"><i class="bi bi-clock"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_add', 'icon_preview_add', 'bi bi-shield-check')"><i class="bi bi-shield-check"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_add', 'icon_preview_add', 'bi bi-file-earmark-text')"><i class="bi bi-file-earmark-text"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_add', 'icon_preview_add', 'bi bi-cpu')"><i class="bi bi-cpu"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_add', 'icon_preview_add', 'fas fa-robot')"><i class="fas fa-robot"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_add', 'icon_preview_add', 'fas fa-tooth')"><i class="fas fa-tooth"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_add', 'icon_preview_add', 'fas fa-prescription-bottle')"><i class="fas fa-prescription-bottle"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_add', 'icon_preview_add', 'fas fa-user-md')"><i class="fas fa-user-md"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_add', 'icon_preview_add', 'fas fa-microscope')"><i class="fas fa-microscope"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_add', 'icon_preview_add', 'fas fa-chart-pie')"><i class="fas fa-chart-pie"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_add', 'icon_preview_add', 'fas fa-sitemap')"><i class="fas fa-sitemap"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_add', 'icon_preview_add', 'fas fa-calculator')"><i class="fas fa-calculator"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_add', 'icon_preview_add', 'fas fa-clinic-medical')"><i class="fas fa-clinic-medical"></i></span>
                        </div>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">مسار الوحدة</label>
                        <input type="text" class="form-control" name="route" placeholder="/dashboard">
                    </div>
                </div>
                
                <div class="form-check mb-3">
                    <input type="checkbox" class="form-check-input" name="is_active" id="is_active" checked>
                    <label class="form-check-label" for="is_active">نشط</label>
                </div>
                
                <hr>
                <div class="d-flex justify-content-end gap-2">
                    <a href="modules.php" class="btn btn-secondary">إلغاء</a>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-floppy me-2"></i>حفظ</button>
                </div>
            </form>
        </div>
    </div>
    <?php
}

function showEditForm($pdo, $id) {
    if (!hasPermission('modules', 'allow_edit')) {
        showMessage('error', 'ليس لديك صلاحية لتعديل الوحدات');
        echo "<script>window.location.href = 'modules.php';</script>";
        exit;
    }
    
    $stmt = $pdo->prepare("SELECT * FROM modules WHERE id = ?");
    $stmt->execute([$id]);
    $module = $stmt->fetch();
    
    if (!$module) {
        showMessage('error', 'الوحدة غير موجودة');
        echo "<script>window.location.href = 'modules.php';</script>";
        exit;
    }
    
    $parents = getParentModulesOnly($pdo);
    ?>
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-pencil me-2"></i>تعديل الوحدة</h2>
                <p class="mb-0 small">تعديل: <strong><?php echo htmlspecialchars($module['module_name_ar']); ?></strong> &mdash; الترتيب الحالي: <span class="badge bg-secondary"><?php echo $module['sort_order']; ?></span></p>
            </div>
            <div>
                <a href="modules.php" class="btn btn-secondary me-2"><i class="bi bi-arrow-right me-2"></i>رجوع</a>
                <a href="modules.php?action=view&id=<?php echo $id; ?>" class="btn btn-info"><i class="bi bi-eye me-2"></i>عرض</a>
            </div>
        </div>
    </div>
    
    <div class="form-card role-card card-item fade-in-up">
        <div class="card-item-body">
            <form method="POST">
                <input type="hidden" name="action" value="edit">
                
                <div class="role-card-header card-item-header"><i class="bi bi-info-circle me-2"></i>المعلومات الأساسية</div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">اسم الوحدة (عربي) <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="module_name_ar" value="<?php echo htmlspecialchars($module['module_name_ar']); ?>" required>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">اسم الوحدة (English) <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="module_name" value="<?php echo htmlspecialchars($module['module_name']); ?>" required>
                    </div>
                </div>
                
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">مفتاح الوحدة <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="module_key" value="<?php echo htmlspecialchars($module['module_key']); ?>" required>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الوحدة الأب</label>
                        <select class="form-select" name="parent_id">
                            <option value="">لا يوجد (وحدة رئيسية)</option>
                            <?php foreach ($parents as $p): ?>
                                <?php if ($p['id'] != $module['id']): ?>
                                <option value="<?php echo $p['id']; ?>" <?php echo $module['parent_id'] == $p['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($p['module_name_ar']); ?>
                                </option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                
                <div class="role-card-header card-item-header mt-4"><i class="bi bi-text-paragraph me-2"></i>الوصف</div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الوصف (عربي)</label>
                        <textarea class="form-control" name="description_ar" rows="3"><?php echo htmlspecialchars($module['description_ar'] ?? ''); ?></textarea>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الوصف (English)</label>
                        <textarea class="form-control" name="description" rows="3"><?php echo htmlspecialchars($module['description'] ?? ''); ?></textarea>
                    </div>
                </div>
                
                <div class="role-card-header card-item-header mt-4"><i class="bi bi-gear me-2"></i>الإعدادات</div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">أيقونة الوحدة</label>
                        <div class="input-group">
                            <input type="text" class="form-control" name="icon" id="icon_edit" value="<?php echo htmlspecialchars($module['icon'] ?? ''); ?>" placeholder="bi bi-dashboard" oninput="previewIcon('icon_edit', 'icon_preview_edit')">
                            <span class="input-group-text" id="icon_preview_edit"><i class="<?php echo htmlspecialchars($module['icon'] ?? 'bi bi-dashboard'); ?>"></i></span>
                        </div>
                        <small class="text-muted">اختر من الأيقونات أدناه أو اكتب اسم الأيقونة يدوياً</small>
                        <div class="icon-picker mt-2" style="max-height:120px;overflow-y:auto;display:flex;flex-wrap:wrap;gap:4px;padding:6px;border:1px solid #e9ecef;border-radius:8px;">
                            <span class="icon-option" onclick="pickIcon('icon_edit', 'icon_preview_edit', 'bi bi-dashboard')"><i class="bi bi-dashboard"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_edit', 'icon_preview_edit', 'bi bi-people')"><i class="bi bi-people"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_edit', 'icon_preview_edit', 'bi bi-calendar-check')"><i class="bi bi-calendar-check"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_edit', 'icon_preview_edit', 'bi bi-clipboard-pulse')"><i class="bi bi-clipboard-pulse"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_edit', 'icon_preview_edit', 'bi bi-cash-stack')"><i class="bi bi-cash-stack"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_edit', 'icon_preview_edit', 'bi bi-graph-up')"><i class="bi bi-graph-up"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_edit', 'icon_preview_edit', 'bi bi-gear')"><i class="bi bi-gear"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_edit', 'icon_preview_edit', 'bi bi-person-badge')"><i class="bi bi-person-badge"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_edit', 'icon_preview_edit', 'bi bi-box-seam')"><i class="bi bi-box-seam"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_edit', 'icon_preview_edit', 'bi bi-truck')"><i class="bi bi-truck"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_edit', 'icon_preview_edit', 'bi bi-building')"><i class="bi bi-building"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_edit', 'icon_preview_edit', 'bi bi-clock')"><i class="bi bi-clock"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_edit', 'icon_preview_edit', 'bi bi-shield-check')"><i class="bi bi-shield-check"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_edit', 'icon_preview_edit', 'bi bi-file-earmark-text')"><i class="bi bi-file-earmark-text"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_edit', 'icon_preview_edit', 'bi bi-cpu')"><i class="bi bi-cpu"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_edit', 'icon_preview_edit', 'fas fa-robot')"><i class="fas fa-robot"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_edit', 'icon_preview_edit', 'fas fa-tooth')"><i class="fas fa-tooth"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_edit', 'icon_preview_edit', 'fas fa-prescription-bottle')"><i class="fas fa-prescription-bottle"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_edit', 'icon_preview_edit', 'fas fa-user-md')"><i class="fas fa-user-md"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_edit', 'icon_preview_edit', 'fas fa-microscope')"><i class="fas fa-microscope"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_edit', 'icon_preview_edit', 'fas fa-chart-pie')"><i class="fas fa-chart-pie"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_edit', 'icon_preview_edit', 'fas fa-sitemap')"><i class="fas fa-sitemap"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_edit', 'icon_preview_edit', 'fas fa-calculator')"><i class="fas fa-calculator"></i></span>
                            <span class="icon-option" onclick="pickIcon('icon_edit', 'icon_preview_edit', 'fas fa-clinic-medical')"><i class="fas fa-clinic-medical"></i></span>
                        </div>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">مسار الوحدة</label>
                        <input type="text" class="form-control" name="route" value="<?php echo htmlspecialchars($module['route'] ?? ''); ?>" placeholder="/dashboard">
                    </div>
                </div>
                
                <div class="form-check mb-3">
                    <input type="checkbox" class="form-check-input" name="is_active" id="is_active" <?php echo $module['is_active'] ? 'checked' : ''; ?>>
                    <label class="form-check-label" for="is_active">نشط</label>
                </div>
                
                <hr>
                <div class="d-flex justify-content-end gap-2">
                    <a href="modules.php" class="btn btn-secondary">إلغاء</a>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-floppy me-2"></i>حفظ</button>
                </div>
            </form>
        </div>
    </div>
    <?php
}

function showDetails($pdo, $id) {
    $stmt = $pdo->prepare("
        SELECT m.*, p.module_name_ar as parent_name, p.sort_order as parent_order
        FROM modules m
        LEFT JOIN modules p ON m.parent_id = p.id
        WHERE m.id = ?
    ");
    $stmt->execute([$id]);
    $module = $stmt->fetch();
    
    if (!$module) {
        showMessage('error', 'الوحدة غير موجودة');
        echo "<script>window.location.href = 'modules.php';</script>";
        exit;
    }
    
    $children = getChildModulesByParent($pdo, $id, true);
    $permCount = getModulePermissionsCount($pdo, $id);
    ?>
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-cubes me-2"></i>تفاصيل الوحدة</h2>
                <p class="mb-0 small">عرض معلومات الوحدة</p>
            </div>
            <div>
                <?php if (hasPermission('modules', 'allow_edit')): ?>
                <a href="modules.php?action=edit&id=<?php echo $id; ?>" class="btn btn-warning me-2"><i class="bi bi-pencil me-2"></i>تعديل</a>
                <?php endif; ?>
                <a href="modules.php" class="btn btn-secondary"><i class="bi bi-arrow-right me-2"></i>رجوع</a>
            </div>
        </div>
    </div>
    
    <div class="row">
        <div class="col-md-8">
            <div class="role-card card-item mb-4">
                <div class="role-card-body card-item-body">
                    <div class="row">
                        <div class="col-md-6">
                            <h5><i class="bi bi-info-circle me-2"></i>المعلومات الأساسية</h5>
                            <table class="table table-borderless">
                                <tr><td width="40%"><strong>الاسم (عربي):</strong></td><td><?php echo htmlspecialchars($module['module_name_ar']); ?></td></tr>
                                <tr><td><strong>الاسم (English):</strong></td><td><?php echo htmlspecialchars($module['module_name']); ?></td></tr>
                                <tr><td><strong>مفتاح الوحدة:</strong></td><td><code><?php echo htmlspecialchars($module['module_key']); ?></code></td></tr>
                                <tr><td><strong>الوحدة الأب:</strong></td><td><?php echo $module['parent_name'] ? htmlspecialchars($module['parent_name']) . ' (ترتيب: ' . $module['parent_order'] . ')' : '<span class="text-muted">وحدة رئيسية</span>'; ?></td></tr>
                                <tr><td><strong>ترتيب العرض:</strong></td><td><span class="badge bg-secondary"><?php echo $module['sort_order']; ?></span></td></tr>
                            </table>
                        </div>
                        <div class="col-md-6">
                            <h5><i class="bi bi-gear me-2"></i>الإعدادات</h5>
                            <table class="table table-borderless">
                                <?php $detIcon = $module['icon'] ?? 'bi bi-puzzle'; if (str_starts_with($detIcon, 'fa-') && !str_contains($detIcon, ' ')) $detIcon = 'fas ' . $detIcon; ?>
                                <tr><td width="40%"><strong>أيقونة:</strong></td><td><i class="<?php echo htmlspecialchars($detIcon); ?>"></i> <?php echo htmlspecialchars($module['icon'] ?? '---'); ?></td></tr>
                                <tr><td><strong>المسار:</strong></td><td><code><?php echo htmlspecialchars($module['route'] ?? '---'); ?></code></td></tr>
                                <tr><td><strong>الحالة:</strong></td><td><?php echo $module['is_active'] ? '<span class="system-badge active">نشط</span>' : '<span class="system-badge inactive">غير نشط</span>'; ?></td></tr>
                                <tr><td><strong>تاريخ الإنشاء:</strong></td><td><?php echo formatDateTime($module['created_at']); ?></td></tr>
                                <tr><td><strong>آخر تحديث:</strong></td><td><?php echo formatDateTime($module['updated_at']); ?></td></tr>
                            </table>
                        </div>
                    </div>
                    
                    <?php if ($module['description_ar'] || $module['description']): ?>
                    <h5 class="mt-3"><i class="bi bi-text-paragraph me-2"></i>الوصف</h5>
                    <div class="row">
                        <div class="col-md-6"><strong>العربية:</strong><br><?php echo nl2br(htmlspecialchars($module['description_ar'] ?? '---')); ?></div>
                        <div class="col-md-6"><strong>English:</strong><br><?php echo nl2br(htmlspecialchars($module['description'] ?? '---')); ?></div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            
            <?php if ($children): ?>
            <div class="role-card card-item">
                <div class="role-card-header card-item-header">
                    <i class="bi bi-diagram-3 me-2"></i> الوحدات الفرعية (<?php echo count($children); ?>)
                </div>
                <div class="role-card-body card-item-body p-0">
                    <table class="table table-hover mb-0">
                        <thead class="table-light">
                            <tr><th>#</th><th>الاسم</th><th>المفتاح</th><th>الترتيب</th><th>الحالة</th><th></th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($children as $i => $c): ?>
                            <tr>
                                <td><?php echo $i+1; ?></td>
                                <?php $cIcon = $c['icon'] ?? 'bi bi-puzzle'; if (str_starts_with($cIcon, 'fa-') && !str_contains($cIcon, ' ')) $cIcon = 'fas ' . $cIcon; ?>
                                <td><i class="<?php echo htmlspecialchars($cIcon); ?> me-2"></i><?php echo htmlspecialchars($c['module_name_ar']); ?></td>
                                <td><code><?php echo htmlspecialchars($c['module_key']); ?></code></td>
                                <td><?php echo $c['sort_order']; ?></td>
                                <td><?php echo $c['is_active'] ? '<span class="system-badge active">نشط</span>' : '<span class="system-badge inactive">غير نشط</span>'; ?></td>
                                <td><a href="modules.php?action=view&id=<?php echo $c['id']; ?>" class="btn btn-sm btn-info"><i class="bi bi-eye"></i></a></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <?php endif; ?>
        </div>
        
        <div class="col-md-4">
            <div class="role-card card-item mb-4">
                <div class="role-card-header card-item-header">
                    <i class="bi bi-pie-chart me-2"></i> الإحصائيات
                </div>
                <div class="role-stats card-stats">
                    <div class="role-stat-item card-stat"><i class="bi bi-diagram-2"></i> <span class="display-6"><?php echo count($children); ?></span> الوحدات الفرعية</div>
                    <div class="role-stat-item card-stat"><i class="bi bi-people"></i> <span class="display-6"><?php echo $permCount['role_count']; ?></span> أدوار مرتبطة</div>
                    <div class="role-stat-item card-stat"><i class="bi bi-person"></i> <span class="display-6"><?php echo $permCount['user_count']; ?></span> مستخدمين مرتبطين</div>
                </div>
            </div>
        </div>
    </div>
    <?php
}
?>
