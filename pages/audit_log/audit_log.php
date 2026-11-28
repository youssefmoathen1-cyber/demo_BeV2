<?php
require_once '../../config/config.php';

checkPermission('audit_log', 'allow_view');

$pdo = $GLOBALS['pdo'];

// جلب سجل التدقيق
$stmt = $pdo->prepare("
    SELECT al.*, u.username, u.full_name
    FROM audit_logs al
    LEFT JOIN users u ON al.user_id = u.id
    ORDER BY al.created_at DESC
    LIMIT 100
");
$stmt->execute();
$logs = $stmt->fetchAll();
?>

<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>سجل التدقيق - مركز بي للتجميل و طب الاسنان</title>
    <link href="../../assets/css/bootstrap.min.css" rel="stylesheet">
    <link href="../../assets/css/all.min.css" rel="stylesheet">
</head>
<body>

<?php require_once '../../includes/header.php'; ?>

<div class="container-fluid mt-4">
    
    <div class="card">
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead class="table-light">
                        <tr>
                            <th>التاريخ والوقت</th>
                            <th>المستخدم</th>
                            <th>الإجراء</th>
                            <th>الجدول</th>
                            <th>معرف السجل</th>
                            <th>التفاصيل</th>
                            <th>عنوان IP</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($logs as $log): ?>
                        <tr>
                            <td><?php echo date('Y/m/d H:i:s', strtotime($log['created_at'])); ?></td>
                            <td>
                                <?php echo htmlspecialchars($log['full_name'] ?? $log['username'] ?? 'غير معروف'); ?>
                            </td>
                            <td>
                                <span class="badge 
                                    <?php 
                                    echo match($log['action']) {
                                        'INSERT' => 'bg-success',
                                        'UPDATE', 'UPDATE_STATUS' => 'bg-warning',
                                        'DELETE' => 'bg-danger',
                                        default => 'bg-secondary'
                                    };
                                    ?>
                                ">
                                    <?php echo $log['action']; ?>
                                </span>
                            </td>
                            <td><?php echo htmlspecialchars($log['table_name']); ?></td>
                            <td><?php echo $log['record_id']; ?></td>
                            <td>
                                <button type="button" class="btn btn-sm btn-outline-info" 
                                        onclick="showDetails(<?php echo $log['id']; ?>)">
                                    <i class="fas fa-eye"></i> عرض التفاصيل
                                </button>
                                <div id="details-<?php echo $log['id']; ?>" style="display:none;">
                                    <div class="mt-2">
                                        <strong>القيم القديمة:</strong>
                                        <pre class="bg-light p-2 small"><?php 
                                            // التحقق من وجود قيمة وعدم كونها NULL قبل استخدام json_decode
                                            $old = null;
                                            if (!empty($log['old_values']) && $log['old_values'] !== null) {
                                                $old = json_decode($log['old_values'], true);
                                            }
                                            
                                            if ($old && is_array($old)) {
                                                foreach ($old as $key => $value) {
                                                    if (!in_array($key, ['password', 'remember_token'])) {
                                                        echo htmlspecialchars("$key: " . (is_array($value) ? json_encode($value) : $value)) . "\n";
                                                    }
                                                }
                                            } else {
                                                echo 'لا توجد قيم قديمة';
                                            }
                                        ?></pre>
                                        <strong>القيم الجديدة:</strong>
                                        <pre class="bg-light p-2 small"><?php 
                                            // التحقق من وجود قيمة وعدم كونها NULL قبل استخدام json_decode
                                            $new = null;
                                            if (!empty($log['new_values']) && $log['new_values'] !== null) {
                                                $new = json_decode($log['new_values'], true);
                                            }
                                            
                                            if ($new && is_array($new)) {
                                                foreach ($new as $key => $value) {
                                                    if (!in_array($key, ['password', 'remember_token'])) {
                                                        echo htmlspecialchars("$key: " . (is_array($value) ? json_encode($value) : $value)) . "\n";
                                                    }
                                                }
                                            } else {
                                                echo 'لا توجد قيم جديدة';
                                            }
                                        ?></pre>
                                    </div>
                                </div>
                            </td>
                            <td><?php echo htmlspecialchars($log['ip_address'] ?? '---'); ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
function showDetails(id) {
    const detailsDiv = document.getElementById('details-' + id);
    if (detailsDiv.style.display === 'none') {
        detailsDiv.style.display = 'block';
    } else {
        detailsDiv.style.display = 'none';
    }
}
</script>
<?php include '../../includes/footer.php'; ?>
</body>
</html>