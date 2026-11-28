<?php
/**
 * ملف جلب آخر تحديث لأسعار الصرف
 */

define('ACCESS_ALLOWED', true);

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

header('Content-Type: application/json');

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    echo json_encode(['success' => false, 'message' => 'غير مصرح بالوصول']);
    exit;
}

try {
    // جلب تاريخ آخر تحديث
    $stmt = $pdo->prepare("
        SELECT MAX(updated_at) as last_update
        FROM exchange_rates 
        WHERE deleted_at IS NULL
    ");
    $stmt->execute();
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    
    $last_update = $result['last_update'];
    $formatted_date = '';
    $time_ago = '';
    
    if ($last_update && $last_update != '0000-00-00 00:00:00') {
        $timestamp = strtotime($last_update);
        $formatted_date = date('Y/m/d H:i:s', $timestamp);
        
        $diff = time() - $timestamp;
        if ($diff < 60) {
            $time_ago = 'منذ لحظات';
        } elseif ($diff < 3600) {
            $minutes = floor($diff / 60);
            $time_ago = "منذ {$minutes} دقيقة";
        } elseif ($diff < 86400) {
            $hours = floor($diff / 3600);
            $time_ago = "منذ {$hours} ساعة";
        } else {
            $days = floor($diff / 86400);
            $time_ago = "منذ {$days} يوم";
        }
    } else {
        // جلب تاريخ أول سجل
        $stmt = $pdo->prepare("SELECT MIN(created_at) as first_record FROM exchange_rates WHERE deleted_at IS NULL");
        $stmt->execute();
        $first = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($first['first_record']) {
            $timestamp = strtotime($first['first_record']);
            $formatted_date = date('Y/m/d H:i:s', $timestamp);
            $time_ago = 'منذ البداية';
        } else {
            $formatted_date = date('Y/m/d H:i:s');
            $time_ago = 'اليوم';
        }
    }
    
    echo json_encode([
        'success' => true,
        'last_update' => $formatted_date,
        'time_ago' => $time_ago
    ]);
    
} catch (PDOException $e) {
    error_log("Error fetching last update: " . $e->getMessage());
    echo json_encode([
        'success' => false,
        'message' => 'حدث خطأ في جلب آخر تحديث',
        'last_update' => date('Y/m/d H:i:s')
    ]);
}
?>