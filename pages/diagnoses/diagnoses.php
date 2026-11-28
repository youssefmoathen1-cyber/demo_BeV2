<?php

// pages/diagnoses/diagnoses.php
require_once '../../config/config.php';

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    echo "<script>window.location.href = '../../auth/login.php';</script>";
    exit;
}

// التحقق من الصلاحيات
if (!hasPermission('diagnoses', 'allow_view')) {
    echo "<script>window.location.href = '../../unauthorized.php';</script>";
    exit;
}


// دالة إنشاء رمز التشخيص
function generateDiagnosisCode($pdo) {
    $year = date('Y');
    $stmt = $pdo->prepare("SELECT diagnosis_code FROM diagnoses WHERE diagnosis_code LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute(["DIA-{$year}-%"]);
    $lastCode = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($lastCode) {
        $lastNumber = intval(substr($lastCode['diagnosis_code'], -4));
        $newNumber = str_pad($lastNumber + 1, 4, '0', STR_PAD_LEFT);
    } else {
        $newNumber = '0001';
    }
    
    return "DIA-{$year}-{$newNumber}";
}

// دالة جلب إحصائيات التشخيصات
function getDiagnosesStats($pdo) {
    $stats = [];
    
    try {
        $stmt = $pdo->query("
            SELECT 
                COUNT(*) as total_diagnoses,
                SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active_diagnoses,
                SUM(CASE WHEN is_chronic = 1 THEN 1 ELSE 0 END) as chronic_diagnoses,
                SUM(CASE WHEN requires_followup = 1 THEN 1 ELSE 0 END) as requires_followup,
                COUNT(DISTINCT category) as total_categories,
                (SELECT COUNT(*) FROM medical_record_diagnoses) as total_used
            FROM diagnoses
        ");
        $stats = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$stats) {
            $stats = [
                'total_diagnoses' => 0,
                'active_diagnoses' => 0,
                'chronic_diagnoses' => 0,
                'requires_followup' => 0,
                'total_categories' => 0,
                'total_used' => 0
            ];
        }
        
    } catch (PDOException $e) {
        error_log("Error getting stats: " . $e->getMessage());
        $stats = [
            'total_diagnoses' => 0,
            'active_diagnoses' => 0,
            'chronic_diagnoses' => 0,
            'requires_followup' => 0,
            'total_categories' => 0,
            'total_used' => 0
        ];
    }
    
    return $stats;
}

// معالجة الإجراءات
$action = $_GET['action'] ?? 'list';
$diagnosisId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

// =====================================================
// معالجة تبديل الحالة (قبل أي مخرجات)
// =====================================================
if ($action === 'toggle_status' && $diagnosisId > 0) {
    try {
        // التحقق من وجود التشخيص
        $checkStmt = $pdo->prepare("SELECT id, is_active, diagnosis_name_ar FROM diagnoses WHERE id = ?");
        $checkStmt->execute([$diagnosisId]);
        $diagnosis = $checkStmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$diagnosis) {
            $_SESSION['message'] = ['type' => 'error', 'text' => 'التشخيص غير موجود'];
            header('Location: diagnoses.php');
            exit;
        }
        
        // تبديل الحالة
        $newStatus = $diagnosis['is_active'] ? 0 : 1;
        $stmt = $pdo->prepare("UPDATE diagnoses SET is_active = ?, updated_at = NOW() WHERE id = ?");
        $result = $stmt->execute([$newStatus, $diagnosisId]);
        
        if ($result) {
            $statusText = $newStatus ? 'تفعيل' : 'تعطيل';
            $_SESSION['message'] = ['type' => 'success', 'text' => "تم {$statusText} التشخيص بنجاح"];
        } else {
            $_SESSION['message'] = ['type' => 'error', 'text' => 'حدث خطأ أثناء تغيير الحالة'];
        }
        
        header('Location: diagnoses.php');
        exit;
        
    } catch (PDOException $e) {
        error_log("Error toggling diagnosis status: " . $e->getMessage());
        $_SESSION['message'] = ['type' => 'error', 'text' => 'حدث خطأ في قاعدة البيانات: '];
        header('Location: diagnoses.php');
        exit;
    }
}

// =====================================================
// معالجة POST
// =====================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = cleanInput($_POST);
    
    try {
        switch ($action) {
            case 'add':
                handleAddDiagnosis($pdo, $data);
                break;
            case 'edit':
                handleEditDiagnosis($pdo, $data, $diagnosisId);
                break;
            case 'delete':
                handleDeleteDiagnosis($pdo, $diagnosisId);
                break;
        }
    } catch (Exception $e) {
        showMessage('error', 'حدث خطأ: ');
        header('Location: diagnoses.php');
        exit;
    }
}

// =====================================================
// دوال المعالجة
// =====================================================

function handleAddDiagnosis($pdo, $data) {
    try {
        $pdo->beginTransaction();
        
        // التحقق من البيانات المطلوبة
        if (empty($data['diagnosis_name_ar'])) {
            showMessage('error', 'يرجى إدخال اسم التشخيص بالعربية');
            header('Location: diagnoses.php?action=add');
            exit;
        }
        
        if (empty($data['diagnosis_name'])) {
            showMessage('error', 'يرجى إدخال اسم التشخيص بالإنجليزية');
            header('Location: diagnoses.php?action=add');
            exit;
        }
        
        // إنشاء رمز التشخيص
        $diagnosisCode = generateDiagnosisCode($pdo);
        
        // إدراج التشخيص
        $stmt = $pdo->prepare("
            INSERT INTO diagnoses (
                diagnosis_code, diagnosis_name, diagnosis_name_ar, category,
                description, description_ar, is_chronic, requires_followup,
                is_active, created_by
            ) VALUES (
                :diagnosis_code, :diagnosis_name, :diagnosis_name_ar, :category,
                :description, :description_ar, :is_chronic, :requires_followup,
                :is_active, :created_by
            )
        ");
        
        $result = $stmt->execute([
            ':diagnosis_code' => $diagnosisCode,
            ':diagnosis_name' => $data['diagnosis_name'],
            ':diagnosis_name_ar' => $data['diagnosis_name_ar'],
            ':category' => $data['category'] ?? null,
            ':description' => $data['description'] ?? null,
            ':description_ar' => $data['description_ar'] ?? null,
            ':is_chronic' => isset($data['is_chronic']) ? 1 : 0,
            ':requires_followup' => isset($data['requires_followup']) ? 1 : 0,
            ':is_active' => isset($data['is_active']) ? 1 : 1,
            ':created_by' => $_SESSION['user_id']
        ]);
        
        if ($result) {
            $pdo->commit();
            showMessage('success', 'تم إضافة التشخيص بنجاح');
            header('Location: diagnoses.php');
            exit;
        }
    } catch (PDOException $e) {
        $pdo->rollBack();
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        header('Location: diagnoses.php?action=add');
        exit;
    }
}

function handleEditDiagnosis($pdo, $data, $diagnosisId) {
    try {
        $pdo->beginTransaction();
        
        // التحقق من وجود التشخيص
        $checkStmt = $pdo->prepare("SELECT id FROM diagnoses WHERE id = ?");
        $checkStmt->execute([$diagnosisId]);
        if (!$checkStmt->fetch()) {
            showMessage('error', 'التشخيص غير موجود');
            header('Location: diagnoses.php');
            exit;
        }
        
        $stmt = $pdo->prepare("
            UPDATE diagnoses SET
                diagnosis_name = :diagnosis_name,
                diagnosis_name_ar = :diagnosis_name_ar,
                category = :category,
                description = :description,
                description_ar = :description_ar,
                is_chronic = :is_chronic,
                requires_followup = :requires_followup,
                is_active = :is_active,
                updated_at = NOW()
            WHERE id = :id
        ");
        
        $result = $stmt->execute([
            ':diagnosis_name' => $data['diagnosis_name'],
            ':diagnosis_name_ar' => $data['diagnosis_name_ar'],
            ':category' => $data['category'] ?? null,
            ':description' => $data['description'] ?? null,
            ':description_ar' => $data['description_ar'] ?? null,
            ':is_chronic' => isset($data['is_chronic']) ? 1 : 0,
            ':requires_followup' => isset($data['requires_followup']) ? 1 : 0,
            ':is_active' => isset($data['is_active']) ? 1 : 0,
            ':id' => $diagnosisId
        ]);
        
        if ($result) {
            $pdo->commit();
            showMessage('success', 'تم تحديث التشخيص بنجاح');
            header('Location: diagnoses.php');
            exit;
        }
    } catch (PDOException $e) {
        $pdo->rollBack();
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        header('Location: diagnoses.php?action=edit&id=' . $diagnosisId);
        exit;
    }
}

function handleDeleteDiagnosis($pdo, $diagnosisId) {
    try {
        // التحقق من وجود التشخيص
        $checkStmt = $pdo->prepare("SELECT id, diagnosis_name_ar FROM diagnoses WHERE id = ?");
        $checkStmt->execute([$diagnosisId]);
        $diagnosis = $checkStmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$diagnosis) {
            showMessage('error', 'التشخيص غير موجود');
            header('Location: diagnoses.php');
            exit;
        }
        
        // التحقق من عدم استخدام التشخيص في السجلات الطبية
        $usageStmt = $pdo->prepare("SELECT COUNT(*) FROM medical_record_diagnoses WHERE diagnosis_id = ?");
        $usageStmt->execute([$diagnosisId]);
        $usageCount = $usageStmt->fetchColumn();
        
        if ($usageCount > 0) {
            showMessage('error', 'لا يمكن حذف التشخيص لأنه مستخدم في ' . $usageCount . ' سجل طبي');
            header('Location: diagnoses.php');
            exit;
        }
        
        // حذف التشخيص
        $stmt = $pdo->prepare("DELETE FROM diagnoses WHERE id = ?");
        $result = $stmt->execute([$diagnosisId]);
        
        if ($result) {
            showMessage('success', 'تم حذف التشخيص بنجاح');
        } else {
            showMessage('error', 'حدث خطأ أثناء حذف التشخيص');
        }
        
        header('Location: diagnoses.php');
        exit;
        
    } catch (PDOException $e) {
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        header('Location: diagnoses.php');
        exit;
    }
}

// تضمين الهيدر
include '../../includes/header.php';
?>

<style>
/* Unique to diagnoses page (card system classes are in custom.css) */
.stat-card {
    border-radius:10px; transition:transform 0.3s ease, box-shadow 0.3s ease;
    border:none; box-shadow:var(--shadow-sm);
}
.stat-card:hover { transform:translateY(-5px); box-shadow:var(--shadow-lg); }
.stat-icon { font-size:2.5rem; opacity:0.8; }
.category-badge {
    display:inline-block; padding:4px 10px; border-radius:20px;
    font-size:0.75rem; font-weight:500; background:var(--light); color:var(--secondary);
}
.chronic-badge {
    background:rgba(255,193,7,0.12); color:var(--warning); padding:4px 10px;
    border-radius:20px; font-size:0.7rem; display:inline-flex; align-items:center; gap:4px;
}
.followup-badge {
    background:rgba(23,162,184,0.12); color:var(--info); padding:4px 10px;
    border-radius:20px; font-size:0.7rem; display:inline-flex; align-items:center; gap:4px;
}
.diagnosis-code {
    font-family:monospace; font-size:0.85rem; color:var(--text-muted);
}
.diag-type-badge {
    font-size:.68rem; padding:3px 10px; border-radius:20px;
    background:var(--light); color:var(--secondary);
}
.section-title {
    color:var(--text-color); font-size:1.1rem;
    font-weight:600; margin-bottom:15px; padding-bottom:10px;
    border-bottom:2px solid var(--border);
}
.section-title i { color:var(--primary); margin-left:8px; }
@media (max-width:768px){
    .card-item-header { flex-direction:column; text-align:center; }
    .card-item-footer { flex-wrap:wrap; }
    .card-action span { display:none; }
}
</style>

<div id="loadingOverlay" class="loading-overlay"><div class="loading-spinner"></div></div>
<div id="toastNotification" class="toast-notification">
    <span id="toastIcon"></span><span id="toastMessage"></span>
    <span style="cursor:pointer;margin-right:auto;" onclick="document.getElementById('toastNotification').style.display='none'">✕</span>
</div>

<div class="container-fluid py-3 px-3 px-md-4" dir="rtl">
    <div class="row">
        <div class="dashboard-content">
            <?php echo displaySessionMessages(); ?>

            <?php
            // عرض المحتوى حسب الإجراء
            switch ($action) {
                case 'add':
                    showAddDiagnosisForm($pdo);
                    break;
                case 'edit':
                    showEditDiagnosisForm($pdo, $diagnosisId);
                    break;
                case 'view':
                    showDiagnosisDetails($pdo, $diagnosisId);
                    break;
                default:
                    showDiagnosesList($pdo);
                    break;
            }
            ?>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    if (window.IntersectionObserver) {
        var obs = new IntersectionObserver(function(e) { e.forEach(function(e){if(e.isIntersecting){e.target.style.opacity='1';e.target.style.transform='translateY(0)'}}); },{threshold:0.1});
        document.querySelectorAll('.fade-in-up').forEach(function(e){e.style.opacity='0';e.style.transform='translateY(16px)';e.style.transition='opacity 0.4s ease, transform 0.4s ease';obs.observe(e);});
    }
});
</script>

<?php
// =====================================================
// دوال العرض الرئيسية
// =====================================================

function showDiagnosesList($pdo) {
    $search = $_GET['search'] ?? '';
    $category = $_GET['category'] ?? '';
    $status = $_GET['status'] ?? '';
    $chronic = $_GET['chronic'] ?? '';
    
    // بناء استعلام البحث
    $sql = "SELECT d.*, (SELECT COUNT(*) FROM medical_record_diagnoses WHERE diagnosis_id = d.id) as usage_count FROM diagnoses d WHERE 1=1";
    $params = [];
    
    if (!empty($search)) {
        $sql .= " AND (d.diagnosis_code LIKE :search OR d.diagnosis_name LIKE :search OR d.diagnosis_name_ar LIKE :search OR d.category LIKE :search)";
        $params[':search'] = "%$search%";
    }
    
    if (!empty($category)) {
        $sql .= " AND d.category = :category";
        $params[':category'] = $category;
    }
    
    if ($status !== '') {
        $sql .= " AND d.is_active = :status";
        $params[':status'] = (int)$status;
    }
    
    if ($chronic !== '') {
        $sql .= " AND d.is_chronic = :chronic";
        $params[':chronic'] = (int)$chronic;
    }
    
    $sql .= " ORDER BY d.diagnosis_name_ar";
    
    $stmt = $pdo->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->execute();
    $diagnoses = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    // جلب التصنيفات
    $categories = [];
    try {
        $catStmt = $pdo->query("SELECT DISTINCT category FROM diagnoses WHERE category IS NOT NULL AND category != '' ORDER BY category");
        $categories = $catStmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        error_log("Error fetching categories: " . $e->getMessage());
    }
    
    $stats = getDiagnosesStats($pdo);
    ?>
    
    <!-- Page Header -->
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h5 class="mb-1"><i class="fas fa-stethoscope text-primary me-2"></i>التشخيصات</h5>
                <p class="text-muted mb-0 small">إدارة التشخيصات الطبية</p>
            </div>
            <?php if (hasPermission('diagnoses', 'allow_add')): ?>
            <a href="diagnoses.php?action=add" class="btn btn-light"><i class="bi bi-plus-lg me-2"></i>تشخيص جديد</a>
            <?php endif; ?>
        </div>
    </div>
    
    <!-- الإحصائيات السريعة -->
    <div class="row mb-4">
        <div class="col-xl-3 col-md-6 mb-4">
            <div class="card stat-card border-start border-primary border-4">
                <div class="card-body">
                    <div class="row align-items-center">
                        <div class="col">
                            <div class="text-xs fw-bold text-primary text-uppercase mb-1">إجمالي التشخيصات</div>
                            <div class="h5 mb-0 fw-bold"><?php echo $stats['total_diagnoses']; ?></div>
                        </div>
                        <div class="col-auto"><i class="fas fa-stethoscope stat-icon text-primary"></i></div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6 mb-4">
            <div class="card stat-card border-start border-success border-4">
                <div class="card-body">
                    <div class="row align-items-center">
                        <div class="col">
                            <div class="text-xs fw-bold text-success text-uppercase mb-1">التشخيصات النشطة</div>
                            <div class="h5 mb-0 fw-bold"><?php echo $stats['active_diagnoses']; ?></div>
                        </div>
                        <div class="col-auto"><i class="fas fa-check-circle stat-icon text-success"></i></div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6 mb-4">
            <div class="card stat-card border-start border-warning border-4">
                <div class="card-body">
                    <div class="row align-items-center">
                        <div class="col">
                            <div class="text-xs fw-bold text-warning text-uppercase mb-1">أمراض مزمنة</div>
                            <div class="h5 mb-0 fw-bold"><?php echo $stats['chronic_diagnoses']; ?></div>
                        </div>
                        <div class="col-auto"><i class="fas fa-heartbeat stat-icon text-warning"></i></div>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-xl-3 col-md-6 mb-4">
            <div class="card stat-card border-start border-info border-4">
                <div class="card-body">
                    <div class="row align-items-center">
                        <div class="col">
                            <div class="text-xs fw-bold text-info text-uppercase mb-1">مرات الاستخدام</div>
                            <div class="h5 mb-0 fw-bold"><?php echo $stats['total_used']; ?></div>
                        </div>
                        <div class="col-auto"><i class="fas fa-chart-line stat-icon text-info"></i></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    
    <!-- البحث والتصفية -->
    <div class="filter-card fade-in-up no-print">
        <form method="GET" action="diagnoses.php">
            <div class="filter-group">
                <div class="filter-item">
                    <label class="filter-label"><i class="fas fa-search"></i> بحث</label>
                    <input type="text" class="filter-input" name="search" placeholder="الرمز، الاسم، التصنيف..." value="<?php echo htmlspecialchars($search); ?>">
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="fas fa-tag"></i> التصنيف</label>
                    <select class="filter-input" name="category">
                        <option value="">جميع التصنيفات</option>
                        <?php foreach ($categories as $cat): ?>
                        <option value="<?php echo htmlspecialchars($cat); ?>" <?php echo $category == $cat ? 'selected' : ''; ?>><?php echo htmlspecialchars($cat); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="fas fa-toggle-on"></i> الحالة</label>
                    <select class="filter-input" name="status">
                        <option value="">جميع الحالات</option>
                        <option value="1" <?php echo $status === '1' ? 'selected' : ''; ?>>نشط</option>
                        <option value="0" <?php echo $status === '0' ? 'selected' : ''; ?>>غير نشط</option>
                    </select>
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="fas fa-heartbeat"></i> النوع</label>
                    <select class="filter-input" name="chronic">
                        <option value="">جميع الحالات</option>
                        <option value="1" <?php echo $chronic === '1' ? 'selected' : ''; ?>>مزمن</option>
                        <option value="0" <?php echo $chronic === '0' ? 'selected' : ''; ?>>حاد</option>
                    </select>
                </div>
                <div class="filter-item" style="flex:0 0 auto;align-self:end;">
                    <button type="submit" class="btn btn-primary-custom" style="width:100%;padding:.5rem 1rem;">
                        <i class="fas fa-filter me-1"></i> تصفية
                    </button>
                    <a href="diagnoses.php" class="quick-filter-btn" style="display:inline-block;text-align:center;margin-top:4px;">إعادة ضبط</a>
                </div>
            </div>
        </form>
    </div>
    
    <!-- بطاقات التشخيصات -->
    <?php if (empty($diagnoses)): ?>
    <div class="empty-state fade-in-up">
        <i class="fas fa-stethoscope"></i>
        <h4>لا توجد تشخيصات</h4>
        <p class="text-muted small mb-3">لم يتم إضافة أي تشخيصات طبية بعد.</p>
        <?php if (hasPermission('diagnoses', 'allow_add')): ?>
        <a href="diagnoses.php?action=add" class="btn btn-primary-custom"><i class="fas fa-plus me-2"></i>إضافة تشخيص جديد</a>
        <?php endif; ?>
    </div>
    <?php else: ?>
    <div class="role-grid card-grid">
        <?php $loopIdx = 0; foreach ($diagnoses as $diag): $loopIdx++; ?>
        <div class="role-card card-item fade-in-up" style="animation-delay:<?php echo $loopIdx*0.04; ?>s">
            <div class="role-card-header card-item-header">
                <div class="d-flex align-items-center gap-3">
                    <div class="role-icon-box card-icon-box"><i class="fas fa-stethoscope"></i></div>
                    <div>
                        <div class="role-name-text card-title"><?php echo htmlspecialchars($diag['diagnosis_name_ar']); ?></div>
                        <div class="role-key-text card-subtitle"><i class="fas fa-code me-1"></i><?php echo htmlspecialchars($diag['diagnosis_code']); ?></div>
                    </div>
                </div>
                <div>
                    <?php echo $diag['is_active'] ? '<span class="card-badge success"><i class="fas fa-check-circle"></i> نشط</span>' : '<span class="card-badge danger"><i class="fas fa-ban"></i> غير نشط</span>'; ?>
                </div>
            </div>
            <div class="role-card-body card-item-body">
                <div class="d-flex flex-wrap gap-2 mb-2">
                    <span class="category-badge"><i class="fas fa-tag me-1"></i><?php echo htmlspecialchars($diag['category'] ?? 'عام'); ?></span>
                    <?php if ($diag['is_chronic']): ?>
                    <span class="chronic-badge"><i class="fas fa-heartbeat"></i> مزمن</span>
                    <?php else: ?>
                    <span class="diag-type-badge"><i class="fas fa-bolt"></i> حاد</span>
                    <?php endif; ?>
                    <?php if ($diag['requires_followup']): ?>
                    <span class="followup-badge"><i class="fas fa-calendar-alt"></i> متابعة</span>
                    <?php endif; ?>
                </div>
                <?php if (!empty($diag['diagnosis_name'])): ?>
                <div class="role-desc card-desc"><?php echo htmlspecialchars($diag['diagnosis_name']); ?></div>
                <?php endif; ?>
                <div class="role-stats card-stats">
                    <span class="role-stat-item card-stat"><i class="fas fa-chart-line text-info"></i>استخدام: <?php echo $diag['usage_count']; ?></span>
                </div>
            </div>
            <div class="role-actions card-item-footer">
                <a href="diagnoses.php?action=view&id=<?php echo $diag['id']; ?>" class="action-btn card-action view-btn info" title="عرض"><i class="fas fa-eye"></i><span>عرض</span></a>
                <?php if (hasPermission('diagnoses', 'allow_edit')): ?>
                <a href="diagnoses.php?action=edit&id=<?php echo $diag['id']; ?>" class="action-btn card-action edit-btn warning" title="تعديل"><i class="fas fa-edit"></i><span>تعديل</span></a>
                <a href="diagnoses.php?action=toggle_status&id=<?php echo $diag['id']; ?>" class="action-btn card-action <?php echo $diag['is_active'] ? 'secondary' : 'success'; ?>" title="<?php echo $diag['is_active'] ? 'تعطيل' : 'تفعيل'; ?>" onclick="return confirm('هل أنت متأكد من <?php echo $diag['is_active'] ? 'تعطيل' : 'تفعيل'; ?> هذا التشخيص؟')">
                    <i class="fas fa-<?php echo $diag['is_active'] ? 'ban' : 'check'; ?>"></i><span><?php echo $diag['is_active'] ? 'تعطيل' : 'تفعيل'; ?></span>
                </a>
                <?php endif; ?>
                <?php if (hasPermission('diagnoses', 'allow_delete') && $diag['usage_count'] == 0): ?>
                <a href="diagnoses.php?action=delete&id=<?php echo $diag['id']; ?>" class="action-btn card-action delete-btn danger" title="حذف" onclick="return confirm('هل أنت متأكد من حذف التشخيص &quot;<?php echo addslashes($diag['diagnosis_name_ar']); ?>&quot;؟')"><i class="fas fa-trash"></i><span>حذف</span></a>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php
}

function showAddDiagnosisForm($pdo) {
    ?>
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h5 class="mb-1"><i class="fas fa-plus-circle text-success me-2"></i>إضافة تشخيص جديد</h5>
                <p class="text-muted mb-0 small">إضافة تشخيص طبي أو مرض جديد إلى قاعدة البيانات</p>
            </div>
            <a href="diagnoses.php" class="btn btn-light"><i class="bi bi-arrow-right me-2"></i>العودة</a>
        </div>
    </div>

    <div class="row justify-content-center fade-in-up">
        <div class="col-lg-8">
            <div class="form-card role-card card-item">
                <div class="card-item-header">
                    <h5 class="mb-0"><i class="fas fa-info-circle text-success ms-2"></i>معلومات التشخيص</h5>
                </div>
                <div class="card-item-body">
                    <form method="POST">
                        <input type="hidden" name="action" value="add">
                        
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label">الاسم بالعربية <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="diagnosis_name_ar" required placeholder="مثال: التهاب اللوزتين الحاد">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">الاسم بالإنجليزية <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="diagnosis_name" required placeholder="Example: Acute Tonsillitis">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">التصنيف</label>
                                <input type="text" class="form-control" name="category" placeholder="مثال: أمراض الجهاز التنفسي، طب الأسنان...">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">الوصف بالعربية</label>
                                <textarea class="form-control" name="description_ar" rows="3" placeholder="وصف تفصيلي للتشخيص بالعربية..."></textarea>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">الوصف بالإنجليزية</label>
                                <textarea class="form-control" name="description" rows="3" placeholder="Detailed description in English..."></textarea>
                            </div>
                        </div>

                        <div class="row g-3 mt-2">
                            <div class="col-md-4">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="is_chronic" id="is_chronic">
                                    <label class="form-check-label" for="is_chronic">مرض مزمن</label>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="requires_followup" id="requires_followup">
                                    <label class="form-check-label" for="requires_followup">يحتاج متابعة دورية</label>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="is_active" id="is_active" checked>
                                    <label class="form-check-label" for="is_active">نشط (متاح للاستخدام)</label>
                                </div>
                            </div>
                        </div>

                        <div class="d-flex gap-2 mt-4 pt-3 border-top">
                            <button type="submit" class="btn btn-primary-custom"><i class="fas fa-save me-2"></i>حفظ التشخيص</button>
                            <a href="diagnoses.php" class="btn btn-outline-custom"><i class="fas fa-times me-2"></i>إلغاء</a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <?php
}

function showEditDiagnosisForm($pdo, $diagnosisId) {
    if (!$diagnosisId) {
        showMessage('error', 'معرف التشخيص غير صالح');
        header('Location: diagnoses.php');
        exit;
    }
    
    $stmt = $pdo->prepare("SELECT * FROM diagnoses WHERE id = ?");
    $stmt->execute([$diagnosisId]);
    $diagnosis = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$diagnosis) {
        showMessage('error', 'التشخيص غير موجود');
        header('Location: diagnoses.php');
        exit;
    }
    ?>
    
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h5 class="mb-1"><i class="fas fa-edit text-warning me-2"></i>تعديل التشخيص</h5>
                <p class="text-muted mb-0 small">رمز التشخيص: <code style="color:#fff;background:rgba(255,255,255,0.15);padding:1px 6px;border-radius:4px;"><?php echo htmlspecialchars($diagnosis['diagnosis_code']); ?></code></p>
            </div>
            <div class="d-flex gap-2">
                <a href="diagnoses.php" class="btn btn-light"><i class="bi bi-arrow-right me-2"></i>العودة</a>
                <a href="diagnoses.php?action=view&id=<?php echo $diagnosis['id']; ?>" class="btn btn-light"><i class="fas fa-eye me-2"></i>عرض التفاصيل</a>
            </div>
        </div>
    </div>

    <div class="row justify-content-center fade-in-up">
        <div class="col-lg-8">
            <div class="form-card role-card card-item">
                <div class="card-item-header">
                    <h5 class="mb-0"><i class="fas fa-info-circle text-warning ms-2"></i>معلومات التشخيص</h5>
                </div>
                <div class="card-item-body">
                    <form method="POST">
                        <input type="hidden" name="action" value="edit">
                        
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label">الاسم بالعربية <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="diagnosis_name_ar" required value="<?php echo htmlspecialchars($diagnosis['diagnosis_name_ar']); ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">الاسم بالإنجليزية <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="diagnosis_name" required value="<?php echo htmlspecialchars($diagnosis['diagnosis_name']); ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">التصنيف</label>
                                <input type="text" class="form-control" name="category" value="<?php echo htmlspecialchars($diagnosis['category'] ?? ''); ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">الوصف بالعربية</label>
                                <textarea class="form-control" name="description_ar" rows="3"><?php echo htmlspecialchars($diagnosis['description_ar'] ?? ''); ?></textarea>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">الوصف بالإنجليزية</label>
                                <textarea class="form-control" name="description" rows="3"><?php echo htmlspecialchars($diagnosis['description'] ?? ''); ?></textarea>
                            </div>
                        </div>

                        <div class="row g-3 mt-2">
                            <div class="col-md-4">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="is_chronic" id="is_chronic" <?php echo $diagnosis['is_chronic'] ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="is_chronic">مرض مزمن</label>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="requires_followup" id="requires_followup" <?php echo $diagnosis['requires_followup'] ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="requires_followup">يحتاج متابعة دورية</label>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="is_active" id="is_active" <?php echo $diagnosis['is_active'] ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="is_active">نشط</label>
                                </div>
                            </div>
                        </div>

                        <div class="d-flex gap-2 mt-4 pt-3 border-top">
                            <button type="submit" class="btn btn-primary-custom"><i class="fas fa-save me-2"></i>حفظ التعديلات</button>
                            <a href="diagnoses.php" class="btn btn-outline-custom"><i class="fas fa-times me-2"></i>إلغاء</a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <?php
}

function showDiagnosisDetails($pdo, $diagnosisId) {
    if (!$diagnosisId) {
        showMessage('error', 'معرف التشخيص غير صالح');
        header('Location: diagnoses.php');
        exit;
    }
    
    $stmt = $pdo->prepare("
        SELECT d.*,
               (SELECT COUNT(*) FROM medical_record_diagnoses WHERE diagnosis_id = d.id) as usage_count
        FROM diagnoses d
        WHERE d.id = ?
    ");
    $stmt->execute([$diagnosisId]);
    $diagnosis = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$diagnosis) {
        showMessage('error', 'التشخيص غير موجود');
        header('Location: diagnoses.php');
        exit;
    }
    
    // جلب السجلات الطبية التي تحتوي على هذا التشخيص
    $recordsStmt = $pdo->prepare("
        SELECT mrd.*, mr.record_number, mr.record_date,
               p.first_name, p.last_name, p.patient_number
        FROM medical_record_diagnoses mrd
        JOIN medical_records mr ON mrd.medical_record_id = mr.id
        JOIN patients p ON mr.patient_id = p.id
        WHERE mrd.diagnosis_id = ?
        ORDER BY mr.record_date DESC
        LIMIT 10
    ");
    $recordsStmt->execute([$diagnosisId]);
    $records = $recordsStmt->fetchAll(PDO::FETCH_ASSOC);
    ?>
    
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h5 class="mb-1"><i class="fas fa-stethoscope text-primary me-2"></i>تفاصيل التشخيص</h5>
                <p class="text-muted mb-0 small">رمز التشخيص: <code style="color:#fff;background:rgba(255,255,255,0.15);padding:1px 6px;border-radius:4px;"><?php echo htmlspecialchars($diagnosis['diagnosis_code']); ?></code></p>
            </div>
            <div class="d-flex gap-2">
                <a href="diagnoses.php" class="btn btn-light"><i class="bi bi-arrow-right me-2"></i>العودة</a>
                <?php if (hasPermission('diagnoses', 'allow_edit')): ?>
                <a href="diagnoses.php?action=edit&id=<?php echo $diagnosis['id']; ?>" class="btn btn-light"><i class="fas fa-edit me-2"></i>تعديل</a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="row">
        <div class="col-md-8">
            <div class="detail-section mb-4 fade-in-up">
                <div class="card-body">
                    <div class="row mb-4">
                        <div class="col-md-6 mb-3">
                            <div class="bg-light p-3 rounded">
                                <small class="text-muted">الاسم بالعربية</small>
                                <h4 class="mb-0"><?php echo htmlspecialchars($diagnosis['diagnosis_name_ar']); ?></h4>
                            </div>
                        </div>
                        <div class="col-md-6 mb-3">
                            <div class="bg-light p-3 rounded">
                                <small class="text-muted">الاسم بالإنجليزية</small>
                                <h4 class="mb-0"><?php echo htmlspecialchars($diagnosis['diagnosis_name']); ?></h4>
                            </div>
                        </div>
                    </div>

                    <div class="row mb-4">
                        <div class="col-md-6 mb-2">
                            <strong>التصنيف:</strong>
                            <div><?php echo htmlspecialchars($diagnosis['category'] ?? '---'); ?></div>
                        </div>
                        <div class="col-md-6 mb-2">
                            <strong>الحالة:</strong>
                            <div><?php echo $diagnosis['is_active'] ? '<span class="system-badge active">نشط</span>' : '<span class="system-badge inactive">غير نشط</span>'; ?></div>
                        </div>
                        <div class="col-md-6 mb-2">
                            <strong>نوع المرض:</strong>
                            <div><?php echo $diagnosis['is_chronic'] ? '<span class="chronic-badge"><i class="fas fa-heartbeat"></i> مرض مزمن</span>' : '<span class="diag-type-badge">حاد</span>'; ?></div>
                        </div>
                        <div class="col-md-6 mb-2">
                            <strong>المتابعة:</strong>
                            <div><?php echo $diagnosis['requires_followup'] ? '<span class="followup-badge"><i class="fas fa-calendar-alt"></i> يحتاج متابعة دورية</span>' : '---'; ?></div>
                        </div>
                    </div>

                    <?php if (!empty($diagnosis['description_ar']) || !empty($diagnosis['description'])): ?>
                    <div class="section-title mt-3"><i class="fas fa-info-circle me-2"></i>الوصف</div>
                    <div class="row mb-4">
                        <?php if (!empty($diagnosis['description_ar'])): ?>
                        <div class="col-md-6">
                            <strong>عربي:</strong>
                            <div class="p-2 bg-light rounded"><?php echo nl2br(htmlspecialchars($diagnosis['description_ar'])); ?></div>
                        </div>
                        <?php endif; ?>
                        <?php if (!empty($diagnosis['description'])): ?>
                        <div class="col-md-6">
                            <strong>English:</strong>
                            <div class="p-2 bg-light rounded"><?php echo nl2br(htmlspecialchars($diagnosis['description'])); ?></div>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (!empty($records)): ?>
            <div class="detail-section mb-4 fade-in-up">
                <div class="card-body">
                    <div class="section-title"><i class="fas fa-notes-medical me-2"></i>السجلات الطبية التي تحتوي على هذا التشخيص</div>
                    <div class="table-responsive">
                        <table class="table table-sm">
                            <thead>
                                <tr><th>رقم السجل</th><th>المريض</th><th>التاريخ</th><th>نوع التشخيص</th><th></th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($records as $record): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($record['record_number']); ?></td>
                                    <td><?php echo htmlspecialchars($record['first_name'] . ' ' . $record['last_name']); ?></td>
                                    <td><?php echo formatDate($record['record_date']); ?></td>
                                    <td><?php $types = ['PRIMARY' => 'رئيسي', 'SECONDARY' => 'ثانوي', 'DIFFERENTIAL' => 'تفريقي', 'RULE_OUT' => 'قيد الاستبعاد']; echo $types[$record['diagnosis_type']] ?? $record['diagnosis_type']; ?></td>
                                    <td><a href="medical_records.php?action=view&id=<?php echo $record['medical_record_id']; ?>" class="btn btn-sm btn-outline-primary"><i class="fas fa-eye"></i></a></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <div class="col-md-4">
            <div class="detail-section mb-4 fade-in-up">
                <div class="card-body">
                    <div class="section-title"><i class="fas fa-chart-line me-2"></i>إحصائيات</div>
                    <div class="text-center mb-3">
                        <h1 class="display-4 text-primary"><?php echo $diagnosis['usage_count']; ?></h1>
                        <p class="text-muted">مرة تم استخدام هذا التشخيص</p>
                    </div>
                </div>
            </div>

            <div class="detail-section fade-in-up">
                <div class="card-body">
                    <div class="section-title"><i class="fas fa-clock me-2"></i>معلومات التسجيل</div>
                    <div class="mb-2"><strong>تاريخ الإنشاء:</strong><div><?php echo formatDateTime($diagnosis['created_at']); ?></div></div>
                    <?php if ($diagnosis['updated_at'] != $diagnosis['created_at']): ?>
                    <div class="mb-2"><strong>آخر تحديث:</strong><div><?php echo formatDateTime($diagnosis['updated_at']); ?></div></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <?php
}

include '../../includes/footer.php';
?>
