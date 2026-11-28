# MMC - دليل الرفع إلى السيرفر العام (Deployment Guide)

---

## الخطوة 1: تحديث قاعدة البيانات (Migration)

```bash
# 1. افتح ملف migrations/run_bot_update.php
# 2. فعّل أسطر الإنتاج (InfinityFree) وعلّق أسطر localhost
# 3. شغّل:
php migrations/run_bot_update.php
```

**ملف SQL:** `migrations/2026_07_08_bot_update.sql`
**ما يفعله:**
- إضافة وحدة "تشغيل البوت" (ID=102) إلى جدول `modules`
- إضافة صلاحية السوبر أدمن للوحدة الجديدة (`role_permissions`)
- إضافة صلاحية المستخدم admin (`user_permissions`)
- التأكد من وجود `telegram_chat_id` في `patients` و `employees`
- التأكد من وجود `bot_telegram_token` في `system_settings`

> **هام:** الـ SQL يضيف التوكن الخاص بـ @Be_ClinicBot (dev). بعد تشغيله،
> نفّذ أمر SQL التالي لتصحيح التوكن لـ @ClinicFbot (الإنتاج):
> ```sql
> UPDATE system_settings SET setting_value = '8918714832:AAFWw5K23-1vQxz6VvIlO2cTCyjcjmBmDcg', updated_at = NOW()
> WHERE setting_key = 'bot_telegram_token';
> ```
> أو شغّل: `php migrations/run_fix_prod_token.php` (بعد تفعيل أسطر الإنتاج)

---

## الخطوة 2: رفع الملفات المعدلة

| المسار | الإجراء |
|--------|---------|
| `pages/ai_reminder/telegram_api.php` | استبدال (إضافة DNS bypass + TELEGRAM_API_IP) |
| `pages/ai_reminder/bot_functions.php` | استبدال (التحقق من رقم الهاتف + نقل sendKashfPeriod) |
| `pages/ai_reminder/telegram_polling.php` | استبدال (إضافة CURLOPT_RESOLVE) |
| `pages/ai_reminder/polling_bot.php` | استبدال (إضافة CURLOPT_RESOLVE) |
| `pages/ai_reminder/appointment_notification.php` | استبدال (إضافة CURLOPT_RESOLVE) |
| `pages/ai_reminder/setup_webhook.php` | استبدال (إضافة CURLOPT_RESOLVE + تحويل file_get_contents) |
| `pages/ai_reminder/get_chat_id.php` | استبدال (تحويل file_get_contents إلى curl) |
| `pages/ai_reminder/bot_runner.php` | استبدال |
| `pages/ai_reminder/booking.php` | استبدال |
| `pages/ai_reminder/config.php` | استبدال |
| `pages/ai_reminder/webhook.php` | استبدال |
| `includes/sidebar.php` | استبدال (تحديث صلاحية تشغيل البوت إلى ID=102) |
| `.env` | استبدال (بمحتوى `.env.production` — انتبه للتوكن والتوكن) |

**ملاحظة:** الملفات الموجودة حالياً متطابقة بين dev والإنتاج. اكتفي بنسخ الملفات المعدلة أعلاه فقط.

---

## الخطوة 3: إعداد Webhook (إن لزم)

```bash
# بعد رفع الملفات، شغّل من CLI:
php pages/ai_reminder/setup_webhook.php
# أو من زر "تسجيل Webhook" في صفحة الإعدادات
```

> **ملاحظة:** البوت يستخدم long-polling وليس webhook حالياً (لأن الاستضافة قد تحجب الطلبات الخارجية). تم إضافة DNS bypass في `telegram_api.php` لتجاوز حجب DNS.

---

## قائمة التحقق النهائية

- [ ] SQL Migration نُفذ بنجاح
- [ ] `.env` محدث بمعلومات قاعدة الإنتاج
- [ ] DNS bypass مفعل (`TELEGRAM_API_IP = 149.154.167.220`)
- [ ] اختبر `/start` على تليجرام ← يعمل
- [ ] اختبر أزرار الكشوفات (يومي/أسبوعي/شهري) ← تعمل
- [ ] اختبر التحقق من رقم الهاتف ← يطلب الرقم إن لم يكن مسجلاً
- [ ] رابط "تشغيل البوت" يظهر في القائمة الجانبية
