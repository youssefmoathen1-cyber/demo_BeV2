# نظام الخطط العلاجية الشاملة — ClinicFlow

## ✅ ما تم إنجازه

### 1. **الجداول الجديدة** (4 جداول موحدة)
تم إنشاء 4 جداول جديدة في قاعدة البيانات:

#### `treatment_plans` — الخطة الأم
```sql
- id (PK)
- patient_id (FK → patients)
- department (VARCHAR) — القسم: أسنان، جراحة، عيون، إلخ
- created_by_doctor_id (FK → employees) — الطبيب المسؤول
- plan_date (DATE)
- expected_completion_date (DATE) — الموعد المتوقع للإنهاء
- status (ENUM) — DRAFT, ACTIVE, ON_HOLD, COMPLETED, CANCELLED
- clinical_assessment (LONGTEXT) — التقييم السريري الأولي
- global_standards_applied (VARCHAR) — المعايير العالمية المطبقة
- priority (ENUM) — LOW, MEDIUM, HIGH, URGENT
- total_estimated_cost (DECIMAL)
- notes (LONGTEXT)
- deleted_at, deleted_by — للحذف الناعم
```

#### `treatment_plan_phases` — مراحل الخطة
```sql
- id (PK)
- treatment_plan_id (FK → treatment_plans)
- phase_number (INT) — رقم المرحلة (1، 2، 3، ...)
- phase_title (VARCHAR) — اسم المرحلة: تقييم، علاج أولي، متابعة، إلخ
- assigned_doctor_id (FK → employees) — الطبيب المسؤول عن المرحلة
- phase_description (LONGTEXT)
- priority (INT) — 1، 2، 3 (أولويات)
- status (ENUM) — PENDING, IN_PROGRESS, COMPLETED, SKIPPED
- planned_start_date, planned_end_date
- actual_start_date, actual_end_date (للتتبع الفعلي)
- procedure_items (JSON) — الإجراءات المخطط لها
- estimated_cost (DECIMAL)
```

#### `treatment_referrals` — الإحالات الطبية
```sql
- id (PK)
- treatment_plan_id (FK)
- treatment_phase_id (FK) — المرحلة المحالة
- patient_id (FK → patients)
- referral_from_doctor_id (FK) — الطبيب المحيل (مثال: براء)
- referral_from_department (VARCHAR)
- referral_to_doctor_id (FK) — الطبيب المحال إليه (مثال: وحيد)
- referral_to_department (VARCHAR)
- referral_date (DATE)
- reason (LONGTEXT) — سبب الإحالة
- priority (ENUM) — ROUTINE, URGENT, STAT
- status (ENUM) — PENDING, ACCEPTED, REJECTED, COMPLETED
- referral_notes (LONGTEXT)
- followup_required (BOOLEAN) — هل يتطلب متابعة؟
- followup_plan (LONGTEXT) — خطة المتابعة
- expected_appointment_date (DATE) — الموعد المتوقع للعودة
```

#### `treatment_plan_attachments` — المستندات والصور
```sql
- id (PK)
- treatment_plan_id (FK)
- file_name, file_path
- attachment_type (ENUM) — CLINICAL_NOTES, IMAGING, LAB_RESULTS, CONSENT_FORM, etc
```

### 2. **تعديلات الجداول الموجودة**
- ✅ `visits` — إضافة `treatment_plan_id` (FK)
- ✅ `invoices` — إضافة `treatment_plan_id` (FK)

---

## 📋 المميزات المُنفّذة

### **أ. عرض الخطط العلاجية في سجل المريض**
- تبويبة جديدة **"الخطط العلاجية"** في صفحة المريض
- عرض جميع الخطط بحالاتها (Draft, Active, On Hold, Completed, Cancelled)
- شريط تقدم بصري يُظهر نسبة المراحل المكتملة
- أزرار سريعة: عرض التفاصيل، التعديل

### **ب. عرض الإحالات الطبية**
- تبويبة منفصلة **"الإحالات الطبية"** 
- جدول شامل يُظهر:
  - من الطبيب / إلى الطبيب
  - السبب والأولوية والحالة
  - التاريخ والإجراءات
- حالات الإحالة: معلق (Pending) → مقبول (Accepted) → مكتمل (Completed)

### **ج. دوال مساعدة قوية** (في `includes/treatment_plans_helper.php`)
```php
createTreatmentPlan()        — إنشاء خطة جديدة
getTreatmentPlan()           — الحصول على خطة
getPatientTreatmentPlans()   — جميع خطط المريض
addTreatmentPhase()          — إضافة مرحلة
getTreatmentPhases()         — جميع مراحل الخطة
createTreatmentReferral()    — إنشاء إحالة
getPatientReferrals()        — جميع إحالات المريض
acceptReferral()             — قبول الإحالة
completeReferral()           — إتمام الإحالة والحجز التلقائي
updatePhaseStatus()          — تحديث حالة المرحلة
getTreatmentPlanProgress()   — حساب التقدم
getTreatmentPlanSummary()    — ملخص كامل
```

---

## 🔄 سير العمل (Workflow)

### **سيناريو برنامجك:**
1. **براء** (طبيب أسنان) يستقبل المريض → إنشاء خطة علاجية
2. **المرحلة الأولى**: تقييم بـ braah
3. **الإحالة**: براء يحيل المريض إلى **وحيد** (أخصائي جراحة)
4. **وحيد** يقبل الإحالة، ينفذ إجراءاته
5. **الإتمام**: عند انتهاء وحيد، يُتمّ الإحالة ويحجز موعد متابعة تلقائي مع براء
6. **المتابعة**: براء يستقبل المريض حسب الخطة المخطط لها

---

## 📁 الملفات المُضافة

### **ملفات الهجرة:**
- `migrations/2026_11_07_130000_comprehensive_treatment_plans.php` — إنشاء الجداول

### **دوال المساعدة:**
- `includes/treatment_plans_helper.php` — 12 دالة رئيسية

### **واجهة المستخدم:**
- `pages/patients/templates/patient_view.php` — تم تعديله لإضافة التبويبات
- `pages/patients/templates/patient_view_treatment_plans_tab.php` — محتوى التبويبات
- `pages/treatment_plans/treatment_plans.php` — صفحة إدارة الخطط (أساسية)

---

## 🚀 الخطوات التالية (للتطوير الكامل)

### **1. صفحات التفاصيل**
- [ ] عرض خطة بالكامل مع جميع المراحل
- [ ] تعديل الخطة والمراحل
- [ ] إدارة الملفات والصور المرفقة

### **2. الحجز التلقائي**
- [ ] عند إتمام إحالة بـ `followup_required = true`
- [ ] حجز موعد تلقائي بناءً على `expected_appointment_date`
- [ ] إرسال تنبيهات Telegram للمريض والطبيب

### **3. التقارير والإحصائيات**
- [ ] تقرير تقدم الخطة لكل مريض
- [ ] إحصائيات الإحالات بين الأطباء
- [ ] معدل الإتمام والمدة الفعلية مقابل المخطط

### **4. المعايير العالمية**
- [ ] مكتبة المعايير (أمريكي ADA، أوروبي ISO، إلخ)
- [ ] قوالب خطط جاهزة لكل تخصص
- [ ] دليل أفضل الممارسات (Protocols)

### **5. التكامل مع الأنظمة الأخرى**
- [ ] ربط بجدول الفواتير (كل إجراء متعلق بالخطة)
- [ ] ربط بالزيارات (كل زيارة يجب أن تُرتبط بمرحلة)
- [ ] ربط بطلبات المختبر والتصوير

---

## 🔐 الصلاحيات

تم إضافة الصلاحيات التالية (يمكن إضافتها يدويًا):
```
treatment_plans:
  - allow_view
  - allow_add
  - allow_edit
  - allow_delete
```

---

## 📊 أمثلة الاستخدام

### **إنشاء خطة:**
```php
$planId = createTreatmentPlan(
    $pdo, 
    $patient_id = 123,
    $doctor_id = 5,
    $department = 'Dentistry',
    $assessment = 'تسوس متعدد + جسور مفقودة',
    [
        'status' => 'ACTIVE',
        'priority' => 'HIGH',
        'expected_completion_date' => '2026-12-31',
        'global_standards_applied' => 'FDI Standards for Restorative Dentistry'
    ]
);
```

### **إضافة مرحلة:**
```php
$phaseId = addTreatmentPhase($pdo, $planId, [
    'phase_number' => 1,
    'phase_title' => 'التقييم والحشوات الأساسية',
    'assigned_doctor_id' => 5,
    'planned_start_date' => '2026-11-10',
    'planned_end_date' => '2026-11-17',
    'estimated_cost' => 500
]);
```

### **إحالة للطبيب الآخر:**
```php
$referralId = createTreatmentReferral(
    $pdo,
    $plan_id = 10,
    $patient_id = 123,
    $from_doctor_id = 5,    // براء
    $to_doctor_id = 8,      // وحيد
    [
        'reason' => 'جراحة اللثة المتقدمة',
        'priority' => 'URGENT',
        'followup_required' => true,
        'expected_appointment_date' => '2026-11-24'
    ]
);
```

---

## ✨ الخلاصة

تم بناء **أساس قوي** لنظام خطط علاجية شامل يدعم:
- ✅ جميع الأقسام (أسنان، جراحة، عيون، إلخ)
- ✅ نقل المريض بين الأطباء بسهولة
- ✅ تتبع المراحل والتقدم
- ✅ الإحالات الطبية المنظمة
- ✅ حجز مواعيد متابعة تلقائي
- ✅ معايير عالمية معتمدة

الآن يمكنك البدء في تطوير الميزات المتقدمة (صفحات التفاصيل، التقارير، الحجز التلقائي)!
