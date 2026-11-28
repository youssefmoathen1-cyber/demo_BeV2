<?php

ini_set('upload_max_filesize', '100M');
ini_set('post_max_size', '110M');
ini_set('max_execution_time', '300');
ini_set('max_input_time', '300');

// pages/patients/process_upload.php
require_once '../../../config/config.php';

// تمكين تسجيل الأخطاء فقط (معطل العرض للإنتاج)
error_reporting(E_ALL);
ini_set('display_errors', 0);

// التحقق من الصلاحية
if (!hasPermission('patients', 'allow_edit')) {
    $_SESSION['message'] = [
        'type' => 'error',
        'text' => 'ليس لديك صلاحية لرفع الملفات'
    ];
    header('Location: ../patients.php');
    exit;
}

// التحقق من CSRF token
if (!isset($_POST['csrf_token']) || !verifyCSRFToken($_POST['csrf_token'])) {
    $_SESSION['message'] = [
        'type' => 'error',
        'text' => 'رمز التحقق غير صالح، يرجى تحديث الصفحة والمحاولة مرة أخرى'
    ];
    $patientId = isset($_POST['patient_id']) ? intval($_POST['patient_id']) : 0;
    header('Location: ../patients.php?action=view&id=' . $patientId . '&tab=files');
    exit;
}

// الحصول على معرف المريض
$patientId = isset($_POST['patient_id']) ? intval($_POST['patient_id']) : 0;
$description = isset($_POST['description']) ? trim($_POST['description']) : '';

if (!$patientId) {
    $_SESSION['message'] = [
        'type' => 'error',
        'text' => 'معرف المريض غير صالح'
    ];
    header('Location: ../patients.php');
    exit;
}

// التحقق من وجود ملف مرفوع
if (!isset($_FILES['patient_file'])) {
    $_SESSION['message'] = [
        'type' => 'error',
        'text' => 'لم يتم اختيار أي ملف'
    ];
    header('Location: ../patients.php?action=view&id=' . $patientId . '&tab=files');
    exit;
}

$file = $_FILES['patient_file'];

// التحقق من أخطاء رفع الملف
if ($file['error'] !== UPLOAD_ERR_OK) {
    $errorMessages = [
        UPLOAD_ERR_INI_SIZE => 'حجم الملف أكبر من الحد المسموح في إعدادات PHP',
        UPLOAD_ERR_FORM_SIZE => 'حجم الملف أكبر من الحد المسموح في النموذج',
        UPLOAD_ERR_PARTIAL => 'تم رفع الملف جزئياً',
        UPLOAD_ERR_NO_FILE => 'لم يتم رفع أي ملف',
        UPLOAD_ERR_NO_TMP_DIR => 'مجلد مؤقت غير موجود',
        UPLOAD_ERR_CANT_WRITE => 'فشل في كتابة الملف على القرص',
        UPLOAD_ERR_EXTENSION => 'تم إيقاف رفع الملف بواسطة إضافة PHP'
    ];
    
    $errorMsg = isset($errorMessages[$file['error']]) ? $errorMessages[$file['error']] : 'خطأ غير معروف';
    $_SESSION['message'] = [
        'type' => 'error',
        'text' => 'فشل في رفع الملف: ' . $errorMsg
    ];
    header('Location: ../patients.php?action=view&id=' . $patientId . '&tab=files');
    exit;
}

// الحصول على معلومات المريض
$stmt = $pdo->prepare("SELECT patient_number, first_name, father_name, last_name FROM patients WHERE id = ?");
$stmt->execute([$patientId]);
$patient = $stmt->fetch();

if (!$patient) {
    $_SESSION['message'] = [
        'type' => 'error',
        'text' => 'المريض غير موجود'
    ];
    header('Location: ../patients.php');
    exit;
}

// معلومات الملف
$originalName = $file['name'];
$fileTmpPath = $file['tmp_name'];
$fileSize = $file['size'];
$fileExtension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

// التحقق من وجود الملف المؤقت
if (!file_exists($fileTmpPath)) {
    $_SESSION['message'] = [
        'type' => 'error',
        'text' => 'الملف المؤقت غير موجود'
    ];
    header('Location: ../patients.php?action=view&id=' . $patientId . '&tab=files');
    exit;
}

// التحقق من الامتداد
$allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'txt', 'zip', 'rar', '7z', 'dcm', 'dicom'];
if (!in_array($fileExtension, $allowedExtensions)) {
    $_SESSION['message'] = [
        'type' => 'error',
        'text' => 'نوع الملف غير مسموح. الامتدادات المسموحة: ' . implode(', ', $allowedExtensions)
    ];
    header('Location: ../patients.php?action=view&id=' . $patientId . '&tab=files');
    exit;
}

// التحقق من حجم الملف (100 MB)
$maxFileSize = 100 * 1024 * 1024;
if ($fileSize > $maxFileSize) {
    $_SESSION['message'] = [
        'type' => 'error',
        'text' => 'حجم الملف يتجاوز الحد المسموح (100 ميجابايت). حجم الملف: ' . round($fileSize / 1024 / 1024, 2) . ' MB'
    ];
    header('Location: ../patients.php?action=view&id=' . $patientId . '&tab=files');
    exit;
}

// إعداد مسار التخزين - داخل مجلد المشروع
$uploadBaseDir = APP_ROOT . '/uploads/files/';
$patientDir = $uploadBaseDir . $patientId . '/';

// إنشاء المجلدات إذا لم تكن موجودة
if (!file_exists($uploadBaseDir)) {
    if (!mkdir($uploadBaseDir, 0777, true)) {
        $_SESSION['message'] = [
            'type' => 'error',
            'text' => 'فشل في إنشاء مجلد الرفع الرئيسي: ' . $uploadBaseDir
        ];
        header('Location: ../patients.php?action=view&id=' . $patientId . '&tab=files');
        exit;
    }
}

if (!file_exists($patientDir)) {
    if (!mkdir($patientDir, 0777, true)) {
        $_SESSION['message'] = [
            'type' => 'error',
            'text' => 'فشل في إنشاء مجلد المريض: ' . $patientDir
        ];
        header('Location: ../patients.php?action=view&id=' . $patientId . '&tab=files');
        exit;
    }
}

// إنشاء اسم الملف الجديد
$timestamp = date('Y-m-d_H-i-s');
$storedName = 'PAT_' . $patientId . '_' . $timestamp . '.' . $fileExtension;
$destination = $patientDir . $storedName;
$relativePath = 'uploads/files/' . $patientId . '/' . $storedName;

// تحديد نوع MIME
$finfo = finfo_open(FILEINFO_MIME_TYPE);
$fileMimeType = finfo_file($finfo, $fileTmpPath);
if (PHP_VERSION_ID < 80500) {
    finfo_close($finfo);
}

// التحقق من MIME مقابل الامتداد
$mimeMap = [
    'jpg' => ['image/jpeg'],
    'jpeg' => ['image/jpeg'],
    'png' => ['image/png'],
    'gif' => ['image/gif'],
    'pdf' => ['application/pdf'],
    'doc' => ['application/msword'],
    'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
    'xls' => ['application/vnd.ms-excel'],
    'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
    'txt' => ['text/plain'],
    'zip' => ['application/zip'],
    'rar' => ['application/vnd.rar'],
    '7z' => ['application/x-7z-compressed'],
    'dcm' => ['application/dicom'],
    'dicom' => ['application/dicom'],
];

if (isset($mimeMap[$fileExtension]) && !in_array($fileMimeType, $mimeMap[$fileExtension])) {
    if (file_exists($destination)) {
        unlink($destination);
    }
    $_SESSION['message'] = [
        'type' => 'error',
        'text' => 'نوع الملف الفعلي لا يتطابق مع الامتداد المصرح به'
    ];
    header('Location: ../patients.php?action=view&id=' . $patientId . '&tab=files');
    exit;
}

// نسخ الملف
if (move_uploaded_file($fileTmpPath, $destination)) {
    chmod($destination, 0644);
    try {
        // حفظ في قاعدة البيانات
        $stmt = $pdo->prepare("
            INSERT INTO patient_files 
            (patient_id, original_name, stored_name, file_path, file_size, file_type, mime_type, description, upload_date, created_by, uploaded_by, deleted_by) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?)
        ");
        
        $result = $stmt->execute([
            $patientId,
            $originalName,
            $storedName,
            $relativePath,
            $fileSize,
            $fileExtension,
            $fileMimeType,
            $description,
            $_SESSION['user_id'],
            $_SESSION['user_id'],
            0
        ]);
        
        if ($result) {
            $_SESSION['message'] = [
                'type' => 'success',
                'text' => 'تم رفع الملف بنجاح'
            ];

            // إرسال رسالة في المحادثة الداخلية للأطباء المرتبطين بالمريض
            $patientFullName = $patient['first_name'] . ' ' . ($patient['father_name'] ?? '') . ' ' . $patient['last_name'];
            $docStmt = $pdo->prepare("SELECT DISTINCT e.id as employee_id FROM appointments a JOIN employees e ON a.doctor_id = e.id WHERE a.patient_id = ? AND a.deleted_at IS NULL");
            $docStmt->execute([$patientId]);
            $doctors = $docStmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($doctors as $doc) {
                $userIds = getUsersByEmployeeId($pdo, $doc['employee_id']);
                foreach ($userIds as $doctorUserId) {
                    $msg = "ملف جديد من مريض\nالمريض: {$patientFullName}\nالمحتوى: {$originalName}\n\nرابط الملف: {$relativePath}";
                    notifyDoctor($pdo, $_SESSION['user_id'], $doctorUserId, 'ملف جديد من مريض', $msg);
                }
            }
        } else {
            // حذف الملف إذا فشلت قاعدة البيانات
            if (file_exists($destination)) {
                unlink($destination);
            }
            $_SESSION['message'] = [
                'type' => 'error',
                'text' => 'فشل في حفظ بيانات الملف في قاعدة البيانات'
            ];
        }
    } catch (Exception $e) {
        if (file_exists($destination)) {
            unlink($destination);
        }
        error_log("process_upload: patient_files insert failed (patient=$patientId): " . $e->getMessage());
        $_SESSION['message'] = [
            'type' => 'error',
            'text' => 'حدث خطأ في قاعدة البيانات: ' . $e->getMessage()
        ];
    }
} else {
    $_SESSION['message'] = [
        'type' => 'error',
        'text' => 'فشل في نقل الملف إلى المجلد المحدد. تأكد من صلاحيات الكتابة للمجلد: ' . $patientDir
    ];
}

// العودة إلى صفحة المريض
header('Location: ../patients.php?action=view&id=' . $patientId . '&tab=files');
exit;
?>
