<?php
// pages/settings/telegram_commands.php
require_once '../../config/config.php';

if (!isset($_SESSION['user_id'])) {
    echo "<script>window.location.href = '../../auth/login.php';</script>";
    exit;
}
if (!hasPermission('telegram_commands', 'manage') && !hasPermission('telegram_commands', 'allow_view')) {
    echo "<script>window.location.href = '../../unauthorized.php';</script>";
    exit;
}

$canManage = hasPermission('telegram_commands', 'manage');
$csrf = $_SESSION['csrf_token'] ?? '';

// =====================================================
// POST handlers
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canManage) {
        showMessage('error', 'ليس لديك صلاحية للتعديل');
        echo "<script>window.location.href = 'telegram_commands.php';</script>";
        exit;
    }

    $data = cleanInput($_POST);
    $op = $data['op'] ?? '';

    try {
        if ($op === 'save') {
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            $commandKey = trim($data['command_key'] ?? '');
            $labelAr = trim($data['label_ar'] ?? '');
            $callbackData = trim($data['callback_data'] ?? '');
            $roleType = strtoupper(trim($data['role_type'] ?? 'ALL'));
            $sortOrder = (int)($data['sort_order'] ?? 0);
            $parentKey = trim($data['parent_key'] ?? '') ?: null;
            $isActive = isset($data['is_active']) ? 1 : 0;

            if ($commandKey === '' || $labelAr === '' || $callbackData === '') {
                throw new Exception('يرجى تعبئة الحقول الإلزامية (المفتاح، النص، البيانات)');
            }
            if (!in_array($roleType, ['PATIENT', 'MEDICAL', 'EMPLOYEE', 'ALL', 'ACCOUNTANT'], true)) {
                $roleType = 'ALL';
            }

            if ($id > 0) {
                $chk = $pdo->prepare("SELECT id FROM telegram_commands WHERE command_key = ? AND id <> ?");
                $chk->execute([$commandKey, $id]);
                if ($chk->fetch()) throw new Exception("المفتاح {$commandKey} مستخدم مسبقاً");

                $stmt = $pdo->prepare("UPDATE telegram_commands SET command_key=?, parent_key=?, label_ar=?, role_type=?, sort_order=?, callback_data=?, is_active=? WHERE id=?");
                $stmt->execute([$commandKey, $parentKey, $labelAr, $roleType, $sortOrder, $callbackData, $isActive, $id]);
                showMessage('success', "تم تحديث الأمر {$commandKey}");
            } else {
                $chk = $pdo->prepare("SELECT id FROM telegram_commands WHERE command_key = ?");
                $chk->execute([$commandKey]);
                if ($chk->fetch()) throw new Exception("المفتاح {$commandKey} مستخدم مسبقاً");

                $stmt = $pdo->prepare("INSERT INTO telegram_commands (command_key, parent_key, label_ar, role_type, sort_order, callback_data, is_active, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())");
                $stmt->execute([$commandKey, $parentKey, $labelAr, $roleType, $sortOrder, $callbackData, $isActive]);
                showMessage('success', "تمت إضافة الأمر {$commandKey}");
            }
        } elseif ($op === 'delete') {
            $id = (int)($data['id'] ?? 0);
            if ($id <= 0) throw new Exception('معرّف غير صالح');

            // check for children
            $parentKey = $pdo->prepare("SELECT command_key FROM telegram_commands WHERE id = ?");
            $parentKey->execute([$id]);
            $pk = $parentKey->fetchColumn();
            if ($pk) {
                $chk = $pdo->prepare("SELECT COUNT(*) FROM telegram_commands WHERE parent_key = ?");
                $chk->execute([$pk]);
                if ($chk->fetchColumn() > 0) {
                    throw new Exception('لا يمكن حذف أمر له أبناء. احذف الأبناء أولاً.');
                }
            }

            $stmt = $pdo->prepare("DELETE FROM telegram_commands WHERE id = ?");
            $stmt->execute([$id]);
            showMessage('success', 'تم الحذف بنجاح');
        } elseif ($op === 'toggle') {
            $id = (int)($data['id'] ?? 0);
            $current = $pdo->prepare("SELECT is_active FROM telegram_commands WHERE id = ?");
            $current->execute([$id]);
            $val = $current->fetchColumn();
            if ($val === false) throw new Exception('الأمر غير موجود');
            $new = $val ? 0 : 1;
            $stmt = $pdo->prepare("UPDATE telegram_commands SET is_active = ? WHERE id = ?");
            $stmt->execute([$new, $id]);
            showMessage('success', $new ? 'تم التفعيل' : 'تم التعطيل');
        } elseif ($op === 'reorder') {
            $id = (int)($data['id'] ?? 0);
            $direction = $data['direction'] ?? '';
            if (!in_array($direction, ['up', 'down'], true)) throw new Exception('اتجاه غير صالح');

            $cmd = $pdo->prepare("SELECT id, sort_order, parent_key FROM telegram_commands WHERE id = ?");
            $cmd->execute([$id]);
            $current = $cmd->fetch(PDO::FETCH_ASSOC);
            if (!$current) throw new Exception('الأمر غير موجود');

            $groupCond = $current['parent_key']
                ? "parent_key = " . $pdo->quote($current['parent_key'])
                : "parent_key IS NULL";

            if ($direction === 'up') {
                $opStr = '<';
                $order = 'DESC';
            } else {
                $opStr = '>';
                $order = 'ASC';
            }

            $swap = $pdo->prepare("SELECT id, sort_order FROM telegram_commands WHERE {$groupCond} AND sort_order {$opStr} ? ORDER BY sort_order {$order} LIMIT 1");
            $swap->execute([$current['sort_order']]);
            $target = $swap->fetch(PDO::FETCH_ASSOC);

            if ($target) {
                $pdo->prepare("UPDATE telegram_commands SET sort_order = ? WHERE id = ?")->execute([$target['sort_order'], $current['id']]);
                $pdo->prepare("UPDATE telegram_commands SET sort_order = ? WHERE id = ?")->execute([$current['sort_order'], $target['id']]);
                showMessage('success', 'تم تعديل الترتيب');
            } else {
                showMessage('info', 'الأمر في أقصى الحدود');
            }
        } else {
            throw new Exception('إجراء غير معروف');
        }
    } catch (Exception $e) {
        showMessage('error', 'خطأ: ' . $e->getMessage());
    }

    echo "<script>window.location.href = 'telegram_commands.php';</script>";
    exit;
}

// =====================================================
// Fetch & build tree
// =====================================================
$stmt = $pdo->query("
    SELECT t1.*,
           (SELECT COUNT(*) FROM telegram_commands t2 WHERE t2.parent_key = t1.command_key) as child_count
    FROM telegram_commands t1
    ORDER BY t1.role_type, t1.sort_order, t1.id
");
$allCommands = $stmt->fetchAll(PDO::FETCH_ASSOC);

$childrenMap = [];
$roots = [];
foreach ($allCommands as $c) {
    if (empty($c['parent_key'])) {
        $roots[$c['command_key']] = $c;
    } else {
        $childrenMap[$c['parent_key']][] = $c;
    }
}

$displayRows = [];
foreach ($allCommands as $c) {
    if (!empty($c['parent_key'])) continue;
    $displayRows[] = ['depth' => 0, 'data' => $c];
    if (isset($childrenMap[$c['command_key']])) {
        foreach ($childrenMap[$c['command_key']] as $child) {
            $displayRows[] = ['depth' => 1, 'data' => $child];
        }
    }
}

// orphans
foreach ($childrenMap as $pk => $children) {
    if (!isset($roots[$pk])) {
        foreach ($children as $child) {
            $found = false;
            foreach ($displayRows as $dr) {
                if ($dr['data']['id'] === $child['id']) { $found = true; break; }
            }
            if (!$found) $displayRows[] = ['depth' => 0, 'data' => $child, 'orphan' => true];
        }
    }
}

// Stats
$total = count($allCommands);
$activeCount = count(array_filter($allCommands, fn($c) => $c['is_active']));
$inactiveCount = $total - $activeCount;
$roleStats = [];
foreach ($allCommands as $c) {
    $rt = $c['role_type'];
    if (!isset($roleStats[$rt])) $roleStats[$rt] = ['total' => 0, 'active' => 0];
    $roleStats[$rt]['total']++;
    if ($c['is_active']) $roleStats[$rt]['active']++;
}

$roleLabels = [
    'PATIENT'    => ['label' => 'المريض',   'icon' => 'fas fa-user',        'color' => '#0d6efd'],
    'MEDICAL'    => ['label' => 'طبي',       'icon' => 'fas fa-stethoscope', 'color' => '#198754'],
    'EMPLOYEE'   => ['label' => 'موظف',      'icon' => 'fas fa-user-tie',    'color' => '#fd7e14'],
    'ACCOUNTANT' => ['label' => 'محاسب',     'icon' => 'fas fa-calculator',  'color' => '#6f42c1'],
    'ALL'        => ['label' => 'الكل',       'icon' => 'fas fa-globe',       'color' => '#6c757d'],
];

$cmdMap = array_column($allCommands, 'label_ar', 'command_key');

include '../../includes/header.php';
?>

<style>
:root {
    --cmd-primary: #0088cc;
    --cmd-primary-light: #e6f4fa;
}
.role-badge {
    display: inline-flex;
    align-items: center;
    gap: 0.35rem;
    font-size: 0.7rem;
    font-weight: 600;
    padding: 0.2rem 0.6rem;
    border-radius: 100px;
    letter-spacing: 0.01em;
}
.stat-card-mini {
    border: none;
    border-radius: 0.75rem;
    padding: 0.85rem;
    transition: all 0.2s ease;
    position: relative;
    overflow: hidden;
}
.stat-card-mini:hover {
    transform: translateY(-3px);
    box-shadow: 0 8px 24px rgba(0,0,0,0.10);
}
.stat-card-mini .stat-icon-bg {
    position: absolute;
    left: -0.5rem;
    top: -0.5rem;
    font-size: 3.6rem;
    opacity: 0.08;
}
.cmd-item {
    border: 1px solid var(--card-border, #e9ecef);
    border-radius: 0.75rem;
    background: var(--card-bg, #fff);
    transition: all 0.2s ease;
    position: relative;
}
.cmd-item:hover {
    border-color: var(--cmd-primary);
    box-shadow: 0 4px 16px rgba(0,136,204,0.08);
}
.cmd-item.child-item {
    margin-right: 2.2rem;
}
.cmd-item.child-item::before {
    content: '';
    position: absolute;
    right: -1.4rem;
    top: 50%;
    width: 1rem;
    height: 1px;
    border-top: 2px dashed var(--card-border, #d0d5dd);
}
.cmd-item .tree-dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    display: inline-block;
    flex-shrink: 0;
    margin-left: 0.5rem;
}
.cmd-item .cmd-key {
    font-family: 'SF Mono', 'Cascadia Code', monospace;
    font-size: 0.75rem;
    color: var(--text-muted);
    background: var(--light, #f8f9fa);
    padding: 0.1rem 0.5rem;
    border-radius: 4px;
    direction: ltr;
    display: inline-block;
}
.cmd-item .cmd-callback {
    font-family: 'SF Mono', 'Cascadia Code', monospace;
    font-size: 0.72rem;
    color: var(--cmd-primary);
    background: var(--cmd-primary-light, #e6f4fa);
    padding: 0.1rem 0.5rem;
    border-radius: 4px;
    direction: ltr;
    display: inline-block;
}
.cmd-item .cmd-actions {
    display: flex;
    align-items: center;
    gap: 0.2rem;
}
.cmd-item .cmd-actions .btn-icon {
    width: 32px;
    height: 32px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border-radius: 8px;
    border: none;
    background: transparent;
    color: var(--text-muted);
    transition: all 0.15s ease;
    font-size: 0.8rem;
    cursor: pointer;
}
.cmd-item .cmd-actions .btn-icon:hover {
    background: var(--light, #f0f0f0);
    color: #333;
}
.cmd-item .cmd-actions .btn-icon.danger:hover {
    background: #fee2e2;
    color: #dc2626;
}
.cmd-item .cmd-actions .btn-icon.primary:hover {
    background: var(--cmd-primary-light);
    color: var(--cmd-primary);
}
.cmd-item .cmd-status-dot {
    width: 10px;
    height: 10px;
    border-radius: 50%;
    display: inline-block;
    flex-shrink: 0;
    transition: all 0.3s ease;
}
.cmd-item .cmd-status-dot.active {
    background: #22c55e;
    box-shadow: 0 0 8px rgba(34,197,94,0.35);
}
.cmd-item .cmd-status-dot.inactive {
    background: #d1d5db;
}
.filter-pill {
    cursor: pointer;
    padding: 0.35rem 0.85rem;
    border-radius: 100px;
    font-size: 0.8rem;
    font-weight: 500;
    transition: all 0.2s ease;
    border: 1.5px solid transparent;
    user-select: none;
    display: inline-flex;
    align-items: center;
    gap: 0.3rem;
}
.filter-pill:hover {
    background: var(--light, #f3f4f6);
    border-color: #e5e7eb;
}
.filter-pill.active {
    background: var(--cmd-primary-light);
    border-color: var(--cmd-primary);
    color: var(--cmd-primary);
    font-weight: 600;
}
.filter-pill .pill-count {
    font-size: 0.65rem;
    background: rgba(0,0,0,0.06);
    padding: 0.05rem 0.4rem;
    border-radius: 100px;
    min-width: 1rem;
    text-align: center;
}
.cmd-empty-state {
    text-align: center;
    padding: 3rem 1.5rem;
}
.cmd-empty-state i {
    font-size: 3rem;
    color: #d1d5db;
    margin-bottom: 1rem;
}
.cmd-empty-state h6 {
    color: #9ca3af;
    font-weight: 500;
}
.cmd-search-wrapper {
    position: relative;
}
.cmd-search-wrapper input {
    padding-right: 2rem;
    border-radius: 100px;
    border: 1.5px solid var(--card-border, #e5e7eb);
    background: var(--card-bg, #fff);
    font-size: 0.82rem;
    transition: all 0.2s ease;
}
.cmd-search-wrapper input:focus {
    border-color: var(--cmd-primary);
    box-shadow: 0 0 0 3px rgba(0,136,204,0.12);
}
.cmd-search-wrapper .search-icon {
    position: absolute;
    right: 0.65rem;
    top: 50%;
    transform: translateY(-50%);
    color: #adb5bd;
    font-size: 0.75rem;
    pointer-events: none;
}
.cmd-children-group {
    display: flex;
    flex-direction: column;
    gap: 0.4rem;
}
.cmd-children-group .child-connector {
    position: relative;
}
.sort-order-badge {
    font-size: 0.65rem;
    font-weight: 600;
    color: var(--text-muted);
    background: var(--light, #f3f4f6);
    padding: 0.1rem 0.4rem;
    border-radius: 4px;
    display: inline-flex;
    align-items: center;
    gap: 0.2rem;
}
.cmd-item-fade-in {
    animation: cmdFadeIn 0.3s ease forwards;
}
@keyframes cmdFadeIn {
    from { opacity: 0; transform: translateY(8px); }
    to { opacity: 1; transform: translateY(0); }
}
</style>

<div class="container-fluid" dir="rtl">
    <div class="dashboard-content mt-4">
        <div class="container-fluid">
            <?php displayFlashMessage(); ?>

            <!-- Header -->
            <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                <div>
                    <h4 class="mb-0 fw-bold" style="color: var(--cmd-primary);">
                        <i class="fab fa-telegram-plane ms-2"></i>قائمة أوامر البوت
                    </h4>
                    <small class="text-muted">إدارة أوامر قائمة التليغرام حسب الدور</small>
                </div>
                <?php if ($canManage): ?>
                    <button type="button" class="btn btn-primary rounded-pill px-3 shadow-sm"
                            data-bs-toggle="modal" data-bs-target="#cmdModal"
                            onclick="openModal()">
                        <i class="fas fa-plus ms-1"></i> أمر جديد
                    </button>
                <?php endif; ?>
            </div>

            <!-- Stats -->
            <div class="row g-2 mb-3">
                <div class="col-lg-2 col-md-4 col-6">
                    <div class="stat-card-mini" style="background: linear-gradient(135deg, #eff6ff 0%, #dbeafe 100%);">
                        <i class="fas fa-list stat-icon-bg"></i>
                        <div class="fw-bold fs-5" style="color: #2563eb;"><?= $total ?></div>
                        <small class="text-muted">إجمالي الأوامر</small>
                    </div>
                </div>
                <div class="col-lg-2 col-md-4 col-6">
                    <div class="stat-card-mini" style="background: linear-gradient(135deg, #f0fdf4 0%, #dcfce7 100%);">
                        <i class="fas fa-check-circle stat-icon-bg"></i>
                        <div class="fw-bold fs-5" style="color: #16a34a;"><?= $activeCount ?></div>
                        <small class="text-muted">مفعّل</small>
                    </div>
                </div>
                <div class="col-lg-2 col-md-4 col-6">
                    <div class="stat-card-mini" style="background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);">
                        <i class="fas fa-pause-circle stat-icon-bg"></i>
                        <div class="fw-bold fs-5 text-secondary"><?= $inactiveCount ?></div>
                        <small class="text-muted">معطّل</small>
                    </div>
                </div>
                <?php foreach ($roleStats as $rt => $rs): ?>
                    <?php $rl = $roleLabels[$rt] ?? ['label' => $rt, 'icon' => 'fas fa-tag', 'color' => '#6c757d']; ?>
                    <div class="col-lg-2 col-md-4 col-6">
                        <div class="stat-card-mini" style="background: <?= $rl['color'] ?>0d;">
                            <i class="<?= $rl['icon'] ?> stat-icon-bg"></i>
                            <div class="fw-bold fs-5" style="color: <?= $rl['color'] ?>"><?= $rs['active'] ?>/<?= $rs['total'] ?></div>
                            <small class="text-muted"><i class="<?= $rl['icon'] ?>"></i> <?= $rl['label'] ?></small>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>

            <!-- Toolbar: Filter + Search -->
            <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                <div class="d-flex flex-wrap gap-1 align-items-center" id="roleFilter">
                    <span class="filter-pill active" data-role="all">الكل <span class="pill-count"><?= $total ?></span></span>
                    <?php foreach ($roleLabels as $key => $rl): ?>
                        <span class="filter-pill" data-role="<?= $key ?>">
                            <i class="<?= $rl['icon'] ?>" style="color:<?= $rl['color'] ?>"></i>
                            <?= $rl['label'] ?>
                            <span class="pill-count"><?= (int)($roleStats[$key]['active'] ?? 0) ?></span>
                        </span>
                    <?php endforeach; ?>
                </div>
                <div class="cmd-search-wrapper">
                    <i class="fas fa-search search-icon"></i>
                    <input type="text" id="searchInput" placeholder="بحث..."
                           style="width:200px;padding-right:2rem;">
                </div>
            </div>

            <!-- Results count -->
            <div class="d-flex justify-content-between align-items-center mb-2">
                <small class="text-muted" id="resultCount">عرض <?= count($displayRows) ?> أمر</small>
                <?php if ($canManage): ?>
                <small class="text-muted">
                    <i class="fas fa-arrows-alt ms-1"></i> اسحب لترتيب
                </small>
                <?php endif; ?>
            </div>

            <!-- Command List -->
            <?php if (empty($displayRows)): ?>
                <div class="cmd-empty-state">
                    <i class="fab fa-telegram-plane"></i>
                    <h6>لا توجد أوامر بعد</h6>
                    <p class="text-muted small">أضف الأمر الأول لبدء بناء قائمة البوت</p>
                    <?php if ($canManage): ?>
                        <button type="button" class="btn btn-primary btn-sm rounded-pill"
                                data-bs-toggle="modal" data-bs-target="#cmdModal" onclick="openModal()">
                            <i class="fas fa-plus ms-1"></i> إضافة أمر
                        </button>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="d-flex flex-column gap-2" id="cmdList">
                    <?php foreach ($displayRows as $i => $dr):
                        $c = $dr['data'];
                        $isChild = $dr['depth'] > 0;
                        $isOrphan = !empty($dr['orphan']);
                        $rl = $roleLabels[$c['role_type']] ?? ['label' => $c['role_type'], 'icon' => 'fas fa-tag', 'color' => '#6c757d'];
                        $animDelay = $i * 0.03;
                    ?>
                        <div class="cmd-item cmd-item-fade-in p-3 <?= $isChild ? 'child-item' : '' ?> <?= $isOrphan ? 'border-warning' : '' ?>"
                             style="animation-delay: <?= $animDelay ?>s;"
                             data-role="<?= $c['role_type'] ?>"
                             data-search="<?= htmlspecialchars($c['label_ar'].' '.$c['command_key'].' '.$c['callback_data'].' '.$c['role_type']) ?>">
                            <div class="d-flex align-items-center justify-content-between gap-2 flex-wrap">
                                <div class="d-flex align-items-center gap-2 flex-grow-1 minw-0">
                                    <div class="tree-dot" style="background:<?= $rl['color'] ?>;"></div>
                                    <div class="flex-grow-1 minw-0">
                                        <div class="d-flex align-items-center gap-2 flex-wrap">
                                            <span class="fw-semibold small"><?= htmlspecialchars($c['label_ar']) ?></span>
                                            <?php if ($isOrphan): ?>
                                                <span class="badge bg-warning text-dark" style="font-size:0.6rem;">يتيم</span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="d-flex align-items-center gap-2 flex-wrap mt-1">
                                            <span class="cmd-key"><?= htmlspecialchars($c['command_key']) ?></span>
                                            <span class="cmd-callback"><?= htmlspecialchars($c['callback_data']) ?></span>
                                        </div>
                                    </div>
                                </div>
                                <div class="d-flex align-items-center gap-2 flex-shrink-0">
                                    <!-- Role badge -->
                                    <span class="role-badge text-white" style="background:<?= $rl['color'] ?>;">
                                        <i class="<?= $rl['icon'] ?>"></i>
                                        <?= $rl['label'] ?>
                                    </span>
                                    <!-- Children count -->
                                    <?php if ((int)$c['child_count'] > 0): ?>
                                        <span class="badge" style="background:var(--cmd-primary-light);color:var(--cmd-primary);font-size:0.65rem;">
                                            <i class="fas fa-sitemap ms-1"></i><?= (int)$c['child_count'] ?>
                                        </span>
                                    <?php endif; ?>
                                    <!-- Sort order -->
                                    <span class="sort-order-badge">
                                        <i class="fas fa-sort"></i> <?= (int)$c['sort_order'] ?>
                                    </span>
                                    <!-- Toggle switch -->
                                    <?php if ($canManage): ?>
                                        <form method="POST" class="d-inline" id="toggle-<?= $c['id'] ?>">
                                            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                            <input type="hidden" name="op" value="toggle">
                                            <input type="hidden" name="id" value="<?= $c['id'] ?>">
                                            <div class="form-check form-switch mb-0" style="min-height:0;">
                                                <input class="form-check-input" type="checkbox" role="switch"
                                                       style="cursor:pointer;width:2rem;"
                                                       <?= $c['is_active'] ? 'checked' : '' ?>
                                                       onchange="document.getElementById('toggle-<?= $c['id'] ?>').submit()">
                                            </div>
                                        </form>
                                    <?php else: ?>
                                        <span class="cmd-status-dot <?= $c['is_active'] ? 'active' : 'inactive' ?>"></span>
                                    <?php endif; ?>
                                    <!-- Actions -->
                                    <?php if ($canManage): ?>
                                    <div class="cmd-actions">
                                        <button type="button" class="btn-icon primary"
                                                title="تعديل"
                                                onclick='openModal(<?= htmlspecialchars(json_encode($c, JSON_UNESCAPED_UNICODE), ENT_QUOTES) ?>)'>
                                            <i class="fas fa-pen"></i>
                                        </button>
                                        <form method="POST" class="d-inline" onsubmit="return confirm('حذف هذا الأمر؟');">
                                            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                            <input type="hidden" name="op" value="delete">
                                            <input type="hidden" name="id" value="<?= $c['id'] ?>">
                                            <button type="submit" class="btn-icon danger" title="حذف">
                                                <i class="fas fa-trash-can"></i>
                                            </button>
                                        </form>
                                        <!-- Reorder up -->
                                        <form method="POST" class="d-inline">
                                            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                            <input type="hidden" name="op" value="reorder">
                                            <input type="hidden" name="id" value="<?= $c['id'] ?>">
                                            <input type="hidden" name="direction" value="up">
                                            <button type="submit" class="btn-icon" title="رفع">
                                                <i class="fas fa-chevron-up"></i>
                                            </button>
                                        </form>
                                        <form method="POST" class="d-inline">
                                            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                            <input type="hidden" name="op" value="reorder">
                                            <input type="hidden" name="id" value="<?= $c['id'] ?>">
                                            <input type="hidden" name="direction" value="down">
                                            <button type="submit" class="btn-icon" title="خفض">
                                                <i class="fas fa-chevron-down"></i>
                                            </button>
                                        </form>
                                    </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <!-- Footer note -->
            <div class="d-flex justify-content-between align-items-center mt-3">
                <small class="text-muted">
                    <i class="fas fa-info-circle"></i>
                    التعديل ينعكس فوراً على البوت عند طلب <code>/menu</code>.
                </small>
                <?php if (!$canManage): ?>
                <small class="text-muted">صلاحية عرض فقط</small>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Modal -->
<?php if ($canManage): ?>
<div class="modal fade" id="cmdModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content border-0 shadow-lg" dir="rtl">
            <form method="POST" action="telegram_commands.php">
                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                <input type="hidden" name="op" value="save">
                <input type="hidden" name="id" id="cmd_id" value="0">
                <div class="modal-header border-0 pb-0" style="background:transparent;">
                    <h5 class="modal-title fw-bold" id="cmdModalTitle" style="color:var(--cmd-primary);">
                        <i class="fab fa-telegram-plane ms-2"></i><span id="cmdModalTitleText">أمر جديد</span>
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body pt-3">
                    <div class="row g-3">
                        <div class="col-md-8">
                            <label class="form-label small fw-semibold">النص الظاهر <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="label_ar" id="cmd_label" required
                                   placeholder="مثال: 📋 مواعيدي القادمة" dir="auto">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold">الدور</label>
                            <select class="form-select" name="role_type" id="cmd_role">
                                <option value="PATIENT">🧑‍🦱 المريض</option>
                                <option value="MEDICAL">🩺 الطاقم الطبي</option>
                                <option value="EMPLOYEE">🧑‍💼 الموظف</option>
                                <option value="ACCOUNTANT">💰 المحاسب</option>
                                <option value="ALL">🌐 الكل</option>
                            </select>
                        </div>
                    </div>
                    <div class="row g-3 mt-2">
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">المفتاح <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="command_key" id="cmd_key" required
                                   placeholder="my_unique_key" oninput="suggestCallback(this.value)" dir="ltr">
                            <small class="text-muted">فريد، بدون مسافات</small>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">البيانات <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="callback_data" id="cmd_callback" required
                                   placeholder="menu_xxx" dir="ltr">
                            <small class="text-muted">القيمة المُرسلة عند الضغط على الزر</small>
                        </div>
                    </div>
                    <div class="row g-3 mt-2">
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">الأمر الأب</label>
                            <select class="form-select" name="parent_key" id="cmd_parent">
                                <option value="">— بدون (قائمة رئيسية) —</option>
                                <?php foreach ($allCommands as $opt):
                                    if (empty($opt['parent_key'])): ?>
                                    <option value="<?= htmlspecialchars($opt['command_key']) ?>"
                                            data-label="<?= htmlspecialchars($opt['label_ar']) ?>">
                                        ← <?= htmlspecialchars($opt['label_ar']) ?>
                                    </option>
                                <?php endif; endforeach; ?>
                            </select>
                            <small class="text-muted">اختر أمراً رئيسياً ليظهر هذا الأمر ضمن قائمته الفرعية</small>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold">الترتيب</label>
                            <input type="number" class="form-control" name="sort_order" id="cmd_sort" value="0" min="0">
                            <small class="text-muted">الأقل يظهر أولاً</small>
                        </div>
                        <div class="col-md-3 d-flex align-items-end pb-3">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="is_active" id="cmd_active" checked
                                       style="width:2.5rem;height:1.25rem;cursor:pointer;">
                                <label class="form-check-label me-2" for="cmd_active">مفعّل</label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-light rounded-pill px-3" data-bs-dismiss="modal">إلغاء</button>
                    <button type="submit" class="btn btn-primary rounded-pill px-4 shadow-sm">
                        <i class="fas fa-check ms-1"></i> حفظ
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
function openModal(row) {
    const title = document.getElementById('cmdModalTitleText');
    const parentSel = document.getElementById('cmd_parent');

    if (row) {
        title.textContent = 'تعديل الأمر';
        document.getElementById('cmd_id').value = row.id;
        document.getElementById('cmd_label').value = row.label_ar;
        document.getElementById('cmd_key').value = row.command_key;
        document.getElementById('cmd_key').readOnly = true;
        document.getElementById('cmd_role').value = row.role_type;
        document.getElementById('cmd_callback').value = row.callback_data;
        parentSel.value = row.parent_key || '';
        document.getElementById('cmd_sort').value = row.sort_order;
        document.getElementById('cmd_active').checked = row.is_active == 1;

        for (const opt of parentSel.options) {
            opt.disabled = (opt.value === row.command_key);
        }
    } else {
        title.textContent = 'أمر جديد';
        document.getElementById('cmd_id').value = 0;
        document.getElementById('cmd_label').value = '';
        document.getElementById('cmd_key').value = '';
        document.getElementById('cmd_key').readOnly = false;
        document.getElementById('cmd_role').value = 'PATIENT';
        document.getElementById('cmd_callback').value = '';
        parentSel.value = '';
        document.getElementById('cmd_sort').value = 0;
        document.getElementById('cmd_active').checked = true;
        for (const opt of parentSel.options) { opt.disabled = false; }
    }
}

function suggestCallback(key) {
    const cb = document.getElementById('cmd_callback');
    if (!cb.value || cb.value === '' || document.getElementById('cmd_id').value == 0) {
        cb.value = key;
    }
}

document.addEventListener('DOMContentLoaded', function () {
    const tabs = document.querySelectorAll('#roleFilter .filter-pill');
    const items = document.querySelectorAll('.cmd-item');
    const searchInput = document.getElementById('searchInput');
    const resultCount = document.getElementById('resultCount');

    function filterItems() {
        const activeRole = document.querySelector('#roleFilter .filter-pill.active')?.dataset.role || 'all';
        const query = searchInput.value.toLowerCase().trim();
        let visible = 0;

        items.forEach(function (item) {
            const role = item.dataset.role;
            const searchText = item.dataset.search ? item.dataset.search.toLowerCase() : '';
            const matchesRole = activeRole === 'all' || role === activeRole;
            const matchesSearch = !query || searchText.indexOf(query) !== -1;
            const show = matchesRole && matchesSearch;
            item.style.display = show ? '' : 'none';
            if (show) visible++;
        });

        if (resultCount) {
            resultCount.textContent = 'عرض ' + visible + ' أمر' + (visible !== 1 ? ' (' + items.length + ' إجمالي)' : '');
        }
    }

    tabs.forEach(function (tab) {
        tab.addEventListener('click', function () {
            tabs.forEach(function (t) { t.classList.remove('active'); });
            this.classList.add('active');
            filterItems();
        });
    });

    if (searchInput) searchInput.addEventListener('input', filterItems);
});
</script>
<?php endif; ?>

<?php include '../../includes/footer.php'; ?>
