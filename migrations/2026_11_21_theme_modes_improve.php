<?php
// migrations/2026_11_21_theme_modes_improve.php
// تحسين ألوان النسقين (فاتح/داكن) لكل الثيمات عدا be_themes (BE CENTER).
// التشغيل: php migrations/2026_11_21_theme_modes_improve.php --execute

define('PUBLIC_LANDING_PAGE', true);
require_once __DIR__ . '/../config/config.php';

$execute = in_array('--execute', $argv, true);

function parseColor($c) {
    $c = trim((string)$c);
    if (preg_match('/^#([0-9a-f]{6})$/i', $c, $m)) {
        return [hexdec(substr($m[1],0,2)), hexdec(substr($m[1],2,2)), hexdec(substr($m[1],4,2))];
    }
    if (preg_match('/rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)/i', $c, $m)) {
        return [(int)$m[1], (int)$m[2], (int)$m[3]];
    }
    return null;
}
function hexOf($rgb) {
    return '#' . implode('', array_map(function($v){ return str_pad(dechex(max(0,min(255,(int)round($v)))),2,'0',STR_PAD_LEFT); }, $rgb));
}
function mixColor($base, $tint, $weightOfTint) {
    if (!$base) $base = [255,255,255];
    if (!$tint) $tint = [255,255,255];
    $out = [];
    for ($i=0;$i<3;$i++) $out[] = $base[$i]*(1-$weightOfTint) + $tint[$i]*$weightOfTint;
    return $out;
}
function rgba($rgb, $alpha) {
    return 'rgba(' . (int)round($rgb[0]) . ',' . (int)round($rgb[1]) . ',' . (int)round($rgb[2]) . ',' . $alpha . ')';
}
function gradient($c1, $c2, $c3) {
    return 'linear-gradient(160deg, ' . hexOf($c1) . ' 0%, ' . hexOf($c2) . ' 50%, ' . hexOf($c3) . ' 100%)';
}

$rows = $pdo->query("SELECT style_key, css_variables FROM styles WHERE is_active = 1 AND style_key <> 'be_themes' ORDER BY sort_order")->fetchAll(PDO::FETCH_ASSOC);
$report = [];

foreach ($rows as $row) {
    $key = $row['style_key'];
    $v = json_decode($row['css_variables'], true) ?: [];

    $primary = parseColor($v['--primary'] ?? '#3b82f6');
    $darkBase = parseColor($v['--dark'] ?? '#111827');
    $lightBase = parseColor($v['--light'] ?? '#f8fafc');
    $card = parseColor($v['--card-bg'] ?? '#ffffff');
    $text = parseColor($v['--text-color'] ?? '#111827');
    // معرفة إن كان الثيم داكناً أصلاً
    $isDarkNative = ($text && ($text[0]+$text[1]+$text[2]) / 3 > 180) || ($card && ($card[0]+$card[1]+$card[2])/3 < 110);

    $ink = [15, 23, 42];          // نص داكن محايد
    $paper = [248, 250, 252];     // نص فاتح محايد

    // ===== نسق داكن خاص بالثيم =====
    $dCanvas1 = mixColor($darkBase, $primary, 0.10);
    $dCanvas2 = mixColor($darkBase, [0,0,0], 0.22);
    $dCard    = mixColor($darkBase, $primary, 0.08);
    $dText    = mixColor($paper, $primary, 0.06);
    $dMuted   = mixColor($paper, $primary, 0.34);
    $dBorder  = mixColor($darkBase, $primary, 0.42);
    $dInput   = mixColor($darkBase, [0,0,0], 0.12);
    $dFilter  = mixColor($darkBase, $primary, 0.06);
    $dSide    = mixColor($darkBase, $primary, 0.14);

    $v['--body-bg-dark']       = gradient($dCanvas1, $dCanvas2, $dCanvas1);
    $v['--card-bg-dark']       = rgba($dCard, 0.90);
    $v['--text-color-dark']    = hexOf($dText);
    $v['--text-muted-dark']    = hexOf($dMuted);
    $v['--border-color-dark']  = rgba($dBorder, 0.30);
    $v['--input-bg-dark']      = rgba($dInput, 0.92);
    $v['--filter-bg-dark']     = rgba($dFilter, 0.86);
    $v['--sidebar-text-dark']  = hexOf(mixColor($paper, $primary, 0.12));
    $v['--heading-color-dark'] = hexOf(mixColor($paper, $primary, 0.10));
    $v['--table-stripe-dark']  = rgba($dPrimary = mixColor($darkBase, $primary, 0.30), 0.10);
    $v['--hover-bg-dark']      = rgba(mixColor($darkBase, $primary, 0.30), 0.18);
    $v['--badge-bg-dark']      = rgba(mixColor($darkBase, $primary, 0.45), 0.28);

    // ===== نسق فاتح خاص بالثيم =====
    $lCanvas1 = mixColor([255,255,255], $primary, 0.07);
    $lCanvas2 = [255,255,255];
    $lCanvas3 = mixColor([255,255,255], $primary, 0.04);
    $lText    = mixColor($ink, $primary, 0.10);
    $lMuted   = mixColor($ink, $primary, 0.42);
    $lBorder  = mixColor($ink, $primary, 0.35);

    $v['--body-bg-light']      = gradient($lCanvas1, $lCanvas2, $lCanvas3);
    $v['--card-bg-light']      = 'rgba(255,255,255,0.96)';
    $v['--text-color-light']   = hexOf($lText);
    $v['--text-muted-light']   = hexOf($lMuted);
    $v['--border-color-light'] = rgba($lBorder, 0.18);
    $v['--input-bg-light']     = '#ffffff';
    $v['--filter-bg-light']    = 'rgba(255,255,255,0.92)';
    $v['--sidebar-text-light'] = hexOf(mixColor($paper, $primary, 0.10));
    $v['--heading-color-light']= hexOf(mixColor($ink, $primary, 0.16));
    $v['--table-stripe-light'] = rgba($primary, 0.06);
    $v['--hover-bg-light']     = rgba($primary, 0.10);
    $v['--badge-bg-light']     = rgba($primary, 0.16);

    // للثيمات الداكنة أصلاً: نجعل مظهرها الافتراضي (root) فاتحاً متناسقاً مع نسقها الفاتح
    if ($isDarkNative) {
        $v['--card-bg']    = $v['--card-bg-light'];
        $v['--text-color'] = $v['--text-color-light'];
        $v['--text-muted'] = $v['--text-muted-light'];
        $v['--body-bg']    = $v['--body-bg-light'];
        $v['--border-color'] = $v['--border-color-light'];
        $v['--input-bg']   = $v['--input-bg-light'];
        $v['--filter-bg']  = $v['--filter-bg-light'];
    }

    $report[] = $key . ($isDarkNative ? ' (dark-native)' : ' (light-native)');

    if ($execute) {
        $pdo->prepare("UPDATE styles SET css_variables = ? WHERE style_key = ?")
            ->execute([json_encode($v, JSON_UNESCAPED_UNICODE), $key]);
    }
}

echo ($execute ? "APPLIED" : "DRY RUN") . ': ' . implode(', ', $report) . "\n";
