<?php
/**
 * خدمات موعد مجانية بقيمة 0 في كل الأقسام عدا عيادة الأسنان.
 * قابل لإعادة التشغيل: يحدّث الخدمات الموجودة (بما فيها الخط الإملائي «دقيقه»)
 * ولا يكرّر الإضافة، وينشئ code بنفس نمط generateServiceCode().
 *
 * التشغيل: php migrations/2026_11_23_zero_price_appointment_services.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

if (!getenv('APP_ENV') && empty($_ENV['APP_ENV'])) {
    putenv('APP_ENV=production');
    $_ENV['APP_ENV'] = 'production';
}
define('APP_ROOT', dirname(__DIR__));
require_once APP_ROOT . '/config/env.php';

$pdo = new PDO(
    "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET,
    DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$services = [
    ['name' => '15 دقيقة ( موعد )', 'minutes' => 15, 'aliases' => ['15 دقيقة ( موعد )', '15 دقيقة (موعد)', 'موعد 15 دقيقة', 'موعد 15 دقيقه']],
    ['name' => '30 دقيقة ( موعد )', 'minutes' => 30, 'aliases' => ['30 دقيقة ( موعد )', '30 دقيقة (موعد)', 'موعد 30 دقيقة', 'موعد 30 دقيقه']],
    ['name' => '60 دقيقة ( موعد )', 'minutes' => 60, 'aliases' => ['60 دقيقة ( موعد )', '60 دقيقة (موعد)', 'موعد 60 دقيقة', 'موعد 60 دقيقه']],
];

$prefixes = [
    'DENTAL' => 'DENT', 'DERMATOLOGY' => 'DERM', 'NUTRITION' => 'NUTR',
    'LAB' => 'LAB', 'PHYSIOTHERAPY' => 'PHYS', 'COSMETIC' => 'COSM', 'ADMIN' => 'ADMN'
];

$nextCode = function ($deptType) use ($pdo, $prefixes) {
    $prefix = $prefixes[$deptType] ?? 'SVC';
    $year = date('y');
    $stmt = $pdo->prepare("SELECT service_code FROM services WHERE service_code LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute(["{$prefix}-{$year}-%"]);
    $last = $stmt->fetchColumn();
    $num = $last ? ((int)substr($last, strrpos($last, '-') + 1) + 1) : 1;
    return sprintf("%s-%s-%04d", $prefix, $year, $num);
};

// استبعاد عيادة الأسنان (واستطبابات الأسنان لأنها من النوع DENTAL أيضاً)
$depts = $pdo->query("
    SELECT id, department_name, department_type
    FROM departments
    WHERE is_active = 1
      AND (department_type IS NULL OR department_type <> 'DENTAL')
      AND department_name NOT LIKE '%الاسنان%'
    ORDER BY id
")->fetchAll(PDO::FETCH_ASSOC);

$inserted = 0;
$updated  = 0;

$insert = $pdo->prepare("
    INSERT INTO services (
        service_code, service_name, service_name_ar, description, description_ar,
        department_id, service_category, price, currency, is_active,
        procedure_duration, recovery_interval, requires_followup, followup_days,
        reminder_days, auto_schedule, followup_template,
        service_icon_code, service_icon_color, created_by, created_at, updated_at
    ) VALUES (?, ?, ?, ?, ?, ?, 'CONSULTATION', 0.00, 'USD', 1, ?, 0, 0, NULL, NULL, 1, NULL, 'far fa-clock', '#0d9488', 1, NOW(), NOW())
");

foreach ($depts as $dept) {
    foreach ($services as $svc) {
        $in = implode(',', array_fill(0, count($svc['aliases']), '?'));
        $sel = $pdo->prepare("SELECT COUNT(*) FROM services WHERE department_id = ? AND service_name_ar IN ({$in})");
        $sel->execute(array_merge([$dept['id']], $svc['aliases']));
        $found = (int)$sel->fetchColumn();

        if ($found > 0) {
            $upd = $pdo->prepare("UPDATE services SET service_name = ?, service_name_ar = ?, price = 0.00,
                                  procedure_duration = ?, is_active = 1
                                  WHERE department_id = ? AND service_name_ar IN ({$in})");
            $upd->execute(array_merge([$svc['name'], $svc['name'], $svc['minutes'], $dept['id']], $svc['aliases']));
            $updated += $found;
            continue;
        }

        $insert->execute([
            $nextCode($dept['department_type']),
            $svc['name'],
            $svc['name'],
            'خدمة موعد بقيمة 0',
            'خدمة موعد بقيمة 0',
            $dept['id'],
            $svc['minutes'],
        ]);
        $inserted++;
    }
}

echo 'DEPARTMENTS=' . count($depts) . PHP_EOL;
echo 'INSERTED=' . $inserted . PHP_EOL;
echo 'UPDATED=' . $updated . PHP_EOL;
echo 'TOTAL_EXPECTED=' . (count($depts) * count($services)) . PHP_EOL;
