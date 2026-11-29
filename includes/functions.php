<?php
// includes/functions.php

/**
 * الملف: includes/functions.php
 * الوصف: دوال مساعدة عامة للنظام
 */

// منع الوصول المباشر
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

/**
 * دالة مساعدة لجلب بيانات الإشعارات للمستخدم
 */
if (!function_exists('getUserNotificationData')) {
    function getUserNotificationData($user_id, $pdo) {
        $notifications = [];
        $unread_count = 0;

        if (!$user_id) {
            return ['notifications' => $notifications, 'unread_count' => $unread_count];
        }

        // استخدام التخزين المؤقت (60 ثانية) — البولينج يغطي التحديث الأسرع
        $cacheKey = 'notifications_' . $user_id;
        $cached = QueryCache::get($cacheKey, 60);
        if ($cached !== null) return $cached;

        try {
            // استعلام مبسط وأسرع للمحادثات ذات الرسائل غير المقروءة
            $stmt = $pdo->prepare("
                SELECT c.id, c.title,
                       MAX(m.content) as content, MAX(m.created_at) as created_at,
                       MAX(m.sender_id) as sender_id,
                       MAX(sender.username) as sender_name
                FROM conversations c
                JOIN conversation_participants cp ON c.id = cp.conversation_id AND cp.user_id = ? AND cp.left_at IS NULL
                JOIN messages m ON m.conversation_id = c.id
                LEFT JOIN message_reads mr ON mr.message_id = m.id AND mr.user_id = ?
                LEFT JOIN users sender ON m.sender_id = sender.id
                WHERE c.status = 'active' AND m.is_deleted = 0
                  AND m.sender_id != ? AND mr.id IS NULL
                GROUP BY c.id, c.title
                ORDER BY created_at DESC
                LIMIT 10
            ");
            $stmt->execute([$user_id, $user_id, $user_id]);
            $convs = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($convs as $c) {
                $notifications[] = [
                    'id' => $c['id'],
                    'title' => $c['title'] ?? 'رسالة جديدة',
                    'message' => $c['content'] ? strip_tags(mb_substr($c['content'], 0, 80)) : 'رسالة جديدة',
                    'sender_name' => $c['sender_name'] ?? '',
                    'created_at' => $c['created_at'],
                    'is_read' => 0,
                    'conv_id' => $c['id']
                ];
            }

            // استعلام مبسط لعدد الإشعارات غير المقروءة
            $count_stmt = $pdo->prepare("
                SELECT COUNT(*) as count
                FROM messages m
                JOIN conversation_participants cp ON m.conversation_id = cp.conversation_id AND cp.user_id = ? AND cp.left_at IS NULL
                LEFT JOIN message_reads mr ON mr.message_id = m.id AND mr.user_id = ?
                WHERE m.sender_id != ? AND mr.id IS NULL AND m.is_deleted = 0
            ");
            $count_stmt->execute([$user_id, $user_id, $user_id]);
            $unread_count = (int)($count_stmt->fetch(PDO::FETCH_ASSOC)['count'] ?? 0);

        } catch (Exception $e) {
            error_log("خطأ في جلب الإشعارات: " . $e->getMessage());
        }

        $result = ['notifications' => $notifications, 'unread_count' => $unread_count];
        QueryCache::set($cacheKey, $result, 60);
        return $result;
    }
}

/**
 * دالة مساعدة لحساب الوقت المنقضي (منذ متى)
 */
if (!function_exists('time_ago')) {
    function time_ago($datetime) {
        if (!$datetime) return '';
        
        $time = strtotime($datetime);
        $now = time();
        $diff = $now - $time;
        
        if ($diff < 60) {
            return 'الآن';
        } elseif ($diff < 3600) {
            $mins = floor($diff / 60);
            return "منذ $mins دقيقة" . ($mins > 1 ? '' : '');
        } elseif ($diff < 86400) {
            $hours = floor($diff / 3600);
            return "منذ $hours ساعة" . ($hours > 1 ? '' : '');
        } elseif ($diff < 2592000) {
            $days = floor($diff / 86400);
            return "منذ $days يوم" . ($days > 1 ? '' : '');
        } else {
            return date('Y/m/d', $time);
        }
    }
}

/**
 * دالة لعرض رسائل الجلسة
 */
if (!function_exists('displaySessionMessages')) {
    function displaySessionMessages() {
        $output = '';
        if (isset($_SESSION['success'])) {
            $output .= '<div class="alert alert-success alert-dismissible fade show" role="alert">';
            $output .= '<i class="fas fa-check-circle me-2"></i>';
            $output .= $_SESSION['success'];
            $output .= '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>';
            $output .= '</div>';
            unset($_SESSION['success']);
        }
        if (isset($_SESSION['error'])) {
            $output .= '<div class="alert alert-danger alert-dismissible fade show" role="alert">';
            $output .= '<i class="fas fa-exclamation-circle me-2"></i>';
            $output .= $_SESSION['error'];
            $output .= '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>';
            $output .= '</div>';
            unset($_SESSION['error']);
        }
        if (isset($_SESSION['warning'])) {
            $output .= '<div class="alert alert-warning alert-dismissible fade show" role="alert">';
            $output .= '<i class="fas fa-exclamation-triangle me-2"></i>';
            $output .= $_SESSION['warning'];
            $output .= '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>';
            $output .= '</div>';
            unset($_SESSION['warning']);
        }
        if (isset($_SESSION['info'])) {
            $output .= '<div class="alert alert-info alert-dismissible fade show" role="alert">';
            $output .= '<i class="fas fa-info-circle me-2"></i>';
            $output .= $_SESSION['info'];
            $output .= '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>';
            $output .= '</div>';
            unset($_SESSION['info']);
        }
        return $output;
    }
}

/**
 * دالة لتسجيل الدخول الآمن
 */
if (!function_exists('loginUser')) {
    function loginUser($user_id, $username, $role_id, $role_key, $role_name_ar = '') {
        session_regenerate_id(true);
        
        $_SESSION['user_id'] = $user_id;
        $_SESSION['username'] = $username;
        $_SESSION['role_id'] = $role_id;
        $_SESSION['role_key'] = $role_key;
        $_SESSION['role_name_ar'] = $role_name_ar;
        $_SESSION['login_time'] = time();
        $_SESSION['ip_address'] = $_SERVER['REMOTE_ADDR'];
        $_SESSION['user_agent'] = $_SERVER['HTTP_USER_AGENT'];
    }
}

/**
 * تنسيق التاريخ بالعربية - معرفة في helpers.php
 */
if (!function_exists('formatDateArabic')) {
    function formatDateArabic($date, $format = 'Y-m-d') { return formatDateAr($date, $format); }
}

/**
 * دالة لتنسيق الأرقام بالعربية
 */
if (!function_exists('formatNumberArabic')) {
    function formatNumberArabic($number) {
        $arabic_numbers = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
        $english_numbers = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];
        
        return str_replace($english_numbers, $arabic_numbers, (string)$number);
    }
}

/**
 * تنسيق العملة - معرفة في helpers.php
 */
if (!function_exists('formatMoney')) {
    function formatMoney($amount, $currency = 'USD') { return formatCurrency($amount, $currency); }
}

/**
 * دالة لتوليد رقم فريد
 */
if (!function_exists('generateUniqueNumber')) {
    function generateUniqueNumber($prefix = '') {
        return $prefix . date('Ymd') . '-' . strtoupper(uniqid());
    }
}

/**
 * التحقق من البريد الإلكتروني - معرفة في helpers.php
 */





/**
 * التحقق من رقم الهاتف - معرفة في helpers.php
 */





/**
 * دالة للتحقق من صلاحية الجلسة
 */
if (!function_exists('validateSession')) {
    function validateSession() {
        if (!isset($_SESSION['user_id'])) {
            return false;
        }
        
        if (isset($_SESSION['ip_address']) && $_SESSION['ip_address'] !== $_SERVER['REMOTE_ADDR']) {
            return false;
        }
        
        if (isset($_SESSION['user_agent']) && $_SESSION['user_agent'] !== $_SERVER['HTTP_USER_AGENT']) {
            return false;
        }
        
        if (isset($_SESSION['login_time']) && (time() - $_SESSION['login_time'] > 8 * 3600)) {
            return false;
        }
        
        return true;
    }
}

/**
 * تسجيل الخروج - معرفة في helpers.php
 */





/**
 * دالة لإنشاء خيارات القائمة المنسدلة
 */
if (!function_exists('generateSelectOptions')) {
    function generateSelectOptions($items, $selected = null, $valueField = 'id', $textField = 'name') {
        $html = '';
        foreach ($items as $item) {
            $value = is_array($item) ? $item[$valueField] : $item->$valueField;
            $text = is_array($item) ? $item[$textField] : $item->$textField;
            $selectedAttr = ($value == $selected) ? 'selected' : '';
            $html .= "<option value=\"" . htmlspecialchars($value) . "\" $selectedAttr>" . htmlspecialchars($text) . "</option>";
        }
        return $html;
    }
}

/**
 * توليد رمز عشوائي - معرفة في helpers.php
 */







/**
 * تصدير CSV - معرفة في helpers.php
 */





/**
 * دالة لتحميل ملف
 */
if (!function_exists('uploadFile')) {
    function uploadFile($file, $target_dir = null, $allowed_types = [], $max_size = 5242880) {
        $result = [
            'success' => false,
            'message' => '',
            'file_path' => '',
            'file_name' => ''
        ];
        
        if ($file['error'] !== UPLOAD_ERR_OK) {
            $result['message'] = 'حدث خطأ في رفع الملف';
            return $result;
        }
        
        if ($file['size'] > $max_size) {
            $result['message'] = 'حجم الملف كبير جداً';
            return $result;
        }
        
        $file_extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

        // Default safe upload directory outside webroot
        if (empty($target_dir)) {
            $target_dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'secure_storage' . DIRECTORY_SEPARATOR . 'uploads';
        }

        // Prevent path traversal
        $target_dir = realpath($target_dir) ?: $target_dir;

        // Ensure directory exists with safe permissions
        if (!is_dir($target_dir)) {
            @mkdir($target_dir, 0755, true);
        }

        // Validate extension and MIME type
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $finfo ? finfo_file($finfo, $file['tmp_name']) : '';
        if ($finfo) finfo_close($finfo);

        $allowed_mime = [
            'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif',
            'pdf' => 'application/pdf', 'webm' => 'video/webm', 'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'xls' => 'application/vnd.ms-excel'
        ];

        if (!empty($allowed_types) && !in_array($file_extension, $allowed_types)) {
            $result['message'] = 'نوع الملف غير مسموح';
            return $result;
        }

        if (!empty($allowed_types) && isset($allowed_mime[$file_extension]) && $mime !== '' && $mime !== $allowed_mime[$file_extension]) {
            $result['message'] = 'تطابق نوع الملف غير صحيح';
            return $result;
        }

        // Randomize filename
        try {
            $random = bin2hex(random_bytes(12));
        } catch (Exception $e) {
            $random = uniqid();
        }
        $new_filename = $random . '_' . time() . '.' . $file_extension;
        $target_file = rtrim($target_dir, '\\/') . DIRECTORY_SEPARATOR . $new_filename;

        if (move_uploaded_file($file['tmp_name'], $target_file)) {
            @chmod($target_file, 0640);
            $result['success'] = true;
            $result['message'] = 'تم رفع الملف بنجاح';
            $result['file_path'] = $target_file;
            $result['file_name'] = $new_filename;
        } else {
            $result['message'] = 'حدث خطأ في حفظ الملف';
        }
        
        return $result;
    }
}

if (!function_exists('validateUploadedFile')) {
    /**
     * تحقق أمني موحّد من ملف مرفوع:
     *  - الامتداد ضمن قائمة بيضاء
     *  - الحجم ضمن الحد
     *  - منع الامتدادات التنفيذية/المزدوجة
     *  - تطابق MIME الفعلي مع الامتداد
     * يعيد: ['ok'=>bool, 'ext'=>string, 'error'=>string]
     */
    function validateUploadedFile($file, array $allowedExt, $maxSize = 20971520) {
        $res = ['ok' => false, 'ext' => '', 'error' => ''];

        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $res['error'] = 'خطأ في رفع الملف';
            return $res;
        }
        if (!is_uploaded_file($file['tmp_name'])) {
            $res['error'] = 'ملف غير صالح';
            return $res;
        }
        if (($file['size'] ?? 0) > $maxSize) {
            $res['error'] = 'حجم الملف يتجاوز الحد المسموح (' . round($maxSize / 1048576) . ' MB)';
            return $res;
        }

        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        $allowedExt = array_map('strtolower', $allowedExt);
        if ($ext === '' || !in_array($ext, $allowedExt, true)) {
            $res['error'] = 'نوع الملف غير مسموح. المسموح: ' . implode(', ', $allowedExt);
            return $res;
        }

        // منع أي امتداد تنفيذي حتى لو كان امتداداً مزدوجاً (مثل file.php.jpg)
        $blocked = ['php', 'php3', 'php4', 'php5', 'php7', 'phtml', 'phar', 'pht',
                    'cgi', 'pl', 'py', 'asp', 'aspx', 'jsp', 'sh', 'exe', 'bat', 'cmd', 'htaccess'];
        $nameLower = strtolower($file['name']);
        foreach ($blocked as $b) {
            if (strpos($nameLower, '.' . $b) !== false) {
                $res['error'] = 'اسم ملف غير آمن';
                return $res;
            }
        }

        // تطابق MIME الفعلي مع الامتداد
        $mimeMap = [
            'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'png' => ['image/png'],
            'gif' => ['image/gif'], 'webp' => ['image/webp'],
            'pdf' => ['application/pdf'],
            'doc' => ['application/msword'],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
            'xls' => ['application/vnd.ms-excel'],
            'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
            'txt' => ['text/plain'],
            'zip' => ['application/zip'],
            'rar' => ['application/vnd.rar', 'application/x-rar-compressed', 'application/octet-stream'],
            '7z' => ['application/x-7z-compressed'],
            'webm' => ['video/webm', 'audio/webm'], 'ogg' => ['audio/ogg', 'video/ogg'],
            'mp3' => ['audio/mpeg'], 'm4a' => ['audio/mp4', 'audio/x-m4a'],
            'wav' => ['audio/wav', 'audio/x-wav'],
            'dcm' => ['application/dicom'], 'dicom' => ['application/dicom'],
        ];
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime = $finfo ? finfo_file($finfo, $file['tmp_name']) : '';
            if ($finfo && PHP_VERSION_ID < 80500) {
                finfo_close($finfo);
            }
            if (isset($mimeMap[$ext]) && $mime !== '' && !in_array($mime, $mimeMap[$ext], true)) {
                $res['error'] = 'نوع الملف الفعلي لا يطابق الامتداد';
                return $res;
            }
        }

        $res['ok'] = true;
        $res['ext'] = $ext;
        return $res;
    }
}

/**
 * دوال مساعدة للطلبات
 */
if (!function_exists('post')) {
    function post($key, $default = null) {
        return $_POST[$key] ?? $default;
    }
}

if (!function_exists('get')) {
    function get($key, $default = null) {
        return $_GET[$key] ?? $default;
    }
}

if (!function_exists('session')) {
    function session($key, $default = null) {
        return $_SESSION[$key] ?? $default;
    }
}

if (!function_exists('redirect')) {
    function redirect($url) {
        if (!headers_sent()) {
            header('Location: ' . $url);
            exit;
        } else {
            echo '<script>window.location.href="' . $url . '";</script>';
            exit;
        }
    }
}

/**
 * التحقق من CSRF - معرفة في helpers.php
 */
if (!function_exists('validateCSRFToken')) {
    function validateCSRFToken($token) {
        return verifyCSRFToken($token);
    }
}

/**
 * دوال JSON - jsonResponse معرفة في helpers.php
 */
if (!function_exists('jsonSuccess')) {
    function jsonSuccess($data = null, $message = 'تمت العملية بنجاح') {
        jsonResponse([
            'success' => true,
            'message' => $message,
            'data' => $data
        ]);
    }
}

if (!function_exists('jsonError')) {
    function jsonError($message = 'حدث خطأ', $status_code = 400) {
        jsonResponse([
            'success' => false,
            'message' => $message
        ], $status_code);
    }
}

/**
 * إرسال رسالة نظام لطبيب عبر المحادثات
 * @param PDO $pdo
 * @param int $doctorUserId معرف المستخدم (الطبيب)
 * @param string $subject عنوان/موضوع الإشعار
 * @param string $content نص الرسالة
 * @return bool
 */
if (!function_exists('notifyDoctor')) {
    function notifyDoctor($pdo, $senderUserId, $doctorUserId, $subject, $content) {
        try {
            // البحث عن محادثة مباشرة موجودة بين المرسل والطبيب
            $stmt = $pdo->prepare("
                SELECT c.id FROM conversations c
                INNER JOIN conversation_participants cp1 ON c.id = cp1.conversation_id AND cp1.user_id = ? AND cp1.left_at IS NULL
                INNER JOIN conversation_participants cp2 ON c.id = cp2.conversation_id AND cp2.user_id = ? AND cp2.left_at IS NULL
                WHERE c.type = 'direct' AND c.status = 'active'
                ORDER BY c.id DESC LIMIT 1
            ");
            $stmt->execute([$senderUserId, $doctorUserId]);
            $conv = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($conv) {
                $convId = $conv['id'];
            } else {
                // إنشاء محادثة مباشرة جديدة
                $stmt = $pdo->prepare("INSERT INTO conversations (type, created_by) VALUES ('direct', ?)");
                $stmt->execute([$senderUserId]);
                $convId = $pdo->lastInsertId();
                
                // إضافة المشاركين
                $stmt = $pdo->prepare("INSERT INTO conversation_participants (conversation_id, user_id) VALUES (?, ?)");
                $stmt->execute([$convId, $senderUserId]);
                $stmt->execute([$convId, $doctorUserId]);
            }
            
            // إرسال رسالة نصية عادية من بوت النظام
            $fullMessage = "$subject\n$content";
            $stmt = $pdo->prepare("INSERT INTO messages (conversation_id, sender_id, type, content, status, created_at) VALUES (?, ?, 'text', ?, 'sent', NOW())");
            $stmt->execute([$convId, 22, $fullMessage]);
            
            // تحديث وقت المحادثة
            $pdo->prepare("UPDATE conversations SET updated_at = NOW() WHERE id = ?")->execute([$convId]);
            
            // إرسال إشعار تليجرام للطبيب
            try {
                $stmt = $pdo->prepare("
                    SELECT e.telegram_chat_id 
                    FROM users u 
                    JOIN employees e ON u.employee_id = e.id 
                    WHERE u.id = ? AND e.telegram_chat_id IS NOT NULL AND e.telegram_chat_id != ''
                ");
                $stmt->execute([$doctorUserId]);
                $emp = $stmt->fetch(PDO::FETCH_ASSOC);
                
                if ($emp && !empty($emp['telegram_chat_id']) && class_exists('TelegramNotifier')) {
                    $telegram = new TelegramNotifier($pdo);
                    $tgMsg = "<b>📨 {$subject}</b>\n\n{$content}";
                    $telegram->sendMessage($emp['telegram_chat_id'], $tgMsg);
                }
            } catch (Exception $e) {
                error_log("Telegram notifyDoctor error: " . $e->getMessage());
            }
            
            return true;
        } catch (Exception $e) {
            error_log("notifyDoctor error: " . $e->getMessage());
            return false;
        }
    }
}

/**
 * تحويل employee_id إلى user_id (قد يكون عدة مستخدمين)
 */
if (!function_exists('getUsersByEmployeeId')) {
    function getUsersByEmployeeId($pdo, $employeeId) {
        $stmt = $pdo->prepare("SELECT id FROM users WHERE employee_id = ? AND is_active = 1 AND deleted_at IS NULL");
        $stmt->execute([$employeeId]);
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }
}

/**
 * إرسال إشعار للمنفّذ عند إضافة/تعديل/إلغاء موعد
 * @param int $employeeId معرف الموظف (doctor_id من جدول appointments)
 * @param int $senderUserId معرف المستخدم الذي قام بالإجراء
 */
if (!function_exists('notifyDoctorAppointment')) {
    function notifyDoctorAppointment($pdo, $employeeId, $action, $appointmentData, $senderUserId = null) {
        $userIds = getUsersByEmployeeId($pdo, $employeeId);
        if (empty($userIds)) return false;
        if (!$senderUserId) $senderUserId = $_SESSION['user_id'] ?? 1;
        
        $patientName = '';
        if (!empty($appointmentData['patient_id'])) {
            $stmt = $pdo->prepare("SELECT CONCAT(first_name, ' ', IFNULL(father_name,''), ' ', last_name) as name FROM patients WHERE id = ?");
            $stmt->execute([$appointmentData['patient_id']]);
            $p = $stmt->fetch(PDO::FETCH_ASSOC);
            $patientName = $p['name'] ?? 'مريض';
        }
        
        $actions = [
            'add' => 'تم إضافة موعد جديد',
            'edit' => 'تم تعديل موعد',
            'cancel' => 'تم إلغاء موعد',
            'complete' => 'تم إكمال موعد',
            'update_status' => 'تم تحديث حالة موعد',
        ];
        $actionText = $actions[$action] ?? 'تحديث موعد';
        
        $date = $appointmentData['appointment_date'] ?? '';
        $time = $appointmentData['appointment_time'] ?? '';
        $status = $appointmentData['status'] ?? '';
        $notes = !empty($appointmentData['notes']) ? "\nملاحظات: " . $appointmentData['notes'] : '';
        
        if (in_array($status, ['CANCELLED', 'NO_SHOW'])) {
            $message = "المريض: $patientName - ملغي";
        } elseif (in_array($status, ['IN_PROGRESS', 'COMPLETED'])) {
            $message = "المريض: $patientName - المريض بالانتظار\nالتاريخ: $date\nالوقت: $time$notes";
        } else {
            $message = "المريض: $patientName\nالتاريخ: $date\nالوقت: $time$notes";
        }
        
        $success = true;
        foreach ($userIds as $uid) {
            if (!notifyDoctor($pdo, $senderUserId, $uid, $actionText, $message)) $success = false;
        }
        return $success;
    }
}

/**
 * إرسال إشعار للمنفّذ عند إضافة/تعديل/إلغاء زيارة
 * @param int $employeeId معرف الموظف (doctor_id من جدول patient_visits)
 * @param int $senderUserId معرف المستخدم الذي قام بالإجراء
 */
if (!function_exists('notifyDoctorVisit')) {
    function notifyDoctorVisit($pdo, $employeeId, $action, $visitData, $senderUserId = null) {
        $userIds = getUsersByEmployeeId($pdo, $employeeId);
        if (empty($userIds)) return false;
        if (!$senderUserId) $senderUserId = $_SESSION['user_id'] ?? 1;
        
        $patientName = '';
        if (!empty($visitData['patient_id'])) {
            $stmt = $pdo->prepare("SELECT CONCAT(first_name, ' ', IFNULL(father_name,''), ' ', last_name) as name FROM patients WHERE id = ?");
            $stmt->execute([$visitData['patient_id']]);
            $p = $stmt->fetch(PDO::FETCH_ASSOC);
            $patientName = $p['name'] ?? 'مريض';
        }
        
        $actions = [
            'add' => 'تم تسجيل زيارة جديدة',
            'edit' => 'تم تعديل بيانات زيارة',
            'cancel' => 'تم إلغاء زيارة',
            'complete' => 'تم إكمال الزيارة',
        ];
        $actionText = $actions[$action] ?? 'تحديث زيارة';
        
        $date = $visitData['visit_date'] ?? '';
        $time = !empty($visitData['checkin_time']) ? $visitData['checkin_time'] : '';
        $complaint = !empty($visitData['chief_complaint']) ? "\nالشكوى: " . $visitData['chief_complaint'] : '';
        $notes = !empty($visitData['notes']) ? "\nملاحظات: " . $visitData['notes'] : '';
        
        $message = "المريض: $patientName\nالتاريخ: $date\nالوقت: $time$complaint$notes";
        
        $success = true;
        foreach ($userIds as $uid) {
            if (!notifyDoctor($pdo, $senderUserId, $uid, $actionText, $message)) $success = false;
        }
        return $success;
    }
}

/**
 * إرسال إشعار للطبيب عند سداد مبلغ عن زيارة
 */
if (!function_exists('notifyDoctorPayment')) {
    function notifyDoctorPayment($pdo, $paymentData) {
        try {
            $invoiceId = $paymentData['invoice_id'] ?? 0;
            if (empty($invoiceId)) return false;
            
            // جلب بيانات الفاتورة والزيارة والمريض
            $stmt = $pdo->prepare("
                SELECT i.id as invoice_id, i.invoice_number,
                       pv.doctor_id, pv.visit_number,
                       CONCAT(pt.first_name, ' ', IFNULL(pt.father_name,''), ' ', pt.last_name) as patient_name
                FROM invoices i
                JOIN patient_visits pv ON i.visit_id = pv.id
                JOIN patients pt ON i.patient_id = pt.id
                WHERE i.id = ?
                LIMIT 1
            ");
            $stmt->execute([$invoiceId]);
            $data = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$data || !$data['doctor_id']) return false;
            
            // doctor_id في patient_visits هو employee_id، نحتاج user_id
            $doctorUserIds = getUsersByEmployeeId($pdo, $data['doctor_id']);
            if (empty($doctorUserIds)) return false;
            
            $patientName = $data['patient_name'] ?? 'مريض';
            $amount = $paymentData['amount_in_usd'] ?? 0;
            $paymentNumber = $paymentData['payment_number'] ?? '';
            $paymentDateTime = date('Y-m-d H:i');
            
            // البحث عن حصة الطبيب من الإيرادات
            $commissionText = '';
            $stmt = $pdo->prepare("
                SELECT commission_rate, commission_amount 
                FROM doctor_revenues 
                WHERE doctor_id = ? AND source_type = 'INVOICE' AND source_id = ? 
                LIMIT 1
            ");
            $stmt->execute([$data['doctor_id'], $data['invoice_id']]);
            $rev = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($rev && $rev['commission_amount'] > 0) {
                $rate = $rev['commission_rate'] ?? 0;
                $commAmount = $rev['commission_amount'] ?? 0;
                $commissionText = "\nحصة الطبيب: $commAmount USD (نسبة $rate%)";
            }
            
            $message = "المريض: $patientName\nالمبلغ المدفوع: $amount USD$commissionText\nالتاريخ: $paymentDateTime\nرقم الإيصال: $paymentNumber";
            
            $senderUserId = (int)($_SESSION['user_id'] ?? 1);
            $success = true;
            foreach ($doctorUserIds as $uid) {
                if (!notifyDoctor($pdo, $senderUserId, $uid, 'تم استلام دفعة مالية', $message)) $success = false;
            }
            return $success;
        } catch (Exception $e) {
            error_log("notifyDoctorPayment error: " . $e->getMessage());
            return false;
        }
    }
}

/**
 * إرسال إشعار للطبيب عند إضافة/تعديل إيصال قبض (سند قبض)
 * @param PDO $pdo
 * @param int $invoiceId معرف الفاتورة
 * @param string $receiptNumber رقم الإيصال
 * @param string $action add|edit
 * @param array $form_data بيانات النموذج (amount_in_usd, payment_date, ...)
 */
if (!function_exists('notifyDoctorReceivable')) {
    function notifyDoctorReceivable($pdo, $invoiceId, $receiptNumber, $action, $form_data) {
        try {
            if (empty($invoiceId)) return false;
            
            $stmt = $pdo->prepare("
                SELECT i.id, i.invoice_number, i.remaining_amount, i.total_amount, i.paid_amount,
                       pv.doctor_id, pv.visit_number,
                       CONCAT(pt.first_name, ' ', IFNULL(pt.father_name,''), ' ', pt.last_name) as patient_name
                FROM invoices i
                JOIN patient_visits pv ON i.visit_id = pv.id
                JOIN patients pt ON i.patient_id = pt.id
                WHERE i.id = ?
                LIMIT 1
            ");
            $stmt->execute([$invoiceId]);
            $data = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if (!$data || !$data['doctor_id']) return false;
            
            $doctorUserIds = getUsersByEmployeeId($pdo, $data['doctor_id']);
            if (empty($doctorUserIds)) return false;
            
            $patientName = $data['patient_name'] ?? 'مريض';
            $amount = $form_data['amount_in_usd'] ?? 0;
            $paymentDate = $form_data['payment_date'] ?? date('Y-m-d');
            $paymentDateTime = date('Y-m-d H:i', strtotime($paymentDate));
            $remaining = $data['remaining_amount'] ?? 0;
            
            // البحث عن حصة الطبيب
            $commissionText = '';
            $stmt = $pdo->prepare("
                SELECT commission_rate, commission_amount 
                FROM doctor_revenues 
                WHERE doctor_id = ? AND source_type = 'INVOICE' AND source_id = ?
                LIMIT 1
            ");
            $stmt->execute([$data['doctor_id'], $data['id']]);
            $rev = $stmt->fetch(PDO::FETCH_ASSOC);
            
            if ($rev && $rev['commission_amount'] > 0) {
                $rate = $rev['commission_rate'] ?? 0;
                $commAmount = $rev['commission_amount'] ?? 0;
                $commissionText = "\nحصة الطبيب: $commAmount USD";
            }
            
            $actions = [
                'add' => 'تم إضافة سند قبض',
                'edit' => 'تم تعديل سند قبض',
                'delete' => 'تم حذف سند قبض',
            ];
            $actionText = $actions[$action] ?? 'تحديث سند قبض';
            
            $message = "المريض: $patientName\nرقم الإيصال: $receiptNumber\nالمبلغ المدفوع: $amount USD$commissionText\nالتاريخ: $paymentDateTime\nالمبلغ المتبقي: $remaining USD";
            
            $senderUserId = (int)($_SESSION['user_id'] ?? 1);
            $success = true;
            foreach ($doctorUserIds as $uid) {
                if (!notifyDoctor($pdo, $senderUserId, $uid, $actionText, $message)) $success = false;
            }
            return $success;
        } catch (Exception $e) {
            error_log("notifyDoctorReceivable error: " . $e->getMessage());
            return false;
        }
    }
}

/**
 * تطبيع النص العربي - توحيد أشكال الحروف المختلفة
 * أ/إ/آ ← ا، ة ← ه، ى ← ي، ء ← حذف
 * تدعم الأحرف الفارسية: پ ← ب، چ ← ج، ڤ ← ف، گ ← ك، ژ ← ز
 * لا تحذف "ال" من البداية (تاركةً ذلك لدالة التوسيع)
 */
function normalizeArabicForSearch($text) {
    static $replacements = [
        'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا',
        'ؤ' => 'و',
        'ئ' => 'ي',
        'ة' => 'ه',
        'ى' => 'ي',
        'ء' => '',
        'پ' => 'ب', 'چ' => 'ج', 'ڤ' => 'ف', 'گ' => 'ك', 'ژ' => 'ز',
        // تشكيل (Tashkeel) - حذف الحركات
        'َ' => '', 'ُ' => '', 'ِ' => '', 'ّ' => '', 'ْ' => '',
        'ً' => '', 'ٌ' => '', 'ٍ' => '',
    ];
    return strtr($text, $replacements);
}

/**
 * تطبيق تطبيع الحروف العربية على عمود في SQL
 * أ/إ/آ ← ا، ة ← ه، ى ← ي، ء ← حذف
 * تدعم الأحرف الفارسية
 * ملاحظة: LIKE %...% يغني عن حذف "ال" التعريف من العمود
 */
function normalizeArabicColumn($column) {
    $col = $column;
    $col = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(" .
           "{$col}, 'أ', 'ا'), 'إ', 'ا'), 'آ', 'ا'), 'ؤ', 'و'), 'ئ', 'ي'), 'ة', 'ه'), 'ى', 'ي'), 'ء', ''), 'پ', 'ب')";
    $col = "REPLACE(REPLACE(REPLACE(REPLACE({$col}, 'چ', 'ج'), 'ڤ', 'ف'), 'گ', 'ك'), 'ژ', 'ز')";
    $col = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE({$col}, 'َ', ''), 'ُ', ''), 'ِ', ''), 'ّ', ''), 'ْ', ''), 'ً', ''), 'ٌ', ''), 'ٍ', ''), 'ٓ', '')";
    return $col;
}

/**
 * توسيع كلمة البحث لتوليد كل الاحتمالات الممكنة للكتابة
 *
 * الحالات المدعومة:
 * - "ال" داخل الكلمة: عبدالغنى ← عبد الغنى, عبد غنى
 * - "ال" في البداية: القدور ← قدور
 * - بادئات الأسماء: عبد, أبو/ابو, أم/ام, ابن/بن, بنت, آل, ذو, ذا, ذات, أولاد/اولاد
 * - حروف الجر والوصل: ب, ف, و, ل, ك, بال, فال, وال, لل
 *
 * @param string $word كلمة بعد تطبيع الحروف
 * @return array جميع الصيغ الممكنة للكلمة
 */
function expandSearchWord($word) {
    if (empty(trim($word))) return [];
    $variants = [$word];
    $len = mb_strlen($word);
    if ($len <= 2) return $variants;

    // ─── 1. "ال" داخلي: تقسيم عند أي "ال" داخل أو ببداية الكلمة ───
    // يولد نسختين: مع "ال" (للمطابقة التامة) وبدون "ال"
    // (عبدالغنى → عبد الغنى, عبد غنى) / (القدور → قدور)
    for ($i = 0; $i <= $len - 2; $i++) {
        if (mb_substr($word, $i, 2) !== 'ال') continue;

        $before = rtrim(mb_substr($word, 0, $i));
        $restWith = ltrim(mb_substr($word, $i));          // يبقي "ال"
        $restWithout = ltrim(mb_substr($word, $i + 2));   // يحذف "ال"

        if ($before !== '') {
            if ($restWith !== '') $variants[] = $before . ' ' . $restWith;
            if ($restWithout !== '' && mb_strlen($restWithout) >= 2) $variants[] = $before . ' ' . $restWithout;
        }
        // "ال" في البداية: نضيف ما بعدها (إن كان ≥ حرفين لمنع المطابقة الواسعة)
        if ($i === 0 && $restWithout !== '' && mb_strlen($restWithout) >= 2) $variants[] = $restWithout;
    }

    // ─── 2. بادئات الأسماء العربية (أطول→أقصر) ───
    // نوقف عند أول تطابق لئلا يتضارب "بنت" مع "بن"
    // ملاحظة: 'آل' يتحول إلى 'ال' بعد التطبيع، لذا نستخدم 'ال'
    $namePrefixes = ['أولاد','اولاد','أبو','ابو','بنت','ابن','أم','ام','بن','ال','ذات','ذو','ذا','عبد','حرم','بيت'];
    $prefixMatched = false;
    foreach ($namePrefixes as $prefix) {
        $pLen = mb_strlen($prefix);
        if ($len > $pLen && mb_substr($word, 0, $pLen) === $prefix) {
            $rest = ltrim(mb_substr($word, $pLen));
            if ($rest !== '') {
                $prefixMatched = true;
                $variants[] = $prefix . ' ' . $rest;
                if (mb_substr($rest, 0, 2) === 'ال')
                    $variants[] = $prefix . ' ' . ltrim(mb_substr($rest, 2));
            }
            break; // أطول بادئة تطابق → نكتفي بها
        }
    }

    // ─── 3. حروف الجر القصيرة (إن لم يسبقها بادئة اسم) ───
    if (!$prefixMatched) {
        $shortOnes = ['فبال','وبال','بال','فال','وال','فل','ول','لل','كل','ب','ف','و','ل','ك'];
        foreach ($shortOnes as $prefix) {
            $pLen = mb_strlen($prefix);
            if ($len > $pLen && mb_substr($word, 0, $pLen) === $prefix) {
                $rest = ltrim(mb_substr($word, $pLen));
                if ($rest !== '') {
                    $variants[] = $prefix . ' ' . $rest;
                    if (mb_substr($rest, 0, 2) === 'ال')
                        $variants[] = $prefix . ' ' . ltrim(mb_substr($rest, 2));
                }
            }
        }
    }

    // إزالة التكرارات والفراغات الزائدة
    $variants = array_unique(array_map(function($v) {
        return preg_replace('/\s+/', ' ', trim($v));
    }, $variants));

    return array_values(array_filter($variants, function($v) {
        return mb_strlen($v) >= 1;
    }));
}

/**
 * بناء شروط البحث بالكلمات المتعددة
 * يقسم كلمة البحث إلى كلمات مستقلة وكل كلمة تُطابق على أي حقل من الحقول المحددة
 * يدعم البحث بالحروف العربية المختلفة (أ/إ/آ/ا، ة/ه، ى/ي)
 * يدعم حالات الكتابة المتعددة (عبدالغنى ↔ عبد غنى)
 * يدعم بادئات الأسماء وحروف الجر (أبو, أم, ابن, بن, بنت, آل, ب, ف, و, ل, ك...)
 *
 * @param string $search_term كلمة البحث
 * @param array  $fields     مصفوفة أسماء الحقول للبحث فيها
 * @param string $mode        'named' للمعاملات المسماة، 'pos' للمعاملات الموقعية (?)
 * @return array ['conditions' => string, 'params' => array]
 */
function buildWordSearchConditions($search_term, $fields, $mode = 'named') {
    $words = array_filter(array_map('trim', explode(' ', $search_term)));
    if (empty($words) || empty($fields)) {
        return ['conditions' => '1=1', 'params' => []];
    }

    $normalizedWords = array_map('normalizeArabicForSearch', $words);

    $wordGroups = [];
    $params = [];
    $paramIndex = 0;

    foreach ($normalizedWords as $word) {
        if (empty(trim($word))) continue;

        $variants = expandSearchWord($word);
        $subConditions = [];

        foreach ($variants as $variant) {
            if (empty(trim($variant))) continue;
            foreach ($fields as $field) {
                $normalizedField = normalizeArabicColumn($field);
                if ($mode === 'pos') {
                    $subConditions[] = "{$normalizedField} LIKE ?";
                    $params[] = '%' . $variant . '%';
                } else {
                    $paramName = ':word_' . $paramIndex . '_' . md5($field . $variant);
                    $subConditions[] = "{$normalizedField} LIKE {$paramName}";
                    $params[$paramName] = '%' . $variant . '%';
                }
                $paramIndex++;
            }
        }

        if (!empty($subConditions)) {
            $wordGroups[] = '(' . implode(' OR ', $subConditions) . ')';
        }
    }

    if (empty($wordGroups)) {
        return ['conditions' => '1=1', 'params' => []];
    }

    $conditions = implode(' AND ', $wordGroups);
    return ['conditions' => $conditions, 'params' => $params];
}

// ============================================
// جدول prosthetic_orders (بديل عن VIEW غير المدعوم على بعض الاستضافات)
// الجدول الحقيقي يُملأ من lab_requests (request_type='PROSTHETIC') عند الحاجة
// ويُفرّغ بعد الانتهاء من استخدامه
// ============================================

/**
 * إنشاء جدول prosthetic_orders إن لم يكن موجودًا (مطابقًا لبنية lab_requests
 * مع توفير order_number = request_number و order_date = request_date لراحة العرض)
 */
function ensureProstheticOrdersTable($pdo) {
    // إسقاط الـ VIEW القديم إن وُجد (لا يدعمه الاستضافة البعيدة) قبل إنشاء الجدول
    $pdo->exec("DROP VIEW IF EXISTS `prosthetic_orders`");
    $pdo->exec("CREATE TABLE IF NOT EXISTS `prosthetic_orders` (
        `id` int(11) NOT NULL,
        `order_number` varchar(100) NOT NULL,
        `request_number` varchar(100) NOT NULL,
        `request_type` enum('LAB_TEST','PROSTHETIC') NOT NULL,
        `patient_id` int(11) NOT NULL,
        `visit_id` int(11) DEFAULT NULL,
        `request_source` enum('VISIT_PROCEDURE','PRESCRIPTION','DIRECT') DEFAULT 'VISIT_PROCEDURE',
        `prescription_id` int(11) DEFAULT NULL,
        `doctor_id` int(11) NOT NULL,
        `lab_id` int(11) NOT NULL,
        `service_type_id` int(11) NOT NULL,
        `request_date` timestamp NOT NULL DEFAULT current_timestamp(),
        `order_date` timestamp NULL DEFAULT NULL,
        `required_date` date DEFAULT NULL,
        `work_description` text NOT NULL,
        `work_description_ar` text DEFAULT NULL,
        `tooth_numbers` varchar(255) DEFAULT NULL,
        `instructions` text DEFAULT NULL,
        `shade` varchar(50) DEFAULT NULL,
        `material` varchar(100) DEFAULT NULL,
        `specifications` longtext DEFAULT NULL,
        `status` enum('REQUESTED','SENT_TO_LAB','IN_PROGRESS','READY','DELIVERED','RETURNED','APPROVED','REJECTED','CANCELLED') DEFAULT 'REQUESTED',
        `priority` enum('LOW','NORMAL','HIGH','URGENT') DEFAULT 'NORMAL',
        `cost_estimate` decimal(12,4) DEFAULT 0.0000,
        `final_cost` decimal(12,4) DEFAULT 0.0000,
        `selling_price` decimal(12,4) DEFAULT 0.0000,
        `profit_margin` decimal(5,2) DEFAULT 0.00,
        `currency` varchar(10) DEFAULT 'USD',
        `sent_date` datetime DEFAULT NULL,
        `received_date` datetime DEFAULT NULL,
        `lab_received_date` date DEFAULT NULL,
        `lab_completed_date` date DEFAULT NULL,
        `expected_delivery_date` date DEFAULT NULL,
        `actual_delivery_date` date DEFAULT NULL,
        `billed_at` datetime DEFAULT NULL,
        `paid_at` datetime DEFAULT NULL,
        `doctor_notes` text DEFAULT NULL,
        `lab_notes` text DEFAULT NULL,
        `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
        `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
        `created_by` int(11) DEFAULT NULL,
        `received_by` int(11) DEFAULT NULL,
        `is_billed_to_patient` int(11) NOT NULL DEFAULT 0,
        `is_paid_to_lab` int(11) DEFAULT 0,
        `deleted_at` timestamp NULL DEFAULT NULL,
        PRIMARY KEY (`id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci");
}

/**
 * تفريغ الجدول ثم ملؤه من lab_requests (طلبات التعويضات فقط، غير المحذوفة)
 */
function refreshProstheticOrders($pdo) {
    ensureProstheticOrdersTable($pdo);
    $pdo->exec("DELETE FROM `prosthetic_orders`");
    $pdo->exec("INSERT INTO `prosthetic_orders` (
        id, order_number, request_number, request_type, patient_id, visit_id, request_source,
        prescription_id, doctor_id, lab_id, service_type_id, request_date, order_date, required_date,
        work_description, work_description_ar, tooth_numbers, instructions, shade, material,
        specifications, status, priority, cost_estimate, final_cost, selling_price, profit_margin,
        currency, sent_date, received_date, lab_received_date, lab_completed_date,
        expected_delivery_date, actual_delivery_date, billed_at, paid_at, doctor_notes, lab_notes,
        created_at, updated_at, created_by, received_by, is_billed_to_patient, is_paid_to_lab, deleted_at
    )
    SELECT
        id, request_number, request_number, request_type, patient_id, visit_id, request_source,
        prescription_id, doctor_id, lab_id, service_type_id, request_date, request_date, required_date,
        work_description, work_description_ar, tooth_numbers, instructions, shade, material,
        specifications, status, priority, cost_estimate, final_cost, selling_price, profit_margin,
        currency, sent_date, received_date, lab_received_date, lab_completed_date,
        expected_delivery_date, actual_delivery_date, billed_at, paid_at, doctor_notes, lab_notes,
        created_at, updated_at, created_by, received_by, is_billed_to_patient, is_paid_to_lab, deleted_at
    FROM lab_requests
    WHERE request_type = 'PROSTHETIC' AND deleted_at IS NULL");
}

/**
 * تفريغ الجدول بعد الانتهاء من استخدامه
 */
function clearProstheticOrders($pdo) {
    ensureProstheticOrdersTable($pdo);
    $pdo->exec("DELETE FROM `prosthetic_orders`");
}
/**
 * دالة لجلب اسم المركز من جدول الإعدادات
 * يمكن تعديل القيمة من لوحة التحكم (system_settings) فتظهر في كافة القوالب
 *
 * @param PDO $pdo
 * @return string اسم المركز
 */
if (!function_exists('getClinicName')) {
    function getClinicName($pdo) {
        try {
            $stmt = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = 'clinic_name' LIMIT 1");
            $stmt->execute();
            $name = $stmt->fetchColumn();
            return $name ? $name : 'Be Center';
        } catch (Exception $e) {
            error_log("getClinicName error: " . $e->getMessage());
            return 'Be Center';
        }
    }
}
?>