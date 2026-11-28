<?php
// google_calendar.php

require_once 'vendor/autoload.php'; // Composer: google/apiclient

use Google\Client;
use Google\Service\Calendar;
use Google\Service\Calendar\Event;
use Google\Service\Calendar\EventDateTime;

class GoogleCalendarManager {
    private $client;
    private $calendarService;
    private $pdo;
    private $calendarId = 'primary';
    
    public function __construct($pdo) {
        $this->pdo = $pdo;
        $this->initializeClient();
    }
    
    /**
     * تهيئة عميل Google
     */
    private function initializeClient() {
        $this->client = new Client();
        $this->client->setApplicationName('Clinic Reminder System');
        $this->client->setScopes([Calendar::CALENDAR_EVENTS]);
        $this->client->setAccessType('offline');
        $this->client->setPrompt('select_account consent');
        
        // تحميل بيانات الاعتماد من الملف
        $credentialsPath = __DIR__ . '/credentials.json';
        if (file_exists($credentialsPath)) {
            $this->client->setAuthConfig($credentialsPath);
        } else {
            throw new Exception('Google Calendar credentials not found');
        }
        
        // تحميل التوكن المخزن
        $tokenPath = __DIR__ . '/token.json';
        if (file_exists($tokenPath)) {
            $accessToken = json_decode(file_get_contents($tokenPath), true);
            $this->client->setAccessToken($accessToken);
        }
        
        // إذا انتهت صلاحية التوكن، تحديثه
        if ($this->client->isAccessTokenExpired()) {
            $refreshToken = $this->client->getRefreshToken();
            if ($refreshToken) {
                $this->client->fetchAccessTokenWithRefreshToken($refreshToken);
                file_put_contents($tokenPath, json_encode($this->client->getAccessToken()));
            }
        }
        
        $this->calendarService = new Calendar($this->client);
    }
    
    /**
     * مزامنة مواعيد الأطباء مع Google Calendar
     */
    public function syncDoctorAppointments($doctorId, $startDate = null, $endDate = null) {
        if (!$startDate) $startDate = date('Y-m-d');
        if (!$endDate) $endDate = date('Y-m-d', strtotime('+30 days'));
        
        // جلب مواعيد الطبيب
        $appointments = $this->getDoctorAppointments($doctorId, $startDate, $endDate);
        
        $results = [
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
            'errors' => []
        ];
        
        foreach ($appointments as $appointment) {
            try {
                $event = $this->createCalendarEvent($appointment);
                
                // التحقق مما إذا كان الحدث موجوداً بالفعل
                $existingEventId = $this->findExistingEvent($appointment['id']);
                
                if ($existingEventId) {
                    // تحديث الحدث
                    $this->updateEvent($existingEventId, $event);
                    $results['updated']++;
                } else {
                    // إنشاء حدث جديد
                    $createdEvent = $this->calendarService->events->insert($this->calendarId, $event);
                    $this->saveEventMapping($appointment['id'], $createdEvent->id);
                    $results['created']++;
                }
            } catch (Exception $e) {
                $results['errors'][] = "Appointment {$appointment['id']}: " . $e->getMessage();
            }
        }
        
        return $results;
    }
    
    /**
     * إنشاء حدث في Google Calendar
     */
    private function createCalendarEvent($appointment) {
        $event = new Event([
            'summary' => "موعد: {$appointment['patient_name']} - د. {$appointment['doctor_name']}",
            'description' => $this->generateEventDescription($appointment),
            'location' => $appointment['department_name'] ?? 'مركز بي للتجميل و طب الاسنان',
            'start' => new EventDateTime([
                'dateTime' => date('c', strtotime($appointment['appointment_date'] . ' ' . $appointment['appointment_time'])),
                'timeZone' => 'Asia/Damascus'
            ]),
            'end' => new EventDateTime([
                'dateTime' => date('c', strtotime($appointment['appointment_date'] . ' ' . $appointment['appointment_time'] . ' +30 minutes')),
                'timeZone' => 'Asia/Damascus'
            ]),
            'reminders' => [
                'useDefault' => false,
                'overrides' => [
                    ['method' => 'popup', 'minutes' => 60],
                    ['method' => 'email', 'minutes' => 120]
                ]
            ],
            'attendees' => $this->getAttendees($appointment)
        ]);
        
        // إضافة تذكير إضافي في الوقت المحدد
        if (!empty($appointment['reminder_time'])) {
            $reminderMinutes = $this->calculateReminderMinutes($appointment['reminder_time']);
            if ($reminderMinutes) {
                $event['reminders']['overrides'][] = ['method' => 'popup', 'minutes' => $reminderMinutes];
            }
        }
        
        return $event;
    }
    
    /**
     * توليد وصف الحدث
     */
    private function generateEventDescription($appointment) {
        $desc = "🩺 موعد طبي\n\n";
        $desc .= "👤 المريض: {$appointment['patient_name']}\n";
        $desc .= "👨‍⚕️ الطبيب: د. {$appointment['doctor_name']}\n";
        $desc .= "📅 التاريخ: {$appointment['appointment_date']}\n";
        $desc .= "⏰ الوقت: {$appointment['appointment_time']}\n";
        
        if (!empty($appointment['service_name'])) {
            $desc .= "🦷 الخدمة: {$appointment['service_name']}\n";
        }
        
        if (!empty($appointment['patient_phone'])) {
            $desc .= "📞 هاتف المريض: {$appointment['patient_phone']}\n";
        }
        
        $desc .= "\n🔢 رقم الموعد: {$appointment['appointment_number']}";
        
        return $desc;
    }
    
    /**
     * الحصول على المشاركين في الحدث
     */
    private function getAttendees($appointment) {
        $attendees = [];
        
        // إضافة الطبيب
        if (!empty($appointment['doctor_email'])) {
            $attendees[] = new Calendar\Attendee(['email' => $appointment['doctor_email']]);
        }
        
        // إضافة المريض إذا كان لديه بريد
        if (!empty($appointment['patient_email'])) {
            $attendees[] = new Calendar\Attendee(['email' => $appointment['patient_email']]);
        }
        
        return $attendees;
    }
    
    /**
     * جلب مواعيد الطبيب
     */
    private function getDoctorAppointments($doctorId, $startDate, $endDate) {
        $sql = "
            SELECT a.*,
                   p.first_name as patient_first, p.last_name as patient_last,
                   p.phone as patient_phone, p.email as patient_email,
                   e.first_name as doctor_first, e.last_name as doctor_last,
                   e.email as doctor_email,
                   d.department_name,
                   s.service_name
            FROM appointments a
            JOIN patients p ON a.patient_id = p.id
            JOIN employees e ON a.doctor_id = e.id
            JOIN departments d ON a.department_id = d.id
            LEFT JOIN services s ON a.service_id = s.id
            WHERE a.doctor_id = ?
              AND a.appointment_date BETWEEN ? AND ?
              AND a.status IN ('SCHEDULED', 'CONFIRMED')
              AND a.deleted_at IS NULL
            ORDER BY a.appointment_date, a.appointment_time
        ";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$doctorId, $startDate, $endDate]);
        $appointments = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // تنسيق البيانات
        foreach ($appointments as &$a) {
            $a['patient_name'] = $a['patient_first'] . ' ' . $a['patient_last'];
            $a['doctor_name'] = $a['doctor_first'] . ' ' . $a['doctor_last'];
        }
        
        return $appointments;
    }
    
    /**
     * البحث عن حدث موجود
     */
    private function findExistingEvent($appointmentId) {
        $sql = "SELECT google_event_id FROM calendar_event_mapping WHERE appointment_id = ?";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$appointmentId]);
        return $stmt->fetchColumn();
    }
    
    /**
     * حفظ علاقة الحدث
     */
    private function saveEventMapping($appointmentId, $eventId) {
        $sql = "INSERT INTO calendar_event_mapping (appointment_id, google_event_id, synced_at) 
                VALUES (?, ?, NOW()) 
                ON DUPLICATE KEY UPDATE google_event_id = ?, synced_at = NOW()";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$appointmentId, $eventId, $eventId]);
    }
    
    /**
     * تحديث حدث موجود
     */
    private function updateEvent($eventId, $event) {
        return $this->calendarService->events->update($this->calendarId, $eventId, $event);
    }
    
    /**
     * حساب دقائق التذكير
     */
    private function calculateReminderMinutes($reminderTime) {
        // تحويل الوقت إلى دقائق قبل الموعد
        $parts = explode(':', $reminderTime);
        return ($parts[0] * 60) + $parts[1];
    }
    
    /**
     * مزامنة جميع الأطباء
     */
    public function syncAllDoctors($startDate = null, $endDate = null) {
        $sql = "SELECT id FROM employees WHERE employee_type = 'DOCTOR' AND employment_status = 'ACTIVE'";
        $stmt = $this->pdo->query($sql);
        $doctors = $stmt->fetchAll(PDO::FETCH_COLUMN);
        
        $results = [];
        foreach ($doctors as $doctorId) {
            $results[$doctorId] = $this->syncDoctorAppointments($doctorId, $startDate, $endDate);
        }
        
        return $results;
    }
    
    /**
     * حذف الأحداث القديمة
     */
    public function cleanupOldEvents($days = 30) {
        $cutoffDate = date('Y-m-d', strtotime("-$days days"));
        
        $sql = "SELECT google_event_id FROM calendar_event_mapping cem
                JOIN appointments a ON cem.appointment_id = a.id
                WHERE a.appointment_date < ?";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$cutoffDate]);
        $eventIds = $stmt->fetchAll(PDO::COLUMN);
        
        $count = 0;
        foreach ($eventIds as $eventId) {
            try {
                $this->calendarService->events->delete($this->calendarId, $eventId);
                $count++;
            } catch (Exception $e) {
                // تجاهل الأخطاء
            }
        }
        
        return $count;
    }
}