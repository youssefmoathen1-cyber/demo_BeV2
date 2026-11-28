<?php
/**
 * تنفيذ ملف Migration للرواتب
 * تشغيل: php migrations/run_migration.php
 */

require_once __DIR__ . '/../config/config.php';

try {
    echo "🔄 جاري تنفيذ ملف Migration...\n\n";
    
    // قراءة ملف SQL
    $sqlFile = __DIR__ . '/2026_06_02_payroll_system_enhancement.sql';
    if (!file_exists($sqlFile)) {
        die("❌ ملف Migration غير موجود: $sqlFile\n");
    }
    
    $sql = file_get_contents($sqlFile);
    
    // تقسيم الـ SQL إلى عدة استعلامات
    // إزالة التعليقات والأسطر الفارغة
    $sql = preg_replace('/--.*$/m', '', $sql); // إزالة التعليقات
    $sql = preg_replace('/\/\*.*?\*\//s', '', $sql); // إزالة تعليقات متعددة الأسطر
    
    // تقسيم حسب DELIMITER (لتجاوز الإجراءات المخزنة)
    $statements = explode(';', $sql);
    
    $successCount = 0;
    $errorCount = 0;
    
    foreach ($statements as $statement) {
        $statement = trim($statement);
        if (empty($statement)) {
            continue;
        }
        
        // تحديد DELIMITER الجديد
        if (strpos($statement, 'DELIMITER') === 0) {
            continue;
        }
        
        try {
            $pdo->exec($statement);
            $successCount++;
            echo "✅ تنفيذ بنجاح\n";
        } catch (Exception $e) {
            // بعض الأخطاء طبيعية (مثل إذا كان الجدول موجوداً بالفعل)
            if (strpos($e->getMessage(), 'already exists') !== false) {
                echo "ℹ️  الجدول موجود بالفعل (تم تخطيه)\n";
                $successCount++;
            } else {
                echo "❌ خطأ: " . $e->getMessage() . "\n";
                $errorCount++;
            }
        }
    }
    
    echo "\n" . str_repeat("=", 50) . "\n";
    echo "✅ تم التنفيذ بنجاح!\n";
    echo "✅ الجداول المُنشأة: $successCount\n";
    
    if ($errorCount > 0) {
        echo "⚠️  أخطاء: $errorCount\n";
    }
    
    echo str_repeat("=", 50) . "\n";
    
} catch (Exception $e) {
    echo "❌ خطأ: " . $e->getMessage() . "\n";
    exit(1);
}
?>
