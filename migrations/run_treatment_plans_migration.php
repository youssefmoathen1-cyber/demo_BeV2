<?php
/**
 * ملف مؤقت لتشغيل الهجرة الجديدة
 */

// يتطلب الاتصال بقاعدة البيانات مباشرة
require_once __DIR__ . '/../config/config.php';

echo "=== تطبيق الخطط العلاجية الشاملة ===\n\n";

require_once __DIR__ . '/2026_11_07_130000_comprehensive_treatment_plans.php';

echo "\n✓ اكتملت جميع الهجرات!\n";
