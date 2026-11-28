<?php
ob_start();

/**
 * اختبار اتصال الجهاز
 * المسار: modules/devices/test.php
 */

require_once '../../includes/header.php';
requirePermission('manage_settings');

/**
 * دالة فحص اتصال الجهاز باستخدام fsockopen
 */
function checkDeviceConnection($device_ip) {
    $port = 4370; // المنفذ الافتراضي لأجهزة ZKTeco
    $timeout = 5; // مهلة 5 ثوان
    $connection = @fsockopen($device_ip, $port, $errno, $errstr, $timeout);
    if ($connection) {
        fclose($connection);
        return ['success' => true, 'message' => "الجهاز متصل على IP: $device_ip"];
    } else {
        return ['success' => false, 'error' => "فشل الاتصال: $errstr (رمز $errno)"];
    }
}

$id = $_GET['id'] ?? 0;
if (!$id) {
    $_SESSION['error'] = "معرف الجهاز غير محدد";
    ob_clean();
    header('Location: index.php');
    exit;
}

$pdo = $pdo;
$stmt = $pdo->prepare("SELECT * FROM devices WHERE id = ?");
$stmt->execute([$id]);
$device = $stmt->fetch();

if (!$device) {
    $_SESSION['error'] = "الجهاز غير موجود";
    ob_clean();
    header('Location: index.php');
    exit;
}

// اختبار الاتصال
$result = checkDeviceConnection($device['device_ip']);

if ($result['success']) {
    // تحديث حالة الجهاز في قاعدة البيانات
    $update = $pdo->prepare("UPDATE devices SET is_online = 1, status = 'active' WHERE id = ?");
    $update->execute([$id]);
    $_SESSION['success'] = "✅ الجهاز متصل: " . $result['message'];
} else {
    // تحديث حالة عدم الاتصال
    $update = $pdo->prepare("UPDATE devices SET is_online = 0 WHERE id = ?");
    $update->execute([$id]);
    $_SESSION['error'] = "❌ فشل الاتصال: " . ($result['error'] ?? 'غير معروف');
}

ob_clean();
header('Location: index.php');
exit;
