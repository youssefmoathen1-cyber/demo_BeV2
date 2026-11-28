<?php
/**
 * تصحيح قائمة «إدارة النظام»:
 *  - تسمية عنصر الإعدادات داخلها «إعدادات النظام» بدل «النظام».
 *  - إبقاء «مختبر الثيمات» تحت الوحدة الأم «إدارة النظام» (وليس تحت عنصر الإعدادات)
 *    حتى يصبح عنصر الإعدادات رابطاً مباشراً لا زر طي/فتح.
 * قابل لإعادة التشغيل (idempotent).
 *
 * التشغيل: php migrations/run_fix_system_settings_menu.php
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

function dumpModule(PDO $pdo, int $id): void
{
    $row = $pdo->query("SELECT id, module_key, module_name_ar, parent_id, sort_order, is_active FROM modules WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
    echo $row ? json_encode($row, JSON_UNESCAPED_UNICODE) . "\n" : "missing id=$id\n";
}

$parentId = (int)$pdo->query("SELECT id FROM modules WHERE module_key = 'system_mgmt' LIMIT 1")->fetchColumn();
if ($parentId <= 0) { throw new RuntimeException('وحدة إدارة النظام غير موجودة'); }
echo "system_mgmt id = {$parentId}\n";

// 1) إعادة تسمية عنصر الإعدادات داخل إدارة النظام
$settingsId = (int)$pdo->query("SELECT id FROM modules WHERE module_key = 'settings' AND parent_id = {$parentId} LIMIT 1")->fetchColumn();
if ($settingsId > 0) {
    $stmt = $pdo->prepare("UPDATE modules SET module_name_ar = 'إعدادات النظام', module_name = 'System Settings' WHERE id = ?");
    $stmt->execute([$settingsId]);
    echo "RENAMED settings id={$settingsId}\n";
    dumpModule($pdo, $settingsId);
} else {
    echo "SKIP settings rename (not found under parent)\n";
}

// 2) نقل مختبر الثيمات إلى الوحدة الأم إدارة النظام
$themeId = (int)$pdo->query("SELECT id FROM modules WHERE module_key = 'theme_lab' LIMIT 1")->fetchColumn();
if ($themeId > 0) {
    $stmt = $pdo->prepare("UPDATE modules SET parent_id = ?, sort_order = 19, is_active = 1 WHERE id = ?");
    $stmt->execute([$parentId, $themeId]);
    echo "MOVED theme_lab id={$themeId} -> parent {$parentId}\n";
    dumpModule($pdo, $themeId);
} else {
    echo "SKIP theme_lab (not found)\n";
}

// إبطال كاش القائمة حتى تظهر التعديلات فوراً
require_once APP_ROOT . '/includes/cache.php';
QueryCache::flush();
echo "CACHE_FLUSHED\nDONE\n";
