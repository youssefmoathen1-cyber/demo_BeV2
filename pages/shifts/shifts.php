<?php
require_once '../../config/config.php';
require_once '../../includes/helpers.php';

if (session_status() === PHP_SESSION_NONE) session_start();

$action = $_GET['action'] ?? 'list';
$shiftId = $_GET['id'] ?? 0;

// POST handlers
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // التحقق من الصلاحية لكل إجراء
    if ($action === 'add') {
        checkPermission('shifts', 'allow_add');
    } elseif ($action === 'edit' || $action === 'assign_pattern') {
        checkPermission('shifts', 'allow_edit');
    } elseif ($action === 'delete') {
        checkPermission('shifts', 'allow_delete');
    }

    $data = $_POST;

    try {
        if ($action === 'add' || $action === 'edit') {
            $start = $data['start_time'] ?? '08:00';
            $end = $data['end_time'] ?? '16:00';
            $overnight = !empty($data['overnight']) ? 1 : 0;

            // Auto-detect overnight if end_time <= start_time
            if (!$overnight && $end <= $start) $overnight = 1;

            if ($action === 'add') {
                $stmt = $pdo->prepare("INSERT INTO shifts (shift_name, shift_name_ar, start_time, end_time, overnight, color, description, is_active) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$data['shift_name'], $data['shift_name_ar'], $start, $end, $overnight, $data['color'] ?? '#6c757d', $data['description'] ?? '', !empty($data['is_active']) ? 1 : 0]);
                $_SESSION['flash_message'] = ['type' => 'success', 'text' => 'تم إضافة الوردية بنجاح'];
            } else {
                $stmt = $pdo->prepare("UPDATE shifts SET shift_name=?, shift_name_ar=?, start_time=?, end_time=?, overnight=?, color=?, description=?, is_active=? WHERE id=?");
                $stmt->execute([$data['shift_name'], $data['shift_name_ar'], $start, $end, $overnight, $data['color'] ?? '#6c757d', $data['description'] ?? '', !empty($data['is_active']) ? 1 : 0, $shiftId]);
                $_SESSION['flash_message'] = ['type' => 'success', 'text' => 'تم تحديث الوردية بنجاح'];
            }
            header('Location: shifts.php');
            exit;
        }

        if ($action === 'delete' && $shiftId) {
            $stmt = $pdo->prepare("DELETE FROM shifts WHERE id = ?");
            $stmt->execute([$shiftId]);
            $_SESSION['flash_message'] = ['type' => 'success', 'text' => 'تم حذف الوردية'];
            header('Location: shifts.php');
            exit;
        }

        if ($action === 'assign_pattern' && !empty($data['employee_id'])) {
            // Clear existing patterns for this employee
            $pdo->prepare("DELETE FROM employee_shift_patterns WHERE employee_id = ?")->execute([$data['employee_id']]);
            // Insert new patterns
            $days = ['sunday','monday','tuesday','wednesday','thursday','friday','saturday'];
            $insert = $pdo->prepare("INSERT INTO employee_shift_patterns (employee_id, day_of_week, shift_id, effective_from) VALUES (?, ?, ?, ?)");
            foreach ($days as $i => $day) {
                $sid = $data['pattern_' . $day] ?? 0;
                if ($sid > 0) {
                    $insert->execute([$data['employee_id'], $i, $sid, $data['effective_from'] ?? date('Y-m-d')]);
                }
            }
            $_SESSION['flash_message'] = ['type' => 'success', 'text' => 'تم تحديث نمط الورديات'];
            header('Location: shifts.php?action=patterns');
            exit;
        }

        if ($action === 'add_override') {
            $overrideEmpId = (int)($data['employee_id'] ?? 0);
            $overrideDate = $data['override_date'] ?? '';
            $overrideShiftId = (int)($data['shift_id'] ?? 0);
            $overrideReason = $data['reason'] ?? '';
            if (!$overrideEmpId || !$overrideDate || !$overrideShiftId) {
                $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'الرجاء ملء جميع الحقول المطلوبة'];
                header('Location: shifts.php?action=overrides');
                exit;
            }
            $pdo->prepare("INSERT INTO employee_shift_overrides (employee_id, date, shift_id, reason) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE shift_id = VALUES(shift_id), reason = VALUES(reason)")
                ->execute([$overrideEmpId, $overrideDate, $overrideShiftId, $overrideReason]);
            $_SESSION['flash_message'] = ['type' => 'success', 'text' => "تم إضافة التعديل (ID=$overrideEmpId, Date=$overrideDate)"];
            header('Location: shifts.php?action=overrides');
            exit;
        }

        if ($action === 'delete_override') {
            $pdo->prepare("DELETE FROM employee_shift_overrides WHERE id = ?")->execute([$shiftId]);
            $_SESSION['flash_message'] = ['type' => 'success', 'text' => 'تم حذف التعديل'];
            header('Location: shifts.php?action=overrides');
            exit;
        }

        if ($action === 'delete_pattern') {
            $pdo->prepare("DELETE FROM employee_shift_patterns WHERE id = ?")->execute([$shiftId]);
            $_SESSION['flash_message'] = ['type' => 'success', 'text' => 'تم حذف النمط'];
            header('Location: shifts.php?action=patterns');
            exit;
        }
    } catch (Exception $e) {
        $_SESSION['flash_message'] = ['type' => 'error', 'text' => 'خطأ: ' . $e->getMessage()];
        header('Location: shifts.php');
        exit;
    }
}

// Load data
$shifts = $pdo->query("SELECT * FROM shifts ORDER BY start_time, shift_name")->fetchAll(PDO::FETCH_ASSOC);
$employees = $pdo->query("SELECT id, first_name, last_name, employee_type FROM employees WHERE deleted_at IS NULL ORDER BY first_name")->fetchAll(PDO::FETCH_ASSOC);

// Load patterns with employee info
$patterns = $pdo->query("
    SELECT p.*, e.first_name, e.last_name, s.shift_name_ar, s.start_time, s.end_time, s.color, s.overnight
    FROM employee_shift_patterns p
    JOIN employees e ON p.employee_id = e.id
    JOIN shifts s ON p.shift_id = s.id
    WHERE (p.effective_to IS NULL OR p.effective_to >= CURDATE())
    ORDER BY e.first_name, p.day_of_week
")->fetchAll(PDO::FETCH_ASSOC);

// Load overrides
$shiftOverridesSql = "SELECT o.*, e.first_name, e.last_name, s.shift_name_ar, s.color FROM employee_shift_overrides o JOIN employees e ON o.employee_id = e.id JOIN shifts s ON o.shift_id = s.id WHERE o.date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY) ORDER BY o.date DESC, e.first_name";
try {
    $shiftOverridesStmt = $pdo->prepare($shiftOverridesSql);
    $shiftOverridesStmt->execute();
    $shiftOverrides = $shiftOverridesStmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $shiftOverrides = [];
    error_log("Shift overrides query error: " . $e->getMessage());
}

// Load already-assigned pattern employee IDs for the dropdown
$assignedPatternEmployeeIds = array_unique(array_column($patterns, 'employee_id'));

require_once '../../includes/header.php';
?>
<div class="container-fluid" dir="rtl">
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="fas fa-clock me-2"></i>إدارة الورديات</h2>
                <p class="mb-0 small">إدارة أوقات الدوام وأنماط الورديات للموظفين</p>
            </div>
        </div>
    </div>

    <?php if (!empty($_SESSION['flash_message'])): ?>
    <div class="alert alert-<?php echo $_SESSION['flash_message']['type'] === 'error' ? 'danger' : 'success'; ?> alert-dismissible fade show">
        <?php echo htmlspecialchars($_SESSION['flash_message']['text']); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
    <?php unset($_SESSION['flash_message']); endif; ?>

    <!-- Tabs -->
    <ul class="nav nav-tabs mb-4" id="shiftTabs" role="tablist">
        <li class="nav-item"><button class="nav-link <?php echo $action === 'list' || $action === 'add' || $action === 'edit' ? 'active' : ''; ?>" id="shifts-tab" data-bs-toggle="tab" data-bs-target="#shifts-panel" type="button">الورديات</button></li>
        <li class="nav-item"><button class="nav-link <?php echo $action === 'patterns' ? 'active' : ''; ?>" id="patterns-tab" data-bs-toggle="tab" data-bs-target="#patterns-panel" type="button">أنماط الموظفين</button></li>
        <li class="nav-item"><button class="nav-link <?php echo $action === 'overrides' ? 'active' : ''; ?>" id="overrides-tab" data-bs-toggle="tab" data-bs-target="#overrides-panel" type="button">تعديلات يومية <?php if (count($shiftOverrides) > 0): ?><span class="badge bg-warning ms-1"><?php echo count($shiftOverrides); ?></span><?php endif; ?></button></li>
    </ul>

    <div class="tab-content">
        <!-- ============ TAB: الورديات ============ -->
        <div class="tab-pane fade <?php echo $action === 'list' || $action === 'add' || $action === 'edit' ? 'show active' : ''; ?>" id="shifts-panel">
            <div class="form-card role-card card-item mb-4 fade-in-up">
                <div class="card-item-header">
                    <h5 class="mb-0"><i class="fas fa-<?php echo $action === 'edit' ? 'edit' : 'plus-circle'; ?> text-success ms-2"></i><?php echo $action === 'edit' ? 'تعديل' : 'إضافة'; ?> وردية</h5>
                </div>
                <div class="card-item-body">
                    <?php
                    $editShift = null;
                    if ($action === 'edit' && $shiftId) {
                        $stmt = $pdo->prepare("SELECT * FROM shifts WHERE id = ?");
                        $stmt->execute([$shiftId]);
                        $editShift = $stmt->fetch(PDO::FETCH_ASSOC);
                    }
                    ?>
                    <form method="POST" action="shifts.php?action=<?php echo $action === 'edit' ? 'edit&id=' . $shiftId : 'add'; ?>" class="row g-3">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'] ?? ''); ?>">
                        <div class="col-md-3">
                            <label class="form-label">الاسم (إنجليزي)</label>
                            <input type="text" name="shift_name" class="form-control" required value="<?php echo htmlspecialchars($editShift['shift_name'] ?? ''); ?>">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">الاسم (عربي)</label>
                            <input type="text" name="shift_name_ar" class="form-control" required value="<?php echo htmlspecialchars($editShift['shift_name_ar'] ?? ''); ?>">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">وقت البداية</label>
                            <input type="time" name="start_time" class="form-control" required value="<?php echo htmlspecialchars($editShift['start_time'] ?? '08:00'); ?>">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">وقت النهاية</label>
                            <input type="time" name="end_time" class="form-control" required value="<?php echo htmlspecialchars($editShift['end_time'] ?? '16:00'); ?>">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">اللون</label>
                            <input type="color" name="color" class="form-control form-control-color" value="<?php echo htmlspecialchars($editShift['color'] ?? '#6c757d'); ?>">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">وصف</label>
                            <input type="text" name="description" class="form-control" value="<?php echo htmlspecialchars($editShift['description'] ?? ''); ?>">
                        </div>
                        <div class="col-md-2 d-flex align-items-center gap-3">
                            <div class="form-check form-switch mt-4">
                                <input class="form-check-input" type="checkbox" name="overnight" value="1" id="overnight" <?php echo ($editShift['overnight'] ?? 0) ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="overnight">ليلية</label>
                            </div>
                            <div class="form-check form-switch mt-4">
                                <input class="form-check-input" type="checkbox" name="is_active" value="1" id="is_active" <?php echo ($editShift['is_active'] ?? 1) ? 'checked' : ''; ?>>
                                <label class="form-check-label" for="is_active">نشط</label>
                            </div>
                        </div>
                        <div class="col-md-2 d-flex align-items-end gap-2">
                            <button type="submit" class="btn btn-primary-custom"><i class="fas fa-save"></i> حفظ</button>
                            <?php if ($action === 'edit'): ?>
                            <a href="shifts.php" class="btn btn-secondary">إلغاء</a>
                            <?php endif; ?>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Shift cards -->
            <?php if (empty($shifts)): ?>
            <div class="empty-state fade-in-up">
                <i class="fas fa-clock"></i>
                <h4>لا توجد ورديات</h4>
                <p class="text-muted small">أضف وردية جديدة باستخدام النموذج أعلاه.</p>
            </div>
            <?php else: ?>
            <div class="role-grid">
                <?php foreach ($shifts as $s): ?>
                <div class="role-card card-item fade-in-up">
                    <div class="card-item-header" style="border-right: 4px solid <?php echo $s['color'] ?? '#6c757d'; ?>;">
                        <h6 class="mb-0">
                            <span class="badge" style="background: <?php echo $s['color'] ?? '#6c757d'; ?>; color: #fff; padding: 4px 10px;">
                                <?php echo htmlspecialchars($s['shift_name_ar']); ?>
                            </span>
                        </h6>
                        <div class="d-flex gap-1">
                            <a href="shifts.php?action=edit&id=<?php echo $s['id']; ?>" class="action-btn edit-btn card-action"><i class="fas fa-edit"></i></a>
                            <a href="shifts.php?action=delete&id=<?php echo $s['id']; ?>" class="action-btn delete-btn card-action" onclick="return confirm('حذف الوردية؟')"><i class="fas fa-trash"></i></a>
                        </div>
                    </div>
                    <div class="card-item-body">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="text-muted"><?php echo htmlspecialchars($s['shift_name']); ?></span>
                            <span class="badge bg-<?php echo $s['is_active'] ? 'success' : 'secondary'; ?>"><?php echo $s['is_active'] ? 'نشط' : 'غير نشط'; ?></span>
                        </div>
                        <div class="d-flex align-items-center gap-3">
                            <span><i class="fas fa-sun"></i> <?php echo $s['start_time']; ?></span>
                            <span><i class="fas fa-arrow-left"></i></span>
                            <span><i class="fas fa-moon<?php echo $s['overnight'] ? '' : ''; ?>"></i> <?php echo $s['end_time']; ?></span>
                            <?php if ($s['overnight']): ?>
                            <span class="badge bg-dark">+1</span>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($s['description'])): ?>
                        <small class="text-muted d-block mt-2"><?php echo htmlspecialchars($s['description']); ?></small>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>

        <!-- ============ TAB: أنماط الموظفين ============ -->
        <div class="tab-pane fade <?php echo $action === 'patterns' ? 'show active' : ''; ?>" id="patterns-panel">
            <div class="form-card role-card card-item mb-4 fade-in-up">
                <div class="card-item-header">
                    <h5 class="mb-0"><i class="fas fa-calendar-alt text-info ms-2"></i>تحديد نمط الورديات الأسبوعي</h5>
                </div>
                <div class="card-item-body">
                    <?php
                    $selectedEmp = $_GET['emp_id'] ?? 0;
                    $empPatterns = [];
                    if ($selectedEmp) {
                        $stmt = $pdo->prepare("SELECT * FROM employee_shift_patterns WHERE employee_id = ? AND (effective_to IS NULL OR effective_to >= CURDATE())");
                        $stmt->execute([$selectedEmp]);
                        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
                            $empPatterns[$p['day_of_week']] = $p;
                        }
                    }
                    ?>
                    <form method="POST" action="shifts.php?action=assign_pattern" class="row g-3">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'] ?? ''); ?>">
                        <div class="col-md-3">
                            <label class="form-label">الموظف</label>
                            <select name="employee_id" class="form-select" onchange="window.location='shifts.php?action=patterns&emp_id='+this.value" required>
                                <option value="">-- اختر موظف --</option>
                                <?php foreach ($employees as $e): ?>
                                <option value="<?php echo $e['id']; ?>" <?php echo $selectedEmp == $e['id'] ? 'selected' : ''; ?>>
                                    <?php echo htmlspecialchars($e['first_name'] . ' ' . $e['last_name']); ?>
                                </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">تاريخ السريان</label>
                            <input type="date" name="effective_from" class="form-control" value="<?php echo date('Y-m-d'); ?>">
                        </div>
                        <?php if ($selectedEmp): ?>
                        <div class="col-12">
                            <div class="row">
                                <?php
                                $dayNames = ['الأحد', 'الإثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];
                                foreach ($dayNames as $i => $dayName):
                                    $patternVal = $empPatterns[$i]['shift_id'] ?? 0;
                                ?>
                                <div class="col-md-3 mb-3">
                                    <label class="form-label"><?php echo $dayName; ?></label>
                                    <select name="pattern_<?php echo ['sunday','monday','tuesday','wednesday','thursday','friday','saturday'][$i]; ?>" class="form-select">
                                        <option value="0">-- إجازة --</option>
                                        <?php foreach ($shifts as $s): ?>
                                        <option value="<?php echo $s['id']; ?>" <?php echo $patternVal == $s['id'] ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($s['shift_name_ar']) . ' (' . $s['start_time'] . ' - ' . $s['end_time'] . ')'; ?>
                                        </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                        <div class="col-12">
                            <button type="submit" class="btn btn-primary-custom"><i class="fas fa-save"></i> حفظ النمط</button>
                        </div>
                        <?php endif; ?>
                    </form>
                </div>
            </div>

            <!-- Existing patterns table -->
            <div class="form-card role-card card-item fade-in-up">
                <div class="card-item-header">
                    <h5 class="mb-0"><i class="fas fa-list ms-2"></i>الأنماط الحالية</h5>
                </div>
                <div class="card-item-body p-0">
                    <div class="table-responsive">
                        <table class="table table-dark table-hover mb-0">
                            <thead>
                                <tr>
                                    <th>الموظف</th>
                                    <th>اليوم</th>
                                    <th>الوردية</th>
                                    <th>الوقت</th>
                                    <th>من</th>
                                    <th>إلى</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($patterns)): ?>
                                <tr><td colspan="7" class="text-center text-muted py-4">لا توجد أنماط محددة</td></tr>
                                <?php else: ?>
                                <?php
                                $dayNamesAr = ['الأحد', 'الإثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];
                                foreach ($patterns as $p):
                                ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($p['first_name'] . ' ' . $p['last_name']); ?></td>
                                    <td><?php echo $dayNamesAr[$p['day_of_week']] ?? $p['day_of_week']; ?></td>
                                    <td><span class="badge" style="background:<?php echo $p['color']; ?>; color:#fff"><?php echo htmlspecialchars($p['shift_name_ar']); ?></span></td>
                                    <td><?php echo $p['start_time']; ?> - <?php echo $p['end_time']; ?></td>
                                    <td><?php echo $p['effective_from']; ?></td>
                                    <td><?php echo $p['effective_to'] ?? 'مستمر'; ?></td>
                                    <td>
                                        <form method="POST" action="shifts.php?action=delete_pattern&id=<?php echo $p['id']; ?>" style="display:inline" onsubmit="return confirm('حذف النمط؟')">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'] ?? ''); ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fas fa-trash"></i></button>
                                        </form>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- ============ TAB: تعديلات يومية ============ -->
        <div class="tab-pane fade <?php echo $action === 'overrides' ? 'show active' : ''; ?>" id="overrides-panel">
            <div class="form-card role-card card-item mb-4 fade-in-up">
                <div class="card-item-header">
                    <h5 class="mb-0"><i class="fas fa-calendar-day text-warning ms-2"></i>إضافة تعديل يومي</h5>
                </div>
                <div class="card-item-body">
                    <form method="POST" action="shifts.php?action=add_override" class="row g-3">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'] ?? ''); ?>">
                        <div class="col-md-3">
                            <label class="form-label">الموظف</label>
                            <select name="employee_id" class="form-select" required>
                                <option value="">-- اختر --</option>
                                <?php foreach ($employees as $e): ?>
                                <option value="<?php echo $e['id']; ?>"><?php echo htmlspecialchars($e['first_name'] . ' ' . $e['last_name']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">التاريخ</label>
                            <input type="date" name="override_date" class="form-control" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">الوردية</label>
                            <select name="shift_id" class="form-select" required>
                                <option value="">-- اختر --</option>
                                <?php foreach ($shifts as $s): ?>
                                <option value="<?php echo $s['id']; ?>"><?php echo htmlspecialchars($s['shift_name_ar']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">السبب</label>
                            <input type="text" name="reason" class="form-control" placeholder="تبديل مع زميل...">
                        </div>
                        <div class="col-md-1 d-flex align-items-end">
                            <button type="submit" class="btn btn-primary-custom w-100"><i class="fas fa-plus"></i></button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Current overrides -->
            <div class="form-card role-card card-item fade-in-up">
                <div class="card-item-header">
                    <h5 class="mb-0"><i class="fas fa-list ms-2"></i>التعديلات اليومية (آخر 30 يوم) <small class="text-muted ms-2">(<?php echo count($shiftOverrides); ?> سجل)</small></h5>
                </div>
                <div class="card-item-body p-0">
                    <div class="table-responsive">
                        <table class="table table-dark table-hover mb-0">
                            <thead>
                                <tr>
                                    <th>الموظف</th>
                                    <th>التاريخ</th>
                                    <th>الوردية</th>
                                    <th>السبب</th>
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($shiftOverrides)): ?>
                                <tr><td colspan="5" class="text-center text-muted py-4">لا توجد تعديلات</td></tr>
                                <?php else: ?>
                                <?php foreach ($shiftOverrides as $o): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($o['first_name'] . ' ' . $o['last_name']); ?></td>
                                    <td><?php echo $o['date']; ?></td>
                                    <td><span class="badge" style="background:<?php echo $o['color']; ?>; color:#fff"><?php echo htmlspecialchars($o['shift_name_ar']); ?></span></td>
                                    <td><?php echo htmlspecialchars($o['reason'] ?? '-'); ?></td>
                                    <td>
                                        <form method="POST" action="shifts.php?action=delete_override&id=<?php echo $o['id']; ?>" style="display:inline" onsubmit="return confirm('حذف التعديل؟')">
                                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'] ?? ''); ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fas fa-trash"></i></button>
                                        </form>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
$(document).ready(function() {
    // Auto-detect overnight when end_time <= start_time
    $('input[name="start_time"], input[name="end_time"]').on('change', function() {
        var start = $('input[name="start_time"]').val();
        var end = $('input[name="end_time"]').val();
        if (start && end && end <= start) {
            $('#overnight').prop('checked', true);
        }
    });
});
</script>

<?php require_once '../../includes/footer.php'; ?>
