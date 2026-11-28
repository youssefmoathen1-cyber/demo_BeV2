<?php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

checkPermission('customer_followup', 'allow_view');

$action = $_POST['action'] ?? $_GET['action'] ?? 'list';
$message = '';
$error = '';
$uid = (int)($_SESSION['user_id'] ?? 0);

$CATEGORIES = ['RECEIVABLE' => 'مستحقات مالية', 'APPOINTMENT' => 'موعد', 'POST_TREATMENT' => 'ما بعد العلاج', 'GENERAL' => 'عام'];
$PRIORITIES = ['LOW' => 'منخفضة', 'MEDIUM' => 'متوسطة', 'HIGH' => 'عالية', 'URGENT' => 'عاجلة'];
$METHODS = ['PHONE' => 'هاتف', 'WHATSAPP' => 'واتساب', 'SMS' => 'رسالة نصية', 'EMAIL' => 'إيميل', 'VISIT' => 'زيارة', 'OTHER' => 'أخرى'];
$STATUSES = ['OPEN' => 'مفتوحة', 'IN_PROGRESS' => 'قيد التنفيذ', 'DONE' => 'منجزة', 'CLOSED' => 'مغلقة', 'CANCELLED' => 'ملغاة'];

function cf_badge_class($st) {
    $map = ['OPEN' => 'bg-primary', 'IN_PROGRESS' => 'bg-info', 'DONE' => 'bg-success', 'CLOSED' => 'bg-secondary', 'CANCELLED' => 'bg-danger'];
    return $map[$st] ?? 'bg-secondary';
}
function cf_priority_class($pr) {
    $map = ['LOW' => 'bg-secondary', 'MEDIUM' => 'bg-primary', 'HIGH' => 'bg-warning text-dark', 'URGENT' => 'bg-danger'];
    return $map[$pr] ?? 'bg-secondary';
}
function cf_patient_name($row) {
    return $row['first_name'] . ' ' . ($row['father_name'] ? $row['father_name'] . ' ' : '') . $row['last_name'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!validateCSRFToken($_POST['csrf_token'] ?? '')) {
            throw new Exception('رمز الحماية غير صالح، أعد المحاولة');
        }

        if ($action === 'add') {
            checkPermission('customer_followup', 'allow_add');

            $patient_id = (int)($_POST['patient_id'] ?? 0);
            $category = trim($_POST['category'] ?? '');
            $subject = trim($_POST['subject'] ?? '');
            $description = trim($_POST['description'] ?? '');

            if ($patient_id <= 0) throw new Exception('يرجى اختيار المريض');
            if (!isset($CATEGORIES[$category])) throw new Exception('نوع المتابعة غير صالح');
            if ($subject === '') throw new Exception('الموضوع مطلوب');

            $followup_date = trim($_POST['followup_date'] ?? '');
            $due_date = trim($_POST['due_date'] ?? '') ?: null;
            $priority = isset($PRIORITIES[$_POST['priority'] ?? '']) ? $_POST['priority'] : 'MEDIUM';
            $method = isset($METHODS[$_POST['method'] ?? '']) ? $_POST['method'] : 'OTHER';
            $assigned_to = (int)($_POST['assigned_to'] ?? 0) ?: null;
            $related_receivable_id = (int)($_POST['related_receivable_id'] ?? 0) ?: null;
            $related_appointment_id = (int)($_POST['related_appointment_id'] ?? 0) ?: null;
            $related_visit_id = (int)($_POST['related_visit_id'] ?? 0) ?: null;

            $followup_number = generateSerialNumber($pdo, 'customer_followups', 'followup_number', 'FLW', 6);

            $stmt = $pdo->prepare("
                INSERT INTO customer_followups
                    (followup_number, patient_id, category, subject, description, followup_date, due_date,
                     priority, method, related_receivable_id, related_appointment_id, related_visit_id,
                     status, assigned_to, created_by, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'OPEN', ?, ?, NOW())
            ");
            $stmt->execute([$followup_number, $patient_id, $category, $subject, $description,
                $followup_date ?: null, $due_date, $priority, $method, $related_receivable_id,
                $related_appointment_id, $related_visit_id, $assigned_to, $uid]);

            $message = 'تمت إضافة المتابعة ' . $followup_number . ' بنجاح';
            $new_id = (int)$pdo->lastInsertId();
            $after_add = (int)($_POST['after_add'] ?? 0);
            if ($after_add === 1 && $new_id > 0) {
                header('Location: index.php?action=view&id=' . $new_id);
                exit;
            }

        } elseif ($action === 'edit') {
            checkPermission('customer_followup', 'allow_edit');

            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) throw new Exception('معرف غير صالح');

            $category = trim($_POST['category'] ?? '');
            $subject = trim($_POST['subject'] ?? '');
            $description = trim($_POST['description'] ?? '');
            if (!isset($CATEGORIES[$category])) throw new Exception('نوع المتابعة غير صالح');
            if ($subject === '') throw new Exception('الموضوع مطلوب');

            $followup_date = trim($_POST['followup_date'] ?? '');
            $due_date = trim($_POST['due_date'] ?? '') ?: null;
            $priority = isset($PRIORITIES[$_POST['priority'] ?? '']) ? $_POST['priority'] : 'MEDIUM';
            $method = isset($METHODS[$_POST['method'] ?? '']) ? $_POST['method'] : 'OTHER';
            $status = isset($STATUSES[$_POST['status'] ?? '']) ? $_POST['status'] : 'OPEN';
            $assigned_to = (int)($_POST['assigned_to'] ?? 0) ?: null;
            $outcome_notes = trim($_POST['outcome_notes'] ?? '');

            $stmt = $pdo->prepare("
                UPDATE customer_followups
                SET category = ?, subject = ?, description = ?, followup_date = ?, due_date = ?,
                    priority = ?, method = ?, status = ?, outcome_notes = ?, assigned_to = ?,
                    updated_by = ?, updated_at = NOW()
                WHERE id = ?
            ");
            $stmt->execute([$category, $subject, $description, $followup_date ?: null, $due_date,
                $priority, $method, $status, $outcome_notes, $assigned_to, $uid, $id]);

            $message = 'تم تحديث المتابعة بنجاح';

        } elseif ($action === 'status') {
            checkPermission('customer_followup', 'allow_edit');

            $id = (int)($_POST['id'] ?? 0);
            $status = $_POST['status'] ?? '';
            if ($id <= 0) throw new Exception('معرف غير صالح');
            if (!isset($STATUSES[$status])) throw new Exception('الحالة غير صالحة');

            $stmt = $pdo->prepare("UPDATE customer_followups SET status = ?, updated_by = ?, updated_at = NOW() WHERE id = ?");
            $stmt->execute([$status, $uid, $id]);
            $message = 'تم تحديث حالة المتابعة إلى «' . $STATUSES[$status] . '»';

        } elseif ($action === 'message') {
            checkPermission('customer_followup', 'allow_edit');

            $followup_id = (int)($_POST['followup_id'] ?? 0);
            $notes = trim($_POST['notes'] ?? '');
            $result = trim($_POST['result'] ?? '');
            if ($followup_id <= 0) throw new Exception('معرف المتابعة غير صالح');
            if ($notes === '' && $result === '') throw new Exception('أدخل ملاحظة أو نتيجة التواصل');

            $contact_date = trim($_POST['contact_date'] ?? '') ?: date('Y-m-d H:i:s');
            $contact_date = str_replace('T', ' ', $contact_date);
            $next_contact_date = trim($_POST['next_contact_date'] ?? '') ?: null;
            if ($next_contact_date !== null) {
                $next_contact_date = str_replace('T', ' ', $next_contact_date);
            }
            $channel = isset($METHODS[$_POST['channel'] ?? '']) ? $_POST['channel'] : 'OTHER';

            $stmt = $pdo->prepare("
                INSERT INTO customer_followup_messages
                    (followup_id, contact_date, channel, notes, result, next_contact_date, created_by, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            $stmt->execute([$followup_id, $contact_date, $channel, $notes, $result, $next_contact_date, $uid]);
            $message = 'تم تسجيل التواصل بنجاح';

        } elseif ($action === 'delete') {
            checkPermission('customer_followup', 'allow_delete');

            $id = (int)($_POST['id'] ?? 0);
            if ($id <= 0) throw new Exception('معرف غير صالح');

            $stmt = $pdo->prepare("UPDATE customer_followups SET status = 'CANCELLED', deleted_at = NOW(), deleted_by = ?, updated_at = NOW() WHERE id = ?");
            $stmt->execute([$uid, $id]);
            $stmt = $pdo->prepare("UPDATE customer_followup_messages SET deleted_at = NOW(), deleted_by = ? WHERE followup_id = ? AND deleted_at IS NULL");
            $stmt->execute([$uid, $id]);
            $message = 'تم حذف المتابعة بنجاح';
        }
    } catch (Exception $e) {
        $error = $e->getMessage();
    }
}

// ==================== تحميل البيانات ====================

$view_item = null;
if ($action === 'view') {
    $vid = (int)($_GET['id'] ?? 0);
    if ($vid > 0) {
        $stmt = $pdo->prepare("
            SELECT cf.*,
                   p.patient_number, p.first_name, p.father_name, p.last_name, p.phone, p.mobile,
                   u.full_name AS assigned_name
            FROM customer_followups cf
            LEFT JOIN patients p ON cf.patient_id = p.id
            LEFT JOIN users u ON cf.assigned_to = u.id
            WHERE cf.id = ? AND cf.deleted_at IS NULL
        ");
        $stmt->execute([$vid]);
        $view_item = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$view_item) {
            $error = 'المتابعة غير موجودة أو محذوفة';
            $action = 'list';
        }
    } else {
        $action = 'list';
    }
}

$patients_list = $pdo->query("SELECT id, patient_number, first_name, father_name, last_name, phone FROM patients WHERE deleted_at IS NULL ORDER BY first_name, last_name")->fetchAll(PDO::FETCH_ASSOC);
$users_list = $pdo->query("SELECT id, full_name, username FROM users WHERE is_active = 1 AND deleted_at IS NULL ORDER BY full_name")->fetchAll(PDO::FETCH_ASSOC);

// الإحصائيات
$stats = ['total' => 0, 'open' => 0, 'overdue' => 0, 'done' => 0];
$srow = $pdo->query("
    SELECT
        COUNT(*) AS total,
        SUM(status IN ('OPEN','IN_PROGRESS')) AS open,
        SUM(status NOT IN ('DONE','CLOSED','CANCELLED') AND followup_date IS NOT NULL AND followup_date < CURDATE()) AS overdue,
        SUM(status IN ('DONE','CLOSED')) AS done
    FROM customer_followups
    WHERE deleted_at IS NULL
")->fetch(PDO::FETCH_ASSOC);
$stats = [
    'total' => (int)$srow['total'],
    'open' => (int)$srow['open'],
    'overdue' => (int)$srow['overdue'],
    'done' => (int)$srow['done'],
];

$edit_item = null;
if (($action === 'edit' || $action === 'list') && isset($_GET['id'])) {
    $stmt = $pdo->prepare("SELECT * FROM customer_followups WHERE id = ? AND deleted_at IS NULL");
    $stmt->execute([(int)$_GET['id']]);
    $edit_item = $stmt->fetch(PDO::FETCH_ASSOC);
}

// القائمة مع الفلاتر
$f_status = trim((string)($_GET['f_status'] ?? ''));
$f_category = trim((string)($_GET['f_category'] ?? ''));
$f_priority = trim((string)($_GET['f_priority'] ?? ''));
$q = trim((string)($_GET['q'] ?? ''));

$list_sql = "
    SELECT cf.*, p.patient_number, p.first_name, p.father_name, p.last_name,
           u.full_name AS assigned_name,
           (SELECT COUNT(*) FROM customer_followup_messages cm WHERE cm.followup_id = cf.id AND cm.deleted_at IS NULL) AS messages_count,
           (SELECT MAX(contact_date) FROM customer_followup_messages cm WHERE cm.followup_id = cf.id AND cm.deleted_at IS NULL) AS last_contact
    FROM customer_followups cf
    LEFT JOIN patients p ON cf.patient_id = p.id
    LEFT JOIN users u ON cf.assigned_to = u.id
    WHERE cf.deleted_at IS NULL
";
$params = [];
if ($f_status !== '' && isset($STATUSES[$f_status])) {
    $list_sql .= " AND cf.status = ?";
    $params[] = $f_status;
}
if ($f_category !== '' && isset($CATEGORIES[$f_category])) {
    $list_sql .= " AND cf.category = ?";
    $params[] = $f_category;
}
if ($f_priority !== '' && isset($PRIORITIES[$f_priority])) {
    $list_sql .= " AND cf.priority = ?";
    $params[] = $f_priority;
}
if ($q !== '') {
    $list_sql .= " AND (cf.followup_number LIKE ? OR cf.subject LIKE ? OR p.patient_number LIKE ? OR CONCAT(p.first_name, ' ', IFNULL(p.father_name,''), ' ', p.last_name) LIKE ?)";
    $like = '%' . $q . '%';
    array_push($params, $like, $like, $like, $like);
}
$list_sql .= " ORDER BY (cf.status IN ('OPEN','IN_PROGRESS')) DESC, cf.followup_date DESC, cf.id DESC LIMIT 300";

$list_stmt = $pdo->prepare($list_sql);
$list_stmt->execute($params);
$followups = $list_stmt->fetchAll(PDO::FETCH_ASSOC);

include '../../includes/header.php';
?>
<div class="container-fluid py-3 px-3 px-md-4">

    <?php if ($action === 'view' && $view_item): ?>
        <!-- ==================== عرض تفاصيل متابعة ==================== -->
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-3">
            <div>
                <h5 class="mb-1"><i class="bi bi-person-lines-fill text-primary me-2"></i> تفاصيل متابعة العميل</h5>
                <small class="text-muted"><?php echo safeHtml($view_item['followup_number']); ?> — متابعة <?php echo safeHtml($CATEGORIES[$view_item['category']] ?? $view_item['category']); ?></small>
            </div>
            <div class="d-flex gap-2">
                <a href="?" class="btn btn-outline-secondary" style="border-radius:12px;"><i class="bi bi-arrow-right"></i> عودة للقائمة</a>
                <a href="?action=edit&id=<?php echo $view_item['id']; ?>" class="btn btn-primary-custom"><i class="bi bi-pencil"></i> تعديل</a>
            </div>
        </div>

        <?php if ($message): ?>
            <div class="alert alert-success alert-dismissible fade show"><?php echo safeHtml($message); ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="alert alert-danger alert-dismissible fade show"><?php echo safeHtml($error); ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
        <?php endif; ?>

        <div class="row">
            <div class="col-lg-7">
                <div class="summary-card mb-4">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                        <h6 class="mb-0"><i class="bi bi-info-circle me-1"></i> بيانات المتابعة</h6>
                        <span class="badge <?php echo cf_badge_class($view_item['status']); ?> fs-6"><?php echo $STATUSES[$view_item['status']] ?? $view_item['status']; ?></span>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <div class="filter-label mb-1">المريض</div>
                            <div class="fw-semibold"><?php echo safeHtml(cf_patient_name($view_item)); ?></div>
                            <small class="text-muted"><?php echo safeHtml($view_item['patient_number']); echo $view_item['phone'] ? ' — ' . safeHtml($view_item['phone']) : ''; ?></small>
                        </div>
                        <div class="col-md-6">
                            <div class="filter-label mb-1">الموضوع</div>
                            <div><?php echo safeHtml($view_item['subject']); ?></div>
                        </div>
                        <div class="col-md-6">
                            <div class="filter-label mb-1">تاريخ المتابعة / الاستحقاق</div>
                            <div><?php echo formatDate($view_item['followup_date']); echo $view_item['due_date'] ? ' / ' . formatDate($view_item['due_date']) : ''; ?></div>
                        </div>
                        <div class="col-md-6">
                            <div class="filter-label mb-1">الأولوية ووسيلة التواصل</div>
                            <div>
                                <span class="badge <?php echo cf_priority_class($view_item['priority']); ?>"><?php echo $PRIORITIES[$view_item['priority']] ?? $view_item['priority']; ?></span>
                                <span class="badge bg-light text-dark border ms-1"><?php echo $METHODS[$view_item['method']] ?? $view_item['method']; ?></span>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="filter-label mb-1">المسؤول</div>
                            <div><?php echo $view_item['assigned_name'] ? safeHtml($view_item['assigned_name']) : '<span class="text-muted">غير محدد</span>'; ?></div>
                        </div>
                        <div class="col-md-6">
                            <div class="filter-label mb-1">مرتبط بـ</div>
                            <div>
                                <?php
                                $links = [];
                                if ($view_item['related_receivable_id']) $links[] = 'مستحق #' . $view_item['related_receivable_id'];
                                if ($view_item['related_appointment_id']) $links[] = 'موعد #' . $view_item['related_appointment_id'];
                                if ($view_item['related_visit_id']) $links[] = 'زيارة #' . $view_item['related_visit_id'];
                                echo $links ? safeHtml(implode('، ', $links)) : '<span class="text-muted">—</span>';
                                ?>
                            </div>
                        </div>
                        <?php if (!empty($view_item['description'])): ?>
                            <div class="col-12">
                                <div class="filter-label mb-1">الوصف</div>
                                <div class="text-muted" style="white-space:pre-line"><?php echo safeHtml($view_item['description']); ?></div>
                            </div>
                        <?php endif; ?>
                        <?php if (!empty($view_item['outcome_notes'])): ?>
                            <div class="col-12">
                                <div class="filter-label mb-1">نتيجة المتابعة</div>
                                <div class="text-muted" style="white-space:pre-line"><?php echo safeHtml($view_item['outcome_notes']); ?></div>
                            </div>
                        <?php endif; ?>
                    </div>

                    <hr class="my-3">
                    <div class="filter-label mb-2">تغيير الحالة</div>
                    <div class="d-flex flex-wrap gap-2">
                        <?php foreach (['OPEN', 'IN_PROGRESS', 'DONE', 'CLOSED', 'CANCELLED'] as $st): ?>
                            <?php if ($st === $view_item['status']) continue; ?>
                            <form method="post" class="d-inline">
                                <?php echo csrfField(); ?>
                                <input type="hidden" name="action" value="status">
                                <input type="hidden" name="id" value="<?php echo $view_item['id']; ?>">
                                <input type="hidden" name="status" value="<?php echo $st; ?>">
                                <button type="submit" class="btn btn-sm <?php echo $st === 'CANCELLED' ? 'btn-outline-danger' : 'btn-outline-primary'; ?>" style="border-radius:10px;">
                                    <i class="bi <?php echo $st === 'DONE' ? 'bi-check-lg' : ($st === 'CLOSED' ? 'bi-x-circle' : 'bi-arrow-repeat'); ?>"></i>
                                    <?php echo $STATUSES[$st]; ?>
                                </button>
                            </form>
                        <?php endforeach; ?>
                    </div>

                    <form method="post" class="mt-4" onsubmit="return confirm('حذف متابعة <?php echo safeHtml($view_item['followup_number']); ?>؟');">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?php echo $view_item['id']; ?>">
                        <button type="submit" class="btn btn-sm btn-outline-danger" style="border-radius:10px;"><i class="bi bi-trash"></i> حذف المتابعة</button>
                    </form>
                </div>
            </div>

            <div class="col-lg-5">
                <div class="summary-card mb-4">
                    <h6 class="mb-3 border-bottom pb-2"><i class="bi bi-chat-dots me-1"></i> سجل التواصل</h6>

                    <form method="post" class="mb-4 p-3 border rounded" style="background:var(--bg-light,#f8f9fa)">
                        <?php echo csrfField(); ?>
                        <input type="hidden" name="action" value="message">
                        <input type="hidden" name="followup_id" value="<?php echo $view_item['id']; ?>">
                        <div class="row g-2">
                            <div class="col-6">
                                <label class="filter-label mb-1">تاريخ التواصل</label>
                                <input type="datetime-local" name="contact_date" class="filter-input" value="<?php echo date('Y-m-d\TH:i'); ?>">
                            </div>
                            <div class="col-6">
                                <label class="filter-label mb-1">القناة</label>
                                <select name="channel" class="filter-input">
                                    <?php foreach ($METHODS as $mk => $mv): ?>
                                        <option value="<?php echo $mk; ?>"><?php echo $mv; ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-12">
                                <label class="filter-label mb-1">الملاحظات</label>
                                <textarea name="notes" class="filter-input" rows="2" placeholder="ماذا جرى خلال التواصل؟"></textarea>
                            </div>
                            <div class="col-12">
                                <label class="filter-label mb-1">النتيجة / التعهد</label>
                                <input type="text" name="result" class="filter-input" placeholder="وعد بالدفع، موعد قادم، ...">
                            </div>
                            <div class="col-12">
                                <label class="filter-label mb-1">موعد التواصل القادم</label>
                                <input type="datetime-local" name="next_contact_date" class="filter-input">
                            </div>
                            <div class="col-12">
                                <button type="submit" class="btn btn-primary-custom"><i class="bi bi-send"></i> تسجيل التواصل</button>
                            </div>
                        </div>
                    </form>

                    <?php
                    $stmt = $pdo->prepare("
                        SELECT cm.*, u.full_name AS user_name
                        FROM customer_followup_messages cm
                        LEFT JOIN users u ON cm.created_by = u.id
                        WHERE cm.followup_id = ? AND cm.deleted_at IS NULL
                        ORDER BY cm.contact_date DESC, cm.id DESC
                    ");
                    $stmt->execute([$view_item['id']]);
                    $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    if (empty($messages)): ?>
                        <div class="text-center text-muted py-4"><i class="bi bi-inbox"></i> لا يوجد تواصل مسجل بعد</div>
                    <?php else: ?>
                        <div class="d-flex flex-column gap-3">
                            <?php foreach ($messages as $msg): ?>
                                <div class="border rounded p-3" style="background:var(--card-bg);">
                                    <div class="d-flex justify-content-between align-items-center mb-1">
                                        <span class="badge bg-light text-dark border"><?php echo $METHODS[$msg['channel']] ?? $msg['channel']; ?></span>
                                        <small class="text-muted"><?php echo formatDateTime($msg['contact_date'], 'Y-m-d H:i'); ?></small>
                                    </div>
                                    <?php if ($msg['notes'] !== ''): ?>
                                        <div class="small mb-1"><?php echo safeHtml($msg['notes']); ?></div>
                                    <?php endif; ?>
                                    <?php if ($msg['result'] !== ''): ?>
                                        <div class="small text-primary"><i class="bi bi-check2-circle"></i> <?php echo safeHtml($msg['result']); ?></div>
                                    <?php endif; ?>
                                    <div class="d-flex justify-content-between text-muted small mt-2">
                                        <span><?php echo $msg['user_name'] ? safeHtml($msg['user_name']) : '—'; ?></span>
                                        <?php if ($msg['next_contact_date']): ?>
                                            <span><i class="bi bi-clock-history"></i> قادم: <?php echo formatDateTime($msg['next_contact_date'], 'Y-m-d H:i'); ?></span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

    <?php else: ?>
        <!-- ==================== القائمة + النماذج ==================== -->
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3 mb-4">
            <div>
                <h5 class="mb-1"><i class="bi bi-person-lines-fill text-primary me-2"></i> متابعة العملاء</h5>
                <small class="text-muted">إدارة متابعات المرضى والاستحقاقات والتواصل معهم</small>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <a href="?action=add" class="btn btn-primary-custom"><i class="bi bi-plus-lg"></i> متابعة جديدة</a>
            </div>
        </div>

        <?php if ($message): ?>
            <div class="alert alert-success alert-dismissible fade show"><?php echo safeHtml($message); ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="alert alert-danger alert-dismissible fade show"><?php echo safeHtml($error); ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
        <?php endif; ?>

        <!-- بطاقات الإحصاء -->
        <div class="row g-3 mb-4">
            <div class="col-6 col-md-3">
                <div class="summary-card p-3 text-center">
                    <div class="fs-4 fw-bold text-primary"><?php echo $stats['total']; ?></div>
                    <div class="text-muted small">إجمالي المتابعات</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="summary-card p-3 text-center">
                    <div class="fs-4 fw-bold" style="color:#0d6efd"><?php echo $stats['open']; ?></div>
                    <div class="text-muted small">مفتوحة وقيد التنفيذ</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="summary-card p-3 text-center">
                    <div class="fs-4 fw-bold text-danger"><?php echo $stats['overdue']; ?></div>
                    <div class="text-muted small">متأخرة</div>
                </div>
            </div>
            <div class="col-6 col-md-3">
                <div class="summary-card p-3 text-center">
                    <div class="fs-4 fw-bold text-success"><?php echo $stats['done']; ?></div>
                    <div class="text-muted small">منجزة ومغلقة</div>
                </div>
            </div>
        </div>

        <?php if ($action === 'add' || $edit_item): ?>
            <!-- نموذج إضافة / تعديل -->
            <div class="summary-card mb-4">
                <h6 class="mb-3 border-bottom pb-2">
                    <i class="bi bi-clipboard-plus me-1"></i>
                    <?php echo $edit_item ? 'تعديل متابعة ' . safeHtml($edit_item['followup_number']) : 'إضافة متابعة جديدة'; ?>
                </h6>
                <form method="post">
                    <?php echo csrfField(); ?>
                    <input type="hidden" name="action" value="<?php echo $edit_item ? 'edit' : 'add'; ?>">
                    <?php if ($edit_item): ?>
                        <input type="hidden" name="id" value="<?php echo $edit_item['id']; ?>">
                    <?php endif; ?>

                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="filter-label mb-1">المريض <span class="text-danger">*</span></label>
                            <input type="text" id="patient_filter" class="filter-input mb-2" placeholder="بحث بالاسم أو الرقم..." autocomplete="off">
                            <select name="patient_id" id="patient_id" class="filter-input" required size="7">
                                <option value="">— اختر المريض —</option>
                                <?php foreach ($patients_list as $p): ?>
                                    <?php $pname = cf_patient_name($p) . ' (' . $p['patient_number'] . ($p['phone'] ? ' — ' . $p['phone'] : '') . ')'; ?>
                                    <option data-search="<?php echo safeHtml(cf_patient_name($p) . ' ' . $p['patient_number'] . ' ' . $p['phone']); ?>"
                                            value="<?php echo $p['id']; ?>"
                                            <?php echo $edit_item && (int)$edit_item['patient_id'] === (int)$p['id'] ? 'selected' : ''; ?>>
                                        <?php echo safeHtml($pname); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="filter-label mb-1">نوع المتابعة <span class="text-danger">*</span></label>
                            <select name="category" class="filter-input" required>
                                <?php foreach ($CATEGORIES as $ck => $cv): ?>
                                    <option value="<?php echo $ck; ?>" <?php echo $edit_item && $edit_item['category'] === $ck ? 'selected' : ''; ?>><?php echo $cv; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="filter-label mb-1">الأولوية</label>
                            <select name="priority" class="filter-input">
                                <?php foreach ($PRIORITIES as $pk => $pv): ?>
                                    <option value="<?php echo $pk; ?>" <?php echo ($edit_item ? $edit_item['priority'] : 'MEDIUM') === $pk ? 'selected' : ''; ?>><?php echo $pv; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="filter-label mb-1">الموضوع <span class="text-danger">*</span></label>
                            <input type="text" name="subject" class="filter-input" required
                                   value="<?php echo $edit_item ? safeHtml($edit_item['subject']) : ''; ?>"
                                   placeholder="مثال: متابعة مستحقات مالية (رصيد 2560)">
                        </div>
                        <div class="col-md-3">
                            <label class="filter-label mb-1">تاريخ المتابعة</label>
                            <input type="date" name="followup_date" class="filter-input"
                                   value="<?php echo $edit_item ? safeHtml($edit_item['followup_date']) : date('Y-m-d'); ?>">
                        </div>
                        <div class="col-md-3">
                            <label class="filter-label mb-1">تاريخ الاستحقاق</label>
                            <input type="date" name="due_date" class="filter-input"
                                   value="<?php echo $edit_item ? safeHtml($edit_item['due_date']) : ''; ?>">
                        </div>
                        <div class="col-md-12">
                            <label class="filter-label mb-1">الوصف</label>
                            <textarea name="description" class="filter-input" rows="2" placeholder="تفاصيل إضافية..."><?php echo $edit_item ? safeHtml($edit_item['description']) : ''; ?></textarea>
                        </div>
                        <div class="col-md-4">
                            <label class="filter-label mb-1">وسيلة التواصل</label>
                            <select name="method" class="filter-input">
                                <?php foreach ($METHODS as $mk => $mv): ?>
                                    <option value="<?php echo $mk; ?>" <?php echo ($edit_item ? $edit_item['method'] : 'PHONE') === $mk ? 'selected' : ''; ?>><?php echo $mv; ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="filter-label mb-1">المسؤول</label>
                            <select name="assigned_to" class="filter-input">
                                <option value="">— غير محدد —</option>
                                <?php foreach ($users_list as $u): ?>
                                    <option value="<?php echo $u['id']; ?>" <?php echo $edit_item && (int)$edit_item['assigned_to'] === (int)$u['id'] ? 'selected' : ''; ?>>
                                        <?php echo safeHtml($u['full_name'] ?: $u['username']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php if ($edit_item): ?>
                            <div class="col-md-4">
                                <label class="filter-label mb-1">الحالة</label>
                                <select name="status" class="filter-input">
                                    <?php foreach ($STATUSES as $sk => $sv): ?>
                                        <option value="<?php echo $sk; ?>" <?php echo $edit_item['status'] === $sk ? 'selected' : ''; ?>><?php echo $sv; ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-12">
                                <label class="filter-label mb-1">نتيجة المتابعة</label>
                                <textarea name="outcome_notes" class="filter-input" rows="2" placeholder="نتيجة التواصل والخطوات القادمة..."><?php echo safeHtml($edit_item['outcome_notes']); ?></textarea>
                            </div>
                        <?php endif; ?>
                        <div class="col-12 d-flex gap-2">
                            <button type="submit" class="btn btn-primary-custom"><i class="bi bi-save"></i> <?php echo $edit_item ? 'حفظ التعديلات' : 'إضافة المتابعة'; ?></button>
                            <a href="?" class="btn btn-outline-secondary" style="border-radius:12px;">إلغاء</a>
                        </div>
                    </div>
                </form>
            </div>
        <?php endif; ?>

        <!-- فلاتر -->
        <div class="summary-card mb-3">
            <form method="get" class="row g-2 align-items-end">
                <div class="col-md-3 col-lg-2">
                    <label class="filter-label mb-1">الحالة</label>
                    <select name="f_status" class="filter-input">
                        <option value="">الكل</option>
                        <?php foreach ($STATUSES as $sk => $sv): ?>
                            <option value="<?php echo $sk; ?>" <?php echo $f_status === $sk ? 'selected' : ''; ?>><?php echo $sv; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3 col-lg-2">
                    <label class="filter-label mb-1">النوع</label>
                    <select name="f_category" class="filter-input">
                        <option value="">الكل</option>
                        <?php foreach ($CATEGORIES as $ck => $cv): ?>
                            <option value="<?php echo $ck; ?>" <?php echo $f_category === $ck ? 'selected' : ''; ?>><?php echo $cv; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3 col-lg-2">
                    <label class="filter-label mb-1">الأولوية</label>
                    <select name="f_priority" class="filter-input">
                        <option value="">الكل</option>
                        <?php foreach ($PRIORITIES as $pk => $pv): ?>
                            <option value="<?php echo $pk; ?>" <?php echo $f_priority === $pk ? 'selected' : ''; ?>><?php echo $pv; ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3 col-lg-5">
                    <label class="filter-label mb-1">بحث</label>
                    <input type="text" name="q" class="filter-input" placeholder="رقم المتابعة، اسم المريض، رقم المريض، الموضوع..." value="<?php echo safeHtml($q); ?>">
                </div>
                <div class="col-md-12 col-lg-1 d-flex gap-2">
                    <button type="submit" class="btn btn-primary-custom w-100"><i class="bi bi-funnel"></i> تصفية</button>
                </div>
            </form>
        </div>

        <!-- الجدول -->
        <div class="summary-card">
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>#</th>
                            <th>رقم المتابعة</th>
                            <th>المريض</th>
                            <th>النوع</th>
                            <th>الموضوع</th>
                            <th>تاريخ المتابعة</th>
                            <th>الأولوية</th>
                            <th>الحالة</th>
                            <th>المسؤول</th>
                            <th>تواصل</th>
                            <th>إجراءات</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($followups)): ?>
                            <tr><td colspan="11" class="text-center text-muted py-4">لا توجد متابعات مطابقة</td></tr>
                        <?php else: ?>
                            <?php foreach ($followups as $f): ?>
                                <tr>
                                    <td><?php echo $f['id']; ?></td>
                                    <td>
                                        <a href="?action=view&id=<?php echo $f['id']; ?>" class="text-decoration-none"><code><?php echo safeHtml($f['followup_number']); ?></code></a>
                                    </td>
                                    <td>
                                        <div class="fw-semibold"><?php echo safeHtml(cf_patient_name($f)); ?></div>
                                        <small class="text-muted"><?php echo safeHtml($f['patient_number']); ?></small>
                                    </td>
                                    <td><span class="badge bg-light text-dark border"><?php echo $CATEGORIES[$f['category']] ?? $f['category']; ?></span></td>
                                    <td>
                                        <div class="text-truncate" style="max-width:220px" title="<?php echo safeHtml($f['subject']); ?>"><?php echo safeHtml($f['subject']); ?></div>
                                    </td>
                                    <td>
                                        <?php echo formatDate($f['followup_date']); ?>
                                        <?php if (in_array($f['status'], ['OPEN', 'IN_PROGRESS']) && $f['followup_date'] && $f['followup_date'] < date('Y-m-d')): ?>
                                            <div class="badge bg-danger-subtle text-danger border">متأخرة</div>
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="badge <?php echo cf_priority_class($f['priority']); ?>"><?php echo $PRIORITIES[$f['priority']] ?? $f['priority']; ?></span></td>
                                    <td><span class="badge <?php echo cf_badge_class($f['status']); ?>"><?php echo $STATUSES[$f['status']] ?? $f['status']; ?></span></td>
                                    <td><?php echo $f['assigned_name'] ? safeHtml($f['assigned_name']) : '<span class="text-muted">—</span>'; ?></td>
                                    <td>
                                        <?php if ((int)$f['messages_count'] > 0): ?>
                                            <span class="badge bg-light text-dark border"><?php echo (int)$f['messages_count']; ?></span>
                                            <small class="text-muted d-block"><?php echo $f['last_contact'] ? formatDateTime($f['last_contact'], 'Y-m-d') : ''; ?></small>
                                        <?php else: ?>
                                            <span class="text-muted small">—</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="d-flex gap-1">
                                            <a href="?action=view&id=<?php echo $f['id']; ?>" class="btn btn-sm btn-outline-primary" title="عرض"><i class="bi bi-eye"></i></a>
                                            <?php if (canEdit('customer_followup')): ?>
                                                <a href="?action=edit&id=<?php echo $f['id']; ?>" class="btn btn-sm btn-outline-secondary" title="تعديل"><i class="bi bi-pencil"></i></a>
                                            <?php endif; ?>
                                            <?php if (canDelete('customer_followup')): ?>
                                                <form method="post" class="d-inline" onsubmit="return confirm('حذف متابعة <?php echo safeHtml($f['followup_number']); ?>؟');">
                                                    <?php echo csrfField(); ?>
                                                    <input type="hidden" name="action" value="delete">
                                                    <input type="hidden" name="id" value="<?php echo $f['id']; ?>">
                                                    <button type="submit" class="btn btn-sm btn-outline-danger" title="حذف"><i class="bi bi-trash"></i></button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
            <div class="mt-2 text-muted small">
                <i class="bi bi-info-circle"></i> إجمالي <?php echo count($followups); ?> متابعة (معروض حتى 300)
            </div>
        </div>
    <?php endif; ?>
</div>

<script>
(function () {
    var filter = document.getElementById('patient_filter');
    if (!filter) return;
    var sel = document.getElementById('patient_id');
    filter.addEventListener('input', function () {
        var term = filter.value.trim().toLowerCase();
        var selectedValue = sel.value;
        var found = false;
        for (var i = 0; i < sel.options.length; i++) {
            var opt = sel.options[i];
            var label = (opt.getAttribute('data-search') || opt.text).toLowerCase();
            if (term === '' || label.indexOf(term) !== -1) {
                opt.style.display = '';
                if (!found) { found = true; }
            } else {
                opt.style.display = 'none';
            }
        }
        sel.value = selectedValue;
    });
})();
</script>
<?php include '../../includes/footer.php'; ?>