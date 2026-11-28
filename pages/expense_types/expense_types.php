<?php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';

checkPermission('expense_categories', 'allow_view');

$action = $_POST['action'] ?? $_GET['action'] ?? 'list';
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        // التحقق من الصلاحية لكل إجراء
        if ($action === 'add' && !canAdd('expense_categories')) throw new Exception('ليس لديك صلاحية الإضافة');
        if ($action === 'edit' && !canEdit('expense_categories')) throw new Exception('ليس لديك صلاحية التعديل');
        if ($action === 'delete' && !canDelete('expense_categories')) throw new Exception('ليس لديك صلاحية الحذف');

        if ($action === 'add') {
            $category_code = strtoupper(trim($_POST['category_code'] ?? ''));
            $category_name = trim($_POST['category_name'] ?? '');
            $category_name_ar = trim($_POST['category_name_ar'] ?? '');

            if (empty($category_code) || empty($category_name_ar)) {
                throw new Exception('يرجى إدخال كود الفئة والاسم بالعربية');
            }

            $check = $pdo->prepare("SELECT id FROM expense_categories WHERE category_code = ?");
            $check->execute([$category_code]);
            if ($check->fetch()) {
                throw new Exception('كود الفئة موجود مسبقاً');
            }

            $stmt = $pdo->prepare("INSERT INTO expense_categories (category_code, category_name, category_name_ar) VALUES (?, ?, ?)");
            $stmt->execute([$category_code, $category_name, $category_name_ar]);
            $message = 'تم إضافة الفئة بنجاح';

        } elseif ($action === 'edit') {
            $id = (int)($_POST['id'] ?? 0);
            $category_code = strtoupper(trim($_POST['category_code'] ?? ''));
            $category_name = trim($_POST['category_name'] ?? '');
            $category_name_ar = trim($_POST['category_name_ar'] ?? '');
            $is_active = isset($_POST['is_active']) ? 1 : 0;

            if ($id <= 0 || empty($category_code) || empty($category_name_ar)) {
                throw new Exception('بيانات غير صالحة');
            }

            $check = $pdo->prepare("SELECT id FROM expense_categories WHERE category_code = ? AND id != ?");
            $check->execute([$category_code, $id]);
            if ($check->fetch()) {
                throw new Exception('كود الفئة موجود مسبقاً');
            }

            $stmt = $pdo->prepare("UPDATE expense_categories SET category_code = ?, category_name = ?, category_name_ar = ?, is_active = ? WHERE id = ?");
            $stmt->execute([$category_code, $category_name, $category_name_ar, $is_active, $id]);
            $message = 'تم تحديث الفئة بنجاح';

        } elseif ($action === 'delete') {
            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) throw new Exception('معرف غير صالح');

            $check = $pdo->prepare("SELECT COUNT(*) FROM operating_expenses WHERE expense_category_id = ?");
            $check->execute([$id]);
            if ($check->fetchColumn() > 0) {
                throw new Exception('لا يمكن حذف الفئة لأنها مستخدمة في مصاريف تشغيلية');
            }

            $stmt = $pdo->prepare("DELETE FROM expense_categories WHERE id = ?");
            $stmt->execute([$id]);
            $message = 'تم حذف الفئة بنجاح';
        }
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

$stmt = $pdo->query("SELECT * FROM expense_categories ORDER BY category_name_ar");
$types = $stmt->fetchAll();

$edit_type = null;
if ($action === 'edit' && isset($_GET['id'])) {
    $stmt = $pdo->prepare("SELECT * FROM expense_categories WHERE id = ?");
    $stmt->execute([(int)$_GET['id']]);
    $edit_type = $stmt->fetch();
}

include '../../includes/header.php';
?>
<div class="container-fluid py-3 px-3 px-md-4">
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h4 class="mb-1"><i class="fas fa-tags ms-2"></i> إدارة فئات المصروفات</h4>
                <p class="mb-0 small">إدارة أنواع المصروفات المستخدمة في نظام المصاريف التشغيلية</p>
            </div>
            <div class="d-flex gap-2">
                <a href="<?php echo BASE_URL; ?>/pages/operating_expenses/operating_expenses.php" class="btn btn-light">
                    <i class="fas fa-arrow-right ms-1"></i> عودة للمصاريف
                </a>
            </div>
        </div>
    </div>

    <?php if ($message): ?>
        <div class="alert alert-success alert-dismissible fade show mt-3"><?php echo safeHtml($message); ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert alert-danger alert-dismissible fade show mt-3"><?php echo safeHtml($error); ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
    <?php endif; ?>

    <div class="row mt-4">
        <div class="col-md-5">
            <div class="form-card role-card card-item fade-in-up">
                <div class="card-item-header">
                    <h6 class="mb-0">
                        <i class="fas fa-<?php echo $edit_type ? 'edit' : 'plus-circle'; ?> text-primary ms-1"></i>
                        <?php echo $edit_type ? 'تعديل فئة' : 'إضافة فئة جديدة'; ?>
                    </h6>
                </div>
                <div class="card-item-body">
                    <form method="post">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="<?php echo $edit_type ? 'edit' : 'add'; ?>">
                        <?php if ($edit_type): ?>
                            <input type="hidden" name="id" value="<?php echo $edit_type['id']; ?>">
                        <?php endif; ?>

                        <div class="mb-3">
                            <label class="form-label">كود الفئة <span class="text-danger">*</span></label>
                            <input type="text" name="category_code" class="form-control" required dir="ltr"
                                   value="<?php echo $edit_type ? safeHtml($edit_type['category_code']) : ''; ?>"
                                   placeholder="مثل: RENT, ELECTRICITY, SUPPLIES">
                            <small class="text-muted">رمز مختصر بالفئة بالإنجليزية (أحرف كبيرة)</small>
                        </div>

                        <div class="mb-3">
                            <label class="form-label">الاسم بالإنجليزية</label>
                            <input type="text" name="category_name" class="form-control" dir="ltr"
                                   value="<?php echo $edit_type ? safeHtml($edit_type['category_name']) : ''; ?>"
                                   placeholder="مثل: Rent, Electricity">
                        </div>

                        <div class="mb-3">
                            <label class="form-label">الاسم بالعربية <span class="text-danger">*</span></label>
                            <input type="text" name="category_name_ar" class="form-control" required
                                   value="<?php echo $edit_type ? safeHtml($edit_type['category_name_ar']) : ''; ?>"
                                   placeholder="مثل: إيجار، كهرباء">
                        </div>

                        <?php if ($edit_type): ?>
                            <div class="mb-3 form-check form-switch">
                                <input type="checkbox" name="is_active" class="form-check-input" id="is_active" value="1" <?php echo $edit_type['is_active'] ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="is_active">نشط</label>
                            </div>
                        <?php endif; ?>

                        <hr>
                        <div class="d-flex justify-content-end gap-2">
                            <button type="submit" class="btn btn-primary-custom">
                                <i class="fas fa-save ms-1"></i> <?php echo $edit_type ? 'تحديث' : 'إضافة'; ?>
                            </button>
                            <?php if ($edit_type): ?>
                                <a href="?" class="btn btn-outline-custom">
                                    <i class="fas fa-times ms-1"></i> إلغاء
                                </a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-md-7">
            <div class="form-card role-card card-item fade-in-up">
                <div class="card-item-header">
                    <h6 class="mb-0"><i class="fas fa-list text-primary ms-1"></i> قائمة فئات المصروفات
                        <span class="badge bg-primary ms-2"><?php echo count($types); ?></span></h6>
                </div>
                <div class="card-item-body">
                    <div class="table-responsive">
                        <table class="table table-hover mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th>#</th>
                                    <th>الكود</th>
                                    <th>الاسم بالعربية</th>
                                    <th>الاسم بالإنجليزية</th>
                                    <th>الحالة</th>
                                    <th>إجراءات</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($types)): ?>
                                    <tr><td colspan="6" class="text-center text-muted py-4">لا توجد فئات مصروفات مضافة</td></tr>
                                <?php else: ?>
                                    <?php foreach ($types as $i => $t): ?>
                                        <tr>
                                            <td><?php echo $i + 1; ?></td>
                                            <td><span class="badge bg-light text-dark border"><?php echo safeHtml($t['category_code']); ?></span></td>
                                            <td><?php echo safeHtml($t['category_name_ar']); ?></td>
                                            <td><?php echo safeHtml($t['category_name'] ?? '—'); ?></td>
                                            <td>
                                                <?php if ($t['is_active']): ?>
                                                    <span class="badge bg-success">نشط</span>
                                                <?php else: ?>
                                                    <span class="badge bg-secondary">غير نشط</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <div class="d-flex gap-1">
                                                    <a href="?action=edit&id=<?php echo $t['id']; ?>" class="btn btn-sm btn-outline-primary" title="تعديل">
                                                        <i class="fas fa-edit"></i>
                                                    </a>
                                                    <form method="post" style="display:inline" onsubmit="return confirm('هل أنت متأكد من حذف الفئة <?php echo safeHtml($t['category_name_ar']); ?>؟')">
                                                        <?php echo csrfField(); ?>
                                                        <input type="hidden" name="action" value="delete">
                                                        <input type="hidden" name="id" value="<?php echo $t['id']; ?>">
                                                        <button type="submit" class="btn btn-sm btn-outline-danger" title="حذف">
                                                            <i class="fas fa-trash"></i>
                                                        </button>
                                                    </form>
                                                </div>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<?php include '../../includes/footer.php'; ?>
