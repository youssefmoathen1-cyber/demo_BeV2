<?php
// pages/patients/templates/patient_view.php
/**
 * صفحة عرض ملف المريض
 * تعرض جميع البيانات المرتبطة بالمريض من جميع الجداول
 */

// التحقق من وجود المريض
$patient = getPatientById($pdo, $patientId);

if (!$patient) {
    showMessage('error', 'المريض غير موجود');
    header('Location: ../patients.php');
    exit;
}

// تحديد صلاحية عرض كل بيانات المريض
$currentEmployeeId = null;
$canViewAllPatientData = true;
try {
    $userStmt = $pdo->prepare("
        SELECT u.employee_id, r.role_key
        FROM users u LEFT JOIN roles r ON u.role_id = r.id WHERE u.id = ?
    ");
    $userStmt->execute([$_SESSION['user_id']]);
    $userData = $userStmt->fetch(PDO::FETCH_ASSOC);
    if ($userData) {
        $currentEmployeeId = (int)($userData['employee_id'] ?? 0);
        $roleKey = strtolower($userData['role_key'] ?? '');
        // أدوار يُسمح لها رؤية جميع بيانات المريض (المحاسب، الاستقبال، الادمن، المدير العام)
        $adminRoles = ['admin', 'accountant', 'receptionist', 'super_admin', 'superadmin'];
        // Check if role contains admin or accountant (handles variations like 'super_admin', 'ACCOUNTANT', etc.)
        $isAdminRole = false;
        foreach ($adminRoles as $adminRole) {
            if (str_contains($roleKey, $adminRole)) {
                $isAdminRole = true;
                break;
            }
        }
        // Admin/accountant roles can view ALL financial data
        // Other roles (doctors, etc.) can only view their own patients' data
        if (!$isAdminRole) {
            $canViewAllPatientData = false;
        }
        // If no employee_id linked, restrict to no data (safety)
        if (!$currentEmployeeId && !$isAdminRole) {
            $canViewAllPatientData = false;
        }
    }
} catch (Exception $e) {
    error_log("Error checking user role for patient view: " . $e->getMessage());
    $canViewAllPatientData = false; // Default to restricted on error
}

// جلب جميع البيانات المرتبطة بالمريض (مع مراعاة الصلاحيات)
$stats = getPatientStats($pdo, $patientId, $currentEmployeeId, $canViewAllPatientData);
$appointments = getPatientAppointments($pdo, $patientId, 20, $currentEmployeeId, $canViewAllPatientData);
$visits = getPatientVisits($pdo, $patientId, 20, $currentEmployeeId, $canViewAllPatientData);
// patients.php يجلب القائمة الكاملة بالفعل؛ لا نستبدلها بنسخة محدودة بـ 20
if (empty($invoices)) {
    $invoices = getPatientInvoices($pdo, $patientId, 1000, $currentEmployeeId, $canViewAllPatientData);
}
$receivables = getPatientreceivables($pdo, $patientId, 20, $currentEmployeeId, $canViewAllPatientData);

// رصيد الدفعات المقدمة (تحت الحساب)
$patientCredits = [];
$creditBalance = 0;
if ($canViewAllPatientData || !$currentEmployeeId) {
    try {
        $stmt = $pdo->prepare("SELECT pc.*, r.receipt_number, r.advance_number, uc.full_name AS created_by_name, uu.full_name AS updated_by_name FROM patient_credits pc LEFT JOIN receivables r ON pc.source_receipt_id = r.id LEFT JOIN users uc ON pc.created_by = uc.id LEFT JOIN users uu ON pc.updated_by = uu.id WHERE pc.patient_id = ? AND pc.deleted_at IS NULL ORDER BY pc.created_at DESC");
        $stmt->execute([$patientId]);
        $patientCredits = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $creditBalance = 0;
        foreach ($patientCredits as $pc) {
            $creditBalance += (float)$pc['remaining_usd'];
        }
    } catch (Exception $e) {
        $patientCredits = [];
        $creditBalance = 0;
    }
}

// الدفعات النشطة (الرصيد المتبقي أكبر من صفر) — تُستخدم في التوزيع السريع
$patientCreditsActive = [];
foreach ($patientCredits as $pc) {
    if (((float)($pc['remaining_usd'] ?? 0)) > 0.001) {
        $patientCreditsActive[] = $pc;
    }
}

// تفاصيل استهلاك الأرصدة (لصالح أي فاتورة)
$creditConsumptions = [];
try {
    $stmt = $pdo->prepare("
        SELECT c.patient_credit_id, c.invoice_id, c.amount_usd, c.created_at as consumed_at,
               c.receivable_id, r.receipt_number,
               c.reversed_at, c.reversal_receipt_id, rr.receipt_number AS reversal_receipt_number,
               c.reversed_by, ur.full_name AS reversed_by_name,
               i.invoice_number, i.invoice_date,
               uc.full_name AS created_by_name
        FROM patient_credit_consumptions c
        LEFT JOIN receivables r ON c.receivable_id = r.id
        LEFT JOIN receivables rr ON c.reversal_receipt_id = rr.id
        LEFT JOIN users ur ON c.reversed_by = ur.id
        LEFT JOIN invoices i ON c.invoice_id = i.id
        LEFT JOIN users uc ON c.created_by = uc.id
        WHERE c.patient_id = ?
        ORDER BY c.id ASC
    ");
    $stmt->execute([$patientId]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $creditConsumptions[$row['patient_credit_id']][] = $row;
    }
} catch (Exception $e) {
    $creditConsumptions = [];
}
// المرتجعات النقدية (REFUND) — سندات الصرف من الأرصدة تحت الحساب
$patientRefunds = [];
try {
    $stmt = $pdo->prepare("
        SELECT r.id, r.receipt_number, r.amount_paid, r.paid_currency,
               r.amount_in_usd, r.payment_date, r.notes, r.status,
               c.patient_credit_id, c.invoice_id,
               uc.full_name AS created_by_name, r.created_at
        FROM receivables r
        LEFT JOIN patient_credit_consumptions c ON c.receivable_id = r.id AND c.invoice_id IS NULL
        LEFT JOIN patient_credits pc ON pc.id = c.patient_credit_id
        LEFT JOIN users uc ON r.created_by = uc.id
        WHERE r.patient_id = ?
          AND r.transaction_type = 'REFUND'
          AND r.deleted_at IS NULL
        ORDER BY r.payment_date DESC
    ");
    $stmt->execute([$patientId]);
    $patientRefunds = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    error_log('patient_view refunds: ' . $e->getMessage());
}

$prostheticOrders = getPatientProstheticOrders($pdo, $patientId, 20, $currentEmployeeId, $canViewAllPatientData);
$medicalRecords = getPatientMedicalRecords($pdo, $patientId, 20, $currentEmployeeId, $canViewAllPatientData);
$prescriptions = getPatientPrescriptions($pdo, $patientId, 20, $currentEmployeeId, $canViewAllPatientData);
$labRequests = getPatientLabRequests($pdo, $patientId, 20, $currentEmployeeId, $canViewAllPatientData);
$patientFiles = getPatientFiles($pdo, $patientId, 50);
// محاولة إصلاح صلاحية الملفات لضمان عرضها (حل 403 على السيرفر)
if (!empty($patientFiles)) {
    $baseDir = APP_ROOT . '/';
    foreach ($patientFiles as $pf) {
        $fullPath = $baseDir . ltrim($pf['file_path'], '/\\');
        $fullPath = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $fullPath);
        if (file_exists($fullPath)) {
            $perms = fileperms($fullPath) & 0777;
            if ($perms !== 0644 && $perms !== 0755 && $perms !== 0777) {
                @chmod($fullPath, 0644);
            }
        }
    }
}
$vitals = getPatientVitals($pdo, $patientId, 50);

// بيانات متابعة التغذية ونحت الجسم (العلامات الحيوية الموسّعة)
$healthProfile = getPatientHealthProfile($pdo, $patientId);
$profileDiseases = [];
if (!empty($healthProfile['diseases'])) {
    $profileDiseases = array_filter(array_map('trim', explode(',', $healthProfile['diseases'])));
}
$nutritionPlan = computeNutritionPlan($pdo, $patientId);
$bodyMeasurements = getPatientBodyMeasurements($pdo, $patientId, 40);
$bioResults = getPatientBioResults($pdo, $patientId, 20);
$nutritionLogs = getPatientNutritionLogs($pdo, $patientId, 30);
$activityLogs = getPatientActivityLogs($pdo, $patientId, 30);
$wellnessLogs = getPatientWellnessLogs($pdo, $patientId, 30);
$bodyPhotos = getPatientBodyPhotos($pdo, $patientId, 50);
$latestHeight = null;
foreach (array_reverse($bodyMeasurements) as $bm) {
    if (!empty($bm['height'])) { $latestHeight = (float)$bm['height']; break; }
}
if ($latestHeight === null && !empty($vitals)) {
    foreach ($vitals as $vv) {
        if (!empty($vv['height'])) { $latestHeight = (float)$vv['height']; break; }
    }
}
$latestWeight = null;
foreach ($bodyMeasurements as $bm) {
    if ($bm['weight'] !== null && $bm['weight'] !== '') { $latestWeight = (float)$bm['weight']; }
}
if ($latestWeight === null && !empty($vitals)) {
    foreach ($vitals as $vv) {
        if (!empty($vv['weight'])) { $latestWeight = (float)$vv['weight']; break; }
    }
}
$photoUrlBase = BASE_URL . '/';
if (!empty($bodyPhotos)) {
    $pFirstPath = $bodyPhotos[0]['file_path'];
    $pOldPath = rtrim($_SERVER['DOCUMENT_ROOT'], '/\\') . '/' . ltrim($pFirstPath, '/');
    $pNewPath = APP_ROOT . '/' . ltrim($pFirstPath, '/');
    if (file_exists($pOldPath) && !file_exists($pNewPath)) {
        $photoUrlBase = '/';
    }
}
$teethChart = getPatientTeethChart($pdo, $patientId);
$patientAge = $patient['date_of_birth'] ? date_diff(date_create($patient['date_of_birth']), date_create('today'))->y : 99;
$showDeciduous = $patientAge < 12;
$toothStatuses = getPatientToothStatuses($pdo, $patientId);
$treatmentPlanItems = getPatientTreatmentPlanItems($pdo, $patientId);
$toothConditionHistory = getPatientToothConditionHistory($pdo, $patientId);
$allTeethInfo = getAllTeethInfo($pdo);

// تحديد مسار URL الصحيح للملفات (يدعم المواقع القديمة والجديدة)
$fileUrlBase = BASE_URL . '/';
if (!empty($patientFiles)) {
    $firstPath = $patientFiles[0]['file_path'];
    $oldPath = rtrim($_SERVER['DOCUMENT_ROOT'], '/\\') . '/' . ltrim($firstPath, '/');
    $newPath = APP_ROOT . '/' . ltrim($firstPath, '/');
    if (file_exists($oldPath) && !file_exists($newPath)) {
        $fileUrlBase = '/';
    }
}

// جلب معلومات إضافية
$lastVisit = getPatientLastVisit($pdo, $patientId);
$nextAppointment = getPatientNextAppointment($pdo, $patientId);
// $totalDebt = getPatientTotalDebt($pdo, $patientId);
$totalDebt = ['total' => 0, 'overdue' => 0, 'current' => 0, 'invoices_count' => 0, 'overdue_invoices' => 0];

// تحديد التبويب النشط
$activeTab = isset($_GET['tab']) ? $_GET['tab'] : 'info';
?>

<?php
function safeJsonEncode($data) {
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        $json = json_encode([], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    return $json;
}

function bodyTrendPoints($series, $key, $width, $height, $pad = 36) {
    $vals = [];
    foreach ($series as $p) {
        if (isset($p[$key]) && $p[$key] !== null && $p[$key] !== '') {
            $vals[] = (float)$p[$key];
        }
    }
    if (count($vals) < 2) return null;
    $min = min($vals);
    $max = max($vals);
    if ($max - $min < 0.001) {
        $max = $min + 1;
        $min = $min - 1;
    }
    $range = $max - $min;
    $n = count($vals);
    $step = ($width - 2 * $pad) / ($n - 1);
    $pts = [];
    foreach ($vals as $i => $v) {
        $x = $pad + $i * $step;
        $y = $pad + ($height - 2 * $pad) * (($max - $v) / $range);
        $pts[] = round($x, 1) . ',' . round($y, 1);
    }
    return ['points' => implode(' ', $pts), 'min' => $min, 'max' => $max, 'count' => $n];
}
?>

<style>
        @keyframes headerEntrance {
            from { opacity: 0; transform: translateY(30px) scale(0.97); }
            to { opacity: 1; transform: translateY(0) scale(1); }
        }
        @keyframes borderSpin {
            from { transform: rotate(0deg); }
            to { transform: rotate(360deg); }
        }
        @keyframes dropdownEntrance {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
        }
        @keyframes statEntrance {
            from { opacity: 0; transform: translateY(20px); }
            to { opacity: 1; transform: translateY(0); }
        }
        @keyframes tabContentEntrance {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
        }
        @keyframes emptyEntrance {
            from { opacity: 0; transform: scale(0.95); }
            to { opacity: 1; transform: scale(1); }
        }
        .visit-files-row td { background:#f8f9fa !important; }
        .file-thumb:hover { border-color:#0d6efd !important; box-shadow:0 2px 8px rgba(13,110,253,0.15); }
        .dental-chart-section { background:#fff; border-radius:12px; padding:20px; margin-bottom:20px; box-shadow:0 1px 4px rgba(0,0,0,0.08); }
        .dental-chart-section .section-title { font-size:16px; font-weight:700; margin-bottom:15px; color:var(--dark); }
        .dental-chart { display:flex; flex-direction:column; gap:20px; }
        .dental-arch { background:var(--light); border-radius:10px; padding:12px; }
        .dental-arch-title { text-align:center; font-weight:600; font-size:13px; margin-bottom:10px; color:var(--text-muted); }
        .dental-teeth-row { display:flex; justify-content:center; flex-wrap:wrap; gap:4px; }
        .dental-tooth { width:48px; height:48px; border-radius:6px; display:flex; flex-direction:column; align-items:center; justify-content:center; cursor:pointer; transition:all .2s; border:2px solid var(--border-color); position:relative; }
        .dental-tooth:hover { transform:scale(1.12); z-index:2; box-shadow:0 4px 14px rgba(0,0,0,0.2); }
        .dental-tooth .tooth-code { font-size:13px; font-weight:700; line-height:1.2; }
        .dental-tooth .tooth-dot { width:6px; height:6px; border-radius:50%; margin-top:2px; }
        .dental-tooth.has-procedures { border-width:2.5px; }
        .dental-tooth .proc-count { position:absolute; top:-6px; right:-6px; min-width:18px; height:18px; border-radius:9px; font-size:10px; font-weight:700; display:flex; align-items:center; justify-content:center; color:#fff; padding:0 4px; }
        .dental-tooth .tooth-code { position:relative; z-index:1; }
        .dental-tooth[title="سن مفقود"] { opacity:0.85; }
        .dental-tooth[title="سن مفقود"]:hover { opacity:1; }
        .dental-tooth[title="سن مفقود"] .tooth-code { font-size:18px; }
        .dental-legend { display:flex; flex-wrap:wrap; gap:8px; justify-content:center; margin-top:12px; padding:10px; background:var(--card-bg); border-radius:8px; }
        .dental-legend-item { display:flex; align-items:center; gap:4px; font-size:11px; }
        .dental-legend-color { width:14px; height:14px; border-radius:3px; border:1px solid rgba(0,0,0,0.1); }
        .tooth-detail-item { padding:8px 0; border-bottom:1px solid var(--border-color); }
        .tooth-detail-item:last-child { border-bottom:none; }
        .tooth-detail-date { font-size:12px; color:var(--text-muted); }
        .tooth-detail-service { font-weight:600; font-size:14px; }
        .tooth-detail-doctor { font-size:12px; color:var(--text-muted); }
        .no-teeth-data { text-align:center; padding:20px; color:var(--text-muted); }
        .tooth-type-tabs { display:flex; gap:8px; margin-bottom:12px; }
        .tooth-type-tab { padding:4px 14px; border-radius:16px; font-size:12px; cursor:pointer; border:1px solid var(--border-color); background:var(--card-bg); transition:all .2s; }
        .tooth-type-tab.active { background:var(--primary); color:#fff; border-color:var(--primary); }
        
        /* ======== تحسينات الشاشات الصغيرة لمخطط الأسنان ======== */
        .dental-chart-wrapper {
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            margin: 0 -5px;
            padding: 0 5px;
        }
        .dental-chart-wrapper .dental-chart {
            min-width: 100%;
        }
        .dental-chart-controls {
            display: flex;
            gap: 6px;
            margin-bottom: 10px;
            flex-wrap: wrap;
            align-items: center;
        }
        .dental-chart-controls .btn {
            font-size: 14px;
            padding: 4px 10px;
            line-height: 1.2;
        }
        .dental-chart-controls .zoom-level {
            font-size: 12px;
            color: #6c757d;
            min-width: 45px;
            text-align: center;
        }

        /* للأجهزة اللوحية والهواتف */
        @media (max-width: 992px) {
            .dental-chart-section {
                padding: 15px !important;
            }
            .dental-chart-section .section-title {
                font-size: 15px !important;
            }
        }

        @media (max-width: 768px) {
            .dental-chart-section {
                padding: 10px !important;
                border-radius: 8px !important;
            }
            
            .dental-chart-section .section-title {
                font-size: 14px !important;
                margin-bottom: 10px !important;
            }
            
            .dental-arch {
                padding: 8px !important;
                border-radius: 8px !important;
                margin-bottom: 8px !important;
            }
            
            .dental-arch-title {
                font-size: 11px !important;
                margin-bottom: 6px !important;
            }
            
            .dental-teeth-row {
                gap: 2px !important;
                justify-content: center !important;
                flex-wrap: wrap !important;
            }
            
            .dental-tooth {
                width: 34px !important;
                height: 34px !important;
                border-radius: 4px !important;
                border-width: 1.5px !important;
                min-width: 30px !important;
                min-height: 30px !important;
            }
            
            .dental-tooth .tooth-code {
                font-size: 9px !important;
            }
            
            .dental-tooth[title="سن مفقود"] .tooth-code {
                font-size: 13px !important;
            }
            
            .dental-tooth .proc-count {
                min-width: 15px !important;
                height: 15px !important;
                font-size: 8px !important;
                top: -5px !important;
                right: -5px !important;
                padding: 0 3px !important;
                border-radius: 8px !important;
            }
            
            .dental-tooth .tooth-dot {
                width: 4px !important;
                height: 4px !important;
                margin-top: 1px !important;
            }
            
            .dental-tooth .tooth-indicator {
                font-size: 8px !important;
                position: absolute !important;
                bottom: -4px !important;
                right: -4px !important;
            }
            
            .dental-legend {
                gap: 4px !important;
                padding: 6px 8px !important;
                font-size: 10px !important;
                flex-wrap: wrap !important;
            }
            
            .dental-legend-item {
                font-size: 9px !important;
                gap: 3px !important;
            }
            
            .dental-legend-color {
                width: 10px !important;
                height: 10px !important;
                border-radius: 2px !important;
            }
            
            .tooth-type-tabs {
                gap: 4px !important;
                margin-bottom: 8px !important;
                flex-wrap: wrap !important;
            }
            
            .tooth-type-tab {
                padding: 3px 10px !important;
                font-size: 10px !important;
                border-radius: 12px !important;
            }
            
            .dental-chart-controls .btn {
                font-size: 12px !important;
                padding: 3px 8px !important;
            }
            .dental-chart-controls .zoom-level {
                font-size: 10px !important;
                min-width: 35px !important;
            }
        }

        /* للهواتف الصغيرة جداً (أقل من 480px) */
        @media (max-width: 480px) {
            .dental-chart-section {
                padding: 6px !important;
                border-radius: 6px !important;
            }
            
            .dental-arch {
                padding: 4px 6px !important;
                border-radius: 6px !important;
            }
            
            .dental-arch-title {
                font-size: 9px !important;
                margin-bottom: 4px !important;
            }
            
            .dental-teeth-row {
                gap: 1.5px !important;
            }
            
            .dental-tooth {
                width: 24px !important;
                height: 24px !important;
                border-radius: 3px !important;
                border-width: 1px !important;
                min-width: 22px !important;
                min-height: 22px !important;
            }
            
            .dental-tooth .tooth-code {
                font-size: 7px !important;
            }
            
            .dental-tooth[title="سن مفقود"] .tooth-code {
                font-size: 10px !important;
            }
            
            .dental-tooth .proc-count {
                min-width: 12px !important;
                height: 12px !important;
                font-size: 6px !important;
                top: -4px !important;
                right: -4px !important;
                padding: 0 2px !important;
                border-radius: 6px !important;
            }
            
            .dental-tooth .tooth-dot {
                width: 3px !important;
                height: 3px !important;
                margin-top: 1px !important;
            }
            
            .dental-tooth .tooth-indicator {
                font-size: 6px !important;
                bottom: -3px !important;
                right: -3px !important;
            }
            
            .dental-legend {
                gap: 3px !important;
                padding: 4px 6px !important;
                border-radius: 6px !important;
            }
            
            .dental-legend-item {
                font-size: 7px !important;
                gap: 2px !important;
            }
            
            .dental-legend-color {
                width: 8px !important;
                height: 8px !important;
            }
            
            .tooth-type-tabs {
                gap: 3px !important;
                margin-bottom: 6px !important;
            }
            
            .tooth-type-tab {
                padding: 2px 8px !important;
                font-size: 9px !important;
                border-radius: 10px !important;
            }
            
            .dental-chart-controls .btn {
                font-size: 10px !important;
                padding: 2px 6px !important;
            }
            .dental-chart-controls .zoom-level {
                font-size: 9px !important;
                min-width: 30px !important;
            }
        }

        /* للأجهزة المتوسطة (أقراص) */
        @media (min-width: 769px) and (max-width: 1024px) {
            .dental-tooth {
                width: 40px !important;
                height: 40px !important;
                min-width: 36px !important;
                min-height: 36px !important;
            }
            
            .dental-tooth .tooth-code {
                font-size: 11px !important;
            }
            
            .dental-teeth-row {
                gap: 3px !important;
            }
        }

        /* وضع أفقي للهواتف */
        @media (max-width: 768px) and (orientation: landscape) {
            .dental-chart {
                flex-direction: row !important;
                flex-wrap: wrap !important;
                gap: 6px !important;
            }
            
            .dental-arch {
                flex: 1 1 calc(50% - 6px) !important;
                min-width: 180px !important;
                max-width: calc(50% - 6px) !important;
            }
            
            .dental-tooth {
                width: 28px !important;
                height: 28px !important;
                min-width: 26px !important;
                min-height: 26px !important;
            }
            
            .dental-tooth .tooth-code {
                font-size: 8px !important;
            }
            
            .dental-tooth[title="سن مفقود"] .tooth-code {
                font-size: 11px !important;
            }
            
            .dental-arch-title {
                font-size: 10px !important;
            }
        }
</style>

<div class="container-fluid py-4">
    <!-- رأس الملف -->
    <div class="patient-header-card">
        <div class="card-body">
            <div class="row align-items-center">
                <div class="col-md-2 text-center">
                    <div class="patient-avatar-large mx-auto">
                        <?php echo mb_substr($patient['first_name'], 0, 1) . mb_substr($patient['last_name'], 0, 1); ?>
                    </div>
                </div>
                <div class="col-md-6">
                    <h2 class="mb-1"><?php echo htmlspecialchars($patient['first_name'] . ' ' . ($patient['father_name'] ?? '') . ' ' . $patient['last_name']); ?></h2>
                    <p class="mb-2 opacity-75">
                        <i class="bi bi-card-text me-2"></i>رقم الملف: <?php echo htmlspecialchars($patient['patient_number']); ?>
                        <span class="mx-3">|</span>
                        <i class="bi bi-calendar3 me-2"></i>تاريخ الميلاد: <?php echo $patient['date_of_birth'] ? formatDate($patient['date_of_birth']) : '---'; ?>
                        <?php if ($patient['date_of_birth']): ?>
                            <?php $age = date_diff(date_create($patient['date_of_birth']), date_create('today'))->y; ?>
                            <span class="system-badge ms-2"><?php echo $age; ?> سنة</span>
                        <?php endif; ?>
                    </p>
                    <div class="d-flex gap-2 flex-wrap">
                        <?php
                        $statusBadgeClasses = ['ACTIVE' => 'active', 'INACTIVE' => 'pending', 'BLOCKED' => 'inactive'];
                        $statusTexts = ['ACTIVE' => 'نشط', 'INACTIVE' => 'غير نشط', 'BLOCKED' => 'محظور'];
                        ?>
                        <span class="system-badge <?php echo $statusBadgeClasses[$patient['status']] ?? 'disabled'; ?> p-2">
                            <i class="bi bi-circle-fill me-1"></i><?php echo $statusTexts[$patient['status']] ?? $patient['status']; ?>
                        </span>
                        <?php if (!empty($patient['blood_type'])): ?>
                            <span class="system-badge inactive p-2"><i class="bi bi-droplet me-1"></i><?php echo htmlspecialchars($patient['blood_type']); ?></span>
                        <?php endif; ?>
                        <?php if (!empty($patient['insurance_provider'])): ?>
                            <span class="system-badge info p-2"><i class="bi bi-shield-check me-1"></i><?php echo htmlspecialchars($patient['insurance_provider']); ?></span>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="col-md-4 text-md-end mt-3 mt-md-0">
                    <div class="d-flex gap-2 justify-content-md-end flex-wrap">
                        <?php if (hasPermission('patients', 'allow_edit')): ?>
                            <a href="patients.php?action=edit&id=<?php echo $patientId; ?>" class="btn btn-light">
                                <i class="bi bi-pencil-square me-2"></i>تعديل
                            </a>
                        <?php endif; ?>
                        <button onclick="window.print();" class="btn btn-light">
                            <i class="bi bi-printer me-2"></i>طباعة
                        </button>
                        <div class="dropdown">
                            <button class="btn btn-light dropdown-toggle" type="button" data-bs-toggle="dropdown">
                                <i class="bi bi-plus-lg me-2"></i>إجراء سريع
                            </button>
                            <ul class="dropdown-menu">
                                <?php if (hasPermission('appointments', 'allow_add')): ?>
                                    <li><a class="dropdown-item" href="../appointments/appointments.php?action=add&patient_id=<?php echo $patientId; ?>" target="_blank">
                                        <i class="bi bi-calendar-plus text-success me-2"></i>حجز موعد
                                    </a></li>
                                <?php endif; ?>
                                <?php if (hasPermission('visits', 'allow_add')): ?>
                                    <li><a class="dropdown-item" href="../visits/visits.php?action=add&patient_id=<?php echo $patientId; ?>" target="_blank">
                                        <i class="bi bi-file-medical text-info me-2"></i>إضافة زيارة
                                    </a></li>
                                <?php endif; ?>
                                <?php if (hasPermission('invoices', 'allow_add')): ?>
                                    <li><a class="dropdown-item" href="../invoices/create_invoice.php?patient_id=<?php echo $patientId; ?>" target="_blank">
                                        <i class="bi bi-receipt text-primary me-2"></i>إنشاء فاتورة
                                    </a></li>
                                <?php endif; ?>
                                <?php if (hasPermission('receivables', 'allow_add')): ?>
                                    <li><a class="dropdown-item" href="../receivables/add.php?patient_id=<?php echo $patientId; ?>" target="_blank">
                                        <i class="bi bi-cash-stack text-success me-2"></i>سند قبض
                                    </a></li>
                                <?php endif; ?>
                                <?php if (hasPermission('patients', 'allow_edit')): ?>
                                    <li><a class="dropdown-item" href="#" onclick="openAdvanceCreditModal(); return false;">
                                        <i class="bi bi-gem text-info me-2"></i>دفعة تحت الحساب
                                    </a></li>
                                <?php endif; ?>
                                <?php if (hasPermission('patients', 'allow_edit') && isAdminOrAccountant() && !empty($patientCreditsActive)): ?>
                                    <li><a class="dropdown-item" href="#" onclick="openDistributeQuickModal(); return false;">
                                        <i class="bi bi-arrow-down-right-circle text-success me-2"></i>توزيع دفعة تحت الحساب
                                    </a></li>
                                <?php endif; ?>
                                <?php if (hasPermission('receivables', 'allow_add') && ($stats['total_remaining'] ?? 0) > 0): ?>
                                    <li><a class="dropdown-item" href="../receivables/add.php?patient_id=<?php echo $patientId; ?>" target="_blank">
                                        <i class="bi bi-cash text-success me-2"></i>تسجيل دفعة
                                    </a></li>
                                <?php endif; ?>
                                <?php if (hasPermission('medical_records', 'allow_add')): ?>
                                    <li><a class="dropdown-item" href="../medical_records/medical_records.php?action=add&patient_id=<?php echo $patientId; ?>" target="_blank">
                                        <i class="bi bi-file-medical text-danger me-2"></i>سجل طبي
                                    </a></li>
                                <?php endif; ?>
                                <li><hr class="dropdown-divider"></li>
                                <li><a class="dropdown-item" href="patients.php?action=patient_statement&id=<?php echo $patientId; ?>" target="_blank">
                                    <i class="bi bi-file-earmark-text text-primary me-2"></i>كشف حساب المريض
                                </a></li>
                                <li><a class="dropdown-item" href="#" onclick="sharePatientInfo();">
                                    <i class="bi bi-share text-info me-2"></i>مشاركة الملف
                                </a></li>
                                <?php if (hasPermission('patients', 'allow_edit')): ?>
                                <li><a class="dropdown-item" href="#" onclick="openMergePatientModal()">
                                    <i class="bi bi-arrow-left-right text-warning me-2"></i>دمج بإضبارة أخرى
                                </a></li>
                                <?php endif; ?>
                            </ul>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- إحصائيات سريعة -->
    <div class="row mb-4">
        <div class="col-md-3 col-6">
            <div class="stat-card">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <small class="text-muted">المواعيد</small>
                        <h3 class="mb-0"><?php echo $stats['appointments_count']; ?></h3>
                    </div>
                    <div class="stat-icon primary">
                        <i class="bi bi-calendar-check"></i>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="stat-card">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <small class="text-muted">الزيارات</small>
                        <h3 class="mb-0"><?php echo $stats['visits_count']; ?></h3>
                    </div>
                    <div class="stat-icon success">
                        <i class="bi bi-stethoscope"></i>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="stat-card">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <small class="text-muted">المدفوعات</small>
                        <h4 class="mb-0 text-success"><?php echo formatCurrency($stats['total_paid']); ?></h4>
                    </div>
                    <div class="stat-icon warning">
                        <i class="bi bi-cash-stack"></i>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-3 col-6">
            <div class="stat-card">
                <div class="d-flex justify-content-between align-items-center">
                    <div>
                        <small class="text-muted">المتبقي</small>
                        <h4 class="mb-0 <?php echo $stats['total_remaining'] > 0 ? 'text-danger' : 'text-success'; ?>">
                            <?php echo formatCurrency($stats['total_remaining']); ?>
                        </h4>
                    </div>
                    <div class="stat-icon danger">
                        <i class="bi bi-hand-index-thumb"></i>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- لافتة تحذير الحساسية (أمان سريري - ظاهرة في كل التبويبات) -->
    <?php
    $allergyText = trim($patient['allergies'] ?? '');
    $hasAllergy = $allergyText !== '' && !in_array(mb_strtolower($allergyText), ['لا يوجد', 'لايوجد', 'none', 'n/a', '-', '']);
    $medsText = trim($patient['current_medications'] ?? '');
    $hasMeds = $medsText !== '' && mb_strtolower($medsText) !== 'لا يوجد';
    if ($hasAllergy):
    ?>
    <div class="alert allergy-alert border-0 rounded-3 shadow-sm mb-3" role="alert">
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <i class="bi bi-exclamation-triangle-fill fs-4 flex-shrink-0"></i>
            <div class="flex-grow-1">
                <strong class="d-block">⚠️ تنبيه حساسية</strong>
                <span><?php echo nl2br(htmlspecialchars($allergyText)); ?></span>
                <?php if ($hasMeds): ?>
                    <span class="d-block mt-1 allergy-meds"><i class="bi bi-capsule me-1"></i>الأدوية الحالية: <?php echo nl2br(htmlspecialchars($medsText)); ?></span>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- تبويبات المعلومات -->
    <ul class="nav nav-tabs mb-0" id="patientTabs" role="tablist">
        <li class="nav-item">
            <button class="nav-link <?php echo $activeTab == 'info' ? 'active' : ''; ?>" id="info-tab" data-bs-toggle="tab" data-bs-target="#info" type="button" role="tab">
                <i class="bi bi-person-circle"></i> المعلومات الشخصية
            </button>
        </li>
        <li class="nav-item">
            <button class="nav-link <?php echo $activeTab == 'appointments' ? 'active' : ''; ?>" id="appointments-tab" data-bs-toggle="tab" data-bs-target="#appointments" type="button" role="tab">
                <i class="bi bi-calendar3"></i> المواعيد
                <?php if ($stats['appointments_count'] > 0): ?>
                    <span class="system-badge info ms-1"><?php echo $stats['appointments_count']; ?></span>
                <?php endif; ?>
            </button>
        </li>
        <li class="nav-item">
            <button class="nav-link <?php echo $activeTab == 'visits' ? 'active' : ''; ?>" id="visits-tab" data-bs-toggle="tab" data-bs-target="#visits" type="button" role="tab">
                <i class="bi bi-file-medical"></i> الزيارات
                <?php if ($stats['visits_count'] > 0): ?>
                    <span class="system-badge active ms-1"><?php echo $stats['visits_count']; ?></span>
                <?php endif; ?>
            </button>
        </li>
        <li class="nav-item">
            <button class="nav-link <?php echo $activeTab == 'treatment_plans' ? 'active' : ''; ?>" id="treatment_plans-tab" data-bs-toggle="tab" data-bs-target="#treatment_plans" type="button" role="tab">
                <i class="bi bi-list-check"></i> الخطة العلاجية
            </button>
        </li>
        <li class="nav-item">
            <button class="nav-link <?php echo $activeTab == 'medical_records' ? 'active' : ''; ?>" id="medical_records-tab" data-bs-toggle="tab" data-bs-target="#medical_records" type="button" role="tab">
                <i class="bi bi-file-medical"></i> السجلات الطبية
                <?php if ($stats['medical_records_count'] > 0): ?>
                    <span class="system-badge info ms-1"><?php echo $stats['medical_records_count']; ?></span>
                <?php endif; ?>
            </button>
        </li>
        <li class="nav-item">
            <button class="nav-link <?php echo $activeTab == 'prescriptions' ? 'active' : ''; ?>" id="prescriptions-tab" data-bs-toggle="tab" data-bs-target="#prescriptions" type="button" role="tab">
                <i class="bi bi-capsule"></i> الوصفات الطبية
            </button>
        </li>
        <li class="nav-item">
            <button class="nav-link <?php echo $activeTab == 'lab_requests' ? 'active' : ''; ?>" id="lab_requests-tab" data-bs-toggle="tab" data-bs-target="#lab_requests" type="button" role="tab">
                <i class="bi bi-microscope"></i> طلبات المختبر
            </button>
        </li>
        <li class="nav-item">
            <button class="nav-link <?php echo $activeTab == 'financial' ? 'active' : ''; ?>" id="financial-tab" data-bs-toggle="tab" data-bs-target="#financial" type="button" role="tab">
                <i class="bi bi-file-earmark-text"></i> المالية
                <?php if ($stats['invoices_count'] > 0): ?>
                    <span class="system-badge pending ms-1"><?php echo $stats['invoices_count']; ?></span>
                <?php endif; ?>
            </button>
        </li>
        <li class="nav-item">
            <button class="nav-link <?php echo $activeTab == 'prosthetics' ? 'active' : ''; ?>" id="prosthetics-tab" data-bs-toggle="tab" data-bs-target="#prosthetics" type="button" role="tab">
                <i class="bi bi-gear"></i> التعويضات
            </button>
        </li>
        <li class="nav-item">
            <button class="nav-link <?php echo $activeTab == 'files' ? 'active' : ''; ?>" id="files-tab" data-bs-toggle="tab" data-bs-target="#files" type="button" role="tab">
                <i class="bi bi-folder2-open"></i> الملفات
                <?php if (!empty($patientFiles)): ?>
                    <span class="system-badge disabled ms-1"><?php echo count($patientFiles); ?></span>
                <?php endif; ?>
            </button>
        </li>
        <li class="nav-item">
            <button class="nav-link <?php echo $activeTab == 'vitals' ? 'active' : ''; ?>" id="vitals-tab" data-bs-toggle="tab" data-bs-target="#vitals" type="button" role="tab">
                <i class="bi bi-activity"></i> العلامات الحيوية
                <?php if (!empty($vitals)): ?>
                    <span class="system-badge danger ms-1"><?php echo count($vitals); ?></span>
                <?php endif; ?>
            </button>
        </li>
    </ul>

    <div class="tab-content">
        <!-- ==================== المعلومات الشخصية ==================== -->
        <div class="tab-pane fade <?php echo $activeTab == 'info' ? 'show active' : ''; ?>" id="info" role="tabpanel">
            <div class="row g-4">
                <!-- بطاقة المعلومات الأساسية -->
                <div class="col-md-6">
                    <div class="role-card card-item h-100">
                        <div class="role-card-header card-item-header">
                            <div class="d-flex align-items-center gap-3">
                                <div class="role-icon-box card-icon-box" style="background:var(--primary);color:#fff;">
                                    <i class="bi bi-person-badge"></i>
                                </div>
                                <div>
                                    <span class="role-name-text card-title"><?php echo htmlspecialchars($patient['first_name'] . ' ' . ($patient['father_name'] ?? '') . ' ' . $patient['last_name']); ?></span>
                                    <span class="role-key-text card-subtitle"><?php echo htmlspecialchars($patient['patient_number']); ?></span>
                                </div>
                            </div>
                        </div>
                        <div class="role-card-body card-item-body">
                            <div class="role-desc card-desc">
                                <div class="d-flex justify-content-between border-bottom pb-2 mb-2">
                                    <span class="text-muted">رقم الهوية</span>
                                    <span class="fw-bold"><?php echo htmlspecialchars($patient['national_id'] ?? '---'); ?></span>
                                </div>
                                <div class="d-flex justify-content-between border-bottom pb-2 mb-2">
                                    <span class="text-muted">تاريخ الميلاد</span>
                                    <span class="fw-bold"><?php echo $patient['date_of_birth'] ? formatDate($patient['date_of_birth']) : '---'; ?></span>
                                </div>
                                <div class="d-flex justify-content-between border-bottom pb-2 mb-2">
                                    <span class="text-muted">الجنس</span>
                                    <span class="fw-bold"><?php echo $patient['gender'] == 'MALE' ? 'ذكر' : ($patient['gender'] == 'FEMALE' ? 'أنثى' : '---'); ?></span>
                                </div>
                                <div class="d-flex justify-content-between border-bottom pb-2 mb-2">
                                    <span class="text-muted">فصيلة الدم</span>
                                    <span class="fw-bold"><?php echo htmlspecialchars($patient['blood_type'] ?? '---'); ?></span>
                                </div>
                                <div class="d-flex justify-content-between border-bottom pb-2 mb-2">
                                    <span class="text-muted">المهنة</span>
                                    <span class="fw-bold"><?php echo htmlspecialchars($patient['occupation'] ?? '---'); ?></span>
                                </div>
                                <div class="d-flex justify-content-between">
                                    <span class="text-muted">الحالة الاجتماعية</span>
                                    <span class="fw-bold"><?php echo $patient['marital_status'] ?? '---'; ?></span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- بطاقة معلومات التواصل -->
                <div class="col-md-6">
                    <div class="role-card card-item h-100">
                        <div class="role-card-header card-item-header">
                            <div class="d-flex align-items-center gap-3">
                                <div class="role-icon-box card-icon-box" style="background:var(--success);color:#fff;">
                                    <i class="bi bi-telephone"></i>
                                </div>
                                <div>
                                    <span class="role-name-text card-title">معلومات التواصل</span>
                                </div>
                            </div>
                        </div>
                        <div class="role-card-body card-item-body">
                            <div class="role-desc card-desc">
                                <div class="d-flex justify-content-between border-bottom pb-2 mb-2">
                                    <span class="text-muted">الهاتف</span>
                                    <span class="fw-bold"><a href="tel:<?php echo $patient['phone']; ?>" class="text-decoration-none"><?php echo htmlspecialchars($patient['phone'] ?? '---'); ?></a></span>
                                </div>
                                <div class="d-flex justify-content-between border-bottom pb-2 mb-2">
                                    <span class="text-muted">الجوال</span>
                                    <span class="fw-bold"><?php echo htmlspecialchars($patient['mobile'] ?? '---'); ?></span>
                                </div>
                                <div class="d-flex justify-content-between border-bottom pb-2 mb-2">
                                    <span class="text-muted">البريد الإلكتروني</span>
                                    <span class="fw-bold"><?php echo htmlspecialchars($patient['email'] ?? '---'); ?></span>
                                </div>
                                <div class="d-flex justify-content-between border-bottom pb-2 mb-2">
                                    <span class="text-muted">العنوان</span>
                                    <span class="fw-bold"><?php echo nl2br(htmlspecialchars($patient['address'] ?? '---')); ?></span>
                                </div>
                                <div class="d-flex justify-content-between border-bottom pb-2 mb-2">
                                    <span class="text-muted">المدينة</span>
                                    <span class="fw-bold"><?php echo htmlspecialchars($patient['city'] ?? '---'); ?></span>
                                </div>
                                <div class="d-flex justify-content-between">
                                    <span class="text-muted">تليجرام</span>
                                    <span>
                                        <?php if (!empty($patient['telegram_chat_id'])): ?>
                                            <span class="system-badge active"><i class="bi bi-telegram me-1"></i>مشترك</span>
                                        <?php else: ?>
                                            <span class="system-badge inactive"><i class="bi bi-telegram me-1"></i>غير مشترك</span>
                                        <?php endif; ?>
                                    </span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- بطاقة جهة اتصال الطوارئ -->
                <div class="col-md-6">
                    <div class="role-card card-item h-100">
                        <div class="role-card-header card-item-header">
                            <div class="d-flex align-items-center gap-3">
                                <div class="role-icon-box card-icon-box" style="background:var(--danger);color:#fff;">
                                    <i class="bi bi-shield-exclamation"></i>
                                </div>
                                <div>
                                    <span class="role-name-text card-title">جهة اتصال للطوارئ</span>
                                </div>
                            </div>
                        </div>
                        <div class="role-card-body card-item-body">
                            <div class="role-desc card-desc">
                                <div class="d-flex justify-content-between border-bottom pb-2 mb-2">
                                    <span class="text-muted">الاسم</span>
                                    <span class="fw-bold"><?php echo htmlspecialchars($patient['emergency_contact_name'] ?? '---'); ?></span>
                                </div>
                                <div class="d-flex justify-content-between">
                                    <span class="text-muted">الهاتف</span>
                                    <span class="fw-bold"><?php echo htmlspecialchars($patient['emergency_contact_phone'] ?? '---'); ?></span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- بطاقة المعلومات الطبية -->
                <div class="col-md-6">
                    <div class="role-card card-item h-100">
                        <div class="role-card-header card-item-header">
                            <div class="d-flex align-items-center gap-3">
                                <div class="role-icon-box card-icon-box" style="background:var(--info);color:#fff;">
                                    <i class="bi bi-heart-pulse"></i>
                                </div>
                                <div>
                                    <span class="role-name-text card-title">المعلومات الطبية</span>
                                </div>
                            </div>
                        </div>
                        <div class="role-card-body card-item-body">
                            <div class="role-desc card-desc">
                                <div class="border-bottom pb-2 mb-2">
                                    <small class="text-muted d-block">التاريخ المرضي</small>
                                    <span class="fw-bold"><?php echo nl2br(htmlspecialchars($patient['medical_history'] ?? 'لا يوجد')); ?></span>
                                </div>
                                <div class="border-bottom pb-2 mb-2">
                                    <small class="text-muted d-block">الحساسيات</small>
                                    <span class="fw-bold"><?php echo nl2br(htmlspecialchars($patient['allergies'] ?? 'لا يوجد')); ?></span>
                                </div>
                                <div class="border-bottom pb-2 mb-2">
                                    <small class="text-muted d-block">الأدوية الحالية</small>
                                    <span class="fw-bold"><?php echo nl2br(htmlspecialchars($patient['current_medications'] ?? 'لا يوجد')); ?></span>
                                </div>
                                <?php if (!empty($patient['insurance_provider'])): ?>
                                <div class="d-flex justify-content-between border-bottom pb-2 mb-2">
                                    <span class="text-muted">مزود التأمين</span>
                                    <span class="fw-bold"><?php echo htmlspecialchars($patient['insurance_provider']); ?></span>
                                </div>
                                <div class="d-flex justify-content-between">
                                    <span class="text-muted">رقم التأمين</span>
                                    <span class="fw-bold"><?php echo htmlspecialchars($patient['insurance_number'] ?? '---'); ?></span>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- بصمة وقت -->
                <div class="col-12">
                    <div class="d-flex justify-content-between align-items-center px-2">
                        <small class="text-muted"><i class="bi bi-clock me-1"></i>تاريخ الإضافة: <?php echo formatDateTime($patient['created_at']); ?></small>
                        <small class="text-muted"><i class="bi bi-arrow-repeat me-1"></i>آخر تحديث: <?php echo formatDateTime($patient['updated_at']); ?></small>
                    </div>
                </div>
            </div>
        </div>

        <!-- ==================== المواعيد ==================== -->
        <div class="tab-pane fade <?php echo $activeTab == 'appointments' ? 'show active' : ''; ?>" id="appointments" role="tabpanel">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h5><i class="bi bi-calendar3 text-primary me-2"></i>قائمة المواعيد</h5>
                <?php if (hasPermission('appointments', 'allow_add')): ?>
                    <a href="../appointments/appointments.php?action=add&patient_id=<?php echo $patientId; ?>" class="btn btn-primary btn-sm" target="_blank">
                        <i class="bi bi-plus-lg me-2"></i>حجز موعد جديد
                    </a>
                <?php endif; ?>
            </div>
            
            <?php if (empty($appointments)): ?>
                <div class="empty-state">
                    <i class="bi bi-calendar-x"></i>
                    <h5>لا توجد مواعيد</h5>
                    <p>لم يتم تسجيل أي مواعيد لهذا المريض بعد</p>
                    <?php if (hasPermission('appointments', 'allow_add')): ?>
                        <a href="../appointments/appointments.php?action=add&patient_id=<?php echo $patientId; ?>" class="btn btn-primary" target="_blank">
                            <i class="bi bi-plus-lg me-2"></i>حجز موعد جديد
                        </a>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr>
                                <th>رقم الموعد</th>
                                <th>التاريخ والوقت</th>
                                <th>الطبيب</th>
                                <th>القسم</th>
                                <th>الخدمة</th>
                                <th>الحالة</th>
                                <th>الإجراءات</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($appointments as $appointment): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($appointment['appointment_number']); ?></strong></td>
                                    <td><?php echo formatDate($appointment['appointment_date']); ?><br><small><?php echo formatTime($appointment['appointment_time']); ?></small></td>
                                    <td><?php echo htmlspecialchars($appointment['doctor_first_name'] . ' ' . ($appointment['doctor_last_name'] ?? '')); ?></td>
                                    <td><?php echo htmlspecialchars($appointment['department_name'] ?? '---'); ?></td>
                                    <td><?php echo htmlspecialchars($appointment['service_name'] ?? 'استشارة'); ?></td>
                                    <td>
                                        <?php
                                        $statusClasses = ['SCHEDULED' => 'disabled', 'CONFIRMED' => 'info', 'IN_PROGRESS' => 'pending', 'COMPLETED' => 'active', 'CANCELLED' => 'inactive', 'NO_SHOW' => 'disabled'];
                                        ?>
                                        <span class="system-badge <?php echo $statusClasses[$appointment['status']] ?? 'disabled'; ?>">
                                            <?php echo $statusTexts[$appointment['status']] ?? $appointment['status']; ?>
                                        </span>
                                    </td>
                                    <td>
                                        <a href="../appointments/appointments.php?action=view&id=<?php echo $appointment['id']; ?>" class="btn btn-sm tp-btn btn-outline-primary" target="_blank">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <!-- ==================== الزيارات ==================== -->
        <div class="tab-pane fade <?php echo $activeTab == 'visits' ? 'show active' : ''; ?>" id="visits" role="tabpanel">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h5><i class="bi bi-file-medical text-success me-2"></i>سجل الزيارات</h5>
                <?php if (hasPermission('visits', 'allow_add')): ?>
                    <a href="../visits/visits.php?action=add&patient_id=<?php echo $patientId; ?>" class="btn btn-success btn-sm" target="_blank">
                        <i class="bi bi-plus-lg me-2"></i>إضافة زيارة جديدة
                    </a>
                <?php endif; ?>
            </div>
            <?php if (empty($visits)): ?>
                <div class="empty-state"><i class="bi bi-hospital"></i><h5>لا توجد زيارات</h5>
                <?php if (hasPermission('visits', 'allow_add')): ?>
                    <p><a href="../visits/visits.php?action=add&patient_id=<?php echo $patientId; ?>" class="btn btn-success" target="_blank"><i class="bi bi-plus-lg me-2"></i>إضافة زيارة جديدة</a></p>
                <?php endif; ?>
                </div>
            <?php else:
                // Fetch files linked to visits for this patient
                $visitFiles = [];
                $stF = $pdo->prepare("SELECT * FROM patient_files WHERE patient_id = ? AND visit_id IS NOT NULL AND (deleted_at IS NULL OR deleted_at = '0000-00-00 00:00:00') ORDER BY visit_id, upload_date DESC");
                $stF->execute([$patientId]);
                while ($f = $stF->fetch()) {
                    $visitFiles[$f['visit_id']][] = $f;
                }
            ?>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead>
                            <tr><th>رقم الزيارة</th><th>التاريخ</th><th>الطبيب</th><th>القسم</th><th>نوع الزيارة</th><th>الحالة</th><th>الإجراءات</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($visits as $visit):
                                $vf = $visitFiles[$visit['id']] ?? [];
                            ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($visit['visit_number']); ?></strong></td>
                                    <td><?php echo formatDate($visit['visit_date']); ?></td>
                                    <td><?php echo htmlspecialchars($visit['doctor_first_name'] . ' ' . ($visit['doctor_last_name'] ?? '')); ?></td>
                                    <td><?php echo htmlspecialchars($visit['department_name'] ?? '---'); ?></td>
                                    <td><?php echo $visit['visit_type']; ?></td>
                                    <td><span class="system-badge info"><?php echo $visit['status']; ?></span></td>
                                    <td><a href="../visits/visits.php?action=view&id=<?php echo $visit['id']; ?>" class="btn btn-sm tp-btn btn-outline-primary" target="_blank"><i class="bi bi-eye"></i></a></td>
                                </tr>
                                <?php if (!empty($vf)): ?>
                                <tr class="visit-files-row">
                                    <td colspan="7" class="p-2">
                                        <div class="d-flex flex-wrap gap-2">
                                            <?php foreach ($vf as $file):
                                                $ext = strtolower(pathinfo($file['file_path'], PATHINFO_EXTENSION));
                                                $imgExts = ['jpg','jpeg','png','gif','webp'];
                                            ?>
                                                <a href="<?php echo $fileUrlBase . $file['file_path']; ?>" target="_blank" class="text-decoration-none">
                                                    <div class="file-thumb" style="width:90px;height:90px;border:1px solid #dee2e6;border-radius:6px;overflow:hidden;display:flex;flex-direction:column;align-items:center;justify-content:center;background:#f8f9fa;position:relative;">
                                                        <?php if (in_array($ext, $imgExts)): ?>
                                                            <img src="<?php echo $fileUrlBase . $file['file_path']; ?>" alt="" style="width:100%;height:100%;object-fit:cover;">
                                                        <?php else: ?>
                                                            <i class="bi bi-file-earmark" style="font-size:2rem;color:#6c757d;"></i>
                                                            <small style="font-size:10px;color:#6c757d;max-width:80px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;text-align:center;"><?php echo htmlspecialchars($file['original_name']); ?></small>
                                                        <?php endif; ?>
                                                    </div>
                                                </a>
                                            <?php endforeach; ?>
                                        </div>
                                    </td>
                                </tr>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <!-- ==================== خطة العلاج ==================== -->
        <div class="tab-pane fade <?php echo $activeTab == 'treatment_plans' ? 'show active' : ''; ?>" id="treatment_plans" role="tabpanel">
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h5 class="mb-0"><i class="bi bi-list-check me-2"></i> الخطة العلاجية</h5>
                </div>
                <div class="card-body">
                    <style>.tp-btn{font-size:0.72rem;padding:0.18rem 0.45rem;border-radius:0.35rem;}</style>
                    <div class="mb-3 d-flex justify-content-start">
                        <button class="btn btn-sm btn-primary tp-btn" onclick="createTreatmentPlan()">+ إضافة خطة علاجية</button>
                    </div>
                    <?php
                    $allServices = [];
                    try { $allServices = $pdo->query("SELECT id, service_name_ar, price, department_id FROM services WHERE is_active=1 ORDER BY service_name_ar")->fetchAll(PDO::FETCH_ASSOC); } catch (Exception $e) {}
                    $tpPlans = [];
                    try {
                        // تصفية الخطط حسب قسم/طبيب المستخدم (كل طبيب يرى قسمه فقط)
                        $tpWhere = "WHERE tp.patient_id=? AND tp.deleted_at IS NULL";
                        $tpParams = [$patient['id']];
                        if (!isAdminOrAccountant()) {
                            $curEid = (int)($currentEmployeeId ?? 0);
                            $curUid = (int)($_SESSION['user_id'] ?? 0);
                            $cond = [];
                            if ($curEid > 0) { $cond[] = "tp.doctor_id = ?"; $tpParams[] = $curEid; }
                            if ($curUid > 0) { $cond[] = "tp.created_by = ?"; $tpParams[] = $curUid; }
                            if ($curEid > 0) {
                                try {
                                    $udStmt = $pdo->prepare("SELECT department_id FROM employee_departments WHERE employee_id = ? AND is_active = 1");
                                    $udStmt->execute([$curEid]);
                                    $udDepts = array_column($udStmt->fetchAll(PDO::FETCH_ASSOC), 'department_id');
                                    if (!empty($udDepts)) {
                                        $ph = implode(',', array_fill(0, count($udDepts), '?'));
                                        $cond[] = "tp.department_id IN ($ph)";
                                        foreach ($udDepts as $dd) { $tpParams[] = (int)$dd; }
                                    }
                                } catch (Exception $e) {}
                            }
                            if (!empty($cond)) {
                                $tpWhere .= " AND (" . implode(' OR ', $cond) . ")";
                            } else {
                                $tpWhere .= " AND 1=0";
                            }
                        }
                        $stmt = $pdo->prepare("SELECT tp.*, d.department_name, e.first_name as doc_first, e.last_name as doc_last FROM treatment_plans tp LEFT JOIN departments d ON tp.department_id=d.id LEFT JOIN employees e ON tp.doctor_id=e.id $tpWhere ORDER BY tp.id DESC");
                        $departmentsList = [];
                        try { $departmentsList = $pdo->query("SELECT id, department_name FROM departments ORDER BY id")->fetchAll(PDO::FETCH_ASSOC); } catch (Exception $e) {}
                        $stmt->execute($tpParams);
                        $tpPlans = $stmt->fetchAll(PDO::FETCH_ASSOC);
                        foreach ($tpPlans as &$pl) {
                            $s = $pdo->prepare("SELECT tpi.*, s.service_name_ar, e.first_name as d_first, e.last_name as d_last, a.appointment_number, a.appointment_date, a.appointment_time FROM treatment_plan_items tpi JOIN services s ON tpi.service_id=s.id LEFT JOIN employees e ON tpi.assigned_doctor_id=e.id LEFT JOIN appointments a ON a.treatment_plan_item_id=tpi.id WHERE tpi.plan_id=? ORDER BY tpi.sequence_order, tpi.id");
                            $s->execute([$pl['id']]);
                            $pl['items'] = $s->fetchAll(PDO::FETCH_ASSOC);
                        }
                        unset($pl);
                    } catch (Exception $e) { $tpPlans = []; }
                    ?>
                    <?php if (empty($tpPlans)): ?>
                        <div class="text-muted">لا توجد خطط علاج.</div>
                    <?php else: ?>
                        <?php foreach ($tpPlans as $pl): ?>
                            <div class="mb-3 border rounded p-2">
                                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                                    <div class="fw-bold" style="font-size:0.95rem;"><?php echo htmlspecialchars($pl['plan_name_ar'] ?? 'خطة علاج'); ?> <small class="text-muted">(<?php echo htmlspecialchars($pl['plan_number']); ?>)</small></div>
                                    <div class="d-flex flex-wrap gap-1">
                                        <button class="btn btn-sm tp-btn btn-outline-secondary" onclick="toggleTimeline(<?php echo (int)$pl['id']; ?>)" title="الخط الزمني">⏱ خط زمني</button>
                                        <button class="btn btn-sm tp-btn btn-outline-primary" onclick="addPlanItem(<?php echo (int)$pl['id']; ?>)">+ إجراء</button>
                                        <button class="btn btn-sm tp-btn btn-outline-warning" onclick="editPlan(<?php echo (int)$pl['id']; ?>)">تعديل</button>
                                        <button class="btn btn-sm tp-btn btn-outline-danger" onclick="deletePlan(<?php echo (int)$pl['id']; ?>)">حذف</button>
                                    </div>
                                </div>
                                <div class="small text-muted mt-1">
                                    القسم: <?php echo htmlspecialchars($pl['department_name'] ?? '—'); ?> |
                                    تاريخ المباشرة: <?php echo htmlspecialchars($pl['start_date'] ?: $pl['created_date']); ?> |
                                    الحالة: <?php echo htmlspecialchars($pl['status']); ?>
                                </div>
                                <div class="small text-muted">الطبيب: <?php $dn = trim(($pl['doc_first'] ?? '') . ' ' . ($pl['doc_last'] ?? '')); echo htmlspecialchars($dn !== '' ? $dn : '—'); ?> | الحالة: <?php echo htmlspecialchars($pl['status']); ?> | تاريخ: <?php echo htmlspecialchars($pl['created_date']); ?></div>

                                <div id="planTimeline-<?php echo (int)$pl['id']; ?>" class="mb-3" style="display:none;">
                                    <ul class="list-group">
                                        <?php foreach ($pl['items'] as $it): ?>
                                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                                <div>
                                                    <strong>#<?php echo (int)$it['sequence_order']; ?> <?php echo htmlspecialchars($it['service_name_ar']); ?></strong>
                                                    <div class="small text-muted">
                                                        <?php $dn2 = trim(($it['d_first'] ?? '') . ' ' . ($it['d_last'] ?? '')); echo htmlspecialchars($dn2 !== '' ? $dn2 : '—'); ?>
                                                        | راحة: <?php echo (int)$it['rest_days']; ?> يوم
                                                        <?php if (!empty($it['planned_date'])): ?> | موعد: <?php echo htmlspecialchars($it['planned_date']); ?><?php endif; ?>
                                                        <?php if (!empty($it['appointment_number'])): ?> (<?php echo htmlspecialchars($it['appointment_number']); ?>)<?php endif; ?>
                                                    </div>
                                                </div>
                                                <span class="badge bg-<?php echo $it['status']==='COMPLETED'?'success':($it['status']==='IN_PROGRESS'?'info':'secondary'); ?>"><?php echo htmlspecialchars($it['status']); ?></span>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                </div>
                                <div class="table-responsive mt-2 d-none d-md-block">
                                    <table class="table table-sm table-bordered">
                                        <thead>
                                            <tr>
                                                <th>#</th>
                                                <th>الإجراء</th>
                                                <th>الطبيب</th>
                                                <th>نُفذ</th>
                                                <th>تاريخ التنفيذ</th>
                                                <th>استراحة (أيام)</th>
                                                <th>الموعد</th>
                                                <th>إجراءات</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($pl['items'] as $it): ?>
                                                <tr>
                                                    <td><?php echo (int)$it['sequence_order']; ?></td>
                                                    <td><?php echo htmlspecialchars($it['service_name_ar']); ?></td>
                                                    <td><?php $dn2 = trim(($it['d_first'] ?? '') . ' ' . ($it['d_last'] ?? '')); echo htmlspecialchars($dn2 !== '' ? $dn2 : '—'); ?></td>
                                                    <td><?php echo $it['status']==='COMPLETED' ? 'نعم' : 'لا'; ?></td>
                                                    <td><?php echo !empty($it['completed_date']) ? htmlspecialchars($it['completed_date']) : '—'; ?></td>
                                                    <td><?php echo (int)$it['rest_days']; ?></td>
                                                    <td>
                                                        <?php if (!empty($it['appointment_number'])): ?>
                                                            <?php echo htmlspecialchars($it['appointment_number']); ?> (<?php echo htmlspecialchars($it['appointment_date'].' '.$it['appointment_time']); ?>)
                                                        <?php elseif ($it['status']==='PENDING'): ?>
                                                            <?php
                                                                // determine if waiting previous
                                                                $prevDone = true;
                                                                foreach ($pl['items'] as $p2) {
                                                                    if ($p2['sequence_order'] < $it['sequence_order'] && $p2['status'] !== 'COMPLETED') { $prevDone = false; break; }
                                                                }
                                                                echo $prevDone ? 'طلب موعد' : 'بانتظار المراحل السابقة';
                                                            ?>
                                                        <?php else: ?>
                                                            —
                                                        <?php endif; ?>
                                                    </td>
                                                    <td>
                                                        <?php if ($it['status'] !== 'COMPLETED'): ?>
                                                            <button class="btn btn-sm tp-btn btn-success" onclick="completePlanItem(<?php echo (int)$it['id']; ?>)">نُفذ</button>
                                                        <?php endif; ?>
                                                        <button class="btn btn-sm tp-btn btn-outline-secondary" onclick="reorderItem(<?php echo (int)$it['id']; ?>, 'up')">▲</button>
                                                        <button class="btn btn-sm tp-btn btn-outline-secondary" onclick="reorderItem(<?php echo (int)$it['id']; ?>, 'down')">▼</button>
                                                        <button class="btn btn-sm tp-btn btn-outline-secondary" onclick="editPlanItemGen(<?php echo (int)$it['id']; ?>, <?php echo (int)$pl['id']; ?>)">تعديل</button>
                                                        <button class="btn btn-sm tp-btn btn-outline-danger" onclick="deletePlanItem(<?php echo (int)$it['id']; ?>)">حذف</button>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <!-- Mobile cards -->
                                <div class="d-md-none mt-2">
                                    <?php foreach ($pl['items'] as $it): ?>
                                        <div class="card mb-2 shadow-sm">
                                            <div class="card-body p-2">
                                                <div class="d-flex justify-content-between align-items-center mb-1">
                                                    <strong>#<?php echo (int)$it['sequence_order']; ?> <?php echo htmlspecialchars($it['service_name_ar']); ?></strong>
                                                    <span class="badge bg-<?php echo $it['status']==='COMPLETED'?'success':($it['status']==='IN_PROGRESS'?'info':'secondary'); ?>"><?php echo htmlspecialchars($it['status']); ?></span>
                                                </div>
                                                <div class="small text-muted mb-2">
                                                    طبيب: <?php $dn2 = trim(($it['d_first'] ?? '') . ' ' . ($it['d_last'] ?? '')); echo htmlspecialchars($dn2 !== '' ? $dn2 : '—'); ?><br>
                                                    نُفذ: <?php echo $it['status']==='COMPLETED' ? 'نعم' : 'لا'; ?> |
                                                    تاريخ: <?php echo !empty($it['completed_date']) ? htmlspecialchars($it['completed_date']) : '—'; ?> |
                                                    استراحة: <?php echo (int)$it['rest_days']; ?> يوم
                                                    <?php if (!empty($it['appointment_number'])): ?><br>موعد: <?php echo htmlspecialchars($it['appointment_number'].' ('.$it['appointment_date'].' '.$it['appointment_time'].')'); ?><?php elseif ($it['status']==='PENDING'): ?><br><?php $prevDone=true; foreach ($pl['items'] as $p2) { if ($p2['sequence_order'] < $it['sequence_order'] && $p2['status'] !== 'COMPLETED') { $prevDone=false; break; } } echo $prevDone ? 'طلب موعد' : 'بانتظار المراحل السابقة'; ?><?php endif; ?>
                                                </div>
                                                <div class="d-flex flex-wrap gap-1">
                                                    <?php if ($it['status'] !== 'COMPLETED'): ?>
                                                        <button class="btn btn-sm tp-btn btn-success" onclick="completePlanItem(<?php echo (int)$it['id']; ?>)">نُفذ</button>
                                                    <?php endif; ?>
                                                    <button class="btn btn-sm tp-btn btn-outline-secondary" onclick="reorderItem(<?php echo (int)$it['id']; ?>, 'up')">▲</button>
                                                    <button class="btn btn-sm tp-btn btn-outline-secondary" onclick="reorderItem(<?php echo (int)$it['id']; ?>, 'down')">▼</button>
                                                    <button class="btn btn-sm tp-btn btn-outline-secondary" onclick="editPlanItemGen(<?php echo (int)$it['id']; ?>, <?php echo (int)$pl['id']; ?>)">تعديل</button>
                                                    <button class="btn btn-sm tp-btn btn-outline-danger" onclick="deletePlanItem(<?php echo (int)$it['id']; ?>)">حذف</button>
                                                </div>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <script>
        const allServices = <?php echo json_encode($allServices); ?>;
        <?php
        $dl = [];
        try { $dl = $pdo->query("SELECT id, CONCAT(first_name,' ',last_name) as name, department_id FROM employees WHERE employee_type='DOCTOR' AND (employment_status='ACTIVE' OR employment_status IS NULL) ORDER BY first_name")->fetchAll(PDO::FETCH_ASSOC); } catch (Exception $e) {}
        $allPlanItems = [];
        foreach ($tpPlans as $pl) foreach ($pl['items'] as $it) $allPlanItems[$it['id']] = $it;
        ?>
        const doctorsList2 = <?php echo json_encode($dl); ?>;
        const departmentsList = <?php echo json_encode($departmentsList); ?>;
        const planItems = <?php echo json_encode($allPlanItems); ?>;

        function createTreatmentPlan() {
            const deptOpts = departmentsList.map(d => '<option value="' + d.id + '">' + d.department_name + '</option>').join('');
            const form = `
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title">إضافة خطة علاجية</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <div class="mb-3"><label class="form-label">اسم الخطة</label><input type="text" class="form-control" id="cpName" value="خطة علاج"></div>
                    <div class="mb-3"><label class="form-label">القسم</label><select class="form-select" id="cpDept" onchange="filterDoctors('cpDoctor', this.value)">${deptOpts}</select></div>
                    <div class="mb-3"><label class="form-label">الطبيب المعد</label><select class="form-select" id="cpDoctor"><option value="">--</option></select></div>
                    <div class="mb-3"><label class="form-label">تاريخ المباشرة</label><input type="date" class="form-control" id="cpStart" value="<?php echo date('Y-m-d'); ?>"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                    <button type="button" class="btn btn-primary" onclick="saveCreatePlan()">حفظ</button>
                </div>
            </div>`;
            document.getElementById('toothEditBody').innerHTML = form;
            filterDoctors('cpDoctor', document.getElementById('cpDept').value);
            new bootstrap.Modal(document.getElementById('toothEditModal')).show();
        }

        function filterDoctors(selectId, deptId) {
            const sel = document.getElementById(selectId);
            if (!sel) return;
            const opts = doctorsList2.filter(d => !deptId || d.department_id == deptId).map(d => '<option value="' + d.id + '">' + d.name + '</option>').join('');
            // keep first option if exists
            const first = sel.querySelector('option[value=""]');
            sel.innerHTML = (first ? first.outerHTML : '') + opts;
        }

        function saveCreatePlan() {
            const name = document.getElementById('cpName').value;
            const dept = document.getElementById('cpDept').value;
            const doctor = document.getElementById('cpDoctor').value;
            const start = document.getElementById('cpStart').value;
            const csrfToken = document.querySelector('[name="csrf_token"]')?.value || '';
            const fd = new URLSearchParams({
                patient_id: <?php echo $patient['id']; ?>,
                plan_name: name,
                department_id: dept,
                doctor_id: doctor,
                start_date: start,
                csrf_token: csrfToken
            });
            fetch('patients.php?action=tp_plan_create', { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body: fd })
            .then(r=>r.json()).then(res => {
                if (res.success) location.reload();
                else alert('خطأ: ' + (res.message || 'فشل'));
            }).catch(e => alert('خطأ في الاتصال'));
        }

        const planDepts = <?php echo json_encode(array_column($tpPlans, 'department_id', 'id')); ?>;
        function addPlanItem(planId) {
            const deptId = planDepts[planId];
            const svcOpts = allServices.filter(s => !deptId || s.department_id == deptId).map(s => '<option value="' + s.id + '">' + s.service_name_ar + ' ($' + s.price + ')</option>').join('');
            const docOpts = doctorsList2.filter(d => !deptId || d.department_id == deptId).map(d => '<option value="' + d.id + '">' + d.name + '</option>').join('');
            const toothField = (deptId == 1) ? `<div class="mb-3"><label class="form-label">رقم السن (FDI)</label><input type="text" class="form-control" id="genTooth" value=""></div>` : '';
            const form = `
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title">إضافة إجراء</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <input type="hidden" id="genPlanId" value="${planId}">
                    <div class="mb-3"><label class="form-label">الخدمة</label><select class="form-select" id="genService">${svcOpts}</select></div>
                    <div class="mb-3"><label class="form-label">الطبيب</label><select class="form-select" id="genDoctor"><option value="">-- افتراضي --</option>${docOpts}</select></div>
                    ${toothField}
                    <div class="mb-3"><label class="form-label">فترة الراحة (أيام)</label><input type="number" min="0" class="form-control" id="genRest" value="0"></div>
                    <div class="mb-3"><label class="form-label">متابعة بعد (أيام)</label><input type="number" min="0" class="form-control" id="genFollowup" value="7"></div>
                    <div class="mb-3"><label class="form-label">ملاحظات</label><textarea class="form-control" id="genNotes" rows="2"></textarea></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                    <button type="button" class="btn btn-primary" onclick="saveGenPlanItem()">حفظ</button>
                </div>
            </div>`;
            document.getElementById('toothEditBody').innerHTML = form;
            new bootstrap.Modal(document.getElementById('toothEditModal')).show();
        }

        function editPlan(planId) {
            const pl = <?php echo json_encode(array_column($tpPlans, null, 'id')); ?>[planId] || {};
            const deptOpts = departmentsList.map(d => '<option value="' + d.id + '"' + (d.id == pl.department_id ? ' selected' : '') + '>' + d.department_name + '</option>').join('');
            const docOpts = doctorsList2.map(d => '<option value="' + d.id + '"' + (d.id == pl.doctor_id ? ' selected' : '') + '>' + d.name + '</option>').join('');
            const form = `
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title">تعديل الخطة</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <input type="hidden" id="editPlanId" value="${planId}">
                    <div class="mb-3"><label class="form-label">اسم الخطة</label><input type="text" class="form-control" id="editPlanName" value="${pl.plan_name_ar || ''}"></div>
                    <div class="mb-3"><label class="form-label">القسم</label><select class="form-select" id="editPlanDept" onchange="filterDoctors('editPlanDoctor', this.value)">${deptOpts}</select></div>
                    <div class="mb-3"><label class="form-label">الطبيب المعد</label><select class="form-select" id="editPlanDoctor"><option value="">--</option>${docOpts}</select></div>
                    <div class="mb-3"><label class="form-label">تاريخ المباشرة</label><input type="date" class="form-control" id="editPlanStart" value="${pl.start_date || pl.created_date || ''}"></div>
                    <div class="mb-3"><label class="form-label">الحالة</label>
                        <select class="form-select" id="editPlanStatus">
                            <option value="ACTIVE" ${pl.status==='ACTIVE'?'selected':''}>ACTIVE</option>
                            <option value="COMPLETED" ${pl.status==='COMPLETED'?'selected':''}>COMPLETED</option>
                            <option value="CANCELLED" ${pl.status==='CANCELLED'?'selected':''}>CANCELLED</option>
                        </select>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                    <button type="button" class="btn btn-primary" onclick="savePlanEdit()">حفظ</button>
                </div>
            </div>`;
            document.getElementById('toothEditBody').innerHTML = form;
            filterDoctors('editPlanDoctor', document.getElementById('editPlanDept').value);
            document.getElementById('editPlanDoctor').value = pl.doctor_id || '';
            new bootstrap.Modal(document.getElementById('toothEditModal')).show();
        }

        function savePlanEdit() {
            const planId = document.getElementById('editPlanId').value;
            const name = document.getElementById('editPlanName').value;
            const dept = document.getElementById('editPlanDept').value;
            const doctor = document.getElementById('editPlanDoctor').value;
            const start = document.getElementById('editPlanStart').value;
            const status = document.getElementById('editPlanStatus').value;
            const csrfToken = document.querySelector('[name="csrf_token"]')?.value || '';
            const fd = new URLSearchParams({
                plan_id: planId,
                plan_name: name,
                department_id: dept,
                doctor_id: doctor,
                start_date: start,
                status: status,
                csrf_token: csrfToken
            });
            fetch('patients.php?action=tp_plan_edit', { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body: fd })
            .then(r=>r.json()).then(res => {
                if (res.success) location.reload();
                else alert('خطأ: ' + (res.message || 'فشل'));
            }).catch(e => alert('خطأ في الاتصال'));
        }

        function deletePlan(planId) {
            if (!confirm('حذف الخطة بالكامل؟')) return;
            const csrfToken = document.querySelector('[name="csrf_token"]')?.value || '';
            const fd = new URLSearchParams({ plan_id: planId, csrf_token: csrfToken });
            fetch('patients.php?action=tp_plan_delete', { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body: fd })
            .then(r=>r.json()).then(res => {
                if (res.success) location.reload();
                else alert('خطأ: ' + (res.message || 'فشل'));
            }).catch(e => alert('خطأ في الاتصال'));
        }

        function reorderItem(itemId, dir) {
            const csrfToken = document.querySelector('[name="csrf_token"]')?.value || '';
            const fd = new URLSearchParams({ item_id: itemId, direction: dir, csrf_token: csrfToken });
            fetch('patients.php?action=tp_item_reorder', { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body: fd })
            .then(r=>r.json()).then(res => {
                if (res.success) location.reload();
                else alert('خطأ: ' + (res.message || 'فشل'));
            }).catch(e => alert('خطأ في الاتصال'));
        }

        function toggleTimeline(planId) {
            const el = document.getElementById('planTimeline-' + planId);
            if (el) el.style.display = (el.style.display === 'none') ? 'block' : 'none';
        }

        function completePlanItem(itemId) {
            if (!confirm('تأكيد تنفيذ هذا الإجراء؟')) return;
            const csrfToken = document.querySelector('[name="csrf_token"]')?.value || '';
            const fd = new URLSearchParams({ item_id: itemId, csrf_token: csrfToken });
            fetch('patients.php?action=tp_item_complete', { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body: fd })
            .then(r=>r.json()).then(res => {
                if (res.success) location.reload();
                else alert('خطأ: ' + (res.message || 'فشل'));
            }).catch(e => alert('خطأ في الاتصال'));
        }

        function deletePlanItem(itemId) {
            if (!confirm('حذف هذا الإجراء؟')) return;
            const csrfToken = document.querySelector('[name="csrf_token"]')?.value || '';
            const fd = new URLSearchParams({ item_id: itemId, csrf_token: csrfToken });
            fetch('patients.php?action=tp_item_delete', { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body: fd })
            .then(r=>r.json()).then(res => {
                if (res.success) location.reload();
                else alert('خطأ: ' + (res.message || 'فشل'));
            }).catch(e => alert('خطأ في الاتصال'));
        }

        function editPlanItemGen(itemId, planId) {
            const it = planItems[itemId] || {};
            const deptId = planDepts[planId];
            const svcOpts = allServices.filter(s => !deptId || s.department_id == deptId).map(s => '<option value="' + s.id + '"' + (s.id == it.service_id ? ' selected' : '') + '>' + s.service_name_ar + ' ($' + s.price + ')</option>').join('');
            const docOpts = doctorsList2.filter(d => !deptId || d.department_id == deptId).map(d => '<option value="' + d.id + '"' + (d.id == it.assigned_doctor_id ? ' selected' : '') + '>' + d.name + '</option>').join('');
            const form = `
            <div class="modal-content">
                <div class="modal-header"><h5 class="modal-title">تعديل إجراء</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                <div class="modal-body">
                    <input type="hidden" id="genItemId" value="${itemId}">
                    <input type="hidden" id="genPlanId" value="${planId}">
                    <div class="mb-3"><label class="form-label">الخدمة</label><select class="form-select" id="genService">${svcOpts}</select></div>
                    <div class="mb-3"><label class="form-label">الطبيب</label><select class="form-select" id="genDoctor"><option value="">-- افتراضي --</option>${docOpts}</select></div>
                    ${deptId == 1 ? `<div class="mb-3"><label class="form-label">رقم السن (FDI)</label><input type="text" class="form-control" id="genTooth" value="${it.fdi_code || ''}"></div>` : ''}
                    <div class="mb-3"><label class="form-label">الأولوية</label>
                        <select class="form-select" id="genPriority">
                            <option value="HIGH" ${it.priority==='HIGH'?'selected':''}>عالية</option>
                            <option value="MEDIUM" ${it.priority==='MEDIUM'?'selected':''}>متوسطة</option>
                            <option value="LOW" ${it.priority==='LOW'?'selected':''}>منخفضة</option>
                        </select>
                    </div>
                    <div class="mb-3"><label class="form-label">التكلفة المقدرة</label><input type="number" step="0.01" class="form-control" id="genCost" value="${it.estimated_cost || ''}"></div>
                    <div class="mb-3"><label class="form-label">فترة الراحة (أيام)</label><input type="number" min="0" class="form-control" id="genRest" value="${it.rest_days || 0}"></div>
                    <div class="mb-3"><label class="form-label">متابعة بعد (أيام)</label><input type="number" min="0" class="form-control" id="genFollowup" value="${it.followup_days || 7}"></div>
                    <div class="mb-3"><label class="form-label">ملاحظات</label><textarea class="form-control" id="genNotes" rows="2">${it.notes || ''}</textarea></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                    <button type="button" class="btn btn-primary" onclick="saveGenPlanItemEdit()">حفظ</button>
                </div>
            </div>`;
            document.getElementById('toothEditBody').innerHTML = form;
            new bootstrap.Modal(document.getElementById('toothEditModal')).show();
        }

        function saveGenPlanItemEdit() {
            const itemId = document.getElementById('genItemId').value;
            const serviceId = document.getElementById('genService').value;
            const doctorId = document.getElementById('genDoctor').value;
            const priority = document.getElementById('genPriority').value;
            const cost = document.getElementById('genCost').value;
            const rest = document.getElementById('genRest').value;
            const followup = document.getElementById('genFollowup').value;
            const notes = document.getElementById('genNotes').value;
            const toothEl = document.getElementById('genTooth');
            const toothCode = toothEl ? toothEl.value.trim() : '';
            const csrfToken = document.querySelector('[name="csrf_token"]')?.value || '';
            const fd = new URLSearchParams({
                item_id: itemId,
                service_id: serviceId,
                tooth_code: toothCode,
                priority: priority,
                estimated_cost: cost,
                notes: notes,
                rest_days: rest,
                followup_days: followup,
                assigned_doctor_id: doctorId,
                csrf_token: csrfToken
            });
            fetch('patients.php?action=tp_item_edit', { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body: fd })
            .then(r=>r.json()).then(res => {
                if (res.success) location.reload();
                else alert('خطأ: ' + (res.message || 'فشل'));
            }).catch(e => alert('خطأ في الاتصال'));
        }

        function saveGenPlanItem() {
            const planId = document.getElementById('genPlanId').value;
            const serviceId = document.getElementById('genService').value;
            const doctorId = document.getElementById('genDoctor').value;
            const rest = document.getElementById('genRest').value;
            const followup = document.getElementById('genFollowup').value;
            const notes = document.getElementById('genNotes').value;
            const toothEl = document.getElementById('genTooth');
            const toothCode = toothEl ? toothEl.value.trim() : '';
            const csrfToken = document.querySelector('[name="csrf_token"]')?.value || '';
            const fd = new URLSearchParams({
                patient_id: <?php echo $patient['id']; ?>,
                plan_id: planId,
                service_id: serviceId,
                tooth_code: toothCode,
                priority: 'MEDIUM',
                estimated_cost: 0,
                notes: notes,
                rest_days: rest,
                followup_days: followup,
                assigned_doctor_id: doctorId,
                csrf_token: csrfToken
            });
            fetch('patients.php?action=tp_item_add', { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body: fd })
            .then(r=>r.json()).then(res => {
                if (res.success) location.reload();
                else alert('خطأ: ' + (res.message || 'فشل'));
            }).catch(e => alert('خطأ في الاتصال'));
        }
        </script>

        <!-- ==================== السجلات الطبية ==================== -->
        <div class="tab-pane fade <?php echo $activeTab == 'medical_records' ? 'show active' : ''; ?>" id="medical_records" role="tabpanel">
            <h5><i class="bi bi-file-medical text-primary me-2"></i>السجلات الطبية</h5>

            <!-- ======== سجل الأسنان (Dental Chart) ======== -->
            <div class="dental-chart-section">
                <div class="section-title"><i class="bi bi-eyedropper me-2"></i>مخطط الأسنان</div>
                
                <!-- أزرار التحكم -->
                <div class="dental-chart-controls">
                    <button class="btn btn-sm tp-btn btn-outline-secondary" onclick="zoomDentalChart('in')" title="تكبير">
                        <i class="bi bi-zoom-in"></i>
                    </button>
                    <button class="btn btn-sm tp-btn btn-outline-secondary" onclick="zoomDentalChart('out')" title="تصغير">
                        <i class="bi bi-zoom-out"></i>
                    </button>
                    <button class="btn btn-sm tp-btn btn-outline-secondary" onclick="zoomDentalChart('reset')" title="إعادة ضبط">
                        <i class="bi bi-arrow-counterclockwise"></i>
                    </button>
                    <span class="zoom-level" id="zoomLevel">100%</span>
                </div>
                
                <div class="tooth-type-tabs">
                    <button class="tooth-type-tab <?php echo $showDeciduous ? '' : 'active'; ?>" onclick="switchToothType('permanent', this)">
                        الأسنان الدائمة
                    </button>
                    <?php if ($showDeciduous): ?>
                    <button class="tooth-type-tab <?php echo $showDeciduous ? 'active' : ''; ?>" onclick="switchToothType('deciduous', this)">
                        الأسنان اللبنية
                    </button>
                    <?php endif; ?>
                </div>
                
                <div class="dental-chart-wrapper" id="dentalChartWrapper">
                    <div id="dentalChartContainer"></div>
                </div>
                <div id="dentalLegend" class="dental-legend"></div>
            </div>

            <?php if (empty($medicalRecords)): ?>
                <div class="empty-state"><i class="bi bi-file-text"></i><h5>لا توجد سجلات طبية</h5></div>
            <?php else: ?>
                <div class="accordion" id="medicalRecordsAccordion">
                    <?php foreach ($medicalRecords as $index => $record): ?>
                        <div class="accordion-item">
                            <h2 class="accordion-header">
                                <button class="accordion-button <?php echo $index > 0 ? 'collapsed' : ''; ?>" type="button" data-bs-toggle="collapse" data-bs-target="#collapseRecord<?php echo $record['id']; ?>">
                                    <div class="d-flex w-100 justify-content-between">
                                        <span><i class="bi bi-calendar3 me-2"></i><?php echo formatDate($record['record_date']); ?></span>
                                        <span class="system-badge info ms-3"><?php echo htmlspecialchars($record['record_number']); ?></span>
                                        <span class="ms-3">د. <?php echo htmlspecialchars($record['doctor_first_name'] . ' ' . ($record['doctor_last_name'] ?? '')); ?></span>
                                    </div>
                                </button>
                            </h2>
                            <div id="collapseRecord<?php echo $record['id']; ?>" class="accordion-collapse collapse <?php echo $index === 0 ? 'show' : ''; ?>">
                                <div class="accordion-body">
                                    <?php if (!empty($record['chief_complaint'])): ?>
                                        <div class="mb-3"><strong>الشكوى الرئيسية:</strong><br><?php echo nl2br(htmlspecialchars($record['chief_complaint'])); ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($record['diagnosis'])): ?>
                                        <div class="mb-3"><strong>التشخيص:</strong><br><?php echo nl2br(htmlspecialchars($record['diagnosis'])); ?></div>
                                    <?php endif; ?>
                                    <?php if (!empty($record['treatment_plan'])): ?>
                                        <div class="mb-3"><strong>خطة العلاج:</strong><br><?php echo nl2br(htmlspecialchars($record['treatment_plan'])); ?></div>
                                    <?php endif; ?>
                                    <div class="text-end">
                                        <a href="../medical_records/medical_records.php?action=view&id=<?php echo $record['id']; ?>" class="btn btn-sm tp-btn btn-outline-primary" target="_blank">عرض التفاصيل <i class="bi bi-arrow-left me-1"></i></a>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- ==================== الوصفات الطبية ==================== -->
        <div class="tab-pane fade <?php echo $activeTab == 'prescriptions' ? 'show active' : ''; ?>" id="prescriptions" role="tabpanel">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h5 class="mb-0"><i class="bi bi-capsule text-info me-2"></i>الوصفات الطبية</h5>
                <?php if (!empty($medicalRecords)): ?>
                    <a href="../../prescriptions/prescriptions.php?action=add&record_id=<?php echo $medicalRecords[0]['id']; ?>" class="btn btn-success btn-sm" target="_blank">
                        <i class="bi bi-plus-lg ms-1"></i>إضافة وصفة طبية
                    </a>
                <?php else: ?>
                    <button class="btn btn-secondary btn-sm" disabled title="يجب إنشاء سجل طبي أولاً">
                        <i class="bi bi-plus-lg ms-1"></i>إضافة وصفة طبية
                    </button>
                <?php endif; ?>
            </div>
            <?php if (empty($prescriptions)): ?>
                <div class="empty-state"><i class="bi bi-capsule"></i><h5>لا توجد وصفات طبية</h5></div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead><tr><th>رقم الوصفة</th><th>التاريخ</th><th>الطبيب</th><th>الحالة</th><th>عدد الأدوية</th><th>الإجراءات</th></tr></thead>
                        <tbody>
                            <?php foreach ($prescriptions as $prescription): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($prescription['prescription_number']); ?></strong></td>
                                    <td><?php echo formatDate($prescription['prescription_date']); ?></td>
                                    <td><?php echo htmlspecialchars($prescription['doctor_first_name'] . ' ' . ($prescription['doctor_last_name'] ?? '')); ?></td>
                                    <td><span class="system-badge <?php echo $prescription['status'] == 'ACTIVE' ? 'active' : 'disabled'; ?>"><?php echo $prescription['status']; ?></span></td>
                                    <td><?php echo $prescription['items_count'] ?? 0; ?></td>
                                    <td><a href="../../prescriptions/prescriptions.php?action=view&id=<?php echo $prescription['id']; ?>" class="btn btn-sm tp-btn btn-outline-primary" target="_blank"><i class="bi bi-eye"></i></a></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <!-- ==================== طلبات المختبر ==================== -->
        <div class="tab-pane fade <?php echo $activeTab == 'lab_requests' ? 'show active' : ''; ?>" id="lab_requests" role="tabpanel">
            <h5><i class="bi bi-microscope text-warning me-2"></i>طلبات المختبر</h5>
            <?php if (empty($labRequests)): ?>
                <div class="empty-state"><i class="bi bi-flask"></i><h5>لا توجد طلبات مختبر</h5></div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead><tr><th>رقم الطلب</th><th>التاريخ</th><th>نوع الطلب</th><th>المختبر</th><th>الحالة</th><th>الإجراءات</th></tr></thead>
                        <tbody>
                            <?php foreach ($labRequests as $request): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($request['request_number']); ?></strong></td>
                                    <td><?php echo formatDate($request['request_date']); ?></td>
                                    <td><?php echo $request['request_type']; ?></td>
                                    <td><?php echo htmlspecialchars($request['lab_name'] ?? '---'); ?></td>
                                    <td><span class="system-badge <?php echo $request['status'] == 'COMPLETED' ? 'active' : ($request['status'] == 'IN_PROGRESS' ? 'pending' : 'disabled'); ?>"><?php echo $request['status']; ?></span></td>
                                    <td><a href="../lab/lab_requests.php?action=view&id=<?php echo $request['id']; ?>" class="btn btn-sm tp-btn btn-outline-primary" target="_blank"><i class="bi bi-eye"></i></a></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <!-- ==================== المالية ==================== -->
        <div class="tab-pane fade <?php echo $activeTab == 'financial' ? 'show active' : ''; ?>" id="financial" role="tabpanel">
            <!-- ملخص مالي -->
            <div class="row mb-4 g-2">
                <div class="col-md">
                    <div class="card bg-light h-100">
                        <div class="card-body text-center py-3">
                            <h6 class="text-muted small mb-1">عدد الفواتير</h6>
                            <h3 class="mb-0"><?php echo $stats['invoices_count']; ?></h3>
                        </div>
                    </div>
                </div>
                <div class="col-md">
                    <div class="card bg-light h-100">
                        <div class="card-body text-center py-3">
                            <h6 class="text-muted small mb-1">الإجمالي</h6>
                            <h3 class="mb-0 text-primary"><?php echo formatCurrency($stats['total_amount']); ?></h3>
                        </div>
                    </div>
                </div>
                <div class="col-md">
                    <div class="card bg-light h-100">
                        <div class="card-body text-center py-3">
                            <h6 class="text-muted small mb-1">المدفوع</h6>
                            <h3 class="mb-0 text-success"><?php echo formatCurrency($stats['total_paid']); ?></h3>
                        </div>
                    </div>
                </div>
                <div class="col-md">
                    <div class="card bg-light h-100">
                        <div class="card-body text-center py-3">
                            <h6 class="text-muted small mb-1">المتبقي</h6>
                            <h3 class="mb-0 <?php echo $stats['total_remaining'] > 0 ? 'text-danger' : 'text-success'; ?>"><?php echo formatCurrency($stats['total_remaining']); ?></h3>
                        </div>
                    </div>
                </div>
                <div class="col-md">
                    <div class="card bg-light h-100">
                        <div class="card-body text-center py-3">
                            <h6 class="text-muted small mb-1">تحت الحساب</h6>
                            <h3 class="mb-0 text-info"><?php echo formatCurrency($creditBalance); ?></h3>
                        </div>
                    </div>
                </div>
            </div>
            
            <!-- الفواتير: تبويبان (غير مسددة / مسددة) -->
            <?php
            $unpaidInvoices = array_values(array_filter($invoices, function($inv) {
                return (float)($inv['remaining_amount'] ?? 0) > 0.001;
            }));
            $paidInvoices = array_values(array_filter($invoices, function($inv) {
                return (float)($inv['remaining_amount'] ?? 0) <= 0.001;
            }));
            $renderInvoiceTable = function(array $list) {
                if (empty($list)) {
                    return '<div class="empty-state"><i class="bi bi-receipt"></i><h5>لا توجد فواتير في هذا التصنيف</h5></div>';
                }
                $html = '<div class="table-responsive"><table class="table table-hover">'
                    . '<thead><tr><th>رقم الفاتورة</th><th>التاريخ</th><th>الإجمالي</th><th>المدفوع</th><th>المتبقي</th><th>الحالة</th><th>الإجراءات</th></tr></thead><tbody>';
                foreach ($list as $invoice) {
                    $badge = $invoice['status'] == 'PAID' ? 'active' : ($invoice['status'] == 'PARTIAL' ? 'pending' : 'disabled');
                    $by = !empty($invoice['created_by_name'])
                        ? '<br><small class="text-muted"><i class="bi bi-person-fill me-1"></i>' . htmlspecialchars($invoice['created_by_name']) . '</small>'
                        : '';
                    $html .= '<tr>'
                        . '<td><strong>' . htmlspecialchars($invoice['invoice_number']) . '</strong>' . $by . '</td>'
                        . '<td>' . formatDate($invoice['invoice_date']) . '</td>'
                        . '<td>' . formatCurrency($invoice['total_amount']) . '</td>'
                        . '<td class="text-success">' . formatCurrency($invoice['paid_amount']) . '</td>'
                        . '<td class="text-danger">' . formatCurrency($invoice['remaining_amount']) . '</td>'
                        . '<td><span class="system-badge ' . $badge . '">' . htmlspecialchars($invoice['status']) . '</span></td>'
                        . '<td><a href="../invoices/view_invoice.php?id=' . (int)$invoice['id'] . '" class="btn btn-sm tp-btn btn-outline-primary" target="_blank"><i class="bi bi-eye"></i></a></td>'
                        . '</tr>';
                }
                return $html . '</tbody></table></div>';
            };
            ?>
            <h5 class="mt-3 d-flex align-items-center gap-2">
                <i class="bi bi-receipt text-primary"></i>الفواتير - Invoices
                <span class="badge rounded-pill border text-primary"><?php echo count($invoices); ?></span>
            </h5>
            <ul class="nav nav-pills nav-fill mb-3" id="invoiceStatusTabs" role="tablist">
                <li class="nav-item" role="presentation">
                    <button class="nav-link active" id="unpaid-invoices-tab" data-bs-toggle="tab" data-bs-target="#unpaid-invoices" type="button" role="tab">
                        <i class="bi bi-hourglass-split me-1"></i>الفواتير غير المسددة
                        <span class="badge bg-warning text-dark ms-1"><?php echo count($unpaidInvoices); ?></span>
                    </button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link" id="paid-invoices-tab" data-bs-toggle="tab" data-bs-target="#paid-invoices" type="button" role="tab">
                        <i class="bi bi-check-circle me-1"></i>الفواتير المسددة
                        <span class="badge bg-success ms-1"><?php echo count($paidInvoices); ?></span>
                    </button>
                </li>
            </ul>
            <div class="tab-content" id="invoiceStatusContent">
                <div class="tab-pane fade show active" id="unpaid-invoices" role="tabpanel">
                    <?php echo $renderInvoiceTable($unpaidInvoices); ?>
                </div>
                <div class="tab-pane fade" id="paid-invoices" role="tabpanel">
                    <?php echo $renderInvoiceTable($paidInvoices); ?>
                </div>
            </div>
            
            <!-- المدفوعات -->
            <h5 class="mt-4"><i class="bi bi-cash-stack text-success me-2"></i>سندات القبض</h5>
            <?php if (empty($receivables)): ?>
                <div class="empty-state"><i class="bi bi-credit-card"></i><h5>لا توجد سندات قبض</h5></div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead><tr><th>رقم السند</th><th>التاريخ</th><th>المبلغ</th><th>طريقة الدفع</th><th>رقم الفاتورة</th><th>الإجراءات</th></tr></thead>
                        <tbody>
                            <?php foreach ($receivables as $receivable): ?>
                                <tr>
                                    <td><strong><?php echo htmlspecialchars($receivable['receipt_number'] ?? '---'); ?></strong>
                                        <?php if (!empty($receivable['advance_number']) && $receivable['advance_number'] !== ($receivable['receipt_number'] ?? '')): ?>
                                        <br><small class="text-muted">دفعة تحت الحساب: <?php echo htmlspecialchars($receivable['advance_number']); ?></small>
                                        <?php endif; ?>
                                        <?php if (!empty($receivable['created_by_name'])): ?>
                                        <br><small class="text-muted"><i class="bi bi-person-fill me-1"></i><?php echo htmlspecialchars($receivable['created_by_name']); ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo formatDate($receivable['payment_date'] ?? $receivable['created_at']); ?></td>
                                    <td class="text-success"><?php echo formatCurrency($receivable['amount_in_usd']); ?></td>
                                    <td><?php echo htmlspecialchars($receivable['method_name_ar'] ?? 'نقدي'); ?></td>
                                    <td><?php echo htmlspecialchars($receivable['inv_no'] ?? '---'); ?></td>
                                    <td><a href="../receivables/view.php?id=<?php echo $receivable['id']; ?>" class="btn btn-sm tp-btn btn-outline-primary" target="_blank"><i class="bi bi-eye"></i></a></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>

            <!-- الدفعات المقدمة (تحت الحساب) -->
            <h5 class="mt-4"><i class="bi bi-gem text-info me-2"></i>الدفعات المقدمة (تحت الحساب - Pre-payments)</h5>
            <?php if (empty($patientCredits)): ?>
                <div class="empty-state"><i class="bi bi-gem"></i><h5>لا توجد دفعات مقدمة</h5></div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover">
                        <thead><tr><th>#</th><th>رقم الدفعة (ADV)</th><th>تاريخ التسجيل</th><th>القيمة الأصلية</th><th>الرصيد المتبقي</th><th>الحالة</th><th>إجراءات</th></tr></thead>
                        <tbody>
                            <?php foreach ($patientCredits as $i => $credit): ?>
                                <tr>
                                    <td class="text-center"><?php echo $i + 1; ?></td>
                                    <td>
                                        <strong><?php echo htmlspecialchars($credit['advance_number'] ?? $credit['receipt_number'] ?? '---'); ?></strong>
                                        <?php if (!empty($credit['receipt_number']) && !empty($credit['advance_number']) && $credit['advance_number'] !== $credit['receipt_number']): ?>
                                        <br><small class="text-muted">سند قبض: <?php echo htmlspecialchars($credit['receipt_number']); ?></small>
                                        <?php endif; ?>
                                        <?php if (!empty($credit['created_by_name'])): ?>
                                        <br><small class="text-muted"><i class="bi bi-person-fill me-1"></i>أضاف: <?php echo htmlspecialchars($credit['created_by_name']); ?><?php echo !empty($credit['created_at']) ? ' • ' . formatDate($credit['created_at']) : ''; ?></small>
                                        <?php endif; ?>
                                        <?php if (!empty($credit['updated_by_name']) && $credit['updated_by_name'] !== $credit['created_by_name']): ?>
                                        <br><small class="text-muted"><i class="bi bi-pencil-fill me-1"></i>عدّل: <?php echo htmlspecialchars($credit['updated_by_name']); ?><?php echo !empty($credit['updated_at']) ? ' • ' . formatDate($credit['updated_at']) : ''; ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td><?php echo formatDate($credit['created_at']); ?></td>
                                    <td class="text-info"><?php echo formatCurrency($credit['credit_usd']); ?></td>
                                    <td class="text-info"><strong><?php echo formatCurrency($credit['remaining_usd']); ?></strong></td>
                                    <td><span class="system-badge <?php echo $credit['status'] == 'CONSUMED' ? 'disabled' : ($credit['status'] == 'PARTIAL' ? 'pending' : ($credit['status'] == 'CANCELLED' ? '' : 'info')); ?>" <?php echo $credit['status'] == 'CANCELLED' ? 'style="background:rgba(220,53,69,.15);color:#dc3545"' : ''; ?>><?php echo $credit['status'] === 'CANCELLED' ? 'ملغاة' : htmlspecialchars($credit['status']); ?></span></td>
<td>
                                         <?php if ($credit['status'] === 'ACTIVE' || $credit['status'] === 'PARTIAL'): ?>
<button type="button" class="btn btn-sm tp-btn btn-outline-primary me-1" title="تعديل الدفعة" data-bs-toggle="modal" data-bs-target="#editAdvanceCreditModal" onclick="fillEditAdvanceModal(<?php echo htmlspecialchars(json_encode($credit)); ?>)">
                                              <i class="bi bi-pencil"></i>
                                          </button>
                                          <?php if (isAdminOrAccountant()): ?>
                                          <button type="button" class="btn btn-sm me-1" style="color:#8b0000;border:1px solid #8b0000;background:#fff0f0;" title="استرجاع نقدي من الرصيد" data-bs-toggle="modal" data-bs-target="#refundAdvanceCreditModal" onclick="fillRefundAdvanceModal(<?php echo htmlspecialchars(json_encode($credit)); ?>)">
                                              <i class="bi bi-arrow-return-left"></i> استرجاع
                                          </button>
                                          <?php endif; ?>
                                          <?php if (((float)($credit['remaining_usd'] ?? 0)) > 0.001 && isAdminOrAccountant()): ?>
                                         <button type="button" class="btn btn-sm tp-btn btn-outline-success me-1" title="توزيع على الفواتير" data-bs-toggle="modal" data-bs-target="#distributeAdvanceCreditModal" onclick="fillDistributeAdvanceModal(<?php echo htmlspecialchars(json_encode($credit)); ?>, <?php echo (int)$patientId; ?>)">
                                             <i class="bi bi-arrow-down-right-circle"></i> توزيع
                                         </button>
                                         <?php endif; ?>
                                         <?php endif; ?>
                                         <?php if ($credit['status'] === 'ACTIVE'): ?>
                                         <form method="POST" action="patients.php?action=cancel_advance_credit&id=<?php echo $patientId; ?>" style="display:inline" onsubmit="return confirm('هل أنت متأكد من إلغاء هذه الدفعة تحت الحساب؟');">
                                             <input type="hidden" name="credit_id" value="<?php echo (int)$credit['id']; ?>">
                                             <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'] ?? ''); ?>">
                                             <div class="input-group input-group-sm">
                                                 <input type="text" class="form-control form-control-sm" name="cancel_reason" placeholder="سبب الإلغاء مطلوب" required maxlength="255">
                                                 <button type="submit" class="btn btn-sm tp-btn btn-outline-danger" title="إلغاء الدفعة"><i class="bi bi-x-circle"></i></button>
                                             </div>
                                         </form>
                                         <?php endif; ?>
                                     </td>
                                </tr>
                                <?php if (($credit['status'] ?? '') === 'CANCELLED' && !empty($credit['cancellation_reason'])): ?>
                                <tr class="table-danger">
                                    <td colspan="7">
                                        <small>
                                            <i class="bi bi-x-circle text-danger me-1"></i>
                                            <strong>سبب الإلغاء:</strong> <?php echo htmlspecialchars($credit['cancellation_reason']); ?>
                                            <?php if (!empty($credit['cancelled_at'])): ?>
                                                <span class="text-muted ms-2"><i class="far fa-clock me-1"></i><?php echo formatDate($credit['cancelled_at']); ?></span>
                                            <?php endif; ?>
                                        </small>
                                    </td>
                                </tr>
                                <?php endif; ?>
                                <?php if (!empty($creditConsumptions[$credit['id']])): ?>
                                <tr class="table-light">
                                    <td colspan="7">
                                        <small class="text-muted">استهلاك الرصيد:</small>
                                        <ul class="mb-0 ps-3">
<?php foreach ($creditConsumptions[$credit['id']] as $cons): ?>
                                    <li>
                                        <?php
                                        $isReversedCons = !empty($cons['reversed_at']);
                                        $consAmountHtml = '<strong' . ($isReversedCons ? ' class="text-decoration-line-through text-muted"' : '') . '>'
                                            . formatCurrency($cons['amount_usd']) . '</strong>';
                                        ?>
                                        <?php if ($isReversedCons): ?>
                                        <span class="badge bg-warning text-dark" title="أُلغي بسند قيد عكسي">↺ مُعكسي</span>
                                        <?php endif; ?>
                                        <?php if (!empty($cons['invoice_id'])): ?>
                                            <strong><?php echo htmlspecialchars($cons['receipt_number'] ?? '---'); ?></strong>
                                            — مبلغ <?php echo $consAmountHtml; ?>
                                            لصالح الفاتورة
                                            <a href="../invoices/view_invoice.php?id=<?php echo (int)$cons['invoice_id']; ?>" target="_blank">
                                                <?php echo htmlspecialchars($cons['invoice_number'] ?? '---'); ?>
                                            </a>
                                            بتاريخ <?php echo formatDate($cons['invoice_date'] ?? $cons['consumed_at']); ?>
                                            <?php if (!empty($cons['created_by_name'])): ?>
                                                <span class="text-muted"> — <i class="bi bi-person-fill me-1"></i><?php echo htmlspecialchars($cons['created_by_name']); ?></span>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <strong><?php echo htmlspecialchars($cons['receipt_number'] ?? '---'); ?></strong>
                                            — مبلغ <?php echo $consAmountHtml; ?>
                                            <span class="text-muted">صرف نقدي (سند صرف)</span>
                                            <?php if (!empty($cons['created_by_name'])): ?>
                                                <span class="text-muted"> — <i class="bi bi-person-fill me-1"></i><?php echo htmlspecialchars($cons['created_by_name']); ?></span>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                        <?php if ($isReversedCons): ?>
                                        <div class="small text-danger mt-1">
                                            <i class="bi bi-arrow-counterclockwise me-1"></i>
                                            عُكس بسند القيد العكسي
                                            <strong><?php echo htmlspecialchars($cons['reversal_receipt_number'] ?? ('#' . $cons['reversal_receipt_id'])); ?></strong>
                                            <?php if (!empty($cons['reversed_by_name'])): ?>
                                                — بواسطة <?php echo htmlspecialchars($cons['reversed_by_name']); ?>
                                            <?php endif; ?>
                                            <?php if (!empty($cons['reversed_at'])): ?>
                                                بتاريخ <?php echo formatDate($cons['reversed_at']); ?>
                                            <?php endif; ?>
                                            — <em>صافي الأثر على الرصيد = 0.00</em>
                                        </div>
                                        <?php endif; ?>
                                    </li>
                                <?php endforeach; ?>
                                        </ul>
                                    </td>
                                </tr>
                                <?php endif; ?>
                            <?php endforeach; ?>
                            <tr style="border-top: 2px solid #dee2e6;">
                                <td colspan="5" class="fw-bold">إجمالي الرصيد المتاح:</td>
                                <td class="fw-bold text-info"><?php echo formatCurrency($creditBalance); ?></td>
                                <td></td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

    <?php if (!empty($patientRefunds)): ?>
    <div class="mt-4">
        <h6 class="mb-2" style="color:#8b0000;font-weight:700;">
            <i class="bi bi-arrow-return-left me-1"></i> المرتجعات النقدية
            <span class="badge ms-1" style="background:#8b0000;color:#fff;"><?= count($patientRefunds) ?></span>
        </h6>
        <div class="table-responsive">
            <table class="table table-sm table-bordered mb-0" style="font-size:.82rem;">
                <thead>
                    <tr style="background:#f5e0e0;color:#8b0000;">
                        <th>سند الصرف</th><th>التاريخ</th><th>المبلغ المسترد</th>
                        <th>المعادل USD</th><th>البيان</th><th>الحالة</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($patientRefunds as $rf): ?>
                    <tr style="background:#fff5f5;">
                        <td><strong style="color:#8b0000;"><?= htmlspecialchars($rf['receipt_number'] ?? '—') ?></strong>
                            <?php if (!empty($rf['created_by_name'])): ?><br><small class="text-muted"><i class="bi bi-person-fill me-1"></i><?= htmlspecialchars($rf['created_by_name']) ?></small><?php endif; ?>
                        </td>
                        <td><?= date('Y/m/d', strtotime($rf['payment_date'])) ?></td>
                        <td style="color:#8b0000;font-weight:700;" dir="ltr"><?= number_format(abs((float)$rf['amount_paid']), 2) ?> <?= htmlspecialchars($rf['paid_currency']) ?></td>
                        <td dir="ltr" style="color:#8b0000;"><?= number_format(abs((float)$rf['amount_in_usd']), 2) ?> USD</td>
                        <td class="small text-muted"><?= htmlspecialchars(mb_strimwidth($rf['notes'] ?? '', 0, 50, '…')) ?></td>
                        <td><span class="oe-st <?= $rf['status'] === 'CANCELLED' ? 'rejected' : 'approved' ?>"><?= $rf['status'] === 'CANCELLED' ? 'ملغى' : 'مكتمل' ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

    <!-- مودال تسجيل دفعة تحت الحساب -->
    <div class="modal fade" id="advanceCreditModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="POST" action="patients.php?action=add_advance_credit&id=<?php echo $patientId; ?>">
                    <div class="modal-header bg-info text-white">
                        <h5 class="modal-title"><i class="bi bi-gem me-2"></i>تسجيل دفعة تحت الحساب</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'] ?? ''); ?>">
                        <div class="row g-2 mb-2">
                            <div class="col-md-6">
                                <label class="form-label small">💵 المبلغ</label>
                                <input type="number" step="0.01" class="form-control form-control-sm" name="paid_amount" id="ac_paid" value="0.00" oninput="calcAdvanceEquiv()" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small">العملة</label>
                                <select class="form-select form-select-sm" name="paid_currency" id="ac_currency" onchange="onAcCurrencyChange()">
                                    <?php try { $cs = $pdo->query("SELECT currency_code FROM currencies WHERE is_active=1 ORDER BY is_primary DESC, currency_code"); while ($c = $cs->fetch(PDO::FETCH_ASSOC)) echo "<option value='{$c['currency_code']}'>{$c['currency_code']}</option>"; } catch (Exception $e) { echo "<option value='USD'>USD</option>"; } ?>
                                </select>
                            </div>
                        </div>
                        <div class="row g-2 mb-2">
                            <div class="col-md-6">
                                <label class="form-label small">💱 سعر الصرف</label>
                                <input type="number" step="0.0001" class="form-control form-control-sm" name="exchange_rate" id="ac_rate" value="1.0000" oninput="calcAdvanceEquiv()">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small">💲 المعادل USD</label>
                                <input type="number" step="0.01" class="form-control form-control-sm" name="equivalent_usd" id="ac_equiv" value="0.00">
                            </div>
                        </div>
                        <div class="mb-2">
                            <label class="form-label small">💳 طريقة الدفع</label>
                            <select class="form-select form-select-sm" name="payment_method_id">
                                <?php $pmStmt = $pdo->query("SELECT id, method_name_ar FROM payment_methods WHERE is_active=1 LIMIT 10"); while ($pm = $pmStmt->fetch(PDO::FETCH_ASSOC)) echo "<option value='{$pm['id']}'>" . htmlspecialchars($pm['method_name_ar']) . "</option>"; ?>
                            </select>
                        </div>
                        <div class="mb-2">
                            <label class="form-label small">📝 ملاحظات</label>
                            <textarea class="form-control form-control-sm" name="notes" rows="2" placeholder="اختياري"></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                        <button type="submit" class="btn btn-info"><i class="bi bi-check me-1"></i>تسجيل الرصيد</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- مودال تعديل دفعة تحت الحساب -->
    <div class="modal fade" id="editAdvanceCreditModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="POST" action="patients.php?action=edit_advance_credit&id=<?php echo $patientId; ?>">
                    <div class="modal-header bg-warning text-dark">
                        <h5 class="modal-title"><i class="bi bi-pencil me-2"></i>تعديل دفعة تحت الحساب</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'] ?? ''); ?>">
                        <input type="hidden" name="credit_id" id="edit_ac_credit_id">
                        <div class="row g-2 mb-2">
                            <div class="col-md-6">
                                <label class="form-label small">💵 المبلغ</label>
                                <input type="number" step="0.01" class="form-control form-control-sm" name="paid_amount" id="edit_ac_paid" value="0.00" oninput="calcEditAdvanceEquiv()" required>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small">العملة</label>
                                <select class="form-select form-select-sm" name="paid_currency" id="edit_ac_currency" onchange="onEditAcCurrencyChange()">
                                    <?php try { $cs = $pdo->query("SELECT currency_code FROM currencies WHERE is_active=1 ORDER BY is_primary DESC, currency_code"); while ($c = $cs->fetch(PDO::FETCH_ASSOC)) echo "<option value='{$c['currency_code']}'>{$c['currency_code']}</option>"; } catch (Exception $e) { echo "<option value='USD'>USD</option>"; } ?>
                                </select>
                            </div>
                        </div>
                        <div class="row g-2 mb-2">
                            <div class="col-md-6">
                                <label class="form-label small">💱 سعر الصرف</label>
                                <input type="number" step="0.0001" class="form-control form-control-sm" name="exchange_rate" id="edit_ac_rate" value="1.0000" oninput="calcEditAdvanceEquiv()">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label small">💲 المعادل USD</label>
                                <input type="number" step="0.01" class="form-control form-control-sm" name="equivalent_usd" id="edit_ac_equiv" value="0.00" required>
                            </div>
                        </div>
                        <div class="mb-2">
                            <label class="form-label small">💳 طريقة الدفع</label>
                            <select class="form-select form-select-sm" name="payment_method_id" id="edit_ac_method">
                                <?php $pmStmt = $pdo->query("SELECT id, method_name_ar FROM payment_methods WHERE is_active=1 LIMIT 10"); while ($pm = $pmStmt->fetch(PDO::FETCH_ASSOC)) echo "<option value='{$pm['id']}'>" . htmlspecialchars($pm['method_name_ar']) . "</option>"; ?>
                            </select>
                        </div>
                        <div class="mb-2">
                            <label class="form-label small">📝 ملاحظات</label>
                            <textarea class="form-control form-control-sm" name="notes" id="edit_ac_notes" rows="2" placeholder="اختياري"></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                        <button type="submit" class="btn btn-warning"><i class="bi bi-check me-1"></i>حفظ التعديل</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- مودال توزيع دفعة تحت الحساب على الفواتير -->
    <div class="modal fade" id="distributeAdvanceCreditModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <form method="POST" action="patients.php?action=distribute_advance_credit&id=<?php echo $patientId; ?>">
                    <div class="modal-header bg-success text-white">
                        <h5 class="modal-title"><i class="bi bi-arrow-down-right-circle me-2"></i>توزيع دفعة تحت الحساب على الفواتير</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'] ?? ''); ?>">
                        <input type="hidden" name="credit_id" id="dist_ac_credit_id">
                        <div id="dist_ac_credit_selector_wrap" class="mb-3 d-none">
                            <label class="form-label fw-bold">الدفعة تحت الحساب:</label>
                            <select id="dist_ac_credit_selector" class="form-select form-select-sm">
                                <option value="">-- اختر دفعة --</option>
                                <?php foreach ($patientCreditsActive as $pc): ?>
                                <option value="<?php echo (int)$pc['id']; ?>"><?php echo htmlspecialchars($pc['advance_number'] ?? $pc['receipt_number'] ?? '#' . $pc['id']); ?> — متبقي <?php echo formatCurrency($pc['remaining_usd']); ?> USD</option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="alert alert-info small mb-3">
                            <div class="row">
                                <div class="col-md-6"><strong>الرصيد المتاح:</strong> <span id="dist_ac_available" class="text-success fw-bold">0.00 USD</span></div>
                                <div class="col-md-6"><strong>المجموع المخصص:</strong> <span id="dist_ac_total" class="text-primary fw-bold">0.00 USD</span></div>
                            </div>
                        </div>
                        <div class="table-responsive" style="max-height: 400px;">
                            <table class="table table-sm table-hover">
                                <thead class="table-light sticky-top">
                                    <tr>
                                        <th style="width:40px;">تحديد</th>
                                        <th>رقم الفاتورة</th>
                                        <th>التاريخ</th>
                                        <th>الإجمالي</th>
                                        <th>المدفوع</th>
                                        <th class="text-end">المتبقي</th>
                                        <th style="width:100px;">تخصيص</th>
                                    </tr>
                                </thead>
                                <tbody id="dist_ac_invoice_rows">
                                    <tr><td colspan="7" class="text-center text-muted py-3">جاري تحميل الفواتير...</td></tr>
                                </tbody>
                            </table>
                        </div>
                        <div id="dist_ac_no_invoices" class="text-center text-muted py-3 d-none">لا توجد فواتير غير مسددة لهذا المريض</div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إغلاق</button>
                        <button type="submit" class="btn btn-success" id="dist_ac_submit_btn" disabled><i class="bi bi-check me-1"></i>تطبيق التوزيع</button>
                    </div>
                </form>
            </div>
</div>
</div>

    <!-- ==================== استرداد دفعة تحت الحساب ==================== -->
    <div class="modal fade" id="refundAdvanceCreditModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <form method="POST" action="patients.php?action=refund_advance_credit&id=<?php echo $patientId; ?>">
                    <div class="modal-header bg-danger text-white">
                        <h5 class="modal-title"><i class="bi bi-cash-coin me-2"></i>صرف دفعة تحت الحساب بموجب سند مالي</h5>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'] ?? ''); ?>">
                        <input type="hidden" name="credit_id" id="refund_credit_id">
                        <div class="mb-3">
                            <label class="form-label">المبلغ (USD):</label>
                            <input type="number" step="0.01" min="0" class="form-control form-control-sm" id="refund_amount" name="refund_amount" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">العملة:</label>
                            <select class="form-select form-select-sm" id="refund_currency" name="refund_currency">
                                <option value="USD">USD</option>
                                <option value="SAR">SAR</option>
                                <option value="EGP">EGP</option>
                                <option value="GBP">GBP</option>
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">سعر الصرف:</label>
                            <input type="number" step="0.0001" min="0.0001" class="form-control form-control-sm" id="refund_rate" name="refund_rate" value="1" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">ملاحظات:</label>
                            <textarea class="form-control form-control-sm" id="refund_notes" name="notes" rows="2" placeholder="سبب الصرف"></textarea>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إغلاق</button>
                        <button type="submit" class="btn btn-danger"><i class="bi bi-check me-1"></i> صرف بموجب سند مالي</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- ==================== التعويضات السنية ==================== -->
    <div class="tab-pane fade <?php echo $activeTab == 'prosthetics' ? 'show active' : ''; ?>" id="prosthetics" role="tabpanel">
    <h5><i class="bi bi-gear text-info me-2"></i>طلبات التعويضات السنية</h5>
    <?php if (empty($prostheticOrders)): ?>
        <div class="empty-state">
            <i class="bi bi-gear"></i>
            <h5>لا توجد طلبات تعويضات</h5>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover">
                <thead>
                    <tr>
                        <th>رقم الطلب</th>
                        <th>التاريخ</th>
                        <th>نوع التعويض</th>
                        <th>المختبر</th>
                        <th>الحالة</th>
                        <th>السعر</th>
                        <th>الإجراءات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($prostheticOrders as $order): ?>
                        <tr>
                            <td><strong><?php echo htmlspecialchars($order['request_number'] ?? $order['order_number'] ?? '---'); ?></strong></td>
                            <td><?php echo formatDate($order['request_date'] ?? $order['order_date'] ?? ''); ?></td>
                            <td><?php echo htmlspecialchars($order['service_type_name'] ?? $order['prosthetic_type_name'] ?? '---'); ?></td>
                            <td><?php echo htmlspecialchars($order['lab_name'] ?? 'مخبر داخلي'); ?></td>
                            <td>
                                <?php
                                $statusClasses = ['REQUESTED' => 'disabled', 'SENT_TO_LAB' => 'info', 'IN_PROGRESS' => 'pending', 'READY' => 'info', 'DELIVERED' => 'active', 'CANCELLED' => 'inactive'];
                                ?>
                                <span class="system-badge <?php echo $statusClasses[$order['status']] ?? 'disabled'; ?>">
                                    <?php echo $statusTexts[$order['status']] ?? $order['status']; ?>
                                </span>
                            </td>
                            <td><?php echo formatCurrency($order['selling_price'] ?? 0); ?></td>
                            <td>
                                <a href="../prosthetics/prosthetics.php?action=view&id=<?php echo $order['id']; ?>" class="btn btn-sm tp-btn btn-outline-primary" target="_blank">
                                    <i class="bi bi-eye"></i>
                                </a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

        <!-- ==================== الملفات ==================== -->
        <div class="tab-pane fade <?php echo $activeTab == 'files' ? 'show active' : ''; ?>" id="files" role="tabpanel">
            <?php echo csrfField(); ?>
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h5><i class="bi bi-folder text-primary me-2"></i>ملفات المريض</h5>
                <?php if (hasPermission('patients', 'allow_edit')): ?>
                    <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#uploadFileModal">
                        <i class="bi bi-cloud-upload me-1"></i>رفع ملف
                    </button>
                <?php endif; ?>
            </div>

            <?php
            $linkedFiles = array_filter($patientFiles, fn($f) => !empty($f['visit_id']));
            $unlinkedFiles = array_filter($patientFiles, fn($f) => empty($f['visit_id']));
            $imgExts = ['jpg','jpeg','png','gif','webp'];
            function renderFileThumb($file, $basePath, $imgExts) {
                $ext = strtolower(pathinfo($file['file_path'], PATHINFO_EXTENSION));
                echo '<div style="position:relative;">';
                echo '<a href="' . $basePath . $file['file_path'] . '" target="_blank" class="text-decoration-none d-block">';
                echo '<div class="file-thumb" style="width:100px;height:100px;border:1px solid #dee2e6;border-radius:8px;overflow:hidden;display:flex;flex-direction:column;align-items:center;justify-content:center;background:#f8f9fa;position:relative;">';
                if (in_array($ext, $imgExts)) {
                    echo '<img src="' . $basePath . $file['file_path'] . '" alt="" style="width:100%;height:100%;object-fit:cover;">';
                } else {
                    $icon = 'bi bi-file-earmark';
                    if ($ext === 'pdf') $icon = 'bi bi-file-earmark-pdf';
                    elseif (in_array($ext, ['zip','rar','7z'])) $icon = 'bi bi-file-earmark-zip';
                    elseif (in_array($ext, ['doc','docx'])) $icon = 'bi bi-file-earmark-word';
                    elseif (in_array($ext, ['xls','xlsx'])) $icon = 'bi bi-file-earmark-excel';
                    elseif (in_array($ext, ['dcm','dicom'])) $icon = 'bi bi-radioactive';
                    echo '<i class="' . $icon . '" style="font-size:2rem;color:#6c757d;"></i>';
                    echo '<span style="font-size:10px;color:#6c757d;max-width:90px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;text-align:center;padding:0 4px;">' . htmlspecialchars($file['original_name']) . '</span>';
                }
                echo '</div>';
                echo '</a>';
                echo '<div style="position:absolute;top:-6px;left:-6px;display:flex;gap:2px;">';
                if (hasPermission('patients', 'allow_delete') || (strtolower((string)($_SESSION['role_key'] ?? '')) === 'doctor')) {
                    echo '<button class="btn btn-sm tp-btn btn-outline-danger rounded-circle p-0 delete-file-btn" data-file-id="' . $file['id'] . '" data-file-name="' . htmlspecialchars($file['original_name'], ENT_QUOTES) . '" style="width:22px;height:22px;font-size:12px;line-height:1;" title="حذف">&times;</button>';
                }
                echo '</div>';
                echo '<div style="font-size:11px;color:#495057;text-align:center;max-width:100px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;margin-top:2px;">' . htmlspecialchars($file['original_name']) . '</div>';
                echo '</div>';
            }
            ?>

            <!-- Upload Modal -->
            <?php if (hasPermission('patients', 'allow_edit')): ?>
            <div class="modal fade" id="uploadFileModal" tabindex="-1">
                <div class="modal-dialog">
                    <div class="modal-content">
                        <form action="templates/process_upload.php" method="POST" enctype="multipart/form-data">
                            <div class="modal-header"><h5 class="modal-title"><i class="bi bi-cloud-arrow-up me-2"></i>رفع ملف جديد</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
                            <div class="modal-body">
                                <input type="hidden" name="patient_id" value="<?php echo $patientId; ?>">
                                <?php echo csrfField(); ?>
                                <div class="mb-3">
                                    <label class="form-label">اختر الملف <span class="text-danger">*</span></label>
                                    <input type="file" name="patient_file" class="form-control" required accept=".jpg,.jpeg,.png,.gif,.pdf,.doc,.docx,.xls,.xlsx,.txt,.zip,.rar,.dcm,.dicom">
                                    <small class="text-muted">الحد الأقصى: 100 ميجابايت</small>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">بيان حول الملف</label>
                                    <textarea name="description" class="form-control" rows="2" placeholder="محتوى الملف، الغرض منه..."></textarea>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                                <button type="submit" class="btn btn-primary"><i class="bi bi-cloud-upload me-2"></i>رفع</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Linked files -->
            <div class="card shadow mb-4">
                <div class="card-header bg-info text-white"><h6 class="mb-0"><i class="bi bi-link-45deg me-2"></i>الملفات المرتبطة بزيارة</h6></div>
                <div class="card-body">
                    <?php
                    $linkedVals = array_values($linkedFiles);
                    if (empty($linkedVals)): ?>
                        <div class="text-center py-3"><i class="bi bi-folder2-open" style="font-size:2rem;color:#6c757d;"></i><p class="text-muted mt-2 mb-0">لا توجد ملفات مرتبطة بزيارة</p></div>
                    <?php else: ?>
                        <div class="d-flex flex-wrap gap-3">
                            <?php foreach ($linkedVals as $file) renderFileThumb($file, $fileUrlBase, $imgExts); ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Unlinked files -->
            <div class="card shadow">
                <div class="card-header bg-secondary text-white"><h6 class="mb-0"><i class="bi bi-unlink me-2"></i>ملفات غير مرتبطة</h6></div>
                <div class="card-body">
                    <?php
                    $unlinkedVals = array_values($unlinkedFiles);
                    if (empty($unlinkedVals)): ?>
                        <div class="text-center py-3"><i class="bi bi-folder2-open" style="font-size:2rem;color:#6c757d;"></i><p class="text-muted mt-2 mb-0">جميع الملفات مرتبطة بزيارة</p></div>
                    <?php else: ?>
                        <div class="d-flex flex-wrap gap-3">
                            <?php foreach ($unlinkedVals as $file) renderFileThumb($file, $fileUrlBase, $imgExts); ?>
                        </div>
                    <?php endif; ?>
                </div>
                </div>
            </div>
        <!-- ==================== العلامات الحيوية والمتابعة ==================== -->
        <div class="tab-pane fade <?php echo $activeTab == 'vitals' ? 'show active' : ''; ?>" id="vitals" role="tabpanel">
            <ul class="nav nav-pills mb-3" id="vitalsSubTabs" role="tablist">
                <li class="nav-item" role="presentation">
                    <button class="nav-link active" data-bs-toggle="pill" data-bs-target="#subvital-clinical" type="button" role="tab"><i class="bi bi-activity me-1"></i>العلامات الحيوية</button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link" data-bs-toggle="pill" data-bs-target="#subvital-profile" type="button" role="tab"><i class="bi bi-person-vcard me-1"></i>الملف الغذائي</button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link" data-bs-toggle="pill" data-bs-target="#subvital-nutrition-plan" type="button" role="tab"><i class="bi bi-calculator me-1"></i>الحسابات الغذائية</button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link" data-bs-toggle="pill" data-bs-target="#subvital-measurements" type="button" role="tab"><i class="bi bi-rulers me-1"></i>القياسات</button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link" data-bs-toggle="pill" data-bs-target="#subvital-bio" type="button" role="tab"><i class="bi bi-droplet-half me-1"></i>التحاليل</button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link" data-bs-toggle="pill" data-bs-target="#subvital-nutrition" type="button" role="tab"><i class="bi bi-egg-fried me-1"></i>التغذية</button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link" data-bs-toggle="pill" data-bs-target="#subvital-activity" type="button" role="tab"><i class="bi bi-bicycle me-1"></i>النشاط</button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link" data-bs-toggle="pill" data-bs-target="#subvital-wellness" type="button" role="tab"><i class="bi bi-emoji-neutral me-1"></i>المؤشرات</button>
                </li>
                <li class="nav-item" role="presentation">
                    <button class="nav-link" data-bs-toggle="pill" data-bs-target="#subvital-photos" type="button" role="tab"><i class="bi bi-camera me-1"></i>الصور الشهرية</button>
                </li>
            </ul>

            <div class="tab-content">
                <!-- 1) العلامات الحيوية الأساسية -->
                <div class="tab-pane fade show active" id="subvital-clinical" role="tabpanel">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="mb-0">العلامات الحيوية الأساسية</h6>
                        <?php if (hasPermission('patients', 'allow_edit')): ?>
                            <button type="button" class="btn btn-danger btn-sm" data-bs-toggle="modal" data-bs-target="#addVitalsModal">
                                <i class="bi bi-plus-lg me-1"></i>تسجيل علامات حيوية
                            </button>
                        <?php endif; ?>
                    </div>
                    <?php if (empty($vitals)): ?>
                        <div class="empty-state"><i class="bi bi-activity"></i><h6>لا توجد علامات حيوية مسجّلة</h6></div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle">
                                <thead>
                                    <tr>
                                        <th>التاريخ</th>
                                        <th>الضغط (mmHg)</th>
                                        <th>النبض</th>
                                        <th>الحرارة (°C)</th>
                                        <th>الوزن (kg)</th>
                                        <th>الطول (cm)</th>
                                        <th>التنفّس/د</th>
                                        <th>SpO₂</th>
                                        <th>بواسطة</th>
                                        <th>ملاحظات</th>
                                        <?php if (hasPermission('patients', 'allow_edit')): ?><th>إجراءات</th><?php endif; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($vitals as $v): ?>
                                    <tr>
                                        <td><?php echo formatDateTime($v['recorded_at']); ?></td>
                                        <td><?php echo ($v['systolic'] !== null ? (int)$v['systolic'] . '/' . (int)$v['diastolic'] : '---'); ?></td>
                                        <td><?php echo $v['pulse'] !== null ? (int)$v['pulse'] : '---'; ?></td>
                                        <td><?php echo $v['temperature'] !== null ? $v['temperature'] : '---'; ?></td>
                                        <td><?php echo $v['weight'] !== null ? $v['weight'] : '---'; ?></td>
                                        <td><?php echo $v['height'] !== null ? $v['height'] : '---'; ?></td>
                                        <td><?php echo $v['respiratory_rate'] !== null ? (int)$v['respiratory_rate'] : '---'; ?></td>
                                        <td><?php echo $v['oxygen_saturation'] !== null ? (int)$v['oxygen_saturation'] . '%' : '---'; ?></td>
                                        <td><?php echo htmlspecialchars($v['recorded_by_name'] ?? '---'); ?></td>
                                        <td><?php echo nl2br(htmlspecialchars($v['notes'] ?? '')); ?></td>
                                        <?php if (hasPermission('patients', 'allow_edit')): ?>
                                        <td class="text-nowrap">
                                            <button type="button" class="btn btn-outline-primary btn-sm py-0 px-1" title="تعديل" data-action="patients.php?action=edit_vital&id=<?php echo $patientId; ?>" data-id="<?php echo (int)$v['id']; ?>" data-title="تعديل العلامات الحيوية" data-field-recorded_at="<?php echo date('Y-m-d\TH:i', strtotime($v['recorded_at'])); ?>" data-field-systolic="<?php echo $v['systolic']; ?>" data-field-diastolic="<?php echo $v['diastolic']; ?>" data-field-pulse="<?php echo $v['pulse']; ?>" data-field-temperature="<?php echo $v['temperature']; ?>" data-field-weight="<?php echo $v['weight']; ?>" data-field-height="<?php echo $v['height']; ?>" data-field-respiratory_rate="<?php echo $v['respiratory_rate']; ?>" data-field-oxygen_saturation="<?php echo $v['oxygen_saturation']; ?>" data-field-notes="<?php echo htmlspecialchars($v['notes'] ?? '', ENT_QUOTES); ?>" onclick="openEditRecordModal(this, 'addVitalsModal')"><i class="bi bi-pencil"></i></button>
                                            <form action="patients.php?action=delete_vital&id=<?php echo $patientId; ?>" method="POST" class="d-inline" onsubmit="return confirm('حذف هذا السجل؟');">
                                                <?php echo csrfField(); ?>
                                                <input type="hidden" name="record_id" value="<?php echo (int)$v['id']; ?>">
                                                <button type="submit" class="btn btn-outline-danger btn-sm py-0 px-1" title="حذف"><i class="bi bi-trash"></i></button>
                                            </form>
                                        </td>
                                        <?php endif; ?>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- 2) الملف الغذائي الأساسي -->
                <div class="tab-pane fade" id="subvital-profile" role="tabpanel">
                    <div class="row g-3">
                        <div class="col-md-5">
                            <div class="card h-100">
                                <div class="card-header bg-white"><i class="bi bi-person-vcard me-1"></i>معلومات أساسية</div>
                                <div class="card-body small">
                                    <ul class="list-unstyled mb-0">
                                        <li class="mb-2"><span class="text-muted">العمر:</span> <strong><?php echo $patientAge < 100 ? $patientAge . ' سنة' : 'غير محدد'; ?></strong></li>
                                        <li class="mb-2"><span class="text-muted">الجنس:</span> <strong><?php echo $patient['gender'] == 'FEMALE' ? 'أنثى' : 'ذكر'; ?></strong></li>
                                        <li class="mb-2"><span class="text-muted">الطول:</span> <strong><?php echo $latestHeight !== null ? $latestHeight . ' سم' : 'غير مسجّل'; ?></strong></li>
                                        <li class="mb-2"><span class="text-muted">الوزن الحالي:</span> <strong><?php echo $latestWeight !== null ? $latestWeight . ' كغ' : 'غير مسجّل'; ?></strong></li>
                                        <li class="mb-2"><span class="text-muted">التاريخ الطبي:</span><br><?php echo nl2br(htmlspecialchars($patient['medical_history'] ?? '—')); ?></li>
                                        <li class="mb-2"><span class="text-muted">الأدوية الحالية:</span><br><?php echo nl2br(htmlspecialchars($patient['current_medications'] ?? '—')); ?></li>
                                        <li><span class="text-muted">الحساسية:</span><br><?php echo nl2br(htmlspecialchars($patient['allergies'] ?? '—')); ?></li>
                                    </ul>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-7">
                            <?php if (hasPermission('patients', 'allow_edit')): ?>
                            <form action="patients.php?action=save_health_profile&id=<?php echo $patientId; ?>" method="POST">
                                <?php echo csrfField(); ?>
                                <div class="card">
                                    <div class="card-header bg-white"><i class="bi bi-clipboard2-pulse me-1"></i>الملف الغذائي — الهدف والخطة</div>
                                    <div class="card-body">
                                        <div class="row g-2">
                                            <div class="col-md-6">
                                                <label class="form-label">الوزن المستهدف (كغ)</label>
                                                <input type="number" step="0.01" min="0" name="target_weight" class="form-control" placeholder="70" value="<?php echo htmlspecialchars($healthProfile['target_weight'] ?? ''); ?>">
                                            </div>
                                            <div class="col-md-6">
                                                <label class="form-label">مستوى النشاط الوظيفي</label>
                                                <select name="activity_level" class="form-select">
                                                    <option value="">— اختر —</option>
                                                    <?php $profileActivity = $healthProfile['activity_level'] ?? ''; ?>
                                                    <option value="SEDENTARY" <?php echo $profileActivity == 'SEDENTARY' ? 'selected' : ''; ?>>مكتبي (قليل الحركة)</option>
                                                    <option value="LIGHT" <?php echo $profileActivity == 'LIGHT' ? 'selected' : ''; ?>>حركة خفيفة</option>
                                                    <option value="MODERATE" <?php echo $profileActivity == 'MODERATE' ? 'selected' : ''; ?>>حركة متوسطة</option>
                                                    <option value="ACTIVE" <?php echo $profileActivity == 'ACTIVE' ? 'selected' : ''; ?>>نشيط</option>
                                                    <option value="HEAVY" <?php echo $profileActivity == 'HEAVY' ? 'selected' : ''; ?>>نشاط مجهد</option>
                                                </select>
                                            </div>
                                            <div class="col-12">
                                                <label class="form-label">الأمراض المزمنة</label>
                                                <div class="d-flex flex-wrap gap-3">
                                                    <div class="form-check">
                                                        <input class="form-check-input" type="checkbox" name="diseases[]" value="diabetes" id="disease-diabetes" <?php echo in_array('diabetes', $profileDiseases) ? 'checked' : ''; ?>>
                                                        <label class="form-check-label" for="disease-diabetes">السكري</label>
                                                    </div>
                                                    <div class="form-check">
                                                        <input class="form-check-input" type="checkbox" name="diseases[]" value="renal" id="disease-renal" <?php echo in_array('renal', $profileDiseases) ? 'checked' : ''; ?>>
                                                        <label class="form-check-label" for="disease-renal">مشاكل الكلى</label>
                                                    </div>
                                                    <div class="form-check">
                                                        <input class="form-check-input" type="checkbox" name="diseases[]" value="heart" id="disease-heart" <?php echo in_array('heart', $profileDiseases) ? 'checked' : ''; ?>>
                                                        <label class="form-check-label" for="disease-heart">أمراض القلب</label>
                                                    </div>
                                                    <div class="form-check">
                                                        <input class="form-check-input" type="checkbox" name="diseases[]" value="hypertension" id="disease-hypertension" <?php echo in_array('hypertension', $profileDiseases) ? 'checked' : ''; ?>>
                                                        <label class="form-check-label" for="disease-hypertension">ارتفاع ضغط الدم</label>
                                                    </div>
                                                    <div class="form-check">
                                                        <input class="form-check-input" type="checkbox" name="diseases[]" value="gallbladder" id="disease-gallbladder" <?php echo in_array('gallbladder', $profileDiseases) ? 'checked' : ''; ?>>
                                                        <label class="form-check-label" for="disease-gallbladder">مشاكل المرارة</label>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="col-12">
                                                <label class="form-label">الهدف الغذائي</label>
                                                <textarea name="dietary_goal" class="form-control" rows="2"><?php echo htmlspecialchars($healthProfile['dietary_goal'] ?? ''); ?></textarea>
                                            </div>
                                            <div class="col-12">
                                                <label class="form-label">ملاحظات</label>
                                                <textarea name="notes" class="form-control" rows="2"><?php echo htmlspecialchars($healthProfile['notes'] ?? ''); ?></textarea>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="card-footer bg-white text-end">
                                        <button type="submit" class="btn btn-danger btn-sm"><i class="bi bi-save me-1"></i>حفظ الملف الغذائي</button>
                                    </div>
                                </div>
                            </form>
                            <?php else: ?>
                            <div class="empty-state"><h6>لا تملك صلاحية تعديل الملف الغذائي</h6></div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- 2.5) الحسابات الغذائية -->
                <div class="tab-pane fade" id="subvital-nutrition-plan" role="tabpanel">
                    <?php
                    $goalLabels = ['LOSE' => 'إنقاص الوزن', 'GAIN' => 'زيادة الوزن / بناء العضلات', 'MAINTAIN' => 'المحافظة على الوزن'];
                    $bmiBadge = 'secondary';
                    if (isset($nutritionPlan['bmi_category'])) {
                        $bmiBadge = ($nutritionPlan['bmi_category'] === 'نحافة' || $nutritionPlan['bmi_category'] === 'زيادة وزن') ? 'warning text-dark'
                            : ($nutritionPlan['bmi_category'] === 'طبيعي' ? 'success' : 'danger');
                    }
                    ?>
                    <?php if (!$nutritionPlan['available']): ?>
                        <div class="empty-state">
                            <i class="bi bi-calculator"></i>
                            <h6>البيانات غير مكتملة لحساب الخطة الغذائية</h6>
                            <p class="text-muted mb-0">أكمل: الوزن والطول في «القياسات»، ومستوى النشاط والوزن المستهدف في «الملف الغذائي»، وتاريخ الميلاد في بيانات المريض.</p>
                        </div>
                    <?php else: ?>
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h6 class="mb-0"><i class="bi bi-calculator me-1 text-danger"></i>الخطة الغذائية المحسوبة (Mifflin-St Jeor)</h6>
                            <span class="badge bg-danger">الهدف: <?php echo $goalLabels[$nutritionPlan['goal']] ?? $nutritionPlan['goal']; ?></span>
                        </div>
                        <div class="row g-2 mb-3">
                            <div class="col-6 col-md-4 col-lg-2">
                                <div class="card h-100 text-center">
                                    <div class="card-body p-2">
                                        <div class="small text-muted">مؤشر كتلة الجسم</div>
                                        <div class="fs-4 fw-bold"><?php echo $nutritionPlan['bmi']; ?></div>
                                        <span class="badge bg-<?php echo $bmiBadge; ?>"><?php echo $nutritionPlan['bmi_category']; ?></span>
                                    </div>
                                </div>
                            </div>
                            <div class="col-6 col-md-4 col-lg-2">
                                <div class="card h-100 text-center">
                                    <div class="card-body p-2">
                                        <div class="small text-muted">BMR</div>
                                        <div class="fs-4 fw-bold text-primary"><?php echo $nutritionPlan['bmr']; ?></div>
                                        <div class="small text-muted">سعرة/يوم</div>
                                    </div>
                                </div>
                            </div>
                            <div class="col-6 col-md-4 col-lg-2">
                                <div class="card h-100 text-center">
                                    <div class="card-body p-2">
                                        <div class="small text-muted">TDEE</div>
                                        <div class="fs-4 fw-bold text-primary"><?php echo $nutritionPlan['tdee']; ?></div>
                                        <div class="small text-muted">سعرة/يوم</div>
                                    </div>
                                </div>
                            </div>
                            <div class="col-6 col-md-4 col-lg-3">
                                <div class="card h-100 text-center">
                                    <div class="card-body p-2">
                                        <div class="small text-muted">السعرات المستهدفة</div>
                                        <div class="fs-4 fw-bold text-danger"><?php echo $nutritionPlan['target_calories']; ?></div>
                                        <div class="small text-muted">سعرة/يوم<?php echo $nutritionPlan['estimated_duration_days'] ? ' — لمدة ≈ ' . ceil($nutritionPlan['estimated_duration_days'] / 7) . ' أسبوع' : ''; ?></div>
                                    </div>
                                </div>
                            </div>
                            <div class="col-6 col-md-4 col-lg-2">
                                <div class="card h-100 text-center">
                                    <div class="card-body p-2">
                                        <div class="small text-muted">الماء الموصى به</div>
                                        <div class="fs-4 fw-bold text-info"><?php echo $nutritionPlan['water_l']; ?></div>
                                        <div class="small text-muted">لتر/يوم</div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php if (!empty($nutritionPlan['macros'])): ?>
                        <div class="card mb-3">
                            <div class="card-body">
                                <h6 class="card-title mb-3"><i class="bi bi-pie-chart me-1"></i>توزيع الماكروز</h6>
                                <?php $m = $nutritionPlan['macros']; ?>
                                <div class="progress mb-2" style="height:18px;">
                                    <div class="progress-bar bg-danger" style="width:<?php echo $m['protein_pct']; ?>%">بروتين <?php echo $m['protein_pct']; ?>%</div>
                                    <div class="progress-bar bg-warning" style="width:<?php echo $m['fat_pct']; ?>%">دهون <?php echo $m['fat_pct']; ?>%</div>
                                    <div class="progress-bar bg-success" style="width:<?php echo $m['carbs_pct']; ?>%">كربوهيدرات <?php echo $m['carbs_pct']; ?>%</div>
                                </div>
                                <div class="row text-center mt-3">
                                    <div class="col-4"><div class="fs-5 fw-bold text-danger"><?php echo $m['protein_g']; ?> غ</div><small class="text-muted">بروتين/يوم</small></div>
                                    <div class="col-4"><div class="fs-5 fw-bold text-warning"><?php echo $m['fat_g']; ?> غ</div><small class="text-muted">دهون/يوم</small></div>
                                    <div class="col-4"><div class="fs-5 fw-bold text-success"><?php echo $m['carbs_g']; ?> غ</div><small class="text-muted">كربوهيدرات/يوم</small></div>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>
                        <?php if (!empty($nutritionPlan['exercise'])): ?>
                        <div class="card mb-3">
                            <div class="card-body">
                                <h6 class="card-title mb-2"><i class="bi bi-bicycle me-1"></i>خطة النشاط البدني</h6>
                                <p class="mb-2"><strong><?php echo $nutritionPlan['exercise']['summary']; ?></strong></p>
                                <?php if (!empty($nutritionPlan['special_recommendations'])): ?>
                                <ul class="mb-0 small">
                                    <?php foreach ($nutritionPlan['special_recommendations'] as $rec): ?>
                                        <li><?php echo htmlspecialchars($rec); ?></li>
                                    <?php endforeach; ?>
                                </ul>
                                <?php endif; ?>
                            </div>
                        </div>
                        <?php endif; ?>
                        <?php if (!empty($nutritionPlan['abdomen_risk'])): ?>
                        <div class="alert alert-info py-2 mb-3">
                            <i class="bi bi-rulers me-1"></i><?php echo htmlspecialchars($nutritionPlan['abdomen_risk']); ?>
                        </div>
                        <?php endif; ?>
                        <?php if (!empty($nutritionPlan['disease_recommendations'])): ?>
                        <div class="alert alert-warning py-2 mb-3">
                            <i class="bi bi-clipboard2-pulse me-1"></i><strong>توصيات حسب الأمراض:</strong>
                            <ul class="mb-0 mt-1">
                                <?php foreach ($nutritionPlan['disease_recommendations'] as $rec): ?>
                                    <li><?php echo htmlspecialchars($rec); ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                        <?php endif; ?>
                        <?php if (!empty($nutritionPlan['warnings'])): ?>
                        <div class="alert alert-danger py-2 mb-0">
                            <i class="bi bi-exclamation-triangle me-1"></i>
                            <ul class="mb-0">
                                <?php foreach ($nutritionPlan['warnings'] as $w): ?>
                                    <li><?php echo htmlspecialchars($w); ?></li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>

                <!-- 3) القياسات الفيزيائية -->
                <div class="tab-pane fade" id="subvital-measurements" role="tabpanel">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="mb-0"><i class="bi bi-rulers me-1 text-danger"></i>القياسات الفيزيائية (أسبوعياً أو كل أسبوعين)</h6>
                        <?php if (hasPermission('patients', 'allow_edit')): ?>
                            <button type="button" class="btn btn-danger btn-sm" data-bs-toggle="modal" data-bs-target="#addBodyMeasurementModal">
                                <i class="bi bi-plus-lg me-1"></i>تسجيل قياسات
                            </button>
                        <?php endif; ?>
                    </div>
                    <?php
                    $chartW = 760; $chartH = 210; $chartPad = 38;
                    $wTrend = bodyTrendPoints($bodyMeasurements, 'weight', $chartW, $chartH, $chartPad);
                    $fTrend = bodyTrendPoints($bodyMeasurements, 'body_fat_pct', $chartW, $chartH, $chartPad);
                    $aTrend = bodyTrendPoints($bodyMeasurements, 'abdomen', $chartW, $chartH, $chartPad);
                    $chartDates = [];
                    foreach ($bodyMeasurements as $bm) {
                        if ($bm['weight'] !== null || $bm['body_fat_pct'] !== null || $bm['abdomen'] !== null) { $chartDates[] = $bm['measured_at']; }
                    }
                    $hasChart = ($wTrend !== null || $fTrend !== null || $aTrend !== null);
                    ?>
                    <?php if ($hasChart): ?>
                    <div class="card mb-3">
                        <div class="card-body">
                            <h6 class="card-title mb-2"><i class="bi bi-graph-up me-1"></i>اتجاه الوزن ونسبة الدهون</h6>
                            <svg viewBox="0 0 <?php echo $chartW; ?> <?php echo $chartH; ?>" class="w-100" style="max-height:240px;">
                                <?php for ($gi = 1; $gi <= 3; $gi++): $gridY = $chartPad + (($chartH - 2 * $chartPad) * $gi / 4); ?>
                                    <line x1="<?php echo $chartPad; ?>" y1="<?php echo $gridY; ?>" x2="<?php echo $chartW - $chartPad; ?>" y2="<?php echo $gridY; ?>" stroke="#e9ecef" stroke-width="1"/>
                                <?php endfor; ?>
                                <?php if ($wTrend): ?><polyline points="<?php echo $wTrend['points']; ?>" fill="none" stroke="#dc3545" stroke-width="2.5"/><?php endif; ?>
                                <?php if ($fTrend): ?><polyline points="<?php echo $fTrend['points']; ?>" fill="none" stroke="#0d6efd" stroke-width="2" stroke-dasharray="5,4"/><?php endif; ?>
                                <?php if ($aTrend): ?><polyline points="<?php echo $aTrend['points']; ?>" fill="none" stroke="#198754" stroke-width="2" stroke-dasharray="2,3"/><?php endif; ?>
                                <?php
                                $dateCount = count($chartDates);
                                $labelIdx = [0, intdiv($dateCount, 2), $dateCount - 1];
                                foreach ($labelIdx as $li) {
                                    if (isset($chartDates[$li])) {
                                        $lx = $chartPad + (($chartW - 2 * $chartPad) * ($li / max($dateCount - 1, 1)));
                                        echo '<text x="' . $lx . '" y="' . ($chartH - 10) . '" text-anchor="middle" font-size="11" fill="#6c757d">' . date('d/m', strtotime($chartDates[$li])) . '</text>';
                                    }
                                }
                                ?>
                                <?php if ($wTrend): ?>
                                    <text x="<?php echo $chartPad - 6; ?>" y="<?php echo $chartPad + 4; ?>" text-anchor="end" font-size="10" fill="#dc3545"><?php echo $wTrend['max']; ?></text>
                                    <text x="<?php echo $chartPad - 6; ?>" y="<?php echo $chartH - $chartPad + 14; ?>" text-anchor="end" font-size="10" fill="#dc3545"><?php echo $wTrend['min']; ?></text>
                                <?php endif; ?>
                            </svg>
                            <div class="small text-muted mt-2">
                                <span class="text-danger">●</span> الوزن (kg)
                                <span class="text-primary ms-3">●</span> نسبة الدهون (%)
                                <span class="text-success ms-3">●</span> محيط البطن (سم)
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                    <?php if (empty($bodyMeasurements)): ?>
                        <div class="empty-state"><i class="bi bi-rulers"></i><h6>لا توجد قياسات مسجّلة — سجّل قياسين على الأقل لعرض الرسم البياني</h6></div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle table-sm">
                                <thead>
                                    <tr>
                                        <th>التاريخ</th>
                                        <th>الوزن</th>
                                        <th>الطول</th>
                                        <th>الخصر</th>
                                        <th>البطن</th>
                                        <th>الأرداف</th>
                                        <th>الصدر</th>
                                        <th>الذراع</th>
                                        <th>الفخذ</th>
                                        <th>الدهون%</th>
                                        <th>SMM</th>
                                        <th>ماء داخل</th>
                                        <th>ماء خارج</th>
                                        <th>بواسطة</th>
                                        <?php if (hasPermission('patients', 'allow_edit')): ?><th>إجراءات</th><?php endif; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach (array_reverse($bodyMeasurements) as $bm): ?>
                                    <tr>
                                        <td><?php echo formatDateTime($bm['measured_at']); ?></td>
                                        <td><?php echo $bm['weight'] !== null ? $bm['weight'] : '—'; ?></td>
                                        <td><?php echo $bm['height'] !== null ? $bm['height'] : '—'; ?></td>
                                        <td><?php echo $bm['waist'] !== null ? $bm['waist'] : '—'; ?></td>
                                        <td><?php echo $bm['abdomen'] !== null ? $bm['abdomen'] : '—'; ?></td>
                                        <td><?php echo $bm['hips'] !== null ? $bm['hips'] : '—'; ?></td>
                                        <td><?php echo $bm['chest'] !== null ? $bm['chest'] : '—'; ?></td>
                                        <td><?php echo $bm['arm'] !== null ? $bm['arm'] : '—'; ?></td>
                                        <td><?php echo $bm['thigh'] !== null ? $bm['thigh'] : '—'; ?></td>
                                        <td><?php echo $bm['body_fat_pct'] !== null ? $bm['body_fat_pct'] . '%' : '—'; ?></td>
                                        <td><?php echo $bm['smm'] !== null ? $bm['smm'] : '—'; ?></td>
                                        <td><?php echo $bm['water_intra'] !== null ? $bm['water_intra'] : '—'; ?></td>
                                        <td><?php echo $bm['water_extra'] !== null ? $bm['water_extra'] : '—'; ?></td>
                                        <td><?php echo htmlspecialchars($bm['recorded_by_name'] ?? '—'); ?></td>
                                        <?php if (hasPermission('patients', 'allow_edit')): ?>
                                        <td class="text-nowrap">
                                            <button type="button" class="btn btn-outline-primary btn-sm py-0 px-1" title="تعديل" data-action="patients.php?action=edit_body_measurement&id=<?php echo $patientId; ?>" data-id="<?php echo (int)$bm['id']; ?>" data-title="تعديل قياسات الجسم" data-field-measured_at="<?php echo date('Y-m-d\TH:i', strtotime($bm['measured_at'])); ?>" data-field-weight="<?php echo $bm['weight']; ?>" data-field-height="<?php echo $bm['height']; ?>" data-field-waist="<?php echo $bm['waist']; ?>" data-field-abdomen="<?php echo $bm['abdomen']; ?>" data-field-hips="<?php echo $bm['hips']; ?>" data-field-chest="<?php echo $bm['chest']; ?>" data-field-arm="<?php echo $bm['arm']; ?>" data-field-thigh="<?php echo $bm['thigh']; ?>" data-field-body_fat_pct="<?php echo $bm['body_fat_pct']; ?>" data-field-smm="<?php echo $bm['smm']; ?>" data-field-water_intra="<?php echo $bm['water_intra']; ?>" data-field-water_extra="<?php echo $bm['water_extra']; ?>" data-field-notes="<?php echo htmlspecialchars($bm['notes'] ?? '', ENT_QUOTES); ?>" onclick="openEditRecordModal(this, 'addBodyMeasurementModal')"><i class="bi bi-pencil"></i></button>
                                            <form action="patients.php?action=delete_body_measurement&id=<?php echo $patientId; ?>" method="POST" class="d-inline" onsubmit="return confirm('حذف هذا السجل؟');">
                                                <?php echo csrfField(); ?>
                                                <input type="hidden" name="record_id" value="<?php echo (int)$bm['id']; ?>">
                                                <button type="submit" class="btn btn-outline-danger btn-sm py-0 px-1" title="حذف"><i class="bi bi-trash"></i></button>
                                            </form>
                                        </td>
                                        <?php endif; ?>
                                    </tr>
                                    <?php if (!empty($bm['notes'])): ?>
                                    <tr class="visit-files-row"><td colspan="15" class="small text-muted"><?php echo nl2br(htmlspecialchars($bm['notes'])); ?></td></tr>
                                    <?php endif; ?>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- 4) التحاليل الحيوية -->
                <div class="tab-pane fade" id="subvital-bio" role="tabpanel">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="mb-0"><i class="bi bi-droplet-half me-1 text-danger"></i>التحاليل الحيوية (شهرياً / كل 3 أشهر)</h6>
                        <?php if (hasPermission('patients', 'allow_edit')): ?>
                            <button type="button" class="btn btn-danger btn-sm" data-bs-toggle="modal" data-bs-target="#addBioResultModal">
                                <i class="bi bi-plus-lg me-1"></i>تسجيل تحاليل
                            </button>
                        <?php endif; ?>
                    </div>
                    <?php if (empty($bioResults)): ?>
                        <div class="empty-state"><i class="bi bi-droplet-half"></i><h6>لا توجد نتائج تحاليل مسجّلة</h6></div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle table-sm">
                                <thead>
                                    <tr>
                                        <th>التاريخ</th>
                                        <th>سكر صائم</th>
                                        <th>سكر فاطر</th>
                                        <th>كوليسترول</th>
                                        <th>LDL</th>
                                        <th>HDL</th>
                                        <th>دهون ثلاثية</th>
                                        <th>TSH</th>
                                        <th>T3</th>
                                        <th>T4</th>
                                        <th>فيتامين D</th>
                                        <th>B12</th>
                                        <th>فيريتين</th>
                                        <th>كورتيزول</th>
                                        <th>HOMA-IR</th>
                                        <th>بواسطة</th>
                                        <?php if (hasPermission('patients', 'allow_edit')): ?><th>إجراءات</th><?php endif; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($bioResults as $br): ?>
                                    <tr>
                                        <td><?php echo formatDateTime($br['tested_at']); ?></td>
                                        <td><?php echo $br['fasting_glucose'] !== null ? $br['fasting_glucose'] : '—'; ?></td>
                                        <td><?php echo $br['postprandial_glucose'] !== null ? $br['postprandial_glucose'] : '—'; ?></td>
                                        <td><?php echo $br['cholesterol_total'] !== null ? $br['cholesterol_total'] : '—'; ?></td>
                                        <td><?php echo $br['ldl'] !== null ? $br['ldl'] : '—'; ?></td>
                                        <td><?php echo $br['hdl'] !== null ? $br['hdl'] : '—'; ?></td>
                                        <td><?php echo $br['triglycerides'] !== null ? $br['triglycerides'] : '—'; ?></td>
                                        <td><?php echo $br['tsh'] !== null ? $br['tsh'] : '—'; ?></td>
                                        <td><?php echo $br['t3'] !== null ? $br['t3'] : '—'; ?></td>
                                        <td><?php echo $br['t4'] !== null ? $br['t4'] : '—'; ?></td>
                                        <td><?php echo $br['vit_d'] !== null ? $br['vit_d'] : '—'; ?></td>
                                        <td><?php echo $br['vit_b12'] !== null ? $br['vit_b12'] : '—'; ?></td>
                                        <td><?php echo $br['ferritin'] !== null ? $br['ferritin'] : '—'; ?></td>
                                        <td><?php echo $br['cortisol'] !== null ? $br['cortisol'] : '—'; ?></td>
                                        <td><?php echo $br['homa_ir'] !== null ? $br['homa_ir'] : '—'; ?></td>
                                        <td><?php echo htmlspecialchars($br['recorded_by_name'] ?? '—'); ?></td>
                                        <?php if (hasPermission('patients', 'allow_edit')): ?>
                                        <td class="text-nowrap">
                                            <button type="button" class="btn btn-outline-primary btn-sm py-0 px-1" title="تعديل" data-action="patients.php?action=edit_bio_result&id=<?php echo $patientId; ?>" data-id="<?php echo (int)$br['id']; ?>" data-title="تعديل نتائج التحاليل" data-field-tested_at="<?php echo date('Y-m-d\TH:i', strtotime($br['tested_at'])); ?>" data-field-fasting_glucose="<?php echo $br['fasting_glucose']; ?>" data-field-postprandial_glucose="<?php echo $br['postprandial_glucose']; ?>" data-field-cholesterol_total="<?php echo $br['cholesterol_total']; ?>" data-field-ldl="<?php echo $br['ldl']; ?>" data-field-hdl="<?php echo $br['hdl']; ?>" data-field-triglycerides="<?php echo $br['triglycerides']; ?>" data-field-tsh="<?php echo $br['tsh']; ?>" data-field-t3="<?php echo $br['t3']; ?>" data-field-t4="<?php echo $br['t4']; ?>" data-field-vit_d="<?php echo $br['vit_d']; ?>" data-field-vit_b12="<?php echo $br['vit_b12']; ?>" data-field-ferritin="<?php echo $br['ferritin']; ?>" data-field-cortisol="<?php echo $br['cortisol']; ?>" data-field-homa_ir="<?php echo $br['homa_ir']; ?>" data-field-notes="<?php echo htmlspecialchars($br['notes'] ?? '', ENT_QUOTES); ?>" onclick="openEditRecordModal(this, 'addBioResultModal')"><i class="bi bi-pencil"></i></button>
                                            <form action="patients.php?action=delete_bio_result&id=<?php echo $patientId; ?>" method="POST" class="d-inline" onsubmit="return confirm('حذف هذا السجل؟');">
                                                <?php echo csrfField(); ?>
                                                <input type="hidden" name="record_id" value="<?php echo (int)$br['id']; ?>">
                                                <button type="submit" class="btn btn-outline-danger btn-sm py-0 px-1" title="حذف"><i class="bi bi-trash"></i></button>
                                            </form>
                                        </td>
                                        <?php endif; ?>
                                    </tr>
                                    <?php if (!empty($br['notes'])): ?>
                                    <tr class="visit-files-row"><td colspan="17" class="small text-muted"><?php echo nl2br(htmlspecialchars($br['notes'])); ?></td></tr>
                                    <?php endif; ?>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- 5) التغذية اليومية -->
                <div class="tab-pane fade" id="subvital-nutrition" role="tabpanel">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="mb-0"><i class="bi bi-egg-fried me-1 text-danger"></i>التغذية اليومية</h6>
                        <?php if (hasPermission('patients', 'allow_edit')): ?>
                            <button type="button" class="btn btn-danger btn-sm" data-bs-toggle="modal" data-bs-target="#addNutritionLogModal">
                                <i class="bi bi-plus-lg me-1"></i>تسجيل يومي
                            </button>
                        <?php endif; ?>
                    </div>
                    <?php if (empty($nutritionLogs)): ?>
                        <div class="empty-state"><i class="bi bi-egg-fried"></i><h6>لا توجد سجلات تغذية</h6></div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle table-sm">
                                <thead>
                                    <tr>
                                        <th>التاريخ</th>
                                        <th>سعرات</th>
                                        <th>بروتين (غ)</th>
                                        <th>كارب (غ)</th>
                                        <th>دهون (غ)</th>
                                        <th>ألياف (غ)</th>
                                        <th>ماء (ل)</th>
                                        <th>وجبات</th>
                                        <th>صيام (س)</th>
                                        <th>نوم (س)</th>
                                        <th>جودة النوم</th>
                                        <th>بواسطة</th>
                                        <?php if (hasPermission('patients', 'allow_edit')): ?><th>إجراءات</th><?php endif; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php
                                    $sleepQualityLabels = ['BAD' => 'سيئة', 'FAIR' => 'متوسطة', 'GOOD' => 'جيدة', 'EXCELLENT' => 'ممتازة'];
                                    foreach ($nutritionLogs as $nl): ?>
                                    <tr>
                                        <td><?php echo date('d/m/Y', strtotime($nl['log_date'])); ?></td>
                                        <td><?php echo $nl['calories'] !== null ? $nl['calories'] : '—'; ?></td>
                                        <td><?php echo $nl['protein_g'] !== null ? $nl['protein_g'] : '—'; ?></td>
                                        <td><?php echo $nl['carbs_g'] !== null ? $nl['carbs_g'] : '—'; ?></td>
                                        <td><?php echo $nl['fat_g'] !== null ? $nl['fat_g'] : '—'; ?></td>
                                        <td><?php echo $nl['fiber_g'] !== null ? $nl['fiber_g'] : '—'; ?></td>
                                        <td><?php echo $nl['water_l'] !== null ? $nl['water_l'] : '—'; ?></td>
                                        <td><?php echo $nl['meals_count'] !== null ? $nl['meals_count'] : '—'; ?></td>
                                        <td><?php echo $nl['fasting_hours'] !== null ? $nl['fasting_hours'] : '—'; ?></td>
                                        <td><?php echo $nl['sleep_hours'] !== null ? $nl['sleep_hours'] : '—'; ?></td>
                                        <td><?php echo $nl['sleep_quality'] ? ($sleepQualityLabels[$nl['sleep_quality']] ?? $nl['sleep_quality']) : '—'; ?></td>
                                        <td><?php echo htmlspecialchars($nl['recorded_by_name'] ?? '—'); ?></td>
                                        <?php if (hasPermission('patients', 'allow_edit')): ?>
                                        <td class="text-nowrap">
                                            <button type="button" class="btn btn-outline-primary btn-sm py-0 px-1" title="تعديل" data-action="patients.php?action=edit_nutrition_log&id=<?php echo $patientId; ?>" data-id="<?php echo (int)$nl['id']; ?>" data-title="تعديل سجل التغذية" data-field-log_date="<?php echo date('Y-m-d', strtotime($nl['log_date'])); ?>" data-field-calories="<?php echo $nl['calories']; ?>" data-field-protein_g="<?php echo $nl['protein_g']; ?>" data-field-carbs_g="<?php echo $nl['carbs_g']; ?>" data-field-fat_g="<?php echo $nl['fat_g']; ?>" data-field-fiber_g="<?php echo $nl['fiber_g']; ?>" data-field-water_l="<?php echo $nl['water_l']; ?>" data-field-meals_count="<?php echo $nl['meals_count']; ?>" data-field-fasting_hours="<?php echo $nl['fasting_hours']; ?>" data-field-sleep_hours="<?php echo $nl['sleep_hours']; ?>" data-field-sleep_quality="<?php echo $nl['sleep_quality']; ?>" data-field-notes="<?php echo htmlspecialchars($nl['notes'] ?? '', ENT_QUOTES); ?>" onclick="openEditRecordModal(this, 'addNutritionLogModal')"><i class="bi bi-pencil"></i></button>
                                            <form action="patients.php?action=delete_nutrition_log&id=<?php echo $patientId; ?>" method="POST" class="d-inline" onsubmit="return confirm('حذف هذا السجل؟');">
                                                <?php echo csrfField(); ?>
                                                <input type="hidden" name="record_id" value="<?php echo (int)$nl['id']; ?>">
                                                <button type="submit" class="btn btn-outline-danger btn-sm py-0 px-1" title="حذف"><i class="bi bi-trash"></i></button>
                                            </form>
                                        </td>
                                        <?php endif; ?>
                                    </tr>
                                    <?php if (!empty($nl['notes'])): ?>
                                    <tr class="visit-files-row"><td colspan="13" class="small text-muted"><?php echo nl2br(htmlspecialchars($nl['notes'])); ?></td></tr>
                                    <?php endif; ?>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- 6) النشاط البدني -->
                <div class="tab-pane fade" id="subvital-activity" role="tabpanel">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="mb-0"><i class="bi bi-bicycle me-1 text-danger"></i>النشاط البدني (أسبوعياً)</h6>
                        <?php if (hasPermission('patients', 'allow_edit')): ?>
                            <button type="button" class="btn btn-danger btn-sm" data-bs-toggle="modal" data-bs-target="#addActivityLogModal">
                                <i class="bi bi-plus-lg me-1"></i>تسجيل نشاط
                            </button>
                        <?php endif; ?>
                    </div>
                    <?php if (empty($activityLogs)): ?>
                        <div class="empty-state"><i class="bi bi-bicycle"></i><h6>لا توجد سجلات نشاط</h6></div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle table-sm">
                                <thead>
                                    <tr>
                                        <th>التاريخ</th>
                                        <th>خطوات</th>
                                        <th>النوع</th>
                                        <th>المدة (د)</th>
                                        <th>مرات/أسبوع</th>
                                        <th>نبض راحة</th>
                                        <th>نبض تمرين</th>
                                        <th>قوة القبضة (كغ)</th>
                                        <th>بواسطة</th>
                                        <?php if (hasPermission('patients', 'allow_edit')): ?><th>إجراءات</th><?php endif; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php
                                    $exerciseTypeLabels = ['AEROBIC' => 'هوائي', 'RESISTANCE' => 'مقاومة', 'MIXED' => 'مزيج'];
                                    foreach ($activityLogs as $al): ?>
                                    <tr>
                                        <td><?php echo date('d/m/Y', strtotime($al['log_date'])); ?></td>
                                        <td><?php echo $al['steps'] !== null ? number_format($al['steps']) : '—'; ?></td>
                                        <td><?php echo $al['exercise_type'] ? ($exerciseTypeLabels[$al['exercise_type']] ?? $al['exercise_type']) : '—'; ?></td>
                                        <td><?php echo $al['exercise_duration_min'] !== null ? $al['exercise_duration_min'] : '—'; ?></td>
                                        <td><?php echo $al['sessions_per_week'] !== null ? $al['sessions_per_week'] : '—'; ?></td>
                                        <td><?php echo $al['resting_hr'] !== null ? $al['resting_hr'] : '—'; ?></td>
                                        <td><?php echo $al['exercise_hr'] !== null ? $al['exercise_hr'] : '—'; ?></td>
                                        <td><?php echo $al['grip_strength_kg'] !== null ? $al['grip_strength_kg'] : '—'; ?></td>
                                        <td><?php echo htmlspecialchars($al['recorded_by_name'] ?? '—'); ?></td>
                                        <?php if (hasPermission('patients', 'allow_edit')): ?>
                                        <td class="text-nowrap">
                                            <button type="button" class="btn btn-outline-primary btn-sm py-0 px-1" title="تعديل" data-action="patients.php?action=edit_activity_log&id=<?php echo $patientId; ?>" data-id="<?php echo (int)$al['id']; ?>" data-title="تعديل سجل النشاط" data-field-log_date="<?php echo date('Y-m-d', strtotime($al['log_date'])); ?>" data-field-steps="<?php echo $al['steps']; ?>" data-field-exercise_type="<?php echo $al['exercise_type']; ?>" data-field-exercise_duration_min="<?php echo $al['exercise_duration_min']; ?>" data-field-sessions_per_week="<?php echo $al['sessions_per_week']; ?>" data-field-resting_hr="<?php echo $al['resting_hr']; ?>" data-field-exercise_hr="<?php echo $al['exercise_hr']; ?>" data-field-grip_strength_kg="<?php echo $al['grip_strength_kg']; ?>" data-field-notes="<?php echo htmlspecialchars($al['notes'] ?? '', ENT_QUOTES); ?>" onclick="openEditRecordModal(this, 'addActivityLogModal')"><i class="bi bi-pencil"></i></button>
                                            <form action="patients.php?action=delete_activity_log&id=<?php echo $patientId; ?>" method="POST" class="d-inline" onsubmit="return confirm('حذف هذا السجل؟');">
                                                <?php echo csrfField(); ?>
                                                <input type="hidden" name="record_id" value="<?php echo (int)$al['id']; ?>">
                                                <button type="submit" class="btn btn-outline-danger btn-sm py-0 px-1" title="حذف"><i class="bi bi-trash"></i></button>
                                            </form>
                                        </td>
                                        <?php endif; ?>
                                    </tr>
                                    <?php if (!empty($al['notes'])): ?>
                                    <tr class="visit-files-row"><td colspan="10" class="small text-muted"><?php echo nl2br(htmlspecialchars($al['notes'])); ?></td></tr>
                                    <?php endif; ?>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- 7) المؤشرات النفسية -->
                <div class="tab-pane fade" id="subvital-wellness" role="tabpanel">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="mb-0"><i class="bi bi-emoji-neutral me-1 text-danger"></i>المؤشرات الإدراكية والنفسية (أسبوعياً)</h6>
                        <?php if (hasPermission('patients', 'allow_edit')): ?>
                            <button type="button" class="btn btn-danger btn-sm" data-bs-toggle="modal" data-bs-target="#addWellnessLogModal">
                                <i class="bi bi-plus-lg me-1"></i>تسجيل مؤشرات
                            </button>
                        <?php endif; ?>
                    </div>
                    <?php if (empty($wellnessLogs)): ?>
                        <div class="empty-state"><i class="bi bi-emoji-neutral"></i><h6>لا توجد مؤشرات مسجّلة</h6></div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle table-sm">
                                <thead>
                                    <tr>
                                        <th>التاريخ</th>
                                        <th>جوع</th>
                                        <th>شبع</th>
                                        <th>رغبة سكريات</th>
                                        <th>طاقة</th>
                                        <th>توتر</th>
                                        <th>التزام%</th>
                                        <th>هضم</th>
                                        <th>دورة شهرية</th>
                                        <th>لون البول</th>
                                        <th>بواسطة</th>
                                        <?php if (hasPermission('patients', 'allow_edit')): ?><th>إجراءات</th><?php endif; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($wellnessLogs as $wl): ?>
                                    <tr>
                                        <td><?php echo date('d/m/Y', strtotime($wl['log_date'])); ?></td>
                                        <td><?php echo $wl['hunger_level'] !== null ? $wl['hunger_level'] : '—'; ?></td>
                                        <td><?php echo $wl['satiety_level'] !== null ? $wl['satiety_level'] : '—'; ?></td>
                                        <td><?php echo $wl['sugar_cravings'] !== null ? $wl['sugar_cravings'] : '—'; ?></td>
                                        <td><?php echo $wl['energy_level'] !== null ? $wl['energy_level'] : '—'; ?></td>
                                        <td><?php echo $wl['stress_level'] !== null ? $wl['stress_level'] : '—'; ?></td>
                                        <td><?php echo $wl['adherence_pct'] !== null ? $wl['adherence_pct'] . '%' : '—'; ?></td>
                                        <td><?php echo nl2br(htmlspecialchars($wl['digestion_notes'] ?? '—')); ?></td>
                                        <td><?php echo nl2br(htmlspecialchars($wl['menstrual_changes'] ?? '—')); ?></td>
                                        <td><?php echo htmlspecialchars($wl['urine_color'] ?? '—'); ?></td>
                                        <td><?php echo htmlspecialchars($wl['recorded_by_name'] ?? '—'); ?></td>
                                        <?php if (hasPermission('patients', 'allow_edit')): ?>
                                        <td class="text-nowrap">
                                            <button type="button" class="btn btn-outline-primary btn-sm py-0 px-1" title="تعديل" data-action="patients.php?action=edit_wellness_log&id=<?php echo $patientId; ?>" data-id="<?php echo (int)$wl['id']; ?>" data-title="تعديل المؤشرات" data-field-log_date="<?php echo date('Y-m-d', strtotime($wl['log_date'])); ?>" data-field-hunger_level="<?php echo $wl['hunger_level']; ?>" data-field-satiety_level="<?php echo $wl['satiety_level']; ?>" data-field-sugar_cravings="<?php echo $wl['sugar_cravings']; ?>" data-field-energy_level="<?php echo $wl['energy_level']; ?>" data-field-stress_level="<?php echo $wl['stress_level']; ?>" data-field-adherence_pct="<?php echo $wl['adherence_pct']; ?>" data-field-digestion_notes="<?php echo htmlspecialchars($wl['digestion_notes'] ?? '', ENT_QUOTES); ?>" data-field-menstrual_changes="<?php echo htmlspecialchars($wl['menstrual_changes'] ?? '', ENT_QUOTES); ?>" data-field-urine_color="<?php echo htmlspecialchars($wl['urine_color'] ?? '', ENT_QUOTES); ?>" data-field-notes="<?php echo htmlspecialchars($wl['notes'] ?? '', ENT_QUOTES); ?>" onclick="openEditRecordModal(this, 'addWellnessLogModal')"><i class="bi bi-pencil"></i></button>
                                            <form action="patients.php?action=delete_wellness_log&id=<?php echo $patientId; ?>" method="POST" class="d-inline" onsubmit="return confirm('حذف هذا السجل؟');">
                                                <?php echo csrfField(); ?>
                                                <input type="hidden" name="record_id" value="<?php echo (int)$wl['id']; ?>">
                                                <button type="submit" class="btn btn-outline-danger btn-sm py-0 px-1" title="حذف"><i class="bi bi-trash"></i></button>
                                            </form>
                                        </td>
                                        <?php endif; ?>
                                    </tr>
                                    <?php if (!empty($wl['notes'])): ?>
                                    <tr class="visit-files-row"><td colspan="12" class="small text-muted"><?php echo nl2br(htmlspecialchars($wl['notes'])); ?></td></tr>
                                    <?php endif; ?>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- 8) الصور الشهرية -->
                <div class="tab-pane fade" id="subvital-photos" role="tabpanel">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="mb-0"><i class="bi bi-camera me-1 text-danger"></i>الصور الشهرية (Front / Side / Back)</h6>
                        <?php if (hasPermission('patients', 'allow_edit')): ?>
                            <button type="button" class="btn btn-danger btn-sm" data-bs-toggle="modal" data-bs-target="#uploadBodyPhotoModal">
                                <i class="bi bi-plus-lg me-1"></i>رفع صورة
                            </button>
                        <?php endif; ?>
                    </div>
                    <?php if (empty($bodyPhotos)): ?>
                        <div class="empty-state"><i class="bi bi-images"></i><h6>لا توجد صور متابعة بعد</h6></div>
                    <?php else: ?>
                        <div class="row g-3">
                            <?php foreach ($bodyPhotos as $ph):
                                $photoTypeLabel = 'أمامي';
                                $photoTypeKey = 'FRONT';
                                if (str_contains($ph['description'] ?? '', 'BACK')) { $photoTypeLabel = 'خلفي'; $photoTypeKey = 'BACK'; }
                                elseif (str_contains($ph['description'] ?? '', 'SIDE')) { $photoTypeLabel = 'جانبي'; $photoTypeKey = 'SIDE'; }
                                $photoUrl = $photoUrlBase . ltrim($ph['file_path'], '/');
                                $photoDate = date('d/m/Y', strtotime($ph['created_at']));
                                $photoFileName = basename($ph['file_path']);
                            ?>
                            <div class="col-6 col-md-4 col-lg-3">
                                <div class="card h-100">
                                    <img src="<?php echo $photoUrl; ?>" class="card-img-top view-image-btn" alt="صورة متابعة" style="height:180px;object-fit:cover;cursor:zoom-in;" loading="lazy"
                                         data-img-src="<?php echo $photoUrl; ?>"
                                         data-file-name="<?php echo htmlspecialchars($photoFileName); ?>"
                                         data-photo-type="<?php echo $photoTypeKey; ?>"
                                         data-photo-date="<?php echo $photoDate; ?>"
                                         data-photo-label="<?php echo $photoTypeLabel; ?>">
                                    <div class="card-body py-2">
                                        <div class="d-flex justify-content-between align-items-center">
                                            <small class="text-muted"><?php echo $photoTypeLabel; ?> — <?php echo $photoDate; ?></small>
                                            <?php if (hasPermission('patients', 'allow_edit')): ?>
                                            <form action="patients.php?action=delete_body_photo&id=<?php echo $patientId; ?>" method="POST" class="d-inline" onsubmit="return confirm('حذف هذه الصورة؟');">
                                                <?php echo csrfField(); ?>
                                                <input type="hidden" name="photo_id" value="<?php echo (int)$ph['id']; ?>">
                                                <button type="submit" class="btn btn-outline-danger btn-sm py-0 px-1" title="حذف"><i class="bi bi-trash"></i></button>
                                            </form>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

        <?php if (hasPermission('patients', 'allow_edit')): ?>
        <div class="modal fade" id="addVitalsModal" tabindex="-1">
            <div class="modal-dialog">
                <div class="modal-content">
                    <form action="patients.php?action=add_vitals&id=<?php echo $patientId; ?>" method="POST">
                        <div class="modal-header">
                            <h5 class="modal-title"><i class="bi bi-activity me-2"></i>تسجيل علامات حيوية</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body">
                            <?php echo csrfField(); ?>
                            <div class="row g-2">
                                <div class="col-6"><label class="form-label">التاريخ/الوقت</label><input type="datetime-local" name="recorded_at" class="form-control" value="<?php echo date('Y-m-d\TH:i'); ?>"></div>
                                <div class="col-6"><label class="form-label">الضغط الانقباضي</label><input type="number" name="systolic" class="form-control" min="0" max="300" placeholder="120"></div>
                                <div class="col-6"><label class="form-label">الضغط الانبساطي</label><input type="number" name="diastolic" class="form-control" min="0" max="200" placeholder="80"></div>
                                <div class="col-6"><label class="form-label">النبض (نبضة/د)</label><input type="number" name="pulse" class="form-control" min="0" max="300" placeholder="80"></div>
                                <div class="col-6"><label class="form-label">الحرارة (°C)</label><input type="number" step="0.1" name="temperature" class="form-control" min="30" max="45" placeholder="37"></div>
                                <div class="col-6"><label class="form-label">الوزن (kg)</label><input type="number" step="0.01" name="weight" class="form-control" min="0" max="500" placeholder="70"></div>
                                <div class="col-6"><label class="form-label">الطول (cm)</label><input type="number" step="0.1" name="height" class="form-control" min="0" max="300" placeholder="170"></div>
                                <div class="col-6"><label class="form-label">معدل التنفّس</label><input type="number" name="respiratory_rate" class="form-control" min="0" max="100" placeholder="16"></div>
                                <div class="col-6"><label class="form-label">تشبّع الأكسجين SpO₂ (%)</label><input type="number" name="oxygen_saturation" class="form-control" min="0" max="100" placeholder="98"></div>
                                <div class="col-12"><label class="form-label">ملاحظات</label><textarea name="notes" class="form-control" rows="2"></textarea></div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                            <button type="submit" class="btn btn-danger"><i class="bi bi-save me-1"></i>حفظ</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <?php if (hasPermission('patients', 'allow_edit')): ?>
        <div class="modal fade" id="addBodyMeasurementModal" tabindex="-1">
            <div class="modal-dialog modal-lg">
                <div class="modal-content">
                    <form action="patients.php?action=add_body_measurement&id=<?php echo $patientId; ?>" method="POST">
                        <div class="modal-header">
                            <h5 class="modal-title"><i class="bi bi-rulers me-2"></i>تسجيل قياسات فيزيائية</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body">
                            <?php echo csrfField(); ?>
                            <div class="row g-2">
                                <div class="col-6"><label class="form-label">التاريخ/الوقت</label><input type="datetime-local" name="measured_at" class="form-control" value="<?php echo date('Y-m-d\TH:i'); ?>"></div>
                                <div class="col-6"><label class="form-label">الوزن (كغ)</label><input type="number" step="0.01" name="weight" class="form-control" min="0" max="500" placeholder="70"></div>
                                <div class="col-6"><label class="form-label">الطول (سم)</label><input type="number" step="0.01" name="height" class="form-control" min="0" max="300" placeholder="170"></div>
                                <div class="col-6"><label class="form-label">محيط الخصر (سم)</label><input type="number" step="0.01" name="waist" class="form-control" min="0" max="300" placeholder="90"></div>
                                <div class="col-6"><label class="form-label">محيط البطن (سم)</label><input type="number" step="0.01" name="abdomen" class="form-control" min="0" max="300" placeholder="85"></div>
                                <div class="col-6"><label class="form-label">محيط الأرداف (سم)</label><input type="number" step="0.01" name="hips" class="form-control" min="0" max="300" placeholder="100"></div>
                                <div class="col-6"><label class="form-label">محيط الصدر (سم)</label><input type="number" step="0.01" name="chest" class="form-control" min="0" max="300" placeholder="95"></div>
                                <div class="col-6"><label class="form-label">محيط الذراع (سم)</label><input type="number" step="0.01" name="arm" class="form-control" min="0" max="200" placeholder="32"></div>
                                <div class="col-6"><label class="form-label">محيط الفخذ (سم)</label><input type="number" step="0.01" name="thigh" class="form-control" min="0" max="200" placeholder="55"></div>
                                <div class="col-6"><label class="form-label">نسبة الدهون Body Fat (%)</label><input type="number" step="0.01" name="body_fat_pct" class="form-control" min="0" max="70" placeholder="25"></div>
                                <div class="col-6"><label class="form-label">الكتلة العضلية SMM (كغ)</label><input type="number" step="0.01" name="smm" class="form-control" min="0" max="100" placeholder="30"></div>
                                <div class="col-6"><label class="form-label">الماء داخل الخلايا (لتر)</label><input type="number" step="0.01" name="water_intra" class="form-control" min="0" max="100" placeholder="25"></div>
                                <div class="col-6"><label class="form-label">الماء خارج الخلايا (لتر)</label><input type="number" step="0.01" name="water_extra" class="form-control" min="0" max="100" placeholder="15"></div>
                                <div class="col-12"><label class="form-label">ملاحظات</label><textarea name="notes" class="form-control" rows="2"></textarea></div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                            <button type="submit" class="btn btn-danger"><i class="bi bi-save me-1"></i>حفظ</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="modal fade" id="addBioResultModal" tabindex="-1">
            <div class="modal-dialog modal-lg">
                <div class="modal-content">
                    <form action="patients.php?action=add_bio_result&id=<?php echo $patientId; ?>" method="POST">
                        <div class="modal-header">
                            <h5 class="modal-title"><i class="bi bi-droplet-half me-2"></i>تسجيل نتائج تحاليل</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body">
                            <?php echo csrfField(); ?>
                            <div class="row g-2">
                                <div class="col-6"><label class="form-label">تاريخ التحليل</label><input type="datetime-local" name="tested_at" class="form-control" value="<?php echo date('Y-m-d\TH:i'); ?>"></div>
                                <div class="col-6"><label class="form-label">سكر الدم صائم (mg/dl)</label><input type="number" step="0.01" name="fasting_glucose" class="form-control" min="0" placeholder="90"></div>
                                <div class="col-6"><label class="form-label">سكر الدم فاطر (mg/dl)</label><input type="number" step="0.01" name="postprandial_glucose" class="form-control" min="0" placeholder="120"></div>
                                <div class="col-6"><label class="form-label">الكوليسترول الكلي (mg/dl)</label><input type="number" step="0.01" name="cholesterol_total" class="form-control" min="0" placeholder="180"></div>
                                <div class="col-6"><label class="form-label">LDL (mg/dl)</label><input type="number" step="0.01" name="ldl" class="form-control" min="0" placeholder="100"></div>
                                <div class="col-6"><label class="form-label">HDL (mg/dl)</label><input type="number" step="0.01" name="hdl" class="form-control" min="0" placeholder="50"></div>
                                <div class="col-6"><label class="form-label">الدهون الثلاثية (mg/dl)</label><input type="number" step="0.01" name="triglycerides" class="form-control" min="0" placeholder="150"></div>
                                <div class="col-6"><label class="form-label">TSH (mIU/L)</label><input type="number" step="0.01" name="tsh" class="form-control" min="0" placeholder="2"></div>
                                <div class="col-6"><label class="form-label">T3 (ng/dl)</label><input type="number" step="0.01" name="t3" class="form-control" min="0" placeholder="110"></div>
                                <div class="col-6"><label class="form-label">T4 (µg/dl)</label><input type="number" step="0.01" name="t4" class="form-control" min="0" placeholder="8"></div>
                                <div class="col-6"><label class="form-label">فيتامين D (ng/ml)</label><input type="number" step="0.01" name="vit_d" class="form-control" min="0" placeholder="30"></div>
                                <div class="col-6"><label class="form-label">فيتامين B12 (pg/ml)</label><input type="number" step="0.01" name="vit_b12" class="form-control" min="0" placeholder="500"></div>
                                <div class="col-6"><label class="form-label">فيريتين Ferritin (ng/ml)</label><input type="number" step="0.01" name="ferritin" class="form-control" min="0" placeholder="60"></div>
                                <div class="col-6"><label class="form-label">كورتيزول (µg/dl)</label><input type="number" step="0.01" name="cortisol" class="form-control" min="0" placeholder="12"></div>
                                <div class="col-6"><label class="form-label">HOMA-IR</label><input type="number" step="0.01" name="homa_ir" class="form-control" min="0" placeholder="1.5"></div>
                                <div class="col-12"><label class="form-label">ملاحظات</label><textarea name="notes" class="form-control" rows="2"></textarea></div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                            <button type="submit" class="btn btn-danger"><i class="bi bi-save me-1"></i>حفظ</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="modal fade" id="addNutritionLogModal" tabindex="-1">
            <div class="modal-dialog">
                <div class="modal-content">
                    <form action="patients.php?action=add_nutrition_log&id=<?php echo $patientId; ?>" method="POST">
                        <div class="modal-header">
                            <h5 class="modal-title"><i class="bi bi-egg-fried me-2"></i>تسجيل يومي للتغذية</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body">
                            <?php echo csrfField(); ?>
                            <div class="row g-2">
                                <div class="col-6"><label class="form-label">التاريخ</label><input type="date" name="log_date" class="form-control" value="<?php echo date('Y-m-d'); ?>"></div>
                                <div class="col-6"><label class="form-label">السعرات الحرارية</label><input type="number" name="calories" class="form-control" min="0" placeholder="1800"></div>
                                <div class="col-6"><label class="form-label">البروتين (غ)</label><input type="number" step="0.01" name="protein_g" class="form-control" min="0" placeholder="100"></div>
                                <div class="col-6"><label class="form-label">الكربوهيدرات (غ)</label><input type="number" step="0.01" name="carbs_g" class="form-control" min="0" placeholder="180"></div>
                                <div class="col-6"><label class="form-label">الدهون الصحية (غ)</label><input type="number" step="0.01" name="fat_g" class="form-control" min="0" placeholder="60"></div>
                                <div class="col-6"><label class="form-label">الألياف (غ)</label><input type="number" step="0.01" name="fiber_g" class="form-control" min="0" placeholder="25"></div>
                                <div class="col-6"><label class="form-label">الماء/السوائل (لتر)</label><input type="number" step="0.01" name="water_l" class="form-control" min="0" max="20" placeholder="2"></div>
                                <div class="col-6"><label class="form-label">عدد الوجبات</label><input type="number" name="meals_count" class="form-control" min="0" max="10" placeholder="3"></div>
                                <div class="col-6"><label class="form-label">ساعات الصيام المتقطع</label><input type="number" step="0.01" name="fasting_hours" class="form-control" min="0" max="24" placeholder="14"></div>
                                <div class="col-6"><label class="form-label">ساعات النوم</label><input type="number" step="0.01" name="sleep_hours" class="form-control" min="0" max="24" placeholder="7"></div>
                                <div class="col-6">
                                    <label class="form-label">جودة النوم</label>
                                    <select name="sleep_quality" class="form-select">
                                        <option value="">— اختر —</option>
                                        <option value="BAD">سيئة</option>
                                        <option value="FAIR">متوسطة</option>
                                        <option value="GOOD">جيدة</option>
                                        <option value="EXCELLENT">ممتازة</option>
                                    </select>
                                </div>
                                <div class="col-12"><label class="form-label">ملاحظات</label><textarea name="notes" class="form-control" rows="2"></textarea></div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                            <button type="submit" class="btn btn-danger"><i class="bi bi-save me-1"></i>حفظ</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="modal fade" id="addActivityLogModal" tabindex="-1">
            <div class="modal-dialog">
                <div class="modal-content">
                    <form action="patients.php?action=add_activity_log&id=<?php echo $patientId; ?>" method="POST">
                        <div class="modal-header">
                            <h5 class="modal-title"><i class="bi bi-bicycle me-2"></i>تسجيل النشاط البدني</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body">
                            <?php echo csrfField(); ?>
                            <div class="row g-2">
                                <div class="col-6"><label class="form-label">التاريخ</label><input type="date" name="log_date" class="form-control" value="<?php echo date('Y-m-d'); ?>"></div>
                                <div class="col-6"><label class="form-label">عدد خطوات المشي</label><input type="number" name="steps" class="form-control" min="0" placeholder="8000"></div>
                                <div class="col-6">
                                    <label class="form-label">نوع التمرين</label>
                                    <select name="exercise_type" class="form-select">
                                        <option value="">— اختر —</option>
                                        <option value="AEROBIC">هوائي</option>
                                        <option value="RESISTANCE">مقاومة</option>
                                        <option value="MIXED">مزيج</option>
                                    </select>
                                </div>
                                <div class="col-6"><label class="form-label">مدة التمرين (دقيقة)</label><input type="number" name="exercise_duration_min" class="form-control" min="0" placeholder="45"></div>
                                <div class="col-6"><label class="form-label">مرات التمرين أسبوعياً</label><input type="number" name="sessions_per_week" class="form-control" min="0" max="20" placeholder="3"></div>
                                <div class="col-6"><label class="form-label">نبض الراحة</label><input type="number" name="resting_hr" class="form-control" min="0" max="250" placeholder="65"></div>
                                <div class="col-6"><label class="form-label">النبض أثناء التمرين</label><input type="number" name="exercise_hr" class="form-control" min="0" max="250" placeholder="140"></div>
                                <div class="col-6"><label class="form-label">قوة القبضة (كغ)</label><input type="number" step="0.01" name="grip_strength_kg" class="form-control" min="0" placeholder="30"></div>
                                <div class="col-12"><label class="form-label">ملاحظات</label><textarea name="notes" class="form-control" rows="2"></textarea></div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                            <button type="submit" class="btn btn-danger"><i class="bi bi-save me-1"></i>حفظ</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="modal fade" id="addWellnessLogModal" tabindex="-1">
            <div class="modal-dialog">
                <div class="modal-content">
                    <form action="patients.php?action=add_wellness_log&id=<?php echo $patientId; ?>" method="POST">
                        <div class="modal-header">
                            <h5 class="modal-title"><i class="bi bi-emoji-neutral me-2"></i>تسجيل المؤشرات النفسية</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body">
                            <?php echo csrfField(); ?>
                            <div class="row g-2">
                                <div class="col-6"><label class="form-label">التاريخ</label><input type="date" name="log_date" class="form-control" value="<?php echo date('Y-m-d'); ?>"></div>
                                <div class="col-4"><label class="form-label">الجوع (1-10)</label><input type="number" name="hunger_level" class="form-control" min="1" max="10" placeholder="5"></div>
                                <div class="col-4"><label class="form-label">الشبع (1-10)</label><input type="number" name="satiety_level" class="form-control" min="1" max="10" placeholder="6"></div>
                                <div class="col-4"><label class="form-label">رغبة السكريات (1-10)</label><input type="number" name="sugar_cravings" class="form-control" min="1" max="10" placeholder="4"></div>
                                <div class="col-4"><label class="form-label">الطاقة والتركيز (1-10)</label><input type="number" name="energy_level" class="form-control" min="1" max="10" placeholder="7"></div>
                                <div class="col-4"><label class="form-label">التوتر (1-10)</label><input type="number" name="stress_level" class="form-control" min="1" max="10" placeholder="3"></div>
                                <div class="col-4"><label class="form-label">الالتزام بالخطة (%)</label><input type="number" name="adherence_pct" class="form-control" min="0" max="100" placeholder="90"></div>
                                <div class="col-6"><label class="form-label">لون البول</label><input type="text" name="urine_color" class="form-control" placeholder="أصفر فاتح"></div>
                                <div class="col-6"><label class="form-label">مشاكل الهضم</label><input type="text" name="digestion_notes" class="form-control" placeholder="انتفاخ / إمساك / ارتجاع"></div>
                                <div class="col-12"><label class="form-label">تغيرات الدورة الشهرية</label><input type="text" name="menstrual_changes" class="form-control"></div>
                                <div class="col-12"><label class="form-label">ملاحظات</label><textarea name="notes" class="form-control" rows="2"></textarea></div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                            <button type="submit" class="btn btn-danger"><i class="bi bi-save me-1"></i>حفظ</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <div class="modal fade" id="uploadBodyPhotoModal" tabindex="-1">
            <div class="modal-dialog">
                <div class="modal-content">
                    <form action="patients.php?action=upload_body_photo&id=<?php echo $patientId; ?>" method="POST" enctype="multipart/form-data">
                        <div class="modal-header">
                            <h5 class="modal-title"><i class="bi bi-camera me-2"></i>رفع صورة متابعة شهرية</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body">
                            <?php echo csrfField(); ?>
                            <div class="row g-2">
                                <div class="col-12">
                                    <label class="form-label">الزاوية</label>
                                    <select name="photo_type" class="form-select">
                                        <option value="FRONT">أمامي (Front)</option>
                                        <option value="SIDE">جانبي (Side)</option>
                                        <option value="BACK">خلفي (Back)</option>
                                    </select>
                                </div>
                                <div class="col-12">
                                    <label class="form-label">الصورة (JPG/PNG/GIF/WebP — حتى 20MB)</label>
                                    <input type="file" name="body_photo" class="form-control" accept="image/*" required>
                                </div>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                            <button type="submit" class="btn btn-danger"><i class="bi bi-upload me-1"></i>رفع</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>

        <?php endif; ?>
        </div>
    </div>

    <script>
    function openEditRecordModal(btn, modalId) {
        var modal = document.getElementById(modalId);
        if (!modal) return;
        var form = modal.querySelector('form');
        var data = {};
        var action = btn.getAttribute('data-action') || '';
        var id = btn.getAttribute('data-id') || '';
        var title = btn.getAttribute('data-title') || '';
        for (var i = 0; i < btn.attributes.length; i++) {
            var attr = btn.attributes[i];
            if (attr.name.indexOf('data-field-') === 0) {
                data[attr.name.substring(11)] = attr.value;
            }
        }
        if (form) {
            form.action = action;
            var ri = form.querySelector('input[name="record_id"]');
            if (!ri) {
                ri = document.createElement('input');
                ri.type = 'hidden';
                ri.name = 'record_id';
                form.appendChild(ri);
            }
            ri.value = id;
            modal.querySelectorAll('[name]').forEach(function(el) {
                var name = el.getAttribute('name');
                if (name && Object.prototype.hasOwnProperty.call(data, name)) {
                    el.value = data[name];
                }
            });
        }
        if (title) {
            var mt = modal.querySelector('.modal-title');
            if (mt) mt.textContent = title;
        }
        modal.setAttribute('data-editing', '1');
        new bootstrap.Modal(modal).show();
    }
    (function() {
        var editModalIds = ['addVitalsModal', 'addBodyMeasurementModal', 'addBioResultModal', 'addNutritionLogModal', 'addActivityLogModal', 'addWellnessLogModal'];
        editModalIds.forEach(function(id) {
            var el = document.getElementById(id);
            if (!el) return;
            var form = el.querySelector('form');
            var origAction = form ? form.getAttribute('action') : '';
            var origTitle = el.querySelector('.modal-title') ? el.querySelector('.modal-title').textContent : '';
            el.addEventListener('show.bs.modal', function() {
                if (el.getAttribute('data-editing') !== '1' && form) {
                    form.reset();
                    form.action = origAction;
                    var ri = form.querySelector('input[name="record_id"]');
                    if (ri) ri.remove();
                    var mt = el.querySelector('.modal-title');
                    if (mt) mt.textContent = origTitle;
                }
                el.removeAttribute('data-editing');
            });
        });
    })();
    function openAdvanceCreditModal() {
        var m = new bootstrap.Modal(document.getElementById('advanceCreditModal'));
        m.show();
    }
    function calcAdvanceEquiv() {
        var paid = parseFloat(document.getElementById('ac_paid').value) || 0;
        var rate = parseFloat(document.getElementById('ac_rate').value) || 1;
        document.getElementById('ac_equiv').value = (paid * rate).toFixed(2);
    }
    function onAcCurrencyChange() {
        var currency = document.getElementById('ac_currency').value;
        document.getElementById('ac_rate').value = (currency === 'USD') ? '1.0000' : (window.exchangeRates && window.exchangeRates[currency] ? parseFloat(window.exchangeRates[currency]).toFixed(4) : '1.0000');
        calcAdvanceEquiv();
    }
    // Edit advance credit modal functions
    function fillEditAdvanceModal(credit) {
        document.getElementById('edit_ac_credit_id').value = credit.id;
        document.getElementById('edit_ac_paid').value = credit.original_amount || 0;
        document.getElementById('edit_ac_currency').value = credit.original_currency || 'USD';
        document.getElementById('edit_ac_rate').value = credit.original_rate || 1;
        document.getElementById('edit_ac_equiv').value = credit.credit_usd || 0;
        document.getElementById('edit_ac_method').value = credit.method_id || '';
        document.getElementById('edit_ac_notes').value = credit.notes || '';
    }
    function calcEditAdvanceEquiv() {
        var paid = parseFloat(document.getElementById('edit_ac_paid').value) || 0;
        var rate = parseFloat(document.getElementById('edit_ac_rate').value) || 1;
        document.getElementById('edit_ac_equiv').value = (paid * rate).toFixed(2);
    }
    function onEditAcCurrencyChange() {
        var currency = document.getElementById('edit_ac_currency').value;
        document.getElementById('edit_ac_rate').value = (currency === 'USD') ? '1.0000' : (window.exchangeRates && window.exchangeRates[currency] ? parseFloat(window.exchangeRates[currency]).toFixed(4) : '1.0000');
        calcEditAdvanceEquiv();
    }
    // Distribute advance credit modal functions
    window._distQuickCredits = <?php echo json_encode($patientCreditsActive); ?>;
    function openDistributeQuickModal() {
        var wrap = document.getElementById('dist_ac_credit_selector_wrap');
        var sel = document.getElementById('dist_ac_credit_selector');
        wrap.classList.remove('d-none');
        sel.value = '';
        document.getElementById('dist_ac_credit_id').value = '';
        document.getElementById('dist_ac_available').textContent = '0.00 USD';
        document.getElementById('dist_ac_total').textContent = '0.00 USD';
        document.getElementById('dist_ac_submit_btn').disabled = true;
        document.getElementById('dist_ac_invoice_rows').innerHTML = '<tr><td colspan="7" class="text-center text-muted py-3">اختر دفعة من القائمة للبدء...</td></tr>';
        document.getElementById('dist_ac_no_invoices').classList.add('d-none');
        var modal = new bootstrap.Modal(document.getElementById('distributeAdvanceCreditModal'));
        modal.show();
    }
    document.addEventListener('change', function(e) {
        if (e.target && e.target.id === 'dist_ac_credit_selector') {
            var id = parseInt(e.target.value);
            if (!id) return;
            var credit = null;
            (window._distQuickCredits || []).forEach(function(c) {
                if (parseInt(c.id) === id) credit = c;
            });
            if (credit) fillDistributeAdvanceModal(credit, <?php echo (int)$patientId; ?>);
        }
    });
    function fillDistributeAdvanceModal(credit, patientId) {
        document.getElementById('dist_ac_credit_selector_wrap').classList.add('d-none');
        document.getElementById('dist_ac_credit_id').value = credit.id;
        document.getElementById('dist_ac_available').textContent = formatCurrency(credit.remaining_usd) + ' USD';
        document.getElementById('dist_ac_total').textContent = '0.00 USD';
        document.getElementById('dist_ac_submit_btn').disabled = true;
        document.getElementById('dist_ac_invoice_rows').innerHTML = '<tr><td colspan="7" class="text-center text-muted py-3">جاري تحميل الفواتير...</td></tr>';
        document.getElementById('dist_ac_no_invoices').classList.add('d-none');
        // Fetch unpaid invoices via AJAX
        fetch('patients.php?action=get_unpaid_invoices_ajax&id=' + patientId)
            .then(res => res.json())
            .then(data => {
                var tbody = document.getElementById('dist_ac_invoice_rows');
                if (!data.length) {
                    tbody.innerHTML = '';
                    document.getElementById('dist_ac_no_invoices').classList.remove('d-none');
                    return;
                }
                var available = parseFloat(credit.remaining_usd) || 0;
                var html = '';
                data.forEach(function(inv) {
                    var remaining = parseFloat(inv.remaining_amount) || 0;
                    html += '<tr data-invoice-id="' + inv.id + '" data-remaining="' + remaining + '">' +
                        '<td class="text-center"><input type="checkbox" class="form-check-input dist-ac-select" data-invoice-id="' + inv.id + '" data-max="' + remaining + '"></td>' +
                        '<td><strong>' + escapeHtml(inv.invoice_number) + '</strong></td>' +
                        '<td>' + formatDate(inv.invoice_date) + '</td>' +
                        '<td>' + formatCurrency(inv.total_amount) + '</td>' +
                        '<td>' + formatCurrency(inv.paid_amount) + '</td>' +
                        '<td class="text-end fw-bold text-danger">' + formatCurrency(remaining) + '</td>' +
                        '<td><input type="number" step="0.01" min="0" max="' + remaining + '" name="allocation[' + inv.id + ']" class="form-control form-control-sm dist-ac-amount" data-invoice-id="' + inv.id + '" disabled placeholder="0.00"></td>' +
                        '</tr>';
                });
                tbody.innerHTML = html;
                // Add event listeners
                tbody.querySelectorAll('.dist-ac-select').forEach(function(cb) {
                    cb.addEventListener('change', function() {
                        var inp = tbody.querySelector('.dist-ac-amount[data-invoice-id="' + this.dataset.invoiceId + '"]');
                        inp.disabled = !this.checked;
                        if (this.checked) inp.value = Math.min(parseFloat(this.dataset.max), available).toFixed(2);
                        else inp.value = '';
                        updateDistTotal();
                    });
                });
                tbody.querySelectorAll('.dist-ac-amount').forEach(function(inp) {
                    inp.addEventListener('input', function() {
                        var max = parseFloat(this.max) || 0;
                        var val = parseFloat(this.value) || 0;
                        if (val > max) this.value = max.toFixed(2);
                        if (val < 0) this.value = '0.00';
                        updateDistTotal();
                    });
                });
            })
            .catch(function() {
                document.getElementById('dist_ac_invoice_rows').innerHTML = '<tr><td colspan="7" class="text-center text-danger py-3">خطأ في تحميل الفواتير</td></tr>';
            });
    }
    function updateDistTotal() {
        var total = 0;
        document.querySelectorAll('.dist-ac-amount').forEach(function(inp) {
            total += parseFloat(inp.value) || 0;
        });
        document.getElementById('dist_ac_total').textContent = formatCurrency(total) + ' USD';
        var available = parseFloat(document.getElementById('dist_ac_available').textContent) || 0;
        document.getElementById('dist_ac_submit_btn').disabled = (total <= 0 || total > available + 0.001);
    }
    function fillRefundAdvanceModal(credit) {
        var modal = new bootstrap.Modal(document.getElementById('refundAdvanceCreditModal'));
        document.getElementById('refund_credit_id').value = credit.id;
        // Set default amount to remaining credit USD
        document.getElementById('refund_amount').value = formatCurrency(credit.remaining_usd);
        document.getElementById('refund_currency').value = credit.original_currency || 'USD';
        document.getElementById('refund_rate').value = credit.original_rate || 1;
        document.getElementById('refund_notes').value = '';
        modal.show();
    }
    // Helper functions
    function formatCurrency(val) {
        return (parseFloat(val) || 0).toFixed(2);
    }
    function formatDate(d) {
        if (!d) return '---';
        var dt = new Date(d);
        return dt.toLocaleDateString('ar-EG');
    }
    function escapeHtml(str) {
        return String(str).replace(/&/g, '&').replace(/</g, '<').replace(/>/g, '>').replace(/"/g, '"');
    }
    </script>

    <script>
    function renameFile(fileId, currentName) {
        Swal.fire({
            title: 'تعديل اسم الملف',
            input: 'text',
            inputValue: currentName,
            inputLabel: 'الاسم الجديد',
            showCancelButton: true,
            confirmButtonColor: '#3085d6',
            cancelButtonColor: '#d33',
            confirmButtonText: 'حفظ',
            cancelButtonText: 'إلغاء',
            inputValidator: (value) => { if (!value || !value.trim()) return 'يرجى إدخال اسم الملف'; }
        }).then((result) => {
            if (result.isConfirmed && result.value.trim() !== currentName) {
                var form = document.createElement('form'); form.method = 'POST'; form.action = 'patients.php?action=rename_file&id=<?php echo $patientId; ?>';
                var csrf = document.createElement('input'); csrf.type = 'hidden'; csrf.name = 'csrf_token'; csrf.value = document.querySelector('input[name=\"csrf_token\"]')?.value || '';
                var fid = document.createElement('input'); fid.type = 'hidden'; fid.name = 'file_id'; fid.value = fileId;
                var name = document.createElement('input'); name.type = 'hidden'; name.name = 'new_name'; name.value = result.value.trim();
                form.appendChild(csrf); form.appendChild(fid); form.appendChild(name); document.body.appendChild(form); form.submit();
            }
        });
    }

document.addEventListener('DOMContentLoaded', function() {
    var triggerTabList = document.querySelectorAll('#patientTabs button');
    triggerTabList.forEach(function(triggerEl) { triggerEl.addEventListener('click', function(e) {
        var tabId = this.getAttribute('data-bs-target').replace('#', '');
        var url = new URL(window.location); url.searchParams.set('tab', tabId); window.history.replaceState({}, '', url);
    }); });
});

// نقل النوافذ المنبثقة إلى body لتفادي احتوائها من بطاقة ذات backdrop-filter (مما يمنع ظهور محتواها)
document.addEventListener('DOMContentLoaded', function() {
    ['#addVitalsModal', '#uploadFileModal'].forEach(function(sel) {
        var m = document.querySelector(sel);
        if (m && m.parentNode !== document.body) document.body.appendChild(m);
    });
});

function formatFileSize(bytes) { if (!bytes) return '0 B'; var units = ['B', 'KB', 'MB', 'GB']; var i = Math.floor(Math.log(bytes) / Math.log(1024)); return (bytes / Math.pow(1024, i)).toFixed(2) + ' ' + units[i]; }

document.querySelectorAll('.delete-file-btn').forEach(function(btn) {
    btn.addEventListener('click', function(e) {
        e.preventDefault();
        e.stopPropagation();
        var fileId = this.getAttribute('data-file-id');
        var fileName = this.getAttribute('data-file-name') || 'الملف';
        if (!confirm('هل أنت متأكد من حذف "' + fileName + '"؟ لا يمكن استعادة الملف بعد الحذف!')) return;
        var form = document.createElement('form'); form.method = 'POST'; form.action = 'patients.php?action=delete_file&id=<?php echo $patientId; ?>';
        var csrf = document.createElement('input'); csrf.type = 'hidden'; csrf.name = 'csrf_token'; csrf.value = document.querySelector('input[name="csrf_token"]')?.value || '';
        var fid = document.createElement('input'); fid.type = 'hidden'; fid.name = 'file_id'; fid.value = fileId;
        form.appendChild(csrf); form.appendChild(fid); document.body.appendChild(form); form.submit();
    });
});
</script>

<!-- SVG Filters for Sharpness -->
<svg style="display:none">
    <filter id="sharpen-light">
        <feConvolveMatrix order="3" kernelMatrix="0 -1 0 -1 5 -1 0 -1 0" preserveAlpha="true"/>
    </filter>
    <filter id="sharpen-medium">
        <feConvolveMatrix order="3" kernelMatrix="-1 -1 -1 -1 9 -1 -1 -1 -1" preserveAlpha="true"/>
    </filter>
    <filter id="sharpen-strong">
        <feConvolveMatrix order="3" kernelMatrix="-1 -2 -1 -2 13 -2 -1 -2 -1" preserveAlpha="true"/>
    </filter>
</svg>

<!-- Image Viewer Modal -->
<div class="modal fade" id="imageViewerModal" data-bs-backdrop="static" data-bs-keyboard="true" tabindex="-1">
    <div class="modal-dialog modal-fullscreen modal-dialog-centered">
        <div class="modal-content bg-dark">
            <div class="modal-header border-secondary">
                <h5 class="modal-title text-white" id="viewerModalTitle">عرض الصورة</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body overflow-hidden p-0 position-relative" id="viewerModalBody" style="background:#111;">
                <canvas id="viewerCanvas" style="position:absolute;top:50%;left:50%;display:block;"></canvas>
            </div>
            <div class="modal-footer border-secondary d-flex flex-wrap gap-2 justify-content-center">
                <div class="d-flex align-items-center gap-2 me-3">
                    <small class="text-white-50">سطوع</small>
                    <input type="range" class="form-range" id="brightnessSlider" min="0" max="250" value="100" style="width:100px;">
                </div>
                <div class="d-flex align-items-center gap-2 me-3">
                    <small class="text-white-50">تباين</small>
                    <input type="range" class="form-range" id="contrastSlider" min="0" max="250" value="100" style="width:100px;">
                </div>
                <div class="d-flex align-items-center gap-2 me-3">
                    <small class="text-white-50">تشبع</small>
                    <input type="range" class="form-range" id="saturationSlider" min="0" max="300" value="100" style="width:100px;">
                </div>
                <div class="d-flex align-items-center gap-2 me-3">
                    <small class="text-white-50">حدّة</small>
                    <input type="range" class="form-range" id="sharpnessSlider" min="0" max="200" value="100" style="width:100px;">
                </div>
                <div class="d-flex align-items-center gap-2 me-3">
                    <small class="text-white-50">تقريب</small>
                    <input type="range" class="form-range" id="zoomSlider" min="10" max="500" value="100" style="width:100px;">
                </div>
                <div class="btn-group me-3">
                    <button class="btn btn-sm tp-btn btn-outline-light" id="rotateLeftBtn" title="تدوير لليسار"><i class="bi bi-arrow-counterclockwise"></i></button>
                    <button class="btn btn-sm tp-btn btn-outline-light" id="rotateRightBtn" title="تدوير لليمين"><i class="bi bi-arrow-clockwise"></i></button>
                </div>
                <div class="btn-group me-3">
                    <button class="btn btn-sm tp-btn btn-outline-warning" id="flipHBtn" title="عكس أفقي"><i class="bi bi-arrows-angle-expand"></i></button>
                    <button class="btn btn-sm tp-btn btn-outline-warning" id="flipVBtn" title="عكس عمودي"><i class="bi bi-arrows-angle-expand"></i></button>
                </div>
                <button class="btn btn-sm tp-btn btn-outline-info" id="resetImageBtn"><i class="bi bi-arrow-counterclockwise me-1"></i>إعادة ضبط</button>
                <button class="btn btn-sm btn-success" id="downloadEditedBtn"><i class="bi bi-download me-1"></i>تحميل</button>
            </div>
        </div>
    </div>
</div>

<!-- ======== مودال تفاصيل السن ======== -->
<div class="modal fade" id="toothDetailModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title"><i class="bi bi-eyedropper me-2"></i>تفاصيل السن <span id="toothDetailCode"></span></h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body" id="toothDetailBody">
                <div class="text-center text-muted py-3">جارٍ تحميل البيانات...</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إغلاق</button>
            </div>
        </div>
    </div>
</div>

<!-- Tooth Status Edit Modal -->
<div class="modal fade" id="toothEditModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div id="toothEditBody"></div>
    </div>
</div>

<?php echo csrfField(); ?>

<!-- Merge Patient Modal -->
<div class="modal fade" id="mergePatientModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header" style="background:var(--primary);color:#fff;">
                <h5 class="modal-title"><i class="bi bi-arrow-left-right me-2"></i>دمج بإضبارة أخرى</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p class="mb-1">المريض الحالي:</p>
                <p class="fw-bold text-primary mb-3"><?php echo htmlspecialchars(trim(($patient['first_name'] ?? '') . ' ' . ($patient['father_name'] ?? '') . ' ' . ($patient['last_name'] ?? '')), ENT_QUOTES, 'UTF-8'); ?> <span class="text-muted">(#<?php echo (int)$patientId; ?>)</span></p>
                <p class="text-muted">ابحث عن المريض الذي تريد نقل بيانات المريض الحالي إليه:</p>
                <div class="position-relative">
                    <input type="text" id="mergePatientSearch" class="form-control" placeholder="اكتب الاسم أو رقم المريض..." autocomplete="off">
                    <div id="mergePatientSearchResults" class="header-search-results"></div>
                </div>
                <input type="hidden" id="mergeSourceId" value="<?php echo (int)$patientId; ?>">
                <input type="hidden" id="mergeTargetId" value="">
                <div id="mergeTargetLabel" class="mt-2 fw-bold"></div>
                <div id="mergeResult" class="mt-2"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                <button type="button" class="btn btn-primary" onclick="confirmMerge()"><i class="bi bi-check me-1"></i>موافق ودمج</button>
            </div>
        </div>
    </div>
</div>

<script>
// ======== Dental Chart Logic ========
const teethProcedures = <?php echo safeJsonEncode($teethChart); ?>;
const patientShowDeciduous = <?php echo $showDeciduous ? 'true' : 'false'; ?>;
const toothStatuses = <?php echo safeJsonEncode($toothStatuses); ?>;
const treatmentPlanItems = <?php echo safeJsonEncode($treatmentPlanItems); ?>;
const toothConditionHistory = <?php echo safeJsonEncode($toothConditionHistory); ?>;
const allTeethInfo = <?php echo safeJsonEncode($allTeethInfo); ?>;

// ======== متغيرات التكبير والتصغير ========
let dentalChartZoom = 1;

// ======== دوال التكبير والتصغير ========
function zoomDentalChart(action) {
    const container = document.getElementById('dentalChartContainer');
    if (!container) return;
    
    if (action === 'in') {
        dentalChartZoom = Math.min(dentalChartZoom + 0.1, 2);
    } else if (action === 'out') {
        dentalChartZoom = Math.max(dentalChartZoom - 0.1, 0.5);
    } else if (action === 'reset') {
        dentalChartZoom = 1;
    }
    
    // تطبيق التحول مع مراعاة العرض الأصلي
    const wrapper = document.getElementById('dentalChartWrapper');
    if (wrapper) {
        // إذا كان التكبير أكثر من 1، نسمح بالتمرير
        if (dentalChartZoom > 1) {
            wrapper.style.overflowX = 'auto';
            wrapper.style.overflowY = 'auto';
        } else {
            wrapper.style.overflowX = 'auto';
            wrapper.style.overflowY = 'hidden';
        }
    }
    
    container.style.transform = 'scale(' + dentalChartZoom + ')';
    container.style.transformOrigin = 'top center';
    
    const zoomLevel = document.getElementById('zoomLevel');
    if (zoomLevel) {
        zoomLevel.textContent = Math.round(dentalChartZoom * 100) + '%';
    }
}

// Generate a deterministic HSL color from a service ID
function serviceIdToColor(serviceId) {
    const hue = ((serviceId * 47) + 200) % 360;
    return 'hsl(' + hue + ', 55%, 50%)';
}

// Get color for a procedure from service_icon_color, fallback to generated HSL
function getProcedureColor(proc) {
    if (proc.service_icon_color && proc.service_icon_color.trim() !== '') {
        return proc.service_icon_color;
    }
    return serviceIdToColor(proc.service_id);
}

// Check if a procedure is an implant/bridge replacement
function isReplacementProcedure(proc) {
    const name = (proc.service_name_ar + ' ' + proc.service_name).toLowerCase();
    return /زرع|implant|جسر|bridge/.test(name);
}

// Get representative color for a tooth (first procedure's color)
function getToothColor(procedures) {
    if (!procedures || !procedures.length) return '#6c757d';
    return getProcedureColor(procedures[0]);
}

// Build tooth procedure map from teethChart data
function buildToothMap() {
    const map = {};
    if (!teethProcedures || !teethProcedures.length) return map;
    teethProcedures.forEach(row => {
        const codes = row.js_tooth.split(';').map(t => t.trim()).filter(t => t);
        codes.forEach(code => {
            if (!map[code]) map[code] = [];
            map[code].push(row);
        });
    });
    return map;
}

const toothProcedureMap = buildToothMap();

// Get all tooth codes with procedures
function getToothCodesWithProcedures(type) {
    const codes = new Set();
    Object.keys(toothProcedureMap).forEach(code => {
        const num = parseInt(code);
        if (type === 'permanent' && num >= 11 && num <= 48) codes.add(code);
        if (type === 'deciduous' && num >= 51 && num <= 85) codes.add(code);
    });
    return codes;
}

// Check if a tooth is marked as missing/extracted in patient_teeth
function isToothMissing(codeStr) {
    if (!toothStatuses || !toothStatuses[codeStr]) return false;
    const s = toothStatuses[codeStr];
    const status = typeof s === 'object' ? s.status : s;
    return status === 'MISSING' || status === 'EXTRACTED';
}

// Check if a missing tooth has been replaced (implant/bridge procedure)
function isToothReplaced(codeStr, procs) {
    if (!procs || !procs.length) return false;
    return procs.some(p => isReplacementProcedure(p));
}

// Check if a tooth has planned treatments
function hasTreatmentPlan(codeStr) {
    return treatmentPlanItems && treatmentPlanItems[codeStr] && treatmentPlanItems[codeStr].length > 0;
}

// Check if a tooth has condition history
function hasConditionHistory(codeStr) {
    return toothConditionHistory && toothConditionHistory[codeStr] && toothConditionHistory[codeStr].length > 0;
}

// Get tooth name from allTeethInfo
function getToothName(codeStr) {
    if (allTeethInfo && allTeethInfo[codeStr]) {
        return allTeethInfo[codeStr].name_ar || allTeethInfo[codeStr].name_en || '';
    }
    return '';
}

// Get tooth status notes
function getToothStatusNotes(codeStr) {
    if (!toothStatuses || !toothStatuses[codeStr]) return '';
    const s = toothStatuses[codeStr];
    return typeof s === 'object' ? (s.notes || '') : '';
}

// Get patient_tooth_id for AJAX
function getPatientToothId(codeStr) {
    if (!toothStatuses || !toothStatuses[codeStr]) return null;
    const s = toothStatuses[codeStr];
    return typeof s === 'object' ? (s.patient_tooth_id || null) : null;
}

// Get tooth status display text
function getToothStatusDisplay(codeStr) {
    const statusMap = {
        'EXISTS': 'موجود (سليم)',
        'MISSING': 'مفقود',
        'EXTRACTED': 'مخلوع',
        'TREATED_ELSEWHERE': 'معالج خارج العيادة',
        'FRACTURED': 'مكسور',
        'NEEDS_TREATMENT': 'يحتاج علاج',
        'CROWNED': 'متوج',
        'IMPACTED': 'مطمور',
        'ROOT_CANAL_TREATED': 'معالج لبية'
    };
    if (!toothStatuses || !toothStatuses[codeStr]) return statusMap['EXISTS'];
    const s = toothStatuses[codeStr];
    const status = typeof s === 'object' ? s.status : s;
    return statusMap[status] || status;
}

// دالة مساعدة لإنشاء عنصر السن
function createToothElement(code, arch) {
    const codeStr = String(code);
    const procs = toothProcedureMap[codeStr] || [];
    const hasProcs = procs.length > 0;
    const missing = isToothMissing(codeStr);
    const replaced = missing && isToothReplaced(codeStr, procs);
    const hasPlan = hasTreatmentPlan(codeStr);
    const hasHistory = hasConditionHistory(codeStr);
    const toothName = getToothName(codeStr);
    const statusDisplay = getToothStatusDisplay(codeStr);

    let bgColor, borderColor, textColor, toothClass, label, titleText;
    let statusColor = null;

    // Get the actual tooth status for coloring
    const sObj = toothStatuses && toothStatuses[codeStr] ? toothStatuses[codeStr] : null;
    const toothStatus = sObj ? (typeof sObj === 'object' ? (sObj.status || 'EXISTS') : sObj) : 'EXISTS';

    const statusColors = {
        'FRACTURED': '#ff6b6b',
        'NEEDS_TREATMENT': '#ffa500',
        'CROWNED': '#6c5ce7',
        'TREATED_ELSEWHERE': '#17a2b8',
        'ROOT_CANAL_TREATED': '#20c997',
        'IMPACTED': '#6c757d'
    };

    if (missing && !replaced) {
        bgColor = '#212529';
        borderColor = '#000';
        textColor = '#6c757d';
        toothClass = ' has-procedures';
        label = '✕';
        titleText = 'سن مفقود';
    } else if (replaced) {
        bgColor = '#20c997';
        borderColor = '#0ca678';
        textColor = '#fff';
        toothClass = ' has-procedures';
        label = codeStr;
        titleText = 'سن مستبدل';
    } else if (hasProcs) {
        bgColor = getToothColor(procs);
        borderColor = bgColor;
        textColor = '#fff';
        toothClass = ' has-procedures';
        label = codeStr;
        titleText = procs.length + ' إجراءات';
    } else if (statusColors[toothStatus]) {
        bgColor = statusColors[toothStatus];
        borderColor = bgColor;
        textColor = '#fff';
        toothClass = ' has-procedures';
        label = codeStr;
        titleText = statusDisplay;
    } else {
        bgColor = '#e9ecef';
        borderColor = '#dee2e6';
        textColor = '#6c757d';
        toothClass = '';
        label = codeStr;
        titleText = 'سن سليم';
    }

    let tooltipParts = [titleText];
    if (toothName) tooltipParts.push(toothName);
    tooltipParts.push('الحالة: ' + statusDisplay);
    if (hasPlan) tooltipParts.push('📋 خطة علاجية');
    if (hasHistory) tooltipParts.push('📊 تاريخ حالة');
    const fullTooltip = tooltipParts.join(' | ');

    let html = '<div class="dental-tooth' + toothClass + '"';
    html += ' style="background:' + bgColor + ';border-color:' + borderColor + ';color:' + textColor + ';"';
    html += ' onclick="showToothDetails(\'' + codeStr + '\')"';
    html += ' title="' + fullTooltip.replace(/"/g, '&quot;') + '">';
    html += '<span class="tooth-code">' + label + '</span>';
    
    const indicators = [];
    if (hasProcs && !missing) {
        indicators.push('<span class="tooth-dot" style="background:' + textColor + ';"></span>');
        indicators.push('<span class="proc-count" style="background:' + bgColor + ';">' + procs.length + '</span>');
    }
    if (hasPlan) {
        indicators.push('<span class="tooth-indicator plan-indicator" title="خطة علاجية">📋</span>');
    }
    if (hasHistory) {
        indicators.push('<span class="tooth-indicator history-indicator" title="تاريخ حالة">📊</span>');
    }
    if (replaced) {
        indicators.push('<span class="tooth-indicator replaced-indicator" title="سن مستبدل">✓</span>');
    }
    if (missing && !replaced) {
        indicators.push('<span class="tooth-indicator missing-indicator" title="سن مفقود">✕</span>');
    }
    html += indicators.join('');
    
    html += '</div>';
    
    return html;
}

// Render the dental chart
function renderDentalChart(type) {
    const container = document.getElementById('dentalChartContainer');
    if (!container) return;

    // إذا لم يتم تحديد نوع، اختر تلقائياً بناءً على عمر المريض
    if (!type) {
        type = patientShowDeciduous ? 'deciduous' : 'permanent';
    }

    const isPermanent = type === 'permanent';
    let allTeeth = [];

    if (isPermanent) {
        // الأسنان الدائمة - الترتيب الصحيح حسب نظام FDI مع مراعاة RTL
        // الفك العلوي: من اليمين (18) إلى اليسار (11) ثم من اليسار (21) إلى اليمين (28)
        const upperRight = [18,17,16,15,14,13,12,11];
        const upperLeft = [21,22,23,24,25,26,27,28];
        // الفك السفلي: من اليسار (31) إلى اليمين (38) ثم من اليمين (41) إلى اليسار (48)
        const lowerLeft = [31,32,33,34,35,36,37,38];
        const lowerRight = [41,42,43,44,45,46,47,48];
        allTeeth = [
            { arch: 'upper', teeth: upperRight.concat(upperLeft) },
            { arch: 'lower', teeth: lowerLeft.concat(lowerRight) }
        ];
    } else {
        // الأسنان اللبنية - الترتيب الصحيح
        const upperRight = [55,54,53,52,51];
        const upperLeft = [61,62,63,64,65];
        const lowerLeft = [71,72,73,74,75];
        const lowerRight = [81,82,83,84,85];
        allTeeth = [
            { arch: 'upper', teeth: upperRight.concat(upperLeft) },
            { arch: 'lower', teeth: lowerLeft.concat(lowerRight) }
        ];
    }

    // تحديد عدد الأسنان في الصف
    const teethPerRow = allTeeth[0].teeth.length;
    const isMobile = window.innerWidth < 480;
    const isTablet = window.innerWidth >= 480 && window.innerWidth < 768;
    
    // تحديد عدد الأسنان في كل صف فرعي
    let chunkSize = teethPerRow;
    if (isMobile) {
        chunkSize = Math.ceil(teethPerRow / 2);
    } else if (isTablet && teethPerRow > 14) {
        chunkSize = Math.ceil(teethPerRow / 2);
    }
    
    let html = '<div class="dental-chart">';
    allTeeth.forEach((arch, index) => {
        html += '<div class="dental-arch">';
        html += '<div class="dental-arch-title">' + (arch.arch === 'upper' ? 'الفك العلوي' : 'الفك السفلي') + '</div>';
        html += '<div class="dental-teeth-row">';
        
        // إذا كانت الشاشة صغيرة، نقسم الأسنان إلى صفين
        if (chunkSize < teethPerRow) {
            const firstHalf = arch.teeth.slice(0, chunkSize);
            const secondHalf = arch.teeth.slice(chunkSize);
            
            // عرض النصف الأول
            firstHalf.forEach(code => {
                html += createToothElement(code, arch.arch);
            });
            
            // إضافة سطر جديد
            html += '</div><div class="dental-teeth-row" style="margin-top:2px;">';
            
            // عرض النصف الثاني
            secondHalf.forEach(code => {
                html += createToothElement(code, arch.arch);
            });
        } else {
            // عرض جميع الأسنان في صف واحد
            arch.teeth.forEach(code => {
                html += createToothElement(code, arch.arch);
            });
        }
        
        html += '</div></div>';
    });
    html += '</div>';

    container.innerHTML = html;
    // إعادة تطبيق مستوى التكبير الحالي
    container.style.transform = 'scale(' + dentalChartZoom + ')';
    container.style.transformOrigin = 'top center';
    
    buildLegend();
}

// Build dynamic legend from procedures data using service_icon_color
function buildLegend() {
    const legendEl = document.getElementById('dentalLegend');
    if (!legendEl) return;
    let html = '';
    // Static legend items (always shown)
    html += '<div class="dental-legend-item"><div class="dental-legend-color" style="background:#e9ecef;border-color:#adb5bd;"></div><span>سليم</span></div>';
    html += '<div class="dental-legend-item"><div class="dental-legend-color" style="background:#212529;border-color:#000;"></div><span>مفقود / مخلوع</span></div>';
    html += '<div class="dental-legend-item"><div class="dental-legend-color" style="background:#20c997;border-color:#20c997;"></div><span>مستبدل (زرع/جسر)</span></div>';
    html += '<div class="dental-legend-item"><div class="dental-legend-color" style="background:#ff6b6b;border-color:#ff6b6b;"></div><span>مكسور</span></div>';
    html += '<div class="dental-legend-item"><div class="dental-legend-color" style="background:#ffa500;border-color:#ffa500;"></div><span>يحتاج علاج</span></div>';
    html += '<div class="dental-legend-item"><div class="dental-legend-color" style="background:#6c5ce7;border-color:#6c5ce7;"></div><span>متوج</span></div>';
    html += '<div class="dental-legend-item"><div class="dental-legend-color" style="background:#6c757d;border-color:#6c757d;"></div><span>مطمور</span></div>';
    html += '<div class="dental-legend-item"><div class="dental-legend-color plan-indicator" style="background:transparent;border:none;color:#3b82f6;font-size:1.2em;">📋</div><span>خطة علاجية</span></div>';
    html += '<div class="dental-legend-item"><div class="dental-legend-color history-indicator" style="background:transparent;border:none;color:#6c757d;font-size:1.2em;">📊</div><span>تاريخ حالة</span></div>';
    if (!teethProcedures || !teethProcedures.length) {
        legendEl.innerHTML = html;
        return;
    }
    const colorMap = {};
    teethProcedures.forEach(p => {
        const c = getProcedureColor(p);
        if (!colorMap[c]) {
            colorMap[c] = { color: c, name: p.service_name_ar || p.service_name, count: 0 };
        }
        colorMap[c].count++;
    });
    // Dynamic procedure colors
    Object.keys(colorMap).forEach(c => {
        html += '<div class="dental-legend-item"><div class="dental-legend-color" style="background:' + c + ';"></div><span>' + htmlspecialchars(colorMap[c].name) + '</span></div>';
    });
    legendEl.innerHTML = html;
}

// Show tooth details modal with tabs
function showToothDetails(toothCode) {
    const modal = new bootstrap.Modal(document.getElementById('toothDetailModal'));
    document.getElementById('toothDetailCode').textContent = '(' + toothCode + ')';

    const procs = toothProcedureMap[toothCode] || [];
    const plans = treatmentPlanItems && treatmentPlanItems[toothCode] ? treatmentPlanItems[toothCode] : [];
    const history = toothConditionHistory && toothConditionHistory[toothCode] ? toothConditionHistory[toothCode] : [];
    const toothName = allTeethInfo && allTeethInfo[toothCode] ? allTeethInfo[toothCode] : null;
    const statusObj = toothStatuses && toothStatuses[toothCode] ? toothStatuses[toothCode] : null;
    const status = statusObj ? (typeof statusObj === 'object' ? (statusObj.status || 'EXISTS') : statusObj) : 'EXISTS';

    const body = document.getElementById('toothDetailBody');

    // Build tab navigation - only show tabs with content
    let tabNav = '';
    tabNav += '<ul class="nav nav-tabs" role="tablist">';
    // Procedures tab - only if there are procedures
    if (procs.length > 0) {
        tabNav += '<li class="nav-item" role="presentation"><button class="nav-link active" id="procedures-tab" data-bs-toggle="tab" data-bs-target="#procedures-tab-pane" type="button" role="tab" aria-controls="procedures-tab-pane" aria-selected="true">الإجراءات</button></li>';
    }
    // Plan tab - always show
    tabNav += '<li class="nav-item" role="presentation"><button class="nav-link ' + (procs.length === 0 ? 'active' : '') + '" id="plan-tab" data-bs-toggle="tab" data-bs-target="#plan-tab-pane" type="button" role="tab" aria-controls="plan-tab-pane" aria-selected="' + (procs.length === 0 ? 'true' : 'false') + '">الخطة العلاجية</button></li>';
    // History tab - only if there are condition history records
    if (history.length > 0) {
        tabNav += '<li class="nav-item" role="presentation"><button class="nav-link" id="history-tab" data-bs-toggle="tab" data-bs-target="#history-tab-pane" type="button" role="tab" aria-controls="history-tab-pane" aria-selected="false">تاريخ الحالة</button></li>';
    }
    tabNav += '<li class="nav-item" role="presentation"><button class="nav-link" id="status-tab" data-bs-toggle="tab" data-bs-target="#status-tab-pane" type="button" role="tab" aria-controls="status-tab-pane" aria-selected="false">الحالة</button></li>';
    tabNav += '</ul>';

    // Build tab content
    let tabContent = '';
    tabContent += '<div class="tab-content">';
    
    // Procedures tab - only if there are procedures
    if (procs.length > 0) {
        let proceduresContent = '';
        proceduresContent += '<div class="mb-3"><strong>الإجراءات المنفذة (' + procs.length + '):</strong></div>';
        procs.forEach((proc, idx) => {
            const color = getProcedureColor(proc);
            const visitUrl = '../visits/visits.php?action=view&id=' + proc.visit_id;
            proceduresContent += '<div class="tooth-detail-item">';
            proceduresContent += '<div class="d-flex align-items-center gap-2 mb-1">';
            proceduresContent += '<span style="width:10px;height:10px;border-radius:50%;background:' + color + ';display:inline-block;"></span>';
            proceduresContent += '<span class="tooth-detail-service">' + htmlspecialchars(proc.service_name_ar || proc.service_name) + '</span>';
            proceduresContent += '</div>';
            proceduresContent += '<div class="tooth-detail-date">';
            proceduresContent += '<i class="bi bi-calendar3 me-1"></i>' + (proc.visit_date || '---');
            proceduresContent += ' | <i class="bi bi-file-text me-1"></i><a href="' + visitUrl + '" target="_blank">زيارة: ' + htmlspecialchars(proc.visit_number || '') + '</a>';
            proceduresContent += '</div>';
            if (proc.doctor_first_name) {
                proceduresContent += '<div class="tooth-detail-doctor"><i class="bi bi-person me-1"></i>د. ' + htmlspecialchars(proc.doctor_first_name + ' ' + (proc.doctor_last_name || '')) + '</div>';
            }
            proceduresContent += '</div>';
        });
        tabContent += '<div class="tab-pane fade show active" id="procedures-tab-pane" role="tabpanel" aria-labelledby="procedures-tab">' + proceduresContent + '</div>';
    }

    // Treatment plan tab
    let planContent = '';
    planContent += '<div class="d-flex justify-content-between align-items-center mb-3">';
    planContent += '<strong>بنود الخطة العلاجية (' + plans.length + ')</strong>';
    planContent += '<button type="button" class="btn btn-sm btn-success" onclick="editPlanItem(\'' + toothCode + '\', 0)">';
    planContent += '<i class="bi bi-plus-lg me-1"></i>إضافة بند</button>';
    planContent += '</div>';
    if (plans.length > 0) {
        plans.forEach((plan, idx) => {
            planContent += '<div class="tooth-detail-item mb-2 p-2 border rounded">';
            planContent += '<div class="d-flex justify-content-between align-items-start mb-1">';
            planContent += '<div><strong>' + (plan.service_name_ar || plan.service_name || '---') + '</strong>';
            planContent += '<span class="ms-2 badge ' + (plan.status === 'COMPLETED' ? 'bg-success' : (plan.status === 'IN_PROGRESS' ? 'bg-info' : 'bg-warning')) + '">' + (plan.status || 'PENDING') + '</span></div>';
            planContent += '<div class="d-flex gap-1">';
            planContent += '<button class="btn btn-sm tp-btn btn-outline-warning" onclick="editPlanItem(\'' + toothCode + '\', ' + plan.id + ')" title="تعديل"><i class="bi bi-pencil"></i></button>';
            planContent += '<button class="btn btn-sm tp-btn btn-outline-danger" onclick="deletePlanItem(\'' + toothCode + '\', ' + plan.id + ')" title="حذف"><i class="bi bi-trash"></i></button>';
            planContent += '</div>';
            planContent += '</div>';
            planContent += '<div class="small text-muted">';
            planContent += 'أولوية: ' + (plan.priority || '---');
            if (plan.estimated_cost) planContent += ' | تكلفة: $' + plan.estimated_cost;
            planContent += '</div>';
            if (plan.notes) planContent += '<div class="small text-muted mt-1">ملاحظات: ' + htmlspecialchars(plan.notes) + '</div>';
            planContent += '</div>';
        });
    } else {
        planContent += '<div class="text-center text-muted py-3"><i class="bi bi-info-circle fs-1 d-block mb-2"></i>لا توجد خطة علاجية لهذا السن</div>';
    }
    tabContent += '<div class="tab-pane fade' + (procs.length === 0 ? ' show active' : '') + '" id="plan-tab-pane" role="tabpanel" aria-labelledby="plan-tab">' + planContent + '</div>';

    // Condition history tab
    let historyContent = '';
    if (history.length > 0) {
        historyContent += '<div class="mb-3"><strong>سجل حالة السن (' + history.length + '):</strong></div>';
        history.forEach((item, idx) => {
            const before = item.condition_before ? JSON.parse(item.condition_before) : null;
            const after = item.condition_after ? JSON.parse(item.condition_after) : null;
            historyContent += '<div class="tooth-detail-item mb-3">';
            historyContent += '<div class="d-flex justify-content-between align-items-center mb-2">';
            historyContent += '<strong>التقييم #' + (idx + 1) + '</strong>';
            historyContent += '<small class="text-muted"><i class="bi bi-calendar3 me-1"></i>' + item.assessment_date + '</small>';
            historyContent += '</div>';
            if (before || after) {
                historyContent += '<div class="row">';
                if (before) {
                    historyContent += '<div class="col-md-6"><strong>قبل:</strong><pre class="history-json">' + JSON.stringify(before, null, 2) + '</pre></div>';
                }
                if (after) {
                    historyContent += '<div class="col-md-6"><strong>بعد:</strong><pre class="history-json">' + JSON.stringify(after, null, 2) + '</pre></div>';
                }
                historyContent += '</div>';
            }
            if (item.notes) {
                historyContent += '<div class="mb-2"><strong>الملاحظات:</strong> ' + item.notes + '</div>';
            }
            historyContent += '</div>';
        });
    } else {
        historyContent += '<div class="text-center text-muted py-3"><i class="bi bi-info-circle fs-1 d-block mb-2"></i>لا يوجد سجل حالة لهذا السن</div>';
    }
    tabContent += '<div class="tab-pane fade" id="history-tab-pane" role="tabpanel" aria-labelledby="history-tab">' + historyContent + '</div>';

    // Status tab
    let statusContent = '';
    statusContent += '<div class="mb-3"><strong>معلومات السن:</strong></div>';
    statusContent += '<div class="row mb-3">';
    statusContent += '<div class="col-md-6"><strong>كود FDI:</strong> ' + toothCode + '</div>';
    if (toothName) {
        statusContent += '<div class="col-md-6"><strong>الاسم:</strong> ' + (toothName.name_ar || toothName.name_en) + '</div>';
    }
    statusContent += '<div class="col-md-6"><strong>الحالة:</strong> ' + getToothStatusDisplay(toothCode) + '</div>';
    statusContent += '<div class="col-md-6"><strong>النوع:</strong> ' + (toothName ? (toothName.tooth_type === 'PERMANENT' ? 'دائمة' : 'لبنية') : '---') + '</div>';
    statusContent += '<div class="col-md-6"><strong>الربع:</strong> ' + (toothName ? (toothName.quadrant || '---') : '---') + '</div>';
    statusContent += '<div class="col-md-6"><strong>السطح:</strong> ' + (toothName ? (toothName.short_name_ar || toothName.short_name_en || '---') : '---') + '</div>';
    statusContent += '</div>';

    const missing = isToothMissing(toothCode);
    const replaced = missing && isToothReplaced(toothCode, procs);
    let statusHtml = '';
    if (missing && !replaced) {
        statusHtml = '<div class="alert alert-dark mb-3"><i class="bi bi-x-circle me-2"></i>هذا السن <strong>مفقود</strong> ولم يتم تعويضه</div>';
    } else if (replaced) {
        statusHtml = '<div class="alert alert-success mb-3"><i class="bi bi-check-circle me-2"></i>هذا السن <strong>مستبدل</strong> (زرع/جسر)</div>';
    } else if (hasTreatmentPlan(toothCode)) {
        statusHtml = '<div class="alert alert-warning mb-3"><i class="bi bi-clipboard-check me-2"></i>هذا السن لديه <strong>خطة علاجية</strong> مخططة</div>';
    } else if (hasConditionHistory(toothCode)) {
        statusHtml = '<div class="alert alert-info mb-3"><i class="bi bi-clipboard-data me-2"></i>هذا السن لديه <strong>سجل علاجي</strong></div>';
    } else {
        statusHtml = '<div class="alert alert-success mb-3"><i class="bi bi-check-circle me-2"></i>هذا السن <strong>سليم</strong></div>';
    }

    tabContent += '<div class="tab-pane fade" id="status-tab-pane" role="tabpanel" aria-labelledby="status-tab">' + statusContent + statusHtml;
    const notes = getToothStatusNotes(toothCode);
    if (notes) {
        tabContent += '<div class="alert alert-light border mt-2"><strong>ملاحظات:</strong> ' + htmlspecialchars(notes) + '</div>';
    }
    tabContent += '<div class="mt-3 text-center">';
    tabContent += '<button type="button" class="btn btn-sm tp-btn btn-outline-primary" onclick="editToothStatus(\'' + toothCode + '\')">';
    tabContent += '<i class="bi bi-pencil-square me-1"></i>تعديل حالة السن</button>';
    tabContent += '</div>';
    tabContent += '</div>'; // tab-pane
    tabContent += '</div>'; // tab-content

    body.innerHTML = tabNav + tabContent;

    // Initialize Bootstrap tabs for dynamically generated content
    var tabEl = body.querySelectorAll('[data-bs-toggle="tab"]');
    tabEl.forEach(function(tabEl) {
        var tab = new bootstrap.Tab(tabEl);
        tabEl.addEventListener('click', function(e) {
            e.preventDefault();
            tab.show();
        });
    });

    modal.show();
}

function htmlspecialchars(str) {
    if (!str) return '';
    return String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

function switchToothType(type, btn) {
    document.querySelectorAll('.tooth-type-tab').forEach(t => t.classList.remove('active'));
    if (btn) btn.classList.add('active');
    // إعادة ضبط التكبير عند تبديل النوع
    dentalChartZoom = 1;
    const zoomLevel = document.getElementById('zoomLevel');
    if (zoomLevel) {
        zoomLevel.textContent = '100%';
    }
    renderDentalChart(type);
}

// ======== دالة التكيف مع تغيير حجم الشاشة ========
let resizeTimeout;
function handleResize() {
    clearTimeout(resizeTimeout);
    resizeTimeout = setTimeout(function() {
        // إعادة عرض المخطط مع الحفاظ على النوع الحالي
        const currentType = document.querySelector('.tooth-type-tab.active')?.textContent.includes('لبنية') ? 'deciduous' : 'permanent';
        // إعادة ضبط التكبير عند تغيير الحجم
        dentalChartZoom = 1;
        const zoomLevel = document.getElementById('zoomLevel');
        if (zoomLevel) {
            zoomLevel.textContent = '100%';
        }
        renderDentalChart(currentType);
    }, 300);
}

// Initialize dental chart on page load
document.addEventListener('DOMContentLoaded', function() {
    // تحديد النوع الافتراضي بناءً على عمر المريض
    const defaultType = patientShowDeciduous ? 'deciduous' : 'permanent';
    
    // تفعيل الزر المناسب
    document.querySelectorAll('.tooth-type-tab').forEach(tab => {
        const tabType = tab.textContent.includes('لبنية') ? 'deciduous' : 'permanent';
        if (tabType === defaultType) {
            tab.classList.add('active');
        } else {
            tab.classList.remove('active');
        }
    });
    
    renderDentalChart(defaultType);
    
    // إضافة مستمع لتغيير حجم النافذة
    window.addEventListener('resize', handleResize);
});

// ======== تعديل حالة السن ========
function editToothStatus(toothCode) {
    const statusLabels = {
        'EXISTS': 'موجود (سليم)',
        'MISSING': 'مفقود',
        'EXTRACTED': 'مخلوع',
        'TREATED_ELSEWHERE': 'معالج خارج العيادة',
        'FRACTURED': 'مكسور',
        'NEEDS_TREATMENT': 'يحتاج علاج',
        'CROWNED': 'متوج',
        'IMPACTED': 'مطمور',
        'ROOT_CANAL_TREATED': 'معالج لبية'
    };
    
    const currentStatus = (toothStatuses && toothStatuses[toothCode] && typeof toothStatuses[toothCode] === 'object') 
        ? toothStatuses[toothCode].status : 'EXISTS';
    const currentNotes = (toothStatuses && toothStatuses[toothCode] && typeof toothStatuses[toothCode] === 'object')
        ? (toothStatuses[toothCode].notes || '') : '';
    
    const toothName = allTeethInfo && allTeethInfo[toothCode] ? (allTeethInfo[toothCode].name_ar || toothCode) : toothCode;
    
    let options = '';
    Object.entries(statusLabels).forEach(([value, label]) => {
        const sel = value === currentStatus ? ' selected' : '';
        options += '<option value="' + value + '"' + sel + '>' + label + '</option>';
    });
    
    const form = `
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">تعديل حالة السن ${toothName} (${toothCode})</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label">حالة السن</label>
                    <select class="form-select" id="editStatusValue">${options}</select>
                </div>
                <div class="mb-3">
                    <label class="form-label">ملاحظات</label>
                    <textarea class="form-control" id="editStatusNotes" rows="3">${htmlspecialchars(currentNotes)}</textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                <button type="button" class="btn btn-primary" onclick="saveToothStatus('${toothCode}')">
                    <i class="bi bi-check-lg me-1"></i>حفظ
                </button>
            </div>
        </div>`;
    
    // Show in a new modal
    document.getElementById('toothEditBody').innerHTML = form;
    const editModal = new bootstrap.Modal(document.getElementById('toothEditModal'));
    editModal.show();
}

function saveToothStatus(toothCode) {
    const newStatus = document.getElementById('editStatusValue').value;
    const notes = document.getElementById('editStatusNotes').value;
    const patientId = <?php echo $patient['id']; ?>;
    
    // Get patient_tooth_id if exists
    let patientToothId = null;
    if (toothStatuses && toothStatuses[toothCode] && typeof toothStatuses[toothCode] === 'object') {
        patientToothId = toothStatuses[toothCode].patient_tooth_id || null;
    }
    
    const csrfToken = document.querySelector('[name="csrf_token"]')?.value || '';
    
    fetch('patients.php?action=update_tooth_status_ajax', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({
            patient_id: patientId,
            tooth_code: toothCode,
            tooth_status: newStatus,
            notes: notes,
            patient_tooth_id: patientToothId || '',
            csrf_token: csrfToken
        })
    })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            // Update local data
            if (!toothStatuses) toothStatuses = {};
            toothStatuses[toothCode] = { 
                status: newStatus, 
                notes: notes, 
                patient_tooth_id: res.patient_tooth_id || patientToothId,
                name_ar: res.tooth_name || ''
            };
            
            // Close modals safely
            const editModal = bootstrap.Modal.getInstance(document.getElementById('toothEditModal'));
            const detailModal = bootstrap.Modal.getInstance(document.getElementById('toothDetailModal'));
            if (editModal) editModal.hide();
            if (detailModal) detailModal.hide();
            
            // Reopen tooth detail with updated data after delay
            setTimeout(function() {
                showToothDetails(toothCode);
            }, 300);
            
            // Re-render chart
            var activeTab = document.querySelector('.tooth-type-tab.active');
            var chartType = (activeTab && activeTab.textContent.includes('لبنية')) ? 'deciduous' : 'permanent';
            renderDentalChart(chartType);
        } else {
            alert('خطأ: ' + (res.message || 'فشل الحفظ'));
        }
    })
    .catch(err => {
        console.error('Save error:', err);
        alert('خطأ في الاتصال');
    });
}

// ======== Plan Item Management ========
<?php
// Pass dental services to JS for the plan item form
$dentalServices = [];
$stmt = $pdo->query("SELECT id, service_name_ar, price FROM services WHERE department_id = 1 AND is_active = 1 ORDER BY service_name_ar");
$dentalServices = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<?php
$doctorsList = [];
try { $doctorsList = $pdo->query("SELECT id, CONCAT(first_name,' ',last_name) as name FROM employees WHERE employee_type='DOCTOR' AND (employment_status='ACTIVE' OR employment_status IS NULL) ORDER BY first_name")->fetchAll(PDO::FETCH_ASSOC); } catch (Exception $e) {}
?>
const dentalServices = <?php echo json_encode($dentalServices); ?>;
const doctorsList = <?php echo json_encode($doctorsList); ?>;

function editPlanItem(toothCode, itemId) {
    const existing = (itemId > 0 && treatmentPlanItems && treatmentPlanItems[toothCode]) 
        ? treatmentPlanItems[toothCode].find(p => p.id == itemId) : null;
    
    const srv = existing ? existing.service_id : '';
    const cost = existing ? (existing.estimated_cost || '') : '';
    const notes = existing ? (existing.notes || '') : '';
    const priority = existing ? (existing.priority || 'MEDIUM') : 'MEDIUM';
    const restDays = existing ? (existing.rest_days || 0) : 0;
    const followupDays = existing ? (existing.followup_days || 7) : 7;
    const doctorId = existing ? (existing.assigned_doctor_id || '') : '';
    
    const isNew = itemId === 0;
    const title = isNew ? 'إضافة بند للسن ' + toothCode : 'تعديل بند للسن ' + toothCode;
    
    let svcOptions = dentalServices.map(s => 
        '<option value="' + s.id + '"' + (s.id == srv ? ' selected' : '') + '>' + htmlspecialchars(s.service_name_ar) + ' ($' + s.price + ')</option>'
    ).join('');
    
    const form = `
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">${title}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="planItemToothCode" value="${toothCode}">
                <input type="hidden" id="planItemId" value="${itemId}">
                <div class="mb-3">
                    <label class="form-label">الخدمة</label>
                    <select class="form-select" id="planItemService">${svcOptions}</select>
                </div>
                <div class="mb-3">
                    <label class="form-label">الأولوية</label>
                    <select class="form-select" id="planItemPriority">
                        <option value="HIGH" ${priority === 'HIGH' ? 'selected' : ''}>عالية</option>
                        <option value="MEDIUM" ${priority === 'MEDIUM' ? 'selected' : ''}>متوسطة</option>
                        <option value="LOW" ${priority === 'LOW' ? 'selected' : ''}>منخفضة</option>
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label">التكلفة المقدرة</label>
                    <input type="number" step="0.01" class="form-control" id="planItemCost" value="${cost}">
                </div>
                <div class="mb-3">
                    <label class="form-label">الطبيب (الخطوة)</label>
                    <select class="form-select" id="planItemDoctor">
                        <option value="">-- افتراضي (طبيب الخطة) --</option>
                        ${doctorsList.map(d => '<option value="' + d.id + '"' + (d.id == doctorId ? ' selected' : '') + '>' + htmlspecialchars(d.name) + '</option>').join('')}
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label">فترة الراحة (أيام)</label>
                    <input type="number" min="0" class="form-control" id="planItemRestDays" value="${restDays}">
                </div>
                <div class="mb-3">
                    <label class="form-label">متابعة بعد (أيام) - للخطوة الأخيرة</label>
                    <input type="number" min="0" class="form-control" id="planItemFollowupDays" value="${followupDays}">
                </div>
                <div class="mb-3">
                    <label class="form-label">ملاحظات</label>
                    <textarea class="form-control" id="planItemNotes" rows="2">${htmlspecialchars(notes)}</textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                <button type="button" class="btn btn-primary" onclick="savePlanItem()">
                    <i class="bi bi-check-lg me-1"></i>حفظ
                </button>
            </div>
        </div>`;
    
    document.getElementById('toothEditBody').innerHTML = form;
    const editModal = new bootstrap.Modal(document.getElementById('toothEditModal'));
    editModal.show();
}

function savePlanItem() {
    const toothCode = document.getElementById('planItemToothCode').value;
    const itemId = document.getElementById('planItemId').value;
    const serviceId = document.getElementById('planItemService').value;
    const priority = document.getElementById('planItemPriority').value;
    const cost = document.getElementById('planItemCost').value;
    const notes = document.getElementById('planItemNotes').value;
    const restDays = document.getElementById('planItemRestDays').value;
    const followupDays = document.getElementById('planItemFollowupDays').value;
    const doctorId = document.getElementById('planItemDoctor').value;
    const csrfToken = document.querySelector('[name="csrf_token"]')?.value || '';
    
    const action = itemId == 0 ? 'tp_item_add' : 'tp_item_edit';
    const formData = new URLSearchParams({
        patient_id: <?php echo $patient['id']; ?>,
        tooth_code: toothCode,
        service_id: serviceId,
        priority: priority,
        estimated_cost: cost,
        notes: notes,
        rest_days: restDays,
        followup_days: followupDays,
        assigned_doctor_id: doctorId,
        item_id: itemId,
        csrf_token: csrfToken
    });
    
    fetch('patients.php?action=' + action, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: formData
    })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            // Reload the page to get fresh data
            location.reload();
        } else {
            alert('خطأ: ' + (res.message || 'فشل الحفظ'));
        }
    })
    .catch(err => alert('خطأ في الاتصال'));
}

function deletePlanItem(toothCode, itemId) {
    if (!confirm('هل أنت متأكد من حذف هذا البند؟')) return;
    
    const csrfToken = document.querySelector('[name="csrf_token"]')?.value || '';
    const formData = new URLSearchParams({
        item_id: itemId,
        csrf_token: csrfToken
    });
    
    fetch('patients.php?action=tp_item_delete', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: formData
    })
    .then(r => r.json())
    .then(res => {
        if (res.success) {
            location.reload();
        } else {
            alert('خطأ: ' + (res.message || 'فشل الحذف'));
        }
    })
    .catch(err => alert('خطأ في الاتصال'));
}

// Image Viewer Logic
let viewerOriginalImage = null;
let viewerRotation = 0;
let viewerFlipH = false;
let viewerFlipV = false;
let panX = 0, panY = 0;
let isDragging = false;
let dragStartX = 0, dragStartY = 0;
let dragPanX = 0, dragPanY = 0;

document.querySelectorAll('.view-image-btn').forEach(btn => {
    btn.addEventListener('click', function() {
        const src = this.dataset.imgSrc;
        const name = this.dataset.fileName;
        document.getElementById('viewerModalTitle').textContent = 'عرض: ' + name;
        document.getElementById('brightnessSlider').value = 100;
        document.getElementById('contrastSlider').value = 100;
        document.getElementById('saturationSlider').value = 100;
        document.getElementById('sharpnessSlider').value = 100;
        document.getElementById('zoomSlider').value = 100;
        viewerRotation = 0;
        viewerFlipH = false;
        viewerFlipV = false;
        panX = 0; panY = 0;

        const img = new Image();
        img.onload = function() {
            viewerOriginalImage = img;
            renderViewerImage();
        };
        img.onerror = function() {
            const canvas = document.getElementById('viewerCanvas');
            const ctx = canvas.getContext('2d');
            canvas.width = 400;
            canvas.height = 200;
            ctx.fillStyle = '#333';
            ctx.fillRect(0, 0, 400, 200);
            ctx.fillStyle = '#fff';
            ctx.font = '20px sans-serif';
            ctx.textAlign = 'center';
            ctx.fillText('فشل تحميل الصورة', 200, 110);
        };
        img.src = src;
        new bootstrap.Modal(document.getElementById('imageViewerModal')).show();
    });
});

function renderViewerImage() {
    if (!viewerOriginalImage) return;
    const canvas = document.getElementById('viewerCanvas');
    const ctx = canvas.getContext('2d');
    const bw = parseFloat(document.getElementById('brightnessSlider').value) / 100;
    const ct = parseFloat(document.getElementById('contrastSlider').value) / 100;
    const sat = parseFloat(document.getElementById('saturationSlider').value) / 100;
    const shp = parseFloat(document.getElementById('sharpnessSlider').value);
    const zoomVal = parseFloat(document.getElementById('zoomSlider').value);
    const zoom = zoomVal / 100;

    let w = viewerOriginalImage.naturalWidth;
    let h = viewerOriginalImage.naturalHeight;
    if (viewerRotation % 180 !== 0) { const t = w; w = h; h = t; }

    canvas.width = w;
    canvas.height = h;

    ctx.save();
    ctx.translate(w / 2, h / 2);
    ctx.rotate(viewerRotation * Math.PI / 180);
    ctx.scale(viewerFlipH ? -1 : 1, viewerFlipV ? -1 : 1);
    ctx.drawImage(viewerOriginalImage, -viewerOriginalImage.naturalWidth / 2, -viewerOriginalImage.naturalHeight / 2);
    ctx.restore();

    const imageData = ctx.getImageData(0, 0, canvas.width, canvas.height);
    applyPixelAdjustments(imageData, bw, ct, sat, shp);
    ctx.putImageData(imageData, 0, 0);

    if (shp < 95) {
        canvas.style.filter = `blur(${(100 - shp) * 0.04}px)`;
    } else {
        canvas.style.filter = 'none';
    }

    const container = document.getElementById('viewerModalBody');
    const cw = container.clientWidth;
    const ch = container.clientHeight;

    if (w * zoom <= cw && h * zoom <= ch) {
        panX = 0; panY = 0;
        canvas.style.transform = `translate(-50%, -50%) scale(${zoom})`;
    } else {
        const maxPanX = Math.max(0, (w * zoom - cw) / 2);
        const maxPanY = Math.max(0, (h * zoom - ch) / 2);
        panX = Math.max(-maxPanX, Math.min(maxPanX, panX));
        panY = Math.max(-maxPanY, Math.min(maxPanY, panY));
        canvas.style.transform = `translate(calc(-50% + ${panX}px), calc(-50% + ${panY}px)) scale(${zoom})`;
    }
    updateCursor();
}

function updateCursor() {
    const body = document.getElementById('viewerModalBody');
    const canvas = document.getElementById('viewerCanvas');
    const zoom = parseFloat(document.getElementById('zoomSlider').value) / 100;
    const w = canvas.width;
    const h = canvas.height;
    const cw = body.clientWidth;
    const ch = body.clientHeight;
    const needsPan = (w * zoom > cw || h * zoom > ch);
    body.style.cursor = needsPan ? (isDragging ? 'grabbing' : 'grab') : 'default';
}

function checkNeedsPan() {
    const body = document.getElementById('viewerModalBody');
    const canvas = document.getElementById('viewerCanvas');
    const zoom = parseFloat(document.getElementById('zoomSlider').value) / 100;
    const w = canvas.width;
    const h = canvas.height;
    const cw = body.clientWidth;
    const ch = body.clientHeight;
    return (w * zoom > cw || h * zoom > ch);
}

function applyPixelAdjustments(imageData, brightness, contrast, saturation, sharpness) {
    const data = imageData.data;
    const w = imageData.width;
    const h = imageData.height;
    const len = data.length;

    for (let i = 0; i < len; i += 4) {
        let r = data[i], g = data[i + 1], b = data[i + 2];

        r = r + (brightness - 1) * 255;
        g = g + (brightness - 1) * 255;
        b = b + (brightness - 1) * 255;

        r = ((r / 255 - 0.5) * contrast + 0.5) * 255;
        g = ((g / 255 - 0.5) * contrast + 0.5) * 255;
        b = ((b / 255 - 0.5) * contrast + 0.5) * 255;

        if (saturation !== 1) {
            const gray = 0.2989 * r + 0.5870 * g + 0.1140 * b;
            r = gray + (r - gray) * saturation;
            g = gray + (g - gray) * saturation;
            b = gray + (b - gray) * saturation;
        }

        data[i] = Math.min(255, Math.max(0, r));
        data[i + 1] = Math.min(255, Math.max(0, g));
        data[i + 2] = Math.min(255, Math.max(0, b));
    }

    if (sharpness > 105) {
        const output = new Uint8ClampedArray(data);
        const factor = (sharpness - 100) / 100;
        const center = 1 + 4 * factor;
        const edge = -1 * factor;
        const kernel = [0, edge, 0, edge, center, edge, 0, edge, 0];

        for (let y = 1; y < h - 1; y++) {
            for (let x = 1; x < w - 1; x++) {
                const idx = (y * w + x) * 4;
                for (let c = 0; c < 3; c++) {
                    let sum = 0;
                    for (let ky = -1; ky <= 1; ky++) {
                        for (let kx = -1; kx <= 1; kx++) {
                            const pIdx = ((y + ky) * w + (x + kx)) * 4 + c;
                            sum += data[pIdx] * kernel[(ky + 1) * 3 + (kx + 1)];
                        }
                    }
                    output[idx + c] = Math.min(255, Math.max(0, sum));
                }
                output[idx + 3] = data[idx + 3];
            }
        }

        for (let i = 0; i < len; i++) {
            data[i] = output[i];
        }
    }
}

// Mouse dragging for pan
const viewerCanvas = document.getElementById('viewerCanvas');
const viewerBody = document.getElementById('viewerModalBody');

viewerCanvas.addEventListener('mousedown', function(e) {
    const needsPan = checkNeedsPan();
    if (needsPan) {
        isDragging = true;
        dragStartX = e.clientX;
        dragStartY = e.clientY;
        dragPanX = panX;
        dragPanY = panY;
        updateCursor();
        e.preventDefault();
    }
});

document.addEventListener('mousemove', function(e) {
    if (isDragging) {
        panX = dragPanX + (e.clientX - dragStartX);
        panY = dragPanY + (e.clientY - dragStartY);
        renderViewerImage();
    }
});

document.addEventListener('mouseup', function() {
    if (isDragging) {
        isDragging = false;
        updateCursor();
    }
});

// Touch support
viewerCanvas.addEventListener('touchstart', function(e) {
    const needsPan = checkNeedsPan();
    if (needsPan) {
        const t = e.touches[0];
        isDragging = true;
        dragStartX = t.clientX;
        dragStartY = t.clientY;
        dragPanX = panX;
        dragPanY = panY;
        e.preventDefault();
    }
}, { passive: false });

document.addEventListener('touchmove', function(e) {
    if (isDragging && e.touches.length === 1) {
        const t = e.touches[0];
        panX = dragPanX + (t.clientX - dragStartX);
        panY = dragPanY + (t.clientY - dragStartY);
        renderViewerImage();
        e.preventDefault();
    }
}, { passive: false });

document.addEventListener('touchend', function() {
    isDragging = false;
});

// Slider events
document.querySelectorAll('#brightnessSlider, #contrastSlider, #saturationSlider, #sharpnessSlider, #zoomSlider').forEach(slider => {
    slider.addEventListener('input', renderViewerImage);
});

document.getElementById('rotateLeftBtn').addEventListener('click', function() {
    viewerRotation = (viewerRotation - 90) % 360;
    panX = 0; panY = 0;
    renderViewerImage();
});

document.getElementById('rotateRightBtn').addEventListener('click', function() {
    viewerRotation = (viewerRotation + 90) % 360;
    panX = 0; panY = 0;
    renderViewerImage();
});

document.getElementById('flipHBtn').addEventListener('click', function() {
    viewerFlipH = !viewerFlipH;
    renderViewerImage();
});

document.getElementById('flipVBtn').addEventListener('click', function() {
    viewerFlipV = !viewerFlipV;
    renderViewerImage();
});

document.getElementById('resetImageBtn').addEventListener('click', function() {
    document.getElementById('brightnessSlider').value = 100;
    document.getElementById('contrastSlider').value = 100;
    document.getElementById('saturationSlider').value = 100;
    document.getElementById('sharpnessSlider').value = 100;
    document.getElementById('zoomSlider').value = 100;
    viewerRotation = 0;
    viewerFlipH = false;
    viewerFlipV = false;
    panX = 0; panY = 0;
    renderViewerImage();
});

document.getElementById('downloadEditedBtn').addEventListener('click', function() {
    const canvas = document.getElementById('viewerCanvas');
    const link = document.createElement('a');
    link.download = 'edited_' + (document.getElementById('viewerModalTitle').textContent.replace('عرض: ', '') || 'image.png');
    link.href = canvas.toDataURL('image/png');
    document.body.appendChild(link);
    link.click();
    document.body.removeChild(link);
});

document.getElementById('imageViewerModal').addEventListener('hidden.bs.modal', function() {
    const canvas = document.getElementById('viewerCanvas');
    canvas.style.filter = 'none';
    canvas.style.transform = '';
    const ctx = canvas.getContext('2d');
    ctx.clearRect(0, 0, canvas.width, canvas.height);
    viewerOriginalImage = null;
    viewerRotation = 0;
    viewerFlipH = false;
    viewerFlipV = false;
    panX = 0; panY = 0;
    isDragging = false;
});

/* ===================== Merge Patient with Another Record ===================== */
let mergeSearchReady = false;
function escMerge(s) { return $('<div>').text(s == null ? '' : s).html(); }
function initMergeSearch() {
    if (mergeSearchReady) return;
    mergeSearchReady = true;
    var $input = $('#mergePatientSearch');
    var $box = $('#mergePatientSearchResults');
    var timer = null;
    $input.on('input', function () {
        var q = $.trim($input.val());
        clearTimeout(timer);
        if (q.length < 2) { $box.removeClass('show').empty(); return; }
        timer = setTimeout(function () {
            fetch(BASE_URL + '/pages/appointments/appointments.php?action=search_patients&term=' + encodeURIComponent(q), {
                headers: { 'X-CSRF-Token': window.csrfToken || '' }
            })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                $box.empty();
                var list = Array.isArray(data) ? data : [];
                if (!list.length) {
                    $box.append('<div class="header-search-empty">لا توجد نتائج مطابقة</div>');
                    $box.addClass('show');
                    return;
                }
                list.forEach(function (p) {
                    var $a = $('<a class="header-search-item"></a>');
                    var name = (p.label || '').split(' - ')[0];
                    $a.append('<div class="hsi-name">' + escMerge(name) + '</div>');
                    $a.append('<div class="hsi-num"><i class="fas fa-id-card me-1"></i>' + escMerge(p.patient_number) + '</div>');
                    $a.on('click', function (e) {
                        e.preventDefault();
                        $('#mergeTargetId').val(p.id);
                        $('#mergePatientSearch').val(p.label);
                        $('#mergeTargetLabel').html('<i class="bi bi-check-circle text-success me-1"></i>' + escMerge(p.label));
                        $box.removeClass('show').empty();
                    });
                    $box.append($a);
                });
                $box.addClass('show');
            })
            .catch(function () { $box.removeClass('show').empty(); });
        }, 250);
    });
    $(document).on('click', function (e) {
        if (!$(e.target).closest('#mergePatientSearchResults').length && !$(e.target).is('#mergePatientSearch')) {
            $box.removeClass('show');
        }
    });
    $input.on('keydown', function (e) {
        if (e.key === 'Escape') { $box.removeClass('show'); $input.blur(); }
    });
}
function openMergePatientModal() {
    $('#mergeTargetId').val('');
    $('#mergePatientSearch').val('');
    $('#mergePatientSearchResults').removeClass('show').empty();
    $('#mergeTargetLabel').html('');
    $('#mergeResult').html('');
    initMergeSearch();
    var m = new bootstrap.Modal(document.getElementById('mergePatientModal'));
    m.show();
}
function confirmMerge() {
    var sourceId = parseInt(document.getElementById('mergeSourceId').value, 10);
    var targetId = parseInt($('#mergeTargetId').val() || '0', 10);
    if (!targetId) { alert('الرجاء اختيار مريض هدف من نتائج البحث'); return; }
    if (targetId === sourceId) { alert('لا يمكن الدمج مع نفس المريض'); return; }
    if (!confirm('سيتم نقل كافة بيانات المريض الحالي إلى المريض المحدد، ثم حذف سجل المريض الحالي نهائيًا. هل تريد المتابعة؟')) return;
    var csrfToken = document.querySelector('[name="csrf_token"]')?.value || '';
    var fd = new FormData();
    fd.append('csrf_token', csrfToken);
    fd.append('source_id', sourceId);
    fd.append('target_id', targetId);
    $('#mergeResult').html('<div class="text-center py-2"><div class="spinner-border spinner-border-sm" role="status"></div> جارٍ الدمج...</div>');
    fetch('patients.php?action=merge', { method: 'POST', body: fd })
        .then(r => r.json())
        .then(function (data) {
            if (data.success) {
                window.location.href = 'patients.php?action=view&id=' + targetId;
            } else {
                $('#mergeResult').html('<div class="alert alert-danger mb-0">' + (data.message || 'حدث خطأ غير متوقع') + '</div>');
            }
        })
        .catch(function () {
            $('#mergeResult').html('<div class="alert alert-danger mb-0">تعذر الاتصال بالخادم</div>');
        });
}
</script>