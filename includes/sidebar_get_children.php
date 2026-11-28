<?php
/**
 * AJAX endpoint - Returns child menu items for a parent module
 * Optimized: minimal DB load, no CSRF, no session write
 */

// Lightweight authentication - only DB connection + session check
$envFile = dirname(__DIR__) . '/.env';
if (file_exists($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        if (trim($line) === '' || $line[0] === '#') continue;
        if (strpos($line, '=') !== false) {
            [$key, $value] = explode('=', $line, 2);
            if (!defined(trim($key))) define(trim($key), trim($value, " \t\"'"));
        }
    }
}
if (!defined('DB_HOST')) define('DB_HOST', 'localhost');
if (!defined('DB_NAME')) define('DB_NAME', 'MMC_DB');

// اشتقاق BASE_URL من مسار الطلب (السكربت داخل includes/ مباشرة تحت جذر المشروع)
if (!defined('BASE_URL')) {
    $__dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');
    define('BASE_URL', preg_replace('#/includes$#', '', $__dir));
}
if (!defined('DB_USER')) define('DB_USER', 'root');
if (!defined('DB_PASS')) define('DB_PASS', '');
if (!defined('DB_CHARSET')) define('DB_CHARSET', 'utf8mb4');

if (session_status() === PHP_SESSION_NONE) session_start();
if (!isset($_SESSION['user_id'])) { http_response_code(401); exit; }

header('Content-Type: text/html; charset=utf-8');

$parentId = isset($_GET['parent_id']) ? (int)$_GET['parent_id'] : 0;
$level = isset($_GET['level']) ? (int)$_GET['level'] : 0;

try {
    $pdo = new PDO("mysql:host=".DB_HOST.";dbname=".DB_NAME.";charset=".DB_CHARSET, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
    
    // Fetch children modules in one query
    $stmt = $pdo->prepare("
        SELECT m.id, m.module_key, m.module_name_ar, m.icon, m.route, m.parent_id, m.sort_order,
               (SELECT COUNT(*) FROM modules WHERE parent_id = m.id AND is_active = 1) as child_count
        FROM modules m
        WHERE m.parent_id = ? AND m.is_active = 1
        ORDER BY m.sort_order ASC, m.id ASC
    ");
    $stmt->execute([$parentId]);
    $modules = $stmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($modules)) { exit; }

    // Check permissions from session (already loaded)
    $user_permissions = $_SESSION['user_permissions'] ?? [];
    if (!empty($user_permissions) && $_SESSION['user_id'] != 1) {
        $accessible = [];
        foreach ($user_permissions as $perm) {
            if (!empty($perm['module_id']) && !empty($perm['allow_view'])) {
                $accessible[] = (int)$perm['module_id'];
            }
        }
        if (!empty($accessible)) {
            $modules = array_filter($modules, function($m) use ($accessible) {
                return in_array((int)$m['id'], $accessible);
            });
        }
    }

    // المسار الحالي يُمرَّر صراحةً من القائمة الجانبية؛ الـ REFERER هو صفحة المصدر وقد لا يساوي الصفحة الحالية
    $current_uri = $_GET['current_path'] ?? ($_SERVER['HTTP_REFERER'] ?? '');

    foreach ($modules as $module) {
        $hasChildren = (int)$module['child_count'] > 0;
        $url = generateModuleUrlSidebar($module);
        $isActive = isActiveLinkSidebar($url, $current_uri);
        $padding = 'style="padding-right: ' . (20 + ($level * 12)) . 'px !important"';
        $icon = !empty($module['icon']) ? $module['icon'] : 'fas fa-circle';
        if (strpos($icon, 'fa-') === 0 && strpos($icon, ' ') === false) {
            $icon = 'fas ' . $icon;
        }
        $moduleKey = htmlspecialchars($module['module_key']);
        $title = htmlspecialchars($module['module_name_ar']);
        $activeClass = $isActive ? 'active' : '';

        if ($hasChildren) {
            echo '<li class="nav-item has-submenu" data-module-id="' . $module['id'] . '" data-lazy="true">';
            echo '<a href="javascript:void(0);" class="nav-link submenu-toggle ' . $activeClass . '"'
               . ' data-target="submenu-' . $module['id'] . '"'
               . ' data-module-id="' . $module['id'] . '" data-module-key="' . $moduleKey . '"'
               . ' data-route="' . htmlspecialchars($module['route'] ?? '') . '" ' . $padding . '>';
            echo '<i class="' . $icon . '"></i>';
            echo '<span class="menu-text">' . $title . '</span>';
            echo '<i class="fas fa-chevron-down submenu-icon"></i>';
            echo '</a>';
            echo '<ul class="submenu-list" id="submenu-' . $module['id'] . '" style="display:none;"></ul></li>';
        } else {
            echo '<li class="nav-item">';
            echo '<a href="' . $url . '" class="nav-link ' . $activeClass . '"'
               . ' data-module-id="' . $module['id'] . '" data-module-key="' . $moduleKey . '"'
               . ' data-route="' . htmlspecialchars($module['route'] ?? '') . '" ' . $padding . '>';
            echo '<i class="' . $icon . '"></i>';
            echo '<span class="menu-text">' . $title . '</span>';
            echo '</a></li>';
        }
    }
} catch (Exception $e) {
    error_log("Sidebar lazy load error: " . $e->getMessage());
    http_response_code(500);
    exit;
}

function generateModuleUrlSidebar($module) {
    if (empty($module['module_key']) || $module['module_key'] === '#') return '#';
    $base = rtrim(defined('BASE_URL') ? BASE_URL : '', '/');
    if (!empty($module['route']) && $module['route'] !== '#' && $module['route'] !== '') {
        $route = ltrim($module['route'], '/');
        if (strpos($route, 'pages/') === 0) return $base . '/pages/' . substr($route, 6);
        return $base . '/pages/' . $route;
    }
    $route = $module['module_key'];
    if (strpos($route, '*') === 0) {
        $custom = substr($route, 1);
        if (preg_match('#^https?://#i', $custom)) return $custom;
        return $base . '/' . ltrim($custom, '/');
    }
    return $base . '/pages/' . $route . '/' . $route . '.php';
}

function isActiveLinkSidebar($url, $current_uri) {
    if (empty($url) || $url == '#') return false;
    $norm = function($p) {
        $p = str_replace('\\', '/', (string)$p);
        $p = preg_replace('#^https?://[^/]+#i', '', $p);
        $p = preg_replace('/\?.*$/', '', $p);
        return strtolower(rtrim($p, '/'));
    };
    $u = $norm($url);
    $c = $norm($current_uri);
    if ($u === '' || $c === '') return false;
    // تطابق المسار الكامل للملف: يمنع تفعيل وحدتين تشتركان في نفس المجلد معًا
    if (strpos($u, '.php') !== false) {
        return ($c === $u) || (strpos($c, $u . '/') === 0) || (strpos($u, $c . '/') === 0);
    }
    return strpos($c, $u) !== false;
}