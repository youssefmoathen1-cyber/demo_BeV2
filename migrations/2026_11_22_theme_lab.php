<?php
/**
 * مختبر الثيمات (Theme Lab): جدول تخصيصات العناصر لكل ثيم + وحدة في القائمة.
 *
 * كل عنصر في نموذج المعاينة له سجل مستقل لكل ثيم، يحمل خصائص الوضعين
 * النهاري والليلي بصيغة JSON. قابل لإعادة التشغيل.
 *
 * التشغيل: php migrations/2026_11_22_theme_lab.php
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

$pdo->exec("
CREATE TABLE IF NOT EXISTS theme_element_styles (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    style_key    VARCHAR(50)  NOT NULL COMMENT 'مفتاح الثيم من جدول styles',
    element_key  VARCHAR(80)  NOT NULL COMMENT 'معرّف العنصر في نموذج المعاينة',
    label        VARCHAR(150) NOT NULL DEFAULT '' COMMENT 'اسم العنصر للعرض',
    props_light  TEXT NOT NULL COMMENT 'JSON: خصائص الوضع النهاري المخصصة',
    props_dark   TEXT NOT NULL COMMENT 'JSON: خصائص الوضع الليلي المخصصة',
    created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_theme_element (style_key, element_key),
    KEY idx_style_key (style_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci
");
echo "TABLE_OK theme_element_styles\n";

// وحدة في القائمة الجانبية تحت «الإعدادات» إن وُجدت، وإلا تكون وحدة رئيسية.
$parentId = $pdo->query("SELECT id FROM modules WHERE module_key = 'settings' LIMIT 1")->fetchColumn();
$stmt = $pdo->prepare("
    INSERT INTO modules
        (parent_id, sort_order, module_name, module_name_ar, module_key, description, description_ar, icon, route, is_active)
    VALUES
        (:parent, 99, 'Theme Lab', 'مختبر الثيمات', 'theme_lab',
         'Live theme designer: apply themes and edit element styles per theme/mode',
         'مختبر تصميم الثيمات: تطبيق الثيم مباشرة وتعديل خصائص كل عنصر لكل وضع',
         'fas fa-palette', 'theme_lab/index.php', 1)
    ON DUPLICATE KEY UPDATE
        is_active = 1, route = VALUES(route), icon = VALUES(icon)
");
$stmt->execute([':parent' => $parentId !== false && $parentId !== null ? (int)$parentId : null]);
echo "MODULE_OK theme_lab\n";
