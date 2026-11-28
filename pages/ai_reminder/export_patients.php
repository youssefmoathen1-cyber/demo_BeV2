<?php
/**
 * تصدير أرقام المرضى الذين لديهم زيارات على شكل ملفات جهات اتصال:
 *  - patients_iphone.vcf  (استيراد مباشر في جهات اتصال iOS / أندرويد)
 *  - patients_android.csv (استيراد في جهات اتصال أندرويد / جوجل / إكسل)
 *
 * CLI: php export_patients.php
 * متصفح (بعد الدخول): export_patients.php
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
    $rows = $pdo->query("
        SELECT DISTINCT p.id, p.first_name, p.father_name, p.last_name, p.phone, p.mobile
        FROM patients p
        WHERE p.status = 'ACTIVE' AND p.is_active = 1 AND p.deleted_at IS NULL
          AND EXISTS (SELECT 1 FROM patient_visits v WHERE v.patient_id = p.id)
          AND (p.phone IS NOT NULL AND p.phone <> '' OR p.mobile IS NOT NULL AND p.mobile <> '')
        ORDER BY p.first_name, p.last_name
    ")->fetchAll();

    $contacts = [];
    $seen = [];
    $skipped = 0;
    foreach ($rows as $r) {
        $raw = trim((string)($r['phone'] ?: $r['mobile']));
        if ($raw === '') continue;
        $norm = waNormalizePhone($raw);
        if (!waValidPhone($norm)) { $skipped++; continue; }
        if (isset($seen[$norm])) { $skipped++; continue; }
        $seen[$norm] = true;
        $full = trim(($r['first_name'] ?? '') . ' ' . (($r['father_name'] ?? '') ?: '') . ' ' . ($r['last_name'] ?? ''));
        $contacts[] = [
            'name' => preg_replace('/\s+/u', ' ', $full),
            'first' => trim((string)($r['first_name'] ?? '')),
            'last' => trim((string)($r['last_name'] ?? '')),
            'phone' => $norm,
        ];
    }

    $exportDir = dirname(__DIR__, 2) . '/exports';
    if (!is_dir($exportDir)) mkdir($exportDir, 0755, true);

    $vcfPath = $exportDir . '/patients_iphone.vcf';
    $csvPath = $exportDir . '/patients_android.csv';
    $phoneTxt = $exportDir . '/patients_phones.txt';

    $vcf = '';
    foreach ($contacts as $c) {
        $vcf .= "BEGIN:VCARD\r\n";
        $vcf .= "VERSION:3.0\r\n";
        $vcf .= "FN:" . $c['name'] . "\r\n";
        $vcf .= "N:" . $c['last'] . ";" . $c['first'] . ";;;\r\n";
        $vcf .= "TEL;TYPE=CELL:+963" . substr($c['phone'], 3) . "\r\n";
        $vcf .= "END:VCARD\r\n";
    }
    file_put_contents($vcfPath, $vcf);

    $bom = "\xEF\xBB\xBF";
    $csv = $bom . "Name,Phone 1 - Type,Phone 1 - Value\r\n";
    foreach ($contacts as $c) {
        $csv .= $c['name'] . ",Mobile,+963" . substr($c['phone'], 3) . "\r\n";
    }
    file_put_contents($csvPath, $csv);

    $txt = '';
    foreach ($contacts as $c) {
        $txt .= "+963" . substr($c['phone'], 3) . "\n";
    }
    file_put_contents($phoneTxt, $txt);

    $out([
        'success' => true,
        'مستلم' => count($contacts),
        'مستبعد (تكرار/رقم غير صالح)' => $skipped,
        'ملف iOS (vcf)' => str_replace('\\', '/', $vcfPath),
        'ملف أندرويد (csv)' => str_replace('\\', '/', $csvPath),
        'أرقام فقط (txt)' => str_replace('\\', '/', $phoneTxt),
        'طريقة الاستيراد' => 'iOS: جهات الاتصال → استيراد vcf — أندرويد: جهات الاتصال → استيراد من ملف csv',
    ]);
} catch (Exception $e) {
    $out(['success' => false, 'message' => $e->getMessage()]);
}