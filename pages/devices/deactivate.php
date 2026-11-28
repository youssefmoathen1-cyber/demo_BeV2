<?php
/**
 * تعطيل الجهاز (تغيير الحالة إلى غير نشط)
 * المسار: modules/devices/deactivate.php
 */

require_once '../../includes/header.php';
requirePermission('manage_settings');

$id = $_GET['id'] ?? 0;
if (!$id) {
    $_SESSION['error'] = "معرف الجهاز غير محدد";
    header('Location: index.php');
    exit;
}

$pdo = $pdo;

// التحقق من وجود الجهاز
$stmt = $pdo->prepare("SELECT device_name FROM devices WHERE id = ?");
$stmt->execute([$id]);
$device = $stmt->fetch();

if (!$device) {
    $_SESSION['error'] = "الجهاز غير موجود";
    header('Location: index.php');
    exit;
}

// تحديث الحالة إلى inactive
$update = $pdo->prepare("UPDATE devices SET status = 'inactive', updated_at = NOW() WHERE id = ?");
$update->execute([$id]);

// تسجيل النشاط
$user_id = $_SESSION['user_id'];
$action = 'deactivate_device';
$description = "تم تعطيل الجهاز: " . $device['device_name'];
$ip = $_SERVER['REMOTE_ADDR'];
$ua = $_SERVER['HTTP_USER_AGENT'];

$log = $pdo->prepare("INSERT INTO activity_logs (user_id, action, description, ip_address, user_agent) VALUES (?, ?, ?, ?, ?)");
$log->execute([$user_id, $action, $description, $ip, $ua]);

$_SESSION['success'] = "تم تعطيل الجهاز بنجاح";
header('Location: index.php');
exit;
