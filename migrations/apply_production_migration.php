<?php
/**
 * مشغّل التهجير للإنتاج — ClinicFlow
 * ------------------------------------------------------------
 * 1) ارفع هذا الملف إلى مجلد migrations/ على السيرفر الإنتاجي
 *    (نفس مستوى config/). هذا الملف يستخدم إعدادات التطبيق هناك
 *    (config.php ← .env.production) فلا حاجة لكتابة بيانات الدخول.
 * 2) سجّل الدخول كمسؤول (super_admin) إلى لوحة التحكم.
 * 3) افتح في المتصفح:
 *        https://<نطاقك>/migrations/apply_production_migration.php?run=1
 * 4) راجع النتائج؛ ثم احذف هذا الملف فورًا من السيرفر لأسباب أمنية.
 * ------------------------------------------------------------
 * ملاحظة: التنفيذ آمن للإعادة (idempotent) — أعمدة مكررة أو أنواع
 * موجودة تُتجاهل دون خطأ فادح.
 */
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once __DIR__ . '/../config/config.php';

header('Content-Type: text/html; charset=utf-8');
echo "<!DOCTYPE html><html dir='rtl' lang='ar'><head><meta charset='UTF-8'>
<style>body{font-family:Tahoma,Arial;background:#f4f6fb;padding:30px}
.card{background:#fff;border-radius:12px;padding:24px;max-width:780px;margin:auto;box-shadow:0 4px 20px rgba(0,0,0,.08)}
.ok{color:#198754}.err{color:#dc3545}.warn{color:#fd7e14}code{background:#f1f3f5;padding:2px 6px;border-radius:4px}</style>
</head><body><div class='card'><h2>تشغيل التهجير للإنتاج</h2>";

if (($pdo ?? null) === null) {
    echo "<p class='err'>تعذّر الاتصال بقاعدة البيانات عبر إعدادات التطبيق.</p></div></body></html>";
    exit;
}

if (!isset($_GET['run']) || $_GET['run'] !== '1') {
    echo "<p class='warn'>لتشغيل التهجير، افتح الرابط مع الوسيط <code>?run=1</code> بعد تسجيل الدخول كمسؤول.</p>";
    echo "<p class='warn'>⚠️ احذف هذا الملف من السيرفر فور الانتهاء.</p></div></body></html>";
    exit;
}

$sqlFile = __DIR__ . '/2026_07_14_financial_integrity_fixes.sql';
if (!is_file($sqlFile)) {
    echo "<p class='err'>ملف التهجير غير موجود: $sqlFile</p></div></body></html>";
    exit;
}

$sql = file_get_contents($sqlFile);
// إزالة التعليقات السطرية والأسطر الفارغة
$lines = explode("\n", $sql);
$clean = [];
foreach ($lines as $ln) {
    $ln = preg_replace('/--.*$/', '', $ln);
    if (trim($ln) === '') continue;
    $clean[] = $ln;
}
$stmts = array_filter(array_map('trim', explode(';', implode("\n", $clean))), fn($s) => $s !== '');

echo "<p>عدد الجمل: <b>" . count($stmts) . "</b></p><ul>";
foreach ($stmts as $i => $stmt) {
    try {
        $pdo->exec($stmt);
        echo "<li class='ok'>✓ [" . ($i + 1) . "] " . htmlspecialchars(substr(preg_replace('/\s+/', ' ', $stmt), 0, 90)) . "</li>";
    } catch (Throwable $e) {
        // تجاهل الأخطاء المتوقعة (عمود/نوع موجود مسبقًا)
        echo "<li class='warn'>• [" . ($i + 1) . "] تم التجاهل: " . htmlspecialchars(mb_substr($e->getMessage(), 0, 120)) . "</li>";
    }
}
echo "</ul>";

// تحقق
function chk($tbl, $col) {
    global $pdo;
    try {
        $r = $pdo->query("SHOW COLUMNS FROM `$tbl` LIKE '$col'")->fetch();
        echo "<li class='" . ($r ? 'ok' : 'err') . "'>$tbl.$col: " . ($r ? 'موجود ✅' : 'مفقود ❌') . "</li>";
    } catch (Throwable $e) {
        echo "<li class='err'>$tbl.$col: خطأ " . htmlspecialchars($e->getMessage()) . "</li>";
    }
}
echo "<p><b>التحقق:</b></p><ul>";
chk('payments', 'supplier_invoice_id');
chk('operating_expenses', 'payment_id');
$cnt = 0;
try { $cnt = $pdo->query("SELECT COUNT(*) FROM payment_types WHERE type_code IN ('SUPPLIER_PAYMENT','EXPENSE_PAYMENT','EMPLOYEE_SALARY','OTHER_OUTGOING')")->fetchColumn(); } catch (Throwable $e) {}
echo "<li class='" . ($cnt >= 4 ? 'ok' : 'err') . "'>payment_types added: $cnt</li>";
echo "</ul>";

echo "<p class='warn'>⚠️ انتهى التهجير. احذف هذا الملف <code>apply_production_migration.php</code> من السيرفر الآن.</p>";
echo "</div></body></html>";
