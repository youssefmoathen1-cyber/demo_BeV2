<?php
/**
 * تحديث أسعار الصرف من API خارجي
 */

define('ACCESS_ALLOWED', true);

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

header('Content-Type: application/json');

// التحقق من طريقة الطلب
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    echo json_encode(['success' => false, 'message' => 'طريقة الطلب غير مسموح بها']);
    exit;
}

// التحقق من CSRF
if (!isset($_POST['csrf_token']) || $_POST['csrf_token'] !== $_SESSION['csrf_token']) {
    echo json_encode(['success' => false, 'message' => 'طلب غير صالح. يرجى تحديث الصفحة']);
    exit;
}

// التحقق من الصلاحية
if (!canEdit('exchange_rates')) {
    echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية التعديل']);
    exit;
}

// دالة لجلب الأسعار من API
function fetchExchangeRatesFromAPI($base_currency = 'USD') {
    $api_url = "https://api.exchangerate-api.com/v4/latest/{$base_currency}";
    
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $api_url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    
    $response = curl_exec($ch);
    $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    
    if ($http_code == 200 && $response) {
        return json_decode($response, true);
    }
    
    return null;
}

try {
    // جلب العملات النشطة
    $stmt = $pdo->query("
        SELECT currency_code 
        FROM currencies 
        WHERE is_active = 1 AND currency_code != 'USD'
    ");
    $currencies = $stmt->fetchAll(PDO::FETCH_COLUMN);
    
    // جلب الأسعار من API
    $api_data = fetchExchangeRatesFromAPI('USD');
    
    if (!$api_data || !isset($api_data['rates'])) {
        // استخدام أسعار افتراضية إذا فشل API
        $default_rates = [
            'EUR' => 0.92,
            'GBP' => 0.79,
            'TRY' => 44.5,
            'SYP' => 125,
            'SAR' => 3.75
        ];
        $rates = $default_rates;
        $source = 'default';
    } else {
        $rates = $api_data['rates'];
        $source = 'api';
    }
    
    $updated_count = 0;
    $today = date('Y-m-d');
    
    foreach ($currencies as $currency) {
        if (isset($rates[$currency]) && $rates[$currency] > 0) {
            $stmt = $pdo->prepare("
                INSERT INTO exchange_rates (
                    base_currency, target_currency, exchange_rate, 
                    effective_date, is_active, created_by, created_at
                ) VALUES ('USD', ?, ?, ?, 1, ?, NOW())
            ");
            $stmt->execute([$currency, $rates[$currency], $today, $_SESSION['user_id']]);
            $updated_count++;
        }
    }
    
    echo json_encode([
        'success' => true,
        'message' => "تم تحديث {$updated_count} سعر صرف بنجاح",
        'data' => [
            'updated_count' => $updated_count,
            'source' => $source
        ]
    ]);
    
} catch (PDOException $e) {
    error_log("Error updating exchange rates: " . $e->getMessage());
    echo json_encode([
        'success' => false,
        'message' => 'حدث خطأ في تحديث أسعار الصرف: '
    ]);
}
?>
