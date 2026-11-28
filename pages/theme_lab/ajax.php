<?php
/**
 * مختبر الثيمات - نقطة AJAX لقراءة وحفظ تخصيصات عناصر النموذج.
 * الحماية: جلسة + صلاحية مدير + CSRF (تُفرض تلقائياً في config.php لكل POST).
 */
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../includes/helpers.php';

header('Content-Type: application/json; charset=utf-8');

function lab_json($data, $status = 200) {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (empty($_SESSION['user_id']) || !isAdminUser()) {
    lab_json(['success' => false, 'message' => 'غير مصرح بالوصول إلى مختبر الثيمات'], 403);
}

$registry  = require __DIR__ . '/registry.php';
$propDefs  = $registry['props'];
$elements  = $registry['elements'];
$action    = $_GET['action'] ?? '';

$input = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $raw   = file_get_contents('php://input');
    $input = json_decode($raw, true);
    if (!is_array($input)) $input = $_POST;
}

/** تنظيف قيمة CSS ومنع أي حقن (لا فاصلة منقوطة/أقواس مجعدة/دوال خطيرة). */
function lab_sanitize_css($prop, $value) {
    $v = trim((string)$value);
    if ($v === '' || strlen($v) > 200) return null;
    if (preg_match('/[;{}<>\\\\@]|url\s*\(|expression\s*\(|javascript\s*:/i', $v)) return null;

    switch ($prop) {
        case 'color':
        case 'background-color':
        case 'border-color':
            if (!preg_match('/^(#[0-9a-fA-F]{3,8}|rgba?\([0-9.,\s%]+\)|hsla?\([0-9.,\s%\-]+\)|transparent|currentColor|var\(--[a-zA-Z0-9_-]+\))$/', $v)) {
                return null;
            }
            break;
        case 'background-image':
            // تدرّجات فقط — لا نسمح بـ url() ولا أي دوال أخرى حمايةً من الحقن.
            if ($v !== 'none' && !preg_match('/^(linear|radial)-gradient\(\s*[-#a-zA-Z0-9.,\s%()]+\s*\)$/', $v)) {
                return null;
            }
            break;
        case 'font-size':
        case 'border-radius':
            if (!preg_match('/^(-?\d+(\.\d+)?(px|rem|em|%|vh|vw|pt)|0)$/', $v)) return null;
            break;
        case 'opacity':
            if (!preg_match('/^(0|1|0?\.\d+)$/', $v)) return null;
            break;
        case 'text-align':
            if (!in_array($v, ['right', 'left', 'center', 'justify', 'start', 'end'], true)) return null;
            break;
        case 'font-weight':
            if (!preg_match('/^(normal|bold|[1-9]00)$/', $v)) return null;
            break;
        case 'padding':
        case 'line-height':
        case 'box-shadow':
        case 'font-family':
            if (!preg_match('/^[a-zA-Z0-9\x{0600}-\x{06FF}\s,.\'"()%+\-#]+$/u', $v)) return null;
            break;
        default:
            return null;
    }
    return $v;
}

/** التأكد أن الثيم موجود ونشط. */
function lab_valid_theme($pdo, $key) {
    if (!is_string($key) || !preg_match('/^[a-zA-Z0-9_-]{1,50}$/', $key)) return false;
    $stmt = $pdo->prepare("SELECT 1 FROM styles WHERE style_key = ? AND is_active = 1 LIMIT 1");
    $stmt->execute([$key]);
    return (bool)$stmt->fetchColumn();
}

try {
    switch ($action) {
        case 'overrides':
            $styleKey = $_GET['style_key'] ?? '';
            if (!lab_valid_theme($pdo, $styleKey)) {
                lab_json(['success' => false, 'message' => 'ثيم غير صالح'], 400);
            }
            $stmt = $pdo->prepare("SELECT element_key, props_light, props_dark FROM theme_element_styles WHERE style_key = ?");
            $stmt->execute([$styleKey]);
            $data = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $data[$row['element_key']] = [
                    'light' => json_decode($row['props_light'], true) ?: [],
                    'dark'  => json_decode($row['props_dark'], true) ?: [],
                ];
            }
            lab_json(['success' => true, 'data' => $data]);
            break;

        case 'element':
            // جلب القيم المحفوظة لعنصر بعينه عند اختياره في المفتش.
            $styleKey   = $_GET['style_key'] ?? '';
            $elementKey = $_GET['element_key'] ?? '';
            if (!lab_valid_theme($pdo, $styleKey) || !isset($elements[$elementKey])) {
                lab_json(['success' => false, 'message' => 'بيانات غير صالحة'], 400);
            }
            $stmt = $pdo->prepare("SELECT label, props_light, props_dark FROM theme_element_styles WHERE style_key = ? AND element_key = ? LIMIT 1");
            $stmt->execute([$styleKey, $elementKey]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            lab_json([
                'success' => true,
                'label'   => $row['label'] ?? $elements[$elementKey],
                'data'    => [
                    'light' => $row ? (json_decode($row['props_light'], true) ?: []) : [],
                    'dark'  => $row ? (json_decode($row['props_dark'], true) ?: []) : []
                ]
            ]);
            break;

        case 'save':
            $styleKey   = $input['style_key'] ?? '';
            $elementKey = $input['element_key'] ?? '';
            $props      = $input['props'] ?? [];
            if (!lab_valid_theme($pdo, $styleKey) || !isset($elements[$elementKey])) {
                lab_json(['success' => false, 'message' => 'بيانات غير صالحة'], 400);
            }
            if (!is_array($props)) {
                lab_json(['success' => false, 'message' => 'خصائص غير صالحة'], 400);
            }

            $clean = ['light' => [], 'dark' => []];
            foreach (['light', 'dark'] as $mode) {
                $modeProps = $props[$mode] ?? [];
                if (!is_array($modeProps)) continue;
                foreach ($modeProps as $prop => $value) {
                    if (!isset($propDefs[$prop])) continue;
                    $safe = lab_sanitize_css($prop, $value);
                    if ($safe !== null) $clean[$mode][$prop] = $safe;
                }
            }

            $stmt = $pdo->prepare("
                INSERT INTO theme_element_styles (style_key, element_key, label, props_light, props_dark)
                VALUES (:sk, :ek, :label, :light, :dark)
                ON DUPLICATE KEY UPDATE
                    label = VALUES(label), props_light = VALUES(props_light),
                    props_dark = VALUES(props_dark), updated_at = CURRENT_TIMESTAMP
            ");
            $stmt->execute([
                ':sk'    => $styleKey,
                ':ek'    => $elementKey,
                ':label' => $elements[$elementKey],
                ':light' => json_encode($clean['light'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':dark'  => json_encode($clean['dark'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
            lab_json(['success' => true, 'data' => $clean, 'message' => 'تم حفظ خصائص العنصر']);
            break;

        case 'reset':
            $styleKey   = $input['style_key'] ?? '';
            $elementKey = $input['element_key'] ?? '';
            if (!lab_valid_theme($pdo, $styleKey) || !isset($elements[$elementKey])) {
                lab_json(['success' => false, 'message' => 'بيانات غير صالحة'], 400);
            }
            $stmt = $pdo->prepare("DELETE FROM theme_element_styles WHERE style_key = ? AND element_key = ?");
            $stmt->execute([$styleKey, $elementKey]);
            lab_json(['success' => true, 'message' => 'تمت إعادة العنصر إلى إعدادات الثيم']);
            break;

        case 'upload_font':
            // رفع خط جديد واستخدامه كقيمة في font-family (مدير فقط + CSRF تلقائي).
            $family = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($input['family'] ?? ''));
            if ($family === '') $family = 'LabFont' . date('His');
            if (!isset($_FILES['font_file']) || $_FILES['font_file']['error'] !== UPLOAD_ERR_OK) {
                lab_json(['success' => false, 'message' => 'لم يتم اختيار ملف خط'], 400);
            }
            $file = $_FILES['font_file'];
            if ($file['size'] < 1 || $file['size'] > 3 * 1024 * 1024) {
                lab_json(['success' => false, 'message' => 'حجم الخط يجب أن يكون أقل من 3 ميغابايت'], 400);
            }
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            $allowed = ['woff2' => 'font/woff2', 'woff' => 'font/woff', 'ttf' => 'font/ttf', 'otf' => 'font/otf'];
            if (!isset($allowed[$ext])) {
                lab_json(['success' => false, 'message' => 'صيغة الخط غير مدعومة (woff2, woff, ttf, otf فقط)'], 400);
            }
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = strtolower((string)$finfo->file($file['tmp_name']));
            $okMimes = ['font/woff2', 'font/woff', 'application/font-woff', 'font/ttf',
                'application/x-font-ttf', 'font/otf', 'application/vnd.ms-opentype', 'application/octet-stream'];
            if (!in_array($mime, $okMimes, true)) {
                lab_json(['success' => false, 'message' => 'محتوى الملف لا يبدو خطاً صالحاً'], 400);
            }
            $dir = APP_ROOT . '/assets/fonts/' . $family;
            if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
                lab_json(['success' => false, 'message' => 'تعذّر إنشاء مجلد الخط'], 500);
            }
            $name = $family . '-' . date('YmdHis') . '-' . bin2hex(random_bytes(3)) . '.' . $ext;
            $target = $dir . '/' . $name;
            if (!move_uploaded_file($file['tmp_name'], $target)) {
                lab_json(['success' => false, 'message' => 'تعذّر حفظ الملف'], 500);
            }
            $rel = 'assets/fonts/' . rawurlencode($family) . '/' . rawurlencode($name);
            lab_json([
                'success' => true,
                'family'  => $family,
                'url'     => (defined('BASE_URL') ? BASE_URL : '') . '/' . $rel,
                'message' => 'تم رفع الخط وإضافته للقائمة'
            ]);
            break;

        default:
            lab_json(['success' => false, 'message' => 'إجراء غير معروف'], 400);
    }
} catch (Throwable $e) {
    error_log('theme_lab ajax: ' . $e->getMessage());
    lab_json(['success' => false, 'message' => 'حدث خطأ أثناء حفظ التخصيص'], 500);
}
