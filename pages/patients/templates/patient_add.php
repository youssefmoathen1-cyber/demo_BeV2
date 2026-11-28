<?php
// pages/patients/templates/patient_add.php

// التحقق من صلاحية الإضافة
if (!hasPermission('patients', 'allow_add')) {
    echo '<div class="alert alert-danger">ليس لديك صلاحية لإضافة مرضى</div>';
    return;
}

// تحديد المتغيرات
$pdo = $GLOBALS['pdo'] ?? null;
$patientId = 0; // غير مستخدم في صفحة الإضافة
$userPermissions = $_SESSION['user_permissions'] ?? [];

// جلب الإحصائيات
$totalStmt = $pdo->query("SELECT COUNT(*) FROM patients");
$totalPatients = $totalStmt ? number_format($totalStmt->fetchColumn()) : '0';

$lastStmt = $pdo->query("SELECT CONCAT(first_name, ' ', father_name, ' ', last_name) FROM patients ORDER BY id DESC LIMIT 1");
$lastPatient = $lastStmt ? $lastStmt->fetchColumn() : null;

// معالجة POST للعرض
$postData = $_POST;
?>

<div class="page-header fade-in-up">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
        <div>
            <h2><i class="bi bi-person-plus me-2"></i>إضافة مريض جديد</h2>
            <p class="mb-0 small">إضافة سجل مريض جديد إلى النظام</p>
        </div>
        <div class="d-flex gap-2">
            <a href="patients.php" class="btn btn-light">
                <i class="bi bi-arrow-right me-2"></i>العودة للقائمة
            </a>
        </div>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-8">
        <div class="form-card role-card card-item">
            <div class="card-item-header">
                <h5 class="mb-0"><i class="bi bi-pencil-square text-primary ms-2"></i>بيانات المريض</h5>
            </div>
            <div class="card-item-body">
                <form method="POST" action="patients.php?action=add" id="patientForm" class="needs-validation" novalidate>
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
                                   value="<?php echo htmlspecialchars($postData['first_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" 
                                   required maxlength="50">
                            <div class="invalid-feedback">الرجاء إدخال الاسم الأول</div>
                        </div>
                        <div class="col-md-4">
                            <label for="father_name" class="form-label">اسم الأب</label>
                            <input type="text" class="form-control" id="father_name" name="father_name" 
                                   value="<?php echo htmlspecialchars($postData['father_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" maxlength="50">
                        </div>
                        <div class="col-md-4">
                            <label for="last_name" class="form-label">الاسم الأخير <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="last_name" name="last_name" 
                                   value="<?php echo htmlspecialchars($postData['last_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" 
                                   required maxlength="50">
                            <div class="invalid-feedback">الرجاء إدخال الاسم الأخير</div>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-4">
                            <label for="national_id" class="form-label">رقم الهوية</label>
                            <input type="text" class="form-control" id="national_id" name="national_id" 
                                   value="<?php echo htmlspecialchars($postData['national_id'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" 
                                   maxlength="50" pattern="[0-9]+" title="الرجاء إدخال أرقام فقط">
                            <div class="form-text">أرقام فقط</div>
                        </div>
                        <div class="col-md-4">
                            <label for="date_of_birth" class="form-label">تاريخ الميلاد</label>
                            <input type="date" class="form-control" id="date_of_birth" name="date_of_birth" 
                                   value="<?php echo htmlspecialchars($postData['date_of_birth'] ?? '', ENT_QUOTES, 'UTF-8'); ?>"
                                   max="<?php echo date('Y-m-d'); ?>"
                                   onchange="calculateAgeFromDate()">
                        </div>
                        <div class="col-md-4">
                            <label for="age" class="form-label">العمر (سنوات)</label>
                            <input type="number" class="form-control" id="age" name="age" 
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
                                <option value="MALE" <?php echo ($postData['gender'] ?? '') === 'MALE' ? 'selected' : ''; ?>>ذكر</option>
                                <option value="FEMALE" <?php echo ($postData['gender'] ?? '') === 'FEMALE' ? 'selected' : ''; ?>>أنثى</option>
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
                                <option value="<?php echo $type; ?>" <?php echo ($postData['blood_type'] ?? '') === $type ? 'selected' : ''; ?>>
                                    <?php echo $type; ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label for="marital_status" class="form-label">الحالة الاجتماعية</label>
                            <select class="form-select" id="marital_status" name="marital_status">
                                <option value="">اختر الحالة</option>
                                <option value="SINGLE" <?php echo ($postData['marital_status'] ?? '') === 'SINGLE' ? 'selected' : ''; ?>>أعزب</option>
                                <option value="MARRIED" <?php echo ($postData['marital_status'] ?? '') === 'MARRIED' ? 'selected' : ''; ?>>متزوج</option>
                                <option value="DIVORCED" <?php echo ($postData['marital_status'] ?? '') === 'DIVORCED' ? 'selected' : ''; ?>>مطلق</option>
                                <option value="WIDOWED" <?php echo ($postData['marital_status'] ?? '') === 'WIDOWED' ? 'selected' : ''; ?>>أرمل</option>
                            </select>
                        </div>
                    </div>

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <label for="occupation" class="form-label">المهنة</label>
                            <input type="text" class="form-control" id="occupation" name="occupation" 
                                   value="<?php echo htmlspecialchars($postData['occupation'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" maxlength="100">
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
                                   value="<?php echo htmlspecialchars($postData['phone'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" 
                                   required maxlength="20">
                            <div class="invalid-feedback">الرجاء إدخال رقم الهاتف</div>
                        </div>
                        <div class="col-md-4">
                            <label for="mobile" class="form-label">الجوال</label>
                            <input type="tel" class="form-control" id="mobile" name="mobile" 
                                   value="<?php echo htmlspecialchars($postData['mobile'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" maxlength="20">
                        </div>
                        <div class="col-md-4">
                            <label for="email" class="form-label">البريد الإلكتروني</label>
                            <input type="email" class="form-control" id="email" name="email" 
                                   value="<?php echo htmlspecialchars($postData['email'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" maxlength="100">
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
                                       value="<?php echo htmlspecialchars($postData['telegram_chat_id'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" maxlength="50"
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
                            <textarea class="form-control" id="address" name="address" rows="2" maxlength="500"><?php echo htmlspecialchars($postData['address'] ?? '', ENT_QUOTES, 'UTF-8'); ?></textarea>
                        </div>
                        <div class="col-md-6">
                            <label for="city" class="form-label">المدينة</label>
                            <input type="text" class="form-control" id="city" name="city" 
                                   value="<?php echo htmlspecialchars($postData['city'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" maxlength="100">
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
                                   value="<?php echo htmlspecialchars($postData['emergency_contact_name'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" maxlength="100">
                        </div>
                        <div class="col-md-6">
                            <label for="emergency_contact_phone" class="form-label">هاتف الطوارئ</label>
                            <input type="tel" class="form-control" id="emergency_contact_phone" name="emergency_contact_phone" 
                                   value="<?php echo htmlspecialchars($postData['emergency_contact_phone'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" maxlength="20">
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
                                      placeholder="الأمراض المزمنة، العمليات الجراحية السابقة..."><?php echo htmlspecialchars($postData['medical_history'] ?? '', ENT_QUOTES, 'UTF-8'); ?></textarea>
                        </div>
                        <div class="col-md-6">
                            <label for="allergies" class="form-label">الحساسيات</label>
                            <textarea class="form-control" id="allergies" name="allergies" rows="3" 
                                      placeholder="حساسية الأدوية، الأطعمة، المواد..."><?php echo htmlspecialchars($postData['allergies'] ?? '', ENT_QUOTES, 'UTF-8'); ?></textarea>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="current_medications" class="form-label">الأدوية الحالية</label>
                        <textarea class="form-control" id="current_medications" name="current_medications" rows="2" 
                                  placeholder="الأدوية التي يتناولها المريض حالياً..."><?php echo htmlspecialchars($postData['current_medications'] ?? '', ENT_QUOTES, 'UTF-8'); ?></textarea>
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
                                   value="<?php echo htmlspecialchars($postData['insurance_provider'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" 
                                   onchange="toggleInsuranceFields()" maxlength="50">
                        </div>
                    </div>

                    <div class="row mb-3" id="insurance_section" style="display: none;">
                        <div class="col-md-6">
                            <label for="insurance_number" class="form-label">رقم التأمين</label>
                            <input type="text" class="form-control" id="insurance_number" name="insurance_number" 
                                   value="<?php echo htmlspecialchars($postData['insurance_number'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" maxlength="50">
                        </div>
                    </div>

                    <hr class="my-4">

                    <div class="d-flex gap-2 justify-content-end">
                        <button type="button" class="btn btn-light" onclick="window.location.href='patients.php'">
                            <i class="bi bi-x me-2"></i>إلغاء
                        </button>
                        <button type="submit" class="btn btn-primary" id="submitBtn">
                            <i class="bi bi-check2 me-2"></i>حفظ المريض
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card role-card card-item mb-3">
            <div class="role-card-header card-item-header bg-info">
                <i class="bi bi-info-circle me-2"></i>معلومات مهمة
            </div>
            <div class="card-body">
                <div class="alert alert-info">
                    <h6><i class="bi bi-lightbulb me-2"></i>نصائح:</h6>
                    <ul class="mb-0 ps-3">
                        <li>الحقول المميزة بـ <span class="text-danger">*</span> إجبارية</li>
                        <li>رقم المريض سيتم إنشاؤه تلقائياً</li>
                        <li>تأكد من صحة رقم الهاتف للتواصل</li>
                        <li>بيانات الحساسيات مهمة جداً للسلامة</li>
                        <li>التاريخ المرضي يساعد في التشخيص والعلاج</li>
                        <li>يمكنك إضافة معلومات التأمين لاحقاً</li>
                        <li>يمكنك إدخال العمر لحساب تاريخ الميلاد تلقائياً</li>
                    </ul>
                </div>
            </div>
        </div>

        <div class="role-card">
            <div class="role-card-header card-item-header bg-success">
                <i class="bi bi-graph-up me-2"></i>إحصائيات النظام
            </div>
            <div class="card-body">
                <div class="info-item">
                    <span class="info-label">إجمالي المرضى</span>
                    <span class="info-value-big"><?php echo $totalPatients; ?></span>
                </div>
                <div class="info-item">
                    <span class="info-label">آخر مريض</span>
                    <span class="info-value-big"><?php echo $lastPatient ? htmlspecialchars($lastPatient) : 'لا يوجد'; ?></span>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- مودال الأسماء المشابهة -->
<div class="modal fade" id="duplicateModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header" style="background:var(--warning);color:#fff;">
                <h5 class="modal-title"><i class="bi bi-exclamation-triangle ms-2"></i>أحببت ان اخبرك بانه يوجد لدي اسماء مشابهة للإسم الذي ادخلته</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>الاسم</th>
                                <th>الكنية</th>
                                <th>الهاتف</th>
                                <th>الجوال</th>
                                <th>واتساب</th>
                            </tr>
                        </thead>
                        <tbody id="duplicateTableBody"></tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer justify-content-center gap-3">
                <span class="fw-bold fs-5">هل هذا اكرر؟</span>
                <button type="button" class="btn btn-success px-4" id="confirmDuplicateYes">نعم</button>
                <button type="button" class="btn btn-danger px-4" id="confirmDuplicateNo">لا</button>
            </div>
        </div>
    </div>
</div>

<style>
#duplicateTableBody tr { cursor: pointer; }
#duplicateTableBody tr:hover { background-color: #fff3cd !important; }
#duplicateTableBody tr td:first-child { font-weight: 600; }
</style>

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

// دالة مساعدة لحساب العمر من تاريخ الميلاد عند تحميل الصفحة (إذا كان هناك تاريخ ميلاد موجود)
function initializeAgeFromDate() {
    const dateInput = document.getElementById('date_of_birth');
    if (dateInput && dateInput.value) {
        calculateAgeFromDate();
    }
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

// تهيئة العمر عند تحميل الصفحة
document.addEventListener('DOMContentLoaded', function() {
    initializeAgeFromDate();
    toggleInsuranceFields();
    initDuplicateCheck();
});

// ============================================
// كشف الأسماء المكررة
// ============================================
let duplicateTimeout = null;
let isDuplicateChecking = false;

function initDuplicateCheck() {
    const lastField = document.getElementById('last_name');
    if (lastField) lastField.addEventListener('input', onDuplicateFieldInput);
    
    document.getElementById('confirmDuplicateYes').addEventListener('click', function() {
        document.getElementById('first_name').value = '';
        document.getElementById('father_name').value = '';
        document.getElementById('last_name').value = '';
        document.getElementById('first_name').focus();
        bootstrap.Modal.getInstance(document.getElementById('duplicateModal')).hide();
    });
    
    document.getElementById('confirmDuplicateNo').addEventListener('click', function() {
        bootstrap.Modal.getInstance(document.getElementById('duplicateModal')).hide();
    });
}

function onDuplicateFieldInput() {
    const last = document.getElementById('last_name').value.trim();
    if (!last) return;
    
    if (duplicateTimeout) clearTimeout(duplicateTimeout);
    duplicateTimeout = setTimeout(function() {
        const first = document.getElementById('first_name').value.trim();
        checkDuplicates(first, last);
    }, 5500);
}

function checkDuplicates(firstName, lastName) {
    if (isDuplicateChecking) return;
    isDuplicateChecking = true;
    
    const params = new URLSearchParams();
    params.set('action', 'check_duplicates');
    if (firstName) params.set('first_name', firstName);
    if (lastName) params.set('last_name', lastName);
    
    fetch(window.location.pathname + '?' + params.toString())
        .then(function(r) { return r.json(); })
        .then(function(data) {
            if (data.duplicates && data.duplicates.length > 0) {
                fillDuplicateTable(data.duplicates);
                new bootstrap.Modal(document.getElementById('duplicateModal')).show();
            }
        })
        .catch(function(e) { console.error('Duplicate check error:', e); })
        .finally(function() { isDuplicateChecking = false; });
}

function fillDuplicateTable(duplicates) {
    const tbody = document.getElementById('duplicateTableBody');
    tbody.innerHTML = '';
    
    duplicates.forEach(function(p) {
        const tr = document.createElement('tr');
        tr.setAttribute('data-id', p.id);
        tr.addEventListener('click', function() {
            window.location.href = 'patients.php?action=view&id=' + p.id;
        });
        
        const name = (p.first_name || '') + ' ' + (p.father_name || '');
        
        const whatsLink = formatWhatsAppPhone(p.mobile || p.phone || '');
        const whatsHtml = whatsLink ? '<a href="https://wa.me/' + whatsLink + '" target="_blank" class="text-success" onclick="event.stopPropagation()"><i class="bi bi-whatsapp fs-5"></i></a>' : '<span class="text-muted">---</span>';
        
        tr.innerHTML = '<td>' + escapeHtml(name) + '</td>' +
                       '<td>' + escapeHtml(p.last_name || '---') + '</td>' +
                       '<td dir="ltr">' + escapeHtml(p.phone || '---') + '</td>' +
                       '<td dir="ltr">' + escapeHtml(p.mobile || '---') + '</td>' +
                       '<td>' + whatsHtml + '</td>';
        
        tbody.appendChild(tr);
    });
}

function formatWhatsAppPhone(phone) {
    if (!phone) return '';
    var cleaned = phone.replace(/[^0-9]/g, '');
    if (cleaned.length === 10 && cleaned.charAt(0) === '0')
        return '966' + cleaned.substring(1);
    if (cleaned.length === 9)
        return '966' + cleaned;
    return cleaned;
}

function escapeHtml(str) {
    if (!str) return '';
    var div = document.createElement('div');
    div.appendChild(document.createTextNode(str));
    return div.innerHTML;
}
</script>