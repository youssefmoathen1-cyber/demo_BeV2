<?php
// pages/doctor_working_hours/doctor_working_hours.php - ايام عمل الأطباء والفنيين
require_once '../../config/config.php';
require_once '../../includes/helpers.php';

if (session_status() === PHP_SESSION_NONE) session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: ../../auth/login.php');
    exit;
}

// Auto-register module if not exists
try {
    $stmt = $pdo->prepare("SELECT id FROM modules WHERE module_key = 'doctor_working_hours'");
    $stmt->execute();
    if (!$stmt->fetch()) {
        $pdo->prepare("INSERT INTO modules (parent_id, sort_order, module_name, module_name_ar, module_key, description, description_ar, icon, route, is_active) VALUES (NULL, 50, 'Doctor Working Hours', 'ساعات عمل الأطباء والفنيين', 'doctor_working_hours', 'Manage doctor and technician working hours', 'إدارة ساعات عمل الأطباء والفنيين', 'fa-clock', '/doctor_working_hours', 1)")->execute();
    }
} catch (Exception $e) {
    logException('doctor_working_hours:autoRegisterModule', $e);
}

// Permission check — admin bypass for user_id=1
$is_admin = ($_SESSION['user_id'] == 1) || hasPermission('doctor_working_hours', 'allow_view') || hasPermission('doctors', 'allow_view');
if (!$is_admin) {
    echo '<div class="alert alert-danger m-3">ليس لديك صلاحية للوصول إلى هذه الصفحة</div>';
    exit;
}

// Get current user's employee info
$current_employee_id = $_SESSION['employee_id'] ?? null;
$current_employee_type = null;
if ($current_employee_id) {
    $stmt = $pdo->prepare("SELECT id, first_name, last_name, employee_type FROM employees WHERE id = ?");
    $stmt->execute([$current_employee_id]);
    $ce = $stmt->fetch();
    if ($ce) $current_employee_type = $ce['employee_type'];
}
$is_doctor_or_tech = in_array($current_employee_type, ['DOCTOR', 'TECHNICIAN']);
$can_edit_all = ($_SESSION['user_id'] == 1) || hasPermission('doctor_working_hours', 'allow_edit') || hasPermission('doctors', 'allow_edit');

$action = $_GET['action'] ?? 'list';
$emp_id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

// POST handler
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'save') {
    $emp_id = (int)($_POST['employee_id'] ?? 0);
    if (!$emp_id) { header("Location: doctor_working_hours.php"); exit; }

    // Permission: admin edits all, doctor/tech edits only own
    if (!$can_edit_all && (!$is_doctor_or_tech || $current_employee_id != $emp_id)) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'ليس لديك صلاحية تعديل ايام و ساعات هذا الموظف'];
        header("Location: doctor_working_hours.php");
        exit;
    }

    try {
        $pdo->beginTransaction();
        $stmt_del = $pdo->prepare("DELETE FROM doctor_working_hours WHERE doctor_id = ?");
        $stmt_del->execute([$emp_id]);

        $stmt_ins = $pdo->prepare("INSERT INTO doctor_working_hours (doctor_id, day_of_week, start_time, end_time, is_active, max_appointments_per_day, appointment_interval, break_start, break_end, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $days = ['SATURDAY', 'SUNDAY', 'MONDAY', 'TUESDAY', 'WEDNESDAY', 'THURSDAY', 'FRIDAY'];

        foreach ($days as $day) {
            $active = isset($_POST["active_$day"]) ? 1 : 0;
            $start = $_POST["start_$day"] ?? '09:00';
            $end = $_POST["end_$day"] ?? '17:00';
            $max_app = (int)($_POST["max_$day"] ?? 20);
            $interval = (int)($_POST["interval_$day"] ?? 15);
            $break_s = !empty($_POST["break_start_$day"]) ? $_POST["break_start_$day"] . ':00' : null;
            $break_e = !empty($_POST["break_end_$day"]) ? $_POST["break_end_$day"] . ':00' : null;
            $stmt_ins->execute([$emp_id, $day, "$start:00", "$end:00", $active, $max_app, $interval, $break_s, $break_e, $_SESSION['user_id']]);
        }

        $pdo->commit();
        $_SESSION['flash_message'] = ['type' => 'success', 'text' => 'تم حفظ ايام و ساعات العمل بنجاح'];
    } catch (Exception $e) {
        $pdo->rollBack();
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'خطأ في الحفظ: ' . $e->getMessage()];
    }
    header("Location: doctor_working_hours.php");
    exit;
}

// Fetch employees (doctors + technicians)
$emp_list = $pdo->prepare("SELECT e.id, e.first_name, e.last_name, e.employee_type, e.employee_number, d.department_name FROM employees e LEFT JOIN departments d ON e.department_id = d.id WHERE e.employee_type IN ('DOCTOR','TECHNICIAN') AND e.employment_status = 'ACTIVE' ORDER BY e.employee_type, e.first_name");
$emp_list->execute();
$employees = $emp_list->fetchAll();

// If doctor/tech, filter to only their own record
if ($is_doctor_or_tech && !$can_edit_all) {
    $employees = array_filter($employees, fn($e) => $e['id'] == $current_employee_id);
}

// Fetch working hours for all employees (batch)
$all_hours = [];
if (!empty($employees)) {
    $ids = array_column($employees, 'id');
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT * FROM doctor_working_hours WHERE doctor_id IN ($placeholders) ORDER BY FIELD(day_of_week, 'SATURDAY','SUNDAY','MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY')");
    $stmt->execute($ids);
    $rows = $stmt->fetchAll();
    foreach ($rows as $r) {
        $all_hours[$r['doctor_id']][$r['day_of_week']] = $r;
    }
}

// Fetch single employee's hours for edit
$edit_emp = null;
$edit_hours = [];
$day_names = ['SATURDAY' => 'السبت', 'SUNDAY' => 'الأحد', 'MONDAY' => 'الإثنين', 'TUESDAY' => 'الثلاثاء', 'WEDNESDAY' => 'الأربعاء', 'THURSDAY' => 'الخميس', 'FRIDAY' => 'الجمعة'];

if ($action === 'edit' && $emp_id) {
    // Permission check for edit page
    if (!$can_edit_all && (!$is_doctor_or_tech || $current_employee_id != $emp_id)) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'ليس لديك صلاحية'];
        header("Location: doctor_working_hours.php");
        exit;
    }
    $stmt = $pdo->prepare("SELECT e.*, d.department_name FROM employees e LEFT JOIN departments d ON e.department_id = d.id WHERE e.id = ?");
    $stmt->execute([$emp_id]);
    $edit_emp = $stmt->fetch();
    if (!$edit_emp || !in_array($edit_emp['employee_type'], ['DOCTOR','TECHNICIAN'])) {
        header("Location: doctor_working_hours.php");
        exit;
    }
    $edit_hours = $all_hours[$emp_id] ?? [];
    // Fill defaults for missing days
    foreach (['SATURDAY','SUNDAY','MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY'] as $d) {
        if (!isset($edit_hours[$d])) {
            $edit_hours[$d] = ['start_time' => '09:00:00', 'end_time' => '17:00:00', 'is_active' => ($d !== 'FRIDAY' ? 1 : 0), 'max_appointments_per_day' => 20, 'appointment_interval' => 15, 'break_start' => null, 'break_end' => null];
        }
    }
}

$type_badge = ['DOCTOR' => 'system-badge info', 'TECHNICIAN' => 'system-badge active'];

include '../../includes/header.php';
?>

<div class="container-fluid px-3" dir="rtl">
    <?php if ($action === 'edit' && $edit_emp): ?>
    <!-- ========== تحرير ساعات العمل ========== -->
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="fas fa-clock me-2"></i>ساعات العمل: <?php echo htmlspecialchars($edit_emp['first_name'] . ' ' . $edit_emp['last_name']); ?></h2>
                <p class="mb-0 small">
                    <span class="<?php echo $type_badge[$edit_emp['employee_type']] ?? 'system-badge disabled'; ?>"><?php echo $edit_emp['employee_type'] === 'DOCTOR' ? 'طبيب' : 'فني'; ?></span>
                    <?php if (!empty($edit_emp['department_name'])): ?>
                    <span class="mx-1">•</span> <?php echo htmlspecialchars($edit_emp['department_name']); ?>
                    <?php endif; ?>
                </p>
            </div>
            <a href="doctor_working_hours.php" class="btn btn-light"><i class="bi bi-arrow-right me-2"></i>العودة</a>
        </div>
    </div>

    <div class="form-card role-card card-item fade-in-up">
        <div class="card-item-header">
            <h6 class="mb-0">تعديل مواعيد العمل</h6>
        </div>
        <div class="card-item-body">
            <form method="POST" action="doctor_working_hours.php?action=save">
                <input type="hidden" name="employee_id" value="<?php echo $edit_emp['id']; ?>">
                <div class="table-responsive">
                    <table class="table table-bordered align-middle">
                        <thead class="table-light">
                            <tr>
                                <th style="width:100px">اليوم</th>
                                <th style="width:70px">مفعل</th>
                                <th style="width:110px">بداية الدوام</th>
                                <th style="width:110px">نهاية الدوام</th>
                                <th style="width:70px">بداية الاستراحة</th>
                                <th style="width:70px">نهاية الاستراحة</th>
                                <th style="width:100px">المواعيد القصوى</th>
                                <th style="width:90px">الفاصل (د)</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach (['SATURDAY','SUNDAY','MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY'] as $d): 
                                $h = $edit_hours[$d]; ?>
                            <tr>
                                <td class="fw-bold"><?php echo $day_names[$d]; ?></td>
                                <td class="text-center">
                                    <input type="checkbox" name="active_<?php echo $d; ?>" value="1" class="form-check-input day-toggle" <?php echo ($h['is_active'] ?? 0) ? 'checked' : ''; ?>>
                                </td>
                                <td><input type="time" name="start_<?php echo $d; ?>" value="<?php echo $h['start_time'] ? date('H:i', strtotime($h['start_time'])) : '09:00'; ?>" class="form-control form-control-sm time-input"></td>
                                <td><input type="time" name="end_<?php echo $d; ?>" value="<?php echo $h['end_time'] ? date('H:i', strtotime($h['end_time'])) : '17:00'; ?>" class="form-control form-control-sm time-input"></td>
                                <td><input type="time" name="break_start_<?php echo $d; ?>" value="<?php echo $h['break_start'] ? date('H:i', strtotime($h['break_start'])) : ''; ?>" class="form-control form-control-sm"></td>
                                <td><input type="time" name="break_end_<?php echo $d; ?>" value="<?php echo $h['break_end'] ? date('H:i', strtotime($h['break_end'])) : ''; ?>" class="form-control form-control-sm"></td>
                                <td><input type="number" name="max_<?php echo $d; ?>" value="<?php echo $h['max_appointments_per_day'] ?? 20; ?>" class="form-control form-control-sm" min="0" max="100"></td>
                                <td><input type="number" name="interval_<?php echo $d; ?>" value="<?php echo $h['appointment_interval'] ?? 15; ?>" class="form-control form-control-sm" min="5" max="120"></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="d-flex gap-2 mt-3">
                    <button type="submit" class="btn btn-primary-custom"><i class="fas fa-save me-2"></i>حفظ ساعات العمل</button>
                    <a href="doctor_working_hours.php" class="btn btn-outline-custom">إلغاء</a>
                </div>
            </form>
        </div>
    </div>

    <?php else: ?>
    <!-- ========== عرض القائمة ========== -->
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="fas fa-clock me-2"></i>ايام و ساعات عمل الأطباء والفنيين</h2>
                <p class="mb-0 small">إدارة الأيام والساعات اليومية للأطباء والفنيين</p>
            </div>
        </div>
    </div>

    <?php if (empty($employees)): ?>
    <div class="empty-state"><i class="fas fa-clock"></i><p>لا يوجد أطباء أو فنيين نشطين</p></div>
    <?php else: ?>
    <div class="role-grid">
        <?php foreach ($employees as $emp):
            $hours = $all_hours[$emp['id']] ?? [];
            $active_days = 0;
            $total_weekly = 0;
            foreach (['SATURDAY','SUNDAY','MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY'] as $d) {
                if (!empty($hours[$d]['is_active'])) {
                    $active_days++;
                    $s = strtotime($hours[$d]['start_time'] ?? '09:00');
                    $e = strtotime($hours[$d]['end_time'] ?? '17:00');
                    $total_weekly += max(0, ($e - $s) / 3600);
                }
            }
            $can_edit_this = $can_edit_all || ($is_doctor_or_tech && $current_employee_id == $emp['id']);
        ?>
        <div class="role-card">
                <div class="role-card-header">
                <div class="role-icon-box"><i class="fas fa-<?php echo $emp['employee_type'] === 'DOCTOR' ? 'user-md' : 'microscope'; ?>"></i></div>
                <div>
                    <div class="role-name-text"><?php echo htmlspecialchars($emp['first_name'] . ' ' . $emp['last_name']); ?></div>
                    <div class="role-key-text"><?php echo htmlspecialchars($emp['employee_number']); ?></div>
                </div>
                <span class="<?php echo $type_badge[$emp['employee_type']] ?? 'system-badge disabled'; ?>"><?php echo $emp['employee_type'] === 'DOCTOR' ? 'طبيب' : 'فني'; ?></span>
            </div>
            <div class="role-card-body">
                <div class="role-desc mb-2">
                    <i class="fas fa-building me-1 text-primary"></i> <?php echo htmlspecialchars($emp['department_name'] ?? '---'); ?>
                </div>
                <div class="role-stats">
                    <div class="role-stat-item"><i class="fas fa-calendar-week me-1 text-primary"></i><?php echo $active_days; ?> أيام/أسبوع</div>
                    <div class="role-stat-item"><i class="fas fa-hourglass-half me-1 text-success"></i><?php echo number_format($total_weekly, 1); ?> س/أسبوع</div>
                </div>
                <?php if (!empty($hours)): ?>
                <div class="mt-2 small">
                    <?php foreach (['SATURDAY','SUNDAY','MONDAY','TUESDAY','WEDNESDAY','THURSDAY','FRIDAY'] as $d): 
                        $h = $hours[$d] ?? null; ?>
                        <?php if ($h && $h['is_active']): ?>
                        <span class="system-badge disabled" title="<?php echo $day_names[$d]; ?>">
                            <?php echo mb_substr($day_names[$d], 0, 1); ?> <?php echo date('H:i', strtotime($h['start_time'])); ?>-<?php echo date('H:i', strtotime($h['end_time'])); ?>
                        </span>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
            <div class="role-actions">
                <?php if ($can_edit_this): ?>
                <a href="doctor_working_hours.php?action=edit&id=<?php echo $emp['id']; ?>" class="action-btn edit-btn" title="تعديل ساعات العمل"><i class="fas fa-edit"></i></a>
                <?php endif; ?>
                <a href="../doctors/doctors.php?action=view&id=<?php echo $emp['id']; ?>" class="action-btn view-btn" title="عرض الموظف"><i class="fas fa-external-link-alt"></i></a>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    document.querySelectorAll('.day-toggle').forEach(function(cb) {
        function toggleRow() {
            const row = cb.closest('tr');
            row.querySelectorAll('.time-input, input[type="number"]').forEach(function(inp) {
                inp.disabled = !cb.checked;
            });
        }
        cb.addEventListener('change', toggleRow);
        toggleRow();
    });
});
</script>

<?php include '../../includes/footer.php'; ?>

