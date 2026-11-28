<?php
// visits_view_details.php - عرض تفاصيل الزيارة
$visit = getVisitById($pdo, $visitId);
$services = getVisitServicesWithTeeth($visitId);
$visitTotal = getVisitTotal($pdo, $visitId);

$statusBadge = ['CHECKED_IN' => 'bg-info', 'IN_PROGRESS' => 'bg-warning', 'COMPLETED' => 'bg-success', 'CANCELLED' => 'bg-danger'];
$statusText = ['CHECKED_IN' => 'مسجلة الدخول', 'IN_PROGRESS' => 'قيد التنفيذ', 'COMPLETED' => 'مكتملة', 'CANCELLED' => 'ملغاة'];
$visitTypeText = ['APPOINTMENT' => 'موعد', 'WALK_IN' => 'بدون موعد', 'FOLLOW_UP' => 'متابعة'];

// Handle file upload
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['visit_file_action'])) {
    $redirect = 'visits.php?action=view&id=' . $visitId;
    // الصلاحيات المتقدمة: إدارة ملفات الزيارة لطبيبها/منشئها أو الأدوار المعفاة
    $canManageVisitFiles = canEditResource('visit', (int)$visitId);
    if ($_POST['visit_file_action'] === 'upload' && isset($_FILES['new_file'])) {
        if (!$canManageVisitFiles) {
            $_SESSION['message'] = ['type' => 'error', 'text' => 'لا تملك صلاحية رفع ملفات لهذه الزيارة'];
            header('Location: ' . $redirect);
            exit;
        }
        $allowedExts = ['jpg','jpeg','png','gif','pdf','doc','docx','xls','xlsx','txt','zip','rar','7z','dcm','dicom'];
        $v = validateUploadedFile($_FILES['new_file'], $allowedExts);
        if ($v['ok']) {
            $ext = $v['ext'];
            $origName = basename($_FILES['new_file']['name']);
            $uploadDir = dirname(__DIR__, 2) . '/uploads/files/';
            $storedName = $visitId . '_' . time() . '_' . uniqid() . '.' . $ext;
            $destPath = $uploadDir . $storedName;
            if (move_uploaded_file($_FILES['new_file']['tmp_name'], $destPath)) {
                $relPath = 'uploads/files/' . $storedName;
                $category = $_POST['new_file_category'] ?? 'IMAGE';
                $desc = $_POST['new_file_desc'] ?? null;
                $mime = $_FILES['new_file']['type'];
                $size = $_FILES['new_file']['size'];
                $stmt = $pdo->prepare("INSERT INTO patient_files (patient_id, visit_id, original_name, stored_name, file_path, file_size, file_type, mime_type, description, uploaded_by, created_by, deleted_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$visit['patient_id'], $visitId, $origName, $storedName, $relPath, $size, $ext, $mime, $desc, $_SESSION['user_id'], $_SESSION['user_id'], 0]);
            }
        } else {
            $uploadError = $v['error'];
        }
        header('Location: ' . $redirect);
        exit;
    }
    if ($_POST['visit_file_action'] === 'link' && !empty($_POST['link_file_id'])) {
        // الصلاحيات المتقدمة: ربط ملف يتطلب ملكية الملف نفسه
        if (!canEditResource('patient_file', (int)$_POST['link_file_id'])) {
            $_SESSION['message'] = ['type' => 'error', 'text' => 'لا تملك صلاحية ربط هذا الملف'];
            header('Location: ' . $redirect);
            exit;
        }
        $stmt = $pdo->prepare("UPDATE patient_files SET visit_id = ? WHERE id = ? AND patient_id = ? AND visit_id IS NULL AND (deleted_at IS NULL OR deleted_at = '0000-00-00 00:00:00')");
        $stmt->execute([$visitId, $_POST['link_file_id'], $visit['patient_id']]);
        header('Location: ' . $redirect);
        exit;
    }
    if ($_POST['visit_file_action'] === 'unlink' && !empty($_POST['unlink_file_id'])) {
        // الصلاحيات المتقدمة: فك ربط ملف يتطلب ملكية الملف نفسه
        if (!canEditResource('patient_file', (int)$_POST['unlink_file_id'])) {
            $_SESSION['message'] = ['type' => 'error', 'text' => 'لا تملك صلاحية فك ربط هذا الملف'];
            header('Location: ' . $redirect);
            exit;
        }
        $stmt = $pdo->prepare("UPDATE patient_files SET visit_id = NULL WHERE id = ? AND visit_id = ?");
        $stmt->execute([$_POST['unlink_file_id'], $visitId]);
        header('Location: ' . $redirect);
        exit;
    }
}

// Fetch files for this visit
$visitFiles = [];
$stmt = $pdo->prepare("SELECT * FROM patient_files WHERE visit_id = ? AND (deleted_at IS NULL OR deleted_at = '0000-00-00 00:00:00') ORDER BY upload_date DESC");
$stmt->execute([$visitId]);
$visitFiles = $stmt->fetchAll();

// Fetch unlinked patient files (for linking)
$unlinkedFiles = [];
$stmt = $pdo->prepare("SELECT * FROM patient_files WHERE patient_id = ? AND visit_id IS NULL AND (deleted_at IS NULL OR deleted_at = '0000-00-00 00:00:00') ORDER BY upload_date DESC");
$stmt->execute([$visit['patient_id']]);
$unlinkedFiles = $stmt->fetchAll();

$basePath = BASE_URL . '/';
$imgExts = ['jpg','jpeg','png','gif','webp'];
$csrf_token = generateCSRFToken();
?>
<style>
.visit-file-thumb { width:90px; height:90px; border:1px solid #dee2e6; border-radius:6px; overflow:hidden; display:flex; flex-direction:column; align-items:center; justify-content:center; background:#f8f9fa; position:relative; transition:border-color .2s, box-shadow .2s; }
.visit-file-thumb:hover { border-color:#0d6efd; box-shadow:0 2px 8px rgba(13,110,253,0.15); }
.visit-file-thumb img { width:100%; height:100%; object-fit:cover; }
.visit-file-thumb .file-icon { font-size:2rem; color:#6c757d; }
.visit-file-thumb .file-name { font-size:10px; color:#6c757d; max-width:80px; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; text-align:center; }
.visit-files-gallery { display:flex; flex-wrap:wrap; gap:8px; }
</style>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h2 class="mb-0"><i class="fas fa-calendar-alt me-2"></i>تفاصيل الزيارة</h2>
    <div class="btn-group">
        <a href="visits.php" class="btn btn-secondary"><i class="fas fa-arrow-right me-2"></i>العودة للقائمة</a>
        <?php if (hasPermission('visits', 'allow_edit') && ($visit['status'] !== 'COMPLETED' || hasPermission('visits', 'manage') || $is_super_admin)): ?>
        <a href="visits.php?action=edit&id=<?php echo $visitId; ?>" class="btn btn-warning"><i class="fas fa-edit me-2"></i>تعديل</a>
        <?php endif; ?>
    </div>
</div>

<div class="row">
    <div class="col-lg-6 mb-4">
        <div class="card shadow">
            <div class="card-header bg-primary text-white"><h6 class="mb-0"><i class="fas fa-info-circle me-2"></i>معلومات الزيارة</h6></div>
            <div class="card-body">
                <div class="text-center mb-3">
                    <h5 class="text-primary"><?php echo htmlspecialchars($visit['visit_number']); ?></h5>
                    <span class="badge <?php echo $statusBadge[$visit['status']] ?? 'bg-secondary'; ?> fs-6"><?php echo $statusText[$visit['status']] ?? $visit['status']; ?></span>
                </div>
                <div class="row">
                    <div class="col-6"><strong>التاريخ:</strong></div><div class="col-6"><?php echo formatDate($visit['visit_date']); ?></div>
                    <div class="col-6"><strong>وقت الدخول:</strong></div><div class="col-6"><?php echo formatTime($visit['checkin_time']); ?></div>
                    <?php if ($visit['checkout_time']): ?>
                    <div class="col-6"><strong>وقت الخروج:</strong></div><div class="col-6"><?php echo formatTime($visit['checkout_time']); ?></div>
                    <?php endif; ?>
                    <div class="col-6"><strong>الطبيب:</strong></div><div class="col-6"><?php echo htmlspecialchars($visit['doctor_first_name'] . ' ' . $visit['doctor_father_name'] . ' ' . $visit['doctor_last_name']); ?></div>
                    <div class="col-6"><strong>القسم:</strong></div><div class="col-6"><?php echo htmlspecialchars($visit['department_name']); ?></div>
                    <div class="col-6"><strong>نوع الزيارة:</strong></div><div class="col-6"><?php echo $visitTypeText[$visit['visit_type']] ?? $visit['visit_type']; ?></div>
                </div>
                <?php if (!empty($visit['chief_complaint'])): ?>
                <div class="mt-3"><h6><i class="fas fa-stethoscope me-2 text-warning"></i>الشكوى الرئيسية:</h6><div class="alert alert-warning"><?php echo nl2br(htmlspecialchars($visit['chief_complaint'])); ?></div></div>
                <?php endif; ?>
                <?php if (!empty($visit['notes'])): ?>
                <div class="mt-3"><h6><i class="fas fa-sticky-note me-2 text-info"></i>ملاحظات:</h6><div class="alert alert-info"><?php echo nl2br(htmlspecialchars($visit['notes'])); ?></div></div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card shadow mt-4">
            <div class="card-header bg-info text-white"><h6 class="mb-0"><i class="fas fa-image me-2"></i>الملفات المرفقة</h6></div>
            <div class="card-body">
                <?php if (empty($visitFiles)): ?>
                    <div class="text-center py-2"><i class="fas fa-folder-open fa-2x text-muted mb-2"></i><p class="text-muted mb-0">لا توجد ملفات مرفقة</p></div>
                <?php else: ?>
                    <div class="visit-files-gallery">
                        <?php foreach ($visitFiles as $file): $ext = strtolower(pathinfo($file['file_path'], PATHINFO_EXTENSION)); ?>
                            <div style="position:relative;">
                                <a href="<?php echo $basePath . $file['file_path']; ?>" target="_blank" class="text-decoration-none d-block">
                                    <div class="visit-file-thumb">
                                        <?php if (in_array($ext, $imgExts)): ?>
                                            <img src="<?php echo $basePath . $file['file_path']; ?>" alt="">
                                        <?php else: ?>
                                            <i class="fas fa-file file-icon"></i>
                                            <span class="file-name"><?php echo htmlspecialchars($file['original_name']); ?></span>
                                        <?php endif; ?>
                                    </div>
                                </a>
                                <form method="POST" style="position:absolute;top:-2px;left:-2px;" onsubmit="return confirm('إلغاء ربط الملف؟')">
                                    <input type="hidden" name="visit_file_action" value="unlink">
                                    <input type="hidden" name="unlink_file_id" value="<?php echo $file['id']; ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger rounded-circle p-0" style="width:18px;height:18px;font-size:10px;line-height:1;" title="إلغاء الربط">&times;</button>
                                </form>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <hr>
                <h6><i class="fas fa-upload text-success me-2"></i>رفع ملف جديد</h6>
                <form method="POST" enctype="multipart/form-data" class="row g-2 mt-1">
                    <input type="hidden" name="visit_file_action" value="upload">
                    <div class="col-12"><input type="file" name="new_file" class="form-control form-control-sm" required accept="image/*,.dcm,.dicom,.pdf,.doc,.docx,.xls,.xlsx,.zip,.rar,.7z"></div>
                    <div class="col-6">
                        <select name="new_file_category" class="form-select form-select-sm">
                            <option value="IMAGE">صورة</option>
                            <option value="DICOM">DICOM</option>
                            <option value="SCAN">Scan</option>
                            <option value="DOCUMENT">مستند</option>
                            <option value="OTHER">أخرى</option>
                        </select>
                    </div>
                    <div class="col-6"><input type="text" name="new_file_desc" class="form-control form-control-sm" placeholder="وصف"></div>
                    <div class="col-12"><button type="submit" class="btn btn-success btn-sm w-100"><i class="fas fa-upload me-1"></i>رفع</button></div>
                </form>

                <?php if (!empty($unlinkedFiles)): ?>
                <hr>
                <h6><i class="fas fa-link text-primary me-2"></i>ربط ملف موجود</h6>
                <form method="POST" class="row g-2 mt-1">
                    <input type="hidden" name="visit_file_action" value="link">
                    <div class="col-8">
                        <select name="link_file_id" class="form-select form-select-sm" required>
                            <option value="">اختر ملفاً</option>
                            <?php foreach ($unlinkedFiles as $uf): ?>
                            <option value="<?php echo $uf['id']; ?>"><?php echo htmlspecialchars($uf['original_name']); ?> (<?php echo formatDate($uf['upload_date']); ?>)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-4"><button type="submit" class="btn btn-primary btn-sm w-100"><i class="fas fa-link me-1"></i>ربط</button></div>
                </form>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-6 mb-4">
        <div class="card shadow">
            <div class="card-header bg-success text-white"><h6 class="mb-0"><i class="fas fa-user-injured me-2"></i>معلومات المريض</h6></div>
            <div class="card-body">
                <div class="text-center mb-3">
                    <h5 class="text-success"><?php echo htmlspecialchars($visit['patient_first_name']) . ' ' . htmlspecialchars($visit['patient_last_name']); ?></h5>
                    <span class="badge bg-secondary"><?php echo htmlspecialchars($visit['patient_number']); ?></span>
                </div>
                <?php if (!empty($visit['phone'])): ?>
                <div class="mb-2"><i class="fas fa-phone text-success me-2"></i><a href="tel:<?php echo htmlspecialchars($visit['phone']); ?>"><?php echo htmlspecialchars($visit['phone']); ?></a></div>
                <?php endif; ?>
                <?php if (!empty($visit['mobile'])): ?>
                <div class="mb-2"><i class="fas fa-mobile-alt text-success me-2"></i><a href="tel:<?php echo htmlspecialchars($visit['mobile']); ?>"><?php echo htmlspecialchars($visit['mobile']); ?></a></div>
                <?php endif; ?>
                <div class="mt-3"><a href="../patients/patients.php?action=view&id=<?php echo $visit['patient_id']; ?>" class="btn btn-outline-success w-100"><i class="fas fa-external-link-alt me-2"></i>عرض الملف الشخصي</a></div>
            </div>
        </div>

        <div class="card shadow mt-4">
            <div class="card-header bg-info text-white"><h6 class="mb-0"><i class="fas fa-procedures me-2"></i>خدمات الزيارة</h6></div>
            <div class="card-body">
                <?php if (empty($services)): ?>
                    <div class="text-center py-3"><i class="fas fa-box-open fa-2x text-muted mb-2"></i><p class="text-muted mb-0">لم يتم إضافة أي خدمات</p></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-sm">
                            <thead><tr><th>الخدمة</th><th class="text-center">الكمية</th><th>الأسنان</th><th class="text-end">السعر</th></tr></thead>
                            <tbody>
                                <?php foreach ($services as $service): ?>
                                <tr>
                                    <td><?php echo htmlspecialchars($service['service_name_ar']); ?></td>
                                    <td class="text-center"><?php echo $service['quantity']; ?></td>
                                    <td><?php echo $service['teeth_badges']; ?></td>
                                    <td class="text-end"><?php echo formatCurrency($service['final_price']); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                            <tfoot class="table-secondary"><tr><td colspan="3" class="text-end fw-bold">الإجمالي:</td><td class="text-end fw-bold visit-total"><?php echo formatCurrency($visitTotal); ?></td></tr></tfoot>
                        </table>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card shadow mt-4">
            <div class="card-header bg-warning text-dark"><h6 class="mb-0"><i class="fas fa-bolt me-2"></i>الإجراءات السريعة</h6></div>
            <div class="card-body">
                <div class="d-grid gap-2">
                    <?php if ($visit['status'] == 'CHECKED_IN' && hasPermission('visits', 'allow_edit')): ?>
                    <button onclick="confirmCancel(<?php echo $visitId; ?>)" class="btn btn-danger"><i class="fas fa-times me-2"></i>إلغاء الزيارة</button>
                    <?php endif; ?>
                    <?php if (in_array($visit['status'], ['CHECKED_IN', 'IN_PROGRESS']) && hasPermission('visits', 'allow_edit')): ?>
                    <button onclick="confirmComplete(<?php echo $visitId; ?>)" class="btn btn-success"><i class="fas fa-check me-2"></i>إكمال الزيارة</button>
                    <?php endif; ?>
                    <a href="../patients/patients.php?action=view&id=<?php echo $visit['patient_id']; ?>" class="btn btn-info"><i class="fas fa-user me-2"></i>عرض بيانات المريض</a>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
function confirmCancel(id) { if(confirm('هل أنت متأكد من إلغاء هذه الزيارة؟')) window.location.href = 'visits.php?action=cancel&id=' + id; }
function confirmComplete(id) {
    if(confirm('هل أنت متأكد من إكمال هذه الزيارة؟')) {
        if(confirm('هل يحتاج المريض لموعد لاحق (موعد متابعة)؟')) window.location.href = 'visits.php?action=complete&id=' + id + '&follow_up=1';
        else window.location.href = 'visits.php?action=complete&id=' + id;
    }
}
</script>
