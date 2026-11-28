<?php
ob_start();
// pages/patients/patients.php
/**
 * إدارة المرضى - نظام العيادة الطبية
 * يشمل CRUD كامل للمرضى، إحصائيات، بحث، تصدير، وإجراءات جماعية
 */

require_once '../../config/config.php';
require_once '../../includes/functions.php';

// التحقق من صلاحية مشاهدة المرضى
checkPermission('patients', 'allow_view');

// جلب معلومات العيادة
$clinic_info = getClinicInfo($pdo);

// ============================================
// دوال مساعدة
// ============================================

if (!function_exists('formatFileSize')) {
    function formatFileSize($bytes) {
        if ($bytes === null || $bytes === 0) return '0 B';
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = floor(log($bytes, 1024));
        return round($bytes / pow(1024, $i), 2) . ' ' . $units[$i];
    }
}

// ============================================
// دوال جلب البيانات
// ============================================

/**
 * جلب بيانات مريض حسب ID
 */
function getPatientById($pdo, $id) {
    $stmt = $pdo->prepare("SELECT * FROM patients WHERE id = ?");
    $stmt->execute([$id]);
    return $stmt->fetch();
}

/**
 * دمج مريض بآخر: نقل كافة البيانات من المصدر إلى الهدف ثم حذف المصدر نهائيًا.
 * العلاقات المغطاة:
 *  - مباشرة عبر عمود patient_id (21 جدولًا)
 *  - غير مباشرة عبر patient_tooth_id (5 جداول فرعية للأسنان)
 *  - متعددة الأشكال عبر source_type='PATIENT', source_id (payments, attachments)
 *  - مفاتيح أجنبية CASCADE (appointments, patient_vitals) تُنقل قبل الحذف
 */
function mergePatientRecords($pdo, $sourceId, $targetId) {
    if ($sourceId <= 0 || $targetId <= 0) {
        return ['success' => false, 'message' => 'معرفات غير صالحة'];
    }
    if ($sourceId === $targetId) {
        return ['success' => false, 'message' => 'لا يمكن الدمج مع نفس المريض'];
    }
    $src = getPatientById($pdo, $sourceId);
    $tgt = getPatientById($pdo, $targetId);
    if (!$src || !$tgt) {
        return ['success' => false, 'message' => 'أحد المرضى غير موجود'];
    }
    if (!empty($src['deleted_at']) || !empty($tgt['deleted_at'])) {
        return ['success' => false, 'message' => 'أحد المرضى محذوف ولا يمكن دمجه'];
    }

    // أعمدة الملف الشخصي التي تُكمَّل فراغاتها في الهدف (دون الكتابة فوق هوية المريض)
    $profileCols = [
        'patient_image', 'father_name', 'date_of_birth', 'gender', 'blood_type',
        'phone', 'mobile', 'telegram_chat_id', 'email', 'address', 'city',
        'emergency_contact_name', 'emergency_contact_phone', 'medical_history',
        'allergies', 'current_medications', 'occupation', 'marital_status',
        'insurance_provider', 'insurance_number', 'national_id',
        'csv_First_visit', 'csv_Pic_name', 'csv_Doctor', 'csv_CRM'
    ];

    // الجداول ذات عمود patient_id المباشر
    $directTables = [
        'appointments', 'booking_sessions', 'doctor_revenues', 'followup_notifications',
        'imaging', 'invoices', 'lab_requests', 'material_sales', 'medical_lab_orders',
        'medical_records', 'patient_credit_consumptions', 'patient_credits', 'patient_files',
        'patient_portal_accounts', 'patient_teeth', 'patient_visits', 'patient_vitals',
        'prescriptions', 'receivables', 'treatment_plans'
    ];
    // الجداول الفرعية للأسنان (مرتبطة بـ patient_teeth.id وليس بالمريض مباشرة)
    $toothChildTables = [
        'tooth_condition_history', 'tooth_flags', 'tooth_history_log',
        'tooth_permanent_flags', 'visit_procedures'
    ];
    // جداول متعددة الأشكال (source_type='PATIENT', source_id)
    $polyTables = ['payments', 'attachments', 'billable_items', 'vital_signs'];

    $pdo->beginTransaction();
    try {
        // معرّفات أسنان المصدر (قبل إعادة التوجيه/الحذف) لحصر فحص الأيتام عليها فقط
        $srcTeethStmt = $pdo->prepare("SELECT id FROM patient_teeth WHERE patient_id = ?");
        $srcTeethStmt->execute([$sourceId]);
        $sourceToothIds = $srcTeethStmt->fetchAll(PDO::FETCH_COLUMN);

        // 1) تكملة الفراغات في ملف الهدف
        $sets = [];
        $params = [];
        foreach ($profileCols as $col) {
            if (empty($tgt[$col]) && !empty($src[$col])) {
                $sets[] = "`$col` = ?";
                $params[] = $src[$col];
            }
        }
        if ($sets) {
            $params[] = $targetId;
            $pdo->prepare("UPDATE patients SET " . implode(', ', $sets) . ", updated_at = NOW() WHERE id = ?")
                ->execute($params);
        }

        // 2) معالجة تعارض الأسنان (unique_patient_tooth)
        $conflict = $pdo->prepare("
            SELECT s.id AS src_tooth, t.id AS tgt_tooth
            FROM patient_teeth s
            JOIN patient_teeth t ON t.patient_id = ? AND t.tooth_id = s.tooth_id
            WHERE s.patient_id = ? AND s.deleted_at IS NULL AND t.deleted_at IS NULL
        ");
        $conflict->execute([$targetId, $sourceId]);
        foreach ($conflict->fetchAll(PDO::FETCH_ASSOC) as $c) {
            foreach ($toothChildTables as $tbl) {
                $pdo->prepare("UPDATE `$tbl` SET patient_tooth_id = ? WHERE patient_tooth_id = ?")
                    ->execute([$c['tgt_tooth'], $c['src_tooth']]);
            }
            $pdo->prepare("DELETE FROM patient_teeth WHERE id = ?")->execute([$c['src_tooth']]);
        }

        // 3) إعادة تهيئة الجداول ذات patient_id
        foreach ($directTables as $tbl) {
            if ($tbl === 'patient_portal_accounts') {
                $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM patient_portal_accounts WHERE patient_id = ?");
                $cntStmt->execute([$targetId]);
                $hasTgt = (int)$cntStmt->fetchColumn();
                if ($hasTgt > 0) {
                    $pdo->prepare("DELETE FROM patient_portal_accounts WHERE patient_id = ?")->execute([$sourceId]);
                } else {
                    $pdo->prepare("UPDATE patient_portal_accounts SET patient_id = ? WHERE patient_id = ?")
                        ->execute([$targetId, $sourceId]);
                }
                continue;
            }
            $pdo->prepare("UPDATE `$tbl` SET patient_id = ? WHERE patient_id = ?")
                ->execute([$targetId, $sourceId]);
        }

        // 4) الجداول متعددة الأشكال
        foreach ($polyTables as $tbl) {
            $pdo->prepare("UPDATE `$tbl` SET source_id = ? WHERE source_type = 'PATIENT' AND source_id = ?")
                ->execute([$targetId, $sourceId]);
        }

        // 5) التحقق: لا يجب أن تبقى أي سجلات مرتبطة بالمصدر
        $remaining = [];
        foreach ($directTables as $tbl) {
            $cnt = (int)$pdo->query("SELECT COUNT(*) FROM `$tbl` WHERE patient_id = $sourceId")->fetchColumn();
            if ($cnt > 0) $remaining[$tbl] = $cnt;
        }
        foreach ($polyTables as $tbl) {
            $cnt = (int)$pdo->query("SELECT COUNT(*) FROM `$tbl` WHERE source_type = 'PATIENT' AND source_id = $sourceId")->fetchColumn();
            if ($cnt > 0) $remaining[$tbl] = $cnt;
        }
        $orphan = 0;
        if ($sourceToothIds) {
            $in = implode(',', array_map('intval', $sourceToothIds));
            foreach ($toothChildTables as $tbl) {
                $orphan += (int)$pdo->query("SELECT COUNT(*) FROM `$tbl` WHERE patient_tooth_id IN ($in) AND patient_tooth_id NOT IN (SELECT id FROM patient_teeth)")->fetchColumn();
            }
        }
        if ($orphan > 0) $remaining['orphan_tooth_children'] = $orphan;

        if (!empty($remaining)) {
            $pdo->rollBack();
            return ['success' => false, 'message' => 'تعذر الدمج: سجلات ما زالت مرتبطة بالمريض المصدر: ' . implode(', ', array_keys($remaining))];
        }

        // 6) حذف نهائي للمصدر
        $pdo->prepare("DELETE FROM patients WHERE id = ?")->execute([$sourceId]);

        // 7) سجل تدقيق
        logAudit($pdo, 'MERGE_PATIENTS', 'patients', $sourceId, null, json_encode([
            'source_id' => $sourceId, 'target_id' => $targetId
        ]));

        $pdo->commit();
        return ['success' => true, 'message' => 'تم دمج المريض بنجاح', 'target_id' => $targetId];
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('mergePatientRecords: ' . $e->getMessage());
        return ['success' => false, 'message' => 'خطأ أثناء الدمج: ' . $e->getMessage()];
    }
}

/**
 * جلب إحصائيات المريض
 */
function getPatientStats($pdo, $patientId, $employeeId = null, $canViewAll = true) {
    $stats = [
        'appointments_count' => 0,
        'visits_count' => 0,
        'invoices_count' => 0,
        'total_amount' => 0,
        'total_paid' => 0,
        'total_remaining' => 0,
        'prosthetic_orders_count' => 0,
        'medical_records_count' => 0
    ];
    
    try {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM appointments WHERE patient_id = ? AND deleted_at IS NULL");
        $stmt->execute([$patientId]);
        $stats['appointments_count'] = (int)$stmt->fetchColumn();
        
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM patient_visits WHERE patient_id = ? AND deleted_at IS NULL");
        $stmt->execute([$patientId]);
        $stats['visits_count'] = (int)$stmt->fetchColumn();
        
        $doctorFilter = '';
        $params = [$patientId];
        if (!$canViewAll && $employeeId) {
            $doctorFilter = ' AND i.id IN (SELECT DISTINCT inv.id FROM invoices inv JOIN patient_visits pv ON inv.visit_id = pv.id WHERE pv.doctor_id = ?)';
            $params[] = $employeeId;
        }
        $stmt = $pdo->prepare("
            SELECT COUNT(*), COALESCE(SUM(total_amount), 0), COALESCE(SUM(paid_amount), 0), COALESCE(SUM(remaining_amount), 0) 
            FROM invoices i WHERE i.patient_id = ? AND i.status != 'CANCELLED' AND i.deleted_at IS NULL $doctorFilter
        ");
        $stmt->execute($params);
        $invoiceData = $stmt->fetch(PDO::FETCH_NUM);
        $stats['invoices_count'] = (int)($invoiceData[0] ?? 0);
        $stats['total_amount'] = (float)($invoiceData[1] ?? 0);
        $stats['total_paid'] = (float)($invoiceData[2] ?? 0);
        $stats['total_remaining'] = (float)($invoiceData[3] ?? 0);
        
        try {
            refreshProstheticOrders($pdo);
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM prosthetic_orders WHERE patient_id = ? AND deleted_at IS NULL");
            $stmt->execute([$patientId]);
            $stats['prosthetic_orders_count'] = (int)$stmt->fetchColumn();
            clearProstheticOrders($pdo);
        } catch (Exception $e) {
            error_log("Error getting prosthetic orders count: " . $e->getMessage());
        }
        
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM medical_records WHERE patient_id = ? AND deleted_at IS NULL");
        $stmt->execute([$patientId]);
        $stats['medical_records_count'] = (int)$stmt->fetchColumn();
        
    } catch (Exception $e) {
        error_log("Error getting patient stats: " . $e->getMessage());
    }
    
    return $stats;
}

/**
 * جلب مواعيد المريض
 */
function getPatientAppointments($pdo, $patientId, $limit = 10, $employeeId = null, $canViewAll = true) {
    try {
        $params = [$patientId];
        $doctorFilter = '';
        if (!$canViewAll && $employeeId) {
            $doctorFilter = ' AND a.doctor_id = ?';
            $params[] = $employeeId;
        }
        $params[] = $limit;
        $stmt = $pdo->prepare("
            SELECT a.*, 
                   e.first_name as doctor_first_name, 
                   e.last_name as doctor_last_name,
                   d.department_name,
                   s.service_name_ar as service_name
            FROM appointments a
            LEFT JOIN employees e ON a.doctor_id = e.id
            LEFT JOIN departments d ON a.department_id = d.id
            LEFT JOIN services s ON a.service_id = s.id
            WHERE a.patient_id = ? $doctorFilter
            ORDER BY a.appointment_date DESC, a.appointment_time DESC
            LIMIT ?
        ");
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Error getting patient appointments: " . $e->getMessage());
        return [];
    }
}

/**
 * جلب زيارات المريض
 */
function getPatientVisits($pdo, $patientId, $limit = 10, $employeeId = null, $canViewAll = true) {
    try {
        $params = [$patientId];
        $doctorFilter = '';
        if (!$canViewAll && $employeeId) {
            $doctorFilter = ' AND v.doctor_id = ?';
            $params[] = $employeeId;
        }
        $params[] = $limit;
        $stmt = $pdo->prepare("
            SELECT v.*, 
                   e.first_name as doctor_first_name, 
                   e.last_name as doctor_last_name,
                   d.department_name
            FROM patient_visits v
            LEFT JOIN employees e ON v.doctor_id = e.id
            LEFT JOIN departments d ON v.department_id = d.id
            WHERE v.patient_id = ? $doctorFilter
            ORDER BY v.visit_date DESC
            LIMIT ?
        ");
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Error getting patient visits: " . $e->getMessage());
        return [];
    }
}

/**
 * جلب فواتير المريض
 */
function getPatientInvoices($pdo, $patientId, $limit = 50, $employeeId = null, $canViewAll = true) {
    try {
        $params = [$patientId];
        $doctorFilter = '';
        if (!$canViewAll && $employeeId) {
            $doctorFilter = ' AND i.id IN (SELECT DISTINCT inv.id FROM invoices inv JOIN patient_visits pv ON inv.visit_id = pv.id WHERE pv.doctor_id = ?)';
            $params[] = $employeeId;
        }
        $params[] = $limit;
        $stmt = $pdo->prepare("
            SELECT i.*, uc.full_name as created_by_name, uu.full_name as updated_by_name
            FROM invoices i
            LEFT JOIN users uc ON i.created_by = uc.id
            LEFT JOIN users uu ON i.updated_by = uu.id
            WHERE i.patient_id = ? AND i.status != 'CANCELLED' AND i.deleted_at IS NULL $doctorFilter
            ORDER BY i.invoice_date DESC
            LIMIT ?
        ");
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Error getting patient invoices: " . $e->getMessage());
        return [];
    }
}

/**
 * جلب مدفوعات المريض
 */
function getPatientreceivables($pdo, $patientId, $limit = 50, $employeeId = null, $canViewAll = true) {
    try {
        $params = [$patientId];
        $doctorFilter = '';
        if (!$canViewAll && $employeeId) {
            $doctorFilter = ' AND (i.id IN (SELECT DISTINCT inv.id FROM invoices inv JOIN patient_visits pv ON inv.visit_id = pv.id WHERE pv.doctor_id = ?) OR r.invoice_id IS NULL)';
            $params[] = $employeeId;
        }
        $params[] = $limit;
        $stmt = $pdo->prepare("
            SELECT r.*, i.id as invoice_id, i.invoice_number as inv_no, pm.method_name_ar as method_name_ar,
                   uc.full_name AS created_by_name, uu.full_name AS updated_by_name
            FROM receivables r
            LEFT JOIN invoices i ON r.invoice_id = i.id
            LEFT JOIN payment_methods pm ON r.method_id = pm.id
            LEFT JOIN users uc ON r.created_by = uc.id
            LEFT JOIN users uu ON r.updated_by = uu.id
            WHERE r.patient_id = ? AND r.status = 'COMPLETED' AND r.deleted_at IS NULL
            AND COALESCE(r.transaction_type, 'PAYMENT') NOT IN ('EXCHANGE_OUT', 'ExADV')
            $doctorFilter
            ORDER BY r.payment_date DESC, r.id DESC
            LIMIT ?
        ");
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Error getting patient payments: " . $e->getMessage());
        return [];
    }
}

/**
 * جلب طلبات التعويضات السنية
 */
function getPatientProstheticOrders($pdo, $patientId, $limit = 10, $employeeId = null, $canViewAll = true) {
    try {
        $params = [$patientId];
        $doctorFilter = '';
        if (!$canViewAll && $employeeId) {
            $doctorFilter = ' AND lr.doctor_id = ?';
            $params[] = $employeeId;
        }
        $params[] = $limit;
        $stmt = $pdo->prepare("
            SELECT lr.*, 
                   lst.type_name_ar as prosthetic_type_name,
                   e.first_name as doctor_first_name,
                   e.last_name as doctor_last_name,
                   l.lab_name_ar as lab_name
            FROM lab_requests lr
            LEFT JOIN lab_service_types lst ON lr.service_type_id = lst.id
            LEFT JOIN employees e ON lr.doctor_id = e.id
            LEFT JOIN laboratories l ON lr.lab_id = l.id
            WHERE lr.patient_id = ? 
                AND lr.request_type = 'PROSTHETIC' $doctorFilter
            ORDER BY lr.request_date DESC
            LIMIT ?
        ");
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Error getting prosthetic orders: " . $e->getMessage());
        return [];
    }
}

/**
 * جلب السجلات الطبية
 */
function getPatientMedicalRecords($pdo, $patientId, $limit = 5, $employeeId = null, $canViewAll = true) {
    try {
        $params = [$patientId];
        $doctorFilter = '';
        if (!$canViewAll && $employeeId) {
            $doctorFilter = ' AND mr.doctor_id = ?';
            $params[] = $employeeId;
        }
        $params[] = $limit;
        $stmt = $pdo->prepare("
            SELECT mr.*, 
                   e.first_name as doctor_first_name,
                   e.last_name as doctor_last_name
            FROM medical_records mr
            LEFT JOIN employees e ON mr.doctor_id = e.id
            WHERE mr.patient_id = ? $doctorFilter
            ORDER BY mr.record_date DESC
            LIMIT ?
        ");
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Error getting medical records: " . $e->getMessage());
        return [];
    }
}

/**
 * جلب الوصفات الطبية
 */
function getPatientPrescriptions($pdo, $patientId, $limit = 10, $employeeId = null, $canViewAll = true) {
    try {
        $params = [$patientId];
        $doctorFilter = '';
        if (!$canViewAll && $employeeId) {
            $doctorFilter = ' AND p.doctor_id = ?';
            $params[] = $employeeId;
        }
        $params[] = $limit;
        $stmt = $pdo->prepare("
            SELECT p.*, e.first_name as doctor_first_name, e.last_name as doctor_last_name,
                   (SELECT COUNT(*) FROM prescription_items WHERE prescription_id = p.id) as items_count
            FROM prescriptions p
            LEFT JOIN employees e ON p.doctor_id = e.id
            WHERE p.patient_id = ? $doctorFilter
            ORDER BY p.prescription_date DESC
            LIMIT ?
        ");
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Error getting prescriptions: " . $e->getMessage());
        return [];
    }
}

/**
 * جلب العلامات الحيوية للمريض (مرتبة نزوليًا)
 */
function getPatientVitals($pdo, $patientId, $limit = 20) {
    try {
        $stmt = $pdo->prepare("
            SELECT v.*, u.full_name as recorded_by_name
            FROM patient_vitals v
            LEFT JOIN users u ON v.recorded_by = u.id
            WHERE v.patient_id = ?
            ORDER BY v.recorded_at DESC
            LIMIT ?
        ");
        $stmt->execute([$patientId, $limit]);
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Error getting patient vitals: " . $e->getMessage());
        return [];
    }
}

/**
 * جلب الملف الغذائي الأساسي للمريض (سجل واحد لكل مريض)
 */
function getPatientHealthProfile($pdo, $patientId) {
    try {
        $stmt = $pdo->prepare("SELECT * FROM patient_health_profiles WHERE patient_id = ? LIMIT 1");
        $stmt->execute([$patientId]);
        $row = $stmt->fetch();
        return $row ?: null;
    } catch (Exception $e) {
        error_log("Error getting health profile: " . $e->getMessage());
        return null;
    }
}

/**
 * جلب القياسات الفيزيائية (مرتبة تصاعديًا لتصلح للرسم البياني)
 */
function getPatientBodyMeasurements($pdo, $patientId, $limit = 30) {
    try {
        $stmt = $pdo->prepare("
            SELECT m.*, u.full_name as recorded_by_name
            FROM patient_body_measurements m
            LEFT JOIN users u ON m.recorded_by = u.id
            WHERE m.patient_id = ?
            ORDER BY m.measured_at ASC
            LIMIT ?
        ");
        $stmt->execute([$patientId, $limit]);
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Error getting body measurements: " . $e->getMessage());
        return [];
    }
}

/**
 * حساب خطة التغذية (BMI, BMR, TDEE, سعرات, ماكروز, ماء, تمرين) حسب الملف المرفق
 */
function computeNutritionPlan($pdo, $patientId) {
    $patient = getPatientById($pdo, $patientId);
    $result = [
        'available' => false,
        'missing' => [],
        'gender' => 'male',
        'age' => null,
        'height' => null,
        'weight' => null,
        'waist' => null,
        'abdomen' => null,
        'bmi' => null,
        'bmi_category' => null,
        'bmr' => null,
        'tdee' => null,
        'goal' => 'MAINTAIN',
        'target_weight' => null,
        'activity_factor' => null,
        'target_calories' => null,
        'estimated_duration_days' => null,
        'macros' => null,
        'water_l' => null,
        'exercise' => null,
        'disease_recommendations' => [],
        'special_recommendations' => [],
        'warnings' => [],
        'abdomen_risk' => null,
    ];
    if (!$patient) {
        return $result;
    }

    $activityFactors = [
        'SEDENTARY' => 1.2, 'LIGHT' => 1.375, 'MODERATE' => 1.55,
        'ACTIVE' => 1.725, 'HEAVY' => 1.9,
    ];
    $diseaseFactors = [
        'diabetes' => ['protein' => 1.1, 'fat' => 1.0, 'carbs' => 0.8],
        'renal' => ['protein' => 0.6, 'fat' => 1.0, 'carbs' => 1.2],
        'heart' => ['protein' => 1.0, 'fat' => 0.8, 'carbs' => 1.15],
        'gallbladder' => ['protein' => 1.1, 'fat' => 0.5, 'carbs' => 1.3],
    ];
    $diseaseRecommendations = [
        'diabetes' => 'توزيع الكاربوهيدرات على 5-6 وجبات صغيرة، وتجنب السكريات البسيطة.',
        'renal' => 'تجنب المكسرات، الموز، البرتقال، والحد من الصوديوم. استشر طبيب الكلى.',
        'heart' => 'التركيز على الدهون غير المشبعة (أفوكادو، زيت زيتون، سمك)، وتقليل الملح.',
        'hypertension' => 'الحد من الصوديوم إلى أقل من 1500 ملغ/يوم، واتباع نظام DASH الغذائي.',
        'gallbladder' => 'تجنب الدهون المشبعة والمقليات، وتقسيم الوجبات إلى كميات صغيرة.',
    ];
    $exercisePlan = [
        '1.2' => ['type' => 'مشي خفيف وتمارين إطالة', 'weekly_minutes' => 90, 'days_per_week' => 3, 'session_minutes' => 30, 'intensity' => 'خفيف'],
        '1.375' => ['type' => 'مشي سريع + تمارين مقاومة خفيفة (أربطة مطاطية)', 'weekly_minutes' => 120, 'days_per_week' => 4, 'session_minutes' => 30, 'intensity' => 'خفيف إلى متوسط'],
        '1.55' => ['type' => 'هرولة + تمارين وزن خفيف (دمبل)', 'weekly_minutes' => 180, 'days_per_week' => 5, 'session_minutes' => 36, 'intensity' => 'متوسط'],
        '1.725' => ['type' => 'جري + تمارين مقاومة متوسطة + HIIT مرة أسبوعيًا', 'weekly_minutes' => 240, 'days_per_week' => 6, 'session_minutes' => 40, 'intensity' => 'عالي'],
        '1.9' => ['type' => 'رياضة تنافسية + تمارين ثقل + HIIT مرتين أسبوعيًا', 'weekly_minutes' => 300, 'days_per_week' => 6, 'session_minutes' => 50, 'intensity' => 'مكثف جدًا'],
    ];
    $macroPresets = [
        'LOSE_FAST' => ['protein' => 35, 'fat' => 35, 'carbs' => 30],
        'LOSE_BALANCED' => ['protein' => 30, 'fat' => 25, 'carbs' => 45],
        'MAINTAIN' => ['protein' => 25, 'fat' => 30, 'carbs' => 45],
        'GAIN_MUSCLE' => ['protein' => 30, 'fat' => 20, 'carbs' => 50],
    ];

    $gender = strtoupper((string)($patient['gender'] ?? '')) === 'FEMALE' ? 'female' : 'male';
    $result['gender'] = $gender;
    $result['age'] = !empty($patient['date_of_birth'])
        ? date_diff(date_create($patient['date_of_birth']), date_create('today'))->y
        : null;

    $profile = getPatientHealthProfile($pdo, $patientId);
    $activityLevel = $profile['activity_level'] ?? null;
    $activityKey = $activityLevel !== null && isset($activityFactors[$activityLevel]) ? (string)$activityFactors[$activityLevel] : null;
    $result['activity_factor'] = $activityKey !== null ? (float)$activityKey : null;
    $result['target_weight'] = $profile['target_weight'] ?? null;

    $diseases = [];
    if (!empty($profile['diseases'])) {
        $diseases = array_values(array_filter(array_map('trim', explode(',', $profile['diseases']))));
    }

    try {
        $stmt = $pdo->prepare("SELECT weight, height, waist, abdomen FROM patient_body_measurements WHERE patient_id = ? ORDER BY measured_at DESC LIMIT 1");
        $stmt->execute([$patientId]);
        $latest = $stmt->fetch();
    } catch (Exception $e) {
        error_log("Error getting latest measurement: " . $e->getMessage());
        $latest = false;
    }

    $result['weight'] = $latest && $latest['weight'] !== null ? (float)$latest['weight'] : null;
    $result['height'] = $latest && $latest['height'] !== null ? (float)$latest['height'] : null;
    $result['waist'] = $latest ? $latest['waist'] : null;
    $result['abdomen'] = $latest ? $latest['abdomen'] : null;

    foreach (['weight', 'height'] as $req) {
        if ($result[$req] === null) {
            $result['missing'][] = $req;
        }
    }
    if ($result['age'] === null) {
        $result['missing'][] = 'age';
    }
    if ($activityKey === null) {
        $result['missing'][] = 'activity';
    }
    if ($result['target_weight'] === null) {
        $result['missing'][] = 'target';
    }

    if ($result['missing'] || $result['age'] < 1) {
        return $result;
    }

    $weight = $result['weight'];
    $height = $result['height'];
    $age = $result['age'];

    $bmi = $height > 0 ? $weight / pow($height / 100, 2) : null;
    $result['bmi'] = $bmi !== null ? round($bmi, 1) : null;
    if ($bmi !== null) {
        if ($bmi < 18.5) $result['bmi_category'] = 'نحافة';
        elseif ($bmi <= 24.9) $result['bmi_category'] = 'طبيعي';
        elseif ($bmi <= 29.9) $result['bmi_category'] = 'زيادة وزن';
        elseif ($bmi <= 34.9) $result['bmi_category'] = 'سمنة درجة 1';
        elseif ($bmi <= 39.9) $result['bmi_category'] = 'سمنة درجة 2';
        else $result['bmi_category'] = 'سمنة درجة 3';
    }

    $bmr = $gender === 'male'
        ? (10 * $weight) + (6.25 * $height) - (5 * $age) + 5
        : (10 * $weight) + (6.25 * $height) - (5 * $age) - 161;
    $result['bmr'] = round($bmr);
    $tdee = $bmr * (float)$activityKey;
    $result['tdee'] = round($tdee);

    $targetWeight = (float)$result['target_weight'];
    if ($targetWeight >= $weight) {
        $result['goal'] = 'GAIN';
        $targetCalories = $tdee + 300;
    } elseif ($targetWeight < $weight) {
        $result['goal'] = 'LOSE';
        $totalKg = $weight - $targetWeight;
        $estimatedDays = max(7, ceil(($totalKg / 1.5) * 7));
        $result['estimated_duration_days'] = $estimatedDays;
        $totalDeficit = $totalKg * 7700;
        $dailyDeficit = $totalDeficit / $estimatedDays;
        $minCalories = $gender === 'male' ? 1500 : 1200;
        $targetCalories = max($minCalories, $tdee - $dailyDeficit);
    } else {
        $result['goal'] = 'MAINTAIN';
        $targetCalories = $tdee;
    }
    $result['target_calories'] = round($targetCalories);

    $currentBmiTarget = $targetWeight / pow($height / 100, 2);
    if ($result['goal'] === 'GAIN') {
        $baseMacrosKey = 'GAIN_MUSCLE';
    } elseif ($bmi - $currentBmiTarget > 5) {
        $baseMacrosKey = 'LOSE_FAST';
    } else {
        $baseMacrosKey = 'LOSE_BALANCED';
    }
    if ($result['goal'] === 'MAINTAIN') {
        $baseMacrosKey = 'MAINTAIN';
    }
    $baseMacros = $macroPresets[$baseMacrosKey];

    $proteinPct = $baseMacros['protein'];
    $fatPct = $baseMacros['fat'];
    $carbsPct = $baseMacros['carbs'];
    foreach ($diseases as $disease) {
        if (isset($diseaseFactors[$disease])) {
            $f = $diseaseFactors[$disease];
            $proteinPct *= $f['protein'];
            $fatPct *= $f['fat'];
            $carbsPct *= $f['carbs'];
        }
    }
    $totalPct = $proteinPct + $fatPct + $carbsPct;
    if ($totalPct > 0) {
        $proteinPct = ($proteinPct / $totalPct) * 100;
        $fatPct = ($fatPct / $totalPct) * 100;
        $carbsPct = ($carbsPct / $totalPct) * 100;
    }

    $proteinG = ($targetCalories * $proteinPct / 100) / 4;
    $fatG = ($targetCalories * $fatPct / 100) / 9;
    $carbsG = ($targetCalories * $carbsPct / 100) / 4;

    $result['macros'] = [
        'protein_pct' => round($proteinPct),
        'fat_pct' => round($fatPct),
        'carbs_pct' => round($carbsPct),
        'protein_g' => round($proteinG, 1),
        'fat_g' => round($fatG, 1),
        'carbs_g' => round($carbsG, 1),
        'total_calories' => (int)round($targetCalories),
    ];

    $result['water_l'] = round(max(2, min(4, $weight * 0.033)), 1);

    foreach ($diseases as $disease) {
        if (isset($diseaseRecommendations[$disease])) {
            $result['disease_recommendations'][] = $diseaseRecommendations[$disease];
        }
    }

    if (in_array('renal', $diseases, true) && $proteinG > 80) {
        $result['warnings'][] = 'تحذير: كمية البروتين عالية جدًا لمريض الكلى (يُفضل أقل من 80 جرامًا).';
    }
    if (in_array('heart', $diseases, true) && $fatG > 70) {
        $result['warnings'][] = 'تحذير: كمية الدهون عالية لمريض القلب (يُفضل أقل من 70 جرامًا).';
    }
    if (in_array('diabetes', $diseases, true) && $carbsG > 200) {
        $result['warnings'][] = 'تحذير: كمية الكاربوهيدرات عالية لمرضى السكري (يُفضل أقل من 200 جرام).';
    }

    if ($bmi > 35) {
        $result['special_recommendations'][] = 'يُفضل استبدال الجري بالسباحة أو الدراجة الثابتة لحماية المفاصل.';
    }
    if ($age > 60) {
        $result['special_recommendations'][] = 'التركيز على تمارين التوازن والمشي، وتجنب تمارين HIIT.';
    }
    if (in_array('heart', $diseases, true)) {
        $result['special_recommendations'][] = 'ممارسة التمارين تحت إشراف طبي، والبدء بمشي 10 دقائق وزيادة المدة تدريجيًا.';
    }
    if (in_array('diabetes', $diseases, true)) {
        $result['special_recommendations'][] = 'ممارسة التمارين بعد الأكل بساعتين لتجنب هبوط السكر، واحمل معك مصدر سكر سريع.';
    }
    if (in_array('renal', $diseases, true)) {
        $result['special_recommendations'][] = 'تجنب التمارين الشاقة التي تسبب تعرق غزير (قد تؤثر على توازن السوائل والأملاح).';
    }

    $plan = $exercisePlan[$activityKey] ?? $exercisePlan['1.2'];
    $result['exercise'] = [
        'plan' => $plan,
        'summary' => $plan['type'] . ' - ' . $plan['days_per_week'] . ' أيام/أسبوع، ' . $plan['session_minutes'] . ' دقيقة/جلسة (شدة ' . $plan['intensity'] . ')',
    ];

    $circumference = $result['abdomen'] !== null ? (float)$result['abdomen'] : ($result['waist'] !== null ? (float)$result['waist'] : null);
    if ($circumference !== null) {
        if ($gender === 'female' && $circumference > 88) {
            $result['abdomen_risk'] = 'محيط البطن/الخصر مرتفع (>88 سم) — خطر أيضي مرتفع ويُنصح بمراجعة الخطة.';
        } elseif ($gender === 'male' && $circumference > 102) {
            $result['abdomen_risk'] = 'محيط البطن/الخصر مرتفع (>102 سم) — خطر أيضي مرتفع ويُنصح بمراجعة الخطة.';
        } elseif ($gender === 'female' && $circumference > 80) {
            $result['abdomen_risk'] = 'محيط البطن/الخصر في الحد الأعلى (>80 سم) — متابعة مثالية كل أسبوعين.';
        } elseif ($gender === 'male' && $circumference > 94) {
            $result['abdomen_risk'] = 'محيط البطن/الخصر في الحد الأعلى (>94 سم) — متابعة مثالية كل أسبوعين.';
        } else {
            $result['abdomen_risk'] = 'محيط البطن/الخصر ضمن الحدود المقبولة.';
        }
    }

    $result['available'] = true;
    return $result;
}

/**
 * جلب نتائج التحاليل الحيوية
 */
function getPatientBioResults($pdo, $patientId, $limit = 20) {
    try {
        $stmt = $pdo->prepare("
            SELECT b.*, u.full_name as recorded_by_name
            FROM patient_bio_results b
            LEFT JOIN users u ON b.recorded_by = u.id
            WHERE b.patient_id = ?
            ORDER BY b.tested_at DESC
            LIMIT ?
        ");
        $stmt->execute([$patientId, $limit]);
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Error getting bio results: " . $e->getMessage());
        return [];
    }
}

/**
 * جلب سجلات التغذية اليومية
 */
function getPatientNutritionLogs($pdo, $patientId, $limit = 30) {
    try {
        $stmt = $pdo->prepare("
            SELECT n.*, u.full_name as recorded_by_name
            FROM patient_nutrition_logs n
            LEFT JOIN users u ON n.recorded_by = u.id
            WHERE n.patient_id = ?
            ORDER BY n.log_date DESC
            LIMIT ?
        ");
        $stmt->execute([$patientId, $limit]);
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Error getting nutrition logs: " . $e->getMessage());
        return [];
    }
}

/**
 * جلب سجلات النشاط البدني
 */
function getPatientActivityLogs($pdo, $patientId, $limit = 30) {
    try {
        $stmt = $pdo->prepare("
            SELECT a.*, u.full_name as recorded_by_name
            FROM patient_activity_logs a
            LEFT JOIN users u ON a.recorded_by = u.id
            WHERE a.patient_id = ?
            ORDER BY a.log_date DESC
            LIMIT ?
        ");
        $stmt->execute([$patientId, $limit]);
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Error getting activity logs: " . $e->getMessage());
        return [];
    }
}

/**
 * جلب سجلات المؤشرات النفسية
 */
function getPatientWellnessLogs($pdo, $patientId, $limit = 30) {
    try {
        $stmt = $pdo->prepare("
            SELECT w.*, u.full_name as recorded_by_name
            FROM patient_wellness_logs w
            LEFT JOIN users u ON w.recorded_by = u.id
            WHERE w.patient_id = ?
            ORDER BY w.log_date DESC
            LIMIT ?
        ");
        $stmt->execute([$patientId, $limit]);
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Error getting wellness logs: " . $e->getMessage());
        return [];
    }
}

/**
 * جلب صور متابعة الجسم (مرفقات نوع BODY_PROGRESS)
 */
function getPatientBodyPhotos($pdo, $patientId, $limit = 50) {
    try {
        $stmt = $pdo->prepare("
            SELECT id, attachment_uuid, file_path, file_name, description, created_at
            FROM attachments
            WHERE source_type = 'PATIENT' AND source_id = ?
              AND attachment_category = 'IMAGE' AND description LIKE 'BODY_PROGRESS:%'
              AND deleted_at IS NULL
            ORDER BY created_at DESC
            LIMIT ?
        ");
        $stmt->execute([$patientId, $limit]);
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Error getting body photos: " . $e->getMessage());
        return [];
    }
}

/**
 * طلبات المختبر
 */
function getPatientLabRequests($pdo, $patientId, $limit = 10, $employeeId = null, $canViewAll = true) {
    try {
        $params = [$patientId];
        $doctorFilter = '';
        if (!$canViewAll && $employeeId) {
            $doctorFilter = ' AND lr.doctor_id = ?';
            $params[] = $employeeId;
        }
        $params[] = $limit;
        $stmt = $pdo->prepare("
            SELECT lr.*, l.lab_name_ar as lab_name
            FROM lab_requests lr
            LEFT JOIN laboratories l ON lr.lab_id = l.id
            WHERE lr.patient_id = ? $doctorFilter
            ORDER BY lr.request_date DESC
            LIMIT ?
        ");
        $stmt->execute($params);
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Error getting lab requests: " . $e->getMessage());
        return [];
    }
}

/**
 * جلب سجل الأسنان للمريض - جميع الإجراءات المنفذة على كل سن
 */
function getPatientTeethChart($pdo, $patientId) {
    $results = [];
    try {
        // 1. من visit_services (الزيارات) - أسنان متعددة في حقل js_tooth
        $stmt = $pdo->prepare("
            SELECT vs.js_tooth, vs.service_id, vs.visit_id,
                   s.service_name_ar, s.service_name,
                   s.service_icon_color, s.service_icon_code,
                   NULL as category_name,
                   pv.visit_date, pv.visit_number,
                   e.first_name as doctor_first_name,
                   e.last_name as doctor_last_name,
                   'visit' as source
            FROM visit_services vs
            JOIN services s ON vs.service_id = s.id
            JOIN patient_visits pv ON vs.visit_id = pv.id
            LEFT JOIN employees e ON pv.doctor_id = e.id
            WHERE pv.patient_id = ?
              AND vs.js_tooth IS NOT NULL
              AND vs.js_tooth != ''
              AND s.department_id = 1
        ");
        $stmt->execute([$patientId]);
        $results = $stmt->fetchAll();

        // 2. من visit_procedures (إجراءات الزيارة) - سن واحد لكل سجل
        $stmtVp = $pdo->prepare("
            SELECT vp.tooth_number as js_tooth, vp.service_id, vp.visit_id,
                   s.service_name_ar, s.service_name,
                   s.service_icon_color, s.service_icon_code,
                   NULL as category_name,
                   pv.visit_date, pv.visit_number,
                   e.first_name as doctor_first_name,
                   e.last_name as doctor_last_name,
                   'procedure' as source
            FROM visit_procedures vp
            JOIN services s ON vp.service_id = s.id
            JOIN patient_visits pv ON vp.visit_id = pv.id
            LEFT JOIN employees e ON vp.doctor_id = e.id
            WHERE pv.patient_id = ?
              AND vp.tooth_number IS NOT NULL
              AND vp.tooth_number != ''
              AND vp.status NOT IN ('CANCELLED', 'POSTPONED')
              AND s.department_id = 1
        ");
        $stmtVp->execute([$patientId]);
        $results = array_merge($results, $stmtVp->fetchAll());

        // 3. من invoice_items (الفواتير المباشرة) - استخراج الأسنان من item_description_ar
        $stmt2 = $pdo->prepare("
            SELECT ii.id as item_id, ii.item_description_ar, ii.service_id,
                   s.service_name_ar, s.service_name,
                   s.service_icon_color, s.service_icon_code,
                   NULL as category_name,
                   i.invoice_date, i.invoice_number,
                   'invoice' as source
            FROM invoice_items ii
            JOIN invoices i ON ii.invoice_id = i.id
            JOIN services s ON ii.service_id = s.id
            WHERE i.patient_id = ?
              AND ii.item_description_ar LIKE '%الأسنان:%'
              AND i.status != 'CANCELLED'
              AND s.department_id = 1
        ");
        $stmt2->execute([$patientId]);
        while ($row = $stmt2->fetch()) {
            $desc = $row['item_description_ar'];
            if (preg_match('/الأسنان:\s*([\d,\s;]+)/', $desc, $m)) {
                $row['js_tooth'] = str_replace(',', ';', $m[1]);
                $row['visit_id'] = null;
                $row['visit_number'] = null;
                $row['visit_date'] = $row['invoice_date'];
                $results[] = $row;
            }
        }

        // ترتيب حسب التاريخ تنازلياً
        usort($results, function($a, $b) {
            $da = $a['visit_date'] ?? $a['invoice_date'] ?? '';
            $db = $b['visit_date'] ?? $b['invoice_date'] ?? '';
            return strcmp($db, $da);
        });

        return $results;
    } catch (Exception $e) {
        error_log("Error getting teeth chart: " . $e->getMessage());
        return [];
    }
}

/**
 * جلب حالة الأسنان للمريض (موجود/مفقود/مخلوع)
 */
function getPatientToothStatuses($pdo, $patientId) {
    try {
        $stmt = $pdo->prepare("
            SELECT pt.id as patient_tooth_id, pt.tooth_status, pt.notes, t.fdi_code, t.name_ar
            FROM patient_teeth pt
            JOIN teeth t ON pt.tooth_id = t.id
            WHERE pt.patient_id = ?
        ");
        $stmt->execute([$patientId]);
        $result = [];
        while ($row = $stmt->fetch()) {
            $result[$row['fdi_code']] = [
                'status' => $row['tooth_status'],
                'notes' => $row['notes'] ?? '',
                'name_ar' => $row['name_ar'] ?? '',
                'patient_tooth_id' => $row['patient_tooth_id']
            ];
        }
        return $result;
    } catch (Exception $e) {
        error_log("Error getting tooth statuses: " . $e->getMessage());
        return [];
    }
}

/**
 * جلب عناصر خطة العلاج للمريض مع السن المرتبط
 * @param PDO $pdo
 * @param int $patientId
 * @return array
 */
function getPatientTreatmentPlanItems($pdo, $patientId) {
    try {
        $where = "WHERE tp.patient_id = ? AND tpi.tooth_id IS NOT NULL AND tpi.status IN ('PENDING', 'IN_PROGRESS')";
        $params = [$patientId];
        if (!isAdminOrAccountant()) {
            $curEid = isset($_SESSION['employee_id']) ? (int)$_SESSION['employee_id'] : 0;
            $curUid = (int)($_SESSION['user_id'] ?? 0);
            $cond = [];
            if ($curEid > 0) { $cond[] = "tp.doctor_id = ?"; $params[] = $curEid; }
            if ($curUid > 0) { $cond[] = "tp.created_by = ?"; $params[] = $curUid; }
            if ($curEid > 0) {
                try {
                    $uds = $pdo->prepare("SELECT department_id FROM employee_departments WHERE employee_id = ? AND is_active = 1");
                    $uds->execute([$curEid]);
                    $udd = array_column($uds->fetchAll(PDO::FETCH_ASSOC), 'department_id');
                    if (!empty($udd)) {
                        $ph = implode(',', array_fill(0, count($udd), '?'));
                        $cond[] = "tp.department_id IN ($ph)";
                        foreach ($udd as $d) { $params[] = (int)$d; }
                    }
                } catch (Exception $e) {}
            }
            if (!empty($cond)) { $where .= " AND (" . implode(' OR ', $cond) . ")"; }
            else { $where .= " AND 1=0"; }
        }
        $stmt = $pdo->prepare("
            SELECT tpi.*, tp.id as plan_id, tp.plan_name_ar, tp.status as plan_status,
                   s.service_name_ar, s.service_name, s.service_icon_color, s.service_icon_code,
                   t.fdi_code, t.name_ar as tooth_name_ar
            FROM treatment_plan_items tpi
            JOIN treatment_plans tp ON tpi.plan_id = tp.id
            JOIN services s ON tpi.service_id = s.id
            LEFT JOIN teeth t ON tpi.tooth_id = t.id
            $where
            ORDER BY tpi.sequence_order, tpi.id
        ");
        $stmt->execute($params);
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $byTooth = [];
        foreach ($results as $row) {
            $code = $row['fdi_code'];
            if (!isset($byTooth[$code])) {
                $byTooth[$code] = [];
            }
            $byTooth[$code][] = $row;
        }
        return $byTooth;
    } catch (Exception $e) {
        error_log("Error getting treatment plan items: " . $e->getMessage());
        return [];
    }
}

/**
 * جلب تاريخ حالة الأسنان للمريض
 * @param PDO $pdo
 * @param int $patientId
 * @return array
 */
function getPatientToothConditionHistory($pdo, $patientId) {
    try {
        $stmt = $pdo->prepare("
            SELECT tch.*, pt.tooth_id, t.fdi_code
            FROM tooth_condition_history tch
            JOIN patient_teeth pt ON tch.patient_tooth_id = pt.id
            JOIN teeth t ON pt.tooth_id = t.id
            WHERE pt.patient_id = ?
            ORDER BY tch.assessment_date DESC
        ");
        $stmt->execute([$patientId]);
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $byTooth = [];
        foreach ($results as $row) {
            $code = $row['fdi_code'];
            if (!isset($byTooth[$code])) {
                $byTooth[$code] = [];
            }
            $byTooth[$code][] = $row;
        }
        return $byTooth;
    } catch (Exception $e) {
        error_log("Error getting tooth condition history: " . $e->getMessage());
        return [];
    }
}

/**
 * جلب معلومات جميع الأسنان (للأسماء الرسمية)
 * @param PDO $pdo
 * @return array
 */
function getAllTeethInfo($pdo) {
    try {
        $stmt = $pdo->query("
            SELECT id, fdi_code, name_ar, name_en, short_name_ar, short_name_en, 
                   tooth_type, arch, quadrant, position_number
            FROM teeth 
            WHERE is_active = 1 
            ORDER BY display_order
        ");
        $results = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        $byCode = [];
        foreach ($results as $row) {
            $byCode[$row['fdi_code']] = $row;
        }
        return $byCode;
    } catch (Exception $e) {
        error_log("Error getting teeth info: " . $e->getMessage());
        return [];
    }
}

/**
 * إنشاء كشف حساب للمريض (Patient Statement)
 * يعرض ملخص مالي كامل: فواتير، مدفوعات، أرصدة، رصيد تحت الحساب
 */
function handlePatientStatement($pdo, $patientId) {
    if ($patientId <= 0) {
        showMessage('error', 'معرف المريض غير صالح');
        header('Location: patients.php');
        exit;
    }
    
    // التحقق من صلاحية عرض البيانات المالية
    $canViewAll = true;
    $employeeId = null;
    try {
        $userStmt = $pdo->prepare("
            SELECT u.employee_id, r.role_key
            FROM users u LEFT JOIN roles r ON u.role_id = r.id WHERE u.id = ?
        ");
        $userStmt->execute([$_SESSION['user_id']]);
        $userData = $userStmt->fetch(PDO::FETCH_ASSOC);
        if ($userData) {
            $employeeId = (int)($userData['employee_id'] ?? 0);
            $roleKey = strtolower($userData['role_key'] ?? '');
            $privilegedRoles = ['super_admin', 'admin', 'accountant', 'receptionist'];
            $isPrivileged = in_array($roleKey, $privilegedRoles, true) || (int)($_SESSION['user_id'] ?? 0) === 1;
            if (!$isPrivileged) {
                $canViewAll = false;
            }
            if (!$employeeId && !$isPrivileged) {
                $canViewAll = false;
            }
        } else {
            $canViewAll = false;
        }
    } catch (Exception $e) {
        $canViewAll = false;
    }
    
    // حماية: المستخدم غير المخوّل لا يرى إلا المرضى المرتبطين بزياراته
    $privilegedRoles = ['super_admin', 'admin', 'accountant', 'receptionist'];
    $isPrivilegedStmt = in_array(strtolower($_SESSION['role_key'] ?? ''), $privilegedRoles, true) || (int)($_SESSION['user_id'] ?? 0) === 1;
    if (!$isPrivilegedStmt) {
        $empId = (int)($_SESSION['employee_id'] ?? 0);
        if (!$empId) {
            showMessage('error', 'ليس لديك صلاحية لعرض كشف حساب هذا المريض');
            header('Location: patients.php');
            exit;
        }
        $relStmt = $pdo->prepare("SELECT 1 FROM patient_visits WHERE patient_id = ? AND doctor_id = ? LIMIT 1");
        $relStmt->execute([$patientId, $empId]);
        if (!$relStmt->fetch()) {
            showMessage('error', 'ليس لديك صلاحية لعرض كشف حساب هذا المريض');
            header('Location: patients.php');
            exit;
        }
    }

    // جلب بيانات المريض
    $patient = getPatientById($pdo, $patientId);
    if (!$patient) {
        showMessage('error', 'المريض غير موجود');
        header('Location: patients.php');
        exit;
    }
    
    // جلب الإحصائيات
    $stats = getPatientStats($pdo, $patientId, $employeeId, $canViewAll);
    
    // جلب الفواتير (جميعها وليس محدودة بـ 20)
    $doctorFilter = '';
    $params = [$patientId];
    if (!$canViewAll && $employeeId) {
        $doctorFilter = ' AND i.id IN (SELECT DISTINCT inv.id FROM invoices inv JOIN patient_visits pv ON inv.visit_id = pv.id WHERE pv.doctor_id = ?)';
        $params[] = $employeeId;
    }
    $stmt = $pdo->prepare("
        SELECT i.*, u.full_name as created_by_name
        FROM invoices i
        LEFT JOIN users u ON i.created_by = u.id
        WHERE i.patient_id = ? AND i.status != 'CANCELLED' AND i.deleted_at IS NULL $doctorFilter
        ORDER BY i.invoice_date ASC
    ");
    $stmt->execute($params);
    $invoices = $stmt->fetchAll();
    
    // جلب سندات القبض (المدفوعات)
    $stmt = $pdo->prepare("
        SELECT r.*, i.invoice_number as inv_no, pm.method_name_ar as method_name_ar, u.full_name as created_by_name
        FROM receivables r
        LEFT JOIN invoices i ON r.invoice_id = i.id
        LEFT JOIN payment_methods pm ON r.method_id = pm.id
        LEFT JOIN users u ON r.created_by = u.id
        WHERE r.patient_id = ? AND r.status = 'COMPLETED' AND r.deleted_at IS NULL
        AND COALESCE(r.transaction_type, 'PAYMENT') NOT IN ('EXCHANGE_OUT', 'ExADV')
        ORDER BY r.payment_date ASC
    ");
    $stmt->execute([$patientId]);
    $receivables = $stmt->fetchAll();
    
    // جلب الدفعات تحت الحساب (patient_credits)
    $stmt = $pdo->prepare("SELECT pc.*, r.receipt_number, r.advance_number, uc.full_name AS created_by_name, uu.full_name AS updated_by_name FROM patient_credits pc LEFT JOIN receivables r ON pc.source_receipt_id = r.id LEFT JOIN users uc ON pc.created_by = uc.id LEFT JOIN users uu ON pc.updated_by = uu.id WHERE pc.patient_id = ? AND pc.deleted_at IS NULL ORDER BY pc.created_at DESC");
    $stmt->execute([$patientId]);
    $patientCredits = $stmt->fetchAll();
    $creditBalance = 0;
    foreach ($patientCredits as $pc) {
        $creditBalance += (float)$pc['remaining_usd'];
    }
    
    // جلب معلومات العيادة
    $clinic_info = getClinicInfo($pdo);
    
    // إعداد البيانات للقالب
    require_once 'templates/patient_statement.php';
    exit;
}

// ============================================
// دوال معالجة الإجراءات (CRUD)
// ============================================

/**
 * قيمة الجنس المقبولة من قاعدة البيانات (MALE/FEMALE) أو NULL
 */
function patientGenderValue($value) {
    $value = strtoupper(trim((string)$value));
    return in_array($value, ['MALE', 'FEMALE'], true) ? $value : null;
}

/**
 * إضافة مريض جديد
 */
function handleAddPatient($pdo, $data) {
    if (empty($data['first_name']) || empty($data['last_name']) || empty($data['phone'])) {
        showMessage('error', 'يرجى ملء جميع الحقول المطلوبة');
        header('Location: patients.php?action=add');
        exit;
    }
    
    if (!empty($data['national_id'])) {
        $checkStmt = $pdo->prepare("SELECT id FROM patients WHERE national_id = ?");
        $checkStmt->execute([$data['national_id']]);
        if ($checkStmt->fetch()) {
            showMessage('error', 'رقم الهوية موجود مسبقاً');
            header('Location: patients.php?action=add');
            exit;
        }
    }
    
    $patientNumber = generatePatientNumber($pdo);
    
    $stmt = $pdo->prepare("
        INSERT INTO patients 
        (patient_number, first_name, father_name, last_name, national_id, date_of_birth, 
         gender, blood_type, phone, mobile, email, address, city,
         emergency_contact_name, emergency_contact_phone, medical_history, 
         allergies, current_medications, occupation, marital_status, 
         insurance_provider, insurance_number, telegram_chat_id, status, created_by, created_at) 
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
    ");
    
    $result = $stmt->execute([
        $patientNumber,
        $data['first_name'],
        $data['father_name'] ?? null,
        $data['last_name'],
        $data['national_id'] ?? null,
        !empty($data['date_of_birth']) ? $data['date_of_birth'] : null,
        patientGenderValue($data['gender'] ?? null),
        !empty($data['blood_type']) ? $data['blood_type'] : null,
        $data['phone'],
        $data['mobile'] ?? null,
        $data['email'] ?? null,
        $data['address'] ?? null,
        $data['city'] ?? null,
        $data['emergency_contact_name'] ?? null,
        $data['emergency_contact_phone'] ?? null,
        $data['medical_history'] ?? null,
        $data['allergies'] ?? null,
        $data['current_medications'] ?? null,
        $data['occupation'] ?? null,
        !empty($data['marital_status']) ? $data['marital_status'] : null,
        $data['insurance_provider'] ?? null,
        !empty($data['insurance_number']) ? $data['insurance_number'] : null,
        $data['telegram_chat_id'] ?? null,
        'ACTIVE',
        $_SESSION['user_id']
    ]);
    
    if ($result) {
        $newPatientId = $pdo->lastInsertId();
        if (function_exists('logAudit')) {
            $newPatient = getPatientById($pdo, $newPatientId);
            logAudit($pdo, 'INSERT', 'patients', $newPatientId, null, $newPatient);
        }
        showMessage('success', 'تم إضافة المريض بنجاح');
        header("Location: patients.php?action=view&id=$newPatientId");
        exit;
    } else {
        showMessage('error', 'فشل في إضافة المريض');
        header('Location: patients.php?action=add');
        exit;
    }
}

/**
 * تعديل بيانات مريض
 */
function handleEditPatient($pdo, $data, $patientId) {
    $privilegedPatientEditRoles = ['super_admin', 'admin', 'accountant', 'receptionist'];
    $isPrivilegedPatientEditor = in_array(strtolower($_SESSION['role_key'] ?? ''), $privilegedPatientEditRoles, true) || (int)($_SESSION['user_id'] ?? 0) === 1;
    if (!$isPrivilegedPatientEditor) {
        $empId = (int)($_SESSION['employee_id'] ?? 0);
        $relStmt = $pdo->prepare("SELECT 1 FROM patient_visits WHERE patient_id = ? AND doctor_id = ? LIMIT 1");
        $relStmt->execute([$patientId, $empId]);
        if (!$relStmt->fetch()) {
            showMessage('error', 'ليس لديك صلاحية لتعديل هذا المريض');
            header('Location: patients.php');
            exit;
        }
    }
    if (empty($data['first_name']) || empty($data['last_name']) || empty($data['phone'])) {
        showMessage('error', 'يرجى ملء جميع الحقول المطلوبة');
        header("Location: patients.php?action=edit&id=$patientId");
        exit;
    }
    
    $oldData = getPatientById($pdo, $patientId);
    
    if (!$oldData) {
        showMessage('error', 'المريض غير موجود');
        header("Location: patients.php");
        exit;
    }
    
    if (!empty($data['national_id']) && $data['national_id'] != ($oldData['national_id'] ?? '')) {
        $checkStmt = $pdo->prepare("SELECT id FROM patients WHERE national_id = ? AND id != ?");
        $checkStmt->execute([$data['national_id'], $patientId]);
        if ($checkStmt->fetch()) {
            showMessage('error', 'رقم الهوية موجود مسبقاً لمريض آخر');
            header("Location: patients.php?action=edit&id=$patientId");
            exit;
        }
    }
    
    $stmt = $pdo->prepare("
        UPDATE patients SET 
        first_name = ?, father_name = ?, last_name = ?, national_id = ?, date_of_birth = ?, 
        gender = ?, blood_type = ?, phone = ?, mobile = ?, email = ?, 
        address = ?, city = ?, emergency_contact_name = ?, emergency_contact_phone = ?, 
        medical_history = ?, allergies = ?, current_medications = ?, 
        occupation = ?, marital_status = ?, insurance_provider = ?, insurance_number = ?,
        telegram_chat_id = ?,
        updated_at = CURRENT_TIMESTAMP,
        updated_by = ?
        WHERE id = ?
    ");
    
    $result = $stmt->execute([
        $data['first_name'],
        $data['father_name'] ?? null,
        $data['last_name'],
        $data['national_id'] ?? null,
        !empty($data['date_of_birth']) ? $data['date_of_birth'] : null,
        patientGenderValue($data['gender'] ?? null),
        !empty($data['blood_type']) ? $data['blood_type'] : null,
        $data['phone'],
        $data['mobile'] ?? null,
        $data['email'] ?? null,
        $data['address'] ?? null,
        $data['city'] ?? null,
        $data['emergency_contact_name'] ?? null,
        $data['emergency_contact_phone'] ?? null,
        $data['medical_history'] ?? null,
        $data['allergies'] ?? null,
        $data['current_medications'] ?? null,
        $data['occupation'] ?? null,
        !empty($data['marital_status']) ? $data['marital_status'] : null,
        $data['insurance_provider'] ?? null,
        !empty($data['insurance_number']) ? $data['insurance_number'] : null,
        $data['telegram_chat_id'] ?? null,
        $_SESSION['user_id'],
        $patientId
    ]);
    
    if ($result) {
        if (function_exists('logAudit')) {
            $newData = getPatientById($pdo, $patientId);
            logAudit($pdo, 'UPDATE', 'patients', $patientId, $oldData, $newData);
        }
        showMessage('success', 'تم تحديث بيانات المريض بنجاح');
        header("Location: patients.php?action=view&id=$patientId");
        exit;
    } else {
        showMessage('error', 'فشل في تحديث بيانات المريض');
        header("Location: patients.php?action=edit&id=$patientId");
        exit;
    }
}

/**
 * تحديث حالة المريض
 */
function handleUpdateStatus($pdo, $patientId, $status) {
    $privilegedPatientEditRoles = ['super_admin', 'admin', 'accountant', 'receptionist'];
    $isPrivilegedPatientEditor = in_array(strtolower($_SESSION['role_key'] ?? ''), $privilegedPatientEditRoles, true) || (int)($_SESSION['user_id'] ?? 0) === 1;
    if (!$isPrivilegedPatientEditor) {
        $empId = (int)($_SESSION['employee_id'] ?? 0);
        $relStmt = $pdo->prepare("SELECT 1 FROM patient_visits WHERE patient_id = ? AND doctor_id = ? LIMIT 1");
        $relStmt->execute([$patientId, $empId]);
        if (!$relStmt->fetch()) {
            showMessage('error', 'ليس لديك صلاحية لتغيير حالة هذا المريض');
            header('Location: patients.php');
            exit;
        }
    }
    if (!hasPermission('patients', 'allow_edit')) {
        showMessage('error', 'ليس لديك صلاحية لتغيير حالة المريض');
        header('Location: patients.php');
        exit;
    }
    
    try {
        $pdo->beginTransaction();
        
        $validStatuses = ['ACTIVE', 'INACTIVE', 'BLOCKED'];
        if (!in_array($status, $validStatuses)) {
            showMessage('error', 'حالة غير صالحة');
            header('Location: patients.php');
            exit;
        }
        
        $oldData = getPatientById($pdo, $patientId);
        
        if (!$oldData) {
            showMessage('error', 'المريض غير موجود');
            header('Location: patients.php');
            exit;
        }
        
        $stmt = $pdo->prepare("UPDATE patients SET status = ?, updated_at = CURRENT_TIMESTAMP, updated_by = ? WHERE id = ?");
        $result = $stmt->execute([$status, $_SESSION['user_id'], $patientId]);
        
        if ($result) {
            if (function_exists('logAudit')) {
                $newData = getPatientById($pdo, $patientId);
                logAudit($pdo, 'UPDATE_STATUS', 'patients', $patientId, $oldData, $newData);
            }
            $pdo->commit();
            
            $statusMessages = [
                'ACTIVE' => 'تم تفعيل المريض بنجاح',
                'INACTIVE' => 'تم إيقاف المريض بنجاح',
                'BLOCKED' => 'تم حظر المريض بنجاح'
            ];
            showMessage('success', $statusMessages[$status]);
        } else {
            showMessage('error', 'فشل في تحديث حالة المريض');
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("Error in handleUpdateStatus: " . $e->getMessage());
        showMessage('error', 'حدث خطأ أثناء تحديث حالة المريض: ');
    }
    
    header('Location: patients.php');
    exit;
}

/**
 * حذف مريض
 */
function handleDeletePatient($pdo, $patientId) {
    $privilegedPatientEditRoles = ['super_admin', 'admin', 'accountant', 'receptionist'];
    $isPrivilegedPatientEditor = in_array(strtolower($_SESSION['role_key'] ?? ''), $privilegedPatientEditRoles, true) || (int)($_SESSION['user_id'] ?? 0) === 1;
    if (!$isPrivilegedPatientEditor) {
        $empId = (int)($_SESSION['employee_id'] ?? 0);
        $relStmt = $pdo->prepare("SELECT 1 FROM patient_visits WHERE patient_id = ? AND doctor_id = ? LIMIT 1");
        $relStmt->execute([$patientId, $empId]);
        if (!$relStmt->fetch()) {
            showMessage('error', 'ليس لديك صلاحية لحذف هذا المريض');
            header('Location: patients.php');
            exit;
        }
    }
    if (!hasPermission('patients', 'allow_delete')) {
        showMessage('error', 'ليس لديك صلاحية لحذف المرضى');
        header('Location: patients.php');
        exit;
    }
    
    try {
        $pdo->beginTransaction();
        
        $oldData = getPatientById($pdo, $patientId);
        
        if (!$oldData) {
            showMessage('error', 'المريض غير موجود');
            header('Location: patients.php');
            exit;
        }
        
        // التحقق من وجود سجلات مرتبطة
        $tables = [
            'appointments' => 'مواعيد',
            'patient_visits' => 'زيارات',
            'invoices' => 'فواتير',
            'medical_records' => 'سجلات طبية',
            'prosthetic_orders' => 'طلبات تعويضات',
            'prescriptions' => 'وصفات طبية',
            'lab_requests' => 'طلبات مختبر'
        ];
        
        $hasRelations = false;
        $relationsList = [];
        
        foreach ($tables as $table => $arabicName) {
            try {
                $checkStmt = $pdo->prepare("SELECT COUNT(*) FROM $table WHERE patient_id = ?");
                $checkStmt->execute([$patientId]);
                $count = $checkStmt->fetchColumn();
                
                if ($count > 0) {
                    $hasRelations = true;
                    $relationsList[] = "$arabicName ($count)";
                }
            } catch (Exception $e) {
                // تجاهل الجداول غير الموجودة
                continue;
            }
        }
        
        if ($hasRelations) {
            showMessage('error', 'لا يمكن حذف المريض لأنه مرتبط بالسجلات التالية: ' . implode('، ', $relationsList));
            header('Location: patients.php');
            exit;
        }
        
        // حذف الملفات المرتبطة
        $filesStmt = $pdo->prepare("SELECT file_path FROM patient_files WHERE patient_id = ?");
        $filesStmt->execute([$patientId]);
        $files = $filesStmt->fetchAll();
        
        foreach ($files as $file) {
            $filePath = $_SERVER['DOCUMENT_ROOT'] . BASE_URL . '/' . ltrim($file['file_path'], '/');
            if (file_exists($filePath)) {
                @unlink($filePath);
            }
        }
        
        $deleteFilesStmt = $pdo->prepare("DELETE FROM patient_files WHERE patient_id = ?");
        $deleteFilesStmt->execute([$patientId]);
        
        $stmt = $pdo->prepare("DELETE FROM patients WHERE id = ?");
        $result = $stmt->execute([$patientId]);
        
        if ($result) {
            if (function_exists('logAudit')) {
                logAudit($pdo, 'DELETE', 'patients', $patientId, $oldData, null);
            }
            $pdo->commit();
            showMessage('success', 'تم حذف المريض بنجاح');
        } else {
            showMessage('error', 'فشل في حذف المريض');
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("Error in handleDeletePatient: " . $e->getMessage());
        showMessage('error', 'حدث خطأ أثناء حذف المريض: ' . $e->getMessage());
    }
    
    header('Location: patients.php');
    exit;
}

/**
 * حذف ملف مريض
 */
function handleDeleteFile($pdo, $fileId, $patientId) {
    $canDeleteFile = hasPermission('patients', 'allow_delete')
        || (strtolower((string)($_SESSION['role_key'] ?? '')) === 'doctor');
    if (!$canDeleteFile) {
        showMessage('error', 'ليس لديك صلاحية لحذف الملفات');
        header("Location: patients.php?action=view&id=$patientId&tab=files");
        exit;
    }
    
    // الصلاحيات المتقدمة: مالك الملف (رافعه/منشئه) أو دور معفى فقط
    if (!canDeleteResource('patient_file', (int)$fileId)) {
        error_log("DELETE_FILE: Ownership denied - file_id=$fileId, user_id=" . ($_SESSION['user_id'] ?? 'none'));
        showMessage('error', 'لا تملك صلاحية حذف هذا الملف — تخصّ لمن رفعه');
        header("Location: patients.php?action=view&id=$patientId&tab=files");
        exit;
    }
    
    try {
        $pdo->beginTransaction();
        
        $stmt = $pdo->prepare("SELECT * FROM patient_files WHERE id = ? AND patient_id = ?");
        $stmt->execute([$fileId, $patientId]);
        $file = $stmt->fetch();
        
        if (!$file) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            showMessage('error', 'الملف غير موجود');
            header("Location: patients.php?action=view&id=$patientId&tab=files");
            exit;
        }
        
        $filePath = defined('APP_ROOT') ? APP_ROOT . '/' . ltrim($file['file_path'], '/') : $_SERVER['DOCUMENT_ROOT'] . '/' . ltrim($file['file_path'], '/');
        $filePath = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $filePath);
        if (file_exists($filePath)) {
            if (!@unlink($filePath)) {
                error_log("Warning: Could not delete physical file: $filePath");
            }
        } else {
            error_log("File not found on disk, deleting DB record only: $filePath");
        }
        
        $deleteStmt = $pdo->prepare("DELETE FROM patient_files WHERE id = ?");
        $deleteStmt->execute([$fileId]);
        
        if (function_exists('logAudit')) {
            logAudit($pdo, 'DELETE', 'patient_files', $fileId, $file, null);
        }
        
        $pdo->commit();
        showMessage('success', 'تم حذف الملف بنجاح');
        
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("Error in handleDeleteFile: " . $e->getMessage());
        showMessage('error', 'حدث خطأ أثناء حذف الملف');
    }
    
    header("Location: patients.php?action=view&id=$patientId&tab=files");
    exit;
}

function handleRenameFile($pdo, $fileId, $patientId, $newName) {
    if (!hasPermission('patients', 'allow_edit')) {
        showMessage('error', 'ليس لديك صلاحية لتعديل اسم الملف');
        header("Location: patients.php?action=view&id=$patientId&tab=files");
        exit;
    }
    
    // الصلاحيات المتقدمة: مالك الملف (رافعه/منشئه) أو دور معفى فقط
    if (!canEditResource('patient_file', (int)$fileId)) {
        error_log("RENAME_FILE: Ownership denied - file_id=$fileId, user_id=" . ($_SESSION['user_id'] ?? 'none'));
        showMessage('error', 'لا تملك صلاحية تعديل هذا الملف — تخصّ لمن رفعه');
        header("Location: patients.php?action=view&id=$patientId&tab=files");
        exit;
    }
    
    try {
        $stmt = $pdo->prepare("SELECT * FROM patient_files WHERE id = ? AND patient_id = ?");
        $stmt->execute([$fileId, $patientId]);
        $file = $stmt->fetch();
        
        if (!$file) {
            showMessage('error', 'الملف غير موجود');
            header("Location: patients.php?action=view&id=$patientId&tab=files");
            exit;
        }
        
        $updateStmt = $pdo->prepare("UPDATE patient_files SET original_name = ? WHERE id = ?");
        $updateStmt->execute([$newName, $fileId]);
        
        if (function_exists('logAudit')) {
            logAudit($pdo, 'UPDATE', 'patient_files', $fileId, ['original_name' => $file['original_name']], ['original_name' => $newName]);
        }
        
        showMessage('success', 'تم تعديل اسم الملف بنجاح');
    } catch (Exception $e) {
        error_log("Error in handleRenameFile: " . $e->getMessage());
        showMessage('error', 'حدث خطأ أثناء تعديل اسم الملف');
    }
    
    header("Location: patients.php?action=view&id=$patientId&tab=files");
    exit;
}


/**
 * تصدير بيانات المرضى
 */
function handleExportPatients($pdo, $format = 'csv', $search = '', $status = '') {
    if (!hasPermission('patients', 'allow_export')) {
        showMessage('error', 'ليس لديك صلاحية لتصدير بيانات المرضى');
        header('Location: patients.php');
        exit;
    }
    try {
        $whereConditions = [];
        $params = [];
        
        // تحديد صلاحية عرض كل المرضى (استعلام مباشر)
        // فقط المحاسب، الاستقبال، الادمن (والمدير العام) يرون جميع المرضى.
        $employeeId = null;
        $canViewAll = false;
        try {
            $userStmt = $pdo->prepare("
                SELECT u.employee_id, r.role_key
                FROM users u
                LEFT JOIN roles r ON u.role_id = r.id
                WHERE u.id = ?
            ");
            $userStmt->execute([$_SESSION['user_id']]);
            $userData = $userStmt->fetch(PDO::FETCH_ASSOC);
            if ($userData) {
                $employeeId = $userData['employee_id'];
                $roleKey = strtolower($userData['role_key'] ?? '');
                $privilegedRoles = ['super_admin', 'admin', 'accountant', 'receptionist'];
                if (in_array($roleKey, $privilegedRoles, true) || (int)($_SESSION['user_id'] ?? 0) === 1) {
                    $canViewAll = true;
                }
            }
        } catch (Exception $e) {
            error_log("Error checking user role for export: " . $e->getMessage());
        }
        
        if (!empty($search)) {
            $nameSearch = buildWordSearchConditions($search, ['first_name', 'father_name', 'last_name'], 'pos');
            $whereConditions[] = "({$nameSearch['conditions']} OR patient_number LIKE ? OR phone LIKE ? OR national_id LIKE ?)";
            $searchTerm = "%$search%";
            $params = array_merge($params, $nameSearch['params'], [$searchTerm, $searchTerm, $searchTerm]);
        }
        
        if (!empty($status)) {
            $whereConditions[] = "status = ?";
            $params[] = $status;
        }
        
        // تقييد المرضى حسب المستخدم: يرى فقط المرضى المرتبطين بزياراته (doctor_id)
        if (!$canViewAll) {
            if ($employeeId) {
                $whereConditions[] = "id IN (SELECT DISTINCT v.patient_id FROM patient_visits v WHERE v.doctor_id = ? AND v.deleted_at IS NULL)";
                $params[] = $employeeId;
            } else {
                $whereConditions[] = "1=0";
            }
        }
        
        $whereClause = empty($whereConditions) ? '' : 'WHERE ' . implode(' AND ', $whereConditions);
        
        $sql = "SELECT * FROM patients $whereClause ORDER BY " . (!empty($search) ? "first_name ASC, father_name ASC, last_name ASC" : "created_at DESC");
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $patients = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        if ($format === 'csv') {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="patients_' . date('Y-m-d') . '.csv"');
            
            $output = fopen('php://output', 'w');
            fprintf($output, chr(0xEF).chr(0xBB).chr(0xBF));
            
            fputcsv($output, [
                'رقم المريض', 'الاسم الأول', 'اسم الأب', 'الاسم الأخير', 'رقم الهوية',
                'تاريخ الميلاد', 'الجنس', 'فصيلة الدم', 'الهاتف', 'الجوال', 'البريد الإلكتروني',
                'العنوان', 'المدينة', 'جهة اتصال طوارئ', 'هاتف الطوارئ', 'المهنة',
                'الحالة الاجتماعية', 'شركة التأمين', 'رقم التأمين', 'الحالة', 'تاريخ الإضافة'
            ]);
            
            foreach ($patients as $patient) {
                fputcsv($output, [
                    $patient['patient_number'],
                    $patient['first_name'],
                    $patient['father_name'] ?? '',
                    $patient['last_name'],
                    $patient['national_id'] ?? '',
                    $patient['date_of_birth'] ?? '',
                    $patient['gender'] == 'MALE' ? 'ذكر' : ($patient['gender'] == 'FEMALE' ? 'أنثى' : ''),
                    $patient['blood_type'] ?? '',
                    $patient['phone'] ?? '',
                    $patient['mobile'] ?? '',
                    $patient['email'] ?? '',
                    $patient['address'] ?? '',
                    $patient['city'] ?? '',
                    $patient['emergency_contact_name'] ?? '',
                    $patient['emergency_contact_phone'] ?? '',
                    $patient['occupation'] ?? '',
                    $patient['marital_status'] ?? '',
                    $patient['insurance_provider'] ?? '',
                    $patient['insurance_number'] ?? '',
                    $patient['status'],
                    $patient['created_at']
                ]);
            }
            
            fclose($output);
            exit;
        } elseif ($format === 'excel') {
            header('Content-Type: application/vnd.ms-excel');
            header('Content-Disposition: attachment; filename="patients_' . date('Y-m-d') . '.xls"');
            
            echo '<table border="1">';
            echo '<tr>';
            echo '<th>رقم المريض</th><th>الاسم الأول</th><th>اسم الأب</th><th>الاسم الأخير</th><th>رقم الهوية</th>';
            echo '<th>تاريخ الميلاد</th><th>الجنس</th><th>فصيلة الدم</th><th>الهاتف</th><th>الجوال</th>';
            echo '<th>البريد الإلكتروني</th><th>العنوان</th><th>المدينة</th><th>جهة اتصال طوارئ</th>';
            echo '<th>هاتف الطوارئ</th><th>المهنة</th><th>الحالة الاجتماعية</th><th>شركة التأمين</th>';
            echo '<th>رقم التأمين</th><th>الحالة</th><th>تاريخ الإضافة</th>';
            echo '</tr>';
            
            foreach ($patients as $patient) {
                echo '<tr>';
                echo '<td>' . htmlspecialchars($patient['patient_number']) . '</td>';
                echo '<td>' . htmlspecialchars($patient['first_name']) . '</td>';
                echo '<td>' . htmlspecialchars($patient['father_name'] ?? '') . '</td>';
                echo '<td>' . htmlspecialchars($patient['last_name']) . '</td>';
                echo '<td>' . htmlspecialchars($patient['national_id'] ?? '') . '</td>';
                echo '<td>' . htmlspecialchars($patient['date_of_birth'] ?? '') . '</td>';
                echo '<td>' . ($patient['gender'] == 'MALE' ? 'ذكر' : ($patient['gender'] == 'FEMALE' ? 'أنثى' : '')) . '</td>';
                echo '<td>' . htmlspecialchars($patient['blood_type'] ?? '') . '</td>';
                echo '<td>' . htmlspecialchars($patient['phone'] ?? '') . '</td>';
                echo '<td>' . htmlspecialchars($patient['mobile'] ?? '') . '</td>';
                echo '<td>' . htmlspecialchars($patient['email'] ?? '') . '</td>';
                echo '<td>' . htmlspecialchars($patient['address'] ?? '') . '</td>';
                echo '<td>' . htmlspecialchars($patient['city'] ?? '') . '</td>';
                echo '<td>' . htmlspecialchars($patient['emergency_contact_name'] ?? '') . '</td>';
                echo '<td>' . htmlspecialchars($patient['emergency_contact_phone'] ?? '') . '</td>';
                echo '<td>' . htmlspecialchars($patient['occupation'] ?? '') . '</td>';
                echo '<td>' . htmlspecialchars($patient['marital_status'] ?? '') . '</td>';
                echo '<td>' . htmlspecialchars($patient['insurance_provider'] ?? '') . '</td>';
                echo '<td>' . htmlspecialchars($patient['insurance_number'] ?? '') . '</td>';
                echo '<td>' . htmlspecialchars($patient['status']) . '</td>';
                echo '<td>' . htmlspecialchars($patient['created_at']) . '</td>';
                echo '</tr>';
            }
            
            echo '</table>';
            exit;
        }
    } catch (Exception $e) {
        showMessage('error', 'حدث خطأ أثناء التصدير: ');
        header('Location: patients.php');
        exit;
    }
}

/**
 * تسجيل دفعة تحت الحساب (رصيد دائن) لمريض دون فاتورة
 */
function handleAddAdvanceCredit($pdo, $patientId, $data) {
    if ($patientId <= 0) {
        showMessage('error', 'معرف المريض غير صالح');
        header("Location: patients.php");
        exit;
    }
    $paidAmount = (float)($data['paid_amount'] ?? 0);
    $paidCurrency = $data['paid_currency'] ?? 'USD';
    $exchangeRate = (float)($data['exchange_rate'] ?? 1);
    $equivalentUsd = (float)($data['equivalent_usd'] ?? 0);
    if ($equivalentUsd <= 0) {
        $equivalentUsd = $paidAmount * ($exchangeRate ?: 1);
    }
    $methodId = (int)($data['payment_method_id'] ?? 0);
    $notes = trim($data['notes'] ?? '');
    if ($paidAmount <= 0 || $equivalentUsd <= 0) {
        showMessage('error', 'يرجى إدخال مبلغ صحيح للدفعة تحت الحساب');
        header("Location: patients.php?action=view&id=$patientId&tab=financial");
        exit;
    }
    if (!$methodId) {
        $m = $pdo->query("SELECT id FROM payment_methods WHERE is_active = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $methodId = $m['id'] ?? 1;
    }
    // توليد رقمي الإيصال (RCP) والدفعة (ADV) و batch_id قبل المعاملة (لأن generateInvoiceNumber تستخدم DDL تُنهي المعاملة)
    $receiptNumber = generateInvoiceNumber($pdo, 'receipts', 'RCP');
    $advanceNumber = generateInvoiceNumber($pdo, 'receipts', 'ADV');
    $batch_id = generateBatchId();
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("INSERT INTO receivables (receipt_number, batch_id, advance_number, patient_id, amount_paid, paid_currency, amount_in_usd, exchange_rate, payment_date, method_id, notes, status, transaction_type, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), ?, ?, 'COMPLETED', 'ADVANCE', ?, NOW())");
        $stmt->execute([$receiptNumber, $batch_id, $advanceNumber, $patientId, $paidAmount, $paidCurrency, $equivalentUsd, $exchangeRate, $methodId, $notes ?: "دفعة تحت الحساب للمريض {$patientId}", $_SESSION['user_id']]);
        $receiptId = $pdo->lastInsertId();
        $stmt = $pdo->prepare("INSERT INTO patient_credits (patient_id, credit_usd, original_currency, original_amount, original_rate, source_receipt_id, source_invoice_id, status, remaining_usd, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, NULL, 'ACTIVE', ?, ?, NOW())");
        $stmt->execute([$patientId, $equivalentUsd, $paidCurrency, $paidAmount, $exchangeRate, $receiptId, $equivalentUsd, $_SESSION['user_id']]);
        $pdo->commit();
        showMessage('success', 'تم تسجيل دفعة تحت الحساب بقيمة ' . number_format($equivalentUsd, 2) . ' USD');
        header("Location: patients.php?action=view&id=$patientId&tab=financial");
        exit;
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("Error adding advance credit (patientId=$patientId): " . $e->getMessage());
        showMessage('error', 'خطأ: ' . $e->getMessage());
        header("Location: patients.php?action=view&id=$patientId&tab=financial");
        exit;
    }
}

function handleCancelAdvanceCredit($pdo, $patientId, $data) {
    $creditId = (int)($data['credit_id'] ?? 0);
    $reason = trim($data['cancel_reason'] ?? '');
    if ($creditId <= 0 || $patientId <= 0) {
        showMessage('error', 'بيانات غير صالحة');
        header("Location: patients.php?action=view&id=$patientId&tab=financial");
        exit;
    }
    if (!$reason) {
        showMessage('error', 'يرجى إدخال سبب الإلغاء');
        header("Location: patients.php?action=view&id=$patientId&tab=financial");
        exit;
    }
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT * FROM patient_credits WHERE id = ? AND patient_id = ? AND deleted_at IS NULL");
        $stmt->execute([$creditId, $patientId]);
        $credit = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$credit) {
            throw new Exception('سجل الرصيد غير موجود');
        }
        if ($credit['status'] === 'CANCELLED') {
            throw new Exception('هذا الرصيد ملغي بالفعل');
        }
        if ($credit['status'] === 'CONSUMED') {
            throw new Exception('لا يمكن إلغاء رصيد تم استهلاكه بالكامل');
        }
        $stmt = $pdo->prepare("UPDATE patient_credits SET status = 'CANCELLED', remaining_usd = 0, cancellation_reason = ?, cancelled_by = ?, cancelled_at = NOW(), updated_at = NOW() WHERE id = ?");
        $stmt->execute([$reason, $_SESSION['user_id'] ?? null, $creditId]);
        if ($credit['source_receipt_id']) {
            $stmt = $pdo->prepare("UPDATE receivables SET status = 'CANCELLED', updated_at = NOW() WHERE id = ?");
            $stmt->execute([$credit['source_receipt_id']]);
            // تنظيف مزامنة جدول payments لنفس السند
            deleteSyncedPayment($pdo, (int)$credit['source_receipt_id']);
        }
        $pdo->commit();
        showMessage('success', 'تم إلغاء الدفعة تحت الحساب بنجاح');
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("Error cancelling advance credit (creditId=$creditId): " . $e->getMessage());
        showMessage('error', 'خطأ: ' . $e->getMessage());
    }
    header("Location: patients.php?action=view&id=$patientId&tab=financial");
    exit;
}

/**
 * إعادة دفعة تحت الحساب للمريض نقداً بموجب سند صرف (REFUND سالب)
 */
function handleRefundAdvanceCredit($pdo, $patientId, $data) {
    $creditId = (int)($data['credit_id'] ?? 0);
    $amount = (float)($data['refund_amount'] ?? 0);
    $currency = strtoupper(trim($data['refund_currency'] ?? 'USD'));
    $rate = (float)($data['refund_rate'] ?? 1);
    $methodId = (int)($data['payment_method_id'] ?? 0);
    $notes = trim($data['notes'] ?? '');
    
    if ($creditId <= 0 || $patientId <= 0) {
        showMessage('error', 'بيانات غير صالحة');
        header("Location: patients.php?action=view&id=$patientId&tab=financial");
        exit;
    }
    if ($rate <= 0) $rate = 1;
    $amountUsd = $amount / $rate;
    if ($amount <= 0 || $amountUsd <= 0) {
        showMessage('error', 'يرجى إدخال مبلغ صحيح');
        header("Location: patients.php?action=view&id=$patientId&tab=financial");
        exit;
    }
    
    // التحقق من الرصيد المتاح في هذه الدفعة
    $stmt = $pdo->prepare("SELECT * FROM patient_credits WHERE id = ? AND patient_id = ? AND deleted_at IS NULL FOR UPDATE");
    $stmt->execute([$creditId, $patientId]);
    $credit = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$credit) {
        throw new Exception('سجل الرصيد غير موجود');
    }
    if ($credit['status'] === 'CANCELLED') {
        throw new Exception('هذا الرصيد ملغي بالفعل');
    }
    if (!in_array($credit['status'], ['ACTIVE','PARTIAL'])) {
        throw new Exception('لا يمكن الصرف من رصيد已完成 (CONSUMED)');
    }
    if ($amountUsd > (float)$credit['remaining_usd'] + 0.001) {
        throw new Exception("المبلغ المطلوب صرفه يتجاوز الرصيد المتبقي ({$credit['remaining_usd']} USD). المتاح للصرف: {$credit['remaining_usd']} USD");
    }
    
    // توليد رقم سند الصرف خارج المعاملة (DDL)
    // البادئة REF =Convention القائمة لصرف من دفعة تحت الحساب (سند صرف نقدي للمريض).
    $refNumber = generateInvoiceNumber($pdo, 'receivables', 'REF');
    
    // اختيار طريقة الدفع افتراضياً
    if (!$methodId) {
        $m = $pdo->query("SELECT id FROM payment_methods WHERE is_active = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $methodId = $m['id'] ?? 1;
    }
    
    $batch_id = generateBatchId();
    
    try {
        $pdo->beginTransaction();
        
        // إنشاء سند صرف (REFUND سالب)
        $stmt = $pdo->prepare("
            INSERT INTO receivables (receipt_number, batch_id, patient_id, amount_paid, paid_currency, amount_in_usd, exchange_rate, payment_date, method_id, notes, status, transaction_type, created_by, created_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, CURDATE(), ?, ?, 'COMPLETED', 'REFUND', ?, NOW())
        ");
        $advanceNum = $credit['advance_number'] ?? $credit['receipt_number'];
        $safeNotes = $notes ?: 'لا يوجد سبب';
        $stmt->execute([$refNumber, $batch_id, $patientId, -$amount, $currency, -$amountUsd, $rate, $methodId, "صرف من دفعة تحت الحساب - {$advanceNum} — {$safeNotes}", $_SESSION['user_id']]);
        $refundReceiptId = $pdo->lastInsertId();
        
        // خصم من الرصيد
        $newRemaining = (float)$credit['remaining_usd'] - $amountUsd;
        $newStatus = $newRemaining <= 0.001 ? 'CONSUMED' : 'PARTIAL';
        $stmt = $pdo->prepare("UPDATE patient_credits SET remaining_usd = ?, status = ?, updated_at = NOW(), updated_by = ? WHERE id = ?");
        $stmt->execute([$newRemaining, $newStatus, $_SESSION['user_id'] ?? null, $creditId]);
        
        // تسجيل الاستهلاك (invoice_id NULL = صرف نقدي/مباشر)
        $stmt = $pdo->prepare("INSERT INTO patient_credit_consumptions (patient_credit_id, patient_id, invoice_id, receivable_id, amount_usd, created_by, created_at) VALUES (?, ?, NULL, ?, ?, ?, NOW())");
        $stmt->execute([$creditId, $patientId, $refundReceiptId, -$amountUsd, $_SESSION['user_id'] ?? null]);
        
        $pdo->commit();
        showMessage('success', 'تم صرف ' . number_format($amountUsd, 2) . ' USD للمريض بموجب سند صرف '.$refNumber.'، وتم تحديث الرصيد المتبقي إلى '.number_format($newRemaining, 2).' USD');
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("Error refunding advance credit (creditId=$creditId): " . $e->getMessage());
        showMessage('error', 'خطأ: ' . $e->getMessage());
    }
    header("Location: patients.php?action=view&id=$patientId&tab=financial");
    exit;
}

/**
 * تعديل دفعة تحت الحساب
 */
function handleEditAdvanceCredit($pdo, $patientId, $data) {
    $creditId = (int)($data['credit_id'] ?? 0);
    $paidAmount = (float)($data['paid_amount'] ?? 0);
    $paidCurrency = $data['paid_currency'] ?? 'USD';
    $exchangeRate = (float)($data['exchange_rate'] ?? 1);
    $equivalentUsd = (float)($data['equivalent_usd'] ?? 0);
    $methodId = (int)($data['payment_method_id'] ?? 0);
    $notes = trim($data['notes'] ?? '');

    if ($creditId <= 0 || $patientId <= 0) {
        showMessage('error', 'بيانات غير صالحة');
        header("Location: patients.php?action=view&id=$patientId&tab=financial");
        exit;
    }
    if ($equivalentUsd <= 0) {
        $equivalentUsd = $paidAmount * ($exchangeRate ?: 1);
    }
    if ($paidAmount <= 0 || $equivalentUsd <= 0) {
        showMessage('error', 'يرجى إدخال مبلغ صحيح');
        header("Location: patients.php?action=view&id=$patientId&tab=financial");
        exit;
    }
    if (!$methodId) {
        $m = $pdo->query("SELECT id FROM payment_methods WHERE is_active = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $methodId = $m['id'] ?? 1;
    }
    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare("SELECT * FROM patient_credits WHERE id = ? AND patient_id = ? AND deleted_at IS NULL");
        $stmt->execute([$creditId, $patientId]);
        $credit = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$credit) {
            throw new Exception('سجل الرصيد غير موجود');
        }
        if ($credit['status'] === 'CANCELLED' || $credit['status'] === 'CONSUMED') {
            throw new Exception('لا يمكن تعديل رصيد ملغي أو مستهلك بالكامل');
        }
        // منع تعديل السند المرتبط بعد طباعته (إلا لمدير النظام)
        if ($credit['source_receipt_id']) {
            $rcStmt = $pdo->prepare("SELECT id, printed_at FROM receivables WHERE id = ?");
            $rcStmt->execute([$credit['source_receipt_id']]);
            $rcRow = $rcStmt->fetch(PDO::FETCH_ASSOC);
            if ($rcRow && receiptLockedByPrint($rcRow)) {
                throw new Exception('لا يمكن تعديل السند بعد طباعته — مدير النظام فقط يمكنه التعديل');
            }
        }
        $diff = $equivalentUsd - $credit['credit_usd'];
        if ($diff != 0 && $credit['remaining_usd'] + $diff < -0.001) {
            throw new Exception('المبلغ الجديد أقل من المبلغ المستهلك بالفعل');
        }
        $stmt = $pdo->prepare("UPDATE patient_credits SET credit_usd = ?, original_currency = ?, original_amount = ?, original_rate = ?, remaining_usd = remaining_usd + ?, notes = ?, updated_by = ?, updated_at = NOW() WHERE id = ?");
        $stmt->execute([$equivalentUsd, $paidCurrency, $paidAmount, $exchangeRate, $diff, $notes, $_SESSION['user_id'] ?? null, $creditId]);
        if ($credit['source_receipt_id']) {
            $stmt = $pdo->prepare("UPDATE receivables SET amount_paid = ?, paid_currency = ?, amount_in_usd = ?, exchange_rate = ?, method_id = ?, notes = ? WHERE id = ?");
            $stmt->execute([$paidAmount, $paidCurrency, $equivalentUsd, $exchangeRate, $methodId, $notes ?: "دفعة تحت الحساب للمريض {$patientId}", $credit['source_receipt_id']]);
        }
        $pdo->commit();
        showMessage('success', 'تم تعديل الدفعة تحت الحساب بنجاح');
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("Error editing advance credit (creditId=$creditId): " . $e->getMessage());
        showMessage('error', 'خطأ: ' . $e->getMessage());
    }
    header("Location: patients.php?action=view&id=$patientId&tab=financial");
    exit;
}

/**
 * AJAX: جلب الفواتير غير المسددة للمريض
 */
function handleGetUnpaidInvoicesAjax($pdo, $patientId) {
    header('Content-Type: application/json');
    try {
        $stmt = $pdo->prepare("
            SELECT id, invoice_number, invoice_date, total_amount, paid_amount, remaining_amount
            FROM invoices
            WHERE patient_id = ? AND deleted_at IS NULL
              AND status IN ('ISSUED','PARTIAL','OVERDUE')
              AND remaining_amount > 0.001
            ORDER BY invoice_date DESC
        ");
        $stmt->execute([$patientId]);
        $invoices = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($invoices as &$inv) {
            $inv['total_amount'] = (float)$inv['total_amount'];
            $inv['paid_amount'] = (float)$inv['paid_amount'];
            $inv['remaining_amount'] = (float)$inv['remaining_amount'];
        }
        echo json_encode($invoices);
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => $e->getMessage()]);
    }
    exit;
}

/**
 * توزيع دفعة تحت الحساب على الفواتير
 */
function handleDistributeAdvanceCredit($pdo, $patientId, $data) {
    if (!isAdminOrAccountant()) {
        showMessage('error', 'لا يحق لك توزيع الدفعات؛ صلاحية هذه العملية للمحاسبين والإدمن فقط');
        header("Location: patients.php?action=view&id=$patientId&tab=financial");
        exit;
    }
    $creditId = (int)($data['credit_id'] ?? 0);
    $allocations = $data['allocation'] ?? []; // [invoice_id => amount]

    if ($creditId <= 0 || $patientId <= 0) {
        showMessage('error', 'بيانات غير صالحة');
        header("Location: patients.php?action=view&id=$patientId&tab=financial");
        exit;
    }
    if (empty($allocations)) {
        showMessage('error', 'يرجى تحديد فاتورة واحدة على الأقل للتخصيص');
        header("Location: patients.php?action=view&id=$patientId&tab=financial");
        exit;
    }

    // قراءة الرصيد خارج المعاملة للتحقق المبكر
    $stmt = $pdo->prepare("
        SELECT pc.*, r.method_id AS src_method_id, r.advance_number AS src_advance_number
        FROM patient_credits pc
        LEFT JOIN receivables r ON pc.source_receipt_id = r.id
        WHERE pc.id = ? AND pc.patient_id = ? AND pc.deleted_at IS NULL
    ");
    $stmt->execute([$creditId, $patientId]);
    $credit = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$credit) {
        showMessage('error', 'سجل الرصيد غير موجود');
        header("Location: patients.php?action=view&id=$patientId&tab=financial");
        exit;
    }
    if ($credit['status'] === 'CANCELLED') {
        showMessage('error', 'هذا الرصيد ملغي');
        header("Location: patients.php?action=view&id=$patientId&tab=financial");
        exit;
    }
    if ($credit['status'] === 'CONSUMED') {
        showMessage('error', 'لا يمكن توزيع رصيد مستهلك بالكامل');
        header("Location: patients.php?action=view&id=$patientId&tab=financial");
        exit;
    }
    $available = (float)$credit['remaining_usd'];

    // جمع التخصيصات الصالحة والتحقق من الفواتير خارج المعاملة
    $valid = [];
    $totalAlloc = 0;
    foreach ($allocations as $invoiceId => $amount) {
        $amount = (float)$amount;
        if ($amount <= 0) continue;
        $stmt = $pdo->prepare("SELECT id, invoice_number, remaining_amount FROM invoices WHERE id = ? AND patient_id = ? AND deleted_at IS NULL AND status IN ('ISSUED','PARTIAL','OVERDUE')");
        $stmt->execute([(int)$invoiceId, $patientId]);
        $inv = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$inv) {
            showMessage('error', "فاتورة رقم $invoiceId غير موجودة أو لا تخص هذا المريض");
            header("Location: patients.php?action=view&id=$patientId&tab=financial");
            exit;
        }
        $invRem = (float)$inv['remaining_amount'];
        if ($amount > $invRem + 0.001) {
            showMessage('error', "المبلغ المخصص للفاتورة {$inv['invoice_number']} ({$amount}) يتجاوز المتبقي ({$invRem})");
            header("Location: patients.php?action=view&id=$patientId&tab=financial");
            exit;
        }
        $valid[(int)$invoiceId] = ['amount' => $amount, 'invoice_number' => $inv['invoice_number']];
        $totalAlloc += $amount;
    }
    if (empty($valid)) {
        showMessage('error', 'يرجى تحديد مبالغ صحيحة للتخصيص');
        header("Location: patients.php?action=view&id=$patientId&tab=financial");
        exit;
    }
    if ($totalAlloc > $available + 0.001) {
        showMessage('error', "إجمالي التخصيص ($totalAlloc) يتجاوز الرصيد المتاح ($available)");
        header("Location: patients.php?action=view&id=$patientId&tab=financial");
        exit;
    }

    // توليد أرقام سندات التوزيع (ExADV) خارج المعاملة لأن generateInvoiceNumber ينفذ DDL
    $exadvNumbers = [];
    foreach (array_keys($valid) as $invoiceId) {
        $exadvNumbers[$invoiceId] = generateInvoiceNumber($pdo, 'receipts', 'ExADV');
    }

    try {
        $pdo->beginTransaction();
        // إعادة تحميل الرصيد داخل المعاملة للتحقق من عدم تغيّره
        $stmt = $pdo->prepare("SELECT pc.*, r.method_id AS src_method_id, r.advance_number AS src_advance_number FROM patient_credits pc LEFT JOIN receivables r ON pc.source_receipt_id = r.id WHERE pc.id = ? AND pc.patient_id = ? AND pc.deleted_at IS NULL");
        $stmt->execute([$creditId, $patientId]);
        $credit = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$credit) throw new Exception('سجل الرصيد غير موجود');
        if ($credit['status'] === 'CANCELLED') throw new Exception('هذا الرصيد ملغي');
        if ($credit['status'] === 'CONSUMED') throw new Exception('لا يمكن توزيع رصيد مستهلك بالكامل');
        $available = (float)$credit['remaining_usd'];
        $totalAlloc = 0;

        $methodId = (int)($credit['src_method_id'] ?? 0);
        if (!$methodId) {
            $m = $pdo->query("SELECT id FROM payment_methods WHERE is_active = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            $methodId = $m['id'] ?? 1;
        }

        $batch_id = generateBatchId();

        // Apply allocations
        foreach ($valid as $invoiceId => $alloc) {
            $amount = (float)$alloc['amount'];

            // 1) التحقق من بقاء الفاتورة صالحة داخل المعاملة
            $stmt = $pdo->prepare("SELECT id, invoice_number, remaining_amount FROM invoices WHERE id = ? AND patient_id = ? AND deleted_at IS NULL AND status IN ('ISSUED','PARTIAL','OVERDUE')");
            $stmt->execute([$invoiceId, $patientId]);
            $inv = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$inv) throw new Exception("فاتورة رقم $invoiceId غير موجودة أو لا تخص هذا المريض");
            $invRem = (float)$inv['remaining_amount'];
            if ($amount > $invRem + 0.001) throw new Exception("المبلغ المخصص للفاتورة {$inv['invoice_number']} ({$amount}) يتجاوز المتبقي ({$invRem})");
            $totalAlloc += $amount;

            // 2) إنشاء سند توزيع (ExADV)
            $receiptNumber = $exadvNumbers[$invoiceId];
            $row_doctor_id = function_exists('getInvoiceDoctorId') ? getInvoiceDoctorId($pdo, $invoiceId) : null;
            $stmt = $pdo->prepare("
                INSERT INTO receivables (receipt_number, batch_id, advance_number, invoice_id, patient_id, doctor_id, amount_paid, paid_currency, amount_in_usd, exchange_rate, payment_date, method_id, notes, status, transaction_type, created_by, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURDATE(), ?, ?, 'COMPLETED', 'ExADV', ?, NOW())
            ");
            $stmt->execute([
                $receiptNumber,
                $batch_id,
                $credit['src_advance_number'] ?? null,
                $invoiceId, $patientId, $row_doctor_id,
                $amount, $credit['original_currency'] ?? 'USD', $amount, $credit['original_rate'] ?? 1,
                $methodId,
                "توزيع دفعة تحت الحساب (#{$creditId}) على الفاتورة {$inv['invoice_number']}",
                $_SESSION['user_id'] ?? null
            ]);
            $receiptId = $pdo->lastInsertId();

            // 3) سجل الاستهلاك
            $stmt = $pdo->prepare("INSERT INTO patient_credit_consumptions (patient_credit_id, patient_id, invoice_id, receivable_id, amount_usd, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())");
            $stmt->execute([$creditId, $patientId, $invoiceId, $receiptId, $amount, $_SESSION['user_id'] ?? null]);

            // 4) تحديث الفاتورة paid/remaining/status
            $stmt = $pdo->prepare("SELECT paid_amount, total_amount FROM invoices WHERE id = ?");
            $stmt->execute([$invoiceId]);
            $invRow = $stmt->fetch(PDO::FETCH_ASSOC);
            $newPaid = (float)$invRow['paid_amount'] + $amount;
            $newRemaining = max(0, (float)$invRow['total_amount'] - $newPaid);
            $newStatus = $newRemaining <= 0.001 ? 'PAID' : (($newPaid > 0) ? 'PARTIAL' : 'ISSUED');
            $stmt = $pdo->prepare("UPDATE invoices SET paid_amount = ?, remaining_amount = ?, status = ?, is_paid = ?, updated_at = NOW() WHERE id = ?");
            $stmt->execute([$newPaid, $newRemaining, $newStatus, $newRemaining <= 0.001 ? 1 : 0, $invoiceId]);

            // 5) مزامنة المدفوعات
            if (function_exists('syncReceivableToPayments')) {
                syncReceivableToPayments($pdo, $receiptId);
            }
        }

        // 6) تحديث رصيد وحالة الدفعة
        $newCreditRemaining = $available - $totalAlloc;
        $newCreditStatus = $newCreditRemaining <= 0.001 ? 'CONSUMED' : 'PARTIAL';
        $stmt = $pdo->prepare("UPDATE patient_credits SET remaining_usd = ?, status = ?, updated_at = NOW(), updated_by = ? WHERE id = ?");
        $stmt->execute([$newCreditRemaining, $newCreditStatus, $_SESSION['user_id'] ?? null, $creditId]);

        $pdo->commit();
        showMessage('success', 'تم توزيع الدفعة تحت الحساب على ' . count($valid) . ' فاتورة بنجاح');
    } catch (Exception $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log("Error distributing advance credit (creditId=$creditId): " . $e->getMessage());
        showMessage('error', 'خطأ: ' . $e->getMessage());
    }
    header("Location: patients.php?action=view&id=$patientId&tab=financial");
    exit;
}

// ============================================
// معالجة الطلبات
// ============================================

$action = $_GET['action'] ?? 'list';
$patientId = isset($_GET['id']) ? intval($_GET['id']) : 0;

// حماية الوصول: غير المخوّلين يرون فقط المرضى المرتبطين بزياراتهم
$privilegedPatientViewRoles = ['super_admin', 'admin', 'accountant', 'receptionist'];
$isPrivilegedPatientViewer = in_array(strtolower($_SESSION['role_key'] ?? ''), $privilegedPatientViewRoles, true) || (int)($_SESSION['user_id'] ?? 0) === 1;
if (!$isPrivilegedPatientViewer && $patientId > 0 && in_array($action, ['view', 'edit'], true)) {
    $empId = (int)($_SESSION['employee_id'] ?? 0);
    if (!$empId) {
        showMessage('error', 'ليس لديك صلاحية للوصول إلى هذا المريض');
        header('Location: patients.php');
        exit;
    }
    try {
        $relStmt = $pdo->prepare("SELECT 1 FROM patient_visits WHERE patient_id = ? AND doctor_id = ? LIMIT 1");
        $relStmt->execute([$patientId, $empId]);
        if (!$relStmt->fetch()) {
            showMessage('error', 'ليس لديك صلاحية للوصول إلى هذا المريض');
            header('Location: patients.php');
            exit;
        }
    } catch (Exception $e) {
        showMessage('error', 'ليس لديك صلاحية للوصول إلى هذا المريض');
        header('Location: patients.php');
        exit;
    }
}

// AJAX handlers (GET)
if ($action === 'get_unpaid_invoices_ajax') {
    handleGetUnpaidInvoicesAjax($pdo, $patientId);
}

// معالجة طلبات POST للعمليات الحساسة
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    switch ($action) {
        case 'activate':
        case 'deactivate':
        case 'block':
            handleUpdateStatus($pdo, $patientId, strtoupper($action));
            break;
        case 'delete':
            handleDeletePatient($pdo, $patientId);
            break;
        case 'add_advance_credit':
            handleAddAdvanceCredit($pdo, $patientId, $_POST);
            break;
        case 'edit_advance_credit':
            handleEditAdvanceCredit($pdo, $patientId, $_POST);
            break;
        case 'distribute_advance_credit':
            handleDistributeAdvanceCredit($pdo, $patientId, $_POST);
            break;
        case 'cancel_advance_credit':
            handleCancelAdvanceCredit($pdo, $patientId, $_POST);
            break;
        case 'refund_advance_credit':
            if (!isAdminOrAccountant()) {
                showMessage('danger', 'ليس لديك صلاحية لإجراء استرداد');
                header("Location: patients.php?action=view&id=$patientId&tab=financial");
                exit;
            }
            handleRefundAdvanceCredit($pdo, $patientId, $_POST);
            break;
        case 'delete_file':
            $fileId = intval($_POST['file_id'] ?? 0);
            if ($fileId && $patientId) {
                handleDeleteFile($pdo, $fileId, $patientId);
            } else {
                showMessage('error', 'بيانات غير صالحة لحذف الملف');
                header('Location: patients.php');
                exit;
            }
            break;
        case 'rename_file':
            $fileId = intval($_POST['file_id'] ?? 0);
            $newName = trim($_POST['new_name'] ?? '');
            if ($fileId && $patientId && $newName) {
                handleRenameFile($pdo, $fileId, $patientId, $newName);
            } else {
                showMessage('error', 'بيانات غير صالحة لتعديل اسم الملف');
                header("Location: patients.php?action=view&id=$patientId&tab=files");
                exit;
            }
            break;
        case 'update_tooth_status_ajax':
            header('Content-Type: application/json');
            $data = $_POST;
            $pid = intval($data['patient_id'] ?? 0);
            $toothCode = $data['tooth_code'] ?? '';
            $newStatus = $data['tooth_status'] ?? 'EXISTS';
            $notes = $data['notes'] ?? '';
            $patientToothId = intval($data['patient_tooth_id'] ?? 0);
            
            if (!$pid || !$toothCode) {
                echo json_encode(['success' => false, 'message' => 'بيانات غير مكتملة']);
                exit;
            }
            
            try {
                // Get tooth_id from teeth table
                $stmt = $pdo->prepare("SELECT id, name_ar FROM teeth WHERE fdi_code = ?");
                $stmt->execute([$toothCode]);
                $tooth = $stmt->fetch();
                if (!$tooth) {
                    echo json_encode(['success' => false, 'message' => 'السن غير موجود']);
                    exit;
                }
                
                if ($patientToothId > 0) {
                    // Update existing record
                    $stmt = $pdo->prepare("UPDATE patient_teeth SET tooth_status = ?, notes = ?, updated_at = NOW() WHERE id = ? AND patient_id = ?");
                    $stmt->execute([$newStatus, $notes, $patientToothId, $pid]);
                } else {
                    // Insert new record
                    $stmt = $pdo->prepare("INSERT INTO patient_teeth (patient_id, tooth_id, tooth_status, notes, created_at) VALUES (?, ?, ?, ?, NOW())");
                    $stmt->execute([$pid, $tooth['id'], $newStatus, $notes]);
                    $patientToothId = $pdo->lastInsertId();
                }
                
                echo json_encode([
                    'success' => true,
                    'patient_tooth_id' => $patientToothId,
                    'tooth_name' => $tooth['name_ar']
                ]);
            } catch (PDOException $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
            exit;
            break;
        case 'tp_plan_edit':
            header('Content-Type: application/json');
            $planId = intval($_POST['plan_id'] ?? 0);
            if (!$planId) { echo json_encode(['success' => false, 'message' => 'معرف الخطة غير صحيح']); exit; }
            try {
                $planName = trim($_POST['plan_name'] ?? '');
                $deptId = intval($_POST['department_id'] ?? 0) ?: null;
                $doctorId = intval($_POST['doctor_id'] ?? 0) ?: null;
                $startDate = $_POST['start_date'] ?? null;
                $status = $_POST['status'] ?? 'ACTIVE';
                $pdo->prepare("UPDATE treatment_plans SET plan_name_ar=?, department_id=?, doctor_id=?, start_date=?, status=?, updated_at=NOW() WHERE id=?")
                    ->execute([$planName, $deptId, $doctorId, $startDate, $status, $planId]);
                echo json_encode(['success' => true]);
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
            exit;
            break;

        case 'tp_plan_create':
            header('Content-Type: application/json');
            $pid = intval($_POST['patient_id'] ?? 0);
            if (!$pid) { echo json_encode(['success' => false, 'message' => 'معرف المريض غير صحيح']); exit; }
            try {
                $planName = trim($_POST['plan_name'] ?? 'خطة علاج');
                $deptId = intval($_POST['department_id'] ?? 1);
                $doctorId = intval($_POST['doctor_id'] ?? 0) ?: null;
                $startDate = $_POST['start_date'] ?? date('Y-m-d');
                $pdo->prepare("INSERT INTO treatment_plans (plan_number, patient_id, department_id, doctor_id, plan_name_ar, plan_name_en, status, created_date, start_date, created_by, created_at) VALUES (CONCAT('PLAN-',DATE_FORMAT(NOW(),'%Y%m%d%H%i%s'),'-',?), ?, ?, ?, ?, 'Treatment Plan', 'ACTIVE', CURDATE(), ?, ?, NOW())")
                    ->execute([$pid, $pid, $deptId, $doctorId, $planName, $startDate, $_SESSION['user_id'] ?? 1]);
                echo json_encode(['success' => true, 'plan_id' => $pdo->lastInsertId()]);
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
            exit;
            break;

        case 'tp_item_add':
            header('Content-Type: application/json');
            $pid = intval($_POST['patient_id'] ?? 0);
            $toothCode = $_POST['tooth_code'] ?? '';
            $svcId = intval($_POST['service_id'] ?? 0);
            $notes = $_POST['notes'] ?? '';
            $priority = $_POST['priority'] ?? 'MEDIUM';
            $cost = floatval($_POST['estimated_cost'] ?? 0);
            $restDays = intval($_POST['rest_days'] ?? 0);
            $doctorId = intval($_POST['assigned_doctor_id'] ?? 0);
            $followupDays = intval($_POST['followup_days'] ?? 7);
            $planIdParam = intval($_POST['plan_id'] ?? 0);
            if (!$pid || !$svcId) {
                echo json_encode(['success' => false, 'message' => 'بيانات غير مكتملة']);
                exit;
            }
            try {
                $toothId = null;
                if ($toothCode !== '') {
                    $tStmt = $pdo->prepare("SELECT id FROM teeth WHERE fdi_code = ?");
                    $tStmt->execute([$toothCode]);
                    $toothId = $tStmt->fetchColumn() ?: null;
                }
                // Find or create active plan
                if (!$planIdParam) {
                    if (isAdminOrAccountant()) {
                        $plan = $pdo->prepare("SELECT id FROM treatment_plans WHERE patient_id = ? AND status = 'ACTIVE' ORDER BY id DESC LIMIT 1");
                        $plan->execute([$pid]);
                    } else {
                        $curEid = isset($_SESSION['employee_id']) ? (int)$_SESSION['employee_id'] : 0;
                        $curUid = (int)($_SESSION['user_id'] ?? 0);
                        $sql = "SELECT id FROM treatment_plans WHERE patient_id = ? AND status = 'ACTIVE'";
                        $params = [$pid];
                        $cond = [];
                        if ($curEid > 0) { $cond[] = "doctor_id = ?"; $params[] = $curEid; }
                        if ($curUid > 0) { $cond[] = "created_by = ?"; $params[] = $curUid; }
                        if ($curEid > 0) {
                            try {
                                $uds = $pdo->prepare("SELECT department_id FROM employee_departments WHERE employee_id = ? AND is_active = 1");
                                $uds->execute([$curEid]);
                                $udd = array_column($uds->fetchAll(PDO::FETCH_ASSOC), 'department_id');
                                if (!empty($udd)) {
                                    $ph = implode(',', array_fill(0, count($udd), '?'));
                                    $cond[] = "department_id IN ($ph)";
                                    foreach ($udd as $d) { $params[] = (int)$d; }
                                }
                            } catch (Exception $e) {}
                        }
                        if (!empty($cond)) { $sql .= " AND (" . implode(' OR ', $cond) . ")"; }
                        else { $sql .= " AND 1=0"; }
                        $sql .= " ORDER BY id DESC LIMIT 1";
                        $plan = $pdo->prepare($sql);
                        $plan->execute($params);
                    }
                    $planIdParam = (int)$plan->fetchColumn();
                    if (!$planIdParam) {
                        $pdo->prepare("INSERT INTO treatment_plans (plan_number, patient_id, plan_name_ar, plan_name_en, status, created_date, created_by, created_at) VALUES (CONCAT('PLAN-',DATE_FORMAT(NOW(),'%Y%m%d%H%i%s'),'-',?), ?, 'خطة علاج', 'Treatment Plan', 'ACTIVE', CURDATE(), ?, NOW())")
                            ->execute([$pid, $pid, $_SESSION['user_id'] ?? 1]);
                        $planIdParam = (int)$pdo->lastInsertId();
                    }
                }
                // sequence order
                $seqStmt = $pdo->prepare("SELECT COALESCE(MAX(sequence_order),0)+1 FROM treatment_plan_items WHERE plan_id=?");
                $seqStmt->execute([$planIdParam]);
                $seq = (int)$seqStmt->fetchColumn();
                $pdo->prepare("INSERT INTO treatment_plan_items (plan_id, service_id, tooth_id, priority, estimated_cost, is_required, notes, status, sequence_order, assigned_doctor_id, rest_days, followup_days, created_at) VALUES (?, ?, ?, ?, ?, 1, ?, 'PENDING', ?, ?, ?, ?, NOW())")
                    ->execute([$planIdParam, $svcId, $toothId, $priority, $cost, $notes, $seq, $doctorId ?: null, $restDays, $followupDays]);
                // جدولة تلقائية (إذا كانت أول خطوة)
                if (function_exists('scheduleNextTreatmentPlanStep')) {
                    scheduleNextTreatmentPlanStep($pdo, $planIdParam, null);
                }
                // جدولة تلقائية (إذا كانت أول خطوة)
                if (function_exists('scheduleNextTreatmentPlanStep')) {
                    scheduleNextTreatmentPlanStep($pdo, $planId, null);
                }
                echo json_encode(['success' => true, 'id' => $pdo->lastInsertId()]);
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
            exit;
            break;
        case 'tp_item_edit':
            header('Content-Type: application/json');
            $itemId = intval($_POST['item_id'] ?? 0);
            $svcId = intval($_POST['service_id'] ?? 0);
            $notes = $_POST['notes'] ?? '';
            $priority = $_POST['priority'] ?? 'MEDIUM';
            $cost = floatval($_POST['estimated_cost'] ?? 0);
            $restDays = intval($_POST['rest_days'] ?? 0);
            $doctorId = intval($_POST['assigned_doctor_id'] ?? 0);
            $followupDays = intval($_POST['followup_days'] ?? 7);
            $toothCode = $_POST['tooth_code'] ?? '';
            $toothId = null;
            if ($toothCode !== '') {
                $tStmt = $pdo->prepare("SELECT id FROM teeth WHERE fdi_code = ?");
                $tStmt->execute([$toothCode]);
                $toothId = $tStmt->fetchColumn() ?: null;
            }
            if (!$itemId) { echo json_encode(['success' => false, 'message' => 'معرف البند غير صحيح']); exit; }
            try {
                $pdo->prepare("UPDATE treatment_plan_items SET service_id=?, priority=?, estimated_cost=?, notes=?, assigned_doctor_id=?, rest_days=?, followup_days=?, tooth_id=? WHERE id=?")
                    ->execute([$svcId, $priority, $cost, $notes, $doctorId ?: null, $restDays, $followupDays, $toothId, $itemId]);
                echo json_encode(['success' => true]);
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
            exit;
            break;
        case 'tp_item_complete':
            header('Content-Type: application/json');
            $itemId = intval($_POST['item_id'] ?? 0);
            if (!$itemId) { echo json_encode(['success' => false, 'message' => 'معرف البند غير صحيح']); exit; }
            try {
                // جلب plan_id
                $pStmt = $pdo->prepare("SELECT plan_id FROM treatment_plan_items WHERE id=?");
                $pStmt->execute([$itemId]);
                $planId = (int)$pStmt->fetchColumn();
                // mark done
                $pdo->prepare("UPDATE treatment_plan_items SET status='COMPLETED', completed_date=CURDATE() WHERE id=? AND status IN ('PENDING','IN_PROGRESS','SCHEDULED')")->execute([$itemId]);
                if (function_exists('scheduleNextTreatmentPlanStep') && $planId > 0) {
                    scheduleNextTreatmentPlanStep($pdo, $planId, $itemId);
                }
                echo json_encode(['success' => true]);
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
            exit;
            break;

        case 'tp_item_reorder':
            header('Content-Type: application/json');
            $itemId = intval($_POST['item_id'] ?? 0);
            $dir = $_POST['direction'] ?? '';
            if (!$itemId || !in_array($dir, ['up','down'], true)) { echo json_encode(['success'=>false,'message'=>'بيانات غير صحيحة']); exit; }
            try {
                $it = $pdo->prepare("SELECT id, plan_id, sequence_order FROM treatment_plan_items WHERE id=?");
                $it->execute([$itemId]);
                $item = $it->fetch(PDO::FETCH_ASSOC);
                if (!$item) { echo json_encode(['success'=>false,'message'=>'البند غير موجود']); exit; }
                $planId = (int)$item['plan_id'];
                $seq = (int)$item['sequence_order'];
                if ($dir === 'up') {
                    $adj = $pdo->prepare("SELECT id, sequence_order FROM treatment_plan_items WHERE plan_id=? AND sequence_order < ? ORDER BY sequence_order DESC, id DESC LIMIT 1");
                } else {
                    $adj = $pdo->prepare("SELECT id, sequence_order FROM treatment_plan_items WHERE plan_id=? AND sequence_order > ? ORDER BY sequence_order ASC, id ASC LIMIT 1");
                }
                $adj->execute([$planId, $seq]);
                $other = $adj->fetch(PDO::FETCH_ASSOC);
                if (!$other) { echo json_encode(['success'=>true,'message'=>'لا يوجد']); exit; }
                // swap
                $pdo->prepare("UPDATE treatment_plan_items SET sequence_order=? WHERE id=?")->execute([(int)$other['sequence_order'], $itemId]);
                $pdo->prepare("UPDATE treatment_plan_items SET sequence_order=? WHERE id=?")->execute([$seq, (int)$other['id']]);
                echo json_encode(['success'=>true]);
            } catch (Exception $e) {
                echo json_encode(['success'=>false,'message'=>$e->getMessage()]);
            }
            exit;
            break;

        case 'tp_item_delete':
            header('Content-Type: application/json');
            $itemId = intval($_POST['item_id'] ?? 0);
            if (!$itemId) { echo json_encode(['success' => false, 'message' => 'معرف البند غير صحيح']); exit; }
            try {
                // إلغاء المواعيد المرتبطة
                $pdo->prepare("UPDATE appointments SET status='CANCELLED', cancellation_reason='حذف بند خطة علاج' WHERE treatment_plan_item_id=? AND status IN ('SCHEDULED','CONFIRMED')")->execute([$itemId]);
                $pdo->prepare("DELETE FROM treatment_plan_items WHERE id = ?")->execute([$itemId]);
                echo json_encode(['success' => true]);
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
            exit;
            break;

        case 'tp_plan_delete':
            header('Content-Type: application/json');
            $planId = intval($_POST['plan_id'] ?? 0);
            if (!$planId) { echo json_encode(['success' => false, 'message' => 'معرف الخطة غير صحيح']); exit; }
            try {
                // عدد الإجراءات المنفذة
                $completedStmt = $pdo->prepare("SELECT COUNT(*) FROM treatment_plan_items WHERE plan_id=? AND status='COMPLETED'");
                $completedStmt->execute([$planId]);
                $completedCount = (int)$completedStmt->fetchColumn();

                if ($completedCount === 0) {
                    // لا توجد منفذة → حذف كامل
                    $pdo->prepare("UPDATE appointments SET status='CANCELLED', cancellation_reason='حذف خطة علاج' WHERE treatment_plan_item_id IN (SELECT id FROM treatment_plan_items WHERE plan_id=?) AND status IN ('SCHEDULED','CONFIRMED')")->execute([$planId]);
                    $pdo->prepare("DELETE FROM treatment_plan_items WHERE plan_id=?")->execute([$planId]);
                    $pdo->prepare("UPDATE treatment_plans SET deleted_at=NOW(), deleted_by=?, status='CANCELLED' WHERE id=?")->execute([$_SESSION['user_id'] ?? null, $planId]);
                    echo json_encode(['success' => true, 'message' => 'تم حذف الخطة بالكامل']);
                } else {
                    // يوجد منفذة → حذف غير المنفذة فقط، والاحتفاظ بالمنفذة
                    $pdo->prepare("UPDATE appointments SET status='CANCELLED', cancellation_reason='حذف إجراء غير منفذ' WHERE treatment_plan_item_id IN (SELECT id FROM treatment_plan_items WHERE plan_id=? AND status<>'COMPLETED') AND status IN ('SCHEDULED','CONFIRMED')")->execute([$planId]);
                    $pdo->prepare("DELETE FROM treatment_plan_items WHERE plan_id=? AND status<>'COMPLETED'")->execute([$planId]);
                    echo json_encode(['success' => true, 'message' => 'تم حذف الإجراءات غير المنفذة (تم الاحتفاظ بالمنفذة)']);
                }
            } catch (Exception $e) {
                echo json_encode(['success' => false, 'message' => $e->getMessage()]);
            }
            exit;
            break;

        case 'merge':
            header('Content-Type: application/json');
            if (!hasPermission('patients', 'allow_edit')) {
                echo json_encode(['success' => false, 'message' => 'ليس لديك صلاحية لدمج المرضى']);
                exit;
            }
            if (!isset($_POST['csrf_token']) || !verifyCSRFToken($_POST['csrf_token'])) {
                echo json_encode(['success' => false, 'message' => 'رمز الحماية غير صالح']);
                exit;
            }
            $sourceId = intval($_POST['source_id'] ?? 0);
            $targetId = intval($_POST['target_id'] ?? 0);
            $result = mergePatientRecords($pdo, $sourceId, $targetId);
            if (!empty($result['success'])) {
                showMessage('success', 'تم دمج المريض في السجل الهدف بنجاح');
            }
            echo json_encode($result);
            exit;
            break;

    }
}

// معالجة طلبات GET للعمليات الآمنة فقط
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    switch ($action) {
        case 'export':
            $format = $_GET['format'] ?? 'csv';
            $search = $_GET['search'] ?? '';
            $status = $_GET['status'] ?? '';
            handleExportPatients($pdo, $format, $search, $status);
            break;
        case 'patient_statement':
            handlePatientStatement($pdo, $patientId);
            break;

    }
}

// معالجة طلبات POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = cleanInput($_POST);
    
    switch ($action) {
        case 'add':
            handleAddPatient($pdo, $data);
            break;
        case 'edit':
            handleEditPatient($pdo, $data, $patientId);
            break;
        case 'add_vitals':
            if (!hasPermission('patients', 'allow_edit')) {
                showMessage('error', 'لا تملك صلاحية لتسجيل العلامات الحيوية');
                header("Location: patients.php?action=view&id=$patientId&tab=vitals");
                exit;
            }
            $v = cleanInput($_POST);
            $syst = $v['systolic'] !== '' ? (int)$v['systolic'] : null;
            $diast = $v['diastolic'] !== '' ? (int)$v['diastolic'] : null;
            $pulse = $v['pulse'] !== '' ? (int)$v['pulse'] : null;
            $temp = $v['temperature'] !== '' ? (float)$v['temperature'] : null;
            $weight = $v['weight'] !== '' ? (float)$v['weight'] : null;
            $height = $v['height'] !== '' ? (float)$v['height'] : null;
            $rr = $v['respiratory_rate'] !== '' ? (int)$v['respiratory_rate'] : null;
            $spo2 = $v['oxygen_saturation'] !== '' ? (int)$v['oxygen_saturation'] : null;
            $recordedAt = !empty($v['recorded_at']) ? $v['recorded_at'] : date('Y-m-d H:i:s');
            try {
                $stmt = $pdo->prepare("INSERT INTO patient_vitals (patient_id, recorded_at, systolic, diastolic, pulse, temperature, weight, height, respiratory_rate, oxygen_saturation, notes, recorded_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())");
                $stmt->execute([$patientId, $recordedAt, $syst, $diast, $pulse, $temp, $weight, $height, $rr, $spo2, $v['notes'] ?? null, $_SESSION['user_id']]);
                showMessage('success', 'تم حفظ العلامات الحيوية بنجاح');
            } catch (Exception $e) {
                error_log("Error saving vitals: " . $e->getMessage());
                showMessage('error', 'تعذّر حفظ العلامات الحيوية');
            }
            header("Location: patients.php?action=view&id=$patientId&tab=vitals");
            exit;
            break;
        case 'save_health_profile':
            if (!hasPermission('patients', 'allow_edit')) {
                showMessage('error', 'لا تملك صلاحية لتعديل الملف الغذائي');
                header("Location: patients.php?action=view&id=$patientId&tab=vitals");
                exit;
            }
            $targetWeight = $data['target_weight'] !== '' ? (float)$data['target_weight'] : null;
            $activityLevel = !empty($data['activity_level']) ? $data['activity_level'] : null;
            $dietaryGoal = $data['dietary_goal'] ?? null;
            $profileNotes = $data['notes'] ?? null;
            $allowedDiseases = ['diabetes', 'renal', 'heart', 'hypertension', 'gallbladder'];
            $diseases = [];
            if (!empty($data['diseases']) && is_array($data['diseases'])) {
                foreach ($data['diseases'] as $d) {
                    if (in_array($d, $allowedDiseases, true)) {
                        $diseases[] = $d;
                    }
                }
            }
            $diseasesStr = $diseases ? implode(',', $diseases) : null;
            try {
                $existing = getPatientHealthProfile($pdo, $patientId);
                if ($existing) {
                    $stmt = $pdo->prepare("UPDATE patient_health_profiles SET target_weight = ?, activity_level = ?, diseases = ?, dietary_goal = ?, notes = ?, updated_by = ? WHERE patient_id = ?");
                    $stmt->execute([$targetWeight, $activityLevel, $diseasesStr, $dietaryGoal, $profileNotes, $_SESSION['user_id'], $patientId]);
                } else {
                    $stmt = $pdo->prepare("INSERT INTO patient_health_profiles (patient_id, target_weight, activity_level, diseases, dietary_goal, notes, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([$patientId, $targetWeight, $activityLevel, $diseasesStr, $dietaryGoal, $profileNotes, $_SESSION['user_id']]);
                }
                showMessage('success', 'تم حفظ الملف الغذائي بنجاح');
            } catch (Exception $e) {
                error_log("Error saving health profile: " . $e->getMessage());
                showMessage('error', 'تعذّر حفظ الملف الغذائي');
            }
            header("Location: patients.php?action=view&id=$patientId&tab=vitals");
            exit;
            break;
        case 'add_body_measurement':
            if (!hasPermission('patients', 'allow_edit')) {
                showMessage('error', 'لا تملك صلاحية لتسجيل القياسات');
                header("Location: patients.php?action=view&id=$patientId&tab=vitals");
                exit;
            }
            $numFields = ['weight', 'height', 'waist', 'abdomen', 'hips', 'chest', 'arm', 'thigh', 'body_fat_pct', 'smm', 'water_intra', 'water_extra'];
            $vals = [];
            foreach ($numFields as $f) {
                $vals[$f] = ($data[$f] ?? '') !== '' ? (float)$data[$f] : null;
            }
            $measuredAt = !empty($data['measured_at']) ? $data['measured_at'] : date('Y-m-d H:i:s');
            try {
                $stmt = $pdo->prepare("INSERT INTO patient_body_measurements (patient_id, measured_at, weight, height, waist, abdomen, hips, chest, arm, thigh, body_fat_pct, smm, water_intra, water_extra, notes, recorded_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute(array_merge([$patientId, $measuredAt], array_values($vals), [$data['notes'] ?? null, $_SESSION['user_id']]));
                showMessage('success', 'تم حفظ القياسات الفيزيائية بنجاح');
            } catch (Exception $e) {
                error_log("Error saving body measurement: " . $e->getMessage());
                showMessage('error', 'تعذّر حفظ القياسات');
            }
            header("Location: patients.php?action=view&id=$patientId&tab=vitals");
            exit;
            break;
        case 'add_bio_result':
            if (!hasPermission('patients', 'allow_edit')) {
                showMessage('error', 'لا تملك صلاحية لتسجيل التحاليل');
                header("Location: patients.php?action=view&id=$patientId&tab=vitals");
                exit;
            }
            $bioFields = ['fasting_glucose', 'postprandial_glucose', 'cholesterol_total', 'ldl', 'hdl', 'triglycerides', 'tsh', 't3', 't4', 'vit_d', 'vit_b12', 'ferritin', 'cortisol', 'homa_ir'];
            $bvals = [];
            foreach ($bioFields as $f) {
                $bvals[$f] = ($data[$f] ?? '') !== '' ? (float)$data[$f] : null;
            }
            $testedAt = !empty($data['tested_at']) ? $data['tested_at'] : date('Y-m-d H:i:s');
            try {
                $stmt = $pdo->prepare("INSERT INTO patient_bio_results (patient_id, tested_at, fasting_glucose, postprandial_glucose, cholesterol_total, ldl, hdl, triglycerides, tsh, t3, t4, vit_d, vit_b12, ferritin, cortisol, homa_ir, notes, recorded_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute(array_merge([$patientId, $testedAt], array_values($bvals), [$data['notes'] ?? null, $_SESSION['user_id']]));
                showMessage('success', 'تم حفظ نتائج التحاليل بنجاح');
            } catch (Exception $e) {
                error_log("Error saving bio result: " . $e->getMessage());
                showMessage('error', 'تعذّر حفظ نتائج التحاليل');
            }
            header("Location: patients.php?action=view&id=$patientId&tab=vitals");
            exit;
            break;
        case 'add_nutrition_log':
            if (!hasPermission('patients', 'allow_edit')) {
                showMessage('error', 'لا تملك صلاحية لتسجيل التغذية');
                header("Location: patients.php?action=view&id=$patientId&tab=vitals");
                exit;
            }
            $nutrFields = ['protein_g', 'carbs_g', 'fat_g', 'fiber_g', 'water_l', 'fasting_hours', 'sleep_hours'];
            $nvals = [];
            foreach ($nutrFields as $f) {
                $nvals[$f] = ($data[$f] ?? '') !== '' ? (float)$data[$f] : null;
            }
            $calories = ($data['calories'] ?? '') !== '' ? (int)$data['calories'] : null;
            $mealsCount = ($data['meals_count'] ?? '') !== '' ? (int)$data['meals_count'] : null;
            $sleepQuality = !empty($data['sleep_quality']) ? $data['sleep_quality'] : null;
            $logDate = !empty($data['log_date']) ? $data['log_date'] : date('Y-m-d');
            try {
                $stmt = $pdo->prepare("INSERT INTO patient_nutrition_logs (patient_id, log_date, calories, protein_g, carbs_g, fat_g, fiber_g, water_l, meals_count, fasting_hours, sleep_hours, sleep_quality, notes, recorded_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([
                    $patientId, $logDate, $calories,
                    $nvals['protein_g'], $nvals['carbs_g'], $nvals['fat_g'], $nvals['fiber_g'], $nvals['water_l'],
                    $mealsCount,
                    $nvals['fasting_hours'], $nvals['sleep_hours'],
                    $sleepQuality, $data['notes'] ?? null, $_SESSION['user_id']
                ]);
                showMessage('success', 'تم حفظ سجل التغذية بنجاح');
            } catch (Exception $e) {
                error_log("Error saving nutrition log: " . $e->getMessage());
                showMessage('error', 'تعذّر حفظ سجل التغذية');
            }
            header("Location: patients.php?action=view&id=$patientId&tab=vitals");
            exit;
            break;
        case 'add_activity_log':
            if (!hasPermission('patients', 'allow_edit')) {
                showMessage('error', 'لا تملك صلاحية لتسجيل النشاط');
                header("Location: patients.php?action=view&id=$patientId&tab=vitals");
                exit;
            }
            $actFields = ['grip_strength_kg'];
            $avals = [];
            foreach ($actFields as $f) {
                $avals[$f] = ($data[$f] ?? '') !== '' ? (float)$data[$f] : null;
            }
            $steps = ($data['steps'] ?? '') !== '' ? (int)$data['steps'] : null;
            $exerciseDuration = ($data['exercise_duration_min'] ?? '') !== '' ? (int)$data['exercise_duration_min'] : null;
            $sessions = ($data['sessions_per_week'] ?? '') !== '' ? (int)$data['sessions_per_week'] : null;
            $restingHr = ($data['resting_hr'] ?? '') !== '' ? (int)$data['resting_hr'] : null;
            $exerciseHr = ($data['exercise_hr'] ?? '') !== '' ? (int)$data['exercise_hr'] : null;
            $exerciseType = !empty($data['exercise_type']) ? $data['exercise_type'] : null;
            $logDate = !empty($data['log_date']) ? $data['log_date'] : date('Y-m-d');
            try {
                $stmt = $pdo->prepare("INSERT INTO patient_activity_logs (patient_id, log_date, steps, exercise_type, exercise_duration_min, sessions_per_week, resting_hr, exercise_hr, grip_strength_kg, notes, recorded_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$patientId, $logDate, $steps, $exerciseType, $exerciseDuration, $sessions, $restingHr, $exerciseHr, $avals['grip_strength_kg'], $data['notes'] ?? null, $_SESSION['user_id']]);
                showMessage('success', 'تم حفظ سجل النشاط البدني بنجاح');
            } catch (Exception $e) {
                error_log("Error saving activity log: " . $e->getMessage());
                showMessage('error', 'تعذّر حفظ سجل النشاط');
            }
            header("Location: patients.php?action=view&id=$patientId&tab=vitals");
            exit;
            break;
        case 'add_wellness_log':
            if (!hasPermission('patients', 'allow_edit')) {
                showMessage('error', 'لا تملك صلاحية لتسجيل المؤشرات');
                header("Location: patients.php?action=view&id=$patientId&tab=vitals");
                exit;
            }
            $scaleFields = ['hunger_level', 'satiety_level', 'sugar_cravings', 'energy_level', 'stress_level'];
            $wvals = [];
            foreach ($scaleFields as $f) {
                $wvals[$f] = ($data[$f] ?? '') !== '' ? max(1, min(10, (int)$data[$f])) : null;
            }
            $adherence = ($data['adherence_pct'] ?? '') !== '' ? max(0, min(100, (int)$data['adherence_pct'])) : null;
            $logDate = !empty($data['log_date']) ? $data['log_date'] : date('Y-m-d');
            try {
                $stmt = $pdo->prepare("INSERT INTO patient_wellness_logs (patient_id, log_date, hunger_level, satiety_level, sugar_cravings, energy_level, stress_level, adherence_pct, digestion_notes, menstrual_changes, urine_color, notes, recorded_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute(array_merge([$patientId, $logDate], array_values($wvals), [$adherence, $data['digestion_notes'] ?? null, $data['menstrual_changes'] ?? null, $data['urine_color'] ?? null, $data['notes'] ?? null, $_SESSION['user_id']]));
                showMessage('success', 'تم حفظ المؤشرات النفسية بنجاح');
            } catch (Exception $e) {
                error_log("Error saving wellness log: " . $e->getMessage());
                showMessage('error', 'تعذّر حفظ المؤشرات');
            }
            header("Location: patients.php?action=view&id=$patientId&tab=vitals");
            exit;
            break;
        case 'upload_body_photo':
            if (!hasPermission('patients', 'allow_edit')) {
                showMessage('error', 'لا تملك صلاحية لرفع الصور');
                header("Location: patients.php?action=view&id=$patientId&tab=vitals");
                exit;
            }
            if (empty($_FILES['body_photo']) || $_FILES['body_photo']['error'] !== UPLOAD_ERR_OK) {
                showMessage('error', 'يرجى اختيار صورة');
                header("Location: patients.php?action=view&id=$patientId&tab=vitals");
                exit;
            }
            $file = $_FILES['body_photo'];
            $photoType = !empty($data['photo_type']) && in_array($data['photo_type'], ['FRONT', 'SIDE', 'BACK']) ? $data['photo_type'] : 'FRONT';
            $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            $allowedExts = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
            if (!in_array($ext, $allowedExts)) {
                showMessage('error', 'نوع الملف غير مسموح. يُسمح بالصور فقط');
                header("Location: patients.php?action=view&id=$patientId&tab=vitals");
                exit;
            }
            if ($file['size'] > 20 * 1024 * 1024) {
                showMessage('error', 'حجم الصورة يتجاوز الحد المسموح (20 ميجابايت)');
                header("Location: patients.php?action=view&id=$patientId&tab=vitals");
                exit;
            }
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime = finfo_file($finfo, $file['tmp_name']);
            if (PHP_VERSION_ID < 80500) {
                finfo_close($finfo);
            }
            if (strpos($mime, 'image/') !== 0) {
                showMessage('error', 'الملف المرفوع ليس صورة حقيقية');
                header("Location: patients.php?action=view&id=$patientId&tab=vitals");
                exit;
            }
            $baseDir = APP_ROOT . '/uploads/body_progress/';
            $patientDir = $baseDir . $patientId . '/';
            if (!file_exists($baseDir)) {
                @mkdir($baseDir, 0777, true);
            }
            if (!file_exists($patientDir)) {
                @mkdir($patientDir, 0777, true);
            }
            $storedName = 'BP_' . $patientId . '_' . date('Y-m-d_H-i-s') . '_' . $photoType . '.' . $ext;
            $destination = $patientDir . $storedName;
            if (move_uploaded_file($file['tmp_name'], $destination)) {
                @chmod($destination, 0644);
                try {
                    $stmt = $pdo->prepare("INSERT INTO attachments (attachment_uuid, source_type, source_id, file_name, file_path, file_type, file_size, mime_type, attachment_category, description, uploaded_by) VALUES (UUID(), 'PATIENT', ?, ?, ?, ?, ?, ?, 'IMAGE', ?, ?)");
                    $stmt->execute([$patientId, $file['name'], 'uploads/body_progress/' . $patientId . '/' . $storedName, $ext, $file['size'], $mime, 'BODY_PROGRESS:' . $photoType, $_SESSION['user_id']]);
                    showMessage('success', 'تم رفع صورة المتابعة بنجاح');
                } catch (Exception $e) {
                    @unlink($destination);
                    error_log("Error saving body photo: " . $e->getMessage());
                    showMessage('error', 'تعذّر حفظ الصورة في قاعدة البيانات');
                }
            } else {
                showMessage('error', 'فشل رفع الصورة إلى المجلد المحدد');
            }
            header("Location: patients.php?action=view&id=$patientId&tab=vitals");
            exit;
            break;
        case 'delete_body_photo':
            if (!hasPermission('patients', 'allow_edit')) {
                showMessage('error', 'لا تملك صلاحية لحذف الصور');
                header("Location: patients.php?action=view&id=$patientId&tab=vitals");
                exit;
            }
            $photoId = (int)($data['photo_id'] ?? 0);
            try {
                $stmt = $pdo->prepare("SELECT file_path FROM attachments WHERE id = ? AND source_type = 'PATIENT' AND source_id = ? AND deleted_at IS NULL");
                $stmt->execute([$photoId, $patientId]);
                $photo = $stmt->fetch();
                if ($photo) {
                    $stmt = $pdo->prepare("UPDATE attachments SET deleted_at = NOW(), deleted_by = ? WHERE id = ?");
                    $stmt->execute([$_SESSION['user_id'], $photoId]);
                    $fullPath = APP_ROOT . '/' . ltrim($photo['file_path'], '/\\');
                    if (file_exists($fullPath)) {
                        @unlink($fullPath);
                    }
                    showMessage('success', 'تم حذف الصورة بنجاح');
                } else {
                    showMessage('error', 'الصورة غير موجودة');
                }
            } catch (Exception $e) {
                error_log("Error deleting body photo: " . $e->getMessage());
                showMessage('error', 'تعذّر حذف الصورة');
            }
            header("Location: patients.php?action=view&id=$patientId&tab=vitals");
            exit;
            break;
        case 'edit_vital':
            if (!hasPermission('patients', 'allow_edit')) {
                showMessage('error', 'لا تملك صلاحية لتعديل العلامات الحيوية');
                header("Location: patients.php?action=view&id=$patientId&tab=vitals");
                exit;
            }
            $recordId = (int)($data['record_id'] ?? 0);
            try {
                $stmt = $pdo->prepare("SELECT id FROM patient_vitals WHERE id = ? AND patient_id = ?");
                $stmt->execute([$recordId, $patientId]);
                if (!$stmt->fetch()) {
                    showMessage('error', 'السجل غير موجود');
                } else {
                    $syst = $data['systolic'] !== '' ? (int)$data['systolic'] : null;
                    $diast = $data['diastolic'] !== '' ? (int)$data['diastolic'] : null;
                    $pulse = $data['pulse'] !== '' ? (int)$data['pulse'] : null;
                    $temp = $data['temperature'] !== '' ? (float)$data['temperature'] : null;
                    $weight = $data['weight'] !== '' ? (float)$data['weight'] : null;
                    $height = $data['height'] !== '' ? (float)$data['height'] : null;
                    $rr = $data['respiratory_rate'] !== '' ? (int)$data['respiratory_rate'] : null;
                    $spo2 = $data['oxygen_saturation'] !== '' ? (int)$data['oxygen_saturation'] : null;
                    $recordedAt = !empty($data['recorded_at']) ? $data['recorded_at'] : date('Y-m-d H:i:s');
                    $stmt = $pdo->prepare("UPDATE patient_vitals SET recorded_at = ?, systolic = ?, diastolic = ?, pulse = ?, temperature = ?, weight = ?, height = ?, respiratory_rate = ?, oxygen_saturation = ?, notes = ? WHERE id = ? AND patient_id = ?");
                    $stmt->execute([$recordedAt, $syst, $diast, $pulse, $temp, $weight, $height, $rr, $spo2, $data['notes'] ?? null, $recordId, $patientId]);
                    showMessage('success', 'تم تحديث العلامات الحيوية بنجاح');
                }
            } catch (Exception $e) {
                error_log("Error editing vitals: " . $e->getMessage());
                showMessage('error', 'تعذّر تحديث العلامات الحيوية');
            }
            header("Location: patients.php?action=view&id=$patientId&tab=vitals");
            exit;
            break;
        case 'delete_vital':
            if (!hasPermission('patients', 'allow_edit')) {
                showMessage('error', 'لا تملك صلاحية لحذف العلامات الحيوية');
                header("Location: patients.php?action=view&id=$patientId&tab=vitals");
                exit;
            }
            $recordId = (int)($data['record_id'] ?? 0);
            try {
                $stmt = $pdo->prepare("DELETE FROM patient_vitals WHERE id = ? AND patient_id = ?");
                $stmt->execute([$recordId, $patientId]);
                showMessage('success', 'تم حذف السجل بنجاح');
            } catch (Exception $e) {
                error_log("Error deleting vital: " . $e->getMessage());
                showMessage('error', 'تعذّر حذف السجل');
            }
            header("Location: patients.php?action=view&id=$patientId&tab=vitals");
            exit;
            break;
        case 'edit_body_measurement':
            if (!hasPermission('patients', 'allow_edit')) {
                showMessage('error', 'لا تملك صلاحية لتعديل القياسات');
                header("Location: patients.php?action=view&id=$patientId&tab=vitals");
                exit;
            }
            $recordId = (int)($data['record_id'] ?? 0);
            try {
                $stmt = $pdo->prepare("SELECT id FROM patient_body_measurements WHERE id = ? AND patient_id = ?");
                $stmt->execute([$recordId, $patientId]);
                if (!$stmt->fetch()) {
                    showMessage('error', 'السجل غير موجود');
                } else {
                    $numFields = ['weight', 'height', 'waist', 'abdomen', 'hips', 'chest', 'arm', 'thigh', 'body_fat_pct', 'smm', 'water_intra', 'water_extra'];
                    $vals = [];
                    foreach ($numFields as $f) {
                        $vals[$f] = ($data[$f] ?? '') !== '' ? (float)$data[$f] : null;
                    }
                    $measuredAt = !empty($data['measured_at']) ? $data['measured_at'] : date('Y-m-d H:i:s');
                    $stmt = $pdo->prepare("UPDATE patient_body_measurements SET measured_at = ?, weight = ?, height = ?, waist = ?, abdomen = ?, hips = ?, chest = ?, arm = ?, thigh = ?, body_fat_pct = ?, smm = ?, water_intra = ?, water_extra = ?, notes = ? WHERE id = ? AND patient_id = ?");
                    $stmt->execute(array_merge([$measuredAt], array_values($vals), [$data['notes'] ?? null, $recordId, $patientId]));
                    showMessage('success', 'تم تحديث القياسات بنجاح');
                }
            } catch (Exception $e) {
                error_log("Error editing body measurement: " . $e->getMessage());
                showMessage('error', 'تعذّر تحديث القياسات');
            }
            header("Location: patients.php?action=view&id=$patientId&tab=vitals");
            exit;
            break;
        case 'delete_body_measurement':
            if (!hasPermission('patients', 'allow_edit')) {
                showMessage('error', 'لا تملك صلاحية لحذف القياسات');
                header("Location: patients.php?action=view&id=$patientId&tab=vitals");
                exit;
            }
            $recordId = (int)($data['record_id'] ?? 0);
            try {
                $stmt = $pdo->prepare("DELETE FROM patient_body_measurements WHERE id = ? AND patient_id = ?");
                $stmt->execute([$recordId, $patientId]);
                showMessage('success', 'تم حذف السجل بنجاح');
            } catch (Exception $e) {
                error_log("Error deleting body measurement: " . $e->getMessage());
                showMessage('error', 'تعذّر حذف السجل');
            }
            header("Location: patients.php?action=view&id=$patientId&tab=vitals");
            exit;
            break;
        case 'edit_bio_result':
            if (!hasPermission('patients', 'allow_edit')) {
                showMessage('error', 'لا تملك صلاحية لتعديل التحاليل');
                header("Location: patients.php?action=view&id=$patientId&tab=vitals");
                exit;
            }
            $recordId = (int)($data['record_id'] ?? 0);
            try {
                $stmt = $pdo->prepare("SELECT id FROM patient_bio_results WHERE id = ? AND patient_id = ?");
                $stmt->execute([$recordId, $patientId]);
                if (!$stmt->fetch()) {
                    showMessage('error', 'السجل غير موجود');
                } else {
                    $bioFields = ['fasting_glucose', 'postprandial_glucose', 'cholesterol_total', 'ldl', 'hdl', 'triglycerides', 'tsh', 't3', 't4', 'vit_d', 'vit_b12', 'ferritin', 'cortisol', 'homa_ir'];
                    $bvals = [];
                    foreach ($bioFields as $f) {
                        $bvals[$f] = ($data[$f] ?? '') !== '' ? (float)$data[$f] : null;
                    }
                    $testedAt = !empty($data['tested_at']) ? $data['tested_at'] : date('Y-m-d H:i:s');
                    $stmt = $pdo->prepare("UPDATE patient_bio_results SET tested_at = ?, fasting_glucose = ?, postprandial_glucose = ?, cholesterol_total = ?, ldl = ?, hdl = ?, triglycerides = ?, tsh = ?, t3 = ?, t4 = ?, vit_d = ?, vit_b12 = ?, ferritin = ?, cortisol = ?, homa_ir = ?, notes = ? WHERE id = ? AND patient_id = ?");
                    $stmt->execute(array_merge([$testedAt], array_values($bvals), [$data['notes'] ?? null, $recordId, $patientId]));
                    showMessage('success', 'تم تحديث نتائج التحاليل بنجاح');
                }
            } catch (Exception $e) {
                error_log("Error editing bio result: " . $e->getMessage());
                showMessage('error', 'تعذّر تحديث نتائج التحاليل');
            }
            header("Location: patients.php?action=view&id=$patientId&tab=vitals");
            exit;
            break;
        case 'delete_bio_result':
            if (!hasPermission('patients', 'allow_edit')) {
                showMessage('error', 'لا تملك صلاحية لحذف التحاليل');
                header("Location: patients.php?action=view&id=$patientId&tab=vitals");
                exit;
            }
            $recordId = (int)($data['record_id'] ?? 0);
            try {
                $stmt = $pdo->prepare("DELETE FROM patient_bio_results WHERE id = ? AND patient_id = ?");
                $stmt->execute([$recordId, $patientId]);
                showMessage('success', 'تم حذف السجل بنجاح');
            } catch (Exception $e) {
                error_log("Error deleting bio result: " . $e->getMessage());
                showMessage('error', 'تعذّر حذف السجل');
            }
            header("Location: patients.php?action=view&id=$patientId&tab=vitals");
            exit;
            break;
        case 'edit_nutrition_log':
            if (!hasPermission('patients', 'allow_edit')) {
                showMessage('error', 'لا تملك صلاحية لتعديل التغذية');
                header("Location: patients.php?action=view&id=$patientId&tab=vitals");
                exit;
            }
            $recordId = (int)($data['record_id'] ?? 0);
            try {
                $stmt = $pdo->prepare("SELECT id FROM patient_nutrition_logs WHERE id = ? AND patient_id = ?");
                $stmt->execute([$recordId, $patientId]);
                if (!$stmt->fetch()) {
                    showMessage('error', 'السجل غير موجود');
                } else {
                    $nutrFields = ['protein_g', 'carbs_g', 'fat_g', 'fiber_g', 'water_l', 'fasting_hours', 'sleep_hours'];
                    $nvals = [];
                    foreach ($nutrFields as $f) {
                        $nvals[$f] = ($data[$f] ?? '') !== '' ? (float)$data[$f] : null;
                    }
                    $calories = ($data['calories'] ?? '') !== '' ? (int)$data['calories'] : null;
                    $mealsCount = ($data['meals_count'] ?? '') !== '' ? (int)$data['meals_count'] : null;
                    $sleepQuality = !empty($data['sleep_quality']) ? $data['sleep_quality'] : null;
                    $logDate = !empty($data['log_date']) ? $data['log_date'] : date('Y-m-d');
                    $stmt = $pdo->prepare("UPDATE patient_nutrition_logs SET log_date = ?, calories = ?, protein_g = ?, carbs_g = ?, fat_g = ?, fiber_g = ?, water_l = ?, meals_count = ?, fasting_hours = ?, sleep_hours = ?, sleep_quality = ?, notes = ? WHERE id = ? AND patient_id = ?");
                    $stmt->execute([
                    $logDate, $calories,
                    $nvals['protein_g'], $nvals['carbs_g'], $nvals['fat_g'], $nvals['fiber_g'], $nvals['water_l'],
                    $mealsCount,
                    $nvals['fasting_hours'], $nvals['sleep_hours'],
                    $sleepQuality, $data['notes'] ?? null, $recordId, $patientId
                ]);
                    showMessage('success', 'تم تحديث سجل التغذية بنجاح');
                }
            } catch (Exception $e) {
                error_log("Error editing nutrition log: " . $e->getMessage());
                showMessage('error', 'تعذّر تحديث سجل التغذية');
            }
            header("Location: patients.php?action=view&id=$patientId&tab=vitals");
            exit;
            break;
        case 'delete_nutrition_log':
            if (!hasPermission('patients', 'allow_edit')) {
                showMessage('error', 'لا تملك صلاحية لحذف التغذية');
                header("Location: patients.php?action=view&id=$patientId&tab=vitals");
                exit;
            }
            $recordId = (int)($data['record_id'] ?? 0);
            try {
                $stmt = $pdo->prepare("DELETE FROM patient_nutrition_logs WHERE id = ? AND patient_id = ?");
                $stmt->execute([$recordId, $patientId]);
                showMessage('success', 'تم حذف السجل بنجاح');
            } catch (Exception $e) {
                error_log("Error deleting nutrition log: " . $e->getMessage());
                showMessage('error', 'تعذّر حذف السجل');
            }
            header("Location: patients.php?action=view&id=$patientId&tab=vitals");
            exit;
            break;
        case 'edit_activity_log':
            if (!hasPermission('patients', 'allow_edit')) {
                showMessage('error', 'لا تملك صلاحية لتعديل النشاط');
                header("Location: patients.php?action=view&id=$patientId&tab=vitals");
                exit;
            }
            $recordId = (int)($data['record_id'] ?? 0);
            try {
                $stmt = $pdo->prepare("SELECT id FROM patient_activity_logs WHERE id = ? AND patient_id = ?");
                $stmt->execute([$recordId, $patientId]);
                if (!$stmt->fetch()) {
                    showMessage('error', 'السجل غير موجود');
                } else {
                    $grip = ($data['grip_strength_kg'] ?? '') !== '' ? (float)$data['grip_strength_kg'] : null;
                    $steps = ($data['steps'] ?? '') !== '' ? (int)$data['steps'] : null;
                    $exerciseDuration = ($data['exercise_duration_min'] ?? '') !== '' ? (int)$data['exercise_duration_min'] : null;
                    $sessions = ($data['sessions_per_week'] ?? '') !== '' ? (int)$data['sessions_per_week'] : null;
                    $restingHr = ($data['resting_hr'] ?? '') !== '' ? (int)$data['resting_hr'] : null;
                    $exerciseHr = ($data['exercise_hr'] ?? '') !== '' ? (int)$data['exercise_hr'] : null;
                    $exerciseType = !empty($data['exercise_type']) ? $data['exercise_type'] : null;
                    $logDate = !empty($data['log_date']) ? $data['log_date'] : date('Y-m-d');
                    $stmt = $pdo->prepare("UPDATE patient_activity_logs SET log_date = ?, steps = ?, exercise_type = ?, exercise_duration_min = ?, sessions_per_week = ?, resting_hr = ?, exercise_hr = ?, grip_strength_kg = ?, notes = ? WHERE id = ? AND patient_id = ?");
                    $stmt->execute([$logDate, $steps, $exerciseType, $exerciseDuration, $sessions, $restingHr, $exerciseHr, $grip, $data['notes'] ?? null, $recordId, $patientId]);
                    showMessage('success', 'تم تحديث سجل النشاط بنجاح');
                }
            } catch (Exception $e) {
                error_log("Error editing activity log: " . $e->getMessage());
                showMessage('error', 'تعذّر تحديث سجل النشاط');
            }
            header("Location: patients.php?action=view&id=$patientId&tab=vitals");
            exit;
            break;
        case 'delete_activity_log':
            if (!hasPermission('patients', 'allow_edit')) {
                showMessage('error', 'لا تملك صلاحية لحذف النشاط');
                header("Location: patients.php?action=view&id=$patientId&tab=vitals");
                exit;
            }
            $recordId = (int)($data['record_id'] ?? 0);
            try {
                $stmt = $pdo->prepare("DELETE FROM patient_activity_logs WHERE id = ? AND patient_id = ?");
                $stmt->execute([$recordId, $patientId]);
                showMessage('success', 'تم حذف السجل بنجاح');
            } catch (Exception $e) {
                error_log("Error deleting activity log: " . $e->getMessage());
                showMessage('error', 'تعذّر حذف السجل');
            }
            header("Location: patients.php?action=view&id=$patientId&tab=vitals");
            exit;
            break;
        case 'edit_wellness_log':
            if (!hasPermission('patients', 'allow_edit')) {
                showMessage('error', 'لا تملك صلاحية لتعديل المؤشرات');
                header("Location: patients.php?action=view&id=$patientId&tab=vitals");
                exit;
            }
            $recordId = (int)($data['record_id'] ?? 0);
            try {
                $stmt = $pdo->prepare("SELECT id FROM patient_wellness_logs WHERE id = ? AND patient_id = ?");
                $stmt->execute([$recordId, $patientId]);
                if (!$stmt->fetch()) {
                    showMessage('error', 'السجل غير موجود');
                } else {
                    $scaleFields = ['hunger_level', 'satiety_level', 'sugar_cravings', 'energy_level', 'stress_level'];
                    $wvals = [];
                    foreach ($scaleFields as $f) {
                        $wvals[$f] = ($data[$f] ?? '') !== '' ? max(1, min(10, (int)$data[$f])) : null;
                    }
                    $adherence = ($data['adherence_pct'] ?? '') !== '' ? max(0, min(100, (int)$data['adherence_pct'])) : null;
                    $logDate = !empty($data['log_date']) ? $data['log_date'] : date('Y-m-d');
                    $stmt = $pdo->prepare("UPDATE patient_wellness_logs SET log_date = ?, hunger_level = ?, satiety_level = ?, sugar_cravings = ?, energy_level = ?, stress_level = ?, adherence_pct = ?, digestion_notes = ?, menstrual_changes = ?, urine_color = ?, notes = ? WHERE id = ? AND patient_id = ?");
                    $stmt->execute(array_merge([$logDate], array_values($wvals), [$adherence, $data['digestion_notes'] ?? null, $data['menstrual_changes'] ?? null, $data['urine_color'] ?? null, $data['notes'] ?? null, $recordId, $patientId]));
                    showMessage('success', 'تم تحديث المؤشرات بنجاح');
                }
            } catch (Exception $e) {
                error_log("Error editing wellness log: " . $e->getMessage());
                showMessage('error', 'تعذّر تحديث المؤشرات');
            }
            header("Location: patients.php?action=view&id=$patientId&tab=vitals");
            exit;
            break;
        case 'delete_wellness_log':
            if (!hasPermission('patients', 'allow_edit')) {
                showMessage('error', 'لا تملك صلاحية لحذف المؤشرات');
                header("Location: patients.php?action=view&id=$patientId&tab=vitals");
                exit;
            }
            $recordId = (int)($data['record_id'] ?? 0);
            try {
                $stmt = $pdo->prepare("DELETE FROM patient_wellness_logs WHERE id = ? AND patient_id = ?");
                $stmt->execute([$recordId, $patientId]);
                showMessage('success', 'تم حذف السجل بنجاح');
            } catch (Exception $e) {
                error_log("Error deleting wellness log: " . $e->getMessage());
                showMessage('error', 'تعذّر حذف السجل');
            }
            header("Location: patients.php?action=view&id=$patientId&tab=vitals");
            exit;
            break;
        case 'bulk_action':
            $bulkAction = $data['bulk_action'] ?? '';
            $selectedIds = $data['selected_ids'] ?? [];
            
            if (!empty($selectedIds) && is_array($selectedIds)) {
                foreach ($selectedIds as $id) {
                    switch ($bulkAction) {
                        case 'activate':
                            handleUpdateStatus($pdo, $id, 'ACTIVE');
                            break;
                        case 'deactivate':
                            handleUpdateStatus($pdo, $id, 'INACTIVE');
                            break;
                        case 'block':
                            handleUpdateStatus($pdo, $id, 'BLOCKED');
                            break;
                    }
                }
                showMessage('success', 'تم تنفيذ الإجراء الجماعي بنجاح');
            }
            header('Location: patients.php');
            exit;
            break;
    }
}

/**
 * الحصول على آخر زيارة للمريض

 */
function getPatientLastVisit($pdo, $patientId, $withDetails = true) {
    try {
        if ($withDetails) {
            $stmt = $pdo->prepare("
                SELECT 
                    v.*,
                    v.id as visit_id,
                    v.visit_number,
                    v.visit_date,
                    v.checkin_time,
                    v.checkout_time,
                    v.visit_type,
                    v.status as visit_status,
                    v.chief_complaint,
                    v.diagnosis,
                    v.treatment_plan,
                    v.notes,
                    
                    -- معلومات الطبيب
                    e.id as doctor_id,
                    e.first_name as doctor_first_name,
                    e.last_name as doctor_last_name,
                    e.job_title_ar as doctor_title,
                    e.specialization_ar as doctor_specialization,
                    
                    -- معلومات القسم
                    d.id as department_id,
                    d.department_name as department_name,
                    d.department_type,
                    
                    -- معلومات الموعد المرتبط (إن وجد)
                    a.appointment_number,
                    a.appointment_date as original_appointment_date,
                    a.appointment_time as original_appointment_time,
                    a.status as appointment_status,
                    
                    -- معلومات المستخدم الذي أنشأ الزيارة
                    u.full_name as created_by_name,
                    
                    -- معلومات الإجراءات المرتبطة
                    (SELECT COUNT(*) FROM visit_procedures WHERE visit_id = v.id) as procedures_count,
                    
                    -- معلومات الفواتير المرتبطة
                    (SELECT COUNT(*) FROM invoices WHERE visit_id = v.id) as invoices_count
                    
                FROM patient_visits v
                LEFT JOIN employees e ON v.doctor_id = e.id
                LEFT JOIN departments d ON v.department_id = d.id
                LEFT JOIN appointments a ON v.appointment_id = a.id
                LEFT JOIN users u ON v.created_by = u.id
                WHERE v.patient_id = ? 
                --    AND v.deleted_at IS NULL
                ORDER BY v.visit_date DESC, v.created_at DESC
                LIMIT 1
            ");
        } else {
            $stmt = $pdo->prepare("
                SELECT * FROM patient_visits 
                WHERE patient_id = ? 
                    AND deleted_at IS NULL
                ORDER BY visit_date DESC, created_at DESC 
                LIMIT 1
            ");
        }
        
        $stmt->execute([$patientId]);
        $visit = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($visit && $withDetails) {
            // تنسيق الوقت
            if (!empty($visit['checkin_time']) && $visit['checkin_time'] != '0000-00-00 00:00:00') {
                $visit['checkin_time_formatted'] = date('H:i', strtotime($visit['checkin_time']));
            }
            if (!empty($visit['checkout_time']) && $visit['checkout_time'] != '0000-00-00 00:00:00') {
                $visit['checkout_time_formatted'] = date('H:i', strtotime($visit['checkout_time']));
            }
            
            // حساب مدة الزيارة
            if (!empty($visit['checkin_time']) && !empty($visit['checkout_time']) && 
                $visit['checkin_time'] != '0000-00-00 00:00:00' && 
                $visit['checkout_time'] != '0000-00-00 00:00:00') {
                $checkin = new DateTime($visit['checkin_time']);
                $checkout = new DateTime($visit['checkout_time']);
                $diff = $checkin->diff($checkout);
                $visit['duration_minutes'] = ($diff->h * 60) + $diff->i;
            } else {
                $visit['duration_minutes'] = null;
            }
            
            // جلب التشخيصات الأخيرة
            if (!empty($visit['diagnosis'])) {
                $visit['diagnosis_list'] = explode(',', $visit['diagnosis']);
            }
            
            // جلب الخدمات المقدمة في الزيارة
            try {
                $servicesStmt = $pdo->prepare("
                    SELECT vs.*, s.service_name_ar, s.price
                    FROM visit_services vs
                    LEFT JOIN services s ON vs.service_id = s.id
                    WHERE vs.visit_id = ?
                ");
                $servicesStmt->execute([$visit['visit_id']]);
                $visit['services'] = $servicesStmt->fetchAll();
                
                // حساب إجمالي الخدمات
                $visit['services_total'] = array_sum(array_column($visit['services'], 'final_price'));
            } catch (Exception $e) {
                $visit['services'] = [];
                $visit['services_total'] = 0;
            }
            
            // جلب الإجراءات الطبية في الزيارة
            try {
                $proceduresStmt = $pdo->prepare("
                    SELECT vp.*, s.service_name_ar
                    FROM visit_procedures vp
                    LEFT JOIN services s ON vp.service_id = s.id
                    WHERE vp.visit_id = ?
                    ORDER BY vp.procedure_date DESC
                ");
                $proceduresStmt->execute([$visit['visit_id']]);
                $visit['procedures'] = $proceduresStmt->fetchAll();
            } catch (Exception $e) {
                $visit['procedures'] = [];
            }
        }
        
        return $visit ?: null;
        
    } catch (Exception $e) {
        error_log("Error in getPatientLastVisit: " . $e->getMessage());
        return null;
    }
}

/**
 * الحصول على الموعد القادم للمريض
 */
function getPatientNextAppointment($pdo, $patientId, $withDetails = true) {
    try {
        if ($withDetails) {
            $stmt = $pdo->prepare("
                SELECT 
                    a.*,
                    a.id as appointment_id,
                    a.appointment_number,
                    a.appointment_date,
                    a.appointment_time,
                    a.appointment_datetime,
                    a.duration,
                    a.status as appointment_status,
                    a.appointment_type,
                    a.notes,
                    a.cancellation_reason,
                    
                    -- معلومات المريض
                    p.id as patient_id,
                    p.first_name as patient_first_name,
                    p.last_name as patient_last_name,
                    p.patient_number,
                    p.phone as patient_phone,
                    p.mobile as patient_mobile,
                    
                    -- معلومات الطبيب
                    e.id as doctor_id,
                    e.first_name as doctor_first_name,
                    e.last_name as doctor_last_name,
                    e.job_title_ar as doctor_title,
                    e.specialization_ar as doctor_specialization,
                    e.phone as doctor_phone,
                    
                    -- معلومات القسم
                    d.id as department_id,
                    d.department_name as department_name,
                    d.department_type,
                    d.color_code as department_color,
                    d.phone_extension as department_extension,
                    
                    -- معلومات الخدمة
                    s.id as service_id,
                    s.service_name_ar as service_name,
                    s.price as service_price,
                    s.procedure_duration as service_duration,
                    
                    -- معلومات المستخدم المنشئ
                    u.full_name as created_by_name,
                    
                    -- معلومات الإحالة (إن وجدت)
                    ref_doctor.first_name as referred_doctor_first_name,
                    ref_doctor.last_name as referred_doctor_last_name,
                    ref_app.appointment_number as referred_from_number
                    
                FROM appointments a
                LEFT JOIN patients p ON a.patient_id = p.id
                LEFT JOIN employees e ON a.doctor_id = e.id
                LEFT JOIN departments d ON a.department_id = d.id
                LEFT JOIN services s ON a.service_id = s.id
                LEFT JOIN users u ON a.created_by = u.id
                LEFT JOIN appointments ref_app ON a.referred_from_appointment_id = ref_app.id
                LEFT JOIN employees ref_doctor ON a.referred_to_doctor_id = ref_doctor.id
                WHERE a.patient_id = ? 
                    AND a.appointment_date >= CURDATE()
                    AND a.status NOT IN ('CANCELLED', 'COMPLETED')
                    AND a.deleted_at IS NULL
                ORDER BY a.appointment_date ASC, a.appointment_time ASC
                LIMIT 1
            ");
        } else {
            $stmt = $pdo->prepare("
                SELECT * FROM appointments 
                WHERE patient_id = ? 
                    AND appointment_date >= CURDATE()
                    AND status NOT IN ('CANCELLED', 'COMPLETED')
                    AND deleted_at IS NULL
                ORDER BY appointment_date ASC, appointment_time ASC 
                LIMIT 1
            ");
        }
        
        $stmt->execute([$patientId]);
        $appointment = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($appointment && $withDetails) {
            // تنسيق الوقت والتاريخ
            $appointment['appointment_date_formatted'] = formatDate($appointment['appointment_date']);
            $appointment['appointment_time_formatted'] = formatTime($appointment['appointment_time']);
            $appointment['appointment_datetime_formatted'] = formatDateTime($appointment['appointment_datetime']);
            
            // حساب الوقت المتبقي
            $now = new DateTime();
            $appointmentDateTime = new DateTime($appointment['appointment_datetime']);
            $interval = $now->diff($appointmentDateTime);
            
            if ($now < $appointmentDateTime) {
                $appointment['days_remaining'] = $interval->days;
                $appointment['hours_remaining'] = $interval->h;
                $appointment['minutes_remaining'] = $interval->i;
                
                if ($interval->days == 0 && $interval->h == 0 && $interval->i < 60) {
                    $appointment['time_remaining_text'] = "خلال {$interval->i} دقيقة";
                } elseif ($interval->days == 0 && $interval->h < 24) {
                    $appointment['time_remaining_text'] = "خلال {$interval->h} ساعة و {$interval->i} دقيقة";
                } elseif ($interval->days == 1) {
                    $appointment['time_remaining_text'] = "غداً الساعة " . formatTime($appointment['appointment_time']);
                } else {
                    $appointment['time_remaining_text'] = "بعد {$interval->days} أيام";
                }
            } else {
                $appointment['time_remaining_text'] = "موعد منتهي";
                $appointment['is_overdue'] = true;
            }
            
            // التحقق مما إذا كان الموعد اليوم
            $appointment['is_today'] = ($appointment['appointment_date'] == date('Y-m-d'));
            
            // حساب وقت الانتهاء المتوقع
            if (!empty($appointment['duration'])) {
                $endTime = new DateTime($appointment['appointment_datetime']);
                $endTime->modify("+{$appointment['duration']} minutes");
                $appointment['expected_end_time'] = $endTime->format('H:i:s');
                $appointment['expected_end_time_formatted'] = date('h:i A', $endTime->getTimestamp());
            }
            
            // التحقق مما إذا كان الطبيب لديه تعليمات خاصة
            try {
                $instructionsStmt = $pdo->prepare("
                    SELECT * FROM appointment_instructions 
                    WHERE appointment_id = ? OR (doctor_id = ? AND is_default = 1)
                    ORDER BY is_default DESC
                    LIMIT 1
                ");
                $instructionsStmt->execute([$appointment['appointment_id'], $appointment['doctor_id']]);
                $appointment['special_instructions'] = $instructionsStmt->fetch();
            } catch (Exception $e) {
                $appointment['special_instructions'] = null;
            }
            
            // جلب الإجراءات المقررة للموعد (إن وجدت)
            try {
                $proceduresStmt = $pdo->prepare("
                    SELECT vp.*, s.service_name_ar
                    FROM visit_procedures vp
                    LEFT JOIN services s ON vp.service_id = s.id
                    WHERE vp.appointment_id = ?
                ");
                $proceduresStmt->execute([$appointment['appointment_id']]);
                $appointment['scheduled_procedures'] = $proceduresStmt->fetchAll();
            } catch (Exception $e) {
                $appointment['scheduled_procedures'] = [];
            }
        }
        
        return $appointment ?: null;
        
    } catch (Exception $e) {
        error_log("Error in getPatientNextAppointment: " . $e->getMessage());
        return null;
    }
}

/**
 * الحصول على إجمالي ديون المريض
 * 
    * تم تحسين الأداء عن طريق تقليل عدد الاستعلامات واستخدام التجميع في استعلام واحد
     * تم إضافة حساب عدد الفواتير المتأخرة وعدد الفواتير الإجمالي
     * تم التعامل مع حالات الفواتير الملغاة والمدفوعة بشكل صحيح
     * تم إضافة سجل الأخطاء لتتبع أي مشاكل في الاستعلام
 */


/**
 * الحصول على إجمالي الديون (نسخة مبسطة)
 */
function getPatientTotalDebtSimple($pdo, $patientId) {
    try {
        $stmt = $pdo->prepare("
            SELECT 
                COALESCE(SUM(remaining_amount), 0) as total_debt,
                COUNT(*) as invoices_count
            FROM invoices 
            WHERE patient_id = ? 
                AND status NOT IN ('PAID', 'CANCELLED')
                AND remaining_amount > 0
                AND deleted_at IS NULL
        ");
        $stmt->execute([$patientId]);
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return (float)$result['total_debt'];
    } catch (Exception $e) {
        error_log("Error in getPatientTotalDebtSimple: " . $e->getMessage());
        return 0;
    }
}

/**
 * الحصول على إجمالي الديون المتأخرة
 */
function getPatientOverdueDebt($pdo, $patientId) {
    try {
        $stmt = $pdo->prepare("
            SELECT 
                COALESCE(SUM(remaining_amount), 0) as overdue_debt,
                COUNT(*) as overdue_invoices_count
            FROM invoices 
            WHERE patient_id = ? 
                AND status NOT IN ('PAID', 'CANCELLED')
                AND remaining_amount > 0
                AND due_date < CURDATE()
                AND deleted_at IS NULL
        ");
        $stmt->execute([$patientId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        error_log("Error in getPatientOverdueDebt: " . $e->getMessage());
        return ['overdue_debt' => 0, 'overdue_invoices_count' => 0];
    }
}

/**
 * الحصول على تفاصيل ديون المريض حسب الفئات
 */
function getPatientDebtByCategory($pdo, $patientId) {
    try {
        $stmt = $pdo->prepare("
            SELECT 
                CASE 
                    WHEN due_date < CURDATE() THEN 'متأخرة'
                    WHEN due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 7 DAY) THEN 'خلال أسبوع'
                    WHEN due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(), INTERVAL 30 DAY) THEN 'خلال شهر'
                    ELSE 'أكثر من شهر'
                END as category,
                COUNT(*) as invoices_count,
                COALESCE(SUM(remaining_amount), 0) as total_amount
            FROM invoices 
            WHERE patient_id = ? 
                AND status NOT IN ('PAID', 'CANCELLED')
                AND remaining_amount > 0
                AND deleted_at IS NULL
            GROUP BY category
            ORDER BY 
                CASE category
                    WHEN 'متأخرة' THEN 1
                    WHEN 'خلال أسبوع' THEN 2
                    WHEN 'خلال شهر' THEN 3
                    ELSE 4
                END
        ");
        $stmt->execute([$patientId]);
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Error in getPatientDebtByCategory: " . $e->getMessage());
        return [];
    }
}

/**
 * الحصول على سجل المدفوعات الشهرية للمريض
 */
function getPatientPaymentHistory($pdo, $patientId, $months = 12) {
    try {
        $stmt = $pdo->prepare("
            SELECT 
                DATE_FORMAT(payment_date, '%Y-%m') as month,
                COUNT(*) as payments_count,
                COALESCE(SUM(amount), 0) as total_amount,
                COUNT(DISTINCT payment_method) as methods_count
            FROM payments
            WHERE patient_id = ? 
                AND status = 'COMPLETED'
                AND payment_date >= DATE_SUB(CURDATE(), INTERVAL ? MONTH)
                AND deleted_at IS NULL
            GROUP BY DATE_FORMAT(payment_date, '%Y-%m')
            ORDER BY month DESC
        ");
        $stmt->execute([$patientId, $months]);
        $history = $stmt->fetchAll();
        
        // تنسيق النتائج
        foreach ($history as &$item) {
            $item['month_name'] = date('F Y', strtotime($item['month'] . '-01'));
            $item['total_amount_formatted'] = formatCurrency($item['total_amount']);
        }
        
        return $history;
        
    } catch (Exception $e) {
        error_log("Error in getPatientPaymentHistory: " . $e->getMessage());
        return [];
    }
}

/**
 * الحصول على توصيات الدفع للمريض
 */
function getPatientPaymentRecommendations($pdo, $patientId) {
    $debt = getPatientTotalDebt($pdo, $patientId);
    $recommendations = [];
    
    if ($debt['total'] <= 0) {
        $recommendations[] = [
            'type' => 'success',
            'message' => 'لا يوجد ديون مستحقة على المريض',
            'action' => null
        ];
        return $recommendations;
    }
    
    if ($debt['overdue'] > 0) {
        $recommendations[] = [
            'type' => 'danger',
            'message' => "يوجد {$debt['overdue_invoices']} فواتير متأخرة بقيمة " . formatCurrency($debt['overdue']),
            'action' => 'تحصيل الديون المتأخرة'
        ];
    }
    
    if ($debt['total'] > 1000) {
        $recommendations[] = [
            'type' => 'warning',
            'message' => 'المبلغ المستحق كبير (' . formatCurrency($debt['total']) . ')، يفضل ترتيب خطة سداد',
            'action' => 'ترتيب خطة أقساط'
        ];
    }
    
    if ($debt['invoices_count'] > 3) {
        $recommendations[] = [
            'type' => 'info',
            'message' => "يوجد {$debt['invoices_count']} فاتورة مستحقة، يفضل متابعة التحصيل",
            'action' => 'مراجعة الفواتير'
        ];
    }
    
    return $recommendations;
}

/**
 * الحصول على الموعد القادم للمريض (بدون تفاصيل)
 */
function getPatientNextAppointmentSimple($pdo, $patientId) {
    return getPatientNextAppointment($pdo, $patientId, false);
}

/**
 * الحصول على المواعيد القادمة للمريض (أكثر من موعد)
 */
function getPatientUpcomingAppointments($pdo, $patientId, $limit = 5) {
    try {
        $stmt = $pdo->prepare("
            SELECT 
                a.*,
                e.first_name as doctor_first_name,
                e.last_name as doctor_last_name,
                d.department_name,
                s.service_name_ar as service_name,
                DATEDIFF(a.appointment_date, CURDATE()) as days_until
            FROM appointments a
            LEFT JOIN employees e ON a.doctor_id = e.id
            LEFT JOIN departments d ON a.department_id = d.id
            LEFT JOIN services s ON a.service_id = s.id
            WHERE a.patient_id = ? 
                AND a.appointment_date >= CURDATE()
                AND a.status NOT IN ('CANCELLED', 'COMPLETED')
                AND a.deleted_at IS NULL
            ORDER BY a.appointment_date ASC, a.appointment_time ASC
            LIMIT ?
        ");
        $stmt->execute([$patientId, $limit]);
        $appointments = $stmt->fetchAll();
        
        foreach ($appointments as &$appointment) {
            $appointment['appointment_date_formatted'] = formatDate($appointment['appointment_date']);
            $appointment['appointment_time_formatted'] = formatTime($appointment['appointment_time']);
            $appointment['is_today'] = ($appointment['appointment_date'] == date('Y-m-d'));
            $appointment['is_tomorrow'] = ($appointment['days_until'] == 1);
        }
        
        return $appointments;
        
    } catch (Exception $e) {
        error_log("Error in getPatientUpcomingAppointments: " . $e->getMessage());
        return [];
    }
}

/**
 * الحصول على عدد المواعيد القادمة للمريض
 */
function getPatientUpcomingAppointmentsCount($pdo, $patientId) {
    try {
        $stmt = $pdo->prepare("
            SELECT COUNT(*) 
            FROM appointments 
            WHERE patient_id = ? 
                AND appointment_date >= CURDATE()
                AND status NOT IN ('CANCELLED', 'COMPLETED')
                AND deleted_at IS NULL
        ");
        $stmt->execute([$patientId]);
        return (int)$stmt->fetchColumn();
    } catch (Exception $e) {
        error_log("Error in getPatientUpcomingAppointmentsCount: " . $e->getMessage());
        return 0;
    }
}

/**
 * الحصول على الموعد التالي حسب نوع معين
 */
function getPatientNextAppointmentByType($pdo, $patientId, $appointmentType = null) {
    try {
        $sql = "
            SELECT a.*, e.first_name as doctor_first_name, e.last_name as doctor_last_name
            FROM appointments a
            LEFT JOIN employees e ON a.doctor_id = e.id
            WHERE a.patient_id = ? 
                AND a.appointment_date >= CURDATE()
                AND a.status NOT IN ('CANCELLED', 'COMPLETED')
                AND a.deleted_at IS NULL
        ";
        
        $params = [$patientId];
        
        if ($appointmentType) {
            $sql .= " AND a.appointment_type = ?";
            $params[] = $appointmentType;
        }
        
        $sql .= " ORDER BY a.appointment_date ASC, a.appointment_time ASC LIMIT 1";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetch();
        
    } catch (Exception $e) {
        error_log("Error in getPatientNextAppointmentByType: " . $e->getMessage());
        return null;
    }
}

/**
 * الحصول على آخر موعد مكتمل للمريض
 */
function getPatientLastCompletedAppointment($pdo, $patientId) {
    try {
        $stmt = $pdo->prepare("
            SELECT 
                a.*,
                e.first_name as doctor_first_name,
                e.last_name as doctor_last_name,
                s.service_name_ar as service_name,
                v.id as visit_id,
                v.visit_number
            FROM appointments a
            LEFT JOIN employees e ON a.doctor_id = e.id
            LEFT JOIN services s ON a.service_id = s.id
            LEFT JOIN patient_visits v ON a.id = v.appointment_id
            WHERE a.patient_id = ? 
                AND a.status = 'COMPLETED'
                AND a.deleted_at IS NULL
            ORDER BY a.appointment_date DESC, a.appointment_time DESC
            LIMIT 1
        ");
        $stmt->execute([$patientId]);
        return $stmt->fetch();
        
    } catch (Exception $e) {
        error_log("Error in getPatientLastCompletedAppointment: " . $e->getMessage());
        return null;
    }
}

/**
 * إحصائيات مواعيد المريض
 */
function getPatientAppointmentsStats($pdo, $patientId) {
    try {
        $stmt = $pdo->prepare("
            SELECT 
                COUNT(*) as total_appointments,
                COUNT(CASE WHEN status = 'SCHEDULED' THEN 1 END) as scheduled_count,
                COUNT(CASE WHEN status = 'CONFIRMED' THEN 1 END) as confirmed_count,
                COUNT(CASE WHEN status = 'IN_PROGRESS' THEN 1 END) as in_progress_count,
                COUNT(CASE WHEN status = 'COMPLETED' THEN 1 END) as completed_count,
                COUNT(CASE WHEN status = 'CANCELLED' THEN 1 END) as cancelled_count,
                COUNT(CASE WHEN status = 'NO_SHOW' THEN 1 END) as no_show_count,
                COUNT(CASE WHEN appointment_date < CURDATE() AND status NOT IN ('CANCELLED', 'COMPLETED') THEN 1 END) as overdue_count,
                MIN(appointment_date) as first_appointment_date,
                MAX(appointment_date) as last_appointment_date,
                COUNT(DISTINCT doctor_id) as different_doctors_count
            FROM appointments
            WHERE patient_id = ? 
                AND deleted_at IS NULL
        ");
        $stmt->execute([$patientId]);
        $stats = $stmt->fetch(PDO::FETCH_ASSOC);
        
        // نسبة الحضور
        $totalScheduled = $stats['scheduled_count'] + $stats['confirmed_count'] + $stats['in_progress_count'] + $stats['completed_count'];
        $attended = $stats['completed_count'];
        $stats['attendance_rate'] = $totalScheduled > 0 ? round(($attended / $totalScheduled) * 100, 1) : 0;
        
        return $stats;
        
    } catch (Exception $e) {
        error_log("Error in getPatientAppointmentsStats: " . $e->getMessage());
        return [
            'total_appointments' => 0,
            'scheduled_count' => 0,
            'confirmed_count' => 0,
            'in_progress_count' => 0,
            'completed_count' => 0,
            'cancelled_count' => 0,
            'no_show_count' => 0,
            'overdue_count' => 0,
            'first_appointment_date' => null,
            'last_appointment_date' => null,
            'different_doctors_count' => 0,
            'attendance_rate' => 0
        ];
    }
}

/**
 * التحقق من وجود تعارض في المواعيد
 */
function checkAppointmentConflict($pdo, $patientId, $date, $time, $duration = 30, $excludeId = null) {
    try {
        $startTime = new DateTime("$date $time");
        $endTime = clone $startTime;
        $endTime->modify("+$duration minutes");
        
        $sql = "
            SELECT COUNT(*) as conflict_count
            FROM appointments
            WHERE patient_id = ? 
                AND appointment_date = ?
                AND status NOT IN ('CANCELLED', 'COMPLETED')
                AND deleted_at IS NULL
        ";
        
        $params = [$patientId, $date];
        
        if ($excludeId) {
            $sql .= " AND id != ?";
            $params[] = $excludeId;
        }
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $count = (int)$stmt->fetchColumn();
        
        return $count > 0;
        
    } catch (Exception $e) {
        error_log("Error in checkAppointmentConflict: " . $e->getMessage());
        return false;
    }
}

/**
 * الحصول على آخر زيارة للمريض مع معلومات إضافية (بدون تفاصيل)
 */
function getPatientLastVisitSimple($pdo, $patientId) {
    return getPatientLastVisit($pdo, $patientId, false);
}

/**
 * الحصول على آخر 5 زيارات للمريض
 */
function getPatientLastVisits($pdo, $patientId, $limit = 5) {
    try {
        $stmt = $pdo->prepare("
            SELECT 
                v.*,
                e.first_name as doctor_first_name,
                e.last_name as doctor_last_name,
                d.department_name,
                a.appointment_number
            FROM patient_visits v
            LEFT JOIN employees e ON v.doctor_id = e.id
            LEFT JOIN departments d ON v.department_id = d.id
            LEFT JOIN appointments a ON v.appointment_id = a.id
            WHERE v.patient_id = ? 
                AND v.deleted_at IS NULL
            ORDER BY v.visit_date DESC, v.created_at DESC
            LIMIT ?
        ");
        $stmt->execute([$patientId, $limit]);
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Error in getPatientLastVisits: " . $e->getMessage());
        return [];
    }
}

/**
 * الحصول على آخر زيارة مكتملة للمريض
 */
function getPatientLastCompletedVisit($pdo, $patientId) {
    try {
        $stmt = $pdo->prepare("
            SELECT 
                v.*,
                e.first_name as doctor_first_name,
                e.last_name as doctor_last_name,
                d.department_name
            FROM patient_visits v
            LEFT JOIN employees e ON v.doctor_id = e.id
            LEFT JOIN departments d ON v.department_id = d.id
            WHERE v.patient_id = ? 
                AND v.status = 'COMPLETED'
                AND v.deleted_at IS NULL
            ORDER BY v.visit_date DESC, v.created_at DESC
            LIMIT 1
        ");
        $stmt->execute([$patientId]);
        return $stmt->fetch();
    } catch (Exception $e) {
        error_log("Error in getPatientLastCompletedVisit: " . $e->getMessage());
        return null;
    }
}

/**
 * الحصول على إحصائيات زيارات المريض
 */
function getPatientVisitsStats($pdo, $patientId) {
    try {
        $stmt = $pdo->prepare("
            SELECT 
                COUNT(*) as total_visits,
                COUNT(CASE WHEN status = 'COMPLETED' THEN 1 END) as completed_visits,
                COUNT(CASE WHEN status = 'IN_PROGRESS' THEN 1 END) as in_progress_visits,
                COUNT(CASE WHEN status = 'CHECKED_IN' THEN 1 END) as checked_in_visits,
                COUNT(CASE WHEN status = 'CANCELLED' THEN 1 END) as cancelled_visits,
                MIN(visit_date) as first_visit_date,
                MAX(visit_date) as last_visit_date,
                COUNT(DISTINCT doctor_id) as different_doctors_count,
                COUNT(DISTINCT department_id) as different_departments_count
            FROM patient_visits
            WHERE patient_id = ? 
                AND deleted_at IS NULL
        ");
        $stmt->execute([$patientId]);
        $stats = $stmt->fetch(PDO::FETCH_ASSOC);
        
        // حساب متوسط الوقت بين الزيارات
        if ($stats['total_visits'] > 1) {
            $stmt = $pdo->prepare("
                SELECT DATEDIFF(MAX(visit_date), MIN(visit_date)) as date_range
                FROM patient_visits
                WHERE patient_id = ? AND deleted_at IS NULL
            ");
            $stmt->execute([$patientId]);
            $range = $stmt->fetchColumn();
            $stats['avg_days_between_visits'] = round($range / ($stats['total_visits'] - 1), 1);
        } else {
            $stats['avg_days_between_visits'] = null;
        }
        
        return $stats;
        
    } catch (Exception $e) {
        error_log("Error in getPatientVisitsStats: " . $e->getMessage());
        return [
            'total_visits' => 0,
            'completed_visits' => 0,
            'in_progress_visits' => 0,
            'checked_in_visits' => 0,
            'cancelled_visits' => 0,
            'first_visit_date' => null,
            'last_visit_date' => null,
            'different_doctors_count' => 0,
            'different_departments_count' => 0,
            'avg_days_between_visits' => null
        ];
    }
}

/**
 * الحصول على آخر زيارة مع تشخيصاتها
 */
function getPatientLastVisitWithDiagnoses($pdo, $patientId) {
    $visit = getPatientLastVisit($pdo, $patientId, true);
    
    if ($visit) {
        try {
            // جلب التشخيصات المسجلة في السجلات الطبية المرتبطة بالزيارة
            $stmt = $pdo->prepare("
                SELECT 
                    mr.*,
                    d.diagnosis_name_ar,
                    d.diagnosis_code
                FROM medical_records mr
                LEFT JOIN medical_record_diagnoses mrd ON mr.id = mrd.medical_record_id
                LEFT JOIN diagnoses d ON mrd.diagnosis_id = d.id
                WHERE mr.patient_id = ? 
                    AND mr.visit_id = ?
                    AND mr.deleted_at IS NULL
                ORDER BY mr.record_date DESC
            ");
            $stmt->execute([$patientId, $visit['visit_id']]);
            $visit['diagnoses_records'] = $stmt->fetchAll();
        } catch (Exception $e) {
            $visit['diagnoses_records'] = [];
        }
    }
    
    return $visit;
}

/**
 * إنشاء مواعيد متابعة تلقائية لإجراءات الزيارة
 * 
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param int $visit_id معرف الزيارة
 * @return array نتائج إنشاء المواعيد
 */
function createFollowupAppointmentsFromVisit($pdo, $visit_id) {
    $results = [
        'success' => 0,
        'failed' => 0,
        'appointments' => [],
        'errors' => []
    ];
    
    try {
        // جلب الزيارة ومعلومات المريض
        $stmt = $pdo->prepare("
            SELECT v.*, p.id as patient_id, p.first_name, p.father_name, p.last_name, p.mobile, p.phone
            FROM patient_visits v
            JOIN patients p ON v.patient_id = p.id
            WHERE v.id = ?
        ");
        $stmt->execute([$visit_id]);
        $visit = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$visit) {
            throw new Exception("الزيارة غير موجودة");
        }
        
        // جلب الإجراءات التي تحتاج متابعة في هذه الزيارة
        $stmt = $pdo->prepare("
            SELECT 
                vp.*,
                s.id as service_id,
                s.service_name_ar,
                s.followup_days,
                s.reminder_days,
                s.auto_schedule,
                s.followup_template,
                e.id as doctor_id,
                e.first_name as doctor_first_name,
                e.last_name as doctor_last_name
            FROM visit_procedures vp
            JOIN services s ON vp.service_id = s.id
            JOIN employees e ON vp.doctor_id = e.id
            WHERE vp.visit_id = ? 
                AND vp.requires_followup = 1
                AND vp.followup_appointment_id IS NULL
                AND s.auto_schedule = 1
        ");
        $stmt->execute([$visit_id]);
        $procedures = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        if (empty($procedures)) {
            $results['message'] = 'لا توجد إجراءات تحتاج متابعة تلقائية';
            return $results;
        }
        
        // تحديث الزيارة بأنها تحتوي على إجراءات متابعة
        $updateVisit = $pdo->prepare("
            UPDATE patient_visits 
            SET has_followup_procedures = 1, 
                followup_created_at = NOW() 
            WHERE id = ?
        ");
        $updateVisit->execute([$visit_id]);
        
        // إنشاء مواعيد متابعة لكل إجراء
        foreach ($procedures as $procedure) {
            try {
                // حساب تاريخ المتابعة
                $procedure_date = $procedure['procedure_date'] ?? date('Y-m-d');
                $followup_date = date('Y-m-d', strtotime("$procedure_date + {$procedure['followup_days']} days"));
                
                // إنشاء رقم موعد فريد
                $appointment_number = generateAppointmentNumber2($pdo);
                
                // وقت افتراضي (10:00 صباحاً)
                $followup_time = '10:00:00';
                
                // إدخال الموعد
                $stmt = $pdo->prepare("
                    INSERT INTO appointments (
                        appointment_number, patient_id, doctor_id, department_id,
                        service_id, appointment_date, appointment_time,
                        appointment_datetime, duration, status,
                        appointment_type, booking_source, source_type, source_id,
                        notes, created_by, created_at
                    ) VALUES (
                        ?, ?, ?, ?,
                        ?, ?, ?,
                        ?, ?, ?,
                        ?, 'APP', ?, ?,
                        ?, ?, NOW()
                    )
                ");
                
                $duration = ($procedure['procedure_duration'] ?? 30) + ($procedure['recovery_interval'] ?? 5);
                
                $result = $stmt->execute([
                    $appointment_number,
                    $visit['patient_id'],
                    $procedure['doctor_id'],
                    $visit['department_id'],
                    $procedure['service_id'],
                    $followup_date,
                    $followup_time,
                    "$followup_date $followup_time",
                    $duration,
                    'SCHEDULED',
                    'FOLLOW_UP',
                    'PROCEDURE_FOLLOWUP',
                    $procedure['id'],
                    "موعد متابعة تلقائي للإجراء: {$procedure['service_name_ar']}",
                    $_SESSION['user_id']
                ]);
                
                if ($result) {
                    $appointment_id = $pdo->lastInsertId();
                    
                    // تحديث الإجراء بربط الموعد
                    $updateProc = $pdo->prepare("
                        UPDATE visit_procedures 
                        SET followup_appointment_id = ? 
                        WHERE id = ?
                    ");
                    $updateProc->execute([$appointment_id, $procedure['id']]);
                    
                    // جدولة إشعار للمريض
                    scheduleFollowupNotification($pdo, $procedure, $visit, $followup_date);
                    
                    // إضافة إشعار للطبيب
                    addDoctorFollowupNotification($pdo, $procedure, $appointment_id, $visit);
                    
                    $results['success']++;
                    $results['appointments'][] = [
                        'procedure_id' => $procedure['id'],
                        'service_name' => $procedure['service_name_ar'],
                        'appointment_id' => $appointment_id,
                        'appointment_number' => $appointment_number,
                        'followup_date' => $followup_date
                    ];
                } else {
                    $results['failed']++;
                    $results['errors'][] = "فشل في إنشاء موعد للإجراء: {$procedure['service_name_ar']}";
                }
                
            } catch (Exception $e) {
                $results['failed']++;
                $results['errors'][] = "خطأ في الإجراء {$procedure['service_name_ar']}";
                error_log("Error creating followup appointment: " . $e->getMessage());
            }
        }
        
        return $results;
        
    } catch (Exception $e) {
        error_log("Error in createFollowupAppointmentsFromVisit: " . $e->getMessage());
        $results['errors'][] = 'System error';
        return $results;
    }
}

/**
 * جدولة إشعار متابعة للمريض
 */
function scheduleFollowupNotification($pdo, $procedure, $visit, $followup_date) {
    try {
        // جلب قالب الرسالة من الخدمة أو استخدام القالب الافتراضي
        $template = $procedure['followup_template'];
        if (empty($template)) {
            $template = "مركز بي للتجميل و طب الاسنان:\n\n";
            $template .= "عزيزي/عزيزتي {patient_name},\n";
            $template .= "نذكركم بموعد المتابعة الخاص بكم بعد إجراء {service_name}.\n";
            $template .= "تاريخ الموعد المقترح: {followup_date}\n";
            $template .= "الطبيب المعالج: د. {doctor_name}\n\n";
            $template .= "يرجى التواصل معنا لتأكيد الموعد.\n";
            $template .= "للاستفسار: {clinic_phone}\n";
            $template .= "مع تمنياتنا لكم بدوام الصحة والعافية.";
        }
        
        // استبدال المتغيرات
        $message = str_replace(
            ['{patient_name}', '{service_name}', '{followup_date}', '{doctor_name}', '{clinic_phone}'],
            [
                $visit['first_name'] . ' ' . ($visit['father_name'] ?? '') . ' ' . $visit['last_name'],
                $procedure['service_name_ar'],
                formatDate($followup_date),
                $procedure['doctor_first_name'] . ' ' . $procedure['doctor_last_name'],
                getClinicPhone($pdo)
            ],
            $template
        );
        
        // إضافة إشعار في جدول followup_notifications
        $stmt = $pdo->prepare("
            INSERT INTO followup_notifications (
                procedure_id, patient_id, notification_type,
                message, recipient_phone, status, created_at
            ) VALUES (
                ?, ?, 'FOLLOWUP_REMINDER',
                ?, ?, 'PENDING', NOW()
            )
        ");
        
        $phone = !empty($visit['mobile']) ? $visit['mobile'] : $visit['phone'];
        $stmt->execute([
            $procedure['id'],
            $visit['patient_id'],
            $message,
            $phone
        ]);
        
    } catch (Exception $e) {
        error_log("Error scheduling followup notification: " . $e->getMessage());
    }
}

/**
 * إضافة إشعار للطبيب حول موعد المتابعة
 */
function addDoctorFollowupNotification($pdo, $procedure, $appointment_id, $visit) {
    try {
        $stmt = $pdo->prepare("
            INSERT INTO doctor_notifications (
                doctor_id, appointment_id, notification_type,
                title, message, created_at
            ) VALUES (
                ?, ?, 'FOLLOWUP_SCHEDULED',
                ?, ?, NOW()
            )
        ");
        
        $title = "موعد متابعة تلقائي";
        $message = "تم إنشاء موعد متابعة تلقائي للمريض {$visit['first_name']} " . ($visit['father_name'] ?? '') . " {$visit['last_name']} ";
        $message .= "بعد إجراء {$procedure['service_name_ar']}";
        
        $stmt->execute([
            $procedure['doctor_id'],
            $appointment_id,
            $title,
            $message
        ]);
        
    } catch (Exception $e) {
        error_log("Error adding doctor notification: " . $e->getMessage());
    }
}

/**
 * جلب رقم هاتف العيادة من الإعدادات
 */
function getClinicPhone($pdo) {
    try {
        $stmt = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'clinic_phone'");
        $stmt->execute();
        $result = $stmt->fetch(PDO::FETCH_ASSOC);
        return $result ? $result['setting_value'] : '0968886206';
    } catch (Exception $e) {
        return '0968886206';
    }
}

/**
 * إنشاء رقم موعد فريد
 */
function generateAppointmentNumber2($pdo) {
    $year = date('Y');
    $stmt = $pdo->prepare("SELECT COUNT(*) as count FROM appointments WHERE appointment_number LIKE 'APP-{$year}-%'");
    $stmt->execute();
    $result = $stmt->fetch(PDO::FETCH_ASSOC);
    $next_number = str_pad(($result['count'] ?? 0) + 1, 4, '0', STR_PAD_LEFT);
    return "APP-{$year}-{$next_number}";
}

/**
 * جلب إجراءات الزيارة التي تحتاج متابعة
 */
function getVisitFollowupProcedures($pdo, $visit_id) {
    try {
        $stmt = $pdo->prepare("
            SELECT 
                vp.*,
                s.service_name_ar,
                s.followup_days,
                s.reminder_days,
                s.auto_schedule,
                s.followup_template,
                e.first_name as doctor_first_name,
                e.last_name as doctor_last_name,
                a.appointment_number as followup_appointment_number,
                a.appointment_date as followup_date,
                a.status as appointment_status
            FROM visit_procedures vp
            JOIN services s ON vp.service_id = s.id
            JOIN employees e ON vp.doctor_id = e.id
            LEFT JOIN appointments a ON vp.followup_appointment_id = a.id
            WHERE vp.visit_id = ? 
                AND vp.requires_followup = 1
            ORDER BY vp.procedure_date DESC
        ");
        $stmt->execute([$visit_id]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        error_log("Error getting visit followup procedures: " . $e->getMessage());
        return [];
    }
}

/**
 * معالجة إجراءات الزيارة بعد الإضافة - إنشاء المواعيد التلقائية
 */
function processVisitProceduresAfterAdd($pdo, $visit_id) {
    // إنشاء مواعيد متابعة تلقائية
    $results = createFollowupAppointmentsFromVisit($pdo, $visit_id);
    
    // تحديث الزيارة بأنه تمت المعالجة
    $stmt = $pdo->prepare("
        UPDATE patient_visits 
        SET followup_processed = 1 
        WHERE id = ?
    ");
    $stmt->execute([$visit_id]);
    
    return $results;
}

// ============================================
// دالة البحث عن الأسماء المكررة
// ============================================
if (isset($_GET['action']) && $_GET['action'] === 'check_duplicates') {
    header('Content-Type: application/json; charset=utf-8');
    
    $firstName = trim($_GET['first_name'] ?? '');
    $lastName = trim($_GET['last_name'] ?? '');
    $searchTerm = trim($firstName . ' ' . $lastName);
    
    if (empty($searchTerm)) {
        echo json_encode(['duplicates' => []]);
        exit;
    }
    
    try {
        $nameSearch = buildWordSearchConditions($searchTerm, ['first_name', 'last_name'], 'pos');
        
        $sql = "SELECT id, first_name, father_name, last_name, phone, mobile 
                FROM patients 
                WHERE {$nameSearch['conditions']} 
                LIMIT 10";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute($nameSearch['params']);
        $duplicates = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        echo json_encode(['duplicates' => $duplicates]);
    } catch (Exception $e) {
        echo json_encode(['duplicates' => [], 'error' => $e->getMessage()]);
    }
    exit;
}

?>

<?php require_once '../../includes/header.php';
    // عرض رسائل النظام
    if (isset($_SESSION['message'])) {
        $message = $_SESSION['message'];
        if (is_array($message)) {
            $alertClass = $message['type'] === 'success' ? 'alert-success' : 'alert-danger';
            $msgText = $message['text'];
            $msgIcon = $message['type'] === 'success' ? 'check-circle-fill' : 'exclamation-triangle-fill';
        } else {
            $alertClass = 'alert-info';
            $msgText = $message;
            $msgIcon = 'info-circle-fill';
        }
        echo "<div class='alert {$alertClass} alert-dismissible fade show' role='alert'>
                <i class='bi bi-{$msgIcon} me-2'></i>
                {$msgText}
                <button type='button' class='btn-close' data-bs-dismiss='alert'></button>
              </div>";
        unset($_SESSION['message']);
    }
    
    // عرض الصفحة المطلوبة
    switch ($action) {
        case 'add':
            require_once 'templates/patient_add.php';
            break;
        case 'edit':
            require_once 'templates/patient_edit.php';
            break;
        case 'view':
            require_once 'templates/patient_view.php';
            break;
        default:
            require_once 'templates/patient_list.php';
            break;
    }
    ?>


<!-- مودال الإجراءات الجماعية -->
<div class="modal fade" id="bulkActionModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header" style="background:var(--primary);color:white;">
                <h5 class="modal-title"><i class="bi bi-list-check me-2"></i>إجراءات جماعية</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <form action="patients.php?action=bulk_action" method="POST">
                <div class="modal-body">
                    <div id="selectedPatientsList"></div>
                    <div id="selectedIdsContainer"></div>
                    <div class="mb-3 mt-3">
                        <label class="form-label">اختر الإجراء</label>
                        <select name="bulk_action" class="form-select" required>
                            <option value="">-- اختر --</option>
                            <option value="activate">تفعيل المرضى</option>
                            <option value="deactivate">إيقاف المرضى</option>
                            <option value="block">حظر المرضى</option>
                        </select>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                    <button type="submit" class="btn btn-primary">تنفيذ الإجراء</button>
                </div>
            </form>
        </div>
    </div>
</div>



<script>
// تهيئة Select2
$(document).ready(function() {
    $('.select2').select2({
        theme: 'bootstrap-5',
        language: 'ar',
        dir: 'rtl',
        width: '100%'
    });
});

// دوال مساعدة
function formatDate(dateString) {
    if (!dateString) return '---';
    const date = new Date(dateString);
    return date.toLocaleDateString('ar-EG');
}

function formatCurrency(amount) {
    return parseFloat(amount).toFixed(2) + ' ر.س';
}

function exportPatients(format) {
    const search = document.getElementById('searchInput')?.value || '';
    const status = document.getElementById('statusFilter')?.value || '';
    window.location.href = `patients.php?action=export&format=${format}&search=${encodeURIComponent(search)}&status=${encodeURIComponent(status)}`;
}

function printPage() {
    window.print();
}

let selectedPatients = [];

function updateSelectedCount() {
    const checkboxes = document.querySelectorAll('.patient-select:checked');
    selectedPatients = Array.from(checkboxes).map(cb => ({
        id: cb.value,
        name: cb.dataset.name
    }));
    
    const badge = document.getElementById('selectedCountBadge');
    if (selectedPatients.length > 0 && badge) {
        badge.textContent = selectedPatients.length;
        badge.style.display = 'inline-block';
    } else if (badge) {
        badge.style.display = 'none';
    }
}

function toggleSelectAll(source) {
    const checkboxes = document.querySelectorAll('.patient-select');
    checkboxes.forEach(checkbox => {
        checkbox.checked = source.checked;
    });
    updateSelectedCount();
}

function openBulkActionModal() {
    if (selectedPatients.length === 0) {
        Swal.fire({
            title: 'تنبيه',
            text: 'الرجاء اختيار مرضى أولاً',
            icon: 'warning',
            confirmButtonText: 'حسناً'
        });
        return;
    }
    
    const listContainer = document.getElementById('selectedPatientsList');
    const container = document.getElementById('selectedIdsContainer');
    
    let html = '<div class="alert alert-info"><strong>المرضى المختارون (' + selectedPatients.length + '):</strong><ul class="mb-0 mt-2">';
    selectedPatients.forEach(p => {
        html += `<li>${p.name}</li>`;
        const input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'selected_ids[]';
        input.value = p.id;
        container.appendChild(input);
    });
    html += '</ul></div>';
    listContainer.innerHTML = html;
    
    const modal = new bootstrap.Modal(document.getElementById('bulkActionModal'));
    modal.show();
}

function postAction(patientId, action, extraData) {
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = 'patients.php?action=' + action + '&id=' + patientId;
    const csrfInput = document.createElement('input');
    csrfInput.type = 'hidden';
    csrfInput.name = 'csrf_token';
    csrfInput.value = document.querySelector('input[name="csrf_token"]')?.value || '';
    form.appendChild(csrfInput);
    const idInput = document.createElement('input');
    idInput.type = 'hidden';
    idInput.name = 'id';
    idInput.value = patientId;
    form.appendChild(idInput);
    if (extraData) {
        for (let key in extraData) {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = key;
            input.value = extraData[key];
            form.appendChild(input);
        }
    }
    document.body.appendChild(form);
    form.submit();
}

function confirmDelete(patientId, patientName) {
    Swal.fire({
        title: 'تأكيد الحذف',
        html: `هل أنت متأكد من حذف المريض <strong>${patientName}</strong>؟<br><span class="text-danger">لا يمكن استعادة البيانات بعد الحذف!</span>`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        cancelButtonColor: '#3085d6',
        confirmButtonText: 'نعم، احذف',
        cancelButtonText: 'إلغاء'
    }).then((result) => {
        if (result.isConfirmed) {
            postAction(patientId, 'delete');
        }
    });
}

function confirmStatusChange(patientId, patientName, action) {
    const titles = {
        'activate': { title: 'تفعيل المريض', text: `هل أنت متأكد من تفعيل المريض ${patientName}؟`, color: '#28a745' },
        'deactivate': { title: 'إيقاف المريض', text: `هل أنت متأكد من إيقاف المريض ${patientName}؟`, color: '#ffc107' },
        'block': { title: 'حظر المريض', text: `هل أنت متأكد من حظر المريض ${patientName}؟`, color: '#dc3545' }
    };
    
    const t = titles[action];
    if (!t) return;
    
    Swal.fire({
        title: t.title,
        text: t.text,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: t.color,
        cancelButtonColor: '#6c757d',
        confirmButtonText: 'نعم، تأكيد',
        cancelButtonText: 'إلغاء'
    }).then((result) => {
        if (result.isConfirmed) {
            postAction(patientId, action);
        }
    });
}

let searchTimeout;
function handleSearch() {
    clearTimeout(searchTimeout);
    searchTimeout = setTimeout(() => {
        const form = document.getElementById('searchForm');
        if (form) form.submit();
    }, 500);
}

function toggleInsuranceFields() {
    const provider = document.getElementById('insurance_provider');
    const insuranceSection = document.getElementById('insurance_section');
    
    if (provider && insuranceSection) {
        if (provider.value && provider.value.trim() !== '') {
            insuranceSection.style.display = 'block';
        } else {
            insuranceSection.style.display = 'none';
            const insuranceNumber = document.getElementById('insurance_number');
            if (insuranceNumber) insuranceNumber.value = '';
        }
    }
}

// التحقق من صحة النموذج
document.querySelectorAll('form').forEach(form => {
    form.addEventListener('submit', function(e) {
        const requiredFields = this.querySelectorAll('[required]');
        let isValid = true;
        
        requiredFields.forEach(field => {
            if (!field.value.trim()) {
                field.classList.add('is-invalid');
                isValid = false;
            } else {
                field.classList.remove('is-invalid');
            }
        });
        
        if (!isValid) {
            e.preventDefault();
            Swal.fire({
                title: 'خطأ في التحقق',
                text: 'الرجاء ملء جميع الحقول المطلوبة',
                icon: 'error',
                confirmButtonText: 'حسناً'
            });
        }
    });
});

// تهيئة التلميحات
document.addEventListener('DOMContentLoaded', function() {
    toggleInsuranceFields();
    
    const tooltipTriggerList = [].slice.call(document.querySelectorAll('[data-bs-toggle="tooltip"]'));
    tooltipTriggerList.map(function(tooltipTriggerEl) {
        return new bootstrap.Tooltip(tooltipTriggerEl);
    });
});

/**
 * الحصول على رسالة الترحيب حسب الوقت من اليوم
 */
function getWelcomeMessageByTime($clinicName) {
    $hour = date('H');
    
    if ($hour >= 5 && $hour < 12) {
        $timeGreeting = "صباح الخير ☀️";
        $dayGreeting = "نتمنى لك يوم سعيد ومشرق";
    } elseif ($hour >= 12 && $hour < 17) {
        $timeGreeting = "مساء الخير 🌤️";
        $dayGreeting = "نتمنى لك مساء مليء بالراحة والسعادة";
    } elseif ($hour >= 17 && $hour < 21) {
        $timeGreeting = "مساء الخير 🌙";
        $dayGreeting = "نتمنى لك أمسية هانئة";
    } else {
        $timeGreeting = "مساء الخير 🌟";
        $dayGreeting = "نتمنى لك ليلة سعيدة وراحة تامة";
    }
    
    return "*$clinicName*\n\n$timeGreeting،\n$dayGreeting 🏥💙";
}

/**
 * تنسيق رقم الهاتف للواتساب
 */
function formatPhoneForWhatsapp($phone) {
    if (empty($phone)) return null;
    // إزالة أي أحرف غير رقمية
    $phone = preg_replace('/[^0-9]/', '', $phone);
    // إذا كان الرقم يبدأ بـ 0 وحذفه وإضافة 966 (للسعودية)
    if (strlen($phone) == 10 && substr($phone, 0, 1) == '0') {
        $phone = '966' . substr($phone, 1);
    } elseif (strlen($phone) == 9) {
        $phone = '966' . $phone;
    } elseif (strlen($phone) == 12 && substr($phone, 0, 3) == '966') {
        // الرقم صحيح بالفعل
        $phone = $phone;
    } elseif (strlen($phone) == 10 && substr($phone, 0, 2) == '05') {
        $phone = '966' . substr($phone, 1);
}
}

/**
 * تعديل دفعة تحت الحساب
 */
function formatPhoneForDisplay($phone) {
    if (empty($phone)) return '---';
    $phone = preg_replace('/[^0-9]/', '', $phone);
    if (strlen($phone) == 12 && substr($phone, 0, 3) == '966') {
        return '0' . substr($phone, 3);
    }
    return $phone;
}

</script>

<?php include '../../includes/footer.php'; ?>
</body>
</html>