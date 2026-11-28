<?php
// visits_add_form.php - نموذج إضافة زيارة جديدة

$doctors = getDoctorsList($pdo, true);
$departments = getDepartments($pdo, true);

// تعبئة بيانات المريض مسبقاً إذا ورد patient_id في URL
$preselectedPatientName = '';
$preselectedPatientId = 0;
if (!empty($patientId)) {
    $stmt = $pdo->prepare("SELECT id, CONCAT(first_name, ' ', IFNULL(father_name,''), ' ', last_name) as full_name FROM patients WHERE id = ?");
    $stmt->execute([$patientId]);
    $patient = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($patient) {
        $preselectedPatientId = $patient['id'];
        $preselectedPatientName = $patient['full_name'];
    }
}
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <h2 class="mb-0"><i class="fas fa-plus me-2"></i>إضافة زيارة جديدة</h2>
    <a href="visits.php" class="btn btn-secondary"><i class="fas fa-arrow-right me-2"></i>العودة للقائمة</a>
</div>

<div class="row">
    <div class="col-md-8">
        <div class="form-card role-card card-item">
            <div class="card-item-header">
                <h5 class="mb-0"><i class="fas fa-plus-circle text-primary ms-2"></i>بيانات الزيارة</h5>
            </div>
            <div class="card-item-body">
                <form method="POST" action="visits.php?action=add" id="visitForm">
                    <div class="mb-3 patient-autocomplete-container">
                        <label for="patient_name" class="form-label">المريض *</label>
                        <input type="text" class="form-select width-100" id="patient_name" 
                               placeholder="ابحث باسم المريض (الأول، الأب، الأخير)" 
                               autocomplete="off" aria-autocomplete="list" aria-haspopup="true"
                               value="<?php echo htmlspecialchars($preselectedPatientName); ?>">
                        <input type="hidden" id="patient_id" name="patient_id" required
                               value="<?php echo $preselectedPatientId; ?>">
                    </div>
                    <div id="patient_search_result" class="mt-1"></div>
                    <div id="patient_balance_info" class="mt-2 mb-2" data-patient-id="<?php echo (int)$preselectedPatientId; ?>"></div>
                    <div class="form-text text-muted mb-3">
                        <i class="fas fa-info-circle"></i> ابدأ بكتابة اسم المريض (حرفين على الأقل) للبحث
                    </div>
                    
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label for="doctor_id" class="form-label">الطبيب *</label>
                            <select class="form-select" id="doctor_id" name="doctor_id" required>
                                <option value="">اختر الطبيب</option>
                                <?php if (!empty($doctors)): ?>
                                    <?php foreach ($doctors as $doctor): ?>
                                        <option value="<?php echo $doctor['id']; ?>" data-department="<?php echo htmlspecialchars($doctor['department_ids'] ?? $doctor['department_id']); ?>">
                                            د. <?php echo htmlspecialchars($doctor['first_name'] . ' ' . $doctor['last_name']); ?>
                                            <?php if (!empty($doctor['specialization_ar'])): ?>
                                                (<?php echo htmlspecialchars($doctor['specialization_ar']); ?>)
                                            <?php endif; ?>
                                        </option>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <option value="" disabled>لا يوجد أطباء متاحون</option>
                                <?php endif; ?>
                            </select>
                        </div>
                        
                        <div class="col-md-6 mb-3">
                            <label for="department_id" class="form-label">القسم *</label>
                            <select class="form-select" id="department_id" name="department_id" required>
                                <option value="">اختر القسم</option>
                                <?php if (!empty($departments)): ?>
                                    <?php foreach ($departments as $department): ?>
                                        <option value="<?php echo $department['id']; ?>">
                                            <?php echo htmlspecialchars($department['department_name'] ?? $department['department_name_ar'] ?? $department['department_name']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <option value="" disabled>لا توجد أقسام متاحة</option>
                                <?php endif; ?>
                            </select>
                        </div>
                        
                        <div class="col-md-6 mb-3">
                            <label for="visit_date" class="form-label">تاريخ الزيارة *</label>
                            <input type="date" class="form-select" id="visit_date" name="visit_date" required>
                        </div>
                        
                        <div class="col-md-6 mb-3">
                            <label for="checkin_time" class="form-label">وقت الدخول *</label>
                            <input type="time" class="form-select" id="checkin_time" name="checkin_time" required>
                        </div>
                        
                        <div class="col-md-6 mb-3">
                            <label for="visit_type" class="form-label">نوع الزيارة</label>
                            <select class="form-select" id="visit_type" name="visit_type">
                                <option value="APPOINTMENT">موعد</option>
                                <option value="WALK_IN">بدون موعد</option>
                                <option value="FOLLOW_UP">متابعة</option>
                            </select>
                        </div>
                        
                        <div class="col-md-6 mb-3">
                            <label for="status" class="form-label">الحالة</label>
                            <select class="form-select" id="status" name="status">
                                <option value="CHECKED_IN">مسجلة الدخول</option>
                                <option value="IN_PROGRESS">قيد التنفيذ</option>
                            </select>
                        </div>
                        
                        <div class="col-12 mb-3">
                            <label for="chief_complaint" class="form-label">الشكوى الرئيسية</label>
                            <textarea class="form-select" id="chief_complaint" name="chief_complaint" rows="2"></textarea>
                        </div>
                        
                        <div class="col-12 mb-3">
                            <label for="notes" class="form-label">ملاحظات</label>
                            <textarea class="form-select" id="notes" name="notes" rows="2"></textarea>
                        </div>
                    </div>
                    
                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary"><i class="fas fa-save me-2"></i>حفظ الزيارة</button>
                        <a href="visits.php" class="btn btn-secondary">إلغاء</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
    
    <div class="col-md-4">
        <div class="form-card role-card card-item">
            <div class="card-item-header">
                <h6 class="mb-0"><i class="fas fa-info-circle text-info ms-2"></i>معلومات مهمة</h6>
            </div>
            <div class="card-item-body">
                <div class="alert alert-info">
                    <h6><i class="fas fa-info-circle me-2"></i>تعليمات:</h6>
                    <ul class="mb-0 ps-3">
                        <li>الحقول المميزة بـ * إجبارية</li>
                        <li>يمكن إضافة الخدمات وتحديد الأسنان بعد إنشاء الزيارة</li>
                        <li>عند إكمال الزيارة، سيتم إنشاء فاتورة تلقائياً</li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
$(document).ready(function() {
    // تعيين التاريخ الحالي كحد أدنى
    var today = new Date().toISOString().split('T')[0];
    $('#visit_date').attr('min', today);
    $('#visit_date').val(today);
    
    // تعيين الوقت الحالي كقيمة افتراضية
    var now = new Date();
    var hours = now.getHours().toString().padStart(2, '0');
    var minutes = now.getMinutes().toString().padStart(2, '0');
    $('#checkin_time').val(hours + ':' + minutes);

    // فلترة الأطباء حسب القسم المختار (كل أقسام الطبيب من سجل الموظف)
    function doctorMatchesDept($opt, deptId) {
        var depts = String($opt.data('department') || '').split(',');
        return !deptId || depts.indexOf(String(deptId)) !== -1;
    }

    function filterDoctorsByDepartment() {
        var deptId = $('#department_id').val();
        $('#doctor_id option').each(function() {
            var $opt = $(this);
            if ($opt.val() === '') return;
            $opt.toggle(doctorMatchesDept($opt, deptId));
        });
        var docVal = $('#doctor_id').val();
        if (docVal && !doctorMatchesDept($('#doctor_id option[value="' + docVal + '"]'), deptId)) {
            $('#doctor_id').val('');
        }
        // تحديد تلقائي إذا كان هناك طبيب واحد مطابق فقط
        if (deptId && !$('#doctor_id').val()) {
            var matches = $('#doctor_id option').filter(function() {
                return $(this).val() !== '' && doctorMatchesDept($(this), deptId);
            });
            if (matches.length === 1) {
                $('#doctor_id').val(matches.first().val());
            }
        }
    }

    $('#department_id').on('change', filterDoctorsByDepartment);

    // عند اختيار الطبيب أولاً: تعبئة قسمه الرئيسي تلقائياً إن لم يُختر قسم
    $('#doctor_id').on('change', function() {
        if ($('#department_id').val()) return;
        var $sel = $(this).find(':selected');
        var mainDept = String($sel.data('department') || '').split(',')[0];
        if (mainDept) {
            $('#department_id').val(mainDept).trigger('change');
        }
    });

    filterDoctorsByDepartment();
    
    // إذا كان المريض محدداً مسبقاً من URL
    var preselectedId = <?php echo $preselectedPatientId; ?>;
    if (preselectedId) {
        var name = $('#patient_name').val();
        $("#patient_search_result").html(`
            <div class="selected-patient-info alert alert-success">
                <i class="fas fa-check-circle text-success me-2"></i>
                <strong>تم اختيار المريض:</strong> ${name}
                <button type="button" class="btn btn-sm btn-link float-end" onclick="clearPatientSelection()">
                    <i class="fas fa-times"></i> تغيير
                </button>
            </div>
        `);
    }
    
    // البحث عن المرضى
    $("#patient_name").autocomplete({
        appendTo: ".patient-autocomplete-container",
        source: function(request, response) {
            if (request.term.length < 2) {
                response([]);
                return;
            }
            $.ajax({
                url: "visits.php?action=search_patients",
                type: "GET",
                dataType: "json",
                data: { term: request.term },
                success: function(data) {
                    if (data && data.length > 0 && !data.error) {
                        response(data);
                    } else {
                        response([{ label: "لا توجد نتائج", value: "", id: null }]);
                    }
                },
                error: function(xhr, status, error) {
                    console.error("AJAX Error:", error);
                    response([{ label: "خطأ في الاتصال", value: "", id: null }]);
                }
            });
        },
        minLength: 2,
        select: function(event, ui) {
            if (ui.item && ui.item.id) {
                $("#patient_id").val(ui.item.id);
                $("#patient_search_result").html(`
                    <div class="selected-patient-info">
                        <i class="fas fa-check-circle text-success me-2"></i>
                        <strong>تم اختيار المريض:</strong> ${ui.item.label}
                        <button type="button" class="btn btn-sm btn-link float-end" onclick="clearPatientSelection()">
                            <i class="fas fa-times"></i> تغيير
                        </button>
                    </div>
                `);
                $("#patient_name").val(ui.item.value);
                loadPatientBalance(ui.item.id);
            } else {
                clearPatientSelection();
            }
            return false;
        },
        change: function(event, ui) {
            if (!ui.item) {
                clearPatientSelection();
            }
        }
    });

    window.loadPatientBalance = function(patientId) {
        var $box = $("#patient_balance_info");
        if (!patientId) { $box.html(''); return; }
        $box.html('<div class="text-muted small"><i class="fas fa-spinner fa-spin me-1"></i> جاري حساب رصيد المريض...</div>');
        $.ajax({
            url: "visits.php?action=patient_balance",
            type: "GET",
            dataType: "json",
            data: { patient_id: patientId },
            success: function(d) {
                if (!d || d.error) {
                    $box.html('<div class="alert alert-warning py-2 mb-0 small">تعذّر جلب رصيد المريض</div>');
                    return;
                }
                var net = parseFloat(d.net_due);
                var advance = parseFloat(d.advance_credit);
                var advanceLine = advance > 0
                    ? `<div class="small">💳 دفعة مقدمة (تحت الحساب): <strong>${d.advance_credit_fmt}</strong></div>`
                    : '';
                var cls, icon, title;
                if (net > 0) {
                    cls = 'alert-danger'; icon = 'fa-exclamation-triangle';
                    title = `مطلوب من المريض: <strong>${d.net_due_fmt}</strong>`;
                } else if (net < 0) {
                    cls = 'alert-success'; icon = 'fa-wallet';
                    title = `للمريض رصيد دائن: <strong>${d.net_due_fmt}</strong>`;
                } else {
                    cls = 'alert-success'; icon = 'fa-check-circle';
                    title = `الحساب مسدد بالكامل`;
                }
                $box.html(`
                    <div class="alert ${cls} py-2 mb-0">
                        <div><i class="fas ${icon} me-1"></i> ${title}</div>
                        <div class="small text-muted mt-1">إجمالي المتبقي على الفواتير: ${d.remaining_invoices_fmt}</div>
                        ${advanceLine}
                    </div>
                `);
            },
            error: function() {
                $box.html('<div class="alert alert-warning py-2 mb-0 small">تعذّر جلب رصيد المريض</div>');
            }
        });
    };

    window.clearPatientSelection = function() {
        $("#patient_id").val('');
        $("#patient_name").val('');
        $("#patient_search_result").html('');
        $("#patient_balance_info").html('');
        $("#patient_name").focus();
    };

    // في حال كان المريض محدداً مسبقاً (فتح الصفحة من ملف المريض)
    var preId = $("#patient_balance_info").data("patient-id");
    if (preId) { loadPatientBalance(preId); }
});
</script>

<style>
.patient-autocomplete-container {
    position: relative;
}
.patient-autocomplete-container .width-100 {
    width: 100%;
}
.selected-patient-info {
    background: rgba(var(--success-rgb), 0.15);
    border: 1px solid rgba(var(--success-rgb), 0.3);
    border-radius: 8px;
    padding: 10px;
    margin-top: 10px;
}
.ui-autocomplete {
    max-height: 250px;
    overflow-y: auto;
    z-index: 1060;
    background: var(--card-bg);
    border: 1px solid var(--border);
    border-radius: 4px;
    box-shadow: var(--shadow-sm);
    position: absolute;
}
.ui-menu-item {
    padding: 8px 12px;
    cursor: pointer;
}
.ui-menu-item:hover {
    background: var(--light);
}
</style>