<?php
/**
 * مختبر الثيمات (Theme Lab) - صفحة تجريبية لتصميم الثيمات مباشرة على نموذج حيّ.
 * - اختيار أي ثيم يُطبَّق فوراً على النموذج.
 * - النقر على أي عنصر يجلب خصائصه (اللون، حجم الخط، ...) للوضعين النهاري والليلي،
 *   ويمكن تعديلها وحفظها بشكل مستقل لكل ثيم.
 */
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}
require_once '../../config/config.php';
require_once '../../includes/helpers.php';

if (!isAdminUser()) {
    header('Location: ' . BASE_URL . '/unauthorized.php');
    exit;
}

$registry = require __DIR__ . '/registry.php';

$themes = [];
try {
    $rows = $pdo->query("SELECT style_key, style_name_ar, css_variables FROM styles WHERE is_active = 1 ORDER BY sort_order ASC, id ASC")
                ->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $vars = json_decode($row['css_variables'], true) ?: [];
        $themes[] = [
            'key'       => $row['style_key'],
            'name'      => $row['style_name_ar'] ?: $row['style_key'],
            'vars'      => $vars,
            'primary'   => $vars['--primary'] ?? '#0d9488',
            'secondary' => $vars['--secondary'] ?? '#1e3a5f',
            'card'      => $vars['--card-bg'] ?? $vars['--sidebar-bg'] ?? '#ffffff',
        ];
    }
} catch (Throwable $e) {
    error_log('theme_lab themes: ' . $e->getMessage());
}

$page_title = 'مختبر الثيمات';
include '../../includes/header.php';
?>

<link rel="stylesheet" href="theme_lab.css?v=20261122a">

<div class="lab-shell">
    <!-- شريط الأدوات: اختيار الثيم + الوضع -->
    <div class="lab-toolbar">
        <div class="lab-toolbar-head">
            <div>
                <h4><i class="bi bi-palette" style="color:var(--primary);"></i> مختبر الثيمات</h4>
                <p>اختر ثيماً لتطبيقه مباشرة على النموذج، ثم انقر على أي عنصر لتعديل خصائصه وحفظها بشكل مستقل.</p>
            </div>
            <div class="lab-mode-switch" role="group" aria-label="وضع العرض">
                <button type="button" class="lab-mode-btn active" data-mode="dark"><i class="bi bi-moon-stars"></i> ليلي</button>
                <button type="button" class="lab-mode-btn" data-mode="light"><i class="bi bi-sun"></i> نهاري</button>
            </div>
        </div>
        <div class="lab-theme-list" id="labThemeList"></div>
    </div>

    <div class="lab-workspace">
        <!-- المعاينة الحيّة -->
        <section class="lab-preview-wrap">
            <div class="lab-preview-head">
                <span><span class="lab-live-dot"></span> معاينة حيّة — نموذج صفحة المقبوضات</span>
                <span id="labActiveThemeLabel">—</span>
            </div>
            <div class="lab-model-viewport">
                <div id="theme-model" data-mode="dark">
                    <div class="mm-topbar" data-element="top_bar">
                        <div class="mm-user" data-element="top_user">
                            <i class="bi bi-person-circle" data-element="icon_top_user"></i>
                            <span data-element="top_user_name">admin<small data-element="top_user_role">مدير النظام</small></span>
                            <span class="system-badge info" data-element="top_user_badge">9</span>
                        </div>
                        <div class="mm-search" data-element="top_search"><i class="bi bi-search" data-element="icon_top_search"></i> بحث عن مريض أو رقم فاتورة...</div>
                        <div class="mm-brand" data-element="top_brand">مركز تجاري لطب الأسنان <i class="bi bi-gear" data-element="icon_top_brand"></i></div>
                    </div>

                    <div class="mm-body">
                        <div class="mm-main">
                            <div class="mm-pagehead">
                                <div>
                                    <h2 data-element="page_title"><i class="bi bi-cash-stack" data-element="icon_page_title"></i> المقبوضات</h2>
                                    <p data-element="page_subtitle"><i class="bi bi-calendar3" data-element="icon_page_subtitle"></i> من 22-11-2026 إلى 22-11-2026</p>
                                </div>
                                <div class="mm-actions">
                                    <a class="mm-btn mm-btn-danger" data-element="btn_new"><i class="bi bi-plus-lg" data-element="icon_btn_new"></i> إيصال جديد</a>
                                    <a class="mm-btn mm-btn-ghost" data-element="btn_report"><i class="bi bi-file-earmark-text" data-element="icon_btn_report"></i> تقرير المقبوضات</a>
                                    <a class="mm-btn mm-btn-ghost" data-element="btn_export"><i class="bi bi-download" data-element="icon_btn_export"></i></a>
                                </div>
                            </div>

                            <div class="mm-stats">
                                <div class="mm-stat" data-element="stat_card_1">
                                    <div class="mm-stat-icon"><i class="bi bi-cash-stack" data-element="icon_stat_1"></i></div>
                                    <div class="mm-stat-value" data-element="stat_value_1">0.00 <small>USD</small></div>
                                    <div class="mm-stat-label" data-element="stat_label_1">المقبوضات</div>
                                    <div class="mm-stat-foot">0 عملية</div>
                                </div>
                                <div class="mm-stat" data-element="stat_card_2">
                                    <div class="mm-stat-icon"><i class="bi bi-calendar-day" data-element="icon_stat_2"></i></div>
                                    <div class="mm-stat-value" data-element="stat_value_2">0.00 <small>USD</small></div>
                                    <div class="mm-stat-label" data-element="stat_label_2">صافي اليوم</div>
                                    <div class="mm-stat-foot">0 إيصال</div>
                                </div>
                                <div class="mm-stat" data-element="stat_card_3">
                                    <div class="mm-stat-icon"><i class="bi bi-plus-circle-fill" data-element="icon_stat_3"></i></div>
                                    <div class="mm-stat-value" data-element="stat_value_3">0</div>
                                    <div class="mm-stat-label" data-element="stat_label_3">الإيرادات (PAYMENT)</div>
                                    <div class="mm-stat-foot" style="color:var(--success);">إجمالي قبضات</div>
                                </div>
                                <div class="mm-stat" data-element="stat_card_4">
                                    <div class="mm-stat-icon"><i class="bi bi-dash-circle-fill" data-element="icon_stat_4"></i></div>
                                    <div class="mm-stat-value" data-element="stat_value_4">0</div>
                                    <div class="mm-stat-label" data-element="stat_label_4">المرتجعات (EXCHANGE)</div>
                                    <div class="mm-stat-foot" style="color:var(--danger);">إجمالي المرتجعات</div>
                                </div>
                            </div>

                            <div class="mm-filter" data-element="filter_card">
                                <div class="mm-filter-grid">
                                    <div class="mm-filter-item">
                                        <label><i class="bi bi-search" data-element="icon_filter_search"></i> بحث</label>
                                        <input class="mm-input" data-element="filter_input" placeholder="رقم الإيصال / المريض" readonly>
                                    </div>
                                    <div class="mm-filter-item">
                                        <label><i class="bi bi-person" data-element="icon_filter_person"></i> منفذ الإجراء</label>
                                        <select class="mm-select" data-element="filter_select"><option>الكل</option></select>
                                    </div>
                                    <div class="mm-filter-item">
                                        <label><i class="bi bi-credit-card" data-element="icon_filter_method"></i> طريقة قبض</label>
                                        <select class="mm-select" data-element="filter_select"><option>الكل</option></select>
                                    </div>
                                    <div class="mm-filter-item">
                                        <label><i class="bi bi-currency-dollar" data-element="icon_filter_currency"></i> العملة</label>
                                        <select class="mm-select" data-element="filter_select"><option>الكل</option></select>
                                    </div>
                                    <div class="mm-filter-item" style="align-self:end;">
                                        <button class="mm-btn mm-btn-danger" style="width:100%;" data-element="filter_search"><i class="bi bi-search" data-element="icon_filter_submit"></i> بحث</button>
                                    </div>
                                </div>
                                <div class="mm-quick" data-element="quick_filter">
                                    <button type="button">اليوم</button><button type="button">الأمس</button>
                                    <button type="button">آخر 7 أيام</button><button type="button">هذا الشهر</button>
                                    <button type="button">إعادة ضبط</button>
                                </div>
                            </div>

                            <div class="mm-empty" data-element="empty_state">
                                <i class="bi bi-inbox" data-element="empty_icon"></i>
                                <h5 data-element="empty_title">لا توجد مقبوضات</h5>
                                <p data-element="empty_text">لم يتم العثور على مقبوضات في الفترة المحددة</p>
                                <a class="mm-btn mm-btn-danger" data-element="empty_button"><i class="bi bi-plus-lg" data-element="icon_empty_button"></i> إضافة إيصال جديد</a>
                            </div>
                        </div>

                        <aside class="mm-sidebar">
                            <div class="mm-side-head" data-element="side_header">لوحة التحكم</div>
                            <div class="mm-side-group" data-element="side_group"><span>الإدارة المالية</span><i class="bi bi-chevron-down" data-element="icon_side_group"></i></div>
                            <div class="mm-side-item" data-element="side_item"><span>المواعيد</span><i class="bi bi-calendar" data-element="icon_side_item"></i></div>
                            <div class="mm-side-item" data-element="side_item"><span>الزيارات</span><i class="bi bi-person-walking" data-element="icon_side_item"></i></div>
                            <div class="mm-side-item" data-element="side_item"><span>الإدارة المركزية</span><i class="bi bi-people" data-element="icon_side_item"></i></div>
                            <div class="mm-side-item" data-element="side_item"><span>الإدارة المالية</span><i class="bi bi-wallet2" data-element="icon_side_item"></i></div>
                            <div class="mm-side-item mm-side-item-active" data-element="side_item_active"><span>المقبوضات</span><i class="bi bi-cash-stack" data-element="icon_side_item"></i></div>
                            <div class="mm-side-item" data-element="side_item"><span>المختبر والتشخيص</span><i class="bi bi-flask" data-element="icon_side_item"></i></div>
                            <div class="mm-side-item" data-element="side_item"><span>التقارير والتحليلات</span><i class="bi bi-bar-chart" data-element="icon_side_item"></i></div>
                            <div class="mm-side-item" data-element="side_item"><span>إعدادات النظام</span><i class="bi bi-gear" data-element="icon_side_item"></i></div>
                        </aside>
                    </div>
                </div>
            </div>
        </section>

        <!-- مفتش خصائص العنصر -->
        <aside class="lab-inspector">
            <div class="lab-inspector-head">
                <h5><i class="bi bi-sliders2"></i> مفتش العنصر</h5>
                <div class="lab-element-picker">
                    <input type="text" id="labElementSearch" class="lab-element-search" placeholder="ابحث عن عنصر...">
                    <select id="labElementSelect" class="lab-element-select"><option value="">— اختر عنصراً —</option></select>
                </div>
                <div id="labInspectorEmpty" class="lab-empty-inspector">
                    <i class="bi bi_cursor-expand"></i>
                    انقر على أي عنصر داخل النموذج لجلب ألوانه وحجم خطه وخصائصه في الوضعين النهاري والليلي.
                </div>
                <div id="labInspectorSelected" style="display:none;">
                    <div class="lab-selected-name" id="labSelectedName">—</div>
                    <div class="lab-selected-key" id="labSelectedKey">—</div>
                </div>
            </div>

            <div class="lab-inspector-body" id="labInspectorBody">
                <div class="lab-inspector-tabs">
                    <button type="button" data-mode="dark" class="active"><i class="bi bi-moon-stars"></i> ليلي</button>
                    <button type="button" data-mode="light"><i class="bi bi-sun"></i> نهاري</button>
                </div>
                <div class="lab-tools">
                    <input type="text" id="labPropSearch" class="lab-prop-search" placeholder="ابحث عن خاصية...">
                    <div class="lab-bulk-actions">
                        <button type="button" id="labCopyMode"><i class="bi bi-copy"></i> نسخ للوضع الآخر</button>
                        <button type="button" id="labApplyBoth"><i class="bi bi-layers"></i> تطبيق على الوضعين</button>
                    </div>
                </div>
                <div class="lab-props" id="labProps"></div>
                <div class="lab-inspector-foot">
                    <button type="button" class="lab-save-btn" id="labSaveBtn"><i class="bi bi-check2-circle"></i> حفظ العنصر</button>
                    <button type="button" class="lab-reset-btn" id="labResetBtn"><i class="bi bi-arrow-counterclockwise"></i> إعادة</button>
                </div>
            </div>
        </aside>
    </div>
</div>

<style id="labModeVars"></style>
<style id="labOverrideStyle"></style>
<style id="labLiveStyle"></style>

<?php
$fontFamilies = [];
foreach (glob(__DIR__ . '/../../assets/fonts/*', GLOB_ONLYDIR) as $fontFolder) {
    $fontFamilies[] = basename($fontFolder);
}
?>
<script>
window.LAB = {
    fonts:    <?php echo json_encode($fontFamilies, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
    themes:   <?php echo json_encode($themes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
    props:    <?php echo json_encode($registry['props'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
    elements: <?php echo json_encode($registry['elements'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
    ajaxUrl:  'ajax.php',
    csrf:     '<?php echo generateCSRFToken(); ?>'
};
</script>
<script src="theme_lab.js?v=20261122a"></script>

<?php include '../../includes/footer.php'; ?>
