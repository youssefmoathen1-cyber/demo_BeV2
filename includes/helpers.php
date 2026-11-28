<?php
/**
 * جلب أسعار الصرف من sp-today.com (SSE snapshot).
 * القيم بالليرة السورية "الجديدة" مقابل 1 وحدة من العملة (مثلاً 153 ل.س = 1 USD).
 */
if (!function_exists('sptoday_fetch_rates')) {
    function sptoday_fetch_rates(): array
    {
        $url = 'https://sse.sp-today.com/snapshot';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_USERAGENT => 'MMC-ClinicFlow/1.0 (+exchange-rates)',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ]);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        // محاولة احتياطية مع تعطيل التحقق من الشهادة على السيرفرات التي تفتقد CA bundle
        if (($code !== 200 || !$raw) && $err) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false,
            ]);
            $raw = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
        }

        if ($code !== 200 || !$raw) {
            throw new RuntimeException('تعذّر الاتصال بمصدر الأسعار (' . $err . ')');
        }
        $json = json_decode($raw, true);
        if (empty($json['ok']) || empty($json['data']['currencies'])) {
            throw new RuntimeException('استجابة غير صالحة من مصدر الأسعار');
        }

        $out = [];
        foreach ($json['data']['currencies'] as $key => $v) {
            if (!preg_match('/^([A-Z]{3}):damascus$/', $key, $m)) continue;
            $code3 = $m[1];
            // نحتاج USD كأساس للحساب، والهدف النهائي هو TRY فقط (SYP تُضاف لاحقاً)
            if (!in_array($code3, ['USD', 'TRY'], true)) continue;
            $buy = isset($v['buy']) ? (float)$v['buy'] : 0;
            $sell = isset($v['sell']) ? (float)$v['sell'] : 0;
            if ($buy <= 0 || $sell <= 0) continue;
            // متوسط الشراء/البيع بالليرة الجديدة لكل 1 وحدة من العملة
            $out[$code3] = round(($buy + $sell) / 2 / 100, 4);
        }
        if (empty($out)) {
            throw new RuntimeException('لم يتم العثور على أسعار صالحة');
        }
        return $out;
    }
}

if (!function_exists('sptoday_read_cache')) {
    function sptoday_read_cache(): array
    {
        $path = sys_get_temp_dir() . '/mmc_sptoday_rates.json';
        if (!is_file($path)) return [];
        $raw = @file_get_contents($path);
        if (!$raw) return [];
        $data = json_decode($raw, true);
        if (!is_array($data)) return [];
        return $data;
    }
}

if (!function_exists('sptoday_write_cache')) {
    function sptoday_write_cache(array $rates): void
    {
        $path = sys_get_temp_dir() . '/mmc_sptoday_rates.json';
        @file_put_contents($path, json_encode([
            'fetched_at' => date('Y-m-d H:i:s'),
            'rates' => $rates,
        ], JSON_UNESCAPED_UNICODE), LOCK_EX);
    }
}

if (!function_exists('sptoday_is_due')) {
    function sptoday_is_due(int $minutes = 30): bool
    {
        $cache = sptoday_read_cache();
        if (empty($cache['fetched_at'])) return true;
        return (time() - strtotime($cache['fetched_at'])) >= ($minutes * 60);
    }
}

if (!function_exists('sptoday_store_rates')) {
    /**
     * حفظ أسعار sp-today في exchange_rates كصفوف نشطةbuilder جديدة (SYP→عملة)،
     * وتعطيل الصفوف القديمة لنفس الزوج لضمان أن آخر سعر هو الساري.
     * يعيد [عدد التحديثات, رسالة]
     */
    function sptoday_store_rates($pdo, array $rates): array
    {
        $updated = 0;
        $skipped = [];
        $today = date('Y-m-d');
        // الليرة السورية هي عملة التسعير في المصدر: 1 SYP = 1 SYP
        $rates['SYP'] = 1.0;
        // لا تُحدَّث إلا العملتان المطلوبتان: الليرة السورية والليرة التركية
        try {
            $pdo->prepare("UPDATE exchange_rates SET is_active = 0 WHERE base_currency = 'USD' AND target_currency NOT IN ('SYP','TRY') AND is_active = 1 AND deleted_at IS NULL")->execute();
        } catch (Throwable $e) {
            error_log('sptoday deactivate others: ' . $e->getMessage());
        }
        $userId = (int)($_SESSION['user_id'] ?? 0);

        foreach ($rates as $target => $rate) {
            if (!in_array($target, ['SYP', 'TRY'], true)) continue;
            if ($target !== 'SYP' && $rate <= 0) continue;
            // المعتمد في النظام: exchange_rate = عدد وحدات العملة مقابل 1 USD
            // (مثلاً 51 ليرة تركية = 1 USD، 153 ليرة سورية جديدة = 1 USD).
            // الموقع يعطي: 1 وحدة عملة = Y ليرة سورية جديدة.
            // إذن: وحدات العملة مقابل 1 USD = (ليرة/USD) ÷ (ليرة/العملة).
            $usdRate = isset($rates['USD']) ? (float)$rates['USD'] : 0; // ل.س جديدة مقابل 1 USD
            $targetSyp = ($target === 'SYP') ? 1.0 : (float)$rate;      // ل.س جديدة مقابل 1 وحدة عملة
            $converted = ($usdRate > 0 && $targetSyp > 0) ? ($usdRate / $targetSyp) : 0;

            // نخزّن دائماً باتجاه USD → العملة كما هو معتمد في النظام
            $value = round($converted, 4);
            if ($value <= 0) continue;

            $pdo->prepare("UPDATE exchange_rates SET is_active = 0 WHERE base_currency = 'USD' AND target_currency = ? AND is_active = 1 AND deleted_at IS NULL")
                ->execute([$target]);

            $stmt = $pdo->prepare("INSERT INTO exchange_rates (base_currency, target_currency, exchange_rate, effective_date, is_active, created_by, created_at) VALUES ('USD', ?, ?, ?, 1, ?, NOW())");
            $stmt->execute([$target, $value, $today, $userId ?: null]);
            $updated++;
        }

        if (function_exists('logAudit')) {
            logAudit($pdo, 'SYNC', 'exchange_rates', 0, null, [
                'source' => 'sp-today.com',
                'updated_count' => $updated,
                'skipped' => $skipped,
            ]);
        }
        return [$updated, $skipped];
    }
}

if (!function_exists('sptoday_delete_stale_rates')) {
    /**
     * حذف أسعار الصرف التي مضى على تحديثها أكثر من عدد الساعات المحدد.
     * تُستدعى بعد كل مزامنة ناجحة لتبقى قاعدة البيانات نظيفة.
     */
    function sptoday_delete_stale_rates($pdo, int $hours = 72): int
    {
        $hours = max(1, $hours);
        try {
            $stmt = $pdo->prepare("DELETE FROM exchange_rates WHERE created_at < DATE_SUB(NOW(), INTERVAL ? HOUR)");
            $stmt->execute([$hours]);
            $deleted = $stmt->rowCount();
            if ($deleted > 0 && function_exists('logAudit')) {
                logAudit($pdo, 'DELETE', 'exchange_rates', 0, null, [
                    'reason' => "أسعار أقدم من {$hours} ساعة",
                    'deleted_rows' => $deleted,
                ]);
            }
            return $deleted;
        } catch (Throwable $e) {
            error_log('sptoday_delete_stale_rates: ' . $e->getMessage());
            return 0;
        }
    }
}

// ClinicFlow System - helpers.php

/**
 * helpers.php - دوال مساعدة للنظام
 * @package ClinicFlow System
 * @version 2.0
 */

// منع الوصول المباشر
if (!defined('BASE_PATH')) {
    define('BASE_PATH', dirname(__DIR__));
}

// ==================== دوال التنظيف والتحقق ====================

/**
 * تنظيف المدخلات
 * @param mixed $data المدخلات
 * @return mixed البيانات المنظفة
 */
function cleanInput($data) {
    if (is_array($data)) {
        return array_map('cleanInput', $data);
    }
    $data = trim($data);
    $data = stripslashes($data);
    $data = htmlspecialchars($data, ENT_QUOTES, 'UTF-8');
    return $data;
}

/**
 * التحقق من صحة البريد الإلكتروني
 * @param string $email البريد الإلكتروني
 * @return bool
 */
function validateEmail($email) {
    return filter_var($email, FILTER_VALIDATE_EMAIL);
}

/**
 * التحقق من صحة رقم الهاتف
 * @param string $phone رقم الهاتف
 * @return bool
 */
function validatePhone($phone) {
    return preg_match('/^[0-9+\-\s()]{8,20}$/', $phone);
}

/**
 * التحقق من صحة التاريخ
 * @param string $date التاريخ
 * @param string $format صيغة التاريخ
 * @return bool
 */
function validateDate($date, $format = 'Y-m-d') {
    $d = DateTime::createFromFormat($format, $date);
    return $d && $d->format($format) === $date;
}

// ==================== دوال التنسيق ====================

/**
 * صيغة التاريخ من الإعدادات العامة (افتراضي Y-m-d)
 */
function getDateFormat() {
    static $format = null;
    if ($format !== null) return $format;
    $value = getSystemSetting('date_format', null, 'Y-m-d');
    $format = (is_string($value) && $value !== '') ? $value : 'Y-m-d';
    return $format;
}

/**
 * صيغة الوقت من الإعدادات العامة (افتراضي H:i)
 */
function getTimeFormat() {
    static $format = null;
    if ($format !== null) return $format;
    $value = getSystemSetting('time_format', null, 'H:i');
    $format = (is_string($value) && $value !== '') ? $value : 'H:i';
    return $format;
}

/**
 * تنسيق التاريخ
 * @param string|null $date التاريخ
 * @param string|null $format صيغة الإخراج (افتراضي: من الإعدادات)
 * @return string
 */
function formatDate($date, $format = null) {
    if ($format === null) $format = getDateFormat();
    if (!$date || $date == '0000-00-00' || $date == '0000-00-00 00:00:00') {
        return '---';
    }
    try {
        $timestamp = strtotime($date);
        if ($timestamp === false || $timestamp <= 0) {
            return '---';
        }
        return date($format, $timestamp);
    } catch (Exception $e) {
        return '---';
    }
}

/**
 * تنسيق التاريخ والوقت
 * @param string|null $datetime التاريخ والوقت
 * @param string $format صيغة الإخراج
 * @return string
 */
function formatDateTime($datetime, $format = null) {
    if ($format === null) $format = getDateFormat() . ' ' . getTimeFormat();
    if (!$datetime) {
        return '---';
    }
    try {
        $timestamp = strtotime($datetime);
        if ($timestamp === false || $timestamp <= 0) {
            return '---';
        }
        return date($format, $timestamp);
    } catch (Exception $e) {
        return '---';
    }
}


/**
 * تنسيق الوقت
 * @param string|null $time الوقت
 * @param string $format صيغة الإخراج
 * @return string
 */
function formatTime($time, $format = null) {
    if ($format === null) $format = getTimeFormat();
    if (!$time) {
        return '---';
    }
    try {
        // يقبل نصاً زمنياً أو طابعاً زمنياً رقمياً
        $timestamp = is_numeric($time) ? (int)$time : strtotime($time);
        if ($timestamp === false) {
            return '---';
        }
        return date($format, $timestamp);
    } catch (Exception $e) {
        return '---';
    }
}

/**
 * تنسيق العملة
 * @param float|int|null $amount المبلغ
 * @param string $currency العملة
 * @return string
 */
function getDecimalPlaces() {
    static $places = null;
    if ($places !== null) return $places;
    if (isset($GLOBALS['pdo'])) {
        try {
            $stmt = $GLOBALS['pdo']->query("SELECT setting_value FROM currency_settings WHERE setting_key = 'decimal_places' LIMIT 1");
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) { $places = (int)$row['setting_value']; return $places; }
        } catch (PDOException $e) {}
    }
    $places = 2;
    return $places;
}

function formatCurrency($amount, $currency = null) {
    if ($amount === null || $amount === '') {
        $amount = 0;
    }
    $amount = floatval($amount);
    // العملة الافتراضية من إعدادات النظام (المجموعة financial) — USD احتياطياً
    if ($currency === null || $currency === '') {
        $currency = function_exists('getSystemSetting')
            ? (getSystemSetting('default_currency', 'financial', 'USD') ?: 'USD')
            : 'USD';
    }
    $symbols = [
        'USD' => '$',
        'EUR' => '€',
        'GBP' => '£',
        'SAR' => '﷼',
        'EGP' => 'E£',
        'LYD' => 'ل.د',
        'TND' => 'د.ت',
        'DZD' => 'د.ج',
        'MAD' => 'د.م.',
        'AED' => 'د.إ',
        'QAR' => 'ر.ق',
        'KWD' => 'د.ك',
        'BHD' => 'د.ب',
        'OMR' => 'ر.ع.',
        'JOD' => 'د.ا',
        'SYP' => 'ل.س',
        'TRY' => '₺'
    ];
    $symbol = $symbols[$currency] ?? $currency;
    $decimals = getDecimalPlaces();
    return number_format($amount, $decimals) . ' ' . $symbol;
}

function formatCurrencyAr($amount) {
    $decimals = getDecimalPlaces();
    return number_format($amount, $decimals) . ' د.ل';
}

/**
 * تنسيق الاسم الكامل
 * @param string $firstName الاسم الأول
 * @param string $lastName اسم العائلة
 * @param string|null $title اللقب
 * @return string
 */
function formatFullName($firstName, $lastName, $title = null) {
    $name = trim($firstName . ' ' . $lastName);
    if ($title) {
        return $title . ' ' . $name;
    }
    return $name;
}

/**
 * اختصار النص
 * @param string $text النص الأصلي
 * @param int $length الطول المطلوب
 * @param string $suffix اللاحقة
 * @return string
 */
function truncateText($text, $length = 100, $suffix = '...') {
    if (mb_strlen($text) <= $length) {
        return $text;
    }
    return mb_substr($text, 0, $length, 'UTF-8') . $suffix;
}

/**
 * تحويل النص إلى slug للروابط
 * @param string $text النص
 * @return string
 */
function createSlug($text) {
    $text = preg_replace('~[^\pL\d]+~u', '-', $text);
    $text = iconv('utf-8', 'us-ascii//TRANSLIT', $text);
    $text = preg_replace('~[^-\w]+~', '', $text);
    $text = trim($text, '-');
    $text = preg_replace('~-+~', '-', $text);
    $text = strtolower($text);
    
    if (empty($text)) {
        return 'n-a';
    }
    
    return $text;
}

/**
 * تحويل التاريخ إلى صيغة عربية
 * @param string $date التاريخ
 * @return string
 */
function formatDateAr($date) {
    if (empty($date)) return '-';
    $timestamp = strtotime($date);
    $months = [
        'January' => 'يناير',
        'February' => 'فبراير',
        'March' => 'مارس',
        'April' => 'أبريل',
        'May' => 'مايو',
        'June' => 'يونيو',
        'July' => 'يوليو',
        'August' => 'أغسطس',
        'September' => 'سبتمبر',
        'October' => 'أكتوبر',
        'November' => 'نوفمبر',
        'December' => 'ديسمبر'
    ];
    $monthEn = date('F', $timestamp);
    $monthAr = $months[$monthEn] ?? $monthEn;
    return date('d', $timestamp) . ' ' . $monthAr . ' ' . date('Y', $timestamp);
}

// ==================== دوال العرض ====================

/**
 * عرض حالة الخدمة كـ Badge
 * @param string $status الحالة
 * @param string $type نوع الحالة (visit, appointment, invoice, general)
 * @return string
 */
function renderStatusBadge($status, $type = 'general') {
    $generalBadges = [
        'ACTIVE' => ['class' => 'bg-success', 'text' => 'نشط'],
        'INACTIVE' => ['class' => 'bg-secondary', 'text' => 'غير نشط'],
        'PENDING' => ['class' => 'bg-warning', 'text' => 'قيد الانتظار'],
        'APPROVED' => ['class' => 'bg-success', 'text' => 'موافق عليه'],
        'REJECTED' => ['class' => 'bg-danger', 'text' => 'مرفوض'],
        'BLOCKED' => ['class' => 'bg-danger', 'text' => 'محظور'],
        'SUSPENDED' => ['class' => 'bg-warning', 'text' => 'معلق'],
        'DRAFT' => ['class' => 'bg-secondary', 'text' => 'مسودة'],
    ];
    
    $visitBadges = [
        'CHECKED_IN' => ['class' => 'bg-info', 'text' => 'مسجلة الدخول'],
        'IN_PROGRESS' => ['class' => 'bg-warning', 'text' => 'قيد التنفيذ'],
        'COMPLETED' => ['class' => 'bg-success', 'text' => 'مكتملة'],
        'CANCELLED' => ['class' => 'bg-danger', 'text' => 'ملغاة'],
    ];
    
    $appointmentBadges = [
        'SCHEDULED' => ['class' => 'bg-primary', 'text' => 'مجدول'],
        'CONFIRMED' => ['class' => 'bg-info', 'text' => 'مؤكد'],
        'NO_SHOW' => ['class' => 'bg-danger', 'text' => 'لم يحضر'],
    ];
    
    $invoiceBadges = [
        'PAID' => ['class' => 'bg-success', 'text' => 'مدفوعة'],
        'PARTIAL' => ['class' => 'bg-warning', 'text' => 'مدفوعة جزئياً'],
        'ISSUED' => ['class' => 'bg-primary', 'text' => 'صادرة'],
        'OVERDUE' => ['class' => 'bg-danger', 'text' => 'متأخرة'],
        'DRAFT' => ['class' => 'bg-secondary', 'text' => 'مسودة'],
    ];
    
    $paymentBadges = [
        'INCOMING' => ['class' => 'bg-success', 'text' => 'وارد'],
        'OUTGOING' => ['class' => 'bg-warning', 'text' => 'صادر'],
        'REFUNDED' => ['class' => 'bg-info', 'text' => 'مسترد'],
        'FAILED' => ['class' => 'bg-danger', 'text' => 'فشل'],
    ];
    
    $employeeBadges = [
        'ACTIVE' => ['class' => 'bg-success', 'text' => 'نشط'],
        'INACTIVE' => ['class' => 'bg-secondary', 'text' => 'غير نشط'],
        'SUSPENDED' => ['class' => 'bg-warning', 'text' => 'موقوف'],
    ];
    
    $medicalBadges = [
        'NEW' => ['class' => 'bg-primary', 'text' => 'جديد'],
        'FOLLOW_UP' => ['class' => 'bg-info', 'text' => 'متابعة'],
        'CHRONIC' => ['class' => 'bg-warning', 'text' => 'مزمن'],
        'EMERGENCY' => ['class' => 'bg-danger', 'text' => 'طارئ'],
        'CONSULTATION' => ['class' => 'bg-secondary', 'text' => 'استشارة'],
        'INITIAL' => ['class' => 'bg-primary', 'text' => 'أولي'],
        'PROCEDURE' => ['class' => 'bg-info', 'text' => 'إجراء'],
    ];
    
    $labBadges = [
        'REQUESTED' => ['class' => 'bg-warning', 'text' => 'مطلوب'],
        'SENT_TO_LAB' => ['class' => 'bg-info', 'text' => 'مرسل للمختبر'],
        'READY' => ['class' => 'bg-success', 'text' => 'جاهز'],
        'DELIVERED' => ['class' => 'bg-primary', 'text' => 'تم التسليم'],
        'RETURNED' => ['class' => 'bg-warning', 'text' => 'مُعاد'],
        'APPROVED' => ['class' => 'bg-success', 'text' => 'معتمد'],
        'REJECTED' => ['class' => 'bg-danger', 'text' => 'مرفوض'],
    ];
    
    $badge = null;
    
    switch ($type) {
        case 'visit':
            $badge = $visitBadges[$status] ?? null;
            break;
        case 'appointment':
            $badge = $appointmentBadges[$status] ?? null;
            break;
        case 'invoice':
            $badge = $invoiceBadges[$status] ?? null;
            break;
        case 'payment':
            $badge = $paymentBadges[$status] ?? null;
            break;
        case 'employee':
            $badge = $employeeBadges[$status] ?? null;
            break;
        case 'medical':
            $badge = $medicalBadges[$status] ?? null;
            break;
        case 'lab':
            $badge = $labBadges[$status] ?? null;
            break;
        default:
            $badge = $generalBadges[$status] ?? null;
    }
    
    if (!$badge) {
        $badge = [
            'class' => 'bg-secondary', 
            'text' => ucwords(str_replace('_', ' ', strtolower($status)))
        ];
    }
    
    return "<span class='badge {$badge['class']} px-3 py-2'>{$badge['text']}</span>";
}

/**
 * عرض رسالة للمستخدم
 * @param string $type نوع الرسالة (success, error, warning, info)
 * @param string $message نص الرسالة
 * @param string|null $redirect رابط إعادة التوجيه
 */
function showMessage($type, $message, $redirect = null) {
    $_SESSION['flash_message'] = [
        'type' => $type,
        'text' => $message
    ];
    
    if ($redirect) {
        $allowed_hosts = $_SERVER['HTTP_HOST'] ?? '';
        $parsed = parse_url($redirect);
        if (isset($parsed['host']) && $parsed['host'] !== $allowed_hosts) {
            $redirect = 'index.php';
        }
        header("Location: $redirect");
        exit;
    }
}

/**
 * عرض رسائل الفلاش
 */
function displayFlashMessage() {
    if (isset($_SESSION['flash_message'])) {
        $msg = $_SESSION['flash_message'];
        $iconMap = [
            'success' => 'fa-check-circle',
            'error' => 'fa-exclamation-circle',
            'warning' => 'fa-exclamation-triangle',
            'info' => 'fa-info-circle'
        ];
        $alertClass = $msg['type'] === 'success' ? 'alert-success' : 
                     ($msg['type'] === 'error' ? 'alert-danger' : 
                     ($msg['type'] === 'warning' ? 'alert-warning' : 'alert-info'));
        $icon = $iconMap[$msg['type']] ?? 'fa-info-circle';
        
        echo "<div class='alert {$alertClass} alert-dismissible fade show' role='alert'>
                <i class='fas {$icon} me-2'></i>
                {$msg['text']}
                <button type='button' class='btn-close' data-bs-dismiss='alert'></button>
              </div>";
        unset($_SESSION['flash_message']);
    }
    // handle legacy session keys
    $legacyMap = ['success' => 'success', 'error' => 'error', 'warning' => 'warning', 'info' => 'info'];
    foreach ($legacyMap as $key => $type) {
        if (isset($_SESSION[$key])) {
            $iconMap = [
                'success' => 'fa-check-circle',
                'error' => 'fa-exclamation-circle',
                'warning' => 'fa-exclamation-triangle',
                'info' => 'fa-info-circle'
            ];
            $alertClass = $type === 'success' ? 'alert-success' : 
                         ($type === 'error' ? 'alert-danger' : 
                         ($type === 'warning' ? 'alert-warning' : 'alert-info'));
            echo "<div class='alert {$alertClass} alert-dismissible fade show' role='alert'>
                    <i class='fas {$iconMap[$type]} me-2'></i>
                    {$_SESSION[$key]}
                    <button type='button' class='btn-close' data-bs-dismiss='alert'></button>
                  </div>";
            unset($_SESSION[$key]);
        }
    }
}

/**
 * عرض زر مع صلاحية
 * @param string $module الوحدة
 * @param string $permission الصلاحية
 * @param string $url الرابط
 * @param string $text النص
 * @param string $class الكلاس
 * @param string|null $icon الأيقونة
 */
function renderButtonIfAllowed($module, $permission, $url, $text, $class = 'btn-primary', $icon = null) {
    if (hasPermission($module, $permission)) {
        $iconHtml = $icon ? "<i class='fas fa-{$icon} me-2'></i>" : '';
        echo "<a href='{$url}' class='btn {$class}'>{$iconHtml}{$text}</a>";
    }
}

/**
 * التحقق مما إذا كان المستخدم Admin أو Accountant
 * هؤلاء المستخدمون يرون كل البيانات المالية، أما باقي المستخدمين فيرون فقط ما يخصهم
 */
function isAdminOrAccountant() {
    if (!isset($_SESSION['user_id'])) return false;
    if ($_SESSION['user_id'] == 1) return true;
    $role_key = $_SESSION['role_key'] ?? '';
    if (in_array(strtoupper($role_key), ['SUPER_ADMIN', 'ADMIN', 'ACCOUNTANT'])) return true;
    return false;
}

/**
 * التحقق مما إذا كان المستخدم Admin (مدير نظام/مدير)
 * يستخدم للسماح بعمليات حساسة مثل تعديل الفواتير المسددة بالكامل
 */
function isAdminUser() {
    if (!isset($_SESSION['user_id'])) return false;
    if ($_SESSION['user_id'] == 1) return true;
    $role_key = strtoupper($_SESSION['role_key'] ?? '');
    return in_array($role_key, ['SUPER_ADMIN', 'ADMIN'], true);
}

/**
 * صلاحية تطبيق رصيد «تحت الحساب» على الفاتورة.
 * المحاسب ومديرو النظام فقط؛ لا استقطاع تلقائي من أي مستخدم آخر.
 */
function canApplyPatientCredit() {
    global $pdo;
    if (empty($_SESSION['user_id'])) return false;

    $group = mmcRoleKeyGroup($_SESSION['role_key'] ?? '');
    if (!in_array($group, ['ACCOUNTANT', 'ADMIN'], true) && $pdo) {
        try {
            $stmt = $pdo->prepare("SELECT r.role_key FROM users u JOIN roles r ON r.id = u.role_id
                WHERE u.id = ? AND u.deleted_at IS NULL LIMIT 1");
            $stmt->execute([$_SESSION['user_id']]);
            $group = mmcRoleKeyGroup($stmt->fetchColumn());
        } catch (Throwable $e) {
            return false;
        }
    }
    return in_array($group, ['ACCOUNTANT', 'ADMIN'], true) && hasPermission('invoices', 'allow_edit');
}

// ==================== دوال الصلاحيات ====================

/**
 * التحقق من صلاحية المستخدم بناءً على دوره أو صلاحياته الفردية
 * @param string $module_key مفتاح الوحدة (مثل 'appointments', 'employees')
 * @param string $permission نوع الصلاحية (مثل 'allow_view', 'allow_add')
 * @return bool
 */
function hasPermission($module_key, $permission) {
    if (!isset($_SESSION['user_id'])) {
        return false;
    }

    if ($_SESSION['user_id'] == 1) {
        return true;
    }

    // مديري النظام والمحاسبين لديهم صلاحية تلقائية
    $role_key = $_SESSION['role_key'] ?? '';
    if (in_array(strtoupper($role_key), ['SUPER_ADMIN', 'ADMIN', 'ACCOUNTANT'])) {
        return true;
    }

    // استخدام الكاش في الجلسة أولاً للموافقة فقط (لا نثق بالرفض)
    $user_permissions = $_SESSION['user_permissions'] ?? [];
    if (!empty($user_permissions)) {
        foreach ($user_permissions as $perm) {
            if (isset($perm['module_key']) && $perm['module_key'] === $module_key) {
                if (isset($perm[$permission]) && $perm[$permission] == 1) {
                    return true;
                }
                break;
            }
        }
    }

    global $pdo;
    
    try {
        $stmtModule = $pdo->prepare("SELECT id FROM modules WHERE module_key = ? AND is_active = 1");
        $stmtModule->execute([$module_key]);
        $module = $stmtModule->fetch(PDO::FETCH_ASSOC);
        
        if (!$module) {
            return false;
        }
        $module_id = $module['id'];

        $roleId = (int)($_SESSION['role_id'] ?? 0);
        $stmtUser = $pdo->prepare("
            SELECT COALESCE(
                (SELECT $permission FROM user_permissions WHERE user_id = ? AND module_id = ? AND is_active = 1 LIMIT 1),
                (SELECT $permission FROM role_permissions WHERE role_id = ? AND module_id = ? AND is_active = 1 LIMIT 1),
                0
            ) AS allowed
        ");
        $stmtUser->execute([$_SESSION['user_id'], $module_id, $roleId, $module_id]);
        $userPerm = $stmtUser->fetch(PDO::FETCH_ASSOC);

        if ($userPerm !== false) {
            $hasPerm = (int)($userPerm['allowed'] ?? 0) === 1;
            if ($hasPerm) {
                // تجديد الصلاحيات في الجلسة إن كانت قديمة
                if (isset($_SESSION['user_permissions'])) {
                    $found = false;
                    foreach ($_SESSION['user_permissions'] as &$sp) {
                        if (isset($sp['module_key']) && $sp['module_key'] === $module_key) {
                            $sp[$permission] = 1;
                            $found = true;
                            break;
                        }
                    }
                    if (!$found) {
                        $_SESSION['user_permissions'][] = [
                            'module_key' => $module_key,
                            $permission => 1
                        ];
                    }
                }
            }
            return $hasPerm;
        }
        
        return false;
        
    } catch (Exception $e) {
        error_log("Permission check error for module '$module_key', permission '$permission': " . $e->getMessage());
        return false;
    }
}

/**
 * دالة مختصرة للتحقق من صلاحية العرض
 */
function canView($module_key) {
    return hasPermission($module_key, 'allow_view');
}

/**
 * دالة مختصرة للتحقق من صلاحية الإضافة
 */
function canAdd($module_key) {
    return hasPermission($module_key, 'allow_add');
}

/**
 * دالة مختصرة للتحقق من صلاحية التعديل
 */
function canEdit($module_key) {
    return hasPermission($module_key, 'allow_edit');
}

/**
 * دالة مختصرة للتحقق من صلاحية الحذف
 */
function canDelete($module_key) {
    return hasPermission($module_key, 'allow_delete');
}

/**
 * دالة مختصرة للتحقق من صلاحية التصدير
 */
function canExport($module_key) {
    return hasPermission($module_key, 'allow_export');
}

/**
 * دالة مختصرة للتحقق من صلاحية الطباعة
 */
function canPrint($module_key) {
    return hasPermission($module_key, 'allow_print');
}

/**
 * التحقق من الصلاحية وإعادة التوجيه إلى صفحة 403 إذا لم تكن متوفرة
 * @param string $module_key مفتاح الوحدة
 * @param string $permission نوع الصلاحية (افتراضي 'allow_view')
 */
function checkPermission($module_key, $permission = 'allow_view') {
    if (!hasPermission($module_key, $permission)) {
        error_log("Unauthorized access attempt: user_id={$_SESSION['user_id']}, module=$module_key, permission=$permission");
        
        header('HTTP/1.0 403 Forbidden');
        echo '<!DOCTYPE html>
        <html dir="rtl" lang="ar">
        <head>
            <meta charset="UTF-8">
            <title>403 - غير مصرح بالوصول</title>
            <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.rtl.min.css" rel="stylesheet">
            <style>
                body { background: linear-gradient(135deg, #667eea 0%, #764ba2 100%); min-height: 100vh; display: flex; align-items: center; justify-content: center; font-family: var(--font-family-primary); }
                .error-card { background: rgba(255,255,255,0.95); border-radius: 20px; padding: 40px; text-align: center; max-width: 500px; }
            </style>
        </head>
        <body>
            <div class="error-card">
                <i class="bi bi-shield-lock-fill" style="font-size: 64px; color: #dc3545;"></i>
                <h2 class="mt-3">غير مصرح بالوصول</h2>
                <p class="text-muted">ليس لديك صلاحية للوصول إلى هذه الصفحة.</p>
                <a href="../../pages/dashboard/dashboard.php" class="btn btn-primary mt-3">العودة إلى لوحة التحكم</a>
            </div>
        </body>
        </html>';
        exit;
    }
}

function requirePermission($permission) {
    checkPermission($permission);
}

function getEmployeeTypeText($type) {
    $texts = [
        'DOCTOR' => 'طبيب',
        'NURSE' => 'ممرض',
        'ADMIN' => 'إداري',
        'ACCOUNTANT' => 'محاسب',
        'RECEPTIONIST' => 'استقبال',
        'LAB_TECH' => 'فني مخبر',
        'TECHNICIAN' => 'فني',
        'PHARMACIST' => 'صيدلي',
        'OTHER' => 'آخر'
    ];
    return $texts[$type] ?? $type;
}

function getMonthName($month) {
    $months = [
        1 => 'يناير', 2 => 'فبراير', 3 => 'مارس', 4 => 'أبريل',
        5 => 'مايو', 6 => 'يونيو', 7 => 'يوليو', 8 => 'أغسطس',
        9 => 'سبتمبر', 10 => 'أكتوبر', 11 => 'نوفمبر', 12 => 'ديسمبر'
    ];
    return $months[(int)$month] ?? '';
}

// ==================== دوال تسجيل العمليات ====================

/**
 * تسجيل استثناء موحّد في سجل أخطاء السيرفر (error_log)
 * يُستخدم في كتل catch لمنع ابتلاع الأخطاء بصمت مع الحفاظ على تجربة المستخدم.
 * @param string $context وصف مكان/إجراء حدوث الخطأ
 * @param Throwable|Exception|string $e الاستثناء أو رسالة الخطأ
 * @param array $extra بيانات إضافية اختيارية (مثل معرّف المستخدم)
 */
function logException(string $context, $e, array $extra = []): void
{
    $message = $e instanceof Throwable ? $e->getMessage() : (string) $e;
    $trace = $e instanceof Throwable ? $e->getFile() . ':' . $e->getLine() : '';
    $uid = $_SESSION['user_id'] ?? 0;
    $parts = ["[$context]"];
    if ($uid) $parts[] = "user_id=$uid";
    $parts[] = "msg=$message";
    if ($trace) $parts[] = "at=$trace";
    foreach ($extra as $k => $v) {
        $parts[] = "$k=" . (is_scalar($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE));
    }
    error_log('MMC ' . implode(' ', $parts));
}

/**
 * تسجيل العمليات في سجل التدقيق
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param string $action الإجراء
 * @param string $table اسم الجدول
 * @param int $recordId معرف السجل
 * @param array|null $oldData البيانات القديمة
 * @param array|null $newData البيانات الجديدة
 * @return bool
 */
function logAudit($pdo, $action, $table, $recordId, $oldData = null, $newData = null) {
    try {
        $checkTable = $pdo->query("SHOW TABLES LIKE 'audit_logs'");
        if ($checkTable->rowCount() == 0) {
            return false;
        }
        
        $columnsStmt = $pdo->query("SHOW COLUMNS FROM audit_logs");
        $columns = array_column($columnsStmt->fetchAll(PDO::FETCH_ASSOC), 'Field');
        $oldColumn = in_array('old_data', $columns, true) ? 'old_data' : 'old_values';
        $newColumn = in_array('new_data', $columns, true) ? 'new_data' : 'new_values';

        $stmt = $pdo->prepare("
            INSERT INTO audit_logs (
                user_id, action, table_name, record_id,
                $oldColumn, $newColumn, ip_address, user_agent, created_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ");
        
        $ipAddress = $_SERVER['REMOTE_ADDR'] ?? '';
        $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
        
        $stmt->execute([
            $_SESSION['user_id'] ?? 0,
            $action,
            $table,
            $recordId,
            $oldData ? json_encode($oldData, JSON_UNESCAPED_UNICODE) : null,
            $newData ? json_encode($newData, JSON_UNESCAPED_UNICODE) : null,
            $ipAddress,
            $userAgent
        ]);
        
        return true;
    } catch (Exception $e) {
        error_log("Audit log error: " . $e->getMessage());
        return false;
    }
}

/**
 * تسجيل رسالة خطأ
 * @param string $message رسالة الخطأ
 * @param array $context سياق إضافي
 */
function logError($message, $context = []) {
    $logEntry = date('Y-m-d H:i:s') . " - " . $message;
    if (!empty($context)) {
        $logEntry .= " - " . json_encode($context);
    }
    error_log($logEntry);
}

// ==================== دوال قاعدة البيانات ====================

/**
 * تنفيذ استعلام مع معالجة الأخطاء
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param string $sql استعلام SQL
 * @param array $params المعاملات
 * @return PDOStatement
 * @throws Exception
 */


function executeQuery($pdo, $sql, $params = []) {
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    } catch (PDOException $e) {
        logError("Query error: " . $e->getMessage(), ['sql' => $sql, 'params' => $params]);
        throw new Exception('حدث خطأ في تنفيذ الاستعلام');
    }
}

/**
 * الحصول على سجل واحد
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param string $sql استعلام SQL
 * @param array $params المعاملات
 * @return array|null
 */
function fetchOne($pdo, $sql, $params = []) {
    $stmt = executeQuery($pdo, $sql, $params);
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    return $result ?: null;
}

/**
 * الحصول على سجلات متعددة
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param string $sql استعلام SQL
 * @param array $params المعاملات
 * @return array
 */
function fetchAll($pdo, $sql, $params = []) {
    $stmt = executeQuery($pdo, $sql, $params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * الحصول على قيمة واحدة
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param string $sql استعلام SQL
 * @param array $params المعاملات
 * @return mixed
 */
function fetchColumn($pdo, $sql, $params = []) {
    $stmt = executeQuery($pdo, $sql, $params);
    return $stmt->fetchColumn();
}

/**
 * إدراج سجل جديد
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param string $table اسم الجدول
 * @param array $data البيانات
 * @return int|false
 */
function insertRecord($pdo, $table, $data) {
    $fields = array_keys($data);
    $placeholders = array_fill(0, count($fields), '?');
    
    $sql = "INSERT INTO {$table} (" . implode(', ', $fields) . ") 
            VALUES (" . implode(', ', $placeholders) . ")";
    
    $stmt = executeQuery($pdo, $sql, array_values($data));
    return $pdo->lastInsertId();
}

/**
 * تحديث سجل
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param string $table اسم الجدول
 * @param array $data البيانات
 * @param string $where شرط WHERE
 * @param array $whereParams معاملات WHERE
 * @return int
 */
function updateRecord($pdo, $table, $data, $where, $whereParams = []) {
    $set = [];
    foreach (array_keys($data) as $field) {
        $set[] = "{$field} = ?";
    }
    
    $sql = "UPDATE {$table} SET " . implode(', ', $set) . " WHERE {$where}";
    $params = array_merge(array_values($data), $whereParams);
    
    $stmt = executeQuery($pdo, $sql, $params);
    return $stmt->rowCount();
}

/**
 * حذف سجل
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param string $table اسم الجدول
 * @param string $where شرط WHERE
 * @param array $params المعاملات
 * @return int
 */
function deleteRecord($pdo, $table, $where, $params = []) {
    $sql = "DELETE FROM {$table} WHERE {$where}";
    $stmt = executeQuery($pdo, $sql, $params);
    return $stmt->rowCount();
}

// ==================== دوال الأرقام التسلسلية ====================

/**
 * إنشاء رقم تسلسلي
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param string $table اسم الجدول
 * @param string $column اسم العمود
 * @param string $prefix البادئة
 * @param int $length طول الرقم
 * @return string
 */
function generateSerialNumber($pdo, $table, $column, $prefix, $length = 4) {
    $year = date('Y');
    
    // ضمان جاهزية جدول التسلسلات دون تنفيذ DDL متكرر.
    // CREATE TABLE هي عملية DDL وتسبب COMMIT ضمني في MySQL/MariaDB،
    // وهو ما كان يكسر أي معاملة (transaction) تستدعي هذه الدالة.
    // نتحقق من وجود الجدال باستعلام SHOW TABLES (ليس DDL) ولا ننشئه إلا عند الحاجة.
    static $seq_table_ready = false;
    if (!$seq_table_ready) {
        try {
            $chk = $pdo->query("SHOW TABLES LIKE 'serial_number_sequence'");
            if ($chk === false || $chk->fetchColumn() === false) {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS serial_number_sequence (
                        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                        seq_table VARCHAR(100) NOT NULL,
                        year YEAR NOT NULL,
                        last_number INT NOT NULL DEFAULT 0,
                        UNIQUE KEY unique_seq_table_year (seq_table, year)
                    ) ENGINE=InnoDB
                ");
            }
            $seq_table_ready = true;
        } catch (PDOException $e) {
            error_log("Error ensuring serial_number_sequence table: " . $e->getMessage());
        }
    }
    
    try {
        $stmt = $pdo->prepare("
            INSERT INTO serial_number_sequence (seq_table, year, last_number) 
            VALUES (?, ?, 1) 
            ON DUPLICATE KEY UPDATE last_number = last_number + 1
        ");
        $stmt->execute([$table, $year]);
        
        $stmt = $pdo->prepare("
            SELECT last_number FROM serial_number_sequence 
            WHERE seq_table = ? AND year = ?
        ");
        $stmt->execute([$table, $year]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        $sequence_number = $result['last_number'];
        
        // حماية من التصادم: تصحيح العدّاد إذا كان ما زال خلف الأرقام الموجودة فعلاً لهذا العام
        $existingMax = 0;
        try {
            $mxStmt = $pdo->prepare("SELECT MAX(CAST(SUBSTRING_INDEX(`{$column}`, '-', -1) AS UNSIGNED)) AS mx FROM `{$table}` WHERE `{$column}` LIKE ?");
            $mxStmt->execute([$prefix . '-' . $year . '-%']);
            $existingMax = (int)$mxStmt->fetchColumn();
        } catch (Throwable $e) {
            error_log("Error seeking max serial for {$table}: " . $e->getMessage());
        }
        if ($sequence_number <= $existingMax) {
            $sequence_number = $existingMax + 1;
            $fixStmt = $pdo->prepare("UPDATE serial_number_sequence SET last_number = ? WHERE seq_table = ? AND year = ?");
            $fixStmt->execute([$sequence_number, $table, $year]);
        }
        
        return "{$prefix}-{$year}-" . str_pad($sequence_number, $length, '0', STR_PAD_LEFT);
        
    } catch (PDOException $e) {
        error_log("Error generating serial number: " . $e->getMessage());
        
        // Fallback
        $pattern = "{$prefix}-{$year}-%";
        $stmt = $pdo->prepare("
            SELECT {$column} 
            FROM {$table} 
            WHERE {$column} LIKE ? 
            ORDER BY id DESC 
            LIMIT 1
        ");
        $stmt->execute([$pattern]);
        $last = $stmt->fetch(PDO::FETCH_ASSOC);
        
        $newNumber = $last ? str_pad(intval(substr($last[$column], -$length)) + 1, $length, '0', STR_PAD_LEFT) : str_pad(1, $length, '0', STR_PAD_LEFT);
        return "{$prefix}-{$year}-{$newNumber}";
    }
}

/**
 * إنشاء رقم زيارة
 * @param PDO $pdo اتصال قاعدة البيانات
 * @return string
 */
function generateVisitNumber($pdo) {
    return generateSerialNumber($pdo, 'patient_visits', 'visit_number', 'VISIT', 4);
}

/**
 * إنشاء رقم موعد
 * @param PDO $pdo اتصال قاعدة البيانات
 * @return string
 */
function generateAppointmentNumber($pdo) {
    return generateSerialNumber($pdo, 'appointments', 'appointment_number', 'APT', 4);
}

/**
 * إنشاء رقم مريض
 * @param PDO $pdo اتصال قاعدة البيانات
 * @return string
 */
function generatePatientNumber($pdo) {
    return generateSerialNumber($pdo, 'patients', 'patient_number', 'PAT', 5);
}

/**
 * ضمان وجود رقم إضبارة (patient_number) للمريض قبل أي حجز.
 * إذا كان فارغاً يُنشأ له رقم قياسي PAT-YYYY-NNNNN.
 * @param PDO $pdo
 * @param int $patientId
 * @return string رقم الإضبارة الحالي/الجديد
 */
function ensurePatientFileNumber($pdo, $patientId) {
    $stmt = $pdo->prepare("SELECT patient_number FROM patients WHERE id = ?");
    $stmt->execute([$patientId]);
    $current = $stmt->fetchColumn();
    if (!empty($current)) return $current;

    $number = generatePatientNumber($pdo);
    $upd = $pdo->prepare("UPDATE patients SET patient_number = ?, updated_at = NOW() WHERE id = ?");
    $upd->execute([$number, $patientId]);
    return $number;
}

/**
 * إنشاء رقم موظف
 * @param PDO $pdo اتصال قاعدة البيانات
 * @return string
 */
function generateEmployeeNumber($pdo) {
    return generateSerialNumber($pdo, 'employees', 'employee_number', 'EMP', 4);
}

// ==================== دوال الحصول على البيانات الأساسية ====================

/**
 * الحصول على قائمة المرضى
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param bool $activeOnly عرض النشطين فقط
 * @return array
 */
function getPatients($pdo, $activeOnly = true) {
    $sql = "SELECT id, first_name, last_name, patient_number, mobile, phone, email, address, status 
            FROM patients";
    if ($activeOnly) {
        $sql .= " WHERE status = 'ACTIVE'";
    }
    $sql .= " ORDER BY first_name, last_name";
    
    return fetchAll($pdo, $sql);
}

/**
 * الحصول على قائمة المرضى (مختصرة)
 * @param PDO $pdo اتصال قاعدة البيانات
 * @return array
 */
function getPatientsList($pdo) {
    return getPatients($pdo, true);
}

/**
 * الحصول على قائمة الأطباء
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param bool $activeOnly عرض النشطين فقط
 * @return array
 */
function getDoctorsList($pdo, $activeOnly = true) {
    $sql = "SELECT e.id, e.first_name, e.father_name, e.last_name, e.employee_number, e.email, e.phone, e.specialization, e.department_id,
                   GROUP_CONCAT(DISTINCT ed.department_id ORDER BY ed.department_id SEPARATOR ',') AS assigned_department_ids
            FROM employees e
            LEFT JOIN employee_departments ed
                ON ed.employee_id = e.id AND ed.is_active = 1 AND ed.deleted_at IS NULL
            WHERE (e.employee_type = 'DOCTOR' OR e.employee_type = 'technician' OR e.employee_type = 'nurse')";
    if ($activeOnly) {
        $sql .= " AND e.employment_status = 'ACTIVE'";
    }
    $sql .= " GROUP BY e.id, e.first_name, e.father_name, e.last_name, e.employee_number, e.email, e.phone, e.specialization, e.department_id";
    $sql .= " ORDER BY e.first_name, e.father_name, e.last_name";

    $rows = fetchAll($pdo, $sql);

    foreach ($rows as &$row) {
        $depts = [];
        if (!empty($row['department_id'])) {
            $depts[] = (string)$row['department_id'];
        }
        if (!empty($row['assigned_department_ids'])) {
            foreach (explode(',', (string)$row['assigned_department_ids']) as $d) {
                if ($d !== '' && !in_array($d, $depts, true)) {
                    $depts[] = $d;
                }
            }
        }
        $row['department_ids'] = implode(',', $depts);
        unset($row['assigned_department_ids']);
    }
    unset($row);

    return $rows;
}

/**
 * الحصول على خريطة أسماء الأقسام (id => name)
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param bool $activeOnly عرض النشطة فقط
 * @return array
 */
function getDepartmentsNameMap($pdo, $activeOnly = false) {
    $map = [];
    foreach (getDepartments($pdo, $activeOnly) as $d) {
        $name = $d['department_name'] ?? ($d['department_name_ar'] ?? '');
        if ($name !== '') {
            $map[(int)$d['id']] = $name;
        }
    }
    return $map;
}

/**
 * تنسيق لاحقة أسماء الأقسام لاسم الطبيب
 * @param string|array $deptIdsCsv معرفات الأقسام مفصولة بفواصل
 * @param array $deptNamesMap خريطة أسماء الأقسام
 * @return string
 */
function formatDoctorDeptSuffix($deptIdsCsv, array $deptNamesMap) {
    $names = [];
    foreach (explode(',', (string)$deptIdsCsv) as $did) {
        if ($did !== '' && isset($deptNamesMap[(int)$did])) {
            $name = $deptNamesMap[(int)$did];
            if (!in_array($name, $names, true)) {
                $names[] = $name;
            }
        }
    }
    return $names ? ' — ' . implode('، ', $names) : '';
}

/**
 * الحصول على أنواع الموظفين و المستخدمين
 * @param PDO $pdo اتصال قاعدة البيانات
 * @return array
 */
function getRolesList($pdo) {
    try {
        $stmt = $pdo->query("SELECT id, role_name, role_name_ar, role_key, is_system FROM roles WHERE is_system = 1 OR id IN (SELECT DISTINCT role_id FROM users) ORDER BY priority_level DESC");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }
}

/**
 * الحصول على قائمة الأقسام
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param bool $activeOnly عرض النشطة فقط
 * @return array
 */
function getDepartments($pdo, $activeOnly = true) {
    try {
        $columnsStmt = $pdo->query("SHOW COLUMNS FROM departments");
        $existingColumns = $columnsStmt->fetchAll(PDO::FETCH_COLUMN);
        
        $selectCols = ['id'];
        
        if (in_array('department_name', $existingColumns)) {
            $selectCols[] = 'department_name';
        }
        if (in_array('department_name_ar', $existingColumns)) {
            $selectCols[] = 'department_name_ar';
        }
        if (in_array('description', $existingColumns)) {
            $selectCols[] = 'description';
        }
        if (in_array('is_active', $existingColumns)) {
            $selectCols[] = 'is_active';
        }
        
        $sql = "SELECT " . implode(', ', $selectCols) . " FROM departments";
        
        if ($activeOnly && in_array('is_active', $existingColumns)) {
            $sql .= " WHERE is_active = 1";
        }
        
        if (in_array('department_name_ar', $existingColumns)) {
            $sql .= " ORDER BY department_name_ar";
        } elseif (in_array('department_name', $existingColumns)) {
            $sql .= " ORDER BY department_name";
        } else {
            $sql .= " ORDER BY id";
        }
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute();
        $departments = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        if (!in_array('department_name', $existingColumns) && !in_array('department_name_ar', $existingColumns)) {
            foreach ($departments as &$dept) {
                $dept['department_name'] = 'قسم ' . $dept['id'];
            }
        }
        
        return $departments;
        
    } catch (Exception $e) {
        error_log("Error in getDepartments: " . $e->getMessage());
        return [];
    }
}

/**
 * الحصول على قائمة الأقسام (مختصرة)
 * @param PDO $pdo اتصال قاعدة البيانات
 * @return array
 */
function getDepartmentsList($pdo) {
    return getDepartments($pdo, true);
}

/**
 * التحقق من هيكل جدول services وإصلاحه إذا لزم الأمر
 * @param PDO $pdo اتصال قاعدة البيانات
 * @return bool
 */
function ensureServicesTableStructure($pdo) {
    try {
        $columnsStmt = $pdo->query("SHOW COLUMNS FROM services");
        $existingColumns = $columnsStmt->fetchAll(PDO::FETCH_COLUMN);
        
        $columnsToAdd = [];
        
        if (!in_array('service_name_ar', $existingColumns)) {
            $columnsToAdd[] = "ADD COLUMN `service_name_ar` VARCHAR(255) AFTER `service_name`";
        }
        
        if (!in_array('service_code', $existingColumns)) {
            $columnsToAdd[] = "ADD COLUMN `service_code` VARCHAR(50) AFTER `service_name_ar`";
        }
        
        if (!in_array('procedure_duration', $existingColumns)) {
            $columnsToAdd[] = "ADD COLUMN `procedure_duration` INT(11) DEFAULT 30 AFTER `price`";
        }
        
        foreach ($columnsToAdd as $alterSql) {
            $pdo->exec("ALTER TABLE services $alterSql");
        }
        
        if (!empty($columnsToAdd)) {
            error_log("Added missing columns to services table: " . implode(', ', $columnsToAdd));
        }
        
        return true;
        
    } catch (Exception $e) {
        error_log("Error ensuring services table structure: " . $e->getMessage());
        return false;
    }
}


/**
 * الحصول على قائمة الخدمات (مختصرة)
 * @param PDO $pdo اتصال قاعدة البيانات
 * @return array
 */
function getServicesList($pdo) {
    return getServices($pdo, true == true);
}

/**
 * الحصول على قائمة المواعيد
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param string|null $status حالة الموعد
 * @return array
 */
function getAppointments($pdo, $status = null) {
    $sql = "
        SELECT a.*, 
               p.first_name as patient_first_name, p.last_name as patient_last_name,
               e.first_name as doctor_first_name, e.last_name as doctor_last_name
        FROM appointments a
        JOIN patients p ON a.patient_id = p.id
        JOIN employees e ON a.doctor_id = e.id
    ";
    
    if ($status) {
        $sql .= " WHERE a.status = ?";
        return fetchAll($pdo, $sql, [$status]);
    }
    
    $sql .= " ORDER BY a.appointment_date DESC, a.appointment_time";
    return fetchAll($pdo, $sql);
}

// ==================== دوال الزيارات ====================

/**
 * الحصول على زيارة بواسطة المعرف
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param int $visitId معرف الزيارة
 * @return array|null
 */
function getVisitById($pdo, $visitId) {
    $sql = "
        SELECT v.*, 
               p.id as patient_id, 
               p.first_name as patient_first_name, 
               p.last_name as patient_last_name,
               p.patient_number, 
               p.mobile, 
               p.phone, 
               p.address,
               e.first_name as doctor_first_name, 
               e.father_name as doctor_father_name,
               e.last_name as doctor_last_name,
               d.department_name,
               a.appointment_number, 
               a.appointment_date as original_appointment_date, 
               a.appointment_time as original_appointment_time
        FROM patient_visits v
        JOIN patients p ON v.patient_id = p.id
        LEFT JOIN employees e ON v.doctor_id = e.id
        LEFT JOIN departments d ON v.department_id = d.id
        LEFT JOIN appointments a ON v.appointment_id = a.id
        WHERE v.id = ?
    ";    
    return fetchOne($pdo, $sql, [$visitId]);
}

/**
 * الحصول على خدمات الزيارة
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param int $visitId معرف الزيارة
 * @return array
 */
// دالة لجلب خدمات الزيارة
function getVisitServices($pdo, $visitId) {
    try {
        $stmt = $pdo->prepare("
            SELECT vs.*, s.service_name_ar, s.service_code, s.price as unit_price
            FROM visit_services vs
            JOIN services s ON vs.service_id = s.id
            WHERE vs.visit_id = ?
        ");
        $stmt->execute([$visitId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        error_log("Error getting visit services: " . $e->getMessage());
        return [];
    }
}

/**
 * حساب إجمالي الزيارة
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param int $visitId معرف الزيارة
 * @return float
 */
function getVisitTotal($pdo, $visitId) {
    $sql = "
        SELECT COALESCE(SUM(final_price), 0) as total
        FROM (
            SELECT vs.final_price
            FROM visit_services vs
            WHERE vs.visit_id = ?
            
            UNION ALL
            
            SELECT vp.final_price
            FROM visit_procedures vp
            WHERE vp.visit_id = ?
            AND vp.status = 'COMPLETED'
            AND NOT EXISTS (
                SELECT 1 FROM visit_services vs2
                WHERE vs2.visit_id = vp.visit_id
                AND vs2.service_id = vp.service_id
            )
        ) as all_services
    ";
    
    $result = fetchOne($pdo, $sql, [$visitId, $visitId]);
    return $result ? floatval($result['total']) : 0;
}

/**
 * إضافة خدمة للزيارة
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param int $visitId معرف الزيارة
 * @param int $serviceId معرف الخدمة
 * @param int $quantity الكمية
 * @return bool
 */
function addServiceToVisit($pdo, $visitId, $serviceId, $quantity = 1) {
    try {
        $checkStmt = $pdo->prepare("SELECT id FROM visit_services WHERE visit_id = ? AND service_id = ?");
        $checkStmt->execute([$visitId, $serviceId]);
        
        if ($checkStmt->fetch()) {
            return false;
        }
        
        $serviceStmt = $pdo->prepare("SELECT price FROM services WHERE id = ? AND is_active = 1");
        $serviceStmt->execute([$serviceId]);
        $service = $serviceStmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$service) {
            return false;
        }
        
        $unitPrice = floatval($service['price']);
        $totalPrice = $unitPrice * $quantity;
        
        $stmt = $pdo->prepare("
            INSERT INTO visit_services (
                visit_id, service_id, quantity, unit_price, total_price, 
                discount_percentage, discount_amount, final_price, currency, 
                created_by, created_at, updated_at
            ) VALUES (?, ?, ?, ?, ?, 0, 0, ?, 'USD', ?, NOW(), NOW())
        ");
        
        $result = $stmt->execute([$visitId, $serviceId, $quantity, $unitPrice, $totalPrice, $totalPrice, $_SESSION['user_id']]);
        
        if ($result) {
            // الحصول على معرف الخدمة الجديد
            $newServiceId = $pdo->lastInsertId();
            
            // تلقائياً إدراج البيانات في visit_procedures
            addServiceToVisitProcedures($pdo, $visitId, $serviceId, $quantity, $unitPrice, $totalPrice, $service);
        }
        
        return $result;
        
    } catch (Exception $e) {
        logError("Error adding service to visit: " . $e->getMessage());
        return false;
    }
}

/**
 * إضافة خدمة للزيارة في جدول visit_procedures (الجدول الجديد)
 * يقوم هذا بتحويل بيانات visit_services القديمة إلى تنسيق visit_procedures
 */
function addServiceToVisitProcedures($pdo, $visitId, $serviceId, $quantity = 1, $unitPrice = 0, $totalPrice = 0, $service = null) {
    try {
        // تحديد الطبيب المعالج من الزيارة
        $doctorId = null;
        $stmtDoctor = $pdo->prepare("SELECT doctor_id FROM patient_visits WHERE id = ?");
        $stmtDoctor->execute([$visitId]);
        $visit = $stmtDoctor->fetch(PDO::FETCH_ASSOC);
        if ($visit && $visit['doctor_id']) {
            $doctorId = $visit['doctor_id'];
        }
        
        // تحديد أرقام الأسنان (بشكل مؤقت، لا توجد أسنان محددة)
        $toothCodes = [null]; // لا توجد أسنان محددة بشكل مؤقت
        
        // إنشاء إدخال واحد لكل سن
        foreach ($toothCodes as $toothCode) {
            // تحديد معلومات السن
            $patientToothId = null;
            $quadrant = null;
            $surface = null;
            
            if ($toothCode) {
                // محاولة العثور على المريض_tooth_id من patient_teeth
                $stmtTooth = $pdo->prepare("SELECT id, quadrant, surface FROM patient_teeth pt JOIN teeth t ON pt.tooth_id = t.id WHERE pt.patient_id = ? AND t.fdi_code = ?");
                $stmtTooth->execute([$visitId, $toothCode]); // استخدام visitId كـ patientId بشكل مؤقت
                $toothData = $stmtTooth->fetch(PDO::FETCH_ASSOC);
                
                if ($toothData) {
                    $patientToothId = $toothData['id'];
                    $quadrant = $toothData['quadrant'];
                    $surface = $toothData['surface'];
                }
            }
            
            // إدراج الإجراء الجديد
            $stmtInsert = $pdo->prepare("INSERT INTO visit_procedures (
                visit_id, service_id, doctor_id, assistant_id, procedure_date,
                tooth_number, teeth_range, patient_tooth_id, quadrant, surface,
                quantity, unit_price, total_price, discount_percentage, discount_amount,
                final_price, currency, notes, clinical_notes, status,
                requires_followup, suggested_followup_days, suggested_followup_date,
                followup_appointment_id, followup_notification_sent, cancellation_reason,
                is_billed, invoice_id, lab_request_id, prescription_id, imaging_id,
                start_time, end_time, duration_minutes, created_at, updated_at,
                created_by, updated_by
            ) VALUES (
                ?, ?, ?, ?, NOW(),
                ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?
            )");
            
            $stmtInsert->execute([
                $visitId, $serviceId, $doctorId, null,
                $toothCode, null, $patientToothId, $quadrant, $surface,
                $quantity, $unitPrice, $totalPrice, 0, 0,
                $totalPrice, 'USD', $service['service_name_ar'] ?? 'خدمة طبية', null, 'COMPLETED',
                0, null, null, null, 0, null, null, null, null,
                null, null, null, NOW(), NOW(),
                $_SESSION['user_id'], $_SESSION['user_id']
            ]);
        }
        
        return true;
        
    } catch (Exception $e) {
        logError("Error adding service to visit procedures: " . $e->getMessage());
        return false;
    }
}

/**
 * إزالة خدمة من الزيارة
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param int $visitId معرف الزيارة
 * @param int $serviceId معرف الخدمة
 * @return bool
 */
function removeServiceFromVisit($pdo, $visitId, $serviceId) {
    try {
        // حذف من visit_procedures أولاً
        $stmtProcedures = $pdo->prepare("DELETE FROM visit_procedures WHERE visit_id = ? AND service_id = ?");
        $stmtProcedures->execute([$visitId, $serviceId]);
        
        // حذف من visit_services
        $stmt = $pdo->prepare("DELETE FROM visit_services WHERE visit_id = ? AND service_id = ?");
        return $stmt->execute([$visitId, $serviceId]);
    } catch (Exception $e) {
        logError("Error removing service from visit: " . $e->getMessage());
        return false;
    }
}

/**
 * تحديث كمية خدمة في الزيارة
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param int $visitId معرف الزيارة
 * @param int $serviceId معرف الخدمة
 * @param int $quantity الكمية الجديدة
 * @return bool
 */
function updateServiceQuantity($pdo, $visitId, $serviceId, $quantity) {
    try {
        $stmt = $pdo->prepare("
            UPDATE visit_services 
            SET quantity = ?, 
                total_price = unit_price * ?,
                final_price = unit_price * ? - discount_amount,
                updated_at = NOW()
            WHERE visit_id = ? AND service_id = ?
        ");
        $result = $stmt->execute([$quantity, $quantity, $quantity, $visitId, $serviceId]);
        
        if ($result) {
            // تحديث الكمية في visit_procedures
            updateVisitProceduresQuantity($pdo, $visitId, $serviceId, $quantity);
        }
        
        return $result;
    } catch (Exception $e) {
        logError("Error updating service quantity: " . $e->getMessage());
        return false;
    }
}

/**
 * تحديث الكمية في جدول visit_procedures
 */
function updateVisitProceduresQuantity($pdo, $visitId, $serviceId, $quantity) {
    try {
        $stmt = $pdo->prepare("UPDATE visit_procedures SET quantity = ? WHERE visit_id = ? AND service_id = ?");
        return $stmt->execute([$quantity, $visitId, $serviceId]);
    } catch (Exception $e) {
        logError("Error updating visit procedures quantity: " . $e->getMessage());
        return false;
    }
}

// ==================== دوال الأوقات المتاحة ====================

/**
 * التحقق من وجود جدول ساعات العمل
 * @param PDO $pdo اتصال قاعدة البيانات
 * @return bool
 */
function checkWorkingHoursTable($pdo) {
    try {
        $result = $pdo->query("SHOW TABLES LIKE 'doctor_working_hours'");
        return $result->rowCount() > 0;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * إنشاء جدول ساعات عمل الأطباء إذا لم يكن موجوداً
 * @param PDO $pdo اتصال قاعدة البيانات
 * @return bool
 */
function createWorkingHoursTableIfNotExists($pdo) {
    try {
        $checkTable = $pdo->query("SHOW TABLES LIKE 'doctor_working_hours'");
        if ($checkTable->rowCount() > 0) {
            return true;
        }
        
        $sql = "
            CREATE TABLE IF NOT EXISTS `doctor_working_hours` (
                `id` INT(11) NOT NULL AUTO_INCREMENT,
                `doctor_id` INT(11) NOT NULL,
                `day_of_week` ENUM('SATURDAY', 'SUNDAY', 'MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY') NOT NULL,
                `start_time` TIME NOT NULL DEFAULT '09:00:00',
                `end_time` TIME NOT NULL DEFAULT '17:00:00',
                `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                `max_appointments_per_day` INT(11) NOT NULL DEFAULT 20,
                `appointment_interval` INT(11) NOT NULL DEFAULT 15,
                `break_start` TIME NULL DEFAULT NULL,
                `break_end` TIME NULL DEFAULT NULL,
                `created_by` INT(11) DEFAULT NULL,
                `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unique_doctor_day` (`doctor_id`, `day_of_week`),
                KEY `idx_doctor_id` (`doctor_id`),
                KEY `idx_day_of_week` (`day_of_week`),
                KEY `idx_is_active` (`is_active`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ";
        
        $pdo->exec($sql);
        return true;
        
    } catch (PDOException $e) {
        error_log("Error creating doctor_working_hours table: " . $e->getMessage());
        return false;
    }
}

/**
 * الحصول على الأوقات المتاحة للزيارة
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param int $doctorId معرف الطبيب
 * @param string $date التاريخ
 * @param int $serviceId معرف الخدمة
 * @param int|null $excludeAppointmentId معرف الموعد المستثنى
 * @return array
 */
function getAvailableTimeSlots($pdo, $doctorId, $date, $serviceId, $excludeAppointmentId = null) {
    try {
        createWorkingHoursTableIfNotExists($pdo);
        
        $duration = 30;
        $recoveryInterval = 5;
        if ($serviceId) {
            $serviceStmt = $pdo->prepare("SELECT procedure_duration, recovery_interval FROM services WHERE id = ?");
            $serviceStmt->execute([$serviceId]);
            $service = $serviceStmt->fetch(PDO::FETCH_ASSOC);
            if ($service && isset($service['procedure_duration'])) {
                $duration = (int)$service['procedure_duration'];
            }
            if ($service && isset($service['recovery_interval']) && $service['recovery_interval'] !== null) {
                $recoveryInterval = (int)$service['recovery_interval'];
            }
        }
        
        $dayOfWeek = strtoupper(date('l', strtotime($date)));
        $dayMap = [
            'SATURDAY' => 'SATURDAY',
            'SUNDAY' => 'SUNDAY',
            'MONDAY' => 'MONDAY',
            'TUESDAY' => 'TUESDAY',
            'WEDNESDAY' => 'WEDNESDAY',
            'THURSDAY' => 'THURSDAY',
            'FRIDAY' => 'FRIDAY'
        ];
        $dbDay = $dayMap[$dayOfWeek] ?? 'SATURDAY';
        
        $hoursStmt = $pdo->prepare("
            SELECT start_time, end_time, appointment_interval 
            FROM doctor_working_hours 
            WHERE doctor_id = ? AND day_of_week = ? AND is_active = 1
        ");
        $hoursStmt->execute([$doctorId, $dbDay]);
        $workingHours = $hoursStmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$workingHours) {
            $workingHours = [
                'start_time' => '09:00:00',
                'end_time' => '17:00:00',
                'appointment_interval' => 30
            ];
        }
        
        $appointmentsStmt = $pdo->prepare("
            SELECT appointment_time, duration 
            FROM appointments 
            WHERE doctor_id = ? AND appointment_date = ? AND status != 'CANCELLED'
        ");
        $appointmentsStmt->execute([$doctorId, $date]);
        $bookedAppointments = $appointmentsStmt->fetchAll(PDO::FETCH_ASSOC);
        
        $startTime = strtotime($workingHours['start_time']);
        $endTime = strtotime($workingHours['end_time']);
        $interval = (int)($workingHours['appointment_interval'] ?? 30);
        $totalDuration = $duration + $recoveryInterval;
        
        $availableSlots = [];
        $currentTime = $startTime;
        
        while ($currentTime + ($duration * 60) <= $endTime) {
            $slotTime = date('H:i', $currentTime);
            $slotEndTime = date('H:i', $currentTime + ($duration * 60));
            
            $isAvailable = true;
            
            foreach ($bookedAppointments as $booked) {
                $bookedStart = strtotime($booked['appointment_time']);
                $bookedDuration = isset($booked['duration']) ? (int)$booked['duration'] : 30;
                $bookedEnd = $bookedStart + ($bookedDuration * 60);
                
                if (($currentTime >= $bookedStart && $currentTime < $bookedEnd) ||
                    ($currentTime + ($duration * 60) > $bookedStart && 
                     $currentTime + ($duration * 60) <= $bookedEnd)) {
                    $isAvailable = false;
                    break;
                }
            }
            
            if ($isAvailable) {
                $availableSlots[] = [
                    'time' => $slotTime,
                    'end_time' => $slotEndTime,
                    'display' => $slotTime . ' - ' . $slotEndTime
                ];
            }
            
            $currentTime += $interval * 60;
        }
        
        return $availableSlots;
        
    } catch (Exception $e) {
        error_log("Error getting available time slots: " . $e->getMessage());
        return ['error' => 'حدث خطأ في جلب الأوقات المتاحة: '];
    }
}

/**
 * معالجة طلب الحصول على الأوقات المتاحة (AJAX)
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param array $data بيانات الطلب
 */
// ==================== دالة جلب الأوقات المتاحة للزيارات ====================

function handleGetAvailableSlots($pdo, $data) {
    // تعطيل عرض الأخطاء في الاستجابة
    error_reporting(0);
    
    // التحقق من وجود البيانات المطلوبة
    if (empty($data['doctor_id']) || empty($data['visit_date'])) {
        echo json_encode(['error' => 'يرجى اختيار الطبيب والتاريخ أولاً']);
        return;
    }
    
    $doctorId = (int)$data['doctor_id'];
    $visitDate = $data['visit_date'];
    $duration = isset($data['duration']) ? (int)$data['duration'] : 30;
    
    try {
        // الحصول على يوم الأسبوع
        $dayOfWeek = strtoupper(date('l', strtotime($visitDate)));
        $arabicDays = [
            'SATURDAY' => 'السبت',
            'SUNDAY' => 'الأحد',
            'MONDAY' => 'الإثنين',
            'TUESDAY' => 'الثلاثاء',
            'WEDNESDAY' => 'الأربعاء',
            'THURSDAY' => 'الخميس',
            'FRIDAY' => 'الجمعة'
        ];
        
        // جلب ساعات عمل الطبيب
        $workingHoursStmt = $pdo->prepare("
            SELECT * FROM doctor_working_hours 
            WHERE doctor_id = ? AND day_of_week = ? AND is_active = 1
        ");
        $workingHoursStmt->execute([$doctorId, $dayOfWeek]);
        $workingHours = $workingHoursStmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$workingHours) {
            echo json_encode(['error' => 'الطبيب غير متاح في يوم ' . ($arabicDays[$dayOfWeek] ?? $dayOfWeek)]);
            return;
        }
        
        // وقت الاستراحة بين المواعيد (بالدقائق)
        $recoveryInterval = 5;
        $totalSlotDuration = $duration + $recoveryInterval;
        
        // جلب الزيارات المحجوزة لهذا التاريخ والطبيب
        $visitsStmt = $pdo->prepare("
            SELECT checkin_time 
            FROM patient_visits 
            WHERE doctor_id = ? AND visit_date = ? AND status NOT IN ('CANCELLED')
        ");
        $visitsStmt->execute([$doctorId, $visitDate]);
        $bookedVisits = $visitsStmt->fetchAll(PDO::FETCH_ASSOC);
        
        // تحويل الزيارات المحجوزة إلى فترات زمنية
        $bookedSlots = [];
        foreach ($bookedVisits as $visit) {
            if (!empty($visit['checkin_time'])) {
                $startTime = strtotime($visit['checkin_time']);
                $endTime = $startTime + ($totalSlotDuration * 60);
                $bookedSlots[] = ['start' => $startTime, 'end' => $endTime];
            }
        }
        
        // حساب الأوقات المتاحة
        $startTime = strtotime($workingHours['start_time']);
        $endTime = strtotime($workingHours['end_time']);
        $interval = ($workingHours['appointment_interval'] ?? 15) * 60;
        
        if ($startTime >= $endTime) {
            echo json_encode(['error' => 'توقيت العمل غير صحيح']);
            return;
        }
        
        $availableSlots = [];
        $currentTime = $startTime;
        
        while ($currentTime + ($totalSlotDuration * 60) <= $endTime) {
            $slotStartTime = $currentTime;
            $slotEndTime = $currentTime + ($totalSlotDuration * 60);
            
            $isAvailable = true;
            foreach ($bookedSlots as $booked) {
                if (($slotStartTime >= $booked['start'] && $slotStartTime < $booked['end']) ||
                    ($slotEndTime > $booked['start'] && $slotEndTime <= $booked['end']) ||
                    ($slotStartTime <= $booked['start'] && $slotEndTime >= $booked['end'])) {
                    $isAvailable = false;
                    break;
                }
            }
            
            if ($isAvailable) {
                $slotTime = date('H:i', $slotStartTime);
                $slotEndTimeFormatted = date('H:i', $slotEndTime);
                $availableSlots[] = [
                    'time' => $slotTime,
                    'end_time' => $slotEndTimeFormatted,
                    'display' => $slotTime . ' - ' . $slotEndTimeFormatted
                ];
            }
            
            $currentTime += $interval;
        }
        
        if (empty($availableSlots)) {
            echo json_encode(['error' => 'لا توجد أوقات متاحة في هذا التاريخ، يرجى اختيار تاريخ آخر']);
            return;
        }
        
        echo json_encode($availableSlots);
        
    } catch (Exception $e) {
        error_log("Error getting available slots for visits: " . $e->getMessage());
        echo json_encode(['error' => 'حدث خطأ في جلب الأوقات المتاحة: ']);
    }
}
// ==================== دوال الإحصائيات ====================

/**
 * الحصول على إحصائيات الزيارات
 * @param PDO $pdo اتصال قاعدة البيانات
 * @return array
 */
function getVisitsStats($pdo) {
    $sql = "
        SELECT 
            COUNT(*) as total,
            SUM(CASE WHEN status = 'CHECKED_IN' THEN 1 ELSE 0 END) as checked_in,
            SUM(CASE WHEN status = 'IN_PROGRESS' THEN 1 ELSE 0 END) as in_progress,
            SUM(CASE WHEN status = 'COMPLETED' THEN 1 ELSE 0 END) as completed,
            SUM(CASE WHEN status = 'CANCELLED' THEN 1 ELSE 0 END) as cancelled,
            SUM(CASE WHEN DATE(visit_date) = CURDATE() THEN 1 ELSE 0 END) as today,
            SUM(CASE WHEN WEEK(visit_date) = WEEK(CURDATE()) THEN 1 ELSE 0 END) as this_week,
            SUM(CASE WHEN MONTH(visit_date) = MONTH(CURDATE()) THEN 1 ELSE 0 END) as this_month,
            SUM(CASE WHEN YEAR(visit_date) = YEAR(CURDATE()) THEN 1 ELSE 0 END) as this_year
        FROM patient_visits
    ";
    
    return fetchOne($pdo, $sql);
}

/**
 * الحصول على إحصائيات الفواتير
 * @param PDO $pdo اتصال قاعدة البيانات
 * @return array
 */
function getInvoicesStats($pdo) {
    $sql = "
        SELECT 
            COUNT(*) as total,
            COALESCE(SUM(CASE WHEN status = 'PAID' THEN total_amount ELSE 0 END), 0) as paid_amount,
            COALESCE(SUM(CASE WHEN status = 'ISSUED' THEN total_amount ELSE 0 END), 0) as issued_amount,
            COALESCE(SUM(CASE WHEN status = 'OVERDUE' THEN total_amount ELSE 0 END), 0) as overdue_amount,
            COUNT(CASE WHEN status = 'PAID' THEN 1 END) as paid_count,
            COUNT(CASE WHEN status = 'ISSUED' THEN 1 END) as issued_count,
            COUNT(CASE WHEN status = 'OVERDUE' THEN 1 END) as overdue_count,
            COALESCE(SUM(paid_amount), 0) as total_paid,
            COALESCE(SUM(remaining_amount), 0) as total_remaining
        FROM invoices
        WHERE direction = 'INCOMING'
    ";
    
    return fetchOne($pdo, $sql);
}

/**
 * الحصول على إحصائيات المرضى
 * @param PDO $pdo اتصال قاعدة البيانات
 * @return array
 */
function getPatientsStats($pdo) {
    $sql = "
        SELECT 
            COUNT(*) as total,
            SUM(CASE WHEN status = 'ACTIVE' THEN 1 ELSE 0 END) as active,
            SUM(CASE WHEN status = 'INACTIVE' THEN 1 ELSE 0 END) as inactive,
            SUM(CASE WHEN DATE(created_at) >= DATE_SUB(CURDATE(), INTERVAL 30 DAY) THEN 1 ELSE 0 END) as last_30_days
        FROM patients
    ";
    
    return fetchOne($pdo, $sql);
}

// ==================== دوال الأمان ====================

/**
 * إنشاء token CSRF للحماية
 */
function generateCSRFToken() {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (!isset($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * التحقق من صحة token CSRF
 */
function verifyCSRFToken($token) {
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (!isset($_SESSION['csrf_token']) || $token !== $_SESSION['csrf_token']) {
        return false;
    }
    return true;
}

/** ملاحظة: enforceCsrfToken() مُعرَّفة في config/config.php وتُفعَّل تلقائيًا لكل POST. */

/**
 * عرض حقل CSRF مخفي
 */
function csrfField() {
    $token = generateCSRFToken();
    echo '<input type="hidden" name="csrf_token" value="' . $token . '">';
}

/**
 * تشفير كلمة المرور
 * @param string $password كلمة المرور
 * @return string
 */
function hashPassword($password) {
    return password_hash($password, PASSWORD_DEFAULT);
}

/**
 * التحقق من كلمة المرور
 * @param string $password كلمة المرور المدخلة
 * @param string $hash التشفير المخزن
 * @return bool
 */
function verifyPassword($password, $hash) {
    return password_verify($password, $hash);
}

/**
 * إنشاء معرف فريد
 * @return string
 */
function generateUUID() {
    return sprintf('%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
        mt_rand(0, 0xffff), mt_rand(0, 0xffff),
        mt_rand(0, 0xffff),
        mt_rand(0, 0x0fff) | 0x4000,
        mt_rand(0, 0x3fff) | 0x8000,
        mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
    );
}

/**
 * إنشاء رمز عشوائي
 * @param int $length الطول
 * @return string
 */
function generateRandomCode($length = 6) {
    $characters = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $code = '';
    for ($i = 0; $i < $length; $i++) {
        $code .= $characters[random_int(0, strlen($characters) - 1)];
    }
    return $code;
}

/**
 * إنشاء كلمة مرور مؤقتة قوية (تُعرض مرة واحدة للمشرف)
 * تضمن وجود حرف كبير وصغير ورقم ورمز
 * @param int $length الطول (>= 8)
 * @return string
 */
function generateTempPassword($length = 10) {
    if ($length < 8) { $length = 8; }
    $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    $lower = 'abcdefghijkmnpqrstuvwxyz';
    $digits = '23456789';
    $symbols = '@#%&*!?';
    $all = $upper . $lower . $digits . $symbols;
    $pwd = [
        $upper[random_int(0, strlen($upper) - 1)],
        $lower[random_int(0, strlen($lower) - 1)],
        $digits[random_int(0, strlen($digits) - 1)],
        $symbols[random_int(0, strlen($symbols) - 1)],
    ];
    for ($i = count($pwd); $i < $length; $i++) {
        $pwd[] = $all[random_int(0, strlen($all) - 1)];
    }
    for ($i = count($pwd) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$pwd[$i], $pwd[$j]] = [$pwd[$j], $pwd[$i]];
    }
    return implode('', $pwd);
}

// ==================== دوال المساعدة العامة ====================

/**
 * التحقق من وجود بيانات في المصفوفة
 * @param mixed $data البيانات
 * @return bool
 */
function isNotEmpty($data) {
    if (is_array($data)) {
        return !empty(array_filter($data));
    }
    return !empty($data);
}

/**
 * الحصول على أيام الأسبوع بالعربية
 * @return array
 */
function getArabicDays() {
    return [
        'Saturday' => 'السبت',
        'Sunday' => 'الأحد',
        'Monday' => 'الإثنين',
        'Tuesday' => 'الثلاثاء',
        'Wednesday' => 'الأربعاء',
        'Thursday' => 'الخميس',
        'Friday' => 'الجمعة'
    ];
}

/**
 * تحديد نطاق الأسبوع وفقاً لإعداد "بداية الأسبوع" في النظام (السبت افتراضياً).
 * يُستخدم بدلاً من YEARWEEK في فلترة المواعيد والزيارات، لأن YEARWEEK في MySQL
 * يبدأ دائماً يوم الاثنين (mode 1) ولا يدعم بداية الأسبوع يوم السبت.
 *
 * @param int $offset 0 = هذا الأسبوع، -1 = الأسبوع الماضي، 1 = الأسبوع القادم
 * @param string|null $baseDate التاريخ المرجعي (اليوم إذا لم يُحدد)
 * @return array{from: string, to: string} بداية الأسبوع ونهايته بصيغة Y-m-d
 */
function getWeekRange($offset = 0, $baseDate = null) {
    $startDay = (string)getSystemSetting('week_start_day', null, 'Saturday');
    $allowedDays = array_keys(getArabicDays());
    if (!in_array($startDay, $allowedDays, true)) {
        $startDay = 'Saturday';
    }

    $base = $baseDate ? new DateTime($baseDate) : new DateTime('today');
    $baseN = (int)$base->format('N');                       // 1 = الاثنين ... 7 = الأحد
    $startN = (int)(new DateTime($startDay))->format('N');  // رقم يوم بداية الأسبوع

    // الفرق بين بداية الأسبوع والتاريخ المرجعي داخل الأسبوع الحالي
    $diff = ($baseN - $startN + 7) % 7;
    $shift = $diff - ($offset * 7);

    $modifier = ($shift >= 0 ? '-' : '+') . abs($shift) . ' days';
    $from = (clone $base)->modify($modifier)->format('Y-m-d');
    $to = (new DateTime($from))->modify('+6 days')->format('Y-m-d');

    return ['from' => $from, 'to' => $to];
}

/**
 * الحصول على أشهر السنة بالعربية
 * @return array
 */
function getArabicMonths() {
    return [
        'January' => 'يناير',
        'February' => 'فبراير',
        'March' => 'مارس',
        'April' => 'أبريل',
        'May' => 'مايو',
        'June' => 'يونيو',
        'July' => 'يوليو',
        'August' => 'أغسطس',
        'September' => 'سبتمبر',
        'October' => 'أكتوبر',
        'November' => 'نوفمبر',
        'December' => 'ديسمبر'
    ];
}

/**
 * تصدير البيانات إلى CSV
 * @param array $data البيانات
 * @param string $filename اسم الملف
 */
function exportToCSV($data, $filename = 'export.csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    
    $output = fopen('php://output', 'w');
    fwrite($output, "\xEF\xBB\xBF");
    
    if (!empty($data)) {
        fputcsv($output, array_keys($data[0]));
        foreach ($data as $row) {
            fputcsv($output, $row);
        }
    }
    
    fclose($output);
    exit;
}

/**
 * تصدير البيانات إلى ملف Excel (XLSX) باستخدام PhpSpreadsheet
 * @param array $data البيانات (مصفوفة مصفوفات)
 * @param array $headers ترويسة الأعمدة
 * @param string $filename اسم الملف (بدون امتداد)
 */
function exportToExcel($data, $headers, $filename = 'export') {
    $autoload = dirname(__DIR__) . '/vendor/autoload.php';
    if (!is_readable($autoload)) {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '.csv"');
        $output = fopen('php://output', 'w');
        fwrite($output, "\xEF\xBB\xBF");
        if (!empty($headers)) fputcsv($output, $headers);
        foreach ($data as $row) {
            $csvRow = [];
            foreach ($row as $val) {
                $csvRow[] = (is_array($val) && isset($val['__number'])) ? $val['value'] : $val;
            }
            fputcsv($output, $csvRow);
        }
        fclose($output);
        exit;
    }
    require_once $autoload;

    $ss = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $sheet = $ss->getActiveSheet();
    $sheet->setRightToLeft(true);
    $sheet->setTitle('تصدير');

    $row = 1;
    $lastCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($headers));

    foreach ($headers as $idx => $h) {
        $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($idx + 1);
        $sheet->setCellValue("{$col}{$row}", $h);
    }
    $style = $sheet->getStyle("A{$row}:{$lastCol}{$row}");
    $style->getFont()->setBold(true)->setColor(new \PhpOffice\PhpSpreadsheet\Style\Color('FFFFFF'));
    $style->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setRGB('2F5496');
    $row++;

    foreach ($data as $dataRow) {
        foreach ($dataRow as $idx => $val) {
            $col = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($idx + 1);
            if (is_array($val) && isset($val['__number'])) {
                // خلية رقمية صريحة (مثال: أرقام الهواتف) مع تنسيق عرض اختياري
                $sheet->setCellValueExplicit($col . $row, $val['value'], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC);
                if (!empty($val['format'])) {
                    $sheet->getStyle($col . $row)->getNumberFormat()->setFormatCode($val['format']);
                }
            } else {
                $sheet->setCellValue($col . $row, $val);
            }
        }
        $row++;
    }

    foreach (range('A', $lastCol) as $col) {
        $sheet->getColumnDimension($col)->setAutoSize(true);
    }

    $sheet->setAutoFilter("A1:{$lastCol}" . ($row - 1));

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '.xlsx"');
    header('Cache-Control: max-age=0');

    $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($ss);
    $writer->save('php://output');
    exit;
}

/**
 * تسجيل دخول المستخدم
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param string $username اسم المستخدم
 * @param string $password كلمة المرور
 * @return bool
 */
function authenticateUser($pdo, $username, $password) {
    $stmt = $pdo->prepare("
        SELECT id, username, password, role_id, first_name, last_name, is_active 
        FROM users 
        WHERE username = ? OR email = ?
    ");
    $stmt->execute([$username, $username]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($user && $user['is_active'] == 1 && verifyPassword($password, $user['password'])) {
        $_SESSION['user_id'] = $user['id'];
        $_SESSION['username'] = $user['username'];
        $_SESSION['role_id'] = $user['role_id'];
        $_SESSION['full_name'] = $user['first_name'] . ' ' . $user['last_name'];
        return true;
    }
    
    return false;
}

/**
 * تسجيل خروج المستخدم
 */
function logoutUser() {
    $_SESSION = array();
    if (ini_get("session.use_cookies")) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params["path"], $params["domain"],
            $params["secure"], $params["httponly"]
        );
    }
    session_destroy();
}

/**
 * الحصول على معلومات العيادة
 * @param PDO $pdo اتصال قاعدة البيانات
 * @return array
 */


/**
 * الحصول على معلومات العيادة (مع التخزين المؤقت)
 * @param PDO $pdo
 * @return array
 */
function getClinicInfo($pdo) {
    $cacheKey = 'clinic_info';
    $cached = QueryCache::get($cacheKey, 60);
    if ($cached !== null) return $cached;

    $clinic_info = [
        'name' => 'Be Center',
        'name_ar' => 'مركز بي للتجميل و طب الاسنان',
        'address' => 'شارع الحرية - إدلب - سوريا',
        'phone' => '0211234567'
    ];

    try {
        $stmt = $pdo->query("SELECT setting_key, setting_value FROM system_settings WHERE setting_key IN ('system_name_ar', 'clinic_name', 'clinic_name_ar', 'clinic_address', 'clinic_phone')");
        $dbVals = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $dbVals[$row['setting_key']] = $row['setting_value'];
        }
        if (isset($dbVals['system_name_ar']) && $dbVals['system_name_ar'] !== '') {
            $clinic_info['name_ar'] = $dbVals['system_name_ar'];
        } elseif (isset($dbVals['clinic_name_ar']) && $dbVals['clinic_name_ar'] !== '') {
            $clinic_info['name_ar'] = $dbVals['clinic_name_ar'];
        }
        if (isset($dbVals['clinic_name']) && $dbVals['clinic_name'] !== '') {
            $clinic_info['name'] = $dbVals['clinic_name'];
        }
        if (isset($dbVals['clinic_address']) && $dbVals['clinic_address'] !== '') {
            $clinic_info['address'] = $dbVals['clinic_address'];
        }
        if (isset($dbVals['clinic_phone']) && $dbVals['clinic_phone'] !== '') {
            $clinic_info['phone'] = $dbVals['clinic_phone'];
        }
    } catch (Exception $e) {
        error_log("Error fetching clinic info: " . $e->getMessage());
    }

    QueryCache::set($cacheKey, $clinic_info);
    return $clinic_info;
}

/**
 * إرجاع بادئة الترحيب الزمنية حسب وقت الإرسال.
 * الصباح (حتى 11:59) -> صباح الخير، المساء (12:00 - 20:59) -> مساء الخير، الليل (21:00+) -> ليلة سعيدة
 * @return string
 */
function getTimeGreeting() {
    $h = (int)date('G');
    if ($h >= 21) {
        return 'ليلة سعيدة';
    }
    if ($h < 12) {
        return 'صباح الخير';
    }
    return 'مساء الخير';
}

/**
 * الاسم المعروض للعيادة — يُعرَّف مرة واحدة (CLINIC_DISPLAY_NAME) ويُقرأ من
 * system_name_ar في جدول system_settings، وأي تعديل لاحق للاسم من لوحة
 * الإعدادات ينعكس تلقائياً على كافة الرسائل.
 * الاستخدام: getClinicDisplayName()
 */
if (!defined('CLINIC_DISPLAY_NAME')) {
    $__clinicDisplay = function_exists('getSystemSetting') ? getSystemSetting('system_name_ar', 'general', 'مركز بي للتجميل و طب الاسنان') : null;
    define('CLINIC_DISPLAY_NAME', ($__clinicDisplay ?: 'مركز بي للتجميل و طب الاسنان'));
}

/**
 * إرجاع اسم العيادة كما هو معرّف في إعدادات النظام (system_name_ar).
 * يُستخدم في كافة رسائل البوت والتذكيرات لتوحيد الاسم مع لوحة الإعدادات،
 * بحيث أي تعديل لاحق للاسم من نظام الإعدادات ينعكس على كل الرسائل تلقائياً.
 * @return string
 */
function getClinicDisplayName() {
    static $name = null;
    if ($name === null) {
        $name = getSystemSetting('clinic_name_ar', null, '');
        if (empty($name)) {
            $name = getSystemSetting('system_name_ar', null, '');
        }
        if (empty($name)) {
            $name = 'نظام العيادات الموحد';
        }
    }
    return $name;
}

/**
 * تحويل role_key إلى مجموعة أدوار موحّدة (غير حساس لحالة الحروف).
 * النتيجة: ADMIN, ACCOUNTANT, RECEPTIONIST, MEDICAL, PATIENT, EMPLOYEE
 */
function mmcRoleKeyGroup($roleKey) {
    $key = strtolower(trim((string)$roleKey));
    if (in_array($key, ['super_admin', 'superadmin', 'admin'], true)) return 'ADMIN';
    if (in_array($key, ['accountant', 'accounting', 'finance'], true)) return 'ACCOUNTANT';
    if (in_array($key, ['receptionist', 'reception'], true)) return 'RECEPTIONIST';
    if (in_array($key, ['doctor', 'physician', 'nurse', 'technician', 'lab_tech', 'labtech', 'medical'], true)) return 'MEDICAL';
    if ($key === 'patient') return 'PATIENT';
    return 'EMPLOYEE';
}

/**
 * تحويل employee_type إلى المجموعة الموحّدة نفسها.
 */
function mmcEmployeeTypeGroup($employeeType) {
    $type = strtoupper(trim((string)$employeeType));
    if (in_array($type, ['ADMIN', 'SUPER_ADMIN'], true)) return 'ADMIN';
    if ($type === 'ACCOUNTANT') return 'ACCOUNTANT';
    if (in_array($type, ['DOCTOR', 'NURSE', 'TECHNICIAN', 'LAB_TECH'], true)) return 'MEDICAL';
    return 'EMPLOYEE';
}

/**
 * أولوية الدمج بين مصدري الدور (role_key و employee_type).
 */
function mmcRoleGroupRank($group) {
    $ranks = [
        'PATIENT' => 1, 'EMPLOYEE' => 1, 'RECEPTIONIST' => 1,
        'MEDICAL' => 2, 'ACCOUNTANT' => 3, 'ADMIN' => 4,
    ];
    return $ranks[$group] ?? 0;
}

/**
 * المصدر الموحّد للدور: role_key (صلاحيات النظام) + employee_type (نوع الموظف).
 * يُعاد أعلى دور متاح حتى لا يفقد الموظف صلاحيته إن اختلف المصدران.
 * النتيجة: PATIENT, MEDICAL, ACCOUNTANT, ADMIN, EMPLOYEE
 */
function mmcResolveRole($type, $employeeType = null, $roleKey = null) {
    if (($type ?: '') === 'PATIENT' || mmcRoleKeyGroup($roleKey) === 'PATIENT') return 'PATIENT';

    $groups = [];
    if (trim((string)$roleKey) !== '') $groups[] = mmcRoleKeyGroup($roleKey);
    if (trim((string)$employeeType) !== '') $groups[] = mmcEmployeeTypeGroup($employeeType);
    if (empty($groups)) return 'EMPLOYEE';

    usort($groups, static function ($a, $b) {
        return mmcRoleGroupRank($b) <=> mmcRoleGroupRank($a);
    });
    $role = $groups[0];
    return $role === 'RECEPTIONIST' ? 'EMPLOYEE' : $role;
}

/**
 * الأدوار المسموح لها بالأوامر الحساسة في بوت تليجرام.
 * null يعني أن الأمر لا يحتاج قيداً إضافياً (يتحقق منه معالجه).
 */
function mmcTelegramCallbackRoles($callbackData) {
    $finance = ['ACCOUNTANT'];
    $financeSummary = ['ACCOUNTANT', 'ADMIN'];
    $periodReports = ['PATIENT', 'MEDICAL', 'EMPLOYEE', 'ACCOUNTANT', 'ADMIN'];
    $staffReports = ['MEDICAL', 'EMPLOYEE', 'ACCOUNTANT', 'ADMIN'];

    $map = [
        'acc_menu' => $financeSummary,
        'fin_today' => $financeSummary,
        'fin_yesterday' => $financeSummary,
        'fin_week' => $financeSummary,
        'fin_month' => $financeSummary,
        'rev_daily' => $finance,
        'rev_weekly' => $finance,
        'rev_monthly' => $finance,
        'rev_custom' => $finance,
        'rev_receipts' => $finance,
        'exp_daily' => $finance,
        'exp_weekly' => $finance,
        'exp_monthly' => $finance,
        'exp_custom' => $finance,
        'exp_receipts' => $finance,
        'appt_today' => $periodReports,
        'appt_yesterday' => $periodReports,
        'appt_tomorrow' => $periodReports,
        'appt_week' => $periodReports,
        'appt_month' => $periodReports,
        'appt_lastmonth' => $periodReports,
        'appt_range' => $periodReports,
        'kashf_today' => $staffReports,
        'kashf_yesterday' => $staffReports,
        'kashf_week' => $staffReports,
        'kashf_month' => $staffReports,
        'kashf_lastmonth' => $staffReports,
        'kashf_range' => $staffReports,
        'menu_appointments' => ['PATIENT'],
        'menu_account' => ['PATIENT'],
        'menu_book' => ['PATIENT'],
        'appt_menu' => ['PATIENT'],
    ];
    return $map[$callbackData] ?? null;
}

/**
 * فحص مركزي لصلاحية زر/أمر البوت قبل العرض وقبل التنفيذ.
 */
function mmcTelegramCallbackAllowed($callbackData, $role) {
    $allowed = mmcTelegramCallbackRoles($callbackData);
    if ($allowed === null) return true;
    return in_array($role, $allowed, true);
}

/**
 * الحصول على قيمة إعداد معين من جدول system_settings
 * @param string $setting_key مفتاح الإعداد
 * @param string|null $group مجموعة الإعدادات
 * @param mixed $default القيمة الافتراضية في حال عدم وجود الإعداد
 * @return mixed قيمة الإعداد أو القيمة الافتراضية
 */
function getSystemSetting($setting_key, $group = null, $default = null) {
    static $cache = null;
    if ($cache === null) {
        $cache = loadAllSystemSettings();
    }
    if (!array_key_exists($setting_key, $cache)) {
        return $default;
    }
    $entry = $cache[$setting_key];
    $value = $entry['value'];
    switch ($entry['type']) {
        case 'INTEGER':
            return (int)$value;
        case 'BOOLEAN':
            return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        case 'FLOAT':
            return (float)$value;
        case 'JSON':
            return json_decode($value, true);
        default:
            return $value;
    }
}

/**
 * تحميل كل إعدادات النظام النشطة مرة واحدة (مع كاش ملفّي عبر QueryCache)
 * بدل الاستعلام عن الإعداد في كل طلب/موضع.
 */
function loadAllSystemSettings() {
    global $pdo;
    $key = 'system_settings_all_v1';
    if (class_exists('QueryCache')) {
        $cached = QueryCache::get($key, 600);
        if (is_array($cached)) {
            return $cached;
        }
    }
    $out = [];
    if ($pdo) {
        try {
            $stmt = $pdo->query("SELECT setting_key, setting_value, data_type FROM system_settings WHERE is_active = 1");
            while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $out[$r['setting_key']] = [
                    'value' => $r['setting_value'],
                    'type'  => $r['data_type'] ?? 'STRING',
                ];
            }
        } catch (Exception $e) {
            error_log("Error loading system settings: " . $e->getMessage());
        }
    }
    if (class_exists('QueryCache')) {
        QueryCache::set($key, $out, 600);
    }
    return $out;
}

/**
 * إبطال كاش إعدادات النظام — يُستدعى بعد حفظ/تعديل أي إعداد.
 */
function clearSystemSettingsCache() {
    if (class_exists('QueryCache')) {
        QueryCache::forget('system_settings_all_v1');
    }
}

/**
 * حذف ناعم لسجل (يضبط deleted_at و deleted_by).
 * @param PDO $pdo
 * @param string $table اسم الجدول (يُنقّى من المدخلات)
 * @param int|string $id قيمة المفتاح الأساسي
 * @param string $pk اسم المفتاح الأساسي
 * @param int|null $userId معرّف المستخدم الحذوف
 */
function softDelete($pdo, $table, $id, $pk = 'id', $userId = null) {
    $table = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
    $pk = preg_replace('/[^a-zA-Z0-9_]/', '', $pk);
    $pdo->prepare("UPDATE `$table` SET deleted_at = NOW(), deleted_by = ? WHERE `$pk` = ? AND deleted_at IS NULL")
        ->execute([$userId, $id]);
}

/**
 * جزء شرط SQL لاستبعاد السجلات المحذوفة ناعمًا.
 * @param string $alias اسم مستعار للجدول (اختياري)
 */
function notDeleted($alias = '') {
    $col = ($alias !== '' ? "`" . preg_replace('/[^a-zA-Z0-9_]/', '', $alias) . "`." : '') . 'deleted_at IS NULL';
    return $col;
}

/**
 * الحصول على قائمة الخدمات
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param bool $activeOnly عرض النشطة فقط
 * @return array
 */
function getServices($pdo, $activeOnly = true) {
    $sql = "SELECT id, service_name, service_name_ar, price, currency, description_ar, is_active, procedure_duration 
            FROM services";
    if ($activeOnly) {
        $sql .= " WHERE is_active = 1";
    }
    $sql .= " ORDER BY service_name_ar";
    
    return fetchAll($pdo, $sql);
}

/**
 * إنشاء سجل عمولة للطبيب تلقائياً عند إصدار فاتورة
 * @param PDO $pdo
 * @param int $invoiceId معرف الفاتورة
 * @param int $visitId معرف الزيارة (اختياري)
 * @return bool
 */
function createDoctorRevenue($pdo, $invoiceId, $visitId = null) {
    try {
        $stmt = $pdo->prepare("
            SELECT i.*, v.doctor_id, v.patient_id,
                   COALESCE(e.commission_rate, 0) as commission_rate,
                   UPPER(COALESCE(e.commission_type, 'REVENUE')) as commission_type
            FROM invoices i
            LEFT JOIN patient_visits v ON i.visit_id = v.id
            LEFT JOIN employees e ON v.doctor_id = e.id
            WHERE i.id = ? AND i.deleted_at IS NULL
        ");
        $stmt->execute([$invoiceId]);
        $data = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$data || empty($data['doctor_id'])) return false;

        $doctorId = (int)$data['doctor_id'];
        $patientId = (int)$data['patient_id'];
        $totalAmount = (float)$data['total_amount'];
        $paidAmount = (float)($data['paid_amount'] ?? 0);
        $commissionRate = (float)$data['commission_rate'];
        $commissionType = $data['commission_type'] ?: 'REVENUE';

        // اقتطاع قيمة المواد المستهلكة أولًا قبل احتساب العمولة
        $matStmt = $pdo->prepare("
            SELECT COALESCE(SUM(total_price), 0) as mat,
                   COALESCE(SUM(cost_price * quantity), 0) as cost
            FROM material_sales WHERE invoice_id = ?
        ");
        $matStmt->execute([$invoiceId]);
        $mat = $matStmt->fetch(PDO::FETCH_ASSOC);
        $materialsTotal = (float)($mat['mat'] ?? 0);
        $materialsCost = (float)($mat['cost'] ?? 0);

        $netTotal = max(0, $totalAmount - $materialsTotal);
        // نصيب المواد من المحصل تناسبيًا
        $materialsCollected = $totalAmount > 0 ? $materialsTotal * ($paidAmount / $totalAmount) : 0;
        $netCollected = max(0, $paidAmount - $materialsCollected);

        // الأساس حسب نوع النسبة (من المجموع / من المحصل / الربح / الإجراء)
        switch ($commissionType) {
            case 'COLLECTED':
                $base = $netCollected;
                break;
            case 'PROFIT':
                $base = max(0, $netTotal - $materialsCost);
                break;
            case 'PROCEDURE':
            case 'REVENUE':
            default:
                $base = $netTotal;
                break;
        }

        $commissionAmount = $base * ($commissionRate / 100);

        $stmt = $pdo->prepare("
            INSERT INTO doctor_revenues 
            (doctor_id, revenue_date, source_type, source_id, patient_id, 
             total_amount, collected_amount, commission_rate, commission_amount, 
             is_paid, created_at, created_by)
            VALUES (?, CURDATE(), 'INVOICE', ?, ?, ?, ?, ?, ?, 0, NOW(), ?)
            ON DUPLICATE KEY UPDATE 
                total_amount = VALUES(total_amount),
                collected_amount = VALUES(collected_amount),
                commission_amount = VALUES(commission_amount),
                updated_at = NOW()
        ");
        $stmt->execute([$doctorId, $invoiceId, $patientId, $base, $netCollected, $commissionRate, $commissionAmount, $_SESSION['user_id'] ?? 0]);

        return true;
    } catch (Exception $e) {
        error_log("Error creating doctor revenue: " . $e->getMessage());
        return false;
    }
}

/**
 * إرسال إشعار للطبيب عند إلغاء فاتورة
 */
function notifyDoctorInvoiceCancelled($pdo, $invoiceId, $cancellationReason = '', $cancelledByName = '') {
    try {
        // جلب بيانات الفاتورة مع الطبيب والمريض
        $stmt = $pdo->prepare("
            SELECT i.invoice_number, i.notes as invoice_notes,
                   CONCAT_WS(' ', p.first_name, NULLIF(p.father_name,''), p.last_name) as patient_name,
                   p.patient_number,
                   doc.id as doctor_id,
                   CONCAT_WS(' ', doc.first_name, NULLIF(doc.father_name,''), doc.last_name) as doctor_name
            FROM invoices i
            JOIN patients p ON i.patient_id = p.id
            LEFT JOIN patient_visits pv ON i.visit_id = pv.id
            LEFT JOIN employees doc ON pv.doctor_id = doc.id
            WHERE i.id = ?
        ");
        $stmt->execute([$invoiceId]);
        $data = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$data || !$data['doctor_id']) {
            return;
        }
        
        $invoiceNumber = $data['invoice_number'];
        $patientName = trim($data['patient_name']);
        $patientNumber = $data['patient_number'];
        $doctorId = $data['doctor_id'];
        
        // بناء نص الإشعار
        $subject = "إلغاء فاتورة - {$invoiceNumber}";
        $message = "تم إلغاء الفاتورة رقم: {$invoiceNumber}\n";
        $message .= "المريض: {$patientName} ({$patientNumber})\n";
        if (!empty($cancellationReason)) {
            $message .= "سبب الإلغاء: {$cancellationReason}\n";
        }
        if (!empty($cancelledByName)) {
            $message .= "تم الإلغاء بواسطة: {$cancelledByName}\n";
        }
        $message .= "التاريخ: " . date('Y-m-d H:i:s') . "\n";
        if (!empty($data['invoice_notes'])) {
            $message .= "ملاحظات الفاتورة: {$data['invoice_notes']}\n";
        }
        
        // 1. إشعار داخل التطبيق (conversation/messages)
        $senderUserId = $_SESSION['user_id'] ?? 1;
        $stmt = $pdo->prepare("SELECT id FROM users WHERE employee_id = ? LIMIT 1");
        $stmt->execute([$doctorId]);
        $doctorUser = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($doctorUser) {
            notifyDoctor($pdo, $senderUserId, $doctorUser['id'], $subject, $message);
        }
        
        // 2. إشعار تليجرام
        $stmt = $pdo->prepare("SELECT telegram_chat_id FROM employees WHERE id = ? AND telegram_chat_id IS NOT NULL AND telegram_chat_id != ''");
        $stmt->execute([$doctorId]);
        $emp = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($emp && !empty($emp['telegram_chat_id'])) {
            if (class_exists('TelegramNotifier')) {
                $telegram = new TelegramNotifier($pdo);
                $telegram->sendToEmployee($doctorId, "<b>🚫 {$subject}</b>\n\n" . nl2br(htmlspecialchars($message)));
            }
        }
        
        // 3. تسجيل في doctor_notifications
        $stmt = $pdo->prepare("
            INSERT INTO doctor_notifications (doctor_id, notification_type, title, message, created_at) 
            VALUES (?, 'INVOICE_CANCELLED', ?, ?, NOW())
        ");
        $stmt->execute([$doctorId, $subject, $message]);
        
        // 4. تسجيل في doctor_revenues كإلغاء (للظهور في كشف الحساب)
        $stmt = $pdo->prepare("
            INSERT INTO doctor_revenues (doctor_id, patient_id, revenue_date, source_type, source_id, total_amount, collected_amount, commission_rate, commission_amount, notes, created_by, created_at)
            SELECT doc.id, i.patient_id, CURDATE(), 'INVOICE_CANCELLED', i.id, i.total_amount, 0, 0, 0, ?, ?, NOW()
            FROM invoices i
            JOIN patient_visits pv ON i.visit_id = pv.id
            JOIN employees doc ON pv.doctor_id = doc.id
            WHERE i.id = ? AND doc.id IS NOT NULL
        ");
        $cancelNote = "فاتورة ملغاة: {$invoiceNumber} | المريض: {$patientName} | السبب: {$cancellationReason} | بواسطة: {$cancelledByName}";
        $stmt->execute([$cancelNote, $_SESSION['user_id'] ?? 1, $invoiceId]);
        
    } catch (Exception $e) {
        error_log("Error notifying doctor for cancelled invoice $invoiceId: " . $e->getMessage());
    }
}

function getPatientFiles($pdo, $patientId, $limit = 25) {
    try {
        $stmt = $pdo->prepare("
            SELECT pf.*, u.full_name as uploaded_by_name
            FROM patient_files pf
            LEFT JOIN users u ON pf.uploaded_by = u.id
            WHERE pf.patient_id = ? AND pf.deleted_at IS NULL
            ORDER BY pf.upload_date DESC
            LIMIT ?
        ");
        $stmt->execute([$patientId, $limit]);
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Error getting patient files: " . $e->getMessage());
        return [];
    }
}

function getServicesByDepartmentForVisit($departmentId) {
    global $pdo;
    
    try {
        $stmt = $pdo->prepare("
            SELECT id, service_name_ar, price, currency, is_active 
            FROM services 
            WHERE department_id = ? AND is_active = 1 
            ORDER BY service_name_ar
        ");
        $stmt->execute([$departmentId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        error_log("Error getting services by department: " . $e->getMessage());
        return [];
    }
}


// ==================== دوال الفواتير ====================

/**
 * إنشاء رقم فاتورة/سند فريد بالنموذج السنوي 6 خانات (PREFIX-YYYY-NNNNNN)
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param string $table اسم الجدول ('invoices' أو 'receipts' أو 'receivables')
 * @param string $prefix بادئة الرقم (INV / RCP / ADV / ExADV / EXC / REF)
 * @return string رقم الفاتورة أو السند
 */
function generateInvoiceNumber($pdo, $table = 'invoices', $prefix = 'INV') {
    $year = date('Y');

    // إعدادات الترقيم من «الإعدادات المالية» — الافتراضي: PREFIX-YYYY-NNNNNN
    $segment = (string)getSystemSetting('numbering_segment_' . $prefix, null, $year);
    $segment = preg_replace('/[^A-Za-z0-9_-]/', '', $segment);
    if ($segment === '') $segment = $year;
    $startFrom = max(1, (int)getSystemSetting('numbering_start_' . $prefix, null, 1));
    $pad = (int)getSystemSetting('numbering_pad_' . $prefix, null, 6);
    if ($pad < 1 || $pad > 12) $pad = 6;

    $sequence_key = $prefix . '_' . $table;

    static $seq_initialized = false;

    try {
        // تهيئة جدول التسلسل مرة واحدة فقط لكل طلب (تجنب DDL متكرر قد يتعارض على الخوادم المشتركة)
        if (!$seq_initialized) {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS invoice_number_sequence (
                    id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    table_name VARCHAR(100) NOT NULL,
                    year YEAR NOT NULL,
                    last_number INT NOT NULL DEFAULT 0,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    UNIQUE KEY unique_table_year (table_name, year)
                ) ENGINE=InnoDB
            ");
            // التأكد من وجود المفتاح الفريد (إن أُنشئ الجدول قبل إضافته)
            $keyChk = $pdo->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE table_schema = DATABASE() AND table_name = 'invoice_number_sequence' AND index_name = 'unique_table_year'");
            $keyChk->execute();
            if ((int)$keyChk->fetchColumn() === 0) {
                try {
                    $pdo->exec("ALTER TABLE invoice_number_sequence ADD UNIQUE KEY unique_table_year (table_name, year)");
                } catch (PDOException $e) {
                    // المفتاح قد يكون أُضيف للتو من طلب متزامن - تجاهل
                }
            }
            $seq_initialized = true;
        }

        // حجز الرقم التالي في بيان ذرّي واحد — لا سباق ولا تبادل أرقام بين الطلبات.
        // 1) INSERT IGNORE يضمن وجود صف العدّاد بقيمة 0 (ولا نقرأ AUTO_INCREMENT).
        // 2) UPSERT ذرّي: إمّا ينشئ الصف بـ 1، أو يزيد الصف الموجود ويعيد القيمة
        //    الجديدة عبر LAST_INSERT_ID() داخل نفس البيان، فيحجز كل طلب رقمه.
        // سبب تجنّب lastInsertId() مباشرة بعد INSERT جديد: MySQL يضبط AUTO_INCREMENT
        // فوق قيمة التعبير فيعيد رقمًا ضخمًا (مثل 008120) بدل 000001.
        $pdo->prepare("
            INSERT IGNORE INTO invoice_number_sequence (table_name, year, last_number)
            VALUES (?, ?, 0)
        ")->execute([$sequence_key, $year]);

        // ضبط العدّاد ليبدأ من الرقم المُعدّ إعداداً (لا نُرجعه للخلف أبداً)
        if ($startFrom > 1) {
            $pdo->prepare("UPDATE invoice_number_sequence SET last_number = GREATEST(last_number, ?) WHERE table_name = ? AND year = ?")
                ->execute([$startFrom - 1, $sequence_key, $year]);
        }

        $pdo->prepare("
            INSERT INTO invoice_number_sequence (table_name, year, last_number)
            VALUES (?, ?, LAST_INSERT_ID(1))
            ON DUPLICATE KEY UPDATE last_number = LAST_INSERT_ID(last_number + 1)
        ")->execute([$sequence_key, $year]);

        $sequence_number = (int)$pdo->lastInsertId();
        if ($sequence_number < 1) {
            throw new PDOException('invoice_number_sequence: تعذّر حجز رقم تسلسلي');
        }

        return "{$prefix}-{$segment}-" . str_pad($sequence_number, $pad, '0', STR_PAD_LEFT);
    } catch (PDOException $e) {
        error_log("Error generating invoice number: " . $e->getMessage());
    }

    // Fallback آمن: MAX فعلي + 1 مع مزامنة العدّاد (لا أرقام عشوائية إطلاقاً)
    try {
        $actual_table = ($table === 'invoices') ? 'invoices' : 'receivables';
        $column = ($table === 'invoices') ? 'invoice_number' : 'receipt_number';
        $like_pattern = "{$prefix}-{$segment}-%";
        // أرقام ADV تُخزَّن في advance_number وExADV في receipt_number - يجب فحص العمودين
        $check_advance_column = ($table === 'receipts' && in_array($prefix, ['ADV', 'ExADV'], true));

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $stmt = $pdo->prepare("
                SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX({$column}, '-', -1) AS UNSIGNED)), 0) as max_seq
                FROM {$actual_table}
                WHERE {$column} LIKE ?
            ");
            $stmt->execute([$like_pattern]);
            $max_seq = (int)$stmt->fetch(PDO::FETCH_ASSOC)['max_seq'];
            if ($check_advance_column) {
                $stmt2 = $pdo->prepare("SELECT COALESCE(MAX(CAST(SUBSTRING_INDEX(advance_number, '-', -1) AS UNSIGNED)), 0) AS max_seq2 FROM receivables WHERE advance_number LIKE ?");
                $stmt2->execute([$like_pattern]);
                $max_seq = max($max_seq, (int)$stmt2->fetch(PDO::FETCH_ASSOC)['max_seq2']);
            }
            $next_seq = $max_seq + 1;
            $candidate = "{$prefix}-{$segment}-" . str_pad($next_seq, $pad, '0', STR_PAD_LEFT);

            // تحقق عدم التكرار (المفتاح الفريد يمنعه أصلاً)
            $chkSql = "SELECT 1 FROM {$actual_table} WHERE {$column} = ?";
            $chkArgs = [$candidate];
            if ($check_advance_column) {
                $chkSql .= " OR advance_number = ?";
                $chkArgs[] = $candidate;
            }
            $chk = $pdo->prepare($chkSql);
            $chk->execute($chkArgs);
            if (!$chk->fetch()) {
                // مزامنة جدول التسلسل مع القيمة الفعلية
                $seq_key = $prefix . '_' . $table;
                $pdo->prepare("
                    INSERT INTO invoice_number_sequence (table_name, year, last_number)
                    VALUES (?, ?, ?)
                    ON DUPLICATE KEY UPDATE last_number = ?
                ")->execute([$seq_key, (int)$year, $next_seq, $next_seq]);
                return $candidate;
            }
            // رقم محجوز (نادر جداً): حدّث العدّاد وأعد المحاولة
            $pdo->prepare("UPDATE invoice_number_sequence SET last_number = ? WHERE table_name = ? AND year = ?")
                ->execute([$next_seq, $seq_key, (int)$year]);
        }
    } catch (PDOException $e2) {
        error_log("Fallback also failed: " . $e2->getMessage());
    }

    // الملاذ الأخير: فشل صريح بدل رقم عشوائي يخرّب التسلسل
    throw new RuntimeException("تعذّر توليد رقم {$prefix}: فشل الاتصال بقاعدة البيانات");
}

/**
 * تجهيز فلتر نطاق أرقام السندات (PREFIX-YYYY-NNNNNN).
 * يقبل الصيغة الكاملة أو الخانات المتسلسلة وحدها (تُفترض للسنة الحالية والبادئة RCP).
 *
 * @return array active, sequential, prefix, year, pad, from_seq, to_seq, where, params, error
 */
if (!function_exists('receiptNumberRangeFilter')) {
    function receiptNumberRangeFilter($rawFrom, $rawTo, $defaultYear = null) {
        $defaultYear = (int)($defaultYear ?: date('Y'));
        $result = [
            'active' => false,
            'sequential' => false,
            'prefix' => 'RCP',
            'year' => $defaultYear,
            'pad' => 6,
            'from_seq' => null,
            'to_seq' => null,
            'where' => '',
            'params' => [],
            'error' => '',
            'from_raw' => trim((string)$rawFrom),
            'to_raw' => trim((string)$rawTo),
        ];

        if ($result['from_raw'] === '' && $result['to_raw'] === '') {
            return $result;
        }

        $parseOne = function ($value) use ($result) {
            $s = strtoupper(trim((string)$value));
            $s = str_replace([' ', '_'], '-', $s);
            $s = preg_replace('/-+/', '-', trim($s, '-'));
            if ($s === '') return null;
            if (preg_match('/^([A-Z]{1,10})-(\d{4})-(\d{1,12})$/', $s, $m)) {
                return [
                    'prefix' => $m[1],
                    'year' => (int)$m[2],
                    'seq' => (int)$m[3],
                    'pad' => strlen($m[3]),
                    'explicit' => true,
                ];
            }
            if (preg_match('/^\d{1,12}$/', $s)) {
                return [
                    'prefix' => $result['prefix'],
                    'year' => $result['year'],
                    'seq' => (int)$s,
                    'pad' => max(strlen($s), 6),
                    'explicit' => false,
                ];
            }
            return false;
        };

        $from = $result['from_raw'] !== '' ? $parseOne($result['from_raw']) : null;
        $to   = $result['to_raw']   !== '' ? $parseOne($result['to_raw'])   : null;

        if ($from === false || $to === false) {
            $result['error'] = 'صيغة رقم السند غير صحيحة — استخدم مثلاً RCP-2026-000123 أو الرقم المتسلسل فقط.';
            return $result;
        }

        // البادئة والسنة والطول تؤخذ من الصيغة الصريحة إن وُجدت، وإلا من الافتراض
        foreach ([$from, $to] as $p) {
            if ($p && $p['explicit']) {
                $result['prefix'] = $p['prefix'];
                $result['year'] = $p['year'];
                $result['pad'] = $p['pad'];
                break;
            }
        }

        $result['active'] = true;

        if ($from && $to && $from['prefix'] === $to['prefix'] && $from['year'] === $to['year']) {
            $result['sequential'] = true;
            $result['from_seq'] = min($from['seq'], $to['seq']);
            $result['to_seq'] = max($from['seq'], $to['seq']);
            $result['where'] = "r.receipt_number LIKE ? AND CAST(SUBSTRING_INDEX(r.receipt_number, '-', -1) AS UNSIGNED) BETWEEN ? AND ?";
            $result['params'] = [$result['prefix'] . '-' . $result['year'] . '-%', $result['from_seq'], $result['to_seq']];
        } elseif ($from && $to) {
            // بادئة أو سنة مختلفة: مقارنة نصية فقط بلا صفوف «مفقود»
            $result['where'] = "r.receipt_number BETWEEN ? AND ?";
            $result['params'] = [$result['from_raw'], $result['to_raw']];
        } elseif ($from) {
            $result['from_seq'] = $from['seq'];
            $result['where'] = "r.receipt_number LIKE ? AND CAST(SUBSTRING_INDEX(r.receipt_number, '-', -1) AS UNSIGNED) >= ?";
            $result['params'] = [$from['prefix'] . '-' . $from['year'] . '-%', $from['seq']];
        } else {
            $result['to_seq'] = $to['seq'];
            $result['where'] = "r.receipt_number LIKE ? AND CAST(SUBSTRING_INDEX(r.receipt_number, '-', -1) AS UNSIGNED) <= ?";
            $result['params'] = [$to['prefix'] . '-' . $to['year'] . '-%', $to['seq']];
        }

        return $result;
    }
}

/**
 * هل السند مغلق للتعديل بعد الطباعة؟ (مدير النظام فقط يستطيع تعديله)
 */
if (!function_exists('receiptLockedByPrint')) {
    function receiptLockedByPrint($receipt) {
        return !empty($receipt['printed_at']) && !isAdminUser();
    }
}

/**
 * أسماء حقول السند بالعربية — تُستخدم في سجل التعديلات
 */
if (!function_exists('receiptFieldLabel')) {
    function receiptFieldLabel($field) {
        $labels = [
            'receipt_number' => 'رقم السند', 'invoice_id' => 'معرف الفاتورة',
            'invoice_number' => 'رقم الفاتورة', 'patient_id' => 'معرف المريض',
            'amount_paid' => 'المبلغ المدفوع', 'paid_currency' => 'العملة',
            'amount_in_usd' => 'المعادل USD', 'amount_in_invoice_currency' => 'المعادل بعملة الفاتورة',
            'exchange_rate' => 'سعر الصرف', 'method_id' => 'طريقة القبض',
            'payment_date' => 'تاريخ القبض', 'reference_number' => 'الرقم المرجعي',
            'notes' => 'الملاحظات', 'is_fully_paid' => 'حالة السداد',
            'status' => 'الحالة', 'transaction_type' => 'نوع المعاملة',
            'target_currency' => 'العملة المستهدفة', 'advance_number' => 'رقم قبضة الأصلية',
            'deleted_at' => 'تاريخ الحذف', 'deleted_by' => 'حذف بواسطة',
            'old_amount' => 'المبلغ القديم', 'new_amount' => 'المبلغ الجديد',
            'old_currency' => 'العملة القديمة', 'new_currency' => 'العملة الجديدة',
            'old_invoice_id' => 'الفاتورة القديمة', 'new_invoice_id' => 'الفاتورة الجديدة',
            'via' => 'المصدر', 'printed_at' => 'تاريخ الطباعة', 'printed_by' => 'تمت الطباعة بواسطة',
        ];
        return $labels[$field] ?? $field;
    }
}

/**
 * مقارنة قيم قبل/بعد التعديل وإرجاع ما يصلح لـ logAudit
 */
if (!function_exists('receiptChangedFields')) {
    function receiptChangedFields(array $old, array $new) {
        $oldOut = [];
        $newOut = [];
        foreach ($new as $k => $v) {
            $ov = $old[$k] ?? null;
            if ((string)$ov === (string)$v) continue;
            $oldOut[$k] = $ov;
            $newOut[$k] = $v;
        }
        return [$oldOut, $newOut];
    }
}

/**
 * سجل تدقيق السند: الإنشاء، تعديل الحقول، الطباعة، الحذف...
 * @return array كل عنصر: at / action / action_label / by / changes[]
 */
if (!function_exists('receiptAuditTrail')) {
    function receiptAuditTrail($pdo, $receiptId) {
        $out = [];
        try {
            $colsStmt = $pdo->query("SHOW COLUMNS FROM audit_logs");
            $cols = array_column($colsStmt->fetchAll(PDO::FETCH_ASSOC), 'Field');
            $oldCol = in_array('old_data', $cols, true) ? 'old_data' : 'old_values';
            $newCol = in_array('new_data', $cols, true) ? 'new_data' : 'new_values';

            $stmt = $pdo->prepare("
                SELECT al.id, al.action, al.created_at, al.user_id, u.full_name,
                       al.$oldCol AS old_payload, al.$newCol AS new_payload
                FROM audit_logs al
                LEFT JOIN users u ON al.user_id = u.id
                WHERE al.table_name = 'receivables' AND al.record_id = ?
                ORDER BY al.created_at ASC, al.id ASC
            ");
            $stmt->execute([(int)$receiptId]);

            $labels = [
                'INSERT' => 'إنشاء', 'CREATE' => 'إنشاء', 'UPDATE' => 'تعديل',
                'DELETE' => 'حذف', 'CANCEL' => 'إلغاء', 'PRINT' => 'طباعة', 'VIEW' => 'عرض',
            ];

            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $old = json_decode((string)$r['old_payload'], true);
                $new = json_decode((string)$r['new_payload'], true);
                $old = is_array($old) ? $old : [];
                $new = is_array($new) ? $new : [];
                $changes = [];

                foreach ($new as $k => $v) {
                    if (array_key_exists($k, $old)) {
                        if ((string)$old[$k] === (string)$v) continue;
                        $changes[] = ['field' => $k, 'label' => receiptFieldLabel($k), 'old' => $old[$k], 'new' => $v];
                    } else {
                        $changes[] = ['field' => $k, 'label' => receiptFieldLabel($k), 'old' => null, 'new' => $v];
                    }
                }
                foreach ($old as $k => $v) {
                    if (!array_key_exists($k, $new)) {
                        $changes[] = ['field' => $k, 'label' => receiptFieldLabel($k), 'old' => $v, 'new' => null];
                    }
                }

                $out[] = [
                    'id' => (int)$r['id'],
                    'at' => $r['created_at'],
                    'action' => $r['action'],
                    'action_label' => $labels[$r['action']] ?? $r['action'],
                    'by' => $r['full_name'] ?: ((int)$r['user_id'] > 0 ? 'مستخدم محذوف (' . (int)$r['user_id'] . ')' : 'النظام'),
                    'changes' => $changes,
                ];
            }
        } catch (Throwable $e) {
            error_log('receiptAuditTrail: ' . $e->getMessage());
        }
        return $out;
    }
}

/**
 * الحصول على خدمات الزيارة مع الأسنان
 * @param int $visitId معرف الزيارة
 * @return array
 */
function getVisitServicesWithTeeth($visitId) {
    global $pdo;
    
    try {
        $hasProcedures = false;
        try {
            $pdo->query("SELECT 1 FROM visit_procedures LIMIT 1");
            $hasProcedures = true;
        } catch (Exception $e) {}
        
        $sql = "
            SELECT 
                vs.id as service_id,
                vs.visit_id,
                vs.service_id as service_id_original,
                vs.quantity,
                vs.js_tooth,
                COALESCE(NULLIF(vs.unit_price, 0), s.price) as unit_price,
                vs.total_price,
                vs.discount_percentage,
                vs.discount_amount,
                vs.final_price,
                vs.currency,
                vs.notes,
                vs.created_at,
                vs.updated_at,
                vs.created_by,
                vs.updated_by,
                s.service_name,
                s.service_name_ar,
                s.service_code,
                s.price as default_price,
                CASE 
                    WHEN vs.js_tooth IS NOT NULL AND vs.js_tooth != '' 
                    THEN CONCAT('<span class=\"tooth-badge badge bg-info me-1\">', REPLACE(vs.js_tooth, ';', '</span><span class=\"tooth-badge badge bg-info me-1\">'), '</span>')
                    ELSE '' 
                END as teeth_badges,
                'visit_services' as source
            FROM visit_services vs
            JOIN services s ON vs.service_id = s.id
            WHERE vs.visit_id = ?";
        
        if ($hasProcedures) {
            $sql .= "
            UNION ALL
            SELECT 
                vp.id as service_id,
                vp.visit_id,
                vp.service_id as service_id_original,
                vp.quantity,
                vp.tooth_number as js_tooth,
                COALESCE(NULLIF(vp.unit_price, 0), s.price) as unit_price,
                vp.total_price,
                vp.discount_percentage,
                vp.discount_amount,
                vp.final_price,
                vp.currency,
                vp.notes,
                vp.created_at,
                vp.updated_at,
                vp.created_by,
                vp.updated_by,
                s.service_name,
                s.service_name_ar,
                s.service_code,
                s.price as default_price,
                CASE 
                    WHEN vp.tooth_number IS NOT NULL AND vp.tooth_number != '' 
                    THEN CONCAT('<span class=\"tooth-badge badge bg-info me-1\">', vp.tooth_number, '</span>')
                    ELSE '' 
                END as teeth_badges,
                'visit_procedures' as source
            FROM visit_procedures vp
            JOIN services s ON vp.service_id = s.id
            WHERE vp.visit_id = ?";
        }
        
        $stmt = $pdo->prepare($sql);
        if ($hasProcedures) {
            $stmt->execute([$visitId, $visitId]);
        } else {
            $stmt->execute([$visitId]);
        }
        
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        error_log("Error getting visit services with teeth: " . $e->getMessage());
        return [];
    }
}

/**
 * الحصول على جميع الأسنان للعرض
 * @return array
 */
function getAllTeethForVisit() {
    global $pdo;
    
    try {
        $stmt = $pdo->query("
            SELECT id, fdi_code, name_ar, short_name_ar, tooth_type, arch, display_order 
            FROM teeth 
            WHERE is_active = 1 
            ORDER BY display_order
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        error_log("Error getting teeth: " . $e->getMessage());
        return [];
    }
}

/**
 * معرفات أقسام الأسنان (مصدر موحد — تُحدَّث من صفحة الأقسام عبر is_dental)
 * @return array
 */
function getDentalDepartmentIds() {
    global $pdo;
    try {
        $stmt = $pdo->query("SELECT id FROM departments WHERE is_dental = 1 AND is_active = 1 AND deleted_at IS NULL ORDER BY id");
        $ids = array_map('intval', array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'id'));
        return $ids !== [] ? $ids : [1];
    } catch (Exception $e) {
        error_log("Error getting dental departments: " . $e->getMessage());
        return [1];
    }
}

/**
 * هل القسم من أقسام الأسنان؟
 * @param mixed $departmentId
 * @return bool
 */
function isDentalDepartment($departmentId) {
    return in_array((int)$departmentId, getDentalDepartmentIds(), true);
}

/**
 * إرجاع استجابة JSON
 * @param array $data البيانات
 * @param int $status_code كود الحالة
 */
function jsonResponse($data, $status_code = 200) {
    http_response_code($status_code);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// ============================================================
// دوال المزامنة بين جدولي payments و receivables
// ============================================================

/**
 * الحصول على method_code من method_id
 */
function getPaymentMethodCode($pdo, $method_id) {
    if (!$method_id) return 'CASH';
    try {
        $stmt = $pdo->prepare("SELECT method_code FROM payment_methods WHERE id = ?");
        $stmt->execute([$method_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $row['method_code'] : 'CASH';
    } catch (PDOException $e) {
        error_log("Error getting payment method code: " . $e->getMessage());
        return 'CASH';
    }
}

/**
 * الحصول على method_id من method_code
 */
function getPaymentMethodId($pdo, $method_code) {
    if (!$method_code) return null;
    try {
        $stmt = $pdo->prepare("SELECT id FROM payment_methods WHERE method_code = ?");
        $stmt->execute([$method_code]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? (int)$row['id'] : null;
    } catch (PDOException $e) {
        error_log("Error getting payment method id: " . $e->getMessage());
        return null;
    }
}

/**
 * اشتقاق الطبيب/منفذ الإجراء من الفاتورة عبر مسارها: invoice → visit → doctor_id
 * القاعدة المحاسبية: كل سند قبض/توزيع يرتبط بطبيب الفاتورة،
 * أما الدفعات المقدمة (ADVANCE) وسندات الصرف (EXCHANGE_OUT) فبلا طبيب — المريض فقط.
 * @return int|null معرف الطبيب أو NULL إن لم توجد زيارة/طبيب
 */
function getInvoiceDoctorId($pdo, $invoiceId) {
    if (!$invoiceId) return null;
    try {
        $stmt = $pdo->prepare("
            SELECT pv.doctor_id
            FROM invoices i
            JOIN patient_visits pv ON i.visit_id = pv.id AND pv.deleted_at IS NULL
            WHERE i.id = ? AND i.deleted_at IS NULL AND pv.doctor_id IS NOT NULL
            LIMIT 1
        ");
        $stmt->execute([(int)$invoiceId]);
        $docId = $stmt->fetchColumn();
        return $docId ? (int)$docId : null;
    } catch (PDOException $e) {
        error_log("Error getting invoice doctor (invoice #{$invoiceId}): " . $e->getMessage());
        return null;
    }
}

/**
 * مزامنة سجل receivables مع جدول payments
 * تُستدعى بعد إضافة سجل جديد في receivables
 */
function syncReceivableToPayments($pdo, $receivable_id) {
    try {
        $stmt = $pdo->prepare("
            SELECT r.*, COALESCE(i.currency, r.paid_currency) as inv_currency
            FROM receivables r
            LEFT JOIN invoices i ON r.invoice_id = i.id
            WHERE r.id = ? AND r.deleted_at IS NULL
        ");
        $stmt->execute([$receivable_id]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$r) return false;

        // لا تتم مزامنة معاملات الصرف (EXCHANGE_OUT) ولا الدفعات تحت الحساب (ADVANCE) مع المدفوعات
        if (isset($r['transaction_type']) && in_array($r['transaction_type'], ['EXCHANGE_OUT', 'ADVANCE'])) return true;

        // التأكد من عدم وجود مزامنة سابقة
        if (!empty($r['payment_id'])) return true;

        $method_code = getPaymentMethodCode($pdo, $r['method_id']);
        $payment_number = 'SYNC-' . ($r['receipt_number'] ?? 'REC-' . $receivable_id);

        $stmt = $pdo->prepare("
            INSERT INTO payments (
                payment_number, payment_type_id, direction, source_type, source_id,
                amount, currency, exchange_rate, amount_in_base_currency,
                amount_in_invoice_currency, invoice_id, invoice_currency, invoice_number,
                payment_method, payment_date, receipt_number, reference_number,
                bank_name, check_number, check_date, status, notes, created_by, created_at,
                receivable_id
            ) VALUES (?, 1, 'INCOMING', 'PATIENT', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)
        ");
        $stmt->execute([
            $payment_number,
            $r['patient_id'],
            $r['amount_paid'],
            $r['paid_currency'],
            $r['exchange_rate'] ?: 1,
            $r['amount_in_usd'],
            $r['amount_in_usd'],
            $r['invoice_id'] ?: null,
            $r['inv_currency'],
            $r['invoice_number'] ?: null,
            $method_code,
            $r['payment_date'],
            $r['receipt_number'],
            $r['reference_number'] ?: null,
            $r['bank_name'] ?: null,
            $r['check_number'] ?: null,
            $r['check_date'] ?: null,
            $r['status'] ?: 'COMPLETED',
            $r['notes'] ?: null,
            $r['created_by'],
            $r['id']
        ]);

        $payment_id = $pdo->lastInsertId();

        // تحديث receivable بمعرف الدفعة
        $stmt = $pdo->prepare("UPDATE receivables SET payment_id = ? WHERE id = ?");
        $stmt->execute([$payment_id, $receivable_id]);

        return $payment_id;
    } catch (PDOException $e) {
        error_log("Error syncing receivable #{$receivable_id} to payments: " . $e->getMessage());
        return false;
    }
}

/**
 * اقتطاع رصيد الدفعات المقدمة (تحت الحساب) تلقائيًا عند إنشاء فاتورة للمريض
 * يُطبَّق الرصيد المتاح على المبلغ المتبقي من الفاتورة، وينشئ سند قبض PAYMENT مقابل كل رصيد استُهلك،
 * ويسجّل الاستهلاك في patient_credit_consumptions، ويحدّث حالة الرصيد والفاتورة.
 * ملاحظة: تستدعي generateInvoiceNumber (DDL) لذا يجب استدعاؤها خارج أي معاملة مفتوحة.
 * تُرجع المبلغ الإجمالي المقتطع أو 0.
 */
function applyPatientCreditToInvoice($pdo, $invoiceId) {
    try {
        $stmt = $pdo->prepare("SELECT id, patient_id, invoice_number, remaining_amount, status FROM invoices WHERE id = ? AND deleted_at IS NULL");
        $stmt->execute([$invoiceId]);
        $inv = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$inv) return 0;
        if ((float)$inv['remaining_amount'] <= 0) return 0;
        if (!in_array($inv['status'], ['ISSUED', 'PARTIAL'])) return 0;

        $patientId = (int)$inv['patient_id'];
        $toApply = (float)$inv['remaining_amount'];

        $stmt = $pdo->prepare("
            SELECT pc.*, r.method_id as src_method_id, r.advance_number as src_advance_number
            FROM patient_credits pc
            LEFT JOIN receivables r ON pc.source_receipt_id = r.id
            WHERE pc.patient_id = ? AND pc.deleted_at IS NULL AND pc.remaining_usd > 0.001
              AND pc.status IN ('ACTIVE','PARTIAL')
            ORDER BY pc.created_at ASC, pc.id ASC
        ");
        $stmt->execute([$patientId]);
        $credits = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($credits)) return 0;

        $appliedTotal = 0;
        $newRemain = $toApply;
        $batch_id = generateBatchId();
        foreach ($credits as $credit) {
            if ($newRemain <= 0.001) break;
            $avail = (float)$credit['remaining_usd'];
            $use = min($avail, $newRemain);
            if ($use <= 0) continue;

            $methodId = (int)($credit['src_method_id'] ?? 0);
            if (!$methodId) {
                $m = $pdo->query("SELECT id FROM payment_methods WHERE is_active = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                $methodId = $m['id'] ?? 1;
            }

            $receiptNumber = generateInvoiceNumber($pdo, 'receipts', 'ExADV');
            $exadvDoctorId = getInvoiceDoctorId($pdo, $invoiceId);
            $stmt2 = $pdo->prepare("
                INSERT INTO receivables (receipt_number, batch_id, advance_number, invoice_id, patient_id, doctor_id, amount_paid, paid_currency, amount_in_usd, exchange_rate, payment_date, method_id, notes, status, transaction_type, created_by, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), ?, ?, 'COMPLETED', 'ExADV', ?, NOW())
            ");
            $stmt2->execute([
                $receiptNumber,
                $batch_id,
                $credit['src_advance_number'] ?? null,
                $invoiceId, $patientId, $exadvDoctorId,
                $use, $credit['original_currency'] ?? 'USD', $use, $credit['original_rate'] ?? 1,
                $methodId,
                "استهلاك دفعة تحت الحساب (#{$credit['id']}) لصالح الفاتورة {$inv['invoice_number']}",
                $_SESSION['user_id']
            ]);
            $receiptId = $pdo->lastInsertId();

            $newCreditRemain = $avail - $use;
            $creditStatus = $newCreditRemain <= 0.001 ? 'CONSUMED' : 'PARTIAL';
            $stmt2 = $pdo->prepare("UPDATE patient_credits SET remaining_usd = ?, status = ?, updated_at = NOW(), updated_by = ? WHERE id = ?");
            $stmt2->execute([$newCreditRemain, $creditStatus, $_SESSION['user_id'], $credit['id']]);

            $stmt2 = $pdo->prepare("INSERT INTO patient_credit_consumptions (patient_credit_id, patient_id, invoice_id, receivable_id, amount_usd, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())");
            $stmt2->execute([$credit['id'], $patientId, $invoiceId, $receiptId, $use, $_SESSION['user_id']]);

            if (function_exists('syncReceivableToPayments')) {
                syncReceivableToPayments($pdo, $receiptId);
            }

            $appliedTotal += $use;
            $newRemain -= $use;
        }

        if ($appliedTotal > 0) {
            $stmt2 = $pdo->prepare("
                UPDATE invoices
                SET paid_amount = paid_amount + ?,
                    remaining_amount = remaining_amount - ?,
                    status = CASE WHEN (remaining_amount - ?) <= 0.001 THEN 'PAID' ELSE 'PARTIAL' END,
                    is_paid = CASE WHEN (remaining_amount - ?) <= 0.001 THEN 1 ELSE 0 END,
                    updated_at = NOW()
                WHERE id = ?
            ");
            $stmt2->execute([$appliedTotal, $appliedTotal, $appliedTotal, $appliedTotal, $invoiceId]);
            clampInvoiceAmounts($pdo, $invoiceId);
        }

        return $appliedTotal;
    } catch (Exception $e) {
        error_log("Error applying patient credit to invoice #{$invoiceId}: " . $e->getMessage());
        return 0;
    }
}

/**
 * عكس استقطاع رصيد «تحت الحساب» بسند قيد عكسي رسمي:
 * سند REFUND في receivables + قيدان DEBIT/CREDIT في accounting_entries،
 * مع إعادة الرصيد للمريض وتصحيح رصيد الفاتورة. للمحاسب فقط (يتحقق المستدعي).
 */
function reversePatientCreditApplication($pdo, $consumptionId, $userId) {
    $consumptionId = (int)$consumptionId;
    $userId = (int)$userId;

    $stmt = $pdo->prepare("
        SELECT pcc.*, r.paid_currency, r.exchange_rate, r.method_id AS src_method_id, i.invoice_number
        FROM patient_credit_consumptions pcc
        LEFT JOIN receivables r ON r.id = pcc.receivable_id
        LEFT JOIN invoices i ON i.id = pcc.invoice_id
        WHERE pcc.id = ? AND pcc.reversed_at IS NULL
    ");
    $stmt->execute([$consumptionId]);
    $c = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$c) throw new RuntimeException('سجل الاستهلاك غير موجود أو تم عكسه مسبقاً');

    $amount = round((float)$c['amount_usd'], 2);
    if ($amount <= 0) throw new RuntimeException('مبلغ الاستهلاك غير صالح');

    // توليد الرقم ينفّذ DDL — خارج المعاملة
    $revNumber = generateInvoiceNumber($pdo, 'receivables', 'REV');

    $pdo->beginTransaction();
    try {
        $rate = (float)($c['exchange_rate'] ?? 1);
        if ($rate <= 0) $rate = 1;
        $currency = $c['paid_currency'] ?: 'USD';
        $methodId = (int)($c['src_method_id'] ?? 0);
        if (!$methodId) {
            $methodId = (int)$pdo->query("SELECT id FROM payment_methods WHERE is_active = 1 ORDER BY id LIMIT 1")->fetchColumn();
        }
        $methodId = $methodId ?: 1;

        // سند القيد العكسي (REFUND) بمبلغ سالب — بنفس نمط وحدة المراجعة المحاسبية
        $st = $pdo->prepare("
            INSERT INTO receivables
            (receipt_number, invoice_id, patient_id, amount_paid, paid_currency, exchange_rate,
             amount_in_usd, payment_date, method_id, notes, status, transaction_type, created_by, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, CURDATE(), ?, ?, 'COMPLETED', 'REFUND', ?, NOW())
        ");
        $st->execute([
            $revNumber, (int)$c['invoice_id'], (int)$c['patient_id'],
            $amount, $currency, $rate, $amount, $methodId,
            "سند قيد عكسي — إلغاء استقطاع رصيد تحت الحساب (استهلاك #{$consumptionId}) للفاتورة {$c['invoice_number']}",
            $userId
        ]);
        $revReceiptId = (int)$pdo->lastInsertId();

        // القيد المحاسبي العكسي: مدين إلغاء الإيراد / دائن إعادة رصيد المريض
        $st = $pdo->prepare("
            INSERT INTO accounting_entries
            (reference_type, reference_id, amount, entry_type, description, entry_date, created_by, created_at)
            VALUES (?, ?, ?, ?, ?, CURDATE(), ?, NOW())
        ");
        $st->execute(['CREDIT_REVERSAL', $revReceiptId, $amount, 'DEBIT', "عكس استقطاع رصيد — مدين سند {$revNumber}", $userId]);
        $st->execute(['CREDIT_REVERSAL', $revReceiptId, $amount, 'CREDIT', "عكس استقطاع رصيد — دائن إعادة رصيد المريض / سند {$revNumber}", $userId]);
        $entryId = (int)$pdo->lastInsertId();

        // إعادة المبلغ إلى رصيد المريض
        $st = $pdo->prepare("UPDATE patient_credits SET remaining_usd = remaining_usd + ?, updated_at = NOW(), updated_by = ? WHERE id = ?");
        $st->execute([$amount, $userId, (int)$c['patient_credit_id']]);
        $st = $pdo->prepare("UPDATE patient_credits SET status = CASE
            WHEN remaining_usd <= 0.001 THEN 'CONSUMED'
            WHEN remaining_usd >= credit_usd - 0.001 THEN 'ACTIVE'
            ELSE 'PARTIAL' END, updated_at = NOW() WHERE id = ?");
        $st->execute([(int)$c['patient_credit_id']]);

        // عكس أثر الفاتورة ثم إعادة ضبط حالتها
        if ($c['invoice_id']) {
            $st = $pdo->prepare("UPDATE invoices SET paid_amount = GREATEST(0, paid_amount - ?), updated_at = NOW() WHERE id = ?");
            $st->execute([$amount, (int)$c['invoice_id']]);
            if (function_exists('clampInvoiceAmounts')) clampInvoiceAmounts($pdo, (int)$c['invoice_id']);
        }

        $st = $pdo->prepare("UPDATE patient_credit_consumptions
            SET reversed_at = NOW(), reversed_by = ?, reversal_receipt_id = ?, reversal_entry_id = ?
            WHERE id = ?");
        $st->execute([$userId, $revReceiptId, $entryId, $consumptionId]);

        if (function_exists('logAudit')) {
            logAudit($pdo, 'REVERSE', 'patient_credit_consumptions', $consumptionId, null,
                ['receipt' => $revNumber, 'amount_usd' => $amount, 'invoice' => $c['invoice_number']]);
        }
        $pdo->commit();
        return ['success' => true, 'receipt' => $revNumber, 'amount' => $amount, 'receipt_id' => $revReceiptId];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/**
 * تطبيق قيود المحفّزات (invoices_bi / invoices_bu) على مستوى التطبيق.
 * مزوّد الاستضافة (InfinityFree) يمنع إنشاء TRIGGER، لذا نُطبّق القيود هنا.
 * القيود:
 *   - paid_amount ضمن [0, total_amount]
 *   - remaining_amount = max(0, total_amount - paid_amount)
 *   - ضبط تلقائي لـ status / is_paid حسب الرصيد (تصحيح فوري لأي تعارض):
 *       remaining <= 0.001  => PAID / is_paid = 1
 *       remaining > 0 + PAID => PARTIAL / is_paid = 0
 *       ISSUED + paid > 0    => PARTIAL / is_paid = 0
 *   - الحالات CANCELLED / DRAFT / OVERDUE تُحفظ كما هي ولا تُغيَّر.
 */
function clampInvoiceAmounts($pdo, $invoiceId) {
    try {
        $stmt = $pdo->prepare("SELECT total_amount, paid_amount, remaining_amount, status, is_paid FROM invoices WHERE id = ?");
        $stmt->execute([$invoiceId]);
        $inv = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$inv) return;

        $total = (float)$inv['total_amount'];
        $paid = (float)$inv['paid_amount'];
        $remaining = (float)$inv['remaining_amount'];
        $status = $inv['status'];
        $isPaid = (int)($inv['is_paid'] ?? 0);

        if ($status === 'CANCELLED') {
            $paid = max(0, $paid);
            $remaining = max(0, $remaining);
        } else {
            if ($paid > $total) $paid = $total;
            if ($paid < 0) $paid = 0;
            $remaining = $total - $paid;
            if ($remaining < 0) $remaining = 0;

            // التصحيح التلقائي للحالة والعلم تبعاً للمبالغ الفعلية
            if ($remaining <= 0.001) {
                if (!in_array($status, ['DRAFT'], true)) $status = 'PAID';
                $isPaid = 1;
            } elseif ($status === 'PAID' || ($status === 'ISSUED' && $paid > 0.001)) {
                $status = $paid > 0.001 ? 'PARTIAL' : 'ISSUED';
                $isPaid = 0;
            }
        }

        $stmt = $pdo->prepare("UPDATE invoices SET paid_amount = ?, remaining_amount = ?, status = ?, is_paid = ?, updated_at = NOW() WHERE id = ?");
        $stmt->execute([$paid, $remaining, $status, $isPaid, $invoiceId]);
    } catch (Exception $e) {
        error_log("clampInvoiceAmounts(#{$invoiceId}) failed: " . $e->getMessage());
    }
}

/**
 * مزامنة سجل payments (وارد) مع جدول receivables
 * تُستدعى بعد إضافة دفعة وارد جديدة في payments
 */
function syncPaymentToReceivables($pdo, $payment_id) {
    try {
        $stmt = $pdo->prepare("
            SELECT p.* FROM payments p
            WHERE p.id = ? AND p.direction = 'INCOMING' AND p.deleted_at IS NULL
        ");
        $stmt->execute([$payment_id]);
        $p = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$p) return false;

        // التأكد من عدم وجود مزامنة سابقة
        if (!empty($p['receivable_id'])) return true;

        // فقط للمدفوعات الواردة من المرضى
        if ($p['source_type'] !== 'PATIENT') return false;

        $method_id = getPaymentMethodId($pdo, $p['payment_method']);
        $receipt_number = $p['receipt_number'] ?? ('PAY-' . $payment_id);

        // حساب is_fully_paid
        $is_fully_paid = 0;
        $remaining_after = 0;
        if ($p['invoice_id']) {
            $stmt2 = $pdo->prepare("SELECT remaining_amount FROM invoices WHERE id = ?");
            $stmt2->execute([$p['invoice_id']]);
            $inv = $stmt2->fetch(PDO::FETCH_ASSOC);
            if ($inv) {
                $remaining_after = max(0, $inv['remaining_amount'] - $p['amount_in_base_currency']);
                $is_fully_paid = $remaining_after <= 0 ? 1 : 0;
            }
        }

        $transaction_type = ($p['status'] === 'REFUNDED') ? 'EXCHANGE_OUT' : 'PAYMENT';
        $amount_in_usd = ($p['status'] === 'REFUNDED') ? abs($p['amount_in_base_currency']) : $p['amount_in_base_currency'];
        $syncDoctorId = ($transaction_type === 'PAYMENT' && $p['invoice_id']) ? getInvoiceDoctorId($pdo, $p['invoice_id']) : null;

        $stmt = $pdo->prepare("
            INSERT INTO receivables (
                receipt_number, batch_id, invoice_id, patient_id, doctor_id, amount_paid, paid_currency,
                exchange_rate, amount_in_usd, method_id, payment_date,
                reference_number, bank_name, check_number, check_date,
                status, notes, is_fully_paid, remaining_after_payment,
                transaction_type, created_by, created_at, payment_id
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?)
        ");
        $stmt->execute([
            $receipt_number,
            generateBatchId(),
            $p['invoice_id'] ?: null,
            $p['source_id'],
            $syncDoctorId,
            $p['amount'],
            $p['currency'],
            $p['exchange_rate'] ?: 1,
            $amount_in_usd,
            $method_id,
            $p['payment_date'],
            $p['reference_number'] ?: null,
            $p['bank_name'] ?: null,
            $p['check_number'] ?: null,
            $p['check_date'] ?: null,
            'COMPLETED',
            $p['notes'] ?: null,
            $is_fully_paid,
            $remaining_after,
            $transaction_type,
            $p['created_by'],
            $p['id']
        ]);

        $receivable_id = $pdo->lastInsertId();

        // تحديث payment بمعرف الإيصال
        $stmt = $pdo->prepare("UPDATE payments SET receivable_id = ? WHERE id = ?");
        $stmt->execute([$receivable_id, $payment_id]);

        return $receivable_id;
    } catch (PDOException $e) {
        error_log("Error syncing payment #{$payment_id} to receivables: " . $e->getMessage());
        return false;
    }
}

/**
 * حذف المزامنة عند حذف receivable (حذف ناعم)
 */
function deleteSyncedPayment($pdo, $receivable_id) {
    try {
        $stmt = $pdo->prepare("SELECT payment_id FROM receivables WHERE id = ?");
        $stmt->execute([$receivable_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && $row['payment_id']) {
            $stmt = $pdo->prepare("
                UPDATE payments SET deleted_at = NOW(), status = 'CANCELLED'
                WHERE id = ? AND deleted_at IS NULL
            ");
            $stmt->execute([$row['payment_id']]);
        }
    } catch (PDOException $e) {
        error_log("Error deleting synced payment for receivable #{$receivable_id}: " . $e->getMessage());
    }
}

/**
 * حذف المزامنة عند حذف payment
 */
function deleteSyncedReceivable($pdo, $payment_id) {
    try {
        $stmt = $pdo->prepare("SELECT receivable_id FROM payments WHERE id = ?");
        $stmt->execute([$payment_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && $row['receivable_id']) {
            $stmt = $pdo->prepare("
                UPDATE receivables SET deleted_at = NOW(), status = 'CANCELLED'
                WHERE id = ? AND deleted_at IS NULL
            ");
            $stmt->execute([$row['receivable_id']]);
        }
    } catch (PDOException $e) {
        error_log("Error deleting synced receivable for payment #{$payment_id}: " . $e->getMessage());
    }
}

/**
 * توليد معرّف الحركة الواحدة (batch_id)
 * يربط كل السندات الناتجة عن عملية مالية واحدة فيُطبع ضمن مستند واحد.
 * الصيغة: B<YYYYMMDDHHMMSS>-<6 أحرف عشوائية>
 */
function generateBatchId() {
    try {
        $rand = substr(bin2hex(random_bytes(4)), 0, 6);
    } catch (Exception $e) {
        $rand = substr(md5(uniqid('', true)), 0, 6);
    }
    return 'B' . date('YmdHis') . '-' . $rand;
}

/**
 * إنشاء رقم إيصال فريد (موحد) بالنموذج السنوي RCP-YYYY-NNNNNN
 */
function generateReceiptNumber($pdo = null) {
    if ($pdo && function_exists('generateInvoiceNumber')) {
        return generateInvoiceNumber($pdo, 'receipts', 'RCP');
    }
    $year = date('Y');
    try {
        if ($pdo) {
            $stmt = $pdo->prepare("SELECT receipt_number FROM receivables WHERE receipt_number LIKE ? ORDER BY id DESC LIMIT 1");
            $stmt->execute(["RCP-{$year}-%"]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $next = $row ? (intval(substr($row['receipt_number'], -6)) + 1) : 1;
            return "RCP-{$year}-" . str_pad($next, 6, '0', STR_PAD_LEFT);
        }
    } catch (PDOException $e) {
        error_log("Error generating receipt number: " . $e->getMessage());
    }
    return 'RCP-' . $year . '-' . strtoupper(substr(uniqid(), -6));
}

/**
 * تنظيف النص لعرضه بأمان في HTML (منع XSS)
 */
function safeHtml($string) {
    return htmlspecialchars($string ?? '', ENT_QUOTES, 'UTF-8');
}

/**
 * الحصول على قائمة العملات
 */
function getCurrencies($pdo) {
    try {
        $stmt = $pdo->query("SELECT currency_code, currency_name_ar, currency_name FROM currencies WHERE is_active = 1 ORDER BY currency_code");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error fetching currencies: " . $e->getMessage());
        return [['currency_code' => 'USD', 'currency_name_ar' => 'دولار أمريكي', 'currency_name' => 'US Dollar']];
    }
}

/**
 * الحصول على العملة الافتراضية للنظام
 */
function getDefaultCurrency($pdo) {
    try {
        $stmt = $pdo->query("SELECT setting_value FROM currency_settings WHERE setting_key = 'default_currency' LIMIT 1");
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && $row['setting_value']) {
            $code = $row['setting_value'];
            $stmt2 = $pdo->prepare("SELECT currency_code, currency_name_ar FROM currencies WHERE currency_code = ? AND is_active = 1 LIMIT 1");
            $stmt2->execute([$code]);
            $currency = $stmt2->fetch(PDO::FETCH_ASSOC);
            if ($currency) return $currency;
        }
    } catch (PDOException $e) {
        error_log("Error fetching default currency: " . $e->getMessage());
    }
    return ['currency_code' => 'USD', 'currency_name_ar' => 'دولار أمريكي'];
}

/**
 * التحقق من تسجيل الدخول
 */
function isLoggedIn() {
    return isset($_SESSION['user_id']) && $_SESSION['user_id'] > 0;
}

/**
 * دالة الترجمة (للتوافق)
 */
function trans($key) {
    $translations = [
        'Total Revenue' => 'إجمالي الإيرادات',
        'Total Expenses' => 'إجمالي المصروفات',
        'Net Profit' => 'صافي الربح',
        'Profit Margin' => 'هامش الربح',
    ];
    return $translations[$key] ?? $key;
}

/**
 * إنشاء شرط SQL لتصفية البيانات حسب صلاحية المستخدم
 * @param string $type نوع التصفية ('invoices', 'receivables', 'payments', 'expenses')
 * @param string $alias اسم مستعار للجدول (مثل i, r, p)
 * @return string شرط SQL مع AND
 */
function getUserDataScope($type = 'invoices', $alias = '') {
    if (!isset($_SESSION['user_id']) || isAdminOrAccountant()) return '';
    $uid = (int)$_SESSION['user_id'];
    $eid = isset($_SESSION['employee_id']) ? (int)$_SESSION['employee_id'] : 0;
    $p = $alias ? "$alias." : "";
    if ($type === 'invoices') {
        return " AND {$p}id IN (SELECT DISTINCT inv.id FROM invoices inv LEFT JOIN patient_visits pv ON inv.visit_id = pv.id WHERE inv.created_by = $uid OR ($eid > 0 AND pv.doctor_id = $eid) OR ($eid > 0 AND inv.id IN (SELECT ii.invoice_id FROM invoice_items ii JOIN services s ON ii.service_id = s.id JOIN employee_departments ed ON ed.department_id = s.department_id WHERE ed.employee_id = $eid)))";
    } elseif ($type === 'receivables') {
        return " AND {$p}invoice_id IN (SELECT DISTINCT inv.id FROM invoices inv LEFT JOIN patient_visits pv ON inv.visit_id = pv.id WHERE inv.created_by = $uid OR ($eid > 0 AND pv.doctor_id = $eid) OR ($eid > 0 AND inv.id IN (SELECT ii.invoice_id FROM invoice_items ii JOIN services s ON ii.service_id = s.id JOIN employee_departments ed ON ed.department_id = s.department_id WHERE ed.employee_id = $eid)))";
    } elseif ($type === 'payments') {
        return " AND ({$p}source_id IN (SELECT DISTINCT inv.id FROM invoices inv LEFT JOIN patient_visits pv ON inv.visit_id = pv.id WHERE inv.created_by = $uid OR ($eid > 0 AND pv.doctor_id = $eid) OR ($eid > 0 AND inv.id IN (SELECT ii.invoice_id FROM invoice_items ii JOIN services s ON ii.service_id = s.id JOIN employee_departments ed ON ed.department_id = s.department_id WHERE ed.employee_id = $eid))) AND {$p}source_type = 'invoice' OR {$p}created_by = $uid)";
    } else {
        return " AND {$p}created_by = $uid";
    }
}

/**
 * جلب المواد المعرّفة لخدمة معيّنة من جدول service_materials
 */
function getServiceMaterials($pdo, $serviceId) {
    $stmt = $pdo->prepare("
        SELECT sm.*, 
               COALESCE(sm.material_name_ar, i.item_name_ar, i.item_name) as display_name,
               i.item_code, i.current_stock, i.selling_price, i.unit_of_measure
        FROM service_materials sm
        LEFT JOIN inventory_items i ON sm.inventory_item_id = i.id
        WHERE sm.service_id = ?
        ORDER BY sm.id
    ");
    $stmt->execute([(int)$serviceId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * جلب المواد النشطة من المستودع (للقائمة المنسدلة في نموذج الخدمة)
 */
function getInventoryItemsForMaterials($pdo) {
    $stmt = $pdo->prepare("
        SELECT id, item_code, item_name, item_name_ar, selling_price, current_stock, unit_of_measure
        FROM inventory_items
        WHERE is_active = 1
        ORDER BY item_name_ar
    ");
    $stmt->execute();
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * حفظ مواد الخدمة من نموذج services.php (add/edit)
 * يدعم حالتين:
 *  - existing: ربط مادة موجودة في المستودع (inventory_items)
 *  - new: تسجيل مادة جديدة مباشرة في المستودع مع سعر البيع ثم ربطها
 * يُفترض أن يتم استدعاؤها داخل معاملة قاعدة البيانات
 */
function saveServiceMaterials($pdo, $serviceId, $post, $userId) {
    $modes = $post['material_mode'] ?? [];
    if (empty($modes)) return true;

    $invItems   = $post['material_inv_item'] ?? [];
    $names      = $post['material_name'] ?? [];
    $namesAr    = $post['material_name_ar'] ?? [];
    $quantities = $post['material_quantity'] ?? [];
    $prices     = $post['material_unit_price'] ?? [];

    $stmtIns = $pdo->prepare("
        INSERT INTO service_materials (
            service_id, material_name, material_name_ar, inventory_item_id,
            quantity, unit_price, total_price, material_type, created_by, created_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, 'CONSUMABLE', ?, NOW())
    ");

    $cnt = count($modes);
    for ($i = 0; $i < $cnt; $i++) {
        $mode = $modes[$i] ?? 'existing';
        $qty  = (float)($quantities[$i] ?? 0);
        $price = (float)($prices[$i] ?? 0);
        if ($qty <= 0) continue;
        $nameAr = trim($namesAr[$i] ?? '');
        $name   = trim($names[$i] ?? '');
        // تجاوز الصفوف الفارغة (لا مادة مختارة ولا اسم)
        $invItemRaw = !empty($invItems[$i]) ? (int)$invItems[$i] : 0;
        if ($invItemRaw <= 0 && $nameAr === '' && $name === '') continue;

        $inventoryItemId = null;

        if ($mode === 'new') {
            // تسجيل المادة مباشرة في المستودع
            $itemCode = 'MAT-' . date('Ymd') . '-' . strtoupper(substr(md5(uniqid()), 0, 6));
            $insItem = $pdo->prepare("
                INSERT INTO inventory_items (
                    item_code, item_name, item_name_ar, selling_price, cost_price,
                    current_stock, is_active, created_by, created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, 0, 1, ?, NOW(), NOW())
            ");
            $insItem->execute([
                $itemCode,
                $name !== '' ? $name : $nameAr,
                $nameAr !== '' ? $nameAr : $name,
                $price, $price,
                (int)$userId
            ]);
            $inventoryItemId = $pdo->lastInsertId();
            if ($nameAr === '') $nameAr = $name;
        } else {
            // مادة من المستودع
            $inventoryItemId = !empty($invItems[$i]) ? (int)$invItems[$i] : null;
            if ($inventoryItemId) {
                $chk = $pdo->prepare("SELECT item_name_ar, item_name FROM inventory_items WHERE id = ?");
                $chk->execute([$inventoryItemId]);
                $it = $chk->fetch(PDO::FETCH_ASSOC);
                if ($it) {
                    if ($nameAr === '') $nameAr = $it['item_name_ar'];
                    if ($name === '') $name = $it['item_name'];
                }
            }
        }

        $stmtIns->execute([
            (int)$serviceId,
            $name,
            $nameAr,
            $inventoryItemId,
            $qty,
            $price,
            $qty * $price,
            (int)$userId
        ]);
    }
    return true;
}

/**
 * استهلاك مواد الخدمة عند إصدار فاتورة الزيارة:
 *  - يُدرج بنود "مواد مستهلكة" في الفاتورة
 *  - يُسجّل الاستهلاك الفعلي في procedure_materials
 *  - يخصم الكمية من المستودع (inventory_transactions نوع SALE)
 * يُرجع إجمالي قيمة المواد المستهلكة
 */
function consumeServiceMaterialsForInvoice($pdo, $invoiceId, $visitId, $userId) {
    // منع الاستهلاك المكرر
    $chk = $pdo->prepare("SELECT COUNT(*) as c FROM material_sales WHERE invoice_id = ? AND cancelled_at IS NULL");
    $chk->execute([(int)$invoiceId]);
    if ((int)($chk->fetchColumn() ?: 0) > 0) return 0.0;

    // جلب رقم الفاتورة واسم المريض لتوثيق الاستهلاك
    $invStmt = $pdo->prepare("
        SELECT i.invoice_number, i.patient_id,
               CONCAT_WS(' ', p.first_name, NULLIF(p.father_name,''), p.last_name) as patient_name
        FROM invoices i
        LEFT JOIN patients p ON i.patient_id = p.id
        WHERE i.id = ?
    ");
    $invStmt->execute([(int)$invoiceId]);
    $inv = $invStmt->fetch(PDO::FETCH_ASSOC);
    $invoiceNumber = $inv['invoice_number'] ?? '';
    $patientName = $inv['patient_name'] ?? '';
    $patientId = (int)($inv['patient_id'] ?? 0);

    $stmt = $pdo->prepare("
        SELECT sm.*, vp.id as procedure_id,
               COALESCE(sm.material_name_ar, i.item_name_ar, i.item_name) as display_name,
               COALESCE(i.cost_price, 0) as item_cost_price
        FROM service_materials sm
        JOIN visit_services vs ON vs.service_id = sm.service_id
        LEFT JOIN visit_procedures vp ON vp.visit_id = vs.visit_id AND vp.service_id = sm.service_id
        LEFT JOIN inventory_items i ON sm.inventory_item_id = i.id
        WHERE vs.visit_id = ?
    ");
    $stmt->execute([(int)$visitId]);
    $materials = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (empty($materials)) return 0.0;

    $itemStmt = $pdo->prepare("
        INSERT INTO invoice_items (
            invoice_id, service_id, item_description, item_description_ar,
            quantity, unit_price, total_price, currency, created_by, updated_by, created_at
        ) VALUES (?, ?, 'مواد مستهلكة', ?, ?, ?, ?, 'USD', ?, ?, NOW())
    ");
    $pmStmt = $pdo->prepare("
        INSERT INTO procedure_materials (
            procedure_id, inventory_item_id, quantity, unit_price, material_name,
            total_price, invoice_id, invoice_item_id, notes, created_by, created_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
    ");
    $txStmt = $pdo->prepare("
        INSERT INTO inventory_transactions (
            transaction_type, item_id, quantity, unit_cost, total_cost,
            reference_id, reference_type, transaction_date, created_by, created_at, notes
        ) VALUES ('SALE', ?, ?, ?, ?, ?, 'SALE_INVOICE', CURDATE(), ?, NOW(), ?)
    ");
    $stockStmt = $pdo->prepare("UPDATE inventory_items SET current_stock = current_stock - ? WHERE id = ?");
    $msStmt = $pdo->prepare("
        INSERT INTO material_sales (
            invoice_id, invoice_item_id, procedure_materials_id, inventory_item_id,
            material_name, quantity, unit_price, total_price, cost_price, profit,
            patient_id, invoice_number, created_by, created_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
    ");

    $materialsTotal = 0.0;
    foreach ($materials as $m) {
        $qty = (float)$m['quantity'];
        $price = (float)$m['unit_price'];
        $lineTotal = $qty * $price;
        $cost = (float)($m['item_cost_price'] ?? 0);
        $profit = ($price - $cost) * $qty;
        $name = $m['display_name'] ?: ($m['material_name_ar'] ?: 'مادة');
        $invItemId = !empty($m['inventory_item_id']) ? (int)$m['inventory_item_id'] : null;
        $pmNotes = "فاتورة {$invoiceNumber} - مريض {$patientName}";
        $txNotes = "مخرجات مادة: {$name} | فاتورة {$invoiceNumber} | مريض {$patientName}";

        $itemStmt->execute([
            (int)$invoiceId,
            (int)$m['service_id'],
            $name,
            $qty, $price, $lineTotal,
            (int)$userId,
            (int)$userId
        ]);
        $invoiceItemId = $pdo->lastInsertId();

        $pmStmt->execute([
            !empty($m['procedure_id']) ? (int)$m['procedure_id'] : null,
            $invItemId,
            $qty, $price, $name,
            $lineTotal,
            (int)$invoiceId,
            $invoiceItemId,
            $pmNotes,
            (int)$userId
        ]);
        $procedureMaterialId = $pdo->lastInsertId();

        if ($invItemId) {
            $stockStmt->execute([$qty, $invItemId]);
            $txStmt->execute([
                $invItemId,
                -$qty, $price, $lineTotal,
                (int)$invoiceId,
                (int)$userId,
                $txNotes
            ]);
        }

        $msStmt->execute([
            (int)$invoiceId,
            $invoiceItemId,
            $procedureMaterialId,
            $invItemId,
            $name,
            $qty, $price, $lineTotal, $cost, $profit,
            $patientId, $invoiceNumber,
            (int)$userId
        ]);

        $materialsTotal += $lineTotal;
    }
    return $materialsTotal;
}

/**
 * مبيعات المواد تُسجَّل في جدول material_sales فقط (مصدر إيراد المواد وعمولة الطبيب).
 * لا يُنشأ سند منفصل في receivables لتفادي الازدواجية مع دفعة الفاتورة (PAYMENT) التي تغطي قيمة المواد أصلًا.
 */
function recordMaterialSaleReceivable($pdo, $invoiceId) {
    return 0.0;
}

/**
 * تعديل مادة مستهلكة في فاتورة صادرة (بعد التسجيل):
 *  - تعديل السعر/القيمة: محلي فقط (procedure_materials / material_sales / invoice_items) ولا يمس selling_price في المستودع.
 *  - تعديل الكمية: يؤثر المخزون (inventory_items.current_stock) ويسجّل حركة تعديل مرجعها رقم الفاتورة واسم المادة.
 */
function adjustInvoiceMaterial($pdo, $materialSaleId, $newQty, $newPrice, $userId) {
    $newQty = (float)$newQty;
    $newPrice = (float)$newPrice;
    if ($newQty <= 0 || $newPrice < 0) return false;

    $stmt = $pdo->prepare("SELECT * FROM material_sales WHERE id = ?");
    $stmt->execute([(int)$materialSaleId]);
    $ms = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$ms) return false;

    $oldQty = (float)$ms['quantity'];
    $cost = (float)$ms['cost_price'];
    $invItemId = !empty($ms['inventory_item_id']) ? (int)$ms['inventory_item_id'] : null;
    $invoiceId = (int)$ms['invoice_id'];
    $newTotal = $newQty * $newPrice;
    $newProfit = ($newPrice - $cost) * $newQty;

    // تحديث جدول مبيعات المواد
    $pdo->prepare("UPDATE material_sales SET quantity=?, unit_price=?, total_price=?, profit=? WHERE id=?")
        ->execute([$newQty, $newPrice, $newTotal, $newProfit, (int)$materialSaleId]);

    // تحديث سجل الاستهلاك (السعر محلي)
    if (!empty($ms['procedure_materials_id'])) {
        $pdo->prepare("UPDATE procedure_materials SET quantity=?, unit_price=?, total_price=?, material_name=? WHERE id=?")
            ->execute([$newQty, $newPrice, $newTotal, $ms['material_name'], (int)$ms['procedure_materials_id']]);
    }

    // تحديث بند الفاتورة
    if (!empty($ms['invoice_item_id'])) {
        $pdo->prepare("UPDATE invoice_items SET quantity=?, unit_price=?, total_price=? WHERE id=?")
            ->execute([$newQty, $newPrice, $newTotal, (int)$ms['invoice_item_id']]);
    }

    // تأثير الكمية على المستودع (السعر لا يؤثر أبدًا)
    if ($invItemId) {
        $qtyDiff = $newQty - $oldQty; // موجب = استهلاك إضافي، سالب = إرجاع للمخزون
        if ($qtyDiff != 0) {
            $pdo->prepare("UPDATE inventory_items SET current_stock = current_stock - ? WHERE id = ?")
                ->execute([$qtyDiff, $invItemId]);
            $pdo->prepare("
                INSERT INTO inventory_transactions (transaction_type, item_id, quantity, unit_cost, total_cost, reference_id, reference_type, transaction_date, created_by, created_at, notes)
                VALUES ('ADJUSTMENT', ?, ?, ?, ?, ?, 'ADJUSTMENT', CURDATE(), ?, NOW(), ?)
            ")->execute([
                $invItemId,
                -$qtyDiff,
                $cost,
                $cost * abs($qtyDiff),
                $invoiceId,
                (int)$userId,
                "تعديل كمية مادة: {$ms['material_name']} | فاتورة {$ms['invoice_number']} | من {$oldQty} إلى {$newQty}"
            ]);
        }
    }
    return true;
}

/**
 * استهلاك مواد الخدمات عند تسجيل فاتورة مباشرة (دون زيارة):
 * يُشتق مصدر المواد من بنود الفاتورة (invoice_items.service_id) بدلًا من visit_services.
 * يُدرج بنود المواد في الفاتورة وسجلات الاستهلاك وحركات المخزون ومبيعات المواد.
 * مُنِع التكرار: لا يستهلك إن كانت هناك مواد مستهلكة مسبقًا لنفس الفاتورة.
 *
 * @return float إجمالي قيمة المواد المستهلكة (0 إن لم توجد مواد)
 */
function consumeServiceMaterialsForDirectInvoice($pdo, $invoiceId, $userId) {
    $invoiceId = (int)$invoiceId;

    // منع الاستهلاك المكرر
    $chk = $pdo->prepare("SELECT COUNT(*) as c FROM material_sales WHERE invoice_id = ? AND cancelled_at IS NULL");
    $chk->execute([$invoiceId]);
    if ((int)($chk->fetchColumn() ?: 0) > 0) return 0.0;

    // جلب رقم الفاتورة واسم المريض
    $invStmt = $pdo->prepare("
        SELECT i.invoice_number, i.patient_id,
               CONCAT_WS(' ', p.first_name, NULLIF(p.father_name,''), p.last_name) as patient_name
        FROM invoices i
        LEFT JOIN patients p ON i.patient_id = p.id
        WHERE i.id = ?
    ");
    $invStmt->execute([$invoiceId]);
    $inv = $invStmt->fetch(PDO::FETCH_ASSOC);
    if (!$inv) return 0.0;
    $invoiceNumber = $inv['invoice_number'] ?? '';
    $patientName = $inv['patient_name'] ?? '';
    $patientId = (int)($inv['patient_id'] ?? 0);

    // جلب مواد الخدمات المرتبطة ببنود الفاتورة (متميزة)
    $stmt = $pdo->prepare("
        SELECT DISTINCT sm.id, sm.service_id, sm.inventory_item_id, sm.quantity, sm.unit_price,
               sm.material_name, sm.material_name_ar,
               COALESCE(sm.material_name_ar, i.item_name_ar, i.item_name) as display_name,
               COALESCE(i.cost_price, 0) as item_cost_price
        FROM service_materials sm
        LEFT JOIN inventory_items i ON sm.inventory_item_id = i.id
        WHERE sm.service_id IN (
            SELECT DISTINCT service_id FROM invoice_items
            WHERE invoice_id = ? AND service_id IS NOT NULL AND deleted_at IS NULL
        )
    ");
    $stmt->execute([$invoiceId]);
    $materials = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (empty($materials)) return 0.0;

    $itemStmt = $pdo->prepare("
        INSERT INTO invoice_items (
            invoice_id, service_id, item_description, item_description_ar,
            quantity, unit_price, total_price, currency, created_by, updated_by, created_at
        ) VALUES (?, ?, 'مواد مستهلكة', ?, ?, ?, ?, 'USD', ?, ?, NOW())
    ");
    $pmStmt = $pdo->prepare("
        INSERT INTO procedure_materials (
            procedure_id, inventory_item_id, quantity, unit_price, material_name,
            total_price, invoice_id, invoice_item_id, notes, created_by, created_at
        ) VALUES (NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
    ");
    $txStmt = $pdo->prepare("
        INSERT INTO inventory_transactions (
            transaction_type, item_id, quantity, unit_cost, total_cost,
            reference_id, reference_type, transaction_date, created_by, created_at, notes
        ) VALUES ('SALE', ?, ?, ?, ?, ?, 'SALE_INVOICE', CURDATE(), ?, NOW(), ?)
    ");
    $stockStmt = $pdo->prepare("UPDATE inventory_items SET current_stock = current_stock - ? WHERE id = ?");
    $msStmt = $pdo->prepare("
        INSERT INTO material_sales (
            invoice_id, invoice_item_id, procedure_materials_id, inventory_item_id,
            material_name, quantity, unit_price, total_price, cost_price, profit,
            patient_id, invoice_number, created_by, created_at
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
    ");

    $materialsTotal = 0.0;
    foreach ($materials as $m) {
        $qty = (float)$m['quantity'];
        $price = (float)$m['unit_price'];
        $lineTotal = $qty * $price;
        $cost = (float)($m['item_cost_price'] ?? 0);
        $profit = ($price - $cost) * $qty;
        $name = $m['display_name'] ?: ($m['material_name_ar'] ?: 'مادة');
        $invItemId = !empty($m['inventory_item_id']) ? (int)$m['inventory_item_id'] : null;
        $pmNotes = "فاتورة {$invoiceNumber} - مريض {$patientName}";
        $txNotes = "مخرجات مادة: {$name} | فاتورة {$invoiceNumber} | مريض {$patientName}";

        $itemStmt->execute([
            $invoiceId,
            (int)$m['service_id'],
            $name,
            $qty, $price, $lineTotal,
            (int)$userId,
            (int)$userId
        ]);
        $invoiceItemId = $pdo->lastInsertId();

        $pmStmt->execute([
            $invItemId,
            $qty, $price, $name,
            $lineTotal,
            $invoiceId,
            $invoiceItemId,
            $pmNotes,
            (int)$userId
        ]);
        $procedureMaterialId = $pdo->lastInsertId();

        if ($invItemId) {
            $stockStmt->execute([$qty, $invItemId]);
            $txStmt->execute([
                $invItemId,
                -$qty, $price, $lineTotal,
                $invoiceId,
                (int)$userId,
                $txNotes
            ]);
        }

        $msStmt->execute([
            $invoiceId,
            $invoiceItemId,
            $procedureMaterialId,
            $invItemId,
            $name,
            $qty, $price, $lineTotal, $cost, $profit,
            $patientId, $invoiceNumber,
            (int)$userId
        ]);

        $materialsTotal += $lineTotal;
    }
    return $materialsTotal;
}

/**
 * إرجاع مواد فاتورة ملغاة إلى المستودع (أو جدول المواد إن لم تكن مرتبطة بصنف مخزون):
 *  - إعادة الكمية إلى inventory_items.current_stock.
 *  - تسجيل حركة RETURN في inventory_transactions.
 *  - تعليم صفوف material_sales كـ ملغاة (cancelled_at) لمنع الإرجاع المزدوج.
 *  - إلغاء سند/أسندة عائد المواد (receivables MATERIAL_SALE) المرتبطة.
 *
 * @return float إجمالي قيمة المواد المُعادة (0 إن لم توجد مواد)
 */
function returnInvoiceMaterialsToStock($pdo, $invoiceId, $userId) {
    $invoiceId = (int)$invoiceId;
    $stmt = $pdo->prepare("
        SELECT * FROM material_sales
        WHERE invoice_id = ? AND cancelled_at IS NULL
    ");
    $stmt->execute([$invoiceId]);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (empty($rows)) return 0.0;

    $stockStmt = $pdo->prepare("UPDATE inventory_items SET current_stock = current_stock + ? WHERE id = ?");
    $txStmt = $pdo->prepare("
        INSERT INTO inventory_transactions (
            transaction_type, item_id, quantity, unit_cost, total_cost,
            reference_id, reference_type, transaction_date, created_by, created_at, notes
        ) VALUES ('RETURN', ?, ?, ?, ?, ?, 'ADJUSTMENT', CURDATE(), ?, NOW(), ?)
    ");
    $cancelMs = $pdo->prepare("UPDATE material_sales SET cancelled_at = NOW(), cancelled_by = ? WHERE id = ?");

    $returnedTotal = 0.0;
    $receiptIds = [];
    foreach ($rows as $r) {
        $qty = (float)$r['quantity'];
        $cost = (float)$r['cost_price'];
        $invItemId = !empty($r['inventory_item_id']) ? (int)$r['inventory_item_id'] : null;

        if ($invItemId) {
            $stockStmt->execute([$qty, $invItemId]);
            $txStmt->execute([
                $invItemId,
                $qty, $cost, $cost * $qty,
                $invoiceId,
                (int)$userId,
                "إرجاع مادة للفرع عند إلغاء الفاتورة: {$r['material_name']} | فاتورة {$r['invoice_number']}"
            ]);
        }

        $cancelMs->execute([(int)$userId, (int)$r['id']]);

        if (!empty($r['receipt_id']) && !in_array((int)$r['receipt_id'], $receiptIds, true)) {
            $receiptIds[] = (int)$r['receipt_id'];
        }
        $returnedTotal += (float)$r['total_price'];
    }

    if (!empty($receiptIds)) {
        $ph = implode(',', array_fill(0, count($receiptIds), '?'));
        $pdo->prepare("
            UPDATE receivables
            SET status = 'CANCELLED',
                notes = CONCAT(IFNULL(notes, ''), ' [ملغاة بإلغاء الفاتورة]'),
                updated_at = NOW()
            WHERE id IN ($ph)
        ")->execute($receiptIds);
    }

    return $returnedTotal;
}

/**
 * ملخص مالي موحّد (مصدر حقيقة واحد) - أساس نقدي.
 * يعالج الازدواجية:
 *  - MATERIAL_SALE غير مدرج في receivables (تُحسب إيرادات المواد من جدول material_sales مباشرة).
 *  - ADVANCE يُحسب كتحصيل نقدي (دفعة تحت الحساب) ومرة واحدة فقط.
 *  - EXCHANGE_OUT / REFUND تُطرح كمبالغ مستردة (خارج النقد).
 *  - العمولات تُستخرج من doctor_revenues؛ إيراد المواد من material_sales.
 *
 * @param string $userScope شرط SQL إضافي للنطاق (مثل AND created_by = N) - يُمرّر كما هو من صفحات التقارير.
 */
function getFinancialSummary($pdo, $date_from, $date_to, $scopes = []) {
    $date_from = $date_from ?: date('Y-m-d');
    $date_to = $date_to ?: date('Y-m-d');
    // دعم التوافق مع الاستدعاء القديم (سلسلة نطاق واحدة)
    if (is_string($scopes)) {
        $scopes = ['receivables' => $scopes, 'payments' => $scopes];
    }
    $scopes += ['receivables' => '', 'payments' => '', 'material' => '', 'commission' => ''];
    $scopeR = $scopes['receivables']; // نطاق المقبوضات (الإيرادات)
    $scopeP = $scopes['payments'];    // نطاق الدفعات الواردة (الإيرادات)
    $scopeM = $scopes['material'];     // نطاق مبيعات المواد (مرتبطة بفاتورة الطبيب)
    $scopeC = $scopes['commission'];  // نطاق عمولات الطبيب
    // المصروفات تبقى عامة (غير مرتبطة بطبيب)

    // استبعاد سندات "تطبيق الدفعة تحت الحساب" من التحصيل النقدي:
    // هذه السندات تُنشأ عند اقتطاع رصيد مسبق من فاتورة، وهي تعيد استخدام نقد سبق احتسابه
    // وقت استلام الدفعة المقدمة (ADVANCE)، فلا تمثّل نقدًا جديدًا (تجنّب الازدواجية).
    $creditApplied = "SELECT receivable_id FROM patient_credit_consumptions WHERE receivable_id IS NOT NULL";

    $col = function($sql, $params) use ($pdo) {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return (float)$st->fetchColumn();
    };

    $cnt = function($sql, $params) use ($pdo) {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return (int)$st->fetchColumn();
    };

    // التحصيل النقدي الداخل: payments وارد + receivables (PAYMENT/ADVANCE) غير المربوطة
    // يُستبعد منهما سندات تطبيق الرصيد المقدم (لا نقد جديد)
    $cashPayments = $col("
        SELECT COALESCE(SUM(p.amount_in_base_currency),0)
        FROM payments p
        WHERE p.direction='INCOMING' AND p.status='COMPLETED' AND p.deleted_at IS NULL $scopeP
          AND p.receivable_id NOT IN ($creditApplied)
          AND DATE(p.payment_date) BETWEEN ? AND ?
    ", [$date_from, $date_to]);

    $cashReceivables = $col("
        SELECT COALESCE(SUM(r.amount_in_usd),0)
        FROM receivables r
        WHERE r.status='COMPLETED' AND r.deleted_at IS NULL $scopeR
          AND r.payment_id IS NULL
          AND r.transaction_type IN ('PAYMENT','ADVANCE')
          AND r.id NOT IN ($creditApplied)
          AND DATE(r.payment_date) BETWEEN ? AND ?
    ", [$date_from, $date_to]);

    $collections = $cashPayments + $cashReceivables;

    // المبالغ المستردة (خارج النقد)
    // القيمة المطلقة لأن بعض السندات القديمة سُجّلت بإشارة سالبة؛
    // المسترد يُطرح من التحصيل، فلو تُرك سالبًا لرفع الإيراد خطأً (تدقيق 2026-11-20).
    $refunds = $col("
        SELECT COALESCE(SUM(ABS(r.amount_in_usd)),0)
        FROM receivables r
        WHERE r.status='COMPLETED' AND r.deleted_at IS NULL $scopeR
          AND r.payment_id IS NULL
          AND r.transaction_type IN ('EXCHANGE_OUT','REFUND')
          AND r.id NOT IN (SELECT reversal_receipt_id FROM patient_credit_consumptions WHERE reversal_receipt_id IS NOT NULL)
          AND DATE(r.payment_date) BETWEEN ? AND ?
    ", [$date_from, $date_to]);

    $revenue = $collections - $refunds;

    // عدد عمليات التحصيل (للعرض فقط)
    $revenueCount = $cnt("
        SELECT COUNT(*)
        FROM payments p
        WHERE p.direction='INCOMING' AND p.status='COMPLETED' AND p.deleted_at IS NULL $scopeP
          AND p.receivable_id NOT IN ($creditApplied)
          AND DATE(p.payment_date) BETWEEN ? AND ?
    ", [$date_from, $date_to])
    + $cnt("
        SELECT COUNT(*)
        FROM receivables r
        WHERE r.status='COMPLETED' AND r.deleted_at IS NULL $scopeR
          AND r.payment_id IS NULL
          AND r.transaction_type IN ('PAYMENT','ADVANCE')
          AND r.id NOT IN ($creditApplied)
          AND DATE(r.payment_date) BETWEEN ? AND ?
    ", [$date_from, $date_to]);

    // الدفعات المقدمة المستلمة (تحت الحساب) - جزء من collections
    $advancesReceived = $col("
        SELECT COALESCE(SUM(r.amount_in_usd),0)
        FROM receivables r
        WHERE r.status='COMPLETED' AND r.deleted_at IS NULL $scopeR
          AND r.payment_id IS NULL AND r.transaction_type='ADVANCE'
          AND r.id NOT IN ($creditApplied)
          AND DATE(r.payment_date) BETWEEN ? AND ?
    ", [$date_from, $date_to]);

    // المصروفات (أساس نقدي = النقد الفعلي المسدّد خلال الفترة):
    //  - تشغيلية: من operating_expenses حسب تاريخ الصرف
    //  - موردون: من payments الصادرة (SUPPLIER) حسب تاريخ الدفع — وليس supplier_invoices.paid_amount
    //    (الأخير قيمة تراكمية مرتبطة بتاريخ الفاتورة لا بتاريخ السداد => يخلّ بالفترة)
    $opEx = $col("
        SELECT COALESCE(SUM(amount_in_base_currency),0)
        FROM operating_expenses
        WHERE 1=1 AND approval_status='APPROVED' AND DATE(expense_date) BETWEEN ? AND ?
    ", [$date_from, $date_to]);

    $supplier = $col("
        SELECT COALESCE(SUM(amount_in_base_currency),0)
        FROM payments
        WHERE direction='OUTGOING' AND status='COMPLETED' AND deleted_at IS NULL AND approval_status='APPROVED'
          AND source_type='SUPPLIER'
          AND DATE(payment_date) BETWEEN ? AND ?
    ", [$date_from, $date_to]);

    $otherOut = $col("
        SELECT COALESCE(SUM(amount_in_base_currency),0)
        FROM payments
        WHERE direction='OUTGOING' AND status='COMPLETED' AND deleted_at IS NULL AND approval_status='APPROVED'
          AND source_type NOT IN ('EXPENSE','SUPPLIER')
          AND DATE(payment_date) BETWEEN ? AND ?
    ", [$date_from, $date_to]);

    $expenses = $opEx + $supplier + $otherOut;
    $expenseCount = $cnt("
        SELECT COUNT(*) FROM operating_expenses
        WHERE 1=1 AND approval_status='APPROVED' AND DATE(expense_date) BETWEEN ? AND ?
    ", [$date_from, $date_to])
    + $cnt("
        SELECT COUNT(*) FROM payments
        WHERE direction='OUTGOING' AND status='COMPLETED' AND deleted_at IS NULL AND approval_status='APPROVED'
          AND source_type='SUPPLIER' AND DATE(payment_date) BETWEEN ? AND ?
    ", [$date_from, $date_to])
    + $cnt("
        SELECT COUNT(*) FROM payments
        WHERE direction='OUTGOING' AND status='COMPLETED' AND deleted_at IS NULL AND approval_status='APPROVED'
          AND source_type NOT IN ('EXPENSE','SUPPLIER') AND DATE(payment_date) BETWEEN ? AND ?
    ", [$date_from, $date_to]);
    $net = $revenue - $expenses;

    // إيراد المواد (من material_sales مباشرة - لا ازدواجية مع receivables)
    // محمي تحسبًا لغياب الجدول في بعض البيئات
    try {
        $materialRevenue = $col("
            SELECT COALESCE(SUM(total_price),0)
            FROM material_sales
            WHERE cancelled_at IS NULL $scopeM AND DATE(created_at) BETWEEN ? AND ?
        ", [$date_from, $date_to]);
    } catch (Exception $e) {
        $materialRevenue = 0;
    }

    // عمولات الأطباء (مُصفّاة لطبيب الجلسة إن وُجد النطاق)
    try {
        $commission = $col("
            SELECT COALESCE(SUM(commission_amount),0)
            FROM doctor_revenues
            WHERE 1=1 $scopeC AND DATE(created_at) BETWEEN ? AND ?
        ", [$date_from, $date_to]);
    } catch (Exception $e) {
        $commission = 0;
    }

    // الرصيد الدائن المتبقي تحت الحساب
    $creditBalance = $col("
        SELECT COALESCE(SUM(remaining_usd),0)
        FROM patient_credits
        WHERE deleted_at IS NULL AND status != 'CONSUMED'
    ", []);

    return [
        'collections'       => $collections,
        'refunds'           => $refunds,
        'revenue'           => $revenue,
        'revenue_count'     => $revenueCount,
        'advances_received' => $advancesReceived,
        'expenses'          => $expenses,
        'expense_count'     => $expenseCount,
        'net_profit'        => $net,
        'profit_margin'     => $revenue > 0 ? ($net / $revenue) * 100 : 0,
        'material_revenue'  => $materialRevenue,
        'commission'        => $commission,
        'credit_balance'    => $creditBalance,
    ];
}

/**
 * الحصول على قيمة إعداد من loadAllSystemSettings بشكل آمن
 */
function getSettingValue($settings, $key, $default = '') {
    if (isset($settings[$key]) && is_array($settings[$key])) {
        return $settings[$key]['value'] ?? $default;
    }
    if (isset($settings[$key])) {
        return $settings[$key];
    }
    return $default;
}

/* ============================================================
   اكتمال بيانات الصرف — المثلث الذهبي (قيد + مستند + اعتماد)
   ============================================================ */

/** أنواع مستندات الإثبات المسموحة */
function expense_doc_types(): array {
    return [
        'TAX_INVOICE'        => 'فاتورة ضريبية',
        'DISBURSEMENT_ORDER' => 'إذن صرف / أمر دفع',
        'RECEIPT_REPORT'     => 'تقرير استلام',
        'CONTRACT'           => 'عقد / اتفاقية',
        'STATEMENT'          => 'كشف حساب / فاتورة خدمات',
        'BANK_SLIP'          => 'إشعار بنكي / حوالة',
        'PAYROLL'            => 'مسير رواتب موقّع',
        'AMORTIZATION'       => 'جدول أقساط / استهلاك',
        'OTHER'              => 'مستند أخرى',
    ];
}

/** مستويات الاعتماد المطلوبة لمبلغ معين (بUSD) */
function expense_required_levels(float $amountUsd): array {
    $levels = [];
    if ((int)getSystemSetting('expense_require_supervisor', 'expenses', 0) === 1) {
        $levels[] = 'SUPERVISOR';
    }
    $levels[] = 'ACCOUNTANT';
    $threshold = (float)getSystemSetting('expense_gm_threshold', 'expenses', 1000);
    if ($amountUsd >= $threshold) $levels[] = 'GENERAL_MANAGER';
    return $levels;
}

function expense_status_label(?string $s): array {
    switch ($s) {
        case 'DRAFT':             return ['مسودة', 'secondary'];
        case 'PENDING_APPROVAL':  return ['بانتظار الاعتماد', 'warning'];
        case 'APPROVED':          return ['معتمد', 'success'];
        case 'REJECTED':          return ['مرفوض', 'danger'];
        default:                  return [(string)$s, 'secondary'];
    }
}

/** مرفقات سند صرف (غير المحذوفة) */
function expense_attachments(PDO $pdo, string $parentTable, int $parentId): array {
    try {
        $st = $pdo->prepare("SELECT * FROM expense_attachments
                             WHERE parent_table=? AND parent_id=? AND deleted_at IS NULL
                             ORDER BY id ASC");
        $st->execute([$parentTable, $parentId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) { error_log('expense_attachments: '.$e->getMessage()); return []; }
}

/** خريطة اعتمادات مجموعة سندات: [parent_id => [level => row]] */
function expense_approvals_map(PDO $pdo, string $parentTable, array $ids): array {
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if (!$ids) return [];
    $in = implode(',', $ids);
    try {
        $rows = $pdo->query("SELECT * FROM expense_approvals
                             WHERE parent_table='{$parentTable}' AND parent_id IN ($in)")
                    ->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) { error_log('expense_approvals_map: '.$e->getMessage()); return []; }
    $map = [];
    foreach ($rows as $r) { $map[(int)$r['parent_id']][$r['level']] = $r; }
    return $map;
}

/**
 * مؤشر الاكتمال (المثلث الذهبي):
 *  القيد الأساسي 40% | مستند إثبات واحد على الأقل 30% | اكتمال الاعتمادات 30%
 * @return array{percent:int, missing:array<string>}
 */
function expense_completeness(array $row, int $attachCount, array $approvalRows): array {
    $missing = [];
    $pct = 0;

    // 1) القيد الأساسي (40)
    $baseOk = !empty($row['expense_date']) && (float)($row['amount'] ?? 0) > 0
           && !empty($row['expense_category_id'])
           && trim((string)($row['description_ar'] ?? $row['description'] ?? '')) !== ''
           && trim((string)($row['beneficiary'] ?? '')) !== '';
    if ($baseOk) $pct += 40; else $missing[] = 'بيانات القيد الأساسية (تاريخ/مبلغ/فئة/بيان/مستفيد)';

    // 2) المستند المؤيد (30)
    if ($attachCount > 0) $pct += 30; else $missing[] = 'مستند إثبات (فاتورة/إذن صرف/عقد...)';

    // 3) الاعتمادات (30)
    $amountUsd = (float)($row['amount_in_base_currency'] ?? 0);
    $required  = expense_required_levels($amountUsd);
    $allApproved = true;
    foreach ($required as $lvl) {
        $a = $approvalRows[$lvl] ?? null;
        if (!$a || $a['action'] !== 'APPROVED') { $allApproved = false; break; }
    }
    if ($allApproved) $pct += 30; else $missing[] = 'اكتمال سلسلة الاعتماد';

    return ['percent' => min(100, $pct), 'missing' => $missing];
}

/** لون ثابت لكل عملة (وأي عملة غير معروفة تأخذ لوناً مولّداً من رمزها) */
function receivables_ccy_color(string $code): string {
    static $map = [
        'USD' => '#198754', 'SYP' => '#dc3545', 'TRY' => '#0d6efd',
        'EUR' => '#6f42c1', 'SAR' => '#fd7e14', 'AED' => '#20c997',
        'GBP' => '#d63384', 'QAR' => '#adb5bd', 'KWD' => '#0dcaf0',
    ];
    $code = strtoupper(trim($code));
    return $map[$code] ?? sprintf('#%06X', crc32($code) & 0xFFFFFF);
}

/**
 * صياغة وقت نسبي (منذ دقائق/ساعات/أيام) — عامة لكل الصفحات.
 * تُعرَّف هنا لأن صفحات مثل inventory_views.php تستدعيها دون تحميل notifications.php.
 */
if (!function_exists('timeAgo')) {
    function timeAgo($dateStr) {
        if (!$dateStr) return '';
        try {
            $d = new DateTime($dateStr);
        } catch (Exception $e) {
            return '';
        }
        $diff = time() - $d->getTimestamp();
        if ($diff < 60) return 'الآن';
        if ($diff < 3600) return floor($diff / 60) . ' دقيقة';
        if ($diff < 86400) return floor($diff / 3600) . ' ساعة';
        return $d->format('d M');
    }
}
