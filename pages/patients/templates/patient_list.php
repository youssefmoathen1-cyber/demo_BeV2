<?php
// pages/patients/templates/patient_list.php
// config.php and functions.php are loaded by the parent patients.php

$clinic_info = getClinicInfo($pdo);

// الحصول على معلمات البحث
$search = $_GET['search'] ?? '';
$status = $_GET['status'] ?? '';
$page = (int)($_GET['page'] ?? 1);
$limit = 20;
$offset = ($page - 1) * $limit;

// التحقق من وجود $pdo
if (!isset($pdo)) {
    die('خطأ: اتصال قاعدة البيانات غير متوفر');
}

// دالة للحصول على إحصائيات المريض
if (!function_exists('getPatientStats')) {
    function getPatientStats($pdo, $patient_id) {
        try {
            $stmt = $pdo->prepare("
                SELECT 
                    COUNT(*) as invoices_count,
                    COALESCE(SUM(remaining_amount), 0) as total_remaining
                FROM invoices 
                WHERE patient_id = ? AND status != 'CANCELLED'
            ");
            $stmt->execute([$patient_id]);
            $result = $stmt->fetch(PDO::FETCH_ASSOC);
            return $result ?: ['invoices_count' => 0, 'total_remaining' => 0];
        } catch (Exception $e) {
            error_log("Error getting patient stats: " . $e->getMessage());
            return ['invoices_count' => 0, 'total_remaining' => 0];
        }
    }
}

if (!function_exists('formatPatientWhatsAppPhone')) {
    function formatPatientWhatsAppPhone($patient) {
        $phone = $patient['mobile'] ?? $patient['phone'] ?? '';
        $formatted = preg_replace('/[^0-9]/', '', (string)$phone);

        if (strlen($formatted) == 10 && substr($formatted, 0, 1) == '0') {
            return '966' . substr($formatted, 1);
        }

        if (strlen($formatted) == 9) {
            return '966' . $formatted;
        }

        return $formatted;
    }
}

if (!function_exists('buildPatientWhatsAppMessage')) {
    function buildPatientWhatsAppMessage($clinic_info) {
        $clinicName = $clinic_info['center_name_ar'] ?? 'ClinicFlow';
        $hour = (int)date('H');

        if ($hour >= 5 && $hour < 12) {
            $greeting = 'Good morning';
        } elseif ($hour >= 12 && $hour < 21) {
            $greeting = 'Good evening';
        } else {
            $greeting = 'Hello';
        }

        return urlencode("*$clinicName*\n\n$greeting,\nWe wish you a happy day.");
    }
}

// تحديد صلاحية عرض كل المرضى - استعلام مباشر من DB
// فقط المحاسب، الاستقبال، الادمن (والمدير العام) يرون جميع المرضى.
// остальные المستخدمون يرون فقط المرضى المرتبطين بزياراتهم.
$canViewAllPatients = false;
$employeeId = null;
$roleKey = '';
try {
    $userStmt = $pdo->prepare("
        SELECT u.id, u.employee_id, u.role_id, r.role_key
        FROM users u
        LEFT JOIN roles r ON u.role_id = r.id
        WHERE u.id = ?
    ");
    $userStmt->execute([$_SESSION['user_id']]);
    $userData = $userStmt->fetch(PDO::FETCH_ASSOC);
    if ($userData) {
        $employeeId = $userData['employee_id'];
        $roleKey = strtolower($userData['role_key'] ?? '');
        $privilegedRoles = ['super_admin', 'admin', 'accountant', 'receptionist'];
        if (in_array($roleKey, $privilegedRoles, true) || (int)($_SESSION['user_id'] ?? 0) === 1) {
            $canViewAllPatients = true;
        }
    }
} catch (Exception $e) {
    error_log("Error checking user role for patient filter: " . $e->getMessage());
}

// الحصول على قائمة المرضى
function getPatientsLists($pdo, $search, $status, $limit, $offset, $canViewAll, $employeeId) {
    try {
        $whereConditions = [];
        $params = [];
        
        if (!empty($search)) {
            $nameSearch = buildWordSearchConditions($search, ['p.first_name', 'p.father_name', 'p.last_name'], 'pos');
            $whereConditions[] = "({$nameSearch['conditions']} OR p.patient_number LIKE ? OR p.phone LIKE ? OR p.national_id LIKE ?)";
            $searchTerm = "%$search%";
            $params = array_merge($params, $nameSearch['params'], [$searchTerm, $searchTerm, $searchTerm]);
        }
        
        if (!empty($status)) {
            $whereConditions[] = "p.status = ?";
            $params[] = $status;
        }
        
        // تقييد المرضى حسب المستخدم: يرى فقط المرضى المرتبطين بزياراته (doctor_id)
        if (!$canViewAll) {
            if ($employeeId) {
                $whereConditions[] = "p.id IN (SELECT DISTINCT v.patient_id FROM patient_visits v WHERE v.doctor_id = ? AND v.deleted_at IS NULL)";
                $params[] = $employeeId;
            } else {
                $whereConditions[] = "1=0";
            }
        }
        
        $whereClause = !empty($whereConditions) ? "WHERE " . implode(" AND ", $whereConditions) : "";
        
        $countStmt = $pdo->prepare("SELECT COUNT(*) as total FROM patients p $whereClause");
        $countStmt->execute($params);
        $totalCount = (int)$countStmt->fetch(PDO::FETCH_ASSOC)['total'];
        $totalPages = ceil($totalCount / $limit);
        
        $query = "
            SELECT p.id, p.first_name, p.last_name, p.father_name, p.patient_number,
                   p.phone, p.mobile, p.email, p.address, p.gender, p.status,
                   p.date_of_birth, p.national_id, p.insurance_provider, p.created_at
            FROM patients p
            $whereClause
            ORDER BY " . (!empty($search) 
                ? "p.first_name ASC, p.father_name ASC, p.last_name ASC" 
                : "p.created_at DESC") . "
            LIMIT ? OFFSET ?
        ";
        
        $params[] = $limit;
        $params[] = $offset;
        
        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $patients = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        return [
            'patients' => $patients,
            'total' => $totalCount,
            'pages' => $totalPages
        ];
        
    } catch (Exception $e) {
        error_log("Error in getPatientsLists: " . $e->getMessage());
        return [
            'patients' => [],
            'total' => 0,
            'pages' => 1
        ];
    }
}

$patientsData = getPatientsLists($pdo, $search, $status, $limit, $offset, $canViewAllPatients, $employeeId);
$patients = $patientsData['patients'];
$totalPages = $patientsData['pages'];
$totalPatients = $patientsData['total'];

$whatsMessage = buildPatientWhatsAppMessage($clinic_info);

?>

<div class="page-header fade-in-up">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
        <div>
            <h2><i class="bi bi-people me-2"></i>إدارة المرضى</h2>
            <p class="mb-0 small">إدارة سجلات المرضى في النظام</p>
        </div>
        <div class="d-flex gap-2">
            <?php if (hasPermission('patients', 'allow_add')): ?>
            <a href="patients.php?action=add" class="btn btn-light">
                <i class="bi bi-plus-lg me-2"></i>إضافة مريض جديد
            </a>
            <?php endif; ?>
            <?php if (hasPermission('patients', 'allow_export')): ?>
            <div class="dropdown">
                <button class="btn btn-light dropdown-toggle" data-bs-toggle="dropdown">
                    <i class="bi bi-download me-2"></i>تصدير
                </button>
                <ul class="dropdown-menu">
                    <li><a class="dropdown-item" href="javascript:void(0)" onclick="exportPatients('csv')"><i class="bi bi-filetype-csv text-success me-2"></i>CSV</a></li>
                    <li><a class="dropdown-item" href="javascript:void(0)" onclick="exportPatients('excel')"><i class="bi bi-file-earmark-excel text-success me-2"></i>Excel</a></li>
                    <li><hr class="dropdown-divider"></li>
                    <li><a class="dropdown-item" href="javascript:void(0)" onclick="printPatientList()"><i class="bi bi-printer text-primary me-2"></i>طباعة</a></li>
                </ul>
            </div>
            <?php endif; ?>

        </div>
    </div>
</div>

<!-- شريط البحث والتصفية -->
<div class="filter-card fade-in-up no-print">
    <form method="GET" id="searchForm" class="row g-3">
        <div class="col-12 col-md-5">
            <label class="form-label">بحث</label>
            <input type="text" name="search" id="searchInput" class="form-control" 
                   placeholder="ابحث بالاسم، رقم المريض، الهاتف، رقم الهوية..." 
                   value="<?php echo htmlspecialchars($search); ?>"
                   onkeyup="handleSearch()">
        </div>
        <div class="col-12 col-md-3">
            <label class="form-label">الحالة</label>
            <select name="status" id="statusFilter" class="form-select" onchange="this.form.submit()">
                <option value="">جميع الحالات</option>
                <option value="ACTIVE" <?php echo $status === 'ACTIVE' ? 'selected' : ''; ?>>نشط</option>
                <option value="INACTIVE" <?php echo $status === 'INACTIVE' ? 'selected' : ''; ?>>غير نشط</option>
                <option value="BLOCKED" <?php echo $status === 'BLOCKED' ? 'selected' : ''; ?>>محظور</option>
            </select>
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label">&nbsp;</label>
            <button type="submit" class="btn btn-primary w-100">
                <i class="bi bi-search me-2"></i>بحث
            </button>
        </div>
        <div class="col-6 col-md-2">
            <label class="form-label">&nbsp;</label>
            <a href="patients.php" class="btn btn-secondary w-100">
                <i class="bi bi-arrow-counterclockwise me-2"></i>إعادة تعيين
            </a>
        </div>
    </form>
</div>

<!-- Patient Cards Grid -->
<div class="role-grid">
    <?php if (empty($patients)): ?>
    <div class="empty-state">
        <i class="bi bi-person-fill"></i>
        <h5>لا يوجد مرضى</h5>
        <p>لم يتم إضافة أي مرضى بعد</p>
        <?php if (hasPermission('patients', 'allow_add')): ?>
        <a href="patients.php?action=add" class="btn btn-primary-custom">
            <i class="bi bi-plus-lg me-2"></i>إضافة أول مريض
        </a>
        <?php endif; ?>
    </div>
    <?php else: ?>
        <?php $pIdx = 0; foreach ($patients as $patient): $pIdx++;
            $patientStats = getPatientStats($pdo, $patient['id']);
            $whatsPhoneFormatted = formatPatientWhatsAppPhone($patient);
            $statusBadges = [
                'ACTIVE' => ['class' => 'active', 'text' => 'نشط'],
                'INACTIVE' => ['class' => 'pending', 'text' => 'غير نشط'],
                'BLOCKED' => ['class' => 'inactive', 'text' => 'محظور']
            ];
            $statusInfo = $statusBadges[$patient['status']] ?? ['class' => 'disabled', 'text' => $patient['status']];
        ?>
        <div class="role-card card-item fade-in-up" style="animation-delay:<?php echo $pIdx*0.04; ?>s">
            <div class="role-card-header card-item-header">
                <div class="d-flex align-items-center gap-3">
                    <div class="role-icon-box card-icon-box">
                        <?php echo substr($patient['first_name'], 0, 1) . substr($patient['last_name'], 0, 1); ?>
                    </div>
                    <div>
                        <div class="role-name-text card-title"><?php echo htmlspecialchars($patient['first_name'] . ' ' . ($patient['father_name'] ?? '') . ' ' . $patient['last_name']); ?></div>
                        <div class="role-key-text card-subtitle"><i class="bi bi-tag me-1"></i><?php echo htmlspecialchars($patient['patient_number']); ?></div>
                    </div>
                </div>
                <span class="system-badge <?php echo $statusInfo['class']; ?>"><?php echo $statusInfo['text']; ?></span>
            </div>
            <div class="role-card-body card-item-body">
                <div class="role-desc card-desc">
                    <?php if (!empty($patient['phone'])): ?>
                    <i class="bi bi-telephone me-1 text-primary"></i><?php echo htmlspecialchars($patient['phone']); ?>
                    <?php else: ?>
                    <i class="bi bi-telephone me-1"></i>لا يوجد هاتف
                    <?php endif; ?>
                    <?php if (!empty($patient['address'])): ?>
                    <br><i class="bi bi-geo-alt me-1 text-secondary"></i><?php echo htmlspecialchars(mb_strimwidth($patient['address'], 0, 60, '...')); ?>
                    <?php endif; ?>
                </div>
                <?php
                try {
                    $lastVisitStmt = $pdo->prepare("SELECT visit_date FROM patient_visits WHERE patient_id = ? ORDER BY visit_date DESC LIMIT 1");
                    $lastVisitStmt->execute([$patient['id']]);
                    $lastVisit = $lastVisitStmt->fetch();
                } catch (Exception $e) {
                    $lastVisit = null;
                }
                ?>
                <div class="role-stats card-stats">
                    <span class="role-stat-item card-stat"><i class="bi bi-person text-success"></i><?php echo !empty($patient['gender']) ? ($patient['gender'] === 'MALE' ? 'ذكر' : 'أنثى') : '---'; ?></span>
                    <span class="role-stat-item card-stat"><i class="bi bi-calendar-check text-info"></i><?php echo $lastVisit ? formatDate($lastVisit['visit_date']) : 'لا توجد'; ?></span>
                    <span class="role-stat-item card-stat"><i class="bi bi-cash text-warning"></i><?php echo $patientStats['invoices_count']; ?> فاتورة</span>
                    <span class="role-stat-item card-stat"><i class="bi bi-currency-exchange text-danger"></i><?php echo formatCurrency($patientStats['total_remaining']); ?></span>
                </div>
            </div>
            <div class="role-actions card-item-footer">
                <?php if (hasPermission('patients', 'allow_view')): ?>
                <a href="patients.php?action=view&id=<?php echo $patient['id']; ?>" class="action-btn card-action view-btn info" title="عرض"><i class="bi bi-eye"></i><span>عرض</span></a>
                <?php endif; ?>
                <?php if (hasPermission('patients', 'allow_edit')): ?>
                <a href="patients.php?action=edit&id=<?php echo $patient['id']; ?>" class="action-btn card-action edit-btn warning" title="تعديل"><i class="bi bi-pencil"></i><span>تعديل</span></a>
                <?php endif; ?>
                <?php if ($is_super_admin || hasPermission('patients', 'allow_delete')): ?>
                <button class="action-btn card-action delete-btn danger" onclick="deleteEntity('patient', <?php echo $patient['id']; ?>, '<?php echo addslashes(htmlspecialchars($patient['first_name'] . ' ' . ($patient['father_name'] ?? '') . ' ' . $patient['last_name'])); ?>')" title="حذف"><i class="bi bi-trash"></i><span>حذف</span></button>
                <?php endif; ?>
                <?php if (!empty($patient['phone'])): ?>
                <a href="https://wa.me/<?php echo htmlspecialchars($whatsPhoneFormatted); ?>?text=<?php echo $whatsMessage; ?>" class="action-btn card-action" title="واتساب" target="_blank"><i class="bi bi-whatsapp text-success"></i><span>واتساب</span></a>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<!-- ============================================ -->
<!-- ترقيم الصفحات -->
<!-- ============================================ -->
<?php if ($totalPages > 1): ?>
<nav aria-label="Page navigation" class="mt-3">
    <ul class="pagination justify-content-center">
        <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>">
            <a class="page-link" href="?page=<?php echo $page-1; ?>&search=<?php echo urlencode($search); ?>&status=<?php echo urlencode($status); ?>">
                <i class="bi bi-chevron-right"></i>
            </a>
        </li>
        <?php for ($i = 1; $i <= $totalPages; $i++): ?>
            <?php if ($i >= $page-2 && $i <= $page+2): ?>
            <li class="page-item <?php echo $i == $page ? 'active' : ''; ?>">
                <a class="page-link" href="?page=<?php echo $i; ?>&search=<?php echo urlencode($search); ?>&status=<?php echo urlencode($status); ?>">
                    <?php echo $i; ?>
                </a>
            </li>
            <?php endif; ?>
        <?php endfor; ?>
        <li class="page-item <?php echo $page >= $totalPages ? 'disabled' : ''; ?>">
            <a class="page-link" href="?page=<?php echo $page+1; ?>&search=<?php echo urlencode($search); ?>&status=<?php echo urlencode($status); ?>">
                <i class="bi bi-chevron-left"></i>
            </a>
        </li>
    </ul>
</nav>
<?php endif; ?>

<input type="hidden" id="csrf_token_value" value="<?php echo $_SESSION['csrf_token']; ?>">
<script>
function handleSearch() {
    clearTimeout(window.searchTimeout);
    window.searchTimeout = setTimeout(() => {
        const searchForm = document.getElementById('searchForm');
        if (searchForm) {
            searchForm.submit();
        }
    }, 2500);
}

function confirmDelete(id, name) {
    if (confirm('هل أنت متأكد من حذف المريض: ' + name + '؟')) {
        const form = document.createElement('form'); form.method = 'POST'; form.action = 'patients.php?action=delete&id=' + id;
        const csrf = document.createElement('input'); csrf.type = 'hidden'; csrf.name = 'csrf_token'; csrf.value = document.getElementById('csrf_token_value')?.value || '';
        form.appendChild(csrf); document.body.appendChild(form); form.submit();
    }
}
function deleteEntity(type, id, name) {
    if (!confirm('هل أنت متأكد من حذف (' + name + ') نهائياً مع جميع السجلات المرتبطة؟\n\nلا يمكن التراجع عن هذا الإجراء!')) return;
    var fd = new FormData();
    fd.append('csrf_token', document.getElementById('csrf_token_value')?.value || '');
    fd.append('entity_type', type);
    fd.append('entity_id', id);
    var form = document.createElement('form');
    form.method = 'POST'; form.action = '../data_previous/delete_handler.php';
    var f = {csrf_token: fd.get('csrf_token'), entity_type: fd.get('entity_type'), entity_id: fd.get('entity_id')};
    for (var k in f) { var i = document.createElement('input'); i.type = 'hidden'; i.name = k; i.value = f[k]; form.appendChild(i); }
    document.body.appendChild(form); form.submit();
}

function exportPatients(type) {
    const search = document.getElementById('searchInput')?.value || '';
    const status = document.getElementById('statusFilter')?.value || '';
    window.location.href = 'patients.php?action=export&format=' + type + '&search=' + encodeURIComponent(search) + '&status=' + encodeURIComponent(status);
}

function printPatientList() {
    window.print();
}
</script>
