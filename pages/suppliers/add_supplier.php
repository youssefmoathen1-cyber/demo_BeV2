<?php
/**
 * صفحة إضافة مورد جديد - ClinicFlow System
 * الإصدار: 2.1.0
 * آخر تحديث: 2026-03-26
 */

// ==================== إعدادات الصفحة الأساسية ====================
require_once '../../config/config.php';

// التحقق من صلاحية الإضافة
checkPermission('suppliers', 'allow_add');

// معلومات العيادة
$clinic_info = getClinicInfo($pdo);

// ==================== دوال مساعدة ====================

/**
 * توليد رمز مورد فريد
 */
function generateSupplierCode($pdo) {
    $year = date('Y');
    $stmt = $pdo->prepare("
        SELECT COUNT(*) as count 
        FROM suppliers 
        WHERE supplier_code LIKE ?
    ");
    $stmt->execute(["SUP-{$year}-%"]);
    $count = $stmt->fetchColumn() + 1;
    return "SUP-{$year}-" . str_pad($count, 4, '0', STR_PAD_LEFT);
}

/**
 * ترجمة نوع المورد
 */
function translateSupplierTypeSelect($type) {
    $translations = [
        'LAB'       => 'مخبر',
        'MATERIAL'  => 'مواد طبية',
        'EQUIPMENT' => 'معدات',
        'SERVICE'   => 'خدمات',
        'OTHER'     => 'أخرى'
    ];
    return $translations[$type] ?? $type;
}

// ==================== معالجة إرسال النموذج ====================
$error = '';
$success = '';
$supplier_code = generateSupplierCode($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $supplier_code = $_POST['supplier_code'] ?? generateSupplierCode($pdo);
    $supplier_name = trim($_POST['supplier_name'] ?? '');
    $supplier_name_ar = trim($_POST['supplier_name_ar'] ?? '');
    $supplier_type = $_POST['supplier_type'] ?? 'OTHER';
    $contact_person = trim($_POST['contact_person'] ?? '');
    $phone = trim($_POST['phone'] ?? '');
    $mobile = trim($_POST['mobile'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $address = trim($_POST['address'] ?? '');
    $tax_number = trim($_POST['tax_number'] ?? '');
    $account_number = trim($_POST['account_number'] ?? '');
    $payment_terms = (int)($_POST['payment_terms'] ?? 30);
    $credit_limit = (float)($_POST['credit_limit'] ?? 0);
    $notes = trim($_POST['notes'] ?? '');
    $is_active = isset($_POST['is_active']) ? 1 : 0;
    
    // التحقق من صحة البيانات
    if (empty($supplier_name)) {
        $error = "الرجاء إدخال اسم المورد";
    } elseif (empty($supplier_type)) {
        $error = "الرجاء اختيار نوع المورد";
    } else {
        try {
            // التحقق من عدم وجود رمز مكرر
            $stmt = $pdo->prepare("
                SELECT COUNT(*) FROM suppliers 
                WHERE supplier_code = ? AND deleted_at IS NULL
            ");
            $stmt->execute([$supplier_code]);
            if ($stmt->fetchColumn() > 0) {
                $supplier_code = generateSupplierCode($pdo);
            }
            
            // التحقق من عدم وجود اسم مكرر
            $stmt = $pdo->prepare("
                SELECT COUNT(*) FROM suppliers 
                WHERE supplier_name = ? AND deleted_at IS NULL
            ");
            $stmt->execute([$supplier_name]);
            if ($stmt->fetchColumn() > 0) {
                $error = "يوجد مورد بنفس الاسم بالفعل";
            } else {
                // إدراج المورد
                $stmt = $pdo->prepare("
                    INSERT INTO suppliers (
                        supplier_code, supplier_name, supplier_name_ar, supplier_type,
                        contact_person, phone, mobile, email, address,
                        tax_number, account_number, payment_terms, credit_limit,
                        notes, is_active, created_at, created_by
                    ) VALUES (
                        ?, ?, ?, ?,
                        ?, ?, ?, ?, ?,
                        ?, ?, ?, ?,
                        ?, ?, NOW(), ?
                    )
                ");
                
                $stmt->execute([
                    $supplier_code, $supplier_name, $supplier_name_ar, $supplier_type,
                    $contact_person, $phone, $mobile, $email, $address,
                    $tax_number, $account_number, $payment_terms, $credit_limit,
                    $notes, $is_active, $_SESSION['user_id']
                ]);
                
                $supplier_id = $pdo->lastInsertId();
                
                // تسجيل في سجل التدقيق
                if (function_exists('logAudit')) {
                    logAudit($pdo, 'INSERT', 'suppliers', $supplier_id, null, [
                        'supplier_code' => $supplier_code,
                        'supplier_name' => $supplier_name,
                        'supplier_type' => $supplier_type
                    ]);
                }
                
                $success = "تم إضافة المورد بنجاح. رمز المورد: {$supplier_code}";
                
                // إعادة توجيه بعد 2 ثانية
                header("refresh:2;url=suppliers.php");
            }
            
        } catch (PDOException $e) {
            $error = "حدث خطأ في قاعدة البيانات: ";
            error_log("خطأ في إضافة مورد: " . $e->getMessage());
        }
    }
}

// قائمة أنواع الموردين
$supplier_types = [
    'LAB' => 'مخبر',
    'MATERIAL' => 'مواد طبية',
    'EQUIPMENT' => 'معدات',
    'SERVICE' => 'خدمات',
    'OTHER' => 'أخرى'
];
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>إضافة مورد جديد | <?php echo htmlspecialchars($clinic_info['name_ar'] ?? 'ClinicFlow'); ?></title>
    
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.rtl.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css" rel="stylesheet">

</head>
<body>

<?php include '../../includes/header.php'; ?>

<div class="container-fluid py-4 px-3 px-md-4">
    

    <?php if ($error): ?>
    <div class="alert alert-danger alert-dismissible fade show" role="alert">
        <i class="bi bi-exclamation-triangle-fill me-2"></i> <?php echo htmlspecialchars($error); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <?php endif; ?>

    <?php if ($success): ?>
    <div class="alert alert-success alert-dismissible fade show" role="alert">
        <i class="bi bi-check-circle-fill me-2"></i> <?php echo htmlspecialchars($success); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <?php endif; ?>

    <form method="POST" id="supplierForm" enctype="multipart/form-data">
        <div class="row g-4">
            <!-- العمود الأيمن - معلومات أساسية -->
            <div class="col-lg-6">
                <div class="glass-card">
                    <div class="p-4">
                        <h5 class="mb-3"><i class="bi bi-info-circle me-2"></i> معلومات أساسية</h5>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label required">رمز المورد</label>
                                <div class="input-group">
                                    <input type="text" class="form-control" name="supplier_code" 
                                           value="<?php echo htmlspecialchars($supplier_code); ?>" readonly>
                                    <button type="button" class="btn btn-light" onclick="generateNewCode()" title="توليد رمز جديد">
                                        <i class="bi bi-arrow-repeat"></i>
                                    </button>
                                </div>
                                <small class="text-muted">رمز فريد للمورد</small>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label required">نوع المورد</label>
                                <select class="form-select" name="supplier_type" required>
                                    <option value="">اختر نوع المورد...</option>
                                    <?php foreach ($supplier_types as $value => $label): ?>
                                    <option value="<?php echo $value; ?>" <?php echo ($_POST['supplier_type'] ?? '') == $value ? 'selected' : ''; ?>>
                                        <?php echo $label; ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label required">اسم المورد (بالعربية)</label>
                            <input type="text" class="form-control" name="supplier_name_ar" 
                                   value="<?php echo htmlspecialchars($_POST['supplier_name_ar'] ?? ''); ?>" 
                                   placeholder="مثال: شركة الباشا للمواد الطبية" required>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">اسم المورد (بالإنجليزية)</label>
                            <input type="text" class="form-control" name="supplier_name" 
                                   value="<?php echo htmlspecialchars($_POST['supplier_name'] ?? ''); ?>" 
                                   placeholder="مثال: Al Bash Medical Supplies">
                            <small class="text-muted">اختياري، يستخدم في الفواتير الإنجليزية</small>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">جهة الاتصال</label>
                            <input type="text" class="form-control" name="contact_person" 
                                   value="<?php echo htmlspecialchars($_POST['contact_person'] ?? ''); ?>" 
                                   placeholder="اسم الشخص المسؤول عن التواصل">
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">رقم الهاتف</label>
                                <input type="tel" class="form-control" name="phone" 
                                       value="<?php echo htmlspecialchars($_POST['phone'] ?? ''); ?>" 
                                       placeholder="مثال: 0112345678">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">رقم المحمول</label>
                                <input type="tel" class="form-control" name="mobile" 
                                       value="<?php echo htmlspecialchars($_POST['mobile'] ?? ''); ?>" 
                                       placeholder="مثال: 0999123456">
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">البريد الإلكتروني</label>
                            <input type="email" class="form-control" name="email" 
                                   value="<?php echo htmlspecialchars($_POST['email'] ?? ''); ?>" 
                                   placeholder="example@company.com">
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">العنوان</label>
                            <textarea class="form-control" name="address" rows="2" 
                                      placeholder="العنوان الكامل للمورد"><?php echo htmlspecialchars($_POST['address'] ?? ''); ?></textarea>
                        </div>
                    </div>
                </div>
            </div>
            
            <!-- العمود الأيسر - معلومات مالية وتجارية -->
            <div class="col-lg-6">
                <div class="glass-card">
                    <div class="p-4">
                        <h5 class="mb-3"><i class="bi bi-building me-2"></i> معلومات تجارية</h5>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">الرقم الضريبي</label>
                                <input type="text" class="form-control" name="tax_number" 
                                       value="<?php echo htmlspecialchars($_POST['tax_number'] ?? ''); ?>" 
                                       placeholder="الرقم الضريبي للمورد">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">رقم الحساب البنكي</label>
                                <input type="text" class="form-control" name="account_number" 
                                       value="<?php echo htmlspecialchars($_POST['account_number'] ?? ''); ?>" 
                                       placeholder="رقم الحساب البنكي">
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">شروط الدفع (أيام)</label>
                                <input type="number" class="form-control" name="payment_terms" 
                                       value="<?php echo htmlspecialchars($_POST['payment_terms'] ?? 30); ?>" 
                                       placeholder="30">
                                <small class="text-muted">عدد أيام السماح للدفع</small>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">حد الائتمان</label>
                                <div class="input-group">
                                    <input type="number" step="0.01" class="form-control" name="credit_limit" 
                                           value="<?php echo htmlspecialchars($_POST['credit_limit'] ?? 0); ?>" 
                                           placeholder="0.00">
                                    <span class="input-group-text">USD</span>
                                </div>
                                <small class="text-muted">الحد الأقصى للدين المسموح به (0 = غير محدود)</small>
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="is_active" id="is_active" 
                                       value="1" <?php echo (isset($_POST['is_active']) && $_POST['is_active'] == 1) || !isset($_POST['is_active']) ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="is_active">
                                    <i class="bi bi-check-circle-fill text-success me-1"></i> نشط
                                </label>
                                <small class="text-muted d-block">في حالة عدم النشاط، لن يظهر المورد في القوائم</small>
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">ملاحظات إضافية</label>
                            <textarea class="form-control" name="notes" rows="3" 
                                      placeholder="أي معلومات إضافية عن المورد..."><?php echo htmlspecialchars($_POST['notes'] ?? ''); ?></textarea>
                        </div>
                        
                        <div class="info-card mt-3">
                            <div class="d-flex align-items-center gap-2 mb-2">
                                <i class="bi bi-info-circle-fill text-primary"></i>
                                <strong class="text-primary">معلومات هامة</strong>
                            </div>
                            <ul class="small text-muted mb-0">
                                <li>يمكنك إضافة فواتير للمورد بعد إنشائه</li>
                                <li>سيتم إنشاء رمز مورد تلقائياً يمكن تعديله</li>
                                <li>حد الائتمان يساعد في متابعة المبالغ المستحقة للمورد</li>
                                <li>شروط الدفع تحدد الفترة المسموحة لسداد الفواتير</li>
                            </ul>
                        </div>
                    </div>
                </div>
                
                <!-- أزرار الإجراءات -->
                <div class="glass-card">
                    <div class="p-4">
                        <div class="d-flex gap-3">
                            <button type="submit" class="btn btn-primary flex-grow-1">
                                <i class="bi bi-save me-2"></i> حفظ المورد
                            </button>
                            <button type="reset" class="btn btn-light">
                                <i class="bi bi-arrow-repeat me-1"></i> إعادة تعيين
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </form>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>

<script>
/**
 * توليد رمز جديد للمورد
 */
function generateNewCode() {
    const year = new Date().getFullYear();
    const random = Math.floor(Math.random() * 10000).toString().padStart(4, '0');
    const newCode = `SUP-${year}-${random}`;
    
    // التحقق من عدم وجود الرمز في قاعدة البيانات
    $.ajax({
        url: 'check_supplier_code.php',
        type: 'POST',
        data: { code: newCode },
        dataType: 'json',
        success: function(response) {
            if (response.exists) {
                // إذا كان الرمز موجوداً، جرب مرة أخرى
                generateNewCode();
            } else {
                $('input[name="supplier_code"]').val(newCode);
            }
        },
        error: function() {
            // في حالة الخطأ، استخدم الرمز العشوائي
            $('input[name="supplier_code"]').val(newCode);
        }
    });
}

/**
 * التحقق من صحة البريد الإلكتروني
 */
function validateEmail() {
    const email = $('input[name="email"]').val();
    if (email && !/^[^\s@]+@([^\s@]+\.)+[^\s@]+$/.test(email)) {
        $('input[name="email"]').addClass('is-invalid');
        return false;
    } else {
        $('input[name="email"]').removeClass('is-invalid');
        return true;
    }
}

/**
 * التحقق من صحة رقم الهاتف
 */
function validatePhone() {
    const phone = $('input[name="phone"]').val();
    if (phone && !/^[0-9+\-\s()]{8,20}$/.test(phone)) {
        $('input[name="phone"]').addClass('is-invalid');
        return false;
    } else {
        $('input[name="phone"]').removeClass('is-invalid');
        return true;
    }
}

/**
 * التحقق من صحة رقم المحمول
 */
function validateMobile() {
    const mobile = $('input[name="mobile"]').val();
    if (mobile && !/^[0-9+\-\s()]{8,20}$/.test(mobile)) {
        $('input[name="mobile"]').addClass('is-invalid');
        return false;
    } else {
        $('input[name="mobile"]').removeClass('is-invalid');
        return true;
    }
}

// إضافة مستمعات الأحداث للتحقق
$(document).ready(function() {
    // تأثيرات دخول العناصر
    const observer = new IntersectionObserver((entries) => {
        entries.forEach(entry => {
            if (entry.isIntersecting) {
                entry.target.style.opacity = '1';
                entry.target.style.transform = 'translateY(0)';
            }
        });
    }, { threshold: 0.1 });
    
    document.querySelectorAll('.glass-card').forEach(card => {
        card.style.opacity = '0';
        card.style.transform = 'translateY(20px)';
        card.style.transition = 'opacity 0.4s ease, transform 0.4s ease';
        observer.observe(card);
    });
    
    // التحقق من صحة الحقول
    $('input[name="email"]').on('blur', validateEmail);
    $('input[name="phone"]').on('blur', validatePhone);
    $('input[name="mobile"]').on('blur', validateMobile);
    
    // التحقق قبل إرسال النموذج
    $('#supplierForm').on('submit', function(e) {
        const isValid = validateEmail() && validatePhone() && validateMobile();
        if (!isValid) {
            e.preventDefault();
            alert('الرجاء تصحيح البيانات غير الصحيحة');
        }
    });
    
    // توليد رمز جديد عند النقر على زر التحديث
    $('button[onclick="generateNewCode()"]').on('click', function(e) {
        e.preventDefault();
        generateNewCode();
    });
});
</script>

<?php include '../../includes/footer.php'; ?>
</body>
</html>