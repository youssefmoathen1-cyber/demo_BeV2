<?php
// includes/contrast_audit.php
// حساب تباين أزواج النص/الخلفية لثيم معين ووضع إضاءة — نفس منطق header.php.
// يُستخدم من pages/users/profile.php لعرض فحص المظهر مباشرةً.

function mmcColorParse($color) {
    $color = trim((string)$color);
    if (preg_match('/^#([0-9a-f]{6})$/i', $color, $m)) {
        return [hexdec(substr($m[1],0,2)), hexdec(substr($m[1],2,2)), hexdec(substr($m[1],4,2)), 1];
    }
    if (preg_match('/rgba?\(\s*([\d.]+)\s*,\s*([\d.]+)\s*,\s*([\d.]+)(?:\s*,\s*([\d.]+))?/i', $color, $m)) {
        return [(float)$m[1], (float)$m[2], (float)$m[3], isset($m[4]) ? (float)$m[4] : 1];
    }
    return [0, 0, 0, 1];
}

function mmcColorLum($rgb) {
    if (is_string($rgb)) $rgb = mmcColorParse($rgb);
    $f = function($v) { $v /= 255; return $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4); };
    return 0.2126 * $f($rgb[0]) + 0.7152 * $f($rgb[1]) + 0.0722 * $f($rgb[2]);
}

function mmcColorMixHex($a, $b, $wa) {
    $ca = mmcColorParse($a); $cb = mmcColorParse($b);
    $out = '';
    for ($i = 0; $i < 3; $i++) {
        $out .= str_pad(dechex((int)round($ca[$i] * $wa + $cb[$i] * (1 - $wa))), 2, '0', STR_PAD_LEFT);
    }
    return '#' . $out;
}

function mmcColorOver($top, $base) {
    $a = $top[3];
    return [
        $top[0]*$a + $base[0]*(1-$a),
        $top[1]*$a + $base[1]*(1-$a),
        $top[2]*$a + $base[2]*(1-$a),
        1,
    ];
}

function mmcContrast($a, $b) {
    $la = mmcColorLum($a); $lb = mmcColorLum($b);
    return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
}

/**
 * بناء متغيرات الثيم النهائية لوضع إضاءة معين (مطابق لمنطق header.php).
 */
function mmcBuildContrastTheme($vars, $mode) {
    if (!is_array($vars)) $vars = [];
    $out = $vars;

    // تفضيلات الوضع (كما في header.php)
    $modeMap = [
        '--body-bg' => '--body-bg-'.$mode, '--card-bg' => '--card-bg-'.$mode,
        '--text-color' => '--text-color-'.$mode, '--text-muted' => '--text-muted-'.$mode,
        '--border-color' => '--border-color-'.$mode, '--input-bg' => '--input-bg-'.$mode,
        '--filter-bg' => '--filter-bg-'.$mode, '--sidebar-text' => '--sidebar-text-'.$mode,
    ];
    $fallback = $mode === 'light'
        ? ['--body-bg'=>'linear-gradient(160deg,#f8fafc,#ffffff)','--card-bg'=>'rgba(255,255,255,0.95)','--text-color'=>'#1e293b','--text-muted'=>'#64748b','--border-color'=>'rgba(0,0,0,0.1)','--input-bg'=>'#ffffff','--filter-bg'=>'rgba(255,255,255,0.9)','--sidebar-text'=>'#e2e8f0']
        : ['--body-bg'=>'linear-gradient(160deg,#3E2A1A,#4A331C)','--card-bg'=>'rgba(74,51,28,0.85)','--text-color'=>'#F5EAD7','--text-muted'=>'#D4AF37','--border-color'=>'rgba(212,175,55,0.15)','--input-bg'=>'#4A331C','--filter-bg'=>'rgba(74,51,28,0.85)','--sidebar-text'=>'#F5EAD7'];
    foreach ($modeMap as $target => $source) {
        // أولوية: القيم المحفوظة من «تخصيص ألوان الثيم» (__dark/__light)،
        // ثم قيم الثيم القديمة (-dark/-light)، ثم القيم التراثية.
        $out[$target] = $vars[$target . '__' . $mode]
            ?? ($vars[$source] ?? $fallback[$target]);
    }
    // بقية المتغيرات المحفوظة بنفس اللاحقة
    foreach ($vars as $k => $v) {
        $suffix = '__' . $mode;
        if (is_string($v) && substr($k, -strlen($suffix)) === $suffix) {
            $base = substr($k, 0, -strlen($suffix));
            if (strlen($base) > 2 && substr($base, 0, 2) === '--') $out[$base] = $v;
        }
    }

    // اشتقاق RGB + ألوان النص المضبوطة بالتباين
    foreach (['primary','secondary','success','danger','warning','info'] as $k) {
        $hex = $vars['--'.$k] ?? '#000000';
        $rgb = mmcColorParse($hex);
        $out['--'.$k.'-rgb'] = implode(',', [(int)$rgb[0], (int)$rgb[1], (int)$rgb[2]]);
        $L = mmcColorLum($hex);
        $out['--btn-solid-fg-'.$k] = ($L > 0.18) ? '#000000' : '#ffffff';
    }

    $primary = $vars['--primary'] ?? '#000000';
    $light = mmcColorLum($primary) > 0.18;
    $grad = $vars['--primary-gradient'] ?? '';
    if (!$grad) $grad = 'linear-gradient(135deg,' . $primary . ',' . $primary . ')';
    $out['--primary-gradient'] = $grad;
    $out['--btn-primary-bg'] = $light ? $primary : 'var(--primary-gradient,var(--primary))';
    $out['--header-bg-safe'] = $light ? mmcColorMixHex($primary, '#0b1220', 0.62) : $grad;

    // ألوان النصوص على البطاقات (كما في mmcOutlinePalette في header.php)
    $cardL = mmcColorLum($out['--card-bg']);
    $palette = $cardL > 0.35
        ? ['#0b6f66','#137333','#b3261e','#8a5a00','#0b5f8a','#334155']
        : ['#a5f3fc','#bbf7d0','#fee2e2','#fef08a','#cffafe','#f1f5f9'];
    foreach (['primary','success','danger','warning','info','secondary'] as $i => $k) {
        $out['--btn-outline-fg-'.$k] = $palette[$i];
    }
    return $out;
}

/**
 * إرجاع قائمة أزواج النص/الخلفية المحسوبة لثيم ووضع معينين.
 */
function mmcContrastChecks($vars, $mode) {
    $t = mmcBuildContrastTheme($vars, $mode);
    $white = [255, 255, 255, 1];
    $card = mmcColorParse($t['--card-bg']);
    $canvas = mmcColorOver($card, $white);

    $tint = function($key, $alpha) use ($t, $canvas) {
        $rgb = mmcColorParse($t['--'.$key.'-rgb'] ?? '0,0,0');
        return mmcColorOver([$rgb[0], $rgb[1], $rgb[2], $alpha], $canvas);
    };

    $pairs = [
        'زر بحث'            => [$t['--btn-solid-fg-primary'], mmcColorParse($t['--primary'])],
        'زر إعادة'          => [$t['--text-color'], mmcColorParse($t['--filter-bg'])],
        'زر حدودي'          => [$t['--btn-outline-fg-primary'], $canvas],
        'زر حفظ مخصص'       => [$t['--btn-solid-fg-primary'], mmcColorParse($t['--btn-primary-bg'])],
        'شارة نشط'          => [$t['--btn-outline-fg-success'], $tint('success', 0.12)],
        'شارة غير نشط'      => [$t['--btn-outline-fg-danger'], $tint('danger', 0.12)],
        'شارة قيد التنفيذ'  => [$t['--btn-outline-fg-warning'], $tint('warning', 0.12)],
        'شارة معلومات'      => [$t['--btn-outline-fg-info'], $tint('info', 0.12)],
        'شارة معطل'         => [$t['--btn-outline-fg-secondary'], $tint('secondary', 0.12)],
        'نص عادي'           => [$t['--text-color'], $canvas],
        'نص خافت'           => [$t['--btn-outline-fg-secondary'], $canvas],
        'نص نجاح'           => [$t['--btn-outline-fg-success'], $canvas],
        'نص خطر'            => [$t['--btn-outline-fg-danger'], $canvas],
        'رأس جدول'          => [$t['--text-color'], $canvas],
        'حقل إدخال'         => [$t['--text-color'], mmcColorParse($t['--input-bg'])],
        'رأس الصفحة'        => ['#ffffff', mmcColorParse($t['--header-bg-safe'])],
    ];

    $rows = [];
    foreach ($pairs as $name => $pair) {
        $ratio = mmcContrast(mmcColorParse($pair[0]), $pair[1]);
        $rows[] = ['name' => $name, 'ratio' => round($ratio, 2), 'ok' => $ratio >= 4.5];
    }
    return ['vars' => $t, 'rows' => $rows];
}
