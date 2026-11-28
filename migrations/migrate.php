<?php
/**
 * مشغّل الهجرات المؤتمت — ClinicFlow
 * ------------------------------------------------------------
 * الاستخدام (عبر المتصفح بعد تسجيل الدخول كمسؤول):
 *       https://<نطاقك>/migrations/migrate.php?run=1
 * ملاحظة: لا يُشغَّل عبر CLI لأن config.php يُعيد التوجيه عند غياب الجلسة.
 *
 * اصطلاح التسمية (مهم):
 *   الملفات التي يكتشفها المشغّل تتبع النمط:
 *       YYYY_MM_DD_HHMMSS_اسم_الهجرة.(sql|php)
 *   مثال: 2026_07_14_120000_soft_delete_columns.php
 *   (الستّة أرقام بعد التاريخ تفصل هجرات الإطار عن ملفات SQL القديمة)
 *
 * الأمان:
 *   - يُسجَّل كل هجرة في جدول schema_migrations كي لا تُطبَّق مرتين.
 *   - ملفات SQL تُتحمَل بـ idempotent: أخطاء "موجود مسبقًا" تُتجاهل.
 *   - على الإنتاج: شغّل عبر ?run=1 ثم احذف هذا الملف فورًا.
 */

if (php_sapi_name() !== 'cli') {
    if (!defined('ACCESS_ALLOWED')) define('ACCESS_ALLOWED', true);
    require_once __DIR__ . '/../config/config.php';
    header('Content-Type: text/html; charset=utf-8');
    echo "<!DOCTYPE html><html dir='rtl' lang='ar'><head><meta charset='UTF-8'>
    <style>body{font-family:Tahoma,Arial;background:#f4f6fb;padding:30px}
    .card{background:#fff;border-radius:12px;padding:24px;max-width:860px;margin:auto;box-shadow:0 4px 20px rgba(0,0,0,.08)}
    .ok{color:#198754}.err{color:#dc3545}.warn{color:#fd7e14}code{background:#f1f3f5;padding:2px 6px;border-radius:4px}
    pre{white-space:pre-wrap;direction:ltr;text-align:left;background:#0d1117;color:#c9d1d9;padding:12px;border-radius:8px}</style></head>
    <body><div class='card'><h2>مشغّل الهجرات المؤتمت</h2>";

    if (!isset($_SESSION['user_id']) || empty($_SESSION['role_key']) || !in_array($_SESSION['role_key'], ['SUPER_ADMIN', 'ADMIN'])) {
        echo "<p class='err'>⛔ صلاحية مرفوضة — يجب تسجيل الدخول كمسؤول.</p></div></body></html>";
        exit;
    }
    if (!isset($_GET['run']) || $_GET['run'] !== '1') {
        echo "<p class='warn'>لفتح التشغيل افتح الرابط مع الوسيط <code>?run=1</code>.</p>
        <p class='warn'>⚠️ احذف هذا الملف من السيرفر فور الانتهاء.</p></div></body></html>";
        exit;
    }
} else {
    require_once __DIR__ . '/../config/config.php';
}

$log = function ($msg, $cls = '') use (&$htmlOut) {
    if (php_sapi_name() === 'cli') {
        echo $msg . "\n";
    } else {
        echo "<p class='" . ($cls ?: '') . "'>" . $msg . "</p>";
    }
};

// 1) التأكد من وجود جدول تتبّع الهجرات
$pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    migration VARCHAR(255) NOT NULL UNIQUE,
    batch INT NOT NULL,
    applied_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// 2) جلب الهجرات المطبّقة مسبقًا
$applied = [];
try {
    $applied = $pdo->query("SELECT migration FROM schema_migrations")->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {
    // الجدول ربما أنشئ للتو
}
$appliedSet = array_flip($applied);

// 3) اكتشاف ملفات الهجرة الجديدة فقط (نمط YYYY_MM_DD_HHMMSS_)
$migrationFiles = [];
$all = glob(__DIR__ . '/*.{sql,php}', GLOB_BRACE);
foreach ($all as $file) {
    $base = basename($file);
    if (!preg_match('/^\d{4}_\d{2}_\d{2}_\d{6}_[a-z0-9_]+\.(sql|php)$/i', $base)) {
        continue; // يتجاهل ملفات SQL/php القديمة والنصوص التشغيلية
    }
    if (isset($appliedSet[$base])) continue;
    $migrationFiles[$base] = $file;
}
ksort($migrationFiles);

if (empty($migrationFiles)) {
    $log("✅ لا توجد هجرات جديدة معلّقة.", 'ok');
    if (php_sapi_name() !== 'cli') echo "</div></body></html>";
    exit;
}

$batch = (int)$pdo->query("SELECT COALESCE(MAX(batch),0) FROM schema_migrations")->fetchColumn() + 1;
$log("🔄 هجرات معلّقة: <b>" . count($migrationFiles) . "</b> (الدفعة #$batch)", 'warn');

$ignorable = ['already exists', 'duplicate column', 'duplicate entry', 'duplicate key'];

foreach ($migrationFiles as $base => $file) {
    $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
    $log("➡️ تطبيق: <code>$base</code>", '');
    try {
        if ($ext === 'sql') {
            $sql = file_get_contents($file);
            $sql = preg_replace('/--.*$/m', '', $sql);
            $sql = preg_replace('/\/\*.*?\*\//s', '', $sql);
            $stmts = array_filter(array_map('trim', explode(';', $sql)), fn($s) => $s !== '');
            foreach ($stmts as $stmt) {
                try {
                    $pdo->exec($stmt);
                } catch (Throwable $e) {
                    $msg = $e->getMessage();
                    $ok = false;
                    foreach ($ignorable as $ig) { if (stripos($msg, $ig) !== false) { $ok = true; break; } }
                    if (!$ok) throw $e;
                }
            }
        } else {
            // ملف PHP: يتضمّن مع وصول إلى $pdo و$batch
            include $file;
        }
        $pdo->prepare("INSERT INTO schema_migrations (migration, batch, applied_at) VALUES (?, ?, NOW())")
            ->execute([$base, $batch]);
        $log("   ✅ تم بنجاح: <code>$base</code>", 'ok');
    } catch (Throwable $e) {
        $log("   ❌ فشل: " . htmlspecialchars($e->getMessage()), 'err');
        $log("⛔ توقّف بسبب خطأ في هجرة: <code>$base</code>", 'err');
        if (php_sapi_name() !== 'cli') echo "</div></body></html>";
        exit(1);
    }
}

$log("🎉 اكتملت جميع الهجرات المعلّقة في الدفعة #$batch.", 'ok');
if (php_sapi_name() !== 'cli') {
    echo "<p class='warn'>⚠️ احذف هذا الملف <code>migrate.php</code> من السيرفر الآن.</p></div></body></html>";
}
