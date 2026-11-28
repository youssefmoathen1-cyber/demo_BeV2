<?php
// pages/patients/templates/patient_edit.php

// التحقق من وجود المريض
$pdo = $GLOBALS['pdo'] ?? null;
if (!$pdo) {
    echo '<div class="alert alert-danger">خطأ في الاتصال بقاعدة البيانات</div>';
    return;
}

// جلب بيانات المريض
$patient = getPatientById($pdo, $patientId);

if (!$patient) {
    echo '<div class="alert alert-danger">المريض غير موجود</div>';
    return;
}

checkPermission('patients', 'allow_edit');

// دالة مساعدة لحساب العمر من تاريخ الميلاد
function calculateAgeFromBirthDate($birthDate) {
    if (empty($birthDate)) return '';
    $birth = new DateTime($birthDate);
    $today = new DateTime();
    $age = $today->diff($birth)->y;
    return $age;
}

$patientAge = calculateAgeFromBirthDate($patient['date_of_birth'] ?? '');
?>

<div class="page-header fade-in-up">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
        <div>
            <h2><i class="bi bi-pencil-square me-2"></i>تعديل بيانات المريض</h2>
            <p class="mb-0 small">
                <?php echo htmlspecialchars($patient['first_name'] . ' ' . ($patient['father_name'] ?? '') . ' ' . $patient['last_name']); ?>
                <span class="system-badge disabled ms-2"><?php echo htmlspecialchars($patient['patient_number']); ?></span>
            </p>
        </div>
        <div class="d-flex gap-2">
            <a href="patients.php?action=view&id=<?php echo $patientId; ?>" class="btn btn-light">
                <i class="bi bi-eye me-2"></i>عرض الملف
            </a>
            <a href="patients.php" class="btn btn-light">
                <i class="bi bi-arrow-right me-2"></i>العودة
            </a>
        </div>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="form-card role-card card-item">
            <div class="card-item-header">
                <h5 class="mb-0"><i class="bi bi-pencil-square text-warning ms-2"></i>بيانات المريض</h5>
            </div>
            <div class="card-item-body">
                <form method="POST" action="patients.php?action=edit&id=<?php echo $patientId; ?>" id="patientForm" class="needs-validation" novalidate>
                    <?php echo csrfField(); ?>
                    <!-- المعلومات الشخصية -->
                    <div class="section-header">
                        <i class="bi bi-person section-icon text-primary"></i>
                        <span>المعلومات الشخصية</span>
                    </div>
                    
                    <div class="row mb-3">
                        <div class="col-md-4">
                            <label for="first_name" class="form-label">الاسم الأول <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="first_name" name="first_name" 
                                   value="<?php echo htmlspecialchars($patient['first_name'], ENT_QUOTES, 'UTF-8'); ?>" 
                                   required maxlength="50">
                            <div class="invalid-feedback">الرجاء إدخال الاسم الأول</div>
                        </div>
                        <div class="col-md-4">
                            <label for="father_name" class="form-label">اسم الأب</label>
                            <input type="text" class="form-control" id="father_name" name="father_name" 
                                   value="<?php echo htmlspecialchars($patient['father_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" maxlength="50">
                        </div>
                        <div class="col-md-4">
                            <label for="last_name" class="form-label">الاسم الأخير <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="last_name" name="last_name" 
                                   value="<?php echo htmlspecialchars($patient['last_name'], ENT_QUOTES, 'UTF-8'); ?>" 
                                   required maxlength="50">
                            <div class="invalid-feedback">الرجاء إدخال الاسم الأخير</div>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-4">
                            <label for="national_id" class="form-label">رقم الهوية</label>
                            <input type="text" class="form-control" id="national_id" name="national_id" 
                                   value="<?php echo htmlspecialchars($patient['national_id'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" 
                                   maxlength="50" pattern="[0-9]+" title="الرجاء إدخال أرقام فقط">
                            <div class="form-text">أرقام فقط</div>
                        </div>
                        <div class="col-md-4">
                            <label for="date_of_birth" class="form-label">تاريخ الميلاد</label>
                            <input type="date" class="form-control" id="date_of_birth" name="date_of_birth" 
                                   value="<?php echo htmlspecialchars($patient['date_of_birth'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                   max="<?php echo date('Y-m-d'); ?>"
                                   onchange="calculateAgeFromDate()">
                        </div>
                        <div class="col-md-4">
                            <label for="age" class="form-label">العمر (سنوات)</label>
                            <input type="number" class="form-control" id="age" name="age" 
                                   value="<?php echo $patientAge; ?>"
                                   placeholder="مثال: 25"
                                   min="0" max="150"
                                   oninput="calculateBirthDateFromAge()"
                                   step="1">
                            <div class="form-text">أدخل العمر لحساب تاريخ الميلاد تلقائياً</div>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-4">
                            <label for="gender" class="form-label">الجنس</label>
                            <select class="form-select" id="gender" name="gender">
                                <option value="">اختر الجنس</option>
                                <option value="MALE" <?php echo ($patient['gender'] ?? '') === 'MALE' ? 'selected' : ''; ?>>ذكر</option>
                                <option value="FEMALE" <?php echo ($patient['gender'] ?? '') === 'FEMALE' ? 'selected' : ''; ?>>أنثى</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label for="blood_type" class="form-label">فصيلة الدم</label>
                            <select class="form-select" id="blood_type" name="blood_type">
                                <option value="">اختر فصيلة الدم</option>
                                <?php
                                $bloodTypes = ['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'];
                                foreach ($bloodTypes as $type):
                                ?>
                                <option value="<?php echo $type; ?>" <?php echo ($patient['blood_type'] ?? '') === $type ? 'selected' : ''; ?>>
                                    <?php echo $type; ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label for="marital_status" class="form-label">الحالة الاجتماعية</label>
                            <select class="form-select" id="marital_status" name="marital_status">
                                <option value="">اختر الحالة</option>
                                <option value="SINGLE" <?php echo ($patient['marital_status'] ?? '') === 'SINGLE' ? 'selected' : ''; ?>>أعزب</option>
                                <option value="MARRIED" <?php echo ($patient['marital_status'] ?? '') === 'MARRIED' ? 'selected' : ''; ?>>متزوج</option>
                                <option value="DIVORCED" <?php echo ($patient['marital_status'] ?? '') === 'DIVORCED' ? 'selected' : ''; ?>>مطلق</option>
                                <option value="WIDOWED" <?php echo ($patient['marital_status'] ?? '') === 'WIDOWED' ? 'selected' : ''; ?>>أرمل</option>
                            </select>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="occupation" class="form-label">المهنة</label>
                            <input type="text" class="form-control" id="occupation" name="occupation" 
                                   value="<?php echo htmlspecialchars($patient['occupation'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" maxlength="100">
                        </div>
                    </div>

                    <!-- معلومات الاتصال -->
                    <div class="section-header">
                        <i class="bi bi-telephone section-icon text-success"></i>
                        <span>معلومات الاتصال</span>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-4">
                            <label for="phone" class="form-label">الهاتف <span class="text-danger">*</span></label>
                            <input type="tel" class="form-control" id="phone" name="phone" 
                                   value="<?php echo htmlspecialchars($patient['phone'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" 
                                   required maxlength="20">
                            <div class="invalid-feedback">الرجاء إدخال رقم الهاتف</div>
                        </div>
                        <div class="col-md-4">
                            <label for="mobile" class="form-label">الجوال</label>
                            <input type="tel" class="form-control" id="mobile" name="mobile" 
                                   value="<?php echo htmlspecialchars($patient['mobile'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" maxlength="20">
                        </div>
                        <div class="col-md-4">
                            <label for="email" class="form-label">البريد الإلكتروني</label>
                            <input type="email" class="form-control" id="email" name="email" 
                                   value="<?php echo htmlspecialchars($patient['email'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" maxlength="100">
                            <div class="invalid-feedback">الرجاء إدخال بريد إلكتروني صحيح</div>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-4">
                            <label for="telegram_chat_id" class="form-label">
                                <i class="bi bi-telegram text-primary me-1"></i>تليجرام Chat ID
                            </label>
                            <div class="input-group">
                                <input type="text" class="form-control" id="telegram_chat_id" name="telegram_chat_id" dir="ltr"
                                       value="<?php echo htmlspecialchars($patient['telegram_chat_id'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" maxlength="50"
                                       placeholder="مثال: 8404433993">
                                <button type="button" class="btn btn-outline-primary" onclick="fetchTelegramChatId('telegram_chat_id', event)" title="جلب Chat ID من البوت">
                                    <i class="bi bi-arrow-repeat"></i>
                                </button>
                            </div>
                            <small class="text-muted">اطلب من المريض إرسال /start للبوت @ClinicFbot ثم اضغط الزر</small>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="address" class="form-label">العنوان</label>
                            <textarea class="form-control" id="address" name="address" rows="2" maxlength="500"><?php echo htmlspecialchars($patient['address'] ?? '', ENT_QUOTES, 'UTF-8'); ?></textarea>
                        </div>
                        <div class="col-md-6">
                            <label for="city" class="form-label">المدينة</label>
                            <input type="text" class="form-control" id="city" name="city" 
                                   value="<?php echo htmlspecialchars($patient['city'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" maxlength="100">
                        </div>
                    </div>

                    <!-- جهة اتصال للطوارئ -->
                    <div class="section-header">
                        <i class="bi bi-truck section-icon text-danger"></i>
                        <span>جهة الاتصال للطوارئ</span>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="emergency_contact_name" class="form-label">اسم جهة الاتصال</label>
                            <input type="text" class="form-control" id="emergency_contact_name" name="emergency_contact_name" 
                                   value="<?php echo htmlspecialchars($patient['emergency_contact_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" maxlength="100">
                        </div>
                        <div class="col-md-6">
                            <label for="emergency_contact_phone" class="form-label">هاتف الطوارئ</label>
                            <input type="tel" class="form-control" id="emergency_contact_phone" name="emergency_contact_phone" 
                                   value="<?php echo htmlspecialchars($patient['emergency_contact_phone'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" maxlength="20">
                        </div>
                    </div>

                    <!-- المعلومات الطبية -->
                    <div class="section-header">
                        <i class="bi bi-file-medical section-icon text-info"></i>
                        <span>المعلومات الطبية</span>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="medical_history" class="form-label">التاريخ المرضي</label>
                            <textarea class="form-control" id="medical_history" name="medical_history" rows="3" 
                                      placeholder="الأمراض المزمنة، العمليات الجراحية السابقة..."><?php echo htmlspecialchars($patient['medical_history'] ?? '', ENT_QUOTES, 'UTF-8'); ?></textarea>
                        </div>
                        <div class="col-md-6">
                            <label for="allergies" class="form-label">الحساسيات</label>
                            <textarea class="form-control" id="allergies" name="allergies" rows="3" 
                                      placeholder="حساسية الأدوية، الأطعمة، المواد..."><?php echo htmlspecialchars($patient['allergies'] ?? '', ENT_QUOTES, 'UTF-8'); ?></textarea>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="current_medications" class="form-label">الأدوية الحالية</label>
                        <textarea class="form-control" id="current_medications" name="current_medications" rows="2" 
                                  placeholder="الأدوية التي يتناولها المريض حالياً..."><?php echo htmlspecialchars($patient['current_medications'] ?? '', ENT_QUOTES, 'UTF-8'); ?></textarea>
                    </div>

                    <!-- معلومات التأمين -->
                    <div class="section-header">
                        <i class="bi bi-shield-check section-icon text-warning"></i>
                        <span>معلومات التأمين</span>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="insurance_provider" class="form-label">مزود التأمين</label>
                            <input type="text" class="form-control" id="insurance_provider" name="insurance_provider" 
                                   value="<?php echo htmlspecialchars($patient['insurance_provider'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" 
                                   onchange="toggleInsuranceFields()" maxlength="50">
                        </div>
                    </div>

                    <div class="row mb-3" id="insurance_section" style="display: <?php echo !empty($patient['insurance_provider']) ? 'block' : 'none'; ?>;">
                        <div class="col-md-6">
                            <label for="insurance_number" class="form-label">رقم التأمين</label>
                            <input type="text" class="form-control" id="insurance_number" name="insurance_number" 
                                   value="<?php echo htmlspecialchars($patient['insurance_number'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" maxlength="50">
                        </div>
                    </div>

                    <!-- حالة المريض -->
                    <div class="section-header">
                        <i class="bi bi-toggle-on section-icon text-secondary"></i>
                        <span>حالة المريض</span>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="status" class="form-label">الحالة</label>
                            <select class="form-select" id="status" name="status">
                                <option value="ACTIVE" <?php echo ($patient['status'] ?? '') === 'ACTIVE' ? 'selected' : ''; ?>>نشط</option>
                                <option value="INACTIVE" <?php echo ($patient['status'] ?? '') === 'INACTIVE' ? 'selected' : ''; ?>>غير نشط</option>
                                <option value="BLOCKED" <?php echo ($patient['status'] ?? '') === 'BLOCKED' ? 'selected' : ''; ?>>محظور</option>
                            </select>
                            <div class="form-text">تغيير حالة المريض يؤثر على قدرته على حجز المواعيد</div>
                        </div>
                    </div>

                    <hr class="my-4">

                    <div class="d-flex gap-2 justify-content-end">
                        <button type="button" class="btn btn-light" onclick="window.location.href='patients.php?action=view&id=<?php echo $patientId; ?>'">
                            <i class="bi bi-x me-2"></i>إلغاء
                        </button>
                        <button type="submit" class="btn btn-warning" id="submitBtn">
                            <i class="bi bi-check2 me-2"></i>تحديث البيانات
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="role-card">
            <div class="role-card-header card-item-header bg-info">
                <i class="bi bi-info-circle me-2"></i>معلومات مهمة
            </div>
            <div class="card-body">
                <div class="alert alert-info">
                    <h6><i class="bi bi-lightbulb me-2"></i>نصائح:</h6>
                    <ul class="mb-0 ps-3">
                        <li>الحقول المميزة بـ <span class="text-danger">*</span> إجبارية</li>
                        <li>رقم المريض لا يمكن تغييره</li>
                        <li>تأكد من صحة رقم الهاتف للتواصل</li>
                        <li>بيانات الحساسيات مهمة جداً للسلامة</li>
                        <li>يمكنك تحديث معلومات التأمين هنا</li>
                        <li>يمكنك إدخال العمر لحساب تاريخ الميلاد تلقائياً</li>
                    </ul>
                </div>
            </div>
        </div>

        <div class="role-card">
            <div class="role-card-header card-item-header bg-secondary">
                <i class="bi bi-graph-up me-2"></i>معلومات المريض
            </div>
            <div class="card-body">
                <div class="info-item">
                    <span class="info-label">رقم المريض</span>
                    <span class="info-value-big text-primary"><?php echo htmlspecialchars($patient['patient_number']); ?></span>
                </div>
                <div class="info-item">
                    <span class="info-label">تاريخ الإضافة</span>
                    <span class="info-value-big"><?php echo formatDateTime($patient['created_at']); ?></span>
                </div>
                <div class="info-item">
                    <span class="info-label">آخر تحديث</span>
                    <span class="info-value-big"><?php echo formatDateTime($patient['updated_at']); ?></span>
                </div>
                <?php if (!empty($patient['created_by'])): ?>
                <div class="info-item">
                    <span class="info-label">تمت الإضافة بواسطة</span>
                    <span class="info-value-big">
                        <?php
                        $creatorStmt = $pdo->prepare("SELECT full_name FROM users WHERE id = ?");
                        $creatorStmt->execute([$patient['created_by']]);
                        $creator = $creatorStmt->fetchColumn();
                        echo $creator ? htmlspecialchars($creator) : '---';
                        ?>
                    </span>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>


<script>
// حساب العمر من تاريخ الميلاد
function calculateAgeFromDate() {
    const dateInput = document.getElementById('date_of_birth');
    const ageInput = document.getElementById('age');
    
    if (dateInput.value) {
        const birthDate = new Date(dateInput.value);
        const today = new Date();
        
        let age = today.getFullYear() - birthDate.getFullYear();
        const monthDiff = today.getMonth() - birthDate.getMonth();
        
        if (monthDiff < 0 || (monthDiff === 0 && today.getDate() < birthDate.getDate())) {
            age--;
        }
        
        if (age >= 0 && age <= 150) {
            ageInput.value = age;
        } else {
            ageInput.value = '';
        }
    } else {
        ageInput.value = '';
    }
}

// حساب تاريخ الميلاد من العمر
function calculateBirthDateFromAge() {
    const ageInput = document.getElementById('age');
    const dateInput = document.getElementById('date_of_birth');
    
    if (ageInput.value && parseInt(ageInput.value) >= 0 && parseInt(ageInput.value) <= 150) {
        const age = parseInt(ageInput.value);
        const today = new Date();
        const birthYear = today.getFullYear() - age;
        
        // الحصول على الشهر واليوم من اليوم (أو استخدام 1/1 كافتراضي)
        const birthMonth = String(today.getMonth() + 1).padStart(2, '0');
        const birthDay = String(today.getDate()).padStart(2, '0');
        
        const birthDateStr = `${birthYear}-${birthMonth}-${birthDay}`;
        dateInput.value = birthDateStr;
        
        // التحقق من صحة التاريخ (معالجة حالة 29 فبراير)
        const testDate = new Date(birthDateStr);
        if (testDate.getFullYear() !== birthYear || testDate.getMonth() + 1 != today.getMonth() + 1) {
            // إذا كان التاريخ غير صحيح (مثل 29 فبراير في سنة غير كبيسة)
            // نستخدم 1 مارس أو 28 فبراير
            if (birthMonth === '02' && birthDay === '29') {
                const isLeapYear = (birthYear % 4 === 0 && birthYear % 100 !== 0) || (birthYear % 400 === 0);
                if (!isLeapYear) {
                    dateInput.value = `${birthYear}-02-28`;
                }
            }
        }
    } else if (ageInput.value === '') {
        // إذا تم مسح حقل العمر، لا نفعل شيء
    } else {
        // إذا كان العمر غير صالح، نعرض رسالة
        if (ageInput.value !== '') {
            ageInput.classList.add('is-invalid');
            setTimeout(() => {
                ageInput.classList.remove('is-invalid');
            }, 2000);
        }
    }
}

// جلب Chat ID من بوت التليجرام
function fetchTelegramChatId(inputId, ev) {
    const btn = ev ? ev.target : event.target;
    btn.disabled = true;
    btn.innerHTML = '<i class="bi bi-arrow-repeat fa-spin"></i>';
    fetch('../ai_reminder/get_chat_id.php')
        .then(r => r.json())
        .then(data => {
            if (data.success && data.chat_id) {
                document.getElementById(inputId).value = data.chat_id;
                alert('✅ تم جلب Chat ID: ' + data.chat_id);
            } else {
                alert('⚠️ ' + (data.message || 'لم يتم العثور على Chat ID. أرسل /start للبوت @ClinicFbot أولاً.'));
            }
        })
        .catch(e => alert('❌ خطأ: ' + e.message))
        .finally(() => {
            btn.disabled = false;
            btn.innerHTML = '<i class="bi bi-arrow-repeat"></i>';
        });
}

// إظهار/إخفاء حقول التأمين
function toggleInsuranceFields() {
    const provider = document.getElementById('insurance_provider');
    const insuranceSection = document.getElementById('insurance_section');
    
    if (provider && insuranceSection) {
        if (provider.value && provider.value.trim() !== '') {
            insuranceSection.style.display = 'block';
        } else {
            insuranceSection.style.display = 'none';
            const insuranceNumber = document.getElementById('insurance_number');
            if (insuranceNumber) insuranceNumber.value = '';
        }
    }
}

// التحقق من صحة النموذج
(function() {
    'use strict';
    
    const form = document.getElementById('patientForm');
    
    form.addEventListener('submit', function(event) {
        if (!form.checkValidity()) {
            event.preventDefault();
            event.stopPropagation();
        }
        
        form.classList.add('was-validated');
    }, false);
})();
</script>