<?php
// pages/prosthetics/lab_edit.php
require_once '../../config/config.php';

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    echo "<script>window.location.href = '../../auth/login.php';</script>";
    exit;
}

// التحقق من الصلاحيات
if (!hasPermission('prosthetics', 'allow_edit')) {
    echo "<script>window.location.href = '../../unauthorized.php';</script>";
    exit;
}

$labId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if (!$labId) {
    showMessage('error', 'معرف المختبر غير صالح');
    echo "<script>window.location.href = '../prosthetics/prosthetics.php?tab=labs';</script>";
    exit;
}

// جلب بيانات المختبر
try {
    $stmt = $pdo->prepare("SELECT * FROM laboratories WHERE id = ? AND lab_type IN ('DENTAL', 'PROSTHETIC')");
    $stmt->execute([$labId]);
    $lab = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$lab) {
        showMessage('error', 'المختبر غير موجود');
        echo "<script>window.location.href = '../prosthetics/prosthetics.php?tab=labs';</script>";
        exit;
    }
} catch (PDOException $e) {
    error_log("Error fetching lab: " . $e->getMessage());
    showMessage('error', 'حدث خطأ في قاعدة البيانات');
    echo "<script>window.location.href = '../prosthetics/prosthetics.php?tab=labs';</script>";
    exit;
}

// معالجة تحديث البيانات
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $labNameAr = $_POST['lab_name_ar'] ?? '';
    $labName = $_POST['lab_name'] ?? '';
    $labType = $_POST['lab_type'] ?? 'DENTAL';
    $contactPerson = $_POST['contact_person'] ?? '';
    $phone = $_POST['phone'] ?? '';
    $mobile = $_POST['mobile'] ?? '';
    $email = $_POST['email'] ?? '';
    $address = $_POST['address'] ?? '';
    $city = $_POST['city'] ?? '';
    $country = $_POST['country'] ?? 'تركيا';
    $specialization = $_POST['specialization'] ?? '';
    $turnaroundTime = !empty($_POST['turnaround_time']) ? (int)$_POST['turnaround_time'] : null;
    $qualityRating = !empty($_POST['quality_rating']) ? (float)$_POST['quality_rating'] : 0;
    $deliverySpeedRating = !empty($_POST['delivery_speed_rating']) ? (float)$_POST['delivery_speed_rating'] : 0;
    $creditLimit = !empty($_POST['credit_limit']) ? (float)$_POST['credit_limit'] : 0;
    $paymentTerms = $_POST['payment_terms'] ?? '';
    $bankName = $_POST['bank_name'] ?? '';
    $bankAccountNumber = $_POST['bank_account_number'] ?? '';
    $iban = $_POST['iban'] ?? '';
    $isApproved = isset($_POST['is_approved']) ? 1 : 0;
    $isActive = isset($_POST['is_active']) ? 1 : 0;
    
    try {
        $stmt = $pdo->prepare("
            UPDATE laboratories SET
                lab_name = :lab_name,
                lab_name_ar = :lab_name_ar,
                lab_type = :lab_type,
                contact_person = :contact_person,
                phone = :phone,
                mobile = :mobile,
                email = :email,
                address = :address,
                city = :city,
                country = :country,
                specialization = :specialization,
                turnaround_time = :turnaround_time,
                quality_rating = :quality_rating,
                delivery_speed_rating = :delivery_speed_rating,
                credit_limit = :credit_limit,
                payment_terms = :payment_terms,
                bank_name = :bank_name,
                bank_account_number = :bank_account_number,
                iban = :iban,
                is_approved = :is_approved,
                is_active = :is_active,
                updated_at = NOW()
            WHERE id = :id
        ");
        
        $stmt->execute([
            ':lab_name' => $labName,
            ':lab_name_ar' => $labNameAr,
            ':lab_type' => $labType,
            ':contact_person' => $contactPerson,
            ':phone' => $phone,
            ':mobile' => $mobile,
            ':email' => $email,
            ':address' => $address,
            ':city' => $city,
            ':country' => $country,
            ':specialization' => $specialization,
            ':turnaround_time' => $turnaroundTime,
            ':quality_rating' => $qualityRating,
            ':delivery_speed_rating' => $deliverySpeedRating,
            ':credit_limit' => $creditLimit,
            ':payment_terms' => $paymentTerms,
            ':bank_name' => $bankName,
            ':bank_account_number' => $bankAccountNumber,
            ':iban' => $iban,
            ':is_approved' => $isApproved,
            ':is_active' => $isActive,
            ':id' => $labId
        ]);
        
        showMessage('success', 'تم تحديث المختبر بنجاح');
        echo "<script>window.location.href = 'lab_view.php?id={$labId}';</script>";
        exit;
        
    } catch (PDOException $e) {
        error_log("Error updating lab: " . $e->getMessage());
        showMessage('error', 'حدث خطأ أثناء تحديث المختبر: ');
    }
}

// دالة مساعدة لعرض الرسائل
function showMessage($type, $message) {
    $_SESSION['message'] = ['type' => $type, 'text' => $message];
}

// تضمين الهيدر
include '../../includes/header.php';
?>

<div class="container-fluid" dir="rtl">
    <div class="row">
        <div class="dashboard-content mt-4">
            <div class="container-fluid">
                <?php
                // عرض الرسائل
                if (isset($_SESSION['message'])) {
                    $message = $_SESSION['message'];
                    $alertClass = $message['type'] === 'success' ? 'alert-success' : 'alert-danger';
                    echo "<div class='alert {$alertClass} alert-dismissible fade show' role='alert'>
                            <i class='fas fa-info-circle ms-2'></i>
                            {$message['text']}
                            <button type='button' class='btn-close' data-bs-dismiss='alert'></button>
                          </div>";
                    unset($_SESSION['message']);
                }
                ?>
                

                <div class="prosthetic-card">
                    <div class="card-body">
                        <form method="POST">
                            <ul class="nav nav-tabs mb-4">
                                <li class="nav-item">
                                    <a class="nav-link active" data-bs-toggle="tab" href="#basic-info">
                                        <i class="fas fa-info-circle ms-2"></i>معلومات أساسية
                                    </a>
                                </li>
                                <li class="nav-item">
                                    <a class="nav-link" data-bs-toggle="tab" href="#contact-info">
                                        <i class="fas fa-address-card ms-2"></i>معلومات الاتصال
                                    </a>
                                </li>
                                <li class="nav-item">
                                    <a class="nav-link" data-bs-toggle="tab" href="#bank-info">
                                        <i class="fas fa-university ms-2"></i>معلومات بنكية
                                    </a>
                                </li>
                                <li class="nav-item">
                                    <a class="nav-link" data-bs-toggle="tab" href="#settings">
                                        <i class="fas fa-cog ms-2"></i>إعدادات
                                    </a>
                                </li>
                            </ul>
                            
                            <div class="tab-content">
                                <!-- المعلومات الأساسية -->
                                <div class="tab-pane fade show active" id="basic-info">
                                    <div class="row">
                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">الاسم بالعربية <span class="text-danger">*</span></label>
                                            <input type="text" class="form-control" name="lab_name_ar" 
                                                   value="<?php echo htmlspecialchars($lab['lab_name_ar']); ?>" required>
                                        </div>
                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">الاسم بالإنجليزية <span class="text-danger">*</span></label>
                                            <input type="text" class="form-control" name="lab_name" 
                                                   value="<?php echo htmlspecialchars($lab['lab_name']); ?>" required>
                                        </div>
                                    </div>
                                    
                                    <div class="row">
                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">نوع المختبر</label>
                                            <select class="form-select" name="lab_type">
                                                <option value="DENTAL" <?php echo ($lab['lab_type'] ?? '') == 'DENTAL' ? 'selected' : ''; ?>>
                                                    طب أسنان
                                                </option>
                                                <option value="PROSTHETIC" <?php echo ($lab['lab_type'] ?? '') == 'PROSTHETIC' ? 'selected' : ''; ?>>
                                                    تركيبات سنية
                                                </option>
                                                <option value="MEDICAL" <?php echo ($lab['lab_type'] ?? '') == 'MEDICAL' ? 'selected' : ''; ?>>
                                                    طبي عام
                                                </option>
                                            </select>
                                        </div>
                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">التخصص</label>
                                            <input type="text" class="form-control" name="specialization" 
                                                   value="<?php echo htmlspecialchars($lab['specialization'] ?? ''); ?>">
                                        </div>
                                    </div>
                                    
                                    <div class="row">
                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">مدة التنفيذ المتوقعة (أيام)</label>
                                            <input type="number" class="form-control" name="turnaround_time" 
                                                   value="<?php echo $lab['turnaround_time'] ?? 7; ?>" min="1">
                                        </div>
                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">الحد الائتماني</label>
                                            <input type="number" step="0.01" class="form-control" name="credit_limit" 
                                                   value="<?php echo $lab['credit_limit'] ?? 0; ?>">
                                        </div>
                                    </div>
                                </div>
                                
                                <!-- معلومات الاتصال -->
                                <div class="tab-pane fade" id="contact-info">
                                    <div class="row">
                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">شخص الاتصال</label>
                                            <input type="text" class="form-control" name="contact_person" 
                                                   value="<?php echo htmlspecialchars($lab['contact_person'] ?? ''); ?>">
                                        </div>
                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">البريد الإلكتروني</label>
                                            <input type="email" class="form-control" name="email" 
                                                   value="<?php echo htmlspecialchars($lab['email'] ?? ''); ?>">
                                        </div>
                                    </div>
                                    
                                    <div class="row">
                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">الهاتف</label>
                                            <input type="text" class="form-control" name="phone" 
                                                   value="<?php echo htmlspecialchars($lab['phone'] ?? ''); ?>">
                                        </div>
                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">المحمول</label>
                                            <input type="text" class="form-control" name="mobile" 
                                                   value="<?php echo htmlspecialchars($lab['mobile'] ?? ''); ?>">
                                        </div>
                                    </div>
                                    
                                    <div class="row">
                                        <div class="col-md-12 mb-3">
                                            <label class="form-label">العنوان</label>
                                            <textarea class="form-control" name="address" rows="3"><?php echo htmlspecialchars($lab['address'] ?? ''); ?></textarea>
                                        </div>
                                    </div>
                                    
                                    <div class="row">
                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">المدينة</label>
                                            <input type="text" class="form-control" name="city" 
                                                   value="<?php echo htmlspecialchars($lab['city'] ?? ''); ?>">
                                        </div>
                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">الدولة</label>
                                            <input type="text" class="form-control" name="country" 
                                                   value="<?php echo htmlspecialchars($lab['country'] ?? 'تركيا'); ?>">
                                        </div>
                                    </div>
                                </div>
                                
                                <!-- معلومات بنكية -->
                                <div class="tab-pane fade" id="bank-info">
                                    <div class="row">
                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">اسم البنك</label>
                                            <input type="text" class="form-control" name="bank_name" 
                                                   value="<?php echo htmlspecialchars($lab['bank_name'] ?? ''); ?>">
                                        </div>
                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">رقم الحساب البنكي</label>
                                            <input type="text" class="form-control" name="bank_account_number" 
                                                   value="<?php echo htmlspecialchars($lab['bank_account_number'] ?? ''); ?>">
                                        </div>
                                    </div>
                                    
                                    <div class="row">
                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">الآيبان (IBAN)</label>
                                            <input type="text" class="form-control" name="iban" 
                                                   value="<?php echo htmlspecialchars($lab['iban'] ?? ''); ?>">
                                        </div>
                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">رقم الحساب</label>
                                            <input type="text" class="form-control" name="account_number" 
                                                   value="<?php echo htmlspecialchars($lab['account_number'] ?? ''); ?>">
                                        </div>
                                    </div>
                                    
                                    <div class="row">
                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">الرقم الضريبي</label>
                                            <input type="text" class="form-control" name="tax_number" 
                                                   value="<?php echo htmlspecialchars($lab['tax_number'] ?? ''); ?>">
                                        </div>
                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">السجل التجاري</label>
                                            <input type="text" class="form-control" name="commercial_register" 
                                                   value="<?php echo htmlspecialchars($lab['commercial_register'] ?? ''); ?>">
                                        </div>
                                    </div>
                                    
                                    <div class="row">
                                        <div class="col-md-12 mb-3">
                                            <label class="form-label">شروط الدفع</label>
                                            <textarea class="form-control" name="payment_terms" rows="3"><?php echo htmlspecialchars($lab['payment_terms'] ?? ''); ?></textarea>
                                        </div>
                                    </div>
                                </div>
                                
                                <!-- الإعدادات -->
                                <div class="tab-pane fade" id="settings">
                                    <div class="row">
                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">تقييم الجودة (1-5)</label>
                                            <input type="number" step="0.1" class="form-control" name="quality_rating" 
                                                   min="0" max="5" value="<?php echo $lab['quality_rating'] ?? 0; ?>">
                                            <small class="text-muted">تقييم جودة العمل المقدم من المختبر</small>
                                        </div>
                                        <div class="col-md-6 mb-3">
                                            <label class="form-label">تقييم سرعة التسليم (1-5)</label>
                                            <input type="number" step="0.1" class="form-control" name="delivery_speed_rating" 
                                                   min="0" max="5" value="<?php echo $lab['delivery_speed_rating'] ?? 0; ?>">
                                            <small class="text-muted">تقييم سرعة تسليم الطلبات</small>
                                        </div>
                                    </div>
                                    
                                    <div class="row">
                                        <div class="col-md-6 mb-3">
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" name="is_approved" id="is_approved" value="1" 
                                                       <?php echo ($lab['is_approved'] ?? 0) ? 'checked' : ''; ?>>
                                                <label class="form-check-label" for="is_approved">
                                                    <i class="fas fa-check-circle text-success"></i> معتمد
                                                </label>
                                                <br><small class="text-muted">المختبرات المعتمدة فقط تظهر في قوائم الاختيار</small>
                                            </div>
                                        </div>
                                        <div class="col-md-6 mb-3">
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" name="is_active" id="is_active" value="1" 
                                                       <?php echo ($lab['is_active'] ?? 1) ? 'checked' : ''; ?>>
                                                <label class="form-check-label" for="is_active">
                                                    <i class="fas fa-play-circle text-success"></i> نشط
                                                </label>
                                                <br><small class="text-muted">المختبرات غير النشطة لا يمكن استخدامها في الطلبات الجديدة</small>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            
                            <hr class="my-4">
                            
                            <div class="d-flex justify-content-end gap-2">
                                <a href="../prosthetics/prosthetics.php?tab=labs" class="btn btn-secondary">إلغاء</a>
                                <button type="submit" class="btn btn-primary">
                                    <i class="fas fa-save ms-2"></i>حفظ التعديلات
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<style>
.prosthetic-card {
    background: var(--card-bg);
    border-radius: 12px;
    box-shadow: var(--shadow-sm);
    border: none;
}

.nav-tabs .nav-link {
    color: var(--text-color);
    font-weight: 500;
}

.nav-tabs .nav-link.active {
    color: var(--primary);
    border-bottom-color: var(--primary);
}

.form-label {
    font-weight: 500;
    color: var(--secondary);
}
</style>

<?php include '../../includes/footer.php'; ?>