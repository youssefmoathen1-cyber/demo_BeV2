<?php
// visits_list.php - عرض قائمة الزيارات
$filters = [
    'search' => $_GET['search'] ?? '',
    'status' => $_GET['status'] ?? '',
    'date' => $_GET['date'] ?? '',
    'doctor_id' => $_GET['doctor_id'] ?? '',
    'department_id' => $_GET['department_id'] ?? '',
    'time_range' => $_GET['time_range'] ?? 'today',
    'date_from' => $_GET['date_from'] ?? '',
    'date_to' => $_GET['date_to'] ?? ''
];

$doctors = getDoctorslist($pdo, true);

// visits_list.php - أضف هذا الكود بعد بداية الملف وقبل الفلتر

// التحقق من صلاحية عرض جميع البيانات
$userCanViewAll = canViewAllVisitsData($_SESSION['user_id'], $permissionsManager);

// الحصول على معلومات المستخدم
$userStmt = $pdo->prepare("
    SELECT u.id as user_id, e.employee_type, e.first_name, e.last_name
    FROM users u
    LEFT JOIN employees e ON u.employee_id = e.id
    WHERE u.id = ?
");
$userStmt->execute([$_SESSION['user_id']]);
$currentUser = $userStmt->fetch(PDO::FETCH_ASSOC);

// عرض رسالة توضيحية للمستخدمين العاديين
if (!$userCanViewAll && isset($currentUser['employee_id'])) {
    $userTypeText = '';
    switch ($currentUser['employee_type']) {
        case 'DOCTOR':
            $userTypeText = 'طبيب';
            break;
        case 'NURSE':
            $userTypeText = 'ممرض';
            break;
        case 'TECHNICIAN':
            $userTypeText = 'فني';
            break;
        default:
            $userTypeText = 'موظف';
    }
    
    echo '<div class="permission-info">
            <i class="fas fa-info-circle text-info me-2"></i>
            <strong>ملاحظة:</strong> أنت تشاهد فقط الزيارات المرتبطة بحسابك كـ ' . $userTypeText . '.
            <br><small class="text-muted">الطبيب المعالج: د. ' . htmlspecialchars($currentUser['first_name'] . ' ' . $currentUser['last_name']) . '</small>
          </div>';
}


$visits = getFilteredVisits($filters);

$statusBadge = ['CHECKED_IN' => 'bg-info', 'IN_PROGRESS' => 'bg-warning', 'COMPLETED' => 'bg-success', 'CANCELLED' => 'bg-danger'];
$statusText = ['CHECKED_IN' => 'مسجلة الدخول', 'IN_PROGRESS' => 'قيد التنفيذ', 'COMPLETED' => 'مكتملة', 'CANCELLED' => 'ملغاة'];
?>

<style>
    .permission-info {
        background: var(--primary-light);
        border-right: 4px solid var(--primary);
        padding: 10px 15px;
        margin-bottom: 20px;
        border-radius: 8px;
        font-size: 0.85rem;
    }
    /* Unique to visits list (card system classes are in custom.css) */
    .v-info-row {
        display: flex; align-items: center; gap: .6rem;
        padding: .4rem 0; font-size: .85rem; color: var(--dark);
        border-bottom: 1px solid var(--light);
    }
    .v-info-row:last-child { border-bottom: none; }
    .v-info-row > i:first-child {
        width: 20px; color: var(--primary); text-align: center; flex-shrink: 0;
    }
</style>

<div class="filter-card no-print">
    <form method="GET" action="?">
        <div class="filter-group">
            <div class="filter-item">
                <label class="filter-label"><i class="fas fa-search"></i> بحث</label>
                <input type="text" class="filter-input" name="search" placeholder="رقم الزيارة / اسم المريض" value="<?php echo htmlspecialchars($filters['search']); ?>">
            </div>
            <div class="filter-item">
                <label class="filter-label"><i class="fas fa-tag"></i> الحالة</label>
                <select name="status" class="filter-input">
                    <option value="">جميع الحالات</option>
                    <option value="CHECKED_IN" <?php echo $filters['status'] === 'CHECKED_IN' ? 'selected' : ''; ?>>مسجلة الدخول</option>
                    <option value="IN_PROGRESS" <?php echo $filters['status'] === 'IN_PROGRESS' ? 'selected' : ''; ?>>قيد التنفيذ</option>
                    <option value="COMPLETED" <?php echo $filters['status'] === 'COMPLETED' ? 'selected' : ''; ?>>مكتملة</option>
                    <option value="CANCELLED" <?php echo $filters['status'] === 'CANCELLED' ? 'selected' : ''; ?>>ملغاة</option>
                </select>
            </div>
            <div class="filter-item">
                <label class="filter-label"><i class="fas fa-clock"></i> الفترة</label>
                <select name="time_range" class="filter-input">
                    <option value="today" <?php echo $filters['time_range'] === 'today' ? 'selected' : ''; ?>>اليوم</option>
                    <option value="yesterday" <?php echo $filters['time_range'] === 'yesterday' ? 'selected' : ''; ?>>الأمس</option>
                    <option value="tomorrow" <?php echo $filters['time_range'] === 'tomorrow' ? 'selected' : ''; ?>>غداً</option>
                    <option value="this_week" <?php echo $filters['time_range'] === 'this_week' ? 'selected' : ''; ?>>هذا الأسبوع</option>
                    <option value="last_week" <?php echo $filters['time_range'] === 'last_week' ? 'selected' : ''; ?>>الأسبوع الماضي</option>
                    <option value="next_week" <?php echo $filters['time_range'] === 'next_week' ? 'selected' : ''; ?>>الأسبوع القادم</option>
                    <option value="this_month" <?php echo $filters['time_range'] === 'this_month' ? 'selected' : ''; ?>>الشهر الحالي</option>
                    <option value="last_month" <?php echo $filters['time_range'] === 'last_month' ? 'selected' : ''; ?>>الشهر الماضي</option>
                    <option value="all" <?php echo $filters['time_range'] === 'all' ? 'selected' : ''; ?>>كل الزيارات</option>
                </select>
            </div>
            <div class="filter-item">
                <label class="filter-label"><i class="fas fa-calendar"></i> من تاريخ</label>
                <input type="date" class="filter-input" name="date_from" value="<?php echo htmlspecialchars($filters['date_from']); ?>">
            </div>
            <div class="filter-item">
                <label class="filter-label"><i class="fas fa-calendar"></i> إلى تاريخ</label>
                <input type="date" class="filter-input" name="date_to" value="<?php echo htmlspecialchars($filters['date_to']); ?>">
            </div>
            <div class="filter-item">
                <label class="filter-label"><i class="fas fa-user-md"></i> الطبيب</label>
                <select name="doctor_id" class="filter-input">
                    <option value="">جميع الأطباء</option>
                    <?php foreach ($doctors as $doctor): ?>
                        <option value="<?php echo $doctor['id']; ?>" <?php echo $filters['doctor_id'] == $doctor['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($doctor['first_name'] . ' ' . $doctor['father_name'] . ' ' . $doctor['last_name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="filter-item" style="flex: 0 0 auto; align-self: end;">
                <button type="submit" class="btn btn-primary-custom w-100"><i class="fas fa-search me-1"></i> بحث</button>
            </div>
            <div class="filter-item" style="flex: 0 0 auto; align-self: end;">
                <a href="visits.php" class="btn btn-primary-custom w-100" style="background: var(--secondary);"><i class="fas fa-redo me-1"></i></a>
            </div>
        </div>
    </form>
</div>

    <style>
    /* تلوين بطاقات الزيارات حسب الحالة */
    .card-item.visit-completed,
    .card-item.visit-completed .card-item-header,
    .card-item.visit-completed .card-item-body,
    .card-item.visit-completed .card-item-footer{background:#ffffff !important;border-color:var(--border,#dee2e6) !important}
    .card-item.visit-inprogress,
    .card-item.visit-inprogress .card-item-header,
    .card-item.visit-inprogress .card-item-body,
    .card-item.visit-inprogress .card-item-footer{background:#fff9e0 !important;border-color:#f3e3a5 !important}
    .card-item.visit-inprogress{border-right:3px solid #f0c93b !important}
    .card-item.visit-checkedin,
    .card-item.visit-checkedin .card-item-header,
    .card-item.visit-checkedin .card-item-body,
    .card-item.visit-checkedin .card-item-footer{background:#e8f3ff !important;border-color:#b9d9f5 !important}
    .card-item.visit-checkedin{border-right:3px solid #4d9de0 !important}
    .card-item.visit-cancelled,
    .card-item.visit-cancelled .card-item-header,
    .card-item.visit-cancelled .card-item-body,
    .card-item.visit-cancelled .card-item-footer{background:#ffe5e5 !important;border-color:#f5b5b5 !important}
    .card-item.visit-cancelled{border-right:3px solid #dc3545 !important}
    </style>
    <div class="card-grid">
        <?php if (empty($visits)): ?>
            <div class="empty-state fade-in-up"><i class="bi bi-calendar-x"></i><h4>لا توجد زيارات</h4><p class="text-muted small">لم يتم تسجيل أي زيارات بعد</p><a href="visits.php?action=add" class="btn btn-primary-custom"><i class="bi bi-plus-lg me-2"></i>إضافة زيارة جديدة</a></div>
        <?php else:
            $statusCardClass = [
                'COMPLETED'   => 'visit-completed',
                'IN_PROGRESS' => 'visit-inprogress',
                'CHECKED_IN'  => 'visit-checkedin',
                'CANCELLED'   => 'visit-cancelled',
            ];
        ?>
        <?php $vIdx = 0; foreach ($visits as $visit): $vIdx++; ?>
        <div class="card-item fade-in-up <?php echo $statusCardClass[$visit['status']] ?? ''; ?>" style="animation-delay: <?php echo $vIdx * 0.04; ?>s">
            <div class="card-item-header d-flex justify-content-between align-items-start">
                <div>
                    <div class="card-title"><?php echo htmlspecialchars($visit['visit_number']); ?></div>
                    <div class="card-subtitle" style="font-family:inherit;text-transform:none;"><i class="fas fa-calendar-alt me-1"></i><?php echo formatDate($visit['visit_date']); ?> <i class="fas fa-clock me-1 ms-2"></i><?php echo formatTime($visit['checkin_time']); ?></div>
                </div>
                <span class="badge <?php echo $statusBadge[$visit['status']] ?? 'bg-secondary'; ?>" style="font-size:0.75rem;padding:0.3rem 0.7rem;border-radius:20px;flex-shrink:0;"><?php echo $statusText[$visit['status']] ?? $visit['status']; ?></span>
            </div>
            <div class="card-item-body" style="flex:1;">
                <div class="v-info-row"><i class="fas fa-user-injured"></i><div><strong><?php echo htmlspecialchars($visit['patient_first_name'] . ' ' . $visit['patient_last_name']); ?></strong><small class="text-muted d-block"><?php echo htmlspecialchars($visit['patient_number']); ?></small></div></div>
                <div class="v-info-row"><i class="fas fa-user-md"></i><span><?php echo htmlspecialchars($visit['doctor_first_name'] . ' ' . $visit['doctor_father_name'] . ' ' . $visit['doctor_last_name']); ?></span></div>
                <div class="v-info-row"><i class="fas fa-building"></i><span><?php echo htmlspecialchars($visit['department_name']); ?></span></div>
                <div class="v-info-row"><i class="fas fa-money-bill"></i><span><?php echo isset($visit['total_amount']) ? formatCurrency($visit['total_amount']) : '0.00 $'; ?></span></div>
            </div>
            <div class="card-item-footer">
                <a href="visits.php?action=view&id=<?php echo $visit['id']; ?>" class="card-action info" title="عرض"><i class="fas fa-eye"></i></a>
                <?php if (hasPermission('visits', 'allow_edit') && ($visit['status'] !== 'COMPLETED' || hasPermission('visits', 'manage') || $is_super_admin) && (resourceBypassesAll('visit') || canEditResource('visit', (int)$visit['id']))): ?>
                <a href="visits.php?action=edit&id=<?php echo $visit['id']; ?>" class="card-action warning" title="تعديل"><i class="fas fa-edit"></i></a>
                <?php endif; ?>
                <?php if ($visit['status'] == 'CHECKED_IN' && hasPermission('visits', 'allow_edit') && (resourceBypassesAll('visit') || canCancelResource('visit', (int)$visit['id']))): ?>
                <button onclick="confirmCancel(<?php echo $visit['id']; ?>)" class="card-action danger" title="إلغاء"><i class="fas fa-times"></i></button>
                <?php endif; ?>
                <?php if (in_array($visit['status'], ['CHECKED_IN', 'IN_PROGRESS']) && hasPermission('visits', 'allow_edit') && (resourceBypassesAll('visit') || canEditResource('visit', (int)$visit['id']))): ?>
                <button onclick="confirmComplete(<?php echo $visit['id']; ?>)" class="card-action success" title="إكمال"><i class="fas fa-check"></i></button>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<script>
function confirmCancel(id) { if(confirm('هل أنت متأكد من إلغاء هذه الزيارة؟')) window.location.href = 'visits.php?action=cancel&id=' + id; }
function confirmComplete(id) {
    if(confirm('هل أنت متأكد من إكمال هذه الزيارة؟')) {
        if(confirm('هل يحتاج المريض لموعد لاحق (موعد متابعة)؟')) window.location.href = 'visits.php?action=complete&id=' + id + '&follow_up=1';
        else window.location.href = 'visits.php?action=complete&id=' + id;
    }
}
function showToast(message, type) {
    var toast = document.getElementById('toastNotification');
    var icon = document.getElementById('toastIcon');
    if (!toast) return;
    toast.style.display = 'flex';
    var colors = { success: '#28a745', error: '#dc3545', info: '#17a2b8', warning: '#ffc107' };
    var icons = { success: '✓', error: '✕', info: 'ℹ', warning: '⚠' };
    toast.style.borderRight = '4px solid ' + (colors[type] || '#6c757d');
    icon.textContent = icons[type] || '•';
    icon.style.color = colors[type] || '#6c757d';
    icon.style.fontWeight = 'bold';
    document.getElementById('toastMessage').textContent = message;
    setTimeout(hideToast, 4000);
}
function hideToast() {
    var toast = document.getElementById('toastNotification');
    if (toast) toast.style.display = 'none';
}
</script>