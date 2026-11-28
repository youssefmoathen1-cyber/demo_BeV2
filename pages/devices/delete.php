<?php
/**
 * حذف جهاز البصمة
 * المسار: modules/devices/delete.php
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

// حذف الجهاز (سيتم حذف السجلات المرتبطة تلقائياً بسبب ON DELETE CASCADE في بعض الجداول)
try {
    $delete = $pdo->prepare("DELETE FROM devices WHERE id = ?");
    $delete->execute([$id]);

    // تسجيل النشاط
    $user_id = $_SESSION['user_id'];
    $action = 'delete_device';
    $description = "تم حذف الجهاز: " . $device['device_name'];
    $ip = $_SERVER['REMOTE_ADDR'];
    $ua = $_SERVER['HTTP_USER_AGENT'];

    $log = $pdo->prepare("INSERT INTO activity_logs (user_id, action, description, ip_address, user_agent) VALUES (?, ?, ?, ?, ?)");
    $log->execute([$user_id, $action, $description, $ip, $ua]);

    $_SESSION['success'] = "تم حذف الجهاز بنجاح";
} catch (PDOException $e) {
    $_SESSION['error'] = "خطأ في حذف الجهاز: " . $e->getMessage();
}

header('Location: index.php');
exit;
