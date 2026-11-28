<?php
require_once __DIR__ . '/../core/autoload.php';
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/Database.php';

$logFile = __DIR__ . '/alerts_log.txt';

function writeLog($file, $message)
{
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL;
    file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}

try {
    $db = Database::getInstance();

    $lowStockItems = $db->fetchAll(
        "SELECT i.ItemID, i.ItemName, i.ItemCode, i.CurrentQuantity, i.MinAlertQuantity,
                i.UnitName, i.CategoryID,
                c.CategoryName
         FROM InventoryItems i
         LEFT JOIN InventoryCategories c ON i.CategoryID = c.CategoryID
         WHERE i.CurrentQuantity <= i.MinAlertQuantity
         ORDER BY i.CurrentQuantity ASC"
    );

    if (empty($lowStockItems)) {
        writeLog($logFile, 'فحص المخزون: جميع الأصناف ضمن الحدود الآمنة');
        echo json_encode(['status' => 'success', 'message' => 'جميع الأصناف ضمن الحدود الآمنة', 'items' => []], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $alerts = [];
    foreach ($lowStockItems as $item) {
        $shortage = $item['MinAlertQuantity'] - $item['CurrentQuantity'];
        $alert = [
            'item_id'          => (int)$item['ItemID'],
            'item_name'        => $item['ItemName'],
            'item_code'        => $item['ItemCode'],
            'current_quantity' => (float)$item['CurrentQuantity'],
            'min_alert_level'  => (float)$item['MinAlertQuantity'],
            'shortage'         => (float)$shortage,
            'unit'             => $item['UnitName'],
            'category_name'    => $item['CategoryName'] ?? ''
        ];
        $alerts[] = $alert;
    }

    $logMessage = 'تنبيه مخزون منخفض - ' . count($lowStockItems) . ' أصناف بحاجة لإعادة الطلب';
    writeLog($logFile, $logMessage);

    foreach ($alerts as $alert) {
        $detail = "  - {$alert['item_name']} ({$alert['item_code']}): {$alert['current_quantity']} / {$alert['min_alert_level']} {$alert['unit']} (نقص: {$alert['shortage']})";
        writeLog($logFile, $detail);
    }

    echo json_encode([
        'status'      => 'success',
        'message'     => "تم العثور على " . count($lowStockItems) . " صنف منخفض المخزون",
        'total_alerts'=> count($lowStockItems),
        'items'       => $alerts
    ], JSON_UNESCAPED_UNICODE);

} catch (Exception $e) {
    writeLog($logFile, 'خطأ في فحص المخزون: ' . $e->getMessage());
    echo json_encode(['status' => 'error', 'message' => 'حدث خطأ: ' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
    error_log('stock_alerts error: ' . $e->getMessage());
}
