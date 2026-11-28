<?php
$db = Database::getInstance();
$currentModule = $currentModule ?? explode('/', $_GET['url'] ?? 'dashboard')[0];

// Handle AJAX sidebar reorder
if (isPost() && ($_POST['action'] ?? '') === 'sidebar_reorder') {
    header('Content-Type: application/json; charset=utf-8');
    $uid = Session::getUserId();
    $order = $_POST['order'] ?? [];
    if ($uid && is_array($order)) {
        $db->execute("DELETE FROM user_module_order WHERE UserID = :uid", ['uid' => $uid]);
        foreach ($order as $i => $mid) {
            $mid = (int)$mid;
            if ($mid > 0) {
                $db->insert(
                    "INSERT INTO user_module_order (UserID, ModuleID, SortOrder) VALUES (:uid, :mid, :so)
                     ON DUPLICATE KEY UPDATE SortOrder = :so2",
                    ['uid' => $uid, 'mid' => $mid, 'so' => $i, 'so2' => $i]
                );
            }
        }
        echo json_encode(['success' => true]);
    } else {
        echo json_encode(['success' => false]);
    }
    exit;
}
$isAdmin = Session::isAdmin();
$userFullName = Session::getFullName();
$userRole = Session::getRole();

$roleLabels = [
    'admin'        => 'مدير النظام',
    'doctor'       => 'طبيب',
    'receptionist' => 'موظف استقبال',
    'accountant'   => 'محاسب',
    'technician'   => 'فني أشعة',
    'nurse'        => 'ممرض',
    'secretary'    => 'سكرتير',
];
$roleLabel = $roleLabels[$userRole] ?? $userRole;
?>
<style>
/* ── Modern Sidebar Design ── */
.sidebar {
    width:270px; min-width:270px;
    background: linear-gradient(180deg, #0f172a 0%, #1e293b 100%);
    color:#e2e8f0;
    position:fixed; top:0; right:0; bottom:0; z-index:1040;
    display:flex; flex-direction:column;
    overflow-y:auto; overflow-x:hidden;
    transition:right 0.3s ease;
    border-left:1px solid rgba(255,255,255,0.05);
}
.sidebar::-webkit-scrollbar { width:3px; }
.sidebar::-webkit-scrollbar-thumb { background:rgba(255,255,255,0.1); border-radius:3px; }

/* Header */
.sidebar-header {
    display:flex; align-items:center; justify-content:space-between;
    padding:16px 18px; border-bottom:1px solid rgba(255,255,255,0.06);
}
.sidebar-brand { display:flex; align-items:center; gap:10px; color:#fff; font-size:16px; font-weight:700; text-decoration:none; }
.sidebar-brand:hover { color:#fff; }
.sidebar-brand .brand-icon { width:36px; height:36px; border-radius:10px; background:linear-gradient(135deg,#1a73e8,#4285f4); display:flex; align-items:center; justify-content:center; font-size:18px; box-shadow:0 2px 8px rgba(26,115,232,0.3); }
.sidebar-brand .brand-text { font-size:15px; letter-spacing:-0.3px; }
.brand-version { font-size:10px; color:#475569; display:block; margin-top:-2px; font-weight:400; }
.sidebar-close { background:none; border:none; color:#64748b; font-size:18px; cursor:pointer; display:none; padding:4px; border-radius:6px; }
.sidebar-close:hover { color:#fff; background:rgba(255,255,255,0.1); }

/* User Section */
.sidebar-user {
    display:flex; align-items:center; gap:12px;
    padding:14px 18px;
    border-bottom:1px solid rgba(255,255,255,0.06);
    background:rgba(255,255,255,0.02);
}
.user-avatar {
    width:40px; height:40px; border-radius:12px;
    background:linear-gradient(135deg,#1a73e8,#4285f4);
    color:#fff; display:flex; align-items:center; justify-content:center;
    font-weight:700; font-size:16px; flex-shrink:0;
    box-shadow:0 2px 6px rgba(26,115,232,0.25);
}
.user-info { overflow:hidden; flex:1; }
.user-name { font-weight:600; font-size:13px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; color:#f1f5f9; }
.user-role { font-size:11px; color:#64748b; margin-top:1px; display:flex; align-items:center; gap:4px; }
.user-role .role-dot { width:6px; height:6px; border-radius:50%; background:#22c55e; display:inline-block; }

/* Navigation */
.sidebar-nav { flex:1; padding:8px 0; }
.nav-list { list-style:none; padding:0; margin:0; }
.sidebar-section-label {
    padding:16px 18px 4px; font-size:10px; font-weight:700; color:#475569;
    text-transform:uppercase; letter-spacing:0.08em;
}

/* Nav Items */
.nav-item { margin:1px 8px; border-radius:10px; transition:background 0.2s; }
.nav-link {
    display:flex; align-items:center; gap:10px; padding:9px 14px;
    color:#94a3b8; text-decoration:none; font-size:13px; font-weight:500;
    border-radius:10px; transition:all 0.2s ease; position:relative;
}
.nav-link:hover {
    background:rgba(255,255,255,0.06); color:#e2e8f0;
}
.nav-link.active {
    background:linear-gradient(135deg, rgba(26,115,232,0.2), rgba(26,115,232,0.08));
    color:#fff; font-weight:600;
    box-shadow:inset 3px 0 0 #1a73e8;
}
.nav-link.active::before {
    content:''; position:absolute; right:-8px; top:50%; transform:translateY(-50%);
    width:4px; height:20px; border-radius:0 4px 4px 0; background:#1a73e8;
}
.nav-link i { width:20px; text-align:center; font-size:15px; flex-shrink:0; }
.nav-link .nav-icon-bg {
    width:28px; height:28px; border-radius:8px; display:flex; align-items:center; justify-content:center;
    font-size:13px; flex-shrink:0; transition:all 0.2s;
}
.nav-link:hover .nav-icon-bg { transform:scale(1.05); }
.nav-link.active .nav-icon-bg { background:rgba(26,115,232,0.3) !important; color:#60a5fa !important; }
.nav-link .nav-text { flex:1; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }

/* Submenu */
.nav-item.has-submenu > .nav-link.parent::after {
    content:'\f054'; font-family:'Font Awesome 6 Free'; font-weight:900;
    font-size:9px; opacity:0.4; transition:transform 0.3s ease, opacity 0.2s;
}
.nav-item.has-submenu > .nav-link.parent:hover::after { opacity:0.7; }
.nav-item.has-submenu > .nav-link.parent[aria-expanded="true"]::after { transform:rotate(90deg); opacity:0.8; }
.submenu {
    list-style:none; padding:0; margin:0;
    max-height:0; overflow:hidden;
    transition:max-height 0.35s ease;
}
.submenu.show { max-height:600px; }
.submenu .nav-link {
    padding:7px 14px 7px 52px; font-size:12px; font-weight:400;
    color:#64748b; border-radius:0;
}
.submenu .nav-link:hover { color:#cbd5e1; background:rgba(255,255,255,0.04); }
.submenu .nav-link.active { color:#93c5fd; font-weight:600; background:rgba(26,115,232,0.12); box-shadow:none; }
.submenu .nav-link.active::before { display:none; }

/* Drag Handle */
.sidebar-drag-handle { font-size:10px; color:#475569; cursor:grab; opacity:0; transition:opacity 0.2s; margin-left:2px; }
.nav-item:hover .sidebar-drag-handle { opacity:0.5; }
.sidebar-drag-handle:hover { opacity:1 !important; color:#94a3b8; }
.nav-list li.nav-item.dragging { opacity:0.3; }
.nav-list li.nav-item.drag-over { border-top:2px solid #1a73e8; margin-top:-1px; }

/* Footer */
.sidebar-footer {
    border-top:1px solid rgba(255,255,255,0.06);
    padding:6px 0; background:rgba(0,0,0,0.1);
}
.sidebar-footer .nav-link {
    padding:8px 16px; font-size:12px; color:#64748b; border-radius:0;
}
.sidebar-footer .nav-link:hover { background:rgba(255,255,255,0.04); }
.logout-link:hover { color:#fca5a5 !important; background:rgba(239,68,68,0.12) !important; }
.logout-link i { color:#ef4444; }

/* Overlay */
.sidebar-overlay { position:fixed; top:0; right:0; bottom:0; left:0; background:rgba(0,0,0,0.4); z-index:1035; display:none; backdrop-filter:blur(2px); }
.sidebar-overlay.show { display:block; }

/* Mobile */
@media (max-width: 991.98px) {
    .sidebar { right:-290px; left:auto; width:280px; min-width:280px; }
    .sidebar.show { right:0; }
    .sidebar-close { display:block; }
    .content-wrapper { margin-right:0 !important; }
}
@media (min-width: 992px) {
    .content-wrapper { margin-right:270px; }
}
</style>

<aside class="sidebar" id="sidebar">
    <div class="sidebar-header">
        <a href="<?= url('dashboard') ?>" class="sidebar-brand">
            <span class="brand-icon"><i class="fas fa-x-ray"></i></span>
            <span class="brand-text">المركز الطبي</span>
        </a>
        <button class="sidebar-close d-lg-none" onclick="toggleSidebar()">
            <i class="fas fa-times"></i>
        </button>
    </div>

    <div class="sidebar-user">
        <div class="user-avatar">
            <?= mb_substr($userFullName, 0, 1) ?>
        </div>
        <div class="user-info">
            <div class="user-name"><?= e($userFullName) ?></div>
            <div class="user-role"><span class="role-dot"></span> <?= e($roleLabel) ?></div>
        </div>
    </div>

    <nav class="sidebar-nav">
        <div class="sidebar-section-label">القائمة الرئيسية</div>
        <ul class="nav-list" id="sidebarNavList">
            <?php
            // Fetch all active modules from DB
            $allMods = $db->fetchAll(
                "SELECT m.ModuleID, m.ParentID, m.ModuleKey, m.DisplayNameAr, m.Icon, m.Route, m.SortOrder
                 FROM Modules m
                 WHERE m.IsActive = 1
                 ORDER BY m.SortOrder ASC, m.DisplayNameAr ASC"
            );

            // Build parent/child tree filtered by permissions
            $parents = [];
            $children = [];
            foreach ($allMods as $m) {
                $key = $m['ModuleKey'];
                if (empty($m['ParentID'])) {
                    if (canView($key) || canViewAnyChild($key)) {
                        $parents[$m['ModuleID']] = $m;
                    }
                } else {
                    if (canView($key)) {
                        $children[$m['ParentID']][] = $m;
                    }
                }
            }

            // Apply user-specific module ordering
            $uid = Session::getUserId();
            if ($uid) {
                $userModOrder = $db->fetchAll(
                    "SELECT ModuleID, SortOrder FROM user_module_order WHERE UserID = :uid ORDER BY SortOrder ASC",
                    ['uid' => $uid]
                );
                if (!empty($userModOrder)) {
                    $orderMap = [];
                    foreach ($userModOrder as $o) {
                        $orderMap[$o['ModuleID']] = (int)$o['SortOrder'];
                    }
                    uksort($parents, function($a, $b) use ($orderMap) {
                        $oa = $orderMap[$a] ?? 999;
                        $ob = $orderMap[$b] ?? 999;
                        if ($oa === $ob) return $a - $b;
                        return $oa - $ob;
                    });
                }
            }

            $currentUrl = $_GET['url'] ?? 'dashboard';
            $currentParts = explode('/', $currentUrl);
            $currentModule = $currentParts[0];
            $currentAction = $currentParts[1] ?? '';

            function isActive($moduleKey, $route, $currentUrl, $currentModule, $currentAction) {
                if (!empty($route) && $route === $currentUrl) return true;
                if (!empty($route) && strpos($currentUrl, $route . '/') === 0) return true;
                if ($moduleKey === $currentModule) return true;
                return false;
            }

            function isParentActive($children, $currentUrl, $currentModule) {
                foreach ($children as $c) {
                    $route = $c['Route'] ?? '';
                    if (!empty($route) && ($route === $currentUrl || strpos($currentUrl, $route . '/') === 0)) return true;
                    if ($c['ModuleKey'] === $currentModule) return true;
                }
                return false;
            }

            foreach ($parents as $p):
                $pKey = $p['ModuleKey'];
                $pChildren = $children[$p['ModuleID']] ?? [];
                $hasChildren = !empty($pChildren);
                $pActive = isActive($pKey, $p['Route'] ?? '', $currentUrl, $currentModule, $currentAction);
                $childActive = $hasChildren && isParentActive($pChildren, $currentUrl, $currentModule);
                $anyActive = $pActive || $childActive;
                $icon = $p['Icon'] ?: 'fas fa-circle';
            ?>
            <li class="nav-item <?= $hasChildren ? 'has-submenu' : '' ?>" data-module-id="<?= $p['ModuleID'] ?>">
                <a href="<?= $hasChildren ? '#' : url($p['Route'] ?? $pKey) ?>"
                   class="nav-link parent <?= $anyActive ? 'active' : '' ?>"
                   <?= $hasChildren ? 'onclick="toggleSubmenu(this); return false;" aria-expanded="' . ($childActive ? 'true' : 'false') . '"' : '' ?>>
                    <i class="sidebar-drag-handle fas fa-grip-vertical"></i>
                    <span class="nav-icon-bg" style="background:<?= $anyActive ? 'rgba(26,115,232,0.2)' : 'rgba(255,255,255,0.05)' ?>;color:<?= $anyActive ? '#60a5fa' : '#64748b' ?>;">
                        <i class="<?= e($icon) ?>"></i>
                    </span>
                    <span class="nav-text"><?= e($p['DisplayNameAr']) ?></span>
                    <i class="fas fa-chevron-down" style="margin-right:auto;font-size:9px;opacity:0.4;transition:transform 0.3s;"></i>
                </a>
                <?php if ($hasChildren): ?>
                <ul class="submenu <?= $childActive ? 'show' : '' ?>">
                    <?php foreach ($pChildren as $c):
                        $cRoute = $c['Route'] ?? $c['ModuleKey'];
                        $cActive = isActive($c['ModuleKey'], $c['Route'] ?? '', $currentUrl, $currentModule, $currentAction);
                    ?>
                    <li>
                        <a href="<?= url($cRoute) ?>" class="nav-link <?= $cActive ? 'active' : '' ?>">
                            <i class="<?= e($c['Icon'] ?: 'fas fa-circle') ?>" style="width:14px;font-size:10px;opacity:0.6;"></i>
                            <span class="nav-text"><?= e($c['DisplayNameAr']) ?></span>
                        </a>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <?php endif; ?>
            </li>
            <?php endforeach; ?>
        </ul>
    </nav>

    <div class="sidebar-footer">
        <a href="<?= url('auth/logout') ?>" class="nav-link logout-link" onclick="return confirm('هل أنت متأكد من تسجيل الخروج؟')">
            <i class="fas fa-sign-out-alt fa-fw"></i>
            <span>تسجيل الخروج</span>
        </a>
    </div>
</aside>

<div class="sidebar-overlay" id="sidebarOverlay" onclick="toggleSidebar()"></div>

<script>
(function() {
    var navList = document.getElementById('sidebarNavList');
    if (!navList) return;

    var dragSrcEl = null;
    var currentUserId = <?= (int)Session::getUserId() ?>;

    function saveOrder() {
        if (!currentUserId) return;
        var items = navList.querySelectorAll(':scope > li.nav-item');
        var order = [];
        items.forEach(function(li) {
            var mid = li.getAttribute('data-module-id');
            if (mid) order.push(mid);
        });
        var formData = new FormData();
        formData.append('action', 'sidebar_reorder');
        order.forEach(function(id) { formData.append('order[]', id); });
        fetch('<?= url($_GET['url'] ?? 'dashboard') ?>', {
            method: 'POST',
            body: formData,
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).catch(function() {});
    }

    navList.addEventListener('dragstart', function(e) {
        var li = e.target.closest('li.nav-item');
        if (!li || !e.target.closest('.sidebar-drag-handle')) return;
        dragSrcEl = li;
        li.classList.add('dragging');
        e.dataTransfer.effectAllowed = 'move';
        e.dataTransfer.setData('text/plain', '');
    });

    navList.addEventListener('dragend', function() {
        if (dragSrcEl) dragSrcEl.classList.remove('dragging');
        navList.querySelectorAll('li.nav-item').forEach(function(li) { li.classList.remove('drag-over'); });
    });

    navList.addEventListener('dragover', function(e) {
        if (!dragSrcEl) return;
        e.preventDefault();
        var target = e.target.closest('li.nav-item');
        if (target && target !== dragSrcEl) target.classList.add('drag-over');
    });

    navList.addEventListener('dragleave', function(e) {
        var target = e.target.closest('li.nav-item');
        if (target) target.classList.remove('drag-over');
    });

    navList.addEventListener('drop', function(e) {
        e.preventDefault();
        if (!dragSrcEl) return;
        var target = e.target.closest('li.nav-item');
        if (!target || target === dragSrcEl) {
            navList.querySelectorAll('li.nav-item').forEach(function(li) { li.classList.remove('drag-over'); });
            return;
        }
        var rect = target.getBoundingClientRect();
        if (e.clientY < rect.top + rect.height / 2) {
            navList.insertBefore(dragSrcEl, target);
        } else {
            navList.insertBefore(dragSrcEl, target.nextSibling);
        }
        navList.querySelectorAll('li.nav-item').forEach(function(li) { li.classList.remove('drag-over'); });
        dragSrcEl.classList.remove('dragging');
        dragSrcEl = null;
        saveOrder();
    });

    // Make drag handles draggable
    navList.querySelectorAll('.sidebar-drag-handle').forEach(function(h) { h.setAttribute('draggable', 'true'); });
})();
</script>

<div class="content-wrapper">
    <header class="topbar" id="topbar">
        <div class="d-flex align-items-center">
            <button class="sidebar-toggle d-lg-none" onclick="toggleSidebar()">
                <i class="fas fa-bars"></i>
            </button>
            <div class="page-title-mobile d-md-none">
                <span><?= e($pageTitle ?? APP_NAME) ?></span>
            </div>
        </div>

        <div class="topbar-actions">
            <div class="dropdown">
                <button class="btn btn-light btn-sm dropdown-toggle" type="button" data-bs-toggle="dropdown">
                    <i class="fas fa-user-circle ms-1"></i> <?= e($userFullName) ?>
                </button>
                <ul class="dropdown-menu dropdown-menu-end">
                    <li><a class="dropdown-item" href="<?= url('auth/profile') ?>"><i class="fas fa-user ms-2"></i> الملف الشخصي</a></li>
                    <li><hr class="dropdown-divider"></li>
                    <li><a class="dropdown-item text-danger" href="<?= url('auth/logout') ?>"><i class="fas fa-sign-out-alt ms-2"></i> تسجيل الخروج</a></li>
                </ul>
            </div>
        </div>
    </header>

    <main class="main-container">
