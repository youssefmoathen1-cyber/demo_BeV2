<?php
/**
 * Daily script: sends reminders for completed visits without invoices
 * Run via Task Scheduler daily (recommended: 8:00 AM)
 * 
 * Usage: php scripts/daily_invoice_reminder.php
 *
 * Note: Must set session user_id BEFORE loading config.php
 * to bypass the authentication redirect.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
$_SESSION['user_id'] = 1; // مستخدم النظام
$_SESSION['role_key'] = 'SUPER_ADMIN';
$_SESSION['last_activity'] = time();

require_once __DIR__ . '/../config/config.php';

// إنشاء الجدول إن لم يكن موجوداً
$pdo->exec("
    CREATE TABLE IF NOT EXISTS `visit_invoice_reminders` (
        `id` int AUTO_INCREMENT PRIMARY KEY,
        `visit_id` int NOT NULL,
        `visit_number` varchar(100) NOT NULL,
        `patient_name` varchar(200) NOT NULL,
        `last_reminded_at` timestamp NULL,
        `reminder_count` int DEFAULT 0,
        `is_resolved` tinyint(1) DEFAULT 0,
        `resolved_at` timestamp NULL,
        `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
        `updated_at` timestamp ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY `idx_visit` (`visit_id`),
        KEY `idx_resolved` (`is_resolved`),
        KEY `idx_last_reminded` (`last_reminded_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

try {
    echo "[" . date('Y-m-d H:i:s') . "] Invoice reminder check started\n";
    
    // جلب جميع التذكيرات غير المحلولة
    $reminders = $pdo->query("
        SELECT r.*, v.status as visit_status, v.doctor_id
        FROM visit_invoice_reminders r
        LEFT JOIN patient_visits v ON r.visit_id = v.id
        WHERE r.is_resolved = 0
    ")->fetchAll(PDO::FETCH_ASSOC);
    
    if (empty($reminders)) {
        echo "[" . date('Y-m-d H:i:s') . "] No unresolved reminders found.\n";
        exit(0);
    }
    
    $sentCount = 0;
    $resolvedCount = 0;
    $removedCount = 0;
    
    foreach ($reminders as $reminder) {
        $visitId = $reminder['visit_id'];
        
        // التحقق من وجود فاتورة مرتبطة بالزيارة
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM invoices WHERE visit_id = ? AND deleted_at IS NULL");
        $stmt->execute([$visitId]);
        $hasInvoice = (int)$stmt->fetchColumn() > 0;
        
        // التحقق من حالة الزيارة
        $visitCancelled = ($reminder['visit_status'] !== 'COMPLETED');
        
        if ($hasInvoice || $visitCancelled) {
            // تم إنشاء فاتورة أو الزيارة لم تعد مكتملة - نحل التذكير
            $pdo->prepare("UPDATE visit_invoice_reminders SET is_resolved = 1, resolved_at = NOW() WHERE id = ?")
                ->execute([$reminder['id']]);
            $resolvedCount++;
            echo "  Resolved reminder #{$reminder['id']} (visit {$reminder['visit_number']}): " 
                . ($hasInvoice ? "invoice created" : "visit {$reminder['visit_status']}") . "\n";
            continue;
        }
        
        // إرسال الإشعار للطبيب
        $stmt = $pdo->prepare("SELECT id FROM users WHERE employee_id = ? AND is_active = 1 AND deleted_at IS NULL");
        $stmt->execute([$reminder['doctor_id']]);
        $doctorUserIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
        
        $subject = "تذكير: زيارة مكتملة بدون فاتورة";
        $message = "الزيارة رقم: {$reminder['visit_number']}\n"
                 . "المريض: {$reminder['patient_name']}\n"
                 . "تم إكمالها منذ " . $reminder['reminder_count'] . " يوم (بدون فاتورة).\n"
                 . "يرجى متابعة إنشاء الفاتورة أو تحويل الزيارة لمجانية.";
        
        $senderUserId = 1; // مستخدم النظام
        
        foreach ($doctorUserIds as $uid) {
            notifyDoctor($pdo, $senderUserId, (int)$uid, $subject, $message);
        }
        
        // إشعار مستخدمي الاستقبال والمحاسبة والإدارة — عبر مصدر الدور الموحّد
        $stmt = $pdo->query("
            SELECT DISTINCT u.id, e.employee_type,
                (SELECT r.role_key FROM roles r WHERE r.id = u.role_id) as role_key
            FROM users u
            LEFT JOIN employees e ON u.employee_id = e.id OR u.id = e.user_id
            WHERE u.is_active = 1 AND u.deleted_at IS NULL
        ");
        $notifyUserIds = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (in_array(mmcRoleKeyGroup($row['role_key']), ['RECEPTIONIST', 'ACCOUNTANT', 'ADMIN'], true)) {
                $notifyUserIds[] = $row['id'];
            }
        }
        
        foreach ($notifyUserIds as $uid) {
            if ((int)$uid === $senderUserId) continue;
            notifyDoctor($pdo, $senderUserId, (int)$uid, $subject, $message);
        }
        
        // تحديث وقت التذكير وعدده
        $pdo->prepare("UPDATE visit_invoice_reminders SET last_reminded_at = NOW(), reminder_count = reminder_count + 1 WHERE id = ?")
            ->execute([$reminder['id']]);
        
        $sentCount++;
        echo "  Sent reminder #{$reminder['id']} for visit {$reminder['visit_number']} (reminder #{$reminder['reminder_count']})\n";
    }
    
    echo "[" . date('Y-m-d H:i:s') . "] Summary: $sentCount reminders sent, $resolvedCount resolved\n";
    
} catch (Exception $e) {
    echo "[" . date('Y-m-d H:i:s') . "] Error: " . $e->getMessage() . "\n";
    error_log("daily_invoice_reminder error: " . $e->getMessage());
}
