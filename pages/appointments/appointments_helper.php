<?php
// pages/appointments/appointments_helper.php
// دوال خاصة بوحدة appointments (موحّدة من نسخ ...2 إلى الأسماء المعيارية)

if (!function_exists('generateSerialNumber')) {
    require_once __DIR__ . '/../../includes/helpers.php';
}

if (!function_exists('generateAppointmentNumber')) {
    function generateAppointmentNumber() {
    global $pdo;
    
    try {
        $year = date('Y');
        
        $tableCheck = $pdo->query("SHOW TABLES LIKE 'appointments'");
        if ($tableCheck->rowCount() == 0) {
            return "APP-{$year}-" . rand(1000, 9999);
        }
        
        $stmt = $pdo->prepare("SELECT appointment_number FROM appointments WHERE appointment_number LIKE ? ORDER BY id DESC LIMIT 1");
        $pattern = "APP-{$year}-%";
        $stmt->execute([$pattern]);
        $lastAppointment = $stmt->fetch();
        
        if ($lastAppointment && isset($lastAppointment['appointment_number'])) {
            $parts = explode('-', $lastAppointment['appointment_number']);
            $lastNumber = isset($parts[2]) ? intval($parts[2]) : 0;
            $newNumber = str_pad($lastNumber + 1, 4, '0', STR_PAD_LEFT);
        } else {
            $newNumber = '0001';
        }
        
        return "APP-{$year}-{$newNumber}";
        
    } catch (Exception $e) {
        error_log("Error generating appointment number: " . $e->getMessage());
return "APP-" . date('Y') . "-" . rand(1000, 9999);
    }
}
}

/**
 * الحصول على قائمة المواعيد
 * @param PDO $pdo اتصال قاعدة البيانات
 * @param string|null $status حالة الموعد
 * @return array
 */
if (!function_exists('getAppointments')) {
    function getAppointments($pdo, $status = null) {
        $sql = "
            SELECT a.*, 
                   p.first_name as patient_first_name, p.last_name as patient_last_name,
                   e.first_name as doctor_first_name, e.last_name as doctor_last_name
            FROM appointments a
            JOIN patients p ON a.patient_id = p.id
            JOIN employees e ON a.doctor_id = e.id
        ";
        
        if ($status) {
            $sql .= " WHERE a.status = ?";
            return fetchAll($pdo, $sql, [$status]);
        }
        
        $sql .= " ORDER BY a.appointment_date DESC, a.appointment_time";
        return fetchAll($pdo, $sql);
    }
}

function getAvailableTimeSlots2($doctorId, $date, $serviceId = null, $excludeAppointmentId = null) {
    global $pdo;
    
    error_log("getAvailableTimeSlots2 called - Doctor: $doctorId, Date: $date, Service: $serviceId, Exclude: $excludeAppointmentId");
    
    if (!$doctorId || !$date) {
        return ['error' => 'يرجى اختيار الطبيب والتاريخ'];
    }
    
    try {
        $dayOfWeek = strtoupper(date('l', strtotime($date)));
        $arabicDays = [
            'SATURDAY' => 'السبت',
            'SUNDAY' => 'الأحد',
            'MONDAY' => 'الإثنين',
            'TUESDAY' => 'الثلاثاء',
            'WEDNESDAY' => 'الأربعاء',
            'THURSDAY' => 'الخميس',
            'FRIDAY' => 'الجمعة'
        ];
        
        // جلب ساعات عمل الطبيب
        $workingHoursStmt = $pdo->prepare("
            SELECT * FROM doctor_working_hours 
            WHERE doctor_id = ? AND day_of_week = ? AND is_active = 1
        ");
        $workingHoursStmt->execute([$doctorId, $dayOfWeek]);
        $workingHours = $workingHoursStmt->fetch();
        
        if (!$workingHours) {
            return ['error' => 'الطبيب غير متاح في ' . ($arabicDays[$dayOfWeek] ?? $dayOfWeek)];
        }
        
        // جلب مدة الخدمة
        $procedureDuration = 30;
        $recoveryInterval = 5;
        if ($serviceId) {
            $serviceStmt = $pdo->prepare("SELECT procedure_duration, recovery_interval FROM services WHERE id = ? AND is_active = 1");
            $serviceStmt->execute([$serviceId]);
            $service = $serviceStmt->fetch();
            if ($service) {
                $procedureDuration = (int)($service['procedure_duration'] ?? 30);
                $recoveryInterval = (int)($service['recovery_interval'] ?? 5);
            }
        }
        
        $totalSlotDuration = $procedureDuration + $recoveryInterval;
        
        // جلب المواعيد المحجوزة لهذا التاريخ والطبيب
        $query = "
            SELECT appointment_time, duration 
            FROM appointments 
            WHERE doctor_id = ? AND appointment_date = ? AND status NOT IN ('CANCELLED')
        ";
        $params = [$doctorId, $date];
        
        // استثناء الموعد الحالي عند التعديل
        if ($excludeAppointmentId) {
            $query .= " AND id != ?";
            $params[] = $excludeAppointmentId;
        }
        
        $appointmentsStmt = $pdo->prepare($query);
        $appointmentsStmt->execute($params);
        $appointments = $appointmentsStmt->fetchAll();
        
        // تحويل المواعيد المحجوزة إلى فترات زمنية
        $bookedSlots = [];
        foreach ($appointments as $appointment) {
            $startTime = strtotime($appointment['appointment_time']);
            $endTime = $startTime + ($appointment['duration'] * 60);
            $bookedSlots[] = ['start' => $startTime, 'end' => $endTime];
        }
        
        // حساب الأوقات المتاحة
        $startTime = strtotime($workingHours['start_time']);
        $endTime = strtotime($workingHours['end_time']);
        $interval = $workingHours['appointment_interval'] * 60;
        $maxPerDay = (int)($workingHours['max_appointments_per_day'] ?? 20);
        
        if ($startTime >= $endTime) {
            return ['error' => 'توقيت العمل غير صحيح'];
        }
        
        // معالجة فترات الراحة (Break Times)
        $breakRanges = [];
        if (!empty($workingHours['break_start']) && !empty($workingHours['break_end']) && $workingHours['break_start'] !== '00:00:00' && $workingHours['break_end'] !== '00:00:00') {
            $breakStart = strtotime($workingHours['break_start']);
            $breakEnd = strtotime($workingHours['break_end']);
            if ($breakStart < $breakEnd) {
                $breakRanges[] = ['start' => $breakStart, 'end' => $breakEnd];
            }
        }
        
        // حساب عدد المواعيد المحجوزة لهذا اليوم
        $bookedCount = count(array_filter($appointments, fn($a) => !in_array($a['status'] ?? '', ['CANCELLED'])));
        
        // إذا تم الوصول للحد الأقصى للمواعيد اليومية
        if ($bookedCount >= $maxPerDay) {
            return ['error' => 'تم الوصول للحد الأقصى للمواعيد لهذا اليوم'];
        }
        
        $availableSlots = [];
        $currentTime = $startTime;
        
        while ($currentTime + ($procedureDuration * 60) <= $endTime) {
            $slotStartTime = $currentTime;
            $slotEndTime = $currentTime + ($totalSlotDuration * 60);
            $slotDisplayEnd = $currentTime + ($procedureDuration * 60);
            
            $isAvailable = true;
            
            // التحقق من عدم التضارب مع المواعيد المحجوزة
            foreach ($bookedSlots as $booked) {
                if (($slotStartTime >= $booked['start'] && $slotStartTime < $booked['end']) ||
                    ($slotEndTime > $booked['start'] && $slotEndTime <= $booked['end']) ||
                    ($slotStartTime <= $booked['start'] && $slotEndTime >= $booked['end'])) {
                    $isAvailable = false;
                    break;
                }
            }
            
            // التحقق من عدم التضارب مع فترات الراحة
            if ($isAvailable && !empty($breakRanges)) {
                foreach ($breakRanges as $breakRange) {
                    if (($slotStartTime >= $breakRange['start'] && $slotStartTime < $breakRange['end']) ||
                        ($slotEndTime > $breakRange['start'] && $slotEndTime <= $breakRange['end']) ||
                        ($slotStartTime <= $breakRange['start'] && $slotEndTime >= $breakRange['end'])) {
                        $isAvailable = false;
                        break;
                    }
                }
            }
            
            if ($isAvailable) {
                $slotTime = date('H:i', $slotStartTime);
                $slotEndTimeFormatted = date('H:i', $slotDisplayEnd);
                $slotTimeDisplay = date('g:i', $slotStartTime) . ' ' . (date('A', $slotStartTime) === 'AM' ? 'ص' : 'م');
                $slotEndTimeDisplay = date('g:i', $slotDisplayEnd) . ' ' . (date('A', $slotDisplayEnd) === 'AM' ? 'ص' : 'م');
                $availableSlots[] = [
                    'time' => $slotTime,
                    'end_time' => $slotEndTimeFormatted,
                    'display' => $slotTimeDisplay . ' - ' . $slotEndTimeDisplay
                ];
            }
            
            $currentTime += $interval;
        }
        
        if (empty($availableSlots)) {
            return ['error' => 'لا توجد أوقات متاحة في هذا التاريخ، يرجى اختيار تاريخ آخر'];
        }
        
        return $availableSlots;
        
    } catch (Exception $e) {
        error_log("Error getting available slots: " . $e->getMessage());
        return ['error' => 'حدث خطأ في جلب الأوقات المتاحة'];
    }
}



function getDoctorWorkingHours($doctorId) {
    global $pdo;
    
    if (!$doctorId) {
        return [];
    }
    
    try {
        if (!checkWorkingHoursTable2()) {
            return createDefaultWorkingHours($doctorId);
        }
        
        $stmt = $pdo->prepare("
            SELECT * FROM doctor_working_hours 
            WHERE doctor_id = ? 
            ORDER BY FIELD(day_of_week, 'SATURDAY', 'SUNDAY', 'MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY')
        ");
        $stmt->execute([$doctorId]);
        $result = $stmt->fetchAll();
        
        if (empty($result)) {
            $defaultHours = createDefaultWorkingHours($doctorId);
            saveDefaultWorkingHours($doctorId, $defaultHours);
            return $defaultHours;
        }
        
        return $result;
    } catch (Exception $e) {
        error_log("Error getting doctor working hours: " . $e->getMessage());
        return createDefaultWorkingHours($doctorId);
    }
}

function createDefaultWorkingHours($doctorId) {
    $defaultHours = [];
    $days = ['SATURDAY', 'SUNDAY', 'MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY'];
    
    foreach ($days as $day) {
        $defaultHours[] = [
            'doctor_id' => $doctorId,
            'day_of_week' => $day,
            'start_time' => '09:00:00',
            'end_time' => '17:00:00',
            'is_active' => ($day !== 'FRIDAY') ? 1 : 0,
            'max_appointments_per_day' => 20,
            'appointment_interval' => 15,
            'break_start' => null,
            'break_end' => null
        ];
    }
    
    return $defaultHours;
}

function saveDefaultWorkingHours($doctorId, $workingHours) {
    global $pdo;
    
    try {
        if (!checkWorkingHoursTable2()) {
            return false;
        }
        
        $stmt = $pdo->prepare("
            INSERT INTO doctor_working_hours 
            (doctor_id, day_of_week, start_time, end_time, is_active, max_appointments_per_day, appointment_interval) 
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        
        foreach ($workingHours as $hours) {
            $stmt->execute([
                $hours['doctor_id'],
                $hours['day_of_week'],
                $hours['start_time'],
                $hours['end_time'],
                $hours['is_active'],
                $hours['max_appointments_per_day'],
                $hours['appointment_interval']
            ]);
        }
        return true;
    } catch (Exception $e) {
        error_log("Error saving default working hours: " . $e->getMessage());
        return false;
    }
}

function handleGetAvailableSlots2($data) {
    if (empty($data['doctor_id']) || empty($data['appointment_date']) || empty($data['service_id'])) {
        echo json_encode(['error' => 'بيانات غير مكتملة: يرجى اختيار الطبيب والتاريخ والخدمة']);
        return;
    }
    
    $excludeId = isset($data['appointment_id']) && !empty($data['appointment_id']) ? (int)$data['appointment_id'] : null;
    
    error_log("Getting available slots - Doctor: {$data['doctor_id']}, Date: {$data['appointment_date']}, Service: {$data['service_id']}, Exclude: {$excludeId}");
    
    $slots = getAvailableTimeSlots2($data['doctor_id'], $data['appointment_date'], $data['service_id'], $excludeId);
    
    header('Content-Type: application/json');
    
    if (is_array($slots) && isset($slots['error'])) {
        echo json_encode(['error' => $slots['error']]);
    } elseif (empty($slots)) {
        echo json_encode(['error' => 'لا توجد أوقات متاحة في هذا التاريخ']);
    } else {
        echo json_encode($slots);
    }
    exit;
}


/**
 * معالجة طلب الحصول على الأوقات المتاحة (نسخة مواعيد)
 * @param array $data البيانات الواردة
 * @return array|string
 */
if (!function_exists('handleGetAvailableSlots')) {
function handleGetAvailableSlots($data) {
    global $pdo;
    
    // التحقق من البيانات
    if (!isset($data['doctor_id']) || !isset($data['date'])) {
        return ['error' => 'بيانات غير مكتملة'];
    }
    
    $doctorId = $data['doctor_id'];
    $date = $data['date'];
    $serviceId = $data['service_id'] ?? null;
    $excludeId = $data['exclude_appointment_id'] ?? null;
    
    $slots = getAvailableTimeSlots($doctorId, $date, $serviceId, $excludeId);
    
return $slots;
}
}  // Close if (!function_exists('handleGetAvailableSlots'))