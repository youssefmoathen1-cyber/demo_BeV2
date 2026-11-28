<?php
require_once '../../includes/header.php';
requirePermission('manage_settings');

$conn = $pdo;
$branches = $conn->query("SELECT id, branch_name_ar FROM branches WHERE is_active=1");

if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $device_code = $_POST['device_code'];
    $device_name = $_POST['device_name'];
    $device_name_en = $_POST['device_name_en'] ?? null;
    $device_ip = $_POST['device_ip'];
    $device_port = $_POST['device_port'] ?? 4370;
    $device_model = $_POST['device_model'] ?? null;
    $serial_number = $_POST['serial_number'] ?? null;
    $branch_id = $_POST['branch_id'];
    $branch_name = $_POST['branch_name'] ?? null; // يمكن جلبها من الفرع
    $location_ar = $_POST['location_ar'] ?? null;
    $location_en = $_POST['location_en'] ?? null;
    $description = $_POST['description'] ?? null;
    $status = $_POST['status'] ?? 'active';

    $sql = "INSERT INTO devices (device_code, device_name, device_name_en, device_ip, device_port, device_model, serial_number, branch_id, branch_name, location_ar, location_en, status, description) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ssssissssssss", $device_code, $device_name, $device_name_en, $device_ip, $device_port, $device_model, $serial_number, $branch_id, $branch_name, $location_ar, $location_en, $status, $description);
    if ($stmt->execute()) {
        $_SESSION['success'] = "تم إضافة الجهاز بنجاح";
        header("Location: index.php");
        exit;
    } else {
        $error = "حدث خطأ: " . $conn->error;
    }
}
?>

<div class="form-card role-card card-item">
    <div class="card-item-header">
        <h5 class="mb-0"><i class="fas fa-plus-circle text-primary ms-2"></i>إضافة جهاز جديد</h5>
    </div>
    <div class="card-item-body">
        <?php if (isset($error)) echo "<div class='alert alert-danger'>$error</div>"; ?>
        <form method="post">
            <div class="row">
                <div class="col-md-6 mb-3">
                    <label>كود الجهاز <span class="text-danger">*</span></label>
                    <input type="text" name="device_code" class="form-control" required>
                </div>
                <div class="col-md-6 mb-3">
                    <label>اسم الجهاز (عربي) <span class="text-danger">*</span></label>
                    <input type="text" name="device_name" class="form-control" required>
                </div>
                <div class="col-md-6 mb-3">
                    <label>اسم الجهاز (إنجليزي)</label>
                    <input type="text" name="device_name_en" class="form-control">
                </div>
                <div class="col-md-6 mb-3">
                    <label>عنوان IP <span class="text-danger">*</span></label>
                    <input type="text" name="device_ip" class="form-control" required>
                </div>
                <div class="col-md-6 mb-3">
                    <label>المنفذ</label>
                    <input type="number" name="device_port" class="form-control" value="4370">
                </div>
                <div class="col-md-6 mb-3">
                    <label>الموديل</label>
                    <input type="text" name="device_model" class="form-control">
                </div>
                <div class="col-md-6 mb-3">
                    <label>الرقم التسلسلي</label>
                    <input type="text" name="serial_number" class="form-control">
                </div>
                <div class="col-md-6 mb-3">
                    <label>الفرع <span class="text-danger">*</span></label>
                    <select name="branch_id" class="form-select" required>
                        <option value="">-- اختر --</option>
                        <?php while ($b = $branches->fetch_assoc()): ?>
                        <option value="<?php echo $b['id']; ?>"><?php echo $b['branch_name_ar']; ?></option>
                        <?php endwhile; ?>
                    </select>
                </div>
                <div class="col-md-6 mb-3">
                    <label>الموقع (عربي)</label>
                    <input type="text" name="location_ar" class="form-control">
                </div>
                <div class="col-md-6 mb-3">
                    <label>الموقع (إنجليزي)</label>
                    <input type="text" name="location_en" class="form-control">
                </div>
                <div class="col-md-12 mb-3">
                    <label>الوصف</label>
                    <textarea name="description" class="form-control" rows="3"></textarea>
                </div>
                <div class="col-md-6 mb-3">
                    <label>الحالة</label>
                    <select name="status" class="form-select">
                        <option value="active">نشط</option>
                        <option value="inactive">غير نشط</option>
                        <option value="maintenance">صيانة</option>
                    </select>
                </div>
            </div>
            <button type="submit" class="btn btn-primary">حفظ</button>
            <a href="index.php" class="btn btn-secondary">إلغاء</a>
        </form>
    </div>
</div>

<?php require_once '../../includes/footer.php'; ?>
