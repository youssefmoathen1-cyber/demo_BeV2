<?php
ob_start();
$page_title = 'إدارة الحضور';

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!isset($_SESSION['user_id'])) {
    header('Location: ../../auth/login.php');
    exit;
}

if (!canView('employees')) {
    showMessage('error', 'ليس لديك صلاحية');
    ob_clean();
    header('Location: ../dashboard/dashboard.php');
    exit;
}

$action = $_GET['action'] ?? 'list';

// Handle delete
if ($action === 'delete' && isset($_GET['id'])) {
    if (!canEdit('employees')) {
        showMessage('error', 'ليس لديك صلاحية الحذف');
    } else {
        $id = intval($_GET['id']);
        $stmt = $pdo->prepare("SELECT employee_id, work_date FROM attachments WHERE id = ?");
        $stmt->execute([$id]);
        $rec = $stmt->fetch();
        if ($rec) {
            $pdo->prepare("DELETE FROM attendance WHERE employee_id = ? AND work_date = ?")->execute([$rec['employee_id'], $rec['work_date']]);
            $pdo->prepare("DELETE FROM attachments WHERE id = ?")->execute([$id]);
        }
        $_SESSION['flash_message'] = ['type' => 'success', 'text' => 'تم حذف السجل بنجاح'];
    }
    $qs = preg_replace('/action=delete&id=\d+&?/', '', $_SERVER['QUERY_STRING'] ?? '');
    $qs = rtrim($qs, '&');
    ob_clean();
    header('Location: attendance.php' . ($qs ? '?' . $qs : ''));
    exit;
}

// Handle save (add/edit)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'save') {
    if (!canEdit('employees')) {
        showMessage('error', 'ليس لديك صلاحية التعديل');
    } else {
        $emp_id = intval($_POST['employee_id']);
        $work_date = $_POST['work_date'];
        $check_in = $_POST['check_in'] ? $work_date . ' ' . $_POST['check_in'] : null;
        $check_out = $_POST['check_out'] ? $work_date . ' ' . $_POST['check_out'] : null;
        $total_hours = floatval($_POST['total_hours']);
        $overtime_hours = floatval($_POST['overtime_hours']);
        $status = $_POST['status'] ?? 'PRESENT';

        if (empty($emp_id) || empty($work_date)) {
            $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'الرجاء اختيار الموظف والتاريخ'];
        } else {
            $edit_id = intval($_POST['edit_id'] ?? 0);
            try {
                if ($edit_id > 0) {
                    // Edit existing record - get old data for attendance sync
                    $stmt = $pdo->prepare("SELECT employee_id, work_date FROM attachments WHERE source_type = 'WORK_HOURS' AND id = ?");
                    $stmt->execute([$edit_id]);
                    $old = $stmt->fetch();

                    $pdo->prepare("UPDATE attachments SET check_in=?, check_out=?, total_hours=?, overtime_hours=?, status=? WHERE source_type = 'WORK_HOURS' AND id=?")
                        ->execute([$check_in, $check_out, $total_hours, $overtime_hours, $status, $edit_id]);

                    // Sync attendance table if this record has device data
                    if ($old) {
                        $pdo->prepare("INSERT INTO attendance (employee_id, work_date, check_in, check_out, status) VALUES (?, ?, ?, ?, ?)
                            ON DUPLICATE KEY UPDATE check_in=VALUES(check_in), check_out=VALUES(check_out), status=VALUES(status)")
                            ->execute([$emp_id, $work_date, $check_in, $check_out, strtolower($status)]);
                    }
                    $_SESSION['flash_message'] = ['type' => 'success', 'text' => 'تم تحديث السجل بنجاح'];
                } else {
                    // Add new record
                    $stmt = $pdo->prepare("INSERT INTO attachments (attachment_uuid, source_type, source_id, employee_id, work_date, check_in, check_out, total_hours, overtime_hours, status, file_name, file_path) VALUES (UUID(), 'WORK_HOURS', ?, ?, ?, ?, ?, ?, ?, ?, '', '')
                        ON DUPLICATE KEY UPDATE check_in=VALUES(check_in), check_out=VALUES(check_out), total_hours=VALUES(total_hours), overtime_hours=VALUES(overtime_hours), status=VALUES(status)");
                    $stmt->execute([$emp_id, $emp_id, $work_date, $check_in, $check_out, $total_hours, $overtime_hours, $status]);
                    if ($stmt->rowCount() > 0) {
                        // Also sync to attendance for device sync consistency
                        $pdo->prepare("INSERT INTO attendance (employee_id, work_date, check_in, check_out, status) VALUES (?, ?, ?, ?, ?)
                            ON DUPLICATE KEY UPDATE check_in=VALUES(check_in), check_out=VALUES(check_out), status=VALUES(status)")
                            ->execute([$emp_id, $work_date, $check_in, $check_out, strtolower($status)]);
                        $_SESSION['flash_message'] = ['type' => 'success', 'text' => 'تم إضافة السجل بنجاح'];
                    } else {
                        $_SESSION['flash_message'] = ['type' => 'warning', 'text' => 'السجل موجود مسبقاً وتم تحديثه'];
                    }
                }
            } catch (PDOException $e) {
                $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'حدث خطأ في حفظ السجل'];
            }
        }
    }
    ob_clean();
    header('Location: attendance.php');
    exit;
}

// Filters
$employee_id = intval($_GET['employee_id'] ?? 0);
$date_from = $_GET['date_from'] ?? date('Y-m-01');
$date_to = $_GET['date_to'] ?? date('Y-m-t');
$status_filter = $_GET['status'] ?? '';

$where = "WHERE a.source_type = 'WORK_HOURS' AND a.work_date BETWEEN :date_from AND :date_to";
$params = [':date_from' => $date_from, ':date_to' => $date_to];
if ($employee_id > 0) {
    $where .= " AND a.employee_id = :emp_id";
    $params[':emp_id'] = $employee_id;
}
if (!empty($status_filter)) {
    $where .= " AND a.status = :status";
    $params[':status'] = strtoupper($status_filter);
}

$sql = "SELECT a.*, CONCAT(e.first_name, ' ', e.last_name) as full_name_ar, e.employee_code
        FROM attachments a
        JOIN employees e ON a.employee_id = e.id
        $where
        ORDER BY a.work_date DESC, e.first_name ASC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$records = $stmt->fetchAll();

// Get all employees for filter and form dropdowns
$employees = $pdo->query("SELECT id, CONCAT(first_name, ' ', last_name) as name, employee_code FROM employees WHERE deleted_at IS NULL ORDER BY first_name")->fetchAll();

// Get active devices for sync
$devices = $pdo->query("SELECT id, device_name, device_ip, device_port FROM devices WHERE status = 'active' ORDER BY device_name")->fetchAll();

require_once '../../includes/header.php';
?>
<div class="container-fluid">
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="fas fa-clipboard-list me-2"></i>إدارة الحضور</h2>
                <p class="mb-0 small">تسجيل ومراقبة أوقات الحضور والانصراف</p>
            </div>
            <div class="d-flex gap-2">
                <?php if (canEdit('employees')): ?>
                <button class="btn btn-light" data-bs-toggle="modal" data-bs-target="#addModal">
                    <i class="fas fa-plus me-2"></i>إضافة سجل
                </button>
                <?php endif; ?>
                <a href="../employees/attendance_devices.php" class="btn btn-light">
                    <i class="fas fa-fingerprint me-2"></i>أجهزة البصمة
                </a>
            </div>
        </div>
    </div>

    <!-- Filter Card -->
    <div class="filter-card fade-in-up no-print">
        <form method="GET">
            <input type="hidden" name="action" value="list">
            <div class="filter-group">
                <div class="filter-item">
                    <label class="filter-label"><i class="fas fa-user"></i> الموظف</label>
                    <select name="employee_id" class="filter-input">
                        <option value="">كل الموظفين</option>
                        <?php foreach ($employees as $emp): ?>
                        <option value="<?php echo $emp['id']; ?>" <?php echo $employee_id == $emp['id'] ? 'selected' : ''; ?>>
                            <?php echo htmlspecialchars($emp['name']); ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="fas fa-calendar"></i> من تاريخ</label>
                    <input type="date" name="date_from" class="filter-input" value="<?php echo $date_from; ?>">
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="fas fa-calendar"></i> إلى تاريخ</label>
                    <input type="date" name="date_to" class="filter-input" value="<?php echo $date_to; ?>">
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="fas fa-filter"></i> الحالة</label>
                    <select name="status" class="filter-input">
                        <option value="">الكل</option>
                        <option value="present" <?php echo $status_filter === 'present' ? 'selected' : ''; ?>>حاضر</option>
                        <option value="absent" <?php echo $status_filter === 'absent' ? 'selected' : ''; ?>>غائب</option>
                        <option value="late" <?php echo $status_filter === 'late' ? 'selected' : ''; ?>>متأخر</option>
                        <option value="half_day" <?php echo $status_filter === 'half_day' ? 'selected' : ''; ?>>نصف يوم</option>
                        <option value="holiday" <?php echo $status_filter === 'holiday' ? 'selected' : ''; ?>>إجازة</option>
                        <option value="early_leave" <?php echo $status_filter === 'early_leave' ? 'selected' : ''; ?>>مغادرة مبكرة</option>
                    </select>
                </div>
                <?php if (!empty($devices)): ?>
                <div class="filter-item">
                    <label class="filter-label"><i class="fas fa-fingerprint"></i> جهاز البصمة</label>
                    <select id="sync_device_id" class="filter-input">
                        <option value="">اختر جهازاً</option>
                        <?php foreach ($devices as $d): ?>
                        <option value="<?php echo $d['id']; ?>"><?php echo htmlspecialchars($d['device_name'] . ' (' . $d['device_ip'] . ')'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="filter-item" style="flex:0 0 auto;align-self:end;">
                    <button type="button" id="fetchBtn" class="btn btn-primary-custom" style="width:100%;padding:.5rem 1rem;" onclick="fetchDeviceData()">
                        <i class="fas fa-download"></i> جلب من الجهاز
                    </button>
                </div>
                <div class="filter-item" style="flex:0 0 auto;align-self:end;">
                    <button type="button" id="transferBtn" class="btn btn-success" style="width:100%;padding:.5rem 1rem;" onclick="transferToFinal()">
                        <i class="fas fa-arrow-up"></i> ترحيل البيانات
                    </button>
                </div>
                <?php endif; ?>
                <div class="filter-item" style="flex:0 0 auto;align-self:end;">
                    <button type="submit" class="btn btn-primary-custom" style="width:100%;padding:.5rem 1rem;">
                        <i class="fas fa-search"></i> بحث
                    </button>
                </div>
            </div>
        </form>
    </div>

    <!-- Sync Result -->
    <div id="syncResult" class="mt-3" style="display:none;"></div>

    <!-- Temp Records Preview (after fetch, before transfer) -->
    <div id="tempPreview" class="mt-3" style="display:none;"></div>

    <!-- Records as Cards -->
    <?php if (empty($records)): ?>
    <div class="empty-state fade-in-up">
        <i class="bi bi-clock-history"></i>
        <h4>لا توجد سجلات</h4>
        <p class="text-muted small">لم يتم العثور على سجلات حضور للمدة المحددة</p>
    </div>
    <?php else: ?>
    <div class="role-grid">
        <?php foreach ($records as $r): ?>
        <?php
        $status_map = ['present' => ['label' => 'حاضر', 'badge' => 'success'], 'absent' => ['label' => 'غائب', 'badge' => 'danger'], 'late' => ['label' => 'متأخر', 'badge' => 'warning'], 'half_day' => ['label' => 'نصف يوم', 'badge' => 'info'], 'holiday' => ['label' => 'إجازة', 'badge' => 'primary'], 'early_leave' => ['label' => 'مغادرة مبكرة', 'badge' => 'secondary'], 'off_day' => ['label' => 'يوم عطلة', 'badge' => 'dark']];
        $s = $status_map[strtolower($r['status'])] ?? ['label' => $r['status'], 'badge' => 'secondary'];
        $check_in = $r['check_in'] ? formatTime($r['check_in']) : '-';
        $check_out = $r['check_out'] ? formatTime($r['check_out']) : '-';
        $hours = $r['check_in'] && $r['check_out'] ? number_format(max(0, (strtotime($r['check_out']) - strtotime($r['check_in'])) / 3600), 2) : '0.00';
        $ot = number_format(max(0, floatval($hours) - 8), 2);
        ?>
        <div class="role-card">
            <div class="role-card-header">
                <span class="fw-bold"><?php echo htmlspecialchars($r['full_name_ar']); ?></span>
                <span class="badge bg-<?php echo $s['badge']; ?>"><?php echo $s['label']; ?></span>
            </div>
            <div class="role-card-body">
                <div class="d-flex text-center">
                    <div class="flex-fill border-start">
                        <div class="text-muted small">دخول</div>
                        <div class="fw-bold" style="font-size:1rem;"><?php echo $check_in; ?></div>
                    </div>
                    <div class="flex-fill border-start">
                        <div class="text-muted small">خروج</div>
                        <div class="fw-bold" style="font-size:1rem;"><?php echo $check_out; ?></div>
                    </div>
                    <div class="flex-fill">
                        <div class="text-muted small">الساعات</div>
                        <div class="fw-bold" style="font-size:1rem;"><?php echo $hours; ?></div>
                    </div>
                </div>
                <div class="d-flex justify-content-between mt-2 pt-2 border-top text-muted small">
                    <span><i class="far fa-calendar-alt"></i> <?php echo $r['work_date']; ?></span>
                    <span><i class="fas fa-clock"></i> إضافي: <?php echo $ot; ?></span>
                </div>
            </div>
            <?php if (canEdit('employees')): ?>
            <div class="role-actions">
                <button class="action-btn edit-btn"
                    data-id="<?php echo $r['id']; ?>"
                    data-employee_id="<?php echo $r['employee_id']; ?>"
                    data-work_date="<?php echo $r['work_date']; ?>"
                    data-check_in="<?php echo $r['check_in'] ? date('H:i', strtotime($r['check_in'])) : ''; ?>"
                    data-check_out="<?php echo $r['check_out'] ? date('H:i', strtotime($r['check_out'])) : ''; ?>"
                    data-total_hours="<?php echo $r['total_hours']; ?>"
                    data-overtime_hours="<?php echo $r['overtime_hours']; ?>"
                    data-status="<?php echo $r['status']; ?>">
                    <i class="fas fa-edit"></i><span>تعديل</span>
                </button>
            <?php if ($is_super_admin || hasPermission('attendance', 'allow_delete')): ?>
                    <button onclick="deleteEntity('attendance', <?php echo $r['id']; ?>, 'سجل حضور #<?php echo $r['id']; ?>')"
                        class="action-btn delete-btn"><i class="fas fa-trash"></i><span>حذف</span></button>
            <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>

<!-- Add/Edit Modal -->
<div class="modal fade" id="addModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST" action="?action=save" id="hoursForm">
                <div class="modal-header">
                    <h5 class="modal-title" id="modalTitle"><i class="fas fa-plus"></i> إضافة سجل حضور</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="edit_id" id="edit_id" value="0">
                    <input type="hidden" name="save_hours" value="1">
                    <div class="mb-3">
                        <label class="form-label">الموظف <span class="text-danger">*</span></label>
                        <select name="employee_id" id="emp_id" class="form-select" required>
                            <option value="">اختر موظفاً</option>
                            <?php foreach ($employees as $emp): ?>
                            <option value="<?php echo $emp['id']; ?>">
                                <?php echo htmlspecialchars($emp['name'] . ' (' . $emp['employee_code'] . ')'); ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">التاريخ <span class="text-danger">*</span></label>
                        <input type="date" name="work_date" id="work_date" class="form-control" required>
                    </div>
                    <div class="row mb-3">
                        <div class="col-6">
                            <label class="form-label">وقت الدخول</label>
                            <input type="time" name="check_in" id="check_in" class="form-control">
                        </div>
                        <div class="col-6">
                            <label class="form-label">وقت الخروج</label>
                            <input type="time" name="check_out" id="check_out" class="form-control">
                        </div>
                    </div>
                    <div class="row mb-3">
                        <div class="col-6">
                            <label class="form-label">إجمالي الساعات</label>
                            <input type="number" name="total_hours" id="total_hours" class="form-control" step="0.01" min="0">
                        </div>
                        <div class="col-6">
                            <label class="form-label">الساعات الإضافية</label>
                            <input type="number" name="overtime_hours" id="overtime_hours" class="form-control" step="0.01" min="0">
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">الحالة</label>
                        <select name="status" id="status" class="form-select">
                            <option value="PRESENT">حاضر</option>
                            <option value="LATE">متأخر</option>
                            <option value="HALF_DAY">نصف يوم</option>
                            <option value="ABSENT">غائب</option>
                            <option value="VACATION">إجازة</option>
                            <option value="SICK_LEAVE">مرضية</option>
                        </select>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                    <button type="submit" class="btn btn-primary">حفظ</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    function calcHours() {
        const ci = document.getElementById('check_in').value;
        const co = document.getElementById('check_out').value;
        if (ci && co) {
            const [h1, m1] = ci.split(':').map(Number);
            const [h2, m2] = co.split(':').map(Number);
            const diff = (h2 * 60 + m2) - (h1 * 60 + m1);
            if (diff > 0) {
                document.getElementById('total_hours').value = (diff / 60).toFixed(2);
            }
        }
    }
    document.getElementById('check_in').addEventListener('change', calcHours);
    document.getElementById('check_out').addEventListener('change', calcHours);

    document.querySelectorAll('.edit-btn').forEach(function(btn) {
        btn.addEventListener('click', function() {
            document.getElementById('edit_id').value = this.dataset.id;
            document.getElementById('emp_id').value = this.dataset.employee_id;
            document.getElementById('work_date').value = this.dataset.work_date;
            document.getElementById('check_in').value = this.dataset.check_in;
            document.getElementById('check_out').value = this.dataset.check_out;
            document.getElementById('total_hours').value = this.dataset.total_hours;
            document.getElementById('overtime_hours').value = this.dataset.overtime_hours;
            document.getElementById('status').value = this.dataset.status;
            document.getElementById('modalTitle').innerHTML = '<i class="fas fa-edit"></i> تعديل سجل حضور';
            new bootstrap.Modal(document.getElementById('addModal')).show();
        });
    });

    document.getElementById('addModal').addEventListener('hidden.bs.modal', function() {
        if (document.getElementById('edit_id').value == 0) return;
        document.getElementById('edit_id').value = 0;
        document.getElementById('hoursForm').reset();
        document.getElementById('modalTitle').innerHTML = '<i class="fas fa-plus"></i> إضافة سجل حضور';
    });
});

    // ====== Device Sync (Two-step: Fetch → Preview → Transfer) ======
    const csrfToken = window.csrfToken || '<?php echo $_SESSION['csrf_token'] ?? ''; ?>';
    const BASE = 'ajax/';

    function getFilters() {
        return {
            deviceId: document.getElementById('sync_device_id').value,
            dateFrom: document.querySelector('input[name="date_from"]').value,
            dateTo: document.querySelector('input[name="date_to"]').value,
        };
    }

    function validateFilters(f) {
        if (!f.deviceId) return 'الرجاء اختيار جهاز البصمة';
        if (!f.dateFrom || !f.dateTo) return 'الرجاء تحديد نطاق التاريخ';
        return null;
    }

    function showResult(html) {
        const div = document.getElementById('syncResult');
        div.style.display = 'block';
        div.innerHTML = html;
    }

    window.fetchDeviceData = function() {
        const f = getFilters();
        const err = validateFilters(f);
        if (err) { showResult('<div class="alert alert-warning">' + err + '</div>'); return; }

        const btn = document.getElementById('fetchBtn');
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> جاري الجلب...';
        showResult('<div class="alert alert-info">جاري الاتصال بالجهاز وجلب البصمات...</div>');
        document.getElementById('tempPreview').style.display = 'none';

        fetch(BASE + 'fetch_device_data.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: 'device_id=' + encodeURIComponent(f.deviceId) +
                  '&date_from=' + encodeURIComponent(f.dateFrom) +
                  '&date_to=' + encodeURIComponent(f.dateTo) +
                  '&csrf_token=' + encodeURIComponent(csrfToken)
        })
        .then(r => r.json())
        .then(data => {
            const cls = data.success ? 'success' : 'danger';
            let html = '<div class="alert alert-' + cls + '">' + data.message + '</div>';
            showResult(html);

            if (data.success && data.records && data.records.length > 0) {
                let tbl = '<div class="card mt-3"><div class="card-header fw-bold"><i class="fas fa-list"></i> السجلات المستلمة (معاينة)</div><div class="card-body p-0"><table class="table table-striped mb-0"><thead><tr><th>#</th><th>رقم الموظف في الجهاز</th><th>الموظف</th><th>التاريخ والوقت</th></tr></thead><tbody>';
                data.records.forEach(function(r, i) {
                    tbl += '<tr><td>' + (i+1) + '</td><td>' + r.device_user_id + '</td><td>' + r.employee_name + '</td><td>' + r.datetime + '</td></tr>';
                });
                tbl += '</tbody></table></div></div>';
                document.getElementById('tempPreview').innerHTML = tbl;
                document.getElementById('tempPreview').style.display = 'block';
            }
        })
        .catch(e => {
            showResult('<div class="alert alert-danger">خطأ في الاتصال: ' + e.message + '</div>');
        })
        .finally(() => {
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-download"></i> جلب من الجهاز';
        });
    };

    window.transferToFinal = function() {
        const btn = document.getElementById('transferBtn');
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> جاري الترحيل...';
        showResult('<div class="alert alert-info">جاري ترحيل البيانات المؤقتة إلى الجدول النهائي...</div>');

        fetch(BASE + 'transfer_to_final.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: 'csrf_token=' + encodeURIComponent(csrfToken)
        })
        .then(r => r.json())
        .then(data => {
            const cls = data.success ? 'success' : 'danger';
            showResult('<div class="alert alert-' + cls + '">' + data.message + '</div>');
            if (data.success && data.count > 0) {
                setTimeout(() => location.reload(), 2000);
            }
        })
        .catch(e => {
            showResult('<div class="alert alert-danger">خطأ: ' + e.message + '</div>');
        })
        .finally(() => {
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-arrow-up"></i> ترحيل البيانات';
        });
    };
}

function deleteEntity(type, id, name) {
    if (!confirm('هل أنت متأكد من حذف (' + name + ') ؟\nلا يمكن التراجع عن هذا الإجراء!')) return;
    var fd = new FormData();
    fd.append('csrf_token', '<?php echo generateCSRFToken(); ?>');
    fd.append('entity_type', type);
    fd.append('entity_id', id);
    fetch('../data_previous/delete_handler.php', { method: 'POST', body: fd })
    .then(r => r.json())
    .then(d => { if (d.success) { location.reload(); } else { alert(d.message); } })
    .catch(() => alert('حدث خطأ'));
}
</script>

<?php require_once '../../includes/footer.php'; ob_end_flush(); ?>
