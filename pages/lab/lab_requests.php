<?php
// pages/lab/lab_requests.php
/**
 * إدارة طلبات المختبر - عرض تفاصيل الطلب
 */

require_once '../../config/config.php';

// التحقق من صلاحية العرض
checkPermission('lab', 'allow_view');

$action = $_GET['action'] ?? 'list';
$requestId = isset($_GET['id']) ? intval($_GET['id']) : 0;

/**
 * جلب تفاصيل طلب المختبر
 */
function getLabRequestDetails($pdo, $requestId) {
    try {
        $stmt = $pdo->prepare("
            SELECT 
                lr.*,
                -- معلومات المريض
                p.id as patient_id,
                p.first_name as patient_first_name,
                p.last_name as patient_last_name,
                p.patient_number,
                p.phone as patient_phone,
                p.mobile as patient_mobile,
                p.date_of_birth as patient_dob,
                p.gender as patient_gender,
                
                -- معلومات الطبيب
                e.id as doctor_id,
                e.first_name as doctor_first_name,
                e.last_name as doctor_last_name,
                e.job_title_ar as doctor_title,
                e.specialization_ar as doctor_specialization,
                e.phone as doctor_phone,
                
                -- معلومات المختبر
                l.id as lab_id,
                l.lab_code,
                l.lab_name_ar as lab_name,
                l.lab_name,
                l.phone as lab_phone,
                l.mobile as lab_mobile,
                l.email as lab_email,
                l.address as lab_address,
                l.specialization as lab_specialization,
                l.quality_rating,
                l.delivery_speed_rating,
                
                -- معلومات نوع الخدمة
                lst.id as service_type_id,
                lst.type_name_ar as service_type_name,
                lst.type_code,
                lst.work_type,
                lst.estimated_duration,
                lst.standard_cost,
                lst.standard_price,
                
                -- معلومات المستخدم المنشئ
                u.full_name as created_by_name,
                
                -- معلومات المستخدم المستلم
                ru.full_name as received_by_name,
                
                -- معلومات المستخدم الذي عدل
                uu.full_name as updated_by_name,
                
                -- معلومات الزيارة المرتبطة
                v.visit_number,
                v.visit_date,
                
                -- معلومات الوصفة المرتبطة
                pr.prescription_number,
                
                -- معلومات الموعد المرتبط
                a.appointment_number,
                a.appointment_date,
                
                -- إحصائيات إضافية
                (SELECT COUNT(*) FROM lab_request_items WHERE lab_request_id = lr.id) as items_count,
                (SELECT COUNT(*) FROM lab_request_revisions WHERE lab_request_id = lr.id) as revisions_count,
                (SELECT COUNT(*) FROM lab_request_status_history WHERE lab_request_id = lr.id) as status_history_count
                
            FROM lab_requests lr
            LEFT JOIN patients p ON lr.patient_id = p.id
            LEFT JOIN employees e ON lr.doctor_id = e.id
            LEFT JOIN laboratories l ON lr.lab_id = l.id
            LEFT JOIN lab_service_types lst ON lr.service_type_id = lst.id
            LEFT JOIN users u ON lr.created_by = u.id
            LEFT JOIN users ru ON lr.received_by = ru.id
            LEFT JOIN users uu ON lr.updated_by = uu.id
            LEFT JOIN patient_visits v ON lr.visit_id = v.id
            LEFT JOIN prescriptions pr ON lr.prescription_id = pr.id
            LEFT JOIN appointments a ON v.appointment_id = a.id
            WHERE lr.id = ? AND lr.deleted_at IS NULL
        ");
        $stmt->execute([$requestId]);
        $request = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($request) {
            // تنسيق التواريخ
            $request['request_date_formatted'] = formatDateTime($request['request_date']);
            $request['required_date_formatted'] = $request['required_date'] ? formatDate($request['required_date']) : '---';
            $request['expected_delivery_date_formatted'] = $request['expected_delivery_date'] ? formatDate($request['expected_delivery_date']) : '---';
            $request['actual_delivery_date_formatted'] = $request['actual_delivery_date'] ? formatDate($request['actual_delivery_date']) : '---';
            $request['sent_date_formatted'] = $request['sent_date'] ? formatDateTime($request['sent_date']) : '---';
            $request['received_date_formatted'] = $request['received_date'] ? formatDateTime($request['received_date']) : '---';
            
            // حساب الوقت المتبقي
            if ($request['expected_delivery_date'] && $request['status'] != 'DELIVERED') {
                $today = new DateTime();
                $expected = new DateTime($request['expected_delivery_date']);
                $diff = $today->diff($expected);
                
                if ($today > $expected) {
                    $request['days_overdue'] = $diff->days;
                    $request['is_overdue'] = true;
                } else {
                    $request['days_remaining'] = $diff->days;
                    $request['is_overdue'] = false;
                }
            }
            
            // حساب الربح المتوقع
            if ($request['selling_price'] > 0 && $request['cost_estimate'] > 0) {
                $request['expected_profit'] = $request['selling_price'] - $request['cost_estimate'];
                $request['profit_margin'] = ($request['expected_profit'] / $request['selling_price']) * 100;
            }
        }
        
        return $request;
        
    } catch (Exception $e) {
        error_log("Error getting lab request details: " . $e->getMessage());
        return null;
    }
}

/**
 * جلب بنود طلب المختبر
 */
function getLabRequestItems($pdo, $requestId) {
    try {
        $stmt = $pdo->prepare("
            SELECT 
                lri.*,
                lst.type_name_ar as service_type_name,
                lst.type_code
            FROM lab_request_items lri
            LEFT JOIN lab_service_types lst ON lri.service_type_id = lst.id
            WHERE lri.lab_request_id = ?
            ORDER BY lri.id
        ");
        $stmt->execute([$requestId]);
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Error getting lab request items: " . $e->getMessage());
        return [];
    }
}

/**
 * جلب تاريخ تغييرات حالة الطلب
 */
function getLabRequestStatusHistory($pdo, $requestId) {
    try {
        $stmt = $pdo->prepare("
            SELECT 
                lrsh.*,
                u.full_name as changed_by_name
            FROM lab_request_status_history lrsh
            LEFT JOIN users u ON lrsh.changed_by = u.id
            WHERE lrsh.lab_request_id = ?
            ORDER BY lrsh.changed_at DESC
        ");
        $stmt->execute([$requestId]);
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Error getting status history: " . $e->getMessage());
        return [];
    }
}

/**
 * جلب مراجعات الطلب
 */
function getLabRequestRevisions($pdo, $requestId) {
    try {
        $stmt = $pdo->prepare("
            SELECT 
                lrr.*,
                u1.full_name as requested_by_name,
                u2.full_name as completed_by_name
            FROM lab_request_revisions lrr
            LEFT JOIN users u1 ON lrr.requested_by = u1.id
            LEFT JOIN users u2 ON lrr.completed_by = u2.id
            WHERE lrr.lab_request_id = ?
            ORDER BY lrr.revision_number DESC
        ");
        $stmt->execute([$requestId]);
        return $stmt->fetchAll();
    } catch (Exception $e) {
        error_log("Error getting revisions: " . $e->getMessage());
        return [];
    }
}

/**
 * تحديث حالة الطلب
 */
function handleUpdateStatus($pdo, $requestId, $status) {
    if (!hasPermission('lab', 'allow_edit')) {
        showMessage('error', 'ليس لديك صلاحية لتحديث حالة الطلب');
        return false;
    }

    if (!canEditResource('lab_request', (int)$requestId)) {
        showMessage('error', 'لا تملك صلاحية تعديل هذا الطلب');
        return false;
    }

    try {
        $pdo->beginTransaction();
        
        // جلب الحالة القديمة
        $oldStmt = $pdo->prepare("SELECT status FROM lab_requests WHERE id = ?");
        $oldStmt->execute([$requestId]);
        $oldStatus = $oldStmt->fetchColumn();
        
        // تحديث الحالة
        $stmt = $pdo->prepare("
            UPDATE lab_requests 
            SET status = ?, updated_at = CURRENT_TIMESTAMP, updated_by = ? 
            WHERE id = ?
        ");
        $result = $stmt->execute([$status, $_SESSION['user_id'], $requestId]);
        
        if ($result) {
            // تسجيل في سجل التغييرات
            $historyStmt = $pdo->prepare("
                INSERT INTO lab_request_status_history 
                (lab_request_id, status, notes, changed_by) 
                VALUES (?, ?, ?, ?)
            ");
            $historyStmt->execute([
                $requestId,
                $status,
                "تم تغيير الحالة من $oldStatus إلى $status",
                $_SESSION['user_id']
            ]);
            
            $pdo->commit();
            showMessage('success', 'تم تحديث حالة الطلب بنجاح');
            return true;
        }
        
        return false;
        
    } catch (Exception $e) {
        $pdo->rollBack();
        error_log("Error updating status: " . $e->getMessage());
        showMessage('error', 'حدث خطأ أثناء تحديث الحالة');
        return false;
    }
}

// معالجة الطلبات
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($action === 'update_status' && isset($_POST['status'])) {
        handleUpdateStatus($pdo, $requestId, $_POST['status']);
        header("Location: lab_requests.php?action=view&id=$requestId");
        exit;
    }
}

// جلب البيانات
$request = getLabRequestDetails($pdo, $requestId);
$items = getLabRequestItems($pdo, $requestId);
$statusHistory = getLabRequestStatusHistory($pdo, $requestId);
$revisions = getLabRequestRevisions($pdo, $requestId);

if (!$request) {
    showMessage('error', 'طلب المختبر غير موجود');
    header('Location: lab_requests.php');
    exit;
}
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>تفاصيل طلب المختبر - <?php echo htmlspecialchars($request['request_number']); ?></title>

    <style>
        @media print {
            .no-print, .action-buttons, .btn {
                display: none !important;
            }
            .request-header {
                background: white;
                color: black;
                border: 1px solid #dee2e6;
            }
            .info-card {
                box-shadow: none;
                border: 1px solid #dee2e6;
            }
        }
    </style>
</head>
<body>

<?php require_once '../../includes/header.php'; ?>

<div class="container-fluid py-4">
    <!-- رأس الصفحة -->
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-start">
            <div>
                <h2 class="mb-1">
                    <i class="bi bi-microscope me-2"></i>
                    <?php echo htmlspecialchars($request['request_number']); ?>
                </h2>
                <p class="mb-0 small">
                    <i class="bi bi-calendar3 me-1"></i>
                    تاريخ الطلب: <?php echo $request['request_date_formatted']; ?>
                    <span class="mx-2">|</span>
                    <i class="bi bi-person me-1"></i>
                    المريض: <?php echo htmlspecialchars($request['patient_first_name'] . ' ' . $request['patient_last_name']); ?>
                </p>
            </div>
            <div class="text-md-end">
                <?php
                $statusColors = [
                    'REQUESTED' => 'secondary',
                    'SENT_TO_LAB' => 'info',
                    'IN_PROGRESS' => 'warning',
                    'READY' => 'primary',
                    'DELIVERED' => 'active',
                    'RETURNED' => 'danger',
                    'APPROVED' => 'active',
                    'REJECTED' => 'danger',
                    'CANCELLED' => 'dark'
                ];
                $statusTexts = [
                    'REQUESTED' => 'تم الطلب',
                    'SENT_TO_LAB' => 'أرسل للمختبر',
                    'IN_PROGRESS' => 'قيد التنفيذ',
                    'READY' => 'جاهز للاستلام',
                    'DELIVERED' => 'تم التسليم',
                    'RETURNED' => 'مُعاد',
                    'APPROVED' => 'معتمد',
                    'REJECTED' => 'مرفوض',
                    'CANCELLED' => 'ملغي'
                ];
                $statusIcon = [
                    'REQUESTED' => 'bi-clock',
                    'SENT_TO_LAB' => 'bi-send',
                    'IN_PROGRESS' => 'bi-arrow-repeat',
                    'READY' => 'bi-check-circle',
                    'DELIVERED' => 'bi-truck',
                    'RETURNED' => 'bi-arrow-return-left',
                    'APPROVED' => 'bi-check2-all',
                    'REJECTED' => 'bi-x-circle',
                    'CANCELLED' => 'bi-ban'
                ];
                ?>
                <span class="system-badge <?php echo $statusColors[$request['status']] ?? 'secondary'; ?>">
                    <i class="bi <?php echo $statusIcon[$request['status']] ?? 'bi-circle'; ?> ms-1"></i>
                    <?php echo $statusTexts[$request['status']] ?? $request['status']; ?>
                </span>
                
                <?php if (isset($request['is_overdue']) && $request['is_overdue']): ?>
                    <div class="mt-2">
                        <span class="system-badge danger">
                            <i class="bi bi-exclamation-triangle me-1"></i>
                            متأخر <?php echo $request['days_overdue']; ?> يوم
                        </span>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="row">
        <!-- العمود الأيمن - المعلومات الأساسية -->
        <div class="col-lg-8">
            <!-- معلومات المريض -->
            <div class="info-card">
                <div class="card-header">
                    <i class="fas fa-user-injured text-primary me-2"></i>
                    معلومات المريض
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6">
                            <div class="info-row">
                                <div class="info-label">الاسم الكامل:</div>
                                <div class="info-value">
                                    <a href="../patients/patients.php?action=view&id=<?php echo $request['patient_id']; ?>" class="text-decoration-none">
                                        <?php echo htmlspecialchars($request['patient_first_name'] . ' ' . $request['patient_last_name']); ?>
                                    </a>
                                </div>
                            </div>
                            <div class="info-row">
                                <div class="info-label">رقم الملف:</div>
                                <div class="info-value"><?php echo htmlspecialchars($request['patient_number']); ?></div>
                            </div>
                            <div class="info-row">
                                <div class="info-label">تاريخ الميلاد:</div>
                                <div class="info-value">
                                    <?php echo $request['patient_dob'] ? formatDate($request['patient_dob']) : '---'; ?>
                                    <?php if ($request['patient_dob']): ?>
                                        <?php $age = date_diff(date_create($request['patient_dob']), date_create('today'))->y; ?>
                                        (<?php echo $age; ?> سنة)
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="info-row">
                                <div class="info-label">الهاتف:</div>
                                <div class="info-value">
                                    <a href="tel:<?php echo $request['patient_phone']; ?>"><?php echo htmlspecialchars($request['patient_phone'] ?? '---'); ?></a>
                                </div>
                            </div>
                            <div class="info-row">
                                <div class="info-label">الجوال:</div>
                                <div class="info-value">
                                    <a href="tel:<?php echo $request['patient_mobile']; ?>"><?php echo htmlspecialchars($request['patient_mobile'] ?? '---'); ?></a>
                                </div>
                            </div>
                            <div class="info-row">
                                <div class="info-label">الجنس:</div>
                                <div class="info-value">
                                    <?php echo $request['patient_gender'] == 'MALE' ? 'ذكر' : ($request['patient_gender'] == 'FEMALE' ? 'أنثى' : '---'); ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- معلومات الطبيب -->
            <div class="info-card">
                <div class="card-header">
                    <i class="fas fa-user-md text-success me-2"></i>
                    معلومات الطبيب
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6">
                            <div class="info-row">
                                <div class="info-label">الطبيب:</div>
                                <div class="info-value">
                                    <?php echo htmlspecialchars($request['doctor_first_name'] . ' ' . $request['doctor_last_name']); ?>
                                </div>
                            </div>
                            <div class="info-row">
                                <div class="info-label">التخصص:</div>
                                <div class="info-value"><?php echo htmlspecialchars($request['doctor_specialization'] ?? '---'); ?></div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="info-row">
                                <div class="info-label">هاتف الطبيب:</div>
                                <div class="info-value">
                                    <a href="tel:<?php echo $request['doctor_phone']; ?>"><?php echo htmlspecialchars($request['doctor_phone'] ?? '---'); ?></a>
                                </div>
                            </div>
                            <?php if (!empty($request['visit_number'])): ?>
                            <div class="info-row">
                                <div class="info-label">رقم الزيارة:</div>
                                <div class="info-value"><?php echo htmlspecialchars($request['visit_number']); ?></div>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- معلومات المختبر -->
            <div class="info-card">
                <div class="card-header">
                    <i class="fas fa-flask text-warning me-2"></i>
                    معلومات المختبر
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6">
                            <div class="info-row">
                                <div class="info-label">المختبر:</div>
                                <div class="info-value">
                                    <strong><?php echo htmlspecialchars($request['lab_name']); ?></strong>
                                    <?php if ($request['lab_code']): ?>
                                        <small class="text-muted">(<?php echo htmlspecialchars($request['lab_code']); ?>)</small>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="info-row">
                                <div class="info-label">التخصص:</div>
                                <div class="info-value"><?php echo htmlspecialchars($request['lab_specialization'] ?? '---'); ?></div>
                            </div>
                            <div class="info-row">
                                <div class="info-label">التقييم:</div>
                                <div class="info-value">
                                    <?php if ($request['quality_rating'] > 0): ?>
                                        <span class="text-warning">
                                            <?php echo str_repeat('★', round($request['quality_rating'])); ?>
                                            <?php echo str_repeat('☆', 5 - round($request['quality_rating'])); ?>
                                        </span>
                                        <small class="text-muted">(<?php echo $request['quality_rating']; ?>/5)</small>
                                    <?php else: ?>
                                        ---
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="info-row">
                                <div class="info-label">الهاتف:</div>
                                <div class="info-value">
                                    <a href="tel:<?php echo $request['lab_phone']; ?>"><?php echo htmlspecialchars($request['lab_phone'] ?? '---'); ?></a>
                                </div>
                            </div>
                            <div class="info-row">
                                <div class="info-label">البريد الإلكتروني:</div>
                                <div class="info-value">
                                    <a href="mailto:<?php echo $request['lab_email']; ?>"><?php echo htmlspecialchars($request['lab_email'] ?? '---'); ?></a>
                                </div>
                            </div>
                            <div class="info-row">
                                <div class="info-label">العنوان:</div>
                                <div class="info-value"><?php echo htmlspecialchars($request['lab_address'] ?? '---'); ?></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- بنود الطلب -->
            <div class="info-card">
                <div class="card-header">
                    <i class="fas fa-list-ul text-info me-2"></i>
                    بنود الطلب
                    <span class="system-badge primary ms-2"><?php echo count($items); ?> بند</span>
                </div>
                <div class="card-body p-0">
                    <?php if (empty($items)): ?>
                        <div class="text-center p-4 text-muted">
                            <i class="fas fa-inbox fa-2x mb-2"></i>
                            <p>لا توجد بنود مضافة</p>
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table items-table">
                                <thead>
                                    <tr>
                                        <th>#</th>
                                        <th>الخدمة</th>
                                        <th>الكمية</th>
                                        <th>سعر الوحدة</th>
                                        <th>الإجمالي</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php $total = 0; ?>
                                    <?php foreach ($items as $index => $item): ?>
                                        <?php $total += $item['total_price']; ?>
                                        <tr>
                                            <td><?php echo $index + 1; ?></td>
                                            <td>
                                                <strong><?php echo htmlspecialchars($item['service_type_name']); ?></strong>
                                                <?php if (!empty($item['description_ar'])): ?>
                                                    <br><small class="text-muted"><?php echo htmlspecialchars($item['description_ar']); ?></small>
                                                <?php endif; ?>
                                            </td>
                                            <td><?php echo $item['quantity']; ?></td>
                                            <td><?php echo formatCurrency($item['unit_price']); ?></td>
                                            <td class="text-primary"><?php echo formatCurrency($item['total_price']); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                                <tfoot class="table-light">
                                    <tr>
                                        <td colspan="4" class="text-end fw-bold">الإجمالي:</td>
                                        <td class="fw-bold text-primary"><?php echo formatCurrency($total); ?></td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- معلومات العمل -->
            <div class="info-card">
                <div class="card-header">
                    <i class="fas fa-clipboard-list me-2"></i>
                    معلومات العمل
                </div>
                <div class="card-body">
                    <?php if (!empty($request['work_description_ar'])): ?>
                        <div class="mb-3">
                            <h6 class="fw-bold">وصف العمل:</h6>
                            <p><?php echo nl2br(htmlspecialchars($request['work_description_ar'])); ?></p>
                        </div>
                    <?php endif; ?>
                    
                    <?php if (!empty($request['tooth_numbers'])): ?>
                        <div class="mb-3">
                            <h6 class="fw-bold">أرقام الأسنان:</h6>
                            <p><?php echo htmlspecialchars($request['tooth_numbers']); ?></p>
                        </div>
                    <?php endif; ?>
                    
                    <?php if (!empty($request['shade'])): ?>
                        <div class="mb-3">
                            <h6 class="fw-bold">اللون:</h6>
                            <p>
                                <span class="system-badge secondary"><?php echo htmlspecialchars($request['shade']); ?></span>
                            </p>
                        </div>
                    <?php endif; ?>
                    
                    <?php if (!empty($request['material'])): ?>
                        <div class="mb-3">
                            <h6 class="fw-bold">المادة:</h6>
                            <p><?php echo htmlspecialchars($request['material']); ?></p>
                        </div>
                    <?php endif; ?>
                    
                    <?php if (!empty($request['instructions'])): ?>
                        <div class="mb-3">
                            <h6 class="fw-bold">تعليمات خاصة:</h6>
                            <p><?php echo nl2br(htmlspecialchars($request['instructions'])); ?></p>
                        </div>
                    <?php endif; ?>
                    
                    <?php if (!empty($request['doctor_notes'])): ?>
                        <div class="mb-3">
                            <h6 class="fw-bold">ملاحظات الطبيب:</h6>
                            <div class="alert alert-info"><?php echo nl2br(htmlspecialchars($request['doctor_notes'])); ?></div>
                        </div>
                    <?php endif; ?>
                    
                    <?php if (!empty($request['lab_notes'])): ?>
                        <div class="mb-3">
                            <h6 class="fw-bold">ملاحظات المختبر:</h6>
                            <div class="alert alert-warning"><?php echo nl2br(htmlspecialchars($request['lab_notes'])); ?></div>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- العمود الأيسر - معلومات إضافية -->
        <div class="col-lg-4">
            <!-- الجدول الزمني -->
            <div class="info-card">
                <div class="card-header">
                    <i class="fas fa-calendar-alt me-2"></i>
                    الجدول الزمني
                </div>
                <div class="card-body">
                    <div class="info-row">
                        <div class="info-label">تاريخ الطلب:</div>
                        <div class="info-value"><?php echo $request['request_date_formatted']; ?></div>
                    </div>
                    <div class="info-row">
                        <div class="info-label">تاريخ الاستحقاق:</div>
                        <div class="info-value"><?php echo $request['required_date_formatted']; ?></div>
                    </div>
                    <div class="info-row">
                        <div class="info-label">التسليم المتوقع:</div>
                        <div class="info-value"><?php echo $request['expected_delivery_date_formatted']; ?></div>
                    </div>
                    <?php if ($request['actual_delivery_date_formatted'] != '---'): ?>
                    <div class="info-row">
                        <div class="info-label">التسليم الفعلي:</div>
                        <div class="info-value"><?php echo $request['actual_delivery_date_formatted']; ?></div>
                    </div>
                    <?php endif; ?>
                    <?php if ($request['sent_date_formatted'] != '---'): ?>
                    <div class="info-row">
                        <div class="info-label">تاريخ الإرسال:</div>
                        <div class="info-value"><?php echo $request['sent_date_formatted']; ?></div>
                    </div>
                    <?php endif; ?>
                    <?php if ($request['received_date_formatted'] != '---'): ?>
                    <div class="info-row">
                        <div class="info-label">تاريخ الاستلام:</div>
                        <div class="info-value"><?php echo $request['received_date_formatted']; ?></div>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- المعلومات المالية -->
            <div class="info-card">
                <div class="card-header">
                    <i class="fas fa-money-bill-wave text-success me-2"></i>
                    المعلومات المالية
                </div>
                <div class="card-body">
                    <div class="info-row">
                        <div class="info-label">التكلفة التقديرية:</div>
                        <div class="info-value"><?php echo formatCurrency($request['cost_estimate']); ?></div>
                    </div>
                    <?php if ($request['final_cost'] > 0): ?>
                    <div class="info-row">
                        <div class="info-label">التكلفة النهائية:</div>
                        <div class="info-value text-danger"><?php echo formatCurrency($request['final_cost']); ?></div>
                    </div>
                    <?php endif; ?>
                    <div class="info-row">
                        <div class="info-label">سعر البيع:</div>
                        <div class="info-value text-success"><?php echo formatCurrency($request['selling_price']); ?></div>
                    </div>
                    <?php if ($request['expected_profit'] ?? false): ?>
                    <div class="info-row">
                        <div class="info-label">الربح المتوقع:</div>
                        <div class="info-value text-primary">
                            <?php echo formatCurrency($request['expected_profit']); ?>
                            <small class="text-muted">(<?php echo round($request['profit_margin'], 1); ?>%)</small>
                        </div>
                    </div>
                    <?php endif; ?>
                    <div class="info-row">
                        <div class="info-label">العملة:</div>
                        <div class="info-value"><?php echo htmlspecialchars($request['currency'] ?? 'USD'); ?></div>
                    </div>
                </div>
            </div>

            <!-- سجل التغييرات -->
            <div class="info-card">
                <div class="card-header">
                    <i class="fas fa-history me-2"></i>
                    سجل التغييرات
                    <span class="system-badge secondary ms-2"><?php echo count($statusHistory); ?></span>
                </div>
                <div class="card-body">
                    <?php if (empty($statusHistory)): ?>
                        <div class="text-center text-muted py-3">
                            <i class="fas fa-timeline fa-2x mb-2"></i>
                            <p>لا توجد تغييرات مسجلة</p>
                        </div>
                    <?php else: ?>
                        <div class="timeline">
                            <?php foreach ($statusHistory as $history): ?>
                                <div class="timeline-item">
                                    <div class="timeline-icon" style="border-color: <?php echo $statusColors[$history['status']] == 'success' ? '#27ae60' : ($statusColors[$history['status']] == 'warning' ? '#f39c12' : '#3498db'); ?>">
                                        <i class="fas <?php echo $statusIcon[$history['status']] ?? 'fa-circle'; ?> text-<?php echo $statusColors[$history['status']] ?? 'secondary'; ?>"></i>
                                    </div>
                                    <div class="timeline-content">
                                        <strong><?php echo $statusTexts[$history['status']] ?? $history['status']; ?></strong>
                                        <div class="small text-muted mt-1">
                                            <i class="far fa-clock me-1"></i>
                                            <?php echo formatDateTime($history['changed_at']); ?>
                                        </div>
                                        <?php if (!empty($history['changed_by_name'])): ?>
                                            <div class="small text-muted">
                                                <i class="fas fa-user me-1"></i>
                                                بواسطة: <?php echo htmlspecialchars($history['changed_by_name']); ?>
                                            </div>
                                        <?php endif; ?>
                                        <?php if (!empty($history['notes'])): ?>
                                            <div class="small text-info mt-1">
                                                <i class="fas fa-comment me-1"></i>
                                                <?php echo htmlspecialchars($history['notes']); ?>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <!-- معلومات النظام -->
            <div class="info-card">
                <div class="card-header">
                    <i class="fas fa-cog me-2"></i>
                    معلومات النظام
                </div>
                <div class="card-body">
                    <div class="info-row">
                        <div class="info-label">تم الإنشاء بواسطة:</div>
                        <div class="info-value"><?php echo htmlspecialchars($request['created_by_name'] ?? '---'); ?></div>
                    </div>
                    <div class="info-row">
                        <div class="info-label">آخر تحديث بواسطة:</div>
                        <div class="info-value"><?php echo htmlspecialchars($request['updated_by_name'] ?? '---'); ?></div>
                    </div>
                    <div class="info-row">
                        <div class="info-label">عدد المراجعات:</div>
                        <div class="info-value"><?php echo $request['revisions_count']; ?></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- أزرار الإجراءات السريعة -->
    <div class="action-buttons no-print">
        <div class="d-flex justify-content-between align-items-center">
            <div class="btn-group">
                <a href="lab_requests.php" class="btn btn-secondary">
                    <i class="bi bi-arrow-right me-2"></i>العودة للقائمة
                </a>
                <?php if (hasPermission('lab', 'allow_edit') && $request['status'] != 'CANCELLED' && $request['status'] != 'DELIVERED'): ?>
                <a href="lab_requests.php?action=edit&id=<?php echo $requestId; ?>" class="btn btn-warning">
                    <i class="fas fa-edit me-2"></i>تعديل
                </a>
                <?php endif; ?>
                <?php if (hasPermission('lab', 'allow_edit')): ?>
                <button type="button" class="btn btn-info dropdown-toggle" data-bs-toggle="dropdown">
                    <i class="fas fa-exchange-alt me-2"></i>تحديث الحالة
                </button>
                <ul class="dropdown-menu">
                    <li><a class="dropdown-item" href="#" onclick="updateStatus('SENT_TO_LAB')"><i class="fas fa-paper-plane text-info me-2"></i>إرسال للمختبر</a></li>
                    <li><a class="dropdown-item" href="#" onclick="updateStatus('IN_PROGRESS')"><i class="fas fa-spinner text-warning me-2"></i>قيد التنفيذ</a></li>
                    <li><a class="dropdown-item" href="#" onclick="updateStatus('READY')"><i class="fas fa-check-circle text-primary me-2"></i>جاهز للاستلام</a></li>
                    <li><a class="dropdown-item" href="#" onclick="updateStatus('DELIVERED')"><i class="fas fa-truck text-success me-2"></i>تم التسليم</a></li>
                    <li><hr class="dropdown-divider"></li>
                    <li><a class="dropdown-item text-danger" href="#" onclick="updateStatus('CANCELLED')"><i class="fas fa-ban text-danger me-2"></i>إلغاء الطلب</a></li>
                </ul>
                <?php endif; ?>
            </div>
            <div>
                <button onclick="window.print();" class="btn btn-light">
                    <i class="fas fa-print me-2"></i>طباعة
                </button>
            </div>
        </div>
    </div>
</div>


<script>
function updateStatus(status) {
    const statusText = {
        'SENT_TO_LAB': 'إرسال للمختبر',
        'IN_PROGRESS': 'قيد التنفيذ',
        'READY': 'جاهز للاستلام',
        'DELIVERED': 'تم التسليم',
        'CANCELLED': 'إلغاء الطلب'
    };
    
    Swal.fire({
        title: 'تأكيد التحديث',
        html: `هل أنت متأكد من تغيير حالة الطلب إلى <strong>${statusText[status]}</strong>؟`,
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#3085d6',
        cancelButtonColor: '#d33',
        confirmButtonText: 'نعم، تأكيد',
        cancelButtonText: 'إلغاء'
    }).then((result) => {
        if (result.isConfirmed) {
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = `lab_requests.php?action=update_status&id=<?php echo $requestId; ?>`;
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'status';
            input.value = status;
            form.appendChild(input);
            document.body.appendChild(form);
            form.submit();
        }
    });
}

function printRequest() {
    window.print();
}
</script>

<?php include '../../includes/footer.php'; ?>
</body>
</html>