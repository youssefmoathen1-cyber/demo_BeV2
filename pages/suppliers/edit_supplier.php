<?php
/**
 * صفحة تعديل بيانات المورد - ClinicFlow System
 * الإصدار: 2.1.0
 * آخر تحديث: 2026-03-26
 */

// ==================== إعدادات الصفحة الأساسية ====================
require_once '../../config/config.php';

// التحقق من صلاحية التعديل
checkPermission('suppliers', 'allow_edit');

$supplier_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($supplier_id <= 0) {
    header('Location: suppliers.php');
    exit;
}

// ==================== دوال مساعدة ====================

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

// ==================== جلب بيانات المورد ====================
try {
    $stmt = $pdo->prepare("
        SELECT * FROM suppliers 
        WHERE id = ? AND deleted_at IS NULL
    ");
    $stmt->execute([$supplier_id]);
    $supplier = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$supplier) {
        header('Location: suppliers.php');
        exit;
    }
    
} catch (PDOException $e) {
    error_log("خطأ في جلب بيانات المورد: " . $e->getMessage());
    header('Location: suppliers.php');
    exit;
}

// ==================== معالجة إرسال النموذج ====================
$error = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $supplier_code = trim($_POST['supplier_code'] ?? '');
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
    if (empty($supplier_name_ar)) {
        $error = "الرجاء إدخال اسم المورد بالعربية";
    } elseif (empty($supplier_type)) {
        $error = "الرجاء اختيار نوع المورد";
    } else {
        try {
            // التحقق من عدم وجود اسم مكرر (باستثناء المورد الحالي)
            $stmt = $pdo->prepare("
                SELECT COUNT(*) FROM suppliers 
                WHERE supplier_name_ar = ? AND id != ? AND deleted_at IS NULL
            ");
            $stmt->execute([$supplier_name_ar, $supplier_id]);
            if ($stmt->fetchColumn() > 0) {
                $error = "يوجد مورد بنفس الاسم بالفعل";
            } else {
                // تحديث بيانات المورد
                $stmt = $pdo->prepare("
                    UPDATE suppliers SET
                        supplier_code = ?,
                        supplier_name = ?,
                        supplier_name_ar = ?,
                        supplier_type = ?,
                        contact_person = ?,
                        phone = ?,
                        mobile = ?,
                        email = ?,
                        address = ?,
                        tax_number = ?,
                        account_number = ?,
                        payment_terms = ?,
                        credit_limit = ?,
                        notes = ?,
                        is_active = ?,
                        updated_at = NOW(),
                        updated_by = ?
                    WHERE id = ?
                ");
                
                $stmt->execute([
                    $supplier_code, $supplier_name, $supplier_name_ar, $supplier_type,
                    $contact_person, $phone, $mobile, $email, $address,
                    $tax_number, $account_number, $payment_terms, $credit_limit,
                    $notes, $is_active, $_SESSION['user_id'], $supplier_id
                ]);
                
                // تسجيل في سجل التدقيق
                if (function_exists('logAudit')) {
                    logAudit($pdo, 'UPDATE', 'suppliers', $supplier_id, null, [
                        'supplier_code' => $supplier_code,
                        'supplier_name' => $supplier_name_ar,
                        'supplier_type' => $supplier_type
                    ]);
                }
                
                $success = "تم تحديث بيانات المورد بنجاح";
                
                // إعادة توجيه بعد 2 ثانية
                header("refresh:2;url=view_supplier.php?id={$supplier_id}");
            }
            
        } catch (PDOException $e) {
            $error = "حدث خطأ في قاعدة البيانات: ";
            error_log("خطأ في تحديث مورد: " . $e->getMessage());
        }
    }
}

// معلومات العيادة
$clinic_info = getClinicInfo($pdo);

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
    <title>تعديل مورد | <?php echo htmlspecialchars($clinic_info['name_ar'] ?? 'ClinicFlow'); ?></title>
    
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.rtl.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.2/css/all.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@300;400;500;700&display=swap" rel="stylesheet">
    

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

    <form method="POST" id="supplierForm">
        <div class="row g-4">
            <!-- العمود الأيمن - معلومات أساسية -->
            <div class="col-lg-6">
                <div class="form-card role-card card-item">
                    <div class="card-item-header">
                        <h5 class="mb-0"><i class="bi bi-info-circle me-2"></i> معلومات أساسية</h5>
                    </div>
                    <div class="card-item-body">
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label required">رمز المورد</label>
                                <input type="text" class="form-control" name="supplier_code" 
                                       value="<?php echo htmlspecialchars($supplier['supplier_code']); ?>" readonly>
                                <small class="text-muted">لا يمكن تعديل الرمز بعد الإنشاء</small>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label required">نوع المورد</label>
                                <select class="form-select" name="supplier_type" required>
                                    <?php foreach ($supplier_types as $value => $label): ?>
                                    <option value="<?php echo $value; ?>" <?php echo $supplier['supplier_type'] == $value ? 'selected' : ''; ?>>
                                        <?php echo $label; ?>
                                    </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label required">اسم المورد (بالعربية)</label>
                            <input type="text" class="form-control" name="supplier_name_ar" 
                                   value="<?php echo htmlspecialchars($supplier['supplier_name_ar']); ?>" 
                                   placeholder="مثال: شركة الباشا للمواد الطبية" required>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">اسم المورد (بالإنجليزية)</label>
                            <input type="text" class="form-control" name="supplier_name" 
                                   value="<?php echo htmlspecialchars($supplier['supplier_name'] ?? ''); ?>" 
                                   placeholder="مثال: Al Bash Medical Supplies">
                            <small class="text-muted">اختياري، يستخدم في الفواتير الإنجليزية</small>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">جهة الاتصال</label>
                            <input type="text" class="form-control" name="contact_person" 
                                   value="<?php echo htmlspecialchars($supplier['contact_person'] ?? ''); ?>" 
                                   placeholder="اسم الشخص المسؤول عن التواصل">
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">رقم الهاتف</label>
                                <input type="tel" class="form-control" name="phone" 
                                       value="<?php echo htmlspecialchars($supplier['phone'] ?? ''); ?>" 
                                       placeholder="مثال: 0112345678">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">رقم المحمول</label>
                                <input type="tel" class="form-control" name="mobile" 
                                       value="<?php echo htmlspecialchars($supplier['mobile'] ?? ''); ?>" 
                                       placeholder="مثال: 0999123456">
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">البريد الإلكتروني</label>
                            <input type="email" class="form-control" name="email" 
                                   value="<?php echo htmlspecialchars($supplier['email'] ?? ''); ?>" 
                                   placeholder="example@company.com">
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">العنوان</label>
                            <textarea class="form-control" name="address" rows="2" 
                                      placeholder="العنوان الكامل للمورد"><?php echo htmlspecialchars($supplier['address'] ?? ''); ?></textarea>
                        </div>
                    </div>
                </div>
            </div>
            
            <!-- العمود الأيسر - معلومات مالية وتجارية -->
            <div class="col-lg-6">
                <div class="form-card role-card card-item">
                    <div class="card-item-header">
                        <h5 class="mb-0"><i class="bi bi-building me-2"></i> معلومات تجارية</h5>
                    </div>
                    <div class="card-item-body">
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">الرقم الضريبي</label>
                                <input type="text" class="form-control" name="tax_number" 
                                       value="<?php echo htmlspecialchars($supplier['tax_number'] ?? ''); ?>" 
                                       placeholder="الرقم الضريبي للمورد">
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">رقم الحساب البنكي</label>
                                <input type="text" class="form-control" name="account_number" 
                                       value="<?php echo htmlspecialchars($supplier['account_number'] ?? ''); ?>" 
                                       placeholder="رقم الحساب البنكي">
                            </div>
                        </div>
                        
                        <div class="row">
                            <div class="col-md-6 mb-3">
                                <label class="form-label">شروط الدفع (أيام)</label>
                                <input type="number" class="form-control" name="payment_terms" 
                                       value="<?php echo htmlspecialchars($supplier['payment_terms'] ?? 30); ?>" 
                                       placeholder="30">
                                <small class="text-muted">عدد أيام السماح للدفع</small>
                            </div>
                            <div class="col-md-6 mb-3">
                                <label class="form-label">حد الائتمان</label>
                                <div class="input-group">
                                    <input type="number" step="0.01" class="form-control" name="credit_limit" 
                                           value="<?php echo htmlspecialchars($supplier['credit_limit'] ?? 0); ?>" 
                                           placeholder="0.00">
                                    <span class="input-group-text">USD</span>
                                </div>
                                <small class="text-muted">الحد الأقصى للدين المسموح به (0 = غير محدود)</small>
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" name="is_active" id="is_active" 
                                       value="1" <?php echo $supplier['is_active'] == 1 ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="is_active">
                                    <i class="bi bi-check-circle-fill text-success me-1"></i> نشط
                                </label>
                                <small class="text-muted d-block">في حالة عدم النشاط، لن يظهر المورد في القوائم</small>
                            </div>
                        </div>
                        
                        <div class="mb-3">
                            <label class="form-label">ملاحظات إضافية</label>
                            <textarea class="form-control" name="notes" rows="3" 
                                      placeholder="أي معلومات إضافية عن المورد..."><?php echo htmlspecialchars($supplier['notes'] ?? ''); ?></textarea>
                        </div>
                        
                        <div class="info-card mt-3">
                            <div class="d-flex align-items-center gap-2 mb-2">
                                <i class="bi bi-info-circle-fill text-primary"></i>
                                <strong class="text-primary">معلومات إحصائية</strong>
                            </div>
                            <?php
                            // جلب إحصائيات المورد
                            $stmt = $pdo->prepare("
                                SELECT 
                                    COUNT(*) as invoices_count,
                                    COALESCE(SUM(CASE WHEN status NOT IN ('PAID', 'CANCELLED') THEN remaining_amount ELSE 0 END), 0) as total_due,
                                    COALESCE(SUM(CASE WHEN status = 'PAID' THEN total_amount ELSE 0 END), 0) as total_paid
                                FROM supplier_invoices
                                WHERE supplier_id = ? AND deleted_at IS NULL
                            ");
                            $stmt->execute([$supplier_id]);
                            $stats = $stmt->fetch(PDO::FETCH_ASSOC);
                            ?>
                            <div class="row small">
                                <div class="col-4 text-center">
                                    <div class="fw-bold"><?php echo number_format($stats['invoices_count'] ?? 0); ?></div>
                                    <div class="text-muted">فواتير</div>
                                </div>
                                <div class="col-4 text-center">
                                    <div class="fw-bold text-success"><?php echo number_format($stats['total_paid'] ?? 0, 2); ?></div>
                                    <div class="text-muted">مدفوع</div>
                                </div>
                                <div class="col-4 text-center">
                                    <div class="fw-bold text-danger"><?php echo number_format($stats['total_due'] ?? 0, 2); ?></div>
                                    <div class="text-muted">مستحق</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                
                <div class="d-flex gap-3 mt-3">
                    <button type="submit" class="btn btn-primary flex-grow-1">
                        <i class="bi bi-save me-2"></i> حفظ التغييرات
                    </button>
                    <a href="view_supplier.php?id=<?php echo $supplier_id; ?>" class="btn btn-light">
                        <i class="bi bi-x-circle me-1"></i> إلغاء
                    </a>
                </div>
            </div>
        </div>
    </form>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>

<script>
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
    
    document.querySelectorAll('.form-card').forEach(card => {
        card.style.opacity = '0';
        card.style.transform = 'translateY(20px)';
        card.style.transition = 'opacity 0.4s ease, transform 0.4s ease';
        observer.observe(card);
    });
    
    // التحقق من صحة البريد الإلكتروني
    $('input[name="email"]').on('blur', function() {
        const email = $(this).val();
        if (email && !/^[^\s@]+@([^\s@]+\.)+[^\s@]+$/.test(email)) {
            $(this).addClass('is-invalid');
        } else {
            $(this).removeClass('is-invalid');
        }
    });
    
    // التحقق من صحة رقم الهاتف
    $('input[name="phone"], input[name="mobile"]').on('blur', function() {
        const phone = $(this).val();
        if (phone && !/^[0-9+\-\s()]{8,20}$/.test(phone)) {
            $(this).addClass('is-invalid');
        } else {
            $(this).removeClass('is-invalid');
        }
    });
});
</script>

<?php include '../../includes/footer.php'; ?>
</body>
</html>