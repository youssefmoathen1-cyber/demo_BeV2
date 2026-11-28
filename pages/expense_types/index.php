<?php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';

checkPermission('expense_types', 'allow_view');

$action = $_POST['action'] ?? $_GET['action'] ?? 'list';
$message = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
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
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
        <div>
            <h5 class="mb-1"><i class="bi bi-tags text-primary me-2"></i> إدارة فئات المصروفات</h5>
            <small class="text-muted">إدارة أنواع المصروفات المستخدمة في نظام المصاريف التشغيلية</small>
        </div>
        <a href="<?php echo BASE_URL; ?>/pages/operating_expenses/operating_expenses.php" class="btn btn-outline-secondary" style="border-radius:12px;">
            <i class="bi bi-arrow-right"></i> عودة للمصاريف
        </a>
    </div>

    <?php if ($message): ?>
        <div class="alert alert-success alert-dismissible fade show"><?php echo safeHtml($message); ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
    <?php endif; ?>
    <?php if ($error): ?>
        <div class="alert alert-danger alert-dismissible fade show"><?php echo safeHtml($error); ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
    <?php endif; ?>

    <div class="row">
        <div class="col-md-5">
            <div class="summary-card mb-4">
                <h6 class="mb-3 border-bottom pb-2"><?php echo $edit_type ? 'تعديل فئة' : 'إضافة فئة جديدة'; ?></h6>
                <form method="post">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="action" value="<?php echo $edit_type ? 'edit' : 'add'; ?>">
                    <?php if ($edit_type): ?>
                        <input type="hidden" name="id" value="<?php echo $edit_type['id']; ?>">
                    <?php endif; ?>

                    <div class="mb-3">
                        <label class="filter-label mb-1">كود الفئة <span class="text-danger">*</span></label>
                        <input type="text" name="category_code" class="filter-input" required dir="ltr"
                               value="<?php echo $edit_type ? safeHtml($edit_type['category_code']) : ''; ?>"
                               placeholder="مثل: RENT, ELECTRICITY, SUPPLIES">
                        <small class="text-muted">رمز مختصر بالفئة بالإنجليزية (أحرف كبيرة)</small>
                    </div>

                    <div class="mb-3">
                        <label class="filter-label mb-1">الاسم بالإنجليزية</label>
                        <input type="text" name="category_name" class="filter-input" dir="ltr"
                               value="<?php echo $edit_type ? safeHtml($edit_type['category_name']) : ''; ?>"
                               placeholder="مثل: Rent, Electricity">
                    </div>

                    <div class="mb-3">
                        <label class="filter-label mb-1">الاسم بالعربية <span class="text-danger">*</span></label>
                        <input type="text" name="category_name_ar" class="filter-input" required
                               value="<?php echo $edit_type ? safeHtml($edit_type['category_name_ar']) : ''; ?>"
                               placeholder="مثل: إيجار، كهرباء">
                    </div>

                    <?php if ($edit_type): ?>
                        <div class="mb-3 form-check">
                            <input type="checkbox" name="is_active" class="form-check-input" id="is_active" <?php echo $edit_type['is_active'] ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="is_active">نشط</label>
                        </div>
                    <?php endif; ?>

                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary-custom">
                            <i class="bi bi-save"></i> <?php echo $edit_type ? 'تحديث' : 'إضافة'; ?>
                        </button>
                        <?php if ($edit_type): ?>
                            <a href="?" class="btn btn-outline-secondary" style="border-radius:12px;">إلغاء</a>
                        <?php endif; ?>
                    </div>
                </form>
            </div>
        </div>

        <div class="col-md-7">
            <div class="summary-card">
                <h6 class="mb-3 border-bottom pb-2">قائمة فئات المصروفات</h6>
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
                                <tr><td colspan="6" class="text-center text-muted py-3">لا توجد فئات مصروفات مضافة</td></tr>
                            <?php else: ?>
                                <?php foreach ($types as $t): ?>
                                    <tr>
                                        <td><?php echo $t['id']; ?></td>
                                        <td><code><?php echo safeHtml($t['category_code']); ?></code></td>
                                        <td><?php echo safeHtml($t['category_name_ar']); ?></td>
                                        <td><?php echo safeHtml($t['category_name'] ?? ''); ?></td>
                                        <td>
                                            <?php if ($t['is_active']): ?>
                                                <span class="badge bg-success">نشط</span>
                                            <?php else: ?>
                                                <span class="badge bg-secondary">غير نشط</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <a href="?action=edit&id=<?php echo $t['id']; ?>" class="btn btn-sm btn-outline-primary" title="تعديل">
                                                <i class="bi bi-pencil"></i>
                                            </a>
                                            <form method="post" style="display:inline" onsubmit="return confirm('هل أنت متأكد من حذف الفئة <?php echo safeHtml($t['category_name_ar']); ?>؟')">
                                                <?php echo csrfField(); ?>
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="id" value="<?php echo $t['id']; ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger" title="حذف">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
                <div class="mt-2 text-muted small">
                    <i class="bi bi-info-circle"></i> إجمالي <?php echo count($types); ?> فئة
                </div>
            </div>
        </div>
    </div>
</div>
<?php include '../../includes/footer.php'; ?>
