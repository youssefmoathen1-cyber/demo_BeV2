<?php
/**
 * تجهيز قائمة مستلمي حملة الرسائل الجماعية
 * 1) يبني قائمة المرضى (من لديهم زيارة أو موعد) بأرقام صالحة
 * 2) يفحص عبر WhatsApp Cloud API هل الرقم مسجّل على واتساب
 *
 * الاستخدام (CLI): php campaign_prepare.php
 * من المتصفح بعد الدخول: campaign_prepare.php
 * تعمل بدون مفاتيح: تُجمّع القائمة فقط وتترك الفحص لحين ضبط المفاتيح.
 */
if (php_sapi_name() !== 'cli') {
    if (session_status() === PHP_SESSION_NONE) session_start();
    if (empty($_SESSION['user_id'])) {
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => 'Unauthorized']);
        exit;
    }
}

require_once dirname(__DIR__, 2) . '/config/env.php';
$dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
$pdo = new PDO($dsn, DB_USER, DB_PASS, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
require_once dirname(__DIR__, 2) . '/includes/whatsapp_notifier.php';

$out = function ($arr) {
    if (php_sapi_name() !== 'cli') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($arr, JSON_UNESCAPED_UNICODE);
    } else {
        echo json_encode($arr, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
    }
};

try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS whatsapp_campaign_recipients (
        id INT AUTO_INCREMENT PRIMARY KEY,
        patient_id INT NULL,
        name VARCHAR(190) NOT NULL DEFAULT '',
        phone VARCHAR(20) NOT NULL,
        source_phone VARCHAR(40) NOT NULL DEFAULT '',
        wa_status ENUM('UNCHECKED','VALID','INVALID','PROCESSING','ERROR') DEFAULT 'UNCHECKED',
        wa_id VARCHAR(30) DEFAULT NULL,
        campaign_status ENUM('PENDING','SENT','FAILED','SKIPPED') DEFAULT 'PENDING',
        error TEXT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NULL,
        UNIQUE KEY uq_phone (phone)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");

    $rows = $pdo->query("
        SELECT DISTINCT p.id, p.first_name, p.father_name, p.last_name, p.phone, p.mobile
        FROM patients p
        WHERE p.status = 'ACTIVE' AND p.is_active = 1 AND p.deleted_at IS NULL
          AND (EXISTS (SELECT 1 FROM patient_visits v WHERE v.patient_id = p.id)
               OR EXISTS (SELECT 1 FROM appointments a WHERE a.patient_id = p.id AND a.status <> 'CANCELLED'))
          AND (p.phone IS NOT NULL AND p.phone <> '')
        ORDER BY p.id
    ")->fetchAll();

    $upsert = $pdo->prepare("
        INSERT INTO whatsapp_campaign_recipients (patient_id, name, phone, source_phone)
        VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE source_phone = VALUES(source_phone)
    ");

    $added = 0; $skippedBad = 0; $skippedDup = 0;
    $phones = [];
    foreach ($rows as $r) {
        $raw = trim((string)($r['phone'] ?: $r['mobile']));
        if ($raw === '') continue;
        $norm = waNormalizePhone($raw);
        if (!waValidPhone($norm)) { $skippedBad++; continue; }
        $name = trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''));
        $upsert->execute([(int)$r['id'], $name, $norm, $raw]);
        $affected = $upsert->rowCount();
        if ($affected === 1) $added++;
        elseif ($affected > 0) $skippedDup++;
        $phones[] = $norm;
    }
    $phones = array_values(array_unique($phones));

    $cfg = waGetSettings($pdo);
    $checked = 0; $valid = 0; $invalid = 0; $processing = 0; $error = 0;
    if (empty($cfg['token']) || empty($cfg['phone_number_id'])) {
        $msg = 'لم تُضبط مفاتيح واتساب (bot_whatsapp_token / bot_whatsapp_phone_id) — القائمة المجمّعة بحالة UNCHECKED. أدخل المفاتيح من صفحة: pages/ai_reminder/settings.php ثم أعد التنفيذ لفحص الأرقام.';
    } else {
        require_once dirname(__DIR__, 2) . '/includes/helpers.php';
        $verify = function_exists('mmc_ssl_verify') ? mmc_ssl_verify() : true;
        $apiUrl = 'https://graph.facebook.com/' . WA_API_VERSION . '/' . $cfg['phone_number_id'] . '/contacts';
        $update = $pdo->prepare("UPDATE whatsapp_campaign_recipients SET wa_status = ?, wa_id = ?, updated_at = NOW() WHERE phone = ?");
        foreach (array_chunk($phones, 25) as $chunk) {
            $payload = json_encode(['blocking' => 'no_wait', 'contacts' => array_map(fn($p) => ['phones' => ['+' . $p]], $chunk)]);
            $ch = curl_init($apiUrl);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_HTTPHEADER => ["Authorization: Bearer " . $cfg['token'], 'Content-Type: application/json'],
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 20,
                CURLOPT_SSL_VERIFYPEER => $verify,
                CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
            ]);
            $resp = curl_exec($ch);
            $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($http !== 200) { $error += count($chunk); continue; }
            $decoded = json_decode($resp, true);
            $list = $decoded['contacts'] ?? [];
            foreach ($list as $i => $item) {
                if (!isset($chunk[$i])) continue;
                $st = strtolower((string)($item['status'] ?? 'unknown'));
                $waId = (string)($item['wa_id'] ?? '');
                $map = ['valid' => 'VALID', 'invalid' => 'INVALID', 'processing' => 'PROCESSING'];
                $update->execute([$map[$st] ?? 'ERROR', $waId, $chunk[$i]]);
                $checked++;
                if ($st === 'valid') $valid++;
                elseif ($st === 'invalid') $invalid++;
                elseif ($st === 'processing') $processing++;
                else $error++;
            }
            usleep(250000);
        }
    }

    $totals = [
        'مرضى مرشحين' => count($rows),
        'أرقام فريدة صالحة (963..12) تمت إضافتها' => count($phones),
        'مضاف حديثاً' => $added,
        'موجود مسبقاً' => $skippedDup,
        'مستبعد (رقم غير صالح)' => $skippedBad,
        'فحص واتساب' => $checked,
        'مسجّل على واتساب' => $valid,
        'غير مسجّل' => $invalid,
        'قيد المعالجة' => $processing,
        'خطأ في الفحص' => $error,
    ];
    $out(['success' => true, 'message' => $msg ?? 'تم تجهيز القائمة وفحص الأرقام', 'summary' => $totals]);
} catch (Exception $e) {
    $out(['success' => false, 'message' => $e->getMessage()]);
}