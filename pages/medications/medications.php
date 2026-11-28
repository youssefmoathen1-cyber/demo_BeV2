<?php
// pages/medications/medications.php
require_once '../../config/config.php';

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    echo "<script>window.location.href = '../../auth/login.php';</script>";
    exit;
}

// التحقق من الصلاحيات
if (!hasPermission('medications', 'allow_view')) {
    echo "<script>window.location.href = '../../unauthorized.php';</script>";
    exit;
}

// دالة إنشاء رمز الدواء
function generateMedicationCode($pdo) {
    $year = date('Y');
    $stmt = $pdo->prepare("SELECT medication_code FROM medications WHERE medication_code LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute(["MED-{$year}-%"]);
    $lastCode = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($lastCode) {
        $lastNumber = intval(substr($lastCode['medication_code'], -4));
        $newNumber = str_pad($lastNumber + 1, 4, '0', STR_PAD_LEFT);
    } else {
        $newNumber = '0001';
    }
    
    return "MED-{$year}-{$newNumber}";
}

// دالة جلب إحصائيات الأدوية
function getMedicationsStats($pdo) {
    $stats = [];
    
    try {
        $stmt = $pdo->query("
            SELECT 
                COUNT(*) as total_medications,
                SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active_medications,
                COUNT(DISTINCT category) as total_categories,
                (SELECT COUNT(*) FROM prescription_items) as total_prescribed
            FROM medications
        ");
        $stats = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$stats) {
            $stats = [
                'total_medications' => 0,
                'active_medications' => 0,
                'total_categories' => 0,
                'total_prescribed' => 0
            ];
        }
        
    } catch (PDOException $e) {
        error_log("Error getting stats: " . $e->getMessage());
        $stats = [
            'total_medications' => 0,
            'active_medications' => 0,
            'total_categories' => 0,
            'total_prescribed' => 0
        ];
    }
    
    return $stats;
}

// معالجة النماذج
$action = $_GET['action'] ?? 'list';
$medicationId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = cleanInput($_POST);
    
    try {
        switch ($action) {
            case 'add':
                handleAddMedication($pdo, $data);
                break;
            case 'edit':
                handleEditMedication($pdo, $data, $medicationId);
                break;
            case 'delete':
                handleDeleteMedication($pdo, $medicationId);
                break;
            case 'toggle_status':
                handleToggleStatus($pdo, $medicationId);
                break;
        }
    } catch (Exception $e) {
        showMessage('error', 'حدث خطأ: ');
        echo "<script>window.location.href = 'medications.php';</script>";
        exit;
    }
}

// دوال المعالجة
function handleAddMedication($pdo, $data) {
    try {
        $pdo->beginTransaction();
        
        if (empty($data['medication_name_ar'])) {
            showMessage('error', 'يرجى إدخال اسم الدواء بالعربية');
            echo "<script>window.location.href = 'medications.php?action=add';</script>";
            exit;
        }
        
        if (empty($data['medication_name'])) {
            showMessage('error', 'يرجى إدخال اسم الدواء بالإنجليزية');
            echo "<script>window.location.href = 'medications.php?action=add';</script>";
            exit;
        }
        
        $medicationCode = generateMedicationCode($pdo);
        
        $stmt = $pdo->prepare("
            INSERT INTO medications (
                medication_code, medication_name, medication_name_ar, generic_name,
                category, dosage_form, strength, unit, instructions, instructions_ar,
                side_effects, contraindications, is_active, created_by
            ) VALUES (
                :medication_code, :medication_name, :medication_name_ar, :generic_name,
                :category, :dosage_form, :strength, :unit, :instructions, :instructions_ar,
                :side_effects, :contraindications, :is_active, :created_by
            )
        ");
        
        $result = $stmt->execute([
            ':medication_code' => $medicationCode,
            ':medication_name' => $data['medication_name'],
            ':medication_name_ar' => $data['medication_name_ar'],
            ':generic_name' => $data['generic_name'] ?? null,
            ':category' => $data['category'] ?? null,
            ':dosage_form' => $data['dosage_form'] ?? null,
            ':strength' => $data['strength'] ?? null,
            ':unit' => $data['unit'] ?? null,
            ':instructions' => $data['instructions'] ?? null,
            ':instructions_ar' => $data['instructions_ar'] ?? null,
            ':side_effects' => $data['side_effects'] ?? null,
            ':contraindications' => $data['contraindications'] ?? null,
            ':is_active' => isset($data['is_active']) ? 1 : 1,
            ':created_by' => $_SESSION['user_id']
        ]);
        
        if ($result) {
            $pdo->commit();
            showMessage('success', 'تم إضافة الدواء بنجاح');
            echo "<script>window.location.href = 'medications.php';</script>";
            exit;
        }
    } catch (PDOException $e) {
        $pdo->rollBack();
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        echo "<script>window.location.href = 'medications.php?action=add';</script>";
        exit;
    }
}

function handleEditMedication($pdo, $data, $medicationId) {
    try {
        $pdo->beginTransaction();
        
        $checkStmt = $pdo->prepare("SELECT id FROM medications WHERE id = ?");
        $checkStmt->execute([$medicationId]);
        if (!$checkStmt->fetch()) {
            showMessage('error', 'الدواء غير موجود');
            echo "<script>window.location.href = 'medications.php';</script>";
            exit;
        }
        
        $stmt = $pdo->prepare("
            UPDATE medications SET
                medication_name = :medication_name,
                medication_name_ar = :medication_name_ar,
                generic_name = :generic_name,
                category = :category,
                dosage_form = :dosage_form,
                strength = :strength,
                unit = :unit,
                instructions = :instructions,
                instructions_ar = :instructions_ar,
                side_effects = :side_effects,
                contraindications = :contraindications,
                is_active = :is_active,
                updated_at = NOW()
            WHERE id = :id
        ");
        
        $result = $stmt->execute([
            ':medication_name' => $data['medication_name'],
            ':medication_name_ar' => $data['medication_name_ar'],
            ':generic_name' => $data['generic_name'] ?? null,
            ':category' => $data['category'] ?? null,
            ':dosage_form' => $data['dosage_form'] ?? null,
            ':strength' => $data['strength'] ?? null,
            ':unit' => $data['unit'] ?? null,
            ':instructions' => $data['instructions'] ?? null,
            ':instructions_ar' => $data['instructions_ar'] ?? null,
            ':side_effects' => $data['side_effects'] ?? null,
            ':contraindications' => $data['contraindications'] ?? null,
            ':is_active' => isset($data['is_active']) ? 1 : 0,
            ':id' => $medicationId
        ]);
        
        if ($result) {
            $pdo->commit();
            showMessage('success', 'تم تحديث الدواء بنجاح');
            echo "<script>window.location.href = 'medications.php';</script>";
            exit;
        }
    } catch (PDOException $e) {
        $pdo->rollBack();
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        echo "<script>window.location.href = 'medications.php?action=edit&id=" . $medicationId . "';</script>";
        exit;
    }
}

function handleDeleteMedication($pdo, $medicationId) {
    try {
        $checkStmt = $pdo->prepare("SELECT id, medication_name_ar FROM medications WHERE id = ?");
        $checkStmt->execute([$medicationId]);
        $medication = $checkStmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$medication) {
            showMessage('error', 'الدواء غير موجود');
            echo "<script>window.location.href = 'medications.php';</script>";
            exit;
        }
        
        $usageStmt = $pdo->prepare("SELECT COUNT(*) FROM prescription_items WHERE medication_id = ?");
        $usageStmt->execute([$medicationId]);
        $usageCount = $usageStmt->fetchColumn();
        
        if ($usageCount > 0) {
            showMessage('error', 'لا يمكن حذف الدواء لأنه مستخدم في ' . $usageCount . ' وصفة طبية');
            echo "<script>window.location.href = 'medications.php';</script>";
            exit;
        }
        
        $stmt = $pdo->prepare("DELETE FROM medications WHERE id = ?");
        $result = $stmt->execute([$medicationId]);
        
        if ($result) {
            showMessage('success', 'تم حذف الدواء بنجاح');
        } else {
            showMessage('error', 'حدث خطأ أثناء حذف الدواء');
        }
        
        echo "<script>window.location.href = 'medications.php';</script>";
        exit;
        
    } catch (PDOException $e) {
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        echo "<script>window.location.href = 'medications.php';</script>";
        exit;
    }
}

function handleToggleStatus($pdo, $medicationId) {
    try {
        $stmt = $pdo->prepare("
            UPDATE medications 
            SET is_active = NOT is_active, updated_at = NOW() 
            WHERE id = ?
        ");
        $result = $stmt->execute([$medicationId]);
        
        if ($result) {
            showMessage('success', 'تم تغيير حالة الدواء بنجاح');
        } else {
            showMessage('error', 'حدث خطأ أثناء تغيير الحالة');
        }
        
        echo "<script>window.location.href = 'medications.php';</script>";
        exit;
        
    } catch (PDOException $e) {
        showMessage('error', 'حدث خطأ في قاعدة البيانات: ');
        echo "<script>window.location.href = 'medications.php';</script>";
        exit;
    }
}

// تضمين الهيدر
include '../../includes/header.php';
?>

<div class="container-fluid py-3 px-3 px-md-4" dir="rtl">
    <?php displayFlashMessage(); ?>

    <?php
    switch ($action) {
        case 'add':
            showAddMedicationForm($pdo);
            break;
        case 'edit':
            showEditMedicationForm($pdo, $medicationId);
            break;
        case 'view':
            showMedicationDetails($pdo, $medicationId);
            break;
        default:
            showMedicationsList($pdo);
            break;
    }
    ?>
</div>

<script>
function confirmDelete(medicationName) {
    return confirm('هل أنت متأكد من حذف الدواء "' + medicationName + '"؟');
}

function toggleStatus(medicationId, medicationName) {
    if (confirm('هل أنت متأكد من تغيير حالة الدواء "' + medicationName + '"؟')) {
        window.location.href = 'medications.php?action=toggle_status&id=' + medicationId;
    }
}
</script>

<?php
// =====================================================
// دوال العرض الرئيسية
// =====================================================

function showMedicationsList($pdo) {
    $search = $_GET['search'] ?? '';
    $category = $_GET['category'] ?? '';
    $status = $_GET['status'] ?? '';
    
    $whereConditions = ["1=1"];
    $params = [];
    
    if (!empty($search)) {
        $whereConditions[] = "(medication_code LIKE :search OR medication_name LIKE :search OR medication_name_ar LIKE :search OR generic_name LIKE :search)";
        $params[':search'] = "%$search%";
    }
    
    if (!empty($category)) {
        $whereConditions[] = "category = :category";
        $params[':category'] = $category;
    }
    
    if ($status !== '') {
        $whereConditions[] = "is_active = :status";
        $params[':status'] = $status;
    }
    
    $whereClause = implode(' AND ', $whereConditions);
    
    $sql = "
        SELECT m.*,
               (SELECT COUNT(*) FROM prescription_items WHERE medication_id = m.id) as usage_count
        FROM medications m
        WHERE $whereClause
        ORDER BY m.medication_name_ar
    ";
    
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $medications = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $categoriesStmt = $pdo->query("SELECT DISTINCT category FROM medications WHERE category IS NOT NULL AND category != '' ORDER BY category");
    $categories = $categoriesStmt->fetchAll(PDO::FETCH_COLUMN);
    
    $stats = getMedicationsStats($pdo);
    ?>
    
    <!-- Stats -->
    <div class="summary-grid fade-in-up">
        <div class="summary-card">
            <div class="stat-value"><?php echo $stats['total_medications']; ?> <small>دواء</small></div>
            <div class="stat-label"><i class="fas fa-capsules text-primary ms-1"></i>إجمالي الأدوية</div>
            <div class="stat-sub"><?php echo $stats['active_medications']; ?> نشط</div>
        </div>
        <div class="summary-card">
            <div class="stat-value"><?php echo $stats['active_medications']; ?> <small>دواء</small></div>
            <div class="stat-label"><i class="fas fa-check-circle text-success ms-1"></i>الأدوية النشطة</div>
            <div class="stat-sub">من أصل <?php echo $stats['total_medications']; ?></div>
        </div>
        <div class="summary-card">
            <div class="stat-value"><?php echo $stats['total_categories']; ?> <small>تصنيف</small></div>
            <div class="stat-label"><i class="fas fa-tags text-warning ms-1"></i>التصنيفات</div>
        </div>
        <div class="summary-card">
            <div class="stat-value"><?php echo $stats['total_prescribed']; ?> <small>مرة</small></div>
            <div class="stat-label"><i class="fas fa-prescription text-info ms-1"></i>مرات الوصف</div>
        </div>
    </div>

    <!-- Page Header -->
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h5 class="mb-1"><i class="fas fa-pills text-primary me-2"></i>الأدوية</h5>
                <p class="text-muted mb-0 small">إدارة الأدوية والمستحضرات الطبية</p>
            </div>
            <?php if (hasPermission('medications', 'allow_add')): ?>
            <a href="medications.php?action=add" class="btn btn-light"><i class="fas fa-plus me-2"></i>دواء جديد</a>
            <?php endif; ?>
        </div>
    </div>

    <!-- Filter -->
    <div class="filter-card fade-in-up no-print">
        <form method="GET" class="row g-3">
            <div class="col-md-4">
                <input type="text" class="form-control" name="search" placeholder="بحث بالرمز، الاسم، أو الاسم العلمي..." value="<?php echo htmlspecialchars($search); ?>">
            </div>
            <div class="col-md-3">
                <select class="form-select" name="category">
                    <option value="">جميع التصنيفات</option>
                    <?php foreach ($categories as $cat): ?>
                    <option value="<?php echo htmlspecialchars($cat); ?>" <?php echo $category == $cat ? 'selected' : ''; ?>>
                        <?php echo htmlspecialchars($cat); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <select class="form-select" name="status">
                    <option value="">جميع الحالات</option>
                    <option value="1" <?php echo $status === '1' ? 'selected' : ''; ?>>نشط</option>
                    <option value="0" <?php echo $status === '0' ? 'selected' : ''; ?>>غير نشط</option>
                </select>
            </div>
            <div class="col-md-3">
                <button type="submit" class="btn btn-primary-custom w-100"><i class="fas fa-filter me-2"></i>تصفية</button>
            </div>
        </form>
    </div>

    <!-- Grid -->
    <?php if (empty($medications)): ?>
    <div class="empty-state fade-in-up">
        <i class="fas fa-capsules"></i>
        <h4>لا توجد أدوية</h4>
        <p class="text-muted small">لم يتم إضافة أي أدوية في النظام بعد.</p>
        <?php if (hasPermission('medications', 'allow_add')): ?>
        <a href="medications.php?action=add" class="btn btn-primary-custom"><i class="fas fa-plus me-2"></i>إضافة دواء جديد</a>
        <?php endif; ?>
    </div>
    <?php else: ?>
    <div class="role-grid">
        <?php $loopIdx = 0; foreach ($medications as $med): $loopIdx++; ?>
        <div class="role-card fade-in-up" style="animation-delay:<?php echo $loopIdx*0.04; ?>s">
            <div class="role-card-header">
                <div class="d-flex align-items-center gap-3">
                    <div class="role-icon-box"><i class="fas fa-pills"></i></div>
                    <div>
                        <div class="role-name-text"><?php echo htmlspecialchars($med['medication_name_ar']); ?></div>
                        <div class="role-key-text"><code><?php echo htmlspecialchars($med['medication_code']); ?></code></div>
                    </div>
                </div>
                <?php if ($med['is_active']): ?>
                <span class="status-badge-active"><i class="fas fa-check-circle"></i> نشط</span>
                <?php else: ?>
                <span class="status-badge-inactive"><i class="fas fa-ban"></i> غير نشط</span>
                <?php endif; ?>
            </div>
            <div class="role-card-body">
                <div class="role-desc"><?php echo htmlspecialchars($med['medication_name']); ?></div>
                <div class="role-stats">
                    <span class="role-stat-item"><i class="fas fa-tag text-primary"></i><?php echo htmlspecialchars($med['category'] ?? 'غير مصنف'); ?></span>
                    <span class="role-stat-item"><i class="fas fa-prescription text-success"></i><?php echo $med['usage_count']; ?> وصفة</span>
                    <?php if (!empty($med['strength'])): ?>
                    <span class="role-stat-item"><i class="fas fa-flask text-info"></i><?php echo htmlspecialchars($med['strength']); ?> <?php echo htmlspecialchars($med['unit'] ?? ''); ?></span>
                    <?php endif; ?>
                    <?php
                    $forms = [
                        'TABLET' => 'أقراص', 'CAPSULE' => 'كبسولات', 'SYRUP' => 'شراب',
                        'INJECTION' => 'حقن', 'CREAM' => 'كريم', 'OINTMENT' => 'مرهم',
                        'DROPS' => 'قطرات', 'INHALER' => 'بخاخ'
                    ];
                    $formLabel = $forms[$med['dosage_form']] ?? $med['dosage_form'];
                    if (!empty($formLabel)): ?>
                    <span class="role-stat-item"><i class="fas fa-cube text-warning"></i><?php echo htmlspecialchars($formLabel); ?></span>
                    <?php endif; ?>
                </div>
            </div>
            <div class="role-actions">
                <a href="medications.php?action=view&id=<?php echo $med['id']; ?>" class="action-btn view-btn" title="عرض التفاصيل"><i class="fas fa-eye"></i><span>عرض</span></a>
                <?php if (hasPermission('medications', 'allow_edit')): ?>
                <a href="medications.php?action=edit&id=<?php echo $med['id']; ?>" class="action-btn edit-btn" title="تعديل"><i class="fas fa-edit"></i><span>تعديل</span></a>
                <button class="action-btn edit-btn" onclick="toggleStatus(<?php echo $med['id']; ?>, '<?php echo addslashes($med['medication_name_ar']); ?>')" title="<?php echo $med['is_active'] ? 'تعطيل' : 'تفعيل'; ?>"><i class="fas fa-<?php echo $med['is_active'] ? 'ban' : 'check'; ?>"></i><span><?php echo $med['is_active'] ? 'تعطيل' : 'تفعيل'; ?></span></button>
                <?php endif; ?>
                <?php if (hasPermission('medications', 'allow_delete') && $med['usage_count'] == 0): ?>
                <a href="medications.php?action=delete&id=<?php echo $med['id']; ?>" class="action-btn delete-btn" title="حذف" onclick="return confirmDelete('<?php echo addslashes($med['medication_name_ar']); ?>')"><i class="fas fa-trash"></i><span>حذف</span></a>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php
}

function showAddMedicationForm($pdo) {
    ?>
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h5 class="mb-1"><i class="fas fa-plus-circle text-success me-2"></i>إضافة دواء جديد</h5>
                <p class="text-muted mb-0 small">إضافة دواء أو مستحضر طبي جديد إلى قاعدة البيانات</p>
            </div>
            <a href="medications.php" class="btn btn-light"><i class="fas fa-arrow-right me-2"></i>رجوع للقائمة</a>
        </div>
    </div>

    <div class="row justify-content-center fade-in-up">
        <div class="col-lg-12">
            <div class="form-card role-card card-item">
                <div class="card-item-header">
                    <h5 class="mb-0"><i class="fas fa-info-circle text-success me-2"></i>معلومات الدواء الأساسية</h5>
                </div>
                <div class="card-item-body">
                    <form method="POST" enctype="multipart/form-data">
                        <input type="hidden" name="action" value="add">
                        
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label">الاسم بالعربية <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="medication_name_ar" required placeholder="مثال: باراسيتامول">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">الاسم بالإنجليزية <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="medication_name" required placeholder="Example: Paracetamol">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">الاسم العلمي (Generic Name)</label>
                                <input type="text" class="form-control" name="generic_name" placeholder="مثال: Acetaminophen">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">التصنيف</label>
                                <input type="text" class="form-control" name="category" placeholder="مثال: مسكنات، مضادات حيوية، خافضات حرارة">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">شكل الجرعة</label>
                                <select class="form-select" name="dosage_form">
                                    <option value="">اختر شكل الجرعة</option>
                                    <option value="TABLET">أقراص (Tablet)</option>
                                    <option value="CAPSULE">كبسولات (Capsule)</option>
                                    <option value="SYRUP">شراب (Syrup)</option>
                                    <option value="INJECTION">حقن (Injection)</option>
                                    <option value="CREAM">كريم (Cream)</option>
                                    <option value="OINTMENT">مرهم (Ointment)</option>
                                    <option value="DROPS">قطرات (Drops)</option>
                                    <option value="INHALER">بخاخ (Inhaler)</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">التركيز</label>
                                <input type="text" class="form-control" name="strength" placeholder="مثال: 500، 250">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">وحدة القياس</label>
                                <select class="form-select" name="unit">
                                    <option value="">اختر الوحدة</option>
                                    <option value="mg">مليغرام (mg)</option>
                                    <option value="g">غرام (g)</option>
                                    <option value="ml">مليلتر (ml)</option>
                                    <option value="IU">وحدة دولية (IU)</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">تعليمات الاستخدام (عربي)</label>
                                <textarea class="form-control" name="instructions_ar" rows="3" placeholder="تعليمات الاستخدام بالعربية..."></textarea>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">تعليمات الاستخدام (English)</label>
                                <textarea class="form-control" name="instructions" rows="3" placeholder="Instructions in English..."></textarea>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">الأعراض الجانبية</label>
                                <textarea class="form-control" name="side_effects" rows="3" placeholder="الأعراض الجانبية المحتملة..."></textarea>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">موانع الاستخدام</label>
                                <textarea class="form-control" name="contraindications" rows="3" placeholder="موانع الاستخدام والتحذيرات..."></textarea>
                            </div>
                            <div class="col-12">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="is_active" id="is_active" checked>
                                    <label class="form-check-label" for="is_active">
                                        <i class="fas fa-check-circle text-success me-1"></i>نشط (متاح للوصف)
                                    </label>
                                </div>
                            </div>
                        </div>

                        <hr class="my-4">

                        <div class="d-flex justify-content-end gap-2">
                            <a href="medications.php" class="btn btn-outline-custom">إلغاء</a>
                            <button type="submit" class="btn btn-primary-custom"><i class="fas fa-save ms-2"></i>حفظ الدواء</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <?php
}

function showEditMedicationForm($pdo, $medicationId) {
    if (!$medicationId) {
        showMessage('error', 'معرف الدواء غير صالح');
        echo "<script>window.location.href = 'medications.php';</script>";
        exit;
    }
    
    $stmt = $pdo->prepare("SELECT * FROM medications WHERE id = ?");
    $stmt->execute([$medicationId]);
    $medication = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$medication) {
        showMessage('error', 'الدواء غير موجود');
        echo "<script>window.location.href = 'medications.php';</script>";
        exit;
    }
    ?>
    
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h5 class="mb-1"><i class="fas fa-edit text-warning me-2"></i>تعديل الدواء</h5>
                <p class="text-muted mb-0 small">رمز الدواء: <?php echo htmlspecialchars($medication['medication_code']); ?></p>
            </div>
            <div>
                <a href="medications.php?action=view&id=<?php echo $medication['id']; ?>" class="btn btn-light me-2"><i class="fas fa-eye me-2"></i>عرض التفاصيل</a>
                <a href="medications.php" class="btn btn-light"><i class="fas fa-arrow-right me-2"></i>رجوع للقائمة</a>
            </div>
        </div>
    </div>

    <div class="row justify-content-center fade-in-up">
        <div class="col-lg-12">
            <div class="form-card role-card card-item">
                <div class="card-item-header">
                    <h5 class="mb-0"><i class="fas fa-edit text-warning me-2"></i>تعديل معلومات الدواء</h5>
                </div>
                <div class="card-item-body">
                    <form method="POST">
                        <input type="hidden" name="action" value="edit">
                        
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="form-label">الاسم بالعربية <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="medication_name_ar" required 
                                       value="<?php echo htmlspecialchars($medication['medication_name_ar']); ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">الاسم بالإنجليزية <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" name="medication_name" required 
                                       value="<?php echo htmlspecialchars($medication['medication_name']); ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">الاسم العلمي (Generic Name)</label>
                                <input type="text" class="form-control" name="generic_name" 
                                       value="<?php echo htmlspecialchars($medication['generic_name'] ?? ''); ?>">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">التصنيف</label>
                                <input type="text" class="form-control" name="category" 
                                       value="<?php echo htmlspecialchars($medication['category'] ?? ''); ?>">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">شكل الجرعة</label>
                                <select class="form-select" name="dosage_form">
                                    <option value="">اختر شكل الجرعة</option>
                                    <option value="TABLET" <?php echo $medication['dosage_form'] == 'TABLET' ? 'selected' : ''; ?>>أقراص (Tablet)</option>
                                    <option value="CAPSULE" <?php echo $medication['dosage_form'] == 'CAPSULE' ? 'selected' : ''; ?>>كبسولات (Capsule)</option>
                                    <option value="SYRUP" <?php echo $medication['dosage_form'] == 'SYRUP' ? 'selected' : ''; ?>>شراب (Syrup)</option>
                                    <option value="INJECTION" <?php echo $medication['dosage_form'] == 'INJECTION' ? 'selected' : ''; ?>>حقن (Injection)</option>
                                    <option value="CREAM" <?php echo $medication['dosage_form'] == 'CREAM' ? 'selected' : ''; ?>>كريم (Cream)</option>
                                    <option value="OINTMENT" <?php echo $medication['dosage_form'] == 'OINTMENT' ? 'selected' : ''; ?>>مرهم (Ointment)</option>
                                    <option value="DROPS" <?php echo $medication['dosage_form'] == 'DROPS' ? 'selected' : ''; ?>>قطرات (Drops)</option>
                                    <option value="INHALER" <?php echo $medication['dosage_form'] == 'INHALER' ? 'selected' : ''; ?>>بخاخ (Inhaler)</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">التركيز</label>
                                <input type="text" class="form-control" name="strength" 
                                       value="<?php echo htmlspecialchars($medication['strength'] ?? ''); ?>">
                            </div>
                            <div class="col-md-4">
                                <label class="form-label">وحدة القياس</label>
                                <select class="form-select" name="unit">
                                    <option value="">اختر الوحدة</option>
                                    <option value="mg" <?php echo $medication['unit'] == 'mg' ? 'selected' : ''; ?>>مليغرام (mg)</option>
                                    <option value="g" <?php echo $medication['unit'] == 'g' ? 'selected' : ''; ?>>غرام (g)</option>
                                    <option value="ml" <?php echo $medication['unit'] == 'ml' ? 'selected' : ''; ?>>مليلتر (ml)</option>
                                    <option value="IU" <?php echo $medication['unit'] == 'IU' ? 'selected' : ''; ?>>وحدة دولية (IU)</option>
                                </select>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">تعليمات الاستخدام (عربي)</label>
                                <textarea class="form-control" name="instructions_ar" rows="3"><?php echo htmlspecialchars($medication['instructions_ar'] ?? ''); ?></textarea>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">تعليمات الاستخدام (English)</label>
                                <textarea class="form-control" name="instructions" rows="3"><?php echo htmlspecialchars($medication['instructions'] ?? ''); ?></textarea>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">الأعراض الجانبية</label>
                                <textarea class="form-control" name="side_effects" rows="3"><?php echo htmlspecialchars($medication['side_effects'] ?? ''); ?></textarea>
                            </div>
                            <div class="col-md-6">
                                <label class="form-label">موانع الاستخدام</label>
                                <textarea class="form-control" name="contraindications" rows="3"><?php echo htmlspecialchars($medication['contraindications'] ?? ''); ?></textarea>
                            </div>
                            <div class="col-12">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="is_active" id="is_active" <?php echo $medication['is_active'] ? 'checked' : ''; ?>>
                                    <label class="form-check-label" for="is_active">
                                        <i class="fas fa-check-circle text-success me-1"></i>نشط (متاح للوصف)
                                    </label>
                                </div>
                            </div>
                        </div>

                        <hr class="my-4">

                        <div class="d-flex justify-content-end gap-2">
                            <a href="medications.php" class="btn btn-outline-custom">إلغاء</a>
                            <button type="submit" class="btn btn-primary-custom"><i class="fas fa-save ms-2"></i>حفظ التعديلات</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
    <?php
}

function showMedicationDetails($pdo, $medicationId) {
    if (!$medicationId) {
        showMessage('error', 'معرف الدواء غير صالح');
        echo "<script>window.location.href = 'medications.php';</script>";
        exit;
    }
    
    $stmt = $pdo->prepare("
        SELECT m.*,
               (SELECT COUNT(*) FROM prescription_items WHERE medication_id = m.id) as usage_count
        FROM medications m
        WHERE m.id = ?
    ");
    $stmt->execute([$medicationId]);
    $medication = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$medication) {
        showMessage('error', 'الدواء غير موجود');
        echo "<script>window.location.href = 'medications.php';</script>";
        exit;
    }
    
    $prescStmt = $pdo->prepare("
        SELECT p.prescription_number, p.prescription_date, p2.first_name, p2.last_name
        FROM prescription_items pi
        JOIN prescriptions p ON pi.prescription_id = p.id
        JOIN patients p2 ON p.patient_id = p2.id
        WHERE pi.medication_id = ?
        ORDER BY p.prescription_date DESC
        LIMIT 10
    ");
    $prescStmt->execute([$medicationId]);
    $prescriptions = $prescStmt->fetchAll(PDO::FETCH_ASSOC);
    
    $forms = [
        'TABLET' => 'أقراص',
        'CAPSULE' => 'كبسولات',
        'SYRUP' => 'شراب',
        'INJECTION' => 'حقن',
        'CREAM' => 'كريم',
        'OINTMENT' => 'مرهم',
        'DROPS' => 'قطرات',
        'INHALER' => 'بخاخ'
    ];
    ?>
    
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h5 class="mb-1"><i class="fas fa-capsules text-primary me-2"></i>تفاصيل الدواء</h5>
                <p class="text-muted mb-0 small">رمز الدواء: <?php echo htmlspecialchars($medication['medication_code']); ?></p>
            </div>
            <div>
                <a href="medications.php" class="btn btn-light me-2"><i class="fas fa-arrow-right me-2"></i>رجوع للقائمة</a>
                <?php if (hasPermission('medications', 'allow_edit')): ?>
                <a href="medications.php?action=edit&id=<?php echo $medication['id']; ?>" class="btn btn-light"><i class="fas fa-edit me-2"></i>تعديل</a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="row">
        <div class="col-md-8">
            <div class="form-card role-card card-item mb-4 fade-in-up">
                <div class="card-item-header">
                    <h5 class="mb-0"><i class="fas fa-info-circle text-primary me-2"></i>معلومات الدواء</h5>
                </div>
                <div class="card-item-body">
                    <div class="row g-3 mb-4">
                        <div class="col-md-6">
                            <div class="bg-light p-3 rounded">
                                <small class="text-muted">الاسم بالعربية</small>
                                <h4 class="mb-0"><?php echo htmlspecialchars($medication['medication_name_ar']); ?></h4>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="bg-light p-3 rounded">
                                <small class="text-muted">الاسم بالإنجليزية</small>
                                <h4 class="mb-0"><?php echo htmlspecialchars($medication['medication_name']); ?></h4>
                            </div>
                        </div>
                    </div>

                    <div class="row g-3 mb-4">
                        <div class="col-md-6">
                            <strong>الاسم العلمي:</strong>
                            <div><?php echo htmlspecialchars($medication['generic_name'] ?? '---'); ?></div>
                        </div>
                        <div class="col-md-6">
                            <strong>التصنيف:</strong>
                            <div><?php echo htmlspecialchars($medication['category'] ?? '---'); ?></div>
                        </div>
                    </div>

                    <div class="row g-3 mb-4">
                        <div class="col-md-4">
                            <strong>شكل الجرعة:</strong>
                            <div><?php echo $forms[$medication['dosage_form']] ?? htmlspecialchars($medication['dosage_form'] ?? '---'); ?></div>
                        </div>
                        <div class="col-md-4">
                            <strong>التركيز:</strong>
                            <div>
                                <?php if (!empty($medication['strength'])): ?>
                                <?php echo htmlspecialchars($medication['strength']); ?>
                                <?php if (!empty($medication['unit'])): ?>
                                <small class="text-muted"><?php echo htmlspecialchars($medication['unit']); ?></small>
                                <?php endif; ?>
                                <?php else: ?>
                                ---
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <strong>الحالة:</strong>
                            <div>
                                <?php if ($medication['is_active']): ?>
                                <span class="status-badge-active">نشط</span>
                                <?php else: ?>
                                <span class="status-badge-inactive">غير نشط</span>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                    <?php if (!empty($medication['instructions_ar']) || !empty($medication['instructions'])): ?>
                    <h6 class="fw-bold mt-4 mb-3"><i class="fas fa-info-circle ms-2"></i>تعليمات الاستخدام</h6>
                    <div class="row g-3 mb-4">
                        <?php if (!empty($medication['instructions_ar'])): ?>
                        <div class="col-md-6">
                            <strong>عربي:</strong>
                            <div class="p-2 bg-light rounded mt-1"><?php echo nl2br(htmlspecialchars($medication['instructions_ar'])); ?></div>
                        </div>
                        <?php endif; ?>
                        <?php if (!empty($medication['instructions'])): ?>
                        <div class="col-md-6">
                            <strong>English:</strong>
                            <div class="p-2 bg-light rounded mt-1"><?php echo nl2br(htmlspecialchars($medication['instructions'])); ?></div>
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($medication['side_effects'])): ?>
                    <h6 class="fw-bold mt-4 mb-3"><i class="fas fa-exclamation-triangle text-warning ms-2"></i>الأعراض الجانبية</h6>
                    <div class="mb-4 p-2 bg-light rounded">
                        <?php echo nl2br(htmlspecialchars($medication['side_effects'])); ?>
                    </div>
                    <?php endif; ?>

                    <?php if (!empty($medication['contraindications'])): ?>
                    <h6 class="fw-bold mt-4 mb-3"><i class="fas fa-ban text-danger ms-2"></i>موانع الاستخدام</h6>
                    <div class="mb-4 p-2 bg-light rounded">
                        <?php echo nl2br(htmlspecialchars($medication['contraindications'])); ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (!empty($prescriptions)): ?>
            <div class="form-card role-card card-item mb-4 fade-in-up">
                <div class="card-item-header">
                    <h5 class="mb-0"><i class="fas fa-prescription ms-2"></i>الوصفات التي تحتوي على هذا الدواء</h5>
                </div>
                <div class="card-item-body">
                    <div class="table-responsive">
                        <table class="table table-sm">
                            <thead>
                                <tr>
                                    <th>رقم الوصفة</th>
                                    <th>المريض</th>
                                    <th>التاريخ</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($prescriptions as $presc): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($presc['prescription_number']); ?></td>
                                    <td><?php echo htmlspecialchars($presc['first_name'] . ' ' . $presc['last_name']); ?></td>
                                    <td><?php echo formatDate($presc['prescription_date']); ?></td>
                                    <td>
                                        <a href="medical_records.php?action=view_prescription&id=<?php echo $presc['id']; ?>" class="btn btn-sm btn-outline-custom">
                                            <i class="fas fa-eye"></i>
                                        </a>
                                    </td>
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
            <div class="form-card role-card card-item mb-4 fade-in-up">
                <div class="card-item-header">
                    <h5 class="mb-0"><i class="fas fa-chart-line ms-2"></i>إحصائيات</h5>
                </div>
                <div class="card-item-body">
                    <div class="summary-card mb-3 text-center">
                        <div class="stat-value"><?php echo $medication['usage_count']; ?></div>
                        <div class="stat-label">مرة تم وصف هذا الدواء</div>
                    </div>
                    <div class="d-grid gap-2 mt-3">
                        <a href="medical_records.php?action=add_prescription" class="btn btn-primary-custom">
                            <i class="fas fa-prescription ms-2"></i>وصف هذا الدواء
                        </a>
                    </div>
                </div>
            </div>

            <div class="form-card role-card card-item fade-in-up">
                <div class="card-item-header">
                    <h5 class="mb-0"><i class="fas fa-clock ms-2"></i>معلومات التسجيل</h5>
                </div>
                <div class="card-item-body">
                    <div class="mb-2">
                        <strong>تاريخ الإنشاء:</strong>
                        <div><?php echo formatDate($medication['created_at']); ?></div>
                    </div>
                    <?php if ($medication['updated_at'] != $medication['created_at']): ?>
                    <div class="mb-2">
                        <strong>آخر تحديث:</strong>
                        <div><?php echo formatDate($medication['updated_at']); ?></div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <?php
}

include '../../includes/footer.php';
?>
