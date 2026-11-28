<?php
ob_start();

/**
 * تعديل بيانات جهاز البصمة
 * المسار: modules/devices/edit.php
 */

require_once '../../includes/header.php';
requirePermission('manage_settings');

$pdo = $pdo;

// التحقق من وجود معرف الجهاز
$id = $_GET['id'] ?? 0;
if (!$id) {
    $_SESSION['error'] = "معرف الجهاز غير محدد";
    ob_clean();
    header('Location: index.php');
    exit;
}

// جلب بيانات الجهاز الحالية
$stmt = $pdo->prepare("SELECT * FROM devices WHERE id = ?");
$stmt->execute([$id]);
$device = $stmt->fetch();

if (!$device) {
    $_SESSION['error'] = "الجهاز غير موجود";
    ob_clean();
    header('Location: index.php');
    exit;
}

// جلب قائمة الفروع النشطة
$branches = $pdo->query("SELECT id, branch_name_ar FROM branches WHERE is_active = 1 ORDER BY branch_name_ar")->fetchAll();

// معالجة تحديث البيانات
$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // استلام البيانات
    $device_code        = trim($_POST['device_code'] ?? '');
    $device_name        = trim($_POST['device_name'] ?? '');
    $device_name_en     = trim($_POST['device_name_en'] ?? '');
    $device_ip          = trim($_POST['device_ip'] ?? '');
    $device_port        = (int) ($_POST['device_port'] ?? 4370);
    $device_model       = trim($_POST['device_model'] ?? '');
    $serial_number      = trim($_POST['serial_number'] ?? '');
    $branch_id          = (int) ($_POST['branch_id'] ?? 0);
    $location_ar        = trim($_POST['location_ar'] ?? '');
    $location_en        = trim($_POST['location_en'] ?? '');
    $description        = trim($_POST['description'] ?? '');
    $status             = $_POST['status'] ?? 'active';

    // التحقق من الحقول المطلوبة
    if (empty($device_code)) $errors[] = 'كود الجهاز مطلوب';
    if (empty($device_name)) $errors[] = 'اسم الجهاز بالعربية مطلوب';
    if (empty($device_ip)) $errors[] = 'عنوان IP مطلوب';
    if (empty($branch_id)) $errors[] = 'الفرع مطلوب';

    // التحقق من عدم تكرار كود الجهاز (باستثناء نفس الجهاز)
    if (!empty($device_code)) {
        $check = $pdo->prepare("SELECT id FROM devices WHERE device_code = ? AND id != ?");
        $check->execute([$device_code, $id]);
        if ($check->fetch()) $errors[] = 'كود الجهاز مستخدم بالفعل';
    }

    // التحقق من صحة IP (اختياري)
    if (!empty($device_ip) && !filter_var($device_ip, FILTER_VALIDATE_IP)) {
        $errors[] = 'عنوان IP غير صالح';
    }

    // إذا لم يكن هناك أخطاء، نقوم بالتحديث
    if (empty($errors)) {
        try {
            $sql = "UPDATE devices SET
                device_code = :device_code,
                device_name = :device_name,
                device_name_en = :device_name_en,
                device_ip = :device_ip,
                device_port = :device_port,
                device_model = :device_model,
                serial_number = :serial_number,
                branch_id = :branch_id,
                location_ar = :location_ar,
                location_en = :location_en,
                description = :description,
                status = :status,
                updated_at = NOW()
                WHERE id = :id";

            $stmt = $pdo->prepare($sql);
            $stmt->execute([
                ':device_code'      => $device_code,
                ':device_name'      => $device_name,
                ':device_name_en'   => $device_name_en ?: null,
                ':device_ip'        => $device_ip,
                ':device_port'      => $device_port,
                ':device_model'     => $device_model ?: null,
                ':serial_number'    => $serial_number ?: null,
                ':branch_id'        => $branch_id,
                ':location_ar'      => $location_ar ?: null,
                ':location_en'      => $location_en ?: null,
                ':description'      => $description ?: null,
                ':status'           => $status,
                ':id'               => $id
            ]);

            // تسجيل النشاط
            $user_id = $_SESSION['user_id'];
            $action = 'edit_device';
            $description_log = "تم تعديل بيانات الجهاز: $device_name";
            $ip = $_SERVER['REMOTE_ADDR'];
            $ua = $_SERVER['HTTP_USER_AGENT'];

            $log = $pdo->prepare("INSERT INTO activity_logs (user_id, action, description, ip_address, user_agent) VALUES (?, ?, ?, ?, ?)");
            $log->execute([$user_id, $action, $description_log, $ip, $ua]);

            $_SESSION['success'] = "تم تعديل بيانات الجهاز بنجاح";
            ob_clean();
            header('Location: index.php');
            exit;

        } catch (PDOException $e) {
            $errors[] = 'خطأ في قاعدة البيانات: ' . $e->getMessage();
        }
    }
}
?>

<style>
    .container-fluid { padding: 20px; }
    .required:after { content: " *"; color: var(--danger); }
</style>

    <div class="container-fluid px-4">
        <h1 class="mt-4 mb-4 text-primary"><i class="fas fa-edit"></i> تعديل جهاز بصمة: <?= htmlspecialchars($device['device_name'] ?? '') ?></h1>

        <?php if (!empty($errors)): ?>
            <div class="alert alert-danger">
                <ul class="mb-0">
                    <?php foreach ($errors as $err): ?>
                        <li><?= htmlspecialchars($err) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>

        <div class="form-card role-card card-item mb-4">
            <div class="card-item-header">
                <h5 class="mb-0"><i class="fas fa-fingerprint ms-2"></i>بيانات الجهاز</h5>
            </div>
            <div class="card-item-body">
                <form method="post">
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="device_code" class="form-label required">كود الجهاز</label>
                            <input type="text" class="form-control" id="device_code" name="device_code"
                                   value="<?= htmlspecialchars($_POST['device_code'] ?? $device['device_code']) ?>" required>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="device_name" class="form-label required">اسم الجهاز (عربي)</label>
                            <input type="text" class="form-control" id="device_name" name="device_name"
                                   value="<?= htmlspecialchars($_POST['device_name'] ?? $device['device_name']) ?>" required>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="device_name_en" class="form-label">اسم الجهاز (إنجليزي)</label>
                            <input type="text" class="form-control" id="device_name_en" name="device_name_en"
                                   value="<?= htmlspecialchars($_POST['device_name_en'] ?? $device['device_name_en']) ?>">
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="device_ip" class="form-label required">عنوان IP</label>
                            <input type="text" class="form-control" id="device_ip" name="device_ip"
                                   value="<?= htmlspecialchars($_POST['device_ip'] ?? $device['device_ip']) ?>" required>
                        </div>
                        <div class="col-md-4 mb-3">
                            <label for="device_port" class="form-label">المنفذ</label>
                            <input type="number" class="form-control" id="device_port" name="device_port"
                                   value="<?= htmlspecialchars($_POST['device_port'] ?? $device['device_port']) ?>">
                        </div>
                        <div class="col-md-4 mb-3">
                            <label for="device_model" class="form-label">الموديل</label>
                            <input type="text" class="form-control" id="device_model" name="device_model"
                                   value="<?= htmlspecialchars($_POST['device_model'] ?? $device['device_model']) ?>">
                        </div>
                        <div class="col-md-4 mb-3">
                            <label for="serial_number" class="form-label">الرقم التسلسلي</label>
                            <input type="text" class="form-control" id="serial_number" name="serial_number"
                                   value="<?= htmlspecialchars($_POST['serial_number'] ?? $device['serial_number']) ?>">
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="branch_id" class="form-label required">الفرع</label>
                            <select class="form-select" id="branch_id" name="branch_id" required>
                                <option value="">-- اختر الفرع --</option>
                                <?php foreach ($branches as $b): ?>
                                    <option value="<?= $b['id'] ?>" <?= (($_POST['branch_id'] ?? $device['branch_id']) == $b['id']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($b['branch_name_ar']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="location_ar" class="form-label">الموقع (عربي)</label>
                            <input type="text" class="form-control" id="location_ar" name="location_ar"
                                   value="<?= htmlspecialchars($_POST['location_ar'] ?? $device['location_ar']) ?>">
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="location_en" class="form-label">الموقع (إنجليزي)</label>
                            <input type="text" class="form-control" id="location_en" name="location_en"
                                   value="<?= htmlspecialchars($_POST['location_en'] ?? $device['location_en']) ?>">
                        </div>
                        <div class="col-md-6 mb-3">
                            <label for="status" class="form-label">الحالة</label>
                            <select class="form-select" id="status" name="status">
                                <option value="active" <?= (($_POST['status'] ?? $device['status']) == 'active') ? 'selected' : '' ?>>نشط</option>
                                <option value="inactive" <?= (($_POST['status'] ?? $device['status']) == 'inactive') ? 'selected' : '' ?>>غير نشط</option>
                                <option value="maintenance" <?= (($_POST['status'] ?? $device['status']) == 'maintenance') ? 'selected' : '' ?>>صيانة</option>
                                <option value="offline" <?= (($_POST['status'] ?? $device['status']) == 'offline') ? 'selected' : '' ?>>غير متصل</option>
                            </select>
                        </div>
                        <div class="col-12 mb-3">
                            <label for="description" class="form-label">الوصف</label>
                            <textarea class="form-control" id="description" name="description" rows="3"><?= htmlspecialchars($_POST['description'] ?? $device['description']) ?></textarea>
                        </div>
                    </div>
                    <hr class="my-4">
                    <div class="text-center">
                        <button type="submit" class="btn btn-primary btn-lg px-5">
                            <i class="fas fa-save"></i> حفظ التغييرات
                        </button>
                        <a href="index.php" class="btn btn-secondary btn-lg px-5">
                            <i class="fas fa-times"></i> إلغاء
                        </a>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <?php require_once '../../includes/footer.php'; ?>
</body>
</html>
<?php
ob_end_flush();
?>
