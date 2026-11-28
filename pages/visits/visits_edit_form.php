<?php
// visits_edit_form.php - نموذج تعديل زيارة مع دعم الخدمات حسب القسم
$visit = getVisitById($pdo, $visitId);
$visitServices = getVisitServicesWithTeeth($visitId);
$visitTotal = getVisitTotal($pdo, $visitId);
$allTeeth = getAllTeethForVisit();

// جلب الخدمات الخاصة بقسم الزيارة + أقسام الطبيب المعالج (منطق OR)
$departmentId = $visit['department_id'];

$doctorDeptIds = [];
if (!empty($visit['doctor_id'])) {
    $dStmt = $pdo->prepare("SELECT department_id FROM employee_departments WHERE employee_id = ? AND is_active = 1");
    $dStmt->execute([$visit['doctor_id']]);
    $doctorDeptIds = array_column($dStmt->fetchAll(PDO::FETCH_ASSOC), 'department_id');
}

$svcSql = "SELECT id, service_name_ar, price, currency, is_active FROM services WHERE is_active = 1 AND (department_id = ?";
$svcParams = [$departmentId];
if (!empty($doctorDeptIds)) {
    $ph = implode(',', array_fill(0, count($doctorDeptIds), '?'));
    $svcSql .= " OR department_id IN ($ph)";
    $svcParams = array_merge($svcParams, $doctorDeptIds);
}
$svcSql .= ") ORDER BY service_name_ar";
$svcStmt = $pdo->prepare($svcSql);
$svcStmt->execute($svcParams);
$departmentServices = $svcStmt->fetchAll(PDO::FETCH_ASSOC);

$visitDateFormatted = date('Y-m-d', strtotime($visit['visit_date']));
$checkinTimeFormatted = $visit['checkin_time'] && $visit['checkin_time'] != '0000-00-00 00:00:00' ? date('H:i', strtotime($visit['checkin_time'])) : '';

$departments = getDepartmentsList($pdo);
$doctors = getDoctorsList($pdo);

// التحقق مما إذا كان القسم من أقسام الأسنان (لإظهار زر الأسنان)
$showTeethButton = isDentalDepartment($departmentId);

// أطباء موعد المتابعة: طبيب الزيارة الحالي أولاً + الأطباء النشطون في نفس قسم الزيارة
$followUpDoctors = [];
$fuIdsSeen = [];
if (!empty($visit['doctor_id']) || !empty($departmentId)) {
    $fuStmt = $pdo->prepare("
        SELECT e.id, e.first_name, e.father_name, e.last_name,
               (e.id = ?) AS is_current_doctor
        FROM employees e
        LEFT JOIN employee_departments ed ON ed.employee_id = e.id AND ed.is_active = 1
        WHERE e.employment_status = 'ACTIVE'
          AND (e.employee_type = 'DOCTOR' OR e.employee_type = 'TECHNICIAN')
          AND (e.id = ? OR e.department_id = ? OR ed.department_id = ?)
        GROUP BY e.id, e.first_name, e.father_name, e.last_name
        ORDER BY is_current_doctor DESC, e.first_name, e.last_name
    ");
    $fuStmt->execute([(int)$visit['doctor_id'], (int)$visit['doctor_id'], (int)$departmentId, (int)$departmentId]);
    foreach ($fuStmt->fetchAll(PDO::FETCH_ASSOC) as $fuDoc) {
        $fuId = (int)$fuDoc['id'];
        if (isset($fuIdsSeen[$fuId])) continue;
        $fuIdsSeen[$fuId] = true;
        $fuName = trim(($fuDoc['first_name'] ?? '') . ' ' . ($fuDoc['father_name'] ?? '') . ' ' . ($fuDoc['last_name'] ?? ''));
        if ($fuName === '') $fuName = 'طبيب #' . $fuId;
        $followUpDoctors[] = [
            'id' => $fuId,
            'name' => $fuName,
            'is_current' => !empty($fuDoc['is_current_doctor']),
        ];
    }
}
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h2 class="mb-0">
        <i class="fas fa-edit me-2"></i>تعديل الزيارة
        <small class="text-muted"><?php echo htmlspecialchars($visit['visit_number']); ?></small>
    </h2>
    <a href="visits.php" class="btn btn-secondary"><i class="fas fa-arrow-right me-2"></i>العودة للقائمة</a>
</div>

<div class="row">
    <div class="col-lg-8">
        <div class="form-card role-card card-item mb-4">
            <div class="card-item-header">
                <h5 class="mb-0"><i class="fas fa-edit text-warning ms-2"></i>تعديل بيانات الزيارة</h5>
            </div>
            <div class="card-item-body">
                <form method="POST" action="visits.php?action=edit&id=<?php echo $visitId; ?>" id="editVisitForm">
                    <div class="alert alert-info">
                        <i class="fas fa-info-circle me-2"></i>
                        المريض: <strong><?php echo htmlspecialchars($visit['patient_first_name']) . ' ' . htmlspecialchars($visit['patient_last_name']); ?></strong>
                        - <?php echo htmlspecialchars($visit['patient_number']); ?>
                        <input type="hidden" name="patient_id" value="<?php echo $visit['patient_id']; ?>">
                    </div>
                    
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="doctor_id" class="form-label">الطبيب *</label>
                            <select class="form-select" id="doctor_id" name="doctor_id" required>
                                <option value="">اختر الطبيب</option>
                                <?php foreach ($doctors as $doctor): ?>
                                    <option value="<?php echo $doctor['id']; ?>" 
                                        <?php echo $doctor['id'] == $visit['doctor_id'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($doctor['first_name']) . ' ' . htmlspecialchars($doctor['last_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <div class="col-md-6 mb-3">
                            <label for="department_id" class="form-label">القسم *</label>
                            <select class="form-select" id="department_id" name="department_id" required>
                                <option value="">اختر القسم</option>
                                <?php foreach ($departments as $department): ?>
                                    <option value="<?php echo $department['id']; ?>" 
                                        <?php echo $department['id'] == $visit['department_id'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($department['department_name']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        
                        <div class="col-md-6 mb-3">
                            <label for="visit_date" class="form-label">تاريخ الزيارة *</label>
                            <input type="date" class="form-control" id="visit_date" name="visit_date" 
                                   value="<?php echo $visitDateFormatted; ?>" required>
                        </div>
                        
                        <div class="col-md-6 mb-3">
                            <label for="checkin_time" class="form-label">وقت الدخول *</label>
                            <input type="time" class="form-control" id="checkin_time" name="checkin_time" 
                                   value="<?php echo $checkinTimeFormatted; ?>" required>
                        </div>
                        
                        <div class="col-md-6 mb-3">
                            <label for="visit_type" class="form-label">نوع الزيارة</label>
                            <select class="form-select" id="visit_type" name="visit_type">
                                <option value="APPOINTMENT" <?php echo $visit['visit_type'] == 'APPOINTMENT' ? 'selected' : ''; ?>>موعد</option>
                                <option value="WALK_IN" <?php echo $visit['visit_type'] == 'WALK_IN' ? 'selected' : ''; ?>>بدون موعد</option>
                                <option value="FOLLOW_UP" <?php echo $visit['visit_type'] == 'FOLLOW_UP' ? 'selected' : ''; ?>>متابعة</option>
                            </select>
                        </div>
                        
                        <div class="col-md-6 mb-3">
                            <label for="status" class="form-label">الحالة</label>
                            <select class="form-select" id="status" name="status">
                                <option value="CHECKED_IN" <?php echo $visit['status'] == 'CHECKED_IN' ? 'selected' : ''; ?>>مسجلة الدخول</option>
                                <option value="IN_PROGRESS" <?php echo $visit['status'] == 'IN_PROGRESS' ? 'selected' : ''; ?>>قيد التنفيذ</option>
                                <option value="COMPLETED" <?php echo $visit['status'] == 'COMPLETED' ? 'selected' : ''; ?>>مكتملة</option>
                                <option value="CANCELLED" <?php echo $visit['status'] == 'CANCELLED' ? 'selected' : ''; ?>>ملغاة</option>
                            </select>
                        </div>
                        
                        <div class="col-12 mb-3">
                            <label for="chief_complaint" class="form-label">الشكوى الرئيسية</label>
                            <textarea class="form-control" id="chief_complaint" name="chief_complaint" rows="2"><?php echo htmlspecialchars($visit['chief_complaint'] ?? ''); ?></textarea>
                        </div>
                        
                        <div class="col-12 mb-3">
                            <label for="notes" class="form-label">ملاحظات</label>
                            <textarea class="form-control" id="notes" name="notes" rows="2"><?php echo htmlspecialchars($visit['notes'] ?? ''); ?></textarea>
                        </div>
                    </div>
                    
                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary"><i class="fas fa-save me-2"></i>حفظ التعديلات</button>
                        <a href="visits.php" class="btn btn-secondary">إلغاء</a>
                    </div>
                </form>
            </div>
        </div>
        
        <!-- قسم الخدمات -->
        <div class="form-card role-card card-item">
            <div class="card-item-header">
                <h5 class="mb-0"><i class="fas fa-procedures text-success ms-2"></i>خدمات الزيارة</h5>
                <small>القسم: <strong><?php echo htmlspecialchars($visit['department_name']); ?></strong></small>
            </div>
            <div class="card-item-body">
                <!-- معلومات القسم الحالي -->
                <div class="alert alert-info mb-3">
                    <i class="fas fa-info-circle me-2"></i>
                    يتم عرض خدمات قسم <strong><?php echo htmlspecialchars($visit['department_name']); ?></strong><?php if (!empty($doctorDeptIds)): ?> وأقسام الطبيب المعالج<?php endif; ?> فقط
                </div>
                
                <div class="row mb-3 align-items-end">
                    <div class="col-md-6">
                        <label class="form-label">اختر الخدمة</label>
                        <select class="form-select" id="add_service_id">
                            <option value="">-- اختر خدمة --</option>
                            <?php if (!empty($departmentServices)): ?>
                                <?php foreach ($departmentServices as $service): ?>
                                    <option value="<?php echo $service['id']; ?>" data-price="<?php echo $service['price']; ?>">
                                        <?php echo htmlspecialchars($service['service_name_ar']); ?> - <?php echo formatCurrency($service['price']); ?>
                                    </option>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <option value="">لا توجد خدمات متاحة لهذا القسم</option>
                            <?php endif; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="form-label">الكمية</label>
                        <input type="number" class="form-control" id="service_quantity" value="1" min="1">
                    </div>
                    <?php if ($showTeethButton): ?>
                    <div class="col-md-2">
                        <label class="form-label">&nbsp;</label>
                        <button type="button" class="btn btn-outline-secondary w-100" onclick="openTeethChartForService()" title="اختر الأسنان">
                            <i class="fas fa-tooth"></i> الأسنان
                        </button>
                    </div>
                    <?php endif; ?>
                    <div class="col-md-2">
                        <label class="form-label">&nbsp;</label>
                        <button type="button" class="btn btn-primary w-100" onclick="addServiceToVisitVisits()">
                            <i class="fas fa-plus me-1"></i>إضافة الخدمة
                        </button>
                    </div>
                </div>
                
                <?php if ($showTeethButton): ?>
                <div class="row mb-3">
                    <div class="col-md-12">
                        <input type="text" class="form-control" id="js_tooth_preview" placeholder="الأسنان المختارة" readonly>
                    </div>
                </div>
                <?php endif; ?>
                
                <div id="services_list_container">
                    <?php if (empty($visitServices)): ?>
                        <div class="alert alert-info text-center" id="no_services_msg">
                            <i class="fas fa-info-circle me-2"></i>لم يتم إضافة أي خدمات بعد
                        </div>
                    <?php else: ?>
                        <style>
                        .services-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(320px,1fr)); gap:12px; }
                        .service-card { background:#fff; border:1px solid #e0e0e0; border-radius:12px; padding:14px; box-shadow:0 1px 4px rgba(0,0,0,0.05); transition:box-shadow .2s; }
                        .service-card:hover { box-shadow:0 3px 12px rgba(0,0,0,0.1); }
                        .service-card .sc-header { font-weight:600; font-size:15px; color:#1a1a2e; margin-bottom:10px; padding-bottom:8px; border-bottom:2px solid #f0f0f0; display:flex; align-items:center; gap:6px; }
                        .service-card .sc-row { display:flex; align-items:center; gap:8px; margin-bottom:6px; font-size:13px; }
                        .service-card .sc-label { font-weight:600; color:#6c757d; min-width:60px; font-size:12px; }
                        .service-card .sc-teeth { flex-wrap:wrap; }
                        .service-card .sc-price { display:flex; align-items:center; gap:16px; margin-bottom:8px; }
                        .service-card .sc-price-item { background:#f8f9fa; padding:4px 10px; border-radius:6px; font-size:13px; }
                        .service-card .sc-price-item .val { font-weight:700; color:#16a34a; }
                        .service-card .sc-footer { border-top:1px solid #f0f0f0; padding-top:8px; margin-top:6px; display:flex; gap:6px; justify-content:flex-start; }
                        .service-card .sc-footer .btn { font-size:12px; padding:4px 12px; }
                        .service-card .input-group { width:auto; flex-wrap:nowrap; }
                        .service-card .input-group .btn { padding:2px 8px; font-size:13px; }
                        .service-card .input-group input { width:40px; text-align:center; }
                        .service-card .quantity-input { height:auto; font-size:13px; }
                        .service-card .tooth-badge { display:inline-block; background:#e8f5e9; color:#2e7d32; border-radius:4px; padding:1px 6px; font-size:11px; margin:1px; }
                        .services-total-card { background:linear-gradient(135deg,#1a3a6b,#2a5298); color:#fff; border-radius:12px; padding:12px 18px; margin-top:12px; display:flex; justify-content:space-between; align-items:center; font-size:16px; font-weight:700; }
                        @media (max-width:600px) {
                            .services-grid { grid-template-columns:1fr; }
                            .service-card .sc-price { flex-wrap:wrap; gap:8px; }
                            .service-card .sc-footer { justify-content:center; }
                        }
                        </style>
                        <div id="services_grid" class="services-grid">
                            <?php foreach ($visitServices as $service): ?>
                            <div class="service-card" data-service-id="<?php echo $service['service_id']; ?>" data-service-name="<?php echo htmlspecialchars($service['service_name_ar']); ?>">
                                <div class="sc-header"><i class="fas fa-procedures text-success"></i> <?php echo htmlspecialchars($service['service_name_ar']); ?></div>
                                <div class="sc-row">
                                    <span class="sc-label">الكمية:</span>
                                    <div class="input-group input-group-sm">
                                        <button class="btn btn-outline-secondary" type="button" onclick="decrementQuantity(<?php echo $service['service_id']; ?>, <?php echo $service['quantity']; ?>)">-</button>
                                        <input type="number" class="form-control quantity-input" value="<?php echo $service['quantity']; ?>" min="1" data-service-id="<?php echo $service['service_id']; ?>" id="quantity_<?php echo $service['service_id']; ?>" onchange="updateServiceQuantity(<?php echo $service['service_id']; ?>, this.value)">
                                        <button class="btn btn-outline-secondary" type="button" onclick="incrementQuantity(<?php echo $service['service_id']; ?>, <?php echo $service['quantity']; ?>)">+</button>
                                    </div>
                                </div>
                                <?php if ($showTeethButton): ?>
                                <div class="sc-row sc-teeth">
                                    <span class="sc-label">الأسنان:</span>
                                    <?php echo $service['teeth_badges']; ?>
                                    <?php if (!empty($service['js_tooth'])): ?>
                                    <button type="button" class="btn btn-sm btn-link p-0" onclick="editServiceTeeth(<?php echo $service['service_id']; ?>, '<?php echo addslashes($service['js_tooth']); ?>')" title="تعديل الأسنان"><i class="fas fa-edit text-info"></i></button>
                                    <?php endif; ?>
                                </div>
                                <?php endif; ?>
                                <div class="sc-price">
                                    <span class="sc-price-item">السعر: <span class="val unit-price"><?php echo formatCurrency($service['unit_price']); ?></span></span>
                                    <span class="sc-price-item">الإجمالي: <span class="val total-price" id="total_<?php echo $service['service_id']; ?>"><?php echo formatCurrency($service['final_price']); ?></span></span>
                                </div>
                                <div class="sc-footer">
                                    <?php if (hasPermission('visits', 'allow_edit')): ?>
                                    <button type="button" class="btn btn-warning" onclick="editService(<?php echo $service['service_id']; ?>)" title="تعديل"><i class="fas fa-edit me-1"></i>تعديل</button>
                                    <?php endif; ?>
                                    <?php if (hasPermission('visits', 'allow_delete')): ?>
                                    <button type="button" class="btn btn-danger" onclick="deleteService(<?php echo $service['service_id']; ?>)" title="حذف"><i class="fas fa-trash me-1"></i>حذف</button>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="services-total-card">
                            <span>الإجمالي الكلي</span>
                            <span id="visit_total"><?php echo formatCurrency($visitTotal); ?></span>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    
    <div class="col-lg-4">
        <div class="form-card role-card card-item">
            <div class="card-item-header">
                <h6 class="mb-0"><i class="fas fa-info-circle text-info ms-2"></i>معلومات الزيارة</h6>
            </div>
            <div class="card-item-body">
                <p><strong>رقم الزيارة:</strong> <?php echo htmlspecialchars($visit['visit_number']); ?></p>
                <p><strong>تاريخ الإنشاء:</strong> <?php echo formatDateTime($visit['created_at']); ?></p>
                <p><strong>آخر تحديث:</strong> <?php echo formatDateTime($visit['updated_at']); ?></p>
                
                <div class="mt-3">
                    <h6 class="border-bottom pb-2">الإجراءات السريعة:</h6>
                    <div class="d-grid gap-2">
                        <?php if ($visit['status'] == 'CHECKED_IN' && hasPermission('visits', 'allow_edit')): ?>
                        <button onclick="confirmCancel(<?php echo $visitId; ?>)" class="btn btn-danger btn-sm">
                            <i class="fas fa-times me-2"></i>إلغاء الزيارة
                        </button>
                        <?php endif; ?>
                        <?php if (in_array($visit['status'], ['CHECKED_IN', 'IN_PROGRESS']) && hasPermission('visits', 'allow_edit')): ?>
                        <button onclick="confirmComplete(<?php echo $visitId; ?>)" class="btn btn-success btn-sm">
                            <i class="fas fa-check me-2"></i>إكمال الزيارة
                        </button>
                        <button onclick="confirmFreeComplete(<?php echo $visitId; ?>)" class="btn btn-outline-success btn-sm">
                            <i class="fas fa-gift me-2"></i>زيارة مجانية
                        </button>
                        <?php endif; ?>
                        <a href="../patients/patients.php?action=view&id=<?php echo $visit['patient_id']; ?>" class="btn btn-info btn-sm">
                            <i class="fas fa-user me-2"></i>عرض بيانات المريض
                        </a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- مودال إكمال الزيارة -->
<div class="modal fade" id="completeVisitModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title"><i class="fas fa-check-circle me-2"></i>إكمال الزيارة</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <!-- الخدمات -->
                <div class="alert alert-info mb-2">
                    <strong><span id="cv_svc_count">0</span> خدمات</strong> | الإجمالي: <strong><span id="cv_total">0.00</span> USD</strong>
                </div>
                <!-- الخصم والضريبة -->
                <div class="row g-2 mb-2">
                    <div class="col-md-3"><label class="form-label small">🏷️ خصم %</label><input type="number" class="form-control form-control-sm" id="cv_disc_pct" value="0" oninput="calcCompletion()"></div>
                    <div class="col-md-3"><label class="form-label small">خصم ثابت USD</label><input type="number" class="form-control form-control-sm" id="cv_disc_fixed" value="0.00"  oninput="calcCompletion()"></div>
                    <div class="col-md-2"><label class="form-label small">📊 ضريبة %</label><input type="number" class="form-control form-control-sm" id="cv_tax_pct" value="0" oninput="calcCompletion()"></div>
                    <div class="col-md-4"><label class="form-label small">سبب الخصم</label><input type="text" class="form-control form-control-sm" id="cv_disc_reason" placeholder="اختياري"></div>
                </div>
                <!-- الصافي -->
                <div class="text-center mb-3 p-2 bg-light rounded"><strong>💰 الصافي: <span id="cv_net" style="font-size:1.2em;">0.00</span> USD</strong> <small class="text-muted">(الإجمالي - الخصم + الضريبة)</small></div>
                <!-- الدفع -->
                <div class="row g-2 mb-2">
                    <div class="col-md-3"><label class="form-label small">💵 المدفوع</label><input type="number" class="form-control form-control-sm" id="cv_paid" value="0.00" oninput="calcCompletion()"></div>
                    <div class="col-md-2"><label class="form-label small">العملة</label><select class="form-select form-select-sm" id="cv_currency" onchange="onCurrencyChange()"><?php try{$cs=$pdo->query("SELECT currency_code FROM currencies WHERE is_active=1 ORDER BY is_primary DESC, currency_code");while($c=$cs->fetch(PDO::FETCH_ASSOC))echo"<option value='{$c['currency_code']}'>".$c['currency_code']."</option>";}catch(Exception $e){echo"<option value='USD'>USD</option>";}?></select></div>
                    <div class="col-md-2"><label class="form-label small">💱 سعر الصرف</label><input type="number" class="form-control form-control-sm" id="cv_rate" value="1.0000" oninput="calcCompletion()"></div>
                    <div class="col-md-3"><label class="form-label small">💲 المعادل USD</label><input type="number" class="form-control form-control-sm" id="cv_equiv" value="0.00" onchange="onEquivChange()"></div>
                    <div class="col-md-2"><label class="form-label small">💳 طريقة</label><select class="form-select form-select-sm" id="cv_method"><?php $pmStmt=$pdo->query("SELECT id,method_name_ar FROM payment_methods WHERE is_active=1 LIMIT 10");while($pm=$pmStmt->fetch(PDO::FETCH_ASSOC))echo"<option value='{$pm['id']}'>".htmlspecialchars($pm['method_name_ar'])."</option>";?></select></div>
                </div>
                <div class="mb-2"><strong>📝 المتبقي: <span id="cv_remaining">0.00</span> USD</strong></div>
                <!-- المرتجع / الدفعة تحت الحساب -->
                <div id="cv_refund_section" style="display:none;" class="border-top pt-2 mt-2">
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" id="cv_under_account" onchange="toggleUnderAccount()">
                        <label class="form-check-label small" for="cv_under_account">💎 تحويل الفائض إلى <strong>دفعة تحت الحساب</strong> (رصيد دائن للمريض)</label>
                    </div>
                    <div id="cv_refund_fields">
                        <h6 class="text-warning">🔄 فائض سيتم إرجاعه</h6>
                        <div class="row g-2">
                            <div class="col-md-3"><label class="form-label small">مبلغ الإرجاع</label><input type="number" class="form-control form-control-sm" id="cv_ref_amt" value="0.00" oninput="onRefAmtChange()"></div>
                            <div class="col-md-2"><label class="form-label small">العملة</label><select class="form-select form-select-sm" id="cv_ref_currency" onchange="onRefCurrencyChange()"><?php try{$cs2=$pdo->query("SELECT currency_code FROM currencies WHERE is_active=1 ORDER BY is_primary DESC, currency_code");while($c2=$cs2->fetch(PDO::FETCH_ASSOC))echo"<option value='{$c2['currency_code']}'>".$c2['currency_code']."</option>";}catch(Exception $e){echo"<option value='USD'>USD</option>";}?></select></div>
                            <div class="col-md-2"><label class="form-label small">سعر الصرف</label><input type="number" class="form-control form-control-sm" id="cv_ref_rate" value="1.0000" oninput="onRefRateChange()"></div>
                            <div class="col-md-2"><label class="form-label small">المعادل USD</label><span id="cv_ref_usd">0.00</span></div>
                            <div class="col-md-3"></div>
                        </div>
                    </div>
                </div>
                <!-- ملاحظات -->
                <div class="mt-2"><label class="form-label small">📝 ملاحظات الفاتورة</label><textarea class="form-control form-control-sm" id="cv_notes" rows="2" placeholder="ملاحظات عامة على الفاتورة..."></textarea></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                <button type="button" class="btn btn-success" id="btnConfirmComplete" onclick="submitCompleteVisit()"><i class="fas fa-check me-1"></i>إكمال وإنشاء فاتورة</button>
            </div>
        </div>
    </div>
</div>

<!-- مودال موعد المتابعة (قائمة الانتظار) -->
<div class="modal fade" id="followUpModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-info text-white">
                <h5 class="modal-title"><i class="fas fa-calendar-plus me-2"></i>موعد متابعة</h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-info mb-3">
                    <i class="fas fa-info-circle me-1"></i>سيتم تسجيل المريض في قائمة انتظار المواعيد قبل تسجيل الدفعة.
                </div>
                <label for="fu_doctor" class="form-label">الطبيب المطلوب للمتابعة *</label>
                <select class="form-select" id="fu_doctor"></select>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                <button type="button" class="btn btn-info text-white" id="btnConfirmFollowUp" onclick="confirmFollowUp()"><i class="fas fa-check me-1"></i>تأكيد التسجيل في الانتظار</button>
            </div>
        </div>
    </div>
</div>

<!-- مودال خريطة الأسنان -->
<div class="modal fade" id="teethChartModal" tabindex="-1" aria-labelledby="teethChartModalLabel" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable modal-fullscreen-sm-down">
        <div class="modal-content">
            <div class="modal-header bg-primary text-white">
                <h5 class="modal-title" id="teethChartModalLabel">
                    <i class="fas fa-tooth me-2"></i>خريطة الأسنان
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="tooth-type-toggle">
                    <button type="button" class="tooth-type-btn active" data-type="permanent">
                        <i class="fas fa-tooth"></i> الأسنان الدائمة
                    </button>
                    <button type="button" class="tooth-type-btn" data-type="deciduous">
                        <i class="fas fa-baby-carriage"></i> الأسنان اللبنية
                    </button>
                </div>
                
                <div class="tooth-chart" id="toothChart"></div>
                
                <div class="legend">
                    <div class="legend-item">
                        <div class="legend-color selected"></div>
                        <span>🟢 السن محدد</span>
                    </div>
                    <div class="legend-item">
                        <div class="legend-color unselected"></div>
                        <span>🔴 السن غير محدد</span>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إغلاق</button>
                <button type="button" class="btn btn-primary" id="confirmTeethSelection">
                    <i class="fas fa-check me-1"></i>تأكيد اختيار الأسنان
                </button>
            </div>
        </div>
    </div>
</div>

<!-- مودال تعديل الخدمة -->
<div class="modal fade" id="editServiceModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header bg-warning text-dark">
                <h5 class="modal-title"><i class="fas fa-edit me-2"></i>تعديل الخدمة</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="edit_service_id">
                <div class="mb-3">
                    <label class="form-label">اسم الخدمة</label>
                    <input type="text" class="form-control" id="edit_service_name" readonly>
                </div>
                <div class="mb-3">
                    <label class="form-label">الكمية</label>
                    <input type="number" class="form-control" id="edit_service_quantity" min="1">
                </div>
                <div class="mb-3">
                    <label class="form-label">سعر الوحدة</label>
                    <input type="number" class="form-control" id="edit_service_price" step="0.01">
                </div>
                <?php if ($showTeethButton): ?>
                <div class="mb-3">
                    <label class="form-label">الأسنان</label>
                    <div class="input-group">
                        <input type="text" class="form-control" id="edit_js_tooth_preview" placeholder="اختر الأسنان" readonly>
                        <button type="button" class="btn btn-outline-secondary" onclick="openEditTeethChart()">
                            <i class="fas fa-tooth"></i>
                        </button>
                    </div>
                </div>
                <?php endif; ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                <button type="button" class="btn btn-primary" onclick="saveServiceEdit()">حفظ التعديلات</button>
            </div>
        </div>
    </div>
</div>

<script>
// CSRF token for AJAX requests
var csrfToken = '<?php echo $_SESSION['csrf_token']; ?>';

// بيانات الأسنان من PHP
const allTeethData = <?php echo json_encode($allTeeth); ?>;
console.log('عدد الأسنان المحملة:', allTeethData.length);

let currentSelectedTeeth = [];
let currentVisitId = <?php echo $visitId; ?>;
let currentServiceTeeth = '';
let editServiceId = null;
let editSelectedTeeth = [];
let showTeethButton = <?php echo $showTeethButton ? 'true' : 'false'; ?>;
let canDeleteVisitService = <?php echo canDelete('visits') ? 'true' : 'false'; ?>;
let canEditVisitService = <?php echo hasPermission('visits', 'allow_edit') ? 'true' : 'false'; ?>;

// أسعار الصرف المحملة مسبقاً
let exchangeRates = <?php 
$rates = ['USD' => 1, 'EUR' => 0.92, 'TRY' => 44.5, 'SYP' => 125, 'GBP' => 0.79, 'SAR' => 3.75];
try {
    $rs = $pdo->prepare("
        SELECT er.target_currency, er.exchange_rate
        FROM exchange_rates er
        INNER JOIN (
            SELECT target_currency, MAX(id) AS max_id
            FROM exchange_rates
            WHERE base_currency = 'USD' AND is_active = 1
            GROUP BY target_currency
        ) latest
            ON latest.target_currency = er.target_currency
           AND latest.max_id = er.id
        WHERE er.base_currency = 'USD' AND er.is_active = 1
        ORDER BY er.target_currency
    ");
    $rs->execute();
    while($r = $rs->fetch(PDO::FETCH_ASSOC)) $rates[$r['target_currency']] = (float)$r['exchange_rate'];
} catch(Exception $e) {
    logException('visits_edit_form:loadExchangeRates', $e);
}
echo json_encode($rates, JSON_UNESCAPED_UNICODE);
?>;

// دوال خريطة الأسنان (تعمل فقط إذا كان showTeethButton = true)
function renderToothChartByType(toothType = 'permanent', targetArray = null) {
    if (!showTeethButton) return;
    
    if (allTeethData.length === 0) {
        document.getElementById('toothChart').innerHTML = '<div class="alert alert-danger text-center">لا توجد بيانات للأسنان. يرجى تشغيل سكريبت SQL الخاص بجدول teeth.</div>';
        return;
    }
    
    const teethArray = targetArray !== null ? targetArray : currentSelectedTeeth;
    const filteredTeeth = allTeethData.filter(t => t.tooth_type === toothType.toUpperCase());
    const upperTeeth = filteredTeeth.filter(t => t.arch === 'UPPER').sort((a, b) => a.display_order - b.display_order);
    const lowerTeeth = filteredTeeth.filter(t => t.arch === 'LOWER').sort((a, b) => a.display_order - b.display_order);
    
    let html = '';
    
    html += `<div class="arch"><div class="arch-title">🦷 الفك العلوي</div><div class="teeth-row">`;
    upperTeeth.forEach(tooth => {
        const isSelected = teethArray.includes(tooth.fdi_code);
        html += `<div class="tooth ${isSelected ? 'selected' : ''}" data-tooth-code="${tooth.fdi_code}" onclick="toggleToothInChart('${tooth.fdi_code}')">
                    <div class="tooth-code">${tooth.fdi_code}</div>
                    <div class="tooth-name">${tooth.short_name_ar ? tooth.short_name_ar.substring(0, 6) : ''}</div>
                </div>`;
    });
    html += `</div></div>`;
    
    html += `<div class="arch"><div class="arch-title">🦷 الفك السفلي</div><div class="teeth-row">`;
    lowerTeeth.forEach(tooth => {
        const isSelected = teethArray.includes(tooth.fdi_code);
        html += `<div class="tooth ${isSelected ? 'selected' : ''}" data-tooth-code="${tooth.fdi_code}" onclick="toggleToothInChart('${tooth.fdi_code}')">
                    <div class="tooth-code">${tooth.fdi_code}</div>
                    <div class="tooth-name">${tooth.short_name_ar ? tooth.short_name_ar.substring(0, 6) : ''}</div>
                </div>`;
    });
    html += `</div></div>`;
    
    document.getElementById('toothChart').innerHTML = html;
}

function toggleToothInChart(toothCode) {
    if (!showTeethButton) return;
    
    const index = currentSelectedTeeth.indexOf(toothCode);
    if (index === -1) {
        currentSelectedTeeth.push(toothCode);
    } else {
        currentSelectedTeeth.splice(index, 1);
    }
    
    document.querySelectorAll('.tooth').forEach(tooth => {
        const code = tooth.getAttribute('data-tooth-code');
        if (currentSelectedTeeth.includes(code)) {
            tooth.classList.add('selected');
        } else {
            tooth.classList.remove('selected');
        }
    });
}

function openTeethChartForService() {
    if (!showTeethButton) return;
    
    currentSelectedTeeth = currentServiceTeeth ? currentServiceTeeth.split(';').map(t => t.trim()).filter(t => t) : [];
    renderToothChartByType('permanent');
    
    document.querySelectorAll('.tooth-type-btn').forEach(btn => {
        btn.classList.remove('active');
        if (btn.getAttribute('data-type') === 'permanent') btn.classList.add('active');
    });
    
    $('#teethChartModal').modal('show');
}

function openEditTeethChart() {
    if (!showTeethButton) return;
    
    currentSelectedTeeth = editSelectedTeeth ? editSelectedTeeth.slice() : [];
    renderToothChartByType('permanent');
    
    document.querySelectorAll('.tooth-type-btn').forEach(btn => {
        btn.classList.remove('active');
        if (btn.getAttribute('data-type') === 'permanent') btn.classList.add('active');
    });
    
    $('#teethChartModal').modal('show');
}

if (document.getElementById('confirmTeethSelection')) {
    document.getElementById('confirmTeethSelection').addEventListener('click', function() {
        if (!showTeethButton) return;
        
        let toothString = currentSelectedTeeth.filter(t => t && t.trim()).join('; ');
        if (toothString) toothString += ';';
        
        if (editServiceId !== null) {
            editSelectedTeeth = [...currentSelectedTeeth.filter(t => t && t.trim())];
            document.getElementById('edit_js_tooth_preview').value = toothString;
        } else {
            currentServiceTeeth = toothString;
            document.getElementById('js_tooth_preview').value = toothString;
        }
        $('#teethChartModal').modal('hide');
    });
}

document.querySelectorAll('.tooth-type-btn').forEach(btn => {
    btn.addEventListener('click', function() {
        if (!showTeethButton) return;
        
        document.querySelectorAll('.tooth-type-btn').forEach(b => b.classList.remove('active'));
        this.classList.add('active');
        renderToothChartByType(this.getAttribute('data-type'));
    });
});

// دوال إدارة الكمية
function decrementQuantity(serviceId, currentQty) {
    if (currentQty > 1) {
        updateServiceQuantity(serviceId, currentQty - 1);
    }
}

function incrementQuantity(serviceId, currentQty) {
    updateServiceQuantity(serviceId, currentQty + 1);
}

// دوال إدارة الخدمات
function addServiceToVisitVisits() {
    var serviceId = $('#add_service_id').val();
    var quantity = $('#service_quantity').val();
    var teethValue = showTeethButton ? currentServiceTeeth : '';
    
    if (!serviceId) {
        alert('الرجاء اختيار خدمة');
        return;
    }
    
    $.ajax({
        url: 'visits.php?action=add_service',
        type: 'POST',
        data: {
            csrf_token: csrfToken,
            visit_id: currentVisitId,
            service_id: serviceId,
            quantity: quantity,
            js_tooth: teethValue
        },
        dataType: 'json',
        success: function(response) {
            if (response.success) {
                updateServicesTable(response.services, response.total);
                $('#add_service_id').val('');
                $('#service_quantity').val('1');
                if (showTeethButton) {
                    currentServiceTeeth = '';
                    $('#js_tooth_preview').val('');
                }
            } else {
                alert(response.message);
            }
        },
        error: function() {
            alert('حدث خطأ في إضافة الخدمة');
        }
    });
}

function editService(serviceId) {
    var row = $('.service-card[data-service-id="' + serviceId + '"]');
    if (row.length === 0) { alert('لم يتم العثور على الخدمة'); return; }
    var serviceName = row.data('service-name');
    var quantity = row.find('.quantity-input').val();
    var unitPrice = row.find('.unit-price').text().replace(/[^0-9.]/g, '');
    
    editServiceId = serviceId;
    $('#edit_service_id').val(serviceId);
    $('#edit_service_name').val(serviceName);
    $('#edit_service_quantity').val(quantity);
    $('#edit_service_price').val(unitPrice);
    
    if (showTeethButton) {
        editSelectedTeeth = [];
        var teethBadges = row.find('.sc-teeth .tooth-badge');
        teethBadges.each(function() {
            var code = $(this).text().trim();
            if (code) editSelectedTeeth.push(code);
        });
        $('#edit_js_tooth_preview').val(editSelectedTeeth.filter(t => t).join('; ') + (editSelectedTeeth.length > 0 ? ';' : ''));
    }
    
    $('#editServiceModal').modal('show');
}

function saveServiceEdit() {
    var serviceId = $('#edit_service_id').val();
    var quantity = $('#edit_service_quantity').val();
    var unitPrice = $('#edit_service_price').val();
    var teethValue = showTeethButton ? $('#edit_js_tooth_preview').val() : '';
    
    $.ajax({
        url: 'visits.php?action=update_service_full',
        type: 'POST',
        data: {
            csrf_token: csrfToken,
            visit_id: currentVisitId,
            service_id: serviceId,
            quantity: quantity,
            unit_price: unitPrice,
            js_tooth: teethValue
        },
        dataType: 'json',
        success: function(response) {
            if (response.success) {
                updateServicesTable(response.services, response.total);
                $('#editServiceModal').modal('hide');
                editServiceId = null;
                if (showTeethButton) editSelectedTeeth = [];
            } else {
                alert(response.message);
            }
        },
        error: function() {
            alert('حدث خطأ في تعديل الخدمة');
        }
    });
}

function editServiceTeeth(serviceId, currentTeeth) {
    if (!showTeethButton) return;
    
    editServiceId = serviceId;
    editSelectedTeeth = currentTeeth ? currentTeeth.split(';').map(t => t.trim()).filter(t => t) : [];
    currentSelectedTeeth = [...editSelectedTeeth];
    renderToothChartByType('permanent');
    
    var originalConfirm = document.getElementById('confirmTeethSelection').onclick;
    document.getElementById('confirmTeethSelection').onclick = function() {
        let toothString = currentSelectedTeeth.filter(t => t && t.trim()).join('; ');
        if (toothString) toothString += ';';
        
        $.ajax({
            url: 'visits.php?action=update_service_teeth',
            type: 'POST',
            data: {
                csrf_token: csrfToken,
                visit_id: currentVisitId,
                service_id: editServiceId,
                js_tooth: toothString
            },
            dataType: 'json',
            success: function(response) {
                if (response.success) {
                    updateServicesTable(response.services, response.total);
                } else {
                    alert(response.message);
                }
            },
            error: function() {
                alert('حدث خطأ في تحديث الأسنان');
            }
        });
        
        $('#teethChartModal').modal('hide');
        editServiceId = null;
        editSelectedTeeth = [];
        
        document.getElementById('confirmTeethSelection').onclick = originalConfirm;
    };
    
    $('#teethChartModal').modal('show');
}

function deleteService(serviceId) {
    if (!confirm('هل أنت متأكد من حذف هذه الخدمة؟ لا يمكن التراجع عن هذا الإجراء.')) return;
    
    $.ajax({
        url: 'visits.php?action=remove_service',
        type: 'POST',
        data: { csrf_token: csrfToken, visit_id: currentVisitId, service_id: serviceId },
        dataType: 'json',
        success: function(response) {
            if (response.success) {
                updateServicesTable(response.services, response.total);
            } else {
                alert(response.message);
            }
        },
        error: function() {
            alert('حدث خطأ في حذف الخدمة');
        }
    });
}

function updateServiceQuantity(serviceId, quantity) {
    $.ajax({
        url: 'visits.php?action=update_service_quantity',
        type: 'POST',
        data: { csrf_token: csrfToken, visit_id: currentVisitId, service_id: serviceId, quantity: quantity },
        dataType: 'json',
        success: function(response) {
            if (response.success) {
                updateServicesTable(response.services, response.total);
            } else {
                alert(response.message);
            }
        },
        error: function() { alert('حدث خطأ في تحديث الكمية'); }
    });
}

function updateServicesTable(services, total) {
    if (services.length === 0) {
        $('#services_list_container').html('<div class="alert alert-info text-center" id="no_services_msg"><i class="fas fa-info-circle me-2"></i>لم يتم إضافة أي خدمات بعد</div>');
        return;
    }
    
    let html = '<div class="services-grid" id="services_grid">';
    for (let i = 0; i < services.length; i++) {
        let s = services[i];
        let teethHtml = '';
        if (showTeethButton) {
            teethHtml = s.teeth_badges;
            if (s.js_tooth && s.js_tooth.trim()) {
                teethHtml += `<button type="button" class="btn btn-sm btn-link p-0" onclick="editServiceTeeth(${s.service_id}, '${s.js_tooth.replace(/'/g, "\\'")}')" title="تعديل الأسنان">
                                <i class="fas fa-edit text-info"></i>
                              </button>`;
            }
        }
        let teethRow = showTeethButton ? `<div class="sc-row sc-teeth"><span class="sc-label">الأسنان:</span>${teethHtml}</div>` : '';
        
        html += `
            <div class="service-card" data-service-id="${s.service_id}" data-service-name="${s.service_name_ar}">
                <div class="sc-header"><i class="fas fa-procedures text-success"></i> ${s.service_name_ar}</div>
                <div class="sc-row">
                    <span class="sc-label">الكمية:</span>
                    <div class="input-group input-group-sm">
                        <button class="btn btn-outline-secondary" type="button" onclick="decrementQuantity(${s.service_id}, ${s.quantity})">-</button>
                        <input type="number" class="form-control quantity-input" value="${s.quantity}" min="1" data-service-id="${s.service_id}" id="quantity_${s.service_id}" onchange="updateServiceQuantity(${s.service_id}, this.value)">
                        <button class="btn btn-outline-secondary" type="button" onclick="incrementQuantity(${s.service_id}, ${s.quantity})">+</button>
                    </div>
                </div>
                ${teethRow}
                <div class="sc-price">
                    <span class="sc-price-item">السعر: <span class="val unit-price">${formatCurrency(s.unit_price)}</span></span>
                    <span class="sc-price-item">الإجمالي: <span class="val total-price" id="total_${s.service_id}">${formatCurrency(s.final_price)}</span></span>
                </div>
                <div class="sc-footer">
                    ${canEditVisitService ? `<button type="button" class="btn btn-warning" onclick="editService(${s.service_id})" title="تعديل"><i class="fas fa-edit me-1"></i>تعديل</button>` : ''}
                    ${canDeleteVisitService ? `<button type="button" class="btn btn-danger" onclick="deleteService(${s.service_id})" title="حذف"><i class="fas fa-trash me-1"></i>حذف</button>` : ''}
                </div>
            </div>`;
    }
    html += '</div><div class="services-total-card"><span>الإجمالي الكلي</span><span id="visit_total">' + formatCurrency(total) + '</span></div>';
    
    $('#services_list_container').html(html);
}

function formatCurrency(amount) { return parseFloat(amount).toFixed(2) + ' $'; }
function confirmCancel(id) { if(confirm('هل أنت متأكد من إلغاء هذه الزيارة؟')) window.location.href = 'visits.php?action=cancel&id=' + id; }
var followUpDoctors = <?= json_encode($followUpDoctors, JSON_UNESCAPED_UNICODE) ?>;
var followUpState = { next: 'payment', visitId: 0, doctorId: 0, registered: false };

function openCompleteModal(id) {
    var total = document.getElementById('visit_total')?.innerText?.replace(/[^0-9.]/g, '') || '0';
    var count = document.querySelectorAll('#services_tbody tr')?.length || 0;
    document.getElementById('cv_svc_count').innerText = count;
    document.getElementById('cv_total').innerText = parseFloat(total).toFixed(2) + ' USD';
    document.getElementById('cv_paid').value = '0';
    document.getElementById('cv_currency').value = 'USD';
    document.getElementById('cv_rate').value = '1.0000';
    document.getElementById('cv_equiv').value = '0.00';
    document.getElementById('cv_disc_pct').value = '0';
    document.getElementById('cv_disc_fixed').value = '0.00';
    document.getElementById('cv_tax_pct').value = '0';
    document.getElementById('cv_disc_reason').value = '';
    document.getElementById('cv_notes').value = '';
    document.getElementById('cv_refund_section').style.display = 'none';
    calcCompletion();
    $('#completeVisitModal').modal('show');
}

function confirmComplete(id) {
    if (!confirm('هل يحتاج المريض لموعد لاحق (موعد متابعة)؟')) {
        openCompleteModal(id);
        return;
    }
    followUpState = { next: 'payment', visitId: id, doctorId: 0, registered: false };
    showFollowUpModal();
}

function showFollowUpModal() {
    var sel = document.getElementById('fu_doctor');
    sel.innerHTML = '';
    if (!followUpDoctors.length) {
        sel.innerHTML = '<option value="0">طبيب الزيارة (افتراضي)</option>';
    } else {
        followUpDoctors.forEach(function (d) {
            var o = document.createElement('option');
            o.value = d.id;
            o.textContent = d.name + (d.is_current ? ' (طبيب الزيارة)' : '');
            if (d.is_current) o.selected = true;
            sel.appendChild(o);
        });
    }
    $('#followUpModal').modal('show');
}

function confirmFollowUp() {
    if (!followUpState.visitId) return;
    var doctorId = document.getElementById('fu_doctor').value;
    var id = followUpState.visitId;
    var btn = document.getElementById('btnConfirmFollowUp');
    $('#followUpModal').modal('hide');
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> جاري...';
    fetch('visits.php?action=add_waiting_list&id=' + id + '&doctor_id=' + doctorId + '&csrf_token=' + (window.csrfToken || ''))
        .then(function (r) { return r.json(); })
        .then(function (data) {
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-check me-1"></i>تأكيد التسجيل في الانتظار';
            if (!data.success) { alert('⚠️ ' + data.message); return; }
            followUpState.doctorId = doctorId;
            followUpState.registered = true;
            if (followUpState.next === 'free') {
                if (confirm('تم تسجيل المريض في قائمة الانتظار.\nهل أنت متأكد من إكمال الزيارة كزيارة مجانية؟ لن يتم إنشاء فاتورة.')) {
                    window.location.href = 'visits.php?action=complete_free&id=' + id + '&follow_up=1&follow_doctor_id=' + doctorId;
                }
            } else {
                alert('✅ ' + data.message);
                openCompleteModal(id);
            }
        })
        .catch(function () {
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-check me-1"></i>تأكيد التسجيل في الانتظار';
            alert('❌ تعذر تسجيل قائمة الانتظار');
        });
}

function calcCompletion() {
    var total = parseFloat(document.getElementById('cv_total').innerText.replace(/[^0-9.]/g,'')) || 0;
    var discPct = parseFloat(document.getElementById('cv_disc_pct').value) || 0;
    var discFixed = parseFloat(document.getElementById('cv_disc_fixed').value) || 0;
    var taxPct = parseFloat(document.getElementById('cv_tax_pct').value) || 0;
    var paid = parseFloat(document.getElementById('cv_paid').value) || 0;
    var rate = parseFloat(document.getElementById('cv_rate').value) || 1;
    
    var discAmt = total * discPct / 100 + discFixed;
    var taxable = total - discAmt;
    var taxAmt = taxable * taxPct / 100;
    var net = taxable + taxAmt;
    
    document.getElementById('cv_net').innerText = net.toFixed(2);
    document.getElementById('cv_remaining').innerText = (net > 0 ? net.toFixed(2) : '0.00');
    
    // المعادل بالدولار = المدفوع / سعر الصرف
    var equiv = rate > 0 ? paid / rate : 0;
    document.getElementById('cv_equiv').value = equiv.toFixed(2);
    
    // المتبقي / الفائض
    if (equiv > net && net > 0) {
        var surplus = equiv - net;
        document.getElementById('cv_remaining').innerText = '0.00';
        document.getElementById('cv_refund_section').style.display = 'block';
        document.getElementById('cv_ref_amt').value = surplus.toFixed(2);
        document.getElementById('cv_ref_currency').value = 'USD';
        document.getElementById('cv_ref_rate').value = '1.0000';
        calcRefund();
    } else {
        document.getElementById('cv_refund_section').style.display = 'none';
        document.getElementById('cv_remaining').innerText = Math.max(0, net - equiv).toFixed(2);
    }
}

function onCurrencyChange() {
    var currency = document.getElementById('cv_currency').value;
    if (currency === 'USD') { document.getElementById('cv_rate').value = '1.0000'; calcCompletion(); return; }
    var rate = exchangeRates[currency] || 1;
    document.getElementById('cv_rate').value = parseFloat(rate).toFixed(4);
    calcCompletion();
}

function onEquivChange() {
    var equiv = parseFloat(document.getElementById('cv_equiv').value) || 0;
    var paid = parseFloat(document.getElementById('cv_paid').value) || 0;
    if (paid > 0 && equiv > 0) document.getElementById('cv_rate').value = (paid / equiv).toFixed(4);
    calcCompletion();
}

function calcRefund() {
    // المعادل USD ثابت = الفائض
    var net = parseFloat(document.getElementById('cv_net').innerText) || 0;
    var equiv = parseFloat(document.getElementById('cv_equiv').value) || 0;
    var surplus = Math.max(0, equiv - net);
    document.getElementById('cv_ref_usd').innerText = surplus.toFixed(2);
}

function toggleUnderAccount() {
    var checked = document.getElementById('cv_under_account').checked;
    document.getElementById('cv_refund_fields').style.display = checked ? 'none' : 'block';
    if (checked) {
        document.getElementById('cv_ref_amt').value = '0.00';
        document.getElementById('cv_ref_usd').innerText = '0.00';
    } else {
        calcCompletion();
    }
}

function onRefCurrencyChange() {
    var currency = document.getElementById('cv_ref_currency').value;
    var surplus = parseFloat(document.getElementById('cv_ref_usd').innerText) || 0;
    if (currency === 'USD') {
        document.getElementById('cv_ref_rate').value = '1.0000';
        document.getElementById('cv_ref_amt').value = surplus.toFixed(2);
        return;
    }
    var rate = exchangeRates[currency] || 1;
    document.getElementById('cv_ref_rate').value = parseFloat(rate).toFixed(4);
    document.getElementById('cv_ref_amt').value = (surplus * rate).toFixed(2);
}

function onRefAmtChange() {
    var refAmt = parseFloat(document.getElementById('cv_ref_amt').value) || 0;
    var surplus = parseFloat(document.getElementById('cv_ref_usd').innerText) || 0;
    if (surplus > 0 && refAmt > 0) {
        document.getElementById('cv_ref_rate').value = (refAmt / surplus).toFixed(4);
    }
}

function onRefRateChange() {
    var refRate = parseFloat(document.getElementById('cv_ref_rate').value) || 1;
    var surplus = parseFloat(document.getElementById('cv_ref_usd').innerText) || 0;
    document.getElementById('cv_ref_amt').value = (surplus * refRate).toFixed(2);
}

function submitCompleteVisit() {
    var btn = document.getElementById('btnConfirmComplete');
    var total = parseFloat(document.getElementById('cv_total').innerText.replace(/[^0-9.]/g,'')) || 0;
    var paid = parseFloat(document.getElementById('cv_paid').value) || 0;
    var currency = document.getElementById('cv_currency').value;
    var rate = parseFloat(document.getElementById('cv_rate').value) || 1;
    var equiv = parseFloat(document.getElementById('cv_equiv').value) || 0;
    var method = document.getElementById('cv_method').value;
    var discPct = parseFloat(document.getElementById('cv_disc_pct').value) || 0;
    var discFixed = parseFloat(document.getElementById('cv_disc_fixed').value) || 0;
    var discReason = document.getElementById('cv_disc_reason').value;
    var taxPct = parseFloat(document.getElementById('cv_tax_pct').value) || 0;
    var notes = document.getElementById('cv_notes').value;
    
    // المرتجع / الدفعة تحت الحساب
    var underAccount = document.getElementById('cv_under_account').checked;
    var refAmt = 0, refCurrency = '', refRate = 0, refUsd = 0;
    if (!underAccount && document.getElementById('cv_refund_section').style.display !== 'none') {
        refAmt = parseFloat(document.getElementById('cv_ref_amt').value) || 0;
        refCurrency = document.getElementById('cv_ref_currency').value;
        refRate = parseFloat(document.getElementById('cv_ref_rate').value) || 1;
        refUsd = parseFloat(document.getElementById('cv_ref_usd').innerText) || 0;
    }
    
    btn.disabled = true;
    btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> جاري...';
    
    var body = 'id=' + <?= $visitId ?> +
        '&paid_amount=' + paid +
        '&paid_currency=' + currency +
        '&exchange_rate=' + rate +
        '&equivalent_usd=' + equiv +
        '&payment_method_id=' + method +
        '&discount_percentage=' + discPct +
        '&discount_fixed=' + discFixed +
        '&discount_reason=' + encodeURIComponent(discReason) +
        '&tax_percentage=' + taxPct +
        '&notes=' + encodeURIComponent(notes) +
        '&under_account=' + (underAccount ? 1 : 0) +
        '&refund_amount=' + refAmt +
        '&refund_currency=' + refCurrency +
        '&refund_rate=' + refRate +
        '&refund_usd=' + refUsd +
        '&follow_up=' + (followUpState.registered ? 1 : 0) +
        '&follow_doctor_id=' + (followUpState.doctorId || 0) +
        '&csrf_token=' + csrfToken;
    
    fetch('visits.php?action=complete_ajax', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: body
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) { alert('✅ ' + data.message); window.location.href = 'visits.php'; }
        else { alert('⚠️ ' + data.message); btn.disabled = false; btn.innerHTML = '<i class="fas fa-check me-1"></i>إكمال وإنشاء فاتورة'; }
    })
    .catch(e => { alert('❌ خطأ: ' + e.message); btn.disabled = false; btn.innerHTML = '<i class="fas fa-check me-1"></i>إكمال وإنشاء فاتورة'; });
}
function confirmFreeComplete(id) {
    if (!confirm('هل يحتاج المريض لموعد لاحق (موعد متابعة)؟')) {
        if (confirm('هل أنت متأكد من إكمال الزيارة كزيارة مجانية؟ لن يتم إنشاء فاتورة.')) {
            window.location.href = 'visits.php?action=complete_free&id=' + id;
        }
        return;
    }
    followUpState = { next: 'free', visitId: id, doctorId: 0, registered: false };
    showFollowUpModal();
}

$(document).ready(function() {
    // إصلاح تداخل المودالات: جعل مودال الأسنان يظهر فوق مودال تعديل الخدمة
    $('#teethChartModal').on('show.bs.modal', function() {
        var editZ = parseInt($('.modal.show').last().css('z-index')) || 1055;
        $(this).css('z-index', editZ + 20);
        setTimeout(function() {
            $('.modal-backdrop').last().css('z-index', editZ + 15);
        }, 50);
    });
    $('#teethChartModal').on('hidden.bs.modal', function() {
        $(this).css('z-index', '');
    });
});
</script>
