<?php
// pages/dental_labs/dental_labs.php
require_once '../../config/config.php';
require_once '../../config/permissions.php';

// التحقق من تسجيل الدخول
if (!isset($_SESSION['user_id'])) {
    echo "<script>window.location.href = '../../auth/login.php';</script>";
    exit;
}

// التحقق من الصلاحيات
if (!hasPermission('dental_labs', 'allow_view')) {
    echo "<script>window.location.href = '../../unauthorized.php';</script>";
    exit;
}

// دوال مساعدة
function formatCurrency2($amount) {
    if (empty($amount)) return '0.00';
    return number_format((float)$amount, 2);
}

// =====================================================
// دوال جلب البيانات
// =====================================================

function getDentalLaboratoriesList($pdo) {
    try {
        $stmt = $pdo->query("
            SELECT id, lab_code, lab_name_ar, lab_name, contact_person, 
                   phone, mobile, email, address, specialization, 
                   quality_rating, delivery_speed_rating, is_active, is_approved
            FROM laboratories 
            WHERE lab_type IN ('DENTAL', 'PROSTHETIC')
            ORDER BY is_approved DESC, quality_rating DESC, lab_name_ar
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error getting dental labs: " . $e->getMessage());
        return [];
    }
}

function getDentalWorkTypes($pdo) {
    try {
        $stmt = $pdo->query("
            SELECT id, type_code, type_name_ar, type_name, work_type,
                   description_ar, estimated_duration, standard_cost, standard_price, currency,
                   is_active
            FROM lab_service_types
            WHERE lab_type IN ('DENTAL', 'PROSTHETIC')
            ORDER BY work_type, type_name_ar
        ");
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        error_log("Error getting work types: " . $e->getMessage());
        return [];
    }
}

// دالة إنشاء رقم طلب المختبر
function generateDentalLabRequestNumber($pdo) {
    $year = date('Y');
    $stmt = $pdo->prepare("SELECT request_number FROM lab_requests WHERE request_number LIKE ? ORDER BY id DESC LIMIT 1");
    $stmt->execute(["DEN-{$year}-%"]);
    $lastRequest = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if ($lastRequest) {
        $lastNumber = intval(substr($lastRequest['request_number'], -4));
        $newNumber = str_pad($lastNumber + 1, 4, '0', STR_PAD_LEFT);
    } else {
        $newNumber = '0001';
    }
    
    return "DEN-{$year}-{$newNumber}";
}

// دالة جلب إحصائيات مختبرات الأسنان
function getDentalLabStats($pdo) {
    $stats = [];
    
    try {
        // إحصائيات الطلبات
        $requestsStmt = $pdo->query("
            SELECT 
                COUNT(*) as total_requests,
                SUM(CASE WHEN status = 'REQUESTED' THEN 1 ELSE 0 END) as pending,
                SUM(CASE WHEN status = 'SENT_TO_LAB' THEN 1 ELSE 0 END) as sent,
                SUM(CASE WHEN status = 'IN_PROGRESS' THEN 1 ELSE 0 END) as in_progress,
                SUM(CASE WHEN status = 'READY' THEN 1 ELSE 0 END) as ready,
                SUM(CASE WHEN status = 'DELIVERED' THEN 1 ELSE 0 END) as delivered,
                SUM(CASE WHEN status = 'APPROVED' THEN 1 ELSE 0 END) as approved,
                SUM(CASE WHEN status = 'RETURNED' THEN 1 ELSE 0 END) as returned,
                SUM(CASE WHEN status = 'REJECTED' THEN 1 ELSE 0 END) as rejected,
                SUM(CASE WHEN status = 'CANCELLED' THEN 1 ELSE 0 END) as cancelled
            FROM lab_requests
            WHERE request_type = 'PROSTHETIC'
            AND DATE(request_date) >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
        ");
        $stats['requests'] = $requestsStmt->fetch(PDO::FETCH_ASSOC);
        
        // إحصائيات المختبرات
        $labsStmt = $pdo->query("
            SELECT 
                COUNT(*) as total_labs,
                SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active_labs,
                SUM(CASE WHEN is_approved = 1 THEN 1 ELSE 0 END) as approved_labs,
                AVG(quality_rating) as avg_quality_rating,
                AVG(delivery_speed_rating) as avg_delivery_rating
            FROM laboratories
            WHERE lab_type = 'DENTAL' OR lab_type = 'PROSTHETIC'
        ");
        $stats['labs'] = $labsStmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$stats['requests']) $stats['requests'] = ['total_requests' => 0, 'pending' => 0, 'sent' => 0, 'in_progress' => 0, 'ready' => 0, 'delivered' => 0, 'approved' => 0, 'returned' => 0, 'rejected' => 0, 'cancelled' => 0];
        if (!$stats['labs']) $stats['labs'] = ['total_labs' => 0, 'active_labs' => 0, 'approved_labs' => 0, 'avg_quality_rating' => 0, 'avg_delivery_rating' => 0];
        
    } catch (PDOException $e) {
        error_log("Error getting dental lab stats: " . $e->getMessage());
        $stats['requests'] = ['total_requests' => 0, 'pending' => 0, 'sent' => 0, 'in_progress' => 0, 'ready' => 0, 'delivered' => 0, 'approved' => 0, 'returned' => 0, 'rejected' => 0, 'cancelled' => 0];
        $stats['labs'] = ['total_labs' => 0, 'active_labs' => 0, 'approved_labs' => 0, 'avg_quality_rating' => 0, 'avg_delivery_rating' => 0];
    }
    
    return $stats;
}

/**
 * دالة تحديث حالة طلب المختبر
 */
function updateDentalLabRequestStatus($pdo, $requestId, $newStatus, $notes = null) {
    try {
        $pdo->beginTransaction();
        
        // التحقق من وجود الطلب
        $checkStmt = $pdo->prepare("SELECT id, status FROM lab_requests WHERE id = ? AND request_type = 'PROSTHETIC'");
        $checkStmt->execute([$requestId]);
        $request = $checkStmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$request) {
            throw new Exception('الطلب غير موجود');
        }
        
        // تحديث حالة الطلب
        $updateStmt = $pdo->prepare("
            UPDATE lab_requests SET 
                status = :status,
                updated_at = NOW()
            WHERE id = :id
        ");
        $updateStmt->execute([
            ':status' => $newStatus,
            ':id' => $requestId
        ]);
        
        // تسجيل التغيير في سجل الحالة
        $historyStmt = $pdo->prepare("
            INSERT INTO lab_request_status_history (lab_request_id, status, notes, changed_by, changed_at)
            VALUES (:lab_request_id, :status, :notes, :changed_by, NOW())
        ");
        $historyStmt->execute([
            ':lab_request_id' => $requestId,
            ':status' => $newStatus,
            ':notes' => $notes,
            ':changed_by' => $_SESSION['user_id']
        ]);
        
        // تحديث التواريخ حسب الحالة
        if ($newStatus == 'SENT_TO_LAB') {
            $pdo->prepare("UPDATE lab_requests SET sent_date = NOW() WHERE id = ?")->execute([$requestId]);
        } elseif ($newStatus == 'IN_PROGRESS') {
            $pdo->prepare("UPDATE lab_requests SET lab_received_date = NOW() WHERE id = ?")->execute([$requestId]);
        } elseif ($newStatus == 'READY') {
            $pdo->prepare("UPDATE lab_requests SET lab_completed_date = NOW() WHERE id = ?")->execute([$requestId]);
        } elseif ($newStatus == 'DELIVERED') {
            $pdo->prepare("UPDATE lab_requests SET actual_delivery_date = NOW() WHERE id = ?")->execute([$requestId]);
        }
        
        $pdo->commit();
        
        // تسجيل في سجل التدقيق
        logAudit($pdo, 'UPDATE_STATUS', 'lab_requests', $requestId, null, ['status' => $newStatus]);
        
        return true;
        
    } catch (Exception $e) {
        $pdo->rollBack();
        error_log("Error updating request status: " . $e->getMessage());
        return false;
    }
}

// معالجة POST - يجب أن تكون قبل أي إخراج HTML
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $data = cleanInput($_POST);
    
    try {
        // التحقق من نوع الإجراء
        if (isset($data['action'])) {
            switch ($data['action']) {
                case 'update_status':
                    $requestId = isset($data['id']) ? (int)$data['id'] : 0;
                    $newStatus = isset($data['status']) ? $data['status'] : '';
                    $notes = isset($data['notes']) ? $data['notes'] : null;
                    
                    if ($requestId && $newStatus) {
                        $result = updateDentalLabRequestStatus($pdo, $requestId, $newStatus, $notes);
                        if ($result) {
                            $_SESSION['message'] = ['type' => 'success', 'text' => 'تم تحديث حالة الطلب بنجاح'];
                        } else {
                            $_SESSION['message'] = ['type' => 'error', 'text' => 'حدث خطأ أثناء تحديث حالة الطلب'];
                        }
                    } else {
                        $_SESSION['message'] = ['type' => 'error', 'text' => 'بيانات غير مكتملة'];
                    }
                    header('Location: dental_labs.php?tab=requests&action=view_request&id=' . $requestId);
                    exit;
                    break;
                    
                case 'add_request':
                    // معالجة إضافة طلب جديد
                    $_SESSION['message'] = ['type' => 'success', 'text' => 'تم إضافة الطلب بنجاح'];
                    header('Location: dental_labs.php?tab=requests');
                    exit;
                    break;
                    
                case 'edit_request':
                    // معالجة تعديل طلب
                    $_SESSION['message'] = ['type' => 'success', 'text' => 'تم تعديل الطلب بنجاح'];
                    header('Location: dental_labs.php?tab=requests');
                    exit;
                    break;
                    
                case 'add_lab':
                    $_SESSION['message'] = ['type' => 'success', 'text' => 'تم إضافة المختبر بنجاح'];
                    header('Location: dental_labs.php?tab=labs');
                    exit;
                    break;
                    
                case 'edit_lab':
                    $_SESSION['message'] = ['type' => 'success', 'text' => 'تم تعديل المختبر بنجاح'];
                    header('Location: dental_labs.php?tab=labs');
                    exit;
                    break;
                    
                case 'delete_lab':
                    $_SESSION['message'] = ['type' => 'success', 'text' => 'تم حذف المختبر بنجاح'];
                    header('Location: dental_labs.php?tab=labs');
                    exit;
                    break;
                    
                case 'approve_lab':
                    $_SESSION['message'] = ['type' => 'success', 'text' => 'تم تغيير حالة الاعتماد بنجاح'];
                    header('Location: dental_labs.php?tab=labs');
                    exit;
                    break;
                    
                case 'add_work_type':
                    $_SESSION['message'] = ['type' => 'success', 'text' => 'تم إضافة نوع العمل بنجاح'];
                    header('Location: dental_labs.php?tab=work_types');
                    exit;
                    break;
                    
                case 'edit_work_type':
                    $_SESSION['message'] = ['type' => 'success', 'text' => 'تم تعديل نوع العمل بنجاح'];
                    header('Location: dental_labs.php?tab=work_types');
                    exit;
                    break;
                    
                case 'delete_work_type':
                    $_SESSION['message'] = ['type' => 'success', 'text' => 'تم حذف نوع العمل بنجاح'];
                    header('Location: dental_labs.php?tab=work_types');
                    exit;
                    break;
            }
        }
    } catch (Exception $e) {
        $_SESSION['message'] = ['type' => 'error', 'text' => 'حدث خطأ: '];
        header("Location: dental_labs.php");
        exit;
    }
}

// معالجة GET للتغيير المباشر للحالة (اختياري)
$action = $_GET['action'] ?? 'list';
$labRequestId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$labId = isset($_GET['lab_id']) ? (int)$_GET['lab_id'] : 0;
$workId = isset($_GET['work_id']) ? (int)$_GET['work_id'] : 0;

// تضمين الهيدر
include '../../includes/header.php';

// عرض المحتوى
$activeTab = $_GET['tab'] ?? 'requests';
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
                
                <div class="page-header fade-in-up">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
                        <div>
                            <h2><i class="fas fa-tooth me-2"></i>مختبر الأسنان</h2>
                            <p class="mb-0 small">إدارة طلبات ومتابعة مختبر الأسنان</p>
                        </div>
                        <?php if (hasPermission('dental_labs', 'allow_add')): ?>
                        <a href="dental_labs.php?tab=requests&action=add_request" class="btn btn-light"><i class="fas fa-plus me-2"></i>إضافة طلب</a>
                        <?php endif; ?>
                    </div>
                </div>
                
                <!-- تبويبات الصفحة -->
                <ul class="nav nav-tabs mb-4">
                    <li class="nav-item">
                        <a class="nav-link <?php echo $activeTab == 'requests' ? 'active' : ''; ?>" href="dental_labs.php?tab=requests">
                            <i class="fas fa-tooth ms-2"></i>طلبات التركيبات
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?php echo $activeTab == 'labs' ? 'active' : ''; ?>" href="dental_labs.php?tab=labs">
                            <i class="fas fa-industry ms-2"></i>مختبرات الأسنان
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?php echo $activeTab == 'work_types' ? 'active' : ''; ?>" href="dental_labs.php?tab=work_types">
                            <i class="fas fa-cogs ms-2"></i>أنواع العمل
                        </a>
                    </li>
                </ul>
                
                <?php
                // عرض المحتوى حسب التبويب والإجراء
                if ($action == 'add_request' && $activeTab == 'requests') {
                    showAddDentalLabRequestForm($pdo);
                } elseif ($action == 'edit_request' && $activeTab == 'requests') {
                    showEditDentalLabRequestForm($pdo, $labRequestId);
                } elseif ($action == 'view_request' && $activeTab == 'requests') {
                    showDentalLabRequestDetails($pdo, $labRequestId);
                } elseif ($action == 'add_lab' && $activeTab == 'labs') {
                    showAddDentalLaboratoryForm($pdo);
                } elseif ($action == 'edit_lab' && $activeTab == 'labs') {
                    showEditDentalLaboratoryForm($pdo, $labId);
                } elseif ($action == 'view_lab' && $activeTab == 'labs') {
                    showDentalLaboratoryDetails($pdo, $labId);
                } elseif ($action == 'add_work_type' && $activeTab == 'work_types') {
                    showAddDentalWorkTypeForm($pdo);
                } elseif ($action == 'edit_work_type' && $activeTab == 'work_types') {
                    showEditDentalWorkTypeForm($pdo, $workId);
                } elseif ($activeTab == 'requests') {
                    showDentalLabRequestsList($pdo);
                } elseif ($activeTab == 'labs') {
                    showDentalLaboratoriesList($pdo);
                } elseif ($activeTab == 'work_types') {
                    showDentalWorkTypesList($pdo);
                }
                ?>
            </div>
        </div>
    </div>
</div>

<style>
.dental-card {
    background: var(--card-bg);
    border-radius: var(--radius-md);
    box-shadow: var(--card-shadow);
    transition: all 0.3s ease;
    border: none;
    height: 100%;
}

.dental-card:hover {
    box-shadow: var(--shadow-lg);
}

.section-title {
    color: var(--secondary);
    font-size: 1rem;
    font-weight: 600;
    margin-bottom: 15px;
    padding-bottom: 10px;
    border-bottom: 2px solid var(--border-color);
}

.section-title i {
    color: var(--primary);
    margin-left: 8px;
}

.status-badge {
    display: inline-block;
    padding: 3px 10px;
    border-radius: 20px;
    font-size: .72rem;
    font-weight: 600;
}

.status-requested { background: var(--warning); color: var(--light); }
.status-sent_to_lab { background: var(--warning); color: var(--light); }
.status-in_progress { background: var(--info); color: var(--light); }
.status-ready { background: var(--success); color: var(--light); }
.status-delivered { background: var(--success); color: var(--light); }
.status-approved { background: var(--success); color: var(--light); }
.status-returned { background: var(--danger); color: var(--light); }
.status-rejected { background: var(--danger); color: var(--light); }
.status-cancelled { background: var(--secondary); color: var(--light); }
.status-badge-active { background: var(--primary); color: var(--light); padding: 3px 10px; border-radius: 20px; font-size: .72rem; font-weight: 600; display: inline-block; }
.status-badge-inactive { background: var(--secondary); color: var(--light); padding: 3px 10px; border-radius: 20px; font-size: .72rem; font-weight: 600; display: inline-block; }

.priority-badge {
    display: inline-block;
    padding: 3px 10px;
    border-radius: 20px;
    font-size: .72rem;
    font-weight: 600;
}

.priority-low { background: var(--success); color: var(--light); }
.priority-normal { background: var(--info); color: var(--light); }
.priority-high { background: var(--warning); color: var(--light); }
.priority-urgent { background: var(--danger); color: var(--light); }

.rating-stars {
    color: var(--warning);
    font-size: 0.8rem;
}

.search-box {
    position: relative;
}

.search-box .search-icon {
    position: absolute;
    left: 10px;
    top: 50%;
    transform: translateY(-50%);
    color: var(--text-muted);
}

.work-type-badge {
    display: inline-block;
    padding: 2px 8px;
    border-radius: 12px;
    font-size: 0.7rem;
    background: var(--light);
    color: var(--text-color);
}

.tooth-btn {
    width: 45px;
    margin: 2px;
}

@media (max-width: 768px) {
    .dental-card .card-body {
        padding: 1rem;
    }
}
</style>


<script>
function confirmDelete(itemName) {
    return confirm('هل أنت متأكد من حذف "' + itemName + '"؟');
}

function updateRequestStatus(requestId) {
    var form = document.getElementById('status_form_' + requestId);
    if (form) {
        var selectedStatus = form.querySelector('select[name="status"]').value;
        if (confirm('هل أنت متأكد من تغيير حالة هذا الطلب؟')) {
            form.submit();
        }
    }
}

function showToothSelector() {
    var modal = new bootstrap.Modal(document.getElementById('toothSelectorModal'));
    modal.show();
}

function selectTooth(toothNumber) {
    var input = document.getElementById('tooth_numbers');
    if (input) {
        var currentValue = input.value;
        if (currentValue) {
            input.value = currentValue + ', ' + toothNumber;
        } else {
            input.value = toothNumber;
        }
    }
}
</script>

<?php
// =====================================================
// دوال العرض الرئيسية (المختصرة للتوضيح)
// =====================================================

function showDentalLabRequestsList($pdo) {
    $search = $_GET['search'] ?? '';
    $status = $_GET['status'] ?? '';
    $labId = isset($_GET['lab_id']) ? (int)$_GET['lab_id'] : 0;
    $dateFrom = $_GET['date_from'] ?? '';
    $dateTo = $_GET['date_to'] ?? '';
    
    $sql = "
        SELECT lr.*, 
               p.first_name, p.last_name, p.patient_number,
               CONCAT(d.first_name, ' ', d.last_name) as doctor_name,
               lab.lab_name_ar,
               (SELECT COUNT(*) FROM lab_request_items WHERE lab_request_id = lr.id) as items_count
        FROM lab_requests lr
        LEFT JOIN patients p ON lr.patient_id = p.id
        LEFT JOIN employees d ON lr.doctor_id = d.id
        LEFT JOIN laboratories lab ON lr.lab_id = lab.id
        WHERE lr.request_type = 'PROSTHETIC'
    ";
    
    $params = [];
    
    if (!empty($search)) {
        $sql .= " AND (lr.request_number LIKE :search OR p.first_name LIKE :search OR p.last_name LIKE :search)";
        $params[':search'] = "%$search%";
    }
    
    if (!empty($status)) {
        $sql .= " AND lr.status = :status";
        $params[':status'] = $status;
    }
    
    if ($labId > 0) {
        $sql .= " AND lr.lab_id = :lab_id";
        $params[':lab_id'] = $labId;
    }
    
    if (!empty($dateFrom)) {
        $sql .= " AND DATE(lr.request_date) >= :date_from";
        $params[':date_from'] = $dateFrom;
    }
    
    if (!empty($dateTo)) {
        $sql .= " AND DATE(lr.request_date) <= :date_to";
        $params[':date_to'] = $dateTo;
    }
    
    $sql .= " ORDER BY lr.request_date DESC, lr.id DESC";
    
    $stmt = $pdo->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->execute();
    $requests = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $labs = getDentalLaboratoriesList($pdo);
    $stats = getDentalLabStats($pdo);
    
    $statusLabels = [
        'REQUESTED' => 'قيد الطلب',
        'SENT_TO_LAB' => 'مرسل للمختبر',
        'IN_PROGRESS' => 'قيد التنفيذ',
        'READY' => 'جاهز للتسليم',
        'DELIVERED' => 'تم التسليم',
        'APPROVED' => 'معتمد',
        'RETURNED' => 'مُعاد',
        'REJECTED' => 'مرفوض',
        'CANCELLED' => 'ملغي'
    ];
    
    $priorityLabels = ['LOW' => 'منخفضة', 'NORMAL' => 'عادية', 'HIGH' => 'عالية', 'URGENT' => 'عاجلة'];
    ?>
    
    <!-- الإحصائيات السريعة -->
    <div class="row mb-4">
        <div class="col-6 col-md-2 mb-3">
            <div class="card stat-card border-start border-primary border-4">
                <div class="card-body text-center text-md-start">
                    <div class="small text-primary">إجمالي الطلبات</div>
                    <div class="h4 mb-0 fw-bold"><?php echo $stats['requests']['total_requests']; ?></div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-2 mb-3">
            <div class="card stat-card border-start border-warning border-4">
                <div class="card-body text-center text-md-start">
                    <div class="small text-warning">قيد الانتظار</div>
                    <div class="h4 mb-0 fw-bold"><?php echo $stats['requests']['pending']; ?></div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-2 mb-3">
            <div class="card stat-card border-start border-info border-4">
                <div class="card-body text-center text-md-start">
                    <div class="small text-info">قيد التنفيذ</div>
                    <div class="h4 mb-0 fw-bold"><?php echo $stats['requests']['in_progress']; ?></div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-2 mb-3">
            <div class="card stat-card border-start border-success border-4">
                <div class="card-body text-center text-md-start">
                    <div class="small text-success">جاهز للتسليم</div>
                    <div class="h4 mb-0 fw-bold"><?php echo $stats['requests']['ready']; ?></div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-2 mb-3">
            <div class="card stat-card border-start border-secondary border-4">
                <div class="card-body text-center text-md-start">
                    <div class="small text-secondary">تم التسليم</div>
                    <div class="h4 mb-0 fw-bold"><?php echo $stats['requests']['delivered']; ?></div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-2 mb-3">
            <div class="card stat-card border-start border-danger border-4">
                <div class="card-body text-center text-md-start">
                    <div class="small text-danger">مُعاد</div>
                    <div class="h4 mb-0 fw-bold"><?php echo $stats['requests']['returned']; ?></div>
                </div>
            </div>
        </div>
    </div>
    
    <!-- البحث والتصفية -->
    <div class="card mb-4">
        <div class="card-body">
            <form method="GET" action="?" class="row g-3">
                <input type="hidden" name="tab" value="requests">
                <div class="col-12 col-md-3">
                    <div class="search-box">
                        <input type="text" class="form-control" name="search" placeholder="بحث برقم الطلب أو اسم المريض..." value="<?php echo htmlspecialchars($_GET['search'] ?? ''); ?>">
                        <i class="fas fa-search search-icon"></i>
                    </div>
                </div>
                <div class="col-6 col-md-2">
                    <select class="form-select" name="status">
                        <option value="">جميع الحالات</option>
                        <option value="REQUESTED" <?php echo ($_GET['status'] ?? '') == 'REQUESTED' ? 'selected' : ''; ?>>قيد الطلب</option>
                        <option value="SENT_TO_LAB" <?php echo ($_GET['status'] ?? '') == 'SENT_TO_LAB' ? 'selected' : ''; ?>>مرسل للمختبر</option>
                        <option value="IN_PROGRESS" <?php echo ($_GET['status'] ?? '') == 'IN_PROGRESS' ? 'selected' : ''; ?>>قيد التنفيذ</option>
                        <option value="READY" <?php echo ($_GET['status'] ?? '') == 'READY' ? 'selected' : ''; ?>>جاهز للتسليم</option>
                        <option value="DELIVERED" <?php echo ($_GET['status'] ?? '') == 'DELIVERED' ? 'selected' : ''; ?>>تم التسليم</option>
                        <option value="APPROVED" <?php echo ($_GET['status'] ?? '') == 'APPROVED' ? 'selected' : ''; ?>>معتمد</option>
                        <option value="RETURNED" <?php echo ($_GET['status'] ?? '') == 'RETURNED' ? 'selected' : ''; ?>>مُعاد للمختبر</option>
                    </select>
                </div>
                <div class="col-6 col-md-2">
                    <select class="form-select" name="lab_id">
                        <option value="">جميع المختبرات</option>
                        <?php foreach ($labs as $lab): ?>
                        <option value="<?php echo $lab['id']; ?>" <?php echo ($_GET['lab_id'] ?? 0) == $lab['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($lab['lab_name_ar']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-2">
                    <input type="date" class="form-control" name="date_from" placeholder="من تاريخ" value="<?php echo htmlspecialchars($_GET['date_from'] ?? ''); ?>">
                </div>
                <div class="col-6 col-md-2">
                    <input type="date" class="form-control" name="date_to" placeholder="إلى تاريخ" value="<?php echo htmlspecialchars($_GET['date_to'] ?? ''); ?>">
                </div>
                <div class="col-12 col-md-1">
                    <button type="submit" class="btn btn-outline-primary w-100"><i class="fas fa-filter"></i></button>
                </div>
            </form>
        </div>
    </div>
    
    <div class="role-grid">
        <?php if (empty($requests)): ?>
        <div class="empty-state fade-in-up">
            <i class="fas fa-tooth"></i>
            <h4>لا توجد طلبات</h4>
            <p class="text-muted small">لا توجد طلبات تركيب في هذا القسم</p>
        </div>
        <?php else: ?>
        <?php foreach ($requests as $req): ?>
        <div class="role-card card-item fade-in-up">
            <div class="role-card-header card-item-header">
                <div class="d-flex align-items-center gap-3">
                    <div class="role-icon-box card-icon-box"><i class="fas fa-tooth"></i></div>
                    <div>
                        <div class="role-name-text card-title"><?php echo htmlspecialchars($req['request_number']); ?></div>
                        <div class="role-key-text card-subtitle">#<?php echo $req['id']; ?></div>
                    </div>
                </div>
                <span class="status-badge <?php echo 'status-' . strtolower(str_replace('_', '-', $req['status'])); ?>">
                    <?php echo $statusLabels[$req['status']] ?? $req['status']; ?>
                </span>
            </div>
            <div class="role-card-body card-item-body">
                <div class="role-desc card-desc">
                    <strong><?php echo htmlspecialchars($req['first_name'] . ' ' . $req['last_name']); ?></strong>
                    <br><small class="text-muted"><?php echo htmlspecialchars($req['patient_number']); ?></small>
                </div>
                <div class="role-stats card-stats">
                    <span class="role-stat-item card-stat"><i class="fas fa-user-md"></i> <?php echo htmlspecialchars($req['doctor_name']); ?></span>
                    <span class="role-stat-item card-stat"><i class="fas fa-industry"></i> <?php echo htmlspecialchars($req['lab_name_ar']); ?></span>
                    <span class="role-stat-item card-stat"><i class="fas fa-calendar"></i> <?php echo formatDate($req['request_date']); ?></span>
                    <span class="role-stat-item card-stat"><i class="fas fa-clock"></i> <?php echo $req['required_date'] ? formatDate($req['required_date']) : '---'; ?></span>
                    <span class="role-stat-item card-stat"><i class="fas fa-flag"></i> <span class="priority-badge <?php echo 'priority-' . strtolower($req['priority']); ?>"><?php echo $priorityLabels[$req['priority']] ?? $req['priority']; ?></span></span>
                </div>
            </div>
            <div class="role-actions card-item-footer">
                <a href="dental_labs.php?tab=requests&action=view_request&id=<?php echo $req['id']; ?>" class="action-btn card-action info view-btn"><i class="fas fa-eye"></i><span>عرض</span></a>
                <?php if (hasPermission('dental_labs', 'allow_edit') && $req['status'] != 'APPROVED' && $req['status'] != 'CANCELLED'): ?>
                <a href="dental_labs.php?tab=requests&action=edit_request&id=<?php echo $req['id']; ?>" class="action-btn card-action warning edit-btn"><i class="fas fa-pencil"></i><span>تعديل</span></a>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <?php
}


function showDentalLaboratoriesList($pdo) {
    $search = $_GET['search'] ?? '';
    $approved = $_GET['approved'] ?? '';
    
    $sql = "SELECT * FROM laboratories WHERE lab_type IN ('DENTAL', 'PROSTHETIC')";
    $params = [];
    
    if (!empty($search)) {
        $sql .= " AND (lab_name LIKE :search OR lab_name_ar LIKE :search OR contact_person LIKE :search)";
        $params[':search'] = "%$search%";
    }
    
    if ($approved !== '') {
        $sql .= " AND is_approved = :approved";
        $params[':approved'] = $approved;
    }
    
    $sql .= " ORDER BY is_approved DESC, quality_rating DESC, lab_name_ar";
    
    $stmt = $pdo->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->execute();
    $laboratories = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    $stats = getDentalLabStats($pdo);
    ?>
    
    <!-- إحصائيات المختبرات -->
    <div class="row mb-4">
        <div class="col-6 col-md-3 mb-3">
            <div class="card bg-light">
                <div class="card-body text-center">
                    <h3 class="mb-0"><?php echo (int)($stats['labs']['total_labs'] ?? 0); ?></h3>
                    <small class="text-muted">إجمالي المختبرات</small>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3 mb-3">
            <div class="card bg-light">
                <div class="card-body text-center">
                    <h3 class="mb-0"><?php echo (int)($stats['labs']['approved_labs'] ?? 0); ?></h3>
                    <small class="text-muted">مختبرات معتمدة</small>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3 mb-3">
            <div class="card bg-light">
                <div class="card-body text-center">
                    <h3 class="mb-0"><?php echo number_format((float)($stats['labs']['avg_quality_rating'] ?? 0), 1); ?></h3>
                    <small class="text-muted">متوسط تقييم الجودة</small>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3 mb-3">
            <div class="card bg-light">
                <div class="card-body text-center">
                    <h3 class="mb-0"><?php echo number_format((float)($stats['labs']['avg_delivery_rating'] ?? 0), 1); ?></h3>
                    <small class="text-muted">متوسط سرعة التسليم</small>
                </div>
            </div>
        </div>
    </div>
    
    <div class="role-grid">
        <?php if (empty($laboratories)): ?>
        <div class="empty-state fade-in-up">
            <i class="fas fa-industry"></i>
            <h4>لا توجد مختبرات</h4>
            <p class="text-muted small">لا توجد مختبرات أسنان في هذا القسم</p>
        </div>
        <?php else: ?>
        <?php foreach ($laboratories as $lab): ?>
        <div class="role-card card-item fade-in-up">
            <div class="role-card-header card-item-header">
                <div class="d-flex align-items-center gap-3">
                    <div class="role-icon-box card-icon-box"><i class="fas fa-industry"></i></div>
                    <div>
                        <div class="role-name-text card-title"><?php echo htmlspecialchars($lab['lab_name_ar']); ?></div>
                        <div class="role-key-text card-subtitle"><?php echo htmlspecialchars($lab['lab_code']); ?></div>
                    </div>
                </div>
                <div class="d-flex gap-1 flex-wrap">
                    <?php if($lab['is_approved']): ?>
                    <span class="status-badge-active"><i class="fas fa-check-circle"></i> معتمد</span>
                    <?php else: ?>
                    <span class="status-badge-inactive"><i class="fas fa-clock"></i> قيد المراجعة</span>
                    <?php endif; ?>
                    <?php echo $lab['is_active'] ? '<span class="status-badge-active">نشط</span>' : '<span class="status-badge-inactive">غير نشط</span>'; ?>
                </div>
            </div>
            <div class="role-card-body card-item-body">
                <div class="role-desc card-desc"><?php echo htmlspecialchars($lab['lab_name']); ?></div>
                <div class="role-stats card-stats">
                    <span class="role-stat-item card-stat"><i class="fas fa-user"></i> <?php echo htmlspecialchars($lab['contact_person'] ?? '---'); ?></span>
                    <span class="role-stat-item card-stat"><i class="fas fa-phone"></i> <?php echo htmlspecialchars($lab['phone'] ?? '---'); ?></span>
                    <span class="role-stat-item card-stat"><i class="fas fa-star"></i> <?php echo number_format((float)($lab['quality_rating'] ?? 0), 1); ?></span>
                    <span class="role-stat-item card-stat"><i class="fas fa-truck"></i> <?php echo number_format((float)($lab['delivery_speed_rating'] ?? 0), 1); ?>/5</span>
                </div>
            </div>
            <div class="role-actions card-item-footer">
                <a href="dental_labs.php?tab=labs&action=view_lab&lab_id=<?php echo $lab['id']; ?>" class="action-btn card-action info view-btn"><i class="fas fa-eye"></i><span>عرض</span></a>
                <?php if (hasPermission('dental_labs', 'allow_edit')): ?>
                <a href="dental_labs.php?tab=labs&action=edit_lab&lab_id=<?php echo $lab['id']; ?>" class="action-btn card-action warning edit-btn"><i class="fas fa-pencil"></i><span>تعديل</span></a>
                <a href="dental_labs.php?tab=labs&action=approve_lab&id=<?php echo $lab['id']; ?>" class="action-btn card-action <?php echo $lab['is_approved'] ? 'delete-btn' : 'view-btn'; ?>" onclick="return confirm('<?php echo $lab['is_approved'] ? 'إلغاء' : 'منح'; ?> الاعتماد لهذا المختبر؟')"><i class="fas fa-<?php echo $lab['is_approved'] ? 'times' : 'check'; ?>"></i><span><?php echo $lab['is_approved'] ? 'إلغاء اعتماد' : 'اعتماد'; ?></span></a>
                <button class="action-btn card-action danger delete-btn" onclick="if(confirmDelete('<?php echo addslashes($lab['lab_name_ar']); ?>')){window.location.href='dental_labs.php?tab=labs&action=delete_lab&lab_id=<?php echo $lab['id']; ?>';}"><i class="fas fa-trash"></i><span>حذف</span></button>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>
    
    <?php
}

function showDentalWorkTypesList($pdo) {
    $workTypes = getDentalWorkTypes($pdo);
    $stats = getDentalLabStats($pdo);
    ?>
    
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4 gap-2">
        <div>
            <h4 class="mb-1"><i class="fas fa-cogs text-primary ms-2"></i>أنواع العمل في مختبرات الأسنان</h4>
            <p class="text-muted mb-0">إدارة أنواع التركيبات والعمل المطلوبة من المختبرات</p>
        </div>
        <div>
            <?php if (hasPermission('dental_labs', 'allow_add')): ?>
            <a href="dental_labs.php?tab=work_types&action=add_work_type" class="btn btn-primary w-100 w-md-auto"><i class="fas fa-plus ms-2"></i>نوع عمل جديد</a>
            <?php endif; ?>
        </div>
    </div>
    
    <div class="role-grid">
        <?php if (empty($workTypes)): ?>
        <div class="empty-state fade-in-up">
            <i class="fas fa-cogs"></i>
            <h4>لا توجد أنواع عمل</h4>
            <p class="text-muted small">لا توجد أنواع عمل في هذا القسم</p>
        </div>
        <?php else: ?>
        <?php foreach ($workTypes as $work): ?>
        <?php
        $workTypeLabels = [
            'CROWN' => 'تاج',
            'BRIDGE' => 'جسر',
            'DENTURE' => 'طقم أسنان',
            'IMPLANT' => 'زراعة',
            'ORTHODONTIC' => 'تقويم',
            'OTHER' => 'أخرى'
        ];
        ?>
        <div class="role-card card-item fade-in-up">
            <div class="role-card-header card-item-header">
                <div class="d-flex align-items-center gap-3">
                    <div class="role-icon-box card-icon-box"><i class="fas fa-cogs"></i></div>
                    <div>
                        <div class="role-name-text card-title"><?php echo htmlspecialchars($work['type_name_ar']); ?></div>
                        <div class="role-key-text card-subtitle"><?php echo htmlspecialchars($work['type_code']); ?></div>
                    </div>
                </div>
                <?php echo $work['is_active'] ? '<span class="status-badge-active">نشط</span>' : '<span class="status-badge-inactive">غير نشط</span>'; ?>
            </div>
            <div class="role-card-body card-item-body">
                <div class="role-desc card-desc"><?php echo htmlspecialchars($work['type_name']); ?></div>
                <div class="role-stats card-stats">
                    <span class="role-stat-item card-stat"><i class="fas fa-tag"></i> <span class="work-type-badge"><?php echo $workTypeLabels[$work['work_type']] ?? $work['work_type']; ?></span></span>
                    <span class="role-stat-item card-stat"><i class="fas fa-clock"></i> <?php echo $work['estimated_duration']; ?> يوم</span>
                    <span class="role-stat-item card-stat"><i class="fas fa-dollar-sign"></i> <?php echo formatCurrency2($work['standard_cost']); ?> <?php echo $work['currency'] ?? 'USD'; ?></span>
                    <span class="role-stat-item card-stat"><i class="fas fa-tag"></i> <?php echo formatCurrency2($work['standard_price']); ?> <?php echo $work['currency'] ?? 'USD'; ?></span>
                </div>
            </div>
            <div class="role-actions card-item-footer">
                <a href="dental_labs.php?tab=work_types&action=edit_work_type&work_id=<?php echo $work['id']; ?>" class="action-btn card-action warning edit-btn"><i class="fas fa-pencil"></i><span>تعديل</span></a>
                <a href="dental_labs.php?tab=work_types&action=delete_work_type&work_id=<?php echo $work['id']; ?>" class="action-btn card-action danger delete-btn" onclick="return confirmDelete('<?php echo addslashes($work['type_name_ar']); ?>')"><i class="fas fa-trash"></i><span>حذف</span></a>
            </div>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>
    
    <?php
}

function showAddDentalLabRequestForm($pdo) {
    $patients = getPatientsList($pdo);
    $doctors = getDoctorsList($pdo);
    $laboratories = getDentalLaboratoriesList($pdo);
    $workTypes = getDentalWorkTypes($pdo);
    ?>
    
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="mb-1"><i class="fas fa-plus-circle text-success ms-2"></i>طلب تركيبات سنية جديد</h4>
            <p class="text-muted mb-0">إضافة طلب جديد لمختبر الأسنان</p>
        </div>
        <div>
            <a href="dental_labs.php?tab=requests" class="btn btn-outline-secondary"><i class="fas fa-arrow-right ms-2"></i>رجوع للقائمة</a>
        </div>
    </div>

    <div class="form-card role-card card-item">
        <div class="card-item-body">
            <form method="POST">
                <input type="hidden" name="action" value="add_request">
                
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">المريض <span class="text-danger">*</span></label>
                        <select class="form-select" name="patient_id" required>
                            <option value="">اختر المريض</option>
                            <?php foreach ($patients as $pat): ?>
                            <option value="<?php echo $pat['id']; ?>"><?php echo htmlspecialchars($pat['first_name'] . ' ' . $pat['last_name'] . ' - ' . $pat['patient_number']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الطبيب <span class="text-danger">*</span></label>
                        <select class="form-select" name="doctor_id" required>
                            <option value="">اختر الطبيب</option>
                            <?php foreach ($doctors as $doc): ?>
                            <option value="<?php echo $doc['id']; ?>"><?php echo htmlspecialchars($doc['first_name'] . ' ' . $doc['last_name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">المختبر <span class="text-danger">*</span></label>
                        <select class="form-select" name="lab_id" required>
                            <option value="">اختر المختبر</option>
                            <?php foreach ($laboratories as $lab): ?>
                            <option value="<?php echo $lab['id']; ?>"><?php echo htmlspecialchars($lab['lab_name_ar']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">نوع العمل</label>
                        <select class="form-select" name="service_type_id">
                            <option value="">اختر نوع العمل</option>
                            <?php foreach ($workTypes as $work): ?>
                            <option value="<?php echo $work['id']; ?>"><?php echo htmlspecialchars($work['type_name_ar']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">الأولوية</label>
                        <select class="form-select" name="priority">
                            <option value="LOW">منخفضة</option>
                            <option value="NORMAL" selected>عادية</option>
                            <option value="HIGH">عالية</option>
                            <option value="URGENT">عاجلة</option>
                        </select>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">اللون (Shade)</label>
                        <input type="text" class="form-control" name="shade" placeholder="مثال: A1, A2, B1, C2">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">المادة</label>
                        <input type="text" class="form-control" name="material" placeholder="مثال: زيركون, بورسلين, أكريلك">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">أرقام الأسنان</label>
                        <input type="text" class="form-control" name="tooth_numbers" id="tooth_numbers" placeholder="مثال: 11, 12, 13 أو 1-8">
                        <small class="text-muted">يمكنك إدخال أرقام الأسنان مفصولة بفواصل أو نطاق</small>
                    </div>
                    <div class="col-md-6 mb-3">
                        <div class="form-check mt-4">
                            <button type="button" class="btn btn-sm btn-outline-primary" onclick="showToothSelector()">
                                <i class="fas fa-tooth"></i> اختيار من مخطط الأسنان
                            </button>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">التكلفة التقديرية</label>
                        <input type="number" step="0.01" class="form-control" name="cost_estimate" placeholder="0.00">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">تاريخ التسليم المتوقع</label>
                        <input type="date" class="form-control" name="required_date">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">وصف العمل (عربي)</label>
                        <textarea class="form-control" name="work_description_ar" rows="4" placeholder="وصف تفصيلي للتركيبة المطلوبة بالعربية..."></textarea>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">وصف العمل (English)</label>
                        <textarea class="form-control" name="work_description" rows="4" placeholder="Work description in English..."></textarea>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label">مواصفات إضافية</label>
                    <textarea class="form-control" name="specifications" rows="3" placeholder="مواصفات تقنية إضافية (مثل: نوع الإطباق، ارتفاع التاج، إلخ)..."></textarea>
                </div>

                <div class="mb-3">
                    <label class="form-label">تعليمات خاصة</label>
                    <textarea class="form-control" name="instructions" rows="2" placeholder="تعليمات خاصة للمختبر..."></textarea>
                </div>

                <hr class="my-4">

                <div class="d-flex justify-content-end gap-2">
                    <a href="dental_labs.php?tab=requests" class="btn btn-secondary">إلغاء</a>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save ms-2"></i>حفظ الطلب</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- مخطط أسنان منبثق -->
    <div class="modal fade" id="toothSelectorModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="fas fa-tooth text-primary"></i> مخطط الأسنان</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body text-center">
                    <div class="tooth-chart">
                        <h6>الأسنان العلوية</h6>
                        <div class="d-flex justify-content-center flex-wrap">
                            <?php for($i = 18; $i >= 11; $i--): ?>
                            <button type="button" class="btn btn-outline-primary m-1 tooth-btn" onclick="selectTooth(<?php echo $i; ?>)"><?php echo $i; ?></button>
                            <?php endfor; ?>
                        </div>
                        <div class="d-flex justify-content-center flex-wrap mt-2">
                            <?php for($i = 21; $i <= 28; $i++): ?>
                            <button type="button" class="btn btn-outline-primary m-1 tooth-btn" onclick="selectTooth(<?php echo $i; ?>)"><?php echo $i; ?></button>
                            <?php endfor; ?>
                        </div>
                        <h6 class="mt-4">الأسنان السفلية</h6>
                        <div class="d-flex justify-content-center flex-wrap">
                            <?php for($i = 48; $i >= 41; $i--): ?>
                            <button type="button" class="btn btn-outline-primary m-1 tooth-btn" onclick="selectTooth(<?php echo $i; ?>)"><?php echo $i; ?></button>
                            <?php endfor; ?>
                        </div>
                        <div class="d-flex justify-content-center flex-wrap mt-2">
                            <?php for($i = 31; $i <= 38; $i++): ?>
                            <button type="button" class="btn btn-outline-primary m-1 tooth-btn" onclick="selectTooth(<?php echo $i; ?>)"><?php echo $i; ?></button>
                            <?php endfor; ?>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إغلاق</button>
                </div>
            </div>
        </div>
    </div>
<?php // require_once '../../includes/footer.php'; ?>
    <?php
}

function showEditDentalLabRequestForm($pdo, $id) {
    if (!$id) {
        showMessage('error', 'معرف الطلب غير صالح');
        header('Location: dental_labs.php?tab=requests');
        exit;
    }
    
    $stmt = $pdo->prepare("
        SELECT lr.*, p.first_name, p.last_name, p.patient_number,
               CONCAT(d.first_name, ' ', d.last_name) as doctor_name,
               lab.lab_name_ar
        FROM lab_requests lr
        LEFT JOIN patients p ON lr.patient_id = p.id
        LEFT JOIN employees d ON lr.doctor_id = d.id
        LEFT JOIN laboratories lab ON lr.lab_id = lab.id
        WHERE lr.id = ? AND lr.request_type = 'PROSTHETIC'
    ");
    $stmt->execute([$id]);
    $request = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$request) {
        showMessage('error', 'طلب التركيبات غير موجود');
        header('Location: dental_labs.php?tab=requests');
        exit;
    }
    
    $laboratories = getDentalLaboratoriesList($pdo);
    $workTypes = getDentalWorkTypes($pdo);
    ?>
    
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="mb-1"><i class="fas fa-edit text-warning ms-2"></i>تعديل طلب تركيبات سنية</h4>
            <p class="text-muted mb-0">رقم الطلب: <?php echo htmlspecialchars($request['request_number']); ?></p>
        </div>
        <div>
            <a href="dental_labs.php?tab=requests" class="btn btn-outline-secondary me-2"><i class="fas fa-arrow-right ms-2"></i>رجوع للقائمة</a>
            <a href="dental_labs.php?tab=requests&action=view_request&id=<?php echo $request['id']; ?>" class="btn btn-info"><i class="fas fa-eye ms-2"></i>عرض</a>
        </div>
    </div>

    <div class="form-card role-card card-item">
        <div class="card-item-body">
            <div class="alert alert-info mb-4">
                <div class="row">
                    <div class="col-md-4"><strong>المريض:</strong> <?php echo htmlspecialchars($request['first_name'] . ' ' . $request['last_name']); ?></div>
                    <div class="col-md-4"><strong>رقم المريض:</strong> <?php echo htmlspecialchars($request['patient_number']); ?></div>
                    <div class="col-md-4"><strong>الطبيب:</strong> <?php echo htmlspecialchars($request['doctor_name']); ?></div>
                </div>
            </div>
            
            <form method="POST">
                <input type="hidden" name="action" value="edit_request">
                
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">المختبر <span class="text-danger">*</span></label>
                        <select class="form-select" name="lab_id" required>
                            <option value="">اختر المختبر</option>
                            <?php foreach ($laboratories as $lab): ?>
                            <option value="<?php echo $lab['id']; ?>" <?php echo $request['lab_id'] == $lab['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($lab['lab_name_ar']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">نوع العمل</label>
                        <select class="form-select" name="service_type_id">
                            <option value="">اختر نوع العمل</option>
                            <?php foreach ($workTypes as $work): ?>
                            <option value="<?php echo $work['id']; ?>" <?php echo $request['service_type_id'] == $work['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($work['type_name_ar']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">الأولوية</label>
                        <select class="form-select" name="priority">
                            <option value="LOW" <?php echo $request['priority'] == 'LOW' ? 'selected' : ''; ?>>منخفضة</option>
                            <option value="NORMAL" <?php echo $request['priority'] == 'NORMAL' ? 'selected' : ''; ?>>عادية</option>
                            <option value="HIGH" <?php echo $request['priority'] == 'HIGH' ? 'selected' : ''; ?>>عالية</option>
                            <option value="URGENT" <?php echo $request['priority'] == 'URGENT' ? 'selected' : ''; ?>>عاجلة</option>
                        </select>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">اللون (Shade)</label>
                        <input type="text" class="form-control" name="shade" value="<?php echo htmlspecialchars($request['shade'] ?? ''); ?>" placeholder="مثال: A1, A2, B1">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">المادة</label>
                        <input type="text" class="form-control" name="material" value="<?php echo htmlspecialchars($request['material'] ?? ''); ?>" placeholder="مثال: زيركون, بورسلين">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">أرقام الأسنان</label>
                        <input type="text" class="form-control" name="tooth_numbers" id="tooth_numbers" value="<?php echo htmlspecialchars($request['tooth_numbers'] ?? ''); ?>" placeholder="مثال: 11, 12, 13">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">التكلفة التقديرية</label>
                        <input type="number" step="0.01" class="form-control" name="cost_estimate" value="<?php echo $request['cost_estimate']; ?>">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">تاريخ التسليم المتوقع</label>
                        <input type="date" class="form-control" name="required_date" value="<?php echo $request['required_date']; ?>">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">السعر النهائي</label>
                        <input type="number" step="0.01" class="form-control" name="final_cost" value="<?php echo $request['final_cost']; ?>">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">وصف العمل (عربي)</label>
                        <textarea class="form-control" name="work_description_ar" rows="4"><?php echo htmlspecialchars($request['work_description_ar'] ?? ''); ?></textarea>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">وصف العمل (English)</label>
                        <textarea class="form-control" name="work_description" rows="4"><?php echo htmlspecialchars($request['work_description'] ?? ''); ?></textarea>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label">مواصفات إضافية</label>
                    <textarea class="form-control" name="specifications" rows="3"><?php echo htmlspecialchars($request['specifications'] ?? ''); ?></textarea>
                </div>

                <div class="mb-3">
                    <label class="form-label">تعليمات خاصة</label>
                    <textarea class="form-control" name="instructions" rows="2"><?php echo htmlspecialchars($request['instructions'] ?? ''); ?></textarea>
                </div>

                <hr class="my-4">

                <div class="d-flex justify-content-end gap-2">
                    <a href="dental_labs.php?tab=requests" class="btn btn-secondary">إلغاء</a>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save ms-2"></i>حفظ التعديلات</button>
                </div>
            </form>
        </div>
    </div>
<?php // require_once '../../includes/footer.php'; ?>
    <?php
}

function showDentalLabRequestDetails($pdo, $id) {
    if (!$id) {
        showMessage('error', 'معرف الطلب غير صالح');
        header('Location: dental_labs.php?tab=requests');
        exit;
    }
    
    $stmt = $pdo->prepare("
        SELECT lr.*, 
               p.first_name, p.last_name, p.patient_number, p.phone,
               CONCAT(d.first_name, ' ', d.last_name) as doctor_name,
               lab.lab_name_ar, lab.lab_name, lab.phone as lab_phone, lab.email as lab_email,
               st.type_name_ar, st.type_name
        FROM lab_requests lr
        LEFT JOIN patients p ON lr.patient_id = p.id
        LEFT JOIN employees d ON lr.doctor_id = d.id
        LEFT JOIN laboratories lab ON lr.lab_id = lab.id
        LEFT JOIN lab_service_types st ON lr.service_type_id = st.id
        WHERE lr.id = ? AND lr.request_type = 'PROSTHETIC'
    ");
    $stmt->execute([$id]);
    $request = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$request) {
        showMessage('error', 'طلب التركيبات غير موجود');
        header('Location: dental_labs.php?tab=requests');
        exit;
    }
    
    $historyStmt = $pdo->prepare("
        SELECT h.*, u.username as changed_by_name
        FROM lab_request_status_history h
        LEFT JOIN users u ON h.changed_by = u.id
        WHERE h.lab_request_id = ?
        ORDER BY h.changed_at DESC
    ");
    $historyStmt->execute([$id]);
    $history = $historyStmt->fetchAll(PDO::FETCH_ASSOC);
    ?>
    
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="mb-1"><i class="fas fa-tooth text-primary ms-2"></i>تفاصيل طلب التركيبات السنية</h4>
            <p class="text-muted mb-0">رقم الطلب: <?php echo htmlspecialchars($request['request_number']); ?></p>
        </div>
        <div>
            <a href="dental_labs.php?tab=requests" class="btn btn-outline-secondary me-2"><i class="fas fa-arrow-right ms-2"></i>رجوع للقائمة</a>
            <?php if (hasPermission('dental_labs', 'allow_edit') && $request['status'] != 'APPROVED' && $request['status'] != 'CANCELLED'): ?>
            <a href="dental_labs.php?tab=requests&action=edit_request&id=<?php echo $request['id']; ?>" class="btn btn-warning"><i class="fas fa-edit ms-2"></i>تعديل</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="row">
        <div class="col-md-8">
            <div class="dental-card mb-4">
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6">
                            <div class="section-title"><i class="fas fa-user ms-2"></i>معلومات المريض</div>
                            <p><strong>الاسم:</strong> <?php echo htmlspecialchars($request['first_name'] . ' ' . $request['last_name']); ?></p>
                            <p><strong>رقم المريض:</strong> <?php echo htmlspecialchars($request['patient_number']); ?></p>
                            <p><strong>الهاتف:</strong> <?php echo htmlspecialchars($request['phone'] ?? '---'); ?></p>
                        </div>
                        <div class="col-md-6">
                            <div class="section-title"><i class="fas fa-user-md ms-2"></i>معلومات الطبيب</div>
                            <p><strong>الطبيب:</strong> <?php echo htmlspecialchars($request['doctor_name']); ?></p>
                            <p><strong>تاريخ الطلب:</strong> <?php echo formatDate($request['request_date']); ?></p>
                            <p><strong>تاريخ التسليم المتوقع:</strong> <?php echo $request['required_date'] ? formatDate($request['required_date']) : '---'; ?></p>
                        </div>
                    </div>
                    
                    <div class="row mt-3">
                        <div class="col-md-6">
                            <div class="section-title"><i class="fas fa-industry ms-2"></i>معلومات المختبر</div>
                            <p><strong>المختبر:</strong> <?php echo htmlspecialchars($request['lab_name_ar']); ?></p>
                            <p><strong>الهاتف:</strong> <?php echo htmlspecialchars($request['lab_phone'] ?? '---'); ?></p>
                            <p><strong>البريد:</strong> <?php echo htmlspecialchars($request['lab_email'] ?? '---'); ?></p>
                        </div>
                        <div class="col-md-6">
                            <div class="section-title"><i class="fas fa-dental ms-2"></i>معلومات التركيبة</div>
                            <p><strong>نوع العمل:</strong> <?php echo htmlspecialchars($request['type_name_ar'] ?? '---'); ?></p>
                            <p><strong>أرقام الأسنان:</strong> <?php echo htmlspecialchars($request['tooth_numbers'] ?? '---'); ?></p>
                            <p><strong>اللون (Shade):</strong> <?php echo htmlspecialchars($request['shade'] ?? '---'); ?></p>
                            <p><strong>المادة:</strong> <?php echo htmlspecialchars($request['material'] ?? '---'); ?></p>
                        </div>
                    </div>
                    
                    <div class="row mt-3">
                        <div class="col-md-6">
                            <div class="section-title"><i class="fas fa-chart-line ms-2"></i>معلومات مالية</div>
                            <p><strong>التكلفة التقديرية:</strong> <?php echo formatCurrency2($request['cost_estimate']); ?> <?php echo $request['currency']; ?></p>
                            <p><strong>التكلفة النهائية:</strong> <?php echo formatCurrency2($request['final_cost']); ?> <?php echo $request['currency']; ?></p>
                            <p><strong>سعر البيع:</strong> <?php echo formatCurrency2($request['selling_price']); ?> <?php echo $request['currency']; ?></p>
                        </div>
                        <div class="col-md-6">
                            <div class="section-title"><i class="fas fa-tasks ms-2"></i>معلومات الطلب</div>
                            <p><strong>الأولوية:</strong> 
                                <?php
                                $priorityLabels = ['LOW' => 'منخفضة', 'NORMAL' => 'عادية', 'HIGH' => 'عالية', 'URGENT' => 'عاجلة'];
                                echo $priorityLabels[$request['priority']] ?? $request['priority'];
                                ?>
                            </p>
                            <p><strong>الحالة:</strong> 
                                <?php
                                $statusLabels = [
                                    'REQUESTED' => 'قيد الطلب',
                                    'SENT_TO_LAB' => 'مرسل للمختبر',
                                    'IN_PROGRESS' => 'قيد التنفيذ',
                                    'READY' => 'جاهز للتسليم',
                                    'DELIVERED' => 'تم التسليم',
                                    'APPROVED' => 'معتمد',
                                    'RETURNED' => 'مُعاد للمختبر',
                                    'REJECTED' => 'مرفوض',
                                    'CANCELLED' => 'ملغي'
                                ];
                                $statusClass = 'status-' . strtolower(str_replace('_', '-', $request['status']));
                                ?>
                                <span class="status-badge <?php echo $statusClass; ?>"><?php echo $statusLabels[$request['status']] ?? $request['status']; ?></span>
                            </p>
                        </div>
                    </div>
                    
                    <div class="row mt-3">
                        <div class="col-12">
                            <div class="section-title"><i class="fas fa-align-left ms-2"></i>وصف العمل</div>
                            <div class="bg-light p-3 rounded mb-3">
                                <strong>عربي:</strong><br>
                                <?php echo nl2br(htmlspecialchars($request['work_description_ar'] ?? 'لا يوجد')); ?>
                            </div>
                            <div class="bg-light p-3 rounded">
                                <strong>English:</strong><br>
                                <?php echo nl2br(htmlspecialchars($request['work_description'] ?? 'No description')); ?>
                            </div>
                        </div>
                    </div>
                    
                    <?php if (!empty($request['specifications'])): ?>
                    <div class="row mt-3">
                        <div class="col-12">
                            <div class="section-title"><i class="fas fa-microchip ms-2"></i>مواصفات إضافية</div>
                            <div class="bg-light p-3 rounded"><?php echo nl2br(htmlspecialchars($request['specifications'])); ?></div>
                        </div>
                    </div>
                    <?php endif; ?>
                    
                    <?php if (!empty($request['instructions'])): ?>
                    <div class="row mt-3">
                        <div class="col-12">
                            <div class="section-title"><i class="fas fa-info-circle ms-2"></i>تعليمات خاصة</div>
                            <div class="bg-light p-3 rounded"><?php echo nl2br(htmlspecialchars($request['instructions'])); ?></div>
                        </div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            
            <?php if (!empty($history)): ?>
            <div class="dental-card mb-4">
                <div class="card-body">
                    <div class="section-title"><i class="fas fa-history ms-2"></i>سجل التغييرات</div>
                    <div class="table-responsive">
                        <table class="table table-sm">
                            <thead>
                                <tr><th>التاريخ</th><th>الحالة</th><th>ملاحظات</th><th>بواسطة</th> </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($history as $h): ?>
                                <tr>
                                    <td><?php echo formatDateTime($h['changed_at']); ?></td>
                                    <td><?php echo $statusLabels[$h['status']] ?? $h['status']; ?></td>
                                    <td><?php echo htmlspecialchars($h['notes'] ?? '---'); ?></td>
                                    <td><?php echo htmlspecialchars($h['changed_by_name'] ?? '---'); ?></td>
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
            <div class="dental-card mb-4">
                <div class="card-body">
                    <div class="section-title"><i class="fas fa-chart-line ms-2"></i>الحالة الحالية</div>
                    <div class="text-center mb-3">
                        <span class="status-badge <?php echo $statusClass; ?> fs-5 px-3 py-2">
                            <?php echo $statusLabels[$request['status']] ?? $request['status']; ?>
                        </span>
                    </div>
                    
                    <?php if (hasPermission('dental_labs', 'allow_edit') && $request['status'] != 'APPROVED' && $request['status'] != 'CANCELLED'): ?>
                    <div class="section-title mt-3"><i class="fas fa-exchange-alt ms-2"></i>تغيير الحالة</div>
                    <form method="POST">
                        <input type="hidden" name="action" value="update_status">
                        <input type="hidden" name="id" value="<?php echo $request['id']; ?>">
                        <select class="form-select mb-2" name="status">
                            <option value="REQUESTED" <?php echo $request['status'] == 'REQUESTED' ? 'selected' : ''; ?>>قيد الطلب</option>
                            <option value="SENT_TO_LAB" <?php echo $request['status'] == 'SENT_TO_LAB' ? 'selected' : ''; ?>>مرسل للمختبر</option>
                            <option value="IN_PROGRESS" <?php echo $request['status'] == 'IN_PROGRESS' ? 'selected' : ''; ?>>قيد التنفيذ</option>
                            <option value="READY" <?php echo $request['status'] == 'READY' ? 'selected' : ''; ?>>جاهز للتسليم</option>
                            <option value="DELIVERED" <?php echo $request['status'] == 'DELIVERED' ? 'selected' : ''; ?>>تم التسليم</option>
                            <option value="APPROVED" <?php echo $request['status'] == 'APPROVED' ? 'selected' : ''; ?>>معتمد</option>
                            <option value="RETURNED" <?php echo $request['status'] == 'RETURNED' ? 'selected' : ''; ?>>مُعاد للمختبر</option>
                            <option value="REJECTED" <?php echo $request['status'] == 'REJECTED' ? 'selected' : ''; ?>>مرفوض</option>
                            <option value="CANCELLED" <?php echo $request['status'] == 'CANCELLED' ? 'selected' : ''; ?>>ملغي</option>
                        </select>
                        <textarea class="form-control mb-2" name="notes" rows="2" placeholder="ملاحظات (اختياري)"></textarea>
                        <button type="submit" class="btn btn-primary w-100">تحديث الحالة</button>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
            
            <div class="dental-card">
                <div class="card-body">
                    <div class="section-title"><i class="fas fa-clock ms-2"></i>معلومات التسجيل</div>
                    <p><strong>تاريخ الإنشاء:</strong> <?php echo formatDateTime($request['created_at']); ?></p>
                    <p><strong>آخر تحديث:</strong> <?php echo formatDateTime($request['updated_at']); ?></p>
                    <?php if ($request['sent_date']): ?>
                    <p><strong>تاريخ الإرسال:</strong> <?php echo formatDateTime($request['sent_date']); ?></p>
                    <?php endif; ?>
                    <?php if ($request['lab_received_date']): ?>
                    <p><strong>تاريخ استلام المختبر:</strong> <?php echo formatDateTime($request['lab_received_date']); ?></p>
                    <?php endif; ?>
                    <?php if ($request['lab_completed_date']): ?>
                    <p><strong>تاريخ إنجاز المختبر:</strong> <?php echo formatDateTime($request['lab_completed_date']); ?></p>
                    <?php endif; ?>
                    <?php if ($request['actual_delivery_date']): ?>
                    <p><strong>تاريخ التسليم الفعلي:</strong> <?php echo formatDateTime($request['actual_delivery_date']); ?></p>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
<?php // require_once '../../includes/footer.php'; ?>
    <?php
}

function showAddDentalLaboratoryForm($pdo) {
    ?>
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="mb-1"><i class="fas fa-plus-circle text-success ms-2"></i>إضافة مختبر أسنان جديد</h4>
            <p class="text-muted mb-0">إضافة مختبر أسنان جديد للتعامل معه</p>
        </div>
        <div>
            <a href="dental_labs.php?tab=labs" class="btn btn-outline-secondary"><i class="fas fa-arrow-right ms-2"></i>رجوع للقائمة</a>
        </div>
    </div>

    <div class="form-card role-card card-item">
        <div class="card-item-body">
            <form method="POST">
                <input type="hidden" name="action" value="add_lab">
                
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الاسم بالعربية <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="lab_name_ar" required>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الاسم بالإنجليزية <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="lab_name" required>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">نوع المختبر</label>
                        <select class="form-select" name="lab_type">
                            <option value="DENTAL">طب أسنان</option>
                            <option value="PROSTHETIC">تركيبات سنية</option>
                        </select>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">شخص الاتصال</label>
                        <input type="text" class="form-control" name="contact_person">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">الهاتف</label>
                        <input type="text" class="form-control" name="phone">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">المحمول</label>
                        <input type="text" class="form-control" name="mobile">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">البريد الإلكتروني</label>
                        <input type="email" class="form-control" name="email">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-12 mb-3">
                        <label class="form-label">العنوان</label>
                        <textarea class="form-control" name="address" rows="2"></textarea>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">المدينة</label>
                        <input type="text" class="form-control" name="city">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">الدولة</label>
                        <input type="text" class="form-control" name="country" value="تركيا">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">التخصص</label>
                        <input type="text" class="form-control" name="specialization" value="طب الأسنان">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">مدة التنفيذ المتوقعة (أيام)</label>
                        <input type="number" class="form-control" name="turnaround_time" value="7">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">تقييم الجودة (1-5)</label>
                        <input type="number" step="0.1" class="form-control" name="quality_rating" min="0" max="5" value="0">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">تقييم سرعة التسليم (1-5)</label>
                        <input type="number" step="0.1" class="form-control" name="delivery_speed_rating" min="0" max="5" value="0">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">شروط الدفع</label>
                        <textarea class="form-control" name="payment_terms" rows="2"></textarea>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الرقم الضريبي</label>
                        <input type="text" class="form-control" name="tax_number">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">السجل التجاري</label>
                        <input type="text" class="form-control" name="commercial_register">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">رقم الحساب</label>
                        <input type="text" class="form-control" name="account_number">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الحد الائتماني</label>
                        <input type="number" step="0.01" class="form-control" name="credit_limit" value="0">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="is_approved" id="is_approved">
                            <label class="form-check-label" for="is_approved">معتمد</label>
                        </div>
                    </div>
                    <div class="col-md-6 mb-3">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="is_active" id="is_active" checked>
                            <label class="form-check-label" for="is_active">نشط</label>
                        </div>
                    </div>
                </div>

                <hr class="my-4">

                <div class="d-flex justify-content-end gap-2">
                    <a href="dental_labs.php?tab=labs" class="btn btn-secondary">إلغاء</a>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save ms-2"></i>حفظ المختبر</button>
                </div>
            </form>
        </div>
    </div>
<?php // require_once '../../includes/footer.php'; ?>
    <?php
}

function showEditDentalLaboratoryForm($pdo, $id) {
    if (!$id) {
        showMessage('error', 'معرف المختبر غير صالح');
        header('Location: dental_labs.php?tab=labs');
        exit;
    }
    
    $stmt = $pdo->prepare("SELECT * FROM laboratories WHERE id = ? AND lab_type IN ('DENTAL', 'PROSTHETIC')");
    $stmt->execute([$id]);
    $lab = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$lab) {
        showMessage('error', 'المختبر غير موجود');
        header('Location: dental_labs.php?tab=labs');
        exit;
    }
    ?>
    
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="mb-1"><i class="fas fa-edit text-warning ms-2"></i>تعديل مختبر الأسنان</h4>
            <p class="text-muted mb-0">رمز المختبر: <?php echo htmlspecialchars($lab['lab_code']); ?></p>
        </div>
        <div>
            <a href="dental_labs.php?tab=labs" class="btn btn-outline-secondary me-2"><i class="fas fa-arrow-right ms-2"></i>رجوع للقائمة</a>
            <a href="dental_labs.php?tab=labs&action=view_lab&lab_id=<?php echo $lab['id']; ?>" class="btn btn-info"><i class="fas fa-eye ms-2"></i>عرض</a>
        </div>
    </div>

    <div class="form-card role-card card-item">
        <div class="card-item-body">
            <form method="POST">
                <input type="hidden" name="action" value="edit_lab">
                
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الاسم بالعربية <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="lab_name_ar" value="<?php echo htmlspecialchars($lab['lab_name_ar']); ?>" required>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الاسم بالإنجليزية <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="lab_name" value="<?php echo htmlspecialchars($lab['lab_name']); ?>" required>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">نوع المختبر</label>
                        <select class="form-select" name="lab_type">
                            <option value="DENTAL" <?php echo $lab['lab_type'] == 'DENTAL' ? 'selected' : ''; ?>>طب أسنان</option>
                            <option value="PROSTHETIC" <?php echo $lab['lab_type'] == 'PROSTHETIC' ? 'selected' : ''; ?>>تركيبات سنية</option>
                        </select>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">شخص الاتصال</label>
                        <input type="text" class="form-control" name="contact_person" value="<?php echo htmlspecialchars($lab['contact_person'] ?? ''); ?>">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">الهاتف</label>
                        <input type="text" class="form-control" name="phone" value="<?php echo htmlspecialchars($lab['phone'] ?? ''); ?>">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">المحمول</label>
                        <input type="text" class="form-control" name="mobile" value="<?php echo htmlspecialchars($lab['mobile'] ?? ''); ?>">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">البريد الإلكتروني</label>
                        <input type="email" class="form-control" name="email" value="<?php echo htmlspecialchars($lab['email'] ?? ''); ?>">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-12 mb-3">
                        <label class="form-label">العنوان</label>
                        <textarea class="form-control" name="address" rows="2"><?php echo htmlspecialchars($lab['address'] ?? ''); ?></textarea>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">المدينة</label>
                        <input type="text" class="form-control" name="city" value="<?php echo htmlspecialchars($lab['city'] ?? ''); ?>">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">الدولة</label>
                        <input type="text" class="form-control" name="country" value="<?php echo htmlspecialchars($lab['country'] ?? 'تركيا'); ?>">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">التخصص</label>
                        <input type="text" class="form-control" name="specialization" value="<?php echo htmlspecialchars($lab['specialization'] ?? ''); ?>">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">مدة التنفيذ المتوقعة (أيام)</label>
                        <input type="number" class="form-control" name="turnaround_time" value="<?php echo $lab['turnaround_time']; ?>">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">تقييم الجودة (1-5)</label>
                        <input type="number" step="0.1" class="form-control" name="quality_rating" min="0" max="5" value="<?php echo $lab['quality_rating']; ?>">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">تقييم سرعة التسليم (1-5)</label>
                        <input type="number" step="0.1" class="form-control" name="delivery_speed_rating" min="0" max="5" value="<?php echo $lab['delivery_speed_rating']; ?>">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">شروط الدفع</label>
                        <textarea class="form-control" name="payment_terms" rows="2"><?php echo htmlspecialchars($lab['payment_terms'] ?? ''); ?></textarea>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الرقم الضريبي</label>
                        <input type="text" class="form-control" name="tax_number" value="<?php echo htmlspecialchars($lab['tax_number'] ?? ''); ?>">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">السجل التجاري</label>
                        <input type="text" class="form-control" name="commercial_register" value="<?php echo htmlspecialchars($lab['commercial_register'] ?? ''); ?>">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">رقم الحساب</label>
                        <input type="text" class="form-control" name="account_number" value="<?php echo htmlspecialchars($lab['account_number'] ?? ''); ?>">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الحد الائتماني</label>
                        <input type="number" step="0.01" class="form-control" name="credit_limit" value="<?php echo $lab['credit_limit']; ?>">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="is_approved" id="is_approved" <?php echo $lab['is_approved'] ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="is_approved">معتمد</label>
                        </div>
                    </div>
                    <div class="col-md-6 mb-3">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="is_active" id="is_active" <?php echo $lab['is_active'] ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="is_active">نشط</label>
                        </div>
                    </div>
                </div>

                <hr class="my-4">

                <div class="d-flex justify-content-end gap-2">
                    <a href="dental_labs.php?tab=labs" class="btn btn-secondary">إلغاء</a>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save ms-2"></i>حفظ التعديلات</button>
                </div>
            </form>
        </div>
    </div>
<?php // require_once '../../includes/footer.php'; ?>
    <?php
}

function showDentalLaboratoryDetails($pdo, $id) {
    if (!$id) {
        showMessage('error', 'معرف المختبر غير صالح');
        header('Location: dental_labs.php?tab=labs');
        exit;
    }
    
    $stmt = $pdo->prepare("
        SELECT l.*,
               (SELECT COUNT(*) FROM lab_requests WHERE lab_id = l.id AND request_type = 'PROSTHETIC') as requests_count,
               (SELECT SUM(cost_estimate) FROM lab_requests WHERE lab_id = l.id AND request_type = 'PROSTHETIC') as total_estimated,
               (SELECT SUM(final_cost) FROM lab_requests WHERE lab_id = l.id AND request_type = 'PROSTHETIC') as total_cost
        FROM laboratories l
        WHERE l.id = ? AND l.lab_type IN ('DENTAL', 'PROSTHETIC')
    ");
    $stmt->execute([$id]);
    $lab = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$lab) {
        showMessage('error', 'المختبر غير موجود');
        header('Location: dental_labs.php?tab=labs');
        exit;
    }
    ?>
    
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="mb-1"><i class="fas fa-tooth text-primary ms-2"></i>تفاصيل مختبر الأسنان</h4>
            <p class="text-muted mb-0">رمز المختبر: <?php echo htmlspecialchars($lab['lab_code']); ?></p>
        </div>
        <div>
            <a href="dental_labs.php?tab=labs" class="btn btn-outline-secondary me-2"><i class="fas fa-arrow-right ms-2"></i>رجوع للقائمة</a>
            <?php if (hasPermission('dental_labs', 'allow_edit')): ?>
            <a href="dental_labs.php?tab=labs&action=edit_lab&lab_id=<?php echo $lab['id']; ?>" class="btn btn-warning"><i class="fas fa-edit ms-2"></i>تعديل</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="row">
        <div class="col-md-8">
            <div class="dental-card mb-4">
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6">
                            <div class="section-title"><i class="fas fa-info-circle ms-2"></i>معلومات أساسية</div>
                            <p><strong>الاسم بالعربية:</strong> <?php echo htmlspecialchars($lab['lab_name_ar']); ?></p>
                            <p><strong>الاسم بالإنجليزية:</strong> <?php echo htmlspecialchars($lab['lab_name']); ?></p>
                            <p><strong>نوع المختبر:</strong> <?php echo $lab['lab_type'] == 'DENTAL' ? 'طب أسنان' : 'تركيبات سنية'; ?></p>
                            <p><strong>التخصص:</strong> <?php echo htmlspecialchars($lab['specialization'] ?? '---'); ?></p>
                        </div>
                        <div class="col-md-6">
                            <div class="section-title"><i class="fas fa-phone ms-2"></i>معلومات الاتصال</div>
                            <p><strong>شخص الاتصال:</strong> <?php echo htmlspecialchars($lab['contact_person'] ?? '---'); ?></p>
                            <p><strong>الهاتف:</strong> <?php echo htmlspecialchars($lab['phone'] ?? '---'); ?></p>
                            <p><strong>المحمول:</strong> <?php echo htmlspecialchars($lab['mobile'] ?? '---'); ?></p>
                            <p><strong>البريد الإلكتروني:</strong> <?php echo htmlspecialchars($lab['email'] ?? '---'); ?></p>
                        </div>
                    </div>
                    
                    <div class="row mt-3">
                        <div class="col-12">
                            <div class="section-title"><i class="fas fa-map-marker-alt ms-2"></i>العنوان</div>
                            <p><?php echo htmlspecialchars($lab['address'] ?? 'لا يوجد'); ?></p>
                            <p><strong>المدينة:</strong> <?php echo htmlspecialchars($lab['city'] ?? '---'); ?> | <strong>الدولة:</strong> <?php echo htmlspecialchars($lab['country'] ?? '---'); ?></p>
                        </div>
                    </div>
                    
                    <div class="row mt-3">
                        <div class="col-md-6">
                            <div class="section-title"><i class="fas fa-clock ms-2"></i>معلومات العمل</div>
                            <p><strong>مدة التنفيذ المتوقعة:</strong> <?php echo $lab['turnaround_time'] ? $lab['turnaround_time'] . ' يوم' : '---'; ?></p>
                            <p><strong>شروط الدفع:</strong> <?php echo nl2br(htmlspecialchars($lab['payment_terms'] ?? '---')); ?></p>
                        </div>
                        <div class="col-md-6">
                            <div class="section-title"><i class="fas fa-chart-line ms-2"></i>إحصائيات</div>
                            <p><strong>عدد الطلبات:</strong> <?php echo $lab['requests_count']; ?> طلب</p>
                            <p><strong>إجمالي التكلفة التقديرية:</strong> <?php echo formatCurrency2($lab['total_estimated']); ?> <?php echo $lab['currency']; ?></p>
                            <p><strong>إجمالي التكلفة الفعلية:</strong> <?php echo formatCurrency2($lab['total_cost']); ?> <?php echo $lab['currency']; ?></p>
                            <p><strong>الحد الائتماني:</strong> <?php echo formatCurrency2($lab['credit_limit']); ?> <?php echo $lab['currency']; ?></p>
                        </div>
                    </div>
                    
                    <div class="row mt-3">
                        <div class="col-12">
                            <div class="section-title"><i class="fas fa-file-invoice ms-2"></i>معلومات مالية</div>
                            <p><strong>الرقم الضريبي:</strong> <?php echo htmlspecialchars($lab['tax_number'] ?? '---'); ?></p>
                            <p><strong>السجل التجاري:</strong> <?php echo htmlspecialchars($lab['commercial_register'] ?? '---'); ?></p>
                            <p><strong>رقم الحساب:</strong> <?php echo htmlspecialchars($lab['account_number'] ?? '---'); ?></p>
                            <p><strong>اسم البنك:</strong> <?php echo htmlspecialchars($lab['bank_name'] ?? '---'); ?></p>
                            <p><strong>رقم الحساب البنكي:</strong> <?php echo htmlspecialchars($lab['bank_account_number'] ?? '---'); ?></p>
                            <p><strong>الآيبان:</strong> <?php echo htmlspecialchars($lab['iban'] ?? '---'); ?></p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="col-md-4">
            <div class="dental-card mb-4">
                <div class="card-body">
                    <div class="section-title"><i class="fas fa-chart-simple ms-2"></i>الحالة</div>
                    <div class="text-center mb-3">
                        <?php if ($lab['is_active']): ?>
                        <span class="status-badge-active fs-5 px-3 py-2">نشط</span>
                        <?php else: ?>
                        <span class="status-badge-inactive fs-5 px-3 py-2">غير نشط</span>
                        <?php endif; ?>
                        <br><br>
                        <?php if ($lab['is_approved']): ?>
                        <span class="status-badge-active">✓ معتمد</span>
                        <?php else: ?>
                        <span class="status-badge-inactive">⏳ قيد المراجعة</span>
                        <?php endif; ?>
                    </div>
                    
                    <div class="section-title mt-3"><i class="fas fa-star ms-2"></i>التقييم</div>
                    <div class="text-center">
                        <h5 class="mb-0"><?php echo $lab['quality_rating'] ? number_format($lab['quality_rating'], 1) : 'غير مقيم'; ?>/5</h5>
                        <p class="text-muted">تقييم الجودة</p>
                        <div class="rating-stars mb-2">
                            <?php for($i = 1; $i <= 5; $i++): ?>
                                <?php if($i <= round($lab['quality_rating'])): ?>
                                    <i class="fas fa-star text-warning"></i>
                                <?php else: ?>
                                    <i class="far fa-star text-warning"></i>
                                <?php endif; ?>
                            <?php endfor; ?>
                        </div>
                        <h5 class="mb-0 mt-3"><?php echo $lab['delivery_speed_rating'] ? number_format($lab['delivery_speed_rating'], 1) : 'غير مقيم'; ?>/5</h5>
                        <p class="text-muted">سرعة التسليم</p>
                        <div class="rating-stars">
                            <?php for($i = 1; $i <= 5; $i++): ?>
                                <?php if($i <= round($lab['delivery_speed_rating'])): ?>
                                    <i class="fas fa-star text-warning"></i>
                                <?php else: ?>
                                    <i class="far fa-star text-warning"></i>
                                <?php endif; ?>
                            <?php endfor; ?>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="dental-card">
                <div class="card-body">
                    <div class="section-title"><i class="fas fa-clock ms-2"></i>معلومات التسجيل</div>
                    <p><strong>تاريخ الإنشاء:</strong> <?php echo formatDateTime($lab['created_at']); ?></p>
                    <p><strong>آخر تحديث:</strong> <?php echo formatDateTime($lab['updated_at']); ?></p>
                </div>
            </div>
        </div>
    </div>
<?php // require_once '../../includes/footer.php'; ?>
    <?php
}

function showAddDentalWorkTypeForm($pdo) {
    ?>
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="mb-1"><i class="fas fa-plus-circle text-success ms-2"></i>إضافة نوع عمل جديد</h4>
            <p class="text-muted mb-0">إضافة نوع عمل جديد لمختبرات الأسنان</p>
        </div>
        <div>
            <a href="dental_labs.php?tab=work_types" class="btn btn-outline-secondary"><i class="fas fa-arrow-right ms-2"></i>رجوع للقائمة</a>
        </div>
    </div>

    <div class="dental-card">
        <div class="card-body">
            <form method="POST">
                <input type="hidden" name="action" value="add_work_type">
                
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الاسم بالعربية <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="type_name_ar" required>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الاسم بالإنجليزية <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="type_name" required>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">نوع العمل</label>
                        <select class="form-select" name="work_type">
                            <option value="CROWN">تاج (Crown)</option>
                            <option value="BRIDGE">جسر (Bridge)</option>
                            <option value="DENTURE">طقم أسنان (Denture)</option>
                            <option value="IMPLANT">زراعة (Implant)</option>
                            <option value="ORTHODONTIC">تقويم (Orthodontic)</option>
                            <option value="OTHER">أخرى (Other)</option>
                        </select>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">المدة المتوقعة (أيام)</label>
                        <input type="number" class="form-control" name="estimated_duration" value="7">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">التكلفة القياسية</label>
                        <input type="number" step="0.01" class="form-control" name="standard_cost" value="0">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">السعر القياسي</label>
                        <input type="number" step="0.01" class="form-control" name="standard_price" value="0">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">العملة</label>
                        <select class="form-select" name="currency">
                            <option value="USD">دولار أمريكي (USD)</option>
                            <option value="EUR">يورو (EUR)</option>
                            <option value="TRY">ليرة تركية (TRY)</option>
                            <option value="SYP">ليرة سورية (SYP)</option>
                        </select>
                    </div>
                    <div class="col-md-6 mb-3">
                        <div class="form-check mt-4">
                            <input class="form-check-input" type="checkbox" name="is_active" id="is_active" checked>
                            <label class="form-check-label" for="is_active">نشط</label>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الوصف (عربي)</label>
                        <textarea class="form-control" name="description_ar" rows="3"></textarea>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الوصف (English)</label>
                        <textarea class="form-control" name="description" rows="3"></textarea>
                    </div>
                </div>

                <hr class="my-4">

                <div class="d-flex justify-content-end gap-2">
                    <a href="dental_labs.php?tab=work_types" class="btn btn-secondary">إلغاء</a>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save ms-2"></i>حفظ النوع</button>
                </div>
            </form>
        </div>
    </div>
<?php // require_once '../../includes/footer.php'; ?>
    <?php
}

function showEditDentalWorkTypeForm($pdo, $id) {
    if (!$id) {
        showMessage('error', 'معرف نوع العمل غير صالح');
        header('Location: dental_labs.php?tab=work_types');
        exit;
    }
    
    $stmt = $pdo->prepare("SELECT * FROM lab_service_types WHERE id = ? AND lab_type IN ('DENTAL', 'PROSTHETIC')");
    $stmt->execute([$id]);
    $workType = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$workType) {
        showMessage('error', 'نوع العمل غير موجود');
        header('Location: dental_labs.php?tab=work_types');
        exit;
    }
    ?>
    
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="mb-1"><i class="fas fa-edit text-warning ms-2"></i>تعديل نوع العمل</h4>
            <p class="text-muted mb-0">رمز النوع: <?php echo htmlspecialchars($workType['type_code']); ?></p>
        </div>
        <div>
            <a href="dental_labs.php?tab=work_types" class="btn btn-outline-secondary"><i class="fas fa-arrow-right ms-2"></i>رجوع للقائمة</a>
        </div>
    </div>

    <div class="dental-card">
        <div class="card-body">
            <form method="POST">
                <input type="hidden" name="action" value="edit_work_type">
                
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الاسم بالعربية <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="type_name_ar" value="<?php echo htmlspecialchars($workType['type_name_ar']); ?>" required>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الاسم بالإنجليزية <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="type_name" value="<?php echo htmlspecialchars($workType['type_name']); ?>" required>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">نوع العمل</label>
                        <select class="form-select" name="work_type">
                            <option value="CROWN" <?php echo $workType['work_type'] == 'CROWN' ? 'selected' : ''; ?>>تاج (Crown)</option>
                            <option value="BRIDGE" <?php echo $workType['work_type'] == 'BRIDGE' ? 'selected' : ''; ?>>جسر (Bridge)</option>
                            <option value="DENTURE" <?php echo $workType['work_type'] == 'DENTURE' ? 'selected' : ''; ?>>طقم أسنان (Denture)</option>
                            <option value="IMPLANT" <?php echo $workType['work_type'] == 'IMPLANT' ? 'selected' : ''; ?>>زراعة (Implant)</option>
                            <option value="ORTHODONTIC" <?php echo $workType['work_type'] == 'ORTHODONTIC' ? 'selected' : ''; ?>>تقويم (Orthodontic)</option>
                            <option value="OTHER" <?php echo $workType['work_type'] == 'OTHER' ? 'selected' : ''; ?>>أخرى (Other)</option>
                        </select>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">المدة المتوقعة (أيام)</label>
                        <input type="number" class="form-control" name="estimated_duration" value="<?php echo $workType['estimated_duration']; ?>">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">التكلفة القياسية</label>
                        <input type="number" step="0.01" class="form-control" name="standard_cost" value="<?php echo $workType['standard_cost']; ?>">
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">السعر القياسي</label>
                        <input type="number" step="0.01" class="form-control" name="standard_price" value="<?php echo $workType['standard_price']; ?>">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">العملة</label>
                        <select class="form-select" name="currency">
                            <option value="USD" <?php echo $workType['currency'] == 'USD' ? 'selected' : ''; ?>>دولار أمريكي (USD)</option>
                            <option value="EUR" <?php echo $workType['currency'] == 'EUR' ? 'selected' : ''; ?>>يورو (EUR)</option>
                            <option value="TRY" <?php echo $workType['currency'] == 'TRY' ? 'selected' : ''; ?>>ليرة تركية (TRY)</option>
                            <option value="SYP" <?php echo $workType['currency'] == 'SYP' ? 'selected' : ''; ?>>ليرة سورية (SYP)</option>
                        </select>
                    </div>
                    <div class="col-md-6 mb-3">
                        <div class="form-check mt-4">
                            <input class="form-check-input" type="checkbox" name="is_active" id="is_active" <?php echo $workType['is_active'] ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="is_active">نشط</label>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الوصف (عربي)</label>
                        <textarea class="form-control" name="description_ar" rows="3"><?php echo htmlspecialchars($workType['description_ar'] ?? ''); ?></textarea>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">الوصف (English)</label>
                        <textarea class="form-control" name="description" rows="3"><?php echo htmlspecialchars($workType['description'] ?? ''); ?></textarea>
                    </div>
                </div>

                <hr class="my-4">

                <div class="d-flex justify-content-end gap-2">
                    <a href="dental_labs.php?tab=work_types" class="btn btn-secondary">إلغاء</a>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save ms-2"></i>حفظ التعديلات</button>
                </div>
            </form>
        </div>
    </div>
<?php 

}
include '../../includes/footer.php'; 
?>

