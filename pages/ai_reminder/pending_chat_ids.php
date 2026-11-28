<?php
// pages/ai_reminder/pending_chat_ids.php
require_once '../../config/config.php';
if (!isset($_SESSION['user_id'])) {
    echo "<script>window.location.href = '../../auth/login.php';</script>";
    exit;
}
if (!hasPermission('settings', 'manage') && !hasPermission('settings', 'allow_view')) {
    echo "<script>window.location.href = '../../unauthorized.php';</script>";
    exit;
}

$rows = [];
try {
    $stmt = $pdo->query("SELECT chat_id, created_at FROM pending_chat_ids ORDER BY created_at DESC");
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $rows = [];
}

include '../../includes/header.php';
?>
<div class="container-fluid" dir="rtl">
    <div class="row">
        <div class="dashboard-content mt-4">
            <div class="container-fluid">
                <h4 class="mb-3"><i class="fas fa-list ms-2"></i> Chat IDs المعلقة (قيد الربط)</h4>
                <a href="index.php" class="btn btn-sm btn-outline-secondary mb-3"><i class="fas fa-arrow-right ms-1"></i> رجوع</a>
                <div class="card settings-card">
                    <div class="card-body">
                        <div class="table-responsive">
                            <table class="table table-hover align-middle">
                                <thead><tr><th>#</th><th>Chat ID</th><th>أُنشئ في</th></tr></thead>
                                <tbody>
                                    <?php if (empty($rows)): ?>
                                        <tr><td colspan="3" class="text-center text-muted">لا توجد Chat IDs معلقة</td></tr>
                                    <?php else: ?>
                                        <?php foreach ($rows as $i => $r): ?>
                                            <tr>
                                                <td><?php echo $i + 1; ?></td>
                                                <td><code><?php echo htmlspecialchars($r['chat_id']); ?></code></td>
                                                <td><?php echo htmlspecialchars($r['created_at']); ?></td>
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
</div>
<?php include '../../includes/footer.php'; ?>
