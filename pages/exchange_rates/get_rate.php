<?php
/**
 * جلب بيانات سعر الصرف للتعديل/العرض
 */

define('ACCESS_ALLOWED', true);

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

header('Content-Type: application/json');

$rate_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($rate_id <= 0) {
    echo json_encode(['success' => false, 'message' => 'معرف غير صحيح']);
    exit;
}

try {
    $stmt = $pdo->prepare("
        SELECT 
            er.*,
            u.full_name as created_by_name
        FROM exchange_rates er
        LEFT JOIN users u ON er.created_by = u.id
        WHERE er.id = ?
    ");
    $stmt->execute([$rate_id]);
    $rate = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$rate) {
        echo json_encode(['success' => false, 'message' => 'سعر الصرف غير موجود']);
        exit;
    }
    
    echo json_encode([
        'success' => true,
        'data' => [
            'id' => $rate['id'],
            'base_currency' => $rate['base_currency'],
            'target_currency' => $rate['target_currency'],
            'exchange_rate' => $rate['exchange_rate'],
            'effective_date' => $rate['effective_date'],
            'is_active' => $rate['is_active'],
            'created_at' => date('Y/m/d H:i:s', strtotime($rate['created_at'])),
            'created_by_name' => $rate['created_by_name'] ?? '-'
        ]
    ]);
    
} catch (PDOException $e) {
    error_log("Error fetching exchange rate: " . $e->getMessage());
    echo json_encode(['success' => false, 'message' => 'حدث خطأ في جلب البيانات']);
}
?>