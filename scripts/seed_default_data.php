<?php
/**
 * بيانات افتراضية للرواتب وإعدادات الحضور
 */
require_once __DIR__ . '/../config/database.php';

try {
    // ============================================
    // 1. إنشاء/تحديث employee_salaries
    // ============================================
    echo "🔄 تحديث بيانات الرواتب...\n";

    // يوسف مؤذن (ID:1) - راتب شهري → salary_system_id=1 (Fixed Salary)
    upsertSalary($pdo, 1, [
        'salary_system_id' => 1,
        'base_salary' => 1500.00,
        'hourly_rate' => 0,
        'commission_rate' => 0,
        'commission_type' => 'COLLECTED',
        'notes' => 'راتب شهري'
    ]);

    // رهام اسود (ID:9) - ساعي فقط → salary_system_id=2 (Hourly Rate)
    upsertSalary($pdo, 9, [
        'salary_system_id' => 2,
        'base_salary' => 0,
        'hourly_rate' => 10.00,
        'commission_rate' => 0,
        'commission_type' => 'COLLECTED',
        'notes' => 'أجر بالساعة'
    ]);

    // رنيم عوض (ID:8) - ساعي فقط → salary_system_id=2 (Hourly Rate)
    upsertSalary($pdo, 8, [
        'salary_system_id' => 2,
        'base_salary' => 0,
        'hourly_rate' => 10.00,
        'commission_rate' => 0,
        'commission_type' => 'COLLECTED',
        'notes' => 'أجر بالساعة'
    ]);

    // ربا الاسعد (ID:33) - ساعي + عمولة → salary_system_id=2 (Hourly) + commission
    upsertSalary($pdo, 33, [
        'salary_system_id' => 2,
        'base_salary' => 0,
        'hourly_rate' => 10.00,
        'commission_rate' => 50.00,
        'commission_type' => 'PROCEDURE',
        'notes' => 'أجر بالساعة مع عمولة'
    ]);

    echo "✅ تم تحديث بيانات الرواتب\n\n";

    // ============================================
    // 2. تحديث إعدادات الحضور
    // ============================================
    echo "🔄 تحديث إعدادات الحضور...\n";

    $settings = [
        1 => ['enable_attendance_tracking' => 1, 'monthly_working_hours' => 280, 'overtime_rate' => 1.5, 'late_penalty_per_hour' => 10.00, 'monthly_permission_hours' => 4],
        9 => ['enable_attendance_tracking' => 1, 'monthly_working_hours' => 280, 'overtime_rate' => 1.5, 'late_penalty_per_hour' => 10.00, 'monthly_permission_hours' => 4],
        8 => ['enable_attendance_tracking' => 1, 'monthly_working_hours' => 280, 'overtime_rate' => 1.5, 'late_penalty_per_hour' => 10.00, 'monthly_permission_hours' => 4],
        33 => ['enable_attendance_tracking' => 1, 'monthly_working_hours' => 280, 'overtime_rate' => 1.5, 'late_penalty_per_hour' => 10.00, 'monthly_permission_hours' => 4],
    ];

    foreach ($settings as $empId => $vals) {
        $stmt = $pdo->prepare("SELECT id FROM employee_attendance_settings WHERE employee_id = ? AND is_active = 1");
        $stmt->execute([$empId]);
        $existing = $stmt->fetch();

        if ($existing) {
            $stmt = $pdo->prepare("
                UPDATE employee_attendance_settings SET
                    monthly_working_hours = ?,
                    overtime_rate = ?,
                    late_penalty_per_hour = ?,
                    monthly_permission_hours = ?,
                    enable_attendance_tracking = ?
                WHERE id = ?
            ");
            $stmt->execute([$vals['monthly_working_hours'], $vals['overtime_rate'], $vals['late_penalty_per_hour'], $vals['monthly_permission_hours'], $vals['enable_attendance_tracking'], $existing['id']]);
            echo "  ✅ الموظف $empId: تم تحديث الإعدادات\n";
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO employee_attendance_settings 
                (employee_id, monthly_working_hours, overtime_rate, late_penalty_per_hour, monthly_permission_hours, enable_attendance_tracking, is_active, effective_from)
                VALUES (?, ?, ?, ?, ?, ?, 1, CURDATE())
            ");
            $stmt->execute([$empId, $vals['monthly_working_hours'], $vals['overtime_rate'], $vals['late_penalty_per_hour'], $vals['monthly_permission_hours'], $vals['enable_attendance_tracking']]);
            echo "  ✅ الموظف $empId: تم إنشاء الإعدادات\n";
        }
    }

    // ============================================
    // 3. تحديث salary_settings
    // ============================================
    echo "\n🔄 تحديث إعدادات النظام العامة...\n";
    $pdo->exec("UPDATE salary_settings SET setting_value = '280' WHERE setting_key = 'monthly_working_hours'");
    $pdo->exec("UPDATE salary_settings SET setting_value = '10' WHERE setting_key = 'default_hourly_rate'");
    $pdo->exec("UPDATE salary_settings SET setting_value = '1.5' WHERE setting_key = 'overtime_multiplier'");
    $pdo->exec("UPDATE salary_settings SET setting_value = '10' WHERE setting_key = 'late_penalty'");
    echo "✅ تم تحديث الإعدادات العامة\n";

    echo "\n" . str_repeat("=", 50) . "\n";
    echo "✅ تم إدخال البيانات الافتراضية بنجاح!\n";
    echo str_repeat("=", 50) . "\n";

} catch (Exception $e) {
    echo "❌ خطأ: " . $e->getMessage() . "\n";
    exit(1);
}

function upsertSalary($pdo, $employeeId, $data) {
    $stmt = $pdo->prepare("SELECT id FROM employee_salaries WHERE employee_id = ? AND is_active = 1");
    $stmt->execute([$employeeId]);
    $existing = $stmt->fetch();

    if ($existing) {
        $stmt = $pdo->prepare("
            UPDATE employee_salaries SET
                salary_system_id = ?,
                base_salary = ?,
                hourly_rate = ?,
                commission_rate = ?,
                commission_type = ?,
                notes = ?,
                updated_at = NOW()
            WHERE id = ?
        ");
        $stmt->execute([$data['salary_system_id'], $data['base_salary'], $data['hourly_rate'], $data['commission_rate'], $data['commission_type'], $data['notes'], $existing['id']]);
        echo "  ✅ الموظف $employeeId: تم تحديث الراتب\n";
    } else {
        $stmt = $pdo->prepare("
            INSERT INTO employee_salaries 
            (employee_id, salary_system_id, base_salary, hourly_rate, commission_rate, commission_type, notes, is_active, effective_from, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, 1, CURDATE(), NOW())
        ");
        $stmt->execute([$employeeId, $data['salary_system_id'], $data['base_salary'], $data['hourly_rate'], $data['commission_rate'], $data['commission_type'], $data['notes']]);
        echo "  ✅ الموظف $employeeId: تم إنشاء الراتب\n";
    }
}
