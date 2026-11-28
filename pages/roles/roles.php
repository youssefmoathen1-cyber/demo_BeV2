<?php
// pages/roles/roles.php - إدارة الأدوار
require_once '../../config/config.php';

if (!isset($_SESSION['user_id'])) {
    echo "<script>window.location.href = '../../auth/login.php';</script>";
    exit;
}

if (!hasPermission('roles', 'allow_view')) {
    echo "<script>window.location.href = '../../unauthorized.php';</script>";
    exit;
}

$action = $_GET['action'] ?? 'list';
$roleId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    handleRoleSubmission($pdo, $action, $roleId);
}

function handleRoleSubmission($pdo, $action, $roleId) {
    switch ($action) {
        case 'add':
            if (!hasPermission('roles', 'allow_add')) {
                showMessage('danger', 'ليس لديك صلاحية لإضافة أدوار جديدة');
                header('Location: roles.php'); exit;
            }
            $role_name = trim($_POST['role_name'] ?? '');
            $role_name_ar = trim($_POST['role_name_ar'] ?? '');
            $role_key = trim($_POST['role_key'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $description_ar = trim($_POST['description_ar'] ?? '');
            $priority_level = intval($_POST['priority_level'] ?? 0);
            $is_system = isset($_POST['is_system']) ? 1 : 0;
            
            if (empty($role_name) || empty($role_name_ar) || empty($role_key)) {
                showMessage('danger', 'الرجاء إدخال جميع البيانات المطلوبة');
                header('Location: roles.php?action=add'); exit;
            }
            $checkStmt = $pdo->prepare("SELECT id FROM roles WHERE role_key = ?");
            $checkStmt->execute([$role_key]);
            if ($checkStmt->fetch()) {
                showMessage('danger', 'المفتاح البرمجي موجود بالفعل');
                header('Location: roles.php?action=add'); exit;
            }
            try {
                $stmt = $pdo->prepare("INSERT INTO roles (role_name, role_name_ar, role_key, description, description_ar, priority_level, is_system, created_at, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?)");
                $stmt->execute([$role_name, $role_name_ar, $role_key, $description, $description_ar, $priority_level, $is_system, $_SESSION['user_id']]);
                $newRoleId = $pdo->lastInsertId();
                logAudit($pdo, 'INSERT', 'roles', $newRoleId, null, ['role_name' => $role_name, 'role_name_ar' => $role_name_ar, 'role_key' => $role_key]);
                showMessage('success', 'تم إضافة الدور بنجاح');
                header('Location: roles.php'); exit;
            } catch (Exception $e) {
                showMessage('danger', 'حدث خطأ');
                header('Location: roles.php?action=add'); exit;
            }
            break;
            
        case 'edit':
            if (!hasPermission('roles', 'allow_edit')) {
                showMessage('danger', 'ليس لديك صلاحية لتعديل الأدوار');
                header('Location: roles.php'); exit;
            }
            $role_name = trim($_POST['role_name'] ?? '');
            $role_name_ar = trim($_POST['role_name_ar'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $description_ar = trim($_POST['description_ar'] ?? '');
            $priority_level = intval($_POST['priority_level'] ?? 0);
            $is_system = isset($_POST['is_system']) ? 1 : 0;
            
            if (empty($role_name) || empty($role_name_ar)) {
                showMessage('danger', 'الرجاء إدخال جميع البيانات المطلوبة');
                header('Location: roles.php?action=edit&id=' . $roleId); exit;
            }
            try {
                $oldStmt = $pdo->prepare("SELECT * FROM roles WHERE id = ?");
                $oldStmt->execute([$roleId]);
                $oldData = $oldStmt->fetch(PDO::FETCH_ASSOC);
                
                $stmt = $pdo->prepare("UPDATE roles SET role_name=?, role_name_ar=?, description=?, description_ar=?, priority_level=?, is_system=?, updated_at=NOW(), updated_by=? WHERE id=? AND is_system=0");
                $result = $stmt->execute([$role_name, $role_name_ar, $description, $description_ar, $priority_level, $is_system, $_SESSION['user_id'], $roleId]);
                
                if ($result) {
                    logAudit($pdo, 'UPDATE', 'roles', $roleId, $oldData, ['role_name' => $role_name, 'role_name_ar' => $role_name_ar]);
                    showMessage('success', 'تم تحديث الدور بنجاح');
                } else {
                    showMessage('warning', 'لا يمكن تعديل الأدوار النظامية');
                }
                header('Location: roles.php'); exit;
            } catch (Exception $e) {
                showMessage('danger', 'حدث خطأ');
                header('Location: roles.php?action=edit&id=' . $roleId); exit;
            }
            break;
            
        case 'delete':
            if (!hasPermission('roles', 'allow_delete')) {
                showMessage('danger', 'ليس لديك صلاحية لحذف الأدوار');
                header('Location: roles.php'); exit;
            }
            try {
                $checkStmt = $pdo->prepare("SELECT is_system FROM roles WHERE id = ?");
                $checkStmt->execute([$roleId]);
                $role = $checkStmt->fetch();
                if ($role && $role['is_system'] == 1) {
                    showMessage('warning', 'لا يمكن حذف الأدوار النظامية');
                    header('Location: roles.php'); exit;
                }
                $userStmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role_id = ?");
                $userStmt->execute([$roleId]);
                if ($userStmt->fetchColumn() > 0) {
                    showMessage('warning', 'لا يمكن حذف الدور لأنه مرتبط بمستخدمين');
                    header('Location: roles.php'); exit;
                }
                $oldStmt = $pdo->prepare("SELECT * FROM roles WHERE id = ?");
                $oldStmt->execute([$roleId]);
                $oldData = $oldStmt->fetch(PDO::FETCH_ASSOC);
                
                $permStmt = $pdo->prepare("DELETE FROM role_permissions WHERE role_id = ?");
                $permStmt->execute([$roleId]);
                $stmt = $pdo->prepare("DELETE FROM roles WHERE id = ? AND is_system = 0");
                $result = $stmt->execute([$roleId]);
                
                if ($result) {
                    logAudit($pdo, 'DELETE', 'roles', $roleId, $oldData, null);
                    showMessage('success', 'تم حذف الدور بنجاح');
                } else {
                    showMessage('warning', 'لا يمكن حذف الأدوار النظامية');
                }
                header('Location: roles.php'); exit;
            } catch (Exception $e) {
                showMessage('danger', 'حدث خطأ');
                header('Location: roles.php'); exit;
            }
            break;
    }
}

function getRoleIcon($roleKey) {
    $icons = [
        'super_admin' => 'fa-crown', 'admin' => 'fa-user-shield', 'doctor' => 'fa-user-md',
        'nurse' => 'fa-user-nurse', 'receptionist' => 'fa-user-tie', 'accountant' => 'fa-calculator',
        'lab_manager' => 'fa-microscope', 'lab_tech' => 'fa-flask', 'inventory_manager' => 'fa-boxes',
        'patient_coordinator' => 'fa-handshake'
    ];
    return $icons[$roleKey] ?? 'fa-user';
}

include '../../includes/header.php';
?>
<style>

.page-header .btn-light {
    background:rgba(255,255,255,0.15); border:1px solid rgba(255,255,255,0.25);
    color:white!important; border-radius:12px; transition:var(--transition);
    font-family:var(--font-family-primary);
}
.page-header .btn-light:hover { background:rgba(255,255,255,0.25); }

/* Unique to roles page (card system classes are in custom.css) */
.form-card { background:var(--card-bg); border-radius:var(--radius-sm); box-shadow:var(--shadow); overflow:hidden; }
.form-card .card-body { padding:1.5rem; }
.form-label { font-size:.78rem; font-weight:600; color:var(--dark); margin-bottom:.3rem; }
.form-check-input:checked { background-color:var(--primary); border-color:var(--primary); }
.help-text { font-size:.72rem; color:var(--secondary); margin-top:3px; }
.btn-primary-custom {
    background:var(--primary-gradient); border:none; border-radius:12px;
    padding:.6rem 1.2rem; font-weight:600; transition:var(--transition);
    color:white; display:inline-flex; align-items:center; gap:.5rem;
    text-decoration:none; font-family:var(--font-family-primary);
}
.btn-primary-custom:hover { transform:translateY(-2px); box-shadow:0 6px 20px rgba(40,167,69,0.3); color:white; }
.btn-outline-custom {
    background:transparent; border:1px solid var(--border); border-radius:12px;
    padding:.6rem 1.2rem; font-weight:500; transition:var(--transition);
    color:var(--secondary); display:inline-flex; align-items:center; gap:.5rem;
    text-decoration:none; font-family:var(--font-family-primary);
}
.btn-outline-custom:hover { background:var(--light); color:var(--dark); }

/* Empty state */
.empty-state { text-align:center; padding:4rem 2rem; background:var(--card-bg); border-radius:var(--radius-sm); box-shadow:var(--shadow-sm); }
.empty-state i { font-size:4rem; color:#cbd5e1; margin-bottom:1rem; display:block; }
.empty-state h4 { font-weight:600; }
@keyframes fadeUp { from{opacity:0;transform:translateY(16px)} to{opacity:1;transform:translateY(0)} }
.fade-in-up { animation:fadeUp .4s ease forwards; }

@media (max-width:768px){
    .page-header { padding:1.25rem; }
    .card-item-header { flex-direction:column; text-align:center; }
    .card-item-footer { flex-wrap:wrap; }
    .card-action span { display:none; }
}
@media print { .no-print { display:none!important; } }
</style>


<div class="container-fluid py-3 px-3 px-md-4">
    <?php echo displaySessionMessages(); ?>

    <?php if ($action === 'list'): ?>

    <!-- Header -->
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-people-fill me-2"></i>إدارة الأدوار</h2>
                <p class="mb-0 small">إدارة أدوار المستخدمين وصلاحياتهم في النظام</p>
            </div>
            <?php if (hasPermission('roles', 'allow_add')): ?>
            <a href="roles.php?action=add" class="btn btn-light"><i class="bi bi-plus-lg me-2"></i>إضافة دور</a>
            <?php endif; ?>
        </div>
    </div>

    <?php
    $stmt = $pdo->prepare("SELECT r.*, COUNT(DISTINCT u.id) as user_count, COUNT(DISTINCT rp.id) as permissions_count FROM roles r LEFT JOIN users u ON r.id = u.role_id LEFT JOIN role_permissions rp ON r.id = rp.role_id GROUP BY r.id ORDER BY r.priority_level DESC, r.role_name");
    $stmt->execute();
    $roles = $stmt->fetchAll();
    ?>

    <?php if (empty($roles)): ?>
    <div class="empty-state fade-in-up">
        <i class="bi bi-people-slash"></i>
        <h4>لا توجد أدوار</h4>
        <p class="text-muted small">لم يتم إضافة أي أدوار في النظام بعد.</p>
        <?php if (hasPermission('roles', 'allow_add')): ?>
        <a href="roles.php?action=add" class="btn btn-primary-custom"><i class="bi bi-plus-lg me-2"></i>إضافة دور</a>
        <?php endif; ?>
    </div>
    <?php else: ?>
    <div class="role-grid card-grid">
        <?php $loopIdx = 0; foreach ($roles as $role): $loopIdx++; ?>
        <div class="role-card card-item <?php echo $role['is_system'] ? 'system' : ''; ?> fade-in-up" style="animation-delay:<?php echo $loopIdx*0.04; ?>s">
            <div class="role-card-header card-item-header">
                <div class="d-flex align-items-center gap-3">
                    <div class="role-icon-box card-icon-box"><i class="fas <?php echo getRoleIcon($role['role_key']); ?>"></i></div>
                    <div>
                        <div class="role-name-text card-title"><?php echo htmlspecialchars($role['role_name_ar']); ?></div>
                        <div class="role-key-text card-subtitle"><i class="bi bi-tag me-1"></i><?php echo htmlspecialchars($role['role_key']); ?></div>
                    </div>
                </div>
                <?php if ($role['is_system']): ?>
                <span class="card-badge warning"><i class="bi bi-shield-check"></i> نظامي</span>
                <?php endif; ?>
            </div>
            <div class="role-card-body card-item-body">
                <div class="role-desc card-desc"><?php echo htmlspecialchars($role['description_ar'] ?? $role['description'] ?? 'لا يوجد وصف'); ?></div>
                <div class="role-stats card-stats">
                    <span class="role-stat-item card-stat"><i class="bi bi-people text-primary"></i><?php echo $role['user_count']; ?> مستخدم</span>
                    <span class="role-stat-item card-stat"><i class="bi bi-key text-success"></i><?php echo $role['permissions_count']; ?> صلاحية</span>
                    <span class="role-stat-item card-stat"><i class="bi bi-bar-chart text-info"></i>أولوية: <?php echo $role['priority_level']; ?></span>
                </div>
            </div>
            <div class="role-actions card-item-footer">
                <a href="../role_permissions/role_permissions.php?action=edit&id=<?php echo $role['id']; ?>" class="action-btn card-action perm-btn primary" title="الصلاحيات"><i class="bi bi-shield-check"></i><span>صلاحيات</span></a>
                <?php if (hasPermission('roles', 'allow_edit') && (!$role['is_system'] || true)): ?>
                <a href="roles.php?action=edit&id=<?php echo $role['id']; ?>" class="action-btn card-action edit-btn warning" title="تعديل"><i class="bi bi-pencil"></i><span>تعديل</span></a>
                <?php endif; ?>
                <?php if (hasPermission('roles', 'allow_delete') && !$role['is_system'] && $role['user_count'] == 0): ?>
                <button class="action-btn card-action delete-btn danger" onclick="confirmDelete(<?php echo $role['id']; ?>, '<?php echo htmlspecialchars($role['role_name_ar'], ENT_QUOTES); ?>')" title="حذف"><i class="bi bi-trash"></i><span>حذف</span></button>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php elseif ($action === 'add'): ?>

    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-plus-circle me-2"></i>إضافة دور جديد</h2>
                <p class="mb-0 small">إنشاء دور جديد في النظام وتحديد صلاحياته لاحقاً</p>
            </div>
            <a href="roles.php" class="btn btn-light"><i class="bi bi-arrow-right me-2"></i>العودة</a>
        </div>
    </div>

    <div class="row justify-content-center fade-in-up">
        <div class="col-lg-8">
            <div class="form-card role-card card-item">
                <div class="card-item-header">
                    <h5 class="mb-0"><i class="bi bi-info-circle text-success ms-2"></i>معلومات الدور الأساسية</h5>
                </div>
                <div class="card-item-body">
                    <form method="POST" action="roles.php?action=add">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label">اسم الدور (بالإنجليزية) <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="role_name" placeholder="مثال: Doctor" required>
                                <div class="help-text">يستخدم للعرض في الواجهات الإنجليزية</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">اسم الدور (بالعربية) <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="role_name_ar" id="role_name_ar" placeholder="مثال: طبيب" required>
                                <div class="help-text">يستخدم للعرض في الواجهات العربية</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">المفتاح البرمجي <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="role_key" id="role_key" placeholder="مثال: doctor" required>
                                <div class="help-text">مفتاح فريد (أحرف إنجليزية صغيرة وشرطة سفلية)</div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">مستوى الأولوية</label>
                                <input type="number" class="form-control" name="priority_level" value="0" min="0" max="100">
                                <div class="help-text">كلما زاد الرقم زادت الأولوية</div>
                            </div>
                            <div class="col-12">
                                <div class="form-check">
                                    <input type="checkbox" class="form-check-input" id="is_system" name="is_system" value="1">
                                    <label class="form-check-label" for="is_system"><i class="bi bi-shield-check text-warning me-1"></i>دور نظامي (لا يمكن حذفه)</label>
                                    <div class="help-text">الأدوار النظامية لا يمكن حذفها أو تعديل مفتاحها البرمجي</div>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">وصف الدور (بالإنجليزية)</label>
                                <textarea class="form-control" name="description" rows="3" placeholder="وصف مختصر بالإنجليزية"></textarea>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">وصف الدور (بالعربية)</label>
                                <textarea class="form-control" name="description_ar" rows="3" placeholder="وصف مختصر بالعربية"></textarea>
                            </div>
                        </div>
                        <div class="d-flex gap-2 mt-4 pt-3 border-top">
                            <button type="submit" class="btn btn-primary-custom"><i class="bi bi-save"></i> إضافة الدور</button>
                            <a href="roles.php" class="btn btn-outline-custom"><i class="bi bi-x-lg"></i> إلغاء</a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <?php elseif ($action === 'edit'): ?>

    <?php
    $stmt = $pdo->prepare("SELECT * FROM roles WHERE id = ?");
    $stmt->execute([$roleId]);
    $role = $stmt->fetch();
    if (!$role) { echo '<div class="alert alert-danger">الدور غير موجود</div>'; include '../../includes/footer.php'; exit; }
    if (!hasPermission('roles', 'allow_edit')) { echo '<div class="alert alert-danger">ليس لديك صلاحية</div>'; include '../../includes/footer.php'; exit; }
    ?>

    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-pencil-square me-2"></i>تعديل: <?php echo htmlspecialchars($role['role_name_ar']); ?></h2>
                <p class="mb-0 small">
                    <i class="bi bi-tag me-1"></i>المفتاح: <code style="color:#fff;background:rgba(255,255,255,0.15);padding:1px 6px;border-radius:4px;"><?php echo htmlspecialchars($role['role_key']); ?></code>
                    <?php if ($role['is_system']): ?><span class="badge bg-warning text-dark ms-2"><i class="bi bi-shield-check"></i> نظامي</span><?php endif; ?>
                </p>
            </div>
            <div class="d-flex gap-2">
                <a href="roles.php" class="btn btn-light"><i class="bi bi-arrow-right me-2"></i>العودة</a>
                <a href="../role_permissions/role_permissions.php?action=edit&id=<?php echo $roleId; ?>" class="btn btn-light"><i class="bi bi-shield-check me-2"></i>الصلاحيات</a>
            </div>
        </div>
    </div>

    <div class="row justify-content-center fade-in-up">
        <div class="col-lg-8">
            <div class="form-card role-card card-item">
                <div class="card-item-header">
                    <h5 class="mb-0"><i class="bi bi-info-circle text-success ms-2"></i>معلومات الدور الأساسية</h5>
                </div>
                <div class="card-item-body">
                    <form method="POST" action="roles.php?action=edit&id=<?php echo $roleId; ?>">
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label">اسم الدور (بالإنجليزية) <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="role_name" value="<?php echo htmlspecialchars($role['role_name']); ?>" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">اسم الدور (بالعربية) <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="role_name_ar" value="<?php echo htmlspecialchars($role['role_name_ar']); ?>" required>
                            </div>
                            <?php if (!$role['is_system']): ?>
                            <div class="col-md-6">
                                <label class="form-label">مستوى الأولوية</label>
                                <input type="number" class="form-control" name="priority_level" value="<?php echo $role['priority_level']; ?>" min="0" max="100">
                            </div>
                            <?php else: ?>
                            <input type="hidden" name="priority_level" value="<?php echo $role['priority_level']; ?>">
                            <div class="col-md-6">
                                <label class="form-label">مستوى الأولوية</label>
                                <div class="form-control-plaintext small"><?php echo $role['priority_level']; ?><div class="help-text">لا يمكن تعديل أولوية الدور النظامي</div></div>
                            </div>
                            <?php endif; ?>
                            <div class="col-12">
                                <div class="form-check">
                                    <input type="checkbox" class="form-check-input" id="is_system" name="is_system" value="1" <?php echo $role['is_system']?'checked disabled':''; ?>>
                                    <label class="form-check-label" for="is_system"><i class="bi bi-shield-check text-warning me-1"></i>دور نظامي (لا يمكن حذفه)</label>
                                    <?php if ($role['is_system']): ?><div class="help-text">هذا دور نظامي ولا يمكن تغيير هذه الخاصية</div><?php endif; ?>
                                </div>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">وصف الدور (بالإنجليزية)</label>
                                <textarea class="form-control" name="description" rows="3"><?php echo htmlspecialchars($role['description'] ?? ''); ?></textarea>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">وصف الدور (بالعربية)</label>
                                <textarea class="form-control" name="description_ar" rows="3"><?php echo htmlspecialchars($role['description_ar'] ?? ''); ?></textarea>
                            </div>
                        </div>
                        <div class="d-flex gap-2 mt-4 pt-3 border-top">
                            <button type="submit" class="btn btn-primary-custom"><i class="bi bi-save"></i> حفظ التغييرات</button>
                            <a href="roles.php" class="btn btn-outline-custom"><i class="bi bi-x-lg"></i> إلغاء</a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>

    <?php endif; ?>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // Auto-generate role key from Arabic name
    var nameAr = document.getElementById('role_name_ar');
    var key = document.getElementById('role_key');
    if (nameAr && key) {
        nameAr.addEventListener('input', function() {
            if (key.value === '' || key.dataset.auto === '1' || !key.dataset.auto) {
                var val = this.value.replace(/[^\u0621-\u064A\u0660-\u0669a-zA-Z0-9\s]/g, '').trim();
                key.value = val.replace(/\s+/g, '_').toLowerCase();
                key.dataset.auto = '1';
            }
        });
        key.addEventListener('input', function() { this.dataset.auto = '0'; });
    }
});
</script>

<?php include '../../includes/footer.php'; ?>
