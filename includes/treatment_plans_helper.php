<?php
/**
 * Helper Functions - Treatment Plans Management
 * ============================================
 * دوال مساعدة لإدارة الخطط العلاجية الشاملة
 */

/**
 * إنشاء خطة علاجية جديدة
 */
function createTreatmentPlan($pdo, $patient_id, $doctor_id, $department, $assessment, $data = []) {
    try {
        $sql = "INSERT INTO treatment_plans (
            patient_id, created_by_doctor_id, department, plan_date, 
            clinical_assessment, status, priority, expected_completion_date,
            global_standards_applied, total_estimated_cost, notes
        ) VALUES (?, ?, ?, NOW(), ?, ?, ?, ?, ?, ?, ?)";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            $patient_id,
            $doctor_id,
            $department,
            $assessment,
            $data['status'] ?? 'DRAFT',
            $data['priority'] ?? 'MEDIUM',
            $data['expected_completion_date'] ?? null,
            $data['global_standards_applied'] ?? null,
            $data['total_estimated_cost'] ?? null,
            $data['notes'] ?? null
        ]);
        
        return $pdo->lastInsertId();
    } catch (Exception $e) {
        error_log("Error creating treatment plan: " . $e->getMessage());
        return null;
    }
}

/**
 * الحصول على خطة علاجية
 */
function getTreatmentPlan($pdo, $plan_id) {
    try {
        $sql = "
        SELECT tp.*,
               e.first_name as doctor_first_name,
               e.last_name as doctor_last_name,
               p.first_name as patient_first_name,
               p.last_name as patient_last_name,
               p.patient_number
        FROM treatment_plans tp
        LEFT JOIN employees e ON tp.created_by_doctor_id = e.id
        LEFT JOIN patients p ON tp.patient_id = p.id
        WHERE tp.id = ? AND tp.deleted_at IS NULL
        ";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$plan_id]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        error_log("Error fetching treatment plan: " . $e->getMessage());
        return null;
    }
}

/**
 * الحصول على خطط المريض
 */
function getPatientTreatmentPlans($pdo, $patient_id, $limit = 20) {
    try {
        $sql = "
        SELECT tp.*,
               e.first_name as doctor_first_name,
               e.last_name as doctor_last_name,
               COUNT(DISTINCT tpp.id) as phases_count,
               COUNT(DISTINCT tr.id) as referrals_count
        FROM treatment_plans tp
        LEFT JOIN employees e ON tp.created_by_doctor_id = e.id
        LEFT JOIN treatment_plan_phases tpp ON tp.id = tpp.treatment_plan_id
        LEFT JOIN treatment_referrals tr ON tp.id = tr.treatment_plan_id
        WHERE tp.patient_id = ? AND tp.deleted_at IS NULL
        GROUP BY tp.id
        ORDER BY tp.plan_date DESC
        LIMIT ?
        ";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$patient_id, $limit]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        error_log("Error fetching patient treatment plans: " . $e->getMessage());
        return [];
    }
}

/**
 * إضافة مرحلة إلى الخطة العلاجية
 */
function addTreatmentPhase($pdo, $plan_id, $phase_data) {
    try {
        $sql = "INSERT INTO treatment_plan_phases (
            treatment_plan_id, phase_number, phase_title, assigned_doctor_id,
            phase_description, priority, status, planned_start_date, 
            planned_end_date, procedure_items, estimated_cost, notes
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            $plan_id,
            $phase_data['phase_number'] ?? 1,
            $phase_data['phase_title'],
            $phase_data['assigned_doctor_id'] ?? null,
            $phase_data['phase_description'] ?? null,
            $phase_data['priority'] ?? 1,
            $phase_data['status'] ?? 'PENDING',
            $phase_data['planned_start_date'] ?? null,
            $phase_data['planned_end_date'] ?? null,
            $phase_data['procedure_items'] ?? null,
            $phase_data['estimated_cost'] ?? null,
            $phase_data['notes'] ?? null
        ]);
        
        return $pdo->lastInsertId();
    } catch (Exception $e) {
        error_log("Error adding treatment phase: " . $e->getMessage());
        return null;
    }
}

/**
 * الحصول على مراحل الخطة العلاجية
 */
function getTreatmentPhases($pdo, $plan_id, $includeCompleted = true) {
    try {
        $sql = "
        SELECT tpp.*,
               e.first_name as doctor_first_name,
               e.last_name as doctor_last_name,
               COUNT(DISTINCT tr.id) as referrals_count
        FROM treatment_plan_phases tpp
        LEFT JOIN employees e ON tpp.assigned_doctor_id = e.id
        LEFT JOIN treatment_referrals tr ON tpp.id = tr.treatment_phase_id
        WHERE tpp.treatment_plan_id = ? AND tpp.deleted_at IS NULL
        ";
        
        if (!$includeCompleted) {
            $sql .= " AND tpp.status != 'SKIPPED'";
        }
        
        $sql .= " ORDER BY tpp.phase_number ASC";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$plan_id]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        error_log("Error fetching treatment phases: " . $e->getMessage());
        return [];
    }
}

/**
 * إحالة المريض إلى طبيب آخر وفقاً للخطة
 */
function createTreatmentReferral($pdo, $plan_id, $patient_id, $from_doctor_id, $to_doctor_id, $referral_data) {
    try {
        $sql = "INSERT INTO treatment_referrals (
            treatment_plan_id, treatment_phase_id, patient_id,
            referral_from_doctor_id, referral_from_department,
            referral_to_doctor_id, referral_to_department,
            referral_date, reason, priority, status, referral_notes,
            followup_required, followup_plan, expected_appointment_date
        ) VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?, ?, ?, ?, ?)";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            $plan_id,
            $referral_data['treatment_phase_id'] ?? null,
            $patient_id,
            $from_doctor_id,
            $referral_data['referral_from_department'] ?? null,
            $to_doctor_id,
            $referral_data['referral_to_department'] ?? null,
            $referral_data['reason'] ?? null,
            $referral_data['priority'] ?? 'ROUTINE',
            $referral_data['status'] ?? 'PENDING',
            $referral_data['referral_notes'] ?? null,
            $referral_data['followup_required'] ?? true,
            $referral_data['followup_plan'] ?? null,
            $referral_data['expected_appointment_date'] ?? null
        ]);
        
        return $pdo->lastInsertId();
    } catch (Exception $e) {
        error_log("Error creating referral: " . $e->getMessage());
        return null;
    }
}

/**
 * الحصول على الإحالات الطبية للمريض
 */
function getPatientReferrals($pdo, $patient_id, $limit = 20) {
    try {
        $sql = "
        SELECT tr.*,
               d1.first_name as from_doctor_first_name,
               d1.last_name as from_doctor_last_name,
               d2.first_name as to_doctor_first_name,
               d2.last_name as to_doctor_last_name,
               tp.plan_date,
               tp.department
        FROM treatment_referrals tr
        LEFT JOIN employees d1 ON tr.referral_from_doctor_id = d1.id
        LEFT JOIN employees d2 ON tr.referral_to_doctor_id = d2.id
        LEFT JOIN treatment_plans tp ON tr.treatment_plan_id = tp.id
        WHERE tr.patient_id = ? AND tr.delete_at IS NULL
        ORDER BY tr.referral_date DESC
        LIMIT ?
        ";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$patient_id, $limit]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        error_log("Error fetching referrals: " . $e->getMessage());
        return [];
    }
}

/**
 * قبول الإحالة من قبل الطبيب المستقبِل
 */
function acceptReferral($pdo, $referral_id, $notes = '') {
    try {
        $sql = "UPDATE treatment_referrals 
                SET status = 'ACCEPTED', referral_notes = CONCAT(COALESCE(referral_notes, ''), '\n[قبول] ', ?)
                WHERE id = ?";
        
        $stmt = $pdo->prepare($sql);
        return $stmt->execute([$notes, $referral_id]);
    } catch (Exception $e) {
        error_log("Error accepting referral: " . $e->getMessage());
        return false;
    }
}

/**
 * إرجاع المريض إلى الطبيب الأول بعد انتهاء المرحلة
 */
function completeReferral($pdo, $referral_id, $completion_notes = '', $create_followup_appointment = true) {
    try {
        $pdo->beginTransaction();
        
        // تحديث حالة الإحالة
        $sql = "UPDATE treatment_referrals 
                SET status = 'COMPLETED', referral_notes = CONCAT(COALESCE(referral_notes, ''), '\n[إتمام] ', ?)
                WHERE id = ?";
        
        $stmt = $pdo->prepare($sql);
        $stmt->execute([$completion_notes, $referral_id]);
        
        if ($create_followup_appointment) {
            // الحصول على بيانات الإحالة
            $ref = $pdo->query("SELECT * FROM treatment_referrals WHERE id = $referral_id")->fetch(PDO::FETCH_ASSOC);
            
            if ($ref && $ref['expected_appointment_date']) {
                // إنشاء موعد متابعة تلقائي
                // سيتم إضافة الموعد في جدول appointments
                // يمكن تخصيص هذا حسب احتياجاتك
            }
        }
        
        $pdo->commit();
        return true;
    } catch (Exception $e) {
        $pdo->rollBack();
        error_log("Error completing referral: " . $e->getMessage());
        return false;
    }
}

/**
 * تحديث حالة مرحلة الخطة
 */
function updatePhaseStatus($pdo, $phase_id, $new_status) {
    try {
        $validStatuses = ['PENDING', 'IN_PROGRESS', 'COMPLETED', 'SKIPPED'];
        if (!in_array($new_status, $validStatuses)) {
            return false;
        }
        
        $sql = "UPDATE treatment_plan_phases 
                SET status = ?";
        
        if ($new_status === 'IN_PROGRESS') {
            $sql .= ", actual_start_date = CURDATE()";
        } elseif ($new_status === 'COMPLETED') {
            $sql .= ", actual_end_date = CURDATE()";
        }
        
        $sql .= " WHERE id = ?";
        
        $stmt = $pdo->prepare($sql);
        return $stmt->execute([$new_status, $phase_id]);
    } catch (Exception $e) {
        error_log("Error updating phase status: " . $e->getMessage());
        return false;
    }
}

/**
 * حساب تقدم الخطة العلاجية
 */
function getTreatmentPlanProgress($pdo, $plan_id) {
    try {
        $phases = $pdo->query("
            SELECT status, COUNT(*) as count FROM treatment_plan_phases 
            WHERE treatment_plan_id = $plan_id AND deleted_at IS NULL 
            GROUP BY status
        ")->fetchAll(PDO::FETCH_ASSOC);
        
        $progress = [
            'total' => 0,
            'pending' => 0,
            'in_progress' => 0,
            'completed' => 0,
            'skipped' => 0,
            'percentage' => 0
        ];
        
        foreach ($phases as $phase) {
            $progress['total'] += $phase['count'];
            $progress[strtolower($phase['status'])] = $phase['count'];
        }
        
        if ($progress['total'] > 0) {
            $progress['percentage'] = round(($progress['completed'] / $progress['total']) * 100, 2);
        }
        
        return $progress;
    } catch (Exception $e) {
        error_log("Error calculating progress: " . $e->getMessage());
        return null;
    }
}

/**
 * الحصول على ملخص الخطة العلاجية
 */
function getTreatmentPlanSummary($pdo, $plan_id) {
    try {
        $plan = getTreatmentPlan($pdo, $plan_id);
        if (!$plan) return null;
        
        $phases = getTreatmentPhases($pdo, $plan_id);
        $referrals = $pdo->query("
            SELECT COUNT(*) FROM treatment_referrals 
            WHERE treatment_plan_id = $plan_id AND delete_at IS NULL
        ")->fetchColumn();
        
        $progress = getTreatmentPlanProgress($pdo, $plan_id);
        
        return [
            'plan' => $plan,
            'phases' => $phases,
            'phases_count' => count($phases),
            'referrals_count' => $referrals,
            'progress' => $progress
        ];
    } catch (Exception $e) {
        error_log("Error getting plan summary: " . $e->getMessage());
        return null;
    }
}
