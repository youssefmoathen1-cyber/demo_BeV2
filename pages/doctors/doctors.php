<?php
// pages/doctors/doctors.php - إدارة الأطباء
require_once '../../config/config.php';

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    echo "<script>window.location.href = '../../auth/login.php';</script>";
    exit;
}

// التحقق من الصلاحيات
if (!hasPermission('doctors', 'allow_view')) {
    echo "<script>window.location.href = '../../unauthorized.php';</script>";
    exit;
}

// الحصول على إجراء الطلب
$action = $_GET['action'] ?? 'list';
$doctorId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

// معالجة النماذج
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = cleanInput($_POST);
    
    try {
        switch ($action) {
            case 'add':
                handleAddDoctor($pdo, $data);
                break;
            case 'edit':
                handleEditDoctor($pdo, $data, $doctorId);
                break;
            case 'toggle_status':
                handleToggleDoctorStatus($pdo, $doctorId);
                break;
        }
    } catch (Exception $e) {
        showMessage('error', 'حدث خطأ: ');
        echo "<script>window.location.href = 'doctors.php';</script>";
        exit;
    }
}

// =====================================================
// دوال المعالجة
// =====================================================

function handleAddDoctor($pdo, $data) {
    try {
        $pdo->beginTransaction();
        
        // التحقق من البيانات المطلوبة
        if (empty($data['first_name'])) {
            showMessage('error', 'يرجى إدخال الاسم الأول');
            echo "<script>window.location.href = 'doctors.php?action=add';</script>";
            exit;
        }
        
        if (empty($data['last_name'])) {
            showMessage('error', 'يرجى إدخال اسم العائلة');
            echo "<script>window.location.href = 'doctors.php?action=add';</script>";
            exit;
        }
        
        if (empty($data['department_id'])) {
            showMessage('error', 'يرجى اختيار القسم');
            echo "<script>window.location.href = 'doctors.php?action=add';</script>";
            exit;
        }
        
        $employeeNumber = generateEmployeeNumber($pdo);
        
        $stmt = $pdo->prepare("
            INSERT INTO employees (
                employee_number, user_id, first_name, father_name, last_name,
                national_id, date_of_birth, gender, phone, mobile, email, telegram_chat_id,
                address, job_title, job_title_ar, department_id, employee_type,
                hire_date, payment_type, base_salary, commission_rate,
                target_specialties, salary, employment_status, medical_license_number,
                specialization, specialization_ar, qualifications, shift_id,
                created_by, updated_by, is_active
            ) VALUES (
                :employee_number, :user_id, :first_name, :father_name, :last_name,
                :national_id, :date_of_birth, :gender, :phone, :mobile, :email, :telegram_chat_id,
                :address, :job_title, :job_title_ar, :department_id, :employee_type,
                :hire_date, :payment_type, :base_salary, :commission_rate,
                :target_specialties, :salary, :employment_status, :medical_license_number,
                :specialization, :specialization_ar, :qualifications, :shift_id,
                :created_by, :updated_by, :is_active
            )
        ");
        
        $result = $stmt->execute([
            ':employee_number' => $employeeNumber,
            ':user_id' => null,
            ':first_name' => $data['first_name'],
            ':father_name' => $data['father_name'] ?? null,
            ':last_name' => $data['last_name'],
            ':national_id' => $data['national_id'] ?? null,
            ':date_of_birth' => !empty($data['date_of_birth']) ? $data['date_of_birth'] : null,
            ':gender' => $data['gender'] ?? null,
            ':phone' => $data['phone'] ?? null,
            ':mobile' => $data['mobile'] ?? null,
            ':email' => $data['email'] ?? null,
            ':telegram_chat_id' => $data['telegram_chat_id'] ?? null,
            ':address' => $data['address'] ?? null,
            ':job_title' => $data['job_title'] ?? null,
            ':job_title_ar' => $data['job_title_ar'] ?? null,
            ':department_id' => $data['department_id'],
            ':employee_type' => 'DOCTOR',
            ':hire_date' => !empty($data['hire_date']) ? $data['hire_date'] : null,
            ':payment_type' => 'FIXED',
            ':base_salary' => $data['salary'] ?? 0,
            ':commission_rate' => 0,
            ':target_specialties' => 0,
            ':salary' => $data['salary'] ?? 0,
            ':employment_status' => $data['employment_status'] ?? 'ACTIVE',
            ':medical_license_number' => $data['medical_license_number'] ?? null,
            ':specialization' => $data['specialization'] ?? null,
            ':specialization_ar' => $data['specialization_ar'] ?? null,
            ':qualifications' => $data['qualifications'] ?? null,
            ':shift_id' => null,
            ':created_by' => $_SESSION['user_id'],
            ':updated_by' => $_SESSION['user_id'],
            ':is_active' => 1
        ]);
        
        if ($result) {
            $pdo->commit();
            showMessage('success', 'تم إضافة الطبيب بنجاح');
            echo "<script>window.location.href = 'doctors.php';</script>";
            exit;
        }
    } catch (PDOException $e) {
        $pdo->rollBack();
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        echo "<script>window.location.href = 'doctors.php?action=add';</script>";
        exit;
    }
}

function handleEditDoctor($pdo, $data, $doctorId) {
    // التحقق من صلاحية التعديل
    if (!hasPermission('doctors', 'allow_edit')) {
        showMessage('error', 'ليس لديك صلاحية لتعديل بيانات الأطباء');
        echo "<script>window.location.href = 'doctors.php';</script>";
        exit;
    }
    
    try {
        $pdo->beginTransaction();
        
        // التحقق من وجود الطبيب
        $checkStmt = $pdo->prepare("SELECT id FROM employees WHERE id = ? AND employee_type = 'DOCTOR'");
        $checkStmt->execute([$doctorId]);
        if (!$checkStmt->fetch()) {
            showMessage('error', 'الطبيب غير موجود');
            echo "<script>window.location.href = 'doctors.php';</script>";
            exit;
        }
        
        $stmt = $pdo->prepare("
            UPDATE employees SET
                first_name = :first_name,
                father_name = :father_name,
                last_name = :last_name,
                national_id = :national_id,
                date_of_birth = :date_of_birth,
                gender = :gender,
                phone = :phone,
                mobile = :mobile,
                email = :email,
                telegram_chat_id = :telegram_chat_id,
                address = :address,
                job_title = :job_title,
                job_title_ar = :job_title_ar,
                department_id = :department_id,
                hire_date = :hire_date,
                salary = :salary,
                employment_status = :employment_status,
                medical_license_number = :medical_license_number,
                specialization = :specialization,
                specialization_ar = :specialization_ar,
                qualifications = :qualifications,
                updated_by = :updated_by,
                updated_at = NOW()
            WHERE id = :id AND employee_type = 'DOCTOR'
        ");
        
        $result = $stmt->execute([
            ':first_name' => $data['first_name'],
            ':father_name' => $data['father_name'] ?? null,
            ':last_name' => $data['last_name'],
            ':national_id' => $data['national_id'] ?? null,
            ':date_of_birth' => !empty($data['date_of_birth']) ? $data['date_of_birth'] : null,
            ':gender' => $data['gender'] ?? null,
            ':phone' => $data['phone'] ?? null,
            ':mobile' => $data['mobile'] ?? null,
            ':email' => $data['email'] ?? null,
            ':telegram_chat_id' => $data['telegram_chat_id'] ?? null,
            ':address' => $data['address'] ?? null,
            ':job_title' => $data['job_title'] ?? null,
            ':job_title_ar' => $data['job_title_ar'] ?? null,
            ':department_id' => $data['department_id'],
            ':hire_date' => !empty($data['hire_date']) ? $data['hire_date'] : null,
            ':salary' => $data['salary'] ?? 0,
            ':employment_status' => $data['employment_status'] ?? 'ACTIVE',
            ':medical_license_number' => $data['medical_license_number'] ?? null,
            ':specialization' => $data['specialization'] ?? null,
            ':specialization_ar' => $data['specialization_ar'] ?? null,
            ':qualifications' => $data['qualifications'] ?? null,
            ':updated_by' => $_SESSION['user_id'],
            ':id' => $doctorId
        ]);
        
        if ($result) {
            $pdo->commit();
            showMessage('success', 'تم تحديث بيانات الطبيب بنجاح');
            echo "<script>window.location.href = 'doctors.php';</script>";
            exit;
        }
    } catch (PDOException $e) {
        $pdo->rollBack();
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        echo "<script>window.location.href = 'doctors.php?action=edit&id=" . $doctorId . "';</script>";
        exit;
    }
}

function handleToggleDoctorStatus($pdo, $doctorId) {
    // التحقق من صلاحية التعديل
    if (!hasPermission('doctors', 'allow_edit')) {
        showMessage('error', 'ليس لديك صلاحية لتعديل حالة الأطباء');
        echo "<script>window.location.href = 'doctors.php';</script>";
        exit;
    }
    
    try {
        // الحصول على الحالة الحالية
        $stmt = $pdo->prepare("SELECT employment_status FROM employees WHERE id = ? AND employee_type = 'DOCTOR'");
        $stmt->execute([$doctorId]);
        $doctor = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$doctor) {
            showMessage('error', 'الطبيب غير موجود');
            echo "<script>window.location.href = 'doctors.php';</script>";
            exit;
        }
        
        // تبديل الحالة
        $newStatus = ($doctor['employment_status'] == 'ACTIVE') ? 'INACTIVE' : 'ACTIVE';
        
        $updateStmt = $pdo->prepare("UPDATE employees SET employment_status = ?, updated_at = NOW(), updated_by = ? WHERE id = ?");
        $result = $updateStmt->execute([$newStatus, $_SESSION['user_id'], $doctorId]);
        
        if ($result) {
            showMessage('success', 'تم تغيير حالة الطبيب بنجاح');
        } else {
            showMessage('error', 'حدث خطأ أثناء تغيير الحالة');
        }
        
        echo "<script>window.location.href = 'doctors.php';</script>";
        exit;
        
    } catch (PDOException $e) {
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        echo "<script>window.location.href = 'doctors.php';</script>";
        exit;
    }
}

// تضمين الهيدر
include '../../includes/header.php';
?>

<div class="container-fluid" dir="rtl">
    <div class="row">
        <div class="dashboard-content mt-4">
            <div class="container-fluid">
                
                <div class="page-header fade-in-up">
                    <div class="d-flex justify-content-between align-items-center">
                        <div>
                            <h5 class="mb-1"><i class="fas fa-user-md text-primary me-2"></i>الأطباء</h5>
                            <p class="text-muted mb-0 small">إدارة الأطباء</p>
                        </div>
                        <div class="d-flex gap-2">
                            <?php if (hasPermission('doctors', 'allow_add')): ?>
                            <a href="doctors.php?action=add" class="btn btn-light"><i class="bi bi-plus-lg me-2"></i>طبيب جديد</a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                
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
                
                // عرض المحتوى حسب الإجراء
                if ($action == 'add') {
                    showAddDoctorForm($pdo);
                } elseif ($action == 'edit') {
                    showEditDoctorForm($pdo, $doctorId);
                } elseif ($action == 'view') {
                    showDoctorDetails($pdo, $doctorId);
                } else {
                    showDoctorsList($pdo);
                }
                ?>
                </div>
            </div>

            <!-- إرسال تذكير يدوي -->
            <?php if (!empty($doctor['telegram_chat_id'])): ?>
            <div class="doctor-card mb-4">
                <div class="card-body">
                    <h6 class="card-title mb-3"><i class="fab fa-telegram text-primary me-1"></i>إرسال تذكير مواعيد</h6>
                    <form id="manualReminderForm" method="post">
                        <input type="hidden" name="employee_id" value="<?php echo $doctor['id']; ?>">
                        <div class="mb-2">
                            <label class="form-label small">اختر التاريخ</label>
                            <input type="date" class="form-control form-control-sm" name="reminder_date" value="<?php echo date('Y-m-d', strtotime('+1 day')); ?>">
                        </div>
                        <button type="submit" class="btn btn-primary-custom btn-sm w-100" onclick="sendManualReminder(event)">
                            <i class="fab fa-telegram me-1"></i>إرسال التذكير
                        </button>
                    </form>
                    <div id="reminderResult" class="mt-2 small"></div>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@400;500;700;800;900&display=swap" rel="stylesheet">

<style>
    .doctor-card {
        background: var(--card-bg);
        border-radius: 18px;
        box-shadow: var(--shadow);
        border: 1px solid var(--border);
        transition: all 0.3s ease;
        overflow: hidden;
    }
    .doctor-card:hover {
        box-shadow: var(--shadow-lg);
        transform: translateY(-3px);
    }
    .doctor-card .card-body { padding: 24px; }

    /* ===== Form Card ===== */
    .form-card {
        background: var(--card-bg);
        border-radius: var(--radius-lg, 16px);
        box-shadow: 0 8px 32px rgba(var(--primary-rgb), 0.08);
        border: 1px solid var(--card-border);
        backdrop-filter: blur(var(--card-blur));
        padding: 2rem 1.75rem;
        transition: all 0.3s ease;
    }
    .form-card .form-label {
        font-weight: 600;
        font-size: 0.85rem;
        color: var(--text-color);
        margin-bottom: 6px;
    }
    .form-card .form-control,
    .form-card .form-select {
        border-radius: var(--radius-sm, 8px);
        border: 1.5px solid var(--border-color);
        padding: 0.6rem 0.9rem;
        transition: all 0.25s ease;
        background: var(--input-bg);
    }
    .form-card .form-control:focus,
    .form-card .form-select:focus {
        border-color: var(--primary);
        box-shadow: 0 0 0 4px rgba(var(--primary-rgb), 0.12);
        background: rgba(255,255,255,0.85);
    }
    .form-card .input-group .form-control:focus {
        box-shadow: 0 0 0 4px rgba(var(--primary-rgb), 0.12);
    }
    .form-card .btn-outline-primary {
        border-radius: var(--radius-sm, 8px);
        transition: all 0.25s ease;
    }

    /* ===== Section Title ===== */
    .section-title {
        color: var(--dark);
        font-size: 1rem;
        font-weight: 700;
        margin-bottom: 16px;
        padding: 12px 16px;
        border-radius: var(--radius-sm, 8px);
        background: linear-gradient(135deg, rgba(var(--primary-rgb), 0.07) 0%, transparent 100%);
        border-right: 4px solid var(--primary);
        display: flex;
        align-items: center;
        gap: 10px;
    }
    .section-title i {
        color: var(--primary);
        font-size: 1.15rem;
        width: 28px;
        height: 28px;
        display: flex;
        align-items: center;
        justify-content: center;
        background: rgba(var(--primary-rgb), 0.1);
        border-radius: 6px;
    }

    /* ===== Fields Row Spacing ===== */
    .form-card .row > [class*="col-"] {
        margin-bottom: 0.75rem;
    }
    .form-card .mb-3 {
        margin-bottom: 0.75rem !important;
    }

    /* ===== Buttons ===== */
    .btn-primary-custom {
        background: linear-gradient(135deg, var(--primary) 0%, var(--primary-dark) 100%);
        border: none;
        color: #fff;
        padding: 0.6rem 1.6rem;
        border-radius: var(--radius-sm, 8px);
        font-weight: 600;
        transition: all 0.3s ease;
        box-shadow: 0 4px 16px rgba(var(--primary-rgb), 0.25);
    }
    .btn-primary-custom:hover {
        transform: translateY(-2px);
        box-shadow: 0 8px 28px rgba(var(--primary-rgb), 0.35);
        color: #fff;
    }
    .btn-outline-custom {
        background: transparent;
        border: 1.5px solid var(--border-color);
        color: var(--text-muted);
        padding: 0.6rem 1.6rem;
        border-radius: var(--radius-sm, 8px);
        font-weight: 600;
        transition: all 0.25s ease;
    }
    .btn-outline-custom:hover {
        border-color: var(--primary);
        color: var(--primary);
        background: rgba(var(--primary-rgb), 0.05);
    }

    /* ===== Page Header ===== */
    .page-header {
        margin-bottom: 1.5rem;
    }
    .page-header h5 {
        font-weight: 800;
        font-size: 1.2rem;
        color: var(--dark);
    }

    /* ===== Doctor Details ===== */
    .doctor-card p {
        padding: 8px 12px;
        margin-bottom: 6px;
        border-radius: 10px;
        transition: all 0.3s;
        display: flex;
        align-items: baseline;
        gap: 8px;
    }
    .doctor-card p:hover { transform: translateX(-4px); }
    .doctor-card p strong {
        min-width: 110px;
        font-weight: 700;
        color: var(--text-color);
        font-size: 0.9rem;
    }
    .doctor-avatar {
        width: 110px; height: 110px; border-radius: 50%;
        background: var(--primary-gradient);
        display: flex; align-items: center; justify-content: center;
        color: white; font-size: 2.5rem; font-weight: 900;
        margin: 0 auto;
        box-shadow: 0 10px 40px rgba(0,0,0,0.12);
        transition: transform 0.3s ease;
        position: relative;
    }
    .doctor-avatar:hover { transform: scale(1.08); }
    .doctor-avatar::after {
        content: ''; position: absolute; inset: -4px; border-radius: 50%;
        background: var(--primary-gradient); z-index: -1;
        animation: avatarSpin 4s linear infinite; opacity: 0.5;
    }
    @keyframes avatarSpin { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }
    .role-icon-box {
        width:48px; height:48px; border-radius:14px;
        display:flex; align-items:center; justify-content:center;
        font-size:1.2rem; flex-shrink:0;
    }
    .role-card:hover .role-icon-box { transform:scale(1.05); transition:all .3s ease; }
    .role-name-text { font-weight:700; font-size:.95rem; color:var(--dark); }
    .role-key-text { font-size:.7rem; color:var(--primary); direction:ltr; display:inline-block; font-family:monospace; }
    .role-desc { font-size:.78rem; color:var(--text-color); margin-top:6px; line-height:1.5; }
    .role-stats {
        display:flex; flex-wrap:wrap; gap:8px; margin-top:10px;
        padding-top:10px; border-top:1px solid var(--border);
    }
    .role-stat-item {
        display:inline-flex; align-items:center; gap:5px;
        font-size:.72rem; color:var(--secondary);
        background:var(--light); padding:4px 10px; border-radius:20px;
    }
    .role-stat-item i { font-size:.78rem; }
    @media (max-width:768px){
        .role-card-header { flex-direction:column; text-align:center; }
        .role-actions { flex-wrap:wrap; }
        .action-btn span { display:none; }
    }

    /* ===== Animation ===== */
    .fade-in-up {
        animation: fadeInUp 0.5s ease both;
    }
    @keyframes fadeInUp {
        from { opacity: 0; transform: translateY(20px); }
        to { opacity: 1; transform: translateY(0); }
    }
</style>

<script>
function fetchTelegramChatId(inputId, ev) {
    const btn = ev ? ev.target : event.target;
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';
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
            btn.innerHTML = '<i class="fas fa-sync"></i>';
        });
}

function sendManualReminder(event) {
    event.preventDefault();
    const form = document.getElementById('manualReminderForm');
    const btn = form.querySelector('button[type="submit"]');
    const resultDiv = document.getElementById('reminderResult');
    const formData = new FormData();
    formData.append('employee_id', form.employee_id.value);
    formData.append('date', form.reminder_date.value);

    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> جاري الإرسال...';
    resultDiv.innerHTML = '<span class="text-info">⏳ جاري الإرسال...</span>';

    fetch('../ai_reminder/send_manual.php', {
        method: 'POST',
        body: formData
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            resultDiv.innerHTML = '<span class="text-success">' + data.message + '</span>';
        } else {
            resultDiv.innerHTML = '<span class="text-danger">' + data.message + '</span>';
        }
    })
    .catch(e => {
        resultDiv.innerHTML = '<span class="text-danger">❌ خطأ: ' + e.message + '</span>';
    })
    .finally(() => {
        btn.disabled = false;
        btn.innerHTML = '<i class="fab fa-telegram me-1"></i>إرسال التذكير';
    });
}

function confirmToggle(doctorId, doctorName) {
    if (confirm('هل أنت متأكد من تغيير حالة الطبيب "' + doctorName + '"؟')) {
        window.location.href = 'doctors.php?action=toggle_status&id=' + doctorId;
    }
}
function deleteEntity(type, id, name) {
    if (!confirm('هل أنت متأكد من حذف (' + name + ') نهائياً؟\n\nسيتم حذف جميع السجلات المرتبطة.\nلا يمكن التراجع عن هذا الإجراء!')) return;
    var fd = new FormData();
    fd.append('csrf_token', '<?php echo generateCSRFToken(); ?>');
    fd.append('entity_type', type);
    fd.append('entity_id', id);
    var form = document.createElement('form');
    form.method = 'POST'; form.action = '../data_previous/delete_handler.php';
    var f = {csrf_token: fd.get('csrf_token'), entity_type: fd.get('entity_type'), entity_id: fd.get('entity_id')};
    for (var k in f) { var i = document.createElement('input'); i.type = 'hidden'; i.name = k; i.value = f[k]; form.appendChild(i); }
    document.body.appendChild(form); form.submit();
}
</script>

<?php
// =====================================================
// دوال العرض الرئيسية
// =====================================================

function showDoctorsList($pdo) {
    $search = $_GET['search'] ?? '';
    $status = $_GET['status'] ?? '';
    $department = isset($_GET['department']) ? (int)$_GET['department'] : 0;
    
    $sql = "
        SELECT e.*, 
               d.department_name
        FROM employees e
        LEFT JOIN departments d ON e.department_id = d.id
        WHERE e.employee_type = 'DOCTOR' AND e.is_active = 1
    ";
    
    $params = [];
    
    if (!empty($search)) {
        $sql .= " AND (e.employee_number LIKE :search OR e.first_name LIKE :search OR e.last_name LIKE :search OR e.national_id LIKE :search OR e.phone LIKE :search OR e.medical_license_number LIKE :search)";
        $params[':search'] = "%$search%";
    }
    
    if (!empty($status)) {
        $sql .= " AND e.employment_status = :status";
        $params[':status'] = $status;
    }
    
    if ($department > 0) {
        $sql .= " AND e.department_id = :department";
        $params[':department'] = $department;
    }
    
    $sql .= " ORDER BY e.first_name, e.last_name";
    
    $stmt = $pdo->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->execute();
    $doctors = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $departments = getDepartments($pdo);
    
    // إحصائيات الأطباء
    $statsStmt = $pdo->query("
        SELECT 
            COUNT(*) as total,
            SUM(CASE WHEN employment_status = 'ACTIVE' THEN 1 ELSE 0 END) as active,
            SUM(CASE WHEN employment_status = 'INACTIVE' THEN 1 ELSE 0 END) as inactive,
            SUM(CASE WHEN employment_status = 'SUSPENDED' THEN 1 ELSE 0 END) as suspended,
            SUM(salary) as total_salary
        FROM employees 
        WHERE employee_type = 'DOCTOR' AND is_active = 1
    ");
    $stats = $statsStmt->fetch(PDO::FETCH_ASSOC);
    ?>
    
    <!-- الإحصائيات السريعة -->
    <div class="stats-grid mb-4">
        <div class="stat-card">
            <div class="stat-label" style="color:var(--primary)">إجمالي الأطباء</div>
            <div class="stat-value" style="border-bottom-color:var(--primary)"><?php echo $stats['total'] ?? 0; ?></div>
        </div>
        <div class="stat-card">
            <div class="stat-label" style="color:var(--success)">أطباء نشطاء</div>
            <div class="stat-value" style="border-bottom-color:var(--success)"><?php echo $stats['active'] ?? 0; ?></div>
        </div>
        <div class="stat-card">
            <div class="stat-label" style="color:var(--danger)">أطباء غير نشطاء</div>
            <div class="stat-value" style="border-bottom-color:var(--danger)"><?php echo $stats['inactive'] ?? 0; ?></div>
        </div>
        <div class="stat-card">
            <div class="stat-label" style="color:var(--warning)">إجمالي الرواتب</div>
            <div class="stat-value" style="border-bottom-color:var(--warning)"><?php echo formatCurrency($stats['total_salary'] ?? 0); ?></div>
        </div>
    </div>
    
    <!-- البحث والتصفية -->
    <div class="filter-card fade-in-up no-print">
        <form method="GET" class="row g-3 align-items-end">
            <div class="col-md-5">
                <label class="filter-label"><i class="bi bi-search"></i> بحث</label>
                <input type="text" class="form-control" name="search" placeholder="بحث باسم الطبيب..." value="<?php echo htmlspecialchars($search); ?>">
            </div>
            <div class="col-md-3">
                <label class="filter-label"><i class="bi bi-funnel"></i> الحالة</label>
                <select class="form-select" name="status">
                    <option value="">جميع الحالات</option>
                    <option value="ACTIVE" <?php echo $status == 'ACTIVE' ? 'selected' : ''; ?>>نشط</option>
                    <option value="INACTIVE" <?php echo $status == 'INACTIVE' ? 'selected' : ''; ?>>غير نشط</option>
                    <option value="SUSPENDED" <?php echo $status == 'SUSPENDED' ? 'selected' : ''; ?>>موقوف</option>
                </select>
            </div>
            <div class="col-md-2">
                <label class="filter-label"><i class="bi bi-building"></i> القسم</label>
                <select class="form-select" name="department">
                    <option value="">جميع الأقسام</option>
                    <?php foreach ($departments as $dept): ?>
                    <option value="<?php echo $dept['id']; ?>" <?php echo $department == $dept['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($dept['department_name']); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <button type="submit" class="btn btn-primary-custom w-100"><i class="fas fa-search me-1"></i>بحث</button>
            </div>
        </form>
    </div>
    
    <!-- بطاقات الأطباء -->
    <?php if (empty($doctors)): ?>
    <div class="empty-state fade-in-up">
        <i class="fas fa-user-md"></i>
        <h4>لا يوجد أطباء</h4>
        <p class="text-muted small">لم يتم إضافة أي أطباء في النظام بعد.</p>
        <?php if (hasPermission('doctors', 'allow_add')): ?>
        <a href="?action=add" class="btn btn-primary-custom"><i class="bi bi-plus-lg me-2"></i>إضافة طبيب</a>
        <?php endif; ?>
    </div>
    <?php else: ?>
    <div class="role-grid">
        <?php $dIdx = 0; foreach ($doctors as $doctor): $dIdx++;
            $firstChar = mb_substr($doctor['first_name'], 0, 1);
            $lastChar = mb_substr($doctor['last_name'], 0, 1);
            $statusLabels = [
                'ACTIVE' => 'نشط',
                'INACTIVE' => 'غير نشط',
                'SUSPENDED' => 'موقوف'
            ];
            $statusBadgeClass = strtolower($doctor['employment_status']);
            if ($statusBadgeClass === 'suspended') { $statusBadgeClass = 'pending'; }
        ?>
        <div class="role-card fade-in-up" style="animation-delay: <?php echo $dIdx * 0.04; ?>s">
            <div class="role-card-header">
                <div class="d-flex align-items-center gap-3">
                    <div class="role-icon-box" style="background:var(--primary-gradient);color:#fff;<?php echo !empty($doctor['profile_photo']) ? "background-image:url('" . BASE_URL . "/uploads/employees/" . $doctor['profile_photo'] . "');background-size:cover;background-position:center;font-size:0;" : ''; ?>">
                        <?php echo !empty($doctor['profile_photo']) ? '' : $firstChar . $lastChar; ?>
                    </div>
                    <div>
                        <div class="role-name-text"><?php echo htmlspecialchars($doctor['first_name'] . ' ' . $doctor['last_name']); ?></div>
                        <div class="role-key-text"><?php echo htmlspecialchars($doctor['employee_number']); ?></div>
                    </div>
                </div>
                <div class="d-flex align-items-center gap-2">
                    <span class="system-badge <?php echo $statusBadgeClass; ?>"><?php echo $statusLabels[$doctor['employment_status']] ?? $doctor['employment_status']; ?></span>
                    <?php if (!empty($doctor['telegram_chat_id'])): ?>
                        <span class="system-badge active" style="font-size:0.65rem;padding:0.15rem 0.4rem;" title="مشترك"><i class="fab fa-telegram"></i></span>
                    <?php else: ?>
                        <span class="system-badge inactive" style="font-size:0.65rem;padding:0.15rem 0.4rem;" title="غير مشترك"><i class="fab fa-telegram"></i></span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="role-card-body">
                <div class="role-desc">
                    <i class="fas fa-stethoscope ms-1"></i><?php echo htmlspecialchars($doctor['specialization_ar'] ?? $doctor['specialization'] ?? '---'); ?>
                    <span class="mx-1">|</span>
                    <i class="fas fa-building ms-1"></i><?php echo htmlspecialchars($doctor['department_name'] ?? '---'); ?>
                </div>
                <div class="role-stats">
                    <span class="role-stat-item"><i class="fas fa-phone text-primary"></i><?php echo htmlspecialchars($doctor['phone'] ?? $doctor['mobile'] ?? '---'); ?></span>
                    <?php if (!empty($doctor['medical_license_number'])): ?>
                    <span class="role-stat-item"><i class="fas fa-certificate text-success"></i><?php echo htmlspecialchars($doctor['medical_license_number']); ?></span>
                    <?php endif; ?>
                    <?php if (!empty($doctor['father_name'])): ?>
                    <span class="role-stat-item"><i class="fas fa-user-friends text-info"></i>ابن <?php echo htmlspecialchars($doctor['father_name']); ?></span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="role-actions">
                <a href="doctors.php?action=view&id=<?php echo $doctor['id']; ?>" class="action-btn view-btn" title="عرض"><i class="fas fa-eye"></i><span>عرض</span></a>
                <?php if (hasPermission('doctors', 'allow_edit')): ?>
                <a href="doctors.php?action=edit&id=<?php echo $doctor['id']; ?>" class="action-btn edit-btn" title="تعديل"><i class="fas fa-edit"></i><span>تعديل</span></a>
                <button onclick="confirmToggle(<?php echo $doctor['id']; ?>, '<?php echo addslashes($doctor['first_name'] . ' ' . $doctor['last_name']); ?>')" class="action-btn delete-btn" title="<?php echo $doctor['employment_status'] == 'ACTIVE' ? 'تعطيل' : 'تفعيل'; ?>">
                    <i class="fas fa-<?php echo $doctor['employment_status'] == 'ACTIVE' ? 'ban' : 'check'; ?>"></i><span><?php echo $doctor['employment_status'] == 'ACTIVE' ? 'تعطيل' : 'تفعيل'; ?></span>
                </button>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php
}

function showAddDoctorForm($pdo) {
    // التحقق من صلاحية الإضافة
    if (!hasPermission('doctors', 'allow_add')) {
        showMessage('error', 'ليس لديك صلاحية لإضافة أطباء');
        echo "<script>window.location.href = 'doctors.php';</script>";
        exit;
    }
    
    $departments = getDepartments($pdo);
    ?>
    
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center">
            <div>
                <h5 class="mb-1"><i class="fas fa-user-md text-primary me-2"></i>إضافة طبيب جديد</h5>
                <p class="text-muted mb-0 small">إضافة طبيب جديد إلى النظام</p>
            </div>
            <a href="doctors.php" class="btn btn-light"><i class="bi bi-arrow-right me-2"></i>العودة</a>
        </div>
    </div>

    <div class="form-card">
        <form method="POST">
            <input type="hidden" name="action" value="add">
            
            <!-- المعلومات الشخصية -->
            <div class="section-title"><i class="fas fa-user ms-2"></i>المعلومات الشخصية</div>
                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">الاسم الأول <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="first_name" required>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">اسم الأب</label>
                        <input type="text" class="form-control" name="father_name">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">اسم العائلة <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="last_name" required>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">رقم الهوية الوطنية</label>
                        <input type="text" class="form-control" name="national_id">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">تاريخ الميلاد</label>
                        <input type="date" class="form-control" name="date_of_birth">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">الجنس</label>
                        <select class="form-select" name="gender">
                            <option value="">اختر الجنس</option>
                            <option value="MALE">ذكر</option>
                            <option value="FEMALE">أنثى</option>
                        </select>
                    </div>
                </div>

                <!-- معلومات الاتصال -->
                <div class="section-title mt-4"><i class="fas fa-phone ms-2"></i>معلومات الاتصال</div>
                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">رقم الهاتف</label>
                        <input type="text" class="form-control" name="phone">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">رقم المحمول</label>
                        <input type="text" class="form-control" name="mobile">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">البريد الإلكتروني</label>
                        <input type="email" class="form-control" name="email">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">Telegram Chat ID</label>
                        <div class="input-group">
                            <input type="text" class="form-control" name="telegram_chat_id" id="telegram_chat_id">
                            <button type="button" class="btn btn-outline-primary" onclick="fetchTelegramChatId('telegram_chat_id', event)">
                                <i class="fas fa-sync"></i> جلب Chat ID
                            </button>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-12 mb-3">
                        <label class="form-label">العنوان</label>
                        <textarea class="form-control" name="address" rows="2"></textarea>
                    </div>
                </div>

                <!-- معلومات الوظيفة -->
                <div class="section-title mt-4"><i class="fas fa-briefcase ms-2"></i>معلومات الوظيفة</div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">القسم <span class="text-danger">*</span></label>
                        <select class="form-select" name="department_id" required>
                            <option value="">اختر القسم</option>
                            <?php foreach ($departments as $dept): ?>
                            <option value="<?php echo $dept['id']; ?>"><?php echo htmlspecialchars($dept['department_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">المسمى الوظيفي</label>
                        <input type="text" class="form-control" name="job_title">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">تاريخ التعيين</label>
                        <input type="date" class="form-control" name="hire_date">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الحالة الوظيفية</label>
                        <select class="form-select" name="employment_status">
                            <option value="ACTIVE">نشط</option>
                            <option value="INACTIVE">غير نشط</option>
                            <option value="SUSPENDED">موقوف</option>
                        </select>
                    </div>
                </div>

                <!-- معلومات طبية -->
                <div class="section-title mt-4"><i class="fas fa-stethoscope ms-2"></i>معلومات طبية</div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">رقم الترخيص الطبي</label>
                        <input type="text" class="form-control" name="medical_license_number">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">التخصص (عربي)</label>
                        <input type="text" class="form-control" name="specialization_ar">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">التخصص (English)</label>
                        <input type="text" class="form-control" name="specialization">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الراتب</label>
                        <input type="number" step="0.01" class="form-control" name="salary" value="0">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-12 mb-3">
                        <label class="form-label">المؤهلات العلمية</label>
                        <textarea class="form-control" name="qualifications" rows="3" placeholder="المؤهلات العلمية والدورات التدريبية..."></textarea>
                    </div>
                </div>

                <div class="d-flex justify-content-end gap-2 mt-4 pt-3 border-top">
                    <a href="doctors.php" class="btn btn-outline-custom">إلغاء</a>
                    <button type="submit" class="btn btn-primary-custom"><i class="fas fa-save me-1"></i>حفظ</button>
                </div>
            </form>
    </div>
    <?php
}

function showEditDoctorForm($pdo, $doctorId) {
    // التحقق من صلاحية التعديل
    if (!hasPermission('doctors', 'allow_edit')) {
        showMessage('error', 'ليس لديك صلاحية لتعديل بيانات الأطباء');
        echo "<script>window.location.href = 'doctors.php';</script>";
        exit;
    }
    
    if (!$doctorId) {
        showMessage('error', 'معرف الطبيب غير صالح');
        echo "<script>window.location.href = 'doctors.php';</script>";
        exit;
    }
    
    $stmt = $pdo->prepare("
        SELECT e.*, d.department_name
        FROM employees e
        LEFT JOIN departments d ON e.department_id = d.id
        WHERE e.id = ? AND e.employee_type = 'DOCTOR'
    ");
    $stmt->execute([$doctorId]);
    $doctor = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$doctor) {
        showMessage('error', 'الطبيب غير موجود');
        echo "<script>window.location.href = 'doctors.php';</script>";
        exit;
    }
    
    $departments = getDepartments($pdo);
    ?>
    
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center">
            <div>
                <h5 class="mb-1"><i class="fas fa-user-md text-primary me-2"></i>تعديل بيانات الطبيب</h5>
                <p class="text-muted mb-0 small"><?php echo htmlspecialchars($doctor['first_name'] . ' ' . $doctor['last_name']); ?></p>
            </div>
            <a href="doctors.php" class="btn btn-light"><i class="bi bi-arrow-right me-2"></i>العودة</a>
        </div>
    </div>

    <div class="form-card">
        <form method="POST">
            <input type="hidden" name="action" value="edit">
            
            <!-- المعلومات الشخصية -->
            <div class="section-title"><i class="fas fa-user ms-2"></i>المعلومات الشخصية</div>
                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">الاسم الأول <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="first_name" value="<?php echo htmlspecialchars($doctor['first_name']); ?>" required>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">اسم الأب</label>
                        <input type="text" class="form-control" name="father_name" value="<?php echo htmlspecialchars($doctor['father_name'] ?? ''); ?>">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">اسم العائلة <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="last_name" value="<?php echo htmlspecialchars($doctor['last_name']); ?>" required>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">رقم الهوية الوطنية</label>
                        <input type="text" class="form-control" name="national_id" value="<?php echo htmlspecialchars($doctor['national_id'] ?? ''); ?>">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">تاريخ الميلاد</label>
                        <input type="date" class="form-control" name="date_of_birth" value="<?php echo $doctor['date_of_birth']; ?>">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">الجنس</label>
                        <select class="form-select" name="gender">
                            <option value="">اختر الجنس</option>
                            <option value="MALE" <?php echo $doctor['gender'] == 'MALE' ? 'selected' : ''; ?>>ذكر</option>
                            <option value="FEMALE" <?php echo $doctor['gender'] == 'FEMALE' ? 'selected' : ''; ?>>أنثى</option>
                        </select>
                    </div>
                </div>

                <!-- معلومات الاتصال -->
                <div class="section-title mt-4"><i class="fas fa-phone ms-2"></i>معلومات الاتصال</div>
                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">رقم الهاتف</label>
                        <input type="text" class="form-control" name="phone" value="<?php echo htmlspecialchars($doctor['phone'] ?? ''); ?>">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">رقم المحمول</label>
                        <input type="text" class="form-control" name="mobile" value="<?php echo htmlspecialchars($doctor['mobile'] ?? ''); ?>">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">البريد الإلكتروني</label>
                        <input type="email" class="form-control" name="email" value="<?php echo htmlspecialchars($doctor['email'] ?? ''); ?>">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">Telegram Chat ID</label>
                        <div class="input-group">
                            <input type="text" class="form-control" name="telegram_chat_id" id="telegram_chat_id_edit" value="<?php echo htmlspecialchars($doctor['telegram_chat_id'] ?? ''); ?>">
<button type="button" class="btn btn-outline-primary" onclick="fetchTelegramChatId('telegram_chat_id_edit', event)">
                                <i class="fas fa-sync"></i> جلب Chat ID
                            </button>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-12 mb-3">
                        <label class="form-label">العنوان</label>
                        <textarea class="form-control" name="address" rows="2"><?php echo htmlspecialchars($doctor['address'] ?? ''); ?></textarea>
                    </div>
                </div>

                <!-- معلومات الوظيفة -->
                <div class="section-title mt-4"><i class="fas fa-briefcase ms-2"></i>معلومات الوظيفة</div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">القسم <span class="text-danger">*</span></label>
                        <select class="form-select" name="department_id" required>
                            <option value="">اختر القسم</option>
                            <?php foreach ($departments as $dept): ?>
                            <option value="<?php echo $dept['id']; ?>" <?php echo $doctor['department_id'] == $dept['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($dept['department_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">المسمى الوظيفي</label>
                        <input type="text" class="form-control" name="job_title" value="<?php echo htmlspecialchars($doctor['job_title'] ?? ''); ?>">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">تاريخ التعيين</label>
                        <input type="date" class="form-control" name="hire_date" value="<?php echo $doctor['hire_date']; ?>">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الحالة الوظيفية</label>
                        <select class="form-select" name="employment_status">
                            <option value="ACTIVE" <?php echo $doctor['employment_status'] == 'ACTIVE' ? 'selected' : ''; ?>>نشط</option>
                            <option value="INACTIVE" <?php echo $doctor['employment_status'] == 'INACTIVE' ? 'selected' : ''; ?>>غير نشط</option>
                            <option value="SUSPENDED" <?php echo $doctor['employment_status'] == 'SUSPENDED' ? 'selected' : ''; ?>>موقوف</option>
                        </select>
                    </div>
                </div>

                <!-- معلومات طبية -->
                <div class="section-title mt-4"><i class="fas fa-stethoscope ms-2"></i>معلومات طبية</div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">رقم الترخيص الطبي</label>
                        <input type="text" class="form-control" name="medical_license_number" value="<?php echo htmlspecialchars($doctor['medical_license_number'] ?? ''); ?>">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">التخصص (عربي)</label>
                        <input type="text" class="form-control" name="specialization_ar" value="<?php echo htmlspecialchars($doctor['specialization_ar'] ?? ''); ?>">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">التخصص (English)</label>
                        <input type="text" class="form-control" name="specialization" value="<?php echo htmlspecialchars($doctor['specialization'] ?? ''); ?>">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الراتب</label>
                        <input type="number" step="0.01" class="form-control" name="salary" value="<?php echo $doctor['salary']; ?>">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-12 mb-3">
                        <label class="form-label">المؤهلات العلمية</label>
                        <textarea class="form-control" name="qualifications" rows="3"><?php echo htmlspecialchars($doctor['qualifications'] ?? ''); ?></textarea>
                    </div>
                </div>

                <div class="d-flex justify-content-end gap-2 mt-4 pt-3 border-top">
                    <a href="doctors.php" class="btn btn-outline-custom">إلغاء</a>
                    <button type="submit" class="btn btn-primary-custom"><i class="fas fa-save me-1"></i>حفظ</button>
                </div>
            </form>
    </div>
    <?php
}

function showDoctorDetails($pdo, $doctorId) {
    if (!$doctorId) {
        showMessage('error', 'معرف الطبيب غير صالح');
        echo "<script>window.location.href = 'doctors.php';</script>";
        exit;
    }
    
    $stmt = $pdo->prepare("
        SELECT e.*, 
               d.department_name
        FROM employees e
        LEFT JOIN departments d ON e.department_id = d.id
        WHERE e.id = ? AND e.employee_type = 'DOCTOR'
    ");
    $stmt->execute([$doctorId]);
    $doctor = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$doctor) {
        showMessage('error', 'الطبيب غير موجود');
        echo "<script>window.location.href = 'doctors.php';</script>";
        exit;
    }
    ?>
    
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center">
            <div>
                <h5 class="mb-1"><i class="fas fa-user-md text-primary me-2"></i>تفاصيل الطبيب</h5>
                <p class="text-muted mb-0 small"><?php echo htmlspecialchars($doctor['first_name'] . ' ' . $doctor['last_name']); ?></p>
            </div>
            <div class="d-flex gap-2">
                <a href="doctors.php" class="btn btn-light"><i class="bi bi-arrow-right me-2"></i>العودة</a>
                <?php if (hasPermission('doctors', 'allow_edit')): ?>
                <a href="doctors.php?action=edit&id=<?php echo $doctor['id']; ?>" class="btn btn-light"><i class="fas fa-edit me-2"></i>تعديل</a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="row">
        <div class="col-md-8">
            <div class="doctor-card mb-4">
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6">
                            <div class="section-title"><i class="fas fa-user ms-2"></i>المعلومات الشخصية</div>
                            <p><strong>الاسم الكامل:</strong> <?php echo htmlspecialchars($doctor['first_name'] . ' ' . ($doctor['father_name'] ? $doctor['father_name'] . ' ' : '') . $doctor['last_name']); ?></p>
                            <p><strong>رقم الهوية:</strong> <?php echo htmlspecialchars($doctor['national_id'] ?? '---'); ?></p>
                            <p><strong>تاريخ الميلاد:</strong> <?php echo formatDate($doctor['date_of_birth']); ?></p>
                            <p><strong>الجنس:</strong> <?php echo $doctor['gender'] == 'MALE' ? 'ذكر' : ($doctor['gender'] == 'FEMALE' ? 'أنثى' : '---'); ?></p>
                        </div>
                        <div class="col-md-6">
                            <div class="section-title"><i class="fas fa-phone ms-2"></i>معلومات الاتصال</div>
                            <p><strong>الهاتف:</strong> <?php echo htmlspecialchars($doctor['phone'] ?? '---'); ?></p>
                            <p><strong>المحمول:</strong> <?php echo htmlspecialchars($doctor['mobile'] ?? '---'); ?></p>
                            <p><strong>البريد الإلكتروني:</strong> <?php echo htmlspecialchars($doctor['email'] ?? '---'); ?></p>
                            <p><strong>العنوان:</strong> <?php echo nl2br(htmlspecialchars($doctor['address'] ?? '---')); ?></p>
                            <p><strong>تليجرام:</strong>
                                <?php if (!empty($doctor['telegram_chat_id'])): ?>
                                    <span class="system-badge active fs-6 py-2 px-3"><i class="fab fa-telegram me-1"></i>✅ مشترك في نظام المراسلة</span>
                                <?php else: ?>
                                    <span class="system-badge inactive fs-6 py-2 px-3"><i class="fab fa-telegram me-1"></i>❌ غير مشترك - اطلب منه إرسال /start للبوت @ClinicFbot</span>
                <?php endif; ?>
                <?php if ($is_super_admin || hasPermission('doctors', 'allow_delete')): ?>
                <button onclick="deleteEntity('doctor', <?php echo $doctor['id']; ?>, '<?php echo addslashes($doctor['first_name'] . ' ' . $doctor['last_name']); ?>')" class="action-btn delete-btn" title="حذف"><i class="fas fa-trash"></i><span>حذف</span></button>
                <?php endif; ?>
                            </p>
                        </div>
                    </div>
                    
                    <div class="row mt-3">
                        <div class="col-md-6">
                            <div class="section-title"><i class="fas fa-briefcase ms-2"></i>معلومات الوظيفة</div>
                            <p><strong>القسم:</strong> <?php echo htmlspecialchars($doctor['department_name'] ?? '---'); ?></p>
                            <p><strong>المسمى الوظيفي:</strong> <?php echo htmlspecialchars($doctor['job_title'] ?? '---'); ?></p>
                            <p><strong>تاريخ التعيين:</strong> <?php echo formatDate($doctor['hire_date']); ?></p>
                            <p><strong>الحالة الوظيفية:</strong> 
                                <?php
                                $statusLabels = ['ACTIVE' => 'نشط', 'INACTIVE' => 'غير نشط', 'SUSPENDED' => 'موقوف'];
                                $statusBadgeClass = strtolower($doctor['employment_status']);
                                if ($statusBadgeClass === 'suspended') { $statusBadgeClass = 'pending'; }
                                ?>
                                <span class="system-badge <?php echo $statusBadgeClass; ?>"><?php echo $statusLabels[$doctor['employment_status']] ?? $doctor['employment_status']; ?></span>
                            </p>
                            <p><strong>الراتب:</strong> <?php echo formatCurrency($doctor['salary']); ?></p>
                        </div>
                        <div class="col-md-6">
                            <div class="section-title"><i class="fas fa-stethoscope ms-2"></i>معلومات طبية</div>
                            <p><strong>رقم الترخيص الطبي:</strong> <?php echo htmlspecialchars($doctor['medical_license_number'] ?? '---'); ?></p>
                            <p><strong>التخصص:</strong> <?php echo htmlspecialchars($doctor['specialization_ar'] ?? $doctor['specialization'] ?? '---'); ?></p>
                            <p><strong>المؤهلات العلمية:</strong> <?php echo nl2br(htmlspecialchars($doctor['qualifications'] ?? '---')); ?></p>
                        </div>
                    </div>
                    
                    <div class="row mt-3">
                        <div class="col-md-12">
                            <div class="section-title"><i class="fas fa-info-circle ms-2"></i>معلومات النظام</div>
                            <div class="row">
                                <div class="col-md-6">
                                    <p><strong>تاريخ الإنشاء:</strong> <?php echo formatDateTime($doctor['created_at']); ?></p>
                                </div>
                                <div class="col-md-6">
                                    <p><strong>آخر تحديث:</strong> <?php echo formatDateTime($doctor['updated_at']); ?></p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="col-md-4">
            <div class="doctor-card mb-4">
                <div class="card-body text-center">
                    <div class="mb-3">
                        <?php if (!empty($doctor['profile_photo'])): ?>
                            <?php $photoUrl = BASE_URL . '/uploads/employees/' . $doctor['profile_photo']; ?>
                            <div class="doctor-avatar" style="background-image:url('<?php echo $photoUrl; ?>');background-size:cover;background-position:center;font-size:0;"></div>
                        <?php else: ?>
                            <div class="doctor-avatar">
                                <?php 
                                $firstChar = mb_substr($doctor['first_name'], 0, 1);
                                $lastChar = mb_substr($doctor['last_name'], 0, 1);
                                echo $firstChar . $lastChar;
                                ?>
                            </div>
                        <?php endif; ?>
                    </div>
                    <h4><?php echo htmlspecialchars($doctor['first_name'] . ' ' . $doctor['last_name']); ?></h4>
                    <p class="text-muted"><?php echo htmlspecialchars($doctor['specialization_ar'] ?? $doctor['specialization'] ?? 'طبيب'); ?></p>
                    <hr>
                    <div class="row">
                        <div class="col-6">
                            <strong>الرقم الوظيفي</strong>
                            <p><code><?php echo htmlspecialchars($doctor['employee_number']); ?></code></p>
                        </div>
                        <div class="col-6">
                            <strong>تاريخ التعيين</strong>
                            <p><?php echo formatDate($doctor['hire_date']); ?></p>
                        </div>
                    </div>
                    <hr>
                    <span class="system-badge <?php echo strtolower($doctor['employment_status']); ?>"><?php echo $statusLabels[$doctor['employment_status']] ?? $doctor['employment_status']; ?></span>
                    <?php if (!empty($doctor['telegram_chat_id'])): ?>
                        <span class="system-badge active ms-1"><i class="fab fa-telegram me-1"></i>مشترك</span>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <?php
}

include '../../includes/footer.php';
?>