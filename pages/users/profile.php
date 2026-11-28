<?php
// pages/users/profile.php - ملف تعريف المستخدم مع إمكانية تعديل كلمة المرور

// منع الوصول المباشر
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

// تضمين ملف الإعدادات الرئيسي
require_once '../../config/config.php';
require_once '../../includes/contrast_audit.php';

// التحقق من تسجيل الدخول (التحقق موجود داخل header.php، لكن نضعه هنا احتياطاً)
if (!isset($_SESSION['user_id'])) {
    header('Location: ../../auth/login.php');
    exit;
}

// يجب أن يكون المستخدم قادراً على رؤية وتعديل ملفه الشخصي دائمًا
// يمكن إضافة صلاحية خاصة إذا أردت، لكن عادةً هي صلاحية ممنوحة للجميع.

$currentUserId = (int)$_SESSION['user_id'];
$message = '';
$error = '';

// جلب قائمة الثيمات المتاحة
$styles = [];
try {
    $stmt = $pdo->query("SELECT style_key, style_name_ar, css_variables FROM styles WHERE is_active = 1 ORDER BY sort_order ASC");
    $styles = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    error_log("Error loading styles: " . $e->getMessage());
}

// Themes are loaded from styles table (DB) only
if (empty($styles)) {
    $styles = [];
}

// Custom target theme for color editing
$customTarget = $_GET['custom_theme'] ?? ($_SESSION['style_name'] ?? 'default');

// إعدادات الخط الحالية للثيم المُحرَّر
$fontTargetTheme = $_GET['color_theme'] ?? $_GET['custom_theme'] ?? null;
if (!$fontTargetTheme && isset($_SESSION['user_id'])) {
    try {
        $st = $pdo->prepare("SELECT style_name FROM users WHERE id = ?");
        $st->execute([$_SESSION['user_id']]);
        $fontTargetTheme = $st->fetchColumn() ?: ($_SESSION['style_name'] ?? 'default');
    } catch (Exception $e) {
        $fontTargetTheme = $_SESSION['style_name'] ?? 'default';
    }
}
if (!$fontTargetTheme) $fontTargetTheme = 'default';
$_fontOverrides = $_SESSION['theme_overrides'] ?? [];
$fontSettings = isset($_fontOverrides['--font-family']) ? $_fontOverrides : ($_fontOverrides[$fontTargetTheme] ?? []);
$fontThemeVars = [];
foreach ($styles as $_st) { if ($_st['style_key'] === $fontTargetTheme) { $fontThemeVars = json_decode($_st['css_variables'], true) ?: []; break; } }
$currentFont = $fontSettings['--font-family'] ?? ($fontThemeVars['--font-family'] ?? 'Tajawal');
$currentScale = (int)($fontSettings['--font-scale'] ?? ($fontThemeVars['--font-scale'] ?? 100));
$fontChoices = [
    'Tajawal'=>'Tajawal', 'Cairo'=>'Cairo', 'Almarai'=>'Almarai',
    'Noto Kufi Arabic'=>'Noto Kufi Arabic', 'Noto Naskh Arabic'=>'Noto Naskh Arabic',
    'Readex Pro'=>'Readex Pro', 'Markazi Text'=>'Markazi Text', 'MF SADU'=>'MF SADU (Be Center)',
];
foreach (glob(__DIR__ . '/../../assets/fonts/*', GLOB_ONLYDIR) as $_fd) {
    $_fn = basename($_fd);
    if (!isset($fontChoices[$_fn])) $fontChoices[$_fn] = $_fn . ' (خط مرفوع)';
}
$customTargetVars = [];
foreach ($styles as $st) {
    if ($st['style_key'] === $customTarget) { $customTargetVars = json_decode($st['css_variables'], true) ?: []; break; }
}

// ===== فحص تباين النصوص والخلفيات (لتبويب المظهر) =====
$contrastThemeKey = $_GET['contrast_theme'] ?? ($_SESSION['style_name'] ?? 'default');
$contrastMode = (($_GET['contrast_mode'] ?? 'light') === 'dark') ? 'dark' : 'light';
$contrastThemeVars = [];
$contrastThemeName = $contrastThemeKey;
foreach ($styles as $st) {
    if ($st['style_key'] === $contrastThemeKey) {
        $contrastThemeVars = json_decode($st['css_variables'], true) ?: [];
        $contrastThemeName = !empty($st['style_name_ar']) ? $st['style_name_ar'] : $st['style_key'];
        break;
    }
}
$_co = $_SESSION['theme_overrides'] ?? [];
if (isset($_co['--primary']) || isset($_co['--font-family'])) {
    $contrastThemeVars = array_merge($contrastThemeVars, $_co);
} elseif (!empty($_co[$contrastThemeKey])) {
    $contrastThemeVars = array_merge($contrastThemeVars, $_co[$contrastThemeKey]);
}
$contrastBoth = [];
foreach (['light', 'dark'] as $_m) {
    $_c = mmcContrastChecks($contrastThemeVars, $_m);
    $_css = '';
    foreach ($_c['vars'] as $_k => $_v) {
        if (is_string($_v) && $_v !== '') $_css .= $_k . ':' . str_replace(';', '', $_v) . ';';
    }
    $contrastBoth[$_m] = [
        'css'  => $_css,
        'rows' => $_c['rows'],
        'pass' => count(array_filter($_c['rows'], function($r) { return $r['ok']; })),
        'total'=> count($_c['rows']),
    ];
}
$contrast = $contrastBoth[$contrastMode];
$contrastVarsCss = $contrast['css'];
$contrastPass = $contrast['pass'];

// ===== تخصيص شامل لألوان الثيم (محفوظ في قاعدة البيانات) =====
$colorCatalog = [
    'الخلفيات' => [
        '--body-bg'=>'خلفية الصفحة', '--card-bg'=>'خلفية البطاقات', '--input-bg'=>'خلفية الحقول',
        '--filter-bg'=>'خلفية الفلاتر', '--hover-bg'=>'لون التحويم', '--table-stripe'=>'صفوف الجدول',
        '--sidebar-bg'=>'خلفية القائمة', '--header-bg'=>'خلفية الهيدر',
    ],
    'العناوين والنصوص' => [
        '--text-color'=>'النص الأساسي', '--text-muted'=>'النص الوصفي/الخافت', '--heading-color'=>'ألوان العناوين',
        '--sidebar-text'=>'نص القائمة', '--sidebar-parent-text'=>'نص الأقسام الرئيسية',
        '--sidebar-child-text'=>'نص الأقسام الفرعية', '--header-text'=>'نص الهيدر',
    ],
    'البيانات والرسائل' => [
        '--border-color'=>'الحدود', '--card-border'=>'حدود البطاقات', '--badge-bg'=>'خلفية الشارات',
        '--success'=>'نجاح', '--danger'=>'خطأ', '--warning'=>'تحذير', '--info'=>'معلومات',
    ],
    'الألوان الأساسية' => [
        '--primary'=>'الأساسي', '--primary-dark'=>'الأساسي الداكن', '--primary-light'=>'الأساسي الفاتح',
        '--secondary'=>'الثانوي', '--dark'=>'داكن', '--light'=>'فاتح', '--icon-color'=>'الأيقونات',
    ],
    'الرسوم البيانية' => [
        '--chart-color'=>'لون خط/أعمدة الرسم', '--chart-fill'=>'تعبئة/خلفية الرسم',
        '--chart-text'=>'لون نص/محاور الرسم',
    ],
];
$colorThemeKey = $_GET['color_theme'] ?? ($_SESSION['style_name'] ?? 'default');
$colorMode = (($_GET['color_mode'] ?? 'light') === 'dark') ? 'dark' : 'light';
$colorThemeVars = [];
$colorThemeName = $colorThemeKey;
foreach ($styles as $st) {
    if ($st['style_key'] === $colorThemeKey) {
        $colorThemeVars = json_decode($st['css_variables'], true) ?: [];
        $colorThemeName = !empty($st['style_name_ar']) ? $st['style_name_ar'] : $st['style_key'];
        break;
    }
}
// القيم المعروضة يجب أن تكون القيم التي يطبّقها header.php فعلياً
// (القيم الأساسية + تفضيلات النسق + القيم التراثية + المشتقات).
$colorEffective = mmcBuildContrastTheme($colorThemeVars, $colorMode);
$colorEffectiveCss = '';
foreach ($colorEffective as $_k => $_v) {
    if (is_string($_v) && $_v !== '') $colorEffectiveCss .= $_k . ':' . str_replace(';', '', $_v) . ';';
}
$colorValue = function($key) use ($colorEffective) {
    return $colorEffective[$key] ?? '';
};
// قيمة صالحة لـ <input type="color"> حتى لو كانت القيمة الأصلية rgba أو تدرّجاً
$pickerValue = function($val) {
    $val = trim((string)$val);
    if (preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $val, $m)) {
        $h = $m[1];
        if (strlen($h) === 3) $h = $h[0].$h[0].$h[1].$h[1].$h[2].$h[2];
        return '#' . strtolower($h);
    }
    if (preg_match('/(?:rgb|rgba)\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)/i', $val, $m)) {
        return '#' . str_pad(dechex((int)$m[1]),2,'0',STR_PAD_LEFT)
                   . str_pad(dechex((int)$m[2]),2,'0',STR_PAD_LEFT)
                   . str_pad(dechex((int)$m[3]),2,'0',STR_PAD_LEFT);
    }
    // تدرّج يبدأ بلون hex
    if (preg_match('/#([0-9a-f]{6})/i', $val, $m)) return '#' . strtolower($m[1]);
    return '#000000';
};

$allOverrides = $_SESSION['theme_overrides'] ?? [];
if (isset($allOverrides['--primary']) || isset($allOverrides['--font-family'])) {
    $customTargetOverrides = $allOverrides;
} else {
    $customTargetOverrides = $allOverrides[$customTarget] ?? [];
}
// =============================================
// معالجة تحديث البيانات الشخصية
// =============================================
$getAction = $_GET['action'] ?? '';
if ($getAction === 'reset_theme_overrides') {
    $allOverrides = $_SESSION['theme_overrides'] ?? [];
    if (isset($allOverrides['--primary']) || isset($allOverrides['--font-family'])) {
        unset($_SESSION['theme_overrides']);
    } else {
        $style = $_SESSION['style_name'] ?? 'hospital';
        unset($allOverrides[$style]);
        $_SESSION['theme_overrides'] = $allOverrides;
    }
    $_SESSION['_theme_cache'] = null;
    $message = 'تم إعادة تعيين الألوان المخصصة.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // التحقق من CSRF Token للمزيد من الأمان (تم إضافة دالة generateCSRFToken في helpers.php)
    if (!isset($_POST['csrf_token']) || !verifyCSRFToken($_POST['csrf_token'])) {
        $error = 'طلب غير صالح. يرجى تحديث الصفحة والمحاولة مرة أخرى.';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'update_profile') {
            // تحديث البيانات الشخصية
            $fullName = cleanInput($_POST['full_name'] ?? '');
            $email = cleanInput($_POST['email'] ?? '');
            $phone = cleanInput($_POST['phone'] ?? '');
            $language = cleanInput($_POST['language'] ?? 'ar');
            $timezone = cleanInput($_POST['timezone'] ?? 'Asia/Damascus');

            // التحقق من صحة البيانات
            if (empty($fullName)) {
                $error = 'الاسم الكامل مطلوب.';
            } elseif (!validateEmail($email)) {
                $error = 'البريد الإلكتروني غير صحيح.';
            } else {
                try {
                    // التحقق من أن البريد الإلكتروني غير مستخدم من قبل شخص آخر
                    $checkStmt = $pdo->prepare("SELECT id FROM users WHERE email = ? AND id != ? AND deleted_at IS NULL");
                    $checkStmt->execute([$email, $currentUserId]);
                    if ($checkStmt->fetch()) {
                        $error = 'البريد الإلكتروني مستخدم من قبل حساب آخر.';
                    } else {
                        $updateStmt = $pdo->prepare("
                            UPDATE users 
                            SET full_name = ?, email = ?, phone = ?, language = ?, timezone = ?, updated_by = ?, updated_at = NOW() 
                            WHERE id = ?
                        ");
                        $updateStmt->execute([$fullName, $email, $phone, $language, $timezone, $currentUserId, $currentUserId]);
                        
                        // تحديث الجلسة إذا تغير الاسم
                        $_SESSION['full_name'] = $fullName;
                        
                        $message = 'تم تحديث البيانات الشخصية بنجاح.';
                    }
                } catch (PDOException $e) {
                    error_log("Error updating profile: " . $e->getMessage());
                    $error = 'حدث خطأ أثناء تحديث البيانات. يرجى المحاولة مرة أخرى.';
                }
            }
        } elseif ($action === 'update_theme') {
            $newStyle = cleanInput($_POST['style_name'] ?? 'amethyst');
            $valid = false;
            foreach ($styles as $s) {
                if ($s['style_key'] === $newStyle) { $valid = true; break; }
            }
            if ($valid) {
                try {
                    $updateStmt = $pdo->prepare("UPDATE users SET style_name = ?, updated_by = ?, updated_at = NOW() WHERE id = ?");
                    $updateStmt->execute([$newStyle, $currentUserId, $currentUserId]);
                    $_SESSION['style_name'] = $newStyle;
                    $_SESSION['_theme_cache'] = null;
                    $message = 'تم تحديث المظهر بنجاح.';
                } catch (PDOException $e) {
                    error_log("Error updating theme: " . $e->getMessage());
                    // محاولة إضافة العمود إذا كان غير موجود
                    try {
                        $pdo->exec("ALTER TABLE users ADD COLUMN style_name VARCHAR(50) DEFAULT 'amethyst' AFTER timezone");
                    } catch (PDOException $e2) {
                        logException('profile:addStyleNameColumn', $e2);
                    }
                    $error = 'حدث خطأ أثناء تحديث المظهر.';
                }
            } else {
                $error = 'المظهر المحدد غير موجود.';
            }
        } elseif ($action === 'save_theme_overrides') {
            $primaryColor = cleanInput($_POST['theme_primary'] ?? '');
            $primaryDark = cleanInput($_POST['theme_primary_dark'] ?? '');
            $secondaryColor = cleanInput($_POST['theme_secondary'] ?? '');
            $successColor = cleanInput($_POST['theme_success'] ?? '');
            $dangerColor = cleanInput($_POST['theme_danger'] ?? '');
            $warningColor = cleanInput($_POST['theme_warning'] ?? '');
            $infoColor = cleanInput($_POST['theme_info'] ?? '');
            $textColor = cleanInput($_POST['theme_text'] ?? '');
            $cardBg = cleanInput($_POST['theme_card_bg'] ?? '');
            $sidebarParentText = cleanInput($_POST['theme_sidebar_parent_text'] ?? '');
            $sidebarChildText = cleanInput($_POST['theme_sidebar_child_text'] ?? '');
            $fontFamily = cleanInput($_POST['theme_font'] ?? '');
            $fontScale = (int)($_POST['theme_font_scale'] ?? 100);
            $errors = [];
            if (!preg_match('/^#[0-9a-fA-F]{6}$/', $primaryColor)) $errors[] = 'primary';
            if (!preg_match('/^#[0-9a-fA-F]{6}$/', $primaryDark)) $errors[] = 'primary-dark';
            if ($secondaryColor && !preg_match('/^#[0-9a-fA-F]{6}$/', $secondaryColor)) $errors[] = 'secondary';
            if ($successColor && !preg_match('/^#[0-9a-fA-F]{6}$/', $successColor)) $errors[] = 'success';
            if ($dangerColor && !preg_match('/^#[0-9a-fA-F]{6}$/', $dangerColor)) $errors[] = 'danger';
            if ($warningColor && !preg_match('/^#[0-9a-fA-F]{6}$/', $warningColor)) $errors[] = 'warning';
            if ($infoColor && !preg_match('/^#[0-9a-fA-F]{6}$/', $infoColor)) $errors[] = 'info';
            if ($textColor && !preg_match('/^#[0-9a-fA-F]{6}$/', $textColor)) $errors[] = 'text';
            if ($cardBg && !preg_match('/^#[0-9a-fA-F]{6}$/', $cardBg)) $errors[] = 'card-bg';
            if ($sidebarParentText && !preg_match('/^#[0-9a-fA-F]{6}$/', $sidebarParentText)) $errors[] = 'sidebar-parent-text';
            if ($sidebarChildText && !preg_match('/^#[0-9a-fA-F]{6}$/', $sidebarChildText)) $errors[] = 'sidebar-child-text';
            $validFonts = ['Tajawal', 'Cairo', 'Almarai', 'Noto Kufi Arabic', 'Noto Naskh Arabic', 'Readex Pro', 'Markazi Text', 'MF SADU'];
            if (!in_array($fontFamily, $validFonts)) $errors[] = 'font';
            if ($fontScale < 50 || $fontScale > 200) $errors[] = 'font-scale';
            if (empty($errors)) {
                $overrides = ['--primary' => $primaryColor, '--primary-dark' => $primaryDark, '--font-family' => $fontFamily];
                if ($secondaryColor) $overrides['--secondary'] = $secondaryColor;
                if ($successColor) $overrides['--success'] = $successColor;
                if ($dangerColor) $overrides['--danger'] = $dangerColor;
                if ($warningColor) $overrides['--warning'] = $warningColor;
                if ($infoColor) $overrides['--info'] = $infoColor;
                if ($textColor) $overrides['--text-color'] = $textColor;
                if ($cardBg) $overrides['--card-bg'] = $cardBg;
                if ($sidebarParentText) $overrides['--sidebar-parent-text'] = $sidebarParentText;
                if ($sidebarChildText) $overrides['--sidebar-child-text'] = $sidebarChildText;
                $overrides['--font-scale'] = $fontScale;
                $allOverrides = $_SESSION['theme_overrides'] ?? [];
                if (isset($allOverrides['--primary']) || isset($allOverrides['--font-family'])) {
                    $allOverrides = [($_SESSION['style_name'] ?? 'hospital') => $allOverrides];
                }
                $targetStyle = cleanInput($_POST['custom_theme'] ?? ($_SESSION['style_name'] ?? 'hospital'));
                $allOverrides[$targetStyle] = $overrides;
                $_SESSION['theme_overrides'] = $allOverrides;

                $_SESSION['_theme_cache'] = null;
                $message = 'تم حفظ التخصيصات بنجاح.';
            } else {
                $error = 'قيم غير صالحة: ' . implode(', ', $errors);
            }
        } elseif ($action === 'save_contrast_overrides') {
            // حفظ مباشر لتعديلات فاحص التباين (يشمل المتغيرات المشتقة)
            if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
                $error = 'طلب غير صالح. يرجى تحديث الصفحة والمحاولة مرة أخرى.';
            } else {
                $targetTheme = cleanInput($_POST['contrast_theme'] ?? '');
                $validTheme = false;
                foreach ($styles as $s) {
                    if ($s['style_key'] === $targetTheme) { $validTheme = true; break; }
                }
                $raw = json_decode((string)($_POST['overrides_json'] ?? '{}'), true);
                if (!$validTheme || !is_array($raw)) {
                    $error = 'بيانات الحفظ غير صالحة.';
                } else {
                    $clean = [];
                    foreach ($raw as $key => $value) {
                        if (!preg_match('/^--[A-Za-z0-9_-]+$/', (string)$key)) continue;
                        $value = trim((string)$value);
                        if ($value === '' || strlen($value) > 300 || strpbrk($value, ';<>"\'') !== false) continue;
                        // يسمح بـ hex / rgb(a) / var() / linear-gradient فقط
                        if (!preg_match('/^(#[0-9a-fA-F]{3,8}|rgba?\([\d\s.,%]+\)|var\(--[A-Za-z0-9_ ,()-]+\)|linear-gradient\([\x20-\x7E,+%().#\-]+\))$/', $value)) continue;
                        $clean[$key] = $value;
                    }
                    $allOverrides = $_SESSION['theme_overrides'] ?? [];
                    if (isset($allOverrides['--primary']) || isset($allOverrides['--font-family'])) {
                        $allOverrides = [($_SESSION['style_name'] ?? 'hospital') => $allOverrides];
                    }
                    $allOverrides[$targetTheme] = array_merge($allOverrides[$targetTheme] ?? [], $clean);
                    $_SESSION['theme_overrides'] = $allOverrides;
                    $_SESSION['_theme_cache'] = null;
                    $modeSaved = (($_POST['contrast_mode'] ?? 'light') === 'dark') ? 'dark' : 'light';
                    $message = 'تم حفظ تعديلات التباين بنجاح (' . count($clean) . ' متغير).';
                    header('Location: profile.php?custom_theme=' . urlencode($targetTheme) . '&contrast_theme=' . urlencode($targetTheme) . '&contrast_mode=' . $modeSaved . '#theme');
                    exit;
                }
            }
        } elseif ($action === 'save_theme_colors') {
            // حفظ شامل لألوان الثيم داخل جدول styles (لا في الجلسة)
            if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
                $error = 'طلب غير صالح.';
            } else {
                $targetTheme = cleanInput($_POST['target_theme'] ?? '');
                $mode = (($_POST['color_mode'] ?? 'light') === 'dark') ? 'dark' : 'light';
                $applyBoth = !empty($_POST['apply_both']);
                $colors = json_decode((string)($_POST['colors_json'] ?? '{}'), true);
                $validTheme = false;
                foreach ($styles as $s) { if ($s['style_key'] === $targetTheme) { $validTheme = true; break; } }
                if (!$validTheme || !is_array($colors)) {
                    $error = 'بيانات حفظ الألوان غير صالحة.';
                } else {
                    $row = null;
                    foreach ($styles as $s) { if ($s['style_key'] === $targetTheme) { $row = $s; break; } }
                    $vars = json_decode($row['css_variables'] ?? '{}', true) ?: [];
                    $count = 0;
                    foreach ($colors as $key => $value) {
                        if (!preg_match('/^--[A-Za-z0-9-]+$/', (string)$key)) continue;
                        $value = trim((string)$value);
                        if ($value === '' || strlen($value) > 300 || strpbrk($value, ';<>"\'') !== false) continue;
                        if (!preg_match('/^(#[0-9a-fA-F]{3,8}|rgba?\([\d\s.,%]+\)|linear-gradient\([\x20-\x7E,+%().#\-]+\)|[\w\s,.-]+)$/', $value)) continue;
                        // لاحقة واضحة (__dark / __light) لتجنّب التباس --primary-dark
                        $vars[$key . '__' . $mode] = $value;
                        if ($applyBoth) $vars[$key] = $value;
                        $count++;
                    }
                    try {
                        $upd = $pdo->prepare("UPDATE styles SET css_variables = ? WHERE style_key = ?");
                        $upd->execute([json_encode($vars, JSON_UNESCAPED_UNICODE), $targetTheme]);
                        $_SESSION['_theme_cache'] = null;
                        $message = 'تم حفظ ' . $count . ' لون داخل الثيم (' . ($mode === 'dark' ? 'الداكن' : 'الفاتح') . ').';
                    } catch (PDOException $e) {
                        error_log('save_theme_colors: ' . $e->getMessage());
                        $error = 'تعذّر حفظ ألوان الثيم.';
                    }
                }
            }
        } elseif ($action === 'reset_theme_colors') {
            // إعادة ألوان الثيم المحفوظة للنسق المحدد إلى قيم الثيم الأصلية
            if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
                $error = 'طلب غير صالح.';
            } else {
                $targetTheme = cleanInput($_POST['target_theme'] ?? '');
                $mode = (($_POST['color_mode'] ?? 'light') === 'dark') ? 'dark' : 'light';
                $validTheme = false;
                foreach ($styles as $s) { if ($s['style_key'] === $targetTheme) { $validTheme = true; break; } }
                if (!$validTheme) {
                    $error = 'الثيم غير صالح.';
                } else {
                    $row = null;
                    foreach ($styles as $s) { if ($s['style_key'] === $targetTheme) { $row = $s; break; } }
                    $vars = json_decode($row['css_variables'] ?? '{}', true) ?: [];
                    $n = 0;
                    foreach (array_keys($vars) as $k) {
                        if (substr($k, -strlen('__' . $mode)) === '__' . $mode) { unset($vars[$k]); $n++; }
                    }
                    $pdo->prepare("UPDATE styles SET css_variables = ? WHERE style_key = ?")
                        ->execute([json_encode($vars, JSON_UNESCAPED_UNICODE), $targetTheme]);
                    $_SESSION['_theme_cache'] = null;
                    $message = 'تمت إعادة ' . $n . ' لون إلى قيم الثيم الأصلية.';
                }
            }
        } elseif ($action === 'save_theme_fonts') {
            if (!verifyCSRFToken($_POST['csrf_token'] ?? '')) {
                $error = 'طلب غير صالح.';
            } else {
                $fontTheme = cleanInput($_POST['font_theme'] ?? ($user['style_name'] ?? 'default'));
                $font = cleanInput($_POST['ui_font'] ?? 'Tajawal');
                $scale = (int)($_POST['ui_font_scale'] ?? 100);
                $allowedFonts = ['Tajawal','Cairo','Almarai','Noto Kufi Arabic','Noto Naskh Arabic','Readex Pro','Markazi Text','MF SADU'];
                foreach (glob(__DIR__ . '/../../assets/fonts/*', GLOB_ONLYDIR) as $_fd) { $allowedFonts[] = basename($_fd); }
                if (!in_array($font, $allowedFonts, true)) $font = 'Tajawal';
                if ($scale < 50 || $scale > 200) $scale = 100;
                if (!empty($_FILES['ui_font_file']) && $_FILES['ui_font_file']['error'] === UPLOAD_ERR_OK) {
                    $f = $_FILES['ui_font_file'];
                    $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
                    if (in_array($ext, ['woff2','woff','ttf','otf'], true) && $f['size'] <= 5 * 1024 * 1024) {
                        $name = preg_replace('/[^A-Za-z0-9_-]/', '_', pathinfo($f['name'], PATHINFO_FILENAME));
                        $name = trim($name, '_') ?: 'CustomFont';
                        $dir = __DIR__ . '/../../assets/fonts/' . $name;
                        if (!is_dir($dir)) @mkdir($dir, 0755, true);
                        if (move_uploaded_file($f['tmp_name'], $dir . '/' . $name . '.' . $ext)) {
                            $font = $name; $allowedFonts[] = $name;
                            $message = 'تم رفع الخط ' . $name . ' بنجاح.';
                        } else { $error = 'تعذّر حفظ ملف الخط.'; }
                    } else { $error = 'صيغة الخط غير مدعومة أو الحجم يتجاوز 5MB.'; }
                }
                if (empty($error)) {
                    $row = null;
                    foreach ($styles as $s) { if ($s['style_key'] === $fontTheme) { $row = $s; break; } }
                    if ($row) {
                        $sv = json_decode($row['css_variables'] ?? '{}', true) ?: [];
                        $sv['--font-family'] = $font;
                        $sv['--font-scale'] = (string)$scale;
                        $pdo->prepare("UPDATE styles SET css_variables = ? WHERE style_key = ?")
                            ->execute([json_encode($sv, JSON_UNESCAPED_UNICODE), $fontTheme]);
                    }
                    $allOverrides = $_SESSION['theme_overrides'] ?? [];
                    if (isset($allOverrides['--primary']) || isset($allOverrides['--font-family'])) {
                        $allOverrides = [($_SESSION['style_name'] ?? 'hospital') => $allOverrides];
                    }
                    if (!isset($allOverrides[$fontTheme]) || !is_array($allOverrides[$fontTheme])) $allOverrides[$fontTheme] = [];
                    $allOverrides[$fontTheme]['--font-family'] = $font;
                    $allOverrides[$fontTheme]['--font-scale'] = $scale;
                    $_SESSION['theme_overrides'] = $allOverrides;
                    $_SESSION['_theme_cache'] = null;
                    header('Location: profile.php?custom_theme=' . urlencode($fontTheme) . '&contrast_theme=' . urlencode($fontTheme) . '&color_theme=' . urlencode($fontTheme) . '#theme');
                    exit;
                }
            }
        } elseif ($action === 'reset_theme_overrides') {
            $allOverrides = $_SESSION['theme_overrides'] ?? [];
            if (isset($allOverrides['--primary']) || isset($allOverrides['--font-family'])) {
                unset($_SESSION['theme_overrides']);
            } else {
                $style = $_SESSION['style_name'] ?? 'hospital';
                unset($allOverrides[$style]);
                $_SESSION['theme_overrides'] = $allOverrides;
            }
            $_SESSION['_theme_cache'] = null;
            $message = 'تم إعادة تعيين الألوان المخصصة.';
        } elseif ($action === 'change_password') {
            // تغيير كلمة المرور
            $currentPassword = $_POST['current_password'] ?? '';
            $newPassword = $_POST['new_password'] ?? '';
            $confirmPassword = $_POST['confirm_password'] ?? '';

            if (empty($currentPassword) || empty($newPassword) || empty($confirmPassword)) {
                $error = 'جميع حقول كلمة المرور مطلوبة.';
            } elseif ($newPassword !== $confirmPassword) {
                $error = 'كلمة المرور الجديدة وتأكيدها غير متطابقين.';
            } elseif (strlen($newPassword) < 6) {
                $error = 'كلمة المرور الجديدة يجب أن تكون على الأقل 6 أحرف.';
            } else {
                try {
                    // جلب كلمة المرور الحالية
                    $userStmt = $pdo->prepare("SELECT password FROM users WHERE id = ? AND deleted_at IS NULL");
                    $userStmt->execute([$currentUserId]);
                    $user = $userStmt->fetch(PDO::FETCH_ASSOC);

                    if (!$user || !verifyPassword($currentPassword, $user['password'])) {
                        $error = 'كلمة المرور الحالية غير صحيحة.';
                    } else {
                        $hashedPassword = hashPassword($newPassword);
                        $updateStmt = $pdo->prepare("
                            UPDATE users 
                            SET password = ?, must_change_password = 0, last_password_change = NOW(), updated_by = ?, updated_at = NOW() 
                            WHERE id = ?
                        ");
                        $updateStmt->execute([$hashedPassword, $currentUserId, $currentUserId]);
                        
                        $message = 'تم تغيير كلمة المرور بنجاح.';
                    }
                } catch (PDOException $e) {
                    error_log("Error changing password: " . $e->getMessage());
                    $error = 'حدث خطأ أثناء تغيير كلمة المرور. يرجى المحاولة مرة أخرى.';
                }
            }
        }
    }
}

// =============================================
// جلب بيانات المستخدم الحالي
// =============================================
try {
    $stmt = $pdo->prepare("
        SELECT u.*, r.role_name, r.role_name_ar,
               e.first_name as emp_first_name, e.last_name as emp_last_name, e.employee_number, e.job_title, e.job_title_ar
        FROM users u
        LEFT JOIN roles r ON u.role_id = r.id
        LEFT JOIN employees e ON u.employee_id = e.id
        WHERE u.id = ? AND u.deleted_at IS NULL
    ");
    $stmt->execute([$currentUserId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        // إذا لم يتم العثور على المستخدم، قم بتسجيل الخروج
        session_destroy();
        header('Location: ../../auth/login.php');
        exit;
    }
} catch (PDOException $e) {
    error_log("Error fetching user data: " . $e->getMessage());
    $error = 'حدث خطأ في تحميل البيانات.';
}

// إنشاء CSRF token للحماية
$csrfToken = generateCSRFToken();

// تضمين الهيدر
include '../../includes/header.php';
?>

<div class="container-fluid" dir="rtl">
    <div class="row">
        <div class="dashboard-content mt-4">
            <div class="container-fluid">
                <!-- عنوان الصفحة -->

                <!-- عرض رسائل النجاح أو الخطأ -->
                <?php if ($message): ?>
                    <div class="alert alert-success alert-dismissible fade show" role="alert">
                        <i class="fas fa-check-circle me-2"></i><?php echo htmlspecialchars($message); ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>

                <?php if ($error): ?>
                    <div class="alert alert-danger alert-dismissible fade show" role="alert">
                        <i class="fas fa-exclamation-circle me-2"></i><?php echo htmlspecialchars($error); ?>
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                <?php endif; ?>

                <div class="row">
                    <!-- العمود الأيمن: معلومات أساسية + صورة رمزية -->
                    <div class="col-md-4 mb-4">
                        <div class="card text-center border-0 shadow-sm">
                            <div class="card-body">
                                <div class="rounded-circle bg-gradient-primary text-white d-flex align-items-center justify-content-center mx-auto mb-3 shadow-sm" 
                                     style="width: 120px; height: 120px; font-size: 3rem; background: linear-gradient(135deg, var(--primary-color), #2c3e50);">
                                    <?php echo strtoupper(mb_substr($user['full_name'] ?? $user['username'], 0, 1)); ?>
                                </div>
                                <h3 class="mb-1"><?php echo htmlspecialchars($user['full_name'] ?? $user['username']); ?></h3>
                                <p class="text-muted mb-2">@<?php echo htmlspecialchars($user['username']); ?></p>
                                <span class="badge bg-primary px-3 py-2 rounded-pill mb-3">
                                    <i class="fas fa-shield-alt me-1"></i>
                                    <?php echo htmlspecialchars($user['role_name_ar'] ?? $user['role_name'] ?? 'مستخدم'); ?>
                                </span>

                                <hr class="my-3">

                                <div class="text-start">
                                    <div class="mb-2">
                                        <i class="fas fa-calendar-alt text-muted me-2" style="width: 20px;"></i>
                                        <strong>تاريخ التسجيل:</strong> <?php echo formatDate($user['created_at'], 'd/m/Y'); ?>
                                    </div>
                                    <div class="mb-2">
                                        <i class="fas fa-clock text-muted me-2" style="width: 20px;"></i>
                                        <strong>آخر دخول:</strong> <?php echo $user['last_login'] ? formatDateTime($user['last_login']) : '---'; ?>
                                    </div>
                                    <?php if ($user['employee_id']): ?>
                                        <div class="mb-2">
                                            <i class="fas fa-briefcase text-muted me-2" style="width: 20px;"></i>
                                            <strong>الموظف المرتبط:</strong> 
                                            <?php echo htmlspecialchars($user['emp_first_name'] . ' ' . $user['emp_last_name']); ?>
                                            <br><small class="text-muted">الرقم الوظيفي: <?php echo htmlspecialchars($user['employee_number'] ?? ''); ?></small>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- العمود الأيسر: نموذج تحديث البيانات وتغيير كلمة المرور -->
                    <div class="col-md-8">
                        <!-- تبويبات (Tab) لتقسيم النماذج -->
                        <ul class="nav nav-tabs mb-4" id="profileTab" role="tablist">
                            <li class="nav-item" role="presentation">
                                <button class="nav-link active" id="info-tab" data-bs-toggle="tab" data-bs-target="#info" type="button" role="tab">
                                    <i class="fas fa-user-edit me-2"></i>البيانات الشخصية
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" id="theme-tab" data-bs-toggle="tab" data-bs-target="#theme" type="button" role="tab">
                                    <i class="fas fa-palette me-2"></i>المظهر
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" id="themeColors-tab" data-bs-toggle="tab" data-bs-target="#themeColors" type="button" role="tab">
                                    <i class="bi bi-palette2 me-2"></i>تخصيص ألوان الثيم
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" id="password-tab" data-bs-toggle="tab" data-bs-target="#password" type="button" role="tab">
                                    <i class="fas fa-key me-2"></i>تغيير كلمة المرور
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" id="sessions-tab" data-bs-toggle="tab" data-bs-target="#sessions" type="button" role="tab">
                                    <i class="fas fa-laptop me-2"></i>الجلسات النشطة
                                </button>
                            </li>
                        </ul>

                        <div class="tab-content">
                            <!-- التبويب 1: البيانات الشخصية -->
                            <div class="tab-pane fade show active" id="info" role="tabpanel">
                                <div class="form-card role-card card-item">
                                    <div class="card-item-body">
                                        <form method="POST" action="">
                                            <input type="hidden" name="csrf_token" value="<?php echo $csrfToken; ?>">
                                            <input type="hidden" name="action" value="update_profile">
                                            
                                            <div class="mb-3">
                                                <label class="form-label fw-bold">الاسم الكامل <span class="text-danger">*</span></label>
                                                <input type="text" class="form-control" name="full_name" 
                                                       value="<?php echo htmlspecialchars($user['full_name'] ?? ''); ?>" required>
                                            </div>
                                            
                                            <div class="mb-3">
                                                <label class="form-label fw-bold">البريد الإلكتروني <span class="text-danger">*</span></label>
                                                <input type="email" class="form-control" name="email" 
                                                       value="<?php echo htmlspecialchars($user['email'] ?? ''); ?>" required>
                                            </div>
                                            
                                            <div class="mb-3">
                                                <label class="form-label fw-bold">رقم الهاتف</label>
                                                <input type="tel" class="form-control" name="phone" 
                                                       value="<?php echo htmlspecialchars($user['phone'] ?? ''); ?>">
                                            </div>
                                            
                                            <div class="row">
                                                <div class="col-md-6 mb-3">
                                                    <label class="form-label fw-bold">اللغة المفضلة</label>
                                                    <select class="form-select" name="language">
                                                        <option value="ar" <?php echo ($user['language'] ?? 'ar') == 'ar' ? 'selected' : ''; ?>>العربية</option>
                                                        <option value="en" <?php echo ($user['language'] ?? '') == 'en' ? 'selected' : ''; ?>>English</option>
                                                    </select>
                                                </div>
                                                <div class="col-md-6 mb-3">
                                                    <label class="form-label fw-bold">المنطقة الزمنية</label>
                                                    <select class="form-select" name="timezone">
                                                        <option value="Asia/Damascus" <?php echo ($user['timezone'] ?? '') == 'Asia/Damascus' ? 'selected' : ''; ?>>دمشق (+03:00)</option>
                                                        <option value="Asia/Riyadh" <?php echo ($user['timezone'] ?? '') == 'Asia/Riyadh' ? 'selected' : ''; ?>>الرياض (+03:00)</option>
                                                        <option value="Asia/Dubai" <?php echo ($user['timezone'] ?? '') == 'Asia/Dubai' ? 'selected' : ''; ?>>دبي (+04:00)</option>
                                                    </select>
                                                </div>
                                            </div>
                                            
                                            <hr class="my-4">
                                            <div class="d-flex justify-content-end gap-2">
                                                <button type="reset" class="btn btn-light">
                                                    <i class="fas fa-undo-alt me-2"></i>إلغاء
                                                </button>
                                                <button type="submit" class="btn btn-primary px-4">
                                                    <i class="fas fa-save me-2"></i>حفظ التغييرات
                                                </button>
                                            </div>
                                        </form>
                                    </div>
                                </div>
                            </div>

                            <!-- التبويب 3: تغيير كلمة المرور -->
                            <div class="tab-pane fade" id="password" role="tabpanel">
                                <div class="form-card role-card card-item">
                                    <div class="card-item-body">
                                        <form method="POST" action="">
                                            <input type="hidden" name="csrf_token" value="<?php echo $csrfToken; ?>">
                                            <input type="hidden" name="action" value="change_password">
                                            
                                            <div class="alert alert-info">
                                                <i class="fas fa-info-circle me-2"></i>
                                                كلمة المرور يجب أن تكون على الأقل 6 أحرف. يوصى باستخدام مزيج من الأحرف والأرقام والرموز.
                                            </div>
                                            
                                            <div class="mb-3">
                                                <label class="form-label fw-bold">كلمة المرور الحالية <span class="text-danger">*</span></label>
                                                <div class="input-group">
                                                    <input type="password" class="form-control" name="current_password" id="current_password" required>
                                                    <button class="btn btn-light toggle-password" type="button" data-target="current_password">
                                                        <i class="fas fa-eye"></i>
                                                    </button>
                                                </div>
                                            </div>
                                            
                                            <div class="mb-3">
                                                <label class="form-label fw-bold">كلمة المرور الجديدة <span class="text-danger">*</span></label>
                                                <div class="input-group">
                                                    <input type="password" class="form-control" name="new_password" id="new_password" required>
                                                    <button class="btn btn-light toggle-password" type="button" data-target="new_password">
                                                        <i class="fas fa-eye"></i>
                                                    </button>
                                                </div>
                                                <div class="form-text" id="password-strength"></div>
                                            </div>
                                            
                                            <div class="mb-4">
                                                <label class="form-label fw-bold">تأكيد كلمة المرور الجديدة <span class="text-danger">*</span></label>
                                                <div class="input-group">
                                                    <input type="password" class="form-control" name="confirm_password" id="confirm_password" required>
                                                    <button class="btn btn-light toggle-password" type="button" data-target="confirm_password">
                                                        <i class="fas fa-eye"></i>
                                                    </button>
                                                </div>
                                                <div class="form-text text-danger" id="password-match-error" style="display: none;">كلمة المرور غير متطابقة</div>
                                            </div>
                                            
                                            <hr class="my-4">
                                            <div class="d-flex justify-content-end gap-2">
                                                <button type="reset" class="btn btn-light">
                                                    <i class="fas fa-undo-alt me-2"></i>إلغاء
                                                </button>
                                                <button type="submit" class="btn btn-warning px-4">
                                                    <i class="fas fa-key me-2"></i>تغيير كلمة المرور
                                                </button>
                                            </div>
                                        </form>
                                    </div>
                                </div>
                            </div>

                            <!-- التبويب 4: الجلسات النشطة (عرض بسيط مع إمكانية إنهاء الجلسات الأخرى) -->
                            <div class="tab-pane fade" id="sessions" role="tabpanel">
                                <div class="card border-0 shadow-sm">
                                    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center flex-wrap gap-2">
                                        <h5 class="mb-0"><i class="fas fa-laptop-code me-2"></i>أجهزة تسجيل الدخول النشطة</h5>
                                        <button class="btn btn-outline-danger btn-sm rounded-pill px-3" onclick="terminateAllSessions()">
                                            <i class="fas fa-times-circle me-1"></i>إنهاء جميع الجلسات الأخرى
                                        </button>
                                    </div>
                                    <div class="card-body">
                                        <div class="alert alert-warning">
                                            <i class="fas fa-shield-alt me-2"></i>
                                            <strong>تنبيه أمني:</strong> إذا رأيت جهازاً لا تعرفه، يرجى إنهاء الجلسة وتغيير كلمة المرور فوراً.
                                        </div>
                                        
                                        <div class="table-responsive">
                                            <table class="table table-hover">
                                                <thead class="table-light">
                                                    <tr>
                                                        <th>الجهاز/المتصفح</th>
                                                        <th>عنوان IP</th>
                                                        <th>آخر نشاط</th>
                                                        <th></th>
                                                    </tr>
                                                </thead>
                                                <tbody id="sessions-list">
                                                    <tr>
                                                        <td colspan="4" class="text-center text-muted py-4">
                                                            <div class="spinner-border text-primary" role="status">
                                                                <span class="visually-hidden">جاري التحميل...</span>
                                                            </div>
                                                            <br>جاري تحميل معلومات الجلسات...
                                                        </td>
                                                    </tr>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            
                    <!-- تبويبة مستقلة: تخصيص ألوان الثيم (شامل) -->
                    <div class="tab-pane fade" id="themeColors" role="tabpanel">
                        <div class="role-card card-item">
                            <div class="role-card-header card-item-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                                <h5 class="mb-0"><i class="bi bi-palette2 me-2"></i>تخصيص ألوان الثيم (شامل)</h5>
                                <span class="system-badge info">محفوظ داخل الثيم</span>
                            </div>
                            <div class="role-card-body card-item-body">
                                <p class="text-muted mb-3">
                                    <i class="bi bi-info-circle me-1"></i>اختر قسماً، ثم انقر على أي عنصر في المثال لجلب ألوانه المخصصة وتعديلها.
                                    القيم تُحفظ داخل الثيم وتُطبَّق على النظام كله فور اختياره.
                                </p>

                                <?php $_colorBase = '?custom_theme=' . urlencode($customTarget) . '&contrast_theme=' . urlencode($contrastThemeKey) . '&contrast_mode=' . $contrastMode . '&color_theme='; ?>
                                <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
                                    <label class="form-label small mb-0">الثيم:</label>
                                    <select class="form-select form-select-sm" style="width:auto" onchange="window.location.href=this.value">
                                        <?php foreach ($styles as $st): ?>
                                            <option value="<?php echo htmlspecialchars($_colorBase . urlencode($st['style_key']) . '&color_mode=' . $colorMode . '#themeColors'); ?>"
                                                <?php echo $st['style_key'] === $colorThemeKey ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($st['style_name_ar'] ?: $st['style_key']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <div class="btn-group btn-group-sm" role="group">
                                        <a class="btn <?php echo $colorMode === 'light' ? 'btn-primary' : 'btn-light'; ?>"
                                           href="<?php echo htmlspecialchars($_colorBase . urlencode($colorThemeKey) . '&color_mode=light#themeColors'); ?>">فاتح</a>
                                        <a class="btn <?php echo $colorMode === 'dark' ? 'btn-primary' : 'btn-light'; ?>"
                                           href="<?php echo htmlspecialchars($_colorBase . urlencode($colorThemeKey) . '&color_mode=dark#themeColors'); ?>">داكن</a>
                                    </div>
                                </div>

                                <div class="tc-cats nav nav-pills mb-3" id="tcCats" role="tablist">
                                    <?php $gi = 0; foreach (array_keys($colorCatalog) as $gname): ?>
                                        <button type="button" class="nav-link <?php echo $gi === 0 ? 'active' : ''; ?>" data-cat="<?php echo $gi; ?>" role="tab">
                                            <?php echo htmlspecialchars($gname); ?>
                                        </button>
                                    <?php $gi++; endforeach; ?>
                                </div>

                                <form method="POST" action="" id="themeColorsForm">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                    <input type="hidden" name="action" value="save_theme_colors">
                                    <input type="hidden" name="target_theme" value="<?php echo htmlspecialchars($colorThemeKey); ?>">
                                    <input type="hidden" name="color_mode" value="<?php echo htmlspecialchars($colorMode); ?>">
                                    <input type="hidden" name="colors_json" id="colorsJson" value="{}">

                                    <?php $gi = 0; foreach ($colorCatalog as $group => $fields): ?>
                                    <div class="tc-panel" data-cat="<?php echo $gi; ?>" <?php echo $gi === 0 ? '' : 'style="display:none"'; ?>>
                                        <div class="tc-preview" id="tcPreview<?php echo $gi; ?>" style="<?php echo htmlspecialchars($colorEffectiveCss); ?>">
                                            <?php if ($gi === 0): // الخلفيات ?>
                                                <div class="tc-item" data-label="هيدر الصفحة" data-vars="--header-bg,--body-bg"><div class="tc-header">عنوان الصفحة</div></div>
                                                <div class="tc-row">
                                                    <div class="tc-item" data-label="القائمة الجانبية" data-vars="--sidebar-bg,--sidebar-text"><div class="tc-side">القائمة</div></div>
                                                    <div class="tc-item" data-label="خلفية البطاقة" data-vars="--card-bg,--card-border"><div class="tc-card">بطاقة المثال <span class="text-muted">نص وصفي</span></div></div>
                                                </div>
                                                <div class="tc-row">
                                                    <div class="tc-item" data-label="خلفية الحقل" data-vars="--input-bg,--text-color"><input class="form-control form-control-sm" value="حقل إدخال" readonly></div>
                                                    <div class="tc-item" data-label="خلفية الفلاتر" data-vars="--filter-bg,--hover-bg"><div class="tc-filter">شريط الفلاتر</div></div>
                                                </div>
                                                <div class="tc-item" data-label="خلفية الصفحة" data-vars="--body-bg,--table-stripe"><div class="tc-body">خلفية الصفحة</div></div>
                                            <?php elseif ($gi === 1): // العناوين والنصوص ?>
                                                <div class="tc-item" data-label="عنوان رئيسي" data-vars="--heading-color,--text-color"><h4>عنوان رئيسي</h4></div>
                                                <div class="tc-item" data-label="عنوان فرعي" data-vars="--heading-color,--text-muted"><h6>عنوان فرعي</h6></div>
                                                <div class="tc-item" data-label="النص الأساسي" data-vars="--text-color,--card-bg"><p>هذا نص عادي لعرض البيانات داخل البطاقة.</p></div>
                                                <div class="tc-item" data-label="النص الوصفي" data-vars="--text-muted,--card-bg"><p class="text-muted">هذا نص وصفي أو تلميح.</p></div>
                                                <div class="tc-item" data-label="نص القائمة" data-vars="--sidebar-text,--sidebar-parent-text,--sidebar-child-text"><div class="tc-side">عنصر القائمة</div></div>
                                                <div class="tc-item" data-label="نص الهيدر" data-vars="--header-text,--header-bg"><div class="tc-header">نص الهيدر</div></div>
                                            <?php elseif ($gi === 2): // البيانات والرسائل ?>
                                                <div class="tc-item" data-label="رأس الجدول" data-vars="--border-color,--card-bg"><table class="table table-sm"><thead><tr><th>رأس</th><th>قيمة</th></tr></thead><tbody><tr><td>بيانات</td><td>123</td></tr></tbody></table></div>
                                                <div class="tc-row">
                                                    <div class="tc-item" data-label="رسالة نجاح" data-vars="--success,--success-rgb"><div class="alert alert-success">تم الحفظ بنجاح</div></div>
                                                    <div class="tc-item" data-label="رسالة خطأ" data-vars="--danger,--danger-rgb"><div class="alert alert-danger">حدث خطأ</div></div>
                                                </div>
                                                <div class="tc-row">
                                                    <div class="tc-item" data-label="رسالة تحذير" data-vars="--warning,--warning-rgb"><div class="alert alert-warning">تحذير</div></div>
                                                    <div class="tc-item" data-label="رسالة معلومات" data-vars="--info,--info-rgb"><div class="alert alert-info">معلومة</div></div>
                                                </div>
                                                <div class="tc-item" data-label="الشارات" data-vars="--badge-bg,--card-bg"><span class="system-badge active">نشط</span> <span class="system-badge pending">موقوف</span></div>
                                            <?php else: // الأساسية ?>
                                                <div class="tc-row">
                                                    <div class="tc-item" data-label="الزر الأساسي" data-vars="--primary,--primary-dark,--primary-rgb"><button type="button" class="btn btn-primary">حفظ</button></div>
                                                    <div class="tc-item" data-label="الزر الثانوي" data-vars="--secondary,--primary-light"><button type="button" class="btn btn-outline-primary">عرض</button></div>
                                                </div>
                                                <div class="tc-row">
                                                    <div class="tc-item" data-label="اللون الداكن" data-vars="--dark,--text-color"><div class="tc-swatch" style="background:var(--dark)">داكن</div></div>
                                                    <div class="tc-item" data-label="اللون الفاتح" data-vars="--light,--card-bg"><div class="tc-swatch" style="background:var(--light);color:#000">فاتح</div></div>
                                                </div>
                                                <div class="tc-item" data-label="الأيقونات" data-vars="--icon-color,--card-bg"><i class="fas fa-star fa-2x"></i> لون الأيقونات</div>
                                            <?php endif; ?>
                                        </div>

                                        <h6 class="mt-3 mb-2 text-primary"><i class="bi bi-sliders me-1"></i><?php echo htmlspecialchars($group); ?></h6>
                                        <div class="row g-2">
                                            <?php foreach ($fields as $key => $label):
                                                $val = (string)$colorValue($key);
                                                $pv = $pickerValue($val);
                                            ?>
                                            <div class="col-6 col-md-4 col-lg-3">
                                                <label class="form-label small mb-1"><?php echo htmlspecialchars($label); ?> <small class="text-muted" dir="ltr"><?php echo htmlspecialchars($key); ?></small></label>
                                                <div class="d-flex gap-1">
                                                    <input type="color" class="form-control form-control-color tc-input" data-key="<?php echo $key; ?>" value="<?php echo htmlspecialchars($pv); ?>" style="width:52px;flex:0 0 52px" title="اختر لوناً">
                                                    <input type="text" class="form-control form-control-sm tc-text" data-key="<?php echo $key; ?>" value="<?php echo htmlspecialchars($val); ?>" dir="ltr" placeholder="قيمة CSS">
                                                </div>
                                            </div>
                                            <?php endforeach; ?>
                                        </div>
                                    </div>
                                    <?php $gi++; endforeach; ?>

                                    <div class="tc-editor mt-3" id="tcEditor" style="display:none">
                                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                                            <strong id="tcTitle">—</strong>
                                            <span class="system-badge active" id="tcCurrent">—</span>
                                        </div>
                                        <div class="row g-2">
                                            <div class="col-md-5"><select class="form-select form-select-sm" id="tcVars"></select></div>
                                            <div class="col-md-3"><input type="color" class="form-control form-control-color w-100" id="tcColor"></div>
                                            <div class="col-md-4"><input type="text" class="form-control form-control-sm" id="tcValue" dir="ltr"></div>
                                        </div>
                                        <div id="tcChanges" class="mt-2" style="display:none">
                                            <div class="small fw-bold mb-1"><i class="bi bi-list-check me-1"></i>التعديلات:</div>
                                            <div id="tcChangesList" class="d-flex flex-wrap gap-1"></div>
                                        </div>
                                    </div>

                                    <div class="mt-3 pt-3 border-top d-flex flex-wrap gap-2 align-items-center">
                                        <button type="submit" class="btn btn-primary" id="tcSave"><i class="bi bi-save me-1"></i>حفظ ألوان الثيم</button>
                                        <button type="button" class="btn btn-light" id="tcResetLocal"><i class="bi bi-arrow-counterclockwise me-1"></i>إعادة التعديلات</button>
                                        <button type="button" class="btn btn-outline-danger" id="tcResetSaved"><i class="bi bi-trash me-1"></i>إعادة لقيم الثيم الأصلية</button>
                                        <small class="text-muted">الثيم: <strong><?php echo htmlspecialchars($colorThemeName); ?></strong> — النسق: <strong><?php echo $colorMode === 'dark' ? 'داكن' : 'فاتح'; ?></strong></small>
                                    </div>
                                </form>

                                <form method="POST" action="" id="tcResetForm" style="display:none">
                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                    <input type="hidden" name="action" value="reset_theme_colors">
                                    <input type="hidden" name="target_theme" value="<?php echo htmlspecialchars($colorThemeKey); ?>">
                                    <input type="hidden" name="color_mode" value="<?php echo htmlspecialchars($colorMode); ?>">
                                </form>
                            </div>
                        </div>
                    </div>

                            <!-- التبويب 2: المظهر -->
                            <div class="tab-pane fade" id="theme" role="tabpanel">
<div class="role-card card-item mt-4">
                                    <div class="role-card-header card-item-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                                        <h5 class="mb-0"><i class="bi bi-palette2 me-2"></i>تخصيص ألوان الثيم (شامل)</h5>
                                        <span class="system-badge info">محفوظ داخل الثيم</span>
                                    </div>
                                    <div class="role-card-body card-item-body">
                                        <p class="text-muted mb-3">
                                            <i class="bi bi-info-circle me-1"></i>عدّل ألوان الخلفيات والعناوين والنصوص الوصفية والبيانات والرسائل وكل عناصر الثيم.
                                            تُحفظ القيم داخل الثيم وتُطبَّق على كل صفحات النظام فور اختياره، لكل نسق على حدة.
                                        </p>
                                        <?php $_colorBase = '?custom_theme=' . urlencode($customTarget) . '&contrast_theme=' . urlencode($contrastThemeKey) . '&contrast_mode=' . $contrastMode . '&color_theme='; ?>
                                        <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
                                            <label class="form-label small mb-0">الثيم:</label>
                                            <select class="form-select form-select-sm" style="width:auto" onchange="window.location.href=this.value">
                                                <?php foreach ($styles as $st): ?>
                                                    <option value="<?php echo htmlspecialchars($_colorBase . urlencode($st['style_key']) . '&color_mode=' . $colorMode . '#theme'); ?>"
                                                        <?php echo $st['style_key'] === $colorThemeKey ? 'selected' : ''; ?>>
                                                        <?php echo htmlspecialchars($st['style_name_ar'] ?: $st['style_key']); ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                            <div class="btn-group btn-group-sm" role="group">
                                                <a class="btn <?php echo $colorMode === 'light' ? 'btn-primary' : 'btn-light'; ?>"
                                                   href="<?php echo htmlspecialchars($_colorBase . urlencode($colorThemeKey) . '&color_mode=light#theme'); ?>">فاتح</a>
                                                <a class="btn <?php echo $colorMode === 'dark' ? 'btn-primary' : 'btn-light'; ?>"
                                                   href="<?php echo htmlspecialchars($_colorBase . urlencode($colorThemeKey) . '&color_mode=dark#theme'); ?>">داكن</a>
                                            </div>
                                        </div>

                                        <form method="POST" action="" id="themeColorsForm">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                            <input type="hidden" name="action" value="save_theme_colors">
                                            <input type="hidden" name="target_theme" value="<?php echo htmlspecialchars($colorThemeKey); ?>">
                                            <input type="hidden" name="color_mode" value="<?php echo htmlspecialchars($colorMode); ?>">
                                            <input type="hidden" name="colors_json" id="colorsJson" value="{}">

                                            <?php foreach ($colorCatalog as $group => $fields): ?>
                                                <h6 class="mt-3 mb-2 text-primary"><i class="bi bi-grid me-1"></i><?php echo $group; ?></h6>
                                                <div class="row g-2">
                                                    <?php foreach ($fields as $key => $label):
                                                        $val = (string)$colorValue($key);
                                                        $pv = $pickerValue($val);
                                                    ?>
                                                    <div class="col-6 col-md-4 col-lg-3">
                                                        <label class="form-label small mb-1"><?php echo htmlspecialchars($label); ?> <small class="text-muted" dir="ltr"><?php echo htmlspecialchars($key); ?></small></label>
                                                        <div class="d-flex gap-1">
                                                            <input type="color" class="form-control form-control-color tc-input" data-key="<?php echo $key; ?>" value="<?php echo htmlspecialchars($pv); ?>" style="width:52px;flex:0 0 52px" title="اختر لوناً">
                                                            <input type="text" class="form-control form-control-sm tc-text" data-key="<?php echo $key; ?>" value="<?php echo htmlspecialchars($val); ?>" dir="ltr" placeholder="قيمة CSS">
                                                        </div>
                                                    </div>
                                                    <?php endforeach; ?>
                                                </div>
                                            <?php endforeach; ?>

                                            <div class="mt-3 d-flex flex-wrap gap-3 align-items-center">
                                                <div class="form-check">
                                                    <input class="form-check-input" type="checkbox" name="apply_both" id="applyBoth">
                                                    <label class="form-check-label small" for="applyBoth">تطبيق القيم على النسقين معاً</label>
                                                </div>
                                                <button type="submit" class="btn btn-primary"><i class="bi bi-save me-1"></i>حفظ ألوان الثيم</button>
                                                <small class="text-muted">الثيم: <strong><?php echo htmlspecialchars($colorThemeName); ?></strong> — النسق: <strong><?php echo $colorMode === 'dark' ? 'داكن' : 'فاتح'; ?></strong></small>
                                            </div>
                                        </form>
                                    </div>
                                </div>

                                
                                <div class="role-card card-item">
                                    <div class="role-card-header card-item-header">
                                        <h5 class="mb-0 d-flex align-items-center gap-2">
                                            <i class="bi bi-palette"></i>اختيار المظهر
                                            <span class="badge rounded-pill border text-primary"><?php echo count($styles); ?> ثيمات متاحة</span>
                                        </h5>
                                    </div>
                                    <div class="role-card-body card-item-body">
                                        <p class="text-muted mb-3">
                                            <i class="bi bi-info-circle me-1"></i>اختر المظهر الذي تفضله لعرض النظام. الثيم الأول
                                            (<strong>Default</strong>) هو المظهر الهادئ المصمّم للاستخدام اليومي.
                                            <?php $currentStyle = $user['style_name'] ?? 'default'; ?>
                                            <span class="system-badge active me-2"><?php echo htmlspecialchars($currentStyle); ?></span>
                                        </p>

                                        <form method="POST" action="">
                                            <input type="hidden" name="csrf_token" value="<?php echo $csrfToken; ?>">
                                            <input type="hidden" name="action" value="update_theme">

                                            <div class="row g-3" id="theme-selector">
                                                <?php
                                                foreach ($styles as $style):
                                                    $selected = $style['style_key'] === $currentStyle ? 'checked' : '';
                                                ?>
                                                <div class="col-6 col-md-4 col-lg-3">
                                                    <label class="theme-option <?php echo $style['style_key'] === $currentStyle ? 'selected' : ''; ?>"
                                                           data-theme="<?php echo $style['style_key']; ?>">
                                                        <input type="radio" name="style_name" value="<?php echo $style['style_key']; ?>"
                                                               <?php echo $selected; ?> class="d-none">
                                                        <div class="theme-card">
                                                            <div class="theme-preview-bar theme-<?php echo $style['style_key']; ?>">
                                                                <span class="bar-header"></span>
                                                                <span class="bar-sidebar"></span>
                                                                <span class="bar-content"></span>
                                                            </div>
                                                            <div class="theme-card-body">
                                                                <span class="theme-name-text">
                                                                     <?php echo htmlspecialchars($style['style_name_ar']); ?>
                                                                     <?php if ($style['style_key'] === 'default'): ?>
                                                                         <span class="theme-default-badge">افتراضي</span>
                                                                     <?php endif; ?>
                                                                 </span>
                                                                <?php if ($style['style_key'] === $currentStyle): ?>
                                                                    <span class="system-badge active"><i class="bi bi-check-lg"></i></span>
                                                                <?php else: ?>
                                                                    <span class="theme-check-icon"><i class="bi bi-circle"></i></span>
                                                                <?php endif; ?>
                                                            </div>
                                                        </div>
                                                    </label>
                                                </div>
                                                <?php endforeach; ?>
                                            </div>

                                            <div class="mt-4">
                                                <button type="submit" class="btn btn-primary">
                                                    <i class="bi bi-check2 me-2"></i>حفظ المظهر
                                                </button>
                                            </div>
                                        </form>
                                    </div>
                                </div>

                                <!-- خط الواجهة -->
                            <div class="role-card card-item mt-4">
                                <div class="role-card-header card-item-header">
                                    <h5 class="mb-0"><i class="bi bi-fonts me-2"></i>خط الواجهة</h5>
                                    <span class="system-badge info">محفوظ داخل الثيم</span>
                                </div>
                                <div class="role-card-body card-item-body">
                                    <p class="text-muted small mb-3">
                                        <i class="bi bi-info-circle me-1"></i>الخط وحجمه مرتبطان بالثيم الذي تحرّره، ويُطبَّقان تلقائياً على كل صفحات النظام عند اختيار هذا الثيم. لكل ثيم خطه المستقل.
                                    </p>
                                    <form method="POST" action="" enctype="multipart/form-data" class="row g-3">
                                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                        <input type="hidden" name="action" value="save_theme_fonts">
                                        <input type="hidden" name="font_theme" value="<?php echo htmlspecialchars($fontTargetTheme); ?>">
                                        <div class="col-md-5">
                                            <label class="form-label small">نوع الخط</label>
                                            <select name="ui_font" class="form-select">
                                                <?php foreach ($fontChoices as $val => $label): ?>
                                                    <option value="<?php echo htmlspecialchars($val); ?>" <?php echo $currentFont === $val ? 'selected' : ''; ?>><?php echo htmlspecialchars($label); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-md-3">
                                            <label class="form-label small">حجم الخط</label>
                                            <select name="ui_font_scale" class="form-select">
                                                <?php foreach ([70=>'70%',80=>'80% صغير',90=>'90%',100=>'100% افتراضي',110=>'110%',120=>'120% كبير',130=>'130%',140=>'140%',150=>'150%',175=>'175%',200=>'200%'] as $val=>$label): ?>
                                                    <option value="<?php echo $val; ?>" <?php echo $currentScale === (int)$val ? 'selected' : ''; ?>><?php echo $label; ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-md-4">
                                            <label class="form-label small">أو ارفع خطاً جديداً (woff2/woff/ttf/otf — حتى 5MB)</label>
                                            <input type="file" name="ui_font_file" class="form-control form-control-sm" accept=".woff2,.woff,.ttf,.otf">
                                        </div>
                                        <div class="col-12 d-flex align-items-end">
                                            <button type="submit" class="btn btn-primary"><i class="bi bi-save me-1"></i>حفظ الخط وتطبيقه</button>
                                        </div>
                                    </form>
                                </div>
                            </div>

                            <!-- فحص تباين النصوص والخلفيات -->
                                <div class="role-card card-item mt-4">
                                    <div class="role-card-header card-item-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                                        <h5 class="mb-0"><i class="bi bi-eye2 me-2"></i>فحص تباين النصوص والخلفيات</h5>
                                        <span class="system-badge <?php echo $contrastPass === $contrast['total'] ? 'active' : 'inactive'; ?>" id="ceGlobalBadge">
                                            <?php echo $contrastPass; ?> / <?php echo $contrast['total']; ?> ناجح
                                        </span>
                                    </div>
                                    <div class="role-card-body card-item-body">
                                        <p class="text-muted mb-3">
                                            <i class="bi bi-info-circle me-1"></i>معاينة مباشرة لأزواج النص/الخلفية في الثيم المختار، مع قياس نسبة التباين
                                            وفق <strong>WCAG AA (4.5:1)</strong>. التصحيحات المطبّقة تجعل كل الثيمات تنجح في هذه الفحوص.
                                        </p>

                                        <?php
                                        $_cBase = '?custom_theme=' . urlencode($customTarget) . '&contrast_theme=';
                                        $_cTail = '&contrast_mode=' . $contrastMode . '#theme';
                                        ?>
                                        <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
                                            <label class="form-label small mb-0">الثيم:</label>
                                            <select class="form-select form-select-sm" style="width:auto" onchange="window.location.href=this.value">
                                                <?php foreach ($styles as $st): ?>
                                                    <option value="<?php echo htmlspecialchars($_cBase . urlencode($st['style_key']) . $_cTail); ?>"
                                                        <?php echo $st['style_key'] === $contrastThemeKey ? 'selected' : ''; ?>>
                                                        <?php echo htmlspecialchars($st['style_name_ar'] ?: $st['style_key']); ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                            <div class="btn-group btn-group-sm" role="group" id="ceModeGroup">
                                                <button type="button" class="btn <?php echo $contrastMode === 'light' ? 'btn-primary' : 'btn-light'; ?>" data-mode="light">فاتح</button>
                                                <button type="button" class="btn <?php echo $contrastMode === 'dark' ? 'btn-primary' : 'btn-light'; ?>" data-mode="dark">داكن</button>
                                            </div>
                                            <small class="text-muted">يتغيّر المظهر مباشرة دون إعادة تحميل الصفحة</small>
                                        </div>

                                        <div class="contrast-preview" style="<?php echo htmlspecialchars($contrastVarsCss); ?>">
                                            <div class="contrast-preview-inner">
                                                <span class="cp-item" data-label="زر بحث" data-vars="--btn-solid-fg-primary,--primary,--primary-rgb,--primary-gradient,--btn-primary-bg"><button type="button" class="btn btn-primary">بحث</button></span>
                                                <span class="cp-item" data-label="زر إعادة" data-vars="--text-color,--filter-bg,--border-color,--icon-color"><a class="btn btn-light">إعادة</a></span>
                                                <span class="cp-item" data-label="زر حدودي" data-vars="--btn-outline-fg-primary,--card-bg,--card-border"><button type="button" class="btn btn-outline-primary">عرض</button></span>
                                                <span class="cp-item" data-label="زر حفظ مخصص" data-vars="--btn-solid-fg-primary,--btn-primary-bg,--primary-gradient,--primary"><button type="button" class="btn btn-primary-custom">حفظ</button></span>
                                                <span class="cp-item" data-label="شارة نشط" data-vars="--btn-outline-fg-success,--success,--success-rgb"><span class="system-badge active">نشط</span></span>
                                                <span class="cp-item" data-label="شارة غير نشط" data-vars="--btn-outline-fg-danger,--danger,--danger-rgb"><span class="system-badge inactive">غير نشط</span></span>
                                                <span class="cp-item" data-label="شارة قيد التنفيذ" data-vars="--btn-outline-fg-warning,--warning,--warning-rgb"><span class="system-badge pending">قيد التنفيذ</span></span>
                                                <span class="cp-item" data-label="شارة معلومات" data-vars="--btn-outline-fg-info,--info,--info-rgb"><span class="system-badge info">معلومات</span></span>
                                                <span class="cp-item" data-label="شارة مكتمل" data-vars="--btn-outline-fg-success,--success-rgb,--card-bg"><span class="card-badge success">مكتمل</span></span>
                                                <span class="cp-item" data-label="شارة ملغى" data-vars="--btn-outline-fg-danger,--danger-rgb,--card-bg"><span class="card-badge danger">ملغى</span></span>
                                                <span class="cp-item" data-label="نص خافت" data-vars="--btn-outline-fg-secondary,--card-bg"><span class="text-muted">نص خافت</span></span>
                                                <span class="cp-item" data-label="نص نجاح" data-vars="--btn-outline-fg-success,--card-bg"><span class="text-success">نص نجاح</span></span>
                                                <span class="cp-item" data-label="نص خطر" data-vars="--btn-outline-fg-danger,--card-bg"><span class="text-danger">نص خطر</span></span>
                                                <span class="cp-item" data-label="حقل إدخال" data-vars="--text-color,--input-bg,--border-color"><input class="form-control" value="قيمة حقل" readonly></span>
                                                <span class="cp-item" data-label="رأس جدول" data-vars="--text-color,--card-bg,--primary"><table class="table"><thead><tr><th>رأس جدول</th></tr></thead></table></span>
                                                <span class="cp-item" data-label="رأس الصفحة" data-vars="--header-bg-safe,--primary,--primary-gradient"><span class="cp-header">رأس الصفحة</span></span>
                                            </div>

                                            <div class="contrast-editor mt-3" id="contrastEditor" style="display:none">
                                                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                                                    <strong id="ceTitle">—</strong>
                                                    <span class="system-badge active" id="ceRatio">—</span>
                                                </div>
                                                <p class="text-muted small mb-2">اختر متغيراً لتعديل لونه — يتحدث المعاينة والتباين مباشرة.</p>
                                                <div class="small mb-2"><strong id="ceCurrent">—</strong></div>
                                                <div class="row g-2">
                                                    <div class="col-md-5">
                                                        <select class="form-select form-select-sm" id="ceVars"></select>
                                                    </div>
                                                    <div class="col-md-3">
                                                        <input type="color" class="form-control form-control-color w-100" id="ceColor">
                                                    </div>
                                                    <div class="col-md-4">
                                                        <input type="text" class="form-control form-control-sm" id="ceValue" dir="ltr" placeholder="#RRGGBB أو قيمة CSS">
                                                    </div>
                                                </div>
                                                <div class="mt-2 d-flex flex-wrap gap-2 align-items-center">
                                                    <button type="button" class="btn btn-sm btn-light" id="ceCopy"><i class="bi bi-arrow-down me-1"></i>نسخ إلى تخصيص الألوان</button>
                                                    <button type="button" class="btn btn-sm btn-light" id="ceReset"><i class="bi bi-arrow-counterclockwise me-1"></i>إعادة لهذا الثيم</button>
                                                    <small class="text-muted" id="ceHint"></small>
                                                </div>
                                                <div id="ceChanges" class="mt-2" style="display:none">
                                                    <div class="small fw-bold mb-1"><i class="bi bi-list-check me-1"></i>التعديلات التي أجريتها:</div>
                                                    <div id="ceChangesList" class="d-flex flex-wrap gap-1"></div>
                                                </div>
                                                <form method="POST" action="" id="ceSaveForm" class="mt-3 pt-3 border-top">
                                                    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrfToken); ?>">
                                                    <input type="hidden" name="action" value="save_contrast_overrides">
                                                    <input type="hidden" name="contrast_theme" value="<?php echo htmlspecialchars($contrastThemeKey); ?>">
                                                    <input type="hidden" name="contrast_mode" id="ceSaveMode" value="<?php echo htmlspecialchars($contrastMode); ?>">
                                                    <input type="hidden" name="overrides_json" id="ceOverridesJson" value="{}">
                                                    <button type="submit" class="btn btn-sm btn-primary" id="ceSave" disabled>
                                                        <i class="bi bi-save me-1"></i>حفظ تعديلات التباين
                                                    </button>
                                                    <small class="text-muted ms-2">تُحفظ الألوان على الثيم: <strong><?php echo htmlspecialchars($contrastThemeName); ?></strong></small>
                                                </form>
                                            </div>
                                        </div>

                                        <div class="table-responsive mt-3">
                                            <table class="table table-sm table-bordered mb-0">
                                                <thead class="table-light"><tr><th>العنصر</th><th>نسبة التباين</th><th>الحكم</th></tr></thead>
                                                <tbody id="ceRows">
                                                    <?php foreach ($contrast['rows'] as $row): ?>
                                                        <tr>
                                                            <td><?php echo htmlspecialchars($row['name']); ?></td>
                                                            <td><strong><?php echo htmlspecialchars($row['ratio']); ?>:1</strong></td>
                                                            <td><span class="system-badge <?php echo $row['ok'] ? 'active' : 'inactive'; ?>"><?php echo $row['ok'] ? 'مطابق' : 'منخفض'; ?></span></td>
                                                        </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>

<div class="role-card card-item mt-4">
                                    <div class="role-card-header card-item-header">
                                        <h5 class="mb-0"><i class="bi bi-brush me-2"></i>تخصيص الألوان</h5>
                                    </div>
                                    <div class="role-card-body card-item-body">
                                        <p class="text-muted mb-3">
                                            <i class="bi bi-sliders me-1"></i>تخصيص الألوان الأساسية والخط للمظهر المختار
                                        </p>
                                        <?php
                                        $allOverrides = $_SESSION['theme_overrides'] ?? [];
                                        if (isset($allOverrides['--primary']) || isset($allOverrides['--font-family'])) {
                                            $customTargetOverrides = $allOverrides;
                                        } else {
                                            $customTargetOverrides = $allOverrides[$customTarget] ?? [];
                                        }
                                        $themeOverrides = $customTargetOverrides;
                                        $primaryVal = $themeOverrides['--primary'] ?? ($customTargetVars['--primary'] ?? '');
                                        $primaryDarkVal = $themeOverrides['--primary-dark'] ?? ($customTargetVars['--primary-dark'] ?? '');
                                        $secondaryVal = $themeOverrides['--secondary'] ?? ($customTargetVars['--secondary'] ?? '');
                                        $successVal = $themeOverrides['--success'] ?? ($customTargetVars['--success'] ?? '');
                                        $dangerVal = $themeOverrides['--danger'] ?? ($customTargetVars['--danger'] ?? '');
                                        $warningVal = $themeOverrides['--warning'] ?? ($customTargetVars['--warning'] ?? '');
                                        $infoVal = $themeOverrides['--info'] ?? ($customTargetVars['--info'] ?? '');
                                        $textVal = $themeOverrides['--text-color'] ?? ($customTargetVars['--text-color'] ?? '');
                                        $cardBgVal = $themeOverrides['--card-bg'] ?? ($customTargetVars['--card-bg'] ?? '');
                                        $parentTextVal = $themeOverrides['--sidebar-parent-text'] ?? ($customTargetVars['--sidebar-parent-text'] ?? '#FFFFFF');
                                        $childTextVal = $themeOverrides['--sidebar-child-text'] ?? ($customTargetVars['--sidebar-child-text'] ?? '#E2E8F0');
                                        $fontVal = $themeOverrides['--font-family'] ?? ($customTargetVars['--font-family'] ?? 'Tajawal');
                                        $fonts = [
                                            'Tajawal' => 'Tajawal',
                                            'Cairo' => 'Cairo',
                                            'Almarai' => 'Almarai',
                                            'Noto Kufi Arabic' => 'Noto Kufi Arabic',
                                            'Noto Naskh Arabic' => 'Noto Naskh Arabic',
                                            'Readex Pro' => 'Readex Pro',
                                            'Markazi Text' => 'Markazi Text',
                                            'MF SADU' => 'MF SADU (Be Center)',
                                        ];
                                        ?>
                                        <form method="POST" action="">
                                            <input type="hidden" name="csrf_token" value="<?php echo $csrfToken; ?>">
                                            <input type="hidden" name="action" value="save_theme_overrides">
                                            <div class="row g-4">
                                                <div class="col-lg-8">
                                                    <div class="row g-3 mb-3">
                                                        <div class="col-md-6">
                                                            <label class="form-label fw-bold small"><i class="bi bi-palette me-1"></i>الثيم المراد تخصيصه</label>
                                                            <select name="custom_theme" class="form-select" style="height:50px;" onchange="window.location.href='?custom_theme='+this.value+'#theme'">
                                                                <?php foreach ($styles as $st): ?>
                                                                <option value="<?php echo $st['style_key']; ?>" <?php echo $customTarget === $st['style_key'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($st['style_name_ar']); ?></option>
                                                                <?php endforeach; ?>
                                                            </select>
                                                        </div>
                                                    </div>
                                                    <div class="row g-3">
                                                        <div class="col-md-4">
                                                            <label class="form-label fw-bold small"><i class="bi bi-droplet me-1"></i>اللون الأساسي (Primary)</label>
                                                            <input type="color" name="theme_primary" class="form-control form-control-color"
                                                                   value="<?php echo $primaryVal ?: '#6E4B2A'; ?>" style="height:50px;">
                                                            <small class="text-muted"><code>--primary</code></small>
                                                        </div>
                                                        <div class="col-md-4">
                                                            <label class="form-label fw-bold small"><i class="bi bi-droplet-half me-1"></i>اللون الأساسي الداكن</label>
                                                            <input type="color" name="theme_primary_dark" class="form-control form-control-color"
                                                                   value="<?php echo $primaryDarkVal ?: '#4A331C'; ?>" style="height:50px;">
                                                            <small class="text-muted"><code>--primary-dark</code></small>
                                                        </div>
                                                        <div class="col-md-4">
                                                            <label class="form-label fw-bold small"><i class="bi bi-fonts me-1"></i>نوع الخط</label>
                                                            <select name="theme_font" class="form-select" style="height:50px;">
                                                                <?php foreach ($fonts as $key => $label): ?>
                                                                <option value="<?php echo $key; ?>" <?php echo $fontVal === $key ? 'selected' : ''; ?> style="font-family:'<?php echo $key; ?>',sans-serif;"><?php echo $label; ?></option>
                                                                <?php endforeach; ?>
                                                            </select>
                                                            <small class="text-muted"><code>--font-family</code></small>
                                                        </div>
                                                        <div class="col-md-4">
                                                            <label class="form-label fw-bold small"><i class="bi bi-type me-1"></i>حجم الخط (%)</label>
                                                            <div class="input-group">
                                                                <button type="button" class="btn btn-outline-secondary" onclick="adjustFontScale(-5)">-</button>
                                                                <input type="number" name="theme_font_scale" id="theme_font_scale" class="form-control text-center"
                                                                       value="<?php echo (int)($themeOverrides['--font-scale'] ?? 100); ?>" min="50" max="200" step="5">
                                                                <button type="button" class="btn btn-outline-secondary" onclick="adjustFontScale(5)">+</button>
                                                            </div>
                                                            <small class="text-muted"><code>--font-scale</code></small>
                                                        </div>
                                                    </div>
                                                    <div class="row g-3 mt-2">
                                                        <div class="col-md-3">
                                                            <label class="form-label fw-bold small">الثانوي</label>
                                                            <input type="color" name="theme_secondary" class="form-control form-control-color"
                                                                   value="<?php echo $secondaryVal ?: '#D4AF37'; ?>" style="height:50px;">
                                                            <small class="text-muted"><code>--secondary</code></small>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <label class="form-label fw-bold small">نجاح</label>
                                                            <input type="color" name="theme_success" class="form-control form-control-color"
                                                                   value="<?php echo $successVal ?: '#16a34a'; ?>" style="height:50px;">
                                                            <small class="text-muted"><code>--success</code></small>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <label class="form-label fw-bold small">خطر</label>
                                                            <input type="color" name="theme_danger" class="form-control form-control-color"
                                                                   value="<?php echo $dangerVal ?: '#dc2626'; ?>" style="height:50px;">
                                                            <small class="text-muted"><code>--danger</code></small>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <label class="form-label fw-bold small">تحذير</label>
                                                            <input type="color" name="theme_warning" class="form-control form-control-color"
                                                                   value="<?php echo $warningVal ?: '#d97706'; ?>" style="height:50px;">
                                                            <small class="text-muted"><code>--warning</code></small>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <label class="form-label fw-bold small">معلومة</label>
                                                            <input type="color" name="theme_info" class="form-control form-control-color"
                                                                   value="<?php echo $infoVal ?: '#B8864B'; ?>" style="height:50px;">
                                                            <small class="text-muted"><code>--info</code></small>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <label class="form-label fw-bold small">لون النص</label>
                                                            <input type="color" name="theme_text" class="form-control form-control-color"
                                                                   value="<?php echo $textVal ?: '#3E2A1A'; ?>" style="height:50px;">
                                                            <small class="text-muted"><code>--text-color</code></small>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <label class="form-label fw-bold small">خلفية البطاقات</label>
                                                            <input type="color" name="theme_card_bg" class="form-control form-control-color"
                                                                   value="<?php echo $cardBgVal ?: '#F2E4CE'; ?>" style="height:50px;">
                                                            <small class="text-muted"><code>--card-bg</code></small>
                                                        </div>
                                                    </div>
                                                    <div class="row g-3 mt-2">
                                                        <div class="col-12">
                                                            <label class="form-label fw-bold small text-primary mb-0"><i class="bi bi-list me-1"></i>ألوان القائمة الجانبية</label>
                                                            <small class="text-muted">عنوان المجموعة (أب) يظهر أوضح من الوحدات الابنة.</small>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <label class="form-label fw-bold small">لون عناوين المجموعات (الأب)</label>
                                                            <input type="color" name="theme_sidebar_parent_text" class="form-control form-control-color"
                                                                   value="<?php echo $parentTextVal ?: '#FFFFFF'; ?>" style="height:50px;">
                                                            <small class="text-muted"><code>--sidebar-parent-text</code></small>
                                                        </div>
                                                        <div class="col-md-3">
                                                            <label class="form-label fw-bold small">لون الوحدات الابنة</label>
                                                            <input type="color" name="theme_sidebar_child_text" class="form-control form-control-color"
                                                                   value="<?php echo $childTextVal ?: '#E2E8F0'; ?>" style="height:50px;">
                                                            <small class="text-muted"><code>--sidebar-child-text</code></small>
                                                        </div>
                                                    </div>

                                                    <div class="d-flex gap-2 mt-4">
                                                        <button type="submit" class="btn btn-primary"><i class="bi bi-check2 me-1"></i>حفظ</button>
                                                        <a href="?action=reset_theme_overrides" class="btn btn-light"><i class="bi bi-arrow-counterclockwise me-1"></i>إعادة تعيين</a>
                                                    </div>
                                                </div>
                                                <div class="col-lg-4">
                                                    <div class="theme-preview-box">
                                                        <div class="preview-header">
                                                            <span class="preview-logo"></span>
                                                            <span class="preview-nav"></span>
                                                        </div>
                                                        <div class="preview-body">
                                                            <div class="preview-card">
                                                                <div class="preview-card-line"></div>
                                                                <div class="preview-card-line short"></div>
                                                            </div>
                                                            <div class="preview-card">
                                                                <div class="preview-card-line"></div>
                                                                <div class="preview-card-line short"></div>
                                                            </div>
                                                            <div class="preview-btn"></div>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        <script>
function adjustFontScale(delta) {
    var inp = document.getElementById('theme_font_scale');
    if (!inp) return;
    var v = parseInt(inp.value || '100', 10) + delta;
    if (v < 50) v = 50;
    if (v > 200) v = 200;
    inp.value = v;
}
</script>
</form>
                                    </div>
                                </div>

                                <style>
                                .theme-card {
                                    cursor:pointer;
                                    border:2px solid var(--border-color);
                                    border-radius:var(--radius-md);
                                    overflow:hidden;
                                    transition:var(--transition);
                                    background:var(--card-bg);
                                }
                                .theme-card:hover {
                                    border-color:var(--primary);
                                    box-shadow:var(--shadow-sm);
                                }
                                .theme-option.selected .theme-card,
                                .theme-option input:checked ~ .theme-card {
                                    border-color:var(--primary);
                                    box-shadow:0 0 0 3px var(--primary-light);
                                }
                                .theme-preview-bar {
                                    height:56px;
                                    flex:0 0 56px;
                                    display:flex;
                                    overflow:hidden;
                                }
                                .theme-preview-bar span { flex:1; transition:var(--transition); }
                                .theme-preview-bar .bar-header { background:var(--dark); }
                                .theme-preview-bar .bar-sidebar { background:var(--secondary); }
                                .theme-preview-bar .bar-content { background:var(--body-bg); }
                                <?php foreach ($styles as $style):
                                    $vars = json_decode($style['css_variables'] ?? '{}', true);
                                    if (!$vars) continue;
                                    $primary = $vars['--primary'] ?? '#667eea';
                                    $headerBg = $vars['--header-bg'] ?? $primary;
                                    $sidebarBg = $vars['--sidebar-bg'] ?? '#1e2a3a';
                                    $bodyBg = $vars['--body-bg'] ?? '#f1f5f9';
                                ?>
                                .theme-<?php echo $style['style_key']; ?> .bar-header { background:<?php echo $headerBg; ?>; }
                                .theme-<?php echo $style['style_key']; ?> .bar-sidebar { background:<?php echo $sidebarBg; ?>; }
                                .theme-<?php echo $style['style_key']; ?> .bar-content { background:<?php echo $bodyBg; ?>; }
                                <?php endforeach; ?>
                                .theme-card-body {
                                    padding:0.65rem 0.85rem;
                                    display:flex;
                                    align-items:center;
                                    justify-content:space-between;
                                    gap:0.5rem;
                                    border-top:1px solid var(--border-color);
                                }
                                #theme-selector > div { display:flex; }
                                 #theme-selector .theme-option { flex:1; }
                                 .theme-card { height:100%; display:flex; flex-direction:column; }
                                 .theme-name-text {
                                    display:block;
                                    font-weight:700;
                                    font-size:0.82rem;
                                    line-height:1.35;
                                    min-height:2.7em;
                                    word-break:break-word;
                                    color:var(--text-color);
                                }
                                .theme-default-badge {
                                     display:inline-block;
                                     font-size:0.62rem;
                                     font-weight:700;
                                     line-height:1;
                                     padding:3px 6px;
                                     border-radius:999px;
                                     background:rgba(13,148,136,0.14);
                                     color:var(--primary);
                                     margin-right:4px;
                                     vertical-align:middle;
                                 }
                                 .theme-card-body {
                                    min-height:72px;
                                    flex:1 1 auto;
                                    align-items:flex-start;
                                    padding:0.7rem 0.85rem;
                                }
                                 .theme-check-icon { color:var(--text-muted); font-size:0.85rem; }
                                .theme-option.selected .theme-check-icon { color:var(--primary); }
                                .theme-preview-box {
                                    background:var(--card-bg);
                                    border:1px solid var(--border-color);
                                    border-radius:var(--radius-md);
                                    overflow:hidden;
                                    box-shadow:var(--shadow-sm);
                                }
                                .preview-header {
                                    height:32px;
                                    background:var(--sidebar-bg);
                                    display:flex;
                                    align-items:center;
                                    padding:0 12px;
                                    gap:8px;
                                }
                                .preview-logo {
                                    width:20px;height:20px;
                                    border-radius:6px;
                                    background:var(--primary-gradient);
                                }
                                .preview-nav {
                                    width:60px;height:6px;
                                    border-radius:3px;
                                    background:rgba(255,255,255,0.2);
                                }
                                .preview-body {
                                    padding:12px;
                                    display:flex;
                                    flex-direction:column;
                                    gap:8px;
                                }
                                .preview-card {
                                    background:var(--card-bg);
                                    border:1px solid var(--border-color);
                                    border-radius:var(--radius-sm);
                                    padding:10px;
                                }
                                .preview-card-line {
                                    height:6px;
                                    border-radius:3px;
                                    background:var(--border-color);
                                    margin-bottom:6px;
                                }
                                .preview-card-line.short { width:60%; }
                                .preview-btn {
                                    height:28px;
                                    border-radius:6px;
                                    background:var(--primary-gradient);
                                }
                                </style>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>



<script>
$(document).ready(function() {
    // إظهار/إخفاء كلمة المرور
    $('.toggle-password').on('click', function() {
        const target = $(this).data('target');
        const input = $('#' + target);
        const icon = $(this).find('i');
        
        if (input.attr('type') === 'password') {
            input.attr('type', 'text');
            icon.removeClass('fa-eye').addClass('fa-eye-slash');
        } else {
            input.attr('type', 'password');
            icon.removeClass('fa-eye-slash').addClass('fa-eye');
        }
    });
    
    // التحقق من تطابق كلمة المرور
    $('#new_password, #confirm_password').on('keyup', function() {
        const newPass = $('#new_password').val();
        const confirmPass = $('#confirm_password').val();
        
        if (newPass !== '' && confirmPass !== '') {
            if (newPass === confirmPass) {
                $('#password-match-error').hide();
                $('#confirm_password').removeClass('is-invalid').addClass('is-valid');
            } else {
                $('#password-match-error').show();
                $('#confirm_password').removeClass('is-valid').addClass('is-invalid');
            }
        } else {
            $('#confirm_password').removeClass('is-invalid is-valid');
            $('#password-match-error').hide();
        }
    });
    
    // قوة كلمة المرور
    $('#new_password').on('keyup', function() {
        const password = $(this).val();
        const strengthEl = $('#password-strength');
        
        if (password.length === 0) {
            strengthEl.html('');
            return;
        }
        
        let strength = 0;
        if (password.length >= 6) strength++;
        if (password.length >= 8) strength++;
        if (/[a-z]/.test(password) && /[A-Z]/.test(password)) strength++;
        if (/[0-9]/.test(password)) strength++;
        if (/[^a-zA-Z0-9]/.test(password)) strength++;
        
        let strengthText = '';
        let strengthClass = '';
        
        if (strength <= 2) {
            strengthText = 'ضعيفة';
            strengthClass = 'text-danger';
        } else if (strength <= 3) {
            strengthText = 'متوسطة';
            strengthClass = 'text-warning';
        } else {
            strengthText = 'قوية';
            strengthClass = 'text-success';
        }
        
        strengthEl.html('قوة كلمة المرور: <span class="' + strengthClass + ' fw-bold">' + strengthText + '</span>');
    });
    
    // تحميل الجلسات النشطة (عبر AJAX)
    function loadActiveSessions() {
        $.ajax({
            url: 'get_sessions.php',
            method: 'GET',
            dataType: 'json',
            success: function(response) {
                if (response.success && response.sessions && response.sessions.length > 0) {
                    let html = '';
                    response.sessions.forEach(function(session) {
                        const isCurrent = session.is_current ? true : false;
                        html += '<tr>' +
                            '<td>' + (session.user_agent || 'غير معروف') + 
                            (isCurrent ? ' <span class="system-badge active">الحالية</span>' : '') + '</td>' +
                            '<td>' + (session.ip_address || '---') + '</td>' +
                            '<td>' + (session.last_activity ? new Date(session.last_activity * 1000).toLocaleString('ar-EG') : '---') + '</td>' +
                            '<td>' + 
                            (!isCurrent ? '<button class="btn btn-sm btn-outline-danger terminate-session" data-session-id="' + session.id + '"><i class="fas fa-times"></i> إنهاء</button>' : '') +
                            '</td>' +
                            '</tr>';
                    });
                    $('#sessions-list').html(html);
                } else {
                    $('#sessions-list').html('<tr><td colspan="4" class="text-center text-muted py-4">لا توجد جلسات نشطة أخرى</td></tr>');
                }
            },
            error: function() {
                $('#sessions-list').html('<tr><td colspan="4" class="text-center text-danger py-4">حدث خطأ في تحميل الجلسات</td></tr>');
            }
        });
    }
    
    // عند النقر على تبويب الجلسات، قم بتحميلها
    $('#sessions-tab').on('click', function() {
        loadActiveSessions();
    });
    
    // إنهاء جلسة محددة
    $(document).on('click', '.terminate-session', function() {
        const button = $(this);
        const sessionId = button.data('session-id');
        
        if (confirm('هل أنت متأكد من إنهاء هذه الجلسة؟')) {
            $.ajax({
                url: 'terminate_session.php',
                method: 'POST',
                data: { session_id: sessionId, csrf_token: '<?php echo $csrfToken; ?>' },
                dataType: 'json',
                success: function(response) {
                    if (response.success) {
                        loadActiveSessions();
                    } else {
                        alert(response.message || 'حدث خطأ أثناء إنهاء الجلسة');
                    }
                },
                error: function() {
                    alert('حدث خطأ في الاتصال بالخادم');
                }
            });
        }
    });
    
    // إذا تم تحميل الصفحة وتبويب الجلسات نشط بالفعل (لن يحدث لأن التبويب الأول active)
    if ($('#sessions-tab').hasClass('active')) {
        loadActiveSessions();
    }
    
    // Theme selector
    $('#theme-selector').on('click', '.theme-option', function() {
        $('#theme-selector .theme-option').removeClass('selected');
        $(this).addClass('selected');
        $(this).find('input[type="radio"]').prop('checked', true);
    });

    // فتح تبويب المظهر تلقائيًا عند العودة برابط يحوي #theme (بعد تغيير الثيم المخصص)
    (function() {
        var hash = window.location.hash;
        if (!hash || hash.charAt(0) !== '#' || typeof bootstrap === 'undefined') return;
        var $tab = $('button[data-bs-target="' + hash + '"]');
        if ($tab.length) new bootstrap.Tab($tab[0]).show();
    })();

    // معاينة حية لألوان الثيم المخصص داخل بطاقة المعاينة
    (function() {
        var $box = $('.theme-preview-box');
        if (!$box.length) return;
        $('#theme input[type="color"]').on('input change', function() {
            var v = this.value;
            switch (this.name) {
                case 'theme_primary':
                case 'theme_primary_dark':
                    $('.preview-logo, .preview-btn', $box).css('background', v);
                    break;
                case 'theme_secondary':
                    $('.preview-header', $box).css('background', v);
                    break;
                case 'theme_card_bg':
                    $('.preview-card', $box).css('background', v);
                    break;
                case 'theme_sidebar_parent_text':
                    $('.preview-nav', $box).css('background', v);
                    break;
                case 'theme_sidebar_child_text':
                    $('.preview-card-line:not(.short)', $box).css('background', v);
                    break;
                case 'theme_text':
                    $('.preview-card-line', $box).css('background', v);
                    break;
            }
        });
    })();

    // ===== تخصيص ألوان الثيم: أقسام + معاينة قابلة للنقر + حفظ/إعادة =====
    (function() {
        var $form=$('#themeColorsForm'); if (!$form.length) return;
        var $editor=$('#tcEditor'), $varsSel=$('#tcVars'), $color=$('#tcColor'),
            $value=$('#tcValue'), $current=$('#tcCurrent'), $title=$('#tcTitle');
        var activeNode=null, changes={}, initialStyles={};

        $form.find('.tc-preview').each(function(){ initialStyles[this.id]=this.getAttribute('style')||''; });

        function parseColor(c) {
            if (!c) return null;
            c=String(c).trim();
            var h=c.match(/^#([0-9a-f]{3}|[0-9a-f]{6})$/i);
            if (h) { var s=h[1].length===3?h[1].split('').map(function(x){return x+x;}).join(''):h[1];
                return {r:parseInt(s.substr(0,2),16),g:parseInt(s.substr(2,2),16),b:parseInt(s.substr(4,2),16)}; }
            var m=c.match(/rgba?\(\s*([\d.]+)\s*,\s*([\d.]+)\s*,\s*([\d.]+)/);
            if (m) return {r:+m[1],g:+m[2],b:+m[3]};
            var g=c.match(/#([0-9a-f]{6})/i);
            if (g) return {r:parseInt(g[1].substr(0,2),16),g:parseInt(g[1].substr(2,2),16),b:parseInt(g[1].substr(4,2),16)};
            return null;
        }
        function toHex(c) { return '#'+[c.r,c.g,c.b].map(function(v){return ('0'+Math.round(v).toString(16)).slice(-2);}).join(''); }

        // تبديل الأقسام
        $('#tcCats').on('click','button',function(){
            var cat=$(this).data('cat');
            $('#tcCats button').removeClass('active');
            $(this).addClass('active');
            $('.tc-panel').hide().filter('[data-cat="'+cat+'"]').show();
            $editor.hide();
        });

        // النقر على عنصر في المعاينة
        $form.on('click','.tc-item',function(e){
            e.preventDefault();
            var $item=$(this);
            activeNode=$item.closest('.tc-preview').get(0);
            $('.tc-item',activeNode).removeClass('tc-active');
            $item.addClass('tc-active');
            var vars=($item.data('vars')||'').split(',').filter(Boolean);
            $title.text('العنصر: '+($item.data('label')||''));
            $varsSel.empty();
            vars.forEach(function(v){ $varsSel.append($('<option></option>').val(v).text(v)); });
            $editor.show();
            selectVar(vars[0]);
        });

        function selectVar(v) {
            if (!v) return;
            $varsSel.val(v);
            var raw=getComputedStyle(activeNode).getPropertyValue(v).trim();
            var c=parseColor(raw);
            $value.val(raw);
            $color.val(c?toHex(c):'#000000');
            $current.text('اللون المستخدم: '+(c?toHex(c):raw));
        }
        $varsSel.on('change',function(){ selectVar(this.value); });

        function applyColor() {
            var v=$varsSel.val(); if (!v||!activeNode) return;
            var raw=($value.val()||'').trim() || $color.val();
            if (!changes[v]) changes[v]={old:getComputedStyle(activeNode).getPropertyValue(v).trim()||raw, now:raw};
            changes[v].now=raw;
            activeNode.style.setProperty(v,raw);
            $form.find('.tc-text[data-key="'+v+'"]').val(raw);
            var c=parseColor(raw);
            if (c) $color.val(toHex(c));
            $current.text('اللون المستخدم: '+(c?toHex(c):raw));
            renderChanges();
        }
        $color.on('input change',function(){ $value.val(this.value); applyColor(); });
        $value.on('input change',applyColor);

        function renderChanges() {
            var keys=Object.keys(changes);
            $('#tcChanges').toggle(keys.length>0);
            var $list=$('#tcChangesList').empty();
            keys.forEach(function(k){
                $('<span class="system-badge info"></span>')
                    .html('<span dir="ltr">'+k+'</span>: <span dir="ltr">'+changes[k].old+'</span> ← <strong dir="ltr">'+changes[k].now+'</strong>')
                    .appendTo($list);
            });
        }

        // مزامنة حقول الألوان العادية
        $form.on('input','.tc-input',function(){ $form.find('.tc-text[data-key="'+$(this).data('key')+'"]').val(this.value); });
        $form.on('input','.tc-text',function(){
            var k=$(this).data('key'), v=this.value;
            if (/^#[0-9a-fA-F]{6}$/.test(v)) $form.find('.tc-input[data-key="'+k+'"]').val(v);
        });

        // حفظ
        $form.on('submit',function(){
            var out=changes;
            $form.find('.tc-text').each(function(){
                var el=$(this), key=el.data('key'), now=el.val().trim();
                if (now!=='' && !out[key]) out[key]=now;
            });
            $('#colorsJson').val(JSON.stringify(out));
            return true;
        });

        // إعادة التعديلات غير المحفوظة
        $('#tcResetLocal').on('click',function(){
            changes={};
            $form.find('.tc-preview').each(function(){ this.setAttribute('style', initialStyles[this.id]||''); });
            renderChanges();
            $editor.hide();
            location.reload();
        });
        // إعادة لقيم الثيم الأصلية (من DB)
        $('#tcResetSaved').on('click',function(){
            if (window.Swal) {
                Swal.fire({title:'إعادة ألوان الثيم؟',text:'ستُحذف الألوان المخصصة لهذا النسق.',icon:'warning',showCancelButton:true,confirmButtonText:'نعم، إعادة',cancelButtonText:'إلغاء'})
                .then(function(r){ if (r.isConfirmed) $('#tcResetForm').submit(); });
            } else if (confirm('إعادة ألوان الثيم؟')) $('#tcResetForm').submit();
        });
    })();

    // ===== محرر تباين المعاينة: انقر على أي عنصر لعرض ألوانه وتعديلها =====
    (function() {
        var $preview = $('.contrast-preview');
        if (!$preview.length || !$('#contrastEditor').length) return;
        var overrides = {};
        var $editor = $('#contrastEditor'), $varsSel = $('#ceVars'),
            $color = $('#ceColor'), $value = $('#ceValue'),
            $ratio = $('#ceRatio'), $title = $('#ceTitle'), $hint = $('#ceHint');
        var node = $preview.get(0);
        var initialCss = node.getAttribute('style') || '';
        var bothModes = <?php echo json_encode($contrastBoth, JSON_UNESCAPED_UNICODE); ?>;
        var currentMode = '<?php echo $contrastMode; ?>';
        var changeLog = {};

        var mapToForm = {
            '--primary':'theme_primary', '--primary-dark':'theme_primary_dark',
            '--secondary':'theme_secondary', '--success':'theme_success',
            '--danger':'theme_danger', '--warning':'theme_warning', '--info':'theme_info',
            '--text-color':'theme_text', '--card-bg':'theme_card_bg',
            '--font-family':'theme_font', '--font-scale':'theme_font_scale'
        };

        function parseColor(c) {
            if (!c) return null;
            c = String(c).trim();
            var h = c.match(/^#([0-9a-f]{3}|[0-9a-f]{6})$/i);
            if (h) {
                var s = h[1].length === 3 ? h[1].split('').map(function(x){return x+x;}).join('') : h[1];
                return { r:parseInt(s.substr(0,2),16), g:parseInt(s.substr(2,2),16), b:parseInt(s.substr(4,2),16), a:1 };
            }
            var m = c.match(/rgba?\(\s*([\d.]+)\s*,\s*([\d.]+)\s*,\s*([\d.]+)(?:\s*,\s*([\d.]+))?/);
            if (!m) return null;
            return { r:+m[1], g:+m[2], b:+m[3], a:(m[4]!==undefined?+m[4]:1) };
        }
        // حلّ القيمة إلى لون حقيقي: متغير var()، تدرّج، hex أو rgb
        function resolveColor(raw, depth) {
            depth = depth || 0;
            if (!raw || depth > 5) return '#000000';
            raw = String(raw).trim();
            var ref = raw.match(/^var\(([^,)]+)(?:\s*,.*)?\)$/);
            if (ref) return resolveColor(getComputedStyle(node).getPropertyValue(ref[1].trim()), depth + 1);
            var c = parseColor(raw);
            if (c) return toHex(c);
            var grad = raw.match(/rgba?\(\s*([\d.]+)\s*,\s*([\d.]+)\s*,\s*([\d.]+)/);
            if (grad) return toHex({r:+grad[1],g:+grad[2],b:+grad[3]});
            return '#000000';
        }
        function toHex(c) {
            return '#' + [c.r,c.g,c.b].map(function(v){ return ('0'+Math.round(v).toString(16)).slice(-2); }).join('');
        }
        function lum(c) {
            var f = function(v){ v/=255; return v<=0.03928?v/12.92:Math.pow((v+0.055)/1.055,2.4); };
            return 0.2126*f(c.r)+0.7152*f(c.g)+0.0722*f(c.b);
        }
        function ratio(a,b) { var x=lum(a), y=lum(b); return (Math.max(x,y)+0.05)/(Math.min(x,y)+0.05); }
        function over(t,b) {
            var a=t.a;
            return { r:t.r*a+b.r*(1-a), g:t.g*a+b.g*(1-a), b:t.b*a+b.b*(1-a), a:1 };
        }
        function effBg(el) {
            var layers=[], cur=el;
            while (cur && cur.nodeType===1) {
                var cs=getComputedStyle(cur), bg=parseColor(cs.backgroundColor);
                if (cs.backgroundImage && cs.backgroundImage!=='none') {
                    var m=cs.backgroundImage.match(/rgba?\(\s*([\d.]+)\s*,\s*([\d.]+)\s*,\s*([\d.]+)/);
                    if (m) bg={r:+m[1],g:+m[2],b:+m[3],a:1};
                }
                if (bg && bg.a>0) layers.push(bg);
                if (bg && bg.a>=1) break;
                cur=cur.parentElement;
            }
            var out={r:255,g:255,b:255,a:1};
            for (var i=layers.length-1;i>=0;i--) out=over(layers[i],out);
            return out;
        }
        function updateRatio() {
            var $item=$('.cp-item.cp-active',$preview);
            if (!$item.length) return;
            var dom=$item.get(0);
            var el=dom.firstElementChild||dom;
            var fg=parseColor(getComputedStyle(el).color), bg=effBg(el);
            if (!fg || !bg) { $ratio.text('—'); return; }
            var r=ratio(fg,bg);
            $ratio.removeClass('active inactive').addClass(r>=4.5?'active':'inactive')
                   .text(r.toFixed(2)+':1 '+(r>=4.5?'✓':'✗'));
        }
        function selectVar(v) {
            if (!v) return;
            $varsSel.val(v);
            var raw=getComputedStyle(node).getPropertyValue(v).trim();
            var hex=resolveColor(raw);
            $value.val(raw);
            $color.val(hex);
            $('#ceCurrent').text('اللون المستخدم حالياً: ' + hex);
            $hint.text(mapToForm[v] ? ('يرتبط بحقل: '+mapToForm[v]) : 'متغير مشتق — يُحدَّث تلقائياً من الألوان الأساسية');
        }
        function renderChanges() {
            var keys=Object.keys(changeLog);
            $('#ceChanges').toggle(keys.length>0);
            var $list=$('#ceChangesList').empty();
            keys.forEach(function(k){
                var entry=changeLog[k];
                $('<span class="system-badge info"></span>')
                    .html('<span dir="ltr">'+k+'</span>: <span dir="ltr">'+entry.old+'</span> ← <strong dir="ltr">'+entry.now+'</strong>')
                    .appendTo($list);
            });
            $('#ceOverridesJson').val(JSON.stringify(overrides));
            $('#ceSave').prop('disabled', keys.length===0);
        }
        function updateColor() {
            var v=$varsSel.val(); if (!v) return;
            var raw=($value.val()||'').trim() || $color.val();
            if (!changeLog[v]) {
                changeLog[v]={old: resolveColor(getComputedStyle(document.documentElement).getPropertyValue(v)) || raw, now: raw};
            }
            changeLog[v].now = raw;
            overrides[v]=raw;
            node.style.setProperty(v,raw);
            var m=v.match(/^--(primary|secondary|success|danger|warning|info)$/);
            if (m) {
                var c=parseColor(raw)||parseColor($color.val());
                if (c) node.style.setProperty('--'+m[1]+'-rgb', Math.round(c.r)+','+Math.round(c.g)+','+Math.round(c.b));
            }
            $('#ceCurrent').text('اللون المستخدم حالياً: ' + resolveColor(raw));
            renderChanges();
            updateRatio();
        }
        $preview.on('click','.cp-item',function(){
            var $item=$(this);
            $('.cp-item',$preview).removeClass('cp-active');
            $item.addClass('cp-active');
            var vars=($item.data('vars')||'').split(',').filter(Boolean);
            $title.text('العنصر: '+($item.data('label')||''));
            $varsSel.empty();
            vars.forEach(function(v){ $varsSel.append($('<option></option>').val(v).text(v)); });
            $editor.show();
            selectVar(vars[0]);
            updateRatio();
        });
        $varsSel.on('change',function(){ selectVar(this.value); });
        $color.on('input change',function(){ $value.val(this.value); updateColor(); });
        $value.on('input change',updateColor);
        $('#ceReset').on('click',function(){
            var v=$varsSel.val(); if (!v) return;
            overrides = {};
            changeLog = {};
            node.setAttribute('style', initialCss);
            renderChanges();
            selectVar(v);
            updateRatio();
        });

        // تبديل الوضع (فاتح/داكن) مباشرة دون إعادة تحميل الصفحة
        function renderRows(rows) {
            var $tb=$('#ceRows').empty();
            rows.forEach(function(r){
                $('<tr></tr>')
                    .append($('<td></td>').text(r.name))
                    .append($('<td></td>').html('<strong>'+r.ratio+':1</strong>'))
                    .append($('<td></td>').html('<span class="system-badge '+(r.ok?'active':'inactive')+'">'+(r.ok?'مطابق':'منخفض')+'</span>'))
                    .appendTo($tb);
            });
        }
        $('#ceModeGroup').on('click','button',function(){
            var mode=$(this).data('mode');
            if (!bothModes[mode]) return;
            currentMode=mode;
            initialCss = bothModes[mode].css;
            $('#ceSaveMode').val(mode);
            $('#ceModeGroup button').removeClass('btn-primary').addClass('btn-light');
            $(this).removeClass('btn-light').addClass('btn-primary');
            node.setAttribute('style', bothModes[mode].css);
            overrides={}; changeLog={}; renderChanges();
            renderRows(bothModes[mode].rows);
            var b=$('#ceGlobalBadge');
            b.text(bothModes[mode].pass+' / '+bothModes[mode].total+' ناجح')
             .removeClass('active inactive').addClass(bothModes[mode].pass===bothModes[mode].total?'active':'inactive');
            var v=$varsSel.val();
            if (v) selectVar(v);
            updateRatio();
        });
        $('#ceCopy').on('click',function(){
            var copied=0;
            Object.keys(overrides).forEach(function(v){
                var name=mapToForm[v]; if (!name) return;
                var input=document.querySelector('[name="'+name+'"]'); if (!input) return;
                var val=overrides[v], c=parseColor(val);
                if (c && input.type==='color') val=toHex(c);
                $(input).val(val).trigger('change');
                copied++;
            });
            if (copied) {
                // موجّه نموذج التخصيص إلى الثيم الذي نعدّله دون إعادة تحميل الصفحة
                $('select[name="custom_theme"]').val('<?php echo $contrastThemeKey; ?>');
                $('html,body').animate({scrollTop: $('#theme').offset().top-20},300);
                if (window.Swal) Swal.fire({icon:'success',title:'تم النسخ',text:'تم نسخ '+copied+' لون إلى تخصيص الألوان — احفظ التغييرات لتثبيتها.',timer:2600,showConfirmButton:false});
            } else if (window.Swal) {
                Swal.fire({icon:'info',title:'لا توجد حقول مطابقة',text:'هذه المتغيرات مشتقة ولا تملك حقولاً مباشرة في نموذج التخصيص.',timer:2600,showConfirmButton:false});
            }
        });
    })();

    // إنهاء جميع الجلسات الأخرى
    window.terminateAllSessions = function() {
        Swal.fire({
            title: 'إنهاء جميع الجلسات الأخرى؟',
            text: 'سيتم تسجيل الخروج من جميع الأجهزة الأخرى ما عدا هذا الجهاز',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: 'نعم، إنهاء الكل',
            cancelButtonText: 'إلغاء',
            confirmButtonColor: '#dc3545',
        }).then(result => {
            if (result.isConfirmed) {
                $.ajax({
                    url: 'terminate_all_sessions.php',
                    method: 'POST',
                    data: { csrf_token: '<?php echo $csrfToken; ?>' },
                    dataType: 'json',
                    success: function(response) {
                        if (response.success) {
                            Swal.fire({
                                title: 'تم',
                                text: response.message || 'تم إنهاء جميع الجلسات الأخرى بنجاح',
                                icon: 'success',
                                confirmButtonText: 'حسناً'
                            }).then(() => { loadActiveSessions(); });
                        } else {
                            Swal.fire({ title: 'خطأ', text: response.message || 'حدث خطأ', icon: 'error', confirmButtonText: 'حسناً' });
                        }
                    },
                    error: function() {
                        Swal.fire({ title: 'خطأ', text: 'حدث خطأ في الاتصال بالخادم', icon: 'error', confirmButtonText: 'حسناً' });
                    }
                });
            }
        });
    };
});
</script>

<?php
// تضمين الفوتر
include '../../includes/footer.php';
?>
