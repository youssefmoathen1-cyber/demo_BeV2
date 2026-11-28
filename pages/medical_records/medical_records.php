<?php
// pages/medical_records/medical_records.php
require_once '../../config/config.php';

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    echo "<script>window.location.href = '../../auth/login.php';</script>";
    exit;
}

// التحقق من الصلاحيات
if (!hasPermission('medical_records', 'allow_view')) {
    echo "<script>window.location.href = '../../unauthorized.php';</script>";
    exit;
}

// دالة إنشاء رقم السجل الطبي
function generateMedicalRecordNumber($pdo) {
    $year = date('Y');
    $stmt = $pdo->prepare("SELECT record_number FROM medical_records WHERE record_number LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute(["MR-{$year}-%"]);
    $lastRecord = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($lastRecord) {
        $lastNumber = intval(substr($lastRecord['record_number'], -4));
        $newNumber = str_pad($lastNumber + 1, 4, '0', STR_PAD_LEFT);
    } else {
        $newNumber = '0001';
    }
    
    return "MR-{$year}-{$newNumber}";
}

// دالة إنشاء رقم الوصفة الطبية
function generatePrescriptionNumber($pdo) {
    $year = date('Y');
    $stmt = $pdo->prepare("SELECT prescription_number FROM prescriptions WHERE prescription_number LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute(["RX-{$year}-%"]);
    $lastPrescription = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($lastPrescription) {
        $lastNumber = intval(substr($lastPrescription['prescription_number'], -4));
        $newNumber = str_pad($lastNumber + 1, 4, '0', STR_PAD_LEFT);
    } else {
        $newNumber = '0001';
    }
    
    return "RX-{$year}-{$newNumber}";
}

// دالة جلب العلامات الحيوية
function getMedicalRecordVitals($pdo, $recordId) {
    try {
        $stmt = $pdo->prepare("
            SELECT * FROM vital_signs 
            WHERE source_type = 'MEDICAL_RECORD' AND source_id = ? 
            ORDER BY recorded_at DESC
        ");
        $stmt->execute([$recordId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error getting vitals: " . $e->getMessage());
        return [];
    }
}

// دالة إضافة العلامات الحيوية
function addMedicalRecordVitals($pdo, $recordId, $vitals, $userId) {
    if (empty($vitals)) return false;
    
    try {
        $stmt = $pdo->prepare("
            INSERT INTO vital_signs (
                source_type, source_id, recorded_at,
                blood_pressure_systolic, blood_pressure_diastolic,
                heart_rate, respiratory_rate, temperature, oxygen_saturation,
                blood_glucose, weight, height, bmi, pain_level,
                notes, recorded_by
            ) VALUES (
                'MEDICAL_RECORD', :source_id, NOW(),
                :blood_pressure_systolic, :blood_pressure_diastolic,
                :heart_rate, :respiratory_rate, :temperature, :oxygen_saturation,
                :blood_glucose, :weight, :height, :bmi, :pain_level,
                :notes, :recorded_by
            )
        ");
        
        $bmi = null;
        if (!empty($vitals['weight']) && !empty($vitals['height']) && $vitals['height'] > 0) {
            $heightInMeters = $vitals['height'] / 100;
            $bmi = $vitals['weight'] / ($heightInMeters * $heightInMeters);
            $bmi = round($bmi, 2);
        }
        
        return $stmt->execute([
            ':source_id' => $recordId,
            ':blood_pressure_systolic' => $vitals['blood_pressure_systolic'] ?? null,
            ':blood_pressure_diastolic' => $vitals['blood_pressure_diastolic'] ?? null,
            ':heart_rate' => $vitals['heart_rate'] ?? null,
            ':respiratory_rate' => $vitals['respiratory_rate'] ?? null,
            ':temperature' => $vitals['temperature'] ?? null,
            ':oxygen_saturation' => $vitals['oxygen_saturation'] ?? null,
            ':blood_glucose' => $vitals['blood_glucose'] ?? null,
            ':weight' => $vitals['weight'] ?? null,
            ':height' => $vitals['height'] ?? null,
            ':bmi' => $bmi,
            ':pain_level' => $vitals['pain_level'] ?? null,
            ':notes' => $vitals['notes'] ?? null,
            ':recorded_by' => $userId
        ]);
    } catch (PDOException $e) {
        error_log("Error adding vitals: " . $e->getMessage());
        return false;
    }
}

// دالة جلب التشخيصات
function getDiagnosesList($pdo) {
    try {
        $stmt = $pdo->query("SELECT * FROM diagnoses WHERE is_active = 1 ORDER BY diagnosis_name_ar");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }
}

// دالة جلب الأدوية
function getMedicationsList($pdo) {
    try {
        $stmt = $pdo->query("SELECT * FROM medications WHERE is_active = 1 ORDER BY medication_name_ar");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return [];
    }
}

// دالة جلب إحصائيات السجلات
function getMedicalRecordsStats($pdo) {
    $stats = [];

    // تصفية الإحصائيات حسب الملكية حتى تطابق القائمة المعروضة
    $scope = resourcePermissions()->scopeWhereSql('medical_record', '');
    $scoped = $scope !== null && $scope['sql'] !== '1=1';
    $scopeParams = $scoped ? $scope['params'] : [];

    try {
        $generalStmt = $pdo->prepare("
            SELECT 
                COUNT(*) as total_records,
                SUM(CASE WHEN DATE(record_date) = CURDATE() THEN 1 ELSE 0 END) as today_records,
                SUM(CASE WHEN status = 'ACTIVE' THEN 1 ELSE 0 END) as active_records,
                SUM(CASE WHEN follow_up_date = CURDATE() THEN 1 ELSE 0 END) as today_followups
            FROM medical_records
            " . ($scoped ? 'WHERE ' . $scope['sql'] : '') . "
        ");
        $generalStmt->execute($scopeParams);
        $stats['general'] = $generalStmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$stats['general']) {
            $stats['general'] = [
                'total_records' => 0,
                'today_records' => 0,
                'active_records' => 0,
                'today_followups' => 0
            ];
        }
        
        $typeStmt = $pdo->prepare("
            SELECT 
                record_type,
                COUNT(*) as count
            FROM medical_records
            WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
            " . ($scoped ? 'AND ' . $scope['sql'] : '') . "
            GROUP BY record_type
        ");
        $typeStmt->execute($scopeParams);
        $stats['types'] = $typeStmt->fetchAll(PDO::FETCH_ASSOC);
        
    } catch (PDOException $e) {
        error_log("Error getting stats: " . $e->getMessage());
        $stats['general'] = [
            'total_records' => 0,
            'today_records' => 0,
            'active_records' => 0,
            'today_followups' => 0
        ];
        $stats['types'] = [];
    }
    
    return $stats;
}

// معالجة النماذج
$action = $_GET['action'] ?? 'list';
$recordId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$patientId = isset($_GET['patient_id']) ? (int)$_GET['patient_id'] : 0;
$visitId = isset($_GET['visit_id']) ? (int)$_GET['visit_id'] : 0;
$prescriptionId = isset($_GET['id']) ? (int)$_GET['id'] : 0; 

// توجيه طلبات الوصفات الطبية للملف المستقل
$prescriptionActions = ['prescriptions', 'view_prescription', 'edit_prescription', 'add_prescription'];
if ($_SERVER['REQUEST_METHOD'] === 'GET' && in_array($action, $prescriptionActions)) {
    $redirectMap = [
        'prescriptions' => '../prescriptions/prescriptions.php',
        'view_prescription' => '../prescriptions/prescriptions.php?action=view&id=' . $prescriptionId,
        'edit_prescription' => '../prescriptions/prescriptions.php?action=edit&id=' . $prescriptionId,
        'add_prescription' => '../prescriptions/prescriptions.php?action=add&record_id=' . $recordId,
    ];
    header('Location: ' . $redirectMap[$action]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = cleanInput($_POST);
    
    try {
        switch ($action) {
            case 'add':
                handleAddMedicalRecord($pdo, $data);
                break;
            case 'edit':
                handleEditMedicalRecord($pdo, $data, $recordId);
                break;
            case 'add_from_visit':
                handleAddMedicalRecordFromVisit($pdo, $data);
                break;
            case 'add_prescription':
                handleAddPrescription($pdo, $data, $recordId);
                break;
            case 'edit_prescription':
                handleEditPrescription($pdo, $data, isset($_GET['prescription_id']) ? (int)$_GET['prescription_id'] : 0);
                break;
        }
    } catch (Exception $e) {
        showMessage('error', 'حدث خطأ: ');
        echo "<script>window.location.href = 'medical_records.php';</script>";
        exit;
    }
}

// دوال المعالجة
function handleAddMedicalRecord($pdo, $data) {
    try {
        $pdo->beginTransaction();
        
        if (empty($data['patient_id'])) {
            showMessage('error', 'يرجى اختيار المريض');
            echo "<script>window.location.href = 'medical_records.php';</script>";
            exit;
        }
        
        $checkPatient = $pdo->prepare("SELECT id FROM patients WHERE id = ?");
        $checkPatient->execute([$data['patient_id']]);
        if (!$checkPatient->fetch()) {
            showMessage('error', 'المريض غير موجود في قاعدة البيانات');
            echo "<script>window.location.href = 'medical_records.php';</script>";
            exit;
        }
        
        $recordNumber = generateMedicalRecordNumber($pdo);
        
        $stmt = $pdo->prepare("
            INSERT INTO medical_records (
                record_number, patient_id, visit_id, doctor_id, record_type,
                chief_complaint, history_of_present_illness, past_medical_history,
                family_history, social_history, review_of_systems, physical_examination,
                assessment, diagnosis, treatment_plan, procedures_done,
                recommendations, follow_up_date, status, record_date, created_by
            ) VALUES (
                :record_number, :patient_id, :visit_id, :doctor_id, :record_type,
                :chief_complaint, :history_of_present_illness, :past_medical_history,
                :family_history, :social_history, :review_of_systems, :physical_examination,
                :assessment, :diagnosis, :treatment_plan, :procedures_done,
                :recommendations, :follow_up_date, :status, NOW(), :created_by
            )
        ");
        
        $result = $stmt->execute([
            ':record_number' => $recordNumber,
            ':patient_id' => $data['patient_id'],
            ':visit_id' => !empty($data['visit_id']) ? $data['visit_id'] : null,
            ':doctor_id' => $_SESSION['user_id'],
            ':record_type' => $data['record_type'] ?? 'INITIAL',
            ':chief_complaint' => $data['chief_complaint'] ?? null,
            ':history_of_present_illness' => $data['history_of_present_illness'] ?? null,
            ':past_medical_history' => $data['past_medical_history'] ?? null,
            ':family_history' => $data['family_history'] ?? null,
            ':social_history' => $data['social_history'] ?? null,
            ':review_of_systems' => $data['review_of_systems'] ?? null,
            ':physical_examination' => $data['physical_examination'] ?? null,
            ':assessment' => $data['assessment'] ?? null,
            ':diagnosis' => $data['diagnosis'] ?? null,
            ':treatment_plan' => $data['treatment_plan'] ?? null,
            ':procedures_done' => $data['procedures_done'] ?? null,
            ':recommendations' => $data['recommendations'] ?? null,
            ':follow_up_date' => !empty($data['follow_up_date']) ? $data['follow_up_date'] : null,
            ':status' => 'ACTIVE',
            ':created_by' => $_SESSION['user_id']
        ]);
        
        if ($result) {
            $newRecordId = $pdo->lastInsertId();
            
            if (!empty($data['vitals']) && is_array($data['vitals'])) {
                addMedicalRecordVitals($pdo, $newRecordId, $data['vitals'], $_SESSION['user_id']);
            }
            
            if (!empty($data['diagnosis_ids']) && is_array($data['diagnosis_ids'])) {
                $diagStmt = $pdo->prepare("
                    INSERT INTO medical_record_diagnoses (
                        medical_record_id, diagnosis_id, diagnosis_type, notes, is_confirmed, confirmed_by, confirmed_date
                    ) VALUES (
                        :medical_record_id, :diagnosis_id, :diagnosis_type, :notes, :is_confirmed, :confirmed_by, NOW()
                    )
                ");
                
                foreach ($data['diagnosis_ids'] as $diagnosisId) {
                    if (empty($diagnosisId)) continue;
                    
                    $isConfirmed = !empty($data['diagnosis_confirmed'][$diagnosisId]) ? 1 : 0;
                    
                    $diagStmt->execute([
                        ':medical_record_id' => $newRecordId,
                        ':diagnosis_id' => $diagnosisId,
                        ':diagnosis_type' => $data['diagnosis_types'][$diagnosisId] ?? 'SECONDARY',
                        ':notes' => $data['diagnosis_notes'][$diagnosisId] ?? null,
                        ':is_confirmed' => $isConfirmed,
                        ':confirmed_by' => $isConfirmed ? $_SESSION['user_id'] : null
                    ]);
                }
            }
            
            $pdo->commit();
            showMessage('success', 'تم إنشاء السجل الطبي بنجاح');
            echo "<script>window.location.href = 'medical_records.php?action=view&id=" . $newRecordId . "';</script>";
            exit;
        }
    } catch (PDOException $e) {
        $pdo->rollBack();
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        echo "<script>window.location.href = 'medical_records.php';</script>";
        exit;
    }
}

function handleEditMedicalRecord($pdo, $data, $recordId) {
    if (!canEditResource('medical_record', (int)$recordId)) {
        showMessage('error', 'لا تملك صلاحية تعديل هذا السجل الطبي');
        echo "<script>window.location.href = 'medical_records.php';</script>";
        exit;
    }

    try {
        $pdo->beginTransaction();
        
        $stmt = $pdo->prepare("
            UPDATE medical_records SET
                record_type = :record_type,
                chief_complaint = :chief_complaint,
                history_of_present_illness = :history_of_present_illness,
                past_medical_history = :past_medical_history,
                family_history = :family_history,
                social_history = :social_history,
                review_of_systems = :review_of_systems,
                physical_examination = :physical_examination,
                assessment = :assessment,
                diagnosis = :diagnosis,
                treatment_plan = :treatment_plan,
                procedures_done = :procedures_done,
                recommendations = :recommendations,
                follow_up_date = :follow_up_date,
                status = :status,
                updated_by = :updated_by,
                updated_at = NOW()
            WHERE id = :id
        ");
        
        $result = $stmt->execute([
            ':record_type' => $data['record_type'] ?? 'INITIAL',
            ':chief_complaint' => $data['chief_complaint'] ?? null,
            ':history_of_present_illness' => $data['history_of_present_illness'] ?? null,
            ':past_medical_history' => $data['past_medical_history'] ?? null,
            ':family_history' => $data['family_history'] ?? null,
            ':social_history' => $data['social_history'] ?? null,
            ':review_of_systems' => $data['review_of_systems'] ?? null,
            ':physical_examination' => $data['physical_examination'] ?? null,
            ':assessment' => $data['assessment'] ?? null,
            ':diagnosis' => $data['diagnosis'] ?? null,
            ':treatment_plan' => $data['treatment_plan'] ?? null,
            ':procedures_done' => $data['procedures_done'] ?? null,
            ':recommendations' => $data['recommendations'] ?? null,
            ':follow_up_date' => !empty($data['follow_up_date']) ? $data['follow_up_date'] : null,
            ':status' => $data['status'] ?? 'ACTIVE',
            ':updated_by' => $_SESSION['user_id'],
            ':id' => $recordId
        ]);
        
        if ($result) {
            if (!empty($data['vitals']) && is_array($data['vitals'])) {
                addMedicalRecordVitals($pdo, $recordId, $data['vitals'], $_SESSION['user_id']);
            }
            
            if (isset($data['update_diagnoses'])) {
                $deleteStmt = $pdo->prepare("DELETE FROM medical_record_diagnoses WHERE medical_record_id = ?");
                $deleteStmt->execute([$recordId]);
                
                if (!empty($data['diagnosis_ids']) && is_array($data['diagnosis_ids'])) {
                    $diagStmt = $pdo->prepare("
                        INSERT INTO medical_record_diagnoses (
                            medical_record_id, diagnosis_id, diagnosis_type, notes, is_confirmed, confirmed_by, confirmed_date
                        ) VALUES (
                            :medical_record_id, :diagnosis_id, :diagnosis_type, :notes, :is_confirmed, :confirmed_by, NOW()
                        )
                    ");
                    
                    foreach ($data['diagnosis_ids'] as $diagnosisId) {
                        if (empty($diagnosisId)) continue;
                        
                        $isConfirmed = !empty($data['diagnosis_confirmed'][$diagnosisId]) ? 1 : 0;
                        
                        $diagStmt->execute([
                            ':medical_record_id' => $recordId,
                            ':diagnosis_id' => $diagnosisId,
                            ':diagnosis_type' => $data['diagnosis_types'][$diagnosisId] ?? 'SECONDARY',
                            ':notes' => $data['diagnosis_notes'][$diagnosisId] ?? null,
                            ':is_confirmed' => $isConfirmed,
                            ':confirmed_by' => $isConfirmed ? $_SESSION['user_id'] : null
                        ]);
                    }
                }
            }
            
            $pdo->commit();
            showMessage('success', 'تم تحديث السجل الطبي بنجاح');
            echo "<script>window.location.href = 'medical_records.php?action=view&id=" . $recordId . "';</script>";
            exit;
        }
    } catch (PDOException $e) {
        $pdo->rollBack();
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        echo "<script>window.location.href = 'medical_records.php';</script>";
        exit;
    }
}

function handleAddMedicalRecordFromVisit($pdo, $data) {
    try {
        $pdo->beginTransaction();
        
        $visitId = $data['visit_id'] ?? 0;
        
        if (!$visitId) {
            showMessage('error', 'معرف الزيارة غير صالح');
            echo "<script>window.location.href = 'medical_records.php';</script>";
            exit;
        }
        
        $visitStmt = $pdo->prepare("
            SELECT pv.*, p.first_name, p.last_name, p.patient_number
            FROM patient_visits pv
            LEFT JOIN patients p ON pv.patient_id = p.id
            WHERE pv.id = ?
        ");
        $visitStmt->execute([$visitId]);
        $visit = $visitStmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$visit) {
            showMessage('error', 'الزيارة غير موجودة');
            echo "<script>window.location.href = 'medical_records.php';</script>";
            exit;
        }
        
        if (!canEditResource('visit', (int)$visitId)) {
            $pdo->rollBack();
            showMessage('error', 'لا تملك صلاحية إضافة سجل طبي لهذه الزيارة');
            echo "<script>window.location.href = 'medical_records.php';</script>";
            exit;
        }
        
        $recordNumber = generateMedicalRecordNumber($pdo);
        
        $stmt = $pdo->prepare("
            INSERT INTO medical_records (
                record_number, patient_id, visit_id, doctor_id, record_type,
                chief_complaint, assessment, diagnosis, treatment_plan, status, record_date, created_by
            ) VALUES (
                :record_number, :patient_id, :visit_id, :doctor_id, :record_type,
                :chief_complaint, :assessment, :diagnosis, :treatment_plan, :status, NOW(), :created_by
            )
        ");
        
        $result = $stmt->execute([
            ':record_number' => $recordNumber,
            ':patient_id' => $visit['patient_id'],
            ':visit_id' => $visitId,
            ':doctor_id' => $visit['doctor_id'],
            ':record_type' => 'INITIAL',
            ':chief_complaint' => $data['chief_complaint'] ?? $visit['chief_complaint'] ?? null,
            ':assessment' => $data['assessment'] ?? $visit['diagnosis'] ?? null,
            ':diagnosis' => $data['diagnosis'] ?? $visit['diagnosis'] ?? null,
            ':treatment_plan' => $data['treatment_plan'] ?? $visit['treatment_plan'] ?? null,
            ':status' => 'ACTIVE',
            ':created_by' => $_SESSION['user_id']
        ]);
        
        if ($result) {
            $newRecordId = $pdo->lastInsertId();
            $pdo->commit();
            showMessage('success', 'تم إنشاء السجل الطبي من الزيارة بنجاح');
            echo "<script>window.location.href = 'medical_records.php?action=edit&id=" . $newRecordId . "';</script>";
            exit;
        }
    } catch (PDOException $e) {
        $pdo->rollBack();
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        echo "<script>window.location.href = 'medical_records.php';</script>";
        exit;
    }
}

function handleAddPrescription($pdo, $data, $recordId) {
    try {
        $pdo->beginTransaction();
        
        $recordStmt = $pdo->prepare("SELECT patient_id, doctor_id FROM medical_records WHERE id = ?");
        $recordStmt->execute([$recordId]);
        $record = $recordStmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$record) {
            showMessage('error', 'السجل الطبي غير موجود');
            echo "<script>window.location.href = 'medical_records.php';</script>";
            exit;
        }

        if (!canEditResource('medical_record', (int)$recordId)) {
            $pdo->rollBack();
            showMessage('error', 'لا تملك صلاحية التعديل على هذا السجل الطبي');
            echo "<script>window.location.href = 'medical_records.php';</script>";
            exit;
        }
        
        $prescriptionNumber = generatePrescriptionNumber($pdo);
        
        $prescStmt = $pdo->prepare("
            INSERT INTO prescriptions (
                prescription_number, medical_record_id, patient_id, doctor_id,
                prescription_date, diagnosis, notes, status, expiry_date, created_by
            ) VALUES (
                :prescription_number, :medical_record_id, :patient_id, :doctor_id,
                :prescription_date, :diagnosis, :notes, :status, :expiry_date, :created_by
            )
        ");
        
        $result = $prescStmt->execute([
            ':prescription_number' => $prescriptionNumber,
            ':medical_record_id' => $recordId,
            ':patient_id' => $record['patient_id'],
            ':doctor_id' => $record['doctor_id'],
            ':prescription_date' => $data['prescription_date'] ?? date('Y-m-d'),
            ':diagnosis' => $data['diagnosis'] ?? null,
            ':notes' => $data['notes'] ?? null,
            ':status' => 'ACTIVE',
            ':expiry_date' => $data['expiry_date'] ?? date('Y-m-d', strtotime('+6 months')),
            ':created_by' => $_SESSION['user_id']
        ]);
        
        if ($result) {
            $prescriptionId = $pdo->lastInsertId();
            
            if (!empty($data['items']) && is_array($data['items'])) {
                $itemStmt = $pdo->prepare("
                    INSERT INTO prescription_items (
                        prescription_id, medication_id, medication_name, dosage,
                        frequency, duration, route, quantity, instructions, refills, substitution_allowed
                    ) VALUES (
                        :prescription_id, :medication_id, :medication_name, :dosage,
                        :frequency, :duration, :route, :quantity, :instructions, :refills, :substitution_allowed
                    )
                ");
                
                foreach ($data['items'] as $item) {
                    $medicationName = '';
                    $medicationId = null;
                    
                    if (!empty($item['medication_id']) && $item['medication_id'] != 'other') {
                        $medicationId = $item['medication_id'];
                        $medStmt = $pdo->prepare("SELECT medication_name_ar FROM medications WHERE id = ?");
                        $medStmt->execute([$medicationId]);
                        $med = $medStmt->fetch(PDO::FETCH_ASSOC);
                        $medicationName = $med['medication_name_ar'] ?? '';
                    } else if (!empty($item['medication_name'])) {
                        $medicationName = $item['medication_name'];
                    }
                    
                    if (empty($medicationName)) {
                        continue;
                    }
                    
                    $itemStmt->execute([
                        ':prescription_id' => $prescriptionId,
                        ':medication_id' => $medicationId,
                        ':medication_name' => $medicationName,
                        ':dosage' => $item['dosage'] ?? '',
                        ':frequency' => $item['frequency'] ?? '',
                        ':duration' => !empty($item['duration']) ? $item['duration'] : null,
                        ':route' => $item['route'] ?? 'PO',
                        ':quantity' => isset($item['quantity']) ? (int)$item['quantity'] : 1,
                        ':instructions' => !empty($item['instructions']) ? $item['instructions'] : null,
                        ':refills' => isset($item['refills']) ? (int)$item['refills'] : 0,
                        ':substitution_allowed' => isset($item['substitution_allowed']) ? (int)$item['substitution_allowed'] : 1
                    ]);
                }
            }
            
            $pdo->commit();
            showMessage('success', 'تم إضافة الوصفة الطبية بنجاح');
            echo "<script>window.location.href = 'medical_records.php?action=view&id=" . $recordId . "';</script>";
            exit;
        }
    } catch (PDOException $e) {
        $pdo->rollBack();
        error_log("Error in handleAddPrescription: " . $e->getMessage());
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        echo "<script>window.location.href = 'medical_records.php?action=add_prescription&id=" . $recordId . "';</script>";
        exit;
    }
}

function handleEditPrescription($pdo, $data, $prescriptionId) {
    if (!canEditResource('prescription', (int)$prescriptionId)) {
        showMessage('error', 'لا تملك صلاحية تعديل هذه الوصفة الطبية');
        echo "<script>window.location.href = 'medical_records.php';</script>";
        exit;
    }

    try {
        $pdo->beginTransaction();
        
        $prescStmt = $pdo->prepare("
            UPDATE prescriptions SET
                prescription_date = :prescription_date,
                expiry_date = :expiry_date,
                status = :status,
                diagnosis = :diagnosis,
                notes = :notes,
                refills_allowed = :refills_allowed,
                updated_by = :updated_by,
                updated_at = NOW()
            WHERE id = :id
        ");
        
        $result = $prescStmt->execute([
            ':prescription_date' => $data['prescription_date'] ?? date('Y-m-d'),
            ':expiry_date' => $data['expiry_date'] ?? null,
            ':status' => $data['status'] ?? 'ACTIVE',
            ':diagnosis' => $data['diagnosis'] ?? null,
            ':notes' => $data['notes'] ?? null,
            ':refills_allowed' => $data['refills_allowed'] ?? 0,
            ':updated_by' => $_SESSION['user_id'],
            ':id' => $prescriptionId
        ]);
        
        if ($result) {
            // حذف العناصر القديمة
            $deleteStmt = $pdo->prepare("DELETE FROM prescription_items WHERE prescription_id = ?");
            $deleteStmt->execute([$prescriptionId]);
            
            // إضافة العناصر الجديدة
            if (!empty($data['items']) && is_array($data['items'])) {
                $itemStmt = $pdo->prepare("
                    INSERT INTO prescription_items (
                        prescription_id, medication_id, medication_name, dosage,
                        frequency, duration, route, quantity, instructions, refills, substitution_allowed
                    ) VALUES (
                        :prescription_id, :medication_id, :medication_name, :dosage,
                        :frequency, :duration, :route, :quantity, :instructions, :refills, :substitution_allowed
                    )
                ");
                
                foreach ($data['items'] as $item) {
                    $medicationName = '';
                    $medicationId = null;
                    
                    if (!empty($item['medication_id']) && $item['medication_id'] != 'other') {
                        $medicationId = $item['medication_id'];
                        $medStmt = $pdo->prepare("SELECT medication_name_ar FROM medications WHERE id = ?");
                        $medStmt->execute([$medicationId]);
                        $med = $medStmt->fetch(PDO::FETCH_ASSOC);
                        $medicationName = $med['medication_name_ar'] ?? '';
                    } else if (!empty($item['medication_name'])) {
                        $medicationName = $item['medication_name'];
                    }
                    
                    if (empty($medicationName)) {
                        continue;
                    }
                    
                    $itemStmt->execute([
                        ':prescription_id' => $prescriptionId,
                        ':medication_id' => $medicationId,
                        ':medication_name' => $medicationName,
                        ':dosage' => $item['dosage'] ?? '',
                        ':frequency' => $item['frequency'] ?? '',
                        ':duration' => !empty($item['duration']) ? $item['duration'] : null,
                        ':route' => $item['route'] ?? 'PO',
                        ':quantity' => isset($item['quantity']) ? (int)$item['quantity'] : 1,
                        ':instructions' => !empty($item['instructions']) ? $item['instructions'] : null,
                        ':refills' => isset($item['refills']) ? (int)$item['refills'] : 0,
                        ':substitution_allowed' => isset($item['substitution_allowed']) ? (int)$item['substitution_allowed'] : 1
                    ]);
                }
            }
            
            // جلب record_id للتوجيه
            $recordStmt = $pdo->prepare("SELECT medical_record_id FROM prescriptions WHERE id = ?");
            $recordStmt->execute([$prescriptionId]);
            $record = $recordStmt->fetch(PDO::FETCH_ASSOC);
            $recordId = $record['medical_record_id'] ?? 0;
            
            $pdo->commit();
            showMessage('success', 'تم تحديث الوصفة الطبية بنجاح');
            echo "<script>window.location.href = 'medical_records.php?action=view&id=" . $recordId . "';</script>";
            exit;
        }
    } catch (PDOException $e) {
        $pdo->rollBack();
        error_log("Error in handleEditPrescription: " . $e->getMessage());
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        echo "<script>window.location.href = 'medical_records.php?action=edit_prescription&id=" . $prescriptionId . "';</script>";
        exit;
    }
}


// تضمين الهيدر
include '../../includes/header.php';

// عرض المحتوى
?>

<div class="container-fluid" dir="rtl">
    <div class="row">
        <div class="dashboard-content mt-4">
            <div class="container-fluid">
                <?php
                // عرض الرسائل
                if (isset($_SESSION['message'])) {
                    $message = $_SESSION['message'];
                    $alertClass = $message['type'] === 'success' ? 'alert-success' : 'alert-danger';
                    echo "<div class='alert {$alertClass} alert-dismissible fade show d-flex align-items-center' role='alert'>
                            <i class='bi bi-info-circle ms-2'></i>
                            <span>{$message['text']}</span>
                            <button type='button' class='btn-close me-auto' data-bs-dismiss='alert' aria-label='Close'></button>
                          </div>";
                    unset($_SESSION['message']);
                }
                
                // عرض المحتوى حسب الإجراء
                switch ($action) {
                    case 'add':
                        showAddMedicalRecordForm($pdo, $patientId, $visitId);
                        break;
                    case 'edit':
                        showEditMedicalRecordForm($pdo, $recordId);
                        break;
                    case 'view':
                        showMedicalRecordDetails($pdo, $recordId);
                        break;
                    case 'add_from_visit':
                        showAddMedicalRecordFromVisitForm($pdo, $visitId);
                        break;
                    case 'add_prescription':
                        showAddPrescriptionForm($pdo, $recordId);
                        break;
                    case 'edit_prescription':
                        showEditPrescriptionForm($pdo, $prescriptionId);
                        break;

                    case 'view_prescription':
                        showPrescriptionDetails($pdo, $prescriptionId);
                        break;

                    case 'prescriptions':
                        showPrescriptionsList($pdo);
                        break;
                    default:
                        showMedicalRecordsList($pdo);
                        break;
                }
                ?>
            </div>
        </div>
    </div>
</div>



<script>
function printMedicalRecord() {
    window.print();
}
function deleteEntity(type, id, name) {
    if (!confirm('هل أنت متأكد من حذف (' + name + ') ؟\nلا يمكن التراجع عن هذا الإجراء!')) return;
    var fd = new FormData();
    fd.append('csrf_token', '<?php echo generateCSRFToken(); ?>');
    fd.append('entity_type', type);
    fd.append('entity_id', id);
    var form = document.createElement('form');
    form.method = 'POST'; form.action = '../data_previous/delete_handler.php';
    var f = {csrf_token: fd.get('csrf_token'), entity_type: fd.get('entity_type'), entity_id: fd.get('entity_id')};
    for (var k in f) { var i = document.createElement('input'); i.type = 'hidden'; i.name = k; i.value = f[k]; form.appendChild(i); }
    document.body.appendChild(form); form.submit();
}

function calculateBMI() {
    const weight = document.querySelector('input[name="vitals[weight]"]');
    const height = document.querySelector('input[name="vitals[height]"]');
    const bmiInput = document.querySelector('input[name="vitals[bmi]"]');
    
    if (weight && height && bmiInput) {
        const w = parseFloat(weight.value);
        const h = parseFloat(height.value);
        
        if (w && h && h > 0) {
            const heightInMeters = h / 100;
            const bmi = w / (heightInMeters * heightInMeters);
            bmiInput.value = bmi.toFixed(2);
        }
    }
}
</script>

<?php
// =====================================================
// دوال العرض الرئيسية
// =====================================================

function showMedicalRecordsList($pdo) {
    $search = $_GET['search'] ?? '';
    $patient = isset($_GET['patient']) ? (int)$_GET['patient'] : 0;
    $doctor = isset($_GET['doctor']) ? (int)$_GET['doctor'] : 0;
    $status = $_GET['status'] ?? '';
    $dateFrom = $_GET['date_from'] ?? '';
    $dateTo = $_GET['date_to'] ?? '';
    
    $whereConditions = ["1=1"];
    $params = [];

    // تصفية حسب الملكية: غير المعفاين يرون سجلاتهم فقط (+ التراثية بلا مالك)
    $scope = resourcePermissions()->scopeWhereSql('medical_record', 'mr');
    if ($scope !== null && $scope['sql'] !== '1=1') {
        $whereConditions[] = $scope['sql'];
        $params = array_merge($params, $scope['params']);
    }

    if (!empty($search)) {
        $whereConditions[] = "(mr.record_number LIKE :search OR p.first_name LIKE :search OR p.last_name LIKE :search OR p.patient_number LIKE :search)";
        $params[':search'] = "%$search%";
    }
    
    if (!empty($patient)) {
        $whereConditions[] = "mr.patient_id = :patient";
        $params[':patient'] = $patient;
    }
    
    if (!empty($doctor)) {
        $whereConditions[] = "mr.doctor_id = :doctor";
        $params[':doctor'] = $doctor;
    }
    
    if (!empty($status)) {
        $whereConditions[] = "mr.status = :status";
        $params[':status'] = $status;
    }
    
    if (!empty($dateFrom)) {
        $whereConditions[] = "DATE(mr.record_date) >= :date_from";
        $params[':date_from'] = $dateFrom;
    }
    
    if (!empty($dateTo)) {
        $whereConditions[] = "DATE(mr.record_date) <= :date_to";
        $params[':date_to'] = $dateTo;
    }
    
    $whereClause = implode(' AND ', $whereConditions);
    
    $sql = "
        SELECT mr.*, 
               p.first_name, p.last_name, p.patient_number, p.phone,
               CONCAT(d.first_name, ' ', d.last_name) as doctor_name,
               (SELECT COUNT(*) FROM prescriptions WHERE medical_record_id = mr.id) as prescriptions_count
        FROM medical_records mr
        LEFT JOIN patients p ON mr.patient_id = p.id
        LEFT JOIN employees d ON mr.doctor_id = d.id
        WHERE $whereClause
        ORDER BY mr.record_date DESC, mr.id DESC
    ";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $records = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $patientsStmt = $pdo->query("SELECT id, first_name, last_name, patient_number FROM patients ORDER BY first_name, last_name");
    $patients = $patientsStmt->fetchAll(PDO::FETCH_ASSOC);
    
    $doctorsStmt = $pdo->query("SELECT id, first_name, last_name FROM employees WHERE employee_type = 'DOCTOR' AND employment_status = 'ACTIVE' ORDER BY first_name, last_name");
    $doctors = $doctorsStmt->fetchAll(PDO::FETCH_ASSOC);
    
    $stats = getMedicalRecordsStats($pdo);
    ?>
    
    <!-- الإحصائيات السريعة -->
    <div class="row mb-4">
        <div class="col-xl-3 col-md-6 mb-4">
            <div class="card stat-card border-start border-primary border-4">
                <div class="card-body">
                    <div class="row align-items-center">
                        <div class="col">
                            <div class="text-xs fw-bold text-primary text-uppercase mb-1">
                                إجمالي السجلات
                            </div>
                            <div class="h5 mb-0 fw-bold text-gray-800">
                                <?php echo $stats['general']['total_records']; ?>
                            </div>
                        </div>
                        <div class="col-auto">
                            <i class="bi bi-file-earmark-medical text-primary fs-1"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-xl-3 col-md-6 mb-4">
            <div class="card stat-card border-start border-success border-4">
                <div class="card-body">
                    <div class="row align-items-center">
                        <div class="col">
                            <div class="text-xs fw-bold text-success text-uppercase mb-1">
                                سجلات اليوم
                            </div>
                            <div class="h5 mb-0 fw-bold text-gray-800">
                                <?php echo $stats['general']['today_records']; ?>
                            </div>
                        </div>
                        <div class="col-auto">
                            <i class="bi bi-calendar-day text-success fs-1"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-xl-3 col-md-6 mb-4">
            <div class="card stat-card border-start border-warning border-4">
                <div class="card-body">
                    <div class="row align-items-center">
                        <div class="col">
                            <div class="text-xs fw-bold text-warning text-uppercase mb-1">
                                متابعات اليوم
                            </div>
                            <div class="h5 mb-0 fw-bold text-gray-800">
                                <?php echo $stats['general']['today_followups']; ?>
                            </div>
                        </div>
                        <div class="col-auto">
                            <i class="bi bi-clock text-warning fs-1"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-xl-3 col-md-6 mb-4">
            <div class="card stat-card border-start border-info border-4">
                <div class="card-body">
                    <div class="row align-items-center">
                        <div class="col">
                            <div class="text-xs fw-bold text-info text-uppercase mb-1">
                                نشطة حالياً
                            </div>
                            <div class="h5 mb-0 fw-bold text-gray-800">
                                <?php echo $stats['general']['active_records']; ?>
                            </div>
                        </div>
                        <div class="col-auto">
                            <i class="bi bi-arrow-repeat text-info fs-1"></i>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    

    <!-- البحث والتصفية -->
    <div class="form-card mb-4">
        <div class="card-item-body">
            <form method="GET" action="?" class="row g-3">
                <div class="col-md-3">
                    <div class="search-box">
                        <input type="text" class="form-control" name="search" placeholder="بحث برقم السجل أو اسم المريض..." value="<?php echo htmlspecialchars($search); ?>">
                        <i class="bi bi-search search-icon"></i>
                    </div>
                </div>
                <div class="col-md-2">
                    <select class="form-select" name="patient">
                        <option value="">جميع المرضى</option>
                        <?php foreach ($patients as $pat): ?>
                        <option value="<?php echo $pat['id']; ?>" <?php echo $patient == $pat['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($pat['first_name'] . ' ' . $pat['last_name']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <select class="form-select" name="doctor">
                        <option value="">جميع الأطباء</option>
                        <?php foreach ($doctors as $doc): ?>
                        <option value="<?php echo $doc['id']; ?>" <?php echo $doctor == $doc['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($doc['first_name'] . ' ' . $doc['last_name']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <select class="form-select" name="status">
                        <option value="">جميع الحالات</option>
                        <option value="ACTIVE" <?php echo $status === 'ACTIVE' ? 'selected' : ''; ?>>نشط</option>
                        <option value="COMPLETED" <?php echo $status === 'COMPLETED' ? 'selected' : ''; ?>>مكتمل</option>
                        <option value="FOLLOW_UP" <?php echo $status === 'FOLLOW_UP' ? 'selected' : ''; ?>>متابعة</option>
                        <option value="CANCELLED" <?php echo $status === 'CANCELLED' ? 'selected' : ''; ?>>ملغي</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <button type="submit" class="btn btn-outline-primary w-100">
                        <i class="bi bi-funnel ms-2"></i>تصفية
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- جدول السجلات الطبية -->
    <div class="card">
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-hover">
                    <thead class="table-light">
                        <tr>
                            <th>رقم السجل</th>
                            <th>المريض</th>
                            <th>الطبيب</th>
                            <th>التاريخ</th>
                            <th>نوع السجل</th>
                            <th>الحالة</th>
                            <th>متابعة</th>
                            <th>الإجراءات</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($records)): ?>
                        <tr>
                            <td colspan="8" class="text-center text-muted py-4">
                                <i class="bi bi-file-earmark-medical fa-3x mb-3"></i><br>
                                لا توجد سجلات طبية
                            </td>
                        </tr>
                        <?php else: ?>
                            <?php foreach ($records as $record): ?>
                            <tr>
                                <td>
                                    <strong><?php echo htmlspecialchars($record['record_number']); ?></strong>
                                </td>
                                <td>
                                    <?php echo htmlspecialchars($record['first_name'] . ' ' . $record['last_name']); ?>
                                    <br><small class="text-muted"><?php echo htmlspecialchars($record['patient_number']); ?></small>
                                </td>
                                <td><?php echo htmlspecialchars($record['doctor_name']); ?></td>
                                <td>
                                    <?php echo formatDateTime($record['record_date']); ?>
                                </td>
                                <td>
                                    <?php
                                    $types = [
                                        'INITIAL' => 'أولي',
                                        'FOLLOW_UP' => 'متابعة',
                                        'EMERGENCY' => 'طارئ',
                                        'CONSULTATION' => 'استشارة',
                                        'PROCEDURE' => 'إجراء'
                                    ];
                                    ?>
                                    <span class="system-badge info"><?php echo $types[$record['record_type']] ?? $record['record_type']; ?></span>
                                </td>
                                <td>
                                    <?php
                                    $statusBadges = [
                                        'ACTIVE' => 'active',
                                        'COMPLETED' => 'disabled',
                                        'FOLLOW_UP' => 'pending',
                                        'CANCELLED' => 'inactive'
                                    ];
                                    $statusTexts = [
                                        'ACTIVE' => 'نشط',
                                        'COMPLETED' => 'مكتمل',
                                        'FOLLOW_UP' => 'متابعة',
                                        'CANCELLED' => 'ملغي'
                                    ];
                                    ?>
                                    <span class="system-badge <?php echo $statusBadges[$record['status']] ?? 'disabled'; ?>">
                                        <?php echo $statusTexts[$record['status']] ?? $record['status']; ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if (!empty($record['follow_up_date'])): ?>
                                        <?php echo formatDate($record['follow_up_date']); ?>
                                    <?php else: ?>
                                        ---
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="role-actions card-item-footer">
                                        <a href="medical_records.php?action=view&id=<?php echo $record['id']; ?>" 
                                           class="action-btn card-action btn-view" title="عرض">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                        <?php if (hasPermission('medical_records', 'allow_edit') && (resourceBypassesAll('medical_record') || canEditResource('medical_record', (int)$record['id']))): ?>
                                        <a href="medical_records.php?action=edit&id=<?php echo $record['id']; ?>" 
                                           class="action-btn card-action btn-edit" title="تعديل">
                                            <i class="bi bi-pencil"></i>
                                        </a>
                                        <?php endif; ?>
                                        <?php if ($record['prescriptions_count'] > 0 && hasPermission('prescriptions', 'allow_view')): ?>
                                        <a href="medical_records.php?action=view&id=<?php echo $record['id']; ?>#prescriptions" 
                                           class="action-btn card-action btn-prescription" title="الوصفات">
                                            <i class="bi bi-capsule-pill"></i>
                                            <span class="badge bg-white text-dark"><?php echo $record['prescriptions_count']; ?></span>
                                        </a>
                                        <?php endif; ?>
                                        <?php if (hasPermission('prescriptions', 'allow_add') && (resourceBypassesAll('medical_record') || canEditResource('medical_record', (int)$record['id']))): ?>
                                        <a href="medical_records.php?action=add_prescription&id=<?php echo $record['id']; ?>" 
                                           class="action-btn card-action btn-success" title="إضافة وصفة">
                                            <i class="bi bi-plus-circle"></i>
                                        </a>
                                        <?php endif; ?>
                                        <button onclick="printMedicalRecord()" class="action-btn card-action btn-print" title="طباعة">
                                            <i class="bi bi-printer"></i>
                                        </button>
                                        <?php if ($is_super_admin || hasPermission('medical_records', 'allow_delete')): ?>
                                        <button onclick="deleteEntity('medical_record', <?php echo $record['id']; ?>, 'سجل #<?php echo $record['id']; ?>')" class="action-btn card-action danger" title="حذف">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php
}

function showAddMedicalRecordForm($pdo, $patientId = 0, $visitId = 0) {
    $diagnoses = getDiagnosesList($pdo);
    $patient = null;
    $visit = null;
    
    if ($patientId > 0) {
        $stmt = $pdo->prepare("SELECT * FROM patients WHERE id = ?");
        $stmt->execute([$patientId]);
        $patient = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    
    if ($visitId > 0) {
        $stmt = $pdo->prepare("
            SELECT pv.*, p.first_name, p.last_name, p.patient_number
            FROM patient_visits pv
            LEFT JOIN patients p ON pv.patient_id = p.id
            WHERE pv.id = ?
        ");
        $stmt->execute([$visitId]);
        $visit = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($visit) {
            $patient = $visit;
        }
    }
    ?>
    

    <div class="role-card card-item">
        <div class="card-body">
            <form method="POST" id="medicalRecordForm">
                <input type="hidden" name="action" value="add">
                
                <?php if ($patient && isset($patient['id'])): ?>
                <input type="hidden" name="patient_id" value="<?php echo $patient['id']; ?>">
                <?php endif; ?>
                
                <?php if ($visit && isset($visit['id'])): ?>
                <input type="hidden" name="visit_id" value="<?php echo $visit['id']; ?>">
                <?php endif; ?>

                <!-- معلومات المريض والزيارة -->
                <?php if ($patient): ?>
                <div class="alert alert-info mb-4">
                    <div class="d-flex align-items-center">
                        <i class="bi bi-person-circle fa-3x ms-3"></i>
                        <div>
                            <h6 class="mb-1">معلومات المريض</h6>
                            <div class="row">
                                <div class="col-md-4">
                                    <strong>الاسم:</strong> <?php echo htmlspecialchars(($patient['first_name'] ?? '') . ' ' . ($patient['last_name'] ?? '')); ?>
                                </div>
                                <div class="col-md-4">
                                    <strong>رقم المريض:</strong> <?php echo htmlspecialchars($patient['patient_number'] ?? ''); ?>
                                </div>
                                <?php if ($visit): ?>
                                <div class="col-md-4">
                                    <strong>رقم الزيارة:</strong> <?php echo htmlspecialchars($visit['visit_number'] ?? ''); ?>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
                <?php else: ?>
                <div class="mb-3">
                    <label class="form-label">المريض <span class="text-danger">*</span></label>
                    <select class="form-select" name="patient_id" required>
                        <option value="">اختر المريض</option>
                        <?php
                        $patientsStmt = $pdo->query("SELECT id, first_name, last_name, patient_number FROM patients ORDER BY first_name, last_name");
                        while ($pat = $patientsStmt->fetch(PDO::FETCH_ASSOC)) {
                            echo "<option value='{$pat['id']}'>{$pat['first_name']} {$pat['last_name']} - {$pat['patient_number']}</option>";
                        }
                        ?>
                    </select>
                </div>
                <?php endif; ?>

                <!-- نوع السجل -->
                <div class="row mb-3">
                    <div class="col-md-4">
                        <label class="form-label">نوع السجل <span class="text-danger">*</span></label>
                        <select class="form-select" name="record_type" required>
                            <option value="INITIAL">أولي</option>
                            <option value="FOLLOW_UP">متابعة</option>
                            <option value="EMERGENCY">طارئ</option>
                            <option value="CONSULTATION">استشارة</option>
                            <option value="PROCEDURE">إجراء</option>
                        </select>
                    </div>
                </div>

                <!-- الأقسام الرئيسية -->
                <div class="row">
                    <div class="col-md-12">
                        <ul class="nav nav-tabs mb-3" id="recordTabs" role="tablist">
                            <li class="nav-item" role="presentation">
                                <button class="nav-link active" id="complaint-tab" data-bs-toggle="tab" data-bs-target="#complaint" type="button" role="tab">
                                    <i class="bi bi-file-earmark-medical ms-2"></i>الشكوى والتاريخ
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" id="examination-tab" data-bs-toggle="tab" data-bs-target="#examination" type="button" role="tab">
                                    <i class="bi bi-activity ms-2"></i>الفحص والتقييم
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" id="diagnosis-tab" data-bs-toggle="tab" data-bs-target="#diagnosis" type="button" role="tab">
                                    <i class="bi bi-clipboard2-pulse ms-2"></i>التشخيص والعلاج
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" id="vitals-tab" data-bs-toggle="tab" data-bs-target="#vitals" type="button" role="tab">
                                    <i class="bi bi-heart-pulse ms-2"></i>العلامات الحيوية
                                </button>
                            </li>
                        </ul>

                        <div class="tab-content" id="recordTabsContent">
                            <!-- الشكوى والتاريخ -->
                            <div class="tab-pane fade show active" id="complaint" role="tabpanel">
                                <div class="mb-3">
                                    <label class="form-label">الشكوى الرئيسية</label>
                                    <textarea class="form-control" name="chief_complaint" rows="3" placeholder="الشكوى الرئيسية للمريض..."></textarea>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">تاريخ المرض الحالي</label>
                                    <textarea class="form-control" name="history_of_present_illness" rows="4" placeholder="تفاصيل تطور المرض..."></textarea>
                                </div>
                                <div class="row">
                                    <div class="col-md-6 mb-3">
                                        <label class="form-label">التاريخ الطبي السابق</label>
                                        <textarea class="form-control" name="past_medical_history" rows="3" placeholder="أمراض مزمنة - عمليات سابقة..."></textarea>
                                    </div>
                                    <div class="col-md-6 mb-3">
                                        <label class="form-label">التاريخ العائلي</label>
                                        <textarea class="form-control" name="family_history" rows="3" placeholder="أمراض وراثية في العائلة..."></textarea>
                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-md-6 mb-3">
                                        <label class="form-label">التاريخ الاجتماعي</label>
                                        <textarea class="form-control" name="social_history" rows="3" placeholder="تدخين - كحول - مهنة..."></textarea>
                                    </div>
                                    <div class="col-md-6 mb-3">
                                        <label class="form-label">مراجعة الأجهزة</label>
                                        <textarea class="form-control" name="review_of_systems" rows="3" placeholder="أعراض في أجهزة الجسم المختلفة..."></textarea>
                                    </div>
                                </div>
                            </div>

                            <!-- الفحص والتقييم -->
                            <div class="tab-pane fade" id="examination" role="tabpanel">
                                <div class="mb-3">
                                    <label class="form-label">الفحص السريري</label>
                                    <textarea class="form-control" name="physical_examination" rows="5" placeholder="نتائج الفحص السريري..."></textarea>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">التقييم</label>
                                    <textarea class="form-control" name="assessment" rows="4" placeholder="تقييم الحالة..."></textarea>
                                </div>
                            </div>

                            <!-- التشخيص والعلاج -->
                            <div class="tab-pane fade" id="diagnosis" role="tabpanel">
                                <div class="mb-3">
                                    <label class="form-label">التشخيص (نص حر)</label>
                                    <textarea class="form-control" name="diagnosis" rows="3" placeholder="التشخيص النهائي..."></textarea>
                                </div>
                                
                                <div class="mb-3">
                                    <label class="form-label">التشخيصات المبرمجة</label>
                                    <div class="border rounded p-3 bg-light">
                                        <div class="row">
                                            <?php if (!empty($diagnoses)): ?>
                                                <?php foreach ($diagnoses as $diag): ?>
                                                <div class="col-md-4 mb-2">
                                                    <div class="form-check">
                                                        <input class="form-check-input diagnosis-checkbox" type="checkbox" 
                                                               name="diagnosis_ids[]" value="<?php echo $diag['id']; ?>" 
                                                               id="diag_<?php echo $diag['id']; ?>">
                                                        <label class="form-check-label" for="diag_<?php echo $diag['id']; ?>">
                                                            <?php echo htmlspecialchars($diag['diagnosis_name_ar'] ?? $diag['diagnosis_name']); ?>
                                                        </label>
                                                    </div>
                                                    <div class="mt-1 me-4">
                                                        <select class="form-select form-select-sm" name="diagnosis_types[<?php echo $diag['id']; ?>]">
                                                            <option value="PRIMARY">رئيسي</option>
                                                            <option value="SECONDARY" selected>ثانوي</option>
                                                            <option value="DIFFERENTIAL">تفريقي</option>
                                                            <option value="RULE_OUT">قيد الاستبعاد</option>
                                                        </select>
                                                    </div>
                                                    <div class="mt-1 me-4">
                                                        <input type="text" class="form-control form-control-sm" 
                                                               name="diagnosis_notes[<?php echo $diag['id']; ?>]" 
                                                               placeholder="ملاحظات">
                                                    </div>
                                                    <div class="mt-1 me-4 form-check">
                                                        <input class="form-check-input" type="checkbox" 
                                                               name="diagnosis_confirmed[<?php echo $diag['id']; ?>]" 
                                                               id="confirm_<?php echo $diag['id']; ?>" value="1">
                                                        <label class="form-check-label" for="confirm_<?php echo $diag['id']; ?>">
                                                            تأكيد التشخيص
                                                        </label>
                                                    </div>
                                                </div>
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <div class="col-12 text-muted">لا توجد تشخيصات متاحة</div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label">خطة العلاج</label>
                                    <textarea class="form-control" name="treatment_plan" rows="4" placeholder="خطة العلاج المقترحة..."></textarea>
                                </div>
                                
                                <div class="mb-3">
                                    <label class="form-label">الإجراءات المنفذة</label>
                                    <textarea class="form-control" name="procedures_done" rows="3" placeholder="الإجراءات التي تم تنفيذها..."></textarea>
                                </div>
                                
                                <div class="mb-3">
                                    <label class="form-label">التوصيات</label>
                                    <textarea class="form-control" name="recommendations" rows="3" placeholder="توصيات للمريض..."></textarea>
                                </div>
                                
                                <div class="row">
                                    <div class="col-md-6 mb-3">
                                        <label class="form-label">موعد المتابعة</label>
                                        <input type="date" class="form-control" name="follow_up_date">
                                    </div>
                                </div>
                            </div>

                            <!-- العلامات الحيوية -->
                            <div class="tab-pane fade" id="vitals" role="tabpanel">
                                <div class="vitals-grid">
                                    <div class="vital-item">
                                        <div class="label">الضغط الانقباضي</div>
                                        <input type="number" class="form-control" name="vitals[blood_pressure_systolic]" placeholder="مثال: 120">
                                        <small class="unit">ملم زئبقي</small>
                                    </div>
                                    <div class="vital-item">
                                        <div class="label">الضغط الانبساطي</div>
                                        <input type="number" class="form-control" name="vitals[blood_pressure_diastolic]" placeholder="مثال: 80">
                                        <small class="unit">ملم زئبقي</small>
                                    </div>
                                    <div class="vital-item">
                                        <div class="label">معدل ضربات القلب</div>
                                        <input type="number" class="form-control" name="vitals[heart_rate]" placeholder="مثال: 72">
                                        <small class="unit">نبضة/دقيقة</small>
                                    </div>
                                    <div class="vital-item">
                                        <div class="label">معدل التنفس</div>
                                        <input type="number" class="form-control" name="vitals[respiratory_rate]" placeholder="مثال: 16">
                                        <small class="unit">نفس/دقيقة</small>
                                    </div>
                                    <div class="vital-item">
                                        <div class="label">درجة الحرارة</div>
                                        <input type="number" step="0.1" class="form-control" name="vitals[temperature]" placeholder="مثال: 36.6">
                                        <small class="unit">°م</small>
                                    </div>
                                    <div class="vital-item">
                                        <div class="label">تشبع الأكسجين</div>
                                        <input type="number" class="form-control" name="vitals[oxygen_saturation]" placeholder="مثال: 98">
                                        <small class="unit">%</small>
                                    </div>
                                    <div class="vital-item">
                                        <div class="label">نسبة السكر</div>
                                        <input type="number" class="form-control" name="vitals[blood_glucose]" placeholder="مثال: 100">
                                        <small class="unit">مغ/دل</small>
                                    </div>
                                    <div class="vital-item">
                                        <div class="label">الوزن</div>
                                        <input type="number" step="0.1" class="form-control" name="vitals[weight]" placeholder="مثال: 70" onchange="calculateBMI()">
                                        <small class="unit">كغم</small>
                                    </div>
                                    <div class="vital-item">
                                        <div class="label">الطول</div>
                                        <input type="number" step="0.1" class="form-control" name="vitals[height]" placeholder="مثال: 170" onchange="calculateBMI()">
                                        <small class="unit">سم</small>
                                    </div>
                                    <div class="vital-item">
                                        <div class="label">مؤشر كتلة الجسم</div>
                                        <input type="number" step="0.01" class="form-control" name="vitals[bmi]" readonly>
                                        <small class="unit">كغم/م²</small>
                                    </div>
                                    <div class="vital-item">
                                        <div class="label">مستوى الألم</div>
                                        <input type="number" min="0" max="10" class="form-control" name="vitals[pain_level]" placeholder="0-10">
                                    </div>
                                </div>
                                <div class="mt-3">
                                    <label class="form-label">ملاحظات العلامات الحيوية</label>
                                    <textarea class="form-control" name="vitals[notes]" rows="2"></textarea>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <hr class="my-4">

                <div class="d-flex justify-content-end gap-2">
                    <a href="medical_records.php" class="btn btn-secondary">إلغاء</a>
                    <button type="submit" name="submit" class="btn btn-primary">
                        <i class="bi bi-floppy ms-2"></i>حفظ السجل الطبي
                    </button>
                </div>
            </form>
        </div>
    </div>
    <?php
}

function showEditMedicalRecordForm($pdo, $recordId) {
    if (!$recordId) {
        ?>
        <div class="container mt-4">
            <div class="alert alert-danger text-center">
                <i class="bi bi-exclamation-triangle fa-3x mb-3"></i>
                <h4>خطأ</h4>
                <p>معرف السجل غير صالح</p>
                <a href="medical_records.php" class="btn btn-primary mt-3">
                    <i class="bi bi-arrow-right me-2"></i>العودة إلى القائمة
                </a>
            </div>
        </div>
        <?php
        return;
    }
    
    $stmt = $pdo->prepare("
        SELECT mr.*, 
               p.first_name, p.last_name, p.patient_number,
               CONCAT(d.first_name, ' ', d.last_name) as doctor_name
        FROM medical_records mr
        LEFT JOIN patients p ON mr.patient_id = p.id
        LEFT JOIN employees d ON mr.doctor_id = d.id
        WHERE mr.id = ?
    ");
    $stmt->execute([$recordId]);
    $record = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$record) {
        ?>
        <div class="container mt-4">
            <div class="alert alert-danger text-center">
                <i class="bi bi-exclamation-triangle fa-3x mb-3"></i>
                <h4>خطأ</h4>
                <p>السجل الطبي غير موجود</p>
                <a href="medical_records.php" class="btn btn-primary mt-3">
                    <i class="bi bi-arrow-right me-2"></i>العودة إلى القائمة
                </a>
            </div>
        </div>
        <?php
        return;
    }
    
    $vitals = getMedicalRecordVitals($pdo, $recordId);
    $diagnoses = getDiagnosesList($pdo);
    
    $diagStmt = $pdo->prepare("
        SELECT mrd.*, d.diagnosis_name_ar
        FROM medical_record_diagnoses mrd
        JOIN diagnoses d ON mrd.diagnosis_id = d.id
        WHERE mrd.medical_record_id = ?
    ");
    $diagStmt->execute([$recordId]);
    $recordDiagnoses = $diagStmt->fetchAll(PDO::FETCH_ASSOC);
    $selectedDiagnoses = [];
    foreach ($recordDiagnoses as $rd) {
        $selectedDiagnoses[$rd['diagnosis_id']] = $rd;
    }
    ?>
    

    <div class="role-card card-item">
        <div class="card-body">
            <form method="POST">
                <input type="hidden" name="action" value="edit">
                <input type="hidden" name="update_diagnoses" value="1">

                <div class="alert alert-info mb-4">
                    <div class="d-flex align-items-center">
                        <i class="bi bi-person-circle fa-3x ms-3"></i>
                        <div>
                            <h6 class="mb-1">معلومات المريض</h6>
                            <div class="row">
                                <div class="col-md-4">
                                    <strong>الاسم:</strong> <?php echo htmlspecialchars($record['first_name'] . ' ' . $record['last_name']); ?>
                                </div>
                                <div class="col-md-4">
                                    <strong>رقم المريض:</strong> <?php echo htmlspecialchars($record['patient_number']); ?>
                                </div>
                                <div class="col-md-4">
                                    <strong>الطبيب:</strong> <?php echo htmlspecialchars($record['doctor_name']); ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="row mb-3">
                    <div class="col-md-4">
                        <label class="form-label">نوع السجل</label>
                        <select class="form-select" name="record_type">
                            <option value="INITIAL" <?php echo $record['record_type'] == 'INITIAL' ? 'selected' : ''; ?>>أولي</option>
                            <option value="FOLLOW_UP" <?php echo $record['record_type'] == 'FOLLOW_UP' ? 'selected' : ''; ?>>متابعة</option>
                            <option value="EMERGENCY" <?php echo $record['record_type'] == 'EMERGENCY' ? 'selected' : ''; ?>>طارئ</option>
                            <option value="CONSULTATION" <?php echo $record['record_type'] == 'CONSULTATION' ? 'selected' : ''; ?>>استشارة</option>
                            <option value="PROCEDURE" <?php echo $record['record_type'] == 'PROCEDURE' ? 'selected' : ''; ?>>إجراء</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label">الحالة</label>
                        <select class="form-select" name="status">
                            <option value="ACTIVE" <?php echo $record['status'] == 'ACTIVE' ? 'selected' : ''; ?>>نشط</option>
                            <option value="COMPLETED" <?php echo $record['status'] == 'COMPLETED' ? 'selected' : ''; ?>>مكتمل</option>
                            <option value="FOLLOW_UP" <?php echo $record['status'] == 'FOLLOW_UP' ? 'selected' : ''; ?>>متابعة</option>
                            <option value="CANCELLED" <?php echo $record['status'] == 'CANCELLED' ? 'selected' : ''; ?>>ملغي</option>
                        </select>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-12">
                        <ul class="nav nav-tabs mb-3" id="recordTabs" role="tablist">
                            <li class="nav-item" role="presentation">
                                <button class="nav-link active" id="complaint-tab" data-bs-toggle="tab" data-bs-target="#complaint" type="button" role="tab">
                                    <i class="bi bi-file-earmark-medical ms-2"></i>الشكوى والتاريخ
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" id="examination-tab" data-bs-toggle="tab" data-bs-target="#examination" type="button" role="tab">
                                    <i class="bi bi-activity ms-2"></i>الفحص والتقييم
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" id="diagnosis-tab" data-bs-toggle="tab" data-bs-target="#diagnosis" type="button" role="tab">
                                    <i class="bi bi-clipboard2-pulse ms-2"></i>التشخيص والعلاج
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" id="vitals-tab" data-bs-toggle="tab" data-bs-target="#vitals" type="button" role="tab">
                                    <i class="bi bi-heart-pulse ms-2"></i>العلامات الحيوية
                                </button>
                            </li>
                        </ul>

                        <div class="tab-content" id="recordTabsContent">
                            <div class="tab-pane fade show active" id="complaint" role="tabpanel">
                                <div class="mb-3">
                                    <label class="form-label">الشكوى الرئيسية</label>
                                    <textarea class="form-control" name="chief_complaint" rows="3"><?php echo htmlspecialchars($record['chief_complaint'] ?? ''); ?></textarea>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">تاريخ المرض الحالي</label>
                                    <textarea class="form-control" name="history_of_present_illness" rows="4"><?php echo htmlspecialchars($record['history_of_present_illness'] ?? ''); ?></textarea>
                                </div>
                                <div class="row">
                                    <div class="col-md-6 mb-3">
                                        <label class="form-label">التاريخ الطبي السابق</label>
                                        <textarea class="form-control" name="past_medical_history" rows="3"><?php echo htmlspecialchars($record['past_medical_history'] ?? ''); ?></textarea>
                                    </div>
                                    <div class="col-md-6 mb-3">
                                        <label class="form-label">التاريخ العائلي</label>
                                        <textarea class="form-control" name="family_history" rows="3"><?php echo htmlspecialchars($record['family_history'] ?? ''); ?></textarea>
                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-md-6 mb-3">
                                        <label class="form-label">التاريخ الاجتماعي</label>
                                        <textarea class="form-control" name="social_history" rows="3"><?php echo htmlspecialchars($record['social_history'] ?? ''); ?></textarea>
                                    </div>
                                    <div class="col-md-6 mb-3">
                                        <label class="form-label">مراجعة الأجهزة</label>
                                        <textarea class="form-control" name="review_of_systems" rows="3"><?php echo htmlspecialchars($record['review_of_systems'] ?? ''); ?></textarea>
                                    </div>
                                </div>
                            </div>

                            <div class="tab-pane fade" id="examination" role="tabpanel">
                                <div class="mb-3">
                                    <label class="form-label">الفحص السريري</label>
                                    <textarea class="form-control" name="physical_examination" rows="5"><?php echo htmlspecialchars($record['physical_examination'] ?? ''); ?></textarea>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label">التقييم</label>
                                    <textarea class="form-control" name="assessment" rows="4"><?php echo htmlspecialchars($record['assessment'] ?? ''); ?></textarea>
                                </div>
                            </div>

                            <div class="tab-pane fade" id="diagnosis" role="tabpanel">
                                <div class="mb-3">
                                    <label class="form-label">التشخيص (نص حر)</label>
                                    <textarea class="form-control" name="diagnosis" rows="3"><?php echo htmlspecialchars($record['diagnosis'] ?? ''); ?></textarea>
                                </div>
                                
                                <div class="mb-3">
                                    <label class="form-label">التشخيصات المبرمجة</label>
                                    <div class="border rounded p-3 bg-light">
                                        <div class="row">
                                            <?php if (!empty($diagnoses)): ?>
                                                <?php foreach ($diagnoses as $diag): ?>
                                                <?php $checked = isset($selectedDiagnoses[$diag['id']]); ?>
                                                <div class="col-md-4 mb-2">
                                                    <div class="form-check">
                                                        <input class="form-check-input diagnosis-checkbox" type="checkbox" 
                                                               name="diagnosis_ids[]" value="<?php echo $diag['id']; ?>" 
                                                               id="diag_<?php echo $diag['id']; ?>"
                                                               <?php echo $checked ? 'checked' : ''; ?>>
                                                        <label class="form-check-label" for="diag_<?php echo $diag['id']; ?>">
                                                            <?php echo htmlspecialchars($diag['diagnosis_name_ar'] ?? $diag['diagnosis_name']); ?>
                                                        </label>
                                                    </div>
                                                    <div class="mt-1 me-4">
                                                        <select class="form-select form-select-sm" name="diagnosis_types[<?php echo $diag['id']; ?>]">
                                                            <option value="PRIMARY" <?php echo ($checked && $selectedDiagnoses[$diag['id']]['diagnosis_type'] == 'PRIMARY') ? 'selected' : ''; ?>>رئيسي</option>
                                                            <option value="SECONDARY" <?php echo ($checked && $selectedDiagnoses[$diag['id']]['diagnosis_type'] == 'SECONDARY') ? 'selected' : ''; ?>>ثانوي</option>
                                                            <option value="DIFFERENTIAL" <?php echo ($checked && $selectedDiagnoses[$diag['id']]['diagnosis_type'] == 'DIFFERENTIAL') ? 'selected' : ''; ?>>تفريقي</option>
                                                            <option value="RULE_OUT" <?php echo ($checked && $selectedDiagnoses[$diag['id']]['diagnosis_type'] == 'RULE_OUT') ? 'selected' : ''; ?>>قيد الاستبعاد</option>
                                                        </select>
                                                    </div>
                                                    <div class="mt-1 me-4">
                                                        <input type="text" class="form-control form-control-sm" 
                                                               name="diagnosis_notes[<?php echo $diag['id']; ?>]" 
                                                               placeholder="ملاحظات"
                                                               value="<?php echo $checked ? htmlspecialchars($selectedDiagnoses[$diag['id']]['notes'] ?? '') : ''; ?>">
                                                    </div>
                                                    <div class="mt-1 me-4 form-check">
                                                        <input class="form-check-input" type="checkbox" 
                                                               name="diagnosis_confirmed[<?php echo $diag['id']; ?>]" 
                                                               id="confirm_<?php echo $diag['id']; ?>" value="1"
                                                               <?php echo ($checked && !empty($selectedDiagnoses[$diag['id']]['is_confirmed'])) ? 'checked' : ''; ?>>
                                                        <label class="form-check-label" for="confirm_<?php echo $diag['id']; ?>">
                                                            تأكيد التشخيص
                                                        </label>
                                                    </div>
                                                </div>
                                                <?php endforeach; ?>
                                            <?php else: ?>
                                                <div class="col-12 text-muted">لا توجد تشخيصات متاحة</div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label">خطة العلاج</label>
                                    <textarea class="form-control" name="treatment_plan" rows="4"><?php echo htmlspecialchars($record['treatment_plan'] ?? ''); ?></textarea>
                                </div>
                                
                                <div class="mb-3">
                                    <label class="form-label">الإجراءات المنفذة</label>
                                    <textarea class="form-control" name="procedures_done" rows="3"><?php echo htmlspecialchars($record['procedures_done'] ?? ''); ?></textarea>
                                </div>
                                
                                <div class="mb-3">
                                    <label class="form-label">التوصيات</label>
                                    <textarea class="form-control" name="recommendations" rows="3"><?php echo htmlspecialchars($record['recommendations'] ?? ''); ?></textarea>
                                </div>
                                
                                <div class="row">
                                    <div class="col-md-6 mb-3">
                                        <label class="form-label">موعد المتابعة</label>
                                        <input type="date" class="form-control" name="follow_up_date" 
                                               value="<?php echo !empty($record['follow_up_date']) ? date('Y-m-d', strtotime($record['follow_up_date'])) : ''; ?>">
                                    </div>
                                </div>
                            </div>

                            <div class="tab-pane fade" id="vitals" role="tabpanel">
                                <div class="vitals-grid">
                                    <?php $latestVitals = !empty($vitals) ? $vitals[0] : []; ?>
                                    <div class="vital-item">
                                        <div class="label">الضغط الانقباضي</div>
                                        <input type="number" class="form-control" name="vitals[blood_pressure_systolic]" 
                                               value="<?php echo $latestVitals['blood_pressure_systolic'] ?? ''; ?>" placeholder="مثال: 120">
                                    </div>
                                    <div class="vital-item">
                                        <div class="label">الضغط الانبساطي</div>
                                        <input type="number" class="form-control" name="vitals[blood_pressure_diastolic]" 
                                               value="<?php echo $latestVitals['blood_pressure_diastolic'] ?? ''; ?>" placeholder="مثال: 80">
                                    </div>
                                    <div class="vital-item">
                                        <div class="label">معدل ضربات القلب</div>
                                        <input type="number" class="form-control" name="vitals[heart_rate]" 
                                               value="<?php echo $latestVitals['heart_rate'] ?? ''; ?>" placeholder="مثال: 72">
                                    </div>
                                    <div class="vital-item">
                                        <div class="label">معدل التنفس</div>
                                        <input type="number" class="form-control" name="vitals[respiratory_rate]" 
                                               value="<?php echo $latestVitals['respiratory_rate'] ?? ''; ?>" placeholder="مثال: 16">
                                    </div>
                                    <div class="vital-item">
                                        <div class="label">درجة الحرارة</div>
                                        <input type="number" step="0.1" class="form-control" name="vitals[temperature]" 
                                               value="<?php echo $latestVitals['temperature'] ?? ''; ?>" placeholder="مثال: 36.6">
                                    </div>
                                    <div class="vital-item">
                                        <div class="label">تشبع الأكسجين</div>
                                        <input type="number" class="form-control" name="vitals[oxygen_saturation]" 
                                               value="<?php echo $latestVitals['oxygen_saturation'] ?? ''; ?>" placeholder="مثال: 98">
                                    </div>
                                    <div class="vital-item">
                                        <div class="label">نسبة السكر</div>
                                        <input type="number" class="form-control" name="vitals[blood_glucose]" 
                                               value="<?php echo $latestVitals['blood_glucose'] ?? ''; ?>" placeholder="مثال: 100">
                                    </div>
                                    <div class="vital-item">
                                        <div class="label">الوزن</div>
                                        <input type="number" step="0.1" class="form-control" name="vitals[weight]" 
                                               value="<?php echo $latestVitals['weight'] ?? ''; ?>" placeholder="مثال: 70" onchange="calculateBMI()">
                                    </div>
                                    <div class="vital-item">
                                        <div class="label">الطول</div>
                                        <input type="number" step="0.1" class="form-control" name="vitals[height]" 
                                               value="<?php echo $latestVitals['height'] ?? ''; ?>" placeholder="مثال: 170" onchange="calculateBMI()">
                                    </div>
                                    <div class="vital-item">
                                        <div class="label">مؤشر كتلة الجسم</div>
                                        <input type="number" step="0.01" class="form-control" name="vitals[bmi]" 
                                               value="<?php echo $latestVitals['bmi'] ?? ''; ?>" readonly>
                                    </div>
                                    <div class="vital-item">
                                        <div class="label">مستوى الألم</div>
                                        <input type="number" min="0" max="10" class="form-control" name="vitals[pain_level]" 
                                               value="<?php echo $latestVitals['pain_level'] ?? ''; ?>" placeholder="0-10">
                                    </div>
                                </div>
                                <div class="mt-3">
                                    <label class="form-label">ملاحظات العلامات الحيوية</label>
                                    <textarea class="form-control" name="vitals[notes]" rows="2"><?php echo htmlspecialchars($latestVitals['notes'] ?? ''); ?></textarea>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <hr class="my-4">

                <div class="d-flex justify-content-end gap-2">
                    <a href="medical_records.php" class="btn btn-secondary">إلغاء</a>
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-floppy ms-2"></i>حفظ التعديلات
                    </button>
                </div>
            </form>
        </div>
    </div>
    <?php
}

function showMedicalRecordDetails($pdo, $recordId) {
    if (!$recordId) {
        ?>
        <div class="container mt-4">
            <div class="alert alert-danger text-center">
                <i class="bi bi-exclamation-triangle fa-3x mb-3"></i>
                <h4>خطأ</h4>
                <p>معرف السجل غير صالح</p>
                <a href="medical_records.php" class="btn btn-primary mt-3">
                    <i class="bi bi-arrow-right me-2"></i>العودة إلى القائمة
                </a>
            </div>
        </div>
        <?php
        return;
    }
    
    $stmt = $pdo->prepare("
        SELECT mr.*, 
               p.first_name, p.last_name, p.patient_number, p.phone, p.date_of_birth, p.gender,
               CONCAT(d.first_name, ' ', d.last_name) as doctor_name,
               u.username as created_by_name,
               u2.username as updated_by_name
        FROM medical_records mr
        LEFT JOIN patients p ON mr.patient_id = p.id
        LEFT JOIN employees d ON mr.doctor_id = d.id
        LEFT JOIN users u ON mr.created_by = u.id
        LEFT JOIN users u2 ON mr.updated_by = u2.id
        WHERE mr.id = ?
    ");
    $stmt->execute([$recordId]);
    $record = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$record) {
        ?>
        <div class="container mt-4">
            <div class="alert alert-danger text-center">
                <i class="bi bi-exclamation-triangle fa-3x mb-3"></i>
                <h4>خطأ</h4>
                <p>السجل الطبي غير موجود</p>
                <a href="medical_records.php" class="btn btn-primary mt-3">
                    <i class="bi bi-arrow-right me-2"></i>العودة إلى القائمة
                </a>
            </div>
        </div>
        <?php
        return;
    }
    
    $vitals = getMedicalRecordVitals($pdo, $recordId);
    
    $diagStmt = $pdo->prepare("
        SELECT mrd.*, d.diagnosis_name_ar, d.diagnosis_code
        FROM medical_record_diagnoses mrd
        JOIN diagnoses d ON mrd.diagnosis_id = d.id
        WHERE mrd.medical_record_id = ?
        ORDER BY 
            CASE mrd.diagnosis_type 
                WHEN 'PRIMARY' THEN 1
                WHEN 'SECONDARY' THEN 2
                WHEN 'DIFFERENTIAL' THEN 3
                ELSE 4
            END
    ");
    $diagStmt->execute([$recordId]);
    $diagnoses = $diagStmt->fetchAll(PDO::FETCH_ASSOC);
    
    $prescStmt = $pdo->prepare("
        SELECT p.*, COUNT(pi.id) as items_count
        FROM prescriptions p
        LEFT JOIN prescription_items pi ON p.id = pi.prescription_id
        WHERE p.medical_record_id = ?
        GROUP BY p.id
        ORDER BY p.prescription_date DESC
    ");
    $prescStmt->execute([$recordId]);
    $prescriptions = $prescStmt->fetchAll(PDO::FETCH_ASSOC);
    ?>
    

    <div class="row">
        <div class="col-md-8">
            <div class="role-card card-item mb-4">
                <div class="card-body">
                    <?php if (!empty($record['follow_up_date']) && $record['follow_up_date'] <= date('Y-m-d')): ?>
                    <div class="follow-up-badge">
                        <i class="bi bi-bell me-1"></i>موعد متابعة: <?php echo formatDate($record['follow_up_date']); ?>
                    </div>
                    <?php endif; ?>

                    <div class="section-title">
                        <i class="bi bi-person ms-2"></i>
                        معلومات المريض
                    </div>
                    <div class="row mb-4">
                        <div class="col-md-4">
                            <strong>الاسم:</strong>
                            <div><?php echo htmlspecialchars($record['first_name'] . ' ' . $record['last_name']); ?></div>
                        </div>
                        <div class="col-md-4">
                            <strong>رقم المريض:</strong>
                            <div><?php echo htmlspecialchars($record['patient_number']); ?></div>
                        </div>
                        <div class="col-md-4">
                            <strong>الجنس:</strong>
                            <div><?php echo ($record['gender'] ?? '') == 'MALE' ? 'ذكر' : 'أنثى'; ?></div>
                        </div>
                        <div class="col-md-4 mt-2">
                            <strong>تاريخ الميلاد:</strong>
                            <div><?php echo formatDate($record['date_of_birth'] ?? ''); ?></div>
                        </div>
                        <div class="col-md-4 mt-2">
                            <strong>الهاتف:</strong>
                            <div><?php echo htmlspecialchars($record['phone'] ?? '---'); ?></div>
                        </div>
                    </div>

                    <?php if (!empty($record['chief_complaint'])): ?>
                    <div class="section-title">
                        <i class="bi bi-file-earmark-medical ms-2"></i>
                        الشكوى الرئيسية
                    </div>
                    <div class="mb-4 p-3 bg-light rounded">
                        <?php echo nl2br(htmlspecialchars($record['chief_complaint'])); ?>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($record['history_of_present_illness'])): ?>
                    <div class="section-title">
                        <i class="bi bi-clock-history ms-2"></i>
                        تاريخ المرض الحالي
                    </div>
                    <div class="mb-4 p-3 bg-light rounded">
                        <?php echo nl2br(htmlspecialchars($record['history_of_present_illness'])); ?>
                    </div>
                    <?php endif; ?>

                    <div class="row">
                        <?php if (!empty($record['past_medical_history'])): ?>
                        <div class="col-md-6 mb-4">
                            <div class="section-title">
                                <i class="bi bi-file-earmark-medical ms-2"></i>
                                التاريخ الطبي السابق
                            </div>
                            <div class="p-3 bg-light rounded">
                                <?php echo nl2br(htmlspecialchars($record['past_medical_history'])); ?>
                            </div>
                        </div>
                        <?php endif; ?>

                        <?php if (!empty($record['family_history'])): ?>
                        <div class="col-md-6 mb-4">
                            <div class="section-title">
                                <i class="bi bi-people ms-2"></i>
                                التاريخ العائلي
                            </div>
                            <div class="p-3 bg-light rounded">
                                <?php echo nl2br(htmlspecialchars($record['family_history'])); ?>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>

                    <?php if (!empty($record['physical_examination'])): ?>
                    <div class="section-title">
                        <i class="bi bi-activity ms-2"></i>
                        الفحص السريري
                    </div>
                    <div class="mb-4 p-3 bg-light rounded">
                        <?php echo nl2br(htmlspecialchars($record['physical_examination'])); ?>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($record['assessment'])): ?>
                    <div class="section-title">
                        <i class="bi bi-clipboard-check ms-2"></i>
                        التقييم
                    </div>
                    <div class="mb-4 p-3 bg-light rounded">
                        <?php echo nl2br(htmlspecialchars($record['assessment'])); ?>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($diagnoses)): ?>
                    <div class="section-title">
                        <i class="bi bi-clipboard2-pulse ms-2"></i>
                        التشخيصات
                    </div>
                    <div class="mb-4">
                        <?php foreach ($diagnoses as $diag): ?>
                        <span class="diagnosis-badge diagnosis-<?php echo strtolower($diag['diagnosis_type']); ?>">
                            <?php echo htmlspecialchars($diag['diagnosis_name_ar'] ?? $diag['diagnosis_code']); ?>
                            <?php if (!empty($diag['is_confirmed'])): ?>
                            <i class="bi bi-check-circle text-success ms-1"></i>
                            <?php endif; ?>
                        </span>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($record['diagnosis'])): ?>
                    <div class="section-title">
                        <i class="bi bi-activity ms-2"></i>
                        التشخيص (نص حر)
                    </div>
                    <div class="mb-4 p-3 bg-light rounded">
                        <?php echo nl2br(htmlspecialchars($record['diagnosis'])); ?>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($record['treatment_plan'])): ?>
                    <div class="section-title">
                        <i class="bi bi-list ms-2"></i>
                        خطة العلاج
                    </div>
                    <div class="mb-4 p-3 bg-light rounded">
                        <?php echo nl2br(htmlspecialchars($record['treatment_plan'])); ?>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($record['procedures_done'])): ?>
                    <div class="section-title">
                        <i class="bi bi-activity ms-2"></i>
                        الإجراءات المنفذة
                    </div>
                    <div class="mb-4 p-3 bg-light rounded">
                        <?php echo nl2br(htmlspecialchars($record['procedures_done'])); ?>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($record['recommendations'])): ?>
                    <div class="section-title">
                        <i class="bi bi-exclamation-circle ms-2"></i>
                        التوصيات
                    </div>
                    <div class="mb-4 p-3 bg-light rounded">
                        <?php echo nl2br(htmlspecialchars($record['recommendations'])); ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (!empty($prescriptions)): ?>
            <div class="role-card card-item mb-4" id="prescriptions">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <div class="section-title mb-0">
                            <i class="bi bi-capsule-pill ms-2"></i>
                            الوصفات الطبية
                        </div>
                        <?php if (hasPermission('prescriptions', 'allow_add')): ?>
                        <a href="medical_records.php?action=add_prescription&id=<?php echo $record['id']; ?>" class="btn btn-sm btn-success">
                            <i class="bi bi-plus-lg me-2"></i> إضافة وصفة
                        </a>
                        <?php endif; ?>
                    </div>
                    
                    <?php foreach ($prescriptions as $presc): ?>
                    <div class="prescription-item">
                        <div class="d-flex justify-content-between">
                            <div>
                                <span class="medication-name">وصفة رقم: <?php echo htmlspecialchars($presc['prescription_number']); ?></span>
                                <span class="system-badge info ms-2"><?php echo formatDate($presc['prescription_date']); ?></span>
                            </div>
                            <div>
                                <a href="medical_records.php?action=view_prescription&id=<?php echo $presc['id']; ?>" class="btn btn-sm btn-outline-primary">
                                    <i class="bi bi-eye"></i>
                                </a>
                            </div>
                        </div>
                        <div class="mt-2">
                            <span class="system-badge disabled"><?php echo $presc['items_count'] ?? 0; ?> عنصر</span>
                            <?php
                            $statusBadges = [
                                'ACTIVE' => 'active',
                                'COMPLETED' => 'disabled',
                                'CANCELLED' => 'inactive',
                                'EXPIRED' => 'pending'
                            ];
                            $statusTexts = [
                                'ACTIVE' => 'نشطة',
                                'COMPLETED' => 'مكتملة',
                                'CANCELLED' => 'ملغية',
                                'EXPIRED' => 'منتهية'
                            ];
                            ?>
                            <span class="system-badge <?php echo $statusBadges[$presc['status']] ?? 'disabled'; ?>">
                                <?php echo $statusTexts[$presc['status']] ?? $presc['status']; ?>
                            </span>
                        </div>
                        <?php if (!empty($presc['diagnosis'])): ?>
                        <div class="mt-2 text-muted small">
                            <i class="bi bi-activity me-1"></i>
                            <?php echo htmlspecialchars($presc['diagnosis']); ?>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <div class="col-md-4">
            <?php if (!empty($vitals)): ?>
            <div class="role-card card-item mb-4">
                <div class="card-body">
                    <div class="section-title">
                        <i class="bi bi-heart-pulse ms-2"></i>
                        العلامات الحيوية
                    </div>
                    
                    <?php foreach ($vitals as $vital): ?>
                    <div class="mb-3 p-2 border-bottom">
                        <small class="text-muted"><?php echo formatDateTime($vital['recorded_at']); ?></small>
                        <div class="vitals-grid mt-2">
                            <?php if (!empty($vital['blood_pressure_systolic']) && !empty($vital['blood_pressure_diastolic'])): ?>
                            <div class="vital-item">
                                <div class="label">ضغط الدم</div>
                                <div class="value"><?php echo $vital['blood_pressure_systolic']; ?>/<?php echo $vital['blood_pressure_diastolic']; ?></div>
                            </div>
                            <?php endif; ?>
                            
                            <?php if (!empty($vital['heart_rate'])): ?>
                            <div class="vital-item">
                                <div class="label">النبض</div>
                                <div class="value"><?php echo $vital['heart_rate']; ?></div>
                            </div>
                            <?php endif; ?>
                            
                            <?php if (!empty($vital['temperature'])): ?>
                            <div class="vital-item">
                                <div class="label">الحرارة</div>
                                <div class="value"><?php echo $vital['temperature']; ?></div>
                            </div>
                            <?php endif; ?>
                            
                            <?php if (!empty($vital['oxygen_saturation'])): ?>
                            <div class="vital-item">
                                <div class="label">الأكسجين</div>
                                <div class="value"><?php echo $vital['oxygen_saturation']; ?>%</div>
                            </div>
                            <?php endif; ?>
                            
                            <?php if (!empty($vital['weight'])): ?>
                            <div class="vital-item">
                                <div class="label">الوزن</div>
                                <div class="value"><?php echo $vital['weight']; ?></div>
                            </div>
                            <?php endif; ?>
                            
                            <?php if (!empty($vital['bmi'])): ?>
                            <div class="vital-item">
                                <div class="label">BMI</div>
                                <div class="value"><?php echo $vital['bmi']; ?></div>
                            </div>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($vital['notes'])): ?>
                        <small class="text-muted d-block mt-1"><?php echo htmlspecialchars($vital['notes']); ?></small>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <div class="role-card card-item mb-4">
                <div class="card-body">
                    <div class="section-title">
                        <i class="bi bi-info-circle ms-2"></i>
                        معلومات إضافية
                    </div>
                    
                    <div class="mb-2">
                        <strong>نوع السجل:</strong>
                        <div>
                            <?php
                            $types = [
                                'INITIAL' => 'أولي',
                                'FOLLOW_UP' => 'متابعة',
                                'EMERGENCY' => 'طارئ',
                                'CONSULTATION' => 'استشارة',
                                'PROCEDURE' => 'إجراء'
                            ];
                            ?>
                            <span class="system-badge info"><?php echo $types[$record['record_type']] ?? $record['record_type']; ?></span>
                        </div>
                    </div>
                    
                    <div class="mb-2">
                        <strong>الحالة:</strong>
                        <div>
                            <?php
                            $statusBadges = [
                                'ACTIVE' => 'active',
                                'COMPLETED' => 'disabled',
                                'FOLLOW_UP' => 'pending',
                                'CANCELLED' => 'inactive'
                            ];
                            $statusTexts = [
                                'ACTIVE' => 'نشط',
                                'COMPLETED' => 'مكتمل',
                                'FOLLOW_UP' => 'متابعة',
                                'CANCELLED' => 'ملغي'
                            ];
                            ?>
                            <span class="system-badge <?php echo $statusBadges[$record['status']] ?? 'disabled'; ?>">
                                <?php echo $statusTexts[$record['status']] ?? $record['status']; ?>
                            </span>
                        </div>
                    </div>
                    
                    <div class="mb-2">
                        <strong>الطبيب المعالج:</strong>
                        <div><?php echo htmlspecialchars($record['doctor_name']); ?></div>
                    </div>
                    
                    <div class="mb-2">
                        <strong>تاريخ الإنشاء:</strong>
                        <div><?php echo formatDateTime($record['created_at']); ?></div>
                    </div>
                    
                    <?php if ($record['updated_at'] != $record['created_at']): ?>
                    <div class="mb-2">
                        <strong>آخر تحديث:</strong>
                        <div><?php echo formatDateTime($record['updated_at']); ?></div>
                    </div>
                    <?php endif; ?>
                    
                    <?php if (!empty($record['follow_up_date'])): ?>
                    <div class="mb-2">
                        <strong>موعد المتابعة:</strong>
                        <div>
                            <?php echo formatDate($record['follow_up_date']); ?>
                            <?php if ($record['follow_up_date'] <= date('Y-m-d')): ?>
                            <span class="system-badge pending">مستحق</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <?php
}

function showAddMedicalRecordFromVisitForm($pdo, $visitId) {
    if (!$visitId) {
        ?>
        <div class="container mt-4">
            <div class="alert alert-danger text-center">
                <i class="bi bi-exclamation-triangle fa-3x mb-3"></i>
                <h4>خطأ</h4>
                <p>معرف الزيارة غير صالح</p>
                <a href="medical_records.php" class="btn btn-primary mt-3">
                    <i class="bi bi-arrow-right me-2"></i>العودة إلى القائمة
                </a>
            </div>
        </div>
        <?php
        return;
    }
    
    $stmt = $pdo->prepare("
        SELECT pv.*, 
               p.first_name, p.last_name, p.patient_number,
               CONCAT(d.first_name, ' ', d.last_name) as doctor_name
        FROM patient_visits pv
        LEFT JOIN patients p ON pv.patient_id = p.id
        LEFT JOIN employees d ON pv.doctor_id = d.id
        WHERE pv.id = ?
    ");
    $stmt->execute([$visitId]);
    $visit = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$visit) {
        ?>
        <div class="container mt-4">
            <div class="alert alert-danger text-center">
                <i class="bi bi-exclamation-triangle fa-3x mb-3"></i>
                <h4>خطأ</h4>
                <p>الزيارة غير موجودة</p>
                <a href="medical_records.php" class="btn btn-primary mt-3">
                    <i class="bi bi-arrow-right me-2"></i>العودة إلى القائمة
                </a>
            </div>
        </div>
        <?php
        return;
    }
    ?>
    

    <div class="role-card card-item">
        <div class="card-body">
            <div class="alert alert-info mb-4">
                <h6 class="alert-heading">
                    <i class="bi bi-info-circle ms-2"></i>معلومات الزيارة
                </h6>
                <div class="row mt-3">
                    <div class="col-md-4">
                        <strong>المريض:</strong> <?php echo htmlspecialchars($visit['first_name'] . ' ' . $visit['last_name']); ?>
                    </div>
                    <div class="col-md-4">
                        <strong>رقم المريض:</strong> <?php echo htmlspecialchars($visit['patient_number']); ?>
                    </div>
                    <div class="col-md-4">
                        <strong>الطبيب:</strong> <?php echo htmlspecialchars($visit['doctor_name']); ?>
                    </div>
                    <div class="col-md-4 mt-2">
                        <strong>تاريخ الزيارة:</strong> <?php echo formatDate($visit['visit_date']); ?>
                    </div>
                    <div class="col-md-4 mt-2">
                        <strong>رقم الزيارة:</strong> <?php echo htmlspecialchars($visit['visit_number']); ?>
                    </div>
                </div>
            </div>

            <form method="POST">
                <input type="hidden" name="action" value="add_from_visit">
                <input type="hidden" name="visit_id" value="<?php echo $visitId; ?>">

                <div class="mb-3">
                    <label class="form-label">الشكوى الرئيسية</label>
                    <textarea class="form-control" name="chief_complaint" rows="3"><?php echo htmlspecialchars($visit['chief_complaint'] ?? ''); ?></textarea>
                </div>

                <div class="mb-3">
                    <label class="form-label">التقييم</label>
                    <textarea class="form-control" name="assessment" rows="4"><?php echo htmlspecialchars($visit['diagnosis'] ?? ''); ?></textarea>
                </div>

                <div class="mb-3">
                    <label class="form-label">التشخيص</label>
                    <textarea class="form-control" name="diagnosis" rows="4"><?php echo htmlspecialchars($visit['diagnosis'] ?? ''); ?></textarea>
                </div>

                <div class="mb-3">
                    <label class="form-label">خطة العلاج</label>
                    <textarea class="form-control" name="treatment_plan" rows="4"><?php echo htmlspecialchars($visit['treatment_plan'] ?? ''); ?></textarea>
                </div>

                <div class="mb-3">
                    <label class="form-label">موعد المتابعة</label>
                    <input type="date" class="form-control" name="follow_up_date">
                </div>

                <hr class="my-4">

                <div class="d-flex justify-content-end gap-2">
                    <a href="medical_records.php" class="btn btn-secondary">إلغاء</a>
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-floppy ms-2"></i>إنشاء السجل الطبي
                    </button>
                </div>
            </form>
        </div>
    </div>
    <?php
}

function showAddPrescriptionForm($pdo, $recordId) {
    if (!$recordId) {
        ?>
        <div class="container mt-5">
            <div class="alert alert-danger text-center shadow-sm" style="max-width: 500px; margin: 0 auto;">
                <i class="bi bi-exclamation-triangle fa-3x mb-3"></i>
                <h4 class="alert-heading">خطأ</h4>
                <p>معرف السجل الطبي غير صالح</p>
                <hr>
                <a href="medical_records.php" class="btn btn-primary">
                    <i class="bi bi-arrow-right me-2"></i>العودة إلى القائمة
                </a>
            </div>
        </div>
        <?php
        return;
    }
    
    // جلب معلومات السجل الطبي والمريض
    $stmt = $pdo->prepare("
        SELECT mr.*, 
               p.first_name, p.last_name, p.patient_number,
               CONCAT(d.first_name, ' ', d.last_name) as doctor_name
        FROM medical_records mr
        LEFT JOIN patients p ON mr.patient_id = p.id
        LEFT JOIN employees d ON mr.doctor_id = d.id
        WHERE mr.id = ?
    ");
    $stmt->execute([$recordId]);
    $record = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$record) {
        ?>
        <div class="container mt-5">
            <div class="alert alert-danger text-center shadow-sm" style="max-width: 500px; margin: 0 auto;">
                <i class="bi bi-exclamation-triangle fa-3x mb-3"></i>
                <h4 class="alert-heading">خطأ</h4>
                <p>السجل الطبي غير موجود</p>
                <hr>
                <a href="medical_records.php" class="btn btn-primary">
                    <i class="bi bi-arrow-right me-2"></i>العودة إلى القائمة
                </a>
            </div>
        </div>
        <?php
        return;
    }
    
    // جلب الأدوية النشطة
    $medicationsStmt = $pdo->prepare("
        SELECT id, medication_code, medication_name_ar, medication_name, 
               dosage_form, strength, unit, instructions_ar
        FROM medications 
        WHERE is_active = 1 
        ORDER BY medication_name_ar
    ");
    $medicationsStmt->execute();
    $medications = $medicationsStmt->fetchAll(PDO::FETCH_ASSOC);
    
    // تحويل الأدوية إلى JSON لاستخدامها في JavaScript
    $medicationsJson = json_encode($medications, JSON_UNESCAPED_UNICODE);
    ?>
    

    <!-- معلومات المريض -->
    <div class="alert alert-info mb-4">
        <div class="d-flex align-items-center">
            <i class="bi bi-person-circle fa-3x ms-3"></i>
            <div>
                <h6 class="mb-1">معلومات المريض</h6>
                <div class="row">
                    <div class="col-md-4">
                        <strong>الاسم:</strong> <?php echo htmlspecialchars($record['first_name'] . ' ' . $record['last_name']); ?>
                    </div>
                    <div class="col-md-4">
                        <strong>رقم المريض:</strong> <?php echo htmlspecialchars($record['patient_number']); ?>
                    </div>
                    <div class="col-md-4">
                        <strong>الطبيب:</strong> <?php echo htmlspecialchars($record['doctor_name']); ?>
                    </div>
                    <div class="col-md-4 mt-2">
                        <strong>رقم السجل:</strong> <?php echo htmlspecialchars($record['record_number']); ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="role-card card-item">
        <div class="card-body">
            <form method="POST" id="prescriptionForm">
                <input type="hidden" name="action" value="add_prescription">
                
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">تاريخ الوصفة</label>
                        <input type="date" class="form-control" name="prescription_date" value="<?php echo date('Y-m-d'); ?>" required>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">تاريخ الانتهاء</label>
                        <input type="date" class="form-control" name="expiry_date" value="<?php echo date('Y-m-d', strtotime('+6 months')); ?>">
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label">التشخيص</label>
                    <textarea class="form-control" name="diagnosis" rows="2" placeholder="التشخيص المرتبط بالوصفة..."></textarea>
                </div>

                <div class="mb-3">
                    <label class="form-label">ملاحظات عامة</label>
                    <textarea class="form-control" name="notes" rows="2" placeholder="ملاحظات إضافية للوصفة..."></textarea>
                </div>

                <div class="section-title mt-4 mb-3">
                    <i class="bi bi-capsule ms-2"></i>
                    عناصر الوصفة
                    <button type="button" class="btn btn-sm btn-primary ms-2" onclick="addMedicationItem()">
                        <i class="bi bi-plus"></i> إضافة دواء
                    </button>
                </div>

                <div id="medicationsContainer">
                    <div class="alert alert-info text-center" id="emptyAlert">
                        <i class="bi bi-info-circle"></i> لا توجد أدوية مضافة. اضغط على "إضافة دواء" لإضافة الأدوية.
                    </div>
                </div>

                <hr class="my-4">

                <div class="d-flex justify-content-end gap-2">
                    <a href="medical_records.php?action=view&id=<?php echo $recordId; ?>" class="btn btn-secondary">إلغاء</a>
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-floppy ms-2"></i>حفظ الوصفة
                    </button>
                </div>
            </form>
        </div>
    </div>
    

    
    <script>
    // تعريف الأدوية كمتغير JavaScript
    var medicationsList = <?php echo $medicationsJson; ?>;
    var medicationIndex = 0;
    
    function escapeHtml(text) {
        if (!text) return '';
        var div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }
    
    function addMedicationItem() {
        var container = document.getElementById('medicationsContainer');
        var emptyAlert = document.getElementById('emptyAlert');
        if (emptyAlert) emptyAlert.style.display = 'none';
        
        var index = medicationIndex++;
        
        // بناء خيارات الأدوية
        var options = '<option value="">-- اختر دواء من القائمة --</option>';
        
        for (var i = 0; i < medicationsList.length; i++) {
            var med = medicationsList[i];
            var displayName = med.medication_name_ar || med.medication_name;
            if (med.strength) {
                displayName += ' (' + med.strength + ' ' + (med.unit || '') + ')';
            }
            
            options += '<option value="' + med.id + '" ' +
                'data-name="' + escapeHtml(med.medication_name_ar || med.medication_name) + '" ' +
                'data-strength="' + escapeHtml(med.strength || '') + '" ' +
                'data-unit="' + escapeHtml(med.unit || '') + '" ' +
                'data-instructions="' + escapeHtml(med.instructions_ar || '') + '">' +
                escapeHtml(displayName) + '</option>';
        }
        
        options += '<option value="other">+ إضافة دواء جديد (يدوياً)</option>';
        
        var html = `
            <div class="medication-item" id="med-item-${index}">
                <div class="row">
                    <div class="col-md-10">
                        <label class="form-label small fw-bold">الدواء</label>
                        <select class="form-select" id="med-select-${index}" onchange="toggleMedicationInput(${index})">
                            ${options}
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small">&nbsp;</label>
                        <button type="button" class="btn btn-danger btn-sm w-100" onclick="removeMedicationItem(${index})">
                            <i class="bi bi-trash"></i> حذف
                        </button>
                    </div>
                </div>
                
                <div id="manual-input-${index}" class="manual-input" style="display: none;">
                    <div class="row">
                        <div class="col-12">
                            <label class="form-label small">اسم الدواء <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" name="items[${index}][medication_name]" placeholder="أدخل اسم الدواء">
                        </div>
                    </div>
                </div>
                
                <div class="row mt-2">
                    <div class="col-md-3">
                        <label class="form-label small">الجرعة</label>
                        <input type="text" class="form-control" name="items[${index}][dosage]" placeholder="مثال: 500مغ">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small">التكرار</label>
                        <input type="text" class="form-control" name="items[${index}][frequency]" placeholder="مثال: كل 8 ساعات">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small">المدة</label>
                        <input type="text" class="form-control" name="items[${index}][duration]" placeholder="مثال: 7 أيام">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small">الكمية</label>
                        <input type="number" class="form-control" name="items[${index}][quantity]" value="1" min="1">
                    </div>
                    <div class="col-md-2">
                        <label class="form-label small">طريقة الاستخدام</label>
                        <select class="form-select" name="items[${index}][route]">
                            <option value="PO">فموي</option>
                            <option value="TOP">موضعي</option>
                            <option value="IV">وريدي</option>
                            <option value="IM">عضلي</option>
                            <option value="SC">تحت الجلد</option>
                        </select>
                    </div>
                </div>
                
                <div class="row mt-2">
                    <div class="col-12">
                        <label class="form-label small">تعليمات إضافية</label>
                        <input type="text" class="form-control" name="items[${index}][instructions]" placeholder="تعليمات خاصة للمريض...">
                    </div>
                </div>
                
                <div id="med-info-${index}" class="medication-info" style="display: none;">
                    <i class="bi bi-info-circle"></i> <span id="med-info-text-${index}"></span>
                </div>
                
                <input type="hidden" name="items[${index}][medication_id]" id="med-id-${index}" value="">
            </div>
        `;
        
        container.insertAdjacentHTML('beforeend', html);
    }
    
    function toggleMedicationInput(index) {
        var select = document.getElementById('med-select-' + index);
        if (!select) return;
        
        var manualDiv = document.getElementById('manual-input-' + index);
        var medInfo = document.getElementById('med-info-' + index);
        var medInfoText = document.getElementById('med-info-text-' + index);
        var medIdInput = document.getElementById('med-id-' + index);
        var dosageInput = document.querySelector(`input[name="items[${index}][dosage]"]`);
        
        if (select.value === 'other') {
            // إدخال يدوي
            if (manualDiv) manualDiv.style.display = 'block';
            if (medInfo) medInfo.style.display = 'none';
            if (medIdInput) medIdInput.value = 'other';
            if (dosageInput) dosageInput.disabled = false;
            if (dosageInput) dosageInput.value = '';
        } 
        else if (select.value && select.value !== '') {
            // اختيار من القائمة
            if (manualDiv) manualDiv.style.display = 'none';
            
            var selectedOption = select.options[select.selectedIndex];
            var medName = selectedOption.dataset.name || '';
            var strength = selectedOption.dataset.strength || '';
            var unit = selectedOption.dataset.unit || '';
            var instructions = selectedOption.dataset.instructions || '';
            
            if (medIdInput) medIdInput.value = select.value;
            
            // عرض معلومات الدواء
            var infoText = medName;
            if (strength) infoText += ' - ' + strength + ' ' + unit;
            if (instructions) infoText += '<br>📋 ' + instructions;
            
            if (medInfoText) medInfoText.innerHTML = infoText;
            if (medInfo) medInfo.style.display = 'block';
            
            // تعبئة الجرعة تلقائياً
            if (dosageInput && strength) {
                dosageInput.value = strength + ' ' + unit;
                dosageInput.disabled = true;
            } else if (dosageInput) {
                dosageInput.disabled = false;
            }
        } 
        else {
            if (manualDiv) manualDiv.style.display = 'none';
            if (medInfo) medInfo.style.display = 'none';
            if (medIdInput) medIdInput.value = '';
            if (dosageInput) dosageInput.disabled = false;
        }
    }
    
    function removeMedicationItem(index) {
        var item = document.getElementById('med-item-' + index);
        if (item) {
            item.remove();
        }
        
        var container = document.getElementById('medicationsContainer');
        var items = container.querySelectorAll('.medication-item');
        if (items.length === 0) {
            var emptyAlert = document.getElementById('emptyAlert');
            if (emptyAlert) emptyAlert.style.display = 'block';
        }
    }
    
    // التحقق من صحة النموذج قبل الإرسال
    document.getElementById('prescriptionForm').addEventListener('submit', function(e) {
        var items = document.querySelectorAll('.medication-item');
        var hasValidItems = false;
        
        for (var i = 0; i < items.length; i++) {
            var select = items[i].querySelector('select[id^="med-select-"]');
            var manualDiv = items[i].querySelector('.manual-input');
            var manualInput = null;
            
            if (manualDiv && manualDiv.style.display !== 'none') {
                manualInput = manualDiv.querySelector('input[name*="[medication_name]"]');
                if (manualInput && manualInput.value.trim() !== '') {
                    hasValidItems = true;
                    break;
                }
            } else if (select && select.value && select.value !== 'other' && select.value !== '') {
                hasValidItems = true;
                break;
            }
        }
        
        if (!hasValidItems) {
            alert('يرجى إضافة دواء واحد على الأقل');
            e.preventDefault();
            return false;
        }
        
        return true;
    });
    
    // إضافة عنصر افتراضي عند تحميل الصفحة
    document.addEventListener('DOMContentLoaded', function() {
        addMedicationItem();
    });
    </script>
    <?php
}

function showEditPrescriptionForm($pdo, $prescriptionId) {
    // تحقق من صحة المعرف
    if (empty($prescriptionId) || !is_numeric($prescriptionId) || $prescriptionId <= 0) {
        ?>
        <div class="container mt-5">
            <div class="alert alert-warning text-center shadow-sm" style="max-width: 600px; margin: 50px auto;">
                <div class="mb-3">
                    <i class="bi bi-capsule-pill fa-4x text-warning"></i>
                </div>
                <h4 class="alert-heading">معرف الوصفة غير صالح</h4>
                <p>الرجاء التأكد من رقم الوصفة</p>
                <hr>
                <div class="mt-3">
                    <a href="medical_records.php" class="btn btn-primary me-2">
                        <i class="bi bi-arrow-right me-2"></i>الرئيسية
                    </a>
                    <a href="medical_records.php?action=prescriptions" class="btn btn-success">
                        <i class="bi bi-capsule-pill ms-2"></i>عرض جميع الوصفات
                    </a>
                </div>
            </div>
        </div>
        <?php
        return;
    }
    
    try {
        // جلب بيانات الوصفة
        $stmt = $pdo->prepare("
            SELECT p.*, 
                   mr.record_number,
                   p2.first_name, p2.last_name, p2.patient_number,
                   CONCAT(d.first_name, ' ', d.last_name) as doctor_name
            FROM prescriptions p
            LEFT JOIN medical_records mr ON p.medical_record_id = mr.id
            LEFT JOIN patients p2 ON p.patient_id = p2.id
            LEFT JOIN employees d ON p.doctor_id = d.id
            WHERE p.id = ?
        ");
        $stmt->execute([$prescriptionId]);
        $prescription = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$prescription) {
            ?>
            <div class="container mt-5">
                <div class="alert alert-warning text-center shadow-sm" style="max-width: 600px; margin: 50px auto;">
                    <div class="mb-3">
                        <i class="bi bi-search fa-4x text-warning"></i>
                    </div>
                    <h4 class="alert-heading">الوصفة غير موجودة</h4>
                    <p>لا توجد وصفة طبية بالرقم <strong class="text-danger"><?php echo htmlspecialchars($prescriptionId); ?></strong></p>
                    <hr>
                    <div class="mt-3">
                        <a href="medical_records.php" class="btn btn-primary me-2">
                            <i class="bi bi-arrow-right me-2"></i>الرئيسية
                        </a>
                        <a href="medical_records.php?action=prescriptions" class="btn btn-success">
                            <i class="bi bi-capsule-pill ms-2"></i>عرض جميع الوصفات
                        </a>
                    </div>
                </div>
            </div>
            <?php
            return;
        }
        
        // جلب عناصر الوصفة
        $itemsStmt = $pdo->prepare("SELECT * FROM prescription_items WHERE prescription_id = ?");
        $itemsStmt->execute([$prescriptionId]);
        $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);
        
        $medications = getMedicationsList($pdo);
        ?>
        

        <div class="role-card card-item">
            <div class="card-body">
                <div class="alert alert-info mb-4">
                    <div class="d-flex align-items-center">
                        <i class="bi bi-person-circle fa-3x ms-3"></i>
                        <div>
                            <h6 class="mb-1">معلومات المريض</h6>
                            <div class="row">
                                <div class="col-md-4">
                                    <strong>الاسم:</strong> <?php echo htmlspecialchars($prescription['first_name'] . ' ' . $prescription['last_name']); ?>
                                </div>
                                <div class="col-md-4">
                                    <strong>رقم المريض:</strong> <?php echo htmlspecialchars($prescription['patient_number']); ?>
                                </div>
                                <div class="col-md-4">
                                    <strong>الطبيب:</strong> <?php echo htmlspecialchars($prescription['doctor_name']); ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <form method="POST" onsubmit="return validateForm()">
                    <input type="hidden" name="action" value="edit_prescription">
                    
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">تاريخ الوصفة</label>
                            <input type="date" class="form-control" name="prescription_date" value="<?php echo $prescription['prescription_date']; ?>" required>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">تاريخ الانتهاء</label>
                            <input type="date" class="form-control" name="expiry_date" value="<?php echo $prescription['expiry_date']; ?>">
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">الحالة</label>
                            <select class="form-select" name="status">
                                <option value="ACTIVE" <?php echo $prescription['status'] == 'ACTIVE' ? 'selected' : ''; ?>>نشطة</option>
                                <option value="COMPLETED" <?php echo $prescription['status'] == 'COMPLETED' ? 'selected' : ''; ?>>مكتملة</option>
                                <option value="CANCELLED" <?php echo $prescription['status'] == 'CANCELLED' ? 'selected' : ''; ?>>ملغية</option>
                                <option value="EXPIRED" <?php echo $prescription['status'] == 'EXPIRED' ? 'selected' : ''; ?>>منتهية</option>
                            </select>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">عدد مرات التجديد المسموح</label>
                            <input type="number" class="form-control" name="refills_allowed" value="<?php echo $prescription['refills_allowed']; ?>" min="0">
                        </div>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">التشخيص</label>
                        <textarea class="form-control" name="diagnosis" rows="2"><?php echo htmlspecialchars($prescription['diagnosis'] ?? ''); ?></textarea>
                    </div>

                    <div class="mb-3">
                        <label class="form-label">ملاحظات</label>
                        <textarea class="form-control" name="notes" rows="2"><?php echo htmlspecialchars($prescription['notes'] ?? ''); ?></textarea>
                    </div>

                    <div class="section-title mt-4 mb-3">
                        <i class="bi bi-capsule ms-2"></i>
                        عناصر الوصفة
                        <button type="button" class="btn btn-sm btn-primary ms-2" onclick="addPrescriptionItem()">
                            <i class="bi bi-plus"></i> إضافة دواء
                        </button>
                    </div>

                    <div id="prescriptionItems">
                        <?php if (empty($items)): ?>
                        <div class="alert alert-info text-center">
                            <i class="bi bi-info-circle"></i> لا توجد أدوية مضافة. اضغط على "إضافة دواء" لإضافة أدوية.
                        </div>
                        <?php else: ?>
                            <?php foreach ($items as $index => $item): ?>
                            <div class="prescription-item-row border rounded p-3 mb-3 bg-light" id="item-<?php echo $index; ?>">
                                <div class="row">
                                    <div class="col-md-3 mb-2">
                                        <label class="form-label">الدواء</label>
                                        <select class="form-select medication-select" name="items[<?php echo $index; ?>][medication_id]" onchange="fillMedicationDetails(this, <?php echo $index; ?>)">
                                            <option value="">اختر دواء</option>
                                            <?php foreach ($medications as $med): ?>
                                            <option value="<?php echo $med['id']; ?>" 
                                                    data-name="<?php echo htmlspecialchars($med['medication_name'] ?? $med['medication_name']); ?>"
                                                    data-dosage="<?php echo htmlspecialchars($med['strength'] ?? ''); ?>"
                                                    data-instructions="<?php echo htmlspecialchars($med['instructions_ar'] ?? $med['instructions'] ?? ''); ?>"
                                                    <?php echo ($item['medication_id'] == $med['id']) ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($med['medication_name'] ?? $med['medication_name']); ?>
                                            </option>
                                            <?php endforeach; ?>
                                            <option value="other">أخرى (إدخال يدوي)</option>
                                        </select>
                                    </div>
                                    <div class="col-md-2 mb-2">
                                        <label class="form-label">اسم الدواء</label>
                                        <input type="text" class="form-control" name="items[<?php echo $index; ?>][medication_name]" 
                                               value="<?php echo htmlspecialchars($item['medication_name']); ?>" placeholder="اسم الدواء">
                                    </div>
                                    <div class="col-md-2 mb-2">
                                        <label class="form-label">الجرعة</label>
                                        <input type="text" class="form-control" name="items[<?php echo $index; ?>][dosage]" 
                                               value="<?php echo htmlspecialchars($item['dosage']); ?>" placeholder="مثال: 500مغ">
                                    </div>
                                    <div class="col-md-2 mb-2">
                                        <label class="form-label">التكرار</label>
                                        <input type="text" class="form-control" name="items[<?php echo $index; ?>][frequency]" 
                                               value="<?php echo htmlspecialchars($item['frequency']); ?>" placeholder="مثال: كل 8 ساعات">
                                    </div>
                                    <div class="col-md-2 mb-2">
                                        <label class="form-label">المدة</label>
                                        <input type="text" class="form-control" name="items[<?php echo $index; ?>][duration]" 
                                               value="<?php echo htmlspecialchars($item['duration'] ?? ''); ?>" placeholder="مثال: 7 أيام">
                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-md-2 mb-2">
                                        <label class="form-label">الكمية</label>
                                        <input type="number" class="form-control" name="items[<?php echo $index; ?>][quantity]" 
                                               value="<?php echo $item['quantity']; ?>" min="1">
                                    </div>
                                    <div class="col-md-2 mb-2">
                                        <label class="form-label">طريقة الاستخدام</label>
                                        <select class="form-select" name="items[<?php echo $index; ?>][route]">
                                            <option value="PO" <?php echo ($item['route'] ?? 'PO') == 'PO' ? 'selected' : ''; ?>>فموي</option>
                                            <option value="TOP" <?php echo ($item['route'] ?? '') == 'TOP' ? 'selected' : ''; ?>>موضعي</option>
                                            <option value="IV" <?php echo ($item['route'] ?? '') == 'IV' ? 'selected' : ''; ?>>وريدي</option>
                                            <option value="IM" <?php echo ($item['route'] ?? '') == 'IM' ? 'selected' : ''; ?>>عضلي</option>
                                            <option value="SC" <?php echo ($item['route'] ?? '') == 'SC' ? 'selected' : ''; ?>>تحت الجلد</option>
                                        </select>
                                    </div>
                                    <div class="col-md-2 mb-2">
                                        <label class="form-label">إعادة الصرف</label>
                                        <input type="number" class="form-control" name="items[<?php echo $index; ?>][refills]" 
                                               value="<?php echo $item['refills']; ?>" min="0">
                                    </div>
                                    <div class="col-md-4 mb-2">
                                        <label class="form-label">تعليمات</label>
                                        <input type="text" class="form-control" name="items[<?php echo $index; ?>][instructions]" 
                                               value="<?php echo htmlspecialchars($item['instructions'] ?? ''); ?>" placeholder="تعليمات إضافية">
                                    </div>
                                    <div class="col-md-2 mb-2 d-flex align-items-end">
                                        <button type="button" class="btn btn-danger" onclick="removePrescriptionItem(<?php echo $index; ?>)">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>

                    <hr class="my-4">

                    <div class="d-flex justify-content-end gap-2">
                        <a href="medical_records.php?action=view&id=<?php echo $prescription['medical_record_id']; ?>" class="btn btn-secondary">إلغاء</a>
                        <button type="submit" class="btn btn-primary">
                            <i class="bi bi-floppy ms-2"></i>حفظ التعديلات
                        </button>
                    </div>
                </form>
            </div>
        </div>
        
        <script>
        var itemCount = <?php echo count($items); ?>;
        
        function addPrescriptionItem() {
            var container = document.getElementById('prescriptionItems');
            var index = itemCount++;
            var html = `
                <div class="prescription-item-row border rounded p-3 mb-3 bg-light" id="item-${index}">
                    <div class="row">
                        <div class="col-md-3 mb-2">
                            <label class="form-label">الدواء</label>
                            <select class="form-select medication-select" name="items[${index}][medication_id]" onchange="fillMedicationDetails(this, ${index})">
                                <option value="">اختر دواء</option>
                                <?php foreach ($medications as $med): ?>
                                <option value="<?php echo $med['id']; ?>" 
                                        data-name="<?php echo htmlspecialchars($med['medication_name'] ?? $med['medication_name']); ?>"
                                        data-dosage="<?php echo htmlspecialchars($med['strength'] ?? ''); ?>"
                                        data-instructions="<?php echo htmlspecialchars($med['instructions_ar'] ?? $med['instructions'] ?? ''); ?>">
                                    <?php echo htmlspecialchars($med['medication_name'] ?? $med['medication_name']); ?>
                                </option>
                                <?php endforeach; ?>
                                <option value="other">أخرى (إدخال يدوي)</option>
                            </select>
                        </div>
                        <div class="col-md-2 mb-2">
                            <label class="form-label">اسم الدواء</label>
                            <input type="text" class="form-control" name="items[${index}][medication_name]" placeholder="اسم الدواء">
                        </div>
                        <div class="col-md-2 mb-2">
                            <label class="form-label">الجرعة</label>
                            <input type="text" class="form-control" name="items[${index}][dosage]" placeholder="مثال: 500مغ">
                        </div>
                        <div class="col-md-2 mb-2">
                            <label class="form-label">التكرار</label>
                            <input type="text" class="form-control" name="items[${index}][frequency]" placeholder="مثال: كل 8 ساعات">
                        </div>
                        <div class="col-md-2 mb-2">
                            <label class="form-label">المدة</label>
                            <input type="text" class="form-control" name="items[${index}][duration]" placeholder="مثال: 7 أيام">
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-2 mb-2">
                            <label class="form-label">الكمية</label>
                            <input type="number" class="form-control" name="items[${index}][quantity]" value="1" min="1">
                        </div>
                        <div class="col-md-2 mb-2">
                            <label class="form-label">طريقة الاستخدام</label>
                            <select class="form-select" name="items[${index}][route]">
                                <option value="PO">فموي</option>
                                <option value="TOP">موضعي</option>
                                <option value="IV">وريدي</option>
                                <option value="IM">عضلي</option>
                                <option value="SC">تحت الجلد</option>
                            </select>
                        </div>
                        <div class="col-md-2 mb-2">
                            <label class="form-label">إعادة الصرف</label>
                            <input type="number" class="form-control" name="items[${index}][refills]" value="0" min="0">
                        </div>
                        <div class="col-md-4 mb-2">
                            <label class="form-label">تعليمات</label>
                            <input type="text" class="form-control" name="items[${index}][instructions]" placeholder="تعليمات إضافية">
                        </div>
                        <div class="col-md-2 mb-2 d-flex align-items-end">
                            <button type="button" class="btn btn-danger" onclick="removePrescriptionItem(${index})">
                                <i class="bi bi-trash"></i>
                            </button>
                        </div>
                    </div>
                </div>
            `;
            container.insertAdjacentHTML('beforeend', html);
        }
        
        function removePrescriptionItem(index) {
            var item = document.getElementById('item-' + index);
            if (item) {
                item.remove();
            }
        }
        
        function fillMedicationDetails(select, index) {
            var selected = select.options[select.selectedIndex];
            var row = document.getElementById('item-' + index);
            
            if (!row) return;
            
            var medicationNameInput = row.querySelector('input[name="items[' + index + '][medication_name]"]');
            var dosageInput = row.querySelector('input[name="items[' + index + '][dosage]"]');
            var instructionsInput = row.querySelector('input[name="items[' + index + '][instructions]"]');
            
            if (select.value === 'other') {
                medicationNameInput.disabled = false;
                dosageInput.disabled = false;
                instructionsInput.disabled = false;
                medicationNameInput.value = '';
                dosageInput.value = '';
                instructionsInput.value = '';
            } else if (selected.value) {
                var name = selected.dataset.name || '';
                var dosage = selected.dataset.dosage || '';
                var instructions = selected.dataset.instructions || '';
                
                medicationNameInput.value = name;
                dosageInput.value = dosage;
                instructionsInput.value = instructions;
                
                medicationNameInput.disabled = true;
                dosageInput.disabled = true;
                instructionsInput.disabled = true;
            }
        }
        
        function validateForm() {
            var items = document.querySelectorAll('.prescription-item-row');
            var hasValidItems = false;
            
            for (var i = 0; i < items.length; i++) {
                var medicationName = items[i].querySelector('input[name*="[medication_name]"]');
                var medicationSelect = items[i].querySelector('select[name*="[medication_id]"]');
                
                if (medicationSelect && medicationSelect.value && medicationSelect.value !== 'other') {
                    hasValidItems = true;
                    break;
                } else if (medicationName && medicationName.value.trim() !== '') {
                    hasValidItems = true;
                    break;
                }
            }
            
            if (!hasValidItems) {
                alert('يرجى إضافة دواء واحد على الأقل');
                return false;
            }
            
            return true;
        }
        </script>
        <?php
    } catch (PDOException $e) {
        error_log("Error in showEditPrescriptionForm: " . $e->getMessage());
        ?>
        <div class="container mt-5">
            <div class="alert alert-danger text-center" style="max-width: 500px; margin: 0 auto;">
                <i class="bi bi-database fa-3x mb-3"></i>
                <h4 class="alert-heading">خطأ في قاعدة البيانات</h4>
                <p>حدث خطأ أثناء جلب بيانات الوصفة</p>
                <hr>
                <a href="medical_records.php" class="btn btn-primary">
                    <i class="bi bi-arrow-right me-2"></i>العودة إلى القائمة
                </a>
            </div>
        </div>
        <?php
    }
}

function showPrescriptionDetails($pdo, $prescriptionId) {
    // التحقق من صحة المعرف
    if (empty($prescriptionId) || !is_numeric($prescriptionId) || $prescriptionId <= 0) {
        ?>
        <div class="container mt-5">
            <div class="alert alert-warning text-center shadow-sm" style="max-width: 600px; margin: 50px auto;">
                <div class="mb-3">
                    <i class="bi bi-capsule-pill fa-4x text-warning"></i>
                </div>
                <h4 class="alert-heading">لم يتم تحديد وصفة صالحة</h4>
                <p>يرجى اختيار وصفة من القائمة لعرض تفاصيلها</p>
                <hr>
                <div class="mt-3">
                    <a href="medical_records.php" class="btn btn-primary me-2">
                        <i class="bi bi-arrow-right me-2"></i>الرئيسية
                    </a>
                    <a href="medical_records.php?action=prescriptions" class="btn btn-success">
                        <i class="bi bi-capsule-pill ms-2"></i>عرض جميع الوصفات
                    </a>
                </div>
            </div>
        </div>
        <?php
        return;
    }
    
    try {
        $stmt = $pdo->prepare("
            SELECT p.*, 
                   mr.record_number,
                   p2.first_name, p2.last_name, p2.patient_number,
                   CONCAT(d.first_name, ' ', d.last_name) as doctor_name
            FROM prescriptions p
            LEFT JOIN medical_records mr ON p.medical_record_id = mr.id
            LEFT JOIN patients p2 ON p.patient_id = p2.id
            LEFT JOIN employees d ON p.doctor_id = d.id
            WHERE p.id = ?
        ");
        $stmt->execute([$prescriptionId]);
        $prescription = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$prescription) {
            ?>
            <div class="container mt-5">
                <div class="alert alert-warning text-center shadow-sm" style="max-width: 600px; margin: 50px auto;">
                    <div class="mb-3">
                        <i class="bi bi-search fa-4x text-warning"></i>
                    </div>
                    <h4 class="alert-heading">الوصفة غير موجودة</h4>
                    <p>لا توجد وصفة طبية بالرقم <strong class="text-danger"><?php echo htmlspecialchars((string)$prescriptionId); ?></strong></p>
                    <hr>
                    <div class="mt-3">
                        <a href="medical_records.php" class="btn btn-primary me-2">
                            <i class="bi bi-arrow-right me-2"></i>الرئيسية
                        </a>
                        <a href="medical_records.php?action=prescriptions" class="btn btn-success">
                            <i class="bi bi-capsule-pill ms-2"></i>عرض جميع الوصفات
                        </a>
                    </div>
                </div>
            </div>
            <?php
            return;
        }
        
        // جلب عناصر الوصفة - نعرض اسم الدواء مباشرة من جدول prescription_items
        $itemsStmt = $pdo->prepare("
            SELECT * FROM prescription_items 
            WHERE prescription_id = ?
            ORDER BY id
        ");
        $itemsStmt->execute([$prescriptionId]);
        $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);
        ?>
        

        <div class="row">
            <div class="col-md-8">
                <div class="role-card card-item mb-4">
                    <div class="card-body">
                        <div class="alert alert-info mb-4">
                            <div class="d-flex align-items-center">
                                <i class="bi bi-person-circle fa-3x ms-3"></i>
                                <div>
                                    <h6 class="mb-1">معلومات المريض</h6>
                                    <div class="row">
                                        <div class="col-md-4">
                                            <strong>الاسم:</strong> <?php echo htmlspecialchars(($prescription['first_name'] ?? '') . ' ' . ($prescription['last_name'] ?? '')); ?>
                                        </div>
                                        <div class="col-md-4">
                                            <strong>رقم المريض:</strong> <?php echo htmlspecialchars($prescription['patient_number'] ?? ''); ?>
                                        </div>
                                        <div class="col-md-4">
                                            <strong>رقم السجل:</strong> <?php echo htmlspecialchars($prescription['record_number'] ?? ''); ?>
                                        </div>
                                        <div class="col-md-4 mt-2">
                                            <strong>الطبيب:</strong> <?php echo htmlspecialchars($prescription['doctor_name'] ?? ''); ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="row mb-4">
                            <div class="col-md-6">
                                <strong>تاريخ الوصفة:</strong>
                                <div><?php echo formatDate($prescription['prescription_date'] ?? ''); ?></div>
                            </div>
                            <div class="col-md-6">
                                <strong>تاريخ الانتهاء:</strong>
                                <div><?php echo formatDate($prescription['expiry_date'] ?? ''); ?></div>
                            </div>
                        </div>

                        <?php if (!empty($prescription['diagnosis'])): ?>
                        <div class="section-title">
                            <i class="bi bi-activity ms-2"></i>
                            التشخيص
                        </div>
                        <div class="mb-4 p-3 bg-light rounded">
                            <?php echo nl2br(htmlspecialchars($prescription['diagnosis'] ?? '')); ?>
                        </div>
                        <?php endif; ?>

                        <div class="section-title">
                            <i class="bi bi-capsule ms-2"></i>
                            الأدوية الموصوفة (<?php echo count($items); ?>)
                        </div>
                        
                        <?php if (empty($items)): ?>
                        <div class="alert alert-warning text-center">
                            <i class="bi bi-exclamation-triangle"></i>
                            لا توجد أدوية مضافة في هذه الوصفة
                        </div>
                        <?php else: ?>
                            <?php foreach ($items as $item): ?>
                            <div class="prescription-item">
                                <div class="d-flex justify-content-between align-items-start">
                                    <div class="flex-grow-1">
                                        <div class="d-flex align-items-center mb-2">
                                            <i class="bi bi-capsule text-primary me-2"></i>
                                            <span class="medication-name fw-bold fs-5">
                                                <?php echo htmlspecialchars($item['medication_name'] ?? 'دواء غير محدد'); ?>
                                            </span>
                                            <span class="system-badge info ms-2"><?php echo htmlspecialchars($item['dosage'] ?? ''); ?></span>
                                        </div>
                                        <div class="row mt-2">
                                            <div class="col-md-6">
                                                <small class="text-muted">
                                                    <i class="bi bi-clock me-1"></i>
                                                    <?php echo htmlspecialchars($item['frequency'] ?? ''); ?>
                                                    <?php if (!empty($item['duration'])): ?>
                                                    - لمدة <?php echo htmlspecialchars($item['duration']); ?>
                                                    <?php endif; ?>
                                                </small>
                                            </div>
                                            <div class="col-md-6">
                                                <small class="text-muted">
                                                    <i class="bi bi-capsule me-1"></i>
                                                    الكمية: <?php echo (int)($item['quantity'] ?? 0); ?>
                                                    <?php if (($item['refills'] ?? 0) > 0): ?>
                                                    | إعادة صرف: <?php echo (int)($item['refills']); ?> مرة
                                                    <?php endif; ?>
                                                </small>
                                            </div>
                                        </div>
                                        <?php if (!empty($item['instructions'])): ?>
                                        <div class="medication-instructions mt-2">
                                            <i class="bi bi-info-circle text-info me-1"></i>
                                            <small><?php echo htmlspecialchars($item['instructions']); ?></small>
                                        </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        <?php endif; ?>

                        <?php if (!empty($prescription['notes'])): ?>
                        <div class="section-title mt-4">
                            <i class="bi bi-chat-dots ms-2"></i>
                            ملاحظات إضافية
                        </div>
                        <div class="mb-4 p-3 bg-light rounded">
                            <?php echo nl2br(htmlspecialchars($prescription['notes'] ?? '')); ?>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div class="col-md-4">
                <div class="role-card card-item mb-4">
                    <div class="card-body">
                        <div class="section-title">
                            <i class="bi bi-info-circle ms-2"></i>
                            معلومات إضافية
                        </div>
                        
                        <div class="mb-2">
                            <strong>الحالة:</strong>
                            <div>
                                <?php
                                $statusBadges = [
                                    'ACTIVE' => 'active',
                                    'COMPLETED' => 'disabled',
                                    'CANCELLED' => 'inactive',
                                    'EXPIRED' => 'pending'
                                ];
                                $statusTexts = [
                                    'ACTIVE' => 'نشطة',
                                    'COMPLETED' => 'مكتملة',
                                    'CANCELLED' => 'ملغية',
                                    'EXPIRED' => 'منتهية'
                                ];
                                $status = $prescription['status'] ?? 'ACTIVE';
                                ?>
                                <span class="system-badge <?php echo $statusBadges[$status] ?? 'disabled'; ?>">
                                    <?php echo $statusTexts[$status] ?? $status; ?>
                                </span>
                            </div>
                        </div>
                        
                        <div class="mb-2">
                            <strong>عدد الأدوية:</strong>
                            <div><?php echo count($items); ?> دواء</div>
                        </div>
                        
                        <div class="mb-2">
                            <strong>طريقة الاستخدام:</strong>
                            <div>
                                <?php
                                $routes = [
                                    'PO' => 'فموي',
                                    'TOP' => 'موضعي',
                                    'IV' => 'وريدي',
                                    'IM' => 'عضلي',
                                    'SC' => 'تحت الجلد',
                                    'PR' => 'شرجي',
                                    'SL' => 'تحت اللسان',
                                    'INH' => 'استنشاق'
                                ];
                                $route = $items[0]['route'] ?? 'PO';
                                echo $routes[$route] ?? $route;
                                ?>
                            </div>
                        </div>
                        
                        <div class="mb-2">
                            <strong>التجديد المسموح:</strong>
                            <div><?php echo (int)($prescription['refills_allowed'] ?? 0); ?> مرة</div>
                        </div>
                        
                        <div class="mb-2">
                            <strong>التجديد المستخدم:</strong>
                            <div><?php echo (int)($prescription['refills_used'] ?? 0); ?> مرة</div>
                        </div>
                        
                        <div class="mb-2">
                            <strong>تاريخ الإنشاء:</strong>
                            <div><?php echo formatDateTime($prescription['created_at'] ?? ''); ?></div>
                        </div>
                        
                        <?php if (($prescription['updated_at'] ?? '') != ($prescription['created_at'] ?? '')): ?>
                        <div class="mb-2">
                            <strong>آخر تحديث:</strong>
                            <div><?php echo formatDateTime($prescription['updated_at'] ?? ''); ?></div>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
                
                <div class="role-card card-item">
                    <div class="card-body">
                        <div class="section-title">
                            <i class="bi bi-printer ms-2"></i>
                            إجراءات
                        </div>
                        <div class="d-grid gap-2">
                            <button onclick="window.print()" class="btn btn-secondary">
                                <i class="bi bi-printer ms-2"></i>طباعة الوصفة
                            </button>
                            <a href="medical_records.php?action=add_prescription&id=<?php echo $prescription['medical_record_id'] ?? 0; ?>" class="btn btn-success">
                                <i class="bi bi-plus-circle ms-2"></i>وصفة جديدة
                            </a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        

        <?php
    } catch (PDOException $e) {
        error_log("Error in showPrescriptionDetails: " . $e->getMessage());
        ?>
        <div class="container mt-5">
            <div class="alert alert-danger text-center" style="max-width: 500px; margin: 0 auto;">
                <i class="bi bi-database fa-3x mb-3"></i>
                <h4 class="alert-heading">خطأ في قاعدة البيانات</h4>
                <p>حدث خطأ أثناء جلب بيانات الوصفة</p>
                <hr>
                <a href="medical_records.php" class="btn btn-primary">
                    <i class="bi bi-arrow-right me-2"></i>العودة إلى القائمة
                </a>
            </div>
        </div>
        <?php
    }
}

function showPrescriptionsList($pdo) {
    $search = $_GET['search'] ?? '';
    $patient = isset($_GET['patient']) ? (int)$_GET['patient'] : 0;
    $status = $_GET['status'] ?? '';
    $dateFrom = $_GET['date_from'] ?? '';
    $dateTo = $_GET['date_to'] ?? '';
    
    $whereConditions = ["1=1"];
    $params = [];
    
    if (!empty($search)) {
        $whereConditions[] = "(p.prescription_number LIKE :search OR pat.first_name LIKE :search OR pat.last_name LIKE :search OR pat.patient_number LIKE :search)";
        $params[':search'] = "%$search%";
    }
    
    if (!empty($patient)) {
        $whereConditions[] = "p.patient_id = :patient";
        $params[':patient'] = $patient;
    }
    
    if (!empty($status)) {
        $whereConditions[] = "p.status = :status";
        $params[':status'] = $status;
    }
    
    if (!empty($dateFrom)) {
        $whereConditions[] = "p.prescription_date >= :date_from";
        $params[':date_from'] = $dateFrom;
    }
    
    if (!empty($dateTo)) {
        $whereConditions[] = "p.prescription_date <= :date_to";
        $params[':date_to'] = $dateTo;
    }
    
    $whereClause = implode(' AND ', $whereConditions);
    
    $sql = "
        SELECT p.*, 
               pat.first_name, pat.last_name, pat.patient_number,
               CONCAT(d.first_name, ' ', d.last_name) as doctor_name,
               (SELECT COUNT(*) FROM prescription_items WHERE prescription_id = p.id) as items_count
        FROM prescriptions p
        LEFT JOIN patients pat ON p.patient_id = pat.id
        LEFT JOIN employees d ON p.doctor_id = d.id
        WHERE $whereClause
        ORDER BY p.prescription_date DESC, p.id DESC
    ";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $prescriptions = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $patientsStmt = $pdo->query("SELECT id, first_name, last_name, patient_number FROM patients ORDER BY first_name, last_name");
    $patients = $patientsStmt->fetchAll(PDO::FETCH_ASSOC);
    ?>
    

    <!-- البحث والتصفية -->
    <div class="form-card mb-4">
        <div class="card-item-body">
            <form method="GET" action="?" class="row g-3">
                <input type="hidden" name="action" value="prescriptions">
                <div class="col-md-3">
                    <div class="search-box">
                        <input type="text" class="form-control" name="search" placeholder="بحث برقم الوصفة أو اسم المريض..." value="<?php echo htmlspecialchars($search); ?>">
                        <i class="bi bi-search search-icon"></i>
                    </div>
                </div>
                <div class="col-md-2">
                    <select class="form-select" name="patient">
                        <option value="">جميع المرضى</option>
                        <?php foreach ($patients as $pat): ?>
                        <option value="<?php echo $pat['id']; ?>" <?php echo $patient == $pat['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($pat['first_name'] . ' ' . $pat['last_name']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <select class="form-select" name="status">
                        <option value="">جميع الحالات</option>
                        <option value="ACTIVE" <?php echo $status === 'ACTIVE' ? 'selected' : ''; ?>>نشطة</option>
                        <option value="COMPLETED" <?php echo $status === 'COMPLETED' ? 'selected' : ''; ?>>مكتملة</option>
                        <option value="CANCELLED" <?php echo $status === 'CANCELLED' ? 'selected' : ''; ?>>ملغية</option>
                        <option value="EXPIRED" <?php echo $status === 'EXPIRED' ? 'selected' : ''; ?>>منتهية</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <input type="date" class="form-control" name="date_from" placeholder="من تاريخ" value="<?php echo $dateFrom; ?>">
                </div>
                <div class="col-md-2">
                    <input type="date" class="form-control" name="date_to" placeholder="إلى تاريخ" value="<?php echo $dateTo; ?>">
                </div>
                <div class="col-md-1">
                    <button type="submit" class="btn btn-outline-primary w-100">
                        <i class="bi bi-funnel"></i>
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- جدول الوصفات -->
    <div class="card">
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-hover">
                    <thead class="table-light">
                        <tr>
                            <th>رقم الوصفة</th>
                            <th>المريض</th>
                            <th>الطبيب</th>
                            <th>التاريخ</th>
                            <th>عدد الأدوية</th>
                            <th>الحالة</th>
                            <th>الإجراءات</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($prescriptions)): ?>
                        <tr>
                            <td colspan="7" class="text-center text-muted py-4">
                                <i class="bi bi-capsule-pill fa-3x mb-3"></i><br>
                                لا توجد وصفات طبية
                            </td>
                        </tr>
                        <?php else: ?>
                            <?php foreach ($prescriptions as $presc): ?>
                            <tr>
                                <td>
                                    <strong><?php echo htmlspecialchars($presc['prescription_number']); ?></strong>
                                </td>
                                <td>
                                    <?php echo htmlspecialchars($presc['first_name'] . ' ' . $presc['last_name']); ?>
                                    <br><small class="text-muted"><?php echo htmlspecialchars($presc['patient_number']); ?></small>
                                </td>
                                <td><?php echo htmlspecialchars($presc['doctor_name']); ?></td>
                                <td><?php echo formatDate($presc['prescription_date']); ?></td>
                                <td>
                                    <span class="system-badge info"><?php echo $presc['items_count']; ?> دواء</span>
                                </td>
                                <td>
                                    <?php
                                    $statusBadges = [
                                        'ACTIVE' => 'active',
                                        'COMPLETED' => 'disabled',
                                        'CANCELLED' => 'inactive',
                                        'EXPIRED' => 'pending'
                                    ];
                                    $statusTexts = [
                                        'ACTIVE' => 'نشطة',
                                        'COMPLETED' => 'مكتملة',
                                        'CANCELLED' => 'ملغية',
                                        'EXPIRED' => 'منتهية'
                                    ];
                                    ?>
                                    <span class="system-badge <?php echo $statusBadges[$presc['status']] ?? 'disabled'; ?>">
                                        <?php echo $statusTexts[$presc['status']] ?? $presc['status']; ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="role-actions card-item-footer">
                                        <a href="medical_records.php?action=view_prescription&id=<?php echo $presc['id']; ?>" 
                                           class="action-btn card-action btn-view" title="عرض">
                                            <i class="bi bi-eye"></i>
                                        </a>
                                        <?php if (hasPermission('prescriptions', 'allow_edit')): ?>
                                        <a href="medical_records.php?action=edit_prescription&id=<?php echo $presc['id']; ?>" 
                                           class="action-btn card-action btn-edit" title="تعديل">
                                            <i class="bi bi-pencil"></i>
                                        </a>
                                        <?php endif; ?>
                                        <a href="medical_records.php?action=view&id=<?php echo $presc['medical_record_id']; ?>" 
                                           class="action-btn card-action btn-info" title="السجل الطبي">
                                            <i class="bi bi-file-earmark-medical"></i>
                                        </a>
                                        <button onclick="window.print()" class="action-btn card-action btn-print" title="طباعة">
                                            <i class="bi bi-printer"></i>
                                        </button>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php
}

include '../../includes/footer.php';
?>