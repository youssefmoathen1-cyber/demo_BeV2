<?php
if (!defined('ACCESS_ALLOWED')) {
    define('ACCESS_ALLOWED', true);
}

require_once '../../config/config.php';
require_once '../../includes/helpers.php';

canView('receivables');

$is_admin = isAdminOrAccountant();
if (!$is_admin) {
    header('Location: ' . BASE_URL . '/pages/unauthorized.php');
    exit;
}

// Auto-create documentation table
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS receivable_missing_notes (
        id INT AUTO_INCREMENT PRIMARY KEY,
        missing_receivable_id INT NOT NULL UNIQUE,
        note TEXT NULL,
        created_by INT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
} catch (PDOException $e) {
    error_log("missing notes table create: " . $e->getMessage());
}

// Handle POST note save
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_note') {
    $mid = (int)($_POST['missing_id'] ?? 0);
    $note = trim($_POST['note'] ?? '');
    $uid = (int)($_SESSION['user_id'] ?? 0);
    if ($mid > 0) {
        try {
            $stmt = $pdo->prepare("INSERT INTO receivable_missing_notes (missing_receivable_id, note, created_by)
                VALUES (?, ?, ?)
                ON DUPLICATE KEY UPDATE note = VALUES(note), created_by = VALUES(created_by), updated_at = NOW()");
            $stmt->execute([$mid, $note, $uid]);
            $_SESSION['message'] = ['type' => 'success', 'text' => 'تم حفظ التوثيق'];
        } catch (PDOException $e) {
            error_log("save note: " . $e->getMessage());
            $_SESSION['message'] = ['type' => 'danger', 'text' => 'فشل حفظ التوثيق'];
        }
    }
    header('Location: ' . $_SERVER['REQUEST_URI']);
    exit;
}

// Filters
$date_from = isset($_GET['date_from']) ? trim($_GET['date_from']) : '';
$date_to = isset($_GET['date_to']) ? trim($_GET['date_to']) : '';

// Fetch all receivable ids + minimal context
$ids = [];
$ctx = []; // id => row
try {
    $sql = "SELECT r.id, r.receipt_number, r.payment_date, r.status, r.deleted_at,
                   r.amount_paid, r.paid_currency, r.amount_in_usd, r.transaction_type,
                   r.patient_id, p.first_name, p.last_name, p.patient_number
            FROM receivables r
            LEFT JOIN patients p ON r.patient_id = p.id
            ORDER BY r.id ASC";
    $stmt = $pdo->query($sql);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $ids[] = (int)$row['id'];
        $ctx[(int)$row['id']] = $row;
    }
} catch (PDOException $e) {
    error_log("fetch ids: " . $e->getMessage());
}

// Detect gaps
$gaps = [];
sort($ids);
for ($i = 0; $i < count($ids) - 1; $i++) {
    $cur = $ids[$i];
    $next = $ids[$i + 1];
    if ($next - $cur > 1) {
        for ($m = $cur + 1; $m < $next; $m++) {
            $gaps[] = ['missing' => $m, 'prev' => $cur, 'next' => $next];
        }
    }
}

// Optional date filter on neighboring receipts
if (!empty($date_from) || !empty($date_to)) {
    $filtered = [];
    foreach ($gaps as $g) {
        $prevDate = $ctx[$g['prev']]['payment_date'] ?? '';
        $nextDate = $ctx[$g['next']]['payment_date'] ?? '';
        $ok = true;
        if (!empty($date_from)) {
            if ($prevDate < $date_from && $nextDate < $date_from) $ok = false;
        }
        if (!empty($date_to)) {
            if ($prevDate > $date_to && $nextDate > $date_to) $ok = false;
        }
        if ($ok) $filtered[] = $g;
    }
    $gaps = $filtered;
}

// Load existing notes
$notes = [];
try {
    $stmt = $pdo->query("SELECT missing_receivable_id, note, created_by, created_at, updated_at FROM receivable_missing_notes");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $n) {
        $notes[(int)$n['missing_receivable_id']] = $n;
    }
} catch (PDOException $e) {}

$clinic_info = getClinicInfo($pdo);
include '../../includes/header.php';
?>
<div class="container-fluid py-3 px-3 px-md-4">
    <div class="page-header fade-in-up">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
            <div>
                <h2><i class="bi bi-journal-text me-2"></i> توثيق الإيصالات المفقودة</h2>
                <p class="mb-0 small">كشف الفجوات في تسلسل معرفات الإيصالات (receivables.id) — للمسؤول والمحاسب فقط</p>
            </div>
            <div class="d-flex gap-2">
                <a href="receivables.php" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-right"></i> المقبوضات</a>
            </div>
        </div>
    </div>

    <?php if (isset($_SESSION['message'])): ?>
        <div class="alert alert-<?php echo $_SESSION['message']['type']; ?> alert-dismissible fade show" role="alert">
            <?php echo $_SESSION['message']['text']; ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
        <?php unset($_SESSION['message']); ?>
    <?php endif; ?>

    <div class="filter-card no-print mb-3">
        <form method="GET" action="?" id="filterForm" autocomplete="off">
            <div class="filter-group">
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-calendar"></i> من</label>
                    <input type="date" class="filter-input" name="date_from" id="dateFrom" value="<?php echo htmlspecialchars($date_from); ?>">
                </div>
                <div class="filter-item">
                    <label class="filter-label"><i class="bi bi-calendar"></i> إلى</label>
                    <input type="date" class="filter-input" name="date_to" id="dateTo" value="<?php echo htmlspecialchars($date_to); ?>">
                </div>
                <div class="filter-item" style="flex:0 0 auto; align-self:end;">
                    <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-search"></i> تصفية</button>
                </div>
            </div>
        </form>
    </div>

    <div class="alert alert-info">
        <i class="bi bi-info-circle me-1"></i>
        إجمالي الفجوات المكتشفة: <strong><?php echo count($gaps); ?></strong>
        (معرّفات الإيصالات غير الموجودة في جدول receivables)
    </div>

    <?php if (empty($gaps)): ?>
        <div class="empty-state text-center py-5">
            <i class="bi bi-check-circle fs-1 text-success"></i>
            <h5 class="mt-3">لا توجد فجوات</h5>
            <p class="text-muted">تسلسل معرفات الإيصالات متصل</p>
        </div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-dark">
                    <tr>
                        <th>#</th>
                        <th>المعرّف المفقود</th>
                        <th>الإيصال السابق</th>
                        <th>الإيصال التالي</th>
                        <th>التوثيق</th>
                        <th>إجراء</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($gaps as $idx => $g):
                    $miss = $g['missing'];
                    $prev = $ctx[$g['prev']] ?? null;
                    $next = $ctx[$g['next']] ?? null;
                    $note = $notes[$miss]['note'] ?? '';
                ?>
                    <tr>
                        <td><?php echo $idx + 1; ?></td>
                        <td><span class="badge bg-danger"><?php echo $miss; ?></span></td>
                        <td>
                            <?php if ($prev): ?>
                                <div><strong><?php echo htmlspecialchars($prev['receipt_number']); ?></strong></div>
                                <div class="small text-muted"><?php echo htmlspecialchars($prev['payment_date']); ?> — <?php echo htmlspecialchars(($prev['first_name'] ?? '') . ' ' . ($prev['last_name'] ?? '')); ?></div>
                                <div class="small"><?php echo number_format($prev['amount_paid'], 2); ?> <?php echo htmlspecialchars($prev['paid_currency']); ?> (<?php echo htmlspecialchars($prev['status']); ?>)</div>
                            <?php else: ?>—<?php endif; ?>
                        </td>
                        <td>
                            <?php if ($next): ?>
                                <div><strong><?php echo htmlspecialchars($next['receipt_number']); ?></strong></div>
                                <div class="small text-muted"><?php echo htmlspecialchars($next['payment_date']); ?> — <?php echo htmlspecialchars(($next['first_name'] ?? '') . ' ' . ($next['last_name'] ?? '')); ?></div>
                                <div class="small"><?php echo number_format($next['amount_paid'], 2); ?> <?php echo htmlspecialchars($next['paid_currency']); ?> (<?php echo htmlspecialchars($next['status']); ?>)</div>
                            <?php else: ?>—<?php endif; ?>
                        </td>
                        <td style="min-width:220px;">
                            <?php if ($note !== ''): ?>
                                <div class="small"><i class="bi bi-check-circle text-success me-1"></i><?php echo nl2br(htmlspecialchars($note)); ?></div>
                                <div class="small text-muted"><?php echo htmlspecialchars($notes[$miss]['updated_at'] ?? ''); ?></div>
                            <?php else: ?>
                                <span class="badge bg-warning text-dark">غير موثّق</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <button class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#noteModal<?php echo $miss; ?>">
                                <i class="bi bi-pencil"></i> توثيق
                            </button>
                            <!-- Modal -->
                            <div class="modal fade" id="noteModal<?php echo $miss; ?>" tabindex="-1">
                                <div class="modal-dialog">
                                    <div class="modal-content">
                                        <form method="POST" action="?<?php echo http_build_query($_GET); ?>">
                                            <input type="hidden" name="action" value="save_note">
                                            <input type="hidden" name="missing_id" value="<?php echo $miss; ?>">
                                            <div class="modal-header">
                                                <h5 class="modal-title">توثيق المعرّف <?php echo $miss; ?></h5>
                                                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                            </div>
                                            <div class="modal-body">
                                                <label class="form-label">السبب / الملاحظة</label>
                                                <textarea name="note" class="form-control" rows="4" placeholder="مثال: إلغاء تلقائي، خطأ في الإدخال، فجوة في التسلسل..."><?php echo htmlspecialchars($note); ?></textarea>
                                            </div>
                                            <div class="modal-footer">
                                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">إلغاء</button>
                                                <button type="submit" class="btn btn-primary">حفظ</button>
                                            </div>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php include '../../includes/footer.php'; ?>
</body>
</html>
