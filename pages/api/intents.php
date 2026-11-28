<?php
header('Content-Type: application/json; charset=utf-8');

// Static intents list (Python FastAPI removed)
http_response_code(200);
echo json_encode([
    'intents' => [
        'BOOK_APPOINTMENT',
        'CANCEL_APPOINTMENT',
        'CREATE_INVOICE',
        'ADD_PAYMENT',
        'SEARCH_PATIENT',
        'UPDATE_PATIENT_INFO',
        'SCHEDULE_LAB_TEST',
        'GENERATE_REPORT',
        'SEND_REMINDER',
        'SHOW_DOCTOR_SCHEDULE',
        'CHECK_IN_PATIENT',
    ],
    'descriptions' => [
        'BOOK_APPOINTMENT' => 'حجز موعد',
        'CANCEL_APPOINTMENT' => 'إلغاء موعد',
        'CREATE_INVOICE' => 'إنشاء فاتورة',
        'ADD_PAYMENT' => 'تسجيل دفعة',
        'SEARCH_PATIENT' => 'البحث عن مريض',
        'UPDATE_PATIENT_INFO' => 'تحديث بيانات مريض',
        'SCHEDULE_LAB_TEST' => 'طلب تحليل مختبر',
        'GENERATE_REPORT' => 'إنشاء تقرير',
        'SEND_REMINDER' => 'إرسال تذكير',
        'SHOW_DOCTOR_SCHEDULE' => 'عرض جدول الطبيب',
        'CHECK_IN_PATIENT' => 'تسجيل وصول مريض',
    ]
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
