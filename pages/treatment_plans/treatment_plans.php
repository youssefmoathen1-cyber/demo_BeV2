<?php
/**
 * صفحة إدارة الخطط العلاجية — ClinicFlow
 * 
 * تسمح بإنشاء وتعديل وعرض الخطط العلاجية الشاملة
 * مع دعم الإحالات بين الأطباء والمتابعات
 */

define('ACCESS_ALLOWED', true);
require_once '../../config/config.php';
require_once APP_ROOT . '/includes/treatment_plans_helper.php';

// التحقق من الصلاحيات
if (!hasPermission('treatment_plans', 'allow_view')) {
    showMessage('error', 'ليس لديك صلاحية لعرض الخطط العلاجية');
    exit;
}

$action = $_GET['action'] ?? 'list';
$planId = (int)($_GET['id'] ?? 0);
$patientId = (int)($_GET['patient_id'] ?? 0);

// ============ الإجراءات ============

if ($_POST && !empty($_POST['csrf_token'])) {
    if ($_POST['csrf_token'] !== ($_SESSION['csrf_token'] ?? '')) {
        echo json_encode(['success' => false, 'message' => 'CSRF token mismatch']);
        exit;
    }

    if ($action === 'create') {
        // إنشاء خطة جديدة
        $patient_id = (int)($_POST['patient_id'] ?? 0);
        $doctor_id = (int)($_SESSION['employee_id'] ?? 0);
        $department = $_POST['department'] ?? '';
        $assessment = $_POST['clinical_assessment'] ?? '';
        
        $planId = createTreatmentPlan($pdo, $patient_id, $doctor_id, $department, $assessment, [
            'status' => $_POST['status'] ?? 'DRAFT',
            'priority' => $_POST['priority'] ?? 'MEDIUM',
            'expected_completion_date' => $_POST['expected_completion_date'] ?? null,
            'global_standards_applied' => $_POST['global_standards_applied'] ?? null,
            'total_estimated_cost' => $_POST['total_estimated_cost'] ?? null,
            'notes' => $_POST['notes'] ?? null
        ]);

        if ($planId) {
            echo json_encode(['success' => true, 'message' => 'تم إنشاء الخطة العلاجية', 'plan_id' => $planId]);
        } else {
            echo json_encode(['success' => false, 'message' => 'خطأ في إنشاء الخطة']);
        }
        exit;
    }

    if ($action === 'add_phase') {
        // إضافة مرحلة
        $plan_id = (int)($_POST['treatment_plan_id'] ?? 0);
        $phaseId = addTreatmentPhase($pdo, $plan_id, [
            'phase_number' => (int)($_POST['phase_number'] ?? 1),
            'phase_title' => $_POST['phase_title'] ?? '',
            'assigned_doctor_id' => $_POST['assigned_doctor_id'] ?? null,
            'phase_description' => $_POST['phase_description'] ?? null,
            'priority' => (int)($_POST['priority'] ?? 1),
            'planned_start_date' => $_POST['planned_start_date'] ?? null,
            'planned_end_date' => $_POST['planned_end_date'] ?? null,
            'procedure_items' => $_POST['procedure_items'] ?? null,
            'estimated_cost' => $_POST['estimated_cost'] ?? null,
            'notes' => $_POST['notes'] ?? null
        ]);

        if ($phaseId) {
            echo json_encode(['success' => true, 'message' => 'تمت إضافة المرحلة', 'phase_id' => $phaseId]);
        } else {
            echo json_encode(['success' => false, 'message' => 'خطأ في إضافة المرحلة']);
        }
        exit;
    }

    if ($action === 'create_referral') {
        // إنشاء إحالة طبية
        $plan_id = (int)($_POST['treatment_plan_id'] ?? 0);
        $patient_id = (int)($_POST['patient_id'] ?? 0);
        $from_doctor = (int)($_SESSION['employee_id'] ?? 0);
        $to_doctor = (int)($_POST['referral_to_doctor_id'] ?? 0);

        $referralId = createTreatmentReferral($pdo, $plan_id, $patient_id, $from_doctor, $to_doctor, [
            'treatment_phase_id' => $_POST['treatment_phase_id'] ?? null,
            'referral_from_department' => $_POST['referral_from_department'] ?? null,
            'referral_to_department' => $_POST['referral_to_department'] ?? null,
            'reason' => $_POST['reason'] ?? null,
            'priority' => $_POST['priority'] ?? 'ROUTINE',
            'referral_notes' => $_POST['referral_notes'] ?? null,
            'followup_required' => isset($_POST['followup_required']),
            'followup_plan' => $_POST['followup_plan'] ?? null,
            'expected_appointment_date' => $_POST['expected_appointment_date'] ?? null
        ]);

        if ($referralId) {
            echo json_encode(['success' => true, 'message' => 'تمت الإحالة بنجاح', 'referral_id' => $referralId]);
        } else {
            echo json_encode(['success' => false, 'message' => 'خطأ في إنشاء الإحالة']);
        }
        exit;
    }

    if ($action === 'accept_referral') {
        // قبول الإحالة
        $referral_id = (int)($_POST['referral_id'] ?? 0);
        $notes = $_POST['notes'] ?? '';

        if (acceptReferral($pdo, $referral_id, $notes)) {
            echo json_encode(['success' => true, 'message' => 'تم قبول الإحالة']);
        } else {
            echo json_encode(['success' => false, 'message' => 'خطأ في قبول الإحالة']);
        }
        exit;
    }

    if ($action === 'complete_referral') {
        // إتمام الإحالة
        $referral_id = (int)($_POST['referral_id'] ?? 0);
        $notes = $_POST['notes'] ?? '';
        $create_appointment = isset($_POST['create_appointment']);

        if (completeReferral($pdo, $referral_id, $notes, $create_appointment)) {
            echo json_encode(['success' => true, 'message' => 'تم إتمام الإحالة']);
        } else {
            echo json_encode(['success' => false, 'message' => 'خطأ في إتمام الإحالة']);
        }
        exit;
    }

    if ($action === 'update_phase_status') {
        // تحديث حالة المرحلة
        $phase_id = (int)($_POST['phase_id'] ?? 0);
        $status = $_POST['status'] ?? '';

        if (updatePhaseStatus($pdo, $phase_id, $status)) {
            echo json_encode(['success' => true, 'message' => 'تم تحديث حالة المرحلة']);
        } else {
            echo json_encode(['success' => false, 'message' => 'خطأ في تحديث الحالة']);
        }
        exit;
    }
}

// ============ العرض ============
?>
<!DOCTYPE html>
<html dir="rtl" lang="ar">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>إدارة الخطط العلاجية — <?php echo htmlspecialchars(getClinicDisplayName()); ?></title>
    <?php include APP_ROOT . '/includes/header.php'; ?>
    <style>
        .treatment-plan-card {
            border-right: 4px solid var(--primary);
            transition: all 0.3s ease;
        }
        .treatment-plan-card:hover {
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.1);
            transform: translateY(-2px);
        }
        .phase-timeline {
            position: relative;
            padding: 20px 0;
        }
        .phase-timeline::before {
            content: '';
            position: absolute;
            left: 30px;
            top: 0;
            bottom: 0;
            width: 2px;
            background: linear-gradient(180deg, var(--primary) 0%, var(--success) 100%);
        }
        .phase-item {
            position: relative;
            margin-bottom: 30px;
            padding-right: 80px;
        }
        .phase-item::before {
            content: '';
            position: absolute;
            right: 15px;
            top: 8px;
            width: 30px;
            height: 30px;
            border-radius: 50%;
            background: var(--primary);
            border: 3px solid white;
        }
        .phase-item.completed::before {
            background: var(--success);
        }
        .referral-alert {
            border-right: 4px solid var(--warning);
            background: rgba(255, 193, 7, 0.05);
        }
    </style>
</head>
<body>
    <?php include_once APP_ROOT . '/includes/sidebar.php'; ?>
    
    <div class="content-wrapper">
        <?php include APP_ROOT . '/includes/topbar.php'; ?>
        
        <main class="content-container">
            <div class="container-fluid py-4">
                <div class="row mb-4">
                    <div class="col-md-6">
                        <h2><i class="bi bi-clipboard2-pulse me-2"></i>إدارة الخطط العلاجية</h2>
                        <p class="text-muted">إنشاء وإدارة الخطط العلاجية الشاملة لمرضاك</p>
                    </div>
                    <div class="col-md-6 text-md-end">
                        <button class="btn btn-primary" onclick="openCreatePlanModal()">
                            <i class="bi bi-plus-lg me-2"></i>خطة جديدة
                        </button>
                    </div>
                </div>

                <!-- محتوى الصفحة سيتم بناؤه ديناميكياً -->
                <div id="content-area"></div>
            </div>
        </main>
    </div>

    <?php include APP_ROOT . '/includes/footer.php'; ?>

    <script>
        const BASE_URL = '<?php echo BASE_URL; ?>';
        const PATIENT_ID = <?php echo $patientId; ?>;
        const PLAN_ID = <?php echo $planId; ?>;

        function openCreatePlanModal() {
            // سيتم تطويره
            alert('هذه الميزة قيد التطوير');
        }

        function viewTreatmentPlanDetails(planId) {
            window.location.href = `?action=view&id=${planId}`;
        }

        function editTreatmentPlan(planId) {
            window.location.href = `?action=edit&id=${planId}`;
        }

        function openCreateReferralModal() {
            // سيتم تطويره
            alert('هذه الميزة قيد التطوير');
        }

        function viewReferralDetails(referralId) {
            // سيتم تطويره
            alert('هذه الميزة قيد التطوير');
        }
    </script>
</body>
</html>
