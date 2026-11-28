<?php
require_once '../../config/config.php';
require_once '../../includes/helpers.php';

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (!canView('attendance_devices')) {
    showMessage('error', 'ليس لديك صلاحية');
    redirect('index.php');
}

global $pdo;
$stmt = $pdo->query("SELECT d.*, (SELECT COUNT(*) FROM attendance a JOIN employees e ON a.employee_id = e.id WHERE e.device_id = d.id AND a.work_date = CURDATE()) as today_count FROM devices d ORDER BY d.id");
$devices = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get employees with device_user_id
$empStmt = $pdo->query("SELECT id, first_name, last_name, employee_type, device_user_id, device_id FROM employees WHERE device_user_id IS NOT NULL AND device_user_id != '' AND deleted_at IS NULL ORDER BY device_user_id");
$mappedEmps = $empStmt->fetchAll(PDO::FETCH_ASSOC);

$empUnmapped = $pdo->query("SELECT id, first_name, last_name, employee_type FROM employees WHERE (device_user_id IS NULL OR device_user_id = '') AND deleted_at IS NULL ORDER BY first_name")->fetchAll(PDO::FETCH_ASSOC);

// Get recent attendance from devices (today)
$todayAtt = $pdo->prepare("SELECT a.*, e.first_name, e.last_name, e.employee_type FROM attendance a JOIN employees e ON a.employee_id = e.id WHERE a.work_date = CURDATE() AND e.device_user_id IS NOT NULL AND e.device_user_id != '' ORDER BY a.check_in DESC LIMIT 50");
$todayAtt->execute();
$todayRecords = $todayAtt->fetchAll(PDO::FETCH_ASSOC);

require_once '../../includes/header.php';
?>

<div class="container-fluid" dir="rtl">
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="fas fa-fingerprint me-2"></i>إدارة أجهزة البصمة</h2>
                <p class="mb-0 small">إدارة أجهزة البصمة وربطها بالموظفين ومتابعة التسجيلات</p>
            </div>
            <?php if (hasPermission('attendance_devices', 'allow_add')): ?>
            <a href="#devices" class="btn btn-light" onclick="document.querySelector('#devices-tab').click(); setTimeout(function(){ document.querySelector('#devices input[name=device_name]').focus(); }, 300);"><i class="fas fa-plus me-2"></i>إضافة جهاز</a>
            <?php endif; ?>
        </div>
    </div>

    <!-- Tab Navigation -->
    <ul class="nav nav-tabs mb-4" id="deviceTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active" id="devices-tab" data-bs-toggle="tab" data-bs-target="#devices" type="button" role="tab">📋 الأجهزة</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="device-users-tab" data-bs-toggle="tab" data-bs-target="#device-users" type="button" role="tab">👤 مستخدمي الجهاز</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="mapping-tab" data-bs-toggle="tab" data-bs-target="#mapping" type="button" role="tab">🔗 الربط مع الموظفين</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="today-tab" data-bs-toggle="tab" data-bs-target="#today" type="button" role="tab">🕐 تسجيلات اليوم</button>
        </li>
    </ul>

    <div class="tab-content" id="deviceTabsContent">

        <!-- ====== TAB 1: الأجهزة ====== -->
        <div class="tab-pane fade show active" id="devices" role="tabpanel">
            <!-- إضافة جهاز -->
            <div class="form-card role-card card-item mb-4 fade-in-up">
                <div class="card-item-header">
                    <h5 class="mb-0"><i class="fas fa-plus-circle text-success me-2"></i>إضافة جهاز بصمة</h5>
                </div>
                <div class="card-item-body">
                    <form method="post" action="employees.php?action=add_device" class="row g-3">
                        <div class="col-md-3">
                            <label class="form-label">اسم الجهاز</label>
                            <input type="text" name="device_name" class="form-control" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label">IP Address</label>
                            <input type="text" name="device_ip" class="form-control" dir="ltr" required placeholder="10.50.89.221">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">Port</label>
                            <input type="number" name="device_port" class="form-control" dir="ltr" value="4370">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">الموقع</label>
                            <input type="text" name="location" class="form-control" placeholder="المدخل الرئيسي">
                        </div>
                        <div class="col-md-2 d-flex align-items-end">
                            <button type="submit" class="btn btn-primary-custom w-100"><i class="fas fa-plus"></i> إضافة</button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- الأجهزة -->
            <?php if (empty($devices)): ?>
            <div class="empty-state fade-in-up">
                <i class="fas fa-fingerprint"></i>
                <h4>لا توجد أجهزة</h4>
                <p class="text-muted small">لم يتم إضافة أي أجهزة بصمة بعد.</p>
            </div>
            <?php else: ?>
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h5 class="fw-bold mb-0"><i class="fas fa-list ms-2"></i>الأجهزة المسجلة</h5>
                <button class="btn btn-sm btn-primary-custom" onclick="syncAllDevices()"><i class="fas fa-sync"></i> مزامنة الكل</button>
            </div>
            <div class="role-grid">
                <?php $loopIdx = 0; foreach ($devices as $d): $loopIdx++; ?>
                <div class="role-card fade-in-up" style="animation-delay:<?php echo $loopIdx*0.04; ?>s">
                    <div class="role-card-header">
                        <div class="d-flex align-items-center gap-3">
                            <div class="role-icon-box"><i class="fas fa-fingerprint"></i></div>
                            <div>
                                <div class="role-name-text"><?php echo htmlspecialchars($d['device_name']); ?></div>
                                <div class="role-key-text"><?php echo htmlspecialchars($d['device_ip']); ?>:<?php echo $d['device_port']; ?></div>
                            </div>
                        </div>
                        <span class="badge bg-<?php echo $d['status'] === 'active' ? 'success' : ($d['status'] === 'inactive' ? 'secondary' : 'warning'); ?> rounded-pill">
                            <?php echo $d['status'] === 'active' ? 'نشط' : ($d['status'] === 'inactive' ? 'غير نشط' : 'صيانة'); ?>
                        </span>
                    </div>
                    <div class="role-card-body">
                        <div class="role-desc">الموقع: <?php echo htmlspecialchars($d['location'] ?? 'غير محدد'); ?></div>
                        <div class="role-stats">
                            <span class="role-stat-item"><i class="fas fa-network-wired"></i> <?php echo htmlspecialchars($d['device_ip']); ?>:<?php echo $d['device_port']; ?></span>
                            <span class="role-stat-item" id="today-count-<?php echo $d['id']; ?>"><i class="fas fa-users"></i> اليوم: <?php echo $d['today_count']; ?></span>
                            <span class="role-stat-item" id="last-sync-<?php echo $d['id']; ?>"><i class="fas fa-clock"></i> <?php echo $d['last_sync'] ? date('Y-m-d H:i', strtotime($d['last_sync'])) : '---'; ?></span>
                        </div>
                    </div>
                    <div class="role-actions">
                        <button class="action-btn test-btn" data-id="<?php echo $d['id']; ?>" onclick="testDevice(<?php echo $d['id']; ?>)"><i class="fas fa-plug"></i><span>اختبار</span></button>
                        <button class="action-btn edit-btn sync-btn" data-id="<?php echo $d['id']; ?>" onclick="syncDevice(<?php echo $d['id']; ?>)"><i class="fas fa-sync"></i><span>مزامنة</span></button>
                        <button class="action-btn view-btn users-btn" data-id="<?php echo $d['id']; ?>" onclick="loadDeviceUsers(<?php echo $d['id']; ?>)"><i class="fas fa-users"></i><span>المستخدمين</span></button>
                        <div class="dropdown" style="flex:1">
                            <button class="action-btn" style="width:100%" type="button" data-bs-toggle="dropdown"><i class="fas fa-tools"></i><span>صيانة</span></button>
                            <ul class="dropdown-menu">
                                <li><a class="dropdown-item" href="#" onclick="event.preventDefault();backupDevice(<?php echo $d['id']; ?>)"><i class="fas fa-database"></i> نسخ احتياطي</a></li>
                                <li><a class="dropdown-item" href="#" onclick="event.preventDefault();document.getElementById('restore-input-<?php echo $d['id']; ?>').click()"><i class="fas fa-upload"></i> استعادة نسخة</a></li>
                                <li><hr class="dropdown-divider"></li>
                                <li><a class="dropdown-item text-danger" href="#" onclick="event.preventDefault();showClearModal(<?php echo $d['id']; ?>)"><i class="fas fa-trash"></i> مسح البيانات</a></li>
                                <li><hr class="dropdown-divider"></li>
                                <li><a class="dropdown-item text-danger" href="#" onclick="event.preventDefault();showFactoryResetModal(<?php echo $d['id']; ?>)"><i class="fas fa-undo"></i> إعادة ضبط المصنع</a></li>
                            </ul>
                        </div>
                        <input type="file" id="restore-input-<?php echo $d['id']; ?>" accept=".json" style="display:none" onchange="restoreDeviceFileSelected(<?php echo $d['id']; ?>, this)">
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <div id="sync-result" class="mt-3"></div>
            <?php endif; ?>
        </div>

        <!-- ====== TAB 2: مستخدمي الجهاز ====== -->
        <div class="tab-pane fade" id="device-users" role="tabpanel">
            <div class="form-card role-card card-item fade-in-up">
                <div class="card-item-header">
                    <h5 class="mb-0"><i class="fas fa-users ms-2"></i>المستخدمين المسجلين على جهاز البصمة</h5>
                </div>
                <div class="card-item-body">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                        <div class="d-flex gap-2 align-items-center">
                            <input type="hidden" id="device-users-current-id">
                            <select id="device-select-users" class="form-select form-select-sm d-inline-block w-auto" onchange="loadDeviceUsers(this.value)" style="min-width:180px;">
                                <option value="">-- اختر جهاز --</option>
                                <?php foreach ($devices as $d): ?>
                                    <option value="<?php echo $d['id']; ?>"><?php echo htmlspecialchars($d['device_name'] . ' (' . $d['device_ip'] . ')'); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button class="btn btn-sm btn-primary-custom" onclick="const s=document.getElementById('device-select-users'); loadDeviceUsers(s.value)"><i class="fas fa-sync"></i> تحميل</button>
                            <button class="btn btn-sm btn-primary-custom" onclick="openAddUserModal()"><i class="fas fa-plus"></i> إضافة مستخدم</button>
                        </div>
                    </div>
                    <div id="device-users-container">
                        <p class="text-muted text-center my-5">اختر جهازاً من القائمة أعلاه لعرض المستخدمين المسجلين عليه</p>
                    </div>
                </div>
            </div>
        </div>

        <!-- ====== TAB 3: الربط مع الموظفين ====== -->
        <div class="tab-pane fade" id="mapping" role="tabpanel">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h5 class="fw-bold mb-0"><i class="fas fa-link ms-2"></i>الموظفين المرتبطين بجهاز البصمة</h5>
                <span class="badge bg-primary rounded-pill"><?php echo count($mappedEmps); ?> موظف</span>
            </div>
            <?php if (empty($mappedEmps)): ?>
            <div class="empty-state fade-in-up">
                <i class="fas fa-users-slash"></i>
                <h4>لا يوجد موظفين مرتبطين</h4>
                <p class="text-muted small">استخدم تبويبة "مستخدمي الجهاز" لربطهم</p>
            </div>
            <?php else: ?>
            <div class="role-grid">
                <?php foreach ($mappedEmps as $e): ?>
                <div class="role-card fade-in-up">
                    <div class="role-card-header">
                        <div class="d-flex align-items-center gap-3">
                            <div class="role-icon-box"><i class="fas fa-user-tie"></i></div>
                            <div>
                                <div class="role-name-text"><?php echo htmlspecialchars($e['first_name'] . ' ' . $e['last_name']); ?></div>
                                <div class="role-key-text"><i class="fas fa-id-card ms-1"></i><?php echo htmlspecialchars($e['device_user_id']); ?></div>
                            </div>
                        </div>
                    </div>
                    <div class="role-card-body">
                        <div class="role-desc">النوع: <?php echo htmlspecialchars($e['employee_type']); ?></div>
                        <div class="role-stats">
                            <span class="role-stat-item"><i class="fas fa-microchip"></i> رقم الجهاز: <?php echo $e['device_id'] ?? '---'; ?></span>
                        </div>
                    </div>
                    <div class="role-actions">
                        <a href="employees.php?action=view&id=<?php echo $e['id']; ?>" class="action-btn view-btn"><i class="fas fa-eye"></i><span>عرض</span></a>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <!-- الموظفين غير المرتبطين -->
            <?php if (!empty($empUnmapped)): ?>
            <div class="form-card role-card card-item mt-4 fade-in-up">
                <div class="card-item-header">
                    <h5 class="mb-0"><i class="fas fa-exclamation-triangle text-warning ms-2"></i>موظفين غير مرتبطين بجهاز البصمة</h5>
                </div>
                <div class="card-item-body">
                    <div>
                        <?php foreach ($empUnmapped as $e): ?>
                        <a href="employees.php?action=edit&id=<?php echo $e['id']; ?>" class="btn btn-sm btn-outline-custom m-1">
                            <i class="fas fa-user"></i> <?php echo htmlspecialchars($e['first_name'] . ' ' . $e['last_name']); ?>
                        </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <!-- ====== TAB 4: تسجيلات اليوم ====== -->
        <div class="tab-pane fade" id="today" role="tabpanel">
            <?php if (empty($todayRecords)): ?>
            <div class="empty-state fade-in-up">
                <i class="fas fa-clock"></i>
                <h4>لا توجد تسجيلات اليوم</h4>
                <p class="text-muted small">لم يتم تسجيل أي حضور اليوم من جهاز البصمة</p>
            </div>
            <?php else: ?>
            <div class="d-flex justify-content-between align-items-center mb-3">
                <h5 class="fw-bold mb-0"><i class="fas fa-clock ms-2"></i>تسجيلات اليوم</h5>
                <span class="badge bg-primary rounded-pill"><?php echo count($todayRecords); ?> تسجيل</span>
            </div>
            <div class="role-grid">
                <?php $loopIdx = 0; foreach ($todayRecords as $r): $loopIdx++; ?>
                <?php
                $statusMap = ['present' => 'حاضر', 'absent' => 'غائب', 'late' => 'متأخر', 'early_leave' => 'خروج مبكر', 'half_day' => 'نصف يوم'];
                $statusBadgeMap = ['present' => 'success', 'absent' => 'danger', 'late' => 'warning', 'early_leave' => 'info', 'half_day' => 'secondary'];
                $statusIconMap = ['present' => 'fa-check-circle', 'absent' => 'fa-times-circle', 'late' => 'fa-exclamation-triangle', 'early_leave' => 'fa-walking', 'half_day' => 'fa-sun'];
                ?>
                <div class="role-card fade-in-up" style="animation-delay:<?php echo $loopIdx*0.04; ?>s">
                    <div class="role-card-header">
                        <div class="d-flex align-items-center gap-3">
                            <div class="role-icon-box"><i class="fas <?php echo $statusIconMap[$r['status']] ?? 'fa-clock'; ?>"></i></div>
                            <div>
                                <div class="role-name-text"><?php echo htmlspecialchars($r['first_name'] . ' ' . $r['last_name']); ?></div>
                                <div class="role-key-text"><?php echo $r['work_date']; ?></div>
                            </div>
                        </div>
                        <span class="badge bg-<?php echo $statusBadgeMap[$r['status']] ?? 'secondary'; ?> rounded-pill"><?php echo $statusMap[$r['status']] ?? $r['status']; ?></span>
                    </div>
                    <div class="role-card-body">
                        <div class="role-desc">النوع: <?php echo htmlspecialchars($r['employee_type']); ?></div>
                        <div class="role-stats">
                            <span class="role-stat-item"><i class="fas fa-sign-in-alt"></i> دخول: <?php echo $r['check_in'] ? date('H:i:s', strtotime($r['check_in'])) : '---'; ?></span>
                            <span class="role-stat-item"><i class="fas fa-sign-out-alt"></i> خروج: <?php echo $r['check_out'] ? date('H:i:s', strtotime($r['check_out'])) : '⏳'; ?></span>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>

    </div><!-- tab-content -->
</div>

<div class="modal fade" id="linkModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">🔗 ربط مستخدم الجهاز بموظف</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <p>رقم المستخدم في الجهاز: <strong id="link-uid"></strong></p>
                <p>الاسم في الجهاز: <strong id="link-device-name"></strong></p>
                <hr>
                <div class="mb-3">
                    <label class="form-label">اختر الموظف:</label>
                    <select id="link-employee" class="form-select"></select>
                </div>
                <div id="link-result" class="alert d-none"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                <button type="button" class="btn btn-primary" onclick="confirmLink()">💾 حفظ الربط</button>
            </div>
        </div>
    </div>
</div>

<!-- Add/Edit User Modal -->
<div class="modal fade" id="userModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="userModalTitle">➕ إضافة مستخدم</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="user-modal-action" value="add">
                <input type="hidden" id="user-modal-uid" value="">
                <div class="mb-3">
                    <label class="form-label">رقم المستخدم في الجهاز (UID)</label>
                    <input type="number" id="user-modal-uid-input" class="form-control" dir="ltr" min="1" required>
                </div>
                <div class="mb-3">
                    <label class="form-label">الاسم</label>
                    <input type="text" id="user-modal-name" class="form-control" placeholder="الاسم على الجهاز">
                </div>
                <div class="mb-3">
                    <label class="form-label">كلمة المرور</label>
                    <input type="text" id="user-modal-password" class="form-control" dir="ltr" placeholder="اختياري">
                </div>
                <div class="mb-3">
                    <label class="form-label">الصلاحية</label>
                    <select id="user-modal-privilege" class="form-select">
                        <option value="0">مستخدم عادي</option>
                        <option value="2">مسجل</option>
                        <option value="14">مدير</option>
                    </select>
                </div>
                <div id="user-modal-result" class="alert d-none"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                <button type="button" class="btn btn-primary" onclick="saveDeviceUser()">💾 حفظ</button>
            </div>
        </div>
    </div>
</div>

<script>
let csrf = window.csrfToken || '<?php echo $_SESSION['csrf_token'] ?? ''; ?>';
const allEmployees = <?php
    $allEmps = $pdo->query("SELECT id, first_name, last_name FROM employees WHERE deleted_at IS NULL ORDER BY first_name")->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode($allEmps);
?>;

function syncDevice(id) {
    const btn = document.querySelector(`.sync-btn[data-id="${id}"]`);
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> جاري...';
    document.getElementById('sync-result').innerHTML = '';

    fetch('ajax/sync_device.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'device_id=' + id + '&csrf_token=' + csrf
    })
    .then(r => r.json())
    .then(data => {
        document.getElementById('sync-result').innerHTML =
            '<div class="alert alert-' + (data.success ? 'success' : 'danger') + ' mb-0">' +
            (data.success ? '✅ ' + data.message + ' (' + data.count + ' تسجيل جديد)' : '❌ ' + data.message) +
            '</div>';
        if (data.success) {
            document.getElementById('last-sync-' + id).textContent = '<?php echo date('Y-m-d H:i'); ?>';
            setTimeout(() => location.reload(), 1500);
        }
    })
    .catch(e => {
        document.getElementById('sync-result').innerHTML = '<div class="alert alert-danger mb-0">❌ خطأ في الاتصال</div>';
    })
    .finally(() => {
        btn.disabled = false;
        btn.innerHTML = '🔄 مزامنة';
    });
}

function testDevice(id) {
    const btn = document.querySelector(`.test-btn[data-id="${id}"]`);
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';
    document.getElementById('sync-result').innerHTML = '';

    fetch('ajax/sync_device.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'device_id=' + id + '&csrf_token=' + csrf
    })
    .then(r => r.json())
    .then(data => {
        const cls = data.success ? 'success' : 'warning';
        document.getElementById('sync-result').innerHTML =
            '<div class="alert alert-' + cls + ' mb-0">' +
            '📡 ' + (data.success ? '✅ ' + data.message : data.message) +
            '</div>';
    })
    .catch(() => {
        document.getElementById('sync-result').innerHTML = '<div class="alert alert-danger mb-0">❌ تعذر الاتصال بالجهاز</div>';
    })
    .finally(() => {
        btn.disabled = false;
        btn.innerHTML = '📡 اختبار';
    });
}

function syncAllDevices() {
    if (!confirm('مزامنة جميع الأجهزة؟')) return;
    document.querySelectorAll('.sync-btn').forEach(btn => {
        syncDevice(btn.dataset.id);
    });
}

// ====== Maintenance: Backup / Restore / Clear ======
function backupDevice(deviceId) {
    const resultEl = document.getElementById('sync-result');
    resultEl.innerHTML = '<div class="alert alert-info">💾 جاري عمل نسخة احتياطية...</div>';

    fetch('ajax/device_maintenance.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'device_id=' + deviceId + '&action=backup&csrf_token=' + csrf
    })
    .then(async r => {
        const text = await r.text();
        try { return JSON.parse(text); }
        catch (e) { throw new Error('استجابة غير متوقعة: ' + text.substring(0, 150)); }
    })
    .then(data => {
        if (data.success) {
            resultEl.innerHTML = '<div class="alert alert-success">✅ ' + data.message +
                ' (' + data.users + ' مستخدم، ' + data.attendance_count + ' تسجيل حضور)' +
                '<br><a href="' + data.filepath + '" class="btn btn-sm btn-primary mt-2" download>📥 تحميل الملف</a></div>';
        } else {
            resultEl.innerHTML = '<div class="alert alert-danger">❌ ' + data.message + '</div>';
        }
    })
    .catch(e => {
        resultEl.innerHTML = '<div class="alert alert-danger">❌ ' + e.message + '</div>';
    });
}

function restoreDeviceFileSelected(deviceId, fileInput) {
    const file = fileInput.files[0];
    if (!file) return;

    Swal.fire({
        title: '📂 استعادة البيانات',
        html: '<p>اختر نوع البيانات التي تريد استعادتها إلى جهاز البصمة:</p>' +
              '<div class="text-end">' +
              '<div class="form-check mb-2">' +
              '<input class="form-check-input" type="radio" name="restoreType" id="rtUsers" value="users" checked>' +
              '<label class="form-check-label me-2" for="rtUsers">👤 المستخدمين فقط</label></div>' +
              '<div class="form-check mb-2">' +
              '<input class="form-check-input" type="radio" name="restoreType" id="rtAll" value="all">' +
              '<label class="form-check-label me-2" for="rtAll">📦 كل البيانات (المستخدمين + سجلات الحضور)</label></div>' +
              '<p class="text-muted small mt-3">ملاحظة: لا يمكن كتابة سجلات الحضور إلى جهاز البصمة. سيتم استعادة المستخدمين فقط.</p>' +
              '</div>',
        icon: 'question',
        showCancelButton: true,
        confirmButtonText: '✅ استعادة',
        cancelButtonText: '❌ إلغاء',
        preConfirm: () => {
            const rt = document.querySelector('input[name="restoreType"]:checked');
            return rt ? rt.value : 'users';
        }
    }).then(result => {
        if (!result.isConfirmed) {
            fileInput.value = '';
            return;
        }

        const restoreType = result.value;
        const resultEl = document.getElementById('sync-result');
        resultEl.innerHTML = '<div class="alert alert-info">📂 جاري استعادة البيانات...</div>';

        const formData = new FormData();
        formData.append('device_id', deviceId);
        formData.append('action', 'restore');
        formData.append('restore_type', restoreType);
        formData.append('backup_file', file);
        formData.append('csrf_token', csrf);

        fetch('ajax/device_maintenance.php', {
            method: 'POST',
            body: formData
        })
        .then(async r => {
            const text = await r.text();
            try { return JSON.parse(text); }
            catch (e) { throw new Error('استجابة غير متوقعة: ' + text.substring(0, 150)); }
        })
        .then(data => {
            if (data.success) {
                resultEl.innerHTML = '<div class="alert alert-success">✅ ' + data.message + '</div>';
            } else {
                resultEl.innerHTML = '<div class="alert alert-danger">❌ ' + data.message + '</div>';
            }
        })
        .catch(e => {
            resultEl.innerHTML = '<div class="alert alert-danger">❌ ' + e.message + '</div>';
        })
        .finally(() => {
            fileInput.value = '';
        });
    });
}

function showClearModal(deviceId) {
    Swal.fire({
        title: '🗑️ مسح البيانات',
        html: '<p>اختر نوع البيانات التي تريد مسحها من جهاز البصمة:</p>' +
              '<div class="text-end">' +
              '<div class="form-check mb-2">' +
              '<input class="form-check-input" type="radio" name="clearType" id="ctAttendance" value="attendance" checked>' +
              '<label class="form-check-label me-2" for="ctAttendance">🕐 سجلات الحضور فقط</label></div>' +
              '<div class="form-check mb-2">' +
              '<input class="form-check-input" type="radio" name="clearType" id="ctAll" value="all">' +
              '<label class="form-check-label me-2" for="ctAll">👤 الأسماء مع سجلات الحضور</label></div>' +
              '</div>',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: '🗑️ مسح',
        confirmButtonColor: '#dc3545',
        cancelButtonText: '❌ إلغاء',
        preConfirm: () => {
            const ct = document.querySelector('input[name="clearType"]:checked');
            return ct ? ct.value : 'attendance';
        }
    }).then(result => {
        if (!result.isConfirmed) return;
        const clearType = result.value;
        const label = clearType === 'attendance' ? 'سجلات الحضور' : 'جميع البيانات';
        Swal.fire({
            title: '⚠️ تأكيد المسح',
            text: 'هل أنت متأكد من مسح ' + label + ' من جهاز البصمة؟\nلن تتأثر بيانات الموظفين في قاعدة البيانات.',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: '🗑️ نعم، قم بالمسح',
            confirmButtonColor: '#dc3545',
            cancelButtonText: '❌ إلغاء'
        }).then(confirm => {
            if (!confirm.isConfirmed) return;

            const resultEl = document.getElementById('sync-result');
            resultEl.innerHTML = '<div class="alert alert-warning">🗑️ جاري مسح البيانات...</div>';

            fetch('ajax/device_maintenance.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                body: 'device_id=' + deviceId + '&action=clear&clear_type=' + clearType + '&csrf_token=' + csrf
            })
            .then(async r => {
                const text = await r.text();
                try { return JSON.parse(text); }
                catch (e) { throw new Error('استجابة غير متوقعة: ' + text.substring(0, 150)); }
            })
            .then(data => {
                if (data.success) {
                    resultEl.innerHTML = '<div class="alert alert-success">✅ ' + data.message + '</div>';
                } else {
                    resultEl.innerHTML = '<div class="alert alert-danger">❌ ' + data.message + '</div>';
                }
            })
            .catch(e => {
                resultEl.innerHTML = '<div class="alert alert-danger">❌ ' + e.message + '</div>';
            });
        });
    });
}

function showFactoryResetModal(deviceId) {
    Swal.fire({
        title: '🔄 إعادة ضبط المصنع',
        text: '⚠️ تحذير: سيتم مسح جميع البيانات (المستخدمين وسجلات الحضور) وإعادة تشغيل جهاز البصمة.\n\nهل أنت متأكد؟',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: '🔄 نعم، إعادة ضبط المصنع',
        confirmButtonColor: '#dc3545',
        cancelButtonText: '❌ إلغاء'
    }).then(result => {
        if (!result.isConfirmed) return;

        const resultEl = document.getElementById('sync-result');
        resultEl.innerHTML = '<div class="alert alert-warning">🔄 جاري إعادة ضبط المصنع...</div>';

        fetch('ajax/device_maintenance.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: 'device_id=' + deviceId + '&action=clear&clear_type=factory_reset&csrf_token=' + csrf
        })
        .then(async r => {
            const text = await r.text();
            try { return JSON.parse(text); }
            catch (e) { throw new Error('استجابة غير متوقعة: ' + text.substring(0, 150)); }
        })
        .then(data => {
            if (data.success) {
                resultEl.innerHTML = '<div class="alert alert-success">✅ ' + data.message + '</div>';
            } else {
                resultEl.innerHTML = '<div class="alert alert-danger">❌ ' + data.message + '</div>';
            }
        })
        .catch(e => {
            resultEl.innerHTML = '<div class="alert alert-danger">❌ ' + e.message + '</div>';
        });
    });
}

// ====== Device Users Tab ======
function loadDeviceUsers(deviceId) {
    if (!deviceId) return;
    document.getElementById('device-users-current-id').value = deviceId;
    const container = document.getElementById('device-users-container');
    container.innerHTML = '<div class="text-center my-5"><i class="fas fa-spinner fa-spin fa-2x"></i><p class="mt-2">جاري الاتصال بالجهاز...</p></div>';

    // Switch to device-users tab
    document.getElementById('device-users-tab').click();

    fetch('ajax/get_device_users.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'device_id=' + deviceId + '&csrf_token=' + csrf
    })
    .then(r => r.json())
    .then(data => {
        if (!data.success) {
            container.innerHTML = '<div class="alert alert-danger">❌ ' + data.message + '</div>';
            return;
        }

        if (data.users.length === 0) {
            container.innerHTML = '<div class="alert alert-info">لا يوجد مستخدمين مسجلين على هذا الجهاز</div>';
            return;
        }

        let html = '<div class="table-responsive"><table class="table table-sm table-bordered"><thead><tr>' +
            '<th>#</th><th>رقم المستخدم</th><th>الاسم على الجهاز</th><th>الصلاحية</th><th>الحالة</th><th>إجراءات</th>' +
            '</tr></thead><tbody>';

        data.users.forEach((u, i) => {
            const privLabel = u.privilege == 14 ? 'مدير' : (u.privilege == 2 ? 'مسجل' : 'مستخدم');
            const statusBadge = u.is_mapped
                ? '<span class="badge bg-success">مرتبط بـ ' + u.mapped_to + '</span>'
                : '<span class="badge bg-warning text-dark">غير مرتبط</span>';

            let actionBtns = '';
            if (u.is_mapped) {
                actionBtns += '<button class="btn btn-sm btn-outline-secondary" disabled>✅ مرتبط</button>';
            } else {
                actionBtns += '<button class="btn btn-sm btn-primary" onclick="openLinkModal(\'' + u.uid + '\',\'' + u.name.replace(/'/g, "\\'") + '\',' + deviceId + ')">🔗 ربط</button>';
            }
            actionBtns += ' <button class="btn btn-sm btn-warning" onclick="openEditUserModal(\'' + u.uid + '\',\'' + u.name.replace(/'/g, "\\'") + '\',' + u.privilege + ')">✏️ تعديل</button>';
            actionBtns += ' <button class="btn btn-sm btn-danger" onclick="confirmDeleteUser(' + deviceId + ',' + u.uid + ')">🗑️ حذف</button>';

            html += '<tr>' +
                '<td>' + (i + 1) + '</td>' +
                '<td><code>' + u.uid + '</code></td>' +
                '<td>' + u.name + '</td>' +
                '<td>' + privLabel + '</td>' +
                '<td>' + statusBadge + '</td>' +
                '<td>' + actionBtns + '</td>' +
                '</tr>';
        });

        html += '</tbody></table></div>';
        html += '<p class="text-muted">إجمالي المستخدمين: <strong>' + data.users.length + '</strong></p>';
        container.innerHTML = html;
    })
    .catch(() => {
        container.innerHTML = '<div class="alert alert-danger">❌ تعذر الاتصال بالجهاز</div>';
    });
}

// ====== Link Modal ======
let currentLinkUid = null;
let currentDeviceId = null;

function openLinkModal(uid, deviceName, deviceId) {
    currentLinkUid = uid;
    currentDeviceId = deviceId;
    document.getElementById('link-uid').textContent = uid;
    document.getElementById('link-device-name').textContent = deviceName;
    document.getElementById('link-result').className = 'alert d-none';

    const select = document.getElementById('link-employee');
    select.innerHTML = '<option value="">-- اختر موظف --</option>';
    allEmployees.forEach(e => {
        select.innerHTML += '<option value="' + e.id + '">' + e.first_name + ' ' + e.last_name + '</option>';
    });

    new bootstrap.Modal(document.getElementById('linkModal')).show();
}

function confirmLink() {
    const empId = document.getElementById('link-employee').value;
    if (!empId) {
        showLinkResult('danger', 'الرجاء اختيار موظف');
        return;
    }

    fetch('ajax/link_device_user.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'employee_id=' + empId + '&device_user_id=' + encodeURIComponent(currentLinkUid) + '&csrf_token=' + csrf
    })
    .then(async r => {
        const text = await r.text();
        try {
            return JSON.parse(text);
        } catch (e) {
            throw new Error('Response not JSON: ' + text.substring(0, 200));
        }
    })
    .then(data => {
        if (data.success) {
            showLinkResult('success', '✅ ' + data.message);
            setTimeout(() => {
                bootstrap.Modal.getInstance(document.getElementById('linkModal')).hide();
                loadDeviceUsers(currentDeviceId);
            }, 1500);
        } else {
            showLinkResult('danger', '❌ ' + data.message);
        }
    })
    .catch(e => {
        showLinkResult('danger', '❌ ' + e.message);
    });
}

function showLinkResult(type, msg) {
    const el = document.getElementById('link-result');
    el.className = 'alert alert-' + type;
    el.textContent = msg;
}

// ====== Add/Edit User ======
function openAddUserModal() {
    document.getElementById('userModalTitle').textContent = '➕ إضافة مستخدم جديد';
    document.getElementById('user-modal-action').value = 'add';
    document.getElementById('user-modal-uid').value = '';
    document.getElementById('user-modal-uid-input').value = '';
    document.getElementById('user-modal-uid-input').disabled = false;
    document.getElementById('user-modal-name').value = '';
    document.getElementById('user-modal-password').value = '';
    document.getElementById('user-modal-privilege').value = '0';
    document.getElementById('user-modal-result').className = 'alert d-none';
    new bootstrap.Modal(document.getElementById('userModal')).show();
}

function openEditUserModal(uid, name, privilege) {
    document.getElementById('userModalTitle').textContent = '✏️ تعديل المستخدم ' + uid;
    document.getElementById('user-modal-action').value = 'edit';
    document.getElementById('user-modal-uid').value = uid;
    document.getElementById('user-modal-uid-input').value = uid;
    document.getElementById('user-modal-uid-input').disabled = true;
    document.getElementById('user-modal-name').value = name;
    document.getElementById('user-modal-password').value = '';
    document.getElementById('user-modal-privilege').value = privilege.toString();
    document.getElementById('user-modal-result').className = 'alert d-none';
    new bootstrap.Modal(document.getElementById('userModal')).show();
}

function saveDeviceUser() {
    const action = document.getElementById('user-modal-action').value;
    const deviceId = document.getElementById('device-users-current-id').value;
    const uid = action === 'add' ? document.getElementById('user-modal-uid-input').value : document.getElementById('user-modal-uid').value;
    const name = document.getElementById('user-modal-name').value;
    const password = document.getElementById('user-modal-password').value;
    const privilege = document.getElementById('user-modal-privilege').value;

    if (!deviceId) { showUserResult('danger', 'الرجاء اختيار جهاز أولاً'); return; }
    if (!uid) { showUserResult('danger', 'الرجاء إدخال رقم المستخدم'); return; }

    const resultEl = document.getElementById('user-modal-result');
    resultEl.className = 'alert alert-info';
    resultEl.textContent = 'جاري حفظ البيانات على الجهاز...';

    fetch('ajax/manage_device_user.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'device_id=' + deviceId + '&action=' + action + '&uid=' + uid + '&name=' + encodeURIComponent(name) + '&password=' + encodeURIComponent(password) + '&privilege=' + privilege + '&user_id=' + uid + '&csrf_token=' + csrf
    })
    .then(async r => {
        const text = await r.text();
        try { return JSON.parse(text); }
        catch (e) { throw new Error('استجابة غير متوقعة: ' + text.substring(0, 150)); }
    })
    .then(data => {
        if (data.success) {
            showUserResult('success', '✅ ' + data.message);
            setTimeout(() => {
                bootstrap.Modal.getInstance(document.getElementById('userModal')).hide();
                loadDeviceUsers(deviceId);
            }, 1500);
        } else {
            showUserResult('danger', '❌ ' + data.message);
        }
    })
    .catch(e => {
        showUserResult('danger', '❌ ' + e.message);
    });
}

function showUserResult(type, msg) {
    const el = document.getElementById('user-modal-result');
    el.className = 'alert alert-' + type;
    el.textContent = msg;
}

// ====== Delete User ======
function confirmDeleteUser(deviceId, uid) {
    if (!confirm('هل أنت متأكد من حذف المستخدم رقم ' + uid + ' من جهاز البصمة؟')) return;

    const resultEl = document.getElementById('device-users-container');
    const oldHtml = resultEl.innerHTML;

    fetch('ajax/manage_device_user.php', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: 'device_id=' + deviceId + '&action=delete&uid=' + uid + '&csrf_token=' + csrf
    })
    .then(async r => {
        const text = await r.text();
        try { return JSON.parse(text); }
        catch (e) { throw new Error('استجابة غير متوقعة: ' + text.substring(0, 150)); }
    })
    .then(data => {
        if (data.success) {
            loadDeviceUsers(deviceId);
        } else {
            alert('❌ ' + data.message);
        }
    })
    .catch(e => {
        alert('❌ ' + e.message);
    });
}
</script>

<?php require_once '../../includes/footer.php'; ?>
