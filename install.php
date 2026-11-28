<?php
/**
 * install.php — سكربت تطبيق تعديلات قاعدة البيانات
 * يُطبّق الترحيلات (migrations) المعلّقة فقط، وبشكل آمن قابل لإعادة التنفيذ.
 * آمن: لا يُجري أي تعديل في طلب GET؛ يتطلب POST مع تأكيد.
 */

if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once __DIR__ . '/config/config.php';

// حماية السكربت: يتطلب رمزًا (INSTALL_TOKEN) — افتراضياً مرفوض إذا لم يُضبط
if (!defined('INSTALL_TOKEN')) {
    define('INSTALL_TOKEN', getenv('INSTALL_TOKEN') ?: '');
}
if (INSTALL_TOKEN === '' || ($_GET['token'] ?? '') !== INSTALL_TOKEN) {
    http_response_code(403);
    die('غير مصرّح. أضف ?token=INSTALL_TOKEN إلى الرابط.');
}

$pageTitle = 'تثبيت/ترقية قاعدة البيانات — MMC ClinicFlow';
$dbName = DB_NAME;

/**
 * تعريف الترحيلات. كل ترحيل:
 *  - title: وصف عربي
 *  - isApplied($pdo): هل طُبّق أصلًا؟
 *  - up($pdo): جملة التطبيق
 */
$migrations = [];

// الترحيل 1: جدول prosthetic_orders (بديل عن VIEW غير المدعوم على بعض الاستضافات)
$migrations['prosthetic_orders_table'] = [
    'title' => 'جدول prosthetic_orders (بديل عن VIEW)',
    'isApplied' => function ($pdo) {
        $row = $pdo->query("
            SELECT TABLE_TYPE
            FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'prosthetic_orders'
        ")->fetch();
        return $row && $row['TABLE_TYPE'] === 'BASE TABLE';
    },
    'up' => function ($pdo) {
        // إسقاط الـ VIEW القديم إن وُجد (لا يدعمه الاستضافة البعيدة) قبل إنشاء الجدول
        $pdo->exec("DROP VIEW IF EXISTS `prosthetic_orders`");
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS `prosthetic_orders` (
    `id` int(11) NOT NULL,
    `order_number` varchar(100) NOT NULL,
    `request_number` varchar(100) NOT NULL,
    `request_type` enum('LAB_TEST','PROSTHETIC') NOT NULL,
    `patient_id` int(11) NOT NULL,
    `visit_id` int(11) DEFAULT NULL,
    `request_source` enum('VISIT_PROCEDURE','PRESCRIPTION','DIRECT') DEFAULT 'VISIT_PROCEDURE',
    `prescription_id` int(11) DEFAULT NULL,
    `doctor_id` int(11) NOT NULL,
    `lab_id` int(11) NOT NULL,
    `service_type_id` int(11) NOT NULL,
    `request_date` timestamp NOT NULL DEFAULT current_timestamp(),
    `order_date` timestamp NULL DEFAULT NULL,
    `required_date` date DEFAULT NULL,
    `work_description` text NOT NULL,
    `work_description_ar` text DEFAULT NULL,
    `tooth_numbers` varchar(255) DEFAULT NULL,
    `instructions` text DEFAULT NULL,
    `shade` varchar(50) DEFAULT NULL,
    `material` varchar(100) DEFAULT NULL,
    `specifications` longtext DEFAULT NULL,
    `status` enum('REQUESTED','SENT_TO_LAB','IN_PROGRESS','READY','DELIVERED','RETURNED','APPROVED','REJECTED','CANCELLED') DEFAULT 'REQUESTED',
    `priority` enum('LOW','NORMAL','HIGH','URGENT') DEFAULT 'NORMAL',
    `cost_estimate` decimal(12,4) DEFAULT 0.0000,
    `final_cost` decimal(12,4) DEFAULT 0.0000,
    `selling_price` decimal(12,4) DEFAULT 0.0000,
    `profit_margin` decimal(5,2) DEFAULT 0.00,
    `currency` varchar(10) DEFAULT 'USD',
    `sent_date` datetime DEFAULT NULL,
    `received_date` datetime DEFAULT NULL,
    `lab_received_date` date DEFAULT NULL,
    `lab_completed_date` date DEFAULT NULL,
    `expected_delivery_date` date DEFAULT NULL,
    `actual_delivery_date` date DEFAULT NULL,
    `billed_at` datetime DEFAULT NULL,
    `paid_at` datetime DEFAULT NULL,
    `doctor_notes` text DEFAULT NULL,
    `lab_notes` text DEFAULT NULL,
    `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
    `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
    `created_by` int(11) DEFAULT NULL,
    `received_by` int(11) DEFAULT NULL,
    `is_billed_to_patient` int(11) NOT NULL DEFAULT 0,
    `is_paid_to_lab` int(11) DEFAULT 0,
    `deleted_at` timestamp NULL DEFAULT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
SQL
        );
    },
];

// تنفيذ الترحيلات عند الطلب POST مع تأكيد
$runResults = [];
$didRun = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['confirm'] ?? '') === '1') {
    $didRun = true;
    foreach ($migrations as $key => $m) {
        try {
            if ($m['isApplied']($pdo)) {
                $runResults[$key] = ['status' => 'skipped', 'msg' => 'مُطبّق مسبقًا'];
                continue;
            }
            $m['up']($pdo);
            $applied = $m['isApplied']($pdo);
            $runResults[$key] = $applied
                ? ['status' => 'applied', 'msg' => 'تم التطبيق بنجاح']
                : ['status' => 'error', 'msg' => 'نُفّذ لكن التحقق فشل'];
        } catch (Throwable $e) {
            $runResults[$key] = ['status' => 'error', 'msg' => $e->getMessage()];
        }
    }
}

// حالة الترحيلات الحالية (لعرضها دائمًا)
$statuses = [];
foreach ($migrations as $key => $m) {
    try {
        $statuses[$key] = $m['isApplied']($pdo);
    } catch (Throwable $e) {
        $statuses[$key] = null;
    }
}
$allApplied = !in_array(false, $statuses, true) && !in_array(null, $statuses, true);
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo htmlspecialchars($pageTitle); ?></title>
    <style>
        body { font-family: 'Segoe UI', Tahoma, sans-serif; background:#f4f6f9; color:#222; margin:0; padding:2rem; }
        .box { max-width:760px; margin:0 auto; background:#fff; border-radius:12px; padding:1.5rem 1.75rem; box-shadow:0 4px 20px rgba(0,0,0,.08); }
        h1 { font-size:1.25rem; margin-top:0; }
        .meta { color:#666; font-size:.9rem; margin-bottom:1rem; }
        .item { display:flex; justify-content:space-between; align-items:center; padding:.6rem .8rem; border:1px solid #eee; border-radius:8px; margin-bottom:.5rem; }
        .item .t { font-weight:600; }
        .badge { padding:.2rem .6rem; border-radius:999px; font-size:.8rem; }
        .ok { background:#e6f7ec; color:#1a7f37; }
        .pending { background:#fff4e5; color:#b54708; }
        .err { background:#fde7e7; color:#b42318; }
        .btn { display:inline-block; background:#1565c0; color:#fff; border:none; padding:.6rem 1.2rem; border-radius:8px; cursor:pointer; font-size:.95rem; }
        .btn:hover { background:#0d47a1; }
        .done { background:#e6f7ec; color:#1a7f37; padding:.8rem; border-radius:8px; margin-bottom:1rem; }
        code { background:#f1f1f1; padding:.1rem .35rem; border-radius:4px; }
    </style>
</head>
<body>
<div class="box">
    <h1><?php echo htmlspecialchars($pageTitle); ?></h1>
    <div class="meta">قاعدة البيانات: <code><?php echo htmlspecialchars($dbName); ?></code></div>

    <?php if ($didRun): ?>
        <div class="done">
            <strong>نتائج التنفيذ:</strong>
            <ul style="margin:.5rem 0 0;">
                <?php foreach ($runResults as $key => $r): ?>
                    <li><?php echo htmlspecialchars($migrations[$key]['title']); ?> —
                        <span class="badge <?php echo $r['status']==='applied'?'ok':($r['status']==='skipped'?'pending':'err'); ?>">
                            <?php echo htmlspecialchars($r['msg']); ?>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <h3 style="font-size:1rem;">حالة الترحيلات</h3>
    <?php foreach ($migrations as $key => $m): ?>
        <div class="item">
            <span class="t"><?php echo htmlspecialchars($m['title']); ?></span>
            <?php
                $st = $statuses[$key];
                if ($st === true) { echo '<span class="badge ok">مُطبّق</span>'; }
                elseif ($st === false) { echo '<span class="badge pending">معلّق</span>'; }
                else { echo '<span class="badge err">تعذّر الفحص</span>'; }
            ?>
        </div>
    <?php endforeach; ?>

    <?php if ($allApplied): ?>
        <p style="color:#1a7f37;font-weight:600;">✅ جميع التعديلات مطبّقة. قاعدة البيانات محدّثة.</p>
    <?php else: ?>
        <form method="POST">
            <input type="hidden" name="confirm" value="1">
            <button type="submit" class="btn">تطبيق التعديلات المعلّقة</button>
        </form>
        <p class="meta" style="margin-top:.75rem;">تنبيه: السكربت آمن ويمكن تنفيذه أكثر من مرة دون ضرر (idempotent). يُفضّل حذفه بعد الإنهاء في بيئة الإنتاج.</p>
    <?php endif; ?>
</div>
</body>
</html>
