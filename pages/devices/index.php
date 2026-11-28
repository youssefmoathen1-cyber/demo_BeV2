<?php
// ✅ تعريف ثابت المسار الأساسي قبل أي تضمين
if (!defined('ABSPATH')) {
    define('ABSPATH', dirname(__DIR__, 2) . '/');
}

// ✅ تضمين الملفات الأساسية بالترتيب الصحيح
require_once ABSPATH . 'config/config.php';


requirePermission('manage_settings'); // تم إزالة named argument

$pdo = $pdo; // استخدام PDO بدلاً من mysqli

// تنفيذ الاستعلام باستخدام PDO
$stmt = $pdo->query("
    SELECT d.*, b.branch_name_ar 
    FROM devices d 
    LEFT JOIN branches b ON d.branch_id = b.id 
    ORDER BY d.id DESC
");
$devices = $stmt->fetchAll(); // جلب جميع النتائج كمصفوفة
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>إدارة الموظفين</title>
    <!-- Bootstrap 5 RTL -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.rtl.min.css">
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <!-- Google Fonts - Tajawal -->
    <link href="https://fonts.googleapis.com/css2?family=Tajawal:wght@300;400;500;700&display=swap" rel="stylesheet">
    <style>
        body {
            font-family: var(--font-family-primary);
            background: linear-gradient(135deg, var(--light) 0%, var(--card-bg) 100%);
            min-height: 100vh;
        }
        .container-fluid { padding: 20px; }
        .card {
            border: none;
            border-radius: 15px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.1);
            overflow: hidden;
            transition: transform 0.3s ease;
            margin-bottom: 20px;
        }
        .card:hover { transform: translateY(-5px); }
        .card-header {
            background: linear-gradient(135deg, var(--primary) 0%, var(--primary-dark) 100%);
            color: white;
            font-weight: 600;
            padding: 15px 20px;
            border-bottom: none;
        }
        .card-header i { margin-left: 8px; }
        .btn-primary {
            background: linear-gradient(135deg, var(--primary) 0%, var(--primary-dark) 100%);
            border: none;
            border-radius: 50px;
            padding: 8px 20px;
            font-weight: 600;
            transition: all 0.3s ease;
        }
        .btn-primary:hover {
            transform: scale(1.05);
            box-shadow: 0 5px 15px rgba(102,126,234,0.4);
        }
        .btn-success {
            background: linear-gradient(135deg, var(--success) 0%, #1e7e34 100%);
            border: none;
            border-radius: 50px;
            padding: 8px 20px;
            font-weight: 600;
        }
        .btn-warning {
            background: linear-gradient(135deg, var(--warning) 0%, #cc9a00 100%);
            border: none;
            border-radius: 50px;
            padding: 8px 20px;
            font-weight: 600;
        }
        .btn-danger {
            background: linear-gradient(135deg, var(--danger) 0%, #b82a36 100%);
            border: none;
            border-radius: 50px;
            padding: 8px 20px;
            font-weight: 600;
        }
        .btn-info {
            background: linear-gradient(135deg, var(--info) 0%, #117a8b 100%);
            border: none;
            border-radius: 50px;
            padding: 8px 20px;
            font-weight: 600;
        }
        .btn-secondary {
            background: linear-gradient(135deg, var(--secondary) 0%, #4a4f54 100%);
            border: none;
            border-radius: 50px;
            padding: 8px 20px;
            font-weight: 600;
        }
        .table {
            border-radius: 10px;
            overflow: hidden;
            box-shadow: 0 5px 15px rgba(0,0,0,0.05);
        }
        .table thead {
            background: linear-gradient(135deg, var(--primary) 0%, var(--primary-dark) 100%);
            color: white;
        }
        .table th, .table td {
            vertical-align: middle;
            text-align: center;
        }
        .avatar {
            width: 40px;
            height: 40px;
            border-radius: 50%;
            object-fit: cover;
            border: 2px solid #fff;
            box-shadow: 0 2px 5px rgba(0,0,0,0.1);
        }
        .badge-status {
            padding: 5px 10px;
            border-radius: 50px;
            font-weight: 500;
        }
        .filter-form {
            background: var(--card-bg);
            padding: 20px;
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.05);
            margin-bottom: 20px;
        }
        .action-btns .btn {
            margin: 2px;
            padding: 5px 10px;
            font-size: 0.85rem;
        }
    </style>
</head>
<body></body>
<h2>إدارة أجهزة البصمة</h2>
<div class="card">
    <div class="card-header">
        <a href="add.php" class="btn btn-primary"><i class="fas fa-plus"></i> إضافة جهاز</a>
    </div>
    <div class="card-body">
        <table class="table table-striped">
            <thead>
                <tr>
                    <th>#</th>
                    <th>كود الجهاز</th>
                    <th>الاسم</th>
                    <th>IP</th>
                    <th>الفرع</th>
                    <th>الحالة</th>
                    <th>آخر مزامنة</th>
                    <th>الإجراءات</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($devices as $d): ?> <!-- استخدام foreach بدلاً من while -->
                <tr>
                    <td><?php echo $d['id']; ?></td>
                    <td><?php echo htmlspecialchars($d['device_code']); ?></td>
                    <td><?php echo htmlspecialchars($d['device_name']); ?></td>
                    <td><?php echo htmlspecialchars($d['device_ip']); ?>:<?php echo $d['device_port']; ?></td>
                    <td><?php echo htmlspecialchars($d['branch_name_ar']); ?></td>
                    <td>
                        <?php if ($d['status'] == 'active'): ?>
                            <span class="badge bg-success">نشط</span>
                        <?php elseif ($d['status'] == 'inactive'): ?>
                            <span class="badge bg-secondary">غير نشط</span>
                        <?php elseif ($d['status'] == 'maintenance'): ?>
                            <span class="badge bg-warning">صيانة</span>
                        <?php else: ?>
                            <span class="badge bg-danger">غير متصل</span>
                        <?php endif; ?>
                        <?php if ($d['is_online']): ?>
                            <span class="badge bg-info">متصل</span>
                        <?php endif; ?>
                    </td>
                    <td><?php echo $d['last_sync'] ? date('Y-m-d H:i', strtotime($d['last_sync'])) : '-'; ?></td>
                    <td>
                        <a href="edit.php?id=<?php echo $d['id']; ?>" class="btn btn-sm btn-warning"><i class="fas fa-edit"></i></a>
                        <a href="test.php?id=<?php echo $d['id']; ?>" class="btn btn-sm btn-info"><i class="fas fa-plug"></i></a>
                        <?php if ($d['status'] == 'active'): ?>
                            <a href="deactivate.php?id=<?php echo $d['id']; ?>" class="btn btn-sm btn-secondary"><i class="fas fa-pause"></i></a>
                        <?php else: ?>
                            <a href="activate.php?id=<?php echo $d['id']; ?>" class="btn btn-sm btn-success"><i class="fas fa-play"></i></a>
                        <?php endif; ?>
                        <a href="delete.php?id=<?php echo $d['id']; ?>" class="btn btn-sm btn-danger" onclick="return confirm('هل أنت متأكد؟')"><i class="fas fa-trash"></i></a>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once '../../includes/footer.php'; ?>
