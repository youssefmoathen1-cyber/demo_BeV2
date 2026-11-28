<?php
/**
 * إضافة ثيم «Default» إلى جدول الثيمات (قابل لإعادة التشغيل).
 *
 * التصميم: ثيم طبي/احترافي هادئ — تيلو وكحلي (Teal/Navy):
 *   - وضع فاتح: خلفية بيضاء مائلة للنعناع، بطاقات بيضاء، نص داكن.
 *   - وضع داكن: خلفية كحلية داكنة، بطاقات زجاجية داكنة، نص فاتح.
 *   - الشريط الجانبي والهيدر بتدرّج تيلو ← كحلي في الوضعين.
 *
 * لا يغيّر هذه الهجرة ثيم أي مستخدم (users.style_name)؛ تضيف الوحدة فقط،
 * وتضعها أولًا في قائمة الاختيار (sort_order = 0).
 */
if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only\n"); }

// احترام البيئة المُمرَّرة (محليًا: APP_ENV=local → .env.local)؛ والإنتاج هو الافتراضي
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

$vars = [
    // ===== الألوان الأساسية =====
    '--primary'             => '#0D9488',
    '--primary-dark'        => '#0F766E',
    '--primary-light'       => '#CCFBF1',
    '--primary-rgb'         => '13,148,136',
    '--primary-dark-rgb'    => '15,118,110',
    '--secondary'           => '#1E3A5F',
    '--secondary-rgb'       => '30,58,95',
    '--success'             => '#16A34A',
    '--success-rgb'         => '22,163,74',
    '--danger'              => '#DC2626',
    '--danger-rgb'          => '220,38,38',
    '--warning'             => '#D97706',
    '--warning-rgb'         => '217,119,6',
    '--info'                => '#0891B2',
    '--info-rgb'            => '8,145,178',
    '--dark'                => '#0F172A',
    '--light'               => '#F8FAFC',

    // ===== الأساس (الوضع الفاتح) =====
    '--body-bg'             => 'linear-gradient(160deg, #F0FDFA 0%, #FFFFFF 50%, #F8FAFC 100%)',
    '--card-bg'             => 'rgba(255,255,255,0.95)',
    '--card-border'         => 'rgba(13,148,136,0.16)',
    '--card-blur'           => '16px',
    '--card-shadow'         => '0 8px 30px rgba(15,23,42,0.06)',
    '--card-hover'          => 'translateY(-3px)',
    '--sidebar-bg'          => 'linear-gradient(180deg, #0F766E 0%, #115E59 55%, #1E3A5F 100%)',
    '--sidebar-text'        => '#E2E8F0',
    // ألوان القائمة الجانبية: عنوان المجموعة (أب) أوضح من الوحدات الابنة
    '--sidebar-parent-text' => '#FFFFFF',
    '--sidebar-child-text'  => '#E2E8F0',
    '--sidebar-item-active' => 'rgba(255,255,255,0.20)',
    '--sidebar-item-hover'  => 'rgba(255,255,255,0.10)',
    '--sidebar-item-active-border' => '#5EEAD4',
    '--header-bg'           => 'linear-gradient(135deg, #0F766E 0%, #0D9488 50%, #1E3A5F 100%)',
    '--header-text'         => '#FFFFFF',
    '--header-text-muted'   => 'rgba(255,255,255,0.72)',
    '--header-icon-color'   => 'rgba(255,255,255,0.90)',
    '--header-icon-hover'   => '#FFFFFF',
    '--header-divider'      => 'rgba(255,255,255,0.20)',
    '--text-color'          => '#0F172A',
    '--text-muted'          => '#475569',
    '--border'              => 'var(--border-color)',
    '--border-color'        => 'rgba(13,148,136,0.18)',
    '--input-bg'            => '#FFFFFF',
    '--filter-bg'           => 'rgba(255,255,255,0.92)',
    '--hover-bg'            => 'rgba(13,148,136,0.08)',
    '--table-stripe'        => 'rgba(13,148,136,0.04)',
    '--badge-bg'            => 'rgba(13,148,136,0.12)',
    '--radius-sm'           => '10px',
    '--radius-md'           => '14px',
    '--radius-lg'           => '20px',
    '--shadow-sm'           => '0 2px 8px rgba(15,23,42,0.05)',
    '--shadow'              => '0 6px 20px rgba(15,23,42,0.08)',
    '--shadow-lg'           => '0 14px 42px rgba(15,23,42,0.12)',
    '--transition'          => '0.28s cubic-bezier(0.4, 0, 0.2, 1)',
    '--font-family'         => 'Tajawal',
    '--font-family-primary' => 'Tajawal, Segoe UI, -apple-system, sans-serif',
    '--icon-color'          => '#0F766E',
    '--font-scale'          => 100,
    '--primary-gradient'    => 'linear-gradient(135deg, #0D9488 0%, #0F766E 55%, #1E3A5F 100%)',

    // ===== قيم خاصة بالوضع الداكن (يقرأها includes/header.php) =====
    '--body-bg-dark'        => 'linear-gradient(160deg, #0B1220 0%, #111C2E 50%, #0B1220 100%)',
    '--card-bg-dark'        => 'rgba(17,28,46,0.88)',
    '--text-color-dark'     => '#E2E8F0',
    '--text-muted-dark'     => '#94A3B8',
    '--border-color-dark'   => 'rgba(148,163,184,0.18)',
    '--input-bg-dark'       => '#111C2E',
    '--filter-bg-dark'      => 'rgba(17,28,46,0.88)',
    '--sidebar-text-dark'   => '#E2E8F0',

    // ===== قيم خاصة بالوضع الفاتح (يقرأها includes/header.php) =====
    '--body-bg-light'       => 'linear-gradient(160deg, #F0FDFA 0%, #FFFFFF 50%, #F8FAFC 100%)',
    '--card-bg-light'       => 'rgba(255,255,255,0.95)',
    '--text-color-light'    => '#0F172A',
    '--text-muted-light'    => '#475569',
    '--border-color-light'  => 'rgba(13,148,136,0.18)',
    '--input-bg-light'      => '#FFFFFF',
    '--filter-bg-light'     => 'rgba(255,255,255,0.92)',
    '--sidebar-text-light'  => '#E2E8F0',
];

if (empty($vars['--primary']) || empty($vars['--sidebar-bg'])) {
    fwrite(STDERR, "Invalid theme variables\n");
    exit(1);
}

$json = json_encode($vars, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
if (!$json) { fwrite(STDERR, "json_encode failed\n"); exit(1); }

$stmt = $pdo->prepare("
    INSERT INTO styles (style_key, style_name_ar, css_variables, is_active, sort_order)
    VALUES ('default', 'Default', :vars, 1, 0)
    ON DUPLICATE KEY UPDATE
        css_variables = VALUES(css_variables),
        is_active = 1,
        sort_order = 0
");
$stmt->execute([':vars' => $json]);

$row = $pdo->query("SELECT id, style_key, style_name_ar, is_active, sort_order, CHAR_LENGTH(css_variables) AS len FROM styles WHERE style_key='default'")->fetch(PDO::FETCH_ASSOC);
echo 'DEFAULT_THEME_OK ' . json_encode($row, JSON_UNESCAPED_UNICODE) . PHP_EOL;
echo 'VARS=' . count($vars) . PHP_EOL;
