<?php
// pages/prosthetics/prosthetics_functions.php

function showProstheticRequestsList($pdo) {
    $search = $_GET['search'] ?? '';
    $status = $_GET['status'] ?? '';
    $workType = $_GET['work_type'] ?? '';
    $labId = isset($_GET['lab_id']) ? (int)$_GET['lab_id'] : 0;
    $dateFrom = $_GET['date_from'] ?? '';
    $dateTo = $_GET['date_to'] ?? '';
    
    $sql = "
        SELECT lr.*, 
               p.first_name, p.last_name, p.patient_number, p.phone,
               CONCAT(d.first_name, ' ', d.last_name) as doctor_name,
               lab.lab_name_ar,
               st.type_name_ar as work_type_name,
               (SELECT COUNT(*) FROM prosthetic_appointments WHERE lab_request_id = lr.id) as appointments_count
        FROM lab_requests lr
        LEFT JOIN patients p ON lr.patient_id = p.id
        LEFT JOIN employees d ON lr.doctor_id = d.id
        LEFT JOIN laboratories lab ON lr.lab_id = lab.id
        LEFT JOIN lab_service_types st ON lr.service_type_id = st.id
        WHERE lr.request_type = 'PROSTHETIC'
    ";
    
    $params = [];
    
    if (!empty($search)) {
        $sql .= " AND (lr.request_number LIKE :search OR p.first_name LIKE :search OR p.last_name LIKE :search OR p.patient_number LIKE :search)";
        $params[':search'] = "%$search%";
    }
    
    if (!empty($status)) {
        $sql .= " AND lr.status = :status";
        $params[':status'] = $status;
    }
    
    if (!empty($workType)) {
        $sql .= " AND st.work_type = :work_type";
        $params[':work_type'] = $workType;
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
    
    $labs = getProstheticLabsList($pdo);
    $stats = getProstheticStats($pdo);
    ?>
    
    <!-- الإحصائيات السريعة -->
    <div class="row mb-4">
        <div class="col-xl-2 col-md-4 mb-3">
            <div class="card stat-card border-start border-primary border-4">
                <div class="card-body">
                    <div class="small text-primary">إجمالي الطلبات</div>
                    <div class="h4 mb-0 fw-bold"><?php echo $stats['requests']['total_requests']; ?></div>
                </div>
            </div>
        </div>
        <div class="col-xl-2 col-md-4 mb-3">
            <div class="card stat-card border-start border-warning border-4">
                <div class="card-body">
                    <div class="small text-warning">قيد الانتظار</div>
                    <div class="h4 mb-0 fw-bold"><?php echo $stats['requests']['pending']; ?></div>
                </div>
            </div>
        </div>
        <div class="col-xl-2 col-md-4 mb-3">
            <div class="card stat-card border-start border-info border-4">
                <div class="card-body">
                    <div class="small text-info">قيد التنفيذ</div>
                    <div class="h4 mb-0 fw-bold"><?php echo $stats['requests']['in_progress']; ?></div>
                </div>
            </div>
        </div>
        <div class="col-xl-2 col-md-4 mb-3">
            <div class="card stat-card border-start border-success border-4">
                <div class="card-body">
                    <div class="small text-success">جاهز للتسليم</div>
                    <div class="h4 mb-0 fw-bold"><?php echo $stats['requests']['ready']; ?></div>
                </div>
            </div>
        </div>
        <div class="col-xl-2 col-md-4 mb-3">
            <div class="card stat-card border-start border-purple border-4">
                <div class="card-body">
                    <div class="small text-purple">تيجان</div>
                    <div class="h4 mb-0 fw-bold"><?php echo $stats['requests']['crowns']; ?></div>
                </div>
            </div>
        </div>
        <div class="col-xl-2 col-md-4 mb-3">
            <div class="card stat-card border-start border-secondary border-4">
                <div class="card-body">
                    <div class="small text-secondary">جسور</div>
                    <div class="h4 mb-0 fw-bold"><?php echo $stats['requests']['bridges']; ?></div>
                </div>
            </div>
        </div>
    </div>
    
    <!-- البحث والتصفية -->
    <div class="card mb-4">
        <div class="card-body">
            <form method="GET" class="row g-3">
                <input type="hidden" name="tab" value="requests">
                <div class="col-md-2">
                    <div class="search-box">
                        <input type="text" class="form-control" name="search" placeholder="بحث..." value="<?php echo htmlspecialchars($_GET['search'] ?? ''); ?>">
                        <i class="fas fa-search search-icon"></i>
                    </div>
                </div>
                <div class="col-md-2">
                    <select class="form-select" name="status">
                        <option value="">جميع الحالات</option>
                        <option value="REQUESTED" <?php echo ($_GET['status'] ?? '') == 'REQUESTED' ? 'selected' : ''; ?>>قيد الطلب</option>
                        <option value="SENT_TO_LAB" <?php echo ($_GET['status'] ?? '') == 'SENT_TO_LAB' ? 'selected' : ''; ?>>مرسل للمختبر</option>
                        <option value="IN_PROGRESS" <?php echo ($_GET['status'] ?? '') == 'IN_PROGRESS' ? 'selected' : ''; ?>>قيد التنفيذ</option>
                        <option value="READY" <?php echo ($_GET['status'] ?? '') == 'READY' ? 'selected' : ''; ?>>جاهز للتسليم</option>
                        <option value="DELIVERED" <?php echo ($_GET['status'] ?? '') == 'DELIVERED' ? 'selected' : ''; ?>>تم التسليم</option>
                        <option value="APPROVED" <?php echo ($_GET['status'] ?? '') == 'APPROVED' ? 'selected' : ''; ?>>معتمد</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <select class="form-select" name="work_type">
                        <option value="">جميع الأنواع</option>
                        <option value="CROWN" <?php echo ($_GET['work_type'] ?? '') == 'CROWN' ? 'selected' : ''; ?>>تاج (Crown)</option>
                        <option value="BRIDGE" <?php echo ($_GET['work_type'] ?? '') == 'BRIDGE' ? 'selected' : ''; ?>>جسر (Bridge)</option>
                        <option value="DENTURE" <?php echo ($_GET['work_type'] ?? '') == 'DENTURE' ? 'selected' : ''; ?>>طقم أسنان (Denture)</option>
                        <option value="IMPLANT" <?php echo ($_GET['work_type'] ?? '') == 'IMPLANT' ? 'selected' : ''; ?>>زراعة (Implant)</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <select class="form-select" name="lab_id">
                        <option value="">جميع المختبرات</option>
                        <?php foreach ($labs as $lab): ?>
                        <option value="<?php echo $lab['id']; ?>" <?php echo ($_GET['lab_id'] ?? 0) == $lab['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($lab['lab_name_ar']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-2">
                    <input type="date" class="form-control" name="date_from" placeholder="من تاريخ" value="<?php echo htmlspecialchars($_GET['date_from'] ?? ''); ?>">
                </div>
                <div class="col-md-2">
                    <input type="date" class="form-control" name="date_to" placeholder="إلى تاريخ" value="<?php echo htmlspecialchars($_GET['date_to'] ?? ''); ?>">
                </div>
                <div class="col-md-12">
                    <button type="submit" class="btn btn-outline-primary w-100"><i class="fas fa-filter ms-2"></i>تصفية</button>
                </div>
            </form>
        </div>
    </div>
    
    <!-- بطاقات الطلبات -->
    <?php
    $statusLabels = [
        'REQUESTED' => 'قيد الطلب',
        'SENT_TO_LAB' => 'مرسل للمختبر',
        'IN_PROGRESS' => 'قيد التنفيذ',
        'READY' => 'جاهز للتسليم',
        'DELIVERED' => 'تم التسليم',
        'APPROVED' => 'معتمد',
        'RETURNED' => 'مُعاد',
        'CANCELLED' => 'ملغي'
    ];
    $priorityLabels = [
        'LOW' => 'منخفضة',
        'NORMAL' => 'عادية',
        'HIGH' => 'عالية',
        'URGENT' => 'عاجلة'
    ];
    $priorityColors = [
        'LOW' => 'success',
        'NORMAL' => 'primary',
        'HIGH' => 'warning',
        'URGENT' => 'danger'
    ];
    $workTypeLabels = [
        'CROWN' => 'تاج',
        'BRIDGE' => 'جسر',
        'DENTURE' => 'طقم أسنان',
        'IMPLANT' => 'زراعة',
        'ORTHODONTIC' => 'تقويم'
    ];
    ?>
    <div class="role-grid">
        <?php if (empty($requests)): ?>
        <div class="empty-state fade-in-up">
            <i class="fas fa-crown"></i>
            <h4>لا توجد طلبات تركيبات</h4>
            <p class="text-muted small">لم يتم إضافة أي طلبات تركيبات بعد</p>
        </div>
        <?php else: ?>
        <?php foreach ($requests as $req): ?>
        <div class="role-card fade-in-up">
            <div class="role-card-header">
                <div class="d-flex align-items-center gap-3">
                    <div class="role-icon-box"><i class="fas fa-crown"></i></div>
                    <div>
                        <div class="role-name-text"><?php echo htmlspecialchars($req['request_number']); ?></div>
                        <div class="role-key-text"><?php echo htmlspecialchars($req['first_name'] . ' ' . $req['last_name']); ?> - <?php echo htmlspecialchars($req['patient_number']); ?></div>
                    </div>
                </div>
                <span class="badge bg-<?php echo $priorityColors[$req['priority']] ?? 'secondary'; ?> rounded-pill"><?php echo $priorityLabels[$req['priority']] ?? $req['priority']; ?></span>
            </div>
            <div class="role-card-body">
                <div class="role-desc">
                    <strong>طبيب:</strong> <?php echo htmlspecialchars($req['doctor_name']); ?><br>
                    <strong>مختبر:</strong> <?php echo htmlspecialchars($req['lab_name_ar']); ?><br>
                    <strong>النوع:</strong> <?php echo $workTypeLabels[$req['work_type'] ?? ''] ?? $req['work_type_name'] ?? '---'; ?>
                </div>
                <div class="role-stats">
                    <span class="role-stat-item"><i class="fas fa-calendar"></i> <?php echo formatDate($req['request_date']); ?></span>
                    <span class="role-stat-item"><i class="fas fa-tooth"></i> <?php echo htmlspecialchars($req['tooth_numbers'] ?? '---'); ?></span>
                    <?php if ($req['appointments_count'] > 0): ?>
                    <span class="role-stat-item"><i class="fas fa-calendar-check"></i> <?php echo $req['appointments_count']; ?> موعد</span>
                    <?php endif; ?>
                    <span class="role-stat-item"><i class="fas fa-circle"></i>
                        <?php
                        $statusClass = 'status-' . strtolower(str_replace('_', '-', $req['status']));
                        ?>
                        <span class="status-badge <?php echo $statusClass; ?>">
                            <?php echo $statusLabels[$req['status']] ?? $req['status']; ?>
                        </span>
                    </span>
                </div>
            </div>
            <div class="role-actions">
                <a href="prosthetics.php?tab=requests&action=view_request&id=<?php echo $req['id']; ?>" class="action-btn view-btn"><i class="fas fa-eye"></i><span>عرض</span></a>
                <?php if (hasPermission('prosthetics', 'allow_edit') && $req['status'] != 'APPROVED' && $req['status'] != 'CANCELLED'): ?>
                <a href="prosthetics.php?tab=requests&action=edit_request&id=<?php echo $req['id']; ?>" class="action-btn edit-btn"><i class="fas fa-pencil"></i><span>تعديل</span></a>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>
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
    <?php
}

function showAddProstheticRequestForm($pdo) {
    $patients = getPatientsList($pdo);
    $doctors = getDoctorsList($pdo);
    $laboratories = getProstheticLabsList($pdo);
    $workTypes = getProstheticWorkTypes($pdo);
    $materials = getProstheticMaterials($pdo);
    $shades = getProstheticShades($pdo);
    ?>
    
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="mb-1"><i class="fas fa-plus-circle text-success ms-2"></i>طلب تركيبة سنية جديد</h4>
            <p class="text-muted mb-0">إضافة طلب جديد لتاج أو جسر أو طقم أسنان</p>
        </div>
        <div>
            <a href="prosthetics.php?tab=requests" class="btn btn-outline-secondary"><i class="fas fa-arrow-right ms-2"></i>رجوع للقائمة</a>
        </div>
    </div>

    <div class="prosthetic-card">
        <div class="card-body">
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
                        <label class="form-label">نوع التركيبة <span class="text-danger">*</span></label>
                        <select class="form-select" name="service_type_id" required>
                            <option value="">اختر نوع التركيبة</option>
                            <?php foreach ($workTypes as $work): ?>
                            <option value="<?php echo $work['id']; ?>"><?php echo htmlspecialchars($work['type_name_ar']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">أرقام الأسنان</label>
                        <div class="input-group">
                            <input type="text" class="form-control" name="tooth_numbers" id="tooth_numbers" placeholder="مثال: 11, 12, 13">
                            <button type="button" class="btn btn-outline-primary" onclick="showToothSelector()">
                                <i class="fas fa-tooth"></i>
                            </button>
                        </div>
                        <small class="text-muted">يمكنك إدخال أرقام الأسنان مفصولة بفواصل</small>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">اللون (Shade)</label>
                        <select class="form-select" name="shade">
                            <option value="">اختر اللون</option>
                            <?php foreach ($shades as $shade): ?>
                            <option value="<?php echo htmlspecialchars($shade); ?>"><?php echo htmlspecialchars($shade); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">المادة</label>
                        <select class="form-select" name="material">
                            <option value="">اختر المادة</option>
                            <?php foreach ($materials as $material): ?>
                            <option value="<?php echo htmlspecialchars($material); ?>"><?php echo htmlspecialchars($material); ?></option>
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
                        <label class="form-label">التكلفة التقديرية</label>
                        <input type="number" step="0.01" class="form-control" name="cost_estimate" id="cost_estimate" onchange="calculateTotal()" placeholder="0.00">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">تاريخ التسليم المتوقع</label>
                        <input type="date" class="form-control" name="required_date">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-12 mb-3">
                        <label class="form-label">وصف العمل</label>
                        <textarea class="form-control" name="work_description_ar" rows="4" placeholder="وصف تفصيلي للتركيبة المطلوبة (نوع التاج، عدد الوحدات، مواصفات خاصة)..."></textarea>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">مواصفات إضافية</label>
                        <textarea class="form-control" name="specifications" rows="3" placeholder="مواصفات تقنية إضافية (نوع الإطباق، ارتفاع التاج، إلخ)..."></textarea>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">تعليمات خاصة</label>
                        <textarea class="form-control" name="instructions" rows="3" placeholder="تعليمات خاصة للمختبر..."></textarea>
                    </div>
                </div>

                <hr class="my-4">

                <div class="d-flex justify-content-end gap-2">
                    <a href="prosthetics.php?tab=requests" class="btn btn-secondary">إلغاء</a>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save ms-2"></i>حفظ الطلب</button>
                </div>
            </form>
        </div>
    </div>
    <?php
}

function showProstheticLabsList($pdo) {
    $search = $_GET['search'] ?? '';
    $approved = $_GET['approved'] ?? '';
    
    try {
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
        
    } catch (PDOException $e) {
        error_log("Error fetching labs: " . $e->getMessage());
        $laboratories = [];
    }
    
    // التحقق من وجود المختبرات
    if (empty($laboratories)) {
        // محاولة إضافة مختبرات افتراضية
        if (function_exists('insertDefaultLabs')) {
            insertDefaultLabs($pdo);
            // إعادة الاستعلام بعد الإضافة
            try {
                $stmt->execute();
                $laboratories = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (PDOException $e) {
                error_log("Error re-fetching labs: " . $e->getMessage());
            }
        }
    }
    if (empty($laboratories)) {
        echo '<div class="alert alert-warning">
                <i class="fas fa-exclamation-triangle ms-2"></i>
                <strong>تنبيه:</strong> لا توجد مختبرات مسجلة في النظام.
                <br><br>
                <a href="prosthetics.php?tab=labs&action=add_lab" class="btn btn-primary btn-sm">
                    <i class="fas fa-plus ms-1"></i> إضافة مختبر جديد
                </a>
              </div>';
        return;
    }
    ?>
    
    <!-- بطاقات المختبرات -->
    <div class="role-grid">
        <?php if (empty($laboratories)): ?>
        <div class="empty-state fade-in-up">
            <i class="fas fa-industry"></i>
            <h4>لا توجد مختبرات</h4>
            <p class="text-muted small">لم يتم إضافة أي مختبرات بعد</p>
        </div>
        <?php else: ?>
        <?php foreach ($laboratories as $lab): ?>
        <div class="role-card fade-in-up">
            <div class="role-card-header">
                <div class="d-flex align-items-center gap-3">
                    <div class="role-icon-box"><i class="fas fa-industry"></i></div>
                    <div>
                        <div class="role-name-text"><?php echo htmlspecialchars($lab['lab_name_ar']); ?></div>
                        <div class="role-key-text"><?php echo htmlspecialchars($lab['lab_code']); ?></div>
                    </div>
                </div>
                <span class="badge bg-<?php echo $lab['is_approved'] ? 'success' : 'warning'; ?> rounded-pill"><?php echo $lab['is_approved'] ? 'معتمد' : 'قيد المراجعة'; ?></span>
            </div>
            <div class="role-card-body">
                <div class="role-desc">
                    <strong>شخص الاتصال:</strong> <?php echo htmlspecialchars($lab['contact_person'] ?? '---'); ?><br>
                    <strong>الهاتف:</strong> <?php echo htmlspecialchars($lab['phone'] ?? '---'); ?>
                </div>
                <div class="role-stats">
                    <span class="role-stat-item"><i class="fas fa-star text-warning"></i> <?php echo safeNumberFormat($lab['quality_rating'] ?? 0, 1); ?>/5</span>
                    <span class="role-stat-item"><i class="fas fa-truck"></i> <?php echo safeNumberFormat($lab['delivery_speed_rating'] ?? 0, 1); ?>/5</span>
                    <span class="role-stat-item"><i class="fas fa-<?php echo $lab['is_active'] ? 'check-circle text-success' : 'times-circle text-secondary'; ?>"></i> <?php echo $lab['is_active'] ? 'نشط' : 'غير نشط'; ?></span>
                </div>
            </div>
            <div class="role-actions">
                <a href="prosthetics.php?tab=labs&action=view_lab&id=<?php echo $lab['id']; ?>" class="action-btn view-btn"><i class="fas fa-eye"></i><span>عرض</span></a>
                <?php if (hasPermission('prosthetics', 'allow_edit')): ?>
                <a href="prosthetics.php?tab=labs&action=edit_lab&id=<?php echo $lab['id']; ?>" class="action-btn edit-btn"><i class="fas fa-pencil"></i><span>تعديل</span></a>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>
    
    <!-- إحصائيات المختبرات -->
    <div class="row mt-4">
        <div class="col-md-12">
            <div class="card">
                <div class="card-header bg-light">
                    <h5 class="mb-0"><i class="fas fa-chart-bar ms-2"></i>إحصائيات المختبرات</h5>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-3">
                            <div class="text-center">
                                <h3 class="mb-0"><?php echo count($laboratories); ?></h3>
                                <p class="text-muted">إجمالي المختبرات</p>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="text-center">
                                <h3 class="mb-0">
                                    <?php 
                                    $approvedCount = count(array_filter($laboratories, function($lab) {
                                        return $lab['is_approved'];
                                    }));
                                    echo $approvedCount;
                                    ?>
                                </h3>
                                <p class="text-muted">مختبرات معتمدة</p>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="text-center">
                                <h3 class="mb-0">
                                    <?php 
                                    $activeCount = count(array_filter($laboratories, function($lab) {
                                        return $lab['is_active'];
                                    }));
                                    echo $activeCount;
                                    ?>
                                </h3>
                                <p class="text-muted">مختبرات نشطة</p>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="text-center">
                                <h3 class="mb-0">
                                    <?php 
                                    $avgRating = count($laboratories) > 0 ? array_sum(array_column($laboratories, 'quality_rating')) / count($laboratories) : 0;
                                    echo safeNumberFormat($avgRating, 1);
                                    ?>
                                </h3>
                                <p class="text-muted">متوسط التقييم</p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php
}

function showProstheticWorkTypesList($pdo) {
    $workTypes = getProstheticWorkTypes($pdo);
    ?>
    
    <?php
    $workTypeLabels = [
        'CROWN' => 'تاج',
        'BRIDGE' => 'جسر',
        'DENTURE' => 'طقم أسنان',
        'IMPLANT' => 'زراعة',
        'ORTHODONTIC' => 'تقويم'
    ];
    ?>
    <!-- بطاقات أنواع التركيبات -->
    <div class="role-grid">
        <?php if (empty($workTypes)): ?>
        <div class="empty-state fade-in-up">
            <i class="fas fa-cogs"></i>
            <h4>لا توجد أنواع تركيبات</h4>
            <p class="text-muted small">لم يتم إضافة أي أنواع تركيبات بعد</p>
        </div>
        <?php else: ?>
        <?php foreach ($workTypes as $work): ?>
        <div class="role-card fade-in-up">
            <div class="role-card-header">
                <div class="d-flex align-items-center gap-3">
                    <div class="role-icon-box"><i class="fas fa-cogs"></i></div>
                    <div>
                        <div class="role-name-text"><?php echo htmlspecialchars($work['type_name_ar']); ?></div>
                        <div class="role-key-text"><?php echo htmlspecialchars($work['type_code']); ?></div>
                    </div>
                </div>
                <span class="badge bg-<?php echo $work['is_active'] ? 'success' : 'secondary'; ?> rounded-pill"><?php echo $work['is_active'] ? 'نشط' : 'غير نشط'; ?></span>
            </div>
            <div class="role-card-body">
                <div class="role-desc">
                    <?php echo $workTypeLabels[$work['work_type']] ?? $work['work_type']; ?>
                </div>
                <div class="role-stats">
                    <span class="role-stat-item"><i class="fas fa-clock"></i> <?php echo $work['estimated_duration']; ?> يوم</span>
                    <span class="role-stat-item"><i class="fas fa-dollar-sign"></i> التكلفة: <?php echo formatCurrency($work['standard_cost']); ?></span>
                    <span class="role-stat-item"><i class="fas fa-tag"></i> السعر: <?php echo formatCurrency($work['standard_price']); ?></span>
                </div>
            </div>
            <div class="role-actions">
                <?php if (hasPermission('prosthetics', 'allow_edit')): ?>
                <a href="prosthetics.php?tab=work_types&action=edit_work_type&work_id=<?php echo $work['id']; ?>" class="action-btn edit-btn"><i class="fas fa-pencil"></i><span>تعديل</span></a>
                <?php endif; ?>
            </div>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>
    <?php
}

function showProstheticAppointmentsList($pdo) {
    $search = $_GET['search'] ?? '';
    $status = $_GET['status'] ?? '';
    $dateFrom = $_GET['date_from'] ?? '';
    $dateTo = $_GET['date_to'] ?? '';
    
    $sql = "
        SELECT pa.*, 
               lr.request_number, lr.patient_id, lr.tooth_numbers,
               p.first_name, p.last_name, p.patient_number,
               CONCAT(d.first_name, ' ', d.last_name) as doctor_name
        FROM prosthetic_appointments pa
        JOIN lab_requests lr ON pa.lab_request_id = lr.id
        JOIN patients p ON lr.patient_id = p.id
        LEFT JOIN employees d ON lr.doctor_id = d.id
        WHERE lr.request_type = 'PROSTHETIC'
    ";
    
    $params = [];
    
    if (!empty($search)) {
        $sql .= " AND (lr.request_number LIKE :search OR p.first_name LIKE :search OR p.last_name LIKE :search)";
        $params[':search'] = "%$search%";
    }
    
    if (!empty($status)) {
        $sql .= " AND pa.status = :status";
        $params[':status'] = $status;
    }
    
    if (!empty($dateFrom)) {
        $sql .= " AND DATE(pa.appointment_date) >= :date_from";
        $params[':date_from'] = $dateFrom;
    }
    
    if (!empty($dateTo)) {
        $sql .= " AND DATE(pa.appointment_date) <= :date_to";
        $params[':date_to'] = $dateTo;
    }
    
    $sql .= " ORDER BY pa.appointment_date DESC";
    
    $stmt = $pdo->prepare($sql);
    foreach ($params as $key => $value) {
        $stmt->bindValue($key, $value);
    }
    $stmt->execute();
    $appointments = $stmt->fetchAll(PDO::FETCH_ASSOC);
    ?>
    
    <?php
    $appTypes = [
        'IMPRESSION' => 'أخذ طبعة',
        'TRY_IN' => 'تجربة',
        'DELIVERY' => 'تسليم',
        'FOLLOW_UP' => 'متابعة'
    ];
    $apptStatusLabels = ['SCHEDULED' => 'مجدول', 'COMPLETED' => 'مكتمل', 'CANCELLED' => 'ملغي'];
    $apptStatusClasses = ['SCHEDULED' => 'status-requested', 'COMPLETED' => 'status-approved', 'CANCELLED' => 'status-cancelled'];
    ?>
    <!-- بطاقات المواعيد -->
    <div class="role-grid">
        <?php if (empty($appointments)): ?>
        <div class="empty-state fade-in-up">
            <i class="fas fa-calendar-alt"></i>
            <h4>لا توجد مواعيد</h4>
            <p class="text-muted small">لم يتم إضافة أي مواعيد بعد</p>
        </div>
        <?php else: ?>
        <?php foreach ($appointments as $app): ?>
        <div class="role-card fade-in-up">
            <div class="role-card-header">
                <div class="d-flex align-items-center gap-3">
                    <div class="role-icon-box"><i class="fas fa-calendar-alt"></i></div>
                    <div>
                        <div class="role-name-text"><?php echo htmlspecialchars($app['request_number']); ?></div>
                        <div class="role-key-text"><?php echo htmlspecialchars($app['first_name'] . ' ' . $app['last_name']); ?> - <?php echo htmlspecialchars($app['patient_number']); ?></div>
                    </div>
                </div>
                <span class="badge bg-<?php echo $app['status'] == 'SCHEDULED' ? 'primary' : ($app['status'] == 'COMPLETED' ? 'success' : 'secondary'); ?> rounded-pill"><?php echo $apptStatusLabels[$app['status']] ?? $app['status']; ?></span>
            </div>
            <div class="role-card-body">
                <div class="role-desc">
                    <strong>طبيب:</strong> <?php echo htmlspecialchars($app['doctor_name']); ?><br>
                    <strong>نوع الموعد:</strong> <?php echo $appTypes[$app['appointment_type']] ?? $app['appointment_type']; ?><br>
                    <strong>النتيجة:</strong> <?php echo htmlspecialchars($app['result'] ?? '---'); ?>
                </div>
                <div class="role-stats">
                    <span class="role-stat-item"><i class="fas fa-calendar-check"></i> <?php echo formatDateTime($app['appointment_date']); ?></span>
                    <span class="role-stat-item"><i class="fas fa-tooth"></i> <?php echo htmlspecialchars($app['tooth_numbers'] ?? '---'); ?></span>
                </div>
            </div>
            <div class="role-actions">
                <a href="prosthetics.php?tab=requests&action=view_request&id=<?php echo $app['lab_request_id']; ?>" class="action-btn view-btn"><i class="fas fa-eye"></i><span>عرض الطلب</span></a>
            </div>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>
    <?php
}

function showEditProstheticRequestForm($pdo, $id) {
    if (!$id) {
        showMessage('error', 'معرف الطلب غير صالح');
        echo "<script>window.location.href = 'prosthetics.php?tab=requests';</script>";
        exit;
    }
    
    $stmt = $pdo->prepare("
        SELECT lr.*, 
               p.first_name, p.last_name, p.patient_number,
               CONCAT(d.first_name, ' ', d.last_name) as doctor_name,
               lab.lab_name_ar,
               st.type_name_ar as work_type_name, st.work_type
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
        showMessage('error', 'طلب التركيبة غير موجود');
        echo "<script>window.location.href = 'prosthetics.php?tab=requests';</script>";
        exit;
    }
    
    $laboratories = getProstheticLabsList($pdo);
    $workTypes = getProstheticWorkTypes($pdo);
    $materials = getProstheticMaterials($pdo);
    $shades = getProstheticShades($pdo);
    ?>
    
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="mb-1"><i class="fas fa-edit text-warning ms-2"></i>تعديل طلب تركيبة سنية</h4>
            <p class="text-muted mb-0">رقم الطلب: <?php echo htmlspecialchars($request['request_number']); ?></p>
        </div>
        <div>
            <a href="prosthetics.php?tab=requests" class="btn btn-outline-secondary me-2"><i class="fas fa-arrow-right ms-2"></i>رجوع للقائمة</a>
            <a href="prosthetics.php?tab=requests&action=view_request&id=<?php echo $request['id']; ?>" class="btn btn-info"><i class="fas fa-eye ms-2"></i>عرض</a>
        </div>
    </div>

    <div class="prosthetic-card">
        <div class="card-body">
            <div class="alert alert-info mb-4">
                <div class="row">
                    <div class="col-md-4"><strong>المريض:</strong> <?php echo htmlspecialchars($request['first_name'] . ' ' . $request['last_name']); ?></div>
                    <div class="col-md-4"><strong>رقم المريض:</strong> <?php echo htmlspecialchars($request['patient_number']); ?></div>
                    <div class="col-md-4"><strong>الطبيب:</strong> <?php echo htmlspecialchars($request['doctor_name']); ?></div>
                </div>
            </div>
            
            <form method="POST">
                <input type="hidden" name="action" value="edit_request">
                <input type="hidden" name="id" value="<?php echo $request['id']; ?>">
                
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
                        <label class="form-label">نوع التركيبة <span class="text-danger">*</span></label>
                        <select class="form-select" name="service_type_id" required>
                            <option value="">اختر نوع التركيبة</option>
                            <?php foreach ($workTypes as $work): ?>
                            <option value="<?php echo $work['id']; ?>" <?php echo $request['service_type_id'] == $work['id'] ? 'selected' : ''; ?>><?php echo htmlspecialchars($work['type_name_ar']); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">أرقام الأسنان</label>
                        <div class="input-group">
                            <input type="text" class="form-control" name="tooth_numbers" id="tooth_numbers" value="<?php echo htmlspecialchars($request['tooth_numbers'] ?? ''); ?>" placeholder="مثال: 11, 12, 13">
                            <button type="button" class="btn btn-outline-primary" onclick="showToothSelector()">
                                <i class="fas fa-tooth"></i>
                            </button>
                        </div>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">اللون (Shade)</label>
                        <select class="form-select" name="shade">
                            <option value="">اختر اللون</option>
                            <?php foreach ($shades as $shade): ?>
                            <option value="<?php echo htmlspecialchars($shade); ?>" <?php echo $request['shade'] == $shade ? 'selected' : ''; ?>><?php echo htmlspecialchars($shade); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">المادة</label>
                        <select class="form-select" name="material">
                            <option value="">اختر المادة</option>
                            <?php foreach ($materials as $material): ?>
                            <option value="<?php echo htmlspecialchars($material); ?>" <?php echo $request['material'] == $material ? 'selected' : ''; ?>><?php echo htmlspecialchars($material); ?></option>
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
                        <label class="form-label">التكلفة التقديرية</label>
                        <input type="number" step="0.01" class="form-control" name="cost_estimate" id="cost_estimate" value="<?php echo $request['cost_estimate']; ?>" onchange="calculateTotal()">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">تاريخ التسليم المتوقع</label>
                        <input type="date" class="form-control" name="required_date" value="<?php echo $request['required_date']; ?>">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-4 mb-3">
                        <label class="form-label">التكلفة النهائية</label>
                        <input type="number" step="0.01" class="form-control" name="final_cost" id="final_cost" value="<?php echo $request['final_cost']; ?>" onchange="calculateTotal()">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">سعر البيع</label>
                        <input type="number" step="0.01" class="form-control" name="selling_price" id="selling_price" value="<?php echo $request['selling_price']; ?>" onchange="calculateTotal()">
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label">هامش الربح</label>
                        <input type="text" class="form-control" id="profit_margin" readonly value="<?php echo $request['selling_price'] - $request['final_cost']; ?>">
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-12 mb-3">
                        <label class="form-label">وصف العمل</label>
                        <textarea class="form-control" name="work_description_ar" rows="4"><?php echo htmlspecialchars($request['work_description_ar'] ?? ''); ?></textarea>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label">مواصفات إضافية</label>
                        <textarea class="form-control" name="specifications" rows="3"><?php echo htmlspecialchars($request['specifications'] ?? ''); ?></textarea>
                    </div>
                    <div class="col-md-6 mb-3">
                        <label class="form-label">تعليمات خاصة</label>
                        <textarea class="form-control" name="instructions" rows="3"><?php echo htmlspecialchars($request['instructions'] ?? ''); ?></textarea>
                    </div>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="is_billed_to_patient" id="is_billed_to_patient" <?php echo $request['is_billed_to_patient'] ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="is_billed_to_patient">تم فوترة المريض</label>
                        </div>
                    </div>
                    <div class="col-md-6 mb-3">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="is_paid_to_lab" id="is_paid_to_lab" <?php echo $request['is_paid_to_lab'] ? 'checked' : ''; ?>>
                            <label class="form-check-label" for="is_paid_to_lab">تم الدفع للمختبر</label>
                        </div>
                    </div>
                </div>

                <hr class="my-4">

                <div class="d-flex justify-content-end gap-2">
                    <a href="prosthetics.php?tab=requests" class="btn btn-secondary">إلغاء</a>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save ms-2"></i>حفظ التعديلات</button>
                </div>
            </form>
        </div>
    </div>
    <?php
}

function showProstheticRequestDetails($pdo, $id) {
    if (!$id) {
        showMessage('error', 'معرف الطلب غير صالح');
        echo "<script>window.location.href = 'prosthetics.php?tab=requests';</script>";
        exit;
    }
    
    $stmt = $pdo->prepare("
        SELECT lr.*, 
               p.first_name, p.last_name, p.patient_number, p.phone,
               CONCAT(d.first_name, ' ', d.last_name) as doctor_name,
               lab.lab_name_ar, lab.lab_name, lab.phone as lab_phone, lab.email as lab_email,
               st.type_name_ar as work_type_name, st.work_type, st.estimated_duration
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
        showMessage('error', 'طلب التركيبة غير موجود');
        echo "<script>window.location.href = 'prosthetics.php?tab=requests';</script>";
        exit;
    }
    
    // جلب المواعيد المرتبطة
    $appointmentsStmt = $pdo->prepare("
        SELECT * FROM prosthetic_appointments 
        WHERE lab_request_id = ? 
        ORDER BY appointment_date DESC
    ");
    $appointmentsStmt->execute([$id]);
    $appointments = $appointmentsStmt->fetchAll(PDO::FETCH_ASSOC);
    
    // جلب سجل التغييرات
    $historyStmt = $pdo->prepare("
        SELECT h.*, u.username as changed_by_name
        FROM lab_request_status_history h
        LEFT JOIN users u ON h.changed_by = u.id
        WHERE h.lab_request_id = ?
        ORDER BY h.changed_at DESC
    ");
    $historyStmt->execute([$id]);
    $history = $historyStmt->fetchAll(PDO::FETCH_ASSOC);
    
    $workTypeLabels = [
        'CROWN' => 'تاج',
        'BRIDGE' => 'جسر',
        'DENTURE' => 'طقم أسنان',
        'IMPLANT' => 'زراعة',
        'ORTHODONTIC' => 'تقويم'
    ];
    
    $statusLabels = [
        'REQUESTED' => 'قيد الطلب',
        'SENT_TO_LAB' => 'مرسل للمختبر',
        'IN_PROGRESS' => 'قيد التنفيذ',
        'READY' => 'جاهز للتسليم',
        'DELIVERED' => 'تم التسليم',
        'APPROVED' => 'معتمد',
        'RETURNED' => 'مُعاد للمختبر',
        'CANCELLED' => 'ملغي'
    ];
    ?>
    
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="mb-1"><i class="fas fa-crown text-primary ms-2"></i>تفاصيل طلب التركيبة السنية</h4>
            <p class="text-muted mb-0">رقم الطلب: <?php echo htmlspecialchars($request['request_number']); ?></p>
        </div>
        <div>
            <a href="prosthetics.php?tab=requests" class="btn btn-outline-secondary me-2"><i class="fas fa-arrow-right ms-2"></i>رجوع للقائمة</a>
            <?php if (hasPermission('prosthetics', 'allow_edit') && $request['status'] != 'APPROVED' && $request['status'] != 'CANCELLED'): ?>
            <a href="prosthetics.php?tab=requests&action=edit_request&id=<?php echo $request['id']; ?>" class="btn btn-warning"><i class="fas fa-edit ms-2"></i>تعديل</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="row">
        <div class="col-md-8">
            <div class="prosthetic-card mb-4">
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
                            <div class="section-title"><i class="fas fa-crown ms-2"></i>معلومات التركيبة</div>
                            <p><strong>نوع التركيبة:</strong> <?php echo $workTypeLabels[$request['work_type']] ?? $request['work_type_name']; ?></p>
                            <p><strong>أرقام الأسنان:</strong> 
                                <?php 
                                $teeth = explode(',', $request['tooth_numbers'] ?? '');
                                foreach($teeth as $tooth):
                                    if(trim($tooth)):
                                ?>
                                <span class="tooth-number"><?php echo trim($tooth); ?></span>
                                <?php 
                                    endif;
                                endforeach;
                                if(empty($request['tooth_numbers'])): echo '---'; endif;
                                ?>
                            </p>
                            <p><strong>اللون (Shade):</strong> <?php echo htmlspecialchars($request['shade'] ?? '---'); ?></p>
                            <p><strong>المادة:</strong> <?php echo htmlspecialchars($request['material'] ?? '---'); ?></p>
                        </div>
                    </div>
                    
                    <div class="row mt-3">
                        <div class="col-md-6">
                            <div class="section-title"><i class="fas fa-chart-line ms-2"></i>معلومات مالية</div>
                            <p><strong>التكلفة التقديرية:</strong> <?php echo formatCurrency($request['cost_estimate']); ?></p>
                            <p><strong>التكلفة النهائية:</strong> <?php echo formatCurrency($request['final_cost']); ?></p>
                            <p><strong>سعر البيع:</strong> <?php echo formatCurrency($request['selling_price']); ?></p>
                            <p><strong>هامش الربح:</strong> <?php echo formatCurrency($request['selling_price'] - $request['final_cost']); ?></p>
                            <p><strong>تم فوترة المريض:</strong> <?php echo $request['is_billed_to_patient'] ? 'نعم' : 'لا'; ?></p>
                            <p><strong>تم الدفع للمختبر:</strong> <?php echo $request['is_paid_to_lab'] ? 'نعم' : 'لا'; ?></p>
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
                                <span class="status-badge status-<?php echo strtolower(str_replace('_', '-', $request['status'])); ?>">
                                    <?php echo $statusLabels[$request['status']] ?? $request['status']; ?>
                                </span>
                            </p>
                            <p><strong>المدة المتوقعة:</strong> <?php echo $request['estimated_duration']; ?> يوم</p>
                        </div>
                    </div>
                    
                    <div class="row mt-3">
                        <div class="col-12">
                            <div class="section-title"><i class="fas fa-align-left ms-2"></i>وصف العمل</div>
                            <div class="bg-light p-3 rounded">
                                <?php echo nl2br(htmlspecialchars($request['work_description_ar'] ?? 'لا يوجد وصف')); ?>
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
            
            <?php if (!empty($appointments)): ?>
            <div class="prosthetic-card mb-4">
                <div class="card-body">
                    <div class="section-title"><i class="fas fa-calendar-alt ms-2"></i>مواعيد التركيبة</div>
                    <div class="table-responsive">
                        <table class="table table-sm">
                            <thead>
                                <tr><th>نوع الموعد</th><th>التاريخ</th><th>الحالة</th><th>النتيجة</th><th>ملاحظات</th> </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($appointments as $app): ?>
                                <tr>
                                    <td>
                                        <?php
                                        $appTypes = [
                                            'IMPRESSION' => 'أخذ طبعة',
                                            'TRY_IN' => 'تجربة',
                                            'DELIVERY' => 'تسليم',
                                            'FOLLOW_UP' => 'متابعة'
                                        ];
                                        echo $appTypes[$app['appointment_type']] ?? $app['appointment_type'];
                                        ?>
                                    </td>
                                    <td><?php echo formatDateTime($app['appointment_date']); ?></td>
                                    <td>
                                        <?php
                                        $statusLabels = ['SCHEDULED' => 'مجدول', 'COMPLETED' => 'مكتمل', 'CANCELLED' => 'ملغي'];
                                        echo $statusLabels[$app['status']] ?? $app['status'];
                                        ?>
                                    </td>
                                    <td><?php echo htmlspecialchars($app['result'] ?? '---'); ?></td>
                                    <td><?php echo htmlspecialchars($app['notes'] ?? '---'); ?></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>
            
            <?php if (!empty($history)): ?>
            <div class="prosthetic-card mb-4">
                <div class="card-body">
                    <div class="section-title"><i class="fas fa-history ms-2"></i>سجل التغييرات</div>
                    <div class="table-responsive">
                        <table class="table table-sm">
                            <thead>
                                <tr><th>التاريخ</th><th>الحالة</th><th>ملاحظات</th><th>بواسطة</th></tr>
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
            <div class="prosthetic-card mb-4">
                <div class="card-body">
                    <div class="section-title"><i class="fas fa-exchange-alt ms-2"></i>تغيير الحالة</div>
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
                            <option value="CANCELLED" <?php echo $request['status'] == 'CANCELLED' ? 'selected' : ''; ?>>ملغي</option>
                        </select>
                        <textarea class="form-control mb-2" name="notes" rows="2" placeholder="ملاحظات (اختياري)"></textarea>
                        <button type="submit" class="btn btn-primary w-100">تحديث الحالة</button>
                    </form>
                </div>
            </div>
            
            <div class="prosthetic-card">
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
    <?php
}

function showAddProstheticLabForm($pdo) {
    ?>
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="mb-1"><i class="fas fa-plus-circle text-success ms-2"></i>إضافة مختبر تركيبات جديد</h4>
            <p class="text-muted mb-0">إضافة مختبر جديد متخصص في التركيبات السنية</p>
        </div>
        <div>
            <a href="prosthetics.php?tab=labs" class="btn btn-outline-secondary"><i class="fas fa-arrow-right ms-2"></i>رجوع للقائمة</a>
        </div>
    </div>

    <div class="prosthetic-card">
        <div class="card-body">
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
                        <input type="text" class="form-control" name="specialization" value="تركيبات سنية">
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
                    <a href="prosthetics.php?tab=labs" class="btn btn-secondary">إلغاء</a>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save ms-2"></i>حفظ المختبر</button>
                </div>
            </form>
        </div>
    </div>
    <?php
}

function showEditProstheticLabForm($pdo, $id) {
    if (!$id) {
        showMessage('error', 'معرف المختبر غير صالح');
        echo "<script>window.location.href = 'prosthetics.php?tab=labs';</script>";
        exit;
    }
    
    $stmt = $pdo->prepare("SELECT * FROM laboratories WHERE id = ? AND lab_type IN ('DENTAL', 'PROSTHETIC')");
    $stmt->execute([$id]);
    $lab = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$lab) {
        showMessage('error', 'المختبر غير موجود');
        echo "<script>window.location.href = 'prosthetics.php?tab=labs';</script>";
        exit;
    }
    ?>
    
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="mb-1"><i class="fas fa-edit text-warning ms-2"></i>تعديل مختبر التركيبات</h4>
            <p class="text-muted mb-0">رمز المختبر: <?php echo htmlspecialchars($lab['lab_code']); ?></p>
        </div>
        <div>
            <a href="prosthetics.php?tab=labs" class="btn btn-outline-secondary me-2"><i class="fas fa-arrow-right ms-2"></i>رجوع للقائمة</a>
            <a href="prosthetics.php?tab=labs&action=view_lab&id=<?php echo $lab['id']; ?>" class="btn btn-info"><i class="fas fa-eye ms-2"></i>عرض</a>
        </div>
    </div>

    <div class="prosthetic-card">
        <div class="card-body">
            <form method="POST">
                <input type="hidden" name="action" value="edit_lab">
                <input type="hidden" name="id" value="<?php echo $lab['id']; ?>">
                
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
                    <a href="prosthetics.php?tab=labs" class="btn btn-secondary">إلغاء</a>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save ms-2"></i>حفظ التعديلات</button>
                </div>
            </form>
        </div>
    </div>
    <?php
}

function showProstheticLabDetails($pdo, $id) {
    if (!$id) {
        showMessage('error', 'معرف المختبر غير صالح');
        echo "<script>window.location.href = 'prosthetics.php?tab=labs';</script>";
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
        echo "<script>window.location.href = 'prosthetics.php?tab=labs';</script>";
        exit;
    }
    ?>
    
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="mb-1"><i class="fas fa-industry text-primary ms-2"></i>تفاصيل مختبر التركيبات</h4>
            <p class="text-muted mb-0">رمز المختبر: <?php echo htmlspecialchars($lab['lab_code']); ?></p>
        </div>
        <div>
            <a href="prosthetics.php?tab=labs" class="btn btn-outline-secondary me-2"><i class="fas fa-arrow-right ms-2"></i>رجوع للقائمة</a>
            <?php if (hasPermission('prosthetics', 'allow_edit')): ?>
            <a href="prosthetics.php?tab=labs&action=edit_lab&id=<?php echo $lab['id']; ?>" class="btn btn-warning"><i class="fas fa-edit ms-2"></i>تعديل</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="row">
        <div class="col-md-8">
            <div class="prosthetic-card mb-4">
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
                            <p><strong>عدد طلبات التركيبات:</strong> <?php echo $lab['requests_count']; ?> طلب</p>
                            <p><strong>إجمالي التكلفة التقديرية:</strong> <?php echo formatCurrency($lab['total_estimated']); ?></p>
                            <p><strong>إجمالي التكلفة الفعلية:</strong> <?php echo formatCurrency($lab['total_cost']); ?></p>
                            <p><strong>الحد الائتماني:</strong> <?php echo formatCurrency($lab['credit_limit']); ?></p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        
        <div class="col-md-4">
            <div class="prosthetic-card mb-4">
                <div class="card-body">
                    <div class="section-title"><i class="fas fa-chart-simple ms-2"></i>الحالة</div>
                    <div class="text-center mb-3">
                        <?php if ($lab['is_active']): ?>
                        <span class="badge bg-success fs-5 px-3 py-2">نشط</span>
                        <?php else: ?>
                        <span class="badge bg-secondary fs-5 px-3 py-2">غير نشط</span>
                        <?php endif; ?>
                        <br><br>
                        <?php if ($lab['is_approved']): ?>
                        <span class="badge bg-primary">✓ معتمد</span>
                        <?php else: ?>
                        <span class="badge bg-warning">⏳ قيد المراجعة</span>
                        <?php endif; ?>
                    </div>
                    
                    <div class="section-title mt-3"><i class="fas fa-star ms-2"></i>التقييم</div>
                    <div class="text-center">
                        <h5 class="mb-0"><?php echo safeNumberFormat($lab['quality_rating'] ?? 0, 1); ?>/5</h5>
                        <p class="text-muted">تقييم الجودة</p>
                        <div class="rating-stars mb-2">
                            <?php for($i = 1; $i <= 5; $i++): ?>
                                <?php if($i <= round($lab['quality_rating'] ?? 0)): ?>
                                    <i class="fas fa-star text-warning"></i>
                                <?php else: ?>
                                    <i class="far fa-star text-warning"></i>
                                <?php endif; ?>
                            <?php endfor; ?>
                        </div>
                        <h5 class="mb-0 mt-3"><?php echo safeNumberFormat($lab['delivery_speed_rating'] ?? 0, 1); ?>/5</h5>
                        <p class="text-muted">سرعة التسليم</p>
                        <div class="rating-stars">
                            <?php for($i = 1; $i <= 5; $i++): ?>
                                <?php if($i <= round($lab['delivery_speed_rating'] ?? 0)): ?>
                                    <i class="fas fa-star text-warning"></i>
                                <?php else: ?>
                                    <i class="far fa-star text-warning"></i>
                                <?php endif; ?>
                            <?php endfor; ?>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="prosthetic-card">
                <div class="card-body">
                    <div class="section-title"><i class="fas fa-clock ms-2"></i>معلومات التسجيل</div>
                    <p><strong>تاريخ الإنشاء:</strong> <?php echo formatDateTime($lab['created_at']); ?></p>
                    <p><strong>آخر تحديث:</strong> <?php echo formatDateTime($lab['updated_at']); ?></p>
                </div>
            </div>
        </div>
    </div>
    <?php
}

function showAddProstheticWorkTypeForm($pdo) {
    ?>
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="mb-1"><i class="fas fa-plus-circle text-success ms-2"></i>إضافة نوع تركيبة جديد</h4>
            <p class="text-muted mb-0">إضافة نوع جديد من التركيبات السنية</p>
        </div>
        <div>
            <a href="prosthetics.php?tab=work_types" class="btn btn-outline-secondary"><i class="fas fa-arrow-right ms-2"></i>رجوع للقائمة</a>
        </div>
    </div>

    <div class="prosthetic-card">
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
                        <label class="form-label">نوع التركيبة</label>
                        <select class="form-select" name="work_type" required>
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
                    <a href="prosthetics.php?tab=work_types" class="btn btn-secondary">إلغاء</a>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save ms-2"></i>حفظ النوع</button>
                </div>
            </form>
        </div>
    </div>
    <?php
}

function showEditProstheticWorkTypeForm($pdo, $id) {
    if (!$id) {
        showMessage('error', 'معرف نوع التركيبة غير صالح');
        echo "<script>window.location.href = 'prosthetics.php?tab=work_types';</script>";
        exit;
    }
    
    $stmt = $pdo->prepare("SELECT * FROM lab_service_types WHERE id = ? AND lab_type IN ('DENTAL', 'PROSTHETIC')");
    $stmt->execute([$id]);
    $workType = $stmt->fetch(PDO::FETCH_ASSOC);
    
    if (!$workType) {
        showMessage('error', 'نوع التركيبة غير موجود');
        echo "<script>window.location.href = 'prosthetics.php?tab=work_types';</script>";
        exit;
    }
    ?>
    
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="mb-1"><i class="fas fa-edit text-warning ms-2"></i>تعديل نوع التركيبة</h4>
            <p class="text-muted mb-0">رمز النوع: <?php echo htmlspecialchars($workType['type_code']); ?></p>
        </div>
        <div>
            <a href="prosthetics.php?tab=work_types" class="btn btn-outline-secondary"><i class="fas fa-arrow-right ms-2"></i>رجوع للقائمة</a>
        </div>
    </div>

    <div class="prosthetic-card">
        <div class="card-body">
            <form method="POST">
                <input type="hidden" name="action" value="edit_work_type">
                <input type="hidden" name="id" value="<?php echo $workType['id']; ?>">
                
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
                        <label class="form-label">نوع التركيبة</label>
                        <select class="form-select" name="work_type" required>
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
                    <a href="prosthetics.php?tab=work_types" class="btn btn-secondary">إلغاء</a>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save ms-2"></i>حفظ التعديلات</button>
                </div>
            </form>
        </div>
    </div>
    <?php
}

?>