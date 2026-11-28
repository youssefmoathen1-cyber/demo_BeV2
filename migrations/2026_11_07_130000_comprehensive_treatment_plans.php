<?php
/**
 * هجرة نظام الخطط العلاجية الشامل — ClinicFlow
 * ============================================================
 * تضيف نظاماً موحداً للخطط العلاجية ينطبق على جميع الأقسام
 * مع دعم الإحالات بين الأطباء والمتابعات والمعايير العالمية
 * 
 * الجداول الجديدة:
 * - treatment_plans: الخطة الأم للمريض (قد تكون متعددة)
 * - treatment_plan_phases: مراحل الخطة مع الأولويات
 * - treatment_referrals: إحالات المريض بين الأطباء/الأقسام
 * - treatment_plan_attachments: المستندات المرفقة بالخطة
 * 
 * التعديلات:
 * - إضافة treatment_plan_id في جداول الزيارات والفواتير
 * 
 * متغيّرات متاحة: $pdo (اتصال PDO), $batch (رقم الدفعة)
 */

if (!isset($pdo)) {
    error_log("Error: \$pdo not available in treatment plans migration");
    echo "Error: \$pdo not available\n";
    return;
}

try {
    // ============ جدول الخطط الرئيسية ============
    $sql = "
    CREATE TABLE IF NOT EXISTS `treatment_plans` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `patient_id` INT NOT NULL,
        `department` VARCHAR(100),
        `created_by_doctor_id` INT NOT NULL,
        `plan_date` DATE NOT NULL,
        `expected_completion_date` DATE,
        `status` ENUM('DRAFT', 'ACTIVE', 'ON_HOLD', 'COMPLETED', 'CANCELLED') DEFAULT 'DRAFT',
        `clinical_assessment` LONGTEXT COMMENT 'التقييم السريري الأولي',
        `global_standards_applied` VARCHAR(500) COMMENT 'المعايير العالمية المطبقة',
        `total_estimated_cost` DECIMAL(15, 2),
        `notes` LONGTEXT,
        `priority` ENUM('LOW', 'MEDIUM', 'HIGH', 'URGENT') DEFAULT 'MEDIUM',
        `deleted_at` DATETIME NULL,
        `deleted_by` INT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY `idx_patient_id` (`patient_id`),
        KEY `idx_created_by_doctor_id` (`created_by_doctor_id`),
        KEY `idx_status` (`status`),
        KEY `idx_department` (`department`),
        CONSTRAINT `fk_tp_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients`(`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_tp_doctor` FOREIGN KEY (`created_by_doctor_id`) REFERENCES `employees`(`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
    ";
    $pdo->exec($sql);
    echo "✓ جدول treatment_plans تم إنشاؤه\n";
} catch (Exception $e) {
    echo "⚠ جدول treatment_plans: " . $e->getMessage() . "\n";
}

try {
    // ============ جدول مراحل الخطة ============
    $sql = "
    CREATE TABLE IF NOT EXISTS `treatment_plan_phases` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `treatment_plan_id` INT NOT NULL,
        `phase_number` INT DEFAULT 1 COMMENT 'رقم المرحلة',
        `phase_title` VARCHAR(255) NOT NULL COMMENT 'اسم المرحلة (مثال: التقييم، المعالجة، المتابعة)',
        `assigned_doctor_id` INT COMMENT 'الطبيب المسؤول عن هذه المرحلة',
        `phase_description` LONGTEXT COMMENT 'وصف المرحلة التفصيلي',
        `priority` INT DEFAULT 1 COMMENT 'أولوية المرحلة',
        `status` ENUM('PENDING', 'IN_PROGRESS', 'COMPLETED', 'SKIPPED') DEFAULT 'PENDING',
        `planned_start_date` DATE,
        `planned_end_date` DATE,
        `actual_start_date` DATE,
        `actual_end_date` DATE,
        `procedure_items` LONGTEXT COMMENT 'JSON: الإجراءات المخطط لها',
        `estimated_cost` DECIMAL(15, 2),
        `notes` LONGTEXT,
        `deleted_at` DATETIME NULL,
        `deleted_by` INT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY `idx_treatment_plan_id` (`treatment_plan_id`),
        KEY `idx_assigned_doctor_id` (`assigned_doctor_id`),
        KEY `idx_status` (`status`),
        CONSTRAINT `fk_tpp_plan` FOREIGN KEY (`treatment_plan_id`) REFERENCES `treatment_plans`(`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_tpp_doctor` FOREIGN KEY (`assigned_doctor_id`) REFERENCES `employees`(`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
    ";
    $pdo->exec($sql);
    echo "✓ جدول treatment_plan_phases تم إنشاؤه\n";
} catch (Exception $e) {
    echo "⚠ جدول treatment_plan_phases: " . $e->getMessage() . "\n";
}

try {
    // ============ جدول الإحالات الطبية ============
    $sql = "
    CREATE TABLE IF NOT EXISTS `treatment_referrals` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `treatment_plan_id` INT NOT NULL,
        `treatment_phase_id` INT COMMENT 'المرحلة المتعلقة بالإحالة',
        `patient_id` INT NOT NULL,
        `referral_from_doctor_id` INT NOT NULL COMMENT 'الطبيب المحيل',
        `referral_from_department` VARCHAR(100) COMMENT 'القسم الذي تم الإحالة منه',
        `referral_to_doctor_id` INT NOT NULL COMMENT 'الطبيب المحال إليه',
        `referral_to_department` VARCHAR(100) COMMENT 'القسم المحال إليه',
        `referral_date` DATE NOT NULL,
        `reason` LONGTEXT COMMENT 'سبب الإحالة',
        `priority` ENUM('ROUTINE', 'URGENT', 'STAT') DEFAULT 'ROUTINE',
        `status` ENUM('PENDING', 'ACCEPTED', 'REJECTED', 'COMPLETED') DEFAULT 'PENDING',
        `referral_notes` LONGTEXT COMMENT 'ملاحظات الإحالة',
        `followup_required` BOOLEAN DEFAULT TRUE COMMENT 'هل يتطلب متابعة لاحقة؟',
        `followup_plan` LONGTEXT COMMENT 'خطة المتابعة',
        `expected_appointment_date` DATE COMMENT 'التاريخ المتوقع للموعد التالي',
        `deleted_at` DATETIME NULL,
        `deleted_by` INT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        KEY `idx_patient_id` (`patient_id`),
        KEY `idx_treatment_plan_id` (`treatment_plan_id`),
        KEY `idx_from_doctor` (`referral_from_doctor_id`),
        KEY `idx_to_doctor` (`referral_to_doctor_id`),
        KEY `idx_status` (`status`),
        CONSTRAINT `fk_tr_plan` FOREIGN KEY (`treatment_plan_id`) REFERENCES `treatment_plans`(`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_tr_phase` FOREIGN KEY (`treatment_phase_id`) REFERENCES `treatment_plan_phases`(`id`),
        CONSTRAINT `fk_tr_patient` FOREIGN KEY (`patient_id`) REFERENCES `patients`(`id`) ON DELETE CASCADE,
        CONSTRAINT `fk_tr_from_doc` FOREIGN KEY (`referral_from_doctor_id`) REFERENCES `employees`(`id`),
        CONSTRAINT `fk_tr_to_doc` FOREIGN KEY (`referral_to_doctor_id`) REFERENCES `employees`(`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
    ";
    $pdo->exec($sql);
    echo "✓ جدول treatment_referrals تم إنشاؤه\n";
} catch (Exception $e) {
    echo "⚠ جدول treatment_referrals: " . $e->getMessage() . "\n";
}

try {
    // ============ جدول مستندات الخطة ============
    $sql = "
    CREATE TABLE IF NOT EXISTS `treatment_plan_attachments` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `treatment_plan_id` INT NOT NULL,
        `file_name` VARCHAR(500) NOT NULL,
        `file_path` VARCHAR(500) NOT NULL,
        `file_type` VARCHAR(50) COMMENT 'الصيغة: PDF, IMAGE, etc',
        `file_size` BIGINT,
        `attachment_type` ENUM('CLINICAL_NOTES', 'IMAGING', 'LAB_RESULTS', 'CONSENT_FORM', 'PROGRESS_NOTES', 'OTHER') DEFAULT 'CLINICAL_NOTES',
        `description` TEXT,
        `uploaded_by` INT,
        `uploaded_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        `deleted_at` DATETIME NULL,
        `deleted_by` INT NULL,
        KEY `idx_treatment_plan_id` (`treatment_plan_id`),
        CONSTRAINT `fk_tpa_plan` FOREIGN KEY (`treatment_plan_id`) REFERENCES `treatment_plans`(`id`) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
    ";
    $pdo->exec($sql);
    echo "✓ جدول treatment_plan_attachments تم إنشاؤه\n";
} catch (Exception $e) {
    echo "⚠ جدول treatment_plan_attachments: " . $e->getMessage() . "\n";
}

try {
    // ============ تعديل جدول visits ============
    $cols = $pdo->query("SHOW COLUMNS FROM visits WHERE Field = 'treatment_plan_id'")->fetchAll();
    if (empty($cols)) {
        $pdo->exec("ALTER TABLE visits ADD COLUMN treatment_plan_id INT, ADD CONSTRAINT fk_visits_tplan FOREIGN KEY (treatment_plan_id) REFERENCES treatment_plans(id)");
        echo "✓ treatment_plan_id إضيف إلى جدول visits\n";
    } else {
        echo "✓ treatment_plan_id موجود بالفعل في visits\n";
    }
} catch (Exception $e) {
    echo "⚠ تعديل visits: " . $e->getMessage() . "\n";
}

try {
    // ============ تعديل جدول invoices ============
    $cols = $pdo->query("SHOW COLUMNS FROM invoices WHERE Field = 'treatment_plan_id'")->fetchAll();
    if (empty($cols)) {
        $pdo->exec("ALTER TABLE invoices ADD COLUMN treatment_plan_id INT, ADD CONSTRAINT fk_invoices_tplan FOREIGN KEY (treatment_plan_id) REFERENCES treatment_plans(id)");
        echo "✓ treatment_plan_id إضيف إلى جدول invoices\n";
    } else {
        echo "✓ treatment_plan_id موجود بالفعل في invoices\n";
    }
} catch (Exception $e) {
    echo "⚠ تعديل invoices: " . $e->getMessage() . "\n";
}

echo "\n=== هجرة الخطط العلاجية الشاملة اكتملت ===\n";

