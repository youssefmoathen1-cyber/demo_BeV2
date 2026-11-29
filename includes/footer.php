<?php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

$current_year = date('Y');

// قيم افتراضية احتياطية فقط (تُستبدل ببيانات جدول system_settings)
$footer_name = 'نظام MMC التجريبي';
$footer_version = '1.0.0';
$footer_email = '';
$footer_phone = '';
$footer_address = '';

/**
 * دالة مساعدة للحصول على قيمة الإعداد بشكل آمن
 * @param array $settings مصفوفة الإعدادات من loadAllSystemSettings()
 * @param string $key مفتاح الإعداد
 * @param mixed $default القيمة الافتراضية
 * @return mixed
 */
function getSettingValueSafe($settings, $key, $default = '') {
    if (!isset($settings[$key])) {
        return $default;
    }
    // إذا كانت القيمة مصفوفة (من loadAllSystemSettings) خذ value
    if (is_array($settings[$key])) {
        return $settings[$key]['value'] ?? $default;
    }
    // وإلا ارجع القيمة مباشرة
    return $settings[$key];
}

try {
    if (function_exists('loadAllSystemSettings')) {
        $allSettings = loadAllSystemSettings();

        // جلب كل بيانات الفوتر من جدول system_settings
        $footer_name = getSettingValueSafe($allSettings, 'clinic_name_ar', $footer_name);
        if (trim((string)$footer_name) === '') {
            $footer_name = getSettingValueSafe($allSettings, 'system_name_ar', $footer_name);
        }
        $footer_version = getSettingValueSafe($allSettings, 'system_version', $footer_version);
        $footer_email   = getSettingValueSafe($allSettings, 'clinic_email', $footer_email);
        $footer_phone   = getSettingValueSafe($allSettings, 'clinic_phone', $footer_phone);
        $footer_address = getSettingValueSafe($allSettings, 'clinic_address', $footer_address);
    }
} catch (Exception $e) {
    // في حالة حدوث خطأ، استخدم القيم الافتراضية
    error_log('Footer: خطأ في تحميل إعدادات النظام: ' . $e->getMessage());
}
?>

<footer class="clinic-footer" style="border-top:1px solid var(--border-color,rgba(255,255,255,0.08));">
    <div class="footer-content">
        <div class="footer-info">
            <span class="footer-copyright">
                <i class="fas fa-copyright me-1"></i> <?php echo $current_year; ?> 
                <strong><?php echo htmlspecialchars((string)$footer_name); ?></strong>
            </span>
            <span class="d-none d-sm-inline text-muted mx-1">•</span>
            <span class="footer-version">
                <i class="fas fa-code-branch me-1"></i> الإصدار <?php echo htmlspecialchars((string)$footer_version); ?>
            </span>
        </div>
        <div class="footer-contact">
            <?php if (trim((string)$footer_address) !== ''): ?>
            <span class="footer-address"><i class="fas fa-map-marker-alt me-1"></i> <?php echo htmlspecialchars((string)$footer_address); ?></span>
            <?php endif; ?>
            <?php if (trim((string)$footer_phone) !== ''): ?>
            <a href="https://api.whatsapp.com/send?phone=<?php echo preg_replace('/[^0-9]/', '', $footer_phone); ?>" class="footer-link" target="_blank" rel="noopener" title="واتساب"><i class="fab fa-whatsapp"></i></a>
            <span class="footer-phone"><i class="fas fa-phone-alt me-1"></i> <?php echo htmlspecialchars((string)$footer_phone); ?></span>
            <?php endif; ?>
            <?php if (trim((string)$footer_email) !== ''): ?>
            <a href="mailto:<?php echo htmlspecialchars((string)$footer_email); ?>" class="footer-link" title="البريد"><i class="fas fa-envelope"></i></a>
            <?php endif; ?>
        </div>
    </div>
</footer>

</main>
<?php if (getSettingValueSafe($allSettings, 'ai_widget_enabled', '') === '1'): ?>
<!-- AI chat widget disabled -->
<!-- <script src="<?php echo BASE_URL; ?>/assets/js/ai_chat.js"></script> -->
<?php endif; ?>
<?php if (!empty($_SESSION['user_id'])): ?>
<script>window.__SESSION_LIFETIME__ = <?php echo (isset($GLOBALS['session_lifetime']) ? (int)$GLOBALS['session_lifetime'] : 1800); ?>;</script>
<script src="<?php echo BASE_URL; ?>/assets/js/session_guard.js"></script>
<?php endif; ?>
<script>
/* نقل كل النوافذ المنبثقة إلى body لتفادي احتوائها من بطاقات ذات backdrop-filter/overflow (مما يمنع ظهور محتواها) */
document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('.modal').forEach(function(m) {
        if (m.parentNode !== document.body) document.body.appendChild(m);
    });
    // تلميحات Bootstrap للأزرار التي تحوي title بدل التلميح الأصلي البطيء
    if (window.bootstrap && bootstrap.Tooltip) {
        document.querySelectorAll('[data-bs-toggle="tooltip"], .tp-btn[title], .action-btn[title], .header-icon-btn[title], .header-user-btn[title], .btn[title]').forEach(function(el) {
            if (!bootstrap.Tooltip.getInstance(el)) {
                new bootstrap.Tooltip(el, { trigger: 'hover focus' });
            }
        });
    }
});
</script>
</body>
</html>