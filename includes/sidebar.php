<?php
/**
 * sidebar.php - القائمة الجانبية للنظام
 * يتم تضمينها في header.php
 * تعتمد على متغيرات معدة مسبقاً: $pdo, $user_permissions, $current_uri, $user_id
 */

// معالجة حفظ ترتيب القائمة (AJAX) - bootstrap ذاتي لأن الملف يُستدعى مباشرة
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_GET['action']) && $_GET['action'] === 'save_sidebar_order') {
    header('Content-Type: application/json; charset=utf-8');
    session_start();
    if (!isset($_SESSION['user_id'])) {
        echo json_encode(['success' => false, 'message' => 'غير مصرح']);
        exit;
    }
    // Bootstrap اتصال DB
    require_once __DIR__ . '/../config/env.php';
    $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
    $pdo = new PDO($dsn, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    try {
        $input = json_decode(file_get_contents('php://input'), true);
        $order = $input['order'] ?? [];
        if (!empty($order) && is_array($order)) {
            $stmt = $pdo->prepare("INSERT INTO system_settings (setting_key, setting_value, updated_by, updated_at) VALUES (?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), updated_at = NOW()");
            $stmt->execute(['sidebar_order_' . $_SESSION['user_id'], json_encode($order, JSON_UNESCAPED_UNICODE), (int)($_SESSION['user_id'] ?? 1)]);
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'message' => 'بيانات غير صالحة']);
        }
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

// =============================================
// 1. دوال مساعدة لبناء القائمة
// =============================================
function generateModuleUrl($module) {
    if (empty($module['module_key']) || $module['module_key'] === '#') return '#';
    // روابط مطلقة دائماً (تمنع تراكم الشرطات مع أي شكل من أشكال رابط الصفحة الحالية)
    $base = rtrim(defined('BASE_URL') ? BASE_URL : '', '/');
    if (!empty($module['route']) && $module['route'] !== '#' && $module['route'] !== '') {
        $route = ltrim($module['route'], '/');
        // Remove leading 'pages/' then re-anchor under /pages/ (absolute)
        if (strpos($route, 'pages/') === 0) {
            return $base . '/pages/' . substr($route, 6);
        }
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

function isActiveLink($url, $current_uri) {
    if (empty($url) || $url == '#') return false;
    try {
        if (preg_match('/\/([a-z_]+)\/[a-z_]+\.php/', $url, $matches)) {
            return strpos($current_uri, '/' . $matches[1] . '/') !== false;
        }
        $clean_url = str_replace(['../', '.php'], '', $url);
        return strpos($current_uri, $clean_url) !== false;
    } catch (Exception $e) {
        return false;
    }
}

// =============================================
// 2. تحميل الترتيب المخصص للمستخدم
// =============================================
$userSidebarOrder = [];
try {
    $orderCacheKey = 'sidebar_order_' . ($_SESSION['user_id'] ?? 0);
    $orderRow = QueryCache::get($orderCacheKey, 120);
    if ($orderRow === false) {
        $orderStmt = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ? LIMIT 1");
        $orderStmt->execute(['sidebar_order_' . $_SESSION['user_id']]);
        $orderRow = $orderStmt->fetch(PDO::FETCH_ASSOC);
        QueryCache::set($orderCacheKey, $orderRow ?: [], 120);
    }
    if ($orderRow && !empty($orderRow['setting_value'])) {
        $decoded = json_decode($orderRow['setting_value'], true);
        if (is_array($decoded)) $userSidebarOrder = $decoded;
    }
} catch (Exception $e) {}

// =============================================
// 3. بناء القائمة الجانبية
// =============================================
$sidebar_menu = [];
try {
    $all_modules = QueryCache::remember($pdo, "
        SELECT m.id, m.module_key, m.module_name_ar, m.icon, m.route, m.parent_id, m.sort_order,
               (SELECT COUNT(*) FROM modules WHERE parent_id = m.id AND is_active = 1) as child_count
        FROM modules m WHERE m.is_active = 1
        ORDER BY CASE WHEN m.parent_id IS NULL THEN m.sort_order ELSE 999 END, m.sort_order ASC, m.id ASC
    ", [], 600);

    $accessible_module_ids = [];
    if (!empty($user_permissions)) {
        foreach ($user_permissions as $perm) {
            if (!empty($perm['module_id']) && !empty($perm['allow_view'])) {
                $accessible_module_ids[] = (int)$perm['module_id'];
            }
        }
        // أضف كل الوحدات الأب (الأسلاف) للوحدات المسموحة فقط — دون إضافة باقي الأبناء
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($all_modules as $module) {
                if (!empty($module['parent_id'])
                    && in_array((int)$module['id'], $accessible_module_ids, true)
                    && !in_array((int)$module['parent_id'], $accessible_module_ids, true)) {
                    $accessible_module_ids[] = (int)$module['parent_id'];
                    $changed = true;
                }
            }
        }
        $accessible_module_ids = array_unique($accessible_module_ids);
    }

    $has_sidebar_perm = function($module_id) use ($accessible_module_ids) {
        return in_array($module_id, $accessible_module_ids);
    };

    $is_module_accessible = function($module_id) use ($accessible_module_ids) {
        return in_array($module_id, $accessible_module_ids);
    };
    
    // Build accessible modules array for JS (for localStorage)
    $sidebarAccessibleModules = [];
    foreach ($all_modules as $m) {
        if (in_array($m['id'], $accessible_module_ids)) {
            $sidebarAccessibleModules[] = [
                'id' => (int)$m['id'],
                'key' => $m['module_key'],
                'name' => $m['module_name_ar'],
                'icon' => $m['icon'] ?? 'fas fa-circle',
                'route' => $m['route'] ?? '',
                'parent_id' => (int)($m['parent_id'] ?? 0),
                'child_count' => (int)($m['child_count'] ?? 0),
            ];
        }
    }

    $modules_by_parent = [];
    foreach ($all_modules as $module) {
        if ($is_module_accessible($module['id'])) {
            $pid = $module['parent_id'] ?? 0;
            $modules_by_parent[$pid][] = $module;
        }
    }

    $buildMenuTree = function($parent_id, $modules_by_parent, $current_uri, $depth = 0) use (&$buildMenuTree, $userSidebarOrder) {
        $items = [];
        if (isset($modules_by_parent[$parent_id])) {
            // Apply custom user order if available (only for root level)
            if ($parent_id == 0 && !empty($userSidebarOrder)) {
                $ordered = [];
                foreach ($userSidebarOrder as $uid) {
                    foreach ($modules_by_parent[$parent_id] as $k => $m) {
                        if ($m['id'] == $uid) {
                            $ordered[] = $m;
                            unset($modules_by_parent[$parent_id][$k]);
                            break;
                        }
                    }
                }
                // Append any remaining (new modules not yet in custom order)
                foreach ($modules_by_parent[$parent_id] as $m) $ordered[] = $m;
                $modules_by_parent[$parent_id] = $ordered;
            } else {
                usort($modules_by_parent[$parent_id], function($a, $b) {
                    return ($a['sort_order'] ?? 0) - ($b['sort_order'] ?? 0);
                });
            }
            foreach ($modules_by_parent[$parent_id] as $module) {
                $url = generateModuleUrl($module);
                $is_active = isActiveLink($url, $current_uri);
                $raw_icon = !empty($module['icon']) ? $module['icon'] : 'fas fa-circle';
                if (strpos($raw_icon, 'fa-') === 0 && strpos($raw_icon, ' ') === false) {
                    $raw_icon = 'fas ' . $raw_icon;
                }

                // Check if module has children (any level)
                $has_children = isset($modules_by_parent[$module['id']]) && !empty($modules_by_parent[$module['id']]);

                $items[] = [
                    'id' => $module['id'], 'key' => $module['module_key'],
                    'title' => $module['module_name_ar'], 'icon' => $raw_icon,
                    'url' => $url,
                    'has_children' => $has_children, 'is_active' => $is_active,
                    'sort_order' => $module['sort_order'] ?? 0
                ];
            }
        }
        return $items;
    };

    $sidebar_menu = $buildMenuTree(0, $modules_by_parent, $current_uri);
    if (empty($sidebar_menu)) {
        $sidebar_menu = $buildMenuTree(null, $modules_by_parent, $current_uri);
    }
} catch (Exception $e) {
    error_log("خطأ في بناء القائمة الجانبية: " . $e->getMessage());
    $sidebar_menu = [];
}
?>

<aside class="main-sidebar">
    <nav>
        <ul class="sidebar-menu" id="sidebar-menu">
            <?php if (empty($sidebar_menu)): ?>
            <li class="text-center p-4 text-white-50">
                <i class="fas fa-exclamation-circle fa-2x mb-2 d-block"></i>
                لا توجد وحدات متاحة
            </li>
            <?php else: ?>
            <?php
            function renderMenuItems($items, $level = 0) {
                $html = '';
                foreach ($items as $item):
                    $has_children = $item['has_children'];
                    $active_class = $item['is_active'] ? 'active' : '';
                    $padding = $level > 0 ? 'style="padding-right: ' . (15 + ($level * 10)) . 'px !important"' : '';
                    $submenu_id = 'submenu-' . $item['id'];

                    if ($has_children):
                        $html .= '<li class="nav-item has-submenu" data-module-id="' . $item['id'] . '" data-lazy="true">';
                        $html .= '<a href="javascript:void(0);" role="button" aria-expanded="false" aria-controls="' . $submenu_id . '" class="nav-link submenu-toggle ' . $active_class . '"'
                                  . ' data-target="' . $submenu_id . '"'
                                  . ' data-module-key="' . htmlspecialchars($item['key']) . '" ' . $padding . '>';
                        $html .= '<i class="' . $item['icon'] . '"></i>';
                        $html .= '<span class="menu-text">' . htmlspecialchars($item['title']) . '</span>';
                        $html .= '<i class="fas fa-chevron-down submenu-icon" aria-hidden="true"></i>';
                        $html .= '</a>';
                        $html .= '<ul class="submenu-list" id="' . $submenu_id . '" role="menu" aria-hidden="true" style="display: none;"></ul></li>';
                    else:
                        $html .= '<li class="nav-item" data-module-id="' . $item['id'] . '">';
                        $html .= '<a href="' . $item['url'] . '" role="menuitem" aria-current="' . ($active_class ? 'page' : 'false') . '" class="nav-link ' . $active_class . '"'
                               . ' data-module-id="' . $item['id'] . '" data-module-key="' . htmlspecialchars($item['key']) . '" ' . $padding . '>';
                        $html .= '<i class="' . $item['icon'] . '"></i>';
                        $html .= '<span class="menu-text">' . htmlspecialchars($item['title']) . '</span>';
                        $html .= '</a></li>';
                    endif;
                endforeach;
                return $html;
            }
            echo renderMenuItems($sidebar_menu);
            ?>
            <?php endif; ?>
            <?php if ($has_sidebar_perm(85)): ?>
            <li class="nav-item" style="border-top: 1px solid rgba(255,255,255,0.1); margin-top: 10px; padding-top: 10px;">
                <a href="<?php echo BASE_URL; ?>/pages/shifts/shifts.php" class="nav-link <?php echo strpos($current_uri, '/shifts/') !== false ? 'active' : ''; ?>">
                    <i class="fas fa-clock"></i>
                    <span class="menu-text">الورديات</span>
                </a>
            </li>
            <?php endif; ?>
            <?php if ($has_sidebar_perm(86)): ?>
            <li class="nav-item">
                <a href="<?php echo BASE_URL; ?>/pages/ai_reminder/index.php" class="nav-link <?php echo strpos($current_uri, '/ai_reminder/index') !== false || strpos($current_uri, '/ai_reminder/dashboard') !== false || strpos($current_uri, '/ai_reminder/settings') !== false ? 'active' : ''; ?>">
                    <i class="fas fa-robot"></i>
                    <span class="menu-text">التذكيرات الذكية</span>
                </a>
            </li>
            <?php endif; ?>
            <?php if ($has_sidebar_perm(102)): ?>
            <li class="nav-item">
                <a href="<?php echo BASE_URL; ?>/pages/ai_reminder/bot_runner.php" class="nav-link <?php echo strpos($current_uri, '/ai_reminder/bot_runner') !== false ? 'active' : ''; ?>">
                    <i class="fab fa-telegram-plane" style="color:#0088cc;"></i>
                    <span class="menu-text">تشغيل البوت</span>
                </a>
            </li>
            <?php endif; ?>
            <?php if ($has_sidebar_perm(87)): ?>
            <li class="nav-item">
                <a href="<?php echo BASE_URL; ?>/pages/patient_portal/dashboard.php" class="nav-link <?php echo strpos($current_uri, '/patient_portal/') !== false ? 'active' : ''; ?>">
                    <i class="fas fa-user-circle"></i>
                    <span class="menu-text">بوابة المريض</span>
                </a>
            </li>
            <?php endif; ?>
            <?php if ($has_sidebar_perm(88)): ?>
            <li class="nav-item">
                <a href="<?php echo BASE_URL; ?>/pages/online_booking/index.php" class="nav-link <?php echo strpos($current_uri, '/online_booking/') !== false ? 'active' : ''; ?>" target="_blank">
                    <i class="fas fa-calendar-plus"></i>
                    <span class="menu-text">طلب موعد</span>
                </a>
            </li>
            <?php endif; ?>
        </ul>
    </nav>
</aside>

<!-- ========== Sidebar: accessible modules for localStorage ========== -->
<script>var sidebarAccessibleModules = <?php echo json_encode($sidebarAccessibleModules); ?>; window.__menuData = sidebarAccessibleModules;</script>

<!-- ========== Sidebar JavaScript ========== -->
<script>
$(document).ready(function() {
    // ---- تخزين الوحدات المتاحة في localStorage ----
    if (typeof sidebarAccessibleModules !== 'undefined' && sidebarAccessibleModules.length > 0) {
        localStorage.setItem('mmc_accessible_modules', JSON.stringify(sidebarAccessibleModules));
    }

    // ---- استعادة آخر وحدة مختارة من localStorage ----
    var lastActiveKey = localStorage.getItem('mmc_active_module_key');
    if (!lastActiveKey) {
        // Fallback: find from current URL
        var cp = window.location.pathname;
        if (sidebarAccessibleModules) {
            sidebarAccessibleModules.forEach(function(m) {
                if (m.route && cp.indexOf(m.route.replace(/^\/?pages\//, '').replace('.php','')) !== -1) {
                    lastActiveKey = m.key;
                }
            });
        }
    }

    // ---- تحديد الوحدة الحالية بدقة من بيانات القائمة (يتعامل مع الروابط المطلقة) ----
    window._mmcNormPath = function(p) {
        p = String(p || '');
        try { p = decodeURIComponent(p); } catch (e) {}
        p = p.split('?')[0].split('#')[0];
        return p.replace(/\\/g, '/').replace(/\/+$/, '').toLowerCase();
    };
    window._mmcBasePath = function() {
        var b = (typeof BASE_URL !== 'undefined') ? String(BASE_URL) : '';
        b = b.replace(/^https?:\/\/[^\/]+/i, '');
        return window._mmcNormPath(b);
    };
    window._mmcCurrentPath = function() {
        var cp = window._mmcNormPath(window.location.pathname);
        var base = window._mmcBasePath();
        if (base && cp.indexOf(base) === 0) cp = cp.slice(base.length) || '/';
        return cp;
    };
    window._mmcRoutePath = function(m) {
        var key = String(m.key || '');
        var r = (m.route && m.route !== '#' && m.route !== '') ? String(m.route) : '';
        if (r) {
            r = r.replace(/^\//, '');
            if (r.indexOf('pages/') === 0) r = r.substring(6);
            return window._mmcNormPath('/pages/' + r);
        }
        if (key.charAt(0) === '*') {
            var c = key.substring(1);
            if (/^https?:\/\//i.test(c)) return '';
            return window._mmcNormPath('/' + c.replace(/^\//, ''));
        }
        if (key && key !== '#') return window._mmcNormPath('/pages/' + key + '/' + key + '.php');
        return '';
    };
    window._mmcFindActiveModule = function() {
        var cp = window._mmcCurrentPath();
        var data = window.__menuData || [];
        var exact = null, fallback = null, fallbackLen = -1;
        data.forEach(function(m) {
            var rp = window._mmcRoutePath(m);
            if (!rp) return;
            if (cp === rp) exact = m;
            else if ((cp.indexOf(rp) === 0 || rp.indexOf(cp) === 0) && rp.length > fallbackLen) {
                fallbackLen = rp.length; fallback = m;
            }
        });
        return exact || fallback;
    };
    window._mmcAncestors = function(mod) {
        var chain = [], data = window.__menuData || [], pid = mod.parent_id, guard = 0;
        while (pid && guard++ < 25) {
            var parent = null;
            for (var i = 0; i < data.length; i++) { if (data[i].id === pid) { parent = data[i]; break; } }
            if (!parent) break;
            chain.push(parent); pid = parent.parent_id;
        }
        return chain;
    };

    // ---- تحديد الرابط النشط، فتح كل الآباء، وتحميل الفروع الكسولة ----
    // إغلاق الفروع يتم عند تحميل الصفحة فقط (_initSidebar) أو عبر معالج الأكورديون عند النقر.
    // لا يُغلق هنا أي فرع، وإلا أُغلق الفرع الذي فتحه المستخدم بنقرة واحدة أثناء تحميله الكسول،
    // فاحتاج النقر مرتين لفتحه.
    window._resetSidebarOpenState = function() {
        $('.sidebar-menu .nav-item[data-module-id]').removeClass('open');
        $('.sidebar-menu .submenu-list').hide().attr('aria-hidden', 'true');
        $('.sidebar-menu .submenu-toggle').attr('aria-expanded', 'false')
            .find('.submenu-icon').removeClass('fa-chevron-up').addClass('fa-chevron-down');
    };

    window._updateActiveSidebar = function() {
        $('.sidebar-menu a.nav-link.active[data-module-id]').not('.submenu-toggle').removeClass('active').removeAttr('aria-current');
        $('.sidebar-menu .nav-item[data-module-id]').removeClass('active');

        var mod = window._mmcFindActiveModule();
        if (!mod) return;

        var chain = window._mmcAncestors(mod);
        chain.forEach(function(parent) {
            var $li = $('.sidebar-menu .nav-item[data-module-id="' + parent.id + '"]');
            if (!$li.length) return;
            var $toggle = $li.find('> .submenu-toggle').first();
            var targetId = $toggle.data('target') || ('submenu-' + parent.id);
            var $target = $('#' + targetId);
            if ($li.attr('data-lazy') === 'true' && $target.children().length === 0 && window._buildSubmenuHTML) {
                var html = window._buildSubmenuHTML(parent.id, 1);
                if (html) { $target.html(html); $li.removeAttr('data-lazy'); }
            }
            if ($target.length) $target.show().attr('aria-hidden', 'false');
            $li.addClass('open');
            $toggle.addClass('active').attr('aria-expanded', 'true')
                .find('.submenu-icon').removeClass('fa-chevron-down').addClass('fa-chevron-up');
        });

        var $link = $('.sidebar-menu a.nav-link[data-module-id="' + mod.id + '"]').first();
        if (!$link.length) $link = $('.sidebar-menu .nav-item[data-module-id="' + mod.id + '"] .submenu-toggle').first();
        if ($link.length) {
            $link.addClass('active').attr('aria-current', 'page');
            $link.closest('li.nav-item').addClass('active');
        }
        localStorage.setItem('mmc_active_module_key', mod.key || '');
        if (chain.length) localStorage.setItem('mmc_expanded_parent', chain[chain.length - 1].id);
    };

    // ---- فتح/طي القوائم الفرعية (مع تحميل بطيء) ----
    $(document).on('click', '.submenu-toggle', function(e) {
        e.preventDefault();
        var $toggle = $(this);
        var targetId = $toggle.data('target');
        var $target = $('#' + targetId);
        var $icon = $toggle.find('.submenu-icon');
        var $parentLi = $toggle.closest('.has-submenu');
        var isLazy = $parentLi.attr('data-lazy') === 'true';

        // If already open, close it
        if ($target.is(':visible')) {
            $target.slideUp(200);
            $icon.removeClass('fa-chevron-up').addClass('fa-chevron-down');
            $parentLi.removeClass('open');
            // Accessibility
            $toggle.attr('aria-expanded', 'false');
            $target.attr('aria-hidden', 'true');
            return;
        }

        // Close ALL other parent modules (accordion mode)
        var $allParents = $('.has-submenu').not($parentLi);
        $allParents.find('.submenu-list').slideUp(200);
        $allParents.find('.submenu-icon').removeClass('fa-chevron-up').addClass('fa-chevron-down');
        $allParents.removeClass('open');

        if (isLazy && $target.children().length === 0) {
            var moduleId = $parentLi.data('module-id');
            var currentLevel = $parentLi.closest('.submenu-list').length;
            
            // Try preloaded data first
            var preloadedHTML = window._buildSubmenuHTML ? window._buildSubmenuHTML(moduleId, currentLevel + 1) : '';
            
            if (preloadedHTML && preloadedHTML.trim().length > 0) {
                $target.html(preloadedHTML).slideDown(200);
                $parentLi.removeAttr('data-lazy');
                $toggle.attr('aria-expanded', 'true');
                $target.attr('aria-hidden', 'false');
                $icon.removeClass('fa-chevron-down').addClass('fa-chevron-up');
                $parentLi.addClass('open');
                window._updateActiveSidebar();
            } else {
                // AJAX fallback
                $target.html('<li class="text-center py-3"><i class="fas fa-spinner fa-spin text-white-50"></i></li>').slideDown(200);
                $icon.removeClass('fa-chevron-down').addClass('fa-chevron-up');
                $parentLi.addClass('open');
                $toggle.attr('aria-expanded', 'true');
                $target.attr('aria-hidden', 'false');
                
                $.ajax({
                    url: '<?php echo BASE_URL; ?>/includes/sidebar_get_children.php',
                    method: 'GET',
                    data: { parent_id: moduleId, level: currentLevel + 1, current_path: window.location.pathname },
                    success: function(html) {
                        $target.html(html);
                        $parentLi.removeAttr('data-lazy');
                        $toggle.attr('aria-expanded', 'true');
                        $target.attr('aria-hidden', 'false');
                        window._updateActiveSidebar();
                    },
                    error: function() {
                        $target.html('<li class="text-center py-3 text-muted">فشل التحميل</li>');
                    }
                });
            }
        } else {
            $target.slideDown(200);
            $icon.removeClass('fa-chevron-down').addClass('fa-chevron-up');
            $parentLi.addClass('open');
            // Accessibility
            $toggle.attr('aria-expanded', 'true');
            $target.attr('aria-hidden', 'false');
        }
    });

    // ---- عند النقر على رابط ابن: حفظ التحديد ولا تطوي الأب ----
    $(document).on('click', '.sidebar-menu a.nav-link[href]:not(.submenu-toggle)', function() {
        var $link = $(this);
        var href = $link.attr('href');
        if (href && href !== '#' && href.indexOf('javascript:') !== 0) {
            // Store the module key before navigating
            var mk = $link.data('module-key');
            if (mk) localStorage.setItem('mmc_active_module_key', mk);
            // Keep the parent expanded in localStorage
            var $submenu = $link.closest('.submenu-list');
            if ($submenu.length) {
                var pid = $submenu.closest('.has-submenu').data('module-id');
                if (pid) localStorage.setItem('mmc_expanded_parent', pid);
            }
            // Don't collapse the parent
            localStorage.setItem('mmc_sidebar_keep_open', '1');
        }
    });

    // ---- عند تحميل الصفحة: استعادة الحالة ----
    // ---- بناء HTML القوائم الفرعية من البيانات المخزنة مسبقاً (دون AJAX) ----
    window._buildSubmenuHTML = function(parentId, level) {
        if (!window.__menuData) return '';
        var children = window.__menuData.filter(function(m) { return m.parent_id === parentId; });
        if (children.length === 0) return '';
        var html = '';
        children.forEach(function(m) {
            var icon = m.icon || 'fas fa-circle';
            if (icon.indexOf('fa-') === 0 && icon.indexOf(' ') === -1) icon = 'fas ' + icon;
            var padding = 'style="padding-right: ' + (20 + (level * 12)) + 'px !important"';
            var __B = '<?php echo BASE_URL; ?>'; var url = m.key === '#' ? '#' : (m.route && m.route !== '#' && m.route !== '' ? __B + '/pages/' + m.route.replace(/^\/?pages\//, '') : (m.key.indexOf('*') === 0 ? (m.key.substring(1).indexOf('/') === 0 ? __B + m.key.substring(1) : m.key.substring(1)) : __B + '/pages/' + m.key + '/' + m.key + '.php'));
            var hasChildren = m.child_count > 0;
            if (hasChildren) {
                html += '<li class="nav-item has-submenu" data-module-id="' + m.id + '" data-lazy="true">';
                html += '<a href="javascript:void(0);" class="nav-link submenu-toggle" data-target="submenu-' + m.id + '" data-module-id="' + m.id + '" data-module-key="' + m.key + '" data-route="' + (m.route || '') + '" ' + padding + '>';
                html += '<i class="' + icon + '"></i>';
                html += '<span class="menu-text">' + m.name + '</span>';
                html += '<i class="fas fa-chevron-down submenu-icon"></i></a>';
                html += '<ul class="submenu-list" id="submenu-' + m.id + '" style="display:none;"></ul></li>';
            } else {
                html += '<li class="nav-item" data-module-id="' + m.id + '">';
                html += '<a href="' + url + '" class="nav-link" data-module-id="' + m.id + '" data-module-key="' + m.key + '" data-route="' + (m.route || '') + '" ' + padding + '>';
                html += '<i class="' + icon + '"></i>';
                html += '<span class="menu-text">' + m.name + '</span></a></li>';
            }
        });
        return html;
    };

    window._initSidebar = function() {
        // عند تحميل الصفحة: لا يبقى مفتوحًا إلا فرع الوحدة الحالية
        window._resetSidebarOpenState();
        // تحديد الوحدة الحالية من المسار + فتح سلسلة الآباء (بما فيها الفروع الكسولة)
        window._updateActiveSidebar();

        // إن لم تُحدد وحدة من المسار، افتح آخر فرع كان مفتوحًا كحل احتياطي
        if (!window._mmcFindActiveModule()) {
            var expandedParent = localStorage.getItem('mmc_expanded_parent');
            if (expandedParent) {
                var $parentLi = $('.sidebar-menu .nav-item[data-module-id="' + expandedParent + '"]');
                if ($parentLi.length && !$parentLi.hasClass('open')) {
                    var $toggle = $parentLi.find('> .submenu-toggle').first();
                    if ($toggle.length) {
                        var targetId = $toggle.data('target') || ('submenu-' + expandedParent);
                        var $target = $('#' + targetId);
                        if ($parentLi.attr('data-lazy') === 'true') {
                            setTimeout(function() { $toggle.trigger('click'); }, 200);
                        } else if ($target.length && !$target.is(':visible')) {
                            $target.slideDown(200).attr('aria-hidden', 'false');
                            $toggle.find('.submenu-icon').removeClass('fa-chevron-down').addClass('fa-chevron-up');
                            $parentLi.addClass('open');
                        }
                    }
                }
            }
        }
    };

    window._initSidebar();

    // ---- سحب وإفلات لترتيب الوحدات الرئيسية ----
    $('#sidebar-menu').sortable({
        items: '> li.nav-item',
        handle: '.nav-link',
        axis: 'y',
        placeholder: 'sort-placeholder',
        tolerance: 'pointer',
        start: function(e, ui) {
            ui.placeholder.css({ visibility: 'visible', border: '2px dashed rgba(255,255,255,0.3)', background: 'rgba(255,255,255,0.05)' });
            ui.item.find('.submenu-list').hide();
        },
        stop: function(e, ui) {
            ui.item.find('.submenu-list').show();
            saveSidebarOrder();
        }
    }).disableSelection();

    function saveSidebarOrder() {
        var order = [];
        $('#sidebar-menu > li.nav-item').each(function() {
            var id = $(this).data('module-id');
            if (id) order.push(id);
        });
        if (order.length === 0) return;
        $.ajax({
            url: '<?php echo BASE_URL; ?>/includes/sidebar.php?action=save_sidebar_order',
            type: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({ order: order }),
            success: function(resp) {
                if (!resp.success) console.error('Failed to save sidebar order');
            },
            error: function() { console.error('Failed to save sidebar order'); }
        });
    }

    // Auto-expand payroll parent (84) if on payroll/salaries pages
    (function() {
        var cp = window.location.pathname;
        if (cp.indexOf('/payroll/') !== -1 || cp.indexOf('/salaries/') !== -1) {
            var $p = $('[data-module-id="84"]');
            if ($p.length && $p.attr('data-lazy') === 'true') {
                setTimeout(function() { $p.find('.submenu-toggle').trigger('click'); }, 150);
            }
        }
    })();

    // استعادة حالة القائمة المنطبقة
    if (localStorage.getItem('sidebarCollapsed') === 'true') {
        $('body').addClass('sidebar-collapsed');
        $('#toggleIcon').removeClass('fa-chevron-right').addClass('fa-chevron-left');
    }
});
</script>
