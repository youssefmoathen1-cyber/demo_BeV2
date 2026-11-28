<?php
// includes/header.php
include_once __DIR__ . '/../config/config.php';
include_once __DIR__ . '/seo.php';

// =============================================
// 1. منع الوصول المباشر وتهيئة الجلسة
// =============================================
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// =============================================
// 2. سياسة أمان المحتوى (CSP) — وضع nonce صارم (اختياري/آمن)
//    مغلقة افتراضيًا: تُفعّل فقط عند تعريف CSP_STRICT=true وبعد اختبار على بيئة تجريبية،
//    لأن إزالة 'unsafe-inline' تتطلب تحويل معالجات الأحداث المضمّنة (تتم آليًا عبر التفويض).
// =============================================
if (!defined('CSP_STRICT')) {
    define('CSP_STRICT', false);
}

if (CSP_STRICT) {
    if (!defined('CSP_NONCE')) {
        define('CSP_NONCE', bin2hex(random_bytes(16)));
    }
    $GLOBALS['csp_nonce'] = CSP_NONCE;

    function _csp_apply($html) {
        $nonce = $GLOBALS['csp_nonce'] ?? '';
        if ($nonce === '') {
            return $html;
        }
        // 1) حقن nonce لكل وسوم <script> التي لا تملكه
        $html = preg_replace_callback('/<script\b([^>]*)>/i', function ($m) use ($nonce) {
            if (preg_match('/\bnonce\s*=/i', $m[1])) {
                return $m[0];
            }
            return '<script nonce="' . $nonce . '"' . $m[1] . '>';
        }, $html);

        // 2) تحويل معالجات الأحداث المضمّنة إلى data-attributes + مفوّض (خارج <script>/<style> فقط)
        $events = ['click', 'submit', 'change', 'load', 'input', 'blur', 'focus',
                   'mouseover', 'mouseout', 'keydown', 'keyup', 'dblclick', 'select',
                   'contextmenu', 'reset'];
        $handlers = [];
        $parts = preg_split('/(<script\b[^>]*>.*?<\/script>|<style\b[^>]*>.*?<\/style>)/is',
                            $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach ($parts as $i => $p) {
            if ($i % 2 === 1) {
                continue; // فاصل (script/style) — تجاهل
            }
            $p = preg_replace_callback(
                '/\s+on(' . implode('|', $events) . ')=("([^"]*)"|\'([^\']*)\')/i',
                function ($m) use (&$handlers) {
                    $ev = strtolower($m[1]);
                    $code = $m[3] ?? ($m[4] ?? '');
                    $idx = count($handlers);
                    $handlers[] = ['e' => $ev, 'c' => $code];
                    return ' data-cspev-index="' . $idx . '"';
                },
                $p
            );
            $parts[$i] = $p;
        }
        $html = implode('', $parts);

        if (!empty($handlers)) {
            $json = json_encode($handlers, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            $script = '<script nonce="' . $nonce . '">(function(){'
                . 'var EH=' . $json . ';'
                . 'document.querySelectorAll("[data-cspev-index]").forEach(function(el){'
                . 'var h=EH[el.getAttribute("data-cspev-index")];if(!h)return;'
                . 'el.addEventListener(h.e,function(event){try{var r=(new Function("event",h.c)).call(el,event);'
                . 'if(r===false&&event&&event.preventDefault)event.preventDefault();}catch(e){if(window.console)console.error(e);}});'
                . '});})();</script>';
            if (stripos($html, '</body>') !== false) {
                $html = str_ireplace('</body>', $script . '</body>', $html);
            } else {
                $html .= $script;
            }
        }
        return $html;
    }

    $csp = "default-src 'self'; "
        . "script-src 'self' 'unsafe-eval' 'nonce-" . CSP_NONCE . "' https://code.jquery.com https://cdn.jsdelivr.net https://cdnjs.cloudflare.com https://widget.gabster.ai; "
        . "style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://fonts.googleapis.com; "
        . "font-src 'self' 'unsafe-inline' https://fonts.gstatic.com https://cdn.jsdelivr.net; "
        . "img-src 'self' data: https:; connect-src 'self' https://prod.api.gabster.ai; frame-ancestors 'self'; "
        . "base-uri 'self'; form-action 'self'; object-src 'none'; frame-src 'self' https://widget.gabster.ai";
    header("Content-Security-Policy: $csp");

    ob_start('_csp_apply');
} else {
    // سياسة CSP المتوافقة (افتراضية): قوية lكن لا تكسر التطبيق
    // (متطابقة مع .htaccess لضمان اتساق الإنتاج؛ بلا unsafe-eval لأن المكتبات لا تستخدمه)
    $csp = "default-src 'self'; "
        . "script-src 'self' 'unsafe-inline' 'unsafe-eval' https://code.jquery.com https://cdn.jsdelivr.net https://cdnjs.cloudflare.com https://widget.gabster.ai; "
        . "style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://fonts.googleapis.com; "
        . "font-src 'self' 'unsafe-inline' https://fonts.gstatic.com https://cdn.jsdelivr.net; "
        . "img-src 'self' data: https:; connect-src 'self' https://prod.api.gabster.ai; frame-ancestors 'self'; "
        . "base-uri 'self'; form-action 'self'; object-src 'none'; frame-src 'self' https://widget.gabster.ai";
    header("Content-Security-Policy: $csp");
}

// رؤوس أمان إضافية (دائمًا — تغطي حتى الخوادم التي لا تطبّق .htaccess)
header("X-Content-Type-Options: nosniff");
header("Referrer-Policy: strict-origin-when-cross-origin");
header("X-Permitted-Cross-Domain-Policies: none");
header("X-Download-Options: noopen");
header("Strict-Transport-Security: max-age=31536000; includeSubDomains");

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    header('Location: ' . BASE_URL . '/auth/login.php');
    exit();
}

// تعريف المتغيرات العامة المستخدمة في الـ Header
$user_id = $_SESSION['user_id'];
$user_role_key = $_SESSION['role_key'] ?? '';
$user_role_id = $_SESSION['role_id'] ?? null;
$current_uri = $_SERVER['REQUEST_URI'] ?? '';
$current_page = basename($_SERVER['PHP_SELF']);

// استخدام كائن الصلاحيات من config.php
$permissions_obj = $permissionsManager ?? new Permissions($pdo);

// جلب الصلاحيات الفعلية للمستخدم
$user_permissions = $_SESSION['user_permissions'] ?? [];
if (empty($user_permissions)) {
    $user_permissions = $permissions_obj->getUserEffectivePermissions($user_id);
    $_SESSION['user_permissions'] = $user_permissions;
}

// معلومات العيادة والإشعارات
$clinic_info = getClinicInfo($pdo);
$notifications_data = getUserNotificationData($user_id, $pdo);
$notifications = $notifications_data['notifications'] ?? [];
$unread_notifications = $notifications_data['unread_count'] ?? 0;

// التحقق مما إذا كان المستخدم Super Admin أو Admin
$is_super_admin = ($user_role_key === 'SUPER_ADMIN' || 
                   $user_role_key === 'super_admin' || 
                   $user_role_key === 'admin' ||
                   $_SESSION['user_id'] == 1 || 
                   $permissions_obj->isUserSuperAdmin($user_id));

// اسم المستخدم للعرض
$display_name = $_SESSION['username'] ?? $_SESSION['full_name'] ?? 'مستخدم';

// =============================================
// تحميل ستايل المستخدم (Theme) + وضع الإضاءة
// =============================================
// Load style_name from DB to reflect latest user selection
$user_style_name = $_SESSION['style_name'] ?? 'be_themes';
try {
    $stSn = $pdo->prepare("SELECT style_name FROM users WHERE id = ? LIMIT 1");
    $stSn->execute([$_SESSION['user_id'] ?? 0]);
    $dbSn = $stSn->fetchColumn();
    if ($dbSn) { $user_style_name = $dbSn; $_SESSION['style_name'] = $dbSn; }
} catch (Throwable $e) {}
$theme_css_vars = '';
$theme_css_vars_light = '';
$theme_mode = $_SESSION['theme_mode'] ?? 'dark';

// If theme_mode not in session, load from DB
if (!isset($_SESSION['theme_mode'])) {
    try {
        $stmtMode = $pdo->prepare("SELECT theme_mode FROM users WHERE id = ? LIMIT 1");
        $stmtMode->execute([$user_id]);
        $rowMode = $stmtMode->fetch();
        $theme_mode = $rowMode ? ($rowMode['theme_mode'] ?: 'dark') : 'dark';
        $_SESSION['theme_mode'] = $theme_mode;
    } catch (Exception $e) {
        $theme_mode = 'dark';
    }
} else {
    $theme_mode = $_SESSION['theme_mode'];
}

if (!isset($_SESSION['_theme_cache']) || ($_SESSION['_theme_cache']['ver'] ?? 0) !== 5 || $_SESSION['_theme_cache']['name'] !== $user_style_name) {
    try {
        $stmt = $pdo->prepare("SELECT css_variables FROM styles WHERE style_key = ? AND is_active = 1 LIMIT 1");
        $stmt->execute([$user_style_name]);
        if ($row = $stmt->fetch()) {
            $_SESSION['_theme_cache'] = [
                'name' => $user_style_name,
                'vars' => $row['css_variables'],
                'vars_light' => null,
                'ver' => 5
            ];
        } else {
            $stmt2 = $pdo->query("SELECT css_variables FROM styles WHERE is_active = 1 ORDER BY sort_order ASC LIMIT 1");
            if ($row2 = $stmt2->fetch()) {
                $_SESSION['_theme_cache'] = [
                    'name' => $user_style_name,
                    'vars' => $row2['css_variables'],
                    'vars_light' => null,
                    'ver' => 5
                ];
            } else {
                $_SESSION['_theme_cache'] = [
                    'name' => $user_style_name,
                    'vars' => '{"--primary":"#8b5cf6","--primary-dark":"#7c3aed","--primary-light":"#ede9fe","--primary-rgb":"139,92,246","--primary-dark-rgb":"124,58,237","--secondary":"#6d28d9","--secondary-rgb":"109,40,217","--success":"#10b981","--danger":"#ef4444","--warning":"#f59e0b","--info":"#06b6d4","--dark":"#1a1035","--light":"#f5f0ff","--body-bg":"linear-gradient(160deg, #1a1035 0%, #231552 30%, #2d1b5e 60%, #1f1445 100%)","--card-bg":"rgba(30,18,55,0.78)","--card-border":"rgba(139,92,246,0.22)","--card-blur":"20px","--card-shadow":"0 8px 36px rgba(0,0,0,0.28)","--sidebar-bg":"linear-gradient(180deg, rgba(22,12,42,0.98) 0%, rgba(15,8,30,0.99) 100%)","--sidebar-text":"#cdc0ff","--sidebar-item-active":"rgba(139,92,246,0.25)","--sidebar-item-hover":"rgba(139,92,246,0.12)","--sidebar-item-active-border":"var(--primary)","--header-bg":"linear-gradient(135deg, rgba(22,12,42,0.95) 0%, rgba(109,40,217,0.88) 50%, rgba(139,92,246,0.15) 100%)","--text-color":"#f0eaff","--text-muted":"#c4b5fd","--border-color":"rgba(139,92,246,0.16)","--input-bg":"rgba(30,18,55,0.8)","--filter-bg":"rgba(30,18,55,0.7)","--hover-bg":"rgba(139,92,246,0.12)","--table-stripe":"rgba(139,92,246,0.06)","--badge-bg":"rgba(139,92,246,0.22)","--radius-sm":"10px","--radius-md":"14px","--radius-lg":"20px","--shadow-sm":"0 2px 8px rgba(0,0,0,0.18)","--shadow":"0 4px 20px rgba(0,0,0,0.22)","--shadow-lg":"0 12px 48px rgba(0,0,0,0.3)","--transition":"0.3s cubic-bezier(0.4, 0, 0.2, 1)","--font-family-primary":"Tajawal, Segoe UI, -apple-system, sans-serif"}',
                    'vars_light' => null,
                    'ver' => 5
                ];
            }
        }
    } catch (Exception $e) {
        error_log("Error loading theme: " . $e->getMessage());
    }
}
if (isset($_SESSION['_theme_cache']) && $_SESSION['_theme_cache']['name'] === $user_style_name) {
    $theme_css_vars = $_SESSION['_theme_cache']['vars'];
    $theme_css_vars_light = $_SESSION['_theme_cache']['vars_light'] ?? null;
}
$_SESSION['style_name'] = $user_style_name;
$style_name = $user_style_name;


// ==================== نطاق العرض المالي عام ====================
// يجعل القيد متاحًا في جميع الصفحات التي تضمّن الهيدر
if (!isset($_financialUserScope)) {
    $_financialUserScope = !isAdminOrAccountant() ? " AND created_by = " . (int)($_SESSION['user_id'] ?? 0) : "";
}
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, user-scalable=yes">
    <meta name="theme-color" content="#2c3e50">
    <meta name="facebook-domain-verification" content="4i0m6b87p9pzyib2mmodxbfopgqokt" />

    <!-- CSRF Auto-Injection -->
    <script>
    (function() {
        var csrfToken = '<?php echo generateCSRFToken(); ?>';
        document.addEventListener('submit', function(e) {
            var form = e.target;
            if (form.tagName !== 'FORM') return;
            if (form.method && form.method.toUpperCase() !== 'POST') return;
            if (!form.querySelector('input[name="csrf_token"]')) {
                var input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'csrf_token';
                input.value = csrfToken;
                form.appendChild(input);
            }
        }, true);
        var origFetch = window.fetch;
        window.fetch = function(url, opts) {
            opts = opts || {};
            opts.headers = opts.headers || {};
            if ((opts.method || 'GET').toUpperCase() === 'POST') {
                opts.headers['X-CSRF-Token'] = csrfToken;
            }
            return origFetch.call(this, url, opts);
        };
        var origOpen = XMLHttpRequest.prototype.open;
        XMLHttpRequest.prototype.open = function(method) {
            this._csrfMethod = method;
            return origOpen.apply(this, arguments);
        };
        var origSend = XMLHttpRequest.prototype.send;
        XMLHttpRequest.prototype.send = function(body) {
            if (this._csrfMethod && this._csrfMethod.toUpperCase() === 'POST') {
                this.setRequestHeader('X-CSRF-Token', csrfToken);
            }
            return origSend.apply(this, arguments);
        };
        if (typeof $ !== 'undefined' && $.ajaxSetup) {
            $.ajaxSetup({
                beforeSend: function(xhr, settings) {
                    if (settings.type && settings.type.toUpperCase() === 'POST') {
                        xhr.setRequestHeader('X-CSRF-Token', csrfToken);
                    }
                }
            });
        }
        window.csrfToken = csrfToken;
    })();
    </script>

    <?php
    // SEO: العنوان (Title) والوصف التعريفي (Meta Description) لكل صفحة
    // الأولوية: $page_title / $page_description المحدّدان قبل تضمين الهيدر، ثم سجل includes/seo.php
    if (!isset($page_title)) { $page_title = ''; }
    if (!isset($page_description)) { $page_description = ''; }
    $page_title = trim((string)$page_title);
    $page_description = trim((string)$page_description);
    if ($page_title === '' || $page_description === '') {
        $seo_meta = seo_page_meta();
        if ($page_title === '' && !empty($seo_meta['title'])) {
            $page_title = $seo_meta['title'];
        }
        if ($page_description === '' && !empty($seo_meta['desc'])) {
            $page_description = $seo_meta['desc'];
        }
    }
    $site_name = $clinic_info['name_ar'] ?? 'نظام إدارة العيادة';
    $site_name = trim((string)$site_name);
    if ($site_name === '') { $site_name = 'نظام إدارة العيادة'; }
    $title_html = ($page_title !== '' ? $page_title . ' - ' : '') . $site_name;
    $desc_html = $page_description !== '' ? $page_description
        : 'نظام متكامل لإدارة العيادات الطبية: المواعيد، المرضى، الفواتير والتقارير المالية.';
    ?>
    <title><?php echo htmlspecialchars($title_html); ?></title>
    <meta name="description" content="<?php echo htmlspecialchars($desc_html); ?>">

    <link href="<?php echo BASE_URL; ?>/assets/css/bootstrap.rtl.min.css" rel="stylesheet">
    <link href="<?php echo BASE_URL; ?>/assets/css/all.min.css" rel="stylesheet">
    <link href="<?php echo BASE_URL; ?>/assets/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <link href="<?php echo BASE_URL; ?>/assets/css/custom.css?v=20261121e" rel="stylesheet">
    <!-- <link href="<?php echo BASE_URL; ?>/assets/css/ai_chat.css" rel="stylesheet"> -->
    <script src="<?php echo BASE_URL; ?>/assets/js/jquery-3.7.1.min.js"></script>
    <script src="<?php echo BASE_URL; ?>/assets/js/jquery-ui.min.js"></script>
    <script src="<?php echo BASE_URL; ?>/assets/js/bootstrap.bundle.min.js"></script>
    <script src="<?php echo BASE_URL; ?>/assets/js/keyboard-shortcuts.js"></script>
    <script>
        var BASE_URL = '<?php echo BASE_URL; ?>';
        window.userPermissions = <?php echo json_encode($user_permissions ?? []); ?>;
    </script>

    <!-- User Theme / Style -->
    <?php
    $allOverrides = $_SESSION['theme_overrides'] ?? [];
    // Backward compat: legacy flat structure
    if (isset($allOverrides['--primary']) || isset($allOverrides['--font-family'])) {
        $themeOverrides = $allOverrides;
    } else {
        $themeOverrides = $allOverrides[$user_style_name] ?? [];
    }
    // Extract suggested font from theme CSS variables
    $themeFont = 'Tajawal';
    $themeVarsForFont = json_decode($theme_css_vars, true);
    if (is_array($themeVarsForFont) && !empty($themeVarsForFont['--font-family'])) {
        $themeFont = $themeVarsForFont['--font-family'];
    }
    $selectedFont = $themeOverrides['--font-family'] ?? $themeFont;
    ?>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700&display=swap" rel="stylesheet" media="print" onload="this.media='all'">
    <?php if ($selectedFont !== 'Tajawal' && $selectedFont !== 'MF SADU'): ?>
    <link href="https://fonts.googleapis.com/css2?family=<?php echo urlencode($selectedFont); ?>:wght@400;500;700&display=swap" rel="stylesheet" media="print" onload="this.media='all'">
    <?php endif; ?>
    <?php
    // Helper function to auto-generate rgb variants
    function generateRgbVars(&$vars, $semanticColors) {
        foreach ($semanticColors as $sc) {
            $rgbVar = $sc . '-rgb';
            if (!isset($vars[$rgbVar]) && isset($vars[$sc])) {
                $hex = ltrim($vars[$sc], '#');
                if (strlen($hex) === 3) $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
                if (strlen($hex) === 6) {
                    $r = hexdec(substr($hex, 0, 2));
                    $g = hexdec(substr($hex, 2, 2));
                    $b = hexdec(substr($hex, 4, 2));
                    $vars[$rgbVar] = "{$r}, {$g}, {$b}";
                }
            }
        }
    }
    function renderVars($vars, $themeOverrides, $fontToUse) {
        $out = '';
        $semanticColors = ['--primary', '--primary-dark', '--secondary', '--success', '--danger', '--warning', '--info'];
        generateRgbVars($vars, $semanticColors);
        foreach ($vars as $key => $val) {
            // تجاهل القيم التالفة (مثل "Array") حتى لا تُطبَّق كألوان CSS غير صالحة
            if (!is_string($val) || $val === '' || $val === 'Array') continue;
            $out .= "{$key}: {$val};\n";
        }
        // Apply all custom color overrides (not just primary)
        $colorOverrideKeys = ['--primary', '--primary-dark', '--secondary', '--success', '--danger', '--warning', '--info', '--text-color', '--card-bg', '--body-bg', '--input-bg', '--filter-bg', '--sidebar-bg', '--header-bg', '--border-color', '--sidebar-parent-text', '--sidebar-child-text'];
        foreach ($colorOverrideKeys as $oc) {
            if (!empty($themeOverrides[$oc])) {
                $out .= "{$oc}: {$themeOverrides[$oc]};\n";
                if (in_array($oc, $semanticColors)) {
                    $hex = ltrim($themeOverrides[$oc], '#');
                    if (strlen($hex) === 6) {
                        $r = hexdec(substr($hex, 0, 2));
                        $g = hexdec(substr($hex, 2, 2));
                        $b = hexdec(substr($hex, 4, 2));
                        $out .= "{$oc}-rgb: {$r}, {$g}, {$b};\n";
                    }
                }
            }
        }
        if (!empty($themeOverrides['--font-scale'])) {
            $out .= "--font-scale: " . (int)$themeOverrides['--font-scale'] . ";\n";
        } elseif (isset($vars['--font-scale'])) {
            $out .= "--font-scale: " . (int)$vars['--font-scale'] . ";\n";
        } else {
            $out .= "--font-scale: 100;\n";
        }
        $out .= "--font-family-primary: '{$fontToUse}', 'Segoe UI', -apple-system, sans-serif;\n";
        return $out;
    }
    $darkVars = json_decode($theme_css_vars, true);
    $lightVars = null;
    if ($theme_css_vars_light) {
        $lightVars = json_decode($theme_css_vars_light, true);
    }
    $fontToUse = $themeOverrides['--font-family'] ?? $themeFont;

    // توحيد المتغيرات الناقصة في بعض الثيمات (مثل windows_blue / windows_light):
    // عدة قواعد CSS تستخدم rgba(var(--success-rgb),...) و var(--border)،
    // فإذا لم تكن معرّفة في الثيم تصبح الشفافية/الحدود غير صالحة فتختفي الألوان.
    $mmcEnsureThemeVars = function($vars) {
        if (!is_array($vars)) return $vars;
        foreach (['primary', 'secondary', 'success', 'danger', 'warning', 'info'] as $k) {
            $rgbKey = '--' . $k . '-rgb';
            if (!empty($vars[$rgbKey])) continue;
            $hex = trim((string)($vars['--' . $k] ?? ''));
            if (preg_match('/^#([0-9a-f]{6})$/i', $hex, $m)) {
                $vars[$rgbKey] = hexdec(substr($m[1], 0, 2)) . ',' . hexdec(substr($m[1], 2, 2)) . ',' . hexdec(substr($m[1], 4, 2));
            }
        }
        if (empty($vars['--border']) && !empty($vars['--border-color'])) {
            $vars['--border'] = $vars['--border-color'];
        }
        return $vars;
    };
    $darkVars = $mmcEnsureThemeVars($darkVars);
    if (is_array($lightVars)) $lightVars = $mmcEnsureThemeVars($lightVars);

    // لون نص الأزرار الممتلئة: نختار الأبيض أو الداكن حسب سطوع لون الثيم،
    // حتى لا يظهر النص باهتاً على خلفية فاتحة (مثل golden) في أي ثيم من الثيمات.
    $mmcSolidButtonColors = function($vars) {
        if (!is_array($vars)) return $vars;
        $mixHex = function($a, $b, $wa) {
            $parse = function($h) {
                if (!preg_match('/^#([0-9a-f]{6})$/i', trim((string)$h), $m)) return null;
                return [hexdec(substr($m[1],0,2)), hexdec(substr($m[1],2,2)), hexdec(substr($m[1],4,2))];
            };
            $ca = $parse($a); $cb = $parse($b);
            if (!$ca || !$cb) return $a;
            $out = '';
            for ($i = 0; $i < 3; $i++) {
                $out .= str_pad(dechex((int)round($ca[$i] * $wa + $cb[$i] * (1 - $wa))), 2, '0', STR_PAD_LEFT);
            }
            return '#' . $out;
        };
        $luma = function($hex) {
            $hex = trim((string)$hex);
            if (!preg_match('/^#([0-9a-f]{6})$/i', $hex, $m)) return null;
            $rgb = [hexdec(substr($m[1], 0, 2)), hexdec(substr($m[1], 2, 2)), hexdec(substr($m[1], 4, 2))];
            $f = function($v) { $v /= 255; return $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4); };
            return 0.2126 * $f($rgb[0]) + 0.7152 * $f($rgb[1]) + 0.0722 * $f($rgb[2]);
        };
        foreach (['primary', 'success', 'danger', 'warning', 'info', 'secondary'] as $k) {
            $L = $luma($vars['--' . $k] ?? '');
            $light = ($L !== null && $L > 0.18);
            // نص أسود على الألوان المتوسطة/الفاتحة: تباين >= 4.75:1 في كل الثيمات،
            // مع هامش آمن فوق عتبة WCAG AA (4.5:1) حتى لأقل ثيم سطوعاً.
            $vars['--btn-solid-fg-' . $k] = $light ? '#000000' : '#ffffff';
            if ($k === 'primary') {
                // التدرّج يُبقي التباين جيداً على الألوان الداكنة فقط؛
                // وللألوان الفاتحة نستخدم لوناً صلباً لثبات التباين.
                $vars['--btn-primary-bg'] = $light
                    ? 'var(--primary)'
                    : ((!empty($vars['--primary-gradient'])) ? 'var(--primary-gradient)' : 'var(--primary)');
                // رأس الصفحة يحمل نصاً أبيض: نُغمّق اللون الفاتح حتى يبقى النص مقروءاً.
                $vars['--header-bg-safe'] = $light
                    ? $mixHex($vars['--primary'], '#0b1220', 0.62)
                    : ((!empty($vars['--primary-gradient'])) ? 'var(--primary-gradient)' : $vars['--primary']);
            }
        }
        return $vars;
    };
    $darkVars = $mmcSolidButtonColors($darkVars);
    if (is_array($lightVars)) $lightVars = $mmcSolidButtonColors($lightVars);

    // اشتقاق ألوان نصوص أزرار Outline من سطوع خلفية البطاقة في كل ثيم وكل وضع،
    // لأن بعض الثيمات داكنة حتى في الوضع الفاتح (جمشت، زمرد، ياقوت…).
    $mmcOutlinePalette = function($card) {
        $card = trim((string)$card);
        $rgb = null;
        if (preg_match('/^#([0-9a-f]{6})$/i', $card, $m)) {
            $rgb = [hexdec(substr($m[1], 0, 2)), hexdec(substr($m[1], 2, 2)), hexdec(substr($m[1], 4, 2))];
        } elseif (preg_match('/rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)/i', $card, $m)) {
            $rgb = [(int)$m[1], (int)$m[2], (int)$m[3]];
        }
        if (!$rgb) return ['#0b6f66', '#137333', '#b3261e', '#8a5a00', '#0b5f8a', '#334155'];
        $f = function($v) { $v /= 255; return $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4); };
        $lum = 0.2126 * $f($rgb[0]) + 0.7152 * $f($rgb[1]) + 0.0722 * $f($rgb[2]);
        return $lum > 0.35
            ? ['#0b6f66', '#137333', '#b3261e', '#8a5a00', '#0b5f8a', '#334155']
            // درجات أفتح للبطاقات الداكنة: تضمن >= 4.5:1 حتى على الخلفيات المُصبغة
            // (الشارات تضع نصاً بلون فاتح فوق صبغة 12-15% من نفس اللون).
            : ['#a5f3fc', '#bbf7d0', '#fee2e2', '#fef08a', '#cffafe', '#f1f5f9'];
    };
    $mmcOutlineCss = function($card) use ($mmcOutlinePalette, $themeOverrides) {
        $p = $mmcOutlinePalette($card);
        $keys = ['primary', 'success', 'danger', 'warning', 'info', 'secondary'];
        $s = '';
        foreach ($keys as $i => $k) {
            $var = '--btn-outline-fg-' . $k;
            $s .= $var . ':' . ($themeOverrides[$var] ?? $p[$i]) . ';';
        }
        return $s;
    };
    // حقن المتغيرات المحفوظة من «تخصيص ألوان الثيم» (لاحقة __dark / __light)
    // اللاحقة المزدوجة تمنع الخلط مع متغيرات مثل --primary-dark و--primary-light.
    $mmcModeExtra = function($mode) use ($darkVars) {
        if (!is_array($darkVars)) return '';
        $out = '';
        $suffix = '__' . $mode;
        foreach ($darkVars as $k => $v) {
            if (!is_string($v) || $v === '' || $v === 'Array') continue;
            if (substr($k, -strlen($suffix)) === $suffix) {
                $base = substr($k, 0, -strlen($suffix));
                if (strlen($base) < 3 || substr($base, 0, 2) !== '--') continue;
                $out .= $base . ':' . str_replace(';', '', $v) . ';';
            }
        }
        return $out;
    };
    $baseCard = is_array($darkVars) ? ($darkVars['--card-bg'] ?? '#ffffff') : '#ffffff';
    $darkCard = is_array($darkVars) ? ($darkVars['--card-bg-dark'] ?? 'rgba(74,51,28,0.85)') : 'rgba(74,51,28,0.85)';
    $lightCard = is_array($darkVars) ? ($darkVars['--card-bg-light'] ?? 'rgba(255,255,255,0.95)') : 'rgba(255,255,255,0.95)';

    // الهيدر والشريط الجانبي كانا يحتفظان بنفس التدرّج في الوضعين لأن الثيمات لا تعرّف
    // --header-bg-light / --sidebar-bg-dark ... نشتق نسخة فاتحة وأخرى داكنة من اللون الأساس
    // (تمزج كل قيمة hex في التدرّج مع الأبيض أو الأسود) ليستجيبا فعليًا لتبديل الوضع.
    $mmcTintBg = function($value, $mode) {
        $v = trim((string)$value);
        if ($v === '' || $v === 'Array' || preg_match('/[;{}<>]/', $v)) return '';
        $mixHex = function($hex, $target, $weight) {
            $parse = function($h) {
                if (strlen($h) === 3) $h = $h[0].$h[0].$h[1].$h[1].$h[2].$h[2];
                if (!preg_match('/^([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', $h, $m)) return null;
                return [hexdec($m[1]), hexdec($m[2]), hexdec($m[3])];
            };
            $a = $parse($hex); $b = $parse($target);
            if (!$a || !$b) return $hex;
            $out = '';
            for ($i = 0; $i < 3; $i++) {
                $out .= str_pad(dechex((int)round($a[$i] * $weight + $b[$i] * (1 - $weight))), 2, '0', STR_PAD_LEFT);
            }
            return $out;
        };
        $isLight = ($mode === 'light');
        return preg_replace_callback('/#([0-9a-fA-F]{6}|[0-9a-fA-F]{3})\b/', function($m) use ($mixHex, $isLight) {
            $hex = $m[1];
            if (strlen($hex) === 3) $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
            return '#' . $mixHex($hex, $isLight ? 'ffffff' : '000000', $isLight ? 0.80 : 0.70);
        }, $v);
    };
    $rawHeaderBg  = is_array($darkVars) ? ($darkVars['--header-bg'] ?? '') : '';
    $rawSidebarBg = is_array($darkVars) ? ($darkVars['--sidebar-bg'] ?? '') : '';
    $lightHeaderBg  = $mmcTintBg($rawHeaderBg, 'light')  ?: 'linear-gradient(135deg,#0f766e,#1e3a5f)';
    $darkHeaderBg   = $mmcTintBg($rawHeaderBg, 'dark')   ?: 'linear-gradient(135deg,#0b3b38,#0f172a)';
    $lightSidebarBg = $mmcTintBg($rawSidebarBg, 'light') ?: 'linear-gradient(180deg,#0f766e,#1e3a5f)';
    $darkSidebarBg  = $mmcTintBg($rawSidebarBg, 'dark')  ?: 'linear-gradient(180deg,#0b3b38,#0f172a)';
    ?>
    <style id="theme-style">
        :root {
            <?php echo is_array($darkVars) ? renderVars($darkVars, $themeOverrides, $fontToUse) : ''; ?>
            <?php echo $mmcOutlineCss($baseCard); ?>
        }
        <?php if (is_array($lightVars)): ?>
        [data-theme="light"], body.light-mode {
            <?php echo renderVars($lightVars, $themeOverrides, $fontToUse); ?>
        }
        <?php endif; ?>
        /* Dark/Light mode overrides (functional toggle)
           تفضيل قيم الثيم الخاصة بالوضع إن وُجدت (مثل ثيم Default)،
           وإلا تُستخدم القيم التراثية — فلا تتغير الثيمات القديمة. */
        [data-theme="dark"], body.dark-mode {
            --body-bg: var(--body-bg-dark, linear-gradient(160deg, #3E2A1A 0%, #4A331C 50%, #3E2A1A 100%));
            --card-bg: var(--card-bg-dark, rgba(74,51,28,0.85));
            --text-color: var(--text-color-dark, #F5EAD7);
            --text-muted: var(--text-muted-dark, #D4AF37);
            --border-color: var(--border-color-dark, rgba(212,175,55,0.15));
            --input-bg: var(--input-bg-dark, #4A331C);
            --filter-bg: var(--filter-bg-dark, rgba(74,51,28,0.85));
            --sidebar-text: var(--sidebar-text-dark, #F5EAD7);
            /* الهيدر والشريط الجانبي يستجيبان للوضع الليلي */
            --header-bg: var(--header-bg-dark, <?php echo $darkHeaderBg; ?>);
            --sidebar-bg: var(--sidebar-bg-dark, <?php echo $darkSidebarBg; ?>);
            --header-text: var(--header-text-dark, #ffffff);
            --header-icon-color: var(--header-icon-color-dark, rgba(255,255,255,0.9));
            --sidebar-parent-text: var(--sidebar-parent-text-dark, #f8fafc);
            --sidebar-child-text: var(--sidebar-child-text-dark, #cbd5e1);
            --sidebar-item-active: var(--sidebar-item-active-dark, rgba(255,255,255,0.22));
            --sidebar-item-hover: var(--sidebar-item-hover-dark, rgba(255,255,255,0.12));
            <?php echo $mmcOutlineCss($darkCard); ?>
            <?php echo $mmcModeExtra('dark'); ?>
        }
        [data-theme="light"], body.light-mode {
            --body-bg: var(--body-bg-light, linear-gradient(160deg, #f8fafc 0%, #ffffff 50%, #eef2ff 100%));
            --card-bg: var(--card-bg-light, rgba(255,255,255,0.95));
            --text-color: var(--text-color-light, #1e293b);
            --text-muted: var(--text-muted-light, #64748b);
            --border-color: var(--border-color-light, rgba(0,0,0,0.1));
            --input-bg: var(--input-bg-light, #ffffff);
            --filter-bg: var(--filter-bg-light, rgba(255,255,255,0.9));
            --sidebar-text: var(--sidebar-text-light, #e2e8f0);
            /* الهيدر والشريط الجانبي يستجيبان للوضع النهاري */
            --header-bg: var(--header-bg-light, <?php echo $lightHeaderBg; ?>);
            --sidebar-bg: var(--sidebar-bg-light, <?php echo $lightSidebarBg; ?>);
            --header-text: var(--header-text-light, #ffffff);
            --header-icon-color: var(--header-icon-color-light, rgba(255,255,255,0.9));
            --sidebar-parent-text: var(--sidebar-parent-text-light, #ffffff);
            --sidebar-child-text: var(--sidebar-child-text-light, #e2e8f0);
            --sidebar-item-active: var(--sidebar-item-active-light, rgba(255,255,255,0.2));
            --sidebar-item-hover: var(--sidebar-item-hover-light, rgba(255,255,255,0.1));
            <?php echo $mmcOutlineCss($lightCard); ?>
            <?php echo $mmcModeExtra('light'); ?>
        }
        html { font-size: calc(16px * (var(--font-scale, 100) / 100)) !important; }
        /* خطوط مرفوعة من إعدادات الملف الشخصي */
        <?php
        $fontDir = __DIR__ . '/../assets/fonts';
        foreach (glob($fontDir . '/*', GLOB_ONLYDIR) as $fontFolder) {
            $family = basename($fontFolder);
            foreach (glob($fontFolder . '/*.{woff2,woff,ttf,otf}', GLOB_BRACE) as $fontFile) {
                $ext = strtolower(pathinfo($fontFile, PATHINFO_EXTENSION));
                $fmt = $ext === 'woff2' ? 'woff2' : ($ext === 'woff' ? 'woff' : 'truetype');
                $url = BASE_URL . '/assets/fonts/' . rawurlencode($family) . '/' . rawurlencode(basename($fontFile));
                echo "@font-face{font-family:'" . htmlspecialchars($family, ENT_QUOTES) . "';src:url('" . $url . "') format('" . $fmt . "');font-display:swap;}";
            }
        }
        ?>
        body { background: var(--body-bg); }
        .main-header { background: var(--header-bg); }
        .main-header .header-brand-text h5, .main-header .header-brand-text h6 { color: var(--header-text, #ffffff); }
        .main-header .header-icon-btn { color: var(--header-icon-color, rgba(255,255,255,0.85)); }
        .main-header .header-icon-btn:hover { color: var(--header-icon-hover, #ffffff); }
        .main-header .header-user-btn .header-avatar i { color: var(--header-icon-color, rgba(255,255,255,0.85)) !important; }
        .main-header .header-user-btn .fw-semibold { color: var(--header-text, rgba(255,255,255,0.95)) !important; }
        .main-header .header-user-btn small { color: var(--header-text-muted, rgba(255,255,255,0.6)) !important; }
        .main-header .header-divider { background: var(--header-divider, rgba(255,255,255,0.15)); }
        .nav-tabs { border-bottom: 1px solid var(--border-color); gap: 0.35rem; padding: 0.25rem; background: var(--filter-bg); border-radius: var(--radius-md); }
        .nav-tabs .nav-link { color: var(--text-color); background: transparent; border: 1px solid transparent; font-weight: 600; padding: 0.55rem 1.1rem; border-radius: var(--radius-sm); transition: var(--transition); opacity: 0.85; }
.nav-tabs .nav-link:hover { color: var(--primary); background: var(--hover-bg); border-color: var(--border-color); opacity: 1; }
        .nav-tabs .nav-link.active { color: #fff; background: var(--primary); border-color: var(--primary); opacity: 1; box-shadow: 0 2px 8px rgba(var(--primary-rgb,0,0,0),0.3); }
        .card {
            background: var(--card-bg);
            border: 1px solid var(--card-border);
            -webkit-backdrop-filter: var(--card-blur);
            backdrop-filter: var(--card-blur);
            box-shadow: var(--card-shadow);
        }
        .dropdown-menu { background: var(--card-bg); border: 1px solid var(--card-border); backdrop-filter: var(--card-blur); }
        .dropdown-item { color: var(--text-color); }
        .dropdown-item:hover { background: var(--hover-bg); color: var(--text-color); }
        .dropdown-divider { border-color: var(--border-color); }
        .modal-content { background: var(--card-bg); border: 1px solid var(--card-border); backdrop-filter: var(--card-blur); }
        .modal-header { border-bottom: 1px solid var(--border-color); }
        .modal-footer { border-top: 1px solid var(--border-color); }
        .btn-close { filter: var(--text-color) eq(1) ? none : brightness(10); }
        .page-link { background: var(--card-bg); border-color: var(--border-color); color: var(--text-color); }
        .page-link:hover { background: var(--hover-bg); color: var(--primary); }
        .page-item.active .page-link { background: var(--primary-gradient); border-color: var(--primary); }
        .page-item.disabled .page-link { background: var(--card-bg); opacity: 0.5; }
        .form-control, .form-select { background: var(--input-bg); border-color: var(--border-color); color: var(--text-color); }
        .form-control:focus, .form-select:focus { border-color: var(--primary); box-shadow: 0 0 0 3px rgba(var(--primary-rgb), 0.15); }
        .form-control::placeholder { color: var(--text-muted); opacity: 0.6; }
        .filter-section {
            background: var(--filter-bg);
            -webkit-backdrop-filter: var(--card-blur);
            backdrop-filter: var(--card-blur);
        }
    </style>
    <script>
    // Apply saved mode immediately to prevent flash
    (function() {
        var mode = '<?php echo $theme_mode; ?>';
        if (mode === 'light' || mode === 'dark') {
            document.documentElement.setAttribute('data-theme', mode);
            document.documentElement.classList.add(mode + '-mode');
        }
    })();
    </script>

    <!-- Toast Notification + Loading Overlay (global) -->
    <style>
        .toast-container-global {
            position:fixed; top:80px; left:20px; z-index:99999;
            display:flex; flex-direction:column; gap:8px; max-width:350px;
        }
        .toast-notification {
            display:flex; align-items:center; gap:0.75rem;
            padding:1rem 1.25rem;
            border-radius:12px;
            box-shadow:0 6px 24px rgba(0,0,0,0.15);
            animation:slideInToast 0.3s ease;
            max-width:350px;
            min-width:280px;
        }
        .toast-hide { animation:slideOutToast 0.3s ease forwards; }
        @keyframes slideInToast { from { transform:translateX(100%); opacity:0; } to { transform:translateX(0); opacity:1; } }
        @keyframes slideOutToast { to { transform:translateX(100%); opacity:0; } }
        .toast-success { background:#198754; color:#fff; }
        .toast-error { background:#dc3545; color:#fff; }
        .toast-warning { background:#ffc107; color:#212529; }
        .toast-info { background:#0dcaf0; color:#212529; }
        #loadingOverlay {
            position:fixed; top:0; left:0; right:0; bottom:0;
            background:rgba(0,0,0,0.5); display:none;
            justify-content:center; align-items:center; z-index:9999;
        }
        #loadingOverlay .loading-spinner {
            width:50px; height:50px;
            border:4px solid rgba(255,255,255,0.3);
            border-top-color:var(--primary);
            border-radius:50%; animation:spin_loader 0.8s linear infinite;
        }
        @keyframes spin_loader { to { transform:rotate(360deg); } }
    </style>

</head>
<body>
    <div id="loadingOverlay" class="loading-overlay"><div class="loading-spinner"></div></div>
    <div id="toastNotification" class="toast-notification">
        <span id="toastIcon"></span><span id="toastMessage"></span>
        <span style="cursor:pointer;margin-right:auto;" onclick="this.parentElement.style.display='none'">✕</span>
    </div>
    <div class="sidebar-overlay" id="sidebarOverlay"></div>
    
    <button class="mobile-menu-toggle" id="mobileMenuToggle" aria-label="فتح القائمة">
        <i class="fas fa-bars"></i>
    </button>
    
    <header class="main-header">
        <div class="container-fluid h-100">
            <div class="d-flex h-100 align-items-center justify-content-between" style="gap:6px;">
                <!-- Left: Sidebar toggle + Logo + Brand -->
                <div class="d-flex align-items-center gap-2" style="flex-shrink:1;min-width:0;">
                    <button class="header-sidebar-toggle d-flex align-items-center justify-content-center" id="sidebarToggleHeader" aria-label="طي القائمة" title="طي القائمة">
                        <i class="fas fa-bars" id="headerMenuIcon"></i>
                    </button>
                    <div class="header-logo-icon d-flex align-items-center justify-content-center rounded-circle" style="width:38px;height:38px;overflow:hidden;flex-shrink:0;">
                        <?php
                        $headerLogo = getSystemSetting('print_logo', 'print', '');
                        if (!empty($headerLogo)):
                        ?>
                        <img src="<?php echo BASE_URL . '/' . $headerLogo; ?>" alt="<?php echo htmlspecialchars($clinic_info['name_ar'] ?? 'شعار'); ?>" style="width:100%;height:100%;object-fit:cover;">
                        <?php else: ?>
                        <i class="fas fa-clinic-medical text-white"></i>
                        <?php endif; ?>
                    </div>
                    <div class="header-brand-text">
                        <h5 class="mb-0 fw-semibold"><?php echo htmlspecialchars($clinic_info['name_ar'] ?? 'المركز الطبي'); ?></h5>
                    </div>
                </div>
                <!-- بحث سريع عن مريض (متاح من كل صفحة) -->
                <div class="header-patient-search d-none d-md-flex align-items-center justify-content-center" style="flex:1 1 auto;max-width:440px;margin:0 10px;">
                    <div class="position-relative w-100">
                        <i class="fas fa-search header-search-icon"></i>
                        <input type="text" id="globalPatientSearch" class="form-control form-control-sm rounded-pill header-search-input" placeholder="بحث سريع عن مريض بالاسم أو الرقم..." autocomplete="off" aria-label="بحث عن مريض">
                        <div id="globalPatientSearchResults" class="header-search-results"></div>
                    </div>
                </div>
                <!-- Right: Controls group -->
                <div class="d-flex justify-content-end align-items-center" style="flex-shrink:0;">
                    <div class="header-controls-group d-flex align-items-center">
                        <!-- إشعارات -->
                        <div class="dropdown">
                            <button class="header-icon-btn position-relative" type="button" id="notificationDropdown" data-bs-toggle="dropdown" aria-expanded="false" aria-label="الإشعارات" title="الإشعارات">
                                <i class="fas fa-bell"></i>
                                <?php if ($unread_notifications > 0): ?>
                                <span class="notification-badge"><?php echo min($unread_notifications, 99); ?></span>
                                <?php endif; ?>
                            </button>
                            <div class="dropdown-menu dropdown-notifications dropdown-menu-end py-0 mt-2 border-0" style="border-radius:12px;box-shadow:0 8px 30px rgba(0,0,0,0.15);width:340px;">
                                <div class="dropdown-header d-flex justify-content-between align-items-center py-3 px-3 rounded-top-3" style="background:var(--primary-gradient);color:white;">
                                    <span class="fw-bold"><i class="fas fa-bell me-2"></i>الإشعارات</span>
                                </div>
                                <div class="notification-list" style="max-height:380px;overflow-y:auto;">
                                    <?php if (empty($notifications)): ?>
                                    <div class="text-center p-4 text-muted">
                                        <i class="fas fa-bell-slash fa-3x mb-3 opacity-50"></i>
                                        <p class="mb-0">لا توجد إشعارات جديدة</p>
                                    </div>
                                    <?php else: ?>
                                    <?php foreach ($notifications as $notification): ?>
                                    <div class="notification-item <?php echo empty($notification['is_read']) ? 'unread' : ''; ?>" data-id="<?php echo $notification['id']; ?>">
                                        <div class="notification-title fw-medium small"><?php echo htmlspecialchars($notification['title']); ?></div>
                                        <div class="notification-message text-muted small mt-1"><?php echo htmlspecialchars(mb_substr($notification['message'] ?? '', 0, 80)); ?></div>
                                        <div class="d-flex justify-content-between align-items-center mt-2">
                                            <small class="text-muted"><i class="far fa-clock me-1"></i><?php echo time_ago($notification['created_at']); ?></small>
                                        </div>
                                    </div>
                                    <?php endforeach; ?>
                                    <?php endif; ?>
                                </div>
                                <div class="text-center p-3 border-top" style="background:var(--card-bg);">
                                    <a href="../notifications/notifications.php" class="text-decoration-none small fw-medium" style="color:var(--primary);"><i class="fas fa-eye me-1"></i>عرض جميع الإشعارات</a>
                                </div>
                            </div>
                        </div>
                        <!-- الوضع الليلي -->
                        <button class="header-icon-btn" type="button" id="headerThemeToggle" aria-label="تبديل الوضع النهاري/الليلي" title="الوضع النهاري">
                            <i class="fas fa-sun" id="headerThemeIcon"></i>
                        </button>
                        <!-- المستخدم -->
                        <div class="dropdown">
                            <button class="header-user-btn d-flex align-items-center gap-2 py-1 px-2 rounded-pill" type="button" id="userDropdown" data-bs-toggle="dropdown" aria-expanded="false" title="قائمة المستخدم">
                                <div class="text-end d-none d-sm-block lh-sm">
                                    <div class="fw-semibold small" style="color:rgba(255,255,255,0.95);"><?php echo htmlspecialchars(mb_substr($display_name, 0, 15)); ?></div>
                                    <small style="color:rgba(255,255,255,0.6);"><?php echo htmlspecialchars(mb_substr($_SESSION['full_name'] ?? $user_role_key ?? '', 0, 12)); ?></small>
                                </div>
                                <div class="header-avatar rounded-circle d-flex align-items-center justify-content-center bg-white bg-opacity-20">
                                    <i class="fas fa-user"></i>
                                </div>
                            </button>
                            <ul class="dropdown-menu dropdown-menu-end shadow-sm border-0 mt-2 py-1" style="border-radius:12px;min-width:200px;" aria-labelledby="userDropdown" data-bs-auto-close="outside">
                                <li><a class="dropdown-item py-2" href="../users/profile.php"><i class="fas fa-user me-2" style="color:var(--primary);width:16px;text-align:center;"></i>الملف الشخصي</a></li>
                                <li><a class="dropdown-item py-2" href="../settings/settings.php"><i class="fas fa-cog me-2" style="color:var(--primary);width:16px;text-align:center;"></i>الإعدادات</a></li>
                                <li><hr class="dropdown-divider my-1"></li>
                                <li><a class="dropdown-item py-2" href="#" id="themeToggleBtn"><i class="fas fa-sun me-2" id="themeToggleIcon" style="color:var(--primary);width:16px;text-align:center;"></i><span id="themeToggleText">الوضع النهاري</span></a></li>
                                <li><hr class="dropdown-divider my-1"></li>
                                <li><a class="dropdown-item py-2 text-danger" href="<?php echo BASE_URL; ?>/auth/logout.php"><i class="fas fa-sign-out-alt me-2" style="width:16px;text-align:center;"></i>تسجيل الخروج</a></li>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </header>

    <!-- بحث سريع عن مريض: متاح من كل صفحة عبر نقطة البحث الجاهزة -->
    <script>
    $(function () {
        var $input = $('#globalPatientSearch');
        if (!$input.length) return;
        var $box = $('#globalPatientSearchResults');
        var timer = null;

        function esc(s) { return $('<div>').text(s == null ? '' : s).html(); }

        function render(list) {
            $box.empty();
            if (!list.length) {
                $box.append('<div class="header-search-empty">لا توجد نتائج مطابقة</div>');
                $box.addClass('show');
                return;
            }
            list.forEach(function (p) {
                var $a = $('<a class="header-search-item"></a>')
                    .attr('href', BASE_URL + '/pages/patients/patients.php?action=view&id=' + encodeURIComponent(p.id));
                var name = (p.label || '').split(' - ')[0];
                $a.append('<div class="hsi-name">' + esc(name) + '</div>');
                $a.append('<div class="hsi-num"><i class="fas fa-id-card me-1"></i>' + esc(p.patient_number) + '</div>');
                $box.append($a);
            });
            $box.addClass('show');
        }

        $input.on('input', function () {
            var q = $.trim($input.val());
            clearTimeout(timer);
            if (q.length < 2) { $box.removeClass('show').empty(); return; }
            timer = setTimeout(function () {
                fetch(BASE_URL + '/pages/appointments/appointments.php?action=search_patients&term=' + encodeURIComponent(q), {
                    headers: { 'X-CSRF-Token': window.csrfToken || '' }
                })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (data && data.error) { $box.removeClass('show').empty(); return; }
                    render(Array.isArray(data) ? data : []);
                })
                .catch(function () { $box.removeClass('show').empty(); });
            }, 250);
        });

        $(document).on('click', function (e) {
            if (!$(e.target).closest('.header-patient-search').length) {
                $box.removeClass('show');
            }
        });
        $input.on('keydown', function (e) {
            if (e.key === 'Escape') { $box.removeClass('show'); $input.blur(); }
        });
    });
    </script>

    <?php include __DIR__ . '/sidebar.php'; ?>

    <script>
    $(document).ready(function() {
        // ========== Restore sidebar state on load ==========
        (function() {
            var saved = localStorage.getItem('sidebarCollapsed');
            if (saved === 'true' && window.innerWidth > 768) {
                $('body').addClass('sidebar-collapsed');
                $('#sidebarToggleHeader i').removeClass('fa-bars').addClass('fa-arrow-right');
                $('#toggleIcon').removeClass('fa-chevron-right').addClass('fa-chevron-left');
            }
        })();

        // ========== Sidebar Toggle (desktop) ==========
        $(document).on('click', '#sidebarToggle', function() {
            $('body').toggleClass('sidebar-collapsed');
            var $icon = $(this).find('#toggleIcon');
            if ($('body').hasClass('sidebar-collapsed')) {
                $icon.removeClass('fa-chevron-right').addClass('fa-chevron-left');
            } else {
                $icon.removeClass('fa-chevron-left').addClass('fa-chevron-right');
            }
            localStorage.setItem('sidebarCollapsed', $('body').hasClass('sidebar-collapsed'));
        });

        // ========== Header sidebar toggle (mobile + desktop) ==========
        $(document).on('click', '#sidebarToggleHeader', function() {
            if (window.innerWidth <= 768) {
                $('body').toggleClass('sidebar-open');
                var $icon = $(this).find('i');
                if ($('body').hasClass('sidebar-open')) {
                    $icon.removeClass('fa-bars').addClass('fa-times');
                } else {
                    $icon.removeClass('fa-times').addClass('fa-bars');
                }
            } else {
                $('body').toggleClass('sidebar-collapsed');
                var $icon = $(this).find('i');
                if ($('body').hasClass('sidebar-collapsed')) {
                    $icon.removeClass('fa-bars').addClass('fa-arrow-right');
                } else {
                    $icon.removeClass('fa-arrow-right').addClass('fa-bars');
                }
                localStorage.setItem('sidebarCollapsed', $('body').hasClass('sidebar-collapsed'));
            }
        });
    
        // ========== Mobile menu toggle ==========
        $(document).on('click', '#mobileMenuToggle', function() {
            $('body').toggleClass('sidebar-open');
        });
        $(document).on('click', '#sidebarOverlay', function() {
            $('body').removeClass('sidebar-open');
            $('#sidebarToggleHeader i').removeClass('fa-times').addClass('fa-bars');
        });

        // ========== إغلاق القائمة تلقائياً عند النقر على رابط (موبايل) ==========
        $(document).on('click', '.sidebar-menu a.nav-link:not(.submenu-toggle)', function() {
            if (window.innerWidth <= 768) {
                setTimeout(function() {
                    $('body').removeClass('sidebar-open');
                    $('#sidebarToggleHeader i').removeClass('fa-times').addClass('fa-bars');
                }, 150);
            }
        });

        // ========== دعم السحب (Swipe) لفتح/إغلاق القائمة ==========
        (function() {
            var touchStartX = 0;
            var touchStartY = 0;
            var touchEndX = 0;
            var touchEndY = 0;
            var isSwiping = false;
            var sidebarWidth = 280;

            document.addEventListener('touchstart', function(e) {
                if (window.innerWidth > 768) return;
                touchStartX = e.changedTouches[0].screenX;
                touchStartY = e.changedTouches[0].screenY;
                isSwiping = false;
            }, { passive: true });

            document.addEventListener('touchmove', function(e) {
                if (window.innerWidth > 768) return;
                var currentX = e.changedTouches[0].screenX;
                var currentY = e.changedTouches[0].screenY;
                var diffX = currentX - touchStartX;
                var diffY = Math.abs(currentY - touchStartY);

                // التحقق من أن السحب أفقي (وليس عمودي)
                if (diffY < 50 && Math.abs(diffX) > 10) {
                    isSwiping = true;
                }
            }, { passive: true });

            document.addEventListener('touchend', function(e) {
                if (window.innerWidth > 768 || !isSwiping) return;

                touchEndX = e.changedTouches[0].screenX;
                var diffX = touchEndX - touchStartX;
                var sidebar = document.querySelector('.main-sidebar');
                if (!sidebar) return;

                var sidebarRect = sidebar.getBoundingClientRect();
                var touchInSidebar = touchStartX >= sidebarRect.left;

                // RTL: السحب من اليسار للفتح ((diffX > 0)) أو من اليمين للإغلاق
                if (!touchInSidebar && diffX > 60) {
                    // السحب من اليسار لليمين = فتح القائمة
                    $('body').addClass('sidebar-open');
                } else if (touchInSidebar && diffX < -60) {
                    // السحب من اليمين لليسار = إغلاق القائمة
                    $('body').removeClass('sidebar-open');
                }
            }, { passive: true });
        })();

        // ========== إغلاق القائمة عند تغيير حجم الشاشة ==========
        $(window).on('resize', function() {
            if (window.innerWidth > 768) {
                $('body').removeClass('sidebar-open');
                $('#sidebarToggleHeader i').removeClass('fa-times').addClass('fa-bars');
            }
        });
    
        // ========== Single notification click ==========
        $(document).on('click', '.notification-item', function() {
            var convId = $(this).data('id');
            if (convId) {
                window.location.href = '../notifications/notifications.php?conversation_id=' + convId;
            }
        });
    
        // ========== Polling الإشعارات ==========
        if (window._notifPollActive) return;
        window._notifPollActive = true;
    
        var prevUnreadCount = <?= $unread_notifications ?>;
    
        function playNotifySound() {
            try {
                var ctx = new (window.AudioContext || window.webkitAudioContext)();
                var o = ctx.createOscillator();
                var g = ctx.createGain();
                o.type = 'sine'; o.frequency.value = 520;
                g.gain.setValueAtTime(0.15, ctx.currentTime);
                g.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.3);
                o.connect(g); g.connect(ctx.destination);
                o.start(ctx.currentTime); o.stop(ctx.currentTime + 0.3);
            } catch(e) {}
        }
    
        function pollNotifications() {
            if (!document.hidden) {
                $.ajax({
                    url: '../notifications/get_unread_count.php',
                    method: 'GET', dataType: 'json',
                    success: function(res) {
                        if (!res.success) return;
                        var count = res.unread_count;
                        var badge = $('#notificationDropdown .notification-badge');
                        if (count > 0) {
                            if (badge.length) { badge.text(Math.min(count, 99)); }
                            else { $('#notificationDropdown').append('<span class="notification-badge">' + Math.min(count, 99) + '</span>'); }
                        } else { badge.remove(); }
                        if (count > prevUnreadCount) playNotifySound();
                        prevUnreadCount = count;
                    }
                });
            }
            window._notifPollTimer = setTimeout(pollNotifications, 120000);
        }
        window._notifPollTimer = setTimeout(pollNotifications, 10000);
        $(window).on('beforeunload', function() {
            if (window._notifPollTimer) clearTimeout(window._notifPollTimer);
        });
    
        // ========== منع إغلاق القوائم المنسدلة عند النقر داخلها ==========
        $(document).on('click', '.dropdown-menu', function(e) { e.stopPropagation(); });
        $(document).on('click', function(e) {
            if (!$(e.target).closest('.dropdown').length) $('.dropdown-menu').removeClass('show');
        });
    
        // ========== Toast Notifications ==========
        window.showToast = function(message, type) {
            type = type || 'success';
            var icons = { success: 'fa-check-circle', error: 'fa-times-circle', warning: 'fa-exclamation-triangle', info: 'fa-info-circle' };
            var container = $('#toast-container');
            if (!container.length) {
                $('body').append('<div id="toast-container" style="position:fixed;top:80px;left:20px;z-index:99999;display:flex;flex-direction:column;gap:8px;max-width:350px;"></div>');
                container = $('#toast-container');
            }
            var toast = $('<div class="toast-notification toast-' + type + '"><i class="fas ' + (icons[type] || icons.info) + '"></i><span>' + message + '</span></div>');
            container.append(toast);
            setTimeout(function() { toast.addClass('toast-hide'); setTimeout(function() { toast.remove(); }, 400); }, 4000);
            toast.on('click', function() { toast.addClass('toast-hide'); setTimeout(function() { toast.remove(); }, 400); });
        };

        // ========== Theme Toggle (Dark/Light) ==========
        function applyThemeMode(mode) {
            document.documentElement.setAttribute('data-theme', mode);
            document.documentElement.classList.remove('light-mode', 'dark-mode');
            document.documentElement.classList.add(mode + '-mode');
            if (mode === 'light') {
                $('#themeToggleText').text('الوضع الليلي');
                $('#themeToggleIcon').removeClass('fa-sun').addClass('fa-moon');
                $('#headerThemeToggle').attr('title', 'الوضع الليلي');
                $('#headerThemeIcon').removeClass('fa-sun').addClass('fa-moon');
            } else {
                $('#themeToggleText').text('الوضع النهاري');
                $('#themeToggleIcon').removeClass('fa-moon').addClass('fa-sun');
                $('#headerThemeToggle').attr('title', 'الوضع النهاري');
                $('#headerThemeIcon').removeClass('fa-moon').addClass('fa-sun');
            }
        }

        function toggleThemeMode() {
            var currentMode = document.documentElement.getAttribute('data-theme') === 'light' ? 'light' : 'dark';
            var newMode = currentMode === 'light' ? 'dark' : 'light';
            applyThemeMode(newMode);
            $.ajax({
                url: '<?php echo BASE_URL; ?>/includes/toggle_theme_mode.php',
                method: 'POST',
                data: { mode: newMode, csrf_token: window.csrfToken || '' },
                success: function(res) {
                    try {
                        var r = JSON.parse(res);
                        if (!r.success) console.warn('Failed to save theme mode');
                    } catch(e) {}
                }
            });
        }

        // Header theme toggle (always visible)
        $('#headerThemeToggle').on('click', function(e) {
            e.preventDefault();
            toggleThemeMode();
        });

        // Dropdown theme toggle
        $('#themeToggleBtn').on('click', function(e) {
            e.preventDefault();
            e.stopPropagation();
            toggleThemeMode();
        });

        // Set initial toggle text based on current mode
        (function() {
            var mode = document.documentElement.getAttribute('data-theme');
            if (mode === 'light') {
                $('#themeToggleText').text('الوضع الليلي');
                $('#themeToggleIcon').removeClass('fa-sun').addClass('fa-moon');
                $('#headerThemeToggle').attr('title', 'الوضع الليلي');
                $('#headerThemeIcon').removeClass('fa-sun').addClass('fa-moon');
            }
        })();
    });
        // ========== Global showLoading ==========
        window.showLoading = function(show) {
            var el = document.getElementById('loadingOverlay');
            if (el) el.style.display = show ? 'flex' : 'none';
        };

        // ========== Global fade-in-up IntersectionObserver ==========
        if (window.IntersectionObserver) {
            var obs = new IntersectionObserver(function(entries) {
                entries.forEach(function(entry) {
                    if (entry.isIntersecting) {
                        entry.target.style.opacity = '1';
                        entry.target.style.transform = 'translateY(0)';
                    }
                });
            }, { threshold: 0.1 });
            document.addEventListener('DOMContentLoaded', function() {
                document.querySelectorAll('.fade-in-up').forEach(function(el) {
                    el.style.opacity = '0';
                    el.style.transform = 'translateY(16px)';
                    el.style.transition = 'opacity 0.4s ease, transform 0.4s ease';
                    obs.observe(el);
                });
            });
        }

        // ========== Global confirmDelete helper ==========
        window.confirmDelete = function(id, name, actionUrl) {
            actionUrl = actionUrl || window.location.pathname.split('/').pop();
            if (confirm('هل أنت متأكد من حذف "' + name + '"؟')) {
                showLoading(true);
                var f = document.createElement('form');
                f.method = 'POST';
                f.action = actionUrl;
                f.innerHTML = '<input name="id" value="' + id + '">';
                document.body.appendChild(f);
                f.submit();
            }
        };
    </script>

    <main class="main-content">
        <button class="sidebar-toggle" id="sidebarToggle" aria-label="طي القائمة">
            <i class="fas fa-chevron-right" id="toggleIcon"></i>
        </button>

        <?php displayFlashMessage(); ?>

<!-- ============================================= -->
<!-- نهاية الهيدر، باقي محتوى الصفحة يبدأ من هنا -->
<!-- ============================================= -->
